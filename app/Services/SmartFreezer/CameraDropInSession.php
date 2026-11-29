<?php

namespace App\Services\SmartFreezer;

use App\Models\FreezerControlCommand;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * A camera that dropped while a freezer door session was open, so its videos do not show the whole visit
 * (Brian, 2026-11-29; 50001 #309 at 17:12 and #313 at 02:32).
 *
 * Seen on 50001: lifting the lid knocks camera 3's USB device off the bus a fraction of a second before the
 * door switch reads open, Android's camera server crashes with it, every camera stops recording, and Zijia's
 * host never reopens them. The uploaded videos end as the customer reaches for the lid, so no AI can see what
 * was taken: Zijia answers 401 (video error / frames lost) or, worse, judges the few seconds it has, and our
 * own AI and Claude count "nothing taken" from them. Write-up: apk/smart-freezer/SHORT_VIDEO_AND_LOCK_JAM_50001_2026-11-29.md.
 *
 * The evidence is the freezer app's own camera event (HostEventRelay, op `camera`, filed by
 * FreezerControlService::recordAck as a `source = event` row the moment the host reports it): "camera 3
 * disconnected (code 0)", or "camera 5 exception (code 2): …". Any camera counts, because one camera's drop
 * takes the camera server and so every recording down (11-20: camera 5's drops cut camera 3's video too).
 * The one exception is Zijia's code 4 (需要复位设备, long offline): that camera was not recording, so losing it
 * cuts nothing — 50001's dead camera 4 files it every so often.
 *
 * The window is the session's start (the ref's epoch, the board's clock) less BEFORE_SECONDS, to the door's
 * close plus AFTER_CLOSE_SECONDS; with no close known, OPEN_ENDED_SECONDS after the start. The event's time is
 * mark1's arrival time; on 50001 it ran ~1.3 s behind the board's clock, inside the margins. A drop while the
 * customer is still choosing (before the door) also counts: a person checks, which costs less than a missed take.
 *
 * Read by CardPaymentService (such a session never charges on its own), ClaudeShadowRecognitionService (not
 * worth a call) and AI Recognition (the row says the video is incomplete). It decides nothing on Zijia's side.
 */
final class CameraDropInSession
{
    public const OP = 'camera';

    public const BEFORE_SECONDS = 5;

    public const AFTER_CLOSE_SECONDS = 10;

    public const OPEN_ENDED_SECONDS = 300;

    /** Zijia's camera exception code for a camera long offline (需要复位设备): it was not recording. */
    private const CODE_LONG_OFFLINE = 4;

    /**
     * The first camera drop inside this session's door window, else null.
     *
     * @return array{camera: int, at: Carbon, text: string}|null
     */
    public function find(?int $vendId, ?string $sessionRef, ?DateTimeInterface $doorClosedAt): ?array
    {
        return $this->findMany(['s' => [$vendId, $sessionRef, $doorClosedAt]])['s'] ?? null;
    }

    /**
     * The first camera drop of each session, in one query for all of them.
     *
     * @param  array<int|string, array{0: int|null, 1: string|null, 2: DateTimeInterface|null}>  $sessions  key => [vend id, session ref, door closed at]
     * @return array<int|string, array{camera: int, at: Carbon, text: string}> key => the drop, only for sessions with one
     */
    public function findMany(array $sessions): array
    {
        $windows = [];
        foreach ($sessions as $key => [$vendId, $sessionRef, $doorClosedAt]) {
            $window = $vendId ? self::window($sessionRef, $doorClosedAt) : null;
            if ($window !== null) {
                $windows[$key] = [(int) $vendId, $window[0], $window[1]];
            }
        }
        if ($windows === []) {
            return [];
        }

        $events = FreezerControlCommand::query()
            ->where('op', self::OP)
            ->where('source', FreezerControlCommand::SOURCE_EVENT)
            ->whereIn('vend_id', array_values(array_unique(array_column($windows, 0))))
            ->whereBetween('created_at', [min(array_column($windows, 1)), max(array_column($windows, 2))])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['vend_id', 'response_msg', 'created_at'])
            ->filter(fn (FreezerControlCommand $c) => self::cutsVideo($c->response_msg));

        $found = [];
        foreach ($windows as $key => [$vendId, $from, $to]) {
            $event = $events->first(fn (FreezerControlCommand $c) => (int) $c->vend_id === $vendId && $c->created_at->betweenIncluded($from, $to));
            if ($event !== null) {
                $found[$key] = ['camera' => self::parse($event->response_msg)['camera'], 'at' => $event->created_at, 'text' => (string) $event->response_msg];
            }
        }

        return $found;
    }

    /**
     * The window a drop is looked for in, or null when the ref carries no start ("SF-50001-1795890727-4" => 1795890727).
     *
     * @return array{0: Carbon, 1: Carbon}|null
     */
    public static function window(?string $sessionRef, ?DateTimeInterface $doorClosedAt): ?array
    {
        $start = self::sessionStart($sessionRef);
        if ($start === null) {
            return null;
        }
        $from = Carbon::createFromTimestamp($start - self::BEFORE_SECONDS, config('app.timezone'));
        $to = $doorClosedAt !== null
            ? Carbon::instance($doorClosedAt)->setTimezone(config('app.timezone'))->addSeconds(self::AFTER_CLOSE_SECONDS)
            : null;
        if ($to === null || $to->lt($from)) {
            $to = $from->copy()->addSeconds(self::BEFORE_SECONDS + self::OPEN_ENDED_SECONDS);
        }

        return [$from, $to];
    }

    /** The second a kiosk session started: "SF-50001-1793784418-6" (a door try's "…-6R2" too) => 1793784418. */
    public static function sessionStart(?string $sessionRef): ?int
    {
        return preg_match('/^SF-.+-(\d{9,})-\d+(R\d+)?$/', (string) $sessionRef, $m) ? (int) $m[1] : null;
    }

    /** True for a camera event that ends recordings: any disconnect, any exception but a long-offline camera's. */
    public static function cutsVideo(?string $message): bool
    {
        $event = self::parse($message);

        return $event !== null && ($event['kind'] === 'disconnected' || $event['code'] !== self::CODE_LONG_OFFLINE);
    }

    /**
     * The freezer app's camera event line (HostEventRelay).
     *
     * @return array{camera: int, kind: string, code: int}|null
     */
    public static function parse(?string $message): ?array
    {
        return preg_match('/^camera (\d+) (disconnected|exception) \(code (-?\d+)\)/', (string) $message, $m)
            ? ['camera' => (int) $m[1], 'kind' => $m[2], 'code' => (int) $m[3]]
            : null;
    }
}
