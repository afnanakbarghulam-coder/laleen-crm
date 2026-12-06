<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerOutreachLog extends Model
{
    public const PIPELINES = [
        'beauty_planner' => 'Beauty planner',
        'silent_client' => 'Silent client',
        'legacy_7k' => 'Legacy database',
        'package_renewal' => 'Package renewal',
        'win_back' => 'Win-back',
        'manual_360' => 'Client profile',
    ];

    public const CHANNELS = [
        'whatsapp' => 'WhatsApp',
        'call' => 'Call',
        'sms' => 'SMS',
    ];

    public const OUTCOMES = [
        'sent' => 'Sent',
        'replied' => 'Replied',
        'booked' => 'Booked',
        'no_answer' => 'No answer',
        'snoozed' => 'Snoozed',
        'dnd' => 'Do not disturb',
    ];

    public const COOLDOWN_OUTCOMES = [
        'sent',
        'no_answer',
    ];

    public const SNOOZE_DAY_OPTIONS = [7, 14, 30];

    protected $fillable = [
        'customer_id',
        'agent_id',
        'pipeline',
        'channel',
        'outcome',
        'snooze_until',
        'notes',
    ];

    protected $casts = [
        'snooze_until' => 'datetime',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'agent_id');
    }

    public function pipelineLabel(): string
    {
        return self::PIPELINES[$this->pipeline] ?? ucfirst(str_replace('_', ' ', (string) $this->pipeline));
    }

    public function channelLabel(): string
    {
        return self::CHANNELS[$this->channel] ?? ucfirst((string) $this->channel);
    }

    public function outcomeLabel(): string
    {
        return self::OUTCOMES[$this->outcome] ?? ucfirst(str_replace('_', ' ', (string) $this->outcome));
    }
}
