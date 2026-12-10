<?php

namespace Tests\Feature;

use App\Models\Key;
use App\Models\Operator;
use App\Models\Product;
use App\Models\ProductMapping;
use App\Models\User;
use App\Models\Vend;
use App\Models\VendChannel;
use Database\Seeders\RolePermissionSyncSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * An operator opens Machine Settings for its own machines (Brian, 2026-12-10, EATZ's freezer 50002): it views the
 * machine's record from Begin Date to Modem IMEI and changes everything below it (label, mapping, Site, stock, View
 * Screen, everyday freezer controls). The compressor, delta, reboot, logs, the passcode and the fleet-wide option
 * lists stay HappyIce staff's.
 */
class OperatorMachineSettingsTest extends TestCase
{
    use RefreshDatabase;

    private Operator $eatz;

    private Operator $other;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Queue::fake();
        Operator::firstOrCreate(['id' => 1], ['code' => 'HIPL', 'name' => 'HIPL']);
        $this->eatz = Operator::firstOrCreate(['code' => 'EATZ'], ['name' => 'Eatz']);
        $this->other = Operator::firstOrCreate(['code' => 'XO'], ['name' => 'XO']);
        $this->seed(RolePermissionSyncSeeder::class);
    }

    private function user(string $role, int $operatorId): User
    {
        $user = User::factory()->create(['operator_id' => $operatorId]);
        $user->assignRole(Role::findByName($role, 'web'));

        return $user;
    }

    private function freezer(int $code, int $operatorId, array $attrs = []): Vend
    {
        $vend = new Vend;
        $vend->forceFill(array_merge([
            'code' => $code, 'machine_type' => Vend::MACHINE_TYPE_SMART_FREEZER,
            'is_active' => 1, 'operator_id' => $operatorId, 'vend_model_id' => 1,
            'apk_version_code' => 69, 'private_key' => 'TESTKEY000000001',
        ], $attrs))->save();

        return $vend->refresh();
    }

    public function test_the_seeder_grants_operators_read_and_the_limited_edit_but_never_the_full_edit(): void
    {
        foreach (['operator_admin', 'operator_supervisor'] as $role) {
            $user = $this->user($role, $this->eatz->id);
            $this->assertTrue($user->can('read machine-settings'), $role);
            $this->assertTrue($user->can('operator-update machine-settings'), $role);
            $this->assertFalse($user->can('update machine-settings'), $role);
        }
        $admin = $this->user('admin', 1);
        $this->assertTrue($admin->can('update machine-settings'));
        $this->assertFalse($admin->can('operator-update machine-settings'));
    }

    public function test_an_operator_opens_its_own_machine_but_not_another_operators(): void
    {
        $own = $this->freezer(50002, $this->eatz->id);
        $theirs = $this->freezer(50003, $this->other->id);
        $user = $this->user('operator_admin', $this->eatz->id);

        $this->actingAs($user)->get("/settings/vend/{$own->id}/update")->assertOk();
        $this->actingAs($user)->get("/settings/vend/{$theirs->id}/update")->assertNotFound();
    }

    public function test_fleet_wide_option_lists_carry_only_the_machines_own_pick(): void
    {
        $ownKey = Key::create(['name' => 'EATZ key']);
        Key::create(['name' => 'Someone else\'s key']);
        $own = $this->freezer(50002, $this->eatz->id, ['key_id' => $ownKey->id]);
        $unboundSite = \App\Models\Customer::create(['code' => 'S1', 'name' => 'Unbound site', 'operator_id' => $this->other->id]);
        $ownSite = \App\Models\Customer::create(['code' => 'S2', 'name' => 'EATZ unbound site', 'operator_id' => $this->eatz->id]);

        $this->actingAs($this->user('operator_admin', $this->eatz->id))
            ->get("/settings/vend/{$own->id}/update")->assertOk()
            ->assertInertia(function ($page) use ($ownKey, $unboundSite, $ownSite) {
                $props = $page->toArray()['props'];
                $this->assertSame([$ownKey->id], collect($props['keyOptions']['data'] ?? $props['keyOptions'])->pluck('id')->all());
                $this->assertSame([$this->eatz->id], collect($props['operatorOptions']['data'] ?? $props['operatorOptions'])->pluck('id')->all());
                $this->assertSame([], collect($props['simcardOptions']['data'] ?? $props['simcardOptions'])->all());
                $sites = collect($props['adminCustomerOptions']['data'] ?? $props['adminCustomerOptions'])->pluck('id')->all();
                $this->assertNotContains($unboundSite->id, $sites);
                $this->assertContains($ownSite->id, $sites);
            });

        // Staff still get the whole list.
        $this->actingAs($this->user('admin', 1))
            ->get("/settings/vend/{$own->id}/update")->assertOk()
            ->assertInertia(fn ($page) => $this->assertCount(2, $page->toArray()['props']['keyOptions']['data'] ?? $page->toArray()['props']['keyOptions']));
    }

    public function test_an_operator_adjusts_stock_on_its_own_freezer_only(): void
    {
        $user = $this->user('operator_admin', $this->eatz->id);
        $product = Product::create(['code' => 'EZ-101', 'name' => 'Cone', 'operator_id' => $this->eatz->id]);
        $own = $this->freezer(50002, $this->eatz->id);
        $theirs = $this->freezer(50003, $this->other->id);
        $ownChannel = VendChannel::create(['vend_id' => $own->id, 'code' => 11, 'product_id' => $product->id, 'qty' => 3, 'capacity' => 6, 'amount' => 430, 'is_active' => 1]);
        $theirChannel = VendChannel::create(['vend_id' => $theirs->id, 'code' => 11, 'product_id' => $product->id, 'qty' => 3, 'capacity' => 6, 'amount' => 430, 'is_active' => 1]);

        $this->actingAs($user)->postJson("/vends/{$own->id}/stock-qty/{$ownChannel->id}", ['qty' => 5, 'expected_qty' => 3])->assertOk();
        $this->assertSame(5, (int) $ownChannel->fresh()->qty);

        $this->actingAs($user)->postJson("/vends/{$theirs->id}/stock-qty/{$theirChannel->id}", ['qty' => 5, 'expected_qty' => 3])->assertNotFound();
        $this->assertSame(3, (int) $theirChannel->fresh()->qty);
    }

    public function test_an_operator_gets_the_everyday_freezer_controls_and_is_refused_the_rest(): void
    {
        $vend = $this->freezer(50002, $this->eatz->id);
        $user = $this->user('operator_admin', $this->eatz->id);

        $this->actingAs($user)->getJson("/vends/{$vend->id}/freezer-controls")
            ->assertOk()
            ->assertJsonPath('can_control', true)
            ->assertJsonPath('allowed_ops', \App\Services\Freezer\FreezerControlService::OPERATOR_OPS);

        $this->actingAs($user)->postJson("/vends/{$vend->id}/freezer-controls", ['op' => 'setpoint', 'args' => ['celsius' => -20]])
            ->assertSuccessful();
        // One command waits per freezer at a time, so the second allowed op goes to another of its freezers.
        $second = $this->freezer(50004, $this->eatz->id);
        $this->actingAs($user)->postJson("/vends/{$second->id}/freezer-controls", ['op' => 'light', 'args' => ['on' => true]])
            ->assertSuccessful();

        foreach ([
            ['op' => 'compressor', 'args' => ['on' => false]],
            ['op' => 'comprmode', 'args' => ['on' => true]],
            ['op' => 'delta', 'args' => ['celsius' => 3]],
            ['op' => 'reboot'],
            ['op' => 'logs', 'args' => ['minutes' => 60, 'lines' => 500]],
        ] as $body) {
            $this->actingAs($user)->postJson("/vends/{$vend->id}/freezer-controls", $body)
                ->assertForbidden();
        }
    }

    public function test_staff_keep_every_control(): void
    {
        $vend = $this->freezer(50002, $this->eatz->id);

        $this->actingAs($this->user('admin', 1))->getJson("/vends/{$vend->id}/freezer-controls")
            ->assertOk()
            ->assertJsonPath('can_control', true)
            ->assertJsonPath('allowed_ops', null);
    }

    private function mapping(string $name, ?int $operatorId): ProductMapping
    {
        return ProductMapping::create(['name' => $name, 'machine_type' => Vend::MACHINE_TYPE_SMART_FREEZER, 'is_active' => true, 'operator_id' => $operatorId]);
    }

    public function test_an_operator_saves_the_lower_half_while_the_machine_record_stays_as_it_was(): void
    {
        $ownKey = Key::create(['name' => 'EATZ key']);
        $otherKey = Key::create(['name' => 'Someone else\'s key']);
        $vend = $this->freezer(50002, $this->eatz->id, ['key_id' => $ownKey->id, 'begin_date' => '2026-09-13', 'label_name' => 'Old label']);
        $ownMapping = $this->mapping('EATZ freezer', $this->eatz->id);
        $user = $this->user('operator_supervisor', $this->eatz->id);

        $this->actingAs($user)->post("/vends/{$vend->id}/update", [
            'label_name' => 'Lobby freezer',
            'product_mapping_id' => $ownMapping->id,
            'machine_type' => Vend::MACHINE_TYPE_SMART_FREEZER,
            // View-only: every one of these is ignored.
            'status' => 'inactive',
            'begin_date' => '2020-01-01',
            'key_id' => $otherKey->id,
            'vend_model_id' => 99,
            'simcard_id' => 123,
            'card_terminal_unit_id' => 77,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $vend->refresh();
        $this->assertSame('Lobby freezer', $vend->label_name);
        $this->assertSame($ownMapping->id, (int) $vend->product_mapping_id);
        $this->assertSame(1, (int) $vend->is_active);
        $this->assertSame('2026-09-13', $vend->begin_date->toDateString());
        $this->assertSame($ownKey->id, (int) $vend->key_id);
        $this->assertSame($this->eatz->id, (int) $vend->operator_id);
        $this->assertSame(1, (int) $vend->vend_model_id);
        $this->assertNull($vend->simcard_id);
    }

    public function test_an_operator_cannot_bind_another_operators_mapping(): void
    {
        $vend = $this->freezer(50002, $this->eatz->id);
        $theirMapping = $this->mapping('XO freezer', $this->other->id);
        $user = $this->user('operator_admin', $this->eatz->id);

        $this->actingAs($user)->post("/vends/{$vend->id}/update", [
            'label_name' => 'x', 'product_mapping_id' => $theirMapping->id, 'machine_type' => Vend::MACHINE_TYPE_SMART_FREEZER,
        ])->assertSessionHasErrors('product_mapping_id');
        $this->assertNull($vend->fresh()->product_mapping_id);

        $this->actingAs($user)->post("/vends/{$vend->id}/promote-upcoming-product-mapping", ['upcoming_product_mapping_id' => $theirMapping->id])
            ->assertSessionHasErrors('upcoming_product_mapping_id');
        $this->assertNull($vend->fresh()->product_mapping_id);
    }

    public function test_an_operator_cannot_save_another_operators_machine_or_see_the_passcode(): void
    {
        $theirs = $this->freezer(50003, $this->other->id);
        $own = $this->freezer(50002, $this->eatz->id);
        $user = $this->user('operator_supervisor', $this->eatz->id);

        $this->actingAs($user)->post("/vends/{$theirs->id}/update", ['label_name' => 'hijack'])->assertNotFound();
        $this->actingAs($user)->post("/vends/{$theirs->id}/unbind-customer/settings")->assertNotFound();
        $this->actingAs($user)->getJson("/vends/{$own->id}/freezer-passcode")->assertForbidden();
    }
}
