<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Brian, 2026-12-04: a stop's "Total Qty" since the last refill is ITEMS sold (acc_total_count, recomputed),
 * and the number of sales moves here, shown as "Transactions" under it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ops_job_items', function (Blueprint $table) {
            $table->integer('acc_total_txn_count')->nullable()->after('acc_total_count');
        });
    }

    public function down(): void
    {
        Schema::table('ops_job_items', function (Blueprint $table) {
            $table->dropColumn('acc_total_txn_count');
        });
    }
};
