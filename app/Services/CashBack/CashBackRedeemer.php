<?php

namespace App\Services\CashBack;

use App\Models\CashBack;
use App\Models\Vend;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Spending a Cash Back code (plan §3): look it up, hold it for this machine (reserve), settle it from the order's
 * TRADE — or give it back when nothing dropped (Brian, 2026-12-08: "make it like they haven't spent it").
 *
 * The hold is the lock against two machines (or two taps) spending one code: only an open code can be held, in one
 * conditional UPDATE. A TRADE settles the code it names even if its hold lapsed meanwhile (the item already dropped);
 * one naming a code another machine holds now, or a code of another operator group, is a conflict for a person.
 */
final class CashBackRedeemer
{
    public const FOUND = 'found';

    public const NOT_FOUND = 'not_found';

    public const TOO_SOON = 'too_soon';

    public const EXPIRED = 'expired';

    public const USED = 'used';

    public const IN_USE = 'in_use';

    public const LOCKED = 'locked';

    public const NOT_AVAILABLE = 'not_available';

    /** Not a Cash Back code, but a normal voucher has it: the board goes on with it as a voucher (no wrong-code strike). */
    public const VOUCHER = 'voucher';

    public function __construct(private readonly CashBackProgram $program) {}

    /**
     * @return array{result: string, cash_back?: CashBack, usable_from?: Carbon, locked_until?: Carbon}
     */
    public function lookup(Vend $vend, ?string $rawCode): array
    {
        $campaign = $this->program->campaignFor($vend);
        if (! $campaign || ! $this->program->redeems($vend, $campaign)) {
            return ['result' => self::NOT_AVAILABLE];
        }
        $code = CashBackCode::clean($rawCode);
        $now = Carbon::now();
        $row = CashBackCode::isShape($code)
            ? CashBack::query()
                ->where('code', $code)
                // A code lives at most max_expiry_days: nothing older is ever searched.
                ->where('earned_at', '>=', $now->copy()->subDays((int) config('cash_back.max_expiry_days', 60) + 1))
                ->whereIn('operator_id', $this->program->redeemableOperatorIds($campaign))
                ->first()
            : null;

        // A normal voucher goes on as a voucher, even while wrong Cash Back codes lock the box (Brian, 2026-12-11).
        if (! $row && self::isVoucher($rawCode)) {
            return ['result' => self::VOUCHER];
        }
        if ($until = CashBackLockout::lockedUntil($vend)) {
            return ['result' => self::LOCKED, 'locked_until' => $until];
        }
        if (! $row || $row->status === CashBack::STATUS_VOIDED) {
            $lockedUntil = CashBackLockout::wrong($vend);

            return $lockedUntil ? ['result' => self::LOCKED, 'locked_until' => $lockedUntil] : ['result' => self::NOT_FOUND];
        }
        if ($row->status === CashBack::STATUS_REDEEMED || $row->balance_cents <= 0) {
            return ['result' => self::USED, 'cash_back' => $row];
        }
        if ($row->isExpired($now) || $row->valueAt($now) <= 0) {
            return ['result' => self::EXPIRED, 'cash_back' => $row];
        }
        if ($row->isHeld($now) && (int) $row->reserved_vend_id !== (int) $vend->id) {
            return ['result' => self::IN_USE, 'cash_back' => $row];
        }
        if ($row->usable_from->gt($now)) {
            return ['result' => self::TOO_SOON, 'cash_back' => $row, 'usable_from' => $row->usable_from];
        }

        return ['result' => self::FOUND, 'cash_back' => $row];
    }

    /**
     * @return array{result: string, cash_back?: CashBack}
     */
    public function reserve(Vend $vend, ?string $rawCode, int $id): array
    {
        $found = $this->lookup($vend, $rawCode);
        if ($found['result'] !== self::FOUND) {
            return $found;
        }
        if ((int) $found['cash_back']->id !== $id) {
            return ['result' => self::NOT_FOUND];
        }

        $now = Carbon::now();
        $token = Str::random(32);
        $taken = CashBack::query()
            ->whereKey($id)
            ->where('usable_from', '<=', $now)
            ->where(fn ($q) => $q->open($now)
                // This machine asking again (the customer went back and pressed Use once more).
                ->orWhere(fn ($r) => $r->where('status', CashBack::STATUS_RESERVED)->where('reserved_vend_id', $vend->id)
                    ->where('expires_at', '>', $now)->where('balance_cents', '>', 0)))
            ->update([
                'status' => CashBack::STATUS_RESERVED,
                'reserved_vend_id' => $vend->id,
                'reserved_token' => $token,
                'reserved_until' => $now->copy()->addMinutes(max(1, (int) config('cash_back.reserve_minutes', 15))),
                // The amount the customer is shown now; a TRADE after level 1 ended still settles at it.
                'reserved_cents' => $found['cash_back']->valueAt($now),
                'updated_at' => $now,
            ]);

        return $taken === 1
            ? ['result' => self::FOUND, 'cash_back' => CashBack::query()->find($id)]
            : ['result' => self::IN_USE];
    }

    /** The customer backed out: the code is open again. Only the hold this machine was given. */
    public function release(Vend $vend, int $id, ?string $token): bool
    {
        if ($token === null || $token === '') {
            return false;
        }

        return CashBack::query()
            ->whereKey($id)
            ->where('status', CashBack::STATUS_RESERVED)
            ->where('reserved_vend_id', $vend->id)
            ->where('reserved_token', $token)
            ->update([
                'status' => CashBack::STATUS_ACTIVE,
                'reserved_vend_id' => null,
                'reserved_token' => null,
                'reserved_until' => null,
                'reserved_cents' => null,
                'updated_at' => Carbon::now(),
            ]) === 1;
    }

    /**
     * Settles a code from the order that spent it.
     *
     * `dispense`: all | none | part. `failed_share` (part only) = the cents of the Cash Back that paid for the lines
     * that failed (CashBackSales works it out from the lines' prices).
     *
     * @param  array{id: int, token: ?string, used: int, lost: int, dispense: string, failed_share: int,
     *               order_id: string, vend_transaction_id: int}  $r
     * @return string redeemed | restored | partly_restored | released | conflict | unknown | already
     */
    public function settle(Vend $vend, array $r): string
    {
        return DB::transaction(function () use ($vend, $r) {
            /** @var CashBack|null $cb */
            $cb = CashBack::query()->whereKey($r['id'])->lockForUpdate()->first();
            if (! $cb) {
                Log::warning('cash back: TRADE names an unknown code', ['vend' => $vend->code, 'cash_back' => $r['id']]);

                return 'unknown';
            }
            $order = substr($r['order_id'], 0, 64);
            if (((int) $cb->redeemed_vend_id === (int) $vend->id && $cb->redeemed_order_id === $order)
                || $cb->last_failed_order_id === $order) {
                return 'already'; // the same TRADE delivered twice
            }
            if ($cb->status === CashBack::STATUS_VOIDED || $cb->status === CashBack::STATUS_REDEEMED) {
                return 'conflict';
            }

            $now = Carbon::now();
            $token = (string) ($r['token'] ?? '');
            $ownHold = $cb->status === CashBack::STATUS_RESERVED && $token !== '' && hash_equals((string) $cb->reserved_token, $token);
            $heldElsewhere = $cb->isHeld($now) && ! $ownHold;

            if ($r['dispense'] === 'none') {
                // Nothing dropped: as if never spent. Another machine's newer hold is left alone.
                if ($heldElsewhere) {
                    return 'released';
                }
                $cb->forceFill($this->freed($cb, $vend) + [
                    'last_failed_order_id' => $order,
                    'restored_at' => $now,
                ])->save();

                return 'restored';
            }

            $campaign = $this->program->campaignFor($vend);
            // Audit 2026-12-12: a machine with no Cash Back settings spends no code (it used to be let through).
            $foreign = ! $campaign || ! in_array((int) $cb->operator_id, $this->program->redeemableOperatorIds($campaign), true);
            if ($heldElsewhere || $foreign) {
                Log::warning('cash back: TRADE refused', ['vend' => $vend->code, 'cash_back' => $cb->id, 'held_elsewhere' => $heldElsewhere, 'foreign' => $foreign]);

                return 'conflict';
            }

            // What this order could take: the amount its hold was given, else what the code is worth now.
            $balance = $ownHold || (int) $cb->reserved_vend_id === (int) $vend->id
                ? (int) ($cb->reserved_cents ?? $cb->valueAt($now))
                : $cb->valueAt($now);
            $used = max(0, min((int) $r['used'], $balance));
            $lost = max(0, min((int) $r['lost'], $balance - $used));
            $back = $r['dispense'] === 'part' ? max(0, min((int) $r['failed_share'], $used)) : 0;

            $fill = [
                'redeemed_at' => $now,
                'redeemed_vend_id' => $vend->id,
                'redeemed_order_id' => $order,
                'redeemed_vend_transaction_id' => $r['vend_transaction_id'],
                'used_cents' => (int) $cb->used_cents + $used - $back,
                'forfeited_cents' => (int) $cb->forfeited_cents + $lost,
            ];
            if ($back > 0) {
                // Decision 6: the same code comes back holding the failed lines' share; the paid share is refunded as usual.
                // Both levels hold the failed share from now on: it is a fixed amount, not a percent any more.
                $cb->forceFill($fill + $this->freed($cb, $vend) + [
                    'balance_cents' => $back,
                    'balance2_cents' => $cb->balance2_cents !== null ? $back : null,
                    'last_failed_order_id' => $order,
                    'restored_at' => $now,
                ])->save();

                return 'partly_restored';
            }
            $cb->forceFill($fill + [
                'status' => CashBack::STATUS_REDEEMED,
                'balance_cents' => 0,
                'balance2_cents' => $cb->balance2_cents !== null ? 0 : null,
                'reserved_token' => null,
                'reserved_until' => null,
                'reserved_cents' => null,
            ])->save();

            return 'redeemed';
        });
    }

    /** Open again, keeping its use-by date; one already past runs to the end of the next local day (one real chance). */
    private function freed(CashBack $cb, Vend $vend): array
    {
        $now = Carbon::now();
        $expires = $cb->expires_at;
        if ($expires->lte($now)) {
            $expires = CashBackProgram::expiresAt($now, 1, $this->program->timezone($vend));
        }

        return [
            'status' => CashBack::STATUS_ACTIVE,
            'reserved_vend_id' => null,
            'reserved_token' => null,
            'reserved_until' => null,
            'reserved_cents' => null,
            'expires_at' => $expires,
        ];
    }

    /** A normal voucher (or batch voucher item) carries the code as typed. Case-blind, spaces dropped. */
    public static function isVoucher(?string $rawCode): bool
    {
        $typed = preg_replace('/[\s\-]+/', '', (string) $rawCode) ?? '';
        if ($typed === '') {
            return false;
        }
        $forms = array_values(array_unique([$typed, strtoupper($typed), strtolower($typed)]));

        return \App\Models\Voucher::withoutGlobalScopes()->whereIn('code', $forms)->exists()
            || \App\Models\VoucherItem::withoutGlobalScopes()->whereIn('code', $forms)->exists();
    }

    /**
     * Machine payload for one code. `amount_cents` = what it takes off now; with level 2 (Brian, 2026-12-11) the
     * board also shows the other level: `tier` 1 or 2, both amounts and the end of level 1.
     */
    public function payload(CashBack $cb, string $timezone): array
    {
        $now = Carbon::now();
        $two = $cb->tier1_until !== null;

        return [
            'id' => (int) $cb->id,
            'code' => $cb->code,
            'amount_cents' => $cb->valueAt($now),
            'tier' => $cb->inLevel1($now) ? 1 : 2,
            'tier1_cents' => (int) $cb->balance_cents,
            'tier1_until' => $two ? $cb->tier1_until->copy()->setTimezone($timezone)->format('Y-m-d H:i:s') : null,
            'tier2_cents' => $two ? (int) ($cb->balance2_cents ?? 0) : null,
            'usable_from' => $cb->usable_from->copy()->setTimezone($timezone)->format('Y-m-d H:i:s'),
            'expires_at' => $cb->expires_at->copy()->setTimezone($timezone)->format('Y-m-d H:i:s'),
            'expires_on' => $cb->expires_at->copy()->setTimezone($timezone)->format('Y-m-d'),
        ];
    }
}
