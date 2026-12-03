<?php

namespace App\Services\Freezer;

use App\Models\FreezerPasscode;
use App\Models\FreezerPasscodeState;
use App\Models\Operator;
use App\Models\Scopes\OperatorVendFilterScope;
use App\Models\User;
use App\Models\Vend;
use App\Services\SmartFreezerCatalogPush;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The 4-digit code of a smart freezer's technician pad (9 taps on the top right corner), set per operator on
 * Operator → Edit (Brian, 2026-12-02). The only reader and writer of `freezer_passcodes` and `freezer_passcode_states`.
 *
 * - A freezer follows its own operator (`vends.operator_id`) and asks for the code itself: at start, every 30 minutes,
 *   when its network comes back, and when nudged (`FREEZERPASSCODE` frame, which carries no code — the broker is plain).
 *   The check-in names the version it holds; the code is in the answer only when that version is not the current one.
 * - A freezer keeps the last code it received, through restarts and without a connection. "No code set" never clears it,
 *   so a freezer moved to an operator with no code keeps the one it has. Before its first code it uses the default
 *   passcode (DEFAULT_CODE).
 * - Every code is kept: after two changes while it was offline a freezer holds neither the current nor the previous one,
 *   so every page shows the code each freezer last confirmed.
 */
class FreezerPasscodes
{
    /** First freezer app that asks for a code; an older one only knows the default passcode. */
    public const MIN_APK_VERSION_CODE = 64;

    /**
     * The default passcode (Brian, 2026-12-03): the code built into every freezer app (its TechAccess digest is this code's
     * SHA-256), which opens a freezer that has not received an operator code. Fixed here because it is fixed in the app.
     */
    public const DEFAULT_CODE = '9134';

    /** MQTT command the freezer maps to "check the passcode now". */
    public const FRAME_TYPE = 'FREEZERPASSCODE';

    public const STATE_CURRENT = 'current';

    /** Holds a code that is not the operator's current one. */
    public const STATE_OLDER = 'older';

    /** Still on the default passcode. */
    public const STATE_DEFAULT = 'default';

    /** The app is too old to take a code. */
    public const STATE_APP_TOO_OLD = 'app_too_old';

    public function __construct(private SmartFreezerCatalogPush $push) {}

    /**
     * Saves a new code for the operator and tells its freezers to fetch it.
     *
     * @throws ValidationException when the operator has no smart freezer, or the code is not 4 digits, too easy to guess, or
     *                             already the current one
     */
    public function set(Operator $operator, string $code, ?User $user): FreezerPasscode
    {
        if (! $this->operatorHasFreezer((int) $operator->id)) {
            throw ValidationException::withMessages(['code' => __('This operator has no smart freezer.')]);
        }
        if (! preg_match('/\A[0-9]{4}\z/', $code)) {
            throw ValidationException::withMessages(['code' => __('The passcode must be 4 digits.')]);
        }
        if (self::isTooEasy($code)) {
            throw ValidationException::withMessages(['code' => __('This passcode is too easy to guess. Choose another one.')]);
        }

        // The operator row is the lock, so two people saving at once cannot both pass the "already current" check.
        $passcode = DB::transaction(function () use ($operator, $code, $user) {
            DB::table('operators')->where('id', $operator->id)->lockForUpdate()->value('id');

            if ($this->current((int) $operator->id)?->code === $code) {
                throw ValidationException::withMessages(['code' => __('This is already the current passcode.')]);
            }

            return FreezerPasscode::create([
                'operator_id' => $operator->id,
                'version' => (string) Str::ulid(),
                'code' => $code,
                'created_by' => $user?->id,
                'created_by_name' => $user?->name,
            ]);
        });

        $this->nudgeOperator((int) $operator->id);

        return $passcode;
    }

    /** Only an operator with a smart freezer has a passcode to set (Brian, 2026-12-03). */
    public function operatorHasFreezer(int $operatorId): bool
    {
        return $this->freezerQuery($operatorId)->exists();
    }

    /** Four equal digits, or a straight run up or down (1234, 9876): the first codes anyone tries. */
    public static function isTooEasy(string $code): bool
    {
        $digits = array_map('intval', str_split($code));
        $steps = [];
        for ($i = 1; $i < count($digits); $i++) {
            $steps[] = $digits[$i] - $digits[$i - 1];
        }

        return count(array_unique($steps)) === 1 && abs($steps[0]) <= 1;
    }

    /**
     * A freezer's check-in: records the version it holds and answers the version it should hold.
     *
     * @param  string|null  $heldVersion  null = the default passcode
     * @return array{version: ?string, code?: string} `code` only when the freezer does not hold `version` yet
     */
    public function checkIn(Vend $vend, ?string $heldVersion): array
    {
        if (! $vend->isSmartFreezer()) {
            return ['version' => null];
        }

        $this->recordHeld($vend, $heldVersion);

        $current = $vend->operator_id ? $this->current((int) $vend->operator_id) : null;
        if ($current === null || $current->version === $heldVersion) {
            return ['version' => $current?->version];
        }

        return ['version' => $current->version, 'code' => $current->code];
    }

    /** Tells one freezer to check its passcode now. An app below 64 does not know the frame, so it is not sent one. */
    public function nudgeVend(Vend $vend): bool
    {
        if (! $vend->isSmartFreezer() || ! $vend->is_active || (int) $vend->apk_version_code < self::MIN_APK_VERSION_CODE) {
            return false;
        }

        return $this->push->pushToVend($vend, self::FRAME_TYPE);
    }

    /** @return int freezers told to check */
    public function nudgeOperator(int $operatorId): int
    {
        return $this->freezers($operatorId)->filter(fn (Vend $vend) => $this->nudgeVend($vend))->count();
    }

    /** Operator → Edit: the codes and, per freezer, the one it holds. */
    public function forOperator(int $operatorId): array
    {
        $codes = $this->codes($operatorId);
        $freezers = $this->freezers($operatorId);
        $states = FreezerPasscodeState::whereIn('vend_id', $freezers->pluck('id'))->get()->keyBy('vend_id');
        $held = FreezerPasscode::whereIn('version', $states->pluck('held_version')->filter())->get()->keyBy('version');

        return $this->codePair($codes) + [
            'freezers' => $freezers->map(fn (Vend $vend) => [
                'id' => $vend->id,
                'code' => $vend->codeLabel(),
                'site' => $vend->customer?->name,
                'apk_version_code' => $vend->apk_version_code ? (int) $vend->apk_version_code : null,
            ] + $this->present($vend, $states->get($vend->id), $held, $codes->first()))->values()->all(),
        ];
    }

    /** Ops job (job page and item page) and Setting/Edit: the codes to try on this freezer. */
    public function forVend(Vend $vend): array
    {
        $codes = $vend->operator_id ? $this->codes((int) $vend->operator_id) : collect();
        $state = FreezerPasscodeState::where('vend_id', $vend->id)->first();
        $held = $state?->held_version
            ? FreezerPasscode::where('version', $state->held_version)->get()->keyBy('version')
            : collect();

        return $this->codePair($codes) + ['freezer' => $this->present($vend, $state, $held, $codes->first())];
    }

    private function recordHeld(Vend $vend, ?string $heldVersion): void
    {
        $now = Carbon::now();
        $state = FreezerPasscodeState::createOrFirst(
            ['vend_id' => $vend->id],
            ['held_version' => $heldVersion, 'held_since' => $now, 'checked_at' => $now],
        );
        if ($state->wasRecentlyCreated) {
            return;
        }
        if ($state->held_version !== $heldVersion) {
            $state->held_version = $heldVersion;
            $state->held_since = $now;
        }
        $state->checked_at = $now;
        $state->save();
    }

    private function current(int $operatorId): ?FreezerPasscode
    {
        return FreezerPasscode::where('operator_id', $operatorId)->latest('id')->first();
    }

    /** The current code and the one before it, newest first. */
    private function codes(int $operatorId): Collection
    {
        return FreezerPasscode::where('operator_id', $operatorId)->latest('id')->limit(2)->get();
    }

    private function codePair(Collection $codes): array
    {
        $present = fn (FreezerPasscode $row) => [
            'code' => $row->code,
            'is_default' => false,
            'set_by' => $row->created_by_name,
            'set_at' => $row->created_at?->toIso8601String(),
        ];
        // What came before an operator's first code is the default passcode.
        $default = ['code' => self::DEFAULT_CODE, 'is_default' => true, 'set_by' => null, 'set_at' => null];

        return [
            'current' => $codes->isEmpty() ? $default : $present($codes[0]),
            'previous' => match ($codes->count()) {
                0 => null,
                1 => $default,
                default => $present($codes[1]),
            },
        ];
    }

    /** @param  Collection<string, FreezerPasscode>  $held  by version */
    private function present(Vend $vend, ?FreezerPasscodeState $state, Collection $held, ?FreezerPasscode $current): array
    {
        $version = $state?->held_version;

        return [
            'state' => match (true) {
                $version !== null && $version === $current?->version => self::STATE_CURRENT,
                $version !== null => self::STATE_OLDER,
                (int) $vend->apk_version_code < self::MIN_APK_VERSION_CODE => self::STATE_APP_TOO_OLD,
                default => self::STATE_DEFAULT,
            },
            // null = a code from another server, which this one cannot name.
            'held_code' => $version !== null ? $held->get($version)?->code : self::DEFAULT_CODE,
            'held_since' => $state?->held_since?->toIso8601String(),
            'checked_at' => $state?->checked_at?->toIso8601String(),
        ];
    }

    /**
     * Active freezers of the operator. Without the viewer's operator scope: a save must reach every freezer, and the page
     * itself is already limited to the viewer's own operator.
     *
     * @return Collection<int, Vend>
     */
    private function freezers(int $operatorId): Collection
    {
        return $this->freezerQuery($operatorId)
            ->with(['customer' => fn ($query) => $query->withoutGlobalScopes()->select('id', 'name')])
            ->orderBy('code')
            ->get();
    }

    private function freezerQuery(int $operatorId): Builder
    {
        return Vend::withoutGlobalScope(OperatorVendFilterScope::class)
            ->where('operator_id', $operatorId)
            ->where('machine_type', Vend::MACHINE_TYPE_SMART_FREEZER)
            ->where('is_active', true);
    }
}
