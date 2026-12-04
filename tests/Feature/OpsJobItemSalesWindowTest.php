<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\OpsJob;
use App\Models\OpsJobItem;
use App\Models\Vend;
use App\Models\VendTransaction;
use App\Services\Sales\OpsJobItemSalesWindow;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * An ops-job stop's "Transaction S$ (Qty)" (acc_total_*) = the machine's sales since
 * its previous completed stop. A chiller's sales are CityBox orders pulled after the
 * fact, so they are placed by transaction_datetime (pay time), never created_at (pull
 * time) — every chiller stop read $0 on the Operation Dashboard until 2026-10-14.
 */
class OpsJobItemSalesWindowTest extends TestCase
{
    use RefreshDatabase;

    private int $jobCode = 900300;

    private function machine(string $type): Vend
    {
        $site = Customer::create(['name' => 'Site '.$type, 'code' => 10000 + $this->jobCode, 'operator_id' => 1, 'status_id' => Customer::STATUS_ACTIVE]);

        return Vend::create(['code' => 6000 + ($this->jobCode % 100), 'machine_type' => $type, 'is_active' => 1, 'operator_id' => 1, 'customer_id' => $site->id]);
    }

    private function stop(Vend $vend, string $completedAt): OpsJobItem
    {
        $job = OpsJob::create(['code' => $this->jobCode++, 'date' => substr($completedAt, 0, 10), 'status' => 1, 'operator_id' => 1]);

        return OpsJobItem::create([
            'ops_job_id' => $job->id, 'vend_id' => $vend->id, 'customer_id' => $vend->customer_id,
            'status' => OpsJob::STATUS_DELIVERED, 'completed_at' => Carbon::parse($completedAt),
        ]);
    }

    private function sale(Vend $vend, int $cents, string $paidAt, string $createdAt, array $extra = []): void
    {
        $t = VendTransaction::forceCreate([
            'order_id' => 'O-'.uniqid(), 'vend_id' => $vend->id, 'customer_id' => $vend->customer_id, 'vend_channel_id' => 0,
            'amount' => $cents, 'transaction_datetime' => Carbon::parse($paidAt), 'gst_vat_rate' => 0, 'operator_id' => 1,
            'settlement_status' => VendTransaction::SETTLEMENT_SETTLED,
        ] + $extra + ['qty' => 1, 'success_qty' => 1]);
        VendTransaction::whereKey($t->id)->update(['created_at' => Carbon::parse($createdAt)]);
    }

    public function test_a_chiller_stop_counts_its_orders_by_pay_time_not_pull_time(): void
    {
        $chiller = $this->machine(Vend::MACHINE_TYPE_SMART_CHILLER);
        $this->stop($chiller, '2026-09-16 19:59:34');
        $second = $this->stop($chiller, '2026-10-08 15:33:21');

        // Paid inside the window, pulled by the 2026-10-13 backfill.
        $this->sale($chiller, 290, '2026-09-17 12:00:00', '2026-10-13 13:00:00');
        $this->sale($chiller, 1240, '2026-10-05 09:00:00', '2026-10-13 13:00:00');
        // Paid after the stop — the NEXT stop's sale.
        $this->sale($chiller, 520, '2026-10-11 09:00:00', '2026-10-13 13:00:00');

        $this->assertTrue(app(OpsJobItemSalesWindow::class)->apply($second));

        $second->refresh();
        $this->assertSame(1530, (int) $second->acc_total_amount);
        $this->assertSame(2, (int) $second->acc_total_count);
    }

    public function test_a_vending_stop_still_counts_by_arrival(): void
    {
        $vm = $this->machine(Vend::MACHINE_TYPE_VENDING_MACHINE);
        $this->stop($vm, '2026-10-01 10:00:00');
        $second = $this->stop($vm, '2026-10-08 10:00:00');

        // Board clock says September, but it reached us inside the window: counted, as before.
        $this->sale($vm, 150, '2026-09-20 10:00:00', '2026-10-03 10:00:00');

        app(OpsJobItemSalesWindow::class)->apply($second);

        $this->assertSame(150, (int) $second->refresh()->acc_total_amount);
    }

    public function test_the_first_stop_has_no_window(): void
    {
        $chiller = $this->machine(Vend::MACHINE_TYPE_SMART_CHILLER);
        $first = $this->stop($chiller, '2026-09-16 19:59:34');

        $this->assertFalse(app(OpsJobItemSalesWindow::class)->apply($first));
    }

    public function test_the_nightly_command_recounts_chiller_stops_only(): void
    {
        $chiller = $this->machine(Vend::MACHINE_TYPE_SMART_CHILLER);
        $this->stop($chiller, now()->subDays(10)->toDateTimeString());
        $chillerStop = $this->stop($chiller, now()->subDays(2)->toDateTimeString());
        $this->sale($chiller, 860, now()->subDays(5)->toDateTimeString(), now()->toDateTimeString());

        $vm = $this->machine(Vend::MACHINE_TYPE_VENDING_MACHINE);
        $this->stop($vm, now()->subDays(10)->toDateTimeString());
        $vmStop = $this->stop($vm, now()->subDays(2)->toDateTimeString());
        $this->sale($vm, 100, now()->subDays(5)->toDateTimeString(), now()->subDays(5)->toDateTimeString());

        $this->artisan('ops-jobs:recompute-sales-window --dry-run')->assertSuccessful();
        $this->assertSame(0, (int) $chillerStop->refresh()->acc_total_amount, 'a dry run writes nothing');

        $this->artisan('ops-jobs:recompute-sales-window')->assertSuccessful();
        $this->assertSame(860, (int) $chillerStop->refresh()->acc_total_amount);
        $this->assertSame(0, (int) $vmStop->refresh()->acc_total_amount, 'a vending stop is left to its completion-time figure');
    }

    // Brian, 2026-12-04: Total Qty since the last refill is ITEMS sold, the sales count is Transactions.
    public function test_qty_counts_items_sold_and_transactions_separately(): void
    {
        $freezer = $this->machine(Vend::MACHINE_TYPE_SMART_FREEZER);
        $this->stop($freezer, '2026-11-22 09:00:00');
        $second = $this->stop($freezer, '2026-12-03 11:00:00');

        $this->sale($freezer, 900, '2026-11-25 10:00:00', '2026-11-25 10:00:00', ['qty' => 3, 'success_qty' => 3]);
        $this->sale($freezer, 300, '2026-11-26 10:00:00', '2026-11-26 10:00:00', ['qty' => 1, 'success_qty' => 1]);
        // A basket with one line that failed: two items went out, the money is kept.
        $this->sale($freezer, 600, '2026-11-27 10:00:00', '2026-11-27 10:00:00', ['qty' => 3, 'success_qty' => 2]);

        app(OpsJobItemSalesWindow::class)->apply($second);
        $second->refresh();

        $this->assertSame(1800, (int) $second->acc_total_amount);
        $this->assertSame(6, (int) $second->acc_total_count, 'items sold');
        $this->assertSame(3, (int) $second->acc_total_txn_count, 'transactions');
    }

    public function test_a_paid_sale_with_no_trade_counts_its_ordered_qty(): void
    {
        $vm = $this->machine(Vend::MACHINE_TYPE_VENDING_MACHINE);
        $this->stop($vm, '2026-11-01 10:00:00');
        $second = $this->stop($vm, '2026-11-08 10:00:00');
        $na = \App\Models\VendChannelError::firstOrCreate(['code' => 99], ['desc' => 'Machine transaction not found (NA)']);

        $this->sale($vm, 340, '2026-11-03 10:00:00', '2026-11-03 10:00:00', ['qty' => 2, 'success_qty' => 0, 'vend_channel_error_id' => $na->id]);

        app(OpsJobItemSalesWindow::class)->apply($second);

        $this->assertSame(2, (int) $second->refresh()->acc_total_count);
        $this->assertSame(1, (int) $second->acc_total_txn_count);
    }

    public function test_the_command_recounts_every_kind_with_all_types(): void
    {
        $vm = $this->machine(Vend::MACHINE_TYPE_VENDING_MACHINE);
        $this->stop($vm, now()->subDays(10)->toDateTimeString());
        $vmStop = $this->stop($vm, now()->subDays(2)->toDateTimeString());
        $this->sale($vm, 100, now()->subDays(5)->toDateTimeString(), now()->subDays(5)->toDateTimeString(), ['qty' => 2, 'success_qty' => 2]);

        $this->artisan('ops-jobs:recompute-sales-window --all-types')->assertSuccessful();

        $this->assertSame(2, (int) $vmStop->refresh()->acc_total_count);
        $this->assertSame(1, (int) $vmStop->acc_total_txn_count);
    }
}
