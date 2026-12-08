<?php

namespace App\Http\Controllers;

use App\Exports\IncomingStockHistoryExport;
use App\Exports\ProductMovementExport;
use App\Exports\ProductMovementTrackingExport;
use App\Http\Resources\OperatorResource;
use App\Http\Resources\ProductResource;
use App\Models\IncomingBatchAttachment;
use App\Models\Operator;
use App\Models\OpsJob;
use App\Models\OpsJobItemChannel;
use App\Models\Product;
use App\Models\ProductMovement;
use App\Models\Scopes\OperatorVendFilterScope;
use App\Services\BlindPlanningService;
use App\Services\VendTransactionSalesAggregator;
use App\Support\ProductOwners;
use App\Support\VendCode;
use App\Traits\GetUserTimezone;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

class ProductMovementController extends Controller
{
    use GetUserTimezone;

    public function __construct()
    {
        $this->middleware(['permission:read products']);
        // Audit UI-02 (2026-10-17): the ledger writes and a batch's supplier files need the
        // write verbs, not read.
        $this->middleware(['permission:update products'])->only(['store', 'batchIncoming', 'batchStore', 'storeBatchAttachments']);
        $this->middleware(['permission:delete products'])->only(['destroyBatchAttachment']);

        // if (env('CMS_URL')) {
        //     abort(404);
        // }
    }

    public function index(Request $request)
    {
        $products = $this->getProductQuery($request)->get();

        // Y'day sold — same measure as the 7-day average beside it, for the single
        // day before today. One indexed day-scan of vend_transactions.
        $yesterdaySold = VendTransactionSalesAggregator::productDayCounts(Carbon::yesterday());

        foreach ($products as $product) {
            $product->calculated_warehouse_qty = $product->total_movements_qty - $product->total_delivered_qty;
            $product->yesterday_sold_count = (int) ($yesterdaySold[$product->id] ?? 0);
        }

        // Blind SKU: split each housing's To-Pick / Picked / Daily-Sold down to its
        // flavour rows. Parent planning values are fetched in bounded grouped queries
        // (robust even when the housing isn't in the current result set).
        $blindParentIds = $products
            ->flatMap(fn ($p) => $p->relationLoaded('blindParentLinks') ? $p->blindParentLinks->pluck('parent_product_id') : collect())
            ->map(fn ($v) => (int) $v)
            ->unique()->values()->all();

        if (! empty($blindParentIds)) {
            $date = $request->productAvailableDate ?: Carbon::today()->addDay()->toDateString();

            $parentPicked = OpsJobItemChannel::query()
                ->join('ops_job_items', 'ops_job_items.id', '=', 'ops_job_item_channels.ops_job_item_id')
                ->join('ops_jobs', 'ops_jobs.id', '=', 'ops_job_items.ops_job_id')
                ->whereIn('ops_job_item_channels.product_id', $blindParentIds)
                ->where('ops_job_items.status', '>=', 2)
                ->where('ops_job_items.status', '!=', 99)
                ->where('ops_jobs.date', $date) // DATE column — where() ≡ whereDate(), index-friendly
                ->groupBy('ops_job_item_channels.product_id')
                ->selectRaw('ops_job_item_channels.product_id as pid, COALESCE(SUM(ops_job_item_channels.picked_qty), 0) as qty')
                ->pluck('qty', 'pid');

            BlindPlanningService::attributeToChildren(
                $products,
                $this->parentNeededMap($blindParentIds, $date),
                $parentPicked,
                'picked_qty_on_date',
                $yesterdaySold
            );
        }

        return Inertia::render('Vend/ProductMovement', [
            'operatorOptions' => OperatorResource::collection(
                Operator::all()
            ),
            'products' => ProductResource::collection(
                $products
            ),
            'filters' => $request->all(),
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'product_id' => 'required|exists:products,id',
            'qty' => 'required|integer',
            'type' => 'required|in:'.ProductMovement::TYPE_INCOMING.','.ProductMovement::TYPE_ADJUSTMENT,
            'remarks' => 'nullable|string',
            'created_at' => 'nullable|date',
        ]);

        ProductMovement::create([
            'product_id' => $request->product_id,
            'qty' => $request->qty,
            'type' => $request->type,
            'operator_id' => auth()->user()->operator_id,
            'remarks' => $request->remarks,
            'created_at' => $request->created_at ? Carbon::parse($request->created_at) : Carbon::now(),
        ]);

        return redirect()->back();
    }

    public function batchIncoming(Request $request)
    {
        $products = Product::where('is_inventory', true)
            ->where('is_active', true)
            // Same rule as the ledger index (getProductQuery): on a CMS-connected
            // domain only self-system products take manual incoming here — keying
            // incoming against a CMS-sourced product would vanish from the ledger
            // page (it lists ledger products only) while CMS keeps its own figure.
            ->when(config('app.cms_url'), function ($query) {
                $query->where('warehouse_qty_source', \App\Enums\WarehouseQtySource::Ledger->value);
            })
            ->with(['thumbnail'])
            ->orderBy('code')
            ->get();

        return Inertia::render('ProductMovement/BatchIncoming', [
            'products' => ProductResource::collection($products),
        ]);
    }

    public function batchStore(Request $request)
    {
        $request->validate([
            'batch_number' => 'required|string',
            'created_at' => 'required|date',
            'products' => 'required|array',
            'products.*.id' => 'required|exists:products,id',
            'products.*.qty' => 'required|integer', // Can be 0 if not selected, but maybe we filter out 0s
            'remarks' => 'nullable|string',
            'attachments' => 'nullable|array|max:'.IncomingBatchAttachment::MAX_FILES,
            'attachments.*' => 'file|max:'.IncomingBatchAttachment::MAX_KB.'|mimes:'.IncomingBatchAttachment::MIMES,
        ]);

        $batchNumber = $request->batch_number;
        $createdAt = Carbon::parse($request->created_at.' '.Carbon::now()->toTimeString());
        $operatorId = auth()->user()->operator_id;

        $userId = auth()->id();

        // Files go up before the rows are written, so a failed upload saves nothing.
        $files = collect($request->file('attachments', []))
            ->map(fn (UploadedFile $file) => $this->storeBatchFile($file));

        DB::transaction(function () use ($request, $batchNumber, $createdAt, $operatorId, $userId, $files) {
            foreach ($request->products as $item) {
                if ($item['qty'] != 0) {
                    ProductMovement::create([
                        'product_id' => $item['id'],
                        'qty' => $item['qty'],
                        'type' => ProductMovement::TYPE_INCOMING,
                        'operator_id' => $operatorId,
                        'user_id' => $userId,
                        'remarks' => $request->remarks ? $request->remarks : null,
                        'batch_number' => $batchNumber,
                        'created_at' => $createdAt,
                    ]);
                }
            }

            foreach ($files as $file) {
                IncomingBatchAttachment::create($file + ['batch_number' => $batchNumber, 'operator_id' => $operatorId, 'user_id' => $userId]);
            }
        });

        return redirect()->route('product-movements.index');
    }

    /** Add files to a batch that already exists (Incoming Batch Detail). */
    public function storeBatchAttachments(Request $request)
    {
        $request->validate([
            'batch_number' => 'required|string',
            'attachments' => 'required|array|min:1|max:'.IncomingBatchAttachment::MAX_FILES,
            'attachments.*' => 'file|max:'.IncomingBatchAttachment::MAX_KB.'|mimes:'.IncomingBatchAttachment::MIMES,
        ]);

        // The batch's operator: a restricted viewer's own batch only (ProductMovement has no
        // operator scope, so the boundary is applied here); HIPL files it under the batch's owner.
        $viewerOperatorId = OperatorVendFilterScope::viewerOperatorId();
        $batch = ProductMovement::where('batch_number', $request->batch_number)
            ->where('type', ProductMovement::TYPE_INCOMING)
            ->when($viewerOperatorId !== null, fn ($q) => $q->where('operator_id', $viewerOperatorId));
        abort_unless($batch->exists(), 404);
        $operatorId = $viewerOperatorId ?? $batch->max('operator_id');

        foreach ($request->file('attachments') as $file) {
            IncomingBatchAttachment::create($this->storeBatchFile($file) + [
                'batch_number' => $request->batch_number,
                'operator_id' => $operatorId,
                'user_id' => auth()->id(),
            ]);
        }

        return redirect()->back();
    }

    /** Opens a batch file in the browser; the scope keeps other operators' files at 404. */
    public function showBatchAttachment(IncomingBatchAttachment $attachment)
    {
        abort_unless(Storage::exists($attachment->local_url), 404);

        return Storage::response($attachment->local_url, $attachment->name);
    }

    public function destroyBatchAttachment(IncomingBatchAttachment $attachment)
    {
        Storage::delete($attachment->local_url);
        $attachment->delete();

        return redirect()->back();
    }

    private function storeBatchFile(UploadedFile $file): array
    {
        // Private: supplier documents carry cost prices (audit UI-02). Served by showBatchAttachment.
        $path = Storage::putFile(IncomingBatchAttachment::DIR, $file, 'private');
        abort_unless($path, 500, 'Could not store the file.');

        return [
            'local_url' => $path,
            'full_url' => null,
            'name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'mime_type' => $file->getClientMimeType(),
            'size' => $file->getSize(),
        ];
    }

    public function trackingDetails(Request $request)
    {
        // 1. Inputs & Defaults
        $request->merge([
            'date_from' => $request->date_from ?: Carbon::today()->toDateString(),
            'date_to' => $request->date_to ?: Carbon::today()->toDateString(),
        ]);

        if (! $request->operators) {
            if (auth()->user()->operator->code == 'HIPL') {
                $request->merge([
                    'operators' => \App\Support\OperatorScope::defaultFilterIds(),
                ]);
            } else {
                $request->merge(['operators' => [auth()->user()->operator_id]]);
            }
        }
        $operators = is_array($request->operators) ? $request->operators : [$request->operators];
        if (in_array('all', $operators, true)) {
            // 'All' (the ledger page's default): HIPL staff see every operator's
            // movements; anyone else is pinned to their own operator.
            $operators = auth()->user()->operator->code == 'HIPL'
                ? Operator::pluck('id')->all()
                : [auth()->user()->operator_id];
        }
        $operators = ProductMovement::capOperatorsToViewer($operators);

        // 2. Incoming (ProductMovement)
        // Select: date, type_label, product, qty, running_qty (calc later), remarks
        $incomingQuery = ProductMovement::query()
            ->selectRaw("
                product_movements.created_at as date,
                CASE
                    WHEN type = 1 THEN 'Incoming'
                    WHEN type = 2 THEN 'Adjustment'
                    WHEN type = 3 THEN 'Picked'
                    WHEN type = 4 THEN 'Unpicked'
                    ELSE 'Unknown'
                END as type_label,
                product_movements.id as id,
                products.code as product_code,
                products.name as product_name,
                product_movements.qty as qty,
                product_movements.batch_number as remarks,
                users.name as by_user,
                product_movements.created_at as created_at,
                ops_jobs.date as job_delivery_date,
                CONCAT(COALESCE(vends.code_prefix, ''), vends.code) as machine_id,
                'ProductMovement' as source_type
            ")
            ->leftJoin('products', 'products.id', '=', 'product_movements.product_id')
            ->leftJoin('users', 'product_movements.user_id', '=', 'users.id')
            ->leftJoin('ops_job_items', function ($join) {
                $join->on(DB::raw('product_movements.batch_number - 25000'), '=', 'ops_job_items.id')
                    ->whereIn('product_movements.type', [3, 4]);
            })
            ->leftJoin('ops_jobs', 'ops_job_items.ops_job_id', '=', 'ops_jobs.id')
            ->leftJoin('vends', 'ops_job_items.vend_id', '=', 'vends.id')
            ->whereIn('product_movements.operator_id', $operators)
            ->when($request->product_id, function ($q) use ($request) {
                $q->where('product_movements.product_id', $request->product_id);
            })
            ->when($request->date_from, function ($q) use ($request) {
                // Same rows as whereDate('created_at','>=',date) but sargable
                // (no DATE() wrap), so an index on created_at can be used.
                $q->where('product_movements.created_at', '>=', Carbon::parse($request->date_from)->startOfDay());
            })
            ->when($request->date_to, function ($q) use ($request) {
                // whereDate('<=', d) ≡ created_at < d+1day — same rows, sargable.
                $q->where('product_movements.created_at', '<', Carbon::parse($request->date_to)->startOfDay()->addDay());
            })
            ->when($request->vend_code, function ($q) use ($request) {
                VendCode::whereSearch($q, (string) $request->vend_code, contains: true);
            });

        // 3. Outgoing (OpsJobItemChannel -> OpsJob)
        // Note: filtered by status >= 3 (Delivered)
        $outgoingQuery = OpsJob::query()
            ->selectRaw("
                COALESCE(ops_job_items.picked_at, ops_job_items.last_picked_at) as date,
                'Picked' as type_label,
                ops_job_item_channels.id as id,
                products.code as product_code,
                products.name as product_name,
                (CASE WHEN ops_job_item_channels.picked_qty > 0 THEN ops_job_item_channels.picked_qty ELSE ops_job_item_channels.saved_picked_qty END * -1) as qty,
                (ops_job_items.id + 25000) as remarks,
                users.name as by_user,
                COALESCE(ops_job_items.picked_at, ops_job_items.last_picked_at) as created_at,
                ops_jobs.date as job_delivery_date,
                CONCAT(COALESCE(vends.code_prefix, ''), vends.code) as machine_id,
                'OpsJob' as source_type
            ")
            ->join('ops_job_items', 'ops_jobs.id', '=', 'ops_job_items.ops_job_id')
            ->join('ops_job_item_channels', 'ops_job_items.id', '=', 'ops_job_item_channels.ops_job_item_id')
            ->join('products', 'products.id', '=', 'ops_job_item_channels.product_id')
            ->leftJoin('users', 'ops_jobs.delivered_by', '=', 'users.id')
            ->leftJoin('vends', 'ops_job_items.vend_id', '=', 'vends.id')
            ->whereIn('ops_jobs.operator_id', $operators)
            ->where(function ($q) {
                $q->where(function ($sub) {
                    $sub->where('ops_job_items.status', '>=', 2)
                        ->where('ops_job_item_channels.picked_qty', '>', 0);
                })
                    ->orWhere(function ($sub) {
                        $sub->whereNotNull('ops_job_items.undo_picked_at')
                            ->whereNotNull('ops_job_items.last_picked_at')
                            ->where('ops_job_item_channels.saved_picked_qty', '>', 0);
                    });
            })
            ->where('ops_job_items.status', '!=', 99) // Status Cancelled
            ->when($request->product_id, function ($q) use ($request) {
                $q->where('ops_job_item_channels.product_id', $request->product_id);
            })
            ->when($request->date_from, function ($q) use ($request) {
                $q->whereDate(DB::raw('COALESCE(ops_job_items.picked_at, ops_job_items.last_picked_at)'), '>=', $request->date_from);
            })
            ->when($request->date_to, function ($q) use ($request) {
                $q->whereDate(DB::raw('COALESCE(ops_job_items.picked_at, ops_job_items.last_picked_at)'), '<=', $request->date_to);
            })
            ->when($request->vend_code, function ($q) use ($request) {
                if (strpos($request->vend_code, ',') !== false) {
                    $search = array_map('trim', explode(',', $request->vend_code));
                    $q->whereIn('vends.code', $search);
                } else {
                    $q->where('vends.code', 'LIKE', '%'.$request->vend_code.'%');
                }
            })
            // Exclude records after cutoff because they are now logged in product_movements
            ->where(DB::raw('COALESCE(ops_job_items.picked_at, ops_job_items.last_picked_at)'), '<', '2026-01-15 19:30:00');

        // 3b. Undo Picked (OpsJobItemChannel -> OpsJobItem)
        $undoPickedQuery = OpsJob::query()
            ->selectRaw("
                ops_job_items.undo_picked_at as date,
                'Unpicked' as type_label,
                ops_job_item_channels.id as id,
                products.code as product_code,
                products.name as product_name,
                (ops_job_item_channels.saved_picked_qty) as qty,
                (ops_job_items.id + 25000) as remarks,
                users.name as by_user,
                ops_job_items.undo_picked_at as created_at,
                ops_jobs.date as job_delivery_date,
                CONCAT(COALESCE(vends.code_prefix, ''), vends.code) as machine_id,
                'OpsJob' as source_type
            ")
            ->join('ops_job_items', 'ops_jobs.id', '=', 'ops_job_items.ops_job_id')
            ->join('ops_job_item_channels', 'ops_job_items.id', '=', 'ops_job_item_channels.ops_job_item_id')
            ->join('products', 'products.id', '=', 'ops_job_item_channels.product_id')
            ->leftJoin('users', 'ops_job_items.undo_picked_by', '=', 'users.id')
            ->leftJoin('vends', 'ops_job_items.vend_id', '=', 'vends.id')
            ->whereIn('ops_jobs.operator_id', $operators)
            ->whereNotNull('ops_job_items.undo_picked_at')
            ->where('ops_job_item_channels.saved_picked_qty', '>', 0)
            ->when($request->product_id, function ($q) use ($request) {
                $q->where('ops_job_item_channels.product_id', $request->product_id);
            })
            ->when($request->date_from, function ($q) use ($request) {
                $q->whereDate('ops_job_items.undo_picked_at', '>=', $request->date_from);
            })
            ->when($request->date_to, function ($q) use ($request) {
                $q->whereDate('ops_job_items.undo_picked_at', '<=', $request->date_to);
            })
            ->when($request->vend_code, function ($q) use ($request) {
                if (strpos($request->vend_code, ',') !== false) {
                    $search = array_map('trim', explode(',', $request->vend_code));
                    $q->whereIn('vends.code', $search);
                } else {
                    $q->where('vends.code', 'LIKE', '%'.$request->vend_code.'%');
                }
            })
            // Exclude records after cutoff because they are now logged in product_movements
            ->where('ops_job_items.undo_picked_at', '<', '2026-01-15 19:30:00');

        // 4. Union & Sort
        $query = $incomingQuery->union($outgoingQuery)->union($undoPickedQuery)
            ->orderBy('date', 'desc')
            ->orderBy('id', 'desc');

        // 5. Pagination
        // Since we are doing a union, we can't use simple paginate easily on the builder before union in older Laravel,
        // but recent versions support it. If it fails, we wrap in DB::table.
        // Let's assume wrap is needed for safe sort/paginate.
        $data = $query->paginate(100)->withQueryString();

        // 6. Running Balance Calculation (Tricky with pagination & date filters)
        // If the user selects a date range, the "NetQty" for the first row shown needs to be relative to the running total up to that point?
        // OR, does the user just want "NetQty after addition" which implies the historical running balance?
        // Assuming Historical Running Balance.
        // To get Historical Running Balance, we need the SUM of ALL movements before the last item on this page?
        // This is expensive to calc per row.
        // Alternative: Calculate "Opening Balance" for the whole selection range (up to date_from).
        // Then iterate rows to add/sub.
        // However, since we sort DESC (usually transaction logs show newest first), the "Running Balance" is usually shown as the balance *after* that transaction.
        // So: Row N Balance = Row N-1 Balance - Row N Qty (if looking backwards) or...
        // Use simpler approach:
        // Calculate Total Opening Balance up to (but not including) the *last* record of the current pagination set?
        // No, simplest is: Calculate Opening Balance up to End of Time (Current Stock). Then subtract working backwards?
        // Or Calculate Opening Balance at Start of Time, then add working forward.
        // Given we sort DESC, let's calculate the Balance at the "End" (Top of page, most recent) first?
        // No, we need Balance for *each row*.
        // Let's rely on the Frontend or just fetch "Current Balance" and deduct backwards?
        // Or: Fetch Opening Balance for `date_from`.
        // But `date_from` might be filtered.
        // Let's calculate the "Opening Balance" as of `date_from 00:00:00`.
        return Inertia::render('ProductMovement/TrackingDetails', [
            'movements' => $data,
            'filters' => $request->all(),
            'products' => ProductResource::collection(Product::query()->forFilterOptions($request->product_id)->get()),
            'operatorOptions' => OperatorResource::collection(Operator::all()),
        ]);
    }

    public function exportExcel(Request $request)
    {
        $products = $this->getProductQuery($request)->get();

        return Excel::download(new ProductMovementExport($products), 'Product_Movement_'.Carbon::now()->format('ymdHis').'.xlsx');
    }

    public function trackingExportExcel(Request $request)
    {
        return Excel::download(new ProductMovementTrackingExport($request), 'Product_Movement_Tracking_'.Carbon::now()->format('ymdHis').'.xlsx');
    }

    public function incomingHistoryExport(Request $request)
    {
        return Excel::download(new IncomingStockHistoryExport($request), 'Incoming_Stock_History_'.Carbon::now()->format('ymdHis').'.xlsx');
    }

    public function incomingHistory(Request $request)
    {
        $query = ProductMovement::query()->visibleToViewer();

        $query->where('type', ProductMovement::TYPE_INCOMING)
            ->whereNotNull('batch_number');

        if ($request->has('date') && $request->date) {
            // whereDate('=', d) ≡ [d 00:00, d+1day) — same rows, sargable.
            $day = Carbon::parse($request->date)->startOfDay();
            $query->where('created_at', '>=', $day)
                ->where('created_at', '<', $day->copy()->addDay());
        }

        $history = $query->select('batch_number')
            ->selectRaw('MAX(created_at) as created_at')
            ->selectRaw('MAX(operator_id) as operator_id')
            ->selectRaw('MAX(user_id) as user_id')
            ->selectRaw('MAX(remarks) as remarks')
            // Signed: a batch keyed in negative (stock sent out / adjusted down) totals below zero.
            ->selectRaw('SUM(qty) as total_qty')
            ->groupBy('batch_number')
            ->orderByRaw('MAX(created_at) DESC, MAX(id) DESC')
            ->paginate(20)
            ->withQueryString();

        // Batch the operator/user lookups (was 2 queries PER ROW — 40 queries
        // per page of 20). Same models attached, same output.
        $collection = $history->getCollection();
        $operatorsById = Operator::findMany($collection->pluck('operator_id')->filter()->unique())->keyBy('id');
        $usersById = \App\Models\User::findMany($collection->pluck('user_id')->filter()->unique())->keyBy('id');
        $attachmentsByBatch = IncomingBatchAttachment::whereIn('batch_number', $collection->pluck('batch_number'))
            ->orderBy('id')
            ->get(['id', 'batch_number', 'name', 'full_url'])
            ->groupBy('batch_number');
        $collection->transform(function ($item) use ($operatorsById, $usersById, $attachmentsByBatch) {
            $item->operator = $operatorsById->get($item->operator_id);
            $item->user = $usersById->get($item->user_id);
            $item->total_qty = (int) $item->total_qty;
            $item->attachments = $attachmentsByBatch->get($item->batch_number, collect())->values();

            return $item;
        });

        return Inertia::render('ProductMovement/IncomingHistory', [
            'history' => $history,
            'filters' => $request->only(['date']),
        ]);
    }

    public function incomingBatchDetail($batch_number)
    {
        $movements = ProductMovement::with(['product', 'product.thumbnail', 'operator', 'user'])
            ->visibleToViewer()
            ->where('batch_number', $batch_number)
            ->where('type', ProductMovement::TYPE_INCOMING)
            ->get();

        if ($movements->isEmpty()) {
            abort(404);
        }

        $first = $movements->first();
        $metadata = [
            'batch_number' => $first->batch_number,
            'created_at' => $first->created_at,
            'operator' => $first->operator,
            'user' => $first->user,
            'remarks' => $first->remarks,
        ];

        return Inertia::render('ProductMovement/IncomingBatchDetail', [
            'movements' => $movements,
            'metadata' => $metadata,
            'attachments' => IncomingBatchAttachment::with('user:id,name')
                ->where('batch_number', $first->batch_number)
                ->orderBy('id')
                ->get(),
            'attachmentLimits' => [
                'mimes' => IncomingBatchAttachment::MIMES,
                'max_mb' => IncomingBatchAttachment::MAX_KB / 1024,
                'max_files' => IncomingBatchAttachment::MAX_FILES,
            ],
        ]);
    }

    /**
     * Blind SKU: a housing's To-Pick ("needed") aggregated per parent product,
     * mirroring this page's own needed_qty formula. Used to split blind demand onto
     * the flavour rows (works even when the housing isn't in the current result).
     */
    private function parentNeededMap(array $parentIds, $date)
    {
        return OpsJobItemChannel::query()
            ->leftJoin('ops_job_items', 'ops_job_items.id', '=', 'ops_job_item_channels.ops_job_item_id')
            ->leftJoin('ops_jobs', 'ops_jobs.id', '=', 'ops_job_items.ops_job_id')
            ->leftJoin('vend_channels', 'vend_channels.id', '=', 'ops_job_item_channels.vend_channel_id')
            ->leftJoin('product_limits', function ($join) use ($date) {
                $join->on('product_limits.product_id', '=', 'ops_job_item_channels.product_id')
                    ->where('product_limits.date', '=', $date); // DATE column — where() ≡ whereDate(), index-friendly
            })
            ->whereIn('ops_job_item_channels.product_id', $parentIds)
            ->where('ops_jobs.date', $date) // DATE column — where() ≡ whereDate(), index-friendly
            ->where('ops_jobs.date', '>=', Carbon::today()->toDateString()) // DATE column — where() ≡ whereDate(), index-friendly
            ->groupBy('ops_job_item_channels.product_id')
            ->selectRaw('ops_job_item_channels.product_id as pid, COALESCE(SUM(
                CASE
                    WHEN ops_job_items.status >= 2 THEN ops_job_item_channels.picked_qty
                    WHEN ops_job_item_channels.saved_picked_qty IS NOT NULL THEN ops_job_item_channels.saved_picked_qty
                    WHEN product_limits.qty IS NOT NULL AND (ops_job_items.is_ignore_limit = 0 OR ops_job_items.is_ignore_limit IS NULL) THEN
                        CASE
                            WHEN product_limits.qty > COALESCE(vend_channels.capacity, ops_job_item_channels.capacity) AND product_limits.qty >= COALESCE(vend_channels.qty, 0) THEN
                                COALESCE(vend_channels.capacity, ops_job_item_channels.capacity) - COALESCE(vend_channels.qty, 0)
                            WHEN product_limits.qty <= COALESCE(vend_channels.capacity, ops_job_item_channels.capacity) AND product_limits.qty >= COALESCE(vend_channels.qty, 0) THEN
                                product_limits.qty - COALESCE(vend_channels.qty, 0)
                            ELSE 0
                        END
                    ELSE
                        COALESCE(vend_channels.capacity, ops_job_item_channels.capacity) - COALESCE(vend_channels.qty, 0)
                END
            ), 0) as needed_qty')
            ->pluck('needed_qty', 'pid');
    }

    private function getProductQuery(Request $request)
    {
        if ($request->operators == null) {
            // Default = All (Brian, 2026-08-20): the self-system ledger spans
            // operators (CityBox SKUs sit under CB, not in the HIPL group).
            // Non-HIPL users are still pinned by OperatorProductFilterScope (their
            // own operator's products, plus HIPL's inside HIPL's group), so 'all'
            // never widens their view.
            $request->merge(['operators' => ['all']]);
        }

        $request->merge([
            'productAvailableDate' => $request->productAvailableDate ? $request->productAvailableDate : Carbon::today()->addDay()->toDateString(),
        ]);

        return Product::query()
            ->with([
                'isAvailableUpdatedBy',
                'remarksUpdatedBy',
                'latestUnitCost',
                'productLimits' => function ($query) use ($request) {
                    $query->where('date', $request->productAvailableDate); // DATE column — where() ≡ whereDate(), index-friendly
                },
                'productLimits.createdBy',
                'thumbnail',
                // Blind SKU: flavour summary (weights + thumbnails) for parent rows.
                'blindChildren:id,parent_product_id,child_product_id,weight_pct,sort',
                'blindChildren.childProduct:id,code,name',
                'blindChildren.childProduct.thumbnail',
                // Only surface a "child of X" link when the housing is still a live
                // parent: link row active AND parent product active. Deactivating a
                // parent SKU drops the badge/aggregation without destroying rows.
                'blindParentLinks' => fn ($q) => $q
                    ->where('is_active', true)
                    ->whereHas('parentProduct', fn ($pq) => $pq->where('is_active', true)),
                'blindParentLinks.parentProduct:id,code',
            ])
            ->when($request->operators, function ($query, $search) {
                $search = is_array($search) ? $search : [$search];
                if (! in_array('all', $search)) {
                    $query->whereIn('operator_id', app(ProductOwners::class)->forSelection($search));
                }
            })
            ->when($request->product_code, function ($query, $search) {
                $query->where('code', 'LIKE', "%{$search}%");
            })
            ->when($request->product_name, function ($query, $search) {
                $query->where('name', 'LIKE', "%{$search}%");
            })
            ->when($request->is_available !== null, function ($query) use ($request) {
                if ($request->is_available !== 'all') {
                    $query->where('is_available', filter_var($request->is_available, FILTER_VALIDATE_BOOLEAN));
                }
            })
            ->select([
                'products.id',
                'products.avg_seven_days_count',
                'products.code',
                'products.desc',
                'products.name',
                'products.is_available',
                'products.is_parent_sku',
                'products.is_available_updated_at',
                'products.is_available_updated_by',
                'products.remarks',
                'products.remarks_updated_at',
                'products.remarks_updated_by',
                'products.warehouse_qty_source',
            ])
            ->where('is_active', true)
            ->where('is_inventory', true)
            // This page IS the self-system ledger. On a CMS-connected domain the
            // CMS-sourced products belong on Warehouse Qty (via API), so only the
            // products whose warehouse qty is kept here are listed (Brian,
            // 2026-08-20). Without CMS every product's truth is this ledger → all.
            ->when(config('app.cms_url'), function ($query) {
                $query->where('products.warehouse_qty_source', \App\Enums\WarehouseQtySource::Ledger->value);
            })
            ->when($request->sortKey, function ($query, $sortKey) use ($request) {
                $dir = filter_var($request->sortBy, FILTER_VALIDATE_BOOLEAN) ? 'asc' : 'desc';
                if ($sortKey === 'last_incoming_at') {
                    // Subselect alias from withLastLedgerIncoming(); never-stocked
                    // rows (NULL) go last in both directions.
                    $query->orderByRaw('last_incoming_at IS NULL')->orderBy('last_incoming_at', $dir);
                } else {
                    $query->orderBy($sortKey, $dir);
                }
            }, function ($query) {
                $query->orderBy('code', 'desc');
            })
            // Last incoming (qty + date) column.
            ->withLastLedgerIncoming()
            // Calculate needed_qty (same as existing)
            ->selectSub(function ($sub) use ($request) {
                $sub->from('ops_job_item_channels')
                    ->leftJoin('ops_job_items', 'ops_job_items.id', '=', 'ops_job_item_channels.ops_job_item_id')
                    ->leftJoin('ops_jobs', 'ops_jobs.id', '=', 'ops_job_items.ops_job_id')
                    ->leftJoin('vend_channels', 'vend_channels.id', '=', 'ops_job_item_channels.vend_channel_id')
                    ->leftJoin('product_limits', function ($join) use ($request) {
                        $join->on('product_limits.product_id', '=', 'ops_job_item_channels.product_id')
                            ->where('product_limits.date', '=', $request->productAvailableDate); // DATE column — where() ≡ whereDate(), index-friendly
                    })
                    ->whereColumn('ops_job_item_channels.product_id', 'products.id')
                    ->whereRaw('products.is_available = 1')
                    ->where('ops_jobs.date', $request->productAvailableDate) // DATE column — where() ≡ whereDate(), index-friendly
                    ->where('ops_jobs.date', '>=', Carbon::today()->toDateString()) // DATE column — where() ≡ whereDate(), index-friendly
                    ->selectRaw('COALESCE(SUM(
                        CASE
                            WHEN ops_job_items.status >= 2 THEN ops_job_item_channels.picked_qty
                            WHEN ops_job_item_channels.saved_picked_qty IS NOT NULL THEN ops_job_item_channels.saved_picked_qty
                            WHEN product_limits.qty IS NOT NULL AND (ops_job_items.is_ignore_limit = 0 OR ops_job_items.is_ignore_limit IS NULL) THEN
                                CASE
                                    WHEN product_limits.qty > COALESCE(vend_channels.capacity, ops_job_item_channels.capacity) AND product_limits.qty >= COALESCE(vend_channels.qty, 0) THEN
                                        COALESCE(vend_channels.capacity, ops_job_item_channels.capacity) - COALESCE(vend_channels.qty, 0)
                                    WHEN product_limits.qty <= COALESCE(vend_channels.capacity, ops_job_item_channels.capacity) AND product_limits.qty >= COALESCE(vend_channels.qty, 0) THEN
                                        product_limits.qty - COALESCE(vend_channels.qty, 0)
                                    ELSE 0
                                END
                            ELSE
                                COALESCE(vend_channels.capacity, ops_job_item_channels.capacity) - COALESCE(vend_channels.qty, 0)
                        END
                    ), 0)');
            }, 'needed_qty')
            // Calculate needed_value (same as needed_qty but * amount)
            ->selectSub(function ($sub) use ($request) {
                $sub->from('ops_job_item_channels')
                    ->leftJoin('ops_job_items', 'ops_job_items.id', '=', 'ops_job_item_channels.ops_job_item_id')
                    ->leftJoin('ops_jobs', 'ops_jobs.id', '=', 'ops_job_items.ops_job_id')
                    ->leftJoin('vend_channels', 'vend_channels.id', '=', 'ops_job_item_channels.vend_channel_id')
                    ->leftJoin('product_limits', function ($join) use ($request) {
                        $join->on('product_limits.product_id', '=', 'ops_job_item_channels.product_id')
                            ->where('product_limits.date', '=', $request->productAvailableDate); // DATE column — where() ≡ whereDate(), index-friendly
                    })
                    ->whereColumn('ops_job_item_channels.product_id', 'products.id')
                    ->whereRaw('products.is_available = 1')
                    ->where('ops_jobs.date', $request->productAvailableDate) // DATE column — where() ≡ whereDate(), index-friendly
                    ->where('ops_jobs.date', '>=', Carbon::today()->toDateString()) // DATE column — where() ≡ whereDate(), index-friendly
                    ->selectRaw('COALESCE(SUM(
                        (CASE
                            WHEN ops_job_items.status >= 2 THEN ops_job_item_channels.picked_qty
                            WHEN ops_job_item_channels.saved_picked_qty IS NOT NULL THEN ops_job_item_channels.saved_picked_qty
                            WHEN product_limits.qty IS NOT NULL AND (ops_job_items.is_ignore_limit = 0 OR ops_job_items.is_ignore_limit IS NULL) THEN
                                CASE
                                    WHEN product_limits.qty > COALESCE(vend_channels.capacity, ops_job_item_channels.capacity) AND product_limits.qty >= COALESCE(vend_channels.qty, 0) THEN
                                        COALESCE(vend_channels.capacity, ops_job_item_channels.capacity) - COALESCE(vend_channels.qty, 0)
                                    WHEN product_limits.qty <= COALESCE(vend_channels.capacity, ops_job_item_channels.capacity) AND product_limits.qty >= COALESCE(vend_channels.qty, 0) THEN
                                        product_limits.qty - COALESCE(vend_channels.qty, 0)
                                    ELSE 0
                                END
                            ELSE
                                COALESCE(vend_channels.capacity, ops_job_item_channels.capacity) - COALESCE(vend_channels.qty, 0)
                        END) * vend_channels.amount
                    ), 0)');
            }, 'needed_value')
            // Calculate max_ops_job_pick_limit (same as existing)
            ->selectSub(function ($sub) use ($request) {
                $sub->from('product_limits')
                    ->select('qty')
                    ->whereColumn('product_limits.product_id', 'products.id')
                    ->where('product_limits.date', $request->productAvailableDate) // DATE column — where() ≡ whereDate(), index-friendly
                    ->limit(1);
            }, 'max_ops_job_pick_limit')
            // Calculate limit_is_created_by_system (same as existing)
            ->selectSub(function ($sub) use ($request) {
                $sub->from('product_limits')
                    ->select('is_created_by_system')
                    ->whereColumn('product_limits.product_id', 'products.id')
                    ->where('product_limits.date', $request->productAvailableDate) // DATE column — where() ≡ whereDate(), index-friendly
                    ->limit(1);
            }, 'limit_is_created_by_system')
            // Sum of Product Movements (Incoming + Adjustments)
            ->selectSub(function ($sub) {
                $sub->from('product_movements')
                    ->selectRaw('COALESCE(SUM(qty), 0)')
                    ->whereIn('type', [ProductMovement::TYPE_INCOMING, ProductMovement::TYPE_ADJUSTMENT])
                    ->whereColumn('product_movements.product_id', 'products.id');
            }, 'total_movements_qty')
            // Sum of OpsJob Delivered Qty (Out)
            ->selectSub(function ($sub) {
                $sub->from('ops_job_item_channels')
                    ->selectRaw('COALESCE(SUM(ops_job_item_channels.picked_qty), 0)')
                    ->join('ops_job_items', 'ops_job_items.id', '=', 'ops_job_item_channels.ops_job_item_id')
                    ->join('ops_jobs', 'ops_jobs.id', '=', 'ops_job_items.ops_job_id')
                    ->whereColumn('ops_job_item_channels.product_id', 'products.id')
                    ->where('ops_job_items.status', '>=', 2) // OpsJob::STATUS_PICKED
                    ->where('ops_job_items.status', '!=', 99) // OpsJob::STATUS_CANCELLED
                    ->where('ops_jobs.date', '>=', '2025-12-06'); // DATE column — where() ≡ whereDate(), index-friendly
            }, 'total_delivered_qty')
            // Calculate Picked Qty (on specific Date)
            ->selectSub(function ($sub) use ($request) {
                $sub->from('ops_job_item_channels')
                    ->selectRaw('COALESCE(SUM(ops_job_item_channels.picked_qty), 0)')
                    ->join('ops_job_items', 'ops_job_items.id', '=', 'ops_job_item_channels.ops_job_item_id')
                    ->join('ops_jobs', 'ops_jobs.id', '=', 'ops_job_items.ops_job_id')
                    ->whereColumn('ops_job_item_channels.product_id', 'products.id')
                    ->where('ops_job_items.status', '>=', 2) // OpsJob::STATUS_PICKED
                    ->where('ops_job_items.status', '!=', 99) // OpsJob::STATUS_CANCELLED
                    ->where('ops_jobs.date', $request->productAvailableDate); // DATE column — where() ≡ whereDate(), index-friendly
            }, 'picked_qty_on_date')
            // Calculate Picked Value (on specific Date)
            ->selectSub(function ($sub) use ($request) {
                $sub->from('ops_job_item_channels')
                    ->selectRaw('COALESCE(SUM(ops_job_item_channels.picked_qty * vend_channels.amount), 0)')
                    ->join('ops_job_items', 'ops_job_items.id', '=', 'ops_job_item_channels.ops_job_item_id')
                    ->join('ops_jobs', 'ops_jobs.id', '=', 'ops_job_items.ops_job_id')
                    ->join('vend_channels', 'vend_channels.id', '=', 'ops_job_item_channels.vend_channel_id')
                    ->whereColumn('ops_job_item_channels.product_id', 'products.id')
                    ->where('ops_job_items.status', '>=', 2) // OpsJob::STATUS_PICKED
                    ->where('ops_job_items.status', '!=', 99) // OpsJob::STATUS_CANCELLED
                    ->where('ops_jobs.date', $request->productAvailableDate); // DATE column — where() ≡ whereDate(), index-friendly
            }, 'picked_value_on_date');
    }
}
