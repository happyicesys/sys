<?php

namespace Tests\Feature;

use App\Mail\SimcardAlertMail;
use App\Models\AlertEmailItem;
use App\Models\CardTerminal;
use App\Models\CardTerminalUnit;
use App\Models\Operator;
use App\Models\Simcard;
use App\Models\SimcardUsageDaily;
use App\Models\Telco;
use App\Models\User;
use App\Models\Vend;
use App\Services\SimcardUsage\SimcardAlerts;
use App\Services\SimcardUsage\SimcardSummary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * SIM card summary (Brian, 2026-11-06, SIMCARD_SUMMARY_PLAN_2026-11-06.md):
 * the sync keeps one row per SIM per day, the SIM page shows cards that filter
 * the table, the Package page counts what the telco says, and simcards:alerts
 * emails surges, data running out, expiry, silent SIMs and mismatches.
 */
class SimcardSummaryTest extends TestCase
{
    use RefreshDatabase;

    private Telco $telco;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-06 10:00:00'));
        $this->telco = Telco::create(['name' => 'VP-Starhub 6GB/y', 'usage_provider' => 'voiceping', 'quota_mb' => 6144]);
    }

    private function staff(): User
    {
        foreach (['read simcards', 'create simcards', 'update simcards', 'delete simcards'] as $perm) {
            \Spatie\Permission\Models\Permission::findOrCreate($perm, 'web');
        }
        $user = User::factory()->create();
        $user->givePermissionTo(['read simcards']);

        return $user;
    }

    private function sim(string $code, array $usage = [], ?string $vendCode = null, ?Telco $telco = null): Simcard
    {
        $sim = Simcard::create(['code' => $code, 'telco_id' => ($telco ?? $this->telco)->id]);
        if ($usage) {
            $sim->forceFill($usage)->save();
        }
        if ($vendCode) {
            Vend::create(['code' => $vendCode, 'is_active' => 1, 'simcard_id' => $sim->id]);
        }

        return $sim->refresh();
    }

    private array $voicePing = [];

    private bool $faked = false;

    /** What VoicePing answers from now on (Http::fake stubs stack, so one closure reads this). */
    private function fakeVoicePing(array $bySim): void
    {
        $this->voicePing = $bySim;
        if ($this->faked) {
            return;
        }
        $this->faked = true;
        Http::fake(['usage.voiceping.com/*' => fn () => Http::response(array_map(fn ($simNo, $pkg) => [
            'simNo' => (string) $simNo,
            'code' => 'ok',
            'status' => 200,
            'data' => ['simNo' => (string) $simNo, 'simStatus' => 'Normal', 'packageList' => [array_merge([
                'status' => 'Activated', 'activeTime' => '20260926000000', 'expireTime' => '20270930160000',
                'packageName' => '6GB 365 Days', 'orderId' => 'ORD1',
            ], $pkg)]],
        ], array_keys($this->voicePing), $this->voicePing))]);
    }

    private function daily(Simcard $sim, string $date, float $mb, array $extra = []): void
    {
        (new SimcardUsageDaily)->forceFill(array_merge([
            'simcard_id' => $sim->id, 'date' => $date, 'delta_mb' => $mb, 'synced_at' => now(),
        ], $extra))->save();
    }

    public function test_sync_records_daily_use_balance_and_last_used(): void
    {
        $sim = $this->sim('1111', ['usage_used_mb' => 100.0, 'usage_status' => 'Activated'], '2001');

        $this->fakeVoicePing(['1111' => ['usedTotalData' => 112.5, 'dataBalance' => 6031.5]]);
        $this->artisan('simcards:sync-usage')->assertExitCode(0);

        $this->travel(10)->minutes();
        $this->fakeVoicePing(['1111' => ['usedTotalData' => 115.0, 'dataBalance' => 6029.0]]);
        $this->artisan('simcards:sync-usage')->assertExitCode(0);

        $sim->refresh();
        $this->assertSame(6029.0, $sim->usage_balance_mb);
        $this->assertSame('6GB 365 Days', $sim->usage_package_name);
        $this->assertSame('ORD1', $sim->usage_order_id);
        $this->assertTrue($sim->usage_last_used_at->equalTo(now()));

        $row = SimcardUsageDaily::where('simcard_id', $sim->id)->sole();
        $this->assertSame('2026-11-06', $row->date->toDateString());
        $this->assertSame(15.0, $row->delta_mb);   // 12.5 + 2.5
        $this->assertSame(115.0, $row->used_mb);
        $this->assertSame(Vend::where('code', '2001')->value('id'), $row->vend_id);

        // Nothing used: the day keeps its total, last-used stays put.
        $this->travel(10)->minutes();
        $this->artisan('simcards:sync-usage')->assertExitCode(0);
        $this->assertSame(15.0, $row->fresh()->delta_mb);
        $this->assertTrue($sim->fresh()->usage_last_used_at->lt(now()));

        // Next day: a new row.
        $this->travelTo(Carbon::parse('2026-11-07 00:05:00'));
        $this->fakeVoicePing(['1111' => ['usedTotalData' => 120.0, 'dataBalance' => 6024.0]]);
        $this->artisan('simcards:sync-usage')->assertExitCode(0);
        $this->assertSame(5.0, SimcardUsageDaily::where('simcard_id', $sim->id)->where('date', '2026-11-07')->value('delta_mb'));
    }

    public function test_first_reading_and_renewal_never_count_negative_or_old_use(): void
    {
        $fresh = $this->sim('1111');
        $renewing = $this->sim('2222', ['usage_used_mb' => 790.0, 'usage_order_id' => 'OLD']);

        $this->fakeVoicePing([
            '1111' => ['usedTotalData' => 500.0],
            '2222' => ['usedTotalData' => 3.0, 'orderId' => 'NEW'],
        ]);
        $this->artisan('simcards:sync-usage')->assertExitCode(0);

        // No earlier reading: unknown when it was used, so 0.
        $this->assertSame(0.0, SimcardUsageDaily::where('simcard_id', $fresh->id)->value('delta_mb'));
        // A renewal: the new package's 3 MB is new use.
        $this->assertSame(3.0, SimcardUsageDaily::where('simcard_id', $renewing->id)->value('delta_mb'));
    }

    public function test_singtel_balance_comes_from_the_package_quota(): void
    {
        $singtel = Telco::create(['name' => 'VP-Singtel 800MB', 'usage_provider' => 'voiceping', 'quota_mb' => 800]);
        $sim = $this->sim('3333', ['usage_used_mb' => 100.0], null, $singtel);

        $this->fakeVoicePing(['3333' => ['usedTotalData' => 150.0, 'dataBalance' => null]]);
        $this->artisan('simcards:sync-usage')->assertExitCode(0);

        $this->assertSame(650.0, $sim->fresh()->usage_balance_mb);
    }

    public function test_cards_count_and_filter_the_table(): void
    {
        $this->be($this->staff());

        $base = ['usage_status' => 'Activated', 'usage_expire_at' => now()->addYear()];
        $busy = $this->sim('A1', $base + ['usage_used_mb' => 100.0, 'usage_balance_mb' => 6044.0, 'usage_last_used_at' => now()->subHour()], '2001');
        $quiet = $this->sim('A2', $base + ['usage_used_mb' => 10.0, 'usage_balance_mb' => 6134.0, 'usage_last_used_at' => now()->subDays(2)], '2002');
        $low = $this->sim('A3', $base + ['usage_used_mb' => 5600.0, 'usage_balance_mb' => 544.0, 'usage_last_used_at' => now()], '2003');
        $orphan = $this->sim('A4', $base + ['usage_used_mb' => 300.0, 'usage_balance_mb' => 5844.0]);
        $wrongPackage = $this->sim('A5', $base + ['usage_used_mb' => 1.0, 'usage_balance_mb' => 499.0, 'usage_last_used_at' => now()], '2005');
        $expiring = $this->sim('A6', ['usage_status' => 'Activated', 'usage_expire_at' => now()->addDays(10), 'usage_used_mb' => 1.0, 'usage_balance_mb' => 6143.0, 'usage_last_used_at' => now()], '2006');
        $spare = $this->sim('A7', ['usage_status' => 'Inactive']);
        $terminalSim = $this->sim('A8', $base + ['usage_used_mb' => 1.0, 'usage_balance_mb' => 6143.0]);
        $noApi = $this->sim('A9', [], '2009', Telco::create(['name' => 'Starhub (ICCID)']));
        Vend::create(['code' => '2010', 'is_active' => 1, 'simcard_id' => $busy->id]); // busy is on two machines

        CardTerminalUnit::create([
            'terminal_id' => 'T1', 'card_terminal_id' => CardTerminal::create(['name' => 'Payrallel (T05)'])->id,
            'simcard_id' => $terminalSim->id,
        ]);

        // History began 2 days ago, so "silent" is ready.
        $this->daily($busy, '2026-11-04', 1, ['created_at' => now()->subDays(2)]);
        $this->daily($busy, '2026-11-05', 30);
        $this->daily($busy, '2026-11-06', 12);
        $this->daily($quiet, '2026-11-05', 0);
        foreach (['2026-11-03', '2026-11-04', '2026-11-05'] as $d) {
            $this->daily($low, $d, 200); // 544 MB left at 200/day = 3 days, long before expiry
        }

        $counts = (new SimcardSummary)->counts();
        $this->assertSame(9, $counts['registered']);
        $this->assertSame(7, $counts['activated']);
        $this->assertSame(6, $counts['on_machine']);  // busy, quiet, low, wrongPackage, expiring, noApi
        $this->assertSame(1, $counts['used_today']);
        $this->assertSame(2, $counts['used_yesterday']);
        $this->assertSame(1, $counts['silent']);       // quiet
        $this->assertSame(1, $counts['low_balance']);  // low (9%); wrongPackage has 499 of 500 left
        $this->assertSame(1, $counts['expiring']);
        $this->assertSame(1, $counts['no_data']);

        $metrics = (new SimcardSummary)->metrics();
        $this->assertSame(['many_machines'], $metrics[$busy->id]['checks']);
        $this->assertSame(['activated_no_machine'], $metrics[$orphan->id]['checks']);
        $this->assertSame(['package_differs'], $metrics[$wrongPackage->id]['checks']);
        $this->assertSame([], $metrics[$terminalSim->id]['checks']); // in a card terminal is fine
        $this->assertSame('2026-11-09', $metrics[$low->id]['runs_out_on']);
        $this->assertFalse($metrics[$spare->id]['flags']['check']);

        $this->get('/simcards?flag=check')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Simcard/Index')
                ->where('summaryCounts.check', 3)
                ->has('usageGraph', 30)
                ->where('historySince', '2026-11-04') // the first row written
                ->has('simcards.data', 3));

        $this->get('/simcards?flag=silent')
            ->assertInertia(fn (Assert $page) => $page
                ->has('simcards.data', 1)
                ->where('simcards.data.0.code', 'A2')
                ->where('simcards.data.0.summary.used_yesterday_mb', fn ($mb) => (float) $mb === 0.0));
    }

    public function test_low_balance_counts_only_real_shortfalls(): void
    {
        $base = ['usage_status' => 'Activated', 'usage_expire_at' => now()->addYear()];
        $low = $this->sim('B1', $base + ['usage_used_mb' => 5600.0, 'usage_balance_mb' => 544.0], '3001');
        $fine = $this->sim('B2', $base + ['usage_used_mb' => 100.0, 'usage_balance_mb' => 6044.0], '3002');

        $metrics = (new SimcardSummary)->metrics();
        $this->assertTrue($metrics[$low->id]['flags']['low_balance']);
        $this->assertSame(8.9, $metrics[$low->id]['balance_pct']);
        $this->assertFalse($metrics[$fine->id]['flags']['low_balance']);
    }

    public function test_silent_waits_for_a_day_of_history(): void
    {
        $sim = $this->sim('C1', ['usage_status' => 'Activated'], '4001');
        $this->daily($sim, '2026-11-06', 0); // history began just now

        $this->assertFalse((new SimcardSummary)->metrics()[$sim->id]['flags']['silent']);

        $this->travel(25)->hours();
        $this->assertTrue((new SimcardSummary)->metrics()[$sim->id]['flags']['silent']);
    }

    public function test_usage_endpoint_returns_thirty_days(): void
    {
        $this->be($this->staff());
        $sim = $this->sim('D1');
        $this->daily($sim, '2026-11-05', 12.345, ['balance_mb' => 100]);

        $this->getJson("/simcards/{$sim->id}/usage")
            ->assertOk()
            ->assertJsonCount(30, 'days')
            ->assertJsonPath('days.28.date', '2026-11-05')
            ->assertJsonPath('days.28.mb', 12.35)
            ->assertJsonPath('days.29.mb', null);
    }

    public function test_package_page_counts_activated_spare_and_connected_yesterday(): void
    {
        \Spatie\Permission\Models\Permission::findOrCreate('read telcos', 'web');
        $user = User::factory()->create();
        $this->be($user);

        $a = $this->sim('E1', ['usage_status' => 'Activated'], '5001');
        $this->sim('E2', ['usage_status' => 'Activated']);
        $this->sim('E3', ['usage_status' => 'Inactive']);
        $this->daily($a, '2026-11-05', 42.5);

        $this->get('/telcos')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('telcos.data.0.simcards_count', 3)
                ->where('telcos.data.0.simcards_activated_count', 2)
                ->where('telcos.data.0.simcards_on_machine_count', 1)
                ->where('telcos.data.0.simcards_spare_count', 1)
                ->where('telcos.data.0.simcards_connected_yesterday_count', 1)
                ->where('telcos.data.0.used_yesterday_mb', 42.5)
                ->where('telcos.data.0.quota_mb', 6144));
    }

    public function test_surge_needs_history_and_both_thresholds(): void
    {
        $surging = $this->sim('F1', [], '6001');
        $steady = $this->sim('F2', [], '6002');
        $newcomer = $this->sim('F3', [], '6003');
        foreach (['2026-11-02', '2026-11-03', '2026-11-04'] as $d) {
            $this->daily($surging, $d, 10);
            $this->daily($steady, $d, 40);
        }
        $this->daily($surging, '2026-11-05', 120); // 12× its 10 MB/day, over 50 MB
        $this->daily($steady, '2026-11-05', 100);  // 2.5× — not a surge
        $this->daily($newcomer, '2026-11-05', 500); // no history to compare

        $surges = (new SimcardAlerts)->surges('2026-11-05');
        $this->assertSame([$surging->id], $surges->pluck('simcard_id')->all());
        $this->assertSame(10.0, $surges->first()['avg']);
    }

    public function test_alerts_email_the_hipl_list_and_surge_once_a_day(): void
    {
        Mail::fake();
        $hipl = Operator::withoutGlobalScopes()->firstOrCreate(['code' => 'HIPL'], ['name' => 'Happy Ice']);
        AlertEmailItem::create(['email' => 'ops@example.com', 'is_active' => true, 'operator_id' => $hipl->id]);

        $sim = $this->sim('G1', [], '7001');
        foreach (['2026-11-03', '2026-11-04', '2026-11-05'] as $d) {
            $this->daily($sim, $d, 5);
        }
        $this->daily($sim, '2026-11-06', 80);

        $this->artisan('simcards:alerts --surge-only')->assertExitCode(0);
        $this->artisan('simcards:alerts --surge-only')->assertExitCode(0);

        Mail::assertQueued(SimcardAlertMail::class, 1);
        Mail::assertQueued(SimcardAlertMail::class, fn ($mail) => $mail->hasTo('ops@example.com')
            && $mail->sections[0]['key'] === 'surge');
    }

    public function test_alerts_stay_silent_without_a_usage_api(): void
    {
        Mail::fake();
        Telco::query()->update(['usage_provider' => null]);
        $this->sim('H1', ['usage_status' => 'Activated']);

        $this->artisan('simcards:alerts')->expectsOutputToContain('nothing to check')->assertExitCode(0);
        Mail::assertNothingQueued();
    }
}
