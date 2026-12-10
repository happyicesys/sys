<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Brian 2026-12-10: the Cash Back code is 12 digits, MMddHHmm + the machine's 4-digit number, with no year — the same
 * code comes back a year later. One code per sale is now (vend_id, earned_at), already unique; `code` is only searched,
 * always within the last max_expiry_days. No codes existed when this ran (boards off).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_backs', function (Blueprint $table) {
            $table->dropUnique(['code']);
            $table->index('code');
        });
    }

    public function down(): void
    {
        Schema::table('cash_backs', function (Blueprint $table) {
            $table->dropIndex(['code']);
            $table->unique('code');
        });
    }
};
