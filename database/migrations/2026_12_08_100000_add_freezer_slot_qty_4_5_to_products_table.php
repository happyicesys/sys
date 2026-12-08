<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pieces of this SKU per smart-freezer slot when its basket is split into 4 or 5 divisions
 * (Daniel, 2026-12-07): a narrower slot holds fewer. freezer_slot_qty stays the figure for a basket
 * of up to 3 divisions. Null = not measured, so the 3-division figure is used.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->unsignedSmallInteger('freezer_slot_qty_4')->nullable()->after('freezer_slot_qty');
            $table->unsignedSmallInteger('freezer_slot_qty_5')->nullable()->after('freezer_slot_qty_4');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['freezer_slot_qty_4', 'freezer_slot_qty_5']);
        });
    }
};
