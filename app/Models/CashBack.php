<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One Cash Back code: earned on a paid order, spent once (what is left after a cheaper cart is lost), given back when
 * the order it paid for failed to dispense. An active code past `expires_at` is expired without any job touching it.
 */
class CashBack extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_RESERVED = 'reserved';

    public const STATUS_REDEEMED = 'redeemed';

    public const STATUS_VOIDED = 'voided';

    public const RAIL_QR = 'qr';

    public const RAIL_CARD = 'card';

    /** Cash at the machine: earns only from the keypad (Brian, 2026-12-15); the touch screen takes no cash. */
    public const RAIL_CASH = 'cash';

    protected $fillable = [
        'operator_id', 'cash_back_campaign_id', 'vend_id', 'order_id', 'vend_transaction_id', 'code', 'amount_cents',
        'balance_cents', 'amount2_cents', 'balance2_cents', 'paid_cents', 'pay_rail', 'source', 'earned_at', 'usable_from',
        'tier1_until', 'expires_at', 'status', 'reserved_vend_id', 'reserved_token', 'reserved_until', 'reserved_cents', 'redeemed_at', 'redeemed_vend_id', 'redeemed_order_id',
        'redeemed_vend_transaction_id', 'used_cents', 'forfeited_cents', 'last_failed_order_id', 'restored_at',
        'voided_at', 'voided_by', 'void_reason',
    ];

    protected $casts = [
        'earned_at' => 'datetime',
        'usable_from' => 'datetime',
        'tier1_until' => 'datetime',
        'expires_at' => 'datetime',
        'reserved_until' => 'datetime',
        'redeemed_at' => 'datetime',
        'restored_at' => 'datetime',
        'voided_at' => 'datetime',
        'amount_cents' => 'integer',
        'balance_cents' => 'integer',
        'amount2_cents' => 'integer',
        'balance2_cents' => 'integer',
        'reserved_cents' => 'integer',
        'paid_cents' => 'integer',
        'used_cents' => 'integer',
        'forfeited_cents' => 'integer',
    ];

    public function vend(): BelongsTo
    {
        return $this->belongsTo(Vend::class)->withoutGlobalScopes();
    }

    public function redeemedVend(): BelongsTo
    {
        return $this->belongsTo(Vend::class, 'redeemed_vend_id')->withoutGlobalScopes();
    }

    /** Spendable now or later: active (or held by a hold that lapsed), something left, not past its expiry. */
    public function scopeOpen(Builder $query, ?CarbonInterface $now = null): Builder
    {
        $now ??= Carbon::now();

        return $query->where('expires_at', '>', $now)
            ->where('balance_cents', '>', 0)
            ->where(fn (Builder $q) => $q->where('status', self::STATUS_ACTIVE)
                ->orWhere(fn (Builder $r) => $r->where('status', self::STATUS_RESERVED)->where('reserved_until', '<', $now)));
    }

    public function isExpired(?CarbonInterface $now = null): bool
    {
        return in_array($this->status, [self::STATUS_ACTIVE, self::STATUS_RESERVED], true)
            && $this->expires_at->lte($now ?? Carbon::now());
    }

    /** Level 1 still runs at `$now` (a code without level 2 is level 1 until it expires). */
    public function inLevel1(?CarbonInterface $now = null): bool
    {
        return $this->tier1_until === null || $this->tier1_until->gt($now ?? Carbon::now());
    }

    /** What the code takes off an order at `$now`: level 1's amount, then level 2's (Brian, 2026-12-11). */
    public function valueAt(?CarbonInterface $now = null): int
    {
        return $this->inLevel1($now) ? (int) $this->balance_cents : (int) ($this->balance2_cents ?? 0);
    }

    public function isHeld(?CarbonInterface $now = null): bool
    {
        return $this->status === self::STATUS_RESERVED && $this->reserved_until && $this->reserved_until->gt($now ?? Carbon::now());
    }

    /** What the page shows: active / reserved / redeemed / voided / expired. */
    public function displayStatus(?CarbonInterface $now = null): string
    {
        return $this->isExpired($now) ? 'expired' : $this->status;
    }

    /** Every time the Cash Back page shows (Brian, 2026-12-08): yymmdd hh:ii a, e.g. "261208 05:14 PM". */
    public const SHOWN_AT = 'ymd h:i A';

    /** A moment as the page shows it, in the app timezone; null stays null. */
    public static function shownAt(?\DateTimeInterface $at): ?string
    {
        return $at ? \Illuminate\Support\Carbon::instance($at)->setTimezone((string) config('app.timezone'))->format(self::SHOWN_AT) : null;
    }

    /** The local date of a moment, for the Sales Transactions link of an order (its date filter); null stays null. */
    public static function shownDate(?\DateTimeInterface $at): ?string
    {
        return $at ? \Illuminate\Support\Carbon::instance($at)->setTimezone((string) config('app.timezone'))->format('Y-m-d') : null;
    }

    /**
     * "KKKR5Q": in capitals like every voucher code and with no space, as the board shows them (Brian 2026-12-11: a
     * space in the middle would be keyed in too). Stored lowercase and searched case-blind; older codes as they are.
     */
    public static function grouped(string $code): string
    {
        return strlen($code) === 6 ? strtoupper($code) : $code;
    }
}
