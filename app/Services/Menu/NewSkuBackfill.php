<?php

namespace App\Services\Menu;

use App\Models\ProductMappingItem;
use App\Models\Vend;
use App\Models\VendProductArrival;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * One-off backfill of the menu NEW badge for mapping switches made BEFORE launch (Brian,
 * 2026-11-30, reversing the 2026-11-16 "no backfill" for switches from 2026-10-01 on).
 *
 * The launch migration seeded every SKU on every machine as old, so a SKU that reached a machine
 * through a mapping switch in October (2101: U-15 on 10-22, U-93 on 10-14) never showed NEW. This
 * replays each machine's mapping switches from the audit log (`user_logs`, Vend
 * product_mapping_id [old, new]) with NewSkuBadge's own rules and turns a seed row into a NEW
 * row (source `backfill`, arrived_at = the switch) when the SKU:
 *  - arrived at a switch on or after `since`,
 *  - was not on the machine in the RETURN_AFTER_DAYS before (back sooner keeps "old"),
 *  - and is still on the machine (the seed row has no left_at).
 *
 * Limits, all of which leave a SKU old (never wrongly NEW of its own accord):
 *  - only switches a person made on the web are in `user_logs`; a scheduled upcoming-mapping
 *    switch is not logged;
 *  - a mapping edited in place keeps no history (its items are rewritten), so an older mapping is
 *    read with its items as they are today;
 *  - only seed rows change, so nothing the live tracker wrote since launch is touched.
 */
final class NewSkuBackfill
{
    /**
     * @return array<int, array{vend_id: int, vend_code: string, product_id: int, arrived_at: CarbonImmutable}>
     */
    public static function candidates(CarbonImmutable $since): array
    {
        $lookback = $since->subDays(NewSkuBadge::RETURN_AFTER_DAYS);

        $events = DB::table('user_logs')
            ->where('auditable_type', Vend::class)
            ->where('created_at', '>=', $lookback)
            ->whereNotNull(DB::raw("JSON_EXTRACT(changes, '$.product_mapping_id')"))
            ->orderBy('id')
            ->get(['auditable_id', 'changes', 'created_at'])
            ->map(function ($row) {
                $change = json_decode((string) $row->changes, true)['product_mapping_id'] ?? null;
                if (! is_array($change) || count($change) !== 2) {
                    return null;
                }

                return [
                    'vend_id' => (int) $row->auditable_id,
                    'old' => $change[0] === null ? null : (int) $change[0],
                    'new' => $change[1] === null ? null : (int) $change[1],
                    'at' => CarbonImmutable::parse($row->created_at),
                ];
            })
            ->filter()
            ->groupBy('vend_id');

        $items = [];
        $productsOf = function (?int $mappingId) use (&$items): array {
            if ($mappingId === null) {
                return [];
            }

            return $items[$mappingId] ??= ProductMappingItem::query()
                ->where('product_mapping_id', $mappingId)
                ->distinct()
                ->pluck('product_id')
                ->map(fn ($id) => (int) $id)
                ->all();
        };

        $codes = Vend::query()->withoutGlobalScopes()->whereIn('id', $events->keys())->pluck('code', 'id');
        $out = [];

        foreach ($events as $vendId => $vendEvents) {
            if (! $vendEvents->contains(fn ($e) => $e['at']->gte($since))) {
                continue;
            }

            $seedRows = VendProductArrival::query()
                ->where('vend_id', $vendId)
                ->where('source', VendProductArrival::SOURCE_SEED)
                ->get(['product_id', 'left_at', 'created_at']);
            if ($seedRows->isEmpty()) {
                continue;
            }
            // The moment tracking began on this machine: everything after it the live tracker saw.
            $seededAt = CarbonImmutable::instance($seedRows->min('created_at'));

            // product_id => ['arrived' => ?CarbonImmutable (null = old), 'left' => ?CarbonImmutable]
            $state = [];
            // Unbound when the window opens (a new installation's first bind is [null, X]): its first
            // mapping is the baseline, as NewSkuBadge::sync treats a machine seen for the first time.
            $baselinePending = $vendEvents->first()['old'] === null;
            foreach ($productsOf($vendEvents->first()['old']) as $productId) {
                $state[$productId] = ['arrived' => null, 'left' => null];
            }

            foreach ($vendEvents as $event) {
                if ($event['at']->gte($seededAt)) {
                    break;
                }
                $at = $event['at'];
                $onNew = array_flip($productsOf($event['new']));

                if ($baselinePending) {
                    if ($onNew !== []) {
                        foreach (array_keys($onNew) as $productId) {
                            $state[$productId] = ['arrived' => null, 'left' => null];
                        }
                        $baselinePending = false;
                    }

                    continue;
                }

                foreach (array_keys($onNew) as $productId) {
                    $was = $state[$productId] ?? null;
                    if ($was === null || ($was['left'] !== null && $was['left']->lt($at->subDays(NewSkuBadge::RETURN_AFTER_DAYS)))) {
                        $state[$productId] = ['arrived' => $at->gte($since) ? $at : null, 'left' => null];
                    } elseif ($was['left'] !== null) {
                        $state[$productId]['left'] = null; // back soon: keeps what it had
                    }
                }
                foreach ($state as $productId => $was) {
                    if ($was['left'] === null && ! isset($onNew[$productId])) {
                        $state[$productId]['left'] = $at;
                    }
                }
            }

            foreach ($seedRows as $row) {
                $was = $state[(int) $row->product_id] ?? null;
                if ($row->left_at === null && $was !== null && $was['left'] === null && $was['arrived'] !== null) {
                    $out[] = [
                        'vend_id' => (int) $vendId,
                        'vend_code' => (string) ($codes[$vendId] ?? $vendId),
                        'product_id' => (int) $row->product_id,
                        'arrived_at' => $was['arrived'],
                    ];
                }
            }
        }

        return $out;
    }

    /**
     * Turns the candidates' seed rows into NEW rows. Re-checks seed + still on at write time, so a
     * row the live tracker changed in between is left alone. Returns the rows changed.
     *
     * @param  array<int, array{vend_id: int, product_id: int, arrived_at: CarbonImmutable}>  $candidates
     */
    public static function apply(array $candidates): int
    {
        $changed = 0;
        foreach ($candidates as $c) {
            $changed += VendProductArrival::query()
                ->where('vend_id', $c['vend_id'])
                ->where('product_id', $c['product_id'])
                ->where('source', VendProductArrival::SOURCE_SEED)
                ->whereNull('left_at')
                ->update([
                    'arrived_at' => $c['arrived_at'],
                    'source' => VendProductArrival::SOURCE_BACKFILL,
                    'updated_at' => now(),
                ]);
        }

        return $changed;
    }
}
