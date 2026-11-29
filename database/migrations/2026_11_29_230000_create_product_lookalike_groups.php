<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Look-alike groups (Brian, 2026-11-29): products whose packs a freezer camera cannot tell apart (Zijia's modelling
 * team named Kit Kat / Pistachio Kunafa eclair, Citron Yuzu / White Chocolate Velvet). A group holds any number of
 * products, a product sits in at most one. The planogram editor warns when two members share a basket or sit in
 * neighbouring baskets. App\Services\SmartFreezer\LookalikeGroups is the only writer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_lookalike_groups', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::table('products', function (Blueprint $table) {
            $table->unsignedBigInteger('lookalike_group_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['lookalike_group_id']);
            $table->dropColumn('lookalike_group_id');
        });
        Schema::dropIfExists('product_lookalike_groups');
    }
};
