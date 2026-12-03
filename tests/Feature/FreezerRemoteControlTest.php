<?php

namespace Tests\Feature;

use App\Jobs\PublishMqtt;
use App\Models\FreezerControlCommand;
use App\Models\User;
use App\Models\Vend;
use App\Services\Freezer\FreezerControlService;
use App\Services\VendDataService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Setting/Edit remote cabinet controls for smart freezers: the FREEZERCTL frame mark1 sends, the
 * permissions around it, and the FREEZERCTLACK the device sends back.
 */
class FreezerRemoteControlTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->user = User::factory()->create(['name' => 'Tech One', 'operator_id' => 1]);
        foreach (['read machine-settings', 'update machine-settings'] as $p) {
            $this->user->givePermissionTo(Permission::findOrCreate($p, 'web'));
        }
        $this->actingAs($this->user);
    }

    private function freezer(array $attrs = []): Vend
    {
        $attrs = array_merge([
            'code' => 50001, 'machine_type' => Vend::MACHINE_TYPE_SMART_FREEZER,
            'is_active' => 1, 'operator_id' => 1, 'vend_model_id' => 1,
            'apk_version_code' => 13, 'private_key' => 'TESTKEY000000001',
        ], $attrs);
        $vend = new Vend;
        $vend->forceFill($attrs)->save(); // apk_version_code / private_key are device-written, not fillable

        return $vend->refresh();
    }

    /** @return array{0:string,1:array} topic and decoded JSON of the one published frame */
    private function publishedFrame(): array
    {
        $frame = null;
        Queue::assertPushed(PublishMqtt::class, function (PublishMqtt $job) use (&$frame) {
            $frame = (fn () => [$this->topic, $this->message])->call($job);

            return true;
        });
        [$topic, $wire] = $frame;
        [$fid, $len, $b64, $md5] = explode(',', $wire);
        $this->assertSame(strlen($b64), (int) $len);
        $this->assertSame(md5($fid.','.$len.','.$b64.'TESTKEY000000001'), $md5, 'frame must be signed with the vend key');

        return [$topic, json_decode(base64_decode($b64), true)];
    }

    private function ack(Vend $vend, array $payload): void
    {
        $service = new VendDataService;
        $message = 'f=6&t=5&m='.$vend->code.'&g=20&p='.base64_encode(json_encode(['Type' => 'FREEZERCTLACK'] + $payload));
        $std = $service->standardizedVendData($message, 'mqtt');
        $service->processVendData($std, $service->decodeVendData($std), '127.0.0.1', 'mqtt');
        // Queue is faked: run the dispatched ack job for real.
        Queue::assertPushed(\App\Jobs\Vend\SyncFreezerControlAck::class, function ($job) {
            $job->handle(app(FreezerControlService::class));

            return true;
        });
    }

    public function test_setpoint_sends_a_signed_frame_and_records_a_pending_command(): void
    {
        Carbon::setTestNow('2026-09-15 10:00:00');
        $vend = $this->freezer();

        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'setpoint', 'args' => ['celsius' => -20]])
            ->assertStatus(202)->assertJsonPath('status', 'pending');

        [$topic, $body] = $this->publishedFrame();
        $this->assertSame('CM50001', $topic);
        $this->assertSame('FREEZERCTL', $body['Type']);
        $this->assertSame('setpoint', $body['op']);
        $this->assertSame(['celsius' => -20], $body['args']);
        $this->assertSame(Carbon::now()->timestamp + FreezerControlService::TTL_SECONDS, $body['expiresAt']);

        $row = FreezerControlCommand::sole();
        $this->assertSame($body['cmdId'], $row->cmd_id);
        $this->assertSame('Tech One', $row->requested_by_name);
    }

    public function test_out_of_range_or_malformed_args_are_rejected_before_sending(): void
    {
        $vend = $this->freezer();
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'setpoint', 'args' => ['celsius' => 2]])->assertStatus(422);
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'setpoint', 'args' => ['celsius' => -18.5]])->assertStatus(422);
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'fan', 'args' => ['on' => 'yes']])->assertStatus(422);
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'selfdestruct'])->assertStatus(422);
        Queue::assertNotPushed(PublishMqtt::class);
        $this->assertSame(0, FreezerControlCommand::count());
    }

    public function test_the_setpoint_goes_up_to_zero_and_no_higher(): void
    {
        $vend = $this->freezer(['apk_version_code' => 39]);
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'setpoint', 'args' => ['celsius' => 1]])->assertStatus(422);
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'setpoint', 'args' => ['celsius' => -31]])->assertStatus(422);
        // One accepted send per test: the controls page rate-limits a machine's commands.
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'setpoint', 'args' => ['celsius' => 0]])->assertStatus(202);
        $this->assertSame(['celsius' => 0], FreezerControlCommand::sole()->args);
        $this->assertSame(0, FreezerControlService::SETPOINT_MAX);
        $this->getJson("/vends/{$vend->id}/freezer-controls")->assertJsonPath('setpoint.max', 0);
    }

    public function test_a_setpoint_above_minus_five_needs_freezer_app_39(): void
    {
        // App 38 refuses anything above -5 °C itself ("invalid", 50002 on 2026-10-24): say so here instead.
        $vend = $this->freezer(['apk_version_code' => 38]);
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'setpoint', 'args' => ['celsius' => -2]])
            ->assertStatus(422)->assertJsonPath('message', "This machine's app is too old for this control (needs versionCode 39).");
        $this->getJson("/vends/{$vend->id}/freezer-controls")->assertJsonPath('setpoint.max', -5)->assertJsonPath('supported_timed_off', false);
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'setpoint', 'args' => ['celsius' => -5]])->assertStatus(202);
    }

    public function test_a_timed_compressor_off_is_sent_with_its_minutes(): void
    {
        $vend = $this->freezer(['apk_version_code' => 40]);
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'compressor', 'args' => ['on' => false, 'minutes' => 45]])->assertStatus(422);
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'compressor', 'args' => ['on' => false, 'minutes' => 780]])->assertStatus(422);
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'compressor', 'args' => ['on' => true, 'minutes' => 60]])->assertStatus(422);
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'compressor', 'args' => ['on' => false, 'minutes' => 30]])->assertStatus(202);

        $this->assertSame(['on' => false, 'minutes' => 30], FreezerControlCommand::sole()->args);
        $this->getJson("/vends/{$vend->id}/freezer-controls")
            ->assertJsonPath('supported_timed_off', true)
            ->assertJsonPath('compressor_off_minutes.0', 30)
            ->assertJsonPath('compressor_off_minutes.12', 720);
    }

    public function test_a_timed_compressor_off_needs_freezer_app_40_but_a_plain_off_does_not(): void
    {
        // 39 is published and takes a setpoint up to 0 °C, but not the timed Off.
        $old = $this->freezer(['apk_version_code' => 39]);
        $this->getJson("/vends/{$old->id}/freezer-controls")->assertJsonPath('setpoint.max', 0)->assertJsonPath('supported_timed_off', false);
        $this->postJson("/vends/{$old->id}/freezer-controls", ['op' => 'compressor', 'args' => ['on' => false, 'minutes' => 120]])
            ->assertStatus(422)->assertJsonPath('message', "This machine's app is too old for this control (needs versionCode 40).");
        $this->postJson("/vends/{$old->id}/freezer-controls", ['op' => 'compressor', 'args' => ['on' => false]])->assertStatus(202);
        $this->assertSame(['on' => false], FreezerControlCommand::sole()->args);
    }

    public function test_door_commands_need_the_door_permission(): void
    {
        $vend = $this->freezer();
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'unlock'])->assertStatus(403);
        Queue::assertNotPushed(PublishMqtt::class);

        $this->user->givePermissionTo(Permission::findOrCreate('update freezer-remote-door', 'web'));
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'unlock'])->assertStatus(202);
    }

    public function test_one_pending_command_at_a_time(): void
    {
        $vend = $this->freezer();
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'status'])->assertStatus(202);
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'light', 'args' => ['on' => true]])->assertStatus(429);
    }

    public function test_non_freezer_and_old_apk_are_refused(): void
    {
        $vm = $this->freezer(['code' => 2031, 'machine_type' => 'vending_machine']);
        $this->postJson("/vends/{$vm->id}/freezer-controls", ['op' => 'status'])->assertStatus(404);

        // 12 is refused, not just 9: the build published under 12 is the audit-fix batch, which has
        // no FREEZERCTL handler at all, so a command to it would sit pending until it timed out.
        $old = $this->freezer(['code' => 50003, 'apk_version_code' => 12]);
        $this->postJson("/vends/{$old->id}/freezer-controls", ['op' => 'status'])->assertStatus(422);
    }

    public function test_compressor_control_mode_is_sent_as_its_own_op(): void
    {
        // Before v20 the app maps comprmode to the SDK's setComprMode — cool (0) / HEAT (1) in Zijia's
        // guide — so an older app is never sent it.
        $old = $this->freezer(['code' => 50007, 'apk_version_code' => 19]);
        $this->postJson("/vends/{$old->id}/freezer-controls", ['op' => 'comprmode', 'args' => ['on' => true]])
            ->assertStatus(422)->assertJsonFragment(['message' => "This machine's app is too old for this control (needs versionCode 20)."]);
        $this->assertSame(0, FreezerControlCommand::count());

        $vend = $this->freezer(['apk_version_code' => 20]);
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'comprmode', 'args' => ['on' => true]])
            ->assertStatus(202);
        $row = FreezerControlCommand::sole();
        $this->assertSame('comprmode', $row->op);
        $this->assertSame(['on' => true], $row->args);

        // Same shape as every other on/off control: anything that is not a boolean is refused.
        // A second machine, because the one above still has a command in flight (one at a time).
        $other = $this->freezer(['code' => 50004, 'apk_version_code' => 20]);
        $this->postJson("/vends/{$other->id}/freezer-controls", ['op' => 'comprmode', 'args' => ['on' => 'remote']])
            ->assertStatus(422);
    }

    public function test_fan_control_mode_needs_app_20_and_takes_an_on_off(): void
    {
        // An app before v20 does not know the op: never send it, say why.
        $old = $this->freezer(['apk_version_code' => 19]);
        $this->postJson("/vends/{$old->id}/freezer-controls", ['op' => 'fanmode', 'args' => ['on' => true]])
            ->assertStatus(422)->assertJsonFragment(['message' => "This machine's app is too old for this control (needs versionCode 20)."]);
        $this->assertSame(0, FreezerControlCommand::count());
        $this->assertFalse($this->getJson("/vends/{$old->id}/freezer-controls")->json('supported_thermostat_modes'));

        $vend = $this->freezer(['code' => 50005, 'apk_version_code' => 20]);
        $this->assertTrue($this->getJson("/vends/{$vend->id}/freezer-controls")->json('supported_thermostat_modes'));
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'fanmode', 'args' => ['on' => true]])
            ->assertStatus(202);
        $row = FreezerControlCommand::sole();
        $this->assertSame('fanmode', $row->op);
        $this->assertSame(['on' => true], $row->args);

        // Same on/off shape as comprmode.
        $other = $this->freezer(['code' => 50006, 'apk_version_code' => 20]);
        $this->postJson("/vends/{$other->id}/freezer-controls", ['op' => 'fanmode', 'args' => ['on' => 'remote']])
            ->assertStatus(422);
    }

    public function test_demist_fan_mode_needs_app_49_and_takes_always_or_cycle5(): void
    {
        // App 48 does not know the op: never send it, say why.
        $old = $this->freezer(['code' => 50048, 'apk_version_code' => 48]);
        $this->postJson("/vends/{$old->id}/freezer-controls", ['op' => 'demistmode', 'args' => ['mode' => 'cycle5']])
            ->assertStatus(422)->assertJsonFragment(['message' => "This machine's app is too old for this control (needs versionCode 49)."]);
        $this->assertSame(0, FreezerControlCommand::count());
        $this->assertFalse($this->getJson("/vends/{$old->id}/freezer-controls")->json('supported_demist_mode'));

        $vend = $this->freezer(['code' => 50049, 'apk_version_code' => 49]);
        $this->assertTrue($this->getJson("/vends/{$vend->id}/freezer-controls")->json('supported_demist_mode'));
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'demistmode', 'args' => ['mode' => 'cycle5']])
            ->assertStatus(202);
        $row = FreezerControlCommand::sole();
        $this->assertSame('demistmode', $row->op);
        $this->assertSame(['mode' => 'cycle5'], $row->args);

        // Only the two modes the app has; there is no "off" mode.
        $other = $this->freezer(['code' => 50050, 'apk_version_code' => 49]);
        $this->postJson("/vends/{$other->id}/freezer-controls", ['op' => 'demistmode', 'args' => ['mode' => 'off']])
            ->assertStatus(422);
    }

    public function test_event_costume_needs_app_59_and_takes_on_true_or_false(): void
    {
        // App 58 does not know the op: never send it, say why.
        $old = $this->freezer(['code' => 50058, 'apk_version_code' => 58]);
        $this->postJson("/vends/{$old->id}/freezer-controls", ['op' => 'costume', 'args' => ['on' => true]])
            ->assertStatus(422)->assertJsonFragment(['message' => "This machine's app is too old for this control (needs versionCode 59)."]);
        $this->assertSame(0, FreezerControlCommand::count());
        $this->assertFalse($this->getJson("/vends/{$old->id}/freezer-controls")->json('supported_event_costume'));

        $vend = $this->freezer(['code' => 50059, 'apk_version_code' => 59]);
        $this->assertTrue($this->getJson("/vends/{$vend->id}/freezer-controls")->json('supported_event_costume'));
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'costume', 'args' => ['on' => true]])
            ->assertStatus(202);
        $row = FreezerControlCommand::sole();
        $this->assertSame('costume', $row->op);
        $this->assertSame(['on' => true], $row->args);
        [, $body] = $this->publishedFrame();
        $this->assertSame('costume', $body['op']);
        $this->assertSame(['on' => true], $body['args']);

        // A real boolean only: "1", 1, "on" or nothing are refused before anything is sent.
        $other = $this->freezer(['code' => 50060, 'apk_version_code' => 59]);
        foreach ([['on' => 'true'], ['on' => 1], ['on' => 'on'], []] as $args) {
            $this->postJson("/vends/{$other->id}/freezer-controls", ['op' => 'costume', 'args' => $args])
                ->assertStatus(422)->assertJsonValidationErrors(['args.on']);
        }
        $this->assertSame(1, FreezerControlCommand::count());
    }

    public function test_the_zijia_ai_switch_needs_app_64_and_an_admin(): void
    {
        // Brian, 2026-11-29: per machine, off = our own HappyIce AI decides the charge (OwnAiJudge reads `zijiaAi`).
        $old = $this->freezer(['code' => 50063, 'apk_version_code' => 63]);
        $this->assertFalse($this->getJson("/vends/{$old->id}/freezer-controls")->json('supported_provider_ai'));
        $this->user->givePermissionTo(Permission::findOrCreate(\App\Http\Controllers\FreezerControlController::DOOR_PERMISSION, 'web'));
        $this->postJson("/vends/{$old->id}/freezer-controls", ['op' => 'providerai', 'args' => ['on' => false]])
            ->assertStatus(422)->assertJsonFragment(['message' => "This machine's app is too old for this control (needs versionCode 64)."]);

        $vend = $this->freezer(['code' => 50064, 'apk_version_code' => 64]);
        $this->assertTrue($this->getJson("/vends/{$vend->id}/freezer-controls")->json('supported_provider_ai'));
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'providerai', 'args' => ['on' => false]])->assertStatus(202);
        [, $body] = $this->publishedFrame();
        $this->assertSame('zijiaai', $body['op']);
        $this->assertSame(['on' => false], $body['args']);
        $other = $this->freezer(['code' => 50065, 'apk_version_code' => 64]);
        $this->postJson("/vends/{$other->id}/freezer-controls", ['op' => 'providerai', 'args' => ['on' => 'off']])
            ->assertStatus(422)->assertJsonValidationErrors(['args.on']);

        // Who decides a customer's charge is for admins only, like opening the door remotely.
        $staff = User::factory()->create(['operator_id' => 1]);
        foreach (['read machine-settings', 'update machine-settings'] as $p) {
            $staff->givePermissionTo(Permission::findOrCreate($p, 'web'));
        }
        $this->actingAs($staff);
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'providerai', 'args' => ['on' => true]])->assertStatus(403);
        $this->assertSame(1, FreezerControlCommand::count());
    }

    public function test_event_costume_is_refused_on_another_operators_machine(): void
    {
        $vend = $this->freezer(['code' => 50059, 'apk_version_code' => 59, 'operator_id' => 1]);
        $outsider = User::factory()->create(['operator_id' => 2]);
        foreach (['read machine-settings', 'update machine-settings'] as $p) {
            $outsider->givePermissionTo(Permission::findOrCreate($p, 'web'));
        }
        $this->actingAs($outsider);

        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'costume', 'args' => ['on' => true]])
            ->assertStatus(404);
        $this->assertSame(0, FreezerControlCommand::count());
        Queue::assertNotPushed(PublishMqtt::class);
    }

    public function test_delta_needs_app_22_and_a_whole_number_from_1_to_25(): void
    {
        // App 21 does not know the op: never send it, say why.
        $old = $this->freezer(['code' => 50021, 'apk_version_code' => 21]);
        $this->postJson("/vends/{$old->id}/freezer-controls", ['op' => 'delta', 'args' => ['celsius' => 5]])
            ->assertStatus(422)->assertJsonFragment(['message' => "This machine's app is too old for this control (needs versionCode 22)."]);
        $this->assertSame(0, FreezerControlCommand::count());
        $this->assertFalse($this->getJson("/vends/{$old->id}/freezer-controls")->json('supported_delta'));
        // App 21 still shows Cabinet fan + Fan control; from 22 the app runs it as the lid demister.
        $this->assertFalse($this->getJson("/vends/{$old->id}/freezer-controls")->json('supported_demist_fan'));

        // The AG-325's own C0 range; anything else is refused before it is sent.
        foreach ([0, 26, -3, 2.5, '5', null] as $i => $bad) {
            $vend = $this->freezer(['code' => 50030 + $i, 'apk_version_code' => 22]);
            $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'delta', 'args' => ['celsius' => $bad]])
                ->assertStatus(422);
        }
        $this->assertSame(0, FreezerControlCommand::count());

        $vend = $this->freezer(['code' => 50022, 'apk_version_code' => 22]);
        $this->assertTrue($this->getJson("/vends/{$vend->id}/freezer-controls")->json('supported_delta'));
        $this->assertTrue($this->getJson("/vends/{$vend->id}/freezer-controls")->json('supported_demist_fan'));
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'delta', 'args' => ['celsius' => 5]])
            ->assertStatus(202);
        $row = FreezerControlCommand::sole();
        $this->assertSame('delta', $row->op);
        $this->assertSame(['celsius' => 5], $row->args);
        $this->assertSame(22, FreezerControlService::minApkVersionFor('delta'));
    }

    public function test_the_last_accepted_delta_is_offered_when_the_machine_cannot_read_it_back(): void
    {
        $vend = $this->freezer(['code' => 50023, 'apk_version_code' => 22]);
        $payload = $this->getJson("/vends/{$vend->id}/freezer-controls")->json('delta');
        $this->assertSame(['min' => 1, 'max' => 25, 'last' => null], $payload);

        FreezerControlCommand::create([
            'vend_id' => $vend->id, 'cmd_id' => '01TESTDELTA000000000000001', 'op' => 'delta',
            'args' => ['celsius' => 4], 'status' => 'ok', 'requested_by_name' => 'Brian', 'responded_at' => now(),
        ]);
        FreezerControlCommand::create([
            'vend_id' => $vend->id, 'cmd_id' => '01TESTDELTA000000000000002', 'op' => 'delta',
            'args' => ['celsius' => 9], 'status' => 'refused', 'requested_by_name' => 'Brian', 'responded_at' => now(),
        ]);
        $last = $this->getJson("/vends/{$vend->id}/freezer-controls")->json('delta.last');
        // Only an accepted write counts: the refused 9 left the controller on 4.
        $this->assertSame(4, $last['celsius']);
        $this->assertSame('Brian', $last['by']);
    }

    public function test_both_controller_modes_need_app_20(): void
    {
        // Both write the AG-325's own registers through SDK 1.1.0; nothing older may be sent either.
        $this->assertSame(20, FreezerControlService::minApkVersionFor('comprmode'));
        $this->assertSame(13, FreezerControlService::minApkVersionFor('compressor'));
        $this->assertSame(14, FreezerControlService::minApkVersionFor('photo'));
        $this->assertSame(20, FreezerControlService::minApkVersionFor('fanmode'));
    }

    public function test_ack_keeps_the_controller_mode_flags_in_the_status_snapshot(): void
    {
        $vend = $this->freezer();
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'fan', 'args' => ['on' => true]]);
        $row = FreezerControlCommand::sole();

        $this->ack($vend, [
            'cmdId' => $row->cmd_id, 'op' => 'fan', 'result' => 'ok',
            'msg' => 'ok — the controller still owns the fan (风机控制=0, door switch), so it ignores on/off until the mode is remote',
            'status' => ['thermostat' => ['available' => true, 'compressorRemoteMode' => false, 'fanRemoteMode' => false]],
        ]);

        $status = json_decode(DB::table('vends')->where('id', $vend->id)->value('freezer_control_status_json'), true);
        $this->assertFalse($status['thermostat']['compressorRemoteMode']);
        $this->assertFalse($status['thermostat']['fanRemoteMode']);
        $this->assertStringContainsString('风机控制=0', $row->fresh()->response_msg);
    }

    public function test_ack_completes_the_command_and_stores_the_status_snapshot(): void
    {
        $vend = $this->freezer();
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'compressor', 'args' => ['on' => true]]);
        $row = FreezerControlCommand::sole();

        $this->ack($vend, [
            'cmdId' => $row->cmd_id, 'op' => 'compressor', 'result' => 'ok', 'msg' => '已发送压缩机状态指令',
            'status' => ['thermostat' => ['available' => true, 'celsius' => -19.6, 'compressorOn' => true]],
        ]);

        $row->refresh();
        $this->assertSame('ok', $row->status);
        $this->assertSame('已发送压缩机状态指令', $row->response_msg);
        $this->assertNotNull($row->responded_at);

        $json = $this->getJson("/vends/{$vend->id}/freezer-controls")->assertOk();
        $json->assertJsonPath('status.thermostat.celsius', -19.6)
            ->assertJsonPath('commands.0.status', 'ok')
            ->assertJsonPath('commands.0.requested_by', 'Tech One')
            ->assertJsonPath('pending', false);
    }

    public function test_a_replayed_duplicate_answer_does_not_overwrite_the_verdict(): void
    {
        $vend = $this->freezer();
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'light', 'args' => ['on' => true]]);
        $row = FreezerControlCommand::sole();
        app(FreezerControlService::class)->recordAck($vend, ['cmdId' => $row->cmd_id, 'result' => 'ok']);
        app(FreezerControlService::class)->recordAck($vend, ['cmdId' => $row->cmd_id, 'result' => 'duplicate']);
        $this->assertSame('ok', $row->refresh()->status);
    }

    public function test_another_vends_cmd_id_is_ignored(): void
    {
        $a = $this->freezer();
        $b = $this->freezer(['code' => 50002]);
        $this->postJson("/vends/{$a->id}/freezer-controls", ['op' => 'status']);
        $row = FreezerControlCommand::sole();
        app(FreezerControlService::class)->recordAck($b, ['cmdId' => $row->cmd_id, 'result' => 'ok', 'status' => ['x' => 1]]);
        $this->assertSame('pending', $row->refresh()->status);
        $this->assertNull(DB::table('vends')->where('id', $a->id)->value('freezer_control_status_json'));
    }

    public function test_unanswered_command_shows_as_timeout_after_expiry(): void
    {
        Carbon::setTestNow('2026-09-15 10:00:00');
        $vend = $this->freezer();
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'status']);
        Carbon::setTestNow('2026-09-15 10:02:00');
        $this->getJson("/vends/{$vend->id}/freezer-controls")
            ->assertJsonPath('commands.0.status', 'timeout')
            ->assertJsonPath('pending', false);
        // and a new command is allowed again
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'status'])->assertStatus(202);
    }

    public function test_ack_log_excerpt_is_stored_and_shown(): void
    {
        $vend = $this->freezer();
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'fan', 'args' => ['on' => true]]);
        $row = FreezerControlCommand::sole();
        $line = '09-15 10:00:01.000 I/BoxCommandDispatcher( 1): dispatch ok action=openFan';
        $this->ack($vend, ['cmdId' => $row->cmd_id, 'op' => 'fan', 'result' => 'ok', 'log' => $line, 'logScope' => 'system']);
        // The list carries a flag only; the text is fetched when a row is expanded.
        $this->getJson("/vends/{$vend->id}/freezer-controls")
            ->assertJsonPath('commands.0.log_scope', 'system')
            ->assertJsonPath('commands.0.has_log', true)
            ->assertDontSee('dispatch ok action=openFan');
        $this->getJson("/vends/{$vend->id}/freezer-controls/{$row->id}/excerpt")->assertJsonPath('log', $line);
        // Acks are not mirrored into vend_data.
        Queue::assertNotPushed(\App\Jobs\Vend\CreateVendData::class);
    }

    public function test_kiosk_panel_controls_are_filed_in_the_same_log(): void
    {
        $vend = $this->freezer();
        $this->ack($vend, ['cmdId' => 'panel-abc123', 'source' => 'panel', 'op' => 'set temperature -20°C', 'result' => 'refused', 'msg' => '不支持', 'log' => 'x', 'logScope' => 'app']);
        $row = FreezerControlCommand::sole();
        $this->assertSame('panel', $row->source);
        $this->assertSame('refused', $row->status);
        $this->assertSame('Kiosk panel', $row->requested_by_name);
        // a replay of the same panel cmdId does not create a second row
        $this->ack($vend, ['cmdId' => 'panel-abc123', 'source' => 'panel', 'op' => 'set temperature -20°C', 'result' => 'ok']);
        $this->assertSame(1, FreezerControlCommand::count());
        $this->assertSame('refused', $row->refresh()->status);
    }

    public function test_machine_events_are_filed_as_timeline_rows(): void
    {
        $vend = $this->freezer();
        $this->ack($vend, ['cmdId' => 'event-b00t', 'source' => 'event', 'op' => 'boot', 'result' => 'ok', 'msg' => 'boot reason reboot,adb', 'log' => 'x', 'logScope' => 'system']);
        $this->ack($vend, ['cmdId' => 'event-err1', 'source' => 'event', 'op' => 'error:Maintenance', 'result' => 'ok', 'msg' => 'SERVICE-MODE light on REFUSED']);
        // a spoofed source without the matching cmdId prefix is not filed
        $this->ack($vend, ['cmdId' => 'random1', 'source' => 'event', 'op' => 'boot', 'result' => 'ok']);
        $this->assertSame(2, FreezerControlCommand::count());
        $this->getJson("/vends/{$vend->id}/freezer-controls")
            ->assertJsonPath('commands.0.source', 'event')
            ->assertJsonPath('commands.0.requested_by', 'Machine')
            ->assertJsonPath('commands.1.op', 'boot');
    }

    public function test_logs_command_upload_and_view(): void
    {
        \Illuminate\Support\Facades\Storage::fake();
        $vend = $this->freezer();
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'logs', 'args' => ['lines' => 500, 'minutes' => 99999, 'grep' => ' Ag325 ']])->assertStatus(202);
        $row = FreezerControlCommand::sole();
        [, $body] = $this->publishedFrame();
        $this->assertSame(['lines' => 500, 'minutes' => 2880, 'grep' => 'Ag325'], $body['args']);

        $text = "09-15 10:00:00.000 I/A( 1): one\n09-15 10:00:01.000 I/B( 1): two\n";
        $file = \Illuminate\Http\UploadedFile::fake()->createWithContent('logcat.txt.gz', gzencode($text));
        // wrong cmdId: refused
        $this->post("/api/v1/vends/{$vend->code}/logs", ['cmdId' => 'nope', 'lines' => 2, 'file' => $file])->assertStatus(403);
        $this->post("/api/v1/vends/{$vend->code}/logs", ['cmdId' => $row->cmd_id, 'lines' => 2, 'file' => $file])->assertOk();
        $this->ack($vend, ['cmdId' => $row->cmd_id, 'op' => 'logs', 'result' => 'ok', 'msg' => '2 lines']);

        $json = $this->getJson("/vends/{$vend->id}/freezer-controls")->assertJsonPath('commands.0.log_file.lines', 2);
        $url = $json->json('commands.0.log_file.url');
        $this->get($url)->assertOk()->assertSee('I/B( 1): two');
        $this->get($url.'?q=i/a(')->assertOk()->assertSee('one')->assertDontSee('two');
        $this->get($url.'?download=1')->assertHeader('Content-Disposition');
    }

    public function test_prune_clears_files_and_excerpts_older_than_72_hours_but_keeps_rows(): void
    {
        \Illuminate\Support\Facades\Storage::fake();
        $vend = $this->freezer();
        \Illuminate\Support\Facades\Storage::put('freezer-logs/old.gz', 'x');
        $old = FreezerControlCommand::create(['vend_id' => $vend->id, 'cmd_id' => 'old000000000000000000000001', 'op' => 'logs', 'status' => 'ok', 'log_path' => 'freezer-logs/old.gz', 'response_log' => 'old excerpt', 'response_msg' => 'kept']);
        FreezerControlCommand::where('id', $old->id)->update(['created_at' => Carbon::now()->subHours(73)]);
        $fresh = FreezerControlCommand::create(['vend_id' => $vend->id, 'cmd_id' => 'new000000000000000000000001', 'op' => 'fan', 'status' => 'ok', 'response_log' => 'fresh excerpt']);
        FreezerControlCommand::where('id', $fresh->id)->update(['created_at' => Carbon::now()->subHours(71)]);

        $this->artisan('freezer-logs:prune')->assertSuccessful();

        $old->refresh();
        $this->assertNull($old->log_path);
        $this->assertNull($old->response_log);
        $this->assertSame('kept', $old->response_msg);
        $this->assertFalse(\Illuminate\Support\Facades\Storage::exists('freezer-logs/old.gz'));
        $this->assertSame('fresh excerpt', $fresh->refresh()->response_log);
    }

    public function test_readers_without_update_permission_cannot_send(): void
    {
        $reader = User::factory()->create(['operator_id' => 1]);
        $reader->givePermissionTo(Permission::findOrCreate('read machine-settings', 'web'));
        $this->actingAs($reader);
        $vend = $this->freezer();
        $this->getJson("/vends/{$vend->id}/freezer-controls")->assertOk()->assertJsonPath('can_control', false);
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'status'])->assertStatus(403);
    }

    public function test_panel_reports_the_last_accepted_setpoint_however_old_the_timeline_is(): void
    {
        // The panel prints "Now: -20 C" beside the setpoint buttons; the AG325 has no setpoint read,
        // so it can only be the last write the machine accepted - and it must survive falling out of
        // the timeline window the page asks for.
        $vend = $this->freezer();

        $this->getJson("/vends/{$vend->id}/freezer-controls")
            ->assertOk()
            ->assertJsonPath('setpoint.last', null);

        FreezerControlCommand::create([
            'vend_id' => $vend->id, 'cmd_id' => 'c1', 'op' => 'setpoint', 'args' => ['celsius' => -25],
            'status' => 'ok', 'source' => FreezerControlCommand::SOURCE_MARK1, 'requested_by_name' => 'Tech One',
        ]);
        FreezerControlCommand::create([
            'vend_id' => $vend->id, 'cmd_id' => 'c2', 'op' => 'setpoint', 'args' => ['celsius' => -12],
            'status' => 'refused', 'source' => FreezerControlCommand::SOURCE_MARK1, 'requested_by_name' => 'Tech One',
        ]);
        foreach (range(1, 5) as $n) {
            FreezerControlCommand::create([
                'vend_id' => $vend->id, 'cmd_id' => 'f'.$n, 'op' => 'fan', 'args' => ['on' => true],
                'status' => 'ok', 'source' => FreezerControlCommand::SOURCE_MARK1, 'requested_by_name' => 'Tech One',
            ]);
        }

        // limit=1 keeps only the newest fan row in `commands` - the setpoint must still be reported.
        $this->getJson("/vends/{$vend->id}/freezer-controls?limit=1")
            ->assertOk()
            ->assertJsonCount(1, 'commands')
            // "last 1 of 7": the page says how much it is NOT showing.
            ->assertJsonPath('total', 7)
            ->assertJsonPath('setpoint.last.celsius', -25)
            ->assertJsonPath('setpoint.last.by', 'Tech One');
    }

    public function test_second_batch_ops_validate_their_arguments_and_need_app_14(): void
    {
        $vend = $this->freezer(['apk_version_code' => 14]);

        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'diag', 'args' => ['probe' => 'network']])->assertStatus(202);
        [, $frame] = $this->publishedFrame();
        $this->assertSame('diag', $frame['op']);
        $this->assertSame(['probe' => 'network'], $frame['args']);
        FreezerControlCommand::query()->delete();

        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'diag', 'args' => ['probe' => 'rm -rf /']])->assertStatus(422);
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'photo', 'args' => ['cameraId' => 9]])->assertStatus(422);
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'photo', 'args' => ['cameraId' => 2]])->assertStatus(202);
        $this->assertSame(['cameraId' => 2], FreezerControlCommand::latest('id')->first()->args);
        FreezerControlCommand::query()->delete();

        foreach (['selfcheck', 'restart', 'reboot'] as $op) {
            $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => $op])->assertStatus(202);
            $this->assertNull(FreezerControlCommand::latest('id')->first()->args);
            FreezerControlCommand::query()->delete();
        }

        // A v13 app knows none of these: refused before anything is sent.
        $old = $this->freezer(['code' => 50002, 'apk_version_code' => 13]);
        $this->postJson("/vends/{$old->id}/freezer-controls", ['op' => 'selfcheck'])->assertStatus(422);
        $this->postJson("/vends/{$old->id}/freezer-controls", ['op' => 'status'])->assertStatus(202);
    }

    public function test_sdkcall_is_superadmin_only_and_bounded(): void
    {
        $vend = $this->freezer(['apk_version_code' => 14]);
        $args = ['action' => 'thermostatControl', 'params' => '{"key":"fanMode","value":1}'];
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'sdkcall', 'args' => $args])->assertStatus(403);
        $this->assertSame(0, FreezerControlCommand::count());

        $this->user->givePermissionTo(Permission::findOrCreate('update freezer-sdk-raw', 'web'));
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'sdkcall', 'args' => $args])->assertStatus(202);
        [, $frame] = $this->publishedFrame();
        $this->assertSame($args, $frame['args']);
        FreezerControlCommand::query()->delete();

        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'sdkcall', 'args' => ['action' => 'open lock; reboot']])->assertStatus(422);
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'sdkcall', 'args' => ['action' => 'getFanState', 'params' => '[1,2]']])->assertStatus(422);
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'sdkcall', 'args' => ['action' => 'getFanState', 'params' => str_repeat('{"a":1}', 100)]])->assertStatus(422);
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'sdkcall', 'args' => ['action' => 'getFanState']])->assertStatus(202);
        $this->assertSame(['action' => 'getFanState', 'params' => '{}'], FreezerControlCommand::latest('id')->first()->args);
    }

    public function test_output_scope_ack_and_photo_upload_are_stored_and_served(): void
    {
        $vend = $this->freezer(['apk_version_code' => 14]);
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'diag', 'args' => ['probe' => 'system']])->assertStatus(202);
        $cmd = FreezerControlCommand::latest('id')->first();
        $this->ack($vend, ['cmdId' => $cmd->cmd_id, 'op' => 'diag', 'result' => 'ok', 'msg' => 'System: 9 lines', 'log' => "$ getprop\nBZ-X6-1.0.0", 'logScope' => 'output']);
        $cmd->refresh();
        $this->assertSame('ok', $cmd->status);
        $this->assertSame('output', $cmd->log_scope);
        $this->getJson("/vends/{$vend->id}/freezer-controls/{$cmd->id}/excerpt")->assertOk()->assertJsonPath('log_scope', 'output');

        Storage::fake();
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'photo', 'args' => ['cameraId' => 1]])->assertStatus(202);
        $photo = FreezerControlCommand::latest('id')->first();
        $jpeg = \Illuminate\Http\UploadedFile::fake()->createWithContent('camera.jpg', str_repeat('x', 2048));
        $this->post("/api/v1/vends/{$vend->code}/photos", ['cmdId' => 'not-a-command', 'cameraId' => 1, 'file' => $jpeg])->assertStatus(403);
        $this->post("/api/v1/vends/{$vend->code}/photos", ['cmdId' => $photo->cmd_id, 'cameraId' => 1, 'file' => $jpeg])->assertOk();
        $photo->refresh();
        $this->assertSame('photo', $photo->attachment_type);
        Storage::assertExists($photo->attachment_path);

        $this->ack($vend, ['cmdId' => $photo->cmd_id, 'op' => 'photo', 'result' => 'ok', 'msg' => 'camera 1: 2 KB uploaded']);
        $show = $this->getJson("/vends/{$vend->id}/freezer-controls")->assertOk()->json();
        $row = collect($show['commands'])->firstWhere('id', $photo->id);
        $this->assertSame('photo', $row['attachment']['type']);
        $this->assertTrue($show['supported_batch2']);
        $this->assertArrayHasKey('network', $show['diag_probes']);
        $this->get($row['attachment']['url'])->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    }

    public function test_a_camera_clip_needs_app_33_and_links_the_uploaded_clip(): void
    {
        $vend = $this->freezer(['apk_version_code' => 32]);
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'clip', 'args' => ['cameraId' => 5]])->assertStatus(422);

        $vend->forceFill(['apk_version_code' => 33])->save();
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'clip', 'args' => ['cameraId' => 5, 'seconds' => 61]])->assertStatus(422);
        $this->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'clip', 'args' => ['cameraId' => 5]])->assertStatus(202);
        $cmd = FreezerControlCommand::latest('id')->first();
        $this->assertEqualsCanonicalizing(['cameraId' => 5, 'seconds' => 10], $cmd->args);

        $ref = "SF-{$vend->code}-1791880000-0";
        $this->ack($vend, ['cmdId' => $cmd->cmd_id, 'op' => 'clip', 'result' => 'ok', 'msg' => "recording camera 5 for 10 s as {$ref}; the clip uploads when done"]);
        $row = fn () => collect($this->getJson("/vends/{$vend->id}/freezer-controls")->assertOk()->json('commands'))->firstWhere('id', $cmd->id);
        $this->assertNull($row()['attachment'], 'no link until the clip has arrived');

        $clip = \App\Models\SmartFreezerClip::create([
            'vend_id' => $vend->id, 'session_ref' => $ref, 'camera_id' => 5, 'path' => "freezer-videos/{$vend->id}/{$ref}-cam5.mp4", 'bytes' => 1,
        ]);
        $this->assertSame(['type' => 'video', 'url' => route('freezer-clips.show', $clip->id)], $row()['attachment']);
    }

    public function test_mains_and_camera_events_file_as_timeline_rows(): void
    {
        $vend = $this->freezer(['apk_version_code' => 14]);
        $this->ack($vend, ['cmdId' => 'event-abc123', 'source' => 'event', 'op' => 'power', 'result' => 'ok', 'msg' => 'mains lost — running on the box battery', 'log' => '09-16 22:10:00.000 W/HostEventRelay( 1): power', 'logScope' => 'system']);
        $row = FreezerControlCommand::where('cmd_id', 'event-abc123')->first();
        $this->assertSame('event', $row->source);
        $this->assertSame('power', $row->op);
        $this->assertSame('Machine', $row->requested_by_name);
    }
}
