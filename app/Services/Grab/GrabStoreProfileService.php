<?php

namespace App\Services\Grab;

use App\Models\Address;
use App\Models\DeliveryPlatformRefNumber;
use App\Models\DeliveryPlatformStoreEvent;
use App\Models\DeliveryProductMappingVend;
use App\Models\GrabStoreChangeRequest;
use App\Models\GrabStoreProfile;
use App\Services\GrabStoreService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The one writer of grab_store_profiles and grab_store_change_requests (Brian, 2026-11-10).
 * Grab's API cannot list a store's name or address, so what Grab shows is read from the
 * GrabMerchant portal (seeder / CSV import) or typed in, and every change to it is a store
 * event. A change we want goes to Grab's Help Centre form (Grab takes no new request by
 * email): this writes the text, then tracks the request until Grab has made it.
 */
class GrabStoreProfileService
{
    // Grab's "Request to update store information" form (log in first; the form is at the bottom).
    public const HELP_CENTRE_URL = 'https://help.grab.com/merchant/en-sg/360027910531-%E2%9C%8D%EF%B8%8F-Request-to-update-store\'s-information';

    // CSV columns, import and export alike. Lists are joined with these.
    public const CSV_COLUMNS = [
        'grab_store_id', 'name', 'address', 'postal_code', 'pickup_instructions', 'delivery_hours',
        'phone', 'email', 'services', 'partner_merchant_id',
    ];

    public const HOURS_SEPARATOR = ' | ';

    public const SERVICES_SEPARATOR = ', ';

    private const DAYS = ['mon' => 0, 'tue' => 1, 'wed' => 2, 'thu' => 3, 'fri' => 4, 'sat' => 5, 'sun' => 6];

    public function __construct(protected GrabStoreService $grabStores) {}

    /**
     * Records what Grab shows. Only the keys given are written; a value of null clears it.
     *
     * @return array<string, array{from: mixed, to: mixed}> what changed
     */
    public function save(DeliveryPlatformRefNumber $ref, array $values, string $source, ?int $userId, ?Carbon $readAt = null): array
    {
        $values = $this->normalise(array_intersect_key($values, array_flip(GrabStoreProfile::FIELDS)));

        return DB::transaction(function () use ($ref, $values, $source, $userId, $readAt) {
            $profile = GrabStoreProfile::query()->where('delivery_platform_ref_number_id', $ref->id)->lockForUpdate()->first()
                ?? new GrabStoreProfile(['delivery_platform_ref_number_id' => $ref->id]);

            $changes = [];
            foreach ($values as $field => $value) {
                if ($profile->{$field} !== $value) {
                    $changes[$field] = ['from' => $profile->{$field}, 'to' => $value];
                    $profile->{$field} = $value;
                }
            }
            if (! $changes && $profile->exists && ! $readAt) {
                return [];
            }

            $profile->open_minutes_per_week = self::openMinutesPerWeek($profile->delivery_hours);
            $profile->source = $source;
            $profile->updated_by = $userId;
            if ($readAt) {
                $profile->read_at = $readAt;
            }
            $profile->save();

            if ($changes) {
                $this->grabStores->event($ref, DeliveryPlatformStoreEvent::EVENT_GRAB_INFO, $userId, null, null, [
                    'source' => $source,
                    'changes' => $changes,
                ]);
            }

            return $changes;
        });
    }

    /**
     * Rows of a CSV in CSV_COLUMNS. A blank cell leaves that field as it is. Stores the
     * viewer may not see, or that cannot be told apart, are skipped and reported.
     *
     * @param  callable(int): bool  $mayTouch  operator id => allowed
     * @return array{updated: int, unchanged: int, skipped: array<int, array{line: int, grab_store_id: string, reason: string}>}
     */
    public function import(string $path, ?int $userId, callable $mayTouch, string $source = GrabStoreProfile::SOURCE_IMPORT, ?Carbon $readAt = null): array
    {
        $handle = fopen($path, 'r');
        if (! $handle) {
            throw ValidationException::withMessages(['file' => __('The file could not be read.')]);
        }

        try {
            $header = fgetcsv($handle);
            $columns = array_map(fn ($name) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $name))), $header ?: []);
            if (! in_array('grab_store_id', $columns, true)) {
                throw ValidationException::withMessages(['file' => __('The file needs a grab_store_id column. Download the CSV to see the format.')]);
            }

            $result = ['updated' => 0, 'unchanged' => 0, 'skipped' => []];
            $line = 1;
            while (($cells = fgetcsv($handle)) !== false) {
                $line++;
                if ($cells === [null] || ! array_filter($cells, fn ($cell) => trim((string) $cell) !== '')) {
                    continue;
                }
                $row = [];
                foreach ($columns as $index => $column) {
                    $row[$column] = trim((string) ($cells[$index] ?? ''));
                }
                $merchantId = $row['grab_store_id'] ?? '';

                [$ref, $reason] = $this->findStore($merchantId);
                if ($ref && ! $mayTouch((int) $ref->operator_id)) {
                    [$ref, $reason] = [null, 'not_yours'];
                }
                if (! $ref) {
                    $result['skipped'][] = ['line' => $line, 'grab_store_id' => $merchantId, 'reason' => $reason];

                    continue;
                }

                $values = [];
                foreach (GrabStoreProfile::FIELDS as $field) {
                    if (($row[$field] ?? '') !== '') {
                        $values[$field] = $row[$field];
                    }
                }
                $changes = $this->save($ref, $values, $source, $userId, $readAt);
                $result[$changes ? 'updated' : 'unchanged']++;
            }

            return $result;
        } finally {
            fclose($handle);
        }
    }

    /**
     * The store a merchant ID names: an exact match first, else the one store whose ID matches
     * without Grab's "4-" prefix (both spellings were typed on prod).
     *
     * @return array{0: ?DeliveryPlatformRefNumber, 1: ?string}
     */
    public function findStore(string $merchantId): array
    {
        $merchantId = trim($merchantId);
        if ($merchantId === '') {
            return [null, 'no_id'];
        }
        $exact = DeliveryPlatformRefNumber::query()->where('ref_number', $merchantId)->get();
        if ($exact->count() === 1) {
            return [$exact->first(), null];
        }

        $core = DeliveryPlatformRefNumber::coreRefNumber($merchantId);
        $matches = DeliveryPlatformRefNumber::query()
            ->where('ref_number', 'LIKE', '%'.$core)
            ->get()
            ->filter(fn ($ref) => DeliveryPlatformRefNumber::coreRefNumber($ref->ref_number) === $core);
        if ($matches->count() > 1) {
            // A typo duplicate that is switched off loses to the live spelling.
            $active = $matches->filter(fn ($ref) => (int) $ref->status === DeliveryPlatformRefNumber::STATUS_ACTIVE);
            $matches = $active->count() === 1 ? $active : $matches;
        }

        return match ($matches->count()) {
            1 => [$matches->first(), null],
            0 => [null, 'not_found'],
            default => [null, 'ambiguous'],
        };
    }

    /** One CSV row per store, in CSV_COLUMNS. */
    public function csvRow(DeliveryPlatformRefNumber $ref): array
    {
        $profile = $ref->grabProfile;

        return [
            $ref->ref_number,
            $profile?->name,
            $profile?->address,
            $profile?->postal_code,
            $profile?->pickup_instructions,
            implode(self::HOURS_SEPARATOR, $profile?->delivery_hours ?? []),
            $profile?->phone,
            $profile?->email,
            implode(self::SERVICES_SEPARATOR, $profile?->services ?? []),
            $profile?->partner_merchant_id,
        ];
    }

    /** A change to ask Grab for: name, address, postal code and/or pick-up note. */
    public function createRequest(DeliveryPlatformRefNumber $ref, array $wanted, ?string $notes, ?int $userId): GrabStoreChangeRequest
    {
        $profile = $ref->grabProfile;
        $wanted = $this->normalise(array_intersect_key($wanted, array_flip(GrabStoreChangeRequest::FIELDS)));

        $changes = [];
        foreach ($wanted as $field => $value) {
            if ($value !== null && $value !== $profile?->{$field}) {
                $changes[$field] = ['from' => $profile?->{$field}, 'to' => $value];
            }
        }
        if (! $changes) {
            throw ValidationException::withMessages(['changes' => __('Nothing to change: every field already matches what Grab shows.')]);
        }
        if (GrabStoreChangeRequest::query()->where('delivery_platform_ref_number_id', $ref->id)
            ->whereIn('status', GrabStoreChangeRequest::OPEN_STATUSES)->exists()) {
            throw ValidationException::withMessages(['changes' => __('This store already has a change request open. Finish or cancel it first.')]);
        }

        return DB::transaction(function () use ($ref, $profile, $changes, $notes, $userId) {
            $request = GrabStoreChangeRequest::create([
                'delivery_platform_ref_number_id' => $ref->id,
                'status' => GrabStoreChangeRequest::STATUS_DRAFT,
                'changes' => $changes,
                'request_text' => self::requestText($ref->ref_number, $profile, $changes),
                'notes' => $notes,
                'created_by' => $userId,
            ]);
            $this->requestEvent($ref, $request, $userId);

            return $request;
        });
    }

    /** Sent on Grab's Help Centre form; Grab's CRM number may come later. */
    public function markSent(GrabStoreChangeRequest $request, ?string $crmNumber, ?int $userId): GrabStoreChangeRequest
    {
        $this->assertStatus($request, [GrabStoreChangeRequest::STATUS_DRAFT, GrabStoreChangeRequest::STATUS_SENT]);

        return DB::transaction(function () use ($request, $crmNumber, $userId) {
            $first = $request->status === GrabStoreChangeRequest::STATUS_DRAFT;
            $request->forceFill([
                'status' => GrabStoreChangeRequest::STATUS_SENT,
                'crm_number' => $this->clean($crmNumber) ?? $request->crm_number,
                'sent_at' => $first ? now() : $request->sent_at,
                'sent_by' => $first ? $userId : $request->sent_by,
            ])->save();
            $this->requestEvent($request->deliveryPlatformRefNumber, $request, $userId);

            return $request;
        });
    }

    /** Grab says it is done: the new values become what Grab shows. */
    public function markDone(GrabStoreChangeRequest $request, ?int $userId): GrabStoreChangeRequest
    {
        $this->assertStatus($request, GrabStoreChangeRequest::OPEN_STATUSES);

        return DB::transaction(function () use ($request, $userId) {
            $request->forceFill([
                'status' => GrabStoreChangeRequest::STATUS_DONE,
                'closed_at' => now(),
                'closed_by' => $userId,
                'sent_at' => $request->sent_at ?? now(),
                'sent_by' => $request->sent_by ?? $userId,
            ])->save();

            $ref = $request->deliveryPlatformRefNumber;
            $this->requestEvent($ref, $request, $userId);
            $this->save(
                $ref,
                collect($request->changes)->map(fn ($change) => $change['to'])->all(),
                GrabStoreProfile::SOURCE_CHANGE_REQUEST,
                $userId,
            );

            return $request;
        });
    }

    public function cancel(GrabStoreChangeRequest $request, ?int $userId): GrabStoreChangeRequest
    {
        $this->assertStatus($request, GrabStoreChangeRequest::OPEN_STATUSES);

        return DB::transaction(function () use ($request, $userId) {
            $request->forceFill([
                'status' => GrabStoreChangeRequest::STATUS_CANCELLED,
                'closed_at' => now(),
                'closed_by' => $userId,
            ])->save();
            $this->requestEvent($request->deliveryPlatformRefNumber, $request, $userId);

            return $request;
        });
    }

    /**
     * The Help Centre text (the grabcollection Template 1): the Grab ID and store name always,
     * then only the lines that change.
     */
    public static function requestText(string $merchantId, ?GrabStoreProfile $profile, array $changes): string
    {
        $value = fn (string $field) => array_key_exists($field, $changes) ? $changes[$field]['to'] : $profile?->{$field};

        $lines = [
            'Please update Grab Store information to below:',
            'Grab ID: '.$merchantId,
            (string) $value('name'),
        ];
        if (array_key_exists('address', $changes) || array_key_exists('postal_code', $changes)) {
            $lines[] = 'Address: '.implode(', ', array_filter([$value('address'), $value('postal_code')]));
        }
        if (array_key_exists('pickup_instructions', $changes)) {
            $lines[] = 'Pick-Up Instructions:';
            $lines[] = (string) $value('pickup_instructions');
        }

        return implode("\n", $lines);
    }

    /**
     * The Site's delivery address, in the shape Grab shows (street, unit, building; postal code apart).
     *
     * @return array{address: ?string, postal_code: ?string}
     */
    public static function siteAddress(?Address $address): array
    {
        if (! $address) {
            return ['address' => null, 'postal_code' => null];
        }
        $street = trim((string) $address->street_name);
        $block = trim((string) $address->block_num);
        // Ops often type the block into the street too ("8 Flora Dr").
        if ($block !== '' && ! str_starts_with(strtolower($street), strtolower($block))) {
            $street = trim($block.' '.$street);
        }
        $parts = array_filter([$street, trim((string) $address->unit_num), trim((string) $address->building)]);

        return [
            'address' => $parts ? implode(', ', $parts) : null,
            'postal_code' => self::postal($address->postcode),
        ];
    }

    /** The Site of the machine the store is on now, by its delivery address. */
    public static function siteAddressOf(?DeliveryProductMappingVend $binding): array
    {
        return self::siteAddress($binding?->customer?->deliveryAddress);
    }

    /** Grab's address and the machine's Site are in different places (by postal code). */
    public static function addressMismatch(?GrabStoreProfile $profile, array $siteAddress): bool
    {
        $grab = self::postal($profile?->postal_code);
        $site = self::postal($siteAddress['postal_code'] ?? null);

        return $grab !== null && $site !== null && $grab !== $site;
    }

    /**
     * Minutes a week the store takes orders, from Grab's hours lines ("Mon-Sun, 12:00 AM-11:59 PM",
     * "Tue, Closed", "Mon-Sat 00:00-23:59"). Null when a line cannot be read.
     */
    public static function openMinutesPerWeek(?array $lines): ?int
    {
        if (! $lines) {
            return null;
        }

        $total = 0;
        foreach ($lines as $line) {
            if (! preg_match('/^\s*([A-Za-z]{3})(?:\s*-\s*([A-Za-z]{3}))?\s*,?\s*(.*)$/', (string) $line, $match)) {
                return null;
            }
            $from = self::DAYS[strtolower($match[1])] ?? null;
            $to = $match[2] !== '' ? (self::DAYS[strtolower($match[2])] ?? null) : $from;
            if ($from === null || $to === null) {
                return null;
            }
            $days = ($to - $from + 7) % 7 + 1;

            $rest = trim($match[3]);
            if (strcasecmp($rest, 'closed') === 0) {
                continue;
            }
            preg_match_all('/(\d{1,2}:\d{2}\s*(?:AM|PM)?)\s*-\s*(\d{1,2}:\d{2}\s*(?:AM|PM)?)/i', $rest, $ranges, PREG_SET_ORDER);
            if (! $ranges) {
                return null;
            }
            $minutes = 0;
            foreach ($ranges as $range) {
                $start = self::minuteOfDay($range[1]);
                $end = self::minuteOfDay($range[2]);
                if ($start === null || $end === null) {
                    return null;
                }
                $minutes += $end >= $start ? $end - $start : $end + 1440 - $start;
            }
            $total += $days * $minutes;
        }

        return $total;
    }

    private static function minuteOfDay(string $time): ?int
    {
        if (! preg_match('/^(\d{1,2}):(\d{2})\s*(AM|PM)?$/i', trim($time), $match)) {
            return null;
        }
        [$hour, $minute, $half] = [(int) $match[1], (int) $match[2], strtoupper($match[3] ?? '')];
        if ($half !== '') {
            if ($hour < 1 || $hour > 12) {
                return null;
            }
            $hour = $hour % 12 + ($half === 'PM' ? 12 : 0);
        }

        return $hour < 24 && $minute < 60 ? $hour * 60 + $minute : null;
    }

    private static function postal(?string $value): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $value);

        return $digits !== '' ? $digits : null;
    }

    private function normalise(array $values): array
    {
        foreach ($values as $field => $value) {
            $values[$field] = match ($field) {
                'delivery_hours' => $this->list($value, '/\s*\|\s*|\r?\n/'),
                'services' => $this->list($value, '/\s*[,·]\s*|\r?\n/u'),
                'postal_code' => self::postal($value),
                default => $this->clean($value),
            };
        }

        return $values;
    }

    private function list($value, string $separator): ?array
    {
        $items = is_array($value) ? $value : preg_split($separator, (string) $value);
        $items = array_values(array_filter(array_map(fn ($item) => trim((string) $item), $items), fn ($item) => $item !== ''));

        return $items ?: null;
    }

    private function clean($value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function assertStatus(GrabStoreChangeRequest $request, array $allowed): void
    {
        if (! in_array($request->status, $allowed, true)) {
            throw ValidationException::withMessages(['status' => __('This change request is already closed; reload the page.')]);
        }
    }

    private function requestEvent(?DeliveryPlatformRefNumber $ref, GrabStoreChangeRequest $request, ?int $userId): void
    {
        $this->grabStores->event($ref, DeliveryPlatformStoreEvent::EVENT_CHANGE_REQUEST, $userId, null, null, [
            'request_id' => $request->id,
            'status' => $request->status,
            'crm_number' => $request->crm_number,
            'changes' => $request->changes,
        ]);
    }
}
