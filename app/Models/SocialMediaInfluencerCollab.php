<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

class SocialMediaInfluencerCollab extends Model
{
    public const BRANCHES = [
        'old_airport' => 'Old Airport',
        'wakrah' => 'Al Wakrah',
    ];

    public const PLATFORMS = [
        'instagram' => 'Instagram',
        'tiktok' => 'TikTok',
        'facebook' => 'Facebook',
        'youtube' => 'YouTube',
        'multiple' => 'Multiple',
    ];

    public const APPROVAL_PENDING = 'pending_approval';
    public const APPROVAL_APPROVED = 'approved';
    public const APPROVAL_CHANGES = 'changes_requested';
    public const APPROVAL_DECLINED = 'declined';

    public const APPROVAL_STATUSES = [
        self::APPROVAL_PENDING => 'Pending Approval',
        self::APPROVAL_APPROVED => 'Approved',
        self::APPROVAL_CHANGES => 'Changes Requested',
        self::APPROVAL_DECLINED => 'Declined',
    ];

    public const VIDEO_TYPES = [
        'Vlog',
        'Review / Testimonial',
        'Transitional (Before & After)',
        'Educational',
        'ASMR',
        'Other',
    ];

    public const FILMING_OPTIONS = [
        'The Influencer (Self-shot)',
        'Dedicated Cameraperson',
        'Our Content Creator / In-house',
    ];

    public const EQUIPMENT_OPTIONS = [
        'High-Quality Smartphone',
        'Professional Camera (DSLR/Mirrorless)',
    ];

    public const EXPECTED_RESULTS_OPTIONS = [
        'Brand Awareness (Reach)',
        'Engagement',
        'Direct Bookings',
    ];

    public const RAW_FOOTAGE_OPTIONS = [
        'Yes',
        'No',
        'TBD',
    ];

    public const BRAND_AESTHETIC_FIT_OPTIONS = [
        'strong_fit' => 'Strong Brand Fit',
        'moderate_fit' => 'Moderate Fit',
        'not_a_fit' => 'Not a Fit',
    ];

    public const HAIR_LENGTH_OPTIONS = [
        'na' => 'N/A (Non-Hair Service)',
        'short' => 'Short',
        'medium' => 'Medium (Shoulder-Length)',
        'long' => 'Long',
        'extra_long' => 'Extra Long',
    ];

    public const SPOKEN_LANGUAGE_OPTIONS = [
        'english' => 'Fluent English',
        'urdu' => 'Fluent Urdu',
        'english_urdu' => 'Fluent English & Urdu',
        'arabic' => 'Arabic',
        'visual_only' => 'Visual Only (No Speaking)',
    ];

    public const BRANCH_MONTHLY_TARGET = 2;
    public const TOTAL_MONTHLY_TARGET = 4;

    protected $table = 'social_media_influencer_collabs';

    protected $fillable = [
        'month_key',
        'specialist_id',
        'coordinator_name',
        'request_date',
        'approval_status',
        'approval_notes',
        'branch',
        'influencer_name',
        'handle',
        'platform',
        'follower_engagement',
        'brand_aesthetic_fit',
        'hair_length',
        'spoken_language',
        'shoot_dress_code',
        'dress_code_confirmed',
        'visit_date',
        'arrival_time',
        'estimated_duration',
        'service_1_id',
        'service_1',
        'service_2_id',
        'service_2',
        'service_3_id',
        'service_3',
        'estimated_services_value_qar',
        'primary_focus',
        'video_type',
        'video_type_detail',
        'reels_tiktoks_qty',
        'stories_qty',
        'static_posts_qty',
        'filming_by',
        'equipment_expectations',
        'lighting_needs',
        'expected_live_date',
        'required_tags_mentions',
        'expected_results_kpi',
        'receive_raw_footage',
        'tracked_link_or_code',
        'live_post_url',
        'drive_folder_url',
        'audience_approved_by_management',
        'posted_within_72h_with_link',
        'clean_video_saved_to_drive',
        'notes',
        'approved_by',
        'approved_at',
        'created_by',
    ];

    protected $casts = [
        'request_date' => 'date:Y-m-d',
        'visit_date' => 'date:Y-m-d',
        'expected_live_date' => 'date:Y-m-d',
        'approved_at' => 'datetime',
        'service_1_id' => 'integer',
        'service_2_id' => 'integer',
        'service_3_id' => 'integer',
        'estimated_services_value_qar' => 'decimal:2',
        'dress_code_confirmed' => 'boolean',
        'audience_approved_by_management' => 'boolean',
        'posted_within_72h_with_link' => 'boolean',
        'clean_video_saved_to_drive' => 'boolean',
    ];

    protected $appends = [
        'is_qualified',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $model): void {
            // Keep `approval_status` and `audience_approved_by_management` 100% synchronized
            if (empty($model->approval_status)) {
                $model->approval_status = $model->audience_approved_by_management
                    ? self::APPROVAL_APPROVED
                    : self::APPROVAL_PENDING;
            } elseif ($model->isDirty('audience_approved_by_management') && !$model->isDirty('approval_status')) {
                if ($model->audience_approved_by_management) {
                    $model->approval_status = self::APPROVAL_APPROVED;
                    $model->approved_at = $model->approved_at ?? now('Asia/Qatar');
                } elseif ($model->approval_status === self::APPROVAL_APPROVED) {
                    $model->approval_status = self::APPROVAL_PENDING;
                    $model->approved_at = null;
                }
            } elseif ($model->isDirty('approval_status') && !$model->isDirty('audience_approved_by_management')) {
                $model->audience_approved_by_management = ($model->approval_status === self::APPROVAL_APPROVED);
            }

            if (empty($model->month_key)) {
                $refDate = $model->visit_date ?? $model->request_date ?? now('Asia/Qatar');
                $model->month_key = Carbon::parse($refDate)->format('Y-m');
            }
        });
    }

    /**
     * Strictly qualified ONLY when management approved AND ALL 3 qualification conditions are true:
     * 1. Brief & Audience approved by management (`approval_status === 'approved'` & `audience_approved_by_management`)
     * 2. Posted within 72h with tracked link/code
     * 3. Clean video saved to Drive
     */
    public function getIsQualifiedAttribute(): bool
    {
        return $this->approval_status === self::APPROVAL_APPROVED
            && (bool) $this->audience_approved_by_management
            && (bool) $this->posted_within_72h_with_link
            && (bool) $this->clean_video_saved_to_drive;
    }

    public function completedStepsCount(): int
    {
        return (($this->approval_status === self::APPROVAL_APPROVED && $this->audience_approved_by_management) ? 1 : 0)
            + ($this->posted_within_72h_with_link ? 1 : 0)
            + ($this->clean_video_saved_to_drive ? 1 : 0);
    }

    public function isLockedForNonAdminDelete(): bool
    {
        return $this->approval_status === self::APPROVAL_APPROVED
            || (bool) $this->audience_approved_by_management
            || $this->is_qualified;
    }

    public function canBeEditedBySpecialist(): bool
    {
        return in_array($this->approval_status, [self::APPROVAL_PENDING, self::APPROVAL_CHANGES], true);
    }

    public function isPastPostingDeadline(?Carbon $now = null): bool
    {
        if ($this->posted_within_72h_with_link) {
            return false;
        }

        $ref = ($now ?? now('Asia/Qatar'))->copy()->timezone('Asia/Qatar');

        if ($this->expected_live_date) {
            $expectedEnd = Carbon::parse($this->expected_live_date->toDateString(), 'Asia/Qatar')->endOfDay();
            if ($ref->gt($expectedEnd)) {
                return true;
            }
        }

        if ($this->visit_date) {
            $visitPlus72h = Carbon::parse($this->visit_date->toDateString(), 'Asia/Qatar')->endOfDay()->addHours(72);
            if ($ref->gt($visitPlus72h)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public function servicesList(): array
    {
        return array_values(array_filter([
            filled($this->service_1) ? trim((string) $this->service_1) : null,
            filled($this->service_2) ? trim((string) $this->service_2) : null,
            filled($this->service_3) ? trim((string) $this->service_3) : null,
        ]));
    }

    public function servicesSummary(): string
    {
        return implode(', ', $this->servicesList());
    }

    public function branchLabel(): string
    {
        return self::BRANCHES[$this->branch] ?? ucfirst(str_replace('_', ' ', (string) $this->branch));
    }

    public function platformLabel(): string
    {
        return self::PLATFORMS[strtolower((string) $this->platform)] ?? ucfirst((string) $this->platform);
    }

    public function approvalStatusLabel(): string
    {
        return self::APPROVAL_STATUSES[$this->approval_status] ?? 'Pending Approval';
    }

    public function brandAestheticFitLabel(): ?string
    {
        if (empty($this->brand_aesthetic_fit)) {
            return null;
        }

        return self::BRAND_AESTHETIC_FIT_OPTIONS[$this->brand_aesthetic_fit] ?? $this->brand_aesthetic_fit;
    }

    public function brandAestheticFitTone(): string
    {
        return match ($this->brand_aesthetic_fit) {
            'strong_fit' => 'is-emerald',
            'not_a_fit' => 'is-rose',
            default => 'is-amber',
        };
    }

    public function hairLengthLabel(): ?string
    {
        if (empty($this->hair_length)) {
            return null;
        }

        return self::HAIR_LENGTH_OPTIONS[$this->hair_length] ?? $this->hair_length;
    }

    public function spokenLanguageLabel(): ?string
    {
        if (empty($this->spoken_language)) {
            return null;
        }

        return self::SPOKEN_LANGUAGE_OPTIONS[$this->spoken_language] ?? $this->spoken_language;
    }

    public function hasScreeningDetails(): bool
    {
        return filled($this->brand_aesthetic_fit)
            || filled($this->hair_length)
            || filled($this->spoken_language)
            || filled($this->shoot_dress_code)
            || (bool) $this->dress_code_confirmed;
    }

    public function branchBriefText(): string
    {
        $lines = [
            "Laleen Beauty Salon — Influencer Visit Brief ({$this->branchLabel()})",
            "Influencer: {$this->influencer_name}" . ($this->handle ? " ({$this->handle})" : ''),
            'Visit Date: ' . ($this->visit_date ? $this->visit_date->format('D, d M Y') : 'TBD')
                . ($this->arrival_time ? " · Arrival: {$this->arrival_time}" : ''),
        ];

        if ($this->estimated_duration) {
            $lines[] = "Duration: {$this->estimated_duration}";
        }

        $services = $this->servicesList();
        if ($services !== []) {
            $lines[] = 'Services: ' . implode(' · ', $services)
                . ($this->estimated_services_value_qar !== null ? (' (' . number_format((float) $this->estimated_services_value_qar, 0) . ' QAR)') : '');
        }

        if ($this->hairLengthLabel()) {
            $lines[] = 'Hair Length: ' . $this->hairLengthLabel();
        }
        if (filled($this->shoot_dress_code)) {
            $lines[] = 'Dress Code: ' . $this->shoot_dress_code
                . ($this->dress_code_confirmed ? ' (Confirmed)' : '');
        }
        if ($this->filming_by) {
            $lines[] = "Filming By: {$this->filming_by}";
        }
        if ($this->equipment_expectations) {
            $lines[] = "Equipment: {$this->equipment_expectations}";
        }
        if ($this->lighting_needs) {
            $lines[] = "Lighting / Setup Needs: {$this->lighting_needs}";
        }
        if ($this->notes) {
            $lines[] = "Notes: {$this->notes}";
        }

        return implode("\n", $lines);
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

    public function service1(): BelongsTo
    {
        return $this->belongsTo(Service::class, 'service_1_id');
    }

    public function service2(): BelongsTo
    {
        return $this->belongsTo(Service::class, 'service_2_id');
    }

    public function service3(): BelongsTo
    {
        return $this->belongsTo(Service::class, 'service_3_id');
    }
}
