<?php

namespace App\Services\SmartFreezer\Zijia;

use App\Models\ZijiaLibrarySku;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Keeps `zijia_library_skus` the same as our own products in Zijia's SKU library (Brian, 2026-11-03).
 *
 * Their search is a substring match on the text we send, so searching by our product name cannot find "Durian-family
 * pack" from "Durian - family pack", let alone "Choc Eclair" from "Chocolate Eclair". Reading what is registered and
 * comparing here has neither problem. Since 2026-12-04 their search takes our appId and lists ours alone (77 of 59k).
 */
class ZijiaLibraryMirror
{
    private const COUNT_CACHE_KEY = 'zijia-library-mirror:own-count';

    /** Below this a list may halve without it looking like a fault on their side. */
    private const SMALL = 20;

    public function __construct(private readonly ZijiaAlgorithmClient $client) {}

    /** @return array{new: int, changed: int, removed: int, reachable: bool} */
    public function refresh(): array
    {
        $result = ['new' => 0, 'changed' => 0, 'removed' => 0, 'reachable' => false];
        $entries = $this->client->ownLibrary();
        if ($entries === null) {
            return $result;
        }
        $rows = array_filter($entries, fn ($s) => filled($s['sysSkuId'] ?? null) && filled($s['productCode'] ?? null));
        $result = ['reachable' => true] + $this->store($rows) + $result;

        // Half of ours gone at once is their fault, not a clean-up: kept until a list is whole again.
        $before = (int) Cache::get(self::COUNT_CACHE_KEY, 0);
        if ($before > self::SMALL && count($rows) * 2 < $before) {
            Log::warning('zijia library lists less than half of our products, nothing removed', ['before' => $before, 'now' => count($rows)]);

            return $result;
        }
        Cache::put(self::COUNT_CACHE_KEY, count($rows), now()->addWeek());
        $result['removed'] = ZijiaLibrarySku::query()->whereNotIn('sys_sku_id', array_map(fn ($s) => (string) $s['sysSkuId'], $rows))->delete();

        return $result;
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     * @return array{new: int, changed: int}
     */
    private function store(array $entries): array
    {
        $moved = ['new' => 0, 'changed' => 0];
        if ($entries === []) {
            return $moved;
        }
        $known = ZijiaLibrarySku::query()
            ->whereIn('sys_sku_id', array_map(fn ($s) => (string) $s['sysSkuId'], $entries))
            ->get()->keyBy('sys_sku_id');

        foreach ($entries as $entry) {
            $id = (string) $entry['sysSkuId'];
            $fields = [
                'product_code' => mb_substr(trim((string) $entry['productCode']), 0, 64),
                'sku_name' => mb_substr((string) ($entry['skuName'] ?? ''), 0, 255),
                'name_key' => mb_substr(ZijiaBarcodeSync::normalise((string) ($entry['skuName'] ?? '')), 0, 255),
                'spec' => isset($entry['spec']) ? mb_substr((string) $entry['spec'], 0, 50) : null,
                'brand_name' => isset($entry['brandName']) ? mb_substr((string) $entry['brandName'], 0, 100) : null,
                'library_updated_at' => self::time($entry['updatedTime'] ?? null),
            ];
            $row = $known->get($id);
            if ($row === null) {
                ZijiaLibrarySku::query()->create($fields + ['sys_sku_id' => $id]);
                $moved['new']++;

                continue;
            }
            $row->fill($fields);
            if ($row->isDirty()) {
                $row->save();
                $moved['changed']++;
            }
        }

        return $moved;
    }

    private static function time(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            // Their clock is China time, like every other timestamp they send.
            return Carbon::parse($value, (string) config('smart_freezer.zijia.algorithm.timezone', 'Asia/Shanghai'))->setTimezone(config('app.timezone'));
        } catch (Throwable) {
            return null;
        }
    }
}
