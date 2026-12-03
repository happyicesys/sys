<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One modelling application of a product to Zijia's AI (Smart Freezer AI Training on Product →
 * Edit; ZijiaSkuApplicationService owns every write).
 *
 *   draft ──submit──▶ submitted ──their callback──▶ approved | rejected
 *     │                  (refused) ──▶ failed
 *     └── no answer: stays a draft with last_error set, sent again under the same number
 *
 * A rejected or failed application is never edited: a new draft copies it, so the log of what
 * was sent and answered stays intact.
 */
class ZijiaSkuApplication extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_FAILED = 'failed';

    /** `last_error` from the press of Submit until an answer, or the lack of one, is recorded. */
    public const SENDING = 'The send was not finished, so no answer was recorded.';

    /** Longer than a send can take (SubmitZijiaSkuApplication): past it the worker died, so it is a "no answer". */
    public const SENDING_MINUTES = 10;

    /**
     * `last_error` after a send they did not answer: their gateway gives up at 60 s while they go on copying our photos,
     * and the product shows in their library minutes later. Sending again meanwhile could make a second one there.
     */
    public const PROCESSING = 'No answer yet: the service provider is processing it.';

    /** When CheckZijiaSkuReceipt looks in their library; not there = it may be sent again. */
    public const RECEIPT_CHECK_MINUTES = 10;

    /** The check never came, or their library never answered: it may be sent again anyway. */
    public const PROCESSING_MINUTES = 15;

    /** Made in mark1 (Product → Edit) or mirrored from a product approved in Zijia's vms4 portal. */
    public const SOURCE_MARK1 = 'mark1';

    public const SOURCE_VMS4 = 'vms4';

    protected $fillable = [
        'product_id', 'application_no', 'status', 'sku_name', 'brand_name', 'spec', 'category', 'package_type',
        'product_code', 'package_image_url', 'model_pics', 'attach', 'callback_url', 'zijia_sku_id', 'sys_sku_id',
        'decision_msg', 'submitted_by', 'submitted_at', 'decided_at', 'last_error',
        'source', 'library_entry', 'library_updated_at',
    ];

    protected $casts = [
        'model_pics' => 'array',
        'category' => 'integer',
        'package_type' => 'integer',
        'submitted_at' => 'datetime',
        'decided_at' => 'datetime',
        'library_entry' => 'array',
        'library_updated_at' => 'datetime',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withoutGlobalScopes();
    }

    public function events(): HasMany
    {
        return $this->hasMany(ZijiaSkuApplicationEvent::class)->orderByDesc('id');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /**
     * Barcodes of our applications Zijia has not approved: sent and undecided, or rejected. Their library
     * lists such a product from the moment they receive it (`status` 0, like every recent entry, approved
     * ones included), so being listed is not an approval and nothing links it on its own. The newest one
     * sent under a code decides; an unsent draft, and one they refused at submit, say nothing about it.
     *
     * @return list<string>
     */
    public static function unapprovedCodes(): array
    {
        return self::query()->where('source', self::SOURCE_MARK1)
            ->whereNotNull('product_code')->where('product_code', '!=', '')
            ->where(fn ($q) => $q->whereIn('status', [self::STATUS_SUBMITTED, self::STATUS_APPROVED, self::STATUS_REJECTED])
                ->orWhere(fn ($q) => $q->where('status', self::STATUS_DRAFT)->whereNotNull('submitted_at')))
            ->orderBy('id')->get(['product_code', 'status'])
            ->keyBy(fn (self $a) => trim((string) $a->product_code)) // the newest wins
            ->reject(fn (self $a) => $a->status === self::STATUS_APPROVED)
            ->keys()->map(fn ($code) => (string) $code)->values()->all();
    }

    /** Sent, and neither an answer nor a reason came back: sent again as it is, under the same number. */
    public function isUnanswered(): bool
    {
        return $this->status === self::STATUS_DRAFT && $this->submitted_at !== null && filled($this->last_error) && ! $this->isPending();
    }

    /** Queued or with Zijia right now. */
    public function isSending(): bool
    {
        return $this->status === self::STATUS_DRAFT && $this->last_error === self::SENDING
            && $this->submitted_at?->gt(now()->subMinutes(self::SENDING_MINUTES)) === true;
    }

    /** Sent, not answered, and not yet known to be missing from their library. */
    public function isProcessing(): bool
    {
        return $this->status === self::STATUS_DRAFT && $this->last_error === self::PROCESSING
            && $this->submitted_at?->gt(now()->subMinutes(self::PROCESSING_MINUTES)) === true;
    }

    /** With Zijia one way or the other: neither edited nor sent again. */
    public function isPending(): bool
    {
        return $this->isSending() || $this->isProcessing();
    }

    /** What a person is shown (Brian, 2026-12-03): the status, with an unanswered send told apart from a draft. */
    public function state(): string
    {
        return match (true) {
            $this->isSending() => 'sending',
            $this->isProcessing() => 'processing',
            $this->isUnanswered() => 'no_answer',
            default => $this->status,
        };
    }

    public function isEditable(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }
}
