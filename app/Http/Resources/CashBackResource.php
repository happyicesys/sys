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
        $tz = (string) config('app.timezone');

        return [
            'id' => $this->id,
            'code' => CashBack::grouped((string) $this->code),
            'earned_at' => $this->earned_at->copy()->setTimezone($tz)->format('Y-m-d H:i'),
            'vend' => $this->vend?->codeLabel(),
            'pay_rail' => $this->pay_rail,
            'paid_cents' => $this->paid_cents,
            'amount_cents' => $this->amount_cents,
            'balance_cents' => $this->balance_cents,
            'used_cents' => $this->used_cents,
            'forfeited_cents' => $this->forfeited_cents,
            'usable_from' => $this->usable_from->copy()->setTimezone($tz)->format('H:i'),
            'expires_at' => $this->expires_at->copy()->setTimezone($tz)->format('Y-m-d'),
            'status' => $this->displayStatus(),
            'redeemed_at' => $this->redeemed_at?->copy()->setTimezone($tz)->format('Y-m-d H:i'),
            'redeemed_vend' => $this->redeemedVend?->codeLabel(),
            'restored_at' => $this->restored_at?->copy()->setTimezone($tz)->format('Y-m-d H:i'),
            'void_reason' => $this->void_reason,
        ];
    }
}
