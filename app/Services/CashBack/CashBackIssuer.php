<?php

namespace App\Services\CashBack;

use App\Models\CashBack;
use App\Models\CashBackCampaign;
use App\Models\PaymentMethod;
use App\Models\Vend;
use App\Models\VendChannelError;
use App\Models\VendTransaction;
use App\Support\DispenseVerdict;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Writes the Cash Back a paid order earned, from its TRADE's `CB` block (plan §2). The board computed the amount
 * and printed the code; mark1 checks both:
 *
 * - QR or card (cash only where switched on, below). An order that spent Cash Back earns too, on what was paid after it (Brian,
 *   2026-12-12, replacing decision 4 "no chains"); `amount` is already the sum after the code.
 * - The amount: mark1 recomputes it from the saved settings. What the customer was shown stands while it is no more
 *   than half of what was paid and not over the cap (decision 2); anything else is cut to mark1's figure and logged.
 * - The code must be the one CashBackCode gives for this machine and the sale minute the TRADE names (`t`). A time in
 *   the future (more than the allowed skew) or older than any code can live is a board clock gone wrong: written
 *   voided, so staff can still find it.
 * - Level 2 (Brian, 2026-12-11): `cents2`, kept while above 0 and not over level 1, else mark1's own figure.
 * - Once per (machine, order) and once per (machine, sale minute): a TRADE delivered twice writes nothing new.
 * - Happy Hour items earn nothing (Brian, 2026-12-12): the amount is worked out on what was paid for the other items
 *   only, and never more than that figure. A single Happy Hour item earns no Cash Back at all.
 * - Except at their own percent (Brian, 2026-12-23: 5%, the same at both levels, so a customer who buys at Happy Hour
 *   still gets a next code): `hhp` in the CB is the percent the app worked with (big board 335+, freezer 72+). An app
 *   that sends none showed the customer a figure without Happy Hour, so the older rule above stands for it.
 * - Keypad and cash (Brian, 2026-12-15, app 334+): a `CB` with `src` keypad is accepted only on a keypad sale
 *   (`interface_type` 0) of a machine whose settings switch keypad earning on. It
 *   earns the keypad reward (`CashBackCampaign::forKeypad`) and is written with `source` keypad, so every figure
 *   keeps it apart from the touch screen.
 * - Cash on the touch screen (Brian, 2026-12-26, app 337+): earns the touch screen's reward, `source` touch on the cash
 *   rail, where the same switch is on ({@see CashBackProgram::earnsOnTouchCash}).
 * - Smart freezer (Brian, 2026-12-16, freezer app 71+): written with `source` freezer and counted apart. On a T05 card
 *   sale `amount` at TRADE time is the hold's cart; the code then follows the final charge
 *   ({@see CashBackSales::followFreezerCharge}). A Testing Mode sale (`TEST`) earns nothing.
 */
final class CashBackIssuer
{
    /** The full amount the last earn() scaled down from (a basket that dropped in part), else null. */
    public ?int $lastFullCents = null;

    public function __construct(private readonly CashBackProgram $program) {}

    /**
     * @param  array{code?: mixed, t?: mixed, cents?: mixed, cents2?: mixed, cfg?: mixed, hh?: mixed, hhp?: mixed}  $cb
     * @param  bool  $orderSpentCashBack  kept for the log only: since 2026-12-12 such an order earns too
     */
    public function earn(Vend $vend, VendTransaction $sale, array $cb, bool $orderSpentCashBack): ?CashBack
    {
        $this->lastFullCents = null;
        $campaign = $this->program->campaignFor($vend);
        $context = ['vend' => $vend->code, 'order' => $sale->order_id];
        if (! $campaign) {
            Log::warning('cash back: TRADE carries CB but the machine has no Cash Back settings', $context);

            return null;
        }
        // Audit 2026-12-12: mark1 checks its own switches too, not only the board's copy of them. A board re-reads its
        // settings only at start or on a nudge, so one still showing "earn" after the campaign was switched off, the
        // trial list changed or the machine was excluded must not get its code written.
        if (! $this->program->earns($vend, $campaign)) {
            Log::warning('cash back: TRADE carries CB but this machine may not earn now', $context + ['reason' => CashBackProgram::boardReason($vend) ?? ($campaign->is_active ? 'excluded' : 'campaign off')]);

            return null;
        }
        // Testing Mode on a freezer (TRADE `TEST`, $0.20 units) is not a real sale: it earns nothing.
        if (\App\Support\FreezerTestSale::is($sale)) {
            Log::info('cash back: a Testing Mode sale earns no Cash Back', $context);

            return null;
        }
        $freezer = $vend->isSmartFreezer();
        $keypad = ! $freezer && self::isKeypad($cb);
        if ($keypad) {
            $context['src'] = CashBackCampaign::SOURCE_KEYPAD;
            if ((int) $sale->interface_type !== 0) {
                Log::warning('cash back: a keypad code on an order that was not made on the keypad', $context);

                return null;
            }
            if (! $this->program->earnsOnKeypad($vend, $campaign)) {
                Log::warning('cash back: keypad code, but keypad sales do not earn on this machine now', $context);

                return null;
            }
        } elseif (! $freezer && (int) $sale->interface_type === 0) {
            // A touch-screen code on a keypad order: the board never splices one there. Logged, still settled as before.
            Log::warning('cash back: a touch-screen code on a keypad order', $context);
        }
        $touchCash = ! $keypad && ! $freezer && (int) $sale->interface_type !== 0 && $this->program->earnsOnTouchCash($vend, $campaign);
        $rail = $this->rail($sale, $keypad || $touchCash);
        if ($rail === null) {
            Log::warning('cash back: only QR and card orders earn Cash Back (cash: only where its switch is on)', $context);

            return null;
        }
        // The reward the screen worked out with: the keypad's own, else the touch screen's.
        $rewards = $keypad ? $campaign->forKeypad() : $campaign;
        $paid = max(0, (int) $sale->amount);
        $happyHour = $this->happyHourCentsFor($sale, $cb, $paid);
        if ($orderSpentCashBack) {
            $context['spent_cash_back'] = true;
        }
        $hhPercent = self::boardHappyHourPercent($cb, $rewards);
        [$mark1, $mark1Level2] = $rewards->rewardsFor($paid, $happyHour, $hhPercent);
        $earning = $hhPercent > 0 ? $paid : max(0, $paid - $happyHour);
        $shown = (int) ($cb['cents'] ?? 0);
        $amount = $this->settle($shown, $mark1, $earning, $campaign->max_cents);
        if ($happyHour > 0) {
            // The board leaves its Happy Hour items out too, or counts them at their own percent; one that did not is
            // held to mark1's figure.
            $amount = min($amount, $mark1);
            $context['happy_hour_cents'] = $happyHour;
            $context['happy_hour_percent'] = $hhPercent;
        }
        if ($amount !== $shown) {
            Log::warning('cash back: the board showed another amount than mark1 allows', $context + ['shown' => $shown, 'mark1' => $mark1, 'kept' => $amount, 'cfg' => $cb['cfg'] ?? null]);
        }
        if ($amount <= 0) {
            return null;
        }
        // Level 2 (Brian, 2026-12-11): what the screen showed stands while it is above 0 and no more than level 1.
        $amount2 = null;
        if ($campaign->hasLevel2()) {
            $shown2 = (int) ($cb['cents2'] ?? 0);
            $amount2 = ($shown2 > 0 && $shown2 <= $amount) ? $shown2 : min($amount, $mark1Level2);
            if ($happyHour > 0) {
                $amount2 = min($amount2, $mark1Level2);
            }
            if ($amount2 !== $shown2) {
                Log::warning('cash back: the board showed another level-2 amount than mark1 allows', $context + ['shown' => $shown2, 'kept' => $amount2]);
            }
            $amount2 = $amount2 > 0 ? $amount2 : null;
        }

        // The code is the board's sale minute + this machine, shuffled (CashBackCode): mark1 works it out again.
        $code = CashBackCode::clean(isset($cb['code']) ? (string) $cb['code'] : '');
        $tz = $this->program->timezone($vend);
        $saleLocal = CashBackCode::saleTime($cb['t'] ?? null, $tz);
        if ($saleLocal === null || CashBackCode::machineNo((int) $vend->id) === null
            || ! hash_equals(CashBackCode::for((int) $vend->id, $saleLocal), $code)) {
            Log::warning('cash back: TRADE carries a code that is not this machine\'s', $context + ['code' => $code, 't' => $cb['t'] ?? null]);

            return null;
        }
        // Brian 2026-12-12: Cash Back is earned on what dropped. Nothing dropped = the code is void; a basket that dropped
        // in part earns on the items that came out only (the screen showed the full amount before the drop), each line
        // weighing what it earns: Happy Hour lines at their own percent, or nothing.
        $percent = $hhPercent > 0 ? (int) $rewards->percent : 1;
        [$drop, $okCents, $allCents] = $this->dropShare($sale, $percent, $hhPercent);
        $fullAmount = $amount;
        $voidReason = null;
        if ($drop === 'none') {
            $voidReason = 'No item dropped';
        } elseif ($drop === 'part' && $allCents > 0 && $okCents < $allCents) {
            $amount = intdiv($amount * $okCents + intdiv($allCents, 2), $allCents);
            if ($amount2 !== null) {
                [, $ok2, $all2] = $this->dropShare($sale, $hhPercent > 0 ? (int) $rewards->percent_2 : 1, $hhPercent);
                $amount2 = $all2 > 0 ? min($amount, intdiv($amount2 * $ok2 + intdiv($all2, 2), $all2)) : 0;
                $amount2 = $amount2 > 0 ? $amount2 : null;
            }
            if ($amount <= 0) {
                $amount = $fullAmount;
                $voidReason = 'No Cash Back item dropped';
            }
        }
        if ($amount !== $fullAmount || $voidReason !== null) {
            $context += ['drop' => $drop, 'full' => $fullAmount, 'kept' => $amount, 'void' => $voidReason];
            Log::info('cash back: earned on what dropped', $context);
        }

        $earnedAt = $saleLocal->copy()->setTimezone((string) config('app.timezone'));
        $now = Carbon::now();
        $skewHours = max(1, (int) config('cash_back.max_clock_skew_hours', 24));
        $tooNew = $earnedAt->gt($now->copy()->addHours($skewHours));
        $tooOld = $earnedAt->lt($now->copy()->subDays((int) config('cash_back.max_expiry_days', 60)));
        if ($voidReason === null && ($tooNew || $tooOld)) {
            $voidReason = 'Machine clock wrong: code time '.$earnedAt->toDateTimeString();
        }
        $void = $voidReason !== null;
        $tier1Until = CashBackProgram::expiresAt($earnedAt, (int) $campaign->expiry_days, $tz);
        $expiresAt = $amount2 !== null ? CashBackProgram::expiresAt($earnedAt, (int) $campaign->expiry_days_2, $tz) : $tier1Until;

        try {
            $row = CashBack::query()->create([
                'operator_id' => (int) $vend->operator_id,
                'cash_back_campaign_id' => $campaign->id,
                'vend_id' => $vend->id,
                'order_id' => substr((string) $sale->order_id, 0, 64),
                'vend_transaction_id' => $sale->id,
                'code' => $code,
                'amount_cents' => $amount,
                'balance_cents' => $void ? 0 : $amount,
                'amount2_cents' => $amount2,
                'balance2_cents' => $void ? ($amount2 === null ? null : 0) : $amount2,
                'paid_cents' => $paid,
                'pay_rail' => $rail,
                'source' => $freezer ? CashBackCampaign::SOURCE_FREEZER
                    : ($keypad ? CashBackCampaign::SOURCE_KEYPAD : CashBackCampaign::SOURCE_TOUCH),
                'earned_at' => $earnedAt,
                'usable_from' => $earnedAt->copy()->addMinutes(max(0, (int) $campaign->wait_minutes)),
                'tier1_until' => $amount2 !== null ? $tier1Until : null,
                'expires_at' => $expiresAt,
                'status' => $void ? CashBack::STATUS_VOIDED : CashBack::STATUS_ACTIVE,
                'voided_at' => $void ? $now : null,
                'void_reason' => $voidReason,
            ]);
        } catch (UniqueConstraintViolationException) {
            // The same TRADE again (outbox replay), or a second order in the same minute on this machine (the board
            // moves such a code to the next free minute, so this one is a board fault).
            $same = CashBack::query()->where('vend_id', $vend->id)->where('order_id', substr((string) $sale->order_id, 0, 64))->first();
            if (! $same) {
                Log::warning('cash back: code already taken by another order on this machine', $context + ['code' => $code]);
            }

            return $same;
        }
        if ($void) {
            Log::warning('cash back: code written voided', $context + ['code' => $code, 'reason' => $voidReason]);
        }
        // Not stored on the code: what the screen showed before a part basket was scaled, for the sale's own record.
        $this->lastFullCents = $amount !== $fullAmount ? $fullAmount : null;

        return $row;
    }

    /**
     * The percent this sale's Happy Hour items earn: what the app worked with (`hhp`), never above the setting now.
     * 0 = the app is older than 335 / 72 or worked without it, so its Happy Hour items earn nothing.
     */
    public static function boardHappyHourPercent(array $cb, CashBackCampaign $rewards): int
    {
        $board = isset($cb['hhp']) && is_numeric($cb['hhp']) ? (int) $cb['hhp'] : 0;

        return max(0, min($board, $rewards->happyHourPercent()));
    }

    /**
     * The Happy Hour cents of a sale, which earn their own percent or nothing. The board (331, 2026-12-12) sends what
     * its cart charged for them as `hh`: mark1 cannot always tell, because a basket's items only get their promo price back when they add up to
     * what was paid, which a Cash Back code or any other discount stops. An older board sends no `hh`, and a board
     * saying 0 for a sale mark1 tagged as Happy Hour is overruled: mark1's own figure then.
     */
    public function happyHourCentsFor(VendTransaction $sale, array $cb, int $paid): int
    {
        $own = $this->happyHourCents($sale);
        $board = isset($cb['hh']) && is_numeric($cb['hh']) ? (int) $cb['hh'] : null;
        if ($board !== null && $board > 0) {
            return min($board, $paid);
        }

        return $own;
    }

    /**
     * What this sale took for its Happy Hour items, cents, read after HappyHourSales tagged it (it runs first): a
     * single sale tagged with a slot is all Happy Hour; in a basket, the tagged items at the price they were charged.
     */
    public function happyHourCents(VendTransaction $sale): int
    {
        $row = DB::table('vend_transactions')->where('id', $sale->id)->first(['is_multiple', 'amount', 'happy_hour_slot_id']);
        if (! $row) {
            return 0;
        }
        if (! $row->is_multiple) {
            return $row->happy_hour_slot_id ? max(0, (int) $row->amount) : 0;
        }

        return max(0, (int) DB::table('vend_transaction_items')->where('vend_transaction_id', $sale->id)
            ->whereNotNull('happy_hour_slot_id')->sum('unit_price_amount'));
    }

    /**
     * What dropped, for earning: all | none | part, with the weight of the lines that came out and of those ordered (a
     * part basket's code is scaled by their ratio). A line weighs its price times what it earns: `$percent`, or
     * `$happyHourPercent` for a Happy Hour one (0 = it earns nothing). A single sale reads its own channel error; a
     * basket its lines. No lines written (an old TRADE shape) counts as all.
     *
     * @return array{0: string, 1: int, 2: int}
     */
    public function dropShare(VendTransaction $sale, int $percent = 1, int $happyHourPercent = 0): array
    {
        if (! $sale->is_multiple) {
            $code = $sale->vend_channel_error_id ? VendChannelError::query()->whereKey($sale->vend_channel_error_id)->value('code') : null;

            return [DispenseVerdict::isDispensed($code) ? 'all' : 'none', 0, 0];
        }
        $lines = DB::table('vend_transaction_items')->where('vend_transaction_id', $sale->id)
            ->get(['vend_channel_error_code', 'unit_price_amount', 'happy_hour_slot_id']);
        if ($lines->isEmpty()) {
            return ['all', 0, 0];
        }
        $ok = $lines->filter(fn ($l) => DispenseVerdict::isDispensed($l->vend_channel_error_code));
        if ($ok->isEmpty()) {
            return ['none', 0, 0];
        }
        if ($ok->count() === $lines->count()) {
            return ['all', 0, 0];
        }
        $earns = fn ($l) => max(0, (int) $l->unit_price_amount) * ($l->happy_hour_slot_id === null ? $percent : $happyHourPercent);

        return ['part', (int) $ok->sum($earns), (int) $lines->sum($earns)];
    }

    /** The machine operator's clock (dates on Sales Transactions links). */
    public function timezoneOf(Vend $vend): string
    {
        return $this->program->timezone($vend);
    }

    /** Decision 2: keep what the screen showed while it is sane, else mark1's own figure. */
    public function settle(int $shown, int $mark1, int $paid, ?int $capCents): int
    {
        $sane = $shown > 0 && $shown <= intdiv($paid, 2) && ($capCents === null || $shown <= $capCents);

        return $sane ? $shown : $mark1;
    }

    /** The TRADE's `CB` came from a keypad sale (`src` keypad, app 334+); no `src` = the touch screen. */
    public static function isKeypad(array $cb): bool
    {
        return ($cb['src'] ?? null) === CashBackCampaign::SOURCE_KEYPAD;
    }

    /** qr | card | cash (only where cash earns), or null for anything that earns nothing (a free vend). */
    private function rail(VendTransaction $sale, bool $cashEarns): ?string
    {
        $method = $sale->payment_method_id ? PaymentMethod::query()->find($sale->payment_method_id) : null;
        if (! $method) {
            return null;
        }
        if ($method->payment_gateway_id) {
            return CashBack::RAIL_QR;
        }

        if ((int) $method->code === PaymentMethod::CODE_CARD_TERMINAL) {
            return CashBack::RAIL_CARD;
        }

        return $cashEarns && (int) $method->code === PaymentMethod::CODE_CASH ? CashBack::RAIL_CASH : null;
    }
}
