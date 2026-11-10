<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What Grab shows for each store, and the changes we ask Grab to make (Brian, 2026-11-10).
 * Grab's API has no store listing, so the profile is read from the GrabMerchant portal
 * (import or seeder) or typed in; a change starts on Grab's Help Centre form and is
 * tracked here until Grab has made it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('grab_store_profiles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('delivery_platform_ref_number_id')->unique('grab_store_profiles_ref_unique');
            $table->string('name')->nullable();
            $table->string('address')->nullable();
            $table->string('postal_code', 16)->nullable();
            $table->text('pickup_instructions')->nullable();
            $table->json('delivery_hours')->nullable(); // lines as Grab shows them
            $table->unsignedInteger('open_minutes_per_week')->nullable(); // from delivery_hours
            $table->string('phone', 32)->nullable();
            $table->string('email')->nullable();
            $table->json('services')->nullable();
            $table->string('partner_merchant_id', 64)->nullable(); // Grab's External Store ID
            $table->string('source', 24); // merchant_portal | import | manual | change_request
            $table->timestamp('read_at')->nullable(); // when read from Grab
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('grab_store_change_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('delivery_platform_ref_number_id')->index('grab_store_change_requests_ref_index');
            $table->string('status', 16); // draft | sent | done | cancelled
            $table->json('changes'); // field => {from, to}
            $table->text('request_text');
            $table->string('crm_number', 64)->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->unsignedBigInteger('sent_by')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grab_store_change_requests');
        Schema::dropIfExists('grab_store_profiles');
    }
};
