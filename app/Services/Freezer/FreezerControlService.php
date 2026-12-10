<?php

namespace App\Services\Freezer;

use App\Jobs\PublishMqtt;
use App\Models\FreezerControlCommand;
use App\Models\User;
use App\Models\Vend;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Remote cabinet controls for smart freezers: mark1 -> device over MQTT, device -> mark1 answer.
 *
 * Protocol (mirrored in apk/smart-freezer FREEZER_REMOTE_CONTROL.md):
 * - Down: signed `CM<code>` frame, JSON `{"Type":"FREEZERCTL","time","action":"","mid","cmdId","op","args","expiresAt"}`.
 * - Up:   `FREEZERCTLACK` over MQTT or HTTP vend-data, `{"cmdId","op","result","msg","status":{…},"ts"}`.
 *
 * The device refuses replays (it remembers cmdIds), expired frames, and door commands during a sale,
 * so this side only has to record intent, send once, and store the answer.
 *
 * Log retention is 72 hours on both sides: `freezer-logs:prune` (hourly) clears uploaded files and
 * excerpts older than that; the machine's own archive drops its segments on the same window.
 */
class FreezerControlService
{
    /** Seconds a command may wait for the device before it is refused as expired / shown as timeout. */
    public const TTL_SECONDS = 60;

    /** Ops mark1 may send, with the argument each takes. */
    public const OPS = [
        'status', 'lock', 'unlock', 'fan', 'light', 'compressor', 'comprmode', 'setpoint', 'volume', 'logs',
        // APK v14
        'selfcheck', 'restart', 'reboot', 'photo', 'diag', 'sdkcall', 'beep',
        // APK v20
        'fanmode',
        // APK v22
        'delta',
        // APK v33
        'clip',
        // APK v49
        'demistmode',
        // APK v59
        'costume',
        // APK v64
        'zijiaai',
    ];

    /**
     * What an operator may send to its own freezer from Setting/Edit (Brian, 2026-12-10;
     * App\Support\MachineSettingsAccess): running the cabinet day to day. Left to HappyIce staff: the door
     * (lock / unlock, own permission), the service provider's AI switch, the compressor and its control mode, the
     * thermostat delta, reboot, log pulls, diagnostics, clips and the raw SDK call.
     */
    public const OPERATOR_OPS = [
        'status', 'setpoint', 'fan', 'fanmode', 'demistmode', 'light', 'volume', 'costume',
        'photo', 'selfcheck', 'beep', 'restart',
    ];

    /** Ops that end or restart the app / the box: confirmed in the UI, refused by the device mid-sale. */
    public const DISRUPTIVE_OPS = ['restart', 'reboot'];

    /** Ops that need APK 14 (the first build with the second batch of controls). */
    public const BATCH2_OPS = ['selfcheck', 'restart', 'reboot', 'photo', 'diag', 'sdkcall', 'beep'];

    public const MIN_APK_VERSION_CODE_BATCH2 = 14;

    /**
     * Ops that need APK 20: the AG-325's own control registers — compressor 0x0104 (压缩机控制) and
     * fan 0x0109 (风机控制) — through the plugin's `thermostatControl` (BoxSDK 1.1.0), proven on 50001
     * 2026-09-29. `comprmode` MUST stay behind this gate: an app before v20 maps it to the SDK's
     * `setComprMode`, which Zijia documents as cool (0) / HEAT (1) — "Remote" there could ask a
     * freezer to heat.
     */
    public const THERMOSTAT_MODE_OPS = ['comprmode', 'fanmode'];

    public const MIN_APK_VERSION_CODE_THERMOSTAT_MODES = 20;

    /**
     * Ops that need APK 22: the AG-325's differential C0 (register 0x1002) through BoxSDK 1.2.0
     * `setThermostatDelta`. An older app does not know the op and would drop it unanswered.
     */
    public const DELTA_OPS = ['delta'];

    public const MIN_APK_VERSION_CODE_DELTA = 22;

    /**
     * `clip` needs APK 33: record N seconds from a camera and upload it as one of our own door clips
     * (`smart_freezer_clips`, session ref `SF-<code>-<epoch s>-0`) — the camera-5 check. The device
     * refuses it while a sale owns the cabinet, so a sale's own clip is never cut short.
     */
    public const CLIP_OPS = ['clip'];

    public const MIN_APK_VERSION_CODE_CLIP = 33;

    public const CLIP_SECONDS_DEFAULT = 10;

    public const CLIP_SECONDS_MIN = 3;

    public const CLIP_SECONDS_MAX = 60;

    /**
     * From APK 22 the AG-325's fan output is run as the demister fan above the glass lid: the app keeps
     * it on (DemistFanKeeper), each fan On/Off takes it to remote itself, and an Off turns back on
     * after 30 minutes. The page shows one "Demist fan" row instead of Cabinet fan + Fan control.
     */
    public const MIN_APK_VERSION_CODE_DEMIST_FAN = 22;

    /**
     * `demistmode` needs APK 49: how the demist fan runs, the service panel's two Fan buttons (Brian,
     * 2026-11-05). Not `fanmode`, which is the controller's own register. Every app from 36 reports the
     * mode as `fanMode` in its status, so the page can show it on a unit that cannot yet take the command.
     */
    public const DEMIST_MODE_OPS = ['demistmode'];

    public const MIN_APK_VERSION_CODE_DEMIST_MODE = 49;

    /**
     * `costume` needs APK 59: the welcome bear's event costume on or off (Brian, 2026-11-20). Off is the
     * normal bear; On is whatever costume that app build carries (Christmas first) — mark1 sends no art,
     * only the switch. An app setting: not disruptive, not refused mid-sale. App 59+ reports it in its
     * status as `eventCostume: {on, name}`, `name` null when the build carries no costume.
     */
    public const EVENT_COSTUME_OPS = ['costume'];

    public const MIN_APK_VERSION_CODE_EVENT_COSTUME = 59;

    /**
     * `zijiaai` needs APK 64: whether Zijia's AI decides this freezer's door sessions (Brian, 2026-11-29). Off = our own
     * HappyIce AI decides, Zijia only as the backup (OwnAiJudge reads it from the status snapshot's `zijiaAi`). The
     * freezer holds the setting, and its Freezer care panel switches the same one. An app setting: not disruptive,
     * not refused mid-sale. Admin-only on this page (FreezerControlController), since it decides who sets the charge.
     */
    public const ZIJIA_AI_OPS = ['zijiaai'];

    public const MIN_APK_VERSION_CODE_ZIJIA_AI = 64;

    /** Modes as the APK names them (DemistFanMode.wire). */
    public const DEMIST_MODES = ['always', 'cycle5'];

    /** The AG-325's own C0 range (manual parameter table; factory value 3). The APK enforces it too. */
    public const DELTA_MIN = 1;

    public const DELTA_MAX = 25;

    /** The device's fixed diagnostic probes (DiagProbe on the APK) — a closed list, never free text. */
    public const DIAG_PROBES = [
        'system' => 'System — build, clock, uptime, boot reason',
        'battery' => 'Battery / mains as Android sees it',
        'storage' => 'Storage — free space on /data and the card',
        'network' => 'Network — interfaces, routes, modem registration',
        'processes' => 'Processes — ours, the host, memory',
        'load' => 'Load — CPU, top processes',
        'host' => 'Service provider host — package version, services, its log files',
    ];

    /** `beep`: seconds of "find the machine" pulses (RemoteControlParser on the APK). */
    public const BEEP_SECONDS_DEFAULT = 3;

    public const BEEP_SECONDS_MAX = 10;

    /** `photo`: camera ids as the host numbers them. */
    public const CAMERA_ID_MAX = 7;

    /** `sdkcall`: what may be handed to BoxSDK.call — a bare action name and a small JSON object. */
    public const SDK_ACTION_PATTERN = '/^[A-Za-z][A-Za-z0-9_]{2,39}$/';

    public const SDK_PARAMS_MAX = 512;

    /** Largest camera still accepted, bytes. */
    public const PHOTO_UPLOAD_MAX_BYTES = 6291456;

    /** Bounds for `logs` args (mirror DeviceLog on the APK). */
    public const LOG_LINES_MIN = 200;

    public const LOG_LINES_MAX = 20000;

    public const LOG_LINES_DEFAULT = 5000;

    public const LOG_MINUTES_MIN = 1;

    public const LOG_MINUTES_MAX = 2880;

    public const LOG_MINUTES_DEFAULT = 60;

    public const LOG_GREP_MAX = 64;

    /** Longest `log` excerpt kept per command. */
    public const RESPONSE_LOG_MAX_BYTES = 16384;

    /** Largest full-log upload accepted, bytes gzipped. */
    public const LOG_UPLOAD_MAX_BYTES = 4194304;

    /**
     * Setpoint range accepted by the APK (ThermostatLimits). The top was -5 until Brian raised it to 0 °C
     * (2026-10-24); the AG-325 itself allows -45..+10. A freezer app older than 39 still refuses above -5.
     */
    public const SETPOINT_MIN = -30;

    public const SETPOINT_MAX = 0;

    /** APK 39 (published 2026-10-24) raised the setpoint top from -5 to 0 °C; an older app refuses above -5. */
    public const MIN_APK_VERSION_CODE_SETPOINT_ZERO = 39;

    public const SETPOINT_MAX_BEFORE_39 = -5;

    /**
     * APK 40: the compressor Off carries `minutes`, how long until the controller gets the compressor
     * back (Brian, 2026-10-25). The app takes it to remote itself, holds it off for that long instead of
     * its 30-minute remote limit, then hands it back so the setpoint loop starts it again — and files
     * the hand-back with a fresh status, so this page stops showing "off". An older app would ignore
     * the minutes and hand the compressor back after 30 minutes.
     */
    public const MIN_APK_VERSION_CODE_TIMED_OFF = 40;

    /** Choices for the timed Off, minutes: half an hour, then whole hours to 12. */
    public const COMPRESSOR_OFF_MINUTES = [30, 60, 120, 180, 240, 300, 360, 420, 480, 540, 600, 660, 720];

    /**
     * Smallest APK versionCode that understands FREEZERCTL.
     *
     * 13, not 11: two different builds were both numbered 12 and the one published to the OTA
     * channel (sha 186db185…, the F1 audit-fix batch) has no handler at all, so every command to a
     * unit on 12 is dropped without an answer — seen on 50002 on 2026-09-16. 13 is the first build
     * that carries the controls, and `comprmode` plus the control-mode flags exist only there.
     */
    public const MIN_APK_VERSION_CODE = 13;

    /**
     * Validates, records and sends one command.
     *
     * @param  string|null  $source  `schedule` for a setpoint-schedule run; mark1 otherwise
     *
     * @throws ValidationException when the op or its argument is not acceptable
     */
    public function dispatch(Vend $vend, string $op, array $args, ?User $user, ?string $ip, ?string $source = null, ?string $requestedByName = null): FreezerControlCommand
    {
        $clean = $this->validate($op, $args);
        $now = Carbon::now();

        $command = FreezerControlCommand::create([
            'vend_id' => $vend->id,
            'cmd_id' => (string) Str::ulid(),
            'op' => $op,
            'args' => $clean ?: null,
            'status' => FreezerControlCommand::STATUS_PENDING,
            'requested_by' => $user?->id,
            'requested_by_name' => $requestedByName ?? $user?->name,
            'source' => $source ?? FreezerControlCommand::SOURCE_MARK1,
            'ip' => $ip,
            'expires_at' => $now->copy()->addSeconds(self::TTL_SECONDS),
        ]);

        PublishMqtt::dispatch('CM'.$vend->code, $this->frame($vend, $command, $now))->onQueue('high');

        Log::info('Freezer remote control sent', [
            'vend_code' => $vend->code, 'cmd_id' => $command->cmd_id, 'op' => $op, 'args' => $clean,
            'user_id' => $user?->id, 'user_name' => $user?->name, 'ip' => $ip,
        ]);

        return $command;
    }

    /**
     * True while an earlier command still waits for the machine's answer. One command at a time per
     * machine: the device executes them serially anyway, and a queue of taps behind a slow host is how
     * a technician ends up double-actuating.
     */
    public function hasPendingCommand(Vend $vend): bool
    {
        return FreezerControlCommand::where('vend_id', $vend->id)
            ->where('status', FreezerControlCommand::STATUS_PENDING)
            ->where('expires_at', '>', Carbon::now())
            ->exists();
    }

    /**
     * The Advance Control page's "Restart APK" on a freezer (Brian, 2026-11-10). The vending boards'
     * `REBOOTANDROID` frame means nothing to the freezer app (it logs "unhandled command" and carries
     * on), so the button sends the panel's own `restart` op instead: the app answers first, then
     * relaunches, and answers `busy` while a sale owns the cabinet.
     *
     * @throws ValidationException when the machine cannot take it now (`restart` key)
     */
    public function requestAppRestart(Vend $vend, ?User $user, ?string $ip): FreezerControlCommand
    {
        if (empty($vend->code)) {
            throw ValidationException::withMessages(['restart' => __('This machine has no code.')]);
        }
        if ((int) $vend->apk_version_code < self::MIN_APK_VERSION_CODE_BATCH2) {
            throw ValidationException::withMessages(['restart' => __('This machine\'s app is too old for this control (needs versionCode :version).', ['version' => self::MIN_APK_VERSION_CODE_BATCH2])]);
        }
        if ($this->hasPendingCommand($vend)) {
            throw ValidationException::withMessages(['restart' => __('Waiting for the machine to answer the previous command.')]);
        }

        return $this->dispatch($vend, 'restart', [], $user, $ip);
    }

    /** Signed downlink frame, same envelope as SCREENSHOT / OTA_CHECK. */
    public function frame(Vend $vend, FreezerControlCommand $command, Carbon $now): string
    {
        $fid = 1;
        $content = base64_encode(json_encode([
            'Type' => 'FREEZERCTL',
            'time' => $now->timestamp,
            'action' => '',
            'mid' => $vend->code,
            'cmdId' => $command->cmd_id,
            'op' => $command->op,
            'args' => (object) ($command->args ?? []),
            'expiresAt' => $command->expires_at->timestamp,
        ]));
        $length = strlen($content);
        $key = $vend->private_key ?: config('vend.private_key', '123456789110138A');

        return $fid.','.$length.','.$content.','.md5($fid.','.$length.','.$content.$key);
    }

    /**
     * Applies one FREEZERCTLACK. Unknown cmdIds, another vend's cmdId, and a second answer for a row
     * that already has one are ignored — the device answers `duplicate` to replays, and that must
     * not overwrite the real verdict.
     */
    public function recordAck(Vend $vend, array $input): void
    {
        $cmdId = is_string($input['cmdId'] ?? null) ? $input['cmdId'] : null;
        $result = is_string($input['result'] ?? null) ? strtolower($input['result']) : null;
        if (! $cmdId || ! in_array($result, FreezerControlCommand::RESULTS, true)) {
            Log::warning('FREEZERCTLACK ignored: malformed', ['vend_code' => $vend->code, 'input' => $input]);

            return;
        }

        $status = is_array($input['status'] ?? null) ? $input['status'] : null;
        $source = in_array($input['source'] ?? null, [FreezerControlCommand::SOURCE_PANEL, FreezerControlCommand::SOURCE_EVENT], true)
            ? $input['source'] : null;
        $answer = [
            'status' => $result,
            'response_msg' => is_string($input['msg'] ?? null) ? Str::limit($input['msg'], 250, '') : null,
            'response_log' => is_string($input['log'] ?? null) ? mb_strcut($input['log'], 0, self::RESPONSE_LOG_MAX_BYTES) : null,
            'log_scope' => in_array($input['logScope'] ?? null, FreezerControlCommand::LOG_SCOPES, true) ? $input['logScope'] : null,
            'responded_at' => Carbon::now(),
        ];

        DB::transaction(function () use ($vend, $cmdId, $input, $status, $source, $answer) {
            $command = FreezerControlCommand::where('cmd_id', $cmdId)->where('vend_id', $vend->id)->lockForUpdate()->first();
            if (! $command && $source && preg_match('/^'.$source.'-[A-Za-z0-9]{1,40}$/', $cmdId)) {
                // Not an answer to us: a control pressed on the kiosk's own panel, or something the
                // machine reported by itself (a boot, an ERROR log line). Filed in the same log so
                // one page is the timeline of what was done and what went wrong in between.
                FreezerControlCommand::create($answer + [
                    'vend_id' => $vend->id,
                    'cmd_id' => $cmdId,
                    'op' => is_string($input['op'] ?? null) ? Str::limit($input['op'], 60, '') : 'unknown',
                    'source' => $source,
                    'requested_by_name' => $source === FreezerControlCommand::SOURCE_PANEL ? 'Kiosk panel' : 'Machine',
                ]);
            } elseif (! $command) {
                Log::warning('FREEZERCTLACK ignored: unknown cmdId for this vend', ['vend_code' => $vend->code, 'cmd_id' => $cmdId]);
            } elseif ($command->status === FreezerControlCommand::STATUS_PENDING) {
                $command->update($answer);
            }

            if ($status !== null) {
                DB::table('vends')->where('id', $vend->id)->update([
                    'freezer_control_status_json' => json_encode($status),
                    'freezer_control_status_at' => Carbon::now(),
                ]);
            }
        });
    }

    /**
     * Stores a full-log upload from the device. The cmdId must belong to a `logs` command of this
     * vend that is still pending — that is the whole authorisation, the same way the screenshot
     * upload is keyed by its single-use token. Returns false when refused.
     */
    public function storeLogUpload(Vend $vend, string $cmdId, int $lines, string $tmpPath, int $bytes): bool
    {
        if ($bytes <= 0 || $bytes > self::LOG_UPLOAD_MAX_BYTES) {
            return false;
        }
        $command = FreezerControlCommand::where('cmd_id', $cmdId)->where('vend_id', $vend->id)
            ->where('op', 'logs')->where('status', FreezerControlCommand::STATUS_PENDING)->first();
        if (! $command) {
            return false;
        }
        // Default disk = DigitalOcean Spaces on prod (config/filesystems.php), private: a log can
        // carry order ids and the host's own chatter, so it is served only through the gated route.
        $path = 'freezer-logs/'.$vend->id.'/'.$cmdId.'.log.gz';
        Storage::put($path, file_get_contents($tmpPath), 'private');
        $command->update(['log_path' => $path, 'log_lines' => max(0, $lines)]);

        return true;
    }

    /**
     * Stores a `photo` command's still. Same authorisation as a log upload: the cmdId must be a
     * pending `photo` command of this vend. Returns false when refused.
     */
    public function storePhotoUpload(Vend $vend, string $cmdId, int $cameraId, string $tmpPath, int $bytes): bool
    {
        if ($bytes <= 0 || $bytes > self::PHOTO_UPLOAD_MAX_BYTES) {
            return false;
        }
        $command = FreezerControlCommand::where('cmd_id', $cmdId)->where('vend_id', $vend->id)
            ->where('op', 'photo')->where('status', FreezerControlCommand::STATUS_PENDING)->first();
        if (! $command) {
            return false;
        }
        $path = 'freezer-photos/'.$vend->id.'/'.$cmdId.'-cam'.max(0, $cameraId).'.jpg';
        $jpeg = file_get_contents($tmpPath);
        Storage::put($path, $jpeg, 'private');
        $command->update(['attachment_path' => $path, 'attachment_type' => FreezerControlCommand::ATTACHMENT_PHOTO]);
        // The panel draws tiles from the small copy; making it now spares the first viewer the wait.
        app(FreezerPhotoThumbnail::class)->generate($command, $jpeg);

        return true;
    }

    /** The smallest APK versionCode that understands $op. */
    public static function minApkVersionFor(string $op): int
    {
        return match (true) {
            in_array($op, self::ZIJIA_AI_OPS, true) => self::MIN_APK_VERSION_CODE_ZIJIA_AI,
            in_array($op, self::EVENT_COSTUME_OPS, true) => self::MIN_APK_VERSION_CODE_EVENT_COSTUME,
            in_array($op, self::DEMIST_MODE_OPS, true) => self::MIN_APK_VERSION_CODE_DEMIST_MODE,
            in_array($op, self::CLIP_OPS, true) => self::MIN_APK_VERSION_CODE_CLIP,
            in_array($op, self::DELTA_OPS, true) => self::MIN_APK_VERSION_CODE_DELTA,
            in_array($op, self::THERMOSTAT_MODE_OPS, true) => self::MIN_APK_VERSION_CODE_THERMOSTAT_MODES,
            in_array($op, self::BATCH2_OPS, true) => self::MIN_APK_VERSION_CODE_BATCH2,
            default => self::MIN_APK_VERSION_CODE,
        };
    }

    /**
     * The smallest APK versionCode that understands this command, arguments included: a setpoint
     * above -5 °C needs 39, a timed compressor Off 40, the rest of the op whatever
     * {@see minApkVersionFor()} says.
     */
    public static function minApkVersionForCommand(string $op, array $args): int
    {
        $min = self::minApkVersionFor($op);
        if ($op === 'compressor' && ($args['minutes'] ?? null) !== null) {
            $min = max($min, self::MIN_APK_VERSION_CODE_TIMED_OFF);
        }
        if ($op === 'setpoint' && is_int($args['celsius'] ?? null) && $args['celsius'] > self::SETPOINT_MAX_BEFORE_39) {
            $min = max($min, self::MIN_APK_VERSION_CODE_SETPOINT_ZERO);
        }

        return $min;
    }

    /** @return array<string, mixed> the arguments to send */
    private function validate(string $op, array $args): array
    {
        if (! in_array($op, self::OPS, true)) {
            throw ValidationException::withMessages(['op' => __('Unknown control \':op\'.', ['op' => $op])]);
        }

        return match ($op) {
            'status', 'lock', 'unlock', 'selfcheck', 'restart', 'reboot' => [],
            'photo' => $this->cameraId($args['cameraId'] ?? 0),
            'beep' => $this->beepSeconds($args['seconds'] ?? self::BEEP_SECONDS_DEFAULT),
            'clip' => $this->cameraId($args['cameraId'] ?? null) + $this->clipSeconds($args['seconds'] ?? self::CLIP_SECONDS_DEFAULT),
            'diag' => array_key_exists($args['probe'] ?? '', self::DIAG_PROBES)
                ? ['probe' => $args['probe']]
                : throw ValidationException::withMessages(['args.probe' => __('Choose one of the listed diagnostics.')]),
            'sdkcall' => $this->sdkCall($args['action'] ?? null, $args['params'] ?? null),
            'compressor' => $this->compressor($args),
            'fan', 'light', 'comprmode', 'fanmode', 'costume', 'zijiaai' => is_bool($args['on'] ?? null)
                ? ['on' => $args['on']]
                : throw ValidationException::withMessages(['args.on' => __('Choose on or off.')]),
            'demistmode' => in_array($args['mode'] ?? null, self::DEMIST_MODES, true)
                ? ['mode' => $args['mode']]
                : throw ValidationException::withMessages(['args.mode' => __('Choose Always run or 5 min on · 5 min off.')]),
            'setpoint' => $this->setpoint($args['celsius'] ?? null),
            'delta' => $this->delta($args['celsius'] ?? null),
            'volume' => in_array($args['step'] ?? null, ['up', 'down', 'mute'], true)
                ? ['step' => $args['step']]
                : throw ValidationException::withMessages(['args.step' => __('Choose up, down or mute.')]),
            'logs' => array_filter([
                'lines' => is_int($args['lines'] ?? null) ? max(self::LOG_LINES_MIN, min(self::LOG_LINES_MAX, $args['lines'])) : self::LOG_LINES_DEFAULT,
                'minutes' => is_int($args['minutes'] ?? null) ? max(self::LOG_MINUTES_MIN, min(self::LOG_MINUTES_MAX, $args['minutes'])) : self::LOG_MINUTES_DEFAULT,
                'grep' => is_string($args['grep'] ?? null) && trim($args['grep']) !== '' ? Str::limit(trim($args['grep']), self::LOG_GREP_MAX, '') : null,
            ], fn ($v) => $v !== null),
        };
    }

    /** On / Off, and for an Off optionally how long until the controller takes the compressor back. */
    private function compressor(array $args): array
    {
        if (! is_bool($args['on'] ?? null)) {
            throw ValidationException::withMessages(['args.on' => __('Choose on or off.')]);
        }
        $minutes = $args['minutes'] ?? null;
        if ($minutes === null) {
            return ['on' => $args['on']];
        }
        if ($args['on']) {
            throw ValidationException::withMessages(['args.minutes' => __('Only an Off takes a duration.')]);
        }
        if (! is_int($minutes) || ! in_array($minutes, self::COMPRESSOR_OFF_MINUTES, true)) {
            throw ValidationException::withMessages(['args.minutes' => __('Choose half an hour, or 1 to 12 hours.')]);
        }

        return ['on' => false, 'minutes' => $minutes];
    }

    private function beepSeconds(mixed $seconds): array
    {
        if (! is_int($seconds) || $seconds < 1 || $seconds > self::BEEP_SECONDS_MAX) {
            throw ValidationException::withMessages(['args.seconds' => __('Beep for 1 to :max seconds.', ['max' => self::BEEP_SECONDS_MAX])]);
        }

        return ['seconds' => $seconds];
    }

    private function clipSeconds(mixed $seconds): array
    {
        if (! is_int($seconds) || $seconds < self::CLIP_SECONDS_MIN || $seconds > self::CLIP_SECONDS_MAX) {
            throw ValidationException::withMessages(['args.seconds' => __('Record :min to :max seconds.', ['min' => self::CLIP_SECONDS_MIN, 'max' => self::CLIP_SECONDS_MAX])]);
        }

        return ['seconds' => $seconds];
    }

    private function cameraId(mixed $cameraId): array
    {
        if (! is_int($cameraId) || $cameraId < 0 || $cameraId > self::CAMERA_ID_MAX) {
            throw ValidationException::withMessages(['args.cameraId' => __('Camera must be 0 to :max.', ['max' => self::CAMERA_ID_MAX])]);
        }

        return ['cameraId' => $cameraId];
    }

    /**
     * A raw SDK call is a diagnostic instrument, so it is bounded here exactly as the device bounds
     * it: a bare action name and a small JSON object. Nothing else reaches BoxSDK.call.
     */
    private function sdkCall(mixed $action, mixed $params): array
    {
        if (! is_string($action) || ! preg_match(self::SDK_ACTION_PATTERN, $action)) {
            throw ValidationException::withMessages(['args.action' => __('Action must be a bare name: 3 to 40 letters, digits or underscores.')]);
        }
        $params = is_string($params) ? trim($params) : '';
        if ($params === '') {
            $params = '{}';
        }
        if (strlen($params) > self::SDK_PARAMS_MAX) {
            throw ValidationException::withMessages(['args.params' => __('Params must be at most :max characters.', ['max' => self::SDK_PARAMS_MAX])]);
        }
        $decoded = json_decode($params, true);
        if (! is_array($decoded) || array_is_list($decoded) && $decoded !== []) {
            throw ValidationException::withMessages(['args.params' => __('Params must be a JSON object, e.g. {"key":"fanMode","value":1}.')]);
        }

        return ['action' => $action, 'params' => $params];
    }

    private function setpoint(mixed $celsius): array
    {
        if (! is_int($celsius) || $celsius < self::SETPOINT_MIN || $celsius > self::SETPOINT_MAX) {
            throw ValidationException::withMessages([
                'args.celsius' => __('Setpoint must be a whole number from :min to :max °C.', ['min' => self::SETPOINT_MIN, 'max' => self::SETPOINT_MAX]),
            ]);
        }

        return ['celsius' => $celsius];
    }

    /** The differential C0: the compressor restarts at setpoint + delta. */
    private function delta(mixed $celsius): array
    {
        if (! is_int($celsius) || $celsius < self::DELTA_MIN || $celsius > self::DELTA_MAX) {
            throw ValidationException::withMessages([
                'args.celsius' => __('Delta must be a whole number from :min to :max °C.', ['min' => self::DELTA_MIN, 'max' => self::DELTA_MAX]),
            ]);
        }

        return ['celsius' => $celsius];
    }
}
