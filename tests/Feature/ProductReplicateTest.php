<?php

namespace Tests\Feature;

use App\Jobs\CheckProductWelcomeSketch;
use App\Jobs\GenerateProductWelcomeSketch;
use App\Models\CityboxProduct;
use App\Models\Operator;
use App\Models\Product;
use App\Models\ProductMovement;
use App\Models\ProductWelcomeSketch;
use App\Models\ProductWelcomeSketchVersion;
use App\Models\SellingPrice;
use App\Models\Tag;
use App\Models\UnitCost;
use App\Models\Uom;
use App\Models\User;
use App\Models\ZijiaSkuApplication;
use App\Services\Products\WelcomeSketch\ProductWelcomeSketchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Product → Edit "Replicate" (Brian, 2026-12-03): the same SKU for another operator, as its own product. */
class ProductReplicateTest extends TestCase
{
    use RefreshDatabase;

    private int $ark;

    private int $himd;

    private Product $u01;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.cms_url' => 'https://cms.test']);
        Http::fake(['*' => Http::response([['code' => 'U-01', 'qty' => 5000]])]);

        DB::table('operators')->insert(['id' => 1, 'code' => 'HIPL', 'name' => 'HIPL', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->ark = Operator::withoutGlobalScopes()->create(['code' => 'ARK', 'name' => 'Ark', 'is_active' => true])->id;
        $this->himd = Operator::withoutGlobalScopes()->create(['code' => 'HIMD', 'name' => 'Mindef', 'is_active' => true])->id;

        $this->u01 = Product::create([
            'code' => 'U-01', 'name' => 'Cornetto', 'desc' => 'Chocolate cone', 'operator_id' => 1, 'is_active' => true, 'is_inventory' => true,
            'is_halal' => true, 'measurement_value' => 120, 'measurement_unit' => 'ml', 'freezer_slot_qty' => 8, 'nutri_grade' => 'C',
            'translated_names_json' => [['language' => 'zh', 'name' => '可爱多']], 'remarks' => 'owner note', 'cms_refer_id' => 77,
            'is_available' => false, 'avg_seven_days_count' => 999,
        ]);
        $this->u01->forceFill(['barcode' => '9726436016148', 'zijia_planned_barcode' => '2026120301'])->save();
        $this->u01->attachments()->create(['type' => 1, 'full_url' => 'https://x.test/u01.jpg', 'local_url' => 'https://x.test/u01.jpg']);
        $this->u01->tagBindings()->create(['tag_id' => Tag::forceCreate(['name' => 'Promo', 'classname' => Product::class])->id]);
        DB::table('selling_prices')->insert([
            ['product_id' => $this->u01->id, 'type' => 1, 'amount' => 350, 'created_by' => 5, 'previous_amount' => 300, 'created_at' => now(), 'updated_at' => now()],
            ['product_id' => $this->u01->id, 'type' => 2, 'amount' => 380, 'created_by' => 5, 'previous_amount' => null, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('unit_costs')->insert([
            ['product_id' => $this->u01->id, 'cost' => 90, 'is_current' => 0, 'date_from' => now()->subYear(), 'created_at' => now(), 'updated_at' => now()],
            ['product_id' => $this->u01->id, 'cost' => 123, 'is_current' => 1, 'date_from' => now()->subMonth(), 'created_at' => now(), 'updated_at' => now()],
            ['product_id' => $this->u01->id, 'cost' => 140, 'is_current' => 0, 'date_from' => now()->addMonth(), 'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    private function staff(int $operatorId = 1, array $perms = ['read products', 'create products', 'update products']): User
    {
        $user = User::factory()->create(['operator_id' => $operatorId]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach ($perms as $perm) {
            $user->givePermissionTo(Permission::findOrCreate($perm, 'web'));
        }

        return $user;
    }

    private function replicate(array $data = [], ?User $user = null, ?Product $product = null)
    {
        return $this->actingAs($user ?? $this->staff())->post('/products/'.($product ?? $this->u01)->id.'/replicate', $data + [
            'code' => 'U-01-ARK', 'operator_id' => $this->ark, 'with_unit_cost' => true,
        ]);
    }

    private function copy(string $code = 'U-01-ARK'): Product
    {
        return Product::withoutGlobalScopes()->where('code', $code)->firstOrFail();
    }

    public function test_everything_about_the_product_is_copied_for_the_other_operator(): void
    {
        $this->replicate()->assertSessionHasNoErrors()->assertRedirect('/products/'.$this->copy()->id.'/edit');

        $copy = $this->copy();
        $this->assertSame($this->ark, (int) $copy->operator_id);
        foreach (['name', 'desc', 'is_halal', 'is_active', 'is_inventory', 'measurement_value', 'measurement_unit', 'freezer_slot_qty', 'nutri_grade', 'translated_names_json'] as $column) {
            $this->assertEquals($this->u01->fresh()->$column, $copy->$column, $column);
        }
        $this->assertSame('https://x.test/u01.jpg', $copy->thumbnail->full_url);
        $this->assertSame($this->u01->tagBindings()->pluck('tag_id')->all(), $copy->tagBindings()->pluck('tag_id')->all());
        $this->assertEquals([1 => 350, 2 => 380], DB::table('selling_prices')->where('product_id', $copy->id)->pluck('amount', 'type')->all());
        $this->assertSame([123, 140], DB::table('unit_costs')->where('product_id', $copy->id)->orderBy('cost')->pluck('cost')->map(fn ($c) => (int) $c)->all());
        $this->assertSame(1, DB::table('unit_costs')->where('product_id', $copy->id)->where('is_current', 1)->count());
    }

    public function test_the_originals_own_things_are_not_copied(): void
    {
        ProductMovement::create(['product_id' => $this->u01->id, 'type' => 1, 'qty' => 50, 'operator_id' => 1]);
        $user = $this->staff();
        $this->replicate([], $user);

        $copy = $this->copy()->fresh();
        foreach (['lookalike_group_id', 'remarks', 'cms_refer_id'] as $column) {
            $this->assertNull($copy->$column, $column);
        }
        $this->assertTrue($copy->is_available);
        $this->assertSame(0, (int) $copy->avg_seven_days_count);
        $this->assertSame(0, $copy->warehouseQty());
        $price = SellingPrice::where('product_id', $copy->id)->where('type', 1)->first();
        $this->assertSame($user->id, (int) $price->created_by);
        $this->assertNull($price->previous_amount);
    }

    public function test_the_original_is_untouched(): void
    {
        $before = [DB::table('products')->find($this->u01->id), DB::table('selling_prices')->where('product_id', $this->u01->id)->get(), DB::table('unit_costs')->where('product_id', $this->u01->id)->get(), DB::table('attachments')->where('modelable_id', $this->u01->id)->get()];
        $this->replicate();
        $this->assertEquals($before, [DB::table('products')->find($this->u01->id), DB::table('selling_prices')->where('product_id', $this->u01->id)->get(), DB::table('unit_costs')->where('product_id', $this->u01->id)->get(), DB::table('attachments')->where('modelable_id', $this->u01->id)->get()]);
    }

    public function test_each_product_then_keeps_its_own_ledger(): void
    {
        $this->u01->update(['warehouse_qty_source' => 'ledger']);
        $this->replicate();
        ProductMovement::create(['product_id' => $this->u01->id, 'type' => 1, 'qty' => 100, 'operator_id' => 1]);
        ProductMovement::create(['product_id' => $this->copy()->id, 'type' => 1, 'qty' => 30, 'operator_id' => $this->ark]);

        $this->assertSame(100, $this->u01->fresh()->warehouseQty());
        $this->assertSame(30, $this->copy()->warehouseQty());
    }

    public function test_the_code_must_be_new_for_every_operator(): void
    {
        $this->replicate(['code' => 'U-01'])->assertSessionHasErrors(['code' => 'Product code U-01 is already used. Try U-01-2.']);
        $this->replicate(['code' => ' u-01 '])->assertSessionHasErrors('code');

        $this->replicate(['code' => 'U-01-ARK'])->assertSessionHasNoErrors();
        $this->replicate(['code' => 'U-01-ARK', 'operator_id' => $this->himd])->assertSessionHasErrors('code');
        Product::withoutGlobalScopes()->create(['code' => 'U-01-ARK-2', 'name' => 'taken', 'operator_id' => $this->ark]);
        $this->replicate()->assertSessionHasErrors(['code' => 'Product code U-01-ARK is already used. Try U-01-ARK-3.']);

        $this->assertSame(1, Product::withoutGlobalScopes()->where('code', 'U-01-ARK')->count());
        $this->assertSame(1, Product::withoutGlobalScopes()->where('code', 'U-01')->count());
    }

    public function test_the_warehouse_source_follows_the_operator_unless_chosen(): void
    {
        $this->replicate(['code' => 'A'])->assertSessionHasNoErrors();
        $this->replicate(['code' => 'B', 'operator_id' => $this->himd]);
        $this->replicate(['code' => 'C', 'operator_id' => 1]);
        $this->replicate(['code' => 'D', 'warehouse_qty_source' => 'cms']);

        $this->assertSame(['A' => 'ledger', 'B' => 'ledger', 'C' => 'cms', 'D' => 'cms'],
            Product::withoutGlobalScopes()->whereIn('code', ['A', 'B', 'C', 'D'])->orderBy('code')->pluck('warehouse_qty_source', 'code')->all());
    }

    public function test_a_new_product_takes_the_same_default_and_a_server_without_cms_keeps_its_own(): void
    {
        $store = fn (string $code, int $op, array $extra = []) => $this->actingAs($this->staff())->post('/products/store', $extra + ['code' => $code, 'name' => $code, 'operator_id' => $op]);
        $store('N-HIPL', 1);
        $store('N-ARK', $this->ark);
        $store('N-ARK-CMS', $this->ark, ['warehouse_qty_source' => 'cms']);
        config(['app.cms_url' => null]);
        $store('N-NOCMS', $this->ark);

        $this->assertEquals(['N-HIPL' => 'cms', 'N-ARK' => 'ledger', 'N-ARK-CMS' => 'cms', 'N-NOCMS' => 'cms'],
            Product::withoutGlobalScopes()->where('code', 'like', 'N-%')->pluck('warehouse_qty_source', 'code')->all());
    }

    public function test_the_unit_cost_is_left_out_when_unticked(): void
    {
        $this->replicate(['with_unit_cost' => false])->assertSessionHasNoErrors();
        $this->assertSame(0, UnitCost::where('product_id', $this->copy()->id)->count());
    }

    public function test_a_new_photo_on_the_copy_leaves_the_originals(): void
    {
        $this->replicate();
        $this->copy()->thumbnail()->updateOrCreate(['type' => 1], ['full_url' => 'https://x.test/new.jpg', 'local_url' => 'https://x.test/new.jpg']);

        $this->assertSame('https://x.test/u01.jpg', $this->u01->fresh()->thumbnail->full_url);
        $this->assertSame('https://x.test/new.jpg', $this->copy()->thumbnail->full_url);
    }

    public function test_uoms_are_copied(): void
    {
        $uom = Uom::forceCreate(['name' => 'Carton', 'sequence' => 1]);
        $this->u01->productUoms()->create(['uom_id' => $uom->id, 'is_base_uom' => true, 'value' => 24]);
        $this->replicate();
        $this->assertSame([24], $this->copy()->productUoms()->pluck('value')->map(fn ($v) => (int) $v)->all());
    }

    private function application(array $extra = []): ZijiaSkuApplication
    {
        return ZijiaSkuApplication::create($extra + [
            'product_id' => $this->u01->id, 'application_no' => '111', 'status' => 'approved', 'source' => 'vms4', 'sku_name' => 'AI name', 'brand_name' => 'Walls',
            'spec' => '120毫升', 'category' => 4, 'package_type' => 3, 'product_code' => '9726436016148', 'package_image_url' => 'https://x.test/pack.jpg',
            'model_pics' => ['high' => ['https://x.test/h1.jpg', 'https://x.test/h2.jpg'], 'horizontal' => [], 'low' => ['https://x.test/l1.jpg']],
            'zijia_sku_id' => '9', 'sys_sku_id' => '8', 'submitted_at' => now(), 'decided_at' => now(), 'decision_msg' => 'ok',
        ]);
    }

    public function test_the_ai_training_form_and_photos_become_a_fresh_draft_that_is_not_sent(): void
    {
        $this->u01->forceFill(['barcode' => null, 'zijia_planned_barcode' => null])->save(); // not linked at Zijia
        $source = $this->application();
        $before = DB::table('zijia_sku_applications')->find($source->id);
        $user = $this->staff();
        $this->replicate([], $user)->assertSessionHasNoErrors();

        $draft = ZijiaSkuApplication::where('product_id', $this->copy()->id)->sole();
        $this->assertSame('draft', $draft->status);
        foreach (['sku_name', 'brand_name', 'spec', 'category', 'package_type', 'package_image_url', 'model_pics'] as $column) {
            $this->assertEquals($source->$column, $draft->$column, $column);
        }
        foreach (['product_code', 'zijia_sku_id', 'sys_sku_id', 'submitted_at', 'decided_at', 'decision_msg', 'library_entry'] as $column) {
            $this->assertNull($draft->$column, $column);
        }
        $this->assertSame('mark1', $draft->fresh()->source);
        $this->assertNotSame('111', $draft->application_no);
        $event = $draft->events()->sole();
        $this->assertSame(['draft.created', 'replicated from U-01', $user->name], [$event->event, $event->detail['from'], $event->user_name]);
        $this->assertEquals($before, DB::table('zijia_sku_applications')->find($source->id));
        Http::assertNothingSent();
    }

    public function test_a_draft_being_worked_on_is_the_one_copied_and_none_is_made_from_nothing(): void
    {
        $this->replicate(['code' => 'NONE']);
        $this->assertSame(0, ZijiaSkuApplication::count());

        $this->u01->forceFill(['barcode' => null, 'zijia_planned_barcode' => null])->save();
        $this->application();
        $this->application(['application_no' => '112', 'status' => 'draft', 'source' => 'mark1', 'sku_name' => 'Newer draft']);
        $this->application(['application_no' => '113', 'sku_name' => 'Mirror refreshed later']);
        $this->replicate();
        $this->assertSame('Newer draft', ZijiaSkuApplication::where('product_id', $this->copy()->id)->sole()->sku_name);
    }

    /** Brian, 2026-12-03: the Zijia product code always comes along — the AI knows both by one code. */
    public function test_the_zijia_product_code_and_its_approval_come_along(): void
    {
        $source = $this->application(['application_no' => 'vms4-8']);
        $this->replicate()->assertSessionHasNoErrors();

        $copy = $this->copy()->fresh();
        $this->assertSame('9726436016148', $copy->barcode);
        $approval = ZijiaSkuApplication::where('product_id', $copy->id)->sole();
        $this->assertSame(['approved', 'vms4', '9726436016148', 'vms4-8-'.$copy->id], [$approval->status, $approval->source, $approval->product_code, $approval->application_no]);
        $this->assertEquals($source->model_pics, $approval->model_pics);
        $this->assertSame('9726436016148', $this->u01->fresh()->barcode);
        $cell = app(\App\Services\Product\ProductAiPhotos::class)->forProducts(collect([$copy]))[$copy->id]['freezer'];
        $this->assertTrue($cell['approved']);
        $this->assertNull($cell['note'], 'no Draft beside it');
        Http::assertNothingSent();
    }

    public function test_a_code_zijia_is_still_reviewing_is_the_copys_planned_code(): void
    {
        $this->u01->forceFill(['barcode' => null, 'zijia_planned_barcode' => null])->save();
        $this->application(['status' => 'submitted', 'source' => 'mark1', 'product_code' => '20261203153011']);
        $this->replicate()->assertSessionHasNoErrors();
        $this->assertSame('20261203153011', $this->copy()->fresh()->zijia_planned_barcode);
    }

    public function test_the_welcome_sketches_come_along_with_the_same_one_live(): void
    {
        Queue::fake();
        $version = fn (string $path, string $source, array $extra = []) => ProductWelcomeSketchVersion::forceCreate($extra + [
            'product_id' => $this->u01->id, 'status' => 'ready', 'source' => $source, 'path' => $path, 'url' => "https://x.test/{$path}", 'reason' => 'upload',
            'source_photo_url' => 'https://x.test/u01.jpg', 'generated_at' => now(), 'check_status' => 'passed',
        ]);
        $version('a.webp', 'generated');
        $live = $version('b.webp', 'upload');
        $version('c.webp', 'generated', ['status' => 'failed', 'path' => null, 'url' => null]);
        $version('d.webp', 'generated'); // newer, not the one live
        ProductWelcomeSketch::create(['product_id' => $this->u01->id, 'version_id' => $live->id, 'status' => 'ready', 'source' => 'upload', 'path' => 'b.webp', 'url' => 'https://x.test/b.webp', 'selected_by' => 7]);

        $this->replicate()->assertSessionHasNoErrors();

        $copy = $this->copy();
        $this->assertSame(['a.webp', 'b.webp', 'd.webp'], ProductWelcomeSketchVersion::where('product_id', $copy->id)->orderBy('id')->pluck('path')->all());
        $sketch = ProductWelcomeSketch::where('product_id', $copy->id)->sole();
        $this->assertSame(['b.webp', 'upload', 7], [$sketch->path, $sketch->source, (int) $sketch->selected_by]);
        $this->assertSame('b.webp', ProductWelcomeSketchVersion::find($sketch->version_id)->path);
        $this->assertSame($copy->id, (int) ProductWelcomeSketchVersion::find($sketch->version_id)->product_id);
        $this->assertSame($live->id, (int) ProductWelcomeSketch::where('product_id', $this->u01->id)->sole()->version_id);
        // Nothing drawn or checked again: both cost money.
        Queue::assertNotPushed(GenerateProductWelcomeSketch::class);
        Queue::assertNotPushed(CheckProductWelcomeSketch::class);
    }

    public function test_deleting_a_copied_drawing_keeps_the_file_the_original_uses(): void
    {
        Storage::fake(config('filesystems.default'));
        Storage::put('a.webp', 'x');
        foreach (['a.webp', 'b.webp'] as $path) {
            ProductWelcomeSketchVersion::forceCreate(['product_id' => $this->u01->id, 'status' => 'ready', 'source' => 'generated', 'path' => $path, 'url' => "https://x.test/{$path}", 'reason' => 'x', 'generated_at' => now()]);
        }
        $this->replicate();
        $copied = ProductWelcomeSketchVersion::where('product_id', $this->copy()->id)->where('path', 'a.webp')->sole();
        app(ProductWelcomeSketchService::class)->deleteVersion($this->copy(), $copied->id);

        Storage::assertExists('a.webp');
    }

    public function test_blind_and_citybox_products_are_refused(): void
    {
        $this->u01->update(['is_parent_sku' => true]);
        $this->replicate()->assertSessionHasErrors('code');

        $cb = Product::create(['code' => '90340', 'name' => 'Peach', 'operator_id' => 1]);
        CityboxProduct::create(['citybox_product_id' => 90340, 'name' => 'Peach', 'product_id' => $cb->id, 'first_seen_at' => now()]);
        $this->replicate([], null, $cb)->assertSessionHasErrors('code');
        $this->assertSame(0, Product::withoutGlobalScopes()->where('code', 'U-01-ARK')->count());
    }

    public function test_permission_and_operator_boundary(): void
    {
        $this->replicate([], $this->staff(1, ['read products', 'update products']))->assertForbidden();
        // Another operator's product is not there for them, and their own copies stay theirs.
        $this->replicate([], $this->staff($this->ark))->assertNotFound();
        $mine = Product::create(['code' => 'ARK-1', 'name' => 'Ark bar', 'operator_id' => $this->ark]);
        $this->replicate(['operator_id' => 1], $this->staff($this->ark), $mine)->assertSessionHasErrors('operator_id');
        $this->replicate(['code' => 'ARK-1B'], $this->staff($this->ark), $mine)->assertSessionHasNoErrors();
        $this->replicate(['operator_id' => 999999])->assertSessionHasErrors('operator_id');
    }

    public function test_the_selling_prices_are_left_out_when_unticked(): void
    {
        $this->replicate(['with_selling_prices' => false])->assertSessionHasNoErrors();
        $this->assertSame(0, SellingPrice::where('product_id', $this->copy()->id)->count());
        $this->assertSame(2, SellingPrice::where('product_id', $this->u01->id)->count());
    }

    public function test_a_new_product_cannot_take_a_code_any_product_holds(): void
    {
        $other = Product::withoutGlobalScopes()->create(['code' => 'ARK-9', 'name' => 'Ark own', 'operator_id' => $this->ark, 'is_active' => false]);
        $store = fn (string $code) => $this->actingAs($this->staff())->post('/products/store', ['code' => $code, 'name' => 'New', 'operator_id' => 1]);

        $store('U-01')->assertSessionHasErrors(['code' => 'Product code U-01 is already used. Try U-01-2.']);
        $store(' u-01 ')->assertSessionHasErrors('code');
        $store('ark-9')->assertSessionHasErrors('code'); // another operator's, inactive
        $store(' NEW-1 ')->assertSessionHasNoErrors();

        $this->assertSame(1, Product::withoutGlobalScopes()->where('code', 'NEW-1')->count()); // stored trimmed
        $this->assertSame(1, Product::withoutGlobalScopes()->whereRaw('LOWER(code) = ?', ['u-01'])->count());
        $this->assertSame(1, Product::withoutGlobalScopes()->whereRaw('LOWER(code) = ?', ['ark-9'])->count());
        $this->assertNotNull($other->fresh());
    }

    public function test_an_edit_cannot_change_a_code_to_one_another_product_holds(): void
    {
        $p = Product::withoutGlobalScopes()->create(['code' => 'P-1', 'name' => 'P', 'operator_id' => 1, 'is_active' => true]);
        $update = fn (Product $product, string $code) => $this->actingAs($this->staff())->post('/products/'.$product->id.'/update', ['code' => $code, 'name' => $product->name, 'operator_id' => 1]);

        $update($p, 'U-01')->assertSessionHasErrors(['code' => 'Product code U-01 is already used. Try U-01-2.']);
        $this->assertSame('P-1', $p->fresh()->code);
        $update($p, 'p-1 ')->assertSessionHasNoErrors(); // its own code, another case
        $update($p, 'P-2')->assertSessionHasNoErrors();
        $this->assertSame('P-2', $p->fresh()->code);

        // One of the old duplicates still saves while its code stays as it is.
        $dup = Product::withoutGlobalScopes()->create(['code' => 'U-01', 'name' => 'Old twin', 'operator_id' => 1, 'is_active' => false]);
        $update($dup, 'U-01')->assertSessionHasNoErrors();
    }

    public function test_the_form_checks_a_code_while_typing_without_naming_the_holder(): void
    {
        Product::withoutGlobalScopes()->create(['code' => 'ARK-9', 'name' => 'Secret Ark product', 'operator_id' => $this->ark]);
        $check = fn (array $q) => $this->actingAs($this->staff())->getJson('/products/code-check?'.http_build_query($q))->assertOk();

        $check(['code' => ' ark-9 '])->assertJson(['taken' => true, 'suggestion' => 'ark-9-2'])->assertDontSee('Secret');
        $check(['code' => 'FREE-1'])->assertJson(['taken' => false, 'message' => null]);
        $check(['code' => 'U-01', 'except' => $this->u01->id])->assertJson(['taken' => false]);
        $check(['code' => ''])->assertJson(['taken' => false]);
    }
}
