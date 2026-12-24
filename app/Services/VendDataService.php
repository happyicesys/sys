<?php

namespace App\Services;

use App\Jobs\CreateVendData;
use App\Jobs\Ota\ServeOtaChunkOverMqtt;
use App\Jobs\Ota\ServeOtaManifestOverMqtt;
use App\Jobs\PublishMqtt;
use App\Jobs\SendHttpDataToLogServer;
// use App\Models\VendData;
// use App\Models\VendJob;
use App\Jobs\SyncAcbStatus;
use App\Jobs\SyncAcbVmcPa;
use App\Jobs\SyncP;
use App\Jobs\UpdateHttpLastUpdated;
// use App\Jobs\SyncDeliveryPlatformMenu;
// use App\Jobs\SyncIsMqttVend;
use App\Jobs\UpdateModemLastUpdated;
use App\Jobs\Vend\CreateVendTransaction;
use App\Jobs\Vend\GetPaymentGatewayQR;
use App\Jobs\Vend\GetPurchaseConfirm;
use App\Jobs\Vend\IncrementVendDailyStat;
use App\Jobs\Vend\RecordVendLinkHealth;
use App\Jobs\Vend\RecordVendOtaModem;
use App\Jobs\Vend\RecordVendTradeQueue;
use App\Jobs\Vend\SyncFeatureApkSetting;
// use App\Jobs\Vend\CreateVendStatistics;
use App\Jobs\Vend\SyncFreezerControlAck;
use App\Jobs\Vend\SyncFreezerPowerEvent;
use App\Jobs\Vend\SyncFreezerStatus;
use App\Jobs\Vend\SyncJobApkSetting;
use App\Jobs\Vend\SyncVendChannels;
use App\Jobs\Vend\SyncVendParameter;
use App\Jobs\Vend\SyncVendTransactionTotalsJson;
use App\Jobs\Vend\UpdateApkVersion;
use App\Jobs\Vend\UpdateMqttLastUpdated;
use App\Jobs\Vend\UpdateVendStatistics;
use App\Models\Customer;
use App\Models\ModemUnit;
use App\Models\Scopes\OperatorCustomerFilterScope;
use App\Models\Scopes\OperatorVendFilterScope;
use App\Models\Vend;
use App\Support\ApkRestartDetector;
use Carbon\Carbon;
// use PhpMqtt\Client\Facades\MQTT;
use Illuminate\Support\Facades\Cache;

class VendDataService
{
    public function standardizedVendData($input, $connectionType)
    {
        $input = collect($input);

        if (strpos($input, '&') !== false) {
            $input = $input->first();
            $finalInput = [];
            foreach (explode('&', $input) as $processInput) {
                // A segment without '=' (or with a bare key) is skipped, not fatal:
                // the value may itself contain '=' (base64 padding), so split once.
                $parts = explode('=', $processInput, 2);
                if (count($parts) !== 2) {
                    continue;
                }
                [$a, $b] = $parts;
                $finalInput[$a] = $b;
            }
            $finalInput = collect($finalInput);
        } else {
            $finalInput = $input;
        }

        return $finalInput;
    }

    public function decodeVendData($input)
    {
        $data = [];
        $processedDataArr = [];

        if (isset($input['f']) and isset($input['g']) and isset($input['m']) and isset($input['p']) and isset($input['t'])) {
            foreach ($input as $dataIndex => $data) {
                switch ($dataIndex) {
                    case 'f':
                        break;
                    case 't':
                        break;
                    case 'm':
                        $processedDataArr['code'] = $data;
                        break;
                    case 'g':
                        break;
                    case 'p':
                        if (isset($data)) {
                            if (strpos($data, ' ')) {
                                $data = str_replace(' ', '+', $data);
                            }
                            if (substr($data, -1) == '!') {
                                $data = base64_decode(substr_replace($data, '=', -1));
                            } else {
                                $data = base64_decode($data);
                            }
                            $processedDataArr['content'] = $data;
                        }
                        break;
                    default:
                }
            }

            if (str_starts_with($processedDataArr['content'], '{"') or empty($input['p'])) {
                $jsonData = json_decode($processedDataArr['content'], true);

                $processedDataArr['data'] = $jsonData;

            } else {
                $processedDataArr['data']['Vid'] = json_decode($processedDataArr['code'], true);
                $processedDataArr['data']['Type'] = 'CHANNEL';
                $processedDataArr['data']['channels'] = [];
                $byteData = unpack('C*', $processedDataArr['content']);

                if (! empty($byteData)) {
                    switch ($byteData[1]) {
                        case 65:
                            $processedDataArr['data']['label'] = 'A';
                            break;
                        case 66:
                            $processedDataArr['data']['label'] = 'B';
                            break;
                        case 67:
                            $processedDataArr['data']['label'] = 'C';
                            break;
                        case 83:
                            $processedDataArr['data']['label'] = 'S';
                            break;
                        default:
                            $processedDataArr['data']['label'] = 'error';
                    }
                }

                // if(!empty($byteData) && $byteData[1] == 83) {
                if (! empty($byteData)) {
                    $byteSize = (count($byteData) - 5) / 11;
                    if ($byteSize == 60) {
                        // INT16U id;
                        // INT8U Col_FaultCode;
                        // INT8U Col_Capacity;
                        // INT8U Col_GoodsCount;
                        // INT32U Col_Price;
                        // INT16U Col_ProductId;
                        $i = 2;
                        $i += 4;
                        for ($j = 0; $j < $byteSize; $j++) {
                            $channelArr = [];
                            $channelCode = $byteData[$i++];
                            $channelCode += $byteData[$i++] * 0x100;
                            $channelArr['channel_code'] = $channelCode;

                            $channelArr['error_code'] = $byteData[$i++];
                            $channelArr['capacity'] = $byteData[$i++];
                            $channelArr['qty'] = $byteData[$i++];

                            $amount = $byteData[$i++];
                            $amount += $byteData[$i++] * 0x100;
                            $amount += $byteData[$i++] * 0x10000;
                            $amount += $byteData[$i++] * 0x1000000;
                            $channelArr['amount'] = $amount;
                            $i += 2;
                            if (is_array($channelArr)) {
                                array_push($processedDataArr['data']['channels'], $channelArr);
                            }
                        }
                    } else {
                        // INT16U id;
                        // INT8U Col_FaultCode;
                        // INT8U Col_Capacity;
                        // INT8U Col_GoodsCount;
                        // INT32U Col_Price;
                        // INT16U Col_ProductId;
                        // INT16U discount_grp;
                        // INT32U Col_Price2;
                        // INT16U lock_cnt;
                        $byteSize = (count($byteData) - 5) / 19;
                        $i = 2;
                        if ($processedDataArr['data']['label'] === 'S') {
                            $i += 4;
                        } else {
                            $i += 2;
                        }
                        for ($j = 0; $j < $byteSize; $j++) {
                            $channelArr = [];
                            $channelCode = $byteData[$i++];
                            $channelCode += $byteData[$i++] * 0x100;
                            $channelArr['channel_code'] = $channelCode;
                            $channelArr['error_code'] = $byteData[$i++];
                            $channelArr['capacity'] = $byteData[$i++];
                            $channelArr['qty'] = $byteData[$i++];
                            $amount = $byteData[$i++];
                            $amount += $byteData[$i++] * 0x100;
                            $amount += $byteData[$i++] * 0x10000;
                            $amount += $byteData[$i++] * 0x1000000;
                            $channelArr['amount'] = $amount;
                            $productId = $byteData[$i++];
                            $productId += $byteData[$i++] * 0x100;
                            $channelArr['product_id'] = $productId;
                            $discountGroup = $byteData[$i++];
                            $discountGroup += $byteData[$i++] * 0x100;
                            $channelArr['discount_group'] = $discountGroup;
                            $amount2 = $byteData[$i++];
                            $amount2 += $byteData[$i++] * 0x100;
                            $amount2 += $byteData[$i++] * 0x10000;
                            $amount2 += $byteData[$i++] * 0x1000000;
                            $channelArr['amount2'] = $amount2;
                            $lockQty = $byteData[$i++];
                            $lockQty += $byteData[$i++] * 0x100;
                            $channelArr['lock_qty'] = $lockQty;
                            if (is_array($channelArr)) {
                                array_push($processedDataArr['data']['channels'], $channelArr);
                            }
                        }
                    }
                }
            }
            $data = $processedDataArr['data'];
        } else {
            $data = $input;
        }

        return $data;
    }

    /**
     * Whether this machine's APK expects the "1" ack frame back over MQTT.
     *
     * The ack is withheld from the legacy OEM builds (deviceType "ANDROID",
     * apkver 103-126, all retired) which never handled it. Every Happyice build
     * does, and the APK's offline-reboot guard DEPENDS on it: the only thing that
     * resets its "MQTT offline" timer is this ack, so a connected machine that
     * never receives one reboots itself every 10 minutes.
     *
     * "apkver >= 129" alone is not that test any more. On 2026-09-05 the
     * small-board (ZC-83A) series restarted at versionCode 11, so its builds
     * report 11, 12, ... and were silently denied the ack — vend 2638 rebooted
     * every 11 minutes from the moment it took v12 (2026-09-06 23:15) until this
     * change. A ZC-83A board has never run an OEM build, so the device type is
     * the reliable marker for that series; the numeric floor still covers the
     * touchscreen 13x/30x streams and INPAD.
     */
    private function apkUnderstandsMqttAck(?array $apkVerJson): bool
    {
        if (! $apkVerJson || ! isset($apkVerJson['apkver'])) {
            return false;
        }
        if ((int) $apkVerJson['apkver'] >= 129) {
            return true;
        }

        return ($apkVerJson['deviceType'] ?? null) === 'ZC-83A';
    }

    /** Cache key of the apk_ver_json read behind the MQTT ack gate; UpdateApkVersion forgets it. */
    public static function apkVerCacheKey(int $vendId): string
    {
        return 'vend_apkver_'.$vendId;
    }

    public function processVendData($originalInput, $processedInput, $ipAddress, $connectionType)
    {
        $response = isset($originalInput['f']) ? $originalInput['f'].',4,MQ==' : true;
        $saveVendData = true;
        // $requiredMd5 = false;

        if (isset($originalInput['m'])) {
            // Cache vend lookup by code — the same machine posts many times per minute
            // and the code→vend mapping rarely changes. We only cache on hit (not null)
            // so modem-code fallback below still runs for unknown codes.
            $vendCode = $originalInput['m'];
            $vendCacheKey = 'vend_by_code_'.$vendCode;
            $vend = Cache::get($vendCacheKey);
            if (! $vend) {
                // Select only the columns this hot poll path actually reads, instead of
                // SELECT * — the vends row carries several large JSON blobs (parameter,
                // settings, error-log, temp-monitoring, etc.) that made this a >200ms
                // "slow" query on every cache miss even with idx_vends_code. Synchronous
                // consumers here only touch id/code/operator_id(→operator)/customer_id/
                // offline_restart_count; every fan-out job takes Vend via SerializesModels
                // and re-fetches a full, fresh row by id at execution, so trimming the
                // columns cached here doesn't starve them.
                $vend = Vend::withoutGlobalScope(OperatorVendFilterScope::class)
                    ->bareCode($vendCode)
                    ->first(['id', 'code', 'operator_id', 'customer_id', 'offline_restart_count']);
                if ($vend) {
                    Cache::put($vendCacheKey, $vend, now()->addMinutes(5));
                }
            }

            if (! $vend) {
                $modem = ModemUnit::whereRaw("TRIM(LEADING '0' FROM RIGHT(imei, 6)) = ?", [$originalInput['m']])
                    ->first();

                if (! $modem) {
                    return $response;
                }
                UpdateModemLastUpdated::dispatch($modem)->onQueue('default');
                PublishMqtt::dispatch('CX'.ltrim(substr($modem->imei, -6), '0'), $response, 0)->onQueue('default');

                return $response;
            }

            // Check whether the customer's totals_json has been initialised.
            // This is a one-time trigger: once SyncVendTransactionTotalsJson runs
            // and populates totals_json, the column never goes null again.
            //
            // Without caching, every vend POST (machines ping every few seconds)
            // did a PK lookup on `customers` just to read totals_json — even though
            // it is almost always non-null. The 590ms Telescope spike was this query
            // hitting I/O pressure or catching a write lock from the sync job.
            //
            // Strategy:
            //   - Cache HIT  → totals_json is already initialised; skip the DB query.
            //   - Cache MISS → query DB once.
            //       • Non-null  → mark initialised in cache (24 h TTL), no dispatch.
            //       • Null      → dispatch the sync job; do NOT cache (keep querying
            //                     until the job populates it, then the next request
            //                     will cache the initialised state).
            if ($vend->customer_id) {
                $totalsInitKey = 'customer_totals_init_'.$vend->customer_id;
                if (! Cache::has($totalsInitKey)) {
                    $customer = Customer::withoutGlobalScope(OperatorCustomerFilterScope::class)
                        ->select('id', 'totals_json')
                        ->find($vend->customer_id);
                    if ($customer) {
                        if (! $customer->totals_json) {
                            SyncVendTransactionTotalsJson::dispatch($vend)->onQueue('default');
                        } else {
                            // totals_json is populated — cache this permanently-true fact.
                            Cache::put($totalsInitKey, true, now()->addHours(24));
                        }
                    }
                }
            }

            if (isset($processedInput['Type'])) {
                switch ($processedInput['Type']) {
                    case 'ACBVMCPA':
                        SyncAcbVmcPa::dispatch($processedInput, $vend)->onQueue('default');
                        break;
                    case 'ACBSTATUS':
                        SyncAcbStatus::dispatch($processedInput, $vend)->onQueue('default');
                        break;
                    case 'CHANNEL':
                        SyncVendChannels::dispatch($processedInput, $vend)->onQueue('high');
                        break;
                    case 'CONFIRM':
                        if (isset($processedInput['orderid'])) {
                            GetPurchaseConfirm::dispatch($processedInput['orderid'], $vend)->onQueue('high');
                        }
                        break;
                    case 'JOBAPKSETTING':
                        SyncJobApkSetting::dispatch($processedInput, $vend)->onQueue('default');
                        break;
                    case 'FEATUREAPKSETTING':
                        SyncFeatureApkSetting::dispatch($processedInput, $vend)->onQueue('default');
                        break;
                    case 'PWRON':
                        // The ack gate below caches apk_ver_json; drop it now (and again
                        // in the job once written) so the new version is read at once.
                        Cache::forget(self::apkVerCacheKey($vend->id));
                        UpdateApkVersion::dispatch($processedInput, $vend)->onQueue('default');
                        // Daily PWRON counter per machine. Date is captured here (not in
                        // the job) so a queue lag across midnight still buckets correctly.
                        // Run inline (dispatchSync): the job body is a single atomic
                        // INSERT ... ON DUPLICATE KEY UPDATE (~1ms). A full queue round-trip
                        // per PWRON was flooding the low queue with thousands of one-statement
                        // jobs. Same statement, same date, same output — just no queue hop.
                        // Guarded so a transient DB error on this non-critical counter can
                        // never break the ingest path (the queued version was fault-isolated).
                        try {
                            IncrementVendDailyStat::dispatchSync(
                                $vend->id,
                                $vend->code,
                                'pwron',
                                Carbon::now()->toDateString()
                            );
                        } catch (\Throwable $e) {
                            \Log::warning('IncrementVendDailyStat inline failed', [
                                'vend_id' => $vend->id,
                                'error' => $e->getMessage(),
                            ]);
                        }
                        // A real APK restart (not a reconnect, not an install) — the Ops
                        // Dashboard's "APK restarting" alert counts these per day.
                        try {
                            if (ApkRestartDetector::observe($vend->id, $originalInput['f'] ?? null, $processedInput['apkver'] ?? null)) {
                                IncrementVendDailyStat::dispatchSync(
                                    $vend->id,
                                    $vend->code,
                                    'apk_restart',
                                    Carbon::now()->toDateString()
                                );
                            }
                        } catch (\Throwable $e) {
                            \Log::warning('APK restart counter failed', [
                                'vend_id' => $vend->id,
                                'error' => $e->getMessage(),
                            ]);
                        }
                        break;
                    case 'UIHEALTH':
                        // The APK's own UI watchdog (mark1-apk 306+): the main looper
                        // stalled, the draw pipeline stopped producing frames, or the
                        // hourly page round-trip failed.
                        //
                        // This is the ONLY frame that says anything about the screen.
                        // Every other liveness signal we have — VENDER, ACBSTATUS, the
                        // P polls — is relayed off the serial link by ThreadForBrd and
                        // keeps arriving unbroken on a machine whose UI is completely
                        // dead (machine 2844, 2026-09-21). Treat a gap in those as
                        // "the machine is not reporting", never as "the screen is fine".
                        //
                        // The payload itself (stack frames, stage, elapsed ms) is kept
                        // verbatim in vend_data by the default branch below — that is
                        // the diagnostic; these counters are only the "which machines"
                        // index over it.
                        $uiMetric = match ((string) ($processedInput['event'] ?? '')) {
                            'looper_stall' => 'ui_looper_stall',
                            'no_frames' => 'ui_no_frames',
                            'probe_fail' => 'ui_probe_fail',
                            'probe_pass' => 'ui_probe_pass',
                            // The stall cleared by itself (sent right after it, from the
                            // watchdog thread). Counted on its own metric so Needs attention
                            // flags only a stall that never recovered (Brian, 2026-10-25) —
                            // never added to the stall count.
                            'looper_recovered' => 'ui_looper_recovered',
                            // probe_abort means a customer walked up mid-probe — it is not a
                            // measurement. Stored, not counted.
                            default => null,
                        };
                        if ($uiMetric !== null) {
                            // Inline like the PWRON counter: one atomic statement, and a
                            // queue hop per frame buys nothing. Guarded so a transient DB
                            // error on a diagnostic counter can never break ingest.
                            try {
                                IncrementVendDailyStat::dispatchSync(
                                    $vend->id,
                                    $vend->code,
                                    $uiMetric,
                                    Carbon::now()->toDateString()
                                );
                            } catch (\Throwable $e) {
                                \Log::warning('IncrementVendDailyStat inline failed (UIHEALTH)', [
                                    'vend_id' => $vend->id,
                                    'metric' => $uiMetric,
                                    'error' => $e->getMessage(),
                                ]);
                            }
                        }
                        break;
                    case 'REFILL':
                        break;
                    case 'REQQR':
                        GetPaymentGatewayQR::dispatch($originalInput, $processedInput, $vend)
                            ->onQueue('high');
                        break;
                    case 'OTAREQ':
                        // Big-board 309+: OTA check over MQTT once its HTTPS poll keeps
                        // failing (CMI-HK route). Answered on CM<code>, never stored.
                        ServeOtaManifestOverMqtt::dispatch($vend->id, $processedInput)->onQueue('low');
                        $saveVendData = false;
                        break;
                    case 'OTACHUNK':
                        // One piece of the APK over MQTT; 'low' so a transfer never
                        // sits in front of a payment. ~140 per transfer: never stored.
                        ServeOtaChunkOverMqtt::dispatch($vend->id, $processedInput)->onQueue('low');
                        $saveVendData = false;
                        break;
                    case 'STATIS1':
                        UpdateVendStatistics::dispatch($processedInput, $vend)->onQueue('default');
                        break;
                    case 'TIME':
                        $operatorTimezone = config('app.timezone');
                        if ($vend->operator) {
                            $operatorTimezone = $vend->operator->timezone;
                        }
                        $response = isset($originalInput['f']) ?
                          $originalInput['f'].','.strlen(base64_encode('TIME'.Carbon::now()->setTimezone($operatorTimezone)->format('Y-m-d H:i:s'))).','.base64_encode('TIME'.Carbon::now()->setTimezone($operatorTimezone)->format('Y-m-d H:i:s')) :
                          true;
                        break;
                    case 'TRADE':
                        CreateVendTransaction::dispatch($processedInput, $vend, true)->onQueue('default');
                        break;
                    case 'VENDER':
                        // Shared heartbeat (Brian, 2026-12-24): big 336+ / small 16+ put the app's own
                        // health in one "App" object on the VMC's status and send "P" only while that
                        // status is not getting through. Taken out before parameter_json is saved, so
                        // that stays exactly what the VMC said. Older apps have no "App": as before.
                        if (array_key_exists('App', $processedInput)) {
                            $appHealth = $processedInput['App'];
                            unset($processedInput['App']);
                            if (is_array($appHealth)) {
                                // Never let app health cost us the temperature behind it.
                                try {
                                    $this->recordAppHealth($appHealth, $vend);
                                } catch (\Throwable $e) {
                                    \Log::warning('App health on VENDER failed', ['vend_id' => $vend->id, 'error' => $e->getMessage()]);
                                }
                            }
                        }
                        SyncVendParameter::dispatch($processedInput, $vend)->onQueue('default');
                        break;
                    case 'P':
                        $this->recordAppHealth($processedInput, $vend);
                        $saveVendData = false;
                        break;
                    case 'FREEZERSTATUS':
                    case 'SELFCHK':
                        // Smart freezer serviceability snapshot / daily diagnostic. Merged into
                        // vends.freezer_status_json in one statement (see FreezerStatusService).
                        SyncFreezerStatus::dispatch($processedInput, $vend, $processedInput['Type'])->onQueue('default');
                        break;
                    case 'FREEZERCTLACK':
                        // Smart freezer's answer to a remote cabinet control from Setting/Edit
                        // (FreezerControlService). 'high': a technician is watching the button.
                        SyncFreezerControlAck::dispatch($processedInput, $vend)->onQueue('high');
                        // Already stored in full (excerpt included) in freezer_control_commands;
                        // mirroring the 12 KB payload into vend_data would double it for no reader.
                        $saveVendData = false;
                        break;
                    case 'POWERCUT':
                    case 'POWERRESTORED':
                        // Mains lost / restored on the freezer's reserve battery. 'high' because POWERCUT is a
                        // last gasp sent on battery and must be applied ahead of the reconnect flood behind it.
                        SyncFreezerPowerEvent::dispatch(
                            $processedInput,
                            $vend,
                            $processedInput['Type'] === 'POWERRESTORED'
                        )->onQueue('high');
                        break;
                    default:
                        $saveVendData = true;
                }
            }

            if ($connectionType == 'http') {
                // Debounce at DISPATCH time. The job already no-ops unless >=30s have
                // passed since the last write (or the machine is offline), so enqueuing
                // one per packet just floods the queue with near-certain no-ops. Gating
                // here keeps the same ~30s write cadence. Recovery from offline still
                // fires on the first packet after a quiet spell — by then the machine
                // has been silent well past 30s, so this key has expired.
                if (! Cache::has('http_last_updated_'.$vend->id)) {
                    UpdateHttpLastUpdated::dispatch($vend->id)->onQueue('default');
                    Cache::put('http_last_updated_'.$vend->id, true, now()->addSeconds(30));
                }
            }

            if ($connectionType == 'mqtt') {
                // Same dispatch-time debounce as the http branch above (mirrors the
                // job's own 30s guard on mqtt_last_updated_at). PublishMqtt below is
                // intentionally NOT debounced — it must answer every packet.
                if (! Cache::has('mqtt_last_updated_'.$vend->id)) {
                    UpdateMqttLastUpdated::dispatch($vend->id)->onQueue('default');
                    Cache::put('mqtt_last_updated_'.$vend->id, true, now()->addSeconds(30));
                }

                // apk_ver_json is read apart from the cached vend row (which is trimmed
                // to a few columns) and cached 5 min under its own key. It changes only
                // on PWRON, and that branch above forgets the key before dispatching
                // UpdateApkVersion (which forgets it again after writing), so the gate
                // still sees a new version at once — without a PK read per frame.
                $freshApkVer = Cache::remember(self::apkVerCacheKey($vend->id), now()->addMinutes(5), function () use ($vend) {
                    return (array) Vend::withoutGlobalScope(OperatorVendFilterScope::class)
                        ->where('id', $vend->id)
                        ->value('apk_ver_json');
                });
                if ($this->apkUnderstandsMqttAck($freshApkVer)) {
                    PublishMqtt::dispatch('CM'.$vend->code, $response, 0)->onQueue('default');
                }
            }

            // Trigger smart alert check for this specific vend (Debounced: Run max once every 10 mins)
            if (! Cache::has('detect_temp_trends_'.$vend->id)) {
                \App\Jobs\DetectTempTrends::dispatch($vend->id)->onQueue('low');
                Cache::put('detect_temp_trends_'.$vend->id, true, now()->addMinutes(10));
            }

        }

        // MQTT-only filter: don't persist heartbeats. A heartbeat = no Type in the
        // decoded payload (covers both empty-`p` pings like {"f":...,"p":"",...} and
        // ACK echoes like ["{vendcode},4,MQ=="] that don't decode to anything).
        // These fire continuously per machine and bloat vend_data without adding signal.
        // Type 'P' polls are already filtered globally in the case 'P' branch above.
        if ($connectionType == 'mqtt' && ! isset($processedInput['Type'])) {
            $saveVendData = false;
        }

        if ($saveVendData) {
            // Switched from external log server (SendHttpDataToLogServer) to local vend_data table
            // for stability. Kill switch: set LOG_TO_VEND_DATA=false in .env to disable without a deploy.
            // To revert: comment the local dispatch and uncomment the HTTP dispatch.
            // if (config('app.env') == 'production' && config('app.log_server_url') && config('app.log_server_access_token')) {
            //   SendHttpDataToLogServer::dispatch($originalInput)->onQueue('default');
            // }
            if (config('app.log_to_vend_data')) {
                CreateVendData::dispatch($originalInput, $processedInput, $ipAddress, $connectionType)->onQueue('default');
            }
        }

        // Staged ack-format restore (ACK_FIX_PLAN.md, apk/mark1-apk). The APK
        // parses "<fid>,<len>,<base64>" — response()->json() wraps that in literal
        // quotes, which has broken every HTTP ack fleet-wide since 2025-07-05 and
        // drives the duplicate-TRADE re-uploads. Vends in raw_ack_vends get the
        // raw string back (the pre-2025 behaviour, still what MQTT publishes);
        // everyone else keeps the JSON-wrapped ack until the rollout widens.
        // The is_string guard keeps the no-'f' edge case ($response === true) on
        // the JSON path, identical for both groups.
        $rawAckVends = config('app.raw_ack_vends', []);
        $rawAck = is_string($response)
          && (in_array('*', $rawAckVends, true)
            || in_array((int) ($originalInput['m'] ?? 0), $rawAckVends, true));

        return $rawAck ? response($response) : response()->json($response);
    }

    /**
     * The app's own health, from a "P" heartbeat or from "App" on the VMC's status
     * (VENDER). New health fields go here, so both roads carry them.
     */
    private function recordAppHealth(array $processedInput, Vend $vend): void
    {
        // 'P' is a heartbeat that fires continuously per machine. SyncP only
        // rewrites offline_restart_count + its datetime — a monotonic counter
        // that rarely moves — so almost every dispatch was a queued no-op.
        // Only sync when the reported counter differs from what we already
        // have. Safe against the cached vend being stale: a missed write would
        // require the counter to fall back to the stale value, which a
        // monotonic counter never does (a reset lowers it → differs → still
        // dispatches, and it self-heals on the next differing packet).
        // 2026-08-14: an ABSENT key means "this heartbeat is not
        // reporting the counter", not "the counter is zero". It used
        // to coalesce to 0, so any machine whose payload omitted the
        // field — every APK with debug mode off, i.e. 462 of 464 —
        // compared its real stored count against 0, saw a difference,
        // and dispatched SyncP, which then wrote that 0. Machines
        // wiped their own counters within one 5-minute heartbeat, and
        // the only non-zero rows left in the fleet belonged to the two
        // debug-mode machines plus four that had gone offline.
        if (array_key_exists('OfflineRestartCount', $processedInput)
            && (string) $vend->offline_restart_count !== (string) $processedInput['OfflineRestartCount']) {
            SyncP::dispatch($processedInput, $vend)->onQueue('default');
        }
        $this->recordLinkHealth($processedInput, $vend);
        $this->recordTradeQueue($processedInput, $vend);
        $this->recordOtaModem($processedInput, $vend);
    }

    /**
     * MQTT link health carried on a "P" heartbeat by big-board 306+ and
     * small-board v14+ (cvmqttmodule MqttLinkStats): the device's running
     * totals for its local day — MqttDrops, MqttConnFails, MqttRecycles,
     * MqttOfflineSec (+ MqttDay, MqttUp). Stored per day in vend_daily_stats
     * by RecordVendLinkHealth as the day's maximum.
     *
     * Absent keys mean an older build that does not measure this: nothing is
     * written, so the dashboard shows "no data", never a false 0 minutes.
     *
     * Write only when something moved. The small board heartbeats every 30 s
     * and a healthy machine reports identical totals all day; offline seconds
     * are compared to the minute, so an outage in progress writes at most
     * once a minute. The device's day is trusted only within a day of ours
     * (board clocks drift — audit A1), otherwise today's date is used.
     */
    /**
     * Unsent-TRADE backlog carried on a "P" heartbeat by big 307+ / small v15+
     * (TradeOutbox): `TrdQ` = trades on disk not yet accepted by mark1,
     * `TrdQAge` = seconds the oldest has waited. Stored as today's latest
     * reading by RecordVendTradeQueue.
     *
     * Absent key = older build, nothing written ("no data"). Written only when
     * it moves: the count changes, or — while trades are waiting — the age
     * crosses a minute. An empty queue writes once per day, so a healthy
     * machine still shows 0 today rather than "no data".
     */
    private function recordTradeQueue(array $input, Vend $vend): void
    {
        if (! array_key_exists('TrdQ', $input) || ! is_numeric($input['TrdQ'])) {
            return;
        }
        $count = max(0, (int) $input['TrdQ']);
        $age = isset($input['TrdQAge']) && is_numeric($input['TrdQAge']) ? max(0, (int) $input['TrdQAge']) : 0;
        if ($count === 0) {
            $age = 0;
        }

        $now = Carbon::now();
        $date = $now->toDateString();
        $fingerprint = $date.'|'.$count.'|'.intdiv($age, 60);
        $cacheKey = 'trade_queue_fp_'.$vend->id;
        if (Cache::get($cacheKey) === $fingerprint) {
            return;
        }
        Cache::put($cacheKey, $fingerprint, now()->addHours(6));

        RecordVendTradeQueue::dispatch($vend->id, (string) $vend->code, $date, $count, $age, $now->toDateTimeString())
            ->onQueue('low');
    }

    /**
     * OTA updater and square-module state carried on a "P" heartbeat by big 307+
     * (apk/mark1-apk/UNRELEASED_V307.md): `OtaFail` = consecutive failed OTA
     * polls/downloads (0 = the last poll was fine), `OtaErr` = the last reason
     * while failing; `ModemFw` / `ModemPdp` = the Air724 square module's
     * firmware and PDP type/APN, present only on boards that have one.
     * Stored on `vends` by RecordVendOtaModem.
     *
     * Absent keys = an older build or no square module: nothing is queued and
     * the stored values stay. The heartbeat repeats the same values all day, so
     * a per-vend fingerprint queues a write only when one of them changed.
     */
    private function recordOtaModem(array $input, Vend $vend): void
    {
        $fields = [];
        if (array_key_exists('OtaFail', $input) && is_numeric($input['OtaFail'])) {
            $fields['ota_fail_streak'] = min(65535, max(0, (int) $input['OtaFail']));
            // Travels with OtaFail: no OtaErr on this beat = the last poll succeeded.
            $fields['ota_last_error'] = self::boundedText($input['OtaErr'] ?? null, 160);
        }
        foreach (['ModemFw' => 'modem_firmware', 'ModemPdp' => 'modem_pdp'] as $key => $column) {
            $value = self::boundedText($input[$key] ?? null, 64);
            if ($value !== null) {
                $fields[$column] = $value;
            }
        }
        if ($fields === []) {
            return;
        }

        $fingerprint = md5(json_encode($fields));
        $cacheKey = 'ota_modem_fp_'.$vend->id;
        if (Cache::get($cacheKey) === $fingerprint) {
            return;
        }
        Cache::put($cacheKey, $fingerprint, now()->addHours(6));

        RecordVendOtaModem::dispatch($vend->id, $fields, Carbon::now()->toDateTimeString())
            ->onQueue('low');
    }

    /** A scalar reduced to a trimmed, non-empty string of at most $max chars, or null. */
    private static function boundedText(mixed $value, int $max): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }

        return mb_substr($text, 0, $max);
    }

    private function recordLinkHealth(array $input, Vend $vend): void
    {
        if (! array_key_exists('MqttOfflineSec', $input)) {
            return;
        }

        $today = Carbon::today();
        $date = $today->toDateString();
        $deviceDay = $input['MqttDay'] ?? null;
        if (is_string($deviceDay) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $deviceDay)) {
            try {
                $parsed = Carbon::createFromFormat('Y-m-d', $deviceDay)->startOfDay();
                if (abs($today->diffInDays($parsed, false)) <= 1) {
                    $date = $parsed->toDateString();
                }
            } catch (\Throwable $e) {
                // unparseable device day: keep ours
            }
        }

        $values = [];
        foreach (RecordVendLinkHealth::METRICS as $key => $metric) {
            if (array_key_exists($key, $input) && is_numeric($input[$key])) {
                $values[$metric] = max(0, (int) $input[$key]);
            }
        }
        if ($values === []) {
            return;
        }

        $fingerprint = implode('|', [
            $date,
            $values['mqtt_drops'] ?? '',
            $values['mqtt_conn_fails'] ?? '',
            $values['mqtt_recycles'] ?? '',
            intdiv($values['mqtt_offline_s'] ?? 0, 60),
        ]);
        $cacheKey = 'link_health_fp_'.$vend->id;
        if (Cache::get($cacheKey) === $fingerprint) {
            return;
        }
        Cache::put($cacheKey, $fingerprint, now()->addHours(6));

        RecordVendLinkHealth::dispatch($vend->id, (string) $vend->code, $date, $values)->onQueue('low');
    }
}
