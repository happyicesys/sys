<?php

namespace App\Services\Reconciliation;

use App\Models\Accounting\AccountingDayTotal;
use App\Models\RefundTicket;
use App\Models\VendTransaction;
use App\Services\Sales\TxnRevenueSettlement;
use App\Support\DispenseVerdict;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of accounting_day_totals: one day's money in and out, per operator and
 * payment method, so the GST tab reads a quarter in one small query.
 *
 * Money in = what customers paid and kept paying, never the machine's `revenue` column (a
 * basket sale stores GST 0, so `revenue` overstates; plan section 3 item 1):
 *   - kind `sale`: settled, not refunded, on a live (not testing) machine, with a sale code
 *     (DispenseVerdict) or a basket — the same sales every sales report counts;
 *   - kind `failed_kept`: a single failed vend on a card or QR rail whose money the rail kept
 *     (not refunded). It is still consideration received until a claim pays it back, and that
 *     claim then shows as a manual refund. A failed cash vend is left out (the coins go back), and
 *     so is a failed vend whose kept money a later sale used (retained credit: that sale is
 *     linked by retained_credit_settles_txn_id and already carries the money).
 * Money out = manual refunds paid (PayNow, PayPal, e-wallet / bank transfer), dated the day they
 *   were paid. Automatic refunds already cleared the sale's own row (`is_refunded`), so they are
 *   not counted twice.
 *
 * A day is rebuilt whole (delete + insert in one transaction). It runs in the rollup recipe
 * (RollupRebuilder), so a late TRADE, a NETS sync or the nightly passes keep it current.
 */
class DayTotalsBuilder
{
    public const KIND_FAILED_KEPT = 'failed_kept';

    public const MANUAL_REFUND_METHODS = [
        RefundTicket::METHOD_PAYNOW,
        RefundTicket::METHOD_PAYPAL,
        RefundTicket::METHOD_LOCAL_TRANSFER,
    ];

    public function rebuild(string $day): int
    {
        $date = CarbonImmutable::parse($day)->toDateString();
        $from = $date.' 00:00:00';
        $to = $date.' 23:59:59';
        $now = now();

        $sale = DispenseVerdict::sqlSaleById('vend_transactions.vend_channel_error_id', 'vce.code');
        $rail = TxnRevenueSettlement::railSql();
        $kind = "CASE WHEN ($sale) OR vend_transactions.is_multiple = 1 THEN '".AccountingDayTotal::KIND_SALE."'"
            ." WHEN ($rail) IN ('".TxnRevenueSettlement::RAIL_CARD."', '".TxnRevenueSettlement::RAIL_QR."')"
            .' AND NOT EXISTS (SELECT 1 FROM vend_transactions rc WHERE rc.retained_credit_settles_txn_id = vend_transactions.id)'
            ." THEN '".self::KIND_FAILED_KEPT."'"
            .' ELSE NULL END';

        $sales = DB::table('vend_transactions')
            ->join('vends', 'vends.id', '=', 'vend_transactions.vend_id')
            ->leftJoin('payment_methods', 'payment_methods.id', '=', 'vend_transactions.payment_method_id')
            ->leftJoin('vend_channel_errors as vce', 'vce.id', '=', 'vend_transactions.vend_channel_error_id')
            ->whereBetween('vend_transactions.transaction_datetime', [$from, $to])
            ->whereRaw(VendTransaction::settledSql())
            ->where('vend_transactions.is_refunded', false)
            ->where('vend_transactions.amount', '>', 0)
            ->where('vends.is_testing', false)
            ->groupBy('vend_transactions.operator_id', 'vend_transactions.payment_method_id', DB::raw($rail), DB::raw($kind))
            ->havingRaw('kind IS NOT NULL')
            ->selectRaw("vend_transactions.operator_id, vend_transactions.payment_method_id, ($rail) AS rail, ($kind) AS kind,"
                .' COUNT(*) AS txn_count, SUM(vend_transactions.amount) AS gross_cents')
            ->get();

        $refunds = DB::table('refund_tickets')
            ->whereNull('deleted_at')
            ->where('status', RefundTicket::STATUS_COMPLETED)
            ->whereIn('refund_method', self::MANUAL_REFUND_METHODS)
            ->whereNotNull('operator_id')
            ->whereRaw('COALESCE(paid_at, completed_at) BETWEEN ? AND ?', [$from, $to])
            ->groupBy('operator_id')
            ->selectRaw('operator_id, COUNT(*) AS txn_count,'
                .' SUM(COALESCE(final_refund_amount_cents, claimed_amount_cents)) AS gross_cents')
            ->get();

        $rows = [];
        foreach ($sales as $r) {
            $rows[] = [
                'day' => $date,
                'operator_id' => (int) $r->operator_id,
                'kind' => $r->kind,
                'rail' => $r->rail,
                'payment_method_id' => $r->payment_method_id !== null ? (int) $r->payment_method_id : null,
                'txn_count' => (int) $r->txn_count,
                'gross_cents' => (int) $r->gross_cents,
                'built_at' => $now,
            ];
        }
        foreach ($refunds as $r) {
            $rows[] = [
                'day' => $date,
                'operator_id' => (int) $r->operator_id,
                'kind' => AccountingDayTotal::KIND_MANUAL_REFUND,
                'rail' => 'refund',
                'payment_method_id' => null,
                'txn_count' => (int) $r->txn_count,
                'gross_cents' => (int) $r->gross_cents,
                'built_at' => $now,
            ];
        }

        DB::transaction(function () use ($date, $rows) {
            AccountingDayTotal::where('day', $date)->delete();
            foreach (array_chunk($rows, 500) as $chunk) {
                AccountingDayTotal::insert($chunk);
            }
        });

        return count($rows);
    }
}
