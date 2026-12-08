<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An operator's Cash Back settings (Brian, 2026-12-08), one row per operator. `is_active` = customers earn codes;
 * codes already earned work while `is_redeem_enabled` holds. An HIPL row also covers the HIPL group's machines
 * (CashBackProgram). Never active together with the same operator's next-visit voucher (CashBackProgram::conflict).
 */
class CashBackCampaign extends Model
{
    public const TYPE_PERCENT = 'percent';

    public const TYPE_FIXED = 'fixed';

    protected $fillable = [
        'name', 'operator_id', 'is_active', 'is_redeem_enabled', 'reward_type', 'percent', 'fixed_cents', 'max_cents',
        'min_spend_cents', 'expiry_days', 'wait_minutes', 'excluded_vend_ids', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'is_redeem_enabled' => 'boolean',
        'percent' => 'integer',
        'fixed_cents' => 'integer',
        'max_cents' => 'integer',
        'min_spend_cents' => 'integer',
        'expiry_days' => 'integer',
        'wait_minutes' => 'integer',
        'excluded_vend_ids' => 'array',
    ];

    public function operator(): BelongsTo
    {
        return $this->belongsTo(Operator::class);
    }

    /** @return array<int, int> */
    public function excludedVendIds(): array
    {
        return array_values(array_map('intval', (array) ($this->excluded_vend_ids ?? [])));
    }

    /**
     * What an order that paid `$paidCents` earns, in cents: percent rounded half-up then capped, or the fixed amount,
     * never more than was paid. 0 = earns nothing (under the minimum spend, or nothing paid).
     */
    public function rewardFor(int $paidCents): int
    {
        if ($paidCents <= 0 || ($this->min_spend_cents !== null && $paidCents < $this->min_spend_cents)) {
            return 0;
        }
        if ($this->reward_type === self::TYPE_FIXED) {
            return min($paidCents, max(0, (int) $this->fixed_cents));
        }
        $reward = intdiv($paidCents * max(0, (int) $this->percent) + 50, 100);
        if ($this->max_cents !== null) {
            $reward = min($reward, (int) $this->max_cents);
        }

        return min($paidCents, max(0, $reward));
    }
}
