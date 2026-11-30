<?php

namespace App\Services\SmartFreezer;

use App\Models\Product;
use App\Models\ProductLookalikeGroup;
use App\Models\ZijiaSkuApplication;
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
     * Product → Edit's read-only line: the product's group and the other members the viewer may see, or null.
     *
     * @return array{id: int, name: string, others: list<array{id: int, code: string, name: string}>}|null
     */
    public function forProduct(Product $product): ?array
    {
        $group = $product->lookalike_group_id ? ProductLookalikeGroup::find($product->lookalike_group_id) : null;
        if (! $group) {
            return null;
        }
        $others = Product::where('lookalike_group_id', $group->id)->where('id', '!=', $product->id)
            ->orderBy('code')->get(['id', 'code', 'name']);

        return [
            'id' => $group->id,
            'name' => $group->name,
            'others' => $others->map(fn ($p) => ['id' => $p->id, 'code' => $p->code, 'name' => $p->name])->values()->all(),
        ];
    }

    /**
     * product id => the photo that shows the pack as the freezer camera sees it: the first top-down ('high') photo of
     * its Zijia training application (approved first, else the newest draft / submitted one), else that
     * application's pack shot. Products with no application are left out.
     *
     * @param  list<int>|null  $productIds  null = every product with an application
     * @return array<int, string>
     */
    public function trainingPhotos(?array $productIds = null): array
    {
        $apps = ZijiaSkuApplication::query()
            ->when($productIds !== null, fn ($q) => $q->whereIn('product_id', $productIds))
            ->whereIn('status', [ZijiaSkuApplication::STATUS_APPROVED, ZijiaSkuApplication::STATUS_SUBMITTED, ZijiaSkuApplication::STATUS_DRAFT])
            ->orderByRaw("CASE WHEN status = 'approved' THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->get(['id', 'product_id', 'status', 'package_image_url', 'model_pics']);

        $out = [];
        foreach ($apps as $app) {
            if (isset($out[$app->product_id])) {
                continue;
            }
            $url = ($app->model_pics['high'][0] ?? null) ?: $app->package_image_url;
            if (is_string($url) && $url !== '') {
                $out[$app->product_id] = $url;
            }
        }

        return $out;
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
     * A new group of the given products (the Look-alike Groups tab). Products are found through the product scopes,
     * so a person can only group what they may see; one already in another group moves (the page asks first).
     *
     * @param  list<int>  $productIds
     *
     * @throws \DomainException a taken name, or fewer than two products
     */
    public function create(string $name, array $productIds, ?int $userId): ProductLookalikeGroup
    {
        $name = self::cleanName($name);

        return DB::transaction(function () use ($name, $productIds, $userId) {
            if ($name === '' || ProductLookalikeGroup::where('name', $name)->exists()) {
                throw new \DomainException(__('A look-alike group named ":name" already exists. Pick another name.', ['name' => $name]));
            }
            $products = Product::whereIn('id', $productIds)->get();
            if ($products->count() < 2) {
                throw new \DomainException(__('A look-alike group needs at least two products you can see.'));
            }
            $group = ProductLookalikeGroup::create(['name' => $name, 'created_by' => $userId]);
            $this->moveInto($group, $products);

            return $group;
        });
    }

    /**
     * Add products to a group; one already in another group moves.
     *
     * @param  list<int>  $productIds
     */
    public function addMembers(ProductLookalikeGroup $group, array $productIds): void
    {
        DB::transaction(function () use ($group, $productIds) {
            $products = Product::whereIn('id', $productIds)->get();
            if ($products->isEmpty()) {
                throw new \DomainException(__('None of those products can be added.'));
            }
            $this->moveInto($group, $products);
        });
    }

    /** Take one product out; a group left with no member is deleted. */
    public function removeMember(ProductLookalikeGroup $group, Product $product): void
    {
        if ((int) $product->lookalike_group_id !== $group->id) {
            return;
        }
        DB::transaction(function () use ($group, $product) {
            // Saved through the model so the audit log (user_logs) records the change like any product field.
            $product->lookalike_group_id = null;
            $product->save();
            $this->dropIfEmpty($group->id);
        });
    }

    /**
     * Delete a group: every member the viewer may see leaves it. A member of another operator the viewer cannot see
     * keeps the group alive for that operator.
     */
    public function delete(ProductLookalikeGroup $group): void
    {
        DB::transaction(function () use ($group) {
            foreach (Product::where('lookalike_group_id', $group->id)->get() as $product) {
                $product->lookalike_group_id = null;
                $product->save();
            }
            $this->dropIfEmpty($group->id);
        });
    }

    /** @param  \Illuminate\Support\Collection<int, Product>  $products */
    private function moveInto(ProductLookalikeGroup $group, $products): void
    {
        foreach ($products as $product) {
            $old = $product->lookalike_group_id;
            if ((int) $old === $group->id) {
                continue;
            }
            $product->lookalike_group_id = $group->id;
            $product->save();
            if ($old) {
                $this->dropIfEmpty((int) $old);
            }
        }
    }

    private static function cleanName(string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $name));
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
                $base = self::cleanName($name) ?: __('Look-alike');
                $candidate = $base;
                for ($n = 2; ProductLookalikeGroup::where('name', $candidate)->exists(); $n++) {
                    $candidate = "{$base} ({$n})";
                }
                $group = ProductLookalikeGroup::create(['name' => $candidate, 'created_by' => $userId]);
            }

            $this->moveInto($group, $products);

            return $group;
        });
    }

    /** Rename a group; names stay unique. */
    public function rename(ProductLookalikeGroup $group, string $name): void
    {
        $name = self::cleanName($name);
        if ($name === '' || ProductLookalikeGroup::where('name', $name)->where('id', '!=', $group->id)->exists()) {
            throw new \DomainException(__('A look-alike group named ":name" already exists. Pick another name.', ['name' => $name]));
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
