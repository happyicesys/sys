<?php

namespace App\Services\SmartFreezer\OwnAi;

use App\Jobs\FallBackToZijiaRecognition;
use App\Jobs\SubmitFreezerRecognition;
use App\Models\Product;
use App\Models\SmartFreezerOwnAiRecognition;
use App\Models\SmartFreezerRecognition;
use App\Services\SmartFreezer\FreezerRecognitionService;
use App\Services\SmartFreezer\FreezerSaleLocator;
use App\Services\SmartFreezer\RecognitionVerdict;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Route A (Brian, 2026-11-19: "skip their AI recognition … because it will cost us, while the MacBook AI it won't"):
 * on a machine whose Zijia AI switch is off (judges()) our own AI on the office Macs DECIDES the door session, not Zijia.
 *
 * It does that by writing the deciding answer where every reader already looks — the recognition's `verdict` /
 * `verdict_lines` / `vend_transaction_id` — so the T05 charge (CardPaymentService::decideForAi), stock, Adjust Qty,
 * the receipt and the badges need no second rule. `judged_by` says whose it is; Zijia's own answer on such a row goes
 * to `zijia_verdict` (FreezerRecognitionService::evaluate).
 *
 *  - open:    the row is marked ours (`judged_by = own_ai`). Zijia is still asked beside it while `zijia_shadow` is on
 *             (the trial); off, Zijia is not asked at all. Either way a fallback is queued for `fallback_minutes`.
 *  - answer:  the FIRST answer a Mac sends for the session decides it, once, whatever comes later. It goes to a person
 *             (the verdict shown, the charge keyed in by hand) when it is unsigned, says auto = false, or is less sure
 *             than `min_confidence`: `judge_note` says why, and decideForAi reads it.
 *  - silent:  no Mac answered in time → `judged_by = zijia_fallback`, and Zijia's answer decides (asked now when it was
 *             not asked as the shadow). A Mac answer after that stays shadow.
 *
 * Switch on (the default, and every app before 64) nothing here changes a row.
 */
class OwnAiJudge
{
    public function __construct(
        private readonly OwnAiLink $link,
        private readonly FreezerSaleLocator $sales,
    ) {}

    /**
     * True when our AI decides this machine's sessions: the link is on for it AND the machine's own Zijia AI switch is
     * off (Brian, 2026-11-29: per machine, set on the Freezer care panel or mark1's machine page — op `zijiaai`, app
     * 64+). The freezer holds the switch and reports it as `zijiaAi` in every status snapshot; a machine that never
     * reported it (an app before 64) is on, i.e. Zijia decides, as always.
     */
    public function judges(SmartFreezerRecognition $recognition): bool
    {
        $vend = $recognition->vend;

        return $vend !== null && $this->link->enabledFor($recognition) && self::zijiaAiSwitchedOff($vend);
    }

    /** The machine's last status snapshot says its Zijia AI switch is off. Only an explicit false counts. */
    public static function zijiaAiSwitchedOff(\App\Models\Vend $vend): bool
    {
        $status = $vend->freezer_control_status_json;
        if (is_string($status)) {
            $status = json_decode($status, true);
        }

        return is_array($status) && ($status['zijiaAi'] ?? null) === false;
    }

    /**
     * Called by FreezerRecognitionService::open for a pending row. Marks it ours and queues the fallback, once.
     * Returns whether Zijia should be asked now (always true where our AI does not decide).
     */
    public function atOpen(SmartFreezerRecognition $recognition): bool
    {
        if ($recognition->judged_by === null && $this->judges($recognition)) {
            $recognition->judged_by = SmartFreezerRecognition::JUDGED_BY_OWN_AI;
            $recognition->save();
            // A Mac that answered before the row was marked (a copy job racing open()) still decides it: the earliest.
            $early = SmartFreezerOwnAiRecognition::where('smart_freezer_recognition_id', $recognition->id)
                ->orderBy('received_at')->orderBy('id')->first();
            if ($early !== null) {
                $this->answered($early);
                $recognition->refresh();
            }
        }
        if (! $recognition->judgedByOwnAi()) {
            return true;
        }
        if (Cache::add('freezer-ai:judge-fallback:'.$recognition->id, 1, now()->addDay())) {
            FallBackToZijiaRecognition::dispatch($recognition->id)
                ->delay(now()->addMinutes(max(1, (int) config('smart_freezer.own_ai.judge.fallback_minutes'))));
        }

        return (bool) config('smart_freezer.own_ai.judge.zijia_shadow');
    }

    /**
     * A Mac's answer was stored (OwnAiLink::result). Decides the session with it when the row is ours and undecided.
     * Never throws: the answer is kept either way, and an error leaves the row to the fallback.
     */
    public function answered(SmartFreezerOwnAiRecognition $answer): void
    {
        try {
            $recognition = SmartFreezerRecognition::with('vend')->find($answer->smart_freezer_recognition_id);
            if ($recognition === null || ! $recognition->judgedByOwnAi() || $recognition->verdict !== null
                || $recognition->status === SmartFreezerRecognition::STATUS_SKIPPED) {
                return;
            }
            $this->decide($recognition, $answer);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function decide(SmartFreezerRecognition $recognition, SmartFreezerOwnAiRecognition $answer): void
    {
        $recognitions = app(FreezerRecognitionService::class);
        // A door try whose door never opened is about a shut lid, never this sale (app 54+): kept, never judged —
        // the same rule Zijia's path applies at send time, needed here because Zijia may never be asked.
        if (($skip = $recognitions->doorTryNotOpened($recognition)) !== null) {
            SmartFreezerRecognition::whereKey($recognition->id)
                ->where('status', '!=', SmartFreezerRecognition::STATUS_SKIPPED)
                ->update(['status' => SmartFreezerRecognition::STATUS_SKIPPED, 'status_reason' => $skip]);

            return;
        }
        $sale = $this->link->saleOf($recognition);
        if ($sale === null) {
            return;   // the job is only sent once the TRADE is in; a later answer or the fallback settles it
        }

        $verdict = $this->compare($this->sales->paidUnits($sale), (array) $answer->items);
        $note = $this->personBecause($answer);

        // Claimed: only the first answer decides, even when two Macs answer at the same moment.
        $claimed = SmartFreezerRecognition::whereKey($recognition->id)
            ->where('judged_by', SmartFreezerRecognition::JUDGED_BY_OWN_AI)
            ->whereNull('verdict')
            ->update([
                'vend_transaction_id' => $sale->id,
                'verdict' => $verdict['outcome'],
                'verdict_lines' => json_encode($verdict['lines']),
                'callback_verified' => $answer->signature_ok === true,
                'own_ai_recognition_id' => $answer->id,
                'judge_note' => $note,
                'judged_at' => Carbon::now(),
            ]);
        if ($claimed === 1) {
            Log::info('freezer session decided by our own AI', [
                'recognition' => $recognition->id, 'worker' => $answer->worker, 'verdict' => $verdict['outcome'], 'person' => $note,
            ]);
        }
    }

    /**
     * Our answer (product id => units) against what was paid, with the same rule as Zijia's (RecognitionVerdict).
     * Our AI names products, not barcodes, so every product is nameable; an id that is no product is "unrecognised".
     * A line's `code` is the product's barcode (what the page and Zijia's lines carry), or null.
     *
     * @param  array<int, int>  $paid  product id => units paid
     * @param  array<int|string, int>  $taken  product id => units our AI saw taken
     * @return array{outcome: string, lines: list<array<string, mixed>>}
     */
    public function compare(array $paid, array $taken): array
    {
        $ids = array_unique(array_merge(array_map('intval', array_keys($paid)), array_map('intval', array_keys($taken))));
        $known = $ids === [] ? collect() : Product::withoutGlobalScopes()->whereIn('id', $ids)->pluck('barcode', 'id');
        $byCode = $takenByCode = [];
        foreach ($ids as $id) {
            if (isset($paid[$id]) || $known->has($id)) {
                $byCode['p'.$id] = $id;
            }
        }
        foreach ($taken as $id => $units) {
            $takenByCode['p'.(int) $id] = (int) $units;
        }
        $verdict = RecognitionVerdict::compare($paid, $takenByCode, $byCode);

        $lines = array_map(function (array $line) use ($known) {
            $line['code'] = $line['product_id'] !== null
                ? (($code = trim((string) $known->get($line['product_id']))) !== '' ? $code : null)
                : $line['code'];

            return $line;
        }, $verdict->lines);

        return ['outcome' => $verdict->outcome, 'lines' => $lines];
    }

    /** Why a person must still decide the charge on this answer, or null when it may decide on its own. */
    public function personBecause(SmartFreezerOwnAiRecognition $answer): ?string
    {
        $min = (int) config('smart_freezer.own_ai.judge.min_confidence');

        return match (true) {
            $answer->signature_ok !== true => 'HappyIce AI answer is not signed',
            $answer->auto_accept === false => mb_substr('HappyIce AI asked for a person: '.($answer->why_person ?: 'not sure'), 0, 255),
            $answer->confidence === null || $answer->confidence < $min => "HappyIce AI is {$answer->confidence}% sure, below {$min}%",
            default => null,
        };
    }

    /**
     * No Mac answered in time ({@see FallBackToZijiaRecognition}, and the 10-minute sweep): Zijia decides. Its answer
     * is promoted when it is already in, else it is asked now (when auto_submit is on). Safe to call again.
     */
    public function fallBack(SmartFreezerRecognition $recognition): bool
    {
        $moved = SmartFreezerRecognition::whereKey($recognition->id)
            ->where('judged_by', SmartFreezerRecognition::JUDGED_BY_OWN_AI)
            ->whereNull('verdict')
            ->where('status', '!=', SmartFreezerRecognition::STATUS_SKIPPED)
            ->update(['judged_by' => SmartFreezerRecognition::JUDGED_BY_ZIJIA_FALLBACK]) === 1;
        if (! $moved) {
            return false;
        }
        $recognition->refresh();
        Log::warning('no HappyIce AI answer in time: Zijia decides this freezer session', ['recognition' => $recognition->id]);

        $recognitions = app(FreezerRecognitionService::class);
        if ($recognition->status === SmartFreezerRecognition::STATUS_COMPLETED) {
            $recognitions->evaluate($recognition);
        } elseif ($recognition->status === SmartFreezerRecognition::STATUS_PENDING && config('smart_freezer.zijia.algorithm.auto_submit')) {
            SubmitFreezerRecognition::dispatch($recognition->id);
        }

        return true;
    }

    /**
     * The sweep's safety net for a fallback job that never ran: rows still ours, undecided, older than the window.
     *
     * @return int how many fell back
     */
    public function fallBackOverdue(int $days = 7): int
    {
        $minutes = max(1, (int) config('smart_freezer.own_ai.judge.fallback_minutes'));
        $n = 0;
        SmartFreezerRecognition::query()
            ->where('judged_by', SmartFreezerRecognition::JUDGED_BY_OWN_AI)
            ->whereNull('verdict')
            ->where('status', '!=', SmartFreezerRecognition::STATUS_SKIPPED)
            ->where('created_at', '<=', Carbon::now()->subMinutes($minutes + 2))
            ->where('created_at', '>=', Carbon::now()->subDays($days))
            ->orderBy('id')
            ->each(function (SmartFreezerRecognition $r) use (&$n) {
                $n += $this->fallBack($r) ? 1 : 0;
            });

        return $n;
    }

    /** The text the Mac signs (freezer-ai link.py `signing_text`, byte for byte). */
    public static function signingText(int $session, array $items, ?int $confidence, bool $auto): string
    {
        $pairs = [];
        foreach ($items as $product => $units) {
            $pairs[(int) $product] = (int) $units;
        }
        ksort($pairs);

        return 'v1|'.$session.'|'.implode(',', array_map(fn ($p, $u) => "{$p}:{$u}", array_keys($pairs), $pairs))
            .'|'.($confidence === null ? '' : (string) $confidence).'|'.($auto ? '1' : '0');
    }

    /** True when $sig is our HMAC over the answer. False without a secret: nothing unsigned decides money. */
    public static function signatureOk(mixed $sig, int $session, array $items, ?int $confidence, bool $auto): bool
    {
        $secret = (string) config('smart_freezer.own_ai.judge.result_secret');
        if ($secret === '' || ! is_string($sig) || $sig === '') {
            return false;
        }

        return hash_equals(hash_hmac('sha256', self::signingText($session, $items, $confidence, $auto), $secret), strtolower($sig));
    }
}
