<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Stock that left a machine without a sale or a return to the warehouse: a confirmed stock-take on a Smart
 * Freezer job item (App\Services\Freezer\FreezerStockTake, the only writer). One row per reason per SKU;
 * `qty` is signed (−2 = lost, +1 = found). A reversed row (stock-take undone) keeps `reversed_at`.
 * No report reads it yet (Daniel's spec v8 R16).
 */
class StockLossRecord extends Model
{
    public const REASON_COUNT_DIFF = 'COUNT_DIFF';

    public const REASON_EXPIRED_DEFECT = 'EXPIRED_DEFECT';

    protected $fillable = [
        'ops_job_item_id', 'ops_job_item_channel_id', 'vend_id', 'vend_channel_id', 'product_id', 'channel_label',
        'reason', 'qty', 'user_id', 'reversed_at', 'reversed_by',
    ];

    protected $casts = [
        'qty' => 'integer',
        'reversed_at' => 'datetime',
    ];

    public function opsJobItem(): BelongsTo
    {
        return $this->belongsTo(OpsJobItem::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function vend(): BelongsTo
    {
        return $this->belongsTo(Vend::class);
    }

    public function scopeActive($query)
    {
        return $query->whereNull('reversed_at');
    }
}
