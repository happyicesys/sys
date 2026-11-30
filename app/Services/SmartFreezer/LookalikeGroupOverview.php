<?php

namespace App\Services\SmartFreezer;

use App\Models\Product;
use App\Models\ProductLookalikeGroup;
use App\Models\ProductMapping;
use App\Models\Vend;

/**
 * What Products → Look-alike Groups shows (Brian, 2026-11-30: the group is what staff manage, so it has its own tab).
 * Each group with every member's photo as the freezer camera sees it, and the active freezer planograms where two
 * members sit in the same basket (red) or in neighbouring baskets (amber), so ops see which mappings to fix without
 * opening each one. Read only; LookalikeGroups is the writer.
 *
 * Every query keeps the viewer's scopes: products (ProductOwners), mappings (OperatorProductMappingScope) and the
 * machines listed under a mapping (Vend's operator scope).
 */
class LookalikeGroupOverview
{
    public function __construct(private readonly LookalikeGroups $groups) {}

    /**
     * [{id, name, products: [{id, code, name, is_active, photo_url, thumbnail_url}], clashes: [...]}], by name.
     *
     * @return list<array<string, mixed>>
     */
    public function groups(): array
    {
        $groups = ProductLookalikeGroup::query()
            ->with(['products' => fn ($q) => $q->select('products.id', 'products.code', 'products.name', 'products.is_active', 'products.lookalike_group_id')
                ->with('thumbnail')->orderBy('code')])
            ->orderBy('name')
            ->get()
            ->filter(fn (ProductLookalikeGroup $g) => $g->products->isNotEmpty())
            ->values();

        $members = $groups->flatMap->products;
        $photos = $this->groups->trainingPhotos($members->pluck('id')->all());
        $clashes = $this->clashes($members->pluck('lookalike_group_id', 'id')->map(fn ($v) => (int) $v)->all(),
            $members->pluck('code', 'id')->all());

        return $groups->map(fn (ProductLookalikeGroup $g) => [
            'id' => $g->id,
            'name' => $g->name,
            'products' => $g->products->map(fn (Product $p) => $this->productRow($p, $photos))->values()->all(),
            'clashes' => $clashes[$g->id] ?? [],
        ])->all();
    }

    /**
     * Products to add, by code or name, that the viewer may see, each with its photo and current group. Inactive ones
     * too, active first: a new SKU is trained with Zijia and should be grouped before it goes live (2026-11-30, the
     * Zijia-flagged eclairs E-05 … E-10 were all still inactive).
     *
     * @return list<array<string, mixed>>
     */
    public function search(string $term, int $limit = 20): array
    {
        $term = trim($term);
        if ($term === '') {
            return [];
        }
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';

        $products = Product::query()
            ->where(fn ($q) => $q->where('code', 'like', $like)->orWhere('name', 'like', $like))
            ->with(['thumbnail', 'lookalikeGroup:id,name'])
            ->orderByDesc('is_active')
            ->orderBy('code')
            ->limit($limit)
            ->get(['id', 'code', 'name', 'is_active', 'lookalike_group_id']);
        $photos = $this->groups->trainingPhotos($products->pluck('id')->all());

        return $products->map(fn (Product $p) => $this->productRow($p, $photos) + [
            'group_id' => $p->lookalike_group_id ? (int) $p->lookalike_group_id : null,
            'group_name' => $p->lookalikeGroup?->name,
        ])->all();
    }

    /**
     * group id => [{mapping_id, mapping_name, machines: [label], pairs: [{level, a: {code, product}, b: {...}}]}],
     * worst first. Active freezer planograms only (a chiller has no baskets).
     *
     * @param  array<int, int>  $groupByProduct  product id => group id
     * @param  array<int, string>  $codeByProduct  product id => product code
     * @return array<int, list<array<string, mixed>>>
     */
    private function clashes(array $groupByProduct, array $codeByProduct): array
    {
        if (count($groupByProduct) < 2) {
            return [];
        }

        $mappings = ProductMapping::query()
            ->where('is_smart', true)
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('machine_type')->orWhere('machine_type', '!=', Vend::MACHINE_TYPE_SMART_CHILLER))
            ->whereHas('productMappingItemsNormalSequence', fn ($q) => $q->whereIn('product_id', array_keys($groupByProduct)))
            ->with([
                'productMappingItemsNormalSequence:id,product_mapping_id,channel_code,product_id',
                'vends:id,code,code_prefix,product_mapping_id',
            ])
            ->orderBy('name')
            ->get(['id', 'name']);

        $out = [];
        foreach ($mappings as $mapping) {
            $items = $mapping->productMappingItemsNormalSequence
                ->map(fn ($i) => ['channel_code' => $i->channel_code, 'product_id' => $i->product_id])->all();
            $byGroup = [];
            foreach ($this->groups->conflicts($items, $groupByProduct) as $c) {
                $byGroup[$c['group_id']][] = [
                    'level' => $c['level'],
                    'a' => ['code' => $c['a']['code'], 'product' => $codeByProduct[$c['a']['product_id']] ?? ''],
                    'b' => ['code' => $c['b']['code'], 'product' => $codeByProduct[$c['b']['product_id']] ?? ''],
                ];
            }
            foreach ($byGroup as $groupId => $pairs) {
                $out[$groupId][] = [
                    'mapping_id' => $mapping->id,
                    'mapping_name' => $mapping->name,
                    'machines' => $mapping->vends->map(fn ($v) => ($v->code_prefix ?? '').$v->code)->values()->all(),
                    'worst' => $pairs[0]['level'],
                    'pairs' => $pairs,
                ];
            }
        }
        foreach ($out as &$list) {
            usort($list, fn ($x, $y) => [$x['worst'] === LookalikeGroups::SAME_BASKET ? 0 : 1, $x['mapping_name']]
                <=> [$y['worst'] === LookalikeGroups::SAME_BASKET ? 0 : 1, $y['mapping_name']]);
        }

        return $out;
    }

    /** @param  array<int, string>  $photos */
    private function productRow(Product $p, array $photos): array
    {
        return [
            'id' => $p->id,
            'code' => $p->code,
            'name' => $p->name,
            'is_active' => (bool) $p->is_active,
            'photo_url' => $photos[$p->id] ?? null,
            'thumbnail_url' => $p->thumbnail?->full_url,
        ];
    }
}
