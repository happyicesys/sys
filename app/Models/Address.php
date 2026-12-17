<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Address extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'block_num',
        'building',
        'city',
        'company_name',
        'country_id',
        'full_address',
        'latitude',
        'longitude',
        'map_url',
        'postcode',
        'sequence',
        'street_name',
        'type',
        'unit_num',
    ];

    /**
     * A saved address must never describe two places (2026-12-17: Site 15601 kept "80 Mandai Lake Road
     * ... 729826" as its full address after its fields moved to 67 Ubi Ave 1; LSH Site 22 kept Jalan
     * Batu's map pin after its postcode moved to Fishery Port Road). The forms post only the fields they
     * picked, so a save that moves the address leaves the rest behind. When the postcode, block, street
     * or building changes and the same save does not set `full_address`, the stored one is dropped:
     * every reader builds the line from the parts when it is empty. When the pin moves (or the postcode
     * changes) and the same save does not set `map_url`, a link we made from the pin
     * ("www.google.com/maps?q=lat,lng", the CMS pull's format) is remade; a hand-typed link is dropped
     * only when the postcode changed, since it then points at the old place.
     */
    protected static function booted(): void
    {
        static::saving(function (Address $address) {
            if (! $address->exists) {
                return;
            }

            $moved = $address->isDirty(['postcode', 'block_num', 'street_name', 'building']);
            if ($moved && ! $address->isDirty('full_address')) {
                $address->full_address = null;
            }

            if ($address->isDirty('map_url')) {
                return;
            }
            $pinMoved = $address->isDirty(['latitude', 'longitude']);
            $postcodeMoved = $address->isDirty('postcode');
            if (! $pinMoved && ! $postcodeMoved) {
                return;
            }
            $current = (string) $address->map_url;
            $madeFromPin = $current === '' || str_starts_with($current, self::MAP_URL_PREFIX);
            if ($madeFromPin || $postcodeMoved) {
                $address->map_url = self::mapUrlFor($address->latitude, $address->longitude);
            }
        });
    }

    public const MAP_URL_PREFIX = 'www.google.com/maps?q=';

    /** Google Maps link from a pin, stored without a scheme (the forms render '//' + map_url). */
    public static function mapUrlFor($latitude, $longitude): ?string
    {
        if (! is_numeric($latitude) || ! is_numeric($longitude) || (float) $latitude == 0.0 || (float) $longitude == 0.0) {
            return null;
        }

        return self::MAP_URL_PREFIX.$latitude.','.$longitude;
    }

    // relationships
    public function country()
    {
        return $this->belongsTo(Country::class)->orderBy('sequence');
    }

    public function modelable()
    {
        return $this->morphTo();
    }

    // mutators
    // protected function countryId(): Attribute
    // {
    //     return Attribute::make(
    //         set: fn ($value) => $value ? $value : Country::where('name', 'Singapore')->first()->id,
    //     );
    // }
}
