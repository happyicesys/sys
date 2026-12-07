<?php

namespace App\Support;

use App\Models\ProductMapping;

/**
 * How a Smart Freezer mapping's six baskets are divided (`product_mappings.basket_layout_json`):
 * `[{basket, divisions, groups: [{from, to, split, since}]}]`. A division is one channel code ("12" = basket 1, division
 * 2); they run left to right as the CUSTOMER sees the planogram.
 *
 * Since 2026-12-03 (Daniel + Brian) one physical slot may hold two SKUs: two NEIGHBOURING divisions form a group, placed
 * UP_DOWN (one behind the other: the first is up, the far half) or LEFT_RIGHT. Codes still run 11, 12, 13 …; only the
 * picture and the AI read the group. Wanted in baskets 1 and 4, the short ones, but any basket may have it.
 *
 * How many physical slots a basket may have (Brian, 2026-12-04; he calls a physical slot a "division"; 5 since
 * 2026-12-07, his partner's call): up to MAX_SLOTS (5) with no group, up to MAX_SLOTS_WHEN_SHARED (3) once any slot holds
 * two. So a basket of 4 or 5 never shares. A group is two SKUs, never more, so the
 * most SKUs in one basket is 6 (three pairs). `slotRuleBroken()` is the rule; the arranger and the page save refuse a
 * basket that breaks it. A stored layout that breaks it still reads and draws (`from()` does not cut it).
 *
 * Immutable. The one reader and writer of the JSON's shape: the editor, the menu, the planogram popups and both AIs draw
 * from `cells()`. `since` is when the group was made, so a door session filmed before it is read without it.
 */
final class FreezerBasketLayout
{
    public const UP_DOWN = 'up_down';

    public const LEFT_RIGHT = 'left_right';

    public const SPLITS = [self::UP_DOWN, self::LEFT_RIGHT];

    /** Codes in one basket: three physical slots, two SKUs each. */
    public const MAX_DIVISIONS = 6;

    /** Physical slots in a basket with no shared slot (Brian, 2026-12-07: 5; was 4 from 2026-12-04). */
    public const MAX_SLOTS = 5;

    /** Physical slots in a basket once any slot holds two SKUs (Brian, 2026-12-04). */
    public const MAX_SLOTS_WHEN_SHARED = 3;

    /** A new Smart Freezer mapping's divisions per basket (Brian, 2026-12-04: four; was two). */
    public const DEFAULT_DIVISIONS = 4;

    /** Where the two SKUs of a group sit, in code order. */
    private const PLACES = [self::UP_DOWN => ['up', 'down'], self::LEFT_RIGHT => ['left', 'right']];

    /** @param  array<int, array{divisions: int, groups: list<array{from: int, to: int, split: string, since: ?string}>}>  $baskets */
    private function __construct(private readonly array $baskets) {}

    /** @param  mixed  $json  the stored or submitted column; anything that does not fit is left out */
    public static function from(mixed $json): self
    {
        $baskets = [];
        foreach (is_array($json) ? $json : [] as $entry) {
            $basket = (int) (is_array($entry) ? ($entry['basket'] ?? 0) : 0);
            if ($basket < 1 || $basket > FreezerBasket::COUNT) {
                continue;
            }
            $divisions = min(self::MAX_DIVISIONS, max(1, (int) ($entry['divisions'] ?? 1)));
            $baskets[$basket] = ['divisions' => $divisions, 'groups' => self::cleanGroups($entry['groups'] ?? [], $divisions)];
        }
        ksort($baskets);

        return new self($baskets);
    }

    public static function forMapping(?ProductMapping $mapping): self
    {
        return self::from($mapping?->basket_layout_json);
    }

    /** @return list<array{from: int, to: int, split: string, since: ?string}> non-overlapping neighbours within the basket */
    private static function cleanGroups(mixed $groups, int $divisions): array
    {
        $taken = [];
        $out = [];
        foreach (is_array($groups) ? $groups : [] as $group) {
            $from = (int) ($group['from'] ?? 0);
            $split = (string) ($group['split'] ?? '');
            if ($from < 1 || (int) ($group['to'] ?? 0) !== $from + 1 || $from + 1 > $divisions || ! in_array($split, self::SPLITS, true)
                || isset($taken[$from]) || isset($taken[$from + 1])) {
                continue;
            }
            $taken[$from] = $taken[$from + 1] = true;
            $out[$from] = ['from' => $from, 'to' => $from + 1, 'split' => $split, 'since' => isset($group['since']) ? (string) $group['since'] : null];
        }
        ksort($out);

        return array_values($out);
    }

    /** The JSON to store: `groups` only where a basket has one, so a layout without groups reads as it always did. */
    public function toArray(): array
    {
        $out = [];
        foreach ($this->baskets as $basket => $entry) {
            $out[] = ['basket' => $basket, 'divisions' => $entry['divisions']] + ($entry['groups'] !== [] ? ['groups' => $entry['groups']] : []);
        }

        return $out;
    }

    /** A copy with one basket laid out anew. A group that was already there keeps its `since`. */
    public function withBasket(int $basket, int $divisions, array $groups, string $now): self
    {
        $known = [];
        foreach ($this->groups($basket) as $group) {
            $known[$group['from'].$group['split']] = $group['since'];
        }
        $divisions = min(self::MAX_DIVISIONS, max(1, $divisions));
        $baskets = $this->baskets;
        $baskets[$basket] = ['divisions' => $divisions, 'groups' => array_map(
            fn (array $g) => ['since' => $known[$g['from'].$g['split']] ?? $now] + $g,
            self::cleanGroups($groups, $divisions)
        )];
        ksort($baskets);

        return new self($baskets);
    }

    /** As this layout, each group new since $now unless $previous already had it (a whole layout saved from the page). */
    public function datedAgainst(self $previous, string $now): self
    {
        $layout = $previous;
        foreach ($this->baskets as $basket => $entry) {
            $layout = $layout->withBasket($basket, $entry['divisions'], $entry['groups'], $now);
        }

        return new self(array_intersect_key($layout->baskets, $this->baskets));
    }

    /** The most physical slots a basket may have: fewer once a slot is shared. */
    public static function maxSlots(bool $shared): int
    {
        return $shared ? self::MAX_SLOTS_WHEN_SHARED : self::MAX_SLOTS;
    }

    /** Whether $slots physical slots, $groups of them shared, break the rule. */
    public static function breaksSlotRule(int $slots, int $groups): bool
    {
        return $slots > self::maxSlots($groups > 0);
    }

    /** The message a refusal shows. */
    public static function slotRuleMessage(int $basket): string
    {
        return __('Basket :no: up to :max divisions, or up to :shared when any division holds two SKUs.',
            ['no' => $basket, 'max' => self::MAX_SLOTS, 'shared' => self::MAX_SLOTS_WHEN_SHARED]);
    }

    /** Whether this layout's basket breaks the rule. */
    public function slotRuleBroken(int $basket): bool
    {
        return self::breaksSlotRule(count($this->slots($basket)), count($this->groups($basket)));
    }

    /** @return list<int> the baskets whose shape differs between the two layouts */
    public function basketsChangedFrom(self $other): array
    {
        $out = [];
        foreach (range(1, FreezerBasket::COUNT) as $basket) {
            $shape = fn (self $l) => [$l->divisions($basket), array_map(fn ($g) => [$g['from'], $g['split']], $l->groups($basket))];
            if ($shape($this) !== $shape($other)) {
                $out[] = $basket;
            }
        }

        return $out;
    }

    public function divisions(int $basket): int
    {
        return $this->baskets[$basket]['divisions'] ?? 1;
    }

    /** @return list<array{from: int, to: int, split: string, since: ?string}> */
    public function groups(int $basket): array
    {
        return $this->baskets[$basket]['groups'] ?? [];
    }

    public function hasGroups(): bool
    {
        return collect($this->baskets)->contains(fn (array $entry) => $entry['groups'] !== []);
    }

    /** @return array{from: int, to: int, split: string, since: ?string}|null the group a channel code belongs to */
    public function groupOf(string|int|null $code): ?array
    {
        $basket = FreezerBasket::of($code);
        $division = FreezerBasket::divisionOf($code);
        if ($basket === null || $division === null) {
            return null;
        }
        foreach ($this->groups($basket) as $group) {
            if ($division === $group['from'] || $division === $group['to']) {
                return $group;
            }
        }

        return null;
    }

    /**
     * Where a grouped code sits in its shared slot, for the menu and the AI; null for a code with its own slot.
     *
     * @return array{split: string, place: string, with: string}|null
     */
    public function placement(string|int|null $code): ?array
    {
        $group = $this->groupOf($code);
        if ($group === null) {
            return null;
        }
        $first = FreezerBasket::divisionOf($code) === $group['from'];

        return [
            'split' => $group['split'],
            'place' => self::PLACES[$group['split']][$first ? 0 : 1],
            'with' => FreezerBasket::code(FreezerBasket::of($code), $first ? $group['to'] : $group['from']),
        ];
    }

    /** SKUs sharing this code's physical slot, itself included: 1 or 2. */
    public function sharedBy(string|int|null $code): int
    {
        return $this->groupOf($code) === null ? 1 : 2;
    }

    /** @return list<list<int>> the basket's physical slots left to right, each with its division(s) */
    public function slots(int $basket, ?int $divisions = null): array
    {
        $divisions ??= $this->divisions($basket);
        $starts = [];
        foreach ($this->groups($basket) as $group) {
            if ($group['to'] <= $divisions) {
                $starts[$group['from']] = true;
            }
        }
        $slots = [];
        for ($division = 1; $division <= $divisions; $division++) {
            $slots[] = isset($starts[$division]) ? [$division, ++$division] : [$division];
        }

        return $slots;
    }

    /**
     * Each code's place in its basket as the customer sees it, shares of the basket: [x, y, width, height], x from the
     * left, y from the top (the far side). Physical slots share the width evenly; a group halves its slot.
     *
     * @param  int|null  $divisions  how many divisions the basket had (a past session's own count), else the layout's
     * @return array<string, array{0: float, 1: float, 2: float, 3: float}>
     */
    public function cells(int $basket, ?int $divisions = null): array
    {
        $slots = $this->slots($basket, $divisions);
        $width = 1 / max(1, count($slots));
        $cells = [];
        foreach ($slots as $i => $slot) {
            $x = $i * $width;
            $split = count($slot) === 2 ? $this->groupOf(FreezerBasket::code($basket, $slot[0]))['split'] : null;
            foreach ($slot as $n => $division) {
                $cells[FreezerBasket::code($basket, $division)] = match ($split) {
                    self::UP_DOWN => [$x, $n * 0.5, $width, 0.5],
                    self::LEFT_RIGHT => [$x + $n * $width / 2, 0.0, $width / 2, 1.0],
                    default => [$x, 0.0, $width, 1.0],
                };
            }
        }

        return $cells;
    }

    /** The layout a door session at $at was filmed with: a group made later is not there yet. */
    public function at(?string $at): self
    {
        if ($at === null) {
            return $this;
        }
        $baskets = [];
        foreach ($this->baskets as $basket => $entry) {
            $baskets[$basket] = ['divisions' => $entry['divisions'], 'groups' => array_values(array_filter($entry['groups'],
                fn (array $g) => $g['since'] === null || strtotime($g['since']) <= strtotime($at)))];
        }

        return new self($baskets);
    }
}
