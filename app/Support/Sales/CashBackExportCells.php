<?php

namespace App\Support\Sales;

use App\Models\CashBack;

/**
 * The Cash Back columns of the Sales Transactions exports (Brian 2026-12-15: "Excel, contains no CB info"), read from
 * the sale's `meta_json.cash_back` — the same keys the row's Cash Back box shows. Six cells, so the chain can be
 * followed in the sheet (and a seventh: where the code was earned): the code this sale gave and the order that used it, the code keyed in here and the order
 * that gave it. Amounts in dollars like the rest of the export; blank when there is none.
 */
final class CashBackExportCells
{
    public const HEADERS = [
        'Cash Back Earned Code',
        'Cash Back Earned',
        'Cash Back Earned Used On Order',
        'Cash Back Used Code',
        'Cash Back Used',
        'Cash Back Used From Order',
        // Brian 2026-12-15: keypad / cash codes are tracked apart from the touch screen. Last, so the six keep their place.
        'Cash Back Earned On',
    ];

    /** Keys for the Excel export, whose header is its array keys. */
    public const KEYS = [
        'cash_back_earned_code',
        'cash_back_earned',
        'cash_back_earned_used_on_order',
        'cash_back_used_code',
        'cash_back_used',
        'cash_back_used_from_order',
        'cash_back_earned_on',
    ];

    /** @return array<int, string|float> seven cells */
    public static function for($metaJson): array
    {
        $meta = is_array($metaJson) ? $metaJson : (json_decode((string) $metaJson, true) ?: []);
        $cb = is_array($meta['cash_back'] ?? null) ? $meta['cash_back'] : [];
        $earned = is_array($cb['earned'] ?? null) ? $cb['earned'] : null;
        $spent = is_array($cb['spent'] ?? null) ? $cb['spent'] : null;

        return [
            $earned && isset($earned['code']) ? CashBack::grouped((string) $earned['code'])
                .(($earned['status'] ?? null) === CashBack::STATUS_VOIDED ? ' (voided)' : '') : '',
            $earned && isset($earned['cents']) ? ((int) $earned['cents']) / 100 : '',
            (string) ($earned['used_order'] ?? ''),
            $spent && isset($spent['code']) ? CashBack::grouped((string) $spent['code']) : '',
            $spent && isset($spent['used']) ? ((int) $spent['used']) / 100 : '',
            (string) ($spent['from_order'] ?? ''),
            $earned ? match ($earned['src'] ?? null) {
                'keypad' => 'Keypad', 'freezer' => 'Smart freezer', default => 'Touch screen'
            } : '',
        ];
    }

    /** @return array<string, string|float> the same cells keyed for the Excel export */
    public static function keyed($metaJson): array
    {
        return array_combine(self::KEYS, self::for($metaJson));
    }

    /** @return array<string, string> blank cells for an item or gateway row */
    public static function blankKeyed(): array
    {
        return array_fill_keys(self::KEYS, '');
    }
}
