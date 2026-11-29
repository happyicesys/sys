<?php

namespace App\Jobs;

use App\Models\SmartFreezerRecognition;
use App\Services\SmartFreezer\OwnAi\OwnAiJudge;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Route A's safety net: `fallback_minutes` after a door session that our own AI was to decide opened, Zijia decides it
 * if no Mac has answered (OwnAiJudge::fallBack). A no-op once a Mac answered. `smart-freezer:zijia-evaluate-pending`
 * repeats it for a job that never ran.
 */
class FallBackToZijiaRecognition implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public readonly int $recognitionId)
    {
        $this->onQueue('low');
    }

    public function handle(OwnAiJudge $judge): void
    {
        $recognition = SmartFreezerRecognition::with('vend')->find($this->recognitionId);
        if ($recognition !== null) {
            $judge->fallBack($recognition);
        }
    }
}
