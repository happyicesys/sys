<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Brian, 2026-12-23: Happy Hour items earn 5% at both levels, on every Cash Back settings row there is (SG only). It
 * takes effect machine by machine, with the first app that reads it (big board 335, freezer 72).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('cash_back_campaigns')->where('reward_type', 'percent')->whereNull('happy_hour_percent')
            ->update(['happy_hour_percent' => 5, 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('cash_back_campaigns')->update(['happy_hour_percent' => null]);
    }
};
