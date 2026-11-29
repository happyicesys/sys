<?php

namespace App\Services\SmartFreezer;

use App\Models\Product;
use App\Models\ProductLookalikeGroup;
use Illuminate\Support\Facades\DB;

/**
 * Look-alike groups (Brian, 2026-11-29). Zijia's modelling team warned that some packs cannot be told apart by a
 * freezer camera (Kit Kat / Pistachio Kunafa eclair; Citron Yuzu / White Chocolate Velvet). Both AIs name a product
 * by where the hand went, so two look-alikes in one basket read as either. The planogram editor warns:
 *
 *  - same basket       → "same_basket" (red): the AI cannot tell them apart;
 *  - neighbouring basket → "next_basket" (amber): a reach across the edge can be read as the other one.
 *
 * Baskets sit as the freezer face (SmartFreezerLayout): 1-2-3 down the left, 4-5-6 down the right, so 1↔4, 2↔5, 3↔6
 * share a row. A warning never blocks: ops may have no other place.
 *
 * The one writer of product_lookalike_groups and products.lookalike_group_id. A group left with no member is
 * deleted; a group of one stays (a person is still filling it) and warns about nothing.
 */
class LookalikeGroups
{
    public const SAME_BASKET = 'same_basket';

    public const NEXT_BASKET = 'next_basket';

    /** Baskets that share an edge with each basket. */
    public const NEIGHBOURS = [
        1 => [2, 4],
        2 => [1, 3, 5],
        3 => [2, 6],
        4 => [1, 5],
        5 => [2, 4, 6],
        6 => [3, 5],
    ];

    /**
     * Every group with its members, for the pickers: [{id, name, products: [{id, code, name}]}].
     *
     * @return list<array<string, mixed>>
     */
    public function options(): array
    {
        // Product scopes stay on: a viewer sees only members they may see (ProductOwners), and a group with none
        // of theirs is not listed.
        return ProductLookalikeGroup::query()
            ->with(['products' => fn ($q) => $q->select('products.id', 'products.code', 'products.name', 'products.lookalike_group_id')->orderBy('code')])
            ->orderBy('name')
            ->get()
            ->filter(fn (ProductLookalikeGroup $g) => $g->products->isNotEmpty())
            ->map(fn (ProductLookalikeGroup $g) => [
                'id' => $g->id,
                'name' => $g->name,
                'products' => $g->products->map(fn ($p) => ['id' => $p->id, 'code' => $p->code, 'name' => $p->name])->values()->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * product id => group id, for every product in a group. Small (a few dozen rows), so the planogram editor gets
     * all of it and can warn before a Bind as well as after.
     *
     * @return array<int, int>
     */
    public function groupByProduct(): array
    {
        return Product::withoutGlobalScopes()
            ->whereNotNull('lookalike_group_id')
            ->pluck('lookalike_group_id', 'id')
            ->map(fn ($v) => (int) $v)
            ->all();
    }

    /**
     * Put a product in a group (an existing id, or a new name), or take it out (both null).
     *
     * @throws \DomainException a new name that another group already has, or an unknown group
     */
    public function assign(Product $product, ?int $groupId, ?string $newName, ?int $userId): ?ProductLookalikeGroup
    {
        $newName = $newName !== null ? trim(preg_replace('/\s+/u', ' ', $newName)) : null;

        return DB::transaction(function () use ($product, $groupId, $newName, $userId) {
            $old = $product->lookalike_group_id;

            if ($newName !== null && $newName !== '') {
                if (ProductLookalikeGroup::where('name', $newName)->exists()) {
                    throw new \DomainException(__('A look-alike group named ":name" already exists. Pick it from the list.', ['name' => $newName]));
                }
                $group = ProductLookalikeGroup::create(['name' => $newName, 'created_by' => $userId]);
            } elseif ($groupId !== null) {
                $group = ProductLookalikeGroup::find($groupId);
                if (! $group) {
                    throw new \DomainException(__('That look-alike group no longer exists.'));
                }
            } else {
                $group = null;
            }

            // Saved through the model so the audit log (user_logs) records the change like any product field.
            $product->lookalike_group_id = $group?->id;
            $product->save();

            if ($old && $old !== $group?->id) {
                $this->dropIfEmpty((int) $old);
            }

            return $group;
        });
    }

    /**
     * Apply one suggestion (Suggest with Claude) as a person saw it: every listed product joins the group a member
     * is already in, else a new group under the suggested name ("Name (2)" when taken). Products are found through
     * the product scopes, so a person can only move what they may see.
     *
     * @param  list<int>  $productIds
     */
    public function applySuggestion(string $name, array $productIds, ?int $existingGroupId, ?int $userId): ProductLookalikeGroup
    {
        return DB::transaction(function () use ($name, $productIds, $existingGroupId, $userId) {
            $products = Product::whereIn('id', $productIds)->get();
            if ($products->count() < 2) {
                throw new \DomainException(__('A look-alike group needs at least two products you can see.'));
            }

            $group = $existingGroupId ? ProductLookalikeGroup::find($existingGroupId) : null;
            if (! $group) {
                $base = trim(preg_replace('/\s+/u', ' ', $name)) ?: __('Look-alike');
                $candidate = $base;
                for ($n = 2; ProductLookalikeGroup::where('name', $candidate)->exists(); $n++) {
                    $candidate = "{$base} ({$n})";
                }
                $group = ProductLookalikeGroup::create(['name' => $candidate, 'created_by' => $userId]);
            }

            foreach ($products as $product) {
                $old = $product->lookalike_group_id;
                if ($old === $group->id) {
                    continue;
                }
                $product->lookalike_group_id = $group->id;
                $product->save();
                if ($old) {
                    $this->dropIfEmpty((int) $old);
                }
            }

            return $group;
        });
    }

    /** Rename a group; names stay unique. */
    public function rename(ProductLookalikeGroup $group, string $name): void
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name));
        if ($name === '' || ProductLookalikeGroup::where('name', $name)->where('id', '!=', $group->id)->exists()) {
            throw new \DomainException(__('A look-alike group named ":name" already exists. Pick it from the list.', ['name' => $name]));
        }
        $group->update(['name' => $name]);
    }

    /**
     * Look-alikes placed too close in a planogram. Items: [{channel_code, product_id}], codes "<basket><division>".
     * Each pair once, worst first: [{level, group_id, a: {code, product_id}, b: {code, product_id}}].
     *
     * @param  iterable<array{channel_code: string|int, product_id: int|null}>  $items
     * @param  array<int, int>|null  $groupByProduct  defaults to groupByProduct()
     * @return list<array<string, mixed>>
     */
    public function conflicts(iterable $items, ?array $groupByProduct = null): array
    {
        $groupByProduct ??= $this->groupByProduct();
        $placed = [];
        foreach ($items as $item) {
            $pid = (int) ($item['product_id'] ?? 0);
            $code = (string) ($item['channel_code'] ?? '');
            if (! $pid || ! isset($groupByProduct[$pid]) || ! preg_match('/^[1-6]\d$/', $code)) {
                continue;
            }
            $placed[] = ['code' => $code, 'basket' => (int) $code[0], 'product_id' => $pid, 'group' => $groupByProduct[$pid]];
        }

        $out = [];
        $n = count($placed);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                [$a, $b] = [$placed[$i], $placed[$j]];
                if ($a['group'] !== $b['group'] || $a['product_id'] === $b['product_id']) {
                    continue;
                }
                $level = self::level($a['basket'], $b['basket']);
                if ($level) {
                    $out[] = ['level' => $level, 'group_id' => $a['group'],
                        'a' => ['code' => $a['code'], 'product_id' => $a['product_id']],
                        'b' => ['code' => $b['code'], 'product_id' => $b['product_id']]];
                }
            }
        }
        usort($out, fn ($x, $y) => [$x['level'] === self::SAME_BASKET ? 0 : 1, $x['a']['code'], $x['b']['code']]
            <=> [$y['level'] === self::SAME_BASKET ? 0 : 1, $y['a']['code'], $y['b']['code']]);

        return $out;
    }

    public static function level(int $basketA, int $basketB): ?string
    {
        if ($basketA === $basketB) {
            return self::SAME_BASKET;
        }

        return in_array($basketB, self::NEIGHBOURS[$basketA] ?? [], true) ? self::NEXT_BASKET : null;
    }

    private function dropIfEmpty(int $groupId): void
    {
        if (! Product::withoutGlobalScopes()->where('lookalike_group_id', $groupId)->exists()) {
            ProductLookalikeGroup::whereKey($groupId)->delete();
        }
    }
}
