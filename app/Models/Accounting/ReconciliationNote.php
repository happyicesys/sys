<?php

namespace App\Models\Accounting;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** A person's answer to something GST & Reconciliation flagged. The flags are derived; this is the answer. */
class ReconciliationNote extends Model
{
    /** "This NETS day's file is complete" — a low count that was real (subject = Y-m-d). */
    public const NETS_DAY_COMPLETE = 'nets_day_complete';

    protected $fillable = ['kind', 'subject', 'note', 'created_by'];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
