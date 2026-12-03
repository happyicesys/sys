<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Operator;
use App\Models\OpsJob;
use App\Models\OpsJobItem;
use App\Models\OpsJobItemChannel;
use App\Models\Product;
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
 * Smart Freezer Stock In on one page (Daniel + Brian's call, 2026-12-03): the office ticks whole baskets, the driver
 * counts them beside Stock In, and one confirm (with the after photo) saves the count and the refill together.
 */
class FreezerOnePageStockInTest extends TestCase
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
        foreach (['read operations', 'update operations', 'admin-access operations', 'create operations', 'update ops-job-driver-tasks'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        if (! Operator::find(1)) {
            (new Operator)->forceFill(['id' => 1, 'code' => 'HIPL', 'name' => 'HIPL', 'country_id' => 1])->save();
        }
        $this->driver = User::factory()->create(['operator_id' => 1]);
        $this->planner = User::factory()->create(['operator_id' => 1]);
        $this->driver->givePermissionTo(['read operations', 'update operations', 'admin-access operations']);
        $this->planner->givePermissionTo(['read operations', 'create operations', 'update operations', 'admin-access operations', 'update ops-job-driver-tasks']);

        $this->vend = $this->machine(Vend::MACHINE_TYPE_SMART_FREEZER, 50002);
        $this->job = OpsJob::create(['code' => 902355, 'date' => now()->toDateString(), 'status' => 1, 'operator_id' => 1, 'delivered_by' => $this->driver->id]);
        $this->item = $this->item($this->vend, OpsJobItem::FLOW_ONE_PAGE);
        // code => [channel, qty, capacity]: basket 1 has two SKUs, baskets 2 and 6 one each
        foreach (['CC-01' => [11, 10, 10], 'E-01' => [12, 6, 8], 'U-12' => [21, 40, 48], 'U-01' => [61, 23, 24]] as $code => [$slot, $qty, $cap]) {
            $product = Product::create(['code' => $code, 'name' => $code, 'freezer_slot_qty' => $cap]);
            $this->channels[$code] = VendChannel::create(['vend_id' => $this->vend->id, 'code' => $slot, 'product_id' => $product->id,
                'qty' => $qty, 'capacity' => $cap, 'amount' => 300, 'is_active' => 1]);
            $this->lines[$code] = OpsJobItemChannel::create(['ops_job_id' => $this->job->id, 'ops_job_item_id' => $this->item->id,
                'vend_channel_id' => $this->channels[$code]->id, 'vend_channel_code' => $slot, 'vend_code' => $this->vend->code,
                'product_id' => $product->id, 'qty' => $qty, 'capacity' => $cap]);
        }
    }

    private function machine(string $type, int $code): Vend
    {
        $customer = Customer::create(['name' => 'Site '.$code, 'code' => 'S'.$code, 'operator_id' => 1, 'status_id' => Customer::STATUS_ACTIVE]);

        return Vend::create(['code' => $code, 'machine_type' => $type, 'is_active' => 1, 'operator_id' => 1, 'customer_id' => $customer->id]);
    }

    private function item(Vend $vend, ?string $flow): OpsJobItem
    {
        return OpsJobItem::create(['ops_job_id' => $this->job->id, 'vend_id' => $vend->id, 'customer_id' => $vend->customer_id,
            'status' => OpsJob::STATUS_PENDING, 'stock_in_flow' => $flow]);
    }

    private function basket(int $basket, bool $on, ?User $by = null)
    {
        return $this->actingAs($by ?? $this->planner)->postJson("/ops-jobs/items/{$this->item->id}/driver-tasks/basket", ['basket' => $basket, 'on' => $on]);
    }

    private function pick(): void
    {
        $this->item->forceFill(['status' => OpsJob::STATUS_PICKED, 'picked_at' => now()])->save();
    }

    private function afterPhoto(): void
    {
        $this->item->attachments()->create(['type' => OpsJobItem::PHOTO_RESTOCK_AFTER, 'full_url' => 'https://x/a.jpg', 'local_url' => 'a.jpg']);
    }

    /** @param array<string, array<string, mixed>> $counts product code => counted / removed */
    private function stockIn(array $refills, array $counts = [], array $systemQty = [])
    {
        return $this->actingAs($this->driver)->post("/ops-jobs/items/{$this->item->id}/confirm", [
            'channels' => collect($this->lines)->map(fn ($l, $code) => ['id' => $l->id, 'qty' => (int) $this->channels[$code]->fresh()->qty,
                'capacity' => (int) $l->capacity, 'picked' => 0, 'refill' => $refills[$code] ?? 0])->values()->all(),
            'stock_take_entries' => collect($counts)->map(fn ($c, $code) => ['id' => $this->lines[$code]->id,
                'system_qty' => $systemQty[$code] ?? (int) $this->channels[$code]->fresh()->qty,
                'counted_qty' => $c['counted'], 'removed_qty' => $c['removed']])->values()->all(),
        ]);
    }

    private function qty(string $code): int
    {
        return (int) $this->channels[$code]->fresh()->qty;
    }

    private function itemStatus(): string
    {
        return (string) $this->item->fresh()->status;
    }

    public function test_one_tick_marks_every_sku_of_the_basket_for_both_tasks(): void
    {
        $this->basket(1, true)->assertOk();

        foreach (['CC-01', 'E-01'] as $code) {
            $this->assertTrue($this->lines[$code]->fresh()->task_stock_take);
            $this->assertTrue($this->lines[$code]->fresh()->task_check_expired);
        }
        $this->assertFalse($this->lines['U-12']->fresh()->hasDriverTask());

        $this->basket(1, false)->assertOk();
        $this->assertFalse($this->lines['CC-01']->fresh()->hasDriverTask());
    }

    public function test_only_a_planner_ticks_while_pending_and_a_single_sku_cannot_be_ticked(): void
    {
        $this->basket(1, true, $this->driver)->assertForbidden();
        $this->basket(3, true)->assertStatus(422); // no SKU in basket 3
        $this->basket(7, true)->assertStatus(422);
        $this->actingAs($this->planner)->postJson("/ops-jobs/items/{$this->item->id}/driver-tasks",
            ['lines' => [['id' => $this->lines['CC-01']->id, 'stock_take' => true]]])->assertStatus(422);
    }

    public function test_stock_in_saves_the_count_and_the_refill_together(): void
    {
        $this->basket(1, true)->assertOk();
        $this->pick();
        $this->afterPhoto();

        // CC-01: 10 in the system, 9 counted, 2 expired out, 3 in = 10. E-01: 6 counted 6, 2 in = 8. U-12 not counted: 40 + 5.
        $this->stockIn(['CC-01' => 3, 'E-01' => 2, 'U-12' => 5], ['CC-01' => ['counted' => 9, 'removed' => 2], 'E-01' => ['counted' => 6, 'removed' => 0]])
            ->assertSessionHasNoErrors();

        $this->assertSame(OpsJob::STATUS_DELIVERED, $this->itemStatus());
        $this->assertSame([10, 8, 45, 23], [$this->qty('CC-01'), $this->qty('E-01'), $this->qty('U-12'), $this->qty('U-01')]);
        $line = $this->lines['CC-01']->fresh();
        $this->assertSame([10, 9, 2, -3], [(int) $line->stocktake_system_qty, (int) $line->stocktake_counted_qty, (int) $line->stocktake_removed_qty, (int) $line->stocktake_applied_qty]);
        // The line's snapshot is the counted figure, the refill on top of it.
        $this->assertSame([7, 7, 3], [(int) $line->qty, (int) $line->actual_before_qty, (int) $line->actual_qty]);
        $this->assertSame([-1, -2], StockLossRecord::orderBy('id')->pluck('qty')->map(fn ($q) => (int) $q)->all());
        $this->assertSame(1, VendChannelQtyAdjustment::count());
        $this->assertNotNull($this->item->fresh()->stocktake_confirmed_at);
        $this->assertSame($this->driver->id, (int) $this->item->fresh()->stocktake_confirmed_by);
    }

    public function test_stock_in_needs_the_after_photo_and_every_ticked_sku(): void
    {
        $this->basket(1, true)->assertOk();
        $this->pick();
        $counts = ['CC-01' => ['counted' => 10, 'removed' => 0], 'E-01' => ['counted' => 6, 'removed' => 0]];

        $this->stockIn([], $counts)->assertSessionHasErrors('after_photo');
        $this->afterPhoto();
        $this->stockIn(['U-12' => 5], ['CC-01' => $counts['CC-01']])->assertSessionHasErrors('stock_take');
        $this->stockIn(['U-12' => 5], [])->assertSessionHasErrors('stock_take');
        $this->stockIn(['U-12' => 5], ['CC-01' => ['counted' => 1, 'removed' => 3], 'E-01' => $counts['E-01']])->assertSessionHasErrors('stock_take');

        $this->assertSame(OpsJob::STATUS_PICKED, $this->itemStatus());
        $this->assertSame([10, 6, 40], [$this->qty('CC-01'), $this->qty('E-01'), $this->qty('U-12')]);
        $this->assertSame(0, StockLossRecord::count());

        $this->stockIn(['U-12' => 5], $counts)->assertSessionHasNoErrors();
        $this->assertSame(45, $this->qty('U-12'));
    }

    public function test_a_sale_while_the_driver_counted_refuses_the_whole_stock_in(): void
    {
        $this->basket(1, true)->assertOk();
        $this->pick();
        $this->afterPhoto();
        $this->channels['CC-01']->update(['qty' => 9]);

        $this->stockIn(['U-12' => 5], ['CC-01' => ['counted' => 10, 'removed' => 0], 'E-01' => ['counted' => 6, 'removed' => 0]], ['CC-01' => 10])
            ->assertSessionHasErrors('stock_take');

        $this->assertSame([9, 40], [$this->qty('CC-01'), $this->qty('U-12')]);
        $this->assertSame(OpsJob::STATUS_PICKED, $this->itemStatus());
    }

    public function test_an_item_with_no_basket_ticked_stocks_in_with_the_photo_only(): void
    {
        $this->pick();
        $this->afterPhoto();
        $this->stockIn(['U-01' => 1])->assertSessionHasNoErrors();

        $this->assertSame(24, $this->qty('U-01'));
        $this->assertNull($this->item->fresh()->stocktake_confirmed_at);
    }

    public function test_a_second_tap_stocks_in_once(): void
    {
        $this->basket(6, true)->assertOk();
        $this->pick();
        $this->afterPhoto();
        $this->stockIn(['U-01' => 1], ['U-01' => ['counted' => 22, 'removed' => 0]])->assertSessionHasNoErrors();
        $this->assertSame(23, $this->qty('U-01'));

        $this->stockIn(['U-01' => 1], ['U-01' => ['counted' => 22, 'removed' => 0]]);
        $this->assertSame(23, $this->qty('U-01'));
        $this->assertSame(1, StockLossRecord::count());
    }

    public function test_undo_stock_in_takes_back_the_refill_and_the_count(): void
    {
        $this->basket(1, true)->assertOk();
        $this->pick();
        $this->afterPhoto();
        $this->stockIn(['CC-01' => 3], ['CC-01' => ['counted' => 9, 'removed' => 2], 'E-01' => ['counted' => 6, 'removed' => 0]])->assertSessionHasNoErrors();
        $this->assertSame(10, $this->qty('CC-01'));

        $this->actingAs($this->planner)->post("/ops-jobs/items/{$this->item->id}/undo-status")->assertSessionHasNoErrors();

        $this->assertSame(OpsJob::STATUS_PICKED, $this->itemStatus());
        $this->assertSame(10, $this->qty('CC-01')); // 10 at the start
        $this->assertNull($this->item->fresh()->stocktake_confirmed_at);
        $this->assertSame(2, StockLossRecord::whereNotNull('reversed_at')->count());
        $this->assertTrue($this->lines['CC-01']->fresh()->task_stock_take, 'the ticks stay');
        // and it can be stocked in again with another count
        $this->stockIn(['CC-01' => 1], ['CC-01' => ['counted' => 8, 'removed' => 0], 'E-01' => ['counted' => 6, 'removed' => 0]])->assertSessionHasNoErrors();
        $this->assertSame(9, $this->qty('CC-01'));
    }

    public function test_the_driver_adds_a_basket_on_site_and_cannot_take_off_the_offices(): void
    {
        $this->basket(1, true)->assertOk();
        $this->pick();

        $this->basket(6, true, $this->driver)->assertOk();
        $this->assertSame($this->driver->id, (int) $this->lines['U-01']->fresh()->task_added_by);
        $this->basket(1, false, $this->driver)->assertStatus(422);
        $this->basket(6, false, $this->driver)->assertOk();
        $this->assertFalse($this->lines['U-01']->fresh()->hasDriverTask());
        $this->assertNull($this->lines['U-01']->fresh()->task_added_by);

        $stranger = User::factory()->create(['operator_id' => 1]);
        $stranger->givePermissionTo('read operations');
        $this->basket(6, true, $stranger)->assertForbidden();
    }

    public function test_a_sku_added_to_a_ticked_basket_is_counted_with_it(): void
    {
        $this->basket(1, true)->assertOk();
        $product = Product::create(['code' => 'NEW', 'name' => 'NEW']);
        VendChannel::create(['vend_id' => $this->vend->id, 'code' => 13, 'product_id' => $product->id, 'qty' => 0, 'capacity' => 8, 'amount' => 300, 'is_active' => 1]);

        $this->actingAs($this->planner)->post("/ops-jobs/items/{$this->item->id}/add-channel", ['channel_code' => 13, 'picked_qty' => 5])->assertSessionMissing('error')->assertRedirect();

        $this->assertTrue(OpsJobItemChannel::where('vend_channel_code', 13)->firstOrFail()->task_stock_take);
    }

    public function test_the_separate_stock_take_is_refused_and_stock_in_does_not_wait_for_it(): void
    {
        $this->basket(6, true)->assertOk();
        $this->pick();
        $this->actingAs($this->driver)->postJson("/ops-jobs/items/{$this->item->id}/stock-take",
            ['entries' => [['id' => $this->lines['U-01']->id, 'system_qty' => 23, 'counted_qty' => 23, 'removed_qty' => 0]]])->assertStatus(422);
        $this->assertSame(23, $this->qty('U-01'));
    }

    public function test_statuses_are_numbered_without_stock_take(): void
    {
        $step = fn () => $this->actingAs($this->planner)->get("/ops-jobs/items/{$this->item->id}/edit")->viewData('page')['props']['opsJobItem']['data'];
        $this->assertSame(1, $step()['status_step']);
        $this->pick();
        $this->assertSame([2, 'Picked', true, false], [$step()['status_step'], $step()['status_name'], $step()['one_page_stock_in'], $step()['keeps_stock_take_status']]);
        $this->item->forceFill(['status' => OpsJob::STATUS_DELIVERED])->save();
        $this->assertSame(3, $step()['status_step']);
        $this->item->forceFill(['status' => OpsJob::STATUS_VERIFIED])->save();
        $this->assertSame(4, $step()['status_step']);
    }

    public function test_a_chiller_and_an_older_freezer_item_keep_the_stock_take_status(): void
    {
        $chiller = $this->machine(Vend::MACHINE_TYPE_SMART_CHILLER, 6003);
        foreach ([$this->item($chiller, OpsJobItem::stockInFlowFor($chiller)), $this->item($this->vend, null)] as $item) {
            $item->forceFill(['status' => OpsJob::STATUS_DELIVERED])->save();
            $data = $this->actingAs($this->planner)->get("/ops-jobs/items/{$item->id}/edit")->viewData('page')['props']['opsJobItem']['data'];
            $this->assertSame([4, true, false], [$data['status_step'], $data['keeps_stock_take_status'], $data['one_page_stock_in']]);
        }
    }

    public function test_only_a_freezer_item_created_now_starts_on_one_page(): void
    {
        $this->assertSame(OpsJobItem::FLOW_ONE_PAGE, OpsJobItem::stockInFlowFor($this->vend));
        $this->assertNull(OpsJobItem::stockInFlowFor($this->machine(Vend::MACHINE_TYPE_SMART_CHILLER, 6003)));
        $this->assertNull(OpsJobItem::stockInFlowFor($this->machine('vending_machine', 2031)));
        $this->assertNull(OpsJobItem::stockInFlowFor(null));
    }

    public function test_the_job_page_lists_the_item_without_a_stock_take_step(): void
    {
        $this->basket(1, true)->assertOk();
        $this->pick();
        $row = $this->actingAs($this->planner)->get("/ops-jobs/{$this->job->id}/edit")->viewData('page')['props']['opsJob']['data']['opsJobItems'][0];

        $this->assertSame([2, false, true], [$row['status_step'], $row['has_stock_take_step'], $row['one_page_stock_in']]);
    }
}
