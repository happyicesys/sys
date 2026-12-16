<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ScopesOpsJobToViewer;
use App\Http\Resources\AddressResource;
use App\Http\Resources\OperatorResource;
use App\Http\Resources\OpsJobItemResource;
use App\Http\Resources\OpsJobResource;
use App\Http\Resources\UserResource;
use App\Http\Resources\VendResource;
use App\Jobs\SyncOpsJobTransactionCMS;
use App\Models\Address;
use App\Models\Operator;
use App\Models\OpsJob;
use App\Models\OpsJobItem;
use App\Models\OpsJobItemChannel;
use App\Models\OpsJobTask;
use App\Models\ProductLimit;
use App\Models\ProductMapping;
use App\Models\ProductMovement;
use App\Models\Scopes\OperatorVendFilterScope;
use App\Models\SellingPrice;
use App\Models\ServiceNotice;
use App\Models\StockCheck;
use App\Models\User;
use App\Models\Vend;
use App\Models\VendChannel;
use App\Models\VendChannelRecord;
use App\Services\MapService;
use App\Services\OpsJobService;
use App\Services\ProductMappingService;
use App\Services\RunningNumberService;
use App\Services\VendJobService;
use App\Support\OpsJobFrameQty;
use App\Support\OpsJobStopRegistry;
use App\Support\SiteSearch;
use App\Support\VendCode;
use App\Traits\GetUserTimezone;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class OpsJobController extends Controller
{
    use ScopesOpsJobToViewer;

    /**
     * Default "To Pick Qty" for a channel whose upcoming product replaces the
     * current one. Mirrored in resources/js/Pages/OpsJob/EditItem.vue
     * (UPCOMING_DEFAULT_PICKED_QTY) for the live/unfrozen path.
     */
    public const UPCOMING_DEFAULT_PICKED_QTY = 10;

    /**
     * Sort keys the item query in edit() can actually resolve — 'sequence' and
     * 'refillable_amount' are real ops_job_items columns, the rest are aliases
     * this method's own selectRaw() blocks define. Maintained by hand because
     * most of these are aliases, so no schema check can derive the list.
     *
     * NOT included, deliberately: 'acc_vend_transactions_amount' and
     * 'acc_vend_transactions_cash_amount'. Edit.vue offers headers for both
     * ("Stock-out (Transactions)" / "CashAmt$ (Trans)"), but those aliases are
     * only defined in index()'s per-job aggregate, never in this per-item
     * query — sorting on either raised a SQL error, i.e. a 500. Leaving them
     * out degrades those two headers to the default sequence order instead.
     * To make them sort for real, add the SUM() aliases to the selectRaw block
     * below and then add the keys here.
     */
    public const EDIT_SORT_KEYS = [
        'sequence',
        'delivery_postcode',
        'zone_name',
        'refillable_amount',
        'picked_amount',
        'stock_in_amount',
        'total_cash_amount',
        'total_cash_amount_from_vmc',
        'delta_cash_amount',
    ];

    use GetUserTimezone;

    protected $mapService;

    protected $opsJobService;

    protected $productMappingService;

    protected $runningNumberService;

    protected $vendJobService;

    public function __construct()
    {
        $this->middleware('auth');

        // Daily Jobs (audit M2-04). The `operations` tuple grants read / create /
        // update / delete to the same eleven roles (staff, driver, sup_driver,
        // picker, the operator_* roles, operator_3pl); only `admin-access` is
        // split off (no picker) and stays enforced in-body on renumberItems /
        // saveSequence. Drivers and pickers work every write route below daily,
        // so nothing here may require admin-access.
        $this->middleware(['permission:read operations'])
            ->only(['index', 'summary', 'edit', 'editItem', 'route', 'qtyList']);
        $this->middleware(['permission:create operations'])
            ->only(['store', 'assign', 'createItem', 'addChannel', 'create']);
        $this->middleware(['permission:update operations'])
            ->only([
                'update', 'updateJobStockAction', 'undoItemStatus', 'updateItem', 'batchUpdateItems',
                'updateItemRemarks', 'updateStockAction', 'undoStockAction', 'toggleIsIgnoreLimit',
                'syncCmsInvoices', 'syncInventory', 'confirmItem', 'verifyItem', 'saveItem',
                'uploadItemAttachments', 'itemCashCollected', 'undoItemCashCollected',
                'settleItemChannelError', 'renumberItems', 'saveSequence', 'sortItems',
                'complete', 'pick', 'deliver', 'createCmsEmptyInvoices',
            ]);
        // changeItemStatus is the item page's Cancel (99) / Delete (-1) button,
        // which OpsJob/EditItem.vue gates on `delete operations`.
        $this->middleware(['permission:delete operations'])
            ->only(['delete', 'deleteItem', 'deleteChannel', 'changeItemStatus']);

        $this->mapService = new MapService;
        $this->opsJobService = new OpsJobService;
        $this->productMappingService = new ProductMappingService;
        $this->runningNumberService = new RunningNumberService;
        $this->vendJobService = new VendJobService;
    }

    // ------------------------------------------------------------ tenancy

    /**
     * Pin the request's operators[] to the viewer's ceiling. A request filter
     * is a preference, not an entitlement (CLAUDE.md): a scoped viewer (anyone
     * outside operator 1) is always narrowed to their own operator no matter
     * what was posted; operator 1 keeps whatever the page chose. Mirrors
     * VendController::customerIndexAggregates.
     */
    private function pinOperatorsToViewer(Request $request): void
    {
        $viewerOperatorId = OperatorVendFilterScope::viewerOperatorId();

        if ($viewerOperatorId !== null) {
            $request->merge(['operators' => [$viewerOperatorId]]);
        }
    }

    // assertWithinViewerCeiling() / scopedOpsJob() live in ScopesOpsJobToViewer,
    // shared with the controllers of the stops that ride on a job.

    private function scopedOpsJobItem($id): OpsJobItem
    {
        $opsJobItem = OpsJobItem::findOrFail($id);
        $this->assertWithinViewerCeiling($opsJobItem->opsJob);

        return $opsJobItem;
    }

    private function scopedOpsJobItemChannel($id): OpsJobItemChannel
    {
        $opsJobItemChannel = OpsJobItemChannel::findOrFail($id);
        $this->assertWithinViewerCeiling($opsJobItemChannel->opsJob);

        return $opsJobItemChannel;
    }

    public function index(Request $request)
    {
        if (! $request->operators) {
            if (auth()->user()->operator->code == 'HIPL') {
                $request->merge([
                    'operators' => \App\Support\OperatorScope::defaultFilterIds(),
                ]);
            } else {
                $request->merge(['operators' => [auth()->user()->operator_id]]);
            }
        }
        $this->pinOperatorsToViewer($request);

        $request->merge([
            'numberPerPage' => $request->numberPerPage ? $request->numberPerPage : 100,
            'sortKey' => $request->sortKey ? $request->sortKey : 'date',
            'sortBy' => $request->sortBy ? $request->sortBy : false,
            'date_from' => $request->date_from ? Carbon::parse($request->date_from)->setTimezone($this->getUserTimezone())->startOfDay() : Carbon::today()->subDays(3)->setTimezone($this->getUserTimezone())->startOfDay(),
            'date_to' => $request->date_to ? Carbon::parse($request->date_to)->setTimezone($this->getUserTimezone())->endOfDay() : Carbon::today()->addWeek()->setTimezone($this->getUserTimezone())->endOfDay(),
        ]);

        // Note: drivers CAN see peers' jobs on the Daily Jobs (index) page.
        // The own-jobs-only restriction is intentionally applied on summary() only.

        $query = OpsJob::query()
            ->with(['createdBy', 'deliveredBy', 'operator', 'pickedBy', 'updatedBy']);

        // Apply filters
        $query->when($request->code, function ($query, $search) {
            $query->where('code', 'LIKE', "%{$search}%");
        })
            ->when($request->date_from, function ($query, $search) {
                $query->where('date', '>=', $search);
            })
            ->when($request->date_to, function ($query, $search) {
                $query->where('date', '<=', $search);
            })
            ->when($request->delivered_by, function ($query, $search) {
                $query->where('delivered_by', $search);
            })
            ->when($request->created_by, function ($query, $search) {
                $query->where('created_by', $search);
            })
            ->when($request->ops_job_item_ref_id, function ($query, $search) {
                $query->whereHas('opsJobItems', function ($query) use ($search) {
                    $query->where('id', $search - 25000);
                });
            })
            ->when($request->vend_code, function ($query, $search) {
                $query->whereHas('opsJobItems.vend', function ($query) use ($search) {
                    VendCode::whereLabels($query, [$search]);
                });
            })
            ->whereHas('deliveredBy', function ($query) use ($request) {
                $query->whereIn('operator_id', $request->operators);
            });

        // Sorting (standard columns)
        if (
            ! in_array($request->sortKey, [
                'ops_job_items_count',
                'ops_job_items_delivered_count',
                'ops_job_items_verified_count',
                'ops_job_items_delivered_count_percentage',
                'ops_job_items_verified_count_percentage',
                'total_cash_amount_from_vmc',
                'delta_cash_amount',
            ])
        ) {
            // A header whose figure is not an ops_jobs column (Total Cash Amount, picked / stock-in
            // totals …) sorts by date instead of failing the page with "Unknown column" (IDN, 2026-11-15).
            $column = in_array($request->sortKey, Schema::getColumnListing('ops_jobs'), true) ? $request->sortKey : 'date';
            $query->orderBy($column, filter_var($request->sortBy, FILTER_VALIDATE_BOOLEAN) ? 'asc' : 'desc');
        }

        // Paginate first to get the target IDs
        $opsJobs = $query->paginate($request->numberPerPage === 'All' ? 10000 : $request->numberPerPage)->withQueryString();
        $opsJobIds = $opsJobs->pluck('id')->toArray();

        if (! empty($opsJobIds)) {
            // 1. Item Stats Aggregation (Filtered by IDs)
            $itemStats = DB::table('ops_job_items')
                ->whereIn('ops_job_id', $opsJobIds)
                ->selectRaw('
                    ops_job_id,
                    COUNT(*) as ops_job_items_count,
                    SUM(CASE WHEN status >= ? AND status <> ? THEN 1 ELSE 0 END) as ops_job_items_delivered_count,
                    SUM(CASE WHEN picked_at IS NOT NULL THEN 1 ELSE 0 END) as ops_job_items_picked_count,
                    SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as ops_job_items_verified_count,
                    SUM(cash_amount) as total_cash_amount,
                    SUM(temp_cash_amount_from_vmc) as total_cash_amount_from_vmc,
                    SUM(cash_amount) - SUM(temp_cash_amount_from_vmc) as delta_cash_amount,
                    SUM(acc_total_amount) as acc_vend_transactions_amount,
                    SUM(acc_total_cash_amount) as acc_vend_transactions_cash_amount,
                    SUM(acc_total_cashless_amount) as acc_vend_transactions_cashless_amount,
                    SUM(acc_total_promo_amount) as acc_vend_transactions_promo_amount,
                    SUM(acc_total_count) as acc_vend_transactions_count,
                    SUM(CASE WHEN cms_transaction_id IS NOT NULL THEN 1 ELSE 0 END) as cms_transaction_count,
                    SUM(refillable_amount) as refillable_amount_frozen,
                    SUM(refillable_count) as refillable_count_frozen
                ', [OpsJob::STATUS_DELIVERED, OpsJob::STATUS_CANCELLED, OpsJob::STATUS_VERIFIED])
                ->groupBy('ops_job_id')
                ->get()
                ->keyBy('ops_job_id');

            // 2. Channel Stats Aggregation (Filtered by IDs)
            $channelStats = DB::table('ops_job_item_channels as ojic')
                ->join('ops_job_items as oji', 'ojic.ops_job_item_id', '=', 'oji.id')
                ->join('ops_jobs as oj', 'oji.ops_job_id', '=', 'oj.id')
                ->join('vend_channels as vc', 'ojic.vend_channel_id', '=', 'vc.id')
                ->leftJoin('products as p', 'vc.product_id', '=', 'p.id')
                ->leftJoin('unit_costs as uc', function ($join) {
                    $join->on('p.id', '=', 'uc.product_id')
                        ->where('uc.is_current', '=', true);
                })
                ->leftJoin(DB::raw('(
                    SELECT id, product_id, qty, date
                    FROM (
                        SELECT id, product_id, qty, date,
                            ROW_NUMBER() OVER (PARTITION BY product_id, date ORDER BY id DESC) as rn
                        FROM product_limits
                    ) pl_inner
                    WHERE rn = 1
                ) AS pl'), function ($join) {
                    $join->on('p.id', '=', 'pl.product_id')
                        ->on('pl.date', '=', 'oj.date');
                })
                ->whereIn('oji.ops_job_id', $opsJobIds)
                ->selectRaw('
                    oji.ops_job_id,
                    SUM(CASE WHEN oji.status >= ? THEN ojic.picked_qty * vc.amount ELSE 0 END) as picked_amount,
                    SUM(CASE WHEN oji.status >= ? THEN ojic.picked_qty ELSE 0 END) as picked_count,
                    SUM(CASE WHEN oji.status >= ? THEN ojic.picked_qty * COALESCE(uc.cost, 0) ELSE 0 END) as picked_cost,
                    SUM(CASE WHEN oji.status >= ? AND oji.status <> ? THEN ojic.actual_qty * vc.amount ELSE 0 END) as stock_in_amount,
                    SUM(CASE WHEN oji.status >= ? AND oji.status <> ? THEN ojic.actual_qty ELSE 0 END) as stock_in_count,
                    SUM(CASE WHEN oji.status >= ? AND oji.status <> ? THEN ojic.actual_qty * COALESCE(uc.cost, 0) ELSE 0 END) as stock_in_cost,
                    SUM(CASE WHEN (oji.status = 1 OR oji.refillable_amount IS NULL) AND p.is_available = 1 THEN GREATEST(
                        CASE
                            WHEN pl.id IS NOT NULL AND pl.qty < vc.capacity THEN (pl.qty - COALESCE(CASE WHEN oji.status >= 2 THEN COALESCE(ojic.picked_before_qty, ojic.qty, vc.qty) ELSE vc.qty END, 0))
                            ELSE (vc.capacity - COALESCE(CASE WHEN oji.status >= 2 THEN COALESCE(ojic.picked_before_qty, ojic.qty, vc.qty) ELSE vc.qty END, 0))
                        END, 0
                    ) ELSE 0 END * vc.amount) as live_refillable_amount,
                    SUM(CASE WHEN (oji.status = 1 OR oji.refillable_amount IS NULL) AND p.is_available = 1 THEN GREATEST(
                        CASE
                            WHEN pl.id IS NOT NULL AND pl.qty < vc.capacity THEN (pl.qty - COALESCE(CASE WHEN oji.status >= 2 THEN COALESCE(ojic.picked_before_qty, ojic.qty, vc.qty) ELSE vc.qty END, 0))
                            ELSE (vc.capacity - COALESCE(CASE WHEN oji.status >= 2 THEN COALESCE(ojic.picked_before_qty, ojic.qty, vc.qty) ELSE vc.qty END, 0))
                        END, 0
                    ) ELSE 0 END) as live_refillable_count
                ', [
                    OpsJob::STATUS_PICKED,
                    OpsJob::STATUS_PICKED,
                    OpsJob::STATUS_PICKED,
                    OpsJob::STATUS_DELIVERED,
                    OpsJob::STATUS_CANCELLED,
                    OpsJob::STATUS_DELIVERED,
                    OpsJob::STATUS_CANCELLED,
                    OpsJob::STATUS_DELIVERED,
                    OpsJob::STATUS_CANCELLED,
                ])
                ->where('vc.is_active', 1)
                ->where('vc.capacity', '>', 0)
                ->groupBy('oji.ops_job_id')
                ->get()
                ->keyBy('ops_job_id');

            // 3. Task Stats Aggregation (count, value sum in cents, qty sum, status counts + picked/completed amounts)
            $taskStats = DB::table('ops_job_tasks')
                ->whereIn('ops_job_id', $opsJobIds)
                ->selectRaw('
                    ops_job_id,
                    COUNT(*) as ops_job_tasks_count,
                    SUM(value) as tasks_value_sum,
                    SUM(COALESCE(qty, 0)) as tasks_qty_sum,
                    SUM(CASE WHEN status >= 2 THEN 1 ELSE 0 END) as tasks_picked_count,
                    SUM(CASE WHEN status >= 3 THEN 1 ELSE 0 END) as tasks_completed_count,
                    SUM(CASE WHEN status >= 2 THEN value ELSE 0 END) as tasks_picked_value,
                    SUM(CASE WHEN status >= 2 THEN COALESCE(qty, 0) ELSE 0 END) as tasks_picked_qty,
                    SUM(CASE WHEN status >= 3 THEN value ELSE 0 END) as tasks_completed_value,
                    SUM(CASE WHEN status >= 3 THEN COALESCE(qty, 0) ELSE 0 END) as tasks_completed_qty
                ')
                ->groupBy('ops_job_id')
                ->get()
                ->keyBy('ops_job_id');

            // 3b. Service notices + stock checks: stops with no pick step, so a
            // finished one counts as both picked and delivered (the progress bars
            // would otherwise never reach 100%); a cancelled one counts as nothing.
            $stopStats = collect([ServiceNotice::class, StockCheck::class])
                ->map(fn (string $model) => $model::query()
                    ->whereIn('ops_job_id', $opsJobIds)
                    ->where('status', '<>', $model::STATUS_CANCELLED)
                    ->selectRaw('ops_job_id, COUNT(*) as total, SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as done', [$model::STATUS_COMPLETED])
                    ->groupBy('ops_job_id')
                    ->get())
                ->flatten(1)
                ->groupBy('ops_job_id')
                ->map(fn ($rows) => (object) ['total' => (int) $rows->sum('total'), 'done' => (int) $rows->sum('done')]);

            // 4. Merge Data
            foreach ($opsJobs as $job) {
                $iStat = $itemStats->get($job->id);
                $cStat = $channelStats->get($job->id);
                $tStat = $taskStats->get($job->id);
                $sStat = $stopStats->get($job->id);

                $job->ops_job_tasks_count = (int) ($tStat?->ops_job_tasks_count ?? 0);
                $job->ops_job_items_count = ($iStat?->ops_job_items_count ?? 0) + $job->ops_job_tasks_count + ($sStat?->total ?? 0);
                $job->ops_job_items_delivered_count = ($iStat?->ops_job_items_delivered_count ?? 0) + (int) ($tStat?->tasks_completed_count ?? 0) + ($sStat?->done ?? 0);
                $job->ops_job_items_picked_count = ($iStat?->ops_job_items_picked_count ?? 0) + (int) ($tStat?->tasks_picked_count ?? 0) + ($sStat?->done ?? 0);
                $job->ops_job_items_verified_count = $iStat?->ops_job_items_verified_count ?? 0;
                $job->total_cash_amount = $iStat?->total_cash_amount ?? 0;
                $job->total_cash_amount_from_vmc = $iStat?->total_cash_amount_from_vmc ?? 0;
                $job->delta_cash_amount = $iStat?->delta_cash_amount ?? 0;
                $job->acc_vend_transactions_amount = $iStat?->acc_vend_transactions_amount ?? 0;
                $job->acc_vend_transactions_cash_amount = $iStat?->acc_vend_transactions_cash_amount ?? 0;
                $job->acc_vend_transactions_cashless_amount = $iStat?->acc_vend_transactions_cashless_amount ?? 0;
                $job->acc_vend_transactions_promo_amount = $iStat?->acc_vend_transactions_promo_amount ?? 0;
                $job->acc_vend_transactions_count = $iStat?->acc_vend_transactions_count ?? 0;
                $job->cms_transaction_count = $iStat?->cms_transaction_count ?? 0;

                // refillable_amount is in cents; tasks.value is also stored in cents
                $job->refillable_amount = ($iStat?->refillable_amount_frozen ?? 0) + ($cStat?->live_refillable_amount ?? 0) + ($tStat?->tasks_value_sum ?? 0);
                $job->refillable_count = ($iStat?->refillable_count_frozen ?? 0) + ($cStat?->live_refillable_count ?? 0) + ($tStat?->tasks_qty_sum ?? 0);

                // Picked: add task picked value+qty (status >= 2)
                $job->picked_amount = ($cStat?->picked_amount ?? 0) + (int) ($tStat?->tasks_picked_value ?? 0);
                $job->picked_count = ($cStat?->picked_count ?? 0) + (int) ($tStat?->tasks_picked_qty ?? 0);
                $job->picked_cost = $cStat?->picked_cost ?? 0;

                // Stock-in: add task completed value+qty (status >= 3)
                $job->stock_in_amount = ($cStat?->stock_in_amount ?? 0) + (int) ($tStat?->tasks_completed_value ?? 0);
                $job->stock_in_count = ($cStat?->stock_in_count ?? 0) + (int) ($tStat?->tasks_completed_qty ?? 0);
                $job->stock_in_cost = $cStat?->stock_in_cost ?? 0;

                // Percentages
                $job->ops_job_items_picked_count_percentage = $job->ops_job_items_count > 0
                    ? ($job->ops_job_items_picked_count / $job->ops_job_items_count) * 100
                    : 0;
                $job->ops_job_items_delivered_count_percentage = $job->ops_job_items_count > 0
                    ? ($job->ops_job_items_delivered_count / $job->ops_job_items_count) * 100
                    : 0;
                $job->ops_job_items_verified_count_percentage = $job->ops_job_items_count > 0
                    ? ($job->ops_job_items_verified_count / $job->ops_job_items_count) * 100
                    : 0;
                // API Invoice % — tasks cannot have API invoices, so use items-only delivered count as denominator
                $itemsOnlyDeliveredCount = $iStat?->ops_job_items_delivered_count ?? 0;
                $job->cms_transaction_percentage = $itemsOnlyDeliveredCount > 0
                    ? ($job->cms_transaction_count / $itemsOnlyDeliveredCount) * 100
                    : 0;
            }

            // Sorting for aggregated columns (after data is merged)
            if (
                in_array($request->sortKey, [
                    'ops_job_items_count',
                    'ops_job_items_delivered_count',
                    'ops_job_items_verified_count',
                    'ops_job_items_delivered_count_percentage',
                    'ops_job_items_verified_count_percentage',
                    'total_cash_amount_from_vmc',
                    'delta_cash_amount',
                ])
            ) {
                $opsJobs->getCollection()->sortBy(
                    $request->sortKey,
                    SORT_REGULAR,
                    filter_var($request->sortBy, FILTER_VALIDATE_BOOLEAN) ? false : true // true for descending
                );
            }
        }

        return Inertia::render('OpsJob/Index', [
            'operatorOptions' => OperatorResource::collection(
                Operator::orderBy('name')->get()
            ),
            'opsJobs' => OpsJobResource::collection(
                $opsJobs
            ),
            'userOptions' => UserResource::collection(
                User::orderBy('name')
                    ->get()
            ),
        ]);
    }

    public function summary(Request $request)
    {
        $isDriver = auth()->user()->isDriver();

        if (! $request->operators) {
            if (auth()->user()->operator->code == 'HIPL') {
                $request->merge([
                    'operators' => \App\Support\OperatorScope::defaultFilterIds(),
                ]);
            } else {
                $request->merge(['operators' => [auth()->user()->operator_id]]);
            }
        }
        $this->pinOperatorsToViewer($request);

        $request->merge([
            'date_from' => $request->date_from ? Carbon::parse($request->date_from)->setTimezone($this->getUserTimezone())->startOfDay() : Carbon::today()->subDays(7)->setTimezone($this->getUserTimezone())->startOfDay(),
            'date_to' => $request->date_to ? Carbon::parse($request->date_to)->setTimezone($this->getUserTimezone())->endOfDay() : Carbon::today()->subDays(1)->setTimezone($this->getUserTimezone())->endOfDay(),
        ]);

        if ($isDriver) {
            $request->merge([
                'delivered_by' => auth()->id(),
            ]);
        }

        // Base query for filtering
        $query = OpsJob::query();

        // Apply filters
        $query->when($request->date_from, function ($query, $search) {
            $query->where('date', '>=', $search);
        })
            ->when($request->date_to, function ($query, $search) {
                $query->where('date', '<=', $search);
            })
            ->when($request->delivered_by, function ($query, $search) {
                if (is_array($search)) {
                    $query->whereIn('delivered_by', $search);
                } else {
                    $query->where('delivered_by', $search);
                }
            })
            ->whereHas('deliveredBy', function ($query) use ($request) {
                $query->whereIn('operator_id', $request->operators);
            });

        $opsJobIds = $query->pluck('id')->toArray();

        // Retrieve raw ops jobs to group by delivered_by
        $opsJobsAll = $query->with('deliveredBy')->get();
        $groupedOpsJobs = $opsJobsAll->groupBy('delivered_by');

        $summaries = collect();

        if (! empty($opsJobIds)) {
            // 1. Item Stats Aggregation
            $itemStats = DB::table('ops_job_items')
                ->whereIn('ops_job_id', $opsJobIds)
                ->selectRaw('
                    ops_job_id,
                    COUNT(*) as ops_job_items_count,
                    SUM(CASE WHEN status >= ? AND status <> ? THEN 1 ELSE 0 END) as ops_job_items_delivered_count,
                    SUM(CASE WHEN picked_at IS NOT NULL THEN 1 ELSE 0 END) as ops_job_items_picked_count,
                    SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as ops_job_items_verified_count,
                    SUM(cash_amount) as total_cash_amount,
                    SUM(temp_cash_amount_from_vmc) as total_cash_amount_from_vmc,
                    SUM(cash_amount) - SUM(temp_cash_amount_from_vmc) as delta_cash_amount,
                    SUM(acc_total_amount) as acc_vend_transactions_amount,
                    SUM(acc_total_cash_amount) as acc_vend_transactions_cash_amount,
                    SUM(acc_total_cashless_amount) as acc_vend_transactions_cashless_amount,
                    SUM(acc_total_promo_amount) as acc_vend_transactions_promo_amount,
                    SUM(acc_total_count) as acc_vend_transactions_count,
                    SUM(CASE WHEN cms_transaction_id IS NOT NULL THEN 1 ELSE 0 END) as cms_transaction_count,
                    SUM(refillable_amount) as refillable_amount_frozen,
                    SUM(refillable_count) as refillable_count_frozen
                ', [OpsJob::STATUS_DELIVERED, OpsJob::STATUS_CANCELLED, OpsJob::STATUS_VERIFIED])
                ->groupBy('ops_job_id')
                ->get()
                ->keyBy('ops_job_id');

            // 2. Channel Stats Aggregation
            $channelStats = DB::table('ops_job_item_channels as ojic')
                ->join('ops_job_items as oji', 'ojic.ops_job_item_id', '=', 'oji.id')
                ->join('ops_jobs as oj', 'oji.ops_job_id', '=', 'oj.id')
                ->join('vend_channels as vc', 'ojic.vend_channel_id', '=', 'vc.id')
                ->leftJoin('products as p', 'vc.product_id', '=', 'p.id')
                ->leftJoin('unit_costs as uc', function ($join) {
                    $join->on('p.id', '=', 'uc.product_id')
                        ->where('uc.is_current', '=', true);
                })
                ->leftJoin(DB::raw('(
                    SELECT id, product_id, qty, date
                    FROM (
                        SELECT id, product_id, qty, date,
                            ROW_NUMBER() OVER (PARTITION BY product_id, date ORDER BY id DESC) as rn
                        FROM product_limits
                    ) pl_inner
                    WHERE rn = 1
                ) AS pl'), function ($join) {
                    $join->on('p.id', '=', 'pl.product_id')
                        ->on('pl.date', '=', 'oj.date');
                })
                ->whereIn('oji.ops_job_id', $opsJobIds)
                ->selectRaw('
                    oji.ops_job_id,
                    SUM(CASE WHEN oji.status >= ? THEN ojic.picked_qty * vc.amount ELSE 0 END) as picked_amount,
                    SUM(CASE WHEN oji.status >= ? THEN ojic.picked_qty ELSE 0 END) as picked_count,
                    SUM(CASE WHEN oji.status >= ? THEN ojic.picked_qty * COALESCE(uc.cost, 0) ELSE 0 END) as picked_cost,
                    SUM(CASE WHEN oji.status >= ? AND oji.status <> ? THEN ojic.actual_qty * vc.amount ELSE 0 END) as stock_in_amount,
                    SUM(CASE WHEN oji.status >= ? AND oji.status <> ? THEN ojic.actual_qty ELSE 0 END) as stock_in_count,
                    SUM(CASE WHEN oji.status >= ? AND oji.status <> ? THEN ojic.actual_qty * COALESCE(uc.cost, 0) ELSE 0 END) as stock_in_cost,
                    SUM(CASE WHEN (oji.status = 1 OR oji.refillable_amount IS NULL) AND p.is_available = 1 THEN GREATEST(
                        CASE
                            WHEN pl.id IS NOT NULL AND pl.qty < vc.capacity THEN (pl.qty - COALESCE(CASE WHEN oji.status >= 2 THEN COALESCE(ojic.picked_before_qty, ojic.qty, vc.qty) ELSE vc.qty END, 0))
                            ELSE (vc.capacity - COALESCE(CASE WHEN oji.status >= 2 THEN COALESCE(ojic.picked_before_qty, ojic.qty, vc.qty) ELSE vc.qty END, 0))
                        END, 0
                    ) ELSE 0 END * vc.amount) as live_refillable_amount,
                    SUM(CASE WHEN (oji.status = 1 OR oji.refillable_amount IS NULL) AND p.is_available = 1 THEN GREATEST(
                        CASE
                            WHEN pl.id IS NOT NULL AND pl.qty < vc.capacity THEN (pl.qty - COALESCE(CASE WHEN oji.status >= 2 THEN COALESCE(ojic.picked_before_qty, ojic.qty, vc.qty) ELSE vc.qty END, 0))
                            ELSE (vc.capacity - COALESCE(CASE WHEN oji.status >= 2 THEN COALESCE(ojic.picked_before_qty, ojic.qty, vc.qty) ELSE vc.qty END, 0))
                        END, 0
                    ) ELSE 0 END) as live_refillable_count
                ', [
                    OpsJob::STATUS_PICKED,
                    OpsJob::STATUS_PICKED,
                    OpsJob::STATUS_PICKED,
                    OpsJob::STATUS_DELIVERED,
                    OpsJob::STATUS_CANCELLED,
                    OpsJob::STATUS_DELIVERED,
                    OpsJob::STATUS_CANCELLED,
                    OpsJob::STATUS_DELIVERED,
                    OpsJob::STATUS_CANCELLED,
                ])
                ->where('vc.is_active', 1)
                ->where('vc.capacity', '>', 0)
                ->groupBy('oji.ops_job_id')
                ->get()
                ->keyBy('ops_job_id');

            foreach ($groupedOpsJobs as $deliveryById => $jobs) {
                $summary = [
                    'id' => $deliveryById, // Use delivery_by ID as referencing key
                    'delivered_by' => $jobs->first()->deliveredBy,
                    'job_count' => $jobs->count(),
                    'ops_job_items_count' => 0,
                    'ops_job_items_delivered_count' => 0,
                    'ops_job_items_picked_count' => 0,
                    'ops_job_items_verified_count' => 0,
                    'total_cash_amount' => 0,
                    'total_cash_amount_from_vmc' => 0,
                    'delta_cash_amount' => 0,
                    'acc_vend_transactions_amount' => 0,
                    'acc_vend_transactions_cash_amount' => 0,
                    'acc_vend_transactions_count' => 0,
                    'cms_transaction_count' => 0,
                    'refillable_amount' => 0,
                    'refillable_count' => 0,
                    'picked_amount' => 0,
                    'picked_count' => 0,
                    'picked_cost' => 0,
                    'stock_in_amount' => 0,
                    'stock_in_count' => 0,
                    'stock_in_cost' => 0,
                ];

                foreach ($jobs as $job) {
                    $iStat = $itemStats->get($job->id);
                    $cStat = $channelStats->get($job->id);

                    // Accumulate stats
                    $summary['ops_job_items_count'] += $iStat?->ops_job_items_count ?? 0;
                    $summary['ops_job_items_delivered_count'] += $iStat?->ops_job_items_delivered_count ?? 0;
                    $summary['ops_job_items_picked_count'] += $iStat?->ops_job_items_picked_count ?? 0;
                    $summary['ops_job_items_verified_count'] += $iStat?->ops_job_items_verified_count ?? 0;
                    $summary['total_cash_amount'] += $iStat?->total_cash_amount ?? 0;
                    $summary['total_cash_amount_from_vmc'] += $iStat?->total_cash_amount_from_vmc ?? 0;
                    $summary['delta_cash_amount'] += $iStat?->delta_cash_amount ?? 0;
                    $summary['acc_vend_transactions_amount'] += $iStat?->acc_vend_transactions_amount ?? 0;
                    $summary['acc_vend_transactions_cash_amount'] += $iStat?->acc_vend_transactions_cash_amount ?? 0;
                    $summary['acc_vend_transactions_count'] += $iStat?->acc_vend_transactions_count ?? 0;
                    $summary['cms_transaction_count'] += $iStat?->cms_transaction_count ?? 0;

                    $summary['refillable_amount'] += ($iStat?->refillable_amount_frozen ?? 0) + ($cStat?->live_refillable_amount ?? 0);
                    $summary['refillable_count'] += ($iStat?->refillable_count_frozen ?? 0) + ($cStat?->live_refillable_count ?? 0);
                    $summary['picked_amount'] += $cStat?->picked_amount ?? 0;
                    $summary['picked_count'] += $cStat?->picked_count ?? 0;
                    $summary['picked_cost'] += $cStat?->picked_cost ?? 0;
                    $summary['stock_in_amount'] += $cStat?->stock_in_amount ?? 0;
                    $summary['stock_in_count'] += $cStat?->stock_in_count ?? 0;
                    $summary['stock_in_cost'] += $cStat?->stock_in_cost ?? 0;
                }

                // Calculate percentages
                $summary['ops_job_items_picked_count_percentage'] = $summary['ops_job_items_count'] > 0
                    ? ($summary['ops_job_items_picked_count'] / $summary['ops_job_items_count']) * 100
                    : 0;
                $summary['ops_job_items_delivered_count_percentage'] = $summary['ops_job_items_count'] > 0
                    ? ($summary['ops_job_items_delivered_count'] / $summary['ops_job_items_count']) * 100
                    : 0;
                $summary['ops_job_items_verified_count_percentage'] = $summary['ops_job_items_count'] > 0
                    ? ($summary['ops_job_items_verified_count'] / $summary['ops_job_items_count']) * 100
                    : 0;
                $summary['cms_transaction_percentage'] = $summary['ops_job_items_delivered_count'] > 0
                    ? ($summary['cms_transaction_count'] / $summary['ops_job_items_delivered_count']) * 100
                    : 0;

                // Conversion from cents to dollars (or base currency)
                $summary['total_cash_amount'] /= 100;
                $summary['total_cash_amount_from_vmc'] /= 100;
                $summary['delta_cash_amount'] /= 100;
                $summary['acc_vend_transactions_amount'] /= 100;
                $summary['acc_vend_transactions_cash_amount'] /= 100;
                $summary['refillable_amount'] /= 100;
                $summary['picked_amount'] /= 100;
                $summary['picked_cost'] /= 100;
                $summary['stock_in_amount'] /= 100;
                $summary['stock_in_cost'] /= 100;

                $summaries->push($summary);
            }
        }

        $summaries = $summaries->sortBy(function ($summary) {
            return $summary['delivered_by'] ? $summary['delivered_by']->name : 'Unassigned';
        });

        return Inertia::render('OpsJob/Summary', [
            'operatorOptions' => OperatorResource::collection(
                Operator::orderBy('name')->get()
            ),
            'summaries' => $summaries->values(),
            'userOptions' => UserResource::collection(
                User::when($isDriver, function ($q) {
                    $q->where('id', auth()->id());
                })
                    ->orderBy('name')
                    ->get()
            ),
        ]);
    }

    public function confirmItem(Request $request, $id)
    {
        // What the person pressed is the status the page was on, i.e. the status this request read.
        $scoped = $this->scopedOpsJobItem($id);
        $seen = (string) $scoped->status;

        // Smart Freezer Driver tasks: Stock In waits for the confirmed stock-take (spec v8 R13/R14).
        if (\App\Services\Freezer\FreezerStockTake::blocksStockIn($scoped)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'stock_take' => __('Confirm the stock-take first: the office marked SKUs to count or check.'),
            ]);
        }

        // Smart Freezer, one page: the confirm card's after photo comes before Stock In.
        $onePage = app(\App\Services\Freezer\OnePageStockIn::class);
        $onePage->assertPhoto($scoped);

        // A double tap on a slow link (or a retry) sends this twice. The branch is one transaction
        // that claims the item under a row lock, AT the status this request saw (audit STK-01): the
        // second request waits, then finds the status already moved and does nothing — no second
        // relative Stock In on a freezer's ledger, no second warehouse "picked" movement, and never
        // a second "Picked" tap turning into a Stock In. Calls that leave the database (CityBox,
        // MQTT, queued jobs) run after commit.
        DB::transaction(function () use ($request, $id, $seen, $onePage) {
            $opsJobItem = OpsJobItem::whereKey($id)->lockForUpdate()->firstOrFail();
            if ((string) $opsJobItem->status === $seen) {
                // The counted baskets first, so the refill lands on the count and each line's qty is the count.
                $counted = $onePage->count($opsJobItem, (array) $request->input('stock_take_entries', []), $request->user());
                if ($counted !== []) {
                    $request->merge(['channels' => collect((array) $request->channels)
                        ->map(fn ($line) => isset($counted[(int) ($line['id'] ?? 0)]) ? ['qty' => $counted[(int) $line['id']]] + $line : $line)
                        ->all()]);
                }
                $this->confirmItemLocked($request, $opsJobItem);
            }
        });

        return redirect()->back();
    }

    private function confirmItemLocked(Request $request, OpsJobItem $opsJobItem): void
    {
        switch ($opsJobItem->status) {
            case 1:
                $stats = DB::table('ops_job_item_channels as ojic')
                    ->join('ops_jobs as oj', 'oj.id', '=', DB::raw($opsJobItem->ops_job_id))
                    ->join('vend_channels as vc', 'ojic.vend_channel_id', '=', 'vc.id')
                    ->leftJoin('products as p', 'vc.product_id', '=', 'p.id')
                    ->leftJoin(DB::raw('(
                        SELECT id, product_id, qty, date
                        FROM (
                            SELECT id, product_id, qty, date,
                                ROW_NUMBER() OVER (PARTITION BY product_id, date ORDER BY id DESC) as rn
                            FROM product_limits
                        ) pl_inner
                        WHERE rn = 1
                    ) AS pl'), function ($join) {
                        $join->on('p.id', '=', 'pl.product_id')
                            ->on('pl.date', '=', 'oj.date');
                    })
                    ->where('ojic.ops_job_item_id', $opsJobItem->id)
                    ->selectRaw('
                        SUM(CASE WHEN p.is_available = 1 THEN GREATEST(CASE WHEN pl.id AND pl.qty < vc.capacity THEN (pl.qty - COALESCE(vc.qty, 0)) ELSE (vc.capacity - COALESCE(vc.qty, 0)) END, 0) ELSE 0 END * vc.amount) as refillable_amount,
                        SUM(CASE WHEN p.is_available = 1 THEN GREATEST(CASE WHEN pl.id AND pl.qty < vc.capacity THEN (pl.qty - COALESCE(vc.qty, 0)) ELSE (vc.capacity - COALESCE(vc.qty, 0)) END, 0) ELSE 0 END) as refillable_count
                    ')->first();

                $opsJobItem->update([
                    'status' => OpsJob::STATUS_PICKED,
                    'picked_by' => auth()->id(),
                    'picked_at' => Carbon::now(),
                    'undo_picked_at' => null,
                    'undo_picked_by' => null,
                    'refillable_amount' => $stats ? $stats->refillable_amount : 0,
                    'refillable_count' => $stats ? $stats->refillable_count : 0,
                ]);

                $isAutoPickAction = $opsJobItem->isAutoPickAction();

                if ($isAutoPickAction) {
                    // For return_stock, onsite_adjustment and melted_stock, no warehouse picking is needed.
                    // Set all channel picked_qty to 0 and move straight to Picked.
                    $opsJobItem->opsJobItemChannels()->update([
                        'picked_before_qty' => DB::raw('qty'),
                        'picked_qty' => 0,
                        'saved_picked_qty' => 0,
                    ]);
                } elseif ($request->channels) {
                    foreach ($request->channels as $channel) {
                        $opsJobItemChannel = $opsJobItem->opsJobItemChannels->where('id', $channel['id'])->first();
                        $opsJobItemChannel->update([
                            'picked_before_qty' => $channel['qty'],
                            'picked_qty' => $channel['picked'],
                            'qty' => $channel['qty'],
                            'saved_picked_qty' => $channel['picked'],
                        ]);

                        if ($channel['picked'] != 0) {
                            ProductMovement::create([
                                'product_id' => $opsJobItemChannel->product_id,
                                'type' => ProductMovement::TYPE_PICKED,
                                'qty' => -1 * $channel['picked'],
                                'operator_id' => $opsJobItem->opsJob->operator_id,
                                'user_id' => auth()->id(),
                                // 'remarks' => $opsJobItem->id + 25000,
                                'batch_number' => $opsJobItem->id + 25000,
                                'created_at' => Carbon::now(),
                                'updated_at' => Carbon::now(),
                            ]);
                        }
                    }
                }
                break;
            case 2:
                $opsJobItem->update([
                    'status' => OpsJob::STATUS_DELIVERED,
                    'completed_by' => auth()->id(),
                    'completed_at' => Carbon::now(),
                    'cash_amount' => $request->cash_amount,
                    'cashless_amount' => $request->cashless_amount,
                    'temp_cash_amount_from_vmc' => $request->temp_cash_amount_from_vmc,
                    'undo_completed_at' => null,
                    'undo_completed_by' => null,
                ]);

                // A mapping swap is due whenever this item is an "implement new
                // mapping" stock action, OR (legacy) it has upcoming-product
                // channels staged. Relying ONLY on staged upcoming channels
                // missed the cases where the new mapping merely removes or adds
                // channels (no in-place product swap) — applyNewMappingToItem()
                // only stages is_upcoming_product rows for slots whose product
                // changes, so a remove-only/add-only mapping staged nothing and
                // the swap silently never happened on delivery.
                $hasMappingChange = $opsJobItem->stock_action_type === 'implement_new_mapping'
                    || $opsJobItem->opsJobItemChannels()->where('is_upcoming_product', true)->exists();

                if ($request->channels) {
                    foreach ($request->channels as $channel) {
                        $opsJobItemChannel = $opsJobItem->opsJobItemChannels->where('id', $channel['id'])->first();
                        $opsJobItemChannel->update([
                            'actual_before_qty' => $channel['qty'],
                            'actual_qty' => $channel['refill'],
                            'capacity' => $channel['capacity'],
                            'qty' => $channel['qty'],
                        ]);
                    }
                }

                // Machine-type ↔ mapping guard, resolved BEFORE any swap side effect: never
                // advance a vend onto a mapping built for a different machine kind (a vending
                // planogram on a smart freezer renders every product "Not Available" in the
                // APK), and never run the old-stock auto-return below for a swap that is about
                // to be vetoed — otherwise inventory gets credited for a swap that never
                // happens. Deliberately skip + log instead of throwing — this runs inside a
                // driver's job completion, which must not fail over a back-office binding
                // mistake. The vend's own queued upcoming is cleared on veto (mirroring
                // replaceProductMapping's drop) so the next job does not repeat the half-swap;
                // ops re-queues a correct mapping in Setting/Edit.
                $swapVetoed = false;
                $vend = $opsJobItem->vend;
                $currentMapping = $vend ? $vend->productMapping : null;
                $targetMappingId = $vend
                    ? ($vend->upcoming_product_mapping_id
                        ?: ($currentMapping ? $currentMapping->upcoming_product_mapping_id : null))
                    : null;
                if ($targetMappingId && ! Vend::mappingMatchesMachineType(
                    ProductMapping::withoutGlobalScopes()->find($targetMappingId),
                    $vend->machine_type
                )) {
                    Log::warning('OpsJob changeover: skipped mapping advance (machine-type mismatch)', [
                        'vend_id' => $vend->id,
                        'vend_machine_type' => $vend->machine_type,
                        'target_product_mapping_id' => $targetMappingId,
                        'ops_job_item_id' => $opsJobItem->id,
                    ]);
                    if ($vend->upcoming_product_mapping_id == $targetMappingId) {
                        $vend->update(['upcoming_product_mapping_id' => null]);
                    }
                    $targetMappingId = null;
                    $swapVetoed = true;
                }

                // Enforce the auto-return of the OLD product's remaining machine
                // stock on an "implement new mapping" swap, so it never depends on
                // the operator remembering to key a negative Stock In (which was
                // done inconsistently -> old stock silently never returned, CMS
                // inventory never credited). Runs BEFORE the mapping is advanced.
                if ($opsJobItem->stock_action_type === 'implement_new_mapping' && ! $swapVetoed) {
                    $this->enforceMappingSwapReturns($opsJobItem, $targetMappingId);
                }

                // Smart Freezer: mark1 is the only source of its stock. Set each SKU to what the
                // driver left in the cabinet — after the swap returns above adjusted the refill of
                // leaving SKUs, before FreezerChannelSync below carries qty across the new mapping.
                app(\App\Services\Freezer\FreezerStockLedger::class)->stockIn($opsJobItem);

                if ($hasMappingChange && $vend) {
                    // Only advance once the upcoming mapping's declared start
                    // date is effective (no start date => always effective).
                    // Mirrors the gating in applyNewMappingToItem(), so we
                    // never swap ahead of a future-dated mapping change.
                    $isEffective = ! $currentMapping || $currentMapping->isUpcomingMappingEffective();
                    if ($isEffective && $targetMappingId) {
                        $vend->update([
                            'product_mapping_id' => $targetMappingId,
                            'upcoming_product_mapping_id' => null,
                            'binded_at' => Carbon::now(),
                        ]);
                        $vend->refresh();
                    }
                }

                // Auto push product info to machine if implement_new_mapping — after commit: these
                // reach CityBox / the broker / the queue, and must read the committed mapping.
                if ($opsJobItem->stock_action_type === 'implement_new_mapping') {
                    DB::afterCommit(fn () => $this->pushMappingChangeover($opsJobItem));
                }

                if ($opsJobItem->refillable_amount === null || $opsJobItem->refillable_count === null) {
                    $stats = DB::table('ops_job_item_channels as ojic')
                        ->join('ops_jobs as oj', 'oj.id', '=', DB::raw($opsJobItem->ops_job_id))
                        ->join('vend_channels as vc', 'ojic.vend_channel_id', '=', 'vc.id')
                        ->leftJoin('products as p', 'vc.product_id', '=', 'p.id')
                        ->leftJoin(DB::raw('(
                            SELECT id, product_id, qty, date
                            FROM (
                                SELECT id, product_id, qty, date,
                                    ROW_NUMBER() OVER (PARTITION BY product_id, date ORDER BY id DESC) as rn
                                FROM product_limits
                            ) pl_inner
                            WHERE rn = 1
                        ) AS pl'), function ($join) {
                            $join->on('p.id', '=', 'pl.product_id')
                                ->on('pl.date', '=', 'oj.date');
                        })
                        ->where('ojic.ops_job_item_id', $opsJobItem->id)
                        ->selectRaw('
                            SUM(CASE WHEN p.is_available = 1 THEN GREATEST(CASE WHEN pl.id AND pl.qty < vc.capacity THEN (pl.qty - COALESCE(ojic.picked_before_qty, ojic.qty, vc.qty, 0)) ELSE (vc.capacity - COALESCE(ojic.picked_before_qty, ojic.qty, vc.qty, 0)) END, 0) ELSE 0 END * vc.amount) as refillable_amount,
                            SUM(CASE WHEN p.is_available = 1 THEN GREATEST(CASE WHEN pl.id AND pl.qty < vc.capacity THEN (pl.qty - COALESCE(ojic.picked_before_qty, ojic.qty, vc.qty, 0)) ELSE (vc.capacity - COALESCE(ojic.picked_before_qty, ojic.qty, vc.qty, 0)) END, 0) ELSE 0 END) as refillable_count
                        ')->first();

                    $opsJobItem->update([
                        'refillable_amount' => $stats ? $stats->refillable_amount : 0,
                        'refillable_count' => $stats ? $stats->refillable_count : 0,
                    ]);
                }

                // Sales since the machine's previous completed stop (acc_total_*).
                // A chiller's sales are placed by pay time, not pull time — see the class.
                app(\App\Services\Sales\OpsJobItemSalesWindow::class)->apply($opsJobItem);

                // search for B and A vend channel records within 30 mins. Not for a Smart
                // Freezer: it sends no REFILL frames, and the lookup is by SITE, so a vending
                // machine on the same site would lend it its board's slot qtys (codes 11–66 overlap).
                $vendChannelRecord = $opsJobItem->vend?->isSmartFreezer() ? null : VendChannelRecord::query()
                    ->orderByRaw('ABS(TIMESTAMPDIFF(SECOND, before_data_created_at, ?))', [$opsJobItem->completed_at])
                    ->where('customer_id', $opsJobItem->customer_id)
                    ->doesntHave('opsJobItem')
                    ->whereBetween('before_data_created_at', [
                        Carbon::parse($opsJobItem->completed_at)->subMinutes(30),
                        Carbon::parse($opsJobItem->completed_at)->addMinutes(30),
                    ])
                    ->first();

                if ($vendChannelRecord) {
                    $opsJobItem->update([
                        'vend_channel_record_id' => $vendChannelRecord->id,
                    ]);

                    // Whichever frames have landed by now; the other arrives later
                    // and SyncVendChannels fills its column through the same rule.
                    OpsJobFrameQty::apply($opsJobItem, $vendChannelRecord->before_data_json, 'vmc_before_qty');
                    OpsJobFrameQty::apply($opsJobItem, $vendChannelRecord->after_data_json, 'vmc_after_qty');
                }

                break;
        }
    }

    /** The machine side of an "implement new mapping" Stock In, once the swap has committed. */
    private function pushMappingChangeover(OpsJobItem $opsJobItem): void
    {
        $vend = $opsJobItem->vend;
        // The Stock In wrote product_mapping_id straight to the row; this
        // relation may still hold the old one, and the chiller's channels are
        // derived FROM it.
        $vend?->refresh();
        if ($vend && $vend->isSmartChiller()) {
            // A chiller has no APK to push a frame to: its channels are derived
            // from the (now advanced) mapping plus CityBox's live stock, so they are
            // rebuilt here — new codes appear, dropped ones retire — before
            // SubmitCityboxCount sends the counts a few seconds later. The rebuild
            // bypasses the submit-pending guard, which this very stock-in just set.
            app(\App\Services\Citybox\StockPollService::class)->rebuildChannels($vend);
        } elseif ($vend && $vend->isSmartFreezer()) {
            // One row per SKU, qty carried by product: the freezer's rows are
            // rewritten from the (now advanced) mapping, then the APK re-pulls.
            app(\App\Services\Freezer\FreezerChannelSync::class)->sync($vend);
            $this->vendJobService->syncChannelSlotListToVend($vend);
        } elseif ($vend) {
            $this->productMappingService->syncChannelsByVend($vend);
            \App\Jobs\Vend\SaveVendChannelsJson::dispatchSync($vend->id);

            // Frame building lives in ONE place (2026-08-13) — this
            // used to be an inline copy of the TYPESYNCAPICHANNELSLOTLIST
            // frame; now it shares the builder with the manual Sync
            // button and the bind/rebind auto-pushes.
            $this->vendJobService->syncChannelSlotListToVend($vend);
        }
    }

    public function addChannel(Request $request, $id)
    {
        $opsJobItem = $this->scopedOpsJobItem($id);

        // Guard: only allowed in pending status with no stock action
        if ($opsJobItem->status != OpsJob::STATUS_PENDING || $opsJobItem->stock_action_type) {
            return redirect()->back()->with('error', __('Cannot add channel in current state.'));
        }

        $channelCode = $request->channel_code;
        $pickedQty = (int) $request->picked_qty;
        $replaceChannelId = $request->replace_channel_id ? (int) $request->replace_channel_id : null;

        // Find the VendChannel belonging to this vend
        $vendChannel = VendChannel::where('vend_id', $opsJobItem->vend_id)
            ->where('code', $channelCode)
            ->first();

        if (! $vendChannel) {
            return redirect()->back()->with('error', __('Vend channel not found.'));
        }

        // Prevent duplicates
        $exists = $opsJobItem->opsJobItemChannels()
            ->where('vend_channel_id', $vendChannel->id)
            ->where('is_upcoming_product', false)
            ->exists();

        if ($exists) {
            return redirect()->back()->with('error', __('Channel already added to this job.'));
        }

        // Validate the channel to be replaced (if provided)
        $replacedChannel = null;
        if ($replaceChannelId) {
            $replacedChannel = $opsJobItem->opsJobItemChannels()
                ->where('id', $replaceChannelId)
                ->first();
            if (! $replacedChannel) {
                return redirect()->back()->with('error', __('Channel to be replaced not found in this job.'));
            }
        }

        // Resolve product_id: VendChannel may have no product assigned yet if the slot
        // was just physically activated. Fall back to the product mapping item so the
        // thumbnail and product name always show correctly.
        $productId = $vendChannel->product_id ?? 0;
        if (! $productId) {
            $vend = $opsJobItem->vend()->with('productMapping.productMappingItems')->first();
            $mappingItem = $vend?->productMapping?->productMappingItems
                ->firstWhere('channel_code', $channelCode);
            $productId = $mappingItem?->product_id ?? 0;
        }

        // If replacing an existing channel, mark it as manually replaced and reset its pick qty to 0
        if ($replacedChannel) {
            $replacedChannel->update([
                'is_manually_replaced' => true,
                'saved_picked_qty' => 0,
            ]);
        }

        // Create OpsJobItemChannel snapshot (same pattern as createOpsJobItem)
        $newLine = $opsJobItem->opsJobItemChannels()->create([
            'amount' => $vendChannel->amount,
            'ops_job_id' => $opsJobItem->ops_job_id,
            'ops_job_item_id' => $opsJobItem->id,
            'product_id' => $productId,
            'vend_channel_code' => $vendChannel->code,
            'vend_channel_id' => $vendChannel->id,
            'vend_code' => $opsJobItem->vend->code,
            'actual_qty' => 0,
            'capacity' => $vendChannel->capacity,
            'qty' => $vendChannel->qty,
            'picked_qty' => 0,
            'saved_picked_qty' => $pickedQty,
            'is_upcoming_product' => false,
            'replaces_ops_job_item_channel_id' => $replacedChannel?->id,
        ]);
        \App\Services\Freezer\FreezerStockTake::joinBasketTask($opsJobItem, $newLine);

        return redirect()->back()->with('success', __('Channel added successfully.'));
    }

    public function deleteChannel(Request $request, $itemChannelId)
    {
        $opsJobItemChannel = $this->scopedOpsJobItemChannel($itemChannelId);
        $opsJobItem = $opsJobItemChannel->opsJobItem;

        // Guard: only allowed in pending status with no stock action
        if ($opsJobItem->status != OpsJob::STATUS_PENDING || $opsJobItem->stock_action_type) {
            return redirect()->back()->with('error', __('Cannot delete channel in current state.'));
        }

        // If this channel was replacing another, clear the is_manually_replaced flag on the original channel
        if ($opsJobItemChannel->replaces_ops_job_item_channel_id) {
            $originalChannel = \App\Models\OpsJobItemChannel::find($opsJobItemChannel->replaces_ops_job_item_channel_id);
            if ($originalChannel) {
                $originalChannel->update([
                    'is_manually_replaced' => false,
                    'saved_picked_qty' => null,
                ]);
            }
        }

        $opsJobItemChannel->delete();

        return redirect()->back()->with('success', __('Channel removed successfully.'));
    }

    public function saveItem(Request $request, $id)
    {
        $opsJobItem = $this->scopedOpsJobItem($id);
        // Per-SKU freeze semantics:
        //   - Front-end only sends channels the operator manually touched
        //     (is_user_modified or is_user_unfreeze).
        //   - Untouched channels are NOT sent and we leave their
        //     saved_picked_qty alone (so previously-frozen rows stay frozen,
        //     and previously-live rows stay live and keep tracking the
        //     Needed Qty as sales come in).
        //   - For sent channels:
        //       * unfreeze=true  -> saved_picked_qty = null (back to live)
        //       * unfreeze=false -> saved_picked_qty = picked (freeze at value)
        if ($request->channels) {
            foreach ($request->channels as $channel) {

                $opsJobItemChannel = $opsJobItem->opsJobItemChannels->where('id', $channel['id'])->first();
                if ($opsJobItemChannel) {
                    $unfreeze = ! empty($channel['unfreeze']);
                    $opsJobItemChannel->update([
                        'saved_picked_qty' => $unfreeze ? null : $channel['picked'],
                    ]);
                }
            }
        }

        return redirect()->back()->with('success', __('Quantities saved successfully.'));
    }

    public function qtyList(Request $request, $status = 3)
    {
        $dataArr = [];
        $input = collect($request->all());
        $items = VendChannel::query()
            ->with([
                'product:id,code,name,desc,is_available',
                'product.thumbnail:id,full_url,attachments.modelable_id,attachments.modelable_type',
            ])
            ->leftJoin('products', 'products.id', '=', 'vend_channels.product_id')
            ->leftJoin('ops_job_item_channels', 'ops_job_item_channels.vend_channel_id', '=', 'vend_channels.id')
            ->leftJoin('ops_job_items', 'ops_job_items.id', '=', 'ops_job_item_channels.ops_job_item_id')
            ->whereIn('ops_job_items.id', $input->pluck('id')->toArray());

        switch ($status) {
            case OpsJob::STATUS_PICKED:
                $items = $items->where('ops_job_items.status', OpsJob::STATUS_PICKED);
                break;
            case OpsJob::STATUS_DELIVERED:
                $items = $items->where('ops_job_items.status', '>=', OpsJob::STATUS_DELIVERED);
                break;
        }

        $items = $items->where('ops_job_items.status', '<>', OpsJob::STATUS_CANCELLED)
            ->select(
                'vend_channels.product_id',
                DB::raw('
                    SUM(
                        CASE
                            WHEN ops_job_items.status = '.OpsJob::STATUS_PICKED.' THEN ops_job_item_channels.picked_qty
                            WHEN ops_job_items.status >= '.OpsJob::STATUS_DELIVERED.' THEN ops_job_item_channels.actual_qty
                            ELSE 0
                        END
                    ) as topup_qty
                ')
            )
            ->groupBy('vend_channels.product_id')
            ->orderBy('products.code')
            ->having('topup_qty', '<>', 0)
            ->get();

        $dataArr = [
            'items' => $items->toArray(),
            'vends' => $input->map(function ($item) {
                return [
                    'code' => $item['code'] ?? null,
                    'customer_id' => $item['customer_id'] ?? null,
                    'customer_code' => $item['customer_code'] ?? null,
                    'customer_name' => $item['customer_name'] ?? null,
                    'person_id' => $item['person_id'] ?? null,
                ];
            }),
        ];

        return $dataArr;
    }

    public function syncCmsInvoices($id)
    {
        $opsJob = $this->scopedOpsJob($id);

        $opsJob = OpsJob::query()
            ->with([
                'createdBy',
                'deliveredBy',
                'opsJobItems.customer',
                'opsJobItems.opsJobItemChannels.product',
                'opsJobItems.opsJobItemChannels.vendChannel.product',
            ])
            ->find($id);

        $data = [
            'date' => Carbon::parse($opsJob->date)->format('Y-m-d'),
            'driver' => $opsJob->deliveredBy->username,
            'created_by' => auth()->user()->username,
            'status' => 'Delivered',
            'customers' => [],
        ];

        $dispatched = 0;
        $skippedUnlinked = [];

        if ($opsJob->opsJobItems) {
            foreach ($opsJob->opsJobItems as $opsJobItem) {
                // Not yet delivered, cancelled, or already pushed to CMS → leave untouched.
                if (($opsJobItem->status < OpsJob::STATUS_DELIVERED) or ($opsJobItem->status == OpsJob::STATUS_CANCELLED) or ($opsJobItem->cms_transaction_id)) {
                    continue;
                }
                if ($opsJobItem->customer && $opsJobItem->customer->person_id) {
                    SyncOpsJobTransactionCMS::dispatch($opsJobItem, $data, auth()->user()->id);
                    $opsJobItem->update(['is_inventory_adjusted' => true]);
                    $dispatched++;
                } elseif ($opsJobItem->customer) {
                    // Delivered & not yet invoiced, but the site has no CMS Linking
                    // ID (person_id) — it cannot be pushed to CMS (SyncOpsJobTransactionCMS
                    // keys the payload by person_id). Collect it so the user knows
                    // which sites to link before re-running.
                    $skippedUnlinked[] = $opsJobItem->customer->name
                        ?: ($opsJobItem->customer->virtual_customer_code ?: ('Site #'.$opsJobItem->customer->id));
                }
            }
        }

        // Surface skipped (unlinked) sites so a missing CMS Linking ID doesn't
        // silently drop a site from invoicing.
        if (! empty($skippedUnlinked)) {
            $skippedUnlinked = array_values(array_unique($skippedUnlinked));
            $shown = array_slice($skippedUnlinked, 0, 10);
            $more = count($skippedUnlinked) - count($shown);
            $message = ($dispatched > 0 ? ('Queued '.$dispatched.' site(s). ') : '')
                .count($skippedUnlinked).' skipped — no CMS Linking ID: '
                .implode(', ', $shown)
                .($more > 0 ? ' +'.$more.' more' : '')
                .'. Set their CMS Linking ID on the Customer form, then run Create API Invoice(s) again.';

            return redirect()->back()->with('error', $message);
        }

        return redirect()->back()->with('success', $dispatched > 0
            ? ('Queued API invoice(s) for '.$dispatched.' site(s).')
            : 'No new sites to invoice — everything is already synced.');
    }

    public function syncInventory($id)
    {
        $opsJob = $this->scopedOpsJob($id)->load('opsJobItems');

        $opsJob->opsJobItems->each(function ($opsJobItem) {
            if ($opsJobItem->status >= OpsJob::STATUS_DELIVERED && $opsJobItem->status != OpsJob::STATUS_CANCELLED && ! $opsJobItem->is_inventory_adjusted) {
                $opsJobItem->update(['is_inventory_adjusted' => true]);
            }
        });

        return redirect()->back()->with('success', __('Inventory Synced Successfully'));
    }

    public function edit(Request $request, $id)
    {
        $opsJob = OpsJob::query()
            ->with([
                'createdBy:id,name', // Select only necessary columns
                'deliveredBy:id,name',
                'operator:id,name',
                'opsJobItems' => function ($query) use ($request) {
                    $query->when($request->vend_code, function ($query, $search) {
                        $query->whereHas('vend', function ($query) use ($search) {
                            $query->where('code', 'LIKE', "{$search}%");
                        });
                    });
                    $query->when($request->customer, function ($query, $search) {
                        $query->whereHas('vend.customer', fn ($customer) => SiteSearch::for($search)->applyTo($customer));
                    });

                    // Select necessary columns
                    $query->select([
                        'id',
                        'cash_amount',
                        'cashless_amount',
                        'customer_id',
                        'notes',
                        'ops_job_id',
                        'vend_id',
                        'cms_transaction_at',
                        'cms_transaction_by',
                        'cms_transaction_id',
                        'is_cash_collected',
                        'is_inventory_adjusted',
                        'sequence',
                        'status',
                        'picked_at',
                        'picked_by',
                        'previous_ops_job_item_id',
                        'refillable_amount',
                        'refillable_count',
                        'completed_at',
                        'completed_by',
                        'frozen_at',
                        'frozen_snapshot',
                        'remarks',
                        'remarks_updated_at',
                        'remarks_updated_by',
                        'temp_cash_amount_from_vmc',
                        'vend_channel_record_id',
                        'verified_at',
                        'verified_by',
                        'stock_action_type',
                        // The status pills read it: a confirmed driver stock-take shows "3 Stock Take" (Brian, 2026-12-02).
                        'stocktake_confirmed_at',
                        'stock_in_flow',
                        // Stored columns aliased to the names the resource/frontend expect.
                        // Previously these were computed via 6 correlated self-join subqueries of the form
                        // SELECT SUM(col) FROM ops_job_items WHERE id = X — which always returned exactly
                        // one row and were therefore equivalent to reading the column directly.
                        'acc_total_amount as acc_vend_transactions_amount',
                        'acc_total_count as acc_vend_transactions_count',
                        'acc_total_cash_amount as acc_vend_transactions_cash_amount',
                        'acc_total_cashless_amount as acc_vend_transactions_cashless_amount',
                        'acc_total_promo_amount as acc_vend_transactions_promo_amount',
                    ]);

                    $query->selectRaw('
                    (SELECT
                        CASE
                            WHEN ops_job_items.status = 1 THEN created_at
                            WHEN ops_job_items.status = 2 THEN picked_at
                            WHEN ops_job_items.status = 3 THEN completed_at
                            WHEN ops_job_items.status = 4 THEN verified_at
                            WHEN ops_job_items.status = 98 THEN flagged_at
                            WHEN ops_job_items.status = 99 THEN cancelled_at
                    ELSE NULL END) as status_at');

                    $query->selectRaw('
                    (SELECT
                        CASE
                            WHEN ops_job_items.status = 1 THEN created_by
                            WHEN ops_job_items.status = 2 THEN picked_by
                            WHEN ops_job_items.status = 3 THEN completed_by
                            WHEN ops_job_items.status = 4 THEN verified_by
                            WHEN ops_job_items.status = 98 THEN flagged_by
                            WHEN ops_job_items.status = 99 THEN cancelled_by
                    ELSE NULL END) as status_by');

                    // Adjust the selectRaw queries to correctly reference the opsJobItems relationship
                    // For pending items (status=1), use live vend_channels data (qty, capacity) to match CustomerIndex's actual_stock_in_value logic
                    $query->selectRaw('
                    COALESCE(ops_job_items.refillable_amount, (SELECT SUM(
                        CASE WHEN products.is_available = 1 THEN GREATEST(
                            CASE
                                WHEN pl.id AND pl.qty < vend_channels.capacity THEN (pl.qty - COALESCE(CASE WHEN ops_job_items.status >= 2 THEN COALESCE(ops_job_item_channels.picked_before_qty, ops_job_item_channels.qty, vend_channels.qty) ELSE vend_channels.qty END, 0))
                                ELSE (vend_channels.capacity - COALESCE(CASE WHEN ops_job_items.status >= 2 THEN COALESCE(ops_job_item_channels.picked_before_qty, ops_job_item_channels.qty, vend_channels.qty) ELSE vend_channels.qty END, 0))
                            END, 0
                        ) ELSE 0 END * vend_channels.amount
                    )
                     FROM ops_job_item_channels
                     JOIN vend_channels ON vend_channels.id = ops_job_item_channels.vend_channel_id
                     LEFT JOIN products ON vend_channels.product_id = products.id
                     LEFT JOIN (
                        SELECT pl.id, pl.product_id, pl.qty
                        FROM product_limits AS pl
                        INNER JOIN (
                            SELECT product_id, MAX(id) AS max_id
                            FROM product_limits
                            WHERE date = (SELECT date FROM ops_jobs WHERE ops_jobs.id = ops_job_items.ops_job_id)
                            GROUP BY product_id
                        ) AS latest_pl ON pl.id = latest_pl.max_id
                     ) AS pl ON products.id = pl.product_id
                     WHERE ops_job_item_channels.ops_job_item_id = ops_job_items.id
                     AND vend_channels.is_active = 1
                     AND vend_channels.capacity > 0
                    )) as refillable_amount');

                    $query->selectRaw('
                    COALESCE(ops_job_items.refillable_count, (SELECT SUM(
                        CASE WHEN products.is_available = 1 THEN GREATEST(
                            CASE
                                WHEN pl.id AND pl.qty < vend_channels.capacity THEN (pl.qty - COALESCE(CASE WHEN ops_job_items.status >= 2 THEN COALESCE(ops_job_item_channels.picked_before_qty, ops_job_item_channels.qty, vend_channels.qty) ELSE vend_channels.qty END, 0))
                                ELSE (vend_channels.capacity - COALESCE(CASE WHEN ops_job_items.status >= 2 THEN COALESCE(ops_job_item_channels.picked_before_qty, ops_job_item_channels.qty, vend_channels.qty) ELSE vend_channels.qty END, 0))
                            END, 0
                        ) ELSE 0 END
                    )
                     FROM ops_job_item_channels
                     JOIN vend_channels ON vend_channels.id = ops_job_item_channels.vend_channel_id
                     LEFT JOIN products ON vend_channels.product_id = products.id
                     LEFT JOIN (
                        SELECT pl.id, pl.product_id, pl.qty
                        FROM product_limits AS pl
                        INNER JOIN (
                            SELECT product_id, MAX(id) AS max_id
                            FROM product_limits
                            WHERE date = (SELECT date FROM ops_jobs WHERE ops_jobs.id = ops_job_items.ops_job_id)
                            GROUP BY product_id
                        ) AS latest_pl ON pl.id = latest_pl.max_id
                     ) AS pl ON products.id = pl.product_id
                     WHERE ops_job_item_channels.ops_job_item_id = ops_job_items.id
                     AND vend_channels.is_active = 1
                     AND vend_channels.capacity > 0
                    )) as refillable_count');

                    $query->selectRaw('
                    (SELECT SUM(ops_job_item_channels.picked_qty * vend_channels.amount)
                    FROM ops_job_item_channels
                    JOIN vend_channels ON vend_channels.id = ops_job_item_channels.vend_channel_id
                    WHERE ops_job_item_channels.ops_job_item_id = ops_job_items.id
                    AND ops_job_items.status >= ?
                    ) as picked_amount', [OpsJob::STATUS_PICKED]);

                    $query->selectRaw('
                    (SELECT SUM(ops_job_item_channels.picked_qty)
                    FROM ops_job_item_channels
                    JOIN vend_channels ON vend_channels.id = ops_job_item_channels.vend_channel_id
                    WHERE ops_job_item_channels.ops_job_item_id = ops_job_items.id
                    AND ops_job_items.status >= ?
                    ) as picked_count', [OpsJob::STATUS_PICKED]);

                    $query->selectRaw('
                    (SELECT SUM(ops_job_item_channels.actual_qty * vend_channels.amount)
                     FROM ops_job_item_channels
                     JOIN vend_channels ON vend_channels.id = ops_job_item_channels.vend_channel_id
                    WHERE ops_job_item_channels.ops_job_item_id = ops_job_items.id
                     AND ops_job_items.status >= ?
                     AND ops_job_items.status <> ?
                    ) as stock_in_amount', [OpsJob::STATUS_DELIVERED, OpsJob::STATUS_CANCELLED]);

                    $query->selectRaw('
                    (SELECT SUM(ops_job_item_channels.actual_qty)
                     FROM ops_job_item_channels
                     JOIN vend_channels ON vend_channels.id = ops_job_item_channels.vend_channel_id
                     WHERE ops_job_item_channels.ops_job_item_id = ops_job_items.id
                     AND ops_job_items.status >= ?
                     AND ops_job_items.status <> ?
                    ) as stock_in_count', [OpsJob::STATUS_DELIVERED, OpsJob::STATUS_CANCELLED]);

                    // Previously 6 correlated self-join subqueries of the form:
                    //   SELECT SUM(col) FROM ops_job_items WHERE id = X
                    // which always return exactly the column value of the current row.
                    // Replaced with direct column reads / simple expressions — zero extra queries.
                    $query->selectRaw('cash_amount as total_cash_amount');
                    $query->selectRaw('temp_cash_amount_from_vmc as total_cash_amount_from_vmc');
                    $query->selectRaw('(cash_amount - temp_cash_amount_from_vmc) as delta_cash_amount');

                    $query->selectRaw('
                    (SELECT delivery_address.postcode
                    FROM addresses AS delivery_address
                    WHERE delivery_address.modelable_id = ops_job_items.customer_id
                    AND delivery_address.modelable_type = "App\\\Models\\\Customer"
                    AND delivery_address.type = 2
                    LIMIT 1) as delivery_postcode'
                    );

                    // Refilling Route (zones.name) — surfaced in the Address column and
                    // sortable via sortKey=zone_name, same pattern as delivery_postcode.
                    $query->selectRaw('
                    (SELECT zones.name
                    FROM customers
                    LEFT JOIN zones ON zones.id = customers.zone_id
                    WHERE customers.id = ops_job_items.customer_id
                    LIMIT 1) as zone_name'
                    );

                    // Only the columns the table actually offers a header for.
                    // Anything else falls through to the default order rather
                    // than reaching orderBy()/orderByRaw() - an unknown key was
                    // a 500, and the orderByRaw() branch interpolates the key
                    // straight into SQL, so this is the guard holding that shut.
                    $sortKey = in_array($request->sortKey, self::EDIT_SORT_KEYS, true)
                        ? $request->sortKey
                        : null;

                    $query->when($sortKey, function ($query, $search) use ($request) {
                        if (
                            in_array($search, [
                                'picked_amount',
                                'stock_in_amount',
                                'acc_vend_transactions_amount',
                                'total_cash_amount',
                                'total_cash_amount_from_vmc',
                                'delta_cash_amount',
                            ])
                        ) {
                            $query->orderByRaw("{$search} ".(filter_var($request->sortBy, FILTER_VALIDATE_BOOLEAN) ? 'asc' : 'desc'));
                        } else {
                            $query->orderBy($search, filter_var($request->sortBy, FILTER_VALIDATE_BOOLEAN) ? 'asc' : 'desc');
                        }
                    }, function ($query) {
                        $query->orderByRaw('ISNULL(sequence), sequence ASC')->orderBy('created_at');
                    });
                },
                'opsJobItems.attachments',
                // machine_type/citybox_* /is_online: the Smart Chiller Open Door button + status on each row (§6b).
                'opsJobItems.vend:id,customer_id,code,code_prefix,vend_prefix_id,product_mapping_id,upcoming_product_mapping_id,parameter_json,vend_channel_error_logs_json,machine_type,citybox_equipment_id,is_online,citybox_status_json',
                // The mappings' names and remarks only: this page never reads their items (only Edit Item does),
                // and the items with their products were ~1 MB of a 21-stop job (2026-11-27).
                'opsJobItems.vend.productMapping.upcomingProductMapping',
                'opsJobItems.vend.upcomingProductMapping',
                // Delivery-platform bindings on the vend — used to render the
                // green "Grab" pill next to the customer name in the Customer
                // column. Mirrors the chain eager-loaded in
                // CustomerController::summary() (customer.vends.deliveryProductMappingVends...).
                // The deliveryProductMappingVends() relation is already scoped
                // to is_active=true + end_date IS NULL on the Vend model.
                'opsJobItems.vend.deliveryProductMappingVends:id,vend_id,delivery_product_mapping_id',
                'opsJobItems.vend.deliveryProductMappingVends.deliveryProductMapping:id,delivery_platform_operator_id',
                'opsJobItems.vend.deliveryProductMappingVends.deliveryProductMapping.deliveryPlatformOperator:id,delivery_platform_id',
                'opsJobItems.vend.deliveryProductMappingVends.deliveryProductMapping.deliveryPlatformOperator.deliveryPlatform:id,name',
                'opsJobItems.cmsTransactionBy',
                // Every Site column except the four snap_* JSON copies (~30 KB a Site, ~420 KB a job): nothing on this
                // page reads them (audit PERF-03, 2026-11-07).
                'opsJobItems.customer' => fn ($q) => $q->select(self::customerColumnsWithoutSnapshots()),
                'opsJobItems.customer.deliveryAddress',
                'opsJobItems.customer.zone:id,name',
                'opsJobItems.remarksUpdatedBy:id,name',
                'opsJobItems.vend.vendPrefix',
                'opsJobItems.pickedBy:id,name',
                'opsJobItems.previousOpsJobItem',
                'opsJobItems.statusBy',
                'opsJobItems.completedBy:id,name',
                'opsJobItems.vendChannelRecord',
                'opsJobItems.verifiedBy',
                'updatedBy:id,name',
                // Tasks: simple indexed query, ordered by sequence
                'opsJobTasks' => fn ($q) => $q->with('createdBy:id,name', 'pickedBy:id,name', 'completedBy:id,name')->orderByRaw('ISNULL(sequence), sequence ASC'),
                // Machine-bound stops that are not stock visits: rows of their own in the job table.
                'serviceNotices' => fn ($q) => $q->with('vend', 'customer.deliveryAddress', 'items:id,service_notice_id,status', 'createdBy:id,name')->orderByRaw('ISNULL(sequence), sequence ASC'),
                'stockChecks' => fn ($q) => $q->with('vend', 'customer.deliveryAddress', 'channels', 'createdBy:id,name')->orderByRaw('ISNULL(sequence), sequence ASC'),
            ])
            ->find($id);
        $this->assertWithinViewerCeiling($opsJob);

        // Load opsJobItemChannels in a single query keyed on ops_job_id rather than
        // letting Laravel eager-load via ops_job_item_id IN (...).
        //
        // The two-level eager load 'opsJobItems.opsJobItemChannels' produces:
        //   SELECT * FROM ops_job_item_channels WHERE ops_job_item_id IN (id1, id2, ..., idN)
        // That's N index seeks (one per item) + N heap-access rounds → 524ms.
        //
        // ops_job_item_channels stores ops_job_id directly with a single-column index
        // (added at table creation). A single WHERE ops_job_id = ? is one range scan
        // that hits contiguous leaf pages → near-instant for any realistic job size.
        //
        // After loading, we group by ops_job_item_id and set the relation on each item
        // so the rest of the code (resources, Vue) sees the same nested structure.
        $channelsByItemId = OpsJobItemChannel::where('ops_job_id', $opsJob->id)
            ->with(['vendChannel.product.thumbnail'])
            ->get()
            ->groupBy('ops_job_item_id');

        // Every channel's server price in two queries instead of two each (~360 on a 21-stop job, 2026-11-27).
        VendChannel::primeServerAmounts($channelsByItemId->flatten(1)->pluck('vendChannel'));

        $opsJob->opsJobItems->each(function ($item) use ($channelsByItemId) {
            $item->setRelation(
                'opsJobItemChannels',
                $channelsByItemId->get($item->id, collect())
            );
        });

        // Hide the upcoming product mapping (live name/remarks + the
        // "implement new mapping" preview) until its declared start date.
        $opsJob->opsJobItems->each(fn ($item) => $this->gateUpcomingMappingByStartDate($item));

        // Two-step approach instead of a correlated NOT EXISTS subquery.
        //
        // Old approach: NOT EXISTS (SELECT * FROM ops_job_items WHERE vend_id = vends.id AND ops_job_id = ?)
        // MySQL evaluated this per-vend with no index on vend_id — effectively a full table scan
        // of ops_job_items for every vend row → 1700ms.
        //
        // New approach:
        //   Step 1 — fetch the small set of vend_ids already in this job (one indexed query).
        //   Step 2 — exclude those ids from the vend list using NOT IN (resolved via PK).
        //
        // Also replaced has('customer') EXISTS check with whereNotNull: since customer_id is a
        // FK with referential integrity, a non-null customer_id guarantees the customer exists,
        // making the correlated EXISTS on customers unnecessary.
        $vendIdsInJob = OpsJobItem::where('ops_job_id', $opsJob->id)
            ->pluck('vend_id');

        // OpsJob/Edit.vue only consumes { id, cust_full_name } from each option
        // (see onMounted: maps to { id, full_name }). Previously this shipped the
        // full VendResource (~200 fields/row) for every unbinded vend, which for
        // ~880 vends serialized to ~5.2MB — 95% of the page payload. On larger
        // jobs that bloat pushed the response past the server's memory/time limit,
        // dropping the connection mid-stream (ERR_QUIC_PROTOCOL_ERROR → blank page).
        // We now emit only the two fields the dropdown needs. cust_full_name uses
        // the SAME eager-loaded fields (customer:id,name) and the SAME branch logic
        // as VendResource so the rendered label is byte-identical to before.
        // A closure, like the other option lists below: the page reloads only `opsJob` on every channel click, and
        // Inertia then skips these ~880 machines and the user list (audit PERF-03, 2026-11-07).
        $unbindedVendOptions = fn () => Vend::query()
            ->select(['id', 'customer_id', 'operator_id', 'code', 'code_prefix'])
            ->with(['customer:id,name'])
            ->whereNotNull('customer_id')
            // Every bound machine, including those already on this job: the same
            // dropdown now also opens a Service Notice or a Stock Count, and a
            // machine being topped up today can still need a repair or a count.
            // `in_job` lets the page refuse only a second top-up job for it.
            ->get()
            ->map(function ($vend) use ($vendIdsInJob) {
                $codeLabel = $vend->codeLabel();
                if ($vend->customer && $vend->customer->person_id) {
                    $label = '('.$codeLabel.')  - '.$vend->customer->virtual_customer_code.' - '.$vend->customer->name;
                } elseif ($vend->customer && ! $vend->customer->person_id) {
                    $label = '('.$codeLabel.') '.$vend->customer->code.' - '.$vend->customer->name;
                } else {
                    $label = '('.$codeLabel.')'.' - '.$vend->label_name;
                }

                return [
                    'id' => $vend->id,
                    'cust_full_name' => $label,
                    'in_job' => $vendIdsInJob->contains($vend->id),
                ];
            });

        return Inertia::render('OpsJob/Edit', [
            'cmsBaseUrl' => config('app.cms_url'),
            'mapApiKey' => fn () => $this->mapService->getMapApiKeyByUser(auth()->user()),
            'opsJob' => new OpsJobResource($opsJob),
            // Wrapped in { data: [...] } to preserve the envelope the frontend
            // expects (props.unbindedVendOptions.data.map(...)) now that we no
            // longer go through VendResource::collection.
            'unbindedVendOptions' => fn () => ['data' => $unbindedVendOptions()->values()],
            'userOptions' => fn () => UserResource::collection(
                User::with('roles')->when(auth()->user()->isDriver(), function ($q) {
                    $q->where('id', auth()->id());
                })
                    ->when(! auth()->user()->hasRole('superadmin') && auth()->user()->operator_id != 1, function ($q) {
                        $q->where('operator_id', auth()->user()->operator_id);
                    })
                    ->orderBy('name')
                    ->get()
            ),
        ]);
    }

    public function editItem(Request $request, $id)
    {
        $opsJob = $this->scopedOpsJobItem($id)->opsJob;
        $opsJobItem = OpsJobItem::query()
            ->with([
                // machine_type + citybox_equipment_id feed OpsJobItemResource.is_citybox_chiller /
                // is_smart_freezer (Open Door, cash block, VMC columns); is_online feeds the door
                // buttons' offline warning.
                'vend:id,customer_id,code,code_prefix,vend_prefix_id,product_mapping_id,upcoming_product_mapping_id,machine_type,citybox_equipment_id,is_online',
                'vend.productMapping.productMappingItemsNormalSequence.product',
                'vend.productMapping.productMappingItemsNormalSequence.product.thumbnail',
                'vend.productMapping.upcomingProductMapping.productMappingItemsNormalSequence.product',
                'vend.upcomingProductMapping.productMappingItemsNormalSequence.product',
                'cmsTransactionBy',
                'createdBy',
                'customer.deliveryAddress',
                'vend.vendPrefix',
                'opsJob',
                'opsJobItemChannels' => function ($query) {
                    $query->orderBy('vend_channel_code', 'asc')->orderBy('is_upcoming_product', 'asc');
                },
                'opsJobItemChannels.product' => function ($query) use ($opsJob) {
                    $query->select('*')
                        ->selectRaw('(
                        SELECT qty FROM product_limits
                        WHERE product_limits.product_id = products.id
                        AND product_limits.date = ?
                        LIMIT 1
                    ) AS max_ops_job_pick_limit', [$opsJob->date->toDateString()]);
                },
                'opsJobItemChannels.product.thumbnail',
                // Blind SKU: per-job frozen flavour set (snapshotted at creation).
                'opsJobItemChannels.children.childProduct:id,code,name,is_available',
                'opsJobItemChannels.children.childProduct.thumbnail',
                'opsJobItemChannels.vendChannel.product' => function ($query) use ($opsJob) {
                    $query->select('*')
                        ->selectRaw('(
                        SELECT qty FROM product_limits
                        WHERE product_limits.product_id = products.id
                        AND product_limits.date = ?
                        LIMIT 1
                    ) AS max_ops_job_pick_limit', [$opsJob->date->toDateString()]);
                },
                'opsJobItemChannels.vendChannel.product.thumbnail',
                'attachments',
                'remarksUpdatedBy:id,name',
                'pickedBy:id,name',
                'previousOpsJobItem',
                'statusBy',
                'completedBy:id,name',
                'undoCompletedBy:id,name',
                'undoFlaggedBy:id,name',
                'undoPickedBy:id,name',
                'undoVerifiedBy:id,name',
                'stocktakeConfirmedBy:id,name',
                'vendChannelRecord',
                'verifiedBy',
            ])
            ->select(
                '*'
            )
            ->selectRaw('(
                SELECT SUM(oj_items.acc_total_amount)
                FROM ops_job_items oj_items
                WHERE oj_items.id = ops_job_items.id
            ) as acc_vend_transactions_amount')
            ->selectRaw('(
                SELECT SUM(oj_items.acc_total_cash_amount)
                FROM ops_job_items oj_items
                WHERE oj_items.id = ops_job_items.id
            ) as acc_vend_transactions_cash_amount')
            ->selectRaw('(
                SELECT SUM(oj_items.acc_total_cashless_amount)
                FROM ops_job_items oj_items
                WHERE oj_items.id = ops_job_items.id
            ) as acc_vend_transactions_cashless_amount')
            ->selectRaw('(
                SELECT SUM(oj_items.acc_total_promo_amount)
                FROM ops_job_items oj_items
                WHERE oj_items.id = ops_job_items.id
            ) as acc_vend_transactions_promo_amount')
            ->selectRaw('(
                SELECT SUM(oj_items.acc_total_count)
                FROM ops_job_items oj_items
                WHERE oj_items.id = ops_job_items.id
            ) as acc_vend_transactions_count')
            ->selectRaw('
                (SELECT SUM(ops_job_item_channels.actual_qty * vend_channels.amount)
                FROM ops_job_item_channels
                JOIN vend_channels ON vend_channels.id = ops_job_item_channels.vend_channel_id
                JOIN ops_jobs ON ops_jobs.id = ops_job_item_channels.ops_job_id
                WHERE ops_job_item_channels.ops_job_item_id = ops_job_items.id
                AND ops_job_items.status >= ?
                AND ops_job_items.status <> ?
                AND ops_jobs.id = ops_job_item_channels.ops_job_id
                ) as stock_in_amount', [OpsJob::STATUS_DELIVERED, OpsJob::STATUS_CANCELLED])
            ->selectRaw('
                (SELECT SUM(ops_job_item_channels.picked_qty * vend_channels.amount)
                FROM ops_job_item_channels
                JOIN vend_channels ON vend_channels.id = ops_job_item_channels.vend_channel_id
                WHERE ops_job_item_channels.ops_job_item_id = ops_job_items.id
                ) as picked_amount')
            ->findOrFail($id);

        $this->attachBlindChildren($opsJobItem);

        // Hide the upcoming product mapping until its declared start date.
        $this->gateUpcomingMappingByStartDate($opsJobItem);

        // Reference price shown under each product: the site's Reference Price
        // Type (customers.selling_price_type, RP1..RP5) resolved per product via
        // selling_prices - NOT vend_channels.amount, which is what the board
        // happens to charge. Cents, keyed by product_id.
        $referencePriceType = (int) ($opsJobItem->customer?->selling_price_type ?: SellingPrice::TYPE_1);
        $referenceProductIds = $opsJobItem->opsJobItemChannels
            ->flatMap(fn ($c) => [$c->product_id, $c->vendChannel?->product_id])
            ->filter()
            ->unique()
            ->values();
        $referencePrices = $referenceProductIds->isEmpty() ? [] : SellingPrice::query()
            ->where('type', $referencePriceType)
            ->whereIn('product_id', $referenceProductIds)
            ->pluck('amount', 'product_id')
            ->all();

        // CityBox chillers: mapping + prices come from their API, so the Site's
        // RP1..RP5 tier carries no meaning there - suppress the label.
        $isCityboxChiller = $opsJobItem->vend
            && $opsJobItem->vend->machine_type === Vend::MACHINE_TYPE_SMART_CHILLER
            && (bool) $opsJobItem->vend->citybox_equipment_id;

        return Inertia::render('OpsJob/EditItem', [
            'opsJobItem' => OpsJobItemResource::make($opsJobItem),
            // Channels whose SKU this chiller does not carry in CityBox: the driver can
            // load them, but their AI will not recognise them when a customer takes one.
            'cityboxUnrecognisable' => $isCityboxChiller && $opsJobItem->vend
                ? app(\App\Services\Citybox\StockPollService::class)->unrecognisableSlots($opsJobItem->vend)
                : [],
            'referencePriceType' => $isCityboxChiller
                ? null
                : (SellingPrice::TYPE_MAPPINGS[$referencePriceType] ?? ('RP'.$referencePriceType)),
            'referencePrices' => $referencePrices,
            'upcomingSkuCapacities' => $this->upcomingSkuCapacities($opsJobItem),
            // Smart Freezer Driver tasks (spec v8): who may tick / undo, whether the restock door has
            // opened, and card holds still undecided. A closure: the page reloads it alone after Open Door.
            'freezerStockTake' => fn () => $this->freezerStockTakeProp($opsJobItem->id),
            // Smart Freezer: the shop-page planogram the driver arranges the goods by (Brian, 2026-12-16).
            'stockInPlanogram' => fn () => $this->stockInPlanogram($opsJobItem),
        ]);
    }

    /**
     * The planogram drawn on a Smart Freezer job item (Brian, 2026-12-16: "after picking, during stock-in … show the
     * current mapping, or to-be mapping if got implement new mapping"). The same drawing as Setting/Edit's mock menu
     * card (MachineMenuPreview), at the machine's own prices. An "Implement New Mapping" item draws the upcoming
     * mapping the freezer moves to at Stock In, the one its lines are staged from (applyNewMappingToItem); any other
     * item, or one whose upcoming mapping is not in effect yet, draws the current mapping. Null for anything else.
     *
     * @return array<string, mixed>|null
     */
    private function stockInPlanogram(OpsJobItem $opsJobItem): ?array
    {
        $vend = $opsJobItem->vend;
        if (! $vend || ! $vend->isSmartFreezer()) {
            return null;
        }
        $mappingId = null;
        $which = 'current';
        if ($opsJobItem->stock_action_type === 'implement_new_mapping') {
            // gateUpcomingMappingByStartDate has already hidden an upcoming mapping that is not in effect yet.
            $upcoming = $vend->upcomingProductMapping ?: $vend->productMapping?->upcomingProductMapping;
            if ($upcoming) {
                $mappingId = (int) $upcoming->id;
                $which = 'upcoming';
            }
        }
        $preview = app(\App\Services\ProductMapping\MachineMenuPreview::class)->forVend($vend, $mappingId);

        return $preview ? $preview + ['which' => $which] : null;
    }

    /** @return array{can_plan: bool, applies: bool, door_opened: ?array, undecided_sales: int, last_done: array}|null */
    private function freezerStockTakeProp(int $itemId): ?array
    {
        $item = OpsJobItem::with('vend:id,machine_type')->find($itemId);
        // Smart Freezer and CityBox chiller (Brian, 2026-12-02): the two machines with driver tasks.
        if (! $item || ! $item->vend || ! $item->vend->isSkuStocked()) {
            return null;
        }

        return [
            'can_plan' => \App\Services\Freezer\FreezerStockTake::canPlan(auth()->user()),
            'applies' => \App\Services\Freezer\FreezerStockTake::applies($item),
            'door_opened' => \App\Services\Freezer\FreezerStockTake::doorOpened($item),
            'undecided_sales' => (string) $item->status === OpsJob::STATUS_PICKED ? \App\Services\Freezer\FreezerStockTake::undecidedSales($item) : 0,
            // When each SKU's stock-take / expiry check was last confirmed, keyed by line id (blank = never).
            'last_done' => \App\Services\Freezer\FreezerStockTake::lastDone($item),
            // One page: when each basket was last counted, and the row due (FreezerRowRotation); none on other items.
            'basket_last' => $item->usesOnePageStockIn() ? \App\Services\Freezer\FreezerRowRotation::lastCountedForPage($item) : [],
            'due_row' => $item->usesOnePageStockIn() && (string) $item->status === OpsJob::STATUS_PENDING
                ? \App\Services\Freezer\FreezerRowRotation::dueRow($item) : [],
        ];
    }

    /**
     * Capacity of each SKU in the mapping an "implement new mapping" job moves a SKU-stocked machine
     * (freezer, chiller) to, keyed by product id. The job page picks a SKU that stays to THIS capacity,
     * not the current mapping's (Brian, 2026-11-21). Empty unless the job is that stock action and the
     * upcoming mapping is in effect (gateUpcomingMappingByStartDate has already hidden a future one).
     *
     * @return array<int,int>
     */
    private function upcomingSkuCapacities(OpsJobItem $opsJobItem): array
    {
        $vend = $opsJobItem->vend;
        if ($opsJobItem->stock_action_type !== 'implement_new_mapping' || ! $vend || ! $vend->isSkuStocked()) {
            return [];
        }
        $upcoming = $vend->upcomingProductMapping ?: $vend->productMapping?->upcomingProductMapping;
        if (! $upcoming) {
            return [];
        }

        return collect(app(\App\Services\Stock\SkuPlanogram::class)->forMapping($upcoming->id, (string) $vend->machine_type))
            ->map(fn ($slot) => (int) $slot->capacity)
            ->all();
    }

    /**
     * Blind SKU: for each parent-housing channel, attach the suggested per-flavour
     * To-Pick split (Largest-Remainder allocation of the slot's needed qty across
     * its active, available flavours). Display-only — the parent stays the actual
     * pickable channel, so picking math and subtotals are untouched.
     */
    private function attachBlindChildren(OpsJobItem $opsJobItem): void
    {
        if (! $opsJobItem->relationLoaded('opsJobItemChannels')) {
            return;
        }

        $status = (int) $opsJobItem->status;
        $ignoreLimit = (bool) $opsJobItem->is_ignore_limit;

        // Per-flavour "Capped Qty per Channel" = each child's product_limit for the
        // job's date. Loaded once for all blind flavours (one indexed query), unless
        // the driver chose "Bypass Capped Qty".
        $childLimitMap = collect();
        if (! $ignoreLimit && optional($opsJobItem->opsJob)->date) {
            $childIds = collect();
            foreach ($opsJobItem->opsJobItemChannels as $channel) {
                foreach (($channel->children ?? []) as $c) {
                    $childIds->push((int) $c->child_product_id);
                }
            }
            $childIds = $childIds->unique()->values();
            if ($childIds->isNotEmpty()) {
                $childLimitMap = DB::table('product_limits')
                    ->whereIn('product_id', $childIds->all())
                    ->where('date', $opsJobItem->opsJob->date->toDateString()) // DATE column — where() ≡ whereDate(), index-friendly
                    ->pluck('qty', 'product_id');
            }
        }

        $childCapFor = function ($childProductId) use ($childLimitMap, $ignoreLimit) {
            return (! $ignoreLimit && $childLimitMap->has($childProductId))
                ? (int) $childLimitMap->get($childProductId)
                : null;
        };

        foreach ($opsJobItem->opsJobItemChannels as $channel) {
            // The per-job frozen flavour set (snapshotted at channel creation) is the
            // single source of truth — a channel only has ledger rows if its product
            // was a blind housing AT THE TIME this job was created. This is immune to
            // later is_parent_sku toggles or product flavour edits.
            $children = $channel->children;
            if (! $children || $children->isEmpty()) {
                continue;
            }

            // Mirror the frontend's needed calc: live vendChannel pre-stock-in,
            // frozen channel once delivered (status >= 3). The To-Pick split stays
            // live (it follows current need); only the flavour SET is frozen.
            $vc = $channel->vendChannel;
            $capacity = $status >= 3 ? (int) $channel->capacity : (int) optional($vc)->capacity;
            $currentQty = $status >= 3 ? (int) $channel->qty : (int) optional($vc)->qty;
            $needed = max(0, $capacity - $currentQty);

            // Parent ("housing") cap limits the TOTAL across flavours; per-flavour caps
            // limit each flavour, and the allocator redistributes around capped ones.
            $parentCap = (! $ignoreLimit && optional($channel->product)->max_ops_job_pick_limit !== null)
                ? (int) $channel->product->max_ops_job_pick_limit
                : null;
            if ($parentCap !== null) {
                $needed = min($needed, max(0, $parentCap));
            }

            $allocInput = $children->map(fn ($c) => [
                'key' => (int) $c->child_product_id,
                'weight' => (int) $c->weight_pct,
                'available' => (bool) (optional($c->childProduct)->is_available ?? true),
                'cap' => $childCapFor((int) $c->child_product_id),
                'sort' => (int) $c->sort,
            ])->all();

            $alloc = \App\Services\BlindSkuService::allocateToPick($needed, $allocInput);

            $channel->blind_children = $children->map(function ($c) use ($alloc, $childCapFor) {
                $cp = $c->childProduct;

                return [
                    'child_product_id' => (int) $c->child_product_id,
                    'code' => $cp?->code,
                    'name' => $cp?->name,
                    'thumbnail_url' => optional($cp?->thumbnail)->full_url,
                    'weight_pct' => (int) $c->weight_pct,
                    'to_pick' => $alloc[(int) $c->child_product_id] ?? 0,
                    'is_available' => (bool) ($cp?->is_available ?? true),
                    'cap' => $childCapFor((int) $c->child_product_id),
                ];
            })->values()->all();
        }
    }

    public function assign(Request $request)
    {
        $vendsID = $request->vends_id;
        $driverID = $request->driver_id;
        $date = $request->date;

        $opsJob = OpsJob::where('date', $date)
            ->where('delivered_by', $driverID)
            ->where('operator_id', auth()->user()->operator_id)
            ->first();

        if (! $opsJob) {
            $opsJob = $this->createWithUniqueCode([
                'created_by' => auth()->id(),
                'date' => $date,
                'delivered_by' => $driverID,
                'operator_id' => auth()->user()->operator_id,
                'updated_by' => null,
                'updated_at' => null,
            ]);
        }

        foreach ($vendsID as $vendID) {
            $this->createOpsJobItem($opsJob->id, $vendID);
        }
    }

    public function createItem(Request $request, $id)
    {
        $this->scopedOpsJob($id);

        $this->createOpsJobItem($id, $request->vend_id);
    }

    public function changeItemStatus(Request $request, $id)
    {
        $opsJobItem = $this->scopedOpsJobItem($id);

        if ($request->nextStatus) {
            switch ($request->nextStatus) {
                case 99:
                    $opsJobItem->status = OpsJob::STATUS_CANCELLED;
                    $opsJobItem->cancelled_at = Carbon::now();
                    $opsJobItem->cancelled_by = auth()->id();
                    $opsJobItem->save();
                    // Cancelled items are excluded from stock-in display, so the
                    // freeze no longer applies.
                    $opsJobItem->clearFreeze();
                    break;
                case -1:
                    $opsJobItem->opsJobItemChannels()->delete();
                    $opsJobItem->attachments()->delete();
                    $opsJobItem->delete();

                    return redirect()->route('ops-jobs');
            }
        }

        return redirect()->back();
    }

    public function itemCashCollected(Request $request, $opsJobItemID)
    {
        $opsJobItem = $this->scopedOpsJobItem($opsJobItemID);
        $opsJobItem->update([
            'is_cash_collected' => true,
            'cash_amount' => $request->cash_amount ? $request->cash_amount : 0,
            'cashless_amount' => $request->cashless_amount ? $request->cashless_amount : 0,
            'temp_cash_amount_from_vmc' => $request->temp_cash_amount_from_vmc ? $request->temp_cash_amount_from_vmc : 0,
        ]);

        return redirect()->back();
    }

    public function renumberItems(Request $request, $id)
    {
        // Same gate as the Route page's Renumber button: rewriting a route is an
        // operations-admin action, and a completed job's visiting order is
        // history — never rewrite it. (The MCP apply_route_sequence tool
        // enforces the same permission; the endpoint must too.)
        abort_unless(auth()->user()?->can('admin-access operations'), 403);

        $opsJob = $this->scopedOpsJob($id);

        // Tasks are always renumberable (the Route page treats every task as
        // pending), so their presence keeps the route editable even when every
        // item has been delivered.
        abort_unless(
            $opsJob->opsJobItems()->where('status', '<', OpsJob::STATUS_DELIVERED)->exists()
                || OpsJobStopRegistry::hasReorderableStops($opsJob),
            403,
            'This job is completed — its route can no longer be renumbered.'
        );

        // ---------------------------------------------------------------
        // Build a merged ordered list from the request.
        // Each entry has: { type: 'item'|'task', id: int }
        // The frontend sends them in the desired final sequence order.
        //
        // Legacy format (opsJobItems only) is still supported so existing
        // callers (Route.vue) don't break before they are updated.
        // ---------------------------------------------------------------

        $mergedOrder = collect($request->mergedOrder ?? []);

        if ($mergedOrder->isNotEmpty()) {
            // New unified format
            $sequence = 1;
            foreach ($mergedOrder as $entry) {
                // Scoped to this job inside the registry: only own stops move.
                OpsJobStopRegistry::applySequence($opsJob, $entry['type'] ?? null, $entry['id'], $sequence);
                $sequence++;
            }
        } else {
            // Legacy: only opsJobItems provided
            $opsJobItems = collect($request->opsJobItems ?? []);
            $ids = $opsJobItems->pluck('id')->filter()->toArray();

            if (! empty($ids)) {
                $opsJob->opsJobItems()
                    ->orderByRaw('FIELD(id, '.implode(',', array_map('intval', $ids)).')')
                    ->get()
                    ->each(function ($opsJobItem, $index) {
                        $opsJobItem->update(['sequence' => $index + 1]);
                    });
            }

            // Also renumber tasks after items when using legacy format
            $opsJobTasks = collect($request->opsJobTasks ?? []);
            $taskIds = $opsJobTasks->pluck('id')->filter()->toArray();

            if (! empty($taskIds)) {
                $startSeq = count($ids) + 1;
                $opsJob->opsJobTasks()
                    ->orderByRaw('FIELD(id, '.implode(',', array_map('intval', $taskIds)).')')
                    ->get()
                    ->each(function ($task, $index) use ($startSeq) {
                        $task->update(['sequence' => $startSeq + $index]);
                    });
            }
        }

        return redirect()->back();
    }

    public function route(Request $request, $id)
    {
        $opsJob = OpsJob::query()
            ->with([
                'deliveredBy',
                'opsJobItems' => function ($query) use ($request) {
                    $query
                        ->leftJoin('customers', 'customers.id', '=', 'ops_job_items.customer_id')
                        ->leftJoin('addresses', function ($query) {
                            $query->on('addresses.modelable_id', '=', 'customers.id')
                                ->where('addresses.modelable_type', '=', 'App\Models\Customer')
                                ->where('addresses.type', '=', 2)
                                ->limit(1);
                        })
                        ->select('ops_job_items.*', 'postcode AS delivery_postcode');

                    // Route.vue only offers two sort headers, and an unknown
                    // key would 500 — same guard as edit().
                    $sortKey = in_array($request->sortKey, ['sequence', 'delivery_postcode'], true)
                        ? $request->sortKey
                        : null;

                    $query->when($sortKey, function ($query, $search) use ($request) {
                        $query->orderBy($search, filter_var($request->sortBy, FILTER_VALIDATE_BOOLEAN) ? 'asc' : 'desc');
                    }, function ($query) {
                        $query->orderByRaw('ISNULL(ops_job_items.sequence), ops_job_items.sequence ASC')->orderBy('postcode');
                    });
                },
                'opsJobItems.customer.deliveryAddress',
                'opsJobItems.opsJobItemChannels',
                'opsJobItems.statusBy',
                'opsJobItems.vend.vendPrefix',
                // Tasks are loaded separately; Route.vue merges them into the items array
                'opsJobTasks' => fn ($q) => $q->orderByRaw('ISNULL(sequence), sequence ASC'),
                'serviceNotices' => fn ($q) => $q->with('vend', 'customer.deliveryAddress', 'items:id,service_notice_id,status')->orderByRaw('ISNULL(sequence), sequence ASC'),
                'stockChecks' => fn ($q) => $q->with('vend', 'customer.deliveryAddress', 'channels')->orderByRaw('ISNULL(sequence), sequence ASC'),
            ])
            ->find($id);
        $this->assertWithinViewerCeiling($opsJob);

        $opsJobAddresses = $opsJob->opsJobItems->pluck('customer.deliveryAddress')->filter()->unique('id');

        return Inertia::render('OpsJob/Route', [
            'destinationAddresses' => AddressResource::collection(
                Address::where('type', '100')
                    ->latest()
                    ->get()
            ),
            'originAddresses' => AddressResource::collection(
                Address::where('type', '90')
                    ->latest()
                    ->get()
            ),
            'mapApiKey' => $this->mapService->getMapApiKeyByUser(auth()->user()),
            'opsJob' => OpsJobResource::make($opsJob),
        ]);
    }

    public function saveSequence(Request $request, $id)
    {
        // Same gate as renumberItems: this endpoint performs the identical
        // sequence rewrite (with caller-chosen numbers, even) — an ungated
        // /sequence would make the /renumber gate pointless.
        abort_unless(auth()->user()?->can('admin-access operations'), 403);

        $opsJob = $this->scopedOpsJob($id);

        abort_unless(
            $opsJob->opsJobItems()->where('status', '<', OpsJob::STATUS_DELIVERED)->exists()
                || OpsJobStopRegistry::hasReorderableStops($opsJob),
            403,
            'This job is completed — its route can no longer be resequenced.'
        );

        // New unified path: mergedOrder with type markers
        if ($request->has('mergedOrder') && is_array($request->mergedOrder)) {
            foreach ($request->mergedOrder as $entry) {
                OpsJobStopRegistry::applySequence($opsJob, $entry['type'] ?? null, $entry['id'], $entry['generated_sequence']);
            }

            return redirect()->back();
        }

        // Legacy path: opsJobItems array only
        foreach ($request->opsJobItems as $opsJobItemRequest) {
            if (isset($opsJobItemRequest['isOpsJobItem']) and $opsJobItemRequest['isOpsJobItem'] == false) {
                continue;
            }
            // Skip synthetic task entries injected by Route.vue
            if (isset($opsJobItemRequest['_isTask']) and $opsJobItemRequest['_isTask'] == true) {
                continue;
            }
            $opsJobItem = $this->scopedOpsJobItem($opsJobItemRequest['id']);
            $opsJobItem->update([
                'sequence' => $opsJobItemRequest['generated_sequence'],
            ]);
        }

        return redirect()->back();
    }

    public function settleItemChannelError($opsJobItemChannelID)
    {
        $opsJobItemChannel = $this->scopedOpsJobItemChannel($opsJobItemChannelID);
        $opsJobItemChannel->update([
            'error_settled_at' => Carbon::now(),
            'is_error_settle' => true,
        ]);

        return redirect()->back();
    }

    public function store(Request $request)
    {
        $request->validate([
            'date' => 'required',
            'delivered_by' => 'required',
        ]);

        try {
            $opsJob = $this->createWithUniqueCode([
                'created_by' => auth()->id(),
                'date' => $request->date,
                'delivered_by' => $request->delivered_by,
                'operator_id' => auth()->user()->operator_id,
                'updated_by' => null,
                'updated_at' => null,
            ]);
        } catch (QueryException $exception) {
            if ($exception->getCode() === '23000') {
                throw ValidationException::withMessages([
                    'delivered_by' => __('Unable to create the job because a duplicate code was generated. Please try again.'),
                ]);
            }

            throw $exception;
        }

        return redirect()->route('ops-jobs');
    }

    public function delete($id)
    {
        $opsJob = $this->scopedOpsJob($id);

        if ($opsJob->opsJobItems) {
            foreach ($opsJob->opsJobItems as $opsJobItem) {
                if ($opsJobItem->opsJobItemChannels) {
                    $opsJobItem->opsJobItemChannels()->delete();
                }
            }

            $opsJob->opsJobItems()->delete();
        }
        $opsJob->delete();

        return redirect()->route('ops-jobs');
    }

    public function deleteItem($id)
    {
        $opsJobItem = $this->scopedOpsJobItem($id);
        $opsJobId = $opsJobItem->ops_job_id;

        if ($opsJobItem->cms_transaction_id) {
            $this->opsJobService->deleteJobItemCMSTransaction($id);
        }

        if ($opsJobItem->opsJobItemChannels) {
            $opsJobItem->opsJobItemChannels()->delete();
        }

        $opsJobItem->delete();

        return redirect('/ops-jobs/'.$opsJobId.'/edit');
    }

    public function toggleIsIgnoreLimit(Request $request, $id)
    {
        $opsJobItem = $this->scopedOpsJobItem($id);
        $opsJobItem->update([
            'is_ignore_limit' => ! $opsJobItem->is_ignore_limit,
        ]);

        return redirect()->back();
    }

    public function undoItemStatus($id)
    {
        $scoped = $this->scopedOpsJobItem($id);
        $seen = (string) $scoped->status;

        // Undo Picked rewrites each line's qty to the picking snapshot: undo the stock-take first.
        if (\App\Services\Freezer\FreezerStockTake::blocksUndoPicked($scoped)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'stock_take' => __('Undo the stock-take first, then Undo Picked.'),
            ]);
        }

        // Same claim as confirmItem: a double-tapped Undo Stock In takes a freezer's refill back
        // out once, and never turns into an Undo Picked.
        DB::transaction(function () use ($id, $seen) {
            $opsJobItem = OpsJobItem::whereKey($id)->lockForUpdate()->firstOrFail();
            if ((string) $opsJobItem->status === $seen) {
                $this->undoItemStatusLocked($opsJobItem);
            }
        });

        return redirect()->back();
    }

    private function undoItemStatusLocked(OpsJobItem $opsJobItem): void
    {
        switch ($opsJobItem->status) {
            case OpsJob::STATUS_PICKED:
                $opsJobItem->status = OpsJob::STATUS_PENDING;
                $opsJobItem->last_picked_at = $opsJobItem->picked_at; // Save last picked date
                $opsJobItem->picked_at = null;
                $opsJobItem->picked_by = null;
                $opsJobItem->undo_picked_at = Carbon::now();
                $opsJobItem->undo_picked_by = auth()->id();
                $opsJobItem->refillable_amount = null;
                $opsJobItem->refillable_count = null;
                $opsJobItem->save();

                // ✅ Restore saved `picked_before_qty` to `qty`
                foreach ($opsJobItem->opsJobItemChannels as $channel) {
                    $channel->update([
                        'qty' => $channel->picked_before_qty,
                        'picked_qty' => 0, // optionally reset picked_qty too
                    ]);

                    if ($channel->saved_picked_qty != 0) {
                        ProductMovement::create([
                            'product_id' => $channel->product_id,
                            'type' => ProductMovement::TYPE_UNDO_PICKED,
                            'qty' => $channel->saved_picked_qty,
                            'operator_id' => $opsJobItem->opsJob->operator_id,
                            'user_id' => auth()->id(),
                            'batch_number' => $opsJobItem->id + 25000,
                            'created_at' => Carbon::now(),
                            'updated_at' => Carbon::now(),
                        ]);
                    }
                }
                break;
            case OpsJob::STATUS_DELIVERED:
                $opsJobItem->status = OpsJob::STATUS_PICKED;
                $opsJobItem->completed_at = null;
                $opsJobItem->completed_by = null;
                $opsJobItem->undo_completed_at = Carbon::now();
                $opsJobItem->undo_completed_by = auth()->id();
                $opsJobItem->save();
                $this->revertCityboxCountOnUndo($opsJobItem);
                app(\App\Services\Freezer\FreezerStockLedger::class)->undoStockIn($opsJobItem);
                app(\App\Services\Freezer\OnePageStockIn::class)->undo($opsJobItem, auth()->user());
                break;
            case OpsJob::STATUS_VERIFIED:
                $opsJobItem->status = OpsJob::STATUS_DELIVERED;
                $opsJobItem->verified_at = null;
                $opsJobItem->verified_by = null;
                $opsJobItem->undo_verified_at = Carbon::now();
                $opsJobItem->undo_verified_by = auth()->id();
                $opsJobItem->save();
                break;
            case OpsJob::STATUS_FLAGGED:
                $opsJobItem->status = OpsJob::STATUS_DELIVERED;
                $opsJobItem->flagged_at = null;
                $opsJobItem->flagged_by = null;
                $opsJobItem->undo_flagged_at = Carbon::now();
                $opsJobItem->undo_flagged_by = auth()->id();
                $opsJobItem->save();
                break;
        }

        // Undoing the stock-in (status now below STATUS_DELIVERED) releases the
        // freeze so the row re-derives from live data again.
        if ((int) $opsJobItem->status < (int) OpsJob::STATUS_DELIVERED) {
            $opsJobItem->clearFreeze();
        }
    }

    /**
     * Smart Chiller (Brian, 2026-09-03): Undo Stock In also puts CityBox back to
     * the pre-restock count, so their portal matches mark1. Only when the push
     * had gone through ('ok'); queued + retried like the push, never blocks the undo.
     */
    private function revertCityboxCountOnUndo(OpsJobItem $opsJobItem): void
    {
        if ($opsJobItem->citybox_submit_status !== 'ok' || ! config('citybox.openapi.enabled')) {
            return;
        }
        try {
            $vend = $opsJobItem->vend;
            if (! $vend || ! $vend->isSmartChiller() || ! $vend->citybox_equipment_id) {
                return;
            }
            $opsJobItem->forceFill(['citybox_submit_status' => 'reverting', 'citybox_submit_error' => null])->saveQuietly();
            \App\Jobs\SubmitCityboxCount::dispatch($opsJobItem->id, true)->onQueue('high')->afterCommit();
        } catch (\Throwable $e) {
            Log::warning('Could not queue CityBox count revert for ops_job_item '.$opsJobItem->id.': '.$e->getMessage());
        }
    }

    /**
     * Job-level edit. The only live caller is OpsJob/Edit.vue's "remarks"
     * save (it posts {id, vend_id, remarks}); date / driver reassignment is
     * accepted too, validated, but never `created_by`, `operator_id`, `status`,
     * `code` — those were mass-assignable from the raw request before
     * (audit M2-04).
     */
    public function update(Request $request, $id)
    {
        $opsJob = $this->scopedOpsJob($id);

        $data = $request->validate([
            'remarks' => 'sometimes|nullable|string|max:5000',
            'date' => 'sometimes|required|date',
            'delivered_by' => 'sometimes|required|integer|exists:users,id',
        ]);

        // A scoped viewer may only hand the job to a driver of their own
        // operator; operator 1 is unrestricted.
        $viewerOperatorId = OperatorVendFilterScope::viewerOperatorId();
        if (isset($data['delivered_by']) && $viewerOperatorId !== null) {
            $driverOperatorId = (int) User::whereKey($data['delivered_by'])->value('operator_id');
            if ($driverOperatorId !== $viewerOperatorId) {
                throw ValidationException::withMessages([
                    'delivered_by' => __('You can only assign drivers of your own operator.'),
                ]);
            }
        }

        if ($data !== []) {
            $opsJob->update(array_merge($data, [
                'updated_by' => auth()->id(),
            ]));
        }

        return redirect()->back();
    }

    public function updateItem(Request $request, $id)
    {
        $opsJobItem = $this->scopedOpsJobItem($id);

        if ($request->cash_amount or $request->temp_cash_amount_from_vmc or $request->cashless_amount or $request->remarks) {
            $opsJobItem->update([
                'cash_amount' => $request->cash_amount,
                'cashless_amount' => $request->cashless_amount,
                'temp_cash_amount_from_vmc' => $request->temp_cash_amount_from_vmc,
                'remarks' => $request->remarks,
                'updated_at' => Carbon::now(),
                'updated_by' => auth()->id(),
            ]);
        }

        if ($request->has('sequence')) {
            $opsJobItem->update([
                'sequence' => $request->sequence,
                'updated_at' => Carbon::now(),
                'updated_by' => auth()->id(),
            ]);
        }

        if ($request->delivered_by or $request->date) {
            if (($request->delivered_by != $opsJobItem->opsJob->delivered_by) or ($request->date != $opsJobItem->opsJob->date)) {
                $opsJob = OpsJob::firstOrCreate([
                    'date' => $request->date,
                    'delivered_by' => $request->delivered_by,
                ], [
                    'code' => $this->runningNumberService->getRunningCode(new OpsJob),
                    'created_by' => auth()->id(),
                    'operator_id' => auth()->user()->operator_id,
                    'updated_by' => auth()->id(),
                    'updated_at' => Carbon::now(),
                ]);

                $opsJobItem->update([
                    'ops_job_id' => $opsJob->id,
                    'updated_at' => Carbon::now(),
                    'updated_by' => auth()->id(),
                ]);

                $opsJobItem->opsJobItemChannels()->update([
                    'ops_job_id' => $opsJob->id,
                ]);
            }
        }

        return redirect()->back();
    }

    public function batchUpdateItems(Request $request)
    {
        $request->validate([
            'item_ids' => 'nullable|array',
            'item_ids.*' => 'integer|exists:ops_job_items,id',
            'task_ids' => 'nullable|array',
            'task_ids.*' => 'integer|exists:ops_job_tasks,id',
            'delivered_by' => 'required|integer',
            'date' => 'required|date',
        ]);

        // At least one of item_ids or task_ids must be present
        $itemIds = $request->input('item_ids', []);
        $taskIds = $request->input('task_ids', []);

        if (empty($itemIds) && empty($taskIds)) {
            return redirect()->back()->withErrors(['item_ids' => 'At least one item or task must be selected.']);
        }

        // Resolve the target OpsJob ONCE before the loop.
        $targetOpsJob = OpsJob::firstOrCreate(
            [
                'date' => $request->date,
                'delivered_by' => $request->delivered_by,
                'operator_id' => auth()->user()->operator_id,
            ],
            [
                'code' => $this->runningNumberService->getRunningCode(new OpsJob),
                'created_by' => auth()->id(),
                'updated_by' => auth()->id(),
                'updated_at' => Carbon::now(),
            ]
        );

        // Move regular job items
        foreach ($itemIds as $itemId) {
            $opsJobItem = $this->scopedOpsJobItem($itemId);

            if ($opsJobItem->ops_job_id === $targetOpsJob->id) {
                continue;
            }

            $opsJobItem->update([
                'ops_job_id' => $targetOpsJob->id,
                'updated_at' => Carbon::now(),
                'updated_by' => auth()->id(),
            ]);

            $opsJobItem->opsJobItemChannels()->update([
                'ops_job_id' => $targetOpsJob->id,
            ]);
        }

        // Move tasks
        foreach ($taskIds as $taskId) {
            $task = OpsJobTask::findOrFail($taskId);

            if ($task->ops_job_id === $targetOpsJob->id) {
                continue;
            }

            $task->update([
                'ops_job_id' => $targetOpsJob->id,
                'updated_by' => auth()->id(),
                'updated_at' => Carbon::now(),
            ]);
        }

        return redirect()->back();
    }

    public function undoItemCashCollected(Request $request, $opsJobItemID)
    {
        $opsJobItem = $this->scopedOpsJobItem($opsJobItemID);
        $opsJobItem->update([
            'is_cash_collected' => false,
        ]);

        $opsJobItem->save();
    }

    public function updateStockAction(Request $request, $id)
    {
        $opsJobItem = $this->scopedOpsJobItem($id);
        $stockActionType = $request->stock_action_type;
        $this->assertStockActionAllowedForMachine($opsJobItem, $stockActionType);

        $hadStockAction = (bool) $opsJobItem->stock_action_type;
        $opsJobItem->update([
            'stock_action_type' => $stockActionType,
        ]);

        // Driver tasks are for a plain freezer visit only (Brian, 2026-11-29): a Stock Action clears the ticks.
        if ($stockActionType) {
            \App\Services\Freezer\FreezerStockTake::clearTasks($opsJobItem);
        }

        if ($stockActionType === 'implement_new_mapping') {
            $this->applyNewMappingToItem($opsJobItem);
        } elseif (in_array($stockActionType, OpsJobItem::AUTO_PICK_STOCK_ACTIONS, true)) {
            // Remove any upcoming products first
            $opsJobItem->opsJobItemChannels()->where('is_upcoming_product', true)->delete();
            $this->applyReturnStockToItem($opsJobItem);

            // No warehouse picking needed — auto-advance to Picked immediately
            if ($opsJobItem->status == OpsJob::STATUS_PENDING) {
                $stats = DB::table('ops_job_item_channels as ojic')
                    ->join('ops_jobs as oj', 'oj.id', '=', DB::raw($opsJobItem->ops_job_id))
                    ->join('vend_channels as vc', 'ojic.vend_channel_id', '=', 'vc.id')
                    ->leftJoin('products as p', 'vc.product_id', '=', 'p.id')
                    ->leftJoin(DB::raw('(
                        SELECT id, product_id, qty, date
                        FROM (
                            SELECT id, product_id, qty, date,
                                ROW_NUMBER() OVER (PARTITION BY product_id, date ORDER BY id DESC) as rn
                            FROM product_limits
                        ) pl_inner
                        WHERE rn = 1
                    ) AS pl'), function ($join) {
                        $join->on('p.id', '=', 'pl.product_id')
                            ->on('pl.date', '=', 'oj.date');
                    })
                    ->where('ojic.ops_job_item_id', $opsJobItem->id)
                    ->selectRaw('
                        SUM(CASE WHEN p.is_available = 1 THEN GREATEST(CASE WHEN pl.id AND pl.qty < vc.capacity THEN (pl.qty - COALESCE(vc.qty, 0)) ELSE (vc.capacity - COALESCE(vc.qty, 0)) END, 0) ELSE 0 END * vc.amount) as refillable_amount,
                        SUM(CASE WHEN p.is_available = 1 THEN GREATEST(CASE WHEN pl.id AND pl.qty < vc.capacity THEN (pl.qty - COALESCE(vc.qty, 0)) ELSE (vc.capacity - COALESCE(vc.qty, 0)) END, 0) ELSE 0 END) as refillable_count
                    ')->first();

                $opsJobItem->update([
                    'status' => OpsJob::STATUS_PICKED,
                    'picked_by' => auth()->id(),
                    'picked_at' => Carbon::now(),
                    'undo_picked_at' => null,
                    'undo_picked_by' => null,
                    'refillable_amount' => $stats ? $stats->refillable_amount : 0,
                    'refillable_count' => $stats ? $stats->refillable_count : 0,
                ]);
            }
        } else {
            // Remove any upcoming products if we are clearing or changing action
            $opsJobItem->opsJobItemChannels()->where('is_upcoming_product', true)->delete();
            // Reset channels to normal (clear any negative picked_qty set by return_stock)
            $opsJobItem->opsJobItemChannels()->where('is_upcoming_product', false)->update([
                'picked_qty' => null,
                'saved_picked_qty' => null,
            ]);
            // The action had cleared the ticks: the due row comes back. Never on an item the office unticked itself.
            if ($hadStockAction) {
                \App\Services\Freezer\FreezerRowRotation::tickDueRow($opsJobItem);
            }
        }

        return redirect()->back()->with('success', __('Stock Action updated successfully.'));
    }

    public function undoStockAction(Request $request, $id)
    {
        $opsJobItem = $this->scopedOpsJobItem($id);

        // Only allow undo when in Picked status with an auto-pick stock action
        if (
            $opsJobItem->status != OpsJob::STATUS_PICKED ||
            ! $opsJobItem->isAutoPickAction()
        ) {
            return redirect()->back()->with('error', __('Cannot undo stock action for this item.'));
        }

        // Clear stock action and revert to Pending
        $opsJobItem->update([
            'stock_action_type' => null,
            'status' => OpsJob::STATUS_PENDING,
            'picked_by' => null,
            'picked_at' => null,
            'undo_picked_by' => auth()->id(),
            'undo_picked_at' => Carbon::now(),
            'refillable_amount' => null,
            'refillable_count' => null,
        ]);

        // Reset all channel picked quantities back to null (normal pending state)
        $opsJobItem->opsJobItemChannels()->update([
            'picked_qty' => null,
            'saved_picked_qty' => null,
            'picked_before_qty' => null,
        ]);
        \App\Services\Freezer\FreezerRowRotation::tickDueRow($opsJobItem);

        return redirect()->back()->with('success', __('Stock action cleared and item reverted to Pending.'));
    }

    public function updateJobStockAction(Request $request, $id)
    {
        $opsJob = $this->scopedOpsJob($id);
        $opsJob->update([
            'stock_action_type' => $request->stock_action_type,
        ]);

        foreach ($opsJob->opsJobItems as $item) {
            // Actions the item's machine kind refuses (Vend::disallowedStockActions —
            // a Smart Chiller: implement_new_mapping, melted_stock) must NOT land on
            // the item: completion keys on stock_action_type to run the old-stock
            // auto-return, the channel-frame push or the melted discard. A mixed
            // job leaves such items without a stock action instead of failing.
            $ruleVend = $this->vendForStockActionRule($item);
            if ($ruleVend && ! $ruleVend->allowsStockAction($request->stock_action_type)) {
                $hadStockAction = (bool) $item->stock_action_type;
                $item->update(['stock_action_type' => null]);
                $item->opsJobItemChannels()->where('is_upcoming_product', true)->delete();
                if ($hadStockAction) {
                    \App\Services\Freezer\FreezerRowRotation::tickDueRow($item);
                }

                continue;
            }

            $hadStockAction = (bool) $item->stock_action_type;
            $item->update(['stock_action_type' => $request->stock_action_type]);
            if ($request->stock_action_type) {
                \App\Services\Freezer\FreezerStockTake::clearTasks($item);
            }
            if ($request->stock_action_type === 'implement_new_mapping') {
                $this->applyNewMappingToItem($item);
            } elseif (in_array($request->stock_action_type, OpsJobItem::AUTO_PICK_STOCK_ACTIONS, true)) {
                $item->opsJobItemChannels()->where('is_upcoming_product', true)->delete();
                $this->applyReturnStockToItem($item);
            } else {
                $item->opsJobItemChannels()->where('is_upcoming_product', true)->delete();
                if ($hadStockAction) {
                    \App\Services\Freezer\FreezerRowRotation::tickDueRow($item);
                }
            }
        }

        return redirect()->back()->with('success', __('Job Stock Action updated successfully.'));
    }

    /**
     * Hide a not-yet-effective upcoming product mapping from the ops-job UI.
     *
     * The upcoming mapping (and the "implement new mapping" preview that reads
     * vend.upcomingProductMapping / vend.productMapping.upcomingProductMapping
     * on the frontend) must only surface on/after the start date declared on
     * the current mapping. When the start date is in the future we null those
     * loaded relations so the serializer emits nothing — matching the gating
     * applied to the frozen snapshot and the stock action itself. No start
     * date declared => effective, so this is a no-op (rule ignored).
     */
    private function gateUpcomingMappingByStartDate($opsJobItem)
    {
        $vend = $opsJobItem->vend;
        if (! $vend) {
            return;
        }

        $currentMapping = $vend->productMapping;
        if ($currentMapping && $currentMapping->isUpcomingMappingEffective()) {
            return;
        }
        if (! $currentMapping) {
            return;
        } // no current mapping => no declared start date

        $vend->setRelation('upcomingProductMapping', null);
        $currentMapping->setRelation('upcomingProductMapping', null);
    }

    /**
     * Stock actions a machine kind cannot perform. Today: "implement new
     * mapping" on a Smart Chiller (supplier-owned planogram, no APK to push
     * to). Item-level only; the job-level bulk path skips per item instead.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    private function assertStockActionAllowedForMachine(OpsJobItem $opsJobItem, ?string $stockActionType): void
    {
        $vend = $this->vendForStockActionRule($opsJobItem);
        if (! $vend || $vend->allowsStockAction($stockActionType)) {
            return;
        }
        $label = match ($stockActionType) {
            'implement_new_mapping' => 'Implement New Mapping',
            'melted_stock' => 'Melted Ice Cream',
            default => ucfirst(str_replace('_', ' ', (string) $stockActionType)),
        };
        throw \Illuminate\Validation\ValidationException::withMessages([
            'stock_action_type' => $label.' does not apply to a '.(Vend::MACHINE_TYPE_MAPPINGS[$vend->machine_type] ?? $vend->machine_type).'.',
        ]);
    }

    /**
     * The item's machine for the stock-action rule (Vend::disallowedStockActions).
     * Unscoped on purpose: the rule is about the machine kind, not about what
     * the viewer may see, and a driver's operator scope must not hide it.
     */
    private function vendForStockActionRule(OpsJobItem $opsJobItem): ?Vend
    {
        return Vend::withoutGlobalScopes()->find($opsJobItem->vend_id);
    }

    private function applyNewMappingToItem($opsJobItem)
    {
        $vend = $opsJobItem->vend;
        if (! $vend) {
            return;
        }
        $currentMapping = $vend->productMapping;
        // Prefer the vend's OWN manually-set upcoming mapping, falling back to the
        // current mapping's preset upcoming. This mirrors the promotion logic
        // ($vend->upcoming_product_mapping_id ?: currentMapping preset) so the
        // products staged for "implement new mapping" match the per-machine
        // upcoming an operator set manually on the Setting/Edit form.
        $upcomingMapping = $vend->upcomingProductMapping ?: $currentMapping?->upcomingProductMapping;

        if (! $upcomingMapping) {
            return;
        }

        // Respect the declared start date: the upcoming mapping only takes
        // effect on/after it. Before then, the "new mapping" must not appear —
        // clear any previously-applied upcoming channels and skip. When no
        // start date is declared, isUpcomingMappingEffective() returns true so
        // behaviour is unchanged.
        if ($currentMapping && ! $currentMapping->isUpcomingMappingEffective()) {
            $opsJobItem->opsJobItemChannels()->where('is_upcoming_product', true)->delete();

            return;
        }

        $currentItems = $currentMapping ? $currentMapping->productMappingItems : collect();
        $upcomingItems = $upcomingMapping->productMappingItems;

        $opsJobItem->opsJobItemChannels()->where('is_upcoming_product', true)->delete();

        // A SKU-stocked machine (freezer, chiller) diffs by PRODUCT, not by slot (Brian,
        // 2026-09-22): a SKU that merely moves to another code is the same stock and
        // stages nothing. The per-code loop below is the vending machine's.
        if ($vend->isSkuStocked()) {
            $this->applyNewMappingBySku($opsJobItem, $vend, $currentItems, $upcomingMapping);

            return;
        }

        foreach ($upcomingItems as $uItem) {
            $cItem = $currentItems->where('channel_code', $uItem->channel_code)->first();

            if ($cItem && $cItem->product_id != $uItem->product_id) {
                // Product changed for this channel!
                // 1. Find the existing Ojic (Current slot)
                $ojic = $opsJobItem->opsJobItemChannels()
                    ->where('vend_channel_code', $uItem->channel_code) // Match physical slot code
                    ->where('is_upcoming_product', false)
                    ->first();

                if ($ojic) {
                    // Update current ojic: "To Pick Qty for current product isnt applicable anymore"
                    $ojic->update([
                        'picked_qty' => -$ojic->qty,
                        'saved_picked_qty' => -$ojic->qty,
                    ]);

                    $defaultPickedQty = $this->upcomingDefaultPickedQty($opsJobItem, $uItem->product);

                    // 2. Create New Ojic for Upcoming Product
                    $opsJobItem->opsJobItemChannels()->create([
                        'ops_job_id' => $opsJobItem->ops_job_id,
                        'ops_job_item_id' => $opsJobItem->id,
                        'vend_channel_id' => $ojic->vend_channel_id,
                        'vend_channel_code' => $ojic->vend_channel_code,
                        'vend_code' => $ojic->vend_code,
                        'product_id' => $uItem->product_id,
                        // A vending slot's capacity is the slot's; a chiller channel's is the SKU's.
                        'capacity' => $vend->isSmartChiller() ? (int) ($uItem->product?->chiller_slot_qty ?? 0) : $ojic->capacity,
                        'qty' => 0, // NEW product, machine is empty for it
                        'picked_qty' => $defaultPickedQty, // default chosen 'To Pick Qty' (limit/disabled-aware)
                        'saved_picked_qty' => $defaultPickedQty,
                        'is_upcoming_product' => true,
                        'amount' => $ojic->amount, // Copy price
                    ]);
                }
            }
        }

        // Handle removed channels (cleared off without any upcoming mapping)
        foreach ($currentItems as $cItem) {
            $uItem = $upcomingItems->where('channel_code', $cItem->channel_code)->first();

            if (! $uItem) {
                // Product changed for this channel! (Completely removed)
                $ojic = $opsJobItem->opsJobItemChannels()
                    ->where('vend_channel_code', $cItem->channel_code)
                    ->where('is_upcoming_product', false)
                    ->first();

                if ($ojic) {
                    // Update current ojic: to be cleared off
                    $ojic->update([
                        'picked_qty' => -$ojic->qty,
                        'saved_picked_qty' => -$ojic->qty,
                    ]);
                }
            }
        }
    }

    /**
     * Stage an "implement new mapping" swap on a SKU-stocked machine by comparing the
     * two mappings' PRODUCT sets (Brian, 2026-09-22):
     *   - a SKU in both (whether or not its code moved): nothing to stage — its row and
     *     qty ride along, the post-swap sync only relabels the position;
     *   - a SKU only in the current mapping: cleared off (pick = -qty), and returned to
     *     the warehouse on completion by enforceMappingSwapReturns();
     *   - a SKU only in the upcoming mapping: one is_upcoming_product row at qty 0, hung
     *     on the SKU's vend_channels row — reused if a retired one exists, else created
     *     inactive with no position (a negative code) so it cannot collide with a live
     *     label; the post-swap sync gives it its real code and activates it.
     */
    private function applyNewMappingBySku($opsJobItem, Vend $vend, $currentItems, ProductMapping $upcomingMapping): void
    {
        $upcoming = app(\App\Services\Stock\SkuPlanogram::class)->forMapping($upcomingMapping->id, (string) $vend->machine_type);
        $currentProducts = $currentItems->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->flip()->all();

        foreach ($opsJobItem->opsJobItemChannels()->where('is_upcoming_product', false)->with('vendChannel:id,capacity')->get() as $ojic) {
            if (! isset($upcoming[(int) $ojic->product_id])) {
                $ojic->update(['picked_qty' => -$ojic->qty, 'saved_picked_qty' => -$ojic->qty]);

                continue;
            }
            // A SKU that stays but whose capacity changes (Brian, 2026-11-21, 50001 job 60785: Basque
            // Cheesecake 10 -> 5) must be picked to the NEW capacity. A To Pick Qty frozen under the old
            // capacity would over- or under-pick, so it goes back to live; the job page then reads the
            // new capacity from `upcomingSkuCapacities`.
            if ((int) $upcoming[(int) $ojic->product_id]->capacity !== (int) ($ojic->vendChannel?->capacity ?? $ojic->capacity)) {
                $ojic->update(['picked_qty' => null, 'saved_picked_qty' => null]);
            }
        }

        $prices = [];
        if ($vend->isSmartFreezer() && ($type = $vend->serverPriceType())) {
            $prices = \App\Models\SellingPrice::whereIn('product_id', array_keys($upcoming))->where('type', $type)
                ->get()->mapWithKeys(fn ($p) => [(int) $p->product_id => (int) $p->getRawOriginal('amount')])->all();
        }

        foreach ($upcoming as $productId => $slot) {
            if (isset($currentProducts[$productId])) {
                continue;
            }
            $channel = \App\Models\VendChannel::where('vend_id', $vend->id)->where('product_id', $productId)->orderBy('id')->first();
            if (! $channel) {
                $channel = DB::transaction(function () use ($vend, $productId, $slot) {
                    $row = \App\Models\VendChannel::create([
                        'vend_id' => $vend->id, 'product_id' => $productId, 'code' => 0, 'suffix' => null,
                        'qty' => 0, 'capacity' => $slot->capacity, 'amount' => 0, 'is_active' => false,
                    ]);
                    $row->forceFill(['code' => -$row->id])->saveQuietly();

                    return $row;
                });
            }
            $product = \App\Models\Product::find($productId);
            // A SKU-stocked machine fills a new SKU to its capacity in the new mapping, never the
            // vending default of 10 (50001, 2026-11-21: a 1-unit cake came up as 10, outside the
            // 0..1 the page offers, so the box showed blank).
            $defaultPickedQty = $this->upcomingDefaultPickedQty($opsJobItem, $product, (int) $slot->capacity);
            $opsJobItem->opsJobItemChannels()->create([
                'ops_job_id' => $opsJobItem->ops_job_id,
                'ops_job_item_id' => $opsJobItem->id,
                'vend_channel_id' => $channel->id,
                'vend_channel_code' => $slot->code,
                'vend_code' => $vend->code,
                'product_id' => $productId,
                'capacity' => $slot->capacity,
                'qty' => 0,
                'picked_qty' => $defaultPickedQty,
                'saved_picked_qty' => $defaultPickedQty,
                'is_upcoming_product' => true,
                'amount' => $prices[$productId] ?? 0,
            ]);
        }
    }

    /**
     * Default "To Pick Qty" for a product arriving on a mapping swap, under the same
     * rules the live (unfrozen) row uses on the frontend:
     *   * product unavailable (disabled)        -> 0
     *   * daily product limit below the default -> the limit
     *     (machine qty for a NEW product is 0, so cap = limit itself)
     *   * is_ignore_limit on the item            -> limit not applied
     */
    private function upcomingDefaultPickedQty($opsJobItem, $product, ?int $default = null): int
    {
        $defaultPickedQty = max(0, $default ?? self::UPCOMING_DEFAULT_PICKED_QTY);
        if ($product && ! $product->is_available) {
            return 0;
        }
        if (! $opsJobItem->is_ignore_limit && $product) {
            $limit = ProductLimit::where('product_id', $product->id)
                ->whereDate('date', $opsJobItem->opsJob->date)
                ->value('qty');
            if ($limit !== null) {
                $defaultPickedQty = min($defaultPickedQty, max(0, (int) $limit));
            }
        }

        return $defaultPickedQty;
    }

    /**
     * Enforce the auto-return of the OLD product's remaining machine stock when
     * an "implement new mapping" swap removes it from a slot.
     *
     * A current channel (is_upcoming_product = false) whose physical slot
     * (vend_channel_code) has an upcoming replacement staged for a DIFFERENT
     * product must be stocked OUT: its Stock In (actual_qty) becomes -qty so the
     * return flows to CMS + inventory. Produces the exact same row state an
     * operator would by manually keying the negative Stock In.
     *
     * Guards:
     *  - Only current channels genuinely replaced by a different product (a
     *    concrete staged upcoming row), so it cannot misfire on a not-yet-
     *    effective / future-dated mapping (nothing is staged in that case).
     *  - Never overrides a return the operator already entered (actual_qty < 0),
     *    so manual / partial returns are preserved.
     *  - Idempotent: an already-negative actual_qty is left untouched on re-save.
     */
    private function enforceMappingSwapReturns($opsJobItem, ?int $targetMappingId = null)
    {
        $channels = $opsJobItem->opsJobItemChannels()->get();

        // SKU-stocked (Brian, 2026-09-22): a SKU the new mapping still carries — on
        // whatever code — stays in the machine; only a SKU that LEFT is returned.
        $vend = $opsJobItem->vend;
        if ($vend && $vend->isSkuStocked()) {
            // No mapping to move to = no swap, so nothing leaves. Undo Stock In does not undo the
            // mapping swap, so a second Stock In of the same "implement new mapping" job finds the
            // machine already on the new mapping with nothing upcoming: an empty "keep" here
            // returned EVERY SKU (50001, job 60255, 2026-11-10: five Stock Ins, each zeroing the
            // freezer). The vending branch below already does nothing without a staged row.
            if (! $targetMappingId) {
                return;
            }
            $keep = app(\App\Services\Stock\SkuPlanogram::class)->forMapping($targetMappingId, (string) $vend->machine_type);
            foreach ($channels as $ojic) {
                if ($ojic->is_upcoming_product || isset($keep[(int) $ojic->product_id]) || $ojic->actual_qty < 0) {
                    continue;
                }
                $ojic->update(['actual_before_qty' => $ojic->qty, 'actual_qty' => -$ojic->qty]);
            }

            return;
        }

        $upcomingByCode = $channels
            ->where('is_upcoming_product', true)
            ->keyBy('vend_channel_code');

        foreach ($channels as $ojic) {
            if ($ojic->is_upcoming_product) {
                continue;
            }

            $replacement = $upcomingByCode->get($ojic->vend_channel_code);
            $isReplaced = $replacement && $replacement->product_id != $ojic->product_id;
            if (! $isReplaced) {
                continue;
            }

            // Preserve an operator-entered return; only backfill the dropped ones.
            if ($ojic->actual_qty < 0) {
                continue;
            }

            $ojic->update([
                'actual_before_qty' => $ojic->qty,
                'actual_qty' => -$ojic->qty,
            ]);
        }
    }

    private function applyReturnStockToItem($opsJobItem)
    {
        // For return stock: no picking needed (0 from warehouse),
        // the stock-in (refill) will be negative of current qty (handled on frontend)
        $opsJobItem->opsJobItemChannels()
            ->where('is_upcoming_product', false)
            ->each(function ($ojic) {
                $ojic->update([
                    'picked_qty' => 0,
                    'saved_picked_qty' => 0,
                ]);
            });
    }

    public function updateItemRemarks(Request $request, $id)
    {
        $opsJobItem = $this->scopedOpsJobItem($id);
        $opsJobItem->update([
            'remarks' => $request->remarks,
            'remarks_updated_at' => Carbon::now(),
            'remarks_updated_by' => auth()->id(),
        ]);

        return redirect()->back();
    }

    public function uploadItemAttachments(Request $request, $id)
    {
        $opsJobItem = $this->scopedOpsJobItem($id);

        if ($request->files) {
            $files = $request->file('files');
            $dir = 'sys/ops-job-items';
            $storedPath = $files->storePublicly('sys/ops-job-items');
            $fileName = basename($storedPath);
            $url = Storage::url($storedPath);
            $opsJobItem->attachments()->create([
                'full_url' => $url,
                'local_url' => $dir.'/'.$fileName,
            ]);
        }

        return true;
    }

    public function verifyItem(Request $request, $id)
    {
        $opsJobItem = $this->scopedOpsJobItem($id);

        switch ($request->verify) {
            case 0:
                $opsJobItem->update([
                    'status' => OpsJob::STATUS_FLAGGED,
                    'flagged_by' => auth()->id(),
                    'flagged_at' => Carbon::now(),
                    'undo_flagged_at' => null,
                    'undo_flagged_by' => null,
                ]);
                break;
            case 1:
                $opsJobItem->update([
                    'status' => OpsJob::STATUS_VERIFIED,
                    'verified_by' => auth()->id(),
                    'verified_at' => Carbon::now(),
                    'undo_verified_at' => null,
                    'undo_verified_by' => null,
                ]);
                break;
        }

        return redirect()->back();
    }

    private function createOpsJobItem($opsJobID, $vendID)
    {
        $vend = Vend::with('vendChannels')->find($vendID);
        $opsJob = OpsJob::find($opsJobID);

        $hasAnyUndoneOpsJobItem = OpsJobItem::query()
            ->where('vend_id', $vendID)
            ->where('ops_job_id', $opsJobID)
            ->where('status', '<', OpsJob::STATUS_DELIVERED)
            ->exists();

        if (! $hasAnyUndoneOpsJobItem) {
            $opsJobItem = OpsJobItem::create([
                'customer_id' => $vend->customer_id,
                'ops_job_id' => $opsJobID,
                'vend_id' => $vendID,
                'status' => '1',
                'stock_in_flow' => OpsJobItem::stockInFlowFor($vend),
                'created_by' => auth()->id(),
                'updated_by' => auth()->id(),
            ]);

            foreach ($vend->vendChannels as $vendChannel) {
                // dd($vendChannel->toArray());
                $opsJobItem->opsJobItemChannels()->create([
                    'amount' => $vendChannel->amount,
                    'ops_job_id' => $opsJobItem->ops_job_id,
                    'product_id' => $vendChannel->product_id ?? 0,
                    'vend_channel_code' => $vendChannel->code,
                    'vend_channel_id' => $vendChannel->id,
                    'vend_code' => $vend->code,
                    'actual_qty' => 0,
                    'capacity' => $vendChannel->capacity,
                    'picked_qty' => 0,
                ]);
            }
            \App\Services\Freezer\FreezerRowRotation::tickDueRow($opsJobItem);
        }
        // sync next invoice date and next invoice driver
        // temporary disable to record ops job item without interffere with cms
        // $vend->customer->update([
        //     'next_invoice_date' => $opsJobItem->opsJob->date,
        //     'next_invoice_driver_id' => $opsJobItem->opsJob->delivered_by,
        // ]);
    }

    /**
     * Codes are unique across every operator, but each operator counts from its own highest code,
     * so a smaller operator's next number is often already held by a bigger one. It then takes the
     * number after the highest code anyone holds.
     */
    /**
     * Two people creating a job at the same moment are handed the same next code, and the unique key
     * refuses the second. That one takes the number after the highest again, up to three tries, instead
     * of a 500 on Assign Job(s) (audit CORE2-03).
     */
    private function createWithUniqueCode(array $attributes): OpsJob
    {
        $code = $this->generateUniqueOpsJobCode();
        for ($try = 1; ; $try++) {
            try {
                return OpsJob::create(['code' => $code] + $attributes);
            } catch (UniqueConstraintViolationException $e) {
                if ($try >= 3) {
                    throw $e;
                }
                $code = (string) ((int) OpsJob::max('code') + 1);
            }
        }
    }

    /** @return list<string> customers.* minus the snap_* JSON snapshots, qualified for the eager load */
    private static function customerColumnsWithoutSnapshots(): array
    {
        return collect(Schema::getColumnListing('customers'))
            ->reject(fn (string $column) => str_starts_with($column, 'snap_'))
            ->map(fn (string $column) => 'customers.'.$column)
            ->values()
            ->all();
    }

    private function generateUniqueOpsJobCode(): string
    {
        $operatorId = auth()->user()->operator_id;
        $code = (int) $this->runningNumberService->getRunningCode(new OpsJob, $operatorId);

        if (OpsJob::where('code', $code)->exists()) {
            $code = (int) OpsJob::max('code') + 1;
        }

        return (string) $code;
    }
}
