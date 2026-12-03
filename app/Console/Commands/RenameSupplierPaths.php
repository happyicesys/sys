<?php

namespace App\Console\Commands;

use App\Models\SmartFreezerVideoCopy;
use App\Models\ZijiaSkuApplication;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Files stored before 2026-12-03 sit under folders named after the freezer supplier, and the folder shows in the
 * link a browser opens. Copies each to the new folder and points our row at it; the old file is never deleted.
 * Dry run without --apply; safe to run again.
 */
class RenameSupplierPaths extends Command
{
    protected $signature = 'smart-freezer:rename-supplier-paths {--apply : copy the files and update the rows}';

    protected $description = 'Copy door videos and AI training photos out of the folders named after the supplier';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $videos = $photos = $failed = 0;

        SmartFreezerVideoCopy::query()->where('path', 'like', 'freezer-videos/%/zijia/%')->chunkById(100, function ($rows) use ($apply, &$videos, &$failed) {
            foreach ($rows as $row) {
                $new = preg_replace('#^(freezer-videos/[^/]+)/zijia/#', '$1/door/', $row->path);
                if (! $apply || $this->copy($row->path, $new, 'private')) {
                    $videos++;
                    $apply && $row->update(['path' => $new]);
                } else {
                    $failed++;
                }
            }
        });

        ZijiaSkuApplication::query()->where(fn ($q) => $q->where('model_pics', 'like', '%zijia-sku%')->orWhere('package_image_url', 'like', '%zijia-sku%'))
            ->chunkById(50, function ($apps) use ($apply, &$photos, &$failed) {
                foreach ($apps as $app) {
                    $move = function ($url) use ($apply, &$photos, &$failed) {
                        if (! is_string($url) || ! preg_match('#(?:^|/)(sys/zijia-sku/[^?\#]+)#', $url, $m)) {
                            return $url;
                        }
                        $new = str_replace('sys/zijia-sku/', 'sys/freezer-sku/', $m[1]);
                        if ($apply && ! $this->copy($m[1], $new, 'public')) {
                            $failed++;

                            return $url;
                        }
                        $photos++;

                        return str_replace('sys/zijia-sku/', 'sys/freezer-sku/', $url);
                    };
                    $pics = array_map(fn ($list) => array_map($move, (array) $list), (array) $app->model_pics);
                    $package = $move($app->package_image_url);
                    if ($apply) {
                        $app->timestamps = false;
                        $app->update(['model_pics' => $pics, 'package_image_url' => $package]);
                    }
                }
            });

        $this->info(($apply ? 'Moved' : 'Would move')." {$videos} video(s) and {$photos} photo link(s); {$failed} failed.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function copy(string $from, string $to, string $visibility): bool
    {
        $disk = Storage::disk();
        if (! $disk->exists($to)) {
            if (! $disk->exists($from) || ! $disk->copy($from, $to)) {
                return false;
            }
        }

        return $disk->setVisibility($to, $visibility) && $disk->exists($to);
    }
}
