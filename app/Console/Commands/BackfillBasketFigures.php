<?php

namespace App\Console\Commands;

use App\Models\Operator;
use App\Models\VendTransaction;
use App\Support\DispenseVerdict;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Past baskets (settled) were stored with GST 0% and no item cost, so their revenue and gross profit read too high
 * (BASKET_GST_2026-12-04.md, FIGURES_AUDIT_2026-12-24.md). This sets, on the basket's own row: the selling operator's
 * GST rate where none was stored, revenue without that GST, the cost of the items that dropped, and the profit.
 *
 * Never the amount, never a single sale, never a Site Summary: SG months before May 2026 are paid but not locked, so
 * they must not be computed again. Afterwards rebuild the daily rollups of the same days (`vpr:rebuild`,
 * `gp:compute-metrics`, vend records), not `customer-summary:compute`.
 */
class BackfillBasketFigures extends Command
{
    protected $signature = 'sales:backfill-basket-figures
        {--from= : first month, YYYY-MM (required; not before 2024-01, when Singapore GST was 8%)}
        {--to= : last month, YYYY-MM (default this month)}
        {--operator=* : only these operator codes}
        {--keep-gst : leave the GST rate and revenue, correct the cost and profit only}
        {--chunk=1000}
        {--apply : write (default shows before and after)}';

    protected $description = 'Correct GST, cost and gross profit stored on past baskets (dry run by default)';

    public function handle(): int
    {
        $from = (string) $this->option('from');
        if (! preg_match('/^\d{4}-\d{2}$/', $from) || $from < '2024-01') {
            $this->error('--from=YYYY-MM is required, 2024-01 or later.');

            return self::FAILURE;
        }
        $start = CarbonImmutable::parse($from.'-01');
        $end = CarbonImmutable::parse(($this->option('to') ?: now()->format('Y-m')).'-01')->endOfMonth();
        $codes = array_filter((array) $this->option('operator'));
        $operatorIds = $codes ? Operator::withoutGlobalScopes()->whereIn('code', $codes)->pluck('id')->all() : null;
        if ($codes && count($operatorIds) !== count(array_unique($codes))) {
            $this->error('Unknown operator code.');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $undo = null;
        if ($apply) {
            $path = storage_path('app/basket-figures-before-'.now()->format('Ymd-His').'.csv');
            $undo = fopen($path, 'w');
            if ($undo === false) {
                $this->error("Cannot write the old figures to {$path}; nothing changed.");

                return self::FAILURE;
            }
            fputcsv($undo, ['id', 'gst_vat_rate', 'revenue', 'unit_cost', 'gross_profit', 'gross_profit_margin'], escape: '');
            $this->info("Old figures are kept in {$path}");
        }

        $rows = [];
        $sum = array_fill_keys(['changed', 'amount', 'revenue', 'new_revenue', 'gross_profit', 'new_gross_profit'], 0);
        for ($month = $start; $month->lte($end); $month = $month->addMonth()) {
            $line = $this->month($month, $operatorIds, $undo);
            foreach ($sum as $key => $_) {
                $sum[$key] += $line[$key];
            }
            $rows[] = $this->format($month->format('Y-m'), $line);
        }
        $rows[] = $this->format('Total', $sum);
        if ($undo) {
            fclose($undo);
        }

        $this->table(['Month', 'Baskets changed', 'Sales', 'Revenue before', 'after', 'Profit before', 'after'], $rows);
        $apply ? $this->info('Written. Now rebuild the daily rollups of these days.') : $this->warn('Nothing written. Add --apply.');

        return self::SUCCESS;
    }

    /** @param  resource|null  $undo */
    private function month(CarbonImmutable $month, ?array $operatorIds, $undo): array
    {
        $total = array_fill_keys(['changed', 'amount', 'revenue', 'new_revenue', 'gross_profit', 'new_gross_profit'], 0);
        $ids = DB::table('vend_transactions')
            ->where('is_multiple', true)
            ->where('amount', '>', 0)
            ->where('settlement_status', VendTransaction::SETTLEMENT_SETTLED)
            ->whereBetween('transaction_datetime', [$month->startOfMonth(), $month->endOfMonth()])
            ->when($operatorIds !== null, fn ($q) => $q->whereIn('operator_id', $operatorIds))
            ->orderBy('id')->pluck('id');

        foreach ($ids->chunk(max(1, (int) $this->option('chunk'))) as $chunk) {
            $before = $this->figures($chunk->values()->all())->get();
            foreach ($before as $row) {
                $total['amount'] += $row->amount;
                $total['revenue'] += $row->revenue;
                $total['new_revenue'] += $row->new_revenue;
                $total['gross_profit'] += $row->gross_profit;
                $total['new_gross_profit'] += $row->new_revenue - $row->new_cost;
            }
            $changed = $before->filter(fn ($r) => (float) $r->rate !== (float) $r->new_rate || (int) $r->revenue !== (int) $r->new_revenue
                || (int) $r->unit_cost !== (int) $r->new_cost || (int) $r->gross_profit !== (int) ($r->new_revenue - $r->new_cost));
            $total['changed'] += $changed->count();

            if ($undo && $changed->isNotEmpty()) {
                foreach ($changed as $r) {
                    fputcsv($undo, [$r->id, $r->rate, $r->revenue, $r->unit_cost, $r->gross_profit, $r->gross_profit_margin], escape: '');
                }
                fflush($undo);
                DB::table('vend_transactions')
                    ->joinSub($this->figures($changed->pluck('id')->all()), 'n', 'n.id', '=', 'vend_transactions.id')
                    ->update([
                        'vend_transactions.gst_vat_rate' => DB::raw('n.new_rate'),
                        'vend_transactions.revenue' => DB::raw('n.new_revenue'),
                        'vend_transactions.unit_cost' => DB::raw('n.new_cost'),
                        'vend_transactions.gross_profit' => DB::raw('n.new_revenue - n.new_cost'),
                        'vend_transactions.gross_profit_margin' => DB::raw('CASE WHEN n.new_revenue = 0 THEN 0 ELSE (n.new_revenue - n.new_cost) * 100 / n.new_revenue END'),
                    ]);
            }
        }

        return $total;
    }

    /** Each basket's figures as stored and as they should be. */
    private function figures(array $ids)
    {
        $cost = DB::table('vend_transaction_items as i')->whereIn('i.vend_transaction_id', $ids)
            ->groupBy('i.vend_transaction_id')
            ->selectRaw('i.vend_transaction_id as txn_id, SUM('.DispenseVerdict::sqlSoldItemCost('i').') as cost');
        $rate = $this->option('keep-gst') ? 't.gst_vat_rate' : 'CASE WHEN t.gst_vat_rate = 0 THEN COALESCE(o.gst_vat_rate, 0) ELSE t.gst_vat_rate END';
        $revenue = $this->option('keep-gst') ? 'COALESCE(t.revenue, 0)' : "ROUND(t.amount / (1 + ({$rate}) / 100))";

        return DB::table('vend_transactions as t')
            ->leftJoin('operators as o', 'o.id', '=', 't.operator_id')
            ->leftJoinSub($cost, 'c', 'c.txn_id', '=', 't.id')
            ->whereIn('t.id', $ids)
            ->selectRaw('t.id, t.amount, t.gst_vat_rate as rate, COALESCE(t.revenue, 0) as revenue, COALESCE(t.unit_cost, 0) as unit_cost')
            ->selectRaw('COALESCE(t.gross_profit, 0) as gross_profit, t.gross_profit_margin')
            ->selectRaw("({$rate}) as new_rate, {$revenue} as new_revenue, COALESCE(c.cost, t.unit_cost, 0) as new_cost");
    }

    private function format(string $label, array $t): array
    {
        $money = fn ($cents) => number_format($cents / 100, 2);

        return [$label, number_format($t['changed']), $money($t['amount']), $money($t['revenue']), $money($t['new_revenue']), $money($t['gross_profit']), $money($t['new_gross_profit'])];
    }
}
