<?php

namespace App\Services\CardTerminal;

use App\Models\CardPaymentIntent;
use App\Models\RemoteCardTerminal;
use App\Models\SmartFreezerRecognition;
use App\Models\User;
use App\Models\Vend;
use App\Models\VendTransaction;
use App\Services\Freezer\FreezerSaleAudit;
use App\Services\HappyHour\HappyHourPricing;
use App\Services\SmartFreezer\CameraDropInSession;
use App\Services\SmartFreezer\FreezerSaleLocator;
use App\Support\FreezerTestSale;
use Carbon\Carbon;
use DomainException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The lifecycle of a card attempt on a remote terminal — the only writer of
 * card_payment_intents (see the state diagram on CardPaymentIntent).
 *
 * The device (FreezerCardController) and the scheduled reconciler both drive
 * intents through here, so every rule has one home:
 *
 *  1. An approval the device will never act on is voided. That covers a cancel
 *     that raced the tap, a send that timed out but reached the terminal, and
 *     an attempt the device abandoned. The customer is never charged for a
 *     door that did not open.
 *  2. A void is refused once the goods are presumed released: after capture,
 *     or past `device_void_window_minutes` from approval.
 *  3. One provider call at a time per intent (cache lock), so the device's
 *     poll and the reconciler cannot both void the same money. The lock outlives
 *     the longest chain of calls made under it ({@see lockSeconds}).
 *  4. A capture whose outcome is unknown is never resent: it is written ahead, and a
 *     timeout / 5xx / a run that died mid-call leaves it for a person
 *     ({@see resolveUncertainCharge}) — a second capture on one order could double it.
 */
class CardPaymentService
{
    /** Most provider calls made under one lock: cancel → query → void. */
    private const MAX_CALLS_PER_LOCK = 3;

    private const LOCK_SLACK_SECONDS = 10;

    private const LOCK_WAIT_SECONDS = 10;

    private const TERMINAL_STATUS_CACHE_SECONDS = 10;

    /** After a cancel the device re-checks every couple of seconds to bring its card button back. */
    private const TERMINAL_STATUS_AFTER_CANCEL_CACHE_SECONDS = 2;

    private const TERMINAL_AFTER_CANCEL_SECONDS = 30;

    /** How often the reconciler retries a pre-auth capture the provider refused. */
    private const AUTO_CAPTURE_RETRY_MINUTES = 10;

    /** How often a hold waiting on a person is re-read from Payrallel (recheckHeld). */
    private const HELD_RECHECK_MINUTES = 15;

    /** Payrallel words for a hold that no longer holds money. */
    private const RELEASED_AT_PROVIDER = ['voided', 'void', 'expired', 'cancelled', 'canceled', 'reversed', 'released', 'declined'];

    /** Payrallel words for a hold charged outside ConnectVend (the amount is not on the hold's record). */
    private const CHARGED_AT_PROVIDER = ['captured', 'partially_captured', 'completed', 'settled'];

    /** How far back the sweep looks for a decided charge whose sale is still held for its audit. */
    private const AUDIT_SETTLE_LOOKBACK_HOURS = 48;

    public function __construct(
        private readonly RemoteCardTerminalGatewayFactory $gateways,
        private readonly CardTerminalEventLog $events,
        private readonly FreezerSaleLocator $sales,
        private readonly FreezerSaleAudit $audit,
        private readonly TerminalStatusLog $statusLog,
    ) {}

    /**
     * Starts (or returns) the attempt for this device reference. Idempotent: a
     * retried request with the same reference never charges twice.
     *
     * @throws CardTerminalException when the machine has no active terminal
     * @throws DomainException when the reference was already used for another amount
     */
    public function authorize(Vend $vend, string $reference, int $cents): CardPaymentIntent
    {
        $terminal = RemoteCardTerminal::activeForVend($vend)
            ?? throw CardTerminalException::notConfigured("no active remote terminal on vend {$vend->code}");

        $existing = CardPaymentIntent::query()->where('vend_id', $vend->id)->where('reference', $reference)->first();
        if ($existing) {
            if ($existing->amount_cents !== $cents) {
                throw new DomainException("reference {$reference} already used for {$existing->amount_cents}c");
            }

            return $existing;
        }

        // createOrFirst: two concurrent requests for one reference land on one row
        // (unique vend_id + reference); only the creator sends it to the terminal.
        $intent = CardPaymentIntent::createOrFirst(['vend_id' => $vend->id, 'reference' => $reference], [
            'remote_card_terminal_id' => $terminal->id,
            'provider' => $terminal->provider,
            'custom_order_id' => CardPaymentIntent::customOrderIdFor($vend, $reference),
            'mode' => $this->mode(),
            'amount_cents' => $cents,
            'state' => CardPaymentIntent::STATE_PENDING,
            // The token this hold was made with: a later T05 swap edits the vend's row in
            // place, and a capture days later must still go to the terminal that holds it.
            'access_token' => $terminal->access_token,
        ]);
        if (! $intent->wasRecentlyCreated) {
            return $intent;
        }

        return $this->locked($intent, function (CardPaymentIntent $intent) use ($terminal) {
            $gateway = $this->gateways->for($terminal);
            try {
                $intent->mode === CardPaymentIntent::MODE_PREAUTH
                    ? $gateway->requestPreauth($terminal, $intent->custom_order_id, $intent->amount_cents)
                    : $gateway->requestSale($terminal, $intent->custom_order_id, $intent->amount_cents);
                $intent->update(['state' => CardPaymentIntent::STATE_PROCESSING]);
                // A reading taken before this request says nothing about its prompt.
                Cache::forget($this->statusCacheKey($terminal));
                Cache::forget($this->promptReadCacheKey($terminal));
            } catch (CardTerminalException $e) {
                $this->failSend($intent, $gateway, $terminal, $e);
            }

            return $intent;
        });
    }

    /**
     * The device's poll: re-queries the provider (throttled) while the attempt
     * is unresolved, then returns the current row.
     */
    public function refresh(CardPaymentIntent $intent): CardPaymentIntent
    {
        if (! $intent->isUnresolved() && $intent->state !== CardPaymentIntent::STATE_VOID_FAILED) {
            return $intent;
        }

        // Throttle on the freshly read row: the caller's copy may predate the last query.
        return $this->locked($intent, fn (CardPaymentIntent $intent) => $this->queriedTooRecently($intent)
            ? $intent
            : $this->advance($intent));
    }

    /**
     * The customer pressed Cancel or the kiosk's card window ran out. Clears the
     * terminal screen; an approval that already landed (or lands later) is voided.
     */
    public function cancel(CardPaymentIntent $intent): CardPaymentIntent
    {
        return $this->locked($intent, function (CardPaymentIntent $intent) {
            if ($intent->state === CardPaymentIntent::STATE_APPROVED) {
                // The tap beat the cancel: the kiosk has already told the customer
                // "cancelled", so this money must go back.
                return $this->voidNow($intent, 'cancelled after approval');
            }
            if (! in_array($intent->state, [CardPaymentIntent::STATE_PENDING, CardPaymentIntent::STATE_PROCESSING], true)) {
                return $intent;
            }

            $intent->update([
                'state' => CardPaymentIntent::STATE_CANCELLING,
                'cancel_requested_at' => Carbon::now(),
            ]);
            $terminal = $this->terminalOf($intent);
            try {
                $this->gateways->for($terminal)->cancelActiveRequest($terminal, $intent->custom_order_id, $intent->amount_cents);
            } catch (CardTerminalException $e) {
                // Best effort: the reconciler still watches for a late approval.
                $intent->update(['last_error' => $this->errorText('cancel: '.$e->getMessage())]);
            }
            // A reading from before this cancel says nothing about the terminal now.
            Cache::forget($this->statusCacheKey($terminal));
            Cache::put($this->afterCancelCacheKey($terminal), true, self::TERMINAL_AFTER_CANCEL_SECONDS);

            return $this->advance($intent);
        });
    }

    /**
     * The door opened: the sale is fulfilled. `sale` mode was charged at the tap,
     * so this only closes the void window; `preauth` mode charges here.
     *
     * A preauth door-close that names its kiosk session ($sessionRef, freezer app 26+)
     * charges nothing here when `payrallel.ai_capture` is on: the hold moves to
     * `awaiting_ai` and the session's AI verdict decides the charge
     * ({@see settleAwaitingAi}). The device is told it succeeded either way — the goods
     * are released, nothing more is the device's to do.
     *
     * @throws DomainException when the attempt is not approved or the amount is wrong
     */
    public function capture(CardPaymentIntent $intent, int $cents, ?string $sessionRef = null): CardPaymentIntent
    {
        return $this->locked($intent, function (CardPaymentIntent $intent) use ($cents, $sessionRef) {
            // The device was silent past the void window (closeUnconfirmed), and now names its session.
            if ($intent->state === CardPaymentIntent::STATE_AWAITING_AI && $intent->session_ref === null && $sessionRef !== null) {
                $intent->update([
                    'session_ref' => $sessionRef,
                    'door_closed_at' => Carbon::now(),
                    'ai_decision' => ['cart_cents' => min($cents, (int) $intent->amount_cents)] + (array) $intent->ai_decision,
                ]);

                return $this->settleAwaitingAiLocked($intent);
            }
            // CAPTURING: a capture was sent and its answer is unknown — never send another.
            if (in_array($intent->state, [CardPaymentIntent::STATE_CAPTURED, CardPaymentIntent::STATE_AWAITING_AI, CardPaymentIntent::STATE_CAPTURING], true)) {
                return $intent;
            }
            if ($intent->state !== CardPaymentIntent::STATE_APPROVED) {
                throw new DomainException("cannot capture an intent in state {$intent->state}");
            }
            if ($cents <= 0 || $cents > $intent->amount_cents) {
                throw new DomainException("capture {$cents}c outside the approved {$intent->amount_cents}c");
            }

            if ($sessionRef !== null && $intent->mode === CardPaymentIntent::MODE_PREAUTH && config('payrallel.ai_capture')) {
                $intent->update([
                    'state' => CardPaymentIntent::STATE_AWAITING_AI,
                    'session_ref' => $sessionRef,
                    'door_closed_at' => Carbon::now(),
                    'ai_decision' => ['cart_cents' => $cents],
                ]);

                return $this->settleAwaitingAiLocked($intent);
            }

            if ($intent->mode === CardPaymentIntent::MODE_PREAUTH) {
                // Throws on failure, after recording it (uncertain → CAPTURING, refused → APPROVED).
                return $this->sendCapture($intent, $cents, 'device', rethrow: true);
            }
            if ($cents !== $intent->amount_cents) {
                // A sale already took the full amount; a smaller "capture" would
                // need a refund, which this API does not have.
                throw new DomainException("sale mode charged {$intent->amount_cents}c; cannot capture {$cents}c");
            }

            $intent->update([
                'state' => CardPaymentIntent::STATE_CAPTURED,
                'captured_cents' => $cents,
                'captured_at' => Carbon::now(),
                'resolved_at' => Carbon::now(),
            ]);

            return $intent;
        });
    }

    /**
     * The door never opened after an approval: give the money back.
     *
     * @throws DomainException when the goods may already be released
     */
    public function void(CardPaymentIntent $intent): CardPaymentIntent
    {
        return $this->locked($intent, function (CardPaymentIntent $intent) {
            switch ($intent->state) {
                case CardPaymentIntent::STATE_VOIDED:
                case CardPaymentIntent::STATE_DECLINED:
                case CardPaymentIntent::STATE_CANCELLED:
                case CardPaymentIntent::STATE_ERROR:
                    return $intent; // no money held — void is a safe no-op
                case CardPaymentIntent::STATE_PENDING:
                case CardPaymentIntent::STATE_PROCESSING:
                case CardPaymentIntent::STATE_CANCELLING:
                    throw new DomainException('not approved yet — cancel it instead');
                case CardPaymentIntent::STATE_CAPTURED:
                    throw new DomainException('already captured: the goods were released');
                case CardPaymentIntent::STATE_AWAITING_AI:
                    throw new DomainException('door closed: the AI verdict decides the charge');
                case CardPaymentIntent::STATE_CAPTURING:
                    throw new DomainException('a capture was sent and its outcome is unknown: the goods were released');
            }

            $window = (int) config('payrallel.device_void_window_minutes', 15);
            if ($intent->approved_at && $intent->approved_at->lt(Carbon::now()->subMinutes($window))) {
                throw new DomainException("approved more than {$window} min ago: the goods are presumed released");
            }

            return $this->voidNow($intent, 'device void');
        });
    }

    /** Terminal readiness for the device's card button, cached briefly per terminal. */
    public function terminalStatus(Vend $vend): ?TerminalStatus
    {
        $terminal = RemoteCardTerminal::activeForVend($vend);

        return $terminal ? $this->statusOf($terminal) : null;
    }

    /**
     * What Payrallel says about one terminal, bound or not (the panel's Check terminal works with the link off).
     * Cached briefly per terminal, so the freezer's poll and mark1's own 30 s check share one provider call;
     * every fresh answer goes into the terminal's online / offline log ({@see TerminalStatusLog}).
     */
    public function statusOf(RemoteCardTerminal $terminal): TerminalStatus
    {
        $cached = Cache::get($this->statusCacheKey($terminal));
        if ($cached instanceof TerminalStatus) {
            return $cached;
        }

        try {
            $status = $this->gateways->for($terminal)->status($terminal);
        } catch (CardTerminalException $e) {
            $status = new TerminalStatus(false, null, ['error' => $e->getMessage()]);
        }
        if ($terminal->last_status_at === null
            || $terminal->last_online !== $status->online
            || $terminal->last_state !== $status->state) {
            $this->events->record('terminal.status', array_filter([
                'online' => $status->online,
                'state' => $status->state,
                'was_online' => $terminal->last_online,
                'was_state' => $terminal->last_state,
                'error' => $status->raw['error'] ?? null,
            ], fn ($v) => $v !== null), $terminal, null, null, $status->online ? 'info' : 'warning');
        }
        $terminal->update([
            'last_online' => $status->online,
            'last_state' => $status->state,
            'last_status_at' => Carbon::now(),
        ]);
        $this->statusLog->record($terminal, $status);
        Cache::put(
            $this->statusCacheKey($terminal),
            $status,
            Cache::has($this->afterCancelCacheKey($terminal))
                ? self::TERMINAL_STATUS_AFTER_CANCEL_CACHE_SECONDS
                : self::TERMINAL_STATUS_CACHE_SECONDS,
        );

        return $status;
    }

    /**
     * Whether this freezer is told what its terminal is doing during a payment
     * (payrallel.prompt_check). Off for an app below the minimum, so an older app causes
     * no extra provider calls.
     */
    public function promptCheckAppliesTo(Vend $vend): bool
    {
        return (bool) config('payrallel.prompt_check')
            && (int) $vend->apk_version_code >= (int) config('payrallel.prompt_check_min_app');
    }

    /**
     * What the terminal is doing while this attempt waits for a tap, for the device's
     * poll: in_payment = its prompt is up. Read from the provider at most every few
     * seconds per terminal; null = unknown (the read failed), never a verdict.
     */
    public function promptTerminalState(Vend $vend, CardPaymentIntent $intent): ?string
    {
        $terminal = RemoteCardTerminal::activeForVend($vend);
        if (! $terminal) {
            return null;
        }

        $connecting = $intent->created_at->diffInSeconds(Carbon::now(), true) <= (int) config('payrallel.prompt_give_up_seconds');
        $every = (int) config($connecting ? 'payrallel.prompt_status_seconds' : 'payrallel.prompt_status_seconds_after');
        if (Cache::add($this->promptReadCacheKey($terminal), 1, max(1, $every))) {
            Cache::forget($this->statusCacheKey($terminal));
        }

        return $this->terminalStatus($vend)?->state;
    }

    /**
     * Scheduled sweep (`card-payments:reconcile`): drives every attempt the
     * device stopped polling to a final answer, voiding approvals nobody will
     * fulfil. Returns the number of intents it touched.
     */
    public function reconcile(): int
    {
        $watch = (int) config('payrallel.late_approval_watch_minutes', 10);
        $ttl = (int) config('payrallel.intent_ttl_seconds', 120);
        $horizon = Carbon::now()->subSeconds($ttl)->subMinutes($watch);
        $touched = 0;

        // lazyById, not each(): the loop changes `state`, the column it filters on, and
        // offset paging would then skip rows.
        CardPaymentIntent::query()
            ->whereIn('state', [...CardPaymentIntent::UNRESOLVED_STATES, CardPaymentIntent::STATE_VOID_FAILED])
            ->lazyById(100)
            ->each(function (CardPaymentIntent $intent) use ($horizon, &$touched) {
                $touched++;
                $this->isolated($intent, function () use ($intent, $horizon) {
                    if ($intent->created_at->lt($horizon)) {
                        $this->locked($intent, fn (CardPaymentIntent $i) => $this->giveUp($i));

                        return;
                    }
                    $this->locked($intent, fn (CardPaymentIntent $i) => $this->advance($i));
                });
            });

        // An approval the device never confirmed, past the void window: the goods are
        // presumed released (approval -> door is immediate), so the money follows them,
        // the same rule in both modes (Brian, 2026-10-01, pre-auth chosen).
        //  - sale: the charge was taken at the tap; just close it as captured.
        //  - preauth: capture the full held amount at the provider. Left alone, the
        //    hold would expire (~a month, per Payrallel) and hand the goods out free.
        //    A failed capture stays approved and is retried every
        //    AUTO_CAPTURE_RETRY_MINUTES.
        $voidWindow = (int) config('payrallel.device_void_window_minutes', 15);
        CardPaymentIntent::query()
            ->where('state', CardPaymentIntent::STATE_APPROVED)
            ->where('approved_at', '<', Carbon::now()->subMinutes($voidWindow))
            ->where(fn ($q) => $q->whereNull('last_queried_at')
                ->orWhere('last_queried_at', '<', Carbon::now()->subMinutes(self::AUTO_CAPTURE_RETRY_MINUTES)))
            ->lazyById(100)
            ->each(function (CardPaymentIntent $intent) use (&$touched) {
                $touched++;
                $this->isolated($intent, fn () => $this->locked($intent, fn (CardPaymentIntent $i) => $this->closeUnconfirmed($i)));
            });

        // A capture written ahead whose answer was never recorded (the run died mid-call): it may
        // have gone through, so it is flagged for a person, never resent. One still in flight
        // holds the lock; by the time the lock is ours it has an answer.
        CardPaymentIntent::query()
            ->where('state', CardPaymentIntent::STATE_CAPTURING)
            ->lazyById(100)
            ->each(function (CardPaymentIntent $intent) use (&$touched) {
                $this->isolated($intent, fn () => $this->locked($intent, function (CardPaymentIntent $i) use (&$touched) {
                    $decision = (array) $i->ai_decision;
                    if ($i->state === CardPaymentIntent::STATE_CAPTURING && isset($decision['inflight'])) {
                        $touched++;
                        $this->chargeUncertain($i, $decision, 'the run stopped before its answer was recorded');
                    }
                }));
            });

        // Holds waiting on their AI verdict: a match is charged as soon as it is in (nothing taken waits
        // for a person since 2026-11-21). Anything else is never settled on its own — a person keys it in (chargeByPerson). A decided charge the provider
        // refused is retried every AUTO_CAPTURE_RETRY_MINUTES (inside settleAwaitingAiLocked).
        CardPaymentIntent::query()
            ->where('state', CardPaymentIntent::STATE_AWAITING_AI)
            ->lazyById(100)
            ->each(function (CardPaymentIntent $intent) use (&$touched) {
                $touched++;
                $this->isolated($intent, fn () => $this->locked($intent, fn (CardPaymentIntent $i) => $this->settleAwaitingAiLocked($i)));
            });

        // Holds waiting on a person: re-read from Payrallel every HELD_RECHECK_MINUTES (Brian, 2026-11-22: "whenever the
        // problem has been cleared off, update accordingly"). A hold released, expired or cancelled at Payrallel (their
        // portal, the bank, the provider's own expiry) closes here too, so AI Recognition stops asking a person for it.
        CardPaymentIntent::query()
            ->where('state', CardPaymentIntent::STATE_AWAITING_AI)
            ->where('created_at', '<', Carbon::now()->subMinutes(self::HELD_RECHECK_MINUTES))
            ->where(fn ($q) => $q->whereNull('last_queried_at')
                ->orWhere('last_queried_at', '<', Carbon::now()->subMinutes(self::HELD_RECHECK_MINUTES)))
            ->lazyById(100)
            ->each(function (CardPaymentIntent $intent) use (&$touched) {
                $touched++;
                $this->isolated($intent, fn () => $this->locked($intent, fn (CardPaymentIntent $i) => $this->recheckHeld($i)));
            });

        $this->settleUnaudited();

        return $touched;
    }

    /**
     * A hold still waiting (AWAITING_AI) as Payrallel sees it now. Released / expired / cancelled there → VOIDED here
     * (nothing charged). Charged there outside ConnectVend → left for a person with a note: the amount charged is
     * not on the hold's record, so it is never guessed. Still approved → unchanged. Caller holds the lock.
     */
    private function recheckHeld(CardPaymentIntent $intent): CardPaymentIntent
    {
        $decision = (array) $intent->ai_decision;
        if ($intent->state !== CardPaymentIntent::STATE_AWAITING_AI
            || isset($decision['action']) || isset($decision['inflight']) || isset($decision['uncertain'])) {
            return $intent; // a charge is decided, in flight or uncertain: its own retry / a person handles it
        }
        $terminal = $this->terminalOf($intent);
        try {
            $txn = $this->gateways->for($terminal)->query($terminal, $intent->custom_order_id);
        } catch (CardTerminalException $e) {
            $intent->fill(['last_queried_at' => Carbon::now(), 'query_count' => $intent->query_count + 1]);
            $this->saveKeepingUpdatedAt($intent);

            return $intent;
        }
        $said = strtolower((string) ($txn->providerStatus ?? ''));
        $intent->fill([
            'provider_status' => $txn->providerStatus ?? $intent->provider_status,
            'last_response' => $txn->raw,
            'query_count' => $intent->query_count + 1,
            'last_queried_at' => Carbon::now(),
        ]);
        if ($txn->status === TerminalTransaction::VOIDED || in_array($said, self::RELEASED_AT_PROVIDER, true)) {
            $this->events->record('provider.released_outside', ['provider_status' => $said, 'hold_cents' => $intent->amount_cents],
                $intent->terminal, $intent->custom_order_id, null, 'warning');
            Log::warning('Card hold released at Payrallel — closed here too', $this->logContext($intent));

            return $this->finish($intent, CardPaymentIntent::STATE_VOIDED, [
                'voided_at' => Carbon::now(),
                'last_error' => 'released at Payrallel ('.($said ?: 'voided').'), outside ConnectVend',
            ]);
        }
        if (in_array($said, self::CHARGED_AT_PROVIDER, true)) {
            $intent->last_error = 'charged at Payrallel outside ConnectVend ('.$said.'): check the amount in their portal';
            $this->events->record('provider.charged_outside', ['provider_status' => $said], $intent->terminal, $intent->custom_order_id, null, 'warning');
        }
        $this->saveKeepingUpdatedAt($intent);

        return $intent;
    }

    /**
     * A re-read saves what Payrallel said without moving `updated_at`. A hold the device never
     * confirmed has no `door_closed_at`, so {@see personNeededBecause} counts its 30 minutes from
     * `updated_at`; a re-read every 15 minutes kept resetting that clock, and the hold never reached
     * a person (intent 337, 2026-11-22).
     */
    private function saveKeepingUpdatedAt(CardPaymentIntent $intent): void
    {
        $intent->timestamps = false;
        try {
            $intent->save();
        } finally {
            $intent->timestamps = true;
        }
    }

    /**
     * Sales still held for an audit whose charge is already decided. The TRADE and the verdict
     * travel separately: a freezer that was offline uploads its sale long after its hold was
     * charged, and the write that settles a sale can fail on its own
     * ({@see settleSale}). Either way the row would sit PENDING — out of every sales figure —
     * with nothing left to wait for.
     *
     * Driven from the intents (a small table), never from a scan of vend_transactions, and
     * bounded to charges resolved in the last AUDIT_SETTLE_LOOKBACK_HOURS. FreezerSaleAudit::settle
     * only touches a sale that is still held, so a re-run of an already-settled charge does
     * nothing.
     */
    private function settleUnaudited(): void
    {
        $decided = CardPaymentIntent::query()
            ->whereIn('state', [CardPaymentIntent::STATE_CAPTURED, CardPaymentIntent::STATE_VOIDED])
            ->whereNotNull('session_ref')
            ->where('resolved_at', '>=', Carbon::now()->subHours(self::AUDIT_SETTLE_LOOKBACK_HOURS))
            ->get(); // whole rows: a handful at most, and settling reads the intent freely

        if ($decided->isEmpty()) {
            return;
        }

        // Almost every run has nothing to do, so ask once which of these sessions still has a
        // held sale rather than looking each one up in turn.
        $waiting = VendTransaction::withoutGlobalScopes()
            ->awaitingAudit()
            ->whereIn('vend_id', $decided->pluck('vend_id')->filter()->unique()->all())
            ->whereIn(DB::raw("vend_transactions.vend_transaction_json->>'$.SFREF'"), $decided->pluck('session_ref')->unique()->all())
            ->pluck(DB::raw("vend_transactions.vend_transaction_json->>'$.SFREF'"))
            ->all();

        if ($waiting === []) {
            return;
        }

        $decided->whereIn('session_ref', $waiting)->each(fn (CardPaymentIntent $intent) => $this->isolated(
            $intent,
            fn () => $this->audit->settle(
                $intent,
                (int) $intent->captured_cents,
                (string) (((array) $intent->ai_decision)['reason'] ?? 'charge decided'),
            ),
        ));
    }

    /**
     * Settles a hold whose door has closed once the kiosk session's AI verdict in
     * smart_freezer_recognitions is a match (charged) ({@see AiCaptureDecision}; nothing taken waits
     * for a person since 2026-11-21). Anything else is never settled on its own (Brian, 2026-11-04; no
     * verdict: 2026-10-10, no 72 h backstop any more) — a person keys in the charge ({@see chargeByPerson}). A charge is always ONE capture: above the
     * hold too, since Payrallel increments the authorisation on their backend (Brian, 2026-10-04); if
     * they refuse that increase, the hold itself is captured and the rest recorded in `owed_cents`.
     * The 08:30 health email lists every waiting hold: an uncaptured hold expires (~a month) and
     * gives the goods away.
     *
     * The decision is made ONCE and kept on the intent (`ai_decision`). The capture is written
     * ahead (`inflight`): an answer that never came (timeout, 5xx, a run that died) is never
     * resent — it is flagged for a person ({@see resolveUncertainCharge}). A refusal (4xx) of
     * the hold's own amount is retried every AUTO_CAPTURE_RETRY_MINUTES.
     */
    public function settleAwaitingAi(CardPaymentIntent $intent): CardPaymentIntent
    {
        return $this->locked($intent, fn (CardPaymentIntent $i) => $this->settleAwaitingAiLocked($i));
    }

    /** Caller holds the lock. */
    private function settleAwaitingAiLocked(CardPaymentIntent $intent): CardPaymentIntent
    {
        if ($intent->state !== CardPaymentIntent::STATE_AWAITING_AI) {
            return $intent;
        }
        $decision = (array) $intent->ai_decision;
        $cart = (int) ($decision['cart_cents'] ?? $intent->amount_cents);

        if (isset($decision['uncertain'])) {
            return $intent; // a charge that may have gone through: a person decides (resolveUncertainCharge)
        }
        if (isset($decision['inflight'])) {
            // A run died between sending a charge and recording its answer.
            return $this->chargeUncertain($intent, $decision, 'the sweep stopped before its answer was recorded');
        }
        if (isset($decision['action'])) {
            if ($intent->last_queried_at && $intent->last_queried_at->gt(Carbon::now()->subMinutes(self::AUTO_CAPTURE_RETRY_MINUTES))) {
                return $intent; // a refused charge, retried on the next window
            }
        } else {
            $decided = $this->decideForAi($intent, $cart);
            if ($decided === null || $decided[0]->action === AiCaptureDecision::PERSON) {
                return $intent; // no verdict, or one that cannot decide: it waits for a person
            }
            [$made, $recognitionId] = $decided;
            $decision = ['cart_cents' => $cart] + $made->toArray() + [
                'recognition_id' => $recognitionId,
                'decided_at' => Carbon::now()->toIso8601String(),
            ];
            $intent->update(['ai_decision' => $decision]);
            $this->events->record('ai.decision', ['cart_cents' => $cart] + $made->toArray() + array_filter([
                'recognition_id' => $recognitionId,
                'session_ref' => $intent->session_ref,
            ]), $intent->terminal, $intent->custom_order_id, null, $made->fallbackCents !== null ? 'warning' : 'info');
        }

        $terminal = $this->terminalOf($intent);
        if ($decision['action'] === AiCaptureDecision::VOID) {
            try {
                $this->gateways->for($terminal)->void($terminal, $intent->custom_order_id);
            } catch (CardTerminalException $e) {
                return $this->chargeRefused($intent, 'ai void', $e);
            }

            $voided = $this->finish($intent, CardPaymentIntent::STATE_VOIDED, ['voided_at' => Carbon::now(), 'last_error' => null]);
            // A person released the hold: no money was collected, so the sale stops being one.
            $this->settleSale($voided, 0, (string) ($decision['reason'] ?? 'hold released'));

            return $voided;
        }

        $cents = (int) ($decision['capture_cents'] ?? $cart);
        $decision['inflight'] = $cents;
        $intent->update(['ai_decision' => $decision]);
        try {
            $captureTxnId = $this->gateways->for($terminal)->capture($terminal, $intent->custom_order_id, $cents);
        } catch (CardTerminalException $e) {
            if ($e->mayHaveReachedTerminal) {
                return $this->chargeUncertain($intent, $decision, $e->getMessage());
            }
            unset($decision['inflight']);
            $fallback = isset($decision['fallback_cents']) ? (int) $decision['fallback_cents'] : null;
            // Only a real "no" (a 4xx that is not 408/409/423/425/429) is Payrallel declining the
            // increase. A rate limit or a connect failure decided nothing: retried at the full amount.
            if ($fallback !== null && $cents > $fallback && $e->isDefiniteRefusal()) {
                // Payrallel would not raise the authorisation: take the hold, record the rest.
                $decision['increment_refused'] = $this->errorText($e->getMessage());
                $decision['capture_cents'] = $fallback;
                $intent->update(['ai_decision' => $decision, 'owed_cents' => $cents - $fallback, 'last_queried_at' => null]);
                $this->events->record('ai.increment_refused', ['judged_cents' => $cents, 'fallback_cents' => $fallback, 'error' => $e->getMessage()],
                    $intent->terminal, $intent->custom_order_id, null, 'warning');
                Log::warning('Card auth increment refused — capturing the hold', $this->logContext($intent) + ['error' => $e->getMessage()]);

                return $this->settleAwaitingAiLocked($intent);
            }
            $intent->ai_decision = $decision;

            return $this->chargeRefused($intent, 'ai capture', $e);
        }
        unset($decision['inflight']);

        return $this->captured($intent, $decision, $cents, $captureTxnId);
    }

    /** The decided capture went through. Caller holds the lock. */
    private function captured(CardPaymentIntent $intent, array $decision, int $cents, ?string $captureTxnId = null): CardPaymentIntent
    {
        $captured = $this->finish($intent, CardPaymentIntent::STATE_CAPTURED, [
            'ai_decision' => $decision,
            'captured_cents' => $cents,
            'capture_txn_id' => $captureTxnId,
            'captured_at' => Carbon::now(),
            'last_error' => null,
            'last_queried_at' => null,
        ]);

        // Only now: what was charged becomes the sale's amount and the sale starts counting,
        // where until this point it was held out of every sales figure (FreezerSaleAudit).
        $this->settleSale($captured, $cents, (string) ($decision['reason'] ?? 'charge decided'));

        return $captured;
    }

    /**
     * Put the charged amount onto the sale behind a decided charge. Deliberately never throws:
     * the money is already taken and recorded by the time this runs, and losing that record over
     * a failed secondary write would have the next sweep treat a completed charge as one of
     * unknown outcome. A sale left behind is picked up by settleUnaudited() on a later sweep.
     */
    private function settleSale(CardPaymentIntent $intent, int $cents, string $reason): void
    {
        try {
            $this->audit->settle($intent, $cents, $reason);
        } catch (\Throwable $e) {
            report($e);
            Log::error('Card charge recorded but its sale was not settled', $this->logContext($intent) + [
                'cents' => $cents, 'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * A charge whose outcome is unknown (timeout, 5xx, or a run that died mid-call): it is never
     * resent. The intent stays where it is (`awaiting_ai`, or `capturing` for a device / reconciler
     * capture), flagged, until a person checks Payrallel and calls {@see resolveUncertainCharge}.
     */
    private function chargeUncertain(CardPaymentIntent $intent, array $decision, string $why): CardPaymentIntent
    {
        $decision['uncertain'] = (int) $decision['inflight'];
        unset($decision['inflight']);
        $intent->fill([
            'ai_decision' => $decision,
            'last_error' => $this->errorText("charge of {$decision['uncertain']}c may have gone through — not resent; check Payrallel ({$why})"),
            'last_queried_at' => Carbon::now(),
        ])->save();
        Log::error('Card charge outcome unknown — held for a person', $this->logContext($intent) + ['cents' => $decision['uncertain'], 'why' => $why]);

        return $intent;
    }

    /**
     * A person checked Payrallel for a flagged charge: $charged = it went through (the intent is
     * captured at that amount), false = it did not (the same capture is sent again now). Covers
     * both paths: an AI-decided charge (`awaiting_ai`) and a device / reconciler capture
     * (`capturing`).
     *
     * @throws DomainException when the intent has no flagged charge
     */
    public function resolveUncertainCharge(CardPaymentIntent $intent, bool $charged): CardPaymentIntent
    {
        return $this->locked($intent, function (CardPaymentIntent $intent) use ($charged) {
            $decision = (array) $intent->ai_decision;
            // Under the lock an `inflight` capture is no longer in flight: its run died.
            $flagged = $decision['uncertain'] ?? ($intent->state === CardPaymentIntent::STATE_CAPTURING ? ($decision['inflight'] ?? null) : null);
            if ($flagged === null || ! in_array($intent->state, [CardPaymentIntent::STATE_AWAITING_AI, CardPaymentIntent::STATE_CAPTURING], true)) {
                throw new DomainException('no charge of uncertain outcome on this intent');
            }
            $cents = (int) $flagged;
            unset($decision['uncertain'], $decision['inflight']);
            $this->events->record('charge.resolved', ['cents' => $cents, 'charged' => $charged, 'state' => $intent->state],
                $intent->terminal, $intent->custom_order_id, null, 'warning');

            if ($intent->state === CardPaymentIntent::STATE_CAPTURING) {
                $by = (string) ($decision['by'] ?? 'reconciler');

                return $charged
                    ? $this->finish($intent, CardPaymentIntent::STATE_CAPTURED, [
                        'ai_decision' => null, 'captured_cents' => $cents, 'captured_at' => Carbon::now(),
                        'last_error' => null, 'last_queried_at' => null,
                    ])
                    : $this->sendCapture($intent, $cents, $by); // sends the same capture again
            }

            if ($charged) {
                return $this->captured($intent, $decision, $cents);
            }
            $intent->update(['ai_decision' => $decision, 'last_error' => null, 'last_queried_at' => null]);

            return $this->settleAwaitingAiLocked($intent); // sends the same capture again
        });
    }

    /**
     * Is this hold waiting for a person? The AI answered its session (a callback came) without a
     * verdict, and nothing has been decided or sent yet. Such a hold is never charged on its own.
     */
    public function awaitsPerson(CardPaymentIntent $intent): bool
    {
        return $this->personNeededBecause($intent) !== null;
    }

    /** The AI answered this hold's session (a callback came) without a verdict. */
    public const PERSON_AI_NO_VERDICT = 'ai_no_verdict';

    /** The AI never answered, `ai_person_after_minutes` after the door closed. */
    public const PERSON_AI_NO_ANSWER = 'ai_no_answer';

    /** A verdict is in, but the AI cannot judge the session ({@see AiCaptureDecision::PERSON}). */
    public const PERSON_AI_UNSURE = 'ai_unsure';

    /** The AI's count differs from what was paid; it is only a suggestion ({@see personSuggestedCents}). */
    public const PERSON_AI_MISMATCH = 'ai_mismatch';

    /**
     * A camera dropped while the door was open, so no AI saw the whole visit ({@see CameraDropInSession};
     * Brian, 2026-11-29): whatever any AI says, a person decides, and at once — there is nothing to wait for.
     */
    public const PERSON_VIDEO_INCOMPLETE = 'video_incomplete';

    /**
     * A person counted the session on Adjust Qty while the AI still had time to answer (Brian,
     * 2026-11-21): their count is final, so the hold is charged now and a later verdict changes nothing.
     * Never returned by personNeededBecause — nothing waits for a person here.
     */
    public const PERSON_BEFORE_AI = 'before_ai';

    /** The words for a PERSON_AI_* reason, in the health email and on a keyed-in charge. */
    public static function personReasonText(string $because): string
    {
        return match ($because) {
            self::PERSON_BEFORE_AI => 'counted by a person before the AI answered',
            self::PERSON_AI_NO_ANSWER => 'the AI never answered',
            self::PERSON_AI_UNSURE => 'the AI could not judge',
            self::PERSON_AI_MISMATCH => 'the AI count differs from what was paid',
            self::PERSON_VIDEO_INCOMPLETE => 'a camera dropped while the door was open, so the video is incomplete',
            default => 'the AI gave no verdict',
        };
    }

    /**
     * Still waiting and nothing decided: no charge or release chosen (by the AI or a person), none in
     * flight and none that may have gone through. Only then may a person's count settle it.
     */
    public function undecided(CardPaymentIntent $intent): bool
    {
        $decision = (array) $intent->ai_decision;

        return $intent->state === CardPaymentIntent::STATE_AWAITING_AI
            && ! isset($decision['action']) && ! isset($decision['uncertain']) && ! isset($decision['inflight']);
    }

    /**
     * Why this hold is waiting for a person (a PERSON_AI_* reason), or null when it is not: decided
     * or sent already, a verdict that decides is in (the sweep charges it), or the AI still has
     * time to answer.
     */
    public function personNeededBecause(CardPaymentIntent $intent): ?string
    {
        $decision = (array) $intent->ai_decision;
        if (! $this->undecided($intent)) {
            return null;
        }
        if ($this->cameraDrop($intent) !== null) {
            return self::PERSON_VIDEO_INCOMPLETE;
        }
        $answers = $intent->session_ref === null ? collect() : SmartFreezerRecognition::query()
            ->where('vend_id', $intent->vend_id)
            ->where('session_ref', $intent->session_ref)
            // A door try that never opened (app 54+) answered about a shut lid, not this sale.
            ->where('status', '!=', SmartFreezerRecognition::STATUS_SKIPPED)
            ->where(fn ($q) => $q->whereNotNull('order_status')->orWhereNotNull('verdict'))
            ->get(['id', 'verdict']);
        if ($answers->contains(fn (SmartFreezerRecognition $r) => $r->verdict !== null)) {
            $decided = $this->decideForAi($intent, (int) ($decision['cart_cents'] ?? $intent->amount_cents));
            if ($decided === null || $decided[0]->action !== AiCaptureDecision::PERSON) {
                return null;
            }

            return $decided[0]->judgedCents !== null ? self::PERSON_AI_MISMATCH : self::PERSON_AI_UNSURE;
        }
        if ($answers->isNotEmpty()) {
            return self::PERSON_AI_NO_VERDICT;
        }
        $closed = $intent->door_closed_at ?? $intent->updated_at;
        $grace = (int) config('payrallel.ai_person_after_minutes', 30);

        return $closed && $closed->lte(Carbon::now()->subMinutes($grace)) ? self::PERSON_AI_NO_ANSWER : null;
    }

    /** What the AI's count comes to on a hold waiting for a person over a mismatch, else null. */
    public function personSuggestedCents(CardPaymentIntent $intent): ?int
    {
        if ($this->personNeededBecause($intent) !== self::PERSON_AI_MISMATCH) {
            return null;
        }

        return $this->decideForAi($intent, (int) (((array) $intent->ai_decision)['cart_cents'] ?? $intent->amount_cents))[0]->judgedCents;
    }

    /**
     * A person keyed in the final charge for a hold the AI could not decide (AI Recognition page,
     * Brian, 2026-10-09). 0 releases the hold; above the hold is ONE capture Payrallel raises the
     * authorisation for, with the hold as the fallback — the same execution as a matched charge, so
     * the written-ahead capture, the never-resend rule and the 4xx retry all apply. Charging exactly
     * the AI's count makes the sale's basket follow it; any other amount leaves the basket alone,
     * unless the person gave their own count (FreezerSaleCorrection), which the basket then follows.
     *
     * @param  array<int, int>|null  $basket  what the person says left the cabinet
     * @param  array<int, int>  $unitPrices  the prices that count was valued at
     * @param  bool  $beforeAi  a person's count (Adjust Qty) may also settle a hold the AI has not
     *                          decided yet, a matching verdict the sweep has not sent included: the
     *                          person's count is final (Brian, 2026-11-21). Key in charge never passes it.
     *
     * @throws DomainException when the hold is not (or no longer) waiting for a person
     */
    public function chargeByPerson(CardPaymentIntent $intent, int $cents, User $by, ?array $basket = null, array $unitPrices = [], bool $beforeAi = false): CardPaymentIntent
    {
        if ($cents < 0) {
            throw new DomainException('the charge cannot be negative');
        }

        return $this->locked($intent, function (CardPaymentIntent $intent) use ($cents, $by, $basket, $unitPrices, $beforeAi) {
            $because = $this->personNeededBecause($intent);
            if ($because === null && $beforeAi && $this->undecided($intent)) {
                $because = self::PERSON_BEFORE_AI;
            }
            if ($because === null) {
                throw new DomainException('this hold is no longer waiting for a person — reload the page');
            }
            $why = self::personReasonText($because);
            $hold = (int) $intent->amount_cents;
            $cart = (int) (((array) $intent->ai_decision)['cart_cents'] ?? $hold);
            [$made, $recognitionId] = $this->decideForAi($intent, $cart) ?? [null, null];
            $decision = [
                'cart_cents' => $cart,
                'action' => $cents === 0 ? AiCaptureDecision::VOID : AiCaptureDecision::CAPTURE,
                'capture_cents' => $cents,
                'fallback_cents' => $cents > $hold ? $hold : null,
                'judged_cents' => $cents,
                'reason' => $cents === 0
                    ? "Released by {$by->name} on AI Recognition ({$why})"
                    : "Keyed in by {$by->name} on AI Recognition ({$why})".($cents > $hold ? ' — above the hold: one capture with auth increment' : ''),
                'basket' => $basket ?? ($made?->judgedCents === $cents ? $made->basket : null),
                'unit_prices' => $unitPrices ?: null,
                'recognition_id' => $recognitionId,
                'by_person' => ['user_id' => $by->id, 'name' => $by->name],
                'decided_at' => Carbon::now()->toIso8601String(),
            ];
            $intent->update(['ai_decision' => $decision, 'last_error' => null, 'last_queried_at' => null]);
            $this->events->record('ai.person_decision', ['cart_cents' => $cart, 'hold_cents' => $hold, 'capture_cents' => $cents, 'user_id' => $by->id, 'user' => $by->name],
                $intent->terminal, $intent->custom_order_id, null, 'warning');

            return $this->settleAwaitingAiLocked($intent);
        });
    }

    /**
     * A person corrected a settled sale (FreezerSaleCorrection): what the count is worth above what
     * was collected is owed, since a T05 charge cannot be topped up. Caller holds the lock.
     */
    public function noteCorrection(CardPaymentIntent $intent, int $valueCents, User $by): void
    {
        $collected = (int) $intent->captured_cents - (int) $intent->refunded_cents;
        $owed = max(0, $valueCents - $collected);
        $intent->update(['owed_cents' => $owed > 0 ? $owed : null]);
        $this->events->record('ai.person_correction', ['value_cents' => $valueCents, 'collected_cents' => $collected, 'owed_cents' => $owed, 'user_id' => $by->id, 'user' => $by->name],
            $intent->terminal, $intent->custom_order_id, null, 'warning');
    }

    /** A provider refusal while settling: keep the decision, retry in AUTO_CAPTURE_RETRY_MINUTES. */
    private function chargeRefused(CardPaymentIntent $intent, string $what, CardTerminalException $e): CardPaymentIntent
    {
        $intent->fill([
            'last_error' => $this->errorText("{$what}: ".$e->getMessage()),
            'last_queried_at' => Carbon::now(),
        ])->save();
        Log::error('Card charge after AI verdict failed — retrying', $this->logContext($intent) + ['what' => $what, 'error' => $e->getMessage()]);

        return $intent;
    }

    /**
     * The session's verdict as a decision ({@see AiCaptureDecision::PERSON} unless it charges),
     * or null to keep waiting (for the AI, then a person).
     *
     * @return array{0: AiCaptureDecision, 1: int|null}|null
     */
    private function decideForAi(CardPaymentIntent $intent, int $cart): ?array
    {
        $recognitions = $intent->session_ref === null ? collect() : SmartFreezerRecognition::query()
            ->where('vend_id', $intent->vend_id)
            ->where('session_ref', $intent->session_ref)
            ->where('status', '!=', SmartFreezerRecognition::STATUS_SKIPPED)
            ->whereNotNull('verdict')
            ->orderBy('id')
            ->get();

        if ($recognitions->isNotEmpty()) {
            $recognition = $recognitions->first();
            $sale = $recognition->vend_transaction_id
                ? VendTransaction::withoutGlobalScopes()->find($recognition->vend_transaction_id)
                : null;

            // Only an answer that is unambiguously about THIS card sale may charge or suggest;
            // anything else waits for a person with no suggestion (Brian, 2026-11-03).
            $drop = $this->cameraDrop($intent);
            $doubt = match (true) {
                // The video stops where the camera dropped, so even a match may have missed what was taken after it.
                $drop !== null => "camera {$drop['camera']} dropped while the door was open: the video is incomplete",
                $recognitions->count() > 1 => 'several AI results for one session',
                // Route A: our own AI decided it but was unsigned, unsure or asked for a person (OwnAiJudge).
                $recognition->judgedByOwnAi() && $recognition->judge_note !== null => $recognition->judge_note,
                $recognition->callback_verified !== true => 'the AI result is not signature-verified',
                $sale === null => 'the AI result names no sale',
                ! $this->isCardSale($sale) => 'the session\'s sale was not paid by card',
                (int) $sale->amount !== $cart => "the sale ({$sale->amount}c) is not this hold's cart ({$cart}c)",
                default => null,
            };
            if ($doubt !== null) {
                return [AiCaptureDecision::person($doubt), $recognition->id];
            }

            $lines = (array) $recognition->verdict_lines;
            $productIds = array_values(array_filter(array_map(fn ($l) => (int) ($l['product_id'] ?? 0), $lines)));

            $decision = AiCaptureDecision::decide(
                $intent->amount_cents,
                $cart,
                $recognition->verdict,
                $lines,
                $this->sales->paidUnitPrices($sale),
                // Testing Mode: every unit at the test price, an extra of another SKU included.
                FreezerTestSale::is($sale)
                    ? array_fill_keys($productIds, FreezerTestSale::UNIT_PRICE_CENTS)
                    : $this->shelfPrices($intent->vend_id, $productIds, $intent->door_closed_at ?? $intent->created_at),
            );

            return [$this->lessCashBack($decision, $sale), $recognition->id];
        }

        // No verdict: never charged on its own (Brian, 2026-10-09 for an answer without a verdict,
        // 2026-10-10 for a session the AI never answered — the 72 h cart backstop is gone). The
        // hold stays open until a person keys in the charge (chargeByPerson).
        return null;
    }

    /**
     * A camera drop inside this hold's door session ({@see CameraDropInSession}), else null.
     *
     * @return array{camera: int, at: \Illuminate\Support\Carbon, text: string}|null
     */
    private function cameraDrop(CardPaymentIntent $intent): ?array
    {
        return $intent->session_ref === null ? null
            : app(CameraDropInSession::class)->find($intent->vend_id, $intent->session_ref, $intent->door_closed_at);
    }

    /**
     * A person's suggestion values what the AI saw at item prices, before any Cash Back. The customer keyed in a code on
     * this order (freezer 71+, `meta_json.cash_back.spent`), so the hold is the cart less that code: the suggestion
     * takes it off too, or a person charging "what the AI saw" would charge the code back (Brian 2026-12-16). A match
     * already captures the hold and needs nothing.
     */
    private function lessCashBack(AiCaptureDecision $decision, VendTransaction $sale): AiCaptureDecision
    {
        $spent = ((array) $sale->meta_json)['cash_back']['spent'] ?? null;
        $used = is_array($spent) && in_array($spent['outcome'] ?? null, ['redeemed', 'partly_restored'], true)
            ? max(0, (int) ($spent['used'] ?? 0)) : 0;
        if ($used === 0 || $decision->action !== AiCaptureDecision::PERSON || ! $decision->judgedCents) {
            return $decision;
        }

        return AiCaptureDecision::person(
            $decision->reason.sprintf(' (less Cash Back $%s)', number_format($used / 100, 2)),
            max(0, $decision->judgedCents - $used),
            $decision->basket,
        );
    }

    /** A freezer TRADE says how it was paid: TXN_SRC 1 = card (Mark1SaleUploader.TXN_SRC_CARD). */
    private function isCardSale(VendTransaction $sale): bool
    {
        $frame = $sale->vend_transaction_json;
        if (is_string($frame)) {
            $frame = json_decode($frame, true);
        }

        return (int) (((array) $frame)['TXN_SRC'] ?? -1) === 1;
    }

    /**
     * The machine's price for each product at the door session (vend_channels.amount, cents — on a
     * freezer the server price per SKU), or the Happy Hour price where a slot for that SKU covered
     * that moment: the customer saw the promo price on screen.
     *
     * @param  list<int>  $productIds
     * @return array<int, int>
     */
    public function shelfPrices(int $vendId, array $productIds, ?\DateTimeInterface $at = null): array
    {
        if ($productIds === []) {
            return [];
        }

        $promo = $at ? HappyHourPricing::promoPricesAt($vendId, $productIds, \Illuminate\Support\Carbon::instance($at)) : [];

        return $promo + DB::table('vend_channels')
            ->where('vend_id', $vendId)
            ->whereIn('product_id', $productIds)
            ->where('amount', '>', 0)
            ->orderBy('id')
            ->pluck('amount', 'product_id')
            ->map(fn ($cents) => (int) $cents)
            ->all();
    }

    /**
     * One intent's failure (a lock timeout, bad data, a DB error) is reported and skipped: it must
     * never stop the sweep for every other hold — a hold left unswept expires and gives the goods away.
     */
    private function isolated(CardPaymentIntent $intent, callable $work): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            report($e);
            Log::error('Card reconcile skipped an intent', $this->logContext($intent) + ['error' => $e->getMessage()]);
        }
    }

    /** Captures an approval the device never confirmed. Caller holds the lock. */
    private function closeUnconfirmed(CardPaymentIntent $intent): CardPaymentIntent
    {
        if ($intent->state !== CardPaymentIntent::STATE_APPROVED) {
            return $intent; // the device confirmed or voided it meanwhile
        }
        // The door may never have opened, and no AI has seen it, so it is not one of the outcomes that
        // settle on their own (Brian, 2026-11-04): the hold waits for a person, or for the device's
        // late door close to name its session.
        if ($intent->mode === CardPaymentIntent::MODE_PREAUTH && config('payrallel.ai_capture')) {
            $intent->update(['state' => CardPaymentIntent::STATE_AWAITING_AI, 'ai_decision' => ['cart_cents' => (int) $intent->amount_cents]]);
            $this->events->record('ai.unconfirmed_hold', ['hold_cents' => $intent->amount_cents], $intent->terminal, $intent->custom_order_id, null, 'warning');
            Log::warning('Card hold unconfirmed by the device — waiting for a person', $this->logContext($intent));

            return $intent;
        }
        if ($intent->mode === CardPaymentIntent::MODE_PREAUTH) {
            $intent = $this->sendCapture($intent, $intent->amount_cents, 'reconciler');
            if ($intent->state !== CardPaymentIntent::STATE_CAPTURED) {
                return $intent; // refused (retried in AUTO_CAPTURE_RETRY_MINUTES) or uncertain (a person decides)
            }
        }
        $intent->update([
            'state' => CardPaymentIntent::STATE_CAPTURED,
            'captured_cents' => $intent->amount_cents,
            'captured_at' => Carbon::now(),
            'resolved_at' => Carbon::now(),
            'last_error' => 'captured by reconciler: device never confirmed the door',
        ]);
        Log::warning('Card payment captured without device confirmation', $this->logContext($intent));

        return $intent;
    }

    /**
     * Sends a capture that is not AI-decided (the device's door-closed capture, or the reconciler's
     * capture of an unconfirmed hold), written ahead: the intent is CAPTURING with the cents
     * `inflight` before the call, so a run that dies mid-call leaves a flag, never a resend.
     *  - success → CAPTURED;
     *  - timeout / 5xx (may have reached Payrallel) → stays CAPTURING, flagged `uncertain`;
     *  - an explicit refusal / no connection → back to APPROVED, nothing was charged, retried.
     * Caller holds the lock. $rethrow: the device is told it failed (its retry then sees CAPTURING
     * or APPROVED, never a second capture of an uncertain one).
     */
    private function sendCapture(CardPaymentIntent $intent, int $cents, string $by, bool $rethrow = false): CardPaymentIntent
    {
        $decision = ['inflight' => $cents, 'by' => $by, 'sent_at' => Carbon::now()->toIso8601String()];
        $intent->update(['state' => CardPaymentIntent::STATE_CAPTURING, 'ai_decision' => $decision]);
        $terminal = $this->terminalOf($intent);
        try {
            $captureTxnId = $this->gateways->for($terminal)->capture($terminal, $intent->custom_order_id, $cents);
        } catch (CardTerminalException $e) {
            if ($e->mayHaveReachedTerminal) {
                $this->chargeUncertain($intent, $decision, "{$by} capture: ".$e->getMessage());
            } else {
                $intent->update([
                    'state' => CardPaymentIntent::STATE_APPROVED,
                    'ai_decision' => null,
                    'last_error' => $this->errorText("{$by} capture: ".$e->getMessage()),
                    'last_queried_at' => Carbon::now(),
                ]);
                Log::error('Card capture refused — retrying', $this->logContext($intent) + ['by' => $by, 'error' => $e->getMessage()]);
            }
            if ($rethrow) {
                throw $e;
            }

            return $intent;
        }

        return $this->finish($intent, CardPaymentIntent::STATE_CAPTURED, [
            'ai_decision' => null,
            'captured_cents' => $cents,
            'capture_txn_id' => $captureTxnId,
            'captured_at' => Carbon::now(),
            'last_error' => null,
        ]);
    }

    /** One provider query, and the state change it implies. Caller holds the lock. */
    private function advance(CardPaymentIntent $intent): CardPaymentIntent
    {
        if (! $intent->isUnresolved() && $intent->state !== CardPaymentIntent::STATE_VOID_FAILED) {
            return $intent;
        }
        $terminal = $this->terminalOf($intent);
        $gateway = $this->gateways->for($terminal);

        try {
            $txn = $gateway->query($terminal, $intent->custom_order_id);
        } catch (CardTerminalException $e) {
            $intent->update([
                'last_error' => $this->errorText('query: '.$e->getMessage()),
                'query_count' => $intent->query_count + 1,
                'last_queried_at' => Carbon::now(),
            ]);

            return $this->expireIfStale($intent);
        }

        $intent->fill([
            'provider_status' => $txn->providerStatus ?? $txn->status,
            'provider_txn_id' => $txn->providerTxnId ?? $intent->provider_txn_id,
            'payment_method' => $txn->paymentMethod ?? $intent->payment_method,
            'last_response' => $txn->raw,
            'query_count' => $intent->query_count + 1,
            'last_queried_at' => Carbon::now(),
        ]);

        if ($intent->state === CardPaymentIntent::STATE_VOID_FAILED) {
            if ($txn->status === TerminalTransaction::VOIDED) {
                return $this->finish($intent, CardPaymentIntent::STATE_VOIDED, ['voided_at' => Carbon::now()]);
            }
            $intent->save();

            return $txn->isApproved() ? $this->voidNow($intent, 'retry of failed void') : $intent;
        }

        if ($txn->isApproved()) {
            $intent->fill(['approved_at' => $intent->approved_at ?? Carbon::now()]);
            if ($intent->state === CardPaymentIntent::STATE_CANCELLING) {
                $intent->save();

                return $this->voidNow($intent, 'approved after cancel');
            }
            $intent->state = CardPaymentIntent::STATE_APPROVED;
            $intent->save();
            Log::info('Card payment approved', $this->logContext($intent));

            return $intent;
        }

        if ($txn->isFailed() || $txn->status === TerminalTransaction::VOIDED) {
            return $this->finish($intent, $intent->state === CardPaymentIntent::STATE_CANCELLING
                ? CardPaymentIntent::STATE_CANCELLED
                : CardPaymentIntent::STATE_DECLINED);
        }

        $intent->save();

        return $this->expireIfStale($intent);
    }

    /** An attempt past its TTL gets its terminal screen cleared and is watched for a late tap. */
    private function expireIfStale(CardPaymentIntent $intent): CardPaymentIntent
    {
        $ttl = (int) config('payrallel.intent_ttl_seconds', 120);
        if (! in_array($intent->state, [CardPaymentIntent::STATE_PENDING, CardPaymentIntent::STATE_PROCESSING], true)
            || $intent->created_at->gt(Carbon::now()->subSeconds($ttl))) {
            return $intent;
        }

        $intent->update([
            'state' => CardPaymentIntent::STATE_CANCELLING,
            'cancel_requested_at' => Carbon::now(),
            'last_error' => $this->errorText('expired after '.$ttl.'s'),
        ]);
        $terminal = $this->terminalOf($intent);
        try {
            $this->gateways->for($terminal)->cancelActiveRequest($terminal, $intent->custom_order_id, $intent->amount_cents);
        } catch (CardTerminalException $e) {
            // The reconciler keeps watching either way.
        }

        return $intent;
    }

    /** Past the late-approval watch: one last look, then stop watching. */
    private function giveUp(CardPaymentIntent $intent): CardPaymentIntent
    {
        $intent = $this->advance($intent);
        if ($intent->isUnresolved()) {
            Log::warning('Card attempt unresolved after the watch window — closed as cancelled', $this->logContext($intent));

            return $this->finish($intent, CardPaymentIntent::STATE_CANCELLED, [
                'last_error' => $this->errorText('unresolved after watch window; last provider status '.($intent->provider_status ?? 'none')),
            ]);
        }
        if ($intent->state === CardPaymentIntent::STATE_VOID_FAILED) {
            Log::error('Card void still failing after the watch window — reconcile by hand', $this->logContext($intent));
        }

        return $intent;
    }

    private function voidNow(CardPaymentIntent $intent, string $why): CardPaymentIntent
    {
        $terminal = $this->terminalOf($intent);
        try {
            $this->gateways->for($terminal)->void($terminal, $intent->custom_order_id);
        } catch (CardTerminalException $e) {
            $intent->update([
                'state' => CardPaymentIntent::STATE_VOID_FAILED,
                'last_error' => $this->errorText("void ({$why}): ".$e->getMessage()),
            ]);
            Log::error('Card void failed', $this->logContext($intent) + ['why' => $why, 'error' => $e->getMessage()]);

            return $intent;
        }
        Log::warning('Card payment voided', $this->logContext($intent) + ['why' => $why]);

        return $this->finish($intent, CardPaymentIntent::STATE_VOIDED, ['voided_at' => Carbon::now()]);
    }

    private function failSend(CardPaymentIntent $intent, RemoteCardTerminalGateway $gateway, RemoteCardTerminal $terminal, CardTerminalException $e): void
    {
        if (! $e->mayHaveReachedTerminal) {
            $this->finish($intent, CardPaymentIntent::STATE_ERROR, ['last_error' => $this->errorText($e->getMessage())]);

            return;
        }
        // Timeout or 5xx: the terminal may be showing the request. Treat it as a
        // cancelled attempt that is still watched, so a tap that lands anyway is voided.
        $intent->update([
            'state' => CardPaymentIntent::STATE_CANCELLING,
            'cancel_requested_at' => Carbon::now(),
            'last_error' => $this->errorText('send: '.$e->getMessage()),
        ]);
        try {
            $gateway->cancelActiveRequest($terminal, $intent->custom_order_id, $intent->amount_cents);
        } catch (CardTerminalException) {
            // The reconciler still watches.
        }
        Log::warning('Card request delivery uncertain — watching for a late approval', $this->logContext($intent) + ['error' => $e->getMessage()]);
    }

    private function finish(CardPaymentIntent $intent, string $state, array $extra = []): CardPaymentIntent
    {
        $intent->fill($extra + ['state' => $state, 'resolved_at' => Carbon::now()])->save();

        return $intent;
    }

    private function queriedTooRecently(CardPaymentIntent $intent): bool
    {
        $minMs = (int) config('payrallel.min_query_interval_ms', 1000);

        return $intent->last_queried_at !== null
            && $intent->last_queried_at->diffInMilliseconds(Carbon::now(), true) < $minMs;
    }

    /**
     * The terminal to send this intent's calls to, with the token the hold was made with. The
     * vend's remote_card_terminals row is edited in place when its T05 is swapped, so without the
     * snapshot a capture made after a swap would go out on the new terminal's token. Never saved.
     */
    public function terminalOf(CardPaymentIntent $intent): RemoteCardTerminal
    {
        $terminal = $intent->terminal;
        if ($intent->access_token && $terminal && $terminal->access_token !== $intent->access_token) {
            $terminal = clone $terminal;
            $terminal->access_token = $intent->access_token;
        }

        return $terminal;
    }

    /**
     * Runs $work with this intent locked and freshly re-read, so two callers
     * never act on the same money from stale rows.
     *
     * @template T
     *
     * @param  callable(CardPaymentIntent): T  $work
     * @return T
     */
    public function locked(CardPaymentIntent $intent, callable $work): mixed
    {
        return Cache::lock('card-payment-intent:'.$intent->id, self::lockSeconds())
            ->block(self::LOCK_WAIT_SECONDS, fn () => $work($intent->fresh()));
    }

    /**
     * How long the per-intent lock lives: the longest chain of provider calls made under it, each
     * at its full connect + read timeout, plus slack. Shorter, and a second worker could take the
     * lock while the first still waits on Payrallel — two callers acting on the same money.
     */
    public static function lockSeconds(): int
    {
        $perCall = (int) config('payrallel.timeout', 8) + (int) config('payrallel.connect_timeout', 4);

        return self::MAX_CALLS_PER_LOCK * $perCall + self::LOCK_SLACK_SECONDS;
    }

    private function mode(): string
    {
        return config('payrallel.mode') === CardPaymentIntent::MODE_PREAUTH
            ? CardPaymentIntent::MODE_PREAUTH
            : CardPaymentIntent::MODE_SALE;
    }

    private function statusCacheKey(RemoteCardTerminal $terminal): string
    {
        return 'remote-card-terminal-status:'.$terminal->id;
    }

    private function afterCancelCacheKey(RemoteCardTerminal $terminal): string
    {
        return 'remote-card-terminal-after-cancel:'.$terminal->id;
    }

    private function promptReadCacheKey(RemoteCardTerminal $terminal): string
    {
        return 'remote-card-terminal-prompt-read:'.$terminal->id;
    }

    private function errorText(string $text): string
    {
        return mb_substr($text, 0, 255);
    }

    private function logContext(CardPaymentIntent $intent): array
    {
        return [
            'intent_id' => $intent->id,
            'vend_id' => $intent->vend_id,
            'order' => $intent->custom_order_id,
            'amount_cents' => $intent->amount_cents,
            'state' => $intent->state,
        ];
    }
}
