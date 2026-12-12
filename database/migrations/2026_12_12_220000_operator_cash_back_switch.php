<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cash Back is switched on per operator, on Operator → Edit (Brian, 2026-12-12: "control based on operator").
 * Off by default. Where Cash Back already runs (an active campaign: SG only), the operators Brian named start on:
 * HIPL, HIMD, UL-ST, MSW, HI-SCF. It replaces the HIPL campaign's left-out operator list.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operators', function (Blueprint $table) {
            $table->boolean('is_cash_back_enabled')->default(false);
        });

        if (DB::table('cash_back_campaigns')->where('is_active', true)->exists()) {
            DB::table('operators')->whereIn('code', ['HIPL', 'HIMD', 'UL-ST', 'MSW', 'HI-SCF'])->update(['is_cash_back_enabled' => true]);
        }

        Schema::table('cash_back_campaigns', function (Blueprint $table) {
            $table->dropColumn('excluded_operator_ids');
        });
    }

    public function down(): void
    {
        Schema::table('cash_back_campaigns', function (Blueprint $table) {
            $table->json('excluded_operator_ids')->nullable()->after('excluded_vend_ids');
        });
        Schema::table('operators', function (Blueprint $table) {
            $table->dropColumn('is_cash_back_enabled');
        });
    }
};
