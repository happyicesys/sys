<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Operator;
use App\Models\OpsJob;
use App\Models\OpsJobItem;
use App\Models\Product;
use App\Models\User;
use App\Models\Vend;
use App\Models\VendChannel;
use App\Services\Freezer\FreezerRowRotation;
use App\Support\FreezerBasket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * A new Smart Freezer job item gets the due row of baskets ticked (Brian, 2026-12-03): 20s & 50s, 30s & 60s, 10s & 40s,
 * read from the confirmed counts still in the database.
 */
class FreezerRowRotationTest extends TestCase
{
    use RefreshDatabase;

    private Vend $vend;

    private User $planner;

    private int $code = 902400;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        foreach (['read operations', 'update operations', 'admin-access operations', 'create operations', 'delete operations', 'update ops-job-driver-tasks'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        if (! Operator::find(1)) {
            (new Operator)->forceFill(['id' => 1, 'code' => 'HIPL', 'name' => 'HIPL', 'country_id' => 1])->save();
        }
        $this->planner = User::factory()->create(['operator_id' => 1]);
        $this->planner->givePermissionTo(Permission::all());
        $this->vend = $this->freezer(50002);
    }

    private function freezer(int $code, array $slots = [11, 12, 21, 31, 41, 51, 61], string $type = Vend::MACHINE_TYPE_SMART_FREEZER): Vend
    {
        $customer = Customer::create(['name' => 'Site '.$code, 'code' => 'S'.$code, 'operator_id' => 1, 'status_id' => Customer::STATUS_ACTIVE]);
        $vend = Vend::create(['code' => $code, 'machine_type' => $type, 'is_active' => 1, 'operator_id' => 1, 'customer_id' => $customer->id]);
        foreach ($slots as $slot) {
            $product = Product::create(['code' => "P$code-$slot", 'name' => "P$code-$slot", 'freezer_slot_qty' => 10]);
            VendChannel::create(['vend_id' => $vend->id, 'code' => $slot, 'product_id' => $product->id, 'qty' => 5, 'capacity' => 10, 'amount' => 300, 'is_active' => 1]);
        }

        return $vend;
    }

    /** A job with the machine put on it through the real route. */
    private function newItem(?Vend $vend = null, ?string $date = null): OpsJobItem
    {
        $vend ??= $this->vend;
        $job = OpsJob::create(['code' => ++$this->code, 'date' => $date ?? now()->toDateString(), 'status' => 1, 'operator_id' => 1, 'delivered_by' => $this->planner->id]);
        $this->actingAs($this->planner)->post("/ops-jobs/{$job->id}/item/create", ['vend_id' => $vend->id])->assertSessionHasNoErrors();

        return OpsJobItem::where('ops_job_id', $job->id)->where('vend_id', $vend->id)->firstOrFail();
    }

    /** @return array<int, int> */
    private function ticked(OpsJobItem $item): array
    {
        return $item->opsJobItemChannels()->where('task_stock_take', true)->where('task_check_expired', true)->whereNull('task_added_by')
            ->pluck('vend_channel_code')->map(fn ($c) => FreezerBasket::of($c))->unique()->sort()->values()->all();
    }

    private function finish(OpsJobItem $item, ?string $at = null): void
    {
        $item->opsJobItemChannels()->where('task_stock_take', true)->update(['stocktake_system_qty' => 5, 'stocktake_counted_qty' => 5]);
        $item->forceFill(['status' => OpsJob::STATUS_DELIVERED, 'completed_at' => $at ?? now(), 'stocktake_confirmed_at' => $at ?? now()])->save();
    }

    private function tick(OpsJobItem $item, int $basket, bool $on): void
    {
        $this->actingAs($this->planner)->postJson("/ops-jobs/items/{$item->id}/driver-tasks/basket", ['basket' => $basket, 'on' => $on])->assertOk();
    }

    public function test_the_rows_take_turns_and_start_over(): void
    {
        foreach ([[2, 5], [3, 6], [1, 4], [2, 5], [3, 6]] as $i => $row) {
            $item = $this->newItem();
            $this->assertSame($row, $this->ticked($item));
            $this->finish($item, now()->addMinutes($i)->toDateTimeString());
        }
    }

    public function test_a_deleted_job_item_gives_the_row_back(): void
    {
        $item = $this->newItem();
        $this->actingAs($this->planner)->delete('/ops-jobs/items/'.$item->id);
        $this->assertNull(OpsJobItem::find($item->id));

        $this->assertSame([2, 5], $this->ticked($this->newItem()));
    }

    public function test_a_deleted_job_gives_the_row_back(): void
    {
        $item = $this->newItem();
        $this->actingAs($this->planner)->delete('/ops-jobs/'.$item->ops_job_id);
        $this->assertNull(OpsJobItem::find($item->id));

        $this->assertSame([2, 5], $this->ticked($this->newItem()));
    }

    public function test_a_cancelled_item_gives_the_row_back(): void
    {
        $this->newItem()->forceFill(['status' => OpsJob::STATUS_CANCELLED])->save();

        $this->assertSame([2, 5], $this->ticked($this->newItem()));
    }

    public function test_the_office_can_take_the_row_off_and_tick_another_and_the_row_stays_due(): void
    {
        $item = $this->newItem();
        foreach ([[2, false], [5, false], [1, true], [4, true]] as [$basket, $on]) {
            $this->tick($item, $basket, $on);
        }
        $this->assertSame([1, 4], $this->ticked($item));
        $this->finish($item);

        $next = $this->newItem();
        $this->assertSame([2, 5], $this->ticked($next));
        $this->finish($next, now()->addMinute()->toDateTimeString());
        $this->assertSame([3, 6], $this->ticked($this->newItem()));
    }

    public function test_only_the_systems_own_tick_wears_the_badge(): void
    {
        $item = $this->newItem();
        $system = fn () => $item->opsJobItemChannels()->get()->filter->isSystemTicked()
            ->map(fn ($l) => FreezerBasket::of($l->vend_channel_code))->unique()->sort()->values()->all();
        $this->assertSame([2, 5], $system());

        $this->tick($item, 1, true);
        $this->tick($item, 5, false);
        $this->assertSame([2], $system());
        $this->tick($item, 5, true);
        $this->assertSame([2], $system());
    }

    public function test_a_row_half_counted_is_still_due(): void
    {
        $item = $this->newItem();
        $this->tick($item, 5, false);
        $this->finish($item);

        $this->assertSame([2, 5], $this->ticked($this->newItem()));
    }

    public function test_a_second_open_job_takes_the_next_row_and_an_old_one_is_ignored(): void
    {
        $first = $this->newItem();
        $second = $this->newItem();
        $this->assertSame([3, 6], $this->ticked($second));
        $this->assertSame([1, 4], $this->ticked($this->newItem()));

        OpsJob::whereKey($first->ops_job_id)->update(['date' => now()->subDay()->toDateString()]);
        $this->assertSame([2, 5], $this->ticked($this->newItem()));
    }

    public function test_each_freezer_has_its_own_turn_and_only_rows_it_carries(): void
    {
        $this->finish($this->newItem());
        $this->assertSame([2, 5], $this->ticked($this->newItem($this->freezer(50001))));
        $this->assertSame([5], $this->ticked($this->newItem($this->freezer(50003, [11, 51]))));
        $this->assertSame([1], $this->ticked($this->newItem($this->freezer(50004, [11]))));
    }

    public function test_a_chiller_and_a_vending_machine_get_no_tick(): void
    {
        $this->assertSame([], $this->ticked($this->newItem($this->freezer(6003, [21, 51], Vend::MACHINE_TYPE_SMART_CHILLER))));
        $this->assertSame([], $this->ticked($this->newItem($this->freezer(2101, [21, 51], Vend::MACHINE_TYPE_VENDING_MACHINE))));
    }

    public function test_a_basket_counted_in_part_before_is_not_counted_and_a_new_sku_keeps_the_time(): void
    {
        $item = $this->newItem();
        $item->opsJobItemChannels()->update(['task_stock_take' => false]);
        $item->opsJobItemChannels()->whereIn('vend_channel_code', [11, 21])->update(['task_stock_take' => true]);
        $this->finish($item, '2026-12-01 10:15:00');
        $this->assertSame([2 => '2026-12-01 10:15:00'], FreezerRowRotation::lastCounted($item->fresh()));

        $product = Product::create(['code' => 'NEW', 'name' => 'NEW']);
        VendChannel::where('vend_id', $this->vend->id)->where('code', 21)->update(['product_id' => $product->id]);
        $this->assertSame([2 => '2026-12-01 10:15:00'], FreezerRowRotation::lastCounted($this->newItem()));
    }

    public function test_a_finished_item_keeps_the_times_of_its_own_visit(): void
    {
        $item = $this->newItem();
        $this->finish($item, '2026-12-01 10:15:00');
        $again = $this->newItem();
        $this->finish($again, '2026-12-02 10:15:00');

        $this->assertSame([2, 5], array_keys(FreezerRowRotation::lastCounted($item->fresh())));
        $this->assertEqualsCanonicalizing([2, 5, 3, 6], array_keys(FreezerRowRotation::lastCounted($again->fresh())));
    }

    public function test_the_row_comes_back_when_a_stock_action_is_taken_off_but_not_after_the_office_unticked(): void
    {
        $item = $this->newItem();
        $item->forceFill(['stock_action_type' => 'implement_new_mapping'])->save();
        $item->opsJobItemChannels()->update(['task_stock_take' => false, 'task_check_expired' => false]);
        $this->actingAs($this->planner)->post("/ops-jobs/items/{$item->id}/update/stock-action", ['stock_action_type' => null]);
        $this->assertSame([2, 5], $this->ticked($item));

        $this->tick($item, 2, false);
        $this->tick($item, 5, false);
        $this->actingAs($this->planner)->post("/ops-jobs/items/{$item->id}/update/stock-action", ['stock_action_type' => null]);
        $this->assertSame([], $this->ticked($item));
    }
}
