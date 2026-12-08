<?php

namespace App\Services\CashBack;

use Illuminate\Support\Carbon;

/**
 * The Cash Back code (Brian, 2026-12-08, decision 5 "keep code, lock only"): the machine code's digits, then the sale
 * time yyMMddHHmmss on the board's clock. 13–18 digits in all; the same field takes normal voucher codes, so the shape
 * alone routes it, and VoucherController refuses a normal voucher code of this shape.
 */
final class CashBackCode
{
    public const TIME_DIGITS = 12;

    public const MAX_MACHINE_DIGITS = 6;

    public const SHAPE = '/^[0-9]{13,18}$/';

    public static function isShape(?string $code): bool
    {
        return $code !== null && preg_match(self::SHAPE, $code) === 1;
    }

    /** Spaces and dashes the customer typed (or the board grouped) are dropped. */
    public static function clean(?string $raw): string
    {
        return preg_replace('/[\s\-]+/', '', (string) $raw) ?? '';
    }

    public static function machineDigits(string $vendCode): string
    {
        return preg_replace('/[^0-9]/', '', $vendCode) ?? '';
    }

    public static function for(string $vendCode, Carbon $saleLocal): string
    {
        return self::machineDigits($vendCode).$saleLocal->format('ymdHis');
    }

    /**
     * Splits a code into its machine digits and its sale time, read in `$timezone` (the board's local clock) and
     * returned in the app's timezone. Null when the shape is wrong or the time is not a real date and time.
     *
     * @return array{machine: string, earned_at: Carbon}|null
     */
    public static function parse(string $code, string $timezone): ?array
    {
        if (! self::isShape($code)) {
            return null;
        }
        $machine = substr($code, 0, -self::TIME_DIGITS);
        $time = substr($code, -self::TIME_DIGITS);
        $at = \DateTime::createFromFormat('!ymdHis', $time, new \DateTimeZone($timezone));
        $errors = \DateTime::getLastErrors();
        if ($at === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $at->format('ymdHis') !== $time) {
            return null;
        }

        return ['machine' => $machine, 'earned_at' => Carbon::instance($at)->setTimezone(config('app.timezone'))];
    }
}
