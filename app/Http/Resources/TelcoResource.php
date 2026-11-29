<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class TelcoResource extends JsonResource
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
            'name' => $this->name,
            'desc' => $this->desc,
            'remarks' => $this->remarks,
            'usage_provider' => $this->usage_provider,
            'usage_endpoint' => $this->usage_endpoint,
            // Retired packages stay listed in filters; the pickers that ASSIGN
            // a package (Simcard/Form) drop them. Cast so the Vue side can
            // compare with === (the column is a tinyint over the wire).
            'is_active' => (bool) ($this->is_active ?? true),
            // One of Telco::COLORS, or null for the default badge tint.
            'color' => $this->color,
            // "Active / total" counts — only present on the Telco Index, which
            // is the one query that withCount()s them.
            'simcards_count' => isset($this->simcards_count) ? (int) $this->simcards_count : null,
            'simcards_on_machine_count' => isset($this->simcards_on_machine_count) ? (int) $this->simcards_on_machine_count : null,
            'simcards_activated_count' => isset($this->simcards_activated_count) ? (int) $this->simcards_activated_count : null,
            'simcards_spare_count' => isset($this->simcards_spare_count) ? (int) $this->simcards_spare_count : null,
            'simcards_connected_yesterday_count' => isset($this->simcards_connected_yesterday_count) ? (int) $this->simcards_connected_yesterday_count : null,
            'used_yesterday_mb' => isset($this->used_yesterday_mb) ? round((float) $this->used_yesterday_mb, 1) : null,
            'quota_mb' => $this->quota_mb,
        ];
    }
}
