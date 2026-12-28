<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiEaMeeting extends Model
{
    public const STATUS_SCHEDULED = 'scheduled';
    public const STATUS_JOINING = 'joining';
    public const STATUS_IN_CALL = 'in_call';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_DONE = 'done';
    public const STATUS_FAILED = 'failed';

    public const STATUS_LABELS = [
        self::STATUS_SCHEDULED => 'Scheduled',
        self::STATUS_JOINING => 'Joining',
        self::STATUS_IN_CALL => 'In Call',
        self::STATUS_PROCESSING => 'Summarizing',
        self::STATUS_DONE => 'Completed',
        self::STATUS_FAILED => 'Failed',
    ];

    protected $table = 'ai_ea_meetings';

    protected $fillable = [
        'created_by',
        'meet_url',
        'title',
        'status',
        'provider',
        'recall_bot_id',
        'transcript_id',
        'recall_region',
        'target_topic_key',
        'auto_create_ops_tasks',
        'voice_enabled',
        'transcript_json',
        'summary',
        'action_items_json',
        'error_message',
        'summary_sent_to_owner_at',
        'started_at',
        'ended_at',
    ];

    protected $casts = [
        'created_by' => 'integer',
        'auto_create_ops_tasks' => 'boolean',
        'voice_enabled' => 'boolean',
        'transcript_json' => 'array',
        'action_items_json' => 'array',
        'summary_sent_to_owner_at' => 'datetime',
        'started_at' => 'datetime',
        'ended_at' => 'datetime',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? ucfirst((string) $this->status);
    }

    public function botId(): ?string
    {
        return filled($this->recall_bot_id) ? (string) $this->recall_bot_id : null;
    }
}
