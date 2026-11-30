<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

class SocialMediaContentLog extends Model
{
    public const CONTENT_TYPES = [
        'offer_graphic' => 'Offer Graphic (≤48h)',
        'reel' => 'Reel / Video',
        'story' => 'Daily Stories',
    ];

    public const BRANCHES = [
        'all' => 'All Branches',
        'old_airport' => 'Old Airport',
        'wakrah' => 'Al Wakrah',
    ];

    protected $table = 'social_media_content_logs';

    protected $fillable = [
        'month_key',
        'week_start',
        'specialist_id',
        'platform',
        'content_type',
        'title',
        'branch',
        'offer_label',
        'planned_count',
        'posted_on_time_count',
        'offer_stories_compliant_days',
        'offer_graphics_requested',
        'offer_graphics_on_time_error_free',
        'delivered_within_48h',
        'zero_error_accuracy',
        'uploaded_to_crm',
        'notes',
        'logged_by',
    ];

    protected $casts = [
        'week_start' => 'date:Y-m-d',
        'planned_count' => 'integer',
        'posted_on_time_count' => 'integer',
        'offer_stories_compliant_days' => 'integer',
        'offer_graphics_requested' => 'integer',
        'offer_graphics_on_time_error_free' => 'integer',
        'delivered_within_48h' => 'boolean',
        'zero_error_accuracy' => 'boolean',
        'uploaded_to_crm' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $model): void {
            if ($model->week_start && empty($model->month_key)) {
                $model->month_key = Carbon::parse($model->week_start)->format('Y-m');
            }
        });
    }

    public function branchLabel(): string
    {
        return self::BRANCHES[$this->branch ?: 'all'] ?? 'All Branches';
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
