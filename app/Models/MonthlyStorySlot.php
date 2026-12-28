<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MonthlyStorySlot extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_EDITED = 'edited';
    public const STATUS_READY = 'ready'; // Legacy alias mapped to Edited in UI/audits
    public const STATUS_PUBLISHED = 'published';

    public const STATUSES = [
        self::STATUS_PENDING => 'Pending',
        self::STATUS_EDITED => 'Edited',
        self::STATUS_PUBLISHED => 'Published',
        self::STATUS_READY => 'Edited',
    ];

    public const SLOT_TYPES = [
        1 => 'Hook',
        2 => 'Transformation',
        3 => 'Review',
        4 => 'Offer CTA',
        5 => 'Engagement',
    ];

    public static function normalizedStatus(?string $status): string
    {
        $clean = strtolower(trim((string) $status));
        if ($clean === self::STATUS_READY || $clean === self::STATUS_EDITED) {
            return self::STATUS_EDITED;
        }
        if ($clean === self::STATUS_PUBLISHED) {
            return self::STATUS_PUBLISHED;
        }

        return self::STATUS_PENDING;
    }

    public static function typeLabelForSlot(int $slotNumber): string
    {
        return self::SLOT_TYPES[$slotNumber] ?? ('Story ' . $slotNumber);
    }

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
