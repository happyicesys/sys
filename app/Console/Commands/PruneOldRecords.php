<?php

namespace App\Console\Commands;

use App\Models\PaymentGatewayLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Nightly clean-up of records nothing reads once they are old (audit 2026-12-24, disk at 86%). Small chunks and a
 * nightly cap, so the first weeks work through the backlog without holding a lock or slowing the morning.
 *
 * Kept for good: every payment row itself, everything about a PAID or refunded payment, user logs, sales,
 * the hourly rainfall figures.
 */
class PruneOldRecords extends Command
{
    protected $signature = 'storage:prune-old-records {--apply : Change rows; without it only counts} {--max=200000 : Most rows per table per run}';

    protected $description = 'Remove old temperature alerts, Grab call probes, raw rainfall readings and the raw text of payments never made';

    private const CHUNK = 5000;

    public function handle(): int
    {
        $this->work('alerts (30 days)', fn () => DB::table('alerts')->where('created_at', '<', now()->subDays(30)));

        $this->work('delivery_platform_auth_probes (30 days)', fn () => DB::table('delivery_platform_auth_probes')
            ->where('created_at', '<', now()->subDays(30)));

        // Only days already turned into hourly figures; the widest rebuild reads 14 days back.
        $this->work('weather_readings (60 days)', fn () => DB::table('weather_readings')
            ->where('observed_at', '<', now()->subDays(60)->startOfDay())
            ->whereRaw('EXISTS (SELECT 1 FROM fact_rainfall_hourly f WHERE f.date = DATE(weather_readings.observed_at))'));

        // A QR nobody paid: the row stays, only the gateway's raw request/response text goes.
        $this->work(
            'payment_gateway_logs raw text, unpaid (90 days)',
            fn () => DB::table('payment_gateway_logs')
                ->whereIn('status', [PaymentGatewayLog::STATUS_PENDING, PaymentGatewayLog::STATUS_DECLINE])
                ->whereNull('approved_at')
                ->where('is_dispensed', false)
                ->where('created_at', '<', now()->subDays(90))
                ->where(fn ($q) => $q->whereNotNull('request')->orWhereNotNull('response')),
            ['request' => null, 'response' => null],
        );

        return self::SUCCESS;
    }

    /** @param  array<string, null>|null  $blank  columns to empty; null deletes the rows */
    private function work(string $label, callable $query, ?array $blank = null): void
    {
        if (! $this->option('apply')) {
            $this->line("{$label}: {$query()->count()} row(s) would change");

            return;
        }

        $max = max(1, (int) $this->option('max'));
        $total = 0;
        do {
            $limit = min(self::CHUNK, $max - $total);
            $rows = $query()->limit($limit);
            $changed = $blank === null ? $rows->delete() : $rows->update($blank);
            $total += $changed;
        } while ($changed === $limit && $total < $max);

        $this->line("{$label}: {$total} row(s)");
    }
}
