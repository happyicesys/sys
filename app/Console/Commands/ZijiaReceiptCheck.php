<?php

namespace App\Console\Commands;

use App\Services\SmartFreezer\Zijia\ZijiaSkuApplicationService;
use App\Services\SmartFreezer\Zijia\ZijiaSkuApprovalService;
use Illuminate\Console\Command;

/** Applications sent to Zijia without an answer: did they receive it? Calls nobody when there is none. */
class ZijiaReceiptCheck extends Command
{
    protected $signature = 'smart-freezer:zijia-receipts';

    protected $description = 'Look for unanswered Zijia applications in their SKU library';

    public function handle(ZijiaSkuApplicationService $applications, ZijiaSkuApprovalService $approvals): int
    {
        $this->line($approvals->retryUnconfirmed().' approvals confirmed');
        $this->line($applications->checkReceipts().' received by Zijia');

        return self::SUCCESS;
    }
}
