<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\Menu\NewSkuBackfill;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * One-off (Brian, 2026-11-30): SKUs that reached a machine through a mapping switch from --since
 * until the NEW badge launched get the badge too (they were seeded as old). Lists by default;
 * --apply writes. See App\Services\Menu\NewSkuBackfill.
 */
class BackfillNewSkuArrivals extends Command
{
    protected $signature = 'menu:backfill-new-skus
        {--since=2026-10-01 : first switch date that counts (app timezone)}
        {--vend=* : machine code(s) to limit the listing to}
        {--apply : write the NEW rows}';

    protected $description = 'Badge NEW the SKUs a pre-launch mapping switch brought to a machine (menu NEW badge)';

    public function handle(): int
    {
        $since = CarbonImmutable::parse((string) $this->option('since'))->startOfDay();
        $candidates = NewSkuBackfill::candidates($since);

        $only = array_map('strval', (array) $this->option('vend'));
        if ($only !== []) {
            $candidates = array_values(array_filter($candidates, fn ($c) => in_array($c['vend_code'], $only, true)));
        }

        $products = Product::query()
            ->withoutGlobalScopes()
            ->whereIn('id', array_unique(array_column($candidates, 'product_id')))
            ->pluck('code', 'id');

        usort($candidates, fn ($a, $b) => [$a['vend_code'], $a['arrived_at']] <=> [$b['vend_code'], $b['arrived_at']]);
        $this->table(['Machine', 'SKU', 'Arrived (switch)'], array_map(fn ($c) => [
            $c['vend_code'], $products[$c['product_id']] ?? $c['product_id'], $c['arrived_at']->toDateTimeString(),
        ], $candidates));

        $bySku = collect($candidates)->countBy(fn ($c) => $products[$c['product_id']] ?? $c['product_id'])->sortDesc();
        $this->line('By SKU: '.$bySku->map(fn ($n, $sku) => "{$sku} {$n}")->implode(', '));
        $machines = count(array_unique(array_column($candidates, 'vend_id')));
        $this->info(count($candidates)." SKU(s) on {$machines} machine(s) would turn NEW (switches since {$since->toDateString()}).");

        if (! $this->option('apply')) {
            $this->comment('Dry run: nothing written. Add --apply to write.');

            return self::SUCCESS;
        }

        $changed = NewSkuBackfill::apply($candidates);
        $this->info("Wrote {$changed} NEW row(s).");

        return self::SUCCESS;
    }
}
