<?php

namespace App\Http\Resources;

use App\Services\CardSettlement\CardSettlementRefundReconciler;
use App\Support\FreezerTestSale;
use Carbon\Carbon;
use Illuminate\Http\Resources\Json\JsonResource;

class VendTransactionResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array|\Illuminate\Contracts\Support\Arrayable|\JsonSerializable
     */
    public function toArray($request)
    {
        // Payment vs dispense are two facts and the row's is_payment_received is
        // the dispense verdict under a payment name — App\Support\SaleStatus
        // deduces both from SaleFacts. Needs settlement_status,
        // is_found_in_transaction, is_refunded, auto_refund_source,
        // is_retained_credit_settlement, card_settlement_synced_at and the
        // payment_method_gateway_id alias selected (VendController::transactionIndex
        // does all of it); a multiple's verdict is on its item rows.
        $sale = \App\Support\SaleFacts::fromRow($this->resource);

        return [
            'id' => $this->id,
            'payment_status' => \App\Support\SaleStatus::payment($sale),
            'payment_note' => \App\Support\SaleStatus::paymentNote($sale),
            'dispense_status' => \App\Support\SaleStatus::dispense($sale),
            'amount' => $this->amount / 100,
            // A smart-freezer sale paid on a T05 whose camera AI has not audited the door session
            // yet: `amount` is still the cart the customer agreed to, not a settled sale, and the
            // row is held out of every sales and qty figure until the verdict decides the charge
            // (App\Services\Freezer\FreezerSaleAudit). The grid shows the cell as pending and
            // keeps the cart amount in its tooltip.
            'audit_pending' => ! empty($this->audit_pending_at),
            // A Smart Freezer Testing Mode sale (TRADE TEST, App\Support\FreezerTestSale): $0.20 a unit, no stock moved.
            'is_test_sale' => FreezerTestSale::frameIsTest($this->vend_transaction_json ?? null),
            'audit_pending_at' => $this->formatUserDateTime($this->audit_pending_at ?? null),
            // Set once the camera AI has decided this sale, and only when its verdict CHANGED it
            // from the cart the customer agreed to: the grid labels the amount so a corrected
            // figure is never read as the machine's own. meta_json.audit, written by
            // App\Services\Freezer\FreezerSaleAudit.
            'audit' => $this->auditLabel(),
            'avg_seven_days_amount' => isset($this->avg_seven_days_amount) ? $this->avg_seven_days_amount : null,
            // Display name: legacy board codes mapped (NYX ⇒ Nayax). The raw
            // code stays in the DB; refund classification reads that.
            'cashless_mfg' => \App\Models\VendTransaction::cashlessMfgLabel($this->cashless_mfg),
            'customer' => CustomerResource::make($this->whenLoaded('customer')),
            'customer_code' => isset($this->customer_code) ? $this->customer_code : null,
            'customer_id' => isset($this->customer_id) ? $this->customer_id : null,
            'customer_name' => isset($this->customer_name) ? $this->customer_name : null,
            'interface_type' => isset($this->interface_type) ? $this->interface_type : null,
            'is_multiple' => $this->is_multiple,
            'is_payment_received' => $this->is_payment_received,
            'is_refunded' => isset($this->is_refunded) && $this->is_refunded ? true : false,
            // WHY the system auto-refunded (App\Support\AutoRefundSource), for the
            // "Auto-refunded?" badge tooltip. null when not auto-refunded / unknown.
            'auto_refund_source' => $this->auto_refund_source ?? null,
            'auto_refund_source_label' => \App\Support\AutoRefundSource::label($this->auto_refund_source ?? null),
            // Gateway refunds only: 'server' (mark1 decided and called it) or
            // 'user' (a person did it, here or at the gateway). Null on the
            // card-terminal sources, which badge the report's evidence instead.
            'auto_refund_trigger' => \App\Support\AutoRefundSource::trigger($this->auto_refund_source ?? null),
            // Refund badge: 'auto' | 'manual' | null, plus the ticket reference
            // (RF-xxxxxx) when there is one. Populated per-page in transactionIndex.
            'refund_type' => $this->refund_type ?? null,
            'refund_reference' => $this->refund_reference ?? null,
            // Refund request link + live status (any-status ticket) for the
            // "Refund Request" column. Populated per-page in transactionIndex.
            'refund_request_id' => $this->refund_request_id ?? null,
            'refund_request_reference' => $this->refund_request_reference ?? null,
            'refund_request_status' => $this->refund_request_status ?? null,
            'refund_request_is_dropped' => (bool) ($this->refund_request_is_dropped ?? false),
            // True when the refund-request badge has been moved onto the
            // per-item rows (targeted SKU in a multiple purchase); the header
            // column suppresses its own badge in that case.
            'refund_request_on_items' => (bool) ($this->refund_request_on_items ?? false),
            'is_found_in_transaction' => (bool) ($this->is_found_in_transaction ?? true),
            'settlement_status' => $this->settlement_status ?? null,
            // "Settle Sync" column: the rail's own confirmation of the money —
            // the acquirer report for a card terminal, the gateway's approve
            // callback for QR. The cell compares these with ===, so the ints are
            // cast here (a driver-supplied "2" would read as "not approved"), and
            // a consumer that does not select the aliases gets nulls, which
            // renders the cell blank instead of guessing a rail. Selected by
            // VendController::transactionIndex.
            'card_settlement_synced_at' => $this->formatUserDateTime($this->card_settlement_synced_at ?? null),
            // The card terminal that was on this machine on the day of the sale,
            // and whether it makes a failed vend good by itself
            // (card_terminal_units.is_will_auto_refund; null = unknown).
            // Populated per-page in VendController::transactionIndex.
            'card_terminal_unit_id' => $this->card_terminal_unit_id ?? null,
            'card_terminal_batch' => $this->card_terminal_batch ?? null,
            'card_terminal_will_auto_refund' => $this->card_terminal_will_auto_refund ?? null,
            // Supplier of that terminal (Nets / Nets-Auresys / Nayax…). The
            // machine's own cashless_mfg says only "Nets" for the whole family.
            'card_terminal_company' => $this->card_terminal_company ?? null,
            // The settlement report's own verdict on this sale, persisted once
            // the day is final (reversed / captured / not_captured / uncovered /
            // unbound; null until then).
            'card_settlement_state' => $this->card_settlement_state ?? null,
            // "NA in NETS": both NETS files that could carry this failed single
            // vend are synced and neither has a line for it — no money was taken,
            // so the reconciler also ticks it as auto-refunded (source
            // settlement_report_not_captured). Deduced here, once, from the rule
            // the reconciler itself uses; the badge states the report fact and
            // the tick states the consequence.
            'na_in_nets' => ($this->card_settlement_state ?? null) === CardSettlementRefundReconciler::STATE_NOT_CAPTURED
                && CardSettlementRefundReconciler::isVoidableShape(
                    (bool) ($this->is_multiple ?? false),
                    (bool) ($this->is_found_in_transaction ?? false),
                    $this->vend_channel_error_code ?? null
                ),
            // "Settlement Date" column: the banking day the acquirer pays this
            // sale out (T+1 / T+2 from the matched report line's own transaction
            // date, weekends and SG public holidays skipped) and the gateway it
            // comes through. All three are null unless a settlement report line
            // claims this sale AND its card type has a mapped schedule — a rail
            // mark1 has not been told the terms for (Midtrans, any non-SG
            // gateway) leaves the cell blank rather than borrowing NETS's.
            // Populated per-page in VendController::transactionIndex.
            //
            // Deliberately NOT formatUserDateTime(): this is a bank's calendar
            // day in Singapore, not an instant to be shown in the viewer's zone.
            // Re-projecting it into another timezone would move the date.
            'ai_recognition' => $this->ai_recognition ?? null,
            // Our own camera-5 recording(s) of the sale's door session (FreezerClipLinks).
            'door_clips' => $this->door_clips ?? null,
            // Happy Hour slot that priced this single sale (HappyHourSales::badges); null on a
            // multiple purchase, whose promo lines carry it on their item rows.
            'happy_hour' => $this->happy_hour ?? null,
            // Next-visit voucher bought or used on this sale (PrepaidVoucherSales): {role, id, …} or null.
            'prepaid_voucher' => is_array($this->meta_json) ? ($this->meta_json['prepaid_voucher'] ?? null)
                : (json_decode((string) $this->meta_json, true)['prepaid_voucher'] ?? null),
            // Cash Back code spent on this order (CashBackSales::spend): {id, used, lost, outcome} or null.
            'cash_back_spent' => (is_array($this->meta_json) ? $this->meta_json : (json_decode((string) $this->meta_json, true) ?: []))['cash_back']['spent'] ?? null,
            // Brian 2026-12-12: the code this order earned (void when nothing dropped, less when a basket dropped in part).
            'cash_back_earned' => (is_array($this->meta_json) ? $this->meta_json : (json_decode((string) $this->meta_json, true) ?: []))['cash_back']['earned'] ?? null,
            // What the machine runs NOW, for the label under Site (MachineCampaignLabels).
            'machine_campaigns' => $this->machine_campaigns ?? null,
            'settlement_payout_date' => $this->settlement_payout_date ?? null,
            'settlement_gateway' => $this->settlement_gateway ?? null,
            'settlement_payout_note' => $this->settlement_payout_note ?? null,
            'payment_method_gateway_id' => isset($this->payment_method_gateway_id) ? (int) $this->payment_method_gateway_id : null,
            'payment_method_code' => isset($this->payment_method_code) ? (int) $this->payment_method_code : null,
            'payment_gateway_log_status' => isset($this->payment_gateway_log_status) ? (int) $this->payment_gateway_log_status : null,
            'payment_gateway_approved_at' => $this->formatUserDateTime($this->payment_gateway_approved_at ?? null),
            'itemsJson' => $this->items_json,
            'labelJson' => (function () {
                $computed = is_string($this->label_json) ? json_decode($this->label_json, true) : ($this->label_json ?? []);
                $raw = is_string($this->raw_label_json) ? json_decode($this->raw_label_json, true) : ($this->raw_label_json ?? []);

                $merged = collect($computed ?? []);
                if ($raw && is_array($raw)) {
                    foreach ($raw as $r) {
                        if (is_string($r)) {
                            $merged->push($r);
                        }
                    }
                }

                return $merged;
            })(),
            'metaJson' => $this->meta_json,
            'order_id' => $this->order_id,
            'operator_code' => isset($this->operator_code) ? $this->operator_code : null,
            'paymentMethod' => PaymentMethodResource::make($this->whenLoaded('paymentMethod')),
            'payment_method_name' => isset($this->payment_method_name) ? $this->payment_method_name : null,
            'person_id' => isset($this->person_id) ? $this->person_id : null,
            'product' => ProductResource::make($this->whenLoaded('product')),
            'product_id' => isset($this->product_id) ? $this->product_id : null,
            'product_code' => isset($this->product_code) ? $this->product_code : null,
            'product_name' => isset($this->product_name) ? $this->product_name : null,
            'transaction_datetime' => $this->transaction_datetime ? Carbon::parse($this->transaction_datetime)->setTimezone($this->getUserTimezone())->format('ymd h:ia') : null,
            // 'grossProfit' => $this->when($this->relationLoaded('product'), function(){
            //     number_format($this->getGrossProfit()/ 100, 2, '.', ',');
            // }),
            // 'unitCost' => $this->when($this->relationLoaded('unitCost'), function(){
            //     number_format($this->getUnitCost()/ 100, 2, '.', ',');
            // }),
            'vend' => VendResource::make($this->whenLoaded('vend')),
            'vendChannel' => VendChannelResource::make($this->whenLoaded('vendChannel')),
            'vend_channel_code' => $this->vend_channel_code,
            'vend_channel_error_code' => isset($this->vend_channel_error_code) ? $this->vend_channel_error_code : null,
            'vend_channel_error_desc' => isset($this->vend_channel_error_desc) ? $this->vend_channel_error_desc : null,
            'vend_code' => isset($this->vend_code) ? $this->vend_code : null,
            'vend_name' => isset($this->vend_name) ? $this->vend_name : null,
            'vend_prefix_name' => isset($this->vend_prefix_name) ? $this->vend_prefix_name : null,
            'vendChannelError' => VendChannelErrorResource::make($this->whenLoaded('vendChannelError')),
            'vendTransactionJson' => $this->vend_transaction_json,
            'vendTransactionItems' => VendTransactionItemResource::collection($this->whenLoaded('vendTransactionItems')),
            'virtual_customer_prefix' => isset($this->virtual_customer_prefix) ? $this->virtual_customer_prefix : null,
            'virtual_customer_code' => isset($this->virtual_customer_code) ? $this->virtual_customer_code : null,
        ];
    }

    /** A stored timestamp in the viewer's timezone, or null. Same shape as transaction_datetime. */
    private function formatUserDateTime($value): ?string
    {
        return $value ? Carbon::parse($value)->setTimezone($this->getUserTimezone())->format('ymd h:ia') : null;
    }

    /**
     * The "AI" label for a sale the camera audit moved: what was charged against what the cart
     * said, and how many units each. Null for every other row — including an audited sale the AI
     * agreed with, which needs no label.
     *
     * @return array<string, mixed>|null
     */
    private function auditLabel(): ?array
    {
        $audit = ((array) ($this->meta_json ?? []))['audit'] ?? null;
        if (! is_array($audit)) {
            return null;
        }

        // A person's correction of a QR or NETS sale has no charge of its own: the amount stands.
        $cart = (int) ($audit['cart_cents'] ?? $this->amount);
        $charged = (int) ($audit['charged_cents'] ?? $this->amount);
        $paid = (array) ($audit['basket_paid'] ?? []);
        $billed = (array) ($audit['basket_charged'] ?? []);
        if ($cart === $charged && $paid === $billed) {
            return null; // the AI agreed with the cart
        }

        return [
            'cart' => $cart / 100,
            'charged' => $charged / 100,
            'units_paid' => $paid === [] ? null : (int) array_sum($paid),
            'units_charged' => $billed === [] ? null : (int) array_sum($billed),
            'reason' => $audit['reason'] ?? null,
        ];
    }
}
