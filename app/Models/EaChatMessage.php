<?php

namespace App\Models;

use App\Services\OpsAuditService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EaChatMessage extends Model
{
    public const ROLE_USER = 'user';
    public const ROLE_ASSISTANT = 'assistant';

    protected $table = 'ea_chat_messages';

    protected $fillable = [
        'thread_id',
        'role',
        'content',
        'mode',
        'attachments',
        'metadata',
    ];

    protected $casts = [
        'thread_id' => 'integer',
        'attachments' => 'array',
        'metadata' => 'array',
    ];

    public function thread(): BelongsTo
    {
        return $this->belongsTo(EaChatThread::class, 'thread_id');
    }

    /**
     * Clean API payload for Assistant Chat hydration.
     *
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        $ts = ($this->created_at ?? now())->copy()->timezone(OpsAuditService::TIMEZONE);
        $meta = is_array($this->metadata) ? $this->metadata : [];
        $attachments = is_array($this->attachments) ? array_values($this->attachments) : [];

        return [
            'id' => (int) $this->id,
            'thread_id' => (int) $this->thread_id,
            'role' => $this->role === self::ROLE_USER ? self::ROLE_USER : self::ROLE_ASSISTANT,
            'content' => (string) $this->content,
            'mode' => (string) ($this->mode ?: 'fast'),
            'attachments' => $attachments,
            'metadata' => $meta,
            'whatsapp_action' => is_array($meta['whatsapp_action'] ?? null) ? $meta['whatsapp_action'] : null,
            'created_at' => $this->created_at?->toIso8601String(),
            'hhmm' => $ts->format('H:i'),
            'time_label' => $ts->format('g:i A'),
        ];
    }
}
