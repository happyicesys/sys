<?php

namespace App\Support\Sales;

use App\Models\VendTransaction;
use App\Support\DispenseVerdict;
use Illuminate\Support\Facades\DB;

/**
 * A basket's own row carries the cost of the items that dropped, so the sales transactions table states the same
 * profit as every report built from it (Brian, 2026-12-24: "source of truth always from sales transactions table").
 * Until then a basket's gross_profit had no cost taken off (SG Nov 2026: 20,318 too high on the table itself).
 *
 * Call it after a basket's item rows are written. Reports still take the cost from the items, never twice.
 */
final class BasketHeaderCost
{
    public static function sync(VendTransaction $sale): void
    {
        if (! $sale->is_multiple) {
            return;
        }

        $cost = DB::table('vend_transaction_items')
            ->where('vend_transaction_id', $sale->id)
            ->selectRaw('SUM('.DispenseVerdict::sqlSoldItemCost('vend_transaction_items').') AS cost')
            ->value('cost');

        if ($cost === null) {
            return; // no item rows: nothing to add up
        }

        $revenue = (float) $sale->revenue;
        $grossProfit = $revenue - (int) $cost;

        $sale->forceFill([
            'unit_cost' => (int) $cost,
            'gross_profit' => $grossProfit,
            'gross_profit_margin' => $revenue ? ($grossProfit * 100) / $revenue : 0,
        ])->saveQuietly();
    }
}
