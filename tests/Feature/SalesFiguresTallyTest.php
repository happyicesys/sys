<?php

namespace Tests\Feature;

use App\Jobs\ProcessGpMetricsDay;
use App\Jobs\SaveStockCount;
use App\Jobs\StoreVendProductRecords;
use App\Jobs\StoreVendsRecord;
use App\Jobs\Vend\SyncVendTransactionTotalsJson;
use App\Models\Customer;
use App\Models\Operator;
use App\Models\ProductMapping;
use App\Models\User;
use App\Models\Vend;
use App\Models\VendTransaction;
use App\Models\VendTransactionItem;
use App\Services\GpMetricsAggregator;
use App\Support\ProductAccess;
use App\Support\Sales\BasketHeaderCost;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Every total follows the sales transactions table (Brian, 2026-12-24): same sales, revenue without GST, and the
 * cost of what really dropped.
 */
class SalesFiguresTallyTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-12-26';

    private Vend $vend;

    private int $operatorId;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::DAY.' 15:00:00');
        $this->operatorId = Operator::create(['code' => 'OP1', 'name' => 'Op', 'country_id' => 1, 'gst_vat_rate' => 9])->id;
        $this->vend = Vend::create(['code' => '9001', 'operator_id' => $this->operatorId, 'begin_date' => '2026-01-01']);
        DB::table('products')->insert([['id' => 701, 'name' => 'A', 'code' => 'A1'], ['id' => 702, 'name' => 'B', 'code' => 'B1']]);
        DB::table('vend_channel_errors')->insert([['id' => 7, 'code' => 7, 'desc' => 'Sensor']]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        ProductAccess::flush();
        parent::tearDown();
    }

    private function sale(string $order, int $cents, array $with = []): VendTransaction
    {
        $revenue = (int) round($cents / 1.09);

        return VendTransaction::forceCreate($with + [
            'order_id' => $order, 'vend_id' => $this->vend->id, 'operator_id' => $this->operatorId, 'vend_channel_id' => 0,
            'amount' => $cents, 'qty' => 1, 'revenue' => $revenue, 'gross_profit' => $revenue, 'gst_vat_rate' => 9,
            'is_multiple' => false, 'transaction_datetime' => self::DAY.' 10:00:00', 'payment_method_id' => 1,
            'settlement_status' => VendTransaction::SETTLEMENT_SETTLED,
        ]);
    }

    private function item(VendTransaction $sale, int $product, int $price, int $cost, int $code = 0): void
    {
        VendTransactionItem::forceCreate(['vend_transaction_id' => $sale->id, 'product_id' => $product, 'vend_channel_id' => 0,
            'unit_price_amount' => $price, 'unit_cost' => $cost, 'vend_channel_error_code' => $code]);
    }

    /** One of each: a sold single, a failed single, a waiting sale, a basket with a failed line. */
    private function aDay(): void
    {
        $this->sale('S1', 218, ['product_id' => 701, 'unit_cost' => 80, 'gross_profit' => 120]);
        $this->sale('F1', 999, ['product_id' => 701, 'vend_channel_error_id' => 7, 'vend_transaction_json' => ['GET_TYPE' => 1]]);
        $this->sale('P1', 555, ['product_id' => 701, 'settlement_status' => VendTransaction::SETTLEMENT_PENDING]);
        $basket = $this->sale('B1', 545, ['is_multiple' => true, 'qty' => 2]);
        $this->item($basket, 701, 218, 80);
        $this->item($basket, 702, 327, 150, 7);
    }

    public function test_a_basket_line_is_without_gst_and_a_failed_line_costs_nothing_in_every_rollup(): void
    {
        $this->aDay();
        (new StoreVendsRecord(self::DAY, self::DAY))->handle();
        GpMetricsAggregator::persistDay(Carbon::parse(self::DAY));
        (new StoreVendProductRecords(self::DAY, self::DAY))->handle();

        // 218 + 545 with GST = 200 + 500 without; less 80 for the single and 80 for the line that dropped.
        $expected = [763, 700, 540];
        $read = fn (string $table, array $columns) => array_map(fn ($c) => (int) DB::table($table)->sum($c), $columns);
        $this->assertSame($expected, $read('vend_records', ['total_amount', 'revenue', 'gross_profit']));
        $this->assertSame($expected, $read('gp_metrics', ['amount_cents', 'revenue_cents', 'gross_profit_cents']));
        $this->assertSame($expected, $read('vend_product_records', ['total_amount', 'revenue', 'gross_profit']));
    }

    public function test_todays_machine_totals_follow_the_same_rule(): void
    {
        $this->aDay();
        SyncVendTransactionTotalsJson::dispatchSync($this->vend);

        $totals = $this->vend->fresh()->vend_transaction_totals_json;
        $this->assertSame([763, 700, 540, 2], [$totals['today_amount'], $totals['thirty_days_revenue'], $totals['thirty_days_gross_profit'], $totals['today_count']]);
        $this->assertSame(2, $totals['one_day_error_count']);
    }

    public function test_the_baskets_own_row_carries_the_cost_of_what_dropped(): void
    {
        $this->aDay();
        $basket = VendTransaction::withoutGlobalScopes()->where('order_id', 'B1')->first();
        BasketHeaderCost::sync($basket);

        $this->assertSame([80, 420], [(int) $basket->fresh()->unit_cost, (int) $basket->fresh()->gross_profit]);

        $single = VendTransaction::withoutGlobalScopes()->where('order_id', 'S1')->first();
        BasketHeaderCost::sync($single);
        $this->assertSame(120, (int) $single->fresh()->gross_profit);
    }

    public function test_stock_count_sales_leave_out_failed_and_waiting_sales_and_go_by_the_sale_date(): void
    {
        Http::fake();
        $site = Customer::create(['name' => 'Site', 'code' => 10771, 'operator_id' => $this->operatorId, 'status_id' => Customer::STATUS_ACTIVE]);
        $mapping = ProductMapping::create(['name' => 'Map', 'operator_id' => $this->operatorId, 'machine_type' => Vend::MACHINE_TYPE_VENDING_MACHINE]);
        $this->vend->update(['customer_id' => $site->id, 'product_mapping_id' => $mapping->id]);
        $this->aDay();
        $this->sale('OLD', 400, ['transaction_datetime' => '2026-12-20 10:00:00']); // arrived today, sold on the 20th
        SaveStockCount::dispatchSync(self::DAY, $this->vend->id);

        $row = DB::table('stock_counts')->where('vend_id', $this->vend->id)->first();
        $this->assertSame([763, 0], [(int) $row->cash_sales_amount, (int) $row->cashless_sales_amount]);
    }

    public function test_the_tally_check_rebuilds_new_days_and_only_lists_old_ones(): void
    {
        config(['sales.full_tally_from' => self::DAY]);
        $old = '2026-12-22';
        $this->sale('S1', 218, ['product_id' => 701]);
        $this->sale('S2', 218, ['product_id' => 701, 'transaction_datetime' => $old.' 10:00:00']);
        foreach ([self::DAY, $old] as $day) {
            (new StoreVendsRecord($day, $day))->handle();
            GpMetricsAggregator::persistDay(Carbon::parse($day));
            (new StoreVendProductRecords($day, $day))->handle();
        }
        $range = ['--from' => $old, '--to' => self::DAY, '--skip-cascade' => true];
        $this->artisan('reconcile:sales-rollups', $range)->expectsOutputToContain('All days tally')->assertSuccessful();

        DB::table('vend_product_records')->update(['revenue' => 0]);
        Bus::fake();
        $this->artisan('reconcile:sales-rollups', $range)->expectsOutputToContain('listed only')->assertSuccessful();
        Bus::assertChained([
            fn (StoreVendsRecord $job) => true, fn (ProcessGpMetricsDay $job) => true, fn (StoreVendProductRecords $job) => true,
            fn (\App\Jobs\Reconciliation\RebuildAccountingDayTotals $job) => true,
        ]);
        $this->assertCount(1, Bus::dispatched(StoreVendsRecord::class), 'only the day on or after the start date is rebuilt');
    }

    public function test_the_profit_pages_are_told_which_sales_have_no_product_or_no_cost(): void
    {
        $this->sale('S1', 218, ['product_id' => 701, 'unit_cost' => 80]);
        $this->sale('S2', 327, ['product_id' => 702, 'unit_cost' => 0]);
        $this->sale('S3', 109, ['product_id' => null]);

        $url = '/reports/gp/missing-cost?visited=true&currentMonth=2026-12&is_binded_customer=all';
        $user = User::factory()->create(['operator_id' => $this->operatorId]);
        $this->actingAs($user)->getJson($url)->assertForbidden();

        Permission::findOrCreate('read reports');
        $user->givePermissionTo([Permission::findOrCreate('read reports-gp'), 'read reports']);
        $this->actingAs($user->fresh())->getJson($url)->assertOk()
            ->assertJson(['no_product' => ['qty' => 1, 'amount' => 1.09], 'no_cost' => ['qty' => 1, 'amount' => 3.27, 'products' => 1],
                'products' => [['id' => 702, 'code' => 'B1']]]);
    }

    public function test_past_baskets_are_corrected_only_with_apply_and_never_their_amount(): void
    {
        $basket = $this->sale('OLD', 545, ['is_multiple' => true, 'qty' => 2, 'gst_vat_rate' => 0, 'revenue' => 545, 'gross_profit' => 545,
            'transaction_datetime' => '2026-11-05 10:00:00']);
        $this->item($basket, 701, 218, 80);
        $this->item($basket, 702, 327, 150, 7);
        $single = $this->sale('SINGLE', 218, ['transaction_datetime' => '2026-11-05 11:00:00', 'gst_vat_rate' => 0, 'revenue' => 218]);
        $read = fn (VendTransaction $s) => array_map('intval', (array) DB::table('vend_transactions')->where('id', $s->id)
            ->first(['amount', 'gst_vat_rate', 'revenue', 'unit_cost', 'gross_profit', 'gross_profit_margin']));
        $before = [$read($basket), $read($single)];

        $this->artisan('sales:backfill-basket-figures')->assertFailed();
        $this->artisan('sales:backfill-basket-figures', ['--from' => '2026-11', '--to' => '2026-11'])->assertSuccessful();
        $this->assertSame($before, [$read($basket), $read($single)], 'a dry run writes nothing');

        $this->artisan('sales:backfill-basket-figures', ['--from' => '2026-11', '--to' => '2026-11', '--apply' => true])->assertSuccessful();
        $this->assertSame([545, 9, 500, 80, 420, 84], array_values($read($basket)));
        $this->assertSame($before[1], $read($single));

        foreach (glob(storage_path('app/basket-figures-before-20261226-*.csv')) as $file) {
            $this->assertStringContainsString($basket->id.',0.00,545,', file_get_contents($file));
            unlink($file);
        }
    }

    /** Nobody refreshed these two kinds, so their last "30 days" stayed on screen for good. */
    public function test_the_nightly_refresh_also_covers_machines_without_a_site_and_sites_without_a_machine(): void
    {
        $old = ['today_amount' => 0, 'thirty_days_amount' => 141, 'thirty_days_revenue' => 129, 'last_mth_amount' => 500];
        $zero = ['today_amount' => 0, 'thirty_days_amount' => 0, 'last_mth_amount' => 0];
        $this->vend->update(['is_active' => false, 'vend_transaction_totals_json' => $old]);
        $done = Vend::create(['code' => '9002', 'operator_id' => $this->operatorId, 'vend_transaction_totals_json' => $zero]);
        $site = Customer::create(['code' => 'C1', 'name' => 'Closed', 'operator_id' => $this->operatorId]);
        $site->forceFill(['totals_json' => $old])->save();

        Bus::fake([SyncVendTransactionTotalsJson::class]);
        $this->artisan('sync:totals-json')->assertSuccessful();
        $ids = Bus::dispatched(SyncVendTransactionTotalsJson::class)->map->uniqueId()->sort()->values()->all();
        $this->assertSame(['customer_'.$site->id, 'vend_'.$this->vend->id], $ids);
        $this->assertNotContains('vend_'.$done->id, $ids);

        Bus::dispatched(SyncVendTransactionTotalsJson::class)->each(fn ($job) => app()->call([$job, 'handle']));
        $this->assertSame(0, (int) $this->vend->fresh()->vend_transaction_totals_json['thirty_days_amount']);
        $this->assertSame(0, (int) $site->fresh()->totals_json['thirty_days_amount']);
    }

    public function test_a_partner_sees_its_share_of_what_the_basket_was_paid_not_the_list_prices(): void
    {
        // Two items at 3.00 and 5.00, 2.00 off with a voucher: 6.00 paid, so product 701 brought in 2.00.
        $basket = $this->sale('B1', 600, ['is_multiple' => true, 'qty' => 2]);
        $this->item($basket, 701, 300, 80);
        $this->item($basket, 702, 500, 150);

        $user = User::factory()->create(['operator_id' => $this->operatorId, 'product_access_mode' => ProductAccess::MODE_LIST]);
        $user->givePermissionTo(Permission::findOrCreate('read transactions'));
        DB::table('product_user')->insert(['user_id' => $user->id, 'product_id' => 701]);
        ProductAccess::flush();

        $page = $this->actingAs($user->fresh())
            ->get('/vends/transactions?visited=true&date_from='.self::DAY.' 00:00:00&date_to='.self::DAY.' 23:59:59')->assertOk();
        $totals = json_decode(json_encode($page->viewData('page')['props']['totals']), true);
        $this->assertTrue($totals['product_restricted']);
        $this->assertEquals(200, $totals['product_attributed_amount']);
        $this->assertEquals(400, $totals['product_excluded_amount']);
    }
}
