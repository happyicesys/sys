<?php

namespace App\Support\Sales;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What each line of a basket (is_multiple) sale brought in, so product figures add up to the header.
 *
 * A line's unit_price_amount is its list price on the day, not what was charged: promos, vouchers, Happy Hour and
 * server prices change the header only. And a basket is paid as a whole, so a line that failed to drop was still
 * paid for (Brian, 2026-10-21). vend_records counts the header; this spreads that header over ALL its lines by the
 * rule GpMetricsAggregator already uses: the difference goes equally over the zero-priced lines if there are any,
 * else equally over every line.
 *
 * Whole cents: each line is the rounded running total minus the one before it, so the lines of a basket always sum
 * to its amount exactly. Revenue (ex-GST) follows the same proportions.
 */
final class BasketLineShare
{
    /**
     * Columns: item_id, amount_share, revenue_share.
     *
     * @param  Closure  $constrain  narrows the baskets; receives the builder, vend_transactions is aliased bls_vt.
     *                              Always pass a date or id range: the whole item table is ~500k rows.
     */
    public static function query(Closure $constrain): Builder
    {
        $lines = DB::table('vend_transaction_items as bls_vti')
            ->join('vend_transactions as bls_vt', 'bls_vt.id', '=', 'bls_vti.vend_transaction_id')
            ->where('bls_vt.is_multiple', true)
            ->tap($constrain)
            ->selectRaw('bls_vti.id as item_id, bls_vti.vend_transaction_id as txn_id, bls_vt.amount as header')
            ->selectRaw('COALESCE(bls_vt.revenue, 0) as header_revenue')
            ->selectRaw('COALESCE(bls_vti.unit_price_amount, 0) as price')
            ->selectRaw('SUM(COALESCE(bls_vti.unit_price_amount, 0)) OVER (PARTITION BY bls_vti.vend_transaction_id) as price_sum')
            ->selectRaw('SUM(COALESCE(bls_vti.unit_price_amount, 0) = 0) OVER (PARTITION BY bls_vti.vend_transaction_id) as zero_lines')
            ->selectRaw('COUNT(*) OVER (PARTITION BY bls_vti.vend_transaction_id) as line_count');

        $shares = DB::query()->fromSub($lines, 'bls_lines')
            ->select('item_id', 'txn_id', 'header', 'header_revenue')
            ->selectRaw('price + CASE
                WHEN zero_lines = 0 THEN (header - price_sum) / line_count
                WHEN price = 0 THEN (header - price_sum) / zero_lines
                ELSE 0 END as share');

        $running = DB::query()->fromSub($shares, 'bls_shares')
            ->select('item_id', 'share', 'header', 'header_revenue')
            ->selectRaw('SUM(share) OVER (PARTITION BY txn_id ORDER BY item_id ROWS UNBOUNDED PRECEDING) as upto');

        return DB::query()->fromSub($running, 'bls_running')
            ->select('item_id')
            ->selectRaw('CAST(ROUND(upto) - ROUND(upto - share) AS SIGNED) as amount_share')
            ->selectRaw('CAST(COALESCE(ROUND(header_revenue * upto / NULLIF(header, 0)) - ROUND(header_revenue * (upto - share) / NULLIF(header, 0)), 0) AS SIGNED) as revenue_share');
    }
}
