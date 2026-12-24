<?php

namespace App\Models;

use App\Models\Scopes\OperatorTransactionFilterScope;
use App\Models\Scopes\OperatorUserTransactionFilterScope;
use App\Models\Scopes\ProductAccessTransactionScope;
use App\Models\Scopes\TransactionAccessScope;
use App\Support\DispenseVerdict;
use App\Support\SaleStatus;
use App\Support\SiteSearch;
use App\Support\VendCode;
use App\Traits\GetUserTimezone;
use Carbon\CarbonInterface;
use DB;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class VendTransaction extends Model
{
    use GetUserTimezone, HasFactory;

    const INTERFACE_TYPE_0 = 0;

    const INTERFACE_TYPE_1 = 1;

    const INTERFACE_TYPE_MAPPINGS = [
        self::INTERFACE_TYPE_0 => 'Normal',
        self::INTERFACE_TYPE_1 => 'Soft Keyboard/ Multiple Cart',
    ];

    // Settlement lifecycle for gateway-backed (pre-created) rows. Non-gateway /
    // legacy rows are always SETTLED (the column default), so existing sales
    // logic is unaffected. See PLAN_merge_payment_gateway_into_sales_transactions.md.
    const SETTLEMENT_PENDING = 0;   // paid, dispense outcome not yet known

    const SETTLEMENT_REFUNDED = 1;  // refunded / void — never counts as a sale

    const SETTLEMENT_SETTLED = 2;   // counts as a sale (normal error-code logic still applies)

    // Goods left the machine but no money came in: a CityBox take-first-pay-later order its rail
    // has not captured (CityboxOrderProjector, Brian 2026-10-21). Listed so ops can see it, never a
    // sale. Becomes SETTLED in place if CityBox later reports it paid.
    const SETTLEMENT_UNPAID = 3;

    // "Odd" transactions swept nightly by RemoveOddTransactions (see
    // remove:today-odd-transactions, dailyAt 23:59): test-rig amounts, and
    // anything under the TEST operator. Amounts are in MINOR units
    // (0, 0.10, 0.20, 200.00 at currency_exponent 2). Rows whose payment method
    // code is in ODD_TRANSACTION_RETAIN_PAYMENT_METHOD_CODES are always kept, and so is
    // a freezer's Testing Mode sale (App\Support\FreezerTestSale) off the TEST operator.
    //
    // Exposed as constants because PaymentGatewayLog::scopeUnreportedDispensed
    // must exclude the same rows — a swept transaction leaves its gateway log
    // looking "never reported", which would otherwise re-add the deleted amount
    // to the Total Sales headline. Keep the two in sync.
    const ODD_TRANSACTION_AMOUNTS = [0, 10, 20, 20000];

    const ODD_TRANSACTION_RETAIN_PAYMENT_METHOD_CODES = [10, 11];

    const ODD_TRANSACTION_OPERATOR_CODE = 'TEST';

    // Machines whose transactions are never swept, whatever the amount or
    // operator — kept so multi-day testing on a bench rig survives the nightly
    // RemoveOddTransactions run. Mirrored in PaymentGatewayLog::scopeExcludeSweptOddTransactions.
    const ODD_TRANSACTION_RETAIN_VEND_CODES = ['2003'];

    protected static function booted()
    {
        static::addGlobalScope(new OperatorTransactionFilterScope);
        static::addGlobalScope(new OperatorUserTransactionFilterScope);
        static::addGlobalScope(new ProductAccessTransactionScope);
        // "Transaction Access From": hides sales before the viewer's cut-off.
        // Plain `>=` on the bare column so the transaction_datetime indexes
        // still apply - 0 of 4,923,345 live rows have a NULL transaction_datetime
        // (checked 2026-08-06), so no COALESCE to created_at is needed.
        static::addGlobalScope(new TransactionAccessScope('transaction_datetime'));
    }

    protected $casts = [
        'items_json' => 'json',
        'label_json' => 'json',
        'location_type_json' => 'json',
        'meta_json' => 'json',
        'transaction_datetime' => 'datetime',
        'received_at' => 'datetime',
        'vend_transaction_json' => 'json',
        'is_zero_amount' => 'boolean',
        'is_found_in_transaction' => 'boolean',
        'settlement_status' => 'integer',
        'audit_pending_at' => 'datetime',
        'product_drop_sensor' => 'boolean',
        'is_retained_credit_settlement' => 'boolean',
    ];

    protected $fillable = [
        'customer_id',
        'order_id',
        'transaction_datetime',
        'received_at',
        'amount',
        'cashless_mfg',
        'terminal_id',
        'is_zero_amount',
        'gross_profit',
        'gross_profit_margin',
        'gst_vat_rate',
        'interface_type',
        'is_multiple',
        'is_payment_received',
        'is_refunded',
        'items_json',
        'label_json',
        'location_type_id',
        'location_type_json',
        'meta_json',
        'operator_id',
        'payment_gateway_log_id',
        'payment_method_id',
        'product_id',
        'product_mapping_id',
        'product_mapping_item_id',
        'qty',
        'revenue',
        'success_qty',
        'dispensed_qty',
        'product_drop_sensor',
        'vend_channel_id',
        'vend_channel_code',
        'vend_channel_error_id',
        'vend_contract_id',
        'vend_model_id',
        'vend_prefix_id',
        'vend_id',
        'vend_transaction_json',
        'unit_cost',
        'unit_cost_id',
        'is_found_in_transaction',
        'settlement_status',
        'card_settlement_row_id',
        'card_settlement_state',
        'audit_pending_at',
    ];

    protected $with = [
        'unitCost',
    ];

    // relationships
    public function getGrossProfit()
    {
        return $this->getRevenue() - $this->getUnitCost();
    }

    public function getRevenue()
    {
        return $this->amount / (1.00 + ($this->gst_vat_rate / 100));
    }

    public function getUnitCost()
    {
        return $this->unitCost ? $this->unitCost->cost * 100 : 0;
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function deliveryPlatformOrder()
    {
        return $this->hasOne(DeliveryPlatformOrder::class);
    }

    public function operator()
    {
        return $this->belongsTo(Operator::class);
    }

    public function paymentGatewayLog()
    {
        return $this->belongsTo(PaymentGatewayLog::class);
    }

    public function paymentMethod()
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    /**
     * The physical card terminal that took this sale's money, via the TID
     * frozen on the row at write time (`terminal_id`). Null on cash / gateway
     * sales, on card sales that had no binding that day, and on every row
     * written before 2026-09-12. History: this never follows a rebind — the
     * Sales grid's day-of-sale binding lookup is the live view.
     */
    public function cardTerminalUnit()
    {
        return $this->belongsTo(CardTerminalUnit::class, 'terminal_id', 'terminal_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * The planogram this sale was made under, snapshotted at transaction time.
     * Null on rows written before the snapshot existed and on synthetic
     * back-date rows — never fall back to $transaction->vend->product_mapping_id
     * for history, that is current state and will misattribute re-mapped vends.
     */
    public function productMapping()
    {
        return $this->belongsTo(ProductMapping::class);
    }

    /**
     * The exact channel_code -> product -> selling_price row that resolved this
     * sale. Null for multi-channel transactions (see vendTransactionItems).
     */
    public function productMappingItem()
    {
        return $this->belongsTo(ProductMappingItem::class);
    }

    public function unitCost()
    {
        return $this->belongsTo(UnitCost::class);
    }

    public function vend()
    {
        return $this->belongsTo(Vend::class);
    }

    /**
     * The failed sale whose retained credit this trade consumed — set only on
     * rows with is_retained_credit_settlement (RetainedCreditSettlementRecorder).
     */
    public function retainedCreditSettledTransaction()
    {
        return $this->belongsTo(self::class, 'retained_credit_settles_txn_id');
    }

    public function vendChannel()
    {
        return $this->belongsTo(VendChannel::class);
    }

    public function vendPrefix()
    {
        // withTrashed(): VendPrefix soft-deletes, and this transaction's
        // vend_prefix_id is a historical snapshot — a retired prefix must still
        // resolve its name here instead of coming back null.
        return $this->belongsTo(VendPrefix::class)->withTrashed();
    }

    public function vendChannelError()
    {
        return $this->belongsTo(VendChannelError::class);
    }

    public function vendChannelErrorLogs()
    {
        return $this->hasMany(VendChannelErrorLog::class)->latest();
    }

    public function vendTransactionItems()
    {
        return $this->hasMany(VendTransactionItem::class);
    }

    // scopes

    /**
     * Settlement gate shared by every sales/revenue aggregation.
     *
     * A row only counts toward sales when it is SETTLED. Legacy + non-gateway
     * rows default to SETTLED, so adding this gate is a no-op for existing data;
     * it only excludes the new gateway PENDING / REFUNDED rows. The normal
     * error-code success test (DispenseVerdict sale codes / NULL / is_multiple) is layered on
     * top of this by the caller — this gate does not replace it.
     *
     * WHERE-based callers: ->countsAsSale().
     * Raw CASE-based callers: VendTransaction::settledSql($alias) inside the CASE.
     */
    public function scopeCountsAsSale($query, string $alias = 'vend_transactions')
    {
        return $query->where($alias.'.settlement_status', self::SETTLEMENT_SETTLED);
    }

    /**
     * SQL fragment for the settlement gate, for injection into existing raw
     * CASE/SUM expressions. Centralises the magic value so no aggregator
     * hardcodes "settlement_status = 2".
     */
    public static function settledSql(string $alias = 'vend_transactions'): string
    {
        return $alias.'.settlement_status = '.self::SETTLEMENT_SETTLED;
    }

    /**
     * Figures on hold for an outside audit: a smart-freezer sale paid on a T05, whose camera-AI
     * verdict has not decided the charge yet (Brian, 2026-10-05 — such a row "cannot be
     * calculate as sales total and qty total"). The row is real and listed; its amount and qty
     * are provisional until FreezerSaleAudit settles it.
     *
     * What keeps it out of the aggregates is settlement_status = PENDING, the gate every sales,
     * revenue, GP and qty aggregation already applies (scopeCountsAsSale / settledSql /
     * scopeIsSuccessful). `audit_pending_at` only says WHY it is pending — without it this row
     * is indistinguishable from a gateway row still waiting for its TRADE, which is a different
     * thing and renders differently (SaleStatus::dispenseReason).
     */
    public function isAwaitingAudit(): bool
    {
        return $this->audit_pending_at !== null
            && (int) $this->settlement_status === self::SETTLEMENT_PENDING;
    }

    public function scopeAwaitingAudit($query, string $alias = 'vend_transactions')
    {
        return $query->whereNotNull($alias.'.audit_pending_at')
            ->where($alias.'.settlement_status', self::SETTLEMENT_PENDING);
    }

    /**
     * Rows a payment rail pre-created before the machine reported: a gateway
     * paid-time row (payment_gateway_log_id) or a NETS-report orphan
     * (card_settlement_row_id), both still waiting for their TRADE. ONE
     * definition — the TRADE ingest, the nightly 99 marker and the duplicate
     * guard all ask this question (NA_ERROR_CODE_PLAN_2026-09-08.md Part 2).
     */
    public function scopeAwaitingTrade($query)
    {
        return $query
            ->where('is_found_in_transaction', false)
            ->where(fn ($q) => $q->whereNotNull('payment_gateway_log_id')->orWhereNotNull('card_settlement_row_id'));
    }

    public function isAwaitingTrade(): bool
    {
        return ! $this->is_found_in_transaction
            && ($this->payment_gateway_log_id || $this->card_settlement_row_id);
    }

    /** Created from a NETS report line with no TRADE (Part 2 orphan), TRADE still missing. */
    public function isSettlementOrphan(): bool
    {
        return $this->card_settlement_row_id && ! $this->is_found_in_transaction;
    }

    /**
     * TXN_SRC-50 frames are stored under `'y' + 'm'[0] + ORDRID`, prefixed at
     * insert time (VendTransactionService::create, GatewayVendTransactionService).
     * A TRADE that arrives after a month-digit boundary (Sep→Oct, Dec→Jan) would
     * otherwise miss the row its gateway pre-created — so every lookup tries the
     * raw id, this month's prefix and last month's.
     *
     * @return string[]
     */
    public static function orderIdCandidates(string $rawOrderId, CarbonInterface $now): array
    {
        $prefix = fn (CarbonInterface $at) => $at->format('y').($at->format('m'))[0];

        return array_values(array_unique([
            $rawOrderId,
            $prefix($now).$rawOrderId,
            $prefix($now->copy()->subMonth()).$rawOrderId,
        ]));
    }

    /**
     * Single source of truth for the transactions-index RAW totals aggregates.
     *
     * These are the additive fields the headline totals are built from — counts
     * and cent-amounts, BEFORE rate derivation and the unreported-gateway merge.
     * Used by transactions:rollup-daily (adds GROUP BY operator_id, date) and by
     * transactions:rollup-verify. Copied verbatim from the live totals query in
     * VendController so the rollup can never drift; the verify harness asserts it.
     *
     * Requires the same joins the live query uses: LEFT JOIN payment_methods,
     * vend_channel_errors, delivery_platform_orders.
     */
    public static function salesRawTotalsSelect(): array
    {
        $saleCode = DispenseVerdict::sqlSale('vend_channel_errors.code');

        return [
            DB::raw('CAST(COUNT(CASE
                WHEN '.$saleCode.' OR is_multiple = true
                THEN 1 ELSE NULL END) AS SIGNED) AS success_count'),

            DB::raw('COUNT(*) AS total_count'),

            DB::raw('ROUND(COALESCE(SUM(CASE
                WHEN '.$saleCode.' OR is_multiple = true
                THEN vend_transactions.amount ELSE 0 END), 0), 2) AS success_amount'),

            DB::raw('ROUND(COALESCE(SUM(CASE
                WHEN ('.$saleCode.' OR is_multiple = true)
                    AND delivery_platform_orders.id IS NULL
                    AND payment_methods.code = 0
                THEN vend_transactions.amount ELSE 0 END), 0), 2) AS cash_amount'),

            DB::raw('ROUND(COALESCE(SUM(CASE
                WHEN ('.$saleCode.' OR is_multiple = true)
                    AND delivery_platform_orders.id IS NULL
                    AND payment_methods.payment_gateway_id IS NULL
                    AND payment_methods.code > 0
                THEN vend_transactions.amount ELSE 0 END), 0), 2) AS cashless_terminal_amount'),

            DB::raw('ROUND(COALESCE(SUM(CASE
                WHEN ('.$saleCode.' OR is_multiple = true)
                    AND delivery_platform_orders.id IS NULL
                    AND payment_methods.payment_gateway_id IS NOT NULL
                THEN vend_transactions.amount ELSE 0 END), 0), 2) AS qr_payment_amount'),

            DB::raw('CAST(COUNT(CASE
                WHEN ('.$saleCode.' OR is_multiple = true)
                    AND delivery_platform_orders.id IS NULL
                    AND payment_methods.code = 0
                THEN 1 ELSE NULL END) AS SIGNED) AS cash_count'),

            DB::raw('CAST(COUNT(CASE
                WHEN ('.$saleCode.' OR is_multiple = true)
                    AND delivery_platform_orders.id IS NULL
                    AND payment_methods.payment_gateway_id IS NULL
                    AND payment_methods.code > 0
                THEN 1 ELSE NULL END) AS SIGNED) AS cashless_terminal_count'),

            DB::raw('CAST(COUNT(CASE
                WHEN ('.$saleCode.' OR is_multiple = true)
                    AND delivery_platform_orders.id IS NULL
                    AND payment_methods.payment_gateway_id IS NOT NULL
                THEN 1 ELSE NULL END) AS SIGNED) AS qr_payment_count'),

            DB::raw('CAST(SUM(CASE WHEN is_multiple = 0 AND (vend_channel_errors.code IS NULL OR vend_channel_errors.code NOT IN (4, 5)) THEN 1 ELSE 0 END) AS SIGNED) as single_qty'),

            DB::raw('CAST(SUM(CASE
                WHEN is_multiple = 0 AND ('.$saleCode.')
                THEN 1 ELSE 0 END) AS SIGNED) as success_single_qty'),

            DB::raw('CAST(COUNT(CASE
                WHEN ('.$saleCode.' OR is_multiple = true)
                    AND delivery_platform_orders.id IS NOT NULL
                THEN 1 ELSE NULL END) AS SIGNED) AS delivery_platform_success_count'),

            DB::raw('ROUND(COALESCE(SUM(CASE
                WHEN ('.$saleCode.' OR is_multiple = true)
                    AND delivery_platform_orders.id IS NOT NULL
                THEN vend_transactions.amount ELSE 0 END), 0), 2) AS delivery_platform_success_amount'),

            DB::raw('CAST(SUM(CASE
                WHEN is_multiple = 1 AND delivery_platform_orders.id IS NOT NULL
                THEN 1 ELSE 0 END) AS SIGNED) AS multiple_count_delivery_platform'),

            DB::raw('CAST(SUM(CASE
                WHEN is_multiple = 1 AND delivery_platform_orders.id IS NULL
                THEN 1 ELSE 0 END) AS SIGNED) AS multiple_count_machine'),
        ];
    }

    /**
     * Item-level counts for is_multiple transactions (the vend_transaction_items
     * join). Second source-of-truth pair used by the rollup + verify harness.
     * Requires: ->where('is_multiple', true)->leftJoin('vend_transaction_items', ...).
     */
    public static function salesItemTotalsSelect(): array
    {
        return [
            DB::raw('COUNT(CASE WHEN vend_transaction_items.id IS NOT NULL AND (vend_transaction_items.vend_channel_error_code IS NULL OR vend_transaction_items.vend_channel_error_code NOT IN (4, 5)) THEN 1 END) as total_items'),
            DB::raw('COUNT(CASE WHEN vend_transaction_items.id IS NOT NULL AND '.DispenseVerdict::sqlSale('vend_transaction_items.vend_channel_error_code').' THEN 1 END) as success_items'),
        ];
    }

    /**
     * Shared "Is Refunded?" filter for the Sales Transaction index + report/export.
     *
     * A transaction can be refunded two ways:
     *   - AUTO: the payment processor refunded it (is_refunded flag set by the
     *     gateway/failed-dispense jobs), or a linked refund ticket was
     *     auto-resolved (Nayax external / auto-refund channel).
     *   - MANUAL: a customer refund ticket was approved/scheduled/completed and
     *     paid out (PayNow etc.) — these do NOT set is_refunded, they live on
     *     refund_tickets.
     *
     * $search values: 'all' | 'true' | 'false' | 'auto' | 'manual'.
     * Behaviour-preserving for the existing 'all'/'true'/'false' options; 'auto'
     * and 'manual' are new. A refund ticket is matched to the transaction by
     * vend_transaction_id OR order_id (tickets can link either way).
     */
    public function scopeApplyRefundedFilter($query, $search)
    {
        if (! $search || $search === 'all') {
            return $query;
        }

        $manualStatuses = [
            RefundTicket::STATUS_APPROVED,
            RefundTicket::STATUS_SCHEDULED,
            RefundTicket::STATUS_COMPLETED,
        ];

        // A ticket links to its sale by EITHER key, and each key gets its OWN
        // EXISTS. Both keys inside one subquery (`vend_transaction_id = … OR
        // order_id = …`) is a correlated OR across two columns, which MySQL
        // cannot serve from an index: it re-scanned all ~1,700 refund_tickets
        // for every candidate sale, so "Refunded (any)" over five days of card
        // sales (11k rows) never came back at all (prod, 2026-09-09).
        // EXISTS(A OR B) ≡ EXISTS(A) OR EXISTS(B), and each half then uses its
        // own index (refund_tickets_vend_transaction_id_index / _order_id_index).
        $linkKeys = [
            'refund_tickets.vend_transaction_id' => 'vend_transactions.id',
            'refund_tickets.order_id' => 'vend_transactions.order_id',
        ];

        // One EXISTS, correlated on ONE key. $manualOnly excludes
        // auto-refund-channel tickets so a Nayax-auto ticket never counts as a
        // "manual" refund; $autoOnly keeps only those same auto ones.
        $ticketExists = function ($sub, array $statuses, string $ticketKey, string $saleKey, bool $manualOnly = false, bool $autoOnly = false) {
            $sub->select(DB::raw(1))
                ->from('refund_tickets')
                ->whereNull('refund_tickets.deleted_at')
                ->whereIn('refund_tickets.status', $statuses)
                ->whereColumn($ticketKey, $saleKey);

            if ($manualOnly) {
                $sub->where('refund_tickets.refund_method', '!=', RefundTicket::METHOD_NAYAX_AUTO);
            }
            if ($autoOnly) {
                $sub->where(function ($a) {
                    $a->where('refund_tickets.status', RefundTicket::STATUS_AUTO_RESOLVED)
                        ->orWhere('refund_tickets.refund_method', RefundTicket::METHOD_NAYAX_AUTO);
                });
            }
        };

        switch ($search) {
            case 'true':
                $query->where(function ($q) use ($ticketExists, $linkKeys) {
                    $q->where('vend_transactions.is_refunded', true);
                    foreach ($linkKeys as $ticketKey => $saleKey) {
                        $q->orWhereExists(fn ($sub) => $ticketExists($sub, RefundTicket::ACTIVE_REFUND_STATUSES, $ticketKey, $saleKey));
                    }
                });
                break;
            case 'false':
                // De Morgan: NOT EXISTS(A OR B) is NOT EXISTS(A) AND NOT EXISTS(B).
                $query->where('vend_transactions.is_refunded', false);
                foreach ($linkKeys as $ticketKey => $saleKey) {
                    $query->whereNotExists(fn ($sub) => $ticketExists($sub, RefundTicket::ACTIVE_REFUND_STATUSES, $ticketKey, $saleKey));
                }
                break;
            case 'auto':
                // Auto = gateway auto-refund flag, or an active ticket that is
                // auto-resolved / on the auto-refund (Nayax) channel — mirrors the
                // badge logic so filter and column agree.
                $query->where(function ($q) use ($ticketExists, $linkKeys) {
                    $q->where('vend_transactions.is_refunded', true);
                    foreach ($linkKeys as $ticketKey => $saleKey) {
                        $q->orWhereExists(fn ($sub) => $ticketExists($sub, RefundTicket::ACTIVE_REFUND_STATUSES, $ticketKey, $saleKey, autoOnly: true));
                    }
                });
                break;
            case 'manual':
                $query->where(function ($q) use ($ticketExists, $linkKeys, $manualStatuses) {
                    foreach ($linkKeys as $ticketKey => $saleKey) {
                        $q->orWhereExists(fn ($sub) => $ticketExists($sub, $manualStatuses, $ticketKey, $saleKey, manualOnly: true));
                    }
                });
                break;
        }

        return $query;
    }

    /**
     * "Settle Sync?" filter — mirrors the Settle Sync tick on the Sales
     * Transactions grid, so the filter and the column always agree:
     *   - card terminal (payment_methods.payment_gateway_id NULL, code > 0):
     *     ticked once card_settlement_synced_at is stamped by a report Sync;
     *   - gateway (payment_gateway_id NOT NULL): ticked when the linked
     *     payment_gateway_log is approved (2) or approved-then-refunded (98).
     * Cash has no rail to confirm it (the cell is blank), so it matches
     * neither Yes nor No.
     *
     * Subqueries, not joins: the payment_methods set is tiny and the gateway
     * log check is a PK lookup, and the index query must not grow joins.
     *
     * $search values: 'all' | 'true' | 'false'.
     */
    public function scopeApplySettleSyncFilter($query, $search)
    {
        if ($search !== 'true' && $search !== 'false') {
            return $query;
        }

        $synced = $search === 'true';

        $cardMethodIds = fn ($sub) => $sub->select('id')->from('payment_methods')
            ->whereNull('payment_gateway_id')
            ->where('code', '>', 0);
        $gatewayMethodIds = fn ($sub) => $sub->select('id')->from('payment_methods')
            ->whereNotNull('payment_gateway_id');
        $gatewayApproved = fn ($sub) => $sub->select(DB::raw(1))->from('payment_gateway_logs')
            ->whereColumn('payment_gateway_logs.id', 'vend_transactions.payment_gateway_log_id')
            ->whereIn('payment_gateway_logs.status', [PaymentGatewayLog::STATUS_APPROVE, PaymentGatewayLog::STATUS_REFUND]);

        return $query->where(function ($q) use ($synced, $cardMethodIds, $gatewayMethodIds, $gatewayApproved) {
            $q->where(function ($card) use ($synced, $cardMethodIds) {
                $card->whereIn('vend_transactions.payment_method_id', $cardMethodIds);
                $synced
                    ? $card->whereNotNull('vend_transactions.card_settlement_synced_at')
                    : $card->whereNull('vend_transactions.card_settlement_synced_at');
            })->orWhere(function ($gateway) use ($synced, $gatewayMethodIds, $gatewayApproved) {
                $gateway->whereIn('vend_transactions.payment_method_id', $gatewayMethodIds);
                $synced
                    ? $gateway->whereExists($gatewayApproved)
                    : $gateway->whereNotExists($gatewayApproved);
            });
        });
    }

    /**
     * Legacy board codes for a card terminal, keyed to the `card_terminals.name`
     * they mean. Boards reported Nayax as "NYX" until 2026-05-14 and as "Nayax"
     * from 2026-05-15 — same machines, same readers. Stored rows keep the raw
     * code (refund classification reads it); only labels and filters map it.
     */
    public const CASHLESS_MFG_ALIASES = ['NYX' => 'Nayax'];

    /** The terminal name to SHOW for a raw cashless_mfg code. */
    public static function cashlessMfgLabel(?string $cashlessMfg): ?string
    {
        return self::CASHLESS_MFG_ALIASES[$cashlessMfg] ?? $cashlessMfg;
    }

    /**
     * Apply a "Payment Method" filter selection to a query over vend_transactions.
     *
     * Shared by the Transactions page (scopeFilterTransactionIndex) and the Refund
     * Requests list (RefundController::buildFilteredQuery, via the ticket's matched
     * transaction), so both decode the dropdown's values identically. Values can be:
     *   - a numeric PaymentMethod id (legacy behavior)
     *   - the string "cc:<terminal name>" — a synthetic option that means
     *     "card (payment_method.code = 1) AND the sale's terminal = <terminal
     *     name>", the terminal resolved the way the Sales grid labels it (bound
     *     unit's supplier, else cashless_mfg with CASHLESS_MFG_ALIASES applied).
     *     The old "Card Terminal" dropdown was folded into this on 2026-05-16;
     *     see paymentMethodOptions in resources/js/Pages/Vend/Transaction.vue.
     * "all", blanks and nulls are ignored; an effectively-empty selection applies no
     * constraint. Works on Eloquent and plain query builders alike, as long as the
     * builder's FROM is vend_transactions (columns are qualified).
     */
    public static function applyPaymentMethodFilter($query, $search): void
    {
        $values = array_values(array_filter((array) $search, fn ($item) => $item !== 'all' && $item !== '' && $item !== null));
        if (empty($values)) {
            return;
        }

        $numericIds = [];
        $terminalNames = [];
        foreach ($values as $v) {
            if (is_string($v) && str_starts_with($v, 'cc:')) {
                $name = substr($v, 3);
                if ($name !== '') {
                    $terminalNames[] = $name;
                }
            } elseif (is_numeric($v)) {
                $numericIds[] = (int) $v;
            }
        }

        // Resolve the card payment_method id once. Cached so repeated calls in the
        // same request (e.g. totals + paginated rows) don't re-query.
        $creditCardId = ! empty($terminalNames)
            ? \Illuminate\Support\Facades\Cache::remember(
                'payment_method_id_credit_card',
                86400,
                fn () => \App\Models\PaymentMethod::where('code', 1)->value('id')
            )
            : null;

        $query->where(function ($q) use ($numericIds, $terminalNames, $creditCardId) {
            if (! empty($numericIds)) {
                $q->orWhereIn('vend_transactions.payment_method_id', $numericIds);
            }
            if (! empty($terminalNames) && ! empty($creditCardId)) {
                // Match the terminal the grid DISPLAYS, not the raw cashless_mfg:
                // the Sales grid labels a card sale with the supplier of the
                // terminal bound to its machine at the sale's moment (latest
                // from_at wins), falling back to cashless_mfg when none is bound
                // or the unit has no company. Boards report "Nets" for every
                // NETS-family reader, so filtering cashless_mfg alone returned
                // rows labelled "Nets-Auresys" under "Credit Card (Nets)"
                // (machine 4610, 2026-09-21). Keep in step with the
                // card_terminal_company resolution in VendController.
                // A selected terminal also matches its legacy board codes
                // ("Nayax" ⇒ NYX too), so the fallback agrees with the label.
                foreach (static::CASHLESS_MFG_ALIASES as $code => $name) {
                    if (in_array($name, $terminalNames, true)) {
                        $terminalNames[] = $code;
                    }
                }
                $placeholders = implode(',', array_fill(0, count($terminalNames), '?'));
                $q->orWhere(function ($q2) use ($creditCardId, $terminalNames, $placeholders) {
                    $q2->where('vend_transactions.payment_method_id', $creditCardId)
                        ->whereRaw(
                            "COALESCE((
                                SELECT ct.name
                                FROM card_terminal_bindings ctb
                                LEFT JOIN card_terminal_units ctu ON ctu.terminal_id = ctb.terminal_id
                                LEFT JOIN card_terminals ct ON ct.id = ctu.card_terminal_id
                                WHERE ctb.vend_id = vend_transactions.vend_id
                                    AND (ctb.from_at IS NULL OR ctb.from_at <= vend_transactions.transaction_datetime)
                                    AND (ctb.until_at IS NULL OR ctb.until_at > vend_transactions.transaction_datetime)
                                ORDER BY ctb.from_at DESC
                                LIMIT 1
                            ), vend_transactions.cashless_mfg) IN ({$placeholders})",
                            $terminalNames
                        );
                });
            }
        });
    }

    public function scopeFilterTransactionIndex($query, $request, $skipSort = false)
    {
        $isPaymentReceived = $request->is_payment_received != null ? $request->is_payment_received : 'all';
        $paymentStatus = $request->payment_status != null ? $request->payment_status : 'all';

        $query = $query->when($request->date_from, function ($query, $search) {
            $query->where('vend_transactions.transaction_datetime', '>=', $search);
        })
            ->when($request->date_to, function ($query, $search) {
                $query->where('vend_transactions.transaction_datetime', '<=', $search);
            });

        $query->when($request->has('visited'), function ($query, $search) use ($request) {
            if ($request->visited == 'true') {
                $query->whereRaw('1 = 1');
            } else {
                $query->whereRaw('1 = 0');
            }
        })
            ->when($request->apk_ver, function ($query, $search) {
                $query->where('vend_transactions.meta_json->apk_ver', 'LIKE', "%{$search}%");
            })
            // The standalone 'Card Terminal' filter was merged into the
            // 'Payment Method' filter on 2026-05-16. Credit-card transactions
            // are now narrowed by selecting "Credit Card (<terminal name>)"
            // options in `paymentMethods`, which the block below decodes.
            // The legacy `cashless_mfg` query param is intentionally no
            // longer honored — old saved URLs will degrade to "all".
            ->when($request->codes, function ($query, $search) use ($request) {
                // Use pre-resolved IDs when available (set by DashboardController) to skip the subquery.
                if ($request->has('_resolved_vend_ids')) {
                    $query->whereIn('vend_transactions.vend_id', $request->input('_resolved_vend_ids', []));
                } elseif (strpos($search, ',') !== false) {
                    $search = array_map('trim', explode(',', $search));
                    // Use whereIn subquery instead of whereHas to avoid correlated EXISTS subquery
                    $query->whereIn('vend_transactions.vend_id', function ($q) use ($search) {
                        $q->select('id')->from('vends')->tap(fn ($v) => VendCode::whereLabels($v, $search));
                    });
                } else {
                    // Keep LIKE for non-dashboard callers that may expect partial matching.
                    // Dashboard always hits the pre-resolved-IDs branch above.
                    $query->whereIn('vend_transactions.vend_id', function ($q) use ($search) {
                        $q->select('id')->from('vends')->tap(fn ($v) => VendCode::whereSearch($v, (string) $search, contains: true));
                    });
                }
            })
            ->when($request->channel_codes, function ($query, $search) {
                if (strpos($search, ',') !== false) {
                    $search = array_map('trim', explode(',', $search));
                } else {
                    $search = [$search];
                }
                $query->where(function ($query) use ($search) {
                    $query->whereIn('vend_transactions.vend_channel_code', $search)
                        ->orWhereHas('vendTransactionItems', function ($query) use ($search) {
                            $query->whereIn('vend_channel_code', $search);
                        });
                });
            })
            ->when($request->errors, function ($query, $search) {
                if (in_array('errors_only', $search)) {
                    $query->where(function ($query) {
                        $query->whereHas('vendChannelError', function ($q) {
                            $q->whereNotIn('code', [0]);
                        })
                            ->orWhereHas('vendTransactionItems.vendChannelError', function ($q) {
                                $q->whereNotIn('code', [0]);
                            });
                    });
                } elseif (in_array('1', $search)) {
                    $query->where(function ($query) {
                        $query->whereHas('vendChannelError', function ($query) {
                            $query->where('id', 1);
                        })->orWhereDoesntHave('vendChannelError');
                    });
                } else {
                    $query->where(function ($query) use ($search) {
                        $query->whereHas('vendChannelError', function ($query) use ($search) {
                            $query->whereIn('id', $search);
                        });

                        $query->orWhereHas('vendTransactionItems.vendChannelError', function ($query) use ($search) {
                            $query->whereIn('id', $search);
                        });
                    });
                }
            })
            ->when($request->hid_card_id, function ($query, $search) {
                $query->where('vend_transactions.meta_json->hid_card_id', 'LIKE', "%{$search}%");
            })
            ->when($request->has('interface_type'), function ($query, $search) use ($request) {
                if ($request->interface_type != 'all') {
                    $query->where('vend_transactions.interface_type', $request->interface_type);
                }
            })
            // ->where(function($query) use ($request) {
            //     if($request->interface_type != 'all') {
            //         $query->where('interface_type', $request->interface_type);
            //     }
            // })
            ->when($request->is_binded_customer, function ($query, $search) {
                if ($search != 'all') {
                    if ($search == 'true') {
                        $query->has('vend.customer');
                    } else {
                        $query->doesntHave('vend.customer');
                    }
                }
            })
            ->when($request->is_multiple, function ($query, $search) {
                if ($search != 'all') {
                    if ($search == 'true') {
                        $query->where('vend_transactions.is_multiple', true);
                    } else {
                        $query->where('vend_transactions.is_multiple', false);
                    }
                }
            })
            ->when($request->is_member, function ($query, $search) {
                if ($search != 'all') {
                    if ($search == 'true') {
                        $query->where('vend_transactions.vend_transaction_json->dcvend_user_id', '>', 0);
                    } else {
                        $query->where(function ($query) {
                            $query->where('vend_transactions.vend_transaction_json->dcvend_user_id', null)
                                ->orWhere('vend_transactions.vend_transaction_json->dcvend_user_id', 0);
                        });
                    }
                }
            })
            ->when($request->is_refunded, function ($query, $search) {
                $query->applyRefundedFilter($search);
            })
            ->when($request->settle_sync, function ($query, $search) {
                $query->applySettleSyncFilter($search);
            })
            ->when($request->refund_request, function ($query, $search) {
                $query->where('vend_transactions.refund_request_reference', 'LIKE', "%{$search}%");
            })
            // "Cash Back?" (Brian 2026-12-15): a sale that gave a code (`meta_json.cash_back.earned`, voided ones too),
            // one where a code was keyed in (`.spent`), either, or neither. Same keys the Cash Back box on the row reads.
            ->when($request->cash_back, function ($query, $search) {
                match ($search) {
                    'earned' => $query->whereNotNull('vend_transactions.meta_json->cash_back->earned'),
                    // A code the screen showed after a keypad / cash sale (Brian 2026-12-15).
                    'earned_keypad' => $query->where('vend_transactions.meta_json->cash_back->earned->src', 'keypad'),
                    'spent' => $query->whereNotNull('vend_transactions.meta_json->cash_back->spent'),
                    'any' => $query->whereNotNull('vend_transactions.meta_json->cash_back'),
                    'none' => $query->whereNull('vend_transactions.meta_json->cash_back'),
                    default => null,
                };
            })
            ->when($request->is_voucher, function ($query, $search) {
                if ($search != 'all') {
                    if ($search == 'true') {
                        $query->whereNotNull('meta_json->vouchers');
                    } else {
                        $query->whereNull('meta_json->vouchers');
                    }
                }
            })
            // "Dispense Status" filter. The request key stays `is_payment_received`
            // so bookmarked URLs keep working, but it has always been a DISPENSE
            // filter: the column it mirrored is the dispense verdict under a
            // payment name (App\Support\SaleStatus). Single vends are judged on the
            // header error code, multiples on their items — a partial basket
            // matches both sides, as before. The old `is_payment_received = true`
            // short-circuit is gone: processMapping forces that flag on for every
            // QR gateway sale, so a failed QR vend used to list as "Successful".
            // "Payment Status" filter — the same rule, in SQL, that
            // SaleStatus::payment() applies per row (keep the two in step):
            //   unpaid          settlement_status UNPAID (CityBox: goods taken, money never captured)
            //   refunded        is_refunded (any source but retained_credit_revend) OR voided
            //   re_vended       is_refunded via retained_credit_revend
            //   retained_credit is_retained_credit_settlement, not refunded
            //   settled         card_settlement_synced_at set (uploaded acquirer report)
            //   paid            paid through a gateway (Omise / Midtrans / Fiuu)
            //   unconfirmed     none of the above (cash; card before its report)
            ->when($paymentStatus, function ($query, $search) {
                if ($search == 'all') {
                    return;
                }

                $revend = \App\Support\AutoRefundSource::RETAINED_CREDIT_REVEND;
                $gatewayMethodIds = PaymentMethod::query()->whereNotNull('payment_gateway_id')->select('id');

                $notRefunded = function ($q) {
                    $q->where('vend_transactions.is_refunded', false)
                        ->whereNotIn('vend_transactions.settlement_status', [self::SETTLEMENT_REFUNDED, self::SETTLEMENT_UNPAID]);
                };

                switch ($search) {
                    case 'unpaid':
                        $query->where('vend_transactions.settlement_status', self::SETTLEMENT_UNPAID);
                        break;
                    case 'refunded':
                        $query->where(function ($q) use ($revend) {
                            $q->where(function ($r) use ($revend) {
                                $r->where('vend_transactions.is_refunded', true)
                                    ->where(function ($s) use ($revend) {
                                        $s->whereNull('vend_transactions.auto_refund_source')
                                            ->orWhere('vend_transactions.auto_refund_source', '!=', $revend);
                                    });
                            })->orWhere('vend_transactions.settlement_status', self::SETTLEMENT_REFUNDED);
                        });
                        break;
                    case 're_vended':
                        $query->where('vend_transactions.is_refunded', true)
                            ->where('vend_transactions.auto_refund_source', $revend);
                        break;
                    case 'retained_credit':
                        $query->where($notRefunded)
                            ->where('vend_transactions.is_retained_credit_settlement', true);
                        break;
                    case 'settled':
                        $query->where($notRefunded)
                            ->where('vend_transactions.is_retained_credit_settlement', false)
                            ->whereNotNull('vend_transactions.card_settlement_synced_at');
                        break;
                    case 'paid':
                        $query->where($notRefunded)
                            ->where('vend_transactions.is_retained_credit_settlement', false)
                            ->whereNull('vend_transactions.card_settlement_synced_at')
                            ->whereIn('vend_transactions.payment_method_id', $gatewayMethodIds);
                        break;
                    case 'unconfirmed':
                        $query->where($notRefunded)
                            ->where('vend_transactions.is_retained_credit_settlement', false)
                            ->whereNull('vend_transactions.card_settlement_synced_at')
                            ->where(function ($q) use ($gatewayMethodIds) {
                                $q->whereNull('vend_transactions.payment_method_id')
                                    ->orWhereNotIn('vend_transactions.payment_method_id', $gatewayMethodIds);
                            });
                        break;
                }
            })
            ->when($isPaymentReceived, function ($query, $search) {
                if ($search == 'all') {
                    return;
                }

                // The two no-verdict states are selectable on their own: a gateway
                // row still waiting for its TRADE, or one that never got it.
                if ($search === 'pending') {
                    $query->where('vend_transactions.settlement_status', self::SETTLEMENT_PENDING);

                    return;
                }
                if ($search === 'no_report') {
                    $query->where('vend_transactions.is_found_in_transaction', false)
                        ->where('vend_transactions.settlement_status', '!=', self::SETTLEMENT_PENDING);

                    return;
                }

                $okCodes = SaleStatus::DISPENSED_CODES;
                $okErrorIds = VendChannelError::select('id')->whereIn('code', $okCodes);

                // Rows with no verdict yet — a gateway row still SETTLEMENT_PENDING, or
                // settled but never confirmed by a TRADE (is_found_in_transaction = 0) —
                // are blank in the column (SaleStatus::dispense, no TRADE) and
                // must sit on NEITHER side of this filter; their NULL codes would
                // otherwise read as "no fault" and list them under Dispensed.
                $query->where('vend_transactions.is_found_in_transaction', true)
                    ->where('vend_transactions.settlement_status', '!=', self::SETTLEMENT_PENDING);

                if ($search == 'true') {
                    $query->where(function ($query) use ($okCodes, $okErrorIds) {
                        $query->where(function ($single) use ($okErrorIds) {
                            $single->where('vend_transactions.is_multiple', false)
                                ->where(function ($ok) use ($okErrorIds) {
                                    $ok->whereNull('vend_transactions.vend_channel_error_id')
                                        ->orWhereIn('vend_transactions.vend_channel_error_id', $okErrorIds);
                                });
                        })->orWhere(function ($multi) use ($okCodes) {
                            $multi->where('vend_transactions.is_multiple', true)
                                ->whereHas('vendTransactionItems', function ($item) use ($okCodes) {
                                    $item->where(function ($ok) use ($okCodes) {
                                        $ok->whereNull('vend_transaction_items.vend_channel_error_code')
                                            ->orWhereIn('vend_transaction_items.vend_channel_error_code', $okCodes);
                                    });
                                });
                        });
                    });
                } else {
                    $query->where(function ($query) use ($okCodes, $okErrorIds) {
                        $query->where(function ($single) use ($okErrorIds) {
                            $single->where('vend_transactions.is_multiple', false)
                                ->whereNotNull('vend_transactions.vend_channel_error_id')
                                ->whereNotIn('vend_transactions.vend_channel_error_id', $okErrorIds);
                        })->orWhere(function ($multi) use ($okCodes) {
                            $multi->where('vend_transactions.is_multiple', true)
                                ->whereHas('vendTransactionItems', function ($item) use ($okCodes) {
                                    $item->whereNotNull('vend_transaction_items.vend_channel_error_code')
                                        ->whereNotIn('vend_transaction_items.vend_channel_error_code', $okCodes);
                                });
                        });
                    });
                }
            })
            ->when($request->member_code, function ($query, $search) {
                $query->where('vend_transactions.vend_transaction_json->dcvend_user_id', $search);
            })
            ->when($request->order_id, function ($query, $search) {
                $query->where('vend_transactions.order_id', 'LIKE', "%{$search}%");
            })
            ->when($request->paymentMethods, function ($query, $search) {
                // Values are numeric PaymentMethod ids and/or "cc:<terminal>"
                // synthetic entries — decoded by applyPaymentMethodFilter (shared
                // with the Refund Requests list, which filters the same way through
                // the ticket's matched transaction).
                static::applyPaymentMethodFilter($query, $search);
            })
            ->when($request->categories, function ($query, $search) {
                $query->whereIn('vend_transactions.customer_id', function ($query) use ($search) {
                    $query->select('id')->from('customers')->whereIn('category_id', $search);
                });
            })
            ->when($request->categoryGroups, function ($query, $search) {
                $query->whereIn('vend_transactions.customer_id', function ($query) use ($search) {
                    $query->select('id')->from('customers')->whereIn('category_id', function ($query) use ($search) {
                        $query->select('id')->from('categories')->whereIn('category_group_id', $search);
                    });
                });
            })
            ->when($request->customer, function ($query, $search) {
                $query->whereIn('vend_transactions.customer_id', function ($query) use ($search) {
                    SiteSearch::for($search)->applyTo($query->select('id')->from('customers'));
                });
            })
            ->when($request->location_type_id, function ($query, $search) {
                if ($search != 'all') {
                    $query->where('vend_transactions.location_type_id', $search);
                    // $query->whereIn('vend_transactions.customer_id', function($query) use ($search) {
                    //     $query->select('id')->from('customers')->where('location_type_id', $search);
                    // });
                }
            })
            ->when($request->operator_id, function ($query, $search) {
                if ($search != 'all') {
                    $query->where('vend_transactions.operator_id', $search);
                }
            })
            ->when($request->operators, function ($query, $search) {
                $search = array_filter((array) $search, fn ($item) => $item !== 'all');
                if (! empty($search)) {
                    $query->whereIn('vend_transactions.operator_id', $search);
                }
            })
            ->when($request->product_code, function ($query, $search) {
                $query->where(function ($query) use ($search) {
                    $query->whereIn('vend_transactions.product_id', function ($query) use ($search) {
                        $query->select('id')->from('products')->where('code', 'LIKE', "{$search}%");
                    });
                    $query->orWhereHas('vendTransactionItems', function ($query) use ($search) {
                        $query->whereIn('product_id', function ($query) use ($search) {
                            $query->select('id')->from('products')->where('code', 'LIKE', "{$search}%");
                        });
                    });
                });
            })
            ->when($request->product_name, function ($query, $search) {
                $query->where(function ($query) use ($search) {
                    $query->whereIn('vend_transactions.product_id', function ($query) use ($search) {
                        $query->select('id')->from('products')->where('name', 'LIKE', "%{$search}%");
                    });
                    $query->orWhereHas('vendTransactionItems', function ($query) use ($search) {
                        $query->whereIn('product_id', function ($query) use ($search) {
                            $query->select('id')->from('products')->where('name', 'LIKE', "%{$search}%");
                        });
                    });
                });
            })
            // Campaign Label(s): product labels and Happy Hour, one definition (CampaignLabelFilter).
            ->when($request->filled('tag') && is_scalar($request->tag), fn ($q) => \App\Support\Sales\CampaignLabelFilter::apply($q, (string) $request->tag))
            ->when($request->vendContracts, function ($query, $search) {
                if (! in_array('all', $search)) {
                    $query->whereIn('vend_transactions.vend_contract_id', $search);
                    // $query->whereHas('vend', function($query) use ($search) {
                    //     $query->whereIn('vend_contract_id', $search);
                    // });
                }
            })
            ->when($request->vendModels, function ($query, $search) {
                if (! in_array('all', $search)) {
                    $query->whereIn('vend_transactions.vend_model_id', $search);
                    // $query->whereHas('vend', function($query) use ($search) {
                    //     $query->whereIn('vend_model_id', $search);
                    // });
                }
            })
            ->when($request->vendPrefixes, function ($query, $search) {
                if (! in_array('all', $search)) {
                    if (in_array('single-ud', $search)) {
                        $search = array_unique(array_merge($search, [56, 57, 58, 60, 63, 64, 76, 83]));
                        unset($search[array_search('single-ud', $search)]);
                    }
                    $query->whereIn('vend_transactions.vend_prefix_id', $search);
                    // $query->whereHas('vend', function($query) use ($search) {
                    //     if(in_array('single-ud', $search)) {
                    //         $search = array_unique(array_merge($search, [56, 57, 58, 60, 63, 64, 76, 83]));
                    //         unset($search[array_search('single-ud', $search)]);
                    //     }
                    //     $query->whereIn('vend_prefix_id', $search);
                    // });
                }
            });

        if (! $skipSort) {
            $query->when($request->sortKey, function ($query, $search) use ($request) {
                if (strpos($search, '->')) {
                    $inputSearch = explode('->', $search);
                    // C3: whitelist identifier chars before raw interpolation (no-op for valid sort keys)
                    $inputSearch[0] = preg_replace('/[^A-Za-z0-9_]/', '', $inputSearch[0] ?? '');
                    $inputSearch[1] = preg_replace('/[^A-Za-z0-9_]/', '', $inputSearch[1] ?? '');
                    $query->orderByRaw('LENGTH(json_unquote(json_extract(`'.$inputSearch[0].'`, "$.'.$inputSearch[1].'")))'.(filter_var($request->sortBy, FILTER_VALIDATE_BOOLEAN) ? 'asc' : 'desc'))
                        ->orderBy($search, filter_var($request->sortBy, FILTER_VALIDATE_BOOLEAN) ? 'asc' : 'desc');
                } else {
                    $query->orderBy($search, filter_var($request->sortBy, FILTER_VALIDATE_BOOLEAN) ? 'asc' : 'desc');
                }
            });
        }

        return $query;
    }

    public function scopeFilterReport($query, $request)
    {
        $query->when($request->has('visited'), function ($query, $search) use ($request) {
            if ($request->visited == 'true') {
                $query->whereRaw('1 = 1');
            } else {
                $query->whereRaw('1 = 0');
            }
        })
            ->when($request->codes, function ($query, $search) {
                if (strpos($search, ',') !== false) {
                    $search = explode(',', $search);
                    $query->whereHas('vend', function ($query) use ($search) {
                        $query->whereIn('code', $search);
                    });
                } else {
                    $query->whereHas('vend', function ($query) use ($search) {
                        $query->where('code', 'LIKE', "%{$search}%");
                    });
                }
            })
            ->when($request->customer_code, function ($query, $search) {
                $query->whereIn('customer_id', function ($query) use ($search) {
                    $query->select('id')->from('customers')->where('code', 'LIKE', "%{$search}%");
                });
            })
            ->when($request->customer_name, function ($query, $search) {
                $query->where(function ($query) use ($search) {
                    $query->whereIn('vend_transactions.customer_id', function ($query) use ($search) {
                        $query->select('id')->from('customers')->where('name', 'LIKE', "{$search}%");
                    });
                    $query->orWhereIn('vend_transactions.vend_id', function ($query) use ($search) {
                        $query->select('id')->from('vends')->where('name', 'LIKE', "{$search}%");
                    });
                });
            })
            ->when($request->is_binded_customer, function ($query, $search) {
                if ($search != 'all') {
                    if ($search == 'true') {
                        $query->has('vend.customer');
                    } else {
                        $query->doesntHave('vend.customer');
                    }
                }
            })
            ->when($request->is_multiple, function ($query, $search) {
                if ($search != 'all') {
                    if ($search == 'true') {
                        $query->where('is_multiple', true);
                    } else {
                        $query->where('is_multiple', false);
                    }
                }
            })
            ->when($request->is_refunded, function ($query, $search) {
                $query->applyRefundedFilter($search);
            })
            ->when($request->refund_request, function ($query, $search) {
                $query->where('vend_transactions.refund_request_reference', 'LIKE', "%{$search}%");
            })
            ->when($request->location_type_id, function ($query, $search) {
                if ($search != 'all') {
                    $query->whereIn('customer_id', function ($query) use ($search) {
                        $query->select('id')->from('customers')->where('location_type_id', $search);
                    });
                }
            })
            ->when($request->operator_id, function ($query, $search) {
                if ($search != 'all') {
                    $query->where('operator_id', $search);
                }
            })
            ->when($request->categories, function ($query, $search) {
                $query->whereHas('vend.customer.category', function ($query) use ($search) {
                    $query->whereIn('id', $search);
                });
            })
            ->when($request->categoryGroups, function ($query, $search) {
                $query->whereHas('vend.customer.category.categoryGroup', function ($query) use ($search) {
                    $query->whereIn('id', $search);
                });
            })
            ->when($request->vendContracts, function ($query, $search) {
                if (! in_array('all', $search)) {
                    $query->whereHas('vend', function ($query) use ($search) {
                        $query->whereIn('vend_contract_id', $search);
                    });
                }
            })
            ->when($request->vendPrefixes, function ($query, $search) {
                if (! in_array('all', $search)) {
                    $query->whereHas('vend', function ($query) use ($search) {
                        if (in_array('single-ud', $search)) {
                            $search = array_unique(array_merge($search, [56, 57, 58, 60, 63, 64, 76, 83]));
                            unset($search[array_search('single-ud', $search)]);
                        }
                        $query->whereIn('vend_prefix_id', $search);
                    });
                }
            });

        return $query;
    }

    /**
     * A sale, by the Sales Transactions page's own rule (transactionIndex totals) and the nightly records': no
     * fault code, or a basket (paid as a whole). The frame's GET_TYPE used to let failed singles through, so
     * "today" read higher than the page until the nightly record replaced it (2026-12-24).
     */
    public function scopeIsSuccessful($query)
    {
        return $query->where(function ($query) {
            // Sale codes resolved from vend_channel_errors, never by FK id.
            $query->whereIn('vend_transactions.vend_channel_error_id', VendChannelError::idsForCodes(DispenseVerdict::SALE_CODES))
                ->orWhereNull('vend_transactions.vend_channel_error_id')
                ->orWhere('vend_transactions.is_multiple', true);
        })
            // Unified transactions: a PENDING/REFUNDED gateway row is never
            // "successful". No-op for legacy/non-gateway rows (default SETTLED).
            ->where('vend_transactions.settlement_status', self::SETTLEMENT_SETTLED);
    }

    public function scopeIsFailure($query)
    {
        return $query->where(function ($query) {
            $query->whereNotNull('vend_channel_error_id')
                ->whereNotIn('vend_channel_error_id', VendChannelError::idsForCodes(DispenseVerdict::SALE_CODES))
                ->orWhereNot('vend_transaction_json->GET_TYPE', 1);
        });
    }

    public function scopeIsError($query)
    {
        return $query->where(function ($query) {
            $query->where(function ($q) {
                // "Error" here is the machine-page list: any reported code but 0; 99 is not a machine report.
                $q->whereNotNull('vend_channel_error_id')
                    ->whereNotIn('vend_channel_error_id', VendChannelError::idsForCodes([0, DispenseVerdict::NOT_FOUND_CODE]))
                    ->orWhereNot('vend_transaction_json->GET_TYPE', 1);
            })->orWhereHas('vendTransactionItems', function ($q2) {
                $q2->whereNotNull('vend_channel_error_id')
                    ->whereNotIn('vend_channel_error_id', VendChannelError::idsForCodes([0, DispenseVerdict::NOT_FOUND_CODE]));
            });
        });
    }
}
