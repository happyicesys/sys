<?php

namespace App\Services\Freezer;

use App\Jobs\Vend\SaveVendChannelsJson;
use App\Models\CardPaymentIntent;
use App\Models\CityboxDoorOpenLog;
use App\Models\FreezerControlCommand;
use App\Models\OpsJob;
use App\Models\OpsJobItem;
use App\Models\OpsJobItemChannel;
use App\Models\StockLossRecord;
use App\Models\User;
use App\Models\VendChannel;
use App\Models\VendChannelQtyAdjustment;
use App\Support\FreezerBasket;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Driver tasks on a Smart Freezer job item (Daniel's spec v8, 2026-11-28), and on a CityBox chiller job item
 * since 2026-12-02 (Brian: "stock take enabled in both Smart Freezer and the City Box"): the office ticks
 * Stock-take and/or Chk Expired/defect per SKU while the item is Pending; on site, after Open Door,
 * the driver counts the ticked SKUs and takes out expired / defective units, then confirms, before
 * Stock In. The only writer of the task ticks, the `stocktake_*` columns and `stock_loss_records`.
 *
 *  - **The freezer has no count of its own**: mark1's `vend_channels.qty` IS its stock
 *    (FreezerStockLedger), and the kiosk reads it as `/menu` `stock`. So the new qty is written to the
 *    ledger and the freezer re-reads its menu (FreezerStockLedger::nudgeMenu). Nothing goes to Zijia.
 *  - **New qty = counted − removed** per ticked SKU (counted = the system qty for a SKU ticked only for
 *    the check, unless the driver changed its count: the system can read fewer than the expired packs found). The system qty is read under the row lock and must equal what the driver's page
 *    showed; a sale landing in between refuses the confirm rather than overwrite it.
 *  - **Nothing goes back to the warehouse**: no ProductMovement. Each non-zero part is a stock loss
 *    row (COUNT_DIFF, EXPIRED_DEFECT), and each qty change a `vend_channel_qty_adjustments` row.
 *  - **Undo** (Planner, while still Picked) moves the ledger back by exactly what the confirm moved,
 *    marks the loss rows reversed and clears the confirmation; the ticks stay.
 *  - **Two flows** (Brian, 2026-12-03, OpsJobItem::usesOnePageStockIn): a freezer item created since then is ticked a
 *    whole basket at a time (setBasketTasks / setBasketOnSite: stock-take and expiry check together) and its count is
 *    confirmed by Stock In itself (OnePageStockIn → confirmLocked / undoLocked). A CityBox chiller item, and a freezer
 *    item from before, keep the per-SKU ticks and the separate confirm.
 */
class FreezerStockTake
{
    /** Who may tick tasks and undo a confirmed stock-take (RolePermissionSyncSeeder). */
    public const PLAN_PERMISSION = 'update ops-job-driver-tasks';

    public const MAX_QTY = 999;

    public static function canPlan(?User $user): bool
    {
        return $user !== null && $user->can(self::PLAN_PERMISSION);
    }

    /**
     * Driver tasks exist on a Smart Freezer item (Brian, 2026-11-29) or a CityBox chiller item (Brian, 2026-12-02)
     * with no Stock Action: the two SKU-stocked machines, whose stock is OUR ledger (vend_channels.qty) — the
     * freezer's FreezerStockLedger, the chiller's ChillerStockLedger. Vending machines never.
     */
    public static function applies(OpsJobItem $item): bool
    {
        return $item->vend !== null && $item->vend->isSkuStocked() && ! $item->stock_action_type;
    }

    /** @return Collection<int, OpsJobItemChannel> the item's lines ticked for a task */
    public static function tickedLines(OpsJobItem $item): Collection
    {
        return $item->opsJobItemChannels()
            ->where('is_upcoming_product', false)
            ->where(fn ($q) => $q->where('task_stock_take', true)->orWhere('task_check_expired', true))
            ->get();
    }

    public static function hasTasks(OpsJobItem $item): bool
    {
        return self::applies($item) && self::tickedLines($item)->isNotEmpty();
    }

    /** Stock In waits for this: ticked SKUs on a Picked item and no confirmed stock-take yet (one page: Stock In confirms it). */
    public static function blocksStockIn(OpsJobItem $item): bool
    {
        return ! $item->usesOnePageStockIn() && (string) $item->status === OpsJob::STATUS_PICKED && $item->stocktake_confirmed_at === null && self::hasTasks($item);
    }

    /** Undo Picked waits for an undo of the stock-take: Undo Picked rewrites the lines' qty. */
    public static function blocksUndoPicked(OpsJobItem $item): bool
    {
        return (string) $item->status === OpsJob::STATUS_PICKED && $item->stocktake_confirmed_at !== null;
    }

    /**
     * Ticks or unticks tasks. $lines: [{id, stock_take, check_expired}] — only lines named are touched.
     *
     * @param  array<int, array{id:int, stock_take?:bool, check_expired?:bool}>  $lines
     */
    public function setTasks(OpsJobItem $item, array $lines): void
    {
        if (! self::applies($item)) {
            throw new StockTakeRefused(__('Driver tasks are only for a Smart Freezer or CityBox chiller item with no Stock Action.'));
        }
        self::refuseOnePage($item);
        if ((string) $item->status !== OpsJob::STATUS_PENDING) {
            throw new StockTakeRefused(__('Driver tasks can only be changed while the item is Pending.'));
        }

        DB::transaction(function () use ($item, $lines) {
            $rows = $item->opsJobItemChannels()->where('is_upcoming_product', false)
                ->whereIn('id', collect($lines)->pluck('id')->map(fn ($id) => (int) $id))
                ->lockForUpdate()->get()->keyBy('id');
            foreach ($lines as $line) {
                $row = $rows->get((int) $line['id']);
                if (! $row) {
                    throw new StockTakeRefused(__('This SKU is not on the job item any more. Reload the page.'));
                }
                $row->forceFill([
                    'task_stock_take' => (bool) ($line['stock_take'] ?? $row->task_stock_take),
                    'task_check_expired' => (bool) ($line['check_expired'] ?? $row->task_check_expired),
                ])->save();
            }
        });
    }

    /**
     * The driver adds a SKU to the stock-take or the expiry check on site (Brian, 2026-12-02), or takes off one added
     * on site: item Picked, stock-take not confirmed yet. The office's ticks stay — on a line the office ticked only
     * the task it left off can be added, and nothing can be taken off. A line whose ticks were all added on site
     * records who and when (`task_added_by` / `task_added_at`), and loses them when both ticks come off.
     */
    public function setOnSite(OpsJobItem $item, int $lineId, bool $stockTake, bool $checkExpired, User $by): void
    {
        if (! self::applies($item)) {
            throw new StockTakeRefused(__('Driver tasks are only for a Smart Freezer or CityBox chiller item with no Stock Action.'));
        }
        self::refuseOnePage($item);

        DB::transaction(function () use ($item, $lineId, $stockTake, $checkExpired, $by) {
            $locked = OpsJobItem::whereKey($item->id)->lockForUpdate()->firstOrFail();
            if ((string) $locked->status !== OpsJob::STATUS_PICKED) {
                throw new StockTakeRefused(__('SKUs can be added to the stock-take only while the item is Picked.'));
            }
            if ($locked->stocktake_confirmed_at !== null) {
                throw new StockTakeRefused(__('This stock-take was already confirmed. Undo it first to change the SKUs.'));
            }
            $line = $locked->opsJobItemChannels()->where('is_upcoming_product', false)->whereKey($lineId)->lockForUpdate()->first();
            if (! $line) {
                throw new StockTakeRefused(__('This SKU is not on the job item any more. Reload the page.'));
            }

            $byOffice = $line->task_added_by === null && $line->hasDriverTask();
            if ($byOffice && (($line->task_stock_take && ! $stockTake) || ($line->task_check_expired && ! $checkExpired))) {
                throw new StockTakeRefused(__('The office marked this SKU; its tasks cannot be taken off on site.'));
            }

            $line->forceFill(['task_stock_take' => $stockTake, 'task_check_expired' => $checkExpired]);
            if (! $byOffice) {
                $any = $stockTake || $checkExpired;
                $line->forceFill([
                    'task_added_by' => $any ? ($line->task_added_by ?? $by->id) : null,
                    'task_added_at' => $any ? ($line->task_added_at ?? Carbon::now()) : null,
                ]);
            }
            $line->save();
        });
    }

    /**
     * One page: ticks or unticks a whole basket (the 10 series, the 20 series …) while the item is Pending. Its one
     * tick is both tasks: the basket is tipped out, so it is counted and its expired / defect packs taken out together.
     */
    public function setBasketTasks(OpsJobItem $item, int $basket, bool $on): void
    {
        self::requireOnePage($item);

        DB::transaction(function () use ($item, $basket, $on) {
            $locked = OpsJobItem::whereKey($item->id)->lockForUpdate()->firstOrFail();
            if ((string) $locked->status !== OpsJob::STATUS_PENDING) {
                throw new StockTakeRefused(__('Driver tasks can only be changed while the item is Pending.'));
            }
            $this->basketLines($locked, $basket)->each(fn (OpsJobItemChannel $line) => $line->forceFill([
                'task_stock_take' => $on, 'task_check_expired' => $on, 'task_added_by' => null, 'task_added_at' => null,
            ])->save());
        });
    }

    /** One page: the driver adds a basket on site (item Picked), or takes off one added on site. The office's stay. */
    public function setBasketOnSite(OpsJobItem $item, int $basket, bool $on, User $by): void
    {
        self::requireOnePage($item);

        DB::transaction(function () use ($item, $basket, $on, $by) {
            $locked = OpsJobItem::whereKey($item->id)->lockForUpdate()->firstOrFail();
            if ((string) $locked->status !== OpsJob::STATUS_PICKED) {
                throw new StockTakeRefused(__('Baskets can be added to the stock-take only while the item is Picked.'));
            }
            $lines = $this->basketLines($locked, $basket);
            $byOffice = $lines->contains(fn (OpsJobItemChannel $l) => $l->hasDriverTask() && $l->task_added_by === null);
            if ($byOffice && ! $on) {
                throw new StockTakeRefused(__('The office marked this basket; it cannot be taken off on site.'));
            }
            $lines->reject(fn (OpsJobItemChannel $l) => $on && $l->task_stock_take && $l->task_check_expired)
                ->each(fn (OpsJobItemChannel $line) => $line->forceFill([
                    'task_stock_take' => $on, 'task_check_expired' => $on,
                    'task_added_by' => $on ? $by->id : null, 'task_added_at' => $on ? Carbon::now() : null,
                ])->save());
        });
    }

    /** A SKU added to the item (Add New SKU) joins its basket's tick, so a ticked basket is always counted whole. */
    public static function joinBasketTask(OpsJobItem $item, OpsJobItemChannel $line): void
    {
        $basket = FreezerBasket::of($line->vend_channel_code);
        if (! $item->usesOnePageStockIn() || ! self::applies($item) || $basket === null) {
            return;
        }
        $ticked = self::tickedLines($item)->contains(fn (OpsJobItemChannel $l) => FreezerBasket::of($l->vend_channel_code) === $basket);
        if ($ticked) {
            $line->forceFill(['task_stock_take' => true, 'task_check_expired' => true])->save();
        }
    }

    /** @return Collection<int, OpsJobItemChannel> the basket's lines, locked; refuses a basket the item does not carry */
    private function basketLines(OpsJobItem $locked, int $basket): Collection
    {
        $lines = $locked->opsJobItemChannels()->where('is_upcoming_product', false)->lockForUpdate()->get()
            ->filter(fn (OpsJobItemChannel $line) => FreezerBasket::of($line->vend_channel_code) === $basket)->values();
        if ($lines->isEmpty()) {
            throw new StockTakeRefused(__('This basket is not on the job item any more. Reload the page.'));
        }

        return $lines;
    }

    private static function requireOnePage(OpsJobItem $item): void
    {
        if (! $item->usesOnePageStockIn() || ! self::applies($item)) {
            throw new StockTakeRefused(__('Baskets are ticked only on a Smart Freezer item with no Stock Action. Reload the page.'));
        }
    }

    private static function refuseOnePage(OpsJobItem $item): void
    {
        if ($item->usesOnePageStockIn()) {
            throw new StockTakeRefused(__('This item is counted by basket, with Stock In. Reload the page.'));
        }
    }

    /** Clears every tick (a Stock Action was set on the item). */
    public static function clearTasks(OpsJobItem $item): void
    {
        $item->opsJobItemChannels()->update(['task_stock_take' => false, 'task_check_expired' => false]);
    }

    /**
     * Confirms the stock-take. $entries: one per ticked line —
     * [{id, system_qty, counted_qty (stock-take only), removed_qty (check only)}].
     *
     * @param  array<int, array{id:int, system_qty:int, counted_qty?:?int, removed_qty?:?int}>  $entries
     */
    public function confirm(OpsJobItem $item, array $entries, User $by): void
    {
        if (! self::applies($item)) {
            throw new StockTakeRefused(__('Driver tasks are only for a Smart Freezer or CityBox chiller item with no Stock Action.'));
        }
        self::refuseOnePage($item);

        DB::transaction(fn () => $this->confirmLocked(OpsJobItem::whereKey($item->id)->lockForUpdate()->firstOrFail(), $entries, $by));

        $this->afterLedgerChange($item->vend);
    }

    /**
     * The confirm itself, inside the caller's transaction, on an item row it already locked. The caller refreshes the
     * machine afterwards (confirm() above, or Stock In's own ledger move).
     *
     * @param  array<int, array{id:int, system_qty:int, counted_qty?:?int, removed_qty?:?int}>  $entries
     * @return array<int, int> line id => the SKU's qty after the count
     */
    public function confirmLocked(OpsJobItem $locked, array $entries, User $by): array
    {
        $vend = $locked->vend;
        $entries = collect($entries)->keyBy(fn ($e) => (int) ($e['id'] ?? 0));
        $qtyAfter = [];

        if ((string) $locked->status !== OpsJob::STATUS_PICKED) {
            throw new StockTakeRefused(__('The stock-take can only be confirmed while the item is Picked.'));
        }
        if ($locked->stocktake_confirmed_at !== null) {
            throw new StockTakeRefused(__('This stock-take was already confirmed. Reload the page.'));
        }

        $lines = self::tickedLines($locked)->load(['vendChannel', 'product:id,code,name']);
        if ($lines->isEmpty()) {
            throw new StockTakeRefused(__('No SKU is marked for a driver task.'));
        }
        if ($lines->pluck('id')->sort()->values()->all() !== $entries->keys()->sort()->values()->all()) {
            throw new StockTakeRefused(__('The marked SKUs changed since the page was opened. Reload the page.'));
        }

        $now = Carbon::now();
        foreach ($lines->sortBy('vend_channel_code') as $line) {
            $entry = $entries->get($line->id);
            $label = $line->vendChannel?->label ?? (string) $line->vend_channel_code;
            // Messages name the SKU as the driver sees it; the loss row keeps the position label.
            $sku = $line->product?->code ?: $label;
            $channel = $line->vend_channel_id
                ? VendChannel::whereKey($line->vend_channel_id)->where('vend_id', $vend->id)->lockForUpdate()->first()
                : null;
            if (! $channel) {
                throw new StockTakeRefused(__(':sku is no longer on the freezer. Reload the page.', ['sku' => $sku]));
            }

            $system = (int) $channel->qty;
            if ($system !== (int) ($entry['system_qty'] ?? -1)) {
                throw new StockTakeRefused(__(':sku changed from :from to :to since you opened the page (a sale). Check your count and confirm again.',
                    ['sku' => $sku, 'from' => (int) ($entry['system_qty'] ?? 0), 'to' => $system]));
            }

            $counted = $system;
            if ($line->task_stock_take) {
                $counted = $this->wholeNumber($entry['counted_qty'] ?? null, __('Stock-Take Qty for :sku', ['sku' => $sku]));
            } elseif (($entry['counted_qty'] ?? null) !== null && $entry['counted_qty'] !== '') {
                // A SKU ticked only for the check may carry a count too (Brian, 2026-12-02, job 61159: CC-02
                // read 0 in the system while expired packs sat in the basket, so Removed could only be 0).
                // The page sends it only when the driver changed it; otherwise counted = the system qty.
                $counted = $this->wholeNumber($entry['counted_qty'], __('Stock-Take Qty for :sku', ['sku' => $sku]));
            }
            $removed = 0;
            if ($line->task_check_expired) {
                $removed = $this->wholeNumber($entry['removed_qty'] ?? null, __('Removed qty for :sku', ['sku' => $sku]));
                if ($removed > $counted) {
                    throw new StockTakeRefused(__('Removed qty for :sku cannot be more than the :qty in the freezer.', ['sku' => $sku, 'qty' => $counted]));
                }
            }

            $after = $counted - $removed;
            if ($after !== $system) {
                // A plain update, as FreezerStockLedger moves it: no model hooks on a qty change.
                VendChannel::whereKey($channel->id)->update(['qty' => $after]);
                $this->recordQtyChange($vend->id, $channel, $label, $system, $after, $by);
            }

            $qtyAfter[$line->id] = $after;
            $line->forceFill([
                'stocktake_system_qty' => $system,
                'stocktake_counted_qty' => $line->task_stock_take || $counted !== $system ? $counted : null,
                'stocktake_removed_qty' => $line->task_check_expired ? $removed : null,
                'stocktake_applied_qty' => $after - $system,
            ])->save();

            $loss = ['ops_job_item_id' => $locked->id, 'ops_job_item_channel_id' => $line->id, 'vend_id' => $vend->id,
                'vend_channel_id' => $channel->id, 'product_id' => $channel->product_id ?? $line->product_id,
                'channel_label' => $label, 'user_id' => $by->id];
            if ($counted !== $system) {
                StockLossRecord::create($loss + ['reason' => StockLossRecord::REASON_COUNT_DIFF, 'qty' => $counted - $system]);
            }
            if ($removed > 0) {
                StockLossRecord::create($loss + ['reason' => StockLossRecord::REASON_EXPIRED_DEFECT, 'qty' => -$removed]);
            }
        }

        $locked->forceFill(['stocktake_confirmed_at' => $now, 'stocktake_confirmed_by' => $by->id])->save();

        return $qtyAfter;
    }

    /** Undoes a confirmed stock-take while the item is still Picked. */
    public function undo(OpsJobItem $item, User $by): void
    {
        if (! self::applies($item)) {
            throw new StockTakeRefused(__('Driver tasks are only for a Smart Freezer or CityBox chiller item with no Stock Action.'));
        }

        DB::transaction(fn () => $this->undoLocked(OpsJobItem::whereKey($item->id)->lockForUpdate()->firstOrFail(), $by));

        $this->afterLedgerChange($item->vend);
    }

    /** The undo itself, inside the caller's transaction, on an item row it already locked. */
    public function undoLocked(OpsJobItem $locked, User $by): void
    {
        $vend = $locked->vend;

        if ($locked->stocktake_confirmed_at === null) {
            throw new StockTakeRefused(__('There is no confirmed stock-take to undo. Reload the page.'));
        }
        if ((string) $locked->status !== OpsJob::STATUS_PICKED) {
            throw new StockTakeRefused(__('A stock-take can only be undone before Stock In. Undo Stock In first.'));
        }

        foreach ($locked->opsJobItemChannels()->whereNotNull('stocktake_system_qty')->with('vendChannel')->get() as $line) {
            $applied = (int) $line->stocktake_applied_qty;
            $channel = $line->vend_channel_id
                ? VendChannel::whereKey($line->vend_channel_id)->where('vend_id', $vend->id)->lockForUpdate()->first()
                : null;
            if ($channel && $applied !== 0) {
                $before = (int) $channel->qty;
                $after = max($before - $applied, 0);
                if ($after !== $before) {
                    VendChannel::whereKey($channel->id)->update(['qty' => $after]);
                    $this->recordQtyChange($vend->id, $channel, $line->vendChannel?->label ?? (string) $line->vend_channel_code, $before, $after, $by);
                }
            }
            $line->forceFill([
                'stocktake_system_qty' => null, 'stocktake_counted_qty' => null,
                'stocktake_removed_qty' => null, 'stocktake_applied_qty' => null,
            ])->save();
        }

        StockLossRecord::where('ops_job_item_id', $locked->id)->whereNull('reversed_at')
            ->update(['reversed_at' => Carbon::now(), 'reversed_by' => $by->id]);
        $locked->forceFill(['stocktake_confirmed_at' => null, 'stocktake_confirmed_by' => null])->save();
    }

    /**
     * The latest successful restock door-open for this item since it was picked. A freezer: an `unlock` from an
     * ops-job page (the command does not name the item; two items for one freezer on the same visit share it,
     * which is the same door). A CityBox chiller: any opened row of its door-open log (ops-job page, job page or
     * Settings — RestockVisitService::openDoor logs every one; the same physical visit whichever page opened it).
     *
     * @return array{by: ?string, at: string}|null
     */
    public static function doorOpened(OpsJobItem $item): ?array
    {
        if (! $item->vend_id || ! $item->picked_at) {
            return null;
        }
        if ($item->vend?->isSmartChiller()) {
            $open = CityboxDoorOpenLog::query()
                ->where('vend_id', $item->vend_id)
                ->where('result', CityboxDoorOpenLog::RESULT_OPENED)
                ->where('requested_at', '>=', $item->picked_at)
                ->latest('requested_at')
                ->with('user:id,name')
                ->first(['id', 'user_id', 'requested_at']);

            return $open ? ['by' => $open->user?->name, 'at' => $open->requested_at->format('j M H:i')] : null;
        }
        $command = FreezerControlCommand::query()
            ->where('vend_id', $item->vend_id)
            ->where('op', 'unlock')
            ->where('source', FreezerControlCommand::SOURCE_OPS_JOB)
            ->where('status', 'ok')
            ->where('created_at', '>=', $item->picked_at)
            ->latest('id')
            ->first(['requested_by_name', 'created_at', 'responded_at']);

        return $command ? [
            'by' => $command->requested_by_name,
            'at' => ($command->responded_at ?? $command->created_at)->format('j M H:i'),
        ] : null;
    }

    /**
     * Card holds on this freezer still waiting for the AI or a person. Deciding one later moves the
     * ledger again (FreezerStockLedger::followCharge / Adjust Qty), after the driver's count already saw
     * the real cabinet — the page warns, nothing is blocked (Brian, 2026-11-29).
     */
    public static function undecidedSales(OpsJobItem $item): int
    {
        if (! $item->vend_id) {
            return 0;
        }

        return CardPaymentIntent::query()
            ->where('vend_id', $item->vend_id)
            ->where('state', CardPaymentIntent::STATE_AWAITING_AI)
            ->where('created_at', '>=', Carbon::now()->subDays(7))
            ->count();
    }

    /**
     * When each SKU of the item last had each task done (Brian, 2026-12-01), shown beside its ticks so the
     * office sees how long ago a basket was counted. Derived, never stored: a task is done when a stock-take
     * that carried its tick was CONFIRMED (an undo clears the confirm, so it no longer counts), on this
     * freezer, at this basket code, for this SKU. It starts over when the basket held another SKU:
     *  - a completed visit (Stock In) whose line at that code named a different product, or
     *  - the SKU arriving on the machine again (`vend_product_arrivals`, a seed row is not an arrival).
     * Nothing found = null (a SKU never counted since it came to the basket, or the first Stock In).
     *
     * @return array<int, array{stock_take_at: ?string, stock_take_days: ?int, check_expired_at: ?string, check_expired_days: ?int}> keyed by ops_job_item_channel id
     */
    public static function lastDone(OpsJobItem $item): array
    {
        if (! $item->vend_id) {
            return [];
        }
        $lines = $item->opsJobItemChannels()->where('is_upcoming_product', false)
            ->get(['id', 'vend_channel_code', 'product_id']);
        if ($lines->isEmpty()) {
            return [];
        }

        $done = DB::table('ops_job_item_channels as c')
            ->join('ops_job_items as i', 'i.id', '=', 'c.ops_job_item_id')
            ->where('i.vend_id', $item->vend_id)
            ->whereNotNull('i.stocktake_confirmed_at')
            ->whereNotNull('c.stocktake_system_qty')
            ->where('c.is_upcoming_product', false)
            ->groupBy('c.vend_channel_code', 'c.product_id')
            ->selectRaw('c.vend_channel_code AS code, c.product_id,
                MAX(CASE WHEN c.task_stock_take = 1 THEN i.stocktake_confirmed_at END) AS stock_take_at,
                MAX(CASE WHEN c.task_check_expired = 1 THEN i.stocktake_confirmed_at END) AS check_expired_at')
            ->get();
        if ($done->isEmpty()) {
            return [];
        }

        // Latest completed visit per (code, product): another product at the code since = the basket changed SKU.
        $visits = DB::table('ops_job_item_channels as c')
            ->join('ops_job_items as i', 'i.id', '=', 'c.ops_job_item_id')
            ->where('i.vend_id', $item->vend_id)
            ->whereNotNull('i.completed_at')
            ->whereIn('c.vend_channel_code', $lines->pluck('vend_channel_code')->unique()->all())
            ->groupBy('c.vend_channel_code', 'c.product_id')
            ->selectRaw('c.vend_channel_code AS code, c.product_id, MAX(i.completed_at) AS at')
            ->get()
            ->groupBy('code');
        $arrivals = DB::table('vend_product_arrivals')
            ->where('vend_id', $item->vend_id)
            ->where('source', '!=', 'seed')
            ->whereIn('product_id', $lines->pluck('product_id')->filter()->unique()->all())
            ->pluck('arrived_at', 'product_id');

        $doneByKey = $done->keyBy(fn ($r) => $r->code.':'.$r->product_id);
        // The date only (Brian, 2026-12-02): the page shows "261129 (L2d)".
        $format = fn (?string $at) => $at ? Carbon::parse($at)->format('ymd') : null;
        // Whole calendar days since (0 = today): the page's hover text and its 30-day amber.
        $today = Carbon::today();
        $days = fn (?string $at) => $at ? (int) Carbon::parse($at)->startOfDay()->diffInDays($today) : null;

        $out = [];
        foreach ($lines as $line) {
            $row = $doneByKey->get($line->vend_channel_code.':'.$line->product_id);
            if (! $row) {
                continue;
            }
            $resetAt = collect($visits->get($line->vend_channel_code, []))
                ->filter(fn ($v) => (int) $v->product_id !== (int) $line->product_id)
                ->max('at');
            $arrived = $arrivals->get($line->product_id);
            if ($arrived && (! $resetAt || $arrived > $resetAt)) {
                $resetAt = $arrived;
            }
            $after = fn (?string $at) => $at && (! $resetAt || $at > $resetAt) ? $at : null;

            $stockTake = $after($row->stock_take_at);
            $checked = $after($row->check_expired_at);
            if ($stockTake || $checked) {
                $out[$line->id] = [
                    'stock_take_at' => $format($stockTake), 'stock_take_days' => $days($stockTake),
                    'check_expired_at' => $format($checked), 'check_expired_days' => $days($checked),
                ];
            }
        }

        return $out;
    }

    private function wholeNumber(mixed $value, string $what): int
    {
        if ($value === null || $value === '' || ! is_numeric($value) || (int) $value != $value) {
            throw new StockTakeRefused(__('Choose :what (0 if none).', ['what' => $what]));
        }
        $int = (int) $value;
        if ($int < 0 || $int > self::MAX_QTY) {
            throw new StockTakeRefused(__(':what must be between 0 and :max.', ['what' => $what, 'max' => self::MAX_QTY]));
        }

        return $int;
    }

    private function recordQtyChange(int $vendId, VendChannel $channel, string $label, int $before, int $after, User $by): void
    {
        VendChannelQtyAdjustment::create([
            'vend_id' => $vendId,
            'vend_channel_id' => $channel->id,
            'product_id' => $channel->product_id,
            'channel_label' => $label,
            'qty_before' => $before,
            'qty_after' => $after,
            'source' => VendChannelQtyAdjustment::SOURCE_OPS_JOB_STOCK_TAKE,
            'user_id' => $by->id,
        ]);
    }

    private function afterLedgerChange($vend): void
    {
        SaveVendChannelsJson::dispatch($vend->id)->onQueue('default');
        // A freezer's kiosk re-reads its menu stock. A chiller has no kiosk of ours: its new count reaches CityBox
        // with the Stock In push (before + refill, RestockVisitService::submitCount), from the qty set here.
        if ($vend->isSmartFreezer()) {
            FreezerStockLedger::nudgeMenu($vend);
        }
    }
}
