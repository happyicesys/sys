<?php

namespace App\Jobs\Reconciliation;

use App\Services\Reconciliation\DayTotalsBuilder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** One day of accounting_day_totals; part of the rollup recipe (RollupRebuilder::jobsFor). */
class RebuildAccountingDayTotals implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public function __construct(public string $day) {}

    public function handle(DayTotalsBuilder $builder): void
    {
        $builder->rebuild($this->day);
    }
}
