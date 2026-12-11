<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The newest picture of each smart freezer's shop page (Brian, 2026-12-11: "take a screenshot of the Smart Freezer
 * menu page whenever you have pushed the product mapping"). The freezer (app 70+) draws its shop page off screen and
 * uploads it; one row per freezer, replaced on every upload (FreezerMenuScreenshots is the only writer). The file is
 * private on the default disk and served only through the Setting/Edit route.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('freezer_menu_screenshots', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('vend_id')->unique();
            $table->string('path');
            $table->string('mime', 32);
            $table->unsignedInteger('bytes');
            $table->unsignedSmallInteger('width')->nullable();
            $table->unsignedSmallInteger('height')->nullable();
            // The mapping the freezer was on when it drew the page.
            $table->unsignedBigInteger('product_mapping_id')->nullable();
            // Who pressed "Take again"; null = asked by the system after a mapping push.
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->timestamp('captured_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('freezer_menu_screenshots');
    }
};
