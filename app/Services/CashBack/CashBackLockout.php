<?php

namespace App\Services\CashBack;

use App\Models\Vend;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Brian 2026-12-08 (decision 5, "keep code, lock only"): a code is its sale minute + the machine's number (2026-12-10), so someone who
 * watched a sale can try the minutes around it. After `wrong_codes_to_lock` codes that match nothing on one machine,
 * that machine's Cash Back field is locked for `lock_minutes`. Normal voucher codes never pass through here.
 */
final class CashBackLockout
{
    public static function lockedUntil(Vend $vend): ?Carbon
    {
        $until = Cache::get(self::lockKey($vend));

        return $until ? Carbon::parse($until) : null;
    }

    /** Counts one wrong code; returns when the field is locked until, if this one locked it. */
    public static function wrong(Vend $vend): ?Carbon
    {
        $minutes = max(1, (int) config('cash_back.lock_minutes', 10));
        $key = self::countKey($vend);
        Cache::add($key, 0, now()->addMinutes($minutes));
        $count = (int) Cache::increment($key);
        if ($count < max(1, (int) config('cash_back.wrong_codes_to_lock', 5))) {
            return null;
        }
        $until = Carbon::now()->addMinutes($minutes);
        Cache::put(self::lockKey($vend), $until->toIso8601String(), $until);
        Cache::forget($key);

        return $until;
    }

    private static function countKey(Vend $vend): string
    {
        return 'cash-back:wrong:'.$vend->id;
    }

    private static function lockKey(Vend $vend): string
    {
        return 'cash-back:locked:'.$vend->id;
    }
}
