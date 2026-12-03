<?php

namespace Tests\Feature;

use App\Http\Middleware\VerifyDeviceSignature;
use App\Jobs\PublishMqtt;
use App\Models\Customer;
use App\Models\FreezerPasscode;
use App\Models\FreezerPasscodeState;
use App\Models\Operator;
use App\Models\OpsJob;
use App\Models\OpsJobItem;
use App\Models\User;
use App\Models\Vend;
use App\Services\Freezer\FreezerPasscodes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * The smart freezer technician pad's 4-digit code per operator (Brian, 2026-12-02): set on Operator → Edit, fetched by
 * the freezer, and shown with what each freezer holds so a driver at an offline freezer knows which code to try.
 */
class FreezerPasscodeTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'TESTKEY000000001';

    private Operator $operator;

    private Operator $other;

    private Vend $vend;

    private Customer $site;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake([PublishMqtt::class]);
        foreach (['read operators', 'update operators', 'update operations', 'read machine-settings', 'update machine-settings'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        // Operator 1 is the unrestricted one, so neither of these may take that id.
        Operator::withoutGlobalScopes()->create(['code' => 'HIPL', 'name' => 'HIPL', 'is_active' => true]);
        $this->operator = Operator::withoutGlobalScopes()->create(['code' => 'OPA', 'name' => 'Operator A', 'is_active' => true]);
        $this->other = Operator::withoutGlobalScopes()->create(['code' => 'OPB', 'name' => 'Operator B', 'is_active' => true]);
        $this->site = Customer::create(['name' => 'Freezer Site', 'code' => 10002, 'operator_id' => $this->operator->id, 'status_id' => Customer::STATUS_ACTIVE]);
        $this->vend = $this->freezer(50001, $this->operator);
        $this->admin = $this->adminOf($this->operator);
    }

    private function freezer(int $code, Operator $operator, array $attributes = []): Vend
    {
        $vend = new Vend;
        $vend->forceFill($attributes + [
            'code' => $code, 'name' => "Freezer {$code}", 'machine_type' => Vend::MACHINE_TYPE_SMART_FREEZER, 'is_active' => 1,
            'operator_id' => $operator->id, 'customer_id' => $this->site->id, 'vend_model_id' => 1, 'private_key' => self::KEY,
            'is_testing' => 0, 'apk_version_code' => FreezerPasscodes::MIN_APK_VERSION_CODE,
        ])->save();

        return $vend;
    }

    private function adminOf(Operator $operator): User
    {
        $user = User::factory()->create(['operator_id' => $operator->id]);
        $user->givePermissionTo(['read operators', 'update operators']);

        return $user;
    }

    private function save(string $code, ?Operator $operator = null, ?User $as = null): TestResponse
    {
        $operator ??= $this->operator;

        return $this->actingAs($as ?? $this->admin)->postJson("/operators/{$operator->id}/freezer-passcode", ['code' => $code]);
    }

    private function page(?Operator $operator = null): array
    {
        $operator ??= $this->operator;

        return $this->actingAs($this->adminOf($operator))->getJson("/operators/{$operator->id}/freezer-passcode")
            ->assertOk()->json('freezerPasscode');
    }

    /** A freezer's signed check-in. */
    private function checkIn(?string $held, int $code = 50001, string $key = self::KEY): TestResponse
    {
        auth()->guard('web')->logout();
        $path = "/api/v1/vends/{$code}/passcode";
        $body = json_encode(['held' => $held]);
        $ts = (string) time();

        return $this->call('POST', $path, [], [], [], $this->transformHeadersToServerVars([
            'X-Device-Timestamp' => $ts,
            'X-Device-Signature' => VerifyDeviceSignature::sign($key, 'POST', $path, $ts, $body),
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ]), $body);
    }

    public function test_a_saved_code_reaches_the_freezer_and_the_second_check_in_confirms_it(): void
    {
        $this->save('4821')->assertOk()->assertJsonPath('freezerPasscode.current.code', '4821')
            ->assertJsonPath('freezerPasscode.current.set_by', $this->admin->name)
            ->assertJsonPath('freezerPasscode.previous.code', '9134')
            ->assertJsonPath('freezerPasscode.freezers.0.state', 'default')
            ->assertJsonPath('freezerPasscode.freezers.0.held_code', '9134');

        $answer = $this->checkIn(null)->assertOk()->assertJsonPath('code', '4821')->json();
        $this->assertStringContainsString('no-store', $this->checkIn(null)->headers->get('Cache-Control'));
        // Fetching is not receiving: only the freezer's own word that it holds the version counts.
        $this->assertSame('default', $this->page()['freezers'][0]['state']);

        $this->checkIn($answer['version'])->assertOk()->assertExactJson(['version' => $answer['version']]);
        $row = $this->page()['freezers'][0];
        $this->assertSame(['current', '4821'], [$row['state'], $row['held_code']]);
        $this->assertNotNull($row['checked_at']);
    }

    public function test_a_freezer_offline_across_two_changes_shows_the_code_it_still_holds(): void
    {
        $this->save('4821');
        $held = $this->checkIn(null)->json('version');
        $this->checkIn($held);
        $this->save('7305');
        $this->save('9164');

        $page = $this->page();
        $this->assertSame(['9164', '7305'], [$page['current']['code'], $page['previous']['code']]);
        $this->assertSame(['older', '4821'], [$page['freezers'][0]['state'], $page['freezers'][0]['held_code']]);

        // Back online: one check-in takes it straight to the current code.
        $this->checkIn($held)->assertJsonPath('code', '9164');
    }

    public function test_with_no_code_set_the_default_passcode_is_shown_and_never_sent(): void
    {
        // The digest built into the freezer app (TechAccess.PIN_SHA256): this page must name the code that opens it.
        $this->assertSame('96a99d3ea1dfaf32f7ebad7e833c6aa953010db452354875e7876d9315077e0e', hash('sha256', FreezerPasscodes::DEFAULT_CODE));

        $page = $this->page();
        $this->assertSame([FreezerPasscodes::DEFAULT_CODE, true, null], [$page['current']['code'], $page['current']['is_default'], $page['previous']]);
        $this->assertSame(FreezerPasscodes::DEFAULT_CODE, $page['freezers'][0]['held_code']);
        $this->checkIn(null)->assertExactJson(['version' => null]);

        // An old app knows only the default, whatever its operator set.
        $this->vend->forceFill(['apk_version_code' => 63])->save();
        $this->save('4821');
        $row = $this->page()['freezers'][0];
        $this->assertSame(['app_too_old', FreezerPasscodes::DEFAULT_CODE], [$row['state'], $row['held_code']]);

        // The default is an ordinary code otherwise: an operator may choose it.
        $this->save(FreezerPasscodes::DEFAULT_CODE)->assertOk();
    }

    public function test_only_an_operator_with_an_active_smart_freezer_may_set_one(): void
    {
        $admin = $this->adminOf($this->other);
        $url = "/operators/{$this->other->id}/edit";
        $has = fn (bool $expected) => $this->actingAs($admin)->get($url)->assertOk()
            ->assertInertia(fn ($page) => $page->component('Operator/Edit')->where('hasSmartFreezer', $expected));

        // A vending machine, a chiller and an inactive freezer are not smart freezers to set a code for.
        $this->freezer(2001, $this->other, ['machine_type' => Vend::MACHINE_TYPE_VENDING_MACHINE]);
        $this->freezer(2002, $this->other, ['machine_type' => Vend::MACHINE_TYPE_SMART_CHILLER]);
        $this->freezer(2003, $this->other, ['is_active' => 0]);
        $has(false);
        $this->save('7305', $this->other, $admin)->assertStatus(422)->assertJsonValidationErrors('code');
        $this->actingAs($admin)->getJson("/operators/{$this->other->id}/freezer-passcode")->assertNotFound();
        $this->assertSame(0, FreezerPasscode::count());

        $this->freezer(50002, $this->other);
        $has(true);
        $this->save('7305', $this->other, $admin)->assertOk();
    }

    public function test_held_since_is_the_first_confirmation_and_checked_at_the_last(): void
    {
        $this->save('4821');
        $version = $this->checkIn(null)->json('version');
        $this->checkIn($version);
        $since = FreezerPasscodeState::sole()->held_since;
        $this->travel(30)->minutes();
        $this->checkIn($version);

        $state = FreezerPasscodeState::sole();
        $this->assertTrue($state->held_since->equalTo($since));
        $this->assertTrue($state->checked_at->gt($since));
    }

    public function test_no_code_set_never_answers_a_code_and_never_clears_one(): void
    {
        $this->checkIn(null)->assertExactJson(['version' => null]);

        $this->save('4821');
        $held = $this->checkIn(null)->json('version');
        $this->vend->update(['operator_id' => $this->other->id]);
        $this->checkIn($held)->assertExactJson(['version' => null]);
        // Its new operator sees the code the freezer still opens with.
        $row = $this->page($this->other)['freezers'][0];
        $this->assertSame(['older', '4821'], [$row['state'], $row['held_code']]);
    }

    public function test_operators_have_their_own_codes_and_a_moved_freezer_takes_the_new_operators(): void
    {
        $this->save('4821');
        $this->freezer(50002, $this->other);
        $this->save('7305', $this->other, $this->adminOf($this->other));

        $this->checkIn(null)->assertJsonPath('code', '4821');
        $this->checkIn(null, 50002)->assertJsonPath('code', '7305');

        Queue::fake([PublishMqtt::class]);
        $this->vend->update(['operator_id' => $this->other->id]);
        Queue::assertPushed(PublishMqtt::class, 1);
        $this->checkIn(null)->assertJsonPath('code', '7305');

        // Any other save of the freezer sends nothing.
        Queue::fake([PublishMqtt::class]);
        $this->vend->update(['name' => 'Renamed']);
        Queue::assertNothingPushed();
    }

    public function test_the_nudge_goes_only_to_the_operators_active_freezers_that_understand_it_and_carries_no_code(): void
    {
        $this->freezer(50002, $this->other);
        $this->freezer(50003, $this->operator, ['apk_version_code' => FreezerPasscodes::MIN_APK_VERSION_CODE - 1]);
        $this->freezer(50004, $this->operator, ['is_active' => 0]);
        $this->freezer(2001, $this->operator, ['machine_type' => Vend::MACHINE_TYPE_VENDING_MACHINE]);

        $this->save('4821')->assertOk();

        Queue::assertPushed(PublishMqtt::class, 1);
        Queue::assertPushed(PublishMqtt::class, function (PublishMqtt $job) {
            $read = fn (string $property) => (fn () => $this->{$property})->call($job);
            [$fid, $length, $content, $md5] = explode(',', $read('message'));
            $frame = base64_decode($content);

            return $read('topic') === 'CM50001'
                && json_decode($frame, true)['Type'] === FreezerPasscodes::FRAME_TYPE
                && ! str_contains($frame, '4821')
                && $md5 === md5("{$fid},{$length},{$content}".self::KEY);
        });

        $states = collect($this->page()['freezers'])->pluck('state', 'code');
        $this->assertSame('app_too_old', $states['50003']);
        $this->assertCount(2, $states); // not another operator's, not an inactive freezer, not a vending machine
    }

    public function test_codes_that_are_not_4_digits_too_easy_or_unchanged_are_refused(): void
    {
        foreach (['', '123', '12345', 'abcd', '48 1', "4821\n", '４８２１', '1234', '0000', '7777', '9876', '0123', '3210'] as $bad) {
            // TrimStrings would turn "4821\n" into a good code, so that one is checked on the service itself.
            if ($bad === "4821\n") {
                $this->assertThrows(fn () => app(FreezerPasscodes::class)->set($this->operator, $bad, null));

                continue;
            }
            $this->save($bad)->assertStatus(422)->assertJsonValidationErrors('code');
        }
        $this->assertSame(0, FreezerPasscode::count());

        $this->save('0821')->assertOk()->assertJsonPath('freezerPasscode.current.code', '0821');
        $this->save('0821')->assertStatus(422);
        $this->save('2468')->assertOk();
        $this->save('0821')->assertOk(); // going back to an earlier code is allowed
        $this->assertSame(3, FreezerPasscode::count());
    }

    public function test_only_the_operators_own_admins_and_operator_1_may_read_or_set_it(): void
    {
        $this->save('4821');
        $foreign = $this->adminOf($this->other);
        $this->save('7305', $this->operator, $foreign)->assertForbidden();
        $this->actingAs($foreign)->getJson("/operators/{$this->operator->id}/freezer-passcode")->assertForbidden();

        $reader = User::factory()->create(['operator_id' => $this->operator->id]);
        $reader->givePermissionTo('read operators');
        $this->save('7305', $this->operator, $reader)->assertForbidden();
        $this->actingAs(User::factory()->create(['operator_id' => $this->operator->id]))
            ->getJson("/operators/{$this->operator->id}/freezer-passcode")->assertForbidden();

        $hipl = User::factory()->create(['operator_id' => 1]);
        $hipl->givePermissionTo(['read operators', 'update operators']);
        $this->save('7305', $this->operator, $hipl)->assertOk();
    }

    public function test_the_device_call_must_be_signed_and_only_a_freezer_is_answered(): void
    {
        $this->save('4821');
        $this->checkIn(null, key: 'wrong')->assertUnauthorized();
        $this->postJson('/api/v1/vends/50001/passcode', ['held' => null])->assertUnauthorized();
        $this->assertSame(0, FreezerPasscodeState::count());

        $this->freezer(2001, $this->operator, ['machine_type' => Vend::MACHINE_TYPE_VENDING_MACHINE]);
        $this->checkIn(null, 2001)->assertExactJson(['version' => null]);
        $this->checkIn('not a version')->assertStatus(422);
        // A version this server never issued (the freezer came from another one) is answered with the code it should have.
        $this->checkIn('01JABCDEFGHJKMNPQRSTVWXYZ0')->assertJsonPath('code', '4821');
        $this->assertNull($this->page()['freezers'][0]['held_code']);
    }

    public function test_the_code_is_encrypted_and_reaches_no_operator_list_and_no_audit_row(): void
    {
        $this->actingAs($this->admin);
        $this->save('4821')->assertOk();

        $this->assertStringNotContainsString('4821', DB::table('freezer_passcodes')->value('code'));
        $this->assertArrayNotHasKey('code', FreezerPasscode::sole()->toArray());
        $this->assertStringNotContainsString('4821', (string) DB::table('user_logs')->where('auditable_type', FreezerPasscode::class)->value('changes'));
        $this->assertStringNotContainsString('4821', json_encode(
            \App\Http\Resources\OperatorResource::make($this->operator->fresh())->resolve(request())
        ));
    }

    public function test_the_assigned_driver_sees_the_code_to_try_and_a_stranger_does_not(): void
    {
        $this->save('4821');
        $this->checkIn($this->checkIn(null)->json('version'));
        $this->save('7305');

        $driver = User::factory()->create(['operator_id' => $this->operator->id]);
        $job = OpsJob::create(['code' => 900200, 'date' => now()->toDateString(), 'status' => 1, 'delivered_by' => $driver->id, 'operator_id' => $this->operator->id]);
        $item = OpsJobItem::create(['ops_job_id' => $job->id, 'vend_id' => $this->vend->id, 'customer_id' => $this->site->id, 'status' => OpsJob::STATUS_PICKED]);
        $url = "/ops-jobs/items/{$item->id}/freezer-passcode";

        $this->actingAs($driver)->getJson($url)->assertOk()->assertJson([
            'current' => ['code' => '7305'], 'previous' => ['code' => '4821'],
            'freezer' => ['state' => 'older', 'held_code' => '4821'],
        ]);
        $this->actingAs(User::factory()->create(['operator_id' => $this->operator->id]))->getJson($url)->assertForbidden();

        $foreignOps = User::factory()->create(['operator_id' => $this->other->id]);
        $foreignOps->givePermissionTo('update operations');
        $this->actingAs($foreignOps)->getJson($url)->assertNotFound();
    }

    public function test_the_machine_page_shows_it_for_the_viewers_own_smart_freezers_only(): void
    {
        $this->save('4821');
        $user = fn (Operator|int $operator, string $permission) => tap(
            User::factory()->create(['operator_id' => $operator instanceof Operator ? $operator->id : $operator]),
            fn (User $user) => $user->givePermissionTo($permission),
        );
        $technician = $user($this->operator, 'update machine-settings');
        $url = "/vends/{$this->vend->id}/freezer-passcode";

        $response = $this->actingAs($technician)->getJson($url)->assertOk()->assertJson([
            'current' => ['code' => '4821'], 'previous' => ['code' => '9134'],
            'freezer' => ['state' => 'default', 'held_code' => '9134'],
        ]);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));

        // Not for a reader, another operator's staff, or a machine that is not a smart freezer.
        $this->actingAs($user($this->operator, 'read machine-settings'))->getJson($url)->assertForbidden();
        $this->actingAs($user($this->other, 'update machine-settings'))->getJson($url)->assertNotFound();
        foreach ([2001 => Vend::MACHINE_TYPE_VENDING_MACHINE, 2002 => Vend::MACHINE_TYPE_SMART_CHILLER] as $code => $type) {
            $machine = $this->freezer($code, $this->operator, ['machine_type' => $type]);
            $this->actingAs($technician)->getJson("/vends/{$machine->id}/freezer-passcode")->assertNotFound();
        }
        $this->actingAs($user(1, 'update machine-settings'))->getJson($url)->assertOk();
    }

    public function test_an_ops_job_item_of_another_machine_type_has_no_passcode(): void
    {
        $ops = User::factory()->create(['operator_id' => $this->operator->id]);
        $ops->givePermissionTo('update operations');
        $job = OpsJob::create(['code' => 900201, 'date' => now()->toDateString(), 'status' => 1, 'delivered_by' => $ops->id, 'operator_id' => $this->operator->id]);
        foreach ([2001 => Vend::MACHINE_TYPE_VENDING_MACHINE, 2002 => Vend::MACHINE_TYPE_SMART_CHILLER] as $code => $type) {
            $machine = $this->freezer($code, $this->operator, ['machine_type' => $type]);
            $item = OpsJobItem::create(['ops_job_id' => $job->id, 'vend_id' => $machine->id, 'customer_id' => $this->site->id, 'status' => OpsJob::STATUS_PICKED]);
            $this->actingAs($ops)->getJson("/ops-jobs/items/{$item->id}/freezer-passcode")->assertForbidden();
        }
    }
}
