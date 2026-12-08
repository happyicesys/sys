<?php

namespace Tests\Feature;

use App\Models\Operator;
use App\Models\Product;
use App\Models\ProductMapping;
use App\Models\User;
use App\Models\Vend;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * A freezer mapping's product picker lists only active products of the mapping's operator (ProductOwners), never another
 * operator's catalogue (Brian, 2026-12-08: a HIPL freezer offered operator 9's "Ds vanilla"). Vending mappings are unchanged.
 */
class ProductMappingFreezerProductOptionsTest extends TestCase
{
    use RefreshDatabase;

    private function codesOffered(ProductMapping $mapping): array
    {
        Permission::findOrCreate('read product-mappings', 'web');
        $user = User::factory()->create(['operator_id' => 1]);
        $user->givePermissionTo('read product-mappings');
        $codes = [];
        $this->actingAs($user)->get("/product-mappings/{$mapping->id}/edit")->assertOk()
            ->assertInertia(function (Assert $page) use (&$codes) {
                $codes = collect($page->toArray()['props']['products']['data'])->pluck('code')->sort()->values()->all();
            });

        return $codes;
    }

    public function test_a_freezer_mapping_offers_only_its_operators_active_products(): void
    {
        Queue::fake();
        if (! Operator::withoutGlobalScopes()->find(1)) {
            (new Operator)->forceFill(['id' => 1, 'code' => 'HIPL', 'name' => 'HIPL', 'country_id' => 1, 'timezone' => 'Asia/Singapore', 'is_active' => true])->save();
        }
        $other = Operator::create(['code' => 'OTH', 'name' => 'Other', 'country_id' => 1, 'timezone' => 'Asia/Singapore', 'is_active' => true]);
        Product::create(['code' => 'OWN-1', 'name' => 'Own', 'operator_id' => 1, 'is_active' => true, 'is_inventory' => true]);
        Product::create(['code' => 'OWN-OFF', 'name' => 'Own inactive', 'operator_id' => 1, 'is_active' => false, 'is_inventory' => true]);
        Product::create(['code' => 'OTH-1', 'name' => 'Ds vanilla', 'operator_id' => $other->id, 'is_active' => true, 'is_inventory' => true]);

        $freezer = ProductMapping::create(['name' => 'SF', 'machine_type' => Vend::MACHINE_TYPE_SMART_FREEZER, 'is_smart' => true, 'is_active' => true, 'operator_id' => 1]);
        $vending = ProductMapping::create(['name' => 'VM', 'machine_type' => Vend::MACHINE_TYPE_VENDING_MACHINE, 'is_smart' => false, 'is_active' => true, 'operator_id' => 1]);

        $this->assertSame(['OWN-1'], $this->codesOffered($freezer));
        $this->assertSame(['OTH-1', 'OWN-1'], $this->codesOffered($vending), 'vending mappings keep their list');
    }
}
