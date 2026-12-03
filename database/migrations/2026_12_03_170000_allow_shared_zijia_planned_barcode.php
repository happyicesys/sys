<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A replicated product carries the original's Zijia product code, planned or approved (Brian, 2026-12-03). */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasIndex('products', 'products_zijia_planned_barcode_unique')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropUnique('products_zijia_planned_barcode_unique');
                $table->index('zijia_planned_barcode');
            });
        }
    }

    public function down(): void
    {
        // Codes may be shared by now; a unique index would refuse them.
    }
};
