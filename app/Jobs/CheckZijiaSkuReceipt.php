<?php

namespace App\Jobs;

use App\Models\ZijiaSkuApplication;
use App\Services\SmartFreezer\Zijia\ZijiaSkuApplicationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;

/** Ten minutes after a send Zijia did not answer (Brian, 2026-12-03): did they receive it? */
class CheckZijiaSkuReceipt implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    public int $timeout = 80;

    public function __construct(public readonly int $applicationId, public readonly Carbon $submittedAt)
    {
        $this->onQueue('default');
    }

    public function handle(ZijiaSkuApplicationService $applications): void
    {
        $app = ZijiaSkuApplication::find($this->applicationId);
        // Answered, decided or sent again since: not this send's to judge.
        if ($app !== null && $app->isProcessing() && $app->submitted_at->timestamp === $this->submittedAt->timestamp) {
            $applications->checkReceipt($app);
        }
    }
}
