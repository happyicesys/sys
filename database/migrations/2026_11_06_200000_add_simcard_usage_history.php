<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SIM card summary (Brian, 2026-11-06, SIMCARD_SUMMARY_PLAN_2026-11-06.md).
 *
 * simcards.usage_* was one snapshot, overwritten every 10 min, so "used
 * yesterday", a daily graph and a surge could not be computed. From here on
 * simcards:sync-usage also keeps one row per SIM per day.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('simcard_usage_dailies', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('simcard_id');
            $table->date('date');
            // Used that day (sum of the rises seen by the 10-min sync).
            $table->decimal('delta_mb', 12, 2)->default(0);
            // The package's cumulative used / balance at the day's last sync.
            $table->decimal('used_mb', 12, 2)->nullable();
            $table->decimal('balance_mb', 12, 2)->nullable();
            $table->string('package_name')->nullable();
            $table->string('status')->nullable();
            // The machine the SIM sat in at the day's last sync.
            $table->unsignedBigInteger('vend_id')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['simcard_id', 'date']);
            $table->index('date');
        });

        Schema::table('simcards', function (Blueprint $table) {
            $table->decimal('usage_balance_mb', 12, 2)->nullable()->after('usage_used_mb');
            $table->string('usage_package_name')->nullable()->after('usage_balance_mb');
            // The telco's package order: a new one means a renewal, so the used
            // count restarting is not read as a negative day.
            $table->string('usage_order_id')->nullable()->after('usage_package_name');
            // The last sync at which used MB went up — the API gives no
            // last-connection time, so this is the nearest fact we have.
            $table->timestamp('usage_last_used_at')->nullable()->after('usage_order_id');
        });

        Schema::table('telcos', function (Blueprint $table) {
            // Data per SIM per package period, in MB. The balance for a package
            // whose API sends none (VoicePing Singtel), and the size a SIM's
            // real package is checked against.
            $table->unsignedInteger('quota_mb')->nullable()->after('usage_endpoint');
        });

        // The three VoicePing packages on sys (2026-11-06). No-op elsewhere.
        foreach (['VP-Starhub 500MB' => 500, 'VP-Starhub 6GB/y' => 6144, 'VP-Singtel 800MB' => 800] as $name => $mb) {
            DB::table('telcos')->where('name', $name)->where('usage_provider', 'voiceping')
                ->whereNull('quota_mb')->update(['quota_mb' => $mb]);
        }
    }

    public function down(): void
    {
        Schema::table('telcos', function (Blueprint $table) {
            $table->dropColumn('quota_mb');
        });
        Schema::table('simcards', function (Blueprint $table) {
            $table->dropColumn(['usage_balance_mb', 'usage_package_name', 'usage_order_id', 'usage_last_used_at']);
        });
        Schema::dropIfExists('simcard_usage_dailies');
    }
};
