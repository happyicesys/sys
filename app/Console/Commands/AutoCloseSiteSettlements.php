<?php

namespace App\Console\Commands;

use App\Models\CommissionSettlement;
use App\Models\CustomerPeriodSummary;
use App\Services\Commission\CommissionSettlementService;
use Illuminate\Console\Command;

/**
 * Nightly safety net for Site Settlements (Brian, 2026-12-08: "won't be closed by
 * itself even after a day"). A settlement closes itself when its last site is
 * marked paid, but one reopened afterwards ("Undo close") stayed Open for months
 * (CST-260911/0924/0925-HIPL-01). This closes every OPEN settlement whose sites
 * are all paid, and voids an empty one from an earlier day. A settlement with an
 * unpaid site is never touched: only a person marks a site paid.
 */
class AutoCloseSiteSettlements extends Command
{
    protected $signature = 'site-settlements:auto-close {--dry-run : List what would happen without changing anything}';

    protected $description = 'Close open site settlements whose sites are all paid; void empty ones from earlier days.';

    public function handle(CommissionSettlementService $settlements): int
    {
        $dry = (bool) $this->option('dry-run');
        $closed = 0;
        $voided = 0;

        $open = CommissionSettlement::query()->where('status', CommissionSettlement::STATUS_OPEN)->orderBy('id')->get();
        foreach ($open as $s) {
            $rows = CustomerPeriodSummary::where('commission_settlement_id', $s->id)->count();
            $unpaid = CustomerPeriodSummary::where('commission_settlement_id', $s->id)->whereNull('paid_at')->count();

            try {
                if ($rows === 0) {
                    if ($s->settlement_date && $s->settlement_date->isToday()) {
                        continue; // may still be filled today
                    }
                    $this->line(($dry ? '[dry] ' : '')."Void empty {$s->reference}");
                    if (! $dry) {
                        $settlements->voidEmpty($s, null);
                    }
                    $voided++;
                } elseif ($unpaid === 0) {
                    $this->line(($dry ? '[dry] ' : '')."Close {$s->reference} ({$rows} row(s), all paid)");
                    if (! $dry) {
                        $settlements->close($s, null, 'System (auto-close)');
                    }
                    $closed++;
                }
            } catch (\Throwable $e) {
                $this->error("Failed on {$s->reference}: {$e->getMessage()}");
            }
        }

        $this->info(($dry ? '[dry] ' : '')."Done: {$closed} closed, {$voided} voided.");

        return self::SUCCESS;
    }
}
