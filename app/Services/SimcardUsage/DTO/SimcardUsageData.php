<?php

namespace App\Services\SimcardUsage\DTO;

use Carbon\Carbon;

/**
 * Provider-agnostic snapshot of one sim's live status — what the
 * Simcard Index shows (status / active / expire / used / balance / package).
 */
class SimcardUsageData
{
    public function __construct(
        public readonly string $simNo,
        public readonly ?string $status,
        public readonly ?Carbon $activeAt,
        public readonly ?Carbon $expireAt,
        public readonly ?float $usedMb,
        // MB left on the current package, when the API says (VoicePing CMI
        // does; Singtel sends null — the package's quota_mb fills in).
        public readonly ?float $balanceMb = null,
        public readonly ?string $packageName = null,
        // The telco's id for this package purchase; changes on a renewal.
        public readonly ?string $orderId = null,
    ) {}
}
