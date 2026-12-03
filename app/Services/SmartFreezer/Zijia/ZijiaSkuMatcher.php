<?php

namespace App\Services\SmartFreezer\Zijia;

/**
 * How close a Zijia library name is to a product name, for a PERSON to judge. Nothing is ever linked
 * on a score: a wrong barcode makes the AI name the wrong product and can charge the wrong amount.
 */
class ZijiaSkuMatcher
{
    public const MIN_SCORE = 60;

    /** 0–100. Spaces count for nothing, so "MusangKing" meets "Musang King"; Chinese in our names is ignored. */
    public static function score(string $a, string $b): int
    {
        $a = self::latin($a);
        $b = self::latin($b);
        if ($a === '' || $b === '') {
            return 0;
        }
        similar_text($a, $b, $spaced);
        similar_text(str_replace(' ', '', $a), str_replace(' ', '', $b), $joined);

        return (int) round(max($spaced, $joined));
    }

    private static function latin(string $name): string
    {
        $latin = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[\x{4e00}-\x{9fff}]+/u', ' ', ZijiaBarcodeSync::normalise($name))));

        // Zijia's reviewer adds the size to a portal product's name: "Rokka Vanilla Cone（65g）".
        return trim((string) preg_replace('/\s*\d+( \d+)?\s*(g|kg|ml|l)$/', '', $latin)) ?: $latin;
    }

    /** Our size against their `spec` ("65克", "320毫升"), in g / ml; null when either is not a plain weight or volume. */
    public static function sameSize(mixed $value, ?string $unit, ?string $spec): ?bool
    {
        $units = ['g' => 1, '克' => 1, 'kg' => 1000, '千克' => 1000, '公斤' => 1000, 'ml' => 1, '毫升' => 1, 'l' => 1000, '升' => 1000];
        $ours = $units[mb_strtolower(trim((string) $unit))] ?? null;
        if ($ours === null || (float) $value <= 0 || ! preg_match('/^\s*(\d+(?:\.\d+)?)\s*(\D+?)\s*$/u', (string) $spec, $m)) {
            return null;
        }
        $theirs = $units[mb_strtolower($m[2])] ?? null;

        return $theirs === null ? null : abs((float) $value * $ours - (float) $m[1] * $theirs) < 0.01;
    }
}
