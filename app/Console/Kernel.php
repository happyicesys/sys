<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     *
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        // $schedule->command('inspire')->hourly();
        $schedule->command('send:channel-error-logs-email')->cron('30 16 * * *');
        $schedule->command('send:vend-transaction-no-entry-email')->cron('15 16 * * *');
        $schedule->command('delete:vend-data')->dailyAt('01:30');
        $schedule->command('delete:vend-temp')->dailyAt('01:30');
        $schedule->command('delete:vend-log')->dailyAt('01:35');
        $schedule->command('delete:vend-coin-float-log')->dailyAt('01:40');
        $schedule->command('sync:vend-online-status')->everyMinute()->withoutOverlapping(5);
        // CityBox-Openapi (governs since 2026-08-14): status + live stock for
        // linked Smart Chiller vends. No-op until CITYBOX_OPENAPI_ENABLED and a
        // chiller carries a citybox_equipment_id (guards inside the command).
        // Fleet status (one box_list call) every minute; the per-device live
        // stock read only every citybox.stock_check_every_minutes (10) since
        // 2026-10-13 — chiller stock is OUR ledger now (orders + Stock In), and
        // their count only checks it (ChillerStockLedger).
        $schedule->command('citybox:openapi-poll')->everyMinute()->withoutOverlapping(5);
        // CityBox orders → sales + the chiller stock ledger (Brian, 2026-10-13).
        // Pulled, never pushed to us; a past day keeps changing (pay-later
        // capture up to 14 days late, refunds), so three windows. Each run is a
        // unique queued job; one call per day, unchanged orders cost nothing.
        $schedule->command('citybox:pull-orders')->everyMinute();
        $schedule->command('citybox:pull-orders --days=3')->hourlyAt(7);
        // Before the 02:00 dirty-day rollup rebuild picks up what this moved.
        $schedule->command('citybox:pull-orders --days=31')->dailyAt('01:20');
        // A chiller stop's "Transaction S$ (Qty)" is written when the driver completes it,
        // but its orders keep arriving afterwards (pay-later): recount after that pull.
        $schedule->command('ops-jobs:recompute-sales-window')->dailyAt('01:50')->withoutOverlapping();
        // Their price groups → citybox_price_groups + RP rows on CityBox-owned products.
        $schedule->command('citybox:sync-price-groups')->hourlyAt(17);
        // Remote-terminal card attempts (smart-freezer Payrallel rail): resolve what the
        // device stopped polling and void approvals no door will follow. A no-op
        // (one indexed query) while nothing is open.
        // withoutOverlapping(5): a killed run must not hold the money sweep off for the default 24 h.
        $schedule->command('card-payments:reconcile')->everyMinute()->withoutOverlapping(5);
        // Every bound T05's online / offline log (Brian, 2026-11-19): every 30 s, skipping a terminal the freezer
        // asked about in the last 25 s, so a working freezer costs no extra call. In the background, so a slow
        // Payrallel never delays the minute's other jobs. A sub-minute task keeps `schedule:run` alive for the
        // whole minute, so it is registered only where Payrallel is set up (SG) — LSH and IDN stay as they were.
        if (filled(config('payrallel.base_url'))) {
            $schedule->command('card-terminals:watch-status')->everyThirtySeconds()->withoutOverlapping(2)->runInBackground();
        }
        // Our own freezer AI's answers from the office Macs (MQTT): 55 s of listening each minute, so no daemon is needed;
        // it returns at once where the link is off (LSH, IDN). withoutOverlapping: one client id, one listener at a time.
        $schedule->command('freezer-ai:listen --seconds=55')->everyMinute()->withoutOverlapping(3)->runInBackground();
        // Hourly mirror of their SKU catalog (§5). Same enabled guard inside.
        $schedule->command('citybox:sync-products')->hourly();
        // Their enabled/disabled `status` every minute (Brian, 2026-09-05). It is
        // the only retirement signal they give — disabled SKUs keep appearing in
        // product_list forever — and ops want a disable acted on promptly. One
        // extra product_list call per minute, writes only on an actual change;
        // withoutOverlapping so a slow run cannot race the next one into
        // creating a second product for the same SKU.
        $schedule->command('citybox:sync-product-status')->everyMinute()->withoutOverlapping(10);
        // Poll-row retention (movements are never pruned) — §5b.2.
        $schedule->command('citybox:prune-polls')->dailyAt('01:50')->withoutOverlapping();
        // $schedule->command('scheduler:heartbeat')->everyFiveMinutes();
        $schedule->command('sync:totals-json')->dailyAt('00:10');
        $schedule->command('sync:product-unit-costs-timing')->dailyAt('00:05');
        $schedule->command('blind:recompute-costs')->dailyAt('00:20'); // after unit-cost timing settles
        $schedule->command('sync:product-vend-channels')->dailyAt('00:08');
        $schedule->command('export:vends-status')->monthly();
        // 00:01 — mark yesterday's gateway sales that never got a TRADE as code 99
        // (NA), BEFORE the builders below read yesterday. Moves no figure.
        $schedule->command('sales:mark-missing-trade --apply')->dailyAt('00:01')->withoutOverlapping();
        $schedule->command('store:previous-day-vend-records')->dailyAt('00:06'); // was daily() = 00:00; must follow the marker
        $schedule->command('grab:sync-all-menu')->daily();
        // Grab tokens last 7 days: renewed within a day of expiry, hourly at :48 (clear of the
        // :00 / :05 Grab runs). Nothing renewed them before, so quiet accounts lapsed.
        $schedule->command('grab:renew-tokens')->cron('48 * * * *')->withoutOverlapping(30);
        // Grab ends any pause after 24 h; re-pause stores mark1 holds paused (its
        // orders would be refused anyway). Off with GRAB_PAUSE_REASSERT=false.
        if (config('grab.pause_reassert')) {
            $schedule->command('delivery:sync-store-pause --apply --only-if-open')->everyTenMinutes()->withoutOverlapping(10);
        }
        // "Pause until …" on Grab Stores: reopen when the time is up.
        $schedule->command('grab:resume-due-pauses')->everyFiveMinutes()->withoutOverlapping(10);
        // Grab Errors: orders Grab has that never reached us (yesterday), and the 30-day keep.
        $schedule->command('grab:missed-orders')->dailyAt('03:30')->withoutOverlapping(60);
        $schedule->command('grab:prune-api-errors')->dailyAt('03:45')->withoutOverlapping(30);
        // Grab Promotions: what Grab has live per store. At :05, :15 … so it never shares a
        // minute with the pause re-assert's Grab calls.
        $schedule->command('grab:mirror-campaigns')->cron('5-55/10 * * * *')->withoutOverlapping(10);
        // Grab Menu Sync: every store's prices on Grab checked against its price rule, stuck asks moved on.
        // At :07, :17 … (clear of the :00 / :05 Grab runs); builds menus, asks Grab only where one differs.
        $schedule->command('grab:check-menu-sync')->cron('7-57/10 * * * *')->withoutOverlapping(15)->runInBackground();
        $schedule->command('grab:prune-menu-syncs')->dailyAt('03:50')->withoutOverlapping(30);
        if (config('grab.menu_records_keep_days')) {
            $schedule->command('grab:prune-menu-records --apply')->dailyAt('03:40')->withoutOverlapping(60);
        }
        $schedule->command('sync:all-cms-vend-code-vend-prefix')->dailyAt('02:00');
        $schedule->command('copy:product-limit-from-yesterday')->at('23:57');
        // End-of-day copy of each machine's cumulative data-usage counters
        // (vends.internet_data_*, from APK v303's VENDER "Data*" fields) into
        // vend_data_usage_snapshots. Windowed usage = diff of two rows.
        $schedule->command('vend:snapshot-data-usage')->dailyAt('23:55')->withoutOverlapping();
        // End-of-day safety net: auto-close any refund settlement the admin left
        // open (empty ones are voided). Idempotent — a no-op when none are open.
        $schedule->command('refund-settlements:auto-close')->dailyAt('23:58')->withoutOverlapping();
        $schedule->command('site-settlements:auto-close')->dailyAt('23:56')->withoutOverlapping();
        $schedule->command('refund:payment-gateway-every-ten-minutes')->everyTenMinutes()->withoutOverlapping(30);
        // withoutOverlapping(60): a run is up to 300 calls of 8 s, and a killed run must not stop the sweep for the default 24 h.
        $schedule->command('payment:reconcile-midtrans --apply')->everyTenMinutes()->withoutOverlapping(60)->runInBackground()
            ->when(fn () => (bool) config('payment.midtrans_reconcile.enabled'));
        // Live sim status from telco usage APIs (VoicePing today) for the
        // Simcard Index "Status" column. Data-driven: only telcos with a
        // usage_provider are polled, so instances with none mapped no-op —
        // no env gate needed. A 429 logs a warning and waits for the next run.
        $schedule->command('simcards:sync-usage')->everyTenMinutes()->withoutOverlapping(60);
        $schedule->command('sync:voucher-status-daily')->daily();
        // Next-visit vouchers: erase customer numbers once a voucher is long finished (PDPA).
        $schedule->command('prepaid-vouchers:prune-phones')->dailyAt('03:40');
        $schedule->command('telescope:prune --hours=48')->dailyAt('01:00');
        // Admin > Visitor History retention (default 90 days, VISITOR_HISTORY_RETENTION_DAYS).
        $schedule->command('visitor-history:prune')->dailyAt('01:45')->withoutOverlapping();
        $schedule->command('save:today-stock-count')->dailyAt('23:59');
        $schedule->command('vend-temp:compute-metrics')->dailyAt('00:20');
        $schedule->command('gp:compute-metrics')->dailyAt('00:40');
        // Apply any future-dated placement-contract changes whose effective date
        // has arrived BEFORE the summary recompute, so the new contract version
        // is in customer_contract_logs when customer-summary:compute runs.
        $schedule->command('contract:apply-scheduled')->dailyAt('00:50')->withoutOverlapping();
        $schedule->command('customer-summary:compute')->dailyAt('01:00');
        $schedule->command('vend:retry-jobs')->everyMinute()->withoutOverlapping(5);
        $schedule->command('freezer-logs:prune --hours=72')->hourly();
        // A mapping whose machines all moved to its upcoming mapping goes inactive 3 days after the last one left
        // (Brian, 2026-11-21; MappingRetirement).
        $schedule->command('product-mappings:retire-emptied --apply')->hourlyAt(23)->withoutOverlapping(30);
        // T05 readiness-poll HTTP lines older than 30 days (rows tied to a payment are kept). Audit SF2-02.
        $schedule->command('card-payments:prune-events')->dailyAt('03:50')->withoutOverlapping(30);
        $schedule->command('freezer:run-setpoint-schedules')->everyMinute()->withoutOverlapping(10);
        // A freezer online but cut off from its door/cameras, or a T05 capture with no sale record after it
        // (50001, 2026-11-22: neither raised anything for an hour). Emails the operator's machine alert users.
        $schedule->command('freezer:watch-host')->everyFiveMinutes()->withoutOverlapping(5);
        // Happy Hour: pick each day's lineup before its window, swap/end slots, record results. In the
        // background, so it starts on the minute instead of after every command listed before it (at
        // midnight, the daily jobs held it back past the 00:00 slot — audit 2026-10-30).
        $schedule->command('happy-hour:run')->everyMinute()->withoutOverlapping(5)->runInBackground();
        // View Screen: the system's own picture of every eligible online machine, before the day starts
        // and before ops finish (Brian, 2026-10-16). Kept in each machine's last-five history as "Auto".
        $schedule->command('screenshots:capture-scheduled')->dailyAt('07:00')->withoutOverlapping(10);
        $schedule->command('screenshots:capture-scheduled')->dailyAt('17:00')->withoutOverlapping(10);
        // Freezer AI results that landed before their sale (offline board): judge them once it arrives.
        $schedule->command('smart-freezer:zijia-evaluate-pending')->everyTenMinutes()->withoutOverlapping();
        // Claude's shadow counts whose sale landed after them (no call made, no cost).
        $schedule->command('smart-freezer:claude-recognition --evaluate --days=7')->everyTenMinutes()->withoutOverlapping(60);
        // Applications Zijia gave no answer to: are they in their library? No call when there is none.
        $schedule->command('smart-freezer:zijia-receipts')->everyFiveMinutes()->withoutOverlapping(5);
        // Freezer product barcodes from Zijia's SKU library (unique exact name match only) until
        // Zijia offers an approval callback — a product with no barcode is never sent to their AI.
        $schedule->command('smart-freezer:zijia-barcode-sync')->cron('*/30 * * * *')->withoutOverlapping(5);
        // Welcome sketches: draw one for any smart-freezer product that has a photo and none yet
        // (e.g. just added to a mapping), then — at most happy_hour.vending_sketch_sweep_limit a run —
        // for products on vending machines that show the welcome scene (big board app 315+, or a UI
        // Setting with enableWelcomeScene). Inert without OPENAI_API_KEY and rembg.
        $schedule->command('products:welcome-sketches --missing-freezer')->hourlyAt(17)->withoutOverlapping(30);
        // Ingest the regional rainfall snapshot (data.gov.sg refreshes every 5 min);
        // idempotent, so overlap-guarded re-runs never double-insert. Gated by
        // WEATHER_SYNC_ENABLED (config weather.enabled) so only opted-in regions
        // (e.g. the SG app) run it — the ID app leaves it off until it has a provider.
        $schedule->command('weather:sync-rainfall')
            ->everyFiveMinutes()
            ->withoutOverlapping()
            ->when(fn () => (bool) config('weather.enabled'));
        // Sync official public holidays into the holidays table monthly (1st,
        // 00:00). The data barely changes and is published a year ahead, so a
        // monthly cadence is plenty and self-heals if a run fails. Idempotent.
        // Gated by HOLIDAY_SYNC_ENABLED (config holiday.sync_enabled) so only a
        // region with a provider (e.g. the SG app) runs it — the Indonesia app
        // leaves it off and the cron never fires. School holidays are seeded
        // separately via SgSchoolHolidaySeeder (no cron; re-seed yearly).
        $schedule->command('holidays:sync-public')
            ->monthlyOn(1, '00:00')
            ->withoutOverlapping()
            ->when(fn () => (bool) config('holiday.sync_enabled'));
        $schedule->command('ops:freeze-stock-in')->everyMinute()->withoutOverlapping(10);
        // Safety net: re-enqueue any freeze-eligible items the observer missed
        // (e.g. bulk/raw status updates that bypass model events).
        $schedule->command('ops:freeze-queue-reconcile')->hourly()->withoutOverlapping();
        // Machines stuck behind the latest published APK get an OTA_CHECK every 30 min
        // overnight (01:00, 01:30 … 07:00). Off switch: OTA_NIGHTLY_NUDGE=false.
        // between() compares against the moment schedule:run boots, which is already a
        // few hundred ms past 07:00:00 — an end of '07:00' would silently drop the last run.
        $schedule->command('ota:nudge-stale')->everyThirtyMinutes()->between('01:00', '07:05')->withoutOverlapping();
        // By day, only machines whose own OTA poll has not reached us for 12 h (Air724 +
        // VoicePing boards): every nudge is another chance at the poll that gets them
        // onto 307. Off switch: OTA_DAYTIME_NUDGE=false.
        $schedule->command('ota:nudge-stale --unreachable')->everyThirtyMinutes()->between('07:30', '23:35')->withoutOverlapping();
        $schedule->command('storage:prune-old-records --apply')->dailyAt('04:20')->withoutOverlapping(120);
        $schedule->command('vend:cleanup-jobs')->dailyAt('02:00');
        // Keep vend_records & gp_metrics tallied to vend_transactions and auto-heal
        // any drifted day (late settlements, backdated uploads, cost backfills,
        // reassignments). Each run is a single grouped scan per table, so it's cheap.
        // Tiered to stay lean: a short trailing window nightly catches the common
        // recent drift, and a deep 45-day sweep weekly backstops older edits and
        // anything a missed nightly run skipped. Both run after the nightly rollups
        // settle; heals dispatch to the low queue so they don't compete with
        // realtime work.
        // NA orphans whose TRADE turned up late are replaced by it (same pairing
        // as upload / Rematch), just before the dirty days they touch rebuild.
        if (($orphanDays = (int) config('card_settlement.repair_orphans_nightly_days', 45)) > 0) {
            $schedule->command('card-settlement:repair-orphans --apply --from='.now()->subDays($orphanDays)->toDateString())
                ->dailyAt('01:40')->withoutOverlapping()
                ->appendOutputTo(storage_path('logs/card-settlement-orphans.log'));
        }
        // Hands-off card settlement: email only what needs a person (silent
        // when nothing does), after the night's repair and rollups.
        $schedule->command('card-settlement:health')->dailyAt('08:30')->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/card-settlement-health.log'));
        // Days a late TRADE / orphan row landed on (DirtyDayRegistry) are rebuilt
        // unconditionally first; the amount-drift passes below stay the safety net.
        $schedule->command('reconcile:sales-rollups --dirty')->dailyAt('02:00')->withoutOverlapping()
            // Locked-month days it lists go where finance already reads them.
            ->appendOutputTo(storage_path('logs/locked-summary-audit.log'));
        $schedule->command('reconcile:sales-rollups --days=14')->dailyAt('02:15')->withoutOverlapping();
        $schedule->command('reconcile:sales-rollups --days=45')->weeklyOn(0, '02:45')->withoutOverlapping();
        // GST & Reconciliation day totals: the rollup recipe rebuilds the days whose sales moved, but a
        // refund paid today moves no sale, so the last few days are rebuilt every night too.
        $schedule->command('accounting:rebuild-day-totals --days=3')->dailyAt('03:20')->withoutOverlapping();
        // NETS-orphan sales that may double-count a late TRADE (report only; a
        // human merges them on the report page).
        $schedule->command('card-settlement:orphans-audit')->weeklyOn(1, '03:30')->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/card-settlement-orphans.log'));
        // Monthly deep backstop — a long window catches transactions that
        // settle / refund / get reassigned MORE than 45 days after their sale
        // date, which the nightly (14d) and weekly (45d) sweeps never revisit.
        // One grouped scan per table keeps even this wide window cheap. Off-peak
        // on the 1st, after the 03:00 ops snapshot; heals go to the low queue.
        $schedule->command('reconcile:sales-rollups --days=400')->monthlyOn(1, '04:30')->withoutOverlapping();

        // Transactions-index headline daily rollup (per-operator-per-day totals).
        // Same moving-window rationale as the sales rollups above: nightly 14-day
        // + weekly 45-day catch late settlements. Excludes today (still mutating).
        // Populates vend_transaction_daily_summaries; the read path stays on the
        // live query until transactions:rollup-verify shows an empty diff and the
        // ENABLE_TRANSACTIONS_ROLLUP flag is turned on. Spaced away from 02:15 so
        // the two vend_transactions scans don't contend.
        // Gated by the same kill switch as the read path: with the flag OFF
        // (default) NOTHING here auto-runs, so the feature is fully dormant until
        // you opt in. Manual `php artisan transactions:rollup-daily` still works
        // for backfill/verification regardless of the flag.
        $schedule->command('transactions:rollup-daily --days=14')->dailyAt('03:20')->withoutOverlapping()
            ->when(fn () => (bool) config('reporting.transactions_rollup_enabled'));
        $schedule->command('transactions:rollup-daily --days=45')->weeklyOn(0, '03:40')->withoutOverlapping()
            ->when(fn () => (bool) config('reporting.transactions_rollup_enabled'));
        // Locked Site Summaries are deliberately NOT re-healed by reconcile, so a
        // late settlement on an already-locked month would silently stay stale.
        // Audit last completed month's locked rows against live vend_transactions
        // and log any drift for manual review. Read-only — never writes.
        $schedule->command('customer-summary:validate-sales --all --locked-only')
            ->monthlyOn(1, '05:00')
            ->appendOutputTo(storage_path('logs/locked-summary-audit.log'));
        // Runs in the quiet window after the 02:00 cleanup, once yesterday's
        // gp_metrics have fully settled, so it competes with no heavy job.
        $schedule->command('ops:snapshot-daily')->dailyAt('03:00')->withoutOverlapping();

        // Pre-aggregated daily sales-analysis report facts (hourly sales,
        // site-daily weekday-match, hourly rainfall, day-type records) + the
        // cohort/calendar dimensions. Runs AFTER gp_metrics (00:40) +
        // reconcile:sales-rollups (02:15) + ops snapshot (03:00) so
        // fact_site_daily reads a fully-healed gp_metrics. Self-heals the last 3
        // completed days nightly; a weekly 14-day pass backstops late
        // settlements. Gated by reporting.daily_facts_enabled (default false) —
        // fully dormant until you opt in; manual runs work regardless.
        $schedule->command('report:build-daily-facts --days=3')
            ->dailyAt('03:30')
            ->withoutOverlapping()
            ->when(fn () => (bool) config('reporting.daily_facts_enabled'));
        $schedule->command('report:build-daily-facts --days=14 --skip-dims')
            ->weeklyOn(0, '03:50')
            ->withoutOverlapping()
            ->when(fn () => (bool) config('reporting.daily_facts_enabled'));

        // Accrue the previous month's Net Loc Fee into each owing site's
        // settlement ledger (Site Summary ▸ Payment History) as a charge.
        // On the 1st, AFTER the 01:00 customer-summary:compute has finalised
        // last month's figures. Idempotent — safe to re-run. Replaces the old
        // CMS-pulled "owe" remark as the source of truth for outstanding.
        $schedule->command('settlement:generate-monthly')->monthlyOn(1, '02:30')->withoutOverlapping();

        // ── ONE-OFF historical backfill — fires once at 04:00 on 2026-06-06, then
        // never again (safe to delete this block after it has run). Rebuilds
        // gp_metrics back to 2024-12-03 so every trailing-30 window has data, then
        // seeds the per-machine L30d VendEarning snapshot from 2025-01-01. It runs
        // SEQUENTIALLY (the seed reads gp_metrics, so it must finish first — separate
        // queued jobs would race), kept low-impact with `nice -19` + a 1s/day throttle
        // and runInBackground, all in the 04:00 off-peak window. If
        // `SELECT MIN(txn_date) FROM gp_metrics` already shows <= 2024-12-03, you can
        // drop the gp:compute-metrics half to save time.
        $schedule->exec(
            'cd '.base_path()
            .' && nice -n 19 php artisan gp:compute-metrics --sync --sleep=1 --from=2024-12-03 --to=2026-06-05'
            .' && nice -n 19 php artisan ops:snapshot-daily --from=2025-01-01 --to=2026-06-05 --force'
        )
            ->dailyAt('04:00')
            ->when(fn () => now()->toDateString() === '2026-06-06')
            ->runInBackground()
            ->withoutOverlapping();

        $schedule->command('remove:today-odd-transactions')->dailyAt('23:59');
        $schedule->job(new \App\Jobs\DetectTempTrends, 'low')->hourly();
        // $schedule->command('clean:ops-job-and-incoming-data')->daily();
        // $schedule->command('release:voucher-lock-every-2-mins')->everyMinute();
        // is_fan_enabled is now latched at ingest in SyncVendParameter (real-time).
        // This fleet scan (json_extract of parameter_json per row, ~4.3s) is kept
        // only as a daily safety net to backfill any vend the ingest path missed
        // (e.g. rows whose fan>1000 predates the latch), instead of running 144x/day.
        $schedule->command('check:vend-fan-enabled')->dailyAt('04:10');

        // Menu NEW badge: date SKU arrivals on machines that have not re-read their menu
        // (a menu read records them too). NewSkuBadge.
        $schedule->command('menu:track-new-skus')->hourlyAt(17)->withoutOverlapping(30);
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
