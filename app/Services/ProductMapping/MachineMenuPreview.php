<?php

namespace App\Services\ProductMapping;

use App\Models\ProductMapping;
use App\Models\ProductMappingItem;
use App\Models\SellingPrice;
use App\Models\Vend;
use App\Support\VendCode;
use Illuminate\Support\Facades\DB;

/**
 * The mock menu card on Setting/Edit (Brian, 2026-12-15: "Machine setting page … can not see the machine's menu
 * page", then "Mock menu card"). The same drawing as Product Mapping's mock (MenuScreenPreview.vue), but for ONE
 * machine: its saved mapping, priced the way that machine charges, so nothing on the card is picked by hand.
 *
 * Price per channel code (integer cents), the rule `/thumbnails` and the boards follow:
 *  - **Server Price with a Site** (every Smart Freezer): the product's row at the Site's RP, newest row wins as in
 *    MenuPreviewPrices. None there: a vending board sells at its own channel price (`from` = board), a freezer
 *    shows "Unavailable" (null).
 *  - **Machine Price, or Server Price with no Site**: the board's own price for that channel (`vend_channels.amount`),
 *    null when the board reports no such channel.
 *
 * Read only, nothing stored. Chillers get null: CityBox draws their menu.
 *
 * `$mappingId` draws another mapping on this machine at its prices: the Ops job item's planogram shows the mapping an
 * "Implement New Mapping" item moves the freezer to (Brian, 2026-12-16), before the machine is bound to it.
 */
class MachineMenuPreview
{
    /**
     * @return array{mapping_id:int, mapping_name:string, is_smart:bool, basket_layout:array, items:list<array>,
     *               machine_label:string, price_source:string, price_type:?int, price_label:?string,
     *               channel_prices: array<string, array{cents:?int, from:?string}>}|null
     */
    public function forVend(Vend $vend, ?int $mappingId = null): ?array
    {
        $mappingId = $mappingId ?: $vend->product_mapping_id;
        if ($vend->isSmartChiller() || ! $mappingId) {
            return null;
        }
        $mapping = ProductMapping::withoutGlobalScopes()->find($mappingId, ['id', 'name', 'is_smart', 'basket_layout_json', 'machine_type']);
        if (! $mapping || $mapping->isSmartChiller()) {
            return null;
        }

        $items = ProductMappingItem::query()
            ->where('product_mapping_id', $mapping->id)
            ->whereNotNull('channel_code')
            ->with(['product:id,code,name,is_active', 'product.thumbnail'])
            ->get(['id', 'product_mapping_id', 'product_id', 'channel_code', 'sequence']);

        $freezer = $vend->isSmartFreezer();
        $serverType = $freezer || $vend->usesServerPrice() ? $this->siteType($vend) : null;
        $source = $serverType !== null ? 'server' : ($freezer || $vend->usesServerPrice() ? 'no_site' : 'machine');

        $rpPrices = [];
        if ($serverType !== null) {
            $productIds = $items->pluck('product_id')->filter()->unique()->values();
            if ($productIds->isNotEmpty()) {
                // Never Eloquent: SellingPrice eager-loads product.operator on every row. Newest row wins.
                foreach (DB::table('selling_prices')->whereIn('product_id', $productIds)->where('type', $serverType)
                    ->orderBy('id')->get(['product_id', 'amount']) as $row) {
                    if ($row->amount !== null) {
                        $rpPrices[(int) $row->product_id] = (int) $row->amount;
                    }
                }
            }
        }

        // The board's own channel prices (cents). A freezer has none.
        $boardPrices = $freezer ? [] : DB::table('vend_channels')
            ->where('vend_id', $vend->id)
            ->where('is_active', true)
            ->pluck('amount', 'code')
            ->map(fn ($cents) => $cents === null ? null : (int) $cents)
            ->all();

        $channelPrices = [];
        foreach ($items as $item) {
            $code = (string) $item->channel_code;
            $board = $boardPrices[$code] ?? $boardPrices[(int) $code] ?? null;
            if ($source === 'server') {
                $rp = $item->product_id ? ($rpPrices[(int) $item->product_id] ?? null) : null;
                $channelPrices[$code] = $rp !== null
                    ? ['cents' => $rp, 'from' => 'rp']
                    : (! $freezer && $board !== null ? ['cents' => $board, 'from' => 'board'] : ['cents' => null, 'from' => null]);
            } else {
                $channelPrices[$code] = $board !== null ? ['cents' => $board, 'from' => 'board'] : ['cents' => null, 'from' => null];
            }
        }

        return [
            'mapping_id' => (int) $mapping->id,
            'mapping_name' => (string) $mapping->name,
            'is_smart' => (bool) $mapping->is_smart || $freezer,
            'basket_layout' => $mapping->basket_layout_json ?: [],
            'items' => $items->map(fn (ProductMappingItem $item) => [
                'id' => $item->id,
                'channel_code' => (string) $item->channel_code,
                'sequence' => $item->sequence,
                'product_id' => $item->product_id,
                'product' => $item->product ? [
                    'id' => $item->product->id,
                    'code' => $item->product->code,
                    'name' => $item->product->name,
                    'is_active' => (bool) $item->product->is_active,
                    'thumbnail' => $item->product->thumbnail ? ['full_url' => $item->product->thumbnail->full_url] : null,
                ] : null,
            ])->values()->all(),
            'machine_label' => VendCode::label($vend->code_prefix, $vend->code),
            'price_source' => $source,
            'price_type' => $serverType,
            'price_label' => $serverType !== null ? (SellingPrice::TYPE_MAPPINGS[$serverType] ?? 'RP'.$serverType) : null,
            'channel_prices' => $channelPrices,
        ];
    }

    private function siteType(Vend $vend): ?int
    {
        if (! $vend->customer_id) {
            return null;
        }
        $type = DB::table('customers')->where('id', $vend->customer_id)->value('selling_price_type');

        return $type && isset(SellingPrice::TYPE_MAPPINGS[(int) $type]) ? (int) $type : null;
    }
}
