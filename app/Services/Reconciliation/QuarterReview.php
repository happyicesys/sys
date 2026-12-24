<?php

namespace App\Services\Reconciliation;

use App\Models\Accounting\OperatorGstTerm;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Everything the GST tab shows for one quarter: the figures, the months, and the to-do list
 * that decides "Ready to file". Each to-do is a key (the English sentence, translated on the
 * page) with its values, so the server never builds wording.
 */
class QuarterReview
{
    public function __construct(
        private GstReturn $gst,
        private NetsFileCoverage $nets,
    ) {}

    public function build(GstQuarter $q, ?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today();
        $figures = $this->gst->forRange($q->start(), $q->end());
        $files = $this->nets->forRange($q->start(), $q->end(), $today);

        $months = [];
        foreach ($q->months() as $m) {
            $f = $this->gst->forRange($m, $m->endOfMonth()->startOfDay());
            $months[] = ['month' => $m->format('Y-m'), 'box1' => $f['box1'], 'box2' => $f['box2'], 'box6' => $f['box6'],
                'sales' => $f['sales'], 'failed_kept' => $f['failed_kept'], 'refunds' => $f['refunds']];
        }

        $todo = [];
        if (OperatorGstTerm::query()->doesntExist()) {
            $todo[] = ['key' => 'Set up which operators are on this GST return, and at what rate.', 'params' => [], 'action' => 'settings', 'blocks' => true];
        }
        $notBuilt = $this->daysNotBuilt($q, $today);
        if ($notBuilt > 0) {
            $todo[] = [
                'key' => ':count days of this quarter are not worked out yet, so the figures are too low. Press Refresh and wait a few minutes.',
                'params' => ['count' => $notBuilt], 'action' => null, 'blocks' => true,
            ];
        }
        foreach ($figures['undecided'] as $op) {
            $todo[] = [
                'key' => ':operator sold :amount this quarter, and how it goes on the GST return is not decided yet.',
                'params' => ['operator' => $op['code']], 'money' => ['amount' => $op['net']],
                'action' => 'settings', 'blocks' => true,
            ];
        }
        foreach ($files['days'] as $day) {
            $item = match ($day['state']) {
                NetsFileCoverage::MISSING => ['key' => 'The NETS file for :date is missing.', 'action' => 'upload'],
                NetsFileCoverage::UNSYNCED => ['key' => 'The NETS file for :date is in but not synced yet.', 'action' => 'open_report'],
                NetsFileCoverage::INCOMPLETE => ['key' => 'The NETS file for :date looks incomplete: :product has :count lines, usually about :usual.', 'action' => 'incomplete'],
                default => null,
            };
            if ($item === null) {
                continue;
            }
            $short = $day['short'][0] ?? null;
            $todo[] = $item + [
                'params' => ['date' => $day['date']] + ($short ? ['product' => $short['product'], 'count' => $short['count'], 'usual' => $short['usual']] : []),
                'date' => $day['date'],
                'report_id' => collect($day['reports'])->firstWhere('duplicate', false)['id'] ?? null,
                'blocks' => true,
            ];
        }
        if ($files['first_file'] && $files['first_file'] > $q->start()->toDateString()) {
            $todo[] = [
                'key' => 'There are no NETS files before :date, so card sales before then cannot be checked against NETS.',
                'params' => ['date' => $files['first_file']], 'action' => null, 'blocks' => false,
            ];
        }

        $ended = $today->gt($q->end());
        $blocking = collect($todo)->where('blocks', true)->count();

        return [
            'quarter' => [
                'key' => $q->key(),
                'from' => $q->start()->toDateString(),
                'to' => $q->end()->toDateString(),
                'due' => $q->due()->toDateString(),
                'ended' => $ended,
                'days_to_due' => $ended ? (int) $today->diffInDays($q->due(), false) : null,
            ],
            'status' => ! $ended ? 'running' : ($blocking > 0 ? 'todo' : 'ready'),
            'blocking' => $blocking,
            'figures' => $figures,
            'months' => $months,
            'todo' => $todo,
            'files' => $files,
        ];
    }

    /**
     * Finished days of the quarter with no totals, or totals made before the day was over. Such a day
     * counts as nothing (or half) in the figures, so the quarter must never read "Ready to file" with one
     * (audit 2026-12-24: 27 of 84 days were built and nothing on the page said so).
     */
    private function daysNotBuilt(GstQuarter $q, CarbonImmutable $today): int
    {
        $last = min($q->end()->startOfDay(), $today->startOfDay()->subDay());
        $built = DB::table('accounting_day_totals')
            ->whereBetween('day', [$q->start()->toDateString(), $last->toDateString()])
            ->groupBy('day')
            ->selectRaw('day, MAX(built_at) AS built_at')
            ->pluck('built_at', 'day')
            ->mapWithKeys(fn ($at, $day) => [substr((string) $day, 0, 10) => (string) $at]);

        $missing = 0;
        for ($d = $q->start()->startOfDay(); $d->lte($last); $d = $d->addDay()) {
            if (($built[$d->toDateString()] ?? '') < $d->addDay()->toDateString()) {
                $missing++;
            }
        }

        return $missing;
    }
}
