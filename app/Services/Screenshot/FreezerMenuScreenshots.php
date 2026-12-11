<?php

namespace App\Services\Screenshot;

use App\Jobs\Freezer\RequestFreezerMenuScreenshot;
use App\Models\FreezerMenuScreenshot;
use App\Models\Vend;
use App\Services\SmartFreezerCatalogPush;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The picture of a smart freezer's shop page on Setting/Edit (Brian, 2026-12-11: "take a screenshot of the Smart
 * Freezer menu page whenever you have pushed the product mapping to the Smart Freezer"). The one rule and the only
 * writer of `freezer_menu_screenshots`.
 *
 * Unlike View Screen (VendScreenshotRequester), the freezer does not copy what is on its glass, which is nearly always
 * the welcome page. On a signed `MENUSHOT` frame, freezer app 70+ re-reads `/menu`, waits until nobody is using it (no
 * sale, no shopper), draws its shop page OFF SCREEN with an empty cart, exactly as a customer would see it after "Tap
 * to shop", and uploads that picture to `POST /api/v1/vends/{code}/menu-screenshot`, signed by the machine
 * (`device.signed`). The customer's screen never changes.
 *
 *  - **When**: every planogram push to a freezer (SmartFreezerCatalogPush), every switch of the freezer to another
 *    mapping (Vend's `updated` hook: Setting/Edit, Stock In's Implement New Mapping, a scheduled switch) and every
 *    product change that re-reads its menu (PushMappingMenuSync::nudgeFreezersOn) schedules one request DEBOUNCE_SECONDS later, so a burst of editor
 *    saves is one picture; "Refresh" on Setting/Edit asks at once. Never the stock re-reads after each sale.
 *  - **Only when asked**: an upload is accepted only while a request is open (REQUEST_TTL_MINUTES; the freezer waits
 *    up to 10 min for an idle moment), so a freezer cannot fill the disk on its own.
 *  - **No customer data**: the page is drawn with an empty cart, so the picture is kept apart from the private View
 *    Screen history and there is just one per freezer, replaced on each upload. Still private, still served only
 *    through the gated route.
 *  - **Inert below app 70** (`smart_freezer.menu_screenshot.min_app`): no frame is sent to an older freezer.
 */
class FreezerMenuScreenshots
{
    public const FRAME_TYPE = 'MENUSHOT';

    public const REQUESTED = 'requested';

    public const COOLDOWN = 'cooldown';

    public const UNSUPPORTED = 'unsupported';

    /** Largest picture kept. 1280 px q70 of the shop page is ~120–250 KB. */
    public const MAX_BYTES = 2 * 1024 * 1024;

    /** An upload is accepted this long after the request: the freezer waits up to 10 min for nobody to be using it. */
    public const REQUEST_TTL_MINUTES = 30;

    /** A planogram edit asks for the picture this long after its LAST push, so a run of editor saves is one picture. */
    public const DEBOUNCE_SECONDS = 60;

    /** "Refresh" pressed twice: the second is refused for this long. */
    private const COOLDOWN_SECONDS = 20;

    /** How long the page remembers that a picture was asked for (to say "no answer"). */
    private const ASKED_TTL_HOURS = 24;

    public function __construct(private SmartFreezerCatalogPush $push) {}

    public static function minApp(): int
    {
        return (int) config('smart_freezer.menu_screenshot.min_app', 70);
    }

    public static function enabled(): bool
    {
        return (bool) config('smart_freezer.menu_screenshot.enabled', true);
    }

    /** Null when this machine can be asked for its menu picture; otherwise why not, in words for the page. */
    public static function reason(Vend $vend): ?string
    {
        if ($vend->machine_type !== Vend::MACHINE_TYPE_SMART_FREEZER || empty($vend->code)) {
            return __('Only a Smart Freezer can send a picture of its menu.');
        }
        $version = (int) $vend->apk_version_code;
        if ($version < self::minApp()) {
            return $version > 0
                ? __('The menu picture needs freezer app v:min or newer. This freezer is on v:version.', ['min' => self::minApp(), 'version' => $version])
                : __('The menu picture needs freezer app v:min or newer. This freezer has not reported its version.', ['min' => self::minApp()]);
        }

        return null;
    }

    public static function key(string $kind, int $vendId): string
    {
        return 'freezer_menu_shot_'.$kind.'_'.$vendId;
    }

    /**
     * After a menu change pushed to this freezer: ask for a picture DEBOUNCE_SECONDS after the last such change.
     * Never throws: the change it follows is already saved.
     */
    public function scheduleAfterMenuChange(Vend $vend): void
    {
        try {
            if (! self::enabled() || self::reason($vend) !== null || ! $vend->is_active) {
                return;
            }
            // Each push moves the due time on; the job sends only once the due time has passed, so the last
            // push of a burst is the one that sends.
            $due = Carbon::now()->addSeconds(self::DEBOUNCE_SECONDS)->timestamp;
            Cache::put(self::key('due', $vend->id), $due, self::DEBOUNCE_SECONDS * 10);
            RequestFreezerMenuScreenshot::dispatch($vend->id)
                ->delay(now()->addSeconds(self::DEBOUNCE_SECONDS))
                ->onQueue('default')
                ->afterCommit();
        } catch (\Throwable $e) {
            Log::warning('Freezer menu picture not scheduled', ['vend_code' => $vend->code, 'error' => $e->getMessage()]);
        }
    }

    /**
     * The same, for a machine whose row may have been loaded with a few columns only (a model hook): read what the
     * rule needs first. Never throws.
     */
    public function scheduleForVendId(int $vendId): void
    {
        try {
            $vend = Vend::withoutGlobalScopes()
                ->where('machine_type', Vend::MACHINE_TYPE_SMART_FREEZER)
                ->find($vendId, ['id', 'code', 'machine_type', 'apk_version_code', 'is_active']);
            if ($vend) {
                $this->scheduleAfterMenuChange($vend);
            }
        } catch (\Throwable $e) {
            Log::warning('Freezer menu picture not scheduled', ['vend_id' => $vendId, 'error' => $e->getMessage()]);
        }
    }

    /** Whether a scheduled request is due now (a later push has not moved it on). Clears the mark when it is. */
    public function takeDue(int $vendId): bool
    {
        $due = Cache::get(self::key('due', $vendId));
        if ($due === null) {
            return false;
        }
        if ((int) $due > Carbon::now()->timestamp) {
            return false;
        }
        Cache::forget(self::key('due', $vendId));

        return true;
    }

    /**
     * Send the `MENUSHOT` frame. $requestedBy = the user who pressed "Refresh", null for the system.
     *
     * @return string REQUESTED, COOLDOWN or UNSUPPORTED
     */
    public function request(Vend $vend, ?int $requestedBy): string
    {
        if (self::reason($vend) !== null) {
            return self::UNSUPPORTED;
        }
        if (! Cache::add(self::key('cooldown', $vend->id), 1, self::COOLDOWN_SECONDS)) {
            return self::COOLDOWN;
        }

        $now = Carbon::now();
        Cache::put(self::key('open', $vend->id), ['at' => $now->timestamp, 'by' => $requestedBy], $now->copy()->addMinutes(self::REQUEST_TTL_MINUTES));
        Cache::put(self::key('asked', $vend->id), ['at' => $now->timestamp, 'by' => $requestedBy], $now->copy()->addHours(self::ASKED_TTL_HOURS));

        $this->push->pushToVend($vend, self::FRAME_TYPE, [
            // Longest edge and JPEG quality: the tiles' names and prices must stay readable.
            'maxEdge' => (int) config('smart_freezer.menu_screenshot.max_edge', 1280),
            'quality' => (int) config('smart_freezer.menu_screenshot.quality', 70),
        ]);

        return self::REQUESTED;
    }

    /** The open request (['at' => unix, 'by' => user id|null]), or null when no picture is expected. */
    public function openRequest(Vend $vend): ?array
    {
        $open = Cache::get(self::key('open', $vend->id));

        return is_array($open) ? $open : null;
    }

    /**
     * Keep the freezer's picture: replaces its previous one (row and file). The caller has checked the signature and
     * that a request is open.
     *
     * @throws \InvalidArgumentException when the bytes are not a JPEG or PNG of a sane size
     */
    public function store(Vend $vend, string $bytes): FreezerMenuScreenshot
    {
        $size = strlen($bytes);
        if ($size === 0 || $size > self::MAX_BYTES) {
            throw new \InvalidArgumentException('Image is empty or too large.');
        }
        $info = @getimagesizefromstring($bytes);
        $mime = is_array($info) ? ($info['mime'] ?? null) : null;
        if (! in_array($mime, ['image/jpeg', 'image/png'], true) || ($info[0] ?? 0) < 1 || ($info[1] ?? 0) < 1) {
            throw new \InvalidArgumentException('Not a JPEG or PNG picture.');
        }

        $open = $this->openRequest($vend);
        $now = Carbon::now();
        $path = sprintf('freezer-menu-screenshots/%d/%s-%s.%s', $vend->id, $now->format('Ymd-His'), Str::lower(Str::random(8)), $mime === 'image/png' ? 'png' : 'jpg');
        Storage::put($path, $bytes, ['visibility' => 'private', 'mimetype' => $mime]);

        $previous = FreezerMenuScreenshot::query()->where('vend_id', $vend->id)->first();
        $shot = FreezerMenuScreenshot::query()->updateOrCreate(['vend_id' => $vend->id], [
            'path' => $path,
            'mime' => $mime,
            'bytes' => $size,
            'width' => (int) $info[0],
            'height' => (int) $info[1],
            'product_mapping_id' => $vend->product_mapping_id,
            'requested_by' => $open['by'] ?? null,
            'captured_at' => $now,
        ]);
        Cache::forget(self::key('open', $vend->id));

        if ($previous && $previous->path !== $path) {
            try {
                Storage::delete($previous->path);
            } catch (\Throwable $e) {
                Log::warning('Freezer menu picture: old file not deleted', ['path' => $previous->path, 'error' => $e->getMessage()]);
            }
        }

        return $shot;
    }

    public function latest(Vend $vend): ?FreezerMenuScreenshot
    {
        return FreezerMenuScreenshot::query()->with('requester:id,name')->where('vend_id', $vend->id)->first();
    }

    /**
     * What Setting/Edit shows. `state`: `ready` (a picture, nothing asked since), `waiting` (asked, the freezer has
     * not answered yet), `no_answer` (asked, the request ran out with no picture), `none` (never taken).
     */
    public function summary(Vend $vend): array
    {
        $reason = self::reason($vend);
        $shot = null;
        try {
            $shot = $this->latest($vend);
        } catch (\Throwable $e) {
            // The deploy gap before the table exists: the page must still open.
            Log::warning('Freezer menu picture not read', ['vend_id' => $vend->id, 'error' => $e->getMessage()]);
        }
        $asked = Cache::get(self::key('asked', $vend->id));
        $askedAt = is_array($asked) ? Carbon::createFromTimestamp((int) $asked['at']) : null;
        $capturedAt = $shot?->captured_at;
        $pending = $this->openRequest($vend) !== null;

        $state = match (true) {
            $askedAt !== null && ($capturedAt === null || $askedAt->greaterThan($capturedAt)) && $pending => 'waiting',
            $askedAt !== null && ($capturedAt === null || $askedAt->greaterThan($capturedAt)) => 'no_answer',
            $shot !== null => 'ready',
            default => 'none',
        };

        return [
            'supported' => $reason === null,
            'reason' => $reason,
            'state' => $state,
            'captured_at' => $capturedAt?->toDateTimeString(),
            'asked_at' => $askedAt?->toDateTimeString(),
            'requested_by' => $shot?->requester?->name,
            'auto' => $shot !== null && $shot->requested_by === null,
            'width' => $shot?->width,
            'height' => $shot?->height,
            'image_url' => $shot ? route('vends.menu-screenshot.image', ['vend' => $vend->id]).'?v='.$capturedAt->timestamp : null,
        ];
    }
}
