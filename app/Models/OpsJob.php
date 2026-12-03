<?php

namespace App\Models;

use App\Traits\GetUserTimezone;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class OpsJob extends Model
{
    use GetUserTimezone, HasFactory;

    const STATUS_PENDING = '1';

    const STATUS_PICKED = '2';

    const STATUS_DELIVERED = '3';

    const STATUS_VERIFIED = '4';

    const STATUS_FLAGGED = '98';

    const STATUS_CANCELLED = '99';

    const STATUS_MAPPINGS = [
        self::STATUS_PENDING => 'Pending',
        self::STATUS_PICKED => 'Picked',
        self::STATUS_DELIVERED => 'Stock In',
        self::STATUS_VERIFIED => 'Verified',
        self::STATUS_FLAGGED => 'Flagged',
        self::STATUS_CANCELLED => 'Cancelled',
    ];

    /**
     * What an item's status SAYS on screen (Brian, 2026-12-02). A Smart Freezer item whose driver stock-take is
     * confirmed reads "Stock Take" until Stock In; it is still STATUS_PICKED in the database, so every filter,
     * report, driver app and Undo rule that reads the code is unchanged.
     */
    public const DISPLAY_STOCK_TAKE = 'Stock Take';

    public static function itemStatusName($status, $stocktakeConfirmedAt = null): string
    {
        if ((string) $status === self::STATUS_PICKED && $stocktakeConfirmedAt !== null) {
            return self::DISPLAY_STOCK_TAKE;
        }

        return self::STATUS_MAPPINGS[(string) $status] ?? (string) $status;
    }

    /**
     * The number shown beside an item's status: 1 Pending, 2 Picked, 3 Stock In, 4 Verified (Brian, 2026-12-03: the
     * Stock Take status was merged into Stock In). An item that still has Stock Take (OpsJobItem::keepsStockTakeStatus:
     * a CityBox chiller, or a freezer item from before) keeps 3 Stock Take, 4 Stock In, 5 Verified. Flagged and
     * Cancelled are off the flow: null. ItemStatusSteps.vue shows the same numbers.
     */
    public static function itemStatusStep($status, $stocktakeConfirmedAt = null, bool $keepsStockTake = false): ?int
    {
        $shift = $keepsStockTake ? 1 : 0;

        return match ((string) $status) {
            self::STATUS_PENDING => 1,
            self::STATUS_PICKED => $keepsStockTake && $stocktakeConfirmedAt !== null ? 3 : 2,
            self::STATUS_DELIVERED => 3 + $shift,
            self::STATUS_VERIFIED => 4 + $shift,
            default => null,
        };
    }

    protected $fillable = [
        'code',
        'created_by',
        'date',
        'delivered_by',
        'operator_id',
        'picked_at',
        'picked_by',
        'remarks',
        'status',
        'stock_action_type',
        'updated_by',
    ];

    protected $casts = [
        'date' => 'datetime',
        'picked_at' => 'datetime',
    ];

    // relationships
    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function deliveredBy()
    {
        return $this->belongsTo(User::class, 'delivered_by');
    }

    public function operator()
    {
        return $this->belongsTo(Operator::class);
    }

    public function opsJobItems()
    {
        return $this->hasMany(OpsJobItem::class);
    }

    public function opsJobTasks()
    {
        return $this->hasMany(OpsJobTask::class);
    }

    public function serviceNotices()
    {
        return $this->hasMany(ServiceNotice::class);
    }

    public function stockChecks()
    {
        return $this->hasMany(StockCheck::class);
    }

    public function pickedBy()
    {
        return $this->belongsTo(User::class, 'picked_by');
    }

    public function updatedBy()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
