<?php

namespace Tests\Unit;

use App\Services\SmartFreezer\Claude\SectionMap;
use App\Support\FreezerBasket;
use App\Support\FreezerBasketLayout;
use PHPUnit\Framework\TestCase;

class FreezerBasketLayoutTest extends TestCase
{
    private function layout(array $groups, int $divisions = 4): FreezerBasketLayout
    {
        return FreezerBasketLayout::from([['basket' => 1, 'divisions' => $divisions, 'groups' => $groups]]);
    }

    public function test_a_code_is_basket_then_division(): void
    {
        $this->assertSame([1, 6, null, null, null], array_map([FreezerBasket::class, 'of'], ['12', 63, '7', '71', null]));
        $this->assertSame(3, FreezerBasket::divisionOf('23'));
        $this->assertNull(FreezerBasket::divisionOf('20'));
    }

    public function test_a_layout_without_groups_stores_and_draws_as_before(): void
    {
        $layout = FreezerBasketLayout::from([['basket' => 2, 'divisions' => 3]]);

        $this->assertSame([['basket' => 2, 'divisions' => 3]], $layout->toArray());
        $this->assertFalse($layout->hasGroups());
        $cells = $layout->cells(2);
        $this->assertEqualsWithDelta([1 / 3, 0, 1 / 3, 1], $cells['22'], 1e-9);
        $this->assertNull($layout->placement('22'));
        $this->assertSame(1, $layout->sharedBy('22'));
    }

    public function test_an_up_down_group_halves_its_slots_height_and_a_left_right_one_its_width(): void
    {
        $layout = $this->layout([['from' => 1, 'to' => 2, 'split' => 'up_down'], ['from' => 4, 'to' => 5, 'split' => 'left_right']], 5);

        $this->assertSame([[1, 2], [3], [4, 5]], $layout->slots(1));
        $cells = $layout->cells(1);
        $this->assertEqualsWithDelta([0, 0, 1 / 3, 0.5], $cells['11'], 1e-9);
        $this->assertEqualsWithDelta([0, 0.5, 1 / 3, 0.5], $cells['12'], 1e-9);
        $this->assertEqualsWithDelta([1 / 3, 0, 1 / 3, 1], $cells['13'], 1e-9);
        $this->assertEqualsWithDelta([5 / 6, 0, 1 / 6, 1], $cells['15'], 1e-9);
        $this->assertSame(['split' => 'up_down', 'place' => 'down', 'with' => '11'], $layout->placement('12'));
        $this->assertSame(['split' => 'left_right', 'place' => 'left', 'with' => '15'], $layout->placement(14));
        $this->assertSame([2, 1], [$layout->sharedBy('12'), $layout->sharedBy('13')]);
    }

    public function test_only_free_neighbours_inside_the_basket_make_a_group(): void
    {
        $layout = $this->layout([
            ['from' => 1, 'to' => 3, 'split' => 'up_down'],   // not neighbours
            ['from' => 2, 'to' => 3, 'split' => 'up_down'],
            ['from' => 3, 'to' => 4, 'split' => 'up_down'],   // 3 is taken
            ['from' => 4, 'to' => 5, 'split' => 'up_down'],   // past the basket
            ['from' => 1, 'to' => 2, 'split' => 'diagonal'],
        ]);

        $this->assertSame([[2, 3]], array_map(fn ($g) => [$g['from'], $g['to']], $layout->groups(1)));
        $this->assertSame(6, FreezerBasketLayout::from([['basket' => 1, 'divisions' => 9]])->divisions(1));
        $this->assertSame([], FreezerBasketLayout::from('junk')->toArray());
    }

    public function test_a_group_keeps_the_day_it_was_made_and_an_older_session_is_read_without_it(): void
    {
        $layout = FreezerBasketLayout::from([['basket' => 1, 'divisions' => 3]])
            ->withBasket(1, 3, [['from' => 1, 'to' => 2, 'split' => 'up_down']], '2026-12-03T10:00:00+08:00')
            ->withBasket(1, 4, [['from' => 1, 'to' => 2, 'split' => 'up_down'], ['from' => 3, 'to' => 4, 'split' => 'left_right']], '2026-12-05T10:00:00+08:00');

        $this->assertSame(['2026-12-03T10:00:00+08:00', '2026-12-05T10:00:00+08:00'], array_column($layout->groups(1), 'since'));
        $this->assertCount(0, $layout->at('2026-12-03T09:59:00+08:00')->groups(1));
        $this->assertCount(1, $layout->at('2026-12-04T00:00:00+08:00')->groups(1));
        $this->assertCount(2, $layout->at('2026-12-05T10:00:00+08:00')->groups(1));
        // Saving the whole layout from the page keeps the dates it already has.
        $saved = FreezerBasketLayout::from([['basket' => 1, 'divisions' => 4, 'groups' => [['from' => 1, 'to' => 2, 'split' => 'up_down']]]])
            ->datedAgainst($layout, '2027-01-01T00:00:00+08:00');
        $this->assertSame(['2026-12-03T10:00:00+08:00'], array_column($saved->groups(1), 'since'));
    }

    public function test_the_ai_section_map_is_the_planogram_turned_half_round(): void
    {
        $baskets = [1 => [0.5, 0.8, 0.7], 2 => [0.5, 0.7, 0.5]];
        $plain = collect(SectionMap::labels($baskets, [1 => 3]))->keyBy('code');
        $this->assertEqualsWithDelta(0.75, $plain['11']['x'], 1e-9); // section 1 at the right end, as before
        $this->assertEqualsWithDelta(0.7, $plain['11']['y'], 1e-9);

        $layout = $this->layout([['from' => 1, 'to' => 2, 'split' => 'up_down']]);
        $map = collect(SectionMap::labels($baskets, [1 => 4], $layout))->keyBy('code');
        $this->assertEqualsWithDelta($map['11']['x'], $map['12']['x'], 1e-9);
        $this->assertEqualsWithDelta(0.75, $map['11']['x'], 1e-9);
        $this->assertGreaterThan($map['12']['y'], $map['11']['y'], 'up = the far half from the customer = nearer camera 3, lower in its picture');
        $this->assertEqualsWithDelta(0.55, $map['14']['x'], 1e-9);
    }

    /** Brian, 2026-12-07: five slots with nothing shared (was four), three once one is shared. */
    public function test_five_slots_with_nothing_shared_three_once_one_is_shared(): void
    {
        $this->assertFalse(FreezerBasketLayout::breaksSlotRule(4, 0));
        $this->assertFalse(FreezerBasketLayout::breaksSlotRule(5, 0));
        $this->assertTrue(FreezerBasketLayout::breaksSlotRule(6, 0));
        $this->assertFalse(FreezerBasketLayout::breaksSlotRule(3, 3), 'three pairs = six SKUs, the most');
        $this->assertTrue(FreezerBasketLayout::breaksSlotRule(4, 1));

        $layout = FreezerBasketLayout::from([['basket' => 1, 'divisions' => 5, 'groups' => [['from' => 1, 'to' => 2, 'split' => 'left_right']]],
            ['basket' => 2, 'divisions' => 5, 'groups' => [['from' => 1, 'to' => 2, 'split' => 'up_down'], ['from' => 4, 'to' => 5, 'split' => 'up_down']]]]);
        $this->assertTrue($layout->slotRuleBroken(1), 'four slots, one shared');
        $this->assertFalse($layout->slotRuleBroken(2), 'three slots, two shared');
    }
}
