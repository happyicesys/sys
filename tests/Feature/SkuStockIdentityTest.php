<?php

namespace Tests\Feature;

use App\Contracts\Citybox\ChillerGateway;
use App\Jobs\PublishMqtt;
use App\Jobs\Vend\SaveVendChannelsJson;
use App\Jobs\Vend\SyncVendChannelErrorLog;
use App\Models\Customer;
use App\Models\OpsJob;
use App\Models\OpsJobItem;
use App\Models\OpsJobItemChannel;
use App\Models\Product;
use App\Models\ProductMapping;
use App\Models\ProductMappingItem;
use App\Models\SellingPrice;
use App\Models\User;
use App\Models\Vend;
use App\Models\VendChannel;
use App\Services\Citybox\CityboxOpenapiSync;
use App\Services\Freezer\FreezerChannelSync;
use App\Services\Stock\SkuPlanogram;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Permission;
use Tests\Support\Citybox\ChillerMapping;
use Tests\Support\Citybox\FakeChillerGateway;
use Tests\TestCase;

/**
 * Smart Freezer + Smart Chiller stock is keyed by SKU (Brian, 2026-09-22): the
 * vend_channels row IS the product, the channel code (+ one-letter suffix) is
 * only where the driver puts it. So a SKU that moves between codes keeps its
 * row and its qty, two SKUs may share one number as 101A / 101B, and a
 * changeover diffs product sets, never slots.
 */
class SkuStockIdentityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        // SyncVendChannels runs inline (queue=sync); its Redis-unique children are faked.
        Queue::fake([SyncVendChannelErrorLog::class, SaveVendChannelsJson::class, PublishMqtt::class]);
    }

    // ── freezer ────────────────────────────────────────────────────────────

    /** @return array{0:Vend,1:ProductMapping,2:Product,3:Product} */
    private function freezer(array $layout): array
    {
        $a = Product::create(['code' => 'F-A', 'name' => 'Cornetto', 'freezer_slot_qty' => 24, 'is_active' => true]);
        $b = Product::create(['code' => 'F-B', 'name' => 'Magnum', 'freezer_slot_qty' => 12, 'is_active' => true]);
        SellingPrice::create(['product_id' => $a->id, 'type' => SellingPrice::TYPE_2, 'amount' => 3.00]);
        SellingPrice::create(['product_id' => $b->id, 'type' => SellingPrice::TYPE_2, 'amount' => 4.50]);
        $mapping = $this->freezerMapping('Layout A', $layout, ['A' => $a, 'B' => $b]);
        $customer = Customer::create(['name' => 'Site', 'code' => 'FS1', 'operator_id' => 1, 'status_id' => Customer::STATUS_ACTIVE, 'selling_price_type' => SellingPrice::TYPE_2]);
        $vend = Vend::create([
            'code' => 50001, 'machine_type' => Vend::MACHINE_TYPE_SMART_FREEZER, 'is_active' => 1, 'operator_id' => 1,
            'vend_model_id' => 1, 'customer_id' => $customer->id, 'product_mapping_id' => $mapping->id, 'is_using_server_price' => true,
        ]);

        return [$vend, $mapping, $a, $b];
    }

    /** @param  array<string,string>  $layout  code => 'A'|'B' */
    private function freezerMapping(string $name, array $layout, array $products): ProductMapping
    {
        $mapping = ProductMapping::create(['name' => $name, 'machine_type' => Vend::MACHINE_TYPE_SMART_FREEZER, 'is_smart' => true, 'is_active' => true, 'operator_id' => 1]);
        foreach ($layout as $code => $key) {
            ProductMappingItem::create(['product_mapping_id' => $mapping->id, 'channel_code' => (string) $code, 'product_id' => $products[$key]->id]);
        }

        return $mapping;
    }

    private function rows(Vend $vend): \Illuminate\Support\Collection
    {
        return VendChannel::where('vend_id', $vend->id)->orderBy('code')->orderBy('suffix')->get();
    }

    public function test_a_freezer_sku_that_moves_basket_keeps_its_row_and_its_ledger(): void
    {
        [$vend, $mapping, $a, $b] = $this->freezer(['11' => 'A', '21' => 'B']);
        app(FreezerChannelSync::class)->sync($vend);
        $rowA = $this->rows($vend)->firstWhere('product_id', $a->id);
        $rowA->update(['qty' => 7]);

        // Ops swap the two baskets in the mapping: A → 21, B → 11.
        $mapping->productMappingItems()->where('channel_code', '11')->update(['product_id' => $b->id]);
        $mapping->productMappingItems()->where('channel_code', '21')->update(['product_id' => $a->id]);
        app(FreezerChannelSync::class)->sync($vend->fresh());

        $rows = $this->rows($vend);
        $this->assertCount(2, $rows, 'two SKUs, two rows — no retire-and-recreate');
        $movedA = $rows->firstWhere('product_id', $a->id);
        $this->assertSame($rowA->id, $movedA->id, 'the SKU keeps its row');
        $this->assertSame(21, (int) $movedA->code);
        $this->assertSame(7, (int) $movedA->qty, 'the topup ledger rides along with the SKU');
        $this->assertSame(11, (int) $rows->firstWhere('product_id', $b->id)->code, 'a label swap does not trip the unique index');
        $this->assertSame(300, (int) $movedA->amount, "the Site's RP2, in cents");
    }

    public function test_a_freezer_sku_dropped_from_the_planogram_is_retired_with_its_qty_and_returns_with_it(): void
    {
        [$vend, $mapping, $a, $b] = $this->freezer(['11' => 'A', '21' => 'B']);
        app(FreezerChannelSync::class)->sync($vend);
        $this->rows($vend)->firstWhere('product_id', $b->id)->update(['qty' => 3]);

        $mapping->productMappingItems()->where('channel_code', '21')->delete();
        app(FreezerChannelSync::class)->sync($vend->fresh());
        $rowB = $this->rows($vend)->firstWhere('product_id', $b->id);
        $this->assertFalse((bool) $rowB->is_active, 'gone from the planogram: inactive, not deleted');
        $this->assertSame(3, (int) $rowB->qty, 'its qty is kept for the return');
        $this->assertSame(1, $vend->fresh()->vendChannels()->count());

        ProductMappingItem::create(['product_mapping_id' => $mapping->id, 'channel_code' => '31', 'product_id' => $b->id]);
        app(FreezerChannelSync::class)->sync($vend->fresh());
        $back = $this->rows($vend)->firstWhere('product_id', $b->id);
        $this->assertSame($rowB->id, $back->id);
        $this->assertTrue((bool) $back->is_active);
        $this->assertSame([31, 3], [(int) $back->code, (int) $back->qty], 'reactivated on its new basket with its ledger');
    }

    public function test_a_sku_on_two_codes_is_one_row_with_the_summed_capacity_and_the_first_label(): void
    {
        [$vend, $mapping, $a] = $this->freezer(['11' => 'A', '31' => 'A']);
        $mapping->productMappingItems()->where('channel_code', '31')->update(['capacity_override' => 10]);

        $this->assertSame(1, app(FreezerChannelSync::class)->sync($vend));

        $rows = $this->rows($vend);
        $this->assertCount(1, $rows);
        $this->assertSame([11, 22], [(int) $rows[0]->code, (int) $rows[0]->capacity], '12 (half the product default in basket 1) + 10 (mapping override)');
        $slot = app(SkuPlanogram::class)->forVend($vend)[$a->id];
        $this->assertSame(['11', '31'], $slot->labels);
    }

    // ── chiller ────────────────────────────────────────────────────────────

    private function chiller(): array
    {
        config(['citybox.openapi.enabled' => true, 'citybox.openapi.app_id' => 'A', 'citybox.openapi.secret' => 'S']);
        $gw = new FakeChillerGateway;
        $this->app->instance(ChillerGateway::class, $gw);
        $vend = Vend::create(['code' => 9700, 'machine_type' => Vend::MACHINE_TYPE_SMART_CHILLER, 'citybox_equipment_id' => 'E7', 'is_active' => 1, 'operator_id' => 1]);
        $gw->seedDevice('E7');

        return [$vend, $gw];
    }

    public function test_two_chiller_skus_share_one_number_as_101a_and_101b(): void
    {
        [$vend, $gw] = $this->chiller();
        ChillerMapping::bind($vend, ['101A' => [90338, 4], '101B' => [90339, 6], '203' => [90340, 2]]);
        $gw->seedStock('E7', [
            ['id' => 90338, 'name' => 'Suntory', 'qty' => 3, 'layer' => 1, 'price' => '0.12'],
            ['id' => 90339, 'name' => 'Lemon', 'qty' => 5, 'layer' => 1, 'price' => '0.11'],
        ]);

        app(CityboxOpenapiSync::class)->syncAll();

        $rows = $this->rows($vend)->where('is_active', true)->values();
        $this->assertSame(['101A', '101B', '203'], $rows->map(fn ($r) => $r->label)->all());
        $this->assertSame([3, 5, 0], $rows->map(fn ($r) => (int) $r->qty)->all(), 'each SKU carries its own live qty');
        $this->assertSame([4, 6, 2], $rows->map(fn ($r) => (int) $r->capacity)->all());
        $this->assertSame(2, $rows->where('code', 101)->count(), 'same number, two rows, distinct suffixes');
    }

    public function test_a_chiller_sku_on_two_codes_is_one_row_holding_the_whole_live_qty(): void
    {
        [$vend, $gw] = $this->chiller();
        ChillerMapping::bind($vend, [101 => [90338, 5], 103 => [90338, 5], 201 => [90339, 0]]);
        $gw->seedStock('E7', [['id' => 90338, 'name' => 'Suntory', 'qty' => 7, 'layer' => 1, 'price' => '0.12']]);

        app(CityboxOpenapiSync::class)->syncAll();

        $rows = $this->rows($vend)->where('is_active', true)->values();
        $this->assertSame([101, 201], $rows->map(fn ($r) => (int) $r->code)->all());
        $this->assertSame([7, 10], [(int) $rows[0]->qty, (int) $rows[0]->capacity], 'no split across facings: one SKU, one number');
    }

    public function test_mapping_validation_normalises_letters_refuses_a_split_and_whole_position_together_and_keeps_freezers_numeric(): void
    {
        [$vend] = $this->chiller();
        $mapping = ChillerMapping::bind($vend, [101 => [90338, 5]]);
        $lemon = ChillerMapping::product(90339, 6);
        $user = User::factory()->create();
        foreach (['read', 'create', 'update', 'delete'] as $verb) {
            $user->givePermissionTo(Permission::findOrCreate("{$verb} product-mappings", 'web'));
        }

        $this->actingAs($user)->post("/product-mappings/{$mapping->id}/items/create", ['channel_code' => ' 102a', 'product_id' => $lemon->id])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('product_mapping_items', ['product_mapping_id' => $mapping->id, 'channel_code' => '102A']);

        // 102 and 102A are DIFFERENT positions and may coexist (Brian, 2026-09-23).
        $peach = ChillerMapping::product(90340, 4);
        $this->actingAs($user)->post("/product-mappings/{$mapping->id}/items/create", ['channel_code' => '102', 'product_id' => $peach->id])
            ->assertSessionHasNoErrors();
        $this->assertSame(
            ['101', '102', '102A'],
            ProductMappingItem::where('product_mapping_id', $mapping->id)->pluck('channel_code')->sort()->values()->all()
        );

        // An EXACT repeat still is refused: two SKUs cannot share one label.
        $this->actingAs($user)->post("/product-mappings/{$mapping->id}/items/create", ['channel_code' => '102a', 'product_id' => $peach->id])
            ->assertSessionHasErrors('channel_code');
        $this->actingAs($user)->post("/product-mappings/{$mapping->id}/items/create", ['channel_code' => '601', 'product_id' => $lemon->id])
            ->assertSessionHasErrors('channel_code'); // out of range

        [$freezer, $fMapping] = $this->freezer(['11' => 'A']);
        $this->actingAs($user)->post("/product-mappings/{$fMapping->id}/items/create", ['channel_code' => '21A', 'product_id' => Product::where('code', 'F-B')->value('id')])
            ->assertSessionHasErrors('channel_code'); // the freezer APK sends the slot as an int
    }

    public function test_a_reality_capacity_equal_to_the_products_default_is_not_stored_as_an_override(): void
    {
        // The Real Capacity box is pre-filled with the default, so an untouched row posts that
        // number back. Storing it would freeze today's default (Brian, 2026-09-23).
        [$vend] = $this->chiller();
        $mapping = ChillerMapping::bind($vend, [101 => [90338, 5]]);
        $lemon = ChillerMapping::product(90339, 6);
        $user = User::factory()->create();
        foreach (['read', 'create', 'update', 'delete'] as $verb) {
            $user->givePermissionTo(Permission::findOrCreate("{$verb} product-mappings", 'web'));
        }

        $this->actingAs($user)->post("/product-mappings/{$mapping->id}/items/create", [
            'channel_code' => '102', 'product_id' => $lemon->id, 'capacity_override' => 6,
        ])->assertSessionHasNoErrors();
        $item = ProductMappingItem::where('product_mapping_id', $mapping->id)->where('channel_code', '102')->first();
        $this->assertNull($item->capacity_override, '6 IS the default — nothing to override');
        $this->assertSame(6, $item->effectiveCapacity(Vend::MACHINE_TYPE_SMART_CHILLER));

        // Raising the product's own default still reaches the mapping.
        $lemon->forceFill(['chiller_slot_qty' => 9])->save();
        $this->assertSame(9, $item->fresh()->effectiveCapacity(Vend::MACHINE_TYPE_SMART_CHILLER));

        // A different number is a real override and is kept.
        $this->actingAs($user)->post("/product-mappings/items/{$item->id}/update", ['capacity_override' => 4])
            ->assertSessionHasNoErrors();
        $this->assertSame(4, (int) $item->fresh()->capacity_override);
        $this->assertSame(4, $item->fresh()->effectiveCapacity(Vend::MACHINE_TYPE_SMART_CHILLER));
    }

    // ── changeover by SKU set ──────────────────────────────────────────────

    public function test_a_freezer_changeover_stages_only_arriving_skus_and_returns_only_leaving_ones(): void
    {
        Permission::findOrCreate('update operations', 'web');
        [$vend, $current, $a, $b] = $this->freezer(['11' => 'A', '21' => 'B']);
        app(FreezerChannelSync::class)->sync($vend);
        $this->rows($vend)->firstWhere('product_id', $a->id)->update(['qty' => 6]);
        $this->rows($vend)->firstWhere('product_id', $b->id)->update(['qty' => 2]);
        $c = Product::create(['code' => 'F-C', 'name' => 'Paddle Pop', 'freezer_slot_qty' => 30, 'is_active' => true]);
        // Layout B: A moves to 51, B leaves, C arrives on 21.
        $upcoming = $this->freezerMapping('Layout B', ['51' => 'A', '21' => 'C'], ['A' => $a, 'C' => $c]);
        $vend->forceFill(['upcoming_product_mapping_id' => $upcoming->id])->save();

        $driver = User::factory()->create();
        $driver->givePermissionTo('update operations');
        $job = OpsJob::create(['code' => 900200, 'date' => now()->toDateString(), 'status' => 1, 'delivered_by' => $driver->id, 'operator_id' => 1]);
        $item = OpsJobItem::create(['ops_job_id' => $job->id, 'vend_id' => $vend->id, 'customer_id' => $vend->customer_id, 'status' => OpsJob::STATUS_PENDING]);
        foreach ($vend->fresh()->vendChannels as $vc) {
            OpsJobItemChannel::create(['ops_job_id' => $job->id, 'ops_job_item_id' => $item->id, 'vend_channel_id' => $vc->id, 'vend_channel_code' => $vc->code, 'vend_code' => $vend->code, 'product_id' => $vc->product_id, 'qty' => $vc->qty, 'capacity' => $vc->capacity, 'picked_qty' => 0]);
        }

        $this->actingAs($driver)->post("/ops-jobs/items/{$item->id}/update/stock-action", ['stock_action_type' => 'implement_new_mapping'])->assertSessionHasNoErrors();

        $staged = $item->opsJobItemChannels()->where('is_upcoming_product', true)->get();
        $this->assertSame([$c->id], $staged->pluck('product_id')->map(fn ($id) => (int) $id)->all(), 'only the ARRIVING SKU is staged — A merely moved');
        $this->assertSame(21, (int) $staged[0]->vend_channel_code);
        $this->assertSame(30, (int) $staged[0]->capacity);
        $rowC = VendChannel::where('vend_id', $vend->id)->where('product_id', $c->id)->first();
        $this->assertFalse((bool) $rowC->is_active);
        $this->assertLessThan(0, (int) $rowC->code, 'no position until the swap: 21 still belongs to B');
        $rowsByProduct = $item->opsJobItemChannels()->where('is_upcoming_product', false)->get()->keyBy('product_id');
        $this->assertSame(0, (int) $rowsByProduct[$a->id]->picked_qty, 'A stays: nothing cleared off');
        $this->assertSame(-2, (int) $rowsByProduct[$b->id]->picked_qty, 'B leaves: cleared off');

        // The driver completes the visit.
        $item->update(['status' => OpsJob::STATUS_PICKED]);
        $payload = [];
        foreach ($item->opsJobItemChannels()->get() as $ch) {
            $refill = $ch->is_upcoming_product ? 12 : ((int) $ch->product_id === $a->id ? 4 : 0);
            $payload[] = ['id' => $ch->id, 'qty' => (int) $ch->qty, 'refill' => $refill, 'capacity' => (int) $ch->capacity];
        }
        $this->actingAs($driver)->post("/ops-jobs/items/{$item->id}/confirm", ['channels' => $payload])->assertSessionHasNoErrors();

        $this->assertSame($upcoming->id, $vend->fresh()->product_mapping_id);
        $final = $item->opsJobItemChannels()->where('is_upcoming_product', false)->get()->keyBy('product_id');
        $this->assertSame(4, (int) $final[$a->id]->actual_qty, 'a moved SKU is topped up, never auto-returned');
        $this->assertSame(-2, (int) $final[$b->id]->actual_qty, 'a leaving SKU is returned in full');

        $rows = $this->rows($vend)->where('is_active', true)->values();
        $this->assertSame(['21', '51'], $rows->map(fn ($r) => $r->label)->all());
        $this->assertSame($c->id, (int) $rows[0]->product_id, 'C took 21 once B released it');
        // The ledger (FreezerStockLedger, 2026-09-30): count + refill, carried across the move.
        $this->assertSame(10, (int) $rows->firstWhere('product_id', $a->id)->qty, "A's 6 survived the move to 51 and took its refill of 4");
        $this->assertSame(12, (int) $rows->firstWhere('product_id', $c->id)->qty, 'the arriving SKU starts at what was loaded');
        $this->assertSame(0, (int) VendChannel::where('vend_id', $vend->id)->where('product_id', $b->id)->value('qty'), 'the leaving SKU was returned in full');
        $this->assertFalse((bool) VendChannel::where('vend_id', $vend->id)->where('product_id', $b->id)->value('is_active'));
    }

    /**
     * 50001, job 60785 (Brian, 2026-11-21): Implement New Mapping showed only the arriving SKUs to pick.
     * The page matched staying SKUs by `product_id`, which the mapping item never sent, so every current
     * row read as leaving (struck out, picked and stocked in at -qty). And a staying SKU whose capacity
     * changes (Basque Cheesecake 10 -> 5) must be picked to the NEW capacity, an arriving one to its own.
     */
    public function test_a_freezer_changeover_picks_staying_and_arriving_skus_to_the_new_capacity(): void
    {
        foreach (['update operations', 'read operations'] as $perm) {
            Permission::findOrCreate($perm, 'web');
        }
        [$vend, , $a, $b] = $this->freezer(['21' => 'A', '51' => 'B']);
        app(FreezerChannelSync::class)->sync($vend);
        $this->rows($vend)->firstWhere('product_id', $a->id)->update(['qty' => 7]);
        $this->rows($vend)->firstWhere('product_id', $b->id)->update(['qty' => 3]);
        $c = Product::create(['code' => 'F-C', 'name' => 'Capybara Cake', 'freezer_slot_qty' => 20, 'is_active' => true]);
        // Layout B: A stays on 21 but holds only 5 now, B stays unchanged, C arrives holding 1.
        $upcoming = $this->freezerMapping('Layout B', ['21' => 'A', '51' => 'B', '22' => 'C'], ['A' => $a, 'B' => $b, 'C' => $c]);
        ProductMappingItem::where('product_mapping_id', $upcoming->id)->where('product_id', $a->id)->update(['capacity_override' => 5]);
        ProductMappingItem::where('product_mapping_id', $upcoming->id)->where('product_id', $c->id)->update(['capacity_override' => 1]);
        $vend->forceFill(['upcoming_product_mapping_id' => $upcoming->id])->save();

        // The job, vend and site belong to operator 1; the viewer must too, or the scoped job lookup hides it.
        // forceFill: `id` is not fillable, and auto-increment is not reset between tests.
        $operator = \App\Models\Operator::find(1) ?? tap((new \App\Models\Operator)->forceFill(['id' => 1, 'code' => 'HIPL', 'name' => 'HIPL', 'country_id' => 1]))->save();
        $driver = User::factory()->create(['operator_id' => $operator->id]);
        $driver->givePermissionTo(['update operations', 'read operations']);
        $job = OpsJob::create(['code' => 900202, 'date' => now()->toDateString(), 'status' => 1, 'delivered_by' => $driver->id, 'operator_id' => 1]);
        $item = OpsJobItem::create(['ops_job_id' => $job->id, 'vend_id' => $vend->id, 'customer_id' => $vend->customer_id, 'status' => OpsJob::STATUS_PENDING]);
        foreach ($vend->fresh()->vendChannels as $vc) {
            // A's To Pick Qty was frozen under the old capacity (24 - 7 = 17).
            $frozen = (int) $vc->product_id === $a->id ? 17 : null;
            OpsJobItemChannel::create(['ops_job_id' => $job->id, 'ops_job_item_id' => $item->id, 'vend_channel_id' => $vc->id, 'vend_channel_code' => $vc->code, 'vend_code' => $vend->code, 'product_id' => $vc->product_id, 'qty' => $vc->qty, 'capacity' => $vc->capacity, 'picked_qty' => $frozen, 'saved_picked_qty' => $frozen]);
        }

        $this->actingAs($driver)->post("/ops-jobs/items/{$item->id}/update/stock-action", ['stock_action_type' => 'implement_new_mapping'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('implement_new_mapping', $item->fresh()->stock_action_type);

        $current = $item->opsJobItemChannels()->where('is_upcoming_product', false)->get()->keyBy('product_id');
        $this->assertNull($current[$a->id]->saved_picked_qty, 'a To Pick Qty frozen under the old capacity goes back to live');
        $this->assertNull($current[$b->id]->saved_picked_qty, 'an unchanged SKU is left as it was');
        $staged = $item->opsJobItemChannels()->where('is_upcoming_product', true)->sole();
        $this->assertSame($c->id, (int) $staged->product_id);
        $this->assertSame(1, (int) $staged->capacity);
        $this->assertSame(1, (int) $staged->saved_picked_qty, 'an arriving SKU is filled to its new capacity, not 10');

        $this->actingAs($driver)->get("/ops-jobs/items/{$item->id}/edit")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('OpsJob/EditItem')
                ->where('upcomingSkuCapacities.'.$a->id, 5)
                ->where('upcomingSkuCapacities.'.$b->id, 12)
                ->where('upcomingSkuCapacities.'.$c->id, 1)
                // The page tells staying from leaving SKUs by product_id.
                ->where('opsJobItem.data.vend.upcomingProductMapping.productMappingItems', fn ($items) => collect($items)->pluck('product_id')->map(fn ($id) => (int) $id)->sort()->values()->all() === collect([$a->id, $b->id, $c->id])->sort()->values()->all()));
    }

    /**
     * Brian, 2026-12-16: "after picking, during stock-in … show the planogram (the current mapping, or the to-be mapping
     * if Implement New Mapping)". The job item page carries Setting/Edit's shop-page drawing for the freezer: the
     * current mapping on an ordinary item, the upcoming one on an Implement New Mapping item, back to the current one
     * while the upcoming mapping's start date has not come, and at the machine's own prices.
     */
    public function test_a_freezer_job_item_carries_its_planogram_current_or_new_mapping(): void
    {
        foreach (['update operations', 'read operations'] as $perm) {
            Permission::findOrCreate($perm, 'web');
        }
        [$vend, $mapping, $a, $b] = $this->freezer(['11' => 'A', '12' => 'B']);
        app(FreezerChannelSync::class)->sync($vend);
        $c = Product::create(['code' => 'F-C', 'name' => 'Brownie', 'freezer_slot_qty' => 12, 'is_active' => true]);
        $upcoming = $this->freezerMapping('Layout B', ['11' => 'C', '12' => 'B', '31' => 'A'], ['A' => $a, 'B' => $b, 'C' => $c]);
        $upcoming->forceFill(['basket_layout_json' => [['basket' => 3, 'divisions' => 2]]])->save();

        $operator = \App\Models\Operator::find(1) ?? tap((new \App\Models\Operator)->forceFill(['id' => 1, 'code' => 'HIPL', 'name' => 'HIPL', 'country_id' => 1]))->save();
        $driver = User::factory()->create(['operator_id' => $operator->id]);
        $driver->givePermissionTo(['update operations', 'read operations']);
        $job = OpsJob::create(['code' => 900204, 'date' => now()->toDateString(), 'status' => 1, 'delivered_by' => $driver->id, 'operator_id' => 1]);
        $item = OpsJobItem::create(['ops_job_id' => $job->id, 'vend_id' => $vend->id, 'customer_id' => $vend->customer_id, 'status' => OpsJob::STATUS_PICKED]);
        foreach ($vend->fresh()->vendChannels as $vc) {
            OpsJobItemChannel::create(['ops_job_id' => $job->id, 'ops_job_item_id' => $item->id, 'vend_channel_id' => $vc->id, 'vend_channel_code' => $vc->code, 'vend_code' => $vend->code, 'product_id' => $vc->product_id, 'qty' => $vc->qty, 'capacity' => $vc->capacity]);
        }
        $codes = fn ($items) => collect($items)->mapWithKeys(fn ($i) => [(string) $i['channel_code'] => (int) $i['product_id']])->sortKeys()->all();

        // No stock action: the mapping the freezer is on, at the Site's RP2.
        $this->actingAs($driver)->get("/ops-jobs/items/{$item->id}/edit")->assertOk()
            ->assertInertia(fn ($page) => $page->component('OpsJob/EditItem')
                ->where('stockInPlanogram.which', 'current')
                ->where('stockInPlanogram.mapping_id', $mapping->id)
                ->where('stockInPlanogram.is_smart', true)
                ->where('stockInPlanogram.machine_label', '50001')
                ->where('stockInPlanogram.channel_prices.11.cents', 300)
                ->where('stockInPlanogram.items', fn ($items) => $codes($items) === ['11' => $a->id, '12' => $b->id]));

        // Implement New Mapping: the mapping it moves to, with its basket layout.
        $vend->forceFill(['upcoming_product_mapping_id' => $upcoming->id])->save();
        $item->forceFill(['stock_action_type' => 'implement_new_mapping'])->save();
        $this->actingAs($driver)->get("/ops-jobs/items/{$item->id}/edit")->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('stockInPlanogram.which', 'upcoming')
                ->where('stockInPlanogram.mapping_id', $upcoming->id)
                ->where('stockInPlanogram.mapping_name', 'Layout B')
                ->where('stockInPlanogram.basket_layout', fn ($layout) => collect($layout)->pluck('divisions', 'basket')->all() === [3 => 2])
                ->where('stockInPlanogram.channel_prices.31.cents', 300)
                ->where('stockInPlanogram.channel_prices.11.cents', null)
                ->where('stockInPlanogram.items', fn ($items) => $codes($items) === ['11' => $c->id, '12' => $b->id, '31' => $a->id]));

        // An upcoming mapping whose start date has not come is not shown yet: the current one is.
        $mapping->forceFill(['upcoming_product_mapping_start_date' => now()->addDays(3)->toDateString()])->save();
        $this->actingAs($driver)->get("/ops-jobs/items/{$item->id}/edit")->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('stockInPlanogram.which', 'current')
                ->where('stockInPlanogram.mapping_id', $mapping->id));
    }

    /**
     * 50001, job item 36418 (2026-12-08): the item page grouped a staged changeover by each row's machine code, so
     * a SKU that moves (Capybara 13 → 42) sat in its old basket and an arriving SKU on a placeholder row (code
     * −75949) fell to the bottom with no basket. The page now places each line by the NEW mapping
     * (utils/skuSwapPlaces.js); this pins what it reads: an arriving row's new code, every new item's code + product,
     * and the new mapping's layout. The stored codes stay as they were.
     */
    public function test_a_freezer_changeover_page_carries_each_lines_place_in_the_new_mapping(): void
    {
        foreach (['update operations', 'read operations'] as $perm) {
            Permission::findOrCreate($perm, 'web');
        }
        [$vend, , $a, $b] = $this->freezer(['11' => 'A', '12' => 'B']);
        app(FreezerChannelSync::class)->sync($vend);
        $c = Product::create(['code' => 'F-C', 'name' => 'Brownie', 'freezer_slot_qty' => 12, 'is_active' => true]);
        // The new layout: C arrives on 11 (A's code today), A moves to 31, B stays on 12.
        $upcoming = $this->freezerMapping('Layout B', ['11' => 'C', '12' => 'B', '31' => 'A'], ['A' => $a, 'B' => $b, 'C' => $c]);
        $upcoming->forceFill(['basket_layout_json' => [['basket' => 1, 'divisions' => 3], ['basket' => 3, 'divisions' => 5]]])->save();
        $vend->forceFill(['upcoming_product_mapping_id' => $upcoming->id])->save();

        $operator = \App\Models\Operator::find(1) ?? tap((new \App\Models\Operator)->forceFill(['id' => 1, 'code' => 'HIPL', 'name' => 'HIPL', 'country_id' => 1]))->save();
        $driver = User::factory()->create(['operator_id' => $operator->id]);
        $driver->givePermissionTo(['update operations', 'read operations']);
        $job = OpsJob::create(['code' => 900203, 'date' => now()->toDateString(), 'status' => 1, 'delivered_by' => $driver->id, 'operator_id' => 1]);
        $item = OpsJobItem::create(['ops_job_id' => $job->id, 'vend_id' => $vend->id, 'customer_id' => $vend->customer_id, 'status' => OpsJob::STATUS_PENDING]);
        foreach ($vend->fresh()->vendChannels as $vc) {
            OpsJobItemChannel::create(['ops_job_id' => $job->id, 'ops_job_item_id' => $item->id, 'vend_channel_id' => $vc->id, 'vend_channel_code' => $vc->code, 'vend_code' => $vend->code, 'product_id' => $vc->product_id, 'qty' => $vc->qty, 'capacity' => $vc->capacity]);
        }

        $this->actingAs($driver)->post("/ops-jobs/items/{$item->id}/update/stock-action", ['stock_action_type' => 'implement_new_mapping'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $staged = $item->opsJobItemChannels()->where('is_upcoming_product', true)->with('vendChannel')->sole();
        $this->assertSame(11, (int) $staged->vend_channel_code, 'the arriving line carries its new code');
        $this->assertLessThan(0, (int) $staged->vendChannel->code, 'its machine row is a placeholder until Stock In');
        $moving = $item->opsJobItemChannels()->where('product_id', $a->id)->with('vendChannel')->sole();
        $this->assertSame(11, (int) $moving->vendChannel->code, 'a staying SKU keeps its row and its old code until Stock In');

        $this->actingAs($driver)->get("/ops-jobs/items/{$item->id}/edit")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('OpsJob/EditItem')
                ->where('opsJobItem.data.stock_action_type', 'implement_new_mapping')
                ->where('opsJobItem.data.vend.machine_type', Vend::MACHINE_TYPE_SMART_FREEZER)
                ->where('opsJobItem.data.vend.upcomingProductMapping.basket_layout_json', fn ($layout) => collect($layout)->pluck('divisions', 'basket')->all() === [1 => 3, 3 => 5])
                ->where('opsJobItem.data.vend.upcomingProductMapping.productMappingItems', fn ($items) => collect($items)
                    ->mapWithKeys(fn ($i) => [(int) $i['product_id'] => (string) $i['channel_code']])->sortKeys()->all()
                    === collect([$a->id => '31', $b->id => '12', $c->id => '11'])->sortKeys()->all())
                ->where('opsJobItem.data.opsJobItemChannels', fn ($lines) => collect($lines)
                    ->mapWithKeys(fn ($l) => [(int) $l['product_id'] => [(bool) $l['is_upcoming_product'], (int) $l['vend_channel_code'], (int) $l['vendChannel']['code']]])
                    ->sortKeys()->all()
                    === collect([
                        $a->id => [false, 11, 11],   // stays, moves to 31 on the page
                        $b->id => [false, 12, 12],   // stays where it is
                        $c->id => [true, 11, (int) $staged->vendChannel->code], // arrives on 11
                    ])->sortKeys()->all()));
    }

    /**
     * 50001, job 60255 (2026-11-10): the first Stock In of an "implement new mapping" visit swapped the
     * machine to its new mapping; Undo Stock In leaves the swap in place, so every later Stock In of the
     * same job found no upcoming mapping, and the empty "keep" list returned EVERY SKU to zero.
     */
    public function test_a_stock_in_with_no_mapping_left_to_move_to_returns_nothing(): void
    {
        Permission::findOrCreate('update operations', 'web');
        [$vend, , $a, $b] = $this->freezer(['11' => 'A', '21' => 'B']);
        app(FreezerChannelSync::class)->sync($vend);
        $this->rows($vend)->firstWhere('product_id', $a->id)->update(['qty' => 7]);
        $this->rows($vend)->firstWhere('product_id', $b->id)->update(['qty' => 3]);
        $this->assertNull($vend->fresh()->upcoming_product_mapping_id);

        $driver = User::factory()->create();
        $driver->givePermissionTo('update operations');
        $job = OpsJob::create(['code' => 900201, 'date' => now()->toDateString(), 'status' => 1, 'delivered_by' => $driver->id, 'operator_id' => 1]);
        $item = OpsJobItem::create([
            'ops_job_id' => $job->id, 'vend_id' => $vend->id, 'customer_id' => $vend->customer_id,
            'status' => OpsJob::STATUS_PICKED, 'stock_action_type' => 'implement_new_mapping',
        ]);
        foreach ($vend->fresh()->vendChannels as $vc) {
            OpsJobItemChannel::create(['ops_job_id' => $job->id, 'ops_job_item_id' => $item->id, 'vend_channel_id' => $vc->id, 'vend_channel_code' => $vc->code, 'vend_code' => $vend->code, 'product_id' => $vc->product_id, 'qty' => $vc->qty, 'capacity' => $vc->capacity, 'picked_qty' => 0]);
        }

        $payload = [];
        foreach ($item->opsJobItemChannels()->get() as $ch) {
            $payload[] = ['id' => $ch->id, 'qty' => (int) $ch->qty, 'refill' => (int) $ch->product_id === $a->id ? 2 : 0, 'capacity' => (int) $ch->capacity];
        }
        $this->actingAs($driver)->post("/ops-jobs/items/{$item->id}/confirm", ['channels' => $payload])->assertSessionHasNoErrors();

        $final = $item->opsJobItemChannels()->get()->keyBy('product_id');
        $this->assertSame(2, (int) $final[$a->id]->actual_qty, 'the refill the driver keyed stands');
        $this->assertSame(0, (int) $final[$b->id]->actual_qty, 'nothing is forced back to the warehouse');
        $this->assertSame(9, (int) $this->rows($vend)->firstWhere('product_id', $a->id)->qty);
        $this->assertSame(3, (int) $this->rows($vend)->firstWhere('product_id', $b->id)->qty);
    }
}
