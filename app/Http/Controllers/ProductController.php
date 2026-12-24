<?php

namespace App\Http\Controllers;

use App\Enums\WarehouseQtySource;
use App\Exports\ProductAvailabilityExport;
use App\Http\Resources\CategoryGroupResource;
use App\Http\Resources\CategoryResource;
use App\Http\Resources\OperatorResource;
use App\Http\Resources\ProductResource;
use App\Http\Resources\TagResource;
use App\Http\Resources\UomResource;
use App\Jobs\Vend\PushMappingMenuSync;
use App\Models\Category;
use App\Models\CategoryGroup;
use App\Models\Operator;
use App\Models\OpsJob;
use App\Models\OpsJobItemChannel;
use App\Models\Product;
use App\Models\ProductChild;
use App\Models\ProductUom;
use App\Models\Scopes\OperatorVendFilterScope;
use App\Models\SellingPrice;
use App\Models\Tag;
use App\Models\UnitCost;
use App\Models\Uom;
use App\Models\VendChannel;
use App\Services\CmsService;
use App\Services\Grab\Menu\GrabMenuService;
use App\Services\Product\ProductAiPhotos;
use App\Services\Product\ProductReplicator;
use App\Services\TagBindingService;
use App\Services\VendChannelService;
use App\Services\VendTransactionSalesAggregator;
use App\Services\VendTransactionService;
use App\Support\ProductAccess;
use App\Support\ProductOwners;
use App\Support\ProductScopedSales;
use App\Support\VendAccess;
use App\Support\VendCode;
use App\Traits\GetUserTimezone;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;

class ProductController extends Controller
{
    /**
     * Product columns a vending machine shows (VendController::getVendAllChannelThumbnails).
     * A change to one of them re-fetches the menu on every machine carrying it.
     */
    private const MENU_COLUMNS = [
        'code', 'name', 'desc', 'is_halal', 'is_healthier_choice',
        'nutri_grade', 'category_id', 'measurement_value',
    ];

    use GetUserTimezone;

    protected $cmsService;

    protected $tagBindingService;

    protected $vendChannelService;

    protected $vendTransactionService;

    public function __construct()
    {
        $this->cmsService = new CmsService;
        $this->tagBindingService = new TagBindingService;
        $this->vendChannelService = new VendChannelService;
        $this->vendTransactionService = new VendTransactionService;

        // "Warehouse Qty (via API) & Planning" (/products/availability) is its
        // OWN page with its OWN permission, and until 2026-09-10 that
        // permission gated nothing: the blanket 'read products' below covered
        // every method here, so the page was reachable by anyone holding
        // Product Management > Products and unreachable by anyone who did not.
        //
        // The sheet gives prod_owner the availability page but NOT Products, so
        // the two gates are split apart here. Reads run on
        // 'read product-availability'; the three in-page writes (availability
        // toggle, remarks, ops-job pick limit) run on
        // 'admin-access product-availability' - which is already the exact
        // permission Vend/ProductAvailability.vue uses to show or hide those
        // controls, so the server now enforces what the UI was only implying.
        $availabilityRead = ['availability', 'exportAvailability', 'lowStockVends'];
        $availabilityWrite = ['toggleIsAvailable', 'updateRemarks', 'updateMaxOpsJobPickLimit'];

        $this->middleware(['permission:read products'])
            ->except(array_merge($availabilityRead, $availabilityWrite));
        $this->middleware(['permission:read product-availability'])
            ->only(array_merge($availabilityRead, $availabilityWrite));
        $this->middleware(['permission:admin-access product-availability'])
            ->only($availabilityWrite);
        // The export is the whole sheet in one file, so it answers to 'export'
        // rather than 'read' - prod_owner reads the page and cannot pull it.
        $this->middleware(['permission:export product-availability'])
            ->only('exportAvailability');
        $this->middleware(['permission:create products'])->only(['replicate', 'store']);
        // Until 2026-12-24 'read products' was enough to change or delete a product, its cost and its price.
        $this->middleware(['permission:update products'])
            ->only(['update', 'toggleActivateDeactivate', 'bindUom', 'deleteProductUom', 'deleteUnitCost', 'deleteSellingPrice', 'saveChildren']);
        $this->middleware(['permission:delete products'])->only('delete');
    }

    public function index(Request $request)
    {
        $numberPerPage = $request->numberPerPage ? $request->numberPerPage : 100;
        $className = get_class(new Product);

        $products = Product::with([
            'attachments',
            'category',
            'categoryGroup',
            'latestUnitCost',
            'operator',
            'productUoms.uom',
            'sellingPrices',
            'tagBindings.tag',
            'thumbnail',
            'unitCosts' => function ($query) {
                $query->orderBy('date_from', 'desc')->orderBy('created_at', 'desc');
            },
            // Artwork column: the live (chosen) welcome-scene sketch.
            'welcomeSketch',
        ])
            ->filterIndex($request)
            ->paginate($numberPerPage === 'All' ? 10000 : $numberPerPage)
            ->withQueryString();
        // Smart Freezer / Smart Chiller AI Photo columns.
        $aiPhotos = app(ProductAiPhotos::class)->forProducts($products->getCollection());
        $products->getCollection()->each(fn (Product $product) => $product->setAttribute('ai_photos', $aiPhotos[$product->id] ?? null));

        return Inertia::render('Product/Index', [
            'categories' => CategoryResource::collection(
                Category::with('categoryGroup')
                    ->where('classname', $className)
                    ->orderBy('name')
                    ->get()
            ),
            'categoryGroups' => CategoryGroupResource::collection(
                CategoryGroup::where('classname', $className)
                    ->orderBy('name')
                    ->get()
            ),
            'languageOptions' => config('language'),
            'measurementUnitOptions' => Product::MEASUREMENT_UNIT_MAPPINGS,
            'operatorOptions' => OperatorResource::collection(
                Operator::all()
            ),
            // Look-alike Group column: every group with its members (a few dozen rows).
            'lookalikeGroups' => fn () => app(\App\Services\SmartFreezer\LookalikeGroups::class)->options(),
            'priceTypeOptions' => SellingPrice::TYPE_MAPPINGS,
            'products' => ProductResource::collection($products),
            'productTagOptions' => TagResource::collection(
                Tag::where('classname', $className)
                    ->orderBy('name')
                    ->get()
            ),
            'uoms' => UomResource::collection(
                Uom::query()
                    ->orderBy('sequence')
                    ->get()
            ),
        ]);
    }

    public function create(Request $request)
    {
        // categories: Object,
        // categoryGroups: Object,
        // languageOptions: [Array, Object],
        // measurementUnitOptions: Object,
        // priceTypeOptions: Object,
        // uoms: Object,
        // type: String,
        // operatorOptions: Object,
        // permissions: [Array, Object],
        // productTagOptions: Object,
        $className = get_class(new Product);

        return Inertia::render('Product/Create', [
            'categories' => CategoryResource::collection(
                Category::with('categoryGroup')
                    ->where('classname', $className)
                    ->orderBy('name')
                    ->get()
            ),
            'categoryGroups' => CategoryGroupResource::collection(
                CategoryGroup::where('classname', $className)
                    ->orderBy('name')
                    ->get()
            ),
            'languageOptions' => config('language'),
            'measurementUnitOptions' => Product::MEASUREMENT_UNIT_MAPPINGS,
            'operatorOptions' => OperatorResource::collection(
                Operator::all()
            ),
            'priceTypeOptions' => SellingPrice::TYPE_MAPPINGS,
            'productTagOptions' => TagResource::collection(
                Tag::where('classname', $className)
                    ->orderBy('name')
                    ->get()
            ),
            'uoms' => UomResource::collection(
                Uom::query()
                    ->orderBy('sequence')
                    ->get()
            ),
        ]);
    }

    public function store(Request $request)
    {
        // One product per code in the whole table (ProductCode), held while saving so two Saves cannot both take it.
        return \App\Support\ProductCode::whileHeld((string) $request->input('code'), fn () => $this->storeProduct($request));
    }

    private function storeProduct(Request $request)
    {
        $request->merge(['code' => \App\Support\ProductCode::normalize($request->input('code'))]);
        $request->validate([
            'code' => ['required', \App\Support\ProductCode::rule()],
            'name' => 'required',
            'operator_id' => 'required',
        ], [
            'operator_id.required' => 'Please choose the operator.',
        ]);

        \App\Support\ProductSubCategory::assertMatches($request);

        $request->merge([
            'is_halal' => $request->is_halal ? true : false,
            'is_healthier_choice' => $request->is_healthier_choice ? true : false,
        ]);

        $product = new Product;
        $product = $product->fill($request->all());
        if (! $request->operator_id) {
            $product->operator_id = auth()->user()->operator_id;
        }
        if (! $request->measurement_count) {
            $product->measurement_count = 1;
        }
        if (! $request->filled('warehouse_qty_source')) {
            $product->warehouse_qty_source = WarehouseQtySource::defaultFor($product->operator_id)->value;
        }
        $product->save();

        if ($request->hasFile('thumbnail')) {
            $request->validate([
                'thumbnail' => 'sometimes|image|max:10000',
            ]);
            $url = Storage::url($request->thumbnail->storePublicly('sys/products'));
            $product->thumbnail()->updateOrCreate([
                'type' => 1,
            ], [
                'full_url' => $url,
                'local_url' => $url,
            ]);
            // A new product with a photo gets its freezer welcome sketch drawn (queued, inert
            // without an image service).
            app(\App\Services\Products\WelcomeSketch\ProductWelcomeSketchService::class)
                ->requestAfterSave($product->unsetRelation('thumbnail'), auth()->id(), 'created');
        }

        return redirect()->route('products.edit', ['id' => $product->id])->with('success', __('Product saved successfully'));
    }

    /**
     * The product form's live check (Create, Edit, Replicate): is this code free in the whole table? Says only whether
     * it is taken and a free one, never whose product holds it (another operator's catalogue).
     */
    public function codeCheck(Request $request)
    {
        $data = $request->validate(['code' => ['nullable', 'string', 'max:255'], 'except' => ['nullable', 'integer']]);
        $code = \App\Support\ProductCode::normalize($data['code'] ?? '');
        $except = isset($data['except']) ? (int) $data['except'] : null;
        $taken = $code !== '' && \App\Support\ProductCode::isTaken($code, $except);

        return response()->json([
            'code' => $code,
            'taken' => $taken,
            'message' => $taken ? \App\Support\ProductCode::takenMessage($code, $except) : null,
            'suggestion' => $taken ? \App\Support\ProductCode::nextFree($code, $except) : null,
        ]);
    }

    /** Replicate: the same SKU for another operator, as its own product with its own code (ProductReplicator). */
    public function replicate(Request $request, ProductReplicator $replicator, $productId)
    {
        $product = Product::with('cityboxProducts:id,product_id,citybox_product_id')->findOrFail($productId);

        $data = $request->validate([
            'code' => ['required', 'string', 'max:255'],
            'operator_id' => ['required', 'integer', \Illuminate\Validation\Rule::exists('operators', 'id'),
                ...($replicator->allowedOperators() === null ? [] : [\Illuminate\Validation\Rule::in($replicator->allowedOperators())])],
            'warehouse_qty_source' => ['nullable', \Illuminate\Validation\Rule::in(['cms', 'ledger'])],
            'with_unit_cost' => ['required', 'boolean'],
            'with_selling_prices' => ['sometimes', 'boolean'],
        ], [
            'operator_id.required' => __('Please choose the operator.'),
        ]);

        $copy = $replicator->replicate(
            $product,
            $data['code'],
            (int) $data['operator_id'],
            WarehouseQtySource::tryFrom((string) ($data['warehouse_qty_source'] ?? '')) ?? WarehouseQtySource::defaultFor($data['operator_id']),
            (bool) $data['with_unit_cost'],
            auth()->id(),
            (bool) ($data['with_selling_prices'] ?? true),
        );

        return redirect()->route('products.edit', ['id' => $copy->id])->with('success', __('Product replicated as :code', ['code' => $copy->code]));
    }

    /**
     * A channel's To-Pick contribution for the planning date: the picked qty
     * once picked, else the saved pick, else the (limit-capped) refill up to
     * capacity. One definition, used three ways on the Warehouse Qty page and
     * its Excel export: SUM() = To Pick Qty, SUM(× amount) = To Pick value,
     * and COUNT(DISTINCT vend_id WHERE > 0) = "Needed by # of VM".
     */
    private const NEEDED_QTY_CASE_SQL = '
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
        END';

    /**
     * "Available in # of VM": distinct DEPLOYED machines (active, not
     * disposed, bound to a customer) carrying each product on an active
     * channel, plus how many of those machines still hold stock of it,
     * plus how many are running low (machine's total qty of the SKU
     * across its active channels <= 2 — includes empty machines).
     * Unbound machines keep their last planogram while parked in the
     * warehouse, so counting them inflated this above the fleet size
     * (Brian, 2026-08-26). Raw join to vends, so the viewer's operator
     * boundary is applied by hand (see CLAUDE.md, operator isolation).
     */
    private function availableVendCounts(array $productIds)
    {
        $perVend = $this->deployedVendChannelQuery($productIds)
            ->groupBy('vend_channels.product_id', 'vend_channels.vend_id')
            ->selectRaw('vend_channels.product_id, vend_channels.vend_id,
                MAX(vend_channels.qty > 0) as has_stock,
                COALESCE(SUM(vend_channels.qty), 0) as total_qty');

        return DB::query()->fromSub($perVend, 'per_vend')
            ->groupBy('per_vend.product_id')
            ->selectRaw('per_vend.product_id,
                COUNT(*) as vend_count,
                COALESCE(SUM(per_vend.has_stock), 0) as vend_with_stock_count,
                COALESCE(SUM(per_vend.total_qty <= 2), 0) as vend_low_stock_count')
            ->get()
            // SUM() comes back as a decimal string; the page (and its tests)
            // treat these as integers like the COUNT(DISTINCT) they replaced.
            ->map(function ($row) {
                $row->vend_count = (int) $row->vend_count;
                $row->vend_with_stock_count = (int) $row->vend_with_stock_count;
                $row->vend_low_stock_count = (int) $row->vend_low_stock_count;

                return $row;
            })
            ->keyBy('product_id');
    }

    /**
     * Shared base for the "Available in # of VM" figures and the low-stock
     * drill-down: active channels of DEPLOYED machines, viewer boundary
     * applied by hand (raw join to vends — see CLAUDE.md, operator isolation):
     * the operator, then the machines the viewer may see (VendAccess).
     */
    private function deployedVendChannelQuery(array $productIds)
    {
        return VendChannel::query()
            ->join('vends', 'vends.id', '=', 'vend_channels.vend_id')
            ->when(OperatorVendFilterScope::viewerOperatorId(), fn ($q, $operatorId) => $q->where('vends.operator_id', $operatorId))
            ->tap(fn ($q) => VendAccess::current()->constrain($q, 'vends.id'))
            ->whereIn('vend_channels.product_id', $productIds)
            ->where('vend_channels.is_active', true)
            ->where('vends.is_active', true)
            ->where('vends.is_disposed', false)
            ->whereNotNull('vends.customer_id');
    }

    /**
     * Drill-down for the "Available in # of VM" cell on the Warehouse Qty
     * page: the machines behind one of its three figures for one product,
     * with the Site and its refilling route (zone). `scope` picks the figure
     * and mirrors availableVendCounts() exactly:
     *   all        - vend_count            (every deployed machine carrying it)
     *   with_stock - vend_with_stock_count (any active channel qty > 0)
     *   low        - vend_low_stock_count  (machine total <= 2; the default,
     *                so the original "stock <= 2" URL keeps its meaning)
     * A blind flavour resolves through its active housing(s), mirroring the
     * page's aggregation.
     */
    public function lowStockVends(Request $request, $productId)
    {
        $scope = $request->validate([
            'scope' => 'nullable|in:all,with_stock,low',
        ])['scope'] ?? 'low';

        $product = Product::query()
            ->with([
                'blindParentLinks' => fn ($q) => $q
                    ->where('is_active', true)
                    ->whereHas('parentProduct', fn ($pq) => $pq->where('is_active', true)),
            ])
            ->findOrFail($productId);

        $productIds = $product->blindParentLinks->pluck('parent_product_id')
            ->map(fn ($v) => (int) $v)
            ->push($product->id)
            ->unique()->values()->all();

        // "Last Job": the most recent job that actually visited the machine.
        // Same FILTER as Vend::lastOpsJobItem — delivered or beyond, not
        // cancelled, not dated in the future — but the tiebreak differs: that
        // relation orders by created_at (latest()) and reads its job's date,
        // while this takes MAX(ops_jobs.date) outright. The two disagree only
        // when a job carrying an EARLIER date was created after a later-dated
        // one (a backdated entry), where this column shows the later date.
        $lastJobSql = '(select max(ops_jobs.date)
            from ops_job_items
            join ops_jobs on ops_jobs.id = ops_job_items.ops_job_id
            where ops_job_items.vend_id = vends.id
              and ops_job_items.status >= ?
              and ops_job_items.status <> ?
              and ops_jobs.date <= ?)';

        $rows = $this->deployedVendChannelQuery($productIds)
            ->join('customers', 'customers.id', '=', 'vends.customer_id')
            ->leftJoin('zones', 'zones.id', '=', 'customers.zone_id')
            ->leftJoin('vend_prefixes', 'vend_prefixes.id', '=', 'vends.vend_prefix_id')
            ->groupBy('vends.id', 'vends.code', 'vends.code_prefix', 'vend_prefixes.name', 'customers.id', 'customers.name', 'zones.name')
            ->when($scope === 'low', fn ($q) => $q->havingRaw('COALESCE(SUM(vend_channels.qty), 0) <= 2'))
            ->when($scope === 'with_stock', fn ($q) => $q->havingRaw('MAX(vend_channels.qty > 0) = 1'))
            ->selectRaw('vends.id as vend_id, vends.code as vend_code, vends.code_prefix,
                vend_prefixes.name as vend_prefix_name,
                customers.id as customer_id, customers.name as customer_name,
                zones.name as zone_name,
                COALESCE(SUM(vend_channels.qty), 0) as total_qty,
                '.$lastJobSql.' as last_job_date', [
                OpsJob::STATUS_DELIVERED,
                OpsJob::STATUS_CANCELLED,
                Carbon::today()->endOfDay()->toDateTimeString(),
            ])
            ->orderByRaw('zones.name IS NULL, zones.name, customers.name')
            ->get();

        $today = Carbon::today();
        [$machineThirtyDays, $skuWindows] = $this->lowStockVendSales($rows->pluck('vend_id')->all(), $productIds);

        return response()->json([
            'vends' => $rows->map(function ($r) use ($today, $machineThirtyDays, $skuWindows) {
                $lastJobDate = $r->last_job_date ? Carbon::parse($r->last_job_date)->startOfDay() : null;

                return [
                    'vend_id' => $r->vend_id,
                    'vend_code' => VendCode::label($r->code_prefix, $r->vend_code),
                    // The Machine Prefix column (Brian, 2026-10-26) — vend_prefixes.name, as Sales Transactions shows it.
                    'vend_prefix_name' => $r->vend_prefix_name,
                    'site_ref_id' => $r->customer_id + \App\Models\Customer::RUNNING_NUMBER_INIT,
                    'site_name' => $r->customer_name,
                    'zone_name' => $r->zone_name,
                    'qty' => (int) $r->total_qty,
                    'last_job_date' => $lastJobDate?->toDateString(),
                    'last_job_days_ago' => $lastJobDate ? (int) $lastJobDate->diffInDays($today) : null,
                    // VM L30d sales and SKU L7d sales $ (qty) (Brian, 2026-10-27). Cents; null = not available.
                    'vend_thirty_days_amount' => $machineThirtyDays[$r->vend_id] ?? null,
                    'sku_seven_days_amount' => $skuWindows[$r->vend_id]['seven_days_amount'] ?? null,
                    'sku_seven_days_count' => $skuWindows[$r->vend_id]['seven_days_count'] ?? null,
                ];
            })->values(),
        ]);
    }

    /**
     * The two sales columns of the "Machines with stock" list, per vend id:
     * - VM L30d: the whole machine's last 30 days, the Operation Dashboard's figure
     *   (vend_transaction_totals_json.thirty_days_amount). A product-restricted viewer must never see other
     *   suppliers' sales at a machine (ProductAccess::maskWholeMachineJson), so they get THEIR SKUs' 30 days.
     * - SKU L7d: this SKU's last 7 days at that machine (ProductScopedSales::windowsFor, the dashboards' window:
     *   seven completed days + today). A blind flavour counts its housing, like Stock Left.
     * A failing sales query blanks the columns, never the list.
     *
     * @return array{0: array<int, int|null>, 1: array<int, array<string, int>>}
     */
    private function lowStockVendSales(array $vendIds, array $productIds): array
    {
        if ($vendIds === []) {
            return [[], []];
        }

        try {
            $skuWindows = ProductScopedSales::windowsFor($vendIds, $productIds);
        } catch (\Throwable $e) {
            report($e);
            $skuWindows = [];
        }

        $viewerProducts = ProductAccess::current();
        if ($viewerProducts !== null) {
            try {
                $machineThirtyDays = array_map(fn ($w) => $w['amount'], ProductScopedSales::thirtyDaysFor($vendIds, $viewerProducts));
            } catch (\Throwable $e) {
                report($e);
                $machineThirtyDays = [];
            }

            return [$machineThirtyDays, $skuWindows];
        }

        $machineThirtyDays = DB::table('vends')
            ->whereIn('id', $vendIds)
            ->pluck('vend_transaction_totals_json', 'id')
            ->map(function ($json) {
                $amount = json_decode((string) $json, true)['thirty_days_amount'] ?? null;

                return $amount === null ? null : (int) $amount;
            })
            ->all();

        return [$machineThirtyDays, $skuWindows];
    }

    public function availability(Request $request)
    {
        // dd($request->operators, $request->all());
        if ($request->operators == null) {
            if (auth()->user()->operator->code == 'HIPL') {
                $request->merge([
                    'operators' => \App\Support\OperatorScope::defaultFilterIds(),
                ]);
            } else {
                $request->merge(['operators' => [auth()->user()->operator_id]]);
            }
        }

        $request->merge([
            'productAvailableDate' => $request->productAvailableDate ? $request->productAvailableDate : Carbon::today()->addDay()->toDateString(),
        ]);

        // --- Unread Remarks tracking (messenger-style badges) ------------
        // Stamp "viewed" only on a genuine page arrival: a full Inertia visit
        // (not the note-save partial reload, router.reload only:['products'])
        // that isn't an in-page filter search (searched=1) or the Unread view
        // (unread=1). See NoteNotificationService.
        $authUser = auth()->user();

        // Two blocks of this page are internal ops, not stock balance, and each
        // has its own permission so a product owner can be given the page
        // without them (2026-09-10 — prod_owner supplies the stock, we plan the
        // picking). Both are enforced HERE as well as hidden in the Vue: a
        // supplier outside the company should not receive the figures at all.
        //
        //   planning - "Planning" column group (To Pick Qty / Needed by # of VM
        //              / Capped Qty per Channel) and its Planning Date filter.
        //   notes    - the Remarks note, its Unread / @Me Mentioned filters and
        //              the "who last changed this" staff attribution lines.
        $canSeePlanning = $authUser?->can('read product-availability-planning') ?? false;
        $canSeeNotes = $authUser?->can('read product-availability-notes') ?? false;

        $noteService = app(\App\Services\NoteNotificationService::class);
        $isUnreadView = $canSeeNotes && $request->boolean('unread');
        // "@Me Mentioned" view — products whose Remarks @-mention this user.
        $isMentionView = $canSeeNotes && $request->boolean('mentioned');
        $isPartialReload = $request->hasHeader('X-Inertia-Partial-Data');
        // Only stamp "viewed" for someone who actually has the notes: a
        // read-only supplier arriving here must not consume ops' unread badge.
        if ($authUser && $canSeeNotes && ! $request->boolean('searched') && ! $isPartialReload) {
            $noteService->markViewed($authUser, \App\Services\NoteNotificationService::PAGE_AVAILABILITY);
        }
        $availUnreadSince = ($authUser && $canSeeNotes)
            ? $noteService->unreadSince($authUser, \App\Services\NoteNotificationService::PAGE_AVAILABILITY)
            : null;
        $availUnreadCount = ($authUser && $canSeeNotes)
            ? $noteService->productUnreadCount($authUser, $availUnreadSince)
            : 0;
        $availUnreadIds = ($isUnreadView && $authUser)
            ? $noteService->productUnreadIds($authUser, $availUnreadSince)
            : [];
        // Mention badge count + (when in the view) the matching product ids.
        $availMentionCount = ($authUser && $canSeeNotes)
            ? $noteService->productMentionedCount($authUser)
            : 0;
        $availMentionIds = ($isMentionView && $authUser)
            ? $noteService->productMentionedIds($authUser)
            : [];

        $userTimezone = $this->getUserTimezone();
        $productAvailableDateStart = Carbon::parse($request->productAvailableDate, $userTimezone)->startOfDay()->setTimezone('UTC');
        $productAvailableDateEnd = Carbon::parse($request->productAvailableDate, $userTimezone)->endOfDay()->setTimezone('UTC');

        $products = Product::query()
            ->with([
                'isAvailableUpdatedBy',
                'remarksUpdatedBy',
                'latestUnitCost',
                'productLimits' => function ($query) use ($request) {
                    // `date` is a DATE column, so a plain where() is identical to whereDate()
                    // but doesn't wrap the column in DATE(), keeping it index-friendly.
                    $query->where('date', $request->productAvailableDate);
                },
                'productLimits.createdBy',
                'thumbnail',
                // Blind SKU: detect housings (have flavours) and child flavours,
                // and load the flavour summary (weights + thumbnails) for display.
                'blindChildren:id,parent_product_id,child_product_id,weight_pct,sort',
                'blindChildren.childProduct:id,code,name',
                'blindChildren.childProduct.thumbnail',
                // Only surface a "child of X" link when the housing is still a live
                // parent: the link row is active AND the parent product is active.
                // Deactivating a parent SKU drops the badge (and parent aggregation)
                // without destroying the rows, so reactivating restores it.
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
            ->withLastLedgerIncoming()
            ->where('is_active', true)
            ->where('is_inventory', true)
            ->when($isUnreadView, function ($query) use ($availUnreadIds) {
                // Unread view: only products whose Remarks changed (by someone
                // else) since the user's previous visit, newest first. An empty
                // id set yields whereIn([]) → no rows, as intended.
                $query->whereIn('products.id', $availUnreadIds)
                    ->orderByDesc('products.remarks_updated_at');
            })
            ->when($isMentionView, function ($query) use ($availMentionIds) {
                // Mentioned view: only products whose Remarks @-mention the user,
                // newest-updated first. Empty id set → whereIn([]) → no rows.
                $query->whereIn('products.id', $availMentionIds)
                    ->orderByDesc('products.remarks_updated_at');
            })
            ->when($request->sortKey, function ($query, $sortKey) use ($request) {
                // If sorting by calculated fields, keep simple sorts here and handle complex sorts if needed in JS or dedicated query
                // last_incoming_at: cms rows only get theirs from the CMS feed after
                // the query, so that sort happens on the finished collection below.
                if (! in_array($sortKey, ['needed_qty', 'needed_value', 'not_yet_sync_api_qty', 'picked_value_on_date', 'last_incoming_at'])) {
                    $query->orderBy($sortKey, filter_var($request->sortBy, FILTER_VALIDATE_BOOLEAN) ? 'asc' : 'desc');
                }
            }, function ($query) {
                $query->orderBy('code', 'desc');
            })
            ->get();

        $productIds = $products->pluck('id')->toArray();

        // Blind SKU: also aggregate the PARENTS of any displayed flavours, so each
        // housing's planning quantities can be split down onto the flavour rows.
        // Folding the parent ids into the existing IN-lists keeps it to zero extra
        // aggregate queries (and works even when the housing isn't on screen).
        $blindParentIds = $products
            ->flatMap(fn ($p) => $p->relationLoaded('blindParentLinks') ? $p->blindParentLinks->pluck('parent_product_id') : collect())
            ->map(fn ($v) => (int) $v)
            ->unique()->values()->all();
        $productIds = array_values(array_unique(array_merge($productIds, $blindParentIds)));

        // 1. Calculate needed_qty and needed_value
        $neededData = OpsJobItemChannel::query()
            ->leftJoin('ops_job_items', 'ops_job_items.id', '=', 'ops_job_item_channels.ops_job_item_id')
            ->leftJoin('ops_jobs', 'ops_jobs.id', '=', 'ops_job_items.ops_job_id')
            ->leftJoin('vend_channels', 'vend_channels.id', '=', 'ops_job_item_channels.vend_channel_id')
            ->leftJoin('product_limits', function ($join) use ($request) {
                $join->on('product_limits.product_id', '=', 'ops_job_item_channels.product_id')
                    ->where('product_limits.date', '=', $request->productAvailableDate); // DATE column — where() ≡ whereDate(), index-friendly
            })
            ->whereIn('ops_job_item_channels.product_id', $productIds)
            // Note: products.is_available = 1 check is implicit effectively since we only have IDs from the filtered product list
            // but strictly speaking we are aggregating channels for these products.
            // The original subquery filtered by products.is_available = 1. Since $productIds comes from queries with that check (or not), we are good.
            ->whereBetween('ops_jobs.date', [$productAvailableDateStart, $productAvailableDateEnd])
            ->where('ops_jobs.date', '>=', Carbon::today()->toDateString()) // DATE column — where() ≡ whereDate(), index-friendly
            ->groupBy('ops_job_item_channels.product_id')
            ->selectRaw('ops_job_item_channels.product_id,
                COALESCE(SUM('.self::NEEDED_QTY_CASE_SQL.'), 0) as needed_qty,
                COALESCE(SUM(('.self::NEEDED_QTY_CASE_SQL.') * vend_channels.amount), 0) as needed_value,
                COUNT(DISTINCT CASE WHEN ('.self::NEEDED_QTY_CASE_SQL.') > 0 THEN ops_job_items.vend_id END) as needed_vend_count
            ')
            ->get()
            ->keyBy('product_id');

        // Y'day sold — the same measure as the 7-day average beside it, for the
        // single day before today. One indexed day-scan of vend_transactions.
        $yesterdaySold = VendTransactionSalesAggregator::productDayCounts(Carbon::yesterday());

        // "Available in # of VM" — distinct live machines currently carrying each
        // product on an active channel, plus how many of those still hold stock.
        $vendCountData = $this->availableVendCounts($productIds);

        // 2. Calculate not_yet_sync_api_qty
        $notYetSyncData = OpsJobItemChannel::query()
            ->join('vend_channels', 'vend_channels.id', '=', 'ops_job_item_channels.vend_channel_id')
            ->join('ops_job_items', 'ops_job_items.id', '=', 'ops_job_item_channels.ops_job_item_id')
            ->join('ops_jobs', 'ops_jobs.id', '=', 'ops_job_items.ops_job_id')
            ->whereIn('ops_job_item_channels.product_id', $productIds)
            ->where('ops_jobs.date', '>=', Carbon::today()->toDateString()) // DATE column — where() ≡ whereDate(), index-friendly
            ->whereNull('ops_job_items.cms_transaction_id')
            ->groupBy('ops_job_item_channels.product_id')
            ->selectRaw('ops_job_item_channels.product_id, SUM(ops_job_item_channels.picked_qty) as qty')
            ->get()
            ->keyBy('product_id');

        // 3. Calculate picked_value_on_date
        $pickedValueData = OpsJobItemChannel::query()
            ->join('ops_job_items', 'ops_job_items.id', '=', 'ops_job_item_channels.ops_job_item_id')
            ->join('ops_jobs', 'ops_jobs.id', '=', 'ops_job_items.ops_job_id')
            ->join('vend_channels', 'vend_channels.id', '=', 'ops_job_item_channels.vend_channel_id')
            ->whereIn('ops_job_item_channels.product_id', $productIds)
            ->where('ops_job_items.status', '>=', 2) // OpsJob::STATUS_PICKED
            ->where('ops_job_items.status', '!=', 99) // OpsJob::STATUS_CANCELLED
            ->where('ops_jobs.date', $request->productAvailableDate) // DATE column — where() ≡ whereDate(), index-friendly
            ->groupBy('ops_job_item_channels.product_id')
            ->selectRaw('ops_job_item_channels.product_id, COALESCE(SUM(ops_job_item_channels.picked_qty * vend_channels.amount), 0) as value')
            ->get()
            ->keyBy('product_id');

        $cmsQtyAvailableProducts = $this->cmsService->getCMSQtyAvailableApi();

        // Create a lookup map for CMS products for O(1) access
        $cmsQtyMap = [];
        if ($cmsQtyAvailableProducts) {
            foreach ($cmsQtyAvailableProducts as $item) {
                // Ensure 'code' key exists to avoid undefined index errors
                if (isset($item['code'])) {
                    $cmsQtyMap[$item['code']] = $item;
                }
            }
        }

        foreach ($products as $product) {
            // Map calculated values
            $product->needed_qty = $product->is_available ? ($neededData->get($product->id)?->needed_qty ?? 0) : 0;
            $product->needed_value = $product->is_available ? ($neededData->get($product->id)?->needed_value ?? 0) : 0;
            $product->needed_vend_count = $product->is_available ? ($neededData->get($product->id)?->needed_vend_count ?? 0) : 0;
            $product->available_vend_count = $vendCountData->get($product->id)?->vend_count ?? 0;
            $product->available_vend_with_stock_count = $vendCountData->get($product->id)?->vend_with_stock_count ?? 0;
            $product->available_vend_low_stock_count = $vendCountData->get($product->id)?->vend_low_stock_count ?? 0;
            $product->not_yet_sync_api_qty = $notYetSyncData->get($product->id)?->qty ?? 0;
            $product->picked_value_on_date = $pickedValueData->get($product->id)?->value ?? 0;
            $product->yesterday_sold_count = (int) ($yesterdaySold[$product->id] ?? 0);

            // Map Max Ops Job Pick Limit & Created By System from eager loaded relation
            $limit = $product->productLimits->first();
            $product->max_ops_job_pick_limit = $limit ? $limit->qty : null;
            $product->limit_is_created_by_system = $limit ? $limit->is_created_by_system : null;

            if ($product->usesLedgerWarehouseQty()) {
                // Manual (mark1 ledger) product — CityBox SKUs and anything with no
                // CMS presence: the warehouse figure is the ledger (incoming +
                // adjustments − picks), which is ALREADY net of picks, and CMS never
                // deducts for it, so "not yet synced to API" does not apply.
                $product->qty_available_pcs_api = $product->warehouseQty() ?? 0;
                $product->not_yet_sync_api_qty = 0;
                $product->net_available_qty_pcs_api = $product->qty_available_pcs_api;
                // last_incoming_qty / last_incoming_at: the ledger's own, already
                // selected by withLastLedgerIncoming().
            } elseif (isset($cmsQtyMap[$product->code])) {
                $cmsQtyAvailableProduct = $cmsQtyMap[$product->code];
                $product->qty_available_pcs_api = $cmsQtyAvailableProduct['qty'] ?? 0;
                $product->net_available_qty_pcs_api = ($cmsQtyAvailableProduct['qty'] ?? 0) - $product->not_yet_sync_api_qty;
                // CMS's last Stock In batch for this item (pcs + batch date). Null
                // when the item never had one, or on a CMS build without the fields.
                $product->last_incoming_qty = $cmsQtyAvailableProduct['last_incoming_qty'] ?? null;
                $product->last_incoming_at = $cmsQtyAvailableProduct['last_incoming_date'] ?? null;
                // ... and the batch before it. Overwrite unconditionally: the
                // ledger subselects always ran, and a cms-source product must
                // never show a stray mark1-ledger movement here.
                $product->prev_incoming_qty = $cmsQtyAvailableProduct['prev_incoming_qty'] ?? null;
                $product->prev_incoming_at = $cmsQtyAvailableProduct['prev_incoming_date'] ?? null;
            } else {
                // Ensure defaults
                $product->qty_available_pcs_api = 0;
                $product->net_available_qty_pcs_api = 0 - $product->not_yet_sync_api_qty;
                $product->last_incoming_qty = null;
                $product->last_incoming_at = null;
                $product->prev_incoming_qty = null;
                $product->prev_incoming_at = null;
            }
        }

        // Blind SKU: split each housing's To-Pick / Picked / Daily-Sold down to its
        // flavours so the flavour rows forecast blind demand. Housing rows keep their
        // own figures (greyed, already excluded from the subtotal).
        \App\Services\BlindPlanningService::attributeToChildren(
            $products,
            $neededData->map(fn ($r) => $r->needed_qty),
            $notYetSyncData->map(fn ($r) => $r->qty),
            'not_yet_sync_api_qty',
            $yesterdaySold
        );
        // Blind flavours carry no vend_channels of their own — machines
        // "carrying" or "needing" a flavour are the ones carrying/needing its
        // housing(s). Mirror attributeToChildren's additive semantics: add the
        // housings' machine counts on top of the flavour's own (usually 0), so
        // a flavour row never shows "0 machines" beside the positive To-Pick
        // qty it just inherited. A flavour under several housings sums them —
        // a machine carrying both housings counts twice, accepted as rare.
        foreach ($products as $product) {
            if (! $product->relationLoaded('blindParentLinks') || $product->blindParentLinks->isEmpty()) {
                continue;
            }
            $parentIds = $product->blindParentLinks->pluck('parent_product_id');
            $product->available_vend_count += (int) $parentIds->sum(fn ($pid) => $vendCountData->get($pid)?->vend_count ?? 0);
            $product->available_vend_with_stock_count += (int) $parentIds->sum(fn ($pid) => $vendCountData->get($pid)?->vend_with_stock_count ?? 0);
            $product->available_vend_low_stock_count += (int) $parentIds->sum(fn ($pid) => $vendCountData->get($pid)?->vend_low_stock_count ?? 0);
            if ($product->is_available) {
                $product->needed_vend_count += (int) $parentIds->sum(fn ($pid) => $neededData->get($pid)?->needed_vend_count ?? 0);
            }
        }
        // Re-derive Remaining for any flavour whose Picked just gained a blind share.
        foreach ($products as $product) {
            $product->net_available_qty_pcs_api = ($product->qty_available_pcs_api ?? 0) - ($product->not_yet_sync_api_qty ?? 0);
        }

        if ($request->sortKey === 'last_incoming_at') {
            $products = $this->sortByLastIncoming($products, filter_var($request->sortBy, FILTER_VALIDATE_BOOLEAN));
        }

        // Strip the two gated blocks from the payload, here at the boundary
        // rather than earlier: the planning figures cannot just be skipped,
        // because BlindPlanningService reads needed_qty to attribute a blind
        // housing's Picked Qty down to its flavours, and Picked Qty is a column
        // this viewer DOES get. unsetRelation() (not a null) so the resource's
        // whenLoaded() drops the key entirely.
        if (! $canSeePlanning || ! $canSeeNotes) {
            foreach ($products as $product) {
                if (! $canSeePlanning) {
                    $product->needed_qty = null;
                    $product->needed_value = null;
                    $product->needed_vend_count = null;
                    $product->max_ops_job_pick_limit = null;
                    $product->limit_is_created_by_system = null;
                    $product->unsetRelation('productLimits');
                }

                if (! $canSeeNotes) {
                    $product->remarks = null;
                    $product->remarks_updated_at = null;
                    $product->is_available_updated_at = null;
                    $product->unsetRelation('remarksUpdatedBy');
                    $product->unsetRelation('isAvailableUpdatedBy');
                }
            }
        }

        return Inertia::render('Vend/ProductAvailability', [
            'operatorOptions' => OperatorResource::collection(
                Operator::all()
            ),
            'products' => ProductResource::collection(
                $products
            ),
            // Unread Remarks count for the on-page "Unread" toggle button.
            'unreadCount' => $availUnreadCount,
            // Count of products that @-mention the user, for the "@Me Mentioned" button.
            'mentionCount' => $availMentionCount,
            // Same-operator users for the @-mention dropdown in the remarks cell.
            // Follows the notes permission: a viewer with no Remarks cell has no
            // dropdown to open, so shipping them a roster of staff names would
            // be payload they never asked for.
            'mentionableUsers' => ($authUser && $canSeeNotes)
                ? $noteService->mentionableUsers($authUser)
                : [],
        ]);
    }

    /**
     * Order by last_incoming_at (CMS date or ledger datetime), never-stocked
     * rows last in both directions — mirrors the ledger page's SQL ordering.
     */
    private function sortByLastIncoming($products, bool $asc)
    {
        return $products->sort(function ($a, $b) use ($asc) {
            $ta = $a->last_incoming_at ? strtotime((string) $a->last_incoming_at) : null;
            $tb = $b->last_incoming_at ? strtotime((string) $b->last_incoming_at) : null;
            if ($ta === null || $tb === null) {
                return ($ta === null) <=> ($tb === null);
            }

            return $asc ? $ta <=> $tb : $tb <=> $ta;
        })->values();
    }

    public function exportAvailability(Request $request)
    {
        // Re-run the same pipeline as availability()
        if ($request->operators == null) {
            if (auth()->user()->operator->code == 'HIPL') {
                $request->merge([
                    'operators' => \App\Support\OperatorScope::defaultFilterIds(),
                ]);
            } else {
                $request->merge(['operators' => [auth()->user()->operator_id]]);
            }
        }

        $request->merge([
            'productAvailableDate' => $request->productAvailableDate ? $request->productAvailableDate : Carbon::today()->addDay()->toDateString(),
        ]);

        $userTimezone = $this->getUserTimezone();
        $productAvailableDateStart = Carbon::parse($request->productAvailableDate, $userTimezone)->startOfDay()->setTimezone('UTC');
        $productAvailableDateEnd = Carbon::parse($request->productAvailableDate, $userTimezone)->endOfDay()->setTimezone('UTC');

        $products = Product::query()
            ->with(['isAvailableUpdatedBy', 'remarksUpdatedBy', 'latestUnitCost', 'productLimits' => function ($query) use ($request) {
                // `date` is a DATE column, so a plain where() is identical to whereDate()
                // but doesn't wrap the column in DATE(), keeping it index-friendly.
                $query->where('date', $request->productAvailableDate);
            }, 'productLimits.createdBy', 'thumbnail'])
            ->when($request->operators, function ($query, $search) {
                $search = is_array($search) ? $search : [$search];
                if (! in_array('all', $search)) {
                    $query->whereIn('operator_id', app(ProductOwners::class)->forSelection($search));
                }
            })
            ->when($request->product_code, fn ($q, $s) => $q->where('code', 'LIKE', "%{$s}%"))
            ->when($request->product_name, fn ($q, $s) => $q->where('name', 'LIKE', "%{$s}%"))
            ->when($request->is_available !== null, function ($query) use ($request) {
                if ($request->is_available !== 'all') {
                    $query->where('is_available', filter_var($request->is_available, FILTER_VALIDATE_BOOLEAN));
                }
            })
            ->select(['products.id', 'products.avg_seven_days_count', 'products.code', 'products.desc', 'products.name', 'products.is_available', 'products.is_available_updated_at', 'products.is_available_updated_by', 'products.remarks', 'products.remarks_updated_at', 'products.remarks_updated_by', 'products.warehouse_qty_source'])
            ->where('is_active', true)
            ->where('is_inventory', true)
            ->orderBy('code', 'asc')
            ->get();

        $productIds = $products->pluck('id')->toArray();

        $neededData = OpsJobItemChannel::query()
            ->leftJoin('ops_job_items', 'ops_job_items.id', '=', 'ops_job_item_channels.ops_job_item_id')
            ->leftJoin('ops_jobs', 'ops_jobs.id', '=', 'ops_job_items.ops_job_id')
            ->leftJoin('vend_channels', 'vend_channels.id', '=', 'ops_job_item_channels.vend_channel_id')
            ->leftJoin('product_limits', function ($join) use ($request) {
                $join->on('product_limits.product_id', '=', 'ops_job_item_channels.product_id')
                    ->where('product_limits.date', '=', $request->productAvailableDate); // DATE column — where() ≡ whereDate(), index-friendly
            })
            ->whereIn('ops_job_item_channels.product_id', $productIds)
            ->whereBetween('ops_jobs.date', [$productAvailableDateStart, $productAvailableDateEnd])
            ->where('ops_jobs.date', '>=', Carbon::today()->toDateString()) // DATE column — where() ≡ whereDate(), index-friendly
            ->groupBy('ops_job_item_channels.product_id')
            ->selectRaw('ops_job_item_channels.product_id,
                COALESCE(SUM('.self::NEEDED_QTY_CASE_SQL.'), 0) as needed_qty,
                COUNT(DISTINCT CASE WHEN ('.self::NEEDED_QTY_CASE_SQL.') > 0 THEN ops_job_items.vend_id END) as needed_vend_count')
            ->get()->keyBy('product_id');

        $vendCountData = $this->availableVendCounts($productIds);

        $notYetSyncData = OpsJobItemChannel::query()
            ->join('vend_channels', 'vend_channels.id', '=', 'ops_job_item_channels.vend_channel_id')
            ->join('ops_job_items', 'ops_job_items.id', '=', 'ops_job_item_channels.ops_job_item_id')
            ->join('ops_jobs', 'ops_jobs.id', '=', 'ops_job_items.ops_job_id')
            ->whereIn('ops_job_item_channels.product_id', $productIds)
            ->where('ops_jobs.date', '>=', Carbon::today()->toDateString()) // DATE column — where() ≡ whereDate(), index-friendly
            ->whereNull('ops_job_items.cms_transaction_id')
            ->groupBy('ops_job_item_channels.product_id')
            ->selectRaw('ops_job_item_channels.product_id, SUM(ops_job_item_channels.picked_qty) as qty')
            ->get()->keyBy('product_id');

        $cmsQtyAvailableProducts = $this->cmsService->getCMSQtyAvailableApi();
        $cmsQtyMap = [];
        if ($cmsQtyAvailableProducts) {
            foreach ($cmsQtyAvailableProducts as $item) {
                if (isset($item['code'])) {
                    $cmsQtyMap[$item['code']] = $item;
                }
            }
        }

        foreach ($products as $product) {
            $product->needed_qty = $product->is_available ? ($neededData->get($product->id)?->needed_qty ?? 0) : 0;
            $product->needed_vend_count = $product->is_available ? ($neededData->get($product->id)?->needed_vend_count ?? 0) : 0;
            $product->available_vend_count = $vendCountData->get($product->id)?->vend_count ?? 0;
            $product->available_vend_with_stock_count = $vendCountData->get($product->id)?->vend_with_stock_count ?? 0;
            $product->available_vend_low_stock_count = $vendCountData->get($product->id)?->vend_low_stock_count ?? 0;
            $product->not_yet_sync_api_qty = $notYetSyncData->get($product->id)?->qty ?? 0;
            $limit = $product->productLimits->first();
            $product->max_ops_job_pick_limit = $limit ? $limit->qty : null;
            if ($product->usesLedgerWarehouseQty()) {
                // Same branch as index(): ledger products carry the self-system
                // figure (already net of picks); CMS never deducts for them.
                $product->qty_available_pcs_api = $product->warehouseQty() ?? 0;
                $product->not_yet_sync_api_qty = 0;
                $product->net_available_qty_pcs_api = $product->qty_available_pcs_api;
            } elseif (isset($cmsQtyMap[$product->code])) {
                $product->qty_available_pcs_api = $cmsQtyMap[$product->code]['qty'] ?? 0;
                $product->net_available_qty_pcs_api = ($cmsQtyMap[$product->code]['qty'] ?? 0) - $product->not_yet_sync_api_qty;
            } else {
                $product->qty_available_pcs_api = 0;
                $product->net_available_qty_pcs_api = 0 - $product->not_yet_sync_api_qty;
            }
        }

        return Excel::download(
            new ProductAvailabilityExport($products, $request->productAvailableDate),
            'Product_Availability_'.str_replace('-', '', $request->productAvailableDate).'_'.Carbon::now()->format('His').'.xlsx'
        );
    }

    public function update(Request $request, $productId)
    {
        // dd($request->all());
        $request->validate([
            'warehouse_qty_source' => ['sometimes', 'nullable', \Illuminate\Validation\Rule::in(['cms', 'ledger'])],
            // Pieces per smart-freezer slot. Blank means "not measured", never zero pieces.
            'freezer_slot_qty' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:999'],
            'freezer_slot_qty_4' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:999'], // 0 = No: too wide for that basket
            'freezer_slot_qty_5' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:999'], // 0 = No: too wide for that basket
            // Pieces per CityBox chiller channel — same rule, same meaning.
            'chiller_slot_qty' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:999'],
            // Days a CityBox product keeps (Smart Chiller section). Blank = not set.
            'shelf_life_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:3650'],
            'code' => 'required',
            'name' => 'required',
            'operator_id' => 'required',
        ], [
            'operator_id.required' => 'Please choose the operator.',
        ]);

        $product = Product::findOrFail($productId);

        // A changed code must be free in the whole table (ProductCode); an unchanged one is left alone, old duplicates included.
        $request->merge(['code' => \App\Support\ProductCode::normalize($request->input('code'))]);
        if (mb_strtolower($request->input('code')) !== mb_strtolower(\App\Support\ProductCode::normalize($product->code))) {
            return \App\Support\ProductCode::whileHeld($request->input('code'), function () use ($request, $product) {
                $request->validate(['code' => [\App\Support\ProductCode::rule($product->id)]]);

                return $this->updateProduct($request, $product);
            });
        }

        return $this->updateProduct($request, $product);
    }

    private function updateProduct(Request $request, Product $product)
    {
        \App\Support\ProductSubCategory::assertMatches($request, $product);

        $product->fill($request->except(['is_available', 'is_available_updated_at']));
        $product->save();

        // What a vending machine shows comes from /thumbnails: these columns,
        // the tags (labels), the photo, the translated names and the server
        // price. The form saves every field on each Save, so push only when
        // one of them really changed.
        $menuChanged = $product->wasChanged(self::MENU_COLUMNS);
        $photoChanged = false;
        $freezerCapacityChanged = $product->wasChanged(['freezer_slot_qty', 'freezer_slot_qty_4', 'freezer_slot_qty_5']);
        $tagsBefore = $product->tagBindings()->pluck('tag_id')->sort()->values()->all();

        $this->tagBindingService->sync($product, Arr::wrap($request->tags));

        $menuChanged = $menuChanged
            || $tagsBefore !== $product->tagBindings()->pluck('tag_id')->sort()->values()->all();

        if ($request->hasFile('thumbnail')) {
            $request->validate([
                'thumbnail' => 'sometimes|image|max:500',
            ]);
            $url = Storage::url($request->thumbnail->storePublicly('sys/products'));
            $product->thumbnail()->updateOrCreate([
                'type' => 1,
            ], [
                'full_url' => $url,
                'local_url' => $url,
            ]);
            $menuChanged = true;
            $photoChanged = true;
        }

        // Freezer welcome sketch: redraw from a new photo, or draw one for a freezer product that
        // has none. Other saves of a vending-only product never spend an image request.
        $sketches = app(\App\Services\Products\WelcomeSketch\ProductWelcomeSketchService::class);
        if ($request->hasFile('thumbnail')) {
            $sketches->requestAfterSave($product->unsetRelation('thumbnail'), auth()->id(), 'photo_saved');
        } elseif ($sketches->isFreezerProduct($product) && ! $product->welcomeSketch()->exists()) {
            $sketches->requestAfterSave($product, auth()->id(), 'freezer_product');
        }

        if ($request->has('languages')) {
            $product->update([
                'translated_names_json' => $request->languages,
            ]);
            $menuChanged = $menuChanged || $product->wasChanged('translated_names_json');
        }

        $priceAdded = false;

        // A CityBox-owned SKU is priced by their portal, and the edit page hides the
        // block; refuse the write here too so a stale tab or a hand-rolled request
        // cannot leave a price nothing reads.
        if ($request->has('sellingPrices') && ! $product->load('cityboxProducts')->isCityboxOwned()) {
            $sellingPrices = $request->sellingPrices;
            if ($sellingPrices) {
                foreach ($sellingPrices as $sellingPrice) {
                    if (! isset($sellingPrice['id'])) {
                        $product->sellingPrices()->create([
                            'amount' => $sellingPrice['amount'],
                            'type' => $sellingPrice['type'],
                            // Who set it, and the RP's price before (the page deletes, then adds).
                            'created_by' => auth()->id(),
                            'previous_amount' => app(\App\Services\Product\SellingPriceHistory::class)
                                ->previousAmount($product->id, (int) $sellingPrice['type']),
                        ]);
                        $priceAdded = true;
                    }
                }
            }
        }

        if ($request->has('unitCosts')) {
            $unitCosts = $request->unitCosts;
            if ($unitCosts) {
                foreach ($unitCosts as $unitCost) {
                    if (! isset($unitCost['id'])) {
                        if ($product->unitCosts()->exists()) {
                            $product->unitcosts()->update([
                                'is_current' => false,
                            ]);
                        }
                        $product->unitCosts()->create([
                            'cost' => $unitCost['cost'],
                            'date_from' => $unitCost['date_from'],
                        ]);

                        $currentUnitCost = $product->unitCosts()->whereDate('date_from', '<=', Carbon::today()->setTimezone($this->getUserTimezone())->toDateString())->latest('created_at')->first();
                        $currentUnitCost->is_current = true;
                        $currentUnitCost->save();
                    }
                }
            }
        }

        // Vending machines carrying this product re-fetch their menu (debounced
        // per mapping). A new price only shows where the machine follows the
        // Site's pricing; anything else visible goes to every machine.
        // 2026-11-26 outage: ticking Halal on a few products in a row sent every board the full re-read, which
        // re-downloads every photo; the fleet's ~13,000 photo requests took mark1 down for 10 minutes. Without a new
        // photo it is words only, so big boards on 315+ get the light re-read (same /thumbnails JSON, no photos).
        if ($menuChanged) {
            PushMappingMenuSync::scheduleForProduct($product->id, textOnly: ! $photoChanged);
        } elseif ($priceAdded) {
            PushMappingMenuSync::scheduleForProduct($product->id, serverPriceOnly: true);
        }
        // Grab stores on the machine menu price and name it from here (Grab Menu & Prices).
        if ($menuChanged || $priceAdded) {
            app(GrabMenuService::class)->productChanged($product->id);
        }
        if ($freezerCapacityChanged) {
            app(\App\Services\ProductMappingService::class)->syncFreezerCapacityForProduct($product->id);
        }

        return redirect()->back()->with('success', __('Product updated successfully'));
    }

    public function toggleActivateDeactivate($productId)
    {
        $product = Product::findOrFail($productId);
        $product->is_active = ! $product->is_active;
        $product->save();

        $this->vendChannelService->syncAllVendChannelsJson($product->vendChannels->pluck('vend_id')->toArray());

        return redirect()->back();
    }

    public function toggleIsAvailable(Request $request)
    {
        $product = Product::findOrFail($request->product_id);
        $product->is_available = ! $product->is_available;
        $product->is_available_updated_by = auth()->user()->id;
        $product->is_available_updated_at = Carbon::now();
        $product->save();

        $this->vendChannelService->syncAllVendChannelsJson($product->vendChannels->pluck('vend_id')->toArray());
    }

    public function updateRemarks(Request $request, $productId)
    {
        $product = Product::findOrFail($productId);
        $product->remarks = $request->remarks;
        $product->remarks_updated_by = auth()->user()->id;
        $product->remarks_updated_at = Carbon::now();
        $product->save();

        return redirect()->back();
    }

    public function bindUom(Request $request, $productId)
    {
        // dd($request->all());
        $product = Product::findOrFail($productId);

        if ($request->is_base_uom) {
            $product->productUoms()->update(['is_base_uom' => false]);
        }

        if ($request->is_transaction_uom) {
            $product->productUoms()->update(['is_transaction_uom' => false]);
        }

        $product->productUoms()->create($request->all());

        return redirect()->route('products');
    }

    public function delete($productId)
    {
        $product = Product::findOrFail($productId);
        $product->delete();

        return redirect()->route('products')->with('success', __('Product deleted successfully'));
    }

    public function deleteProductUom($productUomId)
    {
        $productUom = ProductUom::findOrFail($productUomId);

        if ($productUom->is_base_uom) {
            $assignProductBaseUom = $productUom->product->productUoms()->where('value', 1)->first();
            if ($assignProductBaseUom) {
                $assignProductBaseUom->is_base_uom = true;
                $assignProductBaseUom->save();
            }
        }

        if ($productUom->is_transaction_uom) {
            $assignProductTransactionUom = $productUom->product->productUoms()->orderBy('value', 'desc')->first();
            if ($assignProductTransactionUom) {
                $assignProductTransactionUom->is_transaction_uom = true;
                $assignProductTransactionUom->save();
            }
        }

        $productUom->delete();

        return redirect()->back()->with('success', __('UOM deleted successfully'));
    }

    /**
     * Product -> Edit -> Unit Cost "remove". The page called this for months
     * with no route behind it (every click 404'd - EATZ, 2026-10-07).
     *
     * - Reached only through a product the viewer may see: UnitCost has no
     *   scope of its own, so a bare findOrFail would delete any operator's row.
     * - A cost already stamped on a sale (vend_transactions /
     *   vend_transaction_items.unit_cost_id) is kept: deleting it would strip
     *   the cost off those sales in GP. Add a new cost dated from today instead.
     *   Both lookups go through product_id, which is indexed; unit_cost_id is not.
     * - Deleting the current cost promotes the next one by the same rule
     *   update() uses when a cost is added.
     */
    public function deleteUnitCost($unitCostId)
    {
        $unitCost = UnitCost::whereNull('product_mapping_id')->findOrFail($unitCostId);
        $product = Product::findOrFail($unitCost->product_id);

        $usedBySales = DB::table('vend_transactions')
            ->where('product_id', $product->id)
            ->where('unit_cost_id', $unitCost->id)
            ->exists()
            || DB::table('vend_transaction_items')
                ->where('product_id', $product->id)
                ->where('unit_cost_id', $unitCost->id)
                ->exists();

        if ($usedBySales) {
            return redirect()->back()->withErrors([
                'unit_cost' => 'This unit cost is already used by recorded sales, so it cannot be deleted. Add a new unit cost instead - it takes over from its start date.',
            ]);
        }

        DB::transaction(function () use ($unitCost, $product) {
            $wasCurrent = (bool) $unitCost->is_current;
            $unitCost->delete();

            if ($wasCurrent) {
                $next = $product->unitCosts()
                    ->whereDate('date_from', '<=', Carbon::today()->setTimezone($this->getUserTimezone())->toDateString())
                    ->latest('created_at')
                    ->first();

                if ($next) {
                    $next->is_current = true;
                    $next->save();
                }
            }
        });

        return redirect()->back()->with('success', __('Unit cost deleted successfully'));
    }

    public function deleteSellingPrice($sellingPriceId)
    {
        $sellingPrice = SellingPrice::findOrFail($sellingPriceId);
        // SellingPrice has no scope of its own; go through a visible product.
        $product = Product::with('cityboxProducts:id,product_id,citybox_product_id')->findOrFail($sellingPrice->product_id);
        // A CityBox-owned SKU's RP rows are their price groups (CityboxPriceGroupSync); the next sync
        // would put a deleted one straight back.
        if ($product->isCityboxOwned()) {
            return redirect()->back()->withErrors(['selling_price' => 'This price comes from a CityBox price group — change it in the CityBox portal.']);
        }
        $sellingPrice->delete();

        PushMappingMenuSync::scheduleForProduct($sellingPrice->product_id, serverPriceOnly: true);
        app(GrabMenuService::class)->productChanged((int) $sellingPrice->product_id);

        return redirect()->back()->with('success', __('Selling price deleted successfully'));
    }

    public function edit(Request $request, $productId)
    {
        $product = Product::with([
            'attachments',
            'category',
            'categoryGroup',
            // Selling Price(s) are hidden for a CityBox-owned SKU (Product::isCityboxOwned).
            'cityboxProducts:id,product_id,citybox_product_id',
            'latestUnitCost',
            'operator',
            'productUoms.uom',
            'sellingPrices.creator:id,name',
            'tagBindings.tag',
            'thumbnail',
            'unitCosts' => function ($query) {
                $query->orderBy('date_from', 'desc')->orderBy('created_at', 'desc');
            },
            // Blind SKU: flavours bound under this product (when is_parent_sku).
            'blindChildren.childProduct:id,code,name',
            'blindChildren.childProduct.thumbnail',
        ])->findOrFail($productId);

        $className = get_class(new Product);

        return Inertia::render('Product/Edit', [
            'categories' => CategoryResource::collection(
                Category::with('categoryGroup')
                    ->where('classname', $className)
                    ->orderBy('name')
                    ->get()
            ),
            'categoryGroups' => CategoryGroupResource::collection(
                CategoryGroup::where('classname', $className)
                    ->orderBy('name')
                    ->get()
            ),
            'languageOptions' => config('language'),
            'measurementUnitOptions' => Product::MEASUREMENT_UNIT_MAPPINGS,
            'operatorOptions' => OperatorResource::collection(
                Operator::all()
            ),
            'priceTypeOptions' => SellingPrice::TYPE_MAPPINGS,
            'productTagOptions' => TagResource::collection(
                Tag::where('classname', $className)
                    ->orderBy('name')
                    ->get()
            ),
            'uoms' => UomResource::collection(
                Uom::query()
                    ->orderBy('sequence')
                    ->get()
            ),
            'product' => ProductResource::make($product),
            // Selling Price(s): every change, newest first, from user_logs (each row carries its own
            // set at / by / previous price).
            'sellingPriceHistory' => app(\App\Services\Product\SellingPriceHistory::class)->forProduct($product),
            // A CityBox-owned SKU's prices are their price groups (read-only, CityboxPriceGroupSync).
            'cityboxPriceGroups' => $product->isCityboxOwned() ? \App\Services\Citybox\CityboxPriceGroupSync::sourcesFor($product) : [],
            // Smart Freezer AI Training: this product's modelling application to Zijia and its log.
            'aiTraining' => app(\App\Services\SmartFreezer\Zijia\ZijiaSkuApplicationService::class)->pageData($product),
            // "Create in CMS" (App\Services\Cms\CmsItemCreator): shown only to HappyIce staff when the CMS key is set.
            'cmsItem' => [
                'can_create' => app(\App\Services\Cms\CmsItemCreator::class)->allowedFor($request->user()),
                'refer_id' => $product->cms_refer_id,
            ],
            // Look-alike group (read only here; managed on Products → Look-alike Groups).
            'lookalikeGroup' => app(\App\Services\SmartFreezer\LookalikeGroups::class)->forProduct($product),
            // Freezer welcome sketch: the drawing the freezer's welcome scene drops for this product.
            'welcomeSketch' => app(\App\Services\Products\WelcomeSketch\ProductWelcomeSketchService::class)->pageData($product),
            // Blind SKU: real flavours selectable as children (never a housing).
            'flavourOptions' => ProductResource::collection(
                Product::with(['thumbnail', 'latestUnitCost'])
                    ->where('is_active', true)
                    ->where('is_inventory', true)
                    ->where('is_parent_sku', false)
                    ->where('id', '!=', $product->id)
                    ->orderBy('code')
                    ->get()
            ),
        ]);
    }

    /**
     * Blind SKU: replace the flavour children + weights bound to a parent product.
     * Mirrored client-side: weights are 1..100 and the active children sum to 100.
     */
    public function saveChildren(Request $request, $productId)
    {
        $product = Product::findOrFail($productId);

        if (! $product->is_parent_sku) {
            return back()->withErrors(['children' => 'This product is not a blind parent SKU.']);
        }

        $validated = $request->validate([
            'children' => ['present', 'array'],
            'children.*.child_product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'children.*.weight_pct' => ['required', 'integer', 'min:1', 'max:100'],
            'children.*.sort' => ['nullable', 'integer'],
        ]);

        $children = $validated['children'];

        if (count($children) > 0) {
            $sum = array_sum(array_column($children, 'weight_pct'));
            if ($sum !== 100) {
                return back()->withErrors(['children' => "Flavour ratios must add up to 100% (currently {$sum}%)."]);
            }

            $childIds = array_column($children, 'child_product_id');
            if (in_array($product->id, $childIds)) {
                return back()->withErrors(['children' => 'A housing cannot contain itself.']);
            }

            // No nested housings: a child cannot itself be a parent SKU.
            $parentChildCount = Product::withoutGlobalScopes()
                ->whereIn('id', $childIds)
                ->where('is_parent_sku', true)
                ->count();
            if ($parentChildCount > 0) {
                return back()->withErrors(['children' => 'A flavour cannot itself be a parent SKU.']);
            }
        }

        DB::transaction(function () use ($product, $children) {
            $keepIds = [];
            foreach ($children as $i => $c) {
                $row = ProductChild::updateOrCreate(
                    [
                        'parent_product_id' => $product->id,
                        'child_product_id' => $c['child_product_id'],
                    ],
                    [
                        'weight_pct' => $c['weight_pct'],
                        'sort' => $c['sort'] ?? $i,
                        'is_active' => true,
                    ]
                );
                $keepIds[] = $row->id;
            }

            ProductChild::where('parent_product_id', $product->id)
                ->when(! empty($keepIds), fn ($q) => $q->whereNotIn('id', $keepIds))
                ->delete();
        });

        // Immediately tabulate the ratio-weighted blended unit cost from the
        // children's current costs and save it as the parent's current cost
        // (synchronous, so the new entry appears right after Save Flavours).
        $result = \App\Services\BlindSkuService::recomputeForParent($product->fresh());

        if ($result === 'incomplete') {
            return back()->with('warning', __('Flavours saved, but the blended unit cost was not generated — one or more flavours have no current unit cost yet. Set their unit cost, then re-save.'));
        }

        return back()->with('success', __('Flavours saved — blended unit cost auto-generated.'));
    }

    public function updateMaxOpsJobPickLimit(Request $request, $productID)
    {
        $product = Product::findOrFail($productID);
        $startDateStr = $request->date;
        $newValue = $request->max_ops_job_pick_limit; // Can be a number or null ("No")

        // 1. Update the record for the specific date the user clicked
        if ($newValue === null) {
            $product->productLimits()
                ->where('date', $startDateStr)
                ->delete();
        } else {
            $product->productLimits()->updateOrCreate([
                'date' => $startDateStr,
            ], [
                'qty' => $newValue,
                'setup_date' => Carbon::now(),
                'is_created_by_system' => false,
                'created_by' => auth()->user()->id,
            ]);
        }

        // 2. Propagation: Forward seed to the next 5 days
        $startDate = Carbon::parse($startDateStr)->startOfDay();
        for ($i = 1; $i <= 5; $i++) {
            $targetDate = $startDate->copy()->addDays($i);
            $targetDateStr = $targetDate->toDateString();

            // Check if the target day already has a manual setting
            $targetLimit = $product->productLimits()
                ->where('date', $targetDateStr)
                ->first();

            // RESPECT future manual overrides (Green labels)
            if ($targetLimit && ! $targetLimit->is_created_by_system) {
                // If we hit a manual override, STOP propagating this change further forward?
                // Or just skip this day? User said "propagate till before that day value being set".
                // Stop is usually the intent of "till before".
                break;
            }

            // Apply the new value (either Qty or No)
            if ($newValue === null) {
                // Propagate "No"
                $product->productLimits()
                    ->where('date', $targetDateStr)
                    ->delete();
            } else {
                // Propagate Quantity
                $product->productLimits()->updateOrCreate([
                    'date' => $targetDateStr,
                ], [
                    'qty' => $newValue,
                    'setup_date' => Carbon::now(),
                    'is_created_by_system' => true,
                    'created_by' => auth()->user()->id,
                ]);
            }
        }

        // 3. Sync JSON Cache (for Dashboard and mobile)
        $this->syncProductLimitJson($product);

        $this->vendChannelService->syncAllVendChannelsJson($product->vendChannels->pluck('vend_id')->toArray());

        return redirect()->back();
    }

    protected function syncProductLimitJson(Product $product)
    {
        // Fetch all current limits for this product and rebuild the JSON
        $limits = $product->productLimits()->orderBy('date')->get();
        $json = [];
        foreach ($limits as $limit) {
            $json[$limit->date->toDateString()] = $limit->qty;
        }
        $product->max_ops_job_pick_limit_json = $json;
        $product->save();
    }
}
