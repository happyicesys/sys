<?php

namespace Tests\Feature;

use App\Jobs\Vend\SendMachineNudge;
use App\Jobs\Vend\SyncFeatureApkSetting;
use App\Models\Operator;
use App\Models\User;
use App\Models\Vend;
use App\Services\Payment\OperatorPaymentMenu;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * HID card payment and items per purchase set from ConnectVend for an operator's machines (Brian, 2026-12-15:
 * Enterprise Singapore is HID only, one item per purchase; "for those not on 334, the machine itself must still control
 * it"). Big board 334+ follows ConnectVend; below it nothing changes and the machine's own Setting page decides.
 */
class OperatorMachineControlsTest extends TestCase
{
    use RefreshDatabase;

    private Operator $esg;

    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Database\Eloquent\Model::reguard(); // other test files leave it off; the live site never does
        Cache::flush();

        $this->esg = Operator::withoutGlobalScopes()->create(['code' => 'HIESG', 'name' => 'Enterprise SG', 'is_active' => true]);
        $this->vend(1185, 333, ['is_enable_soft_keyboard_hid_pay' => 1, 'is_enable_soft_keyboard_credit_card_pay' => 0, 'is_enable_soft_keyboard_cash_pay' => 0]);
        $this->vend(2642, 334, ['is_enable_soft_keyboard_hid_pay' => 1, 'apk_cart_limit' => 1]);

        // Both bound to one UI Setting, as on prod (setting 19).
        $settingId = DB::table('apk_settings')->insertGetId([
            'name' => 'ESG', 'settings_parameter_json' => json_encode(['bannerKind' => 'video']), 'operator_id' => $this->esg->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach (Vend::withoutGlobalScopes()->get() as $vend) {
            DB::table('apk_setting_vend')->insert(['apk_setting_id' => $settingId, 'vend_id' => $vend->id]);
        }
    }

    private function vend(int $code, int $apk, array $attributes = []): void
    {
        DB::table('vends')->insert(array_merge([
            'code' => $code, 'name' => "Machine {$code}", 'operator_id' => $this->esg->id, 'is_active' => 1, 'is_testing' => 0,
            'machine_type' => Vend::MACHINE_TYPE_VENDING_MACHINE,
            'apk_ver_json' => json_encode(['apkver' => (string) $apk, 'deviceType' => 'ZC-328']),
            'created_at' => now(), 'updated_at' => now(),
        ], $attributes));
    }

    private function admin(int $operatorId = 1): User
    {
        $user = User::factory()->create(['operator_id' => $operatorId]);
        $user->givePermissionTo(Permission::findOrCreate('read operators', 'web'), Permission::findOrCreate('update operators', 'web'));

        return $user;
    }

    private function set(?string $hid, ?int $cartLimit, ?User $user = null)
    {
        return $this->actingAs($user ?? $this->admin())->postJson("/operators/{$this->esg->id}/payment-menu/controls", [
            'hid' => $hid, 'cart_limit' => $cartLimit,
        ]);
    }

    private function parameters(int $code): array
    {
        return $this->getJson("/api/vends/{$code}/parameters/334")->assertOk()->json();
    }

    public function test_nothing_set_sends_nothing_so_every_machine_keeps_its_own_setting(): void
    {
        $params = $this->parameters(2642);
        $this->assertArrayNotHasKey('serverHidPay', $params);
        $this->assertArrayNotHasKey('serverCartLimit', $params);
    }

    public function test_set_values_reach_the_parameters_and_machine_decides_takes_them_away(): void
    {
        $this->set('on', 1)->assertOk()->assertJsonPath('machineControls.hid', 'on')->assertJsonPath('machineControls.cart_limit', 1);
        $params = $this->parameters(2642);
        $this->assertSame('true', $params['serverHidPay']);
        $this->assertSame('1', $params['serverCartLimit']);

        $this->set('off', 0)->assertOk();
        $params = $this->parameters(2642);
        $this->assertSame('false', $params['serverHidPay']);
        $this->assertSame('0', $params['serverCartLimit'], 'no limit is sent as 0, not left out');

        $this->set(null, null)->assertOk();
        $params = $this->parameters(2642);
        $this->assertArrayNotHasKey('serverHidPay', $params);
        $this->assertArrayNotHasKey('serverCartLimit', $params);
    }

    public function test_only_machines_on_app_334_are_told_to_re_read_older_ones_are_left_alone(): void
    {
        Queue::fake();
        $this->set('on', 1)->assertOk();

        $nudged = Queue::pushed(SendMachineNudge::class)->map(fn ($job) => Vend::withoutGlobalScopes()->find($job->vendId)->code)->all();
        $this->assertSame(['2642'], array_map('strval', $nudged));
    }

    public function test_the_list_shows_what_each_machine_reports_and_whether_connectvend_reaches_it(): void
    {
        $machines = collect(app(OperatorPaymentMenu::class)->machinesFor($this->esg))->keyBy('code');

        $this->assertTrue($machines['1185']['hid']);
        $this->assertFalse($machines['1185']['card']);
        $this->assertFalse($machines['1185']['controls_apply'], 'app 333: its own Setting page decides');
        $this->assertNull($machines['1185']['cart_limit'], 'app 333 does not report its limit');

        $this->assertTrue($machines['2642']['controls_apply']);
        $this->assertSame(1, $machines['2642']['cart_limit']);
    }

    public function test_a_334_machine_reports_its_cart_limit_and_an_older_frame_leaves_it_alone(): void
    {
        $vend = Vend::withoutGlobalScopes()->where('code', 2642)->first();

        (new SyncFeatureApkSetting(['isEnableSoftKeyboardHidPay' => true, 'cartLimit' => 0], $vend))->handle();
        $this->assertSame(0, (int) $vend->fresh()->apk_cart_limit);

        (new SyncFeatureApkSetting(['isEnableSoftKeyboardHidPay' => true], $vend->fresh()))->handle();
        $this->assertSame(0, (int) $vend->fresh()->apk_cart_limit, 'a frame without the key keeps the value');
    }

    public function test_bad_values_and_the_operator_form_cannot_write_it(): void
    {
        $this->set('maybe', null)->assertUnprocessable();
        $this->set(null, 11)->assertUnprocessable();
        $this->set(null, -1)->assertUnprocessable();

        $this->actingAs($this->admin())->post("/operators/{$this->esg->id}/update", [
            'code' => 'HIESG', 'name' => 'Enterprise SG', 'machine_hid_pay' => 'off', 'machine_cart_limit' => 3,
        ]);
        $this->assertSame(['hid' => null, 'cart_limit' => null], app(OperatorPaymentMenu::class)->machineControls($this->esg->id));
    }

    public function test_only_an_operator_editor_of_that_operator_may_set_it(): void
    {
        $reader = User::factory()->create(['operator_id' => 1]);
        $reader->givePermissionTo(Permission::findOrCreate('read operators', 'web'));
        $this->set('off', 1, $reader)->assertForbidden();

        $other = Operator::withoutGlobalScopes()->create(['code' => 'XO', 'name' => 'XO', 'is_active' => true]);
        $this->set('off', 1, $this->admin($other->id))->assertForbidden();

        $this->assertSame(['hid' => null, 'cart_limit' => null], app(OperatorPaymentMenu::class)->machineControls($this->esg->id));
    }
}
