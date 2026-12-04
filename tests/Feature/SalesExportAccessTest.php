<?php

namespace Tests\Feature;

use App\Jobs\ExportVendTransactionCsv;
use App\Jobs\ExportVendTransactionCsvChunk;
use App\Models\ExportJob;
use App\Models\ExportJobChunk;
use App\Models\Operator;
use App\Models\PaymentGatewayLog;
use App\Models\User;
use App\Models\VendTransaction;
use App\Support\OperatorScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * The Sales CSV jobs run in a worker, where the operator scopes are off, and trusted the posted
 * `operators`; Payment Gateway Transactions had no ceiling and no permission (2026-12-04).
 */
class SalesExportAccessTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-11-20';

    private Operator $hipl;

    private Operator $partner;

    private Operator $outside;

    /** @var array<string, int> */
    private array $saleIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        Cache::flush();
        OperatorScope::flush();
        Storage::fake('digitaloceanspaces');

        foreach (['read transactions', 'read transactions-payment-gateway'] as $name) {
            Permission::findOrCreate($name, 'web');
        }

        DB::table('operators')->insert(['id' => 1, 'code' => 'HIPL', 'name' => 'HIPL', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->hipl = Operator::withoutGlobalScopes()->findOrFail(1);
        // Neither is in HIPL's sibling group: operator 1 still reads both on screen.
        $this->partner = Operator::withoutGlobalScopes()->create(['code' => 'ARK', 'name' => 'ARK', 'is_active' => true]);
        $this->outside = Operator::withoutGlobalScopes()->create(['code' => 'KMY', 'name' => 'KMY', 'is_active' => true]);

        foreach (['H' => $this->hipl, 'A' => $this->partner, 'K' => $this->outside] as $letter => $operator) {
            $this->machineWithSaleAndPayment($letter, $operator);
        }
    }

    protected function tearDown(): void
    {
        OperatorScope::flush();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- the jobs

    #[DataProvider('jobs')]
    public function test_a_partner_posting_other_operators_gets_only_their_own_rows(string $which): void
    {
        foreach ([[$this->hipl->id, $this->outside->id, $this->partner->id], ['all']] as $posted) {
            $this->assertSame(['GWA', 'SALEA'], $this->csvOrders($which, $this->user($this->partner), $posted));
        }
        $this->assertSame([], $this->csvOrders($which, $this->user($this->partner), [$this->outside->id]));
    }

    #[DataProvider('jobs')]
    public function test_hipl_staff_export_every_operator_they_see_on_screen(string $which): void
    {
        $this->assertSame(['GWA', 'GWH', 'GWK', 'SALEA', 'SALEH', 'SALEK'], $this->csvOrders($which, $this->user($this->hipl), ['all']));
        $this->assertSame(['GWA', 'SALEA'], $this->csvOrders($which, $this->user($this->hipl), [$this->partner->id]));
    }

    #[DataProvider('jobs')]
    public function test_an_empty_ceiling_means_no_rows(string $which): void
    {
        $this->assertSame([], $this->csvOrders($which, $this->user($this->hipl), ['all'], []));
    }

    #[DataProvider('jobs')]
    public function test_a_job_queued_before_the_ceiling_existed_resolves_it_from_the_user(string $which): void
    {
        $this->assertSame(['GWA', 'SALEA'], $this->csvOrders($which, $this->user($this->partner), ['all'], null));
    }

    public static function jobs(): array
    {
        return ['single file' => ['single'], 'chunked' => ['chunk']];
    }

    public function test_the_request_hands_the_viewers_ceiling_to_the_job(): void
    {
        Bus::fake([ExportVendTransactionCsv::class]);
        $this->actingAs($this->user($this->partner, 'read transactions'))
            ->get('/vends/transactions/export-csv?'.http_build_query(['operators' => [$this->hipl->id], 'date_from' => self::DAY, 'date_to' => self::DAY]))
            ->assertRedirect();

        Bus::assertDispatched(ExportVendTransactionCsv::class, fn ($job) => (new \ReflectionProperty($job, 'operatorCeiling'))->getValue($job) === [$this->partner->id]);
    }

    public function test_both_sales_exports_need_the_pages_permission(): void
    {
        Bus::fake([ExportVendTransactionCsv::class]);
        foreach ([$this->hipl, $this->partner] as $operator) {
            $this->actingAs($this->user($operator));
            $this->get('/vends/transactions/export-csv')->assertForbidden();
            $this->get('/vends/transactions/excel')->assertForbidden();
        }
        Bus::assertNotDispatched(ExportVendTransactionCsv::class);
        $this->assertSame(0, ExportJob::count());

        $this->actingAs($this->user($this->hipl, 'read transactions'));
        $this->get('/vends/transactions/excel')->assertOk();
    }

    public function test_the_ceiling_of_a_person_without_an_operator_is_empty(): void
    {
        $this->assertSame([], OperatorScope::salesCeiling(null));
        $this->assertSame([], OperatorScope::salesCeiling(new User));
        $this->assertSame([$this->partner->id], OperatorScope::salesCeiling($this->user($this->partner)));
    }

    // ---------------------------------------------------------------- payment gateway transactions

    public function test_payment_gateway_transactions_hold_a_partner_to_their_own_machines(): void
    {
        $this->actingAs($this->user($this->partner, 'read transactions-payment-gateway'));

        foreach ([['all'], [$this->hipl->id, $this->outside->id, $this->partner->id]] as $posted) {
            $this->get($this->gatewayUrl($posted))->assertOk()->assertInertia(fn (Assert $page) => $page
                ->has('paymentGatewayLogs.data', 1)
                ->where('paymentGatewayLogs.data.0.order_id', 'GWA')
                ->where('totals.paid_count', 1));
        }
        $this->get($this->gatewayUrl([$this->outside->id]))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('paymentGatewayLogs.data', 0)->where('totals.paid_count', 0));

        $this->assertSame(['GWA'], $this->gatewayExcelOrders(['all']));
    }

    public function test_payment_gateway_transactions_show_hipl_staff_every_operator(): void
    {
        $this->actingAs($this->user($this->hipl, 'read transactions-payment-gateway'));

        $this->get($this->gatewayUrl(['all']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('paymentGatewayLogs.data', 3)->where('totals.paid_count', 3));
        $this->assertSame(['GWA', 'GWH', 'GWK'], $this->gatewayExcelOrders(['all']));
    }

    public function test_payment_gateway_transactions_need_their_permission(): void
    {
        foreach ([$this->hipl, $this->partner] as $operator) {
            $this->actingAs($this->user($operator, 'read transactions')); // the neighbouring page's is not enough
            $this->get($this->gatewayUrl(['all']))->assertForbidden();
            $this->get(str_replace('transactions?', 'transactions/excel?', $this->gatewayUrl(['all'])))->assertForbidden();
        }
    }

    // ---------------------------------------------------------------- helpers

    private function machineWithSaleAndPayment(string $letter, Operator $operator): void
    {
        $vendId = DB::table('vends')->insertGetId(['code' => 9000 + ord($letter), 'name' => $letter, 'is_testing' => 0, 'operator_id' => $operator->id, 'created_at' => now(), 'updated_at' => now()]);
        $gatewayId = DB::table('operator_payment_gateways')->insertGetId(['operator_id' => $operator->id, 'payment_gateway_id' => 1, 'type' => 'production', 'created_at' => now(), 'updated_at' => now()]);

        $this->saleIds[$letter] = VendTransaction::unguarded(fn () => VendTransaction::withoutGlobalScopes()->create([
            'order_id' => 'SALE'.$letter, 'vend_id' => $vendId, 'operator_id' => $operator->id, 'amount' => 170, 'transaction_datetime' => self::DAY.' 12:00:00',
            'qty' => 1, 'success_qty' => 1, 'vend_channel_id' => 0, 'vend_channel_code' => 11, 'gst_vat_rate' => 0, 'interface_type' => 0,
            'is_found_in_transaction' => true, 'settlement_status' => VendTransaction::SETTLEMENT_SETTLED,
        ]))->id;

        // Paid and dispensed, never reported: the rows the CSV appends.
        PaymentGatewayLog::forceCreate([
            'order_id' => 'GW'.$letter, 'ref_id' => 'chrg_'.$letter, 'amount' => 3.7, 'status' => PaymentGatewayLog::STATUS_APPROVE, 'is_dispensed' => true,
            'vend_id' => $vendId, 'vend_code' => 9000 + ord($letter), 'operator_payment_gateway_id' => $gatewayId, 'payment_gateway_id' => 1,
            'approved_at' => self::DAY.' 13:00:00', 'request' => [], 'response' => [],
        ]);
    }

    private function user(Operator $operator, string ...$permissions): User
    {
        $user = User::factory()->create(['operator_id' => $operator->id]);
        $user->givePermissionTo($permissions);
        OperatorScope::flush();

        return $user;
    }

    /** @return array<int, string> order ids in the CSV, sorted */
    private function csvOrders(string $which, User $user, array $posted, array|null|false $ceiling = false): array
    {
        $ceiling = $ceiling === false ? OperatorScope::salesCeiling($user) : $ceiling;
        $request = ['date_from' => self::DAY, 'date_to' => self::DAY, 'operators' => $posted];
        $job = ExportJob::create(['user_id' => $user->id, 'type' => 'vend_transaction', 'status' => 'pending', 'filename' => 'x']);
        Storage::disk('digitaloceanspaces')->deleteDirectory('sys');

        if ($which === 'single') {
            $export = new ExportVendTransactionCsv($job->id, $request, $user->id, null, null, $ceiling ?? []);
        } else {
            ExportJobChunk::create(['export_job_id' => $job->id, 'chunk_index' => 0, 'status' => 'pending']);
            $export = new ExportVendTransactionCsvChunk($job->id, $request, $user->id, 0, 20000, min($this->saleIds), max($this->saleIds), null, null, $ceiling ?? []);
        }
        if ($ceiling === null) {
            (new \ReflectionProperty($export, 'operatorCeiling'))->setValue($export, null);
        }
        $this->assertGuest(); // as in a worker
        $export->handle();

        $this->assertNotSame('failed', $job->fresh()->status, (string) $job->fresh()->error_message);
        $files = array_values(array_filter(Storage::disk('digitaloceanspaces')->allFiles(), fn ($f) => str_ends_with($f, '.csv')));
        $this->assertCount(1, $files);
        preg_match_all('/\b(?:SALE|GW)[AHK]\b/', Storage::disk('digitaloceanspaces')->get($files[0]), $found);
        sort($found[0]);

        return $found[0];
    }

    private function gatewayUrl(array $operators): string
    {
        return '/vends/payment-gateway-transactions?'.http_build_query(['operators' => $operators, 'date_from' => self::DAY, 'date_to' => self::DAY]);
    }

    /**
     * Order ids of the rows the Excel is written from, sorted. FastExcel sends its own headers, which
     * a test cannot stream, so the export's query is taken off the wire and run again.
     *
     * @return array<int, string>
     */
    private function gatewayExcelOrders(array $operators): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(str_replace('transactions?', 'transactions/excel?', $this->gatewayUrl($operators)))->assertOk();
        $query = collect(DB::getQueryLog())->first(fn ($q) => str_starts_with($q['query'], 'select * from `payment_gateway_logs`'));
        DB::disableQueryLog();

        return collect(DB::select($query['query'], $query['bindings']))->pluck('order_id')->sort()->values()->all();
    }
}
