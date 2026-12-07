<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A removed site's month that was locked early kept is_current_month = true after the month ended, so
 * Send to Site Settlement refused it ("No eligible rows to push"): SG Woodlands Dr 50 Blk 896B ($60) and
 * Micasa Condo, both Nov 2026 (2026-12-07). CustomerSummaryAggregator::clearStaleCurrentMonthFlags now
 * corrects this every night; this clears the rows already stuck at deploy instead of waiting for 01:00.
 * Only the flag changes: the locked figures stay as frozen.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('customer_period_summaries')
            ->where('year_month', '<', Carbon::today()->startOfMonth()->toDateString())
            ->where('is_current_month', true)
            ->update(['is_current_month' => false]);
    }

    public function down(): void
    {
        // A flag on an ended month is wrong either way; nothing to put back.
    }
};
