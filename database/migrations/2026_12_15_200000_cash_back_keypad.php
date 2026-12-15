<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cash Back on keypad and cash sales (Brian, 2026-12-15, apk/mark1-apk-wt-334/KEYPAD_CASH_BACK_PLAN_2026-12-15.md):
 * the big board (app 334+) shows a code on its screen after a keypad sale. Tracked apart from the touch screen
 * (`cash_backs.source`: touch | keypad; `pay_rail` takes 'cash' too, keypad only), switched on per settings row
 * (`is_keypad_earn`, off), with its own reward, settable: NULL = the same as the touch screen.
 * Schema only, ahead of the code (deploy-gap rule): nothing reads these columns yet.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_backs', function (Blueprint $table) {
            $table->string('source', 8)->default('touch')->after('pay_rail');
            $table->index(['source', 'earned_at']);
        });

        Schema::table('cash_back_campaigns', function (Blueprint $table) {
            $table->boolean('is_keypad_earn')->default(false)->after('is_redeem_enabled');
            $table->unsignedTinyInteger('keypad_percent')->nullable()->after('fixed_cents_2');
            $table->unsignedInteger('keypad_fixed_cents')->nullable()->after('keypad_percent');
            $table->unsignedTinyInteger('keypad_percent_2')->nullable()->after('keypad_fixed_cents');
            $table->unsignedInteger('keypad_fixed_cents_2')->nullable()->after('keypad_percent_2');
        });
    }

    public function down(): void
    {
        Schema::table('cash_back_campaigns', function (Blueprint $table) {
            $table->dropColumn(['is_keypad_earn', 'keypad_percent', 'keypad_fixed_cents', 'keypad_percent_2', 'keypad_fixed_cents_2']);
        });
        Schema::table('cash_backs', function (Blueprint $table) {
            $table->dropIndex(['source', 'earned_at']);
            $table->dropColumn('source');
        });
    }
};
