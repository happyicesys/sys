<?php

namespace App\Services;

use App\Models\Scopes\OperatorTransactionFilterScope;
use App\Models\Scopes\OperatorUserTransactionFilterScope;
use App\Models\Scopes\OperatorVendFilterScope;
use App\Models\VendChannelError;
use App\Models\VendTransaction;
use App\Support\DispenseVerdict;
use App\Support\Sales\BasketLineShare;
use Carbon\Carbon;
use Closure;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class VendTransactionSalesAggregator
{
    /**
     * Build an aggregated query that returns total sold item counts and amounts per product.
     *
     * @param  Closure|null  $applyFilter  Receives an Eloquent builder to allow additional filtering (e.g. scopes).
     */
    public static function productTotals(Carbon $start, Carbon $end, ?Closure $applyFilter = null, bool $includeAll = false): Builder
    {
        // Use application timezone (usually SG/UTC+8) for "Day" boundaries.
        // The database stores transaction_datetime in the application timezone, so we should NOT convert to UTC.
        $start = $start->copy()->setTimezone(config('app.timezone'))->startOfDay();
        $end = $end->copy()->setTimezone(config('app.timezone'))->endOfDay();

        $singleQuery = VendTransaction::query()
            ->whereBetween('vend_transactions.transaction_datetime', [$start, $end]);

        if ($applyFilter) {
            $applyFilter($singleQuery);
        }

        self::clearOrders($singleQuery);

        $singleQuery
            ->leftJoin('vend_channels as single_vc', 'single_vc.id', '=', 'vend_transactions.vend_channel_id')
            ->where(function (EloquentBuilder $query) {
                $query->where('vend_transactions.is_multiple', false)
                    ->orWhereNull('vend_transactions.is_multiple');
            });

        if (! $includeAll) {
            // Settlement gate (audit M1-02): refunded / not-yet-settled gateway rows are
            // not sales. includeAll keeps them on purpose - it means "attempted", the
            // demand figure the Warehouse Qty pages read against the 7-day average.
            $singleQuery->countsAsSale();
            $singleQuery->where(function (EloquentBuilder $query) {
                $query->whereNull('vend_transactions.vend_channel_error_id')
                    ->orWhereIn('vend_transactions.vend_channel_error_id', VendChannelError::idsForCodes(DispenseVerdict::SALE_CODES));
            });
        }

        $singleQuery
            ->selectRaw('COALESCE(vend_transactions.product_id, single_vc.product_id) as product_id')
            ->selectRaw('SUM(COALESCE(vend_transactions.qty, 1)) as total_count')
            ->selectRaw('SUM(vend_transactions.amount) as total_amount')
            ->groupBy('product_id');

        $single = $singleQuery->toBase();

        $multiQuery = VendTransaction::query()
            ->whereBetween('vend_transactions.transaction_datetime', [$start, $end])
            // ->where('vend_transactions.amount', '>', 0)
            ->where('vend_transactions.is_multiple', true);

        if ($applyFilter) {
            $applyFilter($multiQuery);
        }

        self::clearOrders($multiQuery);

        $multiQuery
            ->join('vend_transaction_items as vti', 'vti.vend_transaction_id', '=', 'vend_transactions.id')
            ->leftJoin('vend_channels as multi_vc', 'multi_vc.id', '=', 'vti.vend_channel_id')
            ->selectRaw('COALESCE(vti.product_id, multi_vc.product_id) as product_id');

        if ($includeAll) {
            // Count all items regardless of error status
            $multiQuery
                ->selectRaw('COUNT(*) as total_count')
                // For amount, we might still want to be careful?
                // But the caller (SyncAvgSalesQtyProducts) only ignores amount.
                // If dashboard uses this with includeAll=true, it might be wrong.
                // But dashboard uses default (false).
                // So assuming strictly for quantity here.
                // But let's keep amount calculation "safe" (only successful ones) or "gross" (all)?
                // Original code: SUM(CASE WHEN success ... THEN amount ELSE 0)
                // If includeAll, maybe we want 'attempted amount'?
                // vti.unit_price_amount
                ->selectRaw('SUM(COALESCE(vti.unit_price_amount, 0)) as total_amount');
        } else {
            $multiQuery->countsAsSale(); // audit M1-02, same gate as the single leg
            $multiQuery
                ->selectRaw('SUM(CASE WHEN '.DispenseVerdict::sqlSale('vti.vend_channel_error_code').' THEN 1 ELSE 0 END) as total_count')
                // The line's share of the header, failed lines included — StoreVendProductRecords' rule.
                ->joinSub(
                    BasketLineShare::query(fn ($q) => $q->whereBetween('bls_vt.transaction_datetime', [$start, $end])),
                    'share', 'share.item_id', '=', 'vti.id'
                )
                ->selectRaw('SUM(share.amount_share) as total_amount');
        }

        $multiQuery->groupBy('product_id');

        $multi = $multiQuery->toBase();

        $union = $single->unionAll($multi);

        return DB::query()
            ->fromSub($union, 'product_sales')
            ->selectRaw('product_id, SUM(total_count) as total_count, SUM(total_amount) as total_amount')
            ->whereNotNull('product_id')
            ->groupBy('product_id');
    }

    /**
     * Sold qty per product for a SINGLE day, keyed by product_id.
     *
     * Deliberately the same definition as the 7-day average shown beside it on
     * the Warehouse Qty pages (SyncAvgSalesQtyProducts): detailed product count,
     * attempted (failed) sales included, because demand planning cares about what
     * customers tried to buy. Keeping both numbers on one definition is the whole
     * point — "Y'day sold" is meant to be read against "average last 7 days".
     *
     * Same POPULATION too, which is why the viewer's machine list (users.vends)
     * is dropped here. The 7-day average is written by a job with nobody logged
     * in, so it counts every machine; with the machine list left on, a product
     * owner restricted to one machine read "Y'day 2" under an average of 484
     * (prod, U-12, 2026-09-10).
     *
     * The machine list lives in TWO scopes: OperatorUserTransactionFilterScope,
     * and OperatorTransactionFilterScope, which mixes it with the operator
     * boundary. Both are removed and the operator boundary is put straight back
     * through OperatorVendFilterScope::viewerOperatorId() — the one definition
     * of that rule, and exactly what the removed scope enforced (HIPL sees every
     * operator, anyone else only their own). The product allow-list and the
     * transaction-access date are untouched.
     *
     * @return \Illuminate\Support\Collection product_id => total_count
     */
    public static function productDayCounts(Carbon $date)
    {
        return self::productTotals(
            $date->copy()->startOfDay(),
            $date->copy()->endOfDay(),
            fn (EloquentBuilder $query) => $query
                ->withoutGlobalScopes([OperatorUserTransactionFilterScope::class, OperatorTransactionFilterScope::class])
                ->when(
                    OperatorVendFilterScope::viewerOperatorId(),
                    fn (EloquentBuilder $q, int $operatorId) => $q->where('vend_transactions.operator_id', $operatorId)
                ),
            true
        )->pluck('total_count', 'product_id');
    }

    /**
     * Build an aggregated query that calculates the "Basket Total" for each product.
     * This mimics the "Total Qty" column on the Transactions page, which sums ALL items
     * in the transaction (basket) if the transaction is included (i.e., contains the product).
     */
    public static function productBasketTotals(Carbon $start, Carbon $end): Builder
    {
        // Use application timezone (usually SG/UTC+8) for "Day" boundaries.
        // The database stores transaction_datetime in the application timezone, so we should NOT convert to UTC.
        $start = $start->copy()->setTimezone(config('app.timezone'))->startOfDay();
        $end = $end->copy()->setTimezone(config('app.timezone'))->endOfDay();

        // 1. Strings (Single Transactions)
        // For Single transactions, Bundle/Basket Size is simply 'qty'.
        // We include ALL (success + fail) to match "Purchased" stat.
        // We reuse logic from productTotals but restrict to singles.

        $singleQuery = VendTransaction::query()
            ->whereBetween('vend_transactions.transaction_datetime', [$start, $end])
            ->leftJoin('vend_channels as single_vc', 'single_vc.id', '=', 'vend_transactions.vend_channel_id')
            ->where(function (EloquentBuilder $query) {
                $query->where('vend_transactions.is_multiple', false)
                    ->orWhereNull('vend_transactions.is_multiple');
            })
            ->selectRaw('COALESCE(vend_transactions.product_id, single_vc.product_id) as product_id')
            ->selectRaw('SUM(COALESCE(vend_transactions.qty, 1)) as total_count')
            ->groupBy('product_id')
            ->toBase();

        // 2. Multis (Basket Logic)
        // Find pairs of (product_id, transaction_id) for Multi transactions in range.
        $pairs = DB::table('vend_transaction_items as vti')
            ->join('vend_transactions as vt', 'vt.id', '=', 'vti.vend_transaction_id')
            ->whereBetween('vt.transaction_datetime', [$start, $end])
            ->where('vt.is_multiple', true)
            ->select('vti.product_id', 'vti.vend_transaction_id')
            ->distinct();

        // Join pairs with ALL items in those transactions and count them.
        $multiQuery = DB::table('vend_transaction_items as vti_all')
            ->joinSub($pairs, 'pairs', 'pairs.vend_transaction_id', '=', 'vti_all.vend_transaction_id')
            ->selectRaw('pairs.product_id, COUNT(*) as total_count')
            ->groupBy('pairs.product_id');

        // 3. Union
        $union = $singleQuery->unionAll($multiQuery);

        return DB::query()
            ->fromSub($union, 'product_sales')
            ->selectRaw('product_id, SUM(total_count) as total_count')
            ->whereNotNull('product_id')
            ->groupBy('product_id');
    }

    /**
     * Remove ordering clauses that could break unions/subqueries.
     */
    private static function clearOrders(EloquentBuilder $builder): void
    {
        $builder->getQuery()->orders = null;
        $builder->getQuery()->unionOrders = null;
    }
}
