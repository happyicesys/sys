<?php

namespace App\Services\CashBack;

use App\Models\CashBack;
use App\Models\PaymentMethod;
use App\Models\Vend;
use App\Models\VendTransaction;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Writes the Cash Back a paid order earned, from its TRADE's `CB` block (plan §2). The board computed the amount
 * and printed the code; mark1 checks both:
 *
 * - QR or card only (cash earns nothing), never on an order that itself spent Cash Back (decision 4: no chains).
 * - The amount: mark1 recomputes it from the saved settings. What the customer was shown stands while it is no more
 *   than half of what was paid and not over the cap (decision 2); anything else is cut to mark1's figure and logged.
 * - The code must be the one CashBackCode gives for this machine and the sale minute the TRADE names (`t`). A time in
 *   the future (more than the allowed skew) or older than any code can live is a board clock gone wrong: written
 *   voided, so staff can still find it.
 * - Level 2 (Brian, 2026-12-11): `cents2`, kept while above 0 and not over level 1, else mark1's own figure.
 * - Once per (machine, order) and once per (machine, sale minute): a TRADE delivered twice writes nothing new.
 */
final class CashBackIssuer
{
    public function __construct(private readonly CashBackProgram $program) {}

    /** @param  array{code?: mixed, t?: mixed, cents?: mixed, cents2?: mixed, cfg?: mixed}  $cb */
    public function earn(Vend $vend, VendTransaction $sale, array $cb, bool $orderSpentCashBack): ?CashBack
    {
        $campaign = $this->program->campaignFor($vend);
        $context = ['vend' => $vend->code, 'order' => $sale->order_id];
        if (! $campaign) {
            Log::warning('cash back: TRADE carries CB but the machine has no Cash Back settings', $context);

            return null;
        }
        if ($orderSpentCashBack) {
            Log::warning('cash back: an order paid with Cash Back earns none (no chains)', $context);

            return null;
        }
        $rail = $this->rail($sale);
        if ($rail === null) {
            Log::warning('cash back: only QR and card orders earn Cash Back', $context);

            return null;
        }
        $paid = max(0, (int) $sale->amount);
        $mark1 = $campaign->rewardFor($paid);
        $shown = (int) ($cb['cents'] ?? 0);
        $amount = $this->settle($shown, $mark1, $paid, $campaign->max_cents);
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
            $amount2 = ($shown2 > 0 && $shown2 <= $amount) ? $shown2 : min($amount, $campaign->reward2For($paid));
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
        $earnedAt = $saleLocal->copy()->setTimezone((string) config('app.timezone'));
        $now = Carbon::now();
        $skewHours = max(1, (int) config('cash_back.max_clock_skew_hours', 24));
        $tooNew = $earnedAt->gt($now->copy()->addHours($skewHours));
        $tooOld = $earnedAt->lt($now->copy()->subDays((int) config('cash_back.max_expiry_days', 60)));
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
                'balance_cents' => $amount,
                'amount2_cents' => $amount2,
                'balance2_cents' => $amount2,
                'paid_cents' => $paid,
                'pay_rail' => $rail,
                'earned_at' => $earnedAt,
                'usable_from' => $earnedAt->copy()->addMinutes(max(0, (int) $campaign->wait_minutes)),
                'tier1_until' => $amount2 !== null ? $tier1Until : null,
                'expires_at' => $expiresAt,
                'status' => ($tooNew || $tooOld) ? CashBack::STATUS_VOIDED : CashBack::STATUS_ACTIVE,
                'voided_at' => ($tooNew || $tooOld) ? $now : null,
                'void_reason' => ($tooNew || $tooOld) ? 'Machine clock wrong: code time '.$earnedAt->toDateTimeString() : null,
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
        if ($tooNew || $tooOld) {
            Log::warning('cash back: code written voided, machine clock wrong', $context + ['code' => $code]);
        }

        return $row;
    }

    /** Decision 2: keep what the screen showed while it is sane, else mark1's own figure. */
    public function settle(int $shown, int $mark1, int $paid, ?int $capCents): int
    {
        $sane = $shown > 0 && $shown <= intdiv($paid, 2) && ($capCents === null || $shown <= $capCents);

        return $sane ? $shown : $mark1;
    }

    /** qr | card, or null for anything that earns nothing (cash, a free vend). */
    private function rail(VendTransaction $sale): ?string
    {
        $method = $sale->payment_method_id ? PaymentMethod::query()->find($sale->payment_method_id) : null;
        if (! $method) {
            return null;
        }
        if ($method->payment_gateway_id) {
            return CashBack::RAIL_QR;
        }

        return (int) $method->code === PaymentMethod::CODE_CARD_TERMINAL ? CashBack::RAIL_CARD : null;
    }
}
