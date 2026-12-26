<?php

return [
    // First big-board vending APK with Cash Back. 999 until the board side ships (the same gate trick as
    // PREPAID_VOUCHER_MIN_VENDING_APK): no machine offers or redeems it before then.
    'min_vending_apk_version' => (int) env('CASH_BACK_MIN_VENDING_APK', 999),

    // First big-board app that gives a code after a KEYPAD or cash sale (Brian 2026-12-15, apk 334): it shows the code
    // on its screen once the VMC reports the drop. Below it a board never earns that way, whatever the settings say.
    // First smart-freezer app (sg.mark1.freezer) with Cash Back (Brian 2026-12-16, freezer 71,
    // apk/smart-freezer/CASH_BACK_FREEZER_PLAN_2026-12-16.md). 999 until 71 is on OTA: HI-SCF's freezers are switched on
    // with the HIPL group and would otherwise earn at once on an app that cannot show a code.
    'min_freezer_apk_version' => (int) env('CASH_BACK_MIN_FREEZER_APK', 999),

    'keypad_min_vending_apk_version' => (int) env('CASH_BACK_KEYPAD_MIN_VENDING_APK', 334),

    // First big-board app that shows a code after a TOUCH-SCREEN order paid in cash (Brian 2026-12-26, apk 337). It follows
    // the same switch as the keypad ("Keypad and cash sales earn too").
    'cash_min_vending_apk_version' => (int) env('CASH_BACK_CASH_MIN_VENDING_APK', 337),

    // Trial list (Brian 2026-12-12: "temporarily just allow 2031 and 2003"): machine codes, comma-separated. When set,
    // ONLY these machines earn or redeem, whatever the app version and settings say. Empty = every machine that
    // qualifies. Clear it once Cash Back is meant for the whole operator.
    'only_vends' => array_values(array_filter(array_map('trim', explode(',', (string) env('CASH_BACK_ONLY_VENDS', ''))), 'strlen')),

    // A redemption holds its code this long; a TRADE that never comes lets it go back to active.
    'reserve_minutes' => (int) env('CASH_BACK_RESERVE_MINUTES', 15),

    // Machine API calls per machine per minute (×3 for the three steps), as the next-visit voucher.
    'lookups_per_minute' => (int) env('CASH_BACK_LOOKUPS_PER_MINUTE', 12),

    // Brian 2026-12-08 (decision 5): this many codes that match nothing lock the code field on that machine.
    'wrong_codes_to_lock' => (int) env('CASH_BACK_WRONG_CODES_TO_LOCK', 5),
    'lock_minutes' => (int) env('CASH_BACK_LOCK_MINUTES', 10),

    // A code lives at most this many days (the setting's own cap), so a lookup only searches codes this young.
    'max_expiry_days' => 60,

    // A code whose sale time is this far from the TRADE's arrival is a board clock gone wrong: written voided.
    'max_clock_skew_hours' => 24,
];
