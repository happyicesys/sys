<?php

namespace Tests\Feature;

use App\Jobs\StoreVendProductRecords;
use App\Jobs\StoreVendsRecord;
use App\Models\Operator;
use App\Models\Vend;
use App\Models\VendProductRecord;
use App\Models\VendTransaction;
use App\Models\VendTransactionItem;
use App\Services\GpMetricsAggregator;
use App\Services\VendTransactionSalesAggregator;
use App\Support\ProductScopedSales;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A day of vend_product_records adds up to vend_records and gp_metrics (2026-12-04). It read low for three reasons:
 * sales with no product mapped had no row, basket lines counted at list price instead of what was charged, and
 * failed basket lines dropped although the basket was paid in full. Nov 2026: SG and LSH -0.9%, IDN -7.0%.
 */
class ProductRollupMatchesHeaderTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-11-08';

    private int $vendId;

    private int $operatorId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->operatorId = Operator::create(['code' => 'OP1', 'name' => 'Op', 'country_id' => 1])->id;
        $this->vendId = Vend::create(['code' => '9001', 'operator_id' => $this->operatorId])->id;
        DB::table('products')->insert([['id' => 701, 'name' => 'A'], ['id' => 702, 'name' => 'B'], ['id' => 703, 'name' => 'C']]);
        DB::table('vend_channel_errors')->insert(['id' => 7, 'code' => 7, 'desc' => 'Sensor']);
    }

    private function sale(string $order, int $cents, array $with = []): VendTransaction
    {
        return VendTransaction::forceCreate($with + [
            'order_id' => $order, 'vend_id' => $this->vendId, 'operator_id' => $this->operatorId, 'vend_channel_id' => 0,
            'amount' => $cents, 'qty' => 1, 'revenue' => $cents, 'gross_profit' => $cents, 'gst_vat_rate' => 0,
            'is_multiple' => false, 'transaction_datetime' => self::DAY.' 10:00:00',
            'settlement_status' => VendTransaction::SETTLEMENT_SETTLED,
        ]);
    }

    /** @param array<int, array{0:?int,1:?int,2?:?int,3?:int}> $lines product, list price, error code, unit cost */
    private function basket(string $order, int $cents, array $lines, array $with = []): void
    {
        $txn = $this->sale($order, $cents, $with + ['is_multiple' => true, 'qty' => count($lines)]);
        foreach ($lines as $line) {
            VendTransactionItem::forceCreate([
                'vend_transaction_id' => $txn->id, 'product_id' => $line[0], 'vend_channel_id' => 0,
                'unit_price_amount' => $line[1], 'vend_channel_error_code' => $line[2] ?? 0, 'unit_cost' => $line[3] ?? 0,
            ]);
        }
    }

    private function rollUp(): void
    {
        (new StoreVendsRecord(self::DAY, self::DAY))->handle();
        GpMetricsAggregator::persistDay(Carbon::parse(self::DAY));
        (new StoreVendProductRecords(self::DAY, self::DAY))->handle();
    }

    private function total(string $column = 'total_amount', ?int $product = -1): int
    {
        return (int) DB::table('vend_product_records')->where('date', self::DAY)
            ->when($product !== -1, fn ($q) => $product === null ? $q->whereNull('product_id') : $q->where('product_id', $product))
            ->sum($column);
    }

    private function assertTallies(): void
    {
        foreach (['total_amount', 'total_count', 'revenue', 'gross_profit', 'failure_amount', 'online_success_amount'] as $column) {
            $this->assertSame((int) DB::table('vend_records')->where('date', self::DAY)->sum($column), $this->total($column), $column);
        }
        $gp = (float) DB::table('gp_metrics')->where('txn_date', self::DAY)->sum('amount_cents');
        $this->assertEqualsWithDelta($gp, $this->total(), 3, 'gp_metrics rounds per product');
    }

    public function test_a_sale_with_no_product_mapped_is_counted_once_on_a_null_product_row(): void
    {
        $this->sale('S1', 250, ['product_id' => 701]);
        $this->sale('S2', 1015, ['product_id' => null]);
        $this->rollUp();

        $this->assertSame(1015, $this->total('total_amount', null));
        $this->assertTallies();

        // Rebuilding neither doubles the row (NULL escapes the unique key) nor keeps a duplicate a race left.
        $row = (array) DB::table('vend_product_records')->whereNull('product_id')->first();
        DB::table('vend_product_records')->insert(['id' => $row['id'] + 100] + $row);
        (new StoreVendProductRecords(self::DAY, self::DAY))->handle();
        $this->assertSame(1, DB::table('vend_product_records')->whereNull('product_id')->count());
        $this->assertTallies();
    }

    public function test_basket_lines_are_counted_at_what_was_charged(): void
    {
        // Promo: list 700, charged 500. Odd cents: 3 equal lines of 1000. Server price above the stored lines.
        $this->basket('B1', 500, [[701, 400, 0, 100], [702, 300, 0, 50]], ['revenue' => 459]);
        $this->basket('B2', 1000, [[701, 300], [702, 300], [703, 300]], ['revenue' => 917]);
        $this->basket('B3', 900, [[701, 0], [702, 400]]);
        $this->rollUp();

        $this->assertSame(500 + 1000 + 900, $this->total());
        $this->assertSame(333, $this->total('total_amount', 703));
        $this->assertTallies();
    }

    public function test_a_basket_with_unpriced_lines_still_adds_up(): void
    {
        // gp_metrics loses these (NULL price), so only the product table and vend_records are compared.
        $this->basket('B1', 777, [[701, null], [702, null]]);
        $this->rollUp();

        $this->assertSame([389, 388], [$this->total('total_amount', 701), $this->total('total_amount', 702)]);
        $this->assertSame(777, (int) DB::table('vend_records')->sum('total_amount'));
    }

    public function test_a_failed_basket_line_keeps_its_money_but_not_its_unit(): void
    {
        $this->basket('B1', 700, [[701, 400, 0, 100], [702, 300, 7, 80]]);
        $this->rollUp();

        $this->assertSame(300, $this->total('total_amount', 702));
        $this->assertSame(0, $this->total('total_count', 702));
        $this->assertSame(1, $this->total('failure_count', 702));
        $this->assertTallies();
    }

    public function test_a_basket_without_item_rows_is_counted(): void
    {
        $this->basket('B1', 320, [], ['product_id' => 701, 'qty' => 2]);
        $this->sale('FAILED', 999, ['product_id' => 701, 'vend_channel_error_id' => 7]);
        $this->rollUp();

        $this->assertSame(320, $this->total('total_amount', 701));
        $this->assertTallies();
    }

    public function test_the_live_today_figures_follow_the_same_rule(): void
    {
        Carbon::setTestNow(self::DAY.' 15:00:00');
        $this->basket('B1', 500, [[701, 400, 7], [702, 300]]);
        $this->rollUp();

        $live = VendTransactionSalesAggregator::productTotals(Carbon::today(), Carbon::today())->get()->keyBy('product_id');
        $scoped = ProductScopedSales::windowsFor([$this->vendId], [701]);

        $this->assertSame($this->total('total_amount', 701), (int) $live[701]->total_amount);
        $this->assertSame($this->total('total_amount', 702), (int) $live[702]->total_amount);
        $this->assertSame(300, (int) $live[701]->total_amount);
        $this->assertSame(0, (int) $live[701]->total_count);
        $this->assertSame(['amount' => 300, 'count' => 0], ['amount' => $scoped[$this->vendId]['seven_days_amount'], 'count' => $scoped[$this->vendId]['seven_days_count']]);
    }

    public function test_a_null_product_row_is_hidden_from_product_filters_and_product_limited_users(): void
    {
        $this->sale('S1', 250, ['product_id' => 701]);
        $this->sale('S2', 1015, ['product_id' => null]);
        $this->rollUp();

        $sum = fn (array $filter) => (int) VendProductRecord::applyProductFilters(DB::table('vend_product_records'), new \Illuminate\Http\Request($filter))->sum('total_amount');
        $this->assertSame(1265, $sum([]));
        $this->assertSame(250, $sum(['product_id' => [701]]));
        $this->assertSame(0, $sum(['product_category_id' => [5]]));

        foreach ([[701], []] as $allowed) {
            $query = \App\Support\ProductAccess::applyToColumn(DB::table('vend_product_records'), 'vend_product_records.product_id', $allowed);
            $this->assertSame($allowed ? 250 : 0, (int) $query->sum('total_amount'));
        }
    }
}
