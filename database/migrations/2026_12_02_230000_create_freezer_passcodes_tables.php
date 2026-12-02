<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The 4-digit code of a smart freezer's technician pad, one per operator (Brian, 2026-12-02). Every code ever set is kept
 * (the newest row is the current one), because a freezer that was offline may still hold an older one; `version` names
 * a code across servers without naming the code. App\Services\Freezer\FreezerPasscodes is the only writer of both tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('freezer_passcodes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('operator_id')->index();
            $table->string('version', 26)->unique();
            $table->text('code'); // encrypted cast
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('created_by_name')->nullable();
            $table->timestamps();
        });

        Schema::create('freezer_passcode_states', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('vend_id')->unique();
            $table->string('held_version', 26)->nullable(); // null = the default passcode
            $table->dateTime('held_since')->nullable();
            $table->dateTime('checked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('freezer_passcode_states');
        Schema::dropIfExists('freezer_passcodes');
    }
};
