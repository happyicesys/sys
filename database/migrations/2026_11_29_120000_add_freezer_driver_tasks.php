<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Smart Freezer job item: Driver tasks (Daniel's spec v8, 2026-11-28). The office ticks Stock-take and/or
 * Chk Expired/defect per SKU while Pending; on site the driver counts and removes before Stock In
 * (App\Services\Freezer\FreezerStockTake, the only writer of everything below).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ops_job_item_channels', function (Blueprint $table) {
            $table->boolean('task_stock_take')->default(false);
            $table->boolean('task_check_expired')->default(false);
            // The freezer's count when the stock-take was confirmed, the driver's count (NULL = not ticked
            // for stock-take), units removed as expired / defect (NULL = not ticked for the check), and what
            // the ledger actually moved (undo reverses exactly that).
            $table->integer('stocktake_system_qty')->nullable();
            $table->integer('stocktake_counted_qty')->nullable();
            $table->integer('stocktake_removed_qty')->nullable();
            $table->integer('stocktake_applied_qty')->nullable();
        });

        Schema::table('ops_job_items', function (Blueprint $table) {
            $table->dateTime('stocktake_confirmed_at')->nullable();
            $table->unsignedBigInteger('stocktake_confirmed_by')->nullable();
        });

        // One row per reason per SKU for a confirmed stock-take (R16). qty is signed: −2 = two units lost,
        // +1 = one more found than the system held. Reversed rows stay, marked, so an undo leaves a trail.
        Schema::create('stock_loss_records', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('ops_job_item_id');
            $table->unsignedBigInteger('ops_job_item_channel_id')->nullable();
            $table->unsignedBigInteger('vend_id');
            $table->unsignedBigInteger('vend_channel_id')->nullable();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->string('channel_label', 16)->nullable();
            $table->string('reason', 32);
            $table->integer('qty');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->dateTime('reversed_at')->nullable();
            $table->unsignedBigInteger('reversed_by')->nullable();
            $table->timestamps();

            $table->index('ops_job_item_id');
            $table->index(['vend_id', 'created_at']);
            $table->index(['product_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_loss_records');
        Schema::table('ops_job_items', function (Blueprint $table) {
            $table->dropColumn(['stocktake_confirmed_at', 'stocktake_confirmed_by']);
        });
        Schema::table('ops_job_item_channels', function (Blueprint $table) {
            $table->dropColumn(['task_stock_take', 'task_check_expired', 'stocktake_system_qty', 'stocktake_counted_qty',
                'stocktake_removed_qty', 'stocktake_applied_qty']);
        });
    }
};
