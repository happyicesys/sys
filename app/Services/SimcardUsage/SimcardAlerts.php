<?php

namespace App\Services\SimcardUsage;

use App\Models\Simcard;
use App\Models\SimcardUsageDaily;
use App\Models\Vend;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * What about the SIMs needs a person (Brian, 2026-11-06: "alert on high surge
 * and data finishing"). simcards:alerts emails it; the sections reuse
 * SimcardSummary's rules, so the email and the page's cards always agree.
 */
class SimcardAlerts
{
    public function __construct(protected ?CarbonInterface $now = null)
    {
        $this->now = $now ?? now();
    }

    /**
     * SIMs whose use on $date is above the multiplier × their daily average
     * over the days before it, and above the MB floor.
     *
     * @return Collection<int, array{simcard_id:int, mb:float, avg:float}>
     */
    public function surges(string $date): Collection
    {
        $multiplier = (float) config('simcard_usage.alerts.surge_multiplier');
        $minMb = (float) config('simcard_usage.alerts.surge_min_mb');
        $minDays = (int) config('simcard_usage.alerts.surge_min_days');
        $avgDays = (int) config('simcard_usage.summary.average_days');
        $from = \Carbon\Carbon::parse($date)->subDays($avgDays)->toDateString();

        $day = SimcardUsageDaily::query()->where('date', $date)->where('delta_mb', '>', $minMb)
            ->pluck('delta_mb', 'simcard_id');
        if ($day->isEmpty()) {
            return collect();
        }

        $before = SimcardUsageDaily::query()
            ->whereIn('simcard_id', $day->keys())
            ->where('date', '>=', $from)
            ->where('date', '<', $date)
            ->selectRaw('simcard_id, SUM(delta_mb) AS mb, COUNT(*) AS days')
            ->groupBy('simcard_id')
            ->get()
            ->keyBy('simcard_id');

        return $day->map(function ($mb, $simcardId) use ($before, $minDays, $multiplier) {
            $row = $before->get($simcardId);
            if (! $row || (int) $row->days < $minDays) {
                return null;
            }
            $avg = (float) $row->mb / (int) $row->days;

            return $mb > $avg * $multiplier
                ? ['simcard_id' => (int) $simcardId, 'mb' => round((float) $mb, 1), 'avg' => round($avg, 1)]
                : null;
        })->filter()->values();
    }

    /**
     * @param  bool  $surgeOnly  today's surges only (the hourly run)
     * @return list<array{key:string, title:string, action:string, items:list<array{simcard_id:int, text:string, url:string}>}>
     */
    public function sections(bool $surgeOnly = false): array
    {
        $today = $this->now->toDateString();
        $yesterday = $this->now->copy()->subDay()->toDateString();

        $surges = $surgeOnly ? $this->surges($today) : $this->surges($yesterday);
        $summary = $surgeOnly ? null : new SimcardSummary(null, $this->now);
        $metrics = $summary?->metrics() ?? [];

        $ids = $surges->pluck('simcard_id')->merge(array_keys(array_filter(
            $metrics,
            fn ($m) => $m['flags']['low_balance'] || $m['flags']['expiring'] || $m['flags']['silent'] || $m['flags']['check']
        )))->unique();
        $sims = Simcard::query()->with('telco:id,name')->whereIn('id', $ids)->get()->keyBy('id');
        $machines = Vend::withoutGlobalScopes()->whereIn('simcard_id', $ids)->orderBy('id')
            ->get(['id', 'code', 'code_prefix', 'simcard_id', 'is_online'])->groupBy('simcard_id');

        $label = function (int $id) use ($sims, $machines): string {
            $sim = $sims->get($id);
            $vends = $machines->get($id, collect())->map(fn ($v) => $v->codeLabel().($v->is_online ? '' : ' (offline)'))->implode(', ');

            return trim(($sim?->code ?? "#{$id}").' · '.($sim?->telco?->name ?? '—').' · '.($vends !== '' ? 'machine '.$vends : 'no machine'));
        };
        $url = fn (int $id) => url('/simcards?code='.urlencode((string) $sims->get($id)?->code));

        $sections = [];
        if ($surges->isNotEmpty()) {
            $sections[] = [
                'key' => 'surge',
                'title' => $surgeOnly ? 'Data surge today' : 'Data surge yesterday',
                'action' => 'Far above the SIM\'s usual daily use. Check the machine (stuck download, video, a SIM moved into a router).',
                'items' => $surges->map(fn ($s) => [
                    'simcard_id' => $s['simcard_id'],
                    'text' => $label($s['simcard_id']).sprintf(' — %.1f MB (usual %.1f MB/day)', $s['mb'], $s['avg']),
                    'url' => $url($s['simcard_id']),
                ])->all(),
            ];
        }
        if ($surgeOnly) {
            return $sections;
        }

        $pick = fn (string $flag) => collect($metrics)->filter(fn ($m) => $m['flags'][$flag])->keys();

        $items = $pick('low_balance')->map(function ($id) use ($metrics, $sims, $label, $url) {
            $m = $metrics[$id];
            $sim = $sims->get($id);
            $text = $label($id).sprintf(' — %.0f MB left', $sim?->usage_balance_mb ?? 0)
                .($m['balance_pct'] !== null ? sprintf(' (%.0f%%)', $m['balance_pct']) : '')
                .($m['runs_out_on'] ? ', runs out about '.$m['runs_out_on'] : '')
                .($sim?->usage_expire_at ? ', package expires '.$sim->usage_expire_at->toDateString() : '');

            return ['simcard_id' => $id, 'text' => $text, 'url' => $url($id)];
        });
        if ($items->isNotEmpty()) {
            $sections[] = ['key' => 'low_balance', 'title' => 'Data running out', 'action' => 'Under '.config('simcard_usage.summary.low_balance_pct').'% left, or at this rate it runs out before the package expires. Top up or move the machine to a bigger package.', 'items' => $items->values()->all()];
        }

        $items = $pick('expiring')->map(fn ($id) => [
            'simcard_id' => $id,
            'text' => $label($id).' — expires '.$sims->get($id)?->usage_expire_at?->toDateString(),
            'url' => $url($id),
        ]);
        if ($items->isNotEmpty()) {
            $sections[] = ['key' => 'expiring', 'title' => 'Package expiring', 'action' => 'Expires within '.config('simcard_usage.summary.expiring_days').' days. Renew it or plan the swap.', 'items' => $items->values()->all()];
        }

        $items = $pick('silent')->map(fn ($id) => [
            'simcard_id' => $id,
            'text' => $label($id).' — last data '.($sims->get($id)?->usage_last_used_at?->format('Y-m-d H:i') ?? 'not seen since tracking began'),
            'url' => $url($id),
        ]);
        if ($items->isNotEmpty()) {
            $sections[] = ['key' => 'silent', 'title' => 'Silent SIMs', 'action' => 'In a machine but no data for '.config('simcard_usage.summary.silent_hours').' h. The machine may be on another link, off, or the SIM may be dead.', 'items' => $items->values()->all()];
        }

        $items = $pick('check')->map(fn ($id) => [
            'simcard_id' => $id,
            'text' => $label($id).' — '.implode(', ', array_map(
                fn ($c) => \App\Http\Controllers\SimcardController::CHECK_LABELS[$c] ?? $c,
                $metrics[$id]['checks']
            ))
            .(in_array('package_differs', $metrics[$id]['checks'], true) && $sims->get($id)?->usage_package_name
                ? ' (telco: '.$sims->get($id)->usage_package_name.')' : ''),
            'url' => $url($id),
        ]);
        if ($items->isNotEmpty()) {
            $sections[] = ['key' => 'check', 'title' => 'Needs checking', 'action' => 'mark1 and the telco disagree about this SIM. Fix the binding or the package on the SIM Card page.', 'items' => $items->values()->all()];
        }

        return $sections;
    }
}
