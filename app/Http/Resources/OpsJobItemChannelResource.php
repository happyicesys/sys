<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OpsJobItemChannelResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'actual_before_qty' => $this->actual_before_qty,
            'actual_qty' => $this->actual_qty,
            'capacity' => $this->capacity,
            'error_settled_at' => $this->error_settled_at,
            'error_settled_at_formatted' => $this->error_settled_at ? $this->error_settled_at->format('ymd h:i a (D)') : null,
            'is_error_settle' => $this->is_error_settle,
            'is_manually_replaced' => $this->is_manually_replaced,
            'is_upcoming_product' => $this->is_upcoming_product,
            'replaces_ops_job_item_channel_id' => $this->replaces_ops_job_item_channel_id,
            'ops_job_id' => $this->ops_job_id,
            'amount' => $this->amount,
            'ops_job_item_id' => $this->ops_job_item_id,
            'picked_before_qty' => $this->picked_before_qty,
            'picked_qty' => $this->picked_qty,
            'product_id' => $this->product_id,
            'product' => ProductResource::make($this->whenLoaded('product')),
            'qty' => $this->qty,
            'saved_picked_qty' => $this->saved_picked_qty,
            'vendChannel' => VendChannelResource::make($this->whenLoaded('vendChannel')),
            'vend_channel_id' => $this->vend_channel_id,
            'vend_channel_code' => $this->vend_channel_code,
            // Position as people read it ("101A"); the int column cannot carry the suffix.
            'vend_channel_label' => $this->relationLoaded('vendChannel') && $this->vendChannel ? $this->vendChannel->label : (string) $this->vend_channel_code,
            'vend_code' => $this->vend_code,
            'vmc_before_qty' => $this->vmc_before_qty,
            'vmc_after_qty' => $this->vmc_after_qty,
            // Smart Freezer Driver tasks (FreezerStockTake). Count diff / total adjustment are derived.
            'task_stock_take' => (bool) $this->task_stock_take,
            'task_check_expired' => (bool) $this->task_check_expired,
            // Ticks the driver added on site once Picked (FreezerStockTake::setOnSite); the office's have none.
            'task_added_on_site' => $this->task_added_by !== null,
            'task_by_system' => $this->resource->isSystemTicked(),
            'stocktake_system_qty' => $this->stocktake_system_qty,
            'stocktake_counted_qty' => $this->stocktake_counted_qty,
            'stocktake_removed_qty' => $this->stocktake_removed_qty,
            'stocktake_count_diff' => $this->resource->stockTakeCountDiff(),
            'stocktake_total_adjustment' => $this->resource->stockTakeTotalAdjustment(),
            'virtual_is_error' => $this->virtual_is_error,
            // Blind SKU: suggested per-flavour To-Pick split (parent housings only).
            'blind_children' => $this->blind_children ?? null,
        ];
    }
}
