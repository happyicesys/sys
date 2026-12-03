<?php

namespace App\Http\Controllers\SmartFreezer;

use App\Http\Controllers\Controller;
use App\Models\OpsJob;
use App\Models\OpsJobItem;
use App\Services\Freezer\FreezerStockTake;
use App\Services\Freezer\StockTakeRefused;
use App\Support\FreezerBasket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Driver tasks on a Smart Freezer ops-job item (Daniel's spec v8): the office ticks them while Pending,
 * the driver confirms the stock-take on site. All rules are in FreezerStockTake.
 *
 *  - Ticks and Undo: Planner roles only (`update ops-job-driver-tasks`).
 *  - Confirm: driver-level, the Open Door rule — the job's assigned driver or `update operations`.
 */
class FreezerStockTakeController extends Controller
{
    use \App\Http\Controllers\Concerns\ScopesOpsJobToViewer;

    public function __construct()
    {
        $this->middleware('auth');
    }

    public function setTasks(Request $request, int $id, FreezerStockTake $stockTake): JsonResponse
    {
        $item = $this->freezerItem($id);
        abort_unless(FreezerStockTake::canPlan($request->user()), 403, __('Only office planners can mark driver tasks.'));

        $data = $request->validate([
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.id' => ['required', 'integer'],
            'lines.*.stock_take' => ['sometimes', 'boolean'],
            'lines.*.check_expired' => ['sometimes', 'boolean'],
        ]);

        return $this->run(fn () => $stockTake->setTasks($item, $data['lines']));
    }

    /** One page: one tick for a whole basket, office (Pending) or driver (Picked, on site). */
    public function setBasket(Request $request, int $id, FreezerStockTake $stockTake): JsonResponse
    {
        $item = $this->freezerItem($id);
        $user = $request->user();
        $data = $request->validate([
            'basket' => ['required', 'integer', 'between:1,'.FreezerBasket::COUNT],
            'on' => ['required', 'boolean'],
        ]);

        if ((string) $item->status === OpsJob::STATUS_PENDING) {
            abort_unless(FreezerStockTake::canPlan($user), 403, __('Only office planners can mark driver tasks.'));

            return $this->run(fn () => $stockTake->setBasketTasks($item, (int) $data['basket'], (bool) $data['on']));
        }

        $isDriver = $item->opsJob && (int) $item->opsJob->delivered_by === (int) $user->id;
        abort_unless($isDriver || $user->can('update operations') || FreezerStockTake::canPlan($user), 403,
            __('Only the assigned driver or an operations user can do this.'));

        return $this->run(fn () => $stockTake->setBasketOnSite($item, (int) $data['basket'], (bool) $data['on'], $user));
    }

    public function confirm(Request $request, int $id, FreezerStockTake $stockTake): JsonResponse
    {
        $item = $this->freezerItem($id);
        $user = $request->user();
        $isDriver = $item->opsJob && (int) $item->opsJob->delivered_by === (int) $user->id;
        abort_unless($isDriver || $user->can('update operations'), 403, __('Only the assigned driver or an operations user can do this.'));

        $data = $request->validate([
            'entries' => ['required', 'array', 'min:1'],
            'entries.*.id' => ['required', 'integer'],
            'entries.*.system_qty' => ['required', 'integer'],
            'entries.*.counted_qty' => ['nullable'],
            'entries.*.removed_qty' => ['nullable'],
        ]);

        return $this->run(fn () => $stockTake->confirm($item, $data['entries'], $user));
    }

    /** On site, once Picked: add a SKU to the stock-take / expiry check, or take off one added on site. */
    public function setOnSite(Request $request, int $id, FreezerStockTake $stockTake): JsonResponse
    {
        $item = $this->freezerItem($id);
        $user = $request->user();
        $isDriver = $item->opsJob && (int) $item->opsJob->delivered_by === (int) $user->id;
        abort_unless($isDriver || $user->can('update operations') || FreezerStockTake::canPlan($user), 403,
            __('Only the assigned driver or an operations user can do this.'));

        $data = $request->validate([
            'line_id' => ['required', 'integer'],
            'stock_take' => ['required', 'boolean'],
            'check_expired' => ['required', 'boolean'],
        ]);

        return $this->run(fn () => $stockTake->setOnSite($item, (int) $data['line_id'], (bool) $data['stock_take'], (bool) $data['check_expired'], $user));
    }

    public function undo(Request $request, int $id, FreezerStockTake $stockTake): JsonResponse
    {
        $item = $this->freezerItem($id);
        abort_unless(FreezerStockTake::canPlan($request->user()), 403, __('Only office planners can undo a stock-take.'));

        return $this->run(fn () => $stockTake->undo($item, $request->user()));
    }

    private function run(callable $action): JsonResponse
    {
        try {
            $action();
        } catch (StockTakeRefused $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true]);
    }

    private function freezerItem(int $id): OpsJobItem
    {
        $item = OpsJobItem::with(['vend', 'opsJob'])->findOrFail($id);
        // The job's operator is the tenancy boundary, as on every other ops-job route.
        $this->assertWithinViewerCeiling($item->opsJob);
        abort_unless($item->vend && $item->vend->isSkuStocked(), 422, __('Not a Smart Freezer or CityBox chiller item.'));

        return $item;
    }
}
