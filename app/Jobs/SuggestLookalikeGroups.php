<?php

namespace App\Jobs;

use App\Services\SmartFreezer\LookalikeSuggester;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Runs "Suggest with Claude" (LookalikeSuggester) off the web request — one call over every freezer product's photo
 * takes a minute or more — and leaves the answer in the cache for the Products page to read. One try: each call is
 * paid; a person presses the button again if it failed.
 */
class SuggestLookalikeGroups implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const CACHE_KEY = 'lookalike-suggest';

    /** How long a finished answer stays readable. */
    public const KEEP_SECONDS = 86400;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public readonly ?int $userId, public readonly string $runId)
    {
        $this->onQueue('low');
    }

    public function handle(LookalikeSuggester $suggester): void
    {
        try {
            $groups = $suggester->suggest();
            $this->finish(['status' => 'done', 'groups' => $groups]);
        } catch (Throwable $e) {
            report($e);
            $this->finish(['status' => 'failed', 'error' => $e->getMessage()]);
        }
    }

    public function failed(?Throwable $e): void
    {
        // A timeout or a dead worker: the page must not say "running" forever.
        $this->finish(['status' => 'failed', 'error' => $e?->getMessage() ?: __('The suggestion run stopped.')]);
    }

    private function finish(array $state): void
    {
        $current = Cache::get(self::CACHE_KEY);
        if (is_array($current) && ($current['run_id'] ?? null) !== $this->runId) {
            return; // a newer run replaced this one
        }
        Cache::put(self::CACHE_KEY, array_merge($current ?: [], $state, ['finished_at' => now()->toIso8601String()]), self::KEEP_SECONDS);
    }
}
