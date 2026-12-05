<?php

namespace App\Services\Reconciliation;

use App\Models\Accounting\ReconciliationNote;
use App\Models\CardSettlementReport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * One NETS MerchantConnect file per day: which days are in, which are missing, not synced,
 * uploaded twice, or incomplete.
 *
 * Incomplete (new 2026-12-05): NETS sent 28 Oct 2026 with 32 Visa / Mastercard lines against about
 * 1,200 on a normal day, and nothing in Card Settlement noticed. A product group (Scheme
 * Credit/Debit, EFTPOS, FlashPay, Cross Border) is short when it has fewer than SHORT_SHARE of its
 * median over the previous REFERENCE_DAYS files, counting only groups whose median is at least
 * MIN_MEDIAN (a small group swings too much to judge). A person may answer "It is complete"
 * (ReconciliationNote::NETS_DAY_COMPLETE), which clears the flag.
 */
class NetsFileCoverage
{
    public const REFERENCE_DAYS = 28;

    public const SHORT_SHARE = 0.25;

    public const MIN_MEDIAN = 20;

    public const MISSING = 'missing';

    public const UNSYNCED = 'unsynced';

    public const INCOMPLETE = 'incomplete';

    public const OK = 'ok';

    /** A day is expected only up to yesterday: NETS sends day D's file on D + 1. */
    public function forRange(CarbonImmutable $from, CarbonImmutable $to, ?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today();
        $lastExpected = min($to, $today->subDay());
        $firstEver = CardSettlementReport::query()->where('provider', 'nets')->whereNotNull('cutover_date')->min('cutover_date');
        $firstEver = $firstEver ? CarbonImmutable::parse($firstEver) : null;

        $reports = CardSettlementReport::query()
            ->with('uploader:id,name')
            ->where('provider', 'nets')
            ->whereBetween('cutover_date', [$from->subDays(self::REFERENCE_DAYS)->toDateString(), $to->toDateString()])
            ->orderBy('id')
            ->get(['id', 'cutover_date', 'status', 'original_filename', 'purchase_rows', 'duplicate_count', 'uploaded_by', 'created_at']);

        // Only a parsed file's counts are final; one still uploading or matching is read fresh.
        $counts = $this->productCounts($reports->pluck('id')->all(), $reports
            ->whereIn('status', [CardSettlementReport::STATUS_REVIEW, CardSettlementReport::STATUS_SYNCED])
            ->pluck('id')->all());
        $real = $reports->reject(fn ($r) => self::isDuplicateFile($r));
        $complete = ReconciliationNote::query()->where('kind', ReconciliationNote::NETS_DAY_COMPLETE)
            ->whereBetween('subject', [$from->toDateString(), $to->toDateString()])
            ->with('creator:id,name')->get()->keyBy('subject');

        $days = [];
        for ($d = $from; $d->lte($to); $d = $d->addDay()) {
            $date = $d->toDateString();
            $ofDay = $reports->filter(fn ($r) => $r->cutover_date?->toDateString() === $date);
            $realOfDay = $real->filter(fn ($r) => $r->cutover_date?->toDateString() === $date);
            $expected = $d->lte($lastExpected) && ($firstEver === null || $d->gte($firstEver));

            $short = [];
            foreach ($realOfDay as $r) {
                $short = array_merge($short, $this->shortGroups($r->id, $date, $real, $counts));
            }

            $state = match (true) {
                $realOfDay->isEmpty() => $expected ? self::MISSING : null,
                $realOfDay->contains(fn ($r) => $r->status !== CardSettlementReport::STATUS_SYNCED) => self::UNSYNCED,
                $short !== [] && ! $complete->has($date) => self::INCOMPLETE,
                default => self::OK,
            };

            $days[] = [
                'date' => $date,
                'state' => $state,
                'short' => $short,
                'confirmed_complete' => $complete->has($date) ? [
                    'by' => $complete[$date]->creator?->name,
                    'at' => $complete[$date]->created_at?->toDateTimeString(),
                ] : null,
                'reports' => $ofDay->map(fn ($r) => [
                    'id' => $r->id,
                    'status' => $r->status,
                    'file' => $r->original_filename,
                    'duplicate' => self::isDuplicateFile($r),
                    'uploaded_by' => $r->uploader?->name,
                    'uploaded_at' => $r->created_at?->toDateTimeString(),
                ])->values()->all(),
            ];
        }

        return [
            'days' => $days,
            'first_file' => $firstEver?->toDateString(),
        ];
    }

    /**
     * A copy of a file already in: every purchase line was found in an earlier report. The matcher
     * marks such lines duplicate and matches nothing, so the copy counts nothing — it only needs
     * a label (Brian 2026-12-05 audit: 18 Oct, 20 Oct and 1 Nov were in twice, both "synced").
     */
    public static function isDuplicateFile($report): bool
    {
        return (int) $report->purchase_rows > 0 && (int) $report->duplicate_count >= (int) $report->purchase_rows;
    }

    /** @return array<int, array{product: string, count: int, usual: int}> */
    private function shortGroups(int $reportId, string $date, $real, array $counts): array
    {
        $refFrom = CarbonImmutable::parse($date)->subDays(self::REFERENCE_DAYS)->toDateString();
        $refIds = $real->filter(fn ($r) => $r->cutover_date && $r->cutover_date->toDateString() >= $refFrom
            && $r->cutover_date->toDateString() < $date)->pluck('id');

        $out = [];
        $products = [];
        foreach ($refIds as $id) {
            foreach ($counts[$id] ?? [] as $product => $n) {
                $products[$product][] = $n;
            }
        }
        foreach ($products as $product => $series) {
            $median = self::median($series);
            $n = $counts[$reportId][$product] ?? 0;
            if ($median >= self::MIN_MEDIAN && $n < $median * self::SHORT_SHARE) {
                $out[] = ['product' => (string) $product, 'count' => $n, 'usual' => (int) round($median)];
            }
        }

        return $out;
    }

    /**
     * Sale lines (amount > 0) per product per report. A parsed report's lines never change, so
     * its counts are cached for good.
     *
     * @return array<int, array<string, int>>
     */
    private function productCounts(array $ids, array $final): array
    {
        $out = [];
        $missing = [];
        foreach ($ids as $id) {
            $hit = Cache::get(self::cacheKey($id));
            $hit === null ? $missing[] = $id : $out[$id] = $hit;
        }
        if ($missing !== []) {
            $rows = DB::table('card_settlement_rows')
                ->whereIn('card_settlement_report_id', $missing)
                ->where('amount_cents', '>', 0)
                ->groupBy('card_settlement_report_id', 'product')
                ->selectRaw("card_settlement_report_id AS id, COALESCE(product, '?') AS product, COUNT(*) AS n")
                ->get();
            foreach ($missing as $id) {
                $out[$id] = [];
            }
            foreach ($rows as $r) {
                $out[$r->id][$r->product] = (int) $r->n;
            }
            foreach ($missing as $id) {
                if (in_array($id, $final, true) && $out[$id] !== []) {
                    Cache::forever(self::cacheKey($id), $out[$id]);
                }
            }
        }

        return $out;
    }

    public static function cacheKey(int $reportId): string
    {
        return 'accounts:nets-products:'.$reportId;
    }

    private static function median(array $xs): float
    {
        sort($xs);
        $n = count($xs);
        if ($n === 0) {
            return 0;
        }

        return $n % 2 ? (float) $xs[intdiv($n, 2)] : ($xs[$n / 2 - 1] + $xs[$n / 2]) / 2;
    }
}
