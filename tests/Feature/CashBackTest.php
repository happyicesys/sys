<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyDeviceSignature;
use App\Jobs\PublishMqtt;
use App\Models\CashBack;
use App\Models\CashBackCampaign;
use App\Models\Customer;
use App\Models\Operator;
use App\Models\PaymentMethod;
use App\Models\PrepaidVoucherCampaign;
use App\Models\Product;
use App\Models\ProductMapping;
use App\Models\ProductMappingItem;
use App\Models\SellingPrice;
use App\Models\User;
use App\Models\Vend;
use App\Models\VendChannelError;
use App\Models\VendTransaction;
use App\Services\CashBack\CashBackCode;
use App\Services\CashBack\CashBackIssuer;
use App\Services\CashBack\CashBackProgram;
use App\Services\CashBack\CashBackSales;
use App\Services\Vend\MachineNudgePacer;
use App\Services\VendTransactionService;
use Database\Seeders\RolePermissionSyncSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Cash Back (Brian, 2026-12-08, CASH_BACK_PLAN_2026-12-08.md): the reward rule, earning from the TRADE (rails, the
 * mismatch rule, the board clock, replays), the machine API (lookup results, the 5-wrong-codes lock, hold / release),
 * settling from the spending TRADE (all / none / part of a basket), one program per operator, the voucher-code shape,
 * refund voiding and the settings page.
 */
class CashBackTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Support\RunsPacedNudges;

    private ?ProductMapping $mapping = null;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-08 14:00:00', 'Asia/Singapore'));
        config(['cash_back.min_vending_apk_version' => 331]);
        PaymentMethod::firstOrCreate(['code' => 1], ['name' => 'Card Terminal', 'is_active' => true]);
        PaymentMethod::firstOrCreate(['code' => 3], ['name' => 'Cash', 'is_active' => true]);
        PaymentMethod::firstOrCreate(['code' => 10], ['name' => 'Free Vend', 'is_active' => true]);
        VendChannelError::firstOrCreate(['code' => 0], ['desc' => 'No Malfunction (0)']);
        VendChannelError::firstOrCreate(['code' => 7], ['desc' => 'Drop sensor (7)']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function operator(int $id, string $code, bool $cashBack = true): Operator
    {
        $country = DB::table('countries')->where('phone_code', '65')->value('id')
            ?? DB::table('countries')->insertGetId(['name' => 'Singapore', 'code' => 'SG', 'phone_code' => '65', 'currency_name' => 'SGD', 'currency_symbol' => '$', 'currency_exponent' => 2]);
        $op = Operator::withoutGlobalScopes()->find($id) ?? new Operator;
        $op->forceFill(['id' => $id, 'code' => $code, 'name' => $code, 'timezone' => 'Asia/Singapore', 'country_id' => $country, 'is_active' => 1, 'is_cash_back_enabled' => $cashBack])->save();

        return $op;
    }

    private function vending(int $code, int $operatorId = 1, int $apk = 331): Vend
    {
        $customer = Customer::create([
            'name' => "Site {$code}", 'code' => "S{$code}", 'operator_id' => $operatorId,
            'status_id' => Customer::STATUS_ACTIVE, 'selling_price_type' => SellingPrice::TYPE_2,
        ]);
        $this->mapping ??= ProductMapping::create([
            'name' => 'Vending', 'machine_type' => Vend::MACHINE_TYPE_VENDING_MACHINE, 'is_active' => true, 'operator_id' => 1,
        ]);
        $vend = new Vend;
        $vend->forceFill([
            'code' => $code, 'machine_type' => Vend::MACHINE_TYPE_VENDING_MACHINE, 'is_active' => 1, 'operator_id' => $operatorId,
            'vend_model_id' => 1, 'product_mapping_id' => $this->mapping->id, 'customer_id' => $customer->id,
            'apk_ver_json' => ['apkver' => $apk, 'buildtime' => '2026-12-08', 'deviceType' => 'ZC-328'],
            'private_key' => '123456789110138',
        ])->save();
        foreach ([11 => ['A', 160], 21 => ['B', 160]] as $channel => [$productCode, $cents]) {
            $product = Product::query()->where('code', $productCode)->first() ?? Product::forceCreate(['code' => $productCode, 'name' => "Treat {$productCode}", 'operator_id' => 1]);
            if (! ProductMappingItem::where('product_mapping_id', $this->mapping->id)->where('channel_code', (string) $channel)->exists()) {
                ProductMappingItem::create(['product_mapping_id' => $this->mapping->id, 'channel_code' => (string) $channel, 'product_id' => $product->id, 'sequence' => $channel]);
            }
            DB::table('vend_channels')->insert([
                'vend_id' => $vend->id, 'code' => $channel, 'product_id' => $product->id, 'amount' => $cents,
                'qty' => 5, 'capacity' => 10, 'is_active' => 1,
            ]);
        }

        return $vend->fresh();
    }

    private function campaign(int $operatorId = 1, array $overrides = []): CashBackCampaign
    {
        return CashBackCampaign::create(array_merge([
            'name' => 'Cash Back', 'operator_id' => $operatorId, 'is_active' => true, 'is_redeem_enabled' => true,
            'reward_type' => 'percent', 'percent' => 8, 'fixed_cents' => 100, 'expiry_days' => 5, 'wait_minutes' => 10,
        ], $overrides));
    }

    private function trade(Vend $vend, string $orderId, array $extra): ?VendTransaction
    {
        app(VendTransactionService::class)->create($vend->fresh(), array_merge([
            'ORDRID' => $orderId, 'PAY_TYPE' => 1, 'TIME' => now()->format('Y-m-d H:i:s'), 'SErr' => 0, 'SId' => 11,
            'Price' => '20.00', 'TXN_SRC' => 1,
            'transf_info' => [['SId' => 11, 'SErr' => 0, 'Price' => 2000]],
        ], $extra));

        return VendTransaction::withoutGlobalScopes()->where('order_id', $orderId)->first();
    }

    /** The code and sale minute a board puts in the TRADE's CB for a sale at MMddHHmm 2026 on `$vend` (Brian 2026-12-11). */
    private function cb(Vend $vend, string $mdHi): array
    {
        $t = '2026'.$mdHi;

        return ['code' => CashBackCode::for($vend->id, Carbon::createFromFormat('YmdHi', $t, 'Asia/Singapore')), 't' => $t];
    }

    private function signed(string $method, string $path, array $body = [])
    {
        $raw = $body === [] ? '' : json_encode($body);
        $ts = (string) time();
        $sig = VerifyDeviceSignature::sign('123456789110138A', $method, $path, $ts, $raw);

        return $this->call($method, $path, [], [], [], [
            'HTTP_X_DEVICE_TIMESTAMP' => $ts,
            'HTTP_X_DEVICE_SIGNATURE' => $sig,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $raw);
    }

    /** An earned code: sale at `$saleLocal` (Singapore) on `$vend`. */
    private function code(Vend $vend, string $saleLocal = '2026-12-08 13:30:00', array $overrides = []): CashBack
    {
        $at = Carbon::parse($saleLocal, 'Asia/Singapore');

        return CashBack::create(array_merge([
            'operator_id' => (int) $vend->operator_id, 'cash_back_campaign_id' => CashBackCampaign::query()->value('id'),
            'vend_id' => $vend->id, 'order_id' => 'O'.uniqid(), 'code' => CashBackCode::for($vend->id, $at),
            'amount_cents' => 160, 'balance_cents' => 160, 'paid_cents' => 2000, 'pay_rail' => 'card',
            'earned_at' => $at, 'usable_from' => $at->copy()->addMinutes(10),
            'expires_at' => Carbon::parse('2026-12-13 23:59:59', 'Asia/Singapore'), 'status' => 'active',
        ], $overrides));
    }

    public function test_the_reward_rule_and_the_code_shape(): void
    {
        $percent = new CashBackCampaign(['reward_type' => 'percent', 'percent' => 8]);
        $this->assertSame(160, $percent->rewardFor(2000));
        $this->assertSame(0, $percent->rewardFor(0));
        $this->assertSame(51, (new CashBackCampaign(['reward_type' => 'percent', 'percent' => 5]))->rewardFor(1010)); // 50.5 → 51
        $this->assertSame(100, (new CashBackCampaign(['reward_type' => 'percent', 'percent' => 8, 'max_cents' => 100]))->rewardFor(2000));
        $fixed = new CashBackCampaign(['reward_type' => 'fixed', 'fixed_cents' => 100, 'min_spend_cents' => 50]);
        $this->assertSame(100, $fixed->rewardFor(2000));
        $this->assertSame(80, $fixed->rewardFor(80)); // never more than paid
        $this->assertSame(0, $fixed->rewardFor(40)); // under the minimum spend

        // Decision 2: what the screen showed stands while sane, else mark1's figure.
        $issuer = app(CashBackIssuer::class);
        $this->assertSame(160, $issuer->settle(160, 120, 2000, null));
        $this->assertSame(160, $issuer->settle(1200, 160, 2000, null)); // over half of what was paid
        $this->assertSame(100, $issuer->settle(150, 100, 2000, 100)); // over the cap
        $this->assertSame(160, $issuer->settle(0, 160, 2000, null));

        // 6 characters (Brian 2026-12-11): a keyed shuffle of the machine and its sale minute. The same vector as the
        // board's Java test, so the two sides make the same code.
        $key = '000102030405060708090a0b0c0d0e0f';
        $this->assertSame('kkkr5q', CashBackCode::for(1357, Carbon::parse('2026-12-11 15:13:40', 'Asia/Singapore'), $key));
        $this->assertSame('1g3e4y', CashBackCode::for(1357, Carbon::parse('2026-12-11 15:14', 'Asia/Singapore'), $key));
        $this->assertSame('gcyefx', CashBackCode::for(1358, Carbon::parse('2026-12-11 15:13', 'Asia/Singapore'), $key));
        // 91 days later the same minute of the cycle comes round: the same code, long after the first one expired.
        $this->assertSame('kkkr5q', CashBackCode::for(1357, Carbon::parse('2026-12-11 15:13', 'Asia/Singapore')->addMinutes(131072), $key));
        $this->assertSame(1357, CashBackCode::machineNo(1357));
        $this->assertNull(CashBackCode::machineNo(8192));
        // One-to-one: a day of every minute on two machines gives no code twice.
        $seen = [];
        foreach ([1, 8191] as $machine) {
            for ($m = 0; $m < 1440; $m++) {
                $seen[CashBackCode::for($machine, Carbon::parse('2026-12-11 00:00', 'UTC')->addMinutes($m), $key)] = true;
            }
        }
        $this->assertCount(2880, $seen);
        // What the customer types: case-blind, spaces gone, i / l read as 1, o as 0.
        $this->assertSame('kkkr5q', CashBackCode::clean('KKK R5Q'));
        $this->assertSame('KKKR5Q', \App\Models\CashBack::grouped('kkkr5q')); // capitals, no space, like vouchers
        $this->assertSame('1100ab', CashBackCode::clean('Il-O0ab'));
        $this->assertTrue(CashBackCode::isShape('kkkr5q'));
        $this->assertFalse(CashBackCode::isShape('kkkr5u')); // u is never used
        $this->assertFalse(CashBackCode::isShape('kkkr5'));
        // A voucher code that could pass for one is a clash; 5 or 7+ characters, or a u, is not.
        $this->assertTrue(CashBackCode::isVoucherClash('HAPPY8'));
        $this->assertTrue(CashBackCode::isVoucherClash('DJGIFT')); // i reads as 1
        $this->assertFalse(CashBackCode::isVoucherClash('HAPPYU'));
        $this->assertFalse(CashBackCode::isVoucherClash('XMAS2026'));
        $this->assertFalse(CashBackCode::isVoucherClash('SAVE5'));
        $this->assertFalse(CashBackCode::isVoucherClash('AB-123'));
        $this->assertSame('2026-12-11 15:13', CashBackCode::saleTime('202612111513', 'Asia/Singapore')->format('Y-m-d H:i'));
        $this->assertNull(CashBackCode::saleTime('202613111513', 'Asia/Singapore'));
        $this->assertNull(CashBackCode::saleTime('1210151313', 'Asia/Singapore'));
    }

    public function test_a_card_trade_earns_one_code_once(): void
    {
        $this->operator(1, 'HIPL');
        $vend = $this->vending(2245);
        $this->campaign();

        $cb = [...$this->cb($vend, '12081330'), 'cents' => 160, 'cfg' => '20261208093000'];
        $sale = $this->trade($vend, 'E1', ['CB' => $cb]);
        $this->trade($vend, 'E1', ['CB' => $cb]); // the outbox delivering it again

        $this->assertSame(1, CashBack::count());
        $row = CashBack::firstOrFail();
        $this->assertSame('active', $row->status);
        $this->assertSame(160, $row->amount_cents);
        $this->assertSame(160, $row->balance_cents);
        $this->assertSame(2000, $row->paid_cents);
        $this->assertSame('card', $row->pay_rail);
        $this->assertSame($sale->id, (int) $row->vend_transaction_id);
        $this->assertSame('2026-12-08 13:40:00', $row->usable_from->copy()->setTimezone('Asia/Singapore')->format('Y-m-d H:i:s'));
        // 8 Dec + 5 days = the end of 13 Dec, Singapore (the board prints "Use by 13 Dec").
        $this->assertSame('2026-12-13 23:59:59', $row->expires_at->copy()->setTimezone('Asia/Singapore')->format('Y-m-d H:i:s'));
        $this->assertSame(['id' => $row->id, 'code' => $row->code, 'cents' => 160, 'status' => 'active'], $sale->fresh()->meta_json['cash_back']['earned']);
    }

    /** Audit 2026-12-12: a machine whose operator has no Cash Back settings cannot spend another operator's code. */
    public function test_a_machine_with_no_cash_back_settings_spends_no_code(): void
    {
        $this->operator(1, 'HIPL');
        $this->operator(5, 'OTHER');
        $vend = $this->vending(2245);
        $outsider = $this->vending(2299, 5);
        $this->campaign();
        $a = $this->code($vend);
        $this->trade($outsider, 'F1', ['CBR' => ['id' => $a->id, 'token' => '', 'used' => 100, 'lost' => 0]]);
        $this->assertSame('active', $a->fresh()->status);
        $this->assertSame(0, (int) $a->fresh()->used_cents);
    }

    /** Audit 2026-12-12: a board with stale settings cannot earn once mark1 says this machine may not. */
    public function test_mark1_refuses_a_code_its_own_switches_forbid(): void
    {
        $this->operator(1, 'HIPL');
        $vend = $this->vending(2245);
        $campaign = $this->campaign();

        config(['cash_back.only_vends' => ['2031']]);
        $this->trade($vend, 'S1', ['CB' => [...$this->cb($vend, '12081330'), 'cents' => 160]]);
        $this->assertSame(0, CashBack::count());

        config(['cash_back.only_vends' => []]);
        $campaign->update(['is_active' => false]);
        $this->trade($vend, 'S2', ['CB' => [...$this->cb($vend, '12081331'), 'cents' => 160]]);
        $this->assertSame(0, CashBack::count());

        $campaign->update(['is_active' => true, 'excluded_vend_ids' => [$vend->id]]);
        $this->trade($vend, 'S3', ['CB' => [...$this->cb($vend, '12081332'), 'cents' => 160]]);
        $this->assertSame(0, CashBack::count());

        $campaign->update(['excluded_vend_ids' => []]);
        $this->trade($vend, 'S4', ['CB' => [...$this->cb($vend, '12081333'), 'cents' => 160]]);
        $this->assertSame(1, CashBack::count());
    }

    /** Brian 2026-12-12: Happy Hour items earn no Cash Back; a basket earns on its other items only. */
    public function test_happy_hour_items_earn_no_cash_back(): void
    {
        $this->operator(1, 'HIPL');
        $vend = $this->vending(2245);
        $campaign = $this->campaign(); // 8%
        $issuer = app(CashBackIssuer::class);

        // A single Happy Hour item: nothing, whatever the board showed.
        $single = $this->trade($vend, 'HH1', []);
        DB::table('vend_transactions')->where('id', $single->id)->update(['happy_hour_slot_id' => 991]);
        $this->assertSame(2000, $issuer->happyHourCents($single));
        $this->assertNull($issuer->earn($vend, $single, [...$this->cb($vend, '12121100'), 'cents' => 160], false));

        // A basket of $5.00: one Happy Hour unit at $1.50, one other item at $3.50 -> 8% of $3.50 = 28 cents.
        $basket = $this->trade($vend, 'HH2', [
            'Price' => '5.00', 'SId' => 0,
            'transf_info' => [['SId' => 11, 'SErr' => 0, 'Price' => 150], ['SId' => 12, 'SErr' => 0, 'Price' => 350]],
        ]);
        $this->assertSame(1, (int) $basket->is_multiple);
        $items = DB::table('vend_transaction_items')->where('vend_transaction_id', $basket->id)->orderBy('id')->get(['id']);
        DB::table('vend_transaction_items')->where('id', $items[0]->id)->update(['happy_hour_slot_id' => 991, 'unit_price_amount' => 150]);
        DB::table('vend_transaction_items')->where('id', $items[1]->id)->update(['unit_price_amount' => 350]);
        $this->assertSame(150, $issuer->happyHourCents($basket));
        // An older board that counted the whole $5.00 (40 cents) is held to the other items' figure.
        $row = $issuer->earn($vend, $basket, [...$this->cb($vend, '12121101'), 'cents' => 40], false);
        $this->assertSame(28, $row->amount_cents);
        $this->assertSame($campaign->rewardFor(350), $row->amount_cents);

        // No Happy Hour in the sale: unchanged.
        $plain = $this->trade($vend, 'HH3', []);
        $this->assertSame(0, $issuer->happyHourCents($plain));
        $this->assertSame(160, $issuer->earn($vend, $plain, [...$this->cb($vend, '12121102'), 'cents' => 160], false)->amount_cents);

        // A basket with a Happy Hour item and a Cash Back code off: its items no longer add up to what was paid, so mark1
        // keeps the item at its full price; the board's `hh` (what its cart charged for Happy Hour) is used instead.
        // $3.00 list / $1.50 promo + $3.50 item - $1.00 code = $4.00 paid; earns on 400 - 150 = 250 -> 8% = 20 cents.
        $discounted = $this->trade($vend, 'HH5', [
            'Price' => '4.00', 'SId' => 0,
            'transf_info' => [['SId' => 11, 'SErr' => 0, 'Price' => 300], ['SId' => 12, 'SErr' => 0, 'Price' => 350]],
        ]);
        $di = DB::table('vend_transaction_items')->where('vend_transaction_id', $discounted->id)->orderBy('id')->get(['id']);
        DB::table('vend_transaction_items')->where('id', $di[0]->id)->update(['happy_hour_slot_id' => 991, 'unit_price_amount' => 300]);
        DB::table('vend_transaction_items')->where('id', $di[1]->id)->update(['unit_price_amount' => 350]);
        $this->assertSame(300, $issuer->happyHourCents($discounted));
        $this->assertSame(150, $issuer->happyHourCentsFor($discounted, ['hh' => 150], 400));
        $this->assertSame(300, $issuer->happyHourCentsFor($discounted, ['hh' => 0], 400), 'a board saying 0 for a tagged sale is overruled');
        $this->assertSame(300, $issuer->happyHourCentsFor($discounted, [], 400), 'an older board: mark1\'s own figure');
        $this->assertSame(20, $issuer->earn($vend, $discounted, [...$this->cb($vend, '12121104'), 'cents' => 20, 'hh' => 150], true)->amount_cents);

        // Brian 2026-12-12: an order that spent a Cash Back code earns too, on what was paid after it ($20.00 here).
        $afterSpend = $this->trade($vend, 'HH4', []);
        $this->assertSame(160, $issuer->earn($vend, $afterSpend, [...$this->cb($vend, '12121103'), 'cents' => 160], true)->amount_cents);
    }

    public function test_cash_a_foreign_code_a_wrong_amount_and_a_wrong_clock(): void
    {
        $this->operator(1, 'HIPL');
        $vend = $this->vending(2245);
        $this->campaign();

        // Cash earns nothing.
        $this->trade($vend, 'C1', ['PAY_TYPE' => 3, 'CB' => [...$this->cb($vend, '12081330'), 'cents' => 160]]);
        // A code that is not this machine's.
        $this->trade($vend, 'C2', ['CB' => ['code' => 'zzzzzz', 't' => '202612081331', 'cents' => 160]]);
        $this->assertSame(0, CashBack::count());

        // Shown more than half of what was paid: cut to mark1's 8%.
        $this->trade($vend, 'C3', ['CB' => [...$this->cb($vend, '12081332'), 'cents' => 1500]]);
        $this->assertSame(160, CashBack::where('order_id', 'C3')->value('amount_cents'));

        // A board clock two days ahead (read as last year), or months back: written voided so staff can still find it.
        $this->trade($vend, 'C4', ['CB' => [...$this->cb($vend, '12101330'), 'cents' => 160]]);
        $this->trade($vend, 'C5', ['CB' => [...$this->cb($vend, '09011330'), 'cents' => 160]]);
        $this->assertSame('voided', CashBack::where('order_id', 'C4')->value('status'));
        $this->assertSame('voided', CashBack::where('order_id', 'C5')->value('status'));

        // Two orders, one code: the board moves a second sale in a minute to the next free minute, so a clash is a
        // board fault: the first order keeps the code, the second earns nothing.
        $this->trade($vend, 'C6', ['CB' => [...$this->cb($vend, '12081340'), 'cents' => 160]]);
        $this->trade($vend, 'C7', ['CB' => [...$this->cb($vend, '12081340'), 'cents' => 160]]);
        $this->assertSame(1, CashBack::where('code', $this->cb($vend, '12081340')['code'])->count());
        $this->assertSame('C6', CashBack::where('code', $this->cb($vend, '12081340')['code'])->value('order_id'));
    }

    public function test_lookup_answers_and_five_wrong_codes_lock_the_machine(): void
    {
        $this->operator(1, 'HIPL');
        $vend = $this->vending(2245);
        $other = $this->vending(2246);
        $this->campaign();

        $ok = $this->code($vend);
        $soon = $this->code($vend, '2026-12-08 13:55:00');
        $old = $this->code($vend, '2026-12-01 10:00:00', ['expires_at' => Carbon::parse('2026-12-06 23:59:59', 'Asia/Singapore')]);
        $used = $this->code($vend, '2026-12-08 12:00:00', ['status' => 'redeemed', 'balance_cents' => 0]);
        $held = $this->code($vend, '2026-12-08 11:00:00', ['status' => 'reserved', 'reserved_vend_id' => $other->id, 'reserved_token' => 'T', 'reserved_until' => now()->addMinutes(10)]);

        $path = '/api/v1/vends/2245/cash-backs/lookup';
        $this->signed('POST', $path, ['code' => $ok->code])->assertOk()
            ->assertJsonPath('cash_back.id', $ok->id)->assertJsonPath('cash_back.amount_cents', 160)
            ->assertJsonPath('cash_back.expires_on', '2026-12-13');
        $this->signed('POST', $path, ['code' => $soon->code])->assertStatus(422)
            ->assertJsonPath('error', 'too_soon')->assertJsonPath('usable_from', '2026-12-08 14:05:00');
        $this->signed('POST', $path, ['code' => $old->code])->assertStatus(422)
            ->assertJsonPath('error', 'expired')->assertJsonPath('expired_on', '2026-12-06');
        $this->signed('POST', $path, ['code' => $used->code])->assertStatus(422)->assertJsonPath('error', 'used');
        $this->signed('POST', $path, ['code' => $held->code])->assertStatus(422)->assertJsonPath('error', 'in_use');

        // Four wrong guesses answer not found; the fifth locks the field for 10 minutes, good codes included.
        foreach (range(1, 4) as $i) {
            $this->signed('POST', $path, ['code' => 'zzzzz'.$i])->assertStatus(422)->assertJsonPath('error', 'not_found');
        }
        $this->signed('POST', $path, ['code' => 'zzzzz9'])->assertStatus(429)->assertJsonPath('error', 'locked');
        $this->signed('POST', $path, ['code' => $ok->code])->assertStatus(429)->assertJsonPath('error', 'locked');
        // Another machine is not locked.
        $this->signed('POST', '/api/v1/vends/2246/cash-backs/lookup', ['code' => $ok->code])->assertOk();

        Carbon::setTestNow(now()->addMinutes(11));
        $this->signed('POST', $path, ['code' => $ok->code])->assertOk();
    }

    public function test_the_board_and_the_switches_gate_the_api(): void
    {
        $this->operator(1, 'HIPL');
        $this->vending(2245);
        $this->vending(2301, 1, 330); // below the gate
        $campaign = $this->campaign();

        $this->signed('GET', '/api/v1/vends/2245/cash-back')->assertOk()
            ->assertJsonPath('earn', true)->assertJsonPath('redeem', true)->assertJsonPath('percent', 8)
            ->assertJsonPath('expiry_days', 5)->assertJsonPath('wait_minutes', 10)
            ->assertJsonPath('machine_no', (int) Vend::where('code', '2245')->value('id'))
            ->assertJsonPath('expiry_days_2', 0)->assertJsonPath('code_key', CashBackCode::key());
        $this->signed('GET', '/api/v1/vends/2301/cash-back')->assertOk()->assertJsonPath('earn', false)->assertJsonPath('redeem', false);
        $this->signed('POST', '/api/v1/vends/2301/cash-backs/lookup', ['code' => 'abcdef'])->assertStatus(422)->assertJsonPath('error', 'not_available');

        // Earning off keeps redeeming on (issued codes still work).
        $campaign->update(['is_active' => false]);
        $this->signed('GET', '/api/v1/vends/2245/cash-back')->assertJsonPath('earn', false)->assertJsonPath('redeem', true);

        // Unsigned is refused.
        $this->getJson('/api/v1/vends/2245/cash-back')->assertStatus(401);
    }

    public function test_the_trial_list_keeps_every_other_machine_out(): void
    {
        $this->operator(1, 'HIPL');
        $this->vending(2245);
        $this->vending(2246);
        $this->campaign();
        config(['cash_back.only_vends' => ['2246', '2031']]);

        $this->signed('GET', '/api/v1/vends/2245/cash-back')->assertOk()->assertJsonPath('earn', false)->assertJsonPath('redeem', false);
        $this->signed('POST', '/api/v1/vends/2245/cash-backs/lookup', ['code' => 'abcdef'])->assertStatus(422)->assertJsonPath('error', 'not_available');
        $this->signed('GET', '/api/v1/vends/2246/cash-back')->assertOk()->assertJsonPath('earn', true)->assertJsonPath('redeem', true);
        $this->assertStringContainsString('trial list', (string) CashBackProgram::boardReason(Vend::where('code', '2245')->first()));

        config(['cash_back.only_vends' => []]);
        $this->signed('GET', '/api/v1/vends/2245/cash-back')->assertJsonPath('earn', true);
    }

    public function test_cash_back_is_switched_on_per_operator_on_operator_edit(): void
    {
        // Brian, 2026-12-12: "in the operator edit page ... a toggle to enable the cashback or not". Off = no earning,
        // no spending, whatever settings cover it; the HIPL group's own operators included.
        $this->operator(1, 'HIPL');
        $this->operator(27, 'HIMD');
        $this->operator(46, 'XO', false);
        $this->operator(90, 'ARK');
        $this->seed(RolePermissionSyncSeeder::class);
        $this->vending(2245);
        $this->vending(3001, 27);
        $this->vending(3002, 46);
        $this->vending(3003, 90);
        $campaign = $this->campaign(1);

        $this->signed('GET', '/api/v1/vends/2245/cash-back')->assertJsonPath('earn', true)->assertJsonPath('redeem', true);
        $this->signed('GET', '/api/v1/vends/3001/cash-back')->assertJsonPath('earn', true)->assertJsonPath('redeem', true);
        $this->signed('GET', '/api/v1/vends/3002/cash-back')->assertJsonPath('earn', false)->assertJsonPath('redeem', false);
        $this->signed('POST', '/api/v1/vends/3002/cash-backs/lookup', ['code' => 'abcdef'])->assertStatus(422)->assertJsonPath('error', 'not_available');
        // Outside the group with no settings of its own: nothing, even switched on.
        $this->signed('GET', '/api/v1/vends/3003/cash-back')->assertJsonPath('earn', false)->assertJsonPath('redeem', false);
        $this->assertSame([1, 27], app(CashBackProgram::class)->redeemableOperatorIds($campaign));

        $admin = User::factory()->create(['operator_id' => 1]);
        $admin->assignRole('admin');
        $this->actingAs($admin);
        $this->get('/operators/46/edit')->assertInertia(fn ($page) => $page
            ->where('cashBack.enabled', false)->where('cashBack.machines', 1)->where('cashBack.has_settings', true));
        $this->get('/operators/90/edit')->assertInertia(fn ($page) => $page->where('cashBack.has_settings', false));
        $this->get('/cash-backs')->assertInertia(fn ($page) => $page
            ->where('operatorSwitches', fn ($ops) => collect($ops)->firstWhere('id', 46)['on'] === false)
            ->where('machines', fn ($ms) => ! collect($ms)->contains('name', '3002')));

        $this->postJson('/operators/46/cash-back', ['enabled' => true])->assertOk()
            ->assertJsonPath('cashBack.enabled', true)->assertJsonPath('cashBack.ready', 1);
        $this->signed('GET', '/api/v1/vends/3002/cash-back')->assertJsonPath('earn', true);
        $this->runPacedNudges();
        Queue::assertPushed(\App\Jobs\Vend\SendMachineNudge::class, fn ($job) => $job->kind === MachineNudgePacer::CASH_BACK);

        $this->postJson('/operators/27/cash-back', ['enabled' => false])->assertOk()->assertJsonPath('cashBack.enabled', false);
        $this->signed('GET', '/api/v1/vends/3001/cash-back')->assertJsonPath('earn', false)->assertJsonPath('redeem', false);

        // An operator's own admin cannot switch it (HappyIce admins only).
        $opAdmin = User::factory()->create(['operator_id' => 46]);
        $opAdmin->assignRole('operator_admin');
        $this->actingAs($opAdmin)->postJson('/operators/46/cash-back', ['enabled' => false])->assertForbidden();
        $this->assertTrue((bool) Operator::withoutGlobalScopes()->find(46)->is_cash_back_enabled);
    }

    public function test_reserve_and_release_hold_one_code_for_one_machine(): void
    {
        $this->operator(1, 'HIPL');
        $vend = $this->vending(2245);
        $this->vending(2246);
        $this->campaign();
        $cb = $this->code($vend);

        $token = $this->signed('POST', "/api/v1/vends/2245/cash-backs/{$cb->id}/reserve", ['code' => $cb->code])
            ->assertOk()->json('token');
        $this->assertSame('reserved', $cb->fresh()->status);
        // The same machine asking again keeps it (customer pressed Use twice).
        $this->signed('POST', "/api/v1/vends/2245/cash-backs/{$cb->id}/reserve", ['code' => $cb->code])->assertOk();
        $token = $cb->fresh()->reserved_token;
        // Another machine cannot take it.
        $this->signed('POST', "/api/v1/vends/2246/cash-backs/{$cb->id}/reserve", ['code' => $cb->code])->assertStatus(409)->assertJsonPath('error', 'in_use');

        $this->signed('POST', "/api/v1/vends/2245/cash-backs/{$cb->id}/release", ['token' => 'wrong'])->assertJsonPath('ok', false);
        $this->signed('POST', "/api/v1/vends/2245/cash-backs/{$cb->id}/release", ['token' => $token])->assertJsonPath('ok', true);
        $this->assertSame('active', $cb->fresh()->status);
    }

    public function test_a_spending_trade_redeems_or_gives_the_code_back(): void
    {
        $this->operator(1, 'HIPL');
        $vend = $this->vending(2245);
        $this->campaign();

        // All dropped: redeemed, $1.60 code on a $1.00 cart = used 100, lost 60. Nothing paid after it (a cash $0.00), so nothing earned.
        $a = $this->code($vend, '2026-12-08 13:00:00', ['status' => 'reserved', 'reserved_vend_id' => $vend->id, 'reserved_token' => 'TA', 'reserved_until' => now()->addMinutes(10)]);
        $sale = $this->trade($vend, 'S1', ['PAY_TYPE' => 10, 'Price' => '0.00', 'transf_info' => [['SId' => 11, 'SErr' => 0, 'Price' => 0]],
            'CBR' => ['id' => $a->id, 'token' => 'TA', 'used' => 100, 'lost' => 60],
            'CB' => [...$this->cb($vend, '12081359'), 'cents' => 8]]);
        $a->refresh();
        $this->assertSame('redeemed', $a->status);
        $this->assertSame(100, $a->used_cents);
        $this->assertSame(60, $a->forfeited_cents);
        $this->assertSame(0, $a->balance_cents);
        $this->assertSame('redeemed', $sale->fresh()->meta_json['cash_back']['spent']['outcome']);
        // Sales Transactions' badge reads it from the row (Brian, 2026-12-08).
        $badge = (new \App\Http\Resources\VendTransactionResource($sale->fresh()))->resolve(request())['cash_back_spent'];
        $this->assertEquals(['id' => $a->id, 'used' => 100, 'lost' => 60, 'outcome' => 'redeemed'],
            array_intersect_key($badge, array_flip(['id', 'used', 'lost', 'outcome'])));
        $this->assertSame($a->code, $badge['code']);
        $this->assertSame(0, CashBack::where('order_id', 'S1')->count());
        // The same TRADE again changes nothing.
        $this->trade($vend, 'S1', ['PAY_TYPE' => 10, 'Price' => '0.00', 'transf_info' => [['SId' => 11, 'SErr' => 0, 'Price' => 0]],
            'CBR' => ['id' => $a->id, 'token' => 'TA', 'used' => 100, 'lost' => 60]]);
        $this->assertSame(100, $a->fresh()->used_cents);

        // Nothing dropped: as if never spent, same use-by date.
        $b = $this->code($vend, '2026-12-08 12:00:00', ['status' => 'reserved', 'reserved_vend_id' => $vend->id, 'reserved_token' => 'TB', 'reserved_until' => now()->addMinutes(10)]);
        $this->trade($vend, 'S2', ['PAY_TYPE' => 10, 'Price' => '0.00', 'SErr' => 7, 'transf_info' => [['SId' => 11, 'SErr' => 7, 'Price' => 0]],
            'CBR' => ['id' => $b->id, 'token' => 'TB', 'used' => 160, 'lost' => 0]]);
        $b->refresh();
        $this->assertSame('active', $b->status);
        $this->assertSame(160, $b->balance_cents);
        $this->assertSame(0, (int) $b->used_cents);
        $this->assertSame('S2', $b->last_failed_order_id);
        $this->assertNotNull($b->restored_at);
        $this->assertSame('2026-12-13', $b->expires_at->copy()->setTimezone('Asia/Singapore')->format('Y-m-d'));

        // A failed order whose code ran out meanwhile gets one real chance: the end of tomorrow.
        $c = $this->code($vend, '2026-12-03 09:00:00', ['status' => 'reserved', 'reserved_vend_id' => $vend->id, 'reserved_token' => 'TC',
            'reserved_until' => now()->addMinutes(10), 'expires_at' => now()->subMinute()]);
        $this->trade($vend, 'S3', ['PAY_TYPE' => 10, 'Price' => '0.00', 'SErr' => 7, 'transf_info' => [['SId' => 11, 'SErr' => 7, 'Price' => 0]],
            'CBR' => ['id' => $c->id, 'token' => 'TC', 'used' => 160, 'lost' => 0]]);
        $this->assertSame('2026-12-09 23:59:59', $c->fresh()->expires_at->copy()->setTimezone('Asia/Singapore')->format('Y-m-d H:i:s'));

        // Decision 6: $3.20 basket, $1.60 Cash Back, one $1.60 line failed → the code is back at $0.80.
        $d = $this->code($vend, '2026-12-08 11:00:00', ['status' => 'reserved', 'reserved_vend_id' => $vend->id, 'reserved_token' => 'TD', 'reserved_until' => now()->addMinutes(10)]);
        $this->trade($vend, 'S4', ['Price' => '1.60', 'SErr' => 0, 'transf_info' => [
            ['SId' => 11, 'SErr' => 0, 'Price' => 160], ['SId' => 21, 'SErr' => 7, 'Price' => 160],
        ], 'CBR' => ['id' => $d->id, 'token' => 'TD', 'used' => 160, 'lost' => 0]]);
        $d->refresh();
        $this->assertSame('active', $d->status);
        $this->assertSame(80, $d->balance_cents);
        $this->assertSame(80, $d->used_cents);
        $this->assertSame('S4', $d->last_failed_order_id);
    }

    public function test_a_trade_cannot_spend_a_code_another_machine_holds_now(): void
    {
        $this->operator(1, 'HIPL');
        $vend = $this->vending(2245);
        $other = $this->vending(2246);
        $this->campaign();
        $cb = $this->code($vend, '2026-12-08 13:00:00', ['status' => 'reserved', 'reserved_vend_id' => $other->id, 'reserved_token' => 'NEW', 'reserved_until' => now()->addMinutes(10)]);

        $sale = $this->trade($vend, 'X1', ['PAY_TYPE' => 10, 'Price' => '0.00', 'transf_info' => [['SId' => 11, 'SErr' => 0, 'Price' => 0]],
            'CBR' => ['id' => $cb->id, 'token' => 'OLD', 'used' => 160, 'lost' => 0]]);
        $this->assertSame('conflict', $sale->fresh()->meta_json['cash_back']['spent']['outcome']);
        $this->assertSame('reserved', $cb->fresh()->status);
        $this->assertSame('NEW', $cb->fresh()->reserved_token);
    }

    public function test_one_program_per_operator_and_the_voucher_code_shape(): void
    {
        $this->operator(1, 'HIPL');
        $this->seed(RolePermissionSyncSeeder::class);
        $this->vending(2245);
        $user = User::factory()->create(['operator_id' => 1]);
        $user->assignRole('admin');
        $this->actingAs($user);

        $settings = [
            'name' => 'Cash Back', 'is_active' => true, 'is_redeem_enabled' => true, 'reward_type' => 'percent', 'percent' => 8,
            'expiry_days' => 5, 'wait_minutes' => 10, 'excluded_vend_ids' => [],
        ];
        PrepaidVoucherCampaign::create(['name' => 'Next visit', 'operator_id' => 1, 'is_active' => true, 'is_redeem_enabled' => true,
            'discount_pct' => 10, 'price_step_cents' => 10, 'expiry_days' => 1, 'offer_seconds' => 20]);
        $this->post('/cash-backs/settings', $settings)->assertSessionHasErrors('is_active');
        $this->assertSame(0, CashBackCampaign::count());

        PrepaidVoucherCampaign::query()->update(['is_active' => false]);
        $this->post('/cash-backs/settings', $settings)->assertSessionHasNoErrors();
        $this->assertTrue(CashBackCampaign::where('operator_id', 1)->value('is_active'));

        // And the other way round: the voucher cannot be switched on while Cash Back earns.
        $this->post('/prepaid-vouchers/settings', [
            'name' => 'Next visit', 'is_active' => true, 'is_redeem_enabled' => true, 'is_card_enabled' => false, 'discount_pct' => 10,
            'price_step_cents' => 10, 'expiry_days' => 1, 'offer_seconds' => 20, 'excluded_product_ids' => [], 'excluded_vend_ids' => [],
        ])->assertSessionHasErrors('is_active');

        // A normal voucher code of the Cash Back shape is refused; letters are fine.
        $this->post('/vouchers/store', ['code' => 'HAPPY9', 'date_from' => '2026-12-08', 'date_to' => '2026-12-31'])
            ->assertSessionHasErrors('code');
        $this->post('/vouchers/store', ['code' => 'XMAS2026', 'date_from' => '2026-12-08', 'date_to' => '2026-12-31'])
            ->assertSessionDoesntHaveErrors('code');
    }

    /** Brian 2026-12-12: a single item that did not drop earns a void code; the code cannot be used. */
    public function test_a_single_item_that_did_not_drop_earns_a_void_code(): void
    {
        $this->operator(1, 'HIPL');
        $vend = $this->vending(2245);
        $this->campaign();

        $sale = $this->trade($vend, 'N1', ['SErr' => 7, 'transf_info' => [['SId' => 11, 'SErr' => 7, 'Price' => 2000]],
            'CB' => [...$this->cb($vend, '12081330'), 'cents' => 160]]);
        $row = CashBack::where('order_id', 'N1')->firstOrFail();
        $this->assertSame('voided', $row->status);
        $this->assertSame(0, $row->balance_cents);
        $this->assertSame('No item dropped', $row->void_reason);
        $this->assertSame('voided', $sale->fresh()->meta_json['cash_back']['earned']['status']);
        $this->signed('POST', '/api/v1/vends/2245/cash-backs/lookup', ['code' => $row->code])->assertStatus(422);
    }

    /** Brian 2026-12-12: a basket that dropped in part earns on what dropped; nothing dropped = void. */
    public function test_a_basket_earns_on_what_dropped_only(): void
    {
        $this->operator(1, 'HIPL');
        $vend = $this->vending(2245);
        $this->campaign(); // 8%

        // $4.00 paid for two $2.00 items, one did not drop: the screen's $0.32 becomes $0.16.
        $sale = $this->trade($vend, 'P1', ['Price' => '4.00', 'transf_info' => [
            ['SId' => 11, 'SErr' => 0, 'Price' => 200], ['SId' => 21, 'SErr' => 7, 'Price' => 200],
        ], 'CB' => [...$this->cb($vend, '12081330'), 'cents' => 32]]);
        $row = CashBack::where('order_id', 'P1')->firstOrFail();
        $this->assertSame('active', $row->status);
        $this->assertSame(16, $row->amount_cents);
        $this->assertSame(16, $row->balance_cents);
        $earned = $sale->fresh()->meta_json['cash_back']['earned'];
        $this->assertSame(16, $earned['cents']);
        $this->assertSame(32, $earned['full']);

        // Nothing in the basket dropped: void.
        $this->trade($vend, 'P2', ['Price' => '4.00', 'transf_info' => [
            ['SId' => 11, 'SErr' => 7, 'Price' => 200], ['SId' => 21, 'SErr' => 7, 'Price' => 200],
        ], 'CB' => [...$this->cb($vend, '12081331'), 'cents' => 32]]);
        $this->assertSame('voided', CashBack::where('order_id', 'P2')->value('status'));

        // A refund of a basket that dropped in part leaves its reduced code alone.
        app(CashBackSales::class)->voidForRefundedSale($sale->fresh(), 'omise_manual');
        $this->assertSame('active', $row->fresh()->status);
    }

    /** Brian 2026-12-12: the sale that spent a code shows the code, its value and the order that earned it. */
    public function test_a_spending_sale_names_the_code_and_the_order_that_earned_it(): void
    {
        $this->operator(1, 'HIPL');
        $vend = $this->vending(2245);
        $this->campaign();
        $a = $this->code($vend, '2026-12-08 13:00:00', ['order_id' => 'ORIGIN1', 'status' => 'reserved', 'reserved_vend_id' => $vend->id,
            'reserved_token' => 'TA', 'reserved_until' => now()->addMinutes(10)]);
        $sale = $this->trade($vend, 'U1', ['Price' => '18.40', 'CBR' => ['id' => $a->id, 'token' => 'TA', 'used' => 160, 'lost' => 0]]);

        $spent = (new \App\Http\Resources\VendTransactionResource($sale->fresh()))->resolve(request())['cash_back_spent'];
        $this->assertSame($a->code, $spent['code']);
        $this->assertSame('ORIGIN1', $spent['from_order']);
        $this->assertSame((int) $a->amount_cents, $spent['earned_cents']);
        $this->assertSame(160, $spent['used']);
        $this->assertNotEmpty($spent['from_vend']);
        $this->assertSame('2245', $spent['from_vend_code']);
        $this->assertSame('2026-12-08', $spent['from_date']);
    }

    /** Brian 2026-12-12: the order that earned a code shows where it was used (both ways clickable). */
    public function test_the_earning_sale_shows_where_its_code_was_used(): void
    {
        $this->operator(1, 'HIPL');
        $vend = $this->vending(2245);
        $this->campaign();
        $earning = $this->trade($vend, 'E7', ['CB' => [...$this->cb($vend, '12081330'), 'cents' => 160]]);
        $code = CashBack::where('order_id', 'E7')->firstOrFail();
        $code->forceFill(['status' => 'reserved', 'reserved_vend_id' => $vend->id, 'reserved_token' => 'T7', 'reserved_until' => now()->addMinutes(10),
            'usable_from' => now()->subMinute()])->save();
        $this->trade($vend, 'U7', ['Price' => '18.40', 'CBR' => ['id' => $code->id, 'token' => 'T7', 'used' => 160, 'lost' => 0]]);

        $earned = (new \App\Http\Resources\VendTransactionResource($earning->fresh()))->resolve(request())['cash_back_earned'];
        $this->assertSame('U7', $earned['used_order']);
        $this->assertSame('2245', $earned['used_vend_code']);
        $this->assertNotEmpty($earned['used_date']);
    }

    public function test_a_refunded_order_voids_its_unused_code_only(): void
    {
        $this->operator(1, 'HIPL');
        $vend = $this->vending(2245);
        $this->campaign();
        $saleA = $this->trade($vend, 'R1', ['CB' => [...$this->cb($vend, '12081330'), 'cents' => 160]]);
        $saleB = $this->trade($vend, 'R2', ['CB' => [...$this->cb($vend, '12081331'), 'cents' => 160]]);
        CashBack::where('order_id', 'R2')->update(['used_cents' => 100, 'balance_cents' => 60]);

        app(CashBackSales::class)->voidForRefundedSale($saleA, 'omise_manual');
        app(CashBackSales::class)->voidForRefundedSale($saleB, 'omise_manual');
        app(CashBackSales::class)->voidForRefundedSale(null, 'omise_manual'); // never throws

        $this->assertSame('voided', CashBack::where('order_id', 'R1')->value('status'));
        $this->assertSame('active', CashBack::where('order_id', 'R2')->value('status'));
    }

    public function test_the_page_saves_nudges_ready_boards_and_staff_can_void_and_extend(): void
    {
        $this->operator(1, 'HIPL');
        $this->seed(RolePermissionSyncSeeder::class);
        $vend = $this->vending(2245);
        $this->vending(2301, 1, 330);
        $user = User::factory()->create(['operator_id' => 1]);
        $user->assignRole('admin');
        $this->actingAs($user);

        $this->get('/cash-backs')->assertOk()
            ->assertInertia(fn ($page) => $page->component('CashBack/Index')->where('campaign', null)->where('minVendingApkVersion', 331));

        $this->post('/cash-backs/settings', [
            'name' => 'Cash Back', 'is_active' => true, 'is_redeem_enabled' => true, 'reward_type' => 'fixed', 'fixed_cents' => 100,
            'expiry_days' => 5, 'wait_minutes' => 10, 'excluded_vend_ids' => [],
        ])->assertSessionHasNoErrors();
        $this->assertSame('fixed', CashBackCampaign::where('operator_id', 1)->value('reward_type'));

        $this->runPacedNudges();
        $frames = [];
        Queue::assertPushed(PublishMqtt::class, function (PublishMqtt $job) use (&$frames) {
            $frames[] = $job;

            return true;
        });
        $this->assertCount(1, $frames); // the 331 board only
        Queue::assertPushed(\App\Jobs\Vend\SendMachineNudge::class, fn ($job) => $job->kind === MachineNudgePacer::CASH_BACK);

        $cb = $this->code($vend);
        $this->get('/cash-backs?code='.$cb->code)->assertInertia(fn ($page) => $page
            ->where('codes.data.0.id', $cb->id)
            // Every time on the page reads yymmdd hh:ii a (Brian, 2026-12-08).
            ->where('codes.data.0.earned_at', '261208 01:30 PM')
            ->where('codes.data.0.usable_from', '261208 01:40 PM')
            ->where('codes.data.0.expires_at', '261213 11:59 PM')
            // Each code carries its orders, linked to Sales Transactions on the order's day.
            ->where('codes.data.0.order_id', $cb->order_id)
            ->where('codes.data.0.order_date', '2026-12-08')
            ->where('codes.data.0.redeemed_order_id', null)
            ->has('codes.meta.links')
            ->where('summary.outstanding_count', 1));

        $this->post("/cash-backs/{$cb->id}/extend", ['days' => 7])->assertRedirect();
        $this->assertTrue($cb->fresh()->expires_at->gt(now()->addDays(6)));
        $this->post("/cash-backs/{$cb->id}/void", ['reason' => 'Customer complaint'])->assertRedirect();
        $this->assertSame('voided', $cb->fresh()->status);

        $tech = User::factory()->create(['operator_id' => 1]);
        $tech->assignRole('technician');
        $this->actingAs($tech)->get('/cash-backs')->assertForbidden();
    }

    public function test_the_results_dashboard_follows_codes_from_the_sale_that_gave_them_to_the_sale_that_used_them(): void
    {
        $this->operator(1, 'HIPL');
        $this->operator(2, 'OTHER');
        $this->seed(RolePermissionSyncSeeder::class);
        $vend = $this->vending(2245);
        $other = $this->vending(2301);
        $foreign = $this->vending(3001, 2);
        $sg = fn (string $at) => Carbon::parse($at, 'Asia/Singapore');
        $sale = $this->trade($vend, 'RET1', []);
        $this->assertNotNull($sale);

        // Used 30 min after, on the same machine, on an order that paid what the sale paid.
        $this->code($vend, '2026-12-01 10:00:00', ['status' => 'redeemed', 'balance_cents' => 0, 'used_cents' => 160,
            'redeemed_at' => $sg('2026-12-01 10:30:00'), 'redeemed_vend_id' => $vend->id, 'redeemed_vend_transaction_id' => $sale->id]);
        // Used two days later, still in level 1, on another machine.
        $this->code($vend, '2026-12-02 12:00:00', ['status' => 'redeemed', 'balance_cents' => 0, 'used_cents' => 100, 'forfeited_cents' => 60,
            'tier1_until' => $sg('2026-12-05 23:59:59'), 'redeemed_at' => $sg('2026-12-04 12:00:00'), 'redeemed_vend_id' => $other->id]);
        // Used in level 2.
        $this->code($vend, '2026-12-03 12:00:00', ['status' => 'redeemed', 'balance_cents' => 0, 'used_cents' => 50,
            'amount2_cents' => 50, 'balance2_cents' => 0, 'tier1_until' => $sg('2026-12-04 23:59:59'),
            'redeemed_at' => $sg('2026-12-06 12:00:00'), 'redeemed_vend_id' => $vend->id]);
        // Still open: worth 160 today.
        $this->code($other, '2026-12-07 09:00:00');
        // Expired unused.
        $this->code($vend, '2026-11-20 09:00:00', ['expires_at' => $sg('2026-11-25 23:59:59')]);
        // Left out: voided, another operator's, and one given before the dates.
        $this->code($vend, '2026-12-05 09:00:00', ['status' => 'voided']);
        $this->code($foreign, '2026-12-05 09:00:00');
        $this->code($vend, '2026-10-01 09:00:00', ['expires_at' => $sg('2026-10-06 23:59:59')]);

        $user = User::factory()->create(['operator_id' => 1]);
        $user->assignRole('admin');
        $this->actingAs($user);

        $this->get('/cash-backs')->assertOk()->assertInertia(fn ($page) => $page
            ->where('results.from', '2026-11-09')
            ->where('results.to', '2026-12-08')
            ->where('results.total.given_count', 5)
            ->where('results.total.given_cents', 800)
            ->where('results.total.earning_sales_cents', 10000)
            ->where('results.total.used_count', 3)
            ->where('results.total.take_up_pct', 60)
            ->where('results.total.used_cents', 310)
            ->where('results.total.forfeited_cents', 60)
            ->where('results.total.return_spend_cents', (int) $sale->amount)
            ->where('results.total.avg_seconds', 144600)
            ->where('results.total.min_seconds', 1800)
            ->where('results.total.max_seconds', 259200)
            ->where('results.total.used_2h', 1)
            ->where('results.total.used_same_day', 1)
            ->where('results.total.used_level1', 1)
            ->where('results.total.used_level2', 1)
            ->where('results.total.used_same_machine', 2)
            ->where('results.total.used_other_machine', 1)
            ->where('results.total.open_count', 1)
            ->where('results.total.open_cents', 160)
            ->where('results.total.expired_count', 1)
            ->where('results.total.expired_cents', 160)
            ->has('results.machines', 2)
            ->where('results.machines.0.code', '2245')
            ->where('results.machines.0.given_count', 4)
            ->where('results.machines.1.open_cents', 160)
            // Each used code says how long after its sale it was used.
            ->where('codes.data.4.used_after_seconds', 1800));

        // Dates and machine narrow it; reversed dates are swapped.
        $this->get('/cash-backs?from=2026-12-03&to=2026-12-02')->assertInertia(fn ($page) => $page
            ->where('results.from', '2026-12-02')
            ->where('results.total.given_count', 2)
            ->where('results.total.used_cents', 150));
        $this->get("/cash-backs?vend_id={$other->id}")->assertInertia(fn ($page) => $page
            ->where('results.total.given_count', 1)
            ->where('results.total.take_up_pct', 0)
            ->where('results.total.avg_seconds', null));
        // The pill "Used on a different machine" opens the one code 2245 gave and 2301 took (Brian 2026-12-21).
        $this->getJson('/cash-backs/results/codes?from=2026-11-09&to=2026-12-08&bucket=used_other_machine')->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonCount(1, 'codes');
        $this->getJson('/cash-backs/results/codes?from=2026-11-09&to=2026-12-08&bucket=used_same_machine')->assertOk()
            ->assertJsonPath('total', 2);
        // Rubbish dates fall back to the last 30 days.
        $this->get('/cash-backs?from=nope&to=2026-13-45')->assertInertia(fn ($page) => $page
            ->where('results.from', '2026-11-09')
            ->where('results.total.given_count', 5));
    }

    public function test_the_results_count_codes_used_within_2_h_and_12_h_inside_the_24_h_figure(): void
    {
        $this->operator(1, 'HIPL');
        $this->seed(RolePermissionSyncSeeder::class);
        $vend = $this->vending(2245);
        $sg = fn (string $at) => Carbon::parse($at, 'Asia/Singapore');
        $used = fn (string $at) => ['status' => 'redeemed', 'balance_cents' => 0, 'used_cents' => 160,
            'redeemed_at' => $sg($at), 'redeemed_vend_id' => $vend->id];

        $this->code($vend, '2026-12-01 10:00:00', $used('2026-12-01 11:59:59')); // 1 h 59 m 59 s
        $this->code($vend, '2026-12-02 10:00:00', $used('2026-12-02 12:00:00')); // exactly 2 h: same day, not 2 h
        $this->code($vend, '2026-12-03 00:01:00', $used('2026-12-03 23:59:00')); // ~24 h, still the same day
        $this->code($vend, '2026-12-04 23:30:00', $used('2026-12-05 00:30:00')); // 1 h but past midnight: later in level 1 only
        $this->code($vend, '2026-12-05 10:00:00', $used('2026-12-06 09:00:00')); // 23 h, next day: later in level 1

        $user = User::factory()->create(['operator_id' => 1]);
        $user->assignRole('admin');

        $this->actingAs($user)->get('/cash-backs')->assertOk()->assertInertia(fn ($page) => $page
            ->where('results.total.used_count', 5)
            // 2 h is part of the same day (2026-12-16), so the graph's four parts add up to Used.
            ->where('results.total.used_2h', 1)
            ->where('results.total.used_same_day', 3)
            // The pill beside "within 2 h" counts the rest of the day only (Brian 2026-12-16): 2 h exactly + ~24 h.
            ->where('results.total.used_same_day_after_2h', 2)
            ->where('results.total.used_level1', 2)
            ->where('results.total.used_level2', 0)
            ->where('results.days.0.used_2h', 1)
            ->where('results.days.3.used_2h', 0) // 2026-12-04 23:30, used past midnight
            ->where('results.days.3.used_level1', 1)
            ->where('results.days.6.used_2h', 0) // 2026-12-07: no code that day
        );
    }

    public function test_the_used_graph_counts_the_pills_codes_on_the_day_they_were_used(): void
    {
        // Brian 2026-12-17: a second graph, codes used each day, in the pills' four parts; its bars add up to the pills.
        $this->operator(1, 'HIPL');
        $this->seed(RolePermissionSyncSeeder::class);
        $vend = $this->vending(2245);
        $sg = fn (string $at) => Carbon::parse($at, 'Asia/Singapore');
        $used = fn (string $at, int $cents = 160) => ['status' => 'redeemed', 'balance_cents' => 0, 'used_cents' => $cents,
            'redeemed_at' => $sg($at), 'redeemed_vend_id' => $vend->id, 'tier1_until' => $sg('2026-12-04 23:59:59')];

        $this->code($vend, '2026-12-01 10:00:00', $used('2026-12-01 10:30:00'));       // 12-01, within 2 h
        $this->code($vend, '2026-12-01 10:01:00', $used('2026-12-01 15:00:00', 100));  // 12-01, same day after 2 h
        $this->code($vend, '2026-12-01 11:00:00', $used('2026-12-03 09:00:00'));       // 12-03, level 1
        $this->code($vend, '2026-12-02 11:00:00', $used('2026-12-06 09:00:00', 60));   // 12-06, after the range: level 2
        $this->code($vend, '2026-12-02 12:00:00');                                      // not used

        $user = User::factory()->create(['operator_id' => 1]);
        $user->assignRole('admin');

        $this->actingAs($user)->get('/cash-backs?from=2026-12-01&to=2026-12-03')->assertOk()->assertInertia(fn ($page) => $page
            ->where('results.total.used_count', 4)
            ->has('results.used_days', 6) // runs on to 12-06, the last use
            ->where('results.used_days.0.date', '2026-12-01')
            ->where('results.used_days.0.used_count', 2)
            ->where('results.used_days.0.used_2h', 1)
            ->where('results.used_days.0.used_same_day_after_2h', 1)
            ->where('results.used_days.0.used_same_day_after_2h_cents', 100)
            ->where('results.used_days.0.used_cents', 260)
            ->where('results.used_days.1.used_count', 0)
            ->where('results.used_days.2.used_level1', 1)
            ->where('results.used_days.5.date', '2026-12-06')
            ->where('results.used_days.5.used_level2', 1)
            ->where('results.used_days.5.used_level2_cents', 60));
    }

    public function test_each_day_after_the_sale_day_is_its_own_part_and_pill(): void
    {
        // Brian 2026-12-17: "break down to D1 D2 D3 D4": day 0 keeps its two parts, every later day is counted apart.
        $this->operator(1, 'HIPL');
        $this->seed(RolePermissionSyncSeeder::class);
        $this->campaign(1, ['expiry_days' => 3, 'expiry_days_2' => 4, 'percent_2' => 4]);
        $vend = $this->vending(2245);
        $sg = fn (string $at) => Carbon::parse($at, 'Asia/Singapore');
        $used = fn (string $at, int $cents = 160) => ['status' => 'redeemed', 'balance_cents' => 0, 'used_cents' => $cents,
            'redeemed_at' => $sg($at), 'redeemed_vend_id' => $vend->id];

        $this->code($vend, '2026-12-01 10:00:00', $used('2026-12-01 10:30:00'));      // day 0, within 2 h
        $this->code($vend, '2026-12-01 23:30:00', $used('2026-12-02 00:30:00'));      // day 1 (past midnight)
        $this->code($vend, '2026-12-01 11:00:00', $used('2026-12-03 09:00:00', 90));  // day 2
        $this->code($vend, '2026-12-02 11:00:00', $used('2026-12-04 09:00:00'));      // day 2
        $this->code($vend, '2026-12-02 12:00:00', $used('2026-12-06 09:00:00', 60));  // day 4 (level 2)

        $user = User::factory()->create(['operator_id' => 1]);
        $user->assignRole('admin');
        $range = ['from' => '2026-12-01', 'to' => '2026-12-02'];

        $this->actingAs($user)->get('/cash-backs?'.http_build_query($range))->assertOk()->assertInertia(fn ($page) => $page
            // The settings' last day (4), so day 3 shows as 0.
            ->where('results.used_day_count', 4)
            ->where('results.total.used_count', 5)
            ->where('results.total.used_2h', 1)
            ->where('results.total.used_d1', 1)
            ->where('results.total.used_d2', 2)
            ->where('results.total.used_d3', 0)
            ->where('results.total.used_d4', 1)
            // The first graph, by the day the code was given.
            ->where('results.days.0.used_d1', 1)
            ->where('results.days.0.used_d2', 1)
            ->where('results.days.1.used_d2', 1)
            ->where('results.days.1.used_d4', 1)
            // The second graph, by the day it was used.
            ->where('results.used_days.2.used_d2', 1)
            ->where('results.used_days.2.used_d2_cents', 90)
            ->where('results.used_days.5.used_d4', 1)
            ->where('results.used_days.5.used_d4_cents', 60));

        // Each day's pill lists exactly its codes; a day past 60 is no pill.
        $this->actingAs($user)->getJson('/cash-backs/results/codes?'.http_build_query(['bucket' => 'used_d2'] + $range))
            ->assertOk()->assertJsonPath('total', 2);
        $this->actingAs($user)->getJson('/cash-backs/results/codes?'.http_build_query(['bucket' => 'used_d4'] + $range))
            ->assertOk()->assertJsonPath('total', 1);
        $this->actingAs($user)->getJson('/cash-backs/results/codes?bucket=used_d61')->assertStatus(422);
        $this->actingAs($user)->getJson('/cash-backs/results/codes?bucket=used_d0')->assertStatus(422);
    }

    public function test_the_used_graph_line_is_codes_used_over_codes_given_that_day_and_the_box_has_all_sales(): void
    {
        // Brian 2026-12-17: the line = "today use / today given = 38 / 753 = 5%"; the hover box keeps used against all sales.
        $this->operator(1, 'HIPL');
        $this->operator(2, 'OFF', cashBack: false);
        $this->seed(RolePermissionSyncSeeder::class);
        $vend = $this->vending(2245);
        $off = $this->vending(2599, operatorId: 2);
        $freezer = $this->vending(50001);
        DB::table('vends')->where('id', $freezer->id)->update(['machine_type' => Vend::MACHINE_TYPE_SMART_FREEZER]);
        $sg = fn (string $at) => Carbon::parse($at, 'Asia/Singapore');
        $sale = function (Vend $v, string $at, int $settlement = VendTransaction::SETTLEMENT_SETTLED) use ($sg) {
            DB::table('vend_transactions')->insert([
                'order_id' => 'T'.uniqid('', true), 'vend_id' => $v->id, 'operator_id' => $v->operator_id,
                'transaction_datetime' => $sg($at)->format('Y-m-d H:i:s'), 'amount' => 200, 'qty' => 1,
                'vend_channel_id' => 0, 'gst_vat_rate' => 0, 'settlement_status' => $settlement,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        };
        // 12-02: four paid sales on the switched-on operator's vending machine; not counted: a refunded sale, a sale of
        // an operator with Cash Back off (not in view either) and a freezer sale (another source).
        foreach (['09:00', '10:00', '11:00', '12:00'] as $t) {
            $sale($vend, "2026-12-02 {$t}:00");
        }
        $sale($vend, '2026-12-02 13:00:00', VendTransaction::SETTLEMENT_REFUNDED);
        $sale($off, '2026-12-02 13:00:00');
        $sale($freezer, '2026-12-02 13:00:00');
        $sale($vend, '2026-12-03 09:00:00');

        $used = fn (string $at) => ['status' => 'redeemed', 'balance_cents' => 0, 'used_cents' => 160,
            'redeemed_at' => $sg($at), 'redeemed_vend_id' => $vend->id];
        // Used 12-02: one code given that day and one given BEFORE the dates (the bars leave it out, the line counts it).
        $this->code($vend, '2026-12-02 08:00:00', $used('2026-12-02 09:00:00'));
        $this->code($vend, '2026-11-30 08:00:00', $used('2026-12-02 10:00:00'));
        $this->code($vend, '2026-12-02 08:30:00', array_merge($used('2026-12-02 11:00:00'), ['status' => 'voided']));
        // Three more given 12-02, not used: 4 given that day (the voided one is left out), 2 used = 50%.
        foreach (['12:00:00', '12:01:00', '12:02:00'] as $t) {
            $this->code($vend, "2026-12-02 {$t}");
        }

        $user = User::factory()->create(['operator_id' => 1]);
        $user->assignRole('admin');

        $this->actingAs($user)->get('/cash-backs?from=2026-12-02&to=2026-12-04')->assertOk()->assertInertia(fn ($page) => $page
            ->where('results.used_days.0.date', '2026-12-02')
            ->where('results.used_days.0.used_count', 1)
            ->where('results.used_days.0.code_sales_count', 2)
            ->where('results.used_days.0.sales_count', 4)
            ->where('results.used_days.0.given_day_count', 4)
            ->where('results.used_days.0.used_given_pct', 50)
            ->where('results.used_days.1.sales_count', 1)
            // No code given that day: no point on the line, never 0%.
            ->where('results.used_days.1.given_day_count', 0)
            ->where('results.used_days.1.used_given_pct', null));

        // A machine filter: the codes given there (used anywhere), against that machine's sales.
        $this->actingAs($user)->get("/cash-backs?from=2026-12-02&to=2026-12-04&vend_id={$freezer->id}")->assertInertia(fn ($page) => $page
            ->where('results.used_days.0.sales_count', 0)
            ->where('results.used_days.0.code_sales_count', 0)
            ->where('results.used_days.0.given_day_count', 0));
    }

    public function test_a_pill_list_sorts_and_filters_by_machine_on_the_server(): void
    {
        // Brian 2026-12-17: "add filter and sorting" in the pill's list: by time to use, amount, machine.
        $this->operator(1, 'HIPL');
        $this->seed(RolePermissionSyncSeeder::class);
        $this->campaign();
        $a = $this->vending(2245);
        $b = $this->vending(2599);
        $sg = fn (string $at) => Carbon::parse($at, 'Asia/Singapore');
        $used = fn (Vend $at, string $when, int $cents) => ['status' => 'redeemed', 'balance_cents' => 0, 'used_cents' => $cents,
            'redeemed_at' => $sg($when), 'redeemed_vend_id' => $at->id];

        $slow = $this->code($a, '2026-12-01 10:00:00', ['amount_cents' => 300] + $used($a, '2026-12-01 11:50:00', 300)); // 110 min
        $fast = $this->code($a, '2026-12-02 10:00:00', ['amount_cents' => 100] + $used($b, '2026-12-02 10:05:00', 100)); // 5 min, used on B
        $mid = $this->code($b, '2026-12-03 10:00:00', ['amount_cents' => 200] + $used($b, '2026-12-03 10:40:00', 200)); // 40 min

        $user = User::factory()->create(['operator_id' => 1]);
        $user->assignRole('admin');
        $ask = fn (array $q) => $this->actingAs($user)->getJson('/cash-backs/results/codes?'.http_build_query(
            ['bucket' => 'used_2h', 'from' => '2026-12-01', 'to' => '2026-12-08'] + $q))->assertOk();
        $order = fn ($res) => array_column($res->json('codes'), 'id');

        $this->assertSame([$mid->id, $fast->id, $slow->id], $order($ask([])));
        $this->assertSame([$fast->id, $mid->id, $slow->id], $order($ask(['sort' => 'fastest'])));
        $this->assertSame([$slow->id, $mid->id, $fast->id], $order($ask(['sort' => 'slowest'])));
        $this->assertSame([$slow->id, $mid->id, $fast->id], $order($ask(['sort' => 'code_high'])));
        $this->assertSame([$slow->id, $fast->id, $mid->id], $order($ask(['sort' => 'oldest'])));
        $this->assertSame([$mid->id, $fast->id, $slow->id], $order($ask(['sort' => 'nope']))); // unknown = newest

        // B: given there (mid) or used there (fast); A: given there (slow, fast).
        $res = $ask(['machine' => $b->id]);
        $res->assertJsonPath('total', 2)->assertJsonPath('all', 3);
        $this->assertSame([$mid->id, $fast->id], $order($res));
        $this->assertSame([[$a->id, 2], [$b->id, 2]], array_map(fn ($m) => [$m['id'], $m['count']], $res->json('machines')));
        $this->assertSame('2245', $res->json('machines.0.code'));
        $this->assertSame([$slow->id, $fast->id], $order($ask(['machine' => $a->id, 'sort' => 'code_high'])));
    }

    public function test_results_and_codes_follow_the_operator_filter_inside_the_viewers_operators(): void
    {
        $this->operator(1, 'HIPL');
        $this->operator(2, 'HIMD');
        $this->operator(3, 'OTHER');
        $this->seed(RolePermissionSyncSeeder::class);
        $hipl = $this->vending(2245);
        $himd = $this->vending(2301, 2);
        $foreign = $this->vending(3001, 3);
        $this->code($hipl, '2026-12-01 10:00:00');
        $this->code($himd, '2026-12-02 10:00:00');
        $this->code($himd, '2026-12-03 10:00:00');
        $this->code($foreign, '2026-12-03 10:00:00');
        $range = ['from' => '2026-11-30', 'to' => '2026-12-08'];

        $user = User::factory()->create(['operator_id' => 1]);
        $user->assignRole('admin');
        $this->actingAs($user);

        // Not sent: the usual default (HIPL + its default list), never another group's operator.
        $this->get('/cash-backs?'.http_build_query($range))->assertOk()->assertInertia(fn ($page) => $page
            ->where('filters.operators', [1, 2])
            ->where('results.operators', [1, 2])
            ->where('results.total.given_count', 3));
        // One operator: Results and Codes both narrow.
        $this->get('/cash-backs?'.http_build_query($range + ['operators' => [2], 'tab' => 'codes']))->assertInertia(fn ($page) => $page
            ->where('filters.operators', [2])
            ->where('results.total.given_count', 2)
            ->has('codes.data', 2));
        // All = every operator the viewer may see; an operator outside it shows nothing.
        $this->get('/cash-backs?'.http_build_query($range + ['operators' => 'all']))->assertInertia(fn ($page) => $page
            ->where('results.total.given_count', 3));
        $this->get('/cash-backs?'.http_build_query($range + ['operators' => [3]]))->assertInertia(fn ($page) => $page
            ->where('results.total.given_count', 0)
            ->has('codes.data', 0));
        // A pill's list follows it too.
        $this->getJson('/cash-backs/results/codes?'.http_build_query($range + ['bucket' => 'open', 'operators' => [1]]))
            ->assertOk()->assertJsonPath('total', 1);
    }

    public function test_the_tabs_share_one_filter_bar_and_the_graph_has_every_day(): void
    {
        $this->operator(1, 'HIPL');
        $this->seed(RolePermissionSyncSeeder::class);
        $this->campaign(1);
        $vend = $this->vending(2245);
        $other = $this->vending(2301);
        $sg = fn (string $at) => Carbon::parse($at, 'Asia/Singapore');
        $this->code($vend, '2026-12-01 10:00:00', ['pay_rail' => 'qr', 'status' => 'redeemed', 'balance_cents' => 0, 'used_cents' => 160,
            'redeemed_at' => $sg('2026-12-01 10:30:00'), 'redeemed_vend_id' => $other->id]);
        $this->code($vend, '2026-12-01 18:00:00');
        $this->code($other, '2026-12-03 09:00:00');

        $user = User::factory()->create(['operator_id' => 1]);
        $user->assignRole('admin');
        $this->actingAs($user);

        // With no dates the range starts at the first code given, not 30 empty days back.
        $this->get('/cash-backs')->assertOk()->assertInertia(fn ($page) => $page
            ->where('results.from', '2026-12-01')
            ->where('results.to', '2026-12-08')
            ->has('results.days', 8));

        $old = $this->code($vend, '2026-10-20 09:00:00', ['expires_at' => $sg('2026-10-25 23:59:59')]);

        // The graph: one row per day of the range, empty days included; the machine rows and pickers carry the Site.
        $this->get('/cash-backs?from=2026-11-30&to=2026-12-03&tab=codes')->assertOk()->assertInertia(fn ($page) => $page
            ->where('filters.tab', 'codes')
            ->has('results.days', 4)
            ->where('results.days.0.date', '2026-11-30')
            ->where('results.days.0.given_count', 0)
            ->where('results.days.1.given_count', 2)
            ->where('results.days.1.used_count', 1)
            ->where('results.days.1.used_cents', 160)
            ->where('results.days.1.take_up_pct', 50)
            ->where('results.days.3.open_count', 1)
            ->where('results.machines.0.site', 'Site 2245')
            ->where('machines.0.label', '2245 · Site 2245')
            // The codes list follows the same dates: the October code is not in it.
            ->has('codes.data', 3)
            ->where('codes.data.2.vend_site', 'Site 2245')
            ->where('codes.data.2.redeemed_vend_site', 'Site 2301'));

        // Paid by and machine narrow both tabs.
        $this->get('/cash-backs?from=2026-11-30&to=2026-12-03&rail=qr')->assertInertia(fn ($page) => $page
            ->where('results.total.given_count', 1)
            ->has('codes.data', 1));
        $this->get("/cash-backs?from=2026-11-30&to=2026-12-03&vend_id={$other->id}")->assertInertia(fn ($page) => $page
            ->where('results.total.given_count', 1)
            ->has('codes.data', 1));
        // A code search finds a code whatever the dates.
        $this->get('/cash-backs?from=2026-11-30&to=2026-12-03&code='.strtoupper($old->code))->assertInertia(fn ($page) => $page
            ->has('codes.data', 1)
            ->where('codes.data.0.id', $old->id));
    }

    public function test_two_levels_more_if_used_early_less_until_the_end(): void
    {
        $this->operator(1, 'HIPL');
        $vend = $this->vending(2245);
        $this->campaign(1, ['percent' => 15, 'expiry_days' => 3, 'percent_2' => 6, 'expiry_days_2' => 7]);

        // The settings the board reads carry both levels.
        $this->signed('GET', '/api/v1/vends/2245/cash-back')->assertOk()
            ->assertJsonPath('percent', 15)->assertJsonPath('expiry_days', 3)
            ->assertJsonPath('percent_2', 6)->assertJsonPath('expiry_days_2', 7);

        // $20.00 paid on 8 Dec: $3.00 until the end of 11 Dec, then $1.20 until the end of 15 Dec.
        $this->trade($vend, 'L1', ['CB' => [...$this->cb($vend, '12081330'), 'cents' => 300, 'cents2' => 120]]);
        $row = CashBack::where('order_id', 'L1')->firstOrFail();
        $this->assertSame([300, 300, 120, 120], [$row->amount_cents, $row->balance_cents, $row->amount2_cents, $row->balance2_cents]);
        $this->assertSame('2026-12-11 23:59:59', $row->tier1_until->copy()->setTimezone('Asia/Singapore')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-15 23:59:59', $row->expires_at->copy()->setTimezone('Asia/Singapore')->format('Y-m-d H:i:s'));

        // A level-2 amount above level 1 is cut to mark1's own 6%.
        $this->trade($vend, 'L2', ['CB' => [...$this->cb($vend, '12081331'), 'cents' => 300, 'cents2' => 500]]);
        $this->assertSame(120, CashBack::where('order_id', 'L2')->value('amount2_cents'));

        $path = '/api/v1/vends/2245/cash-backs/lookup';
        $this->signed('POST', $path, ['code' => strtoupper($row->code)])->assertOk()
            ->assertJsonPath('cash_back.amount_cents', 300)->assertJsonPath('cash_back.tier', 1)
            ->assertJsonPath('cash_back.tier1_cents', 300)->assertJsonPath('cash_back.tier2_cents', 120)
            ->assertJsonPath('cash_back.tier1_until', '2026-12-11 23:59:59')
            ->assertJsonPath('cash_back.expires_at', '2026-12-15 23:59:59');

        // Held at 23:50 on 11 Dec (level 1): the TRADE after midnight still settles at the $3.00 the customer saw.
        Carbon::setTestNow(Carbon::parse('2026-12-11 23:50:00', 'Asia/Singapore'));
        $token = $this->signed('POST', "/api/v1/vends/2245/cash-backs/{$row->id}/reserve", ['code' => $row->code])->assertOk()->json('token');
        $this->assertSame(300, $row->fresh()->reserved_cents);
        Carbon::setTestNow(Carbon::parse('2026-12-12 00:05:00', 'Asia/Singapore'));
        $this->trade($vend, 'L3', ['PAY_TYPE' => 10, 'Price' => '0.00', 'transf_info' => [['SId' => 11, 'SErr' => 0, 'Price' => 0]],
            'CBR' => ['id' => $row->id, 'token' => $token, 'used' => 300, 'lost' => 0]]);
        $this->assertSame(['redeemed', 300, 0, 0], [$row->fresh()->status, $row->fresh()->used_cents, $row->fresh()->balance_cents, $row->fresh()->balance2_cents]);

        // The other code, looked up on 12 Dec: level 2, $1.20.
        $other = CashBack::where('order_id', 'L2')->firstOrFail();
        $this->signed('POST', $path, ['code' => $other->code])->assertOk()
            ->assertJsonPath('cash_back.amount_cents', 120)->assertJsonPath('cash_back.tier', 2);
        // The staff list puts the amount in force in bold.
        $this->assertSame([2, 120], [
            (new \App\Http\Resources\CashBackResource($other->fresh()))->resolve()['level_now'],
            (new \App\Http\Resources\CashBackResource($other->fresh()))->resolve()['value_now_cents'],
        ]);
        // After 15 Dec it is gone.
        Carbon::setTestNow(Carbon::parse('2026-12-16 09:00:00', 'Asia/Singapore'));
        $this->signed('POST', $path, ['code' => $other->code])->assertStatus(422)->assertJsonPath('error', 'expired');
    }

    public function test_level_two_settings_must_give_less_for_longer(): void
    {
        $this->operator(1, 'HIPL');
        $this->seed(RolePermissionSyncSeeder::class);
        $user = User::factory()->create(['operator_id' => 1]);
        $user->assignRole('admin');
        $this->actingAs($user);
        $settings = ['name' => 'Cash Back', 'is_active' => false, 'is_redeem_enabled' => true, 'reward_type' => 'percent',
            'percent' => 15, 'expiry_days' => 3, 'wait_minutes' => 10, 'excluded_vend_ids' => []];

        $this->post('/cash-backs/settings', $settings + ['percent_2' => 6, 'expiry_days_2' => 3])->assertSessionHasErrors('expiry_days_2');
        $this->post('/cash-backs/settings', $settings + ['percent_2' => 20, 'expiry_days_2' => 7])->assertSessionHasErrors('percent_2');
        $this->post('/cash-backs/settings', $settings + ['percent_2' => 6, 'expiry_days_2' => 7])->assertSessionHasNoErrors();
        $c = CashBackCampaign::where('operator_id', 1)->firstOrFail();
        $this->assertSame([6, 7], [$c->percent_2, $c->expiry_days_2]);
        $this->assertSame(300, $c->rewardFor(2000));
        $this->assertSame(120, $c->reward2For(2000));
        // 0 days = one level, as before.
        $this->post('/cash-backs/settings', $settings + ['expiry_days_2' => 0])->assertSessionHasNoErrors();
        $this->assertSame(0, CashBackCampaign::where('operator_id', 1)->value('expiry_days_2'));
        $this->assertSame(0, CashBackCampaign::where('operator_id', 1)->firstOrFail()->reward2For(2000));
    }

    public function test_cash_back_and_vouchers_never_clash(): void
    {
        $this->operator(1, 'HIPL');
        $vend = $this->vending(2245);
        $this->campaign();
        $voucher = fn (string $code, $to) => \App\Models\Voucher::create(['code' => $code, 'name' => $code, 'qty' => 1,
            'type' => \App\Models\Voucher::TYPE_ITEM, 'date_from' => now()->subDay(), 'date_to' => $to,
            'status' => \App\Models\Voucher::STATUS_ACTIVE, 'is_batch_code' => false]);
        $live = $voucher('HAPPY8', now()->addMonth());
        $voucher('OLDIE1', now()->subDays(2)); // ended: no Cash Back code can reach it any more
        $voucher('XMAS2026', now()->addMonth()); // 8 characters: never a Cash Back code
        \App\Models\VoucherItem::create(['voucher_id' => $live->id, 'code' => 'K7M2QX']);

        // The board skips any code a live voucher already has (it takes the next free minute).
        Cache::forget('cash-back:blocked-codes');
        $this->signed('GET', '/api/v1/vends/2245/cash-back')->assertOk()->assertJsonPath('blocked_codes', ['happy8', 'k7m2qx']);

        // A voucher keyed into the one code box: no wrong-code strike, the board goes on with it as a voucher.
        $path = '/api/v1/vends/2245/cash-backs/lookup';
        foreach (range(1, 6) as $i) {
            $this->signed('POST', $path, ['code' => 'happy8'])->assertStatus(422)->assertJsonPath('error', 'voucher');
        }
        $this->signed('POST', $path, ['code' => 'K7M 2QX'])->assertStatus(422)->assertJsonPath('error', 'voucher');
        $this->signed('POST', $path, ['code' => 'XMAS2026'])->assertStatus(422)->assertJsonPath('error', 'voucher');
        $ok = $this->code($vend);
        $this->signed('POST', $path, ['code' => $ok->code])->assertOk();

        // New batch voucher codes are 8 characters, never the Cash Back shape.
        $code = app(\App\Services\VoucherService::class)->getVoucherRunningNumber();
        $this->assertSame(8, strlen($code));
        $this->assertFalse(CashBackCode::isVoucherClash($code));
    }

    /** A sale row carrying the Cash Back part of its meta, as CashBackSales writes it. */
    private function cbSale(Vend $vend, string $orderId, int $cents, array $cashBack): VendTransaction
    {
        return tap((new VendTransaction)->forceFill([
            'order_id' => $orderId, 'vend_id' => $vend->id, 'operator_id' => $vend->operator_id,
            'transaction_datetime' => now(), 'amount' => $cents, 'qty' => 1, 'vend_channel_id' => 0, 'gst_vat_rate' => 0,
            'meta_json' => ['cash_back' => $cashBack],
        ]))->save();
    }

    public function test_a_pill_opens_its_codes_each_followed_along_the_sales_it_led_to(): void
    {
        $this->operator(1, 'HIPL');
        $this->operator(2, 'OTHER');
        $this->seed(RolePermissionSyncSeeder::class);
        $this->campaign();
        $vend = $this->vending(2245);
        $other = $this->vending(2599);
        $sg = fn (string $at) => Carbon::parse($at, 'Asia/Singapore');

        // S1 gave A; A used 30 min later on S2, which gave B; B used the next morning on S3 (other machine), which gave C.
        $s1 = $this->cbSale($vend, 'S1', 2000, []);
        $a = $this->code($vend, '2026-12-01 10:00:00', ['order_id' => 'S1', 'vend_transaction_id' => $s1->id]);
        $s2 = $this->cbSale($vend, 'S2', 1840, []);
        $b = $this->code($vend, '2026-12-01 10:30:00', ['order_id' => 'S2', 'vend_transaction_id' => $s2->id, 'amount_cents' => 150]);
        $s3 = $this->cbSale($other, 'S3', 1600, []);
        $c = $this->code($other, '2026-12-02 09:00:00', ['order_id' => 'S3', 'vend_transaction_id' => $s3->id, 'amount_cents' => 120]);
        $a->forceFill(['status' => 'redeemed', 'balance_cents' => 0, 'used_cents' => 160, 'redeemed_at' => $sg('2026-12-01 10:30:00'),
            'redeemed_vend_id' => $vend->id, 'redeemed_order_id' => 'S2', 'redeemed_vend_transaction_id' => $s2->id])->save();
        $b->forceFill(['status' => 'redeemed', 'balance_cents' => 0, 'used_cents' => 150, 'redeemed_at' => $sg('2026-12-02 09:00:00'),
            'redeemed_vend_id' => $other->id, 'redeemed_order_id' => 'S3', 'redeemed_vend_transaction_id' => $s3->id])->save();
        $s2->forceFill(['meta_json' => ['cash_back' => ['spent' => ['id' => $a->id, 'code' => $a->code, 'used' => 160],
            'earned' => ['id' => $b->id, 'code' => $b->code, 'cents' => 150, 'status' => 'redeemed']]]])->save();
        $s3->forceFill(['meta_json' => ['cash_back' => ['spent' => ['id' => $b->id, 'code' => $b->code, 'used' => 150],
            'earned' => ['id' => $c->id, 'code' => $c->code, 'cents' => 120, 'status' => 'active']]]])->save();
        // Another operator's code used within 2 h: never listed to an operator-1 viewer.
        $this->code($this->vending(4001, 2), '2026-12-01 11:00:00', ['operator_id' => 2, 'status' => 'redeemed', 'balance_cents' => 0,
            'used_cents' => 100, 'redeemed_at' => $sg('2026-12-01 11:10:00')]);

        $user = User::factory()->create(['operator_id' => 1]);
        $user->assignRole('admin');
        $range = ['from' => '2026-12-01', 'to' => '2026-12-08'];

        $res = $this->actingAs($user)->getJson('/cash-backs/results/codes?'.http_build_query(['bucket' => 'used_2h'] + $range))->assertOk();
        $res->assertJsonPath('total', 1)->assertJsonCount(1, 'codes');
        $code = $res->json('codes.0');
        $this->assertSame(strtoupper($a->code), $code['code']);
        $this->assertCount(3, $code['visits']); // gave A → used A (gave B) → used B (gave C)
        $this->assertSame(['S1', 'S2', 'S3'], array_column($code['visits'], 'order_id'));
        $this->assertSame([2000, 1840, 1600], array_column($code['visits'], 'paid_cents'));
        $this->assertNull($code['visits'][0]['used_code']);
        $this->assertSame(strtoupper($a->code), $code['visits'][0]['earned']['code']);
        $this->assertSame(strtoupper($a->code), $code['visits'][1]['used_code']);
        $this->assertSame(160, $code['visits'][1]['used_cents']);
        $this->assertSame(1800, $code['visits'][1]['after_seconds']);
        $this->assertSame(strtoupper($b->code), $code['visits'][1]['earned']['code']);
        $this->assertSame(strtoupper($c->code), $code['visits'][2]['earned']['code']);
        $this->assertSame('active', $code['visits'][2]['earned']['status']);
        $this->assertSame('2599', $code['visits'][2]['vend']);
        $this->assertFalse($code['continues']);

        // What each sale sold, as Sales Transactions shows it: a single sale its own product × qty, a basket its item
        // rows grouped by product, a unit with a machine fault counted as failed.
        $a1 = Product::query()->where('code', 'A')->first();
        $b1 = Product::query()->where('code', 'B')->first();
        DB::table('vend_transactions')->where('id', $s1->id)->update(['product_id' => $a1->id, 'qty' => 1]);
        $fault = VendChannelError::where('code', 7)->value('id');
        $ok = VendChannelError::where('code', 0)->value('id');
        foreach ([[$a1, $ok], [$a1, $ok], [$b1, $fault]] as [$p, $err]) {
            DB::table('vend_transaction_items')->insert(['vend_transaction_id' => $s2->id, 'product_id' => $p->id, 'vend_channel_id' => 0,
                'vend_channel_code' => '11', 'vend_channel_error_id' => $err, 'created_at' => now(), 'updated_at' => now()]);
        }
        $p = $this->actingAs($user)->getJson('/cash-backs/results/codes?'.http_build_query(['bucket' => 'used_2h'] + $range))
            ->assertOk()->json('codes.0.visits');
        $this->assertSame([['code' => 'A', 'name' => 'Treat A', 'photo' => null, 'qty' => 1, 'failed' => 0]], $p[0]['products']);
        $this->assertSame([['A', 2, 0], ['B', 1, 1]], array_map(fn ($x) => [$x['code'], $x['qty'], $x['failed']], $p[1]['products']));
        $this->assertSame([], $p[2]['products']);

        // B (given 12-01, used 12-02 within 24 h) is not the same day: later in level 1. Its own chain starts at S2 and
        // says S2 itself was paid with A.
        $this->actingAs($user)->getJson('/cash-backs/results/codes?'.http_build_query(['bucket' => 'used_same_day'] + $range))
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('codes.0.code', strtoupper($a->code));
        // A was used within 2 h, so the "same day, after 2 h" pill does not list it again.
        $this->actingAs($user)->getJson('/cash-backs/results/codes?'.http_build_query(['bucket' => 'used_same_day_after_2h'] + $range))
            ->assertOk()->assertJsonPath('total', 0);
        $day = $this->actingAs($user)->getJson('/cash-backs/results/codes?'.http_build_query(['bucket' => 'used_level1'] + $range))->assertOk();
        $day->assertJsonPath('total', 1);
        $this->assertSame([strtoupper($b->code)], array_column($day->json('codes'), 'code'));
        $this->assertSame(strtoupper($a->code), $day->json('codes.0.visits.0.used_code'));
        $this->assertSame(['S2', 'S3'], array_column($day->json('codes.0.visits'), 'order_id'));

        // The counts on the page and the lists agree.
        $this->actingAs($user)->get('/cash-backs?'.http_build_query($range))->assertInertia(fn ($page) => $page
            ->where('results.total.used_2h', 1)->where('results.total.used_same_day', 1)
            ->where('results.total.used_same_day_after_2h', 0)->where('results.total.used_level1', 1));

        $this->actingAs($user)->getJson('/cash-backs/results/codes?bucket=nope')->assertStatus(422);
        $driver = User::factory()->create(['operator_id' => 1]);
        $driver->assignRole('driver');
        $this->actingAs($driver)->getJson('/cash-backs/results/codes?bucket=used_2h')->assertForbidden();
    }

    public function test_sales_transactions_filter_and_export_cells_read_the_cash_back_meta(): void
    {
        $this->operator(1, 'HIPL');
        $vend = $this->vending(2245);
        $earned = $this->cbSale($vend, 'E1', 2000, ['earned' => ['id' => 1, 'code' => 'ab3d5f', 'cents' => 160, 'status' => 'active', 'used_order' => 'U9']]);
        $spent = $this->cbSale($vend, 'P1', 1840, ['spent' => ['id' => 2, 'code' => 'zz9k2m', 'used' => 113, 'from_order' => 'E0']]);
        $both = $this->cbSale($vend, 'B1', 1500, ['spent' => ['id' => 3, 'code' => 'qq1w2e', 'used' => 50], 'earned' => ['id' => 4, 'code' => 'rr3t4y', 'cents' => 72, 'status' => 'voided']]);
        $none = $this->cbSale($vend, 'N1', 900, []);
        $none->forceFill(['meta_json' => null])->save();

        $listed = fn (string $f) => VendTransaction::withoutGlobalScopes()
            ->filterTransactionIndex(new \Illuminate\Http\Request(['cash_back' => $f]), true)
            ->pluck('vend_transactions.order_id')->sort()->values()->all();
        $this->assertSame(['B1', 'E1'], $listed('earned'));
        $this->assertSame(['B1', 'P1'], $listed('spent'));
        $this->assertSame(['B1', 'E1', 'P1'], $listed('any'));
        $this->assertSame(['N1'], $listed('none'));
        $this->assertSame(['B1', 'E1', 'N1', 'P1'], $listed(''));

        $cells = \App\Support\Sales\CashBackExportCells::class;
        $this->assertSame(['AB3D5F', 1.6, 'U9', '', '', '', 'Touch screen'], $cells::for($earned->fresh()->meta_json));
        $this->assertSame(['', '', '', 'ZZ9K2M', 1.13, 'E0', ''], $cells::for($spent->fresh()->meta_json));
        $this->assertSame(['RR3T4Y (voided)', 0.72, '', 'QQ1W2E', 0.5, '', 'Touch screen'], $cells::for(json_encode($both->fresh()->meta_json)));
        $this->assertSame(['', '', '', '', '', '', ''], $cells::for(null));
        $this->assertSame('Keypad', $cells::for(['cash_back' => ['earned' => ['code' => 'ab3d5f', 'cents' => 50, 'src' => 'keypad']]])[6]);
        $this->assertCount(7, $cells::HEADERS);
        $this->assertSame($cells::KEYS, array_keys($cells::keyed(null)));
    }

    /** A keypad TRADE as the VMC builds it (TXN_SRC 0, one item), cash by default, with the board's spliced `CB`. */
    private function keypadTrade(Vend $vend, string $orderId, array $extra): ?VendTransaction
    {
        PaymentMethod::firstOrCreate(['code' => 0], ['name' => 'Cash', 'is_active' => true]);
        app(VendTransactionService::class)->create($vend->fresh(), array_merge([
            'ORDRID' => $orderId, 'PAY_TYPE' => 0, 'TIME' => now()->format('Y-m-d H:i:s'), 'SErr' => 0, 'SId' => 11,
            'Price' => 300, 'TXN_SRC' => 0, 'ISOK' => 1, 'TId' => 7, 'Type' => 'TRADE',
        ], $extra));

        return VendTransaction::withoutGlobalScopes()->where('order_id', $orderId)->first();
    }

    /** Brian 2026-12-15: keypad and cash sales earn on app 334+, when switched on, tracked apart from the touch screen. */
    public function test_keypad_and_cash_sales_earn_only_when_switched_on_and_are_kept_apart(): void
    {
        config(['cash_back.keypad_min_vending_apk_version' => 334]);
        $this->operator(1, 'HIPL');
        $vend = $this->vending(2245, 1, 334);
        $old = $this->vending(2301, 1, 333);
        $campaign = $this->campaign();
        $kb = fn (Vend $v, string $mdHi) => [...$this->cb($v, $mdHi), 'cents' => 24, 'src' => 'keypad'];

        // Switched off: the board offers nothing and a keypad code is refused.
        $this->signed('GET', '/api/v1/vends/2245/cash-back')->assertOk()->assertJsonPath('keypad_earn', false)->assertJsonPath('keypad_percent', 8);
        $this->keypadTrade($vend, 'K0', ['CB' => $kb($vend, '12081300')]);
        $this->assertSame(0, CashBack::count());

        $campaign->update(['is_keypad_earn' => true]);
        $this->signed('GET', '/api/v1/vends/2245/cash-back')->assertJsonPath('keypad_earn', true)->assertJsonPath('earn', true);
        $old->forceFill(['private_key' => '123456789110138'])->save();
        $this->signed('GET', '/api/v1/vends/2301/cash-back')->assertJsonPath('keypad_earn', false);

        // Cash on the keypad earns (8% of $3.00 = 24¢), written as a keypad code on the cash rail.
        $sale = $this->keypadTrade($vend, 'K1', ['CB' => $kb($vend, '12081330')]);
        $row = CashBack::where('order_id', 'K1')->firstOrFail();
        $this->assertSame(['keypad', 'cash', 24, 'active'], [$row->source, $row->pay_rail, $row->amount_cents, $row->status]);
        $this->assertSame('keypad', $sale->fresh()->meta_json['cash_back']['earned']['src']);
        // A keypad card sale, and the outbox delivering it again: one code.
        $this->keypadTrade($vend, 'K2', ['PAY_TYPE' => 1, 'CB' => $kb($vend, '12081331')]);
        $this->keypadTrade($vend, 'K2', ['PAY_TYPE' => 1, 'CB' => $kb($vend, '12081331')]);
        $this->assertSame('card', CashBack::where('order_id', 'K2')->sole()->pay_rail);

        // A board below 334 never earns this way; a keypad code on a touch-screen order is refused; touch cash earns nothing.
        $this->keypadTrade($old, 'K3', ['CB' => $kb($old, '12081332')]);
        $this->trade($vend, 'K4', ['CB' => $kb($vend, '12081333')]);
        $this->trade($vend, 'K5', ['PAY_TYPE' => 0, 'CB' => [...$this->cb($vend, '12081334'), 'cents' => 160]]);
        $this->assertSame(0, CashBack::whereIn('order_id', ['K3', 'K4', 'K5'])->count());

        // A touch-screen card sale still earns as before, as a touch code.
        $this->trade($vend, 'T1', ['CB' => [...$this->cb($vend, '12081335'), 'cents' => 160]]);
        $this->assertSame('touch', CashBack::where('order_id', 'T1')->value('source'));

        // Its own reward, settable (Brian: "for now the same percentage"): 5% on the keypad.
        $campaign->update(['keypad_percent' => 5]);
        $this->signed('GET', '/api/v1/vends/2245/cash-back')->assertJsonPath('keypad_percent', 5)->assertJsonPath('percent', 8);
        // A screen showing more than half of what was paid is cut to mark1's keypad figure (5% of $3.00).
        $this->keypadTrade($vend, 'K6', ['CB' => [...$this->cb($vend, '12081336'), 'cents' => 200, 'src' => 'keypad']]);
        $this->assertSame(15, CashBack::where('order_id', 'K6')->value('amount_cents'));
    }

    /** Brian 2026-12-26 (2003): cash for a touch-screen order earns on app 337+, where "Keypad and cash sales earn too" is on. */
    public function test_touch_screen_cash_earns_on_337_where_the_cash_switch_is_on(): void
    {
        VendChannelError::firstOrCreate(['code' => 4], ['desc' => 'Not dispensed (4)']);
        PaymentMethod::firstOrCreate(['code' => 0], ['name' => 'Cash', 'is_active' => true]);
        $this->operator(1, 'HIPL');
        $vend = $this->vending(2245, 1, 337);
        $old = $this->vending(2301, 1, 336);
        $old->forceFill(['private_key' => '123456789110138'])->save();
        $campaign = $this->campaign(1, ['keypad_percent' => 5]);
        $cash = fn (Vend $v, string $mdHi, int $err = 0) => ['PAY_TYPE' => 0, 'SErr' => $err,
            'transf_info' => [['SId' => 11, 'SErr' => $err, 'Price' => 2000]], 'CB' => [...$this->cb($v, $mdHi), 'cents' => 160]];

        // Switch off: the board is told so and a code is refused.
        $this->signed('GET', '/api/v1/vends/2245/cash-back')->assertOk()->assertJsonPath('cash_earn', false);
        $this->trade($vend, 'M0', $cash($vend, '12081300'));
        $this->assertSame(0, CashBack::count());

        $campaign->update(['is_keypad_earn' => true]);
        $this->signed('GET', '/api/v1/vends/2245/cash-back')->assertJsonPath('cash_earn', true)->assertJsonPath('keypad_earn', true);
        $this->signed('GET', '/api/v1/vends/2301/cash-back')->assertJsonPath('cash_earn', false)->assertJsonPath('keypad_earn', true);

        // The touch screen's own 8% of $20, not the keypad's 5%; delivered twice, one code.
        $this->trade($vend, 'M1', $cash($vend, '12081330'));
        $this->trade($vend, 'M1', $cash($vend, '12081330'));
        $row = CashBack::where('order_id', 'M1')->sole();
        $this->assertSame(['touch', 'cash', 160, 'active'], [$row->source, $row->pay_rail, $row->amount_cents, $row->status]);

        // Nothing dropped = a void code. An older app earns nothing.
        $this->trade($vend, 'M2', $cash($vend, '12081331', 4));
        $this->assertSame('voided', CashBack::where('order_id', 'M2')->value('status'));
        $this->trade($old, 'M3', $cash($old, '12081332'));
        $this->assertSame(0, CashBack::where('order_id', 'M3')->count());
    }

    /** Results, Codes and the figures show one source at a time; Sales Transactions filters keypad codes. */
    public function test_results_codes_and_sales_transactions_keep_keypad_codes_apart(): void
    {
        config(['cash_back.keypad_min_vending_apk_version' => 334]);
        $this->operator(1, 'HIPL');
        $vend = $this->vending(2245, 1, 334);
        $this->campaign(1, ['is_keypad_earn' => true]);
        $this->trade($vend, 'T1', ['CB' => [...$this->cb($vend, '12081330'), 'cents' => 160]]);
        $this->keypadTrade($vend, 'K1', ['CB' => [...$this->cb($vend, '12081331'), 'cents' => 24, 'src' => 'keypad']]);
        $this->keypadTrade($vend, 'K2', ['PAY_TYPE' => 1, 'CB' => [...$this->cb($vend, '12081332'), 'cents' => 24, 'src' => 'keypad']]);
        $this->assertSame(3, CashBack::count());

        $user = User::factory()->create(['operator_id' => 1]);
        $this->seed(RolePermissionSyncSeeder::class);
        $user->assignRole('admin');
        $this->actingAs($user);
        $range = ['from' => '2026-12-08', 'to' => '2026-12-08'];

        $this->get('/cash-backs?'.http_build_query($range))->assertInertia(fn ($page) => $page
            ->where('results.source', 'touch')->where('results.total.given_count', 1)->where('results.total.given_cents', 160)
            ->where('codes.meta.total', 1)->where('filters.source', 'touch'));
        $this->get('/cash-backs?'.http_build_query($range + ['source' => 'keypad']))->assertInertia(fn ($page) => $page
            ->where('results.source', 'keypad')->where('results.total.given_count', 2)->where('results.total.given_cents', 48)
            ->where('codes.meta.total', 2)->where('summary.issued_30d_count', 2));
        $this->get('/cash-backs?'.http_build_query($range + ['source' => 'keypad', 'rail' => 'cash']))->assertInertia(fn ($page) => $page
            ->where('results.total.given_count', 1));
        $this->getJson('/cash-backs/results/codes?'.http_build_query($range + ['source' => 'keypad', 'bucket' => 'open']))
            ->assertOk()->assertJsonPath('total', 2);

        $listed = fn (string $f) => VendTransaction::withoutGlobalScopes()
            ->filterTransactionIndex(new \Illuminate\Http\Request(['cash_back' => $f]), true)
            ->pluck('vend_transactions.order_id')->sort()->values()->all();
        $this->assertSame(['K1', 'K2'], $listed('earned_keypad'));
        $this->assertSame(['K1', 'K2', 'T1'], $listed('earned'));
    }

    /** The settings page saves the keypad switch and its own reward; blank = the touch screen's. */
    public function test_the_settings_page_saves_the_keypad_switch_and_reward(): void
    {
        $this->operator(1, 'HIPL');
        $campaign = $this->campaign(1, ['percent_2' => 4, 'expiry_days_2' => 9]);
        $user = User::factory()->create(['operator_id' => 1]);
        $this->seed(RolePermissionSyncSeeder::class);
        $user->assignRole('admin');
        $base = [
            'name' => 'Cash Back', 'is_active' => true, 'is_redeem_enabled' => true, 'reward_type' => 'percent', 'percent' => 8,
            'expiry_days' => 5, 'expiry_days_2' => 9, 'percent_2' => 4, 'wait_minutes' => 10,
        ];

        $this->actingAs($user)->post('/cash-backs/settings', $base + ['is_keypad_earn' => true])->assertSessionHasNoErrors();
        $campaign->refresh();
        $this->assertTrue($campaign->is_keypad_earn);
        $this->assertFalse($campaign->hasOwnKeypadReward());
        $this->assertSame(160, $campaign->forKeypad()->rewardFor(2000));

        $this->post('/cash-backs/settings', $base + ['is_keypad_earn' => true, 'keypad_percent' => 5, 'keypad_percent_2' => 2])->assertSessionHasNoErrors();
        $campaign->refresh();
        $this->assertSame([5, 2], [$campaign->keypad_percent, $campaign->keypad_percent_2]);
        $this->assertSame(100, $campaign->forKeypad()->rewardFor(2000));
        $this->assertSame(40, $campaign->forKeypad()->reward2For(2000));
        $this->assertSame(160, $campaign->rewardFor(2000)); // the touch screen is untouched

        // The keypad's level 2 must give less than its level 1.
        $this->post('/cash-backs/settings', $base + ['is_keypad_earn' => true, 'keypad_percent' => 3, 'keypad_percent_2' => 3])
            ->assertSessionHasErrors('keypad_percent_2');
    }

    /** Brian 2026-12-23: Happy Hour items earn their own percent, the same at both levels, once the app says it used it. */
    public function test_happy_hour_items_earn_their_own_percent(): void
    {
        $this->operator(1, 'HIPL');
        $vend = $this->vending(2245);
        $campaign = $this->campaign(1, ['percent' => 15, 'percent_2' => 8, 'expiry_days' => 3, 'expiry_days_2' => 4, 'happy_hour_percent' => 5]);
        $this->signed('GET', '/api/v1/vends/2245/cash-back')->assertOk()->assertJsonPath('happy_hour_percent', 5);

        // The sum both apps copy: [level 1, level 2] for (paid, of which Happy Hour).
        $this->assertSame([11, 11], $campaign->rewardsFor(210, 210, 5));  // 10.5 -> 11, both levels alike
        $this->assertSame([56, 35], $campaign->rewardsFor(510, 210, 5));  // 45 + 11 / 24 + 11
        $this->assertSame([45, 24], $campaign->rewardsFor(510, 210, 0));  // the rule before
        $this->assertSame([45, 24], $campaign->rewardsFor(300, 0, 5));
        $this->assertSame([0, 0], $campaign->rewardsFor(0, 0, 5));
        $capped = new CashBackCampaign(['reward_type' => 'percent', 'percent' => 15, 'percent_2' => 8, 'expiry_days' => 3, 'expiry_days_2' => 4, 'max_cents' => 50, 'min_spend_cents' => 300]);
        $this->assertSame([50, 35], $capped->rewardsFor(510, 210, 5));
        $this->assertSame([0, 0], $capped->rewardsFor(299, 210, 5));
        $fixed = new CashBackCampaign(['reward_type' => 'fixed', 'fixed_cents' => 100, 'happy_hour_percent' => 5]);
        $this->assertSame(0, $fixed->happyHourPercent());
        $this->assertSame([0, 0], $fixed->rewardsFor(210, 210, 5));

        $issuer = app(CashBackIssuer::class);
        $tag = fn (VendTransaction $s) => DB::table('vend_transactions')->where('id', $s->id)->update(['happy_hour_slot_id' => 991]);
        $single = $this->trade($vend, 'HP1', ['Price' => '2.10', 'transf_info' => [['SId' => 11, 'SErr' => 0, 'Price' => 210]]]);
        $tag($single);
        // An app that says nothing about it (334): no code, as before.
        $this->assertNull($issuer->earn($vend, $single, [...$this->cb($vend, '12081301'), 'cents' => 11, 'cents2' => 11, 'hh' => 210], false));
        // App 335: a code worth the same at both levels, good to the end of level 2.
        $row = $issuer->earn($vend, $single, [...$this->cb($vend, '12081302'), 'cents' => 11, 'cents2' => 11, 'hh' => 210, 'hhp' => 5], false);
        $this->assertSame([11, 11], [$row->amount_cents, $row->amount2_cents]);
        $this->assertSame('2026-12-12', $row->expires_at->toDateString());

        // The app can not claim more than the setting, nor a figure above ConnectVend's.
        $greedy = $this->trade($vend, 'HP2', ['Price' => '2.10', 'transf_info' => [['SId' => 11, 'SErr' => 0, 'Price' => 210]]]);
        $tag($greedy);
        $row = $issuer->earn($vend, $greedy, [...$this->cb($vend, '12081303'), 'cents' => 90, 'cents2' => 90, 'hh' => 210, 'hhp' => 40], false);
        $this->assertSame([11, 11], [$row->amount_cents, $row->amount2_cents]);

        // Switched off again: nothing, whatever the app still shows.
        $campaign->update(['happy_hour_percent' => null]);
        $off = $this->trade($vend, 'HP3', ['Price' => '2.10', 'transf_info' => [['SId' => 11, 'SErr' => 0, 'Price' => 210]]]);
        $tag($off);
        $this->assertNull($issuer->earn($vend, $off, [...$this->cb($vend, '12081304'), 'cents' => 11, 'hh' => 210, 'hhp' => 5], false));
    }

    /** A part-dropped basket keeps what each dropped line earned, Happy Hour lines at their own percent. */
    public function test_a_part_dropped_basket_weighs_happy_hour_lines_by_their_own_percent(): void
    {
        $this->operator(1, 'HIPL');
        $vend = $this->vending(2245);
        $this->campaign(1, ['percent' => 15, 'percent_2' => 8, 'expiry_days' => 3, 'expiry_days_2' => 4, 'happy_hour_percent' => 5]);
        $issuer = app(CashBackIssuer::class);
        $basket = function (string $order, int $hhErr, int $otherErr) use ($vend) {
            $sale = $this->trade($vend, $order, ['Price' => '5.10', 'SId' => 0, 'transf_info' => [
                ['SId' => 11, 'SErr' => $hhErr, 'Price' => 210], ['SId' => 21, 'SErr' => $otherErr, 'Price' => 300],
            ]]);
            $ids = DB::table('vend_transaction_items')->where('vend_transaction_id', $sale->id)->orderBy('id')->pluck('id');
            DB::table('vend_transaction_items')->where('id', $ids[0])->update(['happy_hour_slot_id' => 991, 'unit_price_amount' => 210]);
            DB::table('vend_transaction_items')->where('id', $ids[1])->update(['unit_price_amount' => 300]);

            return $sale;
        };
        $new = fn (string $t) => [...$this->cb($vend, $t), 'cents' => 56, 'cents2' => 35, 'hh' => 210, 'hhp' => 5];

        $all = $issuer->earn($vend, $basket('HD1', 0, 0), $new('12081301'), false);
        $this->assertSame([56, 35], [$all->amount_cents, $all->amount2_cents]);
        $onlyHh = $issuer->earn($vend, $basket('HD2', 0, 7), $new('12081302'), false);
        $this->assertSame(['active', 11, 11], [$onlyHh->status, $onlyHh->amount_cents, $onlyHh->amount2_cents]);
        $onlyOther = $issuer->earn($vend, $basket('HD3', 7, 0), $new('12081303'), false);
        $this->assertSame([45, 24], [$onlyOther->amount_cents, $onlyOther->amount2_cents]);
        // App 334 showed 45 / 24 for the other item: kept whole when that one dropped, void when only the promotion did.
        $old = fn (string $t) => [...$this->cb($vend, $t), 'cents' => 45, 'cents2' => 24, 'hh' => 210];
        $kept = $issuer->earn($vend, $basket('HD4', 7, 0), $old('12081304'), false);
        $this->assertSame([45, 24], [$kept->amount_cents, $kept->amount2_cents]);
        $this->assertSame('voided', $issuer->earn($vend, $basket('HD5', 0, 7), $old('12081305'), false)->status);
    }

    /** The settings page saves it; a save that does not name it leaves it alone. */
    public function test_the_settings_page_saves_the_happy_hour_percent(): void
    {
        $this->operator(1, 'HIPL');
        $campaign = $this->campaign();
        $user = User::factory()->create(['operator_id' => 1]);
        $this->seed(RolePermissionSyncSeeder::class);
        $user->assignRole('admin');
        $base = ['name' => 'Cash Back', 'is_active' => true, 'is_redeem_enabled' => true, 'reward_type' => 'percent', 'percent' => 8, 'expiry_days' => 5, 'wait_minutes' => 10];
        $this->actingAs($user)->post('/cash-backs/settings', $base + ['happy_hour_percent' => 5])->assertSessionHasNoErrors();
        $this->assertSame(5, $campaign->fresh()->happy_hour_percent);
        $this->post('/cash-backs/settings', $base)->assertSessionHasNoErrors();
        $this->assertSame(5, $campaign->fresh()->happy_hour_percent);
        $this->post('/cash-backs/settings', $base + ['happy_hour_percent' => 51])->assertSessionHasErrors('happy_hour_percent');
        $this->post('/cash-backs/settings', $base + ['happy_hour_percent' => null])->assertSessionHasNoErrors();
        $this->assertSame(0, $campaign->fresh()->happyHourPercent());
    }
}
