<?php

namespace App\Console\Commands\Accounting;

use App\Models\CardSettlementReport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/** Fingerprint settlement files uploaded before 2026-12-05, so a repeat of one of them is refused too. */
class BackfillSettlementFileHashesCommand extends Command
{
    protected $signature = 'card-settlement:backfill-file-hashes {--apply : write (default counts only)}';

    protected $description = 'Store file_sha1 for card settlement reports that have none';

    public function handle(): int
    {
        $done = $missing = 0;
        CardSettlementReport::with('attachment')->whereNull('file_sha1')->orderBy('id')
            ->each(function (CardSettlementReport $r) use (&$done, &$missing) {
                $path = $r->attachment?->local_url;
                $disk = Storage::disk($r->fileDisk());
                if (! $path || ! $disk->exists($path)) {
                    $missing++;

                    return;
                }
                $sha = sha1($disk->get($path));
                if ($this->option('apply')) {
                    $r->forceFill(['file_sha1' => $sha])->saveQuietly();
                }
                $done++;
            });
        $this->info(($this->option('apply') ? 'Stored' : 'Would store')." {$done}; file not found for {$missing}.");

        return self::SUCCESS;
    }
}
