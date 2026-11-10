<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One change we ask Grab to make to a store's details. Grab takes a new request only on its
 * Help Centre form, so ConnectVend writes the text, a person sends it there and records
 * Grab's CRM number, and Done copies the new values onto the store's profile.
 * Written only by GrabStoreProfileService.
 */
class GrabStoreChangeRequest extends Model
{
    const STATUS_DRAFT = 'draft';

    const STATUS_SENT = 'sent';

    const STATUS_DONE = 'done';

    const STATUS_CANCELLED = 'cancelled';

    const OPEN_STATUSES = [self::STATUS_DRAFT, self::STATUS_SENT];

    // What a request may change; the Help Centre form takes these.
    const FIELDS = ['name', 'address', 'postal_code', 'pickup_instructions'];

    protected $fillable = [
        'changes',
        'closed_at',
        'closed_by',
        'created_by',
        'crm_number',
        'delivery_platform_ref_number_id',
        'notes',
        'request_text',
        'sent_at',
        'sent_by',
        'status',
    ];

    protected $casts = [
        'changes' => 'array',
        'sent_at' => 'datetime',
        'closed_at' => 'datetime',
    ];

    public function deliveryPlatformRefNumber()
    {
        return $this->belongsTo(DeliveryPlatformRefNumber::class);
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function sentBy()
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    public function closedBy()
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }
}
