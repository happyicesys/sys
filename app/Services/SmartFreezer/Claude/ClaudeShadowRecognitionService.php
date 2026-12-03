<?php

namespace App\Services\SmartFreezer\Claude;

use App\Jobs\RunClaudeFreezerRecognition;
use App\Models\Product;
use App\Models\SmartFreezerClaudeRecognition as ClaudeRow;
use App\Models\SmartFreezerRecognition;
use App\Models\VendChannel;
use App\Services\SmartFreezer\CameraDropInSession;
use App\Services\SmartFreezer\FreezerSaleLocator;
use App\Services\SmartFreezer\PersonCount;
use App\Services\SmartFreezer\RecognitionVerdict;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Imagick;
use Throwable;

/**
 * Claude's count of a freezer door session, beside Zijia's (Brian, 2026-11-13). The only writer of
 * `smart_freezer_claude_recognitions`.
 *
 *  1. schedule() — FreezerRecognitionService::open() names a door session; one Claude row per Zijia row, run
 *                  `delay_seconds` later so every camera and our own copy are in.
 *  2. run()      — claim (pending → running: a billed call is made once), frames, planogram, Claude, cost.
 *  3. evaluate() — Claude's count held against the paid sale with Zijia's own rule (RecognitionVerdict).
 *                  Re-run by `smart-freezer:claude-recognition --evaluate` for sales that land late.
 *
 * SHADOW ONLY. Nothing here charges, releases, refunds or moves stock, and nothing else reads these rows to
 * do so. Every stop is recorded in `status_reason`.
 */
class ClaudeShadowRecognitionService
{
    public function __construct(
        private readonly FreezerCounter $counter,
        private readonly DoorFrameSource $frames,
        private readonly FreezerSaleLocator $sales,
        private readonly ClaudeWorkedExamples $examples,
    ) {}

    public function enabledFor(SmartFreezerRecognition $recognition): bool
    {
        if (! config('smart_freezer.claude_recognition.enabled') || ! $this->counter->isConfigured() || $recognition->vend === null) {
            return false;
        }
        $vends = (array) config('smart_freezer.claude_recognition.vends');

        return $vends === [] || in_array((string) $recognition->vend->code, $vends, true);
    }

    /** Step 1. Never throws: a Claude hiccup must never stop Zijia's own check. */
    public function schedule(SmartFreezerRecognition $recognition): void
    {
        try {
            if (! $this->enabledFor($recognition)) {
                return;
            }
            $row = ClaudeRow::createOrFirst(
                ['smart_freezer_recognition_id' => $recognition->id],
                ['vend_id' => $recognition->vend_id, 'session_ref' => $recognition->session_ref, 'status' => ClaudeRow::STATUS_PENDING],
            );
            if ($row->wasRecentlyCreated) {
                RunClaudeFreezerRecognition::dispatch($row->id)
                    ->delay(now()->addSeconds(max(0, (int) config('smart_freezer.claude_recognition.delay_seconds'))));
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * The reason a row was not sent: a camera dropped while the door was open, so the video stops before the take
     * and a count of it is not evidence (CameraDropInSession; Brian, 2026-11-29 — #313 cost US$0.25 for "nothing
     * taken" from 1.9 s of video). A person's own command still sends it.
     */
    public const VIDEO_INCOMPLETE = 'not sent: a camera dropped while the door was open, so the video is incomplete';

    /** The reason a row was not sent because Zijia had already matched the paid order (`only_when_needed`). */
    public const ZIJIA_MATCHED = 'not needed: Zijia matched the paid order';

    /** The reason a row was not sent because our own AI on the Macs had already settled the session (`only_when_needed`). */
    // Stored on Claude rows and matched against them, so it keeps the old name (shown as "HappyIce AI" since 2026-11-19).
    public const OWN_AI_MATCHED = 'not needed: Mac AI matched the paid order';

    /**
     * `only_when_needed`: true = count now, false = not needed (the row is marked skipped), null = Zijia has not judged
     * the session yet, ask again later. Off, a person's command, or a wait past `wait_for_zijia_minutes` = true.
     */
    public function needed(ClaudeRow $row): ?bool
    {
        if (! (bool) config('smart_freezer.claude_recognition.only_when_needed') || $row->status !== ClaudeRow::STATUS_PENDING) {
            return true;
        }
        $recognition = SmartFreezerRecognition::with(['vend', 'vendTransaction'])->find($row->smart_freezer_recognition_id);
        $skip = function (string $reason) use ($row) {
            ClaudeRow::whereKey($row->id)->where('status', ClaudeRow::STATUS_PENDING)
                ->update(['status' => ClaudeRow::STATUS_SKIPPED, 'status_reason' => $reason]);

            return false;
        };
        if ($recognition?->zijiaVerdict() === 'match') {
            return $skip(self::ZIJIA_MATCHED);
        }
        // Our own AI decides nothing (Brian, 2026-11-21, reversing 11-19): it is still learning and runs alongside on its
        // own, so Claude follows Zijia alone -- whenever Zijia cannot settle a session, Claude counts. Neither skipped nor
        // waited for because of our AI (#222: Zijia failed, ours was wrong, and Claude was skipped). OWN_AI_MATCHED stays
        // only to read rows skipped before.
        $age = fn (string $key) => $row->created_at !== null
            && $row->created_at->lt(Carbon::now()->subMinutes(max(0, (int) config('smart_freezer.claude_recognition.'.$key))));
        if ($recognition?->zijiaVerdict() === null && ! $age('wait_for_zijia_minutes')) {
            return null;
        }

        return true;
    }

    /** A camera dropped inside the session's door window (the TRADE's arrival stands for the door's close). */
    private function videoIncomplete(SmartFreezerRecognition $recognition): bool
    {
        return app(CameraDropInSession::class)
            ->find($recognition->vend_id, $recognition->session_ref, $recognition->vendTransaction?->created_at) !== null;
    }

    /** A row for a past session, made by a person (`--backfill`); null when it already has one. */
    public function openForBackfill(SmartFreezerRecognition $recognition): ?ClaudeRow
    {
        $row = ClaudeRow::createOrFirst(
            ['smart_freezer_recognition_id' => $recognition->id],
            ['vend_id' => $recognition->vend_id, 'session_ref' => $recognition->session_ref, 'status' => ClaudeRow::STATUS_PENDING],
        );

        return $row->wasRecentlyCreated ? $row : null;
    }

    /**
     * Step 2. Only a `pending` row is ever sent. $byPerson: run from the command, so the daily limit (a guard
     * against a flood of automatic calls) does not apply.
     */
    public function run(ClaudeRow $row, bool $byPerson = false): ClaudeRow
    {
        if ($row->status !== ClaudeRow::STATUS_PENDING) {
            return $row;
        }
        $recognition = $row->recognition()->with(['vend', 'videos', 'vendTransaction'])->first();

        $stop = match (true) {
            $recognition === null => [ClaudeRow::STATUS_FAILED, 'its Zijia recognition is gone'],
            ! $this->counter->isConfigured() => [ClaudeRow::STATUS_FAILED, 'ANTHROPIC_API_KEY not set'],
            $recognition->status === SmartFreezerRecognition::STATUS_SKIPPED => [ClaudeRow::STATUS_SKIPPED, 'a door try that did not open (not sent to Zijia either)'],
            $recognition->vend === null => [ClaudeRow::STATUS_FAILED, 'freezer not recognised from the push'],
            ! $byPerson && $this->videoIncomplete($recognition) => [ClaudeRow::STATUS_SKIPPED, self::VIDEO_INCOMPLETE],
            ! $byPerson && $this->callsToday() >= (int) config('smart_freezer.claude_recognition.daily_limit') => [ClaudeRow::STATUS_SKIPPED, 'daily limit of Claude calls reached'],
            $this->overMonthlyBudget() => [ClaudeRow::STATUS_SKIPPED, sprintf('monthly Claude budget of US$%s reached', rtrim(rtrim(number_format((float) config('smart_freezer.claude_recognition.monthly_budget_usd'), 2, '.', ''), '0'), '.'))],
            default => null,
        };
        if ($stop !== null) {
            ClaudeRow::whereKey($row->id)->where('status', ClaudeRow::STATUS_PENDING)->update(['status' => $stop[0], 'status_reason' => $stop[1]]);

            return $row->refresh();
        }

        // Claim: only one worker may spend this call.
        $claimed = ClaudeRow::whereKey($row->id)->where('status', ClaudeRow::STATUS_PENDING)
            ->update(['status' => ClaudeRow::STATUS_RUNNING, 'status_reason' => null, 'started_at' => Carbon::now()]);
        if ($claimed !== 1) {
            return $row->refresh();
        }
        $row->refresh();
        $started = microtime(true);

        try {
            ['frames' => $frames, 'notes' => $notes] = $this->frames->framesFor($recognition);
            $catalog = $this->catalog($recognition);
            // Where each section is in the picture, first, so the product list's sections point at places (2026-11-14).
            if (($map = SectionMap::for($recognition, $frames, $catalog)) !== null) {
                array_unshift($frames, $map);
            }
            $examples = $frames === [] ? [] : $this->examples->for($recognition);
            $row->update([
                'vend_id' => $recognition->vend_id,
                'session_ref' => $recognition->session_ref,
                'model' => $this->counter->model(),
                'effort' => (string) config('smart_freezer.claude_recognition.effort'),
                'frames' => ['sent' => array_map(fn (DoorFrame $f) => $f->meta(), $frames), 'notes' => $notes, 'catalog' => array_map(fn (CatalogProduct $p) => $p->id, $catalog),
                    'examples' => array_map(fn (WorkedExample $e) => $e->recognitionId, $examples)],
            ]);
            if ($frames === []) {
                return $this->finish($row, ClaudeRow::STATUS_FAILED, 'no camera 3 or 4 video could be read'.($notes ? ': '.implode('; ', $notes) : ''), $started);
            }
            if ($catalog === []) {
                return $this->finish($row, ClaudeRow::STATUS_FAILED, 'the freezer has no product on its planogram', $started);
            }

            $label = (string) ($recognition->session_ref ?? $recognition->trade_id).' on machine '.$recognition->vend->code;
            $count = $this->countByMajority($frames, $catalog, $label, $examples);

            $row->update($count->usage->columns() + [
                'items' => self::itemsOf($count),
                'answer' => $count->answer,
                'confidence' => $count->confidence,
                'needs_review' => $count->needsReview,
            ]);
            $this->finish($row, ClaudeRow::STATUS_DONE, null, $started);
        } catch (CountFailed $e) {
            if ($e->usage !== null) {
                $row->update($e->usage->columns());
            }

            return $this->finish($row, ClaudeRow::STATUS_FAILED, $e->getMessage(), $started);
        } catch (Throwable $e) {
            report($e);

            return $this->finish($row, ClaudeRow::STATUS_FAILED, 'error: '.$e->getMessage(), $started);
        }

        return $this->evaluate($row);
    }

    /**
     * `runs` counts of the same request (2), and one more while no count has a majority (up to `max_runs`, 3): the
     * majority wins (FreezerCount::byMajority). Every run after the first reads the cached request. A failed run after
     * a good one stops the repeats and keeps what is in; a failed first run fails the session, with its bill.
     *
     * @throws CountFailed
     */
    private function countByMajority(array $frames, array $catalog, string $label, array $examples): FreezerCount
    {
        $runs = max(1, (int) config('smart_freezer.claude_recognition.runs', 1));
        $maxRuns = max($runs, (int) config('smart_freezer.claude_recognition.max_runs', $runs));
        $done = [];
        $billed = null;
        while (count($done) < $maxRuns) {
            if (count($done) >= $runs && (count($done) === 1 || (FreezerCount::byMajority($done)->answer['agreed'] ?? 0) > 0)) {
                break;
            }
            try {
                $done[] = $this->counter->count($frames, $catalog, $label, $examples, cacheAll: $maxRuns > 1);
            } catch (CountFailed $e) {
                if ($done === []) {
                    throw $e;
                }
                $billed = $e->usage;
                break;
            }
        }
        $count = FreezerCount::byMajority($done);
        if ($billed !== null) {
            $count = new FreezerCount($count->items, $count->unknownItems, $count->peopleSeen, $count->confidence, true,
                $count->reasons, $count->notes, $count->answer, $count->usage->plus($billed));
        }

        return $count;
    }

    /**
     * Step 3, safe to re-run. Claude's count goes through Zijia's own verdict rule, so the two verdicts mean the
     * same thing. Every product it saw was on the list it was shown, so nothing is "incomplete"; something it
     * could not name makes the verdict `unrecognised`.
     */
    public function evaluate(ClaudeRow $row): ClaudeRow
    {
        if ($row->status !== ClaudeRow::STATUS_DONE) {
            return $row;
        }
        $recognition = $row->recognition()->with(['vend', 'vendTransaction'])->first();
        if ($recognition === null || $recognition->vend === null) {
            return $row;
        }
        if ($recognition->status === SmartFreezerRecognition::STATUS_SKIPPED) {
            $row->update(['status_reason' => 'not judged: '.($recognition->status_reason ?? 'a door try that did not open')]);

            return $row;
        }

        $sale = $recognition->vendTransaction
            ?? ($recognition->session_ref ? $this->sales->find($recognition->vend, $recognition->session_ref, $recognition->created_at) : null);
        if ($sale === null) {
            $row->update(['status_reason' => $recognition->session_ref ? 'sale not found yet for '.$recognition->session_ref : 'no session ref to find the sale by']);

            return $row;
        }

        $paid = $this->sales->paidUnits($sale);
        $taken = [];
        $byCode = [];
        foreach ((array) $row->items as $productId => $units) {
            $taken['p'.$productId] = (int) $units;
            $byCode['p'.$productId] = (int) $productId;
        }
        foreach (array_keys($paid) as $productId) {
            $byCode['p'.$productId] = (int) $productId;
        }
        $unknown = array_sum(array_column((array) (($row->answer ?? [])['unknown_items'] ?? []), 'taken'));
        if ($unknown > 0) {
            $taken['not on this freezer'] = (int) $unknown;
        }

        $verdict = RecognitionVerdict::compare($paid, $taken, $byCode);
        $row->update([
            'vend_transaction_id' => $sale->id,
            'verdict' => $verdict->outcome,
            'verdict_lines' => $verdict->lines,
            'status_reason' => null,
        ]);

        return $row;
    }

    /** Rows Claude answered whose sale was not found yet; run every 10 minutes. */
    public function evaluateAwaitingSale(int $days = 7): int
    {
        $judged = 0;
        ClaudeRow::where('status', ClaudeRow::STATUS_DONE)->whereNull('verdict')
            ->where('created_at', '>=', Carbon::now()->subDays($days))
            ->orderBy('id')
            ->each(function (ClaudeRow $row) use (&$judged) {
                $judged += $this->evaluate($row)->verdict !== null ? 1 : 0;
            });

        return $judged;
    }

    /** What this calendar month's calls cost, in micro-US$. */
    public function spentThisMonthUsdMicros(): int
    {
        return (int) ClaudeRow::where('started_at', '>=', Carbon::now()->startOfMonth())->sum('cost_usd_micros');
    }

    /**
     * The hard stop (`monthly_budget_usd`), for a person's command too. A call in flight may finish past it by one
     * call's cost; 0 or less means no budget at all.
     */
    public function overMonthlyBudget(): bool
    {
        $budget = (float) config('smart_freezer.claude_recognition.monthly_budget_usd');

        return $budget > 0 && $this->spentThisMonthUsdMicros() >= (int) round($budget * 1_000_000);
    }

    /** Calls started today (billed or at least sent), against the daily limit. */
    public function callsToday(): int
    {
        return ClaudeRow::where('started_at', '>=', Carbon::today())->count();
    }

    /**
     * What "Zijia counts, Claude names" would do with this session (CombinedCount; shadow only), or null while an AI
     * or the sale is missing. The paid order comes from the verdict lines, Zijia's first.
     *
     * @param  array{claude: array<int, int>|null, zijia: array<int|string, int>|null}  $counts  from counts()
     * @return array{outcome: string, reason: string}|null
     */
    public static function combined(ClaudeRow $row, ?SmartFreezerRecognition $zijia, array $counts): ?array
    {
        if ($row->status === ClaudeRow::STATUS_SKIPPED && $row->status_reason === self::ZIJIA_MATCHED) {
            return ['outcome' => CombinedCount::SETTLE, 'reason' => __('The service provider matched the paid order')];
        }
        if ($row->status === ClaudeRow::STATUS_SKIPPED && $row->status_reason === self::OWN_AI_MATCHED) {
            return ['outcome' => CombinedCount::SETTLE, 'reason' => __('HappyIce AI matched the paid order')];
        }
        if ($row->status !== ClaudeRow::STATUS_DONE) {
            return null;
        }
        $paid = [];
        $lines = $zijia?->zijiaVerdict() !== null ? $zijia->zijiaVerdictLines() : (array) $row->verdict_lines;
        foreach ($lines as $line) {
            $id = (int) ($line['product_id'] ?? 0);
            if ($id > 0 && (int) ($line['paid'] ?? 0) > 0) {
                $paid[$id] = ($paid[$id] ?? 0) + (int) $line['paid'];
            }
        }
        $answer = (array) ($row->answer ?? []);

        return CombinedCount::judge(
            $paid,
            $counts['zijia'],
            $counts['claude'],
            array_values(array_filter((array) ($answer['unusual'] ?? []), 'is_array')),
            (int) array_sum(array_column((array) ($answer['unknown_items'] ?? []), 'taken')),
            (int) array_sum(array_column(array_filter((array) ($answer['items'] ?? []), 'is_array'), 'returned')),
        );
    }

    /**
     * Claude, Zijia and a person on one session, as product id => units out of the cabinet. Zijia's is from its
     * verdict lines (null until it answered), the person's from Adjust Qty (null when nobody adjusted).
     *
     * @return array{claude: array<int, int>|null, zijia: array<int, int>|null, person: array<int|string, int>|null}
     */
    public static function counts(ClaudeRow $row, ?SmartFreezerRecognition $zijia, ?array $meta): array
    {
        $zijiaCount = null;
        if ($zijia?->zijiaVerdict() !== null) {
            $zijiaCount = [];
            foreach ($zijia->zijiaVerdictLines() as $line) {
                $key = PersonCount::key($line);
                $zijiaCount[$key] = ($zijiaCount[$key] ?? 0) + (int) ($line['taken'] ?? 0);
            }
            $zijiaCount = array_filter($zijiaCount);
        }
        $correction = $meta['correction'] ?? null;

        return [
            'claude' => $row->status === ClaudeRow::STATUS_DONE ? array_filter(array_map('intval', (array) $row->items)) : null,
            'zijia' => $zijiaCount,
            'person' => is_array($correction) ? array_filter(array_map('intval', (array) ($correction['basket'] ?? []))) : null,
        ];
    }

    /** @return array<int, int> */
    private static function itemsOf(FreezerCount $count): array
    {
        $items = $count->netByProduct();
        ksort($items);

        return $items;
    }

    private function finish(ClaudeRow $row, string $status, ?string $reason, float $started): ClaudeRow
    {
        $row->update([
            'status' => $status,
            'status_reason' => $reason === null ? null : mb_substr($reason, 0, 255),
            'completed_at' => Carbon::now(),
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ]);

        return $row;
    }

    /**
     * The freezer's live planogram: every active channel's product (a freezer channel row is its SKU), with the
     * channel codes it sits in and a small photo.
     *
     * @return list<CatalogProduct>
     */
    private function catalog(SmartFreezerRecognition $recognition): array
    {
        $sections = [];
        foreach (VendChannel::where('vend_id', $recognition->vend_id)->where('is_active', true)->whereNotNull('product_id')
            ->orderBy('code')->get(['product_id', 'code']) as $channel) {
            $sections[(int) $channel->product_id][] = (string) $channel->code;
        }

        // What the freezer held AT THE SESSION: the barcodes sent to Zijia then (request_payload.goodsList). A past
        // session judged against today's planogram is unanswerable for every product since taken off (2026-11-13: 5 of
        // the first 8 tuning misses). A recent session also keeps today's planogram, whose products without a
        // barcode Zijia was never sent.
        $ids = self::productIdsSentToZijia($recognition, array_keys($sections));
        $recent = $recognition->created_at === null || $recognition->created_at->gt(Carbon::now()->subDay());
        $ids = $ids === [] ? array_keys($sections) : ($recent ? array_values(array_unique(array_merge($ids, array_keys($sections)))) : $ids);
        if ($ids === []) {
            return [];
        }

        // A past session's sections as they were: the latest refill of each product there on or before it (a product
        // moves between sections; a section is the strongest clue between look-alikes, e.g. six Cornetto flavours).
        if (! $recent && $recognition->vend !== null) {
            $then = [];
            foreach (DB::table('ops_job_item_channels')->where('vend_code', (string) $recognition->vend->code)->whereIn('product_id', $ids)
                ->where('created_at', '<=', $recognition->created_at)->orderBy('created_at')
                ->get(['product_id', 'vend_channel_code', 'created_at']) as $refill) {
                $then[(int) $refill->product_id][(string) $refill->created_at][] = (string) $refill->vend_channel_code;
            }
            foreach ($then as $productId => $byVisit) {
                $sections[$productId] = end($byVisit);
            }
        }

        $px = (int) config('smart_freezer.claude_recognition.product_photo_px');
        // Its training photos, every angle in one strip, where the AI has them (2026-11-14); else the product photo.
        $views = ProductViews::strips($ids);

        return Product::withoutGlobalScopes()->with('thumbnail')->whereIn('id', $ids)->orderBy('name')->get()
            ->map(fn (Product $p) => new CatalogProduct(
                id: $p->id,
                name: (string) $p->name,
                code: $p->code ? (string) $p->code : null,
                sections: array_values(array_unique($sections[$p->id] ?? [])),
                photoJpeg: $views[$p->id]['jpeg'] ?? self::photo($p->thumbnail?->full_url, $px),
                views: $views[$p->id]['views'] ?? 1,
            ))->values()->all();
    }

    /**
     * Products named by the barcodes in the session's Zijia request; where a barcode is shared, the one on the freezer.
     *
     * @param  list<int>  $onFreezer
     * @return list<int>
     */
    public static function productIdsSentToZijia(SmartFreezerRecognition $recognition, array $onFreezer): array
    {
        $barcodes = [];
        foreach ((array) (((array) ($recognition->request_payload ?? []))['goodsList'] ?? []) as $good) {
            $sn = is_array($good) ? trim((string) ($good['sn'] ?? '')) : '';
            if ($sn !== '') {
                $barcodes[$sn] = true;
            }
        }
        if ($barcodes === []) {
            return [];
        }
        $ids = [];
        foreach (Product::withoutGlobalScopes()->whereIn('barcode', array_keys($barcodes))->orderBy('id')->get(['id', 'barcode'])->groupBy('barcode') as $products) {
            $here = $products->filter(fn (Product $p) => in_array($p->id, $onFreezer, true));
            array_push($ids, ...($here->isEmpty() ? $products->take(1) : $here)->map(fn (Product $p) => (int) $p->id)->values()->all());
        }

        return array_values(array_unique($ids));
    }

    private static function photo(?string $url, int $px): ?string
    {
        if (! is_string($url) || ! str_starts_with($url, 'http')) {
            return null;
        }
        try {
            $response = Http::timeout(10)->get($url);
            if (! $response->successful() || $response->body() === '') {
                return null;
            }
            $image = new Imagick;
            $image->readImageBlob($response->body());
            $image->setIteratorIndex(0);
            $image->setImageBackgroundColor('white');
            $image = $image->mergeImageLayers(Imagick::LAYERMETHOD_FLATTEN);
            $image->thumbnailImage($px, $px, true);
            $image->setImageFormat('jpeg');
            $image->setImageCompressionQuality(85);
            $jpeg = $image->getImageBlob();
            $image->clear();

            return $jpeg;
        } catch (Throwable) {
            return null;
        }
    }
}
