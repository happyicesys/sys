<?php

namespace App\Services\CashBack;

use Illuminate\Support\Carbon;

/**
 * The Cash Back code (Brian, 2026-12-11: "6 number-alphabet, no need capital, make it unique, and it must never clash
 * with our vouchers"): six characters of 0-9 and lowercase letters without i, l, o and u (i and l read as 1, o as 0,
 * u is never used), e.g. "k7m 2qx" as the board shows it.
 *
 * Unique by construction, with no server round trip: the six characters are a keyed shuffle (4-round Feistel,
 * HMAC-SHA256 with `key()`) of 30 bits = the machine's number (13 bits, its mark1 id, `machine_no` in its settings)
 * and the sale minute on the board's clock (17 bits, minutes since 1970 of the local wall time, modulo 131,072 = 91
 * days). The shuffle is one-to-one, so two (machine, minute) pairs never share a code; the board never prints one
 * minute twice (a second sale in a minute takes the next free minute), so `cash_backs` unique (vend_id, earned_at)
 * is one code. A code comes round again after 91 days, and a code lives at most `cash_back.max_expiry_days` (60), so
 * two live codes are never equal. The key keeps neighbouring minutes from giving neighbouring codes, so a customer
 * cannot work out another customer's code from their own; guessing is still stopped by the signed, rate-limited API
 * and CashBackLockout.
 *
 * Vouchers: a new normal voucher code may not take this shape (VoucherController, `isVoucherClash`), and the vouchers
 * that already had it (SG "HAPPY8" on 2026-12-11) go to the board as `blocked_codes`: the board skips such a code
 * like a used minute. The board's one code field asks Cash Back first; a code that is no Cash Back but a voucher is
 * answered `voucher` (CashBackRedeemer) and goes on as a voucher.
 */
final class CashBackCode
{
    public const ALPHABET = '0123456789abcdefghjkmnpqrstvwxyz';

    public const LENGTH = 6;

    public const SHAPE = '/^[0-9abcdefghjkmnpqrstvwxyz]{6}$/';

    public const MACHINE_BITS = 13;

    public const MINUTE_BITS = 17;

    /** The largest machine id a code can carry; a machine above it is not offered Cash Back. */
    public const MAX_MACHINE_NO = 8191;

    public static function isShape(?string $code): bool
    {
        return $code !== null && preg_match(self::SHAPE, $code) === 1;
    }

    /** What the customer typed, as the code is stored: lowercase, no spaces or dashes, i and l = 1, o = 0. */
    public static function clean(?string $raw): string
    {
        $code = strtolower(preg_replace('/[\s\-]+/', '', (string) $raw) ?? '');

        return strtr($code, ['i' => '1', 'l' => '1', 'o' => '0']);
    }

    /**
     * Could `$code` be read as a Cash Back code once cleaned? A normal voucher code that could is refused (the board
     * asks Cash Back first). Case-blind, as the customer types it.
     */
    public static function isVoucherClash(?string $code): bool
    {
        $raw = (string) $code;

        return preg_match('/^[A-Za-z0-9]{6}$/', $raw) === 1 && self::isShape(self::clean($raw));
    }

    /** The machine's Cash Back number, or null when its id does not fit the code. */
    public static function machineNo(int $vendId): ?int
    {
        return $vendId >= 1 && $vendId <= self::MAX_MACHINE_NO ? $vendId : null;
    }

    /** The code a board prints for a sale at `$saleLocal` (its own clock, wall time) on machine `$vendId`. */
    public static function for(int $vendId, Carbon $saleLocal, ?string $keyHex = null): string
    {
        $minute = intdiv(gmmktime((int) $saleLocal->format('H'), (int) $saleLocal->format('i'), 0,
            (int) $saleLocal->format('n'), (int) $saleLocal->format('j'), (int) $saleLocal->format('Y')), 60);
        $value = (($vendId & ((1 << self::MACHINE_BITS) - 1)) << self::MINUTE_BITS) | ($minute & ((1 << self::MINUTE_BITS) - 1));

        return self::encode(self::shuffle($value, self::keyBytes($keyHex)));
    }

    /** The board's sale time from a TRADE's `CB.t` (yyyyMMddHHmm, its local clock); null when not a real time. */
    public static function saleTime(mixed $t, string $timezone): ?Carbon
    {
        $t = is_scalar($t) ? (string) $t : '';
        if (preg_match('/^\d{12}$/', $t) !== 1) {
            return null;
        }
        $at = \DateTime::createFromFormat('!YmdHi', $t, new \DateTimeZone($timezone));
        if ($at === false || $at->format('YmdHi') !== $t) {
            return null;
        }

        return Carbon::instance($at);
    }

    /** The shuffle key, as hex, sent to the boards (`code_key`): its own setting, else derived from the app key. */
    public static function key(): string
    {
        $own = strtolower((string) config('cash_back.code_key', ''));
        if (preg_match('/^[0-9a-f]{32}$/', $own) === 1) {
            return $own;
        }

        return substr(hash_hmac('sha256', 'cash-back-code-v1', (string) config('app.key')), 0, 32);
    }

    private static function keyBytes(?string $hex): string
    {
        return (string) hex2bin($hex ?? self::key());
    }

    private static function shuffle(int $value, string $key): int
    {
        $left = ($value >> 15) & 0x7FFF;
        $right = $value & 0x7FFF;
        for ($round = 0; $round < 4; $round++) {
            $mac = hash_hmac('sha256', chr($round).chr($right >> 8).chr($right & 0xFF), $key, true);
            $f = ((ord($mac[0]) << 8) | ord($mac[1])) & 0x7FFF;
            [$left, $right] = [$right, $left ^ $f];
        }

        return ($left << 15) | $right;
    }

    private static function encode(int $value): string
    {
        $out = '';
        for ($i = self::LENGTH - 1; $i >= 0; $i--) {
            $out .= self::ALPHABET[($value >> (5 * $i)) & 31];
        }

        return $out;
    }
}
