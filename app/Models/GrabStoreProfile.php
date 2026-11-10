<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * What Grab shows for one store (merchantID): name, address, pick-up note, hours, contact,
 * services. Grab's API has no store listing, so this is read from the GrabMerchant portal
 * or typed in. Written only by GrabStoreProfileService.
 */
class GrabStoreProfile extends Model
{
    const SOURCE_MERCHANT_PORTAL = 'merchant_portal';

    const SOURCE_IMPORT = 'import';

    const SOURCE_MANUAL = 'manual';

    const SOURCE_CHANGE_REQUEST = 'change_request';

    // Fields a person may type in or import, in the order the page shows them.
    const FIELDS = [
        'name',
        'address',
        'postal_code',
        'pickup_instructions',
        'delivery_hours',
        'phone',
        'email',
        'services',
        'partner_merchant_id',
    ];

    // Open less than this a week = Grab's "closed by hours" trick (one minute a week).
    const HOURS_CLOSED_BELOW_MINUTES = 60;

    protected $fillable = [
        'address',
        'delivery_hours',
        'delivery_platform_ref_number_id',
        'email',
        'name',
        'open_minutes_per_week',
        'partner_merchant_id',
        'phone',
        'pickup_instructions',
        'postal_code',
        'read_at',
        'services',
        'source',
        'updated_by',
    ];

    protected $casts = [
        'delivery_hours' => 'array',
        'services' => 'array',
        'read_at' => 'datetime',
    ];

    public function deliveryPlatformRefNumber()
    {
        return $this->belongsTo(DeliveryPlatformRefNumber::class);
    }

    public function updatedBy()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function hoursClosed(): bool
    {
        return $this->open_minutes_per_week !== null && $this->open_minutes_per_week < self::HOURS_CLOSED_BELOW_MINUTES;
    }
}
