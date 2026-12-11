<?php

namespace App\Jobs\Freezer;

use App\Models\Vend;
use App\Services\Screenshot\FreezerMenuScreenshots;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Asks one freezer for a picture of its shop page, FreezerMenuScreenshots::DEBOUNCE_SECONDS after a menu push. Every
 * push of a burst queues one of these; only the one that finds the due time passed sends (the last push's).
 */
class RequestFreezerMenuScreenshot implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public int $vendId) {}

    public function handle(FreezerMenuScreenshots $shots): void
    {
        if (! $shots->takeDue($this->vendId)) {
            return;
        }
        $vend = Vend::withoutGlobalScopes()->find($this->vendId);
        if ($vend && $vend->is_active) {
            $shots->request($vend, null);
        }
    }
}
