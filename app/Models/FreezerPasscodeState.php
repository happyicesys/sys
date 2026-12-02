<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Which technician-pad code a smart freezer says it holds (written from its own check-in). */
class FreezerPasscodeState extends Model
{
    protected $fillable = ['vend_id', 'held_version', 'held_since', 'checked_at'];

    protected $casts = ['held_since' => 'datetime', 'checked_at' => 'datetime'];
}
