<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

class SocialMediaKpiSetting extends Model
{
    public const STAGE_TRIAL = 'trial_2_weeks';
    public const STAGE_PROBATION = 'probation_3_months';
    public const STAGE_CONFIRMED = 'confirmed';

    public const EMPLOYMENT_STAGES = [
        self::STAGE_TRIAL => '2-Week Free Trial',
        self::STAGE_PROBATION => '3-Month Probation',
        self::STAGE_CONFIRMED => 'Confirmed',
    ];

    public const PLATFORMS = [
        'instagram' => 'Instagram',
        'tiktok' => 'TikTok',
        'facebook' => 'Facebook',
    ];

    public const DEFAULT_MONTHLY_VIDEOS_TARGET = 25;
    public const DEFAULT_DAILY_STORIES_TARGET = 4;

    protected $table = 'social_media_kpi_settings';

    protected $fillable = [
        'month_key',
        'user_id',
        'monthly_videos_target',
        'daily_stories_target',
        'min_reels_per_week',
        'min_stories_per_day',
        'min_offer_stories_per_day',
        'inbound_queries_target',
        'influencers_per_branch_target',
        'is_baseline_month',
        'employment_stage',
        'working_hours',
        'weekly_off',
        'updated_by',
    ];

    protected $casts = [
        'monthly_videos_target' => 'integer',
        'daily_stories_target' => 'integer',
        'min_reels_per_week' => 'integer',
        'min_stories_per_day' => 'integer',
        'min_offer_stories_per_day' => 'integer',
        'inbound_queries_target' => 'integer',
        'influencers_per_branch_target' => 'integer',
        'is_baseline_month' => 'boolean',
    ];

    public function specialist(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function stageLabel(): string
    {
        return self::EMPLOYMENT_STAGES[$this->employment_stage] ?? '2-Week Free Trial';
    }

    public function monthlyVideosTarget(): int
    {
        $val = (int) ($this->monthly_videos_target ?? 0);

        return $val > 0 ? $val : self::DEFAULT_MONTHLY_VIDEOS_TARGET;
    }

    public function dailyStoriesTarget(): int
    {
        $val = (int) ($this->daily_stories_target ?? 0);

        return $val > 0 ? $val : self::DEFAULT_DAILY_STORIES_TARGET;
    }

    /**
     * Resolve effective settings for `(month_key, specialistId)` with automatic fallback
     * to the latest saved prior defaults so Admin never has to re-enter targets every month.
     */
    public static function resolveEffective(string $monthKey, ?int $specialistId = null): self
    {
        if (!Schema::hasTable('social_media_kpi_settings')) {
            return self::defaultInstance($monthKey, $specialistId);
        }

        if ($specialistId !== null) {
            $exactUser = self::query()
                ->where('month_key', $monthKey)
                ->where('user_id', $specialistId)
                ->first();
            if ($exactUser) {
                return $exactUser;
            }
        }

        $exactGlobal = self::query()
            ->where('month_key', $monthKey)
            ->whereNull('user_id')
            ->first();
        if ($exactGlobal) {
            return $exactGlobal;
        }

        if ($specialistId !== null) {
            $priorUser = self::query()
                ->where('month_key', '<=', $monthKey)
                ->where('user_id', $specialistId)
                ->orderByDesc('month_key')
                ->first();
            if ($priorUser) {
                return $priorUser;
            }
        }

        $priorGlobal = self::query()
            ->where('month_key', '<=', $monthKey)
            ->whereNull('user_id')
            ->orderByDesc('month_key')
            ->first();
        if ($priorGlobal) {
            return $priorGlobal;
        }

        $latestAny = self::query()
            ->when($specialistId !== null, fn ($q) => $q->where(fn ($sq) => $sq->where('user_id', $specialistId)->orWhereNull('user_id')))
            ->orderByDesc('month_key')
            ->orderByDesc('id')
            ->first();

        return $latestAny ?? self::defaultInstance($monthKey, $specialistId);
    }

    public static function defaultInstance(string $monthKey, ?int $specialistId = null): self
    {
        return new self([
            'month_key' => $monthKey,
            'user_id' => $specialistId,
            'monthly_videos_target' => self::DEFAULT_MONTHLY_VIDEOS_TARGET,
            'daily_stories_target' => self::DEFAULT_DAILY_STORIES_TARGET,
            'min_reels_per_week' => null,
            'min_stories_per_day' => null,
            'min_offer_stories_per_day' => 0,
            'inbound_queries_target' => null,
            'influencers_per_branch_target' => 2,
            'is_baseline_month' => false,
            'employment_stage' => self::STAGE_TRIAL,
            'working_hours' => null,
            'weekly_off' => null,
        ]);
    }
}
