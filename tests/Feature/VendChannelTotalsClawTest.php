<?php

namespace Tests\Feature;

use App\Jobs\Vend\SaveVendChannelsJson;
use App\Models\Product;
use App\Models\Vend;
use App\Models\VendChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The Operation Dashboard's "Stock Balance Qty" (qty / capacity) leaves out channel codes 50-59 on
 * a vending machine: those are claw slots. A Smart Freezer has no claw: 51-56 is basket 5, and
 * leaving it out showed 50001 as 324 when its 29 SKUs hold 384 (2026-12-09).
 */
class VendChannelTotalsClawTest extends TestCase
{
    use RefreshDatabase;

    private function machine(string $type, int $code): Vend
    {
        $vend = Vend::create(['code' => $code, 'machine_type' => $type, 'is_active' => 1, 'operator_id' => 1]);
        $product = Product::create(['code' => 'P'.$code, 'name' => 'Cornetto '.$code]);
        foreach ([11 => [8, 10], 51 => [20, 20], 52 => [0, 14]] as $channel => [$qty, $capacity]) {
            VendChannel::create([
                'vend_id' => $vend->id, 'code' => $channel, 'qty' => $qty, 'capacity' => $capacity,
                'amount' => 350, 'product_id' => $product->id, 'is_active' => 1, 'error_rate_json' => [],
            ]);
        }

        return $vend;
    }

    private function totals(Vend $vend): array
    {
        (new SaveVendChannelsJson($vend->id))->handle();

        return Vend::withoutGlobalScopes()->find($vend->id)->vend_channel_totals_json;
    }

    public function test_a_freezer_counts_its_fifty_basket(): void
    {
        Queue::fake();
        $totals = $this->totals($this->machine(Vend::MACHINE_TYPE_SMART_FREEZER, 50001));

        $this->assertSame(28, $totals['qty']);
        $this->assertSame(44, $totals['capacity']);
        $this->assertSame(64, $totals['balancePercent']);
        $this->assertSame(3, $totals['count']);
    }

    public function test_a_vending_machine_still_leaves_out_claw_slots(): void
    {
        Queue::fake();
        $totals = $this->totals($this->machine(Vend::MACHINE_TYPE_VENDING_MACHINE, 2052));

        $this->assertSame(8, $totals['qty']);
        $this->assertSame(10, $totals['capacity']);
        $this->assertSame(80, $totals['balancePercent']);
    }
}
