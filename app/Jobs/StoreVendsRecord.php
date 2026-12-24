<?php

namespace App\Jobs;

use App\Models\Vend;
use App\Models\VendRecord;
use App\Support\DispenseVerdict;
use Carbon\Carbon;
use DB;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class StoreVendsRecord implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $from;

    protected $to;

    protected $seedActive;

    protected $vendId;

    /**
     * @param  int|null  $vendId  rebuild this one machine only (RefreshMachineSalesDay); null = the fleet
     */
    public function __construct($from, $to, $seedActive = false, $vendId = null)
    {
        $this->from = $from;
        $this->to = $to;
        $this->seedActive = $seedActive;
        $this->vendId = $vendId;
    }

    public function handle(): void
    {
        $itemSale = DispenseVerdict::sqlSale('vti.vend_channel_error_code');
        $saleById = DispenseVerdict::sqlSaleById('vt.vend_channel_error_id', 'vce.code');
        $faultStrict = DispenseVerdict::sqlFaultStrict('vt.vend_channel_error_id', 'vce.code');

        $timezone = config('app.timezone');

        $itemsSub = DB::table('vend_transaction_items as vti')
            ->select(
                'vend_transaction_id',
                // A failed item is still in the machine: no cost.
                DB::raw('SUM('.DispenseVerdict::sqlSoldItemCost('vti').') as total_cost'),
                DB::raw('COUNT(CASE WHEN NOT ('.$itemSale.') THEN 1 ELSE NULL END) as item_error_count'),
                DB::raw('COUNT(CASE WHEN '.$itemSale.' THEN 1 ELSE NULL END) as success_item_count'),
                DB::raw('COUNT(*) as total_item_count')
            )
            ->groupBy('vend_transaction_id');

        $query = DB::table('vend_transactions as vt')
            ->join('vends as v', 'vt.vend_id', '=', 'v.id')
            ->leftJoin('vend_channel_errors as vce', 'vt.vend_channel_error_id', '=', 'vce.id')
            ->leftJoinSub($itemsSub, 'vti', 'vt.id', '=', 'vti.vend_transaction_id')
            ->leftJoin('delivery_platform_orders as dpo', 'vt.id', '=', 'dpo.vend_transaction_id')
            ->leftJoin('customers as c', 'vt.customer_id', '=', 'c.id')
            ->leftJoin('location_types as lt', 'c.location_type_id', '=', 'lt.id')
            ->whereBetween('vt.transaction_datetime', [
                Carbon::parse($this->from)->setTimezone($timezone)->startOfDay(),
                Carbon::parse($this->to)->setTimezone($timezone)->endOfDay(),
            ])
            ->where('vt.amount', '>', 0)
            // Unified transactions: only SETTLED rows feed the daily vend_records
            // rollup (no-op for legacy/non-gateway rows, which default to SETTLED).
            ->where('vt.settlement_status', \App\Models\VendTransaction::SETTLEMENT_SETTLED)
            ->when($this->vendId, fn ($query) => $query->where('vt.vend_id', $this->vendId))
            ->select(
                'v.id AS vend_id',
                'v.code as vend_code',
                'v.vend_model_id',
                'v.vend_prefix_id',
                'c.id AS customer_id',
                'lt.id AS location_type_id',
                'vt.operator_id',
                DB::raw('DATE(vt.transaction_datetime) as date'),
                DB::raw('DAY(vt.transaction_datetime) as day'),
                DB::raw('MONTH(vt.transaction_datetime) as month'),
                DB::raw('MONTHNAME(vt.transaction_datetime) AS monthname'),
                DB::raw('YEAR(vt.transaction_datetime) as year'),

                // Maps exactly to "Total Sales" on Transactions page (incl-GST)
                DB::raw('SUM(CASE
                    WHEN vt.is_multiple = true THEN vt.amount
                    WHEN '.$saleById.' THEN vt.amount
                    ELSE 0 END) as total_amount'),

                // Maps to "Total Qty Purchased"
                DB::raw('COALESCE(SUM(vt.qty), 0) as all_total_count'),

                // Maps to "Total Qty Dispensed"
                DB::raw('SUM(CASE
                    WHEN vt.is_multiple = true THEN COALESCE(vti.success_item_count, 0)
                    WHEN '.$saleById.' THEN COALESCE(vt.qty, 1)
                    ELSE 0 END) as total_count'),

                // Proper error count mapping
                DB::raw('SUM(CASE
                    WHEN vt.is_multiple = true THEN COALESCE(vti.item_error_count, 0)
                    WHEN '.$faultStrict.' THEN COALESCE(vt.qty, 1)
                    ELSE 0 END) as error_count'),

                // COALESCE: vt.revenue is nullable, so a group whose only matched
                // rows have NULL revenue makes SUM() return NULL -> insert into the
                // NOT NULL vend_records.revenue column fails. NULL means "no revenue".
                DB::raw('COALESCE(SUM(CASE
                    WHEN vt.is_multiple = true THEN vt.revenue
                    WHEN '.$saleById.' THEN vt.revenue
                    ELSE 0 END), 0) as revenue'),

                DB::raw('COALESCE(SUM(CASE
                    WHEN vt.is_multiple = true THEN vt.revenue - COALESCE(vti.total_cost, 0)
                    WHEN '.$saleById.' THEN vt.gross_profit
                    ELSE 0 END), 0) as gross_profit'),

                DB::raw('SUM(CASE
                    WHEN vt.is_multiple = false AND '.$faultStrict.' THEN vt.amount
                    ELSE 0 END) as failure_amount'),

                DB::raw('SUM(CASE
                    WHEN vt.is_multiple = false AND '.$faultStrict.' THEN COALESCE(vt.qty, 1)
                    ELSE 0 END) as failure_count'),

                DB::raw('SUM(CASE
                    WHEN dpo.id IS NOT NULL AND (vt.is_multiple = true OR '.$saleById.') THEN vt.amount
                    ELSE 0 END) as online_success_amount'),

                DB::raw('SUM(CASE
                    WHEN dpo.id IS NOT NULL AND (vt.is_multiple = true OR '.$saleById.') THEN COALESCE(vt.qty, 1)
                    ELSE 0 END) as online_success_count'),

                DB::raw('SUM(CASE
                    WHEN dpo.id IS NOT NULL AND vt.is_multiple = false AND '.$faultStrict.' THEN vt.amount
                    ELSE 0 END) as online_failure_amount'),

                DB::raw('SUM(CASE
                    WHEN dpo.id IS NOT NULL AND vt.is_multiple = false AND '.$faultStrict.' THEN COALESCE(vt.qty, 1)
                    ELSE 0 END) as online_failure_count')
            )
            ->groupBy('date', 'v.id', 'c.id');

        $results = $query->get();
        $vendWithTransactions = [];

        foreach ($results as $row) {
            $vendWithTransactions[$row->date][] = $row->vend_id;

            VendRecord::updateOrCreate(
                [
                    'vend_id' => $row->vend_id,
                    'date' => $row->date,
                    'customer_id' => $row->customer_id,
                ],
                get_object_vars($row)
            );
        }

        if ($this->vendId) {
            $this->zeroEmptiedRows($results);
        }

        // also init the vends without transactions
        if ($vendWithTransactions and $this->seedActive) {
            foreach ($vendWithTransactions as $date => $vendIDs) {
                $vendWithoutTransactions = Vend::query()
                    ->leftJoin('customers', 'customers.id', '=', 'vends.customer_id')
                    ->leftJoin('location_types', 'customers.location_type_id', '=', 'location_types.id')
                    ->select(
                        'vends.id as id',
                        'vends.code as code',
                        'vends.operator_id',
                        'vends.vend_prefix_id',
                        'customers.id as customer_id',
                        'location_types.id as location_type_id'
                    )
                    ->where('customers.is_active', true)
                    ->where('vends.is_active', true)
                    ->whereNotNull('vends.customer_id')
                    ->whereNotIn('vends.id', $vendIDs)
                    ->where('vends.id', '!=', 0)
                    ->where('vends.code', '!=', null)
                    ->get();

                foreach ($vendWithoutTransactions as $vend) {
                    VendRecord::updateOrCreate([
                        'vend_id' => $vend->id,
                        'date' => Carbon::parse($date)->toDateString(),
                        'customer_id' => $vend->customer_id,
                    ], [
                        'day' => Carbon::parse($date)->day,
                        'month' => Carbon::parse($date)->month,
                        'monthname' => Carbon::parse($date)->monthName,
                        'year' => Carbon::parse($date)->year,
                        'operator_id' => $vend->operator_id,
                        'vend_code' => $vend->code,
                        'vend_prefix_id' => $vend->vend_prefix_id,
                        'location_type_id' => $vend->location_type_id,
                        'total_amount' => 0,
                        'total_count' => 0,
                        'all_total_count' => 0,
                        'error_count' => 0,
                        'revenue' => 0,
                        'gross_profit' => 0,
                        'failure_amount' => 0,
                        'failure_count' => 0,
                        'online_success_amount' => 0,
                        'online_success_count' => 0,
                        'online_failure_amount' => 0,
                        'online_failure_count' => 0,
                    ]);
                }
            }
        }
    }

    /**
     * A machine-only rebuild has no seeding pass to reset a row whose last sale just stopped counting
     * (the only sale of the day fully refunded): the query returns nothing for it, so it would keep its
     * old figures.
     */
    private function zeroEmptiedRows($results): void
    {
        $kept = $results->map(fn ($row) => $row->date.'|'.$row->customer_id)->all();

        VendRecord::where('vend_id', $this->vendId)
            ->whereBetween('date', [Carbon::parse($this->from)->startOfDay(), Carbon::parse($this->to)->endOfDay()])
            ->get()
            ->reject(fn ($record) => in_array(Carbon::parse($record->date)->toDateString().'|'.$record->customer_id, $kept, true))
            ->each(fn ($record) => $record->update([
                'total_amount' => 0,
                'total_count' => 0,
                'all_total_count' => 0,
                'error_count' => 0,
                'revenue' => 0,
                'gross_profit' => 0,
                'failure_amount' => 0,
                'failure_count' => 0,
                'online_success_amount' => 0,
                'online_success_count' => 0,
                'online_failure_amount' => 0,
                'online_failure_count' => 0,
            ]));
    }
}
