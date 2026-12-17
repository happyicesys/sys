<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyDeviceSignature;
use App\Models\CardPaymentIntent;
use App\Models\CashBack;
use App\Models\CashBackCampaign;
use App\Models\Customer;
use App\Models\Operator;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductMapping;
use App\Models\ProductMappingItem;
use App\Models\RemoteCardTerminal;
use App\Models\SmartFreezerRecognition;
use App\Models\User;
use App\Models\Vend;
use App\Models\VendChannel;
use App\Models\VendChannelError;
use App\Models\VendTransaction;
use App\Services\CardTerminal\CardPaymentService;
use App\Services\CardTerminal\Payrallel\PayrallelGateway;
use App\Services\CardTerminal\TerminalTransaction as T;
use App\Services\CashBack\CashBackCode;
use App\Services\CashBack\CashBackProgram;
use App\Services\CashBack\CashBackRedeemer;
use App\Services\CashBack\CashBackSales;
use App\Services\SmartFreezer\FreezerReceipt;
use App\Services\VendTransactionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeRemoteCardTerminalGateway;
use Tests\TestCase;

/**
 * Cash Back on the smart freezer (Brian, 2026-12-16, apk/smart-freezer/CASH_BACK_FREEZER_PLAN_2026-12-16.md):
 * its own app gate, its own signed routes, codes counted apart (`source` freezer), Testing Mode earns nothing, and on a
 * T05 card sale the code follows the money decided after the TRADE (kept as shown, voided at $0, a spent code given
 * back when the hold is released) while a person's suggestion takes the Cash Back used off.
 */
class FreezerCashBackTest extends TestCase
{
    use RefreshDatabase;

    private const SESSION = 'SF-50093-1791100000-7';

    private const KEY = 'freezer-key-50093';

    private FakeRemoteCardTerminalGateway $gateway;

    private CardPaymentService $service;

    private Vend $vend;

    private Product $cheesecake;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-16 14:00:00', 'Asia/Singapore'));
        config([
            'payrallel.min_query_interval_ms' => 0, 'payrallel.mode' => 'preauth', 'payrallel.ai_capture' => true,
            'cash_back.min_vending_apk_version' => 331, 'cash_back.min_freezer_apk_version' => 71,
        ]);
        $this->gateway = new FakeRemoteCardTerminalGateway;
        $this->app->instance(PayrallelGateway::class, $this->gateway);
        $this->service = $this->app->make(CardPaymentService::class);

        PaymentMethod::firstOrCreate(['code' => 1], ['name' => 'Card Terminal', 'is_active' => true]);
        VendChannelError::firstOrCreate(['code' => 0], ['desc' => 'No Malfunction (0)']);

        $country = DB::table('countries')->where('phone_code', '65')->value('id')
            ?? DB::table('countries')->insertGetId(['name' => 'Singapore', 'code' => 'SG', 'phone_code' => '65', 'currency_name' => 'SGD', 'currency_symbol' => '$', 'currency_exponent' => 2]);
        $op = Operator::withoutGlobalScopes()->find(1) ?? new Operator;
        $op->forceFill(['id' => 1, 'code' => 'HIPL', 'name' => 'HIPL', 'timezone' => 'Asia/Singapore', 'country_id' => $country, 'is_active' => 1, 'is_cash_back_enabled' => true])->save();
        CashBackCampaign::create([
            'name' => 'Cash Back', 'operator_id' => 1, 'is_active' => true, 'is_redeem_enabled' => true,
            'reward_type' => 'percent', 'percent' => 8, 'fixed_cents' => 100, 'expiry_days' => 5, 'wait_minutes' => 0,
        ]);

        $this->cheesecake = Product::create(['code' => 'CC-01', 'name' => 'Basque Cheesecake']);
        $this->cheesecake->forceFill(['barcode' => '9726436016148'])->save();
        $mapping = ProductMapping::create(['name' => 'Freezer', 'machine_type' => Vend::MACHINE_TYPE_SMART_FREEZER,
            'is_smart' => true, 'is_active' => true, 'operator_id' => 1]);
        ProductMappingItem::create(['product_mapping_id' => $mapping->id, 'channel_code' => '41', 'product_id' => $this->cheesecake->id]);
        $customer = Customer::create(['name' => 'Freezer Site', 'code' => 'FS3', 'operator_id' => 1, 'status_id' => Customer::STATUS_ACTIVE]);
        $this->vend = Vend::create(['code' => 50093, 'machine_type' => Vend::MACHINE_TYPE_SMART_FREEZER, 'is_active' => 1,
            'operator_id' => 1, 'customer_id' => $customer->id, 'product_mapping_id' => $mapping->id]);
        $this->vend->forceFill(['apk_version_code' => 71, 'private_key' => self::KEY])->save();
        VendChannel::create(['vend_id' => $this->vend->id, 'code' => 41, 'product_id' => $this->cheesecake->id,
            'qty' => 5, 'capacity' => 5, 'amount' => 380, 'is_active' => 1]);
        RemoteCardTerminal::create(['vend_id' => $this->vend->id, 'provider' => RemoteCardTerminal::PROVIDER_PAYRALLEL,
            'access_token' => 'tok-50093', 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** A T05 hold for `$cents`, door closed and naming its kiosk session. */
    private function doorClosed(int $cents = 760): CardPaymentIntent
    {
        $intent = $this->service->authorize($this->vend, 'SFA1', $cents);
        $this->gateway->answer('50093-SFA1', T::APPROVED);

        return $this->service->capture($this->service->refresh($intent), $cents, self::SESSION);
    }

    /** The CB block the freezer puts on a sale at 14:00 today (its code from the machine + minute). */
    private function cb(int $cents = 61): array
    {
        $t = Carbon::now('Asia/Singapore')->format('YmdHi');

        return ['code' => CashBackCode::for($this->vend->id, Carbon::createFromFormat('YmdHi', $t, 'Asia/Singapore')), 't' => $t, 'cents' => $cents];
    }

    /** One freezer card TRADE (two cheesecakes at $3.80) paying `$paidCents`, through the real ingest. */
    private function trade(int $paidCents = 760, array $extra = []): VendTransaction
    {
        app(VendTransactionService::class)->create($this->vend->fresh(), $extra + [
            'ORDRID' => 'SFA'.uniqid(), 'PAY_TYPE' => 1, 'TIME' => Carbon::now()->format('Y-m-d H:i:s'),
            'SErr' => 0, 'SId' => 41, 'Price' => sprintf('%d.%02d', intdiv($paidCents, 100), $paidCents % 100), 'TXN_SRC' => 1,
            'SFREF' => self::SESSION,
            'transf_info' => array_fill(0, 2, ['SId' => 41, 'SErr' => 0, 'Price' => 380, 'goods_id' => $this->cheesecake->id]),
        ]);

        return VendTransaction::where('vend_id', $this->vend->id)->orderByDesc('id')->firstOrFail();
    }

    private function chargedByPerson(int $cents): void
    {
        Carbon::setTestNow(Carbon::now()->addMinutes((int) config('payrallel.ai_person_after_minutes', 30) + 1));
        $this->service->chargeByPerson(CardPaymentIntent::sole(), $cents, User::factory()->create());
        $this->service->reconcile();
    }

    /** A code to spend, earned earlier on this freezer. */
    private function spendable(int $cents = 100): CashBack
    {
        $at = Carbon::parse('2026-12-15 10:00:00', 'Asia/Singapore');

        return CashBack::create([
            'operator_id' => 1, 'cash_back_campaign_id' => CashBackCampaign::query()->value('id'),
            'vend_id' => $this->vend->id, 'order_id' => 'OLD1', 'code' => CashBackCode::for($this->vend->id, $at),
            'amount_cents' => $cents, 'balance_cents' => $cents, 'paid_cents' => 1250, 'pay_rail' => 'card', 'source' => 'freezer',
            'earned_at' => $at, 'usable_from' => $at, 'expires_at' => Carbon::parse('2026-12-20 23:59:59', 'Asia/Singapore'), 'status' => 'active',
        ]);
    }

    private function signed(string $method, string $path, string $key = self::KEY)
    {
        $ts = (string) time();

        return $this->call($method, $path, [], [], [], [
            'HTTP_X_DEVICE_TIMESTAMP' => $ts,
            'HTTP_X_DEVICE_SIGNATURE' => VerifyDeviceSignature::sign($key, $method, $path, $ts, ''),
            'HTTP_ACCEPT' => 'application/json',
        ]);
    }

    public function test_a_freezer_runs_cash_back_only_from_its_own_app_gate(): void
    {
        $this->assertNull(CashBackProgram::boardReason($this->vend));
        $this->vend->forceFill(['apk_version_code' => 70])->save();
        $this->assertStringContainsString('freezer app 70', (string) CashBackProgram::boardReason($this->vend->fresh()));

        // The default gate is 999: nothing changes on deploy (HI-SCF's freezers are switched on with the HIPL group).
        config(['cash_back.min_freezer_apk_version' => 999]);
        $this->vend->forceFill(['apk_version_code' => 71])->save();
        $this->assertNotNull(CashBackProgram::boardReason($this->vend->fresh()));
        $this->assertFalse(app(CashBackProgram::class)->machineConfig($this->vend->fresh())['earn']);
    }

    public function test_the_freezer_reads_its_settings_on_its_own_signed_path_only(): void
    {
        $ok = $this->signed('GET', '/api/v1/vends/50093/freezer/cash-back')->assertOk();
        $this->assertTrue($ok->json('earn'));
        $this->assertTrue($ok->json('redeem'));
        $this->assertFalse($ok->json('keypad_earn'));
        $this->assertSame($this->vend->id, $ok->json('machine_no'));

        $this->signed('GET', '/api/v1/vends/50093/freezer/cash-back', 'wrong-key')->assertStatus(401);

        // A vending machine signed with the freezers' key is never served on the freezer path.
        $vending = Vend::create(['code' => 2999, 'machine_type' => Vend::MACHINE_TYPE_VENDING_MACHINE, 'is_active' => 1, 'operator_id' => 1]);
        $vending->forceFill(['private_key' => self::KEY])->save();
        $this->signed('GET', '/api/v1/vends/2999/freezer/cash-back')->assertNotFound();
    }

    public function test_a_freezer_sale_earns_a_freezer_code_and_testing_mode_earns_nothing(): void
    {
        $sale = $this->trade(760, ['CB' => $this->cb()]);
        $cb = CashBack::sole();
        $this->assertSame(CashBackCampaign::SOURCE_FREEZER, $cb->source);
        $this->assertSame(61, (int) $cb->amount_cents);
        $this->assertSame('freezer', $sale->fresh()->meta_json['cash_back']['earned']['src']);

        Carbon::setTestNow(Carbon::now()->addMinute());
        $this->trade(40, ['CB' => $this->cb(3), 'TEST' => 1]);
        $this->assertSame(1, CashBack::count(), 'Testing Mode earns nothing');
    }

    public function test_the_earned_code_follows_the_hold_not_the_final_t05_charge(): void
    {
        $this->doorClosed();
        $sale = $this->trade(760, ['CB' => $this->cb()]);
        $this->assertSame(61, (int) CashBack::sole()->balance_cents, 'earned on the hold, shown before the door opened');

        $this->chargedByPerson(380);
        $this->assertSame(380, (int) $sale->fresh()->amount);
        $this->assertSame(61, (int) CashBack::sole()->balance_cents, 'took less: the code stays as shown');

        // Took more, $0 voids it, money charged again brings back the code this rule voided, as issued.
        $sales = app(CashBackSales::class);
        $sales->followFreezerCharge($sale->fresh(), 1500);
        $this->assertSame(61, (int) CashBack::sole()->balance_cents, 'took more: never above what was issued');
        $sales->followFreezerCharge($sale->fresh(), 0);
        $this->assertSame(CashBack::STATUS_VOIDED, CashBack::sole()->status);
        $sales->followFreezerCharge($sale->fresh(), 380);
        $this->assertSame(CashBack::STATUS_ACTIVE, CashBack::sole()->status);
        $this->assertSame(61, (int) CashBack::sole()->balance_cents);
    }

    public function test_a_released_hold_voids_the_code_it_earned(): void
    {
        $this->doorClosed();
        $this->trade(760, ['CB' => $this->cb()]);

        $this->chargedByPerson(0);

        $this->assertSame(CashBack::STATUS_VOIDED, CashBack::sole()->status);
        $this->assertSame(CashBackSales::FREEZER_RELEASED, CashBack::sole()->void_reason);
    }

    public function test_a_released_hold_gives_back_the_code_it_spent(): void
    {
        $code = $this->spendable(100);
        $this->doorClosed(660);
        $sale = $this->trade(660, ['CBR' => ['id' => $code->id, 'token' => '', 'used' => 100, 'lost' => 0]]);
        $this->assertSame(CashBack::STATUS_REDEEMED, $code->fresh()->status);
        $this->assertSame(100, (int) $code->fresh()->used_cents);

        $this->chargedByPerson(0);

        $code->refresh();
        $this->assertSame(CashBack::STATUS_ACTIVE, $code->status);
        $this->assertSame(100, (int) $code->balance_cents);
        $this->assertSame(0, (int) $code->used_cents);
        $this->assertNull($code->redeemed_order_id);
        $this->assertSame('restored', $sale->fresh()->meta_json['cash_back']['spent']['outcome']);
    }

    public function test_a_charge_above_zero_keeps_the_spent_code_spent(): void
    {
        $code = $this->spendable(100);
        $this->doorClosed(660);
        $this->trade(660, ['CBR' => ['id' => $code->id, 'token' => '', 'used' => 100, 'lost' => 0]]);

        $this->chargedByPerson(280);

        $this->assertSame(CashBack::STATUS_REDEEMED, $code->fresh()->status);
    }

    public function test_a_testing_mode_sale_spends_no_code(): void
    {
        $code = $this->spendable(100);
        $this->trade(40, ['TEST' => 1, 'CBR' => ['id' => $code->id, 'token' => '', 'used' => 100, 'lost' => 0]]);

        $this->assertSame(CashBack::STATUS_ACTIVE, $code->fresh()->status);
        $this->assertSame(100, (int) $code->fresh()->balance_cents);
    }

    public function test_a_persons_suggestion_takes_the_cash_back_used_off(): void
    {
        $code = $this->spendable(100);
        $this->doorClosed(660);
        $sale = $this->trade(660, ['CBR' => ['id' => $code->id, 'token' => '', 'used' => 100, 'lost' => 0]]);
        SmartFreezerRecognition::query()->create([
            'vend_id' => $this->vend->id, 'trade_id' => 'SDK-1', 'session_ref' => self::SESSION,
            'status' => SmartFreezerRecognition::STATUS_COMPLETED, 'vend_transaction_id' => $sale->id,
            'verdict' => 'took_less', 'completed_at' => Carbon::now(), 'callback_verified' => true,
            'verdict_lines' => [['product_id' => $this->cheesecake->id, 'code' => $this->cheesecake->barcode, 'paid' => 2, 'taken' => 1, 'delta' => -1]],
        ]);
        $this->service->reconcile();

        // One cheesecake ($3.80) was taken; the customer's $1 code is still theirs on this order.
        $this->assertSame(280, $this->service->personSuggestedCents(CardPaymentIntent::sole()));
    }

    /**
     * Brian 2026-12-16: one Cash Back for every machine of the group. The freezer's operator (HI-SCF, under HIPL's campaign)
     * and a HIMD vending machine spend each other's codes; an operator outside the group (EATZ) does not.
     *
     * @return array{0: Vend, 1: Vend} [HI-SCF freezer (this test's), HIMD vending machine]
     */
    private function groupMachines(): array
    {
        $himd = Operator::forceCreate(['code' => 'HIMD', 'name' => 'HIMD', 'timezone' => 'Asia/Singapore', 'is_active' => 1, 'is_cash_back_enabled' => true]);
        $scf = Operator::forceCreate(['code' => 'HI-SCF', 'name' => 'HI-SCF', 'timezone' => 'Asia/Singapore', 'is_active' => 1, 'is_cash_back_enabled' => true]);
        $this->vend->forceFill(['operator_id' => $scf->id])->save();
        $vending = Vend::create(['code' => 2777, 'machine_type' => Vend::MACHINE_TYPE_VENDING_MACHINE, 'is_active' => 1, 'operator_id' => $himd->id]);
        $vending->forceFill(['apk_version_code' => 334])->save();

        return [$this->vend->fresh(), $vending->fresh()];
    }

    private function codeEarnedOn(Vend $vend, string $source, string $at = '2026-12-15 10:00:00', int $cents = 100): CashBack
    {
        $earned = Carbon::parse($at, 'Asia/Singapore');

        return CashBack::create([
            'operator_id' => $vend->operator_id, 'cash_back_campaign_id' => CashBackCampaign::query()->value('id'),
            'vend_id' => $vend->id, 'order_id' => 'X'.$vend->id, 'code' => CashBackCode::for($vend->id, $earned),
            'amount_cents' => $cents, 'balance_cents' => $cents, 'paid_cents' => 1250, 'pay_rail' => 'card', 'source' => $source,
            'earned_at' => $earned, 'usable_from' => $earned, 'expires_at' => Carbon::parse('2026-12-20 23:59:59', 'Asia/Singapore'), 'status' => 'active',
        ]);
    }

    public function test_a_freezer_code_is_spent_on_a_vending_machine_of_the_group(): void
    {
        [$freezer, $vending] = $this->groupMachines();
        $code = $this->codeEarnedOn($freezer, CashBackCampaign::SOURCE_FREEZER);
        $redeemer = app(CashBackRedeemer::class);

        $found = $redeemer->lookup($vending, strtoupper($code->code));
        $this->assertSame(CashBackRedeemer::FOUND, $found['result']);
        $this->assertSame(CashBackRedeemer::FOUND, $redeemer->reserve($vending, $code->code, $code->id)['result']);
        $this->assertSame($vending->id, (int) $code->fresh()->reserved_vend_id);
    }

    public function test_a_vending_code_is_spent_on_the_freezer_through_its_trade(): void
    {
        [$freezer, $vending] = $this->groupMachines();
        $code = $this->codeEarnedOn($vending, 'touch');

        $found = app(CashBackRedeemer::class)->lookup($freezer, $code->code);
        $this->assertSame(CashBackRedeemer::FOUND, $found['result']);

        $this->doorClosed(660);
        $sale = $this->trade(660, ['CBR' => ['id' => $code->id, 'token' => '', 'used' => 100, 'lost' => 0]]);
        $code->refresh();
        $this->assertSame(CashBack::STATUS_REDEEMED, $code->status);
        $this->assertSame($freezer->id, (int) $code->redeemed_vend_id);
        $this->assertSame('redeemed', $sale->fresh()->meta_json['cash_back']['spent']['outcome']);
    }

    public function test_a_code_spent_on_the_machine_that_earned_it_and_never_outside_the_group(): void
    {
        [$freezer, $vending] = $this->groupMachines();
        $own = $this->codeEarnedOn($freezer, CashBackCampaign::SOURCE_FREEZER);
        $this->assertSame(CashBackRedeemer::FOUND, app(CashBackRedeemer::class)->lookup($freezer, $own->code)['result']);

        $eatz = Operator::forceCreate(['code' => 'EATZ', 'name' => 'EATZ', 'timezone' => 'Asia/Singapore', 'is_active' => 1, 'is_cash_back_enabled' => true]);
        $other = Vend::create(['code' => 50002, 'machine_type' => Vend::MACHINE_TYPE_SMART_FREEZER, 'is_active' => 1, 'operator_id' => $eatz->id]);
        $foreign = $this->codeEarnedOn($other, CashBackCampaign::SOURCE_FREEZER, '2026-12-15 11:00:00');
        $this->assertSame(CashBackRedeemer::NOT_FOUND, app(CashBackRedeemer::class)->lookup($vending, $foreign->code)['result']);
    }

    public function test_the_invoice_names_the_cash_back(): void
    {
        $code = $this->spendable(100);
        $this->trade(660, ['CBR' => ['id' => $code->id, 'token' => '', 'used' => 100, 'lost' => 0], 'SFREF' => 'SF-50093-1791100000-8']);

        $lines = app(FreezerReceipt::class)->state($this->vend->fresh(), 'SF-50093-1791100000-8')['lines'];

        $this->assertSame(['name' => 'Cash Back', 'amount_cents' => -100], ['name' => end($lines)['name'], 'amount_cents' => end($lines)['amount_cents']]);
        $this->assertSame(660, array_sum(array_column($lines, 'amount_cents')));
    }

    /** A failed-session report, signed with its JSON body as the freezer sends it. */
    private function failed(array $extra): \Illuminate\Testing\TestResponse
    {
        $path = '/api/v1/vends/50093/sessions/'.self::SESSION.'/failed';
        $body = json_encode($extra + [
            'payment_method' => 'card', 'payment_ref' => 'AUTH1', 'order_id' => 'SFA-ERR1', 'amount_cents' => 280,
            'reason' => 'hw:lock', 'items' => [['sku' => 'CC-01', 'unit_cents' => 380, 'qty' => 1]],
        ]);
        $ts = (string) time();

        return $this->call('POST', $path, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_DEVICE_TIMESTAMP' => $ts,
            'HTTP_X_DEVICE_SIGNATURE' => VerifyDeviceSignature::sign(self::KEY, 'POST', $path, $ts, $body),
        ], $body);
    }

    public function test_an_error_after_the_door_opened_spends_the_code_once(): void
    {
        $cb = $this->spendable(100);
        $this->assertSame(CashBackRedeemer::FOUND, app(CashBackRedeemer::class)->reserve($this->vend, $cb->code, $cb->id)['result']);
        $token = (string) $cb->fresh()->reserved_token;

        $this->failed(['cash_back' => ['id' => $cb->id, 'token' => $token, 'used' => 100, 'lost' => 0]])->assertCreated();
        $cb->refresh();
        $this->assertSame(CashBack::STATUS_REDEEMED, $cb->status);
        $this->assertSame(100, (int) $cb->used_cents);
        $this->assertSame('SFA-ERR1', $cb->redeemed_order_id);
        $this->assertNull($cb->redeemed_vend_transaction_id);

        // The outbox delivers again: nothing more is spent.
        $this->failed(['cash_back' => ['id' => $cb->id, 'token' => $token, 'used' => 100, 'lost' => 0]])->assertOk();
        $this->assertSame(100, (int) $cb->fresh()->used_cents);
    }

    public function test_a_failed_session_without_a_code_or_in_testing_mode_spends_nothing(): void
    {
        $cb = $this->spendable(100);
        $this->failed(['test' => true, 'cash_back' => ['id' => $cb->id, 'token' => null, 'used' => 100, 'lost' => 0]])->assertCreated();
        $this->assertSame(CashBack::STATUS_ACTIVE, $cb->fresh()->status);

        // An app before 71 sends no cash_back key at all.
        $this->failed([])->assertOk();
        $this->assertSame(CashBack::STATUS_ACTIVE, $cb->fresh()->status);
    }
}
