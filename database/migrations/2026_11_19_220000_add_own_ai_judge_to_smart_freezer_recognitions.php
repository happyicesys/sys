<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Route A (Brian, 2026-11-19): our own AI on the office Macs may decide a session instead of Zijia's, per machine
 * (`FREEZER_AI_JUDGE_VENDS`). The row's `verdict` / `verdict_lines` stay THE deciding answer every reader uses (card
 * charge, stock, Adjust Qty, receipt, badges); these columns say whose it is and keep Zijia's own answer beside it.
 *
 *  - judged_by: NULL = Zijia (every row before this); 'own_ai' = our AI decides; 'zijia_fallback' = it was ours to
 *    decide but no Mac answered in time, so Zijia's answer decides.
 *  - own_ai_recognition_id: the Mac answer that decided it. judge_note: why a person must still check it.
 *  - zijia_verdict / zijia_verdict_lines: Zijia's answer on a row ours decides (shadow, or asked as the fallback).
 *
 * smart_freezer_own_ai_recognitions.signature_ok: the answer carried our HMAC (FREEZER_AI_RESULT_SECRET). The broker
 * login is the fleet's, so only a signed answer may move money.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('smart_freezer_recognitions', function (Blueprint $table) {
            $table->string('judged_by', 16)->nullable()->after('verdict_lines');
            $table->unsignedBigInteger('own_ai_recognition_id')->nullable()->after('judged_by');
            $table->string('judge_note', 255)->nullable()->after('own_ai_recognition_id');
            $table->timestamp('judged_at')->nullable()->after('judge_note');
            $table->string('zijia_verdict', 32)->nullable()->after('judged_at');
            $table->json('zijia_verdict_lines')->nullable()->after('zijia_verdict');
        });
        Schema::table('smart_freezer_own_ai_recognitions', function (Blueprint $table) {
            $table->boolean('signature_ok')->nullable()->after('auto_accept');
        });
    }

    public function down(): void
    {
        Schema::table('smart_freezer_recognitions', function (Blueprint $table) {
            $table->dropColumn(['judged_by', 'own_ai_recognition_id', 'judge_note', 'judged_at', 'zijia_verdict', 'zijia_verdict_lines']);
        });
        Schema::table('smart_freezer_own_ai_recognitions', function (Blueprint $table) {
            $table->dropColumn('signature_ok');
        });
    }
};
