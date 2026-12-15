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
                    'src' => $earned->source === \App\Models\CashBackCampaign::SOURCE_KEYPAD ? $earned->source : null,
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
        ], fn ($v) => $v !== null);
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
