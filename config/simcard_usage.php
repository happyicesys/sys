<?php

use App\Services\SimcardUsage\Providers\VoicePingUsageProvider;

return [

    /*
    |--------------------------------------------------------------------------
    | Providers
    |--------------------------------------------------------------------------
    | Each entry maps a key to a SimcardUsageProvider implementation plus its
    | config (passed as an array to the provider constructor). A telco opts in
    | by carrying the key in telcos.usage_provider (the "Usage API" select on
    | the SimCard Package form); telcos without one are skipped by
    | simcards:sync-usage, so no master switch is needed — an instance with no
    | mapped telco simply no-ops. 'endpoint' is the default query link; a
    | package can override it with telcos.usage_endpoint ("API query link" on
    | the same form) when the same provider serves it from another URL.
    */
    'providers' => [

        'voiceping' => [
            'class' => VoicePingUsageProvider::class,
            'label' => 'VoicePing sim-info',
            'endpoint' => env('VOICEPING_USAGE_URL', 'https://usage.voiceping.com/api/sim-info'),
            // Measured 2026-09-03: the API answers in ~1 s per sim (5 sims 6 s,
            // 10 sims 12 s, 30 sims 28 s), so 50-sim chunks never finished
            // inside 15 s and every chunk beyond a handful of sims timed out.
            // 10 sims / 45 s leaves ~3x headroom; 104 sims ≈ 2 min per run.
            'max_per_request' => 10,
            'timeout' => 45,
            // VoicePing (CMI) timestamps are bare yyyyMMddHHmmss in UTC+8.
            'timezone' => 'Asia/Singapore',
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | SIM card summary + alerts (Brian, 2026-11-06)
    |--------------------------------------------------------------------------
    | SimcardSummary decides the page's cards and simcards:alerts emails the
    | HIPL alert-email list what needs a person. Thresholds proposed in
    | SIMCARD_SUMMARY_PLAN_2026-11-06.md.
    */
    'summary' => [
        // A SIM on a machine that passed no data for this long is "silent".
        'silent_hours' => (int) env('SIMCARD_SILENT_HOURS', 24),
        // Less than this % of the package left is "low balance".
        'low_balance_pct' => (float) env('SIMCARD_LOW_BALANCE_PCT', 20),
        'expiring_days' => (int) env('SIMCARD_EXPIRING_DAYS', 30),
        // Daily average for the run-out date and the surge check.
        'average_days' => 7,
        // Days of history before a run-out date is shown.
        'min_days_for_projection' => 3,
        // The telco's package size may differ from the package's quota by this %.
        'package_tolerance_pct' => 5,
    ],

    'alerts' => [
        // Recipients: this operator's active alert-email list.
        'operator_code' => env('SIMCARD_ALERT_OPERATOR_CODE', 'HIPL'),
        // Surge: a day above this many times the SIM's daily average AND above this many MB.
        'surge_multiplier' => (float) env('SIMCARD_SURGE_MULTIPLIER', 3),
        'surge_min_mb' => (float) env('SIMCARD_SURGE_MIN_MB', 50),
        // Days of history before a SIM's average can call a surge.
        'surge_min_days' => 3,
    ],

];
