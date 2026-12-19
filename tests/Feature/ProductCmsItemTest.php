<?php

namespace Tests\Feature;

use App\Models\Operator;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Product → Edit "Create in CMS" (Daniel / Brian, 2026-12-18): one button makes the CMS inventory item. */
class ProductCmsItemTest extends TestCase
{
    use RefreshDatabase;

    private int $ark;

    private Product $g205;

    private const CATEGORIES = [['id' => 10, 'name' => 'Cone'], ['id' => 2, 'name' => 'Stick']];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.cms_url' => 'https://cms.test', 'app.cms_item_create_key' => 'secret-key']);

        DB::table('operators')->insert(['id' => 1, 'code' => 'HIPL', 'name' => 'HIPL', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->ark = Operator::withoutGlobalScopes()->create(['code' => 'ARK', 'name' => 'Ark', 'is_active' => true])->id;

        $this->g205 = Product::create([
            'code' => 'G205', 'name' => 'Magnolia Mac A Cone - Cookie & Cream', 'desc' => 'Crunchy toppings', 'operator_id' => 1,
            'is_active' => true, 'is_inventory' => true, 'is_halal' => true, 'is_healthier_choice' => false, 'warehouse_qty_source' => 'cms',
        ]);
    }

    private function user(int $operatorId = 1, array $perms = ['read products', 'update products']): User
    {
        $user = User::factory()->create(['operator_id' => $operatorId]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach ($perms as $perm) {
            $user->givePermissionTo(Permission::findOrCreate($perm, 'web'));
        }

        return $user;
    }

    private function fakeCms(?array $existing = null, array $create = ['status' => 'created', 'item' => ['id' => 878, 'product_id' => 'G205', 'name' => 'Magnolia Mac A Cone - Cookie & Cream', 'unit' => 'CTN', 'base_unit' => 24, 'is_inventory' => true, 'is_active' => true]], int $createStatus = 201): void
    {
        Http::fake([
            'cms.test/api/sys/items/options*' => Http::response(['categories' => self::CATEGORIES, 'units' => ['BOX', 'CTN', 'PCS'], 'item' => $existing]),
            'cms.test/api/sys/items/create' => Http::response($create, $createStatus),
        ]);
    }

    private function create(array $data = [], ?User $user = null)
    {
        return $this->actingAs($user ?? $this->user())->postJson('/products/'.$this->g205->id.'/cms-item', $data + [
            'name' => 'Magnolia Mac A Cone - Cookie & Cream', 'unit' => 'CTN', 'base_unit' => 24, 'itemcategory_id' => 10,
        ]);
    }

    public function test_hipl_staff_create_the_cms_item_with_the_key_and_the_product_links_to_it(): void
    {
        Queue::fake();
        $this->fakeCms();

        $this->create()->assertOk()->assertJson(['ok' => true, 'status' => 'created', 'item' => ['id' => 878]]);

        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://cms.test/api/sys/items/create'
            && $r->hasHeader('X-Sys-Api-Key', 'secret-key')
            && $r['product_id'] === 'G205' && $r['unit'] === 'CTN' && (int) $r['base_unit'] === 24 && (int) $r['itemcategory_id'] === 10
            && (int) $r['is_halal'] === 1 && (int) $r['is_healthier'] === 0 && $r['remark'] === 'Crunchy toppings');
        $this->assertSame(878, (int) $this->g205->fresh()->cms_refer_id);
        // A plain update: no product save, so no machine is told to re-read its menu.
        Queue::assertNothingPushed();
        $this->assertDatabaseHas('user_logs', ['auditable_type' => Product::class, 'auditable_id' => $this->g205->id, 'event' => 'updated']);
    }

    public function test_the_dialog_reads_categories_units_and_an_item_already_in_cms(): void
    {
        $this->fakeCms(['id' => 874, 'product_id' => 'G205', 'name' => 'x', 'unit' => 'CTN', 'base_unit' => 20, 'is_inventory' => false, 'is_active' => true]);

        $this->actingAs($this->user())->getJson('/products/'.$this->g205->id.'/cms-item')
            ->assertOk()
            ->assertJson(['ok' => true, 'categories' => self::CATEGORIES, 'units' => ['BOX', 'CTN', 'PCS'], 'item' => ['id' => 874, 'is_inventory' => false], 'product' => ['code' => 'G205', 'is_cms_source' => true]]);

        Http::assertSent(fn (HttpRequest $r) => str_starts_with($r->url(), 'https://cms.test/api/sys/items/options') && $r['code'] === 'G205' && $r->hasHeader('X-Sys-Api-Key', 'secret-key'));
        Http::assertNotSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/create'));
    }

    public function test_a_sku_cms_already_holds_is_linked_on_the_check_so_create_is_never_offered(): void
    {
        // Brian, 2026-12-19: MC-02 was in CMS long before the button, with no cms_refer_id.
        Queue::fake();
        $this->fakeCms(['id' => 512, 'product_id' => 'G205', 'name' => 'x', 'unit' => 'CTN', 'base_unit' => 20, 'is_inventory' => true, 'is_active' => true]);

        $this->actingAs($this->user())->getJson('/products/'.$this->g205->id.'/cms-item')
            ->assertOk()->assertJson(['item' => ['id' => 512]]);

        $this->assertSame(512, (int) $this->g205->fresh()->cms_refer_id);
        Queue::assertNothingPushed();
        $this->assertDatabaseHas('user_logs', ['auditable_type' => Product::class, 'auditable_id' => $this->g205->id, 'event' => 'updated']);
        $this->actingAs($this->user())->get('/products/'.$this->g205->id.'/edit')
            ->assertInertia(fn ($page) => $page->where('cmsItem.refer_id', 512));
    }

    public function test_a_check_that_finds_nothing_in_cms_writes_nothing(): void
    {
        $this->fakeCms();

        $this->actingAs($this->user())->getJson('/products/'.$this->g205->id.'/cms-item')->assertOk()->assertJson(['item' => null]);

        $this->assertNull($this->g205->fresh()->cms_refer_id);
        $this->assertDatabaseMissing('user_logs', ['auditable_type' => Product::class, 'auditable_id' => $this->g205->id, 'event' => 'updated']);
    }

    public function test_a_code_already_in_cms_is_linked_not_created_again(): void
    {
        $this->fakeCms(null, ['status' => 'exists', 'item' => ['id' => 874, 'product_id' => 'G205', 'name' => 'Old', 'unit' => 'CTN', 'base_unit' => 20, 'is_inventory' => true, 'is_active' => true]], 200);

        $this->create()->assertOk()->assertJson(['status' => 'exists', 'item' => ['id' => 874]]);
        $this->assertSame(874, (int) $this->g205->fresh()->cms_refer_id);
    }

    public function test_cms_field_refusals_come_back_on_their_fields(): void
    {
        $this->fakeCms(null, ['message' => 'x', 'errors' => ['name' => 'Another CMS item already has this name. Change the name for CMS.']], 422);

        $this->create()->assertStatus(422)->assertJsonPath('errors.name', 'Another CMS item already has this name. Change the name for CMS.');
        $this->assertNull($this->g205->fresh()->cms_refer_id);
    }

    public function test_cms_down_or_key_refused_is_said_and_nothing_is_linked(): void
    {
        $this->fakeCms(null, ['message' => 'Unauthorized'], 401);
        $this->create()->assertStatus(502)->assertJsonPath('message', 'CMS refused the key. Ask IT to check the CMS item key on both systems.');

        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('timeout'));
        $this->create()->assertStatus(502)->assertJson(['ok' => false]);
        $this->assertNull($this->g205->fresh()->cms_refer_id);
    }

    public function test_the_pieces_per_carton_and_category_are_required_before_cms_is_asked(): void
    {
        $this->fakeCms();

        $this->create(['base_unit' => 0, 'itemcategory_id' => null])->assertStatus(422)->assertJsonValidationErrors(['base_unit', 'itemcategory_id']);
        Http::assertNothingSent();
    }

    public function test_only_a_cms_sourced_product_gets_a_cms_item(): void
    {
        $this->fakeCms();
        $this->g205->forceFill(['warehouse_qty_source' => 'ledger'])->save();

        $this->create()->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_operator_users_never_reach_cms_even_with_update_products(): void
    {
        $this->fakeCms();
        $ark = $this->user($this->ark);

        $this->create([], $ark)->assertForbidden();
        $this->actingAs($ark)->getJson('/products/'.$this->g205->id.'/cms-item')->assertForbidden();
        $this->create([], $this->user(1, ['read products']))->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_without_the_key_the_button_is_off_and_the_routes_refuse(): void
    {
        $this->fakeCms();
        config(['app.cms_item_create_key' => null]);

        $this->create()->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_the_edit_page_says_who_may_create(): void
    {
        Http::fake(['*' => Http::response([])]);

        $this->actingAs($this->user())->get('/products/'.$this->g205->id.'/edit')
            ->assertInertia(fn ($page) => $page->where('cmsItem.can_create', true)->where('cmsItem.refer_id', null));

        config(['app.cms_item_create_key' => null]);
        $this->actingAs($this->user())->get('/products/'.$this->g205->id.'/edit')
            ->assertInertia(fn ($page) => $page->where('cmsItem.can_create', false));
    }
}
