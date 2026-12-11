<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductMapping;
use App\Models\ProductMappingItem;
use App\Models\SellingPrice;
use App\Models\User;
use App\Models\Vend;
use App\Services\ProductMapping\MenuPreviewPrices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Product Mapping → Edit draws a mock of the machine's menu screen from the saved mapping (Brian, 2026-12-11:
 * "RP2 as reference … auto update after every save"). The page needs every mapped product's price on each RP and
 * the RPs the bound machines' Sites sell at.
 */
class ProductMappingMenuPreviewTest extends TestCase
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
        foreach ($prices as $type => $cents) {
            $this->price($product, $type, $cents);
        }

        return $product;
    }

    /** Stored cents; the model's mutator takes dollars, so write the row as the page reads it. */
    private function price(Product $product, int $type, int $cents): void
    {
        DB::table('selling_prices')->insert(['product_id' => $product->id, 'type' => $type, 'amount' => $cents, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function mapping(string $type): ProductMapping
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

    public function test_prices_per_rp_and_the_sites_rps_of_server_price_machines(): void
    {
        $mapping = $this->mapping(Vend::MACHINE_TYPE_VENDING_MACHINE);
        $a = $this->product('A', [SellingPrice::TYPE_1 => 150, SellingPrice::TYPE_2 => 180]);
        $b = $this->product('B', [SellingPrice::TYPE_3 => 220]);
        $this->product('NOT-MAPPED', [SellingPrice::TYPE_2 => 999]);
        $this->item($mapping, $a, '11');
        $this->item($mapping, $a, '12');
        $this->item($mapping, $b, '13');
        // A newer row for the same RP wins, as in the menu feeds.
        $this->price($a, SellingPrice::TYPE_2, 190);

        $this->machine(2001, $mapping, SellingPrice::TYPE_2, Vend::MACHINE_TYPE_VENDING_MACHINE, true);
        $this->machine(2002, $mapping, SellingPrice::TYPE_2, Vend::MACHINE_TYPE_VENDING_MACHINE, true);
        $this->machine(2003, $mapping, SellingPrice::TYPE_3, Vend::MACHINE_TYPE_VENDING_MACHINE, true);
        // On board price: its Site's RP is not what it sells at.
        $this->machine(2004, $mapping, SellingPrice::TYPE_5, Vend::MACHINE_TYPE_VENDING_MACHINE, false);

        $result = app(MenuPreviewPrices::class)->forMapping($mapping);

        $this->assertSame(SellingPrice::TYPE_2, $result['default_type']);
        $this->assertSame([
            $a->id => [SellingPrice::TYPE_1 => 150, SellingPrice::TYPE_2 => 190],
            $b->id => [SellingPrice::TYPE_3 => 220],
        ], $result['prices']);
        $this->assertSame([
            ['type' => SellingPrice::TYPE_2, 'label' => 'RP2', 'machines' => 2],
            ['type' => SellingPrice::TYPE_3, 'label' => 'RP3', 'machines' => 1],
        ], $result['site_types']);
    }

    public function test_a_freezer_counts_whatever_its_flag_says_and_a_chiller_gets_nothing(): void
    {
        $freezer = $this->mapping(Vend::MACHINE_TYPE_SMART_FREEZER);
        $this->item($freezer, $this->product('EZ-1', [SellingPrice::TYPE_2 => 390]), '11');
        $this->machine(50002, $freezer, SellingPrice::TYPE_2, Vend::MACHINE_TYPE_SMART_FREEZER, false);
        $this->assertSame([['type' => 2, 'label' => 'RP2', 'machines' => 1]], app(MenuPreviewPrices::class)->forMapping($freezer)['site_types']);

        $chiller = $this->mapping(Vend::MACHINE_TYPE_SMART_CHILLER);
        $this->item($chiller, $this->product('C', [SellingPrice::TYPE_2 => 300]), '101');
        $this->assertSame(['default_type' => 2, 'prices' => [], 'site_types' => []], app(MenuPreviewPrices::class)->forMapping($chiller));
    }

    public function test_the_edit_page_carries_the_preview(): void
    {
        $mapping = $this->mapping(Vend::MACHINE_TYPE_SMART_FREEZER);
        $product = $this->product('EZ-101', [SellingPrice::TYPE_2 => 450]);
        $this->item($mapping, $product, '41');
        $user = User::factory()->create(['operator_id' => 1]);
        Permission::findOrCreate('read product-mappings', 'web');
        $user->givePermissionTo('read product-mappings');

        $this->actingAs($user)->get("/product-mappings/{$mapping->id}/edit")->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('menuPreview.default_type', 2)
                ->where("menuPreview.prices.{$product->id}.2", 450));
    }
}
