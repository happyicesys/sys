<?php

namespace App\Console\Commands\Accounting;

use App\Services\Reconciliation\DayTotalsBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/** Rebuild GST & Reconciliation's day totals: nightly for recent days (refunds paid move them), or a backfill. */
class RebuildAccountingDayTotalsCommand extends Command
{
    protected $signature = 'accounting:rebuild-day-totals
        {--from= : first day, Y-m-d}
        {--to= : last day, Y-m-d (default today)}
        {--days= : instead of --from: today and the N days before}';

    protected $description = 'Rebuild accounting_day_totals (sales and manual refunds per day, operator and payment method)';

    public function handle(DayTotalsBuilder $builder): int
    {
        $to = $this->option('to') ? CarbonImmutable::parse($this->option('to')) : CarbonImmutable::today();
        $from = match (true) {
            filled($this->option('from')) => CarbonImmutable::parse($this->option('from')),
            filled($this->option('days')) => $to->subDays((int) $this->option('days')),
            default => $to,
        };
        if ($from->gt($to)) {
            $this->error('--from is after --to');

            return self::FAILURE;
        }

        $rows = 0;
        for ($d = $from; $d->lte($to); $d = $d->addDay()) {
            $rows += $builder->rebuild($d->toDateString());
        }
        $this->info("Rebuilt {$from->toDateString()} to {$to->toDateString()}: {$rows} rows.");

        return self::SUCCESS;
    }
}
