<?php

namespace App\Services;

use App\Jobs\HandleFailedVendTransaction;
use App\Jobs\SendDataToDcvend;
use App\Jobs\Vend\DecrementVendDailyStat;
use App\Jobs\Vend\SyncVendChannelErrorLog;
use App\Jobs\Vend\SyncVendTransactionTotalsJson;
use App\Models\CardTerminalBinding;
use App\Models\DeliveryPlatformOrder;
use App\Models\DeliveryPlatforms\Grab;
use App\Models\PaymentGatewayLog;
use App\Models\PaymentGateways\Midtrans;
use App\Models\PaymentGateways\Omise;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Vend;
use App\Models\VendChannel;
use App\Models\VendChannelError;
use App\Models\VendTransaction;
use App\Models\VendTransactionItem;
use App\Services\CardSettlement\CardSettlementMatcher;
use App\Services\Sales\LateTradeTracker;
use App\Services\Sales\PreCreatedSaleFactory;
use App\Support\DispenseVerdict;
use App\Support\Sales\BasketHeaderCost;
use App\Support\Sales\ChannelChargedPrice;
use App\Support\TradeTimestampResolver;
use Carbon\Carbon;
use DB;

class VendTransactionService
{
    /**
     * A cashless approval landing under this many ms after the APK armed the
     * request cannot be a fresh card tap (26–31s measured end-to-end) — it is
     * the VMC serving credit retained from an earlier failed vend. Mirrors the
     * SUSPECT_RETAINED_CREDIT threshold in mark1-apk ThreadForBrd; keep the
     * two in step.
     */
    public const CARD_APPROVAL_SUSPECT_MS = 5000;

    protected $voucherService;

    protected $paymentMethods;

    protected $vendChannelErrors;

    protected $vendChannels;

    protected $productMappingItems;

    /** @var array<string, int>|null ChannelChargedPrice::serverPrices for the vend being ingested; read on first need. */
    protected ?array $serverPrices = null;

    public function __construct()
    {
        $this->voucherService = new VoucherService;
    }

    private ?LateTradeTracker $lateTradeTracker = null;

    private function lateTradeTracker(): LateTradeTracker
    {
        return $this->lateTradeTracker ??= app(LateTradeTracker::class);
    }

    private ?\App\Services\Freezer\FreezerStockLedger $freezerStockLedger = null;

    private function freezerStockLedger(): \App\Services\Freezer\FreezerStockLedger
    {
        return $this->freezerStockLedger ??= app(\App\Services\Freezer\FreezerStockLedger::class);
    }

    private ?\App\Services\Freezer\FreezerSaleAudit $freezerSaleAudit = null;

    private function freezerSaleAudit(): \App\Services\Freezer\FreezerSaleAudit
    {
        return $this->freezerSaleAudit ??= app(\App\Services\Freezer\FreezerSaleAudit::class);
    }

    public function create(Vend $vend, $input, $isCurrentTime = true)
    {
        $vend->loadMissing([
            'operator', // frame TIME is read in the operator's timezone (TradeTimestampResolver)
            'customer.locationType',
            'customer.operator',
            'vendContract',
            'vendModel',
            'vendPrefix',
            'productMapping.productMappingItems.product.unitCosts',
        ]);

        $this->paymentMethods = PaymentMethod::all()->keyBy('code');
        $this->vendChannelErrors = VendChannelError::all()->keyBy('code');
        $this->vendChannels = $vend->vendChannels->keyBy('code');
        $this->serverPrices = null;
        if ($vend->productMapping) {
            $this->productMappingItems = $vend->productMapping->productMappingItems->keyBy('channel_code');
        }

        $processedInput = $this->processMapping($vend, $this->processInput($vend, $input));

        // Set true when this TRADE updates a gateway row that was pre-created at
        // paid-time (unified transactions), as opposed to a fresh insert. Drives
        // the post-transaction branching below.
        $wasPreCreatedUpdate = false;

        // No catch around the ingest transaction: a QueryException that is not a
        // duplicate key must reach CreateVendTransaction::handle, which retries it
        // and lets Horizon record it in failed_jobs. Swallowing it here (until
        // 2026-09-16) turned every transient DB failure into a silently lost sale
        // — the device had already been acked and had deleted its outbox entry.
        $vendTransaction = $this->withIngestSession(function () use ($processedInput, $vend, $isCurrentTime, &$wasPreCreatedUpdate) {
            // 🔥 Store the result of the transaction
            return DB::transaction(function () use ($processedInput, $vend, $isCurrentTime, &$wasPreCreatedUpdate) {
                $rawOrderId = (string) $processedInput['orderID'];
                if ($processedInput['interfaceType'] == '50') {
                    $processedInput['orderID'] = Carbon::now()->format('y').(Carbon::now()->format('m'))[0].$rawOrderId;
                }

                // Look up an existing row for this order id with a row lock: the
                // raw id, this month's and last month's TXN_SRC-50 prefix (a TRADE
                // replayed across a month-digit boundary must still find the row
                // its gateway pre-created), plus the legacy double-prefixed form.
                $orderIdCandidates = array_values(array_unique(array_merge(
                    VendTransaction::orderIdCandidates($rawOrderId, Carbon::now()),
                    VendTransaction::orderIdCandidates($processedInput['orderID'], Carbon::now()),
                )));
                $existingVendTransaction = VendTransaction::query()
                    ->whereIn('order_id', $orderIdCandidates)
                    ->where('vend_id', $vend->id)
                    ->lockForUpdate()
                    ->first();

                // A card TRADE carries no acquirer reference, so a sale the NETS
                // report created before the machine reported (Part 2 orphan) is
                // found by the matcher's own rule in reverse: same machine, same
                // cents, inside the window. Adopting it overwrites the synthetic
                // order id with the machine's.
                if (! $existingVendTransaction
                    && ($processedInput['paymentClassification'] ?? null) === 'card'
                    && (int) $processedInput['amount'] > 0) {
                    $existingVendTransaction = $this->findSettlementOrphan($vend, $processedInput, $isCurrentTime);
                    if ($existingVendTransaction) {
                        $existingVendTransaction->order_id = $processedInput['orderID'];
                    }
                }

                // Unified transactions: this row was pre-created by a payment rail
                // (gateway paid-time row, or a NETS-report orphan) and is still
                // waiting for its TRADE. The machine's TRADE now fills it with
                // ground truth instead of creating a second row.
                if ($existingVendTransaction && $existingVendTransaction->isAwaitingTrade()) {
                    $this->applyTradeToPreCreatedRow($existingVendTransaction, $vend, $processedInput, $isCurrentTime);
                    // A TRADE landing on a past day → that day's rollups are rebuilt tonight.
                    $this->lateTradeTracker()->noteLanded($existingVendTransaction);

                    if ($existingVendTransaction->amount > 0) {
                        $this->updateVendPaymentTimestamps(
                            $vend,
                            $existingVendTransaction->transaction_datetime instanceof Carbon
                                ? $existingVendTransaction->transaction_datetime->copy()
                                : Carbon::parse($existingVendTransaction->transaction_datetime),
                            $processedInput['paymentClassification'] ?? null,
                            $processedInput['interfaceType'] ?? null
                        );
                    }

                    if ($processedInput['vouchers']) {
                        foreach ($processedInput['vouchers'] as $voucher) {
                            $this->voucherService->updateUsedVoucher($voucher['code']);
                        }
                    }

                    $wasPreCreatedUpdate = true;
                    // Smart Freezer stock out — here and on the fresh path only, never on a replay.
                    $this->freezerStockLedger()->sale($vend, $existingVendTransaction);
                    // No audit hold on this path. A row a payment rail pre-created belongs to
                    // that rail's settlement logic — and PENDING here is its signal to hand the
                    // sale to the refund/void path a few lines below, which a held freezer sale
                    // must never trigger. A T05 card sale pre-creates nothing, so it does not
                    // reach this branch; if one ever adopted a settlement orphan, it simply
                    // counts as it does today.

                    return $existingVendTransaction;
                }

                if ($existingVendTransaction) {
                    return null; // Exit and return null if duplicate exists
                }

                $shortVersionCreatedBefore = VendTransaction::query()
                    ->where('order_id', substr($processedInput['orderID'], 2))
                    ->where('vend_id', $vend->id)
                    ->lockForUpdate()
                    ->first();

                if ($shortVersionCreatedBefore) {
                    $shortVersionCreatedBefore->delete();
                }

                // ✅ Create and return vend transaction

                $transaction = $this->createVendTransaction($vend, $processedInput, $isCurrentTime);

                if ($transaction) {
                    // A sale booked on a past day dirties that day's rollups.
                    $this->lateTradeTracker()->noteLanded($transaction);
                    $this->freezerStockLedger()->sale($vend, $transaction);
                    // A T05 freezer sale is provisional until its camera AI audits the session.
                    $this->freezerSaleAudit()->record($vend, $transaction);
                }

                if ($transaction && $transaction->amount > 0) {
                    $this->updateVendPaymentTimestamps(
                        $vend,
                        $transaction->transaction_datetime instanceof Carbon
                        ? $transaction->transaction_datetime->copy()
                        : Carbon::parse($transaction->transaction_datetime),
                        $processedInput['paymentClassification'] ?? null,
                        $processedInput['interfaceType'] ?? null
                    );
                }

                if ($processedInput['vouchers']) {
                    foreach ($processedInput['vouchers'] as $voucher) {
                        $this->voucherService->updateUsedVoucher($voucher['code']);
                    }
                }

                return $transaction;
            }, 3); // Retry up to 3 times
        });

        if (! $vendTransaction) {
            return; // Prevent further execution if duplicate order ID
        }

        // A smart freezer's TRADE lands at door close: look for the session's order video on Zijia's
        // storage now, instead of waiting ~6 min for their push. Off unless the machine is listed; never throws.
        \App\Services\SmartFreezer\Zijia\EarlyOrderVideo::afterTrade($vend, $vendTransaction);

        // Delivery-platform + PG-log linking only apply to the fresh-create
        // path. A pre-created gateway row was already linked at paid-time, and
        // its nofound_txn counter was never incremented (the row existed), so
        // there is nothing to decrement here.
        //
        // The sale is committed at this point. A failure in this linking is
        // logged and isolated: re-throwing would fail the job, whose retry
        // short-circuits on the recorded order and never reaches here again.
        if (! $wasPreCreatedUpdate) {
            try {
                $this->linkFreshSale($vendTransaction, $processedInput);
            } catch (\Throwable $e) {
                \Log::error('Vend transaction committed but post-commit linking failed', [
                    'vend_transaction_id' => $vendTransaction->id,
                    'vend_code' => $vend->code,
                    'order_id' => $vendTransaction->order_id,
                    'exception' => get_class($e),
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // ── Unified-transactions settle path ────────────────────────────────
        // The TRADE filled a pre-created gateway row. Items were already
        // rebuilt + the row settled inside the transaction. Fire the
        // once-at-settle dispatches here, then stop (the fresh-create
        // post-processing below must NOT run — it would re-create items).
        if ($wasPreCreatedUpdate) {
            // Items were rebuilt inside the ingest transaction, so the sale is whole here. The frame
            // goes along: a vending TRADE names its Happy Hour lines in `HH`.
            app(\App\Services\HappyHour\HappyHourSales::class)->tag($vend, $vendTransaction, is_array($input) ? $input : null);
            // A next-visit voucher bought or spent (the frame's `PV`, app 329+). Never throws.
            app(\App\Services\PrepaidVoucher\PrepaidVoucherSales::class)->fromTrade($vend, $vendTransaction, is_array($input) ? $input : null);
            // Cash Back earned or spent (the frame's `CB` / `CBR`, CASH_BACK_PLAN_2026-12-08.md). Never throws.
            app(\App\Services\CashBack\CashBackSales::class)->fromTrade($vend, $vendTransaction, is_array($input) ? $input : null);

            SyncVendTransactionTotalsJson::dispatch($vend)->onQueue('default');

            // Hand to the refund/void path ONLY when the row ended up PENDING:
            // either nothing dispensed AND no dispense ACK, or a single-item
            // TRADE that reports a real dispense failure (resolvePreCreatedSettlement).
            // Already-REFUNDED rows and multi-item / successful TRADEs are
            // settled there, so this never refunds a confirmed sale or
            // double-handles an already-refunded row. For Omise this refunds
            // (RefundOmiseJob marks is_refunded + REFUNDED on success); for
            // non-Omise it is a no-op and the row stays PENDING (money held,
            // manual review).
            if ((int) $vendTransaction->settlement_status === VendTransaction::SETTLEMENT_PENDING) {
                HandleFailedVendTransaction::dispatch($vendTransaction)->onQueue('default');
            }

            // Channel-error logs from the machine result (mirror fresh-create).
            if (count($processedInput['children']) > 1) {
                foreach ($processedInput['children'] as $child) {
                    if (! empty($child['vendChannelErrorID'])) {
                        SyncVendChannelErrorLog::dispatch($vend, $child['vendChannelCode'], $child['errorCode'], $vendTransaction->id)->onQueue('default');
                    }
                }
            } else {
                if (! empty($processedInput['vendChannelErrorID'])) {
                    SyncVendChannelErrorLog::dispatch($vend, $processedInput['vendChannelCode'], $processedInput['errorCode'], $vendTransaction->id)->onQueue('default');
                }
            }

            // Operator transaction_upload callback — fire once, at settle.
            if ($vend->operator) {
                $callback = $vend->operator->operatorCallbacks()->where('code', 'transaction_upload')->first();
                if ($callback) {
                    $resource = new \App\Http\Resources\Callback\TransactionCallbackResource($vendTransaction);
                    $payload = $resource->resolve();
                    \App\Jobs\SendOperatorCallback::dispatch($callback->url, $payload)->onQueue('default');
                }
            }

            return;
        }

        // ✅ Use $vendTransaction safely outside the transaction
        if (! $processedInput['isSuccessful']) {
            HandleFailedVendTransaction::dispatch($vendTransaction)->onQueue('default');
            // No auto-refund is inferred here any more. A failed card vend is
            // marked refunded ONLY when the acquirer's settlement report carries
            // a reversal line for it (CardSettlementRefundReconciler, 2026-09-08).
        }

        // Retained-credit settlement (2026-08-29): a card approval served in
        // under CARD_APPROVAL_SUSPECT_MS came from credit banked by an earlier
        // failed paid vend — no card was presented, no terminal settlement will
        // match. Runs for successful AND failed settlement vends (a successful
        // one consumes the credit; a failed one re-banks it and becomes the
        // next link in the chain). Card TRADEs never take the pre-created
        // gateway branch above, so this fresh-create hook covers every frame
        // that can carry the key.
        $this->recordRetainedCreditSettlement($vendTransaction, $processedInput);

        SyncVendTransactionTotalsJson::dispatch($vend)->onQueue('default');

        if ($vendTransaction) {
            // dd(sizeof($processedInput['children']), $processedInput['children']);
            if (count($processedInput['children']) > 1) {
                foreach ($processedInput['children'] as $child) {
                    $this->createVendTransactionItem($vendTransaction, $child);
                    if (! empty($child['vendChannelErrorID'])) {
                        SyncVendChannelErrorLog::dispatch($vend, $child['vendChannelCode'], $child['errorCode'], $vendTransaction->id)->onQueue('default');
                    }
                }
                BasketHeaderCost::sync($vendTransaction);
            } else {
                if (! empty($processedInput['vendChannelErrorID'])) {
                    SyncVendChannelErrorLog::dispatch($vend, $processedInput['vendChannelCode'], $processedInput['errorCode'], $vendTransaction->id)->onQueue('default');
                }
            }

            // Which Happy Hour slot priced this sale (needs the items above): a freezer by price, a
            // vending touchscreen sale by the frame's `HH` list.
            app(\App\Services\HappyHour\HappyHourSales::class)->tag($vend, $vendTransaction, is_array($input) ? $input : null);
            // A next-visit voucher bought or spent (the frame's `PV`, app 329+). Never throws.
            app(\App\Services\PrepaidVoucher\PrepaidVoucherSales::class)->fromTrade($vend, $vendTransaction, is_array($input) ? $input : null);
            // Cash Back earned or spent (the frame's `CB` / `CBR`, CASH_BACK_PLAN_2026-12-08.md). Never throws.
            app(\App\Services\CashBack\CashBackSales::class)->fromTrade($vend, $vendTransaction, is_array($input) ? $input : null);
        }

        if ($processedInput['dcvendUserID']) {
            SendDataToDcvend::dispatch($vendTransaction->id, $processedInput['dcvendUserID'])->onQueue('default');
        }

        // Send Callback
        if ($vendTransaction && $vend->operator) {
            $callback = $vend->operator->operatorCallbacks()->where('code', 'transaction_upload')->first();
            if ($callback) {
                // Use Resource for customizable payload
                $resource = new \App\Http\Resources\Callback\TransactionCallbackResource($vendTransaction);
                // Resolve resource to array
                $payload = $resource->resolve();

                \App\Jobs\SendOperatorCallback::dispatch($callback->url, $payload)->onQueue('default');
            }
        }
    }

    /**
     * Session tuning for the ingest transaction, scoped to this call.
     *
     * Both settings are SESSION variables on the queue worker's persistent
     * connection, so they are captured first and restored in `finally` —
     * before 2026-09-16 the 5 s lock wait leaked onto every later job on the
     * same Horizon worker (rollup rebuilds, settlement sync). The isolation
     * level is set at session scope on purpose: `SET TRANSACTION ISOLATION
     * LEVEL` applies to the next transaction only, and DB::transaction(…, 3)
     * begins a new one per deadlock retry, so attempts 2–3 used to run
     * REPEATABLE READ. Only at level 0: inside an outer transaction (the test
     * suite's RefreshDatabase wrapper) MySQL refuses to change the isolation
     * level, and the lock timeout is the outer owner's call.
     */
    private function withIngestSession(callable $ingest)
    {
        if (DB::transactionLevel() !== 0) {
            return $ingest();
        }

        $previous = DB::selectOne('SELECT @@session.innodb_lock_wait_timeout AS lock_wait, @@session.transaction_isolation AS isolation');
        $previousLockWait = max((int) $previous->lock_wait, 1);
        $previousIsolation = in_array($previous->isolation, self::ISOLATION_LEVELS, true) ? $previous->isolation : 'REPEATABLE-READ';

        DB::statement('SET SESSION innodb_lock_wait_timeout = 5'); // Prevent long waits
        DB::statement("SET SESSION transaction_isolation = 'READ-COMMITTED'");

        try {
            return $ingest();
        } finally {
            DB::statement('SET SESSION innodb_lock_wait_timeout = '.$previousLockWait);
            DB::statement("SET SESSION transaction_isolation = '".$previousIsolation."'");
        }
    }

    private const ISOLATION_LEVELS = ['READ-UNCOMMITTED', 'READ-COMMITTED', 'REPEATABLE-READ', 'SERIALIZABLE'];

    /**
     * Post-commit linking for a freshly inserted sale: the delivery-platform
     * order and the payment-gateway log that carry the same order id.
     */
    private function linkFreshSale(VendTransaction $vendTransaction, array $processedInput): void
    {
        // store vend transaction id if found delivery platform order
        if ($deliveryPlatformOrder = DeliveryPlatformOrder::where('vend_transaction_order_id', $processedInput['orderID'])->first()) {
            $deliveryPlatformOrder->update([
                'vend_transaction_id' => $vendTransaction->id,
                'status' => $deliveryPlatformOrder->status < DeliveryPlatformOrder::STATUS_DISPENSED ? DeliveryPlatformOrder::STATUS_DISPENSED : $deliveryPlatformOrder->status,
                'status_json' => array_merge_recursive((array) $deliveryPlatformOrder->status_json, [
                    'status' => DeliveryPlatformOrder::STATUS_MAPPING[DeliveryPlatformOrder::STATUS_DISPENSED],
                    'datetime' => Carbon::now()->toDateTimeString(),
                ]),
                'dispensed_at' => Carbon::now(),
            ]);
        }

        if ($paymentGatewayLog = PaymentGatewayLog::where('order_id', $vendTransaction->order_id)->first()) {
            $vendTransaction->update([
                'payment_gateway_log_id' => $paymentGatewayLog->id,
            ]);

            // "Found in Transactions?" just flipped false → true for this
            // PG log. If the LogNofoundTxnIfStillMissing job already ran
            // (i.e. >5 minutes have passed since approved_at), the +1 is
            // already on vend_daily_stats and we need a matching -1 so the
            // counter reflects only currently-unresolved anomalies.
            // Under 5 minutes? The delayed log job hasn't fired yet — when
            // it does, it'll re-check this PG log, see the txn linked,
            // and no-op. Either way the counter ends up correct.
            $approvedAt = $paymentGatewayLog->approved_at;
            if ($approvedAt && $approvedAt->lt(Carbon::now()->subMinutes(5)) && $paymentGatewayLog->vend_id) {
                DecrementVendDailyStat::dispatch(
                    (int) $paymentGatewayLog->vend_id,
                    'nofound_txn',
                    $approvedAt->copy()->toDateString()
                )->onQueue('low');
            }
        }
    }

    private function createVendTransaction($vend, $input, $isCurrentTime)
    {
        $customer = $vend->customer;
        $vendPrefix = $vend->vendPrefix;

        // Snapshot cashless manufacturer at the moment of the transaction so
        // historical reports stay accurate even after the vend's card
        // terminal is swapped. Only relevant for credit-card payments
        // (payment_method_id = 2); everything else stays null.
        //
        // Source: vends.card_terminal_id -> card_terminals.name (user-defined,
        // managed via the Card Terminal entity). Replaces the previous
        // unreliable read from acb_vmc_pa_json->CSHL_MFG (VM telemetry).
        $cashlessMfg = null;
        if ((int) $input['paymentMethodID'] === 2) {
            $cardTerminal = $vend->relationLoaded('cardTerminal')
                ? $vend->cardTerminal
                : $vend->cardTerminal()->first();

            $rawMfg = $cardTerminal->name ?? null;
            if (is_string($rawMfg)) {
                $rawMfg = trim($rawMfg);
            }
            $cashlessMfg = $rawMfg !== '' ? $rawMfg : null;
        }

        // Live frames: trust the frame's own TIME inside the 30-day window
        // (a replayed sale keeps its true day), otherwise book at arrival and
        // stamp the rejection. Backdated syncs pass their own explicit time.
        // The board stamps TIME from its own clock in the operator's local zone.
        $resolved = $isCurrentTime
            ? TradeTimestampResolver::fromFrame($input['time'] ?? null, $vend->operator?->timezone ?? $customer?->operator?->timezone)
            : null;
        $meta = [];
        if ($stamp = $resolved?->metaStamp()) {
            $meta['frame_time'] = $stamp;
        }
        $transactionAt = $resolved ? $resolved->at : Carbon::parse($input['time']);

        // Sibling snapshot to cashless_mfg: the acquirer TID on this machine
        // at the sale's moment. Bindings are time-ranged and terminals get
        // moved, so the row keeps the terminal it was actually sold through
        // after any later rebind. Card-terminal sales only — every other rail
        // has no terminal — and null when no binding covers that day.
        $terminalId = ($input['paymentClassification'] ?? null) === 'card'
            ? CardTerminalBinding::terminalIdAt($vend->id, $transactionAt)
            : null;

        $vendTransaction = VendTransaction::create([
            'transaction_datetime' => $transactionAt,
            // Our clock at ingest — the second matching anchor for the NETS
            // report (CardSettlementMatcher::receivedAnchor). Only a live
            // frame has one; a backdated entry is not a receipt.
            'received_at' => $isCurrentTime ? Carbon::now() : null,
            'amount' => $input['amount'],
            'cashless_mfg' => $cashlessMfg,
            'terminal_id' => $terminalId,
            'is_zero_amount' => $input['amount'] == 0,
            'order_id' => $input['orderID'],
            'interface_type' => $input['interfaceType'],
            'is_multiple' => $input['isMultiple'],
            'is_payment_received' => $input['isPaymentReceived'],
            'items_json' => $input['children'],
            'payment_method_id' => $input['paymentMethodID'],
            'qty' => $input['qty'],
            'success_qty' => $input['success_qty'],
            'dispensed_qty' => $input['dispensed_qty'],
            // Freeze the Product Drop Sensor state at the moment of the TRADE so
            // a later machine toggle never rewrites this record (Refund Index).
            'product_drop_sensor' => $vend->productDropSensorEnabled(),
            'vend_id' => $vend->id,
            'vend_channel_code' => $input['vendChannelCode'],
            'vend_contract_id' => $vend->vendContract?->id ?? null,
            'vend_channel_id' => $input['vendChannelID'],
            'vend_channel_error_id' => $input['vendChannelErrorID'],
            'vend_model_id' => $vend->vendModel?->id ?? null,
            'vend_prefix_id' => $vendPrefix?->id ?? null,
            'vend_transaction_json' => $input['originalJson'],
            'product_id' => $input['productID'],
            // Freeze the planogram in force at TRADE time — vends.product_mapping_id
            // is rewritten on every changeover, so without this the historical
            // product/price attribution is unrecoverable after a re-map.
            'product_mapping_id' => $input['productMappingID'] ?? null,
            'product_mapping_item_id' => $input['productMappingItemID'] ?? null,
            'customer_id' => $customer?->id ?? null,
            'location_type_id' => $customer?->locationType?->id ?? null,
            'operator_id' => $customer?->operator?->id ?? $vend->operator_id ?? 1,
            'unit_cost_id' => $input['unitCostID'],
            'gst_vat_rate' => $input['gstVatRate'],
            'revenue' => $revenue = $input['amount'] / (1.00 + ($input['gstVatRate'] / 100)),
            'unit_cost' => $unitCostValue = $input['unitCostValue'] ?? 0,
            'gross_profit' => $grossProfit = $revenue - $unitCostValue,
            'gross_profit_margin' => $revenue ? (($grossProfit * 100) / $revenue) : 0,
            'label_json' => isset($input['label']) ? $input['label'] : null,
            // $meta carries frame_time.rejected when the frame's TIME was not believed.
            'meta_json' => array_merge($meta, [
                'apk_ver' => isset($vend->apk_ver_json['apkver']) ? $vend->apk_ver_json['apkver'] : null,
                'firmware_ver' => isset($vend->firmware_ver) ? dechex($vend->firmware_ver) : null,
                'vend_code' => $vend->code,
                'customer_code' => $customer ? ($customer->id + 20000) : null,
                'customer_name' => $customer?->name ?? null,
                // 'vend_prefix_id' => $vendPrefix?->id ?? null,
                'vend_prefix_name' => $vendPrefix?->name ?? null,
                'vouchers' => $input['vouchers'],
                'hid_card_id' => $input['hid_card_id'] ?? null,
            ]),
        ]);

        return $vendTransaction;
    }

    /**
     * Fill a gateway row that was pre-created at paid-time with the machine's
     * TRADE ground truth. The amount stays the gateway-charged amount (money
     * actually collected); only the dispense outcome comes from the machine.
     * transaction_datetime is intentionally NOT moved (stays the paid time).
     *
     * Settlement is decided by resolvePreCreatedSettlement() — see there.
     */
    private function applyTradeToPreCreatedRow(VendTransaction $transaction, $vend, $input, bool $isCurrentTime = true): void
    {
        $gstVatRate = $input['gstVatRate'];
        // The row's operator was frozen when the money came in; the machine may have moved since.
        if (self::usesSellingOperatorGst($input['isMultiple'], $input['productID']) && $transaction->operator) {
            $gstVatRate = (float) $transaction->operator->gst_vat_rate;
        }
        $amount = $transaction->amount; // keep the gateway-charged amount
        $unitCostValue = $input['unitCostValue'] ?? 0;
        $revenue = $amount / (1.00 + ($gstVatRate / 100));
        $grossProfit = $revenue - $unitCostValue;

        // Only a gateway we can refund by API may leave a failed single-item
        // vend PENDING for the refund path — for Fiuu/Midtrans instances
        // HandleFailedVendTransaction is a no-op, and a permanently-PENDING row
        // is dropped from sales AND never refunded, which is worse than the old
        // settled-but-unrefunded state. Non-refundable gateways keep the old
        // rule. PaymentGateway::supportsApiRefund() is the shared definition —
        // HandleFailedVendTransaction gates its dispatch on the same call.
        $gatewayRefundable = (bool) $transaction->paymentGatewayLog?->operatorPaymentGateway?->paymentGateway?->supportsApiRefund();

        $settlementStatus = self::resolvePreCreatedSettlement(
            (int) $transaction->settlement_status,
            (bool) ($transaction->paymentGatewayLog?->is_dispensed),
            $input,
            $gatewayRefundable
        );

        $transaction->forceFill([
            'interface_type' => $input['interfaceType'],
            'is_multiple' => $input['isMultiple'],
            'is_payment_received' => $input['isPaymentReceived'],
            'items_json' => $input['children'],
            'payment_method_id' => $input['paymentMethodID'] ?? $transaction->payment_method_id,
            // A NETS orphan already names its terminal from the report line
            // (the acquirer's own word, kept); a gateway row has none. Only a
            // card TRADE landing on a still-blank row resolves it from the
            // binding in force at the row's moment.
            'terminal_id' => $transaction->terminal_id
                ?? (($input['paymentClassification'] ?? null) === 'card'
                    ? CardTerminalBinding::terminalIdAt($vend->id, Carbon::parse($transaction->transaction_datetime))
                    : null),
            'qty' => $input['qty'],
            'success_qty' => $input['success_qty'],
            'dispensed_qty' => $input['dispensed_qty'],
            // The TRADE is the transaction moment for a gateway row — freeze the
            // Product Drop Sensor state now (was null from the paid-time pre-create).
            'product_drop_sensor' => $vend->productDropSensorEnabled(),
            'vend_channel_code' => $input['vendChannelCode'],
            'vend_channel_id' => $input['vendChannelID'],
            'vend_channel_error_id' => $input['vendChannelErrorID'],
            'vend_transaction_json' => $input['originalJson'],
            'product_id' => $input['productID'],
            // The TRADE is the authoritative moment, so its planogram snapshot
            // wins — but never downgrade a value the paid-time pre-create already
            // captured to null (e.g. a TRADE whose channel no longer resolves).
            'product_mapping_id' => $input['productMappingID'] ?? $transaction->product_mapping_id,
            'product_mapping_item_id' => $input['productMappingItemID'] ?? $transaction->product_mapping_item_id,
            'unit_cost_id' => $input['unitCostID'],
            'unit_cost' => $unitCostValue,
            'gst_vat_rate' => $gstVatRate,
            'revenue' => $revenue,
            'gross_profit' => $grossProfit,
            'gross_profit_margin' => $revenue ? (($grossProfit * 100) / $revenue) : 0,
            'label_json' => $input['label'] ?? $transaction->label_json,
            // A row the nightly marker stamped 99 keeps its marked_at and gains
            // cleared_at, in this same write (no second UPDATE).
            'meta_json' => LateTradeTracker::withClearStamp($transaction->meta_json, Carbon::now()),
            'is_found_in_transaction' => true,
            // The TRADE has now been received — a pre-created row had no receipt.
            'received_at' => $isCurrentTime ? Carbon::now() : $transaction->received_at,
            // Resolved above — never demotes a confirmed dispense or resurrects a
            // refunded row.
            'settlement_status' => $settlementStatus,
        ])->save();

        // Rebuild multi-purchase items from the machine's children (delete +
        // recreate keeps it simple and correct vs. fuzzy per-channel matching).
        if (! empty($input['isMultiple']) && count($input['children']) > 0) {
            $transaction->vendTransactionItems()->delete();
            foreach ($input['children'] as $child) {
                $this->createVendTransactionItem($transaction, $child);
            }
            BasketHeaderCost::sync($transaction);
        }
    }

    /**
     * The NETS-report orphan this card TRADE belongs to, if any: same machine,
     * same cents, still awaiting a TRADE, dated inside the matcher's window
     * around EITHER anchor of the frame — its own TIME (the board's clock,
     * minutes off on some machines) or the moment we received it (our clock,
     * which agrees with the NETS terminal; wrong only for a burst-flushed
     * outbox). Same two anchors as CardSettlementMatcher, same window, the
     * orphan closest to the expected lag wins. Row-locked — the APK replays
     * its file line by line, so two frames for one sale can arrive seconds
     * apart; the second then finds the row already carrying its ORDRID and
     * short-circuits as a duplicate. Indexed on (vend_id, transaction_datetime).
     */
    private function findSettlementOrphan(Vend $vend, array $input, bool $isCurrentTime): ?VendTransaction
    {
        $frameAt = $isCurrentTime
            ? TradeTimestampResolver::fromFrame($input['time'] ?? null, $vend->operator?->timezone)->at
            : Carbon::parse($input['time']);
        $receivedAt = $isCurrentTime ? Carbon::now() : null;
        $early = (int) config('card_settlement.match_early_slack_seconds');
        $late = (int) config('card_settlement.match_late_slack_seconds');
        $lag = CardSettlementMatcher::EXPECTED_LAG_SECONDS;

        // The line's time T fits an anchor A when (A − T) ∈ [−early, +late],
        // i.e. T ∈ [A − late, A + early].
        $anchors = array_values(array_filter([$frameAt, $receivedAt]));
        $ranges = array_map(fn (Carbon $a) => [$a->copy()->subSeconds($late), $a->copy()->addSeconds($early)], $anchors);

        $query = VendTransaction::query()
            ->withoutGlobalScopes()
            ->where('vend_id', $vend->id)
            ->where(function ($q) use ($ranges) {
                foreach ($ranges as $r) {
                    $q->orWhereBetween('transaction_datetime', $r);
                }
            })
            ->whereNotNull('card_settlement_row_id')
            ->where('is_found_in_transaction', false)
            ->where('amount', (int) $input['amount']);

        // Closest to the expected lag on its best-fitting anchor.
        $distance = implode(', ', array_fill(0, count($anchors), 'ABS(TIMESTAMPDIFF(SECOND, transaction_datetime, ?) - '.$lag.')'));
        $query->orderByRaw(count($anchors) > 1 ? "LEAST($distance)" : $distance, array_map(fn (Carbon $a) => $a->toDateTimeString(), $anchors));

        return $query->lockForUpdate()->first();
    }

    /**
     * Settlement state for a gateway row pre-created at paid-time, now that the
     * machine's TRADE has arrived. Pure (no DB) so it is unit-tested directly.
     *
     *   - already REFUNDED → stays REFUNDED (a late TRADE never revives a
     *     refunded row, e.g. after the 10-min no-dispense auto-refund).
     *   - single-item TRADE reporting a REAL dispense failure (no successful
     *     drop, a DispenseVerdict machine fault) → PENDING, **even if** the dispense ACK
     *     (GetPurchaseConfirm / payment_gateway_logs.is_dispensed) already
     *     settled the row. The ACK is sent by the APK when it RECEIVES the paid
     *     order — before the motor runs — so it is not proof of a drop and must
     *     not out-rank the machine's own verdict. The caller hands PENDING rows
     *     to HandleFailedVendTransaction → Omise refund → REFUNDED. This is the
     *     pre-2026-05-26 behaviour (every Omise single-purchase dispense error
     *     was auto-refunded) restored; see REFUND_INTEGRITY_AUDIT_2026-08-23.md.
     *     Only single-item purchases: a multi-item partial dispense is a sale.
     *   - otherwise: dispensed per TRADE, OR already SETTLED, OR ACKed → SETTLED.
     *   - else nothing dispensed and never confirmed → PENDING (refund/void path).
     *
     * @param  int  $current  current vend_transactions.settlement_status
     * @param  bool  $gatewayAcked  payment_gateway_logs.is_dispensed
     * @param  array  $input  processed TRADE (processMapping output)
     * @param  bool  $gatewayRefundable  the charge can be refunded by API (Omise).
     *                                   When false, a failed single-item vend is
     *                                   NOT demoted to PENDING — the refund path
     *                                   is a no-op there, and a forever-PENDING
     *                                   row would vanish from sales without ever
     *                                   being refunded (Fiuu/Midtrans instances).
     */
    public static function resolvePreCreatedSettlement(int $current, bool $gatewayAcked, array $input, bool $gatewayRefundable = true): int
    {
        if ($current === VendTransaction::SETTLEMENT_REFUNDED) {
            return VendTransaction::SETTLEMENT_REFUNDED;
        }

        if ($gatewayRefundable && self::isSingleItemDispenseFailure($input)) {
            return VendTransaction::SETTLEMENT_PENDING;
        }

        if (self::tradeDispensedAnything($input)
            || $current === VendTransaction::SETTLEMENT_SETTLED
            || $gatewayAcked) {
            return VendTransaction::SETTLEMENT_SETTLED;
        }

        return VendTransaction::SETTLEMENT_PENDING;
    }

    /**
     * A single-item TRADE whose machine verdict is "nothing successfully
     * dispensed": success_qty = 0 and a machine fault per DispenseVerdict
     * (a numeric code outside {0, 6, 99}). Codes 7/9 (sensor error) land here even though the motor ran
     * (dispensed_qty = 1) — ops treat them as a failed vend, the card terminals
     * reverse on them, and Omise used to auto-refund them. A non-numeric or
     * missing code is NOT a failure (never refund on a guess). Multi-item
     * purchases are never a "single-item failure".
     */
    public static function isSingleItemDispenseFailure(array $input): bool
    {
        if (! empty($input['isMultiple'])) {
            return false;
        }
        if ((int) ($input['success_qty'] ?? 0) > 0) {
            return false;
        }

        // Fault = present code outside {0, 6, 99} (DispenseVerdict). 99 is
        // server-only and VendChannelError::forFrameCode() refuses it at ingest.
        return DispenseVerdict::isMachineFault($input['errorCode'] ?? null);
    }

    /**
     * The TRADE's CSHL_ARMED_MS (ms between the APK arming the cashless request
     * and the VMC's approval, stamped by big-board v303+ on Android-built card
     * frames), or null when absent or malformed — absence means a pre-v303
     * build, a VMC-keypad frame, or a card trade whose arm time was never
     * stamped, and every caller must treat those identically.
     */
    private static function cardApprovalArmedMs(array $input): ?int
    {
        $armedMs = $input['originalJson']['CSHL_ARMED_MS'] ?? null;

        return is_numeric($armedMs) && (int) $armedMs >= 0 ? (int) $armedMs : null;
    }

    /**
     * Hand a suspect card trade to the settlement recorder. Best-effort and
     * isolated: recording must never break TRADE ingestion.
     */
    private function recordRetainedCreditSettlement(VendTransaction $vendTransaction, array $input): void
    {
        if (($input['paymentClassification'] ?? null) !== 'card') {
            return;
        }
        $armedMs = self::cardApprovalArmedMs($input);
        if ($armedMs === null || $armedMs >= self::CARD_APPROVAL_SUSPECT_MS) {
            return;
        }

        try {
            app(\App\Services\Refund\RetainedCreditSettlementRecorder::class)->record($vendTransaction);
        } catch (\Throwable $e) {
            \Log::error('Retained-credit settlement recording failed', [
                'vend_transaction_id' => $vendTransaction->id,
                'order_id' => $vendTransaction->order_id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Did the machine dispense anything for this TRADE? Covers single (qty 1)
     * and multi (summed). Used to decide sale vs. void for a settling row.
     */
    private static function tradeDispensedAnything(array $input): bool
    {
        return (int) ($input['dispensed_qty'] ?? 0) > 0
            || (int) ($input['success_qty'] ?? 0) > 0;
    }

    private function updateVendPaymentTimestamps(Vend $vend, Carbon $transactionTime, ?string $paymentClassification, $interfaceType = null): void
    {
        $attributes = [];

        if ($this->shouldUpdateVendTimestamp($vend->last_vend_transaction_at, $transactionTime)) {
            $attributes['last_vend_transaction_at'] = $transactionTime;
        }

        switch ($paymentClassification) {
            case 'cash':
                if ($this->shouldUpdateVendTimestamp($vend->last_cash_vend_transaction_at, $transactionTime)) {
                    $attributes['last_cash_vend_transaction_at'] = $transactionTime;
                }
                break;
            case 'card':
                if ($this->shouldUpdateVendTimestamp($vend->last_card_vend_transaction_at, $transactionTime)) {
                    $attributes['last_card_vend_transaction_at'] = $transactionTime;
                }
                break;
            case 'cashless':
                if ($this->shouldUpdateVendTimestamp($vend->last_cashless_vend_transaction_at, $transactionTime)) {
                    $attributes['last_cashless_vend_transaction_at'] = $transactionTime;
                }
                break;
        }

        if ($interfaceType == 1) {
            $attributes['is_txn_src'] = true;
            if ($this->shouldUpdateVendTimestamp($vend->last_txn_src_at, $transactionTime)) {
                $attributes['last_txn_src_at'] = $transactionTime;
            }
        }

        if (! empty($attributes)) {
            $vend->forceFill($attributes)->save();
        }
    }

    private function shouldUpdateVendTimestamp($currentValue, Carbon $candidate): bool
    {
        if (is_null($currentValue)) {
            return true;
        }

        $current = $currentValue instanceof Carbon ? $currentValue : Carbon::parse($currentValue);

        return $candidate->greaterThan($current);
    }

    private function createVendTransactionItem($vendTransaction, $input)
    {
        VendTransactionItem::create([
            'is_refunded' => false,
            'product_id' => $input['productID'],
            // Per-channel planogram row; this is where multi-purchase attribution
            // lives, since the parent carries no single mapping item.
            'product_mapping_item_id' => $input['productMappingItemID'] ?? null,
            'unit_cost_id' => $input['unitCostID'],
            'unit_cost' => $input['unitCostValue'] ?? 0,
            'unit_price_amount' => $input['unit_price_amount'] ?? 0,
            'vend_channel_id' => $input['vendChannelID'],
            'vend_channel_code' => $input['vendChannelCode'],
            'vend_channel_error_code' => $input['errorCode'],
            'vend_channel_error_id' => $input['vendChannelErrorID'],
            'vend_transaction_id' => $vendTransaction->id,
        ]);
    }

    private function createVendChannel($vendID, $channelCode)
    {
        // The caller's lookup ($this->vendChannels) is the FILTERED
        // vendChannels() relation (is_active AND capacity > 0), so a miss here
        // does not mean the row is absent — an inactive or zero-capacity
        // channel is invisible to it. firstOrCreate against the unfiltered
        // table reuses such a row instead of inserting a duplicate, which the
        // unique (vend_id, code) index would reject anyway.
        //
        // Knock-on: the returned row may now be a REAL channel carrying real
        // state rather than the blank one create() used to make, so
        // determineUnitPriceAmount's last-resort fallback can read that row's
        // amount / amount2. Reachable only when the TRADE carried no unit_price_amount AND no positive amount — in which
        // case the deactivated channel's own price is a better answer than the
        // null the blank row produced. Covered by
        // VendChannelDuplicateGuardTest::test_trade_channel_creation_reuses_an_inactive_row.
        return VendChannel::firstOrCreate([
            'vend_id' => $vendID,
            'code' => (int) $channelCode,
        ]);
    }

    /**
     * What a line sold for. A line that failed to dispense keeps its price too (Brian, 2026-10-21): the
     * customer paid for the whole basket — every basket total checked on prod includes the failed line —
     * and a multiple purchase is never partly auto-refunded, so a claim is paid on request from this
     * figure (RefundItemPrice). Revenue and sold-qty aggregates leave failed lines out by their error
     * code (DispenseVerdict::sqlSale), never by a 0 price.
     */
    private function determineUnitPriceAmount($vend, ?VendChannel $vendChannel, $vendChannelCode, array $input): ?int
    {
        if (array_key_exists('unit_price_amount', $input) && ! is_null($input['unit_price_amount'])) {
            return (int) $input['unit_price_amount'];
        }

        // The machine's own reported amount wins whenever it is present and
        // positive, whether or not it matches either channel price — the two
        // branches this used to have both returned $amount.
        if (isset($input['amount']) && is_numeric($input['amount'])) {
            $amount = (int) round($input['amount']);
            if ($amount > 0) {
                return $amount;
            }
        }

        // No price of its own (a basket line: the TRADE carries one Price for the basket). A machine that follows
        // the Site's pricing charged the server price it was served, not its board price (ChannelChargedPrice).
        if ($vend instanceof Vend && (int) $vendChannelCode !== 0) {
            $this->serverPrices ??= ChannelChargedPrice::serverPrices($vend);
            $served = $this->serverPrices[(string) (int) $vendChannelCode] ?? null;
            if ($served !== null) {
                return $served;
            }
        }

        if ($vendChannel) {
            if (! is_null($vendChannel->amount) && $vendChannel->amount > 0) {
                return (int) $vendChannel->amount;
            }

            if (! is_null($vendChannel->amount2) && $vendChannel->amount2 > 0) {
                return (int) $vendChannel->amount2;
            }
        }

        return null;
    }

    private function extractChildAmountCents(array $trans): ?int
    {
        foreach (['Price', 'price', 'Amount', 'amount'] as $key) {
            if (! array_key_exists($key, $trans)) {
                continue;
            }

            $normalized = $this->normalizeAmountToCents($trans[$key]);
            if (! is_null($normalized)) {
                return $normalized;
            }
        }

        return null;
    }

    private function normalizeAmountToCents($value): ?int
    {
        if (is_null($value)) {
            return null;
        }

        if (is_string($value)) {
            $value = trim($value);
            if ($value === '') {
                return null;
            }
        }

        if (! is_numeric($value)) {
            return null;
        }

        $stringValue = (string) $value;
        $numericValue = (float) $value;

        if (str_contains($stringValue, '.') || abs($numericValue - (int) $numericValue) > 0) {
            return (int) round($numericValue * 100);
        }

        return (int) $numericValue;
    }

    /**
     * A basket has no single product, so its GST rate is the selling operator's (the operator stored on
     * the sale), as is that of a single sale whose product is unknown. A rate of 0 there books the GST
     * as revenue and gross profit. A single sale with a product takes its product's operator's rate.
     */
    private static function usesSellingOperatorGst($isMultiple, $productId): bool
    {
        return (bool) $isMultiple || ! $productId;
    }

    private function processMapping($vend, $input)
    {
        $gstVatRate = 0;
        $isPaymentReceived = false;
        $isSuccessful = false;
        $paymentMethod = (isset($input['paymentMethodCode']) && $this->paymentMethods) ? $this->paymentMethods->get($input['paymentMethodCode']) : null;
        $paymentClassification = null;

        if ($paymentMethod) {
            $paymentCode = (int) $paymentMethod->code;

            if ($paymentCode === 0) {
                $paymentClassification = 'cash';
            } elseif ($paymentCode === 1) {
                $paymentClassification = 'card';
            } elseif (! is_null($paymentMethod->payment_gateway_id)) {
                $paymentClassification = 'cashless';
            }
        }
        $product = null;
        $unitCostValue = 0;
        $unitCostId = null;
        $errorCode = $input['errorCode'] ?? 0;
        $vendChannelCode = $input['vendChannelCode'] ?? 0;

        $vendChannel = (isset($input['vendChannelCode']) && $this->vendChannels) ? $this->vendChannels->get($vendChannelCode) : null;
        // Frame code → error row. Server-reserved codes (99) are refused here.
        $vendChannelError = isset($input['errorCode'])
            ? VendChannelError::forFrameCode($errorCode, $this->vendChannelErrors ?: null, $vend->code ?? null)
            : null;

        // A clean drop (DispenseVerdict dispensed codes 0/6) reads as paid + successful.
        // NULL cannot reach here ($errorCode defaults to 0); a non-numeric code is a fault.
        if (DispenseVerdict::isDispensed($errorCode)) {
            $isPaymentReceived = true;
            $isSuccessful = true;
        }

        // handle those QR payment and grab mart, treat as payment received by default
        if ($paymentMethod) {
            if (isset(Midtrans::PAYMENT_METHOD_MAPPING[$paymentMethod->code]) or isset(Omise::PAYMENT_METHOD_MAPPING[$paymentMethod->code]) or $paymentMethod->code == Grab::PAYMENT_METHOD_GRABMART) {
                $isPaymentReceived = true;
            }
        }

        // Resolve the planogram item → product, then unit cost + gst rate.
        //
        // Smart freezers report no channel telemetry (the door never uploads
        // vend_channels; inventory qty is validated by the transaction + AI as a
        // separate logical layer). So for a smart mapping we resolve the product
        // straight from product_mapping_items by channel_code and NEVER create a
        // vend_channels row. Vending machines keep their existing vend_channel-
        // keyed path, untouched.
        $isSmart = $vend->productMapping && $vend->productMapping->is_smart;

        $productMappingItem = null;
        if ($isSmart) {
            $productMappingItem = ($this->productMappingItems && $vendChannelCode !== 0)
                ? $this->productMappingItems->get($vendChannelCode)
                : null;
        } elseif ($vendChannel && $this->productMappingItems) {
            $productMappingItem = $this->productMappingItems->get($vendChannel->code);
        }

        if ($productMappingItem) {
            $product = $productMappingItem->product;
            // For a blind parent, its current cost IS the derived blended cost
            // (one per product), so the normal resolution path covers both.
            $unitCost = $product->unitCosts->where('is_current', true)->first();
            if ($unitCost) {
                $unitCostId = $unitCost->id;
                $unitCostValue = $unitCost->cost * 100;
            }
            $gstVatRate = $product->operator ? $product->operator->gst_vat_rate : 0;
        }

        if (self::usesSellingOperatorGst($input['isMultiple'] ?? false, $product?->id)) {
            $gstVatRate = PreCreatedSaleFactory::operatorGstRate($vend);
        }

        // handle not found vend channel (vending only — smart freezers never
        // create vend_channels rows)
        if (! $isSmart and ! $vendChannel and $vendChannelCode != 0) {
            $vendChannel = $this->createVendChannel($vend->id, $vendChannelCode);
        }

        $unitPriceAmount = $this->determineUnitPriceAmount($vend, $vendChannel, $vendChannelCode, $input);

        return [
            'amount' => isset($input['amount']) ? $input['amount'] : 0,
            'children' => isset($input['children']) ? $input['children'] : [],
            'dcvendUserID' => isset($input['dcvendUserID']) ? $input['dcvendUserID'] : null,
            'dcvendDiscountAmount' => isset($input['dcvendDiscountAmount']) ? $input['dcvendDiscountAmount'] : null,
            'errorCode' => $errorCode,
            'gstVatRate' => $gstVatRate,
            'interfaceType' => isset($input['interfaceType']) ? $input['interfaceType'] : null,
            'isMultiple' => isset($input['isMultiple']) ? $input['isMultiple'] : false,
            'isPaymentReceived' => $isPaymentReceived,
            'isSuccessful' => $isSuccessful,
            'label' => isset($input['label']) ? $input['label'] : null,
            'orderID' => isset($input['orderID']) ? $input['orderID'] : null,
            'originalJson' => isset($input['originalJson']) ? $input['originalJson'] : null,
            // 'paymentGatewayLogID' => isset($paymentGatewayLog) ? $paymentGatewayLog->id : null,
            'paymentMethodCode' => isset($input['paymentMethodCode']) ? $input['paymentMethodCode'] : null,
            'paymentMethodID' => $paymentMethod ? $paymentMethod->id : null,
            'paymentClassification' => $paymentClassification,
            'planItemID' => isset($input['planItemID']) ? $input['planItemID'] : null,
            'productID' => $product ? $product->id : null,
            // Planogram snapshot. productMappingID comes from the vend (not the
            // resolved item) so it is captured even when the channel is unmapped
            // or the code is 0 — "which planogram was live" is knowable in every
            // case. productMappingItemID pins the exact channel_code -> product
            // -> selling_price row and is null when nothing resolved.
            'productMappingID' => $vend->product_mapping_id ?: null,
            'productMappingItemID' => $productMappingItem?->id,
            'qty' => isset($input['qty']) ? $input['qty'] : 1,
            'success_qty' => isset($input['success_qty']) ? $input['success_qty'] : 0,
            'dispensed_qty' => isset($input['dispensed_qty']) ? $input['dispensed_qty'] : 0,
            'time' => isset($input['time']) ? $input['time'] : null,
            'unitCostID' => $unitCostId,
            'unitCostValue' => $unitCostValue,
            'unit_price_amount' => $unitPriceAmount,
            'vendChannelCode' => $vendChannelCode,
            'vendChannelError' => $vendChannelError,
            'vendChannelErrorID' => $vendChannelError ? $vendChannelError->id : null,
            'vendChannelID' => $vendChannel ? $vendChannel->id : 0,
            'vouchers' => isset($input['vouchers']) ? $input['vouchers'] : null,
            'hid_card_id' => isset($input['hid_card_id']) ? $input['hid_card_id'] : null,
        ];
    }

    private function processInput($vend, $input)
    {
        $data = [];

        $data['originalJson'] = $input;
        // Header Price is dollars on a transf_info frame ("4.6") and cents
        // otherwise ("350"). Round before the int cast: 4.6 * 100 is
        // 459.999… in binary, and (int) truncates it to 459 — the orphan
        // lookup then asked for cents the row never had.
        $data['amount'] = isset($input['Price'])
            ? (isset($input['transf_info']) ? (int) round((float) $input['Price'] * 100) : (int) $input['Price'])
            : 0;
        $data['dcvendUserID'] = isset($input['dcvend_user_id']) ? $input['dcvend_user_id'] : null;
        $data['dcvendDiscountAmount'] = isset($input['dcvend_discount_amount']) ? $input['dcvend_discount_amount'] : null;
        // Process labels: Legacy 'label' + New 'campaign_label_pivot'
        $labels = [];

        // 1. Handle legacy 'label' (could be string, JSON string, or array)
        if (isset($input['label'])) {
            $raw = $input['label'];
            if (is_array($raw)) {
                $labels = array_merge($labels, $raw);
            } elseif (is_string($raw)) {
                // Try decoding if it's a JSON string
                $decoded = json_decode($raw, true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                    $labels = array_merge($labels, $decoded);
                } else {
                    // Otherwise treat as a single label string
                    $labels[] = $raw;
                }
            }
        }

        // 2. Handle 'campaign_label_pivot' -> resolve to "slug(id)"
        if (isset($input['campaign_label_pivot']) && is_array($input['campaign_label_pivot']) && ! empty($input['campaign_label_pivot'])) {
            $pivotIds = $input['campaign_label_pivot'];

            // Proposed Change: Look up Campaigns directly
            // The 'campaign_label_pivot' now contains Campaign IDs, not campaign_tag IDs.
            $campaigns = \App\Models\Campaign::whereIn('id', $pivotIds)->get();

            foreach ($campaigns as $campaign) {
                if ($campaign->slug) {
                    $labels[] = $campaign->slug.'('.$campaign->id.')';
                }
            }
        }

        // Deduplicate and assign
        $labels = array_values(array_unique($labels));
        $data['label'] = ! empty($labels) ? $labels : null;
        // Trimmed: a claw board (IDN 18004, since 2026-09-03) pads ORDRID with a
        // leading space. MySQL compares leading spaces, so the padded id missed
        // the row its gateway pre-created and booked every QR sale twice.
        $data['orderID'] = isset($input['ORDRID']) ? trim((string) $input['ORDRID']) : null;
        $data['paymentMethodCode'] = isset($input['PAY_TYPE']) ? $input['PAY_TYPE'] : null;
        $data['planItemID'] = isset($input['plan_item_id']) ? $input['plan_item_id'] : null;
        // No substitute for a missing TIME: TradeTimestampResolver books it at
        // arrival and stamps meta_json.frame_time.reason = missing. A server
        // "now" here was parsed downstream as the operator's zone.
        $data['time'] = $input['TIME'] ?? null;
        $data['errorCode'] = isset($input['SErr']) ? $input['SErr'] : (isset($input['errorCode']) ? $input['errorCode'] : 0);
        $data['vendChannelCode'] = isset($input['SId']) ? $input['SId'] : 0;
        $data['interfaceType'] = isset($input['TXN_SRC']) ? $input['TXN_SRC'] : null;
        $data['isMultiple'] = false;
        $data['children'] = [];
        $data['qty'] = 1;
        $data['vouchers'] = isset($input['vouchers']) ? $input['vouchers'] : null;
        $data['hid_card_id'] = isset($input['hid_card_id']) ? $input['hid_card_id'] : null;

        // TRADE-level sets: the machine's own verdict (success_qty) and "motor ran" (dispensed_qty).
        $successErrorCodes = DispenseVerdict::DISPENSED_CODES;
        $dispensedErrorCodes = DispenseVerdict::DROPPED_CODES;
        $normalizedErrorCode = DispenseVerdict::code($data['errorCode']);

        $data['success_qty'] = in_array($normalizedErrorCode, $successErrorCodes, true) ? 1 : 0;
        $data['dispensed_qty'] = in_array($normalizedErrorCode, $dispensedErrorCodes, true) ? 1 : 0;

        if (isset($input['transf_info']) and count($input['transf_info']) == 1) {
            $data['qty'] = 1;
            $data['isMultiple'] = false;
            $data['errorCode'] = $input['transf_info'][0]['SErr'];
            $data['vendChannelCode'] = $input['transf_info'][0]['SId'];

            $singleErrorCode = DispenseVerdict::code($input['transf_info'][0]['SErr']);
            $data['success_qty'] = in_array($singleErrorCode, $successErrorCodes, true) ? 1 : 0;
            $data['dispensed_qty'] = in_array($singleErrorCode, $dispensedErrorCodes, true) ? 1 : 0;
        }

        if (isset($input['transf_info']) and count($input['transf_info']) > 1) {
            $data['isMultiple'] = true;
            $data['qty'] = count($input['transf_info']);
            $data['success_qty'] = 0;
            $data['dispensed_qty'] = 0;
            foreach ($input['transf_info'] as $trans) {
                $childAmount = $this->extractChildAmountCents($trans);
                $transErrorCode = DispenseVerdict::code($trans['SErr']);
                $childSuccessQty = in_array($transErrorCode, $successErrorCodes, true) ? 1 : 0;
                $childDispensedQty = in_array($transErrorCode, $dispensedErrorCodes, true) ? 1 : 0;
                $data['children'][] = $this->processMapping($vend, [
                    'amount' => $childAmount,
                    'errorCode' => $trans['SErr'],
                    'vendChannelCode' => $trans['SId'],
                    'success_qty' => $childSuccessQty,
                    'dispensed_qty' => $childDispensedQty,
                ]);
                $data['success_qty'] += $childSuccessQty;
                $data['dispensed_qty'] += $childDispensedQty;
            }
        }

        $transactionItemsCount = count($data['children']);
        if ($transactionItemsCount === 0) {
            $transactionItemsCount = max((int) ($data['qty'] ?? 0), 0);
        }
        $data['success_qty'] = min($data['success_qty'], $transactionItemsCount);
        $data['dispensed_qty'] = min($data['dispensed_qty'], $transactionItemsCount);

        return $data;
    }

    public function setDcvendParam($vendTransactionID)
    {
        $vendTransaction = VendTransaction::with([
            'customer:id,name',
            'paymentMethod:id,name',
            'vend:id,code,code_prefix,vend_prefix_id',
            'vend.vendPrefix:id,name',
            'vendTransactionItems.product:id,name',
            'vendTransactionItems.product.thumbnail',
            'vendTransactionItems.vendChannelError:id,code',
        ])
            ->find($vendTransactionID);

        $apkVerJson = (array) $vendTransaction->apk_ver_json;
        $parameterJson = (array) $vendTransaction->parameter_json;
        $vendTransactionJson = (array) $vendTransaction->vend_transaction_json;
        $metaJson = (array) $vendTransaction->meta_json;

        $data = [
            'id' => $vendTransaction->id,
            'apk_ver' => isset($apkVerJson['apkver']) ? $apkVerJson['apkver'] : null,
            'datetime' => $vendTransaction->created_at,
            'firmware_ver' => isset($parameterJson['Ver']) ? dechex($parameterJson['Ver']) : null,
            'total_amount' => $vendTransaction->amount,
            'customer_id' => $vendTransaction->customer_id,
            'customer_name' => $vendTransaction->customer?->name,
            'payment_method_id' => $vendTransaction->payment_method_id,
            'payment_method_name' => $vendTransaction->paymentMethod?->name,
            'plan_item_id' => isset($vendTransactionJson['plan_item_id']) ? $vendTransactionJson['plan_item_id'] : null,
            'ref_order_id' => $vendTransaction->order_id,
            'total_promo_amount' => isset($vendTransactionJson['dcvend_discount_amount']) ? $vendTransactionJson['dcvend_discount_amount'] : 0,
            'total_qty' => $vendTransaction->vendTransactionItems ? $vendTransaction->vendTransactionItems->count() : 1,
            'user_id' => isset($vendTransactionJson['dcvend_user_id']) ? $vendTransactionJson['dcvend_user_id'] : null,
            'vend_code' => $vendTransaction->vend?->code,
            'vend_id' => $vendTransaction->vend_id,
            'vend_prefix_id' => $vendTransaction->vend?->vend_prefix_id,
            'vend_prefix_name' => $vendTransaction->vend?->vendPrefix?->name,
            'vouchers' => isset($metaJson['vouchers']) ? $metaJson['vouchers'] : null,
        ];

        if ($vendTransaction->vendTransactionItems && $vendTransaction->vendTransactionItems->count() > 0) {
            $data['items'] = $vendTransaction->vendTransactionItems->map(function ($item) {
                return [
                    'product_id' => $item->product?->id,
                    'product_name' => $item->product?->name,
                    'product_thumbnail_url' => $item->product?->thumbnail?->full_url,
                    'qty' => $item->qty ?? 1,
                    'vend_channel_code' => $item->vend_channel_code,
                    'vend_channel_id' => $item->vend_channel_id,
                    'vend_channel_error_code' => $item->vend_channel_error_code,
                    'vend_channel_error_name' => $item->vendChannelError?->desc,
                    'vend_channel_error_id' => $item->vend_channel_error_id,
                ];
            });
        }

        if (empty($data['items']) && isset($vendTransactionJson['transf_info']) && count((array) $vendTransactionJson['transf_info']) > 0) {
            foreach ($vendTransactionJson['transf_info'] as $transfInfo) {

                $product = Product::find($transfInfo['goods_id']);
                $vendChannel = VendChannel::where('code', $transfInfo['SId'])->where('vend_id', $vendTransaction->vend_id)->first();
                $vendChannelError = VendChannelError::forFrameCode($transfInfo['SErr'] ?? null, null, $vendTransaction->vend?->code);
                $data['items'][] = [
                    'product_id' => $transfInfo['goods_id'],
                    'product_name' => $transfInfo['goods_name'],
                    'product_thumbnail_url' => $product?->thumbnail?->full_url,
                    'qty' => 1,
                    'vend_channel_code' => $transfInfo['SId'],
                    'vend_channel_id' => $vendChannel->id,
                    'vend_channel_error_code' => $transfInfo['SErr'],
                    'vend_channel_error_name' => $vendChannelError->desc,
                    'vend_channel_error_id' => $vendChannelError->id,
                ];
            }
        }

        return $data;
    }

    public function syncAllTotalsJson()
    {
        $vends = Vend::with('customer')->has('customer')->where('is_active', true)->get();

        foreach ($vends as $vend) {
            SyncVendTransactionTotalsJson::dispatch($vend)->onQueue('default');
        }
    }
}
