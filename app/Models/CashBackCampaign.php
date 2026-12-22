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
        'name', 'operator_id', 'is_active', 'is_redeem_enabled', 'reward_type', 'percent', 'fixed_cents', 'percent_2',
        'fixed_cents_2', 'max_cents', 'min_spend_cents', 'expiry_days', 'expiry_days_2', 'wait_minutes',
        'excluded_vend_ids', 'created_by', 'updated_by',
        'is_keypad_earn', 'keypad_percent', 'keypad_fixed_cents', 'keypad_percent_2', 'keypad_fixed_cents_2',
        'happy_hour_percent',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'is_redeem_enabled' => 'boolean',
        'percent' => 'integer',
        'fixed_cents' => 'integer',
        'percent_2' => 'integer',
        'fixed_cents_2' => 'integer',
        'max_cents' => 'integer',
        'min_spend_cents' => 'integer',
        'expiry_days' => 'integer',
        'expiry_days_2' => 'integer',
        'wait_minutes' => 'integer',
        'excluded_vend_ids' => 'array',
        'is_keypad_earn' => 'boolean',
        'keypad_percent' => 'integer',
        'keypad_fixed_cents' => 'integer',
        'keypad_percent_2' => 'integer',
        'keypad_fixed_cents_2' => 'integer',
        'happy_hour_percent' => 'integer',
    ];

    /** Where a code was earned (`cash_backs.source`): the touch screen, or the keypad / cash (Brian, 2026-12-15). */
    public const SOURCE_TOUCH = 'touch';

    public const SOURCE_KEYPAD = 'keypad';

    /** A smart freezer's touch screen (Brian, 2026-12-16): counted apart from the vending machines. */
    public const SOURCE_FREEZER = 'freezer';

    public const SOURCES = [self::SOURCE_TOUCH, self::SOURCE_KEYPAD, self::SOURCE_FREEZER];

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

    /** Level 2 is on: a smaller reward for a longer time (Brian, 2026-12-11). */
    public function hasLevel2(): bool
    {
        return (int) $this->expiry_days_2 > (int) $this->expiry_days;
    }

    /**
     * What the same order is worth after level 1 has ended: the level-2 percent or amount, capped the same way and
     * never above level 1. 0 = no level 2.
     */
    public function reward2For(int $paidCents): int
    {
        $level1 = $this->rewardFor($paidCents);
        if (! $this->hasLevel2() || $level1 <= 0) {
            return 0;
        }
        if ($this->reward_type === self::TYPE_FIXED) {
            $reward = max(0, (int) $this->fixed_cents_2);
        } else {
            $reward = intdiv($paidCents * max(0, (int) $this->percent_2) + 50, 100);
            if ($this->max_cents !== null) {
                $reward = min($reward, (int) $this->max_cents);
            }
        }

        return min($level1, max(0, $reward));
    }

    /** What Happy Hour items earn, in percent, at both levels (Brian, 2026-12-23: 5). 0 = nothing; never on a fixed reward. */
    public function happyHourPercent(): int
    {
        return $this->reward_type === self::TYPE_PERCENT ? max(0, (int) $this->happy_hour_percent) : 0;
    }

    /**
     * What an order earns at [level 1, level 2] when `$happyHourCents` of the `$paidCents` went on Happy Hour items:
     * the other items at the usual percent plus those at `$happyHourPercent`, each rounded half-up, then capped
     * together; the minimum spend is then the whole amount paid. 0% = Happy Hour items count for nothing (the rule
     * before 2026-12-23, and any app older than big board 335 / freezer 72). The apps copy this sum exactly.
     *
     * @return array{0: int, 1: int}
     */
    public function rewardsFor(int $paidCents, int $happyHourCents, int $happyHourPercent): array
    {
        $paid = max(0, $paidCents);
        $happyHour = min($paid, max(0, $happyHourCents));
        $normal = $paid - $happyHour;
        if ($happyHour === 0 || $happyHourPercent <= 0 || $this->reward_type !== self::TYPE_PERCENT) {
            return [$this->rewardFor($normal), $this->reward2For($normal)];
        }
        if ($this->min_spend_cents !== null && $paid < $this->min_spend_cents) {
            return [0, 0];
        }
        $sum = function (int $percent) use ($normal, $happyHour, $happyHourPercent, $paid): int {
            $reward = intdiv($normal * max(0, $percent) + 50, 100) + intdiv($happyHour * $happyHourPercent + 50, 100);

            return min($paid, $this->max_cents !== null ? min($reward, (int) $this->max_cents) : $reward);
        };
        $level1 = $sum((int) $this->percent);

        return [$level1, $this->hasLevel2() ? min($level1, $sum((int) $this->percent_2)) : 0];
    }

    /** Keypad and cash have their own reward (Brian, 2026-12-15: "make it settable"); none set = the touch screen's. */
    public function hasOwnKeypadReward(): bool
    {
        return $this->keypad_percent !== null || $this->keypad_fixed_cents !== null
            || $this->keypad_percent_2 !== null || $this->keypad_fixed_cents_2 !== null;
    }

    /**
     * These settings as a keypad or cash sale earns them: the same row with the keypad reward in place of the touch
     * screen's, each figure left NULL meaning "as the touch screen". Never saved; type, cap, minimum, days and wait
     * are shared.
     */
    public function forKeypad(): self
    {
        $copy = clone $this;
        foreach (['percent', 'fixed_cents', 'percent_2', 'fixed_cents_2'] as $field) {
            $own = $this->getAttribute('keypad_'.$field);
            if ($own !== null) {
                $copy->setAttribute($field, (int) $own);
            }
        }

        return $copy;
    }
}
