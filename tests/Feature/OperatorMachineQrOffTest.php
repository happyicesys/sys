<?php

namespace Tests\Feature;

use App\Jobs\Vend\PushPaymentMenu;
use App\Models\Operator;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Models\Vend;
use App\Services\Payment\OperatorPaymentMenu;
use App\Services\PaymentGatewayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * QR switched off for an operator's machines (Brian, 2026-12-15: Enterprise Singapore's machines take HID cards only,
 * but showed QR because the operator holds Omise keys; 2642 took five PayNow sales). The machine is served an empty
 * menu (app 323+ then offers no QR) and no QR is created for that operator.
 */
class OperatorMachineQrOffTest extends TestCase
{
    use RefreshDatabase;

    private const MENU = '/api/v1/payment-merchants/SG/omise';

    private Operator $esg;

    private Operator $hipl;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        $sg = DB::table('countries')->insertGetId(['name' => 'Singapore', 'code' => 'SG', 'currency_name' => 'SGD', 'currency_symbol' => '$', 'phone_code' => 65]);
        $gatewayId = DB::table('payment_gateways')->insertGetId(['name' => 'omise', 'country_id' => $sg, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[201, 'Paynow', 1, null], [801, 'LifeSG', 2, null], [802, 'Ace Credits & Apex Credits', 0, 'mindef']] as [$code, $name, $seq, $variant]) {
            $merchantId = DB::table('payment_merchants')->insertGetId(['name' => $name, 'image_url' => "https://example.test/{$code}.png", 'created_at' => now(), 'updated_at' => now()]);
            PaymentMethod::create([
                'code' => $code, 'name' => $name, 'type_name' => 'paynow', 'menu_variant' => $variant, 'sequence' => $seq,
                'is_active' => true, 'payment_gateway_id' => $gatewayId, 'payment_merchant_id' => $merchantId,
            ]);
        }

        $this->esg = $this->operator('HIESG', 2642, $gatewayId);
        $this->hipl = $this->operator('HIPL', 1001, $gatewayId);
    }

    private function operator(string $code, int $machine, int $gatewayId): Operator
    {
        $operator = Operator::withoutGlobalScopes()->create(['code' => $code, 'name' => $code, 'is_active' => true]);
        DB::table('operator_payment_gateways')->insert([
            'operator_id' => $operator->id, 'payment_gateway_id' => $gatewayId, 'key1' => 'pk', 'key2' => 'sk',
            'type' => 'sandbox', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('vends')->insert([
            'code' => $machine, 'name' => "Machine {$machine}", 'operator_id' => $operator->id, 'is_testing' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $operator;
    }

    private function admin(int $operatorId = 1): User
    {
        $user = User::factory()->create(['operator_id' => $operatorId]);
        $user->givePermissionTo(Permission::findOrCreate('read operators', 'web'), Permission::findOrCreate('update operators', 'web'));

        return $user;
    }

    private function switchQr(Operator $operator, bool $off, ?User $user = null)
    {
        return $this->actingAs($user ?? $this->admin())->postJson("/operators/{$operator->id}/payment-menu/qr", ['off' => $off]);
    }

    private function codes(string $url): array
    {
        return collect($this->getJson($url)->assertOk()->json())->pluck('code')->all();
    }

    public function test_qr_off_empties_that_operators_menu_only_and_on_brings_it_back(): void
    {
        // Warm the caches first, so the switch must clear them.
        $this->assertSame([201, 801], $this->codes(self::MENU.'?machineID=2642'));
        $plain = $this->getJson(self::MENU)->assertOk()->getContent();

        $this->switchQr($this->esg, true)->assertOk()->assertJson(['machineQrOff' => true]);

        $this->assertSame([], $this->getJson(self::MENU.'?machineID=2642')->assertOk()->json());
        // A variant URL tail is no way round it.
        $this->assertSame([], $this->getJson(self::MENU.'/mindef?machineID=2642')->assertOk()->json());
        // Other operators and the plain menu are untouched.
        $this->assertSame([201, 801], $this->codes(self::MENU.'?machineID=1001'));
        $this->assertSame($plain, $this->getJson(self::MENU)->getContent());

        $this->switchQr($this->esg, false)->assertOk()->assertJson(['machineQrOff' => false]);
        $this->assertSame([201, 801], $this->codes(self::MENU.'?machineID=2642'));
    }

    public function test_the_switch_tells_that_operators_machines_to_re_read_and_records_who(): void
    {
        Queue::fake();

        $this->switchQr($this->esg, true)->assertOk();

        Queue::assertPushed(PushPaymentMenu::class, 1);
        $this->assertTrue((bool) DB::table('operators')->where('id', $this->esg->id)->value('is_machine_qr_off'));
        $this->assertFalse((bool) DB::table('operators')->where('id', $this->hipl->id)->value('is_machine_qr_off'));
    }

    public function test_a_machine_that_fetched_the_empty_menu_reads_up_to_date(): void
    {
        $this->getJson(self::MENU.'?machineID=2642')->assertOk();
        $vend = Vend::withoutGlobalScopes()->where('code', 2642)->first();
        $this->assertSame('current', app(OperatorPaymentMenu::class)->deliveryState($vend));

        $this->switchQr($this->esg, true)->assertOk();
        $this->assertSame('stale', app(OperatorPaymentMenu::class)->deliveryState($vend->fresh()));

        $this->getJson(self::MENU.'?machineID=2642')->assertOk();
        $this->assertSame('current', app(OperatorPaymentMenu::class)->deliveryState($vend->fresh()));

        // The list form (Operator → Edit, one memo for many machines) reads the same.
        $expected = [];
        $menu = app(OperatorPaymentMenu::class);
        $this->assertSame('current', $menu->deliveryState($vend->fresh(), $expected));
        $this->assertSame('current', $menu->deliveryState($vend->fresh(), $expected));
        $this->assertTrue($expected['qr-off|'.$this->esg->id]);
    }

    public function test_no_qr_is_created_for_an_operator_with_qr_off(): void
    {
        Queue::fake();
        Http::fake();
        $this->esg->forceFill(['is_machine_qr_off' => true])->save();
        $vend = Vend::withoutGlobalScopes()->where('code', 2642)->first();

        try {
            app(PaymentGatewayService::class)->createPaymentRequest($vend, ['amount' => 200, 'metadata' => ['order_id' => 'X1']]);
            $this->fail('A QR was created for an operator with QR off.');
        } catch (\Exception $e) {
            $this->assertSame('QR payment is switched off for this operator', $e->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_the_operator_form_cannot_write_the_switch(): void
    {
        $this->actingAs($this->admin())->post("/operators/{$this->esg->id}/update", [
            'name' => 'HIESG', 'is_machine_qr_off' => true,
        ]);

        $this->assertFalse((bool) DB::table('operators')->where('id', $this->esg->id)->value('is_machine_qr_off'));
    }

    public function test_only_an_operator_editor_of_that_operator_may_switch_it(): void
    {
        $reader = User::factory()->create(['operator_id' => 1]);
        $reader->givePermissionTo(Permission::findOrCreate('read operators', 'web'));
        $this->switchQr($this->esg, true, $reader)->assertForbidden();

        $this->switchQr($this->esg, true, $this->admin($this->hipl->id))->assertForbidden();

        $this->assertFalse((bool) DB::table('operators')->where('id', $this->esg->id)->value('is_machine_qr_off'));
    }
}
