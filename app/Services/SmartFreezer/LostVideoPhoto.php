<?php

namespace App\Services\SmartFreezer;

use App\Jobs\TakeLostVideoPhoto;
use App\Models\FreezerControlCommand;
use App\Models\SmartFreezerRecognition;
use App\Models\Vend;
use App\Services\Freezer\FreezerControlService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A camera-3 photo right after a sale whose video is lost (Brian, 2026-11-29, #321 on 50001: "check the previous video
 * last scene and the screenshot of cam 3 now, and compare whether customer taken or not?").
 *
 * When a camera drops while the door is open ({@see CameraDropInSession}) or Zijia answers 401 (video error / frames
 * lost), no AI can see the take. The freezer as the customer left it can still be seen: mark1 asks the freezer for a
 * camera-3 still (`photo` op, the same command the Setting/Edit photo tiles send) once the lid is shut. Our own AI on the
 * office Macs reads it from its export and compares it with the scene before the sale (the sale's own first frames, else
 * the previous sale's last), instead of waiting for the next customer's video, which may be hours away.
 *
 * Nothing here decides money: the photo is evidence for the Mac's backup answer, which always goes to a person.
 * Read-only for the cabinet (a photo never touches the door), allowed mid-sale by the app, so the only guard needed is
 * "no newer session yet": once another customer has opened the freezer, the photo would show THEIR visit, and the next
 * sale's own video covers this one anyway.
 *
 * The command row says which sale it belongs to by name (`requested_by_name`, {@see self::requestedBy()}), so the panel's
 * photo history shows "HappyIce AI: after lost video #321" and the export finds it without a new column.
 */
final class LostVideoPhoto
{
    public const CAMERA = 3;

    /** The job's wait after sending, before it looks at the answer (the device answers a photo in ~4 s). */
    public const CHECK_AFTER_SECONDS = 20;

    /** The job's wait while another command (or our own photo) still waits for the machine. */
    public const BUSY_WAIT_SECONDS = 15;

    public function __construct(
        private readonly CameraDropInSession $drops,
        private readonly FreezerSaleLocator $sales,
        private readonly FreezerControlService $control,
    ) {}

    public static function requestedBy(int $recognitionId): string
    {
        return 'HappyIce AI: after lost video #'.$recognitionId;
    }

    /**
     * Called when a session opens and when Zijia's result lands. Queues the photo once per session when its video is
     * lost. Never throws: the recognition flow must never stop over a photo.
     */
    public function consider(?SmartFreezerRecognition $recognition): void
    {
        try {
            if ($recognition === null || ! config('smart_freezer.lost_video_photo.enabled')
                || $recognition->status === SmartFreezerRecognition::STATUS_SKIPPED
                || $recognition->vend_id === null || $recognition->session_ref === null) {
                return;
            }
            $vend = $recognition->vend;
            if ($vend === null || $vend->machine_type !== Vend::MACHINE_TYPE_SMART_FREEZER || ! $this->lost($recognition)) {
                return;
            }
            if (Cache::add('freezer:lost-video-photo:'.$recognition->id, 1, now()->addDay())) {
                TakeLostVideoPhoto::dispatch($recognition->id)
                    ->delay(now()->addSeconds(max(0, (int) config('smart_freezer.lost_video_photo.delay_seconds'))));
                Log::info('freezer lost video: camera-3 photo queued', ['recognition' => $recognition->id, 'vend' => $vend->code]);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** The video cannot show the take: Zijia's 401, or a camera dropped while the door was open. */
    public function lost(SmartFreezerRecognition $recognition): bool
    {
        if ((int) $recognition->order_status === 401) {
            return true;
        }
        $sale = $recognition->vend && $recognition->session_ref
            ? $this->sales->find($recognition->vend, (string) $recognition->session_ref, $recognition->created_at)
            : null;

        return $this->drops->find($recognition->vend_id, $recognition->session_ref, $sale?->created_at) !== null;
    }

    /**
     * One step of the job: ask for the photo, or look at the answer. Returns the seconds to wait before the next step,
     * or null when there is nothing more to do (a photo arrived, a newer session started, the session is too old, or
     * the tries ran out).
     */
    public function step(int $recognitionId): ?int
    {
        $recognition = SmartFreezerRecognition::with('vend')->find($recognitionId);
        $vend = $recognition?->vend;
        if ($vend === null || $recognition->session_ref === null) {
            return null;
        }
        $start = CameraDropInSession::sessionStart($recognition->session_ref);
        if ($start === null) {
            return null;
        }
        if ($this->newerSessionStarted($recognition, $start)) {
            Log::info('freezer lost video: no photo, a newer session started', ['recognition' => $recognitionId]);

            return null;
        }

        $name = self::requestedBy($recognition->id);
        $ours = FreezerControlCommand::where('vend_id', $vend->id)->where('op', 'photo')
            ->where('requested_by_name', $name)->orderBy('id')->get();
        if ($ours->contains(fn (FreezerControlCommand $c) => $c->attachment_path !== null)) {
            return null;
        }
        if ($ours->contains(fn (FreezerControlCommand $c) => $c->status === FreezerControlCommand::STATUS_PENDING
            && $c->expires_at !== null && $c->expires_at->isFuture())) {
            return self::BUSY_WAIT_SECONDS;
        }
        $maxAge = max(1, (int) config('smart_freezer.lost_video_photo.max_age_minutes'));
        if (Carbon::createFromTimestamp($start)->lt(Carbon::now()->subMinutes($maxAge))) {
            Log::info('freezer lost video: no photo, the session is too old', ['recognition' => $recognitionId]);

            return null;
        }
        if ($ours->count() >= max(1, (int) config('smart_freezer.lost_video_photo.max_photos'))) {
            Log::warning('freezer lost video: camera 3 gave no photo', [
                'recognition' => $recognitionId, 'answers' => $ours->pluck('response_msg')->all(),
            ]);

            return null;
        }
        if ($this->control->hasPendingCommand($vend)) {
            return self::BUSY_WAIT_SECONDS;
        }

        $this->control->dispatch($vend, 'photo', ['cameraId' => self::CAMERA], null, null, null, $name);

        return self::CHECK_AFTER_SECONDS;
    }

    /** Another customer has started a session on this freezer since (a door try of the same sale does not count). */
    private function newerSessionStarted(SmartFreezerRecognition $recognition, int $start): bool
    {
        return SmartFreezerRecognition::query()
            ->where('vend_id', $recognition->vend_id)
            ->where('id', '>', $recognition->id)
            ->where('status', '!=', SmartFreezerRecognition::STATUS_SKIPPED)
            ->pluck('session_ref')
            ->contains(fn ($ref) => (CameraDropInSession::sessionStart($ref) ?? 0) > $start);
    }
}
