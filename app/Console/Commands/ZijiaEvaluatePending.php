<?php

namespace App\Console\Commands;

use App\Services\SmartFreezer\FreezerRecognitionService;
use App\Services\SmartFreezer\OwnAi\OwnAiJudge;
use Illuminate\Console\Command;

/**
 * Re-checks completed freezer AI results still waiting for their sale. A board that was offline
 * sends its TRADE long after the door session, so the result often lands first; this finds the sale
 * once it exists. Scheduled every 10 minutes; reads only the last week of results.
 *
 * Also route A's safety net: a session our own AI was to decide that no Mac answered in time falls back to Zijia
 * (OwnAiJudge::fallBackOverdue), in case its FallBackToZijiaRecognition job never ran.
 */
class ZijiaEvaluatePending extends Command
{
    protected $signature = 'smart-freezer:zijia-evaluate-pending {--days=7}';

    protected $description = 'Judge freezer AI results whose sale has arrived since';

    public function handle(FreezerRecognitionService $recognitions, OwnAiJudge $judge): int
    {
        $fellBack = $judge->fallBackOverdue(max(1, (int) $this->option('days')));
        if ($fellBack > 0) {
            $this->warn("{$fellBack} session(s) no HappyIce AI answered in time: Zijia decides them.");
        }
        $judged = $recognitions->evaluateAwaitingSale(max(1, (int) $this->option('days')));
        if ($judged > 0) {
            $this->info("{$judged} recognition(s) now carry a verdict.");
        }

        return self::SUCCESS;
    }
}
