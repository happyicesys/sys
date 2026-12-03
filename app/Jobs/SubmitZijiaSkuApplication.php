<?php

namespace App\Jobs;

use App\Models\User;
use App\Models\ZijiaSkuApplication;
use App\Services\SmartFreezer\Zijia\ZijiaSkuApplicationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;

/**
 * Sends a product application to Zijia off the web request (Brian, 2026-12-03): they can take minutes to answer.
 * It sends once. The call outlasts Redis' retry_after (90 s), so a second worker is handed the same job while the
 * first still waits: the claim makes that copy do nothing, and `tries` 2 keeps it from being filed as failed.
 */
class SubmitZijiaSkuApplication implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    /** Photos squared, their library looked at (20 s) and the send (`sku_apply_timeout`, 300 s). */
    public int $timeout = 480;

    public function __construct(
        public readonly int $applicationId,
        public readonly ?int $userId,
        public readonly bool $resend,
        public readonly string $token,
    ) {
        $this->onQueue('default');
    }

    public function handle(ZijiaSkuApplicationService $applications): void
    {
        if (! Cache::add('zijia-sku-job:'.$this->token, 1, now()->addDay())) {
            return;
        }
        $app = ZijiaSkuApplication::find($this->applicationId);
        if ($app !== null && $app->isEditable()) {
            $applications->submit($app, $this->userId ? User::find($this->userId) : null, $this->resend);
        }
    }
}
