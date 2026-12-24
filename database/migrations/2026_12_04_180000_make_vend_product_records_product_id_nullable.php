<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A sale on a channel with no product mapped is a sale: it needs a row (product_id NULL) so the product table adds
 * up to vend_records. Every reader filters product_id with whereIn / =, so a NULL row shows only in "all products".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vend_product_records', function (Blueprint $table) {
            $table->unsignedBigInteger('product_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('vend_product_records')->whereNull('product_id')->delete();

        Schema::table('vend_product_records', function (Blueprint $table) {
            $table->unsignedBigInteger('product_id')->nullable(false)->change();
        });
    }
};
