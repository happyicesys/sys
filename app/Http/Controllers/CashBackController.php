<?php

namespace App\Http\Controllers;

use App\Http\Resources\CashBackResource;
use App\Models\CashBack;
use App\Models\CashBackCampaign;
use App\Models\Operator;
use App\Models\Scopes\OperatorVendFilterScope;
use App\Models\Vend;
use App\Services\CashBack\CashBackCode;
use App\Services\CashBack\CashBackProgram;
use App\Services\Vend\MachineNudgePacer;
use App\Support\OperatorScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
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
            'machines' => fn () => $this->machineOptions($ownerId, $campaign),
            'groupOperators' => fn () => $this->groupOperatorOptions($ownerId),
            'minVendingApkVersion' => CashBackProgram::minVendingApk(),
            'voucherActive' => fn () => CashBackProgram::conflict($ownerId, 'cash_back') !== null,
            'currency' => fn () => $this->currency($ownerId),
            'summary' => fn () => $this->summary(),
            'results' => fn () => $this->results($request),
            'codes' => fn () => CashBackResource::collection($this->codeQuery($request)
                ->with(['vend:id,code,code_prefix', 'redeemedVend:id,code,code_prefix'])
                ->orderByDesc('earned_at')->orderByDesc('id')
                ->paginate(50)
                ->withQueryString()),
            'filters' => $request->only(['code', 'status', 'from', 'to', 'vend_id']),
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
            'wait_minutes' => ['required', 'integer', 'min:0', 'max:1440'],
            'excluded_vend_ids' => ['array'],
            'excluded_vend_ids.*' => ['integer'],
            // Only the HIPL row covers other operators, so only its group can be left out (Brian, 2026-12-12).
            'excluded_operator_ids' => ['array'],
            'excluded_operator_ids.*' => ['integer', Rule::in(array_column($this->groupOperatorOptions($this->ownerOperatorId()), 'id'))],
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
            'excluded_vend_ids' => array_values(array_unique(array_map('intval', $data['excluded_vend_ids'] ?? []))),
            'excluded_operator_ids' => array_values(array_unique(array_map('intval', $data['excluded_operator_ids'] ?? []))),
            'updated_by' => auth()->id(),
        ]);
        if (! $campaign->exists) {
            $campaign->created_by = auth()->id();
        }
        $campaign->save();

        // Every machine that can run it re-reads its settings, paced (MachineNudgePacer, 2026-11-26) — a left-out
        // operator's too, so it stops.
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
        $query = $this->scoped(CashBack::query());
        if ($request->filled('code')) {
            $query->where('code', CashBackCode::clean((string) $request->input('code')));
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
    private function summary(): array
    {
        $now = Carbon::now();
        $since = $now->copy()->subDays(30);
        $base = fn () => $this->scoped(CashBack::query())->where('status', '!=', CashBack::STATUS_VOIDED);
        $open = $this->scoped(CashBack::query())->open($now);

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
        $day = function ($value, Carbon $fallback) use ($tz): Carbon {
            // A real calendar day only: 2026-13-45 would otherwise roll over into 2027.
            if (is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                return Carbon::createFromFormat('Y-m-d', $value, $tz)->startOfDay();
            }

            return $fallback->copy()->startOfDay();
        };
        $to = $day($request->input('to'), Carbon::now($tz));
        $from = $day($request->input('from'), $to->copy()->subDays(29));
        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }
        $vendId = (int) $request->input('vend_id') ?: null;
        $now = Carbon::now();
        $at = DB::getPdo()->quote($now->copy()->setTimezone($tz)->format('Y-m-d H:i:s'));
        $ids = OperatorScope::current();

        $query = DB::table('cash_backs as cb')
            ->leftJoin('vend_transactions as rvt', 'rvt.id', '=', 'cb.redeemed_vend_transaction_id')
            ->whereIn('cb.operator_id', $ids === [] ? [0] : $ids)
            ->where('cb.status', '!=', CashBack::STATUS_VOIDED)
            ->where('cb.earned_at', '>=', $from->format('Y-m-d H:i:s'))
            ->where('cb.earned_at', '<', $to->copy()->addDay()->format('Y-m-d H:i:s'))
            ->when($vendId, fn ($q) => $q->where('cb.vend_id', $vendId));

        $used = 'cb.redeemed_at IS NOT NULL AND cb.used_cents > 0';
        $secs = 'TIMESTAMPDIFF(SECOND, cb.earned_at, cb.redeemed_at)';
        $level2 = 'cb.tier1_until IS NOT NULL AND cb.redeemed_at > cb.tier1_until';
        $unused = "cb.status IN ('active', 'reserved') AND cb.balance_cents > 0";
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
            "COALESCE(SUM({$used} AND NOT ({$level2}) AND {$secs} < 86400), 0) AS used_day1",
            "COALESCE(SUM({$used} AND NOT ({$level2}) AND {$secs} >= 86400), 0) AS used_level1",
            "COALESCE(SUM({$used} AND {$level2}), 0) AS used_level2",
            "COALESCE(SUM({$used} AND cb.redeemed_vend_id = cb.vend_id), 0) AS used_same_machine",
            "COALESCE(SUM({$unused} AND cb.expires_at > {$at}), 0) AS open_count",
            "COALESCE(SUM(CASE WHEN {$unused} AND cb.expires_at > {$at} THEN (CASE WHEN cb.tier1_until IS NULL OR cb.tier1_until > {$at} THEN cb.balance_cents ELSE COALESCE(cb.balance2_cents, 0) END) END), 0) AS open_cents",
            "COALESCE(SUM({$unused} AND cb.expires_at <= {$at}), 0) AS expired_count",
            "COALESCE(SUM(CASE WHEN {$unused} AND cb.expires_at <= {$at} THEN (CASE WHEN cb.tier1_until IS NULL THEN cb.balance_cents ELSE COALESCE(cb.balance2_cents, 0) END) END), 0) AS expired_cents",
        ];
        $shape = function ($row): array {
            $out = [];
            foreach ((array) $row as $key => $value) {
                $out[$key] = $value === null ? null : (int) round((float) $value);
            }
            $out['take_up_pct'] = $out['given_count'] > 0 ? (int) round(100 * $out['used_count'] / $out['given_count']) : null;

            return $out;
        };

        $total = $shape((clone $query)->selectRaw(implode(', ', $select))->first());
        $rows = (clone $query)->selectRaw('cb.vend_id, '.implode(', ', $select))->groupBy('cb.vend_id')->get();
        $labels = Vend::withoutGlobalScopes()->whereIn('id', $rows->pluck('vend_id'))->get()->keyBy('id');
        $machines = $rows->map(function ($row) use ($shape, $labels) {
            $vend = $labels->get($row->vend_id);

            return ['vend_id' => (int) $row->vend_id, 'code' => $vend?->codeLabel() ?? (string) $row->vend_id] + $shape($row);
        })->sortByDesc('given_count')->values()->all();

        return [
            'from' => $from->format('Y-m-d'),
            'to' => $to->format('Y-m-d'),
            'vend_id' => $vendId,
            'total' => $total,
            'machines' => $machines,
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
            'excluded_vend_ids' => $c->excludedVendIds(),
            'excluded_operator_ids' => $c->excludedOperatorIds(),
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
            ->where('machine_type', Vend::MACHINE_TYPE_VENDING_MACHINE)
            ->where('is_active', 1)
            ->whereIn('operator_id', $ids)
            ->get(['id', 'code', 'code_prefix', 'machine_type', 'is_active', 'apk_version_code', 'apk_ver_json', 'apk_checked_in_at', 'operator_id']);
    }

    /**
     * The other operators an HIPL row covers, which it may leave out; none for any other owner.
     *
     * @return list<array{id: int, name: string}>
     */
    private function groupOperatorOptions(int $ownerId): array
    {
        $owner = Operator::withoutGlobalScopes()->find($ownerId, ['id', 'code']);
        if (! $owner || $owner->code !== OperatorScope::PARENT_CODE) {
            return [];
        }

        return Operator::withoutGlobalScopes()->whereIn('code', OperatorScope::PARENT_GROUP_CODES)->whereKeyNot($ownerId)
            ->orderBy('code')->get(['id', 'code', 'name', 'is_active'])
            ->map(fn (Operator $o) => ['id' => (int) $o->id, 'name' => trim($o->code.' - '.$o->name).($o->is_active ? '' : ' ('.__('inactive').')')])
            ->values()->all();
    }

    /** @return list<array{id: int, name: string, ready: bool, reason: ?string}> machines of the operators not left out */
    private function machineOptions(int $ownerId, ?CashBackCampaign $campaign = null): array
    {
        $leftOut = $campaign?->excludedOperatorIds() ?? [];

        return $this->campaignVends($ownerId)->reject(fn (Vend $v) => in_array((int) $v->operator_id, $leftOut, true))
            ->sortBy('code')->map(function (Vend $v) {
                $reason = CashBackProgram::boardReason($v);

                return ['id' => $v->id, 'name' => $v->codeLabel(), 'ready' => $reason === null, 'reason' => $reason];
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
