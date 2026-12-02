<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Operator;
use App\Models\OpsJob;
use App\Models\OpsJobItem;
use App\Models\OpsJobItemChannel;
use App\Models\Product;
use App\Models\ProductMovement;
use App\Models\StockLossRecord;
use App\Models\User;
use App\Models\Vend;
use App\Models\VendChannel;
use App\Models\VendChannelQtyAdjustment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Smart Freezer job item Driver tasks (Daniel's spec v8, 2026-11-28): the office ticks Stock-take /
 * Chk Expired/defect per SKU while Pending; on site the driver confirms the count before Stock In.
 * The worked example of spec section 3 is the main fixture.
 */
class FreezerStockTakeTest extends TestCase
{
    use RefreshDatabase;

    private Vend $vend;

    private OpsJob $job;

    private OpsJobItem $item;

    private User $driver;

    private User $planner;

    /** @var array<string, OpsJobItemChannel> by product code */
    private array $lines = [];

    /** @var array<string, VendChannel> by product code */
    private array $channels = [];

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        foreach (['read operations', 'update operations', 'admin-access operations', 'update ops-job-driver-tasks'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        // Operator 1 (with a country) owns the job; the page's shared props read the viewer's operator.
        if (! Operator::find(1)) {
            (new Operator)->forceFill(['id' => 1, 'code' => 'HIPL', 'name' => 'HIPL', 'country_id' => 1])->save();
        }
        $customer = Customer::create(['name' => 'Freezer Site', 'code' => 'FS1', 'operator_id' => 1, 'status_id' => Customer::STATUS_ACTIVE]);
        $this->vend = Vend::create(['code' => 50002, 'machine_type' => Vend::MACHINE_TYPE_SMART_FREEZER, 'is_active' => 1, 'operator_id' => 1,
            'customer_id' => $customer->id]);

        $this->driver = User::factory()->create(['operator_id' => 1]);
        foreach (['read operations', 'update operations', 'admin-access operations'] as $permission) {
            $this->driver->givePermissionTo($permission);
        }
        $this->planner = User::factory()->create(['operator_id' => 1]);
        foreach (['read operations', 'update operations', 'admin-access operations', 'update ops-job-driver-tasks'] as $permission) {
            $this->planner->givePermissionTo($permission);
        }

        $this->job = OpsJob::create(['code' => 902355, 'date' => now()->toDateString(), 'status' => 1, 'operator_id' => 1, 'delivered_by' => $this->driver->id]);
        $this->item = OpsJobItem::create(['ops_job_id' => $this->job->id, 'vend_id' => $this->vend->id, 'customer_id' => $customer->id,
            'status' => OpsJob::STATUS_PENDING]);

        // Spec section 3: code => [channel, system qty, capacity]
        foreach (['CC-01' => [11, 10, 10], 'E-01' => [13, 8, 8], 'A003' => [32, 20, 28], 'U-81' => [33, 28, 28]] as $code => [$slot, $qty, $cap]) {
            $product = Product::create(['code' => $code, 'name' => $code, 'freezer_slot_qty' => $cap]);
            $this->channels[$code] = VendChannel::create(['vend_id' => $this->vend->id, 'code' => $slot, 'product_id' => $product->id,
                'qty' => $qty, 'capacity' => $cap, 'amount' => 300, 'is_active' => 1]);
            $this->lines[$code] = OpsJobItemChannel::create(['ops_job_id' => $this->job->id, 'ops_job_item_id' => $this->item->id,
                'vend_channel_id' => $this->channels[$code]->id, 'vend_channel_code' => $slot, 'vend_code' => $this->vend->code,
                'product_id' => $product->id, 'qty' => $qty, 'capacity' => $cap]);
        }
    }

    private function tick(): void
    {
        $this->actingAs($this->planner)->postJson("/ops-jobs/items/{$this->item->id}/driver-tasks", ['lines' => [
            ['id' => $this->lines['CC-01']->id, 'stock_take' => true, 'check_expired' => true],
            ['id' => $this->lines['E-01']->id, 'stock_take' => false, 'check_expired' => true],
            ['id' => $this->lines['A003']->id, 'stock_take' => true, 'check_expired' => false],
        ]])->assertOk();
    }

    private function pick(): void
    {
        $this->item->forceFill(['status' => OpsJob::STATUS_PICKED, 'picked_at' => now()])->save();
    }

    /** The worked example's entries; $override replaces fields per product code. */
    private function entries(array $override = []): array
    {
        $base = [
            'CC-01' => ['system_qty' => 10, 'counted_qty' => 9, 'removed_qty' => 2],
            'E-01' => ['system_qty' => 8, 'counted_qty' => null, 'removed_qty' => 1],
            'A003' => ['system_qty' => 20, 'counted_qty' => 20, 'removed_qty' => null],
        ];

        return collect($base)->map(fn ($e, $code) => ['id' => $this->lines[$code]->id] + array_merge($e, $override[$code] ?? []))->values()->all();
    }

    private function confirm(array $override = [])
    {
        return $this->actingAs($this->driver)->postJson("/ops-jobs/items/{$this->item->id}/stock-take", ['entries' => $this->entries($override)]);
    }

    private function qty(string $code): int
    {
        return (int) $this->channels[$code]->fresh()->qty;
    }

    public function test_worked_example_sets_the_freezer_count_and_records_the_stock_loss(): void
    {
        $this->tick();
        $this->pick();

        $this->confirm()->assertOk();

        // New qty = system + total adjustment, in the ledger the freezer reads (spec section 3).
        $this->assertSame([7, 7, 20, 28], [$this->qty('CC-01'), $this->qty('E-01'), $this->qty('A003'), $this->qty('U-81')]);

        $cc = $this->lines['CC-01']->fresh();
        $this->assertSame([10, 9, 2, -1, -3], [$cc->stocktake_system_qty, $cc->stocktake_counted_qty, $cc->stocktake_removed_qty,
            $cc->stockTakeCountDiff(), $cc->stockTakeTotalAdjustment()]);
        $e = $this->lines['E-01']->fresh();
        $this->assertSame([8, null, 1, null, -1], [$e->stocktake_system_qty, $e->stocktake_counted_qty, $e->stocktake_removed_qty,
            $e->stockTakeCountDiff(), $e->stockTakeTotalAdjustment()]);
        $a = $this->lines['A003']->fresh();
        $this->assertSame([20, 20, null, 0, 0], [$a->stocktake_system_qty, $a->stocktake_counted_qty, $a->stocktake_removed_qty,
            $a->stockTakeCountDiff(), $a->stockTakeTotalAdjustment()]);
        $this->assertNull($this->lines['U-81']->fresh()->stocktake_system_qty);

        // R16: one row per reason per SKU, only where it is not zero — CC-01 −1 and −2, E-01 −1.
        $losses = StockLossRecord::orderBy('id')->get()->map(fn ($r) => [$r->channel_label, $r->reason, $r->qty])->all();
        $this->assertSame([
            ['11', StockLossRecord::REASON_COUNT_DIFF, -1],
            ['11', StockLossRecord::REASON_EXPIRED_DEFECT, -2],
            ['13', StockLossRecord::REASON_EXPIRED_DEFECT, -1],
        ], $losses);
        $this->assertSame(-4, (int) StockLossRecord::sum('qty'), 'banner total: count diff −1 + removed −3');

        // Nothing goes back to the warehouse; each qty change is in the Setting/Edit history.
        $this->assertSame(0, ProductMovement::count());
        $this->assertSame(2, VendChannelQtyAdjustment::where('source', VendChannelQtyAdjustment::SOURCE_OPS_JOB_STOCK_TAKE)->count());

        $item = $this->item->fresh();
        $this->assertNotNull($item->stocktake_confirmed_at);
        $this->assertSame($this->driver->id, (int) $item->stocktake_confirmed_by);
    }

    public function test_stock_in_waits_for_the_stock_take_then_adds_the_refill_on_the_new_count(): void
    {
        $this->tick();
        $this->pick();
        $stockIn = fn () => $this->actingAs($this->driver)->post("/ops-jobs/items/{$this->item->id}/confirm", [
            // The page sends the live qty and the refill; A003 stocks in 8 (Needed 28 − 20).
            'channels' => collect(['CC-01' => 0, 'E-01' => 0, 'A003' => 8, 'U-81' => 0])->map(fn ($refill, $code) => [
                'id' => $this->lines[$code]->id, 'qty' => $this->qty($code), 'refill' => $refill, 'capacity' => $this->channels[$code]->capacity,
            ])->values()->all(),
            'cash_amount' => 0, 'cashless_amount' => 0, 'temp_cash_amount_from_vmc' => 0,
        ]);

        $stockIn()->assertSessionHasErrors('stock_take');
        $this->assertSame(OpsJob::STATUS_PICKED, (string) $this->item->fresh()->status);

        $this->confirm()->assertOk();
        $stockIn()->assertSessionHasNoErrors();

        $this->assertSame(OpsJob::STATUS_DELIVERED, (string) $this->item->fresh()->status);
        $this->assertSame([7, 7, 28, 28], [$this->qty('CC-01'), $this->qty('E-01'), $this->qty('A003'), $this->qty('U-81')]);
        // The Stock In snapshot carries the counted qty, so freezer:rebuild-stock starts from it.
        $this->assertSame(7, (int) $this->lines['CC-01']->fresh()->qty);
    }

    public function test_an_item_with_no_ticks_stocks_in_as_today(): void
    {
        $this->pick();
        $this->actingAs($this->driver)->post("/ops-jobs/items/{$this->item->id}/confirm", [
            'channels' => [['id' => $this->lines['A003']->id, 'qty' => 20, 'refill' => 8, 'capacity' => 28]],
            'cash_amount' => 0, 'cashless_amount' => 0, 'temp_cash_amount_from_vmc' => 0,
        ])->assertSessionHasNoErrors();

        $this->assertSame(OpsJob::STATUS_DELIVERED, (string) $this->item->fresh()->status);
        $this->assertSame(28, $this->qty('A003'));
    }

    public function test_only_a_planner_ticks_and_only_while_pending(): void
    {
        $payload = ['lines' => [['id' => $this->lines['CC-01']->id, 'stock_take' => true]]];

        $this->actingAs($this->driver)->postJson("/ops-jobs/items/{$this->item->id}/driver-tasks", $payload)->assertForbidden();
        $this->assertFalse($this->lines['CC-01']->fresh()->task_stock_take);

        $this->actingAs($this->planner)->postJson("/ops-jobs/items/{$this->item->id}/driver-tasks", $payload)->assertOk();
        $this->assertTrue($this->lines['CC-01']->fresh()->task_stock_take);

        $this->pick();
        $this->actingAs($this->planner)->postJson("/ops-jobs/items/{$this->item->id}/driver-tasks",
            ['lines' => [['id' => $this->lines['CC-01']->id, 'stock_take' => false]]])->assertStatus(422);
        $this->assertTrue($this->lines['CC-01']->fresh()->task_stock_take);
    }

    public function test_confirm_refuses_an_unchosen_or_too_large_removed_qty(): void
    {
        $this->tick();
        $this->pick();

        $this->confirm(['E-01' => ['removed_qty' => null]])->assertStatus(422)->assertJsonPath('message', 'Choose Removed qty for E-01 (0 if none).');
        $this->confirm(['CC-01' => ['removed_qty' => 10]])->assertStatus(422);
        $this->confirm(['A003' => ['counted_qty' => -1]])->assertStatus(422);

        $this->assertSame(10, $this->qty('CC-01'));
        $this->assertSame(0, StockLossRecord::count());
        $this->assertNull($this->item->fresh()->stocktake_confirmed_at);

        // 0 is a choice.
        $this->confirm(['CC-01' => ['removed_qty' => 0], 'E-01' => ['removed_qty' => 0]])->assertOk();
        $this->assertSame([9, 8], [$this->qty('CC-01'), $this->qty('E-01')]);
    }

    /**
     * Job 61159 on 50001 (2026-12-02): CC-02 was ticked only for Chk Expired/defect and read 0 in the system, while
     * expired packs sat in the basket, so Removed could only be 0. A check-only SKU may now carry a count: Removed is
     * capped by it, and the difference is a count diff like on a Stock-take SKU.
     */
    public function test_a_check_only_sku_can_be_counted_up_before_removing(): void
    {
        $this->channels['E-01']->forceFill(['qty' => 0])->save();
        $this->tick();
        $this->pick();

        $this->confirm(['E-01' => ['system_qty' => 0, 'removed_qty' => 2]])->assertStatus(422);

        $this->confirm(['E-01' => ['system_qty' => 0, 'counted_qty' => 3, 'removed_qty' => 2]])->assertOk();
        $this->assertSame(1, $this->qty('E-01'));

        $e = $this->lines['E-01']->fresh();
        $this->assertSame([0, 3, 2, 3, 1], [$e->stocktake_system_qty, $e->stocktake_counted_qty, $e->stocktake_removed_qty,
            $e->stockTakeCountDiff(), $e->stockTakeTotalAdjustment()]);
        $losses = StockLossRecord::where('ops_job_item_channel_id', $e->id)->orderBy('id')->get()->map(fn ($r) => [$r->reason, $r->qty])->all();
        $this->assertSame([[StockLossRecord::REASON_COUNT_DIFF, 3], [StockLossRecord::REASON_EXPIRED_DEFECT, -2]], $losses);

        // Undo puts the system's 0 back.
        $this->actingAs($this->planner)->postJson("/ops-jobs/items/{$this->item->id}/stock-take/undo")->assertOk();
        $this->assertSame(0, $this->qty('E-01'));
    }

    public function test_confirm_refuses_when_a_sale_moved_the_count_since_the_page_loaded(): void
    {
        $this->tick();
        $this->pick();
        $this->channels['E-01']->update(['qty' => 7]); // a late TRADE

        $this->confirm()->assertStatus(422);
        $this->assertSame([10, 7], [$this->qty('CC-01'), $this->qty('E-01')], 'nothing moved');

        $this->confirm(['E-01' => ['system_qty' => 7]])->assertOk();
        $this->assertSame(6, $this->qty('E-01'));
    }

    public function test_a_second_confirm_is_refused(): void
    {
        $this->tick();
        $this->pick();
        $this->confirm()->assertOk();
        $this->confirm(['CC-01' => ['system_qty' => 7]])->assertStatus(422);
        $this->assertSame(7, $this->qty('CC-01'));
        $this->assertSame(3, StockLossRecord::count());
    }

    public function test_undo_puts_the_count_back_and_undo_picked_waits_for_it(): void
    {
        $this->tick();
        $this->pick();
        $this->confirm()->assertOk();

        // Undo Picked would rewrite the lines' qty: refused while the stock-take stands.
        $this->actingAs($this->planner)->post("/ops-jobs/items/{$this->item->id}/undo-status")->assertSessionHasErrors('stock_take');
        $this->assertSame(OpsJob::STATUS_PICKED, (string) $this->item->fresh()->status);

        // Only a planner undoes.
        $this->actingAs($this->driver)->postJson("/ops-jobs/items/{$this->item->id}/stock-take/undo")->assertForbidden();
        $this->actingAs($this->planner)->postJson("/ops-jobs/items/{$this->item->id}/stock-take/undo")->assertOk();

        $this->assertSame([10, 8, 20], [$this->qty('CC-01'), $this->qty('E-01'), $this->qty('A003')]);
        $this->assertNull($this->item->fresh()->stocktake_confirmed_at);
        $this->assertSame(3, StockLossRecord::whereNotNull('reversed_at')->count());
        $this->assertSame(0, StockLossRecord::active()->count());
        $this->assertTrue($this->lines['CC-01']->fresh()->task_stock_take, 'the ticks stay');

        // The driver can count again.
        $this->confirm()->assertOk();
        $this->assertSame(7, $this->qty('CC-01'));
        $this->assertSame(3, StockLossRecord::active()->count());
    }

    public function test_a_stock_action_clears_the_ticks(): void
    {
        $this->tick();
        $this->actingAs($this->planner)->post("/ops-jobs/items/{$this->item->id}/update/stock-action", ['stock_action_type' => 'onsite_adjustment']);

        $this->assertSame(0, OpsJobItemChannel::where('task_stock_take', true)->orWhere('task_check_expired', true)->count());
    }

    /**
     * Brian, 2026-12-02: "stock take enabled in both Smart Freezer and the City Box". A CityBox chiller item gets the
     * same ticks, count, confirm and undo; the door counts as open once its door-open log has an opened row since
     * the pick (any page), and the new count is ours (ChillerStockLedger) until Stock In pushes it to CityBox.
     */
    public function test_a_citybox_chiller_item_has_the_same_stock_take(): void
    {
        $this->vend->forceFill(['machine_type' => Vend::MACHINE_TYPE_SMART_CHILLER])->save();
        $this->tick();
        $this->pick();
        $prop = fn () => $this->actingAs($this->driver)->get("/ops-jobs/items/{$this->item->id}/edit");

        $prop()->assertInertia(fn ($page) => $page->where('freezerStockTake.applies', true)->where('freezerStockTake.door_opened', null));

        // A door opened before the pick is another visit; one after it opens the boxes, whoever opened it.
        \App\Models\CityboxDoorOpenLog::create(['vend_id' => $this->vend->id, 'citybox_equipment_id' => 'E1', 'user_id' => $this->planner->id,
            'source' => 'vend_settings', 'requested_at' => now()->subHour(), 'result' => \App\Models\CityboxDoorOpenLog::RESULT_OPENED]);
        $prop()->assertInertia(fn ($page) => $page->where('freezerStockTake.door_opened', null));
        \App\Models\CityboxDoorOpenLog::create(['vend_id' => $this->vend->id, 'citybox_equipment_id' => 'E1', 'user_id' => $this->driver->id,
            'source' => 'ops_job_item_page', 'requested_at' => now()->addMinute(), 'result' => \App\Models\CityboxDoorOpenLog::RESULT_OPENED]);
        $prop()->assertInertia(fn ($page) => $page->where('freezerStockTake.door_opened.by', $this->driver->name));

        $this->confirm()->assertOk();
        $this->assertSame([7, 7, 20, 28], [$this->qty('CC-01'), $this->qty('E-01'), $this->qty('A003'), $this->qty('U-81')]);
        $this->assertSame(3, (int) StockLossRecord::count());
        $prop()->assertInertia(fn ($page) => $page->where('opsJobItem.data.status_name', 'Stock Take')->where('opsJobItem.data.status_step', 3));

        $this->actingAs($this->planner)->postJson("/ops-jobs/items/{$this->item->id}/stock-take/undo")->assertOk();
        $this->assertSame([10, 8], [$this->qty('CC-01'), $this->qty('E-01')]);
    }

    /**
     * Brian, 2026-12-02: "allow onsite staffs to add channels for stock-take and check defect". Once Picked and before
     * the confirm the driver adds SKUs; the office's ticks stay; an on-site add can come off again; with nothing
     * marked by the office, an on-site add still makes Stock In wait for the count.
     */
    public function test_the_driver_adds_skus_to_the_stock_take_on_site(): void
    {
        $onSite = fn (string $code, bool $stockTake, bool $check) => $this->actingAs($this->driver)
            ->postJson("/ops-jobs/items/{$this->item->id}/stock-take/lines",
                ['line_id' => $this->lines[$code]->id, 'stock_take' => $stockTake, 'check_expired' => $check]);

        // Pending: the office's job, not the driver's.
        $onSite('U-81', false, true)->assertStatus(422);

        $this->tick();
        $this->pick();

        // U-81 added on site for the check, then for the count too; who and when are kept.
        $onSite('U-81', false, true)->assertOk();
        $onSite('U-81', true, true)->assertOk();
        $u = $this->lines['U-81']->fresh();
        $this->assertSame([true, true, $this->driver->id], [$u->task_stock_take, $u->task_check_expired, (int) $u->task_added_by]);
        $this->assertNotNull($u->task_added_at);

        // The office's ticks cannot come off on site, but the task it left off can be added (A003: stock-take only).
        $onSite('CC-01', false, true)->assertStatus(422);
        $onSite('A003', true, true)->assertOk();
        $a = $this->lines['A003']->fresh();
        $this->assertSame([true, true, null], [$a->task_stock_take, $a->task_check_expired, $a->task_added_by]);

        // An on-site add comes off again, and forgets who added it.
        $onSite('U-81', false, false)->assertOk();
        $u = $this->lines['U-81']->fresh();
        $this->assertSame([false, false, null, null], [$u->task_stock_take, $u->task_check_expired, $u->task_added_by, $u->task_added_at]);

        // Added on site, counted like any other: U-81 had 28, 1 expired came out.
        $onSite('U-81', false, true)->assertOk();
        $this->actingAs($this->driver)->postJson("/ops-jobs/items/{$this->item->id}/stock-take", ['entries' => [
            ['id' => $this->lines['CC-01']->id, 'system_qty' => 10, 'counted_qty' => 10, 'removed_qty' => 0],
            ['id' => $this->lines['E-01']->id, 'system_qty' => 8, 'counted_qty' => null, 'removed_qty' => 0],
            ['id' => $this->lines['A003']->id, 'system_qty' => 20, 'counted_qty' => 20, 'removed_qty' => 0],
            ['id' => $this->lines['U-81']->id, 'system_qty' => 28, 'counted_qty' => null, 'removed_qty' => 1],
        ]])->assertOk();
        $this->assertSame(27, $this->qty('U-81'));

        // Confirmed: no more changes until it is undone.
        $onSite('U-81', false, false)->assertStatus(422);
    }

    public function test_with_nothing_marked_an_on_site_add_makes_stock_in_wait_for_the_count(): void
    {
        $this->pick();
        $this->actingAs($this->driver)->postJson("/ops-jobs/items/{$this->item->id}/stock-take/lines",
            ['line_id' => $this->lines['E-01']->id, 'stock_take' => false, 'check_expired' => true])->assertOk();

        $this->actingAs($this->driver)->post("/ops-jobs/items/{$this->item->id}/confirm", [
            'channels' => [], 'cash_amount' => 0, 'cashless_amount' => 0, 'temp_cash_amount_from_vmc' => 0,
        ])->assertSessionHasErrors('stock_take');

        $this->actingAs($this->driver)->get("/ops-jobs/items/{$this->item->id}/edit")
            ->assertInertia(fn ($page) => $page->where('opsJobItem.data.opsJobItemChannels.1.task_added_on_site', true));
    }

    public function test_vending_items_are_refused(): void
    {
        $vending = Vend::create(['code' => 2031, 'is_active' => 1, 'operator_id' => 1, 'customer_id' => $this->item->customer_id]);
        $item = OpsJobItem::create(['ops_job_id' => $this->job->id, 'vend_id' => $vending->id, 'customer_id' => $this->item->customer_id,
            'status' => OpsJob::STATUS_PENDING]);

        $this->actingAs($this->planner)->postJson("/ops-jobs/items/{$item->id}/driver-tasks", ['lines' => [['id' => 1, 'stock_take' => true]]])
            ->assertStatus(422);
        $this->actingAs($this->driver)->postJson("/ops-jobs/items/{$item->id}/stock-take", ['entries' => [['id' => 1, 'system_qty' => 0]]])
            ->assertStatus(422);
    }

    /** A later visit's item with the same four lines (no ticks), for the "last done" dates. */
    private function nextVisit(array $productAt = []): OpsJobItem
    {
        $item = OpsJobItem::create(['ops_job_id' => $this->job->id, 'vend_id' => $this->vend->id, 'customer_id' => $this->item->customer_id,
            'status' => OpsJob::STATUS_PENDING]);
        foreach ($this->lines as $code => $line) {
            OpsJobItemChannel::create(['ops_job_id' => $this->job->id, 'ops_job_item_id' => $item->id,
                'vend_channel_id' => $line->vend_channel_id, 'vend_channel_code' => $line->vend_channel_code, 'vend_code' => $this->vend->code,
                'product_id' => $productAt[$line->vend_channel_code] ?? $line->product_id, 'qty' => 5, 'capacity' => 10]);
        }

        return $item;
    }

    /** @return array<string, array<string, mixed>> by product code */
    private function lastDoneByCode(OpsJobItem $item): array
    {
        $done = \App\Services\Freezer\FreezerStockTake::lastDone($item);
        $out = [];
        foreach ($item->opsJobItemChannels()->with('product:id,code')->get() as $line) {
            if (isset($done[$line->id])) {
                $out[$line->product->code] = $done[$line->id];
            }
        }

        return $out;
    }

    public function test_each_tick_shows_when_its_task_was_last_confirmed_for_that_sku_in_that_basket(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-28 14:53:00'));
        $this->assertSame([], \App\Services\Freezer\FreezerStockTake::lastDone($this->item), 'never counted: blank');

        $this->tick();
        $this->pick();
        $this->confirm()->assertOk();
        $this->item->forceFill(['status' => OpsJob::STATUS_DELIVERED, 'completed_at' => now()])->save();

        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-01 09:00:00'));
        $next = $this->nextVisit();
        $at = '261128 14:53';
        $this->assertSame([
            'CC-01' => ['stock_take_at' => $at, 'stock_take_days' => 3, 'check_expired_at' => $at, 'check_expired_days' => 3],
            'E-01' => ['stock_take_at' => null, 'stock_take_days' => null, 'check_expired_at' => $at, 'check_expired_days' => 3],
            'A003' => ['stock_take_at' => $at, 'stock_take_days' => 3, 'check_expired_at' => null, 'check_expired_days' => null],
        ], $this->lastDoneByCode($next), 'U-81 was never ticked: blank');

        // The page carries them, keyed by line id.
        $line = $next->opsJobItemChannels()->where('vend_channel_code', 11)->first();
        $this->actingAs($this->planner)->get("/ops-jobs/items/{$next->id}/edit")
            ->assertInertia(fn ($page) => $page->where("freezerStockTake.last_done.{$line->id}.stock_take_at", '261128 14:53'));

        // Basket 11 held another SKU on a completed visit since: CC-01's dates start over there.
        $other = Product::create(['code' => 'X-99', 'name' => 'X-99']);
        $between = $this->nextVisit([11 => $other->id]);
        $between->forceFill(['status' => OpsJob::STATUS_DELIVERED, 'completed_at' => now()])->save();
        $this->assertArrayNotHasKey('CC-01', $this->lastDoneByCode($this->nextVisit()));
        $this->assertArrayHasKey('E-01', $this->lastDoneByCode($this->nextVisit()));
    }

    public function test_an_undone_stock_take_is_not_a_last_done_date(): void
    {
        $this->tick();
        $this->pick();
        $this->confirm()->assertOk();
        $this->assertArrayHasKey('CC-01', $this->lastDoneByCode($this->item));

        $this->actingAs($this->planner)->postJson("/ops-jobs/items/{$this->item->id}/stock-take/undo")->assertOk();
        $this->assertSame([], $this->lastDoneByCode($this->item));
    }

    /** Brian, 2026-12-02: a confirmed stock-take reads "Stock Take" until Stock In; the stored status stays Picked. */
    public function test_a_confirmed_stock_take_reads_as_the_stock_take_status(): void
    {
        $this->tick();
        $this->pick();
        $statusName = fn () => $this->actingAs($this->planner)->get("/ops-jobs/items/{$this->item->id}/edit")
            ->assertInertia(fn ($page) => $page->where('opsJobItem.data.status', 2));

        $statusName()->assertInertia(fn ($page) => $page->where('opsJobItem.data.status_name', 'Picked')
            ->where('opsJobItem.data.status_step', 2));

        $this->confirm()->assertOk();
        $this->assertSame(OpsJob::STATUS_PICKED, (string) $this->item->fresh()->status);
        // The job page's list too (it loads items with its own column list).
        $this->actingAs($this->planner)->get("/ops-jobs/{$this->job->id}/edit")
            ->assertInertia(fn ($page) => $page->where('opsJob.data.opsJobItems.0.status_step', 3)
                ->where('opsJob.data.opsJobItems.0.status_name', 'Stock Take')
                ->where('opsJob.data.opsJobItems.0.has_stock_take_step', true));
        $statusName()->assertInertia(fn ($page) => $page->where('opsJobItem.data.status_name', 'Stock Take')
            ->where('opsJobItem.data.status_step', 3));

        $this->actingAs($this->planner)->postJson("/ops-jobs/items/{$this->item->id}/stock-take/undo")->assertOk();
        $statusName()->assertInertia(fn ($page) => $page->where('opsJobItem.data.status_name', 'Picked'));
    }

    public function test_the_edit_page_carries_the_driver_tasks(): void
    {
        $this->tick();
        $this->actingAs($this->planner)->get("/ops-jobs/items/{$this->item->id}/edit")
            ->assertInertia(fn ($page) => $page
                ->where('freezerStockTake.can_plan', true)
                ->where('freezerStockTake.applies', true)
                ->where('freezerStockTake.door_opened', null)
                ->where('opsJobItem.data.opsJobItemChannels.0.task_stock_take', true));

        $this->actingAs($this->driver)->get("/ops-jobs/items/{$this->item->id}/edit")
            ->assertInertia(fn ($page) => $page->where('freezerStockTake.can_plan', false));
    }
}
