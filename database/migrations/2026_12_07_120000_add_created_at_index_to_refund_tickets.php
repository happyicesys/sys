<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every page's Refund Requests sidebar badge counts tickets created since the viewer last opened the page
 * (NoteNotificationService::refundUnreadCount). With no index led by created_at that count read the whole
 * table: ~7.5 ms of each page on SG at 3,716 tickets (PERF_BASE_PAGE_COST_2026-12-07.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('refund_tickets', function (Blueprint $table) {
            $table->index('created_at', 'refund_tickets_created_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('refund_tickets', function (Blueprint $table) {
            $table->dropIndex('refund_tickets_created_at_index');
        });
    }
};
