<?php

namespace App\Support;

use App\Models\SocialContentPlan;
use App\Models\SocialMediaContentLog;
use App\Models\SocialMediaDmSpotCheck;
use App\Models\SocialMediaDriveAudit;
use App\Models\SocialMediaGraphicRequest;
use App\Models\SocialMediaInboundQuery;
use App\Models\SocialMediaInfluencerCollab;
use App\Models\SocialMediaKpiSetting;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Single Source of Truth for the 5-Pillar, 100-Point Social Media Specialist / Editor KPI System.
 * Used identically by:
 *   - Marketing -> Social Media KPIs (`/kpis/social-media-kpis`)
 *   - Executive KPI Dashboard (`/kpis`)
 *   - Staff Portal (`/my-profile?tab=performance`)
 *   - Home Dashboard (`DashboardScorecardBuilder`)
 */
class SocialMediaKpiScoreService
{
    public const WEIGHT_DRIVE_AUDITS = 10;
    public const WEIGHT_CONTENT_EXECUTION = 25;
    public const WEIGHT_DM_MANAGEMENT = 15;
    public const WEIGHT_INFLUENCERS = 20;
    public const WEIGHT_INBOUND_QUERIES = 30;
    public const TOTAL_WEIGHT = 100;

    public const PASSING_THRESHOLD_PCT = 85.0;
    public const IMPROVEMENT_THRESHOLD_PCT = 70.0;

    /**
     * Dynamically discover all active users assigned the `social_media_editor` role.
     *
     * @return Collection<int, User>
     */
    public function activeSpecialists(): Collection
    {
        if (!Schema::hasTable('users')) {
            return collect();
        }

        return User::query()
            ->where('role', 'social_media_editor')
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'name', 'email', 'role', 'is_active']);
    }

    /**
     * Resolve grading band strictly matching the 3 performance bands:
     *   - 85 – 100: Target Met (Bonus Eligible)
     *   - 70 – 84:  Needs Improvement (14-Day Review Plan)
     *   - < 70:     Underperforming (Formal Warning)
     *
     * @return array{key: string, label: string, sublabel: string, tone: string}
     */
    public static function gradeBand(float $score): array
    {
        if ($score >= self::PASSING_THRESHOLD_PCT) {
            return [
                'key' => 'target_met',
                'label' => 'Target Met',
                'sublabel' => 'Bonus Eligible',
                'tone' => 'emerald',
            ];
        }

        if ($score >= self::IMPROVEMENT_THRESHOLD_PCT) {
            return [
                'key' => 'needs_improvement',
                'label' => 'Needs Improvement',
                'sublabel' => '14-Day Review Plan',
                'tone' => 'amber',
            ];
        }

        return [
            'key' => 'underperforming',
            'label' => 'Underperforming',
            'sublabel' => 'Formal Warning',
            'tone' => 'rose',
        ];
    }

    /**
     * Compute the complete 5-pillar weighted scorecard for a given month (`YYYY-MM`) and optional specialist.
     *
     * @return array<string, mixed>
     */
    public function buildForMonth(string $monthKey, ?User $specialist = null): array
    {
        $cleanMonth = preg_match('/^\d{4}-\d{2}$/', $monthKey)
            ? $monthKey
            : now('Asia/Qatar')->format('Y-m');

        $monthStart = Carbon::createFromFormat('Y-m-d', $cleanMonth . '-01', 'Asia/Qatar')->startOfMonth()->startOfDay();
        $monthEnd = $monthStart->copy()->endOfMonth()->endOfDay();
        $nowQatar = now('Asia/Qatar');
        $isCurrentMonth = $cleanMonth === $nowQatar->format('Y-m');
        $effectiveEnd = $isCurrentMonth ? $nowQatar->copy()->endOfDay() : $monthEnd->copy();

        $specialistId = $specialist?->id;
        $setting = SocialMediaKpiSetting::resolveEffective($cleanMonth, $specialistId);

        $scopeSpecialist = function ($query) use ($specialistId) {
            if ($specialistId !== null) {
                $query->where(function ($q) use ($specialistId) {
                    $q->where('specialist_id', $specialistId)
                        ->orWhereNull('specialist_id');
                });
            }

            return $query;
        };

        // ---------------------------------------------------------------------
        // KPI 1 — Asset Management (Friday Drive Audits, Weight: 10 pts)
        // ---------------------------------------------------------------------
        $driveAudits = Schema::hasTable('social_media_drive_audits')
            ? $scopeSpecialist(
                SocialMediaDriveAudit::with(['checker:id,name', 'specialist:id,name'])
                    ->where('month_key', $cleanMonth)
            )
                ->orderByDesc('audit_date')
                ->orderByDesc('id')
                ->get()
            : collect();

        $driveTotal = $driveAudits->count();
        $drivePassed = $driveAudits->where('passed', true)->count();
        $driveFailed = $driveTotal - $drivePassed;
        $driveUnfiledTotal = (int) $driveAudits->sum('unfiled_clips_count');
        $driveWithin48h = $driveAudits->where('within_48h_sla', true)->count();
        $driveScored = $driveTotal > 0;
        $driveRatio = $driveScored ? ($drivePassed / $driveTotal) : null;
        $drivePct = $driveRatio !== null ? round($driveRatio * 100.0, 1) : null;
        $drivePoints = $driveRatio !== null ? round($driveRatio * self::WEIGHT_DRIVE_AUDITS, 2) : null;
        $drivePassing = $driveScored && $drivePct >= self::PASSING_THRESHOLD_PCT;

        // ---------------------------------------------------------------------
        // KPI 2 — Content Plan & Execution (IG/TikTok/FB + 48h Offer Graphics, Weight: 25 pts)
        // ---------------------------------------------------------------------
        $contentLogs = Schema::hasTable('social_media_content_logs')
            ? $scopeSpecialist(
                SocialMediaContentLog::with(['logger:id,name', 'specialist:id,name'])
                    ->where('month_key', $cleanMonth)
            )
                ->orderByDesc('week_start')
                ->orderByDesc('id')
                ->get()
            : collect();

        $calendarPlans = $this->inMonthCalendarPlans($monthStart, $effectiveEnd);

        $platformContentBreakdown = [
            'instagram' => ['planned' => 0, 'posted_on_time' => 0],
            'tiktok' => ['planned' => 0, 'posted_on_time' => 0],
            'facebook' => ['planned' => 0, 'posted_on_time' => 0],
        ];

        $planPlannedTotal = 0;
        $planPostedCredited = 0;
        $planPostedRaw = 0;
        $offerStoriesCompliantDays = 0;
        $graphicsRequested = 0;
        $graphicsOnTimeCredited = 0;
        $graphicsOnTimeRaw = 0;

        foreach ($contentLogs as $log) {
            $plat = strtolower((string) ($log->platform ?: 'instagram'));
            if (!isset($platformContentBreakdown[$plat])) {
                $platformContentBreakdown[$plat] = ['planned' => 0, 'posted_on_time' => 0];
            }

            $planned = max(0, (int) $log->planned_count);
            $posted = max(0, (int) $log->posted_on_time_count);
            $creditedPosted = $planned > 0 ? min($posted, $planned) : $posted;

            $planPlannedTotal += $planned;
            $planPostedRaw += $posted;
            $planPostedCredited += $creditedPosted;

            $platformContentBreakdown[$plat]['planned'] += $planned;
            $platformContentBreakdown[$plat]['posted_on_time'] += $posted;

            $offerStoriesCompliantDays += max(0, (int) $log->offer_stories_compliant_days);

            $reqG = max(0, (int) $log->offer_graphics_requested);
            $okG = max(0, (int) $log->offer_graphics_on_time_error_free);
            $graphicsRequested += $reqG;
            $graphicsOnTimeRaw += $okG;
            $graphicsOnTimeCredited += $reqG > 0 ? min($okG, $reqG) : $okG;
        }

        $graphicRequests = Schema::hasTable('social_media_graphic_requests')
            ? $scopeSpecialist(
                SocialMediaGraphicRequest::with(['service:id,name,price', 'requester:id,name', 'completer:id,name', 'specialist:id,name'])
                    ->where('month_key', $cleanMonth)
            )
                ->orderByRaw("CASE WHEN status = 'completed' THEN 1 ELSE 0 END ASC")
                ->orderBy('due_at', 'asc')
                ->orderByDesc('id')
                ->get()
            : collect();

        $reqTotal = $graphicRequests->count();
        $reqCompleted = $graphicRequests->where('status', SocialMediaGraphicRequest::STATUS_COMPLETED)->count();
        $reqPending = $graphicRequests->filter(fn (SocialMediaGraphicRequest $r) => $r->isPendingOrRevision())->count();
        $reqOverdue = $graphicRequests->filter(fn (SocialMediaGraphicRequest $r) => $r->isOverdue($nowQatar))->count();
        $reqOnTimeErrorFree = $graphicRequests->filter(fn (SocialMediaGraphicRequest $r) => $r->isOnTimeAndErrorFree())->count();
        $reqCrmUploaded = $graphicRequests->where('uploaded_to_crm', true)->count();
        // Scorable graphic requests: completed requests + overdue uncompleted requests past due_at
        $reqScorableTotal = $reqCompleted + $reqOverdue;

        // Calendar execution metrics from `social_content_plans` (supports both unified 7-day calendar & legacy fields)
        $calScheduledDays = $calendarPlans->filter(function (SocialContentPlan $p): bool {
            return !$p->is_reel_skipped && (
                filled($p->focus)
                || filled($p->format)
                || filled($p->effectiveVisualConcept())
                || filled($p->caption_cta)
                || $p->isCompleted()
            );
        });
        $calCompletedDays = $calScheduledDays->filter(fn (SocialContentPlan $p): bool => $p->isCompleted());

        $calReelsPublished = $calendarPlans->filter(fn (SocialContentPlan $p) => ($p->is_reel_posted && !$p->is_reel_skipped) || ($p->isCompleted() && $p->isReelFormat()))->count();
        $calStoriesPublished = $calendarPlans->filter(fn (SocialContentPlan $p) => $p->are_stories_posted || ($p->isCompleted() && $p->isStoryFormat()))->count();
        $calPlannedTotal = $calScheduledDays->count();
        $calCompletedTotal = $calCompletedDays->count();

        $graphicPostsCrmUploaded = $reqCrmUploaded + $contentLogs->where('uploaded_to_crm', true)->count();

        $combinedGraphicsScorable = $reqScorableTotal + $graphicsRequested;
        $combinedGraphicsOnTime = $reqOnTimeErrorFree + $graphicsOnTimeCredited;
        $combinedGraphicsDisplayRequested = $reqTotal > 0 ? ($reqTotal + $graphicsRequested) : $graphicsRequested;
        $combinedGraphicsDisplayOnTime = $reqOnTimeErrorFree + $graphicsOnTimeRaw;

        $contentSource = 'none';
        $planRatio = null;
        $gfxRatio = null;
        $planExecPct = null;
        $graphicsAccuracyPct = null;
        $contentRatio = null;

        if ($planPlannedTotal > 0) {
            $planRatio = min(1.0, $planPostedCredited / $planPlannedTotal);
            $contentSource = 'content_logs';
        } elseif ($calPlannedTotal > 0) {
            $planRatio = min(1.0, $calCompletedTotal / $calPlannedTotal);
            $planPlannedTotal = $calPlannedTotal;
            $planPostedRaw = $calCompletedTotal;
            $platformContentBreakdown['instagram']['planned'] = $calPlannedTotal;
            $platformContentBreakdown['instagram']['posted_on_time'] = $calCompletedTotal;
            $contentSource = 'content_calendar';
        }

        if ($combinedGraphicsScorable > 0) {
            $gfxRatio = min(1.0, $combinedGraphicsOnTime / $combinedGraphicsScorable);
            $contentSource = $contentSource === 'content_calendar' ? 'calendar_and_graphics' : ($reqScorableTotal > 0 ? 'graphic_requests' : 'content_logs');
        }

        $planExecPct = $planRatio !== null ? round($planRatio * 100.0, 1) : null;
        $graphicsAccuracyPct = $gfxRatio !== null ? round($gfxRatio * 100.0, 1) : null;

        if ($planRatio !== null && $gfxRatio !== null) {
            $contentRatio = ($planRatio * 0.70) + ($gfxRatio * 0.30);
        } elseif ($planRatio !== null) {
            $contentRatio = $planRatio;
        } elseif ($gfxRatio !== null) {
            $contentRatio = $gfxRatio;
        }

        $contentScored = $contentRatio !== null;
        $contentPct = $contentScored ? round($contentRatio * 100.0, 1) : null;
        $contentPoints = $contentScored ? round($contentRatio * self::WEIGHT_CONTENT_EXECUTION, 2) : null;
        $contentPassing = $contentScored && $contentPct >= self::PASSING_THRESHOLD_PCT;

        // ---------------------------------------------------------------------
        // KPI 3 — DM & Comment Management (Twice-Weekly Spot Checks, Weight: 15 pts)
        // ---------------------------------------------------------------------
        $dmChecks = Schema::hasTable('social_media_dm_spot_checks')
            ? $scopeSpecialist(
                SocialMediaDmSpotCheck::with(['checker:id,name', 'specialist:id,name'])
                    ->where('month_key', $cleanMonth)
            )
                ->orderByDesc('check_date')
                ->orderByDesc('id')
                ->get()
            : collect();

        $dmTotal = $dmChecks->count();
        $dmPassed = $dmChecks->filter(fn (SocialMediaDmSpotCheck $c) => $c->replied_within_15_min && $c->routed_to_whatsapp_100)->count();
        $dmFailed = $dmTotal - $dmPassed;
        $dmWithin15Count = $dmChecks->where('replied_within_15_min', true)->count();
        $dmWhatsapp100Count = $dmChecks->where('routed_to_whatsapp_100', true)->count();
        $dmScored = $dmTotal > 0;
        $dmRatio = $dmScored ? ($dmPassed / $dmTotal) : null;
        $dmPct = $dmRatio !== null ? round($dmRatio * 100.0, 1) : null;
        $dmPoints = $dmRatio !== null ? round($dmRatio * self::WEIGHT_DM_MANAGEMENT, 2) : null;
        $dmPassing = $dmScored && $dmPct >= self::PASSING_THRESHOLD_PCT;

        // ---------------------------------------------------------------------
        // KPI 4 — Influencer Collaborations (2 per Branch = 4 Total, Weight: 20 pts)
        // ---------------------------------------------------------------------
        $influencers = Schema::hasTable('social_media_influencer_collabs')
            ? $scopeSpecialist(
                SocialMediaInfluencerCollab::with(['approver:id,name', 'specialist:id,name', 'creator:id,name'])
                    ->where('month_key', $cleanMonth)
            )
                ->orderByDesc('visit_date')
                ->orderByDesc('id')
                ->get()
            : collect();

        $oaCollabs = $influencers->where('branch', 'old_airport')->values();
        $wkCollabs = $influencers->where('branch', 'wakrah')->values();
        $oaQualified = $oaCollabs->filter(fn (SocialMediaInfluencerCollab $c) => $c->is_qualified)->count();
        $wkQualified = $wkCollabs->filter(fn (SocialMediaInfluencerCollab $c) => $c->is_qualified)->count();

        // Strict per-branch cap prevents excess in one branch masking a shortage in the other
        $oaCapped = min($oaQualified, SocialMediaInfluencerCollab::BRANCH_MONTHLY_TARGET);
        $wkCapped = min($wkQualified, SocialMediaInfluencerCollab::BRANCH_MONTHLY_TARGET);
        $qualifiedCapped = $oaCapped + $wkCapped;
        $qualifiedRaw = $oaQualified + $wkQualified;

        $influencerRatio = $qualifiedCapped / SocialMediaInfluencerCollab::TOTAL_MONTHLY_TARGET;
        $influencerPct = round($influencerRatio * 100.0, 1);
        $influencerPoints = round($influencerRatio * self::WEIGHT_INFLUENCERS, 2);
        $influencerPassing = $qualifiedCapped >= SocialMediaInfluencerCollab::TOTAL_MONTHLY_TARGET;

        // ---------------------------------------------------------------------
        // KPI 5 — Qualified Inbound Queries (IG/TikTok/FB, Weight: 30 pts)
        // ---------------------------------------------------------------------
        $inboundLogs = Schema::hasTable('social_media_inbound_queries')
            ? $scopeSpecialist(
                SocialMediaInboundQuery::with(['logger:id,name', 'specialist:id,name'])
                    ->where('month_key', $cleanMonth)
            )
                ->orderByDesc('log_date')
                ->orderByDesc('id')
                ->get()
            : collect();

        $inboundClicks = (int) $inboundLogs->sum('whatsapp_link_clicks');
        $inboundDms = (int) $inboundLogs->sum('dm_handoffs');
        $inboundTotal = $inboundClicks + $inboundDms;

        $inboundByPlatform = [
            'instagram' => ['clicks' => 0, 'handoffs' => 0, 'total' => 0],
            'tiktok' => ['clicks' => 0, 'handoffs' => 0, 'total' => 0],
            'facebook' => ['clicks' => 0, 'handoffs' => 0, 'total' => 0],
        ];
        foreach ($inboundLogs as $q) {
            $plat = strtolower((string) ($q->platform ?: 'instagram'));
            if (!isset($inboundByPlatform[$plat])) {
                $inboundByPlatform[$plat] = ['clicks' => 0, 'handoffs' => 0, 'total' => 0];
            }
            $c = (int) $q->whatsapp_link_clicks;
            $h = (int) $q->dm_handoffs;
            $inboundByPlatform[$plat]['clicks'] += $c;
            $inboundByPlatform[$plat]['handoffs'] += $h;
            $inboundByPlatform[$plat]['total'] += ($c + $h);
        }

        $inboundTarget = $setting->inbound_queries_target;
        $isBaselineMode = (bool) $setting->is_baseline_month || $inboundTarget === null || $inboundTarget <= 0;

        if ($isBaselineMode) {
            $inboundScored = false;
            $inboundRatio = null;
            $inboundPct = null;
            $inboundPoints = null;
            $inboundPassing = true;
        } else {
            $inboundScored = true;
            $inboundRatio = min(1.0, $inboundTotal / max(1, (int) $inboundTarget));
            $inboundPct = round($inboundRatio * 100.0, 1);
            $inboundPoints = round($inboundRatio * self::WEIGHT_INBOUND_QUERIES, 2);
            $inboundPassing = $inboundPct >= self::PASSING_THRESHOLD_PCT;
        }

        // Determine if month has any recorded activity (determines whether Influencer 0/4 is scored vs blank-month neutral)
        $hasAnyActivity = $driveTotal > 0
            || $contentScored
            || $dmTotal > 0
            || $influencers->isNotEmpty()
            || $inboundLogs->isNotEmpty()
            || (!$isBaselineMode && $inboundTarget > 0);

        $influencerScored = $influencers->isNotEmpty() || $hasAnyActivity;

        // ---------------------------------------------------------------------
        // Overall 100-Point Normalized Calculation & Grading Band
        // ---------------------------------------------------------------------
        $pillars = [
            'drive_audits' => [
                'key' => 'drive_audits',
                'number' => 1,
                'title' => 'Asset Management (Drive Audits)',
                'short_title' => 'Asset Management',
                'weight' => self::WEIGHT_DRIVE_AUDITS,
                'scored' => $driveScored,
                'pct' => $drivePct,
                'points' => $drivePoints,
                'passing' => $drivePassing,
                'total_audits' => $driveTotal,
                'passed_audits' => $drivePassed,
                'failed_audits' => $driveFailed,
                'unfiled_clips_total' => $driveUnfiledTotal,
                'within_48h_count' => $driveWithin48h,
            ],
            'content_execution' => [
                'key' => 'content_execution',
                'number' => 2,
                'title' => 'Content Plan & Offer Graphics',
                'short_title' => 'Content Execution',
                'weight' => self::WEIGHT_CONTENT_EXECUTION,
                'scored' => $contentScored,
                'pct' => $contentPct,
                'points' => $contentPoints,
                'passing' => $contentPassing,
                'source' => $contentSource,
                'planned_count' => $planPlannedTotal,
                'posted_on_time_count' => $planPostedRaw,
                'plan_exec_pct' => $planExecPct,
                'offer_stories_compliant_days' => $offerStoriesCompliantDays,
                'graphics_requested' => $combinedGraphicsDisplayRequested,
                'graphics_on_time' => $combinedGraphicsDisplayOnTime,
                'graphics_accuracy_pct' => $graphicsAccuracyPct,
                'graphic_posts_crm_uploaded' => $graphicPostsCrmUploaded,
                'graphic_requests_total' => $reqTotal,
                'graphic_requests_completed' => $reqCompleted,
                'graphic_requests_pending' => $reqPending,
                'graphic_requests_overdue' => $reqOverdue,
                'graphic_requests_on_time_error_free' => $reqOnTimeErrorFree,
                'graphic_requests_scorable' => $reqScorableTotal,
                'graphic_requests_crm_uploaded' => $reqCrmUploaded,
                'calendar_reels' => $calReelsPublished,
                'calendar_stories' => $calStoriesPublished,
                'platforms' => $platformContentBreakdown,
            ],
            'dm_management' => [
                'key' => 'dm_management',
                'number' => 3,
                'title' => 'DM & Comment Management',
                'short_title' => 'DM & Comments',
                'weight' => self::WEIGHT_DM_MANAGEMENT,
                'scored' => $dmScored,
                'pct' => $dmPct,
                'points' => $dmPoints,
                'passing' => $dmPassing,
                'total_checks' => $dmTotal,
                'passed_checks' => $dmPassed,
                'failed_checks' => $dmFailed,
                'within_15_min_count' => $dmWithin15Count,
                'whatsapp_100_count' => $dmWhatsapp100Count,
            ],
            'influencers' => [
                'key' => 'influencers',
                'number' => 4,
                'title' => 'Influencer Collaborations',
                'short_title' => 'Influencer Collabs',
                'weight' => self::WEIGHT_INFLUENCERS,
                'scored' => $influencerScored,
                'pct' => $influencerScored ? $influencerPct : null,
                'points' => $influencerScored ? $influencerPoints : null,
                'passing' => $influencerScored && $influencerPassing,
                'total_logged' => $influencers->count(),
                'old_airport_total' => $oaCollabs->count(),
                'old_airport_qualified' => $oaQualified,
                'old_airport_capped' => $oaCapped,
                'old_airport_target' => SocialMediaInfluencerCollab::BRANCH_MONTHLY_TARGET,
                'wakrah_total' => $wkCollabs->count(),
                'wakrah_qualified' => $wkQualified,
                'wakrah_capped' => $wkCapped,
                'wakrah_target' => SocialMediaInfluencerCollab::BRANCH_MONTHLY_TARGET,
                'qualified_raw' => $qualifiedRaw,
                'qualified_capped' => $qualifiedCapped,
                'total_target' => SocialMediaInfluencerCollab::TOTAL_MONTHLY_TARGET,
            ],
            'inbound_queries' => [
                'key' => 'inbound_queries',
                'number' => 5,
                'title' => 'Qualified Inbound Queries',
                'short_title' => 'Inbound Queries',
                'weight' => self::WEIGHT_INBOUND_QUERIES,
                'scored' => $inboundScored,
                'is_baseline' => $isBaselineMode,
                'pct' => $inboundPct,
                'points' => $inboundPoints,
                'passing' => $inboundPassing,
                'target' => $inboundTarget,
                'whatsapp_link_clicks' => $inboundClicks,
                'dm_handoffs' => $inboundDms,
                'total_qualified' => $inboundTotal,
                'platforms' => $inboundByPlatform,
            ],
        ];

        $activeWeight = 0;
        $earnedRawPoints = 0.0;
        $scoredPillarsCount = 0;
        $passingPillarsCount = 0;

        foreach ($pillars as $pillar) {
            if (!empty($pillar['scored']) && $pillar['points'] !== null) {
                $activeWeight += (int) $pillar['weight'];
                $earnedRawPoints += (float) $pillar['points'];
                $scoredPillarsCount++;
                if (!empty($pillar['passing'])) {
                    $passingPillarsCount++;
                }
            }
        }

        $overallScore = $activeWeight > 0
            ? round(($earnedRawPoints / $activeWeight) * 100.0, 1)
            : 0.0;
        $earnedRawPoints = round($earnedRawPoints, 2);

        $band = self::gradeBand($overallScore);

        return [
            'month_key' => $cleanMonth,
            'month_label' => $monthStart->format('F Y'),
            'is_current_month' => $isCurrentMonth,
            'specialist_id' => $specialist?->id,
            'specialist_name' => $specialist?->name ?? 'Social Media Specialist',
            'specialist_email' => $specialist?->email,
            'setting' => $setting,
            'employment_stage' => $setting->employment_stage,
            'employment_stage_label' => $setting->stageLabel(),
            'is_baseline_month' => $isBaselineMode,
            'has_any_activity' => $hasAnyActivity,
            'active_weight' => $activeWeight,
            'total_weight' => self::TOTAL_WEIGHT,
            'earned_raw_points' => $earnedRawPoints,
            'overall_score' => $overallScore,
            'overall_score_pct' => $overallScore,
            'band' => $band,
            'scored_pillars_count' => $scoredPillarsCount,
            'passing_kpis_count' => $passingPillarsCount,
            'total_kpis_count' => max(1, $scoredPillarsCount),
            'pillars' => $pillars,
            'records' => [
                'drive_audits' => $driveAudits,
                'content_logs' => $contentLogs,
                'graphic_requests' => $graphicRequests,
                'dm_checks' => $dmChecks,
                'influencers' => $influencers,
                'inbound_queries' => $inboundLogs,
            ],
        ];
    }

    /**
     * Load in-month `SocialContentPlan` rows cleanly across SQLite & MySQL.
     *
     * @return Collection<int, SocialContentPlan>
     */
    private function inMonthCalendarPlans(Carbon $rangeStart, Carbon $rangeEnd): Collection
    {
        if (!Schema::hasTable('social_content_plans')) {
            return collect();
        }

        $minDateStr = $rangeStart->toDateString();
        $maxDateStr = $rangeEnd->toDateString();
        $firstMondayStr = $rangeStart->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
        $lastMondayStr = $rangeEnd->copy()->startOfWeek(Carbon::MONDAY)->toDateString();

        return SocialContentPlan::query()
            ->whereDate('week_start_date', '>=', $firstMondayStr)
            ->whereDate('week_start_date', '<=', $lastMondayStr)
            ->get()
            ->filter(function (SocialContentPlan $plan) use ($minDateStr, $maxDateStr): bool {
                $exact = $plan->exactDate()->toDateString();

                return $exact >= $minDateStr && $exact <= $maxDateStr;
            })
            ->values();
    }
}
