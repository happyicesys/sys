<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One AI recognition of one freezer door session (Zijia's algorithm service).
 *
 * Lifecycle: `pending` (waiting — `status_reason` says for what) → `submitting` (claimed, so a
 * metered call is never made twice) → `submitted` (their `request_id`) → `completed` with a
 * `verdict`, or `failed` with the reason. Written only by FreezerRecognitionService.
 *
 * `skipped`: a door try whose door never opened (freezer app 54+ retries a lock that will not open, each try a
 * host order of its own). Its video is kept but never sent to the AI and never judged against the sale, so its
 * "nothing taken" can never release or charge the sale's card hold (Brian, 2026-11-08).
 *
 * `status` is always Zijia's CALL. `verdict` / `verdict_lines` are the DECIDING answer: Zijia's, or our own AI's on a
 * machine whose Zijia AI switch is off (`judged_by` says which; OwnAiJudge writes ours, Zijia's then goes to
 * `zijia_verdict`). Readers that compare against ZIJIA read zijiaVerdict() / zijiaVerdictLines().
 */
class SmartFreezerRecognition extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_SUBMITTING = 'submitting';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SKIPPED = 'skipped';

    protected $fillable = [
        'vend_id', 'trade_id', 'session_ref', 'device_id', 'vend_transaction_id',
        'status', 'status_reason', 'request_id', 'request_payload', 'response',
        'order_status', 'items', 'error_message', 'callback_payload', 'callback_verified',
        'verdict', 'verdict_lines', 'submitted_at', 'completed_at',
        'judged_by', 'own_ai_recognition_id', 'judge_note', 'judged_at', 'zijia_verdict', 'zijia_verdict_lines',
    ];

    /** Our own AI on the office Macs decides this row (route A, the machine's Zijia AI switch off). */
    public const JUDGED_BY_OWN_AI = 'own_ai';

    /** It was ours to decide, but no Mac answered in time: Zijia's answer decides. */
    public const JUDGED_BY_ZIJIA_FALLBACK = 'zijia_fallback';

    protected $casts = [
        'request_payload' => 'array',
        'response' => 'array',
        'items' => 'array',
        'callback_payload' => 'array',
        'callback_verified' => 'boolean',
        'verdict_lines' => 'array',
        'zijia_verdict_lines' => 'array',
        'judged_at' => 'datetime',
        'submitted_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    /** True while our own AI, not Zijia's, holds `verdict` / `verdict_lines` for this row. */
    public function judgedByOwnAi(): bool
    {
        return $this->judged_by === self::JUDGED_BY_OWN_AI;
    }

    /** Zijia's own verdict, wherever it is kept: `zijia_verdict` on a row ours decides, else the row's verdict. */
    public function zijiaVerdict(): ?string
    {
        return $this->judgedByOwnAi() ? $this->zijia_verdict : $this->verdict;
    }

    /** @return list<array<string, mixed>> Zijia's own lines (see zijiaVerdict()). */
    public function zijiaVerdictLines(): array
    {
        return (array) ($this->judgedByOwnAi() ? $this->zijia_verdict_lines : $this->verdict_lines);
    }

    public function vend(): BelongsTo
    {
        return $this->belongsTo(Vend::class)->withoutGlobalScopes();
    }

    /** The video pushes of this door session — one, or one per camera. */
    public function videos(): HasMany
    {
        return $this->hasMany(SmartFreezerVideo::class)->orderBy('id');
    }

    public function vendTransaction(): BelongsTo
    {
        return $this->belongsTo(VendTransaction::class)->withoutGlobalScopes();
    }

    /** Claude's own count of this door session, shadow only (ClaudeShadowRecognitionService). */
    public function claude(): HasOne
    {
        return $this->hasOne(SmartFreezerClaudeRecognition::class);
    }
}
