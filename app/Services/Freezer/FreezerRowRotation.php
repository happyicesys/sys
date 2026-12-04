<?php

namespace App\Services\Freezer;

use App\Models\OpsJob;
use App\Models\OpsJobItem;
use App\Models\OpsJobItemChannel;
use App\Support\FreezerBasket;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Which row of baskets a Smart Freezer visit counts (Brian + Daniel, 2026-12-03). The two baskets of a row lie side by
 * side and are counted together; a new one-page item gets the due row ticked, and the office may change it while Pending.
 *
 * Nothing stores whose turn it is: the due row is read from the confirmed counts still in the database, so a job that is
 * deleted, cancelled or never done uses up no turn. The row uncounted the longest is due (a row is as old as the older of
 * its baskets; never counted = oldest; ROWS breaks a tie), after any row already ticked on another unfinished job.
 */
class FreezerRowRotation
{
    /** @var array<int, array<int, int>> rows of baskets, in counting order: 20s & 50s, 30s & 60s, 10s & 40s */
    public const ROWS = [[2, 5], [3, 6], [1, 4]];

    /**
     * Ticks the due row on an item that has no tick yet. Called when the item is made, and when its Stock Action comes off.
     * A time with nobody (`task_added_at` set, `task_added_by` null) marks the system's own tick: the page's badge
     * (OpsJobItemChannel::isSystemTicked). The office's ticks have neither, the driver's have both.
     */
    public static function tickDueRow(OpsJobItem $item): void
    {
        $item->unsetRelation('vend');
        if (! $item->usesOnePageStockIn() || (string) $item->status !== OpsJob::STATUS_PENDING
            || ! FreezerStockTake::applies($item) || FreezerStockTake::tickedLines($item)->isNotEmpty()) {
            return;
        }
        $row = self::dueRow($item);
        if ($row === []) {
            return;
        }
        self::lines($item)->filter(fn (OpsJobItemChannel $l) => in_array(FreezerBasket::of($l->vend_channel_code), $row, true))
            ->each(fn (OpsJobItemChannel $l) => $l->forceFill([
                'task_stock_take' => true, 'task_check_expired' => true, 'task_added_by' => null, 'task_added_at' => now(),
            ])->save());
    }

    /** @return array<int, int> the baskets due on this item, only ones it carries; [] when it carries none */
    public static function dueRow(OpsJobItem $item): array
    {
        $carried = self::lines($item)->map(fn (OpsJobItemChannel $l) => FreezerBasket::of($l->vend_channel_code))->filter()->unique();
        $rows = collect(self::ROWS)
            ->map(fn (array $row) => array_values(array_filter($row, fn (int $b) => $carried->contains($b))))
            ->filter()->values();
        $counted = self::lastCounted($item);
        $queued = self::queuedBaskets($item);

        // A stable sort: ROWS order stays for equal rows.
        return $rows->sortBy([
            fn (array $a, array $b) => self::isQueued($a, $queued) <=> self::isQueued($b, $queued),
            fn (array $a, array $b) => self::age($a, $counted) <=> self::age($b, $counted),
        ])->first() ?? [];
    }

    /**
     * When each basket was last counted WHOLE (every SKU it had on that visit), whatever its SKUs are now. A finished
     * item is shown as it was then: a later visit does not change its page.
     *
     * @return array<int, string> basket => datetime
     */
    public static function lastCounted(OpsJobItem $item): array
    {
        if (! $item->vend_id) {
            return [];
        }
        $until = in_array((string) $item->status, [OpsJob::STATUS_PENDING, OpsJob::STATUS_PICKED], true)
            ? null : max((string) $item->completed_at, (string) $item->stocktake_confirmed_at);

        return DB::table('ops_job_item_channels as c')
            ->join('ops_job_items as i', 'i.id', '=', 'c.ops_job_item_id')
            ->where('i.vend_id', $item->vend_id)
            ->whereNotNull('i.stocktake_confirmed_at')
            ->when($until, fn ($q) => $q->where('i.stocktake_confirmed_at', '<=', $until))
            ->where('c.is_upcoming_product', false)
            ->get(['c.ops_job_item_id', 'c.vend_channel_code', 'c.task_stock_take', 'c.stocktake_system_qty', 'i.stocktake_confirmed_at'])
            ->groupBy(fn ($l) => $l->ops_job_item_id.':'.FreezerBasket::of($l->vend_channel_code))
            ->filter(fn (Collection $lines) => FreezerBasket::of($lines->first()->vend_channel_code) !== null
                && $lines->every(fn ($l) => $l->task_stock_take && $l->stocktake_system_qty !== null))
            ->groupBy(fn (Collection $lines) => FreezerBasket::of($lines->first()->vend_channel_code))
            ->map(fn (Collection $visits) => $visits->max(fn (Collection $lines) => $lines->first()->stocktake_confirmed_at))
            ->all();
    }

    /** @return array<int, array{at: string, days: int}> lastCounted for the page */
    public static function lastCountedForPage(OpsJobItem $item): array
    {
        return array_map(fn (string $at) => [
            'at' => Carbon::parse($at)->format('j M y, H:i'),
            'days' => (int) Carbon::parse($at)->startOfDay()->diffInDays(Carbon::today()),
        ], self::lastCounted($item));
    }

    /** @return array<int, int> baskets ticked on this machine's other unfinished items, jobs dated today or later */
    private static function queuedBaskets(OpsJobItem $item): array
    {
        return DB::table('ops_job_item_channels as c')
            ->join('ops_job_items as i', 'i.id', '=', 'c.ops_job_item_id')
            ->join('ops_jobs as j', 'j.id', '=', 'i.ops_job_id')
            ->where('i.vend_id', $item->vend_id)
            ->where('i.id', '!=', $item->id)
            ->whereIn('i.status', [OpsJob::STATUS_PENDING, OpsJob::STATUS_PICKED])
            ->whereNull('i.stocktake_confirmed_at')
            ->whereDate('j.date', '>=', Carbon::today()->toDateString())
            ->where('c.task_stock_take', true)
            ->where('c.is_upcoming_product', false)
            ->distinct()->pluck('c.vend_channel_code')
            ->map(fn ($code) => FreezerBasket::of($code))->filter()->unique()->values()->all();
    }

    private static function isQueued(array $row, array $queued): bool
    {
        return array_diff($row, $queued) === [];
    }

    /** The older of the row's baskets; '' (never counted) sorts first. */
    private static function age(array $row, array $counted): string
    {
        return min(array_map(fn (int $b) => $counted[$b] ?? '', $row));
    }

    /** @return Collection<int, OpsJobItemChannel> */
    private static function lines(OpsJobItem $item): Collection
    {
        return $item->opsJobItemChannels()->where('is_upcoming_product', false)->get();
    }
}
