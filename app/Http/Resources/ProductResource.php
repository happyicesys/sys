<?php

namespace App\Http\Resources;

use App\Services\Products\WelcomeSketch\ProductWelcomeSketchService;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array|\Illuminate\Contracts\Support\Arrayable|\JsonSerializable
     */
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'avg_seven_days_count' => isset($this->avg_seven_days_count) ? $this->avg_seven_days_count : null,
            // Yesterday's sold qty, shown under the 7-day average on both
            // Warehouse Qty pages (same measure, one day instead of a mean).
            'yesterday_sold_count' => isset($this->yesterday_sold_count) ? (int) $this->yesterday_sold_count : null,
            'code' => $this->code,
            // 'created_at' => $this->created_at,
            'name' => $this->name,
            'full_name' => $this->code.' - '.$this->name,
            'option_data' => [
                'id' => $this->id,
                'full_name' => $this->code.' - '.$this->name.' '.$this->desc,
            ],
            // Whether a freezer's AI can be asked about it (goodsList.sn); only where the query selected it.
            'has_barcode' => $this->when(array_key_exists('barcode', $this->resource->getAttributes()), fn () => filled($this->barcode)),
            'remarks' => $this->remarks,
            'remarks_updated_at' => $this->remarks_updated_at,
            'remarksUpdatedBy' => UserResource::make($this->whenLoaded('remarksUpdatedBy')),
            'desc' => $this->desc,
            'is_active' => $this->is_active ? true : false,
            'is_available' => $this->is_available ? true : false,
            'is_available_updated_at' => $this->is_available_updated_at ? $this->is_available_updated_at->format('ymd h:ia') : '',
            'isAvailableUpdatedBy' => UserResource::make($this->whenLoaded('isAvailableUpdatedBy')),
            'is_commission' => $this->is_commission ? true : false,
            'is_halal' => $this->is_halal ? true : false,
            'is_healthier_choice' => $this->is_healthier_choice ? true : false,
            'is_inventory' => $this->is_inventory ? true : false,
            'is_parent_sku' => $this->is_parent_sku ? true : false,
            'is_supermarket_fee' => $this->is_supermarket_fee ? true : false,
            // Blind SKU: convenience flags for badges on listings.
            'has_current_unit_cost' => $this->whenLoaded('latestUnitCost', fn () => $this->latestUnitCost !== null),
            'has_blind_children' => $this->whenLoaded('blindChildren', fn () => $this->blindChildren->isNotEmpty()),
            'blind_parent_codes' => $this->whenLoaded('blindParentLinks', function () {
                return $this->blindParentLinks
                    ->map(fn ($link) => $link->relationLoaded('parentProduct') && $link->parentProduct ? $link->parentProduct->code : null)
                    ->filter()
                    ->unique()
                    ->values();
            }),
            // Blind SKU: flavours bound under this product (parent SKUs only).
            'blindChildren' => $this->whenLoaded('blindChildren', function () {
                return $this->blindChildren->map(function ($child) {
                    return [
                        'id' => $child->id,
                        'child_product_id' => $child->child_product_id,
                        'weight_pct' => (int) $child->weight_pct,
                        'sort' => (int) $child->sort,
                        'is_active' => (bool) $child->is_active,
                        'child_product' => $child->relationLoaded('childProduct') && $child->childProduct ? [
                            'id' => $child->childProduct->id,
                            'code' => $child->childProduct->code,
                            'name' => $child->childProduct->name,
                            'thumbnail_url' => optional($child->childProduct->thumbnail)->full_url,
                        ] : null,
                    ];
                })->values();
            }),
            'category' => CategoryResource::make($this->whenLoaded('category')),
            'category_id' => $this->category_id,
            'categoryGroup' => CategoryGroupResource::make($this->whenLoaded('categoryGroup')),
            'category_group_id' => $this->category_group_id,
            'attachments' => AttachmentResource::collection($this->whenLoaded('attachments')),
            'isActive' => $this->is_active ? 'Yes' : 'No',
            'isInventory' => $this->is_inventory ? 'Yes' : 'No',
            'max_ops_job_pick_limit' => $this->max_ops_job_pick_limit,
            'measurement_count' => $this->measurement_count,
            'measurement_unit' => ['id' => $this->measurement_unit, 'name' => $this->measurement_unit],
            'measurement_value' => $this->measurement_value,
            // Smart-freezer par: pieces per basket division, null until someone measures it.
            'freezer_slot_qty' => $this->freezer_slot_qty,
            // The same for a basket of 4 or 5 slots (Daniel, 2026-12-07); null = the figure above.
            'freezer_slot_qty_4' => $this->freezer_slot_qty_4,
            'freezer_slot_qty_5' => $this->freezer_slot_qty_5,
            // Look-alike group (LookalikeGroups): packs a freezer camera cannot tell apart.
            'lookalike_group_id' => $this->lookalike_group_id,
            'chiller_slot_qty' => $this->chiller_slot_qty,
            'shelf_life_days' => $this->shelf_life_days,
            'net_available_qty_pcs_api' => isset($this->net_available_qty_pcs_api) ? $this->net_available_qty_pcs_api : null,
            'not_yet_sync_api_qty' => isset($this->not_yet_sync_api_qty) ? $this->not_yet_sync_api_qty : null,
            'nutri_grade' => $this->nutri_grade,
            'thumbnail' => AttachmentResource::make($this->whenLoaded('thumbnail')),
            // The live welcome-scene sketch (the album's chosen drawing), as the freezer menu serves it.
            'welcome_sketch_url' => $this->when($this->relationLoaded('welcomeSketch'), fn () => ProductWelcomeSketchService::menuUrl($this->welcomeSketch)),
            // Only the Products index sets it (ProductAiPhotos).
            'ai_photos' => $this->when(isset($this->ai_photos), fn () => $this->ai_photos),
            'latestUnitCost' => UnitCostResource::make($this->whenLoaded('latestUnitCost')),
            'limit_is_created_by_system' => isset($this->limit_is_created_by_system) ? $this->limit_is_created_by_system : null,
            'needed_qty' => isset($this->needed_qty) ? $this->needed_qty : null,
            'needed_value' => isset($this->needed_value) ? $this->needed_value / 100 : 0,
            // Warehouse Qty page: machine counts. "Available in # of VM" =
            // live machines carrying the SKU on an active channel (+ how many
            // still hold stock); "Needed by # of VM" = machines with a positive
            // To-Pick contribution on the planning date.
            'available_vend_count' => isset($this->available_vend_count) ? $this->available_vend_count : null,
            'available_vend_with_stock_count' => isset($this->available_vend_with_stock_count) ? $this->available_vend_with_stock_count : null,
            'available_vend_low_stock_count' => isset($this->available_vend_low_stock_count) ? $this->available_vend_low_stock_count : null,
            'needed_vend_count' => isset($this->needed_vend_count) ? $this->needed_vend_count : null,
            'unitCosts' => UnitCostResource::collection($this->whenLoaded('unitCosts')),
            'productLimits' => ProductLimitResource::collection($this->whenLoaded('productLimits')),
            'productUoms' => ProductUomResource::collection($this->whenLoaded('productUoms')),
            'total_movements_qty' => isset($this->total_movements_qty) ? $this->total_movements_qty : 0,
            'total_delivered_qty' => isset($this->total_delivered_qty) ? $this->total_delivered_qty : 0,
            'picked_qty_on_date' => isset($this->picked_qty_on_date) ? $this->picked_qty_on_date : 0,
            'picked_value_on_date' => isset($this->picked_value_on_date) ? $this->picked_value_on_date / 100 : 0,
            'calculated_warehouse_qty' => isset($this->calculated_warehouse_qty) ? $this->calculated_warehouse_qty : null,
            'qty_available_pcs_api' => isset($this->qty_available_pcs_api) ? $this->qty_available_pcs_api : null,
            // Latest stock-in, shown under Qty in Warehouse on both Warehouse Qty
            // tabs: CMS's last Stock In batch (date only) or the self-system
            // ledger's last incoming movement (datetime → ISO/UTC so the browser
            // shows the user's local date).
            'last_incoming_qty' => isset($this->last_incoming_qty) ? (int) $this->last_incoming_qty : null,
            'last_incoming_at' => $this->when(isset($this->last_incoming_at), fn () => strlen((string) $this->last_incoming_at) > 10
                ? \Carbon\Carbon::parse($this->last_incoming_at)->toJSON()
                : (string) $this->last_incoming_at, null),
            // The stock-in BEFORE that one — the pages show the last two, so a
            // planner sees the delivery rhythm, not just the newest drop.
            'prev_incoming_qty' => isset($this->prev_incoming_qty) ? (int) $this->prev_incoming_qty : null,
            'prev_incoming_at' => $this->when(isset($this->prev_incoming_at), fn () => strlen((string) $this->prev_incoming_at) > 10
                ? \Carbon\Carbon::parse($this->prev_incoming_at)->toJSON()
                : (string) $this->prev_incoming_at, null),
            'warehouse_qty_source' => $this->warehouse_qty_source ?: 'cms',
            // Ledger-source products (CityBox / no-CMS) carry their own warehouse
            // figure + units currently inside chillers; cms products keep the CMS
            // fields above and pay no extra query here.
            'ledger_warehouse_qty' => $this->when(($this->warehouse_qty_source ?? 'cms') === 'ledger', fn () => $this->warehouseQty()),
            'qty_in_chillers' => $this->when(($this->warehouse_qty_source ?? 'cms') === 'ledger', fn () => $this->qtyInChillers()),
            'operator' => OperatorResource::make($this->whenLoaded('operator')),
            'operator_id' => OperatorResource::make($this->whenLoaded('operator')),
            'sellingPrices' => SellingPriceResource::collection($this->whenLoaded('sellingPrices')),
            // CityBox-owned SKU (their catalog created it; code = their product id).
            // The edit page hides Selling Price(s) for these — a chiller's channel
            // amounts come from the CityBox API, so an RP tier here would be a
            // number nothing reads. Only present when the caller eager-loads the
            // relation, which keeps index listings free of an N+1.
            'is_citybox_owned' => $this->whenLoaded('cityboxProducts', fn () => $this->isCityboxOwned()),
            'tagBindings' => TagBindingResource::collection($this->whenLoaded('tagBindings')),
            'this_month_count' => $this->this_month_count,
            'this_month_revenue' => $this->this_month_revenue / 100,
            'this_month_gross_profit' => $this->this_month_gross_profit / 100,
            'this_month_gross_profit_margin' => $this->this_month_gross_profit_margin,
            'translated_names_json' => $this->translated_names_json,
            'last_month_count' => $this->last_month_count,
            'last_month_revenue' => $this->last_month_revenue / 100,
            'last_month_gross_profit' => $this->last_month_gross_profit / 100,
            'last_month_gross_profit_margin' => $this->last_month_gross_profit_margin,
            'last_two_month_count' => $this->last_two_month_count,
            'last_two_month_revenue' => $this->last_two_month_revenue / 100,
            'last_two_month_gross_profit' => $this->last_two_month_gross_profit / 100,
            'last_two_month_gross_profit_margin' => $this->last_two_month_gross_profit_margin,
            'vendTransactions' => VendTransactionResource::collection($this->whenLoaded('vendTransactions')),
        ];
    }
}
