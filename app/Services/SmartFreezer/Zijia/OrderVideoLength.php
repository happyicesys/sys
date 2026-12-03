<?php

namespace App\Services\SmartFreezer\Zijia;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Whole seconds of an order video, for the required `videoDuration` (§4.2): their push carries none, so every request
 * said 0. Read from the file's header where it lies (~2 s). Never in the way of a recognition: no answer in time = 0.
 */
class OrderVideoLength
{
    /** @param  list<string>  $urls  one session's cameras, of the same length: the first that can be read counts */
    public function seconds(array $urls): int
    {
        $bin = (string) config('smart_freezer.clips.ffprobe_bin');
        $url = (string) ($urls[0] ?? '');
        $limit = (int) config('smart_freezer.zijia.algorithm.duration_probe_seconds');
        if ($limit <= 0 || ! str_starts_with($url, 'https://') || $bin === '' || ! is_executable($bin)) {
            return 0;
        }
        try {
            $process = new Process([$bin, '-v', 'error', '-protocol_whitelist', 'https,tls,tcp', '-show_entries', 'format=duration', '-of', 'csv=p=0', $url]);
            $process->setTimeout($limit);
            $process->run();
            $seconds = trim($process->getOutput());

            return $process->isSuccessful() && is_numeric($seconds) ? max(0, (int) ceil((float) $seconds)) : 0;
        } catch (Throwable $e) {
            Log::info('zijia order video length not read', ['error' => $e->getMessage()]);

            return 0;
        }
    }
}
