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
            'vend' => $this->vend?->codeLabel(),
            'pay_rail' => $this->pay_rail,
            'paid_cents' => $this->paid_cents,
            'amount_cents' => $this->amount_cents,
            'balance_cents' => $this->balance_cents,
            'used_cents' => $this->used_cents,
            'forfeited_cents' => $this->forfeited_cents,
            'usable_from' => CashBack::shownAt($this->usable_from),
            'expires_at' => CashBack::shownAt($this->expires_at),
            'status' => $this->displayStatus(),
            'redeemed_at' => CashBack::shownAt($this->redeemed_at),
            'redeemed_vend' => $this->redeemedVend?->codeLabel(),
            'restored_at' => CashBack::shownAt($this->restored_at),
            'void_reason' => $this->void_reason,
        ];
    }
}
