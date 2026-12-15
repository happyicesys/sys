<?php

namespace App\Models;

use App\Models\Concerns\StoresDatesInAppTimezone;
use App\Models\Scopes\OperatorHappyHourCampaignScope;
use App\Models\Scopes\OperatorVendFilterScope;
use App\Support\SiteSearch;
use App\Support\VendCode;
use App\ValueObjects\ReportedApkVersion;
use Carbon\Carbon;
use DB;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Vend extends Model
{
    use HasFactory;
    use StoresDatesInAppTimezone;

    const ATTACHMENT_TYPE_LOG = 1;

    const ATTACHMENT_TYPE_MEDIA_CONTENT = 2;

    /**
     * Card terminal names used in the "Card Terminal" badge on the vend
     * listing pages and the Card Terminal filter dropdowns. The authoritative
     * source of these values is the `card_terminals` table (seeded by
     * CardTerminalSeeder). This const exists for places that need a static
     * reference list (e.g. filter UIs that don't query the DB).
     *
     * Source: the operations team's "Card Terminal" column in
     * `card terminal as of 14May26 (1).xlsx`.
     */
    const CARD_TERMINALS = ['Nayax', 'Nets', 'Nets-Auresys', 'PAX', 'MLS'];

    const CLAW_MACHINE_BOARD_MAPPINGS = [
        1 => 'China Huaqi Board',
        2 => 'Taiwanese Feiloli Board',
    ];

    const CLAW_MACHINE_BODY_MAPPINGS = [
        1 => 'Tall (Old Key)',
        2 => 'Tall (New Key)',
        3 => 'Short',
    ];

    const DEVICE_TYPE_ANDROID = 'ANDROID';

    const DEVICE_TYPE_ZC83A = 'ZC-83A';

    const DEVICE_TYPE_ZC328 = 'ZC-328';

    const DEVICE_TYPE_INPAD3101 = 'INPAD3101';

    const DEVICE_TYPE_MAPPINGS = [
        self::DEVICE_TYPE_ANDROID => 'Android',
        self::DEVICE_TYPE_ZC83A => 'ZC-83A',
        self::DEVICE_TYPE_ZC328 => 'ZC-328',
        self::DEVICE_TYPE_INPAD3101 => 'INPAD3101',
    ];

    const LCD_MONITOR_MAPPINGS = [
        99 => 'N/A',
        1 => 'WaveShare 7" 1024x600',
        2 => 'WaveShare 10.1" 1920x1200',
        3 => 'WaveShare 10.1HP-CAPLCD 1280x800',
        4 => 'InPad3101, 1280x800',
    ];

    const LCD_MONITOR_SHORT_MAPPINGS = [
        99 => 'N/A',
        1 => '7"',
        2 => '10.1"',
        3 => '10.1" Type-C',
        4 => 'Inhand 10.1"',
    ];

    const LED_MATRIX_PANEL_MAPPINGS = [
        1 => 'Hard',
        2 => 'Soft',
    ];

    // Machine identity (2026-08-12): what KIND of machine this vend code drives — the vend's own
    // fact, not inferred from the bound mapping (the old inference let a mis-bound mapping
    // redefine the machine). Drives the Setting/Edit dropdown and the mapping-compatibility
    // guard in VendController::update. China-project machines (freezer/chiller) stay bound for
    // life — active/inactive, never unbind/rebind.
    const MACHINE_TYPE_VENDING_MACHINE = 'vending_machine';

    const MACHINE_TYPE_SMART_FREEZER = 'smart_freezer';

    const MACHINE_TYPE_SMART_CHILLER = 'smart_chiller';

    const MACHINE_TYPE_MAPPINGS = [
        self::MACHINE_TYPE_VENDING_MACHINE => 'Vending Machine',
        self::MACHINE_TYPE_SMART_FREEZER => 'Smart Freezer',
        self::MACHINE_TYPE_SMART_CHILLER => 'Smart Chiller (CityBox)',
    ];

    /**
     * A CityBox Smart Chiller: not our hardware, no APK/VMC, supplier-owned
     * planogram. Every "does this vending-machine concept apply?" gate keys on
     * this — never on the bound mapping or on citybox_equipment_id alone.
     */
    public function isSmartChiller(): bool
    {
        return $this->machine_type === self::MACHINE_TYPE_SMART_CHILLER;
    }

    /**
     * Our own Smart Freezer (sg.mark1.freezer APK on Zijia hardware): an APK of
     * ours, but no VMC board, menu frame, LCD add-on, LED panel or setting chart.
     */
    public function isSmartFreezer(): bool
    {
        return $this->machine_type === self::MACHINE_TYPE_SMART_FREEZER;
    }

    /**
     * Stock kept per SKU, not per slot (Brian, 2026-09-22): the Smart Freezer and
     * the Smart Chiller. Their vend_channels rows are identified by product_id;
     * the channel code (+ one-letter suffix) is only where the driver puts the
     * SKU, relabelled from the mapping on every sync. A vending machine's rows
     * stay identified by the board's slot code. Gate every "which row is this?"
     * decision on THIS, never on "not a vending machine" at the call site.
     */
    public function isSkuStocked(): bool
    {
        return $this->isSmartFreezer() || $this->isSmartChiller();
    }

    /**
     * Ops-job stock actions this machine kind cannot perform. A CityBox chiller
     * cannot do melted_stock (the melted-ice-cream discard flow; a chiller sells
     * drinks). implement_new_mapping became legal on 2026-09-21, when the chiller
     * planogram became ours: the completion path advances the mapping and re-pulls
     * the channels instead of pushing an APK frame (VendJobService already skips
     * chillers there). Return-all-stock and onsite adjustment remain valid.
     * One list, read by the item-level refusal, the job-level bulk skip and the
     * Stock Action menu — extend here, not at the call sites.
     *
     * @return list<string>
     */
    public function disallowedStockActions(): array
    {
        return $this->isSmartChiller() ? ['melted_stock'] : [];
    }

    public function allowsStockAction(?string $type): bool
    {
        return $type === null || ! in_array($type, $this->disallowedStockActions(), true);
    }

    /**
     * The CityBox-side status layer (their ops status, heartbeat, online) as a
     * value object, or null for any other machine kind. Reads the last poll
     * result from the row; never calls their API.
     */
    public function chillerStatus(): ?\App\Services\Citybox\ChillerStatus
    {
        return $this->isSmartChiller() ? \App\Services\Citybox\ChillerStatus::forVend($this) : null;
    }

    /**
     * Whether a mapping may be bound to a machine of the given type. NULL mapping (unbinding)
     * and the machine-agnostic "N/A" placeholder are always allowed; otherwise the mapping's
     * machine_type must equal the vend's (both sides defaulting legacy NULL to vending_machine).
     */
    public static function mappingMatchesMachineType(?ProductMapping $mapping, ?string $machineType): bool
    {
        if (! $mapping || $mapping->name === 'N/A') {
            return true;
        }

        return ($mapping->machine_type ?: self::MACHINE_TYPE_VENDING_MACHINE)
            === ($machineType ?: self::MACHINE_TYPE_VENDING_MACHINE);
    }

    /**
     * Throwing form of [mappingMatchesMachineType] — the single server-side gate every path that
     * writes vends.product_mapping_id / vends.upcoming_product_mapping_id must pass (Setting
     * create + edit, promote/replace changeovers). Ops-job changeover deliberately does NOT
     * throw (a driver mid-route cannot fix a binding) — it checks the boolean and skips instead.
     *
     * @throws \Illuminate\Validation\ValidationException keyed on $field for Inertia forms
     */
    public static function assertMappingMatchesMachineType(
        ?ProductMapping $mapping,
        ?string $machineType,
        string $field,
        string $label
    ): void {
        if (self::mappingMatchesMachineType($mapping, $machineType)) {
            return;
        }

        $machineType = $machineType ?: self::MACHINE_TYPE_VENDING_MACHINE;
        $mappingType = $mapping->machine_type ?: self::MACHINE_TYPE_VENDING_MACHINE;

        throw \Illuminate\Validation\ValidationException::withMessages([
            $field => sprintf(
                '%s "%s" is a %s mapping, but this machine is set to %s. Pick a matching mapping, or change the Machine Type first.',
                $label,
                $mapping->name,
                self::MACHINE_TYPE_MAPPINGS[$mappingType] ?? $mappingType,
                self::MACHINE_TYPE_MAPPINGS[$machineType] ?? $machineType
            ),
        ]);
    }

    const MENU_FRAME_MAPPINGS = [
        99 => 'N/A',
        1 => 'Square (A) 方',
        2 => 'Rectangle (L) 长',
        3 => 'Left Square (A) + Right Square (A) 左方右方',
        4 => 'Left Square (A) + Right Rectangle (L) 左方右长',
        5 => 'Model E - Potrait',
        6 => 'Model F - Landscape',
        7 => 'Model EF - Half Landscape',
        8 => 'Model F - Display box - Landscape (small)',
        9 => 'Model F - Display box - Portrait (big)',
        10 => 'Model EG - Square 340x340mm',
    ];

    const MODEM_TYPE_MAPPINGS = [
        1 => 'Quectel - EC25-EFA',
        2 => 'Quectel - EC25-EUXGR',
        3 => 'Air724UGB4',
        4 => 'Huawei 3G',
    ];

    const PICK_TYPE_PICK_LIST = 1;

    const PICK_TYPE_DELIVERED = 2;

    const PICK_TYPE_MAPPINGS = [
        self::PICK_TYPE_PICK_LIST => 'Pick List',
        self::PICK_TYPE_DELIVERED => 'Stock In',
    ];

    public const DEFAULT_OFFLINE_ALERT_MINUTES = 50;

    public const DEFAULT_POWER_RESTORED_ALERT_MINUTES = 50;

    public const DEFAULT_NO_SALES_ALERT_HOURS = 72;

    const CAMPAIGN_PARAMETER_SETTINGS = [
        'enablePromoHeaderText' => [
            'sequence' => 1,
            'type' => 'boolean',
            'options' => [
                'true' => 'Yes',
                'false' => 'No',
            ],
        ],
        'promoHeaderText' => [
            'sequence' => 2,
            'type' => 'string',
        ],
        'enableHeaderTextRunning' => [
            'sequence' => 3,
            'type' => 'boolean',
            'options' => [
                'true' => 'Yes',
                'false' => 'No',
            ],
        ],
        'promoBannerKind' => [
            'sequence' => 4,
            'type' => 'string',
            'options' => [
                'video' => 'Video',
                'picture' => 'Picture',
            ],
        ],
        'headerTextStartDate' => [
            'sequence' => 5,
            'type' => 'string',
        ],
        'headerTextEndDate' => [
            'sequence' => 6,
            'type' => 'string',
        ],
        'enablePromoRunningText' => [
            'sequence' => 7,
            'type' => 'boolean',
            'options' => [
                'true' => 'Yes',
                'false' => 'No',
            ],
        ],
        'promoRunningText' => [
            'sequence' => 8,
            'type' => 'string',
        ],
        'runningTextStartDate' => [
            'sequence' => 9,
            'type' => 'string',
        ],
        'runningTextEndDate' => [
            'sequence' => 10,
            'type' => 'string',
        ],
        'disableP1P2CrossGrp' => [
            'sequence' => 11,
            'type' => 'boolean',
            'options' => [
                'true' => 'Yes',
                'false' => 'No',
            ],
        ],
        'enableBuy1Free1' => [
            'sequence' => 12,
            'type' => 'boolean',
            'options' => [
                'true' => 'Yes',
                'false' => 'No',
            ],
        ],
        'buy1free1X1' => [
            'sequence' => 13,
            'type' => 'int',
        ],
        'buy1free1Y' => [
            'sequence' => 14,
            'type' => 'int',
        ],
        'buy1free1StartDate' => [
            'sequence' => 15,
            'type' => 'string',
        ],
        'buy1free1EndDate' => [
            'sequence' => 16,
            'type' => 'string',
        ],
        'enableBuy2Free1' => [
            'sequence' => 17,
            'type' => 'boolean',
            'options' => [
                'true' => 'Yes',
                'false' => 'No',
            ],
        ],
        'buy2free1X1' => [
            'sequence' => 18,
            'type' => 'int',
        ],
        'buy2free1Y' => [
            'sequence' => 19,
            'type' => 'int',
        ],
        'buy2free1StartDate' => [
            'sequence' => 20,
            'type' => 'string',
        ],
        'buy2free1EndDate' => [
            'sequence' => 21,
            'type' => 'string',
        ],
        'enableBundleDiscount' => [
            'sequence' => 22,
            'type' => 'boolean',
            'options' => [
                'true' => 'Yes',
                'false' => 'No',
            ],
        ],
        'bundleStartDate' => [
            'sequence' => 23,
            'type' => 'string',
        ],
        'bundleEndDate' => [
            'sequence' => 24,
            'type' => 'string',
        ],
        'enableDiscount01' => [
            'sequence' => 25,
            'type' => 'boolean',
            'options' => [
                'true' => 'Yes',
                'false' => 'No',
            ],
        ],
        'discountPercent01' => [
            'sequence' => 26,
            'type' => 'int',
            'default' => 10,
        ],
        'enableDiscount02' => [
            'sequence' => 27,
            'type' => 'boolean',
            'options' => [
                'true' => 'Yes',
                'false' => 'No',
            ],
        ],
        'discountPercent02' => [
            'sequence' => 28,
            'type' => 'int',
            'default' => 10,
        ],
    ];

    protected static function booted()
    {
        static::addGlobalScope(new OperatorVendFilterScope);

        // A Smart Freezer has no board price: its APK drops every menu row
        // without server_price, so "No, use machine price" leaves the kiosk
        // with an empty menu (50001, 2026-09-14). Forced on every write, so
        // creation, Machine Settings, the APK Settings toggle and API callers
        // all land on Yes.
        static::saving(function (Vend $vend) {
            if ($vend->requiresServerPrice()) {
                $vend->is_using_server_price = true;
            }
        });

        // A machine moving off a mapping starts that mapping's retirement clock (MappingRetirement: an emptied
        // mapping with an upcoming one is deactivated 3 days after its last machine left).
        static::updated(function (Vend $vend) {
            if ($vend->wasChanged('product_mapping_id') && $vend->getOriginal('product_mapping_id')) {
                \App\Services\ProductMapping\MappingRetirement::machinesLeft([$vend->getOriginal('product_mapping_id')]);
            }
            // A freezer on a new mapping (Setting/Edit, Stock In's Implement New Mapping, a scheduled switch, an
            // unbind): a fresh picture of its shop page for Setting/Edit (FreezerMenuScreenshots, app 70+).
            if ($vend->wasChanged('product_mapping_id') && $vend->getAttribute('machine_type') !== self::MACHINE_TYPE_VENDING_MACHINE) {
                app(\App\Services\Screenshot\FreezerMenuScreenshots::class)->scheduleForVendId((int) $vend->id);
            }
        });
    }

    /**
     * Machine kinds whose pricing source is not a choice: always follow the
     * Site's RP (Smart Freezer — no VMC board price to fall back on).
     */
    public function requiresServerPrice(): bool
    {
        return $this->machine_type === self::MACHINE_TYPE_SMART_FREEZER;
    }

    protected $casts = [
        'acb_vmc_pa_json' => 'json',
        'acb_status_json' => 'json',
        'apk_ver_json' => 'json',
        'citybox_status_json' => 'json',
        'citybox_synced_at' => 'datetime',
        // OTA check-in telemetry. MUST stay cast: OtaController::recordCheckIn()
        // decides whether to write by strict-comparing this against the
        // versionCode the device reported (an int). Without the cast PDO hands
        // the column back as a STRING, every comparison reads as "changed", and
        // the check-in throttle degrades to one UPDATE per machine per poll.
        'apk_version_code' => 'integer',
        'apk_checked_in_at' => 'datetime',
        'begin_date' => 'datetime',
        'binded_at' => 'datetime',
        'customer_movement_history_json' => 'json',
        'is_disposed' => 'boolean',
        'is_sold' => 'boolean',
        'is_online' => 'boolean',
        'is_temp_active' => 'boolean',
        'is_txn_src' => 'boolean',
        'is_using_server_price' => 'boolean',
        'is_fan_enabled' => 'boolean',
        'fan_detected_at' => 'datetime',
        'is_enable_grab_collection' => 'boolean',
        'is_enable_soft_keyboard_qr_pay' => 'boolean',
        'is_enable_soft_keyboard_cash_pay' => 'boolean',
        'is_enable_soft_keyboard_credit_card_pay' => 'boolean',
        'is_enable_soft_keyboard_hid_pay' => 'boolean',
        'has_display_screen' => 'boolean',
        'last_updated_at' => 'datetime',
        'last_vend_transaction_at' => 'datetime',
        'last_cash_vend_transaction_at' => 'datetime',
        'last_card_vend_transaction_at' => 'datetime',
        'last_cashless_vend_transaction_at' => 'datetime',
        'last_txn_src_at' => 'datetime',
        'last_coin_cnt' => 'integer',
        'last_coin_cnt_at' => 'datetime',
        // Link telemetry promoted out of parameter_json by SyncVendParameter.
        // internet_signal is cast so a "0 bars" reading stays an int and does
        // not get confused with NULL ("never reported") by === comparisons.
        'internet_signal' => 'integer',
        'internet_signal_max' => 'integer',
        'internet_updated_at' => 'datetime',
        // Cumulative data-usage counters (APK v303 "Data*"), same promotion.
        'internet_data_kb' => 'integer',
        'internet_data_mobile_kb' => 'integer',
        'internet_data_app_kb' => 'integer',
        'internet_data_days' => 'integer',
        'internet_data_updated_at' => 'datetime',
        'mqtt_last_updated_at' => 'datetime',
        'offline_restart_count_datetime' => 'datetime',
        'original_vend_channels_json' => 'json',
        'parameter_json' => 'json',
        'statistics1_json' => 'json',
        'settings_parameter_json' => 'json',
        'temp_updated_at' => 'datetime',
        'controller_silent_alert_at' => 'datetime',
        'temp_probe_error_since' => 'datetime',
        'temp_probe_ok_since' => 'datetime',
        'temp_probe_error_alert_at' => 'datetime',
        'termination_date' => 'datetime',
        'vend_channel_error_logs_json' => 'json',
        'vend_channels_json' => 'json',
        'vend_channel_totals_json' => 'json',
        'vend_criteria_score_json' => 'json',
        'vend_criteria_weightage_json' => 'json',
        'vend_temp_alert_json' => 'json',
        'vend_transaction_totals_json' => 'json',
        'temp_monitoring_state' => 'json',
        'offline_notification_level' => 'integer',
    ];

    protected $fillable = [
        'acb_vmc_pa_json',
        'acb_status_json',
        'amount_average_day',
        'apk_ver_json',
        'begin_date',
        'binded_at',
        'card_terminal_id',
        'cashless_terminal_id',
        'claw_machine_body_id',
        'claw_machine_board_id',
        'citybox_equipment_id',
        'citybox_status_json',
        'citybox_synced_at',
        'code',
        'code_prefix',
        'customer_id',
        'customer_movement_history_json',
        'label_name',
        'lcd_monitor_id',
        'led_matrix_panel_id',
        'modem_type_id',
        'modem_unit_id',
        'menu_frame_id',
        'machine_type',
        'name',
        'offline_restart_count',
        'offline_restart_count_datetime',
        'offline_notification_level',
        'temp',
        'temp_updated_at',
        'temp_monitoring_state',
        'coin_amount',
        'firmware_ver',
        'is_active',
        'is_customer',
        'is_door_open',
        'is_disposed',
        'is_sold',
        'is_mqtt',
        'is_mqtt_active',
        'is_mqtt_offline_notified',
        'controller_silent_level',
        'controller_silent_alert_at',
        'temp_probe_error_since',
        'temp_probe_ok_since',
        'temp_probe_error_probes',
        'temp_probe_error_level',
        'temp_probe_error_alert_at',
        'is_offline_notification_sent',
        'is_online',
        'is_sensor_normal',
        'is_temp_active',
        'is_temp_error',
        'is_testing',
        'internet_source',
        'internet_provider',
        'internet_signal',
        'internet_signal_max',
        'internet_network',
        'internet_updated_at',
        'internet_data_kb',
        'internet_data_mobile_kb',
        'internet_data_app_kb',
        'internet_data_days',
        'internet_data_updated_at',
        'is_txn_src',
        'is_using_server_price',
        'is_fan_enabled',
        'fan_detected_at',
        'is_enable_grab_collection',
        'is_enable_soft_keyboard_qr_pay',
        'is_enable_soft_keyboard_cash_pay',
        'is_enable_soft_keyboard_credit_card_pay',
        'is_enable_soft_keyboard_hid_pay',
        'apk_cart_limit',
        'has_display_screen',
        'key_id',
        'last_ip_address',
        'last_updated_at',
        'last_vend_transaction_at',
        'last_cash_vend_transaction_at',
        'last_card_vend_transaction_at',
        'last_cashless_vend_transaction_at',
        'last_txn_src_at',
        'last_coin_cnt',
        'last_coin_cnt_at',
        'mqtt_last_updated_at',
        'mqtt_updated_at',
        'operator_id',
        'original_vend_channels_json',
        'parameter_json',
        'private_key',
        'product_mapping_id',
        'serial_num',
        'settings_parameter_json',
        'simcard_id',
        'statistics1_json',
        'termination_date',
        'keylock_number',
        'upcoming_product_mapping_id',
        'vend_channel_error_logs_json',
        'vend_channels_json',
        'vend_channel_totals_json',
        'vend_config_id',
        'vend_contract_id',
        'vend_criteria_score_json',
        'vend_criteria_weightage_json',
        'vend_model_id',
        'vend_prefix_id',
        'vend_serial_number_id',
        'vend_temp_alert_json',
        'vend_transaction_totals_json',
        'vend_type_id',
        'vend_vend_config_version',
        'virtual_firmware_ver',
    ];

    /**
     * Product Drop Sensor state from the machine's live parameters
     * (parameter_json->Sensor). Odd = Enabled, even = Disabled — the same
     * derivation the CustomerIndex "Product Drop Sensor" badge uses. Returns
     * null when the Sensor value is absent or non-numeric (unknown). Callers
     * snapshot this onto vend_transactions at transaction time so a later
     * toggle can't rewrite the recorded value.
     */
    public function productDropSensorEnabled(): ?bool
    {
        $sensor = $this->parameter_json['Sensor'] ?? null;

        if ($sensor === null || $sensor === '' || ! is_numeric($sensor)) {
            return null;
        }

        return ((int) $sensor) % 2 === 1;
    }

    // relationships
    public function apkSettingVend()
    {
        return $this->hasOne(ApkSettingVend::class);
    }

    public function apkSettings()
    {
        return $this->belongsToMany(ApkSetting::class)->using(ApkSettingVend::class);
    }

    /**
     * Happy Hour campaigns this machine is bound to, whoever owns them: the machine is already
     * inside the viewer's boundary, and a HIPL campaign on it re-prices it all the same — the
     * same reading the Sales Transactions badge takes (OperatorHappyHourCampaignScope docblock).
     */
    public function happyHourCampaigns()
    {
        return $this->belongsToMany(HappyHourCampaign::class, 'happy_hour_campaign_vend')
            ->withoutGlobalScope(OperatorHappyHourCampaignScope::class)
            ->withTimestamps();
    }

    public function category()
    {
        return $this->morphOne(Category::class, 'modelable');
    }

    /**
     * The APK versionCode this machine last reported, from either channel:
     * OTA check-in writes apk_version_code; the PWRON frame writes
     * apk_ver_json.apkver. 0 = never reported. This is THE definition of a
     * vend's reported version — use it instead of re-reading the columns
     * (OtaController / RetryVendJobs / VendController each grew their own
     * partial variant before this existed).
     */
    public function reportedApkVersion(): int
    {
        return $this->reportedApkVersionDetail()->code;
    }

    /**
     * The same reading with its provenance (which channel, build time, last
     * OTA check-in) — what the Operation Dashboard renders. A smart freezer
     * only ever reports through OTA, so apk_ver_json stays NULL on it.
     */
    public function reportedApkVersionDetail(): ReportedApkVersion
    {
        return ReportedApkVersion::fromAttributes(
            $this->apk_version_code,
            $this->apk_ver_json,
            $this->apk_checked_in_at
        );
    }

    /**
     * Heuristic: the small-board APK ships on the 13x versionCode stream
     * (currently 134; 12x before that) under the SAME applicationId as the
     * big board's 30x stream — see the root CLAUDE.md. Small boards never
     * fetch /api/vends/{code}/parameters, so they are exempt from
     * settings-payload deprecation gates. Below versionCode 140 the streams
     * cannot be told apart with certainty from the number alone (ancient
     * big-board builds were 1xx too); the durable fix is the board reporting
     * its package/deviceType, so treat this as "possibly small board", not
     * proof.
     */
    public const SMALL_BOARD_VERSION_CEILING = 140;

    public function maybeSmallBoardStream(): bool
    {
        return self::versionMaybeSmallBoardStream($this->reportedApkVersion());
    }

    /**
     * The same heuristic on a bare version number, for callers handed a
     * reported version rather than a model. Keeping the ceiling in one place
     * is the point — two copies of "< 140" would drift.
     */
    public static function versionMaybeSmallBoardStream(?int $reportedApkVersion): bool
    {
        return $reportedApkVersion > 0 && $reportedApkVersion < self::SMALL_BOARD_VERSION_CEILING;
    }

    /**
     * Pricing source switch for the terminal, decided per machine:
     *   false — "No, use machine price": the VMC board's own channel prices.
     *   true  — "Yes, follow Site's pricing": mark1 selling prices at the
     *           Site's reference tier (customers.selling_price_type, RP1–RP5).
     *
     * The Site is the ONLY place a tier is chosen (Brian, 2026-08-21); a
     * machine never carries its own RP. Wire effect: /parameters emits
     * selectedPricingSource = server|machine from this flag, and /thumbnails
     * and /menu carry server_price only when it is on.
     */
    public function usesServerPrice(): bool
    {
        return (bool) $this->is_using_server_price;
    }

    /**
     * The selling-price tier this machine's server prices come from — the
     * bound Site's RP — or null when the machine uses the board price or has
     * no Site (then there is no server price, and the APK falls back to the
     * machine price on its own: clsSlotPara.getPrice checks server_price > 0).
     */
    public function serverPriceType(): ?int
    {
        if (! $this->usesServerPrice()) {
            return null;
        }

        // Trust an eager-loaded customer only if it actually carries the column
        // (several pages load 'customer:id,code,name,…' subsets).
        $customer = $this->relationLoaded('customer') ? $this->customer : null;
        $type = $customer && array_key_exists('selling_price_type', $customer->getAttributes())
            ? $customer->selling_price_type
            : DB::table('customers')->where('id', $this->customer_id)->value('selling_price_type');

        return $type ? (int) $type : null;
    }

    public function cardTerminal()
    {
        return $this->belongsTo(CardTerminal::class, 'card_terminal_id');
    }

    public function cashlessTerminal()
    {
        return $this->belongsTo(CashlessTerminal::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function customerVendBindings()
    {
        return $this->hasMany(CustomerVendBinding::class)->orderBy('created_at');
    }

    public function deliveryProductMappingVends()
    {
        return $this->hasMany(DeliveryProductMappingVend::class)->where('is_active', true)->whereNull('end_date');
    }

    // for the use of cleanCustomerSeeder before deprecate
    // public function vendBindings()
    // {
    //     return $this->hasMany(VendBinding::class);
    // }

    public function key()
    {
        return $this->belongsTo(Key::class);
    }

    public function latestVendBinding()
    {
        return $this->hasOne(VendBinding::class)->where('is_active', true)->latest('begin_date');
    }

    public function modemType()
    {
        return $this->belongsTo(ModemType::class);
    }

    public function modemUnit()
    {
        return $this->belongsTo(ModemUnit::class);
    }

    public function simcard()
    {
        return $this->belongsTo(Simcard::class);
    }

    public function users()
    {
        return $this->belongsToMany(User::class);
    }

    public function alertSetting()
    {
        return $this->hasOne(VendAlertSetting::class);
    }

    public function eventLogs()
    {
        return $this->hasMany(VendLog::class)->latest('occurred_at');
    }

    /**
     * The machine's live channels.
     *
     * `capacity > 0` is a VENDING rule: the board reports capacity, so a zero there means the slot
     * does not exist, and 20 machines carry such rows today. A Smart Freezer's capacity is the SKU's
     * measured par (`products.freezer_slot_qty`) and is simply blank until someone counts it — the
     * slot still exists and still sells, so it must not vanish from the dashboard for want of a
     * number (2026-09-16). A Smart Chiller is the same since 2026-09-22 (capacity = the SKU's
     * chiller_slot_qty, blank until counted). Expressed in SQL rather than on `$this` because
     * eager loading resolves this relation on an empty model, where a machine_type check would
     * read as "vending machine".
     */
    public function vendChannels()
    {
        return $this->hasMany(VendChannel::class)
            ->where('is_active', true)
            ->where(function ($query) {
                $query->where('capacity', '>', 0)
                    ->orWhereExists(function ($sub) {
                        $sub->selectRaw('1')
                            ->from('vends')
                            ->whereColumn('vends.id', 'vend_channels.vend_id')
                            ->whereIn('vends.machine_type', [self::MACHINE_TYPE_SMART_FREEZER, self::MACHINE_TYPE_SMART_CHILLER]);
                    });
            })
            ->orderBy('code');
    }

    public function offlineAlertMinutes(): int
    {
        return (int) ($this->alertSetting?->offline_after_minutes ?? static::DEFAULT_OFFLINE_ALERT_MINUTES);
    }

    public function powerRestoredAlertMinutes(): int
    {
        return (int) ($this->alertSetting?->power_restored_after_minutes ?? static::DEFAULT_POWER_RESTORED_ALERT_MINUTES);
    }

    public function noSalesAlertHours(): int
    {
        return (int) ($this->alertSetting?->no_sales_after_hours ?? static::DEFAULT_NO_SALES_ALERT_HOURS);
    }

    public function vendChannelsWithoutClaw()
    {
        return $this->hasMany(VendChannel::class)->where('is_active', true)->where('capacity', '>', 0)->where(function ($query) {
            $query->where('code', '<', 50)->orWhere('code', '>', 59);
        })->orderBy('code');
    }

    // public function vendCriterias()
    // {
    //     return $this->belongsToMany(VendCriteria::class)->using(VendCriteriaBinding::class);
    // }

    public function vendConfig()
    {
        return $this->belongsTo(VendConfig::class);
    }

    public function vendContract()
    {
        return $this->belongsTo(VendContract::class);
    }

    public function vendModel()
    {
        return $this->belongsTo(VendModel::class);
    }

    public function stickers()
    {
        return $this->belongsToMany(VendSticker::class, 'vend_sticker_vend');
    }

    /**
     * Whether this vend is an AI smart freezer. By machine type, like isSmartFreezer(): no freezer has the
     * "Smart Vend" model this used to read (they are "SCF 338"), so the old check was never true (2026-11-21).
     */
    public function isSmart(): bool
    {
        return $this->isSmartFreezer();
    }

    /** Machine ID as people see it: code_prefix + code ("C6003"; "2031" when unprefixed). */
    public function codeLabel(): string
    {
        return VendCode::label($this->code_prefix, $this->code);
    }

    /**
     * Resolve a machine by the bare number a terminal, board or external feed reports
     * (MQTT topic, APK/OTA calls, NETS/refund machine id). Those numbers are only ever
     * mark1-allocated codes, so prefixed machines (CityBox "C6001") are excluded — they
     * may share the number with an old vending machine.
     */
    public function scopeBareCode($query, int|string|null $code)
    {
        return $query->where($query->qualifyColumn('code'), $code)->whereNull($query->qualifyColumn('code_prefix'));
    }

    /** Restricts a query to smart freezers only, by machine type (see isSmart()). */
    public function scopeSmart($query)
    {
        return $query->where($query->qualifyColumn('machine_type'), self::MACHINE_TYPE_SMART_FREEZER);
    }

    public function vendPrefix()
    {
        // withTrashed(): VendPrefix soft-deletes, and this machine's
        // vend_prefix_id is a historical snapshot — a retired prefix must still
        // resolve its name here instead of coming back null.
        return $this->belongsTo(VendPrefix::class)->withTrashed();
    }

    public function vendSerialNumber()
    {
        return $this->belongsTo(VendSerialNumber::class);
    }

    public function vendSnapshots()
    {
        return $this->hasMany(VendSnapshot::class)->latest();
    }

    public function logs()
    {
        return $this->morphMany(Attachment::class, 'modelable')->where('type', Vend::ATTACHMENT_TYPE_LOG)->latest()->take(10);
    }

    public function mediaContents()
    {
        return $this->morphMany(Attachment::class, 'modelable')->where('type', Vend::ATTACHMENT_TYPE_MEDIA_CONTENT)->oldest();
    }

    // deprecated, will use customer operator_id instead (keep now for cleanCustomerSeeder)
    public function operator()
    {
        return $this->belongsTo(Operator::class);
    }

    public function productMapping()
    {
        return $this->belongsTo(ProductMapping::class);
    }

    public function opsJobItems()
    {
        return $this->hasMany(OpsJobItem::class);
    }

    public function lastOpsJobItem()
    {
        return $this->hasOne(OpsJobItem::class)
            ->whereHas('opsJob', function ($query) {
                $query->where('date', '<=', Carbon::today()->endOfDay());
            })
            ->where('status', '>=', OpsJob::STATUS_DELIVERED)
            ->where('status', '<>', OpsJob::STATUS_CANCELLED)
            ->latest();
    }

    public function lastSecondOpsJobItem()
    {
        return $this->hasOne(OpsJobItem::class)
            ->whereHas('opsJob', function ($query) {
                $query->where('date', '<=', Carbon::today()->endOfDay());
            })
            ->where('status', '>=', OpsJob::STATUS_DELIVERED)
            ->where('status', '<>', OpsJob::STATUS_CANCELLED)
            ->latest()    // Order by the latest date
            ->skip(1)     // Skip the most recent (latest) entry
            ->take(1);    // Take the second-to-last entry
    }

    public function nextOpsJobItem()
    {
        return $this->hasOne(OpsJobItem::class)
            ->whereHas('opsJob', function ($query) {
                $query->where('date', '>=', Carbon::today()->startOfDay());
            })
            ->where('status', '<', OpsJob::STATUS_DELIVERED)
            ->where('status', '<>', OpsJob::STATUS_CANCELLED)
            ->oldest();
    }

    public function outOfStockVendChannels()
    {
        return $this->vendChannels()->where('qty', '=', 0);
    }

    public function upcomingProductMapping()
    {
        return $this->belongsTo(ProductMapping::class, 'upcoming_product_mapping_id');
    }

    public function vendCriterias()
    {
        return $this->belongsToMany(VendCriteria::class)->using(VendCriteriaBinding::class);
    }

    public function vendFans()
    {
        return $this->hasMany(VendFan::class);
    }

    public function vendRecords()
    {
        return $this->hasMany(VendRecord::class);
    }

    public function vendTemps()
    {
        return $this->hasMany(VendTemp::class);
    }

    public function vendTransactions()
    {
        return $this->hasMany(VendTransaction::class);
    }

    public function vendJobs()
    {
        return $this->hasMany(VendJob::class);
    }

    public function latestSyncApkSettingJob()
    {
        return $this->hasOne(VendJob::class)
            ->where('type', 'TYPESYNCSETTINGSPARAM')
            ->whereNotNull('response_at')
            ->orderBy('response_at', 'desc');
    }

    public function vendTwoDaysErrorTransactions()
    {
        return $this->daysVendTransactions(1, 0)->isError();
    }

    public function vendSevenDaysErrorTransactions()
    {
        return $this->daysVendTransactions(6, 0)->isError();
    }

    public function vendType()
    {
        return $this->belongsTo(VendType::class);
    }

    public function vouchers()
    {
        return $this->belongsToMany(Voucher::class)->withTimestamps();
    }

    public function daysVendTransactions($from = 0, $to = 0)
    {
        return $this->vendTransactions()
            // ->isSuccessful()
            ->where('transaction_datetime', '>=', Carbon::today()->subDays($from)->startOfDay())
            ->where('transaction_datetime', '<=', Carbon::today()->subDays($to)->endOfDay());
    }

    public function lifetimeVendRecords()
    {
        // Floor the lower bound at the app-wide reporting floor so lifetime
        // sums/averages never include pre-genesis data, even if begin_date is
        // older. See CustomerController::summaryFloorDate().
        $floor = Carbon::parse(\App\Http\Controllers\CustomerController::summaryFloorDate())->startOfDay();
        $start = Carbon::parse($this->begin_date)->startOfDay();
        if ($start->lt($floor)) {
            $start = $floor;
        }

        return $this->vendRecords()
            ->where('date', '>=', $start)
            ->where('date', '<=', ($this->termination_date ? Carbon::parse($this->termination_date)->endOfDay() : Carbon::today()->endOfDay()));
    }

    public function daysVendRecords($from = 0, $to = 0)
    {
        return $this->vendRecords()
            ->where('date', '>=', Carbon::today()->subDays($from)->startOfDay())
            ->where('date', '<=', Carbon::today()->subDays($to)->endOfDay());
    }

    public function isGrab()
    {
        return $this->deliveryProductMappingVends()->whereHas('deliveryProductMapping.deliveryPlatformOperator.deliveryPlatform', function ($query) {
            $query->where('slug', 'grab');
        })->exists();
    }

    // computed
    public function getVendChannelsTotalCapacityAttribute()
    {
        return $this->vendChannels->sum('capacity');
    }

    public function getVendChannelsTotalQtyAttribute()
    {
        return $this->vendChannels->sum('qty');
    }

    public function getVendChannelsTotalCapacityWithoutClawAttribute()
    {
        return $this->vendChannelsWithoutClaw->sum('capacity');
    }

    public function getVendChannelsTotalQtyWithoutClawAttribute()
    {
        return $this->vendChannelsWithoutClaw->sum('qty');
    }

    public function getVendChannelsOutOfStockAttribute()
    {
        return $this->outOfStockVendChannels->count();
    }

    public function getVendChannelsCountAttribute()
    {
        return $this->vendChannels->count();
    }

    public function getVendChannelsErrorLogsActiveAttribute()
    {
        $count = 0;

        $count = $this->vendChannels->map(function ($vendChannel) {
            $vendChannel->activeErrorCount = $vendChannel->vendChannelErrorLogs->reduce(function ($carry, $vendChannelErrorLog) {
                if (! $vendChannelErrorLog->is_error_cleared and $vendChannelErrorLog->vendChannelError->code != 4 and $vendChannelErrorLog->vendChannelError->code != 5 and $vendChannelErrorLog->vendChannelError->code != 7) {
                    $carry += 1;
                }

                return $carry;
            });

            return $vendChannel;
        })->sum('activeErrorCount');

        return $count;
    }

    // scopes
    public function scopeFilterIndex($query, $request)
    {
        $request->merge([
            'is_door_open' => $request->is_door_open != null ? $request->is_door_open : 'all',
            'is_online' => $request->is_online != null ? $request->is_online : 'all',
            'is_sensor' => $request->is_sensor != null ? $request->is_sensor : 'all',
            'is_testing' => $request->is_testing != null ? $request->is_testing : 'all',
        ]);

        return $query->when($request->has('visited'), function ($query, $search) use ($request) {
            if ($request->visited == 'true') {
                $query->whereRaw('1 = 1');
            } else {
                $query->whereRaw('1 = 0');
            }
        })
            ->when($request->cashless_terminal_id, function ($query, $search) {
                if ($search != 'all') {
                    $query->where('vends.cashless_terminal_id', $search);
                }
            })
            ->when($request->cashless_mfg, function ($query, $search) {
                // Filter by user-defined card terminal manufacturer.
                // Sourced from card_terminals.name via vends.card_terminal_id
                // (previously read live from acb_vmc_pa_json->CSHL_MFG, which
                // was unreliable). See VendController::indexCustomer for the
                // matching join on card_terminals.
                if ($search === 'undefined') {
                    // "N/A" — no card terminal bound. Mirrors the same branch
                    // in HasFilter::filterVendsDB.
                    $query->whereNull('vends.card_terminal_id');
                } elseif ($search != 'all') {
                    $query->whereHas('cardTerminal', function ($q) use ($search) {
                        $q->where('name', $search);
                    });
                }
            })
            ->when($request->account_manager_name, function ($query, $search) {
                $query->where('customers.account_manager_json->name', 'LIKE', "{$search}%");
            })
            ->when($request->codes, function ($query, $search) {
                VendCode::whereSearch($query, (string) $search, contains: true);
            })
            ->when($request->channel_codes, function ($query, $search) {
                if (strpos($search, ',') !== false) {
                    $search = explode(',', $search);
                } else {
                    $search = [$search];
                }

                $query->whereIn('vends.id', DB::table('vend_channels')->select('vend_id')->whereIn('code', $search)->where('vend_channels.is_active', true)->pluck('vend_id'));
            })
            ->when($request->delivery_platform_id, function ($query, $search) {
                if ($search != 'all') {
                    $query->whereHas('deliveryProductMappingVends.deliveryProductMapping.deliveryPlatformOperator.deliveryPlatform', function ($query) use ($search) {
                        $query->where('id', $search);
                    });
                }
            })
            ->when($request->serialNum, function ($query, $search) {
                $query->where('serial_num', 'LIKE', "%{$search}%");
            })
            ->when($request->customer, function ($query, $search) {
                $query->whereHas('customer', fn ($customer) => SiteSearch::for($search)->applyTo($customer));
            })
            ->when($request->preferredDays, fn ($query, $search) => Customer::wherePreferredDays($query, $search))
            ->when($request->product_code, function ($query, $search) {
                $query->where('products.code', 'LIKE', "%{$search}%");
            })
            ->when($request->product_name, function ($query, $search) {
                $query->where('products.name', 'LIKE', "%{$search}%");
            })
            ->when($request->categories, function ($query, $search) {
                $query->whereIn('categories.id', $search);
            })
            ->when($request->categoryGroups, function ($query, $search) {
                $query->whereIn('category_groups.id', $search);
            })
            ->when($request->fan_rpm !== null && $request->fan_rpm !== '' && $request->fan_rpm !== 'all', function ($query) use ($request) {
                $search = $request->fan_rpm;
                if ($search == '0') {
                    $query->where('vends.is_fan_enabled', true)->where('vends.parameter_json->fan', 0);
                } elseif ($search == '>0') {
                    $query->where('vends.is_fan_enabled', true)->where('vends.parameter_json->fan', '>', 0);
                } elseif ($search == 'N/A') {
                    $query->where('vends.is_fan_enabled', false);
                } elseif ($search == '--') {
                    $query->where('vends.is_fan_enabled', true)->where(function ($q) {
                        $q->whereNull('vends.parameter_json->fan');
                    });
                }
            })
            ->when($request->is_active, function ($query, $search) use ($request) {
                $columnName = $request->indexType ? $request->indexType.'.is_active' : 'vends.is_active';
                if ($search != 'all') {
                    $query->where($columnName, filter_var($search, FILTER_VALIDATE_BOOLEAN));
                }
            })
            ->when($request->is_testing, function ($query, $search) {
                if ($search != 'all') {
                    $query->where('vends.is_testing', filter_var($search, FILTER_VALIDATE_BOOLEAN));
                }
            })
            // "Is Server Price?" (Machine Settings index): server = follows the Site's RP, machine = board price.
            ->when(in_array($request->input('is_server_price'), ['server', 'machine'], true), function ($query) use ($request) {
                $query->where('vends.is_using_server_price', $request->input('is_server_price') === 'server');
            })
            ->when($request->status, function ($query, $search) {
                // dd('here', $search, $request->all(), $query->toSql());
                if ($search != 'all') {
                    switch ($search) {
                        case 'factory':
                            $query->where('vends.is_testing', true)->where('vends.is_active', false);
                            break;
                        case 'active':
                            $query->where('vends.is_active', true)->where('vends.is_testing', false);
                            break;
                        case 'inactive':
                            $query->where('vends.is_active', false)->where('vends.is_testing', false);
                            break;
                        case 'disposed':
                            $query->where('vends.is_disposed', true);
                            break;
                    }
                }

                // dd($query->toSql());
            })
            ->when($request->is_mqtt, function ($query, $search) {
                if ($search != 'all') {
                    $query->where('vends.is_mqtt', filter_var($search, FILTER_VALIDATE_BOOLEAN));
                }
            })
            ->when($request->is_mqtt_active, function ($query, $search) {
                if ($search != 'all') {
                    $query->where('vends.is_mqtt', true)->where('vends.is_mqtt_active', filter_var($search, FILTER_VALIDATE_BOOLEAN));
                }
            })
            ->when($request->is_door_open, function ($query, $search) {
                if ($search != 'all') {
                    $query->where('parameter_json->door', '=', $search);
                }
            })
            ->when($request->modem_type_id, function ($query, $search) {
                if ($search != 'all') {
                    if ($search == 'undefined') {
                        $query->whereNull('modem_type_id');
                    } else {
                        $query->where('modem_type_id', $search);
                    }
                }
            })
            ->when($request->simcard_id, function ($query, $search) {
                if ($search != 'all') {
                    $query->where('vends.simcard_id', $search);
                }
            })
            ->when($request->tempHigherThan, function ($query, $search) {
                if (is_numeric($search)) {
                    $query->where('temp', '>=', $search * 10);
                }
            })
            ->when($request->t2HigherThan, function ($query, $search) {
                if (is_numeric($search)) {
                    $query->where('parameter_json->t2', '>=', $search * 10);
                }
            })
            ->when($request->tempDeltaHigherThan, function ($query, $search) {
                if (is_numeric($search)) {
                    $query
                        ->whereNotNull('parameter_json->t2')
                        ->where('parameter_json->t2', '!=', VendTemp::TEMPERATURE_ERROR)
                        ->whereRaw('temp - json_extract(parameter_json, "$.t2") > ?', [$search * 10]);
                }
            })
            ->when($request->errors, function ($query, $search) {
                if (in_array('errors_only', $search)) {
                    $query->whereIn(
                        'vends.id',
                        DB::table('vend_channels')
                            ->select('vend_id')
                            ->where('vend_channels.is_active', true)
                            ->whereIn('vend_channels.id', DB::table('vend_channel_error_logs')
                                ->select('vend_channel_id')
                                ->where('is_error_cleared', false)
                                ->pluck('vend_channel_id'))
                            ->pluck('vend_id')
                    );
                } else {
                    $query->whereIn(
                        'vends.id',
                        DB::table('vend_channels')
                            ->select('vend_id')
                            ->where('vend_channels.is_active', true)
                            ->whereIn('vend_channels.id', DB::table('vend_channel_error_logs')
                                ->leftJoin('vend_channel_errors', 'vend_channel_errors.id', '=', 'vend_channel_error_logs.vend_channel_error_id')
                                ->select('vend_channel_id')
                                ->where('is_error_cleared', false)
                                ->whereIn('vend_channel_errors.id', $search)
                                ->pluck('vend_channel_id'))
                            ->pluck('vend_id')
                    );
                }
            })
            ->when($request->key_id, function ($query, $search) {
                if ($search != 'all') {
                    $query->where('key_id', $search);
                }
            })
            ->when($request->lcd_monitor_id, function ($query, $search) {
                if ($search != 'all') {
                    if ($search == 'undefined') {
                        $query->whereNull('lcd_monitor_id');
                    } else {
                        $query->where('lcd_monitor_id', $search);
                    }
                }
            })
            ->when($request->led_matrix_panel_id, function ($query, $search) {
                if ($search != 'all') {
                    if ($search == 'undefined') {
                        $query->whereNull('led_matrix_panel_id');
                    } else {
                        $query->where('led_matrix_panel_id', $search);
                    }
                }
            })
            ->when($request->location_type_id, function ($query, $search) {
                if ($search != 'all') {
                    $query->where('location_type_id', $search);
                }
            })
            ->when($request->locationTypes, function ($query, $search) {
                if (! in_array('all', $search)) {
                    $query->whereIn('location_type_id', $search);
                }
            })
            ->when($request->operator_id, function ($query, $search) {
                if ($search != 'all') {
                    $query->where('vends.operator_id', $search);
                }
            })
            ->when($request->operators, function ($query, $search) {
                if (! in_array('all', $search)) {
                    $query->whereIn('vends.operator_id', $search);
                }
            })
            ->when($request->is_online, function ($query, $search) {
                if ($search != 'all') {
                    if ($search == 'true') {
                        $search = true;
                    } else {
                        $search = false;
                    }
                    $query->where('is_online', $search);
                }
            })
            ->when($request->is_sensor, function ($query, $search) {
                if ($search != 'all') {
                    if ($search == 'true') {
                        $query->whereIn('parameter_json->Sensor', ['1', '3', '5', '7', '9']);
                    } else {
                        $query->whereIn('parameter_json->Sensor', ['0', '2', '4', '6', '8', '10']);
                    }
                }
            })
            ->when($request->lastVisitedGreaterThan, function ($query, $search) {
                $query->whereDate('customers.last_invoice_date', '<=', Carbon::now()->subDays($search)->toDateString());
            })
            ->when($request->balanceStockLessThan, function ($query, $search) {
                $query->where('balance_percent', '<=', $search);
            })
            ->when($request->remainingSkuLessThan, function ($query, $search) {
                $query->where('out_of_stock_sku_percent', '>=', (100 - $search));
            })
            ->when($request->selling_price_type, function ($query, $search) {
                $query->whereHas('customer', function ($query) use ($search) {
                    $query->where('selling_price_type', $search);
                });
            })
            ->when($request->apk_ver, function ($query, $search) {
                // Both report channels — see ReportedApkVersion::applyVersionFilter.
                ReportedApkVersion::applyVersionFilter($query, $search);
            })
            ->when($request->firmware_ver, function ($query, $search) {
                $search = hexdec($search);
                $query->where('parameter_json->Ver', 'LIKE', "{$search}%");
            })
            ->when($request->vend_config_id, function ($query, $search) {
                if ($search != 'all') {
                    $query->where('vends.vend_config_id', $search);
                }
            })
            ->when($request->vend_model_id, function ($query, $search) {
                if ($search != 'all') {
                    $query->where('vends.vend_model_id', $search);
                }
            })
            ->when($request->vend_prefix_id, function ($query, $search) {
                if ($search != 'all') {
                    $query->where('vends.vend_prefix_id', $search);
                }
            })
            ->when($request->vendConfigs, function ($query, $search) {
                if (! in_array('all', $search)) {
                    $query->whereIn('vends.vend_config_id', $search);
                }
            })
            ->when($request->vendContracts, function ($query, $search) {
                if (! in_array('all', $search)) {
                    $query->whereIn('vend_contract_id', $search);
                }
            })
            ->when($request->vendModels, function ($query, $search) {
                if (! in_array('all', $search)) {
                    $query->whereIn('vends.vend_model_id', $search);
                }
            })
            ->when($request->vendPrefixes, function ($query, $search) {
                if (! in_array('all', $search)) {
                    if (in_array('single-ud', $search)) {
                        $search = array_unique(array_merge($search, [56, 57, 58, 60, 63, 64, 76, 83]));
                        unset($search[array_search('single-ud', $search)]);
                    }
                    $query->whereIn('vends.vend_prefix_id', $search);
                }
            })
            ->when($request->vendRecordsThirtyDaysAmountAverageLessThan, function ($query, $search) {
                $query->where('virtual_vend_records_thirty_days_amount_average', '<=', $search * 100);
            })
            ->when($request->vend_serial_number_code, function ($query, $search) {
                $query->where('vend_serial_numbers.code', 'LIKE', "%{$search}%");
            })
            ->when($request->sortKey, function ($query, $search) use ($request) {
                if (strpos($search, '->')) {
                    $inputSearch = explode('->', $search);
                    // C3: whitelist identifier chars before raw interpolation (no-op for valid sort keys)
                    $inputSearch[0] = preg_replace('/[^A-Za-z0-9_]/', '', $inputSearch[0] ?? '');
                    $inputSearch[1] = preg_replace('/[^A-Za-z0-9_]/', '', $inputSearch[1] ?? '');
                    if ($search === 'totals_json->two_days_error_rate' or $search === 'totals_json->seven_days_error_rate') {
                        $query->orderByRaw('(CAST(json_unquote(json_extract(`'.$inputSearch[0].'`, "$.'.$inputSearch[1].'")) AS DECIMAL(10,2))) '.(filter_var($request->sortBy, FILTER_VALIDATE_BOOLEAN) ? 'asc' : 'desc'));
                    } else {
                        $query->orderByRaw('LENGTH(json_unquote(json_extract(`'.$inputSearch[0].'`, "$.'.$inputSearch[1].'")))'.(filter_var($request->sortBy, FILTER_VALIDATE_BOOLEAN) ? 'asc' : 'desc'));
                    }

                    $query->orderBy($search, filter_var($request->sortBy, FILTER_VALIDATE_BOOLEAN) ? 'asc' : 'desc');
                } else {
                    if ($search == 'balance_percent' or $search == 'out_of_stock_sku_percent') {
                        $query->orderByRaw('ISNULL('.$search.'), '.$search.' '.(filter_var($request->sortBy, FILTER_VALIDATE_BOOLEAN) ? 'asc' : 'desc'));
                    } else {
                        $query->orderBy($search, filter_var($request->sortBy, FILTER_VALIDATE_BOOLEAN) ? 'asc' : 'desc');
                    }
                }

                if ($search === 'vends.is_online') {
                    $query->orderBy('vends.code', 'asc');
                }
            });
    }
}
