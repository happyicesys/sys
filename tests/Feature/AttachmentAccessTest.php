<?php

namespace Tests\Feature;

use App\Models\ApkSetting;
use App\Models\Attachment;
use App\Models\Customer;
use App\Models\ExportJob;
use App\Models\Operator;
use App\Models\OpsJob;
use App\Models\OpsJobItem;
use App\Models\Product;
use App\Models\ProductMapping;
use App\Models\User;
use App\Models\VendConfig;
use App\Support\OperatorScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/** POST /attachments/{id}/update and DELETE /attachments/{id} follow the parent record (2026-12-04). */
class AttachmentAccessTest extends TestCase
{
    use RefreshDatabase;

    private Operator $hipl;

    private Operator $partner;

    private Operator $outside;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake();
        OperatorScope::flush();

        foreach (array_column(self::parents(), 1) as $name) {
            Permission::findOrCreate($name, 'web');
        }
        DB::table('operators')->insert(['id' => 1, 'code' => 'HIPL', 'name' => 'HIPL', 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->hipl = Operator::withoutGlobalScopes()->findOrFail(1);
        $this->partner = Operator::withoutGlobalScopes()->create(['code' => 'ARK', 'name' => 'ARK', 'is_active' => true]);
        $this->outside = Operator::withoutGlobalScopes()->create(['code' => 'KMY', 'name' => 'KMY', 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        OperatorScope::flush();
        parent::tearDown();
    }

    public static function parents(): array
    {
        return [
            'UI Setting media' => [ApkSetting::class, 'update apk-settings'],
            'Site photo / contract' => [Customer::class, 'update customers'],
            'Daily Jobs item' => [OpsJobItem::class, 'update operations'],
            'product mapping menu' => [ProductMapping::class, 'update product-mappings'],
            'Setting Chart' => [VendConfig::class, 'update vend-configs'],
        ];
    }

    #[DataProvider('parents')]
    public function test_hipl_staff_rename_and_delete_any_operators_file(string $type, string $permission): void
    {
        $this->assertCanEdit($this->user($this->hipl, $permission), $this->attach($type, $this->partner));
    }

    #[DataProvider('parents')]
    public function test_a_partner_edits_their_own_and_never_anothers(string $type, string $permission): void
    {
        $user = $this->user($this->partner, $permission);
        $this->assertCanEdit($user, $this->attach($type, $this->partner));
        $this->assertCannotEdit($user, $this->attach($type, $this->outside), 404);
    }

    #[DataProvider('parents')]
    public function test_a_login_without_the_parents_permission_changes_nothing(string $type, string $permission): void
    {
        $others = array_values(array_diff(array_column(self::parents(), 1), [$permission]));
        foreach ([$this->hipl, $this->partner] as $operator) {
            $this->assertCannotEdit($this->user($operator), $this->attach($type, $this->partner), 403);
            $this->assertCannotEdit($this->user($operator, ...$others), $this->attach($type, $this->partner), 403);
        }
    }

    #[DataProvider('parents')]
    public function test_the_owner_and_the_file_never_change(string $type, string $permission): void
    {
        $file = $this->attach($type, $this->partner)->refresh();
        $elsewhere = $this->attach($type, $this->outside);
        $before = $file->only(['modelable_id', 'modelable_type', 'full_url', 'local_url', 'is_active']);

        $this->actingAs($this->user($this->partner, $permission))->post("/attachments/{$file->id}/update", [
            'name' => 'kept', 'desc' => 'note', 'sequence' => 3, 'type' => 4,
            'modelable_id' => $elsewhere->modelable_id, 'modelable_type' => Product::class,
            'full_url' => 'https://evil/x', 'local_url' => 'sys/other', 'is_active' => 0,
        ])->assertRedirect();

        $file->refresh();
        $this->assertSame($before, $file->only(array_keys($before)));
        $this->assertSame(['kept', 'note', 3], [$file->name, $file->desc, (int) $file->sequence]);
        $this->assertSame($type === ProductMapping::class ? 4 : 1, (int) $file->type, 'only a menu file has a price tier to change');
    }

    /** What AttachmentListProductMapping posts when the tier is cleared. */
    public function test_a_menu_files_price_tier_can_be_cleared(): void
    {
        $file = $this->attach(ProductMapping::class, $this->partner);
        $this->actingAs($this->user($this->partner, 'update product-mappings'))
            ->post("/attachments/{$file->id}/update", ['name' => 'menu', 'type' => null])->assertRedirect();
        $this->assertNull($file->fresh()->type);
    }

    public function test_a_setting_chart_shared_by_all_stays_editable(): void
    {
        $file = $this->attach(VendConfig::class, null);
        $this->assertCanEdit($this->user($this->partner, 'update vend-configs'), $file);
    }

    public function test_restock_photos_are_left_to_their_own_route(): void
    {
        $file = $this->attach(OpsJobItem::class, $this->hipl);
        $file->update(['type' => OpsJobItem::PHOTO_RESTOCK_BEFORE]);
        $this->assertCannotEdit($this->user($this->hipl, 'update operations'), $file, 403);
    }

    public function test_parents_with_no_page_here_are_refused(): void
    {
        $user = $this->user($this->hipl, ...array_column(self::parents(), 1));
        foreach ([Product::class, ExportJob::class, 'App\\Models\\Gone'] as $type) {
            $this->assertCannotEdit($user, $this->file($type, 1), 403);
        }
        $this->assertCannotEdit($user, $this->file(Customer::class, 999999), 404);
    }

    // ---------------------------------------------------------------- helpers

    private function assertCanEdit(User $user, Attachment $file): void
    {
        $this->actingAs($user);
        $this->post("/attachments/{$file->id}/update", ['name' => 'renamed'])->assertRedirect();
        $this->assertSame('renamed', $file->fresh()->name);
        $this->delete("/attachments/{$file->id}")->assertRedirect();
        $this->assertNull($file->fresh());
        Storage::assertMissing($file->local_url);
        $this->delete("/attachments/{$file->id}")->assertNotFound();
    }

    private function assertCannotEdit(User $user, Attachment $file, int $status): void
    {
        $this->actingAs($user);
        $this->post("/attachments/{$file->id}/update", ['name' => 'renamed'])->assertStatus($status);
        $this->delete("/attachments/{$file->id}")->assertStatus($status);
        $this->assertSame('original', $file->fresh()->name);
        Storage::assertExists($file->local_url);
    }

    private function user(Operator $operator, string ...$permissions): User
    {
        $user = User::factory()->create(['operator_id' => $operator->id]);
        $user->givePermissionTo($permissions);
        OperatorScope::flush();

        return $user;
    }

    private function attach(string $type, ?Operator $operator): Attachment
    {
        auth()->forgetUser();
        $id = $operator?->id;
        $site = fn () => Customer::create(['name' => 'Site', 'code' => random_int(20000, 90000), 'operator_id' => $id, 'status_id' => Customer::STATUS_ACTIVE]);

        $parent = match ($type) {
            Customer::class => $site(),
            OpsJobItem::class => OpsJobItem::create([
                'ops_job_id' => OpsJob::create(['code' => random_int(100000, 900000), 'date' => now()->toDateString(), 'status' => 1, 'operator_id' => $id])->id,
                'customer_id' => $site()->id, 'status' => OpsJob::STATUS_PICKED,
            ]),
            default => $type::unguarded(fn () => $type::create(['name' => 'Parent', 'operator_id' => $id])),
        };

        return $this->file($type, $parent->id);
    }

    private function file(string $type, int $id): Attachment
    {
        $path = 'sys/test/'.uniqid('', true).'.jpg';
        Storage::put($path, 'x');

        return Attachment::create(['modelable_type' => $type, 'modelable_id' => $id, 'name' => 'original', 'type' => 1, 'full_url' => 'https://spaces/'.$path, 'local_url' => $path]);
    }
}
