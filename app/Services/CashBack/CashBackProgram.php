<?php

namespace App\Services\CashBack;

use App\Models\CashBackCampaign;
use App\Models\Operator;
use App\Models\PrepaidVoucherCampaign;
use App\Models\Vend;
use App\Services\OtaChannelResolver;
use App\Services\PrepaidVoucher\PrepaidVoucherExpiry;
use App\Support\OperatorScope;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Which Cash Back settings a machine runs and what it may do with them — the ONE place this is decided
 * (Brian, 2026-12-08, CASH_BACK_PLAN_2026-12-08.md).
 *
 * - Only an operator switched on (`operators.is_cash_back_enabled`, Operator → Edit, Brian 2026-12-12) runs it: its
 *   machines take the operator's own settings row, failing that an HIPL-group machine takes HIPL's. Switched off = no
 *   settings at all: no earning, no spending.
 * - EARNING needs the row active, the machine not excluded and a big touchscreen board on app
 *   `cash_back.min_vending_apk_version`+ (999 until the board side ships), or a smart freezer on app
 *   `cash_back.min_freezer_apk_version`+ (Brian 2026-12-16, freezer 71). Small boards never qualify.
 * - REDEEMING needs the same board and `is_redeem_enabled`; switching earning off never stops it. A code is spent
 *   on any machine of its owner's operator group.
 * - One program per operator: Cash Back and the next-visit voucher are never active together (Brian, 2026-12-08).
 */
final class CashBackProgram
{
    private const SMALL_BOARD_CHANNEL = 'vending_small';

    public static function minVendingApk(): int
    {
        return (int) config('cash_back.min_vending_apk_version', 999);
    }

    /** First smart-freezer app with Cash Back (freezer 71; 999 until it is published). */
    public static function minFreezerApk(): int
    {
        return (int) config('cash_back.min_freezer_apk_version', 999);
    }

    public static function keypadMinVendingApk(): int
    {
        return (int) config('cash_back.keypad_min_vending_apk_version', 334);
    }

    /** @return list<string> the trial list (`CASH_BACK_ONLY_VENDS`): when not empty, no other machine runs Cash Back. */
    public static function onlyVends(): array
    {
        return array_values(array_map('strval', (array) config('cash_back.only_vends', [])));
    }

    /** Null when the board can run Cash Back; otherwise why not, in words for the page. */
    public static function boardReason(Vend $vend): ?string
    {
        if (! (bool) $vend->is_active) {
            return 'inactive';
        }
        $freezer = $vend->machine_type === Vend::MACHINE_TYPE_SMART_FREEZER;
        if ($vend->machine_type !== Vend::MACHINE_TYPE_VENDING_MACHINE && ! $freezer) {
            return 'not a touchscreen vending machine or smart freezer';
        }
        $only = self::onlyVends();
        if ($only !== [] && ! in_array((string) $vend->code, $only, true)) {
            return 'not on the trial list ('.implode(', ', $only).')';
        }
        if ($freezer) {
            // A freezer reports its app on the OTA check-in only (no PWRON device type): no small-board rule.
            $app = (int) $vend->apk_version_code;

            return $app >= self::minFreezerApk() ? null
                : sprintf('freezer app %s — needs %d or later', $app ?: 'unknown', self::minFreezerApk());
        }
        $reported = $vend->reportedApkVersionDetail();
        if ($reported->deviceType !== null
            && app(OtaChannelResolver::class)->forDeviceType($reported->deviceType) === self::SMALL_BOARD_CHANNEL) {
            return "small board ({$reported->deviceType})";
        }
        if ($reported->code < self::minVendingApk()) {
            return sprintf('app %s — needs %d or later', $reported->code ?: 'unknown', self::minVendingApk());
        }

        return null;
    }

    public function campaignFor(Vend $vend): ?CashBackCampaign
    {
        $operatorId = (int) $vend->operator_id;
        if ($operatorId <= 0) {
            return null;
        }
        if (! self::operatorEnabled($operatorId)) {
            return null;
        }
        $own = CashBackCampaign::query()->where('operator_id', $operatorId)->first();
        if ($own) {
            return $own;
        }
        $parent = Operator::withoutGlobalScopes()->where('code', OperatorScope::PARENT_CODE)->value('id');
        if ($parent && in_array($operatorId, OperatorScope::groupOf((int) $parent), true)) {
            return CashBackCampaign::query()->where('operator_id', (int) $parent)->first();
        }

        return null;
    }

    /** The operator's own switch on Operator → Edit (off by default). */
    public static function operatorEnabled(int $operatorId): bool
    {
        return $operatorId > 0 && (bool) Operator::withoutGlobalScopes()->whereKey($operatorId)->value('is_cash_back_enabled');
    }

    public function earns(Vend $vend, ?CashBackCampaign $campaign = null): bool
    {
        $campaign ??= $this->campaignFor($vend);

        return $campaign !== null
            && $campaign->is_active
            && ! in_array((int) $vend->id, $campaign->excludedVendIds(), true)
            && self::boardReason($vend) === null;
    }

    /**
     * A keypad or cash sale earns too (Brian, 2026-12-15): the settings switch it on, and the board is on app
     * `cash_back.keypad_min_vending_apk_version` (334), which shows the code on its screen after the VMC's drop.
     * Tracked apart from the touch screen (`cash_backs.source` keypad).
     */
    public function earnsOnKeypad(Vend $vend, ?CashBackCampaign $campaign = null): bool
    {
        $campaign ??= $this->campaignFor($vend);

        return $campaign !== null
            && ! $vend->isSmartFreezer()
            && (bool) $campaign->is_keypad_earn
            && $this->earns($vend, $campaign)
            && $vend->reportedApkVersionDetail()->code >= self::keypadMinVendingApk();
    }

    /**
     * Cash put in for an order on the touch screen earns too (Brian, 2026-12-26), at the touch screen's own reward: the
     * "Keypad and cash sales earn too" switch is on and the board is on app `cash_back.cash_min_vending_apk_version`.
     */
    public function earnsOnTouchCash(Vend $vend, ?CashBackCampaign $campaign = null): bool
    {
        $campaign ??= $this->campaignFor($vend);

        return $this->earnsOnKeypad($vend, $campaign)
            && $vend->reportedApkVersionDetail()->code >= (int) config('cash_back.cash_min_vending_apk_version', 337);
    }

    public function redeems(Vend $vend, ?CashBackCampaign $campaign = null): bool
    {
        $campaign ??= $this->campaignFor($vend);

        return $campaign !== null && $campaign->is_redeem_enabled && self::boardReason($vend) === null;
    }

    /** @return array<int, int> operators whose codes this machine may spend: its campaign owner's group */
    public function redeemableOperatorIds(CashBackCampaign $campaign): array
    {
        $group = array_values(array_filter(OperatorScope::groupOf((int) $campaign->operator_id), fn (int $id) => self::operatorEnabled($id)));

        return $group === [] ? [(int) $campaign->operator_id] : $group;
    }

    /** The machine operator's clock: the board prints and reads code times in it. */
    public function timezone(Vend $vend): string
    {
        $tz = $vend->operator_id ? Operator::withoutGlobalScopes()->whereKey($vend->operator_id)->value('timezone') : null;

        return $tz ?: (string) config('app.timezone');
    }

    /** End of the local day N days after the sale (the board prints "Use by 13 Dec" for 8 Dec + 5 days). */
    public static function expiresAt(CarbonInterface $earnedAt, int $days, string $timezone): Carbon
    {
        return PrepaidVoucherExpiry::expiresAt($earnedAt, $days, $timezone);
    }

    /**
     * Why `$operatorId` may not switch on the program it is saving, or null. `$saving` = 'cash_back' or 'voucher'.
     */
    public static function conflict(int $operatorId, string $saving): ?string
    {
        if ($saving === 'cash_back') {
            return PrepaidVoucherCampaign::query()->where('operator_id', $operatorId)->where('is_active', true)->exists()
                ? __('Pause the Next-visit Voucher offer first: an operator runs Cash Back or the voucher, never both.')
                : null;
        }

        return CashBackCampaign::query()->where('operator_id', $operatorId)->where('is_active', true)->exists()
            ? __('Switch Cash Back earning off first: an operator runs Cash Back or the voucher, never both.')
            : null;
    }

    /**
     * What the APK reads (GET /api/v1/vends/{code}/cash-back). Every amount in minor units. `cfg` names the settings
     * the board used, and comes back on the TRADE, so mark1 can tell a sale priced on older settings.
     *
     * @return array<string, mixed>
     */
    public function machineConfig(Vend $vend): array
    {
        $campaign = $this->campaignFor($vend);

        $machineNo = CashBackCode::machineNo((int) $vend->id);
        $keypad = $campaign?->forKeypad();

        return [
            // A machine whose id does not fit the code's 4 digits earns nothing (redeeming still works).
            'earn' => $campaign !== null && $machineNo !== null && $this->earns($vend, $campaign),
            'redeem' => $campaign !== null && $this->redeems($vend, $campaign),
            'reward_type' => $campaign?->reward_type ?? CashBackCampaign::TYPE_PERCENT,
            'percent' => (int) ($campaign?->percent ?? 0),
            'fixed_cents' => (int) ($campaign?->fixed_cents ?? 0),
            'max_cents' => $campaign?->max_cents,
            'min_spend_cents' => $campaign?->min_spend_cents,
            'expiry_days' => (int) ($campaign?->expiry_days ?? 0),
            // Level 2 (Brian, 2026-12-11): a smaller amount for longer. expiry_days_2 0 = none.
            'percent_2' => (int) ($campaign?->percent_2 ?? 0),
            'fixed_cents_2' => (int) ($campaign?->fixed_cents_2 ?? 0),
            'expiry_days_2' => $campaign?->hasLevel2() ? (int) $campaign->expiry_days_2 : 0,
            // Happy Hour items' own percent, the same at both levels (app 335+ / freezer 72+, Brian 2026-12-23). 0 = none.
            'happy_hour_percent' => $campaign?->happyHourPercent() ?? 0,
            'wait_minutes' => (int) ($campaign?->wait_minutes ?? 0),
            // Keypad and cash sales (app 334+, Brian 2026-12-15): their own reward, the touch screen's when none is set.
            'keypad_earn' => $campaign !== null && $machineNo !== null && $this->earnsOnKeypad($vend, $campaign),
            // Touch-screen orders paid in cash (app 337+, Brian 2026-12-26), at `percent` / `fixed_cents`.
            'cash_earn' => $campaign !== null && $machineNo !== null && $this->earnsOnTouchCash($vend, $campaign),
            'keypad_percent' => (int) ($keypad?->percent ?? 0),
            'keypad_fixed_cents' => (int) ($keypad?->fixed_cents ?? 0),
            'keypad_percent_2' => (int) ($keypad?->percent_2 ?? 0),
            'keypad_fixed_cents_2' => (int) ($keypad?->fixed_cents_2 ?? 0),
            'cfg' => $campaign?->updated_at?->format('YmdHis'),
            // The board makes the 6-character code from this, its sale minute and code_key (CashBackCode).
            'machine_no' => $machineNo,
            'code_key' => CashBackCode::key(),
            // Live voucher codes a Cash Back code could equal: the board skips them like a used minute.
            'blocked_codes' => self::blockedCodes(),
        ];
    }

    /**
     * Every live voucher or batch voucher code that reads as a Cash Back code once cleaned, cleaned (SG had 11 and
     * IDN 50 on 2026-12-11, all from before the rule; VoucherController refuses new ones). Cached 10 minutes.
     *
     * @return list<string>
     */
    public static function blockedCodes(): array
    {
        return \Illuminate\Support\Facades\Cache::remember('cash-back:blocked-codes', 600, function () {
            $today = Carbon::now()->toDateString();
            $live = fn ($q) => $q->whereNull('vouchers.date_to')->orWhere('vouchers.date_to', '>=', $today);
            $codes = \Illuminate\Support\Facades\DB::table('vouchers')->where($live)->whereRaw('CHAR_LENGTH(code) = 6')->pluck('code')
                ->merge(\Illuminate\Support\Facades\DB::table('voucher_items')->join('vouchers', 'vouchers.id', '=', 'voucher_items.voucher_id')
                    ->where($live)->whereRaw('CHAR_LENGTH(voucher_items.code) = 6')->pluck('voucher_items.code'));

            return $codes->filter(fn ($c) => CashBackCode::isVoucherClash((string) $c))
                ->map(fn ($c) => CashBackCode::clean((string) $c))->unique()->sort()->values()->all();
        });
    }
}
