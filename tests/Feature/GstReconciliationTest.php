<?php

namespace Tests\Feature;

use App\Jobs\MatchCardSettlementReport;
use App\Models\Accounting\AccountingDayTotal;
use App\Models\Accounting\OperatorGstTerm;
use App\Models\Accounting\ReconciliationNote;
use App\Models\CardSettlementReport;
use App\Models\CardSettlementRow;
use App\Models\Operator;
use App\Models\PaymentMethod;
use App\Models\RefundTicket;
use App\Models\User;
use App\Models\VendChannelError;
use App\Models\VendTransaction;
use App\Services\Reconciliation\DayTotalsBuilder;
use App\Services\Reconciliation\GstQuarter;
use App\Services\Reconciliation\GstReturn;
use App\Services\Reconciliation\NetsFileCoverage;
use App\Services\Reconciliation\QuarterReview;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Transactions → GST & Reconciliation, phase 1 (Brian, 2026-12-05; BANK_RECONCILIATION_PLAN_2026-12-03.md):
 * which sales go on the return, the F5 boxes in cents, NETS file coverage, the repeat-file refusal and access.
 */
class GstReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-10-15';

    private Operator $hipl;

    private Operator $xo;

    private int $vendId;

    private int $testingVendId;

    private PaymentMethod $card;

    private PaymentMethod $cash;

    private PaymentMethod $qr;

    private VendChannelError $ok;

    private VendChannelError $fault;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        $this->hipl = Operator::withoutGlobalScopes()->create(['code' => 'HIPL', 'name' => 'Happy Ice', 'is_active' => true]);
        $this->xo = Operator::withoutGlobalScopes()->create(['code' => 'XO', 'name' => 'XO', 'is_active' => true]);
        $this->vendId = DB::table('vends')->insertGetId(['code' => 2001, 'name' => 'M 2001', 'operator_id' => $this->hipl->id,
            'is_testing' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $this->testingVendId = DB::table('vends')->insertGetId(['code' => 2031, 'name' => 'Bench', 'operator_id' => $this->hipl->id,
            'is_testing' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->card = PaymentMethod::create(['code' => PaymentMethod::CODE_CARD_TERMINAL, 'name' => 'Card Terminal', 'is_active' => true]);
        $this->cash = PaymentMethod::create(['code' => 0, 'name' => 'Cash', 'is_active' => true]);
        $this->qr = PaymentMethod::create(['code' => 201, 'name' => 'Omise (Paynow)', 'is_active' => true, 'payment_gateway_id' => 2]);
        $this->ok = VendChannelError::create(['code' => 0, 'desc' => 'No Malfunction (0)']);
        $this->fault = VendChannelError::create(['code' => 4, 'desc' => 'Open circuit (4)']);
    }

    private function sale(int $cents, PaymentMethod $method, array $attrs = []): VendTransaction
    {
        return VendTransaction::unguarded(fn () => VendTransaction::withoutGlobalScopes()->create($attrs + [
            'order_id' => 'T'.++$this->seq, 'vend_id' => $this->vendId, 'operator_id' => $this->hipl->id,
            'transaction_datetime' => self::DAY.' 14:00:00', 'amount' => $cents, 'qty' => 1, 'success_qty' => 1,
            'vend_channel_id' => 0, 'vend_channel_code' => 11, 'gst_vat_rate' => 0, 'interface_type' => 0,
            'is_found_in_transaction' => true, 'payment_method_id' => $method->id,
            'vend_channel_error_id' => $this->ok->id,
            'settlement_status' => VendTransaction::SETTLEMENT_SETTLED,
        ]));
    }

    private function refund(int $cents, string $method, string $paidAt, ?int $operatorId = null): RefundTicket
    {
        $t = RefundTicket::create([
            'reference' => 'RF-'.++$this->seq, 'vend_code' => '2001', 'vend_id' => $this->vendId,
            'claimed_amount_cents' => $cents, 'status' => RefundTicket::STATUS_COMPLETED,
            'refund_method' => $method, 'operator_id' => $operatorId ?? $this->hipl->id,
        ]);
        $t->forceFill(['paid_at' => $paidAt])->save();

        return $t;
    }

    private function term(Operator $op, string $from, string $treatment, int $bps = 0): void
    {
        OperatorGstTerm::create(['operator_id' => $op->id, 'effective_from' => $from, 'treatment' => $treatment, 'rate_bps' => $bps]);
    }

    /** @return array<string, int> "kind|rail" => cents */
    private function totals(): array
    {
        return AccountingDayTotal::query()->get()
            ->groupBy(fn ($r) => $r->kind.'|'.$r->rail)
            ->map(fn ($g) => (int) $g->sum('gross_cents'))->all();
    }

    public function test_day_totals_keep_only_the_money_customers_really_paid(): void
    {
        $this->sale(250, $this->card);                                             // sale
        $this->sale(300, $this->qr);                                               // sale
        $this->sale(170, $this->cash);                                             // sale
        $this->sale(400, $this->card, ['vend_channel_error_id' => $this->fault->id, 'success_qty' => 0]); // failed, card kept the money
        $this->sale(150, $this->cash, ['vend_channel_error_id' => $this->fault->id, 'success_qty' => 0]); // failed cash: coins back
        $this->sale(220, $this->card, ['is_refunded' => true]);                    // returned by the rail
        $this->sale(900, $this->card, ['vend_id' => $this->testingVendId]);        // bench machine
        $this->sale(500, $this->card, ['settlement_status' => VendTransaction::SETTLEMENT_PENDING]); // not settled
        $this->sale(600, $this->card, ['transaction_datetime' => '2026-10-16 00:00:01']); // next day

        // A failed card vend whose kept money a retry used: only the retry counts.
        $failed = $this->sale(240, $this->card, ['vend_channel_error_id' => $this->fault->id, 'success_qty' => 0]);
        $this->sale(240, $this->card, ['is_retained_credit_settlement' => true, 'retained_credit_settles_txn_id' => $failed->id]);

        $this->refund(400, RefundTicket::METHOD_PAYNOW, self::DAY.' 10:00:00');   // manual payout
        $this->refund(999, RefundTicket::METHOD_PAYNOW, '2026-10-16 10:00:00');    // another day

        app(DayTotalsBuilder::class)->rebuild(self::DAY);

        $this->assertSame([
            'failed_kept|card' => 400,
            'manual_refund|refund' => 400,
            'sale|card' => 490,
            'sale|cash' => 170,
            'sale|qr' => 300,
        ], collect($this->totals())->sortKeys()->all());

        // Rebuilding a day replaces it, never adds to it.
        app(DayTotalsBuilder::class)->rebuild(self::DAY);
        $this->assertSame(490, $this->totals()['sale|card']);
    }

    public function test_gst_is_worked_out_once_on_the_total_and_follows_the_rule_of_each_day(): void
    {
        $this->assertSame(0, GstReturn::gstIn(0, 900));
        $this->assertSame(83, GstReturn::gstIn(1000, 900));    // 1000 × 9/109 = 82.57 → 83
        $this->assertSame(-83, GstReturn::gstIn(-1000, 900));
        $this->assertSame(0, GstReturn::gstIn(1000, 0));

        // 9% from 1 Oct; XO not decided; a third operator with no rule at all.
        $this->term($this->hipl, '2026-10-01', OperatorGstTerm::STANDARD, 900);
        $this->term($this->xo, '2024-01-01', OperatorGstTerm::UNDECIDED);
        $other = Operator::withoutGlobalScopes()->create(['code' => 'OTH', 'name' => 'Other', 'is_active' => true]);

        $row = fn (string $day, Operator $op, string $kind, int $cents) => AccountingDayTotal::insert([
            'day' => $day, 'operator_id' => $op->id, 'kind' => $kind, 'rail' => $kind === 'manual_refund' ? 'refund' : 'card',
            'payment_method_id' => null, 'txn_count' => 1, 'gross_cents' => $cents, 'built_at' => now(),
        ]);
        $row('2026-09-30', $this->hipl, 'sale', 5000);           // before the rule: not on the return
        $row('2026-10-02', $this->hipl, 'sale', 545);
        $row('2026-10-03', $this->hipl, 'sale', 545);            // two rows: one GST on 1090, not 45 + 45
        $row('2026-10-04', $this->hipl, 'failed_kept', 109);
        $row('2026-10-05', $this->hipl, 'manual_refund', 109);
        $row('2026-10-05', $this->xo, 'sale', 1000);
        $row('2026-10-05', $other, 'sale', 700);

        $f = app(GstReturn::class)->forRange(CarbonImmutable::parse('2026-09-01'), CarbonImmutable::parse('2026-12-31'));

        // Net 545 + 545 + 109 − 109 = 1090, GST 1090 × 9/109 = 90.
        $this->assertSame(90, $f['box6']);
        $this->assertSame(1000, $f['box1']);
        $this->assertSame(0, $f['box2']);
        $this->assertSame(1090, $f['sales']);
        $this->assertSame(109, $f['failed_kept']);
        $this->assertSame(109, $f['refunds']);
        $this->assertSame(['HIPL'], array_column($f['operators'], 'code'));
        $this->assertSame(['XO'], array_column($f['undecided'], 'code'));
        $this->assertEqualsCanonicalizing(['HIPL', 'OTH'], array_column($f['excluded'], 'code')); // HIPL's September day had no rule
        // Each list carries only its own days: HIPL 1090 on the return, its 5000 from September left out.
        $this->assertSame(1090, $f['operators'][0]['net']);
        $this->assertSame([5000, 700], array_column($f['excluded'], 'net'));

        // A rule from mid-quarter splits the operator: XO's November sale is on the return, October's still undecided.
        $this->term($this->xo, '2026-11-01', OperatorGstTerm::STANDARD, 900);
        $row('2026-11-05', $this->xo, 'sale', 218);
        $f = app(GstReturn::class)->forRange(CarbonImmutable::parse('2026-10-01'), CarbonImmutable::parse('2026-12-31'));
        $this->assertSame(1000, collect($f['undecided'])->firstWhere('code', 'XO')['net']);
        $this->assertSame(218, collect($f['operators'])->firstWhere('code', 'XO')['net']);
        $this->assertSame(90 + 18, $f['box6']); // GST once on 1090 + 218 = 1308 → 108
    }

    public function test_quarters_are_calendar_quarters_due_a_month_after(): void
    {
        $q = GstQuarter::parse('2026Q1');
        $this->assertSame('2026-01-01', $q->start()->toDateString());
        $this->assertSame('2026-03-31', $q->end()->toDateString());
        $this->assertSame('2026-04-30', $q->due()->toDateString());
        $this->assertSame('2025Q4', $q->previous()->key());
        $this->assertSame('2026-01-31', GstQuarter::parse('2025Q4')->due()->toDateString());
        $this->assertSame('2026Q3', GstQuarter::lastEnded(CarbonImmutable::parse('2026-12-05'))->key());
    }

    private function netsReport(string $day, string $status = CardSettlementReport::STATUS_SYNCED, array $products = ['Scheme Credit/Debit' => 30]): CardSettlementReport
    {
        $r = CardSettlementReport::create(['provider' => 'nets', 'original_filename' => "MCONNECT_$day.csv",
            'cutover_date' => $day, 'status' => $status]);
        $n = 0;
        foreach ($products as $product => $count) {
            for ($i = 0; $i < $count; $i++) {
                CardSettlementRow::create([
                    'card_settlement_report_id' => $r->id, 'row_no' => ++$n, 'txn_type' => 'Purchase',
                    'terminal_id' => '23082801', 'product' => $product, 'card_issuer' => 'DBS',
                    'transaction_date' => $day, 'transaction_time' => '12:00:00', 'time_is_partial' => false,
                    'amount_cents' => 100, 'fingerprint' => sha1($r->id.'-'.$n), 'status' => CardSettlementRow::STATUS_MATCHED,
                ]);
            }
        }
        $r->forceFill(['purchase_rows' => $n])->save();

        return $r;
    }

    public function test_nets_calendar_finds_missing_unsynced_and_incomplete_days(): void
    {
        for ($d = CarbonImmutable::parse('2026-10-01'); $d->lte(CarbonImmutable::parse('2026-10-14')); $d = $d->addDay()) {
            $this->netsReport($d->toDateString());
        }
        $this->netsReport('2026-10-16', CardSettlementReport::STATUS_REVIEW);
        $short = $this->netsReport('2026-10-17', CardSettlementReport::STATUS_SYNCED, ['Scheme Credit/Debit' => 2]);

        $days = collect(app(NetsFileCoverage::class)->forRange(
            CarbonImmutable::parse('2026-10-01'), CarbonImmutable::parse('2026-10-31'), CarbonImmutable::parse('2026-10-19'),
        )['days'])->keyBy('date');

        $this->assertSame(NetsFileCoverage::OK, $days['2026-10-10']['state']);
        $this->assertSame(NetsFileCoverage::MISSING, $days['2026-10-15']['state']);
        $this->assertSame(NetsFileCoverage::UNSYNCED, $days['2026-10-16']['state']);
        $this->assertSame(NetsFileCoverage::INCOMPLETE, $days['2026-10-17']['state']);
        $this->assertSame(['product' => 'Scheme Credit/Debit', 'count' => 2, 'usual' => 30], $days['2026-10-17']['short'][0]);
        $this->assertSame(NetsFileCoverage::MISSING, $days['2026-10-18']['state']);
        $this->assertNull($days['2026-10-19']['state'], 'today\'s file is not due yet');

        // A person says the low day is real.
        ReconciliationNote::create(['kind' => ReconciliationNote::NETS_DAY_COMPLETE, 'subject' => '2026-10-17']);
        $days = collect(app(NetsFileCoverage::class)->forRange(
            CarbonImmutable::parse('2026-10-01'), CarbonImmutable::parse('2026-10-31'), CarbonImmutable::parse('2026-10-19'),
        )['days'])->keyBy('date');
        $this->assertSame(NetsFileCoverage::OK, $days['2026-10-17']['state']);
        $this->assertNotNull($days['2026-10-17']['confirmed_complete']);
        $this->assertSame($short->id, $days['2026-10-17']['reports'][0]['id']);
    }

    public function test_a_copy_of_a_file_already_in_is_labelled_and_never_counts(): void
    {
        $this->netsReport('2026-10-01');
        $copy = $this->netsReport('2026-10-01');
        $copy->forceFill(['duplicate_count' => 30])->save();

        $this->assertTrue(NetsFileCoverage::isDuplicateFile($copy));
        $day = collect(app(NetsFileCoverage::class)->forRange(
            CarbonImmutable::parse('2026-10-01'), CarbonImmutable::parse('2026-10-01'), CarbonImmutable::parse('2026-10-05'),
        )['days'])->first();
        $this->assertSame(NetsFileCoverage::OK, $day['state']);
        $this->assertSame([false, true], array_column($day['reports'], 'duplicate'));
    }

    public function test_the_quarter_is_ready_only_when_nothing_blocks(): void
    {
        $q = GstQuarter::parse('2026Q4');
        $review = app(QuarterReview::class)->build($q, CarbonImmutable::parse('2026-12-05'));
        $this->assertSame('running', $review['status']);

        $review = app(QuarterReview::class)->build(GstQuarter::parse('2026Q3'), CarbonImmutable::parse('2026-10-05'));
        $this->assertSame('todo', $review['status']);
        $this->assertContains('Set up which operators are on this GST return, and at what rate.', array_column($review['todo'], 'key'));

        $this->term($this->hipl, '2024-01-01', OperatorGstTerm::STANDARD, 900);
        $this->term($this->xo, '2024-01-01', OperatorGstTerm::NOT_OUR_SALE);
        $this->netsReport('2026-09-30'); // the first NETS file ever: days before it cannot be checked
        $key = ':count days of this quarter are not worked out yet, so the figures are too low. Press Refresh and wait a few minutes.';
        $review = app(QuarterReview::class)->build(GstQuarter::parse('2026Q3'), CarbonImmutable::parse('2026-10-05'));
        $this->assertSame('todo', $review['status'], 'a quarter with no day totals is never ready');
        $this->assertSame(92, collect($review['todo'])->firstWhere('key', $key)['params']['count']);

        for ($d = CarbonImmutable::parse('2026-07-01'); $d->lte(CarbonImmutable::parse('2026-09-30')); $d = $d->addDay()) {
            // 15 Sep was worked out at noon that day: half a day is not a day.
            $at = $d->toDateString() === '2026-09-15' ? $d->setTime(12, 0) : $d->addDay()->setTime(3, 20);
            \Illuminate\Support\Facades\DB::table('accounting_day_totals')->insert(['day' => $d->toDateString(), 'operator_id' => $this->hipl->id,
                'kind' => 'sale', 'rail' => 'cash', 'txn_count' => 1, 'gross_cents' => 109, 'built_at' => $at]);
        }
        $review = app(QuarterReview::class)->build(GstQuarter::parse('2026Q3'), CarbonImmutable::parse('2026-10-05'));
        $this->assertSame(1, collect($review['todo'])->firstWhere('key', $key)['params']['count']);
        \Illuminate\Support\Facades\DB::table('accounting_day_totals')->where('day', '2026-09-15')->update(['built_at' => '2026-10-01 03:20:00']);
        $review = app(QuarterReview::class)->build(GstQuarter::parse('2026Q3'), CarbonImmutable::parse('2026-10-05'));
        $this->assertSame('ready', $review['status'], 'days before the first NETS file are a note, not a block');
        $this->assertSame(0, $review['blocking']);
        $this->assertSame(26, $review['quarter']['days_to_due']);
        $this->assertFalse(collect($review['todo'])->firstWhere('key', 'There are no NETS files before :date, so card sales before then cannot be checked against NETS.')['blocks']);
    }

    private function user(array $permissions, ?Operator $op = null): User
    {
        foreach ($permissions as $p) {
            Permission::findOrCreate($p, 'web');
        }
        $u = User::factory()->create(['operator_id' => ($op ?? $this->hipl)->id]);
        $u->givePermissionTo($permissions);

        return $u;
    }

    public function test_access_follows_the_permissions_and_hipl(): void
    {
        $this->actingAs($this->user([]))->get('/accounts')->assertForbidden();
        $this->actingAs($this->user(['read bank-reconciliations'], $this->xo))->get('/accounts')->assertForbidden();

        $this->actingAs($this->user(['read bank-reconciliations']))
            ->get('/accounts?q=2026Q3&tab=files')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->component('Accounts/Index')
                ->where('tab', 'files')->where('review.quarter.key', '2026Q3')
                ->where('terms', null)->where('canSettings', false));

        // Only the settings permission may add a rule.
        $reader = $this->user(['read bank-reconciliations', 'update bank-reconciliations']);
        $this->actingAs($reader)->post('/accounts/gst-terms', [
            'operator_id' => $this->hipl->id, 'effective_from' => '2026-01-01', 'treatment' => 'standard', 'rate_percent' => 9,
        ])->assertForbidden();

        $boss = $this->user(['read bank-reconciliations', 'read accounting-settings', 'update accounting-settings']);
        $this->actingAs($boss)->post('/accounts/gst-terms', [
            'operator_id' => $this->hipl->id, 'effective_from' => '2026-01-01', 'treatment' => 'standard', 'rate_percent' => 9,
        ])->assertRedirect();
        $this->assertSame(900, OperatorGstTerm::where('operator_id', $this->hipl->id)->value('rate_bps'));

        // A rule is never edited: the same date again is refused.
        $this->actingAs($boss)->post('/accounts/gst-terms', [
            'operator_id' => $this->hipl->id, 'effective_from' => '2026-01-01', 'treatment' => 'standard', 'rate_percent' => 8,
        ])->assertSessionHasErrors();
        $this->assertSame(1, OperatorGstTerm::count());
    }

    private function netsCsv(string $cutover, string $line): string
    {
        return implode("\n", [
            'MerchantConnect Standard Daily Report,,,,,,,,,,,,,,,,,,,,,,,,',
            'Merchant Account ID,H06228,,,,,,,,,,,,,,,,,,,,,,,',
            'Create Date (YYYYMMDD),20261002,,,,,,,,,,,,,,,,,,,,,,,',
            'Create Time (HH:MM:SS),13:22:57,,,,,,,,,,,,,,,,,,,,,,,',
            'Cutover Date (YYYYMMDD),'.$cutover.',,,,,,,,,,,,,,,,,,,,,,,',
            'Total records counts,1,,,,,,,,,,,,,,,,,,,,,,,',
            'Product,Transaction Type,Transaction Date,Transaction Time,Financial Institution ID,Corporation ID,Retailer ID,Merchant ID,Terminal ID,Transaction Amount (S$),Cashback Amount (S$),Merchant Fees,Purchase Fees,Business Date,Business Time,Card Issuer ID,Reversal Code,CashCard Application Number (CAN),Txn Sequence Number,Txn Reference Number,Void Txn Original TID,Void Txn Original Date,Void Txn Original Time,Original Sequence No,Void Txn Indicator',
            $line,
        ]);
    }

    public function test_the_files_tab_stores_a_nets_file_once_and_refuses_anything_else(): void
    {
        Storage::fake(CardSettlementReport::storageDisk());
        Bus::fake([MatchCardSettlementReport::class]);
        $user = $this->user(['read bank-reconciliations', 'create card-settlements']);
        $csv = $this->netsCsv('20261001', 'EFTPOS,Purchase,2026-10-01,22:30:58.000,DBS Card,,11101048429,,23082824,2.4,0,0,0,,,,N,,2150,,,,,,N');

        $send = fn (string $name, string $body) => $this->actingAs($user)
            ->post('/accounts/files', ['files' => [UploadedFile::fake()->createWithContent($name, $body)]])
            ->assertOk()->json('results.0');

        $first = $send('MCONNECT_20261001.csv', $csv);
        $this->assertTrue($first['ok']);
        $this->assertSame(1, CardSettlementReport::count());
        $this->assertSame(sha1($csv), CardSettlementReport::first()->file_sha1);
        Bus::assertDispatched(MatchCardSettlementReport::class);

        $again = $send('renamed copy.csv', $csv);
        $this->assertFalse($again['ok']);
        $this->assertSame(1, CardSettlementReport::count());

        $junk = $send('bank.csv', "Date,Description,Amount\n2026-10-01,Something,1.00");
        $this->assertFalse($junk['ok']);
        $this->assertSame(1, CardSettlementReport::count());
    }
}
