<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cash Back (Brian, 2026-12-08, CASH_BACK_PLAN_2026-12-08.md): after a paid QR or card touchscreen order the board
 * shows a code (machine code + the sale time, yyMMddHHmmss) worth a percent of what was paid, or a fixed amount, off a
 * later order. Settings per operator in `cash_back_campaigns`; one row per code earned in `cash_backs`. No phone
 * number is kept, so nothing to purge.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_back_campaigns', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('operator_id')->unique();
            // Customers earn Cash Back. Off = no new codes; codes already earned still work while redeem is on.
            $table->boolean('is_active')->default(false);
            $table->boolean('is_redeem_enabled')->default(true);
            $table->string('reward_type', 8)->default('percent'); // percent | fixed
            $table->unsignedTinyInteger('percent')->default(8);
            $table->unsignedInteger('fixed_cents')->default(100);
            $table->unsignedInteger('max_cents')->nullable();      // cap on a percent reward; NULL = none
            $table->unsignedInteger('min_spend_cents')->nullable(); // an order must have paid this much; NULL = any
            $table->unsignedSmallInteger('expiry_days')->default(5);
            $table->unsignedSmallInteger('wait_minutes')->default(10);
            $table->json('excluded_vend_ids')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('cash_backs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('operator_id')->index();
            $table->unsignedBigInteger('cash_back_campaign_id')->nullable();
            $table->unsignedBigInteger('vend_id');
            $table->string('order_id', 64);
            $table->unsignedBigInteger('vend_transaction_id')->nullable();
            // The code the board showed: machine code digits + yyMMddHHmmss. It carries the year, so it never repeats.
            $table->string('code', 24)->unique();
            $table->unsignedInteger('amount_cents');   // what the customer was given
            $table->unsignedInteger('balance_cents');  // what is left to spend (a failed dispense gives some back)
            $table->unsignedInteger('paid_cents');     // what the earning order paid
            $table->string('pay_rail', 8);             // qr | card
            $table->dateTime('earned_at');             // the sale time inside the code, in the app's timezone
            $table->dateTime('usable_from');
            $table->dateTime('expires_at')->index();
            $table->string('status', 16)->default('active')->index(); // active | reserved | redeemed | voided
            $table->unsignedBigInteger('reserved_vend_id')->nullable();
            $table->string('reserved_token', 40)->nullable();
            $table->dateTime('reserved_until')->nullable();
            $table->dateTime('redeemed_at')->nullable();
            $table->unsignedBigInteger('redeemed_vend_id')->nullable();
            $table->string('redeemed_order_id', 64)->nullable();
            $table->unsignedBigInteger('redeemed_vend_transaction_id')->nullable();
            $table->unsignedInteger('used_cents')->default(0);      // taken off orders, all uses together
            $table->unsignedInteger('forfeited_cents')->default(0); // left unused on a cheaper cart
            // A failed dispense gave the Cash Back back (Brian 2026-12-08: "like they haven't spent it").
            $table->string('last_failed_order_id', 64)->nullable();
            $table->dateTime('restored_at')->nullable();
            $table->dateTime('voided_at')->nullable();
            $table->unsignedBigInteger('voided_by')->nullable();
            $table->string('void_reason')->nullable();
            $table->timestamps();

            $table->unique(['vend_id', 'order_id']);
            $table->unique(['vend_id', 'earned_at']);
            $table->index(['operator_id', 'earned_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_backs');
        Schema::dropIfExists('cash_back_campaigns');
    }
};
