<?php

namespace App\Services\CashBack;

use App\Models\CashBack;
use App\Models\Product;
use App\Models\Vend;
use App\Support\DispenseVerdict;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The Cash Back Results tab's pills, opened (Brian 2026-12-15): which codes are behind a figure, and for each one the
 * chain of visits it started — the sale that gave the code, the sale that used it, the code THAT sale earned, the sale
 * that used that one, and so on, up to MAX_STEPS uses. Each step is a primary-key read (the code's
 * `redeemed_vend_transaction_id`, then that sale's `meta_json.cash_back.earned.id`), so a page of codes costs a few
 * queries per step, never a scan of `cash_backs`.
 */
class CashBackChains
{
    /** The pills, by the request's `bucket`. Each is the same condition the Results figures count with. */
    public const BUCKETS = ['used', 'used_2h', 'used_same_day', 'used_same_day_after_2h', 'used_level1', 'used_level2', 'used_same_machine', 'used_other_machine', 'expired', 'open'];

    /**
     * The days after the sale day, each its own pill and graph part (Brian, 2026-12-17: "break down to D1 D2 D3 D4"):
     * `used_d1` … `used_d60` = used N calendar days after the day the code was given (day 0 keeps its two parts, within
     * 2 h and the rest of the day). 60 = the longest a code can live (cash_back.max_expiry_days).
     */
    public const MAX_DAY = 60;

    public static function isBucket(string $bucket): bool
    {
        return in_array($bucket, self::BUCKETS, true) || self::dayOf($bucket) !== null;
    }

    /** `used_d3` → 3; anything else → null. */
    public static function dayOf(string $bucket): ?int
    {
        if (! preg_match('/^used_d([1-9][0-9]?)$/', $bucket, $m) || (int) $m[1] > self::MAX_DAY) {
            return null;
        }

        return (int) $m[1];
    }

    /** Calendar days from the day a code was given to the day it was used (both local wall time, like same_day). */
    public static function daysAfterSql(): string
    {
        return 'DATEDIFF(DATE(cb.redeemed_at), DATE(cb.earned_at))';
    }

    /** Codes listed per pill: the newest first; the total says how many more there are. */
    public const MAX_CODES = 200;

    /** Codes followed after the first one: a chain shows at most MAX_STEPS + 1 codes and their uses. */
    public const MAX_STEPS = 4;

    /**
     * The SQL pieces the Results figures and the pills share (on `cash_backs as cb`), so a pill always lists exactly the
     * codes its number counts.
     *
     * @return array{used: string, secs: string, level2: string, unused: string}
     */
    public static function fragments(): array
    {
        return [
            'used' => 'cb.redeemed_at IS NOT NULL AND cb.used_cents > 0',
            'secs' => 'TIMESTAMPDIFF(SECOND, cb.earned_at, cb.redeemed_at)',
            // Both times are the app's local wall time, so the calendar day is the date part (Brian 2026-12-15).
            'same_day' => 'DATE(cb.redeemed_at) = DATE(cb.earned_at)',
            'level2' => 'cb.tier1_until IS NOT NULL AND cb.redeemed_at > cb.tier1_until',
            'unused' => "cb.status IN ('active', 'reserved') AND cb.balance_cents > 0",
        ];
    }

    /** @param  string  $at  the current moment, already quoted for SQL */
    public static function bucketSql(string $bucket, string $at): string
    {
        ['used' => $used, 'secs' => $secs, 'level2' => $level2, 'unused' => $unused, 'same_day' => $sameDay] = self::fragments();

        if (($day = self::dayOf($bucket)) !== null) {
            return "({$used} AND ".self::daysAfterSql()." = {$day})";
        }

        return match ($bucket) {
            'used' => "({$used})",
            // Within 2 h AND the same day, so it is part of the same-day figure (the graph stacks the parts).
            'used_2h' => "({$used} AND NOT ({$level2}) AND {$sameDay} AND {$secs} < 7200)",
            'used_same_day' => "({$used} AND NOT ({$level2}) AND {$sameDay})",
            // The rest of the same day: the pill beside "within 2 h", so the two never count a code twice (Brian 2026-12-16).
            'used_same_day_after_2h' => "({$used} AND NOT ({$level2}) AND {$sameDay} AND {$secs} >= 7200)",
            'used_level1' => "({$used} AND NOT ({$level2}) AND NOT ({$sameDay}))",
            'used_level2' => "({$used} AND {$level2})",
            'used_same_machine' => "({$used} AND cb.redeemed_vend_id = cb.vend_id)",
            // Used on another machine than the one that gave it: with the same-machine pill it adds up to Used (Brian 2026-12-21).
            'used_other_machine' => "({$used} AND cb.redeemed_vend_id <> cb.vend_id)",
            'expired' => "({$unused} AND cb.expires_at <= {$at})",
            'open' => "({$unused} AND cb.expires_at > {$at})",
        };
    }

    /**
     * @param  array<int, int>  $ids  codes in the order to show them
     * @param  array<int, int>  $operatorIds  the viewer's operators: a chain never steps onto a code outside them
     * @return array<int, array<string, mixed>>
     */
    public function forCodes(array $ids, array $operatorIds): array
    {
        if ($ids === []) {
            return [];
        }
        $operatorIds = $operatorIds === [] ? [0] : $operatorIds;
        $codes = $this->codes($ids, $operatorIds);
        $sales = $this->sales($codes->flatMap(fn ($c) => [$c->vend_transaction_id, $c->redeemed_vend_transaction_id])->all());

        // Follow each chain one use at a time, loading every next code and sale of the whole page together.
        $chains = [];
        foreach ($ids as $id) {
            if ($codes->has($id)) {
                $chains[$id] = [$codes->get($id)];
            }
        }
        for ($step = 0; $step < self::MAX_STEPS; $step++) {
            $next = [];
            foreach ($chains as $id => $chain) {
                $last = end($chain);
                if (count($chain) !== $step + 1 || ! $last->redeemed_vend_transaction_id) {
                    continue;
                }
                $nextId = $this->earnedId($sales[$last->redeemed_vend_transaction_id] ?? null);
                if ($nextId) {
                    $next[$id] = $nextId;
                }
            }
            if ($next === []) {
                break;
            }
            $more = $this->codes(array_values(array_unique($next)), $operatorIds)->each(fn ($c) => $codes->put($c->id, $c));
            $sales += $this->sales($more->pluck('redeemed_vend_transaction_id')->all(), array_keys($sales));
            foreach ($next as $id => $nextId) {
                if ($codes->has($nextId)) {
                    $chains[$id][] = $codes->get($nextId);
                }
            }
        }

        $vends = Vend::withoutGlobalScopes()
            ->whereIn('id', $codes->flatMap(fn ($c) => [$c->vend_id, $c->redeemed_vend_id])->filter()->unique()->values())
            ->with(['customer' => fn ($q) => $q->select('id', 'name')])
            ->get(['id', 'code', 'code_prefix', 'customer_id'])->keyBy('id');

        $this->attachProducts($sales);

        return array_values(array_map(fn (array $chain) => $this->shape($chain, $sales, $vends), $chains));
    }

    /**
     * @param  array<int, object>  $chain  the code, then each code the next sale earned
     * @param  array<int, object>  $sales
     */
    private function shape(array $chain, array $sales, $vends): array
    {
        $first = $chain[0];
        $vend = fn ($id) => $id ? $vends->get($id) : null;
        $machine = fn ($id) => [
            'vend' => $vend($id)?->codeLabel(),
            'site' => $vend($id)?->customer?->name,
        ];
        $origin = $sales[$first->vend_transaction_id] ?? null;
        $spentBefore = $this->meta($origin)['spent'] ?? null;

        // Visit 0 = the sale that gave the first code; visit n = the sale that used code n-1 (and gave code n).
        $visits = [[
            'order_id' => $first->order_id,
            'date' => CashBack::shownDate($this->at($first->earned_at)),
            'at' => CashBack::shownAt($this->at($first->earned_at)),
            'paid_cents' => (int) ($origin->amount ?? $first->paid_cents),
            'used_code' => is_array($spentBefore) && isset($spentBefore['code']) ? CashBack::grouped($spentBefore['code']) : null,
            'used_cents' => is_array($spentBefore) ? (int) ($spentBefore['used'] ?? 0) : null,
            'earned' => $this->codeLink($first),
            'after_seconds' => null,
            'products' => $origin->products ?? [],
        ] + $machine($first->vend_id)];
        foreach ($chain as $i => $code) {
            if (! $code->redeemed_at || (int) $code->used_cents <= 0) {
                break;
            }
            $sale = $sales[$code->redeemed_vend_transaction_id] ?? null;
            $earned = $chain[$i + 1] ?? null;
            $visits[] = [
                'order_id' => $code->redeemed_order_id,
                'date' => CashBack::shownDate($this->at($code->redeemed_at)),
                'at' => CashBack::shownAt($this->at($code->redeemed_at)),
                'paid_cents' => $sale ? (int) $sale->amount : null,
                'used_code' => CashBack::grouped($code->code),
                'used_cents' => (int) $code->used_cents,
                'earned' => $earned ? $this->codeLink($earned) : $this->earnedFromMeta($sale),
                'after_seconds' => max(0, $this->at($code->redeemed_at)->getTimestamp() - $this->at($code->earned_at)->getTimestamp()),
                'products' => $sale->products ?? [],
            ] + $machine($code->redeemed_vend_id);
        }
        $nextEarned = end($visits)['earned'] ?? null;

        return [
            'id' => (int) $first->id,
            'code' => CashBack::grouped($first->code),
            'status' => $this->statusNow($first),
            'amount_cents' => (int) $first->amount_cents,
            'amount2_cents' => $first->amount2_cents === null ? null : (int) $first->amount2_cents,
            'pay_rail' => $first->pay_rail,
            'source' => $first->source ?? 'touch',
            'expires_at' => CashBack::shownAt($this->at($first->expires_at)),
            'visits' => $visits,
            // Cut here: the last sale shown earned a code this list does not follow.
            'continues' => count($chain) > self::MAX_STEPS && ($nextEarned['code'] ?? null) !== null,
        ];
    }

    /**
     * What each sale sold, as Sales Transactions shows it (Brian 2026-12-15): a basket = its item rows (one row a unit)
     * grouped by product, a single sale = its own product and qty. `failed` = units with a machine fault.
     * Products are read through the viewer's product scope, so a product they may not see shows no name or photo.
     *
     * @param  array<int, object>  $sales
     */
    private function attachProducts(array $sales): void
    {
        if ($sales === []) {
            return;
        }
        $items = DB::table('vend_transaction_items')->whereIn('vend_transaction_id', array_keys($sales))
            ->get(['vend_transaction_id', 'product_id', 'vend_channel_error_id'])->groupBy('vend_transaction_id');
        $errorIds = $items->flatten(1)->pluck('vend_channel_error_id')
            ->merge(array_map(fn ($s) => $s->error_id, $sales))->filter()->unique()->values();
        $codes = $errorIds->isEmpty() ? collect() : DB::table('vend_channel_errors')->whereIn('id', $errorIds)->pluck('code', 'id');
        // Failed = a machine fault (99 "not found" is unknown, not a failure: DispenseVerdict).
        $failed = fn ($errorId) => $errorId !== null && DispenseVerdict::isMachineFault($codes[$errorId] ?? null);

        $lines = [];
        foreach ($sales as $id => $sale) {
            $rows = $items->get($id);
            $byProduct = [];
            if ($rows && $rows->isNotEmpty()) {
                foreach ($rows as $row) {
                    $pid = $row->product_id === null ? 0 : (int) $row->product_id;
                    $byProduct[$pid] ??= ['qty' => 0, 'failed' => 0];
                    $byProduct[$pid]['qty']++;
                    $byProduct[$pid]['failed'] += $failed($row->vend_channel_error_id === null ? null : (int) $row->vend_channel_error_id) ? 1 : 0;
                }
            } elseif ($sale->product_id) {
                $qty = max(1, $sale->qty);
                $byProduct[$sale->product_id] = ['qty' => $qty, 'failed' => $failed($sale->error_id) ? $qty : 0];
            }
            $lines[$id] = $byProduct;
        }

        $products = Product::query()->whereIn('products.id', collect($lines)->flatMap(fn ($l) => array_keys($l))->filter()->unique()->values())
            ->with('thumbnail:id,full_url,attachments.modelable_id,attachments.modelable_type')->get(['products.id', 'products.code', 'products.name'])->keyBy('id');
        foreach ($lines as $id => $byProduct) {
            $sales[$id]->products = [];
            foreach ($byProduct as $pid => $n) {
                $product = $products->get($pid);
                $sales[$id]->products[] = [
                    'code' => $product?->code,
                    'name' => $product?->name,
                    'photo' => $product?->thumbnail?->full_url,
                    'qty' => $n['qty'],
                    'failed' => $n['failed'],
                ];
            }
        }
    }

    /** @return array{code: string, cents: int, status: string, id: int} */
    private function codeLink(object $code): array
    {
        return [
            'id' => (int) $code->id,
            'code' => CashBack::grouped($code->code),
            'cents' => (int) $code->amount_cents,
            'status' => $this->statusNow($code),
        ];
    }

    /** A code the sale earned that is outside the viewer's operators (or not loaded): name it from the sale only. */
    private function earnedFromMeta(?object $sale): ?array
    {
        $earned = $this->meta($sale)['earned'] ?? null;
        if (! is_array($earned) || ! isset($earned['code'])) {
            return null;
        }

        return [
            'id' => isset($earned['id']) ? (int) $earned['id'] : null,
            'code' => CashBack::grouped($earned['code']),
            'cents' => (int) ($earned['cents'] ?? 0),
            'status' => (string) ($earned['status'] ?? ''),
        ];
    }

    /** active / reserved / redeemed / voided, and expired for an open code past its end, as the Codes tab shows it. */
    private function statusNow(object $code): string
    {
        if (in_array($code->status, [CashBack::STATUS_ACTIVE, CashBack::STATUS_RESERVED], true)
            && $this->at($code->expires_at)->lte(Carbon::now())) {
            return 'expired';
        }

        return (string) $code->status;
    }

    private function earnedId(?object $sale): ?int
    {
        $earned = $this->meta($sale)['earned'] ?? null;

        return is_array($earned) && isset($earned['id']) && ($earned['status'] ?? null) !== CashBack::STATUS_VOIDED ? (int) $earned['id'] : null;
    }

    /** @return array<string, mixed> the sale's `meta_json.cash_back` */
    private function meta(?object $sale): array
    {
        if (! $sale || $sale->meta_json === null) {
            return [];
        }
        $meta = is_array($sale->meta_json) ? $sale->meta_json : (json_decode((string) $sale->meta_json, true) ?: []);

        return is_array($meta['cash_back'] ?? null) ? $meta['cash_back'] : [];
    }

    /** cash_backs rows by id, the viewer's operators only, keyed by id. */
    private function codes(array $ids, array $operatorIds)
    {
        return DB::table('cash_backs')->whereIn('id', $ids)->whereIn('operator_id', $operatorIds)
            ->get(['id', 'operator_id', 'vend_id', 'order_id', 'vend_transaction_id', 'code', 'amount_cents', 'amount2_cents',
                'paid_cents', 'pay_rail', 'source', 'earned_at', 'expires_at', 'status', 'redeemed_at', 'redeemed_vend_id',
                'redeemed_order_id', 'redeemed_vend_transaction_id', 'used_cents'])
            ->keyBy('id');
    }

    /**
     * The sales on the chain, by id: the amount paid and the Cash Back part of their meta. The ids come only from codes
     * the viewer may see, so no other operator's sale is read.
     *
     * @param  array<int, int|null>  $ids
     * @param  array<int, int>  $have  already loaded
     * @return array<int, object>
     */
    private function sales(array $ids, array $have = []): array
    {
        $ids = array_values(array_diff(array_unique(array_filter(array_map('intval', $ids))), $have));
        if ($ids === []) {
            return [];
        }

        return DB::table('vend_transactions')->whereIn('id', $ids)
            ->get(['id', 'amount', 'product_id', 'qty', 'vend_channel_error_id', DB::raw("JSON_EXTRACT(meta_json, '$.cash_back') AS cb_json")])
            ->mapWithKeys(fn ($row) => [(int) $row->id => (object) [
                'id' => (int) $row->id,
                'amount' => (int) $row->amount,
                'product_id' => $row->product_id === null ? null : (int) $row->product_id,
                'qty' => (int) $row->qty,
                'error_id' => $row->vend_channel_error_id === null ? null : (int) $row->vend_channel_error_id,
                'meta_json' => $row->cb_json === null ? null : ['cash_back' => json_decode((string) $row->cb_json, true)],
            ]])->all();
    }

    private function at($value): Carbon
    {
        return Carbon::parse($value, (string) config('app.timezone'));
    }
}
