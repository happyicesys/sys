<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\CategoryGroup;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** Product SubCategory list: sorted by Category by default (Brian 2026-12-07). */
class ProductSubCategorySortTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $cls = Product::class;
        $iceCream = CategoryGroup::create(['name' => 'Ice cream', 'classname' => $cls]);
        $cake = CategoryGroup::create(['name' => 'Frozen Cake', 'classname' => $cls]);
        $fruit = CategoryGroup::create(['name' => 'Frozen Fruit', 'classname' => $cls]);

        foreach ([
            ['Magnum Series', $iceCream], ['Big Stick', $iceCream], ['Cheesecake', $cake], ['Fruit Chunks', $fruit],
        ] as [$name, $group]) {
            Category::create(['name' => $name, 'category_group_id' => $group->id, 'classname' => $cls]);
        }
    }

    private function names(array $query = []): array
    {
        $names = [];
        $this->actingAs(User::factory()->create())
            ->get(route('categories', $query))
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$names) {
                $names = collect($page->toArray()['props']['categories']['data'])->pluck('name')->all();
            });

        return $names;
    }

    public function test_default_order_is_category_then_sub_category_name(): void
    {
        $this->assertSame(['Cheesecake', 'Fruit Chunks', 'Big Stick', 'Magnum Series'], $this->names());
    }

    public function test_category_descending_keeps_names_ascending_within_a_category(): void
    {
        $this->assertSame(['Big Stick', 'Magnum Series', 'Fruit Chunks', 'Cheesecake'], $this->names(['sortKey' => 'category', 'sortBy' => 'false']));
    }

    public function test_name_sort_still_works(): void
    {
        $this->assertSame(['Big Stick', 'Cheesecake', 'Fruit Chunks', 'Magnum Series'], $this->names(['sortKey' => 'name']));
    }

    public function test_unknown_sort_key_falls_back_to_category(): void
    {
        $this->assertSame(['Cheesecake', 'Fruit Chunks', 'Big Stick', 'Magnum Series'], $this->names(['sortKey' => 'id; drop table categories']));
    }
}
