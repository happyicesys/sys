<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\DeliveryPlatformRefNumber;
use App\Models\DeliveryPlatformStoreEvent;
use App\Models\GrabStoreChangeRequest;
use App\Models\GrabStoreProfile;
use App\Models\User;
use App\Models\Vend;
use App\Services\Grab\GrabStoreProfileService;
use Carbon\Carbon;
use Database\Seeders\GrabStoreProfileSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Tests\Support\Grab\BuildsGrabStore;
use Tests\TestCase;

/**
 * Grab Stores → Grab info (Brian, 2026-11-10): what Grab shows for a store, read from the
 * GrabMerchant portal (seeder / import) or typed in, flagged against the machine's Site,
 * and changes asked of Grab on its Help Centre form, tracked until Grab has made them.
 */
class GrabStoreProfilesTest extends TestCase
{
    use BuildsGrabStore;
    use RefreshDatabase;

    // A store in the 2026-11-10 portal read (SAFRA Punggol).
    private const MERCHANT = '4-CZLXALNVKETVNT';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config(['grab.webhook_auth' => 'off', 'grab.store_api_spacing_ms' => 0]);
        $this->buildGrabOperator();
        $this->grabItem('U-49', 11, 280);
        Queue::fake();
        Http::fake(['*' => Http::response([], 200)]);

        foreach (['read delivery-platform-vends', 'update delivery-platform-vends'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $this->user = User::factory()->create(['operator_id' => $this->grabMapping->operator_id]);
        $this->user->givePermissionTo(['read delivery-platform-vends', 'update delivery-platform-vends']);
    }

    private function service(): GrabStoreProfileService
    {
        return app(GrabStoreProfileService::class);
    }

    /** The store on machine 2442, whose Site's delivery address is at $postcode. */
    private function storeAtSite(string $postcode = '828654'): DeliveryPlatformRefNumber
    {
        $binding = $this->bindGrabStore(2442, self::MERCHANT, [11 => ['qty' => 5, 'capacity' => 10]]);
        $site = Customer::create(['name' => 'Sentul Crescent, Punggol SAFRA', 'code' => 'S2442', 'operator_id' => $this->grabMapping->operator_id, 'status_id' => Customer::STATUS_ACTIVE]);
        $site->addresses()->create(['type' => 2, 'block_num' => '9', 'street_name' => 'SENTUL CRESCENT', 'building' => 'SAFRA CLUBHOUSE (PUNGGOL)', 'postcode' => $postcode]);
        Vend::query()->withoutGlobalScopes()->whereKey($binding->vend_id)->update(['customer_id' => $site->id]);
        $binding->forceFill(['customer_id' => $site->id])->save();

        return $binding->deliveryPlatformRefNumber;
    }

    public function test_grab_hours_are_read_as_minutes_a_week(): void
    {
        $this->assertSame(7 * 1439, GrabStoreProfileService::openMinutesPerWeek(['Mon-Sun, 12:00 AM-11:59 PM']));
        $this->assertSame(7 * (60 + 1019), GrabStoreProfileService::openMinutesPerWeek(['Mon-Sun, 12:00 AM-1:00 AM, 7:00 AM-11:59 PM']));
        // Grab's "closed by hours" trick: one minute a week.
        $this->assertSame(1, GrabStoreProfileService::openMinutesPerWeek(['Mon, Closed', 'Tue, 3:00 AM-3:01 AM', 'Wed-Sun, Closed']));
        $this->assertSame(6 * 1439 + 720, GrabStoreProfileService::openMinutesPerWeek(['Mon-Sat 00:00-23:59', 'Sun 10:00-22:00']));
        $this->assertNull(GrabStoreProfileService::openMinutesPerWeek(['Weekdays only']));
        $this->assertNull(GrabStoreProfileService::openMinutesPerWeek(null));
    }

    public function test_saving_what_grab_shows_records_only_real_changes(): void
    {
        $ref = $this->storeAtSite();

        $changes = $this->service()->save($ref, [
            'name' => ' Ice Cream Vending Machine (Unmanned Store) - SAFRA Punggol ',
            'postal_code' => 'S 828654',
            'delivery_hours' => "Mon, Closed\nTue, 3:00 AM-3:01 AM\nWed-Sun, Closed",
            'services' => 'Food delivery · GrabPay',
        ], GrabStoreProfile::SOURCE_MANUAL, $this->user->id);

        $profile = $ref->grabProfile()->first();
        $this->assertSame(['name', 'postal_code', 'delivery_hours', 'services'], array_keys($changes));
        $this->assertSame('Ice Cream Vending Machine (Unmanned Store) - SAFRA Punggol', $profile->name);
        $this->assertSame('828654', $profile->postal_code);
        $this->assertSame(['Food delivery', 'GrabPay'], $profile->services);
        $this->assertTrue($profile->hoursClosed());

        // The same values again change nothing and record nothing.
        $this->assertSame([], $this->service()->save($ref, ['postal_code' => '828654'], GrabStoreProfile::SOURCE_MANUAL, $this->user->id));
        $this->assertSame(1, DeliveryPlatformStoreEvent::query()->where('event', DeliveryPlatformStoreEvent::EVENT_GRAB_INFO)->count());
    }

    public function test_the_list_flags_a_grab_address_that_is_not_the_machines_site(): void
    {
        $ref = $this->storeAtSite('828654');
        $this->service()->save($ref, ['address' => '3 Gateway Dr, #03-13, Jurong East', 'postal_code' => '608532'], GrabStoreProfile::SOURCE_MANUAL, null);

        $row = $this->actingAs($this->user)->get('/grab-stores')->assertOk()
            ->viewData('page')['props']['stores']['data'][0];

        $this->assertTrue($row['grab_address_mismatch']);
        $this->assertSame('828654', $row['site_address']['postal_code']);
        $this->assertSame('9 SENTUL CRESCENT, SAFRA CLUBHOUSE (PUNGGOL)', $row['site_address']['address']);
        $this->assertSame('608532', $row['grab']['postal_code']);

        // Same postal code: no flag.
        $this->service()->save($ref, ['postal_code' => '828654'], GrabStoreProfile::SOURCE_MANUAL, null);
        $row = $this->actingAs($this->user)->get('/grab-stores')->viewData('page')['props']['stores']['data'][0];
        $this->assertFalse($row['grab_address_mismatch']);
    }

    public function test_an_import_updates_known_stores_keeps_blank_cells_and_reports_the_rest(): void
    {
        $ref = $this->storeAtSite();
        $this->service()->save($ref, ['phone' => '6587188597', 'email' => 'kent@happyice.com.sg'], GrabStoreProfile::SOURCE_MANUAL, null);

        $csv = implode("\n", [
            implode(',', GrabStoreProfileService::CSV_COLUMNS),
            // Without the "4-" prefix, a blank phone: the phone stays.
            'CZLXALNVKETVNT,SAFRA Punggol,"9, Sentul Crescent, Punggol",828654,,"Mon-Sun, 12:00 AM-11:59 PM",,grabcollection.sg@happyice.com.sg,"Food delivery, Self pick-up",2442',
            '4-NOSUCHSTORE,Somewhere,,,,,,,,',
        ]);
        $file = UploadedFile::fake()->createWithContent('grab.csv', $csv);

        $result = $this->actingAs($this->user)->post('/grab-stores/grab-info/import', ['file' => $file])->assertOk()->json();

        $this->assertSame(1, $result['updated']);
        $this->assertSame([['line' => 3, 'grab_store_id' => '4-NOSUCHSTORE', 'reason' => 'not_found']], $result['skipped']);
        $profile = $ref->grabProfile()->first();
        $this->assertSame('6587188597', $profile->phone);
        $this->assertSame('grabcollection.sg@happyice.com.sg', $profile->email);
        $this->assertSame(['Food delivery', 'Self pick-up'], $profile->services);
        $this->assertSame('2442', $profile->partner_merchant_id);
        $this->assertNotNull($profile->read_at);
        $this->assertSame(GrabStoreProfile::SOURCE_IMPORT, $profile->source);
    }

    public function test_an_import_skips_stores_the_viewer_may_not_see(): void
    {
        $ref = $this->storeAtSite();
        $path = tempnam(sys_get_temp_dir(), 'grab');
        file_put_contents($path, "grab_store_id,name\n".self::MERCHANT.",Not mine\n");

        $result = $this->service()->import($path, null, fn () => false);

        $this->assertSame('not_yours', $result['skipped'][0]['reason']);
        $this->assertNull($ref->grabProfile()->first());
    }

    public function test_the_export_lists_every_store_in_the_import_format(): void
    {
        $ref = $this->storeAtSite();
        $this->service()->save($ref, ['name' => 'SAFRA Punggol', 'delivery_hours' => ['Mon-Sun, 12:00 AM-11:59 PM']], GrabStoreProfile::SOURCE_MANUAL, null);

        $csv = $this->actingAs($this->user)->get('/grab-stores/grab-info/export')->assertOk()->streamedContent();

        $lines = array_map('str_getcsv', array_filter(explode("\n", $csv)));
        $this->assertSame(GrabStoreProfileService::CSV_COLUMNS, $lines[0]);
        $this->assertSame([self::MERCHANT, 'SAFRA Punggol'], array_slice($lines[1], 0, 2));
        $this->assertSame('Mon-Sun, 12:00 AM-11:59 PM', $lines[1][5]);
    }

    public function test_a_change_request_is_written_sent_and_done(): void
    {
        $ref = $this->storeAtSite();
        $this->service()->save($ref, [
            'name' => 'Ice Cream Vending Machine (Unmanned Store) - Westgate',
            'address' => '3 Gateway Dr, #03-13, Jurong East',
            'postal_code' => '608532',
        ], GrabStoreProfile::SOURCE_MERCHANT_PORTAL, null);

        $response = $this->actingAs($this->user)->postJson("/grab-stores/{$ref->id}/change-requests", [
            'name' => 'Ice Cream Vending Machine (Unmanned Store) - Westgate',
            'address' => '9, Sentul Crescent, Punggol',
            'postal_code' => '828654',
            'pickup_instructions' => '',
        ])->assertOk();

        $request = GrabStoreChangeRequest::findOrFail($response->json('request.id'));
        $this->assertSame(GrabStoreChangeRequest::STATUS_DRAFT, $request->status);
        $this->assertSame(['address', 'postal_code'], array_keys($request->changes));
        $this->assertSame(implode("\n", [
            'Please update Grab Store information to below:',
            'Grab ID: '.self::MERCHANT,
            'Ice Cream Vending Machine (Unmanned Store) - Westgate',
            'Address: 9, Sentul Crescent, Punggol, 828654',
        ]), $request->request_text);

        // One open request per store.
        $this->actingAs($this->user)->postJson("/grab-stores/{$ref->id}/change-requests", ['name' => 'Another'])->assertStatus(422);

        $this->actingAs($this->user)->postJson("/grab-stores/change-requests/{$request->id}/sent", ['crm_number' => '123456'])->assertOk();
        $this->assertSame('123456', $request->fresh()->crm_number);
        $this->assertNotNull($request->fresh()->sent_at);

        $this->actingAs($this->user)->postJson("/grab-stores/change-requests/{$request->id}/done")->assertOk();
        $profile = $ref->grabProfile()->first();
        $this->assertSame('828654', $profile->postal_code);
        $this->assertSame('9, Sentul Crescent, Punggol', $profile->address);
        $this->assertSame(GrabStoreProfile::SOURCE_CHANGE_REQUEST, $profile->source);
        $this->assertSame(
            ['draft', 'sent', 'done'],
            DeliveryPlatformStoreEvent::query()->where('event', DeliveryPlatformStoreEvent::EVENT_CHANGE_REQUEST)->orderBy('id')->get()->pluck('data.status')->all(),
        );

        // A closed request cannot be acted on again.
        $this->actingAs($this->user)->postJson("/grab-stores/change-requests/{$request->id}/cancel")->assertStatus(422);
    }

    public function test_a_change_request_that_changes_nothing_is_refused(): void
    {
        $ref = $this->storeAtSite();
        $this->service()->save($ref, ['name' => 'SAFRA Punggol'], GrabStoreProfile::SOURCE_MANUAL, null);

        $this->expectException(ValidationException::class);
        $this->service()->createRequest($ref, ['name' => 'SAFRA Punggol'], null, null);
    }

    public function test_the_pick_up_note_change_carries_its_own_lines(): void
    {
        $ref = $this->storeAtSite();
        $this->service()->save($ref, ['name' => 'SAFRA Punggol', 'pickup_instructions' => 'Old note'], GrabStoreProfile::SOURCE_MANUAL, null);

        $request = $this->service()->createRequest($ref, ['pickup_instructions' => "Tap Grab Collection\nEnter the order number"], null, null);

        $this->assertSame(implode("\n", [
            'Please update Grab Store information to below:',
            'Grab ID: '.self::MERCHANT,
            'SAFRA Punggol',
            'Pick-Up Instructions:',
            "Tap Grab Collection\nEnter the order number",
        ]), $request->request_text);
    }

    public function test_the_grab_info_window_needs_the_store_to_be_visible(): void
    {
        $ref = $this->storeAtSite();
        $stranger = User::factory()->create(['operator_id' => 999]);
        $stranger->givePermissionTo(['read delivery-platform-vends']);

        $this->actingAs($stranger)->get("/grab-stores/{$ref->id}/grab-info")->assertForbidden();

        $info = $this->actingAs($this->user)->get("/grab-stores/{$ref->id}/grab-info")->assertOk()->json();
        $this->assertSame('828654', $info['site']['postal_code']);
        $this->assertNull($info['profile']);
    }

    public function test_the_seeder_fills_known_stores_once_and_never_over_a_later_read(): void
    {
        $ref = $this->storeAtSite();

        $this->seed(GrabStoreProfileSeeder::class);

        $profile = $ref->grabProfile()->first();
        $this->assertSame('Ice Cream Vending Machine (Unmanned Store) - SAFRA Punggol', $profile->name);
        $this->assertSame('9, Sentul Crescent, Punggol', $profile->address);
        $this->assertSame('828654', $profile->postal_code);
        $this->assertSame(GrabStoreProfile::SOURCE_MERCHANT_PORTAL, $profile->source);
        $this->assertSame('2026-11-10 12:00:00', $profile->read_at->format('Y-m-d H:i:s'));
        // Only this store exists here: the seeder made no other profile.
        $this->assertSame(1, GrabStoreProfile::count());

        // Read again later by a person: the seeder leaves it.
        $this->service()->save($ref, ['name' => 'Renamed on Grab'], GrabStoreProfile::SOURCE_MANUAL, null, Carbon::parse('2026-11-11 09:00'));
        $this->seed(GrabStoreProfileSeeder::class);
        $this->assertSame('Renamed on Grab', $ref->grabProfile()->first()->name);
    }
}
