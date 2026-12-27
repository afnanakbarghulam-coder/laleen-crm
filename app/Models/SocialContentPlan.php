<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

class SocialContentPlan extends Model
{
    public const DAYS_OF_WEEK = [
        'Monday',
        'Tuesday',
        'Wednesday',
        'Thursday',
        'Friday',
        'Saturday',
        'Sunday',
    ];

    /** Canonical UI branch choices */
    public const BRANCH_OPTIONS = [
        'All Branches',
        'Old Airport',
        'Al Wakrah',
    ];

    /** Allowed branch values (includes legacy 'Wakrah' alias for backward compatibility) */
    public const BRANCHES = [
        'All Branches',
        'Old Airport',
        'Al Wakrah',
        'Wakrah',
    ];

    public const FORMAT_STORIES_ONLY = 'No Reel (Stories Only)';

    public const FORMATS = [
        'Reel / Short Video',
        'Before / After Reel',
        'POV Reel / Trendy Audio',
        'Carousel (Before & After)',
        'Static Graphic / Story',
        'Story Series (3 Frames)',
        'Static Offer Post',
        self::FORMAT_STORIES_ONLY,
    ];

    public const REEL_PILLARS = [
        'Transformation / Before-After',
        'Educational / Beauty Tip',
        'Offer / Promo',
        'Behind The Scenes',
        'Client Review / Social Proof',
    ];

    public const STATUSES = ['pending', 'posted'];

    public const CONTENT_TYPE_VIDEO = 'video';
    public const CONTENT_TYPE_CAROUSEL = 'carousel';
    public const CONTENT_TYPE_STATIC = 'static';
    public const CONTENT_TYPE_GRAPHIC = 'graphic';
    public const CONTENT_TYPE_STORY = 'story';
    public const CONTENT_TYPE_STORIES_ONLY = 'stories_only';

    public const PLATFORMS = [
        'instagram' => 'IG',
        'tiktok' => 'TT',
        'facebook' => 'FB',
    ];

    public const DEFAULT_VIDEO_PLATFORMS = ['instagram', 'tiktok', 'facebook'];

    public const WEEKLY_REEL_TARGET = 4;
    public const WEEKLY_STORIES_TARGET = 7;

    /** Max days per week that can be marked "No Reel / Rest Day" — 7 days minus the 4-Reel target. */
    public const MAX_REEL_SKIP_DAYS = 3;

    protected $fillable = [
        'brand',
        'week_start_date',
        'date',
        'day_of_week',
        'sort_order',
        'branch',
        'target_branch',
        'assigned_user_id',
        'assigned_to',
        'focus',
        'format',
        'platform',
        'platforms',
        'content_type',
        'has_offer_link',
        'on_time',
        'error_free',
        'visual_concept',
        'caption_cta',
        'proof_url',
        'is_story_verified',
        'status',
        'posted_at',
        'reel_content',
        'stories_content',
        'is_reel_posted',
        'are_stories_posted',
        'reel_pillar',
        'reel_link',
        'reel_posted_at',
        'stories_posted_at',
        'is_reel_skipped',
        'late_replies_count',
    ];

    protected $casts = [
        'sort_order' => 'integer',
        'platforms' => 'array',
        'is_story_verified' => 'boolean',
        'has_offer_link' => 'boolean',
        'on_time' => 'boolean',
        'error_free' => 'boolean',
        'posted_at' => 'datetime',
        'is_reel_posted' => 'boolean',
        'are_stories_posted' => 'boolean',
        'reel_posted_at' => 'datetime',
        'stories_posted_at' => 'datetime',
        'is_reel_skipped' => 'boolean',
        'late_replies_count' => 'integer',
    ];

    // week_start_date and date are deliberately kept uncast as bare 'Y-m-d' strings
    // so SQLite and MySQL string comparisons match cleanly across scorecards & tests.

    protected static function booted(): void
    {
        static::saving(function (self $plan): void {
            if (!empty($plan->day_of_week)) {
                $plan->day_of_week = self::normalizeDayName($plan->day_of_week);
            }

            if (empty($plan->date) && !empty($plan->week_start_date) && !empty($plan->day_of_week)) {
                try {
                    $plan->date = $plan->exactDate()->toDateString();
                } catch (\Throwable) {
                    // Leave date null if week_start_date cannot be parsed
                }
            }

            // Keep branch & legacy target_branch aligned
            if ($plan->isDirty('branch') && !$plan->isDirty('target_branch')) {
                $normalized = self::normalizeBranch($plan->branch);
                $plan->branch = $normalized;
                $plan->target_branch = $normalized === 'Al Wakrah' ? 'Wakrah' : $normalized;
            } elseif ($plan->isDirty('target_branch') && !$plan->isDirty('branch')) {
                $plan->branch = self::normalizeBranch($plan->target_branch);
            } else {
                $resolved = self::normalizeBranch($plan->branch ?: $plan->target_branch);
                $plan->branch = $resolved;
                if (empty($plan->target_branch)) {
                    $plan->target_branch = $resolved === 'Al Wakrah' ? 'Wakrah' : $resolved;
                }
            }

            // If created/updated purely via legacy columns, mirror into unified columns non-destructively
            if (empty($plan->visual_concept)) {
                if (filled($plan->reel_content)) {
                    $plan->visual_concept = $plan->reel_content;
                } elseif (filled($plan->stories_content)) {
                    $plan->visual_concept = $plan->stories_content;
                }
            }

            if (empty($plan->proof_url) && filled($plan->reel_link)) {
                $plan->proof_url = $plan->reel_link;
            }

            if (empty($plan->status)) {
                $plan->status = ($plan->is_reel_posted || ($plan->are_stories_posted && empty($plan->reel_content)))
                    ? 'posted'
                    : 'pending';
            }

            // Handle "No Reel (Stories Only)" cleanly vs normal feed/video formats
            if ($plan->isStoriesOnly()) {
                $plan->content_type = self::CONTENT_TYPE_STORIES_ONLY;
                $plan->is_reel_skipped = true;
                $plan->status = 'pending';
                $plan->posted_at = null;
                $plan->is_reel_posted = false;
                $plan->reel_posted_at = null;
            } else {
                if ($plan->isDirty('format')) {
                    $plan->is_reel_skipped = false;
                }
                // Auto-derive content_type from format when format changed or content_type is empty
                if ($plan->isDirty('format') || empty($plan->content_type)) {
                    $derived = $plan->deriveContentType();
                    if ($derived !== null) {
                        $plan->content_type = $derived;
                    }
                }
            }

            // Keep legacy `platform` column synced with primary platform in `platforms` JSON
            if (is_array($plan->platforms)) {
                $normalizedPlatforms = self::normalizePlatforms($plan->platforms);
                $plan->platforms = $normalizedPlatforms;
                if ($normalizedPlatforms !== []) {
                    $plan->platform = $normalizedPlatforms[0];
                }
            } elseif (empty($plan->platform)) {
                $plan->platform = 'instagram';
            }
        });
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public static function normalizeDayName(?string $day): string
    {
        $clean = strtolower(trim((string) $day));
        foreach (self::DAYS_OF_WEEK as $canonical) {
            if (strtolower($canonical) === $clean) {
                return $canonical;
            }
        }

        return ucfirst($clean);
    }

    public static function normalizeBranch(?string $branch): string
    {
        $clean = trim((string) $branch);
        if ($clean === '' || strcasecmp($clean, 'All Branches') === 0) {
            return 'All Branches';
        }
        if (strcasecmp($clean, 'Wakrah') === 0 || strcasecmp($clean, 'Al Wakrah') === 0) {
            return 'Al Wakrah';
        }
        if (strcasecmp($clean, 'Old Airport') === 0) {
            return 'Old Airport';
        }

        return $clean;
    }

    public function effectiveBranch(): string
    {
        return self::normalizeBranch($this->branch ?: $this->target_branch);
    }

    public function effectiveVisualConcept(): string
    {
        return (string) ($this->visual_concept ?? $this->reel_content ?? $this->stories_content ?? '');
    }

    public function effectiveProofUrl(): string
    {
        return (string) ($this->proof_url ?? $this->reel_link ?? '');
    }

    public function isStoriesOnly(?string $format = null): bool
    {
        $target = strtolower(trim((string) ($format ?? $this->format ?? '')));
        if ($target !== '' && (str_contains($target, 'no reel') || str_contains($target, 'stories only'))) {
            return true;
        }

        if ($format === null) {
            if (strtolower(trim((string) $this->content_type)) === self::CONTENT_TYPE_STORIES_ONLY) {
                return true;
            }

            if ((bool) $this->is_reel_skipped === true) {
                return true;
            }
        }

        return false;
    }

    public function isStoryFormat(?string $format = null): bool
    {
        if ($this->isStoriesOnly($format)) {
            return false;
        }

        $target = trim((string) ($format ?? $this->format ?? ''));

        return $target !== '' && stripos($target, 'story') !== false;
    }

    public function isReelFormat(?string $format = null): bool
    {
        if ($this->isStoriesOnly($format)) {
            return false;
        }

        $target = trim((string) ($format ?? $this->format ?? ''));
        if ($target === '') {
            return filled($this->reel_content);
        }

        return stripos($target, 'reel') !== false
            || stripos($target, 'video') !== false
            || stripos($target, 'tiktok') !== false;
    }

    public function deriveContentType(?string $format = null): ?string
    {
        if ($this->isStoriesOnly($format)) {
            return self::CONTENT_TYPE_STORIES_ONLY;
        }

        $target = strtolower(trim((string) ($format ?? $this->format ?? '')));
        if ($target !== '') {
            if (str_contains($target, 'reel') || str_contains($target, 'video') || str_contains($target, 'tiktok')) {
                return self::CONTENT_TYPE_VIDEO;
            }
            if (str_contains($target, 'carousel')) {
                return self::CONTENT_TYPE_CAROUSEL;
            }
            if (str_contains($target, 'story')) {
                return self::CONTENT_TYPE_STORY;
            }
            if (str_contains($target, 'graphic')) {
                return self::CONTENT_TYPE_GRAPHIC;
            }
            if (str_contains($target, 'static') || str_contains($target, 'post')) {
                return self::CONTENT_TYPE_STATIC;
            }
        }

        if (filled($this->reel_content)) {
            return self::CONTENT_TYPE_VIDEO;
        }

        return null;
    }

    public function isVideo(): bool
    {
        if ($this->is_reel_skipped || $this->isStoriesOnly()) {
            return false;
        }

        if (strtolower(trim((string) $this->content_type)) === self::CONTENT_TYPE_VIDEO) {
            return true;
        }

        if (filled($this->format)) {
            return $this->isReelFormat($this->format);
        }

        return filled($this->reel_content) || (bool) $this->is_reel_posted;
    }

    public function hasPlannedContent(): bool
    {
        if ($this->is_reel_skipped || $this->isStoriesOnly()) {
            return false;
        }

        return filled($this->focus)
            || filled($this->format)
            || filled($this->effectiveVisualConcept())
            || filled($this->caption_cta)
            || $this->isCompleted();
    }

    /**
     * @param  mixed  $raw
     * @return list<string>
     */
    public static function normalizePlatforms(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $allowed = array_keys(self::PLATFORMS);
        $clean = [];
        foreach ($raw as $item) {
            $key = strtolower(trim((string) $item));
            if (in_array($key, $allowed, true) && !in_array($key, $clean, true)) {
                $clean[] = $key;
            }
        }

        return $clean;
    }

    /**
     * @return list<string>
     */
    public function effectivePlatforms(): array
    {
        $stored = self::normalizePlatforms($this->platforms);
        if ($stored !== []) {
            return $stored;
        }

        $primary = strtolower(trim((string) ($this->platform ?? '')));
        if (array_key_exists($primary, self::PLATFORMS)) {
            return [$primary];
        }

        return $this->isVideo() ? self::DEFAULT_VIDEO_PLATFORMS : ['instagram'];
    }

    /**
     * Evaluate whether a published post met its scheduled calendar date in Asia/Qatar
     * (posted on or before `exactDate()->endOfDay()` in Asia/Qatar).
     */
    public function computeOnTime(?Carbon $postedAt = null): bool
    {
        $deadline = $this->exactDate()->copy()->endOfDay();
        $moment = ($postedAt ?? $this->posted_at ?? now('Asia/Qatar'))->copy()->timezone('Asia/Qatar');

        return $moment->lte($deadline);
    }

    public function isCompleted(): bool
    {
        if ($this->isStoriesOnly()) {
            return false;
        }

        if ($this->status === 'posted') {
            return true;
        }

        if ($this->is_reel_posted && !$this->is_reel_skipped) {
            return true;
        }

        if ($this->are_stories_posted && empty($this->reel_content) && ($this->isStoryFormat() || filled($this->stories_content))) {
            return true;
        }

        return false;
    }

    public function dayOffset(): int
    {
        $canonical = self::normalizeDayName($this->day_of_week);
        $idx = array_search($canonical, self::DAYS_OF_WEEK, true);

        return $idx === false ? 0 : (int) $idx;
    }

    /**
     * Resolve the exact 'Y-m-d' calendar date in Asia/Qatar represented by `date`
     * (or `week_start_date` Monday + `day_of_week` offset).
     */
    public function exactDate(): Carbon
    {
        $rawDate = substr(trim((string) ($this->date ?? '')), 0, 10);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDate)) {
            return Carbon::createFromFormat('Y-m-d', $rawDate, 'Asia/Qatar')->startOfDay();
        }

        $rawWeekStart = substr(trim((string) $this->week_start_date), 0, 10);

        return Carbon::createFromFormat('Y-m-d', $rawWeekStart, 'Asia/Qatar')
            ->startOfDay()
            ->addDays($this->dayOffset());
    }
}
