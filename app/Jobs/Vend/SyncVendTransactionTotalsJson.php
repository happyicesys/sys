<?php

namespace App\Jobs\Vend;

use App\Models\Customer;
use App\Models\Vend;
use App\Services\OpsDashboard\MachineHappyHourTrend;
use App\Support\DispenseVerdict;
use App\Support\TransactionMix;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

class SyncVendTransactionTotalsJson implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 2;

    public $timeout = 90;

    // Prevent duplicate jobs for same model for 3 minutes
    public $uniqueFor = 180;

    public function uniqueId()
    {
        if ($this->model instanceof Vend) {
            return 'vend_'.$this->model->id;
        } elseif ($this->model instanceof Customer) {
            return 'customer_'.$this->model->id;
        }

        return 'unknown';
    }

    protected $model;

    /**
     * Create a new job instance.
     *
     * @return void
     */
    public function __construct($model)
    {
        $this->model = $model;
    }

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle(MachineHappyHourTrend $happyHourTrend)
    {
        if ($this->model instanceof Vend) {
            $vend = $this->model;
            $customer = $vend->customer;
        } elseif ($this->model instanceof Customer) {
            $customer = $this->model;
            $vend = $customer->vend;
        } else {
            return;
        }

        // The Operation Dashboard's trend graphs, by transaction count (touch screen, cashless —
        // App\Support\TransactionMix) and Happy Hour (MachineHappyHourTrend). Computed once, written to
        // both the machine's and the Site's totals, since the dashboard reads either.
        $trends = $vend ? $this->trends($vend, $happyHourTrend) : [];

        if ($vend) {
            $todayTxns = $vend->daysVendTransactions(0, 0);
            $todayAmount = (int) $todayTxns->clone()->isSuccessful()->sum('amount');
            $todayCount = $this->calculateSuccessfulItemCount($todayTxns);
            $todayAllCount = (int) $todayTxns->clone()->sum(DB::raw('
                CASE
                    WHEN vend_transactions.is_multiple = 1 THEN COALESCE(vend_transactions.qty, 0)
                    ELSE COALESCE(NULLIF(vend_transactions.qty, 0), 1)
                END
            '));
            $todayErrorCount = $this->calculateErrorItemCount($todayTxns);
            $todayRevenue = (int) $todayTxns->clone()->isSuccessful()->sum('revenue');
            $todayGrossProfit = $this->grossProfit($todayTxns);

            // Calculate from vend_transactions only, ignoring heartbeat errors

            $records1 = $vend->daysVendRecords(1, 1)->get();
            // 2d range = yesterday's vend_records + today (added separately below).
            // vend_records does not contain today's row yet, so daysVendRecords(1, 1) returns
            // exactly yesterday — combined with today this yields a true 2-day window.
            $records2 = $records1;
            $records7 = $vend->daysVendRecords(7, 0)->get();
            $records29 = $vend->daysVendRecords(29, 0)->get();
            $lifetime = $vend->lifetimeVendRecords;

            // Floor the start at the reporting floor so the per-day average
            // denominator matches the floored lifetime numerator (lifetimeVendRecords
            // is floored too). See CustomerController::summaryFloorDate().
            $avgFloor = Carbon::parse(\App\Http\Controllers\CustomerController::summaryFloorDate())->startOfDay();
            $avgStart = Carbon::parse($vend->begin_date ?: now())->startOfDay();
            if ($avgStart->lt($avgFloor)) {
                $avgStart = $avgFloor->copy();
            }
            $daysSinceStart = max((int) $avgStart->diffInDays(Carbon::parse($vend->termination_date ?: now())), 1);
            $daysFor30 = $vend->begin_date && Carbon::parse($vend->begin_date)->diffInDays(now()) < 30
                ? max(Carbon::parse($vend->begin_date)->diffInDays(now()), 1)
                : 30;

            $recordsFor30 = $vend->daysVendRecords($daysFor30 - 1, 0)->get();

            // Calendar-month totals (current / last / last-2) sourced from
            // vend_records since vend_transactions is too slow at this scale.
            // vend_records does not contain today's row yet, so today's
            // vend_transactions amount is added on top of the current-month sum.
            $currentMthStart = Carbon::now()->startOfMonth()->startOfDay();
            $currentMthEnd = Carbon::now()->endOfMonth()->endOfDay();
            $lastMthStart = Carbon::now()->subMonthNoOverflow()->startOfMonth()->startOfDay();
            $lastMthEnd = Carbon::now()->subMonthNoOverflow()->endOfMonth()->endOfDay();
            $last2MthStart = Carbon::now()->subMonthsNoOverflow(2)->startOfMonth()->startOfDay();
            $last2MthEnd = Carbon::now()->subMonthsNoOverflow(2)->endOfMonth()->endOfDay();
            $last3MthStart = Carbon::now()->subMonthsNoOverflow(3)->startOfMonth()->startOfDay();
            $last3MthEnd = Carbon::now()->subMonthsNoOverflow(3)->endOfMonth()->endOfDay();
            $last4MthStart = Carbon::now()->subMonthsNoOverflow(4)->startOfMonth()->startOfDay();
            $last4MthEnd = Carbon::now()->subMonthsNoOverflow(4)->endOfMonth()->endOfDay();

            $currentMthAmountRecords = (int) $vend->vendRecords()
                ->whereBetween('date', [$currentMthStart, $currentMthEnd])
                ->sum('total_amount');
            $lastMthAmount = (int) $vend->vendRecords()
                ->whereBetween('date', [$lastMthStart, $lastMthEnd])
                ->sum('total_amount');
            $last2MthAmount = (int) $vend->vendRecords()
                ->whereBetween('date', [$last2MthStart, $last2MthEnd])
                ->sum('total_amount');
            $last3MthAmount = (int) $vend->vendRecords()
                ->whereBetween('date', [$last3MthStart, $last3MthEnd])
                ->sum('total_amount');
            $last4MthAmount = (int) $vend->vendRecords()
                ->whereBetween('date', [$last4MthStart, $last4MthEnd])
                ->sum('total_amount');

            $vend->update([
                'vend_transaction_totals_json' => [
                    ...$trends,
                    'today_amount' => $todayAmount,
                    'today_count' => $todayCount,
                    'yesterday_amount' => (int) $records1->sum('total_amount'),
                    'yesterday_count' => (int) $records1->sum('total_count'),
                    'one_day_error_count' => $todayErrorCount,
                    'one_day_all_count' => $todayAllCount,
                    'one_day_error_rate' => $todayAllCount > 0
                        ? ($todayErrorCount / $todayAllCount) * 100
                        : 0,
                    'two_days_amount' => (int) $records2->sum('total_amount') + $todayAmount,
                    'two_days_count' => (int) $records2->sum('total_count') + $todayCount,
                    'two_days_all_count' => (int) $records2->sum('all_total_count') + $todayAllCount,
                    'two_days_error_count' => (int) $records2->sum('error_count') + $todayErrorCount,
                    'two_days_error_rate' => ($records2->sum('error_count') + $todayErrorCount) > 0
                        ? (($records2->sum('error_count') + $todayErrorCount) / ($records2->sum('all_total_count') + $todayAllCount)) * 100
                        : 0,
                    'seven_days_amount' => (int) $records7->sum('total_amount') + $todayAmount,
                    'seven_days_count' => (int) $records7->sum('total_count') + $todayCount,
                    'seven_days_all_count' => (int) $records7->sum('all_total_count') + $todayAllCount,
                    'seven_days_error_count' => (int) $records7->sum('error_count') + $todayErrorCount,
                    'seven_days_error_rate' => ($records7->sum('error_count') + $todayErrorCount) > 0
                        ? (($records7->sum('error_count') + $todayErrorCount) / ($records7->sum('all_total_count') + $todayAllCount)) * 100
                        : 0,
                    'thirty_days_amount' => (int) $records29->sum('total_amount') + $todayAmount,
                    'thirty_days_count' => (int) $records29->sum('total_count') + $todayCount,
                    'thirty_days_revenue' => (int) $records29->sum('revenue') + $todayRevenue,
                    'thirty_days_gross_profit' => (int) $records29->sum('gross_profit') + $todayGrossProfit,
                    'vend_records_amount_latest' => (int) $lifetime->sum('total_amount') + $todayAmount,
                    'vend_records_amount_average_day' => ((int) $lifetime->sum('total_amount') + $todayAmount) / $daysSinceStart,
                    'vend_records_thirty_days_amount' => (int) $records29->sum('total_amount') + $todayAmount,
                    'vend_records_thirty_days_amount_average' => ((int) $recordsFor30->sum('total_amount') + $todayAmount) / $daysFor30,
                    // Calendar-month sales totals — used by CustomerIndex.vue
                    // "Mthly Sales $" sub-column. Current month adds today's
                    // amount on top since vend_records doesn't carry today.
                    'current_mth_amount' => $currentMthAmountRecords + $todayAmount,
                    'last_mth_amount' => $lastMthAmount,
                    'last_2_mth_amount' => $last2MthAmount,
                    'last_3_mth_amount' => $last3MthAmount,
                    'last_4_mth_amount' => $last4MthAmount,
                ],
            ]);
        }

        if ($customer) {
            $todayTxns = $customer->daysVendTransactions(0, 0);
            $todayAmount = (int) $todayTxns->clone()->isSuccessful()->sum('amount');
            $todayCount = $this->calculateSuccessfulItemCount($todayTxns);
            $todayAllCount = (int) $todayTxns->clone()->sum(DB::raw('
                CASE
                    WHEN vend_transactions.is_multiple = 1 THEN COALESCE(vend_transactions.qty, 0)
                    ELSE COALESCE(NULLIF(vend_transactions.qty, 0), 1)
                END
            '));
            $todayErrorCount = $this->calculateErrorItemCount($todayTxns);
            $todayRevenue = (int) $todayTxns->clone()->isSuccessful()->sum('revenue');
            $todayGrossProfit = $this->grossProfit($todayTxns);

            // Calculate from vend_transactions only, ignoring heartbeat errors

            $records1 = $customer->daysVendRecords(1, 1)->get();
            // 2d range = yesterday's vend_records + today (added separately below).
            // vend_records does not contain today's row yet, so daysVendRecords(1, 1) returns
            // exactly yesterday — combined with today this yields a true 2-day window.
            $records2 = $records1;
            $records7 = $customer->daysVendRecords(7, 0)->get();
            $records29 = $customer->daysVendRecords(29, 0)->get();
            $lifetime = $customer->lifetimeVendRecords;

            // The per-day average reuses the numerator's EXACT window helpers so
            // the two can never drift apart again. They previously duplicated the
            // bounds logic inline, which is how the denominator ended up clamped
            // to a raw termination_date that the numerator's status-aware rule no
            // longer honours. See Customer::salesWindowStart() / salesWindowEnd().
            $avgStart = $customer->salesWindowStart();
            $daysSinceStart = max((int) $avgStart->diffInDays($customer->salesWindowEnd()), 1);
            $daysFor30 = $customer->begin_date && Carbon::parse($customer->begin_date)->diffInDays(now()) < 30
                ? max(Carbon::parse($customer->begin_date)->diffInDays(now()), 1)
                : 30;

            $recordsFor30 = $customer->daysVendRecords($daysFor30 - 1, 0)->get();

            // Calendar-month totals (current / last / last-2) sourced from
            // vend_records since vend_transactions is too slow at this scale.
            // vend_records does not contain today's row yet, so today's
            // vend_transactions amount is added on top of the current-month sum.
            $currentMthStart = Carbon::now()->startOfMonth()->startOfDay();
            $currentMthEnd = Carbon::now()->endOfMonth()->endOfDay();
            $lastMthStart = Carbon::now()->subMonthNoOverflow()->startOfMonth()->startOfDay();
            $lastMthEnd = Carbon::now()->subMonthNoOverflow()->endOfMonth()->endOfDay();
            $last2MthStart = Carbon::now()->subMonthsNoOverflow(2)->startOfMonth()->startOfDay();
            $last2MthEnd = Carbon::now()->subMonthsNoOverflow(2)->endOfMonth()->endOfDay();
            $last3MthStart = Carbon::now()->subMonthsNoOverflow(3)->startOfMonth()->startOfDay();
            $last3MthEnd = Carbon::now()->subMonthsNoOverflow(3)->endOfMonth()->endOfDay();
            $last4MthStart = Carbon::now()->subMonthsNoOverflow(4)->startOfMonth()->startOfDay();
            $last4MthEnd = Carbon::now()->subMonthsNoOverflow(4)->endOfMonth()->endOfDay();

            $currentMthAmountRecords = (int) $customer->vendRecords()
                ->whereBetween('date', [$currentMthStart, $currentMthEnd])
                ->sum('total_amount');
            $lastMthAmount = (int) $customer->vendRecords()
                ->whereBetween('date', [$lastMthStart, $lastMthEnd])
                ->sum('total_amount');
            $last2MthAmount = (int) $customer->vendRecords()
                ->whereBetween('date', [$last2MthStart, $last2MthEnd])
                ->sum('total_amount');
            $last3MthAmount = (int) $customer->vendRecords()
                ->whereBetween('date', [$last3MthStart, $last3MthEnd])
                ->sum('total_amount');
            $last4MthAmount = (int) $customer->vendRecords()
                ->whereBetween('date', [$last4MthStart, $last4MthEnd])
                ->sum('total_amount');

            $customer->update([
                'totals_json' => [
                    ...$trends,
                    'today_amount' => $todayAmount,
                    'today_count' => $todayCount,
                    'yesterday_amount' => (int) $records1->sum('total_amount'),
                    'yesterday_count' => (int) $records1->sum('total_count'),
                    'one_day_error_count' => $todayErrorCount,
                    'one_day_all_count' => $todayAllCount,
                    'one_day_error_rate' => $todayAllCount > 0
                        ? ($todayErrorCount / $todayAllCount) * 100
                        : 0,
                    'two_days_amount' => (int) $records2->sum('total_amount') + $todayAmount,
                    'two_days_count' => (int) $records2->sum('total_count') + $todayCount,
                    'two_days_all_count' => (int) $records2->sum('all_total_count') + $todayAllCount,
                    'two_days_error_count' => (int) $records2->sum('error_count') + $todayErrorCount,
                    'two_days_error_rate' => ($records2->sum('error_count') + $todayErrorCount) > 0
                        ? (($records2->sum('error_count') + $todayErrorCount) / ($records2->sum('all_total_count') + $todayAllCount)) * 100
                        : 0,
                    'seven_days_amount' => (int) $records7->sum('total_amount') + $todayAmount,
                    'seven_days_count' => (int) $records7->sum('total_count') + $todayCount,
                    'seven_days_all_count' => (int) $records7->sum('all_total_count') + $todayAllCount,
                    'seven_days_error_count' => (int) $records7->sum('error_count') + $todayErrorCount,
                    'seven_days_error_rate' => ($records7->sum('error_count') + $todayErrorCount) > 0
                        ? (($records7->sum('error_count') + $todayErrorCount) / ($records7->sum('all_total_count') + $todayAllCount)) * 100
                        : 0,
                    'thirty_days_amount' => (int) $records29->sum('total_amount') + $todayAmount,
                    'thirty_days_count' => (int) $records29->sum('total_count') + $todayCount,
                    'thirty_days_revenue' => (int) $records29->sum('revenue') + $todayRevenue,
                    'thirty_days_gross_profit' => (int) $records29->sum('gross_profit') + $todayGrossProfit,
                    'vend_records_amount_latest' => (int) $lifetime->sum('total_amount') + $todayAmount,
                    'vend_records_amount_average_day' => ((int) $lifetime->sum('total_amount') + $todayAmount) / $daysSinceStart,
                    'vend_records_thirty_days_amount' => (int) $records29->sum('total_amount') + $todayAmount,
                    'vend_records_thirty_days_amount_average' => ((int) $recordsFor30->sum('total_amount') + $todayAmount) / $daysFor30,
                    // Calendar-month sales totals — used by CustomerIndex.vue
                    // "Mthly Sales $" sub-column. Current month adds today's
                    // amount on top since vend_records doesn't carry today.
                    'current_mth_amount' => $currentMthAmountRecords + $todayAmount,
                    'last_mth_amount' => $lastMthAmount,
                    'last_2_mth_amount' => $last2MthAmount,
                    'last_3_mth_amount' => $last3MthAmount,
                    'last_4_mth_amount' => $last4MthAmount,
                ],
            ]);
        }
    }

    /**
     * touch_usage / cashless_usage / happy_hour for the dashboard's trend graphs. Touch and cashless are vending
     * machines only: a freezer or chiller has no keypad or cash to compare with. Happy Hour is any machine that
     * ran a slot in 30 days, smart freezers included (Brian, 2026-11-05). Keys always present (null otherwise),
     * so a machine that stops qualifying loses a stale graph.
     *
     * @return array{touch_usage: ?array, cashless_usage: ?array, happy_hour: ?array}
     */
    private function trends(Vend $vend, MachineHappyHourTrend $happyHourTrend): array
    {
        $isVending = ($vend->machine_type ?: Vend::MACHINE_TYPE_VENDING_MACHINE) === Vend::MACHINE_TYPE_VENDING_MACHINE;

        return ($isVending ? TransactionMix::forVend((int) $vend->id) : ['touch_usage' => null, 'cashless_usage' => null])
            + ['happy_hour' => $happyHourTrend->forVend((int) $vend->id)];
    }

    /**
     * Today's gross profit, by StoreVendsRecord's rule: a basket's header carries no cost (its items do),
     * so the cost of the items that dropped comes off here, as the nightly record does.
     */
    private function grossProfit($transactionQuery): int
    {
        $itemsCost = 'SELECT SUM('.DispenseVerdict::sqlSoldItemCost('vti').') FROM vend_transaction_items AS vti
            WHERE vti.vend_transaction_id = vend_transactions.id';

        return (int) $transactionQuery->clone()->isSuccessful()->sum(DB::raw("
            CASE
                WHEN vend_transactions.is_multiple = 1
                    THEN COALESCE(vend_transactions.revenue, 0) - COALESCE(({$itemsCost}), 0)
                ELSE COALESCE(vend_transactions.gross_profit, 0)
            END
        "));
    }

    private function calculateSuccessfulItemCount($transactionQuery): int
    {
        // Use SQL aggregation instead of loading all records
        // This is much faster and uses less memory

        // Units sold by the nightly record's rule (StoreVendsRecord): a basket = its lines that dropped, a single =
        // its qty unless it carries a fault. Settled rows only, like the amount beside it: a released T05 hold keeps
        // its success_qty but is REFUNDED, and a sale waiting for its AI audit is PENDING (Sales(qty) read 5 for
        // 3 units sold on 50001, 2026-11-03).
        $itemSale = DispenseVerdict::sqlSale('sold.vend_channel_error_code');

        $result = $transactionQuery
            ->clone()
            ->countsAsSale()
            ->leftJoin('vend_channel_errors', 'vend_transactions.vend_channel_error_id', '=', 'vend_channel_errors.id')
            ->selectRaw('
                SUM(
                    CASE
                        WHEN vend_transactions.is_multiple = 1 THEN
                            (SELECT COUNT(*) FROM vend_transaction_items AS sold
                             WHERE sold.vend_transaction_id = vend_transactions.id AND '.$itemSale.')
                        WHEN '.DispenseVerdict::sqlSaleById('vend_transactions.vend_channel_error_id', 'vend_channel_errors.code').'
                            THEN COALESCE(vend_transactions.qty, 1)
                        ELSE 0
                    END
                ) as total_count
            ')
            ->value('total_count');

        return (int) ($result ?? 0);
    }

    private function calculateErrorItemCount($transactionQuery): int
    {
        // Double-quoted SQL: the fault predicates are interpolated as {$vars},
        // never concatenated with '.…' (that left the PHP call literal in the
        // SQL and failed every run of this job, 2026-09-09).
        // The same faults StoreVendsRecord counts at night: a basket's items by their own code, a single by its header.
        $itemFault = DispenseVerdict::sqlFault('failed.vend_channel_error_code');
        $headerFault = DispenseVerdict::sqlFaultStrict('vend_transactions.vend_channel_error_id', 'vend_channel_errors.code');

        $result = $transactionQuery
            ->clone()
            ->leftJoin('vend_channel_errors', 'vend_transactions.vend_channel_error_id', '=', 'vend_channel_errors.id')
            ->selectRaw("
                SUM(
                    CASE
                        WHEN vend_transactions.is_multiple = 1 THEN
                            (SELECT COUNT(*) FROM vend_transaction_items AS failed
                             WHERE failed.vend_transaction_id = vend_transactions.id AND {$itemFault})
                        WHEN {$headerFault} THEN COALESCE(vend_transactions.qty, 1)
                        ELSE 0
                    END
                ) as error_count
            ")
            ->value('error_count');

        return (int) ($result ?? 0);
    }
}
