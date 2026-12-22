<?php

namespace App\Http\Controllers;

use App\Http\Resources\CashBackResource;
use App\Models\CashBack;
use App\Models\CashBackCampaign;
use App\Models\Operator;
use App\Models\Scopes\OperatorVendFilterScope;
use App\Models\Vend;
use App\Models\VendTransaction;
use App\Services\CashBack\CashBackChains;
use App\Services\CashBack\CashBackCode;
use App\Services\CashBack\CashBackProgram;
use App\Services\Vend\MachineNudgePacer;
use App\Support\OperatorScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Machine Management → Cash Back (Brian, 2026-12-08, CASH_BACK_PLAN_2026-12-08.md): the operator's settings (percent
 * or fixed amount, cap, minimum spend, days, wait), the figures (issued / used / lost / outstanding) and every code.
 */
class CashBackController extends Controller
{
    public function index(Request $request): Response
    {
        $ownerId = $this->ownerOperatorId();
        $campaign = CashBackCampaign::query()->where('operator_id', $ownerId)->first();

        return Inertia::render('CashBack/Index', [
            'campaign' => fn () => $campaign ? $this->campaignPayload($campaign) : null,
            'machines' => fn () => $this->machineOptions($ownerId),
            'operatorSwitches' => fn () => $this->operatorSwitches($ownerId),
            'minVendingApkVersion' => CashBackProgram::minVendingApk(),
            'keypadMinVendingApkVersion' => CashBackProgram::keypadMinVendingApk(),
            'voucherActive' => fn () => CashBackProgram::conflict($ownerId, 'cash_back') !== null,
            'currency' => fn () => $this->currency($ownerId),
            'summary' => fn () => $this->summary($request),
            'results' => fn () => $this->results($request),
            'codes' => fn () => CashBackResource::collection($this->codeQuery($request)
                ->with([
                    'vend:id,code,code_prefix,customer_id', 'vend.customer:id,name',
                    'redeemedVend:id,code,code_prefix,customer_id', 'redeemedVend.customer:id,name',
                ])
                ->orderByDesc('earned_at')->orderByDesc('id')
                ->paginate(50)
                ->withQueryString()),
            'filters' => $request->only(['code', 'status', 'from', 'to', 'vend_id', 'rail', 'tab'])
                + ['source' => $this->source($request), 'operators' => $this->operatorIds($request)],
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'is_active' => ['required', 'boolean'],
            'is_redeem_enabled' => ['required', 'boolean'],
            'reward_type' => ['required', 'in:percent,fixed'],
            'percent' => ['required_if:reward_type,percent', 'integer', 'min:1', 'max:50'],
            'fixed_cents' => ['required_if:reward_type,fixed', 'integer', 'min:1', 'max:100000'],
            'max_cents' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'min_spend_cents' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'expiry_days' => ['required', 'integer', 'min:1', 'max:'.(int) config('cash_back.max_expiry_days', 60)],
            // Level 2 (Brian, 2026-12-11): less, for longer. 0 days = no level 2.
            'expiry_days_2' => ['nullable', 'integer', 'min:0', 'max:'.(int) config('cash_back.max_expiry_days', 60)],
            'percent_2' => ['nullable', 'integer', 'min:1', 'max:50'],
            'fixed_cents_2' => ['nullable', 'integer', 'min:1', 'max:100000'],
            // Happy Hour items' own percent, the same at both levels (Brian, 2026-12-23). Blank or 0 = they earn nothing.
            'happy_hour_percent' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:50'],
            'wait_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
            // Keypad and cash sales (Brian, 2026-12-15): off by default; blank figures = the same as the touch screen.
            'is_keypad_earn' => ['sometimes', 'boolean'],
            'keypad_percent' => ['nullable', 'integer', 'min:1', 'max:50'],
            'keypad_fixed_cents' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'keypad_percent_2' => ['nullable', 'integer', 'min:1', 'max:50'],
            'keypad_fixed_cents_2' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'excluded_vend_ids' => ['array'],
            'excluded_vend_ids.*' => ['integer'],
        ]);
        $days2 = (int) ($data['expiry_days_2'] ?? 0);
        if ($days2 > 0) {
            $errors = [];
            if ($days2 <= (int) $data['expiry_days']) {
                $errors['expiry_days_2'] = __('Level 2 must run longer than level 1.');
            }
            if ($data['reward_type'] === 'percent' && ! (($data['percent_2'] ?? 0) > 0 && $data['percent_2'] < ($data['percent'] ?? 0))) {
                $errors['percent_2'] = __('Level 2 must give less than level 1.');
            }
            if ($data['reward_type'] === 'fixed' && ! (($data['fixed_cents_2'] ?? 0) > 0 && $data['fixed_cents_2'] < ($data['fixed_cents'] ?? 0))) {
                $errors['fixed_cents_2'] = __('Level 2 must give less than level 1.');
            }
            // The keypad's own level 2 against its own level 1 (a blank figure = the touch screen's).
            $kp1 = $data['reward_type'] === 'percent' ? ($data['keypad_percent'] ?? $data['percent'] ?? 0) : ($data['keypad_fixed_cents'] ?? $data['fixed_cents'] ?? 0);
            $kp2 = $data['reward_type'] === 'percent' ? ($data['keypad_percent_2'] ?? $data['percent_2'] ?? 0) : ($data['keypad_fixed_cents_2'] ?? $data['fixed_cents_2'] ?? 0);
            if (! isset($errors['percent_2']) && ! isset($errors['fixed_cents_2']) && ! ($kp2 > 0 && $kp2 < $kp1)) {
                $errors[$data['reward_type'] === 'percent' ? 'keypad_percent_2' : 'keypad_fixed_cents_2'] = __('Level 2 must give less than level 1.');
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
        }
        $ownerId = $this->ownerOperatorId();
        if ($data['is_active'] && ($why = CashBackProgram::conflict($ownerId, 'cash_back'))) {
            throw ValidationException::withMessages(['is_active' => $why]);
        }

        $campaign = CashBackCampaign::query()->firstOrNew(['operator_id' => $ownerId]);
        $campaign->fill([
            ...$data,
            'percent' => (int) ($data['percent'] ?? $campaign->percent ?? 8),
            'fixed_cents' => (int) ($data['fixed_cents'] ?? $campaign->fixed_cents ?? 100),
            'expiry_days_2' => $days2,
            'percent_2' => $data['percent_2'] ?? $campaign->percent_2,
            'fixed_cents_2' => $data['fixed_cents_2'] ?? $campaign->fixed_cents_2,
            'is_keypad_earn' => (bool) ($data['is_keypad_earn'] ?? $campaign->is_keypad_earn ?? false),
            'keypad_percent' => $data['keypad_percent'] ?? null,
            'keypad_fixed_cents' => $data['keypad_fixed_cents'] ?? null,
            'keypad_percent_2' => $data['keypad_percent_2'] ?? null,
            'keypad_fixed_cents_2' => $data['keypad_fixed_cents_2'] ?? null,
            'excluded_vend_ids' => array_values(array_unique(array_map('intval', $data['excluded_vend_ids'] ?? []))),
            'updated_by' => auth()->id(),
        ]);
        if (! $campaign->exists) {
            $campaign->created_by = auth()->id();
        }
        $campaign->save();

        // Every machine that can run it re-reads its settings, paced (MachineNudgePacer, 2026-11-26).
        app(MachineNudgePacer::class)->schedule(
            $this->campaignVends($ownerId)->filter(fn ($vend) => CashBackProgram::boardReason($vend) === null)->pluck('id'),
            MachineNudgePacer::CASH_BACK,
        );

        return back()->with('success', $campaign->is_active
            ? __('Cash Back settings saved. Customers earn Cash Back.')
            : __('Cash Back settings saved. Earning is off; codes already given can still be used.'));
    }

    public function void(Request $request, int $id): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:200']]);
        $cb = $this->visible($id);
        if (! in_array($cb->status, [CashBack::STATUS_ACTIVE, CashBack::STATUS_RESERVED], true)) {
            return back()->with('error', __('Only an unused Cash Back code can be voided.'));
        }
        $cb->forceFill([
            'status' => CashBack::STATUS_VOIDED,
            'voided_at' => Carbon::now(),
            'voided_by' => auth()->id(),
            'void_reason' => $data['reason'],
            'reserved_token' => null,
            'reserved_until' => null,
        ])->save();

        return back()->with('success', __('Cash Back #:id voided.', ['id' => $cb->id]));
    }

    public function extend(Request $request, int $id): RedirectResponse
    {
        $data = $request->validate(['days' => ['required', 'integer', 'min:1', 'max:'.(int) config('cash_back.max_expiry_days', 60)]]);
        $cb = $this->visible($id);
        if (in_array($cb->status, [CashBack::STATUS_REDEEMED, CashBack::STATUS_VOIDED], true) || $cb->balance_cents <= 0) {
            return back()->with('error', __('A used or voided Cash Back code cannot be extended.'));
        }
        $vend = Vend::withoutGlobalScopes()->find($cb->vend_id);
        $tz = $vend ? app(CashBackProgram::class)->timezone($vend) : (string) config('app.timezone');
        $from = $cb->expires_at->isPast() ? Carbon::now() : $cb->expires_at->copy();
        $until = CashBackProgram::expiresAt($from, (int) $data['days'], $tz);
        // A lookup only searches codes younger than the longest life a code may have.
        $limit = $cb->earned_at->copy()->addDays((int) config('cash_back.max_expiry_days', 60));
        $cb->forceFill(['expires_at' => $until->lt($limit) ? $until : $limit])->save();

        return back()->with('success', __('Cash Back #:id now runs until :date.', ['id' => $cb->id, 'date' => CashBack::shownAt($cb->expires_at)]));
    }

    private function visible(int $id): CashBack
    {
        return $this->scoped(CashBack::query())->whereKey($id)->firstOrFail();
    }

    private function codeQuery(Request $request)
    {
        $ids = $this->operatorIds($request);
        $query = CashBack::query()->whereIn('operator_id', $ids === [] ? [0] : $ids);
        if ($request->filled('code')) {
            // A code is looked up wherever it is: the dates do not hide it.
            $query->where('code', CashBackCode::clean((string) $request->input('code')));
        } else {
            // The same dates as the Results tab (one filter bar for both tabs, Brian 2026-12-13).
            [$from, $to] = $this->dateRange($request);
            $query->where('earned_at', '>=', $from->format('Y-m-d H:i:s'))
                ->where('earned_at', '<', $to->copy()->addDay()->format('Y-m-d H:i:s'));
        }
        if ($vendId = (int) $request->input('vend_id')) {
            $query->where('vend_id', $vendId);
        }
        if (in_array($rail = $request->input('rail'), self::RAILS, true)) {
            $query->where('pay_rail', $rail);
        }
        // Touch screen and keypad are never shown together (Brian, 2026-12-15); a code search finds either.
        if (! $request->filled('code')) {
            $query->where('source', $this->source($request));
        }
        $now = Carbon::now();
        match ($request->input('status')) {
            'active' => $query->open($now),
            'expired' => $query->whereIn('status', [CashBack::STATUS_ACTIVE, CashBack::STATUS_RESERVED])->where('balance_cents', '>', 0)->where('expires_at', '<=', $now),
            'redeemed' => $query->where('status', CashBack::STATUS_REDEEMED),
            'voided' => $query->where('status', CashBack::STATUS_VOIDED),
            'restored' => $query->whereNotNull('restored_at'),
            default => null,
        };

        return $query;
    }

    /** A viewer sees the codes of the operators they may see (an HIPL viewer: the group). */
    private function scoped($query)
    {
        $ids = OperatorScope::current();

        return $query->whereIn('operator_id', $ids === [] ? [0] : $ids);
    }

    /**
     * Plan §4: issued, used, lost (forfeited + expired unused) over the last 30 days, and what is still owed now.
     *
     * @return array<string, int>
     */
    private function summary(Request $request): array
    {
        $now = Carbon::now();
        $since = $now->copy()->subDays(30);
        $source = $this->source($request);
        $base = fn () => $this->scoped(CashBack::query())->where('source', $source)->where('status', '!=', CashBack::STATUS_VOIDED);
        $open = $this->scoped(CashBack::query())->where('source', $source)->open($now);

        return [
            'issued_30d_count' => $base()->where('earned_at', '>=', $since)->count(),
            // Level 1's amount: the most a code can be worth.
            'issued_30d_cents' => (int) $base()->where('earned_at', '>=', $since)->sum('amount_cents'),
            'used_30d_count' => $base()->where('redeemed_at', '>=', $since)->where('used_cents', '>', 0)->count(),
            'used_30d_cents' => (int) $base()->where('redeemed_at', '>=', $since)->sum('used_cents'),
            'lost_30d_cents' => (int) $base()->where('redeemed_at', '>=', $since)->sum('forfeited_cents')
                // An expired code had dropped to level 2 by then, when it had one.
                + (int) $base()->whereIn('status', [CashBack::STATUS_ACTIVE, CashBack::STATUS_RESERVED])
                    ->whereBetween('expires_at', [$since, $now])->sum(DB::raw('CASE WHEN tier1_until IS NULL THEN balance_cents ELSE COALESCE(balance2_cents, 0) END')),
            'outstanding_count' => (clone $open)->count(),
            // What the open codes take off today: level 1's amount, or level 2's once level 1 has ended.
            'outstanding_cents' => (int) (clone $open)->sum(DB::raw($this->valueNowSql($now))),
        ];
    }

    /**
     * The Results dashboard (Brian's partner, 2026-12-12): the codes given between two dates, followed to today — how
     * many were used (take-up), how long after the sale, the discount they took, what customers paid on the visit that
     * used them, and what is still owed. Voided codes are left out; whole and per machine.
     *
     * @return array<string, mixed>
     */
    private function results(Request $request): array
    {
        $tz = (string) config('app.timezone');
        [$from, $to] = $this->dateRange($request);
        $vendId = (int) $request->input('vend_id') ?: null;
        $rail = in_array($request->input('rail'), self::RAILS, true) ? $request->input('rail') : null;
        $now = Carbon::now();
        $at = DB::getPdo()->quote($now->copy()->setTimezone($tz)->format('Y-m-d H:i:s'));

        $query = $this->resultsQuery($request);
        ['used' => $used, 'secs' => $secs, 'level2' => $level2, 'unused' => $unused, 'same_day' => $sameDay] = CashBackChains::fragments();
        $select = [
            'COUNT(*) AS given_count',
            'COALESCE(SUM(cb.amount_cents), 0) AS given_cents',
            'COALESCE(SUM(cb.paid_cents), 0) AS earning_sales_cents',
            "COALESCE(SUM({$used}), 0) AS used_count",
            'COALESCE(SUM(cb.used_cents), 0) AS used_cents',
            'COALESCE(SUM(cb.forfeited_cents), 0) AS forfeited_cents',
            "COALESCE(SUM(CASE WHEN {$used} THEN rvt.amount END), 0) AS return_spend_cents",
            "AVG(CASE WHEN {$used} THEN {$secs} END) AS avg_seconds",
            "MIN(CASE WHEN {$used} THEN {$secs} END) AS min_seconds",
            "MAX(CASE WHEN {$used} THEN {$secs} END) AS max_seconds",
            // 2 h counts inside the same-day figure, not beside it (Brian 2026-12-14: how fast a code comes back; 12 h and
            // 24 h became one "same day" pill 2026-12-15). Later in level 1 = level 1, another day. 2 h is the same day
            // too (2026-12-16), so 2 h + the rest of the day + later in level 1 + level 2 = used: the graph's four parts.
            "COALESCE(SUM({$used} AND NOT ({$level2}) AND {$sameDay} AND {$secs} < 7200), 0) AS used_2h",
            "COALESCE(SUM({$used} AND NOT ({$level2}) AND {$sameDay}), 0) AS used_same_day",
            "COALESCE(SUM({$used} AND NOT ({$level2}) AND {$sameDay} AND {$secs} >= 7200), 0) AS used_same_day_after_2h",
            "COALESCE(SUM({$used} AND NOT ({$level2}) AND NOT ({$sameDay})), 0) AS used_level1",
            "COALESCE(SUM({$used} AND {$level2}), 0) AS used_level2",
            "COALESCE(SUM({$used} AND cb.redeemed_vend_id = cb.vend_id), 0) AS used_same_machine",
            "COALESCE(SUM({$used} AND cb.redeemed_vend_id <> cb.vend_id), 0) AS used_other_machine",
            "COALESCE(SUM({$unused} AND cb.expires_at > {$at}), 0) AS open_count",
            "COALESCE(SUM(CASE WHEN {$unused} AND cb.expires_at > {$at} THEN (CASE WHEN cb.tier1_until IS NULL OR cb.tier1_until > {$at} THEN cb.balance_cents ELSE COALESCE(cb.balance2_cents, 0) END) END), 0) AS open_cents",
            "COALESCE(SUM({$unused} AND cb.expires_at <= {$at}), 0) AS expired_count",
            "COALESCE(SUM(CASE WHEN {$unused} AND cb.expires_at <= {$at} THEN (CASE WHEN cb.tier1_until IS NULL THEN cb.balance_cents ELSE COALESCE(cb.balance2_cents, 0) END) END), 0) AS expired_cents",
        ];
        // Day 1, day 2 … after the sale day, each counted apart (Brian, 2026-12-17: "break down to D1 D2 D3 D4").
        $dayCount = $this->usedDayCount($query, $at);
        for ($n = 1; $n <= $dayCount; $n++) {
            $select[] = 'COALESCE(SUM('.CashBackChains::bucketSql("used_d{$n}", $at)."), 0) AS used_d{$n}";
        }
        $shape = function ($row): array {
            $out = [];
            foreach ((array) $row as $key => $value) {
                $out[$key] = $value === null ? null : (int) round((float) $value);
            }
            // One decimal: take-up runs in single figures, where whole percents would hide the trend (2026-12-13).
            $pct = $out['given_count'] > 0 ? round(100 * $out['used_count'] / $out['given_count'], 1) : null;
            $out['take_up_pct'] = $pct !== null && floor($pct) == $pct ? (int) $pct : $pct;

            return $out;
        };

        $total = $shape((clone $query)->selectRaw(implode(', ', $select))->first());
        $rows = (clone $query)->selectRaw('cb.vend_id, '.implode(', ', $select))->groupBy('cb.vend_id')->get();
        // Never a whole vends row (~28 KB of channel JSON): the label's columns and the Site's name.
        $labels = Vend::withoutGlobalScopes()->whereIn('id', $rows->pluck('vend_id'))
            ->with(['customer' => fn ($q) => $q->select('id', 'name')])
            ->get(['id', 'code', 'code_prefix', 'customer_id'])->keyBy('id');
        $machines = $rows->map(function ($row) use ($shape, $labels) {
            $vend = $labels->get($row->vend_id);

            return [
                'vend_id' => (int) $row->vend_id,
                'code' => $vend?->codeLabel() ?? (string) $row->vend_id,
                'site' => $vend?->customer?->name,
            ] + $shape($row);
        })->sortByDesc('given_count')->values()->all();

        // The graph (Brian, 2026-12-13): the same figures per day the codes were given, every day of the range.
        $byDay = (clone $query)->selectRaw('DATE(cb.earned_at) AS day, '.implode(', ', $select))
            ->groupByRaw('DATE(cb.earned_at)')->get()->keyBy(fn ($row) => (string) $row->day);
        $days = [];
        for ($d = $from->copy(); $d->lte($to) && count($days) < 400; $d->addDay()) {
            $row = $byDay->get($d->format('Y-m-d'));
            $days[] = ['date' => $d->format('Y-m-d')] + ($row ? $shape(collect((array) $row)->except('day')->all()) : $this->emptyDay($dayCount));
        }

        return [
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            'vend_id' => $vendId,
            'used_days' => $this->usedDays($query, $from, $to, $at, $request, $dayCount),
            // How many "used on day N" parts the figures carry (used_d1 … used_dN).
            'used_day_count' => $dayCount,
            'rail' => $rail,
            'source' => $this->source($request),
            'operators' => $this->operatorIds($request),
            'total' => $total,
            'machines' => $machines,
            'days' => $days,
        ];
    }

    /**
     * The second graph (Brian, 2026-12-17: "keep this one, add one of the use every day"): the SAME codes as the pills
     * (given between the dates), counted on the day each was USED, split into the four pills' parts, so the bars of the
     * whole graph add up to the pills. Runs from the first date to the last day a code was used (later than the range
     * end when codes given near it were used after it).
     *
     * @return array<int, array<string, int|string>>
     */
    private function usedDays($query, Carbon $from, Carbon $to, string $at, Request $request, int $dayCount): array
    {
        $parts = ['used_2h', 'used_same_day_after_2h', 'used_level1', 'used_level2'];
        for ($n = 1; $n <= $dayCount; $n++) {
            $parts[] = "used_d{$n}";
        }
        $select = ['COUNT(*) AS used_count', 'COALESCE(SUM(cb.used_cents), 0) AS used_cents', 'COALESCE(SUM(rvt.amount), 0) AS return_spend_cents'];
        foreach ($parts as $part) {
            $sql = CashBackChains::bucketSql($part, $at);
            $select[] = "COALESCE(SUM({$sql}), 0) AS {$part}";
            $select[] = "COALESCE(SUM(CASE WHEN {$sql} THEN cb.used_cents END), 0) AS {$part}_cents";
        }
        $rows = (clone $query)->whereRaw(CashBackChains::bucketSql('used', $at))
            ->selectRaw('DATE(cb.redeemed_at) AS day, '.implode(', ', $select))
            ->groupByRaw('DATE(cb.redeemed_at)')->get()->keyBy(fn ($row) => (string) $row->day);
        $end = $to->copy();
        if ($rows->isNotEmpty() && ($last = Carbon::parse((string) $rows->keys()->max(), $from->getTimezone()))->gt($end)) {
            $end = $last;
        }
        $empty = ['used_count' => 0, 'used_cents' => 0, 'return_spend_cents' => 0];
        foreach ($parts as $part) {
            $empty[$part] = 0;
            $empty[$part.'_cents'] = 0;
        }
        $share = $this->codeShareByDay($request, $from, $end, $at);
        $days = [];
        for ($d = $from->copy(); $d->lte($end) && count($days) < 400; $d->addDay()) {
            $row = $rows->get($d->format('Y-m-d'));
            $values = $empty;
            if ($row) {
                foreach ($values as $key => $_) {
                    $values[$key] = (int) round((float) $row->{$key});
                }
            }
            $day = $share[$d->format('Y-m-d')] ?? ['sales_count' => 0, 'code_sales_count' => 0, 'given_day_count' => 0];
            // The line (Brian, 2026-12-17: "today use / today given = 38 / 753 = 5%"), one decimal like take-up.
            $pct = $day['given_day_count'] > 0 ? round(100 * $day['code_sales_count'] / $day['given_day_count'], 1) : null;
            $day['used_given_pct'] = $pct !== null && floor($pct) == $pct ? (int) $pct : $pct;
            $days[] = ['date' => $d->format('Y-m-d')] + $values + $day;
        }

        return $days;
    }

    /**
     * The second graph's line and its hover box (Brian, 2026-12-17). The line: codes used that day against codes given
     * that day ("today use / today given = 38 / 753 = 5%"; his first ask, used against all sales, stays in the hover box
     * as "38 of 2,270 sales used a code"). Codes used: every code used that day, whenever it was given (the bars count
     * only the dates' codes, which would pull the line down at the start of a later range). Codes given: every code
     * given that day. Both follow the page's operators, source, "Paid by" and machine (given there), voided left out.
     * Sales: every paid order (any way of paying) that day of the operators in view with Cash Back switched on, on the
     * source's machines (freezers for the freezer view, vending machines otherwise). Indexed counts (operator + time).
     *
     * @return array<string, array{sales_count: int, code_sales_count: int, given_day_count: int}>
     */
    private function codeShareByDay(Request $request, Carbon $from, Carbon $end, string $at): array
    {
        $ids = $this->operatorIds($request);
        $source = $this->source($request);
        $vendId = (int) $request->input('vend_id') ?: null;
        $rail = in_array($request->input('rail'), self::RAILS, true) ? $request->input('rail') : null;
        $since = $from->format('Y-m-d H:i:s');
        $until = $end->copy()->addDay()->format('Y-m-d H:i:s');
        $on = $ids === [] ? [] : Operator::withoutGlobalScopes()->whereIn('id', $ids)->where('is_cash_back_enabled', true)->pluck('id')->all();

        // Raw table on purpose: the operators are already inside the viewer's ceiling (operatorIds), and the global
        // scopes would add the per-user machine rules of the grids, which no Cash Back figure follows.
        $sales = $on === [] ? collect() : DB::table('vend_transactions as vt')
            ->join('vends as v', 'v.id', '=', 'vt.vend_id')
            ->whereIn('vt.operator_id', $on)
            ->where('vt.transaction_datetime', '>=', $since)
            ->where('vt.transaction_datetime', '<', $until)
            ->whereRaw(VendTransaction::settledSql('vt'))
            ->where('v.machine_type', $source === CashBackCampaign::SOURCE_FREEZER ? Vend::MACHINE_TYPE_SMART_FREEZER : Vend::MACHINE_TYPE_VENDING_MACHINE)
            ->when($vendId, fn ($q) => $q->where('vt.vend_id', $vendId))
            ->selectRaw('DATE(vt.transaction_datetime) AS day, COUNT(*) AS n')
            ->groupByRaw('DATE(vt.transaction_datetime)')->pluck('n', 'day');

        $cashBacks = fn () => DB::table('cash_backs as cb')
            ->whereIn('cb.operator_id', $ids === [] ? [0] : $ids)
            ->where('cb.status', '!=', CashBack::STATUS_VOIDED)
            ->where('cb.source', $source)
            ->when($vendId, fn ($q) => $q->where('cb.vend_id', $vendId))
            ->when($rail, fn ($q) => $q->where('cb.pay_rail', $rail));
        $codes = $cashBacks()
            ->whereRaw(CashBackChains::bucketSql('used', $at))
            ->where('cb.redeemed_at', '>=', $since)
            ->where('cb.redeemed_at', '<', $until)
            ->selectRaw('DATE(cb.redeemed_at) AS day, COUNT(*) AS n')
            ->groupByRaw('DATE(cb.redeemed_at)')->pluck('n', 'day');
        $given = $cashBacks()
            ->where('cb.earned_at', '>=', $since)
            ->where('cb.earned_at', '<', $until)
            ->selectRaw('DATE(cb.earned_at) AS day, COUNT(*) AS n')
            ->groupByRaw('DATE(cb.earned_at)')->pluck('n', 'day');

        $out = [];
        foreach ($sales->keys()->merge($codes->keys())->merge($given->keys())->unique() as $day) {
            $out[(string) $day] = ['sales_count' => (int) ($sales[$day] ?? 0), 'code_sales_count' => (int) ($codes[$day] ?? 0),
                'given_day_count' => (int) ($given[$day] ?? 0)];
        }

        return $out;
    }

    /**
     * One pill of the Results tab, opened (Brian 2026-12-15: "click and show detail and the connection from first txn
     * to next and maybe next next"): the codes behind it, same filters, each followed from the sale that gave it along
     * the sales that used it and the codes those earned (CashBackChains).
     */
    public function resultsCodes(Request $request): JsonResponse
    {
        $bucket = (string) $request->input('bucket');
        abort_unless(CashBackChains::isBucket($bucket), 422);
        $tz = (string) config('app.timezone');
        $at = DB::getPdo()->quote(Carbon::now()->setTimezone($tz)->format('Y-m-d H:i:s'));
        $query = $this->resultsQuery($request)->whereRaw(CashBackChains::bucketSql($bucket, $at));
        $all = (clone $query)->count();
        // The pop-up's own filter (Brian, 2026-12-17: "add filter and sorting"): a machine where a code was given OR
        // used, and the order. On the server, so they reach every code of the pill, not only the 200 listed.
        $machines = $this->pillMachines($query);
        $machine = (int) $request->input('machine') ?: null;
        if ($machine) {
            $query->where(fn ($q) => $q->where('cb.vend_id', $machine)->orWhere('cb.redeemed_vend_id', $machine));
        }
        $sort = in_array($request->input('sort'), self::PILL_SORTS, true) ? $request->input('sort') : 'newest';
        $total = (clone $query)->count();
        $ids = $this->pillOrder($query, $sort)->limit(CashBackChains::MAX_CODES)->pluck('cb.id')->map(fn ($id) => (int) $id)->all();

        return response()->json([
            'bucket' => $bucket,
            'total' => $total,
            'all' => $all,
            'sort' => $sort,
            'machine' => $machine,
            'machines' => $machines,
            'codes' => app(CashBackChains::class)->forCodes($ids, OperatorScope::current()),
        ]);
    }

    /** The pop-up's orders; time to use and discount mean nothing on an unused code, which goes last for those. */
    private const PILL_SORTS = ['newest', 'oldest', 'fastest', 'slowest', 'code_high', 'discount_high', 'return_high'];

    private function pillOrder($query, string $sort)
    {
        $secs = CashBackChains::fragments()['secs'];
        $q = clone $query;
        match ($sort) {
            'oldest' => $q->orderBy('cb.earned_at')->orderBy('cb.id'),
            'fastest' => $q->orderByRaw("cb.redeemed_at IS NULL, {$secs} ASC"),
            'slowest' => $q->orderByRaw("cb.redeemed_at IS NULL, {$secs} DESC"),
            'code_high' => $q->orderByDesc('cb.amount_cents'),
            'discount_high' => $q->orderByDesc('cb.used_cents'),
            'return_high' => $q->orderByRaw('rvt.amount IS NULL, rvt.amount DESC'),
            default => $q,
        };

        return $q->orderByDesc('cb.earned_at')->orderByDesc('cb.id');
    }

    /**
     * The pop-up's machine list: every machine where one of the pill's codes was given or used, with how many of its
     * codes touch it (a code used on the machine that gave it counts once), most first.
     *
     * @return array<int, array{id: int, code: string, site: ?string, count: int}>
     */
    private function pillMachines($query): array
    {
        $given = (clone $query)->selectRaw('cb.vend_id AS v, COUNT(*) AS n')->groupBy('cb.vend_id')->pluck('n', 'v');
        $usedElsewhere = (clone $query)->whereNotNull('cb.redeemed_vend_id')->whereColumn('cb.redeemed_vend_id', '!=', 'cb.vend_id')
            ->selectRaw('cb.redeemed_vend_id AS v, COUNT(*) AS n')->groupBy('cb.redeemed_vend_id')->pluck('n', 'v');
        $counts = [];
        foreach ([$given, $usedElsewhere] as $list) {
            foreach ($list as $vend => $n) {
                $counts[(int) $vend] = ($counts[(int) $vend] ?? 0) + (int) $n;
            }
        }
        // The label's columns and the Site's name only, never a whole vends row.
        $labels = Vend::withoutGlobalScopes()->whereIn('id', array_keys($counts))
            ->with(['customer' => fn ($q) => $q->select('id', 'name')])
            ->get(['id', 'code', 'code_prefix', 'customer_id'])->keyBy('id');

        return collect($counts)->map(fn ($n, $id) => [
            'id' => (int) $id,
            'code' => $labels->get($id)?->codeLabel() ?? (string) $id,
            'site' => $labels->get($id)?->customer?->name,
            'count' => $n,
        ])->sortBy([['count', 'desc'], ['code', 'asc']])->values()->all();
    }

    /** The Results tab's codes: given between the dates, not voided, the machine and rail filters; viewer's operators. */
    private function resultsQuery(Request $request)
    {
        [$from, $to] = $this->dateRange($request);
        $vendId = (int) $request->input('vend_id') ?: null;
        $rail = in_array($request->input('rail'), self::RAILS, true) ? $request->input('rail') : null;
        $ids = $this->operatorIds($request);

        return DB::table('cash_backs as cb')
            ->leftJoin('vend_transactions as rvt', 'rvt.id', '=', 'cb.redeemed_vend_transaction_id')
            ->whereIn('cb.operator_id', $ids === [] ? [0] : $ids)
            ->where('cb.status', '!=', CashBack::STATUS_VOIDED)
            ->where('cb.earned_at', '>=', $from->format('Y-m-d H:i:s'))
            ->where('cb.earned_at', '<', $to->copy()->addDay()->format('Y-m-d H:i:s'))
            ->when($vendId, fn ($q) => $q->where('cb.vend_id', $vendId))
            ->when($rail, fn ($q) => $q->where('cb.pay_rail', $rail))
            ->where('cb.source', $this->source($request));
    }

    /**
     * The Operator filter of Results and Codes (Brian, 2026-12-16), always inside the viewer's ceiling. Not sent = the
     * default every Operator filter opens with: the viewer's own operator, plus OperatorScope's default list for an
     * HIPL viewer. `all` = every operator the viewer may see.
     *
     * @return array<int, int>
     */
    private function operatorIds(Request $request): array
    {
        if ($request->has('operators')) {
            return OperatorScope::narrow($request->input('operators'));
        }
        $ceiling = OperatorScope::current();
        $own = (int) auth()->user()?->operator_id;
        $isHipl = $own && Operator::withoutGlobalScopes()->whereKey($own)->value('code') === OperatorScope::PARENT_CODE;
        $default = $isHipl ? array_merge([$own], OperatorScope::defaultFilterIds()) : [$own];

        return array_values(array_intersect($ceiling, $default)) ?: $ceiling;
    }

    /** The pay rails a code is earned on, for the "Paid by" filter (cash: keypad only). */
    private const RAILS = ['qr', 'card', 'cash'];

    /**
     * Which codes the page shows: the touch screen's (default, the figures as they always were) or the keypad and
     * cash ones. Never both in one figure or graph (Brian, 2026-12-15).
     */
    private function source(Request $request): string
    {
        $source = (string) $request->input('source');

        return in_array($source, CashBackCampaign::SOURCES, true) ? $source : CashBackCampaign::SOURCE_TOUCH;
    }

    /**
     * The filter bar's dates (both tabs): the days codes were given, default the last 30 days to today (from the first
     * code given when that is later), in the app timezone. A real calendar day only: 2026-13-45 would otherwise roll
     * over into 2027.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    private function dateRange(Request $request): array
    {
        $tz = (string) config('app.timezone');
        $day = function ($value, Carbon $fallback) use ($tz): Carbon {
            if (is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                return Carbon::createFromFormat('Y-m-d', $value, $tz)->startOfDay();
            }

            return $fallback->copy()->startOfDay();
        };
        $to = $day($request->input('to'), Carbon::now($tz));
        $fallback = $to->copy()->subDays(29);
        if (! $request->filled('from')) {
            // No earlier than the first code given (Brian, 2026-12-13: a program a day old drew 28 empty days).
            $first = $this->scoped(CashBack::query())->where('status', '!=', CashBack::STATUS_VOIDED)->min('earned_at');
            if ($first && ($start = Carbon::parse($first, $tz)->startOfDay())->gt($fallback) && $start->lte($to)) {
                $fallback = $start;
            }
        }
        $from = $day($request->input('from'), $fallback);

        return $from->gt($to) ? [$to, $from] : [$from, $to];
    }

    /**
     * How many days after the sale day the figures split into (used_d1 … used_dN): the last day of the settings' level 2
     * (else level 1), so a day nobody used yet still shows as 0, or later when a code given under longer settings was
     * used later than that.
     */
    private function usedDayCount($query, string $at): int
    {
        $campaign = CashBackCampaign::query()->where('operator_id', $this->ownerOperatorId())->first();
        $last = $campaign ? max((int) $campaign->expiry_days, (int) $campaign->expiry_days_2) : 0;
        $seen = (int) (clone $query)->whereRaw(CashBackChains::bucketSql('used', $at))->max(DB::raw(CashBackChains::daysAfterSql()));

        return min(CashBackChains::MAX_DAY, max($last, $seen));
    }

    /** @return array<string, int|null> a day with no code, in the shape of results()' rows */
    private function emptyDay(int $dayCount = 0): array
    {
        $days = [];
        for ($n = 1; $n <= $dayCount; $n++) {
            $days["used_d{$n}"] = 0;
        }

        return $days + [
            'given_count' => 0, 'given_cents' => 0, 'earning_sales_cents' => 0, 'used_count' => 0, 'used_cents' => 0,
            'forfeited_cents' => 0, 'return_spend_cents' => 0, 'avg_seconds' => null, 'min_seconds' => null,
            'max_seconds' => null, 'used_2h' => 0, 'used_same_day' => 0, 'used_same_day_after_2h' => 0, 'used_level1' => 0, 'used_level2' => 0, 'used_same_machine' => 0, 'used_other_machine' => 0,
            'open_count' => 0, 'open_cents' => 0, 'expired_count' => 0, 'expired_cents' => 0, 'take_up_pct' => null,
        ];
    }

    /** CashBack::valueAt() in SQL, for sums. */
    private function valueNowSql(Carbon $now): string
    {
        $at = DB::getPdo()->quote($now->copy()->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s'));

        return "CASE WHEN tier1_until IS NULL OR tier1_until > {$at} THEN balance_cents ELSE COALESCE(balance2_cents, 0) END";
    }

    private function campaignPayload(CashBackCampaign $c): array
    {
        return [
            'id' => $c->id,
            'name' => $c->name,
            'is_active' => (bool) $c->is_active,
            'is_redeem_enabled' => (bool) $c->is_redeem_enabled,
            'reward_type' => $c->reward_type,
            'percent' => $c->percent,
            'fixed_cents' => $c->fixed_cents,
            'max_cents' => $c->max_cents,
            'min_spend_cents' => $c->min_spend_cents,
            'expiry_days' => $c->expiry_days,
            'percent_2' => $c->percent_2,
            'fixed_cents_2' => $c->fixed_cents_2,
            'expiry_days_2' => (int) $c->expiry_days_2,
            'wait_minutes' => $c->wait_minutes,
            'is_keypad_earn' => (bool) $c->is_keypad_earn,
            'keypad_percent' => $c->keypad_percent,
            'keypad_fixed_cents' => $c->keypad_fixed_cents,
            'keypad_percent_2' => $c->keypad_percent_2,
            'keypad_fixed_cents_2' => $c->keypad_fixed_cents_2,
            'happy_hour_percent' => $c->happy_hour_percent,
            'excluded_vend_ids' => $c->excludedVendIds(),
            'updated_at' => CashBack::shownAt($c->updated_at),
        ];
    }

    /** The settings owner: the viewer's operator, HIPL when unset (as Happy Hour and the voucher). */
    private function ownerOperatorId(): int
    {
        return (int) auth()->user()->operator_id ?: OperatorVendFilterScope::UNRESTRICTED_OPERATOR_ID;
    }

    private function campaignVends(int $ownerId)
    {
        $ids = OperatorScope::groupOf($ownerId) ?: [$ownerId];

        return Vend::withoutGlobalScopes()
            // Smart freezers too (Brian 2026-12-16): CashBackProgram::boardReason decides which are ready.
            ->whereIn('machine_type', [Vend::MACHINE_TYPE_VENDING_MACHINE, Vend::MACHINE_TYPE_SMART_FREEZER])
            ->where('is_active', 1)
            ->whereIn('operator_id', $ids)
            ->with(['customer' => fn ($q) => $q->select('id', 'name')])
            ->get(['id', 'code', 'code_prefix', 'machine_type', 'is_active', 'apk_version_code', 'apk_ver_json', 'apk_checked_in_at', 'operator_id', 'customer_id']);
    }

    /**
     * The operators this settings row may cover and whether each is switched on (Operator → Edit), for the page.
     *
     * @return list<array{id: int, name: string, on: bool}>
     */
    private function operatorSwitches(int $ownerId): array
    {
        return Operator::withoutGlobalScopes()->whereIn('id', OperatorScope::groupOf($ownerId) ?: [$ownerId])
            ->orderBy('code')->get(['id', 'code', 'name', 'is_cash_back_enabled'])
            ->map(fn (Operator $o) => ['id' => (int) $o->id, 'name' => (string) $o->code, 'on' => (bool) $o->is_cash_back_enabled])
            ->values()->all();
    }

    /** @return list<array{id: int, name: string, ready: bool, reason: ?string}> machines of the operators switched on */
    private function machineOptions(int $ownerId): array
    {
        return $this->campaignVends($ownerId)->filter(fn (Vend $v) => CashBackProgram::operatorEnabled((int) $v->operator_id))
            ->sortBy('code')->map(function (Vend $v) {
                $reason = CashBackProgram::boardReason($v);

                // "2112 · Garden Pavilion - Zoo": the ID with its Site, as the Happy Hour pickers (Brian, 2026-12-13).
                $site = $v->customer?->name;

                return [
                    'id' => $v->id, 'name' => $v->codeLabel(),
                    'label' => $v->codeLabel().(filled($site) ? ' · '.$site : ''),
                    'ready' => $reason === null, 'reason' => $reason,
                ];
            })->values()->all();
    }

    /** @return array{symbol: string, exponent: int, hidden: bool} */
    private function currency(int $operatorId): array
    {
        $country = \Illuminate\Support\Facades\DB::table('operators')->join('countries', 'countries.id', '=', 'operators.country_id')
            ->where('operators.id', $operatorId)
            ->first(['countries.currency_symbol', 'countries.currency_exponent', 'countries.is_currency_exponent_hidden']);

        return [
            'symbol' => (string) ($country->currency_symbol ?? '$'),
            'exponent' => (int) ($country->currency_exponent ?? 2),
            'hidden' => (bool) ($country->is_currency_exponent_hidden ?? false),
        ];
    }
}
