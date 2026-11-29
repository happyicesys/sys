<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Our own freezer AI's count of one door session, as one office Mac (`worker`) answered it over MQTT (Brian,
 * 2026-11-19). Written only by App\Services\SmartFreezer\OwnAi\OwnAiLink. `items` = product id => units out of the
 * cabinet, like Claude's and PersonCount. Shadow, except on a machine whose Zijia AI switch is off, where OwnAiJudge copies the
 * first SIGNED answer onto the recognition as its deciding verdict (route A, 2026-11-19).
 */
class SmartFreezerOwnAiRecognition extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'items' => 'array',
        'answer' => 'array',
        'auto_accept' => 'boolean',
        'signature_ok' => 'boolean',
        'job_sent_at' => 'datetime',
        'received_at' => 'datetime',
    ];

    public function recognition(): BelongsTo
    {
        return $this->belongsTo(SmartFreezerRecognition::class, 'smart_freezer_recognition_id');
    }
}
