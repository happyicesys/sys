<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which way a job item's stock-take and Stock In run (Brian, 2026-12-03). 'one_page' = a Smart Freezer item
 * created since: whole baskets are ticked, the count is keyed beside Stock In and both save together. NULL =
 * every other item (vending, CityBox) and every freezer item created before it, which keep the old steps.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ops_job_items', function (Blueprint $table) {
            $table->string('stock_in_flow', 20)->nullable()->after('stocktake_confirmed_by');
        });
    }

    public function down(): void
    {
        Schema::table('ops_job_items', function (Blueprint $table) {
            $table->dropColumn('stock_in_flow');
        });
    }
};
