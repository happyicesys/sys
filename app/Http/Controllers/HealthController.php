<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Throwable;

/**
 * GET /health — polled every minute by an outside uptime checker, which alerts on a
 * non-200 or a timeout. A frozen box cannot report itself (LSH, 2026-10-29: FPM
 * saturated 10:55–12:51 and the client noticed first), so the alert must come from
 * outside; this endpoint only adds the things a plain page load would not show.
 *
 * Kept cheap: no session, no visitor log (routed outside the web group), one
 * primary-key read and a few Redis calls.
 */
class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $checks = [
            'database' => fn () => DB::select('select 1'),
            'redis' => fn () => Redis::connection()->ping(),
            'horizon' => fn () => $this->horizonRunning(),
        ];

        $maxAge = (int) config('health.vend_data_max_age_minutes');
        if ($maxAge > 0) {
            $checks['machine_data'] = fn () => $this->machineDataFresh($maxAge);
        }

        $failed = [];
        foreach ($checks as $name => $check) {
            try {
                if ($check() === false) {
                    $failed[] = $name;
                }
            } catch (Throwable $e) {
                $failed[] = $name;
                Log::warning("Health check {$name} threw: ".$e->getMessage());
            }
        }

        if ($failed) {
            Log::warning('Health check failed: '.implode(', ', $failed));

            return response()->json(['status' => 'fail', 'failed' => $failed], 503);
        }

        return response()->json(['status' => 'ok']);
    }

    private function horizonRunning(): bool
    {
        // A master's record expires seconds after it stops looping, so a hung
        // Horizon drops out of this list too.
        return collect(app(MasterSupervisorRepository::class)->all())
            ->contains(fn ($master) => ($master->status ?? null) === 'running');
    }

    private function machineDataFresh(int $maxAgeMinutes): bool
    {
        // Machines post every few seconds fleet-wide; the newest row is a PK read.
        $latest = DB::table('vend_data')->orderByDesc('id')->value('created_at');

        return $latest !== null
            && Carbon::parse($latest)->gt(now()->subMinutes($maxAgeMinutes));
    }
}
