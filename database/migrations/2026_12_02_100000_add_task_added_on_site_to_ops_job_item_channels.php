<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Driver tasks added on site (Brian, 2026-12-02): once the item is Picked, the driver may add SKUs to the stock-take
 * or the expiry check. Who added a line's ticks, and when; NULL = the office's ticks (or none). Only a line added on
 * site may be taken off again on site (App\Services\Freezer\FreezerStockTake::setOnSite, the only writer).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ops_job_item_channels', function (Blueprint $table) {
            $table->unsignedBigInteger('task_added_by')->nullable();
            $table->dateTime('task_added_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ops_job_item_channels', function (Blueprint $table) {
            $table->dropColumn(['task_added_by', 'task_added_at']);
        });
    }
};
