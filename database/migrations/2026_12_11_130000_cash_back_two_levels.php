<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cash Back in two levels (Brian, 2026-12-11: "we give more to those who use it earlier"): the existing reward and
 * days are level 1; level 2 is a smaller reward for a longer time (`expiry_days_2` > `expiry_days`; 0 = no level 2,
 * as before). A code keeps both amounts and the end of level 1; `reserved_cents` is what a hold was given, so a TRADE
 * that lands after level 1 ended still settles at the amount the customer was shown.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_back_campaigns', function (Blueprint $table) {
            $table->unsignedTinyInteger('percent_2')->nullable()->after('fixed_cents');
            $table->unsignedInteger('fixed_cents_2')->nullable()->after('percent_2');
            $table->unsignedSmallInteger('expiry_days_2')->default(0)->after('expiry_days');
        });

        Schema::table('cash_backs', function (Blueprint $table) {
            $table->unsignedInteger('amount2_cents')->nullable()->after('balance_cents');
            $table->unsignedInteger('balance2_cents')->nullable()->after('amount2_cents');
            $table->dateTime('tier1_until')->nullable()->after('usable_from');
            $table->unsignedInteger('reserved_cents')->nullable()->after('reserved_until');
        });
    }

    public function down(): void
    {
        Schema::table('cash_backs', function (Blueprint $table) {
            $table->dropColumn(['amount2_cents', 'balance2_cents', 'tier1_until', 'reserved_cents']);
        });
        Schema::table('cash_back_campaigns', function (Blueprint $table) {
            $table->dropColumn(['percent_2', 'fixed_cents_2', 'expiry_days_2']);
        });
    }
};
