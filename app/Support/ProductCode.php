<?php

namespace App\Support;

use App\Models\Product;
use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * A product code is used by ONE product in the whole table, every operator and inactive products included (Brian,
 * 2026-12-04): CMS quantities, CMS invoices and Zijia find a product by it. The one rule for Create, Edit, Replicate and
 * the form's live check. Compared trimmed and case-blind ("u-01 " is U-01).
 *
 * products.code has no unique index: prod still holds 28 old duplicate codes (2026-12-04), mostly inactive. A product
 * that already shares its code may still be saved with that code; only a new or changed code is checked.
 */
class ProductCode
{
    public static function normalize(?string $code): string
    {
        return trim((string) $code);
    }

    /** The product holding $code, other than $exceptId. */
    public static function holder(string $code, ?int $exceptId = null): ?Product
    {
        $code = self::normalize($code);
        if ($code === '') {
            return null;
        }

        return Product::withoutGlobalScopes()
            ->whereRaw('LOWER(TRIM(code)) = ?', [mb_strtolower($code)])
            ->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))
            ->first(['id', 'code']);
    }

    public static function isTaken(string $code, ?int $exceptId = null): bool
    {
        return self::holder($code, $exceptId) !== null;
    }

    /** "U-01" taken → "U-01-2", or the first free number after it. */
    public static function nextFree(string $code, ?int $exceptId = null): string
    {
        $code = self::normalize($code);
        for ($n = 2; self::isTaken("{$code}-{$n}", $exceptId); $n++);

        return "{$code}-{$n}";
    }

    public static function takenMessage(string $code, ?int $exceptId = null): string
    {
        return __('Product code :code is already used. Try :next.', ['code' => self::normalize($code), 'next' => self::nextFree($code, $exceptId)]);
    }

    /**
     * Validation rule for a code being saved. $current = the product's code now (Edit): an unchanged code is not checked
     * again, so a product among the old duplicates can still be saved.
     */
    public static function rule(?int $exceptId = null, ?string $current = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($exceptId, $current) {
            $code = self::normalize(is_scalar($value) ? (string) $value : '');
            if ($current !== null && mb_strtolower($code) === mb_strtolower(self::normalize($current))) {
                return;
            }
            if (self::isTaken($code, $exceptId)) {
                $fail(self::takenMessage($code, $exceptId));
            }
        };
    }

    /**
     * Runs $save while no one else can take $code: two people pressing Save with the same new code at once. The caller
     * checks again inside.
     *
     * @template T
     *
     * @param  Closure(): T  $save
     * @return T
     */
    public static function whileHeld(string $code, Closure $save): mixed
    {
        return Cache::lock('product-code:'.mb_strtolower(self::normalize($code)), 30)->block(10, $save);
    }
}
