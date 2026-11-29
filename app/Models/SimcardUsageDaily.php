<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One SIM, one day: what it used that day (delta_mb) and where its package
 * stood at the day's last sync. Written only by SimcardUsageHistory, from
 * simcards:sync-usage (every 10 min).
 */
class SimcardUsageDaily extends Model
{
    protected $fillable = [
        'simcard_id',
        'date',
        'delta_mb',
        'used_mb',
        'balance_mb',
        'package_name',
        'status',
        'vend_id',
        'synced_at',
    ];

    protected $casts = [
        'date' => 'date:Y-m-d',
        'delta_mb' => 'float',
        'used_mb' => 'float',
        'balance_mb' => 'float',
        'synced_at' => 'datetime',
    ];

    public function simcard()
    {
        return $this->belongsTo(Simcard::class);
    }
}
