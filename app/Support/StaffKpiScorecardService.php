<?php

namespace App\Support;

use App\Models\AdLeadEntry;
use App\Models\Appointment;
use App\Models\BranchEvaluation;
use App\Models\KpiChatEvaluation;
use App\Models\KpiMonthlyAd;
use App\Models\KpiStaffEvaluation;
use App\Models\Lead;
use App\Models\LegalTask;
use App\Models\OpsActionItem;
use App\Models\SocialContentPlan;
use App\Models\SocialLateReplyLog;
use App\Models\Staff;
use App\Models\StaffAttendance;
use App\Models\StaffComplaint;
use App\Models\StockItem;
use App\Models\StockMovement;
use App\Models\StockWeek;
use App\Models\StockWeekEntry;
use App\Models\User;
use Carbon\CarbonPeriod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Single Source of Truth for Staff Executive KPI Scorecards across both:
 *   - KPIs Module (`/kpis` — Executive KPI Dashboard)
 *   - Staff Self-Service Portal (`/my-profile?tab=performance` & Admin Preview)
 *
 * Zero duplicated KPI math: both surfaces invoke the exact same section builders
 * and canonical card-presentation builders.
 */
class StaffKpiScorecardService
{
    public const AYAN_BRANCH_AD_REVENUE_TARGET_QAR = 15000.0;
    public const AYAN_COMBINED_AD_REVENUE_TARGET_QAR = 30000.0;
    public const AYAN_AD_CONVERSION_TARGET_PCT = 20.0;

    public const AGENT_DAILY_BOOKING_QUOTA = 13;
    public const LADEN_DAILY_BOOKING_QUOTA = 26;
    public const LADEN_CHAT_EVAL_TARGET_PCT = 85.0;
    public const LADEN_LEAD_CONVERSION_TARGET_PCT = 30.0;
    public const LADEN_COMPLAINT_SLA_HOURS = 48;

    public const SANA_WEEKLY_REELS_TARGET = 4;
    public const SANA_WEEKLY_STORIES_TARGET = 7;

    public const BRANCH_STAFF_EVAL_COMPLIANCE_TARGET_PCT = 100.0;
    public const BRANCH_MYSTERY_SHOPPER_TARGET_PCT = 85.0;
    public const BRANCH_STOCK_HEALTH_TARGET_PCT = 85.0;

    public const ARBAB_COMPLETION_TARGET_PCT = 85.0;
    public const ARBAB_SLA_TARGET_PCT = 85.0;

    public const SUNDUS_WEEKLY_BRANCH_EVAL_TARGET = 3;

    public const LEGAL_COMPLETION_TARGET_PCT = 85.0;

    /**
     * Build the full Executive KPI Scorecard payload used by `/kpis`.
     *
     * @return array<string, mixed>
     */
    public function buildExecutiveScorecard(
        string $selectedMonth,
        Carbon $monthStart,
        Carbon $monthEnd,
        bool $isCurrentMonth
    ): array {
        $window = $this->resolvePeriodWindow($selectedMonth, $monthStart, $monthEnd, $isCurrentMonth);

        $sanaData = $this->buildSanaSection(
            periodStart: $window['period_start'],
            periodEnd: $window['period_end'],
            monthStart: $monthStart,
            isCurrentMonth: $isCurrentMonth,
            daysElapsed: $window['days_elapsed'],
            shortPeriodBadge: $window['short_period_badge']
        );

        $ayanData = $this->buildAyanSection(
            selectedMonth: $selectedMonth,
            periodStart: $window['period_start'],
            periodEnd: $window['period_end'],
            daysInMonth: $window['days_in_month'],
            daysElapsed: $window['days_elapsed']
        );

        $ladenData = $this->buildLadenSection(
            periodStart: $window['period_start'],
            periodEnd: $window['period_end'],
            monthEnd: $monthEnd,
            isCurrentMonth: $isCurrentMonth,
            daysInMonth: $window['days_in_month'],
            daysElapsed: $window['days_elapsed']
        );

        $mondaysElapsedCount = 0;
        foreach (CarbonPeriod::create($window['period_start']->copy()->startOfDay(), $window['period_end']->copy()->startOfDay()) as $day) {
            if ($day->isMonday()) {
                $mondaysElapsedCount++;
            }
        }

        $oaManagerName = $this->resolveBranchManagerDisplayName('old_airport', 'Ahana');
        $wkManagerName = $this->resolveBranchManagerDisplayName('wakrah', 'Rhea');

        $ahanaData = $this->buildBranchManagerScorecard(
            owner: $oaManagerName,
            role: 'Old Airport Branch Manager',
            branch: 'old_airport',
            periodStart: $window['period_start'],
            periodEnd: $window['period_end'],
            isCurrentMonth: $isCurrentMonth
        );

        $rheaData = $this->buildBranchManagerScorecard(
            owner: $wkManagerName,
            role: 'Wakrah Branch Manager',
            branch: 'wakrah',
            periodStart: $window['period_start'],
            periodEnd: $window['period_end'],
            isCurrentMonth: $isCurrentMonth
        );

        $areebaData = $this->buildChatAgentScorecard(
            owner: 'Areeba',
            role: 'Customer Service Chat Agent',
            periodStart: $window['period_start'],
            periodEnd: $window['period_end'],
            referenceDate: $window['reference_date'],
            daysElapsed: $window['days_elapsed'],
            daysInMonth: $window['days_in_month']
        );

        $zoyaData = $this->buildChatAgentScorecard(
            owner: 'Zoya',
            role: 'Customer Service Chat Agent',
            periodStart: $window['period_start'],
            periodEnd: $window['period_end'],
            referenceDate: $window['reference_date'],
            daysElapsed: $window['days_elapsed'],
            daysInMonth: $window['days_in_month']
        );

        $socialMediaRows = $this->buildSocialMediaSpecialistSections($selectedMonth);

        $arbabData = $this->buildArbabSection(
            selectedMonth: $selectedMonth,
            periodStart: $window['period_start'],
            periodEnd: $window['period_end'],
            referenceDate: $window['reference_date'],
            ayanData: $ayanData,
            ladenData: $ladenData,
            socialMediaRows: $socialMediaRows
        );

        $sundusData = $this->buildSundusSection(
            periodStart: $window['period_start'],
            periodEnd: $window['period_end'],
            referenceDate: $window['reference_date'],
            isCurrentMonth: $isCurrentMonth
        );

        $salonStaffRows = $this->buildSalonStaffSections(
            periodStart: $window['period_start'],
            periodEnd: $window['period_end'],
            daysElapsed: $window['days_elapsed']
        );

        $legalTeamRows = $this->buildLegalTeamSections(
            monthStart: $monthStart,
            monthEnd: $monthEnd,
            referenceDate: $window['reference_date']
        );

        return [
            'month' => $selectedMonth,
            'is_current_month' => $isCurrentMonth,
            'period_start' => $window['period_start']->toDateString(),
            'period_end' => $window['period_end']->toDateString(),
            'period_range_label' => $window['period_range_label'],
            'short_period_badge' => $window['short_period_badge'],
            'days_elapsed' => $window['days_elapsed'],
            'days_in_month' => $window['days_in_month'],
            'mondays_elapsed_count' => $mondaysElapsedCount,
            'sundus' => $sundusData,
            'ayan' => $ayanData,
            'laden' => $ladenData,
            'sana' => $sanaData,
            'ahana' => $ahanaData,
            'rhea' => $rheaData,
            'areeba' => $areebaData,
            'zoya' => $zoyaData,
            'arbab' => $arbabData,
            'salon_staff_list' => $salonStaffRows,
            'legal_team_list' => $legalTeamRows,
            'social_media_list' => $socialMediaRows,
        ];
    }

    /**
     * Lightweight single-source-of-truth helper for Home Dashboard (`DashboardScorecardBuilder`)
     * computing strictly the Ops Lead Remote Team KPI Attainment summary without extra branch/salon queries.
     *
     * @return array<string, mixed>
     */
    public function buildOpsLeadRemoteTeamSummary(
        string $selectedMonth,
        Carbon $monthStart,
        Carbon $monthEnd,
        bool $isCurrentMonth
    ): array {
        $window = $this->resolvePeriodWindow($selectedMonth, $monthStart, $monthEnd, $isCurrentMonth);

        $ayanData = $this->buildAyanSection(
            selectedMonth: $selectedMonth,
            periodStart: $window['period_start'],
            periodEnd: $window['period_end'],
            daysInMonth: $window['days_in_month'],
            daysElapsed: $window['days_elapsed']
        );

        $ladenData = $this->buildLadenSection(
            periodStart: $window['period_start'],
            periodEnd: $window['period_end'],
            monthEnd: $monthEnd,
            isCurrentMonth: $isCurrentMonth,
            daysInMonth: $window['days_in_month'],
            daysElapsed: $window['days_elapsed']
        );

        $socialMediaRows = $this->buildSocialMediaSpecialistSections($selectedMonth);

        return $this->buildArbabSection(
            selectedMonth: $selectedMonth,
            periodStart: $window['period_start'],
            periodEnd: $window['period_end'],
            referenceDate: $window['reference_date'],
            ayanData: $ayanData,
            ladenData: $ladenData,
            socialMediaRows: $socialMediaRows
        );
    }

    /**
     * Build the presentation view-models (header meta + exact KPI cards) for ALL executive & salon staff owners on `/kpis`.
     *
     * @param  array<string, mixed>  $scorecard
     * @return array<string, array<string, mixed>>
     */
    public function buildAllExecutiveViewModels(array $scorecard, ?User $viewer = null): array
    {
        $ctx = $this->extractContextFromExecutiveScorecard($scorecard);

        $models = [
            'sundus' => $this->presentSundus($scorecard['sundus'] ?? [], $ctx, $viewer),
            'ahana' => $this->presentBranchManager('ahana', $scorecard['ahana'], $ctx, $viewer),
            'rhea' => $this->presentBranchManager('rhea', $scorecard['rhea'], $ctx, $viewer),
            'laden' => $this->presentLaden($scorecard['laden'], $ctx, $viewer),
            'arbab' => $this->presentArbab($scorecard['arbab'], $ctx, $viewer),
            'ayan' => $this->presentAyan($scorecard['ayan'], $ctx, $viewer),
            'sana' => $this->presentSana($scorecard['sana'], $ctx, $viewer),
            'areeba' => $this->presentChatAgent('areeba', $scorecard['areeba'], $ctx, $viewer),
            'zoya' => $this->presentChatAgent('zoya', $scorecard['zoya'], $ctx, $viewer),
        ];

        foreach (($scorecard['salon_staff_list'] ?? []) as $staffRow) {
            $ownerKey = (string) ($staffRow['owner_key'] ?? '');
            if ($ownerKey === '') {
                continue;
            }
            $vm = $this->presentSalonStaff(
                displayName: (string) $staffRow['name'],
                roleLabel: 'Salon Staff',
                periodLabel: $ctx['period_range_label'],
                weeklyEvaluations: $staffRow['weekly_evaluations'] ?? [],
                myComplaints: $staffRow['complaints'] ?? [],
                ownerKey: $ownerKey,
                punctuality: $staffRow['punctuality'] ?? null,
                production: $staffRow['production'] ?? null,
                daysElapsed: (int) ($staffRow['days_elapsed'] ?? $ctx['days_elapsed'] ?? 1)
            );
            $vm['staff_id'] = (int) $staffRow['staff_id'];
            $vm['branch'] = (string) $staffRow['branch'];
            $vm['branch_label'] = (string) $staffRow['branch_label'];
            $vm['team_group'] = 'salon_staff';
            $models[$ownerKey] = $vm;
        }

        $socialMediaList = $scorecard['social_media_list'] ?? [];
        if (!empty($socialMediaList)) {
            unset($models['sana']);
            foreach ($socialMediaList as $smRow) {
                $ownerKey = (string) ($smRow['owner_key'] ?? '');
                if ($ownerKey === '') {
                    continue;
                }
                $vm = ($smRow['role_key'] ?? '') === 'social_media_agent'
                    ? $this->presentSocialMediaAgent($smRow, $ctx, $viewer)
                    : $this->presentSocialMediaEditor($smRow, $ctx, $viewer);
                $vm['team_group'] = 'remote';
                $models[$ownerKey] = $vm;
            }
        }

        foreach (($scorecard['legal_team_list'] ?? []) as $legalRow) {
            $ownerKey = (string) ($legalRow['owner_key'] ?? '');
            if ($ownerKey === '') {
                continue;
            }
            $vm = $this->presentLegalTeamMember($legalRow, $ctx, $viewer);
            $vm['team_group'] = 'legal';
            $models[$ownerKey] = $vm;
        }

        return $models;
    }

    /**
     * Resolve a User / Staff member to their exact KPI scorecard key.
     * Checks normalized name / first-name aliases first, then falls back cleanly by role & branch.
     */
    public function resolveScorecardKey(User $user, ?Staff $staff = null): ?string
    {
        $roleSlug = strtolower(trim((string) $user->role));
        if ($roleSlug === 'legal_team') {
            return 'legal_team';
        }
        if ($roleSlug === 'social_media_editor' || $roleSlug === 'social_media_specialist') {
            return 'social_media_editor';
        }
        if ($roleSlug === 'social_media_agent') {
            return 'social_media_agent';
        }

        $candidates = array_filter([
            strtolower(trim((string) ($staff?->name ?? ''))),
            strtolower(trim((string) ($user->name ?? ''))),
            strtolower(trim(explode('@', (string) ($user->email ?? ''))[0] ?? '')),
        ]);

        $namedKeys = ['sundus', 'sundas', 'laden', 'arbab', 'sana', 'ayan', 'areeba', 'zoya', 'ahana', 'rhea'];
        foreach ($candidates as $haystack) {
            foreach ($namedKeys as $key) {
                if ($haystack === $key || preg_match('/\b' . preg_quote($key, '/') . '\b/i', $haystack)) {
                    return $key === 'sundas' ? 'sundus' : $key;
                }
            }
            // Email local-part prefix check (e.g., sundus@..., laden.khan@..., arbab.ops@..., sana.kazi@...)
            foreach ($namedKeys as $key) {
                if (preg_match('/^' . preg_quote($key, '/') . '([._-]|$)/i', $haystack)) {
                    return $key === 'sundas' ? 'sundus' : $key;
                }
            }
        }

        // Role & branch fallback so renamed/new staff always receive the exact KPIs-module scorecard for their role
        return match ($roleSlug) {
            'sales_coordinator' => 'laden',
            'ops_lead' => 'arbab',
            'marketing_specialist' => 'ayan',
            'social_media_editor' => 'sana',
            'salon_manager', 'manager' => $this->resolveBranchManagerKey($user, $staff),
            'agent' => 'chat_agent',
            'salon_staff' => 'salon_staff',
            'legal_team' => 'legal_team',
            default => null,
        };
    }

    /**
     * Build the single-employee Performance scorecard strictly for `/my-profile?tab=performance`
     * (and Admin Preview). Computes ONLY the target employee's section using the exact same
     * section builder and card presenter as `/kpis` — zero cross-staff leakage, zero duplicated math.
     *
     * @param  list<array<string, mixed>>|null  $weeklyEvaluations
     * @param  list<array<string, mixed>>|null  $myComplaints
     * @return array<string, mixed>
     */
    public function buildForPortalMember(
        User $targetUser,
        ?Staff $staff,
        User $effectiveViewer,
        ?Carbon $asOf = null,
        ?array $weeklyEvaluations = null,
        ?array $myComplaints = null
    ): array {
        $nowQatar = ($asOf ? $asOf->copy()->timezone('Asia/Qatar') : now('Asia/Qatar'));
        $selectedMonth = $nowQatar->format('Y-m');
        $monthStart = $nowQatar->copy()->startOfMonth()->startOfDay();
        $monthEnd = $monthStart->copy()->endOfMonth()->endOfDay();
        $isCurrentMonth = true;
        $window = $this->resolvePeriodWindow($selectedMonth, $monthStart, $monthEnd, $isCurrentMonth, $nowQatar);

        $ctx = [
            'month' => $selectedMonth,
            'month_label' => $monthStart->format('F Y'),
            'is_current_month' => $isCurrentMonth,
            'period_start' => $window['period_start']->toDateString(),
            'period_end' => $window['period_end']->toDateString(),
            'period_range_label' => $window['period_range_label'],
            'short_period_badge' => $window['short_period_badge'],
            'days_elapsed' => $window['days_elapsed'],
            'days_in_month' => $window['days_in_month'],
        ];

        $key = $this->resolveScorecardKey($targetUser, $staff);
        $displayName = $staff?->name ?: $targetUser->name;
        $roleLabel = User::roleLabel($targetUser->role);

        if ($key === 'sundus') {
            $explicitIds = $targetUser->exists ? collect([$targetUser->id]) : null;
            $data = $this->buildSundusSection(
                periodStart: $window['period_start'],
                periodEnd: $window['period_end'],
                referenceDate: $window['reference_date'],
                isCurrentMonth: $isCurrentMonth,
                explicitUserIds: $explicitIds
            );
            $vm = $this->presentSundus($data, $ctx, $effectiveViewer, $displayName);
            $vm['display_name'] = $displayName;
            $vm['role_subtitle'] = "{$roleLabel} — Branch Execution Audits ({$data['total_kpis_count']} KPIs)";
            $vm['raw'] = $data;

            return $vm;
        }

        if ($key === 'laden') {
            $data = $this->buildLadenSection(
                $window['period_start'],
                $window['period_end'],
                $monthEnd,
                $isCurrentMonth,
                $window['days_in_month'],
                $window['days_elapsed']
            );
            $vm = $this->presentLaden($data, $ctx, $effectiveViewer);
            $vm['display_name'] = $displayName;
            $vm['role_subtitle'] = "{$roleLabel} — {$data['total_kpis_count']} Executive KPIs";
            $vm['raw'] = $data;

            return $vm;
        }

        if ($key === 'ayan') {
            $data = $this->buildAyanSection(
                $selectedMonth,
                $window['period_start'],
                $window['period_end'],
                $window['days_in_month'],
                $window['days_elapsed']
            );
            $vm = $this->presentAyan($data, $ctx, $effectiveViewer);
            $vm['display_name'] = $displayName;
            $vm['role_subtitle'] = "{$roleLabel} — {$data['total_kpis_count']} Executive KPIs";
            $vm['raw'] = $data;

            return $vm;
        }

        if ($key === 'social_media_editor') {
            $smService = $this->socialMediaService();
            $smData = $smService->buildEditorScorecard($selectedMonth, $targetUser);
            $smData['owner_key'] = 'sm_editor_' . $targetUser->id;
            $smData['user_id'] = (int) $targetUser->id;
            $smData['name'] = $displayName;
            $smData['initials'] = $this->initialsFor($displayName);
            $smData['role_key'] = 'social_media_editor';
            $smData['role_label'] = 'Social Media Editor';
            $smData['is_assigned'] = true;

            $vm = $this->presentSocialMediaEditor($smData, $ctx, $effectiveViewer);
            $vm['raw'] = $smData;

            return $vm;
        }

        if ($key === 'social_media_agent') {
            $smService = $this->socialMediaService();
            $smData = $smService->buildAgentScorecard($selectedMonth, $targetUser);
            $smData['owner_key'] = 'sm_agent_' . $targetUser->id;
            $smData['user_id'] = (int) $targetUser->id;
            $smData['name'] = $displayName;
            $smData['initials'] = $this->initialsFor($displayName);
            $smData['role_key'] = 'social_media_agent';
            $smData['role_label'] = 'Social Media Agent';
            $smData['is_assigned'] = true;

            $vm = $this->presentSocialMediaAgent($smData, $ctx, $effectiveViewer);
            $vm['raw'] = $smData;

            return $vm;
        }

        if ($key === 'sana') {
            $data = $this->buildSanaSection(
                $window['period_start'],
                $window['period_end'],
                $monthStart,
                $isCurrentMonth,
                $window['days_elapsed'],
                $window['short_period_badge']
            );
            $vm = $this->presentSana($data, $ctx, $effectiveViewer);
            $vm['display_name'] = $displayName;
            $vm['role_subtitle'] = "{$roleLabel} — {$data['total_kpis_count']} Executive KPIs";
            $vm['raw'] = $data;

            return $vm;
        }

        if (in_array($key, ['ahana', 'rhea'], true)) {
            $branch = ($staff && in_array($staff->branch, ['old_airport', 'wakrah'], true))
                ? $staff->branch
                : ($key === 'rhea' ? 'wakrah' : 'old_airport');
            $branchLabel = $branch === 'wakrah' ? 'Al Wakrah' : 'Old Airport';
            $ownerKey = $branch === 'wakrah' ? 'rhea' : 'ahana';
            $ownerName = $this->resolveBranchManagerDisplayName($branch, $branch === 'wakrah' ? 'Rhea' : 'Ahana');

            $data = $this->buildBranchManagerScorecard(
                owner: $ownerName,
                role: "{$branchLabel} Branch Manager",
                branch: $branch,
                periodStart: $window['period_start'],
                periodEnd: $window['period_end'],
                isCurrentMonth: $isCurrentMonth
            );
            $vm = $this->presentBranchManager($ownerKey, $data, $ctx, $effectiveViewer, $displayName);
            $vm['display_name'] = $displayName;
            $vm['role_subtitle'] = "{$roleLabel} ({$branchLabel}) — {$data['total_kpis_count']} Executive KPIs";
            $vm['raw'] = $data;

            return $vm;
        }

        if (in_array($key, ['areeba', 'zoya', 'chat_agent'], true)) {
            if (in_array($key, ['areeba', 'zoya'], true)) {
                $ownerName = $key === 'areeba' ? 'Areeba' : 'Zoya';
                $data = $this->buildChatAgentScorecard(
                    owner: $ownerName,
                    role: 'Customer Service Chat Agent',
                    periodStart: $window['period_start'],
                    periodEnd: $window['period_end'],
                    referenceDate: $window['reference_date'],
                    daysElapsed: $window['days_elapsed'],
                    daysInMonth: $window['days_in_month'],
                    exactUser: $targetUser
                );
                $vm = $this->presentChatAgent($key, $data, $ctx, $effectiveViewer, $displayName);
            } else {
                $agentIds = AgentBookingQuotaCalculator::resolveAgentUserIds($displayName, $targetUser);
                $data = $this->buildChatAgentScorecardForUserIds(
                    owner: $displayName,
                    role: 'Customer Service Chat Agent',
                    agentUserIds: $agentIds,
                    periodStart: $window['period_start'],
                    periodEnd: $window['period_end'],
                    referenceDate: $window['reference_date'],
                    daysElapsed: $window['days_elapsed'],
                    daysInMonth: $window['days_in_month']
                );
                $vm = $this->presentChatAgent('chat_agent', $data, $ctx, $effectiveViewer, $displayName);
            }

            $vm['display_name'] = $displayName;
            $vm['role_subtitle'] = "{$roleLabel} — 13 Bookings/Day Quota";
            $vm['raw'] = $data;

            return $vm;
        }

        if ($key === 'arbab') {
            $ayanData = $this->buildAyanSection(
                selectedMonth: $selectedMonth,
                periodStart: $window['period_start'],
                periodEnd: $window['period_end'],
                daysInMonth: $window['days_in_month'],
                daysElapsed: $window['days_elapsed']
            );
            $ladenData = $this->buildLadenSection(
                periodStart: $window['period_start'],
                periodEnd: $window['period_end'],
                monthEnd: $monthEnd,
                isCurrentMonth: $isCurrentMonth,
                daysInMonth: $window['days_in_month'],
                daysElapsed: $window['days_elapsed']
            );
            $socialMediaRows = $this->buildSocialMediaSpecialistSections($selectedMonth);

            $data = $this->buildArbabSection(
                selectedMonth: $selectedMonth,
                periodStart: $window['period_start'],
                periodEnd: $window['period_end'],
                referenceDate: $window['reference_date'],
                ayanData: $ayanData,
                ladenData: $ladenData,
                socialMediaRows: $socialMediaRows
            );
            $vm = $this->presentArbab($data, $ctx, $effectiveViewer, $displayName);
            $vm['display_name'] = $displayName;
            $vm['raw'] = $data;

            return $vm;
        }

        if ($key === 'legal_team') {
            $allLegalUsers = $this->activeLegalTeamUsers();
            $allLegalTasks = Schema::hasTable('legal_tasks')
                ? LegalTask::query()->orderBy('id')->get()
                : collect();
            $data = $this->buildLegalTeamScorecardForUser(
                user: $targetUser,
                allLegalUsers: $allLegalUsers,
                allLegalTasks: $allLegalTasks,
                monthStart: $monthStart,
                monthEnd: $monthEnd,
                referenceDate: $window['reference_date']
            );
            $vm = $this->presentLegalTeamMember($data, $ctx, $effectiveViewer, $displayName);
            $vm['display_name'] = $displayName;
            $vm['raw'] = $data;

            return $vm;
        }

        if ($key === 'salon_staff') {
            $punctuality = null;
            $production = null;

            if ($staff) {
                $attRecords = Schema::hasTable('staff_attendances')
                    ? StaffAttendance::query()
                        ->where('staff_id', $staff->id)
                        ->whereDate('attendance_date', '>=', $window['period_start']->toDateString())
                        ->whereDate('attendance_date', '<=', $window['period_end']->toDateString())
                        ->get(['id', 'staff_id', 'attendance_date', 'status', 'scheduled_start_time', 'checked_in_at', 'late_minutes'])
                    : collect();

                $punctuality = StaffAttendance::summarizePunctuality($attRecords);
                $production = $this->productionService()->buildSummaryForRange(
                    $staff,
                    $window['period_start'],
                    $window['period_end']
                );
            }

            return $this->presentSalonStaff(
                displayName: $displayName,
                roleLabel: $roleLabel,
                periodLabel: $ctx['period_range_label'],
                weeklyEvaluations: $weeklyEvaluations ?? [],
                myComplaints: $myComplaints ?? [],
                ownerKey: 'salon_staff',
                punctuality: $punctuality,
                production: $production,
                daysElapsed: (int) $window['days_elapsed']
            );
        }

        // Graceful Admin / unassigned-role fallback
        $canViewKpis = $effectiveViewer->isAdmin() || $effectiveViewer->canView('kpis');

        return [
            'owner_key' => 'general',
            'initials' => $this->initialsFor($displayName),
            'name' => $displayName,
            'display_name' => $displayName,
            'role_subtitle' => $roleLabel,
            'period_label' => $ctx['period_range_label'],
            'overall_pct' => null,
            'overall_badge' => null,
            'orb_class' => 'orb-rose',
            'tag_class' => 'tag-muted',
            'columns' => 3,
            'cards' => [],
            'action_label' => $canViewKpis ? 'Open Executive KPIs' : null,
            'action_url' => $canViewKpis ? route('kpi.hub') : null,
            'empty_message' => 'No individual KPI targets are configured for this role. View team-wide scorecards in Executive KPIs.',
            'raw' => [],
        ];
    }

    /**
     * Load all SocialContentPlan day rows whose exact calendar date falls strictly within [$rangeStart, $rangeEnd].
     */
    public function inMonthContentPlans(Carbon $rangeStart, Carbon $rangeEnd): Collection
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

    public static function healthOrbClass(float $pct): string
    {
        if ($pct >= 80.0) {
            return 'orb-emerald';
        }
        if ($pct >= 50.0) {
            return 'orb-amber';
        }

        return 'orb-berry';
    }

    public static function healthBarClass(float $pct): string
    {
        if ($pct >= 80.0) {
            return 'fill-emerald';
        }
        if ($pct >= 50.0) {
            return 'fill-champagne';
        }

        return 'fill-rose-gold';
    }

    // =========================================================================
    // SECTION BUILDERS (SINGLE SOURCE OF TRUTH FOR ALL KPI FORMULAS)
    // =========================================================================

    private function resolvePeriodWindow(
        string $selectedMonth,
        Carbon $monthStart,
        Carbon $monthEnd,
        bool $isCurrentMonth,
        ?Carbon $nowOverride = null
    ): array {
        $nowQatar = $nowOverride ? $nowOverride->copy()->timezone('Asia/Qatar') : now('Asia/Qatar');
        $periodStart = $monthStart->copy()->startOfDay();
        $periodEnd = $isCurrentMonth ? $nowQatar->copy()->endOfDay() : $monthEnd->copy()->endOfDay();
        $daysInMonth = max(1, (int) $monthStart->daysInMonth);
        $daysElapsed = $isCurrentMonth ? max(1, (int) $nowQatar->day) : $daysInMonth;
        $referenceDate = $isCurrentMonth ? $nowQatar->copy() : $monthEnd->copy();

        $periodRangeLabel = $isCurrentMonth
            ? sprintf('%s – %s (MTD • Day %d/%d)', $periodStart->format('M j'), $periodEnd->format('M j, Y'), $daysElapsed, $daysInMonth)
            : sprintf('%s – %s', $periodStart->format('M j'), $periodEnd->format('M j, Y'));

        $shortPeriodBadge = sprintf('%s – %s', $periodStart->format('M j'), $periodEnd->format('M j'));

        return [
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'days_in_month' => $daysInMonth,
            'days_elapsed' => $daysElapsed,
            'reference_date' => $referenceDate,
            'period_range_label' => $periodRangeLabel,
            'short_period_badge' => $shortPeriodBadge,
        ];
    }

    private function buildSanaSection(
        Carbon $periodStart,
        Carbon $periodEnd,
        Carbon $monthStart,
        bool $isCurrentMonth,
        int $daysElapsed,
        string $shortPeriodBadge
    ): array {
        $effectiveEnd = $isCurrentMonth
            ? $periodEnd->copy()->endOfDay()
            : $monthStart->copy()->endOfMonth()->endOfDay();

        $inMonthPlans = $this->inMonthContentPlans($monthStart, $effectiveEnd);

        $firstInMonthMonday = $monthStart->copy()->startOfDay();
        while (!$firstInMonthMonday->isMonday()) {
            $firstInMonthMonday->addDay();
        }
        $firstInMonthMondayStr = $firstInMonthMonday->toDateString();

        if ($isCurrentMonth) {
            $currentMonday = now('Asia/Qatar')->startOfWeek(Carbon::MONDAY);
            $inMonthWeekStart = $currentMonday->lt($monthStart)
                ? $firstInMonthMondayStr
                : $currentMonday->toDateString();
        } else {
            $inMonthWeekStart = $firstInMonthMondayStr;
            $latestActiveWeek = $inMonthPlans
                ->filter(
                    fn (SocialContentPlan $p) => substr((string) $p->week_start_date, 0, 10) >= $firstInMonthMondayStr
                        && (
                            $p->is_reel_posted
                            || $p->are_stories_posted
                            || filled($p->reel_content)
                            || filled($p->stories_content)
                            || filled($p->reel_link)
                        )
                )
                ->max('week_start_date');

            if ($latestActiveWeek) {
                $inMonthWeekStart = substr((string) $latestActiveWeek, 0, 10);
            }
        }

        $weekPlans = Schema::hasTable('social_content_plans')
            ? SocialContentPlan::query()->where('week_start_date', $inMonthWeekStart)->get()
            : collect();

        $publishedReels = $weekPlans->filter(fn (SocialContentPlan $p) => $p->is_reel_posted && !$p->is_reel_skipped)->count();
        $publishedStories = $weekPlans->where('are_stories_posted', true)->count();

        $mtdPublishedReels = $inMonthPlans
            ->filter(fn (SocialContentPlan $p) => $p->is_reel_posted && !$p->is_reel_skipped)
            ->count();
        $mtdPublishedStories = $inMonthPlans->where('are_stories_posted', true)->count();
        $mtdItemsCompleted = $mtdPublishedReels + $mtdPublishedStories;

        $lateReplyLogs = Schema::hasTable('social_late_reply_logs')
            ? SocialLateReplyLog::with('logger:id,name')
                ->whereBetween('incident_at', [$monthStart->copy()->startOfDay(), $effectiveEnd])
                ->orderByDesc('incident_at')
                ->orderByDesc('id')
                ->get()
            : collect();

        $legacyInMonthLateReplies = (int) $inMonthPlans->sum('late_replies_count');
        $effectiveLateReplies = $lateReplyLogs->count() + $legacyInMonthLateReplies;

        $hasMtdSocialActivity = $lateReplyLogs->isNotEmpty() || (
            $inMonthPlans->isNotEmpty() && (
                $mtdItemsCompleted > 0
                || $legacyInMonthLateReplies > 0
                || $inMonthPlans->contains(
                    fn (SocialContentPlan $p) => filled($p->reel_content) || filled($p->stories_content) || filled($p->reel_link)
                )
            )
        );

        $daysInMonth = max(1, (int) $monthStart->daysInMonth);
        $completedDays = $isCurrentMonth ? max(0, $daysElapsed - 1) : $daysInMonth;
        $fullMonthStoriesTarget = $daysInMonth;
        $fullMonthReelsTarget = (int) floor(($daysInMonth * self::SANA_WEEKLY_REELS_TARGET) / 7);
        $monthlyItemsTarget = $fullMonthReelsTarget + $fullMonthStoriesTarget;
        $elapsedWeeks = max(1, min(5, (int) ceil($daysElapsed / 7)));

        if ($completedDays === 0) {
            $mtdStoriesTarget = 0;
            $mtdReelsTarget = 0;
            $mtdItemsTarget = 0;
            $sanaContentPassing = $hasMtdSocialActivity;
            $weeklyContentExecutionPct = $hasMtdSocialActivity ? 100.0 : 0.0;
        } else {
            $mtdStoriesTarget = $completedDays;
            $mtdReelsTarget = (int) floor(($completedDays * self::SANA_WEEKLY_REELS_TARGET) / 7);
            $mtdItemsTarget = $mtdReelsTarget + $mtdStoriesTarget;

            $creditedReels = min($mtdPublishedReels, $mtdReelsTarget);
            $creditedStories = min($mtdPublishedStories, $mtdStoriesTarget);

            $weeklyContentExecutionPct = !$hasMtdSocialActivity
                ? 0.0
                : ($mtdItemsTarget > 0
                    ? round(min(100.0, (($creditedReels + $creditedStories) / $mtdItemsTarget) * 100), 1)
                    : 100.0);

            $sanaContentPassing = $hasMtdSocialActivity
                && ($mtdPublishedReels >= $mtdReelsTarget)
                && ($mtdPublishedStories >= $mtdStoriesTarget);
        }

        $sanaRepliesPassing = $hasMtdSocialActivity && ($effectiveLateReplies === 0);
        $sanaRepliesScorePct = $sanaRepliesPassing ? 100.0 : 0.0;
        $sanaOverallScorePct = round(($weeklyContentExecutionPct + $sanaRepliesScorePct) / 2, 1);
        $sanaPassingCount = ($sanaContentPassing ? 1 : 0) + ($sanaRepliesPassing ? 1 : 0);
        $sanaTotalKpis = 2;
        $sanaFailingCount = $sanaTotalKpis - $sanaPassingCount;

        return [
            'owner' => 'Sana',
            'role' => 'Organic Content & Social Media Replies',
            'week_start_date' => $inMonthWeekStart,
            'in_month_week_start' => $inMonthWeekStart,
            'period_badge' => $shortPeriodBadge,
            'completed_days' => $completedDays,
            'published_reels' => $publishedReels,
            'reels_target' => self::SANA_WEEKLY_REELS_TARGET,
            'published_stories' => $publishedStories,
            'stories_target' => self::SANA_WEEKLY_STORIES_TARGET,
            'elapsed_weeks' => $elapsedWeeks,
            'monthly_items_target' => $monthlyItemsTarget,
            'mtd_reels_target' => $mtdReelsTarget,
            'mtd_stories_target' => $mtdStoriesTarget,
            'mtd_items_target' => $mtdItemsTarget,
            'cumulative_mtd_target' => $mtdItemsTarget,
            'mtd_items_completed' => $mtdItemsCompleted,
            'weekly_execution_pct' => $weeklyContentExecutionPct,
            'content_passing' => $sanaContentPassing,
            'mtd_published_reels' => $mtdPublishedReels,
            'mtd_published_stories' => $mtdPublishedStories,
            'late_replies_count' => $effectiveLateReplies,
            'late_reply_logs' => $lateReplyLogs,
            'replies_sla_passing' => $sanaRepliesPassing,
            'replies_sla_status_label' => !$hasMtdSocialActivity
                ? 'NO ACTIVITY LOGGED (0% SLA)'
                : ($sanaRepliesPassing
                    ? '100% SLA PASS (0 Late Replies)'
                    : "SLA BREACH ({$effectiveLateReplies} Reported Late " . ($effectiveLateReplies === 1 ? 'Reply' : 'Replies') . ')'),
            'overall_score_pct' => $sanaOverallScorePct,
            'passing_kpis_count' => $sanaPassingCount,
            'total_kpis_count' => $sanaTotalKpis,
            'below_floor_count' => $sanaFailingCount,
            'is_passing_all' => $sanaFailingCount === 0,
        ];
    }

    private function buildAyanSection(
        string $selectedMonth,
        Carbon $periodStart,
        Carbon $periodEnd,
        int $daysInMonth,
        int $daysElapsed
    ): array {
        $adLeadColumns = ['id', 'date', 'customer_id', 'phone', 'branch', 'ticket_amount', 'category', 'lead_id'];
        if (Schema::hasTable('ad_lead_entries') && Schema::hasColumn('ad_lead_entries', 'old_airport_amount')) {
            $adLeadColumns[] = 'old_airport_amount';
        }
        if (Schema::hasTable('ad_lead_entries') && Schema::hasColumn('ad_lead_entries', 'wakrah_amount')) {
            $adLeadColumns[] = 'wakrah_amount';
        }

        $monthAdLeads = Schema::hasTable('ad_lead_entries')
            ? AdLeadEntry::query()->whereBetween('date', [$periodStart, $periodEnd])->get($adLeadColumns)
            : collect();

        $oaBookedAdLeads = $monthAdLeads->filter(fn (AdLeadEntry $e) => $e->isBooked() && $e->branch === 'old_airport');
        $wkBookedAdLeads = $monthAdLeads->filter(fn (AdLeadEntry $e) => $e->isBooked() && $e->branch === 'wakrah');

        $oaAdRevenueQar = round((float) $monthAdLeads->sum(fn (AdLeadEntry $e) => $e->branchRevenue('old_airport')), 2);
        $wkAdRevenueQar = round((float) $monthAdLeads->sum(fn (AdLeadEntry $e) => $e->branchRevenue('wakrah')), 2);
        $totalAdRevenueQar = round($oaAdRevenueQar + $wkAdRevenueQar, 2);

        $dailyBranchAdTarget = round(self::AYAN_BRANCH_AD_REVENUE_TARGET_QAR / $daysInMonth, 2);
        $mtdBranchAdTarget = round((self::AYAN_BRANCH_AD_REVENUE_TARGET_QAR / $daysInMonth) * $daysElapsed, 0);
        $mtdCombinedAdTarget = round($mtdBranchAdTarget * 2, 0);

        $oaAdTargetPct = round(min(100.0, ($oaAdRevenueQar / self::AYAN_BRANCH_AD_REVENUE_TARGET_QAR) * 100), 1);
        $wkAdTargetPct = round(min(100.0, ($wkAdRevenueQar / self::AYAN_BRANCH_AD_REVENUE_TARGET_QAR) * 100), 1);
        $combinedAdTargetPct = round(min(100.0, ($totalAdRevenueQar / self::AYAN_COMBINED_AD_REVENUE_TARGET_QAR) * 100), 1);

        $oaAdMtdPct = min(100.0, round(($oaAdRevenueQar / max(1.0, $mtdBranchAdTarget)) * 100, 1));
        $wkAdMtdPct = min(100.0, round(($wkAdRevenueQar / max(1.0, $mtdBranchAdTarget)) * 100, 1));
        $combinedAdMtdPct = min(100.0, round(($totalAdRevenueQar / max(1.0, $mtdCombinedAdTarget)) * 100, 1));

        $totalAdLeadsCount = $monthAdLeads->count();
        $bookedAdLeadsCount = $monthAdLeads->filter(fn (AdLeadEntry $e) => $e->isBooked())->count();
        $adConversionPct = $totalAdLeadsCount > 0 ? round(($bookedAdLeadsCount / $totalAdLeadsCount) * 100, 1) : 0.0;
        $adConversionAchievementPct = round(min(100.0, ($adConversionPct / self::AYAN_AD_CONVERSION_TARGET_PCT) * 100), 1);

        $monthlyAds = Schema::hasTable('monthly_ads')
            ? KpiMonthlyAd::query()->where('plan_month', $selectedMonth)->get(['id', 'phase', 'total_budget', 'target_branch'])
            : collect();

        $scalingAdsCount = $monthlyAds->where('phase', 'Scaling')->count();
        $testingAdsCount = $monthlyAds->where('phase', 'Testing')->count();

        $oaRevPassing = ($oaAdRevenueQar >= $mtdBranchAdTarget);
        $wkRevPassing = ($wkAdRevenueQar >= $mtdBranchAdTarget);
        $ayanConvPassing = ($adConversionPct >= self::AYAN_AD_CONVERSION_TARGET_PCT);

        // Strictly 3 Paid Ads Executive KPIs: Old Airport Ad Revenue, Wakrah Ad Revenue, Ad Booking Conversion
        $ayanPassingCount = ($oaRevPassing ? 1 : 0) + ($wkRevPassing ? 1 : 0) + ($ayanConvPassing ? 1 : 0);
        $ayanTotalKpis = 3;
        $ayanFailingCount = $ayanTotalKpis - $ayanPassingCount;
        $ayanOverallScorePct = round(($oaAdMtdPct + $wkAdMtdPct + $adConversionAchievementPct) / 3, 1);

        return [
            'owner' => 'Ayan',
            'role' => 'Marketing & Ads Lead',
            'branch_target_qar' => self::AYAN_BRANCH_AD_REVENUE_TARGET_QAR,
            'combined_target_qar' => self::AYAN_COMBINED_AD_REVENUE_TARGET_QAR,
            'daily_branch_target_qar' => $dailyBranchAdTarget,
            'mtd_branch_target_qar' => $mtdBranchAdTarget,
            'mtd_combined_target_qar' => $mtdCombinedAdTarget,
            'old_airport_ad_revenue_qar' => $oaAdRevenueQar,
            'old_airport_ad_bookings' => $oaBookedAdLeads->count(),
            'old_airport_target_pct' => $oaAdTargetPct,
            'old_airport_mtd_pct' => $oaAdMtdPct,
            'old_airport_mtd_passing' => $oaRevPassing,
            'wakrah_ad_revenue_qar' => $wkAdRevenueQar,
            'wakrah_ad_bookings' => $wkBookedAdLeads->count(),
            'wakrah_target_pct' => $wkAdTargetPct,
            'wakrah_mtd_pct' => $wkAdMtdPct,
            'wakrah_mtd_passing' => $wkRevPassing,
            'total_ad_revenue_qar' => $totalAdRevenueQar,
            'combined_target_pct' => $combinedAdTargetPct,
            'combined_mtd_pct' => $combinedAdMtdPct,
            'total_ad_leads' => $totalAdLeadsCount,
            'booked_ad_leads' => $bookedAdLeadsCount,
            'ad_conversion_pct' => $adConversionPct,
            'ad_conversion_target_pct' => self::AYAN_AD_CONVERSION_TARGET_PCT,
            'ad_conversion_achievement_pct' => $adConversionAchievementPct,
            'ad_conversion_passing' => $ayanConvPassing,
            'monthly_ads_total' => $monthlyAds->count(),
            'scaling_ads_count' => $scalingAdsCount,
            'testing_ads_count' => $testingAdsCount,
            'overall_score_pct' => $ayanOverallScorePct,
            'passing_kpis_count' => $ayanPassingCount,
            'total_kpis_count' => $ayanTotalKpis,
            'below_floor_count' => $ayanFailingCount,
            'is_passing_all' => $ayanFailingCount === 0,
        ];
    }

    private function buildLadenSection(
        Carbon $periodStart,
        Carbon $periodEnd,
        Carbon $monthEnd,
        bool $isCurrentMonth,
        int $daysInMonth,
        int $daysElapsed
    ): array {
        $qatarTz = AgentBookingQuotaCalculator::QATAR_TIMEZONE;
        $referenceDate = $isCurrentMonth ? now($qatarTz) : $monthEnd->copy()->timezone($qatarTz);
        $todayBounds = AgentBookingQuotaCalculator::qatarDayBounds($referenceDate);

        $chatAgentIds = AgentBookingQuotaCalculator::allChatAgentUserIds();
        $todayBookingsCount = 0;
        $mtdBookingsCount = 0;

        if ($chatAgentIds->isNotEmpty()) {
            $dedupedMtdAppointments = AgentBookingQuotaCalculator::fetchForRange(
                $chatAgentIds,
                $periodStart,
                $periodEnd
            );
            $mtdBookingsCount = $dedupedMtdAppointments->count();
            $todayBookingsCount = $dedupedMtdAppointments
                ->filter(fn (Appointment $appt) => AgentBookingQuotaCalculator::isCreatedWithinBounds($appt, $todayBounds))
                ->count();
        }

        $dailyTarget = self::LADEN_DAILY_BOOKING_QUOTA;
        $fullMonthTargetBookings = $dailyTarget * $daysInMonth;
        $mtdTargetBookings = $dailyTarget * $daysElapsed;
        $todayBookingQuotaPct = round(min(100.0, ($todayBookingsCount / $dailyTarget) * 100), 1);
        $mtdBookingQuotaPct = min(100.0, round(($mtdBookingsCount / max(1, $mtdTargetBookings)) * 100, 1));
        $ladenBookingPassing = ($mtdBookingsCount >= $mtdTargetBookings);
        $bookingStatusLabel = $mtdBookingQuotaPct >= 100.0
            ? 'ON TARGET'
            : ($mtdBookingQuotaPct >= 85.0 ? 'NEAR TARGET' : 'BELOW QUOTA');

        // KPI 2: Agent Chat Evaluation Score (Target: >= 85%)
        $monthChatEvals = Schema::hasTable('kpi_chat_evaluations')
            ? KpiChatEvaluation::query()
                ->whereBetween('evaluation_date', [$periodStart, $periodEnd])
                ->get(['id', 'agent_id', 'percentage', 'total_score'])
            : collect();

        $chatEvalsCount = $monthChatEvals->count();
        $chatEvalAvgPct = $chatEvalsCount > 0
            ? round((float) $monthChatEvals->avg('percentage'), 1)
            : 0.0;
        $ladenChatPassing = ($chatEvalsCount > 0 && $chatEvalAvgPct >= self::LADEN_CHAT_EVAL_TARGET_PCT);
        $chatEvalAchievementPct = round(min(100.0, ($chatEvalAvgPct / self::LADEN_CHAT_EVAL_TARGET_PCT) * 100), 1);
        $chatStatusLabel = $ladenChatPassing ? 'PASS' : 'BELOW TARGET';

        // KPI 3: Lead Management & Conversion Rate (Target: >= 30%)
        $monthLeads = Schema::hasTable('leads')
            ? Lead::with('appointment:id,status')
                ->whereBetween('created_at', [$periodStart, $periodEnd])
                ->get(['id', 'appointment_id', 'needful_done', 'assigned_agent_id', 'next_followup_date'])
            : collect();

        $totalLeadsCount = $monthLeads->count();
        $bookedLeadsCount = $monthLeads->filter(fn (Lead $lead) => $lead->isBookedConversion())->count();
        $leadConversionPct = $totalLeadsCount > 0
            ? round(($bookedLeadsCount / $totalLeadsCount) * 100, 1)
            : 0.0;
        $ladenLeadConvPassing = ($totalLeadsCount > 0 && $leadConversionPct >= self::LADEN_LEAD_CONVERSION_TARGET_PCT);
        $leadConvAchievementPct = round(min(100.0, ($leadConversionPct / self::LADEN_LEAD_CONVERSION_TARGET_PCT) * 100), 1);
        $leadStatusLabel = $ladenLeadConvPassing ? 'ON TRACK' : 'BELOW FLOOR';

        $overdueFollowupsCount = Schema::hasTable('leads')
            ? Lead::query()->overdue()->count()
            : 0;

        // KPI 4: Complaint Resolution SLA (<= 48 Hours) — includes unresolved complaints carried over from prior months
        $complaintStats = $this->computeComplaintSlaMetrics(
            periodStart: $periodStart,
            periodEnd: $periodEnd,
            isCurrentMonth: $isCurrentMonth,
            branch: null,
            requireZeroOpenToPass: false
        );

        $totalComplaintsCount = $complaintStats['total_complaints_count'];
        $carriedOverComplaintsCount = $complaintStats['carried_over_complaints_count'];
        $carriedOverOpenCount = $complaintStats['carried_over_open_complaints_count'];
        $resolvedWithin48hCount = $complaintStats['resolved_within_48h_count'];
        $breachingResolvedCount = $complaintStats['breaching_resolved_count'];
        $openWithin48hCount = $complaintStats['open_within_48h_count'];
        $openComplaintsCount = $complaintStats['open_complaints_count'];
        $breachingOpenCount = $complaintStats['breaching_open_count'];
        $oldestOpenAgeHours = $complaintStats['oldest_open_age_hours'];
        $compliantComplaintsCount = $complaintStats['compliant_complaints_count'];
        $complaintSlaPct = $complaintStats['complaint_sla_pct'];
        $ladenComplaintPassing = $complaintStats['complaint_passing'];

        $ladenPassingCount = ($ladenBookingPassing ? 1 : 0)
            + ($ladenChatPassing ? 1 : 0)
            + ($ladenLeadConvPassing ? 1 : 0)
            + ($ladenComplaintPassing ? 1 : 0);
        $ladenTotalKpis = 4;
        $ladenFailingCount = $ladenTotalKpis - $ladenPassingCount;

        $ladenOverallScorePct = round((
            $mtdBookingQuotaPct +
            $chatEvalAchievementPct +
            $leadConvAchievementPct +
            $complaintSlaPct
        ) / 4, 1);

        return [
            'owner' => 'Laden',
            'role' => 'Customer Service, Bookings, Chat Quality & Complaints SLA',
            'daily_booking_target' => $dailyTarget,
            'today_bookings_count' => $todayBookingsCount,
            'today_booking_quota_pct' => $todayBookingQuotaPct,
            'mtd_bookings_count' => $mtdBookingsCount,
            'mtd_target_bookings' => $mtdTargetBookings,
            'full_month_target_bookings' => $fullMonthTargetBookings,
            'mtd_booking_quota_pct' => $mtdBookingQuotaPct,
            'booking_status_label' => $bookingStatusLabel,
            'booking_passing' => $ladenBookingPassing,
            'chat_eval_target_pct' => self::LADEN_CHAT_EVAL_TARGET_PCT,
            'chat_evals_count' => $chatEvalsCount,
            'total_evaluations_count' => $chatEvalsCount,
            'chat_eval_avg_pct' => $chatEvalAvgPct,
            'average_score_percent' => $chatEvalAvgPct,
            'chat_eval_achievement_pct' => $chatEvalAchievementPct,
            'chat_status_label' => $chatStatusLabel,
            'chat_passing' => $ladenChatPassing,
            'lead_conversion_target_pct' => self::LADEN_LEAD_CONVERSION_TARGET_PCT,
            'total_leads_count' => $totalLeadsCount,
            'booked_leads_count' => $bookedLeadsCount,
            'lead_conversion_pct' => $leadConversionPct,
            'lead_conv_achievement_pct' => $leadConvAchievementPct,
            'lead_status_label' => $leadStatusLabel,
            'lead_conv_passing' => $ladenLeadConvPassing,
            'overdue_followups_count' => $overdueFollowupsCount,
            'complaint_sla_hours' => self::LADEN_COMPLAINT_SLA_HOURS,
            'total_complaints_count' => $totalComplaintsCount,
            'carried_over_complaints_count' => $carriedOverComplaintsCount,
            'carried_over_open_complaints_count' => $carriedOverOpenCount,
            'resolved_within_48h_count' => $resolvedWithin48hCount,
            'breaching_resolved_count' => $breachingResolvedCount,
            'open_within_48h_count' => $openWithin48hCount,
            'open_complaints_count' => $openComplaintsCount,
            'breaching_open_count' => $breachingOpenCount,
            'oldest_open_age_hours' => $oldestOpenAgeHours,
            'complaint_sla_pct' => $complaintSlaPct,
            'complaint_sla_label' => $totalComplaintsCount === 0
                ? '100% — 0 Complaints'
                : "{$compliantComplaintsCount} / {$totalComplaintsCount} Within 48h SLA ({$complaintSlaPct}%)",
            'complaint_passing' => $ladenComplaintPassing,
            'overall_score_pct' => $ladenOverallScorePct,
            'passing_kpis_count' => $ladenPassingCount,
            'total_kpis_count' => $ladenTotalKpis,
            'below_floor_count' => $ladenFailingCount,
            'is_passing_all' => $ladenFailingCount === 0,
        ];
    }

    private function buildChatAgentScorecard(
        string $owner,
        string $role,
        Carbon $periodStart,
        Carbon $periodEnd,
        Carbon $referenceDate,
        int $daysElapsed,
        int $daysInMonth,
        ?User $exactUser = null
    ): array {
        $agentUserIds = AgentBookingQuotaCalculator::resolveAgentUserIds($owner, $exactUser);

        return $this->buildChatAgentScorecardForUserIds(
            owner: $owner,
            role: $role,
            agentUserIds: $agentUserIds,
            periodStart: $periodStart,
            periodEnd: $periodEnd,
            referenceDate: $referenceDate,
            daysElapsed: $daysElapsed,
            daysInMonth: $daysInMonth
        );
    }

    private function buildChatAgentScorecardForUserIds(
        string $owner,
        string $role,
        Collection $agentUserIds,
        Carbon $periodStart,
        Carbon $periodEnd,
        Carbon $referenceDate,
        int $daysElapsed,
        int $daysInMonth
    ): array {
        $dailyTarget = self::AGENT_DAILY_BOOKING_QUOTA;
        $agentMtdTarget = $dailyTarget * $daysElapsed;
        $agentFullMonthTarget = $dailyTarget * $daysInMonth;
        $todayBounds = AgentBookingQuotaCalculator::qatarDayBounds($referenceDate);

        $todayBookings = 0;
        $todayPendingTimeCount = 0;
        $mtdBookings = 0;

        if ($agentUserIds->isNotEmpty()) {
            $dedupedMtdAppointments = AgentBookingQuotaCalculator::fetchForRange(
                $agentUserIds,
                $periodStart,
                $periodEnd
            );
            $mtdBookings = $dedupedMtdAppointments->count();
            $todayAppointments = $dedupedMtdAppointments
                ->filter(fn (Appointment $appt) => AgentBookingQuotaCalculator::isCreatedWithinBounds($appt, $todayBounds));
            $todayBookings = $todayAppointments->count();
            $todayPendingTimeCount = $todayAppointments
                ->filter(fn (Appointment $appt) => AgentBookingQuotaCalculator::isPendingTime($appt))
                ->count();
        }

        $todayAttainmentPct = min(100.0, round(($todayBookings / $dailyTarget) * 100, 1));
        $mtdAttainmentPct = min(100.0, round(($mtdBookings / max(1, $agentMtdTarget)) * 100, 1));
        $dailyAvgPace = round($mtdBookings / max(1, $daysInMonth), 1);
        $dailyAvgPct = min(100.0, round(($dailyAvgPace / $dailyTarget) * 100, 1));
        $isPassing = ($mtdBookings >= $agentMtdTarget);

        return [
            'owner' => $owner,
            'role' => $role,
            'agent_user_id' => $agentUserIds->first(),
            'daily_target' => $dailyTarget,
            'today_bookings' => $todayBookings,
            'today_pending_time_count' => $todayPendingTimeCount,
            'today_attainment_pct' => $todayAttainmentPct,
            'today_remaining_needed' => max(0, $dailyTarget - $todayBookings),
            'daily_avg_pace' => $dailyAvgPace,
            'daily_avg_pct' => $dailyAvgPct,
            'mtd_bookings' => $mtdBookings,
            'mtd_target' => $agentMtdTarget,
            'full_month_target' => $agentFullMonthTarget,
            'mtd_attainment_pct' => $mtdAttainmentPct,
            'booking_passing' => $isPassing,
            'overall_score_pct' => $mtdAttainmentPct,
            'passing_kpis_count' => $isPassing ? 1 : 0,
            'total_kpis_count' => 1,
            'below_floor_count' => $isPassing ? 0 : 1,
            'is_passing_all' => $isPassing,
        ];
    }

    private function buildBranchManagerScorecard(
        string $owner,
        string $role,
        string $branch,
        Carbon $periodStart,
        Carbon $periodEnd,
        bool $isCurrentMonth
    ): array {
        $nowQatar = now('Asia/Qatar');

        $activeBranchStaffCount = Staff::salonEvaluatable($branch, $periodEnd->toDateString())->count();

        $allMondays = [];
        foreach (CarbonPeriod::create($periodStart->copy()->startOfDay(), $periodEnd->copy()->startOfDay()) as $day) {
            if ($day->isMonday()) {
                $allMondays[] = $day->toDateString();
            }
        }

        $evalRows = Schema::hasTable('kpi_staff_evaluations')
            ? KpiStaffEvaluation::query()
                ->where('branch', $branch)
                ->whereDate('evaluation_date', '>=', $periodStart->toDateString())
                ->whereDate('evaluation_date', '<=', $periodEnd->toDateString())
                ->get(['staff_id', 'evaluation_date'])
            : collect();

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
                        $evalMondayStr = Carbon::parse($e->evaluation_date, 'Asia/Qatar')
                            ->startOfWeek(Carbon::MONDAY)
                            ->toDateString();

                        return $evalMondayStr === $mondayStr
                            && in_array((int) $e->staff_id, $eligibleIds, true);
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

        $currentWeekMondayStr = $nowQatar->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
        $inMonTueGrace = $isCurrentMonth
            && ($nowQatar->isMonday() || $nowQatar->isTuesday())
            && isset($perMondayStats[$currentWeekMondayStr]);

        if (empty($allMondays)) {
            $countedMondays = 0;
            $expectedEvaluationsMtd = 0;
            $completedEvaluationsMtd = 0;
            $evalCompliancePct = 0.0;
            $evalCompliancePassing = false;
        } elseif ($inMonTueGrace && !$perMondayStats[$currentWeekMondayStr]['is_complete']) {
            $priorStats = array_filter(
                $perMondayStats,
                fn (array $stat, string $mondayKey) => $mondayKey !== $currentWeekMondayStr,
                ARRAY_FILTER_USE_BOTH
            );

            if (!empty($priorStats)) {
                $countedMondays = count($priorStats);
                $expectedEvaluationsMtd = array_sum(array_column($priorStats, 'expected'));
                $completedEvaluationsMtd = array_sum(array_column($priorStats, 'completed'));
                $evalCompliancePct = $expectedEvaluationsMtd > 0
                    ? min(100.0, round(($completedEvaluationsMtd / $expectedEvaluationsMtd) * 100, 1))
                    : 0.0;
                $evalCompliancePassing = ($expectedEvaluationsMtd > 0 && $completedEvaluationsMtd >= $expectedEvaluationsMtd);
            } else {
                $currentStat = $perMondayStats[$currentWeekMondayStr];
                $countedMondays = 1;
                $expectedEvaluationsMtd = $currentStat['expected'];
                $completedEvaluationsMtd = $currentStat['completed'];
                $evalCompliancePct = $expectedEvaluationsMtd > 0
                    ? min(100.0, round(($completedEvaluationsMtd / $expectedEvaluationsMtd) * 100, 1))
                    : 0.0;
                $evalCompliancePassing = ($expectedEvaluationsMtd > 0);
            }
        } else {
            $countedMondays = count($perMondayStats);
            $expectedEvaluationsMtd = array_sum(array_column($perMondayStats, 'expected'));
            $completedEvaluationsMtd = array_sum(array_column($perMondayStats, 'completed'));
            $evalCompliancePct = $expectedEvaluationsMtd > 0
                ? min(100.0, round(($completedEvaluationsMtd / $expectedEvaluationsMtd) * 100, 1))
                : 0.0;
            $evalCompliancePassing = ($expectedEvaluationsMtd > 0 && $completedEvaluationsMtd >= $expectedEvaluationsMtd);
        }

        // KPI 2: Branch Mystery Shopper Average (Target: >= 85.0%)
        $audits = Schema::hasTable('branch_evaluations')
            ? BranchEvaluation::query()
                ->where('branch', $branch)
                ->whereDate('evaluation_date', '>=', $periodStart->toDateString())
                ->whereDate('evaluation_date', '<=', $periodEnd->toDateString())
                ->get(['id', 'percentage', 'total_score', 'grade', 'evaluation_date'])
            : collect();

        $auditsCountMtd = $audits->count();
        $mysteryShopperAvgPct = $auditsCountMtd > 0
            ? round((float) $audits->avg('percentage'), 1)
            : 0.0;

        $mysteryShopperAttainmentPct = $auditsCountMtd > 0
            ? min(100.0, round(($mysteryShopperAvgPct / self::BRANCH_MYSTERY_SHOPPER_TARGET_PCT) * 100, 1))
            : 0.0;

        $mysteryShopperPassing = ($auditsCountMtd > 0 && $mysteryShopperAvgPct >= self::BRANCH_MYSTERY_SHOPPER_TARGET_PCT);

        // KPI 3: Branch Complaints Resolution SLA (<= 48h, strictly branch-scoped, with prior-month carry-over)
        $complaints = $this->computeBranchComplaintSlaMetrics($branch, $periodStart, $periodEnd, $isCurrentMonth);
        $complaintSlaPct = (float) $complaints['complaint_sla_pct'];
        $complaintPassing = (bool) $complaints['complaint_passing'];

        // KPI 4 (conditional when stock items configured): Branch-Scoped Stock Management Health & MTD Activity
        $stock = $this->computeBranchStockMetrics($branch, $periodStart, $periodEnd);
        $hasStockData = (bool) $stock['has_stock_data'];
        $stockHealthPct = $stock['stock_health_pct'];
        $stockPassing = (bool) $stock['stock_passing'];

        if ($hasStockData && $stockHealthPct !== null) {
            $passingCount = ($evalCompliancePassing ? 1 : 0)
                + ($mysteryShopperPassing ? 1 : 0)
                + ($complaintPassing ? 1 : 0)
                + ($stockPassing ? 1 : 0);
            $totalKpis = 4;
            $overallPct = round(($evalCompliancePct + $mysteryShopperAttainmentPct + $complaintSlaPct + (float) $stockHealthPct) / 4, 1);
        } else {
            $passingCount = ($evalCompliancePassing ? 1 : 0)
                + ($mysteryShopperPassing ? 1 : 0)
                + ($complaintPassing ? 1 : 0);
            $totalKpis = 3;
            $overallPct = round(($evalCompliancePct + $mysteryShopperAttainmentPct + $complaintSlaPct) / 3, 1);
        }
        $failingCount = $totalKpis - $passingCount;

        return [
            'owner' => $owner,
            'role' => $role,
            'branch' => $branch,
            'active_staff_count' => $activeBranchStaffCount,
            'mondays_elapsed_count' => $countedMondays,
            'expected_evaluations_mtd' => $expectedEvaluationsMtd,
            'completed_evaluations_mtd' => $completedEvaluationsMtd,
            'eval_compliance_pct' => $evalCompliancePct,
            'eval_compliance_passing' => $evalCompliancePassing,
            'audits_count_mtd' => $auditsCountMtd,
            'mystery_shopper_avg_pct' => $mysteryShopperAvgPct,
            'mystery_shopper_target_pct' => self::BRANCH_MYSTERY_SHOPPER_TARGET_PCT,
            'mystery_shopper_attainment_pct' => $mysteryShopperAttainmentPct,
            'mystery_shopper_passing' => $mysteryShopperPassing,
            'total_complaints_count' => $complaints['total_complaints_count'],
            'carried_over_complaints_count' => $complaints['carried_over_complaints_count'],
            'carried_over_open_complaints_count' => $complaints['carried_over_open_complaints_count'],
            'resolved_within_48h_count' => $complaints['resolved_within_48h_count'],
            'breaching_resolved_count' => $complaints['breaching_resolved_count'],
            'open_complaints_count' => $complaints['open_complaints_count'],
            'breaching_open_count' => $complaints['breaching_open_count'],
            'oldest_open_age_hours' => $complaints['oldest_open_age_hours'],
            'complaint_sla_pct' => $complaintSlaPct,
            'complaint_passing' => $complaintPassing,
            'stock_branch' => $stock['stock_branch'],
            'stock_has_data' => $hasStockData,
            'stock_tracked_items_count' => $stock['tracked_items_count'],
            'stock_healthy_count' => $stock['healthy_count'],
            'stock_low_count' => $stock['low_stock_count'],
            'stock_out_of_stock_count' => $stock['out_of_stock_count'],
            'stock_health_pct' => $stockHealthPct,
            'stock_target_pct' => self::BRANCH_STOCK_HEALTH_TARGET_PCT,
            'stock_passing' => $stockPassing,
            'stock_movements_mtd' => $stock['movements_mtd'],
            'stock_audits_submitted_mtd' => $stock['audits_submitted_mtd'],
            'stock_audits_total_mtd' => $stock['audits_total_mtd'],
            'stock_updates_mtd' => $stock['updates_mtd'],
            'overall_score_pct' => $overallPct,
            'passing_kpis_count' => $passingCount,
            'total_kpis_count' => $totalKpis,
            'below_floor_count' => $failingCount,
            'is_passing_all' => $failingCount === 0,
        ];
    }

    /**
     * Public helper for Home Dashboard (`DashboardScorecardBuilder`) & Branch Managers
     * so Branch Complaints SLA + prior-month carry-over math has a single source of truth.
     *
     * @return array<string, mixed>
     */
    public function computeBranchComplaintSlaMetrics(
        string $branch,
        Carbon $periodStart,
        Carbon $periodEnd,
        bool $isCurrentMonth
    ): array {
        return $this->computeComplaintSlaMetrics(
            periodStart: $periodStart,
            periodEnd: $periodEnd,
            isCurrentMonth: $isCurrentMonth,
            branch: $branch,
            requireZeroOpenToPass: true
        );
    }

    /**
     * Shared Complaint Resolution SLA evaluator (<= 48h) with unresolved prior-month carry-over.
     * - When `$branch === null` (Laden): company-wide complaints; current-month open < 48h stays compliant,
     *   while carried-over open or > 48h open complaints breach SLA until resolved.
     * - When `$branch !== null` & `$requireZeroOpenToPass === true` (Branch Managers): strictly branch-scoped;
     *   passes (100%) ONLY when `open_complaints_count === 0` AND all resolved complaints met <= 48h SLA.
     *
     * @return array<string, mixed>
     */
    private function computeComplaintSlaMetrics(
        Carbon $periodStart,
        Carbon $periodEnd,
        bool $isCurrentMonth,
        ?string $branch = null,
        bool $requireZeroOpenToPass = false
    ): array {
        $periodStartDate = $periodStart->toDateString();
        $periodEndDate = $periodEnd->toDateString();
        $periodStartTs = $periodStart->copy()->startOfDay();
        $periodEndTs = $periodEnd->copy()->endOfDay();
        $evalCutoff = $isCurrentMonth ? now() : $periodEndTs->copy();

        $branchAliases = null;
        if ($branch !== null) {
            $normalizedBranch = strtolower(trim($branch));
            $branchAliases = in_array($normalizedBranch, ['wakrah', 'al_wakrah'], true)
                ? ['wakrah', 'al_wakrah']
                : [$normalizedBranch];
        }

        $candidateComplaints = Schema::hasTable('staff_complaints')
            ? StaffComplaint::with('notices')
                ->when($branchAliases !== null, fn ($q) => $q->whereIn('branch', $branchAliases))
                ->where(function ($q) use ($periodStartDate, $periodEndDate, $periodStartTs, $periodEndTs) {
                    // 1. Created / dated inside the selected month
                    $q->where(function ($inMonth) use ($periodStartDate, $periodEndDate, $periodStartTs, $periodEndTs) {
                        $inMonth->where(function ($byDate) use ($periodStartDate, $periodEndDate) {
                            $byDate->whereNotNull('complaint_date')
                                ->whereDate('complaint_date', '>=', $periodStartDate)
                                ->whereDate('complaint_date', '<=', $periodEndDate);
                        })->orWhere(function ($byCreated) use ($periodStartTs, $periodEndTs) {
                            $byCreated->whereNull('complaint_date')
                                ->whereBetween('created_at', [$periodStartTs, $periodEndTs]);
                        });
                    })
                    // 2. OR created / dated in a previous month AND still unresolved or resolved during/after the selected month
                    ->orWhere(function ($prior) use ($periodStartDate, $periodStartTs) {
                        $prior->where(function ($beforeMonth) use ($periodStartDate, $periodStartTs) {
                            $beforeMonth->where(function ($d) use ($periodStartDate) {
                                $d->whereNotNull('complaint_date')
                                    ->whereDate('complaint_date', '<', $periodStartDate);
                            })->orWhere(function ($c) use ($periodStartTs) {
                                $c->whereNull('complaint_date')
                                    ->where('created_at', '<', $periodStartTs);
                            });
                        })->where(function ($activeInMonth) use ($periodStartTs) {
                            $activeInMonth->where(function ($openQ) {
                                $openQ->whereNull('resolved_at')
                                    ->whereNull('is_staff_mistake');
                            })->orWhere('resolved_at', '>=', $periodStartTs)
                                ->orWhere(function ($legacyResolved) use ($periodStartTs) {
                                    $legacyResolved->whereNull('resolved_at')
                                        ->whereNotNull('is_staff_mistake')
                                        ->where('updated_at', '>=', $periodStartTs);
                                });
                        });
                    });
                })
                ->get()
            : collect();

        $totalComplaintsCount = 0;
        $carriedOverComplaintsCount = 0;
        $carriedOverOpenCount = 0;
        $resolvedWithin48hCount = 0;
        $breachingResolvedCount = 0;
        $openWithin48hCount = 0;
        $openComplaintsCount = 0;
        $breachingOpenCount = 0;
        $oldestOpenAgeHours = 0;

        foreach ($candidateComplaints as $complaint) {
            $complaintDateStr = $complaint->complaint_date
                ? Carbon::parse($complaint->complaint_date)->toDateString()
                : ($complaint->created_at ? Carbon::parse($complaint->created_at)->toDateString() : $periodStartDate);

            $isCarriedOver = $complaintDateStr < $periodStartDate;

            if (filled($complaint->complaint_time)) {
                $slaStartAt = Carbon::parse($complaintDateStr . ' ' . trim((string) $complaint->complaint_time));
            } elseif ($complaint->created_at && Carbon::parse($complaint->created_at)->toDateString() === $complaintDateStr) {
                $slaStartAt = Carbon::parse($complaint->created_at);
            } else {
                $slaStartAt = Carbon::parse($complaintDateStr)->startOfDay();
                if ($complaint->created_at && Carbon::parse($complaint->created_at)->lt($slaStartAt)) {
                    $slaStartAt = Carbon::parse($complaint->created_at);
                }
            }

            $isResolvedEver = ($complaint->resolved_at !== null || $complaint->is_staff_mistake !== null || $complaint->notices->isNotEmpty());
            $resolvedAt = null;
            $isResolvedAsOfPeriod = false;

            if ($isResolvedEver) {
                $resolvedAt = $complaint->resolved_at
                    ? Carbon::parse($complaint->resolved_at)
                    : ($complaint->updated_at ? Carbon::parse($complaint->updated_at) : $slaStartAt);

                // Prior-month complaint already resolved BEFORE the selected month started does NOT carry over
                if ($isCarriedOver && $resolvedAt->lt($periodStartTs)) {
                    continue;
                }

                $isResolvedAsOfPeriod = $isCurrentMonth
                    ? $resolvedAt->lte($periodEndTs)
                    : $resolvedAt->lte($evalCutoff);
            }

            $totalComplaintsCount++;
            if ($isCarriedOver) {
                $carriedOverComplaintsCount++;
            }

            if ($isResolvedAsOfPeriod && $resolvedAt !== null) {
                $resolutionHours = max(0.0, $slaStartAt->diffInMinutes($resolvedAt, false) / 60.0);
                if ($resolutionHours <= self::LADEN_COMPLAINT_SLA_HOURS) {
                    $resolvedWithin48hCount++;
                } else {
                    $breachingResolvedCount++;
                }
            } else {
                $openComplaintsCount++;
                if ($isCarriedOver) {
                    $carriedOverOpenCount++;
                }
                $openElapsedHours = max(0.0, $slaStartAt->diffInMinutes($evalCutoff, false) / 60.0);
                $ageHours = (int) floor($openElapsedHours);
                if ($ageHours > $oldestOpenAgeHours) {
                    $oldestOpenAgeHours = $ageHours;
                }

                if ($requireZeroOpenToPass || $isCarriedOver || $openElapsedHours > self::LADEN_COMPLAINT_SLA_HOURS) {
                    $breachingOpenCount++;
                } else {
                    $openWithin48hCount++;
                }
            }
        }

        $compliantComplaintsCount = $requireZeroOpenToPass
            ? $resolvedWithin48hCount
            : ($resolvedWithin48hCount + $openWithin48hCount);

        $complaintSlaPct = $totalComplaintsCount > 0
            ? round(($compliantComplaintsCount / $totalComplaintsCount) * 100, 1)
            : 100.0;

        $complaintPassing = $requireZeroOpenToPass
            ? ($openComplaintsCount === 0 && $breachingResolvedCount === 0)
            : ($breachingResolvedCount === 0 && $breachingOpenCount === 0 && $carriedOverOpenCount === 0);

        return [
            'total_complaints_count' => $totalComplaintsCount,
            'carried_over_complaints_count' => $carriedOverComplaintsCount,
            'carried_over_open_complaints_count' => $carriedOverOpenCount,
            'resolved_within_48h_count' => $resolvedWithin48hCount,
            'breaching_resolved_count' => $breachingResolvedCount,
            'open_within_48h_count' => $openWithin48hCount,
            'open_complaints_count' => $openComplaintsCount,
            'breaching_open_count' => $breachingOpenCount,
            'oldest_open_age_hours' => $oldestOpenAgeHours,
            'compliant_complaints_count' => $compliantComplaintsCount,
            'complaint_sla_pct' => $complaintSlaPct,
            'complaint_passing' => $complaintPassing,
        ];
    }

    /**
     * Compute real database-backed branch stock health & MTD stock activity strictly
     * isolated to one branch (`old_airport` or `al_wakrah`).
     *
     * @return array<string, mixed>
     */
    private function computeBranchStockMetrics(string $branch, Carbon $periodStart, Carbon $periodEnd): array
    {
        $stockBranch = StockWeek::normalizeBranch($branch) ?? 'old_airport';

        $empty = [
            'stock_branch' => $stockBranch,
            'has_stock_data' => false,
            'tracked_items_count' => 0,
            'healthy_count' => 0,
            'low_stock_count' => 0,
            'out_of_stock_count' => 0,
            'stock_health_pct' => null,
            'stock_passing' => false,
            'movements_mtd' => 0,
            'audits_submitted_mtd' => 0,
            'audits_total_mtd' => 0,
            'updates_mtd' => 0,
        ];

        if (
            !Schema::hasTable('stock_items')
            || !Schema::hasTable('stock_weeks')
            || !Schema::hasTable('stock_week_entries')
        ) {
            return $empty;
        }

        $latestWeek = StockWeek::query()
            ->with('entries')
            ->where('branch', $stockBranch)
            ->whereDate('week_start_date', '<=', $periodEnd->toDateString())
            ->orderByDesc('week_start_date')
            ->orderByDesc('id')
            ->first();

        $entriesByItemId = $latestWeek
            ? $latestWeek->entries->keyBy('stock_item_id')
            : collect();

        $activeItems = StockItem::query()
            ->where('is_active', true)
            ->get(['id', 'name', 'par_level_old_airport', 'par_level_al_wakrah', 'is_active']);

        $healthyCount = 0;
        $lowStockCount = 0;
        $outOfStockCount = 0;

        foreach ($activeItems as $item) {
            /** @var StockWeekEntry|null $entry */
            $entry = $entriesByItemId->get($item->id);
            $par = $item->parForBranch($stockBranch);

            // Strict branch scoping: count only items tracked in this branch's weekly sheet or configured with a par level for this branch
            if (!$entry && $par <= 0.0) {
                continue;
            }

            $qty = $entry ? $entry->currentEffectiveQty() : 0.0;
            if ($qty <= 0.0001) {
                $outOfStockCount++;
            } elseif ($par > 0.0 && $qty < $par) {
                $lowStockCount++;
            } else {
                $healthyCount++;
            }
        }

        $trackedCount = $healthyCount + $lowStockCount + $outOfStockCount;
        $hasStockData = $trackedCount > 0;
        $stockHealthPct = $hasStockData ? round(($healthyCount / $trackedCount) * 100, 1) : null;
        $stockPassing = $hasStockData && $stockHealthPct >= self::BRANCH_STOCK_HEALTH_TARGET_PCT;

        // MTD stock activity strictly scoped to $stockBranch within [$periodStart, $periodEnd]
        $movementsMtd = Schema::hasTable('stock_movements')
            ? StockMovement::query()
                ->where('branch', $stockBranch)
                ->whereBetween('created_at', [$periodStart, $periodEnd])
                ->count()
            : 0;

        $monthWeeks = StockWeek::query()
            ->where('branch', $stockBranch)
            ->whereDate('week_start_date', '<=', $periodEnd->toDateString())
            ->whereDate('week_end_date', '>=', $periodStart->toDateString())
            ->get(['id', 'status']);

        $auditsTotalMtd = $monthWeeks->count();
        $auditsSubmittedMtd = $monthWeeks
            ->whereIn('status', [StockWeek::STATUS_SUBMITTED, StockWeek::STATUS_APPROVED])
            ->count();

        $updatesMtd = $movementsMtd + $auditsSubmittedMtd;
        if ($updatesMtd === 0 && $monthWeeks->isNotEmpty()) {
            $updatesMtd = StockWeekEntry::query()
                ->whereIn('stock_week_id', $monthWeeks->pluck('id'))
                ->whereNotNull('closing_qty')
                ->whereBetween('updated_at', [$periodStart, $periodEnd])
                ->count();
        }

        return [
            'stock_branch' => $stockBranch,
            'has_stock_data' => $hasStockData,
            'tracked_items_count' => $trackedCount,
            'healthy_count' => $healthyCount,
            'low_stock_count' => $lowStockCount,
            'out_of_stock_count' => $outOfStockCount,
            'stock_health_pct' => $stockHealthPct,
            'stock_passing' => $stockPassing,
            'movements_mtd' => $movementsMtd,
            'audits_submitted_mtd' => $auditsSubmittedMtd,
            'audits_total_mtd' => $auditsTotalMtd,
            'updates_mtd' => $updatesMtd,
        ];
    }

    /**
     * Resolve active branch manager display name dynamically from active users by role + branch,
     * falling back cleanly to the canonical branch manager name when no user record exists yet.
     */
    private function resolveBranchManagerDisplayName(string $branch, string $fallback): string
    {
        if (!Schema::hasTable('users')) {
            return $fallback;
        }

        $candidates = User::query()
            ->with('staff:id,user_id,name,branch,is_remote')
            ->where('is_active', true)
            ->withAnyRole(['salon_manager', 'manager'])
            ->orderByRaw("CASE WHEN role = 'salon_manager' THEN 0 ELSE 1 END asc")
            ->orderBy('id')
            ->get(['id', 'name', 'email', 'role', 'additional_roles', 'is_active']);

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
     * Resolve active Ops Lead display name dynamically from active `ops_lead` users,
     * falling back cleanly to 'Arbab' when no active user record exists yet.
     */
    private function resolveOpsLeadDisplayName(string $fallback = 'Arbab'): string
    {
        if (!Schema::hasTable('users')) {
            return $fallback;
        }

        $opsUser = User::query()
            ->with('staff:id,user_id,name')
            ->where('is_active', true)
            ->whereRaw("LOWER(TRIM(COALESCE(role, ''))) = 'ops_lead'")
            ->orderBy('id')
            ->first(['id', 'name', 'email', 'role', 'is_active']);

        if (!$opsUser) {
            return $fallback;
        }

        $fullName = trim((string) ($opsUser->staff?->name ?: $opsUser->name));
        if ($fullName === '') {
            return $fallback;
        }

        $firstWord = explode(' ', $fullName)[0] ?? $fullName;
        if (strcasecmp($firstWord, $fallback) === 0) {
            return $fallback;
        }

        return $fullName;
    }

    /**
     * Build the Ops Lead (`ops_lead` / Arbab) Remote Team KPI Attainment Scorecard.
     * Auto-syncs 100% from existing live remote team scorecards (zero duplicate math):
     *   1. Marketing & Ads Lead (Ayan — 3 Paid Ads KPIs)
     *   2. Customer Service & Sales Lead (Laden — 4 CS/Sales KPIs, incl. carried-over complaints)
     *   3. Social Media Editor (100-point scorecard; >= 85 Target Met = Passing)
     *   4. Social Media Agent (100-point scorecard; >= 85 Target Met = Passing)
     *
     * Strict Pass Rule: Ops Lead passes ONLY when 100% of tracked remote teams are passing.
     *
     * @param  array<string, mixed>  $ayanData
     * @param  array<string, mixed>  $ladenData
     * @param  list<array<string, mixed>>  $socialMediaRows
     * @return array<string, mixed>
     */
    private function buildArbabSection(
        string $selectedMonth,
        Carbon $periodStart,
        Carbon $periodEnd,
        Carbon $referenceDate,
        array $ayanData,
        array $ladenData,
        array $socialMediaRows
    ): array {
        $ownerName = $this->resolveOpsLeadDisplayName('Arbab');

        // Keep open Ops Tracker items for the Operations Lead portal summary table
        $currentMonday = $referenceDate->copy()->startOfWeek(Carbon::MONDAY)->startOfDay();
        OpsActionItem::$referenceWeekMonday = $currentMonday->toDateString();

        $openItems = Schema::hasTable('ops_action_items')
            ? OpsActionItem::query()->where('is_completed', false)->executionOrder()->get()
            : collect();

        $openItemList = $openItems->take(12)->map(fn (OpsActionItem $i) => [
            'id' => $i->id,
            'title' => $i->title,
            'scope' => $i->scope,
            'priority' => $i->priority,
            'is_overdue' => (bool) $i->is_overdue,
            'due_label' => $i->effectiveDueAt()->timezone('Asia/Qatar')->format('d M, g:i A'),
            'assignees' => implode(', ', $i->assignee_list),
        ])->values()->all();

        $remoteTeams = [];

        // 1. Marketing & Ads Lead (Ayan — strictly 3 Paid Ads KPIs)
        $ayanPct = (float) ($ayanData['overall_score_pct'] ?? 0.0);
        $ayanPassing = !empty($ayanData['is_passing_all']);
        $ayanPassCnt = (int) ($ayanData['passing_kpis_count'] ?? 0);
        $ayanTotalCnt = (int) ($ayanData['total_kpis_count'] ?? 3);
        $ayanGap = 'All 3 Ads KPIs passing';
        if (!$ayanPassing) {
            if (empty($ayanData['old_airport_mtd_passing']) && empty($ayanData['wakrah_mtd_passing'])) {
                $ayanGap = "{$ayanPassCnt}/{$ayanTotalCnt} Ads KPIs · Branch ad revenue below target";
            } elseif (empty($ayanData['old_airport_mtd_passing'])) {
                $ayanGap = 'Old Airport Ad Revenue ' . number_format((float) ($ayanData['old_airport_mtd_pct'] ?? 0), 0) . '% of MTD target';
            } elseif (empty($ayanData['wakrah_mtd_passing'])) {
                $ayanGap = 'Wakrah Ad Revenue ' . number_format((float) ($ayanData['wakrah_mtd_pct'] ?? 0), 0) . '% of MTD target';
            } else {
                $ayanGap = 'Ad Conversion ' . number_format((float) ($ayanData['ad_conversion_pct'] ?? 0), 1) . '% (Target ≥ 20%)';
            }
        }
        $remoteTeams[] = $this->formatRemoteTeamRow(
            teamKey: 'ayan',
            teamLabel: 'Marketing & Ads Lead',
            staffName: (string) ($ayanData['owner'] ?? 'Ayan'),
            ownerKey: 'ayan',
            inHub: true,
            scorePct: $ayanPct,
            scoreUnit: '%',
            passing: $ayanPassing,
            gapCallout: $ayanGap,
            icon: 'trending-up'
        );

        // 2. Customer Service & Sales Lead (Laden — 4 CS/Sales KPIs including carried-over complaints; rolls up chat agents without double-counting)
        $ladenPct = (float) ($ladenData['overall_score_pct'] ?? 0.0);
        $ladenPassing = !empty($ladenData['is_passing_all']);
        $openCmp = (int) ($ladenData['open_complaints_count'] ?? 0);
        $carriedOpenCmp = (int) ($ladenData['carried_over_open_complaints_count'] ?? 0);
        $ladenGap = 'All 4 CS & Sales KPIs passing';
        if (!$ladenPassing) {
            if (empty($ladenData['complaint_passing']) && $openCmp > 0) {
                $ladenGap = "{$openCmp} Open " . Str::plural('Complaint', $openCmp)
                    . ($carriedOpenCmp > 0 ? " ({$carriedOpenCmp} carried over)" : '');
            } elseif (empty($ladenData['booking_passing'])) {
                $ladenGap = 'Bookings ' . (int) ($ladenData['mtd_bookings_count'] ?? 0)
                    . '/' . (int) ($ladenData['mtd_target_bookings'] ?? 0) . ' MTD';
            } elseif (empty($ladenData['chat_passing'])) {
                $ladenGap = 'Chat QA ' . number_format((float) ($ladenData['chat_eval_avg_pct'] ?? 0), 1) . '% (Target ≥ 85%)';
            } elseif (empty($ladenData['lead_conv_passing'])) {
                $ladenGap = 'Lead Conv ' . number_format((float) ($ladenData['lead_conversion_pct'] ?? 0), 1) . '% (Target ≥ 30%)';
            } else {
                $ladenGap = 'Complaint SLA ' . number_format((float) ($ladenData['complaint_sla_pct'] ?? 0), 0) . '%';
            }
        }
        $remoteTeams[] = $this->formatRemoteTeamRow(
            teamKey: 'laden',
            teamLabel: 'Customer Service & Sales Lead',
            staffName: (string) ($ladenData['owner'] ?? 'Laden'),
            ownerKey: 'laden',
            inHub: true,
            scorePct: $ladenPct,
            scoreUnit: '%',
            passing: $ladenPassing,
            gapCallout: $ladenGap,
            icon: 'users-check'
        );

        // 3 & 4. Social Media Editor + Social Media Agent (reusing live $socialMediaRows with zero duplicate math)
        $smTrackingRows = $socialMediaRows;
        $smInHub = !empty($socialMediaRows);

        if (!$smInHub) {
            $smService = $this->socialMediaService();
            $edFallback = $smService->buildEditorScorecard($selectedMonth, null);
            $edFallback['owner_key'] = 'sm_editor_unassigned';
            $edFallback['name'] = 'Unassigned';
            $edFallback['role_key'] = 'social_media_editor';
            $edFallback['role_label'] = 'Social Media Editor';
            $edFallback['is_assigned'] = false;

            $agFallback = $smService->buildAgentScorecard($selectedMonth, null);
            $agFallback['owner_key'] = 'sm_agent_unassigned';
            $agFallback['name'] = 'Unassigned';
            $agFallback['role_key'] = 'social_media_agent';
            $agFallback['role_label'] = 'Social Media Agent';
            $agFallback['is_assigned'] = false;

            $smTrackingRows = [$edFallback, $agFallback];
        }

        foreach ($smTrackingRows as $smRow) {
            $isAgent = ($smRow['role_key'] ?? '') === 'social_media_agent';
            $smScore = (float) ($smRow['overall_score'] ?? 0.0);
            $smHasActivity = !empty($smRow['has_any_activity']);
            $smPassing = $smHasActivity && $smScore >= SocialMediaKpiScoreService::PASSING_THRESHOLD_PCT;
            $isAssigned = array_key_exists('is_assigned', $smRow) ? (bool) $smRow['is_assigned'] : true;
            $staffDisplay = $isAssigned ? (string) ($smRow['name'] ?? ($isAgent ? 'Social Media Agent' : 'Social Media Editor')) : 'Unassigned';

            $smGap = $isAgent
                ? $this->resolveSocialMediaAgentGap($smRow, $smPassing)
                : $this->resolveSocialMediaEditorGap($smRow, $smPassing);

            $remoteTeams[] = $this->formatRemoteTeamRow(
                teamKey: (string) ($smRow['owner_key'] ?? ($isAgent ? 'sm_agent' : 'sm_editor')),
                teamLabel: $isAgent ? 'Social Media Agent' : 'Social Media Editor',
                staffName: $staffDisplay,
                ownerKey: (string) ($smRow['owner_key'] ?? ($isAgent ? 'sm_agent_unassigned' : 'sm_editor_unassigned')),
                inHub: $smInHub,
                scorePct: $smScore,
                scoreUnit: '/ 100',
                passing: $smPassing,
                gapCallout: $smGap,
                icon: $isAgent ? 'message-circle' : 'instagram'
            );
        }

        $totalTeams = count($remoteTeams);
        $teamsPassing = count(array_filter($remoteTeams, static fn (array $t): bool => !empty($t['passing'])));
        $teamsNeedingAttention = max(0, $totalTeams - $teamsPassing);
        $attainmentPct = $totalTeams > 0
            ? round(($teamsPassing / $totalTeams) * 100, 1)
            : 0.0;
        $avgRemoteScorePct = $totalTeams > 0
            ? round(array_sum(array_column($remoteTeams, 'score_pct')) / $totalTeams, 1)
            : 0.0;
        $isPassingAll = ($totalTeams > 0 && $teamsPassing === $totalTeams);

        return [
            'owner' => $ownerName,
            'role' => 'Remote Operations Oversight',
            'teams_passing_count' => $teamsPassing,
            'total_remote_teams_count' => $totalTeams,
            'teams_needing_attention_count' => $teamsNeedingAttention,
            'avg_remote_team_score_pct' => $avgRemoteScorePct,
            'status_label' => $isPassingAll ? 'Target Met' : 'Action Required',
            'status_tone' => $isPassingAll ? 'emerald' : ($attainmentPct >= 50.0 ? 'amber' : 'rose'),
            'overall_score_pct' => $attainmentPct,
            'passing_kpis_count' => $teamsPassing,
            'total_kpis_count' => $totalTeams,
            'below_floor_count' => $teamsNeedingAttention,
            'is_passing_all' => $isPassingAll,
            'remote_teams' => $remoteTeams,
            'open_items' => $openItemList,
        ];
    }

    /**
     * Format a single tracked remote team card payload for the Ops Lead scorecard.
     *
     * @return array<string, mixed>
     */
    private function formatRemoteTeamRow(
        string $teamKey,
        string $teamLabel,
        string $staffName,
        string $ownerKey,
        bool $inHub,
        float $scorePct,
        string $scoreUnit,
        bool $passing,
        string $gapCallout,
        string $icon
    ): array {
        if ($passing) {
            $statusKey = 'passing';
            $statusLabel = 'Passing';
            $statusTone = 'emerald';
        } elseif ($scorePct >= 70.0) {
            $statusKey = 'needs_follow_up';
            $statusLabel = 'Needs Follow-Up';
            $statusTone = 'amber';
        } else {
            $statusKey = 'underperforming';
            $statusLabel = 'Underperforming';
            $statusTone = 'rose';
        }

        return [
            'team_key' => $teamKey,
            'team_label' => $teamLabel,
            'staff_name' => $staffName,
            'owner_key' => $ownerKey,
            'in_hub' => $inHub,
            'score_pct' => round($scorePct, 1),
            'score_unit' => $scoreUnit,
            'passing' => $passing,
            'status_key' => $statusKey,
            'status_label' => $statusLabel,
            'status_tone' => $statusTone,
            'gap_callout' => $gapCallout,
            'icon' => $icon,
        ];
    }

    /**
     * @param  array<string, mixed>  $smRow
     */
    private function resolveSocialMediaEditorGap(array $smRow, bool $passing): string
    {
        if ($passing) {
            return 'Target Met · Calendar, Graphics & Assets on track';
        }

        $pillars = $smRow['pillars'] ?? [];
        $candidates = [];
        foreach ([
            'calendar_execution' => 'Calendar',
            'graphic_posts' => 'Graphics',
            'drive_audits' => 'Assets',
        ] as $key => $label) {
            $p = $pillars[$key] ?? [];
            if (!empty($p['scored']) && $p['pct'] !== null) {
                $candidates[] = ['pct' => (float) $p['pct'], 'text' => "{$label} " . number_format((float) $p['pct'], 0) . '%'];
            }
        }

        if ($candidates === []) {
            return 'No content activity logged yet';
        }

        usort($candidates, static fn (array $a, array $b): int => $a['pct'] <=> $b['pct']);

        return $candidates[0]['text'];
    }

    /**
     * @param  array<string, mixed>  $smRow
     */
    private function resolveSocialMediaAgentGap(array $smRow, bool $passing): string
    {
        if ($passing) {
            return 'Target Met · Queries, Influencers & DM SLA on track';
        }

        $pillars = $smRow['pillars'] ?? [];
        $candidates = [];

        $pInbound = $pillars['inbound_queries'] ?? [];
        if (empty($pInbound['is_baseline']) && !empty($pInbound['scored']) && $pInbound['pct'] !== null) {
            $candidates[] = [
                'pct' => (float) $pInbound['pct'],
                'text' => 'Queries ' . (int) ($pInbound['total_qualified'] ?? 0) . '/' . (int) ($pInbound['target'] ?? 0),
            ];
        }

        $pInf = $pillars['influencers'] ?? [];
        if (!empty($pInf['scored']) && $pInf['pct'] !== null) {
            $totalTarget = max(2, (int) ($pInf['total_target'] ?? 4));
            $candidates[] = [
                'pct' => (float) $pInf['pct'],
                'text' => 'Influencers ' . (int) ($pInf['qualified_capped'] ?? 0) . "/{$totalTarget}",
            ];
        }

        $pDm = $pillars['dm_management'] ?? [];
        if (!empty($pDm['scored']) && $pDm['pct'] !== null) {
            $candidates[] = [
                'pct' => (float) $pDm['pct'],
                'text' => 'DM SLA ' . number_format((float) $pDm['pct'], 0) . '%',
            ];
        }

        if ($candidates === []) {
            return 'No social agent activity logged yet';
        }

        usort($candidates, static fn (array $a, array $b): int => $a['pct'] <=> $b['pct']);

        return $candidates[0]['text'];
    }

    /**
     * Resolve Sundus's user ID(s) reliably (matches `Sundus` / `Sundas` by name or email).
     *
     * @return Collection<int, int>
     */
    public function resolveSundusUserIds(): Collection
    {
        if (!Schema::hasTable('users')) {
            return collect();
        }

        return User::query()
            ->where(function ($q) {
                $q->whereRaw("LOWER(COALESCE(name, '')) LIKE '%sundus%'")
                    ->orWhereRaw("LOWER(COALESCE(name, '')) LIKE '%sundas%'")
                    ->orWhereRaw("LOWER(COALESCE(email, '')) LIKE '%sundus%'")
                    ->orWhereRaw("LOWER(COALESCE(email, '')) LIKE '%sundas%'");
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values();
    }

    /**
     * Build Sundus (Admin — Branch Execution Audits) Execution KPIs:
     * 1. Old Airport Branch Evaluations (Target: 3 / week, scaled cleanly to MTD weeks)
     * 2. Al Wakrah Branch Evaluations (Target: 3 / week, scaled cleanly to MTD weeks)
     *
     * STRICT ATTRIBUTION: counts ONLY Branch Evaluations submitted under Sundus's login
     * (`created_by IN sundusUserIds`). Evaluations submitted by any other admin are excluded.
     */
    private function buildSundusSection(
        Carbon $periodStart,
        Carbon $periodEnd,
        Carbon $referenceDate,
        bool $isCurrentMonth,
        ?Collection $explicitUserIds = null
    ): array {
        $sundusIds = $explicitUserIds && $explicitUserIds->isNotEmpty()
            ? $explicitUserIds->map(fn ($id) => (int) $id)->values()
            : $this->resolveSundusUserIds();

        // Weekly cadence scaling: count distinct Mondays elapsed in [$periodStart, $periodEnd] (minimum 1 week)
        $mondaysCount = 0;
        foreach (CarbonPeriod::create($periodStart->copy()->startOfDay(), $periodEnd->copy()->startOfDay()) as $day) {
            if ($day->isMonday()) {
                $mondaysCount++;
            }
        }
        $weeksElapsed = max(1, $mondaysCount);
        $weeklyTarget = self::SUNDUS_WEEKLY_BRANCH_EVAL_TARGET;
        $mtdTargetPerBranch = $weeksElapsed * $weeklyTarget;

        // Current Monday–Sunday week bounds in Asia/Qatar (clamped to selected period for past months)
        $weekStart = $referenceDate->copy()->startOfWeek(Carbon::MONDAY)->startOfDay();
        $weekEnd = $weekStart->copy()->endOfWeek(Carbon::SUNDAY)->endOfDay();
        if (!$isCurrentMonth) {
            if ($weekStart->lt($periodStart)) {
                $weekStart = $periodStart->copy()->startOfDay();
            }
            if ($weekEnd->gt($periodEnd)) {
                $weekEnd = $periodEnd->copy()->endOfDay();
            }
        }

        $oaMtd = 0;
        $wkMtd = 0;
        $oaWeek = 0;
        $wkWeek = 0;

        if ($sundusIds->isNotEmpty() && Schema::hasTable('branch_evaluations') && Schema::hasColumn('branch_evaluations', 'created_by')) {
            $mtdRows = BranchEvaluation::query()
                ->whereIn('created_by', $sundusIds)
                ->whereDate('evaluation_date', '>=', $periodStart->toDateString())
                ->whereDate('evaluation_date', '<=', $periodEnd->toDateString())
                ->get(['branch', 'evaluation_date']);

            $oaMtd = $mtdRows->where('branch', 'old_airport')->count();
            $wkMtd = $mtdRows->where('branch', 'wakrah')->count();

            $weekRows = BranchEvaluation::query()
                ->whereIn('created_by', $sundusIds)
                ->whereDate('evaluation_date', '>=', $weekStart->toDateString())
                ->whereDate('evaluation_date', '<=', $weekEnd->toDateString())
                ->get(['branch', 'evaluation_date']);

            $oaWeek = $weekRows->where('branch', 'old_airport')->count();
            $wkWeek = $weekRows->where('branch', 'wakrah')->count();
        }

        $oaPct = min(100.0, round(($oaMtd / max(1, $mtdTargetPerBranch)) * 100, 1));
        $wkPct = min(100.0, round(($wkMtd / max(1, $mtdTargetPerBranch)) * 100, 1));
        $oaPassing = ($oaMtd >= $mtdTargetPerBranch);
        $wkPassing = ($wkMtd >= $mtdTargetPerBranch);

        $passingCount = ($oaPassing ? 1 : 0) + ($wkPassing ? 1 : 0);
        $totalKpis = 2;
        $overallPct = round(($oaPct + $wkPct) / 2, 1);

        return [
            'owner' => 'Sundus',
            'role' => 'Admin — Branch Execution Audits',
            'sundus_user_ids' => $sundusIds->all(),
            'weekly_target' => $weeklyTarget,
            'weeks_elapsed' => $weeksElapsed,
            'mtd_target_per_branch' => $mtdTargetPerBranch,
            'old_airport_mtd' => $oaMtd,
            'old_airport_week' => $oaWeek,
            'old_airport_pct' => $oaPct,
            'old_airport_passing' => $oaPassing,
            'wakrah_mtd' => $wkMtd,
            'wakrah_week' => $wkWeek,
            'wakrah_pct' => $wkPct,
            'wakrah_passing' => $wkPassing,
            'overall_score_pct' => $overallPct,
            'passing_kpis_count' => $passingCount,
            'total_kpis_count' => $totalKpis,
            'below_floor_count' => $totalKpis - $passingCount,
            'is_passing_all' => $passingCount === $totalKpis,
        ];
    }

    private function productionService(): StaffServiceProductionService
    {
        return app(StaffServiceProductionService::class);
    }

    private function socialMediaService(): SocialMediaKpiScoreService
    {
        return app(SocialMediaKpiScoreService::class);
    }

    /**
     * Dynamically build split 100-point scorecards for:
     *   1. Social Media Editor (45% Calendar + 35% Graphic Posts + 20% Asset Management)
     *   2. Social Media Agent  (45% Inbound Queries + 30% Influencers + 25% DM SLA)
     *
     * Returns an empty list only when zero Social Media team users exist (preserving the legacy Sana fallback).
     * When at least one Editor, Agent, or legacy Specialist is active, emits BOTH distinct role scorecard blocks
     * (labeling any unstaffed counterpart cleanly as "Unassigned").
     *
     * @return list<array<string, mixed>>
     */
    private function buildSocialMediaSpecialistSections(string $selectedMonth): array
    {
        $service = $this->socialMediaService();
        $editors = $service->activeEditors();
        $agents = $service->activeAgents();
        $legacy = $service->activeLegacySpecialists();

        if ($editors->isEmpty() && $agents->isEmpty() && $legacy->isEmpty()) {
            return [];
        }

        $rows = [];

        // 1. Social Media Editor Scorecard(s)
        $editorUsers = $editors->isNotEmpty() ? $editors : $legacy;
        if ($editorUsers->isNotEmpty()) {
            foreach ($editorUsers->values() as $edUser) {
                $edData = $service->buildEditorScorecard($selectedMonth, $edUser);
                $edData['owner_key'] = 'sm_editor_' . $edUser->id;
                $edData['user_id'] = (int) $edUser->id;
                $edData['name'] = $edUser->name;
                $edData['initials'] = $this->initialsFor($edUser->name);
                $edData['role_key'] = 'social_media_editor';
                $edData['role_label'] = 'Social Media Editor';
                $edData['is_assigned'] = true;
                $rows[] = $edData;
            }
        } else {
            $edData = $service->buildEditorScorecard($selectedMonth, null);
            $edData['owner_key'] = 'sm_editor_unassigned';
            $edData['user_id'] = null;
            $edData['name'] = 'Social Media Editor';
            $edData['initials'] = 'ED';
            $edData['role_key'] = 'social_media_editor';
            $edData['role_label'] = 'Social Media Editor';
            $edData['is_assigned'] = false;
            $rows[] = $edData;
        }

        // 2. Social Media Agent Scorecard(s)
        if ($agents->isNotEmpty()) {
            foreach ($agents->values() as $agUser) {
                $agData = $service->buildAgentScorecard($selectedMonth, $agUser);
                $agData['owner_key'] = 'sm_agent_' . $agUser->id;
                $agData['user_id'] = (int) $agUser->id;
                $agData['name'] = $agUser->name;
                $agData['initials'] = $this->initialsFor($agUser->name);
                $agData['role_key'] = 'social_media_agent';
                $agData['role_label'] = 'Social Media Agent';
                $agData['is_assigned'] = true;
                $rows[] = $agData;
            }
        } else {
            $agData = $service->buildAgentScorecard($selectedMonth, null);
            $agData['owner_key'] = 'sm_agent_unassigned';
            $agData['user_id'] = null;
            $agData['name'] = 'Social Media Agent';
            $agData['initials'] = 'AG';
            $agData['role_key'] = 'social_media_agent';
            $agData['role_label'] = 'Social Media Agent';
            $agData['is_assigned'] = false;
            $rows[] = $agData;
        }

        return $rows;
    }

    /**
     * Compute Salon Staff overall score using ONLY active scored KPIs:
     * - Weekly Evaluation Average (when evalCount > 0)
     * - Complaints Count (always scored: 0 complaints = 100%, else max(0, 100 - complaints * 25))
     * - Check-in Time Punctuality (when check_ins_count > 0)
     * Never divides by zero and never penalizes with 0% for unscored evals, 0 check-ins,
     * or informational Service Production cards.
     *
     * @param  array<string, mixed>  $punctuality
     * @return array{overall_pct: float, passing: int, total_scored: int}
     */
    private function computeSalonStaffOverallScore(
        ?float $evalAvg,
        float $evalAvgPct,
        bool $evalPass,
        int $complaintsCount,
        bool $complaintsClean,
        array $punctuality
    ): array {
        $scoredComponents = [];
        $passing = 0;

        if ($evalAvg !== null) {
            $scoredComponents[] = $evalAvgPct;
            if ($evalPass) {
                $passing++;
            }
        }

        $complaintsScore = $complaintsClean ? 100.0 : max(0.0, 100.0 - ($complaintsCount * 25.0));
        $scoredComponents[] = $complaintsScore;
        if ($complaintsClean) {
            $passing++;
        }

        if (!empty($punctuality['has_check_ins']) && ($punctuality['punctuality_pct'] ?? null) !== null) {
            $scoredComponents[] = (float) $punctuality['punctuality_pct'];
            if (!empty($punctuality['is_passing'])) {
                $passing++;
            }
        }

        $totalScored = max(1, count($scoredComponents));
        $overallPct = round(array_sum($scoredComponents) / $totalScored, 1);

        return [
            'overall_pct' => $overallPct,
            'passing' => $passing,
            'total_scored' => $totalScored,
        ];
    }

    /**
     * Batch-build MTD scorecards for all active branch beauticians (`Salon Staff`)
     * using O(1) batch queries (evaluations, complaints, attendance punctuality, and service production)
     * so `/kpis` can display & inspect them cleanly under the Salon Staff section.
     *
     * @return list<array<string, mixed>>
     */
    private function buildSalonStaffSections(Carbon $periodStart, Carbon $periodEnd, int $daysElapsed = 1): array
    {
        if (!Schema::hasTable('staff')) {
            return [];
        }

        $beauticians = Staff::salonEvaluatable(null, $periodEnd->toDateString())
            ->with('user:id,name,role')
            ->orderBy('name')
            ->get(['id', 'name', 'branch', 'is_remote', 'bookable', 'user_id']);

        if ($beauticians->isEmpty()) {
            return [];
        }

        $staffIds = $beauticians->pluck('id')->map(fn ($id) => (int) $id)->all();

        $evalsByStaff = Schema::hasTable('kpi_staff_evaluations')
            ? KpiStaffEvaluation::query()
                ->whereIn('staff_id', $staffIds)
                ->whereDate('evaluation_date', '>=', $periodStart->toDateString())
                ->whereDate('evaluation_date', '<=', $periodEnd->toDateString())
                ->orderByDesc('evaluation_date')
                ->orderByDesc('id')
                ->get(['id', 'staff_id', 'evaluation_date', 'overall_average'])
                ->groupBy('staff_id')
            : collect();

        $complaintsByStaff = [];
        if (Schema::hasTable('staff_complaints') && Schema::hasTable('complaint_staff')) {
            $mtdComplaints = StaffComplaint::query()
                ->with([
                    'staffMembers' => fn ($q) => $q->whereIn('staff.id', $staffIds)->select('staff.id'),
                    'notices:id,complaint_id',
                ])
                ->whereHas('staffMembers', fn ($q) => $q->whereIn('staff.id', $staffIds))
                ->whereDate('complaint_date', '>=', $periodStart->toDateString())
                ->whereDate('complaint_date', '<=', $periodEnd->toDateString())
                ->orderByDesc('complaint_date')
                ->orderByDesc('id')
                ->get(['id', 'complaint_date', 'is_staff_mistake', 'resolved_at']);

            foreach ($mtdComplaints as $complaint) {
                $isResolved = $complaint->resolved_at !== null
                    || $complaint->is_staff_mistake !== null
                    || $complaint->notices->isNotEmpty();

                foreach ($complaint->staffMembers as $member) {
                    $complaintsByStaff[(int) $member->id][] = [
                        'status' => $isResolved ? 'Resolved' : 'Under Review',
                    ];
                }
            }
        }

        $attendanceByStaff = Schema::hasTable('staff_attendances')
            ? StaffAttendance::query()
                ->whereIn('staff_id', $staffIds)
                ->whereDate('attendance_date', '>=', $periodStart->toDateString())
                ->whereDate('attendance_date', '<=', $periodEnd->toDateString())
                ->get(['id', 'staff_id', 'attendance_date', 'status', 'scheduled_start_time', 'checked_in_at', 'late_minutes'])
                ->groupBy('staff_id')
            : collect();

        $productionByStaff = $this->productionService()->buildSummariesForStaffBatch(
            $beauticians,
            $periodStart,
            $periodEnd
        );

        $safeDaysElapsed = max(1, $daysElapsed);
        $rows = [];
        foreach ($beauticians as $s) {
            $branchKey = strtolower(trim((string) $s->branch)) === 'wakrah' ? 'wakrah' : 'old_airport';
            $branchLabel = $branchKey === 'wakrah' ? 'Al Wakrah' : 'Old Airport';

            $evals = $evalsByStaff->get($s->id, collect())
                ->map(fn (KpiStaffEvaluation $e) => [
                    'score' => (float) $e->overall_average,
                    'date_label' => $e->evaluation_date
                        ? Carbon::parse($e->evaluation_date, 'Asia/Qatar')->format('d M Y')
                        : '—',
                ])
                ->values()
                ->all();

            $complaints = $complaintsByStaff[(int) $s->id] ?? [];
            $punctuality = StaffAttendance::summarizePunctuality($attendanceByStaff->get($s->id, collect()));
            $production = $productionByStaff[(int) $s->id] ?? [
                'total_services' => 0,
                'completed_visits_count' => 0,
                'total_revenue_qar' => 0.0,
                'avg_per_service_qar' => 0.0,
                'formatted_revenue' => '0 QAR',
                'formatted_avg' => '0 QAR',
            ];

            $evalCount = count($evals);
            $evalAvg = $evalCount > 0 ? round(collect($evals)->avg('score'), 2) : null;
            $evalAvgPct = $evalAvg !== null ? min(100.0, round(($evalAvg / 5.0) * 100, 1)) : 0.0;
            $evalPass = $evalAvg !== null && $evalAvg >= 4.0;
            $complaintsCount = count($complaints);
            $complaintsClean = $complaintsCount === 0;

            $scoreSummary = $this->computeSalonStaffOverallScore(
                evalAvg: $evalAvg,
                evalAvgPct: $evalAvgPct,
                evalPass: $evalPass,
                complaintsCount: $complaintsCount,
                complaintsClean: $complaintsClean,
                punctuality: $punctuality
            );

            $rows[] = [
                'owner_key' => 'staff_' . $s->id,
                'staff_id' => (int) $s->id,
                'name' => $s->name,
                'initials' => $this->initialsFor($s->name),
                'branch' => $branchKey,
                'branch_label' => $branchLabel,
                'eval_count' => $evalCount,
                'eval_avg' => $evalAvg,
                'eval_pass' => $evalPass,
                'complaints_count' => $complaintsCount,
                'complaints_clean' => $complaintsClean,
                'punctuality' => $punctuality,
                'production' => $production,
                'days_elapsed' => $safeDaysElapsed,
                'passing_kpis_count' => $scoreSummary['passing'],
                'total_kpis_count' => $scoreSummary['total_scored'],
                'overall_score_pct' => $scoreSummary['overall_pct'],
                'weekly_evaluations' => $evals,
                'complaints' => $complaints,
            ];
        }

        return $rows;
    }

    /**
     * Fetch all active users holding the Legal Team role (`legal_team`), dynamically discovered
     * so Shaukat Ansari and any future Legal Team member appear automatically without hardcoded IDs.
     *
     * @return Collection<int, User>
     */
    private function activeLegalTeamUsers(): Collection
    {
        if (!Schema::hasTable('users')) {
            return collect();
        }

        return User::query()
            ->whereRaw("LOWER(TRIM(COALESCE(role, ''))) = 'legal_team'")
            ->where('is_active', true)
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name', 'email', 'role', 'is_active']);
    }

    /**
     * Build live Legal Tasks KPI sections for every active Legal Team member.
     *
     * @return list<array<string, mixed>>
     */
    private function buildLegalTeamSections(Carbon $monthStart, Carbon $monthEnd, Carbon $referenceDate): array
    {
        $legalUsers = $this->activeLegalTeamUsers();
        if ($legalUsers->isEmpty()) {
            return [];
        }

        $allLegalTasks = Schema::hasTable('legal_tasks')
            ? LegalTask::query()->orderBy('id')->get()
            : collect();

        $rows = [];
        foreach ($legalUsers as $user) {
            $rows[] = $this->buildLegalTeamScorecardForUser(
                user: $user,
                allLegalUsers: $legalUsers,
                allLegalTasks: $allLegalTasks,
                monthStart: $monthStart,
                monthEnd: $monthEnd,
                referenceDate: $referenceDate
            );
        }

        return $rows;
    }

    /**
     * Compute live Legal Tasks KPIs for a single Legal Team member in Asia/Qatar time.
     *
     * @param  Collection<int, User>  $allLegalUsers
     * @param  Collection<int, LegalTask>  $allLegalTasks
     * @return array<string, mixed>
     */
    private function buildLegalTeamScorecardForUser(
        User $user,
        Collection $allLegalUsers,
        Collection $allLegalTasks,
        Carbon $monthStart,
        Carbon $monthEnd,
        Carbon $referenceDate
    ): array {
        $monthStartQatar = $monthStart->copy()->timezone('Asia/Qatar')->startOfDay();
        $monthEndQatar = $monthEnd->copy()->timezone('Asia/Qatar')->endOfDay();
        $monthStartStr = $monthStartQatar->toDateString();
        $monthEndStr = $monthEndQatar->toDateString();
        $asOfDateStr = $referenceDate->copy()->timezone('Asia/Qatar')->toDateString();

        // Scope tasks: team-wide when 1 legal user exists; when multiple legal users exist,
        // respect explicit `person_responsible` matching while keeping unassigned/shared tasks visible.
        $scopedTasks = $allLegalTasks->filter(function (LegalTask $task) use ($user, $allLegalUsers): bool {
            if ($allLegalUsers->count() <= 1) {
                return true;
            }

            $responsible = strtolower(trim((string) ($task->person_responsible ?? '')));
            if ($responsible === '') {
                return true;
            }

            if ($this->personResponsibleMatchesUser($responsible, $user)) {
                return true;
            }

            // If explicitly assigned to a different active legal team member, exclude from this member
            foreach ($allLegalUsers as $other) {
                if ((int) $other->id !== (int) $user->id && $this->personResponsibleMatchesUser($responsible, $other)) {
                    return false;
                }
            }

            return true;
        })->values();

        $dueInMonthTasks = $scopedTasks->filter(function (LegalTask $task) use ($monthStartStr, $monthEndStr): bool {
            if (!$task->deadline) {
                return false;
            }
            $dueStr = $task->deadline->toDateString();

            return $dueStr >= $monthStartStr && $dueStr <= $monthEndStr;
        });

        $completedInMonthTasks = $scopedTasks->filter(function (LegalTask $task) use ($monthStartQatar, $monthEndQatar): bool {
            if ($task->status !== LegalTask::STATUS_COMPLETED) {
                return false;
            }
            $completedRaw = $task->completed_at ?? $task->updated_at;
            if (!$completedRaw) {
                return false;
            }
            $completedQatar = Carbon::parse($completedRaw)->timezone('Asia/Qatar');

            return $completedQatar->betweenIncluded($monthStartQatar, $monthEndQatar);
        });

        $periodPool = $dueInMonthTasks->concat($completedInMonthTasks)->unique('id')->values();
        $periodTotalCount = $periodPool->count();
        $periodCompletedTasks = $periodPool->where('status', LegalTask::STATUS_COMPLETED)->values();
        $periodCompletedCount = $periodCompletedTasks->count();

        $completedOnTimeCount = 0;
        $completedLateCount = 0;
        foreach ($periodCompletedTasks as $task) {
            if (!$task->deadline) {
                $completedOnTimeCount++;
                continue;
            }
            $dueEndQatar = Carbon::parse($task->deadline->toDateString(), 'Asia/Qatar')->endOfDay();
            $completedRaw = $task->completed_at ?? $task->updated_at;
            $completedQatar = $completedRaw ? Carbon::parse($completedRaw)->timezone('Asia/Qatar') : $dueEndQatar;

            if ($completedQatar->lte($dueEndQatar)) {
                $completedOnTimeCount++;
            } else {
                $completedLateCount++;
            }
        }

        $completionIsNeutral = ($periodTotalCount === 0);
        $completionPct = $completionIsNeutral
            ? 100.0
            : round(($periodCompletedCount / $periodTotalCount) * 100, 1);
        $completionPassing = $completionIsNeutral || ($completionPct >= self::LEGAL_COMPLETION_TARGET_PCT);

        // KPI 2: Overdue & Active Legal Compliance
        $overdueCount = $scopedTasks->filter(function (LegalTask $task) use ($asOfDateStr): bool {
            if ($task->status === LegalTask::STATUS_COMPLETED || !$task->deadline) {
                return false;
            }

            return $task->deadline->toDateString() < $asOfDateStr;
        })->count();

        $openCount = $scopedTasks->whereIn('status', [LegalTask::STATUS_PENDING, LegalTask::STATUS_HOLD])->count();
        $inProgressCount = $scopedTasks->where('status', LegalTask::STATUS_UNDER_PROCESS)->count();
        $completedMtdCount = $completedInMonthTasks->count();

        $compliancePct = $overdueCount === 0
            ? 100.0
            : max(0.0, round(100.0 - ($overdueCount * 25.0), 1));
        $compliancePassing = ($overdueCount === 0);

        $passingCount = ($completionPassing ? 1 : 0) + ($compliancePassing ? 1 : 0);
        $totalKpis = 2;
        $overallPct = $completionIsNeutral
            ? $compliancePct
            : round(($completionPct + $compliancePct) / 2, 1);

        $displayName = trim((string) $user->name) ?: 'Legal Team';

        return [
            'owner_key' => 'legal_' . $user->id,
            'user_id' => (int) $user->id,
            'name' => $displayName,
            'initials' => $this->initialsFor($displayName),
            'role' => 'Legal Team',
            'period_total_count' => $periodTotalCount,
            'period_completed_count' => $periodCompletedCount,
            'completed_on_time_count' => $completedOnTimeCount,
            'completed_late_count' => $completedLateCount,
            'completion_is_neutral' => $completionIsNeutral,
            'completion_pct' => $completionPct,
            'completion_passing' => $completionPassing,
            'overdue_count' => $overdueCount,
            'open_count' => $openCount,
            'in_progress_count' => $inProgressCount,
            'completed_mtd_count' => $completedMtdCount,
            'compliance_pct' => $compliancePct,
            'compliance_passing' => $compliancePassing,
            'overall_score_pct' => $overallPct,
            'passing_kpis_count' => $passingCount,
            'total_kpis_count' => $totalKpis,
            'below_floor_count' => $totalKpis - $passingCount,
            'is_passing_all' => $passingCount === $totalKpis,
        ];
    }

    private function personResponsibleMatchesUser(string $responsibleLower, User $user): bool
    {
        $fullName = strtolower(trim((string) $user->name));
        if ($fullName !== '' && str_contains($responsibleLower, $fullName)) {
            return true;
        }
        $firstName = explode(' ', $fullName)[0] ?? '';

        return $firstName !== '' && strlen($firstName) >= 3 && preg_match('/\b' . preg_quote($firstName, '/') . '\b/i', $responsibleLower) === 1;
    }

    // =========================================================================
    // CANONICAL PRESENTATION VIEW-MODELS (SHARED BY `/kpis` & `/my-profile`)
    // =========================================================================

    private function extractContextFromExecutiveScorecard(array $scorecard): array
    {
        $monthStr = (string) ($scorecard['month'] ?? now('Asia/Qatar')->format('Y-m'));
        $monthCarbon = Carbon::createFromFormat('Y-m-d', $monthStr . '-01');

        return [
            'month' => $monthStr,
            'month_label' => $monthCarbon->format('F Y'),
            'is_current_month' => (bool) ($scorecard['is_current_month'] ?? true),
            'period_start' => (string) ($scorecard['period_start'] ?? $monthCarbon->copy()->startOfMonth()->toDateString()),
            'period_end' => (string) ($scorecard['period_end'] ?? now('Asia/Qatar')->toDateString()),
            'period_range_label' => (string) ($scorecard['period_range_label'] ?? ''),
            'short_period_badge' => (string) ($scorecard['short_period_badge'] ?? ''),
            'days_elapsed' => (int) ($scorecard['days_elapsed'] ?? max(1, now('Asia/Qatar')->day)),
            'days_in_month' => (int) ($scorecard['days_in_month'] ?? 30),
        ];
    }

    private function presentAyan(array $ayan, array $ctx, ?User $viewer): array
    {
        $oaRev = (float) ($ayan['old_airport_ad_revenue_qar'] ?? 0);
        $oaMtdPct = (float) ($ayan['old_airport_mtd_pct'] ?? 0);
        $oaPass = !empty($ayan['old_airport_mtd_passing']);

        $wkRev = (float) ($ayan['wakrah_ad_revenue_qar'] ?? 0);
        $wkMtdPct = (float) ($ayan['wakrah_mtd_pct'] ?? 0);
        $wkPass = !empty($ayan['wakrah_mtd_passing']);

        $mtdBranchTarget = (float) ($ayan['mtd_branch_target_qar'] ?? 2500);
        $adConv = (float) ($ayan['ad_conversion_pct'] ?? 0);
        $adConvBarPct = (float) ($ayan['ad_conversion_achievement_pct'] ?? 0);
        $adConvPass = $adConv >= self::AYAN_AD_CONVERSION_TARGET_PCT;

        $overallPct = (float) ($ayan['overall_score_pct'] ?? 0);
        $passing = (int) ($ayan['passing_kpis_count'] ?? 0);
        $total = (int) ($ayan['total_kpis_count'] ?? 3);

        $adsUrl = $this->safeUrl($viewer, 'kpis', 'kpi.ads.index', ['month' => $ctx['month']]);

        return [
            'owner_key' => 'ayan',
            'initials' => 'AY',
            'name' => 'Ayan',
            'display_name' => 'Ayan',
            'role_subtitle' => "Marketing & Ads Lead — {$total} Executive KPIs",
            'period_label' => $ctx['period_range_label'],
            'overall_pct' => $overallPct,
            'passing_count' => $passing,
            'total_kpis' => $total,
            'overall_badge' => number_format($overallPct, 1) . "% Overall ({$passing}/{$total} Passing)",
            'orb_class' => self::healthOrbClass($overallPct),
            'tag_class' => $passing === $total ? 'tag-pass' : 'tag-ayan',
            'columns' => 3,
            'action_label' => $adsUrl ? 'Open Ads Conversion' : null,
            'action_url' => $adsUrl,
            'cards' => [
                [
                    'owner_key' => 'ayan',
                    'icon' => 'dollar',
                    'orb_class' => 'orb-rose',
                    'tag_label' => 'AYAN',
                    'tag_class' => 'tag-ayan',
                    'tag_url' => $adsUrl,
                    'tag_title' => 'Open Ads Conversion',
                    'label' => 'Old Airport Ad Revenue',
                    'hero_main' => number_format($oaRev, 0),
                    'hero_unit' => 'QAR',
                    'delta_segments' => [
                        ['text' => number_format($oaMtdPct, 0) . '%', 'class' => $oaPass ? 'hl-emerald' : 'hl-rose'],
                        ['text' => ' of ' . number_format($mtdBranchTarget, 0) . ' QAR MTD target (15K Full Mo)'],
                    ],
                    'bar_pct' => min(100.0, max(4.0, $oaMtdPct)),
                    'bar_class' => $oaPass ? 'fill-emerald' : 'fill-rose-gold',
                    'scale_left' => '0%',
                    'scale_right' => '100%',
                ],
                [
                    'owner_key' => 'ayan',
                    'icon' => 'dollar',
                    'orb_class' => 'orb-champagne',
                    'tag_label' => 'AYAN',
                    'tag_class' => 'tag-ayan',
                    'tag_url' => $adsUrl,
                    'tag_title' => 'Open Ads Conversion',
                    'label' => 'Wakrah Ad Revenue',
                    'hero_main' => number_format($wkRev, 0),
                    'hero_unit' => 'QAR',
                    'delta_segments' => [
                        ['text' => number_format($wkMtdPct, 0) . '%', 'class' => $wkPass ? 'hl-emerald' : 'hl-champagne'],
                        ['text' => ' of ' . number_format($mtdBranchTarget, 0) . ' QAR MTD target (15K Full Mo)'],
                    ],
                    'bar_pct' => min(100.0, max(4.0, $wkMtdPct)),
                    'bar_class' => $wkPass ? 'fill-emerald' : 'fill-champagne',
                    'scale_left' => '0%',
                    'scale_right' => '100%',
                ],
                [
                    'owner_key' => 'ayan',
                    'icon' => 'trending-up',
                    'orb_class' => 'orb-emerald',
                    'tag_label' => 'AYAN',
                    'tag_class' => 'tag-ayan',
                    'tag_url' => $adsUrl,
                    'tag_title' => 'Open Ads Conversion',
                    'label' => 'Ad Booking Conversion',
                    'hero_main' => number_format($adConv, 1) . '%',
                    'hero_unit' => null,
                    'delta_segments' => [
                        ['text' => 'Target: '],
                        ['text' => '≥ 20.0%', 'class' => $adConvPass ? 'hl-emerald' : 'hl-ruby'],
                        ['text' => ' booked (' . ($ayan['booked_ad_leads'] ?? 0) . '/' . ($ayan['total_ad_leads'] ?? 0) . ')'],
                    ],
                    'bar_pct' => min(100.0, max(4.0, $adConvBarPct)),
                    'bar_class' => $adConvPass ? 'fill-emerald' : 'fill-rose-gold',
                    'scale_left' => '0%',
                    'scale_right' => '20% Target',
                ],
            ],
        ];
    }

    private function presentLaden(array $laden, array $ctx, ?User $viewer): array
    {
        $dailyTarget = (int) ($laden['daily_booking_target'] ?? 26);
        $todayBk = (int) ($laden['today_bookings_count'] ?? 0);
        $mtdBk = (int) ($laden['mtd_bookings_count'] ?? 0);
        $mtdBkTarget = (int) ($laden['mtd_target_bookings'] ?? ($dailyTarget * $ctx['days_elapsed']));
        $mtdBkPct = (float) ($laden['mtd_booking_quota_pct'] ?? 0);
        $fullMoBkTarget = (int) ($laden['full_month_target_bookings'] ?? ($dailyTarget * $ctx['days_in_month']));
        $bkPass = !empty($laden['booking_passing']);

        $chatAvg = (float) ($laden['chat_eval_avg_pct'] ?? 0);
        $chatBarPct = (float) ($laden['chat_eval_achievement_pct'] ?? 0);
        $chatPass = !empty($laden['chat_passing']);

        $leadConv = (float) ($laden['lead_conversion_pct'] ?? 0);
        $leadConvBarPct = (float) ($laden['lead_conv_achievement_pct'] ?? 0);
        $bookedLeads = (int) ($laden['booked_leads_count'] ?? 0);
        $totalLeads = (int) ($laden['total_leads_count'] ?? 0);
        $leadPass = !empty($laden['lead_conv_passing']);
        $overdue = (int) ($laden['overdue_followups_count'] ?? 0);

        $cmpPct = (float) ($laden['complaint_sla_pct'] ?? 100);
        $cmpPass = !empty($laden['complaint_passing']);
        $openCmp = (int) ($laden['open_complaints_count'] ?? 0);
        $carriedOverOpen = (int) ($laden['carried_over_open_complaints_count'] ?? 0);

        $overallPct = (float) ($laden['overall_score_pct'] ?? 0);
        $passing = (int) ($laden['passing_kpis_count'] ?? 0);
        $total = (int) ($laden['total_kpis_count'] ?? 4);

        $agentsUrl = $this->safeUrl($viewer, 'kpis', 'kpi.agents.index', [
            'month' => $ctx['month'],
            'logs_from' => $ctx['period_start'],
            'logs_to' => $ctx['period_end'],
        ]);
        $chatEvalUrl = $this->safeUrl($viewer, 'kpis', 'kpi.chat-eval.index', ['month' => $ctx['month']]);
        $leadsUrl = $this->safeUrl($viewer, 'leads', 'leads.index', [
            'start_date' => $ctx['period_start'],
            'end_date' => $ctx['period_end'],
        ]);
        $complaintsParams = ['tab' => 'complaints'];
        if ($carriedOverOpen === 0) {
            $complaintsParams['complaints_from'] = $ctx['period_start'];
            $complaintsParams['complaints_to'] = $ctx['period_end'];
        }
        $complaintsUrl = $this->safeUrl($viewer, 'staff', 'staffs.index', $complaintsParams);
        $kpiHubUrl = $this->safeUrl($viewer, 'kpis', 'kpi.hub', ['month' => $ctx['month']]);

        $openCmpText = $carriedOverOpen > 0
            ? "{$openCmp} Open ({$carriedOverOpen} carried over)"
            : "{$openCmp} Open";

        return [
            'owner_key' => 'laden',
            'initials' => 'LA',
            'name' => 'Laden',
            'display_name' => 'Laden',
            'role_subtitle' => "Customer Service & Sales Lead — {$total} Executive KPIs",
            'period_label' => $ctx['period_range_label'],
            'overall_pct' => $overallPct,
            'passing_count' => $passing,
            'total_kpis' => $total,
            'overall_badge' => number_format($overallPct, 1) . "% Overall ({$passing}/{$total} Passing)",
            'orb_class' => self::healthOrbClass($overallPct),
            'tag_class' => $passing === $total ? 'tag-pass' : 'tag-laden',
            'columns' => 2,
            'action_label' => $kpiHubUrl ? 'Open Executive KPIs' : null,
            'action_url' => $kpiHubUrl,
            'cards' => [
                [
                    'owner_key' => 'laden',
                    'icon' => 'calendar-check',
                    'orb_class' => 'orb-amber',
                    'tag_label' => 'LADEN',
                    'tag_class' => 'tag-laden',
                    'tag_url' => $agentsUrl,
                    'tag_title' => 'Open Agent Targets',
                    'label' => 'Daily Booking Quota',
                    'hero_main' => (string) $mtdBk,
                    'hero_unit' => "/ {$mtdBkTarget}",
                    'delta_segments' => [
                        ['text' => number_format($mtdBkPct, 0) . '% MTD', 'class' => $bkPass ? 'hl-emerald' : 'hl-champagne'],
                        ['text' => " ({$todayBk}/{$dailyTarget} Today • {$fullMoBkTarget} Full Mo)"],
                    ],
                    'bar_pct' => min(100.0, max(4.0, $mtdBkPct)),
                    'bar_class' => $bkPass ? 'fill-emerald' : 'fill-champagne',
                    'scale_left' => '0%',
                    'scale_right' => '100%',
                ],
                [
                    'owner_key' => 'laden',
                    'icon' => 'chat-lines',
                    'orb_class' => 'orb-rose',
                    'tag_label' => 'LADEN',
                    'tag_class' => 'tag-laden',
                    'tag_url' => $chatEvalUrl,
                    'tag_title' => 'Grade Agent Chats',
                    'label' => 'Agent Chat Quality',
                    'hero_main' => number_format($chatAvg, 1) . '%',
                    'hero_unit' => null,
                    'delta_segments' => [
                        ['text' => 'Target: '],
                        ['text' => '≥ 85.0%', 'class' => $chatPass ? 'hl-emerald' : 'hl-ruby'],
                        ['text' => ' avg quality (' . ($laden['total_evaluations_count'] ?? 0) . ' graded)'],
                    ],
                    'bar_pct' => min(100.0, max(4.0, $chatBarPct)),
                    'bar_class' => $chatPass ? 'fill-emerald' : 'fill-rose-gold',
                    'scale_left' => '0%',
                    'scale_right' => '85% Target',
                ],
                [
                    'owner_key' => 'laden',
                    'icon' => 'users-check',
                    'orb_class' => 'orb-berry',
                    'tag_label' => 'LADEN',
                    'tag_class' => 'tag-laden',
                    'tag_url' => $leadsUrl,
                    'tag_title' => 'Open CRM Leads',
                    'label' => 'Lead Conversion Rate',
                    'hero_main' => number_format($leadConv, 1) . '%',
                    'hero_unit' => null,
                    'delta_segments' => [
                        ['text' => 'Target: '],
                        ['text' => "≥ 30.0% ({$bookedLeads}/{$totalLeads})", 'class' => $leadPass ? 'hl-emerald' : 'hl-champagne'],
                        ['text' => ' • '],
                        ['text' => "{$overdue} Overdue", 'class' => $overdue > 0 ? 'hl-champagne' : 'hl-emerald'],
                    ],
                    'bar_pct' => min(100.0, max(4.0, $leadConvBarPct)),
                    'bar_class' => $leadPass ? 'fill-emerald' : 'fill-champagne',
                    'scale_left' => '0%',
                    'scale_right' => '30% Target',
                ],
                [
                    'owner_key' => 'laden',
                    'icon' => 'shield-check',
                    'orb_class' => $cmpPass ? 'orb-emerald' : 'orb-ruby',
                    'tag_label' => 'LADEN',
                    'tag_class' => 'tag-laden',
                    'tag_url' => $complaintsUrl,
                    'tag_title' => 'Resolve Complaints',
                    'label' => 'Complaint Resolution SLA',
                    'hero_main' => number_format($cmpPct, 0) . '%',
                    'hero_unit' => null,
                    'delta_segments' => [
                        ['text' => $openCmpText, 'class' => $openCmp === 0 ? 'hl-emerald' : ($cmpPass ? 'hl-champagne' : 'hl-ruby')],
                        ['text' => ' • ≤ 48h resolution'],
                    ],
                    'bar_pct' => min(100.0, max(4.0, $cmpPct)),
                    'bar_class' => $cmpPass ? 'fill-emerald' : 'fill-rose-gold',
                    'scale_left' => '0%',
                    'scale_right' => '100% SLA',
                ],
            ],
        ];
    }

    private function presentSocialMediaEditor(array $sm, array $ctx, ?User $viewer): array
    {
        $ownerKey = (string) ($sm['owner_key'] ?? 'sm_editor');
        $displayName = (string) ($sm['name'] ?? $sm['specialist_name'] ?? 'Social Media Editor');
        $specialistId = $sm['specialist_id'] ?? $sm['user_id'] ?? null;
        $isAssigned = array_key_exists('is_assigned', $sm) ? (bool) $sm['is_assigned'] : ($specialistId !== null);
        $overallScore = (float) ($sm['overall_score'] ?? 0.0);
        $passing = (int) ($sm['passing_kpis_count'] ?? 0);
        $total = (int) ($sm['total_kpis_count'] ?? 3);
        $band = $sm['band'] ?? SocialMediaKpiScoreService::gradeBand($overallScore);
        $stageLabel = (string) ($sm['employment_stage_label'] ?? '2-Week Free Trial');

        $pillars = $sm['pillars'] ?? [];
        $pCal = $pillars['calendar_execution'] ?? [];
        $pGfx = $pillars['graphic_posts'] ?? [];
        $pDrive = $pillars['drive_audits'] ?? [];

        $canOpenWorkspace = !$viewer
            || $viewer->isAdmin()
            || in_array(
                strtolower(trim((string) $viewer->role)),
                ['ops_lead', 'social_media_editor', 'social_media_agent', 'social_media_specialist', 'marketing_specialist'],
                true
            );

        $month = $ctx['month'] ?? now('Asia/Qatar')->format('Y-m');
        $baseParams = array_filter([
            'month' => $month,
            'specialist' => $specialistId,
        ]);

        $workspaceUrl = $canOpenWorkspace ? route('kpi.social-media.index', $baseParams) : null;
        $calUrl = $canOpenWorkspace ? route('kpi.content-calendar.index', $baseParams) : null;
        $gfxUrl = $canOpenWorkspace ? route('kpi.social-media.content-execution', $baseParams) : null;
        $driveUrl = $canOpenWorkspace ? route('kpi.social-media.asset-management', $baseParams) : null;

        $bandTagClass = match ($band['tone'] ?? 'rose') {
            'emerald' => 'tag-pass',
            'amber' => 'tag-champagne',
            default => 'tag-ruby',
        };

        $pillarTone = static function (?float $pct, bool $scored): array {
            if (!$scored || $pct === null) {
                return ['orb' => 'orb-champagne', 'bar' => 'fill-champagne', 'hl' => 'hl-champagne'];
            }
            if ($pct >= 85.0) {
                return ['orb' => 'orb-emerald', 'bar' => 'fill-emerald', 'hl' => 'hl-emerald'];
            }
            if ($pct >= 70.0) {
                return ['orb' => 'orb-amber', 'bar' => 'fill-champagne', 'hl' => 'hl-champagne'];
            }

            return ['orb' => 'orb-ruby', 'bar' => 'fill-rose-gold', 'hl' => 'hl-ruby'];
        };

        $tCal = $pillarTone($pCal['pct'] ?? null, !empty($pCal['scored']));
        $tGfx = $pillarTone($pGfx['pct'] ?? null, !empty($pGfx['scored']));
        $tDrive = $pillarTone($pDrive['pct'] ?? null, !empty($pDrive['scored']));

        $fmtPts = static function (float $val): string {
            $s = number_format($val, 1);

            return str_ends_with($s, '.0') ? substr($s, 0, -2) : $s;
        };

        $calVideosPosted = (int) ($pCal['videos_posted'] ?? 0);
        $calVideosTarget = max(1, (int) ($pCal['videos_target'] ?? 25));
        $calVideosPts = (float) ($pCal['videos_points'] ?? 0.0);
        $calStoriesCapped = (int) ($pCal['stories_capped_total'] ?? 0);
        $calStoriesExpected = (int) ($pCal['stories_expected_mtd'] ?? 0);
        $calStoriesPts = (float) ($pCal['stories_points'] ?? 0.0);
        $calOnTimePct = (float) ($pCal['on_time_pct'] ?? 0.0);
        $calOnTimePts = (float) ($pCal['on_time_points'] ?? 0.0);
        $calLateCount = (int) ($pCal['late_count'] ?? 0);

        $calBreakdownLines = !empty($pCal['scored'])
            ? [
                [
                    'text' => "Videos: {$calVideosPosted}/{$calVideosTarget} (" . $fmtPts($calVideosPts) . '/25 pts)',
                    'tone' => ($pCal['videos_pct'] ?? 0) >= 85 ? 'hl-emerald' : (($pCal['videos_pct'] ?? 0) >= 60 ? 'hl-champagne' : 'hl-ruby'),
                ],
                [
                    'text' => "Daily Stories: {$calStoriesCapped}/{$calStoriesExpected} (" . $fmtPts($calStoriesPts) . '/15 pts)',
                    'tone' => ($pCal['stories_pct'] ?? 0) >= 85 ? 'hl-emerald' : (($pCal['stories_pct'] ?? 0) >= 60 ? 'hl-champagne' : 'hl-ruby'),
                ],
                [
                    'text' => 'On-Time Plan: ' . $fmtPts($calOnTimePct) . '% (' . $fmtPts($calOnTimePts) . '/5 pts)',
                    'tone' => $calOnTimePct >= 85 ? 'hl-emerald' : ($calOnTimePct >= 60 ? 'hl-champagne' : 'hl-ruby'),
                ],
            ]
            : [];

        $gfxTotal = (int) ($pGfx['graphic_requests_total'] ?? 0) > 0
            ? (int) ($pGfx['graphic_requests_scored_total'] ?? $pGfx['graphic_requests_total'] ?? 0)
            : (int) ($pGfx['graphics_requested'] ?? 0);
        $gfxOnTime = (int) ($pGfx['graphic_requests_total'] ?? 0) > 0
            ? (int) ($pGfx['graphic_requests_on_time_error_free'] ?? 0)
            : (int) ($pGfx['graphics_on_time'] ?? 0);

        $roleSubtitle = $isAssigned
            ? "Social Media Editor · {$stageLabel} — 3-Pillar 100-Point Scorecard"
            : 'Social Media Editor · Unassigned — 3-Pillar 100-Point Scorecard';

        return [
            'owner_key' => $ownerKey,
            'initials' => $this->initialsFor($displayName),
            'name' => $displayName,
            'display_name' => $displayName,
            'role_key' => 'social_media_editor',
            'role_label' => 'Social Media Editor',
            'role_subtitle' => $roleSubtitle,
            'period_label' => $ctx['period_range_label'],
            'overall_pct' => $overallScore,
            'passing_count' => $passing,
            'total_kpis' => $total,
            'overall_badge' => number_format($overallScore, 1) . ' / 100 · ' . ($band['label'] ?? 'Underperforming'),
            'orb_class' => self::healthOrbClass($overallScore),
            'tag_class' => $bandTagClass,
            'columns' => 3,
            'action_label' => $workspaceUrl ? 'Open Content Workspace' : null,
            'action_url' => $workspaceUrl,
            'cards' => [
                [
                    'owner_key' => $ownerKey,
                    'icon' => 'instagram',
                    'orb_class' => $tCal['orb'],
                    'tag_label' => '45% · CALENDAR',
                    'tag_class' => !empty($pCal['passing']) ? 'tag-pass' : 'tag-sana',
                    'tag_url' => $calUrl,
                    'tag_title' => 'Open Monthly Content Calendar',
                    'label' => 'Monthly Content Calendar Execution',
                    'hero_main' => !empty($pCal['scored']) ? (number_format((float) $pCal['pct'], 1) . '%') : '—',
                    'hero_unit' => !empty($pCal['scored']) ? (number_format((float) $pCal['points'], 1) . '/45 pts') : null,
                    'delta_segments' => !empty($pCal['scored'])
                        ? [
                            ['text' => ($pCal['posted_on_time_count'] ?? 0) . '/' . ($pCal['planned_count'] ?? 0) . ' on time', 'class' => $tCal['hl']],
                            ['text' => $calLateCount > 0 ? " • {$calLateCount} late" : ' • IG · TikTok · FB'],
                        ]
                        : [
                            ['text' => 'Future month — not started yet', 'class' => 'hl-champagne'],
                            ['text' => ' • 45% pillar weight'],
                        ],
                    'breakdown_lines' => $calBreakdownLines,
                    'bar_pct' => !empty($pCal['scored']) ? max(4.0, min(100.0, (float) $pCal['pct'])) : 0.0,
                    'bar_class' => $tCal['bar'],
                    'scale_left' => '0%',
                    'scale_right' => '45 pts max',
                ],
                [
                    'owner_key' => $ownerKey,
                    'icon' => 'check-circle',
                    'orb_class' => $tGfx['orb'],
                    'tag_label' => '35% · GRAPHICS',
                    'tag_class' => !empty($pGfx['passing']) ? 'tag-pass' : 'tag-sana',
                    'tag_url' => $gfxUrl,
                    'tag_title' => 'Open Graphic Posts',
                    'label' => 'Graphic Posts On-Time & Zero-Error',
                    'hero_main' => !empty($pGfx['scored']) ? (number_format((float) $pGfx['pct'], 1) . '%') : '—',
                    'hero_unit' => !empty($pGfx['scored']) ? (number_format((float) $pGfx['points'], 1) . '/35 pts') : null,
                    'delta_segments' => !empty($pGfx['scored'])
                        ? [
                            ['text' => "{$gfxOnTime}/{$gfxTotal} delivered on time & error-free", 'class' => $tGfx['hl']],
                            ['text' => ((int) ($pGfx['graphic_requests_overdue'] ?? 0) > 0)
                                ? (' • ' . (int) $pGfx['graphic_requests_overdue'] . ' overdue')
                                : ' • Zero revision delays'],
                        ]
                        : [
                            ['text' => 'No graphic posts due or completed yet', 'class' => 'hl-champagne'],
                            ['text' => ' • 35% pillar weight'],
                        ],
                    'bar_pct' => !empty($pGfx['scored']) ? max(4.0, min(100.0, (float) $pGfx['pct'])) : 0.0,
                    'bar_class' => $tGfx['bar'],
                    'scale_left' => '0%',
                    'scale_right' => '35 pts max',
                ],
                [
                    'owner_key' => $ownerKey,
                    'icon' => 'box',
                    'orb_class' => $tDrive['orb'],
                    'tag_label' => '20% · ASSETS',
                    'tag_class' => !empty($pDrive['passing']) ? 'tag-pass' : 'tag-sana',
                    'tag_url' => $driveUrl,
                    'tag_title' => 'Open Asset Management (Friday Drive Audits)',
                    'label' => 'Asset Management (Drive Audits)',
                    'hero_main' => !empty($pDrive['scored']) ? (number_format((float) $pDrive['pct'], 1) . '%') : '—',
                    'hero_unit' => !empty($pDrive['scored']) ? (number_format((float) $pDrive['points'], 1) . '/20 pts') : null,
                    'delta_segments' => !empty($pDrive['scored'])
                        ? [
                            ['text' => ($pDrive['passed_audits'] ?? 0) . '/' . ($pDrive['total_audits'] ?? 0) . ' Friday audits passed', 'class' => $tDrive['hl']],
                            ['text' => ' • ' . ($pDrive['unfiled_clips_total'] ?? 0) . ' unfiled clips'],
                        ]
                        : [
                            ['text' => 'No Friday Drive audits logged yet', 'class' => 'hl-champagne'],
                            ['text' => ' • 20% pillar weight'],
                        ],
                    'bar_pct' => !empty($pDrive['scored']) ? max(4.0, min(100.0, (float) $pDrive['pct'])) : 0.0,
                    'bar_class' => $tDrive['bar'],
                    'scale_left' => '0%',
                    'scale_right' => '20 pts max',
                ],
            ],
        ];
    }

    private function presentSocialMediaAgent(array $sm, array $ctx, ?User $viewer): array
    {
        $ownerKey = (string) ($sm['owner_key'] ?? 'sm_agent');
        $displayName = (string) ($sm['name'] ?? $sm['specialist_name'] ?? 'Social Media Agent');
        $specialistId = $sm['specialist_id'] ?? $sm['user_id'] ?? null;
        $isAssigned = array_key_exists('is_assigned', $sm) ? (bool) $sm['is_assigned'] : ($specialistId !== null);
        $overallScore = (float) ($sm['overall_score'] ?? 0.0);
        $passing = (int) ($sm['passing_kpis_count'] ?? 0);
        $total = (int) ($sm['total_kpis_count'] ?? 3);
        $band = $sm['band'] ?? SocialMediaKpiScoreService::gradeBand($overallScore);
        $stageLabel = (string) ($sm['employment_stage_label'] ?? '2-Week Free Trial');

        $pillars = $sm['pillars'] ?? [];
        $pInbound = $pillars['inbound_queries'] ?? [];
        $pInf = $pillars['influencers'] ?? [];
        $pDm = $pillars['dm_management'] ?? [];

        $canOpenWorkspace = !$viewer
            || $viewer->isAdmin()
            || in_array(
                strtolower(trim((string) $viewer->role)),
                ['ops_lead', 'social_media_editor', 'social_media_agent', 'social_media_specialist', 'marketing_specialist'],
                true
            );

        $month = $ctx['month'] ?? now('Asia/Qatar')->format('Y-m');
        $baseParams = array_filter([
            'month' => $month,
            'specialist' => $specialistId,
        ]);

        $workspaceUrl = $canOpenWorkspace ? route('kpi.social-media.index', $baseParams) : null;
        $inboundUrl = $canOpenWorkspace ? route('kpi.social-media.inbound-queries', $baseParams) : null;
        $infUrl = $canOpenWorkspace ? route('kpi.social-media.influencers', $baseParams) : null;
        $dmUrl = $canOpenWorkspace ? route('kpi.social-media.dm-management', $baseParams) : null;

        $bandTagClass = match ($band['tone'] ?? 'rose') {
            'emerald' => 'tag-pass',
            'amber' => 'tag-champagne',
            default => 'tag-ruby',
        };

        $pillarTone = static function (?float $pct, bool $scored): array {
            if (!$scored || $pct === null) {
                return ['orb' => 'orb-champagne', 'bar' => 'fill-champagne', 'hl' => 'hl-champagne'];
            }
            if ($pct >= 85.0) {
                return ['orb' => 'orb-emerald', 'bar' => 'fill-emerald', 'hl' => 'hl-emerald'];
            }
            if ($pct >= 70.0) {
                return ['orb' => 'orb-amber', 'bar' => 'fill-champagne', 'hl' => 'hl-champagne'];
            }

            return ['orb' => 'orb-ruby', 'bar' => 'fill-rose-gold', 'hl' => 'hl-ruby'];
        };

        $isBaseline = !empty($pInbound['is_baseline']);
        $tInbound = $isBaseline
            ? ['orb' => 'orb-champagne', 'bar' => 'fill-champagne', 'hl' => 'hl-champagne']
            : $pillarTone($pInbound['pct'] ?? null, !empty($pInbound['scored']));
        $tInf = $pillarTone($pInf['pct'] ?? null, !empty($pInf['scored']));
        $tDm = $pillarTone($pDm['pct'] ?? null, !empty($pDm['scored']));

        $igQ = (int) ($pInbound['platforms']['instagram']['total'] ?? 0);
        $ttQ = (int) ($pInbound['platforms']['tiktok']['total'] ?? 0);
        $fbQ = (int) ($pInbound['platforms']['facebook']['total'] ?? 0);

        $oaTarget = max(1, (int) ($pInf['old_airport_target'] ?? 2));
        $wkTarget = max(1, (int) ($pInf['wakrah_target'] ?? 2));
        $totalInfTarget = max(2, (int) ($pInf['total_target'] ?? ($oaTarget + $wkTarget)));

        $roleSubtitle = $isAssigned
            ? "Social Media Agent · {$stageLabel} — 3-Pillar 100-Point Scorecard"
            : 'Social Media Agent · Unassigned — 3-Pillar 100-Point Scorecard';

        return [
            'owner_key' => $ownerKey,
            'initials' => $this->initialsFor($displayName),
            'name' => $displayName,
            'display_name' => $displayName,
            'role_key' => 'social_media_agent',
            'role_label' => 'Social Media Agent',
            'role_subtitle' => $roleSubtitle,
            'period_label' => $ctx['period_range_label'],
            'overall_pct' => $overallScore,
            'passing_count' => $passing,
            'total_kpis' => $total,
            'overall_badge' => number_format($overallScore, 1) . ' / 100 · ' . ($band['label'] ?? 'Underperforming'),
            'orb_class' => self::healthOrbClass($overallScore),
            'tag_class' => $bandTagClass,
            'columns' => 3,
            'action_label' => $workspaceUrl ? 'Open Content Workspace' : null,
            'action_url' => $workspaceUrl,
            'cards' => [
                [
                    'owner_key' => $ownerKey,
                    'icon' => 'trending-up',
                    'orb_class' => $tInbound['orb'],
                    'tag_label' => $isBaseline ? 'BASELINE' : '45% · QUERIES',
                    'tag_class' => $isBaseline ? 'tag-champagne' : (!empty($pInbound['passing']) ? 'tag-pass' : 'tag-sana'),
                    'tag_url' => $inboundUrl,
                    'tag_title' => 'Open Qualified Inbound Queries',
                    'label' => 'Qualified Inbound Queries',
                    'hero_main' => number_format((int) ($pInbound['total_qualified'] ?? 0)),
                    'hero_unit' => $isBaseline
                        ? 'Baseline Month'
                        : ('/' . number_format((int) ($pInbound['target'] ?? 0)) . ' · ' . number_format((float) ($pInbound['points'] ?? 0), 1) . '/45 pts'),
                    'delta_segments' => [
                        ['text' => "IG {$igQ} · TT {$ttQ} · FB {$fbQ}", 'class' => $tInbound['hl']],
                        ['text' => $isBaseline ? ' • Month 1 Baseline (non-penalizing)' : (' • ' . number_format((float) ($pInbound['pct'] ?? 0), 1) . '% of target')],
                    ],
                    'bar_pct' => $isBaseline
                        ? (((int) ($pInbound['total_qualified'] ?? 0)) > 0 ? 100.0 : 0.0)
                        : max(4.0, min(100.0, (float) ($pInbound['pct'] ?? 0))),
                    'bar_class' => $tInbound['bar'],
                    'scale_left' => $isBaseline ? 'Baseline' : '0%',
                    'scale_right' => $isBaseline ? '45% (Month 2+)' : '45 pts max',
                ],
                [
                    'owner_key' => $ownerKey,
                    'icon' => 'users-check',
                    'orb_class' => $tInf['orb'],
                    'tag_label' => '30% · COLLABS',
                    'tag_class' => !empty($pInf['passing']) ? 'tag-pass' : 'tag-sana',
                    'tag_url' => $infUrl,
                    'tag_title' => 'Open Influencer Collaborations',
                    'label' => 'Influencer Collaborations',
                    'hero_main' => (string) ($pInf['qualified_capped'] ?? 0) . '/' . $totalInfTarget,
                    'hero_unit' => !empty($pInf['scored']) ? (number_format((float) $pInf['points'], 1) . '/30 pts') : '0/30 pts',
                    'delta_segments' => [
                        ['text' => 'Old Airport ' . ($pInf['old_airport_qualified'] ?? 0) . "/{$oaTarget} · Al Wakrah " . ($pInf['wakrah_qualified'] ?? 0) . "/{$wkTarget}", 'class' => $tInf['hl']],
                        ['text' => ' • 3-step verified'],
                    ],
                    'bar_pct' => !empty($pInf['scored']) ? max(4.0, min(100.0, (float) $pInf['pct'])) : 0.0,
                    'bar_class' => $tInf['bar'],
                    'scale_left' => '0/' . $totalInfTarget,
                    'scale_right' => '30 pts max',
                ],
                [
                    'owner_key' => $ownerKey,
                    'icon' => 'message-circle',
                    'orb_class' => $tDm['orb'],
                    'tag_label' => '25% · DM SLA',
                    'tag_class' => !empty($pDm['passing']) ? 'tag-pass' : 'tag-sana',
                    'tag_url' => $dmUrl,
                    'tag_title' => 'Open DM & Comment Spot Checks',
                    'label' => 'DM & Comment Management SLA',
                    'hero_main' => !empty($pDm['scored']) ? (number_format((float) $pDm['pct'], 1) . '%') : '—',
                    'hero_unit' => !empty($pDm['scored']) ? (number_format((float) $pDm['points'], 1) . '/25 pts') : null,
                    'delta_segments' => !empty($pDm['scored'])
                        ? [
                            ['text' => ($pDm['passed_checks'] ?? 0) . '/' . ($pDm['total_checks'] ?? 0) . ' spot checks passed', 'class' => $tDm['hl']],
                            ['text' => ' • ≤15 min & 100% WhatsApp'],
                        ]
                        : [
                            ['text' => 'No twice-weekly spot checks yet', 'class' => 'hl-champagne'],
                            ['text' => ' • 25% pillar weight'],
                        ],
                    'bar_pct' => !empty($pDm['scored']) ? max(4.0, min(100.0, (float) $pDm['pct'])) : 0.0,
                    'bar_class' => $tDm['bar'],
                    'scale_left' => '0%',
                    'scale_right' => '25 pts max',
                ],
            ],
        ];
    }

    private function presentSana(array $sana, array $ctx, ?User $viewer): array
    {
        $reels = (int) ($sana['mtd_published_reels'] ?? 0);
        $reelsTarget = (int) ($sana['mtd_reels_target'] ?? 0);
        $stories = (int) ($sana['mtd_published_stories'] ?? 0);
        $storiesTarget = (int) ($sana['mtd_stories_target'] ?? 0);
        $postedTotal = (int) ($sana['mtd_items_completed'] ?? ($reels + $stories));
        $cumulativeTarget = (int) ($sana['mtd_items_target'] ?? 0);
        $execPct = (float) ($sana['weekly_execution_pct'] ?? 0);
        $contentPass = !empty($sana['content_passing']);

        $lateCount = (int) ($sana['late_replies_count'] ?? 0);
        $repliesPass = !empty($sana['replies_sla_passing']);
        $overallPct = (float) ($sana['overall_score_pct'] ?? 0);
        $passing = (int) ($sana['passing_kpis_count'] ?? 0);
        $total = (int) ($sana['total_kpis_count'] ?? 2);
        $sanaWeek = (string) ($sana['in_month_week_start'] ?? now('Asia/Qatar')->startOfWeek(Carbon::MONDAY)->toDateString());

        $contentUrl = $this->safeUrl($viewer, 'kpis', 'kpi.content-calendar.index', ['week' => $sanaWeek]);

        return [
            'owner_key' => 'sana',
            'initials' => 'SA',
            'name' => 'Sana',
            'display_name' => 'Sana',
            'role_subtitle' => "Organic Content & Social — {$total} Executive KPIs",
            'period_label' => $ctx['period_range_label'],
            'overall_pct' => $overallPct,
            'passing_count' => $passing,
            'total_kpis' => $total,
            'overall_badge' => number_format($overallPct, 1) . "% Overall ({$passing}/{$total} Passing)",
            'orb_class' => self::healthOrbClass($overallPct),
            'tag_class' => $passing === $total ? 'tag-pass' : 'tag-sana',
            'columns' => 2,
            'action_label' => $contentUrl ? 'Open Content Calendar' : null,
            'action_url' => $contentUrl,
            'cards' => [
                [
                    'owner_key' => 'sana',
                    'icon' => 'instagram',
                    'orb_class' => 'orb-champagne',
                    'tag_label' => 'SANA',
                    'tag_class' => 'tag-sana',
                    'tag_url' => $contentUrl,
                    'tag_title' => 'Open Weekly Content Schedule',
                    'label' => 'Organic Content Plan (MTD)',
                    'hero_main' => (string) $postedTotal,
                    'hero_unit' => "/ {$cumulativeTarget}",
                    'delta_segments' => [
                        ['text' => "{$reels}/{$reelsTarget} Reels", 'class' => ($contentPass || ($reelsTarget > 0 && $reels >= $reelsTarget)) ? 'hl-emerald' : 'hl-rose'],
                        ['text' => ' • '],
                        ['text' => "{$stories}/{$storiesTarget} Stories", 'class' => ($contentPass || ($storiesTarget > 0 && $stories >= $storiesTarget)) ? 'hl-emerald' : 'hl-champagne'],
                        ['text' => ' • ' . $ctx['short_period_badge']],
                    ],
                    'bar_pct' => min(100.0, max(4.0, $execPct)),
                    'bar_class' => $contentPass ? 'fill-emerald' : 'fill-rose-gold',
                    'scale_left' => '0%',
                    'scale_right' => '100%',
                ],
                [
                    'owner_key' => 'sana',
                    'icon' => 'message-circle',
                    'orb_class' => $repliesPass ? 'orb-emerald' : 'orb-berry',
                    'tag_label' => 'SANA',
                    'tag_class' => 'tag-sana',
                    'tag_url' => $contentUrl,
                    'tag_title' => 'Open Weekly Content Schedule',
                    'label' => 'Social Reply SLA',
                    'hero_main' => (string) $lateCount,
                    'hero_unit' => 'Late',
                    'delta_segments' => [
                        ['text' => 'Target: '],
                        ['text' => '0 late replies', 'class' => $repliesPass ? 'hl-emerald' : 'hl-ruby'],
                        ['text' => ' • ≤ 2h response window'],
                    ],
                    'bar_pct' => $repliesPass ? 100.0 : 4.0,
                    'bar_class' => $repliesPass ? 'fill-emerald' : 'fill-rose-gold',
                    'scale_left' => '0%',
                    'scale_right' => '100% SLA',
                    'is_late_reply_card' => true,
                    'late_count' => $lateCount,
                ],
            ],
        ];
    }

    private function presentBranchManager(
        string $ownerKey,
        array $mgr,
        array $ctx,
        ?User $viewer,
        ?string $displayNameOverride = null
    ): array {
        $branch = (string) ($mgr['branch'] ?? ($ownerKey === 'rhea' ? 'wakrah' : 'old_airport'));
        $branchLabel = $branch === 'wakrah' ? 'Wakrah' : 'Old Airport';
        $ownerName = (string) ($mgr['owner'] ?? ($ownerKey === 'rhea' ? 'Rhea' : 'Ahana'));
        $tagUpper = strtoupper($ownerName);
        $tagClassKey = $ownerKey === 'rhea' ? 'tag-rhea' : 'tag-ahana';

        $expected = (int) ($mgr['expected_evaluations_mtd'] ?? 0);
        $completed = (int) ($mgr['completed_evaluations_mtd'] ?? 0);
        $mondays = (int) ($mgr['mondays_elapsed_count'] ?? 0);
        $evalPct = (float) ($mgr['eval_compliance_pct'] ?? 0);
        $evalPass = !empty($mgr['eval_compliance_passing']);

        $auditsCount = (int) ($mgr['audits_count_mtd'] ?? 0);
        $mysteryAvg = (float) ($mgr['mystery_shopper_avg_pct'] ?? 0);
        $mysteryAttain = (float) ($mgr['mystery_shopper_attainment_pct'] ?? 0);
        $mysteryPass = !empty($mgr['mystery_shopper_passing']);

        $totalCmp = (int) ($mgr['total_complaints_count'] ?? 0);
        $openCmp = (int) ($mgr['open_complaints_count'] ?? 0);
        $carriedOverOpenCmp = (int) ($mgr['carried_over_open_complaints_count'] ?? 0);
        $cmpPct = (float) ($mgr['complaint_sla_pct'] ?? 100.0);
        $cmpPass = array_key_exists('complaint_passing', $mgr) ? (bool) $mgr['complaint_passing'] : true;

        $stockBranch = (string) ($mgr['stock_branch'] ?? (StockWeek::normalizeBranch($branch) ?? 'old_airport'));
        $stockHasData = !empty($mgr['stock_has_data']);
        $stockTracked = (int) ($mgr['stock_tracked_items_count'] ?? 0);
        $stockHealthy = (int) ($mgr['stock_healthy_count'] ?? 0);
        $stockLow = (int) ($mgr['stock_low_count'] ?? 0);
        $stockOut = (int) ($mgr['stock_out_of_stock_count'] ?? 0);
        $stockHealthPct = isset($mgr['stock_health_pct']) ? (float) $mgr['stock_health_pct'] : null;
        $stockPass = !empty($mgr['stock_passing']);
        $stockUpdatesMtd = (int) ($mgr['stock_updates_mtd'] ?? 0);
        $stockAuditsSubmitted = (int) ($mgr['stock_audits_submitted_mtd'] ?? 0);

        $overallPct = (float) ($mgr['overall_score_pct'] ?? 0);
        $passing = (int) ($mgr['passing_kpis_count'] ?? 0);
        $total = (int) ($mgr['total_kpis_count'] ?? 3);

        $evalUrl = $this->safeUrl($viewer, 'kpis', 'kpi.evaluations.index', [
            'branch' => $branch,
            'month' => $ctx['month'],
        ]);
        $auditUrl = $this->safeUrl($viewer, 'kpis', 'kpi.branch-evaluation.index', [
            'branch' => $branch,
            'month' => $ctx['month'],
        ]);
        $complaintsParams = [
            'tab' => 'complaints',
            'complaints_branch' => $branch,
            'complaints_to' => $ctx['period_end'],
        ];
        if ($carriedOverOpenCmp === 0) {
            $complaintsParams['complaints_from'] = $ctx['period_start'];
        }
        $complaintsUrl = $this->safeUrl($viewer, 'staff', 'staffs.index', $complaintsParams);
        $stockUrl = $this->safeUrl($viewer, 'stock', 'stock.index', [
            'branch' => $stockBranch,
        ]);

        $openCmpText = $openCmp > 0 && $carriedOverOpenCmp > 0
            ? "{$openCmp} Open ({$carriedOverOpenCmp} carried over)"
            : "{$openCmp} Open";

        $complaintsCard = [
            'owner_key' => $ownerKey,
            'icon' => 'shield-check',
            'orb_class' => $cmpPass ? 'orb-emerald' : ($openCmp > 0 ? 'orb-ruby' : 'orb-amber'),
            'tag_label' => 'COMPLAINTS',
            'tag_class' => $cmpPass ? 'tag-pass' : ($openCmp > 0 ? 'tag-ruby' : $tagClassKey),
            'tag_url' => $complaintsUrl,
            'tag_title' => "Open {$branchLabel} Branch Complaints",
            'label' => 'Branch Complaints',
            'hero_main' => number_format($cmpPct, 0) . '%',
            'hero_unit' => ($totalCmp === 0 && $openCmp === 0) ? '0 Open' : null,
            'delta_segments' => [
                ['text' => $openCmpText, 'class' => $openCmp === 0 ? ($cmpPass ? 'hl-emerald' : 'hl-champagne') : 'hl-ruby'],
                ['text' => " · {$totalCmp} total · ≤ 48h SLA"],
            ],
            'bar_pct' => min(100.0, max(4.0, $cmpPct)),
            'bar_class' => $cmpPass ? 'fill-emerald' : ($openCmp > 0 ? 'fill-rose-gold' : 'fill-champagne'),
            'scale_left' => '0%',
            'scale_right' => '100% SLA',
        ];

        $stockDeltaText = "{$stockLow} low · {$stockOut} out of stock";
        $stockActivitySuffix = " • {$stockUpdatesMtd} " . Str::plural('update', $stockUpdatesMtd) . ' MTD'
            . ($stockAuditsSubmitted > 0
                ? " ({$stockAuditsSubmitted} " . Str::plural('audit', $stockAuditsSubmitted) . ')'
                : '');

        $stockCard = [
            'owner_key' => $ownerKey,
            'icon' => 'box',
            'orb_class' => !$stockHasData ? 'orb-champagne' : ($stockPass ? 'orb-emerald' : ($stockOut > 0 ? 'orb-ruby' : 'orb-amber')),
            'tag_label' => 'STOCK',
            'tag_class' => !$stockHasData ? 'tag-champagne' : ($stockPass ? 'tag-pass' : $tagClassKey),
            'tag_url' => $stockUrl,
            'tag_title' => "Open {$branchLabel} Branch Stock",
            'label' => 'Branch Stock Health',
            'subnote' => $stockHasData
                ? "{$stockHealthy}/{$stockTracked} active items above par • {$branchLabel}"
                : "No branch stock items configured yet • {$branchLabel}",
            'hero_main' => $stockHasData && $stockHealthPct !== null ? (number_format($stockHealthPct, 1) . '%') : 'N/A',
            'hero_unit' => null,
            'delta_segments' => $stockHasData
                ? [
                    ['text' => $stockDeltaText, 'class' => ($stockLow === 0 && $stockOut === 0) ? 'hl-emerald' : ($stockOut > 0 ? 'hl-ruby' : 'hl-champagne')],
                    ['text' => $stockActivitySuffix],
                ]
                : [
                    ['text' => $stockDeltaText],
                    ['text' => $stockActivitySuffix],
                ],
            'bar_pct' => $stockHasData && $stockHealthPct !== null ? min(100.0, max(4.0, $stockHealthPct)) : 0.0,
            'bar_class' => !$stockHasData ? 'fill-champagne' : ($stockPass ? 'fill-emerald' : ($stockOut > 0 ? 'fill-ruby' : 'fill-champagne')),
            'scale_left' => $stockHasData ? '0%' : 'N/A',
            'scale_right' => '85% Target',
        ];

        return [
            'owner_key' => $ownerKey,
            'initials' => $this->initialsFor($displayNameOverride ?: $ownerName),
            'name' => $ownerName,
            'display_name' => $displayNameOverride ?: $ownerName,
            'role_subtitle' => "{$branchLabel} Branch Manager — {$total} Executive KPIs",
            'period_label' => $ctx['period_range_label'],
            'overall_pct' => $overallPct,
            'passing_count' => $passing,
            'total_kpis' => $total,
            'overall_badge' => number_format($overallPct, 1) . "% Overall ({$passing}/{$total} Passing)",
            'orb_class' => self::healthOrbClass($overallPct),
            'tag_class' => $passing === $total ? 'tag-pass' : $tagClassKey,
            'columns' => 2,
            'action_label' => $evalUrl ? 'Open Staff Evaluations' : null,
            'action_url' => $evalUrl,
            'cards' => [
                [
                    'owner_key' => $ownerKey,
                    'icon' => 'star',
                    'orb_class' => $evalPass ? 'orb-emerald' : 'orb-rose',
                    'tag_label' => $tagUpper,
                    'tag_class' => $tagClassKey,
                    'tag_url' => $evalUrl,
                    'tag_title' => 'Open Salon Staff Evaluations',
                    'label' => 'Monday Staff Evaluation Compliance',
                    'hero_main' => number_format($evalPct, 1) . '%',
                    'hero_unit' => null,
                    'delta_segments' => [
                        ['text' => "{$completed}/{$expected} Evaluated", 'class' => $evalPass ? 'hl-emerald' : 'hl-rose'],
                        ['text' => ' • ' . $mondays . ' ' . Str::plural('Mon', $mondays) . ' MTD (100% Target)'],
                    ],
                    'bar_pct' => min(100.0, max(4.0, $evalPct)),
                    'bar_class' => $evalPass ? 'fill-emerald' : 'fill-rose-gold',
                    'scale_left' => '0%',
                    'scale_right' => '100%',
                ],
                [
                    'owner_key' => $ownerKey,
                    'icon' => 'clipboard-check',
                    'orb_class' => $mysteryPass ? 'orb-emerald' : 'orb-rose',
                    'tag_label' => $tagUpper,
                    'tag_class' => $tagClassKey,
                    'tag_url' => $auditUrl,
                    'tag_title' => "Open {$branchLabel} Branch Evaluations",
                    'label' => 'Branch Mystery Shopper Score',
                    'hero_main' => number_format($mysteryAvg, 1) . '%',
                    'hero_unit' => null,
                    'delta_segments' => [
                        ['text' => 'Target: '],
                        ['text' => '≥ 85.0% avg', 'class' => $mysteryPass ? 'hl-emerald' : 'hl-ruby'],
                        ['text' => " ({$auditsCount} Evaluations MTD)"],
                    ],
                    'bar_pct' => min(100.0, max(4.0, $mysteryAttain)),
                    'bar_class' => $mysteryPass ? 'fill-emerald' : 'fill-rose-gold',
                    'scale_left' => '0%',
                    'scale_right' => '85% Target',
                ],
                $complaintsCard,
                $stockCard,
            ],
        ];
    }

    private function presentChatAgent(
        string $ownerKey,
        array $agent,
        array $ctx,
        ?User $viewer,
        ?string $displayNameOverride = null
    ): array {
        $ownerName = (string) ($agent['owner'] ?? ucfirst($ownerKey));
        $tagUpper = strtoupper(explode(' ', trim($displayNameOverride ?: $ownerName))[0] ?: 'AGENT');
        $tagClassKey = match ($ownerKey) {
            'areeba' => 'tag-areeba',
            'zoya' => 'tag-zoya',
            default => 'tag-rose',
        };

        $isCurrent = (bool) $ctx['is_current_month'];
        $todayBk = (int) ($agent['today_bookings'] ?? 0);
        $todayPendingTime = (int) ($agent['today_pending_time_count'] ?? 0);
        $todayPct = (float) ($agent['today_attainment_pct'] ?? 0);
        $mtdBk = (int) ($agent['mtd_bookings'] ?? 0);
        $mtdTarget = (int) ($agent['mtd_target'] ?? (self::AGENT_DAILY_BOOKING_QUOTA * $ctx['days_elapsed']));
        $fullMoTarget = (int) ($agent['full_month_target'] ?? (self::AGENT_DAILY_BOOKING_QUOTA * $ctx['days_in_month']));
        $mtdPct = (float) ($agent['mtd_attainment_pct'] ?? 0);
        $dailyAvg = (float) ($agent['daily_avg_pace'] ?? 0);
        $dailyAvgPct = (float) ($agent['daily_avg_pct'] ?? 0);
        $bkPass = !empty($agent['booking_passing']);
        $card2Pass = $isCurrent ? ($todayBk >= self::AGENT_DAILY_BOOKING_QUOTA) : ($dailyAvg >= (float) self::AGENT_DAILY_BOOKING_QUOTA);
        $card2BarPct = $isCurrent ? $todayPct : $dailyAvgPct;
        $overallPct = (float) ($agent['overall_score_pct'] ?? $mtdPct);
        $passing = (int) ($agent['passing_kpis_count'] ?? ($bkPass ? 1 : 0));
        $total = (int) ($agent['total_kpis_count'] ?? 1);

        $agentsQuery = ['month' => $ctx['month']];
        if (!empty($agent['agent_user_id'])) {
            $agentsQuery['agent'] = (int) $agent['agent_user_id'];
        } elseif (trim($ownerName) !== '') {
            $agentsQuery['agent'] = strtolower(explode(' ', trim($ownerName))[0]);
        }
        if (!empty($ctx['period_start'])) {
            $agentsQuery['from'] = $ctx['period_start'];
        }
        if (!empty($ctx['period_end'])) {
            $agentsQuery['to'] = $ctx['period_end'];
        }
        $agentsUrl = $this->safeUrl($viewer, 'kpis', 'kpi.agents.index', $agentsQuery);

        return [
            'owner_key' => $ownerKey,
            'initials' => $this->initialsFor($displayNameOverride ?: $ownerName),
            'name' => $ownerName,
            'display_name' => $displayNameOverride ?: $ownerName,
            'role_subtitle' => 'Customer Service Chat Agent — 13 Bookings/Day Quota',
            'period_label' => $ctx['period_range_label'],
            'overall_pct' => $overallPct,
            'passing_count' => $passing,
            'total_kpis' => $total,
            'overall_badge' => number_format($overallPct, 1) . "% MTD Quota ({$mtdBk}/{$mtdTarget} Bookings)",
            'orb_class' => self::healthOrbClass($overallPct),
            'tag_class' => $bkPass ? 'tag-pass' : $tagClassKey,
            'columns' => 2,
            'action_label' => $agentsUrl ? 'Open Agent Scorecard' : null,
            'action_url' => $agentsUrl,
            'cards' => [
                [
                    'owner_key' => $ownerKey,
                    'icon' => 'calendar-check',
                    'orb_class' => $bkPass ? 'orb-emerald' : 'orb-rose',
                    'tag_label' => $tagUpper,
                    'tag_class' => $tagClassKey,
                    'tag_url' => $agentsUrl,
                    'tag_title' => 'Open Agent Booking Targets',
                    'label' => 'MTD Booking Quota',
                    'label_title' => AgentBookingQuotaCalculator::UI_TOOLTIP_COPY,
                    'subnote' => AgentBookingQuotaCalculator::UI_TOOLTIP_COPY,
                    'hero_main' => (string) $mtdBk,
                    'hero_unit' => "/ {$mtdTarget}",
                    'delta_segments' => [
                        ['text' => number_format($mtdPct, 1) . '%', 'class' => $bkPass ? 'hl-emerald' : 'hl-rose'],
                        ['text' => " of MTD Target (13/day × {$ctx['days_elapsed']} days • {$fullMoTarget} Full Mo)"],
                    ],
                    'bar_pct' => min(100.0, max(0.0, $mtdPct)),
                    'bar_class' => $bkPass ? 'fill-emerald' : 'fill-rose-gold',
                    'scale_left' => '0%',
                    'scale_right' => '100%',
                ],
                [
                    'owner_key' => $ownerKey,
                    'icon' => 'clock',
                    'orb_class' => $card2Pass ? 'orb-emerald' : 'orb-rose',
                    'tag_label' => $tagUpper,
                    'tag_class' => $tagClassKey,
                    'tag_url' => $agentsUrl,
                    'tag_title' => 'Open Agent Shift Logs',
                    'label' => $isCurrent ? "Today's Daily Booking Target" : 'Daily Avg Pace',
                    'label_title' => AgentBookingQuotaCalculator::UI_TOOLTIP_COPY,
                    'subnote' => AgentBookingQuotaCalculator::UI_TOOLTIP_COPY,
                    'hero_main' => (string) ($isCurrent ? $todayBk : $dailyAvg),
                    'hero_unit' => '/ 13',
                    'delta_segments' => $isCurrent
                        ? array_values(array_filter([
                            ['text' => number_format($todayPct, 1) . '%', 'class' => $card2Pass ? 'hl-emerald' : 'hl-rose'],
                            ['text' => ' of Daily Quota (' . ($todayBk >= 13 ? 'Daily Quota Met!' : (max(0, 13 - $todayBk) . ' left today')) . ')'],
                            $todayPendingTime > 0
                                ? ['text' => " • incl. {$todayPendingTime} pending time"]
                                : null,
                        ]))
                        : [
                            ['text' => "{$dailyAvg} / 13 per day", 'class' => $card2Pass ? 'hl-emerald' : 'hl-rose'],
                            ['text' => " across {$ctx['month_label']}"],
                        ],
                    'bar_pct' => min(100.0, max(0.0, $card2BarPct)),
                    'bar_class' => $card2Pass ? 'fill-emerald' : 'fill-rose-gold',
                    'scale_left' => '0%',
                    'scale_right' => '100%',
                ],
            ],
        ];
    }

    private function presentArbab(
        array $arbab,
        array $ctx,
        ?User $viewer,
        ?string $displayNameOverride = null
    ): array {
        $ownerName = $displayNameOverride ?: (string) ($arbab['owner'] ?? 'Arbab');
        $teamsPassing = (int) ($arbab['teams_passing_count'] ?? 0);
        $totalTeams = (int) ($arbab['total_remote_teams_count'] ?? 0);
        $teamsNeedingAttn = (int) ($arbab['teams_needing_attention_count'] ?? max(0, $totalTeams - $teamsPassing));
        $attainmentPct = (float) ($arbab['overall_score_pct'] ?? 0.0);
        $avgTeamScore = (float) ($arbab['avg_remote_team_score_pct'] ?? 0.0);
        $isPassingAll = !empty($arbab['is_passing_all']);
        $remoteTeams = $arbab['remote_teams'] ?? [];

        $opsUrl = $this->safeUrl($viewer, 'staff', 'staff.ops-tracker.index');
        $month = (string) ($ctx['month'] ?? now('Asia/Qatar')->format('Y-m'));

        $overallBadge = $isPassingAll
            ? (number_format($attainmentPct, 1) . "% · Target Met ({$teamsPassing}/{$totalTeams} Remote Teams Passing)")
            : (number_format($attainmentPct, 1) . "% · Action Required ({$teamsPassing}/{$totalTeams} Remote Teams Passing)");

        $roleSubtitle = 'Remote Operations Oversight — Avg Team Score '
            . number_format($avgTeamScore, 1) . '%'
            . ($isPassingAll
                ? ' · All remote teams on target'
                : " · {$teamsNeedingAttn} " . Str::plural('team', $teamsNeedingAttn) . ' need follow-up');

        $headerTagClass = $isPassingAll
            ? 'tag-pass'
            : ($attainmentPct >= 50.0 ? 'tag-champagne' : 'tag-ruby');

        $cards = [];
        foreach ($remoteTeams as $team) {
            $scorePct = (float) ($team['score_pct'] ?? 0.0);
            $scoreUnit = (string) ($team['score_unit'] ?? '%');
            $isPassing = !empty($team['passing']);
            $tone = (string) ($team['status_tone'] ?? ($isPassing ? 'emerald' : 'rose'));
            $inHub = !empty($team['in_hub']);
            $targetOwnerKey = (string) ($team['owner_key'] ?? '');

            $orbClass = match ($tone) {
                'emerald' => 'orb-emerald',
                'amber' => 'orb-amber',
                default => 'orb-ruby',
            };
            $tagClass = match ($tone) {
                'emerald' => 'tag-pass',
                'amber' => 'tag-champagne',
                default => 'tag-ruby',
            };
            $barClass = match ($tone) {
                'emerald' => 'fill-emerald',
                'amber' => 'fill-champagne',
                default => 'fill-rose-gold',
            };
            $hlClass = match ($tone) {
                'emerald' => 'hl-emerald',
                'amber' => 'hl-champagne',
                default => 'hl-ruby',
            };

            $viewUrl = $inHub
                ? $this->safeUrl($viewer, 'kpis', 'kpi.hub', ['month' => $month, 'owner' => $targetOwnerKey])
                : $this->safeUrl($viewer, 'kpis', 'kpi.social-media.index', ['month' => $month]);

            $cards[] = [
                'owner_key' => 'arbab',
                'icon' => (string) ($team['icon'] ?? 'users-check'),
                'orb_class' => $orbClass,
                'tag_label' => (string) ($team['status_label'] ?? ($isPassing ? 'Passing' : 'Needs Follow-Up')),
                'tag_class' => $tagClass,
                'tag_url' => null,
                'label' => (string) ($team['team_label'] ?? 'Remote Team'),
                'subnote' => (string) ($team['staff_name'] ?? 'Unassigned'),
                'hero_main' => $scoreUnit === '%'
                    ? (number_format($scorePct, 1) . '%')
                    : number_format($scorePct, 1),
                'hero_unit' => $scoreUnit === '%' ? null : $scoreUnit,
                'delta_segments' => [
                    ['text' => (string) ($team['gap_callout'] ?? ''), 'class' => $hlClass],
                ],
                'bar_pct' => min(100.0, max(4.0, $scorePct)),
                'bar_class' => $barClass,
                'scale_left' => $scoreUnit === '%' ? '0%' : '0',
                'scale_right' => $scoreUnit === '%' ? '100%' : '100',
                'footer_link_label' => $viewUrl ? 'View Scorecard' : null,
                'footer_link_url' => $viewUrl,
                'footer_select_owner' => ($viewUrl && $inHub) ? $targetOwnerKey : null,
            ];
        }

        return [
            'owner_key' => 'arbab',
            'initials' => $this->initialsFor($ownerName),
            'name' => $ownerName,
            'display_name' => $ownerName,
            'role_subtitle' => $roleSubtitle,
            'period_label' => $ctx['period_range_label'],
            'overall_pct' => $attainmentPct,
            'passing_count' => $teamsPassing,
            'total_kpis' => $totalTeams,
            'overall_badge' => $overallBadge,
            'orb_class' => $isPassingAll ? 'orb-emerald' : self::healthOrbClass($attainmentPct),
            'tag_class' => $headerTagClass,
            'columns' => count($cards) <= 4 ? 2 : 3,
            'action_label' => $opsUrl ? 'Open Ops Tracker' : null,
            'action_url' => $opsUrl,
            'ops_items' => $arbab['open_items'] ?? [],
            'remote_teams' => $remoteTeams,
            'cards' => $cards,
        ];
    }

    private function presentSundus(
        array $sundus,
        array $ctx,
        ?User $viewer,
        ?string $displayNameOverride = null
    ): array {
        $weeksElapsed = (int) ($sundus['weeks_elapsed'] ?? 1);
        $weeklyTarget = (int) ($sundus['weekly_target'] ?? self::SUNDUS_WEEKLY_BRANCH_EVAL_TARGET);
        $mtdTarget = (int) ($sundus['mtd_target_per_branch'] ?? ($weeksElapsed * $weeklyTarget));

        $oaMtd = (int) ($sundus['old_airport_mtd'] ?? 0);
        $oaWeek = (int) ($sundus['old_airport_week'] ?? 0);
        $oaPct = (float) ($sundus['old_airport_pct'] ?? 0);
        $oaPass = !empty($sundus['old_airport_passing']);

        $wkMtd = (int) ($sundus['wakrah_mtd'] ?? 0);
        $wkWeek = (int) ($sundus['wakrah_week'] ?? 0);
        $wkPct = (float) ($sundus['wakrah_pct'] ?? 0);
        $wkPass = !empty($sundus['wakrah_passing']);

        $overallPct = (float) ($sundus['overall_score_pct'] ?? 0);
        $passing = (int) ($sundus['passing_kpis_count'] ?? 0);
        $total = (int) ($sundus['total_kpis_count'] ?? 2);

        $oaUrl = $this->safeUrl($viewer, 'operations|kpis', 'kpi.branch-evaluation.index', [
            'branch' => 'old_airport',
            'month' => $ctx['month'],
        ]);
        $wkUrl = $this->safeUrl($viewer, 'operations|kpis', 'kpi.branch-evaluation.index', [
            'branch' => 'wakrah',
            'month' => $ctx['month'],
        ]);

        return [
            'owner_key' => 'sundus',
            'initials' => $this->initialsFor($displayNameOverride ?: 'Sundus'),
            'name' => 'Sundus',
            'display_name' => $displayNameOverride ?: 'Sundus',
            'role_subtitle' => "Admin — Branch Execution Audits ({$total} KPIs)",
            'period_label' => $ctx['period_range_label'],
            'overall_pct' => $overallPct,
            'passing_count' => $passing,
            'total_kpis' => $total,
            'overall_badge' => number_format($overallPct, 1) . "% Overall ({$passing}/{$total} Passing)",
            'orb_class' => self::healthOrbClass($overallPct),
            'tag_class' => $passing === $total ? 'tag-pass' : 'tag-champagne',
            'columns' => 2,
            'action_label' => $oaUrl ? 'Open Branch Evaluations' : null,
            'action_url' => $this->safeUrl($viewer, 'operations|kpis', 'kpi.branch-evaluation.index', ['month' => $ctx['month']]),
            'cards' => [
                [
                    'owner_key' => 'sundus',
                    'icon' => 'clipboard-check',
                    'orb_class' => $oaPass ? 'orb-emerald' : 'orb-rose',
                    'tag_label' => 'SUNDUS',
                    'tag_class' => $oaPass ? 'tag-pass' : 'tag-rose',
                    'tag_url' => $oaUrl,
                    'tag_title' => 'View Old Airport Branch Evaluations',
                    'label' => 'Old Airport Branch Evaluations',
                    'subnote' => 'Counts only audits submitted under Sundus\'s login',
                    'hero_main' => (string) $oaMtd,
                    'hero_unit' => "/ {$mtdTarget} MTD",
                    'delta_segments' => [
                        ['text' => "{$oaWeek}/{$weeklyTarget} This Week", 'class' => $oaWeek >= $weeklyTarget ? 'hl-emerald' : 'hl-champagne'],
                        ['text' => " • " . number_format($oaPct, 1) . "% MTD (Target: {$weeklyTarget}/week × {$weeksElapsed}w)"],
                    ],
                    'bar_pct' => min(100.0, max(4.0, $oaPct)),
                    'bar_class' => $oaPass ? 'fill-emerald' : 'fill-rose-gold',
                    'scale_left' => '0',
                    'scale_right' => "{$mtdTarget} MTD Target",
                ],
                [
                    'owner_key' => 'sundus',
                    'icon' => 'clipboard-check',
                    'orb_class' => $wkPass ? 'orb-emerald' : 'orb-champagne',
                    'tag_label' => 'SUNDUS',
                    'tag_class' => $wkPass ? 'tag-pass' : 'tag-champagne',
                    'tag_url' => $wkUrl,
                    'tag_title' => 'View Al Wakrah Branch Evaluations',
                    'label' => 'Al Wakrah Branch Evaluations',
                    'subnote' => 'Counts only audits submitted under Sundus\'s login',
                    'hero_main' => (string) $wkMtd,
                    'hero_unit' => "/ {$mtdTarget} MTD",
                    'delta_segments' => [
                        ['text' => "{$wkWeek}/{$weeklyTarget} This Week", 'class' => $wkWeek >= $weeklyTarget ? 'hl-emerald' : 'hl-champagne'],
                        ['text' => " • " . number_format($wkPct, 1) . "% MTD (Target: {$weeklyTarget}/week × {$weeksElapsed}w)"],
                    ],
                    'bar_pct' => min(100.0, max(4.0, $wkPct)),
                    'bar_class' => $wkPass ? 'fill-emerald' : 'fill-champagne',
                    'scale_left' => '0',
                    'scale_right' => "{$mtdTarget} MTD Target",
                ],
            ],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $weeklyEvaluations
     * @param  list<array<string, mixed>>  $myComplaints
     * @param  array<string, mixed>|null  $punctuality
     * @param  array<string, mixed>|null  $production
     */
    private function presentSalonStaff(
        string $displayName,
        string $roleLabel,
        string $periodLabel,
        array $weeklyEvaluations,
        array $myComplaints,
        string $ownerKey = 'salon_staff',
        ?array $punctuality = null,
        ?array $production = null,
        int $daysElapsed = 1
    ): array {
        $evalCount = count($weeklyEvaluations);
        $evalAvg = $evalCount > 0
            ? round(collect($weeklyEvaluations)->avg(fn ($e) => (float) $e['score']), 2)
            : null;
        $evalAvgPct = $evalAvg !== null ? min(100.0, round(($evalAvg / 5.0) * 100, 1)) : 0.0;
        $evalPass = $evalAvg !== null && $evalAvg >= 4.0;

        $complaintsCount = count($myComplaints);
        $unresolvedCount = collect($myComplaints)->where('status', 'Under Review')->count();
        $complaintsClean = $complaintsCount === 0;

        $punctualityData = $punctuality ?? StaffAttendance::summarizePunctuality(collect());
        $checkInsCount = (int) ($punctualityData['check_ins_count'] ?? 0);
        $onTimeCount = (int) ($punctualityData['on_time_count'] ?? 0);
        $lateCount = (int) ($punctualityData['late_count'] ?? 0);
        $avgLateMinutes = (int) ($punctualityData['avg_late_minutes'] ?? 0);
        $hasCheckIns = !empty($punctualityData['has_check_ins']) && ($punctualityData['punctuality_pct'] ?? null) !== null;
        $punctualityPct = $hasCheckIns ? (float) $punctualityData['punctuality_pct'] : null;
        $punctualityPass = $hasCheckIns && !empty($punctualityData['is_passing']);
        $checkInWord = Str::plural('check-in', $checkInsCount);

        $productionData = $production ?? [
            'total_services' => 0,
            'completed_visits_count' => 0,
            'total_revenue_qar' => 0.0,
            'avg_per_service_qar' => 0.0,
        ];
        $totalServices = (int) ($productionData['total_services'] ?? 0);
        $completedVisits = (int) ($productionData['completed_visits_count'] ?? 0);
        $totalRevenueQar = round((float) ($productionData['total_revenue_qar'] ?? 0.0), 2);
        $avgPerServiceQar = $totalServices > 0 ? round($totalRevenueQar / $totalServices, 2) : 0.0;
        $safeDaysElapsed = max(1, $daysElapsed);
        $avgServicesPerDay = number_format($totalServices / $safeDaysElapsed, 1);

        $servicesWord = Str::plural('service', $totalServices);
        $visitsWord = Str::plural('completed visit', $completedVisits);
        $heroRevenue = $totalRevenueQar === floor($totalRevenueQar)
            ? number_format($totalRevenueQar, 0)
            : number_format($totalRevenueQar, 2);
        $formattedAvgPerService = ($avgPerServiceQar === floor($avgPerServiceQar)
            ? number_format($avgPerServiceQar, 0)
            : number_format($avgPerServiceQar, 2)) . ' QAR';

        $scoreSummary = $this->computeSalonStaffOverallScore(
            evalAvg: $evalAvg,
            evalAvgPct: $evalAvgPct,
            evalPass: $evalPass,
            complaintsCount: $complaintsCount,
            complaintsClean: $complaintsClean,
            punctuality: $punctualityData
        );
        $passing = $scoreSummary['passing'];
        $total = $scoreSummary['total_scored'];
        $overallPct = $scoreSummary['overall_pct'];

        $punctualityOrb = !$hasCheckIns
            ? 'orb-champagne'
            : ($punctualityPass ? 'orb-emerald' : ($punctualityPct >= 75.0 ? 'orb-champagne' : 'orb-ruby'));
        $punctualityTagClass = !$hasCheckIns
            ? 'tag-muted'
            : ($punctualityPass ? 'tag-pass' : 'tag-champagne');
        $punctualityHlClass = !$hasCheckIns
            ? 'hl-champagne'
            : ($punctualityPass ? 'hl-emerald' : ($punctualityPct >= 75.0 ? 'hl-champagne' : 'hl-ruby'));
        $punctualityBarClass = !$hasCheckIns
            ? 'fill-champagne'
            : ($punctualityPass ? 'fill-emerald' : ($punctualityPct >= 75.0 ? 'fill-champagne' : 'fill-ruby'));

        return [
            'owner_key' => $ownerKey,
            'initials' => $this->initialsFor($displayName),
            'name' => $displayName,
            'display_name' => $displayName,
            'role_subtitle' => "{$roleLabel} — Quality, Punctuality & Production",
            'period_label' => $periodLabel,
            'overall_pct' => $overallPct,
            'passing_count' => $passing,
            'total_kpis' => $total,
            'overall_badge' => ($evalCount > 0 || $hasCheckIns)
                ? (number_format($overallPct, 1) . "% Overall ({$passing}/{$total} Passing)")
                : ($complaintsClean ? 'Clean Service Record' : "{$complaintsCount} Service " . Str::plural('Review', $complaintsCount)),
            'orb_class' => self::healthOrbClass($overallPct),
            'tag_class' => $passing === $total ? 'tag-pass' : 'tag-rose',
            'columns' => 3,
            'action_label' => null,
            'action_url' => null,
            'cards' => [
                [
                    'owner_key' => $ownerKey,
                    'icon' => 'star',
                    'orb_class' => $evalPass ? 'orb-emerald' : 'orb-champagne',
                    'tag_label' => $evalPass ? 'PASSING' : 'QUALITY',
                    'tag_class' => $evalPass ? 'tag-pass' : 'tag-champagne',
                    'tag_url' => null,
                    'label' => 'Weekly Evaluation Average',
                    'hero_main' => $evalAvg !== null ? number_format($evalAvg, 2) : '—',
                    'hero_unit' => '/ 5.0',
                    'delta_segments' => [
                        ['text' => $evalAvg !== null ? (number_format($evalAvgPct, 0) . '%') : 'Not scored yet', 'class' => $evalPass ? 'hl-emerald' : 'hl-champagne'],
                        ['text' => $evalAvg !== null ? ' average score (Target: ≥ 4.0)' : ' • Weekly manager evaluations'],
                    ],
                    'bar_pct' => $evalAvgPct,
                    'bar_class' => $evalPass ? 'fill-emerald' : 'fill-champagne',
                    'scale_left' => '0',
                    'scale_right' => '5.0 Max',
                ],
                [
                    'owner_key' => $ownerKey,
                    'icon' => 'shield-check',
                    'orb_class' => $complaintsClean ? 'orb-emerald' : 'orb-ruby',
                    'tag_label' => $complaintsClean ? 'CLEAN RECORD' : 'REVIEW',
                    'tag_class' => $complaintsClean ? 'tag-pass' : 'tag-ruby',
                    'tag_url' => null,
                    'label' => 'Complaints Count',
                    'hero_main' => (string) $complaintsCount,
                    'hero_unit' => null,
                    'delta_segments' => [
                        ['text' => $complaintsClean ? '0 complaints' : ($unresolvedCount > 0 ? "{$unresolvedCount} under review" : 'All resolved'), 'class' => $complaintsClean ? 'hl-emerald' : ($unresolvedCount > 0 ? 'hl-ruby' : 'hl-champagne')],
                        ['text' => ' • Target: 0 service complaints'],
                    ],
                    'bar_pct' => $complaintsClean ? 100.0 : max(8.0, 100.0 - ($complaintsCount * 25.0)),
                    'bar_class' => $complaintsClean ? 'fill-emerald' : 'fill-ruby',
                    'scale_left' => 'Target: 0',
                    'scale_right' => $complaintsClean ? '100% Clean' : 'Logged',
                ],
                [
                    'owner_key' => $ownerKey,
                    'icon' => 'clock',
                    'orb_class' => $punctualityOrb,
                    'tag_label' => 'PUNCTUALITY',
                    'tag_class' => $punctualityTagClass,
                    'tag_url' => null,
                    'label' => 'Check-in Time Punctuality',
                    'hero_main' => $hasCheckIns ? (number_format($punctualityPct, 1) . '%') : '—',
                    'hero_unit' => null,
                    'delta_segments' => $hasCheckIns
                        ? [
                            ['text' => "{$onTimeCount} on time · {$lateCount} late", 'class' => $punctualityHlClass],
                            ['text' => " out of {$checkInsCount} {$checkInWord}" . ($lateCount > 0 && $avgLateMinutes > 0 ? " • Avg {$avgLateMinutes} min late" : '')],
                        ]
                        : [
                            ['text' => 'No check-ins recorded', 'class' => 'hl-champagne'],
                            ['text' => ' • Target: ≥ 90% on time'],
                        ],
                    'bar_pct' => $hasCheckIns ? max(4.0, min(100.0, $punctualityPct)) : 0.0,
                    'bar_class' => $punctualityBarClass,
                    'scale_left' => '0%',
                    'scale_right' => '100%',
                ],
                [
                    'owner_key' => $ownerKey,
                    'icon' => 'scissors',
                    'orb_class' => 'orb-champagne',
                    'tag_label' => 'PRODUCTION',
                    'tag_class' => 'tag-muted',
                    'tag_url' => null,
                    'label' => 'MTD Service Production: Services Done',
                    'hero_main' => number_format($totalServices),
                    'hero_unit' => $servicesWord,
                    'delta_segments' => $totalServices > 0
                        ? [
                            ['text' => "Across {$completedVisits} {$visitsWord}", 'class' => 'hl-champagne'],
                            ['text' => " · {$avgServicesPerDay}/day avg"],
                        ]
                        : [
                            ['text' => '0 completed visits', 'class' => 'hl-champagne'],
                            ['text' => ' · 0.0/day avg'],
                        ],
                    'bar_pct' => $totalServices > 0 ? 100.0 : 0.0,
                    'bar_class' => 'fill-champagne',
                    'scale_left' => 'Informational',
                    'scale_right' => 'Completed & paid',
                ],
                [
                    'owner_key' => $ownerKey,
                    'icon' => 'dollar',
                    'orb_class' => 'orb-rose',
                    'tag_label' => 'VALUE',
                    'tag_class' => 'tag-muted',
                    'tag_url' => null,
                    'label' => 'Service Production: Value of Services',
                    'hero_main' => $heroRevenue,
                    'hero_unit' => 'QAR',
                    'delta_segments' => [
                        ['text' => "Avg {$formattedAvgPerService} / service", 'class' => 'hl-rose'],
                        ['text' => " · {$totalServices} {$servicesWord} done"],
                    ],
                    'bar_pct' => $totalRevenueQar > 0 ? 100.0 : 0.0,
                    'bar_class' => 'fill-rose-gold',
                    'scale_left' => 'Informational',
                    'scale_right' => 'Completed & paid',
                ],
            ],
        ];
    }

    private function presentLegalTeamMember(
        array $legal,
        array $ctx,
        ?User $viewer,
        ?string $displayNameOverride = null
    ): array {
        $ownerKey = (string) ($legal['owner_key'] ?? 'legal_team');
        $displayName = $displayNameOverride ?: (string) ($legal['name'] ?? 'Legal Team');
        $periodTotal = (int) ($legal['period_total_count'] ?? 0);
        $periodCompleted = (int) ($legal['period_completed_count'] ?? 0);
        $onTime = (int) ($legal['completed_on_time_count'] ?? 0);
        $late = (int) ($legal['completed_late_count'] ?? 0);
        $isNeutral = !empty($legal['completion_is_neutral']);
        $completionPct = (float) ($legal['completion_pct'] ?? 100.0);
        $completionPass = !empty($legal['completion_passing']);

        $overdue = (int) ($legal['overdue_count'] ?? 0);
        $openCount = (int) ($legal['open_count'] ?? 0);
        $inProgressCount = (int) ($legal['in_progress_count'] ?? 0);
        $completedMtdCount = (int) ($legal['completed_mtd_count'] ?? 0);
        $compliancePct = (float) ($legal['compliance_pct'] ?? 100.0);
        $compliancePass = !empty($legal['compliance_passing']);

        $overallPct = (float) ($legal['overall_score_pct'] ?? 100.0);
        $passing = (int) ($legal['passing_kpis_count'] ?? 0);
        $total = (int) ($legal['total_kpis_count'] ?? 2);

        $legalUrl = $this->safeUrl($viewer, 'legal_tasks', 'legal.tasks.index');

        return [
            'owner_key' => $ownerKey,
            'initials' => $this->initialsFor($displayName),
            'name' => $displayName,
            'display_name' => $displayName,
            'role_subtitle' => "Legal Team — {$total} Compliance KPIs",
            'period_label' => $ctx['period_range_label'],
            'overall_pct' => $overallPct,
            'passing_count' => $passing,
            'total_kpis' => $total,
            'overall_badge' => number_format($overallPct, 1) . "% Overall ({$passing}/{$total} Passing)",
            'orb_class' => self::healthOrbClass($overallPct),
            'tag_class' => $passing === $total ? 'tag-pass' : 'tag-champagne',
            'columns' => 2,
            'action_label' => $legalUrl ? 'Open Legal Tasks' : null,
            'action_url' => $legalUrl,
            'cards' => [
                [
                    'owner_key' => $ownerKey,
                    'icon' => 'tasks',
                    'orb_class' => $isNeutral ? 'orb-champagne' : ($completionPass ? 'orb-emerald' : 'orb-amber'),
                    'tag_label' => 'LEGAL TASKS',
                    'tag_class' => $completionPass ? 'tag-pass' : 'tag-champagne',
                    'tag_url' => $legalUrl,
                    'tag_title' => 'Open Legal Tasks',
                    'label' => 'MTD Legal Task Completion',
                    'subnote' => $isNeutral
                        ? 'No tasks due in ' . $ctx['month_label']
                        : number_format($completionPct, 1) . '% attainment • ' . $ctx['month_label'],
                    'hero_main' => (string) $periodCompleted,
                    'hero_unit' => "/ {$periodTotal}",
                    'delta_segments' => $isNeutral
                        ? [
                            ['text' => 'No tasks due', 'class' => 'hl-emerald'],
                            ['text' => ' • 0 completed on time · 0 completed late'],
                        ]
                        : [
                            ['text' => "{$onTime} completed on time", 'class' => 'hl-emerald'],
                            ['text' => ' · '],
                            ['text' => "{$late} completed late", 'class' => $late > 0 ? 'hl-ruby' : 'hl-emerald'],
                        ],
                    'bar_pct' => $isNeutral ? 100.0 : min(100.0, max(4.0, $completionPct)),
                    'bar_class' => $completionPass ? 'fill-emerald' : 'fill-champagne',
                    'scale_left' => '0%',
                    'scale_right' => $isNeutral ? 'No tasks due' : '100%',
                ],
                [
                    'owner_key' => $ownerKey,
                    'icon' => 'scale',
                    'orb_class' => $compliancePass ? 'orb-emerald' : ($compliancePct >= 50.0 ? 'orb-amber' : 'orb-ruby'),
                    'tag_label' => 'LEGAL TASKS',
                    'tag_class' => $compliancePass ? 'tag-pass' : 'tag-ruby',
                    'tag_url' => $legalUrl,
                    'tag_title' => 'Open Legal Tasks',
                    'label' => 'Overdue & Active Legal Compliance',
                    'hero_main' => (string) $overdue,
                    'hero_unit' => 'Overdue',
                    'delta_segments' => [
                        $compliancePass
                            ? ['text' => '100% — On Track', 'class' => 'hl-emerald']
                            : ['text' => number_format($compliancePct, 0) . '% Compliance', 'class' => $compliancePct >= 50.0 ? 'hl-champagne' : 'hl-ruby'],
                        ['text' => " • {$openCount} Open · {$inProgressCount} In Progress · {$completedMtdCount} Completed MTD"],
                    ],
                    'bar_pct' => $compliancePass ? 100.0 : max(6.0, $compliancePct),
                    'bar_class' => $compliancePass ? 'fill-emerald' : ($compliancePct >= 50.0 ? 'fill-champagne' : 'fill-ruby'),
                    'scale_left' => '0%',
                    'scale_right' => '0 Overdue Target',
                ],
            ],
        ];
    }

    private function resolveBranchManagerKey(User $user, ?Staff $staff): string
    {
        $branch = ($staff && in_array($staff->branch, ['old_airport', 'wakrah'], true))
            ? $staff->branch
            : (KpiStaffEvaluation::defaultBranchFor($user) ?? 'old_airport');

        return $branch === 'wakrah' ? 'rhea' : 'ahana';
    }

    /**
     * Permission-safe URL generator: never renders clickable drill-down links for
     * `salon_staff` or any user who lacks view access to the target CRM module.
     */
    private function safeUrl(?User $viewer, string $module, string $routeName, array $params = []): ?string
    {
        if (!$viewer) {
            return route($routeName, $params);
        }

        if ($viewer->isSalonStaff()) {
            return null;
        }

        if (!$viewer->isAdmin()) {
            $allowedModules = array_filter(array_map('trim', explode('|', $module)));
            $canAccess = false;
            foreach ($allowedModules as $mod) {
                if ($viewer->canView($mod)) {
                    $canAccess = true;
                    break;
                }
            }
            if (!$canAccess) {
                return null;
            }
        }

        return route($routeName, $params);
    }

    private function initialsFor(string $name): string
    {
        $parts = collect(preg_split('/\s+/', trim($name)))->filter();
        if ($parts->count() >= 2) {
            return mb_strtoupper(mb_substr($parts->first(), 0, 1) . mb_substr($parts->get(1), 0, 1));
        }

        $word = (string) $parts->first();

        return $word !== '' ? mb_strtoupper(mb_substr($word, 0, 2)) : 'LK';
    }
}
