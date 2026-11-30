<?php

namespace App\Support;

use App\Models\Lead;
use App\Models\SocialContentPlan;
use App\Models\SocialMediaContentLog;
use App\Models\SocialMediaDmSpotCheck;
use App\Models\SocialMediaDriveAudit;
use App\Models\SocialMediaGraphicRequest;
use App\Models\SocialMediaInfluencerCollab;
use App\Models\SocialMediaKpiSetting;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Single Source of Truth for the Split Social Media 100-Point KPI System:
 *
 * 1. Social Media Editor (`social_media_editor`) — 100% Total:
 *      - Weekly Content Calendar Execution: 45%
 *      - Graphic Posts On-Time & Zero-Error: 35%
 *      - Asset Management (Friday Drive Audits): 20%
 *
 * 2. Social Media Agent (`social_media_agent`) — 100% Total:
 *      - Qualified Inbound Queries (CRM Organic Social Leads): 45%
 *      - Influencer Collaborations (Per-Branch Capped): 30%
 *      - DM & Comment Management SLA (Twice-Weekly Spot Checks): 25%
 *
 * Used identically by:
 *   - Marketing -> Content (`/marketing/content`)
 *   - Executive KPI Dashboard (`/kpis`)
 *   - Staff Portal (`/my-profile?tab=performance`)
 *   - Home Dashboard (`DashboardScorecardBuilder`)
 */
class SocialMediaKpiScoreService
{
    // Social Media Editor 100-Point Weights (45 + 35 + 20 = 100)
    public const EDITOR_WEIGHT_CALENDAR = 45;
    public const EDITOR_WEIGHT_GRAPHICS = 35;
    public const EDITOR_WEIGHT_ASSETS = 20;

    // Social Media Agent 100-Point Weights (45 + 30 + 25 = 100)
    public const AGENT_WEIGHT_INBOUND_QUERIES = 45;
    public const AGENT_WEIGHT_INFLUENCERS = 30;
    public const AGENT_WEIGHT_DM_SLA = 25;

    // Legacy aliases retained for safe backward compatibility
    public const WEIGHT_DRIVE_AUDITS = self::EDITOR_WEIGHT_ASSETS;
    public const WEIGHT_CONTENT_EXECUTION = self::EDITOR_WEIGHT_CALENDAR;
    public const WEIGHT_DM_MANAGEMENT = self::AGENT_WEIGHT_DM_SLA;
    public const WEIGHT_INFLUENCERS = self::AGENT_WEIGHT_INFLUENCERS;
    public const WEIGHT_INBOUND_QUERIES = self::AGENT_WEIGHT_INBOUND_QUERIES;

    public const TOTAL_WEIGHT = 100;

    public const PASSING_THRESHOLD_PCT = 85.0;
    public const IMPROVEMENT_THRESHOLD_PCT = 70.0;

    /**
     * Active users holding the `social_media_editor` role.
     *
     * @return Collection<int, User>
     */
    public function activeEditors(): Collection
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
     * Active users holding the `social_media_agent` role.
     *
     * @return Collection<int, User>
     */
    public function activeAgents(): Collection
    {
        if (!Schema::hasTable('users')) {
            return collect();
        }

        return User::query()
            ->where('role', 'social_media_agent')
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'name', 'email', 'role', 'is_active']);
    }

    /**
     * Active users holding the retired legacy `social_media_specialist` role (backwards compatibility).
     *
     * @return Collection<int, User>
     */
    public function activeLegacySpecialists(): Collection
    {
        if (!Schema::hasTable('users')) {
            return collect();
        }

        return User::query()
            ->where('role', 'social_media_specialist')
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'name', 'email', 'role', 'is_active']);
    }

    /**
     * All active Social Media team members (Editors, Agents, and any legacy Specialists).
     *
     * @return Collection<int, User>
     */
    public function activeSpecialists(): Collection
    {
        if (!Schema::hasTable('users')) {
            return collect();
        }

        return User::query()
            ->whereIn('role', ['social_media_editor', 'social_media_agent', 'social_media_specialist'])
            ->where('is_active', true)
            ->orderByRaw("CASE role WHEN 'social_media_editor' THEN 1 WHEN 'social_media_agent' THEN 2 ELSE 3 END")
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
     * Compute the 100-Point Social Media Editor KPI Scorecard (45% Calendar + 35% Graphics + 20% Assets).
     *
     * @return array<string, mixed>
     */
    public function buildEditorScorecard(string $monthKey, ?User $editor = null): array
    {
        $cleanMonth = $this->normalizeMonthKey($monthKey);
        $monthStart = Carbon::createFromFormat('Y-m-d', $cleanMonth . '-01', 'Asia/Qatar')->startOfMonth()->startOfDay();
        $monthEnd = $monthStart->copy()->endOfMonth()->endOfDay();
        $nowQatar = now('Asia/Qatar');
        $isCurrentMonth = $cleanMonth === $nowQatar->format('Y-m');
        $effectiveEnd = $isCurrentMonth ? $nowQatar->copy()->endOfDay() : $monthEnd->copy();

        $editorId = $editor?->id;
        $setting = SocialMediaKpiSetting::resolveEffective($cleanMonth, $editorId);

        $scopeEditor = static function ($query) use ($editorId) {
            if ($editorId !== null) {
                $query->where(function ($q) use ($editorId) {
                    $q->where('specialist_id', $editorId)
                        ->orWhereNull('specialist_id');
                });
            }

            return $query;
        };

        // ---------------------------------------------------------------------
        // Editor Pillar 1 — Weekly Content Calendar Execution (45% Weight)
        // ---------------------------------------------------------------------
        $contentLogs = Schema::hasTable('social_media_content_logs')
            ? $scopeEditor(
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

        $logPlannedTotal = 0;
        $logPostedCredited = 0;
        $logPostedRaw = 0;
        $offerStoriesCompliantDays = 0;
        $logGraphicsRequested = 0;
        $logGraphicsOnTimeCredited = 0;
        $logGraphicsOnTimeRaw = 0;

        foreach ($contentLogs as $log) {
            $plat = strtolower((string) ($log->platform ?: 'instagram'));
            if (!isset($platformContentBreakdown[$plat])) {
                $platformContentBreakdown[$plat] = ['planned' => 0, 'posted_on_time' => 0];
            }

            $planned = max(0, (int) $log->planned_count);
            $posted = max(0, (int) $log->posted_on_time_count);
            $creditedPosted = $planned > 0 ? min($posted, $planned) : $posted;

            $logPlannedTotal += $planned;
            $logPostedRaw += $posted;
            $logPostedCredited += $creditedPosted;

            $platformContentBreakdown[$plat]['planned'] += $planned;
            $platformContentBreakdown[$plat]['posted_on_time'] += $posted;

            $offerStoriesCompliantDays += max(0, (int) $log->offer_stories_compliant_days);

            $reqG = max(0, (int) $log->offer_graphics_requested);
            $okG = max(0, (int) $log->offer_graphics_on_time_error_free);
            $logGraphicsRequested += $reqG;
            $logGraphicsOnTimeRaw += $okG;
            $logGraphicsOnTimeCredited += $reqG > 0 ? min($okG, $reqG) : $okG;
        }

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

        if ($calPlannedTotal > 0) {
            $calendarTotalPlanned = $calPlannedTotal;
            $calendarPosted = min($calCompletedTotal, $calPlannedTotal);
            $calendarPostedRaw = $calCompletedTotal;
            $calendarSource = 'content_calendar';
            $platformContentBreakdown['instagram']['planned'] += $calPlannedTotal;
            $platformContentBreakdown['instagram']['posted_on_time'] += $calCompletedTotal;
        } elseif ($logPlannedTotal > 0) {
            $calendarTotalPlanned = $logPlannedTotal;
            $calendarPosted = min($logPostedCredited, $logPlannedTotal);
            $calendarPostedRaw = $logPostedRaw;
            $calendarSource = 'content_logs';
        } else {
            $calendarTotalPlanned = 0;
            $calendarPosted = 0;
            $calendarPostedRaw = 0;
            $calendarSource = 'none';
        }

        $calendarScored = $calendarTotalPlanned > 0;
        $calendarRatio = $calendarScored ? min(1.0, $calendarPosted / $calendarTotalPlanned) : null;
        $calendarPct = $calendarRatio !== null ? round($calendarRatio * 100.0, 1) : null;
        $calendarPoints = $calendarRatio !== null ? round($calendarRatio * self::EDITOR_WEIGHT_CALENDAR, 2) : null;
        $calendarPassing = $calendarScored && $calendarPct >= self::PASSING_THRESHOLD_PCT;

        // ---------------------------------------------------------------------
        // Editor Pillar 2 — Graphic Posts On-Time & Zero-Error (35% Weight)
        // ---------------------------------------------------------------------
        $graphicRequests = Schema::hasTable('social_media_graphic_requests')
            ? $scopeEditor(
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
        $reqScorableTotal = $reqCompleted + $reqOverdue;

        $graphicPostsCrmUploaded = $reqCrmUploaded + $contentLogs->where('uploaded_to_crm', true)->count();

        $combinedGraphicsScorable = $reqScorableTotal + $logGraphicsRequested;
        $combinedGraphicsOnTime = $reqOnTimeErrorFree + $logGraphicsOnTimeCredited;
        $combinedGraphicsDisplayRequested = $reqTotal > 0 ? ($reqTotal + $logGraphicsRequested) : $logGraphicsRequested;
        $combinedGraphicsDisplayOnTime = $reqOnTimeErrorFree + $logGraphicsOnTimeRaw;

        $graphicsScored = $combinedGraphicsScorable > 0;
        $graphicsRatio = $graphicsScored ? min(1.0, $combinedGraphicsOnTime / $combinedGraphicsScorable) : null;
        $graphicsPct = $graphicsRatio !== null ? round($graphicsRatio * 100.0, 1) : null;
        $graphicsPoints = $graphicsRatio !== null ? round($graphicsRatio * self::EDITOR_WEIGHT_GRAPHICS, 2) : null;
        $graphicsPassing = $graphicsScored && $graphicsPct >= self::PASSING_THRESHOLD_PCT;

        // ---------------------------------------------------------------------
        // Editor Pillar 3 — Asset Management: Friday Drive Audits (20% Weight)
        // ---------------------------------------------------------------------
        $driveAudits = Schema::hasTable('social_media_drive_audits')
            ? $scopeEditor(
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
        $drivePoints = $driveRatio !== null ? round($driveRatio * self::EDITOR_WEIGHT_ASSETS, 2) : null;
        $drivePassing = $driveScored && $drivePct >= self::PASSING_THRESHOLD_PCT;

        $pillars = [
            'calendar_execution' => [
                'key' => 'calendar_execution',
                'number' => 1,
                'title' => 'Weekly Content Calendar',
                'short_title' => 'Calendar',
                'weight' => self::EDITOR_WEIGHT_CALENDAR,
                'scored' => $calendarScored,
                'pct' => $calendarPct,
                'points' => $calendarPoints,
                'passing' => $calendarPassing,
                'source' => $calendarSource,
                'planned_count' => $calendarTotalPlanned,
                'posted_count' => $calendarPostedRaw,
                'posted_on_time_count' => $calendarPostedRaw,
                'calendar_reels' => $calReelsPublished,
                'calendar_stories' => $calStoriesPublished,
                'offer_stories_compliant_days' => $offerStoriesCompliantDays,
                'platforms' => $platformContentBreakdown,
            ],
            'graphic_posts' => [
                'key' => 'graphic_posts',
                'number' => 2,
                'title' => 'Graphic Posts On-Time & Zero-Error',
                'short_title' => 'Graphic Posts',
                'weight' => self::EDITOR_WEIGHT_GRAPHICS,
                'scored' => $graphicsScored,
                'pct' => $graphicsPct,
                'points' => $graphicsPoints,
                'passing' => $graphicsPassing,
                'on_time_error_free' => $combinedGraphicsOnTime,
                'total_due_or_completed' => $combinedGraphicsScorable,
                'graphics_requested' => $combinedGraphicsDisplayRequested,
                'graphics_on_time' => $combinedGraphicsDisplayOnTime,
                'graphics_accuracy_pct' => $graphicsPct,
                'graphic_posts_crm_uploaded' => $graphicPostsCrmUploaded,
                'graphic_requests_total' => $reqTotal,
                'graphic_requests_completed' => $reqCompleted,
                'graphic_requests_pending' => $reqPending,
                'graphic_requests_overdue' => $reqOverdue,
                'graphic_requests_on_time_error_free' => $reqOnTimeErrorFree,
                'graphic_requests_scorable' => $reqScorableTotal,
                'graphic_requests_crm_uploaded' => $reqCrmUploaded,
            ],
            'drive_audits' => [
                'key' => 'drive_audits',
                'number' => 3,
                'title' => 'Asset Management (Drive Audits)',
                'short_title' => 'Asset Management',
                'weight' => self::EDITOR_WEIGHT_ASSETS,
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
        ];

        $summary = $this->aggregateWeightedPillars($pillars);
        $hasAnyActivity = $calendarScored || $graphicsScored || $driveScored || $reqTotal > 0;

        return array_merge($summary, [
            'role_key' => 'social_media_editor',
            'role_label' => 'Social Media Editor',
            'month_key' => $cleanMonth,
            'month_label' => $monthStart->format('F Y'),
            'is_current_month' => $isCurrentMonth,
            'specialist_id' => $editor?->id,
            'specialist_name' => $editor?->name ?? 'Unassigned',
            'specialist_email' => $editor?->email,
            'is_assigned' => $editor !== null,
            'setting' => $setting,
            'employment_stage' => $setting->employment_stage,
            'employment_stage_label' => $setting->stageLabel(),
            'has_any_activity' => $hasAnyActivity,
            'pillars' => $pillars,
            'records' => [
                'drive_audits' => $driveAudits,
                'content_logs' => $contentLogs,
                'graphic_requests' => $graphicRequests,
            ],
        ]);
    }

    /**
     * Compute the 100-Point Social Media Agent KPI Scorecard (45% Inbound Queries + 30% Influencers + 25% DM SLA).
     *
     * @return array<string, mixed>
     */
    public function buildAgentScorecard(string $monthKey, ?User $agent = null): array
    {
        $cleanMonth = $this->normalizeMonthKey($monthKey);
        $monthStart = Carbon::createFromFormat('Y-m-d', $cleanMonth . '-01', 'Asia/Qatar')->startOfMonth()->startOfDay();
        $monthEnd = $monthStart->copy()->endOfMonth()->endOfDay();
        $nowQatar = now('Asia/Qatar');
        $isCurrentMonth = $cleanMonth === $nowQatar->format('Y-m');

        $agentId = $agent?->id;
        $setting = SocialMediaKpiSetting::resolveEffective($cleanMonth, $agentId);

        $scopeAgent = static function ($query) use ($agentId) {
            if ($agentId !== null) {
                $query->where(function ($q) use ($agentId) {
                    $q->where('specialist_id', $agentId)
                        ->orWhereNull('specialist_id');
                });
            }

            return $query;
        };

        // ---------------------------------------------------------------------
        // Agent Pillar 1 — Qualified Inbound Queries (45% Weight, Auto-Synced CRM Leads)
        // ---------------------------------------------------------------------
        $inboundLeads = collect();
        if (Schema::hasTable('leads') && Schema::hasColumn('leads', 'source')) {
            $broadStart = $monthStart->copy()->subDay()->startOfDay();
            $broadEnd = $monthEnd->copy()->addDay()->endOfDay();

            $inboundLeads = Lead::query()
                ->with(['customer:id,name,phone', 'agent:id,name', 'loggedBy:id,name', 'appointment:id,status'])
                ->organicSocial()
                ->whereBetween('created_at', [$broadStart, $broadEnd])
                ->orderBy('created_at', 'asc')
                ->orderBy('id', 'asc')
                ->get()
                ->filter(static function (Lead $lead) use ($cleanMonth): bool {
                    if (!$lead->created_at) {
                        return false;
                    }

                    return $lead->created_at->copy()->timezone('Asia/Qatar')->format('Y-m') === $cleanMonth;
                })
                ->values();
        }

        $inboundTotal = 0;
        $inboundPendingCount = 0;
        $inboundDisqualifiedCount = 0;
        $inboundBookedCount = 0;
        $inboundDuplicateCount = 0;

        $inboundByPlatform = [
            'instagram' => ['clicks' => 0, 'handoffs' => 0, 'total' => 0],
            'tiktok' => ['clicks' => 0, 'handoffs' => 0, 'total' => 0],
            'facebook' => ['clicks' => 0, 'handoffs' => 0, 'total' => 0],
        ];

        $seenQualifiedPhones = [];
        $seenAnyOrganicPhones = [];
        $seenBookedPhones = [];

        foreach ($inboundLeads as $lead) {
            $normPhone = $lead->canonicalNormalizedPhone();
            $qualStatus = $lead->inbound_qualification_status ?: Lead::INBOUND_QUAL_PENDING;
            $plat = $lead->organicPlatformKey() ?: 'instagram';
            if (!isset($inboundByPlatform[$plat])) {
                $inboundByPlatform[$plat] = ['clicks' => 0, 'handoffs' => 0, 'total' => 0];
            }

            $isRepeatPhone = ($normPhone !== '' && isset($seenAnyOrganicPhones[$normPhone]));
            if ($normPhone !== '') {
                $seenAnyOrganicPhones[$normPhone] = true;
            }

            $countsForKpi = false;
            $isDuplicateQualified = false;

            if ($qualStatus === Lead::INBOUND_QUAL_QUALIFIED) {
                if ($normPhone === '' || !isset($seenQualifiedPhones[$normPhone])) {
                    $countsForKpi = true;
                    if ($normPhone !== '') {
                        $seenQualifiedPhones[$normPhone] = true;
                    }
                    $inboundTotal++;
                    $inboundByPlatform[$plat]['handoffs']++;
                    $inboundByPlatform[$plat]['total']++;
                } else {
                    $isDuplicateQualified = true;
                    $inboundDuplicateCount++;
                }
            } elseif ($qualStatus === Lead::INBOUND_QUAL_DISQUALIFIED) {
                $inboundDisqualifiedCount++;
            } else {
                $inboundPendingCount++;
            }

            if ($lead->isBookedConversion()) {
                $bookedKey = $normPhone !== '' ? $normPhone : ('lead_' . $lead->id);
                if (!isset($seenBookedPhones[$bookedKey])) {
                    $seenBookedPhones[$bookedKey] = true;
                    $inboundBookedCount++;
                }
            }

            $lead->setAttribute('is_duplicate_phone', $isDuplicateQualified || $isRepeatPhone);
            $lead->setAttribute('counts_for_kpi5', $countsForKpi);
        }

        $inboundLogs = $inboundLeads->reverse()->values();
        $inboundBookedConversionPct = $inboundTotal > 0
            ? min(100.0, round(($inboundBookedCount / $inboundTotal) * 100.0, 1))
            : 0.0;

        $inboundTarget = $setting->inbound_queries_target;
        $isBaselineMode = (bool) $setting->is_baseline_month || $inboundTarget === null || $inboundTarget <= 0;

        if ($isBaselineMode) {
            $inboundScored = false;
            $inboundPct = null;
            $inboundPoints = null;
            $inboundPassing = true;
        } else {
            $inboundScored = true;
            $inboundRatio = min(1.0, $inboundTotal / max(1, (int) $inboundTarget));
            $inboundPct = round($inboundRatio * 100.0, 1);
            $inboundPoints = round($inboundRatio * self::AGENT_WEIGHT_INBOUND_QUERIES, 2);
            $inboundPassing = $inboundPct >= self::PASSING_THRESHOLD_PCT;
        }

        // ---------------------------------------------------------------------
        // Agent Pillar 2 — Influencer Collaborations (30% Weight, Per-Branch Cap)
        // ---------------------------------------------------------------------
        $influencers = Schema::hasTable('social_media_influencer_collabs')
            ? $scopeAgent(
                SocialMediaInfluencerCollab::with(['approver:id,name', 'specialist:id,name', 'creator:id,name'])
                    ->where('month_key', $cleanMonth)
            )
                ->orderByDesc('visit_date')
                ->orderByDesc('id')
                ->get()
            : collect();

        $branchTarget = max(1, (int) ($setting->influencers_per_branch_target ?? SocialMediaInfluencerCollab::BRANCH_MONTHLY_TARGET));
        $totalInfTarget = $branchTarget * 2;

        $oaCollabs = $influencers->where('branch', 'old_airport')->values();
        $wkCollabs = $influencers->where('branch', 'wakrah')->values();
        $oaQualified = $oaCollabs->filter(fn (SocialMediaInfluencerCollab $c) => $c->is_qualified)->count();
        $wkQualified = $wkCollabs->filter(fn (SocialMediaInfluencerCollab $c) => $c->is_qualified)->count();

        $oaCapped = min($oaQualified, $branchTarget);
        $wkCapped = min($wkQualified, $branchTarget);
        $qualifiedCapped = $oaCapped + $wkCapped;
        $qualifiedRaw = $oaQualified + $wkQualified;

        // ---------------------------------------------------------------------
        // Agent Pillar 3 — DM & Comment Management SLA (25% Weight)
        // ---------------------------------------------------------------------
        $dmChecks = Schema::hasTable('social_media_dm_spot_checks')
            ? $scopeAgent(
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
        $dmPoints = $dmRatio !== null ? round($dmRatio * self::AGENT_WEIGHT_DM_SLA, 2) : null;
        $dmPassing = $dmScored && $dmPct >= self::PASSING_THRESHOLD_PCT;

        $hasAnyActivity = $dmTotal > 0
            || $influencers->isNotEmpty()
            || $inboundLogs->isNotEmpty()
            || (!$isBaselineMode && $inboundTarget > 0);

        $influencerScored = $influencers->isNotEmpty() || $hasAnyActivity;
        $influencerRatio = $totalInfTarget > 0 ? ($qualifiedCapped / $totalInfTarget) : 0.0;
        $influencerPct = round($influencerRatio * 100.0, 1);
        $influencerPoints = round($influencerRatio * self::AGENT_WEIGHT_INFLUENCERS, 2);
        $influencerPassing = $qualifiedCapped >= $totalInfTarget;

        $pillars = [
            'inbound_queries' => [
                'key' => 'inbound_queries',
                'number' => 1,
                'title' => 'Qualified Inbound Queries',
                'short_title' => 'Inbound Queries',
                'weight' => self::AGENT_WEIGHT_INBOUND_QUERIES,
                'scored' => $inboundScored,
                'is_baseline' => $isBaselineMode,
                'pct' => $inboundPct,
                'points' => $inboundPoints,
                'passing' => $inboundPassing,
                'target' => $inboundTarget,
                'whatsapp_link_clicks' => 0,
                'dm_handoffs' => $inboundTotal,
                'total_qualified' => $inboundTotal,
                'pending_count' => $inboundPendingCount,
                'disqualified_count' => $inboundDisqualifiedCount,
                'total_organic_leads' => $inboundLogs->count(),
                'booked_count' => $inboundBookedCount,
                'booked_conversion_pct' => $inboundBookedConversionPct,
                'duplicate_count' => $inboundDuplicateCount,
                'platforms' => $inboundByPlatform,
            ],
            'influencers' => [
                'key' => 'influencers',
                'number' => 2,
                'title' => 'Influencer Collaborations',
                'short_title' => 'Influencers',
                'weight' => self::AGENT_WEIGHT_INFLUENCERS,
                'scored' => $influencerScored,
                'pct' => $influencerScored ? $influencerPct : null,
                'points' => $influencerScored ? $influencerPoints : null,
                'passing' => $influencerScored && $influencerPassing,
                'total_logged' => $influencers->count(),
                'old_airport_total' => $oaCollabs->count(),
                'old_airport_qualified' => $oaQualified,
                'old_airport_capped' => $oaCapped,
                'old_airport_target' => $branchTarget,
                'wakrah_total' => $wkCollabs->count(),
                'wakrah_qualified' => $wkQualified,
                'wakrah_capped' => $wkCapped,
                'wakrah_target' => $branchTarget,
                'branch_target' => $branchTarget,
                'qualified_raw' => $qualifiedRaw,
                'qualified_capped' => $qualifiedCapped,
                'total_target' => $totalInfTarget,
            ],
            'dm_management' => [
                'key' => 'dm_management',
                'number' => 3,
                'title' => 'DM & Comment Management',
                'short_title' => 'DM SLA',
                'weight' => self::AGENT_WEIGHT_DM_SLA,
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
        ];

        $summary = $this->aggregateWeightedPillars($pillars);

        return array_merge($summary, [
            'role_key' => 'social_media_agent',
            'role_label' => 'Social Media Agent',
            'month_key' => $cleanMonth,
            'month_label' => $monthStart->format('F Y'),
            'is_current_month' => $isCurrentMonth,
            'specialist_id' => $agent?->id,
            'specialist_name' => $agent?->name ?? 'Unassigned',
            'specialist_email' => $agent?->email,
            'is_assigned' => $agent !== null,
            'setting' => $setting,
            'employment_stage' => $setting->employment_stage,
            'employment_stage_label' => $setting->stageLabel(),
            'is_baseline_month' => $isBaselineMode,
            'has_any_activity' => $hasAnyActivity,
            'pillars' => $pillars,
            'records' => [
                'dm_checks' => $dmChecks,
                'influencers' => $influencers,
                'inbound_queries' => $inboundLogs,
            ],
        ]);
    }

    /**
     * Unified workspace snapshot for `/marketing/content` & sub-modules, bundling both
     * the 100-point Editor Scorecard and 100-point Agent Scorecard cleanly.
     *
     * @return array<string, mixed>
     */
    public function buildForMonth(string $monthKey, ?User $specialist = null, ?User $agentOverride = null): array
    {
        $editorUser = null;
        $agentUser = $agentOverride;

        if ($specialist !== null) {
            if ($specialist->isSocialMediaEditor()) {
                $editorUser = $specialist;
            } elseif ($specialist->isSocialMediaAgent()) {
                $agentUser = $specialist;
            } else {
                // Legacy social_media_specialist or generic scope
                $editorUser = $specialist;
                $agentUser = $agentUser ?? $specialist;
            }
        }

        $editorScorecard = $this->buildEditorScorecard($monthKey, $editorUser);
        $agentScorecard = $this->buildAgentScorecard($monthKey, $agentUser);

        $primary = ($specialist !== null && $specialist->isSocialMediaAgent())
            ? $agentScorecard
            : $editorScorecard;

        $pCal = $editorScorecard['pillars']['calendar_execution'];
        $pGfx = $editorScorecard['pillars']['graphic_posts'];
        $pDrive = $editorScorecard['pillars']['drive_audits'];
        $pInbound = $agentScorecard['pillars']['inbound_queries'];
        $pInf = $agentScorecard['pillars']['influencers'];
        $pDm = $agentScorecard['pillars']['dm_management'];

        // Unified `content_execution` view payload kept for Content Hub & Graphic Posts Blade templates
        $contentExecutionPayload = array_merge($pGfx, [
            'key' => 'content_execution',
            'planned_count' => $pCal['planned_count'],
            'posted_on_time_count' => $pCal['posted_on_time_count'],
            'plan_exec_pct' => $pCal['pct'],
            'offer_stories_compliant_days' => $pCal['offer_stories_compliant_days'],
            'calendar_reels' => $pCal['calendar_reels'],
            'calendar_stories' => $pCal['calendar_stories'],
            'platforms' => $pCal['platforms'],
        ]);

        return [
            'month_key' => $editorScorecard['month_key'],
            'month_label' => $editorScorecard['month_label'],
            'is_current_month' => $editorScorecard['is_current_month'],
            'specialist_id' => $primary['specialist_id'],
            'specialist_name' => $primary['specialist_name'],
            'specialist_email' => $primary['specialist_email'],
            'role_key' => $primary['role_key'],
            'role_label' => $primary['role_label'],
            'setting' => $agentScorecard['setting'] ?? $editorScorecard['setting'],
            'employment_stage' => $primary['employment_stage'],
            'employment_stage_label' => $primary['employment_stage_label'],
            'is_baseline_month' => $agentScorecard['is_baseline_month'],
            'has_any_activity' => $editorScorecard['has_any_activity'] || $agentScorecard['has_any_activity'],
            'active_weight' => $primary['active_weight'],
            'total_weight' => self::TOTAL_WEIGHT,
            'earned_raw_points' => $primary['earned_raw_points'],
            'overall_score' => $primary['overall_score'],
            'overall_score_pct' => $primary['overall_score_pct'],
            'band' => $primary['band'],
            'scored_pillars_count' => $primary['scored_pillars_count'],
            'passing_kpis_count' => $primary['passing_kpis_count'],
            'total_kpis_count' => $primary['total_kpis_count'],
            'editor_scorecard' => $editorScorecard,
            'agent_scorecard' => $agentScorecard,
            'pillars' => [
                'drive_audits' => $pDrive,
                'calendar_execution' => $pCal,
                'graphic_posts' => $pGfx,
                'content_execution' => $contentExecutionPayload,
                'dm_management' => $pDm,
                'influencers' => $pInf,
                'inbound_queries' => $pInbound,
            ],
            'records' => [
                'drive_audits' => $editorScorecard['records']['drive_audits'],
                'content_logs' => $editorScorecard['records']['content_logs'],
                'graphic_requests' => $editorScorecard['records']['graphic_requests'],
                'dm_checks' => $agentScorecard['records']['dm_checks'],
                'influencers' => $agentScorecard['records']['influencers'],
                'inbound_queries' => $agentScorecard['records']['inbound_queries'],
            ],
        ];
    }

    /**
     * Normalize earned points across active pillar weights cleanly (zero division errors).
     *
     * @param  array<string, array<string, mixed>>  $pillars
     * @return array<string, mixed>
     */
    private function aggregateWeightedPillars(array $pillars): array
    {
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

        return [
            'active_weight' => $activeWeight,
            'total_weight' => self::TOTAL_WEIGHT,
            'earned_raw_points' => $earnedRawPoints,
            'overall_score' => $overallScore,
            'overall_score_pct' => $overallScore,
            'band' => self::gradeBand($overallScore),
            'scored_pillars_count' => $scoredPillarsCount,
            'passing_kpis_count' => $passingPillarsCount,
            'total_kpis_count' => max(1, $scoredPillarsCount),
        ];
    }

    private function normalizeMonthKey(string $monthKey): string
    {
        return preg_match('/^\d{4}-\d{2}$/', $monthKey)
            ? $monthKey
            : now('Asia/Qatar')->format('Y-m');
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
