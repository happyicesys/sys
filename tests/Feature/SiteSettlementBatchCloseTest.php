<?php

namespace Tests\Feature;

use App\Models\CommissionSettlement;
use App\Models\Customer;
use App\Models\CustomerPeriodSummary;
use App\Models\CustomerSettlement;
use App\Models\Operator;
use App\Models\Scopes\OperatorVendFilterScope;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Site Settlement list (Brian, 2026-12-08): tick settlements, "Mark paid & close"
 * marks every unpaid site paid on the chosen date and closes them; and a nightly
 * job closes any open settlement whose sites are all paid.
 */
class SiteSettlementBatchCloseTest extends TestCase
{
    use RefreshDatabase;

    private Operator $operator;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-08 10:00:00');
        $this->operator = Operator::create(['code' => 'HIPL', 'name' => 'Happy Ice', 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function settlement(array $fees, array $paid = [], ?Operator $op = null, string $date = '2026-12-07'): CommissionSettlement
    {
        $op ??= $this->operator;
        $this->seq++;
        $s = CommissionSettlement::create([
            'reference' => 'CST-261207-HIPL-0'.$this->seq, 'settlement_date' => $date, 'operator_id' => $op->id,
            'sequence' => $this->seq, 'status' => CommissionSettlement::STATUS_OPEN,
            'count' => count($fees), 'total_cents' => array_sum($fees),
        ]);
        foreach ($fees as $i => $cents) {
            $c = Customer::create(['code' => 'C'.$this->seq.$i, 'name' => 'Site '.$this->seq.$i, 'is_active' => true, 'operator_id' => $op->id]);
            CustomerPeriodSummary::create([
                'customer_id' => $c->id, 'operator_id' => $op->id, 'year_month' => '2026-11-01',
                'is_current_month' => false, 'location_fees_cents' => $cents, 'external_subsidize_cents' => 0,
                'locked_at' => now(), 'is_locked' => true, 'commission_settlement_id' => $s->id,
                'paid_at' => in_array($i, $paid, true) ? now() : null,
                'is_paid' => in_array($i, $paid, true),
            ]);
        }

        return $s;
    }

    private function admin(?int $operatorId = null): User
    {
        $user = User::factory()->create(['operator_id' => $operatorId ?? OperatorVendFilterScope::UNRESTRICTED_OPERATOR_ID]);
        $user->givePermissionTo(Permission::findOrCreate('admin-access customers', 'web'));
        $user->assignRole(Role::findOrCreate('admin', 'web'));

        return $user;
    }

    public function test_batch_marks_every_unpaid_site_paid_on_the_date_and_closes()
    {
        $a = $this->settlement([6000, 4000]);
        $b = $this->settlement([3000], [0]);

        $this->actingAs($this->admin())
            ->post('/site-settlements/pay-and-close', ['ids' => [$a->id, $b->id], 'paid_date' => '2026-12-05'])
            ->assertSessionHasNoErrors();

        $this->assertSame(CommissionSettlement::STATUS_CLOSED, $a->refresh()->status);
        $this->assertSame(CommissionSettlement::STATUS_CLOSED, $b->refresh()->status);
        $rows = CustomerPeriodSummary::where('commission_settlement_id', $a->id)->get();
        $this->assertTrue($rows->every(fn ($r) => $r->is_paid && Carbon::parse($r->paid_date)->toDateString() === '2026-12-05'));
        $this->assertSame(-10000, (int) CustomerSettlement::whereIn('customer_period_summary_id', $rows->pluck('id'))
            ->where('source', CustomerSettlement::SOURCE_PAID_ACTION)->sum('amount_cents'));
    }

    public function test_the_settlement_page_close_button_pays_the_unpaid_sites_and_closes_one_settlement()
    {
        $s = $this->settlement([6000, 4000, 2000], [0]);
        $other = $this->settlement([5000]);

        $this->actingAs($this->admin())
            ->post('/site-settlements/pay-and-close', ['ids' => [$s->id], 'paid_date' => '2026-12-06'])
            ->assertSessionHasNoErrors();

        $this->assertSame(CommissionSettlement::STATUS_CLOSED, $s->refresh()->status);
        $this->assertSame(0, CustomerPeriodSummary::where('commission_settlement_id', $s->id)->whereNull('paid_at')->count());
        $this->assertSame(CommissionSettlement::STATUS_OPEN, $other->refresh()->status);
    }

    public function test_one_that_cannot_be_paid_is_left_open_untouched_and_the_others_close()
    {
        $good = $this->settlement([6000]);
        $bad = $this->settlement([6000, 0]); // a site with nothing owed cannot be marked paid

        $this->actingAs($this->admin())
            ->post('/site-settlements/pay-and-close', ['ids' => [$good->id, $bad->id], 'paid_date' => '2026-12-05'])
            ->assertSessionHasErrors('settlement');

        $this->assertSame(CommissionSettlement::STATUS_CLOSED, $good->refresh()->status);
        $this->assertSame(CommissionSettlement::STATUS_OPEN, $bad->refresh()->status);
        $this->assertSame(0, CustomerPeriodSummary::where('commission_settlement_id', $bad->id)->whereNotNull('paid_at')->count());
    }

    public function test_another_operators_settlement_is_never_touched()
    {
        $other = Operator::create(['code' => 'ARK', 'name' => 'Ariska', 'is_active' => true]);
        $theirs = $this->settlement([5000], [], $other);

        $this->actingAs($this->admin($this->operator->id))
            ->post('/site-settlements/pay-and-close', ['ids' => [$theirs->id], 'paid_date' => '2026-12-05'])
            ->assertSessionHasErrors('settlement');

        $this->assertSame(CommissionSettlement::STATUS_OPEN, $theirs->refresh()->status);
    }

    public function test_needs_the_customers_admin_permission()
    {
        $s = $this->settlement([6000]);

        $this->actingAs(User::factory()->create())
            ->post('/site-settlements/pay-and-close', ['ids' => [$s->id], 'paid_date' => '2026-12-05'])
            ->assertForbidden();
        $this->assertSame(CommissionSettlement::STATUS_OPEN, $s->refresh()->status);
    }

    public function test_a_paid_site_in_a_closed_settlement_can_be_marked_unpaid_and_the_settlement_stays_closed()
    {
        $s = $this->settlement([6000, 4000]);
        $this->actingAs($this->admin())
            ->post('/site-settlements/pay-and-close', ['ids' => [$s->id], 'paid_date' => '2026-12-05']);
        $this->assertSame(CommissionSettlement::STATUS_CLOSED, $s->refresh()->status);
        [$missed, $kept] = CustomerPeriodSummary::where('commission_settlement_id', $s->id)->orderBy('id')->get()->all();

        $this->post("/site-settlements/{$s->id}/mark-unpaid", ['ids' => [$missed->id]])->assertSessionHasNoErrors();

        $this->assertSame(CommissionSettlement::STATUS_CLOSED, $s->refresh()->status);
        $missed->refresh();
        $this->assertNull($missed->paid_at);
        $this->assertFalse((bool) $missed->is_paid);
        $this->assertNotNull($missed->last_unpaid_at);
        $this->assertSame(0, CustomerSettlement::where('customer_period_summary_id', $missed->id)->count());
        $this->assertDatabaseHas('customer_settlement_logs', ['customer_id' => $missed->customer_id, 'action' => 'payment_reversed']);
        $this->assertNotNull($kept->refresh()->paid_at);
        $this->assertSame(-4000, (int) CustomerSettlement::where('customer_period_summary_id', $kept->id)->sum('amount_cents'));

        // The nightly job never reopens or touches it, and the row can be paid again later.
        $this->artisan('site-settlements:auto-close')->assertSuccessful();
        $this->assertSame(CommissionSettlement::STATUS_CLOSED, $s->refresh()->status);
        $this->post("/site-settlements/{$s->id}/mark-done", ['ids' => [$missed->id], 'paid_date' => '2026-12-08'])->assertSessionHasNoErrors();
        $this->assertNotNull($missed->refresh()->paid_at);
        $this->assertSame(CommissionSettlement::STATUS_CLOSED, $s->refresh()->status);
    }

    public function test_mark_unpaid_needs_the_admin_or_supervisor_role_and_the_operator()
    {
        $s = $this->settlement([6000], [0]);
        $row = CustomerPeriodSummary::where('commission_settlement_id', $s->id)->first();

        $noRole = User::factory()->create(['operator_id' => OperatorVendFilterScope::UNRESTRICTED_OPERATOR_ID]);
        $noRole->givePermissionTo(Permission::findOrCreate('admin-access customers', 'web'));
        $this->actingAs($noRole)->post("/site-settlements/{$s->id}/mark-unpaid", ['ids' => [$row->id]])->assertForbidden();

        $other = Operator::create(['code' => 'ARK', 'name' => 'Ariska', 'is_active' => true]);
        $this->actingAs($this->admin($other->id))->post("/site-settlements/{$s->id}/mark-unpaid", ['ids' => [$row->id]]);
        $this->assertNotNull($row->refresh()->paid_at);
    }

    public function test_nightly_job_closes_all_paid_voids_old_empty_and_leaves_unpaid()
    {
        $allPaid = $this->settlement([6000, 4000], [0, 1]);
        $unpaid = $this->settlement([6000, 4000], [0]);
        $emptyOld = $this->settlement([]);
        $emptyToday = $this->settlement([], [], null, '2026-12-08');

        $this->artisan('site-settlements:auto-close')->assertSuccessful();

        $this->assertSame(CommissionSettlement::STATUS_CLOSED, $allPaid->refresh()->status);
        $this->assertSame(CommissionSettlement::STATUS_OPEN, $unpaid->refresh()->status);
        $this->assertNull(CommissionSettlement::find($emptyOld->id));
        $this->assertNotNull(CommissionSettlement::find($emptyToday->id));
    }
}
