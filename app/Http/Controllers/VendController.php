<?php

namespace App\Http\Controllers;

// use App\Exports\VendTempExport;
use App\Http\Resources\CategoryGroupResource;
use App\Http\Resources\CategoryResource;
use App\Http\Resources\CountryResource;
use App\Http\Resources\CustomerResource;
use App\Http\Resources\DCVend\CustomerResource as DCVendCustomerResource;
use App\Http\Resources\DCVend\VendResource as DCVendResource;
use App\Http\Resources\DeliveryPlatformResource;
use App\Http\Resources\LocationTypeResource;
use App\Http\Resources\ModemTypeResource;
use App\Http\Resources\ModemUnitResource;
use App\Http\Resources\OperatorResource;
use App\Http\Resources\PaymentGatewayLogResource;
use App\Http\Resources\PaymentGatewayResource;
use App\Http\Resources\PaymentMethodResource;
use App\Http\Resources\ProductMappingResource;
use App\Http\Resources\ProductResource;
use App\Http\Resources\TagResource;
use App\Http\Resources\TelcoResource;
use App\Http\Resources\UserResource;
use App\Http\Resources\VendChannelErrorResource;
use App\Http\Resources\VendChannelResource;
use App\Http\Resources\VendConfigResource;
use App\Http\Resources\VendContractResource;
use App\Http\Resources\VendDBResource;
use App\Http\Resources\VendFanResource;
use App\Http\Resources\VendModelResource;
use App\Http\Resources\VendPrefixResource;
use App\Http\Resources\VendResource;
use App\Http\Resources\VendTempResource;
use App\Http\Resources\VendTransactionItemResource;
use App\Http\Resources\VendTransactionResource;
use App\Http\Resources\ZoneResource;
use App\Jobs\ExportVendTransactionCsv;
use App\Jobs\ExportVendTransactionCsvChunk;
use App\Jobs\PublishMqtt;
use App\Jobs\SyncVendCustomerCms;
use App\Jobs\Vend\SaveVendChannelsJson;
use App\Mail\VendChannelErrorLogsMail;
use App\Models\Campaign;
use App\Models\CampaignItem;
use App\Models\CardSettlementRow;
use App\Models\CardTerminal;
use App\Models\CardTerminalBinding;
use App\Models\CardTerminalUnit;
use App\Models\Category;
use App\Models\CategoryGroup;
use App\Models\Country;
use App\Models\Customer;
use App\Models\DeliveryPlatform;
use App\Models\ExportJob;
use App\Models\ExportJobChunk;
use App\Models\LocationType;
use App\Models\ModemType;
use App\Models\ModemUnit;
use App\Models\Operator;
use App\Models\OpsJob;
use App\Models\PaymentGateway;
use App\Models\PaymentGatewayLog;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductMapping;
use App\Models\ProductMappingItem;
use App\Models\RefundTicket;
use App\Models\RefundTicketItem;
use App\Models\RemoteCardTerminal;
use App\Models\Scopes\OperatorCustomerFilterScope;
use App\Models\Scopes\OperatorVendFilterScope;
use App\Models\SellingPrice;
use App\Models\Tag;
use App\Models\Telco;
use App\Models\User;
use App\Models\Vend;
use App\Models\VendChannel;
use App\Models\VendChannelError;
use App\Models\VendChannelErrorLog;
use App\Models\VendConfig;
use App\Models\VendContract;
use App\Models\VendLog;
use App\Models\VendModel;
use App\Models\VendPrefix;
use App\Models\VendSnapshot;
use App\Models\VendTemp;
use App\Models\VendTransaction;
use App\Models\Zone;
use App\Services\CampaignWireSerializer;
use App\Services\CardSettlement\CardTerminalBindingService;
use App\Services\CardSettlement\Payout\SettlementPayoutResolver;
use App\Services\CmsService;
use App\Services\CustomerSummaryAggregator;
use App\Services\Freezer\FreezerControlService;
use App\Services\HappyHour\HappyHourWelcomeFallback;
use App\Services\HistoryService;
use App\Services\MapService;
use App\Services\MqttService;
use App\Services\OpsDashboard\CriticalAttention;
use App\Services\OpsDashboard\MachineAlerts;
use App\Services\PaymentGatewayService;
use App\Services\ProductMappingService;
use App\Services\RunningNumberService;
use App\Services\Screenshot\VendScreenshotHistory;
use App\Services\UserLogger;
use App\Services\VendDataService;
use App\Services\VendDispenseService;
use App\Services\VendJobService;
use App\Support\DispenseVerdict;
use App\Support\FreezerBasketLayout;
use App\Support\OperatorScope;
use App\Support\ProductAccess;
use App\Support\ProductScopedSales;
use App\Support\Sales\BasketLineShare;
use App\Support\TransactionAccess;
use App\Support\VendAccess;
use App\Support\VendCode;
use App\Traits\GetUserTimezone;
use App\Traits\HasFilter;
use Carbon\Carbon;
use DB;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Intervention\Image\Laravel\Facades\Image;
use Maatwebsite\Excel\Facades\Excel;
use Rap2hpoutre\FastExcel\FastExcel;

class VendController extends Controller
{
    /** vend_daily_stats metrics written by RecordVendLinkHealth (P heartbeat, 306+ / v14+). */
    private const LINK_HEALTH_METRICS = ['mqtt_offline_s', 'mqtt_drops', 'mqtt_recycles', 'mqtt_conn_fails'];

    /**
     * Ops Dashboard "MQTT Offline" fields for one machine. Every value is NULL
     * when the machine sent nothing for that day — an older build that does not
     * measure its link must read as "no data", never as 0 minutes offline.
     *
     * @param  array<string, array<string, int>>  $byMetric  metric => date => count
     * @return array<string, int|null>
     */
    private static function linkHealthFields(array $byMetric, string $d1, string $d2, string $d3): array
    {
        $offline = $byMetric['mqtt_offline_s'] ?? [];

        return [
            'mqtt_offline_1d_s' => $offline[$d1] ?? null,
            'mqtt_offline_2d_s' => $offline[$d2] ?? null,
            'mqtt_offline_3d_s' => $offline[$d3] ?? null,
            'mqtt_drops_1d' => $byMetric['mqtt_drops'][$d1] ?? null,
            'mqtt_recycles_1d' => $byMetric['mqtt_recycles'][$d1] ?? null,
            'mqtt_conn_fails_1d' => $byMetric['mqtt_conn_fails'][$d1] ?? null,
        ];
    }

    /** vend_daily_stats gauges written by RecordVendTradeQueue (P heartbeat, 307+ / v15+). */
    private const TRADE_QUEUE_METRICS = ['trade_queue', 'trade_queue_age_s'];

    /**
     * Ops Dashboard "Unsent Sales" fields for one machine: TRADEs the machine
     * holds on disk that mark1 has not accepted yet, the age of the oldest,
     * and when that reading was taken. NULL = the machine sent no reading
     * today (build older than big 307 / small v15), never "0 unsent".
     *
     * @param  array<string, array<string, int>>  $byMetric  metric => date => count
     * @param  array<string, array<string, string>>  $atByMetric  metric => date => updated_at
     * @return array<string, int|string|null>
     */
    private static function tradeQueueFields(array $byMetric, array $atByMetric, string $d1): array
    {
        return [
            'trade_queue' => $byMetric['trade_queue'][$d1] ?? null,
            'trade_queue_age_s' => $byMetric['trade_queue_age_s'][$d1] ?? null,
            'trade_queue_at' => $atByMetric['trade_queue'][$d1] ?? null,
        ];
    }

    use GetUserTimezone, HasFilter;

    /**
     * Physical baskets on a smart-freezer door — fixed hardware (left column
     * 1-3 top→bottom, right column 4-6), mirrored by the APK's FreezerGrid and
     * the ProductMapping SmartFreezerLayout editor.
     */
    private const SMART_FREEZER_BASKETS = 6;

    protected $cmsService;

    protected $historyService;

    protected $mapService;

    protected $mqttService;

    protected $paymentGatewayService;

    protected $productMappingService;

    protected $runningNumberService;

    protected $vendDataService;

    protected $vendDispenseService;

    protected $vendJobService;

    public function __construct(
        CmsService $cmsService,
        HistoryService $historyService,
        MqttService $mqttService,
        PaymentGatewayService $paymentGatewayService,
        RunningNumberService $runningNumberService,
        VendDataService $vendDataService,
        VendDispenseService $vendDispenseService,
        VendJobService $vendJobService
    ) {
        $this->middleware(['permission:read vend-customers'])->only(['indexCustomer', 'customerIndexAttention', 'customerIndexAlertCount']);
        // Dashboard (Lite) is a SEPARATE method, so it needs its own entry —
        // `only('indexCustomer')` above does NOT cover indexCustomerLite, and
        // without this line the route is reachable by any authenticated user
        // even though it renders the whole Operation Dashboard dataset.
        // Gated on its own permission rather than `read vend-customers` so
        // "Lite but not Full" is expressible (see RolePermissionSyncSeeder).
        $this->middleware(['permission:read vend-customers-lite'])->only('indexCustomerLite');
        $this->middleware(['permission:read machine-view'])->only('index');
        $this->middleware(['permission:read machine-view|read vend-customers'])->only('logs');
        // The page and both its exports: the exports hold exactly what the page shows.
        $this->middleware(['permission:read transactions'])
            ->only(['transactionIndex', 'exportTransactionExcel', 'exportTransactionCsv']);
        // Same permission as the sidebar entry and the Ops Dashboard's link to it.
        $this->middleware(['permission:read transactions-payment-gateway'])
            ->only(['paymentGatewayTransactionIndex', 'exportPaymentGatewayTransactionExcel']);

        // Phase 2 of the Operation Dashboard (full + Lite): same gate as the two
        // pages it serves — it returns site money for any posted customer ids.
        $this->middleware(['permission:read vend-customers|read vend-customers-lite'])->only('customerIndexAggregates');

        // Write routes (2026-09-15 audit M2-03). Each is gated on the permission
        // held by the page(s) whose buttons post to it — a wrong gate here 403s a
        // live workflow, so the pairing is documented per group:
        //  - /vends/{id}/update: Setting/Edit + Setting/Parameter (update
        //    machine-settings) and the Machine View form (update vends).
        //  - unbind-customer: Setting/Edit and DeliveryPlatform/EditItem (its
        //    button is gated on `update vends`, operator_admin holds it).
        //  - edit-products / upload-attachments have no live Vue caller today
        //    (Vend/ChannelOverview + Vend/Form are not imported anywhere); gated
        //    with the same pair so the dead routes are not open doors.
        $this->middleware(['permission:update machine-settings|update vends'])
            ->only(['editProducts', 'uploadAttachment']);
        // Setting/Edit Save and Unbind Machine & Site: an operator too (Brian, 2026-12-10), on its own machine
        // (Vend::findOrFail is scoped), with the machine's record above the mapping kept as it is
        // (MachineSettingsAccess::keepLockedFields).
        $this->middleware(['permission:update machine-settings|update vends|'.\App\Support\MachineSettingsAccess::OPERATOR])
            ->only(['update', 'unbindCustomer']);
        // Unbind Machine & Deactivate Site: the SITE goes inactive (a Site field, operators hold `update customers`).
        $this->middleware(['permission:update machine-settings|'.\App\Support\MachineSettingsAccess::OPERATOR])
            ->only(['unbindCustomerDeactivate']);
        // Setting/Edit only: the machine's own form (HappyIce staff + driver).
        // The mapping and fan rows sit below the view-only block: an operator's too (Brian, 2026-12-10).
        $this->middleware([\App\Support\MachineSettingsAccess::OPERATE_MIDDLEWARE])
            ->only(['replaceProductMapping', 'promoteUpcomingProductMapping', 'resetFanDetection']);
        // Setting/Edit "Sync APK Settings": the machine re-reads its settings, changes nothing. An operator may
        // press it on its own machine too (2026-12-10, App\Support\MachineSettingsAccess; Vend::findOrFail scopes it).
        $this->middleware([\App\Support\MachineSettingsAccess::OPERATE_MIDDLEWARE])->only('syncApkSettings');
        // Remote controls. Rendered UNGATED on Vend/Edit (Advance Control), which
        // is reached from Machine View (`read machine-view`) and from the Ops
        // Dashboard's machine link (`admin-access vend-customers`), and gated on
        // `update machine-settings` on Setting/Edit. The OR is exactly the set
        // of roles that can open a page carrying the button; driver / picker /
        // prod_owner / licensee / franchisee / hid_user / observer are outside it.
        $this->middleware(['permission:update machine-settings|update vends|read machine-view|admin-access vend-customers'])
            ->only(['restartAPK', 'restartVMC', 'syncVendChannels', 'triggerLogUpload']);
        // /vends/create has no live caller (Vend/Create.vue is not imported);
        // machines are created via /settings/vend/store under this permission.
        $this->middleware(['permission:create machine-settings'])->only('create');
        // Free dispense over MQTT — staff only.
        $this->middleware(['permission:admin-access vends'])->only('dispenseProduct');

        $this->cmsService = $cmsService;
        $this->historyService = $historyService;
        $this->mapService = new MapService;
        $this->mqttService = $mqttService;
        $this->paymentGatewayService = $paymentGatewayService;
        $this->productMappingService = new ProductMappingService;
        $this->runningNumberService = $runningNumberService;
        $this->vendDataService = $vendDataService;
        $this->vendDispenseService = $vendDispenseService;
        $this->vendJobService = $vendJobService;
    }

    public function index(Request $request)
    {
        $request->merge(['visited' => isset($request->visited) ? $request->visited : true]);
        if (! isset($request->is_active)) {
            if (
                auth()->user()->hasRole('superadmin') or
                auth()->user()->hasRole('admin') or
                auth()->user()->hasRole('supervisor') or
                auth()->user()->hasRole('observer_transactions') or
                auth()->user()->isDriver()
            ) {
                $request->merge(['is_active' => 'true']);
            } else {
                $request->merge(['is_active' => 'all']);
            }
        }

        if (auth()->user()->is_production_status_only) {
            $request->merge([
                'status' => 'factory',
            ]);
        } else {
            $request->merge([
                'status' => $request->status != null ? $request->status : 'active',
            ]);
        }

        if (! $request->operators) {
            $userOperator = auth()->user()->operator;

            if ($userOperator && $userOperator->code === 'HIPL') {
                $relatedCodes = \App\Support\OperatorScope::PARENT_GROUP_CODES; // one definition of the sibling group

                $operatorIds = Operator::whereIn('code', $relatedCodes)
                    ->pluck('id')
                    ->filter()
                    ->values()
                    ->toArray();

                $request->merge(['operators' => $operatorIds]);
            } else {
                $request->merge(['operators' => [$userOperator?->id]]);
            }
        }

        $request->merge([
            'indexType' => 'vends',
            'numberPerPage' => isset($request->numberPerPage) ? $request->numberPerPage : 50,
            'sortKey' => isset($request->sortKey) ? $request->sortKey : 'balance_percent',
            'sortBy' => isset($request->sortBy) ? $request->sortBy : true,
        ]);
        $className = get_class(new Customer);

        $sortKey = $request->sortKey;
        $needsVc = in_array($sortKey, ['thirty_days_over_full_load_ratio', 'total_stock_amount', 'total_full_load_amount']);
        $needsVcCost = in_array($sortKey, ['total_stock_cost']);

        $vends = Vend::query()
            ->with([
                'cardTerminal',
                'customer:id,name,code,person_id',
                'customer.deliveryAddress',
                'modemType',
                'modemUnit',
                'productMapping:id,name',
                'deliveryProductMappingVends.deliveryProductMapping.deliveryPlatformOperator.deliveryPlatform:id,name',
            ]);

        $vends->leftJoin('customers', 'vends.customer_id', '=', 'customers.id')
            ->leftJoin('categories', 'categories.id', '=', 'customers.category_id')
            ->leftJoin('category_groups', 'category_groups.id', '=', 'categories.category_group_id')
            ->leftJoin('location_types', 'location_types.id', '=', 'customers.location_type_id')
            ->leftJoin('operators', 'operators.id', '=', 'vends.operator_id')
            ->leftJoin('product_mappings', 'product_mappings.id', '=', 'vends.product_mapping_id')
            ->leftJoin('zones', 'zones.id', '=', 'customers.zone_id')
            ->leftJoin('addresses', function ($query) {
                $query->on('addresses.modelable_id', '=', 'customers.id')
                    ->where('addresses.modelable_type', '=', 'App\Models\Customer')
                    ->where('addresses.type', '=', 2);
            })
            ->leftJoin('vend_configs', 'vend_configs.id', '=', 'vends.vend_config_id')
            ->leftJoin('vend_prefixes', 'vend_prefixes.id', '=', 'vends.vend_prefix_id')
            ->leftJoin('modem_types', 'modem_types.id', '=', 'vends.modem_type_id')
            ->leftJoin('modem_units', 'modem_units.id', '=', 'vends.modem_unit_id');

        $vends = $this->filterVendsDB($vends, $request);
        $vends = $this->filterOperatorDB($vends);

        // Subquery Joins for sorting columns
        $needsVc = in_array($request->sortKey, ['total_full_load_amount', 'total_stock_amount', 'thirty_days_over_full_load_ratio']);
        $needsVcCost = in_array($request->sortKey, ['total_stock_cost']);
        $needsVcStock = in_array($request->sortKey, ['actual_stock_in_value', 'actual_stock_in_qty']);
        $needsLastOpsJobs = in_array($request->sortKey, ['last_ops_job_acc_total_amount', 'last_ops_job_acc_total_count', 'last_ops_job_amount', 'last_ops_job_cash_amount', 'last_ops_job_count']);
        $needsLastSecondOpsJobs = in_array($request->sortKey, ['last_second_ops_job_acc_total_amount', 'last_second_ops_job_acc_total_count', 'last_second_ops_job_amount', 'last_second_ops_job_cash_amount', 'last_second_ops_job_count']);
        $needsNextOpsJobs = in_array($request->sortKey, ['next_ops_job_amount', 'next_ops_job_cash_amount', 'next_ops_job_count']);
        $needsLastThirtyDaysStockIn = in_array($request->sortKey, ['last_thirty_days_stock_in_amount', 'last_thirty_days_stock_in_qty', 'thirty_days_stock_in_delta_amount', 'thirty_days_stock_in_delta_percent']);

        $total = (clone $vends)->count();

        // Apply conditional joins for data retrieval
        $vends->when($needsVc, function ($query) {
            $query->leftJoin(DB::raw('
                (
                    SELECT vend_id, SUM(amount * qty) AS total_stock_amount, SUM(amount * capacity) AS total_full_load_amount
                    FROM vend_channels
                    WHERE is_active = true
                    AND capacity > 0'.\App\Support\ProductAccess::channelSqlFilter().'
                    GROUP BY vend_id
                ) AS vc
            '), 'vc.vend_id', '=', 'vends.id');
        })
            ->when($needsVcCost, function ($query) {
                $query->leftJoin(DB::raw('
                (
                    SELECT
                        vend_channels.vend_id,
                        SUM(vend_channels.qty * unit_costs.cost) AS total_stock_cost
                    FROM
                        vend_channels
                    INNER JOIN
                        products ON vend_channels.product_id = products.id
                    INNER JOIN
                        unit_costs ON products.id = unit_costs.product_id
                    WHERE
                        unit_costs.is_current = true
                    -- Blind SKU: exclude per-mapping blended rows so a parent with
                    -- multiple current blended costs cannot multiply this sum.
                    AND unit_costs.product_mapping_id IS NULL
                    AND vend_channels.is_active = true
                    AND vend_channels.capacity > 0'.\App\Support\ProductAccess::channelSqlFilter().'
                    GROUP BY
                        vend_channels.vend_id
                ) AS vc_cost
            '), 'vc_cost.vend_id', '=', 'vends.id');
            });

        $selectColumns = [
            'vends.id AS id',
            'vends.id AS vend_id',
            'vends.t1_lowest_48h',
            'vends.amount_average_day',
            'vends.begin_date',
            'vends.card_terminal_id',
            'vends.code',
            'vends.code_prefix',
            'vends.acb_vmc_pa_json',
            'vends.apk_ver_json',
            // OTA check-in channel: the smart freezer reports ONLY here, so
            // apk_ver_json is NULL on it. Merged with apk_ver_json.apkver by
            // App\ValueObjects\ReportedApkVersion in VendResource. Plain
            // columns off the already-joined vends row - no extra join.
            'vends.apk_version_code',
            'vends.apk_checked_in_at',
            'vends.balance_percent',
            'vends.serial_num',
            'vends.temp',
            'vends.temp_updated_at',
            'vends.termination_date',
            'vends.coin_amount',
            'vends.firmware_ver',
            'vends.internet_source',
            'vends.internet_provider',
            'vends.internet_signal',
            'vends.internet_signal_max',
            'vends.internet_network',
            'vends.internet_updated_at',
            'vends.is_active AS vend_is_active',
            'vends.is_door_open',
            'vends.is_disposed',
            'vends.is_sold',
            'vends.is_mqtt',
            'vends.is_mqtt_active',
            'vends.is_online',
            'vends.is_sensor_normal',
            'vends.is_temp_active',
            'vends.is_temp_error',
            'vends.is_testing',
            'vends.label_name',
            'vends.lcd_monitor_id',
            'vends.last_updated_at',
            'vends.modem_type_id',
            'vends.modem_unit_id',
            'vends.mqtt_last_updated_at',
            'vends.operator_id',
            'vends.out_of_stock_sku_percent',
            'vends.parameter_json',
            'vends.product_mapping_id',
            'vends.is_fan_enabled',
            'vends.termination_date',
            'vends.vend_channel_totals_json',
            'vends.vend_channel_error_logs_json',
            'vends.vend_channels_json',
            'vends.vend_transaction_totals_json',
            'vends.vend_type_id',
            'vends.virtual_vend_records_thirty_days_amount_average',
            'vends.is_active AS is_active',
            'customers.id AS customer_id',
            'customers.code AS customer_code',
            'customers.is_active AS customer_is_active',
            'customers.name AS customer_name',
            'customers.person_json',
            'customers.person_id AS person_id',
            'customers.selling_price_type',
            'customers.virtual_customer_prefix',
            'customers.virtual_customer_code',
            'modem_types.name AS modem_type_name',
            'modem_types.is_resetable AS modem_type_is_resettable',
            'modem_units.imei AS modem_unit_imei',
            'modem_units.is_online AS modem_unit_is_online',
            'modem_units.last_updated_at AS modem_unit_last_updated_at',
            'product_mappings.name AS product_mapping_name',
            'product_mappings.remarks AS product_mapping_remarks',
            'product_mappings.is_smart AS product_mapping_is_smart',
            'vends.machine_type',
            // Smart Chiller (CityBox) row: identity + their last-poll status, plain columns (no join).
            'vends.citybox_equipment_id',
            'vends.citybox_status_json',
            'vends.citybox_synced_at',
            'operators.code AS operator_code',
            'operators.name AS operator_name',
            'vend_configs.name AS vend_config_name',
            'vends.vend_vend_config_version',
            'vends.upcoming_product_mapping_id',
            'vend_prefixes.name AS vend_prefix_name',
            'customers.totals_json AS customers_totals_json',
            // 'delivery_platforms.slug AS delivery_platform_slug'
        ];

        if ($needsVc) {
            $selectColumns[] = 'vc.total_full_load_amount';
            $selectColumns[] = 'vc.total_stock_amount';
        }

        if ($needsVcCost) {
            $selectColumns[] = 'vc_cost.total_stock_cost';
        }

        $vends->select($selectColumns);

        $page = Paginator::resolveCurrentPage() ?: 1;
        $perPage = $request->numberPerPage === 'All' ? 10000 : ($request->numberPerPage ?: 50);

        $items = $vends->forPage($page, $perPage)->get();

        $vends = new LengthAwarePaginator($items, $total, $perPage, $page, [
            'path' => Paginator::resolveCurrentPath(),
            'query' => $request->query(),
        ]);

        if (! $needsVc || ! $needsVcCost) {
            $types = [];
            if (! $needsVc) {
                $types[] = 'vc';
            }
            if (! $needsVcCost) {
                $types[] = 'vc_cost';
            }
            $this->loadAggregates($vends->getCollection(), $types);
        }

        // "Access Product(s)": /vends carries no product.unrestricted guard, so
        // a restricted viewer reaches it. Its channel sub-selects are already
        // product-filtered, but the two cards below are whole-machine
        // vend_records money - strip before they are summed.
        $this->stripWholeMachineMoney($vends->getCollection());

        $totals = [
            // 'thirtyDays' => collect((clone $vends)
            //                 ->items())
            //                 ->sum(function($vend) {
            //                     return $vend->vend_transaction_totals_json ? json_decode($vend->vend_transaction_totals_json)->thirty_days_amount : 0;
            //                 })/100,
            // 'thirthyDaysAvg' => collect((clone $vends)
            //                 ->items())
            //                 ->sum(function($vend) {
            //                     return $vend->vend_transaction_totals_json ? json_decode($vend->vend_transaction_totals_json)->vend_records_thirty_days_amount_average : 0;
            //                 })/100,
            'thirtyDays' => collect((clone $vends)
                ->items())
                ->sum(function ($vend) {
                    return $vend->vend_transaction_totals_json ? $vend->vend_transaction_totals_json['thirty_days_amount'] : 0;
                }) / 100,
            // customers_totals_json is a raw SELECT alias, not one of the row
            // fields stripWholeMachineMoney() blanks - guard it explicitly.
            'thirthyDaysAvg' => ProductAccess::isRestricted() ? 0 : collect((clone $vends)
                ->items())
                ->sum(function ($vend) {
                    $customerTotals = is_string($vend->customers_totals_json)
                        ? json_decode($vend->customers_totals_json, true)
                        : $vend->customers_totals_json;

                    return $customerTotals ? ($customerTotals['vend_records_thirty_days_amount_average'] ?? 0) : 0;
                }) / 100,
        ];

        return Inertia::render('Vend/Index', [
            'cmsEndpoint' => config('app.cms_url'),
            'constTempError' => VendTemp::TEMPERATURE_ERROR,
            'deliveryPlatformOptions' => DeliveryPlatformResource::collection(
                DeliveryPlatform::orderBy('name')->get()
            ),
            'deviceTypes' => Vend::DEVICE_TYPE_MAPPINGS,
            'indexType' => $request->indexType,
            'lcdMonitorOptions' => Vend::LCD_MONITOR_MAPPINGS,
            'locationTypeOptions' => LocationTypeResource::collection(
                LocationType::orderBy('sequence')->get()
            ),
            'modemTypeOptions' => ModemTypeResource::collection(
                ModemType::orderBy('id')->get()
            ),
            'modemUnitOptions' => ModemUnitResource::collection(
                ModemUnit::orderBy('imei')->get()
            ),
            'nextDeliveryDriverOptions' => DB::table('customers')
                ->where('cms_invoice_history->next_delivery_driver', '!=', null)
                ->selectRaw('DISTINCT cms_invoice_history->>"$.next_delivery_driver" AS name')
                ->get(),
            'operatorOptions' => OperatorResource::collection(
                Operator::with('logo')->orderBy('name')->get()
            ),
            'productOptions' => ProductResource::collection(
                Product::query()
                    ->with('thumbnail')
                    ->select('id', 'code', 'desc', 'name', 'is_available')
                    ->where('is_active', true)
                    ->where('is_inventory', true)
                    ->orderBy('code')
                    ->get()
            ),
            'sellingPriceTypeOptions' => SellingPrice::TYPE_MAPPINGS,
            'totals' => $totals,
            'vends' => VendResource::collection($vends),
            'vendChannelErrors' => VendChannelErrorResource::collection(VendChannelError::orderBy('code')->get()),
            'vendConfigOptions' => VendConfigResource::collection(
                VendConfig::orderBy('name')->get()
            ),
            'vendModelOptions' => VendModelResource::collection(
                VendModel::orderBy('name')->get()
            ),
            'vendPrefixOptions' => VendPrefixResource::collection(
                VendPrefix::orderBy('name')->get()
            ),
        ]);
    }

    /**
     * Operations ▸ Dashboard (Lite).
     *
     * Same data + same filters as the full Operation Dashboard — only the
     * Inertia page component differs (Vend/CustomerIndexLite renders the
     * glance-view subset of columns for retail operators). Kept as a thin
     * wrapper so the two pages can never drift apart on query semantics,
     * scoping or permissions.
     */
    public function indexCustomerLite(Request $request)
    {
        return $this->indexCustomer($request, true);
    }

    /**
     * The Operation Dashboard's request defaults that decide its population: visited, the
     * permission-gated Include unbound?, the Machine / Customer Status defaults by role, and the
     * viewer's operator group. indexCustomer and customerIndexAttention both call this, so the
     * Needs attention section can never count a different set of machines from the cards.
     */
    private function applyCustomerIndexRequestDefaults(Request $request): void
    {
        $request->merge(['visited' => isset($request->visited) ? $request->visited : true]);

        // NB: || not `or` — `or` has lower precedence than `=` and would
        // only assign the FIRST hasRole() result.
        $isAdminish = auth()->user()->hasRole('superadmin')
            || auth()->user()->hasRole('admin')
            || auth()->user()->hasRole('supervisor')
            || auth()->user()->hasRole('observer_transactions')
            || auth()->user()->isDriver();

        // "Include unbound?" — the top-row checkbox on Vend/CustomerIndex.vue.
        // Lists machines with no site binding (vends.customer_id NULL) as
        // well, standing in for the retired Vend/Index page. Off by default,
        // so the page is byte-identical to before the toggle existed.
        // Decided ONCE here — permission-gated, so a driver or a tampered
        // query string cannot switch it on — and merged back so every helper
        // that rebuilds the row source (Grouped? seed, pre-Search cards)
        // reads the same decision. See customerIndexBaseQuery().
        $includeUnboundVends = $request->boolean('include_unbound_vends')
            && auth()->user()->can('admin-access vend-customers');
        $request->merge(['include_unbound_vends' => $includeUnboundVends]);

        if ($request->indexType === 'customers') {
            // 5-value Customer Status (matches Customer::STATUSES_MAPPING),
            // replacing the binary "Customer Active?" filter on this page.
            // Defaults to Active for admin-ish roles, else "All" — mirrors the
            // prior is_active default. Then we push customer_status into the
            // request's `status` slot so Customer::filterIndex's existing
            // status_id branch picks it up, and neutralise is_active so the
            // legacy boolean filter doesn't conflict (`is_active=true` AND
            // `status=1` would yield zero rows).
            if ($request->customer_status === null || $request->customer_status === '') {
                $request->merge(['customer_status' => $isAdminish ? [Customer::STATUS_ACTIVE, Customer::STATUS_REMOVED] : 'all']);
            }
            $request->merge([
                'status' => $request->customer_status,
                'is_active' => 'all',
            ]);
        } elseif (! isset($request->is_active)) {
            // Vends list — keep the existing binary is_active default.
            if ($isAdminish) {
                $request->merge(['is_active' => 'true']);
            } else {
                $request->merge(['is_active' => 'all']);
            }
        }

        if (! $request->operators) {
            $userOperator = auth()->user()->operator;

            if ($userOperator && $userOperator->code === 'HIPL') {
                $relatedCodes = \App\Support\OperatorScope::PARENT_GROUP_CODES; // one definition of the sibling group

                $operatorIds = Operator::whereIn('code', $relatedCodes)
                    ->pluck('id')
                    ->filter()
                    ->values()
                    ->toArray();

                $request->merge(['operators' => $operatorIds]);
            } else {
                $request->merge(['operators' => [$userOperator?->id]]);
            }
        }

        // Set only after the status branch above read the caller's own indexType; the filter
        // chain reads `status` as the CUSTOMER's status once this is set.
        $request->merge(['indexType' => 'customers']);
    }

    /**
     * @param  bool  $lite  Render the Dashboard (Lite) page instead of the full
     *                      Dashboard. The Lite page has no pre-Search aggregate
     *                      cards, so the (expensive) all-rows card query is
     *                      skipped for it. Everything else is identical.
     */
    public function indexCustomer(Request $request, bool $lite = false)
    {
        // Every default that decides WHICH machines the page counts, in one place: the
        // pre-Search Needs attention endpoint applies the same ones (customerIndexAttention).
        $this->applyCustomerIndexRequestDefaults($request);
        $includeUnboundVends = $request->boolean('include_unbound_vends');

        // "Access Product(s)": every money column below is blanked for a
        // restricted viewer, but ORDER BY still runs on the real value - sorting
        // by "L30d Sales" would hand back other parties' machines ranked by
        // revenue with the figures merely hidden. Fall back to the page's own
        // default sort instead of honouring the request.
        $requestedSortKey = isset($request->sortKey) ? $request->sortKey : 'balance_percent';
        // "# of No Found in Txn" was removed from this page (2026-09-27); its
        // sort aliases no longer exist, so a bookmarked URL still carrying one
        // would ORDER BY a missing column. Fall back to the default sort.
        if (in_array($requestedSortKey, ['nofound_txn_1d_count', 'nofound_txn_2d_count', 'nofound_txn_3d_count'], true)) {
            $requestedSortKey = 'balance_percent';
        }
        // Sales(qty) is the exception: the column shows the viewer's OWN
        // product sales (ProductScopedSales), so the rows are ranked by that
        // figure in PHP once the population is known (sortByScopedSales()).
        // SQL still falls back to the default sort underneath.
        $scopedSalesSortKey = ProductAccess::isRestricted()
            ? ProductScopedSales::sortableKeyOf($requestedSortKey)
            : null;
        if (ProductAccess::isRestricted() && ($scopedSalesSortKey !== null || $this->isProductRestrictedSortKey($requestedSortKey))) {
            $requestedSortKey = 'balance_percent';
        }

        $request->merge([
            'indexType' => 'customers',
            'numberPerPage' => isset($request->numberPerPage) ? $request->numberPerPage : 50,
            'sortKey' => $requestedSortKey,
            'sortBy' => isset($request->sortBy) ? $request->sortBy : true,
            'productAvailableDate' => isset($request->productFilters['productAvailableDate']) ? Carbon::parse($request->productFilters['productAvailableDate'])->toDateString() : Carbon::today()->addDay()->toDateString(),
        ]);

        $className = get_class(new Customer);

        // Same reading filterVendsDB applies to sortBy (true = ascending).
        $sortAscending = filter_var($request->sortBy, FILTER_VALIDATE_BOOLEAN);
        $sortKey = $request->sortKey;
        $needsVc = in_array($sortKey, ['thirty_days_over_full_load_ratio', 'total_stock_amount', 'total_full_load_amount']);
        $needsVcCost = in_array($sortKey, ['total_stock_cost']);
        $needsVcStock = in_array($sortKey, ['actual_stock_in_value', 'actual_stock_in_qty']);
        $needsLastOpsJobs = in_array($sortKey, ['last_ops_job_acc_total_amount', 'last_ops_job_acc_total_count', 'last_ops_job_amount', 'last_ops_job_cash_amount', 'last_ops_job_count']);
        $needsLastSecondOpsJobs = in_array($sortKey, ['last_second_ops_job_acc_total_amount', 'last_second_ops_job_acc_total_count', 'last_second_ops_job_amount', 'last_second_ops_job_cash_amount', 'last_second_ops_job_count']);
        $needsNextOpsJobs = in_array($sortKey, ['next_ops_job_amount', 'next_ops_job_cash_amount', 'next_ops_job_count']);
        $needsLastThirtyDaysStockIn = in_array($sortKey, ['last_thirty_days_stock_in_amount', 'last_thirty_days_stock_in_qty', 'thirty_days_stock_in_delta_amount', 'thirty_days_stock_in_delta_percent', 'last_thirty_days_jobs_done_count']);
        // Sort hooks for the Contract Type column's Accumulated VendEarning and
        // L30d VendEarning rows. Both are normally computed in PHP after the
        // page is fetched (see the post-query loops further down). When the
        // user sorts by them we expose a matching SQL alias on the SELECT so
        // filterVendsDB() can ORDER BY the alias across the full result set.
        $needsAccumulatedVendingEarning = in_array($sortKey, ['accumulate_vending_earning_cents']);
        $needsThirtyDaysVendingEarning = in_array($sortKey, ['thirty_days_vending_earning_cents']);
        // External Subsidize / Net Loc Fee sort. Both normally computed in the
        // Vue cell (Ext Sub from the customer's current contract; Net Loc Fee =
        // Location Fees − Ext Sub). When the user sorts by them we expose
        // matching SQL aliases (external_subsidize / net_loc_fee) so the ORDER
        // BY applies across the full result set, not just the current page.
        $needsExternalSubsidize = in_array($sortKey, ['external_subsidize']);
        $needsNetLocFee = in_array($sortKey, ['net_loc_fee']);
        // PWRON 1d/2d/3d sort. Counts are normally attached in the post-query
        // PHP loop further down (see "PWRON 1d / 2d / 3d counts per vend").
        // When the user sorts by them we expose matching SQL aliases on the
        // SELECT via a single conditional-aggregation leftJoin against
        // vend_daily_stats so filterVendsDB() can ORDER BY across the full
        // result set (otherwise sort would only work within the current page).
        $needsPwron = in_array($sortKey, ['pwron_1d_count', 'pwron_2d_count', 'pwron_3d_count']);
        // "# of Refund" 1d/2d/3d sort — same pattern, but counted straight off
        // refund_tickets (one row per submitted RF ticket, any status — same
        // "how many claims did this machine generate" semantics as the Refund
        // page's Machine RF 24h flag). Table is small; DATE(created_at) over a
        // 3-day window is cheap.
        $needsRefund = in_array($sortKey, ['refund_1d_count', 'refund_2d_count', 'refund_3d_count']);
        // "MQTT Offline" 1d/2d/3d sort — seconds without a subscribed MQTT
        // session per day, reported by big 306+ / small v14+ on the P heartbeat
        // (vend_daily_stats metric=mqtt_offline_s, see RecordVendLinkHealth).
        // Unlike PWRON the aliases stay NULL for machines that do not report
        // (older builds): "no data" must never read as "0 min offline".
        $needsMqttOffline = in_array($sortKey, ['mqtt_offline_1d_s', 'mqtt_offline_2d_s', 'mqtt_offline_3d_s']);
        // "Unsent Sales" sort — today's TradeOutbox backlog (vend_daily_stats
        // metric=trade_queue, RecordVendTradeQueue). NULL for machines that do
        // not report, sorted last like MQTT Offline.
        $needsTradeQueue = $sortKey === 'trade_queue';
        // Dates are app-TZ — mirrors the post-query loop and matches how
        // IncrementVendDailyStat buckets writes. Computed up here so both the
        // sort-leftJoin and the post-query enrichment use the same values.
        $pwronDate1d = Carbon::today()->toDateString();
        $pwronDate2d = Carbon::today()->subDay()->toDateString();
        $pwronDate3d = Carbon::today()->subDays(2)->toDateString();

        $shouldAutoload = $request->boolean('autoload', false);
        $perPage = $request->numberPerPage === 'All' ? 10000 : $request->numberPerPage;
        $perPage = $perPage ?: 50;
        $mapApiKey = $this->mapService->getMapApiKeyByUser(auth()->user());

        // Deferred aggregates (perf): when the frontend opts in via
        // defer_aggregates=1, skip the heavy per-row aggregate computation
        // (loadAggregates + ops-job / earning / PWRON enrichment) so the table
        // paints fast; the frontend then fetches those columns in the
        // background via customerIndexAggregates() and merges them in.
        //
        // GUARD: never defer when the user sorts by a heavy column — the row
        // ORDER depends on those values, so they must be computed inline. In
        // that case we silently ignore the flag and behave exactly as before.
        $deferAggregates = $request->boolean('defer_aggregates')
            && ! $needsVc && ! $needsVcCost && ! $needsVcStock
            && ! $needsLastOpsJobs && ! $needsLastSecondOpsJobs && ! $needsNextOpsJobs
            && ! $needsLastThirtyDaysStockIn && ! $needsAccumulatedVendingEarning
            && ! $needsThirtyDaysVendingEarning && ! $needsExternalSubsidize
            && ! $needsNetLocFee && ! $needsPwron && ! $needsMqttOffline;

        // Pre-Search aggregate cards ("Last 30 days" + "Current") — computed
        // across ALL rows matching the current filters (NOT capped by
        // numberPerPage) on the initial, non-autoload page load. Null on the
        // Search/autoload path so the frontend falls back to its existing
        // page-scoped totals/currentStats once the table is loaded.
        $initialStats = null;
        // Reasons per machine while "Show Alert/Error" is on (null otherwise).
        $machineAlerts = null;

        if ($shouldAutoload) {
            $vends = $this->customerIndexBaseQuery($includeUnboundVends)
                ->with([
                    'deliveryAddress',
                    // Customer Tag chips + last-edited-by audit line for the
                    // new "Customer Tag / Note" column. Mirrors the eager-load
                    // already used by the Customer Summary page so the same
                    // VendResource fields are populated here.
                    'tagBindings',
                    'tagBindings.tag:id,name,slug,classname',
                    'notesUpdatedBy:id,name',
                    // Audit user for the inline Ops Note edit (same Customer
                    // row, same pattern as notesUpdatedBy).
                    'opsNoteUpdatedBy:id,name',
                    'lastOpsJobItem:id,ops_job_id,status,vend_id,customer_id,sequence,stock_action_type,frozen_at,frozen_snapshot',
                    'lastOpsJobItem.opsJob:id,code,date,delivered_by',
                    'lastOpsJobItem.opsJob.deliveredBy:id,name,username',
                    'lastOpsJobItem.vend:id,upcoming_product_mapping_id,product_mapping_id',
                    'lastOpsJobItem.vend.productMapping:id,upcoming_product_mapping_id,name',
                    'lastOpsJobItem.vend.upcomingProductMapping:id,name',
                    'lastOpsJobItem.vend.productMapping.upcomingProductMapping:id,name',
                    'lastSecondOpsJobItem:id,ops_job_id,status,vend_id,customer_id,sequence,stock_action_type',
                    'lastSecondOpsJobItem.opsJob:id,code,date,delivered_by',
                    'lastSecondOpsJobItem.opsJob.deliveredBy:id,name,username',
                    'lastSecondOpsJobItem.vend:id,upcoming_product_mapping_id,product_mapping_id',
                    'lastSecondOpsJobItem.vend.productMapping:id,upcoming_product_mapping_id,name',
                    'lastSecondOpsJobItem.vend.upcomingProductMapping:id,name',
                    'lastSecondOpsJobItem.vend.productMapping.upcomingProductMapping:id,name',
                    'nextOpsJobItem:id,ops_job_id,status,vend_id,customer_id,remarks,sequence,stock_action_type',
                    'nextOpsJobItem.opsJob:id,code,date,delivered_by',
                    'nextOpsJobItem.opsJob.deliveredBy:id,name,username',
                    'nextOpsJobItem.vend:id,upcoming_product_mapping_id,product_mapping_id',
                    'nextOpsJobItem.vend.productMapping:id,upcoming_product_mapping_id,name',
                    'nextOpsJobItem.vend.upcomingProductMapping:id,name',
                    'nextOpsJobItem.vend.productMapping.upcomingProductMapping:id,name',
                    // Modem data (type alias + unit online/last-seen) is NOT
                    // eager-loaded here: it comes from the modem_type_alias /
                    // modem_unit_* correlated subqueries on the SELECT below,
                    // so unbound machines (no customer to hang Customer::vend()
                    // on) get a real badge instead of a false "N/A".
                    'vend.productMapping:id,upcoming_product_mapping_id,name',
                    // Upcoming new mapping for the machine — drives the "New"
                    // badge next to the product mapping name in the machine
                    // column on Vend/CustomerIndex. Mirrors the eager loads the
                    // Ops Job columns already use: an upcoming mapping can sit
                    // either directly on the vend (vend.upcomingProductMapping)
                    // or on its current mapping (productMapping.upcomingProductMapping).
                    'vend.upcomingProductMapping:id,name',
                    'vend.productMapping.upcomingProductMapping:id,name',
                    'vend.deliveryProductMappingVends:id,vend_id,delivery_product_mapping_id',
                    'vend.deliveryProductMappingVends.deliveryProductMapping:id,delivery_platform_operator_id',
                    'vend.deliveryProductMappingVends.deliveryProductMapping.deliveryPlatformOperator:id,delivery_platform_id',
                    'vend.deliveryProductMappingVends.deliveryProductMapping.deliveryPlatformOperator.deliveryPlatform:id,name',
                    // Campaign(s) bound to the machine via its APK settings
                    // (Vend -> apkSettings -> campaigns). Drives the new
                    // "Campaign" badge under the Ref Price line on
                    // Vend/CustomerIndex. Only active campaigns are surfaced
                    // (filtered in VendResource).
                    'vend.apkSettings:id,name',
                    'vend.apkSettings.campaigns:id,name,is_active,start_at,end_at',
                    // Happy Hour campaign(s) the machine is bound to — the
                    // "★ HH" badge under the Campaign badge (VendResource).
                    'vend.happyHourCampaigns:id,name,is_active,starts_on,ends_on,days_mask,window_start,window_end,discount_pct',
                ]);

            // Joins live in customerIndexBaseQuery() — shared with the Grouped?
            // seed and the pre-Search cards so all three read one population.

            // ── Grouped "travel together" (Operation Dashboard) ─────────────────
            // When the "Grouped?" toggle is on, a co-located cluster must appear as
            // a unit: if ANY member matches the current filters, ALL members show —
            // even siblings that fail those filters (strong override) — and cluster
            // members are ordered adjacent. We pre-compute the whole-cluster id set
            // (matched sites ∪ their group-mates), restrict the query to it, and add
            // the user sort via a slim request so filterVendsDB contributes ORDER BY
            // only (its row-narrowing would otherwise re-exclude the siblings).
            // When the toggle is off, nothing changes — the normal path runs.
            $groupOn = $request->boolean('group_siblings');
            if ($groupOn) {
                // Restrict to whole matched clusters (matched sites ∪ their
                // group-mates), then order by the USER's sort only — no top-pinning.
                // The "travel together" clustering (pull a cluster's members up to
                // the rank of its best member) is applied in PHP once the rows are
                // fetched (see the $groupOn pagination branch below). Doing it there
                // keeps clusters contiguous even when they'd straddle a page break,
                // and lets a cluster sit at its ranked position instead of the top.
                $expanded = $this->groupedExpandedIds($request);
                if ($expanded['unbound_vends']) {
                    // Site-less machines have no customers.id to whitelist, so
                    // they are OR-ed in by vends.id. They carry no
                    // customer_group_id, so the cluster placement below simply
                    // leaves them in their sorted slot.
                    $vends->where(function ($q) use ($expanded) {
                        $q->whereIn('customers.id', $expanded['customers'] ?: [-1])
                            ->orWhereIn('vends.id', $expanded['unbound_vends']);
                    });
                } else {
                    $vends->whereIn('customers.id', $expanded['customers'] ?: [-1]);
                }
                $sortReq = new Request([
                    'indexType' => 'customers',
                    'visited' => true,
                    'sortKey' => $request->sortKey,
                    'sortBy' => $request->sortBy,
                ]);
                $vends = $this->filterVendsDB($vends, $sortReq);
            } else {
                $vends = $this->filterVendsDB($vends, $request);
            }
            $vends = $this->filterOperatorDB($vends, $this->customerIndexOperatorColumn($includeUnboundVends));

            // "Show Alert/Error" (Brian, 2026-10-19): only the machines, among those the filters
            // above chose, with at least one red badge or Needs attention reason (MachineAlerts).
            // The population is the filters' own (as Needs attention reads it), not Grouped?'s
            // clusters: a sibling pulled in only by its group-mate is not this list's business.
            // `alert_reason` narrows to one reason; the counts stay over the whole list.
            if ($request->boolean('alerts_only')) {
                $population = $this->customerIndexFilteredQuery($request)
                    ->whereNotNull('vends.id')->distinct()->pluck('vends.id')->map(fn ($id) => (int) $id)->all();
                $machineAlerts = app(MachineAlerts::class)->forVendIds($population);
                $machineAlerts['machine_count'] = count($population);
                $machineAlerts['reason'] = $request->filled('alert_reason') ? (string) $request->alert_reason : null;
                $listed = collect($machineAlerts['by_vend'])
                    ->filter(fn ($tags) => $machineAlerts['reason'] === null || in_array($machineAlerts['reason'], array_column($tags, 'key'), true))
                    ->keys()->all();
                $vends->whereIn('vends.id', $listed ?: [-1]);
            }

            $countQuery = clone $vends;
            $total = $countQuery->count();

            // Pre-fetch operator customer IDs once (~1 ms, indexed) so the ROW_NUMBER
            // sort subqueries can drive into ops_job_items with an explicit IN list.
            // An INNER JOIN to customers lets MySQL pick the wrong join order (full
            // ops_job_items scan → join → filter) — an IN list forces BKA probes via
            // idx_oji_cust_created (customer_id, created_at) and eliminates the ambiguity.
            $sortOperatorIds = collect((array) $request->operators)->filter()->map(fn ($v) => (int) $v)->all();
            $sortCustomerIn = '0'; // safe default — matches nothing
            if (($needsLastOpsJobs || $needsLastSecondOpsJobs || $needsLastThirtyDaysStockIn) && $sortOperatorIds) {
                $scopedIds = DB::table('customers')
                    ->whereIn('operator_id', $sortOperatorIds)
                    ->pluck('id')
                    ->map(fn ($v) => (int) $v)
                    ->all();
                if ($scopedIds) {
                    $sortCustomerIn = implode(',', $scopedIds);
                }
            }

            $vends->when($needsVc, function ($query) {
                $query->leftJoin(DB::raw('
                (
                    SELECT vend_id, SUM(amount * qty) AS total_stock_amount, SUM(amount * capacity) AS total_full_load_amount
                    FROM vend_channels
                    WHERE is_active = true
                    AND capacity > 0'.\App\Support\ProductAccess::channelSqlFilter().'
                    GROUP BY vend_id
                ) AS vc
            '), 'vc.vend_id', '=', 'vends.id');
            })
                ->when($needsVcCost, function ($query) {
                    // Removed the products bridge join — vend_channels.product_id links
                    // directly to unit_costs.product_id (saves one PK lookup per row).
                    $query->leftJoin(DB::raw('
                (
                    SELECT
                        vend_channels.vend_id,
                        SUM(vend_channels.qty * unit_costs.cost) AS total_stock_cost
                    FROM
                        vend_channels
                    INNER JOIN
                        unit_costs ON vend_channels.product_id = unit_costs.product_id
                    WHERE
                        unit_costs.is_current = true
                    -- Blind SKU: exclude per-mapping blended rows so a parent with
                    -- multiple current blended costs cannot multiply this sum.
                    AND unit_costs.product_mapping_id IS NULL
                    AND vend_channels.is_active = true
                    AND vend_channels.capacity > 0'.\App\Support\ProductAccess::channelSqlFilter().'
                    GROUP BY
                        vend_channels.vend_id
                ) AS vc_cost
            '), 'vc_cost.vend_id', '=', 'vends.id');
                })
                ->when($needsVcStock, function ($query) use ($request) {
                    // Replaced ROW_NUMBER() OVER (PARTITION BY product_id ORDER BY id DESC) with
                    // MAX(id) GROUP BY — reads entirely from the covering index on product_limits
                    // (date, product_id, id) without materialising all rows first.
                    $query->leftJoin(DB::raw('
                (
                    SELECT
                        vend_channels.vend_id,
                        SUM(
                            vend_channels.amount *
                            GREATEST(
                                CASE
                                    WHEN product_limits.id AND product_limits.qty < vend_channels.capacity THEN
                                        (product_limits.qty - vend_channels.qty)
                                    ELSE
                                        (vend_channels.capacity - vend_channels.qty)
                                END,
                                0
                            )
                        ) AS actual_stock_in_value,
                        SUM(
                            GREATEST(
                                CASE
                                    WHEN product_limits.id AND product_limits.qty < vend_channels.capacity THEN
                                        (product_limits.qty - vend_channels.qty)
                                    ELSE
                                        (vend_channels.capacity - vend_channels.qty)
                                END,
                                0
                            )
                        ) AS actual_stock_in_qty
                    FROM
                        vend_channels
                    INNER JOIN
                        products ON vend_channels.product_id = products.id
                    LEFT JOIN (
                            SELECT pl.product_id, pl.qty, pl.id
                            FROM product_limits AS pl
                            INNER JOIN (
                                SELECT product_id, MAX(id) AS max_id
                                FROM product_limits
                                WHERE `date` = "'.$request->productAvailableDate.'"
                                GROUP BY product_id
                            ) AS latest_pl ON pl.id = latest_pl.max_id
                        ) AS product_limits ON products.id = product_limits.product_id
                    WHERE
                        products.is_available = true
                    AND vend_channels.is_active = true
                    AND vend_channels.capacity > 0'.\App\Support\ProductAccess::channelSqlFilter().'
                    GROUP BY
                        vend_channels.vend_id
                ) AS vc_stock
            '), 'vc_stock.vend_id', '=', 'vends.id');
                })
                ->when($needsLastOpsJobs, function ($query) use ($sortCustomerIn) {
                    // Pre-fetched operator customer IDs are injected as a hard IN list so MySQL
                    // always drives into ops_job_items via idx_oji_cust_created (customer_id,
                    // created_at) using BKA — no join-order ambiguity, no full table scan.
                    $query->leftJoin(DB::raw("(
                SELECT oji.customer_id, oji.cash_amount, oji.acc_total_amount, oji.acc_total_count,
                    SUM(ojic.actual_qty * vc.amount) AS amount,
                    SUM(ojic.actual_qty) AS count
                FROM (
                    SELECT oji_inner.id, oji_inner.customer_id, oji_inner.cash_amount,
                           oji_inner.acc_total_amount, oji_inner.acc_total_count, oji_inner.ops_job_id,
                           ROW_NUMBER() OVER (PARTITION BY oji_inner.customer_id ORDER BY oji_inner.created_at DESC) AS rn
                    FROM ops_job_items oji_inner
                    WHERE oji_inner.customer_id IN ({$sortCustomerIn})
                    AND oji_inner.status >= 3 AND oji_inner.status <> 99
                ) oji
                INNER JOIN ops_job_item_channels ojic ON oji.id = ojic.ops_job_item_id
                INNER JOIN vend_channels vc ON ojic.vend_channel_id = vc.id
                INNER JOIN ops_jobs oj ON oji.ops_job_id = oj.id
                WHERE oji.rn = 1 AND oj.date < CURDATE() + INTERVAL 1 DAY
                GROUP BY oji.customer_id
            ) AS last_ops_jobs"), 'last_ops_jobs.customer_id', '=', 'customers.id');
                })
                ->when($needsLastSecondOpsJobs, function ($query) use ($sortCustomerIn) {
                    // Same IN-list approach as last_ops_jobs, rn = 2.
                    $query->leftJoin(DB::raw("(
                SELECT oji.customer_id, oji.cash_amount, oji.acc_total_amount, oji.acc_total_count,
                    SUM(ojic.actual_qty * vc.amount) AS amount,
                    SUM(ojic.actual_qty) AS count
                FROM (
                    SELECT oji_inner.id, oji_inner.customer_id, oji_inner.cash_amount,
                           oji_inner.acc_total_amount, oji_inner.acc_total_count, oji_inner.ops_job_id,
                           ROW_NUMBER() OVER (PARTITION BY oji_inner.customer_id ORDER BY oji_inner.created_at DESC) AS rn
                    FROM ops_job_items oji_inner
                    WHERE oji_inner.customer_id IN ({$sortCustomerIn})
                    AND oji_inner.status >= 3 AND oji_inner.status <> 99
                ) oji
                INNER JOIN ops_job_item_channels ojic ON oji.id = ojic.ops_job_item_id
                INNER JOIN vend_channels vc ON ojic.vend_channel_id = vc.id
                INNER JOIN ops_jobs oj ON oji.ops_job_id = oj.id
                WHERE oji.rn = 2 AND oj.date < CURDATE() + INTERVAL 1 DAY
                GROUP BY oji.customer_id
            ) AS last_second_ops_jobs"), 'last_second_ops_jobs.customer_id', '=', 'customers.id');
                })
                ->when($needsNextOpsJobs, function ($query) {
                    $query->leftJoin(DB::raw('
                (
                    SELECT oji.customer_id, oji.cash_amount,
                        SUM(ojic.picked_qty * vc.amount) AS amount,
                        SUM(ojic.picked_qty) AS count
                    FROM ops_job_items oji
                    INNER JOIN (
                        SELECT customer_id, MAX(created_at) AS min_created_at
                        FROM ops_job_items
                        WHERE status < 3
                        GROUP BY customer_id
                    ) next_job ON next_job.customer_id = oji.customer_id AND oji.created_at = next_job.min_created_at
                    INNER JOIN ops_job_item_channels ojic ON oji.id = ojic.ops_job_item_id
                    INNER JOIN vend_channels vc ON ojic.vend_channel_id = vc.id
                    INNER JOIN ops_jobs oj ON oji.ops_job_id = oj.id
                    WHERE oji.status < 3 AND oj.date >= CURDATE()
                    GROUP BY oji.customer_id
                    ) AS next_ops_jobs
            '), 'next_ops_jobs.customer_id', '=', 'customers.id');
                })
                ->when($needsLastThirtyDaysStockIn, function ($query) use ($sortCustomerIn) {
                    // Drive from ops_jobs (date filter via idx_oj_date first) then filter
                    // ops_job_items to the operator's customers via the pre-fetched IN list.
                    $query->leftJoin(
                        DB::raw("(
                SELECT SUM(ojic.actual_qty) AS qty,
                       SUM(ojic.actual_qty * vc.amount) AS amount,
                       COUNT(DISTINCT oji.id) AS jobs_done_count,
                       oji.customer_id
                FROM ops_jobs oj
                INNER JOIN ops_job_items oji ON oji.ops_job_id = oj.id
                    AND oji.customer_id IN ({$sortCustomerIn})
                    AND oji.status >= 3 AND oji.status <> 99
                INNER JOIN ops_job_item_channels ojic ON ojic.ops_job_item_id = oji.id
                INNER JOIN vend_channels vc ON ojic.vend_channel_id = vc.id
                WHERE oj.date BETWEEN CURDATE() - INTERVAL 29 DAY AND CURDATE()
                GROUP BY oji.customer_id
            ) AS last_thirty_days_stock_in"),
                        'last_thirty_days_stock_in.customer_id',
                        '=',
                        'customers.id'
                    );
                })
                ->when($needsAccumulatedVendingEarning, function ($query) {
                    // Lifetime-to-date Vending Earning per customer for sorting.
                    // Mirrors the post-query SUM(location_earning_cents) loop below
                    // (and CustomerController::attachAccumulatedVendingEarning) so
                    // the sort order matches the value rendered in the column.
                    // Hits the (customer_id, year_month) unique index on
                    // customer_period_summaries — cheap even at site scale.
                    $through = \Carbon\Carbon::now()->startOfMonth()->toDateString();
                    // Floor — sourced from CustomerController::summaryFloorDate()
                    // so this matches the Customer Summary page. Pre-floor rows
                    // are incomplete Excel backfill and excluded from the sum.
                    $floor = \App\Http\Controllers\CustomerController::summaryFloorDate();
                    $query->leftJoin(DB::raw("(
                SELECT customer_id, SUM(location_earning_cents) AS accumulate_vending_earning_cents
                FROM customer_period_summaries
                WHERE `year_month` >= '{$floor}' AND `year_month` <= '{$through}'
                GROUP BY customer_id
            ) AS accum_ve"), 'accum_ve.customer_id', '=', 'customers.id');
                })
                ->when($needsPwron, function ($query) use ($pwronDate1d, $pwronDate2d, $pwronDate3d) {
                    // Single conditional-aggregation subquery over vend_daily_stats —
                    // hits the (vend_id, date, metric) unique index once for all
                    // three dates instead of a separate join per column. Aliases
                    // match the field names used by the post-query enrichment
                    // loop and the resource, so the SELECT below + filterVendsDB
                    // ORDER BY work without any extra mapping.
                    $query->leftJoin(DB::raw("(
                SELECT vend_id,
                    SUM(CASE WHEN `date` = '{$pwronDate1d}' THEN count ELSE 0 END) AS pwron_1d_count,
                    SUM(CASE WHEN `date` = '{$pwronDate2d}' THEN count ELSE 0 END) AS pwron_2d_count,
                    SUM(CASE WHEN `date` = '{$pwronDate3d}' THEN count ELSE 0 END) AS pwron_3d_count
                FROM vend_daily_stats
                WHERE metric = 'pwron'
                AND `date` IN ('{$pwronDate1d}', '{$pwronDate2d}', '{$pwronDate3d}')
                GROUP BY vend_id
            ) AS vds_pwron"), 'vds_pwron.vend_id', '=', 'vends.id');
                })
                ->when($needsMqttOffline, function ($query) use ($pwronDate1d, $pwronDate2d, $pwronDate3d) {
                    // MAX(CASE … END) without ELSE keeps NULL for a day the machine
                    // did not report, so older builds sort as "no data", not as 0.
                    $query->leftJoin(DB::raw("(
                SELECT vend_id,
                    MAX(CASE WHEN `date` = '{$pwronDate1d}' THEN count END) AS mqtt_offline_1d_s,
                    MAX(CASE WHEN `date` = '{$pwronDate2d}' THEN count END) AS mqtt_offline_2d_s,
                    MAX(CASE WHEN `date` = '{$pwronDate3d}' THEN count END) AS mqtt_offline_3d_s
                FROM vend_daily_stats
                WHERE metric = 'mqtt_offline_s'
                AND `date` IN ('{$pwronDate1d}', '{$pwronDate2d}', '{$pwronDate3d}')
                GROUP BY vend_id
            ) AS vds_mqtt"), 'vds_mqtt.vend_id', '=', 'vends.id');
                })
                ->when($needsTradeQueue, function ($query) use ($pwronDate1d) {
                    $query->leftJoin(DB::raw("(
                SELECT vend_id, count AS trade_queue
                FROM vend_daily_stats
                WHERE metric = 'trade_queue' AND `date` = '{$pwronDate1d}'
            ) AS vds_tq"), 'vds_tq.vend_id', '=', 'vends.id');
                })
                ->when($needsRefund, function ($query) use ($pwronDate1d, $pwronDate2d, $pwronDate3d) {
                    // "# of Refund" — counted from refund_tickets (per submitted
                    // ticket, any status), bucketed by submission date in app TZ to
                    // line up with the PWRON day window above.
                    $query->leftJoin(DB::raw("(
                SELECT vend_id,
                    SUM(CASE WHEN DATE(created_at) = '{$pwronDate1d}' THEN 1 ELSE 0 END) AS refund_1d_count,
                    SUM(CASE WHEN DATE(created_at) = '{$pwronDate2d}' THEN 1 ELSE 0 END) AS refund_2d_count,
                    SUM(CASE WHEN DATE(created_at) = '{$pwronDate3d}' THEN 1 ELSE 0 END) AS refund_3d_count
                FROM refund_tickets
                WHERE vend_id IS NOT NULL
                AND created_at >= '{$pwronDate3d} 00:00:00'
                GROUP BY vend_id
            ) AS rt_counts"), 'rt_counts.vend_id', '=', 'vends.id');
                });
            $selectColumns = [
                'customers.id AS id',
                'vends.id AS vend_id',
                'vends.t1_lowest_48h',
                'vends.amount_average_day',
                'vends.code',
                'vends.code_prefix',
                // Machine's own free-text name (vends.name) — rendered as a
                // badge above the Site id on the Operation Dashboard. Column,
                // not a join: customerIndexBaseQuery() is join-sensitive.
                'vends.name AS vend_name',
                'vends.acb_vmc_pa_json',
                'vends.apk_ver_json',
                // See index() above: the freezer's version lives here only.
                // Columns, not a join - customerIndexBaseQuery is
                // join-sensitive.
                'vends.apk_version_code',
                'vends.apk_checked_in_at',
                'vends.balance_percent',
                'vends.serial_num',
                // `customers.id IS NULL` = unbound machine (RIGHT JOIN row, see
                // customerIndexBaseQuery): there is no site snapshot to fall
                // back to, so read the live machine columns.
                DB::raw("CASE WHEN customers.id IS NULL OR customers.is_active THEN vends.temp ELSE customers.snap_vend_status_json->>'$.t1' END AS temp"),
                'vends.temp_updated_at',
                'vends.coin_amount',
                'vends.firmware_ver',
                'vends.is_active AS vend_is_active',
                'vends.is_door_open',
                'vends.is_disposed',
                'vends.is_sold',
                'vends.is_mqtt',
                'vends.is_mqtt_active',
                'vends.is_online',
                'vends.is_sensor_normal',
                'vends.is_temp_active',
                'vends.is_temp_error',
                'vends.is_testing',
                DB::raw('DATE(customers.last_invoice_date) AS last_invoice_date'),
                DB::raw('DATE(customers.next_invoice_date) AS next_invoice_date'),
                'customers.next_invoice_driver_id',
                'vends.label_name',
                'vends.last_updated_at',
                'vends.mqtt_last_updated_at',
                // Internet link badge in the Machine Status column on
                // Vend/CustomerIndex (telco / Wi-Fi / LAN + signal bars),
                // promoted out of the VENDER packet by SyncVendParameter and
                // formatted by VendResource. Nullable: a machine on a pre-v302
                // APK (or a freezer before it reported) simply has no badge.
                'vends.internet_source',
                'vends.internet_provider',
                'vends.internet_signal',
                'vends.internet_signal_max',
                'vends.internet_network',
                'vends.internet_updated_at',
                'vends.out_of_stock_sku_percent',
                DB::raw('CASE WHEN customers.id IS NULL OR customers.is_active THEN vends.parameter_json ELSE customers.snap_parameter_json END AS parameter_json'),
                'vends.product_mapping_id',
                'vends.is_fan_enabled',
                'vends.vend_channel_totals_json',
                DB::raw('CASE WHEN customers.id IS NULL OR customers.is_active THEN vends.vend_channel_error_logs_json ELSE customers.snap_vend_channel_error_logs_json END AS vend_channel_error_logs_json'),
                'customers.totals_json AS vend_transaction_totals_json',
                'vends.vend_type_id',
                'vends.vend_channels_json',
                'vends.virtual_vend_records_thirty_days_amount_average',
                'customers.id AS customer_id',
                DB::raw("customers.account_manager_json->>'$.name' AS account_manager_name"),
                'customers.begin_date',
                'customers.cms_invoice_history',
                'customers.code AS customer_code',
                // Contract fields — required for Last 30d Vending Earning total
                // (Vending Earning = Gross Earning - Location Fees, where Location
                // Fees are derived from the customer's contract type/values).
                'customers.contract_commission_type',
                'customers.contract_commission_value',
                'customers.contract_commission_value2',
                'customers.contract_ps_term',
                // External Subsidize — drives the "Ext Subsidize" + "Net Loc Fee"
                // lines in the Contract Type column on Vend/CustomerIndex.
                'customers.is_external_subsidize',
                'customers.external_subsidize_amount',
                'customers.frequency_per_week_status',
                // `is_active` drives the row colouring in the Vue (grey when
                // off). A site owns it; an unbound machine has no site, so its
                // own flag stands in. customer_is_active stays the raw column.
                DB::raw(self::CUSTOMER_INDEX_IS_ACTIVE_SQL.' AS is_active'),
                'customers.is_active AS customer_is_active',
                'customers.location_type_id',
                'customers.name',
                'customers.name AS customer_name',
                'customers.operator_id',
                'customers.ops_note',
                // Audit pair powers the "edited by X at T" line under the Ops
                // Note textarea on Vend/CustomerIndex. Lives next to ops_note
                // for SELECT readability; see Customer Note for the matching
                // notes_updated_at / notes_updated_by setup.
                'customers.ops_note_updated_at',
                'customers.ops_note_updated_by',
                'customers.person_json',
                'customers.person_id AS person_id',
                'customers.preferred_visit_days_json',
                'customers.selling_price_type',
                'customers.termination_date',
                'customers.contract_until',
                'customers.contract_auto_renewal',
                // Notice Period — string column (e.g. "1 mth", "2 wks"). Shown
                // under Contract End Date on Vend/CustomerIndex's Lifetime Sales
                // cluster so the contract summary reads end-date + notice in one
                // glance, matching the Customer Summary layout.
                'customers.contract_notice_period',
                'customers.virtual_customer_prefix',
                'customers.virtual_customer_code',
                'customers.location_grading_placement',
                'customers.location_grading_access',
                'customers.location_grading_flexibility',
                // Customer Tag + Note column (mirrors Customer Summary).
                // Notes are stored on the customer record so they persist
                // across filter changes here just like they do on Summary.
                'customers.notes',
                'customers.notes_updated_at',
                'customers.notes_updated_by',
                // Site grouping — drives the "stuck together" cluster border on
                // the Operation Dashboard when the Grouped? filter is on.
                'customers.customer_group_id',
                'location_types.name AS location_type_name',
                'product_mappings.name AS product_mapping_name',
                'product_mappings.remarks AS product_mapping_remarks',
                'product_mappings.is_smart AS product_mapping_is_smart',
                'vends.machine_type',
                // Smart Chiller (CityBox) row: identity + their last-poll status. Plain
                // columns on the vends row — NOT a join (this query is join-sensitive).
                'vends.citybox_equipment_id',
                'vends.citybox_status_json',
                'vends.citybox_synced_at',
                'operators.code AS operator_code',
                'operators.name AS operator_name',
                'addresses.postcode AS postcode',
                'vend_configs.name AS vend_config_name',
                // Setting Chart version pair rendered on Vend/CustomerIndex:
                // vends.vend_vend_config_version is the version flashed onto
                // THIS machine ("Current Version" on Setting/Edit), while
                // vend_configs.version is the chart's own "Latest Version".
                // Both come off joins already in the query, so this costs no
                // extra round trip.
                'vends.vend_vend_config_version',
                'vend_configs.version AS vend_config_version',
                'vend_prefixes.name AS vend_prefix_name',
                'zones.name AS zone_name',
                // Card terminal (user-defined) — drives the "Card Terminal"
                // badge on the customer index page.
                'vends.card_terminal_id',
                'card_terminals.name AS card_terminal_name',
                // Last sale per payment rail: a rail fitted but silent for 48 h
                // draws a red frame on its badge (App\Support\PaymentRailIdle).
                'vends.lcd_monitor_id',
                'vends.last_vend_transaction_at',
                'vends.last_card_vend_transaction_at',
                'vends.last_cashless_vend_transaction_at',
                'vends.last_cash_vend_transaction_at',
                // The acquirer TID fitted NOW and whether it makes a failed
                // vend good by itself (card_terminal_units.is_will_auto_refund).
                // Correlated subqueries, NOT joins: this SELECT already spans a
                // dozen tables and the page is join-sensitive (see the SimCard
                // note below and CLAUDE.md). Two PK-ish lookups per RETURNED row.
                DB::raw('(SELECT b.terminal_id FROM card_terminal_bindings b
                    WHERE b.vend_id = vends.id
                      AND (b.from_at IS NULL OR b.from_at <= NOW())
                      AND (b.until_at IS NULL OR b.until_at > NOW())
                    ORDER BY b.from_at DESC, b.id DESC LIMIT 1) AS card_terminal_unit_id'),
                DB::raw('(SELECT u.is_will_auto_refund FROM card_terminal_bindings b
                    JOIN card_terminal_units u ON u.terminal_id = b.terminal_id
                    WHERE b.vend_id = vends.id
                      AND (b.from_at IS NULL OR b.from_at <= NOW())
                      AND (b.until_at IS NULL OR b.until_at > NOW())
                    ORDER BY b.from_at DESC, b.id DESC LIMIT 1) AS card_terminal_will_auto_refund'),
                // A bound remote card terminal's (T05) last answer from Payrallel: online / offline and when
                // (TerminalStatusLog, checked about every 30 s). One unique-key lookup on
                // remote_card_terminals per RETURNED row; never a join (see above).
                DB::raw(RemoteCardTerminal::dashboardStatusSql().' AS t05_status'),
                // SimCard package — drives the "SimCard Package" badge in the
                // Machine Status column.
                //
                // A correlated subquery, NOT the two leftJoins this started as.
                // This SELECT already spans twelve tables and the server runs
                // optimizer_search_depth 62, so adding simcards + telcos to the
                // join made the planner cost a 14-table permutation on every
                // request — for one label. Two PK lookups per RETURNED row is
                // strictly cheaper, and the badge is the only consumer (the
                // "SimCard Package" filter narrows via a subquery on
                // vends.simcard_id in HasFilter, not through this column).
                'vends.simcard_id',
                DB::raw('(SELECT t.name FROM simcards s
                    JOIN telcos t ON t.id = s.telco_id
                    WHERE s.id = vends.simcard_id) AS telco_name'),
                // telcos.color — the badge tint (Brian, 2026-09-09), so a
                // package is recognisable without reading the name. Same PK
                // lookup shape as telco_name above, deliberately not a join.
                DB::raw('(SELECT t.color FROM simcards s
                    JOIN telcos t ON t.id = s.telco_id
                    WHERE s.id = vends.simcard_id) AS telco_color'),
                // Remote modem — drives the "Remote Modem" badge (Machine
                // Status) and the "Modem" badge (Payment Device).
                //
                // Read straight off vends.modem_type_id / vends.modem_unit_id
                // instead of the `vend.modemType` / `vend.modemUnit` eager
                // loads these badges used to read. Those hang off
                // Customer::vend(), so an UNBOUND machine (customers.id NULL on
                // the RIGHT JOIN row — "Include unbound?") has no customer to
                // carry the relation and both badges rendered a false "N/A"
                // even though the machine has a modem and is online. The flat
                // columns are per-vend, so bound and unbound rows read the same
                // source — which is also what Vend/Index has always shown.
                //
                // Correlated subqueries, not joins: same reasoning as
                // telco_name above (see also the twelve-table SELECT note).
                // COALESCE to the name so a bound type with no alias still
                // renders (and colours the badge green) — same fallback the
                // Modem filter options use.
                DB::raw('(SELECT COALESCE(mt.alias, mt.name) FROM modem_types mt
                    WHERE mt.id = vends.modem_type_id) AS modem_type_alias'),
                DB::raw('(SELECT mu.is_online FROM modem_units mu
                    WHERE mu.id = vends.modem_unit_id) AS modem_unit_is_online'),
                DB::raw('(SELECT mu.last_updated_at FROM modem_units mu
                    WHERE mu.id = vends.modem_unit_id) AS modem_unit_last_updated_at'),
                // Smart-freezer health badges (Machine Status). Read off the freezer's own
                // status blob on the vends row — no join, and the CASE keeps the JSON parse to
                // freezer rows. The 15-min FREEZERSTATUS carries mains, lock link, cameras and
                // (APK 14+) the thermostat alarm bits; the daily self-check sits beside it.
                DB::raw("CASE WHEN vends.machine_type = 'smart_freezer' THEN JSON_OBJECT(
                    'status_at', JSON_UNQUOTE(JSON_EXTRACT(vends.freezer_status_json, '$.status_at')),
                    'power', JSON_UNQUOTE(JSON_EXTRACT(vends.freezer_status_json, '$.status.powerState')),
                    'lock_link', JSON_UNQUOTE(JSON_EXTRACT(vends.freezer_status_json, '$.status.locks[0].lockOnlineState')),
                    'cameras', JSON_EXTRACT(vends.freezer_status_json, '$.status.cameras'),
                    'alarms', JSON_EXTRACT(vends.freezer_status_json, '$.status.alarms'),
                    'selfcheck_passed', JSON_EXTRACT(vends.freezer_status_json, '$.selfcheck.passed'),
                    'selfcheck_errors', JSON_EXTRACT(vends.freezer_status_json, '$.selfcheck.errors'),
                    'selfcheck_at', JSON_UNQUOTE(JSON_EXTRACT(vends.freezer_status_json, '$.selfcheck_at'))
                ) END AS freezer_health"),
            ];

            if ($needsVc) {
                $selectColumns[] = 'vc.total_full_load_amount';
                $selectColumns[] = 'vc.total_stock_amount';
                $selectColumns[] = DB::raw('
                    (JSON_UNQUOTE(JSON_EXTRACT(customers.totals_json, "$.vend_records_thirty_days_amount_average")) *30 /100)/
                    (vc.total_full_load_amount / 100) AS thirty_days_over_full_load_ratio
                ');
            }

            if ($needsVcCost) {
                $selectColumns[] = 'vc_cost.total_stock_cost';
            }

            if ($needsVcStock) {
                $selectColumns[] = 'vc_stock.actual_stock_in_value';
                $selectColumns[] = 'vc_stock.actual_stock_in_qty';
            }

            if ($needsLastOpsJobs) {
                $selectColumns[] = 'last_ops_jobs.acc_total_amount AS last_ops_job_acc_total_amount';
                $selectColumns[] = 'last_ops_jobs.acc_total_count AS last_ops_job_acc_total_count';
                $selectColumns[] = 'last_ops_jobs.amount AS last_ops_job_amount';
                $selectColumns[] = 'last_ops_jobs.cash_amount AS last_ops_job_cash_amount';
                $selectColumns[] = 'last_ops_jobs.count AS last_ops_job_count';
            }

            if ($needsLastSecondOpsJobs) {
                $selectColumns[] = 'last_second_ops_jobs.acc_total_amount AS last_second_ops_job_acc_total_amount';
                $selectColumns[] = 'last_second_ops_jobs.acc_total_count AS last_second_ops_job_acc_total_count';
                $selectColumns[] = 'last_second_ops_jobs.amount AS last_second_ops_job_amount';
                $selectColumns[] = 'last_second_ops_jobs.cash_amount AS last_second_ops_job_cash_amount';
                $selectColumns[] = 'last_second_ops_jobs.count AS last_second_ops_job_count';
            }

            if ($needsNextOpsJobs) {
                $selectColumns[] = 'next_ops_jobs.amount AS next_ops_job_amount';
                $selectColumns[] = 'next_ops_jobs.cash_amount AS next_ops_job_cash_amount';
                $selectColumns[] = 'next_ops_jobs.count AS next_ops_job_count';
            }

            if ($needsLastThirtyDaysStockIn) {
                $selectColumns[] = 'last_thirty_days_stock_in.amount AS last_thirty_days_stock_in_amount';
                $selectColumns[] = 'last_thirty_days_stock_in.qty AS last_thirty_days_stock_in_qty';
                // # of Job Done L30d — count of completed ops_job_items for this
                // customer in the trailing 30 days. Shares the same subquery as the
                // stock-in sums so the sortable value matches the rendered count.
                $selectColumns[] = 'last_thirty_days_stock_in.jobs_done_count AS last_thirty_days_jobs_done_count';
                $selectColumns[] = DB::raw('
                    (last_thirty_days_stock_in.amount/100 - (JSON_UNQUOTE(JSON_EXTRACT(customers.totals_json, "$.thirty_days_amount"))/100)) AS thirty_days_stock_in_delta_amount
                ');
                $selectColumns[] = DB::raw('
                    ((last_thirty_days_stock_in.amount/100 - (JSON_UNQUOTE(JSON_EXTRACT(customers.totals_json, "$.thirty_days_amount"))/100)))/ (last_thirty_days_stock_in.amount/100) * 100  AS thirty_days_stock_in_delta_percent
                ');
            }

            if ($needsAccumulatedVendingEarning) {
                // Expose the joined subquery's SUM under the same name the
                // PHP post-loop writes back onto each row — filterVendsDB()
                // will ORDER BY this alias for the requested direction.
                $selectColumns[] = DB::raw('COALESCE(accum_ve.accumulate_vending_earning_cents, 0) AS accumulate_vending_earning_cents');
            }

            if ($needsPwron) {
                // Aliases match the post-query enrichment + VendResource fields.
                // COALESCE because vends with no pwron stats today/yesterday
                // should sort as 0, not NULL (matches the post-loop's ?? 0).
                // The PHP enrichment loop further down will overwrite these
                // SQL-derived values with the same numbers so the rendered
                // counts stay in sync — sort here is purely for ORDER BY.
                $selectColumns[] = DB::raw('COALESCE(vds_pwron.pwron_1d_count, 0) AS pwron_1d_count');
                $selectColumns[] = DB::raw('COALESCE(vds_pwron.pwron_2d_count, 0) AS pwron_2d_count');
                $selectColumns[] = DB::raw('COALESCE(vds_pwron.pwron_3d_count, 0) AS pwron_3d_count');
            }

            if ($needsMqttOffline) {
                // No COALESCE on purpose — see $needsMqttOffline above.
                $selectColumns[] = DB::raw('vds_mqtt.mqtt_offline_1d_s AS mqtt_offline_1d_s');
                $selectColumns[] = DB::raw('vds_mqtt.mqtt_offline_2d_s AS mqtt_offline_2d_s');
                $selectColumns[] = DB::raw('vds_mqtt.mqtt_offline_3d_s AS mqtt_offline_3d_s');
            }

            if ($needsTradeQueue) {
                $selectColumns[] = DB::raw('vds_tq.trade_queue AS trade_queue');
            }

            if ($needsRefund) {
                // Same pattern as the PWRON block above — see comment there.
                $selectColumns[] = DB::raw('COALESCE(rt_counts.refund_1d_count, 0) AS refund_1d_count');
                $selectColumns[] = DB::raw('COALESCE(rt_counts.refund_2d_count, 0) AS refund_2d_count');
                $selectColumns[] = DB::raw('COALESCE(rt_counts.refund_3d_count, 0) AS refund_3d_count');
            }

            if ($needsThirtyDaysVendingEarning) {
                // L30d Vending Earning = L30d Gross Earning - NET Location Fees,
                // where NET Location Fees = Location Fees - External Subsidize.
                // Location Fees vary by contract_commission_type — mirrors
                // CustomerSummaryAggregator::computeLocationFeeCents so the
                // sort order matches the value rendered in the cell. External
                // Subsidize is a flat monthly amount, treated the same way as
                // the flat monthly rental (added straight back, not prorated).
                //   F      → fee 0
                //   S      → fee = -value*100  (subsidy = income to operator)
                //   R / U  → fee = value*100   (flat rent / utility)
                //   R+U    → fee = value*100 + value2*100  (flat rent + utility)
                //   PS     → fee = (sales_incl_gst / (1+gst%)) * ps_term% * value%
                //   PS+U   → PS + value2*100
                //   PSORU  → MAX(PS, value2*100)
                // PS-family bails out to 0 when sales <= 0 (matches PHP).
                $selectColumns[] = DB::raw('(
                    CAST(JSON_UNQUOTE(JSON_EXTRACT(customers.totals_json, "$.thirty_days_gross_profit")) AS DECIMAL(20,4))
                    - (CASE customers.contract_commission_type
                        WHEN \'F\' THEN 0
                        WHEN \'S\' THEN -ROUND(COALESCE(customers.contract_commission_value, 0) * 100)
                        WHEN \'R\' THEN ROUND(COALESCE(customers.contract_commission_value, 0) * 100)
                        WHEN \'U\' THEN ROUND(COALESCE(customers.contract_commission_value, 0) * 100)
                        WHEN \'R+U\' THEN ROUND(COALESCE(customers.contract_commission_value, 0) * 100)
                            + ROUND(COALESCE(customers.contract_commission_value2, 0) * 100)
                        WHEN \'PS\' THEN
                            CASE WHEN CAST(JSON_UNQUOTE(JSON_EXTRACT(customers.totals_json, "$.thirty_days_amount")) AS DECIMAL(20,4)) <= 0 THEN 0
                            ELSE ROUND(
                                (CAST(JSON_UNQUOTE(JSON_EXTRACT(customers.totals_json, "$.thirty_days_amount")) AS DECIMAL(20,4)) / (1 + COALESCE(operators.gst_vat_rate, 0)/100))
                                * COALESCE(customers.contract_ps_term, 0)/100
                                * COALESCE(customers.contract_commission_value, 0)/100
                            ) END
                        WHEN \'PS+U\' THEN
                            CASE WHEN CAST(JSON_UNQUOTE(JSON_EXTRACT(customers.totals_json, "$.thirty_days_amount")) AS DECIMAL(20,4)) <= 0 THEN 0
                            ELSE ROUND(
                                (CAST(JSON_UNQUOTE(JSON_EXTRACT(customers.totals_json, "$.thirty_days_amount")) AS DECIMAL(20,4)) / (1 + COALESCE(operators.gst_vat_rate, 0)/100))
                                * COALESCE(customers.contract_ps_term, 0)/100
                                * COALESCE(customers.contract_commission_value, 0)/100
                            ) END
                            + ROUND(COALESCE(customers.contract_commission_value2, 0) * 100)
                        WHEN \'PSORU\' THEN GREATEST(
                            CASE WHEN CAST(JSON_UNQUOTE(JSON_EXTRACT(customers.totals_json, "$.thirty_days_amount")) AS DECIMAL(20,4)) <= 0 THEN 0
                            ELSE ROUND(
                                (CAST(JSON_UNQUOTE(JSON_EXTRACT(customers.totals_json, "$.thirty_days_amount")) AS DECIMAL(20,4)) / (1 + COALESCE(operators.gst_vat_rate, 0)/100))
                                * COALESCE(customers.contract_ps_term, 0)/100
                                * COALESCE(customers.contract_commission_value, 0)/100
                            ) END,
                            ROUND(COALESCE(customers.contract_commission_value2, 0) * 100)
                        )
                        ELSE 0
                    END)
                    + (CASE WHEN customers.is_external_subsidize = 1
                            THEN ROUND(COALESCE(customers.external_subsidize_amount, 0) * 100)
                            ELSE 0 END)
                ) AS thirty_days_vending_earning_cents');
            }

            if ($needsExternalSubsidize || $needsNetLocFee) {
                // External Subsidize in cents — gated by the is_external_subsidize
                // toggle; external_subsidize_amount is stored in dollars.
                $extSubCaseSql = '(CASE WHEN customers.is_external_subsidize = 1
                        THEN ROUND(COALESCE(customers.external_subsidize_amount, 0) * 100)
                        ELSE 0 END)';

                if ($needsExternalSubsidize) {
                    $selectColumns[] = DB::raw($extSubCaseSql.' AS external_subsidize');
                }

                if ($needsNetLocFee) {
                    // Location Fees CASE — mirrors the block embedded in
                    // thirty_days_vending_earning_cents above (which mirrors
                    // CustomerSummaryAggregator::computeLocationFeeCents), so the
                    // sort order matches the value rendered in the cell:
                    //   F → 0; S → -value*100; R/U → value*100; R+U → value*100 + value2*100;
                    //   PS → de-grossed sales * ps_term% * value%; PS+U → PS + value2*100;
                    //   PSORU → MAX(PS, value2*100). PS-family bails to 0 when sales <= 0.
                    $locationFeeCaseSql = '(CASE customers.contract_commission_type
                            WHEN \'F\' THEN 0
                            WHEN \'S\' THEN -ROUND(COALESCE(customers.contract_commission_value, 0) * 100)
                            WHEN \'R\' THEN ROUND(COALESCE(customers.contract_commission_value, 0) * 100)
                            WHEN \'U\' THEN ROUND(COALESCE(customers.contract_commission_value, 0) * 100)
                            WHEN \'R+U\' THEN ROUND(COALESCE(customers.contract_commission_value, 0) * 100)
                                + ROUND(COALESCE(customers.contract_commission_value2, 0) * 100)
                            WHEN \'PS\' THEN
                                CASE WHEN CAST(JSON_UNQUOTE(JSON_EXTRACT(customers.totals_json, "$.thirty_days_amount")) AS DECIMAL(20,4)) <= 0 THEN 0
                                ELSE ROUND(
                                    (CAST(JSON_UNQUOTE(JSON_EXTRACT(customers.totals_json, "$.thirty_days_amount")) AS DECIMAL(20,4)) / (1 + COALESCE(operators.gst_vat_rate, 0)/100))
                                    * COALESCE(customers.contract_ps_term, 0)/100
                                    * COALESCE(customers.contract_commission_value, 0)/100
                                ) END
                            WHEN \'PS+U\' THEN
                                CASE WHEN CAST(JSON_UNQUOTE(JSON_EXTRACT(customers.totals_json, "$.thirty_days_amount")) AS DECIMAL(20,4)) <= 0 THEN 0
                                ELSE ROUND(
                                    (CAST(JSON_UNQUOTE(JSON_EXTRACT(customers.totals_json, "$.thirty_days_amount")) AS DECIMAL(20,4)) / (1 + COALESCE(operators.gst_vat_rate, 0)/100))
                                    * COALESCE(customers.contract_ps_term, 0)/100
                                    * COALESCE(customers.contract_commission_value, 0)/100
                                ) END
                                + ROUND(COALESCE(customers.contract_commission_value2, 0) * 100)
                            WHEN \'PSORU\' THEN GREATEST(
                                CASE WHEN CAST(JSON_UNQUOTE(JSON_EXTRACT(customers.totals_json, "$.thirty_days_amount")) AS DECIMAL(20,4)) <= 0 THEN 0
                                ELSE ROUND(
                                    (CAST(JSON_UNQUOTE(JSON_EXTRACT(customers.totals_json, "$.thirty_days_amount")) AS DECIMAL(20,4)) / (1 + COALESCE(operators.gst_vat_rate, 0)/100))
                                    * COALESCE(customers.contract_ps_term, 0)/100
                                    * COALESCE(customers.contract_commission_value, 0)/100
                                ) END,
                                ROUND(COALESCE(customers.contract_commission_value2, 0) * 100)
                            )
                            ELSE 0
                        END)';
                    $selectColumns[] = DB::raw('('.$locationFeeCaseSql.' - '.$extSubCaseSql.') AS net_loc_fee');
                }
            }

            $vends->select($selectColumns);

            $page = Paginator::resolveCurrentPage() ?: 1;
            $perPage = $request->numberPerPage === 'All' ? 10000 : ($request->numberPerPage ?: 50);

            if ($groupOn) {
                // ── Cluster-aware ordering (Grouped? toggle) ─────────────────
                // Rows arrive globally sorted by the user's chosen metric. We
                // pull each co-located cluster's members up so they sit
                // contiguously at the slot of the cluster's best-ranked member,
                // leaving ungrouped rows in their sorted position. The full
                // matched set is materialised once (a cluster's members can span
                // page boundaries, so global order must be known) and those same
                // row objects are reused for the page — no second heavy query.
                $allRows = $vends->get();
                if ($scopedSalesSortKey !== null) {
                    $allRows = $this->sortByScopedSales($allRows, $scopedSalesSortKey, $sortAscending);
                }

                $groupRows = [];
                foreach ($allRows as $r) {
                    if ($r->customer_group_id !== null) {
                        $groupRows[$r->customer_group_id][] = $r;
                    }
                }

                $orderedRows = [];
                $placed = [];
                foreach ($allRows as $r) {
                    $gid = $r->customer_group_id;
                    if ($gid === null) {
                        $orderedRows[] = $r;                 // ungrouped: keep sorted slot
                    } elseif (! isset($placed[$gid])) {
                        $placed[$gid] = true;                // place whole cluster at its best member
                        foreach ($groupRows[$gid] as $gr) {
                            $orderedRows[] = $gr;
                        }
                    }
                    // grouped + already placed → skip (member inserted with its cluster)
                }

                $total = count($orderedRows);
                $items = collect(array_slice($orderedRows, ($page - 1) * $perPage, $perPage))->values();
            } elseif ($scopedSalesSortKey !== null) {
                // Rank the whole matched set by the viewer's own sales (a page
                // break must not reset the order), then load only this page's
                // rows. The id pass is light: two columns, ordered by id only so
                // equal figures (every 0-sales machine) tie-break the same way on
                // every page request - an unordered read may not, and a row
                // would then repeat on one page and vanish from the next.
                $ranked = $this->sortByScopedSales(
                    (clone $vends)->reorder()->select(['customers.id', 'vends.id AS vend_id'])
                        ->orderBy('customers.id')->orderBy('vends.id')->get(),
                    $scopedSalesSortKey,
                    $sortAscending
                );
                $slice = $ranked->slice(($page - 1) * $perPage, $perPage)->values();
                $position = $slice->map(fn ($r) => $this->scopedSalesRowKey($r))->flip();
                $items = $slice->isEmpty()
                    ? collect()
                    : $vends->where(function ($q) use ($slice) {
                        $q->whereIn('customers.id', $slice->pluck('id')->filter()->values()->all() ?: [-1])
                            ->orWhereIn('vends.id', $slice->pluck('vend_id')->filter()->values()->all() ?: [-1]);
                    })->get()
                        ->filter(fn ($r) => $position->has($this->scopedSalesRowKey($r)))
                        ->sortBy(fn ($r) => $position[$this->scopedSalesRowKey($r)])
                        ->values();
            } else {
                $items = $vends->forPage($page, $perPage)->get();
            }

            $vends = new LengthAwarePaginator($items, $total, $perPage, $page, [
                'path' => Paginator::resolveCurrentPath(),
                'query' => $request->query(),
            ]);

            // "VM Binding History" column (now / was) — one cheap indexed
            // query over the page's customer ids. Attached OUTSIDE the
            // deferred-aggregates branch below so both the fast (deferred)
            // and the full render carry it.
            $this->attachVmBindingHistory($vends->getCollection());
            $this->attachLatestScreenshot($vends->getCollection());
            $this->attachCampaignSales($vends->getCollection());
            $this->attachGrabStores($vends->getCollection());

            // "Access Product(s)": blank the whole-machine money NOW, before
            // anything reads it. $totals, the per-row location-fee loop and
            // loadAggregates' derived-fields loop all consume
            // vend_transaction_totals_json further down; nulling it only at the
            // end of the method (as the render-time backstop below does) leaves
            // every one of those derived scalars carrying the real figure.
            $this->stripWholeMachineMoney($vends->getCollection());

            if ($deferAggregates) {
                // ── DEFERRED PATH ────────────────────────────────────────────
                // Skip every heavy aggregate. Seed safe numeric defaults on each
                // row so VendResource's formatters (toLocaleString etc.) never
                // receive null, then hand the frontend cheap "Sales" totals only.
                // The PWRON / No-Found counts are intentionally left UNSET (null)
                // so their trend blocks stay hidden until the real values arrive.
                foreach ($vends->items() as $vend) {
                    foreach ([
                        'total_stock_amount', 'total_full_load_amount', 'total_stock_cost',
                        'actual_stock_in_value', 'actual_stock_in_qty', 'thirty_days_over_full_load_ratio',
                        'last_thirty_days_stock_in_amount', 'last_thirty_days_stock_in_qty', 'last_thirty_days_jobs_done_count',
                        'thirty_days_stock_in_delta_amount', 'thirty_days_stock_in_delta_percent',
                        'last_ops_job_acc_total_amount', 'last_ops_job_acc_total_count', 'last_ops_job_amount', 'last_ops_job_cash_amount', 'last_ops_job_count',
                        'last_second_ops_job_acc_total_amount', 'last_second_ops_job_acc_total_count', 'last_second_ops_job_amount', 'last_second_ops_job_cash_amount', 'last_second_ops_job_count',
                        'next_ops_job_amount', 'next_ops_job_cash_amount', 'next_ops_job_count',
                        'location_fees_cents', 'thirty_days_vending_earning_cents', 'accumulate_vending_earning_cents',
                    ] as $field) {
                        $vend->{$field} = 0;
                    }
                }

                // Cheap card totals available without any aggregate query — the
                // sales figures come straight from the stored totals JSON already
                // selected onto each row. The rest are filled by Phase 2.
                $totals = [
                    'mapApiKey' => $mapApiKey,
                    'thirtyDays' => collect($vends->items())->sum(fn ($v) => $v->vend_transaction_totals_json ? ($v->vend_transaction_totals_json['thirty_days_amount'] ?? 0) : 0) / 100,
                    'thirthyDaysAvg' => collect($vends->items())->sum(fn ($v) => $v->vend_transaction_totals_json ? ($v->vend_transaction_totals_json['vend_records_thirty_days_amount_average'] ?? 0) : 0) / 100,
                    'thirthyDaysStockIn' => 0,
                    'thirtyDaysGrossEarning' => collect($vends->items())->sum(fn ($v) => $v->vend_transaction_totals_json ? ($v->vend_transaction_totals_json['thirty_days_gross_profit'] ?? 0) : 0) / 100,
                    'thirtyDaysVendingEarning' => 0,
                    'thirtyDaysLocationFees' => 0,
                    'thirtyDaysJobsDone' => 0,
                    // Frontend signal: tells CustomerIndex.vue to fetch the heavy
                    // columns via customerIndexAggregates() and merge them in.
                    'deferred' => true,
                ];
            } else {
                if (! $needsVc || ! $needsVcCost || ! $needsVcStock || ! $needsLastOpsJobs || ! $needsLastSecondOpsJobs || ! $needsNextOpsJobs || ! $needsLastThirtyDaysStockIn) {
                    $types = [];
                    if (! $needsVc) {
                        $types[] = 'vc';
                    }
                    if (! $needsVcCost) {
                        $types[] = 'vc_cost';
                    }
                    if (! $needsVcStock) {
                        $types[] = 'vc_stock';
                    }
                    if (! $needsLastOpsJobs) {
                        $types[] = 'last_ops_jobs';
                    }
                    if (! $needsLastSecondOpsJobs) {
                        $types[] = 'last_second_ops_jobs';
                    }
                    if (! $needsNextOpsJobs) {
                        $types[] = 'next_ops_jobs';
                    }
                    if (! $needsLastThirtyDaysStockIn) {
                        $types[] = 'last_thirty_days_stock_in';
                    }

                    $this->loadAggregates($vends->getCollection(), $types);
                }

                // Per-vend Location Fees + L30d Vending Earning.
                // Reuses CustomerSummaryAggregator::computeLocationFeeCents so the
                // math matches the Customer Summary page and the totals row above.
                // Pure in-PHP O(per_page) loop — no extra SQL.
                //
                // PS-family math also needs the operator GST rate to de-gross the
                // INCL-GST sales basis before applying PS Term (mirrors the
                // Performance Report Preview popup). Pre-loaded once as a small
                // {operator_id => gst_vat_rate%} lookup so the closures below
                // can resolve it in O(1) without N+1 queries.
                $vendOperatorGstRates = DB::table('operators')
                    ->pluck('gst_vat_rate', 'id')
                    ->map(fn ($v) => (float) $v)
                    ->all();
                foreach ($vends->items() as $vend) {
                    $totalsJson = $vend->vend_transaction_totals_json;
                    if (! $totalsJson) {
                        $vend->location_fees_cents = null;
                        $vend->thirty_days_vending_earning_cents = null;

                        continue;
                    }
                    $salesCents = (int) ($totalsJson['thirty_days_amount'] ?? 0);
                    $grossEarningCents = (int) ($totalsJson['thirty_days_gross_profit'] ?? 0);
                    $gstRatePct = (float) ($vendOperatorGstRates[$vend->operator_id] ?? 0);
                    $locationFeeCents = CustomerSummaryAggregator::computeLocationFeeCents(
                        $vend->contract_commission_type,
                        $vend->contract_commission_value !== null ? (float) $vend->contract_commission_value : null,
                        $vend->contract_commission_value2 !== null ? (float) $vend->contract_commission_value2 : null,
                        $vend->contract_ps_term !== null ? (float) $vend->contract_ps_term : null,
                        $salesCents,
                        $grossEarningCents,
                        $gstRatePct
                    );
                    // External Subsidize (flat monthly amount, cents) reduces the
                    // operator's effective location cost, so Vend Earning is NET of
                    // it: Vend Earning = Gross − (Location Fees − External Subsidize).
                    $extSubCents = ($vend->is_external_subsidize && $vend->external_subsidize_amount !== null)
                        ? (int) round(((float) $vend->external_subsidize_amount) * 100)
                        : 0;
                    $vend->location_fees_cents = $locationFeeCents;
                    $vend->thirty_days_vending_earning_cents = $grossEarningCents - ($locationFeeCents - $extSubCents);
                }

                // Accumulated (lifetime-to-date) Vending Earning per customer.
                // EFFECTIVE sum of vend earning from customer_period_summaries up to
                // and including the current month: locked months (and segment rows)
                // keep their frozen stored location_earning_cents; UNLOCKED whole-
                // month rows are re-derived LIVE from the customer's current
                // contract. This mirrors CustomerController::attachAccumulatedVendingEarning
                // EXACTLY, so the Ops Dashboard matches the Customer Summary page the
                // moment a contract is edited — a plain SUM(location_earning_cents)
                // lagged behind until the unlocked months were re-snapshotted.
                $customerIds = collect($vends->items())
                    ->pluck('customer_id')
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();
                if (! empty($customerIds)) {
                    $through = Carbon::now()->startOfMonth()->toDateString();
                    // Floor — sourced from CustomerController::summaryFloorDate()
                    // so the displayed Accumulated VendEarning matches the Customer
                    // Summary page (and the sort subquery above).
                    $floor = \App\Http\Controllers\CustomerController::summaryFloorDate();

                    // Every monthly row for these customers up to the current month.
                    $monthlyRows = DB::table('customer_period_summaries')
                        ->select('customer_id', 'contract_log_id', 'locked_at', 'location_earning_cents', 'sales_cents', 'gross_earning_cents')
                        ->whereIn('customer_id', $customerIds)
                        ->where('year_month', '>=', $floor)
                        ->where('year_month', '<=', $through)
                        ->get();

                    // Per-customer current contract + operator GST — used to
                    // re-derive the LIVE vend earning for unlocked whole-month rows.
                    $contractMap = DB::table('customers')
                        ->leftJoin('operators', 'operators.id', '=', 'customers.operator_id')
                        ->whereIn('customers.id', $customerIds)
                        ->select(
                            'customers.id',
                            'customers.contract_commission_type',
                            'customers.contract_commission_value',
                            'customers.contract_commission_value2',
                            'customers.contract_ps_term',
                            'customers.is_external_subsidize',
                            'customers.external_subsidize_amount',
                            'operators.gst_vat_rate'
                        )
                        ->get()
                        ->keyBy('id');

                    $accumSums = [];
                    foreach ($monthlyRows as $r) {
                        $cid = $r->customer_id;
                        $effectiveEarning = (int) $r->location_earning_cents; // locked / segment / fallback
                        // Segment rows (contract_log_id set) keep their stored
                        // per-segment earning; only unlocked WHOLE-month rows
                        // re-derive live from the customer's current contract.
                        if ($r->locked_at === null && $r->contract_log_id === null) {
                            $c = $contractMap->get($cid);
                            if ($c) {
                                $gstRatePct = (float) ($c->gst_vat_rate ?? 0);
                                $liveLocFeeCents = \App\Services\CustomerSummaryAggregator::computeLocationFeeCents(
                                    $c->contract_commission_type,
                                    $c->contract_commission_value !== null ? (float) $c->contract_commission_value : null,
                                    $c->contract_commission_value2 !== null ? (float) $c->contract_commission_value2 : null,
                                    $c->contract_ps_term !== null ? (float) $c->contract_ps_term : null,
                                    (int) $r->sales_cents,
                                    (int) $r->gross_earning_cents,
                                    $gstRatePct
                                );
                                $liveExtCents = ($c->is_external_subsidize && $c->external_subsidize_amount !== null)
                                    ? (int) round(((float) $c->external_subsidize_amount) * 100)
                                    : 0;
                                $effectiveEarning = (int) $r->gross_earning_cents - ($liveLocFeeCents - $liveExtCents);
                            }
                        }
                        $accumSums[$cid] = ($accumSums[$cid] ?? 0) + $effectiveEarning;
                    }

                    foreach ($vends->items() as $vend) {
                        $vend->accumulate_vending_earning_cents = (int) ($accumSums[$vend->customer_id] ?? 0);
                    }
                } else {
                    foreach ($vends->items() as $vend) {
                        $vend->accumulate_vending_earning_cents = 0;
                    }
                }

                // PWRON 1d / 2d / 3d + No-Found-in-Txn 1d / 2d / 3d counts per vend —
                // drives the two stacked blocks at the bottom of the Error column on
                // Vend/CustomerIndex.
                //
                // 1d = today, 2d = yesterday, 3d = day before yesterday (3d is the
                // baseline; 1d/2d are colored relative to the next-longer window —
                // see CustomerIndex.vue). Date strings are taken in the app
                // timezone, which matches how IncrementVendDailyStat buckets writes
                // (see VendDataService::processVendData PWRON branch — also uses
                // Carbon::now()->toDateString()), so 1d-aligned data lines up.
                //
                // Single batched query against vend_daily_stats keyed on
                // (vend_id, date, metric) — hits the unique index. We pull BOTH
                // metrics in one round-trip and bucket by metric in PHP, instead
                // of issuing two separate queries.
                $vendIds = collect($vends->items())
                    ->pluck('vend_id')
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();
                // $pwronDate1d/2d/3d are computed earlier in this method so the
                // sort-leftJoin and this enrichment share the exact same dates.
                $pwronByVend = [];
                $linkByVend = [];
                $linkAtByVend = [];
                if (! empty($vendIds)) {
                    $statsRows = DB::table('vend_daily_stats')
                        ->whereIn('vend_id', $vendIds)
                        ->whereIn('metric', array_merge(['pwron'], self::LINK_HEALTH_METRICS, self::TRADE_QUEUE_METRICS))
                        ->whereIn('date', [$pwronDate1d, $pwronDate2d, $pwronDate3d])
                        ->get(['vend_id', 'date', 'metric', 'count', 'updated_at']);
                    foreach ($statsRows as $row) {
                        $vid = (int) $row->vend_id;
                        // DB date may come back as 'Y-m-d' or 'Y-m-d 00:00:00'
                        // depending on driver — normalize to a 'Y-m-d' key.
                        $dateKey = substr((string) $row->date, 0, 10);
                        if ($row->metric === 'pwron') {
                            $pwronByVend[$vid][$dateKey] = (int) $row->count;
                        } else {
                            $linkByVend[$vid][$row->metric][$dateKey] = (int) $row->count;
                            $linkAtByVend[$vid][$row->metric][$dateKey] = (string) $row->updated_at;
                        }
                    }
                }
                // "# of Refund" 1d/2d/3d — RF tickets submitted per machine per day
                // (any status: a rejected claim still tells ops the machine drew a
                // complaint). Same 3-date window; bucketed in PHP like the stats above.
                $refundByVend = [];
                if (! empty($vendIds)) {
                    DB::table('refund_tickets')
                        ->whereIn('vend_id', $vendIds)
                        ->where('created_at', '>=', $pwronDate3d.' 00:00:00')
                        ->get(['vend_id', 'created_at'])
                        ->each(function ($row) use (&$refundByVend) {
                            $dateKey = substr((string) $row->created_at, 0, 10);
                            $vid = (int) $row->vend_id;
                            $refundByVend[$vid][$dateKey] = ($refundByVend[$vid][$dateKey] ?? 0) + 1;
                        });
                }
                foreach ($vends->items() as $vend) {
                    $vid = (int) ($vend->vend_id ?? 0);
                    $vend->pwron_1d_count = (int) ($pwronByVend[$vid][$pwronDate1d] ?? 0);
                    $vend->pwron_2d_count = (int) ($pwronByVend[$vid][$pwronDate2d] ?? 0);
                    $vend->pwron_3d_count = (int) ($pwronByVend[$vid][$pwronDate3d] ?? 0);
                    $vend->refund_1d_count = (int) ($refundByVend[$vid][$pwronDate1d] ?? 0);
                    $vend->refund_2d_count = (int) ($refundByVend[$vid][$pwronDate2d] ?? 0);
                    $vend->refund_3d_count = (int) ($refundByVend[$vid][$pwronDate3d] ?? 0);
                    foreach (self::linkHealthFields($linkByVend[$vid] ?? [], $pwronDate1d, $pwronDate2d, $pwronDate3d) as $field => $value) {
                        $vend->{$field} = $value;
                    }
                    foreach (self::tradeQueueFields($linkByVend[$vid] ?? [], $linkAtByVend[$vid] ?? [], $pwronDate1d) as $field => $value) {
                        $vend->{$field} = $value;
                    }
                }

                // Second pass: loadAggregates() and the accumulate-earning loop
                // above stamp ops-job / stock-in / settlement money straight from
                // raw SQL that never touched the blob, so the first pass could not
                // have caught them. Must run BEFORE $totals sums them up.
                $this->stripWholeMachineMoney($vends->getCollection());

                $totals = [
                    'mapApiKey' => $mapApiKey,
                    'thirtyDays' => collect($vends->items())
                        ->sum(function ($vend) {
                            return $vend->vend_transaction_totals_json ? $vend->vend_transaction_totals_json['thirty_days_amount'] : 0;
                        }) / 100,
                    'thirthyDaysAvg' => collect($vends->items())
                        ->sum(function ($vend) {
                            return $vend->vend_transaction_totals_json ? $vend->vend_transaction_totals_json['vend_records_thirty_days_amount_average'] : 0;
                        }) / 100,
                    'thirthyDaysStockIn' => collect($vends->items())
                        ->sum(function ($vend) {
                            return $vend->last_thirty_days_stock_in_amount ? $vend->last_thirty_days_stock_in_amount : 0;
                        }) / 100,
                    // Last 30d Gross Earning (excl GST) — sum of per-customer
                    // thirty_days_gross_profit (mirrors Customer Summary's
                    // `gross_earning_cents`, which is also revenue - unit_cost).
                    'thirtyDaysGrossEarning' => collect($vends->items())
                        ->sum(function ($vend) {
                            return $vend->vend_transaction_totals_json
                                ? ($vend->vend_transaction_totals_json['thirty_days_gross_profit'] ?? 0)
                                : 0;
                        }) / 100,
                    // Last 30d Vending Earning — Gross Earning - Location Fees per
                    // customer, then summed. Reuses the same Location Fee formula
                    // the Customer Summary page uses (CustomerSummaryAggregator).
                    'thirtyDaysVendingEarning' => collect($vends->items())
                        ->sum(function ($vend) use ($vendOperatorGstRates) {
                            $totalsJson = $vend->vend_transaction_totals_json;
                            if (! $totalsJson) {
                                return 0;
                            }
                            // Use thirty_days_amount (INCL-GST, sums vend_records.total_amount),
                            // NOT thirty_days_revenue (excl-GST). This matches the Customer
                            // Summary page's sales_cents which now sources from
                            // gp_metrics.amount_cents (also incl-GST), so the PS-family
                            // location fee math agrees on both screens.
                            // gross_earning_cents stays excl-GST because gross_profit is
                            // revenue − unit_cost by definition (the column label even
                            // says "Gross Earning (excl GST)"); only the sales basis
                            // for the fee formula needs to be incl-GST.
                            $salesCents = (int) ($totalsJson['thirty_days_amount'] ?? 0);
                            $grossEarningCents = (int) ($totalsJson['thirty_days_gross_profit'] ?? 0);
                            $gstRatePct = (float) ($vendOperatorGstRates[$vend->operator_id] ?? 0);
                            $locationFeeCents = CustomerSummaryAggregator::computeLocationFeeCents(
                                $vend->contract_commission_type,
                                $vend->contract_commission_value !== null ? (float) $vend->contract_commission_value : null,
                                $vend->contract_commission_value2 !== null ? (float) $vend->contract_commission_value2 : null,
                                $vend->contract_ps_term !== null ? (float) $vend->contract_ps_term : null,
                                $salesCents,
                                $grossEarningCents,
                                $gstRatePct
                            );
                            // NET of External Subsidize (flat monthly amount), same
                            // as the per-row L30d Vend Earning above.
                            $extSubCents = ($vend->is_external_subsidize && $vend->external_subsidize_amount !== null)
                                ? (int) round(((float) $vend->external_subsidize_amount) * 100)
                                : 0;

                            return $grossEarningCents - ($locationFeeCents - $extSubCents);
                        }) / 100,
                    // Last 30d Location Fees (LocEarning) — sum of per-customer
                    // location_fees_cents already computed in the per-vend loop
                    // above. Mirrors the Customer/Site Summary "Total Location
                    // Fees" card (gross location fee, before External Subsidize).
                    'thirtyDaysLocationFees' => collect($vends->items())
                        ->sum(function ($vend) {
                            return $vend->location_fees_cents ?? 0;
                        }) / 100,
                    // Last 30d # of Job Done — sum of completed ops_job_items per
                    // customer (last_thirty_days_jobs_done_count), attached for
                    // every row via the stock-in join/loadAggregates path. Integer
                    // count, not currency.
                    'thirtyDaysJobsDone' => collect($vends->items())
                        ->sum(function ($vend) {
                            return (int) ($vend->last_thirty_days_jobs_done_count ?? 0);
                        }),
                ];
            } // end else (non-deferred enrichment)
        } else {
            $vends = new LengthAwarePaginator([], 0, $perPage, 1, [
                'path' => Paginator::resolveCurrentPath(),
                'pageName' => 'page',
            ]);

            $totals = [
                'mapApiKey' => $mapApiKey,
                'thirtyDays' => 0,
                'thirthyDaysAvg' => 0,
                'thirthyDaysStockIn' => 0,
                'thirtyDaysGrossEarning' => 0,
                'thirtyDaysVendingEarning' => 0,
                'thirtyDaysLocationFees' => 0,
                'thirtyDaysJobsDone' => 0,
            ];

            // Initial page load (no Search yet): compute the two aggregate
            // cards over the FULL filtered result set via a slim query —
            // the heavy table itself still only loads on Search.
            //
            // Mirror the Search form's untouched Machine Status default
            // ('Active' — CustomerIndex.vue statusOptions[2]) so the
            // pre-Search cards equal what the first Search returns. Skipped
            // for codes/channel_codes deep-links: the frontend resets Status
            // to All for those and auto-triggers a Search immediately.
            // Dashboard (Lite) doesn't render the cards, so skip the whole
            // all-rows aggregate query (and the status default it needs).
            if (! $lite) {
                if (! $request->filled('status') && ! $request->filled('codes') && ! $request->filled('channel_codes')) {
                    $request->merge(['status' => 'active']);
                }
                $initialStats = $this->computeCustomerIndexCardStats($request);
            }
        }

        // Cache static dropdown options — same pattern as transactionIndex (line ~2034).
        // These rarely change; cache for 24h. Products and drivers get shorter TTLs.
        $ttl = 86400; // 24 h — truly static lookups
        $driverTtl = 1800;  // 30 min — users can be added/modified
        $productTtl = 300;   // 5 min  — is_available toggles more often

        $deliveryPlatformOptions = Cache::remember('delivery_platform_options', $ttl, fn () => DeliveryPlatformResource::collection(DeliveryPlatform::orderBy('name')->get())->resolve()
        );

        $locationTypeOptions = Cache::remember('location_type_options', $ttl, fn () => LocationTypeResource::collection(LocationType::orderBy('sequence')->get())->resolve()
        );

        $operatorOptions = Cache::remember('operator_options_'.auth()->user()->operator_id, $ttl, fn () => OperatorResource::collection(Operator::orderBy('name')->get())->resolve()
        );

        $vendChannelErrors = Cache::remember('vend_channel_errors', $ttl, fn () => VendChannelErrorResource::collection(VendChannelError::orderBy('code')->get())->resolve()
        );

        $vendConfigOptions = Cache::remember('vend_config_options', $ttl, fn () => VendConfigResource::collection(VendConfig::orderBy('name')->get())->resolve()
        );

        $vendContractOptions = Cache::remember('vend_contract_options', $ttl, fn () => VendContractResource::collection(VendContract::orderBy('name')->get())->resolve()
        );

        $vendModelOptions = Cache::remember('vend_model_options', $ttl, fn () => VendModelResource::collection(VendModel::orderBy('name')->get())->resolve()
        );

        // "SimCard Package" filter list — the telcos table, renamed in the UI.
        $telcoOptions = Cache::remember('telco_options', $ttl, fn () => TelcoResource::collection(Telco::orderBy('name')->get())->resolve()
        );

        // "Modem" filter list — the same modem_types.alias the Payment Device
        // column's Modem badge renders (VendResource::modem_type_alias), so a
        // gap spotted on one badge can be listed fleet-wide. Aliases, not
        // names: the names are the supplier's Chinese part descriptions.
        $modemTypeOptions = Cache::remember('modem_type_options', $ttl, fn () => ModemTypeResource::collection(ModemType::orderBy('id')->get())->resolve()
        );

        // Customer View filter: only list prefixes that still have at least
        // one Active machine — prefixes whose machines are all
        // inactive/testing should not clutter the dropdown.
        $vendPrefixOptions = Cache::remember('vend_prefix_options_active_'.auth()->user()->operator_id, $ttl, fn () => VendPrefixResource::collection(
            VendPrefix::hasActiveVends()->orderBy('name')->get()
        )->resolve()
        );

        $zoneOptions = Cache::remember('zone_options', $ttl, fn () => ZoneResource::collection(Zone::orderBy('name')->get())->resolve()
        );

        // Keyed per viewer operator: ProductMapping carries an operator global
        // scope (own + null), so one shared entry would let whoever warmed it
        // decide what every other operator sees for 24h (CLAUDE.md, shared
        // caches). Busted per operator by OptionCacheBuster on any mapping save.
        $productMappingOptions = Cache::remember('product_mapping_options_'.auth()->user()->operator_id, $ttl, fn () => ProductMappingResource::collection(ProductMapping::orderBy('name')->get())->resolve()
        );

        // "Upcoming Mapping" filter list. Active mappings — same rule as the
        // Setting/Edit upcoming picker, which is what writes
        // vends.upcoming_product_mapping_id in the first place — PLUS any mapping
        // that is currently the EFFECTIVE upcoming of some machine even though it
        // has since been deactivated, so no on-screen "New" badge is unreachable
        // by the filter. On live that second set is 2 mappings; deriving it from
        // the same expression the filter matches on is what keeps the two in
        // step (a raw "referenced anywhere" union pulled in ~43 dead presets that
        // no machine actually resolves to).
        //
        // The 'N/A' sentinel mapping is excluded: it means "no upcoming", which
        // the dropdown exposes as its own "— None —" entry instead.
        //
        // Keyed per operator because ProductMapping carries an operator global
        // scope (same as 'product_mapping_options_{op}' above). Busted by
        // OptionCacheBuster on any mapping save.
        $upcomingProductMappingOptions = Cache::remember(
            'upcoming_product_mapping_options_'.auth()->user()->operator_id,
            $ttl,
            function () {
                $inUseAsUpcoming = DB::table('vends')
                    ->selectRaw($this->effectiveUpcomingMappingSql().' AS effective_upcoming_id')
                    ->pluck('effective_upcoming_id')
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();

                return ProductMapping::query()
                    ->where(function ($query) use ($inUseAsUpcoming) {
                        $query->where('is_active', 1);
                        if (! empty($inUseAsUpcoming)) {
                            $query->orWhereIn('id', $inUseAsUpcoming);
                        }
                    })
                    ->where('name', '<>', 'N/A')
                    ->orderBy('name')
                    ->get(['id', 'name'])
                    ->map(fn ($mapping) => ['id' => $mapping->id, 'name' => $mapping->name])
                    ->all();
            }
        );

        // Drivers: the "Assign Job(s)" modal and the Next Delivery Driver
        // filter. This listed EVERY user in the system, so a licensee was
        // offered other operators' drivers. Cut to the viewer's own operator -
        // operator 1 (HIPL) stays unrestricted, same rule the machine grid on
        // this very page enforces, reused rather than re-derived.
        //
        // The key MUST carry the operator suffix: the cache is shared across
        // viewers, so a single fixed key would let whoever warms it decide what
        // every other operator sees. Busted per-operator by OptionCacheBuster.
        $driverOperatorId = OperatorVendFilterScope::viewerOperatorId();
        $driverCacheKey = 'customer_driver_options_'.($driverOperatorId ?? 'all');
        $driverOptions = Cache::remember($driverCacheKey, $driverTtl, fn () => UserResource::collection(
            User::with('roles')
                ->when($driverOperatorId, fn ($q, $id) => $q->where('operator_id', $id))
                ->orderBy('name')
                ->get()
        )->resolve()
        );

        // Products: operator-scoped (is_available can toggle), short TTL.
        // Key carries a version stamp (bumped by OptionCacheBuster when a
        // product's option-relevant fields change) so every operator combo
        // goes stale at once — the combos themselves can't be enumerated.
        $operatorIds = array_values(array_filter((array) $request->operators));
        sort($operatorIds);
        $productCacheKey = 'customer_product_options_v'.\App\Support\OptionCacheBuster::productOptionsVersion()
            .'_'.implode('_', $operatorIds);
        //
        // "Access Product(s)": the cache is SHARED across viewers, so the
        // restriction must NOT go inside the cached query - the first
        // restricted user to warm the key would poison it for everyone. Strip
        // the scope here and filter the resolved array below instead. That also
        // avoids exploding the key cardinality (one entry per distinct
        // allow-list) and keeps OptionCacheBuster's invalidation map unchanged.
        $productOptions = Cache::remember($productCacheKey, $productTtl, function () use ($request) {
            return ProductResource::collection(
                Product::withoutGlobalScope(\App\Models\Scopes\ProductAccessProductScope::class)
                    ->with(['thumbnail', 'isAvailableUpdatedBy'])
                    ->when($request->operators, fn ($q, $ops) => $q->whereIn('operator_id', $ops))
                    ->select('id', 'code', 'desc', 'name', 'is_available', 'is_available_updated_at', 'is_available_updated_by')
                    ->where('is_active', true)
                    ->where('is_inventory', true)
                    ->orderBy('code')
                    ->get()
            )->resolve();
        });

        // Post-cache, per-viewer narrowing (see the note on the cache above).
        $allowedProductIds = ProductAccess::current();
        if ($allowedProductIds !== null) {
            $allowedProductLookup = array_flip($allowedProductIds);
            $productOptions = array_values(array_filter(
                $productOptions,
                fn ($option) => isset($allowedProductLookup[$option['id']])
            ));
        }

        // "Access Product(s)": the Sales(qty) column and the fleet-average cards
        // read vends.vend_transaction_totals_json / vend_records, whose grain is
        // date x MACHINE - the money in them is summed over every product in the
        // machine, including other parties'. Unlike the stock columns (whose
        // vend_channels sub-selects ARE product-filtered above) there is no way
        // to derive a per-product share, so blank them rather than show a
        // restricted viewer someone else's revenue. Stripped server-side, not
        // just hidden in the template, so the numbers never reach the payload.
        //
        // Render-time BACKSTOP only. The real blanking happens in
        // stripWholeMachineMoney(), called twice much further up - by the time
        // control reaches here every consumer has already run, so this alone
        // would be far too late. Kept because it also covers the early-return
        // "no search yet" branch, which builds its own empty paginator.
        $this->stripWholeMachineMoney($vends->getCollection());

        return Inertia::render($lite ? 'Vend/CustomerIndexLite' : 'Vend/CustomerIndex', [
            // Card terminal options (Nayax / Nets / Nets-Auresys / PAX / MLS). Drives the
            // "Card Terminal" filter dropdown. Sourced from the static const
            // so the dropdown stays consistent even if a vend hasn't been
            // bound to any card terminal yet.
            'cardTerminalOptions' => Vend::CARD_TERMINALS,
            'cmsEndpoint' => config('app.cms_url'),
            'constTempError' => VendTemp::TEMPERATURE_ERROR,
            'dayOptions' => Customer::DAYS_MAPPING,
            'deliveryPlatformOptions' => ['data' => $deliveryPlatformOptions],
            'deviceTypes' => Vend::DEVICE_TYPE_MAPPINGS,
            'driverOptions' => ['data' => $driverOptions],
            'frequencyPerWeekOptions' => Customer::FREQUENCY_PER_WEEK_STATUSES_MAPPING,
            // 5-value Customer Status dropdown options for the customers view
            // (Potential / New / Active / Pending / Inactive + "All" sentinel).
            // Same shape as CustomerController::index()'s `statuses` prop.
            'customerStatuses' => [
                ['id' => 'all', 'name' => 'All'],
                ...collect(Customer::STATUSES_MAPPING)->map(fn ($status, $index) => [
                    'id' => $index,
                    'name' => $status,
                ]),
            ],
            'indexType' => $request->indexType,
            'autoLoad' => $shouldAutoload,
            // Pre-Search card stats over ALL filtered rows (null once a
            // Search/autoload has populated the table).
            'initialStats' => $initialStats,
            // "Show Alert/Error": each listed machine's reasons + a count per reason (MachineAlerts).
            'machineAlerts' => $machineAlerts,
            'locationTypeOptions' => ['data' => $locationTypeOptions],
            // "LCD Monitor" filter list — SHORT labels (7", 10.1" …), the same
            // strings the LCD Monitor badge shows, so the dropdown reads like
            // the column. The "N/A" option the frontend prepends means "no
            // lcd_monitor_id"; mapping 99 is a separate, explicitly-bound N/A.
            'lcdMonitorOptions' => Vend::LCD_MONITOR_SHORT_MAPPINGS,
            'modemTypeOptions' => ['data' => $modemTypeOptions],
            // Same-operator users for the @-mention dropdown in the Site Note
            // cell. Mirrors CustomerController::summary so the Customer Index
            // Site Note gets the identical @-autocomplete as Site Summary.
            'mentionableUsers' => app(\App\Services\NoteNotificationService::class)
                ->mentionableUsers(auth()->user()),
            'mapApiKey' => $mapApiKey,
            'nextDeliveryDriverOptions' => ['data' => $driverOptions],
            'operatorOptions' => ['data' => $operatorOptions],
            'productOptions' => ['data' => $productOptions],
            'sellingPriceTypeOptions' => SellingPrice::TYPE_MAPPINGS,
            'totals' => $totals,
            'vends' => VendResource::collection($vends),
            'vendChannelErrors' => ['data' => $vendChannelErrors],
            'productMappingOptions' => ['data' => $productMappingOptions],
            // Options for the "Upcoming Mapping" filter (see above).
            'upcomingProductMappingOptions' => ['data' => $upcomingProductMappingOptions],
            // SimCard package options ("SimCard Package" = the telcos table,
            // renamed in the UI). Drives the hidden multi-select filter.
            'telcoOptions' => ['data' => $telcoOptions],
            'vendConfigOptions' => ['data' => $vendConfigOptions],
            'vendContractOptions' => ['data' => $vendContractOptions],
            'vendModelOptions' => ['data' => $vendModelOptions],
            'vendPrefixOptions' => ['data' => $vendPrefixOptions],
            'zoneOptions' => ['data' => $zoneOptions],
        ]);
    }

    /**
     * The Grab badge beside the Site (Brian, 2026-11-19): each open Grab store of the row's machine, green while it
     * sells, red with the reasons when it does not (GrabStoreHealth). From the machine, so an unbound machine shows
     * its store too. One query per page.
     */
    protected function attachGrabStores($rows)
    {
        $stores = \App\Support\Grab\GrabStoreHealth::forVends(collect($rows)->pluck('vend_id'));
        foreach ($rows as $row) {
            $row->grab_stores = $stores->get((int) $row->vend_id, collect())->all();
        }
    }

    /**
     * Operator column thumbnail: the machine's newest View Screen picture (auto 07:00 / 17:00 or a
     * click). Only for a viewer who may open View Screen — the image route is gated on
     * MachineSettingsAccess::OPERATE_MIDDLEWARE, so anyone else would get a broken image. One query per page.
     */
    protected function attachLatestScreenshot($rows)
    {
        foreach ($rows as $row) {
            $row->latest_screenshot = null;
        }
        if (! \App\Support\MachineSettingsAccess::canOperate(auth()->user())) {
            return;
        }

        $latest = app(VendScreenshotHistory::class)->latestFor(collect($rows)->pluck('vend_id')->all());
        foreach ($rows as $row) {
            $shot = $latest->get((int) $row->vend_id);
            if ($shot) {
                $row->latest_screenshot = [
                    'url' => route('vends.screenshot.history.image', ['vend' => $shot->vend_id, 'screenshot' => $shot->id]),
                    'captured_at' => $shot->captured_at?->toDateTimeString(),
                    'auto' => $shot->requested_by === null,
                ];
            }
        }
    }

    /**
     * "L7d: n pcs sold" in the campaign boxes (Brian, 2026-10-17): units each machine sold under each
     * of its campaigns over the last 7 days, set on the row's machine for VendResource. One lookup
     * for the page (MachineCampaignSales), never a join on the page query.
     */
    protected function attachCampaignSales($rows)
    {
        $sales = app(\App\Services\Sales\MachineCampaignSales::class)->lastDays(collect($rows)->pluck('vend_id'));
        foreach ($rows as $row) {
            $vend = $row->relationLoaded('vend') ? $row->vend : null;
            if ($vend) {
                $vend->campaign_l7d_units = $sales['campaigns'][(int) $vend->id] ?? [];
                $vend->happy_hour_l7d_units = $sales['happy_hour'][(int) $vend->id] ?? [];
            }
        }
    }

    /**
     * Attach the "VM Binding History" pair (now / was) to Customer Index rows.
     *
     * Source of truth is customer_vend_bindings — the same log the Customer
     * (Site) Edit page renders as "Machine Binding History". We only look at
     * BIND rows (is_binding = 1); an unbind row carries no new machine.
     *
     *   now = the machine currently on the row (vends.customer_id), dated by
     *         its own bind record. The bind log only starts partway through
     *         the fleet's life, so when the current machine has no record we
     *         still show the machine, just without a date.
     *   was = the most recent bind of a machine that is NOT on this site today.
     *         Skipping every current machine (not just this row's) matters for
     *         the handful of multi-machine sites: without it, a site running
     *         four machines would report a sibling that is still on site as the
     *         predecessor. It also survives a swap whose bind was never logged —
     *         the newest OTHER machine is still the honest answer, whereas
     *         "the entry below now" would skip past it.
     *
     * Rows with no machine bound today (site closed / machine pulled) get a
     * null "now" and keep "was" as the last machine that was there.
     *
     * Prefix comes from the binding's own vend_prefix_id (a snapshot taken at
     * bind time), falling back to the machine's CURRENT prefix — 18 live bind
     * rows point at a prefix that was since deleted or was never stamped, and
     * the machine itself still knows its prefix.
     */
    protected function attachVmBindingHistory($rows)
    {
        foreach ($rows as $row) {
            $row->vm_binding_now = null;
            $row->vm_binding_was = null;
        }

        $customerIds = collect($rows)->pluck('id')->filter()->unique()->values()->all();
        if (empty($customerIds)) {
            return;
        }

        // Every machine sitting on these sites TODAY (not just the ones that
        // made this page — a sibling can be filtered out or on another page).
        // Drives the "was" exclusion.
        $currentVendIdsBySite = DB::table('vends')
            ->whereIn('customer_id', $customerIds)
            ->select('customer_id', 'id')
            ->get()
            ->groupBy('customer_id')
            ->map(fn ($group) => $group->pluck('id')->map(fn ($v) => (int) $v)->all());

        // Descending (newest first) so "now" is the first hit for the row's own
        // machine and "was" is the first hit that isn't on site any more.
        $history = DB::table('customer_vend_bindings')
            ->leftJoin('vends', 'vends.id', '=', 'customer_vend_bindings.vend_id')
            ->leftJoin('vend_prefixes AS bind_prefixes', 'bind_prefixes.id', '=', 'customer_vend_bindings.vend_prefix_id')
            ->leftJoin('vend_prefixes AS vend_current_prefixes', 'vend_current_prefixes.id', '=', 'vends.vend_prefix_id')
            ->whereIn('customer_vend_bindings.customer_id', $customerIds)
            ->where('customer_vend_bindings.is_binding', true)
            ->orderByDesc('customer_vend_bindings.created_at')
            ->orderByDesc('customer_vend_bindings.id')
            ->select(
                'customer_vend_bindings.customer_id',
                'customer_vend_bindings.vend_id',
                'customer_vend_bindings.created_at',
                DB::raw(VendCode::sqlLabel().' AS vend_code'),
                DB::raw('COALESCE(bind_prefixes.name, vend_current_prefixes.name) AS vend_prefix_name')
            )
            ->get()
            ->groupBy('customer_id');

        foreach ($rows as $row) {
            $entries = $history->get($row->id, collect())->values();
            $currentVendId = isset($row->vend_id) && $row->vend_id !== null ? (int) $row->vend_id : null;
            $siteVendIds = $currentVendIdsBySite->get($row->id, []);

            if ($currentVendId !== null) {
                $nowEntry = $entries->first(fn ($entry) => (int) $entry->vend_id === $currentVendId);
                $row->vm_binding_now = [
                    // Fall back to the row's own joined machine when the bind
                    // predates the log (most of the fleet today).
                    'vend_code' => $nowEntry->vend_code ?? ($row->code ?? null),
                    'vend_prefix_name' => $nowEntry->vend_prefix_name ?? ($row->vend_prefix_name ?? null),
                    'bound_at_short' => ($nowEntry && $nowEntry->created_at)
                        ? Carbon::parse($nowEntry->created_at)->format('ymd')
                        : null,
                ];
            }

            $wasEntry = $entries->first(fn ($entry) => ! in_array((int) $entry->vend_id, $siteVendIds, true));
            if ($wasEntry) {
                $row->vm_binding_was = [
                    'vend_code' => $wasEntry->vend_code,
                    'vend_prefix_name' => $wasEntry->vend_prefix_name,
                    'bound_at_short' => $wasEntry->created_at
                        ? Carbon::parse($wasEntry->created_at)->format('ymd')
                        : null,
                ];
            }
        }
    }

    /**
     * Phase 2 of the Customer Index deferred-load (perf). The page first
     * renders fast WITHOUT the heavy per-row aggregates (see $deferAggregates
     * in indexCustomer); the frontend then POSTs the displayed rows here and
     * we compute exactly those columns and return them keyed by row, plus the
     * recomputed card totals.
     *
     * Reuses the same loadAggregates() method and the same enrichment math as
     * indexCustomer so the values are identical to the non-deferred path. The
     * output transforms mirror VendResource field-for-field so the frontend
     * can merge the map straight onto each row.
     *
     * Input  : rows = [{ vend_id, customer_id }, ...]  (the on-screen rows)
     * Output : { rows: { <vend_id|cust-customer_id>: {<heavy fields>} }, totals: {...} }
     *
     * Authorization: requested customers are constrained to the caller's
     * operator scope, so a tampered id list cannot read other operators' data.
     */
    public function customerIndexAggregates(Request $request)
    {
        $rows = $request->input('rows', []);
        if (empty($rows) || ! is_array($rows)) {
            return response()->json(['rows' => [], 'totals' => []]);
        }

        // Resolve operator scope — mirrors indexCustomer's HIPL expansion, but
        // hardened: non-admins are ALWAYS constrained to their own operator
        // scope, so a tampered operators[] in the POST body cannot widen it.
        $userOperator = auth()->user()->operator;
        if ($userOperator && $userOperator->code === 'HIPL') {
            $relatedCodes = \App\Support\OperatorScope::PARENT_GROUP_CODES; // one definition of the sibling group
            $scopeOperatorIds = Operator::whereIn('code', $relatedCodes)->pluck('id')->filter()->values()->toArray();
        } else {
            $scopeOperatorIds = array_values(array_filter([$userOperator?->id]));
        }
        // Admins may narrow to specific operators via the posted filter (same
        // capability as the page's Operator dropdown); everyone else is pinned
        // to their own scope regardless of what was posted.
        if (auth()->user()->can('admin-access vend-customers') && $request->operators) {
            $operatorIds = array_values(array_filter((array) $request->operators));
        } else {
            $operatorIds = $scopeOperatorIds;
        }
        if (empty($operatorIds)) {
            return response()->json(['rows' => [], 'totals' => []]);
        }

        $reqCustomerIds = collect($rows)->pluck('customer_id')->filter()->map(fn ($v) => (int) $v)->unique()->values()->all();
        if (empty($reqCustomerIds)) {
            return response()->json(['rows' => [], 'totals' => []]);
        }

        // Fetch the per-row customer/contract fields, constrained to the
        // caller's operators (this is the authorization gate).
        $customerData = DB::table('customers')
            ->leftJoin('operators', 'operators.id', '=', 'customers.operator_id')
            ->whereIn('customers.id', $reqCustomerIds)
            ->whereIn('customers.operator_id', $operatorIds)
            // ...and to Sites holding a machine the caller may see (VendAccess).
            ->when(! VendAccess::current()->isUnrestricted(), fn ($q) => $q->whereExists(function ($sub) {
                $sub->selectRaw('1')->from('vends')->whereColumn('vends.customer_id', 'customers.id');
                VendAccess::current()->constrain($sub, 'vends.id');
            }))
            ->select(
                'customers.id',
                'customers.operator_id',
                'customers.contract_commission_type',
                'customers.contract_commission_value',
                'customers.contract_commission_value2',
                'customers.contract_ps_term',
                'customers.is_external_subsidize',
                'customers.external_subsidize_amount',
                'customers.totals_json',
                'operators.gst_vat_rate'
            )
            ->get()
            ->keyBy('id');

        // Build pseudo-rows (one per requested on-screen row) shaped like the
        // indexCustomer rows that loadAggregates + the enrichment loops expect.
        $items = collect();
        foreach ($rows as $r) {
            $cid = isset($r['customer_id']) ? (int) $r['customer_id'] : null;
            if ($cid === null || ! $customerData->has($cid)) {
                continue; // unknown / out-of-scope rows are dropped
            }
            $c = $customerData->get($cid);
            $item = new \stdClass;
            $item->vend_id = isset($r['vend_id']) && $r['vend_id'] !== null && $r['vend_id'] !== '' ? (int) $r['vend_id'] : null;
            $item->id = $item->vend_id; // loadAggregates fallback key
            $item->customer_id = $cid;
            $item->operator_id = (int) $c->operator_id;
            $item->contract_commission_type = $c->contract_commission_type;
            $item->contract_commission_value = $c->contract_commission_value;
            $item->contract_commission_value2 = $c->contract_commission_value2;
            $item->contract_ps_term = $c->contract_ps_term;
            $item->is_external_subsidize = $c->is_external_subsidize;
            $item->external_subsidize_amount = $c->external_subsidize_amount;
            $item->vend_transaction_totals_json = $c->totals_json
                ? (is_string($c->totals_json) ? json_decode($c->totals_json, true) : (array) $c->totals_json)
                : null;
            $items->push($item);
        }
        if ($items->isEmpty()) {
            return response()->json(['rows' => [], 'totals' => []]);
        }

        // "Access Product(s)": same two-pass blanking as indexCustomer - once
        // before anything reads customers.totals_json off the pseudo-rows, once
        // after the raw-SQL aggregates below have stamped their own money.
        // This endpoint is deliberately NOT behind product.unrestricted: it is
        // Phase 2 of the deferred load for Operations > Dashboard (Lite), which
        // IS open to restricted viewers. Blocking it made every Lite search
        // 403 and fall back to a second full-page query.
        $this->stripWholeMachineMoney($items);

        // ── Heavy aggregates (same shared method as indexCustomer) ───────────
        $this->loadAggregates($items, ['vc', 'vc_cost', 'vc_stock', 'last_ops_jobs', 'last_second_ops_jobs', 'next_ops_jobs', 'last_thirty_days_stock_in']);

        // ── Per-vend Location Fees + L30d Vending Earning (mirrors indexCustomer) ─
        $vendOperatorGstRates = DB::table('operators')->pluck('gst_vat_rate', 'id')->map(fn ($v) => (float) $v)->all();
        foreach ($items as $item) {
            $totalsJson = $item->vend_transaction_totals_json;
            if (! $totalsJson) {
                $item->location_fees_cents = null;
                $item->thirty_days_vending_earning_cents = null;

                continue;
            }
            $salesCents = (int) ($totalsJson['thirty_days_amount'] ?? 0);
            $grossEarningCents = (int) ($totalsJson['thirty_days_gross_profit'] ?? 0);
            $gstRatePct = (float) ($vendOperatorGstRates[$item->operator_id] ?? 0);
            $locationFeeCents = CustomerSummaryAggregator::computeLocationFeeCents(
                $item->contract_commission_type,
                $item->contract_commission_value !== null ? (float) $item->contract_commission_value : null,
                $item->contract_commission_value2 !== null ? (float) $item->contract_commission_value2 : null,
                $item->contract_ps_term !== null ? (float) $item->contract_ps_term : null,
                $salesCents,
                $grossEarningCents,
                $gstRatePct
            );
            $extSubCents = ($item->is_external_subsidize && $item->external_subsidize_amount !== null)
                ? (int) round(((float) $item->external_subsidize_amount) * 100)
                : 0;
            $item->location_fees_cents = $locationFeeCents;
            $item->thirty_days_vending_earning_cents = $grossEarningCents - ($locationFeeCents - $extSubCents);
        }

        // ── Accumulated Vending Earning per customer (mirrors indexCustomer) ─
        $accCustomerIds = $items->pluck('customer_id')->filter()->unique()->values()->all();
        $accumSums = [];
        if (! empty($accCustomerIds)) {
            $through = Carbon::now()->startOfMonth()->toDateString();
            $floor = \App\Http\Controllers\CustomerController::summaryFloorDate();

            $monthlyRows = DB::table('customer_period_summaries')
                ->select('customer_id', 'contract_log_id', 'locked_at', 'location_earning_cents', 'sales_cents', 'gross_earning_cents')
                ->whereIn('customer_id', $accCustomerIds)
                ->where('year_month', '>=', $floor)
                ->where('year_month', '<=', $through)
                ->get();

            $contractMap = DB::table('customers')
                ->leftJoin('operators', 'operators.id', '=', 'customers.operator_id')
                ->whereIn('customers.id', $accCustomerIds)
                ->select(
                    'customers.id',
                    'customers.contract_commission_type',
                    'customers.contract_commission_value',
                    'customers.contract_commission_value2',
                    'customers.contract_ps_term',
                    'customers.is_external_subsidize',
                    'customers.external_subsidize_amount',
                    'operators.gst_vat_rate'
                )
                ->get()
                ->keyBy('id');

            foreach ($monthlyRows as $mr) {
                $mcid = $mr->customer_id;
                $effectiveEarning = (int) $mr->location_earning_cents;
                if ($mr->locked_at === null && $mr->contract_log_id === null) {
                    $c = $contractMap->get($mcid);
                    if ($c) {
                        $gstRatePct = (float) ($c->gst_vat_rate ?? 0);
                        $liveLocFeeCents = CustomerSummaryAggregator::computeLocationFeeCents(
                            $c->contract_commission_type,
                            $c->contract_commission_value !== null ? (float) $c->contract_commission_value : null,
                            $c->contract_commission_value2 !== null ? (float) $c->contract_commission_value2 : null,
                            $c->contract_ps_term !== null ? (float) $c->contract_ps_term : null,
                            (int) $mr->sales_cents,
                            (int) $mr->gross_earning_cents,
                            $gstRatePct
                        );
                        $liveExtCents = ($c->is_external_subsidize && $c->external_subsidize_amount !== null)
                            ? (int) round(((float) $c->external_subsidize_amount) * 100)
                            : 0;
                        $effectiveEarning = (int) $mr->gross_earning_cents - ($liveLocFeeCents - $liveExtCents);
                    }
                }
                $accumSums[$mcid] = ($accumSums[$mcid] ?? 0) + $effectiveEarning;
            }
        }
        foreach ($items as $item) {
            $item->accumulate_vending_earning_cents = (int) ($accumSums[$item->customer_id] ?? 0);
        }

        // ── PWRON / No-Found-in-Txn counts (mirrors indexCustomer) ───────────
        $pwronDate1d = Carbon::today()->toDateString();
        $pwronDate2d = Carbon::today()->subDay()->toDateString();
        $pwronDate3d = Carbon::today()->subDays(2)->toDateString();
        $aggVendIds = $items->pluck('vend_id')->filter()->unique()->values()->all();
        $pwronByVend = [];
        $linkByVend = [];
        $linkAtByVend = [];
        if (! empty($aggVendIds)) {
            $statsRows = DB::table('vend_daily_stats')
                ->whereIn('vend_id', $aggVendIds)
                ->whereIn('metric', array_merge(['pwron'], self::LINK_HEALTH_METRICS, self::TRADE_QUEUE_METRICS))
                ->whereIn('date', [$pwronDate1d, $pwronDate2d, $pwronDate3d])
                ->get(['vend_id', 'date', 'metric', 'count', 'updated_at']);
            foreach ($statsRows as $row) {
                $vid = (int) $row->vend_id;
                $dateKey = substr((string) $row->date, 0, 10);
                if ($row->metric === 'pwron') {
                    $pwronByVend[$vid][$dateKey] = (int) $row->count;
                } else {
                    $linkByVend[$vid][$row->metric][$dateKey] = (int) $row->count;
                    $linkAtByVend[$vid][$row->metric][$dateKey] = (string) $row->updated_at;
                }
            }
        }

        // Second pass - loadAggregates() and the settlement loop above stamp
        // ops-job / stock-in / location-fee money straight from raw SQL.
        $this->stripWholeMachineMoney($items);

        // ── Build the response map (VendResource-identical transforms) ───────
        $map = [];
        foreach ($items as $item) {
            $vid = $item->vend_id;
            $key = $vid !== null ? (string) $vid : ('cust-'.$item->customer_id);
            $pw = $vid !== null ? ($pwronByVend[$vid] ?? null) : null;

            $map[$key] = [
                'actual_stock_in_value' => isset($item->actual_stock_in_value) ? $item->actual_stock_in_value / 100 : null,
                'actual_stock_in_qty' => isset($item->actual_stock_in_qty) ? $item->actual_stock_in_qty : null,
                'total_full_load_amount' => isset($item->total_full_load_amount) ? $item->total_full_load_amount / 100 : null,
                'total_stock_cost' => isset($item->total_stock_cost) ? $item->total_stock_cost / 100 : null,
                'total_stock_amount' => isset($item->total_stock_amount) ? $item->total_stock_amount / 100 : null,
                'thirty_days_over_full_load_ratio' => isset($item->thirty_days_over_full_load_ratio) ? $item->thirty_days_over_full_load_ratio : 0,
                'last_thirty_days_stock_in_amount' => isset($item->last_thirty_days_stock_in_amount) ? $item->last_thirty_days_stock_in_amount / 100 : 0,
                'last_thirty_days_stock_in_qty' => isset($item->last_thirty_days_stock_in_qty) ? $item->last_thirty_days_stock_in_qty : 0,
                'last_thirty_days_jobs_done_count' => isset($item->last_thirty_days_jobs_done_count) ? (int) $item->last_thirty_days_jobs_done_count : 0,
                'thirty_days_stock_in_delta_amount' => isset($item->thirty_days_stock_in_delta_amount) ? $item->thirty_days_stock_in_delta_amount : 0,
                'thirty_days_stock_in_delta_percent' => isset($item->thirty_days_stock_in_delta_percent) ? $item->thirty_days_stock_in_delta_percent : 0,
                'last_ops_job_acc_total_amount' => isset($item->last_ops_job_acc_total_amount) ? $item->last_ops_job_acc_total_amount / 100 : 0,
                'last_ops_job_acc_total_count' => isset($item->last_ops_job_acc_total_count) ? $item->last_ops_job_acc_total_count : 0,
                'last_ops_job_amount' => isset($item->last_ops_job_amount) ? $item->last_ops_job_amount / 100 : null,
                'last_ops_job_cash_amount' => isset($item->last_ops_job_cash_amount) ? $item->last_ops_job_cash_amount / 100 : null,
                'last_ops_job_count' => isset($item->last_ops_job_count) ? $item->last_ops_job_count : null,
                'last_second_ops_job_acc_total_amount' => isset($item->last_second_ops_job_acc_total_amount) ? $item->last_second_ops_job_acc_total_amount / 100 : 0,
                'last_second_ops_job_acc_total_count' => isset($item->last_second_ops_job_acc_total_count) ? $item->last_second_ops_job_acc_total_count : 0,
                'last_second_ops_job_amount' => isset($item->last_second_ops_job_amount) ? $item->last_second_ops_job_amount / 100 : null,
                'last_second_ops_job_cash_amount' => isset($item->last_second_ops_job_cash_amount) ? $item->last_second_ops_job_cash_amount / 100 : null,
                'last_second_ops_job_count' => isset($item->last_second_ops_job_count) ? $item->last_second_ops_job_count : null,
                'next_ops_job_amount' => isset($item->next_ops_job_amount) ? $item->next_ops_job_amount / 100 : null,
                'next_ops_job_cash_amount' => isset($item->next_ops_job_cash_amount) ? $item->next_ops_job_cash_amount / 100 : null,
                'next_ops_job_count' => isset($item->next_ops_job_count) ? $item->next_ops_job_count : null,
                'location_fees_cents' => isset($item->location_fees_cents) ? (int) $item->location_fees_cents : null,
                'thirty_days_vending_earning_cents' => isset($item->thirty_days_vending_earning_cents) ? (int) $item->thirty_days_vending_earning_cents : null,
                'accumulate_vending_earning_cents' => isset($item->accumulate_vending_earning_cents) ? (int) $item->accumulate_vending_earning_cents : null,
                'pwron_1d_count' => isset($pw[$pwronDate1d]) ? (int) $pw[$pwronDate1d] : ($vid !== null ? 0 : null),
                'pwron_2d_count' => isset($pw[$pwronDate2d]) ? (int) $pw[$pwronDate2d] : ($vid !== null ? 0 : null),
                'pwron_3d_count' => isset($pw[$pwronDate3d]) ? (int) $pw[$pwronDate3d] : ($vid !== null ? 0 : null),
            ] + self::linkHealthFields($vid !== null ? ($linkByVend[$vid] ?? []) : [], $pwronDate1d, $pwronDate2d, $pwronDate3d)
              + self::tradeQueueFields($vid !== null ? ($linkByVend[$vid] ?? []) : [], $vid !== null ? ($linkAtByVend[$vid] ?? []) : [], $pwronDate1d);
        }

        // ── Card totals (mirrors indexCustomer $totals; page-scoped = these rows) ─
        $totals = [
            'thirtyDays' => $items->sum(fn ($v) => $v->vend_transaction_totals_json ? ($v->vend_transaction_totals_json['thirty_days_amount'] ?? 0) : 0) / 100,
            'thirthyDaysAvg' => $items->sum(fn ($v) => $v->vend_transaction_totals_json ? ($v->vend_transaction_totals_json['vend_records_thirty_days_amount_average'] ?? 0) : 0) / 100,
            'thirthyDaysStockIn' => $items->sum(fn ($v) => $v->last_thirty_days_stock_in_amount ?? 0) / 100,
            'thirtyDaysGrossEarning' => $items->sum(fn ($v) => $v->vend_transaction_totals_json ? ($v->vend_transaction_totals_json['thirty_days_gross_profit'] ?? 0) : 0) / 100,
            'thirtyDaysVendingEarning' => $items->sum(fn ($v) => $v->thirty_days_vending_earning_cents ?? 0) / 100,
            'thirtyDaysLocationFees' => $items->sum(fn ($v) => $v->location_fees_cents ?? 0) / 100,
            'thirtyDaysJobsDone' => $items->sum(fn ($v) => (int) ($v->last_thirty_days_jobs_done_count ?? 0)),
        ];

        return response()->json(['rows' => $map, 'totals' => $totals]);
    }

    public function deleteLatestExportTransaction($id)
    {
        $exportJob = ExportJob::findOrFail($id);

        if ($exportJob->attachment) {
            Storage::disk('digitaloceanspaces')->delete($exportJob->attachment->local_url);
            $exportJob->attachment->delete();
        }

        $exportJob->delete();

        return redirect()->back();
    }

    /**
     * Typeahead behind SearchVendCodeInput / SearchVendCodeWithOperatorInput
     * (Setting/Create, Operator/Edit). Those read `code`, `operator.name` and
     * the selected row's `id`/`code` — nothing else. The row is whitelisted
     * rather than returned whole: a full vends row carries `private_key`, the
     * per-machine MQTT frame signing key, and this route sits in the public
     * api group (audit M3-15).
     */
    public function searchVendCode($vendCode)
    {
        $vends = Vend::query()
            ->with([
                'operator:id,code,name',
                'customer:id,code,name,operator_id',
            ])
            ->select('vends.id', 'vends.code', 'vends.code_prefix', 'vends.name', 'vends.operator_id', 'vends.customer_id', 'vends.is_active')
            ->tap(fn ($q) => VendCode::whereSearch($q, (string) $vendCode))
            ->get();

        return $vends;
    }

    public function restartAPK(Request $request, $id)
    {
        $vend = Vend::findOrFail($id);
        if ($vend->isSmartFreezer()) {
            // The freezer app ignores REBOOTANDROID; send its own restart op (Advance Control
            // calls vends.freezer-restart-app directly, this covers a page opened before that).
            app(FreezerControlService::class)->requestAppRestart($vend, $request->user(), $request->ip());

            return redirect()->back();
        }
        $fid = 1;
        $content = base64_encode(json_encode([
            'Type' => 'REBOOTANDROID',
            'time' => Carbon::now()->timestamp,
            'action' => '',
            'mid' => $vend->code,
        ]));
        $contentLength = strlen($content);
        $key = $vend && $vend->private_key ? $vend->private_key : '123456789110138A';
        $md5 = md5($fid.','.$contentLength.','.$content.$key);

        PublishMqtt::dispatch('CM'.$vend->code, $fid.','.$contentLength.','.$content.','.$md5)->onQueue('high');
        // $this->mqttService->publish('CM'.$vend->code, $fid.','.$contentLength.','.$content.','.$md5);

        return redirect()->back();
    }

    public function restartVMC($id)
    {
        $vend = Vend::findOrFail($id);
        if ($vend->isSmartFreezer()) {
            throw ValidationException::withMessages(['restart' => __('A smart freezer has no VMC to restart. Use Restart APK.')]);
        }
        $fid = 1;
        $content = base64_encode(json_encode([
            'Type' => 'RESET',
            'time' => Carbon::now()->timestamp,
            'action' => '',
            'mid' => $vend->code,
        ]));
        $contentLength = strlen($content);
        $key = $vend && $vend->private_key ? $vend->private_key : '123456789110138A';
        $md5 = md5($fid.','.$contentLength.','.$content.$key);

        PublishMqtt::dispatch('CM'.$vend->code, $fid.','.$contentLength.','.$content.','.$md5)->onQueue('high');
        // $this->mqttService->publish('CM'.$vend->code, $fid.','.$contentLength.','.$content.','.$md5);

        return redirect()->back();
    }

    public function syncApkSettings($id)
    {
        // Frame building lives in ONE place — the manual Push button must
        // never drift from the auto-push path's wire format.
        $this->vendJobService->syncSettingsToVend(Vend::findOrFail($id));

        return redirect()->back();
    }

    public function syncVendChannels($id)
    {
        // Frame building lives in ONE place — the manual Push button must
        // never drift from the auto-push on bind/rebind (VendController::update,
        // ProductMappingController::bindVends).
        $this->vendJobService->syncChannelSlotListToVend(Vend::findOrFail($id));

        return redirect()->back();
    }

    public function triggerLogUpload(Request $request, $id)
    {
        $request->merge([
            'trigger_log_date' => isset($request->trigger_log_date) ? $request->trigger_log_date : Carbon::today()->toDateString(),
        ]);

        $vend = Vend::findOrFail($id);
        if ($vend->isSmartFreezer()) {
            // The freezer app ignores UPDATELOG; its logs come through Remote controls > Logs.
            throw ValidationException::withMessages(['trigger_log_date' => __('A smart freezer sends its logs from Machine Settings, Remote controls, Logs.')]);
        }
        $fid = 1;
        $content = base64_encode(json_encode([
            'Type' => 'UPDATELOG',
            'time' => Carbon::now()->timestamp,
            'date' => $request->trigger_log_date,
            'action' => '',
            'mid' => $vend->code,
        ]));
        $contentLength = strlen($content);
        $key = $vend && $vend->private_key ? $vend->private_key : '123456789110138A';
        $md5 = md5($fid.','.$contentLength.','.$content.$key);

        PublishMqtt::dispatch('CM'.$vend->code, $fid.','.$contentLength.','.$content.','.$md5)->onQueue('high');
        // $this->mqttService->publish('CM'.$vend->code, $fid.','.$contentLength.','.$content.','.$md5);

        return redirect()->back();
    }

    public function temp(Request $request, $vendId, $type)
    {
        // dd($request->all());
        $duration = 2;
        if ($request->duration) {
            $duration = $request->duration;
        }

        $startDate = $request->durationType == 'day' || ! $request->durationType ? Carbon::now()->setTimezone($this->getUserTimezone())->subDays($duration) : Carbon::now()->setTimezone($this->getUserTimezone())->subHours($duration);
        $endDate = Carbon::now()->setTimezone($this->getUserTimezone());
        if ($request->datetime_from) {
            $startDate = Carbon::parse($request->datetime_from)->setTimezone($this->getUserTimezone());
        }
        if ($request->datetime_to) {
            $endDate = Carbon::parse($request->datetime_to)->setTimezone($this->getUserTimezone());
        }

        $request->merge(['types' => empty($request->types) ? [1, 2] : $request->types]);
        // $request->types = empty($request->types) ? [1, 2] : $request->types;

        // dd($request->types);
        $typeName = 'Temp '.$type;

        $vend = DB::table('vends')
            ->leftJoin('customers', 'customers.id', '=', 'vends.customer_id')
            ->where('vends.id', $vendId)
            ->select(
                'vends.id',
                'vends.code',
                'vends.code_prefix',
                'vends.name',
                'vends.last_updated_at',
                'vends.mqtt_last_updated_at',
                'vends.is_active',
                'vends.is_mqtt',
                'vends.is_mqtt_active',
                'vends.is_online',
                'vends.is_testing',
                'vends.is_testing',
                'vends.is_fan_enabled',
                // Temp.vue hides the T2-T4 probe toggles and alert markers for a Smart Freezer.
                'vends.machine_type',
                'customers.id AS customer_id',
                'customers.virtual_customer_prefix',
                'customers.virtual_customer_code',
                DB::raw('CASE WHEN customers.person_id THEN CONCAT(IFNULL(customers.virtual_customer_code, \'\'), " (", IFNULL(customers.virtual_customer_prefix, \'\'), ")") ELSE customers.code END AS customer_code'),
                'customers.name AS customer_name',
                'parameter_json',
                'temp',
                'vend_prefixes.name AS vend_prefix_name',
            )
            ->leftJoin('vend_prefixes', 'vend_prefixes.id', '=', 'vends.vend_prefix_id')
            ->first();

        $vendTemps = DB::table('vend_temps')
            ->where('vend_id', $vendId)
            ->whereIn('type', $request->types)
            ->where('value', '!=', VendTemp::TEMPERATURE_ERROR)
            ->where('vend_temps.created_at', '>=', $startDate)
            ->where('vend_temps.created_at', '<=', $endDate)
            ->select(
                'created_at',
                'type',
                'value',
            )
            ->orderBy('created_at', 'asc')
            ->get();

        $fans = [];
        if ($request->fans) {
            $fans = array_merge($fans, $request->fans);
        } else {
            $fans = [1];
        }

        $vendFans = DB::table('vend_fans')
            ->where('vend_id', $vendId)
            ->whereIn('type', $fans)
            ->where('vend_fans.created_at', '>=', $startDate)
            ->where('vend_fans.created_at', '<=', $endDate)
            ->select(
                'created_at',
                'type',
                'value',
            )
            ->orderBy('created_at', 'asc')
            ->get();

        $vendAlertLogs = VendLog::where('vend_id', $vendId)
            ->whereIn('event', ['machine_health_alert', 'machine_health_alert_dismissed'])
            ->where('occurred_at', '>=', $startDate)
            ->where('occurred_at', '<=', $endDate)
            ->select('id', 'event', 'subject', 'context', 'occurred_at')
            ->orderBy('occurred_at', 'asc')
            ->get()
            ->map(function ($log) {
                return [
                    'event' => $log->event,
                    'subject' => $log->subject,
                    'alert_type' => $log->context['alert_type'] ?? (($log->context['type'] ?? null) === 'connectivity' ? 'connectivity' : null),
                    'bucket' => $log->context['bucket'] ?? null,
                    'severity' => $log->context['severity'] ?? null,
                    'occurred_at' => $log->occurred_at->toIso8601String(),
                    'context' => $log->context,
                ];
            });

        // _v2: the label carries the CityBox prefix from 2026-09-23. A new key
        // rather than a flush, so the deploy does not serve the old bare codes
        // for up to an hour from the warm entry.
        $vendOptions = Cache::remember('vend_options_temp_index_v2', 3600, function () {
            return DB::table('vends')
                ->leftJoin('customers', 'customers.id', '=', 'vends.customer_id')
                ->select(
                    'vends.id',
                    'vends.code',
                    'vends.code_prefix',
                    'customers.name as customer_name',
                    'customers.virtual_customer_prefix',
                    'customers.virtual_customer_code',
                    DB::raw('CASE WHEN customers.id IS NOT NULL THEN customers.id + '.Customer::RUNNING_NUMBER_INIT.' END AS customer_ref_id')
                )
                ->orderBy('vends.code')
                ->get()
                ->map(function ($vendOption) {
                    return [
                        'id' => $vendOption->id,
                        // Plain DB rows, not Vend models — build the label from the columns.
                        'code' => VendCode::label($vendOption->code_prefix, $vendOption->code),
                        'customer_name' => $vendOption->customer_name,
                        'customer_ref_id' => $vendOption->customer_ref_id,
                        'virtual_customer_prefix' => $vendOption->virtual_customer_prefix,
                        'virtual_customer_code' => $vendOption->virtual_customer_code,
                    ];
                });
        });

        return Inertia::render('Vend/Temp', [
            'duration' => $duration,
            'type' => [
                'name' => $typeName,
                'value' => $type,
            ],
            'types' => $request->types,
            'fans' => $fans,
            'vendObj' => VendDBResource::make($vend),
            'vendTempsObj' => VendTempResource::collection($vendTemps),
            'vendFansObj' => VendFanResource::collection($vendFans),
            'vendAlertLogsObj' => $vendAlertLogs,
            'startDate' => $startDate->format('D M d Y H:i:s'),
            'endDate' => $endDate->format('D M d Y H:i:s'),
            'startDateString' => $startDate->format('y-m-d H:i'),
            'endDateString' => $endDate->format('y-m-d H:i'),
            'tempError' => VendTemp::TEMPERATURE_ERROR,
            'vendOptions' => $vendOptions,
        ]);
    }

    public function exportTempExcel(Request $request, $vendId, $type)
    {
        $duration = 3;
        if ($request->duration) {
            $duration = $request->duration;
        }
        $vend = DB::table('vends')
            ->leftJoin('customers', 'customers.id', '=', 'vends.customer_id')
            ->where('vends.id', $vendId)
            ->select(
                'vends.id',
                'vends.code',
                'vends.code_prefix',
                'vends.name',
                'customers.code AS customer_code',
                'customers.name AS customer_name',
                'parameter_json',
                'temp',

            )
            ->first();

        $startDate = $request->durationType == 'day' || ! $request->durationType ? Carbon::now()->setTimezone($this->getUserTimezone())->subDays($duration) : Carbon::now()->setTimezone($this->getUserTimezone())->subHours($duration);
        $endDate = Carbon::now()->setTimezone($this->getUserTimezone());
        if ($request->datetime_from) {
            $startDate = Carbon::parse($request->datetime_from)->setTimezone($this->getUserTimezone());
        }
        if ($request->datetime_to) {
            $endDate = Carbon::parse($request->datetime_to)->setTimezone($this->getUserTimezone());
        }
        $request->types = empty($request->types) ? [1] : $request->types;

        $typeName = 'Temp '.$type;

        $vendTemps = DB::table('vend_temps')
            ->leftJoin('vends', 'vends.id', '=', 'vend_temps.vend_id')
            ->where('vend_id', $vendId)
            ->whereIn('type', $request->types)
            ->where('value', '!=', VendTemp::TEMPERATURE_ERROR)
            ->where('vend_temps.created_at', '>=', $startDate)
            ->where('vend_temps.created_at', '<=', $endDate)
            ->select(
                DB::raw(VendCode::sqlLabel().' AS vend_code'),
                'vend_temps.created_at',
                'type',
                'value',
            )
            ->get();

        return (new FastExcel($vendTemps))->download('Vend_Temps_'.Carbon::now()->toDateTimeString().'.xlsx', function ($vendTemp) {
            return [
                'Machine ID' => $vendTemp->vend_code,
                'Date Time' => Carbon::parse($vendTemp->created_at)->toDateTimeString(),
                'Temp' => $vendTemp->value / 10,
                'Type' => 'T'.$vendTemp->type,
            ];
        });
    }

    public function getChannelsErrorRate($id)
    {
        $vendChannels = VendChannel::query()
            // "Access Product(s)": opt-in, never a global scope on VendChannel
            // (see the banner comment on the model).
            ->visibleToProductAccess()
            ->with([
                'vendTransactions' => function ($query) {
                    $query
                        ->where('transaction_datetime', '>=', Carbon::today()->subDays(6))
                        ->groupBy('vend_channel_id')
                        ->select(
                            'id',
                            'vend_channel_id',
                            DB::raw(
                                'COUNT(id) as seven_days_total_count'
                            ),
                            DB::raw('COUNT(CASE WHEN '.DispenseVerdict::sqlFaultId('vend_channel_error_id').' THEN 1 END) as seven_days_error_count')
                        )
                        ->selectRaw('COUNT(CASE WHEN transaction_datetime >= ? THEN id ELSE NULL END) as two_days_total_count', [Carbon::today()->subDays(1)])
                        ->selectRaw('COUNT(CASE WHEN transaction_datetime >= ? AND '.DispenseVerdict::sqlFaultId('vend_channel_error_id').' THEN 1 END) as two_days_error_count', [Carbon::today()->subDays(1)]);
                },
            ])
            ->where('vend_id', $id)
            ->where('is_active', true)
            ->select(
                'id'
            )
            ->get();

        return $vendChannels;
    }

    public function getAllDCVends(Request $request)
    {
        if (! $request->operatorCode) {
            throw new \Exception('Operator code is required');
        }

        // Real-time data - no caching (operators need immediate visibility of vend assignments)
        $customers = Customer::query()
            ->with([
                'deliveryAddress',
                'photos',
                'vend' => function ($query) {
                    $query
                        ->with([
                            'vendChannels',
                            'vendChannels.product.thumbnail',
                        ]);
                },
            ])
            ->leftJoin('vends', 'vends.customer_id', '=', 'customers.id')
            ->whereHas('operator', function ($query) use ($request) {
                $query->where('code', $request->operatorCode)
                    ->where('is_dcvend', true);
            })
            ->where('customers.is_active', true)
            ->orderByRaw('CASE WHEN vends.id IS NOT NULL THEN 0 ELSE 1 END') // Sort by customers with vends first
            ->orderBy('vends.code') // Sort by vend code
            ->select('customers.id', 'customers.name', 'is_restricted_access') // Ensure only customer columns are selected
            ->distinct()
            ->get();

        return DCVendCustomerResource::collection($customers);

        // return DCVendResource::collection($vends);
    }

    // public function getVendAllChannelThumbnails($vendCode)
    // {
    //     $vendChannels = VendChannel::query()
    //         ->with([
    //             'product.thumbnail',
    //             'product.category',
    //             'product.tagBindings.tag',
    //             'vend.productMapping',
    //         ])
    //         ->whereHas('vend', fn($q) => $q->where('code', $vendCode))
    //         ->where('is_active', true)
    //         ->where('capacity', '>', 0)
    //         ->orderBy('code', 'asc')
    //         ->get();

    //     if ($vendChannels->isEmpty()) {
    //         return response()->json([], 200);
    //     }

    //     $productMappingItems = ProductMappingItem::where('product_mapping_id', $vendChannels->first()->vend->product_mapping_id ?? null)
    //         ->whereIn('channel_code', $vendChannels->pluck('code')->map(fn($c) => (int)$c))
    //         ->get()
    //         ->keyBy('channel_code');

    //     $dataArr = [];
    //     foreach ($vendChannels as $index => $vendChannel) {
    //         $productMappingItem = $productMappingItems->get((int)$vendChannel->code);

    //         $serverPrice = null;
    //         if ($productMappingItem && $vendChannel->vend->server_price_type) {
    //             $sellingPrice = SellingPrice::where('type', $vendChannel->vend->server_price_type)
    //                 ->where('product_id', $productMappingItem->product_id)
    //                 ->first();
    //             $serverPrice = $sellingPrice?->amount;
    //         }

    //         $data = [
    //             'vend_code' => $vendChannel->vend->code,
    //             'channel_code' => $vendChannel->code,
    //             'product_id' => $vendChannel->product?->id,
    //             'product_code' => $vendChannel->product?->code,
    //             'product_name' => $vendChannel->product?->name,
    //             'product_sub_category' => $vendChannel->product?->category?->name,
    //             'thumbnail' => $vendChannel->product?->thumbnail?->full_url,
    //             'server_price' => $serverPrice,
    //             'labels' => $vendChannel->product?->tagBindings->map(fn($tb) => ['name' => $tb->tag?->name])->toArray() ?? [],
    //         ];

    //         if ($vendChannel->product?->translated_names_json) {
    //             foreach ($vendChannel->product->translated_names_json as $lang => $value) {
    //                 $data['product_name_' . $value['id']] = $value['name'];
    //             }
    //         }

    //         $dataArr[] = $data;
    //     }

    //     return response()->json($dataArr, 200);
    // }
    public function getVendAllChannelThumbnails($vendCode)
    {
        // Real-time data - no caching (product mappings and channel quantities need to be current)
        $vend = Vend::with([
            'vendChannels.product.thumbnail',
            'vendChannels.product.category',
            'vendChannels.product.tagBindings.tag',
            'productMapping.productMappingItems',
        ])->bareCode($vendCode)->first();

        if (! $vend || $vend->vendChannels->isEmpty()) {
            return response()->json([], 200);
        }

        $productMappingItems = $vend->productMapping?->productMappingItems->keyBy('channel_code');

        if (! $productMappingItems) {
            return response()->json([], 200);
        }

        $serverPriceType = $vend->serverPriceType();

        // Get product IDs from mapping items
        $productIds = $productMappingItems->pluck('product_id')->unique()->toArray();

        // Get relevant selling prices if needed
        $sellingPrices = [];
        if ($serverPriceType) {
            $sellingPrices = SellingPrice::where('type', $serverPriceType)
                ->whereIn('product_id', $productIds)
                ->get()
                ->keyBy('product_id');
        }

        // Sort vendChannels by productMappingItem.sequence, then code
        $sortedVendChannels = $vend->vendChannels->sort(function ($a, $b) use ($productMappingItems) {
            $seqA = $productMappingItems->get((int) $a->code)?->sequence;
            $seqB = $productMappingItems->get((int) $b->code)?->sequence;

            $hasSeqA = $seqA !== null;
            $hasSeqB = $seqB !== null;

            if ($hasSeqA && ! $hasSeqB) {
                return -1;
            }
            if (! $hasSeqA && $hasSeqB) {
                return 1;
            }

            if ($seqA !== $seqB) {
                return $seqA <=> $seqB;
            }

            return (int) $a->code <=> (int) $b->code;
        })->values();

        // Big-board vending app 315+ only (HappyHourEligibility): each row also carries the product's
        // welcome sketch. The `happy_hour` key (its slots priced for that channel, [] when none) is
        // sent only while the machine is in an ACTIVE campaign (2026-10-14): APK 316 re-reads this
        // feed on every MQTT reconnect only when it sees the key, so the ~175 boards outside any
        // campaign do not. Every other machine gets exactly the payload it always had.
        $happyHourVending = \App\Services\HappyHour\HappyHourEligibility::supportsVending($vend);
        $happyHourCampaign = $happyHourVending && \App\Models\HappyHourCampaign::hasActiveFor($vend->id);
        $welcomeSketches = collect();
        $happyHourSlots = collect();
        if ($happyHourVending) {
            $channelProductIds = $sortedVendChannels->pluck('product_id')->filter()->unique()->values();
            $welcomeSketches = \App\Models\ProductWelcomeSketch::query()->whereIn('product_id', $channelProductIds)->get()->keyBy('product_id');
        }
        if ($happyHourCampaign) {
            $happyHourSlots = \App\Services\HappyHour\HappyHourPricing::openSlotsByProduct($vend, now());
        }

        // Menu NEW badge (2026-11-15): SKUs new to THIS machine carry `new_until`; every other row is unchanged.
        $newUntil = \App\Services\Menu\NewSkuBadge::newUntilByProduct($vend);

        $dataArr = [];
        $servedPrices = [];

        foreach ($sortedVendChannels as $vendChannel) {
            $product = $vendChannel->product;
            $productMappingItem = $productMappingItems->get((int) $vendChannel->code);
            $serverPrice = $productMappingItem ? ($sellingPrices[$productMappingItem->product_id]->amount ?? null) : null;

            $data = [
                'vend_code' => $vend->code,
                'channel_code' => $vendChannel->code,
                'product_id' => $product?->id,
                'product_code' => $product?->code,
                'product_name' => $product?->name,
                'product_desc' => $product?->desc,
                'product_is_halal' => $product?->is_halal,
                'product_is_healthier_choice' => $product?->is_healthier_choice,
                'product_nutri_grade' => $product?->nutri_grade,
                'product_sub_category' => $product?->category?->name,
                'product_volumn_weight' => $product?->measurement_value,
                'sequence' => $productMappingItem?->sequence,
                'thumbnail' => $product?->thumbnail?->full_url,
                'server_price' => $serverPrice,
                'labels' => $product?->tagBindings->map(fn ($tb) => [
                    'id' => $tb->tag?->id,
                    'name' => $tb->tag?->name,
                ])->toArray() ?? [],
            ];

            if ($happyHourVending) {
                $data['welcome_sketch'] = \App\Services\Products\WelcomeSketch\ProductWelcomeSketchService::menuUrl(
                    $welcomeSketches->get($vendChannel->product_id)
                );
            }
            if ($happyHourCampaign) {
                // The price this row's screen shows: server price when the machine follows it (the
                // APK prefers it when > 0), else the channel's board price.
                $data['happy_hour'] = \App\Services\HappyHour\HappyHourPricing::channelSlots(
                    $vendChannel->product_id ? $happyHourSlots->get($vendChannel->product_id, []) : [],
                    (int) $serverPrice > 0 ? (int) $serverPrice : (int) $vendChannel->amount,
                );
            }
            if ($vendChannel->product_id && isset($newUntil[(int) $vendChannel->product_id])) {
                $data['new_until'] = \App\Services\Menu\NewSkuBadge::wire($newUntil[(int) $vendChannel->product_id]);
            }

            if ($product?->translated_names_json) {
                foreach ($product->translated_names_json as $lang => $value) {
                    $data['product_name_'.$value['id']] = $value['name'];
                }
            }

            $dataArr[] = $data;
            $servedPrices[(string) $vendChannel->code] = $serverPrice === null ? null : (int) $serverPrice;
        }

        // The machine's own fetch is the proof it holds these prices (MachinePriceDelivery): the machine page compares
        // them with today's. Recorded only after the payload is built, never allowed to fail the response, and only for
        // the machine's app: this URL is public, and a person opening it must not mark prices as delivered.
        if (\App\Services\Product\MachinePriceDelivery::isMachineClient(request()->userAgent())) {
            \App\Services\Product\MachinePriceDelivery::recordFetch($vend->id, $servedPrices);
        }

        return response()->json($dataArr, 200);
    }

    /**
     * Returns the configured menu (product mapping) for a vend.
     *
     * Unlike getVendAllChannelThumbnails(), this is built from the product
     * mapping items directly, so it reflects the intended planogram regardless
     * of physical channel state (is_active / capacity / qty are NOT considered).
     */
    public function getVendMenu($vendCode)
    {
        // Real-time data - no caching (product mappings need to be current)
        $vend = Vend::with([
            'productMapping.productMappingItems.product.thumbnail',
            'productMapping.productMappingItems.product.category',
            'productMapping.productMappingItems.product.tagBindings.tag',
        ])->bareCode($vendCode)->first();

        if (! $vend) {
            return response()->json([], 200);
        }

        $productMappingItems = $vend->productMapping?->productMappingItems;

        if (! $productMappingItems || $productMappingItems->isEmpty()) {
            return response()->json([], 200);
        }

        $serverPriceType = $vend->serverPriceType();

        // Get product IDs from mapping items
        $productIds = $productMappingItems->pluck('product_id')->unique()->toArray();

        // Get relevant selling prices if needed (same logic as thumbnails)
        $sellingPrices = [];
        if ($serverPriceType) {
            $sellingPrices = SellingPrice::where('type', $serverPriceType)
                ->whereIn('product_id', $productIds)
                ->get()
                ->keyBy('product_id');
        }

        // Sort mapping items by sequence (nulls last), then channel_code
        $sortedItems = $productMappingItems->sort(function ($a, $b) {
            $hasSeqA = $a->sequence !== null;
            $hasSeqB = $b->sequence !== null;

            if ($hasSeqA && ! $hasSeqB) {
                return -1;
            }
            if (! $hasSeqA && $hasSeqB) {
                return 1;
            }

            if ($a->sequence !== $b->sequence) {
                return $a->sequence <=> $b->sequence;
            }

            return \App\Support\ChannelCode::compare($a->channel_code, $b->channel_code);
        })->values();

        // Smart-freezer terminals cache thumbnails hard (metered 4G), keyed by URL. For smart mappings
        // only, append a version token that changes whenever the product or its image row is touched,
        // so a replaced photo (served under the SAME CDN URL) busts the on-device cache while unchanged
        // images stay cached. Vending machines (is_smart = false) get the exact same output as before.
        $isSmart = (bool) ($vend->productMapping?->is_smart);

        // Smart mappings also carry each product's welcome-scene drawing (null = drop the photo).
        $welcomeSketches = $isSmart
            ? \App\Models\ProductWelcomeSketch::query()->whereIn('product_id', $productIds)->get()->keyBy('product_id')
            : collect();

        // Smart mappings also carry each product's Happy Hour slots (freezer app 30+; empty otherwise).
        // Two SKUs sharing one physical slot carry how they sit (`slot_split`, `slot_place`; freezer app 65+ draws it).
        $basketLayout = $isSmart ? FreezerBasketLayout::forMapping($vend->productMapping) : null;

        $happyHour = $isSmart ? \App\Services\HappyHour\HappyHourPricing::menuSlots($vend, now()) : [];

        // Menu NEW badge (2026-11-15): SKUs new to THIS machine carry `new_until` (freezer app 58+).
        $newUntil = \App\Services\Menu\NewSkuBadge::newUntilByProduct($vend);

        // Stock cap (Brian, 2026-11-21, 50001 #222): a freezer under `smart_freezer.stock_cap` gets each product's
        // `stock` = mark1's ledger count over its active slots, and freezer app 59+ never sells more. A product with
        // no stock row gets no key (no cap), so a mapping not synced yet cannot read as sold out.
        $stockByProduct = \App\Services\Freezer\FreezerStockLedger::capsStock($vend)
            ? VendChannel::where('vend_id', $vend->id)->where('is_active', true)->whereNotNull('product_id')
                ->groupBy('product_id')->selectRaw('product_id, SUM(qty) AS stock')->pluck('stock', 'product_id')
                ->map(fn ($n) => max(0, (int) $n))->all()
            : [];

        $dataArr = [];

        foreach ($sortedItems as $item) {
            $product = $item->product;
            $serverPrice = $sellingPrices[$item->product_id]->amount ?? null;

            $thumbnailUrl = $product?->thumbnail?->full_url;
            if ($isSmart && $thumbnailUrl) {
                $ver = (optional($product->updated_at)->timestamp ?? 0)
                    .'-'.(optional($product->thumbnail->updated_at)->timestamp ?? 0);
                $thumbnailUrl .= (str_contains($thumbnailUrl, '?') ? '&' : '?').'v='.$ver;
            }

            $data = [
                'vend_code' => $vend->code,
                'channel_code' => $item->channel_code,
                'product_id' => $product?->id,
                'product_code' => $product?->code,
                'product_name' => $product?->name,
                'product_desc' => $product?->desc,
                'product_is_halal' => $product?->is_halal,
                'product_is_healthier_choice' => $product?->is_healthier_choice,
                'product_nutri_grade' => $product?->nutri_grade,
                'product_sub_category' => $product?->category?->name,
                'product_volumn_weight' => $product?->measurement_value,
                'sequence' => $item->sequence,
                'thumbnail' => $thumbnailUrl,
                'server_price' => $serverPrice,
                'labels' => $product?->tagBindings->map(fn ($tb) => [
                    'id' => $tb->tag?->id,
                    'name' => $tb->tag?->name,
                ])->toArray() ?? [],
            ];

            if ($isSmart) {
                $data['welcome_sketch'] = \App\Services\Products\WelcomeSketch\ProductWelcomeSketchService::menuUrl(
                    $welcomeSketches->get($item->product_id)
                );
                $data['happy_hour'] = $happyHour[$item->product_id] ?? [];
                if ($placement = $basketLayout->placement($item->channel_code)) {
                    $data['slot_split'] = $placement['split'];
                    $data['slot_place'] = $placement['place'];
                }
            }
            if (isset($newUntil[(int) $item->product_id])) {
                $data['new_until'] = \App\Services\Menu\NewSkuBadge::wire($newUntil[(int) $item->product_id]);
            }
            if (array_key_exists((int) $item->product_id, $stockByProduct)) {
                $data['stock'] = $stockByProduct[(int) $item->product_id];
            }

            if ($product?->translated_names_json) {
                foreach ($product->translated_names_json as $lang => $value) {
                    $data['product_name_'.$value['id']] = $value['name'];
                }
            }

            $dataArr[] = $data;
        }

        return response()->json($dataArr, 200);
    }

    /**
     * The machine page's live price check (Brian, 2026-11-11): each channel's Ref Price as it is NOW, the price the
     * machine should hold, the price it last loaded, and when mark1 last told it to re-read. Read on opening the page
     * and polled while a change is on its way. Vend::find carries the operator scope, so another operator's machine
     * is a 404.
     */
    public function priceDelivery($id)
    {
        $vend = Vend::find($id);
        if (! $vend || ! \App\Services\Product\MachinePriceDelivery::applies($vend)) {
            abort(404);
        }

        return response()->json(app(\App\Services\Product\MachinePriceDelivery::class)->report($vend));
    }

    /**
     * "Send to machine again": the same re-read a Site RP change sends (settings + menu), for a machine that missed it
     * (offline at the time) or a person who wants to be sure.
     */
    public function pushPriceDelivery($id)
    {
        $vend = Vend::find($id);
        if (! $vend || ! \App\Services\Product\MachinePriceDelivery::applies($vend)) {
            abort(404);
        }
        app(\App\Services\VendPricingSourceService::class)->nudge($vend);

        return response()->json(app(\App\Services\Product\MachinePriceDelivery::class)->report($vend->fresh()));
    }

    /**
     * Smart-freezer planogram for the 2D basket overview.
     *
     * Unlike the vending ChannelOverview (which reads vend_channels telemetry
     * that a smart freezer never reports), this is "reverse" management: the
     * product mapping IS the source of truth. We return the basket layout plus
     * every mapped SKU with thumbnail/name so the UI can draw the six-basket
     * grid straight from the planogram, whether or not channel data ever lands.
     *
     * The smart-freezer APK never sends a CHANNEL frame (it treats CHANNEL purely
     * as a "re-pull your menu" nudge), so qty is mark1's own ledger
     * (FreezerStockLedger, 2026-09-30): set at Stock In, decremented per sale.
     * `has_stock_feed` is false only while the freezer has no vend_channels rows,
     * so the UI can label "no stock feed yet" instead of a dash on every cell.
     */
    public function smartPlanogram($id)
    {
        $vend = Vend::with([
            'productMapping.productMappingItems.product.thumbnail',
        ])->find($id, ['id', 'code', 'product_mapping_id', 'customer_id', 'machine_type', 'is_using_server_price']);

        if (! $vend || ! $vend->productMapping) {
            return response()->json([
                'is_smart' => false,
                'has_stock_feed' => false,
                'basket_layout' => [],
                'items' => [],
            ], 200);
        }

        $mapping = $vend->productMapping;

        $qtyByCode = $this->smartStockByChannelCode($vend->id);
        $mappingItems = $mapping->productMappingItems ?? collect();

        // What the machine charges (Brian, 2026-10-31: the popup shows balance / capacity and the price, and
        // its RP like every other machine's). A freezer always sells at the Site's RP (Vend::requiresServerPrice),
        // the same selling_prices row /menu sends as server_price; integer cents here, /100 only at display.
        $priceType = $vend->serverPriceType();
        $priceCents = $priceType
            ? SellingPrice::where('type', $priceType)
                ->whereIn('product_id', $mappingItems->pluck('product_id')->filter()->unique())
                ->get()
                ->mapWithKeys(fn ($price) => [$price->product_id => (int) $price->getRawOriginal('amount')])
            : collect();

        // Stock is per SKU on a freezer, so capacity is too: the sum over the SKU's codes (SkuPlanogram's rule),
        // each a mapping item's Real Capacity else the product's pieces per freezer slot. 0 = unmeasured.
        $machineType = $vend->machine_type ?: Vend::MACHINE_TYPE_SMART_FREEZER;
        $mappingItems->each->setRelation('productMapping', $mapping->withoutRelations());
        $capacityByProduct = $mappingItems->filter(fn ($item) => $item->product_id)
            ->groupBy('product_id')
            ->map(fn ($items) => $items->sum(fn ($item) => $item->effectiveCapacity($machineType)));

        $items = $mappingItems
            ->map(fn ($item) => $this->smartPlanogramItem($item, $qtyByCode, $priceCents, $capacityByProduct))
            ->sortBy('channel_code', SORT_NATURAL)
            ->values();

        return response()->json([
            'vend_code' => $vend->code,
            'is_smart' => (bool) $mapping->is_smart,
            'product_mapping_id' => $mapping->id,
            'product_mapping_name' => $mapping->name,
            'price_type' => $priceType,
            'has_stock_feed' => $qtyByCode->isNotEmpty(),
            'stock_updated_at' => $qtyByCode->max('updated_at'),
            'basket_layout' => $this->smartBasketLayout($mapping, $items),
            'items' => $items,
        ], 200);
    }

    /**
     * Live stock per numeric channel code for a smart vend.
     *
     * Deliberately NOT the `vendChannels` relation: that scopes to
     * `capacity > 0`, and a smart freezer's channels carry capacity 0 (no
     * physical spiral to size), so the relation returns nothing for exactly the
     * machines this endpoint serves. Duplicate rows per code exist on the pilot
     * units, so the most recently touched row wins.
     */
    private function smartStockByChannelCode(int $vendId): Collection
    {
        return VendChannel::query()
            ->where('vend_id', $vendId)
            ->orderBy('updated_at')
            ->get(['code', 'qty', 'capacity', 'updated_at'])
            ->keyBy(fn ($channel) => (int) $channel->code);
    }

    /**
     * One planogram slot: the mapping row plus whatever stock we know about it.
     */
    private function smartPlanogramItem(ProductMappingItem $item, Collection $qtyByCode, Collection $priceCents, Collection $capacityByProduct): array
    {
        $code = (string) $item->channel_code;
        $product = $item->product;
        $channel = $qtyByCode->get((int) $code);

        [$basket, $division] = $this->smartChannelPosition($code);

        return [
            'channel_code' => $code,
            'basket' => $basket,
            'division' => $division,
            'product_id' => $product?->id,
            'product_code' => $product?->code,
            'product_name' => $product?->name,
            'thumbnail' => $product?->thumbnail?->full_url,
            // Integer cents on the wire (estate rule: divide by 100 only at display): the Site's RP price, else
            // the mapping item's own server amount (getRawOriginal bypasses the model's dollars get-accessor).
            'price_cents' => $priceCents->get($product?->id) ?? $item->getRawOriginal('server_amount'),
            'qty' => $channel?->qty,
            'capacity' => ($capacityByProduct->get($product?->id) ?: $channel?->capacity) ?: null,
        ];
    }

    /**
     * Numeric code "<basket><division>": first digit = basket, remainder =
     * division (1-indexed). Single-digit legacy codes map to basket only.
     * Non-numeric codes have no place on the grid and return nulls.
     */
    private function smartChannelPosition(string $code): array
    {
        if (! ctype_digit($code)) {
            return [null, null];
        }

        return strlen($code) >= 2
            ? [(int) substr($code, 0, 1), (int) substr($code, 1)]
            : [(int) $code, 1];
    }

    /**
     * Basket/division shape to draw.
     *
     * The persisted `basket_layout_json` is the operator's intent, but it is
     * null on mappings created before the column landed — and the old 6×2
     * fallback then HID any slot in division 3+ (mapping 511's channel 13 was
     * invisible on vend 2009). So the layout is the union of the persisted
     * shape and the divisions actually occupied by mapped items: a bound slot
     * can never be dropped from the picture, whatever the stored layout says.
     * All six baskets are always emitted — the freezer face is fixed hardware.
     */
    private function smartBasketLayout(ProductMapping $mapping, Collection $items): array
    {
        $divisions = [];
        foreach (range(1, self::SMART_FREEZER_BASKETS) as $basket) {
            $divisions[$basket] = 1;
        }

        foreach (($mapping->basket_layout_json ?? []) as $entry) {
            $basket = (int) ($entry['basket'] ?? 0);
            if ($basket < 1) {
                continue;
            }
            $divisions[$basket] = max($divisions[$basket] ?? 1, (int) ($entry['divisions'] ?? 1));
        }

        foreach ($items as $item) {
            if (! $item['basket'] || ! $item['division']) {
                continue;
            }
            $divisions[$item['basket']] = max($divisions[$item['basket']] ?? 1, $item['division']);
        }

        ksort($divisions);
        $layout = FreezerBasketLayout::forMapping($mapping);

        // `groups` = two divisions sharing one physical slot (FreezerBasketLayout).
        return collect($divisions)
            ->map(fn ($count, $basket) => ['basket' => (int) $basket, 'divisions' => (int) $count, 'groups' => $layout->groups((int) $basket)])
            ->values()
            ->all();
    }

    public function getVendBannerImage($vendCode)
    {
        $imageArray = [];
        // Eager load apkSettings and images to avoid N+1 queries.
        // Select id only: nothing below reads a vends column directly (just the
        // apkSettings relation), so we skip vends' large JSON blobs. The eager
        // loads still resolve off vends.id.
        $vend = Vend::with(['apkSettings.images'])
            ->bareCode($vendCode)
            ->first(['id']);

        if ($vend && $vend->apkSettings->isNotEmpty()) { // Ensure vend exists and apkSettings is not empty
            $apkSetting = $vend->apkSettings->first(); // Use first() to avoid undefined index error

            if (! empty($apkSetting->images)) {
                foreach ($apkSetting->images as $image) {
                    $imageArray[] = [
                        'name' => $image->name,
                        'ext' => pathinfo($image->full_url, PATHINFO_EXTENSION),
                        'url' => $image->full_url,
                    ];
                }
            }
        }

        return response([
            'pictures' => $imageArray,
        ], 200);
    }

    public function getVendBannerVideo($vendCode)
    {
        $videoArray = [];
        // Only the apkSettings relation is read below (belongsToMany, keyed on
        // vends.id). Select id only so this per-poll lookup doesn't drag vends'
        // ~17 large JSON columns off disk. Same row, same relation, same output.
        $vend = Vend::bareCode($vendCode)->first(['id']);

        if ($vend && $vend->apkSettings->isNotEmpty()) {
            $apkSetting = $vend->apkSettings->first();

            if (! empty($apkSetting->videos)) {
                foreach ($apkSetting->videos as $video) {
                    $videoArray[] = [
                        'name' => $video->name,
                        'ext' => pathinfo($video->full_url, PATHINFO_EXTENSION),
                        'url' => $video->full_url,
                    ];
                }
            }
        }

        return response([
            'videos' => $videoArray,
        ], 200);
    }

    public function getVendCampaignImage($vendCode)
    {
        $imageArray = [];
        // Only the apkSettings relation is read below (belongsToMany, keyed on
        // vends.id). Select id only so this per-poll lookup doesn't drag vends'
        // ~17 large JSON columns off disk. Same row, same relation, same output.
        $vend = Vend::bareCode($vendCode)->first(['id']);

        if ($vend && $vend->apkSettings->isNotEmpty()) {
            $apkSetting = $vend->apkSettings->first();

            if (! empty($apkSetting->campaignImages)) {
                foreach ($apkSetting->campaignImages as $image) {
                    $imageArray[] = [
                        'name' => $image->name,
                        'ext' => pathinfo($image->full_url, PATHINFO_EXTENSION),
                        'url' => $image->full_url,
                    ];
                }
            }
        }

        return response([
            'pictures' => $imageArray,
        ], 200);
    }

    public function getVendCampaignVideo($vendCode)
    {
        $videoArray = [];
        // Only the apkSettings relation is read below (belongsToMany, keyed on
        // vends.id). Select id only so this per-poll lookup doesn't drag vends'
        // ~17 large JSON columns off disk. Same row, same relation, same output.
        $vend = Vend::bareCode($vendCode)->first(['id']);

        if ($vend && $vend->apkSettings->isNotEmpty()) {
            $apkSetting = $vend->apkSettings->first();

            if (! empty($apkSetting->campaignVideos)) {
                foreach ($apkSetting->campaignVideos as $video) {
                    $videoArray[] = [
                        'name' => $video->name,
                        'ext' => pathinfo($video->full_url, PATHINFO_EXTENSION),
                        'url' => $video->full_url,
                    ];
                }
            }
        }

        return response([
            'videos' => $videoArray,
        ], 200);
    }

    /**
     * The 300x300 JPEG a terminal shows for a product, made once per photo and kept.
     *
     * 2026-11-26 (outage): every request used to download the photo from Spaces and resize it.
     * When all ~224 boards re-read their menus at once (~13,000 requests), the 20 PHP workers
     * fell behind, boards gave up at 10 s and asked again, and mark1 stayed down for every user.
     * The key carries the photo's URL, so a new photo is a new key; a failed download is not kept.
     */
    private static function channelThumbnailJpeg(string $url): ?string
    {
        $key = 'vend-channel-thumbnail:v1:'.md5($url);
        $jpeg = Cache::get($key);
        if (is_string($jpeg) && $jpeg !== '') {
            return $jpeg;
        }
        // A photo that just failed is not fetched again for a minute (a broken link must not cost every request).
        if (Cache::has($key.':failed')) {
            return null;
        }

        // One worker makes it; the others wait up to 8 s for its result instead of each downloading the same photo.
        $make = function () use ($key, $url): ?string {
            $jpeg = Cache::get($key);
            if (is_string($jpeg) && $jpeg !== '') {
                return $jpeg;
            }

            // 5 s cap: a slow Spaces answer must not hold a PHP worker for the default 60 s.
            $source = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 5]]));
            try {
                if ($source === false || $source === '') {
                    throw new \RuntimeException('empty download');
                }
                $image = Image::read($source);
                $image->resize(300, 300);
                $jpeg = (string) $image->toJpeg();
            } catch (\Throwable $e) {
                Cache::put($key.':failed', true, now()->addMinute());

                return null;
            }

            // 7 days plus up to a day, so photos cached together do not all expire in the same minute.
            Cache::put($key, $jpeg, now()->addDays(7)->addSeconds(random_int(0, 86400)));

            return $jpeg;
        };

        try {
            return Cache::lock($key.':lock', 15)->block(8, $make);
        } catch (\Throwable $e) {
            return $make();
        }
    }

    public function getVendChannelThumnail($vendCode, $vendChannelCode)
    {
        $vendChannel = VendChannel::query()
            ->with('product.thumbnail')
            ->whereHas('vend', function ($query) use ($vendCode) {
                $query->bareCode($vendCode);
            })
            ->where('code', $vendChannelCode)
            ->first();

        if ($vendChannel) {
            if ($vendChannel->product && $vendChannel->product->thumbnail) {
                $jpeg = self::channelThumbnailJpeg($vendChannel->product->thumbnail->full_url);

                if ($jpeg !== null) {
                    // No Cache-Control: the URL is per CHANNEL, so a long max-age could keep a board on the old
                    // product's photo after a re-map (the board's own 24 h file check decides re-downloads).
                    return response($jpeg, 200)
                        ->header('Content-Type', 'image/jpeg');
                }
            }
        }

        // No product mapped on this channel, or the product has no thumbnail.
        // This used to `return false`, which Laravel renders as "200 OK,
        // text/html, 0 bytes" — so the terminal saw a successful response with an
        // undecodable body and logged an error-level decode failure on every
        // sync. 404 is the honest answer for "there is no image here".
        return response()->json([
            'error_code' => 404,
            'error_message' => 'Thumbnail not found',
        ], 404);
    }

    public function getVendParameters($vendCode, $apkVer = null)
    {
        // Real-time data - no caching (campaign settings need to be current)
        $campaignItems = [];
        $vend = Vend::bareCode($vendCode)->firstOrFail();
        $apkSetting = $vend->apkSettings()
            ->with([
                'campaignItems.tagBindings.tag',
                'campaigns.labelsX',
                'campaigns.labelsY',
            ])
            ->first();

        // 2026-10-14 (Brian): a Happy Hour machine with no UI Setting still gets the bear -
        // the schema defaults + enableWelcomeScene, never a partial payload (the APK writes every
        // field it receives). See HappyHourWelcomeFallback; every other unbound machine: 400.
        $fallbackParams = $apkSetting ? null : HappyHourWelcomeFallback::parametersFor($vend);
        if (! $apkSetting && $fallbackParams === null) {
            abort(response([
                'error_code' => 400,
                'error_message' => 'Parameters not found',
            ], 400));
        }

        // 2026-08-14: derived, not read from the manual vends.is_enable_grab_collection
        // flag. A machine can actually take Grab orders when it has an ACTIVE delivery
        // product mapping whose ref number is ACTIVE — that is what makes it reachable.
        //
        // Checked against 90 days of real orders before switching: of the 90 machines
        // with the manual flag set, only 52 satisfied this rule, and those 52 accounted
        // for 50 of the 52 machines that took any Grab order at all (922 orders). Of the
        // 38 the rule drops, just 3 had ever ordered and none since 2026-07-06 — their
        // mappings were already deactivated. So the flag was stale, not the rule.
        //
        // withoutGlobalScopes() is REQUIRED: DeliveryProductMappingVend carries
        // OperatorDeliveryProductMappingVendFilterScope, and this endpoint is called by
        // the terminal with no authenticated user, so the viewer scope would silently
        // match nothing and report every machine as Grab-disabled.
        $isGrabEnabled = \App\Models\DeliveryProductMappingVend::query()
            ->withoutGlobalScopes()
            ->where('vend_id', $vend->id)
            ->where('is_active', true)
            ->whereHas('deliveryPlatformRefNumber', function ($query) {
                $query->where('status', \App\Models\DeliveryPlatformRefNumber::STATUS_ACTIVE);
            })
            ->exists();

        $campaignItems = collect($apkSetting?->campaignItems ?? []);

        $campaignBindings = collect($apkSetting?->campaigns)->filter(function ($campaign) {
            return (bool) ($campaign->is_active ?? false);
        });

        $settingsParams = $fallbackParams ?? $apkSetting->settings_parameter_json ?? [];
        if (! is_array($settingsParams)) {
            $settingsParams = (array) $settingsParams;
        }

        // QtyTier campaigns are delivered as the legacy flat tier keys (all
        // APK versions execute those) and never inside campaigns[]. With no
        // QtyTier campaign bound this is a strict passthrough.
        $wireSerializer = app(CampaignWireSerializer::class);
        $settingsParams = $wireSerializer->applyQtyTierOverrides($settingsParams, $campaignBindings);
        $wireCampaigns = $wireSerializer->excludeQtyTier($campaignBindings);

        $data = [
            ...$settingsParams,
            'isGrabEnabled' => $isGrabEnabled ? 'true' : 'false',
            // 2026-08-21: per MACHINE, not per setting. The stored
            // selectedPricingSource is shared by every vend bound to this
            // setting, but "follow the Site's pricing" is a per-machine switch
            // (vends.is_using_server_price, set in Machine Settings / APK
            // Settings). The stored key stays in SCHEMA only so old rows
            // normalize and the wire stays schema-complete.
            'selectedPricingSource' => $vend->usesServerPrice() ? 'server' : 'machine',
            'companyUrl' => $settingsParams['company_url'] ?? null,
            'companyAddress' => $settingsParams['company_address'] ?? null,
            'companyName' => $settingsParams['companyName'] ?? null,
            'refundUrl' => $settingsParams['refund_url'] ?? null,
            'refundButtonWording' => $settingsParams['refund_button_wording'] ?? 'refund',
            'promoLabelItems' => $campaignItems->map(function ($campaignItem) {
                return [
                    'id' => isset($campaignItem->tagBindings[0]) ? $campaignItem->tagBindings[0]->tag->id : null,
                    'label' => isset($campaignItem->tagBindings[0]) ? $campaignItem->tagBindings[0]->tag->name : null,
                    'bundle_qty' => $campaignItem->qty,
                    'promo_type' => CampaignItem::PROMO_TYPE_MAPPINGS[$campaignItem->promo_type],
                    'value' => $campaignItem->value,
                ];
            }),
            'campaigns' => $wireCampaigns->map(function ($campaign) {
                return [
                    'bundle_qty' => $campaign->bundle_qty,
                    'id' => $campaign->id,
                    'label' => $campaign->name ?? $campaign->slug ?? (string) $campaign->id,
                    'labels_x' => collect($campaign->labelsX)->pluck('id')->values()->all(),
                    'labels_y' => collect($campaign->labelsY)->pluck('id')->values()->all(),
                    'promo_type' => $campaign->promo_type === 'Item' ? Campaign::TYPE_ITEM : $campaign->promo_type,
                    'slug' => $campaign->slug ?? $campaign->name ?? null,
                    'value' => $campaign->value,
                    'start_date' => optional($campaign->start_at)?->toDateString(),
                    'end_date' => optional($campaign->end_at)?->toDateString(),
                    'min_basket_value' => $campaign->min_basket_value,
                    'max_discount_value' => $campaign->max_discount_value,
                ];
            })->values(),
        ];

        // HID card payment / items per purchase set from ConnectVend for the machine's operator (Operator → Edit,
        // Brian 2026-12-15). Sent only when set: big board 334+ then follows it over its own Setting page; an older app
        // ignores both keys, so its own tick-boxes keep deciding there.
        if ($vend->operator_id) {
            $controls = app(\App\Services\Payment\OperatorPaymentMenu::class)->machineControls((int) $vend->operator_id);
            if ($controls['hid'] !== null) {
                $data['serverHidPay'] = $controls['hid'] === \App\Services\Payment\OperatorPaymentMenu::HID_ON ? 'true' : 'false';
            }
            if ($controls['cart_limit'] !== null) {
                $data['serverCartLimit'] = (string) $controls['cart_limit'];
            }
        }

        if (! $apkVer && $vend->apk_ver_json && isset($vend->apk_ver_json['apkver'])) {
            $apkVer = $vend->apk_ver_json['apkver'];
        }

        if ($apkVer && $apkVer >= 213) {
            unset($data['promoLabelItems']);
        }

        return $data;

        // return $vend->apkSettings[0]->settings_parameter_json;
    }

    /**
     * Resolve the "Refunded?" badge for a sales transaction row.
     *
     * Returns [type, reference] where:
     *   - type = 'manual' → a customer refund ticket paid out; show its reference.
     *   - type = 'auto'   → gateway auto-refund (is_refunded flag) or an
     *                       auto-resolved / Nayax-auto ticket; show "auto".
     *   - type = null     → not refunded.
     * Manual takes precedence over auto so a real payout is never masked.
     */
    private function resolveRefundBadge($record, $ticket): array
    {
        $isAutoTicket = $ticket && (
            $ticket->status === RefundTicket::STATUS_AUTO_RESOLVED
            || $ticket->refund_method === RefundTicket::METHOD_NAYAX_AUTO
        );

        // Manual (ticket-driven) refund actually paying out — show the reference.
        if ($ticket && ! $isAutoTicket) {
            return ['manual', $ticket->reference];
        }

        // Auto refund: gateway flag or an auto-resolved ticket.
        if ($record->is_refunded || $isAutoTicket) {
            return ['auto', $ticket?->reference];
        }

        return [null, null];
    }

    public function transactionIndex(Request $request)
    {
        $saleCode = DispenseVerdict::sqlSale('vend_channel_errors.code');

        if (! $request->has('operators')) {
            if (auth()->user()->operator->code == 'HIPL') {
                $request->merge([
                    'operators' => \App\Support\OperatorScope::defaultFilterIds(),
                ]);
            } else {
                $request->merge(['operators' => [auth()->user()->operator_id]]);
            }
        }
        $request->merge(['sortKey' => $request->sortKey ? $request->sortKey : 'transaction_datetime']);
        $request->merge(['sortBy' => $request->sortBy ? $request->sortBy : false]);
        $request->merge(['visited' => isset($request->visited) ? $request->visited : true]);

        $request->date_from = $request->date_from ? Carbon::parse($request->date_from)->setTimezone($this->getUserTimezone())->startOfDay() : Carbon::today()->setTimezone($this->getUserTimezone())->startOfDay();
        $request->date_to = $request->date_to ? Carbon::parse($request->date_to)->setTimezone($this->getUserTimezone())->endOfDay() : Carbon::today()->setTimezone($this->getUserTimezone())->endOfDay();
        $numberPerPage = $request->numberPerPage ? $request->numberPerPage : 50;
        $className = get_class(new Customer);

        // dd($request->all());

        $perPage = $numberPerPage === 'All' ? 10000 : $numberPerPage;
        $currentPage = LengthAwarePaginator::resolveCurrentPage();

        $baseQuery = VendTransaction::query()
            ->filterTransactionIndex($request);

        $totalTransactions = (clone $baseQuery)->count();

        // Deferred join: get the page's transaction IDs from the lightweight base
        // query first (operator + date filter + ORDER BY + LIMIT, no extra joins),
        // then fetch only those rows with the full join set.
        //
        // Without this, MySQL applies all 8 joins to every matching row before
        // limiting: O(all_rows × joins) → ~21 s for 2 700 rows.
        // With deferred join: ID fetch is O(all_rows via index), join fetch is
        // O(page_size × joins) → target <500 ms total.
        $pageIds = (clone $baseQuery)
            ->forPage($currentPage, $perPage)
            ->pluck('vend_transactions.id')
            ->all();

        if (empty($pageIds)) {
            $records = collect();
        } else {
            // Re-apply the same ORDER BY as the ID-fetch step.
            // FIELD(id, v1, v2, ...) was previously used here but degrades to
            // O(n²) comparisons when page size is large ("All" = 10 000 rows).
            // Since step B joins all the same tables, applying the same sort key
            // produces identical ordering with O(n log n) cost instead.
            //
            // NOTE: sort key must be table-qualified here because the join set
            // introduces columns with the same name (e.g. customers.code / products.code).
            $sortKey = $request->sortKey ?: 'transaction_datetime';
            // Map bare column names to their qualified form to avoid ambiguity.
            $qualifiedSortKey = match (true) {
                str_contains($sortKey, '.') || str_contains($sortKey, '->') => $sortKey,
                default => 'vend_transactions.'.$sortKey,
            };
            $sortDir = filter_var($request->sortBy, FILTER_VALIDATE_BOOLEAN) ? 'asc' : 'desc';

            $records = VendTransaction::query()
                ->with([
                    'vendTransactionItems.product',
                    // vendChannel deliberately NOT eager-loaded here.
                    // VendTransactionItemResource resolves the item's product via
                    // ProductAccess::itemProductId(), which only falls back to the
                    // channel when the item's OWN product_id is null - 0.56% of
                    // vend_transaction_items (83 rows in the last 90 days), so the
                    // lazy load is rare. Loading it would be worse: the resource
                    // emits whenLoaded('vendChannel'), so every item row would
                    // suddenly grow a VendChannelResource stub in the payload that
                    // no consumer reads.
                    'vendTransactionItems.vendChannelError',
                ])
                ->whereIn('vend_transactions.id', $pageIds)
                ->leftJoin('customers', 'customers.id', '=', 'vend_transactions.customer_id')
                ->leftJoin('operators', 'operators.id', '=', 'vend_transactions.operator_id')
                ->leftJoin('payment_methods', 'payment_methods.id', '=', 'vend_transactions.payment_method_id')
                ->leftJoin('products', 'products.id', '=', 'vend_transactions.product_id')
                // No vend_channels join: its amount / amount2 only fed the legacy P1/P2 "Price Type" column,
                // removed from this table 2026-10-24 (Brian: VMCs no longer set a P2 price).
                ->leftJoin('vend_channel_errors', 'vend_channel_errors.id', '=', 'vend_transactions.vend_channel_error_id')
                ->join('vends', 'vends.id', '=', 'vend_transactions.vend_id')
                ->leftJoin('vend_contracts', 'vend_contracts.id', '=', 'vends.vend_contract_id')
                ->leftJoin('vend_prefixes', 'vend_prefixes.id', '=', 'vend_transactions.vend_prefix_id')
                // "Settle Sync" for gateway rails: the gateway's own approve
                // callback is the settlement confirmation (card terminals use
                // card_settlement_synced_at from the uploaded report instead).
                // PK lookup per page row — bounded, same as the other joins here.
                ->leftJoin('payment_gateway_logs', 'payment_gateway_logs.id', '=', 'vend_transactions.payment_gateway_log_id')
                ->select(
                    'vend_transactions.id',
                    'vend_transactions.order_id',
                    'vend_transactions.transaction_datetime',
                    // Needed by the per-page card-terminal lookup below (which
                    // binding was on this machine on the day of the sale).
                    'vend_transactions.vend_id',
                    DB::raw(VendCode::sqlLabel().' AS vend_code'),
                    'vend_prefixes.name AS vend_prefix_name',
                    'customers.code AS customer_code',
                    'customers.name AS customer_name',
                    'customers.id AS customer_id',
                    'customers.person_id',
                    'customers.virtual_customer_prefix',
                    'customers.virtual_customer_code',
                    'operators.code AS operator_code',
                    'vend_transactions.vend_channel_code',
                    'products.code AS product_code',
                    'products.name AS product_name',
                    'vend_transactions.amount',
                    'payment_methods.name AS payment_method_name',
                    'vend_transactions.cashless_mfg',
                    'vend_channel_errors.desc AS vend_channel_error_desc',
                    'vend_channel_errors.code AS vend_channel_error_code',
                    'vend_contracts.name AS vend_contract_name',
                    'vend_transactions.interface_type',
                    'vend_transactions.is_multiple',
                    'vend_transactions.is_refunded',
                    'vend_transactions.auto_refund_source',
                    'vend_transactions.refund_request_id',
                    'vend_transactions.refund_request_reference',
                    'vend_transactions.refund_request_status',
                    'vend_transactions.refund_request_is_dropped',
                    'vend_transactions.is_payment_received',
                    // Payment Status / Dispense Status columns (App\Support\SaleStatus).
                    'vend_transactions.settlement_status',
                    // Why a row is PENDING: held for its camera-AI audit (FreezerSaleAudit), as
                    // opposed to waiting for its TRADE. Drives the pending Amount / Qty cells.
                    'vend_transactions.audit_pending_at',
                    'vend_transactions.is_found_in_transaction',
                    'vend_transactions.is_retained_credit_settlement',
                    'vend_transactions.qty',
                    'vend_transactions.success_qty',
                    'vend_transactions.card_settlement_synced_at',
                    // The reconciler's persisted verdict — drives the "NA in NETS" badge.
                    'vend_transactions.card_settlement_state',
                    'payment_methods.payment_gateway_id AS payment_method_gateway_id',
                    'payment_methods.code AS payment_method_code',
                    'payment_gateway_logs.status AS payment_gateway_log_status',
                    'payment_gateway_logs.approved_at AS payment_gateway_approved_at',
                    'vend_transactions.items_json',
                    'vend_transactions.meta_json',
                    'vend_transactions.vend_transaction_json',
                    'vend_transactions.label_json',
                    'vend_transactions.happy_hour_slot_id'
                )
                ->orderBy($qualifiedSortKey, $sortDir)
                ->get();
        }

        // Resolve labels in PHP to avoid expensive JSON_TABLE join per row
        $tagIds = $records->pluck('label_json')->flatten()->unique()->filter();
        $tagMap = Tag::whereIn('id', $tagIds)->orWhereIn('name', $tagIds)->get(['id', 'name', 'slug'])->keyBy('id');

        foreach ($records as $record) {
            $record->raw_label_json = $record->label_json;
            $record->label_json = collect($record->label_json)->map(function ($t) use ($tagMap) {
                $tag = $tagMap->get($t) ?? $tagMap->firstWhere('name', $t);

                return $tag ? ['id' => $tag->id, 'slug' => $tag->slug, 'name' => $tag->name] : $t;
            })->toArray();
        }

        // Refund badge source. Auto-refunds set vend_transactions.is_refunded;
        // manual (ticket-driven) refunds live on refund_tickets and never touch
        // that flag. Look up the current page's active refund tickets in one query
        // and attach a display label per row so the "Refunded?" column can show
        // "auto" vs the ticket reference (RF-xxxxxx). Per-page, so cost is bounded.
        // "Auto-refunded?" badge source. Auto-refunds set vend_transactions.is_refunded;
        // an auto-resolved / Nayax-auto ticket is the other signal. Look up only the
        // page's ACTIVE (paying-out) refund tickets in one bounded query for the badge.
        //
        // NOTE: the "Refund Request" column does NOT use this — it reads the
        // denormalised vend_transactions.refund_request_* columns (kept in sync by
        // RefundTicketObserver), so no per-page join is needed for it.
        $recordIds = $records->pluck('id')->filter()->unique()->all();
        $recordOrderIds = $records->pluck('order_id')->filter()->unique()->all();
        $refundTickets = collect();
        if (! empty($recordIds) || ! empty($recordOrderIds)) {
            $refundTickets = RefundTicket::query()
                ->whereIn('status', RefundTicket::ACTIVE_REFUND_STATUSES)
                ->where(function ($q) use ($recordIds, $recordOrderIds) {
                    if (! empty($recordIds)) {
                        $q->orWhereIn('vend_transaction_id', $recordIds);
                    }
                    if (! empty($recordOrderIds)) {
                        $q->orWhereIn('order_id', $recordOrderIds);
                    }
                })
                ->get(['id', 'reference', 'status', 'refund_method', 'vend_transaction_id', 'order_id']);
        }
        $ticketByTxn = $refundTickets->whereNotNull('vend_transaction_id')->keyBy('vend_transaction_id');
        $ticketByOrder = $refundTickets->filter(fn ($t) => filled($t->order_id))->keyBy('order_id');

        foreach ($records as $record) {
            $ticket = $ticketByTxn->get($record->id)
                ?? (filled($record->order_id) ? $ticketByOrder->get($record->order_id) : null);
            [$record->refund_type, $record->refund_reference] = $this->resolveRefundBadge($record, $ticket);
        }

        // "Auto refund" badge on the Payment Method cell: the flag of the card
        // terminal that was on this machine ON THE DAY OF THE SALE, so a
        // historical row shows the terminal that actually took the money
        // (bindings are effective-dated, terminals get swapped).
        // Per-page and bounded — two small queries for the page's machines, the
        // same shape as the refund badge above; the transactions query itself is
        // big enough without another correlated lookup.
        $cardRecords = $records->filter(fn ($r) => (int) ($r->payment_method_code ?? -1) === PaymentMethod::CODE_CARD_TERMINAL);
        if ($cardRecords->isNotEmpty()) {
            $bindings = CardTerminalBinding::query()
                ->whereIn('vend_id', $cardRecords->pluck('vend_id')->filter()->unique())
                ->orderByDesc('from_at')
                ->get(['vend_id', 'terminal_id', 'from_at', 'until_at']);
            $units = CardTerminalUnit::query()
                ->with('company:id,name')
                ->whereIn('terminal_id', $bindings->pluck('terminal_id')->unique())
                ->get(['terminal_id', 'card_terminal_id', 'batch', 'is_will_auto_refund'])
                ->keyBy('terminal_id');
            $bindingsByVend = $bindings->groupBy('vend_id');

            foreach ($cardRecords as $record) {
                // The terminal in force at the sale's own moment (a 14:30 swap
                // splits the day); latest from_at wins where rows overlap.
                $at = $record->transaction_datetime ? Carbon::parse($record->transaction_datetime) : null;
                $binding = $at === null ? null : ($bindingsByVend->get($record->vend_id) ?? collect())
                    ->first(fn ($b) => $b->coversAt($at));
                $unit = $binding ? $units->get($binding->terminal_id) : null;

                $record->card_terminal_unit_id = $unit?->terminal_id;
                $record->card_terminal_batch = $unit?->batch;
                $record->card_terminal_will_auto_refund = $unit?->willAutoRefund();
                // The terminal's SUPPLIER, which cashless_mfg cannot tell you: the
                // board reports "Nets" for every NETS-family reader, Auresys
                // included, and Auresys is the one the settlement report only
                // partly covers.
                $record->card_terminal_company = $unit?->company?->name;
            }
        }

        // "Settlement Date" column: the banking day this sale's money reaches
        // the bank, and the gateway it comes through. Derived, not stored — the
        // acquirer's schedule is a pure function of the matched report line's
        // OWN transaction date and its card type (Visa/Mastercard T+2 via DBS
        // Card Centre; NETS, FlashPay and the cross-border schemes T+1 via COS
        // or POS), so a corrected rule applies to every historical row at once.
        //
        // One bounded query for the page, like the terminal lookup above:
        // card_settlement_rows.matched_vend_transaction_id is UNIQUE across all
        // reports ever uploaded, so this is a PK-shaped lookup, and a reversal
        // line claims no sale (the purchase line keeps the claim) so only
        // purchase lines can land here.
        if ($cardRecords->isNotEmpty()) {
            $payoutResolver = app(SettlementPayoutResolver::class);

            $settlementLines = CardSettlementRow::query()
                ->join(
                    'card_settlement_reports',
                    'card_settlement_reports.id',
                    '=',
                    'card_settlement_rows.card_settlement_report_id'
                )
                ->whereIn(
                    'card_settlement_rows.matched_vend_transaction_id',
                    $cardRecords->pluck('id')->filter()->unique()->all()
                )
                ->get([
                    'card_settlement_rows.matched_vend_transaction_id',
                    'card_settlement_rows.product',
                    'card_settlement_rows.card_issuer',
                    'card_settlement_rows.transaction_date',
                    'card_settlement_reports.provider',
                ])
                ->keyBy('matched_vend_transaction_id');

            foreach ($cardRecords as $record) {
                $line = $settlementLines->get($record->id);
                $payout = $line === null ? null : $payoutResolver->for(
                    $line->provider,
                    $line->product,
                    $line->card_issuer,
                    $line->transaction_date,
                );

                $record->settlement_payout_date = $payout?->shortDate();
                $record->settlement_gateway = $payout?->gateway();
                $record->settlement_payout_note = $payout?->describe();
            }
        }

        // "AI Recognition" column: the AI check of each Smart Freezer sale's door session (and a
        // CityBox chiller's, when it has one). Two indexed lookups for the page — nothing is
        // stored on vend_transactions; see RecognitionBadges.
        $aiBadges = app(\App\Services\SmartFreezer\RecognitionBadges::class)->forSales($records);
        // Our own camera-5 recording of the same door session (smart_freezer_clips), shown in that
        // cell as a play link: one indexed lookup for the page, matched by SFREF like the badge.
        $doorClips = app(\App\Services\SmartFreezer\FreezerClipLinks::class)->forSales($records);
        foreach ($records as $record) {
            $record->ai_recognition = $aiBadges[$record->id] ?? null;
            $record->door_clips = $doorClips[$record->id] ?? null;
        }

        // "Happy Hour" badge in Price Type: the slot that priced the sale (single) or the line
        // (multiple), tagged at ingest by HappyHourSales. One slot lookup for the page.
        $hhSlotIds = $records->pluck('happy_hour_slot_id')
            ->merge($records->flatMap(fn ($r) => $r->vendTransactionItems->pluck('happy_hour_slot_id')));
        $hhBadges = app(\App\Services\HappyHour\HappyHourSales::class)->badges($hhSlotIds);
        foreach ($records as $record) {
            $record->happy_hour = $record->is_multiple ? null : ($hhBadges[$record->happy_hour_slot_id] ?? null);
            foreach ($record->vendTransactionItems as $item) {
                $item->happy_hour = $hhBadges[$item->happy_hour_slot_id] ?? null;
            }
        }

        // Label under Site: what the machine runs NOW (yellow HappyHour / pink UI campaign), as on
        // the Operation Dashboard. One lookup for the page's machines.
        $machineLabels = app(\App\Services\Sales\MachineCampaignLabels::class)->forVends($records->pluck('vend_id'));
        foreach ($records as $record) {
            $record->machine_campaigns = $machineLabels[$record->vend_id] ?? null;
        }

        // Per-item "Refund Request" badge placement for MULTIPLE-purchase
        // transactions. When a customer's refund request targets a specific SKU
        // (the wizard lets them pick which line item to refund), the ticket
        // records those selections as refund_ticket_items (vend_transaction_item_id
        // / vend_channel_code). In that case the badge belongs on the matching
        // vend_transaction_items row(s), not the parent header row. Single-purchase
        // transactions, and multi tickets with no per-item selection, keep the
        // header badge (refund_request_on_items stays false).
        //
        // Keyed off the already-denormalised vend_transactions.refund_request_id
        // so it needs only one bounded per-page lookup and touches no infra.
        $refundTicketIds = $records
            ->filter(fn ($r) => $r->is_multiple && filled($r->refund_request_id))
            ->pluck('refund_request_id')
            ->unique()
            ->values()
            ->all();

        $ticketItemsByTicket = collect();
        if (! empty($refundTicketIds)) {
            $ticketItemsByTicket = RefundTicketItem::query()
                ->whereIn('refund_ticket_id', $refundTicketIds)
                ->get(['refund_ticket_id', 'vend_transaction_item_id', 'vend_channel_code'])
                ->groupBy('refund_ticket_id');
        }

        foreach ($records as $record) {
            $record->refund_request_on_items = false;

            if (! $record->is_multiple || blank($record->refund_request_id)) {
                continue;
            }

            $ticketItems = $ticketItemsByTicket->get($record->refund_request_id);
            if (! $ticketItems || $ticketItems->isEmpty()) {
                continue; // no specific SKU selected -> leave badge on header
            }

            $targetItemIds = $ticketItems->pluck('vend_transaction_item_id')
                ->filter()->map(fn ($v) => (int) $v)->unique()->all();
            $targetChannelCodes = $ticketItems->pluck('vend_channel_code')
                ->filter()->map(fn ($v) => (string) $v)->unique()->all();

            $matched = false;
            foreach ($record->vendTransactionItems as $item) {
                $isTarget = in_array((int) $item->id, $targetItemIds, true)
                    || (filled($item->vend_channel_code)
                        && in_array((string) $item->vend_channel_code, $targetChannelCodes, true));

                if ($isTarget) {
                    $item->refund_request_id = $record->refund_request_id;
                    $item->refund_request_reference = $record->refund_request_reference;
                    $item->refund_request_status = $record->refund_request_status;
                    $item->refund_request_is_dropped = $record->refund_request_is_dropped;
                    $matched = true;
                }
            }

            // Only pull the badge off the header once it has a home on an item row.
            $record->refund_request_on_items = $matched;
        }

        $vendTransactions = new LengthAwarePaginator(
            $records,
            $totalTransactions,
            $perPage,
            $currentPage,
            [
                'path' => $request->url(),
                'query' => $request->query(),
            ]
        );

        // Pre-fetch testing vend IDs once (cached 1h) so the totals + item-totals
        // queries can filter with a cheap whereNotIn instead of an INNER JOIN on vends.
        // The JOIN forced MySQL to scan vends for every matching transaction row (~21k ops).
        $testingVendIds = Cache::remember('testing_vend_ids', 3600, fn () => DB::table('vends')->where('is_testing', true)->pluck('id')->map(fn ($v) => (int) $v)->all()
        );

        // Optimize: Split totals calculation into two queries to avoid expensive subquery join
        $totals = VendTransaction::query()
            ->leftJoin('payment_methods', 'payment_methods.id', '=', 'vend_transactions.payment_method_id')
            ->leftJoin('vend_channel_errors', 'vend_channel_errors.id', '=', 'vend_transactions.vend_channel_error_id')
            ->leftJoin('delivery_platform_orders', 'delivery_platform_orders.vend_transaction_id', '=', 'vend_transactions.id')
            ->filterTransactionIndex($request, true)
            ->when(! empty($testingVendIds), fn ($q) => $q->whereNotIn('vend_transactions.vend_id', $testingVendIds))
            // Unified transactions: exclude in-flight (PENDING) and voided
            // (REFUNDED) gateway rows from the sales card. Legacy + all non-gateway
            // rows are SETTLED (column default), so this is a no-op for them.
            ->where('vend_transactions.settlement_status', VendTransaction::SETTLEMENT_SETTLED)
            ->select([
                DB::raw('CAST(COUNT(CASE
                    WHEN '.$saleCode.' OR is_multiple = true
                    THEN 1 ELSE NULL END) AS SIGNED) AS success_count'),

                DB::raw('CAST(COUNT(CASE
                    WHEN '.$saleCode.' OR is_multiple = true
                    THEN 1 ELSE NULL END) AS SIGNED) AS success_payment_count'),

                DB::raw('COUNT(*) AS total_transaction_count'),

                DB::raw('ROUND(COUNT(CASE
                    WHEN '.$saleCode.' OR is_multiple = true
                    THEN 1 ELSE NULL END) * 100.0 / NULLIF(COUNT(*), 0), 2) AS success_payment_rate'),

                DB::raw('ROUND(COALESCE(SUM(CASE
                    WHEN '.$saleCode.' OR is_multiple = true
                    THEN vend_transactions.amount ELSE 0 END), 0), 2) AS success_amount'),

                DB::raw('ROUND(COALESCE(SUM(CASE
                    WHEN ('.$saleCode.' OR is_multiple = true)
                        AND delivery_platform_orders.id IS NULL
                        AND payment_methods.code = 0
                    THEN vend_transactions.amount ELSE 0 END), 0), 2) AS cash_amount'),

                DB::raw('ROUND(COALESCE(SUM(CASE
                    WHEN ('.$saleCode.' OR is_multiple = true)
                        AND delivery_platform_orders.id IS NULL
                        AND payment_methods.payment_gateway_id IS NULL
                        AND payment_methods.code > 0
                    THEN vend_transactions.amount ELSE 0 END), 0), 2) AS cashless_terminal_amount'),

                DB::raw('ROUND(COALESCE(SUM(CASE
                    WHEN ('.$saleCode.' OR is_multiple = true)
                        AND delivery_platform_orders.id IS NULL
                        AND payment_methods.payment_gateway_id IS NOT NULL
                    THEN vend_transactions.amount ELSE 0 END), 0), 2) AS qr_payment_amount'),

                DB::raw('CAST(COUNT(CASE
                    WHEN ('.$saleCode.' OR is_multiple = true)
                        AND delivery_platform_orders.id IS NULL
                        AND payment_methods.code = 0
                    THEN 1 ELSE NULL END) AS SIGNED) AS cash_count'),

                DB::raw('CAST(COUNT(CASE
                    WHEN ('.$saleCode.' OR is_multiple = true)
                        AND delivery_platform_orders.id IS NULL
                        AND payment_methods.payment_gateway_id IS NULL
                        AND payment_methods.code > 0
                    THEN 1 ELSE NULL END) AS SIGNED) AS cashless_terminal_count'),

                DB::raw('CAST(COUNT(CASE
                    WHEN ('.$saleCode.' OR is_multiple = true)
                        AND delivery_platform_orders.id IS NULL
                        AND payment_methods.payment_gateway_id IS NOT NULL
                    THEN 1 ELSE NULL END) AS SIGNED) AS qr_payment_count'),

                DB::raw('COUNT(*) AS total_count'),

                // Count of single items (where is_multiple = 0), excluding error codes #4 and #5
                DB::raw('CAST(SUM(CASE WHEN is_multiple = 0 AND (vend_channel_errors.code IS NULL OR vend_channel_errors.code NOT IN (4, 5)) THEN 1 ELSE 0 END) AS SIGNED) as single_qty'),
                // Count of successful single items
                DB::raw('CAST(SUM(CASE
                    WHEN is_multiple = 0 AND ('.$saleCode.')
                    THEN 1 ELSE 0 END) AS SIGNED) as success_single_qty'),

                DB::raw('ROUND(COUNT(CASE
                    WHEN '.$saleCode.' OR is_multiple = true
                    THEN 1 ELSE NULL END) * 100.0 / NULLIF(COUNT(*), 0), 2) AS success_count_rate'),

                DB::raw('CAST(COUNT(CASE
                    WHEN ('.$saleCode.' OR is_multiple = true)
                        AND delivery_platform_orders.id IS NOT NULL
                    THEN 1 ELSE NULL END) AS SIGNED) AS delivery_platform_success_count'),

                DB::raw('ROUND(COALESCE(SUM(CASE
                    WHEN ('.$saleCode.' OR is_multiple = true)
                        AND delivery_platform_orders.id IS NOT NULL
                    THEN vend_transactions.amount ELSE 0 END), 0), 2) AS delivery_platform_success_amount'),

                DB::raw('CAST(SUM(CASE
                    WHEN is_multiple = 1 AND delivery_platform_orders.id IS NOT NULL
                    THEN 1 ELSE 0 END) AS SIGNED) AS multiple_count_delivery_platform'),

                DB::raw('CAST(SUM(CASE
                    WHEN is_multiple = 1 AND delivery_platform_orders.id IS NULL
                    THEN 1 ELSE 0 END) AS SIGNED) AS multiple_count_machine'),

            ])
            ->first();

        // Calculate item totals for multiple transactions
        $itemTotals = VendTransaction::query()
            ->filterTransactionIndex($request, true)
            ->where('is_multiple', true)
            ->when(! empty($testingVendIds), fn ($q) => $q->whereNotIn('vend_transactions.vend_id', $testingVendIds))
            ->where('vend_transactions.settlement_status', VendTransaction::SETTLEMENT_SETTLED)
            ->leftJoin('vend_transaction_items', 'vend_transactions.id', '=', 'vend_transaction_items.vend_transaction_id')
            ->select([
                DB::raw('COUNT(CASE WHEN vend_transaction_items.id IS NOT NULL AND (vend_transaction_items.vend_channel_error_code IS NULL OR vend_transaction_items.vend_channel_error_code NOT IN (4, 5)) THEN 1 END) as total_items'),
                DB::raw('COUNT(CASE WHEN vend_transaction_items.id IS NOT NULL AND '.DispenseVerdict::sqlSale('vend_transaction_items.vend_channel_error_code').' THEN 1 END) as success_items'),
            ])
            ->first();

        // Merge results
        $totals->total_qty = $totals->single_qty + $itemTotals->total_items;
        $totals->success_total_qty = $totals->success_single_qty + $itemTotals->success_items;
        $totals->success_total_qty_rate = $totals->total_qty > 0 ? round($totals->success_total_qty * 100 / $totals->total_qty, 2) : 0;

        // ── Dispensed-but-unreported QR/PayNow revenue ──────────────────────
        // Some PayNow payments are approved (money received) and the machine
        // dispenses the item (is_dispensed = true), but the machine never
        // reports the completed transaction back via TRADE in VendDataService,
        // so no vend_transaction row is created. These sales are real but
        // invisible to the vend_transactions-based totals above. Product
        // decision: treat them as successful QR sales — add their amount to
        // both the QR Payment Gateway line and the Total Sales headline.
        //
        // Conditions mirror the /vends/payment-gateway-transactions filters:
        //   is_dispensed = true, no linked vend_transaction, status = APPROVE
        //   (status 2 = approved and NOT refunded(98)/declined(99)).
        // Scope matches this card: same operators + date window (+ machine /
        // customer when filtered) and the same testing-machine exclusion.
        // Only counted from PaymentGatewayLog::UNREPORTED_GATEWAY_CUTOFF onward
        // (default true) so periods before that date stay aligned with prior
        // accounting exports. Filters mirrored inside the scope so this headline
        // and the CSV export count exactly the same rows.
        //
        // "Access Product(s)": payment_gateway_logs has NO product_id - the
        // machine never told us what came out - so there is nothing to attribute
        // and nothing to filter on. Adding this to a restricted viewer's headline
        // credits them with revenue that is provably not theirs, and it shows up
        // as a Total Sales figure with ZERO matching rows in the grid below.
        // Omit it and report the omission, exactly as the CSV export does
        // (AppendsUnreportedGatewayCsvRows).
        $cardAllowedProductIds = ProductAccess::current();

        // The viewer's machines, by hand: payment_gateway_logs carries NO global
        // scope and scopeUnreportedDispensed applies request filters only, so a
        // machine-limited user's Total Sales would carry the WHOLE FLEET's
        // unreported gateway revenue (the Excel export and
        // AppendsUnreportedGatewayCsvRows do the same).
        $viewerVendAccess = VendAccess::current();

        $unreportedGatewayAmount = $cardAllowedProductIds !== null
            ? 0
            : PaymentGatewayLog::query()
                ->unreportedDispensed($request, $testingVendIds)
                ->tap(fn ($q) => $viewerVendAccess->constrain($q, 'payment_gateway_logs.vend_id'))
                ->sum('payment_gateway_logs.amount');

        // vend_transactions.amount is in minor units (cents); gateway log
        // amounts are in major units — scale up before merging.
        $currencyExponent = auth()->user()->operator?->country?->currency_exponent ?? 2;
        $unreportedGatewayMinor = (int) round(((float) $unreportedGatewayAmount) * pow(10, $currencyExponent));

        $totals->qr_payment_amount = (float) $totals->qr_payment_amount + $unreportedGatewayMinor;
        $totals->success_amount = (float) $totals->success_amount + $unreportedGatewayMinor;
        // ────────────────────────────────────────────────────────────────────

        // ── "Access Product(s)": attributed sales ────────────────────────────
        // A mixed basket is shown in FULL to anyone who owns one of its items,
        // so vend_transactions.amount above counts the other party's items too.
        // Compute the amount that actually belongs to the viewer's products and
        // ship both, so the card can state the difference instead of quietly
        // over-reporting. Unrestricted viewers get nulls and see no change.
        $totals->product_restricted = false;
        $totals->product_attributed_amount = null;
        $totals->product_excluded_amount = null;

        if ($cardAllowedProductIds !== null) {
            $totals->product_restricted = true;

            $attributedFilters = function ($query) use ($request, $testingVendIds) {
                return $query
                    ->filterTransactionIndex($request, true)
                    ->when(! empty($testingVendIds), fn ($q) => $q->whereNotIn('vend_transactions.vend_id', $testingVendIds))
                    ->where('vend_transactions.settlement_status', VendTransaction::SETTLEMENT_SETTLED)
                    // Mirror the success condition behind $totals->success_amount
                    // (the figure this card actually prints), or the two numbers
                    // are drawn from different populations.
                    ->leftJoin('vend_channel_errors as vce_card', 'vce_card.id', '=', 'vend_transactions.vend_channel_error_id')
                    ->where(function ($query) {
                        $query->whereIn('vce_card.code', DispenseVerdict::SALE_CODES)
                            ->orWhereNull('vce_card.code')
                            ->orWhere('vend_transactions.is_multiple', true);
                    });
            };

            // Singles: the whole row is the viewer's product by construction -
            // the access predicate only lets a single through when its own
            // (or its channel's) product is allowed.
            // is_multiple is nullable on older rows (ReportController guards the
            // same way). A NULL must count as a single, or it falls through BOTH
            // legs and the attributed total silently under-reports.
            $singleAttributed = (float) $attributedFilters(VendTransaction::query())
                ->where(function ($query) {
                    $query->where('vend_transactions.is_multiple', false)
                        ->orWhereNull('vend_transactions.is_multiple');
                })
                ->sum('vend_transactions.amount');

            // Multi: the viewer's own items, each at its share of what the customer paid. An item's own price is
            // the list price, so a voucher or Cash Back made the items add up to more than the sale.
            $basketIds = $attributedFilters(VendTransaction::query())
                ->where('vend_transactions.is_multiple', true)
                ->select('vend_transactions.id');
            $multiAttributed = (float) DB::table('vend_transaction_items as vti_card')
                ->joinSub(
                    BasketLineShare::query(fn ($q) => $q->whereIn('bls_vt.id', $basketIds)),
                    'share', 'share.item_id', '=', 'vti_card.id'
                )
                ->leftJoin('vend_channels as vc_card', 'vc_card.id', '=', 'vti_card.vend_channel_id')
                ->whereIn(DB::raw('COALESCE(vti_card.product_id, vc_card.product_id)'), $cardAllowedProductIds)
                ->sum('share.amount_share');

            $totals->product_attributed_amount = round($singleAttributed + $multiAttributed, 2);
            // success_amount, NOT total_amount: this method's aggregate row has no
            // total_amount column (that exists only on the daily-summary queries),
            // so reading it returned null and the banner always claimed 0 excluded.
            $totals->product_excluded_amount = round(
                max(0, (float) $totals->success_amount - $totals->product_attributed_amount),
                2
            );

            // NOTE: the card used to carry an "Excludes X of unreported gateway
            // revenue" line here, fed by a second PaymentGatewayLog sum. Removed
            // 2026-08-06 at brian's request — the figure is still correctly LEFT
            // OUT of the totals above (see $unreportedGatewayAmount, which stays 0
            // for a product-restricted viewer); only the explanatory line and its
            // extra query are gone.
        }
        // ────────────────────────────────────────────────────────────────────

        $latestExports = ExportJob::with('attachment')
            ->where('user_id', auth()->id())
            ->where('type', 'vend_transaction')
            ->latest()
            ->limit(5)
            ->get();

        // Cache metadata queries to reduce database load
        $ttl = 86400; // 24 hours
        $categories = Cache::remember('categories_'.$className, $ttl, fn () => CategoryResource::collection(
            Category::where('classname', $className)->orderBy('name')->get()
        )->resolve());

        $categoryGroups = Cache::remember('category_groups_'.$className, $ttl, fn () => CategoryGroupResource::collection(
            CategoryGroup::where('classname', $className)->orderBy('name')->get()
        )->resolve());

        $locationTypeOptions = Cache::remember('location_type_options', $ttl, fn () => LocationTypeResource::collection(
            LocationType::orderBy('sequence')->get()
        )->resolve());

        $operatorOptions = Cache::remember('operator_options_'.auth()->user()->operator_id, $ttl, fn () => OperatorResource::collection(
            Operator::orderBy('name')->get()
        )->resolve());

        $paymentMethods = Cache::remember('payment_methods', $ttl, fn () => PaymentMethodResource::collection(
            PaymentMethod::orderBy('name')->get()
        )->resolve());

        // "Campaign Label(s)" filter on the transaction page matches against
        // vend_transactions.label_json, which holds Product-scoped campaign
        // label IDs/names/slugs. Scope to App\Models\Product so Customer/Site
        // tags don't leak into this dropdown. Cache key bumped (…_product) so
        // any previously-cached all-tags payload is not reused.
        $tagOptions = Cache::remember('tag_options_product', $ttl, fn () => TagResource::collection(
            Tag::where('classname', \App\Models\Product::class)->orderBy('name')->get()
        )->resolve());

        $vendChannelErrors = Cache::remember('vend_channel_errors', $ttl, fn () => VendChannelErrorResource::collection(
            VendChannelError::orderBy('code')->get()
        )->resolve());

        $vendContractOptions = Cache::remember('vend_contract_options', $ttl, fn () => VendContractResource::collection(
            VendContract::orderBy('name')->get()
        )->resolve());

        $vendModelOptions = Cache::remember('vend_model_options', $ttl, fn () => VendModelResource::collection(
            VendModel::orderBy('name')->get()
        )->resolve());

        // Transaction filter: only list prefixes that still have at least
        // one Active machine — prefixes whose machines are all
        // inactive/testing should not clutter the dropdown.
        $vendPrefixOptions = Cache::remember('vend_prefix_options_active_'.auth()->user()->operator_id, $ttl, fn () => VendPrefixResource::collection(
            VendPrefix::hasActiveVends()->orderBy('name')->get()
        )->resolve());

        // Canonical card-terminal names (Nayax / Nets / Nets-Auresys / PAX /
        // MLS). The frontend uses these to synthesize per-terminal
        // "Credit Card (<name>)" entries inside the Payment Method dropdown
        // — the standalone Card Terminal filter was retired on 2026-05-16.
        $cardTerminalOptions = Cache::remember('card_terminal_options', $ttl, fn () => CardTerminal::orderBy('name')->pluck('name')->values()
        );

        return Inertia::render('Vend/Transaction', [
            'cardTerminalOptions' => ['data' => $cardTerminalOptions],
            'categories' => ['data' => $categories],
            'categoryGroups' => ['data' => $categoryGroups],
            'latestExports' => $latestExports,
            'locationTypeOptions' => ['data' => $locationTypeOptions],
            'operatorOptions' => ['data' => $operatorOptions],
            'paymentMethods' => ['data' => $paymentMethods],
            'vendTransactions' => VendTransactionResource::collection(
                $vendTransactions
            ),
            'tagOptions' => ['data' => $tagOptions],
            // Happy Hour is a campaign label too ("HH 30%"): its options sit beside the product labels.
            'happyHourLabelOptions' => \App\Support\Sales\CampaignLabelFilter::happyHourOptions(),
            'totals' => $totals,
            'vendChannelErrors' => ['data' => $vendChannelErrors],
            'vendContractOptions' => ['data' => $vendContractOptions],
            'vendModelOptions' => ['data' => $vendModelOptions],
            'vendPrefixOptions' => ['data' => $vendPrefixOptions],
        ]);
    }

    public function channelErrorLogsEmail()
    {
        $intervalHours = 24;
        $now = Carbon::now();
        $vendChannelErrorLogs = VendChannelErrorLog::with([
            'vendChannel',
            'vendChannel.vend',
            'vendChannelError',
        ])
            ->leftJoin('vend_channels', 'vend_channels.id', '=', 'vend_channel_error_logs.vend_channel_id')
            ->leftJoin('vends', 'vends.id', '=', 'vend_channels.vend_id')
            ->where('vend_channel_error_logs.created_at', '>=', $now->subHours($intervalHours))
            ->orderBy('vends.code')
            ->orderBy('vend_channel_error_logs.created_at')
            ->select('*', 'vend_channel_error_logs.created_at')
            ->get();

        Mail::to([
            'daniel.ma@happyice.com.sg',
            'kent@happyice.com.sg',
            'stephen@happyice.com.sg',
            'brianlee@happyice.com.my',
            'technician1@happyice.com.sg',
        ])
            ->send(new VendChannelErrorLogsMail($vendChannelErrorLogs, $intervalHours));
    }

    public function exportPaymentGatewayTransactionExcel(Request $request)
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
        $request->merge(['sortKey' => $request->sortKey ? $request->sortKey : 'approved_at']);
        $request->merge(['sortBy' => $request->sortBy ? $request->sortBy : false]);
        $request->merge([
            'date_from' => $request->date_from ? Carbon::parse($request->date_from)->setTimezone($this->getUserTimezone())->startOfDay() : Carbon::today()->setTimezone($this->getUserTimezone())->startOfDay(),
            'date_to' => $request->date_to ? Carbon::parse($request->date_to)->setTimezone($this->getUserTimezone())->endOfDay() : Carbon::today()->setTimezone($this->getUserTimezone())->endOfDay(),
        ]);

        $paymentGatewayLogs = PaymentGatewayLog::query()
            ->with([
                'operatorPaymentGateway.operator',
                'vend:id,code,code_prefix,customer_id,name,label_name,is_active,vend_prefix_id',
                'vend.customer',
                'vend.vendPrefix',
                'vendTransaction.vendChannelError',
            ])
            ->withinOperators(OperatorScope::salesCeiling(auth()->user()))
            ->filterIndex($request)
            ->where('status', '>=', PaymentGatewayLog::STATUS_APPROVE)
            ->get();

        return (new FastExcel($this->yieldOneByOne($paymentGatewayLogs)))->download('Payment_Gateway_Transactions_'.Carbon::now()->toDateTimeString().'.xlsx', function ($paymentGatewayLog) {
            return [
                'Ref ID' => $paymentGatewayLog->ref_id,
                'Paid At' => Carbon::parse($paymentGatewayLog->approved_at)->toDateTimeString(),
                'Order ID' => $paymentGatewayLog->order_id,
                'Dispensed?' => $paymentGatewayLog->is_dispensed ? 'Yes' : 'No',
                'Found in Transactions?' => $paymentGatewayLog->vendTransaction ? 'Yes' : 'No',
                'Machine ID' => $paymentGatewayLog->vend_code,
                'Machine Prefix' => $paymentGatewayLog->vend?->vendPrefix?->name,
                'Customer ID' => $paymentGatewayLog->vend?->customer ? $paymentGatewayLog->vend->customer->id + 20000 : null,
                'Customer Name' => $paymentGatewayLog->vend?->customer?->name,
                'Operator' => $paymentGatewayLog->operatorPaymentGateway?->operator?->name,
                'Amount' => $paymentGatewayLog->amount,
                'Payment Method' => $paymentGatewayLog->method,
                'Refunded?' => $paymentGatewayLog->status == '98' ? 'Yes' : 'No',
                'Error(s)' => $paymentGatewayLog->vendTransaction?->vendChannelError?->desc,
                'QR Ref ID' => $paymentGatewayLog->qr_ref_id,
            ];
        });
    }

    public function exportTransactionCsv(Request $request)
    {
        $filenameBase = 'vend_transactions_'.now()->format('Ymd_His');
        $user = auth()->user();

        $job = ExportJob::create([
            'user_id' => $user->id,
            'type' => 'vend_transaction',
            'status' => 'pending',
            'filename' => $filenameBase,
        ]);
        // dd($request->all());

        // Lightweight ID-only query — same filters, no heavy SELECT columns.
        // Ordering by vend_transactions.id (PK) is index-only and avoids the
        // slow transaction_datetime sort on a large range.
        $userVendAccess = VendAccess::forUser($user);

        // "Access Product(s)": resolve ONCE here and hand the set to the jobs.
        // auth() is empty inside a queue worker so the global scope cannot fire
        // there, and resolving once means a pivot edit mid-export cannot make
        // two chunks disagree. $idQuery below runs under auth, so it already
        // picks the same predicate up from ProductAccessTransactionScope - do
        // NOT also apply it by hand here, or the chunk ID boundaries would be
        // computed with the predicate applied twice.
        $allowedProductIds = ProductAccess::current();

        // "Transaction Access From", resolved here for the same reason: the two
        // export jobs run in a worker where auth() is empty. $idQuery below runs
        // under auth so TransactionAccessScope already narrowed the chunk
        // boundaries - do NOT apply it to $idQuery by hand as well.
        $transactionAccessFrom = TransactionAccess::current();

        // Operator ceiling for the jobs, where every operator scope is off. Here the global scope
        // on VendTransaction gives the same answer; applied anyway, so boundaries match the jobs.
        $operatorCeiling = OperatorScope::salesCeiling($user);

        // Align with the aggregate cards (transactionIndex totals): only settled
        // sales and no testing machines. Must match the filters inside the
        // export jobs so row counts / chunk ID boundaries stay consistent.
        $testingVendIds = Cache::remember('testing_vend_ids', 3600, fn () => DB::table('vends')->where('is_testing', true)->pluck('id')->map(fn ($v) => (int) $v)->all()
        );

        $idQuery = VendTransaction::query()
            ->select('vend_transactions.id')
            ->leftJoin('customers', 'customers.id', '=', 'vend_transactions.customer_id')
            ->leftJoin('location_types', 'location_types.id', '=', 'customers.location_type_id')
            ->join('vends', 'vends.id', '=', 'vend_transactions.vend_id')
            ->leftJoin('operators', 'operators.id', '=', 'vend_transactions.operator_id')
            ->leftJoin('payment_methods', 'payment_methods.id', '=', 'vend_transactions.payment_method_id')
            ->leftJoin('products', 'products.id', '=', 'vend_transactions.product_id')
            ->leftJoin('unit_costs', 'unit_costs.id', '=', 'vend_transactions.unit_cost_id')
            ->leftJoin('vend_channels', 'vend_channels.id', '=', 'vend_transactions.vend_channel_id')
            ->leftJoin('vend_channel_errors', 'vend_channel_errors.id', '=', 'vend_transactions.vend_channel_error_id')
            ->leftJoin('vend_prefixes', 'vend_prefixes.id', '=', 'vends.vend_prefix_id')
            ->tap(fn ($query) => $userVendAccess->constrain($query, 'vend_transactions.vend_id'))
            ->whereIn('vend_transactions.operator_id', $operatorCeiling)
            ->filterTransactionIndex($request, true) // skip sort — we impose our own
            ->where('vend_transactions.settlement_status', VendTransaction::SETTLEMENT_SETTLED)
            ->when(! empty($testingVendIds), fn ($q) => $q->whereNotIn('vend_transactions.vend_id', $testingVendIds))
            ->orderBy('vend_transactions.id');

        // Collect IDs in order to determine per-chunk keyset boundaries.
        // For 2-week windows this is well within memory limits (a few MB of ints).
        $allIds = $idQuery->pluck('vend_transactions.id');
        $totalRows = $allIds->count();
        $chunkSize = 20000;

        if ($totalRows <= $chunkSize) {
            // ✅ Small export — dispatch single job (already uses cursor-safe chunk())
            ExportVendTransactionCsv::dispatch($job->id, $request->all(), $user->id, $allowedProductIds, $transactionAccessFrom, $operatorCeiling);
        } else {
            // ✅ Large export — split by ID boundaries so each job uses whereBetween,
            //    never OFFSET. This avoids the MySQL scan-and-discard problem AND the
            //    bug where Laravel's chunk() internally overrides skip/take via forPage().
            $chunks = $allIds->chunk($chunkSize);

            foreach ($chunks as $i => $chunkIds) {
                ExportJobChunk::create([
                    'export_job_id' => $job->id,
                    'chunk_index' => $i,
                    'status' => 'pending',
                ]);

                ExportVendTransactionCsvChunk::dispatch(
                    $job->id,
                    $request->all(),
                    $user->id,
                    $i,
                    $chunkSize,
                    $chunkIds->first(), // minId — keyset lower bound
                    $chunkIds->last(),  // maxId — keyset upper bound
                    $allowedProductIds, // product allow-list (null = unrestricted)
                    $transactionAccessFrom, // earliest visible date (null = unrestricted)
                    $operatorCeiling, // operators the viewer may export ([] = none)
                );
            }
        }

        return back()->with('message', __('Export started! You can check it later in the export list.'));
    }

    public function exportTransactionExcel(Request $request)
    {
        // "Access Product(s)": row selection is already handled by
        // ProductAccessTransactionScope (this runs under auth, unlike the queued
        // CSV jobs). This set is only used to blank Unit Cost cells for products
        // the viewer may not access, and to drop the product-less unreported
        // gateway rows. null = unrestricted.
        $excelAllowedProductIds = ProductAccess::current();

        // Mirror transactionIndex()'s operator scoping. scopeFilterTransactionIndex
        // only scopes inside when($request->operators), so a missing param means
        // NO operator filter at all -- without this the export returns every
        // operator's transactions regardless of who asked for it.
        if (! $request->has('operators')) {
            if (auth()->user()->operator->code == 'HIPL') {
                $request->merge([
                    'operators' => \App\Support\OperatorScope::defaultFilterIds(),
                ]);
            } else {
                $request->merge(['operators' => [auth()->user()->operator_id]]);
            }
        }

        $request->merge(['sortKey' => $request->sortKey ?? 'transaction_datetime']);
        $request->merge(['sortBy' => $request->sortBy ?? false]);

        $timezone = config('app.timezone');
        $request->date_from = $request->date_from
            ? Carbon::parse($request->date_from)->setTimezone($timezone)->startOfDay()
            : Carbon::today()->setTimezone($timezone)->startOfDay();

        $request->date_to = $request->date_to
            ? Carbon::parse($request->date_to)->setTimezone($timezone)->endOfDay()
            : Carbon::today()->setTimezone($timezone)->endOfDay();

        $data = [];

        // Align with the aggregate cards (transactionIndex totals): only settled
        // sales and no testing machines, so the exported Amount total tallies
        // with the dashboard "Total Sales".
        $testingVendIds = Cache::remember('testing_vend_ids', 3600, fn () => DB::table('vends')->where('is_testing', true)->pluck('id')->map(fn ($v) => (int) $v)->all()
        );

        VendTransaction::query()
            ->with([
                // product_id: fallback for ProductAccess::itemProductId().
                'vendTransactionItems.vendChannel:id,code,amount,product_id',
                // Product scope deliberately LEFT ON. This export runs
                // synchronously under auth (unlike the queued CSV jobs, where the
                // scope is inert), so it nulls a foreign product's relation for
                // free - which is now the SAME outcome the $itemAllowed guard
                // below produces. Two independent masks, not one: if the guard
                // were ever wrong, the scope still blanks the cells.
                'vendTransactionItems.product:id,code,name',
                'vendTransactionItems.unitCost:id,cost',
                'vendTransactionItems.vendChannelError:id,code,desc',
                // For "Dispense Attempted?" — mirrors the Payment Gateway
                // Transactions page (payment_gateway_logs.is_dispensed).
                'paymentGatewayLog:id,is_dispensed',
            ])
            ->leftJoin('customers', 'customers.id', '=', 'vend_transactions.customer_id')
            ->join('vends', 'vends.id', '=', 'vend_transactions.vend_id')
            ->leftJoin('location_types', 'location_types.id', '=', 'customers.location_type_id')
            ->leftJoin('operators', 'operators.id', '=', 'vend_transactions.operator_id')
            ->leftJoin('payment_methods', 'payment_methods.id', '=', 'vend_transactions.payment_method_id')
            ->leftJoin('products', 'products.id', '=', 'vend_transactions.product_id')
            ->leftJoin('unit_costs', 'unit_costs.id', '=', 'vend_transactions.unit_cost_id')
            ->leftJoin('vend_channels', 'vend_channels.id', '=', 'vend_transactions.vend_channel_id')
            ->leftJoin('vend_channel_errors', 'vend_channel_errors.id', '=', 'vend_transactions.vend_channel_error_id')
            ->leftJoin('vend_prefixes', 'vend_prefixes.id', '=', 'vends.vend_prefix_id')
            ->filterTransactionIndex($request)
            ->where('vend_transactions.settlement_status', VendTransaction::SETTLEMENT_SETTLED)
            ->when(! empty($testingVendIds), fn ($q) => $q->whereNotIn('vend_transactions.vend_id', $testingVendIds))
            ->select([
                'vend_transactions.*',
                DB::raw(VendCode::sqlLabel().' AS vend_code'), // "C6001" for a CityBox chiller
                'vends.name AS vend_name',
                'vend_prefixes.name AS vend_prefix_name',
                'customers.id AS customer_id',
                'customers.code AS customer_code',
                'customers.name AS customer_name',
                'customers.person_id',
                'customers.virtual_customer_code',
                'location_types.name AS location_type_name',
                'operators.code AS operator_code',
                'products.code AS product_code',
                'products.name AS product_name',
                'payment_methods.name AS payment_method_name',
                'unit_costs.cost',
                'vend_channels.product_id AS vend_channel_product_id',
                'vend_channels.amount AS vend_channel_amount',
                'vend_channels.amount2 AS vend_channel_amount2',
                'vend_channel_errors.desc AS vend_channel_error_desc',
                'vend_channel_errors.code AS vend_channel_error_code',
                DB::raw('vend_transactions.label_json AS label_ids_json'),
                'vend_transactions.happy_hour_slot_id',
            ])
            ->chunk(500, function ($transactions) use (&$data, $excelAllowedProductIds) {
                // Happy Hour is a campaign label too: "HH 30%" per slot, one query per chunk.
                $hhLabels = \App\Support\Sales\CampaignLabelFilter::happyHourLabels($transactions->pluck('happy_hour_slot_id'));

                // 1) Collect all tag IDs used in this chunk
                $tagIds = $transactions->pluck('label_ids_json')
                    ->filter()
                    ->flatMap(function ($val) {
                        if (is_array($val)) {
                            return $val;
                        }
                        $arr = json_decode($val, true);

                        return is_array($arr) ? $arr : [];
                    })
                    ->unique()
                    ->values();

                // 2) Fetch once, key by id
                $tagMap = Tag::whereIn('id', $tagIds)
                    ->get(['id', 'name', 'slug'])
                    ->keyBy('id');

                foreach ($transactions as $txn) {
                    // normalize txn's label IDs
                    $ids = is_array($txn->label_ids_json)
                        ? $txn->label_ids_json
                        : (json_decode($txn->label_ids_json, true) ?: []);

                    // 3) Build label string (use name -> slug -> id)
                    $labelStr = collect($ids)->map(function ($id) use ($tagMap) {
                        $t = $tagMap->get($id);

                        return $t->name ?? $t->slug ?? (string) $id;
                    })->implode(', ');
                    if (isset($hhLabels[(int) $txn->happy_hour_slot_id])) {
                        $labelStr = implode(', ', array_filter([$hhLabels[(int) $txn->happy_hour_slot_id], $labelStr]));
                    }

                    $txn_json = is_array($txn->vend_transaction_json) ? $txn->vend_transaction_json : json_decode($txn->vend_transaction_json, true);
                    $main_amount = $txn->amount / 100;

                    $multipleBreakdown = $txn->is_multiple
                        ? ($txn->amount - $txn->vendTransactionItems->sum(fn ($item) => $item->vendChannel?->amount ?? 0)) / 100
                        : $main_amount;

                    // 4) Put labels into the main row (keep item rows empty or repeat, your choice)
                    $data[] = [
                        'order_id' => $txn->order_id,
                        'transaction_datetime' => \Carbon\Carbon::parse($txn->transaction_datetime)->toDateTimeString(),
                        'machine_id' => $txn->vend_code ?? '',
                        'machine_prefix' => $txn->vend_prefix_name ?? '',
                        'customer_id' => $txn->customer_id + 20000,
                        'customer_code' => $txn->customer_id + 20000,
                        'customer_name' => $txn->customer_name,
                        'channel' => $txn->vend_channel_code ?? '',
                        'product_code' => $txn->product_code,
                        'product_name' => $txn->product_name,
                        'price_type' => $txn->vend_channel_amount == $txn->amount ? 'P1' : ($txn->vend_channel_amount2 == $txn->amount ? 'P2' : ''),
                        'amount' => $main_amount,
                        'amount_breakdown' => $multipleBreakdown,
                        'unit_cost' => ProductAccess::allows($excelAllowedProductIds, $txn->product_id ?: $txn->vend_channel_product_id)
                            ? ($txn->cost ? $txn->cost / 100 : '')
                            : '',
                        'payment_method' => $txn->payment_method_name,
                        'error_code' => $txn->vend_channel_error_code,
                        'location_type' => $txn->location_type_name,
                        'operator' => $txn->operator_code,
                        'is_successful' => in_array($txn->vend_channel_error_code, [null, 0, 6]) ? 'Successful' : 'Unsuccessful',
                        'is_refunded' => $txn->is_refunded ? 'Yes' : '',
                        'is_multiple' => $txn->is_multiple ? 'Yes' : 'No',
                        'multiple_qty' => $txn->is_multiple ? $txn->vendTransactionItems->count() : 1,
                        'txn_src' => $txn->interface_type,
                        'member_id' => $txn_json['dcvend_user_id'] ?? '',
                        'hid_card_id' => $txn->meta_json['hid_card_id'] ?? '',
                        'voucher' => isset($txn->meta_json['vouchers']) ? $txn->meta_json['vouchers'][0]['code'] : '',
                        'labels' => $labelStr, // 👈 add this column
                        'dispense_attempted' => $txn->paymentGatewayLog
                            ? ($txn->paymentGatewayLog->is_dispensed ? 'Yes' : 'No')
                            : '',
                        'refund_request' => $txn->refund_request_reference ?? '',
                        'refund_status' => $txn->refund_request_status ?? '',
                        ...\App\Support\Sales\CashBackExportCells::keyed($txn->meta_json),
                    ];

                    foreach ($txn->vendTransactionItems as $item) {
                        // "Access Product(s)": mirrors the two CSV jobs and the
                        // on-screen table - the item row stays so the basket still
                        // reconciles, but a foreign product's identity and money go.
                        $itemAllowed = ProductAccess::allowsItem($excelAllowedProductIds, $item);

                        $data[] = [
                            'order_id' => $txn->order_id,
                            'transaction_datetime' => \Carbon\Carbon::parse($txn->transaction_datetime)->toDateTimeString(),
                            'machine_id' => $txn->vend_code ?? '',
                            'machine_prefix' => $txn->vend_prefix_name ?? '',
                            'customer_id' => $txn->customer_id + 20000,
                            'customer_code' => $txn->customer_id + 20000,
                            'customer_name' => $txn->customer_name,
                            // Channel stays: it is the machine slot, not a product.
                            'channel' => (int) $item->vend_channel_code,
                            'product_code' => $itemAllowed ? ($item->product->code ?? '') : '',
                            'product_name' => $itemAllowed ? ($item->product->name ?? '') : '',
                            'price_type' => $itemAllowed ? 'P1' : '',
                            'amount' => '',
                            'amount_breakdown' => $itemAllowed
                                ? ($item->vendChannel ? $item->vendChannel->amount / 100 : '')
                                : '',
                            'unit_cost' => $itemAllowed
                                ? ($item->unitCost ? $item->unitCost->cost : '')
                                : '',
                            'payment_method' => $txn->payment_method_name,
                            'error_code' => $item->vendChannelError->code ?? '',
                            'location_type' => $txn->location_type_name,
                            'operator' => $txn->operator_code,
                            'is_successful' => in_array($item->vendChannelError->code ?? null, [null, 0, 6]) ? 'Successful' : 'Unsuccessful',
                            'is_refunded' => '',
                            'is_multiple' => $txn->is_multiple ? 'Yes' : 'No',
                            'multiple_qty' => 0,
                            'txn_src' => $txn->interface_type,
                            'member_id' => $txn_json['dcvend_user_id'] ?? '',
                            // hid_card_id + voucher were missing here, which shifted
                            // the item row's later columns left under the wrong
                            // headers — every row must carry identical keys for
                            // FastExcel to align them. Blank because they're
                            // transaction-level (shown on the parent row).
                            'hid_card_id' => '',
                            'voucher' => '',
                            'labels' => '', // or $labelStr if you want to repeat per item row
                            'dispense_attempted' => $txn->paymentGatewayLog
                                ? ($txn->paymentGatewayLog->is_dispensed ? 'Yes' : 'No')
                                : '',
                            'refund_request' => '',
                            'refund_status' => '',
                            ...\App\Support\Sales\CashBackExportCells::blankKeyed(), // on the parent row
                        ];
                    }
                }
            });

        // Append dispensed-but-unreported gateway revenue so the Excel total
        // tallies with the dashboard "Total Sales" from the cutoff onward —
        // same rows the CSV export appends via AppendsUnreportedGatewayCsvRows.
        //
        // "Access Product(s)": these rows carry no product (payment_gateway_logs
        // has no product_id), so a restricted export omits them rather than
        // crediting a partner with revenue that is provably not theirs. Mirrors
        // AppendsUnreportedGatewayCsvRows.
        $excelViewerVendAccess = VendAccess::current();

        PaymentGatewayLog::query()
            ->when($excelAllowedProductIds !== null, fn ($q) => $q->whereRaw('1 = 0'))
            ->tap(fn ($q) => $excelViewerVendAccess->constrain($q, 'payment_gateway_logs.vend_id'))
            ->with(['vend:id,code,code_prefix', 'operatorPaymentGateway.operator:id,code'])
            ->unreportedDispensed($request, $testingVendIds)
            ->orderBy('payment_gateway_logs.approved_at')
            ->chunk(500, function ($logs) use (&$data) {
                foreach ($logs as $log) {
                    $amount = (float) $log->amount; // already in major units

                    $data[] = [
                        'order_id' => $log->order_id,
                        'transaction_datetime' => $log->approved_at ? $log->approved_at->toDateTimeString() : '',
                        'machine_id' => $log->vend?->codeLabel() ?: ($log->vend_code ?? ''),
                        'machine_prefix' => '',
                        'customer_id' => '',
                        'customer_code' => '',
                        'customer_name' => '',
                        'channel' => '',
                        'product_code' => '',
                        'product_name' => 'Unreported Gateway Revenue',
                        'price_type' => '',
                        'amount' => $amount,
                        'amount_breakdown' => $amount,
                        'unit_cost' => '',
                        'payment_method' => $log->method ?: 'Payment Gateway',
                        'error_code' => '',
                        'location_type' => '',
                        'operator' => $log->operatorPaymentGateway->operator->code ?? '',
                        'is_successful' => 'Unreported Gateway',
                        'is_refunded' => '',
                        'is_multiple' => 'No',
                        'multiple_qty' => 1,
                        'txn_src' => $log->txn_src ?? '',
                        'member_id' => '',
                        'hid_card_id' => '',
                        'voucher' => '',
                        'labels' => '',
                        'dispense_attempted' => 'Yes', // unreportedDispensed => is_dispensed=true
                        'refund_request' => '',
                        'refund_status' => '',
                        ...\App\Support\Sales\CashBackExportCells::blankKeyed(),
                    ];
                }
            });

        return (new FastExcel(collect($data)))
            ->download('Vend_transactions_'.now()->format('Ymd_His').'.xlsx');
    }

    public function exportVendSnapshotExcel($vendSnapshotId)
    {
        $vendSnapshot = VendSnapshot::findOrFail($vendSnapshotId);
        $vendTransactions = $vendSnapshot->vendTransactions;

        return (new FastExcel($this->yieldOneByOne($vendTransactions)))->download('Vend_transactions_'.Carbon::now()->toDateTimeString().'.xlsx', function ($vendTransaction) {
            return [
                'Order ID' => $vendTransaction->order_id,
                'Transaction Datetime' => Carbon::parse($vendTransaction->transaction_datetime)->toDateTimeString(),
                'Machine ID' => $vendTransaction->vend?->codeLabel(),
                'Customer ID' => $vendTransaction->customer ? $vendTransaction->customer->id + 20000 : '',
                'Customer Name' => $vendTransaction->customer_id ? $vendTransaction->customer->name : '',
                'Channel' => $vendTransaction->vend_channel_code,
                'Product Code' => $vendTransaction->product()->exists() ?
                    $vendTransaction->product->code :
                    '',
                'Product Name' => $vendTransaction->product()->exists() ?
                    $vendTransaction->product->name :
                    '',
                'Amount' => $vendTransaction->amount / 100,
                'Sales (before GST)' => $vendTransaction->revenue / 100,
                'Unit Cost' => $vendTransaction->unitCost()->exists() ?
                    $vendTransaction->unitCost->cost / 100 :
                    '',
                'Payment Method' => $vendTransaction->paymentMethod ? $vendTransaction->paymentMethod->name : '',
                'Error' => $vendTransaction->vend_transaction_json &&
                    $vendTransaction->vend_transaction_json['SErr'] ?
                    $vendTransaction->vend_transaction_json['SErr'] :
                    ($vendTransaction->vendChannelError && $vendTransaction->vendChannelError->code ?? ''),
            ];
        });
    }

    public function latestExports()
    {
        return ExportJob::with('attachment')
            ->where('user_id', auth()->id())
            ->where('type', 'vend_transaction')
            ->latest()
            ->limit(5)
            ->get();
    }

    private function yieldOneByOne($items)
    {
        foreach ($items as $item) {
            yield $item;
        }
    }

    public function create(Request $request)
    {
        $request->validate([
            'code' => 'required|unique:vends',
        ]);

        $vend = Vend::create([
            'begin_date' => $request->begin_date,
            'code' => $request->code,
            'name' => $request->name,
            'private_key' => $request->private_key,
            'settings_parameter_json' => [
                'buy1free1X' => 0,
                'buy1free1Y' => 0,
                'buy2free1X' => 1,
                'buy2free1Y' => 0,
                'bundleEndDate' => null,
                'bundleStartDate' => null,
                'dcvendFreePlanPromoValue' => 15,
                'dcvendGoldPlanPromoValue' => 30,
                'dcvendPlatinumPlanPromoValue' => 30,
                'enableBuy1Free1' => 'false',
                'enableBuy2Free1' => 'false',
                'promoBannerKind' => 'video',
                'promoHeaderText' => null,
                'buy1free1EndDate' => null,
                'buy2free1EndDate' => null,
                'enableDiscount01' => 'true',
                'enableDiscount02' => 'false',
                'enableDiscount03' => 'false',
                'promoRunningText' => null,
                'discountPercent01' => 1,
                'discountPercent02' => 1,
                'discountPercent03' => 1,
                'headerTextEndDate' => null,
                'buy1free1StartDate' => null,
                'buy2free1StartDate' => null,
                'runningTextEndDate' => null,
                'disableP1P2CrossGrp' => 'false',
                'headerTextStartDate' => null,
                'enableBundleDiscount' => 'false',
                'runningTextStartDate' => null,
                'enablePromoHeaderText' => 'false',
                'enablePromoRunningText' => 'false',
                'enableHeaderTextRunning' => 'false',
            ],
        ]);

        // if($request->customer_id) {
        //     SyncVendCustomerCms::dispatchSync($vend->id, $request->customer_id);
        // }

        if ($request->operator_id) {
            $vend->operator_id = $request->operator_id;
        } else {
            $vend->operator_id = auth()->user()->operator_id;
        }
        $vend->save();

        return redirect()->route('settings');
    }

    public function paymentGatewayTransactionIndex(Request $request)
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
        $request->merge(['sortKey' => $request->sortKey ? $request->sortKey : 'approved_at']);
        $request->merge(['sortBy' => $request->sortBy ? $request->sortBy : false]);
        $request->merge(['visited' => isset($request->visited) ? $request->visited : true]);
        $request->merge([
            'date_from' => $request->date_from ? Carbon::parse($request->date_from)->setTimezone($this->getUserTimezone())->startOfDay() : Carbon::today()->setTimezone($this->getUserTimezone())->startOfDay(),
            'date_to' => $request->date_to ? Carbon::parse($request->date_to)->setTimezone($this->getUserTimezone())->endOfDay() : Carbon::today()->setTimezone($this->getUserTimezone())->endOfDay(),
        ]);
        $request->merge(['numberPerPage' => $request->numberPerPage ? $request->numberPerPage : 50]);

        // payment_gateway_logs has no scope of its own and the posted `operators` is a preference.
        $operatorCeiling = OperatorScope::salesCeiling(auth()->user());

        $paymentGatewayLogs = PaymentGatewayLog::query()
            ->with([
                'operatorPaymentGateway.operator',
                'vend:id,code,code_prefix,customer_id,name,label_name,is_active,vend_prefix_id',
                'vend.customer',
                'vend.vendPrefix',
                'vendTransaction.vendChannelError',
            ])
            ->withinOperators($operatorCeiling)
            ->filterIndex($request)
            ->where('status', '>=', PaymentGatewayLog::STATUS_APPROVE)
            ->paginate($request->numberPerPage === 'All' ? 10000 : $request->numberPerPage)
            ->withQueryString();

        $totals = PaymentGatewayLog::query()
            ->with([
                'operatorPaymentGateway.operator',
                'vend:id,code,code_prefix,customer_id,name,label_name,is_active,vend_prefix_id',
                'vend.customer',
                'vend.vendPrefix',
                'vendTransaction',
            ])
            ->withinOperators($operatorCeiling)
            ->filterIndex($request)
            ->where('status', '>=', PaymentGatewayLog::STATUS_APPROVE)
            ->leftJoin('vend_transactions', 'vend_transactions.payment_gateway_log_id', '=', 'payment_gateway_logs.id')
            ->select(
                DB::raw('CAST(COUNT(CASE
                    WHEN status = 2
                    THEN 1 ELSE NULL END) AS SIGNED) AS paid_count'),
                DB::raw('CAST(COUNT(CASE
                    WHEN status = 98
                    THEN 1 ELSE NULL END) AS SIGNED) AS refund_count'),
                DB::raw('CAST(ROUND(COALESCE(SUM(CASE
                    WHEN status = 2
                    THEN payment_gateway_logs.amount ELSE 0 END), 0), 2) AS SIGNED) AS paid_amount'),
                DB::raw('CAST(ROUND(COALESCE(SUM(CASE
                    WHEN status = 98
                    THEN payment_gateway_logs.amount ELSE 0 END), 0), 2) AS SIGNED) AS refund_amount'),
                // DB::raw('CAST(COUNT(vend_transactions.id) AS SIGNED) AS dispense_count')
                DB::raw('CAST(COUNT(CASE
                    WHEN is_dispensed = 1
                    THEN 1 ELSE NULL END) AS SIGNED) AS dispense_count')
            )
            ->first();

        // Cache option queries to reduce database calls
        $operatorOptions = OperatorResource::collection(
            Operator::orderBy('name')->get()
        );
        $paymentMethods = PaymentMethodResource::collection(
            PaymentMethod::orderBy('name')->get()
        );
        $paymentGatewayOptions = PaymentGatewayResource::collection(
            PaymentGateway::with(['country'])
                ->orderBy('name')
                ->get()
        );

        // Not narrowed by the page's dates, which open on today: the list is what is still waiting.
        $paidNotServedCount = PaymentGatewayLog::query()
            ->paidNotServed()
            ->whereVisibleToViewer()
            ->withinOperators($operatorCeiling)
            ->where('payment_gateway_logs.created_at', '>=', now()->subDays(PaymentGatewayLog::PAID_NOT_SERVED_WINDOW_DAYS))
            ->when(! in_array('all', (array) $request->operators), fn ($q) => $q->whereHas('operatorPaymentGateway', fn ($sub) => $sub->whereIn('operator_id', (array) $request->operators)))
            ->count();

        return Inertia::render('Vend/PaymentGatewayTransaction', [
            'operatorOptions' => $operatorOptions,
            'paymentMethods' => $paymentMethods,
            'paymentGatewayOptions' => $paymentGatewayOptions,
            'paymentGatewayLogs' => PaymentGatewayLogResource::collection(
                $paymentGatewayLogs
            ),
            'totals' => $totals,
            'paidNotServed' => [
                'count' => $paidNotServedCount,
                'window_days' => PaymentGatewayLog::PAID_NOT_SERVED_WINDOW_DAYS,
            ],
        ]);
    }

    /**
     * Daily Summary of vend_transactions.
     *
     * Groups vend_transactions by date (transaction_datetime) and payment_method.
     * Reuses the same scopeFilterTransactionIndex filters as the Sales Transactions
     * page, but the page itself only surfaces a subset of filters (Machine ID,
     * Channel ID, From/To, Payment Method, Card Terminal, Payment Received).
     *
     * NOTE: per-country deployments — DB datetimes are already stored in the
     * operator's timezone, so DATE(transaction_datetime) is the correct group key.
     */
    public function dailySummaryIndex(Request $request)
    {
        $saleCode = DispenseVerdict::sqlSale('vend_channel_errors.code');

        if (! $request->has('operators')) {
            if (auth()->user()->operator->code == 'HIPL') {
                $request->merge([
                    'operators' => \App\Support\OperatorScope::defaultFilterIds(),
                ]);
            } else {
                $request->merge(['operators' => [auth()->user()->operator_id]]);
            }
        }
        $request->merge(['visited' => isset($request->visited) ? $request->visited : true]);

        $request->date_from = $request->date_from ? Carbon::parse($request->date_from)->setTimezone($this->getUserTimezone())->startOfDay() : Carbon::today()->setTimezone($this->getUserTimezone())->startOfDay();
        $request->date_to = $request->date_to ? Carbon::parse($request->date_to)->setTimezone($this->getUserTimezone())->endOfDay() : Carbon::today()->setTimezone($this->getUserTimezone())->endOfDay();

        $numberPerPage = $request->numberPerPage ? $request->numberPerPage : 50;
        $perPage = $numberPerPage === 'All' ? 10000 : $numberPerPage;
        $currentPage = LengthAwarePaginator::resolveCurrentPage();

        // Sort key + direction. Default: newest date first.
        $sortKey = $request->sortKey ?: 'transaction_date';
        $allowedSortKeys = [
            'transaction_date',
            'payment_method_name',
            'total_transaction_count',
            'success_count',
            'total_amount',
            'success_amount',
        ];
        if (! in_array($sortKey, $allowedSortKeys, true)) {
            $sortKey = 'transaction_date';
        }
        $sortDir = filter_var($request->sortBy, FILTER_VALIDATE_BOOLEAN) ? 'asc' : 'desc';

        // Pre-fetch testing vend IDs once (cached 1h) so the aggregates exclude
        // testing machines — same source as the Sales Transactions totals query,
        // keeping the two pages' figures in sync.
        $testingVendIds = Cache::remember('testing_vend_ids', 3600, fn () => DB::table('vends')->where('is_testing', true)->pluck('id')->map(fn ($v) => (int) $v)->all()
        );

        // Base query (shared between paginated rows + totals + count).
        // skipSort = true because filterTransactionIndex doesn't drive sort here.
        $makeBaseQuery = function () use ($request, $testingVendIds) {
            return VendTransaction::query()
                ->leftJoin('payment_methods', 'payment_methods.id', '=', 'vend_transactions.payment_method_id')
                ->leftJoin('vend_channel_errors', 'vend_channel_errors.id', '=', 'vend_transactions.vend_channel_error_id')
                ->filterTransactionIndex($request, true)
                // Exclude testing machines so totals match the Sales Transactions page.
                ->when(! empty($testingVendIds), fn ($q) => $q->whereNotIn('vend_transactions.vend_id', $testingVendIds))
                // Unified transactions: exclude PENDING/REFUNDED gateway rows from
                // the daily summary aggregates (no-op for legacy/non-gateway rows).
                ->where('vend_transactions.settlement_status', VendTransaction::SETTLEMENT_SETTLED);
        };

        // Count distinct (date, payment_method_id) groups for pagination.
        $totalGroups = (int) $makeBaseQuery()
            ->select(DB::raw('COUNT(DISTINCT DATE(vend_transactions.transaction_datetime), vend_transactions.payment_method_id) AS cnt'))
            ->value('cnt');

        $records = $makeBaseQuery()
            ->select([
                DB::raw('DATE(vend_transactions.transaction_datetime) AS transaction_date'),
                'vend_transactions.payment_method_id',
                DB::raw('MAX(payment_methods.name) AS payment_method_name'),
                DB::raw('COUNT(*) AS total_transaction_count'),

                DB::raw('CAST(COUNT(CASE
                    WHEN '.$saleCode.' OR vend_transactions.is_multiple = true
                    THEN 1 ELSE NULL END) AS SIGNED) AS success_count'),

                DB::raw('ROUND(COALESCE(SUM(vend_transactions.amount), 0), 2) AS total_amount'),

                DB::raw('ROUND(COALESCE(SUM(CASE
                    WHEN '.$saleCode.' OR vend_transactions.is_multiple = true
                    THEN vend_transactions.amount ELSE 0 END), 0), 2) AS success_amount'),

                DB::raw('CAST(COUNT(CASE
                    WHEN vend_transactions.is_refunded = 1
                    THEN 1 ELSE NULL END) AS SIGNED) AS refunded_count'),

                DB::raw('ROUND(COALESCE(SUM(CASE
                    WHEN vend_transactions.is_refunded = 1
                    THEN vend_transactions.amount ELSE 0 END), 0), 2) AS refunded_amount'),
            ])
            ->groupBy('transaction_date', 'vend_transactions.payment_method_id')
            ->orderBy($sortKey, $sortDir)
            // tie-breaker so the same group order is stable across pages
            ->orderBy('vend_transactions.payment_method_id')
            ->forPage($currentPage, $perPage)
            ->get();

        $paginator = new LengthAwarePaginator(
            $records,
            $totalGroups,
            $perPage,
            $currentPage,
            [
                'path' => $request->url(),
                'query' => $request->query(),
            ]
        );

        // Shape the response to mirror the API-resource paginator format the
        // shared Paginator.vue / page meta widgets expect (data + links + meta).
        $dailySummary = [
            'data' => $records,
            'links' => [
                'first' => $paginator->url(1),
                'last' => $paginator->url($paginator->lastPage()),
                'prev' => $paginator->previousPageUrl(),
                'next' => $paginator->nextPageUrl(),
            ],
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'from' => $paginator->firstItem(),
                'last_page' => $paginator->lastPage(),
                'links' => $paginator->linkCollection()->toArray(),
                'path' => $paginator->path(),
                'per_page' => $paginator->perPage(),
                'to' => $paginator->lastItem(),
                'total' => $paginator->total(),
            ],
        ];

        // Aggregate totals across all matching rows (regardless of grouping).
        $totals = $makeBaseQuery()
            ->select([
                DB::raw('COUNT(*) AS total_transaction_count'),
                DB::raw('CAST(COUNT(CASE
                    WHEN '.$saleCode.' OR vend_transactions.is_multiple = true
                    THEN 1 ELSE NULL END) AS SIGNED) AS success_count'),
                DB::raw('ROUND(COALESCE(SUM(vend_transactions.amount), 0), 2) AS total_amount'),
                DB::raw('ROUND(COALESCE(SUM(CASE
                    WHEN '.$saleCode.' OR vend_transactions.is_multiple = true
                    THEN vend_transactions.amount ELSE 0 END), 0), 2) AS success_amount'),
                DB::raw('CAST(COUNT(CASE
                    WHEN vend_transactions.is_refunded = 1
                    THEN 1 ELSE NULL END) AS SIGNED) AS refunded_count'),
                DB::raw('ROUND(COALESCE(SUM(CASE
                    WHEN vend_transactions.is_refunded = 1
                    THEN vend_transactions.amount ELSE 0 END), 0), 2) AS refunded_amount'),
            ])
            ->first();

        $ttl = 86400;
        $paymentMethods = Cache::remember('payment_methods', $ttl, fn () => PaymentMethodResource::collection(
            PaymentMethod::orderBy('name')->get()
        )->resolve());

        $operatorOptions = Cache::remember('operator_options_'.auth()->user()->operator_id, $ttl, fn () => OperatorResource::collection(
            Operator::orderBy('name')->get()
        )->resolve());

        // Canonical card-terminal names — see indexTransaction() above for
        // why this powers the merged Payment Method dropdown.
        $cardTerminalOptions = Cache::remember('card_terminal_options', $ttl, fn () => CardTerminal::orderBy('name')->pluck('name')->values()
        );

        return Inertia::render('Vend/DailySummary', [
            'cardTerminalOptions' => ['data' => $cardTerminalOptions],
            'paymentMethods' => ['data' => $paymentMethods],
            'operatorOptions' => ['data' => $operatorOptions],
            'dailySummary' => $dailySummary,
            'totals' => $totals,
        ]);
    }

    /**
     * Stream the Daily Summary table as a CSV file.
     * Re-runs the same aggregation as dailySummaryIndex but without pagination.
     */
    public function exportDailySummaryCsv(Request $request)
    {
        $saleCode = DispenseVerdict::sqlSale('vend_channel_errors.code');

        if (! $request->has('operators')) {
            if (auth()->user()->operator->code == 'HIPL') {
                $request->merge([
                    'operators' => \App\Support\OperatorScope::defaultFilterIds(),
                ]);
            } else {
                $request->merge(['operators' => [auth()->user()->operator_id]]);
            }
        }
        $request->merge(['visited' => isset($request->visited) ? $request->visited : true]);
        $request->date_from = $request->date_from ? Carbon::parse($request->date_from)->setTimezone($this->getUserTimezone())->startOfDay() : Carbon::today()->setTimezone($this->getUserTimezone())->startOfDay();
        $request->date_to = $request->date_to ? Carbon::parse($request->date_to)->setTimezone($this->getUserTimezone())->endOfDay() : Carbon::today()->setTimezone($this->getUserTimezone())->endOfDay();

        // Keep the export in sync with the on-screen table (and the Sales
        // Transactions page): exclude testing machines and PENDING/REFUNDED
        // gateway rows.
        $testingVendIds = Cache::remember('testing_vend_ids', 3600, fn () => DB::table('vends')->where('is_testing', true)->pluck('id')->map(fn ($v) => (int) $v)->all()
        );

        $rows = VendTransaction::query()
            ->leftJoin('payment_methods', 'payment_methods.id', '=', 'vend_transactions.payment_method_id')
            ->leftJoin('vend_channel_errors', 'vend_channel_errors.id', '=', 'vend_transactions.vend_channel_error_id')
            ->filterTransactionIndex($request, true)
            ->when(! empty($testingVendIds), fn ($q) => $q->whereNotIn('vend_transactions.vend_id', $testingVendIds))
            ->where('vend_transactions.settlement_status', VendTransaction::SETTLEMENT_SETTLED)
            ->select([
                DB::raw('DATE(vend_transactions.transaction_datetime) AS transaction_date'),
                'vend_transactions.payment_method_id',
                DB::raw('MAX(payment_methods.name) AS payment_method_name'),
                DB::raw('COUNT(*) AS total_transaction_count'),
                DB::raw('CAST(COUNT(CASE
                    WHEN '.$saleCode.' OR vend_transactions.is_multiple = true
                    THEN 1 ELSE NULL END) AS SIGNED) AS success_count'),
                DB::raw('ROUND(COALESCE(SUM(vend_transactions.amount), 0), 2) AS total_amount'),
                DB::raw('ROUND(COALESCE(SUM(CASE
                    WHEN '.$saleCode.' OR vend_transactions.is_multiple = true
                    THEN vend_transactions.amount ELSE 0 END), 0), 2) AS success_amount'),
                DB::raw('CAST(COUNT(CASE
                    WHEN vend_transactions.is_refunded = 1
                    THEN 1 ELSE NULL END) AS SIGNED) AS refunded_count'),
                DB::raw('ROUND(COALESCE(SUM(CASE
                    WHEN vend_transactions.is_refunded = 1
                    THEN vend_transactions.amount ELSE 0 END), 0), 2) AS refunded_amount'),
            ])
            ->groupBy('transaction_date', 'vend_transactions.payment_method_id')
            ->orderByDesc('transaction_date')
            ->orderBy('vend_transactions.payment_method_id')
            ->get();

        $country = auth()->user()->operator?->country;
        $currencyExponent = $country?->currency_exponent ?? 2;
        $divisor = pow(10, $currencyExponent);

        $filename = 'Daily_Summary_'.now()->format('Ymd_His').'.csv';

        return (new FastExcel($this->yieldOneByOne($rows)))->download($filename, function ($row) use ($divisor, $currencyExponent) {
            $total = (int) $row->total_transaction_count;
            $success = (int) $row->success_count;
            $rate = $total > 0 ? round(($success / $total) * 100, 2) : 0.0;

            return [
                'Date' => $row->transaction_date,
                'Payment Method' => $row->payment_method_name ?? '—',
                'Total Transactions' => $total,
                'Successful Transactions' => $success,
                'Success Rate (%)' => $rate,
                'Total Amount' => round(((float) $row->total_amount) / $divisor, $currencyExponent),
                'Successful Amount' => round(((float) $row->success_amount) / $divisor, $currencyExponent),
                'Refunded Count' => (int) $row->refunded_count,
                'Refunded Amount' => round(((float) $row->refunded_amount) / $divisor, $currencyExponent),
            ];
        });
    }

    public function pickLists(Request $request)
    {
        // dd($request->all());
        $dataArr = [];
        $input = collect($request->all());
        $items = VendChannel::query()
            ->visibleToProductAccess()
            ->with([
                'product:id,code,name,desc,is_available',
                'product.thumbnail:id,full_url,attachments.modelable_id,attachments.modelable_type',
            ])
            ->leftJoin('products', 'products.id', '=', 'vend_channels.product_id')
            ->where('vend_channels.is_active', true)
            ->whereIn('vend_id', $input->pluck('vend_id')->toArray())
            ->select(
                'product_id',
                DB::raw('CAST(SUM(capacity - qty) AS UNSIGNED) as topup_qty'),
            )
            ->groupBy('product_id')
            ->orderBy('products.code')
            ->having('topup_qty', '>', 0)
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

    public function update(Request $request, $vendID)
    {
        // An operator views the machine's record (Begin Date to Modem IMEI) and changes the rest (Brian, 2026-12-10).
        if (\App\Support\MachineSettingsAccess::isLimited($request->user())) {
            $lockedVend = Vend::findOrFail($vendID);
            // Moving the machine (and its Site) to another operator is refused out loud, not just ignored.
            if ($request->filled('operator_id') && (int) $request->input('operator_id') !== (int) $lockedVend->operator_id) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'operator_id' => 'You can only keep this machine under your own operator.',
                ]);
            }
            \App\Support\MachineSettingsAccess::keepLockedFields($request, $lockedVend);
            foreach (['product_mapping_id', 'upcoming_product_mapping_id'] as $mappingKey) {
                if ($request->input($mappingKey) != $lockedVend->$mappingKey
                    && ! \App\Support\MachineSettingsAccess::mappingAllowed($request->user(), $request->input($mappingKey), $lockedVend)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        $mappingKey => __('This mapping belongs to another operator.'),
                    ]);
                }
            }
        }

        $isProductMappingChanged = false;
        // status assignment
        if ($request->status) {
            $status = $request->status;
            switch ($status) {
                case 'factory':
                    $request->merge([
                        'is_active' => false,
                        'is_testing' => true,
                        'is_disposed' => false,
                        'is_sold' => false,
                    ]);
                    break;
                case 'active':
                    $request->merge([
                        'is_active' => true,
                        'is_testing' => false,
                        'is_disposed' => false,
                        'is_sold' => false,
                    ]);
                    break;
                case 'inactive':
                    $request->merge([
                        'is_active' => false,
                        'is_testing' => false,
                        'is_disposed' => false,
                        'is_sold' => false,
                    ]);
                    break;
                case 'disposed':
                    $request->merge([
                        'is_active' => false,
                        'is_testing' => false,
                        'is_disposed' => true,
                        'is_sold' => false,
                    ]);
                    break;
                case 'sold':
                    $request->merge([
                        'is_active' => false,
                        'is_testing' => false,
                        'is_disposed' => false,
                        'is_sold' => true,
                    ]);
                    break;
            }
        }

        $vend = Vend::findOrFail($vendID);

        if ($request->product_mapping_id != $vend->product_mapping_id) {
            // The Setting edit form now lets users pick the upcoming mapping directly,
            // so an explicitly-sent upcoming_product_mapping_id must win. Only fall back
            // to deriving it from the newly-selected current mapping when the request
            // did NOT include the key (e.g. other callers that don't manage upcoming).
            if (! $request->has('upcoming_product_mapping_id')) {
                $newProductMapping = ProductMapping::find($request->product_mapping_id);
                $newUpcomingId = $newProductMapping ? $newProductMapping->upcoming_product_mapping_id : null;
                // Guard: upcoming must never equal the new product_mapping_id (Gap 1 fix)
                if ($newUpcomingId == $request->product_mapping_id) {
                    $newUpcomingId = null;
                }
                $request->merge([
                    'upcoming_product_mapping_id' => $newUpcomingId,
                ]);
            }
            $isProductMappingChanged = true;
        }

        // Guard: upcoming must never equal the current product_mapping_id (Gap 2 fix —
        // covers the case where product_mapping_id did NOT change but upcoming was sent raw)
        if (
            $request->upcoming_product_mapping_id &&
            $request->upcoming_product_mapping_id == $request->product_mapping_id
        ) {
            $request->merge(['upcoming_product_mapping_id' => null]);
        }

        if ($request->modem_type_id == null) {
            $request->merge([
                'modem_unit_id' => null,
            ]);
        }

        $isNA = false;
        if ($request->vend_config_id) {
            $config = VendConfig::find($request->vend_config_id);
            if ($config && $config->name === 'N/A') {
                $isNA = true;
            }
        }

        // Citybox device serial only means anything on a Smart Chiller; '' from a
        // cleared input is normalised to null so the UNIQUE index ignores it.
        if ($request->has('citybox_equipment_id') && ! $request->citybox_equipment_id) {
            $request->merge(['citybox_equipment_id' => null]);
        }

        // Leaving Smart Chiller while a CityBox serial is linked must be an explicit
        // act, not a side effect of a mis-set dropdown: refuse, and tell them to clear
        // the serial first. (2026-08-19: a single Save with an unmatched picker used
        // to demote the vend and silently wipe the link.)
        $requestedType = $request->has('machine_type') ? ($request->machine_type ?: Vend::MACHINE_TYPE_VENDING_MACHINE) : ($vend->machine_type ?: Vend::MACHINE_TYPE_VENDING_MACHINE);
        $explicitlyClearingSerial = $request->has('citybox_equipment_id') && ! $request->citybox_equipment_id;

        // A chiller's serial is bound at creation and read-only after (no unbind /
        // rebind for chillers): while the vend STAYS a Smart Chiller, an empty or
        // missing serial in the payload never overwrites a linked one. (2026-08-20:
        // the Settings page could not even see the value, and each Save wiped it.)
        if ($vend->citybox_equipment_id && $requestedType === Vend::MACHINE_TYPE_SMART_CHILLER && $explicitlyClearingSerial) {
            $request->merge(['citybox_equipment_id' => $vend->citybox_equipment_id]);
            $explicitlyClearingSerial = false;
        }
        if ($vend->citybox_equipment_id && $vend->machine_type === Vend::MACHINE_TYPE_SMART_CHILLER
            && $requestedType !== Vend::MACHINE_TYPE_SMART_CHILLER
            && ! $explicitlyClearingSerial) {
            return redirect()->back()->withErrors([
                'machine_type' => 'This vend is linked to CityBox device '.$vend->citybox_equipment_id.'. Clear the Citybox Equipment ID first if you really want to change its machine type.',
            ]);
        }

        // A Smart Chiller has none of the vending-machine hardware these rules
        // describe (no menu frame, no LCD, no APK config chart → no "N/A" chart to
        // relax on), and its mapping/prefix are written by provisioning and the
        // poller, not by this form. Before 2026-09-02 the unconditional 'required'
        // rules meant a chiller with NULL lcd/menu could never be saved from
        // Setting/Edit (vends 1363/1364 in prod). A Smart Freezer is the same case
        // (2026-09-14): an APK on a Zijia board, no VMC menu frame / LCD add-on /
        // setting chart / machine prefix, and Setting/Edit hides those pickers for
        // it. Keep them required for vending machines.
        $isChiller = $requestedType === Vend::MACHINE_TYPE_SMART_CHILLER;
        $isFreezer = $requestedType === Vend::MACHINE_TYPE_SMART_FREEZER;
        $hardwareRule = ($isChiller || $isFreezer) ? 'nullable' : 'required';
        $bindingRule = ($isNA || $isChiller || $isFreezer) ? 'nullable' : 'required';

        // Tenancy: a scoped viewer (anyone outside operator 1) may only keep the
        // machine under their own operator. Changing operator_id here also moves
        // the bound Site (below), i.e. it would push a machine AND its site into
        // another operator's tenancy. HIPL is unrestricted, as everywhere else.
        $viewerOperatorId = OperatorVendFilterScope::viewerOperatorId();

        $request->validate([
            'operator_id' => $viewerOperatorId === null
                ? 'required'
                : ['required', \Illuminate\Validation\Rule::in([$viewerOperatorId])],
            'citybox_equipment_id' => [
                'sometimes', 'nullable', 'string', 'max:64',
                \Illuminate\Validation\Rule::unique('vends', 'citybox_equipment_id')->ignore($vend->id),
                \Illuminate\Validation\Rule::prohibitedIf(
                    fn () => $request->citybox_equipment_id
                        && ($request->machine_type ?: $vend->machine_type) !== Vend::MACHINE_TYPE_SMART_CHILLER
                ),
            ],
            // Card terminal binding — optional on every machine (a machine may
            // simply have no card reader) and never sent by a chiller's form.
            'card_terminal_unit_id' => 'sometimes|nullable|integer',
            'card_terminal_bound_from' => 'sometimes|nullable|date',
            'lcd_monitor_id' => $hardwareRule,
            'machine_type' => 'sometimes|nullable|in:vending_machine,smart_freezer,smart_chiller',
            'menu_frame_id' => $hardwareRule,
            'product_mapping_id' => $bindingRule,
            // 'vend_config_id' => 'required',
            'vend_model_id' => 'required',
            'vend_prefix_id' => $bindingRule,
        ], [
            'operator_id.in' => 'You can only keep this machine under your own operator.',
        ]);

        // One SIM, one place: a SIM inside a card terminal cannot go in a machine.
        // Only a change is checked, so a machine's other fields always save.
        if ($request->simcard_id && (int) $request->simcard_id !== (int) $vend->simcard_id) {
            $simTerminalId = CardTerminalUnit::where('simcard_id', $request->simcard_id)->value('terminal_id');
            if ($simTerminalId) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'simcard_id' => __('This SIM card is in terminal :terminal. Take it off that terminal first.', ['terminal' => $simTerminalId]),
                ]);
            }
        }

        // --- Machine-type ↔ mapping compatibility (2026-08-12) ---------------------------------
        // The vend's machine_type (Vending Machine / Smart Freezer / Smart Chiller) is the
        // identity; a mapping must be built FOR that machine kind. Enforced server-side so a stale
        // client or API caller cannot bind, say, a vending planogram to a smart freezer — the
        // freezer APK would then sell a channel layout that machine does not have. The
        // already-persisted pair is grandfathered: a legacy mismatch never blocks an unrelated
        // edit, only CHANGING either side into a fresh mismatch. Placeholder "N/A" mappings are
        // machine-agnostic and always allowed.
        $machineType = $request->has('machine_type')
            ? ($request->machine_type ?: Vend::MACHINE_TYPE_VENDING_MACHINE)
            : ($vend->machine_type ?: Vend::MACHINE_TYPE_VENDING_MACHINE);
        $machineTypeChanged = $machineType !== ($vend->machine_type ?: Vend::MACHINE_TYPE_VENDING_MACHINE);
        foreach ([
            'product_mapping_id' => 'Product Mapping',
            'upcoming_product_mapping_id' => 'Upcoming Product Mapping',
        ] as $mappingField => $mappingLabel) {
            $requestedMappingId = $request->$mappingField;
            if (! $requestedMappingId) {
                continue;
            }
            if (! $machineTypeChanged && $requestedMappingId == $vend->$mappingField) {
                continue; // unchanged pair — grandfathered
            }
            Vend::assertMappingMatchesMachineType(
                ProductMapping::withoutGlobalScopes()->find($requestedMappingId),
                $machineType,
                $mappingField,
                $mappingLabel
            );
        }

        $vend->update([
            'name' => $request->name,
            'begin_date' => $request->begin_date,
            'key_id' => $request->key_id,
            'card_terminal_id' => $request->card_terminal_id,
            'cashless_terminal_id' => $request->cashless_terminal_id,
            'claw_machine_board_id' => $request->claw_machine_board_id,
            'claw_machine_body_id' => $request->claw_machine_body_id,
            'label_name' => $request->label_name,
            'lcd_monitor_id' => $request->lcd_monitor_id,
            'led_matrix_panel_id' => $request->led_matrix_panel_id,
            'menu_frame_id' => $request->menu_frame_id,
            'modem_type_id' => $request->modem_type_id,
            'modem_unit_id' => $request->modem_unit_id,
            'is_active' => $request->is_active,
            'is_disposed' => $request->is_disposed,
            'is_sold' => $request->is_sold,
            'is_testing' => $request->is_testing,
            // is_fan_enabled is no longer set here: the board's own fan signal decides it
            // (App\Support\FanSignal); a person can only reset it (resetFanDetection).
            // Pricing source (No = board price / Yes = follow the Site's RP).
            // The tier itself is never stored on the vend — see
            // Vend::serverPriceType(). Only persisted when the form sent it.
            ...($request->has('is_using_server_price')
                ? ['is_using_server_price' => filter_var($request->is_using_server_price, FILTER_VALIDATE_BOOLEAN)]
                : []),
            'machine_type' => $machineType,
            // The serial follows the machine type: leaving smart_chiller always
            // clears it (an orphaned serial on a non-chiller vend would squat on
            // the unique index and block the real chiller from claiming it).
            // While a chiller, only persist when the form actually sent the
            // field — an older cached client must not blank an existing linkage.
            ...($machineType !== Vend::MACHINE_TYPE_SMART_CHILLER
                ? ['citybox_equipment_id' => null]
                : ($request->has('citybox_equipment_id')
                    ? ['citybox_equipment_id' => $request->citybox_equipment_id]
                    : [])),
            'product_mapping_id' => $request->product_mapping_id,
            'serial_num' => $request->serial_num,
            'simcard_id' => $request->simcard_id,
            'termination_date' => $request->termination_date,
            'upcoming_product_mapping_id' => $request->upcoming_product_mapping_id,
            'vend_config_id' => $request->vend_config_id,
            'vend_contract_id' => $request->vend_contract_id,
            'vend_model_id' => $request->vend_model_id,
            'vend_prefix_id' => $request->vend_prefix_id,
            'vend_serial_number_id' => $request->vend_serial_number_id,
            'vend_vend_config_version' => $request->vend_vend_config_version,
        ]);

        // A flipped pricing source is nudged to the terminal by
        // VendPricingSourceObserver (fires on the save above).

        // Bust dashboard vend-ID caches whenever a vend is saved, so that changes
        // to is_testing or customer_id are reflected within the next page load
        // rather than waiting for the 5-minute TTL to expire.
        Cache::forget('testing_vend_ids');
        Cache::forget('exclude_vend_ids_for_active_machine');

        // if($request->modem_unit_imei) {
        //     $vend->modemUnit()->update([
        //         'imei' => $request->modem_unit_imei,
        //         'modem_type_id' => $vend->modem_type_id,
        //     ]);
        // }

        if ($isProductMappingChanged and $vend->product_mapping_id) {
            $vend->binded_at = Carbon::now();
            $vend->save();
            $this->productMappingService->syncChannels($vend->product_mapping_id);
        } elseif ($isProductMappingChanged and ! $vend->product_mapping_id) {
            $vend->binded_at = null;
            $vend->save();
        }

        // Tell the terminal its menu changed (2026-08-13): rebinding a machine
        // here updated vend_channels above, but the APK only re-fetches its
        // slot list on boot or when nudged — machines kept selling the OLD
        // mapping until someone pressed the manual Sync button or rebooted.
        // Sent AFTER syncChannels so the re-fetch reads the committed rows.
        // No-op for Citybox chillers (gated in the service).
        if ($isProductMappingChanged) {
            $this->vendJobService->syncChannelSlotListToVend($vend);
            // A chiller has no terminal to nudge: its channels are DERIVED from the
            // mapping plus CityBox's live stock, so rebuild them now instead of
            // leaving the old layout on screen until the next poll (2026-09-21).
            if ($vend->isSmartChiller() && $vend->citybox_equipment_id) {
                app(\App\Services\Citybox\StockPollService::class)->rebuildChannels($vend->fresh());
            }
        }

        if ($request->operator_id != $vend->operator_id) {
            $vend->update([
                'operator_id' => $request->operator_id,
            ]);

            if ($vend->customer) {
                $vend->customer->update([
                    'operator_id' => $request->operator_id,
                ]);
            }
        }

        // Sync optional Machine Stickers (multi-select on the edit form). Only
        // touch the pivot when the key was sent, so other callers of update()
        // that don't manage stickers never clear existing bindings.
        if ($request->has('sticker_ids')) {
            $stickersBefore = $vend->stickers()->pluck('vend_stickers.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            $stickersAfter = collect($request->input('sticker_ids', []) ?: [])
                ->map(fn ($id) => (int) $id)->filter()->unique()->sort()->values()->all();

            $vend->stickers()->sync($stickersAfter);

            // sync() fires no Eloquent event on the vend, so the app-wide audit
            // (UserLogger) never sees a sticker change. Record it by hand under a
            // synthetic 'sticker_ids' column so the machine edit screen can
            // attribute this field like any other.
            if ($stickersBefore !== $stickersAfter) {
                UserLogger::recordChanges($vend, [
                    'sticker_ids' => [$stickersBefore, $stickersAfter],
                ]);
            }
        }

        $this->syncCardTerminalBinding($request, $vend);

        return redirect()->back();
    }

    /**
     * Put the selected card terminal on this machine — the ONLY place a
     * `card_terminal_bindings` row is created since the standalone Card
     * Terminal Bindings page was removed (2026-09-05). Data Management → Card
     * Terminal maintains the terminals themselves and cannot bind a machine.
     *
     * Only acts when the form sent the key, so the APK/API callers of update()
     * that know nothing about terminals never close a live binding. Smart
     * Chillers are skipped outright: a chiller carries none of our hardware
     * (see Vend::isSmartChiller()), and the field is hidden on its form.
     */
    private function syncCardTerminalBinding(Request $request, Vend $vend): void
    {
        if (! $request->has('card_terminal_unit_id') || $vend->isSmartChiller()) {
            return;
        }

        $service = app(CardTerminalBindingService::class);

        $before = $service->currentUnitFor($vend)?->terminal_id;
        $unitId = $request->input('card_terminal_unit_id');
        $unit = $unitId ? CardTerminalUnit::find($unitId) : null;

        if ($unitId && ! $unit) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'card_terminal_unit_id' => __('Unknown card terminal.'),
            ]);
        }

        // The form opens on the fitted terminal by looking its ID up in Data Management.
        // When that lookup finds nothing (the unit's serial was renamed or the unit
        // deleted), the field opens blank and blank is all the form can send back — it is
        // not a person choosing "none". Taking the terminal off here is how 50002 lost its
        // T05 on 2026-11-18 when someone saved only a SIM change. Keep it; choosing
        // another terminal still replaces it.
        if (! $unit && $before === null && ($open = $service->currentBindingFor($vend))) {
            \Illuminate\Support\Facades\Log::warning('Setting/Edit: blank card terminal kept the open binding the form could not show', [
                'vend_id' => $vend->id, 'binding_id' => $open->id, 'terminal_id' => $open->terminal_id,
            ]);

            return;
        }

        // A person is fitting this terminal by hand — stamp them on the binding.
        // Everything unattended (the Card Settlement auto-match, the importer)
        // passes no user and shows as "sys".
        // A "bound from" equal to the CURRENT binding's own start is the old
        // form's pre-fill, not a date anyone chose (a tab still on the old
        // bundle keeps sending it): bind from today instead of back-dating the
        // new terminal over the old one's history.
        $boundFrom = $request->input('card_terminal_bound_from');
        $current = $service->currentBindingFor($vend);
        if ($boundFrom && strlen(trim($boundFrom)) <= 10 && $current && $unit && $current->terminal_id !== $unit->terminal_id
            && $current->bound_from && $current->bound_from->toDateString() === \Carbon\Carbon::parse($boundFrom)->toDateString()) {
            $boundFrom = null;
        }

        if (! $service->assignToVend($vend, $unit, $boundFrom, auth()->id())) {
            return;
        }

        // Bindings live on their own table, so the app-wide audit never sees
        // this as a vend change — record it by hand under a synthetic column,
        // exactly as the sticker pivot above does.
        UserLogger::recordChanges($vend, [
            'card_terminal_unit_id' => [$before, $unit?->terminal_id],
        ]);
    }

    /**
     * Read-only per-field attribution for the machine edit screen, derived from
     * the app-wide user_logs audit (App\Services\UserLogger). Returns, per Vend
     * column, the newest { who, at } that changed it — no schema change needed.
     */
    public function fieldAudit($id)
    {
        $vend = Vend::withoutGlobalScopes()->findOrFail($id);

        // Columns represented by the single "Status" control on the form.
        $statusCols = ['is_active', 'is_disposed', 'is_sold', 'is_testing'];

        $rows = \App\Models\UserLog::query()
            ->where('auditable_type', Vend::class)
            ->where('auditable_id', $vend->id)
            ->where('event', 'updated')
            ->orderByDesc('id')
            ->limit(500)
            ->get(['user_name', 'changes', 'created_at']);

        // Two values count as a real change only if they differ after normalizing
        // type: the form posts booleans/strings while the DB stores ints, so an
        // unchanged save can log e.g. is_active [1 -> true] or key_id [100 -> "100"].
        // Those are NOT genuine edits and must not stamp a field.
        $sameValue = function ($a, $b): bool {
            $na = is_bool($a) ? (int) $a : $a;
            $nb = is_bool($b) ? (int) $b : $b;
            if (is_numeric($na) && is_numeric($nb)) {
                return (float) $na === (float) $nb;
            }

            return $na === $nb;
        };

        $audit = [];
        foreach ($rows as $row) {
            $changes = $row->changes ?? [];
            if (! is_array($changes)) {
                continue;
            }
            foreach ($changes as $col => $diff) {
                // Skip type-only, no-op diffs so only truly-changed fields appear.
                if (is_array($diff) && count($diff) === 2 && $sameValue($diff[0], $diff[1])) {
                    continue;
                }
                $key = in_array($col, $statusCols, true) ? 'status' : $col;
                if (! isset($audit[$key])) {
                    $audit[$key] = [
                        'who' => $row->user_name ?: 'Unknown',
                        'at' => optional($row->created_at)->toIso8601String(),
                    ];
                }
            }
        }

        return response()->json($audit);
    }

    /**
     * Setting/Edit "Reset fan detection" (Brian, 2026-10-19): after a board or fan is changed or
     * removed. The machine goes back to "no fan" until its board reports a running fan for 60 min
     * in a row again (App\Support\FanSignal); DetectTempTrends clears a 2A alarm on its next run.
     */
    public function resetFanDetection($vendID)
    {
        $vend = Vend::findOrFail($vendID);
        $vend->is_fan_enabled = false;
        $vend->fan_detected_at = null;
        $vend->save();

        $message = __('Fan detection reset. It switches on again when the board reports a running fan for 60 minutes in a row.');

        return request()->expectsJson()
            ? response()->json(['message' => $message])
            : redirect()->back()->with('success', $message);
    }

    public function unbindCustomer($vendID, $returnUrl = null)
    {
        $vend = Vend::findOrFail($vendID);
        $customerID = $vend->customer_id;

        $vend->customer->update([
            // 'is_active' => false,
            'termination_date' => Carbon::now()->toDateString(),
            'snap_parameter_json' => $vend->parameter_json,
            'snap_vend_channels_json' => $vend->vend_channels_json,
            'snap_vend_channel_error_logs_json' => $vend->vend_channel_error_logs_json,
            'snap_vend_status_json' => [
                'coin_count' => $vend->parameter_json && isset($vend->parameter_json['CoinCnt']) ? $vend->parameter_json['CoinCnt'] / 100 : null,
                'is_door_open' => $vend->parameter_json && isset($vend->parameter_json['door']) ? ($vend->parameter_json['door'] == 'open' ? true : false) : false,
                'is_mqtt' => $vend->is_mqtt,
                'is_mqtt_active' => $vend->is_mqtt_active,
                'mqtt_last_updated_at' => $vend->mqtt_last_updated_at,
                'is_online' => $vend->is_online,
                'is_sensor' => $vend->parameter_json && isset($vend->parameter_json['Sensor']) ? ($vend->parameter_json['Sensor'] % 2 == 0 ? true : false) : false,
                'fan_speed' => $vend->parameter_json && isset($vend->parameter_json['fan']) ? $vend->parameter_json['fan'] : null,
                'is_temp_error' => $vend->is_temp_error,
                'last_updated_at' => $vend->last_updated_at,
                't1' => $vend->temp,
                'temp_updated_at' => $vend->temp_updated_at,
                't2' => $vend->parameter_json && isset($vend->parameter_json['t2']) ? $vend->parameter_json['t2'] : null,
                't3' => $vend->parameter_json && isset($vend->parameter_json['t3']) ? $vend->parameter_json['t3'] : null,
                't4' => $vend->parameter_json && isset($vend->parameter_json['t4']) ? $vend->parameter_json['t4'] : null,
                'firmware_ver' => $vend->parameter_json && isset($vend->parameter_json['Ver']) ? $vend->parameter_json['Ver'] : null,
                'apk_ver' => $vend->apk_ver_json && isset($vend->apk_ver_json['apkver']) ? $vend->apk_ver_json['apkver'] : null,
                'apk_ver_build_time' => $vend->apk_ver_json && isset($vend->apk_ver_json['buildtime']) ? $vend->apk_ver_json['buildtime'] : null,
                'location_type_name' => $vend->customer && $vend->customer->locationType ? $vend->customer->locationType->name : null,
                'account_manager_name' => $vend->customer->account_manager_json && isset($vend->customer->account_manager_json['name']) ? $vend->customer->account_manager_json['name'] : null,
            ],
        ]);

        $this->historyService->syncVendCustomerMovement($vend, $vend->customer, false);

        // callback to cms to unbind vendcode — env() is unreliable under
        // config:cache, and a CMS outage must not abort the local unbind
        if (($cmsUrl = config('app.cms_url')) && $vend->customer && $vend->customer->person_id) {
            rescue(fn () => Http::get($cmsUrl.'/api/person/'.$vend->customer->person_id.'/detach-vendcode'));
        }

        $vend->customer_id = null;
        $vend->save();

        if ($returnUrl == 'vends') {
            return redirect()->route('vends.edit', [$vendID]);
        } elseif ($returnUrl == 'settings') {
            return redirect()->route('settings.edit', [$vendID]);
        } elseif ($returnUrl == 'customers') {
            return redirect()->route('customers.edit', [$customerID]);
        } else {
            return redirect()->back();
        }
    }

    public function unbindCustomerDeactivate($vendID, $returnUrl = null)
    {
        $vend = Vend::findOrFail($vendID);
        $customerID = $vend->customer_id;

        $vend->customer->update([
            'is_active' => false,
            'termination_date' => Carbon::now()->toDateString(),
            'snap_parameter_json' => $vend->parameter_json,
            'snap_vend_channels_json' => $vend->vend_channels_json,
            'snap_vend_channel_error_logs_json' => $vend->vend_channel_error_logs_json,
            'snap_vend_status_json' => [
                'coin_count' => $vend->parameter_json && isset($vend->parameter_json['CoinCnt']) ? $vend->parameter_json['CoinCnt'] / 100 : null,
                'is_door_open' => $vend->parameter_json && isset($vend->parameter_json['door']) ? ($vend->parameter_json['door'] == 'open' ? true : false) : false,
                'is_mqtt' => $vend->is_mqtt,
                'is_mqtt_active' => $vend->is_mqtt_active,
                'mqtt_last_updated_at' => $vend->mqtt_last_updated_at,
                'is_online' => $vend->is_online,
                'is_sensor' => $vend->parameter_json && isset($vend->parameter_json['Sensor']) ? ($vend->parameter_json['Sensor'] % 2 == 0 ? true : false) : false,
                'fan_speed' => $vend->parameter_json && isset($vend->parameter_json['fan']) ? $vend->parameter_json['fan'] : null,
                'is_temp_error' => $vend->is_temp_error,
                'last_updated_at' => $vend->last_updated_at,
                't1' => $vend->temp,
                'temp_updated_at' => $vend->temp_updated_at,
                't2' => $vend->parameter_json && isset($vend->parameter_json['t2']) ? $vend->parameter_json['t2'] : null,
                't3' => $vend->parameter_json && isset($vend->parameter_json['t3']) ? $vend->parameter_json['t3'] : null,
                't4' => $vend->parameter_json && isset($vend->parameter_json['t4']) ? $vend->parameter_json['t4'] : null,
                'firmware_ver' => $vend->parameter_json && isset($vend->parameter_json['Ver']) ? $vend->parameter_json['Ver'] : null,
                'apk_ver' => $vend->apk_ver_json && isset($vend->apk_ver_json['apkver']) ? $vend->apk_ver_json['apkver'] : null,
                'apk_ver_build_time' => $vend->apk_ver_json && isset($vend->apk_ver_json['buildtime']) ? $vend->apk_ver_json['buildtime'] : null,
                'location_type_name' => $vend->customer && $vend->customer->locationType ? $vend->customer->locationType->name : null,
                'account_manager_name' => $vend->customer->account_manager_json && isset($vend->customer->account_manager_json['name']) ? $vend->customer->account_manager_json['name'] : null,
            ],
        ]);

        $this->historyService->syncVendCustomerMovement($vend, $vend->customer, false);

        // callback to cms to unbind vendcode — env() is unreliable under
        // config:cache, and a CMS outage must not abort the local unbind
        if (($cmsUrl = config('app.cms_url')) && $vend->customer && $vend->customer->person_id) {
            rescue(fn () => Http::get($cmsUrl.'/api/person/'.$vend->customer->person_id.'/detach-vendcode'));
        }

        $vend->customer_id = null;
        $vend->save();

        if ($returnUrl == 'vends') {
            return redirect()->route('vends.edit', [$vendID]);
        } elseif ($returnUrl == 'settings') {
            return redirect()->route('settings.edit', [$vendID]);
        } elseif ($returnUrl == 'customers') {
            return redirect()->route('customers.edit', [$customerID]);
        } else {
            return redirect()->back();
        }
    }

    public function exportChannelExcel(Request $request)
    {
        $vendChannels = DB::table('vend_channels')
            // Raw query builder - no Eloquent scope reaches this, so the
            // "Access Product(s)" narrowing has to be applied by hand.
            ->tap(fn ($query) => ProductAccess::applyToColumn($query, 'vend_channels.product_id'))
            ->leftJoin('products', 'products.id', '=', 'vend_channels.product_id')
            ->leftJoin('vends', 'vends.id', '=', 'vend_channels.vend_id')
            ->leftJoin('customers', 'customers.id', '=', 'vends.customer_id')
            ->leftJoin('operators', 'operators.id', '=', 'customers.operator_id')
            ->leftJoin('categories', 'categories.id', '=', 'customers.category_id')
            ->leftJoin('category_groups', 'category_groups.id', '=', 'categories.category_group_id')
            ->select(
                'customers.code AS customer_code',
                'customers.name AS customer_name',
                'products.code AS product_code',
                'products.name AS product_name',
                'vend_channels.code AS channel_code',
                'vend_channels.amount',
                'vend_channels.capacity',
                'vend_channels.qty',
                DB::raw(VendCode::sqlLabel().' AS vend_code'), // "C6001" for a CityBox chiller
                'vends.name AS vend_name',
            )
            ->where('capacity', '>', 0)
            ->whereNotNull('vends.customer_id');
        $vendChannels = $this->filterVendChannelsDB($vendChannels, $request);
        $vendChannels = $this->filterOperatorDB($vendChannels, 'vends');
        // Apply operators array filter from the UI (filterOperatorDB only enforces user's own operator restriction)
        if ($request->operators) {
            $operators = is_array($request->operators) ? $request->operators : [$request->operators];
            $operators = array_filter($operators);
            if (! empty($operators) && ! in_array('all', $operators)) {
                $vendChannels = $vendChannels->whereIn('vends.operator_id', $operators);
            }
        }
        $vendChannels = $vendChannels->get();

        // dd($vendChannels);
        return (new FastExcel($this->yieldOneByOne($vendChannels)))->download('Vend_channels_'.Carbon::now()->toDateTimeString().'.xlsx', function ($vendChannel) {
            return [
                'Machine ID' => isset($vendChannel->vend_code) ? $vendChannel->vend_code : '',
                'Customer Name' => $vendChannel->customer_name
                    ? (($vendChannel->customer_code ? $vendChannel->customer_code.' ' : '').$vendChannel->customer_name)
                    : ($vendChannel->vend_name ?? ''),
                'Channel' => isset($vendChannel->channel_code) ? $vendChannel->channel_code : '',
                'Product Code' => isset($vendChannel->product_code) ?
                    $vendChannel->product_code :
                    '',
                'Product Name' => isset($vendChannel->product_name) ?
                    $vendChannel->product_name :
                    '',
                'Qty' => isset($vendChannel->qty) ? $vendChannel->qty : '',
                'Capacity' => isset($vendChannel->capacity) ? $vendChannel->capacity : '',
                'Price' => isset($vendChannel->amount) ? $vendChannel->amount / 100 : 0,
                'Balance Percent(%)' => isset($vendChannel->capacity) && $vendChannel->capacity > 0 ? round($vendChannel->qty / $vendChannel->capacity * 100) : 0,
            ];
        });
    }

    public function edit(Request $request, $id)
    {
        $vend = Vend::query()
            ->with([
                'customer',
                'customer.deliveryAddress',
                'customer.contact',
                'logs',
                // modemUnit + modemType:is_resetable are needed by the
                // "Reset Modem" button on the Advance Control page.
                'modemUnit',
                'modemUnit.modemType:id,name,is_resetable',
            ])
            ->leftJoin('customers', 'customers.id', '=', 'vends.customer_id')
            ->leftJoin('location_types', 'location_types.id', '=', 'customers.location_type_id')
            ->leftJoin('operators', 'operators.id', '=', 'vends.operator_id')
            ->leftJoin('product_mappings', 'product_mappings.id', '=', 'vends.product_mapping_id')
            ->leftJoin('addresses', function ($query) {
                $query->on('addresses.modelable_id', '=', 'customers.id')
                    ->where('addresses.modelable_type', '=', 'App\Models\Customer')
                    ->where('addresses.type', '=', 2)
                    ->limit(1);
            })
            ->where('vends.id', $id)
            ->select(
                'vends.id',
                'vends.code',
                'vends.code_prefix',
                // FK required by the eager-loaded `modemUnit` belongsTo
                // relationship — omitting it would leave modemUnit null.
                'vends.modem_unit_id',
                // Advance Control shows a smart freezer its own buttons (no VMC, no modem).
                'vends.machine_type',
                'vends.apk_version_code',
                'customers.id AS customer_id',
                DB::raw('CASE WHEN customers.person_id IS NOT NULL THEN CONCAT(IFNULL(customers.virtual_customer_code, \'\')," (",IFNULL(customers.virtual_customer_prefix, \'\'),")") ELSE customers.code END AS customer_code'),
                'customers.name AS customer_name',
                'customers.person_id',
                'vends.begin_date',
                'vends.termination_date',
                DB::raw('CASE WHEN vends.is_testing THEN true ELSE false END AS is_testing'),
                DB::raw('CASE WHEN vends.is_active THEN true ELSE false END AS is_active'),
            )
            ->first();

        return Inertia::render('Vend/Edit', [
            'adminCustomerOptions' => CustomerResource::collection(
                Customer::query()
                    ->select(
                        'id',
                        'code',
                        'name',
                        'is_active',
                        'person_id',
                        'person_json',
                        'virtual_customer_code',
                        'virtual_customer_prefix',
                        'operator_id'
                    )
                    ->doesntHave('vend')
                    ->orderBy('created_at', 'desc')
                    ->get()
            ),
            'countries' => CountryResource::collection(Country::orderBy('sequence')->orderBy('name')->get()),
            'operatorOptions' => OperatorResource::collection(
                Operator::all()
            ),
            'type' => 'update',
            'vend' => $vend,
        ]);
    }

    public function logs(Request $request, Vend $vend)
    {
        $perPage = (int) $request->input('per_page', 10);

        // Ensure real-time connectivity/temp mathematical alerts are forcefully written
        // to the database log before fetching the response so the UI and history align
        if ($vend->is_active && ! $vend->is_testing) {
            (new \App\Jobs\DetectTempTrends($vend->id, true))->handle();
        }

        // Vend logs are only retained for 90 days. Constrain the query so the
        // pagination/total reflects the retention policy even if the daily
        // prune command (delete:vend-log) hasn't run yet.
        $retentionCutoff = Carbon::now()->subDays(90);

        $logs = $vend->eventLogs()
            ->select(['id', 'event', 'subject', 'context', 'occurred_at', 'created_at'])
            ->where(function ($query) use ($retentionCutoff) {
                $query->where('occurred_at', '>=', $retentionCutoff)
                    ->orWhere(function ($q) use ($retentionCutoff) {
                        $q->whereNull('occurred_at')
                            ->where('created_at', '>=', $retentionCutoff);
                    });
            })
            ->orderByDesc('occurred_at')
            ->paginate($perPage > 0 ? $perPage : 10);

        return response()->json([
            'data' => $logs->items(),
            'meta' => [
                'current_page' => $logs->currentPage(),
                'per_page' => $logs->perPage(),
                'has_more_pages' => $logs->hasMorePages(),
                'next_page' => $logs->currentPage() + 1,
                'total' => $logs->total(),
            ],
        ]);
    }

    /**
     * Coin-float change history for one machine over the retention window
     * (default 14 days). Powers the Coin Float pop-up on the Customer Index:
     * the table shows the latest changes and the CSV export dumps the full
     * window. Rows are already written only on actual change (see
     * SyncVendParameter), so this is a single indexed range scan on
     * (vend_id, created_at) with no aggregation.
     */
    public function coinFloatHistory(Request $request, Vend $vend)
    {
        $days = (int) $request->input('days', 14);
        if ($days <= 0 || $days > 14) {
            $days = 14; // hard-capped to the retention window
        }
        $cutoff = Carbon::now()->subDays($days);

        $logs = \App\Models\VendCoinFloatLog::query()
            ->select(['id', 'coin_cnt', 'prev_coin_cnt', 'delta', 'coin_stat', 'created_at'])
            ->where('vend_id', $vend->id)
            ->where('created_at', '>=', $cutoff)
            ->orderByDesc('created_at')
            ->limit(5000) // safety cap; a machine won't change coin float this often in 14d
            ->get();

        return response()->json([
            'vend_code' => $vend->code,
            'days' => $days,
            'data' => $logs,
        ]);
    }

    public function editProducts(Request $request, $vendId)
    {
        $vend = Vend::findOrFail($vendId);
        $channels = $request->channels;

        // "Access Product(s)": a restricted user must not be able to remap a
        // slot they cannot see, nor claim someone else's slot for one of their
        // own SKUs. Both the current AND the target product have to be allowed.
        $allowedProductIds = ProductAccess::current();

        foreach ($channels as $channel) {
            if ($channel['product_id'] === $channel['edited_product_id']) {
                continue;
            } else {
                // Only a NON-NULL product on either side has to be allowed. NULL
                // means "empty slot", so clearing your own product and filling a
                // vacant slot with it both stay possible.
                $blockedChange = $allowedProductIds !== null
                    && collect([$channel['product_id'], $channel['edited_product_id']])
                        ->filter(fn ($productId) => $productId !== null)
                        ->contains(fn ($productId) => ! ProductAccess::allows($allowedProductIds, $productId));

                if ($blockedChange) {
                    abort(403, __('You do not have access to one of the products in this channel change.'));
                }

                $vendChannel = VendChannel::findOrFail($channel['id']);
                $vendChannel->update([
                    'product_id' => $channel['edited_product_id'],
                ]);
            }
        }
        SaveVendChannelsJson::dispatch($vend->id)->onQueue('default');
    }

    public function dispenseProduct(Request $request)
    {
        $channelId = $request->channel_id;
        $vendChannel = VendChannel::findOrFail($channelId);

        $orderId = $this->runningNumberService->getVendOrderID($vendChannel->vend);

        $result = $this->vendDispenseService->getSingleParam([
            'orderId' => $orderId,
            'amount' => 0,
            'vendCode' => $vendChannel->vend->code,
            'productCode' => 0,
            'productName' => '',
            'channelCode' => $vendChannel->code,
            'paymentMethod' => 11,
        ]);

        $paymentGatewayLog = PaymentGatewayLog::create([
            'order_id' => $orderId,
            'amount' => 0,
            'vend_channel_code' => $vendChannel->code,
            'vend_channel_id' => $vendChannel->id,
            'vend_code' => $vendChannel->vend->code,
            'vend_id' => $vendChannel->vend->id,
            'status' => 2,
        ]);

        $dataArr = [
            'fid' => $vendChannel->id,
            'result' => $result,
            'key' => $vendChannel->vend && $vendChannel->vend->private_key ? $vendChannel->vend->private_key : '123456789110138A',
        ];

        $this->vendDispenseService->dispense($paymentGatewayLog->id, 'CM'.$vendChannel->vend->code, $dataArr);

        return true;
    }

    public function replaceProductMapping($id)
    {
        $vend = Vend::findOrFail($id);

        $newMappingId = $vend->upcoming_product_mapping_id;
        // withoutGlobalScopes, like every other guard call site: the operator scope would hide a
        // cross-operator mapping, the guard would see null ("unbind — allowed") and fail open
        // while the raw id below still gets bound.
        $newProductMapping = ProductMapping::withoutGlobalScopes()->find($newMappingId);

        // Machine-type ↔ mapping guard: the stored upcoming normally passed the bind-time check,
        // but presets and pre-guard legacy rows can still queue a wrong-kind mapping.
        Vend::assertMappingMatchesMachineType(
            $newProductMapping,
            $vend->machine_type,
            'upcoming_product_mapping_id',
            'Upcoming Product Mapping'
        );

        $vend->product_mapping_id = $newMappingId;

        $newUpcomingId = $newProductMapping ? $newProductMapping->upcoming_product_mapping_id : null;
        // Guard: upcoming must never equal the newly-set product_mapping_id (Gap 3 fix)
        if ($newUpcomingId == $newMappingId) {
            $newUpcomingId = null;
        }
        // A preset upcoming of the wrong machine kind must not be queued onto this vend —
        // drop it silently (the mapping's preset is the mapping author's problem, not a
        // reason to fail THIS changeover, which is already type-checked above).
        if ($newUpcomingId && ! Vend::mappingMatchesMachineType(
            ProductMapping::withoutGlobalScopes()->find($newUpcomingId),
            $vend->machine_type
        )) {
            \Illuminate\Support\Facades\Log::warning('replaceProductMapping: dropped preset upcoming mapping (machine-type mismatch)', [
                'vend_id' => $vend->id,
                'preset_upcoming_product_mapping_id' => $newUpcomingId,
                'vend_machine_type' => $vend->machine_type,
            ]);
            $newUpcomingId = null;
        }
        $vend->upcoming_product_mapping_id = $newUpcomingId;
        $vend->binded_at = Carbon::now();

        $vend->save();

        return redirect()->back();
    }

    public function promoteUpcomingProductMapping(Request $request, $id)
    {
        $validated = $request->validate([
            'upcoming_product_mapping_id' => ['required', 'integer', 'exists:product_mappings,id'],
        ]);

        $vend = Vend::findOrFail($id);

        if (! \App\Support\MachineSettingsAccess::mappingAllowed($request->user(), $validated['upcoming_product_mapping_id'], $vend)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'upcoming_product_mapping_id' => __('This mapping belongs to another operator.'),
            ]);
        }

        // Machine-type ↔ mapping guard — this endpoint takes a raw mapping id, so it must
        // pass the same gate as the Setting/Edit bind.
        Vend::assertMappingMatchesMachineType(
            ProductMapping::withoutGlobalScopes()->find($validated['upcoming_product_mapping_id']),
            $vend->machine_type,
            'upcoming_product_mapping_id',
            'Upcoming Product Mapping'
        );

        $vend->product_mapping_id = $validated['upcoming_product_mapping_id'];
        $vend->upcoming_product_mapping_id = null;
        $vend->binded_at = Carbon::now();
        $vend->save();

        // DEPRECATED (2026-07): prefix→mapping binding retired — promoting no
        // longer writes into the product_mapping_vend_prefix pivot (kept
        // read-only for historical data).

        return redirect()->back();
    }

    public function uploadAttachment(Request $request, $id)
    {
        $vend = Vend::findOrFail($id);

        if ($request->files) {
            $files = $request->file('files');
            $dir = 'sys/vends';
            $storedPath = $files->storePublicly($dir);
            $fileName = basename($storedPath);
            $url = Storage::url($storedPath);
            $vend->attachments()->create([
                'type' => 1,
                'full_url' => $url,
                'local_url' => $dir.'/'.$fileName,
            ]);
        }

        return true;
    }

    private function processVendTempTiming($vendTemps)
    {
        if ($vendTemps) {
            for ($i = 0; $i < count($vendTemps); $i++) {
                if ($i > 0) {
                    $past = Carbon::parse($vendTemps[$i - 1]['created_at']);
                    $current = Carbon::parse($vendTemps[$i]['created_at']);
                    $temPast = null;
                    $temCurrent = null;
                    if ($past->diffInMinutes($current) >= 10) {
                        $temPast = $past;
                        $temCurrent = $temPast->copy()->addMinutes(10);
                        while ($temCurrent->diffInMinutes($current) >= 10) {
                            $vendTemps->push([
                                'value' => 'NaN',
                                'created_at' => $temCurrent->copy()->jsonSerialize(),
                            ]);
                            $temPast = $temCurrent;
                            $temCurrent = $temCurrent->copy()->addMinutes(10);
                        }
                    }
                    if ($i == count($vendTemps) - 1 and $current->diffInMinutes(Carbon::now()) >= 10) {
                        $temCurrent = $current;
                        while ($temCurrent->diffInMinutes(Carbon::now()) >= 10) {
                            $vendTemps->push([
                                'value' => 'NaN',
                                'created_at' => $temCurrent->copy()->jsonSerialize(),
                            ]);
                            $temCurrent = $temCurrent->copy()->addMinutes(10);
                        }
                    }
                }
            }
        }
    }

    /**
     * Pre-Search aggregate cards for Vend/CustomerIndex ("Last 30 days" +
     * "Current"), computed across ALL rows matching the current filters —
     * deliberately NOT capped by numberPerPage. Used on the initial page load
     * (autoload=false) so the operator sees fleet-level numbers before
     * clicking Search; the heavy table query stays Search-only.
     *
     * The math mirrors, 1:1, what the page shows after a Search:
     *  - the backend $totals block in indexCustomer() for the L30d card, and
     *  - CustomerIndex.vue's `currentStats` computed for the Current card
     *    (same per-metric denominators, same fleet-relative green baseline).
     * Keep all three in sync when changing any of them.
     *
     * Only the slim set of columns the card math needs is selected (no eager
     * loads, no VendResource) — see the OpsJob/Edit QUIC lesson: never ship
     * heavy payloads for ancillary UI.
     */
    /**
     * Whole-cluster customer id set for the "Grouped?" toggle on the Operation
     * Dashboard (Live Status). Sites matching the CURRENT filters, EXPANDED to
     * include every member of any group they belong to — so a co-located
     * cluster travels together and is never split by the other filters.
     *
     * Uses a slim id-only query mirroring the Live Status join set (so every
     * filterVendsDB / filterOperatorDB branch resolves its tables), then unions
     * the sibling ids. Returns an int[] (possibly empty when nothing matches).
     */
    /**
     * Row source shared by the Operation Dashboard grid (indexCustomer), its
     * Grouped? seed (groupedExpandedIds) and its pre-Search cards
     * (computeCustomerIndexCardStats), so the three can never drift apart —
     * a card drawn from a different population than the grid is the leak
     * signature CLAUDE.md warns about.
     *
     * Rooted at customers: one row per site (plus one per extra machine on a
     * multi-machine site). With $includeUnboundVends the vends join flips to
     * a RIGHT JOIN, so a machine with no site (vends.customer_id NULL) still
     * yields a row — one whose customers.* columns are all NULL. That is the
     * only way such a row can arise, so `customers.id IS NULL` is the
     * "unbound machine" test everywhere downstream. Two consequences:
     *
     *  - Customer's OperatorCustomerFilterScope (an EXISTS on
     *    customers.operator_id) would silently drop every unbound row for a
     *    non-HIPL viewer, so it is lifted here and the viewer ceiling is
     *    re-applied by filterOperatorDB on customerIndexOperatorColumn()
     *    instead. Every caller must pass that column, never bare 'customers'.
     *    Prod check 2026-09-06: vends.operator_id equals customers.operator_id
     *    on every bound machine, so the COALESCE ceiling moves no bound row.
     *  - The operators join follows the same COALESCE so an unbound row still
     *    carries operator_code / operator_name / gst_vat_rate.
     *
     * With the toggle off the query is byte-identical to the pre-toggle one.
     * Join-sensitive (see indexCustomer): add columns, not joins.
     */
    private function customerIndexBaseQuery(bool $includeUnboundVends)
    {
        $query = Customer::query();

        if ($includeUnboundVends) {
            $query->withoutGlobalScope(OperatorCustomerFilterScope::class)
                ->rightJoin('vends', 'vends.customer_id', '=', 'customers.id');
        } else {
            $query->leftJoin('vends', 'vends.customer_id', '=', 'customers.id');
        }

        $query->leftJoin('categories', 'categories.id', '=', 'customers.category_id')
            ->leftJoin('category_groups', 'category_groups.id', '=', 'categories.category_group_id')
            ->leftJoin('location_types', 'location_types.id', '=', 'customers.location_type_id');

        if ($includeUnboundVends) {
            $query->leftJoin('operators', 'operators.id', '=', DB::raw('COALESCE(customers.operator_id, vends.operator_id)'));
        } else {
            $query->leftJoin('operators', 'operators.id', '=', 'customers.operator_id');
        }

        // "Access Product(s)": a restricted viewer only sees channels holding
        // their own products, so drop machines with none - they would render
        // as empty rows. Here, not in the grid, so the Grouped? seed and the
        // pre-Search cards count the same population.
        $ownChannelSql = ProductAccess::vendHasChannelSql('vends.id');
        if ($ownChannelSql !== null) {
            $query->whereRaw($ownChannelSql);
        }

        return $query
            ->leftJoin('product_mappings', 'product_mappings.id', '=', 'vends.product_mapping_id')
            ->leftJoin('zones', 'zones.id', '=', 'customers.zone_id')
            ->leftJoin('addresses', function ($query) {
                $query->on('addresses.modelable_id', '=', 'customers.id')
                    ->where('addresses.modelable_type', '=', 'App\Models\Customer')
                    ->where('addresses.type', '=', 2);
            })
            ->leftJoin('vend_configs', 'vend_configs.id', '=', 'vends.vend_config_id')
            ->leftJoin('vend_prefixes', 'vend_prefixes.id', '=', 'vends.vend_prefix_id')
            // Card terminal type (Nayax / Nets / Nets-Auresys / PAX / MLS). Joined so we
            // can SELECT card_terminals.name AS card_terminal_name and expose
            // it on the Customer Index "Card Terminal" badge / filter without
            // an N+1 lazy load.
            ->leftJoin('card_terminals', 'card_terminals.id', '=', 'vends.card_terminal_id');
    }

    /**
     * Column filterOperatorDB pins the viewer ceiling to on the Operation
     * Dashboard. See customerIndexBaseQuery() for why it changes shape.
     *
     * @return string|\Illuminate\Contracts\Database\Query\Expression
     */
    private function customerIndexOperatorColumn(bool $includeUnboundVends)
    {
        return $includeUnboundVends
            ? DB::raw('COALESCE(customers.operator_id, vends.operator_id)')
            : 'customers';
    }

    /**
     * Grouped? seed: the ids the grid is restricted to when the toggle is on.
     * Runs the grid's own filter chain on the grid's own row source, then
     * widens every matched site to its whole cluster.
     *
     * @return array{customers: int[], unbound_vends: int[]} matched site ids ∪
     *                                                       their group-mates; and, only when "Include unbound?" is on, the
     *                                                       vend ids of the matched site-less machines — they have no
     *                                                       customers.id to whitelist, so the grid ORs them in by vends.id.
     */
    private function groupedExpandedIds(Request $request): array
    {
        $includeUnboundVends = $request->boolean('include_unbound_vends');
        $seed = $this->customerIndexFilteredQuery($request);

        $unboundVendIds = $includeUnboundVends
            ? (clone $seed)->whereNull('customers.id')->distinct()->pluck('vends.id')->map(fn ($v) => (int) $v)->all()
            : [];

        // An unbound row plucks a NULL customers.id — drop it here rather than
        // with a WHERE so the toggle-off SQL stays exactly as it was.
        $seedIds = array_values(array_filter($seed->distinct()->pluck('customers.id')->all()));

        if (empty($seedIds)) {
            return ['customers' => [], 'unbound_vends' => $unboundVendIds];
        }

        $groupIds = DB::table('customers')
            ->whereIn('id', $seedIds)
            ->whereNotNull('customer_group_id')
            ->distinct()
            ->pluck('customer_group_id')
            ->all();

        if (empty($groupIds)) {
            return ['customers' => $seedIds, 'unbound_vends' => $unboundVendIds]; // no grouped sites in the match → no expansion
        }

        $siblingIds = DB::table('customers')
            ->whereIn('customer_group_id', $groupIds)
            ->pluck('id')
            ->all();

        return [
            'customers' => array_values(array_unique(array_merge($seedIds, $siblingIds))),
            'unbound_vends' => $unboundVendIds,
        ];
    }

    /**
     * The grid's own row source, filter chain and viewer ceiling, unordered (sorting is irrelevant
     * for an aggregate or an id pluck, and some sort keys reference SELECT aliases a slim query
     * does not expose). The cards, the Grouped? seed and Needs attention all start here, so none
     * of them can count a different population from the rows the grid shows.
     */
    private function customerIndexFilteredQuery(Request $request)
    {
        $includeUnboundVends = $request->boolean('include_unbound_vends');
        $query = $this->customerIndexBaseQuery($includeUnboundVends);
        $query = $this->filterVendsDB($query, $request);
        $query = $this->filterOperatorDB($query, $this->customerIndexOperatorColumn($includeUnboundVends));

        return $query->reorder();
    }

    /**
     * Operation Dashboard "Needs attention" (Brian, 2026-10-17): the pre-Search section listing
     * machines that need someone now. Fetched by the page after it renders, with the page's own
     * query string, so the section counts the same machines as the cards above it.
     */
    public function customerIndexAttention(Request $request, CriticalAttention $attention)
    {
        $population = $this->customerIndexAttentionPopulation($request);

        return response()->json($attention->forVendIds($population, null, $this->customerIndexNoSiteServerPricePopulation($request)));
    }

    /**
     * Machines set to Server Price with no Site that are still in use (Brian, 2026-11-24, IDN 10030 sold at Rp1 and
     * Rp99.900 with no Site bound). The page lists Sites, so such a machine is never in its population: read here with
     * "Include unbound?" switched on — the page's other filters and the viewer ceiling still apply — and only for a
     * viewer who may list unbound machines (the toggle's own gate, applied by applyCustomerIndexRequestDefaults).
     *
     * @return int[]
     */
    private function customerIndexNoSiteServerPricePopulation(Request $request): array
    {
        if (! auth()->user()?->can('admin-access vend-customers')) {
            return [];
        }
        // A fresh request, never duplicate(): a JSON request's duplicate shares its input bag, so the merges below
        // would leak into the page's own population.
        $unbound = new Request(array_merge($request->all(), ['include_unbound_vends' => true]));

        return CriticalAttention::noSiteServerPriceQuery($this->customerIndexAttentionPopulationQuery($unbound))
            ->distinct()
            ->pluck('vends.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * The red count on the Operation Dashboard's "Show Alert/Error" button (Brian, 2026-10-19: "like
     * unread, how many messages unread with the numbering and the red badges"). Fetched after paint
     * with the page's own query string, so it counts what the button would list (MachineAlerts).
     */
    public function customerIndexAlertCount(Request $request, MachineAlerts $alerts)
    {
        $population = $this->customerIndexAttentionPopulation($request);
        $result = $alerts->forVendIds($population);

        return response()->json(['total' => $result['total'], 'machine_count' => count($population)]);
    }

    /** @return int[] the machines the pre-Search cards count — the population of both endpoints above */
    private function customerIndexAttentionPopulation(Request $request): array
    {
        return $this->customerIndexAttentionPopulationQuery($request)
            ->whereNotNull('vends.id')
            ->distinct()
            ->pluck('vends.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function customerIndexAttentionPopulationQuery(Request $request)
    {
        $this->applyCustomerIndexRequestDefaults($request);
        // The pre-Search cards' own default (indexCustomer): an untouched Machine Status means Active.
        if (! $request->filled('status') && ! $request->filled('codes') && ! $request->filled('channel_codes')) {
            $request->merge(['status' => 'active']);
        }

        return $this->customerIndexFilteredQuery($request);
    }

    private function computeCustomerIndexCardStats(Request $request): array
    {
        // Same row source and viewer ceiling as the grid, so the cards can
        // never be drawn from a different population than the rows below them.
        $rows = $this->customerIndexFilteredQuery($request)
            ->select([
                'customers.id AS id',
                'customers.id AS customer_id',
                'vends.id AS vend_id',
                'customers.totals_json AS vend_transaction_totals_json',
                'customers.operator_id',
                'customers.contract_commission_type',
                'customers.contract_commission_value',
                'customers.contract_commission_value2',
                'customers.contract_ps_term',
                'customers.is_external_subsidize',
                'customers.external_subsidize_amount',
                'vends.balance_percent',
                'vends.out_of_stock_sku_percent',
                'vends.virtual_vend_records_thirty_days_amount_average',
                // Presence flag only — the full channel JSON is heavy and the
                // card math just needs "does this machine report stock data".
                DB::raw('(vends.vend_channel_totals_json IS NOT NULL) AS has_channel_totals'),
            ])
            ->get();

        // Batched per-collection aggregates (same helpers the Search path
        // uses): Refillable Value + L30d stock-in / # of job done.
        $this->loadAggregates($rows, ['vc_stock', 'last_thirty_days_stock_in']);

        // "# of Job, next day" — replicate Customer::nextOpsJobItem() (oldest
        // pending item whose job is dated >= today) per customer in one query,
        // then keep those whose next job lands tomorrow. Counted per ROW below
        // (a multi-machine customer contributes one row per machine, matching
        // the frontend's per-row currentStats loop).
        $tomorrow = Carbon::tomorrow()->toDateString();
        $customerIds = $rows->pluck('customer_id')->filter()->unique()->values()->all();
        $nextDayCustomerIds = [];
        if (! empty($customerIds)) {
            $placeholders = implode(',', array_fill(0, count($customerIds), '?'));
            $nextDayRows = DB::select("
                SELECT t.customer_id FROM (
                    SELECT oji.customer_id, oj.date,
                           ROW_NUMBER() OVER (PARTITION BY oji.customer_id ORDER BY oji.created_at ASC) AS rn
                    FROM ops_job_items oji
                    INNER JOIN ops_jobs oj ON oj.id = oji.ops_job_id AND oj.date >= CURDATE()
                    WHERE oji.customer_id IN ($placeholders)
                      AND oji.status < 3 AND oji.status <> 99
                ) AS t
                WHERE t.rn = 1 AND DATE(t.date) = ?
            ", array_merge($customerIds, [$tomorrow]));
            $nextDayCustomerIds = array_flip(array_map(fn ($r) => (int) $r->customer_id, $nextDayRows));
        }

        // Operator GST lookup for the PS-family location-fee math (same
        // pre-load the Search path uses).
        $gstRates = DB::table('operators')
            ->pluck('gst_vat_rate', 'id')
            ->map(fn ($v) => (float) $v)
            ->all();

        // Pass 1 — fleet-wide "Overall Avg/day" baseline for the green % card
        // (mean of L30D avg daily sales over VMs that report an avg/day).
        // Cents on both sides here vs dollars on the frontend — the >=
        // comparison is scale-invariant so parity holds.
        $baselineSum = 0.0;
        $baselineN = 0;
        foreach ($rows as $row) {
            $json = $row->vend_transaction_totals_json;
            if (is_array($json) && array_key_exists('vend_records_amount_average_day', $json)) {
                $baselineSum += (float) ($row->virtual_vend_records_thirty_days_amount_average ?? 0);
                $baselineN++;
            }
        }
        $overallAvgDaily = $baselineN > 0 ? $baselineSum / $baselineN : 0.0;

        // Pass 2 — everything else in a single per-row loop.
        $n = $rows->count();
        $sumThirtyDays = 0;          // cents
        $sumStockIn = 0.0;           // cents
        $sumVendEarning = 0;         // cents
        $sumLocationFees = 0;        // cents
        $sumJobsDone = 0;
        $stockTotal = 0;
        $sumQtyBal = 0.0;
        $sumSkuBal = 0.0;
        $errTotal = 0;
        $sumErr = 0.0;
        $greenTotal = 0;
        $greenCount = 0;
        $salesUpTotal = 0;
        $salesUpCount = 0;
        $refill120 = 0;
        $refill150 = 0;
        $refill200 = 0;
        $refill250 = 0;
        $refill300 = 0;
        $refill350 = 0;
        $refill400 = 0;
        $refill450 = 0;
        $nextDayJobCount = 0;
        // Next-day-job subset of each Refillable threshold count — the
        // "Current" Refillable tiles render "total (next-day subset)" per
        // threshold, so both counter families cover all eight thresholds.
        $nextRefill120 = 0;
        $nextRefill150 = 0;
        $nextRefill200 = 0;
        $nextRefill250 = 0;
        $nextRefill300 = 0;
        $nextRefill350 = 0;
        $nextRefill400 = 0;
        $nextRefill450 = 0;

        foreach ($rows as $row) {
            $json = $row->vend_transaction_totals_json;
            if (is_array($json)) {
                // L30d Sales / VendEarning / LocEarning — identical formulas
                // to the Search path's $totals block (incl-GST sales basis,
                // fee net of External Subsidize for VendEarning, gross fee
                // for LocEarning).
                $salesCents = (int) ($json['thirty_days_amount'] ?? 0);
                $grossEarningCents = (int) ($json['thirty_days_gross_profit'] ?? 0);
                $gstRatePct = (float) ($gstRates[$row->operator_id] ?? 0);
                $locationFeeCents = CustomerSummaryAggregator::computeLocationFeeCents(
                    $row->contract_commission_type,
                    $row->contract_commission_value !== null ? (float) $row->contract_commission_value : null,
                    $row->contract_commission_value2 !== null ? (float) $row->contract_commission_value2 : null,
                    $row->contract_ps_term !== null ? (float) $row->contract_ps_term : null,
                    $salesCents,
                    $grossEarningCents,
                    $gstRatePct
                );
                $extSubCents = ($row->is_external_subsidize && $row->external_subsidize_amount !== null)
                    ? (int) round(((float) $row->external_subsidize_amount) * 100)
                    : 0;
                $sumThirtyDays += $salesCents;
                $sumVendEarning += $grossEarningCents - ($locationFeeCents - $extSubCents);
                $sumLocationFees += $locationFeeCents;

                // % of VM, Sales L30D > LMth
                if (array_key_exists('thirty_days_amount', $json) && array_key_exists('last_mth_amount', $json)) {
                    $salesUpTotal++;
                    if ((float) ($json['thirty_days_amount'] ?? 0) > (float) ($json['last_mth_amount'] ?? 0)) {
                        $salesUpCount++;
                    }
                }
                // Today Error rate — only over machines that report one.
                if (array_key_exists('one_day_error_rate', $json)) {
                    $errTotal++;
                    $sumErr += (float) ($json['one_day_error_rate'] ?? 0);
                }
                // % of VM at/above the fleet Overall Avg/day baseline.
                if (array_key_exists('vend_records_amount_average_day', $json)) {
                    $greenTotal++;
                    if ((float) ($row->virtual_vend_records_thirty_days_amount_average ?? 0) >= $overallAvgDaily) {
                        $greenCount++;
                    }
                }
            }

            $sumStockIn += (float) ($row->last_thirty_days_stock_in_amount ?? 0);
            $sumJobsDone += (int) ($row->last_thirty_days_jobs_done_count ?? 0);

            // Stock Qty/SKU Bal — only over machines with channel stock data.
            if ($row->has_channel_totals) {
                $stockTotal++;
                $sumQtyBal += (float) ($row->balance_percent ?? 0);
                $sumSkuBal += 100 - (float) ($row->out_of_stock_sku_percent ?? 0);
            }

            // Refillable Value thresholds — /100 to currency units, matching
            // VendResource's serialisation the frontend compares against.
            $refillVal = ((float) ($row->actual_stock_in_value ?? 0)) / 100;
            if ($refillVal > 120) {
                $refill120++;
            }
            if ($refillVal > 150) {
                $refill150++;
            }
            if ($refillVal > 200) {
                $refill200++;
            }
            if ($refillVal > 250) {
                $refill250++;
            }
            if ($refillVal > 300) {
                $refill300++;
            }
            if ($refillVal > 350) {
                $refill350++;
            }
            if ($refillVal > 400) {
                $refill400++;
            }
            if ($refillVal > 450) {
                $refill450++;
            }

            if (isset($nextDayCustomerIds[(int) $row->customer_id])) {
                $nextDayJobCount++;
                // Refillable thresholds restricted to this next-day machine.
                if ($refillVal > 120) {
                    $nextRefill120++;
                }
                if ($refillVal > 150) {
                    $nextRefill150++;
                }
                if ($refillVal > 200) {
                    $nextRefill200++;
                }
                if ($refillVal > 250) {
                    $nextRefill250++;
                }
                if ($refillVal > 300) {
                    $nextRefill300++;
                }
                if ($refillVal > 350) {
                    $nextRefill350++;
                }
                if ($refillVal > 400) {
                    $nextRefill400++;
                }
                if ($refillVal > 450) {
                    $nextRefill450++;
                }
            }
        }

        return [
            // All-rows machine count — drives the (Avg / VM) figures.
            'vmCount' => $n,
            // Same keys/units (currency units, not cents) as the Search
            // path's `totals` prop so the template can swap sources directly.
            'totals' => [
                'thirtyDays' => $sumThirtyDays / 100,
                'thirthyDaysStockIn' => $sumStockIn / 100,
                'thirtyDaysVendingEarning' => $sumVendEarning / 100,
                'thirtyDaysLocationFees' => $sumLocationFees / 100,
                'thirtyDaysJobsDone' => $sumJobsDone,
            ],
            // Same shape as CustomerIndex.vue's `currentStats` computed.
            'current' => [
                'total' => $n,
                'stockTotal' => $stockTotal,
                'errTotal' => $errTotal,
                'stockQtyBal' => $stockTotal > 0 ? $sumQtyBal / $stockTotal : 0,
                'stockSkuBal' => $stockTotal > 0 ? $sumSkuBal / $stockTotal : 0,
                'todayError' => $errTotal > 0 ? $sumErr / $errTotal : 0,
                'greenCount' => $greenCount,
                'greenTotal' => $greenTotal,
                'greenPct' => $greenTotal > 0 ? ($greenCount / $greenTotal) * 100 : 0,
                'refillableOver120' => $refill120,
                'refillableOver150' => $refill150,
                'refillableOver200' => $refill200,
                'refillableOver250' => $refill250,
                'refillableOver300' => $refill300,
                'refillableOver350' => $refill350,
                'refillableOver400' => $refill400,
                'refillableOver450' => $refill450,
                'salesUpCount' => $salesUpCount,
                'salesUpTotal' => $salesUpTotal,
                'salesUpPct' => $salesUpTotal > 0 ? ($salesUpCount / $salesUpTotal) * 100 : 0,
                'nextDayJobCount' => $nextDayJobCount,
                // Next-day-job subset per Refillable threshold (parenthesised
                // figure on the "Current" Refillable tiles).
                'nextDayRefillableOver120' => $nextRefill120,
                'nextDayRefillableOver150' => $nextRefill150,
                'nextDayRefillableOver200' => $nextRefill200,
                'nextDayRefillableOver250' => $nextRefill250,
                'nextDayRefillableOver300' => $nextRefill300,
                'nextDayRefillableOver350' => $nextRefill350,
                'nextDayRefillableOver400' => $nextRefill400,
                'nextDayRefillableOver450' => $nextRefill450,
            ],
        ];
    }

    /**
     * "Access Product(s)": strip whole-machine money off a page of index rows.
     *
     * Every figure below is summed over EVERY product in the machine (or the
     * whole site), so for a restricted viewer it describes other parties'
     * revenue as much as their own, and there is no per-product share to
     * derive - vend_records' grain is date x machine, the ops-job money is
     * ops_job_item_channels x vend_channels.amount over the full planogram,
     * and the location-fee rates are tiered on TOTAL site sales.
     *
     * Called in TWO passes wherever a page of rows is built (indexCustomer,
     * customerIndexAggregates): once the moment the rows are materialised
     * (kills the blob before any consumer reads it) and once after
     * loadAggregates() / the settlement loop (kills the figures those stamp
     * from raw SQL that never touched the blob). Blanking only at the end is
     * not enough - $totals, the location-fee loop and loadAggregates'
     * derived-fields loop all read the blob before that point.
     *
     * Stock QUANTITIES and error rates are deliberately left alone: they carry
     * no money, and the stock VALUE columns (total_stock_amount /
     * total_stock_cost / actual_stock_in_value) are already product-filtered
     * at source by ProductAccess::applyToColumn() in loadAggregates().
     */
    /**
     * Every row field stripWholeMachineMoney() blanks. Also the blacklist the
     * sort guard in indexCustomer() uses - ordering by a column whose value is
     * hidden still ranks the page by that hidden money.
     *
     * NOTE what is deliberately absent: total_stock_amount,
     * total_full_load_amount, total_stock_cost and actual_stock_in_value are
     * money too, but loadAggregates() computes them from vend_channels through
     * ProductAccess::applyToColumn(), so they are already the viewer's OWN
     * share and must stay both visible and sortable.
     */
    private const PRODUCT_RESTRICTED_MONEY_FIELDS = [
        // Denormalised vend_records rollups.
        'vend_transaction_totals_json',
        // GENERATED column: json_extract(vend_transaction_totals_json,
        // '$.vend_records_amount_average_day') - mysql-schema.sql:3510.
        // Blanking the blob alone leaves this carrying the same figure.
        'amount_average_day',
        'virtual_vend_records_thirty_days_amount_average',
        // Whole-site settlement money (customer_period_summaries).
        'location_fees_cents',
        'thirty_days_vending_earning_cents',
        'accumulate_vending_earning_cents',
        'net_loc_fee',
        // ops_job_item_channels x vend_channels.amount, unfiltered.
        'last_thirty_days_stock_in_amount',
        'last_ops_job_amount',
        'last_ops_job_cash_amount',
        'last_ops_job_acc_total_amount',
        'last_second_ops_job_amount',
        'last_second_ops_job_cash_amount',
        'last_second_ops_job_acc_total_amount',
        'next_ops_job_amount',
        'next_ops_job_cash_amount',
        // Derived from the two above - would otherwise survive as a scalar even
        // though both of its inputs are blanked.
        'thirty_days_over_full_load_ratio',
        'thirty_days_stock_in_delta_amount',
        'thirty_days_stock_in_delta_percent',
    ];

    /**
     * Would ordering by this key rank the page by money the viewer cannot see?
     */
    /**
     * Order Operation Dashboard rows by the viewer's OWN product sales - the
     * figure their Sales(qty) column shows - instead of the whole-machine
     * rollup they may not see. Ties keep the incoming (SQL default) order.
     */
    private function sortByScopedSales($rows, string $key, bool $ascending)
    {
        ProductScopedSales::warmFor($rows);

        $ranked = $rows->values()->map(fn ($row, $i) => [
            'row' => $row,
            'i' => $i,
            'value' => ProductScopedSales::forRow($row)[$key] ?? 0,
        ])->all();

        usort($ranked, fn ($a, $b) => ($ascending ? $a['value'] <=> $b['value'] : $b['value'] <=> $a['value'])
            ?: $a['i'] <=> $b['i']);

        return collect(array_column($ranked, 'row'));
    }

    /** One grid row = one (site, machine) pair; either half may be null. */
    private function scopedSalesRowKey($row): string
    {
        return ($row->id ?? '').'-'.(ProductScopedSales::vendIdOf($row) ?? '');
    }

    private function isProductRestrictedSortKey(?string $sortKey): bool
    {
        if ($sortKey === null || $sortKey === '') {
            return false;
        }

        if (in_array($sortKey, self::PRODUCT_RESTRICTED_MONEY_FIELDS, true)) {
            return true;
        }

        // JSON paths, e.g. totals_json->thirty_days_gross_profit. The health
        // half of the same blob (totals_json->two_days_error_rate and friends)
        // stays sortable - it is not money and is not blanked.
        $arrow = strpos($sortKey, '->');
        if ($arrow !== false) {
            return ProductAccess::isMoneyKey(substr($sortKey, $arrow + 2));
        }

        return false;
    }

    private function stripWholeMachineMoney($items): void
    {
        if (! ProductAccess::isRestricted()) {
            return;
        }

        // Sales(qty) for THIS viewer's products, warmed for the whole page in one
        // pair of queries before the per-item loop. Masking alone left the column
        // blank: totals_json is a whole-machine rollup, so every money key gets
        // stripped and the Vue cells (gated on `'today_amount' in ...`) render
        // nothing. See App\Support\ProductScopedSales.
        // Pass the ROWS, not ids: only ProductScopedSales::vendIdOf() knows that
        // `id` means the vend on /vends but the CUSTOMER on /vends/customers,
        // where an unbound site has vend_id = null and falling back to `id`
        // would attribute another machine's sales to it.
        ProductScopedSales::warmFor($items);

        foreach ($items as $item) {
            // Keep the money-free half of the rollup (transaction counts and
            // error rates - machine health, which a restricted viewer IS
            // allowed to see) on a shadow field. The blob itself is nulled
            // below so every PHP consumer in this file keeps reading it as
            // "no data"; VendResource picks the shadow up and emits it as
            // vendTransactionTotalsJson, so the Error % column survives.
            // Guarded: this helper runs more than once per page, and by the
            // second pass the blob is already null - recomputing would wipe the
            // shadow the first pass captured.
            if (! isset($item->vend_transaction_health_json)) {
                $item->vend_transaction_health_json = ProductAccess::maskWholeMachineJson(
                    $item->vend_transaction_totals_json ?? null
                );
            }

            // Put the viewer's OWN product sales back on top of the masked blob.
            // Idempotent: this helper runs more than once per page and the second
            // pass simply rewrites the same values.
            $item->vend_transaction_health_json = ProductScopedSales::mergeInto(
                $item->vend_transaction_health_json,
                $item
            );

            foreach (self::PRODUCT_RESTRICTED_MONEY_FIELDS as $field) {
                // net_loc_fee is a SELECT alias, not always present on the row -
                // assigning it is harmless, and it belongs in the list for the
                // sort guard.
                $item->{$field} = null;
            }
        }
    }

    private function loadAggregates($items, $types = ['vc', 'vc_cost'])
    {
        // vendIdOf, NOT `vend_id ?? id`: on /vends/customers the rows are
        // Customers (`vends.id AS vend_id`, null for an unbound site) and `id`
        // is the CUSTOMER id - the old fallback stamped whichever unrelated
        // machine has vends.id == that customer id onto the site's row.
        $vendIds = $items->map(function ($item) {
            return ProductScopedSales::vendIdOf($item);
        })->filter()->unique()->toArray();

        // values(): filter() keeps the collection's keys, and the raw
        // DB::select() calls below bind these POSITIONALLY (key + 1). A gap in
        // the keys — which appears the moment a page holds a site-less machine
        // row (customer_id NULL, Operation Dashboard "Include unbound?") —
        // skips a placeholder and MySQL rejects the statement (HY093).
        $customerIds = $items->map(function ($item) {
            return $item->customer_id ?? $item->id;
        })->filter()->unique()->values()->toArray();

        if (empty($vendIds) && empty($customerIds)) {
            return $items;
        }

        if (in_array('vc', $types) && ! empty($vendIds)) {
            $vcData = DB::table('vend_channels')
                // "Access Product(s)": loadAggregates is the DEFAULT render path -
                // the product-filtered DB::raw sub-selects further up are only
                // joined when the user SORTS by one of these columns. Without this
                // the same figure would be whole-machine on load and per-product
                // after a sort click.
                ->tap(fn ($query) => ProductAccess::applyToColumn($query, 'vend_channels.product_id'))
                ->select('vend_id', DB::raw('SUM(amount * qty) as total_stock_amount'), DB::raw('SUM(amount * capacity) as total_full_load_amount'))
                ->whereIn('vend_id', $vendIds)
                ->where('is_active', true)
                ->where('capacity', '>', 0)
                ->groupBy('vend_id')
                ->get()
                ->keyBy('vend_id');

            foreach ($items as $item) {
                $vid = ProductScopedSales::vendIdOf($item);
                if ($vid !== null && isset($vcData[$vid])) {
                    $item->total_stock_amount = $vcData[$vid]->total_stock_amount;
                    $item->total_full_load_amount = $vcData[$vid]->total_full_load_amount;
                } else {
                    $item->total_stock_amount = 0;
                    $item->total_full_load_amount = 0;
                }
            }
        }

        if (in_array('t1_lowest', $types) && ! empty($vendIds)) {
            $t1LowestData = DB::table('vend_temps')
                ->select('vend_id', DB::raw('MIN(value) as t1_lowest_48h'))
                ->whereIn('vend_id', $vendIds)
                ->where('type', 1)
                ->where('value', '!=', 32767)
                ->where('created_at', '>=', DB::raw('NOW() - INTERVAL 48 HOUR'))
                ->groupBy('vend_id')
                ->get()
                ->keyBy('vend_id');

            foreach ($items as $item) {
                $vid = ProductScopedSales::vendIdOf($item);
                $item->t1_lowest_48h = ($vid !== null && isset($t1LowestData[$vid]))
                    ? $t1LowestData[$vid]->t1_lowest_48h
                    : null;
            }
        }

        if (in_array('vc_cost', $types) && ! empty($vendIds)) {
            // products join removed — vend_channels.product_id links directly to
            // unit_costs.product_id with no filtering on products itself, so the
            // intermediate join was pure overhead (an extra PK lookup per row).
            $vcCostData = DB::table('vend_channels')
                ->tap(fn ($query) => ProductAccess::applyToColumn($query, 'vend_channels.product_id'))
                ->join('unit_costs', 'vend_channels.product_id', '=', 'unit_costs.product_id')
                ->select('vend_channels.vend_id', DB::raw('SUM(vend_channels.qty * unit_costs.cost) as total_stock_cost'))
                ->where('unit_costs.is_current', true)
                // Blind SKU: exclude per-mapping blended rows (prevents multiplying the sum).
                ->whereNull('unit_costs.product_mapping_id')
                ->where('vend_channels.is_active', true)
                ->where('vend_channels.capacity', '>', 0)
                ->whereIn('vend_channels.vend_id', $vendIds)
                ->groupBy('vend_channels.vend_id')
                ->get()
                ->keyBy('vend_id');

            foreach ($items as $item) {
                $vid = ProductScopedSales::vendIdOf($item);
                if ($vid !== null && isset($vcCostData[$vid])) {
                    $item->total_stock_cost = $vcCostData[$vid]->total_stock_cost;
                } else {
                    $item->total_stock_cost = 0;
                }
            }
        }

        if (in_array('vc_stock', $types) && ! empty($vendIds)) {
            $vcStockData = DB::table('vend_channels')
                ->tap(fn ($query) => ProductAccess::applyToColumn($query, 'vend_channels.product_id'))
                ->join('products', 'vend_channels.product_id', '=', 'products.id')
                ->leftJoinSub(function ($query) {
                    // Replace ROW_NUMBER() window function with a MAX(id) GROUP BY approach.
                    // The idx_date_product_created index covers (date, product_id) so the
                    // MAX(id) aggregation reads entirely from the index without heap access
                    // (InnoDB stores the PK in every secondary index leaf node). The old
                    // ROW_NUMBER() approach materialised all rows for tomorrow, ran a filesort
                    // within each product_id partition, then filtered to rn = 1 — all
                    // avoidable for a simple "latest record per group" operation.
                    $query->select('pl.product_id', 'pl.qty', 'pl.id')
                        ->from('product_limits as pl')
                        ->join(
                            DB::raw('(SELECT product_id, MAX(id) AS max_id FROM product_limits WHERE `date` = CURDATE() + INTERVAL 1 DAY GROUP BY product_id) AS latest_pl'),
                            'pl.id', '=', DB::raw('latest_pl.max_id')
                        );
                }, 'product_limits', 'products.id', '=', 'product_limits.product_id')
                ->select(
                    'vend_channels.vend_id',
                    DB::raw('SUM(vend_channels.amount * GREATEST(CASE WHEN product_limits.id AND product_limits.qty < vend_channels.capacity THEN (product_limits.qty - vend_channels.qty) ELSE (vend_channels.capacity - vend_channels.qty) END, 0)) AS actual_stock_in_value'),
                    DB::raw('SUM(GREATEST(CASE WHEN product_limits.id AND product_limits.qty < vend_channels.capacity THEN (product_limits.qty - vend_channels.qty) ELSE (vend_channels.capacity - vend_channels.qty) END, 0)) AS actual_stock_in_qty')
                )
                ->where('products.is_available', true)
                ->where('vend_channels.is_active', true)
                ->where('vend_channels.capacity', '>', 0)
                ->whereIn('vend_channels.vend_id', $vendIds)
                ->groupBy('vend_channels.vend_id')
                ->get()
                ->keyBy('vend_id');

            foreach ($items as $item) {
                $vid = ProductScopedSales::vendIdOf($item);
                if ($vid !== null && isset($vcStockData[$vid])) {
                    $item->actual_stock_in_value = $vcStockData[$vid]->actual_stock_in_value;
                    $item->actual_stock_in_qty = $vcStockData[$vid]->actual_stock_in_qty;
                } else {
                    $item->actual_stock_in_value = 0;
                    $item->actual_stock_in_qty = 0;
                }
            }
        }

        if ((in_array('last_ops_jobs', $types) || in_array('last_second_ops_jobs', $types)) && ! empty($customerIds)) {
            $placeholders = implode(',', array_fill(0, count($customerIds), '?'));
            // ROW_NUMBER() on a pre-filtered customer set replaces the CROSS JOIN LATERAL approach.
            //
            // The old LATERAL query used an outer "SELECT DISTINCT customer_id FROM ops_job_items
            // WHERE customer_id IN (?)" + per-customer correlated subqueries with UNION ALL. Despite
            // idx_oji_cust_created covering the lookups, MySQL's LATERAL execution overhead per
            // customer (correlated subquery setup + UNION ALL materialisation) was ~180ms/customer,
            // totalling 9s for 50 customers.
            //
            // The new approach: the inner ROW_NUMBER() subquery fetches only rows belonging to the
            // 50 known customer IDs (idx_oji_cust_created seeks to each customer_id, backward-scans
            // created_at to rank completed jobs). The outer filter rn <= 2 keeps at most 100 rows
            // total, making the subsequent channel joins trivial.
            // Safe index hint: only applied if the index exists (empty string
            // otherwise), so this never errors on a DB whose migrations are behind.
            $forceIdx = \App\Support\IndexHint::clause('ops_job_items', ['idx_oji_cust_created_status_covering', 'idx_oji_cust_created']);
            $data = DB::select("
                SELECT
                    base.customer_id,
                    base.cash_amount,
                    base.acc_total_amount,
                    base.acc_total_count,
                    base.rn,
                    SUM(ojic.actual_qty * vc.amount) AS amount,
                    SUM(ojic.actual_qty) AS count
                FROM (
                    SELECT oji.id, oji.customer_id, oji.cash_amount, oji.acc_total_amount,
                           oji.acc_total_count, oji.ops_job_id,
                           ROW_NUMBER() OVER (PARTITION BY oji.customer_id ORDER BY oji.created_at DESC) AS rn
                    FROM ops_job_items oji{$forceIdx}
                    WHERE oji.customer_id IN ($placeholders)
                    AND oji.status >= 3 AND oji.status <> 99
                ) AS base
                INNER JOIN ops_job_item_channels ojic ON base.id = ojic.ops_job_item_id
                INNER JOIN vend_channels vc ON ojic.vend_channel_id = vc.id
                INNER JOIN ops_jobs oj ON base.ops_job_id = oj.id
                WHERE base.rn <= 2 AND oj.date < CURDATE() + INTERVAL 1 DAY
                GROUP BY base.customer_id, base.rn
            ", $customerIds);

            $groupedData = collect($data)->groupBy('customer_id');

            foreach ($items as $item) {
                $cid = $item->customer_id ?? $item->id;
                $customerData = $groupedData->get($cid);

                // Last Ops Jobs
                if (in_array('last_ops_jobs', $types)) {
                    $row = $customerData?->firstWhere('rn', 1);
                    if ($row) {
                        $item->last_ops_job_acc_total_amount = $row->acc_total_amount;
                        $item->last_ops_job_acc_total_count = $row->acc_total_count;
                        $item->last_ops_job_amount = $row->amount;
                        $item->last_ops_job_cash_amount = $row->cash_amount;
                        $item->last_ops_job_count = $row->count;
                    } else {
                        $item->last_ops_job_acc_total_amount = null;
                        $item->last_ops_job_acc_total_count = null;
                        $item->last_ops_job_amount = null;
                        $item->last_ops_job_cash_amount = null;
                        $item->last_ops_job_count = null;
                    }
                }

                // Last Second Ops Jobs
                if (in_array('last_second_ops_jobs', $types)) {
                    $row = $customerData?->firstWhere('rn', 2);
                    if ($row) {
                        $item->last_second_ops_job_acc_total_amount = $row->acc_total_amount;
                        $item->last_second_ops_job_acc_total_count = $row->acc_total_count;
                        $item->last_second_ops_job_amount = $row->amount;
                        $item->last_second_ops_job_cash_amount = $row->cash_amount;
                        $item->last_second_ops_job_count = $row->count;
                    } else {
                        $item->last_second_ops_job_acc_total_amount = null;
                        $item->last_second_ops_job_acc_total_count = null;
                        $item->last_second_ops_job_amount = null;
                        $item->last_second_ops_job_cash_amount = null;
                        $item->last_second_ops_job_count = null;
                    }
                }
            }
        }

        if (in_array('next_ops_jobs', $types) && ! empty($customerIds)) {
            $placeholders = implode(',', array_fill(0, count($customerIds), '?'));
            $data = DB::select("
                SELECT oji.customer_id, oji.cash_amount,
                    SUM(ojic.picked_qty * vc.amount) AS amount,
                    SUM(ojic.picked_qty) AS count
                FROM ops_job_items oji
                INNER JOIN (
                    SELECT oji_inner.customer_id, MIN(oj_inner.date) AS min_date
                    FROM ops_job_items oji_inner
                    INNER JOIN ops_jobs oj_inner ON oji_inner.ops_job_id = oj_inner.id
                    WHERE oji_inner.status < 3
                    AND oj_inner.date >= CURDATE()
                    AND oji_inner.customer_id IN ($placeholders)
                    GROUP BY oji_inner.customer_id
                ) next_job ON next_job.customer_id = oji.customer_id
                INNER JOIN ops_jobs oj ON oji.ops_job_id = oj.id AND oj.date = next_job.min_date
                INNER JOIN ops_job_item_channels ojic ON oji.id = ojic.ops_job_item_id
                INNER JOIN vend_channels vc ON ojic.vend_channel_id = vc.id
                WHERE oji.status < 3
                AND oji.customer_id IN ($placeholders)
                GROUP BY oji.customer_id
            ", array_merge($customerIds, $customerIds));

            $keyedData = collect($data)->keyBy('customer_id');
            foreach ($items as $item) {
                $cid = $item->customer_id ?? $item->id;
                if (isset($keyedData[$cid])) {
                    $row = $keyedData[$cid];
                    $item->next_ops_job_amount = $row->amount;
                    $item->next_ops_job_cash_amount = $row->cash_amount;
                    $item->next_ops_job_count = $row->count;
                } else {
                    $item->next_ops_job_amount = null;
                    $item->next_ops_job_cash_amount = null;
                    $item->next_ops_job_count = null;
                }
            }
        }

        if (in_array('last_thirty_days_stock_in', $types) && ! empty($customerIds)) {
            // Drive the join from ops_jobs (idx_oj_date narrows to the 30-day window first),
            // then join outward to ops_job_items → channels. Previously the query started from
            // ops_job_item_channels and the date filter couldn't reduce rows until late in the
            // join chain. The customer_id IN filter is applied on ops_job_items where
            // idx_oji_cust_status_job can satisfy the status + ops_job_id join key.
            $data = DB::table('ops_jobs')
                ->join('ops_job_items', function ($join) use ($customerIds) {
                    $join->on('ops_job_items.ops_job_id', '=', 'ops_jobs.id')
                        ->where('ops_job_items.status', '>=', 3)
                        ->where('ops_job_items.status', '<>', 99)
                        ->whereIn('ops_job_items.customer_id', $customerIds);
                })
                ->join('ops_job_item_channels', 'ops_job_item_channels.ops_job_item_id', '=', 'ops_job_items.id')
                ->join('vend_channels', 'ops_job_item_channels.vend_channel_id', '=', 'vend_channels.id')
                ->select(
                    'ops_job_items.customer_id',
                    DB::raw('SUM(ops_job_item_channels.actual_qty) AS qty'),
                    DB::raw('SUM(ops_job_item_channels.actual_qty * vend_channels.amount) AS amount'),
                    // # of Job Done L30d — DISTINCT because the channel join fans out
                    // one row per channel; we count completed ops_job_items, not rows.
                    DB::raw('COUNT(DISTINCT ops_job_items.id) AS jobs_done_count')
                )
                ->whereBetween('ops_jobs.date', [DB::raw('CURDATE() - INTERVAL 29 DAY'), DB::raw('CURDATE()')])
                ->groupBy('ops_job_items.customer_id')
                ->get()
                ->keyBy('customer_id');

            foreach ($items as $item) {
                $cid = $item->customer_id ?? $item->id;
                if (isset($data[$cid])) {
                    $item->last_thirty_days_stock_in_amount = $data[$cid]->amount;
                    $item->last_thirty_days_stock_in_qty = $data[$cid]->qty;
                    $item->last_thirty_days_jobs_done_count = $data[$cid]->jobs_done_count;
                } else {
                    $item->last_thirty_days_stock_in_amount = 0;
                    $item->last_thirty_days_stock_in_qty = 0;
                    $item->last_thirty_days_jobs_done_count = 0;
                }
            }
        }

        // Calculate derived fields for indexCustomer
        foreach ($items as $item) {
            if (isset($item->vend_transaction_totals_json)) {
                $totals = is_string($item->vend_transaction_totals_json)
                    ? json_decode($item->vend_transaction_totals_json, true)
                    : $item->vend_transaction_totals_json;

                // thirty_days_over_full_load_ratio
                if (! isset($item->thirty_days_over_full_load_ratio)) {
                    if (isset($item->total_full_load_amount) && $item->total_full_load_amount > 0) {
                        $avg = $totals['vend_records_thirty_days_amount_average'] ?? 0;
                        $item->thirty_days_over_full_load_ratio = ($avg * 30 / 100) / ($item->total_full_load_amount / 100);
                    } else {
                        $item->thirty_days_over_full_load_ratio = null;
                    }
                }

                // thirty_days_stock_in_delta_amount and percent
                if (! isset($item->thirty_days_stock_in_delta_amount) && isset($item->last_thirty_days_stock_in_amount)) {
                    $thirtyDaysAmount = $totals['thirty_days_amount'] ?? 0;
                    $stockInAmount = $item->last_thirty_days_stock_in_amount;

                    $item->thirty_days_stock_in_delta_amount = ($stockInAmount / 100) - ($thirtyDaysAmount / 100);

                    if ($stockInAmount > 0) {
                        $item->thirty_days_stock_in_delta_percent = ($item->thirty_days_stock_in_delta_amount) / ($stockInAmount / 100) * 100;
                    } else {
                        $item->thirty_days_stock_in_delta_percent = null;
                    }
                }
            }
        }

        return $items;
    }
}
