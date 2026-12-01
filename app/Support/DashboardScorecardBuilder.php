<?php

namespace App\Support;

use App\Models\AdLeadEntry;
use App\Models\Appointment;
use App\Models\BranchEvaluation;
use App\Models\KpiChatEvaluation;
use App\Models\KpiStaffEvaluation;
use App\Models\Lead;
use App\Models\LegalTask;
use App\Models\OpsActionItem;
use App\Models\SocialContentPlan;
use App\Models\SocialLateReplyLog;
use App\Models\Staff;
use App\Models\User;
use Carbon\CarbonPeriod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

class DashboardScorecardBuilder
{
    public const AGENT_DAILY_BOOKING_QUOTA = 13;
    public const LADEN_DAILY_BOOKING_QUOTA = 26;
    public const CHAT_QA_TARGET_PCT = 85.0;
    public const LEAD_CONVERSION_TARGET_PCT = 30.0;
    public const AD_CONVERSION_TARGET_PCT = 20.0;
    public const BRANCH_AD_MONTHLY_TARGET_QAR = 15000.0;
    public const COMBINED_AD_MONTHLY_TARGET_QAR = 30000.0;
    public const BRANCH_AUDIT_TARGET_PCT = 85.0;

    private Carbon $from;
    private Carbon $to;
    private ?User $viewer;

    public function __construct(Carbon $from, Carbon $to, ?User $viewer = null)
    {
        $this->from = $from->copy()->startOfDay();
        $this->to = $to->copy()->endOfDay();
        $this->viewer = $viewer;
    }

    /**
     * Build all 8 tracked staff Split Scorecards, each standardized to strictly 3 KPIs,
     * enforcing the Primary Output Gate, bottleneck-first auto-sorting, and non-admin viewer self-pinning.
     *
     * @return array<int, array<string, mixed>>
     */
    public function build(): array
    {
        $periodDays = max(1, (int) $this->from->copy()->startOfDay()->diffInDays($this->to->copy()->startOfDay()) + 1);
        $daysInMonth = max(1, (int) $this->from->daysInMonth);
        $nowQatar = now('Asia/Qatar');
        $isCurrentPeriod = $this->to->toDateString() >= $nowQatar->toDateString()
            && $this->from->toDateString() <= $nowQatar->toDateString();
        $referenceDate = $isCurrentPeriod ? $nowQatar : $this->to->copy();

        $sanaMetrics = $this->computeSanaMetrics($periodDays, $isCurrentPeriod);

        $oaManagerName = $this->resolveBranchManagerName('old_airport', 'Ahana');
        $wkManagerName = $this->resolveBranchManagerName('wakrah', 'Rhea');

        $socialMediaService = app(SocialMediaKpiScoreService::class);
        $activeSmEditors = $socialMediaService->activeEditors();
        $activeSmAgents = $socialMediaService->activeAgents();
        $activeSmLegacy = $socialMediaService->activeLegacySpecialists();

        $cards = [
            $this->buildAyanCard($periodDays, $daysInMonth),
        ];

        if ($activeSmEditors->isNotEmpty() || $activeSmAgents->isNotEmpty() || $activeSmLegacy->isNotEmpty()) {
            $monthKey = $this->from->format('Y-m');
            foreach ($activeSmEditors as $edUser) {
                $cards[] = $this->buildSocialMediaEditorCard(
                    $socialMediaService->buildEditorScorecard($monthKey, $edUser),
                    $edUser,
                    'sm_editor_' . $edUser->id
                );
            }
            foreach ($activeSmLegacy as $legUser) {
                $cards[] = $this->buildSocialMediaEditorCard(
                    $socialMediaService->buildEditorScorecard($monthKey, $legUser),
                    $legUser,
                    'sm_editor_' . $legUser->id
                );
            }
            foreach ($activeSmAgents as $agUser) {
                $cards[] = $this->buildSocialMediaAgentCard(
                    $socialMediaService->buildAgentScorecard($monthKey, $agUser),
                    $agUser,
                    'sm_agent_' . $agUser->id
                );
            }
        } else {
            $cards[] = $this->buildSanaCard($sanaMetrics);
        }

        $cards = array_merge($cards, [
            $this->buildChatAgentCard('zoya', 'Zoya', 'Chat Agent', $periodDays, $referenceDate),
            $this->buildChatAgentCard('areeba', 'Areeba', 'Chat Agent', $periodDays, $referenceDate),
            $this->buildLadenCard($periodDays, $referenceDate),
            $this->buildBranchManagerCard(
                'ahana',
                $oaManagerName,
                'Old Airport',
                'old_airport',
                $periodDays,
                $daysInMonth,
                $isCurrentPeriod
            ),
            $this->buildBranchManagerCard(
                'rhea',
                $wkManagerName,
                'Al Wakrah',
                'wakrah',
                $periodDays,
                $daysInMonth,
                $isCurrentPeriod
            ),
            $this->buildArbabCard(),
        ]);

        foreach ($this->buildLegalTeamCards($referenceDate) as $legalCard) {
            $cards[] = $legalCard;
        }

        usort($cards, function (array $a, array $b): int {
            if ($a['is_self'] !== $b['is_self']) {
                return $a['is_self'] ? -1 : 1;
            }

            if ($a['status_rank'] !== $b['status_rank']) {
                return $a['status_rank'] <=> $b['status_rank'];
            }

            if ($a['overall_pct'] !== $b['overall_pct']) {
                return $a['overall_pct'] <=> $b['overall_pct'];
            }

            if ($a['primary_pct'] !== $b['primary_pct']) {
                return $a['primary_pct'] <=> $b['primary_pct'];
            }

            return strcmp($a['name'], $b['name']);
        });

        return array_values($cards);
    }

    /**
     * Format a single thin-line KPI item with muted Red (<50%), Amber (50-84.9%), Green (85%+) thresholds.
     *
     * @return array<string, mixed>
     */
    private function makeKpiBar(
        string $label,
        string $valueLabel,
        float $pct,
        bool $isPrimary = false,
        ?bool $explicitPassing = null,
        ?string $tooltip = null
    ): array {
        $clampedPct = max(0.0, min(100.0, round($pct, 1)));
        $color = match (true) {
            $clampedPct >= 85.0 => 'green',
            $clampedPct >= 50.0 => 'amber',
            default => 'red',
        };

        return [
            'label' => $label,
            'value_label' => $valueLabel,
            'pct' => $clampedPct,
            'color' => $color,
            'passing' => $explicitPassing ?? ($clampedPct >= 85.0),
            'is_primary' => $isPrimary,
            'tooltip' => $tooltip,
        ];
    }

    /**
     * Finalize a Split Scorecard with weighted overall %, rounded whole-number display,
     * Primary Output Gate, and viewer matching.
     *
     * @param  array<int, array<string, mixed>>  $kpis
     * @return array<string, mixed>
     */
    private function finalizeCard(
        string $key,
        string $name,
        string $role,
        string $url,
        array $kpis
    ): array {
        $primaryPct = (float) ($kpis[0]['pct'] ?? 0.0);
        $secondaryKpis = array_slice($kpis, 1);

        if (!empty($secondaryKpis)) {
            $secondaryAvg = array_sum(array_map(fn (array $k) => (float) $k['pct'], $secondaryKpis)) / count($secondaryKpis);
            $overallPct = round(($primaryPct * 0.5) + ($secondaryAvg * 0.5), 1);
        } else {
            $overallPct = round($primaryPct, 1);
        }

        // Primary Output Gate: if #1 output KPI is < 50% of pace/target, NEVER allow 'On Target' (green)
        if ($primaryPct < 50.0) {
            if ($primaryPct < 25.0 || $overallPct < 60.0) {
                $status = 'Off Track';
                $statusColor = 'red';
                $statusRank = 0;
            } else {
                $status = 'At Risk';
                $statusColor = 'amber';
                $statusRank = 1;
            }
        } else {
            if ($overallPct >= 85.0) {
                $status = 'On Target';
                $statusColor = 'green';
                $statusRank = 2;
            } elseif ($overallPct >= 50.0) {
                $status = 'At Risk';
                $statusColor = 'amber';
                $statusRank = 1;
            } else {
                $status = 'Off Track';
                $statusColor = 'red';
                $statusRank = 0;
            }
        }

        $passingCount = count(array_filter($kpis, fn (array $k) => !empty($k['passing'])));
        $totalKpis = count($kpis);

        return [
            'key' => $key,
            'name' => $name,
            'role' => $role,
            'url' => $url,
            'kpis' => $kpis,
            'passing_count' => $passingCount,
            'total_kpis' => $totalKpis,
            'primary_pct' => $primaryPct,
            'overall_pct' => $overallPct,
            'overall_rounded' => (int) round($overallPct),
            'status' => $status,
            'status_color' => $statusColor,
            'status_rank' => $statusRank,
            'is_self' => $this->isViewerSelf($key),
        ];
    }

    private function resolveKpiUrl(string $routeName, array $params = []): string
    {
        if ($this->viewer && !$this->viewer->isAdmin() && !$this->viewer->canView('kpis')) {
            return '#';
        }

        return route($routeName, $params);
    }

    private function resolveOpsUrl(): string
    {
        if (!$this->viewer || $this->viewer->isAdmin() || $this->viewer->canView('staff')) {
            return route('staff.ops-tracker.index');
        }

        if ($this->viewer->canView('kpis')) {
            return route('kpi.operations');
        }

        return '#';
    }

    private function formatCompactQarTarget(float $amount): string
    {
        if ($amount >= 1000) {
            $k = round($amount / 1000, 1);

            return (floor($k) == $k ? (string) (int) $k : (string) $k) . 'k';
        }

        return number_format($amount, 0);
    }

    private function isViewerSelf(string $key): bool
    {
        if (!$this->viewer || $this->viewer->isAdmin()) {
            return false;
        }

        $cleanKey = strtolower(trim($key));
        $viewerName = strtolower(trim((string) $this->viewer->name));
        $emailLocal = strtolower(trim(explode('@', (string) $this->viewer->email)[0] ?? ''));

        if ($viewerName !== '' && preg_match('/\b' . preg_quote($cleanKey, '/') . '\b/i', $viewerName)) {
            return true;
        }

        return $emailLocal !== '' && ($emailLocal === $cleanKey || str_starts_with($emailLocal, $cleanKey));
    }

    /**
     * @return array<string, mixed>
     */
    private function computeSanaMetrics(int $periodDays, bool $isCurrentPeriod): array
    {
        $minDateStr = $this->from->toDateString();
        $maxDateStr = $this->to->toDateString();
        $firstMondayStr = $this->from->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
        $lastMondayStr = $this->to->copy()->startOfWeek(Carbon::MONDAY)->toDateString();

        $inRangePlans = SocialContentPlan::query()
            ->whereDate('week_start_date', '>=', $firstMondayStr)
            ->whereDate('week_start_date', '<=', $lastMondayStr)
            ->get()
            ->filter(function (SocialContentPlan $plan) use ($minDateStr, $maxDateStr): bool {
                $exact = $plan->exactDate()->toDateString();

                return $exact >= $minDateStr && $exact <= $maxDateStr;
            })
            ->values();

        $publishedReels = $inRangePlans
            ->filter(fn (SocialContentPlan $p) => $p->is_reel_posted && !$p->is_reel_skipped)
            ->count();
        $publishedStories = $inRangePlans->where('are_stories_posted', true)->count();

        $lateReplyLogsCount = Schema::hasTable('social_late_reply_logs')
            ? SocialLateReplyLog::query()->whereBetween('incident_at', [$this->from, $this->to])->count()
            : 0;
        $legacyLateReplies = (int) $inRangePlans->sum('late_replies_count');
        $lateRepliesCount = $lateReplyLogsCount + $legacyLateReplies;

        $hasActivity = $lateReplyLogsCount > 0
            || $publishedReels > 0
            || $publishedStories > 0
            || $legacyLateReplies > 0
            || $inRangePlans->contains(
                fn (SocialContentPlan $p) => filled($p->reel_content) || filled($p->stories_content) || filled($p->reel_link)
            );

        $completedDays = $isCurrentPeriod ? max(0, $periodDays - 1) : $periodDays;

        if ($completedDays === 0) {
            $reelsTarget = 1;
            $storiesTarget = 1;
            $reelsPct = $hasActivity ? 100.0 : 0.0;
            $storiesPct = $hasActivity ? 100.0 : 0.0;
        } else {
            $storiesTarget = max(1, $completedDays);
            $reelsTarget = max(1, (int) floor(($completedDays * SocialContentPlan::WEEKLY_REEL_TARGET) / 7));
            $reelsPct = $hasActivity ? min(100.0, round(($publishedReels / $reelsTarget) * 100, 1)) : 0.0;
            $storiesPct = $hasActivity ? min(100.0, round(($publishedStories / $storiesTarget) * 100, 1)) : 0.0;
        }

        $replySlaPct = ($hasActivity && $lateRepliesCount === 0) ? 100.0 : 0.0;
        $compositePct = round(($reelsPct * 0.5) + ((($storiesPct + $replySlaPct) / 2) * 0.5), 1);

        return [
            'has_activity' => $hasActivity,
            'published_reels' => $publishedReels,
            'reels_target' => $reelsTarget,
            'reels_pct' => $reelsPct,
            'published_stories' => $publishedStories,
            'stories_target' => $storiesTarget,
            'stories_pct' => $storiesPct,
            'late_replies' => $lateRepliesCount,
            'reply_sla_pct' => $replySlaPct,
            'composite_pct' => $compositePct,
        ];
    }

    /**
     * Build a live Home Dashboard Split Scorecard card for an active `social_media_editor`
     * (45% Calendar + 35% Graphic Posts + 20% Asset Management = 100%).
     *
     * @param  array<string, mixed>  $sm
     * @return array<string, mixed>
     */
    private function buildSocialMediaEditorCard(array $sm, User $editor, string $key): array
    {
        $pCal = $sm['pillars']['calendar_execution'] ?? [];
        $pGfx = $sm['pillars']['graphic_posts'] ?? [];
        $pDrive = $sm['pillars']['drive_audits'] ?? [];

        $calPct = !empty($pCal['scored']) ? (float) $pCal['pct'] : 0.0;
        $gfxPct = !empty($pGfx['scored']) ? (float) $pGfx['pct'] : 0.0;
        $drivePct = !empty($pDrive['scored']) ? (float) $pDrive['pct'] : 0.0;

        $kpis = [
            $this->makeKpiBar(
                'Content Calendar',
                !empty($pCal['scored']) ? (((int) round($calPct)) . '%') : '—',
                $calPct,
                true
            ),
            $this->makeKpiBar(
                'Graphic Posts',
                !empty($pGfx['scored']) ? (((int) round($gfxPct)) . '%') : '—',
                $gfxPct
            ),
            $this->makeKpiBar(
                'Asset Audits',
                !empty($pDrive['scored']) ? (((int) round($drivePct)) . '%') : '—',
                $drivePct
            ),
        ];

        return $this->finalizeSocialMediaRoleCard($sm, $editor, $key, 'Social Media Editor', $kpis);
    }

    /**
     * Build a live Home Dashboard Split Scorecard card for an active `social_media_agent`
     * (45% Inbound Queries + 30% Influencers + 25% DM SLA = 100%).
     *
     * @param  array<string, mixed>  $sm
     * @return array<string, mixed>
     */
    private function buildSocialMediaAgentCard(array $sm, User $agent, string $key): array
    {
        $pInbound = $sm['pillars']['inbound_queries'] ?? [];
        $pInf = $sm['pillars']['influencers'] ?? [];
        $pDm = $sm['pillars']['dm_management'] ?? [];

        $isBaseline = !empty($pInbound['is_baseline']);
        $infPct = !empty($pInf['scored']) ? (float) $pInf['pct'] : 0.0;
        $infTotalTarget = max(2, (int) ($pInf['total_target'] ?? 4));
        $dmPct = !empty($pDm['scored']) ? (float) $pDm['pct'] : 0.0;

        $kpis = [
            $isBaseline
                ? $this->makeKpiBar(
                    'Inbound Queries',
                    number_format((int) ($pInbound['total_qualified'] ?? 0)) . ' (Baseline)',
                    ((int) ($pInbound['total_qualified'] ?? 0)) > 0 ? 100.0 : 0.0,
                    true
                )
                : $this->makeKpiBar(
                    'Inbound Queries',
                    number_format((int) ($pInbound['total_qualified'] ?? 0)) . ' / ' . number_format((int) ($pInbound['target'] ?? 0)),
                    (float) ($pInbound['pct'] ?? 0.0),
                    true
                ),
            $this->makeKpiBar(
                'Influencers',
                ($pInf['qualified_capped'] ?? 0) . ' / ' . $infTotalTarget,
                $infPct
            ),
            $this->makeKpiBar(
                'DM & Comment SLA',
                !empty($pDm['scored']) ? (((int) round($dmPct)) . '%') : '—',
                $dmPct
            ),
        ];

        return $this->finalizeSocialMediaRoleCard($sm, $agent, $key, 'Social Media Agent', $kpis);
    }

    /**
     * @param  array<string, mixed>  $sm
     * @param  list<array<string, mixed>>  $kpis
     * @return array<string, mixed>
     */
    private function finalizeSocialMediaRoleCard(array $sm, User $member, string $key, string $roleLabel, array $kpis): array
    {
        $canOpenSm = !$this->viewer
            || $this->viewer->isAdmin()
            || in_array(
                strtolower(trim((string) $this->viewer->role)),
                ['ops_lead', 'social_media_editor', 'social_media_agent', 'social_media_specialist', 'marketing_specialist'],
                true
            );

        $url = $canOpenSm
            ? route('kpi.social-media.index', ['month' => $sm['month_key'], 'specialist' => $member->id])
            : '#';

        $card = $this->finalizeCard(
            $key,
            $member->name,
            $roleLabel,
            $url,
            $kpis
        );

        // Sync Home Dashboard overall score & status band directly with the 100-point scorecard
        $overall = (float) ($sm['overall_score'] ?? 0.0);
        $band = $sm['band'] ?? SocialMediaKpiScoreService::gradeBand($overall);
        $card['overall_pct'] = $overall;
        $card['overall_rounded'] = (int) round($overall);
        $card['status'] = $band['label'];
        $card['status_color'] = match ($band['tone']) {
            'emerald' => 'green',
            'amber' => 'amber',
            default => 'red',
        };
        $card['status_rank'] = match ($band['tone']) {
            'emerald' => 2,
            'amber' => 1,
            default => 0,
        };
        $card['is_self'] = $this->viewer !== null && !$this->viewer->isAdmin() && (int) $this->viewer->id === (int) $member->id;

        return $card;
    }

    /**
     * Sana (Content): Reels (X / Y), Daily Stories (X / Y), Reply SLA (X%)
     *
     * @param  array<string, mixed>  $sanaMetrics
     * @return array<string, mixed>
     */
    private function buildSanaCard(array $sanaMetrics): array
    {
        $replyPct = (float) $sanaMetrics['reply_sla_pct'];

        $kpis = [
            $this->makeKpiBar(
                'Reels',
                $sanaMetrics['published_reels'] . ' / ' . $sanaMetrics['reels_target'],
                (float) $sanaMetrics['reels_pct'],
                true
            ),
            $this->makeKpiBar(
                'Daily Stories',
                $sanaMetrics['published_stories'] . ' / ' . $sanaMetrics['stories_target'],
                (float) $sanaMetrics['stories_pct']
            ),
            $this->makeKpiBar(
                'Reply SLA',
                ((int) round($replyPct)) . '%',
                $replyPct
            ),
        ];

        return $this->finalizeCard(
            'sana',
            'Sana',
            'Content',
            $this->resolveKpiUrl('kpi.content-calendar.index'),
            $kpis
        );
    }

    /**
     * Ayan (Paid Ads): Old Airport Ads, Wakrah Ads, Ad Conversion — strictly 3 Paid Ads KPIs.
     *
     * @return array<string, mixed>
     */
    private function buildAyanCard(int $periodDays, int $daysInMonth): array
    {
        $adLeadColumns = ['id', 'date', 'customer_id', 'phone', 'branch', 'ticket_amount', 'category', 'lead_id'];
        if (Schema::hasColumn('ad_lead_entries', 'old_airport_amount')) {
            $adLeadColumns[] = 'old_airport_amount';
        }
        if (Schema::hasColumn('ad_lead_entries', 'wakrah_amount')) {
            $adLeadColumns[] = 'wakrah_amount';
        }

        $adLeads = AdLeadEntry::query()
            ->whereBetween('date', [$this->from->copy()->startOfDay(), $this->to->copy()->endOfDay()])
            ->get($adLeadColumns);

        $oaRevenue = round((float) $adLeads->sum(fn (AdLeadEntry $e) => $e->branchRevenue('old_airport')), 0);
        $wkRevenue = round((float) $adLeads->sum(fn (AdLeadEntry $e) => $e->branchRevenue('wakrah')), 0);

        $branchProratedTarget = max(1.0, round((self::BRANCH_AD_MONTHLY_TARGET_QAR / $daysInMonth) * $periodDays, 0));

        $oaAdPct = min(100.0, round(($oaRevenue / $branchProratedTarget) * 100, 1));
        $wkAdPct = min(100.0, round(($wkRevenue / $branchProratedTarget) * 100, 1));

        $totalLeadsCount = $adLeads->count();
        $bookedLeadsCount = $adLeads->filter(fn (AdLeadEntry $e) => $e->isBooked())->count();
        $adConversionPct = $totalLeadsCount > 0 ? round(($bookedLeadsCount / $totalLeadsCount) * 100, 1) : 0.0;
        $adConversionAttainmentPct = min(100.0, round(($adConversionPct / self::AD_CONVERSION_TARGET_PCT) * 100, 1));

        $kpis = [
            $this->makeKpiBar(
                'Old Airport Ads',
                'QAR ' . number_format($oaRevenue, 0) . ' / ' . $this->formatCompactQarTarget($branchProratedTarget),
                $oaAdPct,
                true
            ),
            $this->makeKpiBar(
                'Wakrah Ads',
                'QAR ' . number_format($wkRevenue, 0) . ' / ' . $this->formatCompactQarTarget($branchProratedTarget),
                $wkAdPct
            ),
            $this->makeKpiBar(
                'Ad Conversion',
                ((int) round($adConversionPct)) . '%',
                $adConversionAttainmentPct
            ),
        ];

        return $this->finalizeCard(
            'ayan',
            'Ayan',
            'Paid Ads',
            $this->resolveKpiUrl('kpi.ads.index'),
            $kpis
        );
    }

    /**
     * Zoya & Areeba (Chat Agent): Bookings MTD (X / Y), Today's Quota (X / 13), Chat QA (<5m) (X%)
     *
     * @return array<string, mixed>
     */
    private function buildChatAgentCard(
        string $key,
        string $name,
        string $role,
        int $periodDays,
        Carbon $referenceDate
    ): array {
        $agentUserIds = User::query()
            ->where('role', 'agent')
            ->where('name', 'like', '%' . $name . '%')
            ->pluck('id');

        $dailyTarget = self::AGENT_DAILY_BOOKING_QUOTA;
        $mtdTarget = max(1, $dailyTarget * $periodDays);

        $todayBounds = AgentBookingQuotaCalculator::qatarDayBounds($referenceDate);

        $mtdBookings = 0;
        $todayBookings = 0;

        if ($agentUserIds->isNotEmpty()) {
            $deduped = AgentBookingQuotaCalculator::fetchForRange(
                $agentUserIds,
                $this->from->toDateString(),
                $this->to->toDateString()
            );
            $mtdBookings = $deduped->count();
            $todayBookings = $deduped
                ->filter(fn (Appointment $appt) => AgentBookingQuotaCalculator::isCreatedWithinBounds($appt, $todayBounds))
                ->count();
        }

        $mtdPct = min(100.0, round(($mtdBookings / $mtdTarget) * 100, 1));
        $todayPct = min(100.0, round(($todayBookings / $dailyTarget) * 100, 1));

        $chatEvals = $agentUserIds->isNotEmpty()
            ? KpiChatEvaluation::query()
                ->forAgentIds($agentUserIds)
                ->whereBetween('evaluation_date', [$this->from->copy()->startOfDay(), $this->to->copy()->endOfDay()])
                ->get(['id', 'percentage'])
            : collect();

        $evalCount = $chatEvals->count();
        $chatAvgPct = $evalCount > 0 ? round((float) $chatEvals->avg('percentage'), 1) : 0.0;
        $chatAttainmentPct = $evalCount > 0
            ? min(100.0, round(($chatAvgPct / self::CHAT_QA_TARGET_PCT) * 100, 1))
            : 0.0;

        $kpis = [
            $this->makeKpiBar(
                'Bookings MTD',
                $mtdBookings . ' / ' . $mtdTarget,
                $mtdPct,
                true,
                null,
                AgentBookingQuotaCalculator::UI_TOOLTIP_COPY
            ),
            $this->makeKpiBar(
                "Today's Quota",
                $todayBookings . ' / ' . $dailyTarget,
                $todayPct,
                false,
                null,
                AgentBookingQuotaCalculator::UI_TOOLTIP_COPY
            ),
            $this->makeKpiBar(
                'Chat QA (<5m)',
                ((int) round($chatAvgPct)) . '%',
                $chatAttainmentPct
            ),
        ];

        return $this->finalizeCard(
            $key,
            $name,
            $role,
            $this->resolveKpiUrl('kpi.agents.index'),
            $kpis
        );
    }

    /**
     * Laden (Sales Lead): Team Bookings (X / Y), Overdue Leads (N Overdue), Lead Conversion (X%)
     *
     * @return array<string, mixed>
     */
    private function buildLadenCard(int $periodDays, Carbon $referenceDate): array
    {
        $chatAgentIds = User::where('role', 'agent')->pluck('id');
        $dailyTarget = self::LADEN_DAILY_BOOKING_QUOTA;
        $mtdTarget = max(1, $dailyTarget * $periodDays);

        $mtdBookings = 0;

        if ($chatAgentIds->isNotEmpty()) {
            $deduped = AgentBookingQuotaCalculator::fetchForRange(
                $chatAgentIds,
                $this->from->toDateString(),
                $this->to->toDateString()
            );
            $mtdBookings = $deduped->count();
        }

        $bookingsPct = min(100.0, round(($mtdBookings / $mtdTarget) * 100, 1));

        $overdueLeadsCount = Lead::open()
            ->whereNotNull('next_followup_date')
            ->whereDate('next_followup_date', '<', today()->toDateString())
            ->count();

        $overdueSweepPct = $overdueLeadsCount === 0
            ? 100.0
            : max(0.0, 80.0 - ($overdueLeadsCount * 20.0));

        $periodLeads = Lead::with('appointment:id,status')
            ->whereBetween('created_at', [$this->from, $this->to])
            ->get(['id', 'appointment_id', 'needful_done']);
        $totalLeadsCount = $periodLeads->count();
        $bookedLeadsCount = $periodLeads->filter(fn (Lead $l) => $l->isBookedConversion())->count();
        $leadConvPct = $totalLeadsCount > 0 ? round(($bookedLeadsCount / $totalLeadsCount) * 100, 1) : 0.0;
        $leadConvAttainmentPct = min(100.0, round(($leadConvPct / self::LEAD_CONVERSION_TARGET_PCT) * 100, 1));

        $kpis = [
            $this->makeKpiBar(
                'Team Bookings',
                $mtdBookings . ' / ' . $mtdTarget,
                $bookingsPct,
                true
            ),
            $this->makeKpiBar(
                'Overdue Leads',
                $overdueLeadsCount . ' Overdue',
                $overdueSweepPct
            ),
            $this->makeKpiBar(
                'Lead Conversion',
                ((int) round($leadConvPct)) . '%',
                $leadConvAttainmentPct
            ),
        ];

        return $this->finalizeCard(
            'laden',
            'Laden',
            'Sales Lead',
            $this->resolveKpiUrl('kpi.customer-service.index'),
            $kpis
        );
    }

    /**
     * Ahana (Old Airport) & Rhea (Al Wakrah): Chair Upsells (QAR X / Y), Staff Evals (X / Y), Branch Audit (X%)
     *
     * @return array<string, mixed>
     */
    private function buildBranchManagerCard(
        string $key,
        string $name,
        string $role,
        string $branch,
        int $periodDays,
        int $daysInMonth,
        bool $isCurrentPeriod
    ): array {
        $analytics = new StaffSalesAnalytics($this->from, $this->to);
        $upsellTotals = $analytics->totals($branch);
        $upsellActual = round((float) ($upsellTotals['team_total'] ?? 0.0), 0);
        $upsellTarget = round((float) ($upsellTotals['team_target'] ?? 0.0), 0);
        if ($upsellTarget <= 0) {
            $upsellTarget = max(1.0, round((StaffSalesAnalytics::DEFAULT_MONTHLY_TARGET / $daysInMonth) * $periodDays, 0));
            $upsellPct = min(100.0, round(($upsellActual / $upsellTarget) * 100, 1));
        } else {
            $upsellPct = min(100.0, round((float) ($upsellTotals['team_pct'] ?? 0.0), 1));
        }

        // Monday Staff Evaluations Compliance
        $allMondays = [];
        foreach (CarbonPeriod::create($this->from->copy()->startOfDay(), $this->to->copy()->startOfDay()) as $day) {
            if ($day->isMonday()) {
                $allMondays[] = $day->toDateString();
            }
        }

        $evalRows = KpiStaffEvaluation::query()
            ->where('branch', $branch)
            ->whereDate('evaluation_date', '>=', $this->from->toDateString())
            ->whereDate('evaluation_date', '<=', $this->to->toDateString())
            ->get(['staff_id', 'evaluation_date']);

        $perMondayStats = [];
        foreach ($allMondays as $mondayStr) {
            $eligibleIds = Staff::salonEvaluatable($branch, $mondayStr)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $expectedCount = count($eligibleIds);
            $completedCount = $expectedCount > 0
                ? $evalRows
                    ->filter(function (KpiStaffEvaluation $e) use ($mondayStr, $eligibleIds): bool {
                        $evalMonday = Carbon::parse($e->evaluation_date, 'Asia/Qatar')
                            ->startOfWeek(Carbon::MONDAY)
                            ->toDateString();

                        return $evalMonday === $mondayStr && in_array((int) $e->staff_id, $eligibleIds, true);
                    })
                    ->pluck('staff_id')
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->count()
                : 0;

            $perMondayStats[$mondayStr] = [
                'expected' => $expectedCount,
                'completed' => $completedCount,
                'is_complete' => $expectedCount > 0 && $completedCount >= $expectedCount,
            ];
        }

        $nowQatar = now('Asia/Qatar');
        $currentMondayStr = $nowQatar->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
        $inMonTueGrace = $isCurrentPeriod
            && ($nowQatar->isMonday() || $nowQatar->isTuesday())
            && isset($perMondayStats[$currentMondayStr])
            && !$perMondayStats[$currentMondayStr]['is_complete'];

        $statsToCount = $perMondayStats;
        if ($inMonTueGrace && count($perMondayStats) > 1) {
            unset($statsToCount[$currentMondayStr]);
        }

        $expectedEvals = array_sum(array_column($statsToCount, 'expected'));
        $completedEvals = array_sum(array_column($statsToCount, 'completed'));
        $evalCompliancePct = $expectedEvals > 0
            ? min(100.0, round(($completedEvals / $expectedEvals) * 100, 1))
            : 0.0;

        // Branch Audit / Mystery Shopper Score
        $audits = BranchEvaluation::query()
            ->where('branch', $branch)
            ->whereDate('evaluation_date', '>=', $this->from->toDateString())
            ->whereDate('evaluation_date', '<=', $this->to->toDateString())
            ->get(['id', 'percentage']);
        $auditsCount = $audits->count();
        $auditAvgPct = $auditsCount > 0 ? round((float) $audits->avg('percentage'), 1) : 0.0;
        $auditAttainmentPct = $auditsCount > 0
            ? min(100.0, round(($auditAvgPct / self::BRANCH_AUDIT_TARGET_PCT) * 100, 1))
            : 0.0;

        // Branch Complaints Resolution SLA (strictly branch-scoped + prior-month carry-over)
        $branchComplaints = app(StaffKpiScorecardService::class)->computeBranchComplaintSlaMetrics(
            branch: $branch,
            periodStart: $this->from,
            periodEnd: $this->to,
            isCurrentMonth: $isCurrentPeriod
        );
        $openCmp = (int) ($branchComplaints['open_complaints_count'] ?? 0);
        $carriedOverOpen = (int) ($branchComplaints['carried_over_open_complaints_count'] ?? 0);
        $cmpSlaPct = (float) ($branchComplaints['complaint_sla_pct'] ?? 100.0);
        $cmpPassing = (bool) ($branchComplaints['complaint_passing'] ?? true);

        if ($openCmp > 0) {
            $cmpValueLabel = $carriedOverOpen > 0
                ? "{$openCmp} Open ({$carriedOverOpen} carried over)"
                : "{$openCmp} Open";
        } elseif (!$cmpPassing) {
            $cmpValueLabel = ((int) round($cmpSlaPct)) . '% SLA';
        } else {
            $cmpValueLabel = '0 Open';
        }

        $kpis = [
            $this->makeKpiBar(
                'Chair Upsells',
                'QAR ' . number_format($upsellActual, 0) . ' / ' . number_format($upsellTarget, 0),
                $upsellPct,
                true
            ),
            $this->makeKpiBar(
                'Staff Evals',
                $completedEvals . ' / ' . $expectedEvals,
                $evalCompliancePct
            ),
            $this->makeKpiBar(
                'Branch Audit',
                ((int) round($auditAvgPct)) . '%',
                $auditAttainmentPct
            ),
            $this->makeKpiBar(
                'Branch Complaints',
                $cmpValueLabel,
                $cmpSlaPct,
                false,
                $cmpPassing
            ),
        ];

        $card = $this->finalizeCard(
            $key,
            $name,
            $role,
            $this->resolveKpiUrl('kpi.staff-sales.index', ['branch' => $branch]),
            $kpis
        );

        // Open or SLA-breaching branch complaints prevent green 'On Target' status until resolved
        if (!$cmpPassing && $card['status'] === 'On Target') {
            $card['status'] = 'At Risk';
            $card['status_color'] = 'amber';
            $card['status_rank'] = 1;
        }

        return $card;
    }

    /**
     * Ops Lead (Arbab): Remote Teams Passing (X / Y), Avg Team Score (X%), Follow-Ups Needed (N Teams).
     * Auto-synced directly from `StaffKpiScorecardService::buildOpsLeadRemoteTeamSummary` (zero duplicate math).
     *
     * @return array<string, mixed>
     */
    private function buildArbabCard(): array
    {
        $monthKey = $this->from->format('Y-m');
        $monthStart = $this->from->copy()->startOfMonth()->startOfDay();
        $monthEnd = $monthStart->copy()->endOfMonth()->endOfDay();
        $isCurrentMonth = ($monthKey === now('Asia/Qatar')->format('Y-m'));

        $arbab = app(StaffKpiScorecardService::class)->buildOpsLeadRemoteTeamSummary(
            selectedMonth: $monthKey,
            monthStart: $monthStart,
            monthEnd: $monthEnd,
            isCurrentMonth: $isCurrentMonth
        );

        $ownerName = (string) ($arbab['owner'] ?? 'Arbab');
        $teamsPassing = (int) ($arbab['teams_passing_count'] ?? 0);
        $totalTeams = (int) ($arbab['total_remote_teams_count'] ?? 0);
        $teamsNeedingAttn = (int) ($arbab['teams_needing_attention_count'] ?? max(0, $totalTeams - $teamsPassing));
        $attainmentPct = (float) ($arbab['overall_score_pct'] ?? 0.0);
        $avgTeamScore = (float) ($arbab['avg_remote_team_score_pct'] ?? 0.0);
        $isPassingAll = !empty($arbab['is_passing_all']);
        $followUpHealthPct = $totalTeams > 0
            ? round((($totalTeams - $teamsNeedingAttn) / $totalTeams) * 100, 1)
            : 0.0;

        $kpis = [
            $this->makeKpiBar(
                'Remote Teams',
                "{$teamsPassing} / {$totalTeams} Passing",
                $attainmentPct,
                true,
                $isPassingAll
            ),
            $this->makeKpiBar(
                'Avg Team Score',
                ((int) round($avgTeamScore)) . '%',
                $avgTeamScore,
                false,
                $avgTeamScore >= 85.0
            ),
            $this->makeKpiBar(
                'Follow-Ups Needed',
                $teamsNeedingAttn === 0 ? '0 Teams' : ($teamsNeedingAttn . ($teamsNeedingAttn === 1 ? ' Team' : ' Teams')),
                $followUpHealthPct,
                false,
                $teamsNeedingAttn === 0
            ),
        ];

        $url = $this->resolveKpiUrl('kpi.hub', ['month' => $monthKey, 'owner' => 'arbab']);
        $card = $this->finalizeCard(
            'arbab',
            $ownerName,
            'Ops Lead',
            $url !== '#' ? $url : $this->resolveOpsUrl(),
            $kpis
        );

        // Enforce strict Ops Lead pass rule: On Target ONLY when 100% of tracked remote teams are passing
        $card['overall_pct'] = $attainmentPct;
        $card['overall_rounded'] = (int) round($attainmentPct);
        if ($isPassingAll) {
            $card['status'] = 'On Target';
            $card['status_color'] = 'green';
            $card['status_rank'] = 2;
        } elseif ($attainmentPct >= 50.0) {
            $card['status'] = 'At Risk';
            $card['status_color'] = 'amber';
            $card['status_rank'] = 1;
        } else {
            $card['status'] = 'Off Track';
            $card['status_color'] = 'red';
            $card['status_rank'] = 0;
        }

        return $card;
    }

    private function resolveBranchManagerName(string $branch, string $fallback): string
    {
        if (!Schema::hasTable('users')) {
            return $fallback;
        }

        $candidates = User::query()
            ->with('staff:id,user_id,name,branch,is_remote')
            ->where('is_active', true)
            ->whereIn('role', ['salon_manager', 'manager'])
            ->orderByRaw("CASE WHEN role = 'salon_manager' THEN 0 ELSE 1 END asc")
            ->orderBy('id')
            ->get(['id', 'name', 'email', 'role', 'is_active']);

        foreach ($candidates as $candidate) {
            if ($candidate->managedSalonBranch() === $branch) {
                $fullName = trim((string) ($candidate->staff?->name ?: $candidate->name));
                if ($fullName === '') {
                    continue;
                }
                $firstWord = explode(' ', $fullName)[0] ?? $fullName;
                if (strcasecmp($firstWord, $fallback) === 0) {
                    return $fallback;
                }

                return $fullName;
            }
        }

        return $fallback;
    }

    /**
     * Dynamically append 3-KPI Split Scorecards for active Legal Team members (e.g., Shaukat Ansari).
     *
     * @return list<array<string, mixed>>
     */
    private function buildLegalTeamCards(Carbon $referenceDate): array
    {
        if (!Schema::hasTable('users') || !Schema::hasTable('legal_tasks')) {
            return [];
        }

        $legalUsers = User::query()
            ->whereRaw("LOWER(TRIM(COALESCE(role, ''))) = 'legal_team'")
            ->where('is_active', true)
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name', 'email', 'role', 'is_active']);

        if ($legalUsers->isEmpty()) {
            return [];
        }

        $allTasks = LegalTask::query()->orderBy('id')->get();
        $monthStartQatar = $this->from->copy()->timezone('Asia/Qatar')->startOfDay();
        $monthEndQatar = $this->to->copy()->timezone('Asia/Qatar')->endOfDay();
        $fromStr = $monthStartQatar->toDateString();
        $toStr = $monthEndQatar->toDateString();
        $asOfStr = $referenceDate->copy()->timezone('Asia/Qatar')->toDateString();

        $legalUrl = (!$this->viewer || $this->viewer->isAdmin() || $this->viewer->canView('legal_tasks'))
            ? route('legal.tasks.index')
            : '#';

        $cards = [];
        foreach ($legalUsers as $legalUser) {
            $dueInRange = $allTasks->filter(fn (LegalTask $t) => $t->deadline && $t->deadline->toDateString() >= $fromStr && $t->deadline->toDateString() <= $toStr);
            $completedInRange = $allTasks->filter(function (LegalTask $t) use ($monthStartQatar, $monthEndQatar): bool {
                if ($t->status !== LegalTask::STATUS_COMPLETED) {
                    return false;
                }
                $raw = $t->completed_at ?? $t->updated_at;

                return $raw !== null && Carbon::parse($raw)->timezone('Asia/Qatar')->betweenIncluded($monthStartQatar, $monthEndQatar);
            });

            $pool = $dueInRange->concat($completedInRange)->unique('id')->values();
            $totalCount = $pool->count();
            $completedPool = $pool->where('status', LegalTask::STATUS_COMPLETED)->values();
            $completedCount = $completedPool->count();
            $completionPct = $totalCount > 0 ? round(($completedCount / $totalCount) * 100, 1) : 100.0;

            $onTimeCount = $completedPool->filter(function (LegalTask $t): bool {
                if (!$t->deadline) {
                    return true;
                }
                $dueEnd = Carbon::parse($t->deadline->toDateString(), 'Asia/Qatar')->endOfDay();
                $raw = $t->completed_at ?? $t->updated_at;

                return !$raw || Carbon::parse($raw)->timezone('Asia/Qatar')->lte($dueEnd);
            })->count();
            $onTimePct = $completedCount > 0 ? round(($onTimeCount / $completedCount) * 100, 1) : 100.0;

            $overdueCount = $allTasks->filter(
                fn (LegalTask $t) => $t->status !== LegalTask::STATUS_COMPLETED && $t->deadline && $t->deadline->toDateString() < $asOfStr
            )->count();
            $overduePct = $overdueCount === 0 ? 100.0 : max(0.0, round(100.0 - ($overdueCount * 25.0), 1));

            $kpis = [
                $this->makeKpiBar(
                    'MTD Completion',
                    $totalCount > 0 ? ($completedCount . ' / ' . $totalCount) : '0 / 0',
                    $completionPct,
                    true
                ),
                $this->makeKpiBar(
                    'On-Time SLA',
                    ((int) round($onTimePct)) . '%',
                    $onTimePct
                ),
                $this->makeKpiBar(
                    'Overdue Tasks',
                    $overdueCount . ' Overdue',
                    $overduePct
                ),
            ];

            $cards[] = $this->finalizeCard(
                'legal_' . $legalUser->id,
                trim((string) $legalUser->name) ?: 'Legal Team',
                'Legal Team',
                $legalUrl,
                $kpis
            );
        }

        return $cards;
    }
}
