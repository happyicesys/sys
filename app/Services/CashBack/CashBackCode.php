<?php

namespace App\Services\CashBack;

use Illuminate\Support\Carbon;

/**
 * The Cash Back code (Brian, 2026-12-10: "12 digits is enough, make sure it is unique, still include the timestamp"):
 * the sale's month, day, hour and minute on the board's clock (MMddHHmm), then the machine's 4-digit Cash Back number
 * (its mark1 id, `machine_no` in the machine's settings). "1210 1613 0812" = 10 Dec 16:13 on machine id 812.
 *
 * Unique: the machine number keeps machines apart, and the board never prints the same minute twice (a second sale in
 * one minute takes the next free minute), so (machine, sale minute) — `cash_backs` unique (vend_id, earned_at) — is
 * one code. The code has no year: it is read as the latest date that is not after now + the allowed clock skew, and a
 * code lives at most `cash_back.max_expiry_days`, so last year's identical code is never in reach.
 *
 * 12 digits, all of them numbers: the same field takes normal voucher codes, so the shape alone routes it, and
 * VoucherController refuses a normal voucher code of this shape (none existed in SG, LSH or IDN on 2026-12-10).
 * Guessing is stopped by the signed, rate-limited API and CashBackLockout, as before (decision 5).
 */
final class CashBackCode
{
    public const TIME_DIGITS = 8;

    public const MACHINE_DIGITS = 4;

    public const SHAPE = '/^[0-9]{12}$/';

    /** The largest machine id a code can carry; a machine above it is not offered Cash Back. */
    public const MAX_MACHINE_NO = 9999;

    public static function isShape(?string $code): bool
    {
        return $code !== null && preg_match(self::SHAPE, $code) === 1;
    }

    /** Spaces and dashes the customer typed (or the board grouped) are dropped. */
    public static function clean(?string $raw): string
    {
        return preg_replace('/[\s\-]+/', '', (string) $raw) ?? '';
    }

    /** The machine's 4-digit Cash Back number, or null when its id does not fit. */
    public static function machineNo(int $vendId): ?string
    {
        return $vendId >= 1 && $vendId <= self::MAX_MACHINE_NO ? str_pad((string) $vendId, self::MACHINE_DIGITS, '0', STR_PAD_LEFT) : null;
    }

    /** The code a board prints for a sale at `$saleLocal` (its own clock) on machine `$vendId`. */
    public static function for(int $vendId, Carbon $saleLocal): string
    {
        return $saleLocal->format('mdHi').(self::machineNo($vendId) ?? '');
    }

    /**
     * Splits a code into its machine id and its sale time. The time is read in `$timezone` (the board's local clock),
     * given the latest year that does not put it after `$now` + the allowed clock skew, and returned in the app's
     * timezone. Null when the shape is wrong or the time is not a real date and time.
     *
     * @return array{machine: int, earned_at: Carbon}|null
     */
    public static function parse(string $code, string $timezone, ?Carbon $now = null): ?array
    {
        if (! self::isShape($code)) {
            return null;
        }
        $time = substr($code, 0, self::TIME_DIGITS);
        $machine = (int) substr($code, self::TIME_DIGITS);
        if ($machine < 1) {
            return null;
        }
        $now = ($now ?? Carbon::now())->copy()->setTimezone($timezone);
        $latest = $now->copy()->addHours(max(1, (int) config('cash_back.max_clock_skew_hours', 24)));
        foreach ([(int) $latest->format('Y'), (int) $latest->format('Y') - 1] as $year) {
            $at = self::at($year, $time, $timezone);
            if ($at === null && $year === (int) $latest->format('Y')) {
                continue; // 29 Feb in a year without one: try the year before
            }
            if ($at === null) {
                return null;
            }
            if ($at->lte($latest)) {
                return ['machine' => $machine, 'earned_at' => $at->setTimezone(config('app.timezone'))];
            }
        }

        return null;
    }

    private static function at(int $year, string $mdHi, string $timezone): ?Carbon
    {
        $text = $year.$mdHi;
        $at = \DateTime::createFromFormat('!YmdHi', $text, new \DateTimeZone($timezone));
        $errors = \DateTime::getLastErrors();
        if ($at === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $at->format('YmdHi') !== $text) {
            return null;
        }

        return Carbon::instance($at);
    }
}
