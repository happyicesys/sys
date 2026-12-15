<?php

namespace App\Services\CashBack;

use App\Models\CashBack;
use App\Models\Vend;
use App\Models\VendChannelError;
use App\Models\VendTransaction;
use App\Support\DispenseVerdict;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Where a TRADE meets the Cash Back ledger. The big board (app `cash_back.min_vending_apk_version`+) adds top-level
 * blocks to a touchscreen order's TRADE:
 *
 *   earned: "CB":  {"code":"kkkr5q","t":"202612111513","cents":300,"cents2":120,"cfg":"20261208093000"}
 *   spent:  "CBR": {"id":<cash back id>,"token":"…","used":<cents taken off>,"lost":<cents left unused>}
 *
 * Money: the sale row already holds what was paid after Cash Back (`amount`), so sales and GP need nothing here.
 * `meta_json.cash_back` holds what happened, for the page and the sale's badge. Never throws: the sale is committed.
 */
final class CashBackSales
{
    public function __construct(
        private readonly CashBackIssuer $issuer,
        private readonly CashBackRedeemer $redeemer,
    ) {}

    public function fromTrade(Vend $vend, VendTransaction $sale, ?array $frame): void
    {
        $cb = $frame['CB'] ?? null;
        $cbr = $frame['CBR'] ?? null;
        if (! is_array($cb) && ! is_array($cbr)) {
            return;
        }

        // Spending and earning are kept apart: one failing never stops the other (an order may do both since 2026-12-12).
        $meta = [];
        if (is_array($cbr) && (int) ($cbr['id'] ?? 0) > 0) {
            try {
                $meta['spent'] = $this->spend($vend, $sale, $cbr);
            } catch (\Throwable $e) {
                report($e);
            }
        }
        if (is_array($cb)) {
            try {
                $earned = $this->issuer->earn($vend, $sale, $cb, is_array($cbr));
                $meta['earned'] = $earned ? array_filter([
                    'id' => $earned->id, 'code' => $earned->code, 'cents' => $earned->amount_cents, 'status' => $earned->status,
                    'full' => $this->issuer->lastFullCents, 'void_reason' => $earned->void_reason,
                    // Keypad / cash code (Brian 2026-12-15): Sales Transactions labels it and filters on it.
                    // Keypad / cash (2026-12-15) or smart freezer (2026-12-16): Sales Transactions labels it.
                    'src' => $earned->source !== \App\Models\CashBackCampaign::SOURCE_TOUCH ? $earned->source : null,
                ], fn ($v) => $v !== null) : null;
            } catch (\Throwable $e) {
                report($e);
            }
        }
        try {
            $this->stamp($sale, array_filter($meta, fn ($v) => $v !== null));
        } catch (\Throwable $e) {
            report($e);
        }
        // A freezer whose T05 charge was decided before this TRADE arrived (an offline board): the code follows it now.
        $audit = (array) (((array) $sale->meta_json)['audit'] ?? []);
        if ($vend->isSmartFreezer() && isset($audit['charged_cents'])) {
            $this->followFreezerCharge($sale, (int) $audit['charged_cents']);
        }
    }

    /**
     * Decision 3: a code nobody has spent is void once its order is refunded in full. A code already (partly) spent
     * is left alone and logged for a person. Never throws.
     */
    public function voidForRefundedSale(?VendTransaction $sale, string $source): void
    {
        try {
            $this->voidUnspent($sale, $source);
        } catch (\Throwable $e) {
            report($e); // never in the way of the refund being recorded
        }
    }

    private function voidUnspent(?VendTransaction $sale, string $source): void
    {
        if (! $sale || ! $sale->vend_id || ! $sale->order_id) {
            return;
        }
        $cb = CashBack::query()->where('vend_id', $sale->vend_id)->where('order_id', substr((string) $sale->order_id, 0, 64))->first();
        if (! $cb || ! in_array($cb->status, [CashBack::STATUS_ACTIVE, CashBack::STATUS_RESERVED], true)) {
            return;
        }
        if ((int) $cb->used_cents > 0) {
            Log::warning('cash back: its order was refunded after the code was used', ['cash_back' => $cb->id, 'source' => $source]);

            return;
        }
        // Brian 2026-12-12: a basket that dropped in part already earned on what came out; a refund of the rest (the
        // only refund we can record: no amount) leaves that code as it is.
        if ($sale->is_multiple && $this->issuer->dropShare($sale)[0] === 'part') {
            Log::info('cash back: refund on a basket that dropped in part, code kept at its dropped share', ['cash_back' => $cb->id, 'source' => $source]);

            return;
        }
        $cb->forceFill([
            'status' => CashBack::STATUS_VOIDED,
            'voided_at' => Carbon::now(),
            'void_reason' => 'Order refunded ('.$source.')',
            'reserved_token' => null,
            'reserved_until' => null,
        ])->save();
    }

    /** @return array<string, mixed> */
    private function spend(Vend $vend, VendTransaction $sale, array $cbr): array
    {
        $used = max(0, (int) ($cbr['used'] ?? 0));
        [$dispense, $failedShare] = $this->dispense($sale, $used);
        // Testing Mode on a freezer spends nothing: the code is let go as if nothing dropped.
        if (\App\Support\FreezerTestSale::is($sale)) {
            [$dispense, $failedShare] = ['none', 0];
        }
        // A freezer's T05 charge is decided later: what the code held before, so a hold released at $0 can give it back.
        $before = $vend->isSmartFreezer()
            ? CashBack::query()->find((int) $cbr['id'], ['id', 'balance_cents', 'balance2_cents', 'expires_at'])
            : null;
        $outcome = $this->redeemer->settle($vend, [
            'id' => (int) $cbr['id'],
            'token' => isset($cbr['token']) ? (string) $cbr['token'] : null,
            'used' => $used,
            'lost' => max(0, (int) ($cbr['lost'] ?? 0)),
            'dispense' => $dispense,
            'failed_share' => $failedShare,
            'order_id' => (string) $sale->order_id,
            'vend_transaction_id' => (int) $sale->id,
        ]);
        if (in_array($outcome, ['conflict', 'unknown'], true)) {
            Log::warning('cash back: TRADE could not spend its code', ['vend' => $vend->code, 'order' => $sale->order_id, 'cash_back' => $cbr['id'], 'outcome' => $outcome]);
        }

        // Brian 2026-12-12: Sales Transactions shows where the code came from (its code, its order, its machine).
        $origin = CashBack::query()->with('vend:id,code,code_prefix')
            ->find((int) $cbr['id'], ['id', 'code', 'order_id', 'vend_id', 'vend_transaction_id', 'amount_cents', 'earned_at']);
        $tz = $this->issuer->timezoneOf($vend);
        if ($origin && in_array($outcome, ['redeemed', 'partly_restored'], true)) {
            // and the other way: the order that earned the code shows where it was used
            $this->stampOrigin($origin, ['used_order' => (string) $sale->order_id, 'used_vend' => $vend->codeLabel(),
                'used_vend_code' => (string) $vend->code, 'used_date' => Carbon::now()->setTimezone($tz)->toDateString()]);
        }

        return array_filter([
            'id' => (int) $cbr['id'], 'used' => $used, 'lost' => max(0, (int) ($cbr['lost'] ?? 0)), 'outcome' => $outcome,
            'code' => $origin?->code, 'from_order' => $origin?->order_id, 'from_vend' => $origin?->vend?->codeLabel(),
            'from_vend_code' => $origin?->vend ? (string) $origin->vend->code : null,
            'from_date' => $origin?->earned_at?->copy()->setTimezone($tz)->toDateString(),
            'earned_cents' => $origin?->amount_cents,
            'was1' => $before && $outcome === 'redeemed' ? (int) $before->balance_cents : null,
            'was2' => $before && $outcome === 'redeemed' && $before->balance2_cents !== null ? (int) $before->balance2_cents : null,
        ], fn ($v) => $v !== null);
    }

    /** Why a freezer code was voided when its charge was released: the reason a later charge reverses. */
    public const FREEZER_RELEASED = 'Freezer charge released';

    /**
     * A smart freezer's T05 charge was decided after its TRADE (AI match, a person, a release) or money went back
     * (CardRefundService). Cash Back follows the money (Brian 2026-12-16, CASH_BACK_FREEZER_PLAN_2026-12-16.md):
     *
     * - the code this sale EARNED, while nobody has spent any of it, is worth its share of what was finally paid:
     *   void at $0, scaled down when less was charged than at the TRADE, never above what it was issued at. Always
     *   worked out from the issued amounts, so a second decision (a correction) lands on the same figure.
     * - the code this sale SPENT comes back whole when the hold is released at $0 (nothing was bought), as a vend
     *   where nothing dropped does. Any charge above $0 keeps it spent, and so does a refund after the charge
     *   (`$giveBackSpent` false: the same rule as a refunded vending sale, decision 3).
     *
     * Never throws: the charge is already written.
     */
    public function followFreezerCharge(VendTransaction $sale, int $finalCents, bool $giveBackSpent = true): void
    {
        try {
            $this->followEarned($sale, max(0, $finalCents));
            if ($giveBackSpent && $finalCents <= 0) {
                $this->giveBackSpent($sale);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function followEarned(VendTransaction $sale, int $final): void
    {
        if (! $sale->vend_id || ! $sale->order_id) {
            return;
        }
        DB::transaction(function () use ($sale, $final) {
            $cb = CashBack::query()->where('vend_id', $sale->vend_id)
                ->where('order_id', substr((string) $sale->order_id, 0, 64))->lockForUpdate()->first();
            if (! $cb || (int) $cb->used_cents > 0 || $cb->status === CashBack::STATUS_REDEEMED) {
                return;
            }
            $ours = $cb->status === CashBack::STATUS_VOIDED && $cb->void_reason === self::FREEZER_RELEASED;
            if ($cb->status === CashBack::STATUS_VOIDED && ! $ours) {
                return; // voided for another reason (clock, refund): a charge never brings it back
            }
            if ($cb->status === CashBack::STATUS_RESERVED) {
                Log::warning('cash back: freezer charge decided while its code is held on a machine, left as it is', ['cash_back' => $cb->id, 'final' => $final]);

                return;
            }
            $paid = max(1, (int) $cb->paid_cents);
            $scale = fn (?int $issued) => $issued === null ? null
                : ($final >= $paid ? $issued : intdiv($issued * $final, $paid));
            $one = (int) $scale((int) $cb->amount_cents);
            $two = $scale($cb->amount2_cents === null ? null : (int) $cb->amount2_cents);
            $two = $two === null ? null : min($two, $one);
            if ($one <= 0) {
                if (! $ours) {
                    $cb->forceFill([
                        'status' => CashBack::STATUS_VOIDED, 'voided_at' => Carbon::now(), 'void_reason' => self::FREEZER_RELEASED,
                        'balance_cents' => 0, 'balance2_cents' => $cb->balance2_cents === null ? null : 0,
                    ])->save();
                    Log::info('cash back: freezer charge released, code voided', ['cash_back' => $cb->id]);
                }

                return;
            }
            $fill = ['balance_cents' => $one, 'balance2_cents' => $two];
            if ($ours) {
                $fill += ['status' => CashBack::STATUS_ACTIVE, 'voided_at' => null, 'void_reason' => null];
            }
            $cb->forceFill($fill);
            if ($cb->isDirty()) {
                $cb->save();
                Log::info('cash back: freezer code follows its final charge', ['cash_back' => $cb->id, 'paid' => $paid, 'final' => $final, 'balance' => $one, 'balance2' => $two]);
            }
        });
    }

    private function giveBackSpent(VendTransaction $sale): void
    {
        $meta = is_array($sale->meta_json) ? $sale->meta_json : (json_decode((string) $sale->meta_json, true) ?: []);
        $spent = $meta['cash_back']['spent'] ?? null;
        if (! is_array($spent) || ($spent['outcome'] ?? null) !== 'redeemed' || ! isset($spent['was1'])) {
            return;
        }
        $order = substr((string) $sale->order_id, 0, 64);
        $done = DB::transaction(function () use ($spent, $order, $sale) {
            $cb = CashBack::query()->whereKey((int) $spent['id'])->lockForUpdate()->first();
            if (! $cb || $cb->status !== CashBack::STATUS_REDEEMED || $cb->redeemed_order_id !== $order
                || (int) $cb->redeemed_vend_id !== (int) $sale->vend_id) {
                return false;
            }
            $now = Carbon::now();
            $vend = Vend::withoutGlobalScopes()->find($sale->vend_id);
            $expires = $cb->expires_at;
            if ($expires->lte($now) && $vend) {
                $expires = CashBackProgram::expiresAt($now, 1, app(CashBackProgram::class)->timezone($vend));
            }
            $cb->forceFill([
                'status' => CashBack::STATUS_ACTIVE,
                'balance_cents' => (int) $spent['was1'],
                'balance2_cents' => isset($spent['was2']) ? (int) $spent['was2'] : $cb->balance2_cents,
                'used_cents' => max(0, (int) $cb->used_cents - (int) ($spent['used'] ?? 0)),
                'forfeited_cents' => max(0, (int) $cb->forfeited_cents - (int) ($spent['lost'] ?? 0)),
                'redeemed_at' => null, 'redeemed_vend_id' => null, 'redeemed_order_id' => null, 'redeemed_vend_transaction_id' => null,
                'last_failed_order_id' => $order, 'restored_at' => $now, 'expires_at' => $expires,
            ])->save();

            return true;
        });
        if ($done) {
            $meta['cash_back']['spent']['outcome'] = 'restored';
            $meta['cash_back']['spent']['restored_by'] = 'freezer_release';
            $sale->forceFill(['meta_json' => $meta])->saveQuietly();
            Log::info('cash back: freezer hold released, the code it spent is back', ['cash_back' => $spent['id'], 'order' => $order]);
        }
    }

    /** Adds where the code was used to the earning sale's own Cash Back record (Sales Transactions links it). */
    private function stampOrigin(CashBack $origin, array $used): void
    {
        $sale = $origin->vend_transaction_id ? VendTransaction::withoutGlobalScopes()->find($origin->vend_transaction_id) : null;
        if (! $sale) {
            return;
        }
        $meta = is_array($sale->meta_json) ? $sale->meta_json : (json_decode((string) $sale->meta_json, true) ?: []);
        if (! isset($meta['cash_back']['earned']) || ! is_array($meta['cash_back']['earned'])) {
            return;
        }
        $meta['cash_back']['earned'] = array_merge($meta['cash_back']['earned'], $used);
        $sale->forceFill(['meta_json' => $meta])->saveQuietly();
    }

    /**
     * all | none | part, and for part the Cash Back cents that paid for the failed lines: what was used × the failed
     * lines' price ÷ every line's price ($3.20 basket, $1.60 used, one $1.60 line failed → $0.80 back).
     *
     * @return array{0: string, 1: int}
     */
    private function dispense(VendTransaction $sale, int $used): array
    {
        if (! $sale->is_multiple) {
            $code = $sale->vend_channel_error_id ? VendChannelError::query()->whereKey($sale->vend_channel_error_id)->value('code') : null;

            return [DispenseVerdict::isDispensed($code) ? 'all' : 'none', 0];
        }
        $lines = DB::table('vend_transaction_items')->where('vend_transaction_id', $sale->id)
            ->get(['vend_channel_error_code', 'unit_price_amount']);
        if ($lines->isEmpty()) {
            return ['all', 0];
        }
        $failed = $lines->reject(fn ($l) => DispenseVerdict::isDispensed($l->vend_channel_error_code));
        if ($failed->isEmpty()) {
            return ['all', 0];
        }
        if ($failed->count() === $lines->count()) {
            return ['none', 0];
        }
        $total = (int) $lines->sum(fn ($l) => (int) $l->unit_price_amount);
        $failedValue = (int) $failed->sum(fn ($l) => (int) $l->unit_price_amount);
        $share = $total > 0 ? intdiv($used * $failedValue + intdiv($total, 2), $total) : 0;

        return ['part', $share];
    }

    private function stamp(VendTransaction $sale, array $meta): void
    {
        if ($meta === []) {
            return;
        }
        $current = is_array($sale->meta_json) ? $sale->meta_json : (json_decode((string) $sale->meta_json, true) ?: []);
        $current['cash_back'] = $meta;
        $sale->forceFill(['meta_json' => $current])->saveQuietly();
    }
}
