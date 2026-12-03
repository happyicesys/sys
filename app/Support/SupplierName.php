<?php

namespace App\Support;

/**
 * The freezer supplier's name never reaches a browser (Brian, 2026-12-03): screens say "service provider".
 * Text stored before that, or sent by the machine or the supplier, passes through here on its way out.
 * Code, tables and the wire keep their own names.
 */
class SupplierName
{
    private const HOSTS = '#\b(?!com\.)[\w.-]*(?:zjoyvd|jishi\d*)[\w.-]*\.(?:cn|com)\b#i';

    /** Detail keys never shown: the signed request and the address (with its token) the supplier calls back. */
    private const PRIVATE_KEYS = ['envelope', 'callbackUrl', 'callback_url', 'sign', 'appId', 'token'];

    public static function hide(?string $text): ?string
    {
        if ($text === null || $text === '') {
            return $text;
        }
        $text = preg_replace('#([?&]token=)[^&\s"\']+#i', '$1***', $text);
        $text = preg_replace(self::HOSTS, 'service-provider', $text);
        $text = preg_replace('#\bcom\.jishi(?:\.\w+)*#i', 'service-provider', $text);
        $text = preg_replace('#\bjishi\d*\b#i', 'service-provider', $text);
        $text = preg_replace('#\bzijia-sku\b#i', 'freezer-sku', $text);

        return preg_replace('#zijia|智佳#iu', 'service provider', $text);
    }

    /** A stored event's detail, safe to show: no signed request, no callback token, no supplier name. */
    public static function hideDetail(mixed $detail): mixed
    {
        if (is_string($detail)) {
            return self::hide($detail);
        }
        if (! is_array($detail)) {
            return $detail;
        }
        $out = [];
        foreach ($detail as $key => $value) {
            if (in_array($key, self::PRIVATE_KEYS, true)) {
                continue;
            }
            $out[is_string($key) ? self::hide($key) : $key] = self::hideDetail($value);
        }

        return $out;
    }
}
