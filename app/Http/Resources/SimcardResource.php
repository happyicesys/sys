<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class SimcardResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array|\Illuminate\Contracts\Support\Arrayable|\JsonSerializable
     */
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'begin_date' => $this->begin_date,
            'code' => $this->code,
            'createdBy' => UserResource::make($this->whenLoaded('createdBy')),
            'created_by' => $this->created_by,
            'is_active' => $this->is_active,
            'msisdn' => $this->msisdn,
            'phone_number' => $this->phone_number,
            'telco' => TelcoResource::make($this->whenLoaded('telco')),
            'telco_id' => $this->telco_id,
            'termination_date' => $this->termination_date,
            'updatedBy' => UserResource::make($this->whenLoaded('updatedBy')),
            'updated_by' => $this->updated_by,
            // Status column — latest telco-API snapshot (simcards:sync-usage,
            // every 10 min). Act/Exp as date-only 'ymd' (Brian: the time adds
            // nothing there); expire urgency flags computed server-side so the
            // page never parses dates; synced-at as diffForHumans() which the
            // page shortens to "2s ago" (same pattern as CustomerIndex).
            // All null until the telco has a usage API.
            'usage_status' => $this->usage_status,
            'usage_active_at' => optional($this->usage_active_at)->format('ymd'),
            'usage_expire_at' => optional($this->usage_expire_at)->format('ymd'),
            'usage_expired' => (bool) $this->usage_expire_at?->isPast(),
            'usage_expiring_soon' => $this->usage_expire_at
                ? (! $this->usage_expire_at->isPast() && $this->usage_expire_at->lt(now()->addDays(3)))
                : false,
            'usage_used_mb' => $this->usage_used_mb,
            'usage_synced_at' => optional($this->usage_synced_at)->diffForHumans(),
            // SIM summary (2026-11-06): balance from the API, else the
            // package quota less used; the package the telco says it is on;
            // the last sync at which used MB went up.
            'usage_balance_mb' => $this->usage_balance_mb,
            'usage_package_name' => $this->usage_package_name,
            'usage_last_used_at' => optional($this->usage_last_used_at)->format('ymd h:i a'),
            'usage_last_used_ago' => optional($this->usage_last_used_at)->diffForHumans(),
            // SimcardSummary's figures for this row (set by the Index only).
            'summary' => $this->summary_metrics,
            // For the Index "Updated By" column — only meaningful once updated_by
            // is set (rows only ever created show '—' there).
            'updated_at' => optional($this->updated_at)->format('ymd h:i a'),
            // Site column — ONE entry per bound machine, in bound-machine order,
            // so the stack lines up with the Machine APK column even when a
            // machine sits at no Site (id null there, rendered '—').
            // ref_id is the displayed Site ID (customers.id +
            // Customer::RUNNING_NUMBER_INIT), the same value the Machine List
            // shows. Customer carries OperatorCustomerFilterScope, so a Site the
            // viewer may not see resolves to null and reads as '—', never a name.
            'sites' => $this->whenLoaded('vends', function () {
                return $this->vends->map(fn ($vend) => [
                    'vend_id' => $vend->id,
                    'id' => $vend->customer?->id,
                    'ref_id' => $vend->customer ? $vend->customer->id + \App\Models\Customer::RUNNING_NUMBER_INIT : null,
                    'name' => $vend->customer?->name,
                ])->values();
            }),
            // Machine APK + Signal Strength read plain vend attributes. The
            // customer relation is eager-loaded for 'sites' above only — strip it
            // here so every row does not ship the same Site twice.
            'vends' => $this->whenLoaded('vends', fn () => $this->vends->map->withoutRelations()),
            // The terminal holding this SIM, for the Card Terminal column.
            'card_terminal_id' => $this->whenLoaded('cardTerminalUnit', fn () => $this->cardTerminalUnit?->terminal_id),
            'vend_code' => $this->whenLoaded('vends', function () {
                return $this->vends->map->codeLabel()->implode(', ');
            }),

        ];
    }
}
