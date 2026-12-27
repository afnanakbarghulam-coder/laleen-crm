<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MonthlyStorySlot extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_READY = 'ready';
    public const STATUS_PUBLISHED = 'published';

    public const STATUSES = [
        self::STATUS_PENDING => 'Pending',
        self::STATUS_READY => 'Ready',
        self::STATUS_PUBLISHED => 'Published',
    ];

    protected $table = 'monthly_story_slots';

    protected $fillable = [
        'monthly_story_day_id',
        'brand',
        'scheduled_date',
        'slot_number',
        'scheduled_time',
        'template_code',
        'footage_notes',
        'on_screen_copy',
        'review_or_proof',
        'sticker_or_cta',
        'dm_keyword',
        'phase',
        'status',
        'published_at',
        'updated_by',
    ];

    protected $casts = [
        'monthly_story_day_id' => 'integer',
        'slot_number' => 'integer',
        'published_at' => 'datetime',
        'updated_by' => 'integer',
    ];

    public function storyDay(): BelongsTo
    {
        return $this->belongsTo(MonthlyStoryDay::class, 'monthly_story_day_id');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function dateString(): string
    {
        return substr(trim((string) $this->scheduled_date), 0, 10);
    }
}
