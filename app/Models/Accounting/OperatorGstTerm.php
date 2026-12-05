<?php

namespace App\Models\Accounting;

use App\Models\Operator;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * How one operator's sales go on our GST return, from `effective_from` until the next row of
 * the same operator. Rows are never edited: a change is a new row, so a past quarter keeps the
 * rule it was worked with (App\Services\Reconciliation\GstTerms is the only reader).
 */
class OperatorGstTerm extends Model
{
    public const STANDARD = 'standard';

    public const ZERO_RATED = 'zero_rated';

    public const EXEMPT = 'exempt';

    /** The operator is the seller and we only collect for them (agent): not our supply. */
    public const NOT_OUR_SALE = 'not_our_sale';

    /** Waiting for the accountant: the quarter cannot be called ready while one sells. */
    public const UNDECIDED = 'undecided';

    public const TREATMENTS = [self::STANDARD, self::ZERO_RATED, self::EXEMPT, self::NOT_OUR_SALE, self::UNDECIDED];

    protected $fillable = ['operator_id', 'effective_from', 'treatment', 'rate_bps', 'note', 'created_by'];

    protected $casts = [
        'effective_from' => 'date:Y-m-d',
        'rate_bps' => 'integer',
    ];

    public function operator()
    {
        return $this->belongsTo(Operator::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
