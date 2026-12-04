<?php

namespace App\Services\ProductMapping;

use App\Models\ProductMapping;
use App\Models\SellingPrice;
use App\Models\Vend;
use Illuminate\Support\Facades\DB;

/**
 * Which mapped products have no selling price the machines on this mapping can sell at (Brian, 2026-12-05: 50002's
 * tiles 41–44 read "Unavailable" and could not be tapped — EZ-101/102/106/110 were mapped with no price at all).
 *
 * A machine on Server Price sells at its Site's RP (`customers.selling_price_type`); a Smart Freezer always does, and
 * drops a `/menu` row with no `server_price`, so a missing price is a product the customer cannot buy. A vending
 * machine on Server Price falls back to its board price instead, which is still not the price ops meant.
 *
 * The RPs checked are those of the Sites of machines bound to the mapping on Server Price. A product with no
 * selling price at all is listed even when no such machine is bound yet, so the gap shows before the first bind.
 * CityBox chiller mappings are skipped: their portal prices them, never `selling_prices`.
 *
 * Read only; derived on every page load, nothing stored.
 */
class MissingSellingPrices
{
    /**
     * @return array{price_types: list<string>, items: list<array{product_id:int, code:?string, name:?string,
     *     channel_codes: list<string>, missing: list<string>, has_any_price: bool}>}
     */
    public function forMapping(ProductMapping $mapping): array
    {
        if ($mapping->isSmartChiller()) {
            return ['price_types' => [], 'items' => []];
        }

        $types = $this->priceTypesInUse($mapping);

        $rows = DB::table('product_mapping_items as pmi')
            ->join('products as p', 'p.id', '=', 'pmi.product_id')
            ->where('pmi.product_mapping_id', $mapping->id)
            ->orderByRaw('CAST(pmi.channel_code AS UNSIGNED), pmi.channel_code')
            ->get(['pmi.product_id', 'pmi.channel_code', 'p.code', 'p.name']);

        if ($rows->isEmpty()) {
            return ['price_types' => $this->labels($types), 'items' => []];
        }

        $pricedTypes = DB::table('selling_prices')
            ->whereIn('product_id', $rows->pluck('product_id')->unique()->values())
            ->whereNotNull('amount')
            ->where('amount', '>', 0)
            ->get(['product_id', 'type'])
            ->groupBy('product_id')
            ->map(fn ($prices) => $prices->pluck('type')->map(fn ($t) => (int) $t)->unique()->values()->all());

        $items = [];
        foreach ($rows->groupBy('product_id') as $productId => $productRows) {
            $has = $pricedTypes->get($productId, []);
            $missing = array_values(array_diff($types, $has));
            if ($has !== [] && $missing === []) {
                continue;
            }
            $first = $productRows->first();
            $items[] = [
                'product_id' => (int) $productId,
                'code' => $first->code,
                'name' => $first->name,
                'channel_codes' => $productRows->pluck('channel_code')->map(fn ($c) => (string) $c)->values()->all(),
                'missing' => $this->labels($missing),
                'has_any_price' => $has !== [],
            ];
        }

        return ['price_types' => $this->labels($types), 'items' => $items];
    }

    /**
     * The RPs of the Sites whose machines on this mapping sell at the server price. Freezers always do
     * (`Vend::requiresServerPrice`), whatever the stored flag says.
     *
     * @return list<int>
     */
    public function priceTypesInUse(ProductMapping $mapping): array
    {
        return DB::table('vends')
            ->join('customers', 'customers.id', '=', 'vends.customer_id')
            ->where('vends.product_mapping_id', $mapping->id)
            ->where(function ($q) {
                $q->where('vends.is_using_server_price', true)
                    ->orWhere('vends.machine_type', Vend::MACHINE_TYPE_SMART_FREEZER);
            })
            ->whereNotNull('customers.selling_price_type')
            ->distinct()
            ->orderBy('customers.selling_price_type')
            ->pluck('customers.selling_price_type')
            ->map(fn ($t) => (int) $t)
            ->filter(fn ($t) => isset(SellingPrice::TYPE_MAPPINGS[$t]))
            ->values()
            ->all();
    }

    /** @return list<string> */
    private function labels(array $types): array
    {
        return array_values(array_map(fn ($t) => SellingPrice::TYPE_MAPPINGS[$t] ?? ('RP'.$t), $types));
    }
}
