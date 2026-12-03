<?php

namespace App\Support;

/**
 * A Smart Freezer basket, read from a channel code: `<basket><division>`, baskets 1–6 ("12" = basket 1, its second
 * division). Ops call it a series: basket 1 = the 10 series (11, 12, 13 …), basket 2 = the 20 series.
 */
final class FreezerBasket
{
    public const COUNT = 6;

    /** The basket a channel code sits in, or null when the code is no freezer position. */
    public static function of(string|int|null $code): ?int
    {
        $parsed = ChannelCode::parse($code);
        $basket = $parsed ? intdiv($parsed['code'], 10) : 0;

        return $basket >= 1 && $basket <= self::COUNT ? $basket : null;
    }

    /** 1-indexed division within the basket ("23" = 3), or null. */
    public static function divisionOf(string|int|null $code): ?int
    {
        $parsed = ChannelCode::parse($code);
        $division = $parsed && self::of($code) !== null ? $parsed['code'] % 10 : 0;

        return $division >= 1 ? $division : null;
    }

    public static function code(int $basket, int $division): string
    {
        return $basket.$division;
    }
}
