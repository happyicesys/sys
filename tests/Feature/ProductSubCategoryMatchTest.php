<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\CategoryGroup;
use App\Models\Operator;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Product → Create / Edit: the SubCategory must belong to the Category (Brian 2026-12-07). */
class ProductSubCategoryMatchTest extends TestCase
{
    use RefreshDatabase;

    private int $seafood;

    private int $iceCream;

    private int $rawSeafood;

    private int $pint;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.cms_url' => 'https://cms.test']);
        Http::fake(['*' => Http::response([])]);
        DB::table('operators')->insert(['id' => 1, 'code' => 'HIPL', 'name' => 'HIPL', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $cls = Product::class;
        $this->seafood = CategoryGroup::create(['name' => 'Frozen Seafood', 'classname' => $cls])->id;
        $this->iceCream = CategoryGroup::create(['name' => 'Ice cream', 'classname' => $cls])->id;
        $yogurt = CategoryGroup::create(['name' => 'Frozen Yogurt', 'classname' => $cls])->id;
        $this->rawSeafood = Category::create(['name' => 'Raw seafood', 'category_group_id' => $this->seafood, 'classname' => $cls])->id;
        $this->pint = Category::create(['name' => 'Pint', 'category_group_id' => $yogurt, 'classname' => $cls])->id;
    }

    private function staff(): User
    {
        $user = User::factory()->create(['operator_id' => 1]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['read products', 'create products', 'update products'] as $perm) {
            $user->givePermissionTo(Permission::findOrCreate($perm, 'web'));
        }

        return $user;
    }

    private function product(array $attributes = []): Product
    {
        return Product::create($attributes + ['code' => 'OF-01', 'name' => 'Sea Bass', 'operator_id' => 1, 'is_active' => true]);
    }

    private function update(Product $product, array $data)
    {
        return $this->actingAs($this->staff())->post('/products/'.$product->id.'/update', $data + [
            'code' => $product->code, 'name' => $product->name, 'operator_id' => 1,
        ]);
    }

    public function test_a_matching_pair_saves(): void
    {
        $product = $this->product();

        $this->update($product, ['category_group_id' => $this->seafood, 'category_id' => $this->rawSeafood])->assertSessionHasNoErrors();

        $this->assertSame([$this->seafood, $this->rawSeafood], [$product->fresh()->category_group_id, $product->fresh()->category_id]);
    }

    public function test_a_sub_category_of_another_category_is_refused(): void
    {
        $product = $this->product();

        $this->update($product, ['category_group_id' => $this->seafood, 'category_id' => $this->pint])->assertSessionHasErrors('category_id');

        $this->assertNull($product->fresh()->category_id);
    }

    public function test_changing_only_the_category_away_from_the_sub_category_is_refused(): void
    {
        $product = $this->product(['category_group_id' => $this->seafood, 'category_id' => $this->rawSeafood]);

        $this->update($product, ['category_group_id' => $this->iceCream])->assertSessionHasErrors('category_id');
    }

    public function test_changing_the_category_and_clearing_the_sub_category_saves(): void
    {
        $product = $this->product(['category_group_id' => $this->seafood, 'category_id' => $this->rawSeafood]);

        $this->update($product, ['category_group_id' => $this->iceCream, 'category_id' => null])->assertSessionHasNoErrors();

        $this->assertSame($this->iceCream, $product->fresh()->category_group_id);
        $this->assertNull($product->fresh()->category_id);
    }

    public function test_an_old_mismatched_pair_still_saves_other_fields(): void
    {
        // 62 products on prod (2026-12-07) carry a pair like this one.
        $product = $this->product(['category_group_id' => $this->iceCream, 'category_id' => $this->pint]);

        $this->update($product, ['category_group_id' => $this->iceCream, 'category_id' => $this->pint, 'name' => 'Renamed'])->assertSessionHasNoErrors();

        $this->assertSame('Renamed', $product->fresh()->name);
    }

    public function test_create_refuses_a_mismatched_pair_and_takes_a_matching_one(): void
    {
        $store = fn (string $code, array $pair) => $this->actingAs($this->staff())->post('/products/store', $pair + ['code' => $code, 'name' => $code, 'operator_id' => 1]);

        $store('OF-02', ['category_group_id' => $this->iceCream, 'category_id' => $this->rawSeafood])->assertSessionHasErrors('category_id');
        $this->assertFalse(Product::where('code', 'OF-02')->exists());

        $store('OF-03', ['category_group_id' => $this->seafood, 'category_id' => $this->rawSeafood])->assertSessionHasNoErrors();
        $this->assertSame($this->rawSeafood, Product::where('code', 'OF-03')->value('category_id'));
    }

    public function test_edit_page_gives_each_sub_category_its_category(): void
    {
        $product = $this->product();

        $this->actingAs($this->staff())->get('/products/'.$product->id.'/edit')->assertOk()
            ->assertInertia(fn ($page) => $page->where('categories.data', fn ($rows) => collect($rows)
                ->firstWhere('id', $this->rawSeafood)['category_group_id']['id'] === $this->seafood));
    }
}
