<?php

namespace Tests\Feature;

use App\Models\Address;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A saved address never describes two places (2026-12-17): SG Site 15601 kept the zoo's full address after its
 * fields moved to Ubi, LSH Site 22 kept Jalan Batu's pin after its postcode moved to Fishery Port Road.
 */
class AddressStaleFieldsTest extends TestCase
{
    use RefreshDatabase;

    private function address(array $attributes = []): Address
    {
        return Address::forceCreate(array_merge([
            'modelable_type' => 'App\\Models\\Customer',
            'modelable_id' => 1,
            'type' => 2,
            'postcode' => '729826',
            'block_num' => '80',
            'street_name' => 'MANDAI LAKE ROAD',
            'building' => 'SINGAPORE ZOO',
            'full_address' => '80 MANDAI LAKE ROAD SINGAPORE ZOO SINGAPORE 729826',
            'latitude' => 1.404589,
            'longitude' => 103.790615,
            'map_url' => 'www.google.com/maps?q=1.404589,103.790615',
        ], $attributes));
    }

    public function test_moving_the_address_drops_the_old_full_address_and_remakes_the_pin_link(): void
    {
        $address = $this->address();

        $address->update([
            'postcode' => '408942', 'block_num' => '67', 'street_name' => 'UBI AVENUE 1', 'building' => 'INNOVATE @ UBI',
            'latitude' => 1.324268, 'longitude' => 103.892769,
        ]);

        $address->refresh();
        $this->assertNull($address->full_address);
        $this->assertSame('www.google.com/maps?q=1.324268,103.892769', $address->map_url);
    }

    public function test_a_save_that_sets_the_full_address_itself_keeps_it(): void
    {
        $address = $this->address();

        $address->update(['postcode' => '408942', 'full_address' => '67 UBI AVENUE 1 SINGAPORE 408942']);

        $this->assertSame('67 UBI AVENUE 1 SINGAPORE 408942', $address->refresh()->full_address);
    }

    public function test_a_save_that_moves_nothing_keeps_everything(): void
    {
        $address = $this->address(['map_url' => 'goo.gl/maps/entrance']);

        $address->update(['unit_num' => '#01-02', 'name' => 'Front desk']);

        $address->refresh();
        $this->assertSame('80 MANDAI LAKE ROAD SINGAPORE ZOO SINGAPORE 729826', $address->full_address);
        $this->assertSame('goo.gl/maps/entrance', $address->map_url);
    }

    public function test_a_hand_typed_link_survives_a_pin_nudge_but_not_a_new_postcode(): void
    {
        $address = $this->address(['map_url' => 'goo.gl/maps/entrance']);

        $address->update(['latitude' => 1.404600]);
        $this->assertSame('goo.gl/maps/entrance', $address->refresh()->map_url);

        $address->update(['postcode' => '408942', 'latitude' => 1.324268, 'longitude' => 103.892769]);
        $this->assertSame('www.google.com/maps?q=1.324268,103.892769', $address->refresh()->map_url);
    }

    public function test_a_new_postcode_with_no_pin_leaves_no_link(): void
    {
        $address = $this->address();

        $address->update(['postcode' => '619747', 'latitude' => null, 'longitude' => null]);

        $this->assertNull($address->refresh()->map_url);
    }

    public function test_every_address_picker_reads_onemaps_longitude_field(): void
    {
        // OneMap renamed LONGTITUDE to LONGITUDE; reading only the old name saved every picked address with
        // the previous address's longitude (all of LSH's re-addressed Sites, 2026-07 to 2026-12).
        foreach (['Customer/Edit', 'Customer/Create', 'Setting/Edit', 'Vend/Edit', 'Profile/Form'] as $page) {
            $source = file_get_contents(resource_path("js/Pages/{$page}.vue"));
            $this->assertStringNotContainsString('longitude: address.LONGTITUDE,', $source, $page);
            $this->assertStringContainsString('address.LONGITUDE ?? address.LONGTITUDE', $source, $page);
        }
    }
}
