<?php

namespace App\Jobs;

use App\Services\SmartFreezer\LostVideoPhoto;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Validation\ValidationException;

/**
 * Asks a freezer for a camera-3 photo after a sale whose video is lost, and keeps looking until it arrives or the tries
 * run out ({@see LostVideoPhoto}). Each attempt is one step; a step that has to wait releases the job.
 */
class TakeLostVideoPhoto implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Steps, not failures: up to 3 photos sent and checked, with waits for a busy machine between them. */
    public int $tries = 12;

    public function __construct(public readonly int $recognitionId)
    {
        $this->onQueue('default');
    }

    public function handle(LostVideoPhoto $photo): void
    {
        try {
            $wait = $photo->step($this->recognitionId);
        } catch (ValidationException $e) {
            report($e);

            return;
        }
        if ($wait !== null && $this->job !== null) {
            $this->release($wait);
        }
    }
}
