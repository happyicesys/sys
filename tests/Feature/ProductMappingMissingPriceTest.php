<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductMapping;
use App\Models\ProductMappingItem;
use App\Models\SellingPrice;
use App\Models\User;
use App\Models\Vend;
use App\Services\ProductMapping\MissingSellingPrices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Product Mapping warns about a mapped product with no selling price (Brian, 2026-12-05: 50002's tiles 41–44 read
 * "Unavailable" — EZ-101/102/106/110 were mapped with no price, and nothing in mark1 said so).
 */
class ProductMappingMissingPriceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('operators')->insertOrIgnore([
            'id' => 1, 'code' => 'HIPL', 'name' => 'HIPL', 'country_id' => 1,
            'timezone' => 'Asia/Singapore', 'is_active' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function product(string $code, array $prices = []): Product
    {
        $product = Product::forceCreate(['code' => $code, 'name' => "Product {$code}", 'operator_id' => 1, 'is_active' => true]);
        foreach ($prices as $type => $amount) {
            SellingPrice::forceCreate(['product_id' => $product->id, 'type' => $type, 'amount' => $amount]);
        }

        return $product;
    }

    private function mapping(string $type = Vend::MACHINE_TYPE_SMART_FREEZER): ProductMapping
    {
        return ProductMapping::forceCreate([
            'name' => 'Mapping '.$type, 'operator_id' => 1, 'is_active' => true,
            'machine_type' => $type, 'is_smart' => $type === Vend::MACHINE_TYPE_SMART_FREEZER,
        ]);
    }

    private function item(ProductMapping $mapping, Product $product, string $code): void
    {
        ProductMappingItem::forceCreate(['product_mapping_id' => $mapping->id, 'product_id' => $product->id, 'channel_code' => $code]);
    }

    private function machine(int $code, ProductMapping $mapping, ?int $siteRp, string $type, bool $serverPrice): Vend
    {
        $site = Customer::create([
            'name' => "Site {$code}", 'code' => $code, 'operator_id' => 1,
            'status_id' => Customer::STATUS_ACTIVE, 'selling_price_type' => $siteRp,
        ]);

        return Vend::forceCreate([
            'code' => $code, 'operator_id' => 1, 'customer_id' => $site->id, 'product_mapping_id' => $mapping->id,
            'machine_type' => $type, 'is_active' => 1, 'is_using_server_price' => $serverPrice,
        ]);
    }

    public function test_a_freezer_mapping_lists_products_without_a_price_for_its_sites_rp(): void
    {
        $mapping = $this->mapping();
        $priced = $this->product('CC-01', [SellingPrice::TYPE_2 => 790]);
        $otherRpOnly = $this->product('EZ-102', [SellingPrice::TYPE_1 => 790]);
        $none = $this->product('EZ-101');
        $this->item($mapping, $priced, '11');
        $this->item($mapping, $otherRpOnly, '42');
        $this->item($mapping, $none, '41');
        $this->item($mapping, $none, '43'); // the same SKU on two codes is one line
        // A freezer always sells at the server price, whatever the stored flag says.
        $this->machine(50002, $mapping, SellingPrice::TYPE_2, Vend::MACHINE_TYPE_SMART_FREEZER, false);

        $result = app(MissingSellingPrices::class)->forMapping($mapping);

        $this->assertSame(['RP2'], $result['price_types']);
        $this->assertSame([
            ['EZ-101', ['41', '43'], ['RP2'], false],
            ['EZ-102', ['42'], ['RP2'], true],
        ], array_map(fn ($m) => [$m['code'], $m['channel_codes'], $m['missing'], $m['has_any_price']], $result['items']));
    }

    public function test_a_vending_machine_on_board_price_asks_for_no_rp_but_a_product_with_no_price_still_shows(): void
    {
        $mapping = $this->mapping(Vend::MACHINE_TYPE_VENDING_MACHINE);
        $this->item($mapping, $this->product('A', [SellingPrice::TYPE_3 => 150]), '11');
        $this->item($mapping, $this->product('B'), '12');
        $this->machine(2001, $mapping, SellingPrice::TYPE_2, Vend::MACHINE_TYPE_VENDING_MACHINE, false);

        $result = app(MissingSellingPrices::class)->forMapping($mapping);

        $this->assertSame([], $result['price_types']);
        $this->assertSame(['B'], array_column($result['items'], 'code'));
    }

    public function test_a_zero_price_counts_as_missing_and_a_chiller_mapping_is_skipped(): void
    {
        $mapping = $this->mapping();
        $this->item($mapping, $this->product('Z', [SellingPrice::TYPE_2 => 0]), '11');
        $this->assertSame(['Z'], array_column(app(MissingSellingPrices::class)->forMapping($mapping)['items'], 'code'));

        $chiller = $this->mapping(Vend::MACHINE_TYPE_SMART_CHILLER);
        $this->item($chiller, $this->product('C'), '101');
        $this->assertSame([], app(MissingSellingPrices::class)->forMapping($chiller)['items']);
    }

    public function test_the_edit_page_carries_the_warning(): void
    {
        $mapping = $this->mapping();
        $this->item($mapping, $this->product('EZ-101'), '41');
        $this->machine(50002, $mapping, SellingPrice::TYPE_2, Vend::MACHINE_TYPE_SMART_FREEZER, true);
        $user = User::factory()->create(['operator_id' => 1]);
        Permission::findOrCreate('read product-mappings', 'web');
        $user->givePermissionTo('read product-mappings');

        $this->actingAs($user)->get("/product-mappings/{$mapping->id}/edit")->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('missingPrices.price_types', ['RP2'])
                ->where('missingPrices.items.0.code', 'EZ-101')
                ->where('missingPrices.items.0.missing', ['RP2']));
    }
}
