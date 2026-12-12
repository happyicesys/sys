<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Operators of the HIPL group left out of HIPL's Cash Back (Brian, 2026-12-12: "XO, HIESG, CB help exclude"). Their
 * machines neither give nor take a code; NULL / [] = every group operator, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_back_campaigns', function (Blueprint $table) {
            $table->json('excluded_operator_ids')->nullable()->after('excluded_vend_ids');
        });
    }

    public function down(): void
    {
        Schema::table('cash_back_campaigns', function (Blueprint $table) {
            $table->dropColumn('excluded_operator_ids');
        });
    }
};
