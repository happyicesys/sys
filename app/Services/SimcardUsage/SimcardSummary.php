<?php

namespace App\Services\SimcardUsage;

use App\Models\CardTerminalUnit;
use App\Models\Simcard;
use App\Models\SimcardUsageDaily;
use App\Models\Telco;
use App\Models\Vend;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * The SIM card page's summary (Brian, 2026-11-06): one rule for the cards on
 * top, the filter each card applies, the per-row figures and the alerts
 * (simcards:alerts). Everything is worked out from simcards.usage_* (the
 * latest reading) and simcard_usage_dailies (the history), over a few hundred
 * SIMs, so it is done in PHP in one pass.
 */
class SimcardSummary
{
    /** The cards, in screen order. Each is also a `flag` filter on the page. */
    public const FLAGS = [
        'activated', 'on_machine', 'used_today', 'used_yesterday',
        'silent', 'low_balance', 'expiring', 'check', 'no_data',
    ];

    /** @var array<int, array<string, mixed>>|null */
    protected ?array $metrics = null;

    protected CarbonInterface $now;

    public function __construct(protected ?int $telcoId = null, ?CarbonInterface $now = null)
    {
        $this->now = $now ?? now();
    }

    public static function config(string $key): mixed
    {
        return config('simcard_usage.summary.'.$key);
    }

    /**
     * Figures for every SIM in scope, keyed by simcard id.
     *
     * @return array<int, array<string, mixed>>
     */
    public function metrics(): array
    {
        if ($this->metrics !== null) {
            return $this->metrics;
        }

        $today = $this->now->toDateString();
        $yesterday = $this->now->copy()->subDay()->toDateString();
        $avgDays = (int) self::config('average_days');
        $avgFrom = $this->now->copy()->subDays($avgDays)->toDateString();

        $simcards = Simcard::query()
            ->with('telco:id,name,usage_provider,quota_mb')
            ->when($this->telcoId, fn ($q, $id) => $q->where('telco_id', $id))
            ->get(['id', 'code', 'telco_id', 'usage_status', 'usage_expire_at', 'usage_used_mb', 'usage_balance_mb',
                'usage_package_name', 'usage_last_used_at', 'usage_synced_at']);
        $ids = $simcards->pluck('id');

        // Vend keeps its operator scope, so a restricted viewer counts only the
        // machines they may see — the same rule as the Machine ID column.
        $machines = Vend::query()
            ->whereIn('simcard_id', $ids)
            ->get(['id', 'simcard_id'])
            ->countBy('simcard_id');
        $terminals = CardTerminalUnit::query()
            ->whereIn('simcard_id', $ids)
            ->pluck('simcard_id')
            ->flip();

        $recent = SimcardUsageDaily::query()
            ->whereIn('simcard_id', $ids)
            ->whereIn('date', [$today, $yesterday])
            ->get(['simcard_id', 'date', 'delta_mb'])
            ->groupBy('simcard_id');
        $averages = SimcardUsageDaily::query()
            ->whereIn('simcard_id', $ids)
            ->where('date', '>=', $avgFrom)
            ->where('date', '<', $today)
            ->selectRaw('simcard_id, SUM(delta_mb) AS mb, COUNT(*) AS days')
            ->groupBy('simcard_id')
            ->get()
            ->keyBy('simcard_id');

        $historyReady = $this->historyReady();
        $silentHours = (int) self::config('silent_hours');
        $lowPct = (float) self::config('low_balance_pct');
        $expiringDays = (int) self::config('expiring_days');
        $minDaysForProjection = (int) self::config('min_days_for_projection');

        $metrics = [];
        foreach ($simcards as $sim) {
            $hasApi = (bool) $sim->telco?->usage_provider;
            $days = $recent->get($sim->id, collect())->keyBy(fn ($row) => $row->date->toDateString());
            $usedToday = $days->get($today)?->delta_mb;
            $usedYesterday = $days->get($yesterday)?->delta_mb;

            $avgRow = $averages->get($sim->id);
            $avgDaysSeen = (int) ($avgRow->days ?? 0);
            $avg = $avgDaysSeen > 0 ? round((float) $avgRow->mb / $avgDaysSeen, 2) : null;

            $used = $sim->usage_used_mb;
            $balance = $sim->usage_balance_mb;
            $total = ($used !== null && $balance !== null) ? round($used + $balance, 2) : null;
            $balancePct = ($total && $balance !== null) ? round($balance / $total * 100, 1) : null;

            $runsOutOn = null;
            if ($balance !== null && $avg && $avg > 0 && $avgDaysSeen >= $minDaysForProjection) {
                $runsOutOn = $this->now->copy()->startOfDay()->addDays((int) ceil($balance / $avg));
            }
            $expireAt = $sim->usage_expire_at;
            $daysLeft = $expireAt ? (int) floor($this->now->diffInDays($expireAt, false)) : null;

            $machineCount = (int) ($machines[$sim->id] ?? 0);
            $activated = $sim->usage_status === 'Activated';

            $checks = [];
            if ($activated && $machineCount === 0 && ! $terminals->has($sim->id)) {
                $checks[] = 'activated_no_machine';
            }
            if ($machineCount > 1) {
                $checks[] = 'many_machines';
            }
            if ($hasApi && $sim->usage_status && ! $activated && $machineCount > 0) {
                $checks[] = 'not_activated_in_machine';
            }
            if ($this->packageDiffers($sim->telco, $total)) {
                $checks[] = 'package_differs';
            }

            $silent = $activated && $machineCount > 0 && $historyReady
                && (! $sim->usage_last_used_at || $sim->usage_last_used_at->lt($this->now->copy()->subHours($silentHours)));
            $low = ($balancePct !== null && $balancePct < $lowPct)
                || ($balance !== null && $balance <= 0 && $used !== null)
                || ($runsOutOn && $expireAt && $runsOutOn->lt($expireAt));
            $expiring = $expireAt && $expireAt->gt($this->now) && $expireAt->lte($this->now->copy()->addDays($expiringDays));

            $metrics[$sim->id] = [
                'has_api' => $hasApi,
                'used_today_mb' => $usedToday,
                'used_yesterday_mb' => $usedYesterday,
                'avg_daily_mb' => $avg,
                'total_mb' => $total,
                'balance_pct' => $balancePct,
                'runs_out_on' => $runsOutOn?->toDateString(),
                'expire_days_left' => $daysLeft,
                'machine_count' => $machineCount,
                'checks' => $checks,
                'flags' => [
                    'activated' => $activated,
                    'on_machine' => $machineCount > 0,
                    'used_today' => $usedToday > 0,
                    'used_yesterday' => $usedYesterday > 0,
                    'silent' => $silent,
                    'low_balance' => (bool) $low,
                    'expiring' => (bool) $expiring,
                    'check' => $checks !== [],
                    'no_data' => ! $hasApi,
                ],
            ];
        }

        return $this->metrics = $metrics;
    }

    /** @return array<string, int> card counts, plus 'registered' */
    public function counts(): array
    {
        $metrics = collect($this->metrics());
        $counts = ['registered' => $metrics->count()];
        foreach (self::FLAGS as $flag) {
            $counts[$flag] = $metrics->filter(fn ($m) => $m['flags'][$flag])->count();
        }

        return $counts;
    }

    /** @return list<int> the SIMs a card filter keeps */
    public function idsWithFlag(string $flag): array
    {
        return collect($this->metrics())
            ->filter(fn ($m) => $m['flags'][$flag] ?? false)
            ->keys()
            ->all();
    }

    /**
     * The daily graph: per day, SIMs that passed data, SIMs that reported, of
     * those how many sat in a machine, and the MB used.
     *
     * @return list<array{date:string, connected:int, reporting:int, on_machine:int, mb:float}>
     */
    public function graph(int $days = 30): array
    {
        $from = $this->now->copy()->subDays($days - 1)->toDateString();

        $rows = SimcardUsageDaily::query()
            ->where('simcard_usage_dailies.date', '>=', $from)
            ->when($this->telcoId, function ($q, $id) {
                $q->join('simcards', 'simcards.id', '=', 'simcard_usage_dailies.simcard_id')
                    ->where('simcards.telco_id', $id);
            })
            ->selectRaw('simcard_usage_dailies.date AS day,
                SUM(simcard_usage_dailies.delta_mb > 0) AS connected,
                COUNT(*) AS reporting,
                SUM(simcard_usage_dailies.vend_id IS NOT NULL) AS on_machine,
                SUM(simcard_usage_dailies.delta_mb) AS mb')
            ->groupBy('day')
            ->get()
            ->keyBy(fn ($row) => Carbon::parse($row->day)->toDateString());

        $out = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $date = $this->now->copy()->subDays($i)->toDateString();
            $row = $rows->get($date);
            $out[] = [
                'date' => $date,
                'connected' => (int) ($row->connected ?? 0),
                'reporting' => (int) ($row->reporting ?? 0),
                'on_machine' => (int) ($row->on_machine ?? 0),
                'mb' => round((float) ($row->mb ?? 0), 1),
            ];
        }

        return $out;
    }

    /** The first day with history, or null before the first sync that kept any. */
    public static function historySince(): ?string
    {
        // Rows are only ever added going forward, so the first id is the first day
        // (primary key, no scan of the history).
        $first = SimcardUsageDaily::query()->orderBy('id')->value('date');

        return $first ? Carbon::parse($first)->toDateString() : null;
    }

    /**
     * "Silent for 24 h" needs 24 h of watching: before that every SIM would
     * read silent, because the last-used time only starts being kept now.
     */
    protected function historyReady(): bool
    {
        $first = SimcardUsageDaily::query()->orderBy('id')->value('created_at');

        return $first && Carbon::parse($first)->lte($this->now->copy()->subHours((int) self::config('silent_hours')));
    }

    /**
     * The telco's package is not the one mark1 names: the API's package size
     * (used + balance) is off the package's quota by more than the tolerance.
     * Only where both are known (VoicePing Singtel sends no balance).
     */
    protected function packageDiffers(?Telco $telco, ?float $totalMb): bool
    {
        if (! $telco?->quota_mb || ! $totalMb) {
            return false;
        }

        return abs($totalMb - $telco->quota_mb) > $telco->quota_mb * (float) self::config('package_tolerance_pct') / 100;
    }
}
