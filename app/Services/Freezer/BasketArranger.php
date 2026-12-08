<?php

namespace App\Services\Freezer;

use App\Models\ProductMapping;
use App\Models\ProductMappingItem;
use App\Support\FreezerBasket;
use App\Support\FreezerBasketLayout;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Lays one basket of a Smart Freezer mapping out anew, in one step: the order of its SKUs, its empty divisions, and which
 * two share a physical slot and how (Brian, 2026-12-03). Codes always run 1, 2, 3 … left to right, so adding, removing or
 * moving a division renumbers the ones after it; a SKU takes its own Real Capacity with it (halved where it now shares).
 *
 * A basket has up to 5 physical slots, or up to 3 once any of them holds two SKUs (Brian, 2026-12-07; 4 before).
 *
 * It never adds or drops a SKU: the slots must name exactly the items the basket holds, or the page is out of date.
 */
class BasketArranger
{
    /** @param  list<array{split: ?string, items: list<?int>}>  $slots  the physical slots left to right; null = empty */
    public function arrange(ProductMapping $mapping, int $basket, array $slots): void
    {
        if (! $mapping->is_smart) {
            $this->refuse(__('Baskets can be arranged only on a Smart Freezer mapping.'));
        }
        [$divisions, $groups] = $this->read($slots);
        // Brian, 2026-12-07: 5 physical slots at most, 3 once any of them holds two SKUs.
        if (FreezerBasketLayout::breaksSlotRule(count($slots), count($groups))) {
            $this->refuse(FreezerBasketLayout::slotRuleMessage($basket));
        }

        DB::transaction(function () use ($mapping, $basket, $divisions, $groups) {
            $locked = ProductMapping::withoutGlobalScopes()->whereKey($mapping->id)->lockForUpdate()->firstOrFail();
            $items = $locked->productMappingItems()->lockForUpdate()->get()
                ->filter(fn (ProductMappingItem $item) => FreezerBasket::of($item->channel_code) === $basket)->keyBy('id');
            $named = collect($divisions)->filter()->sort()->values()->all();
            if ($items->keys()->sort()->values()->all() !== $named) {
                $this->refuse(__('This basket changed since the page was opened. Reload the page.'));
            }

            $before = FreezerBasketLayout::forMapping($locked);
            $after = $before->withBasket($basket, count($divisions), $groups, Carbon::now()->toIso8601String());
            foreach ($divisions as $index => $itemId) {
                $item = $itemId ? $items->get($itemId) : null;
                if (! $item) {
                    continue;
                }
                $code = FreezerBasket::code($basket, $index + 1);
                // A typed Real Capacity was for the space it had: sharing the slot halves it, leaving one doubles it.
                [$was, $is] = [$before->sharedBy($item->channel_code), $after->sharedBy($code)];
                if ($item->capacity_override && $was !== $is) {
                    $item->capacity_override = max(1, intdiv((int) $item->capacity_override * $was, $is));
                }
                $item->channel_code = $code;
                if ($item->isDirty()) {
                    $item->save();
                }
            }
            $locked->basket_layout_json = $after->toArray();
            $locked->save();
        });
    }

    /** @return array{0: list<?int>, 1: list<array{from: int, to: int, split: string}>} item ids per division, and the groups */
    private function read(array $slots): array
    {
        $divisions = [];
        $groups = [];
        foreach (array_values($slots) as $slot) {
            $items = array_values((array) ($slot['items'] ?? []));
            $split = $slot['split'] ?? null;
            if (count($items) === 2 && in_array($split, FreezerBasketLayout::SPLITS, true)) {
                $groups[] = ['from' => count($divisions) + 1, 'to' => count($divisions) + 2, 'split' => $split];
            } elseif (count($items) !== 1) {
                $this->refuse(__('A division holds one SKU, or two placed up-down or left-right.'));
            }
            foreach ($items as $id) {
                $divisions[] = $id === null ? null : (int) $id;
            }
        }
        if ($divisions === [] || count($divisions) > FreezerBasketLayout::MAX_DIVISIONS) {
            $this->refuse(__('A basket has 1 to :max divisions.', ['max' => FreezerBasketLayout::MAX_DIVISIONS]));
        }

        return [$divisions, $groups];
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['basket' => $message]);
    }
}
