<?php

namespace Database\Seeders;

use App\Models\GrabStoreProfile;
use App\Services\Grab\GrabStoreProfileService;
use Carbon\Carbon;
use Illuminate\Database\Seeder;

/**
 * What Grab showed for each store on 2026-11-10, read from the GrabMerchant portal (HIPL's
 * login, which also holds LEA's two Bulla stores). Idempotent: a store already read from
 * Grab later than this, or one this server does not have (lsh, IDN), is left alone.
 *
 *   php artisan db:seed --class=GrabStoreProfileSeeder
 */
class GrabStoreProfileSeeder extends Seeder
{
    public const FILE = 'database/data/grab_store_profiles_2026-11-10.json';

    public function run(GrabStoreProfileService $profiles): void
    {
        $data = json_decode(file_get_contents(base_path(self::FILE)), true, flags: JSON_THROW_ON_ERROR);
        $readAt = Carbon::parse($data['read_at'])->setTimezone(config('app.timezone'));

        $counts = ['saved' => 0, 'newer_kept' => 0, 'not_here' => 0];
        foreach ($data['stores'] as $store) {
            [$ref] = $profiles->findStore($store['grab_store_id']);
            if (! $ref) {
                $counts['not_here']++;

                continue;
            }
            $readBefore = GrabStoreProfile::query()->where('delivery_platform_ref_number_id', $ref->id)->value('read_at');
            if ($readBefore && Carbon::parse($readBefore)->gt($readAt)) {
                $counts['newer_kept']++;

                continue;
            }

            $profiles->save($ref, $store, GrabStoreProfile::SOURCE_MERCHANT_PORTAL, null, $readAt);
            $counts['saved']++;
        }

        $this->command?->info(sprintf(
            'Grab store profiles: %d saved, %d already read later, %d not on this server.',
            $counts['saved'], $counts['newer_kept'], $counts['not_here'],
        ));
    }
}
