<?php

namespace Tests\Feature;

use App\Models\Operator;
use App\Models\Product;
use App\Models\ProductMapping;
use App\Models\ProductMappingItem;
use App\Models\User;
use App\Models\Vend;
use App\Services\Stock\SkuPlanogram;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Smart Freezer planogram: two SKUs in one physical slot, up-down or left-right (Daniel + Brian, 2026-12-03). */
class FreezerBasketArrangeTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private ProductMapping $mapping;

    /** @var array<string, ProductMappingItem> by product code */
    private array $items = [];

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        if (! Operator::find(1)) {
            (new Operator)->forceFill(['id' => 1, 'code' => 'HIPL', 'name' => 'HIPL', 'country_id' => 1])->save();
        }
        $this->user = User::factory()->create(['operator_id' => 1]);
        Role::findOrCreate('superadmin', 'web');
        foreach (['read product-mappings', 'update product-mappings', 'create product-mappings'] as $p) {
            Permission::findOrCreate($p, 'web');
        }
        $this->user->assignRole('superadmin');
        $this->user->givePermissionTo(['read product-mappings', 'update product-mappings', 'create product-mappings']);

        $this->mapping = new ProductMapping;
        $this->mapping->forceFill(['name' => 'SF2', 'operator_id' => 1, 'is_smart' => true, 'machine_type' => Vend::MACHINE_TYPE_SMART_FREEZER,
            'is_active' => true, 'basket_layout_json' => collect(range(1, 6))->map(fn ($b) => ['basket' => $b, 'divisions' => 3])->all()])->save();
        foreach (['A' => '11', 'B' => '12', 'C' => '13', 'D' => '21'] as $code => $channel) {
            $product = Product::create(['code' => $code, 'name' => $code, 'operator_id' => 1, 'freezer_slot_qty' => 20]);
            $this->items[$code] = ProductMappingItem::create(['product_mapping_id' => $this->mapping->id, 'channel_code' => $channel, 'product_id' => $product->id]);
        }
    }

    private function arrange(array $slots, int $basket = 1)
    {
        return $this->actingAs($this->user)->from('/x')->post("/product-mappings/{$this->mapping->id}/baskets/arrange", ['basket' => $basket,
            'slots' => array_map(fn ($s) => ['split' => $s[0], 'items' => array_map(fn ($c) => $c ? $this->items[$c]->id : null, $s[1])], $slots)]);
    }

    private function codes(): array
    {
        return collect($this->items)->map(fn ($i) => (string) $i->fresh()->channel_code)->all();
    }

    private function layout(int $basket = 1): array
    {
        return collect($this->mapping->fresh()->basket_layout_json)->firstWhere('basket', $basket);
    }

    public function test_splitting_a_slot_renumbers_the_ones_after_it(): void
    {
        $this->arrange([['up_down', ['A', null]], [null, ['B']], [null, ['C']]])->assertSessionHasNoErrors();

        $this->assertSame(['A' => '11', 'B' => '13', 'C' => '14', 'D' => '21'], $this->codes());
        $layout = $this->layout();
        $this->assertSame(4, $layout['divisions']);
        $this->assertSame([[1, 2, 'up_down']], array_map(fn ($g) => [$g['from'], $g['to'], $g['split']], $layout['groups']));
        $this->assertNotNull($layout['groups'][0]['since']);
        $this->assertSame(3, $this->layout(2)['divisions'], 'other baskets are untouched');
    }

    public function test_the_badge_changes_the_arrangement_and_removing_it_gives_two_slots(): void
    {
        $this->arrange([['up_down', ['A', 'B']], [null, ['C']]]);
        $this->arrange([['left_right', ['A', 'B']], [null, ['C']]])->assertSessionHasNoErrors();
        $this->assertSame('left_right', $this->layout()['groups'][0]['split']);

        $this->arrange([[null, ['A']], [null, ['B']], [null, ['C']]])->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey('groups', $this->layout());
        $this->assertSame(['A' => '11', 'B' => '12', 'C' => '13', 'D' => '21'], $this->codes());
    }

    public function test_a_sku_takes_its_real_capacity_with_it(): void
    {
        $this->items['A']->update(['capacity_override' => 7]);
        $this->arrange([[null, ['C']], [null, ['B']], [null, ['A']]])->assertSessionHasNoErrors();

        $a = $this->items['A']->fresh();
        $this->assertSame(['13', 7], [(string) $a->channel_code, (int) $a->capacity_override]);
    }

    public function test_a_typed_real_capacity_halves_when_the_slot_is_shared_and_comes_back(): void
    {
        $this->items['A']->update(['capacity_override' => 10]);
        $this->arrange([['left_right', ['A', 'B']], [null, ['C']]])->assertSessionHasNoErrors();
        $this->assertSame(5, (int) $this->items['A']->fresh()->capacity_override);
        $this->arrange([['up_down', ['A', 'B']], [null, ['C']]])->assertSessionHasNoErrors();
        $this->assertSame(5, (int) $this->items['A']->fresh()->capacity_override);
        $this->arrange([[null, ['A']], [null, ['B']], [null, ['C']]])->assertSessionHasNoErrors();
        $this->assertSame(10, (int) $this->items['A']->fresh()->capacity_override);
        $this->assertNull($this->items['B']->fresh()->capacity_override);
    }

    public function test_a_page_that_is_out_of_date_or_a_wrong_slot_changes_nothing(): void
    {
        $before = $this->codes();
        $this->arrange([[null, ['A']], [null, ['B']]])->assertSessionHasErrors('basket');                 // C missing
        $this->arrange([[null, ['A']], [null, ['B']], [null, ['C']], [null, ['D']]])->assertSessionHasErrors('basket'); // D is basket 2's
        $this->arrange([[null, ['A', 'B']], [null, ['C']]])->assertSessionHasErrors('basket');            // two SKUs, no arrangement
        $this->arrange([['up_down', ['A']], [null, ['B']], [null, ['C']], [null, [null]], [null, [null]], [null, [null]], [null, [null]]])->assertSessionHasErrors(); // 7 divisions
        $this->assertSame($before, $this->codes());
        $this->assertSame(3, $this->layout()['divisions']);
    }

    public function test_six_divisions_in_three_slots_is_the_most(): void
    {
        $this->arrange([['up_down', ['A', null]], ['left_right', ['B', null]], ['up_down', ['C', null]]])->assertSessionHasNoErrors();
        $this->assertSame(6, $this->layout()['divisions']);
        $this->assertSame(['A' => '11', 'B' => '13', 'C' => '15', 'D' => '21'], $this->codes());
    }

    /** Brian, 2026-12-07: 5 divisions (physical slots) with nothing shared (4 until then), 3 once any holds two SKUs. */
    public function test_five_divisions_with_nothing_shared_but_never_six(): void
    {
        $this->arrange([[null, ['A']], [null, ['B']], [null, ['C']], [null, [null]], [null, [null]]])->assertSessionHasNoErrors();
        $this->assertSame(5, $this->layout()['divisions']);

        $this->arrange([[null, ['A']], [null, ['B']], [null, ['C']], [null, [null]], [null, [null]], [null, [null]]])->assertSessionHasErrors('basket');
        $this->assertSame(5, $this->layout()['divisions'], 'a refused sixth division changes nothing');
    }

    /** "4 and 5 can not split": a pair beside three single slots, or a basket of five with a pair, is refused. */
    public function test_four_or_five_divisions_never_share(): void
    {
        $this->arrange([['up_down', ['A', 'B']], [null, ['C']], [null, [null]], [null, [null]]])->assertSessionHasErrors('basket');
        $this->arrange([['up_down', ['A', 'B']], [null, ['C']], [null, [null]], [null, [null]], [null, [null]]])->assertSessionHasErrors('basket');
        $this->assertSame([], $this->layout()['groups'] ?? []);
    }

    public function test_a_shared_slot_caps_the_basket_at_three_divisions(): void
    {
        // Four divisions, one of them shared: refused, whichever way it was reached (a fourth added, a pair split).
        $this->arrange([['left_right', ['A', 'B']], [null, ['C']], [null, [null]], [null, [null]]])->assertSessionHasErrors('basket');
        $this->arrange([['left_right', ['A', 'B']], ['up_down', ['C', null]], [null, [null]]])->assertSessionHasNoErrors();
        $this->arrange([[null, ['A']], [null, ['B']], ['up_down', ['C', null]], [null, [null]]])->assertSessionHasErrors('basket');

        $layout = $this->layout();
        $this->assertSame(5, $layout['divisions']);
        $this->assertCount(2, $layout['groups']);
    }

    public function test_a_page_save_holds_only_a_changed_basket_to_the_division_rule(): void
    {
        // A basket stored before the rule (six divisions, nothing shared) still saves while the save leaves it alone.
        $this->mapping->forceFill(['basket_layout_json' => [['basket' => 1, 'divisions' => 6], ['basket' => 2, 'divisions' => 3]]])->save();
        $save = fn (array $two) => $this->actingAs($this->user)->from('/x')->post("/product-mappings/{$this->mapping->id}/update", ['name' => 'SF2',
            'is_smart' => true, 'basket_layout_json' => [['basket' => 1, 'divisions' => 6], ['basket' => 2] + $two]]);

        $save(['divisions' => 3])->assertSessionHasNoErrors();
        $save(['divisions' => 5, 'groups' => [['from' => 1, 'to' => 2, 'split' => 'up_down']]])->assertSessionHasErrors('basket_layout_json');
        $this->assertSame(3, $this->layout(2)['divisions']);
        $save(['divisions' => 4, 'groups' => [['from' => 1, 'to' => 2, 'split' => 'up_down']]])->assertSessionHasNoErrors();
        $this->assertSame(4, $this->layout(2)['divisions']);
    }

    public function test_a_shared_slot_holds_half(): void
    {
        $this->arrange([['up_down', ['A', 'B']], [null, ['C']]]);
        $slots = app(SkuPlanogram::class)->forMapping($this->mapping->id, Vend::MACHINE_TYPE_SMART_FREEZER);
        $capacity = fn ($code) => $slots[$this->items[$code]->product_id]->capacity;

        // Listed 20: basket 1 holds half (10), a shared slot half of that (5); basket 2 holds it all.
        $this->assertSame([5, 5, 10, 20], [$capacity('A'), $capacity('B'), $capacity('C'), $capacity('D')]);
    }

    public function test_the_menu_says_how_two_skus_share_a_slot(): void
    {
        $this->arrange([['up_down', ['A', 'B']], [null, ['C']]]);
        $vend = Vend::create(['code' => 50002, 'machine_type' => Vend::MACHINE_TYPE_SMART_FREEZER, 'is_active' => 1, 'operator_id' => 1,
            'product_mapping_id' => $this->mapping->id]);
        $rows = collect(app(\App\Http\Controllers\VendController::class)->getVendMenu($vend->code)->getData(true))->keyBy('channel_code');

        $this->assertSame(['up_down', 'up'], [$rows['11']['slot_split'], $rows['11']['slot_place']]);
        $this->assertSame('down', $rows['12']['slot_place']);
        $this->assertArrayNotHasKey('slot_split', $rows['13']);
    }

    public function test_the_page_save_keeps_the_groups(): void
    {
        $this->arrange([['up_down', ['A', 'B']], [null, ['C']]]);
        $since = $this->layout()['groups'][0]['since'];
        $this->actingAs($this->user)->from('/x')->post("/product-mappings/{$this->mapping->id}/update", ['name' => 'SF2', 'is_smart' => true,
            'basket_layout_json' => [['basket' => 1, 'divisions' => 3, 'groups' => [['from' => 1, 'to' => 2, 'split' => 'up_down']]]]])->assertSessionHasNoErrors();

        $this->assertSame($since, $this->layout()['groups'][0]['since']);
    }

    public function test_a_chiller_mapping_cannot_be_arranged(): void
    {
        $this->mapping->forceFill(['is_smart' => false, 'machine_type' => Vend::MACHINE_TYPE_SMART_CHILLER])->save();
        $this->arrange([[null, ['A']], [null, ['B']], [null, ['C']]])->assertSessionHasErrors('basket');
    }
}
