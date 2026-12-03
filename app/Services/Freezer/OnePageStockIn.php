<?php

namespace App\Services\Freezer;

use App\Models\OpsJob;
use App\Models\OpsJobItem;
use App\Models\User;
use App\Services\Citybox\RestockPhotoService;
use Illuminate\Validation\ValidationException;

/**
 * Stock In on a Smart Freezer item created since 2026-12-03 (Daniel + Brian's call that day, `OpsJobItem::
 * usesOnePageStockIn`): the driver counts the ticked baskets beside the Stock In figures, presses Stock In, adds the
 * AFTER photo in the confirm card and confirms once. The count, the refill and the status move together or not at all.
 *
 *  - There is no separate "Stock Take" step, so nothing is counted until Stock In; Undo Stock In takes back both.
 *  - The counting rules are FreezerStockTake's (the only writer of the count); this only joins it to Stock In.
 *  - An item created before, and every CityBox chiller item, keeps the old steps.
 */
class OnePageStockIn
{
    public function __construct(private FreezerStockTake $stockTake) {}

    /** Refuses a Stock In with no AFTER photo: the confirm card asks for it, every visit. */
    public function assertPhoto(OpsJobItem $item): void
    {
        if (! $this->isStockIn($item)) {
            return;
        }
        if (! $item->attachments()->where('type', OpsJobItem::PHOTO_RESTOCK_AFTER)->exists()) {
            throw ValidationException::withMessages(['after_photo' => __('Add the after restock photo first.')]);
        }
    }

    /**
     * Sets the counted baskets, inside Stock In's transaction and before its refill is added.
     *
     * @param  array<int, array<string, mixed>>  $entries  one per ticked line, as FreezerStockTake::confirm
     * @return array<int, int> line id => the SKU's qty after the count, before the refill
     */
    public function count(OpsJobItem $locked, array $entries, User $by): array
    {
        if (! $this->isStockIn($locked) || ! FreezerStockTake::hasTasks($locked)) {
            return [];
        }
        try {
            return $this->stockTake->confirmLocked($locked, $entries, $by);
        } catch (StockTakeRefused $e) {
            throw ValidationException::withMessages(['stock_take' => $e->getMessage()]);
        }
    }

    /** Undo Stock In: after the refill came back out, the count is put back too. */
    public function undo(OpsJobItem $locked, User $by): void
    {
        if ($locked->usesOnePageStockIn() && $locked->stocktake_confirmed_at !== null) {
            $this->stockTake->undoLocked($locked, $by);
        }
    }

    private function isStockIn(OpsJobItem $item): bool
    {
        return $item->usesOnePageStockIn() && (string) $item->status === OpsJob::STATUS_PICKED
            && RestockPhotoService::appliesTo($item->vend);
    }
}
