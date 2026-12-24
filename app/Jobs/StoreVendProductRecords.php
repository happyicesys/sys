<?php

namespace App\Jobs;

use App\Models\VendProductRecord;
use App\Models\VendTransaction;
use App\Support\DispenseVerdict;
use App\Support\Sales\BasketLineShare;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

/**
 * StoreVendProductRecords
 *
 * Aggregates vend transactions at the product level (one row per
 * vend_id × customer_id × product_id × date) and upserts the results
 * into vend_product_records.
 *
 * Design notes:
 * ─────────────
 * • Single transactions  (is_multiple = false / null):
 *     product_id resolved from vt.product_id → vc.product_id fallback
 *     success/fail determined by vend_channel_error vce.code
 *     amount / revenue / gross_profit taken directly from vend_transactions
 *
 * • Multiple transactions (is_multiple = true):
 *     product_id resolved from vti.product_id → vc.product_id fallback
 *     amount / revenue = the line's share of the header (BasketLineShare), failed lines
 *     included; gross_profit = that revenue - the line's unit_cost when it dropped
 *     total_count / failure_count split by vti.vend_channel_error_code (item level)
 *     A basket with no item rows goes to the header's product, if any.
 *
 * Every settled sale lands in exactly one product, or in product_id NULL when none is
 * mapped, so a day's total_amount equals vend_records' to the cent (2026-12-04; until then
 * it read 0.9% low on SG and LSH, 7% on IDN).
 *
 * The two result sets are merged in PHP (keyed by vend/customer/product/date)
 * before upserting, so a product sold in both transaction modes on the same day
 * accumulates into one row.
 *
 * Product name, code, category and sub-category are denormalised into each row
 * so dashboard queries never need to join back to the products / categories
 * tables.
 */
class StoreVendProductRecords implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected string $from;

    protected string $to;

    // Metric columns that should be summed when merging single + multi rows
    private const METRIC_COLS = [
        'total_amount',
        'total_count',
        'all_total_count',
        'error_count',
        'failure_count',
        'failure_amount',
        'revenue',
        'gross_profit',
        'online_success_amount',
        'online_success_count',
        'online_failure_amount',
        'online_failure_count',
    ];

    public function __construct(string $from, string $to)
    {
        $this->from = $from;
        $this->to = $to;
    }

    public function handle(): void
    {
        $itemSale = DispenseVerdict::sqlSale('vti.vend_channel_error_code');
        $saleById = DispenseVerdict::sqlSaleById('vt.vend_channel_error_id', 'vce.code');
        $faultById = DispenseVerdict::sqlFaultById('vt.vend_channel_error_id', 'vce.code');

        // vend_records counts a basket's header whatever its own code says, and none of its
        // units when it has no item rows; the single leg meets only item-less baskets.
        $headerCounts = '(vt.is_multiple = true OR '.$saleById.')';
        $units = '(CASE WHEN vt.is_multiple = true THEN 0 ELSE COALESCE(vt.qty,1) END)';

        $timezone = config('app.timezone');
        $dateFrom = Carbon::parse($this->from)->setTimezone($timezone)->startOfDay();
        $dateTo = Carbon::parse($this->to)->setTimezone($timezone)->endOfDay();

        // ── 1. Aggregate single transactions ──────────────────────────────────
        $singleRows = DB::table('vend_transactions as vt')
            ->join('vends as v', 'vt.vend_id', '=', 'v.id')
            ->leftJoin('vend_channel_errors as vce', 'vt.vend_channel_error_id', '=', 'vce.id')
            ->leftJoin('vend_channels as vc', 'vt.vend_channel_id', '=', 'vc.id')
            ->leftJoin('delivery_platform_orders as dpo', 'vt.id', '=', 'dpo.vend_transaction_id')
            ->leftJoin('customers as c', 'vt.customer_id', '=', 'c.id')
            ->leftJoin('location_types as lt', 'c.location_type_id', '=', 'lt.id')
            ->where(function ($q) {
                $q->where('vt.is_multiple', false)
                    ->orWhereNull('vt.is_multiple')
                    // A basket whose item rows never arrived: vend_records counts its header.
                    ->orWhereNotExists(fn ($items) => $items->selectRaw('1')
                        ->from('vend_transaction_items as no_items')
                        ->whereColumn('no_items.vend_transaction_id', 'vt.id'));
            })
            ->where('vt.amount', '>', 0)
            // Settlement gate (audit M1-02): a refunded gateway sale is code 99 (a sale
            // code) with product_id set at pre-create, so without this it landed in the
            // product rollup as revenue. Same gate as StoreVendsRecord / GpMetricsAggregator.
            ->where('vt.settlement_status', VendTransaction::SETTLEMENT_SETTLED)
            ->whereBetween('vt.transaction_datetime', [$dateFrom, $dateTo])
            ->select(
                DB::raw('COALESCE(vt.product_id, vc.product_id) as product_id'),
                'v.id as vend_id',
                'v.code as vend_code',
                'v.vend_prefix_id',
                'v.vend_model_id',
                'vt.customer_id',
                'vt.operator_id',
                'lt.id as location_type_id',
                DB::raw('DATE(vt.transaction_datetime) as date'),
                DB::raw('DAY(vt.transaction_datetime) as day'),
                DB::raw('MONTH(vt.transaction_datetime) as month'),
                DB::raw('MONTHNAME(vt.transaction_datetime) as monthname'),
                DB::raw('YEAR(vt.transaction_datetime) as year'),

                // Success: counts as a sale (DispenseVerdict::SALE_CODES, or no verdict)
                DB::raw('SUM(CASE WHEN '.$headerCounts.'
                              THEN vt.amount ELSE 0 END) as total_amount'),
                DB::raw('SUM(CASE WHEN '.$saleById.'
                              THEN '.$units.' ELSE 0 END) as total_count'),
                DB::raw('SUM(COALESCE(vt.qty,1)) as all_total_count'),

                // Failure: a machine fault (DispenseVerdict::isMachineFault)
                DB::raw('SUM(CASE WHEN '.$faultById.'
                              THEN '.$units.' ELSE 0 END) as error_count'),
                DB::raw('SUM(CASE WHEN '.$faultById.'
                              THEN '.$units.' ELSE 0 END) as failure_count'),
                DB::raw('SUM(CASE WHEN vt.is_multiple = false AND '.$faultById.'
                              THEN vt.amount ELSE 0 END) as failure_amount'),

                // Revenue / GP (success only)
                // COALESCE: vt.revenue / vt.gross_profit are nullable, so a group
                // whose only success rows have NULL here makes SUM() return NULL ->
                // insert into the NOT NULL revenue/gross_profit columns fails.
                DB::raw('COALESCE(SUM(CASE WHEN '.$headerCounts.'
                              THEN vt.revenue ELSE 0 END), 0) as revenue'),
                DB::raw('COALESCE(SUM(CASE WHEN '.$headerCounts.'
                              THEN CASE WHEN vt.is_multiple = true THEN vt.revenue ELSE vt.gross_profit END ELSE 0 END), 0) as gross_profit'),

                // Online channel (success)
                DB::raw('SUM(CASE WHEN dpo.id IS NOT NULL
                                   AND ('.$headerCounts.')
                              THEN vt.amount ELSE 0 END) as online_success_amount'),
                DB::raw('SUM(CASE WHEN dpo.id IS NOT NULL
                                   AND ('.$saleById.')
                              THEN '.$units.' ELSE 0 END) as online_success_count'),

                // Online channel (failure)
                DB::raw('SUM(CASE WHEN dpo.id IS NOT NULL
                                   AND vt.is_multiple = false AND '.$faultById.'
                              THEN vt.amount ELSE 0 END) as online_failure_amount'),
                DB::raw('SUM(CASE WHEN dpo.id IS NOT NULL
                                   AND '.$faultById.'
                              THEN '.$units.' ELSE 0 END) as online_failure_count'),
            )
            ->groupBy('date', 'v.id', 'vt.customer_id', DB::raw('COALESCE(vt.product_id, vc.product_id)'))
            ->get();

        // ── 2. Aggregate multiple transactions (item level) ───────────────────
        $shares = BasketLineShare::query(fn ($q) => $q->whereBetween('bls_vt.transaction_datetime', [$dateFrom, $dateTo]));

        $multiRows = DB::table('vend_transactions as vt')
            ->join('vends as v', 'vt.vend_id', '=', 'v.id')
            ->join('vend_transaction_items as vti', 'vt.id', '=', 'vti.vend_transaction_id')
            ->joinSub($shares, 'share', 'share.item_id', '=', 'vti.id')
            ->leftJoin('vend_channels as vc', 'vti.vend_channel_id', '=', 'vc.id')
            ->leftJoin('delivery_platform_orders as dpo', 'vt.id', '=', 'dpo.vend_transaction_id')
            ->leftJoin('customers as c', 'vt.customer_id', '=', 'c.id')
            ->leftJoin('location_types as lt', 'c.location_type_id', '=', 'lt.id')
            ->where('vt.is_multiple', true)
            ->where('vt.amount', '>', 0)
            ->where('vt.settlement_status', VendTransaction::SETTLEMENT_SETTLED) // audit M1-02, see above
            ->whereBetween('vt.transaction_datetime', [$dateFrom, $dateTo])
            ->select(
                DB::raw('COALESCE(vti.product_id, vc.product_id) as product_id'),
                'v.id as vend_id',
                'v.code as vend_code',
                'v.vend_prefix_id',
                'v.vend_model_id',
                'vt.customer_id',
                'vt.operator_id',
                'lt.id as location_type_id',
                DB::raw('DATE(vt.transaction_datetime) as date'),
                DB::raw('DAY(vt.transaction_datetime) as day'),
                DB::raw('MONTH(vt.transaction_datetime) as month'),
                DB::raw('MONTHNAME(vt.transaction_datetime) as monthname'),
                DB::raw('YEAR(vt.transaction_datetime) as year'),

                // The line's share of the header, failed lines included: the basket was paid
                // in full. Units below still split by the line's own code.
                DB::raw('SUM(share.amount_share) as total_amount'),
                DB::raw('SUM(CASE WHEN '.$itemSale.'
                              THEN 1 ELSE 0 END) as total_count'),
                DB::raw('COUNT(vti.id) as all_total_count'),

                // Item-level failure
                DB::raw('SUM(CASE WHEN NOT ('.$itemSale.')
                              THEN 1 ELSE 0 END) as error_count'),
                DB::raw('SUM(CASE WHEN NOT ('.$itemSale.')
                              THEN 1 ELSE 0 END) as failure_count'),
                // Never a failure amount: that money is in total_amount (as in vend_records).
                DB::raw('0 as failure_amount'),

                // Same cost rule as vend_records: a failed line is still in the machine, no cost.
                DB::raw('SUM(share.revenue_share) as revenue'),
                DB::raw('SUM(share.revenue_share - '.DispenseVerdict::sqlSoldItemCost('vti').') as gross_profit'),

                // Online channel (success)
                DB::raw('SUM(CASE WHEN dpo.id IS NOT NULL THEN share.amount_share ELSE 0 END) as online_success_amount'),
                DB::raw('SUM(CASE WHEN dpo.id IS NOT NULL
                                   AND ('.$itemSale.')
                              THEN 1 ELSE 0 END) as online_success_count'),

                // Online channel (failure)
                DB::raw('0 as online_failure_amount'),
                DB::raw('SUM(CASE WHEN dpo.id IS NOT NULL
                                   AND NOT ('.$itemSale.')
                              THEN 1 ELSE 0 END) as online_failure_count'),
            )
            ->groupBy('date', 'v.id', 'vt.customer_id', DB::raw('COALESCE(vti.product_id, vc.product_id)'))
            ->get();

        // ── 3. Merge both result sets in PHP ──────────────────────────────────
        // Key: "{product_id}_{vend_id}_{customer_id}_{date}"
        $merged = [];

        foreach ($singleRows->merge($multiRows) as $row) {
            $key = "{$row->product_id}_{$row->vend_id}_{$row->customer_id}_{$row->date}";

            if (! isset($merged[$key])) {
                $merged[$key] = (array) $row;
            } else {
                foreach (self::METRIC_COLS as $col) {
                    $merged[$key][$col] = ($merged[$key][$col] ?? 0) + ($row->{$col} ?? 0);
                }
            }
        }

        // ── 3b. Stale groups ──────────────────────────────────────────────────
        // updateOrCreate only ever adds or overwrites. A (vend, customer, product, date)
        // group that is no longer in the fresh result - its only sale was refunded, moved
        // by an orphan repair, or re-dated by a late TRADE - kept its old row forever, so a
        // rebuild could never lower a day (found 2026-09-16: 6 of 14 rebuilt days still
        // carried a refunded sale each). Drop every existing row in the range whose key is
        // not in $merged, inside the same transaction as the upserts so a reader never sees
        // a half-written day.
        // A NULL product_id or customer_id escapes the unique key, so a second row for the same
        // key (two rebuilds at once) is dropped here too.
        $seen = [];
        $staleIds = DB::table('vend_product_records')
            ->whereBetween('date', [$dateFrom->toDateString(), $dateTo->toDateString()])
            ->orderBy('id')
            ->get(['id', 'vend_id', 'customer_id', 'product_id', 'date'])
            ->reject(function ($r) use ($merged, &$seen) {
                $key = "{$r->product_id}_{$r->vend_id}_{$r->customer_id}_{$r->date}";
                $keep = isset($merged[$key]) && ! isset($seen[$key]);
                $seen[$key] = true;

                return $keep;
            })
            ->pluck('id')
            ->all();

        if (empty($merged) && empty($staleIds)) {
            return;
        }

        // ── 4. Bulk-fetch product metadata (name, code, categories) ───────────
        $productIds = array_unique(array_filter(array_column($merged, 'product_id'))) ?: [0];

        $products = DB::table('products as p')
            ->leftJoin('categories as cat', 'p.category_id', '=', 'cat.id')
            ->leftJoin('category_groups as cg', 'p.category_group_id', '=', 'cg.id')
            ->whereIn('p.id', $productIds)
            ->select(
                'p.id as product_id',
                'p.code as product_code',
                'p.name as product_name',
                'p.category_id',
                'cat.name as category_name',
                'p.category_group_id',
                'cg.name as category_group_name',
                // product_sub_category_id may not be present in all environments;
                // use DB::raw to avoid column-not-found errors on older schemas.
                DB::raw('NULL as product_sub_category_id'),
                DB::raw('NULL as product_sub_category_name'),
            )
            ->get()
            ->keyBy('product_id');

        // If the column exists (added via migration), override the NULLs above.
        if ($this->productSubCategoryColumnExists()) {
            $withSubCat = DB::table('products as p')
                ->leftJoin('product_sub_categories as psc', 'p.product_sub_category_id', '=', 'psc.id')
                ->whereIn('p.id', $productIds)
                ->select(
                    'p.id as product_id',
                    'p.product_sub_category_id',
                    'psc.name as product_sub_category_name',
                )
                ->get()
                ->keyBy('product_id');

            foreach ($withSubCat as $pid => $row) {
                if (isset($products[$pid])) {
                    $products[$pid]->product_sub_category_id = $row->product_sub_category_id;
                    $products[$pid]->product_sub_category_name = $row->product_sub_category_name;
                }
            }
        }

        // ── 5. Delete stale groups, upsert the rest - one transaction per day ──
        DB::transaction(function () use ($merged, $products, $staleIds) {
            foreach (array_chunk($staleIds, 500) as $chunk) {
                DB::table('vend_product_records')->whereIn('id', $chunk)->delete();
            }

            $this->upsert($merged, $products);
        });
    }

    private function upsert(array $merged, $products): void
    {
        foreach ($merged as $row) {
            $productId = $row['product_id'];
            $product = $productId ? $products->get($productId) : null; // NULL = no product mapped

            VendProductRecord::updateOrCreate(
                [
                    'vend_id' => $row['vend_id'],
                    'customer_id' => $row['customer_id'],
                    'product_id' => $productId,
                    'date' => $row['date'],
                ],
                array_merge($row, [
                    // Denormalised product fields
                    'product_code' => $product?->product_code,
                    'product_name' => $product?->product_name,
                    'category_id' => $product?->category_id,
                    'category_name' => $product?->category_name,
                    'category_group_id' => $product?->category_group_id,
                    'category_group_name' => $product?->category_group_name,
                    'product_sub_category_id' => $product?->product_sub_category_id,
                    'product_sub_category_name' => $product?->product_sub_category_name,
                ])
            );
        }
    }

    /**
     * Detect whether the products table has a product_sub_category_id column.
     * Cached after the first check so we only hit information_schema once per job run.
     */
    private ?bool $subCatColExists = null;

    private function productSubCategoryColumnExists(): bool
    {
        if ($this->subCatColExists !== null) {
            return $this->subCatColExists;
        }

        $this->subCatColExists = DB::getSchemaBuilder()->hasColumn('products', 'product_sub_category_id');

        return $this->subCatColExists;
    }
}
