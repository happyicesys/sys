<?php

use App\Models\Vend;

/**
 * APK OTA channels.
 *
 * mark1 ships more than one Android build: the legacy vending-machine APK and the
 * AI smart-freezer APK. They are independent products with independent versionCode
 * sequences, so "the latest build" is only meaningful *within a channel*.
 *
 * A channel is the unit of release: one apk_releases row belongs to exactly one
 * channel, and GET /ota/manifest only ever offers a device the build from its own
 * channel. Adding a third fleet later (a new board, a per-country build) is one
 * entry here plus a seeded vend model — no schema change, no new controller.
 *
 * Keys:
 *   label           Human label shown on the admin tab strip.
 *   package_name    Android applicationId. This is the PRIMARY key a device is
 *                   matched on (it sends ?package=), because it cannot be wrong —
 *                   unlike the vends.vend_model_id row, which is hand-maintained.
 *   vend_model      vend_models.name that identifies this channel's fleet, used for
 *                   the version-spread panel, "push OTA check", and as the fallback
 *                   when a device does not send its package name. NULL means
 *                   "everything not claimed by another channel" — i.e. the default
 *                   fleet. Exactly one channel should have NULL *without also
 *                   setting device_types* (that one is the catch-all).
 *   device_types    Optional. apk_ver_json deviceType values (PWRON telemetry)
 *                   identifying this channel's fleet, for fleets that vend_model
 *                   cannot tell apart (e.g. vending_small: the same E/F/DDVM models
 *                   run both touchscreen and no-touch boards). Used ONLY for the
 *                   fleet panel and push-OTA-check — never for serving; a channel
 *                   with device_types set is routed by package_name alone and is
 *                   NOT the catch-all. NOTE: these machines still also appear in
 *                   the catch-all channel's panel (deliberate — zero behaviour
 *                   change for the existing vending tab).
 *   machine_type    Optional. vends.machine_type that identifies this channel's fleet
 *                   (e.g. smart_freezer). Wins over vend_model for the fleet panel,
 *                   push-OTA-check and the no-package fallback, and the catch-all
 *                   leaves these machines out. A channel with machine_type is NOT the
 *                   catch-all. (2026-11-21: the freezer channel matched vend model
 *                   "Smart Vend", which no freezer has — they are "SCF 338" — so its
 *                   push reached no freezer and they were counted under vending.)
 *   kind            Optional. 'vmc' = firmware for the VMC board, not an APK (2026-12-23). The
 *                   big-board APK (336+) asks for it with this channel's package_name, checks
 *                   it and sends it to the VMC over the machine's own cable. Such a channel is
 *                   reached by package_name ONLY: no machine model, board family or default ever
 *                   resolves to it, and its polls never touch the APK check-in columns.
 *   storage_folder  Disk-relative folder the uploaded APK is stored under.
 *
 * NOTE: channel keys are persisted in apk_releases.channel. Renaming a key requires
 * a data migration; add a new key instead.
 */
return [

    /*
     * Channel used when a device sends neither a recognised package name nor maps to
     * a channel via its vend model. Must be a key in 'channels' below.
     */
    'default_channel' => env('OTA_DEFAULT_CHANNEL', 'vending'),

    /*
     * Minutes between persisted OTA check-in telemetry writes for the same machine.
     * A device polls on a fixed interval; without this every poll is a write to
     * vends. 0 disables throttling (write on every poll).
     */
    'checkin_throttle_minutes' => (int) env('OTA_CHECKIN_THROTTLE_MINUTES', 5),

    /*
     * Max upload size in kilobytes for a release binary (Laravel 'max:' rule).
     * php.ini upload_max_filesize / post_max_size must be at least this large.
     */
    'max_upload_kb' => (int) env('OTA_MAX_UPLOAD_KB', 262144), // 256 MB

    /*
     * Nightly nudge (ota:nudge-stale, scheduled every 30 min 01:00–07:00 SGT).
     * Sends OTA_CHECK only to online machines running an OTA-capable build older
     * than the channel's latest published one. Machines already on the latest
     * build get nothing. OTA_NIGHTLY_NUDGE=false (then config:cache) stops it
     * without a code deploy.
     *
     * Only channels listed under 'channels' are nudged. min_version_code is the
     * first build on that channel with an OTA client (older builds ignore
     * OTA_CHECK). vending_small is deliberately absent: its stream restarted at 11,
     * below the old 129+ field builds, which OTA can never upgrade.
     */
    'nightly_nudge' => [
        'enabled' => (bool) env('OTA_NIGHTLY_NUDGE', true),
        // Daytime (07:30-23:30, every 30 min) nudge, `ota:nudge-stale --unreachable`:
        // only stale machines whose own OTA poll has not reached mark1 for this many
        // hours (or ever). Air724 square-module + VoicePing boards rarely get a poll
        // through (2026-09-27); each extra nudge is another chance, and a board that
        // lands on 307 retries by itself from then on. Healthy stale boards keep
        // updating overnight / on their own 6 h poll and are not disturbed by day.
        'daytime_enabled' => (bool) env('OTA_DAYTIME_NUDGE', true),
        'unreachable_after_hours' => (int) env('OTA_UNREACHABLE_AFTER_HOURS', 12),
        'channels' => [
            'vending' => ['min_version_code' => 301],
        ],
    ],

    'channels' => [

        'vending' => [
            'label' => 'Vending Machine APK',
            'package_name' => env('OTA_PACKAGE_VENDING', 'com.venderroute'),
            'vend_model' => null, // default fleet: every model not claimed below
            'storage_folder' => 'sys/vends/apk/vending',
        ],

        'vending_small' => [
            'label' => 'Vending APK (Small / No-Touch)',
            // LOGICAL identifier, not a real applicationId. mark1-apk-small shares
            // applicationId "com.venderroute" with the touchscreen build (so installs
            // upgrade in place), which makes the real package USELESS for routing:
            // package-first resolution would hand these no-touchscreen boards the
            // touchscreen APK, and same-package + same-signer means every on-device
            // gate would pass. The small OTA client therefore reports this constant
            // (OtaCoordinator.OTA_CHANNEL_PACKAGE) in ?package= instead. The two
            // versionCode streams (13x here, 30x on vending) must never be merged.
            'package_name' => env('OTA_PACKAGE_VENDING_SMALL', 'com.venderroute.small'),
            // No vend_model claim: E/F/DDVM/eDVM models span BOTH board families, so
            // vend model cannot identify this fleet (verified live 2026-08-06). Fleet
            // panel + push-OTA-check scope by the board family the APK itself reports
            // in PWRON telemetry instead. Serving NEVER depends on this — routing is
            // package-only for this channel.
            'device_types' => ['ZC-83A'],
            'vend_model' => null,
            'storage_folder' => 'sys/vends/apk/vending-small',
        ],

        'smart_freezer' => [
            'label' => 'Smart Freezer APK',
            // sg.mark1.freezer — the applicationId every freezer APK reports (?package=),
            // confirmed on the fleet since v20.
            'package_name' => env('OTA_PACKAGE_SMART_FREEZER', 'sg.mark1.freezer'),
            // The fleet is every smart freezer by machine type, not by vend model (no
            // freezer has the "Smart Vend" model this used to name).
            'vend_model' => null,
            'machine_type' => Vend::MACHINE_TYPE_SMART_FREEZER,
            'storage_folder' => 'sys/vends/apk/smart-freezer',
        ],

        'vmc' => [
            'label' => 'VMC Firmware',
            'kind' => 'vmc',
            // A routing name, not an Android package: VmcUpdater.PACKAGE in the APK.
            'package_name' => 'vmc.stm32f103',
            'vend_model' => null,
            'storage_folder' => 'sys/vends/vmc',
        ],

    ],

];
