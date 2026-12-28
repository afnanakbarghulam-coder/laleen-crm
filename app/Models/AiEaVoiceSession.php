<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiEaVoiceSession extends Model
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';
    public const STATUS_CANCELLED = 'cancelled';

    protected $table = 'ai_ea_voice_sessions';

    protected $fillable = [
        'user_id',
        'interaction_id',
        'model',
        'voice_name',
        'status',
        'transcript_json',
        'tool_calls_json',
        'summary',
        'action_items_json',
        'duration_seconds',
        'sent_to_owner_at',
        'started_at',
        'ended_at',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'transcript_json' => 'array',
        'tool_calls_json' => 'array',
        'action_items_json' => 'array',
        'duration_seconds' => 'integer',
        'sent_to_owner_at' => 'datetime',
        'started_at' => 'datetime',
        'ended_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function formattedDuration(): string
    {
        $secs = max(0, (int) $this->duration_seconds);
        $mins = intdiv($secs, 60);
        $rem = $secs % 60;

        return sprintf('%d:%02d', $mins, $rem);
    }
}
