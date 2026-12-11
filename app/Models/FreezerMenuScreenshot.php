<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The newest picture of one smart freezer's shop page, drawn off screen by the freezer (app 70+) after a mapping push
 * or a "Take again". One row per freezer, private on the default disk under `freezer-menu-screenshots/`. Written only by
 * FreezerMenuScreenshots.
 */
class FreezerMenuScreenshot extends Model
{
    protected $fillable = [
        'vend_id',
        'path',
        'mime',
        'bytes',
        'width',
        'height',
        'product_mapping_id',
        'requested_by',
        'captured_at',
    ];

    protected $casts = [
        'bytes' => 'integer',
        'width' => 'integer',
        'height' => 'integer',
        'captured_at' => 'datetime',
    ];

    public function requester()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
