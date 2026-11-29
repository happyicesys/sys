<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The barcode staff type in Zijia's portal (商品条形码) for a product, chosen in mark1 FIRST (Brian, 2026-11-29:
 * "barcode first in mark1"). It is NOT the product's barcode yet: any barcode on a product goes into the AI's
 * goodsList, and one Zijia's library does not list makes them reject the whole sale. The 30-minute
 * smart-freezer:zijia-barcode-sync copies it into products.barcode once their library lists it — the exact key,
 * names no longer matter. Unique: one planned code, one product.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'zijia_planned_barcode')) {
            Schema::table('products', function (Blueprint $table) {
                $table->string('zijia_planned_barcode', 64)->nullable()->unique();
                $table->timestamp('zijia_planned_barcode_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'zijia_planned_barcode')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropUnique(['zijia_planned_barcode']);
                $table->dropColumn(['zijia_planned_barcode', 'zijia_planned_barcode_at']);
            });
        }
    }
};
