<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SocialMediaInfluencerCollab extends Model
{
    public const BRANCHES = [
        'old_airport' => 'Old Airport',
        'wakrah' => 'Al Wakrah',
    ];

    public const BRANCH_MONTHLY_TARGET = 2;
    public const TOTAL_MONTHLY_TARGET = 4;

    protected $table = 'social_media_influencer_collabs';

    protected $fillable = [
        'month_key',
        'specialist_id',
        'branch',
        'influencer_name',
        'handle',
        'platform',
        'visit_date',
        'tracked_link_or_code',
        'audience_approved_by_management',
        'posted_within_72h_with_link',
        'clean_video_saved_to_drive',
        'notes',
        'approved_by',
        'created_by',
    ];

    protected $casts = [
        'visit_date' => 'date:Y-m-d',
        'audience_approved_by_management' => 'boolean',
        'posted_within_72h_with_link' => 'boolean',
        'clean_video_saved_to_drive' => 'boolean',
    ];

    protected $appends = [
        'is_qualified',
    ];

    /**
     * Strictly qualified ONLY when ALL 3 qualification conditions are true:
     * 1. Audience approved by management (Admin/Ops Manager)
     * 2. Posted within 72h with tracked link/code
     * 3. Clean video saved to Drive
     */
    public function getIsQualifiedAttribute(): bool
    {
        return (bool) $this->audience_approved_by_management
            && (bool) $this->posted_within_72h_with_link
            && (bool) $this->clean_video_saved_to_drive;
    }

    public function branchLabel(): string
    {
        return self::BRANCHES[$this->branch] ?? ucfirst(str_replace('_', ' ', (string) $this->branch));
    }

    public function specialist(): BelongsTo
    {
        return $this->belongsTo(User::class, 'specialist_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
