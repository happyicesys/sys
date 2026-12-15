<?php

namespace App\Http\Resources;

use App\Models\CashBack;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** One Cash Back code for the Machine Management → Cash Back list. @mixin CashBack */
class CashBackResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => CashBack::grouped((string) $this->code),
            'earned_at' => CashBack::shownAt($this->earned_at),
            // The orders behind the code (Brian, 2026-12-08), each a link to Sales Transactions on its own day.
            'order_id' => $this->order_id,
            'order_date' => CashBack::shownDate($this->earned_at),
            'redeemed_order_id' => $this->redeemed_order_id,
            'redeemed_date' => CashBack::shownDate($this->redeemed_at),
            'last_failed_order_id' => $this->last_failed_order_id,
            'restored_date' => CashBack::shownDate($this->restored_at),
            'vend' => $this->vend?->codeLabel(),
            // The Site's name under the machine ID (Brian, 2026-12-13); null when the list did not load it.
            'vend_site' => $this->vend?->relationLoaded('customer') ? $this->vend->customer?->name : null,
            'pay_rail' => $this->pay_rail,
            'source' => $this->source ?? 'touch',
            'paid_cents' => $this->paid_cents,
            'amount_cents' => $this->amount_cents,
            'balance_cents' => $this->balance_cents,
            // Level 2 (Brian, 2026-12-11): the smaller amount after level 1 ends; null = one level.
            'amount2_cents' => $this->amount2_cents,
            'balance2_cents' => $this->balance2_cents,
            'tier1_until' => CashBack::shownAt($this->tier1_until),
            'value_now_cents' => $this->valueAt(),
            // Which level is in force now (2 once level 1 has ended), so the page can put that amount in bold.
            'level_now' => $this->tier1_until !== null && ! $this->inLevel1() ? 2 : 1,
            'used_cents' => $this->used_cents,
            'forfeited_cents' => $this->forfeited_cents,
            'usable_from' => CashBack::shownAt($this->usable_from),
            'expires_at' => CashBack::shownAt($this->expires_at),
            'status' => $this->displayStatus(),
            'redeemed_at' => CashBack::shownAt($this->redeemed_at),
            'redeemed_vend' => $this->redeemedVend?->codeLabel(),
            'redeemed_vend_site' => $this->redeemedVend?->relationLoaded('customer') ? $this->redeemedVend->customer?->name : null,
            // How long after the sale that earned it the code was used (the Results dashboard's average, per code).
            'used_after_seconds' => $this->redeemed_at && $this->used_cents > 0 && $this->earned_at
                ? max(0, (int) $this->earned_at->diffInSeconds($this->redeemed_at, false)) : null,
            'restored_at' => CashBack::shownAt($this->restored_at),
            'void_reason' => $this->void_reason,
        ];
    }
}
