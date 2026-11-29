<?php

namespace App\Services\SimcardUsage;

use App\Models\Simcard;
use App\Models\SimcardUsageDaily;
use App\Services\SimcardUsage\DTO\SimcardUsageData;
use Carbon\CarbonInterface;

/**
 * Turns each 10-minute reading into history (Brian, 2026-11-06): the only
 * writer of simcard_usage_dailies and of simcards.usage_balance_mb /
 * usage_package_name / usage_order_id / usage_last_used_at.
 *
 * The API only gives a running total per package, so a day's use is the sum
 * of the rises between readings:
 *  - same package, total went up      → the rise;
 *  - total went DOWN, or a new order  → a renewal: the new total is all new use;
 *  - no earlier reading at all        → 0 (we cannot know when it was used).
 */
class SimcardUsageHistory
{
    /**
     * @return array<string, mixed> the simcards.usage_* values to store
     */
    public function record(Simcard $simcard, SimcardUsageData $usage, ?int $quotaMb, ?int $vendId, CarbonInterface $now): array
    {
        $rise = $this->rise($simcard, $usage);
        $balance = self::balance($usage->usedMb, $usage->balanceMb, $quotaMb);

        $daily = SimcardUsageDaily::firstOrNew([
            'simcard_id' => $simcard->id,
            'date' => $now->toDateString(),
        ]);
        $daily->fill([
            'delta_mb' => round(($daily->delta_mb ?? 0) + $rise, 2),
            'used_mb' => $usage->usedMb,
            'balance_mb' => $balance,
            'package_name' => $usage->packageName,
            'status' => $usage->status,
            'vend_id' => $vendId,
            'synced_at' => $now,
        ]);
        $daily->save();

        return [
            'usage_balance_mb' => $balance,
            'usage_package_name' => $usage->packageName,
            'usage_order_id' => $usage->orderId,
            'usage_last_used_at' => $rise > 0 ? $now : $simcard->usage_last_used_at,
        ];
    }

    /** MB left: the API's figure, else the package quota less what is used. */
    public static function balance(?float $usedMb, ?float $apiBalanceMb, ?int $quotaMb): ?float
    {
        if ($apiBalanceMb !== null) {
            return round($apiBalanceMb, 2);
        }
        if ($quotaMb && $usedMb !== null) {
            return round(max(0, $quotaMb - $usedMb), 2);
        }

        return null;
    }

    protected function rise(Simcard $simcard, SimcardUsageData $usage): float
    {
        $now = $usage->usedMb;
        $before = $simcard->usage_used_mb;

        if ($now === null || $before === null) {
            return 0.0;
        }

        $renewed = ($usage->orderId !== null && $simcard->usage_order_id !== null && $usage->orderId !== $simcard->usage_order_id)
            || $now < $before - 0.005;

        $rise = $renewed ? $now : $now - $before;

        return $rise > 0.005 ? round($rise, 2) : 0.0;
    }
}
