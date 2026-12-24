<?php

namespace Tests\Feature;

use App\Jobs\SyncOnlineStatus;
use App\Jobs\SyncP;
use App\Jobs\Vend\RecordVendLinkHealth;
use App\Jobs\Vend\RecordVendOtaModem;
use App\Jobs\Vend\RecordVendTradeQueue;
use App\Models\Vend;
use App\Services\AlertEmailService;
use App\Services\MqttService;
use App\Services\VendDataService;
use App\Support\ControllerLink;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * One heartbeat for the VMC and the app (Brian, 2026-12-24): the app's health rides on the VMC's
 * status, and the app says "P" itself only once that status has not got through for 6 minutes.
 * The day is played minute by minute through the real intake and the real every-minute alert job.
 */
class SharedHeartbeatTest extends TestCase
{
    use RefreshDatabase;

    private const HEALTH = [
        'OfflineRestartCount' => 4, 'OfflineRestartCountDatetime' => '2026-12-24 08:00:00',
        'MqttDay' => '2026-12-24', 'MqttDrops' => 3, 'MqttConnFails' => 8, 'MqttRecycles' => 1, 'MqttOfflineSec' => 425,
        'TrdQ' => 2, 'TrdQAge' => 900, 'OtaFail' => 5, 'OtaErr' => 'timeout', 'ModemFw' => 'AT 1.0',
    ];

    private const VMC = ['Type' => 'VENDER', 'Vid' => 2351, 'TEMP' => -213, 'CoinCnt' => 5, 'Ver' => 914];

    private Vend $vend;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-24 10:00:00');
        config(['app.log_to_vend_data' => false]);
        Mail::fake();
        DB::table('operators')->insert([
            'id' => 1, 'code' => 'HIPL', 'name' => 'HIPL', 'timezone' => 'Asia/Singapore', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $customerId = DB::table('customers')->insertGetId([
            'name' => 'Site', 'profile_id' => 1, 'status_id' => 1, 'is_active' => 1, 'operator_id' => 1,
            'totals_json' => '{"a":1}', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $id = DB::table('vends')->insertGetId([
            'code' => 2351, 'name' => 'Machine', 'machine_type' => Vend::MACHINE_TYPE_VENDING_MACHINE, 'operator_id' => 1,
            'customer_id' => $customerId, 'is_active' => 1, 'is_testing' => 0, 'is_online' => 1, 'is_mqtt' => 1, 'temp' => -213,
            'mqtt_last_updated_at' => now(), 'last_updated_at' => now(), 'temp_updated_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->vend = Vend::withoutGlobalScopes()->findOrFail($id);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function send(array $payload, string $road = 'http'): void
    {
        $service = new VendDataService;
        $input = ['f' => '120', 't' => '5', 'm' => '2351', 'g' => '20', 'p' => base64_encode(json_encode($payload))];
        $std = $service->standardizedVendData($input, $road);
        $service->processVendData($std, $service->decodeVendData($std), '10.0.0.1', $road);
    }

    private function row(): object
    {
        return DB::table('vends')->where('id', $this->vend->id)->first();
    }

    public function test_health_on_the_vmc_status_is_recorded_exactly_as_on_the_apps_own_hello(): void
    {
        $jobs = [SyncP::class, RecordVendLinkHealth::class, RecordVendTradeQueue::class, RecordVendOtaModem::class];
        $seen = [];
        foreach (['P' => ['Type' => 'P'] + self::HEALTH, 'VENDER' => self::VMC + ['App' => self::HEALTH]] as $road => $payload) {
            Cache::flush();
            Queue::fake();
            $this->send($payload);
            foreach ($jobs as $job) {
                Queue::assertPushed($job, 1);
            }
            $seen[$road] = [
                Queue::pushed(RecordVendLinkHealth::class)[0]->values,
                DB::table('vends')->count(),
            ];
        }
        $this->assertSame($seen['P'], $seen['VENDER']);
    }

    public function test_the_vmc_status_is_saved_without_the_apps_part(): void
    {
        $this->send(self::VMC + ['App' => self::HEALTH]);

        $saved = json_decode($this->row()->parameter_json, true);
        $this->assertArrayNotHasKey('App', $saved);
        $this->assertSame(914, $saved['Ver']);
        $this->assertSame(-213, (int) $this->row()->temp);
        $this->assertSame(4, (int) $this->row()->offline_restart_count);
    }

    public function test_an_older_app_and_a_broken_app_part_change_nothing_else(): void
    {
        foreach ([self::VMC, self::VMC + ['App' => 'rubbish'], self::VMC + ['App' => null], self::VMC + ['App' => ['TrdQ' => ['x'], 'OtaErr' => ['y'], 'MqttOfflineSec' => 'z']]] as $payload) {
            Carbon::setTestNow(now()->addMinutes(5));
            Cache::flush();
            $this->send($payload);
            $this->assertSame(now()->toDateTimeString(), $this->row()->temp_updated_at);
            $this->assertArrayNotHasKey('App', json_decode($this->row()->parameter_json, true));
        }
        $this->assertNull($this->row()->offline_restart_count_datetime);
    }

    /**
     * Plays $minutes of a machine. The new app's own rule: "P" when no status got through for 6 min, 5 min apart.
     *
     * @return array{offline: ?int, silent: ?int, noData: ?int, restored: ?int, wentRed: bool, hellos: int} minutes of first mail
     */
    private function play(int $minutes, callable $vmcAlive, callable $httpUp, callable $mqttUp, bool $newApp = true): array
    {
        $out = ['offline' => null, 'silent' => null, 'noData' => null, 'restored' => null, 'wentRed' => false, 'hellos' => 0];
        $start = now()->copy();
        $lastStatus = 0;
        $lastHello = 0;
        for ($m = 0; $m <= $minutes; $m++) {
            Carbon::setTestNow($start->copy()->addMinutes($m));
            Cache::flush(); // the 30 s holds have run out by the next minute
            if ($m % 5 === 0 && $vmcAlive($m) && $httpUp($m)) {
                $this->send(self::VMC + ($newApp ? ['App' => self::HEALTH] : []));
                $lastStatus = $m;
            }
            $due = $newApp ? ($m - $lastStatus >= 6 && $m - $lastHello >= 5) : ($m % 5 === 2);
            if ($due) {
                $lastHello = $m;
                if ($httpUp($m)) {
                    $this->send(['Type' => 'P'] + self::HEALTH);
                    $out['hellos']++;
                }
            }
            if ($m % 3 === 0 && $mqttUp($m)) {
                $this->send([], 'mqtt');
            }
            (new SyncOnlineStatus)->handle($this->mock(MqttService::class)->shouldIgnoreMissing(), app(AlertEmailService::class));
            $out['wentRed'] = $out['wentRed'] || ! $this->row()->is_online;
            $row = $this->row();
            if ($row->offline_notification_level > 0) {
                $out['offline'] ??= $m;
            } elseif ($out['offline'] !== null) {
                $out['restored'] ??= $m;
            }
            if ($row->controller_silent_level > 0) {
                $state = ControllerLink::state(Vend::withoutGlobalScopes()->find($row->id));
                $out[$state === ControllerLink::STATE_SILENT ? 'silent' : 'noData'] ??= $m;
            }
        }

        return $out;
    }

    public function test_a_healthy_machine_is_never_red_and_the_app_sends_no_hello_of_its_own(): void
    {
        $yes = fn () => true;
        $r = $this->play(90, $yes, $yes, $yes);

        $this->assertSame(['offline' => null, 'silent' => null, 'noData' => null, 'restored' => null, 'wentRed' => false, 'hellos' => 0], $r);
    }

    public function test_a_silent_vmc_raises_the_controller_alert_and_not_the_offline_alert(): void
    {
        $yes = fn () => true;
        $r = $this->play(90, fn ($m) => $m <= 10, $yes, $yes);

        $this->assertSame(40, $r['silent'], '30 minutes after the last status');
        $this->assertNull($r['noData']);
        $this->assertNull($r['offline']);
        $this->assertFalse($r['wentRed']);
        $this->assertGreaterThan(10, $r['hellos']);
    }

    public function test_a_machine_with_no_power_goes_red_and_raises_the_offline_alert_and_clears_when_back(): void
    {
        $on = fn ($m) => $m <= 10 || $m >= 70;
        $r = $this->play(80, $on, $on, $on);

        $this->assertTrue($r['wentRed']);
        $this->assertNotNull($r['offline']);
        $this->assertSame(70, $r['restored']);
        $this->assertSame(1, (int) $this->row()->is_online);
    }

    public function test_every_alert_comes_at_the_same_minute_as_with_the_old_app(): void
    {
        $yes = fn () => true;
        $no10 = fn ($m) => $m <= 10;
        $cases = [
            'vmc silent' => [$no10, $yes, $yes],
            'web down, mqtt up' => [$yes, $no10, $yes],
            'all down' => [$no10, $no10, $no10],
            'mqtt down' => [$yes, $yes, $no10],
            'every second status lost' => [fn ($m) => $m % 10 === 0, $yes, $yes],
        ];
        $clean = array_intersect_key((array) $this->row(), array_flip([
            'temp_updated_at', 'last_updated_at', 'mqtt_last_updated_at', 'is_online', 'is_mqtt_active', 'is_mqtt_offline_notified',
            'offline_notification_level', 'is_offline_notification_sent', 'controller_silent_level', 'controller_silent_alert_at',
            'offline_restart_count', 'offline_restart_count_datetime', 'parameter_json',
        ]));
        foreach ($cases as $name => [$vmc, $web, $mqtt]) {
            $got = [];
            foreach ([false, true] as $newApp) {
                Carbon::setTestNow('2026-12-24 10:00:00');
                DB::table('vends')->where('id', $this->vend->id)->update($clean);
                $r = $this->play(75, $vmc, $web, $mqtt, $newApp);
                unset($r['hellos']);
                $got[] = $r;
            }
            fwrite(STDERR, "\n".str_pad($name, 26).' old '.json_encode($got[0])."\n".str_repeat(' ', 26).' new '.json_encode($got[1]));
            foreach (['silent', 'noData', 'restored', 'wentRed'] as $key) {
                $this->assertSame($got[0][$key], $got[1][$key], $name.': '.$key);
            }
            $this->assertSame($got[0]['offline'] === null, $got[1]['offline'] === null, $name.': offline');
            $this->assertLessThanOrEqual(3, abs(($got[0]['offline'] ?? 0) - ($got[1]['offline'] ?? 0)), $name.': offline minute');
        }
    }
}
