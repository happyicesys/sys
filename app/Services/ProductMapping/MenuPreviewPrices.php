<?php

namespace App\Services\ProductMapping;

use App\Models\ProductMapping;
use App\Models\SellingPrice;
use App\Models\Vend;
use Illuminate\Support\Facades\DB;

/**
 * What the Product Mapping page's mock menu screen needs beyond the mapping itself (Brian, 2026-12-11: "virtually
 * generate the menu screen view, so that we can confirm how it looks … RP2 as reference … auto update after every
 * save"). The mapping page has no machine, so the mock prices every tile at a chosen RP; this gives it each mapped
 * product's price on every RP and which RPs the Sites of the bound machines really sell at.
 *
 * Prices are integer cents, read the way `/thumbnails` and `/menu` read them (one `selling_prices` row per product and
 * type; a missing row = no server price). Read only; derived on every page load, nothing stored. Chiller mappings get
 * nothing: their portal prices them and no app of ours draws their menu.
 */
class MenuPreviewPrices
{
    /** The RP a mapping is drawn at until someone picks another (Brian: "by default, we can use RP2"). */
    public const DEFAULT_TYPE = SellingPrice::TYPE_2;

    /**
     * @return array{default_type:int, prices: array<int, array<int, int>>, site_types: list<array{type:int, label:string, machines:int}>}
     */
    public function forMapping(ProductMapping $mapping): array
    {
        $empty = ['default_type' => self::DEFAULT_TYPE, 'prices' => [], 'site_types' => []];
        if ($mapping->isSmartChiller()) {
            return $empty;
        }

        $productIds = DB::table('product_mapping_items')
            ->where('product_mapping_id', $mapping->id)
            ->whereNotNull('product_id')
            ->distinct()
            ->pluck('product_id');

        $prices = [];
        if ($productIds->isNotEmpty()) {
            // Never Eloquent here: SellingPrice eager-loads product.operator on every row.
            foreach (DB::table('selling_prices')->whereIn('product_id', $productIds)->whereIn('type', array_keys(SellingPrice::TYPE_MAPPINGS))
                ->orderBy('id')->get(['product_id', 'type', 'amount']) as $row) {
                if ($row->amount === null) {
                    continue;
                }
                // The newest row wins, as keyBy('product_id') does in the menu feeds.
                $prices[(int) $row->product_id][(int) $row->type] = (int) $row->amount;
            }
        }

        return ['default_type' => self::DEFAULT_TYPE, 'prices' => $prices, 'site_types' => $this->siteTypes($mapping)];
    }

    /**
     * The RPs the Sites of machines on this mapping sell at, with how many machines each — only machines that sell at
     * the server price (a Smart Freezer always does). The same population as MissingSellingPrices::priceTypesInUse.
     *
     * @return list<array{type:int, label:string, machines:int}>
     */
    private function siteTypes(ProductMapping $mapping): array
    {
        return DB::table('vends')
            ->join('customers', 'customers.id', '=', 'vends.customer_id')
            ->where('vends.product_mapping_id', $mapping->id)
            ->where(function ($q) {
                $q->where('vends.is_using_server_price', true)
                    ->orWhere('vends.machine_type', Vend::MACHINE_TYPE_SMART_FREEZER);
            })
            ->whereNotNull('customers.selling_price_type')
            ->groupBy('customers.selling_price_type')
            ->orderBy('customers.selling_price_type')
            ->selectRaw('customers.selling_price_type AS type, COUNT(*) AS machines')
            ->get()
            ->filter(fn ($r) => isset(SellingPrice::TYPE_MAPPINGS[(int) $r->type]))
            ->map(fn ($r) => [
                'type' => (int) $r->type,
                'label' => SellingPrice::TYPE_MAPPINGS[(int) $r->type],
                'machines' => (int) $r->machines,
            ])
            ->values()
            ->all();
    }
}
