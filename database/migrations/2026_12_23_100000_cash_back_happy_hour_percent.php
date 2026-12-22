<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cash Back on Happy Hour items (Brian, 2026-12-23): their own, smaller percent, the same at level 1 and level 2.
 * NULL = Happy Hour items earn nothing (the rule since 2026-12-12). Schema only, ahead of the code (deploy-gap rule).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_back_campaigns', function (Blueprint $table) {
            $table->unsignedTinyInteger('happy_hour_percent')->nullable()->after('fixed_cents_2');
        });
    }

    public function down(): void
    {
        Schema::table('cash_back_campaigns', function (Blueprint $table) {
            $table->dropColumn('happy_hour_percent');
        });
    }
};
