<?php

namespace Tests\Feature;

use App\Jobs\PublishMqtt;
use App\Jobs\Vend\SaveVendChannelsJson;
use App\Jobs\Vend\SyncVendChannelErrorLog;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductMapping;
use App\Models\ProductMappingItem;
use App\Models\SellingPrice;
use App\Models\User;
use App\Models\Vend;
use App\Models\VendChannel;
use App\Services\Freezer\FreezerChannelSync;
use App\Support\FreezerBasketLayout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * A freezer SKU has one capacity per basket width (Daniel, 2026-12-07): pieces per slot when the basket holds
 * up to 3 slots, 4 or 5 (his example 20 / 14 / 10). A blank 4 or 5 uses the 3 figure. Baskets 1 and 4 still
 * halve it, and a shared slot (only in a basket of up to 3) halves it again.
 */
class FreezerCapacityBySlotCountTest extends TestCase
{
    use RefreshDatabase;

    private int $codes = 51000;

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Database\Eloquent\Model::reguard();
        Cache::flush();
        Queue::fake([SyncVendChannelErrorLog::class, SaveVendChannelsJson::class, PublishMqtt::class]);
    }

    private function product(?int $three = 20, ?int $four = 14, ?int $five = 10): Product
    {
        $product = Product::create([
            'code' => 'P-'.uniqid(), 'name' => 'Product', 'operator_id' => 1, 'is_active' => true,
            'freezer_slot_qty' => $three, 'freezer_slot_qty_4' => $four, 'freezer_slot_qty_5' => $five,
        ]);
        SellingPrice::create(['product_id' => $product->id, 'type' => SellingPrice::TYPE_2, 'amount' => 3.00]);

        return $product;
    }

    /** @param  array<int, array{0:int, 1?:list<array{from:int,to:int,split:string}>}>  $baskets  basket => [divisions, groups] */
    private function layout(array $baskets): FreezerBasketLayout
    {
        $json = [];
        foreach ($baskets as $basket => $entry) {
            $json[] = ['basket' => $basket, 'divisions' => $entry[0], 'groups' => $entry[1] ?? []];
        }

        return FreezerBasketLayout::from($json);
    }

    private function capacity(Product $product, string $code, FreezerBasketLayout $layout): int
    {
        return ProductMappingItem::productDefaultCapacity($product, Vend::MACHINE_TYPE_SMART_FREEZER, $code, $layout);
    }

    public function test_the_figure_follows_how_many_slots_the_basket_has(): void
    {
        $product = $this->product();

        $this->assertSame(20, $this->capacity($product, '21', $this->layout([2 => [1]])));
        $this->assertSame(20, $this->capacity($product, '22', $this->layout([2 => [2]])));
        $this->assertSame(20, $this->capacity($product, '23', $this->layout([2 => [3]])));
        $this->assertSame(14, $this->capacity($product, '24', $this->layout([2 => [4]])));
        $this->assertSame(10, $this->capacity($product, '25', $this->layout([2 => [5]])));
    }

    public function test_baskets_one_and_four_halve_whichever_figure_applies(): void
    {
        $product = $this->product();

        $this->assertSame(10, $this->capacity($product, '13', $this->layout([1 => [3]])));
        $this->assertSame(7, $this->capacity($product, '44', $this->layout([4 => [4]])));
        $this->assertSame(5, $this->capacity($product, '15', $this->layout([1 => [5]])));
    }

    public function test_a_shared_slot_in_a_three_slot_basket_takes_half_the_three_figure(): void
    {
        $product = $this->product();
        // Four codes in three physical slots: 21 + 22 share the first one.
        $layout = $this->layout([2 => [4, [['from' => 1, 'to' => 2, 'split' => FreezerBasketLayout::UP_DOWN]]], 1 => [4, [['from' => 1, 'to' => 2, 'split' => FreezerBasketLayout::LEFT_RIGHT]]]]);

        $this->assertSame(10, $this->capacity($product, '21', $layout), 'half of the 3 figure, not of the 4 figure');
        $this->assertSame(10, $this->capacity($product, '22', $layout));
        $this->assertSame(20, $this->capacity($product, '23', $layout), 'its own slot in a 3-slot basket');
        $this->assertSame(5, $this->capacity($product, '11', $layout), 'basket 1 and shared: a quarter');
    }

    public function test_a_blank_four_or_five_uses_the_three_figure(): void
    {
        $product = $this->product(20, null, null);

        $this->assertSame(20, $this->capacity($product, '24', $this->layout([2 => [4]])));
        $this->assertSame(20, $this->capacity($product, '25', $this->layout([2 => [5]])));
        $this->assertSame(0, $this->capacity($this->product(null, 14, 10), '21', $this->layout([2 => [3]])), 'no 3 figure = unmeasured there');
        $this->assertSame(14, $this->capacity($this->product(null, 14, 10), '24', $this->layout([2 => [4]])));
    }

    public function test_no_layout_reads_as_today(): void
    {
        $item = new ProductMappingItem(['channel_code' => '21']);
        $item->setRelation('product', $this->product());

        $this->assertSame(20, $item->effectiveCapacity(Vend::MACHINE_TYPE_SMART_FREEZER));
    }

    public function test_the_freezer_takes_the_figure_of_its_basket_and_follows_a_product_save(): void
    {
        $product = $this->product();
        $mapping = ProductMapping::create([
            'name' => 'Layout', 'machine_type' => Vend::MACHINE_TYPE_SMART_FREEZER, 'is_smart' => true, 'is_active' => true, 'operator_id' => 1,
            'basket_layout_json' => [['basket' => 2, 'divisions' => 5, 'groups' => []], ['basket' => 3, 'divisions' => 4, 'groups' => []], ['basket' => 5, 'divisions' => 3, 'groups' => []]],
        ]);
        foreach (['21', '31', '51'] as $code) {
            $other = $code === '21' ? $product : $this->product();
            ProductMappingItem::create(['product_mapping_id' => $mapping->id, 'channel_code' => $code, 'product_id' => $code === '21' ? $product->id : $other->id]);
        }
        $customer = Customer::create(['name' => 'Site', 'code' => 'FS1', 'operator_id' => 1, 'status_id' => Customer::STATUS_ACTIVE, 'selling_price_type' => SellingPrice::TYPE_2]);
        $vend = Vend::create([
            'code' => ++$this->codes, 'machine_type' => Vend::MACHINE_TYPE_SMART_FREEZER, 'is_active' => 1, 'operator_id' => 1,
            'vend_model_id' => 1, 'customer_id' => $customer->id, 'product_mapping_id' => $mapping->id, 'is_using_server_price' => true,
        ]);
        app(FreezerChannelSync::class)->sync($vend);
        $capacity = fn (int $code) => (int) VendChannel::where('vend_id', $vend->id)->where('code', $code)->value('capacity');

        $this->assertSame(10, $capacity(21), 'basket of 5');
        $this->assertSame(14, $capacity(31), 'basket of 4');
        $this->assertSame(20, $capacity(51), 'basket of 3');

        $user = User::factory()->create(['operator_id' => 1]);
        foreach (['read products', 'update products'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs($user)->from("/products/{$product->id}/edit")
            ->post("/products/{$product->id}/update", [
                'code' => $product->code, 'name' => $product->name, 'operator_id' => 1,
                'freezer_slot_qty' => 20, 'freezer_slot_qty_4' => 14, 'freezer_slot_qty_5' => 8,
            ])->assertSessionHasNoErrors();

        $this->assertSame(8, $capacity(21), 'only the 5 figure changed, and the freezer took it');
        $this->assertSame(8, (int) $product->fresh()->freezer_slot_qty_5);
    }

    public function test_no_on_four_or_five_means_too_wide_holds_none_and_keeps_the_three_figure(): void
    {
        $product = $this->product(20, 14, 0);

        $this->assertSame(0, $this->capacity($product, '25', $this->layout([2 => [5]])), 'No: none fit');
        $this->assertSame(14, $this->capacity($product, '24', $this->layout([2 => [4]])));
        $this->assertSame(20, $this->capacity($product, '23', $this->layout([2 => [3]])));
        $this->assertFalse($product->fitsFreezerBasket(5));
        $this->assertTrue($product->fitsFreezerBasket(4));
        $this->assertTrue($product->fitsFreezerBasket(3));
    }

    public function test_no_saves_as_zero_on_four_or_five_but_the_three_figure_still_refuses_zero(): void
    {
        $product = $this->product();
        $user = User::factory()->create(['operator_id' => 1]);
        foreach (['read products', 'update products'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $post = fn (array $qty) => $this->actingAs($user)->from("/products/{$product->id}/edit")
            ->post("/products/{$product->id}/update", ['code' => $product->code, 'name' => $product->name, 'operator_id' => 1] + $qty);

        $post(['freezer_slot_qty' => 20, 'freezer_slot_qty_4' => 0, 'freezer_slot_qty_5' => 0])->assertSessionHasNoErrors();
        $this->assertSame(0, (int) $product->fresh()->freezer_slot_qty_4);
        $this->assertSame(0, (int) $product->fresh()->freezer_slot_qty_5);
        $this->assertNotNull($product->fresh()->freezer_slot_qty_5, 'No is 0, never blank');

        $post(['freezer_slot_qty' => 0])->assertSessionHasErrors('freezer_slot_qty');
    }
}
