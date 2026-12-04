<?php

namespace App\Models;

use App\Traits\GetUserTimezone;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class OpsJobItem extends Model
{
    use GetUserTimezone, HasFactory;

    /**
     * Stock actions that need no warehouse picking: the goods either leave the
     * machine (return_stock → coldroom credit; melted_stock → thrown away) or
     * are counted in place (onsite_adjustment). Confirming one auto-zeroes
     * picked_qty and jumps straight to Picked, and it stays undoable/deletable
     * in that state. ONE definition — the controller's gates follow it, and
     * EditItem.vue mirrors it as AUTO_PICK_STOCK_ACTIONS. Add the next such
     * action here (and there), not at the call sites.
     */
    public const AUTO_PICK_STOCK_ACTIONS = ['return_stock', 'onsite_adjustment', 'melted_stock'];

    /**
     * `stock_in_flow` of a Smart Freezer item created since 2026-12-03: whole baskets are ticked, the count is keyed
     * beside Stock In and both save together (App\Services\Freezer\OnePageStockIn). Null = the steps as before.
     */
    public const FLOW_ONE_PAGE = 'one_page';

    public function usesOnePageStockIn(): bool
    {
        return $this->stock_in_flow === self::FLOW_ONE_PAGE;
    }

    /** The flow a new item for this machine starts with. */
    public static function stockInFlowFor(?Vend $vend): ?string
    {
        return $vend?->isSmartFreezer() ? self::FLOW_ONE_PAGE : null;
    }

    /**
     * Whether "Stock Take" is one of this item's shown statuses (Brian, 2026-12-03: merged into Stock In). It stays on
     * a CityBox chiller, and on a freezer item created before the merge.
     */
    public function keepsStockTakeStatus(): bool
    {
        return $this->vend !== null && $this->vend->isSkuStocked() && ! $this->usesOnePageStockIn();
    }

    public function isAutoPickAction(): bool
    {
        return in_array($this->stock_action_type, self::AUTO_PICK_STOCK_ACTIONS, true);
    }

    protected $fillable = [
        'acc_total_amount',
        'acc_total_cash_amount',
        'acc_total_cashless_amount',
        'acc_total_count',
        'acc_total_txn_count',
        'acc_total_promo_amount',
        'cancelled_at',
        'cancelled_by',
        'cash_amount',
        'cashless_amount',
        'channels_json',
        'cms_transaction_at',
        'cms_transaction_by',
        'cms_transaction_id',
        'completed_at',
        'completed_by',
        'created_by',
        'customer_id',
        'flagged_at',
        'flagged_by',
        'frozen_at',
        'frozen_snapshot',
        'is_cash_collected',
        'is_ignore_limit',
        'is_inventory_adjusted',
        'notes',
        'ops_job_id',
        'previous_ops_job_item_id',
        'refillable_amount',
        'refillable_count',
        'remarks',
        'citybox_msg_id',
        'citybox_submit_status',
        'citybox_submitted_at',
        'citybox_submit_attempts',
        'citybox_submit_error',
        'remarks_updated_at',
        'remarks_updated_by',
        'sequence',
        'status',
        // temporary
        'temp_cash_amount_from_vmc',
        'picked_at',
        'picked_by',
        'stock_action_type',
        'undo_completed_at',
        'undo_completed_by',
        'undo_flagged_at',
        'undo_flagged_by',
        'undo_picked_at',
        'undo_picked_by',
        'undo_verified_at',
        'undo_verified_by',
        'updated_by',
        'vend_id',
        'vend_channel_record_id',
        'verified_at',
        'verified_by',
        // Smart Freezer Driver tasks (FreezerStockTake is the only writer).
        'stocktake_confirmed_at',
        'stocktake_confirmed_by',
        // Set once, when the item is created (stockInFlowFor).
        'stock_in_flow',
    ];

    protected $casts = [
        'stocktake_confirmed_at' => 'datetime',
        'completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'cms_transaction_at' => 'datetime',
        'flagged_at' => 'datetime',
        'frozen_at' => 'datetime',
        'frozen_snapshot' => 'array',
        'is_ignore_limit' => 'boolean',
        'is_inventory_adjusted' => 'boolean',
        'picked_at' => 'datetime',
        'remarks_updated_at' => 'datetime',
        'verified_at' => 'datetime',
        'undo_completed_at' => 'datetime',
        'undo_flagged_at' => 'datetime',
        'undo_picked_at' => 'datetime',
        'undo_verified_at' => 'datetime',
    ];

    // accessor and mutators
    // cash amount set x 100, get / 100
    public function cashAmount(): Attribute
    {
        return Attribute::make(
            // get: fn ($value) => $value != null ? $value / 100 : null,
            // set: fn ($value) => $value != null ? $value * 100 : null,
            get: fn ($value) => $value / 100,
            set: fn ($value) => $value * 100,
        );
    }

    // cashless amount set x 100, get / 100
    public function cashlessAmount(): Attribute
    {
        return Attribute::make(
            get: fn ($value) => $value / 100,
            set: fn ($value) => $value * 100,
        );
    }

    public function tempCashAmountFromVmc(): Attribute
    {
        return Attribute::make(
            get: fn ($value) => $value / 100,
            set: fn ($value) => $value * 100,
        );
    }

    // relationships
    public function attachments()
    {
        return $this->morphMany(Attachment::class, 'modelable')->oldest();
    }

    /**
     * Before/after restock photos of a CityBox chiller stop (2026-10-13), kept as attachments in
     * these `attachments.type` slots; the generic item upload writes type NULL. RestockPhotoService
     * is their only writer.
     */
    public const PHOTO_RESTOCK_BEFORE = 11;

    public const PHOTO_RESTOCK_AFTER = 12;

    public const RESTOCK_PHOTO_TYPES = [self::PHOTO_RESTOCK_BEFORE, self::PHOTO_RESTOCK_AFTER];

    public function cmsTransactionBy()
    {
        return $this->belongsTo(User::class, 'cms_transaction_by');
    }

    public function completedBy()
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function opsJob()
    {
        return $this->belongsTo(OpsJob::class);
    }

    public function opsJobItemChannels()
    {
        return $this->hasMany(OpsJobItemChannel::class);
    }

    public function pickedBy()
    {
        return $this->belongsTo(User::class, 'picked_by');
    }

    public function previousOpsJobItem()
    {
        return $this->belongsTo(OpsJobItem::class, 'previous_ops_job_item_id');
    }

    public function remarksUpdatedBy()
    {
        return $this->belongsTo(User::class, 'remarks_updated_by');
    }

    public function statusBy()
    {
        return $this->belongsTo(User::class, 'status_by');
    }

    public function undoCompletedBy()
    {
        return $this->belongsTo(User::class, 'undo_completed_by');
    }

    public function undoFlaggedBy()
    {
        return $this->belongsTo(User::class, 'undo_flagged_by');
    }

    public function undoPickedBy()
    {
        return $this->belongsTo(User::class, 'undo_picked_by');
    }

    public function undoVerifiedBy()
    {
        return $this->belongsTo(User::class, 'undo_verified_by');
    }

    public function updatedBy()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function vend()
    {
        return $this->belongsTo(Vend::class, 'vend_id');
    }

    public function vendChannelRecord()
    {
        return $this->belongsTo(VendChannelRecord::class);
    }

    public function verifiedBy()
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function stocktakeConfirmedBy()
    {
        return $this->belongsTo(User::class, 'stocktake_confirmed_by');
    }

    public function stockLossRecords()
    {
        return $this->hasMany(StockLossRecord::class);
    }

    /* ----------------------------------------------------------------------
     |  Freeze ("snapshot 10 min after stock-in")
     | ----------------------------------------------------------------------
     |  Once a machine has been stocked-in (status >= STATUS_DELIVERED) for
     |  10 minutes, the ops:freeze-stock-in command captures its displayed
     |  figures into frozen_snapshot and stamps frozen_at. From then on the
     |  row renders the stored snapshot instead of re-deriving from live data.
     |  Undoing the stock-in (status drops below STATUS_DELIVERED) clears both
     |  columns and the row goes live again.
     */

    public function isFrozen(): bool
    {
        return $this->frozen_at !== null;
    }

    /**
     * Release a freeze (used when stock-in is undone). Persists immediately.
     */
    public function clearFreeze(): void
    {
        if ($this->frozen_at === null && $this->frozen_snapshot === null) {
            return;
        }

        static::whereKey($this->getKey())->update([
            'frozen_at' => null,
            'frozen_snapshot' => null,
        ]);

        $this->setAttribute('frozen_at', null);
        $this->setAttribute('frozen_snapshot', null);
    }

    /**
     * Tally/error state — PHP port of opsJobItemChannelErrorCheck() in Edit.vue.
     * Returns 0 = All tally, 1 = Not tally (fixed), 2 = Not tally (havent fixed).
     * Requires opsJobItemChannels to be loaded.
     */
    public function computeTallyStatus(): int
    {
        if ((int) $this->status < (int) OpsJob::STATUS_DELIVERED) {
            return 0;
        }

        $status = 0;
        foreach ($this->opsJobItemChannels as $channel) {
            if ($channel->virtual_is_error == 1 && $channel->is_error_settle == 0) {
                $status = 2;
            } elseif ($channel->virtual_is_error == 1 && $channel->is_error_settle == 1 && $status < 2) {
                $status = 1;
            } elseif ($channel->virtual_is_error == 0 && $status < 1) {
                $status = 0;
            }
        }

        return $status;
    }

    /**
     * Coin float at freeze time — the machine's reported CoinCnt (raw, as the
     * frontend divides by the currency exponent itself). Null when unavailable.
     */
    public function coinFloatValue()
    {
        $params = $this->vend?->parameter_json;

        if (is_array($params) && isset($params['CoinCnt'])) {
            return $params['CoinCnt'];
        }

        return null;
    }

    /**
     * Resolved mapping labels shown for the item — current mapping name, the
     * upcoming mapping name, and the upcoming mapping's remarks text. These are
     * derived from the (live) vend mapping relations, which is why they must be
     * captured at freeze time. NOTE the two frontends resolve the upcoming
     * NAME and the upcoming REMARKS in opposite preference order, mirrored here:
     *   - name  (CustomerIndex): prefer productMapping.upcomingProductMapping
     *   - remarks (Edit.vue):     prefer vend.upcomingProductMapping
     */
    public function resolveMappingSnapshot(): array
    {
        $vend = $this->vend;

        if (! $vend) {
            return [
                'mapping_current_name' => null,
                'mapping_upcoming_via_current' => null,
                'mapping_upcoming_direct' => null,
                'mapping_remarks' => null,
            ];
        }

        // Gate by the declared start date: before it, the upcoming mapping has
        // not taken effect, so we freeze it as absent (no name / no remarks).
        // When no start date is declared the helper returns true (rule ignored).
        $currentMapping = $vend->productMapping;
        $upcomingEffective = ! $currentMapping || $currentMapping->isUpcomingMappingEffective();

        $viaCurrentUpcoming = $upcomingEffective ? $currentMapping?->upcomingProductMapping : null; // productMapping.upcomingProductMapping
        $directUpcoming = $upcomingEffective ? $vend->upcomingProductMapping : null;                 // vend.upcomingProductMapping

        // Store both upcoming-name sources raw so each view can apply its own
        // resolution order: the Edit tab prefers vend.upcomingProductMapping;
        // CustomerIndex prefers productMapping.upcomingProductMapping (N/A-filtered).
        $remarksSource = $directUpcoming ?: $viaCurrentUpcoming;

        return [
            'mapping_current_name' => $vend->productMapping?->name,
            'mapping_upcoming_via_current' => $viaCurrentUpcoming?->name,
            'mapping_upcoming_direct' => $directUpcoming?->name,
            'mapping_remarks' => $remarksSource?->remarks,
        ];
    }

    /**
     * Build the snapshot of the fields we deliberately freeze 10 min after
     * stock-in: the channel-error/tally verdict, coin float, the stock action
     * badge, and the product-mapping labels (current/upcoming/remarks).
     *
     * Cash, amounts and counts are intentionally NOT frozen — they follow the
     * original live behaviour. Requires opsJobItemChannels + vend (with mapping
     * relations) eager-loaded; lazy-loads them otherwise.
     */
    /**
     * Whether this item is currently waiting to be frozen — the single source of
     * truth shared by the freeze observer, the freeze command and the reconcile
     * sweep. Mirrors the original scan filter: delivered-or-later, not cancelled,
     * stocked-in (completed_at set) and not yet frozen. The 10-minute delay is
     * applied separately via eligible_at (completed_at + 10 min).
     */
    public function isFreezeEligible(): bool
    {
        $status = (int) $this->status;

        return $status >= (int) OpsJob::STATUS_DELIVERED
            && $status !== (int) OpsJob::STATUS_CANCELLED
            && $this->completed_at !== null
            && $this->frozen_at === null;
    }

    public function buildFreezeSnapshot(): array
    {
        if (! $this->relationLoaded('opsJobItemChannels')) {
            $this->load('opsJobItemChannels');
        }
        if (! $this->relationLoaded('vend')) {
            $this->load([
                'vend:id,parameter_json,vend_channel_error_logs_json,product_mapping_id,upcoming_product_mapping_id',
                'vend.productMapping:id,name,upcoming_product_mapping_id,upcoming_product_mapping_start_date',
                'vend.productMapping.upcomingProductMapping:id,name,remarks',
                'vend.upcomingProductMapping:id,name,remarks',
            ]);
        }

        $snapshot = [
            'stock_action_type' => $this->stock_action_type,
            'tally_status' => $this->computeTallyStatus(),
            'coin_float' => $this->coinFloatValue(),
            // Machine-reported channel error logs at the moment of freeze — these
            // are live telemetry that clears over time, so we keep the at-job copy.
            'channel_error_logs' => $this->vend?->vend_channel_error_logs_json ?? null,
            'frozen_schema_version' => 1,
        ];

        $snapshot += $this->resolveMappingSnapshot();

        return $snapshot;
    }
}
