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
 * - The settings row is the machine operator's own; failing that, an HIPL-group machine takes HIPL's.
 * - EARNING needs the row active, the machine not excluded and a big touchscreen board on app
 *   `cash_back.min_vending_apk_version`+ (999 until the board side ships). Small boards never qualify.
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

    /** Null when the board can run Cash Back; otherwise why not, in words for the page. */
    public static function boardReason(Vend $vend): ?string
    {
        if (! (bool) $vend->is_active) {
            return 'inactive';
        }
        if ($vend->machine_type !== Vend::MACHINE_TYPE_VENDING_MACHINE) {
            return 'not a touchscreen vending machine';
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

    public function earns(Vend $vend, ?CashBackCampaign $campaign = null): bool
    {
        $campaign ??= $this->campaignFor($vend);

        return $campaign !== null
            && $campaign->is_active
            && ! in_array((int) $vend->id, $campaign->excludedVendIds(), true)
            && self::boardReason($vend) === null;
    }

    public function redeems(Vend $vend, ?CashBackCampaign $campaign = null): bool
    {
        $campaign ??= $this->campaignFor($vend);

        return $campaign !== null && $campaign->is_redeem_enabled && self::boardReason($vend) === null;
    }

    /** @return array<int, int> operators whose codes this machine may spend: its campaign owner's group */
    public function redeemableOperatorIds(CashBackCampaign $campaign): array
    {
        $group = OperatorScope::groupOf((int) $campaign->operator_id);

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
            'wait_minutes' => (int) ($campaign?->wait_minutes ?? 0),
            'cfg' => $campaign?->updated_at?->format('YmdHis'),
            // The board prints MMddHHmm + this (Brian 2026-12-10), CashBackCode.
            'machine_no' => $machineNo,
        ];
    }
}
