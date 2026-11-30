<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductMapping;
use App\Models\ProductMappingItem;
use App\Models\Vend;
use App\Models\VendProductArrival;
use App\Services\Menu\NewSkuBackfill;
use App\Services\Menu\NewSkuBadge;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Menu NEW badge backfill (Brian, 2026-11-30): a SKU a mapping switch brought to a machine from
 * 2026-10-01 until launch is NEW, by the live tracker's own rules, replayed from the audit log.
 */
class NewSkuBackfillTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, Product> */
    private array $p = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['A', 'B', 'X', 'Y'] as $code) {
            $this->p[$code] = Product::create(['code' => "SKU-{$code}", 'name' => "Product {$code}"]);
        }
    }

    /** @param  array<int, string>  $codes */
    private function mapping(array $codes): ProductMapping
    {
        $mapping = ProductMapping::forceCreate(['name' => 'Mapping '.implode('', $codes)]);
        foreach ($codes as $i => $code) {
            ProductMappingItem::create([
                'product_mapping_id' => $mapping->id, 'channel_code' => (string) (11 + $i), 'product_id' => $this->p[$code]->id,
            ]);
        }

        return $mapping;
    }

    private function vend(int $code, ProductMapping $mapping): Vend
    {
        $customer = Customer::create([
            'name' => "Site {$code}", 'code' => $code, 'operator_id' => 1, 'status_id' => Customer::STATUS_ACTIVE,
        ]);

        return Vend::forceCreate([
            'code' => $code, 'customer_id' => $customer->id, 'product_mapping_id' => $mapping->id,
            'operator_id' => 1, 'is_active' => true, 'machine_type' => Vend::MACHINE_TYPE_VENDING_MACHINE,
        ]);
    }

    private function switched(Vend $vend, ?ProductMapping $from, ?ProductMapping $to, string $at): void
    {
        DB::table('user_logs')->insert([
            'user_id' => null, 'user_name' => 'Ops', 'event' => 'updated',
            'auditable_type' => Vend::class, 'auditable_id' => $vend->id,
            'changes' => json_encode(['product_mapping_id' => [$from?->id, $to?->id]]),
            'source' => 'web', 'created_at' => $at,
        ]);
    }

    /** The launch: the machine's mapping today is seeded as old. */
    private function launch(Vend $vend, string $at = '2026-11-16 10:37:00'): void
    {
        NewSkuBadge::sync($vend->fresh(), CarbonImmutable::parse($at));
    }

    private function row(Vend $vend, string $code): VendProductArrival
    {
        return VendProductArrival::where('vend_id', $vend->id)->where('product_id', $this->p[$code]->id)->firstOrFail();
    }

    private function backfill(): int
    {
        return NewSkuBackfill::apply(NewSkuBackfill::candidates(CarbonImmutable::parse('2026-10-01')));
    }

    public function test_a_sku_a_switch_brought_after_the_cutoff_turns_new_from_that_switch(): void
    {
        $old = $this->mapping(['A', 'B']);
        $new = $this->mapping(['A', 'B', 'X']);
        $vend = $this->vend(2101, $new);
        $this->switched($vend, $old, $new, '2026-10-22 08:03:17');
        $this->launch($vend);

        $this->assertSame(1, $this->backfill());

        $x = $this->row($vend, 'X');
        $this->assertSame(VendProductArrival::SOURCE_BACKFILL, $x->source);
        $this->assertSame('2026-10-22 08:03:17', $x->arrived_at->toDateTimeString());
        $this->assertSame(VendProductArrival::SOURCE_SEED, $this->row($vend, 'A')->source, 'on both mappings: old');
        $this->assertSame([$this->p['X']->id], array_keys(NewSkuBadge::newUntilByProduct($vend->fresh(), CarbonImmutable::parse('2026-11-30'))));

        $this->assertSame(0, $this->backfill(), 'a second run changes nothing');
    }

    public function test_a_switch_before_the_cutoff_stays_old(): void
    {
        $old = $this->mapping(['A']);
        $new = $this->mapping(['A', 'X']);
        $vend = $this->vend(2299, $new);
        $this->switched($vend, $old, $new, '2026-09-20 09:00:00');
        $this->launch($vend);

        $this->assertSame(0, $this->backfill());
        $this->assertSame(VendProductArrival::SOURCE_SEED, $this->row($vend, 'X')->source);
    }

    public function test_back_within_60_days_keeps_old_and_back_after_longer_is_new(): void
    {
        $withXY = $this->mapping(['A', 'X', 'Y']);
        $withX = $this->mapping(['A', 'X']);
        $onlyA = $this->mapping(['A']);
        $vend = $this->vend(2500, $withXY);
        // Y leaves 08-05 and returns 10-20 (76 days): NEW. X leaves 09-10 and returns 10-20 (40 days): old.
        $this->switched($vend, $withXY, $withX, '2026-08-05 10:00:00');
        $this->switched($vend, $withX, $onlyA, '2026-09-10 10:00:00');
        $this->switched($vend, $onlyA, $withXY, '2026-10-20 10:00:00');
        $this->launch($vend);

        $this->backfill();

        $this->assertSame(VendProductArrival::SOURCE_BACKFILL, $this->row($vend, 'Y')->source);
        $this->assertSame(VendProductArrival::SOURCE_SEED, $this->row($vend, 'X')->source);
        $this->assertSame(VendProductArrival::SOURCE_SEED, $this->row($vend, 'A')->source);
    }

    public function test_an_unbound_gap_counts_as_absence(): void
    {
        $old = $this->mapping(['A']);
        $new = $this->mapping(['A', 'X']);
        $vend = $this->vend(2600, $new);
        $this->switched($vend, $old, null, '2026-10-02 10:00:00');
        $this->switched($vend, null, $new, '2026-10-03 10:00:00');
        $this->launch($vend);

        $this->backfill();

        $this->assertSame(VendProductArrival::SOURCE_BACKFILL, $this->row($vend, 'X')->source);
        $this->assertSame('2026-10-03 10:00:00', $this->row($vend, 'X')->arrived_at->toDateTimeString());
        $this->assertSame(VendProductArrival::SOURCE_SEED, $this->row($vend, 'A')->source, 'away one day: keeps old');
    }

    public function test_after_launch_the_live_tracker_owns_the_rows(): void
    {
        $old = $this->mapping(['A']);
        $mid = $this->mapping(['A', 'X']);
        $later = $this->mapping(['A', 'Y']);
        $vend = $this->vend(2700, $mid);
        $this->switched($vend, $old, $mid, '2026-10-10 10:00:00');
        $this->launch($vend);

        // After launch: X leaves, Y arrives — written by the live tracker.
        $vend->forceFill(['product_mapping_id' => $later->id])->saveQuietly();
        $this->switched($vend, $mid, $later, '2026-11-20 10:00:00');
        NewSkuBadge::sync($vend->fresh(), CarbonImmutable::parse('2026-11-20 10:05:00'));

        $this->assertSame(0, $this->backfill(), 'X has left; Y is already the tracker\'s');
        $this->assertSame(VendProductArrival::SOURCE_SEED, $this->row($vend, 'X')->source);
        $this->assertNotNull($this->row($vend, 'X')->left_at);
        $this->assertSame(VendProductArrival::SOURCE_MAPPING, $this->row($vend, 'Y')->source);
    }

    public function test_a_machine_first_seen_after_launch_replays_up_to_its_own_seed(): void
    {
        $old = $this->mapping(['A']);
        $new = $this->mapping(['A', 'X']);
        $vend = $this->vend(2800, $new);
        $this->switched($vend, $old, $new, '2026-11-25 10:00:00');
        $this->launch($vend, '2026-11-25 11:00:00'); // first read after the switch: baseline

        $this->assertSame(1, $this->backfill());
        $this->assertSame('2026-11-25 10:00:00', $this->row($vend, 'X')->arrived_at->toDateTimeString());
    }

    public function test_a_new_installation_takes_its_first_mapping_as_the_baseline(): void
    {
        $first = $this->mapping(['A']);
        $second = $this->mapping(['A', 'X']);
        $vend = $this->vend(2900, $second);
        $this->switched($vend, null, $first, '2026-10-05 10:00:00'); // installed
        $this->switched($vend, $first, $second, '2026-10-25 10:00:00');
        $this->launch($vend);

        $this->assertSame(1, $this->backfill());
        $this->assertSame(VendProductArrival::SOURCE_SEED, $this->row($vend, 'A')->source, 'on it since installation');
        $this->assertSame(VendProductArrival::SOURCE_BACKFILL, $this->row($vend, 'X')->source);
    }

    public function test_the_command_lists_by_default_and_writes_only_with_apply(): void
    {
        $old = $this->mapping(['A']);
        $new = $this->mapping(['A', 'X']);
        $vend = $this->vend(2101, $new);
        $this->switched($vend, $old, $new, '2026-10-22 08:03:17');
        $this->launch($vend);

        $this->artisan('menu:backfill-new-skus')
            ->expectsOutputToContain('1 SKU(s) on 1 machine(s) would turn NEW')
            ->expectsOutputToContain('Dry run')
            ->assertSuccessful();
        $this->assertSame(VendProductArrival::SOURCE_SEED, $this->row($vend, 'X')->source);

        $this->artisan('menu:backfill-new-skus --apply')
            ->expectsOutputToContain('Wrote 1 NEW row(s).')
            ->assertSuccessful();
        $this->assertSame(VendProductArrival::SOURCE_BACKFILL, $this->row($vend, 'X')->source);
    }
}
