<?php

namespace App\Http\Controllers;

use App\Models\DeliveryPlatformRefNumber;
use App\Models\GrabStoreChangeRequest;
use App\Models\GrabStoreProfile;
use App\Services\Grab\GrabStoreProfileService;
use App\Support\Grab\GrabStoreVisibility;
use Illuminate\Http\Request;

/**
 * Grab Stores → Grab info (Brian, 2026-11-10): what Grab shows for a store, typed in or
 * imported from a GrabMerchant portal read, and the changes asked of Grab on its Help
 * Centre form. Every write goes through GrabStoreProfileService.
 */
class GrabStoreProfileController extends Controller
{
    public function __construct(protected GrabStoreProfileService $profiles) {}

    public function show($id)
    {
        $ref = $this->accessibleRef($id);
        $ref->load([
            'grabProfile.updatedBy:id,name',
            'grabChangeRequests' => fn ($query) => $query->limit(20)->with(['createdBy:id,name', 'sentBy:id,name', 'closedBy:id,name']),
        ]);
        $binding = $ref->openDeliveryProductMappingVends()->withoutGlobalScopes()
            ->with(['customer:id,code,name,virtual_customer_prefix,virtual_customer_code', 'customer.deliveryAddress'])
            ->first();

        return response()->json([
            'store' => ['id' => $ref->id, 'ref_number' => $ref->ref_number],
            'profile' => self::profileData($ref->grabProfile),
            'site' => $binding ? [
                'vend_code' => $binding->vend_code,
                'name' => $binding->siteName(),
            ] + GrabStoreProfileService::siteAddressOf($binding) : null,
            'requests' => $ref->grabChangeRequests->map(fn (GrabStoreChangeRequest $request) => self::requestData($request))->values(),
            'help_centre_url' => GrabStoreProfileService::HELP_CENTRE_URL,
        ]);
    }

    public function update(Request $request, $id)
    {
        $ref = $this->accessibleRef($id);
        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'postal_code' => ['nullable', 'string', 'max:16'],
            'pickup_instructions' => ['nullable', 'string', 'max:2000'],
            'delivery_hours' => ['nullable', 'string', 'max:2000'],
            'phone' => ['nullable', 'string', 'max:32'],
            'email' => ['nullable', 'string', 'max:255'],
            'services' => ['nullable', 'string', 'max:255'],
            'partner_merchant_id' => ['nullable', 'string', 'max:64'],
            'read_from_grab' => ['nullable', 'boolean'],
        ]);

        // A form posts every field: an empty one clears it.
        $values = [];
        foreach (GrabStoreProfile::FIELDS as $field) {
            $values[$field] = $validated[$field] ?? null;
        }
        $changes = $this->profiles->save(
            $ref,
            $values,
            GrabStoreProfile::SOURCE_MANUAL,
            auth()->id(),
            ! empty($validated['read_from_grab']) ? now() : null,
        );

        return response()->json(['changed' => count($changes)]);
    }

    public function import(Request $request)
    {
        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt', 'max:2048']]);

        $result = $this->profiles->import(
            $request->file('file')->getRealPath(),
            auth()->id(),
            fn (int $operatorId) => GrabStoreVisibility::allows($operatorId),
            GrabStoreProfile::SOURCE_IMPORT,
            now(),
        );

        return response()->json($result);
    }

    /** Every store the viewer may see, in the import's format: fill it in and import it back. */
    public function export()
    {
        $refs = DeliveryPlatformRefNumber::query()
            ->whereIn('operator_id', GrabStoreVisibility::operatorIds())
            ->with('grabProfile')
            ->orderByRaw('status = ? DESC', [DeliveryPlatformRefNumber::STATUS_ACTIVE])
            ->orderBy('ref_number')
            ->get();

        return response()->streamDownload(function () use ($refs) {
            $out = fopen('php://output', 'w');
            fputcsv($out, GrabStoreProfileService::CSV_COLUMNS);
            foreach ($refs as $ref) {
                fputcsv($out, $this->profiles->csvRow($ref));
            }
            fclose($out);
        }, 'grab_stores_'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv']);
    }

    public function storeRequest(Request $request, $id)
    {
        $ref = $this->accessibleRef($id);
        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'postal_code' => ['nullable', 'string', 'max:16'],
            'pickup_instructions' => ['nullable', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $changeRequest = $this->profiles->createRequest(
            $ref,
            array_intersect_key($validated, array_flip(GrabStoreChangeRequest::FIELDS)),
            $validated['notes'] ?? null,
            auth()->id(),
        );

        return response()->json(['request' => self::requestData($changeRequest)]);
    }

    public function sent(Request $request, $requestId)
    {
        $changeRequest = $this->accessibleRequest($requestId);
        $validated = $request->validate(['crm_number' => ['nullable', 'string', 'max:64']]);

        return response()->json(['request' => self::requestData($this->profiles->markSent($changeRequest, $validated['crm_number'] ?? null, auth()->id()))]);
    }

    public function done($requestId)
    {
        return response()->json(['request' => self::requestData($this->profiles->markDone($this->accessibleRequest($requestId), auth()->id()))]);
    }

    public function cancel($requestId)
    {
        return response()->json(['request' => self::requestData($this->profiles->cancel($this->accessibleRequest($requestId), auth()->id()))]);
    }

    /** What Grab shows, as the Grab Stores row and the Grab info window read it. */
    public static function profileData(?GrabStoreProfile $profile): ?array
    {
        if (! $profile) {
            return null;
        }

        return [
            'name' => $profile->name,
            'address' => $profile->address,
            'postal_code' => $profile->postal_code,
            'pickup_instructions' => $profile->pickup_instructions,
            'delivery_hours' => $profile->delivery_hours ?? [],
            'open_minutes_per_week' => $profile->open_minutes_per_week,
            'hours_closed' => $profile->hoursClosed(),
            'phone' => $profile->phone,
            'email' => $profile->email,
            'services' => $profile->services ?? [],
            'partner_merchant_id' => $profile->partner_merchant_id,
            'source' => $profile->source,
            'read_at' => $profile->read_at?->toIso8601String(),
            'updated_at' => $profile->updated_at?->toIso8601String(),
            'updated_by' => $profile->relationLoaded('updatedBy') ? $profile->updatedBy?->name : null,
        ];
    }

    public static function requestData(GrabStoreChangeRequest $request): array
    {
        return [
            'id' => $request->id,
            'status' => $request->status,
            'changes' => $request->changes,
            'request_text' => $request->request_text,
            'crm_number' => $request->crm_number,
            'notes' => $request->notes,
            'created_at' => $request->created_at?->toIso8601String(),
            'created_by' => $request->createdBy?->name,
            'sent_at' => $request->sent_at?->toIso8601String(),
            'sent_by' => $request->sentBy?->name,
            'closed_at' => $request->closed_at?->toIso8601String(),
            'closed_by' => $request->closedBy?->name,
        ];
    }

    private function accessibleRef($id): DeliveryPlatformRefNumber
    {
        $ref = DeliveryPlatformRefNumber::findOrFail($id);
        if (! GrabStoreVisibility::allows((int) $ref->operator_id)) {
            abort(403);
        }

        return $ref;
    }

    private function accessibleRequest($id): GrabStoreChangeRequest
    {
        $request = GrabStoreChangeRequest::findOrFail($id);
        $this->accessibleRef($request->delivery_platform_ref_number_id);

        return $request;
    }
}
