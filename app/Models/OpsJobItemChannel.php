<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class OpsJobItemChannel extends Model
{
    use HasFactory;

    protected $fillable = [
        'actual_before_qty',
        'actual_qty',
        'amount',
        'capacity',
        'error_settled_at',
        'is_error_settle',
        'is_manually_replaced',
        'is_upcoming_product',
        'ops_job_id',
        'ops_job_item_id',
        'picked_before_qty',
        'picked_qty',
        'product_id',
        'qty',
        'replaces_ops_job_item_channel_id',
        'saved_picked_qty',
        // Smart Freezer Driver tasks (FreezerStockTake is the only writer).
        'task_stock_take',
        'task_check_expired',
        'stocktake_system_qty',
        'stocktake_counted_qty',
        'stocktake_removed_qty',
        'stocktake_applied_qty',
        'vend_channel_id',
        'vend_channel_code',
        'vend_code',
        'vmc_before_qty',
        'vmc_after_qty',
    ];

    protected $casts = [
        'error_settled_at' => 'datetime',
        'task_stock_take' => 'boolean',
        'task_check_expired' => 'boolean',
        'task_added_at' => 'datetime',
    ];

    /** Ticked for a Smart Freezer driver task (stock-take and/or expired / defect check). */
    public function hasDriverTask(): bool
    {
        return (bool) $this->task_stock_take || (bool) $this->task_check_expired;
    }

    /** The tick is the system's own (FreezerRowRotation::tickDueRow), not the office's or the driver's. */
    public function isSystemTicked(): bool
    {
        return $this->hasDriverTask() && $this->task_added_by === null && $this->task_added_at !== null;
    }

    /** Counted − system qty; null when the SKU was not ticked for stock-take or not confirmed. */
    public function stockTakeCountDiff(): ?int
    {
        if ($this->stocktake_counted_qty === null || $this->stocktake_system_qty === null) {
            return null;
        }

        return (int) $this->stocktake_counted_qty - (int) $this->stocktake_system_qty;
    }

    /** Count diff − removed; null until the stock-take is confirmed for this SKU. */
    public function stockTakeTotalAdjustment(): ?int
    {
        if ($this->stocktake_system_qty === null) {
            return null;
        }

        return (int) ($this->stockTakeCountDiff() ?? 0) - (int) ($this->stocktake_removed_qty ?? 0);
    }

    // relationships
    public function opsJob()
    {
        return $this->belongsTo(OpsJob::class);
    }

    public function opsJobItem()
    {
        return $this->belongsTo(OpsJobItem::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function vendChannel()
    {
        return $this->belongsTo(VendChannel::class);
    }

    // Blind SKU: per-flavour ledger when this channel's product is a parent housing.
    public function children()
    {
        return $this->hasMany(OpsJobItemChannelChild::class)->orderBy('sort');
    }
}
