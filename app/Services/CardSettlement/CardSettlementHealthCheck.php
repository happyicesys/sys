<?php

namespace App\Services\CardSettlement;

use App\Models\CardPaymentIntent;
use App\Models\CardSettlementReport;
use App\Models\CardSettlementRow;
use App\Models\RefundTicket;
use App\Models\VendTransaction;
use App\Models\ZijiaSkuNotification;
use App\Services\CardTerminal\CardPaymentService;
use App\Services\SmartFreezer\Zijia\ZijiaBarcodeSync;
use App\Services\SmartFreezer\Zijia\ZijiaSkuApprovalService;
use App\Services\SmartFreezer\Zijia\ZijiaSkuLinks;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What in card settlement needs a PERSON — and nothing else (Brian,
 * 2026-09-26: "I need come and run check every week is not a way").
 * Everything the system can decide it now decides itself (matching, late
 * TRADEs, retained-credit re-vends and top-ups, strong terminal moves,
 * Sync); this lists only what it cannot, each item with a link, for the
 * nightly `card-settlement:health` email. An empty result sends nothing.
 */
class CardSettlementHealthCheck
{
    /**
     * @return array<int, array{key:string, title:string, action:string, items: array<int, array{text:string, url:?string}>}>
     */
    public function run(?Carbon $today = null): array
    {
        $today = ($today ?? Carbon::today())->copy()->startOfDay();
        $from = $today->copy()->subDays(14);
        $base = rtrim((string) config('app.url'), '/');

        $sections = [
            $this->missingFiles($today, $base),
            $this->unsyncedReports($today, $base),
            $this->pendingUnwinds($base),
            $this->pendingMoves($from, $base),
            $this->openRefundsOnRetries($base),
            $this->machinesWithoutCompany($from, $base),
            $this->doubleBoundTerminals(),
            $this->foreignMatches($from, $base),
            $this->unexplainedNoLine($from, $today),
            $this->danglingLines($from, $base),
            $this->t05AiCharges($base),
            $this->freezerProductsWithoutBarcode($base),
            $this->zijiaSkuPushesNeedingAPerson(),
        ];

        return array_values(array_filter($sections, fn ($s) => ! empty($s['items'])));
    }

    /** NETS files are the one thing a person still fetches: a day with none. */
    protected function missingFiles(Carbon $today, string $base): array
    {
        $have = CardSettlementReport::query()->whereNotNull('cutover_date')
            ->whereBetween('cutover_date', [$today->copy()->subDays(14)->toDateString(), $today->copy()->subDays(2)->toDateString()])
            ->pluck('cutover_date')->map(fn ($d) => Carbon::parse($d)->toDateString())->flip();
        $items = [];
        for ($d = $today->copy()->subDays(14); $d->lte($today->copy()->subDays(2)); $d->addDay()) {
            if (! $have->has($d->toDateString())) {
                $items[] = ['text' => 'No NETS file uploaded for '.$d->toDateString(), 'url' => $base.'/card-settlements'];
            }
        }

        return ['key' => 'missing_files', 'title' => 'NETS files not uploaded', 'action' => 'Download them from MerchantConnect and upload them; matching and Sync then run by themselves.', 'items' => $items];
    }

    /** An Undo Sync whose take-back stopped part-way: ticks it set may still stand (CARD-06). */
    protected function pendingUnwinds(string $base): array
    {
        $items = CardSettlementReport::query()->whereNotNull('unwind_pending_json')->orderBy('id')->get()
            ->map(fn (CardSettlementReport $r) => [
                'text' => "{$r->original_filename}: Undo Sync did not finish taking back what it synced — run `php artisan card-settlement:finish-unwind --report={$r->id}`",
                'url' => $base.'/card-settlements/'.$r->id,
            ])->all();

        return ['key' => 'pending_unwind', 'title' => 'Undo Sync not finished', 'action' => 'Run the command shown; it is safe to repeat.', 'items' => $items];
    }

    protected function unsyncedReports(Carbon $today, string $base): array
    {
        $items = CardSettlementReport::query()
            ->where('status', '!=', CardSettlementReport::STATUS_SYNCED)
            ->where('created_at', '<', $today->copy()->subDay())
            ->where('cutover_date', '>=', $today->copy()->subDays(21)->toDateString())
            ->orderBy('cutover_date')->get()
            ->map(fn ($r) => ['text' => "Report #{$r->id} ({$r->cutover_date?->toDateString()}) is still '{$r->status}'".($r->error_message ? ': '.mb_substr($r->error_message, 0, 120) : ''), 'url' => $base.'/card-settlements/'.$r->id])
            ->all();

        return ['key' => 'unsynced', 'title' => 'Reports not synced', 'action' => 'Matching or the automatic Sync failed — open the report and press Rematch.', 'items' => $items];
    }

    /** Lines that point at a terminal move the evidence is too weak to apply by itself. */
    protected function pendingMoves(Carbon $from, string $base): array
    {
        $rows = CardSettlementRow::query()
            ->where('status', CardSettlementRow::STATUS_UNMATCHED)
            ->where(fn ($q) => $q->where('resolution_note', 'like', 'No matching sale on bound machine%')->orWhere('resolution_note', 'No terminal binding'))
            ->where('transaction_date', '>=', $from->toDateString())
            ->where('amount_cents', '>', 0)
            // Test-rig amounts are swept nightly and prove nothing about a terminal.
            ->whereNotIn('amount_cents', VendTransaction::ODD_TRANSACTION_AMOUNTS)
            ->get(['card_settlement_report_id', 'terminal_id', 'transaction_date', 'resolution_note', 'amount_cents']);
        $items = $rows->groupBy('terminal_id')->map(function ($g, $tid) use ($base) {
            $last = $g->sortByDesc('transaction_date')->first();
            $where = str_starts_with($last->resolution_note, 'No terminal binding') ? 'has no machine bound' : 'sells on another machine? ('.mb_substr($last->resolution_note, 36).')';

            return ['text' => "Terminal {$tid} {$where} — {$g->count()} line(s), last {$last->transaction_date->toDateString()}", 'url' => $base.'/card-settlements/'.$last->card_settlement_report_id];
        })->values()->all();

        return ['key' => 'pending_moves', 'title' => 'Terminals that may have moved (evidence too weak to move automatically)', 'action' => 'If you know where the terminal is, set it on that machine\'s Setting/Edit page; otherwise it resolves itself once more sales arrive.', 'items' => $items];
    }

    /**
     * Open refund claims on a failed sale whose retained credit a later sale
     * used. Same card on both NETS lines = the claimant got the item on a
     * retry; card unknown = check. A DIFFERENT card is left out: someone else
     * got the item, the claimant did not, and the claim stands — nothing for a
     * person to catch (the refund page still badges it). See RetainedCreditRetry.
     */
    protected function openRefundsOnRetries(string $base): array
    {
        $closed = [RefundTicket::STATUS_COMPLETED, RefundTicket::STATUS_REJECTED, RefundTicket::STATUS_AUTO_RESOLVED];
        $tickets = DB::table('refund_tickets as t')
            ->whereNotIn('t.status', $closed)
            ->whereNull('t.deleted_at')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('vend_transactions as c')
                ->whereColumn('c.retained_credit_settles_txn_id', 't.vend_transaction_id')
                ->where('c.is_retained_credit_settlement', true))
            ->orderBy('t.id')
            ->get(['t.id', 't.reference', 't.status', 't.vend_code', 't.vend_transaction_id']);

        $retries = RetainedCreditRetry::forFailedSales($tickets->pluck('vend_transaction_id')->all());

        $items = $tickets
            ->map(function ($t) use ($retries, $base) {
                $r = $retries[(int) $t->vend_transaction_id] ?? null;
                if (! $r || $r['verdict'] === RetainedCreditRetry::DIFFERENT_CARD) {
                    return null;
                }
                $at = Carbon::parse($r['retry_at'])->format('Y-m-d H:i');
                $what = $r['verdict'] === RetainedCreditRetry::SAME_CARD
                    ? "the customer got the item on a retry (same card …{$r['retry_card']}, {$at})"
                    : "the credit was used by a sale at {$at}; no card on NETS to say whose — check";

                return ['text' => "{$t->reference} ({$t->status}, machine {$t->vend_code}) — {$what}", 'url' => $base.'/refunds/'.$t->id];
            })
            ->filter()->values();

        // A claim on the RETRY itself: that sale was served from a failed
        // sale's retained credit, so whoever made it got the item.
        $onRetry = DB::table('refund_tickets as t')
            ->join('vend_transactions as s', 's.id', '=', 't.vend_transaction_id')
            ->whereNotIn('t.status', $closed)
            ->whereNull('t.deleted_at')
            ->where('s.is_retained_credit_settlement', true)
            ->orderBy('t.id')
            ->get(['t.id', 't.reference', 't.status', 't.vend_code'])
            ->map(fn ($t) => ['text' => "{$t->reference} ({$t->status}, machine {$t->vend_code}) — claim on a sale paid with retained credit; the customer got the item", 'url' => $base.'/refunds/'.$t->id]);

        $items = $items->concat($onRetry)->values()->all();

        return ['key' => 'refunds_on_retries', 'title' => 'Refund claims on a failed vend whose credit a later sale used', 'action' => 'Same card, or a claim on the sale that used the credit: the customer got the item — reject or adjust before approving. No card: find out who took it before deciding. (A different card means someone else got it; those claims stand and are not listed.)', 'items' => $items];
    }

    protected function machinesWithoutCompany(Carbon $from, string $base): array
    {
        $items = DB::table('card_settlement_rows as r')
            ->join('vend_transactions as v', 'v.id', '=', 'r.matched_vend_transaction_id')
            ->join('vends as vd', 'vd.id', '=', 'v.vend_id')
            ->whereNull('vd.card_terminal_id')
            ->whereNotIn('vd.code', VendTransaction::ODD_TRANSACTION_RETAIN_VEND_CODES)
            ->where('r.status', CardSettlementRow::STATUS_MATCHED)
            ->where('r.transaction_date', '>=', $from->toDateString())
            ->groupBy('vd.id', 'vd.code')
            ->selectRaw('vd.id, vd.code, COUNT(*) n')
            ->get()
            ->map(fn ($v) => ['text' => "Machine {$v->code} sells on NETS ({$v->n} lines) but has no card reader company set", 'url' => $base.'/settings/vend/'.$v->id.'/update'])
            ->all();

        return ['key' => 'no_company', 'title' => 'Machines missing their card reader company', 'action' => 'Set "Nets" (or the right company) on the machine\'s Setting/Edit page.', 'items' => $items];
    }

    protected function doubleBoundTerminals(): array
    {
        $items = DB::table('card_terminal_bindings as a')
            ->join('card_terminal_bindings as b', function ($j) {
                $j->on('b.terminal_id', '=', 'a.terminal_id')->on('b.id', '>', 'a.id')->on('b.vend_id', '<>', 'a.vend_id');
            })
            ->join('vends as va', 'va.id', '=', 'a.vend_id')
            ->join('vends as vb', 'vb.id', '=', 'b.vend_id')
            ->whereRaw('(a.until_at IS NULL OR a.until_at > a.from_at) AND (b.until_at IS NULL OR b.until_at > b.from_at)')
            // More than a day: a legacy date-only swap overlaps for exactly the
            // swap day, which the newest-row-wins rule already resolves.
            ->whereRaw("GREATEST(COALESCE(a.from_at,'1970-01-01'), COALESCE(b.from_at,'1970-01-01')) < LEAST(COALESCE(a.until_at,'2100-01-01'), COALESCE(b.until_at,'2100-01-01')) - INTERVAL 1 DAY")
            ->where(fn ($q) => $q->whereNull('a.until_at')->orWhereNull('b.until_at')->orWhere('a.until_at', '>=', now()->subDays(45))->orWhere('b.until_at', '>=', now()->subDays(45)))
            // A company allowed on several machines at once (Payrallel (T05) shared by 50001 and
            // 2009) is bound twice on purpose.
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('card_terminal_units as u')
                ->join('card_terminals as c', 'c.id', '=', 'u.card_terminal_id')
                ->whereColumn('u.terminal_id', 'a.terminal_id')
                ->where('c.can_bind_multiple_vends', true))
            ->get(['a.terminal_id', 'va.code as va', 'vb.code as vb', 'a.from_at as af', 'a.until_at as au', 'b.from_at as bf', 'b.until_at as bu'])
            ->map(fn ($r) => ['text' => "Terminal {$r->terminal_id} is bound to {$r->va} (".substr((string) $r->af, 0, 10).' → '.($r->au ? substr($r->au, 0, 10) : 'now').") and {$r->vb} (".substr((string) $r->bf, 0, 10).' → '.($r->bu ? substr($r->bu, 0, 10) : 'now').') at the same time', 'url' => null])
            ->all();

        return ['key' => 'double_bound', 'title' => 'Terminals bound to two machines at once', 'action' => 'End the wrong binding on that machine\'s Setting/Edit page.', 'items' => $items];
    }

    /**
     * T05 holds charged by the AI verdict (CardPaymentService::settleAwaitingAi), or captured by
     * the device / reconciler (`capturing`), that need a person: a charge whose outcome is unknown
     * (never resent until resolved), a refused charge still retrying, money judged but not
     * collected, and every hold with no AI verdict that is waiting for a person to key in the
     * charge on AI Recognition — never charged on its own, and an uncaptured hold expires
     * (~a month) and gives the goods away, so its age is shown.
     */
    protected function t05AiCharges(string $base): array
    {
        $items = [];
        $payments = app(CardPaymentService::class);
        CardPaymentIntent::query()
            ->with('vend:id,code,code_prefix')
            ->where(fn ($q) => $q->whereIn('state', [CardPaymentIntent::STATE_AWAITING_AI, CardPaymentIntent::STATE_CAPTURING])
                ->orWhere(fn ($q) => $q->whereIn('state', [CardPaymentIntent::STATE_CAPTURED, CardPaymentIntent::STATE_VOIDED])->where('owed_cents', '>', 0)
                    ->where('updated_at', '>=', now()->subDays(14))))
            ->orderBy('id')
            ->get()
            ->each(function (CardPaymentIntent $i) use (&$items, $base, $payments) {
                $decision = (array) $i->ai_decision;
                $machine = $i->vend?->codeLabel() ?? "vend #{$i->vend_id}";
                $text = match (true) {
                    isset($decision['uncertain']) => "{$machine} {$i->reference}: charge of ".($decision['uncertain'] / 100)." may have gone through — check Payrallel, then `php artisan card-payments:resolve-charge {$i->reference} --charged|--not-charged`",
                    $i->state === CardPaymentIntent::STATE_CAPTURING => "{$machine} {$i->reference}: capture of ".((int) ($decision['inflight'] ?? $i->amount_cents) / 100).' has no recorded answer — the next sweep flags it',
                    $i->state === CardPaymentIntent::STATE_CAPTURED && isset($decision['increment_refused']) => "{$machine} {$i->reference}: ".($i->owed_cents / 100).' was not collected (Payrallel refused to raise the hold; the hold was charged)',
                    in_array($i->state, [CardPaymentIntent::STATE_CAPTURED, CardPaymentIntent::STATE_VOIDED], true) => "{$machine} {$i->reference}: ".($i->owed_cents / 100).' owed after a qty adjustment on AI Recognition (a T05 charge cannot be topped up)',
                    $i->last_error !== null => "{$machine} {$i->reference}: charge refused, retrying — {$i->last_error}",
                    ($because = $payments->personNeededBecause($i)) !== null => "{$machine} {$i->reference}: hold of ".($i->amount_cents / 100)
                        .' since '.($i->door_closed_at ?? $i->updated_at)->toDateTimeString().' — '
                        .CardPaymentService::personReasonText($because)
                        .'; key in the charge on AI Recognition (it is never charged on its own)',
                    default => null,
                };
                if ($text !== null) {
                    $items[] = ['text' => $text, 'url' => $base.'/ai-recognition?date_from=&date_to='];
                }
            });

        return ['key' => 't05_ai_charges', 'title' => 'T05 card charges decided by the AI', 'action' => 'Check each in Payrallel\'s portal; the AI Recognition page shows the session.', 'items' => $items];
    }

    /**
     * Products ACTIVE on a freezer that the AI is not asked about, whatever the 30-minute Zijia sync
     * could not settle on its own, each with what a person should do. A retired planogram row is no
     * one's problem, so it is not listed.
     */
    protected function freezerProductsWithoutBarcode(string $base): array
    {
        $outcomes = app(ZijiaBarcodeSync::class)->lastResults();
        $products = collect(app(ZijiaSkuLinks::class)->coverage())->flatMap(fn (array $c) => $c['missing'])->unique('product_id')->sortBy('code');

        $items = [];
        foreach ($products as $p) {
            $outcome = $outcomes[$p['product_id']] ?? [];
            $suggestion = $p['suggestions'][0] ?? null;
            $why = match (true) {
                $p['reason'] === ZijiaSkuLinks::REASON_BARCODE_UNKNOWN => "barcode {$p['barcode']} is not in the service provider's library, so they refuse every session of a freezer carrying it",
                ($outcome['outcome'] ?? '') === ZijiaBarcodeSync::OUTCOME_PLANNED_TAKEN => "its barcode {$outcome['planned']} is approved at the service provider but already on product ".implode(', ', (array) ($outcome['candidates'] ?? [])).' — fix one of them on Product → Edit',
                $p['reason'] === ZijiaSkuLinks::REASON_WAITING_FOR_ZIJIA => "waiting for the service provider to approve barcode {$p['planned_barcode']} (check it was typed exactly so in their portal)",
                ($outcome['outcome'] ?? '') === 'ambiguous' => 'several products with this name in the service provider\'s library ('.implode(', ', (array) ($outcome['candidates'] ?? [])).') — pick the right one on SKU Links',
                ($outcome['outcome'] ?? '') === 'unreachable' => 'The service provider\'s library did not answer',
                $suggestion !== null => "possible match in the service provider's library, \"{$suggestion['name']}\" ({$suggestion['product_code']}) — confirm it on SKU Links",
                default => 'not registered with the service provider yet',
            };
            $items[] = ['text' => "{$p['code']} {$p['name']} (product #{$p['product_id']}): {$why}", 'url' => $base.'/ai-recognition/sku-links'];
        }

        return ['key' => 'freezer_no_barcode', 'title' => 'Freezer products the AI is not asked about', 'action' => 'Until a product is on the AI\'s list, its sales are charged the checkout amount.', 'items' => $items];
    }

    /** Product-audit pushes from Zijia (last 7 days) that mark1 could not apply on its own. */
    protected function zijiaSkuPushesNeedingAPerson(): array
    {
        $items = ZijiaSkuNotification::query()
            ->whereIn('outcome', ZijiaSkuApprovalService::NEEDS_A_PERSON)
            ->where('created_at', '>=', now()->subDays(7))
            ->orderBy('id')
            ->get()
            ->map(fn (ZijiaSkuNotification $n) => ['text' => sprintf('%s: %s %s (%s) — %s',
                $n->created_at?->format('m-d H:i'), $n->merchant_goods_code ?? '?', $n->sku_name ?? '', $n->product_code ?? 'no barcode',
                match ($n->outcome) {
                    ZijiaSkuApprovalService::OUTCOME_CONFLICT => 'mark1 already has a different barcode for this product',
                    ZijiaSkuApprovalService::OUTCOME_NO_PRODUCT => 'no mark1 product with this code',
                    ZijiaSkuApprovalService::OUTCOME_AMBIGUOUS => 'several mark1 products with this code',
                    ZijiaSkuApprovalService::OUTCOME_UNKNOWN_STATUS => 'unknown audit status "'.$n->audit_status.'"',
                    ZijiaSkuApprovalService::OUTCOME_NOT_IN_LIBRARY => 'approved barcode not found in the service provider\'s library (not applied)',
                    ZijiaSkuApprovalService::OUTCOME_UNREACHABLE => 'The service provider\'s library did not answer (not applied; the 30-minute sync will retry)',
                    ZijiaSkuApprovalService::OUTCOME_NAME_DIFFERS => 'The service provider\'s library names this barcode as a different product (not applied)',
                    ZijiaSkuApprovalService::OUTCOME_STILL_IN_LIBRARY => 'rejection of a barcode the service provider\'s library still lists (not cleared)',
                    ZijiaSkuApprovalService::OUTCOME_REFUSED_NO_TOKEN => 'refused: ZIJIA_SKU_CALLBACK_TOKEN is not set on this server',
                    default => 'push without product code or barcode',
                }), 'url' => null])
            ->all();

        return ['key' => 'zijia_sku_push', 'title' => 'Service provider product approvals mark1 could not apply', 'action' => 'Set the barcode on the right product by hand, or tell the service provider what is wrong with the push.', 'items' => $items];
    }

    protected function foreignMatches(Carbon $from, string $base): array
    {
        $foreign = CardSettlementMatcher::foreignCompanyIds('nets');
        if (! $foreign) {
            return ['key' => 'foreign', 'title' => '', 'action' => '', 'items' => []];
        }
        $items = DB::table('card_settlement_rows as r')
            ->join('vend_transactions as v', 'v.id', '=', 'r.matched_vend_transaction_id')
            ->join('vends as vd', 'vd.id', '=', 'v.vend_id')
            ->whereIn('vd.card_terminal_id', $foreign)
            ->where('r.status', CardSettlementRow::STATUS_MATCHED)
            ->where('r.transaction_date', '>=', $from->toDateString())
            ->get(['r.card_settlement_report_id', 'r.terminal_id', 'vd.code', 'r.transaction_date'])
            ->map(fn ($r) => ['text' => "NETS line of {$r->terminal_id} on {$r->transaction_date} is matched to machine {$r->code}, whose reader is not NETS", 'url' => $base.'/card-settlements/'.$r->card_settlement_report_id])
            ->all();

        return ['key' => 'foreign', 'title' => 'NETS lines matched to non-NETS machines', 'action' => 'Use Assign / Ignore on the line.', 'items' => $items];
    }

    /** Days whose dispensed-but-never-charged count is above normal. */
    protected function unexplainedNoLine(Carbon $from, Carbon $today): array
    {
        $threshold = (int) config('card_settlement.alert_unexplained_per_day', 12);
        $items = DB::table('vend_transactions as v')
            ->join('vends as vd', 'vd.id', '=', 'v.vend_id')
            ->where('v.card_settlement_state', CardSettlementRefundReconciler::STATE_NOT_CAPTURED)
            ->where('v.is_retained_credit_settlement', false)
            ->where('v.success_qty', '>', 0)
            ->whereBetween('v.transaction_datetime', [$from, $today])
            ->groupByRaw('DATE(v.transaction_datetime)')
            ->selectRaw("DATE(v.transaction_datetime) d, COUNT(*) n, GROUP_CONCAT(DISTINCT vd.code ORDER BY vd.code SEPARATOR ', ') machines")
            ->havingRaw('COUNT(*) > ?', [$threshold])
            ->get()
            ->map(fn ($r) => ['text' => "{$r->d}: {$r->n} dispensed card sales with no NETS charge (normal ≈ 6) — machines {$r->machines}", 'url' => null])
            ->all();

        return ['key' => 'unexplained', 'title' => 'More dispensed-but-not-charged card sales than usual', 'action' => 'Look for a terminal that stopped settling or a new pattern; these are goods given away unless NETS charges them later.', 'items' => $items];
    }

    protected function danglingLines(Carbon $from, string $base): array
    {
        $items = DB::table('card_settlement_rows as r')
            ->leftJoin('vend_transactions as v', 'v.id', '=', 'r.matched_vend_transaction_id')
            ->where('r.status', CardSettlementRow::STATUS_MATCHED)
            ->where('r.is_reversal', false)
            ->whereNotNull('r.matched_vend_transaction_id')
            ->whereNull('v.id')
            ->whereNotIn('r.amount_cents', VendTransaction::ODD_TRANSACTION_AMOUNTS) // swept test sales: released nightly
            ->where('r.transaction_date', '>=', $from->toDateString())
            ->get(['r.card_settlement_report_id', 'r.terminal_id', 'r.transaction_date', 'r.amount_cents'])
            ->map(fn ($r) => ['text' => "Line {$r->terminal_id} {$r->transaction_date} \$".number_format($r->amount_cents / 100, 2).' points at a sale that no longer exists', 'url' => $base.'/card-settlements/'.$r->card_settlement_report_id])
            ->all();

        return ['key' => 'dangling', 'title' => 'Lines pointing at deleted sales', 'action' => 'Press Rematch on the report.', 'items' => $items];
    }
}
