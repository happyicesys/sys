<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerPeriodSummary;
use App\Models\Operator;
use App\Services\Commission\CommissionSettlementService;
use App\Services\CustomerSummaryAggregator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * A removed site's month locked early keeps is_current_month = true, and the
 * nightly recompute never rewrites a locked row, so after the month ended the
 * row still read as "in progress": Send to Site Settlement refused it with "No
 * eligible rows to push" (Woodlands Dr 50 Blk 896B, Nov 2026, 2026-12-07).
 */
class StaleCurrentMonthFlagTest extends TestCase
{
    use RefreshDatabase;

    private Operator $operator;

    private Customer $site;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-07 16:00:00');
        $this->operator = Operator::create(['code' => 'HIPL', 'name' => 'Happy Ice', 'is_active' => true]);
        $this->site = Customer::create([
            'code' => 'C6148', 'name' => 'Woodlands Dr 50 Blk 896B', 'is_active' => true,
            'operator_id' => $this->operator->id, 'removed_date' => '2026-11-13',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function earlyLockedNovemberRow(): CustomerPeriodSummary
    {
        return CustomerPeriodSummary::create([
            'customer_id' => $this->site->id,
            'operator_id' => $this->operator->id,
            'year_month' => '2026-11-01',
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-15',
            'as_of_date' => '2026-11-15',
            'is_current_month' => true,
            'location_fees_cents' => 6000,
            'external_subsidize_cents' => 0,
            'locked_at' => '2026-11-16 11:20:00',
            'is_locked' => true,
        ]);
    }

    public function test_the_nightly_recompute_clears_the_flag_on_an_ended_month_and_keeps_the_snapshot()
    {
        $row = $this->earlyLockedNovemberRow();

        CustomerSummaryAggregator::persistMonth(Carbon::parse('2026-12-01'));

        $row->refresh();
        $this->assertFalse($row->is_current_month);
        $this->assertSame(6000, (int) $row->location_fees_cents);
        $this->assertSame('2026-11-15', Carbon::parse($row->period_end)->toDateString());
        $this->assertNotNull($row->locked_at);
    }

    public function test_a_row_of_the_month_in_progress_keeps_its_flag()
    {
        $row = CustomerPeriodSummary::create([
            'customer_id' => $this->site->id,
            'operator_id' => $this->operator->id,
            'year_month' => '2026-12-01',
            'is_current_month' => true,
            'location_fees_cents' => 1000,
            'locked_at' => now(),
            'is_locked' => true,
        ]);

        $this->assertSame(0, CustomerSummaryAggregator::clearStaleCurrentMonthFlags());
        $this->assertTrue($row->refresh()->is_current_month);
    }

    public function test_the_ended_month_can_then_be_sent_to_a_site_settlement()
    {
        $row = $this->earlyLockedNovemberRow();

        try {
            app(CommissionSettlementService::class)->push([$row->id]);
            $this->fail('A row still flagged as the current month must be refused.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('No eligible rows to push', $e->getMessage());
        }

        CustomerSummaryAggregator::clearStaleCurrentMonthFlags();
        $result = app(CommissionSettlementService::class)->push([$row->id]);

        $this->assertSame(1, $result['pushed']);
        $this->assertNotNull($row->refresh()->commission_settlement_id);
    }

    public function test_the_deploy_migration_clears_rows_already_stuck()
    {
        $row = $this->earlyLockedNovemberRow();

        $migration = require database_path('migrations/2026_12_07_170000_clear_stale_current_month_flags_on_site_summaries.php');
        $migration->up();

        $this->assertFalse($row->refresh()->is_current_month);
        $this->assertSame(6000, (int) $row->location_fees_cents);
    }
}
