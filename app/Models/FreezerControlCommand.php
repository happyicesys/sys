<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * One remote cabinet control sent to a smart freezer and its answer.
 *
 * @see \App\Services\Freezer\FreezerControlService
 */
class FreezerControlCommand extends Model
{
    public const STATUS_PENDING = 'pending';

    /** Shown, never stored: a pending row whose frame expired with no answer. */
    public const STATUS_TIMEOUT = 'timeout';

    /** Results the device may send back in FREEZERCTLACK.result. */
    public const RESULTS = ['ok', 'refused', 'indeterminate', 'unsupported', 'busy', 'invalid', 'expired', 'duplicate', 'error'];

    public const SOURCE_MARK1 = 'mark1';

    public const SOURCE_PANEL = 'panel';

    /** Reported by the machine on its own: a boot, an ERROR log line, mains or a camera event. */
    public const SOURCE_EVENT = 'event';

    /** Sent by mark1's setpoint schedule (`freezer:run-setpoint-schedules`), not by a person. */
    public const SOURCE_SCHEDULE = 'schedule';

    /** Sent from an ops-job item's Open Door (Restock) button by the driver or an ops user. */
    public const SOURCE_OPS_JOB = 'ops_job';

    /** `log_scope` values: where the ack's log field came from. `output` = the op's own text, not a logcat excerpt. */
    public const LOG_SCOPES = ['app', 'system', 'hostfile', 'output'];

    public const ATTACHMENT_PHOTO = 'photo';

    protected $fillable = [
        'vend_id', 'cmd_id', 'op', 'args', 'status', 'response_msg', 'response_log', 'log_scope', 'log_path', 'log_lines',
        'attachment_path', 'attachment_type', 'attachment_thumb_path',
        'source', 'requested_by', 'requested_by_name', 'ip', 'expires_at', 'responded_at',
    ];

    protected $casts = [
        'args' => 'array',
        'expires_at' => 'datetime',
        'responded_at' => 'datetime',
    ];

    public function vend(): BelongsTo
    {
        return $this->belongsTo(Vend::class);
    }

    /**
     * The status to show: a pending row past its expiry plus a grace period reads as timeout.
     * Computed rather than written, so no scheduler is needed and a late ack still lands.
     */
    public function displayStatus(?Carbon $now = null): string
    {
        $now ??= Carbon::now();
        if ($this->status === self::STATUS_PENDING && $this->expires_at && $now->greaterThan($this->expires_at->copy()->addSeconds(30))) {
            return self::STATUS_TIMEOUT;
        }

        return $this->status;
    }

    /**
     * A self-check's failed parts in English, e.g. ["second camera offline"]. The app answers `refused`
     * when any part fails (the command ran; the machine found a fault), with one line per part in the
     * output: "FAIL — <English>  (<host's Chinese>)". The USB detail and the Chinese original stay in
     * the output; this is only the name for the page's badge and toast.
     *
     * @return list<string>
     */
    public function failedChecks(): array
    {
        if ($this->op !== 'selfcheck' || ! $this->response_log) {
            return [];
        }
        $failed = [];
        // Not \R: without /u it also splits at byte 0x85, which sits inside 辅 (e8 be 85).
        foreach (preg_split('/\r\n|\n|\r/', $this->response_log) as $line) {
            if (! preg_match('/^FAIL\s+—\s+(.+)$/u', trim($line), $m)) {
                continue;
            }
            $name = preg_replace('/\s{2}\(.*$/u', '', $m[1]);       // drop "  (original Chinese)"
            $name = preg_replace('/\s+USB\b.*$/u', '', $name);      // drop "USB BKS3 序号 1(容错)"
            $name = trim($name);
            if ($name !== '') {
                $failed[] = Str::limit($name, 80, '');
            }
        }

        return array_slice($failed, 0, 10);
    }

    /** "5 checks, 1 failed" → [checks, failed]; null when the message does not say. */
    public function checkCounts(): ?array
    {
        return $this->op === 'selfcheck' && preg_match('/(\d+) checks, (?:(\d+) failed|all passed)/', (string) $this->response_msg, $m)
            ? ['checks' => (int) $m[1], 'failed' => isset($m[2]) && $m[2] !== '' ? (int) $m[2] : 0]
            : null;
    }
}
