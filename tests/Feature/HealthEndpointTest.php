<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Mockery;
use Tests\TestCase;

/**
 * GET /health is what the outside uptime checker polls (LSH outage 2026-10-29,
 * noticed by the client). 200 only when the database, Redis, a running Horizon
 * and fresh machine data are all there; 503 naming what failed otherwise.
 */
class HealthEndpointTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeRedis(ok: true);
        $this->fakeHorizon(['running']);
        $this->machineDataAt(now()->subMinute());
    }

    public function test_all_healthy_is_200(): void
    {
        $this->getJson('/health')
            ->assertOk()
            ->assertExactJson(['status' => 'ok']);
    }

    public function test_it_writes_no_session_or_visitor_row(): void
    {
        $this->get('/health')->assertOk()->assertCookieMissing(config('session.cookie'));
    }

    public function test_horizon_down_or_paused_fails(): void
    {
        $this->fakeHorizon([]);
        $this->getJson('/health')->assertStatus(503)->assertJson(['failed' => ['horizon']]);

        $this->fakeHorizon(['paused']);
        $this->getJson('/health')->assertStatus(503)->assertJson(['failed' => ['horizon']]);
    }

    public function test_redis_down_fails(): void
    {
        $this->fakeRedis(ok: false);

        $this->getJson('/health')->assertStatus(503)->assertJson(['failed' => ['redis']]);
    }

    public function test_stale_machine_data_fails(): void
    {
        DB::table('vend_data')->delete();
        $this->machineDataAt(now()->subMinutes(6));

        $this->getJson('/health')->assertStatus(503)->assertJson(['failed' => ['machine_data']]);
    }

    public function test_no_machine_data_at_all_fails(): void
    {
        DB::table('vend_data')->delete();

        $this->getJson('/health')->assertStatus(503)->assertJson(['failed' => ['machine_data']]);
    }

    public function test_machine_data_check_can_be_turned_off(): void
    {
        DB::table('vend_data')->delete();
        config(['health.vend_data_max_age_minutes' => 0]);

        $this->getJson('/health')->assertOk();
    }

    private function fakeRedis(bool $ok): void
    {
        $connection = Mockery::mock();
        $ok
            ? $connection->shouldReceive('ping')->andReturn(true)
            : $connection->shouldReceive('ping')->andThrow(new \RuntimeException('Connection refused'));

        $manager = Mockery::mock();
        $manager->shouldReceive('connection')->andReturn($connection);
        Redis::swap($manager);
    }

    private function fakeHorizon(array $statuses): void
    {
        $masters = array_map(fn ($status) => (object) ['name' => 'host-1', 'status' => $status], $statuses);

        $repository = Mockery::mock(MasterSupervisorRepository::class);
        $repository->shouldReceive('all')->andReturn($masters);
        $this->app->instance(MasterSupervisorRepository::class, $repository);
    }

    private function machineDataAt($at): void
    {
        DB::table('vend_data')->insert([
            'value' => '{}',
            'vend_code' => 1001,
            'created_at' => $at,
        ]);
    }
}
