<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Operator;
use App\Models\PaymentGatewayLog;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductMapping;
use App\Models\ProductMappingItem;
use App\Models\Vend;
use App\Models\VendChannelError;
use App\Models\VendTransaction;
use App\Services\GatewayVendTransactionService;
use App\Services\VendTransactionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * A basket header has no single product, so its GST rate is the selling operator's (2026-12-04: the TRADE
 * ingest stored 0, so revenue and gross profit held the GST, and a TRADE filling a QR row erased its rate).
 */
class BasketGstRateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Carbon::setTestNow('2026-12-04 12:00:00');
        PaymentMethod::firstOrCreate(['code' => 1], ['name' => 'Card Terminal', 'is_active' => true]);
        VendChannelError::firstOrCreate(['code' => 0], ['desc' => 'No Malfunction (0)']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function operator(float $rate): Operator
    {
        static $n = 0;
        $n++;

        return Operator::forceCreate(['name' => "Operator {$n}", 'code' => "GST{$n}", 'timezone' => 'Asia/Singapore', 'gst_vat_rate' => $rate, 'is_active' => true]);
    }

    /** The machine row belongs to $machineOperator (default the Site's); the Site's operator sells. */
    private function machine(int $code, Operator $seller, Operator $productOwner, string $type = Vend::MACHINE_TYPE_VENDING_MACHINE, ?Operator $machineOperator = null): Vend
    {
        $customer = Customer::create(['name' => "Site {$code}", 'code' => "S{$code}", 'operator_id' => $seller->id, 'status_id' => Customer::STATUS_ACTIVE]);
        $mapping = ProductMapping::create(['name' => "Mapping {$code}", 'machine_type' => $type, 'is_active' => true, 'operator_id' => $seller->id]);
        $vend = new Vend;
        $vend->forceFill([
            'code' => $code, 'machine_type' => $type, 'is_active' => 1, 'operator_id' => ($machineOperator ?? $seller)->id,
            'vend_model_id' => 1, 'product_mapping_id' => $mapping->id, 'customer_id' => $customer->id,
        ])->save();
        foreach ([11 => 545, 12 => 545] as $channel => $price) {
            $product = Product::forceCreate(['code' => "P{$channel}-{$code}", 'name' => "Item {$channel}", 'operator_id' => $productOwner->id]);
            DB::table('unit_costs')->insert(['product_id' => $product->id, 'cost' => 100, 'is_current' => 1, 'date_from' => '2026-01-01', 'created_at' => now(), 'updated_at' => now()]);
            ProductMappingItem::create(['product_mapping_id' => $mapping->id, 'channel_code' => (string) $channel, 'product_id' => $product->id, 'sequence' => $channel]);
            DB::table('vend_channels')->insert([
                'vend_id' => $vend->id, 'code' => $channel, 'product_id' => $product->id, 'amount' => $price,
                'qty' => 5, 'capacity' => 10, 'is_active' => 1, 'error_rate_json' => '{}',
            ]);
        }

        return $vend->fresh();
    }

    private function trade(Vend $vend, string $orderId, array $channels, array $extra = []): VendTransaction
    {
        app(VendTransactionService::class)->create($vend, array_merge([
            'ORDRID' => $orderId, 'PAY_TYPE' => 1, 'TIME' => now()->format('Y-m-d H:i:s'), 'TXN_SRC' => 1,
            'Price' => number_format(5.45 * count($channels), 2, '.', ''),
            'transf_info' => array_map(fn ($c) => ['SId' => $c, 'SErr' => 0], $channels),
        ], $extra));

        return $this->sale($orderId);
    }

    private function sale(string $orderId): VendTransaction
    {
        return VendTransaction::withoutGlobalScopes()->where('order_id', $orderId)->firstOrFail();
    }

    private function assertMoney(VendTransaction $sale, float $rate, int $revenue, int $grossProfit): void
    {
        $this->assertSame($rate, (float) $sale->gst_vat_rate);
        $this->assertSame($revenue, (int) $sale->revenue);
        $this->assertSame($grossProfit, (int) $sale->gross_profit);
    }

    public function test_a_vending_basket_takes_the_selling_operators_rate(): void
    {
        $nine = $this->operator(9);
        $sale = $this->trade($this->machine(4811, $nine, $nine), 'B-4811', [11, 12]);

        $this->assertTrue((bool) $sale->is_multiple);
        $this->assertSame(1090, (int) $sale->amount);
        $this->assertMoney($sale, 9.0, 1000, 1000); // header cost is 0; the items carry it
        $this->assertSame(2, DB::table('vend_transaction_items')->where('vend_transaction_id', $sale->id)->count());
    }

    public function test_a_freezer_basket_takes_the_selling_operators_rate(): void
    {
        $nine = $this->operator(9);
        $vend = $this->machine(50098, $nine, $nine, Vend::MACHINE_TYPE_SMART_FREEZER);

        $this->assertMoney($this->trade($vend, 'B-50098', [11, 12]), 9.0, 1000, 1000);
    }

    public function test_a_zero_rate_seller_stays_at_zero_even_with_products_of_a_nine_percent_operator(): void
    {
        $vend = $this->machine(4812, $this->operator(0), $this->operator(9));

        $this->assertMoney($this->trade($vend, 'B-4812', [11, 12]), 0.0, 1090, 1090);
    }

    public function test_the_sites_operator_decides_not_the_machines_or_the_products(): void
    {
        $zero = $this->operator(0);
        $vend = $this->machine(4813, $this->operator(9), $zero, machineOperator: $zero);

        $this->assertMoney($this->trade($vend, 'B-4813', [11, 12]), 9.0, 1000, 1000);
    }

    public function test_a_machine_with_no_site_uses_its_own_operator(): void
    {
        $nine = $this->operator(9);
        $vend = $this->machine(4814, $nine, $nine);
        DB::table('vends')->where('id', $vend->id)->update(['customer_id' => null]);

        $this->assertMoney($this->trade($vend->fresh(), 'B-4814', [11, 12]), 9.0, 1000, 1000);
    }

    public function test_a_single_sale_keeps_its_products_operators_rate(): void
    {
        $nine = $this->operator(9);
        $this->assertMoney($this->trade($this->machine(4815, $nine, $nine), 'S-4815', [11]), 9.0, 500, 400);
        $this->assertMoney($this->trade($this->machine(4816, $this->operator(0), $nine), 'S-4816', [11]), 9.0, 500, 400);
    }

    public function test_a_single_sale_with_no_product_takes_the_selling_operators_rate(): void
    {
        $nine = $this->operator(9);
        $vend = $this->machine(4817, $nine, $nine);
        DB::table('product_mapping_items')->where('product_mapping_id', $vend->product_mapping_id)->delete();

        $this->assertMoney($this->trade($vend->fresh(), 'S-4817', [11]), 9.0, 500, 500);
    }

    private function precreate(Vend $vend, string $orderId): VendTransaction
    {
        $log = PaymentGatewayLog::create([
            'order_id' => $orderId, 'vend_id' => $vend->id, 'vend_code' => (string) $vend->code,
            'amount' => 10.90, 'status' => PaymentGatewayLog::STATUS_APPROVE, 'txn_src' => 1,
            'vend_channels_json' => [['id' => null, 'code' => 11], ['id' => null, 'code' => 12]],
        ]);
        app(GatewayVendTransactionService::class)->createFromPaymentGatewayLog($log->fresh());

        return $this->sale($orderId);
    }

    public function test_a_gateway_basket_keeps_its_rate_when_the_trade_lands(): void
    {
        $nine = $this->operator(9);
        $vend = $this->machine(4818, $nine, $nine);
        $this->assertMoney($this->precreate($vend, '26120400000004818'), 9.0, 1000, 1000);

        $sale = $this->trade($vend, '26120400000004818', [11, 12]);

        $this->assertTrue((bool) $sale->is_found_in_transaction);
        $this->assertMoney($sale, 9.0, 1000, 1000);
    }

    public function test_a_gateway_basket_follows_the_operator_stored_at_payment(): void
    {
        $nine = $this->operator(9);
        $vend = $this->machine(4819, $nine, $nine);
        $this->precreate($vend, '26120400000004819');
        DB::table('customers')->where('id', $vend->customer_id)->update(['operator_id' => $this->operator(0)->id]);

        $sale = $this->trade($vend->fresh(), '26120400000004819', [11, 12]);

        $this->assertSame($nine->id, (int) $sale->operator_id);
        $this->assertMoney($sale, 9.0, 1000, 1000);
    }
}
