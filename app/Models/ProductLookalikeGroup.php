<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Products whose packs a freezer camera cannot tell apart. Written only by App\Services\SmartFreezer\LookalikeGroups.
 */
class ProductLookalikeGroup extends Model
{
    protected $fillable = ['name', 'created_by'];

    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'lookalike_group_id');
    }
}
