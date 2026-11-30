<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

class SocialMediaInboundQuery extends Model
{
    protected $table = 'social_media_inbound_queries';

    protected $fillable = [
        'log_date',
        'month_key',
        'specialist_id',
        'platform',
        'whatsapp_link_clicks',
        'dm_handoffs',
        'notes',
        'logged_by',
    ];

    protected $casts = [
        'log_date' => 'date:Y-m-d',
        'whatsapp_link_clicks' => 'integer',
        'dm_handoffs' => 'integer',
    ];

    protected $appends = [
        'total_qualified',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $model): void {
            if ($model->log_date && empty($model->month_key)) {
                $model->month_key = Carbon::parse($model->log_date)->format('Y-m');
            }
        });
    }

    public function getTotalQualifiedAttribute(): int
    {
        return (int) $this->whatsapp_link_clicks + (int) $this->dm_handoffs;
    }

    public function specialist(): BelongsTo
    {
        return $this->belongsTo(User::class, 'specialist_id');
    }

    public function logger(): BelongsTo
    {
        return $this->belongsTo(User::class, 'logged_by');
    }
}
