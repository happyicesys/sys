<?php

namespace App\Models\Accounting;

use Illuminate\Database\Eloquent\Model;

/** Written only by App\Services\Reconciliation\DayTotalsBuilder; never by a person. */
class AccountingDayTotal extends Model
{
    public const KIND_SALE = 'sale';

    public const KIND_MANUAL_REFUND = 'manual_refund';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'day' => 'date:Y-m-d',
        'built_at' => 'datetime',
        'txn_count' => 'integer',
        'gross_cents' => 'integer',
    ];
}
