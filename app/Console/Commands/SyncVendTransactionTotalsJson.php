<?php

namespace App\Console\Commands;

use App\Jobs\Vend\SyncVendTransactionTotalsJson as SyncTotalsJson;
use App\Models\Customer;
use App\Models\Vend;
use Illuminate\Console\Command;

class SyncVendTransactionTotalsJson extends Command
{
    private const ROLLING_KEYS = [
        'today_amount', 'yesterday_amount', 'two_days_amount', 'seven_days_amount', 'thirty_days_amount',
        'thirty_days_revenue', 'thirty_days_gross_profit', 'vend_records_thirty_days_amount_average',
        'current_mth_amount', 'last_mth_amount', 'last_2_mth_amount', 'last_3_mth_amount', 'last_4_mth_amount',
    ];

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'sync:totals-json';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Sync transaction total json';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        $vends = Vend::with('customer')->has('customer')->where('is_active', true)->get();

        foreach ($vends as $vend) {
            SyncTotalsJson::dispatch($vend);
        }

        // A machine that is inactive or has no Site, and a Site that lost its machine, are not covered above and
        // nothing else touches them, so their last "30 days" stayed on screen for good (2026-12-24: 31 machines and
        // 368 Sites on SG). Refresh each one until its rolling figures have run down to zero.
        $restVends = Vend::query()->whereNotIn('id', $vends->modelKeys())
            ->whereRaw(self::stillShowsSales('vend_transaction_totals_json'))->get();
        foreach ($restVends as $vend) {
            SyncTotalsJson::dispatch($vend)->onQueue('low');
        }

        $restCustomers = Customer::query()->whereNotIn('id', $vends->pluck('customer_id')->filter()->unique()->values())
            ->whereRaw(self::stillShowsSales('totals_json'))->get();
        foreach ($restCustomers as $customer) {
            SyncTotalsJson::dispatch($customer)->onQueue('low');
        }

        return self::SUCCESS;
    }

    /** SQL: any figure that moves with the calendar is not zero yet. */
    private static function stillShowsSales(string $column): string
    {
        $terms = array_map(
            fn (string $key) => "COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT({$column}, '$.{$key}')) AS DECIMAL(20,2)), 0) <> 0",
            self::ROLLING_KEYS
        );

        return '('.implode(' OR ', $terms).')';
    }
}
