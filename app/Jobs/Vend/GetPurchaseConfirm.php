<?php

namespace App\Jobs\Vend;

use App\Jobs\PublishMqtt;
use App\Models\DeliveryPlatformOrder;
use App\Models\DispenseRecord;
use App\Models\PaymentGatewayLog;
use App\Models\VendTransaction;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class GetPurchaseConfirm implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $orderId;

    protected $vend;

    /**
     * Create a new job instance.
     *
     * @return void
     */
    public function __construct($orderId, $vend)
    {
        $this->orderId = $orderId;
        $this->vend = $vend;
    }

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle()
    {
        $paymentGatewayLog = PaymentGatewayLog::where('order_id', $this->orderId)->where('status', 2)->first();
        $deliveryPlatformOrder = DeliveryPlatformOrder::where('vend_transaction_order_id', $this->orderId)->first();
        $dispenseRecord = DispenseRecord::where('order_id', $this->orderId)->first();

        // Only the machine the order was sent to may confirm it: an order number alone, sent in another machine's
        // name, must not mark someone's payment as dispensed (audit 2026-12-24).
        $orderVendId = $dispenseRecord?->vend_id ?? $paymentGatewayLog?->vend_id;
        if ($orderVendId && $this->vend && (int) $orderVendId !== (int) $this->vend->id) {
            Log::warning('Order confirmation refused: it came from another machine', [
                'order_id' => $this->orderId, 'order_vend_id' => $orderVendId, 'from_vend_id' => $this->vend->id,
            ]);

            return;
        }

        if ($dispenseRecord) {
            $dispenseRecord->update([
                'is_vm_receive_dispense_signal' => true,
            ]);
        }

        if ($deliveryPlatformOrder) {
            $deliveryPlatformOrder->update([
                'status' => $deliveryPlatformOrder->status < DeliveryPlatformOrder::STATUS_DISPENSING ? DeliveryPlatformOrder::STATUS_DISPENSING : $deliveryPlatformOrder->status,
                'status_json' => array_merge_recursive($deliveryPlatformOrder->status_json, [
                    'status' => DeliveryPlatformOrder::STATUS_MAPPING[DeliveryPlatformOrder::STATUS_DISPENSING],
                    'datetime' => Carbon::now()->toDateTimeString(),
                ]),
                'is_verified' => true,
            ]);
        }

        if ($paymentGatewayLog) {
            // Log::info('PaymentGatewayLog: '.$paymentGatewayLog->id . ',OrderID: '.$this->orderId);
            $paymentGatewayLog->update([
                'is_dispensed' => true,
            ]);

            // Unified transactions: the machine acknowledged the paid order, so
            // the pre-created row counts as a sale even if the TRADE never arrives
            // ("acked + not found = sale"). Only PENDING rows exist when the
            // feature is on, so this is a no-op otherwise.
            //
            // Never override a row whose TRADE has ALREADY landed
            // (is_found_in_transaction = true): this ACK is sent by the APK when it
            // receives the order, before the motor runs, so the TRADE's verdict
            // out-ranks it — a late ACK must not flip a failed single-item vend
            // (left PENDING for the Omise refund) back to SETTLED.
            $preCreated = VendTransaction::withoutGlobalScopes()
                ->where('payment_gateway_log_id', $paymentGatewayLog->id)
                ->where('settlement_status', VendTransaction::SETTLEMENT_PENDING)
                ->where('is_found_in_transaction', false)
                ->first();

            if ($preCreated) {
                $preCreated->forceFill([
                    'settlement_status' => VendTransaction::SETTLEMENT_SETTLED,
                ])->save();

                if ($this->vend) {
                    SyncVendTransactionTotalsJson::dispatch($this->vend)->onQueue('default');
                }
            }
        }

        if ($paymentGatewayLog or $deliveryPlatformOrder) {
            $result = [
                'Type' => 'CONFIRM',
                'orderid' => $this->orderId,
                'code' => 1,
                'des' => null,
                'time' => Carbon::now()->timestamp,
            ];

            $fid = $this->orderId;
            $content = base64_encode(json_encode($result));
            $contentLength = strlen($content);
            $key = $this->vend && $this->vend->private_key ? $this->vend->private_key : '123456789110138A';
            $md5 = md5($fid.','.$contentLength.','.$content.$key);

            PublishMqtt::dispatch('CM'.$this->vend->code, $fid.','.$contentLength.','.$content.','.$md5)->onQueue('high');
            // $this->mqttService->publish('CM'.$this->vend->code, $fid.','.$contentLength.','.$content.','.$md5);
        }
        // else {
        //   PublishMqtt::dispatch('CM'.$this->vend->code, 'This order id not found or QR is expired')->onQueue('high');
        //   // $this->mqttService->publish('CM'.$this->vend->code, 'This order id not found or QR is expired');
        //   throw new \Exception('This order id not found or QR is expired', 404);
        // }
    }
}
