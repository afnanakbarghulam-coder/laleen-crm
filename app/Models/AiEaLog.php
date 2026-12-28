<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AiEaLog extends Model
{
    public const DIRECTION_IN = 'in';
    public const DIRECTION_OUT = 'out';

    public const CHANNEL_DM = 'dm';
    public const CHANNEL_TOPIC = 'topic';
    public const CHANNEL_CRON = 'cron';

    protected $table = 'ai_ea_logs';

    protected $fillable = [
        'direction',
        'channel',
        'model_used',
        'prompt_summary',
        'response_summary',
        'tokens_in',
        'tokens_out',
    ];

    protected $casts = [
        'tokens_in' => 'integer',
        'tokens_out' => 'integer',
    ];
}
