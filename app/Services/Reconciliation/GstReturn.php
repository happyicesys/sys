<?php

namespace App\Services\Reconciliation;

use App\Models\Accounting\AccountingDayTotal;
use App\Models\Accounting\OperatorGstTerm as Term;
use App\Models\Operator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The GST F5 figures for a date range, from accounting_day_totals and operator_gst_terms only.
 *
 * Rules (plan section 4):
 *   - The amount is what the customer paid, GST inside it. GST = net × rate ÷ (100 + rate), worked
 *     ONCE per rate on the period's total (never summed from rounded rows), integer cents, half up.
 *   - Net = sales (incl. failed vends whose money the rail kept) − manual refunds paid.
 *   - Each day of each operator takes the GST term in force that day; no term = not on this return.
 *   - Box 1 = standard-rated supplies before GST, Box 2 = zero-rated, Box 3 = exempt, Box 6 = output
 *     tax. Boxes 5 and 7 (purchases, input tax) come from the accounting software.
 */
class GstReturn
{
    /**
     * @return array{
     *   box1: int, box2: int, box3: int, box6: int,
     *   sales: int, failed_kept: int, refunds: int, built_at: ?string,
     *   rails: array<string, int>, by_rate: array<int, array{rate_bps: int, net: int, gst: int}>,
     *   operators: array<int, array<string, mixed>>, undecided: array<int, array<string, mixed>>,
     *   excluded: array<int, array<string, mixed>>
     * }
     */
    public function forRange(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = DB::table('accounting_day_totals')
            ->whereBetween('day', [$from->toDateString(), $to->toDateString()])
            ->groupBy('day', 'operator_id', 'kind', 'rail')
            ->selectRaw('day, operator_id, kind, rail, SUM(txn_count) AS n, SUM(gross_cents) AS gross, MAX(built_at) AS built_at')
            ->get();

        $terms = Term::query()
            ->whereIn('operator_id', $rows->pluck('operator_id')->unique()->all() ?: [0])
            ->orderBy('effective_from')
            ->get()
            ->groupBy('operator_id');

        $names = Operator::query()->whereIn('id', $rows->pluck('operator_id')->unique()->all() ?: [0])
            ->pluck('code', 'id');

        $ops = [];        // operator_id => figures
        $buckets = [];    // "treatment|rate" => net cents
        $rails = [];
        $sales = $failed = $refunds = 0;
        $builtAt = null;

        foreach ($rows as $r) {
            $term = $this->termOn($terms->get($r->operator_id), (string) $r->day);
            $treatment = $term?->treatment ?? 'none';
            $rate = $treatment === Term::STANDARD ? (int) $term->rate_bps : 0;
            $gross = (int) $r->gross;
            $signed = $r->kind === AccountingDayTotal::KIND_MANUAL_REFUND ? -$gross : $gross;

            $op = &$ops[$r->operator_id];
            $op ??= [
                'operator_id' => (int) $r->operator_id,
                'code' => $names[$r->operator_id] ?? ('#'.$r->operator_id),
                'treatments' => [],
                'sales' => 0, 'failed_kept' => 0, 'refunds' => 0, 'net' => 0, 'count' => 0,
            ];
            $op['treatments'][$treatment] = ($op['treatments'][$treatment] ?? 0) + $signed;
            $op['net'] += $signed;
            if ($r->kind === AccountingDayTotal::KIND_MANUAL_REFUND) {
                $op['refunds'] += $gross;
            } elseif ($r->kind === DayTotalsBuilder::KIND_FAILED_KEPT) {
                $op['failed_kept'] += $gross;
                $op['count'] += (int) $r->n;
            } else {
                $op['sales'] += $gross;
                $op['count'] += (int) $r->n;
            }
            unset($op);

            $builtAt = max($builtAt ?? '', (string) $r->built_at);

            if (! in_array($treatment, [Term::STANDARD, Term::ZERO_RATED, Term::EXEMPT], true)) {
                continue;
            }
            $key = $treatment.'|'.$rate;
            $buckets[$key] = ($buckets[$key] ?? 0) + $signed;
            if ($r->kind === AccountingDayTotal::KIND_MANUAL_REFUND) {
                $refunds += $gross;
            } else {
                $r->kind === DayTotalsBuilder::KIND_FAILED_KEPT ? $failed += $gross : $sales += $gross;
                $rails[$r->rail] = ($rails[$r->rail] ?? 0) + $gross;
            }
        }

        $box1 = $box2 = $box3 = $box6 = 0;
        $byRate = [];
        foreach ($buckets as $key => $net) {
            [$treatment, $rate] = explode('|', $key);
            $rate = (int) $rate;
            if ($treatment === Term::STANDARD) {
                $gst = self::gstIn($net, $rate);
                $box1 += $net - $gst;
                $box6 += $gst;
                $byRate[] = ['rate_bps' => $rate, 'net' => $net, 'gst' => $gst];
            } elseif ($treatment === Term::ZERO_RATED) {
                $box2 += $net;
            } else {
                $box3 += $net;
            }
        }

        // An operator whose rule changes inside the quarter sits in more than one list, each with
        // only the days that list's treatment covered (XO undecided in October, standard from November).
        $group = function (array $treatments) use ($ops): array {
            $out = [];
            foreach ($ops as $op) {
                $part = array_intersect_key($op['treatments'], array_flip($treatments));
                if ($part === []) {
                    continue;
                }
                $out[] = ['treatments' => array_keys($part), 'net' => array_sum($part)] + $op;
            }
            usort($out, fn ($a, $b) => $b['net'] <=> $a['net']);

            return $out;
        };

        return [
            'box1' => $box1,
            'box2' => $box2,
            'box3' => $box3,
            'box6' => $box6,
            'sales' => $sales,
            'failed_kept' => $failed,
            'refunds' => $refunds,
            'rails' => $rails,
            'by_rate' => $byRate,
            'built_at' => $builtAt ?: null,
            'operators' => $group([Term::STANDARD, Term::ZERO_RATED, Term::EXEMPT]),
            'undecided' => $group([Term::UNDECIDED]),
            'excluded' => $group([Term::NOT_OUR_SALE, 'none']),
        ];
    }

    /** GST inside a GST-inclusive amount: net × bps ÷ (10000 + bps), half away from zero. */
    public static function gstIn(int $amount, int $rateBps): int
    {
        if ($rateBps <= 0 || $amount === 0) {
            return 0;
        }
        $den = 10000 + $rateBps;
        $abs = intdiv(2 * abs($amount) * $rateBps + $den, 2 * $den);

        return $amount < 0 ? -$abs : $abs;
    }

    private function termOn($terms, string $day): ?Term
    {
        $found = null;
        foreach ($terms ?? [] as $t) {
            if ($t->effective_from->toDateString() <= $day) {
                $found = $t;
            }
        }

        return $found;
    }
}
