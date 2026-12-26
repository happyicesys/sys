<?php

namespace App\Http\Controllers;

use App\Http\Resources\ApkReleaseResource;
use App\Models\ApkRelease;
use App\Models\Vend;
use App\Services\Ota\VmcFirmwareFile;
use App\Services\OtaChannelResolver;
use App\Services\OtaCheckNudge;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use ZipArchive;

/**
 * ApkReleaseController — admin UI for the APK OTA channels.
 *
 * Lives under Machine Management as "APK OTA Updates". One page, one tab per
 * channel (see config/ota.php): upload a signed build, verify it, stage its
 * rollout, publish/pause it, and nudge that channel's fleet to check now.
 *
 * Every read and write is channel-scoped, so a vending release can never appear in
 * — or be published to — the smart-freezer fleet, and vice versa.
 *
 * This controller only touches apk_releases and reads vends. It never mutates
 * anything the legacy vending fleet depends on at runtime.
 */
class ApkReleaseController extends Controller
{
    /** Max machines returned by one fleet-spread drill-down. */
    private const FLEET_DRILLDOWN_LIMIT = 1000;

    public function __construct(private OtaChannelResolver $channels)
    {
        $this->middleware('auth');
    }

    public function index(Request $request)
    {
        $channel = $this->channels->normalise($request->query('channel'));

        $releases = ApkRelease::query()
            ->with('uploader')
            ->channel($channel)
            ->orderByDesc('version_code')
            ->get();

        // Flag the one row actually served as this channel's live manifest, so the
        // page can say "live" instead of making the operator infer it from status.
        $liveId = $releases->firstWhere('status', ApkRelease::STATUS_PUBLISHED)?->id;
        $releases->each(fn ($r) => $r->is_live = ($r->id === $liveId));

        return Inertia::render('ApkRelease/Index', [
            'channel' => $channel,
            'channels' => collect($this->channels->all())
                ->map(fn ($cfg, $key) => [
                    'key' => $key,
                    'label' => $cfg['label'] ?? $key,
                    'package_name' => $cfg['package_name'] ?? null,
                    'is_vmc' => $this->channels->isVmc($key),
                ])
                ->values(),
            // Bare array — the Vue page treats `releases` as a plain array, not {data:[]}.
            'releases' => ApkReleaseResource::collection($releases)->resolve(),
            'fleetVersions' => $this->fleetVersions($channel),
            'fleetCount' => $this->fleetQuery($channel)->count(),
            // Firmware counts active machines only; the rest are given as one number.
            'fleetInactiveCount' => $this->channels->isVmc($channel)
                ? $this->channels->scopeFleet(Vend::query(), $channel)->where('is_active', false)->count()
                : 0,
        ]);
    }

    /**
     * Upload a new signed build. sha256 and size are computed from the uploaded
     * bytes here and never trusted from the client, so the on-device hash check is
     * anchored to exactly what mark1 stored.
     */
    public function storeRelease(Request $request)
    {
        $channel = $this->channels->normalise($request->input('channel'));

        // Firmware carries its own version: read it from the file, never from what was typed.
        if ($this->channels->isVmc($channel) && $request->file('apk') instanceof UploadedFile) {
            $firmware = VmcFirmwareFile::read((string) file_get_contents($request->file('apk')->getRealPath()));
            if (is_string($firmware)) {
                return redirect()->back()->withErrors(['apk' => __($firmware)])->withInput();
            }
            $request->merge([
                'version_code' => $firmware->version,
                'version_name' => $request->input('version_name') ?: VmcFirmwareFile::name($firmware->version),
                // The oldest VMC that can take an update over the cable at all.
                'min_supported_version_code' => max(VmcFirmwareFile::FIRST_UPDATABLE, (int) $request->input('min_supported_version_code')),
            ]);
        }

        $validated = $request->validate([
            'channel' => ['required', Rule::in($this->channels->keys())],
            'apk' => ['required', 'file', 'max:'.(int) config('ota.max_upload_kb', 262144)],
            // versionCode only has to be unique WITHIN its channel.
            'version_code' => [
                'required', 'integer', 'min:1',
                Rule::unique('apk_releases', 'version_code')->where(fn ($q) => $q->where('channel', $channel)),
            ],
            'version_name' => ['required', 'string', 'max:120'],
            'rollout_permille' => ['required', 'integer', 'min:0', 'max:1000'],
            'mandatory' => ['sometimes', 'boolean'],
            'min_supported_version_code' => ['nullable', 'integer', 'min:0'],
            'release_notes' => ['nullable', 'string', 'max:5000'],
        ], [
            'version_code.unique' => 'That versionCode already exists in this channel.',
        ]);

        $file = $request->file('apk');

        if (! $this->channels->isVmc($channel) && ! $this->looksLikeApk($file)) {
            return redirect()->back()
                ->withErrors(['apk' => 'That file is not a valid APK (no AndroidManifest.xml inside).'])
                ->withInput();
        }

        // Hash + size from the temp upload BEFORE moving it to storage.
        $sha256 = hash_file('sha256', $file->getRealPath());
        $sizeBytes = (int) $file->getSize();

        $folder = $this->channels->storageFolder($channel);
        $storedPath = $file->storePubliclyAs($folder, $this->fileName($channel, $validated));

        if ($storedPath === false) {
            return redirect()->back()->withErrors(['apk' => 'Upload failed — the file could not be stored.']);
        }

        // Copy-verify: a truncated PUT would otherwise be published with a hash the
        // device can never match, bricking the rollout silently.
        $storedSize = (int) Storage::size($storedPath);
        if ($storedSize !== $sizeBytes) {
            Storage::delete($storedPath);

            return redirect()->back()->withErrors([
                'apk' => "Upload incomplete ({$storedSize} of {$sizeBytes} bytes stored) — nothing was saved. Try again.",
            ]);
        }

        $release = ApkRelease::create([
            'channel' => $channel,
            'package_name' => $this->channels->packageName($channel),
            'version_code' => $validated['version_code'],
            'version_name' => $validated['version_name'],
            'file_url' => Storage::url($storedPath),
            'file_path' => $storedPath,
            'sha256' => $sha256,
            'size_bytes' => $sizeBytes,
            'mandatory' => $request->boolean('mandatory'),
            'min_supported_version_code' => $validated['min_supported_version_code'] ?? 0,
            'rollout_permille' => $validated['rollout_permille'],
            'status' => ApkRelease::STATUS_DRAFT,
            'release_notes' => $validated['release_notes'] ?? null,
            'uploaded_by' => $request->user()?->id,
        ]);

        return redirect()->back()->with(
            'success',
            __(':channel: v:version (code :code) uploaded as draft.', ['channel' => $this->channels->label($channel), 'version' => $release->version_name, 'code' => $this->versionLabel($channel, $release->version_code)])
        );
    }

    public function publish($id)
    {
        $release = ApkRelease::findOrFail($id);
        $release->update(['status' => ApkRelease::STATUS_PUBLISHED]);

        $live = ApkRelease::query()->liveManifest($release->channel)->first();
        $label = $this->channels->label($release->channel);

        // Publishing below the current live build is legal but a no-op for devices —
        // say so rather than letting it look like it took effect.
        if ($live && $live->id !== $release->id) {
            return redirect()->back()->with(
                'success',
                __(':channel: v:version published, but v:live_version (code :live_code) is still the live build — devices only ever take the highest published versionCode.', ['channel' => $label, 'version' => $release->version_name, 'live_version' => $live->version_name, 'live_code' => $this->versionLabel($release->channel, $live->version_code)])
            );
        }

        return redirect()->back()->with(
            'success',
            __(':channel: v:version is now live to the fleet (rollout :rollout‰).', ['channel' => $label, 'version' => $release->version_name, 'rollout' => $release->rollout_permille])
        );
    }

    public function unpublish($id)
    {
        $release = ApkRelease::findOrFail($id);
        $release->update(['status' => ApkRelease::STATUS_DRAFT]);

        return redirect()->back()->with(
            'success',
            __(':channel: v:version unpublished — no longer offered.', ['channel' => $this->channels->label($release->channel), 'version' => $release->version_name])
        );
    }

    public function updateRollout(Request $request, $id)
    {
        $validated = $request->validate([
            'rollout_permille' => ['required', 'integer', 'min:0', 'max:1000'],
        ]);

        $release = ApkRelease::findOrFail($id);
        $release->update(['rollout_permille' => $validated['rollout_permille']]);

        return redirect()->back()->with(
            'success',
            __('Rollout for v:version set to :rollout‰.', ['version' => $release->version_name, 'rollout' => $release->rollout_permille])
        );
    }

    public function toggleMandatory($id)
    {
        $release = ApkRelease::findOrFail($id);
        $release->update(['mandatory' => ! $release->mandatory]);

        return redirect()->back()->with(
            'success',
            $release->mandatory ? __('v:version mandatory flag ON.', ['version' => $release->version_name]) : __('v:version mandatory flag OFF.', ['version' => $release->version_name])
        );
    }

    public function destroy($id)
    {
        $release = ApkRelease::findOrFail($id);

        // Deleting the binary out from under a live manifest would hand every
        // polling device a 404 download. Force an explicit unpublish first.
        if ($release->status === ApkRelease::STATUS_PUBLISHED) {
            return redirect()->back()->withErrors([
                'release' => "v{$release->version_name} is published — unpublish it before deleting.",
            ]);
        }

        if ($release->file_path) {
            Storage::delete($release->file_path);
        }
        $release->delete();

        return redirect()->back()->with('success', __('v:version deleted.', ['version' => $release->version_name]));
    }

    /**
     * Nudge one channel's fleet to poll the manifest now instead of waiting for the
     * next scheduled check. Publishes an OTA_CHECK command using the same signed CSV
     * envelope as the other VMC/APK commands. The device still pulls, verifies the
     * hash and applies its own rollout gate — this only shortens the wait.
     */
    public function pushOtaCheck(Request $request, OtaCheckNudge $nudge)
    {
        $channel = $this->channels->normalise($request->input('channel'));

        $count = 0;
        $this->fleetQuery($channel)
            ->where('is_active', true)
            ->when($this->channels->isVmc($channel), fn ($q) => $q->where('parameter_json->Ver', '>=', VmcFirmwareFile::FIRST_UPDATABLE))
            ->select(['id', 'code', 'private_key'])
            ->chunkById(200, function ($vends) use (&$count) {
                // Paced (MachineNudgePacer, 2026-11-26): a board that finds a new build downloads it, installs and
                // restarts, then re-reads everything; the whole channel at once was the 16 Nov 10:40 spike.
                $count += app(\App\Services\Vend\MachineNudgePacer::class)->schedule(
                    $vends->filter(fn ($vend) => ! empty($vend->code))->pluck('id'),
                    \App\Services\Vend\MachineNudgePacer::OTA_CHECK,
                );
            });

        return redirect()->back()->with(
            'success',
            __('OTA check pushed to :count machine(s) on :channel.', ['count' => $count, 'channel' => $this->channels->label($channel)])
        );
    }

    /**
     * The machines behind one bar of the "Fleet version spread" panel.
     *
     * Drives the drill-down popup: click "code 305 (48)" and get those 48
     * machines by vend code with their site, each row a link to that machine's
     * Setting/Edit page.
     *
     * Scoped exactly like the panel it explains — same `fleetQuery()`, so the
     * list can never disagree with the count above it, and the Vend global
     * operator scope applies to both. `customer` is eager-loaded rather than
     * joined, deliberately: a raw join to `customers` would reach site data
     * with no operator boundary of its own (see CLAUDE.md, "Operator isolation").
     *
     * `version_code` is the bucket to open. Omit it (or send "unknown") for the
     * "never checked in" bucket, which is `apk_version_code IS NULL`.
     */
    public function fleetMachines(Request $request)
    {
        $channel = $this->channels->normalise($request->query('channel'));

        $raw = $request->query('version_code');
        $wantsUnknown = ($raw === null || $raw === '' || $raw === 'unknown');

        if (! $wantsUnknown && ! ctype_digit((string) $raw)) {
            abort(422, __('version_code must be an integer or "unknown".'));
        }

        $query = $this->fleetQuery($channel)
            ->select(['id', 'code', 'code_prefix', 'customer_id', 'apk_version_code', 'apk_checked_in_at', 'is_active', 'is_disposed'])
            ->with('customer:id,code,name');

        $column = $this->versionColumn($channel);
        $wantsUnknown
            ? $query->whereNull($column)
            : $query->where($column, (int) $raw);

        $total = (clone $query)->count();

        // The "never checked in" bucket is over a thousand machines on the vending
        // channel (mostly inactive), so cap the payload and tell the UI it is capped
        // rather than shipping the whole fleet into a popup.
        $machines = $query->orderBy('code')->limit(self::FLEET_DRILLDOWN_LIMIT)->get()
            ->map(fn ($v) => [
                'id' => $v->id,
                'code' => $v->codeLabel(),
                'site_ref' => $v->customer?->code,
                'site_name' => $v->customer?->name,
                'apk_checked_in_at' => optional($v->apk_checked_in_at)->toDateTimeString(),
                'is_active' => (bool) $v->is_active,
                'is_disposed' => (bool) $v->is_disposed,
            ])
            ->values();

        return response()->json([
            'channel' => $channel,
            'version_code' => $wantsUnknown ? null : (int) $raw,
            'total' => $total,
            'truncated' => $total > self::FLEET_DRILLDOWN_LIMIT,
            'machines' => $machines,
        ]);
    }

    /* ---------------------------------------------------------------- helpers */

    /**
     * Base Vend query for one channel's fleet. Firmware: active machines only. A VMC's version is its last report, kept
     * for good, so years of retired machines would fill the list with versions no live machine runs (2026-12-26).
     */
    private function fleetQuery(string $channel)
    {
        return $this->channels->scopeFleet(Vend::query(), $channel)
            ->when($this->channels->isVmc($channel), fn ($q) => $q->where('is_active', true));
    }

    /** A version as the page shows it: firmware by the name people know, an APK by its versionCode. */
    private function versionLabel(string $channel, int $version): string
    {
        return $this->channels->isVmc($channel) ? VmcFirmwareFile::label($version) : (string) $version;
    }

    /** Where a machine keeps the version this channel is about. */
    private function versionColumn(string $channel): string
    {
        return $this->channels->isVmc($channel) ? 'parameter_json->Ver' : 'apk_version_code';
    }

    /** How many machines on this channel report each versionCode. */
    private function fleetVersions(string $channel): array
    {
        if ($this->channels->isVmc($channel)) {
            return $this->fleetQuery($channel)
                ->selectRaw("CAST(JSON_UNQUOTE(JSON_EXTRACT(parameter_json, '$.Ver')) AS UNSIGNED) as ver, COUNT(*) as total")
                ->groupBy('ver')->orderByDesc('ver')->get()
                ->map(fn ($row) => ['version_code' => (int) $row->ver, 'label' => VmcFirmwareFile::label((int) $row->ver), 'total' => (int) $row->total])
                ->all();
        }

        return $this->fleetQuery($channel)
            ->selectRaw('apk_version_code, COUNT(*) as total')
            ->groupBy('apk_version_code')
            ->orderByRaw('apk_version_code IS NULL, apk_version_code DESC')
            ->get()
            ->map(fn ($row) => [
                'version_code' => $row->apk_version_code,
                'total' => (int) $row->total,
            ])
            ->all();
    }

    /**
     * Cheap structural check that the upload really is an APK: a ZIP container
     * holding an AndroidManifest.xml. Catches the wrong-file-picked mistake before
     * a bad binary is ever offered to a machine. Signature/versionCode verification
     * still happens on-device.
     */
    private function looksLikeApk(UploadedFile $file): bool
    {
        if (! class_exists(ZipArchive::class)) {
            return true; // ext-zip absent: fall back to the on-device checks
        }

        $zip = new ZipArchive;

        if ($zip->open($file->getRealPath()) !== true) {
            return false;
        }

        $hasManifest = $zip->locateName('AndroidManifest.xml') !== false;
        $zip->close();

        return $hasManifest;
    }

    /** Deterministic, human-readable stored filename. */
    private function fileName(string $channel, array $validated): string
    {
        $package = $this->channels->packageName($channel) ?: $channel;
        $slug = preg_replace('/[^A-Za-z0-9._-]/', '-', $package.'_'.$validated['version_code'].'_'.$validated['version_name']);

        return trim($slug, '-').($this->channels->isVmc($channel) ? '.bin' : '.apk');
    }
}
