<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use App\Services\NoteNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The props every Inertia page carries are paid on every page (PERF_BASE_PAGE_COST_2026-12-07.md). These pin
 * the cheaper reads to the answers the old ones gave.
 */
class SharedPropsCostTest extends TestCase
{
    use RefreshDatabase;

    private function shared(User $user): array
    {
        $this->actingAs($user);
        $request = Request::create('/');
        $request->setUserResolver(fn () => $user);

        return app(HandleInertiaRequests::class)->share($request);
    }

    public function test_permissions_are_the_first_roles_names_without_loading_permission_models(): void
    {
        $role = Role::findOrCreate('perf-role', 'web');
        foreach (['read vends', 'update translations', 'read ai-recognition'] as $name) {
            $role->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        Permission::findOrCreate('not on the role', 'web');
        $user = User::factory()->create();
        $user->assignRole($role);

        $permissions = ($this->shared($user)['auth']['permissions'])();

        $this->assertEqualsCanonicalizing(['read vends', 'update translations', 'read ai-recognition'], $permissions);
        $this->assertEqualsCanonicalizing($role->fresh()->permissions->pluck('name')->all(), $permissions, 'same answer as the old Eloquent read');
        $this->assertFalse($user->roles->first()->relationLoaded('permissions'), 'no Permission models hydrated');
    }

    public function test_permissions_are_null_without_a_role_and_empty_for_an_empty_role(): void
    {
        $user = User::factory()->create();
        $this->assertNull(($this->shared($user)['auth']['permissions'])());

        $other = User::factory()->create();
        $other->assignRole(Role::findOrCreate('perf-empty', 'web'));
        $this->assertSame([], ($this->shared($other)['auth']['permissions'])());
    }

    public function test_both_badge_props_read_the_page_views_once_and_skip_information_schema_once_known(): void
    {
        $user = User::factory()->create(['operator_id' => 1]);
        $this->resetReadyFlag(); // an earlier test in this process may have set it
        app(NoteNotificationService::class)->markViewed($user, NoteNotificationService::PAGE_SUMMARY);
        $this->assertTrue(Cache::get(NoteNotificationService::READY_CACHE_KEY), 'the table check is remembered');
        $this->resetReadyFlag();

        $shared = $this->shared($user);
        $queries = [];
        DB::listen(function ($e) use (&$queries) {
            $queries[] = $e->sql;
        });
        $badges = ($shared['noteBadges'])();
        $mentions = ($shared['noteMentionBadges'])();

        $this->assertArrayHasKey('/customers/summary', $badges);
        $this->assertArrayHasKey('/customers/summary', $mentions);
        $this->assertCount(1, array_filter($queries, fn ($sql) => str_contains($sql, 'from `user_page_views`')), 'page views read once for both badges');
        $this->assertCount(0, array_filter($queries, fn ($sql) => str_contains($sql, 'information_schema')), 'no table check per page');
    }

    public function test_mark_viewed_refreshes_the_shared_read_so_the_opened_page_clears(): void
    {
        $user = User::factory()->create(['operator_id' => 1]);
        $service = app(NoteNotificationService::class);
        $service->markViewed($user, NoteNotificationService::PAGE_SUMMARY);
        $this->travel(5)->minutes();
        DB::table('customers')->insert(['name' => 'Noted site', 'notes' => 'x', 'notes_updated_at' => now(), 'operator_id' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame(1, $service->badgeCounts($user)['/customers/summary']);
        $service->markViewed($user, NoteNotificationService::PAGE_SUMMARY);
        $this->assertSame(0, $service->badgeCounts($user)['/customers/summary']);
    }

    private function resetReadyFlag(): void
    {
        $flag = new \ReflectionProperty(NoteNotificationService::class, 'tableReady');
        $flag->setValue(null, null);
    }
}
