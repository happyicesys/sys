<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One technician-pad code an operator set for its smart freezers. Rows are never changed: a new code is a new row.
 * `code` is hidden as well as encrypted, so it reaches neither an API resource nor the user audit log by accident.
 */
class FreezerPasscode extends Model
{
    protected $fillable = ['operator_id', 'version', 'code', 'created_by', 'created_by_name'];

    protected $hidden = ['code'];

    protected $casts = ['code' => 'encrypted'];
}
