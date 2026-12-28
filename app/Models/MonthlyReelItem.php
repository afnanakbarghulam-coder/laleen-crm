<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MonthlyReelItem extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_EDITED = 'edited';
    public const STATUS_PUBLISHED = 'published';

    public const STATUSES = [
        self::STATUS_PENDING => 'Pending',
        self::STATUS_EDITED => 'Edited',
        self::STATUS_PUBLISHED => 'Published',
    ];

    protected $table = 'monthly_reel_items';

    protected $fillable = [
        'brand',
        'day_number',
        'scheduled_date',
        'pillar',
        'service_or_topic',
        'hook_visual',
        'hook_text',
        'asset_filename',
        'branch_scope',
        'caption',
        'hashtags',
        'dm_cta',
        'cover_image_notes',
        'cover_lockup_category',
        'cover_lockup_title',
        'cover_ready',
        'live_url',
        'status',
        'published_at',
        'import_id',
        'updated_by',
    ];

    protected $casts = [
        'day_number' => 'integer',
        'cover_ready' => 'boolean',
        'published_at' => 'datetime',
        'import_id' => 'integer',
        'updated_by' => 'integer',
    ];

    public function importRecord(): BelongsTo
    {
        return $this->belongsTo(ContentPlanImport::class, 'import_id');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function dateString(): string
    {
        return substr(trim((string) $this->scheduled_date), 0, 10);
    }

    public function fullCaptionWithHashtags(): string
    {
        $parts = array_filter([
            trim((string) ($this->caption ?? '')),
            trim((string) ($this->hashtags ?? '')),
        ], fn (string $v) => $v !== '');

        return implode("\n\n", $parts);
    }
}
