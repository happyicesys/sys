<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How an operator's machines take payment, set on Operator → Edit → Machine Payment Menu (Brian, 2026-12-15:
 * Enterprise Singapore's machines are HID card only, one item per purchase, "don't show any QR payment option").
 * Every default leaves today's behaviour exactly as it is.
 *
 * - `operators.is_machine_qr_off`: its machines are served an empty QR menu (app 323+ offers no QR) and no QR is
 *   created for the operator. Off by default.
 * - `operators.machine_hid_pay`: NULL = each machine's own Setting page tick decides (default, and always on an app
 *   below 334); 'on' / 'off' = ConnectVend decides on app 334+.
 * - `operators.machine_cart_limit`: NULL = the machine's own Setting page decides (default, and always below 334);
 *   0 = no limit; 1–10 = at most that many items per purchase, on app 334+.
 * - `vends.apk_cart_limit`: the limit the machine reports it applies (FEATUREAPKSETTING `cartLimit`, app 334+;
 *   0 = no limit, NULL = not reported).
 *
 * Its own push, ahead of the code that reads it: Forge serves new code before it migrates.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operators', function (Blueprint $table) {
            $table->boolean('is_machine_qr_off')->default(false)->after('payment_menu_variant');
            $table->string('machine_hid_pay', 8)->nullable()->after('is_machine_qr_off');
            $table->unsignedTinyInteger('machine_cart_limit')->nullable()->after('machine_hid_pay');
        });

        Schema::table('vends', function (Blueprint $table) {
            $table->unsignedTinyInteger('apk_cart_limit')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('vends', function (Blueprint $table) {
            $table->dropColumn('apk_cart_limit');
        });

        Schema::table('operators', function (Blueprint $table) {
            $table->dropColumn(['is_machine_qr_off', 'machine_hid_pay', 'machine_cart_limit']);
        });
    }
};
