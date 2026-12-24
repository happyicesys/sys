<?php

namespace Tests\Feature;

use App\Http\Controllers\ProductController;
use App\Jobs\PublishMqtt;
use App\Jobs\Vend\GetPurchaseConfirm;
use App\Jobs\Vend\SyncVendChannelErrorLog;
use App\Jobs\Vend\SyncVendChannels;
use App\Models\Operator;
use App\Models\PaymentGatewayLog;
use App\Models\User;
use App\Models\Vend;
use App\Models\VendChannel;
use App\Models\VendChannelError;
use App\Models\VendChannelErrorLog;
use App\Services\VendTempService;
use App\Support\OperatorScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** The 2026-12-24 system audit's fixes: who may change what, machine endpoints, per-message work, clean-up. */
class Audit20261224Test extends TestCase
{
    use RefreshDatabase;

    private Operator $operator;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        Cache::flush();
        OperatorScope::flush();
        $this->operator = Operator::withoutGlobalScopes()->create([
            'code' => 'OPA', 'name' => 'OPA', 'is_active' => true, 'bank_account_no' => 'BANK-SECRET-1', 'remarks' => 'OFFICE-ONLY-1',
        ]);
    }

    private function user(array $permissions = []): User
    {
        $role = Role::findOrCreate('r'.count($permissions).md5(implode($permissions)), 'web');
        foreach ($permissions as $p) {
            Permission::findOrCreate($p, 'web');
        }
        $role->syncPermissions($permissions);
        $user = User::factory()->create(['operator_id' => $this->operator->id]);
        $user->assignRole($role);

        return $user;
    }

    private function vend(int $code): Vend
    {
        return Vend::withoutGlobalScopes()->create(['code' => $code, 'name' => "M{$code}", 'operator_id' => $this->operator->id]);
    }

    /** @return array<string, string> route prefix => permission resource */
    private function lists(): array
    {
        return [
            'banks' => 'banks', 'card-terminals' => 'card-terminals', 'cashless-terminals' => 'cashless-terminals',
            'categories' => 'product-categories', 'category-groups' => 'product-categories', 'keys' => 'keys',
            'location-types' => 'location-types', 'modem-types' => 'modem-models', 'telcos' => 'telcos',
            'vend-configs' => 'vend-configs', 'vend-models' => 'vend-models', 'vend-prefixes' => 'vend-prefixes',
            'zones' => 'zones', 'hid-cards' => 'hid-cards', 'countries' => 'operators', 'taxes' => 'operators',
            'payment-methods' => 'operators', 'profiles' => 'operators', 'tags' => 'product-categories',
            'holidays' => 'product-categories', 'uoms' => 'product-categories', 'statuses' => 'product-categories',
            'delivery-product-mappings' => 'delivery-platform-product-mappings',
        ];
    }

    public function test_a_settings_list_can_only_be_changed_with_its_own_permission(): void
    {
        $nobody = $this->user();

        foreach ($this->lists() as $prefix => $resource) {
            foreach (['create' => 'post', 'update' => 'post', 'delete' => 'delete'] as $action => $method) {
                $route = collect(app('router')->getRoutes())->first(function ($r) use ($prefix, $action, $method) {
                    $last = last(explode('/', $r->uri()));

                    return str_starts_with($r->uri(), $prefix.'/') && in_array(strtoupper($method), $r->methods(), true)
                        && ($action === 'delete' ? substr_count($r->uri(), '/') === 1 : ($action === 'create' ? in_array($last, ['create', 'store'], true) : $last === 'update'));
                });
                if (! $route) {
                    continue;
                }
                $path = '/'.preg_replace('/\{[^}]+\}/', '999999', $route->uri());
                $this->actingAs($nobody)->{$method}($path)->assertForbidden();

                $allowed = $this->user(["{$action} {$resource}", "read {$resource}"]);
                $status = $this->actingAs($allowed)->{$method}($path)->getStatusCode();
                $this->assertNotSame(403, $status, "{$path} must stay open to '{$action} {$resource}'");
            }
        }
    }

    public function test_a_technician_keeps_editing_modem_units_with_the_read_permission(): void
    {
        $this->actingAs($this->user())->post('/modem-units/999999/update')->assertForbidden();
        $this->assertNotSame(403, $this->actingAs($this->user(['read modem-imei']))->post('/modem-units/999999/update')->getStatusCode());
    }

    public function test_opening_a_chiller_door_needs_the_operations_permission(): void
    {
        Bus::fake();
        \Illuminate\Support\Facades\Http::fake();
        $vend = $this->vend(6001);
        $vend->forceFill(['machine_type' => Vend::MACHINE_TYPE_SMART_CHILLER, 'citybox_equipment_id' => 'EQ1'])->save();
        foreach (['open-door', 'pull'] as $action) {
            $this->actingAs($this->user())->post("/vends/{$vend->id}/citybox-{$action}")->assertForbidden();
            $this->assertNotSame(403, $this->actingAs($this->user(['update operations']))->post("/vends/{$vend->id}/citybox-{$action}")->getStatusCode());
        }
        $this->actingAs($this->user())->post('/ops-jobs/tasks/1/update')->assertForbidden();
    }

    public function test_reading_products_no_longer_lets_you_change_them(): void
    {
        $reader = $this->user(['read products']);
        foreach ([['post', '/products/store'], ['post', '/products/1/update'], ['post', '/products/1/children'],
            ['delete', '/products/1'], ['delete', '/products/unit-costs/1'], ['delete', '/products/selling-prices/1']] as [$method, $path]) {
            $this->actingAs($reader)->{$method}($path)->assertForbidden();
        }
        $this->assertNotSame(403, $this->actingAs($this->user(['read products', 'update products']))->post('/products/999999/update')->getStatusCode());

        foreach (app(ProductController::class)->getMiddleware() as $m) {
            foreach ($m['options']['only'] ?? [] as $name) {
                $this->assertTrue(method_exists(ProductController::class, $name), "ProductController::{$name} is gone: its permission check guards nothing");
            }
        }
    }

    public function test_page_data_carries_no_operator_bank_details(): void
    {
        $response = $this->actingAs($this->user())->get('/self')->assertOk();
        $this->assertStringNotContainsString('BANK-SECRET-1', $response->getContent());

        $shared = json_encode($response->viewData('page')['props']['auth']);
        $this->assertStringNotContainsString('OFFICE-ONLY-1', $shared);
        $this->assertStringContainsString('OPA', $shared);
    }

    public function test_the_built_in_free_code_is_gone_and_the_dcvend_list_is_closed(): void
    {
        $this->vend(6002);
        $this->postJson('/api/vouchers/search', ['code' => 'freecornetto', 'vend_code' => 6002])->assertJsonMissingPath('voucher');

        $this->getJson('/api/vouchers/dcvend')->assertForbidden();
        config(['services.dcvend.server_ips' => ['127.0.0.1']]);
        $this->getJson('/api/vouchers/dcvend')->assertOk();
    }

    public function test_code_guessing_is_slowed_per_machine(): void
    {
        $this->vend(6003);
        $this->vend(6004);
        for ($i = 0; $i < 30; $i++) {
            $this->postJson('/api/vouchers/search', ['code' => "x{$i}", 'vend_code' => 6003]);
        }
        $this->postJson('/api/vouchers/search', ['code' => 'x', 'vend_code' => 6003])->assertStatus(429);
        $this->assertNotSame(429, $this->postJson('/api/vouchers/search', ['code' => 'x', 'vend_code' => 6004])->getStatusCode());
    }

    public function test_a_board_can_send_its_log_zip_but_not_a_web_page(): void
    {
        Storage::fake();
        $this->vend(6005);
        $zip = tempnam(sys_get_temp_dir(), 'log');
        $z = new \ZipArchive;
        $z->open($zip, \ZipArchive::OVERWRITE);
        $z->addFromString('a.log', 'hello');
        $z->close();

        $this->post('/api/v1/vends/6005/upload-log', ['file' => new UploadedFile($zip, 'logzip.zip', 'application/zip', null, true)])->assertOk();
        $page = tempnam(sys_get_temp_dir(), 'log');
        file_put_contents($page, '<!DOCTYPE html><html><body><script>1</script></body></html>');
        $this->post('/api/v1/vends/6005/upload-log', ['file' => new UploadedFile($page, 'logzip.zip', 'application/zip', null, true)], ['Accept' => 'application/json'])->assertStatus(422);
        $this->assertSame(1, DB::table('attachments')->count());
    }

    public function test_only_the_machine_that_got_the_order_can_confirm_it(): void
    {
        Bus::fake([PublishMqtt::class]);
        [$mine, $other] = [$this->vend(6006), $this->vend(6007)];
        $log = PaymentGatewayLog::create([
            'order_id' => 'ORD-1', 'status' => PaymentGatewayLog::STATUS_APPROVE, 'vend_id' => $mine->id, 'vend_code' => '6006',
            'amount' => 2, 'operator_payment_gateway_id' => 1, 'payment_gateway_id' => 1, 'is_dispensed' => false, 'created_at' => now(),
        ]);

        (new GetPurchaseConfirm('ORD-1', $other))->handle();
        $this->assertFalse((bool) $log->fresh()->is_dispensed);
        Bus::assertNotDispatched(PublishMqtt::class);

        (new GetPurchaseConfirm('ORD-1', $mine))->handle();
        $this->assertTrue((bool) $log->fresh()->is_dispensed);
        Bus::assertDispatched(PublishMqtt::class);
    }

    public function test_machine_messages_open_no_session(): void
    {
        $response = $this->post('/SetPara2', []);
        $this->assertSame([], $response->headers->getCookies());
        $route = app('router')->getRoutes()->match(\Illuminate\Http\Request::create('/SetPara2', 'POST'));
        $this->assertNotContains(\Illuminate\Session\Middleware\StartSession::class, app('router')->gatherRouteMiddleware($route));
    }

    public function test_a_fine_slot_starts_no_error_job_but_a_fault_and_a_recovery_do(): void
    {
        foreach ([0, 3] as $code) {
            VendChannelError::query()->firstOrCreate(['code' => $code], ['desc' => "E{$code}"]);
        }
        $vend = $this->vend(6008);
        $slot = fn ($c, $e) => ['channel_code' => $c, 'amount' => 200, 'capacity' => 10, 'qty' => 5, 'error_code' => $e];
        $recovering = VendChannel::create(['vend_id' => $vend->id, 'code' => 12, 'amount' => 200, 'capacity' => 10, 'qty' => 5, 'is_active' => true]);
        VendChannelErrorLog::create(['vend_channel_id' => $recovering->id, 'vend_channel_error_id' => VendChannelError::where('code', 3)->value('id'), 'is_error_cleared' => false]);

        Bus::fake([SyncVendChannelErrorLog::class]);
        $sent = [];
        app()->call([new SyncVendChannels(['channels' => [$slot(11, 0), $slot(12, 0), $slot(13, 3)]], $vend), 'handle']);
        Bus::assertDispatched(SyncVendChannelErrorLog::class, function ($job) use (&$sent) {
            $sent[] = $job->uniqueId();

            return true;
        });
        sort($sent);
        $this->assertSame(["{$vend->id}_12_0_null", "{$vend->id}_13_3_null"], $sent);
    }

    public function test_a_warm_machine_writes_one_alert_an_hour(): void
    {
        $vend = $this->vend(6009);
        foreach (range(1, 5) as $i) {
            (new VendTempService($vend))->runVendTempAlert(50, 40);
        }
        $this->assertSame(1, DB::table('alerts')->count());
        $this->travel(61)->minutes();
        (new VendTempService($vend))->runVendTempAlert(50, 40);
        $this->assertSame(2, DB::table('alerts')->count());
    }

    public function test_the_clean_up_keeps_paid_payments_and_recent_rows(): void
    {
        $vend = $this->vend(6010);
        $pay = function ($order, $status, $days, $approved = null) use ($vend) {
            $log = PaymentGatewayLog::create([
                'order_id' => $order, 'status' => $status, 'vend_id' => $vend->id, 'amount' => 2, 'operator_payment_gateway_id' => 1,
                'payment_gateway_id' => 1, 'request' => ['a' => 1], 'response' => ['b' => 1], 'approved_at' => $approved,
            ]);
            DB::table('payment_gateway_logs')->where('id', $log->id)->update(['created_at' => now()->subDays($days)]);

            return $log->id;
        };
        $unpaidOld = $pay('A', PaymentGatewayLog::STATUS_PENDING, 100);
        $unpaidNew = $pay('B', PaymentGatewayLog::STATUS_PENDING, 10);
        $paidOld = $pay('C', PaymentGatewayLog::STATUS_APPROVE, 100, now()->subDays(100));
        foreach ([40, 5] as $d) {
            DB::table('alerts')->insert(['vend_id' => $vend->id, 'type' => 't', 'severity' => 'w', 'description' => 'x', 'created_at' => now()->subDays($d)]);
            DB::table('delivery_platform_auth_probes')->insert(['route' => 'r', 'method' => 'POST', 'created_at' => now()->subDays($d)]);
        }
        $station = DB::table('weather_stations')->insertGetId(['provider' => 'p', 'code' => 'S1', 'name' => 'S1', 'unit' => 'mm']);
        foreach ([90, 80, 5] as $d) {
            DB::table('weather_readings')->insert(['weather_station_id' => $station, 'provider' => 'p', 'observed_at' => now()->subDays($d)->setTime(12, 0), 'value' => 1, 'reading_type' => 'x', 'unit' => 'mm']);
        }
        DB::table('fact_rainfall_hourly')->insert(['date' => now()->subDays(90)->toDateString(), 'hour' => 12, 'weather_station_id' => $station, 'rainfall_mm' => 1, 'reading_count' => 1]);

        $this->artisan('storage:prune-old-records')->assertSuccessful();
        $this->assertSame(2, DB::table('alerts')->count(), 'without --apply nothing changes');

        $this->artisan('storage:prune-old-records --apply')->assertSuccessful();
        $this->assertSame(1, DB::table('alerts')->count());
        $this->assertSame(1, DB::table('delivery_platform_auth_probes')->count());
        $this->assertSame(2, DB::table('weather_readings')->count(), 'day 80 has no hourly figures, so it stays');
        $this->assertNull(DB::table('payment_gateway_logs')->find($unpaidOld)->response);
        $this->assertNotNull(DB::table('payment_gateway_logs')->find($unpaidNew)->response);
        $this->assertNotNull(DB::table('payment_gateway_logs')->find($paidOld)->response);
        $this->assertSame(3, DB::table('payment_gateway_logs')->count());
    }

    public function test_a_running_job_is_never_handed_out_twice(): void
    {
        $this->assertGreaterThan(1800, config('queue.connections.redis.retry_after'));
        $this->assertGreaterThan(config('horizon.defaults.supervisor-high.timeout'), config('queue.connections.redis-high.retry_after'));
    }
}
