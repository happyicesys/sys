<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * GST & Reconciliation, phase 1 (Brian, 2026-12-05; BANK_RECONCILIATION_PLAN_2026-12-03.md).
 *
 * - operator_gst_terms: how an operator's sales go on our GST return, from a date. Never edited:
 *   a change is a new row with a later effective_from, so every past quarter keeps its rule.
 * - accounting_day_totals: sales and manual refunds paid per day, operator and payment method,
 *   rebuilt from vend_transactions / refund_tickets (never edited by a person), so a quarter
 *   opens without reading three months of sales.
 * - reconciliation_notes: a person's answer to something the page flagged (e.g. "28 Oct NETS
 *   file is complete"). The flags themselves are derived, so a later file clears them.
 * - card_settlement_reports.file_sha1: the uploaded file's fingerprint, so the same file is
 *   refused instead of stored twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operator_gst_terms', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('operator_id');
            $table->date('effective_from');
            // standard | zero_rated | exempt | not_our_sale | undecided
            $table->string('treatment', 20);
            $table->unsignedSmallInteger('rate_bps')->default(0); // 900 = 9%
            $table->string('note', 500)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique(['operator_id', 'effective_from']);
        });

        Schema::create('accounting_day_totals', function (Blueprint $table) {
            $table->id();
            $table->date('day');
            $table->unsignedBigInteger('operator_id');
            $table->string('kind', 16); // sale | manual_refund
            $table->string('rail', 16); // card | qr | cash | other | refund
            $table->unsignedBigInteger('payment_method_id')->nullable();
            $table->unsignedInteger('txn_count')->default(0);
            $table->bigInteger('gross_cents')->default(0);
            $table->dateTime('built_at');

            $table->index(['day', 'operator_id']);
        });

        Schema::create('reconciliation_notes', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 40);   // e.g. nets_day_complete
            $table->string('subject', 64); // e.g. 2026-10-28
            $table->string('note', 500)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['kind', 'subject']);
        });

        Schema::table('card_settlement_reports', function (Blueprint $table) {
            $table->char('file_sha1', 40)->nullable()->after('original_filename');
            $table->index('file_sha1');
        });
    }

    public function down(): void
    {
        Schema::table('card_settlement_reports', function (Blueprint $table) {
            $table->dropIndex(['file_sha1']);
            $table->dropColumn('file_sha1');
        });
        Schema::dropIfExists('reconciliation_notes');
        Schema::dropIfExists('accounting_day_totals');
        Schema::dropIfExists('operator_gst_terms');
    }
};
