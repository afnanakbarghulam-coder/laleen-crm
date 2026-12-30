<?php

namespace App\Services\Ea;

use App\Models\AdLeadEntry;
use App\Models\AiEaLog;
use App\Models\Appointment;
use App\Models\EaExecutiveMemory;
use App\Models\EaManagementMessage;
use App\Models\EaManagementThread;
use App\Models\KpiStaffEvaluation;
use App\Models\Lead;
use App\Models\MonthlyOffer;
use App\Models\SocialMediaDmSpotCheck;
use App\Models\Staff;
use App\Models\StaffComplaint;
use App\Models\StaffLeave;
use App\Models\TelegramConfig;
use App\Models\User;
use App\Services\GeminiEaService;
use App\Services\OpsAuditService;
use App\Support\AgentBookingQuotaCalculator;
use App\Support\SocialMediaKpiScoreService;
use App\Support\StaffKpiScorecardService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Autonomous KPI & Non-KPI Operational Ownership Follow-Up & Live CRM Verification Engine.
 *
 * Scheduled at daily Doha operational checkpoints (10:00, 14:00, 18:00 AST) plus Mon & Thu
 * 10:00 AM AST for Google Reviews check-ins.
 *
 * Live CRM Auto-Verified Checks:
 *  - Laden: Open complaints missing `what_happened` details; Active offers missing flyer/workflow readiness.
 *  - Ahana (Old Airport) & Rhea (Al Wakrah):
 *      * Open branch complaints missing `corrective_action` or `manager_feedback`
 *      * Missing weekly salon staff evaluations (Monday–Tuesday window)
 *      * Missing upcoming week's `Scheduled Shifts` for physical branch salon staff ONLY (never remote)
 *  - Areeba (Morning) & Zoya (Evening): Overdue/uncontacted CRM Leads, Organic Social Leads, or Meta Ads leads past SLA.
 *  - Minal (Social Media Agent): Missing twice-weekly DM & Comment SLA spot checks; lagging Qualified Inbound Queries.
 *
 * Scheduled Non-CRM Check-Ins:
 *  - Laden: Mon & Thu 10:00 AM AST Google Business Profile Reviews check-in (shared `google_reviews_checkin:{YYYY-MM-DD}` key)
 *    plus active Hiring & Recruitment check-in when recruitment is active in Executive Memory.
 *
 * Guardrails:
 *  - Honors admin `autonomous_followup_enabled` toggle in `telegram_config`.
 *  - Strict deduplication: never opens a duplicate open thread for the same `(staff_user_id, check_key)`.
 *  - Single polite past-SLA nudge: appends at most ONE nudge on an open thread if past SLA.
 *  - Auto-resolution: closes open autonomous threads automatically with a live verification note once the CRM check passes.
 */
class EaAutonomousFollowUpService
{
    public const KEY_LADEN_COMPLAINT_WHAT_HAPPENED = 'auto:laden_complaint_what_happened';
    public const KEY_LADEN_OFFER_READINESS = 'auto:laden_offer_readiness';
    public const KEY_LADEN_DAILY_BOOKINGS = 'auto:laden_daily_bookings';
    public const KEY_SALES_TEAM_LEADS_SLA = 'auto:sales_team_chat_leads_sla';
    public const KEY_BRANCH_COMPLAINT_ACTION_PREFIX = 'auto:branch_complaint_manager_action:';
    public const KEY_BRANCH_WEEKLY_EVALS_PREFIX = 'auto:branch_weekly_evaluations:';
    public const KEY_BRANCH_UPCOMING_SHIFTS_PREFIX = 'auto:branch_upcoming_shifts:';
    /** @deprecated Legacy per-agent check key retained for backward verification only; new threads route strictly to Laden via KEY_SALES_TEAM_LEADS_SLA. */
    public const KEY_CHAT_AGENT_LEADS_PREFIX = 'auto:chat_agent_leads_sla:';
    public const KEY_MINAL_DM_SPOT_CHECKS = 'auto:minal_dm_spot_checks';
    public const KEY_MINAL_INBOUND_QUERIES = 'auto:minal_inbound_queries';
    public const KEY_LADEN_RECRUITMENT_PREFIX = 'auto:laden_recruitment_checkin:';

    public const UNCONTACTED_SLA_HOURS = 2;

    /**
     * Rolling active pipeline window (in days) for autonomous overdue/unassigned lead checks.
     * Prevents dredging up months-old historical CRM or Meta Ads records during live shift alerts.
     */
    public const ACTIVE_LEAD_WINDOW_DAYS = 7;

    /**
     * Backlog volume threshold above which EA shifts from "clear to 0" to realistic triage
     * (triage today's newest incoming leads first + commit to a realistic shift batch target).
     */
    public const LARGE_BACKLOG_TRIAGE_THRESHOLD = 50;

    public function __construct(
        private readonly EaRosterAndKpiTelemetryService $rosterService,
        private readonly EaChainOfCommandResolver $chainOfCommand,
        private readonly EaManagementChatService $chatService,
        private readonly EaManagementThreadCreator $threadCreator,
        private readonly SocialMediaKpiScoreService $socialKpiService,
        private readonly GeminiEaService $geminiEa
    ) {
    }

    /**
     * Run a full autonomous verification, outreach, nudge, and auto-resolution sweep.
     *
     * @return array<string, mixed>
     */
    public function run(
        ?Carbon $nowQatar = null,
        bool $force = false,
        ?string $checkpoint = null,
        bool $includeScheduled = false
    ): array {
        $now = ($nowQatar ? $nowQatar->copy()->timezone(OpsAuditService::TIMEZONE) : now(OpsAuditService::TIMEZONE));
        $resolvedCheckpoint = $checkpoint ?: $this->inferCheckpoint($now);

        if (! $force && ! TelegramConfig::isAutonomousFollowupEnabled()) {
            return [
                'skipped_disabled' => true,
                'ran_at_ast' => $now->format('Y-m-d H:i') . ' AST',
                'checkpoint' => $resolvedCheckpoint,
                'checks_evaluated' => 0,
                'opened' => 0,
                'nudged' => 0,
                'skipped_duplicate' => 0,
                'auto_resolved' => 0,
                'opened_thread_ids' => [],
                'nudged_thread_ids' => [],
                'resolved_thread_ids' => [],
                'details' => [],
            ];
        }

        if (! Schema::hasTable('ea_management_threads') || ! Schema::hasTable('ea_management_messages') || ! Schema::hasTable('users')) {
            return [
                'skipped_disabled' => false,
                'ran_at_ast' => $now->format('Y-m-d H:i') . ' AST',
                'checkpoint' => $resolvedCheckpoint,
                'checks_evaluated' => 0,
                'opened' => 0,
                'nudged' => 0,
                'skipped_duplicate' => 0,
                'auto_resolved' => 0,
                'opened_thread_ids' => [],
                'nudged_thread_ids' => [],
                'resolved_thread_ids' => [],
                'details' => [],
            ];
        }

        $roster = $this->rosterService->activeRoster($now);
        $crmUsers = $roster['crm_users'] ?? [];
        $usersById = User::query()
            ->whereIn('id', array_column($crmUsers, 'user_id'))
            ->where('is_active', true)
            ->get()
            ->keyBy('id');

        $summary = [
            'skipped_disabled' => false,
            'ran_at_ast' => $now->format('Y-m-d H:i') . ' AST',
            'checkpoint' => $resolvedCheckpoint,
            'checks_evaluated' => 0,
            'opened' => 0,
            'nudged' => 0,
            'skipped_duplicate' => 0,
            'auto_resolved' => 0,
            'opened_thread_ids' => [],
            'nudged_thread_ids' => [],
            'resolved_thread_ids' => [],
            'details' => [],
        ];

        // ---------------------------------------------------------------------
        // 1. LADEN KHAN (Sales & CS Coordinator — Direct Report):
        //    a) Complaints missing `What Happened`
        //    b) Active Offer Readiness (Graphic Post / Offer Workflow)
        //    c) STRICT CHAIN OF COMMAND — Chat Team Lead Queue (Areeba & Zoya
        //       overdue/uncontacted CRM, Social, and Meta Ads leads routed to Laden;
        //       NEVER message Areeba or Zoya directly!)
        //    d) Scheduled Mon/Thu Google Reviews & active Recruitment check-ins
        // ---------------------------------------------------------------------
        $ladenUser = $this->chainOfCommand->resolveSalesCoordinator($now);
        if ($ladenUser) {
            $this->applyLiveCheckResult(
                $summary,
                $ladenUser,
                $this->evaluateLadenComplaintsMissingWhatHappened($ladenUser, $now),
                $now
            );

            $this->applyLiveCheckResult(
                $summary,
                $ladenUser,
                $this->evaluateLadenOfferReadiness($ladenUser, $now),
                $now
            );

            $this->applyLiveCheckResult(
                $summary,
                $ladenUser,
                $this->evaluateChatTeamLeadsSlaForLaden($ladenUser, $now),
                $now
            );

            // Check Chat Team Daily Bookings Target (26/day) on active salon days at evening checkpoint ONLY
            // (skips automatically if target >= 26 is already met, or on closed/empty-calendar days)
            $hasActiveDayAppointments = Schema::hasTable('appointments')
                && (Appointment::query()->whereDate('booking_date', $now->toDateString())->exists()
                    || Appointment::query()->where('created_at', '>=', $now->copy()->startOfDay())->exists());
            if ($hasActiveDayAppointments && ($resolvedCheckpoint === 'evening' || $now->hour >= 18)) {
                $this->applyLiveCheckResult(
                    $summary,
                    $ladenUser,
                    $this->evaluateLadenDailyBookings($ladenUser, $now),
                    $now
                );
            }

            $this->runScheduledLadenCheckIns($summary, $ladenUser, $crmUsers, $now, $resolvedCheckpoint, $includeScheduled);
        }

        // ---------------------------------------------------------------------
        // 2. AHANA (Old Airport) & RHEA (Al Wakrah — Direct Reports):
        //    Strict Chain of Command: ALL branch floor staff concerns route to
        //    Ahana / Rhea (NEVER open threads directly to salon floor staff).
        //    a) Open branch complaints missing `Corrective Action` or `Manager's Feedback`
        //    b) Missing weekly salon staff evaluations
        //    c) Missing upcoming week's Scheduled Shifts (branch salon staff ONLY)
        // ---------------------------------------------------------------------
        foreach (['old_airport' => 'Old Airport', 'wakrah' => 'Al Wakrah'] as $branchKey => $branchLabel) {
            $managerUser = $this->chainOfCommand->resolveBranchManager($branchKey, $now);
            if (! $managerUser) {
                continue;
            }

            $this->applyLiveCheckResult(
                $summary,
                $managerUser,
                $this->evaluateBranchComplaintsMissingManagerFields($managerUser, $branchKey, $branchLabel, $now),
                $now
            );

            $this->applyLiveCheckResult(
                $summary,
                $managerUser,
                $this->evaluateBranchWeeklyEvaluations($managerUser, $branchKey, $branchLabel, $now),
                $now
            );

            $this->applyLiveCheckResult(
                $summary,
                $managerUser,
                $this->evaluateBranchUpcomingShifts($managerUser, $branchKey, $branchLabel, $now),
                $now
            );
        }

        // ---------------------------------------------------------------------
        // 3. MINAL ABID HUSSAIN (Social Media Agent — Direct Report):
        //    a) Missing twice-weekly DM & Comment SLA checks
        //    b) Lagging Qualified Inbound Queries
        // ---------------------------------------------------------------------
        $socialAgents = $this->resolveSocialMediaAgentUsers($crmUsers, $usersById);
        foreach ($socialAgents as $minalUser) {
            $this->applyLiveCheckResult(
                $summary,
                $minalUser,
                $this->evaluateMinalDmSpotChecks($minalUser, $now),
                $now
            );

            $this->applyLiveCheckResult(
                $summary,
                $minalUser,
                $this->evaluateMinalInboundQueries($minalUser, $now),
                $now
            );
        }

        $this->geminiEa->recordLog(
            direction: AiEaLog::DIRECTION_OUT,
            channel: AiEaLog::CHANNEL_CRON,
            modelUsed: 'command:ea:autonomous-followup',
            promptSummary: "Autonomous Follow-Up Sweep ({$resolvedCheckpoint}, {$summary['checks_evaluated']} checks)",
            responseSummary: sprintf(
                'Opened: %d | Nudged: %d | Auto-Resolved: %d | Skipped Duplicate: %d',
                $summary['opened'],
                $summary['nudged'],
                $summary['auto_resolved'],
                $summary['skipped_duplicate']
            )
        );

        return $summary;
    }

    /**
     * Live-verify any autonomous check key when a staff member replies inside an autonomous thread
     * (wired into `EaManagementChatService::verifyThreadCompletion()`).
     *
     * @return array{checked: bool, verified: bool, status_label: string, remaining_count: int, detail: string, checked_at: string}|null
     */
    public function verifyCheckByKey(string $checkKey, User $staffUser, ?Carbon $nowQatar = null): ?array
    {
        $key = trim($checkKey);
        if (! str_starts_with($key, 'auto:')) {
            return null;
        }

        $now = ($nowQatar ? $nowQatar->copy()->timezone(OpsAuditService::TIMEZONE) : now(OpsAuditService::TIMEZONE));
        $checkedAt = $now->format('H:i') . ' AST';

        $eval = null;
        if ($key === self::KEY_LADEN_COMPLAINT_WHAT_HAPPENED) {
            $eval = $this->evaluateLadenComplaintsMissingWhatHappened($staffUser, $now);
        } elseif ($key === self::KEY_LADEN_OFFER_READINESS) {
            $eval = $this->evaluateLadenOfferReadiness($staffUser, $now);
        } elseif ($key === self::KEY_LADEN_DAILY_BOOKINGS) {
            $eval = $this->evaluateLadenDailyBookings($staffUser, $now);
        } elseif (str_starts_with($key, self::KEY_BRANCH_COMPLAINT_ACTION_PREFIX)) {
            $bKey = substr($key, strlen(self::KEY_BRANCH_COMPLAINT_ACTION_PREFIX));
            $bLabel = $bKey === 'wakrah' ? 'Al Wakrah' : 'Old Airport';
            $eval = $this->evaluateBranchComplaintsMissingManagerFields($staffUser, $bKey, $bLabel, $now);
        } elseif (str_starts_with($key, self::KEY_BRANCH_WEEKLY_EVALS_PREFIX)) {
            $bKey = substr($key, strlen(self::KEY_BRANCH_WEEKLY_EVALS_PREFIX));
            $bLabel = $bKey === 'wakrah' ? 'Al Wakrah' : 'Old Airport';
            $eval = $this->evaluateBranchWeeklyEvaluations($staffUser, $bKey, $bLabel, $now);
        } elseif (str_starts_with($key, self::KEY_BRANCH_UPCOMING_SHIFTS_PREFIX)) {
            $bKey = substr($key, strlen(self::KEY_BRANCH_UPCOMING_SHIFTS_PREFIX));
            $bLabel = $bKey === 'wakrah' ? 'Al Wakrah' : 'Old Airport';
            $eval = $this->evaluateBranchUpcomingShifts($staffUser, $bKey, $bLabel, $now);
        } elseif ($key === self::KEY_SALES_TEAM_LEADS_SLA) {
            $eval = $this->evaluateChatTeamLeadsSlaForLaden($staffUser, $now);
        } elseif (str_starts_with($key, self::KEY_CHAT_AGENT_LEADS_PREFIX)) {
            $eval = $this->evaluateChatAgentLeadsSla($staffUser, $now);
        } elseif ($key === self::KEY_MINAL_DM_SPOT_CHECKS) {
            $eval = $this->evaluateMinalDmSpotChecks($staffUser, $now);
        } elseif ($key === self::KEY_MINAL_INBOUND_QUERIES) {
            $eval = $this->evaluateMinalInboundQueries($staffUser, $now);
        }

        if (! is_array($eval)) {
            return null;
        }

        $unmet = (bool) ($eval['unmet'] ?? false);

        return [
            'checked' => true,
            'verified' => ! $unmet,
            'status_label' => $unmet ? 'Gap Still Open' : ($key === self::KEY_LADEN_DAILY_BOOKINGS ? 'Target Met' : 'Verified'),
            'remaining_count' => $unmet ? max(1, (int) ($eval['remaining_count'] ?? 1)) : 0,
            'detail' => $unmet
                ? (string) ($eval['remaining_summary'] ?? 'I just checked the CRM and this requirement is still open.')
                : (string) ($eval['resolved_note'] ?? 'I just checked the CRM — this requirement is satisfied.'),
            'checked_at' => $checkedAt,
        ];
    }

    /**
     * Build a 1:1 live CRM preview for a Simulator KPI or Non-KPI scenario using the EXACT
     * same live database evaluators as `ea:autonomous-followup`, rendered through Gemini's
     * natural COO copywriter (with clean human fallback).
     *
     * @return array{
     *   check_key: string,
     *   unmet: bool,
     *   remaining_count: int,
     *   opening_body: string,
     *   detail: string,
     *   model_used: string,
     *   ai_generated: bool
     * }|null
     */
    public function buildScenarioPreviewForStaff(
        string $scenarioKey,
        User $staffUser,
        Carbon $dueAt,
        ?Carbon $nowQatar = null
    ): ?array {
        $now = ($nowQatar ? $nowQatar->copy()->timezone(OpsAuditService::TIMEZONE) : now(OpsAuditService::TIMEZONE));
        $firstName = $this->firstName($staffUser);

        $managedBranch = $staffUser->managedSalonBranch();
        $branchKey = $managedBranch === 'wakrah'
            ? 'wakrah'
            : (str_contains(strtolower((string) $staffUser->name), 'rhea') ? 'wakrah' : 'old_airport');
        $branchLabel = $branchKey === 'wakrah' ? 'Al Wakrah' : 'Old Airport';

        $eval = match ($scenarioKey) {
            'lead_backlog' => in_array('sales_coordinator', $staffUser->allRoles(), true)
                ? $this->evaluateChatTeamLeadsSlaForLaden($staffUser, $now)
                : null,
            'laden_daily_bookings' => $this->evaluateLadenDailyBookings($staffUser, $now),
            'laden_complaint_what_happened' => $this->evaluateLadenComplaintsMissingWhatHappened($staffUser, $now),
            'laden_offer_readiness' => $this->evaluateLadenOfferReadiness($staffUser, $now),
            'branch_complaint_resolution' => $this->evaluateBranchComplaintsMissingManagerFields($staffUser, $branchKey, $branchLabel, $now),
            'branch_weekly_evaluations' => $this->evaluateBranchWeeklyEvaluations($staffUser, $branchKey, $branchLabel, $now),
            'branch_weekly_shifts' => $this->evaluateBranchUpcomingShifts($staffUser, $branchKey, $branchLabel, $now),
            'minal_dm_spot_checks' => $this->evaluateMinalDmSpotChecks($staffUser, $now),
            'minal_inbound_queries' => $this->evaluateMinalInboundQueries($staffUser, $now),
            default => null,
        };

        if (! is_array($eval)) {
            return null;
        }

        $unmet = (bool) ($eval['unmet'] ?? false);
        $checkKey = (string) ($eval['check_key'] ?? '');

        if ($unmet) {
            $gen = $this->chatService->composeNaturalOpeningMessage(
                staffUser: $staffUser,
                contextLabel: (string) ($eval['opening_context'] ?? $scenarioKey),
                facts: (array) ($eval['opening_facts'] ?? []),
                humanFallback: (string) ($eval['opening_body'] ?? ''),
                dueAt: $dueAt,
                targetMet: false
            );

            return [
                'check_key' => $checkKey,
                'unmet' => true,
                'remaining_count' => max(1, (int) ($eval['remaining_count'] ?? 1)),
                'opening_body' => $gen['text'],
                'detail' => (string) ($eval['remaining_summary'] ?? ''),
                'model_used' => $gen['model_used'],
                'ai_generated' => $gen['ai_generated'],
            ];
        }

        // Target already met or queue already clear -> warm executive win acknowledgment (NO pressure, NO hard deadline!)
        $cleanFallback = (string) ($eval['target_met_fallback'] ?? match ($scenarioKey) {
            'lead_backlog' => "Clean work on the lead queue today, {$firstName} — your chat team has zero overdue or unassigned leads from the last 7 days. Keep response times sharp through the rest of the shift and let me know if volume spikes.",
            'laden_complaint_what_happened' => "Nice job keeping complaints clean, {$firstName} — every open ticket already has its What Happened summary filled in. Keep staying on top of new cases as they come in.",
            'laden_offer_readiness' => "All active offers are launch-ready right now, {$firstName} — both the Graphic Posts and CRM Offer Workflows are in place. Let me know when the next promo starts moving into prep.",
            'branch_complaint_resolution' => "Great follow-through at {$branchLabel}, {$firstName} — zero open complaints are missing Corrective Action or Manager's Feedback right now. Keep the desk tight and flag me if anything escalates on the floor.",
            'branch_weekly_evaluations' => "Strong compliance this week at {$branchLabel}, {$firstName} — all eligible stylist evaluations are logged in the CRM. Keep coaching the floor and reach out if any stylist needs extra support.",
            'branch_weekly_shifts' => "Next week's {$branchLabel} shift schedule is all set, {$firstName} — every branch salon staff member is scheduled cleanly. Let me know if any last-minute swap or leave request comes up.",
            'minal_dm_spot_checks' => "Great consistency this week, {$firstName} — your twice-weekly DM and Comment SLA spot checks are right on track. Keep reply speeds sharp and flag me if any channel slows down.",
            'minal_inbound_queries' => "You're right on pace with Qualified Inbound Queries this month, {$firstName}. Keep leaning into the angles driving strong WhatsApp handoffs and let me know if you need anything from the team.",
            default => "Everything looks on track in the CRM right now, {$firstName}. Keep up the momentum and let me know if anything slows you down.",
        });

        $metFacts = (array) ($eval['opening_facts'] ?? [
            'scenario' => $scenarioKey,
            'status' => 'Target met or zero gaps open',
            'detail' => (string) ($eval['resolved_note'] ?? ''),
        ]);

        $gen = $this->chatService->composeNaturalOpeningMessage(
            staffUser: $staffUser,
            contextLabel: "{$scenarioKey}_met",
            facts: $metFacts,
            humanFallback: $cleanFallback,
            dueAt: null,
            targetMet: true
        );

        return [
            'check_key' => $checkKey,
            'unmet' => false,
            'remaining_count' => 0,
            'opening_body' => $gen['text'],
            'detail' => (string) ($eval['resolved_note'] ?? 'I just checked the CRM — target met with zero gaps open.'),
            'model_used' => $gen['model_used'],
            'ai_generated' => $gen['ai_generated'],
        ];
    }

    // =========================================================================
    // LIVE CRM CHECK EVALUATORS
    // =========================================================================

    /**
     * Laden (`sales_coordinator`): Chat team daily bookings target (26/day across Areeba & Zoya).
     * When bookings >= target (e.g. 27/26), returns `unmet: false` so autonomous mode skips alerts
     * and Simulator mode celebrates the win naturally without a corrective push deadline.
     *
     * @return array<string, mixed>
     */
    protected function evaluateLadenDailyBookings(User $laden, Carbon $now): array
    {
        $checkKey = self::KEY_LADEN_DAILY_BOOKINGS;
        $todayStr = $now->toDateString();
        $target = StaffKpiScorecardService::LADEN_DAILY_BOOKING_QUOTA;
        $firstName = $this->firstName($laden);

        $chatAgents = $this->chainOfCommand->activeChatAgents($now);
        $teamNames = $this->formatTeamNamesNaturally($chatAgents);

        $todayBookings = 0;
        if (Schema::hasTable('appointments')) {
            $agentIds = AgentBookingQuotaCalculator::allChatAgentUserIds();
            if ($agentIds->isEmpty()) {
                $agentIds = $chatAgents->pluck('id');
            }
            if ($agentIds->isNotEmpty()) {
                $todayBookings = AgentBookingQuotaCalculator::fetchForRange($agentIds, $todayStr, $todayStr)->count();
            }
        }

        if ($todayBookings >= $target) {
            return [
                'check_key' => $checkKey,
                'unmet' => false,
                'remaining_count' => 0,
                'resolved_note' => "Verified live in CRM: {$teamNames} already hit {$todayBookings}/{$target} bookings today.",
                'target_met_fallback' => "Great work today, {$firstName} — {$teamNames} already hit {$todayBookings}/{$target} bookings. Keep the momentum going through the evening shift and let me know if anything slows them down.",
                'opening_facts' => [
                    'metric' => 'Chat Team Daily Bookings Target',
                    'chat_team' => $teamNames,
                    'bookings_today' => $todayBookings,
                    'daily_target' => $target,
                    'exceeded_by' => $todayBookings - $target,
                ],
            ];
        }

        $remaining = max(1, $target - $todayBookings);
        $remainingPhrase = EaManagementChatService::pluralize($remaining, 'more booking');
        $dueAt = $this->chatService->computeRealisticFutureDueAt($now, 2, true);
        $dueLabel = $dueAt->format('D, j M · g:i A') . ' AST';

        return [
            'check_key' => $checkKey,
            'unmet' => true,
            'remaining_count' => $remaining,
            'category' => EaManagementThread::CATEGORY_KPI_REVIEW,
            'priority' => EaManagementThread::PRIORITY_HIGH,
            'title' => "Chat Team Daily Bookings Pace ({$todayBookings}/{$target} Today)",
            'due_at' => $dueAt,
            'opening_context' => 'laden_daily_bookings',
            'opening_facts' => [
                'metric' => 'Chat Team Daily Bookings Target',
                'chat_team' => $teamNames,
                'bookings_today' => $todayBookings,
                'daily_target' => $target,
                'remaining_to_target' => $remaining,
            ],
            'opening_body' => "Hi {$firstName} — checking in on today's booking pace for {$teamNames}: we're at {$todayBookings}/{$target} so far, leaving {$remainingPhrase} to hit target. Share your conversion focus for the next shift block by {$dueLabel}.",
            'nudge_body' => "Hi {$firstName} — quick follow-up on today's bookings: {$teamNames} are at {$todayBookings}/{$target} with {$remainingPhrase} left. Let me know what's holding up conversions or how you're closing the gap.",
            'remaining_summary' => "I just checked the CRM and {$teamNames} are at {$todayBookings}/{$target} bookings today ({$remainingPhrase} remaining).",
        ];
    }

    /**
     * Laden: Open customer complaints missing `what_happened` details.
     *
     * @return array<string, mixed>
     */
    protected function evaluateLadenComplaintsMissingWhatHappened(User $laden, Carbon $now): array
    {
        if (! Schema::hasTable('staff_complaints')) {
            return $this->satisfiedResult(self::KEY_LADEN_COMPLAINT_WHAT_HAPPENED, 'Complaints table unavailable.');
        }

        $missing = StaffComplaint::query()
            ->whereNull('is_staff_mistake')
            ->whereDoesntHave('notices')
            ->whereRaw("TRIM(COALESCE(what_happened, '')) = ''")
            ->orderBy('complaint_date')
            ->orderBy('id')
            ->get(['id', 'reference_number', 'branch', 'customer_name', 'complaint_date']);

        if ($missing->isEmpty()) {
            return $this->satisfiedResult(
                self::KEY_LADEN_COMPLAINT_WHAT_HAPPENED,
                'Verified live in CRM: all open customer complaints now have the "What Happened" section completed. Marking this thread Resolved automatically.'
            );
        }

        $count = $missing->count();
        $firstName = $this->firstName($laden);
        $refs = $missing->take(5)->map(function (StaffComplaint $c): string {
            $bLabel = StaffComplaint::BRANCHES[$c->branch] ?? ucfirst((string) $c->branch);

            return "{$c->reference_number} ({$bLabel})";
        })->implode(', ');
        if ($count > 5) {
            $refs .= ' +' . ($count - 5) . ' more';
        }

        $dueAt = $this->chatService->computeRealisticFutureDueAt($now, 2, true);
        $dueLabel = $dueAt->format('D, j M · g:i A') . ' AST';
        $complaintPhrase = EaManagementChatService::pluralize($count, 'open customer complaint');

        return [
            'check_key' => self::KEY_LADEN_COMPLAINT_WHAT_HAPPENED,
            'unmet' => true,
            'remaining_count' => $count,
            'category' => EaManagementThread::CATEGORY_SLA_BREACH,
            'priority' => EaManagementThread::PRIORITY_HIGH,
            'title' => "Complaints Missing \"What Happened\" ({$count} Open)",
            'due_at' => $dueAt,
            'opening_context' => 'laden_complaint_what_happened',
            'opening_facts' => [
                'duty' => 'Complaint What Happened Summary',
                'missing_count' => $count,
                'complaint_references' => $refs,
                'action_needed' => 'Complete the What Happened incident details in Staff Management -> Complaints so branch managers can add their corrective action',
            ],
            'opening_body' => "Hi {$firstName} — I just checked Complaints and {$complaintPhrase} are still missing the \"What Happened\" summary: {$refs}. Please add the incident details by {$dueLabel} so the branch managers can execute their corrective action.",
            'nudge_body' => "Hi {$firstName} — quick follow-up past deadline: {$complaintPhrase} still have a blank \"What Happened\" section ({$refs}). Please update these in the CRM now and let me know here once done.",
            'remaining_summary' => "I just checked the CRM and {$complaintPhrase} are still missing \"What Happened\": {$refs}.",
        ];
    }

    /**
     * Ahana (Old Airport) & Rhea (Al Wakrah): Open branch complaints missing
     * `corrective_action` or `manager_feedback`.
     *
     * @return array<string, mixed>
     */
    protected function evaluateBranchComplaintsMissingManagerFields(
        User $manager,
        string $branchKey,
        string $branchLabel,
        Carbon $now
    ): array {
        $checkKey = self::KEY_BRANCH_COMPLAINT_ACTION_PREFIX . $branchKey;

        if (! Schema::hasTable('staff_complaints')) {
            return $this->satisfiedResult($checkKey, 'Complaints table unavailable.');
        }

        $missing = StaffComplaint::query()
            ->with('staffMembers:id,name')
            ->where('branch', $branchKey)
            ->whereNull('is_staff_mistake')
            ->whereDoesntHave('notices')
            ->where(function ($q) {
                $q->whereRaw("TRIM(COALESCE(corrective_action, '')) = ''")
                    ->orWhereRaw("TRIM(COALESCE(manager_feedback, '')) = ''");
            })
            ->orderBy('complaint_date')
            ->orderBy('id')
            ->get(['id', 'reference_number', 'corrective_action', 'manager_feedback', 'complaint_date']);

        if ($missing->isEmpty()) {
            return $this->satisfiedResult(
                $checkKey,
                "Verified live in CRM: all open {$branchLabel} complaints now have both \"Corrective Action to Be Taken\" and \"Manager's Feedback\" completed. Marking this thread Resolved automatically."
            );
        }

        $count = $missing->count();
        $firstName = $this->firstName($manager);
        $items = $missing->take(5)->map(function (StaffComplaint $c): string {
            $gaps = [];
            if (trim((string) $c->corrective_action) === '') {
                $gaps[] = 'Corrective Action';
            }
            if (trim((string) $c->manager_feedback) === '') {
                $gaps[] = "Manager's Feedback";
            }
            $involved = $c->staffMembers->pluck('name')->filter()->implode(', ');
            $staffTag = $involved !== '' ? " [Staff: {$involved}]" : '';

            return "{$c->reference_number}{$staffTag} (missing " . implode(' & ', $gaps) . ')';
        })->implode('; ');
        if ($count > 5) {
            $items .= '; +' . ($count - 5) . ' more';
        }

        $dueAt = $this->chatService->computeRealisticFutureDueAt($now, 2, true);
        $dueLabel = $dueAt->format('D, j M · g:i A') . ' AST';
        $complaintPhrase = EaManagementChatService::pluralize($count, "open {$branchLabel} complaint");

        return [
            'check_key' => $checkKey,
            'unmet' => true,
            'remaining_count' => $count,
            'category' => EaManagementThread::CATEGORY_SLA_BREACH,
            'priority' => EaManagementThread::PRIORITY_HIGH,
            'title' => "{$branchLabel} Complaints Missing Manager Action ({$count} Open)",
            'due_at' => $dueAt,
            'opening_context' => 'branch_complaint_resolution',
            'opening_facts' => [
                'branch' => $branchLabel,
                'duty' => 'Branch Complaint Resolution (48h SLA)',
                'missing_count' => $count,
                'complaint_details' => $items,
                'fields_required' => 'Corrective Action to Be Taken and Manager\'s Feedback',
            ],
            'opening_body' => "Hi {$firstName} — I just checked {$branchLabel} complaints and {$complaintPhrase} still need your manager action: {$items}. Please complete Corrective Action and Manager's Feedback in Complaints by {$dueLabel} to stay inside the 48-hour SLA.",
            'nudge_body' => "Hi {$firstName} — quick follow-up past deadline: {$complaintPhrase} are still missing Corrective Action or Manager's Feedback ({$items}). Please update them in the CRM now and confirm here.",
            'remaining_summary' => "I just checked the CRM and {$complaintPhrase} are still missing manager fields: {$items}.",
        ];
    }

    /**
     * Ahana (Old Airport) & Rhea (Al Wakrah): Missing weekly salon staff evaluations.
     *
     * @return array<string, mixed>
     */
    protected function evaluateBranchWeeklyEvaluations(
        User $manager,
        string $branchKey,
        string $branchLabel,
        Carbon $now
    ): array {
        $checkKey = self::KEY_BRANCH_WEEKLY_EVALS_PREFIX . $branchKey;

        if (! Schema::hasTable('staff') || ! Schema::hasTable('kpi_staff_evaluations')) {
            return $this->satisfiedResult($checkKey, 'Staff evaluations tables unavailable.');
        }

        $weekMonday = $now->copy()->startOfWeek(Carbon::MONDAY);
        $weekSunday = $weekMonday->copy()->endOfWeek(Carbon::SUNDAY);

        $eligibleStaff = Staff::salonEvaluatable($branchKey, $weekMonday->toDateString())
            ->orderBy('name')
            ->get(['id', 'name']);

        if ($eligibleStaff->isEmpty()) {
            return $this->satisfiedResult(
                $checkKey,
                "Verified live in CRM: no pending weekly staff evaluations required for {$branchLabel}."
            );
        }

        $evaluatedStaffIds = KpiStaffEvaluation::query()
            ->where('branch', $branchKey)
            ->whereDate('evaluation_date', '>=', $weekMonday->toDateString())
            ->whereDate('evaluation_date', '<=', $weekSunday->toDateString())
            ->pluck('staff_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->all();

        $missingStaff = $eligibleStaff->filter(
            fn (Staff $s) => ! in_array((int) $s->id, $evaluatedStaffIds, true)
        )->values();

        if ($missingStaff->isEmpty()) {
            return $this->satisfiedResult(
                $checkKey,
                "Verified live in CRM: all {$eligibleStaff->count()}/{$eligibleStaff->count()} {$branchLabel} weekly staff evaluations for the week of {$weekMonday->format('j M')} are now submitted. Marking this thread Resolved automatically."
            );
        }

        $missingCount = $missingStaff->count();
        $completedCount = $eligibleStaff->count() - $missingCount;
        $firstName = $this->firstName($manager);
        $missingNames = $missingStaff->take(5)->pluck('name')->implode(', ');
        if ($missingCount > 5) {
            $missingNames .= ' +' . ($missingCount - 5) . ' more';
        }

        $isPastTuesdayCutoff = $now->dayOfWeekIso >= 3; // Wed (3) through Sun (7)
        if ($isPastTuesdayCutoff) {
            $dueAt = $this->chatService->computeRealisticFutureDueAt($now, 2, true);
            $priority = EaManagementThread::PRIORITY_HIGH;
            $timingNote = 'now overdue past the Tuesday 11:59 PM AST cutoff';
        } else {
            // Monday or Tuesday: deadline before Wednesday 00:00 (set to Tuesday 21:00 AST operating hours)
            $tuesdayCutoff = $weekMonday->copy()->addDay()->setTime(21, 0, 0);
            $dueAt = $tuesdayCutoff->gt($now)
                ? $tuesdayCutoff
                : $this->chatService->computeRealisticFutureDueAt($now, 2, true);
            $priority = $now->isTuesday() ? EaManagementThread::PRIORITY_HIGH : EaManagementThread::PRIORITY_NORMAL;
            $timingNote = 'due before Wednesday 00:00 AST';
        }

        $dueLabel = $dueAt->format('D, j M · g:i A') . ' AST';
        $evalPhrase = EaManagementChatService::pluralize($missingCount, "{$branchLabel} weekly staff evaluation");

        return [
            'check_key' => $checkKey,
            'unmet' => true,
            'remaining_count' => $missingCount,
            'category' => EaManagementThread::CATEGORY_KPI_REVIEW,
            'priority' => $priority,
            'title' => "{$branchLabel} Weekly Staff Evaluations Missing ({$completedCount}/{$eligibleStaff->count()} Done)",
            'due_at' => $dueAt,
            'opening_context' => 'branch_weekly_evaluations',
            'opening_facts' => [
                'branch' => $branchLabel,
                'kpi' => 'Weekly Staff Evaluations',
                'week_of' => $weekMonday->format('j M'),
                'completed_count' => $completedCount,
                'total_eligible' => $eligibleStaff->count(),
                'missing_count' => $missingCount,
                'missing_staff' => $missingNames,
                'timing_note' => $timingNote,
            ],
            'opening_body' => "Hi {$firstName} — I just checked {$branchLabel} staff evaluations for the week of {$weekMonday->format('j M')}: {$completedCount} of {$eligibleStaff->count()} are submitted ({$timingNote}), still waiting on {$missingNames}. Please finish the remaining evaluations in KPIs -> Staff Evaluations by {$dueLabel}.",
            'nudge_body' => "Hi {$firstName} — follow-up past deadline: {$evalPhrase} are still unsubmitted ({$missingNames}). Please submit them in the CRM today so your branch compliance stays on target.",
            'remaining_summary' => "I just checked the CRM and {$evalPhrase} are still missing: {$missingNames}.",
        ];
    }

    /**
     * Ahana (Old Airport) & Rhea (Al Wakrah): Missing upcoming week's `Scheduled Shifts`
     * strictly for physical branch salon staff ONLY (never remote team members).
     *
     * @return array<string, mixed>
     */
    protected function evaluateBranchUpcomingShifts(
        User $manager,
        string $branchKey,
        string $branchLabel,
        Carbon $now
    ): array {
        $checkKey = self::KEY_BRANCH_UPCOMING_SHIFTS_PREFIX . $branchKey;

        if (! Schema::hasTable('staff') || ! Schema::hasTable('shift_patterns')) {
            return $this->satisfiedResult($checkKey, 'Staff shift tables unavailable.');
        }

        $nextWeekStart = $now->copy()->startOfWeek(Carbon::MONDAY)->addWeek()->startOfDay();
        $nextWeekEnd = $nextWeekStart->copy()->endOfWeek(Carbon::SUNDAY)->startOfDay();
        $nextStartStr = $nextWeekStart->toDateString();
        $nextEndStr = $nextWeekEnd->toDateString();

        // Strictly physical branch salon staff ONLY (`branchSalonStaff()` excludes all remote staff & remote CRM roles)
        $branchStaff = Staff::query()
            ->branchSalonStaff()
            ->whereIn('branch', [$branchKey, 'both'])
            ->where(function ($q) use ($nextEndStr) {
                $q->whereNull('start_date')->orWhereDate('start_date', '<=', $nextEndStr);
            })
            ->where(function ($q) use ($nextStartStr) {
                $q->whereNull('end_date')->orWhereDate('end_date', '>=', $nextStartStr);
            })
            ->with(['user:id,role,additional_roles', 'shiftPatterns.blocks', 'timeOffs'])
            ->orderBy('name')
            ->get()
            ->filter(fn (Staff $s) => $s->isBranchSalonStaff())
            ->values();

        if ($branchStaff->isEmpty()) {
            return $this->satisfiedResult(
                $checkKey,
                "Verified live in CRM: no active physical {$branchLabel} salon staff require upcoming shift scheduling."
            );
        }

        $approvedLeavesByStaff = Schema::hasTable('staff_leaves')
            ? StaffLeave::query()
                ->whereIn('staff_id', $branchStaff->pluck('id')->all())
                ->approved()
                ->whereDate('start_date', '<=', $nextEndStr)
                ->whereDate('end_date', '>=', $nextStartStr)
                ->get()
                ->groupBy('staff_id')
            : collect();

        $unscheduledStaff = collect();
        foreach ($branchStaff as $member) {
            $leaves = $approvedLeavesByStaff->get($member->id, collect());
            $hasAnyScheduledOrLeaveDay = false;

            for ($offset = 0; $offset < 7; $offset++) {
                $day = $nextWeekStart->copy()->addDays($offset);
                $resolved = $member->resolveShiftForDate($day, $leaves);
                if (in_array($resolved['type'], ['shift', 'on_leave'], true)) {
                    $hasAnyScheduledOrLeaveDay = true;
                    break;
                }
            }

            if (! $hasAnyScheduledOrLeaveDay) {
                $unscheduledStaff->push($member);
            }
        }

        if ($unscheduledStaff->isEmpty()) {
            return $this->satisfiedResult(
                $checkKey,
                "Verified live in CRM: all {$branchStaff->count()} {$branchLabel} salon staff now have Scheduled Shifts set for next week ({$nextWeekStart->format('j M')}–{$nextWeekEnd->format('j M')}). Marking this thread Resolved automatically."
            );
        }

        $count = $unscheduledStaff->count();
        $firstName = $this->firstName($manager);
        $names = $unscheduledStaff->take(6)->pluck('name')->implode(', ');
        if ($count > 6) {
            $names .= ' +' . ($count - 6) . ' more';
        }

        $dueAt = $this->chatService->computeRealisticFutureDueAt($now, 4, false);
        $dueLabel = $dueAt->format('D, j M · g:i A') . ' AST';
        $memberPhrase = EaManagementChatService::pluralize($count, "{$branchLabel} salon staff member");

        return [
            'check_key' => $checkKey,
            'unmet' => true,
            'remaining_count' => $count,
            'category' => EaManagementThread::CATEGORY_OPS_TASK,
            'priority' => $now->dayOfWeekIso >= 5 ? EaManagementThread::PRIORITY_HIGH : EaManagementThread::PRIORITY_NORMAL,
            'title' => "{$branchLabel} Upcoming Week Shifts Missing ({$count} Salon Staff)",
            'due_at' => $dueAt,
            'opening_context' => 'branch_weekly_shifts',
            'opening_facts' => [
                'branch' => $branchLabel,
                'duty' => 'Weekly Branch Scheduled Shifts (branch salon staff only)',
                'next_week_range' => "{$nextWeekStart->format('j M')}–{$nextWeekEnd->format('j M')}",
                'missing_count' => $count,
                'unscheduled_staff' => $names,
            ],
            'opening_body' => "Hi {$firstName} — I just checked next week's shifts ({$nextWeekStart->format('j M')}–{$nextWeekEnd->format('j M')}) and {$memberPhrase} still have no shifts published: {$names}. Please update their timings and off days in Staff Management -> Scheduled Shifts by {$dueLabel}.",
            'nudge_body' => "Hi {$firstName} — reminder past deadline: {$memberPhrase} still need next week's shifts published ({$names}). Please get those live in the CRM and let me know once updated.",
            'remaining_summary' => "I just checked the CRM and {$memberPhrase} are still missing next week's Scheduled Shifts: {$names}.",
        ];
    }

    /**
     * Single source of truth for the live Chain-of-Command Chat Team Lead Queue
     * (Areeba & Zoya assigned overdue/uncontacted CRM, Organic Social, and Meta Ads leads
     * plus unassigned leads past SLA) — STRICTLY SCOPED to the active rolling 7-day pipeline
     * (`ACTIVE_LEAD_WINDOW_DAYS`) so historical months-old Meta Ads entries are never dumped.
     *
     * Shared identically by:
     *   - `EaAutonomousFollowUpService::evaluateChatTeamLeadsSlaForLaden()`
     *   - `EaManagementTriggerService::runMiddaySlaAudit()`
     *   - `EaManagementChatService::composeOpeningDirectiveWithMeta()` (Simulator & triggers)
     *   - `EaManagementChatService::verifyThreadCompletion()` (Live DB verification)
     *
     * @return array{
     *   total_breaching: int,
     *   today_new_breaching: int,
     *   window_days: int,
     *   is_large_backlog: bool,
     *   recommended_batch_target: int,
     *   agent_summaries: list<string>,
     *   short_tags: list<string>,
     *   unassigned_total: int,
     *   unassigned_crm: int,
     *   unassigned_social: int,
     *   unassigned_meta: int,
     *   breakdown_text: string,
     *   team_names: string
     * }
     */
    public function inspectChatTeamLeadQueue(?Carbon $nowQatar = null): array
    {
        $now = ($nowQatar ? $nowQatar->copy()->timezone(OpsAuditService::TIMEZONE) : now(OpsAuditService::TIMEZONE));
        $todayStart = $now->copy()->startOfDay();
        $todayStr = $todayStart->toDateString();
        $slaCutoff = $now->copy()->subHours(self::UNCONTACTED_SLA_HOURS);
        $activeWindowStart = $now->copy()->subDays(self::ACTIVE_LEAD_WINDOW_DAYS)->startOfDay();
        $activeWindowStr = $activeWindowStart->toDateString();
        $organicSources = array_keys(Lead::ORGANIC_SOCIAL_SOURCES);

        $chatAgents = $this->chainOfCommand->activeChatAgents($now);
        $hasLeads = Schema::hasTable('leads');
        $hasAds = Schema::hasTable('ad_lead_entries');

        $agentSummaries = [];
        $shortAgentTags = [];
        $totalBreaching = 0;
        $todayNewBreaching = 0;

        $applyActiveLeadSlaWindow = static function ($query) use ($todayStr, $slaCutoff, $activeWindowStart, $activeWindowStr): void {
            $query->where(function ($q) use ($todayStr, $slaCutoff, $activeWindowStart, $activeWindowStr) {
                $q->where(function ($sub) use ($todayStr, $activeWindowStr) {
                    $sub->whereNotNull('next_followup_date')
                        ->whereDate('next_followup_date', '>=', $activeWindowStr)
                        ->whereDate('next_followup_date', '<', $todayStr);
                })->orWhere(function ($sub) use ($slaCutoff, $activeWindowStart) {
                    $sub->where('created_at', '>=', $activeWindowStart)
                        ->where('created_at', '<=', $slaCutoff);
                });
            });
        };

        $applyActiveAdSlaWindow = static function ($query) use ($todayStr, $slaCutoff, $activeWindowStart, $activeWindowStr): void {
            $query->where(function ($q) use ($todayStr, $slaCutoff, $activeWindowStart, $activeWindowStr) {
                $q->where(function ($sub) use ($todayStr, $activeWindowStr) {
                    $sub->whereNotNull('follow_up_date')
                        ->whereDate('follow_up_date', '>=', $activeWindowStr)
                        ->whereDate('follow_up_date', '<', $todayStr);
                })->orWhere(function ($sub) use ($todayStr, $activeWindowStr) {
                    $sub->whereNotNull('date')
                        ->whereDate('date', '>=', $activeWindowStr)
                        ->whereDate('date', '<', $todayStr);
                })->orWhere(function ($sub) use ($todayStr, $slaCutoff, $activeWindowStart) {
                    $sub->where(function ($d) use ($todayStr) {
                        $d->whereNull('date')->orWhereDate('date', '>=', $todayStr);
                    })
                        ->where('created_at', '>=', $activeWindowStart)
                        ->where('created_at', '<=', $slaCutoff);
                });
            });
        };

        foreach ($chatAgents as $agent) {
            $crmCount = 0;
            $socialCount = 0;
            $metaCount = 0;

            if ($hasLeads) {
                $crmBase = Lead::query()
                    ->where('assigned_agent_id', $agent->id)
                    ->where(function ($q) use ($organicSources) {
                        $q->whereNull('source')->orWhereNotIn('source', $organicSources);
                    })
                    ->pendingStatus();
                $applyActiveLeadSlaWindow($crmBase);
                $crmCount = (clone $crmBase)->count();
                $todayNewBreaching += (clone $crmBase)->where('created_at', '>=', $todayStart)->count();

                $socialBase = Lead::query()
                    ->organicSocial()
                    ->where('assigned_agent_id', $agent->id)
                    ->pendingStatus();
                $applyActiveLeadSlaWindow($socialBase);
                $socialCount = (clone $socialBase)->count();
                $todayNewBreaching += (clone $socialBase)->where('created_at', '>=', $todayStart)->count();
            }

            if ($hasAds) {
                $adQuery = AdLeadEntry::query()
                    ->with('lead:id,needful_done,next_followup_date')
                    ->where('assigned_agent_id', $agent->id)
                    ->where(function ($q) {
                        $q->whereNull('branch')
                            ->orWhereNotIn('branch', array_keys(AdLeadEntry::BRANCHES));
                    })
                    ->where(function ($q) {
                        $q->whereNull('status')
                            ->orWhereIn('status', ['pending', 'follow_up', 'will_let_you_know']);
                    });
                $applyActiveAdSlaWindow($adQuery);

                $activeAds = $adQuery->get()->filter(function (AdLeadEntry $entry): bool {
                    return ! in_array($entry->effectiveStatusKey(), ['booked', 'lost', 'contacted'], true);
                });
                $metaCount = $activeAds->count();
                $todayNewBreaching += $activeAds->filter(function (AdLeadEntry $entry) use ($todayStr, $todayStart): bool {
                    return ($entry->date && $entry->date->toDateString() === $todayStr)
                        || ($entry->created_at && $entry->created_at->gte($todayStart));
                })->count();
            }

            $agentTotal = $crmCount + $socialCount + $metaCount;
            if ($agentTotal > 0) {
                $totalBreaching += $agentTotal;
                $agentFirst = $this->firstName($agent);
                $subParts = [];
                if ($crmCount > 0) {
                    $subParts[] = "{$crmCount} CRM";
                }
                if ($socialCount > 0) {
                    $subParts[] = "{$socialCount} Social";
                }
                if ($metaCount > 0) {
                    $subParts[] = "{$metaCount} Meta Ads";
                }

                if (count($subParts) === 1) {
                    $singleChannel = $crmCount > 0 ? 'CRM' : ($socialCount > 0 ? 'Social' : 'Meta Ads');
                    $agentSummaries[] = "{$agentFirst} has " . EaManagementChatService::pluralize($agentTotal, "overdue {$singleChannel} lead");
                } else {
                    $agentSummaries[] = "{$agentFirst} has " . EaManagementChatService::pluralize($agentTotal, 'overdue lead') . ' — ' . implode(' and ', $subParts);
                }
                $shortAgentTags[] = "{$agentFirst}: {$agentTotal}";
            }
        }

        // Unassigned active CRM, Social, and Meta Ads leads within the rolling 7-day window
        $unassignedCrm = 0;
        $unassignedSocial = 0;
        $unassignedMeta = 0;

        if ($hasLeads) {
            $unassignedCrmBase = Lead::query()
                ->whereNull('assigned_agent_id')
                ->where(function ($q) use ($organicSources) {
                    $q->whereNull('source')->orWhereNotIn('source', $organicSources);
                })
                ->pendingStatus();
            $applyActiveLeadSlaWindow($unassignedCrmBase);
            $unassignedCrm = (clone $unassignedCrmBase)->count();
            $todayNewBreaching += (clone $unassignedCrmBase)->where('created_at', '>=', $todayStart)->count();

            $unassignedSocialBase = Lead::query()
                ->organicSocial()
                ->whereNull('assigned_agent_id')
                ->pendingStatus();
            $applyActiveLeadSlaWindow($unassignedSocialBase);
            $unassignedSocial = (clone $unassignedSocialBase)->count();
            $todayNewBreaching += (clone $unassignedSocialBase)->where('created_at', '>=', $todayStart)->count();
        }

        if ($hasAds) {
            $unassignedAdQuery = AdLeadEntry::query()
                ->with('lead:id,needful_done,next_followup_date')
                ->whereNull('assigned_agent_id')
                ->where(function ($q) {
                    $q->whereNull('branch')
                        ->orWhereNotIn('branch', array_keys(AdLeadEntry::BRANCHES));
                })
                ->where(function ($q) {
                    $q->whereNull('status')
                        ->orWhereIn('status', ['pending', 'follow_up', 'will_let_you_know']);
                });
            $applyActiveAdSlaWindow($unassignedAdQuery);

            $activeUnassignedAds = $unassignedAdQuery->get()->filter(function (AdLeadEntry $entry): bool {
                return ! in_array($entry->effectiveStatusKey(), ['booked', 'lost', 'contacted'], true);
            });
            $unassignedMeta = $activeUnassignedAds->count();
            $todayNewBreaching += $activeUnassignedAds->filter(function (AdLeadEntry $entry) use ($todayStr, $todayStart): bool {
                return ($entry->date && $entry->date->toDateString() === $todayStr)
                    || ($entry->created_at && $entry->created_at->gte($todayStart));
            })->count();
        }

        $unassignedTotal = $unassignedCrm + $unassignedSocial + $unassignedMeta;
        $totalBreaching += $unassignedTotal;

        $unassignedClause = '';
        if ($unassignedTotal > 0) {
            $uParts = [];
            if ($unassignedCrm > 0) {
                $uParts[] = "{$unassignedCrm} CRM";
            }
            if ($unassignedSocial > 0) {
                $uParts[] = "{$unassignedSocial} Social";
            }
            if ($unassignedMeta > 0) {
                $uParts[] = "{$unassignedMeta} Meta Ads";
            }

            if (count($uParts) === 1) {
                $singleChannel = $unassignedCrm > 0 ? 'CRM' : ($unassignedSocial > 0 ? 'Social' : 'Meta Ads');
                $unassignedClause = EaManagementChatService::pluralize($unassignedTotal, "unassigned {$singleChannel} lead") . ' waiting';
            } else {
                $unassignedClause = EaManagementChatService::pluralize($unassignedTotal, 'unassigned lead') . ' waiting — ' . implode(' and ', $uParts);
            }
            $shortAgentTags[] = "Unassigned: {$unassignedTotal}";
        }

        $breakdownText = ! empty($agentSummaries)
            ? implode(' and ', $agentSummaries) . ($unassignedClause !== '' ? ", plus {$unassignedClause}" : '')
            : ($unassignedClause !== '' ? $unassignedClause : '0 overdue or unassigned leads');

        $teamNames = $this->formatTeamNamesNaturally($chatAgents);
        $isLargeBacklog = $totalBreaching >= self::LARGE_BACKLOG_TRIAGE_THRESHOLD;
        $recommendedBatchTarget = $isLargeBacklog
            ? max(20, min(40, (int) ceil($totalBreaching * 0.30)))
            : $totalBreaching;

        return [
            'total_breaching' => $totalBreaching,
            'today_new_breaching' => $todayNewBreaching,
            'window_days' => self::ACTIVE_LEAD_WINDOW_DAYS,
            'is_large_backlog' => $isLargeBacklog,
            'recommended_batch_target' => $recommendedBatchTarget,
            'agent_summaries' => $agentSummaries,
            'short_tags' => $shortAgentTags,
            'unassigned_total' => $unassignedTotal,
            'unassigned_crm' => $unassignedCrm,
            'unassigned_social' => $unassignedSocial,
            'unassigned_meta' => $unassignedMeta,
            'breakdown_text' => $breakdownText,
            'team_names' => $teamNames,
        ];
    }

    /**
     * STRICT CHAIN OF COMMAND — Consolidated Chat Team Lead Queue check routed strictly to Laden Khan
     * (`sales_coordinator`), scoped to the active 7-day pipeline. When the backlog is large (50+ leads),
     * directs Laden to triage today's newest leads first and set a realistic shift batch target rather
     * than demanding clearing everything to 0 in 2 hours.
     *
     * @return array<string, mixed>
     */
    protected function evaluateChatTeamLeadsSlaForLaden(User $laden, Carbon $now): array
    {
        $checkKey = self::KEY_SALES_TEAM_LEADS_SLA;
        $queue = $this->inspectChatTeamLeadQueue($now);
        $totalBreaching = $queue['total_breaching'];
        $teamNames = $queue['team_names'];

        if ($totalBreaching === 0) {
            return $this->satisfiedResult(
                $checkKey,
                "Verified live in CRM: 0 overdue or unassigned CRM, Social, or Meta Ads leads from the last " . self::ACTIVE_LEAD_WINDOW_DAYS . " days remain across {$teamNames}. Marking this thread Resolved automatically."
            );
        }

        $breakdownText = $queue['breakdown_text'];
        $ladenFirst = $this->firstName($laden);
        $dueAt = $this->chatService->computeRealisticFutureDueAt($now, 2, true);
        $dueLabel = $dueAt->format('D, j M · g:i A') . ' AST';
        $titleBreakdown = implode(', ', $queue['short_tags']);
        $isLarge = $queue['is_large_backlog'];
        $batchTarget = $queue['recommended_batch_target'];
        $leadPhrase = EaManagementChatService::pluralize($totalBreaching, 'active lead');

        $openingBody = $isLarge
            ? "Hi {$ladenFirst} — looking at the last " . self::ACTIVE_LEAD_WINDOW_DAYS . " days, your chat team has {$leadPhrase} waiting: {$breakdownText}. Don't try to clear the whole stack at once — have {$teamNames} triage today's newest incoming leads first and commit to a realistic first batch of {$batchTarget} leads by {$dueLabel}."
            : "Hi {$ladenFirst} — flagging your chat team's active lead queue from the last " . self::ACTIVE_LEAD_WINDOW_DAYS . " days: {$breakdownText}. Please have {$teamNames} follow up and clear these by {$dueLabel}, and reply here once updated so I can verify in the CRM.";

        $nudgeBody = $isLarge
            ? "Hi {$ladenFirst} — quick follow-up past our check-in time: the 7-day active queue still has {$leadPhrase} waiting ({$breakdownText}). Share where today's newest leads stand and how many your team has triaged so far."
            : "Hi {$ladenFirst} — quick follow-up past deadline: your chat team still has {$leadPhrase} open ({$breakdownText}). Please align with {$teamNames} to finish clearing these or tell me what's blocking them.";

        return [
            'check_key' => $checkKey,
            'unmet' => true,
            'remaining_count' => $totalBreaching,
            'category' => EaManagementThread::CATEGORY_LEAD_BACKLOG,
            'priority' => EaManagementThread::PRIORITY_HIGH,
            'title' => "Chat Team Lead Queue — {$totalBreaching} Active ({$titleBreakdown})",
            'due_at' => $dueAt,
            'opening_context' => 'chat_team_lead_backlog',
            'opening_facts' => [
                'metric' => 'Chat Team Active Lead Queue (Last ' . self::ACTIVE_LEAD_WINDOW_DAYS . ' Days)',
                'chat_team' => $teamNames,
                'window_days' => self::ACTIVE_LEAD_WINDOW_DAYS,
                'active_leads_waiting' => $totalBreaching,
                'today_new_waiting' => $queue['today_new_breaching'],
                'breakdown' => $breakdownText,
                'large_backlog_triage' => $isLarge,
                'recommended_batch_target' => $batchTarget,
            ],
            'opening_body' => $openingBody,
            'nudge_body' => $nudgeBody,
            'remaining_summary' => "I just checked the CRM and {$totalBreaching} chat-team " . ($totalBreaching === 1 ? 'lead is' : 'leads are') . " still open from the last " . self::ACTIVE_LEAD_WINDOW_DAYS . " days: {$breakdownText}.",
        ];
    }

    /**
     * Legacy single-agent evaluator retained solely for backward verification of pre-existing
     * per-agent threads (`auto:chat_agent_leads_sla:*`); all new threads route to Laden.
     *
     * @return array<string, mixed>
     */
    protected function evaluateChatAgentLeadsSla(User $agent, Carbon $now): array
    {
        $checkKey = self::KEY_CHAT_AGENT_LEADS_PREFIX . $agent->id;
        $todayStart = $now->copy()->startOfDay();
        $todayStr = $todayStart->toDateString();
        $slaCutoff = $now->copy()->subHours(self::UNCONTACTED_SLA_HOURS);

        $firstName = $this->firstName($agent);
        $isZoya = str_contains(strtolower($agent->name), 'zoya');
        $isAreeba = str_contains(strtolower($agent->name), 'areeba');
        $shiftLabel = $isAreeba ? 'Morning Shift' : ($isZoya ? 'Evening Shift' : 'Chat Shift');

        $crmOverdueOrUncontacted = 0;
        $socialUncontacted = 0;
        $metaAdsPastSla = 0;

        if (Schema::hasTable('leads')) {
            $organicSources = array_keys(Lead::ORGANIC_SOCIAL_SOURCES);

            // 1. Standard CRM Leads (non-organic): overdue assigned OR uncontacted assigned past 2h SLA
            $crmOverdueOrUncontacted = Lead::query()
                ->where('assigned_agent_id', $agent->id)
                ->where(function ($q) use ($organicSources) {
                    $q->whereNull('source')->orWhereNotIn('source', $organicSources);
                })
                ->pendingStatus()
                ->where(function ($q) use ($todayStr, $slaCutoff) {
                    $q->where(function ($sub) use ($todayStr) {
                        $sub->whereNotNull('next_followup_date')
                            ->whereDate('next_followup_date', '<', $todayStr);
                    })->orWhere('created_at', '<=', $slaCutoff);
                })
                ->count();

            // 2. Organic Social Leads (IG / TikTok / FB): assigned to this agent OR unassigned, uncontacted past SLA
            $socialUncontacted = Lead::query()
                ->organicSocial()
                ->pendingStatus()
                ->where(function ($q) use ($agent) {
                    $q->where('assigned_agent_id', $agent->id)
                        ->orWhereNull('assigned_agent_id');
                })
                ->where(function ($q) use ($todayStr, $slaCutoff) {
                    $q->where(function ($sub) use ($todayStr) {
                        $sub->whereNotNull('next_followup_date')
                            ->whereDate('next_followup_date', '<', $todayStr);
                    })->orWhere('created_at', '<=', $slaCutoff);
                })
                ->count();
        }

        // 3. Meta Ads Leads (`ad_lead_entries`): unbooked, uncontacted/pending past SLA
        //    Assigned to this agent, PLUS unassigned Meta Ads leads for Zoya (Evening Shift Meta Ads owner)
        if (Schema::hasTable('ad_lead_entries')) {
            $adCandidates = AdLeadEntry::query()
                ->with('lead:id,needful_done,next_followup_date')
                ->where(function ($q) {
                    $q->whereNull('branch')
                        ->orWhereNotIn('branch', array_keys(AdLeadEntry::BRANCHES));
                })
                ->where(function ($q) use ($agent, $isZoya) {
                    $q->where('assigned_agent_id', $agent->id);
                    if ($isZoya) {
                        $q->orWhereNull('assigned_agent_id');
                    }
                })
                ->where(function ($q) {
                    $q->whereNull('status')
                        ->orWhereIn('status', ['pending', 'follow_up', 'will_let_you_know']);
                })
                ->where(function ($q) use ($todayStr, $slaCutoff) {
                    $q->where(function ($sub) use ($todayStr) {
                        $sub->whereNotNull('follow_up_date')
                            ->whereDate('follow_up_date', '<', $todayStr);
                    })->orWhere(function ($sub) use ($todayStr, $slaCutoff) {
                        $sub->whereDate('date', '<', $todayStr)
                            ->orWhere('created_at', '<=', $slaCutoff);
                    });
                })
                ->get();

            $metaAdsPastSla = $adCandidates->filter(function (AdLeadEntry $entry): bool {
                $eff = $entry->effectiveStatusKey();

                return ! in_array($eff, ['booked', 'lost', 'contacted'], true);
            })->count();
        }

        $totalBreaching = $crmOverdueOrUncontacted + $socialUncontacted + $metaAdsPastSla;

        if ($totalBreaching === 0) {
            return $this->satisfiedResult(
                $checkKey,
                "Verified live in CRM: 0 overdue/uncontacted CRM, Social, or Meta Ads leads past SLA remain for {$agent->name}. Marking this thread Resolved automatically."
            );
        }

        $parts = [];
        if ($crmOverdueOrUncontacted > 0) {
            $parts[] = "{$crmOverdueOrUncontacted} overdue/uncontacted CRM lead(s)";
        }
        if ($socialUncontacted > 0) {
            $parts[] = "{$socialUncontacted} uncontacted Social lead(s)";
        }
        if ($metaAdsPastSla > 0) {
            $parts[] = "{$metaAdsPastSla} Meta Ads lead(s) past SLA";
        }
        $breakdown = implode(', ', $parts);

        $dueAt = $this->chatService->computeRealisticFutureDueAt($now, 2, true);
        $dueLabel = $dueAt->format('D, j M · g:i A') . ' AST';

        return [
            'check_key' => $checkKey,
            'unmet' => true,
            'remaining_count' => $totalBreaching,
            'category' => EaManagementThread::CATEGORY_LEAD_BACKLOG,
            'priority' => EaManagementThread::PRIORITY_HIGH,
            'title' => "Lead SLA Breach ({$shiftLabel}) — {$totalBreaching} Pending",
            'due_at' => $dueAt,
            'opening_body' => "Hi {$firstName} — live CRM check shows {$totalBreaching} lead(s) past SLA on your queue: {$breakdown}. Please message/update every pending lead in the CRM Leads & Ads modules by {$dueLabel} and reply here once cleared.",
            'nudge_body' => "Hi {$firstName} — quick follow-up past deadline: {$totalBreaching} lead(s) are still uncontacted/overdue ({$breakdown}). Please clear them now or flag the exact blocker.",
            'remaining_summary' => "Live CRM still shows {$totalBreaching} breaching lead(s) for {$agent->name}: {$breakdown}.",
        ];
    }

    /**
     * Minal (`social_media_agent`): Missing twice-weekly DM & Comment SLA spot checks.
     *
     * @return array<string, mixed>
     */
    protected function evaluateMinalDmSpotChecks(User $minal, Carbon $now): array
    {
        $checkKey = self::KEY_MINAL_DM_SPOT_CHECKS;

        if (! Schema::hasTable('social_media_dm_spot_checks')) {
            return $this->satisfiedResult($checkKey, 'DM spot checks table unavailable.');
        }

        $weekStart = $now->copy()->startOfWeek(Carbon::MONDAY)->startOfDay();
        $weekEnd = $weekStart->copy()->endOfWeek(Carbon::SUNDAY)->endOfDay();
        $last7Start = $now->copy()->subDays(6)->startOfDay();

        $baseQuery = SocialMediaDmSpotCheck::query()
            ->where(function ($q) use ($minal) {
                $q->where('specialist_id', $minal->id)->orWhereNull('specialist_id');
            });

        $thisWeekChecks = (clone $baseQuery)
            ->whereDate('check_date', '>=', $weekStart->toDateString())
            ->whereDate('check_date', '<=', $weekEnd->toDateString())
            ->get(['id', 'check_date', 'passed']);

        $rolling7DayChecks = (clone $baseQuery)
            ->whereDate('check_date', '>=', $last7Start->toDateString())
            ->whereDate('check_date', '<=', $now->toDateString())
            ->count();

        $expectedThisWeek = match (true) {
            $now->dayOfWeekIso >= 5 => 2, // Fri–Sun: both twice-weekly checks due
            $now->dayOfWeekIso >= 3 => 1, // Wed–Thu: at least 1st check due
            default => 0,                 // Mon–Tue: verify rolling 7-day cadence
        };

        $thisWeekCount = $thisWeekChecks->count();
        $isMissing = $expectedThisWeek > 0
            ? ($thisWeekCount < $expectedThisWeek)
            : ($rolling7DayChecks < 2);

        if (! $isMissing) {
            return $this->satisfiedResult(
                $checkKey,
                "Verified live in CRM: twice-weekly DM & Comment SLA spot check cadence is met ({$thisWeekCount} logged this week, {$rolling7DayChecks} in last 7 days). Marking this thread Resolved automatically."
            );
        }

        $firstName = $this->firstName($minal);
        $missingCount = $expectedThisWeek > 0 ? max(1, $expectedThisWeek - $thisWeekCount) : max(1, 2 - $rolling7DayChecks);
        $dueAt = $this->chatService->computeRealisticFutureDueAt($now, 3, true);
        $dueLabel = $dueAt->format('D, j M · g:i A') . ' AST';
        $checkPhrase = EaManagementChatService::pluralize($thisWeekCount, 'DM & Comment SLA spot check');

        return [
            'check_key' => $checkKey,
            'unmet' => true,
            'remaining_count' => $missingCount,
            'category' => EaManagementThread::CATEGORY_KPI_REVIEW,
            'priority' => EaManagementThread::PRIORITY_HIGH,
            'title' => "DM & Comment SLA Spot Checks Behind ({$thisWeekCount}/2 This Week)",
            'due_at' => $dueAt,
            'opening_context' => 'minal_dm_spot_checks',
            'opening_facts' => [
                'kpi' => 'DM & Comment Management SLA (Twice-Weekly Spot Checks)',
                'logged_this_week' => $thisWeekCount,
                'weekly_cadence_target' => 2,
                'sla_standard' => 'Under 15-minute replies and 100% WhatsApp handoff routing',
            ],
            'opening_body' => "Hi {$firstName} — I just checked Social Media Management and we only have {$checkPhrase} logged this week against our twice-weekly cadence (under 15-minute replies and 100% WhatsApp routing). Please get this week's spot check logged by {$dueLabel}.",
            'nudge_body' => "Hi {$firstName} — quick follow-up past deadline: your twice-weekly DM & Comment SLA spot check is still missing ({$thisWeekCount} of 2 logged this week). Please confirm status and close this gap today.",
            'remaining_summary' => "I just checked the CRM and {$thisWeekCount} of 2 DM & Comment SLA spot checks are logged this week.",
        ];
    }

    /**
     * Minal (`social_media_agent`): Lagging Qualified Inbound Queries vs monthly target
     * (respects Month 1 Baseline non-penalizing rule).
     *
     * @return array<string, mixed>
     */
    protected function evaluateMinalInboundQueries(User $minal, Carbon $now): array
    {
        $checkKey = self::KEY_MINAL_INBOUND_QUERIES;

        if (! Schema::hasTable('leads') || ! Schema::hasTable('social_media_kpi_settings')) {
            return $this->satisfiedResult($checkKey, 'Inbound queries tables unavailable.');
        }

        $monthKey = $now->format('Y-m');
        $scorecard = $this->socialKpiService->buildAgentScorecard($monthKey, $minal);
        $pillar = $scorecard['pillars']['inbound_queries'] ?? [];

        $isBaseline = (bool) ($pillar['is_baseline'] ?? true);
        $target = (int) ($pillar['target'] ?? 0);
        $totalQualified = (int) ($pillar['total_qualified'] ?? 0);
        $totalOrganicLeads = (int) ($pillar['total_organic_leads'] ?? 0);
        $daysInMonth = max(1, (int) $now->daysInMonth);
        $elapsedDays = max(1, (int) $now->day);

        $isLagging = false;
        $shortfall = 0;
        $expectedByNow = 0;

        if (! $isBaseline && $target > 0) {
            $expectedByNow = max(1, (int) floor($target * ($elapsedDays / $daysInMonth)));
            $lagThreshold = (int) ceil($expectedByNow * 0.80);
            if ($totalQualified < $lagThreshold) {
                $isLagging = true;
                $shortfall = max(1, $expectedByNow - $totalQualified);
            }
        } elseif ($isBaseline && $elapsedDays >= 3 && $totalQualified === 0 && $totalOrganicLeads === 0) {
            // Month 1 Baseline: only flag if zero organic inbound activity has been logged after day 3
            $isLagging = true;
            $shortfall = 1;
        }

        if (! $isLagging) {
            $note = $isBaseline
                ? "Verified live in CRM: organic inbound queries are actively logging in Month 1 Baseline mode ({$totalOrganicLeads} organic leads / {$totalQualified} qualified). Marking this thread Resolved automatically."
                : "Verified live in CRM: Qualified Inbound Queries are now back on pace ({$totalQualified} qualified vs {$expectedByNow} MTD pace / {$target} monthly target). Marking this thread Resolved automatically.";

            return $this->satisfiedResult($checkKey, $note);
        }

        $firstName = $this->firstName($minal);
        $dueAt = $this->chatService->computeRealisticFutureDueAt($now, 4, false);
        $dueLabel = $dueAt->format('D, j M · g:i A') . ' AST';

        if ($isBaseline) {
            $title = 'Qualified Inbound Queries — 0 Organic Leads Logged MTD';
            $opening = "Hi {$firstName} — live CRM check shows 0 organic Instagram/TikTok/Facebook inbound leads logged so far in {$now->format('F')} (Month 1 Baseline tracking). Please audit your DM-to-WhatsApp handoffs and reply by {$dueLabel} with today's organic lead pipeline and any logging blockers.";
            $nudge = "Hi {$firstName} — follow-up past deadline: CRM still shows 0 organic inbound queries logged for {$now->format('F')}. Please reply with today's DM handoff update.";
            $remaining = 'Live CRM still shows 0 organic inbound leads logged this month.';
        } else {
            $pct = round(($totalQualified / max(1, $target)) * 100, 1);
            $title = "Qualified Inbound Queries Lagging ({$totalQualified}/{$target} MTD)";
            $opening = "Hi {$firstName} — live CRM check shows {$totalQualified} Qualified Inbound Queries MTD ({$pct}% of your {$target} target; expected pace is {$expectedByNow} by day {$elapsedDays}). Reply by {$dueLabel} with the exact bottleneck and your action plan to close the {$shortfall}-lead gap this week.";
            $nudge = "Hi {$firstName} — follow-up past deadline: Qualified Inbound Queries are still behind pace ({$totalQualified} vs {$expectedByNow} expected MTD). Please share your action plan and today's DM handoff count.";
            $remaining = "Live CRM still shows {$totalQualified} Qualified Inbound Queries vs {$expectedByNow} MTD pace (target {$target}).";
        }

        return [
            'check_key' => $checkKey,
            'unmet' => true,
            'remaining_count' => $shortfall,
            'category' => EaManagementThread::CATEGORY_KPI_REVIEW,
            'priority' => EaManagementThread::PRIORITY_NORMAL,
            'title' => $title,
            'due_at' => $dueAt,
            'opening_context' => 'minal_inbound_queries',
            'opening_facts' => [
                'kpi' => 'Qualified Inbound Queries',
                'is_baseline_month' => $isBaseline,
                'month_name' => $now->format('F'),
                'qualified_mtd' => $totalQualified,
                'monthly_target' => $target,
                'expected_pace_mtd' => $expectedByNow,
                'shortfall_vs_pace' => $shortfall,
            ],
            'opening_body' => $opening,
            'nudge_body' => $nudge,
            'remaining_summary' => $remaining,
        ];
    }

    /**
     * Laden (`sales_coordinator`): Active offers missing graphic post/flyer or CRM Offer Workflow.
     *
     * @return array<string, mixed>
     */
    protected function evaluateLadenOfferReadiness(User $laden, Carbon $now): array
    {
        $checkKey = self::KEY_LADEN_OFFER_READINESS;

        if (! Schema::hasTable('monthly_offers')) {
            return $this->satisfiedResult($checkKey, 'Monthly offers table unavailable.');
        }

        $unready = MonthlyOffer::query()
            ->where('is_active', true)
            ->where(function ($q) {
                $q->whereIn('flyer_status', [MonthlyOffer::FLYER_TO_DESIGN, MonthlyOffer::FLYER_FIX_NEEDED])
                    ->orWhere('workflow_status', MonthlyOffer::WORKFLOW_TO_SETUP);
            })
            ->orderBy('id')
            ->get(['id', 'title', 'flyer_status', 'workflow_status']);

        if ($unready->isEmpty()) {
            return $this->satisfiedResult(
                $checkKey,
                'Verified live in CRM: all active offers now have their graphic post/flyer and CRM Offer Workflow ready. Marking this thread Resolved automatically.'
            );
        }

        $count = $unready->count();
        $firstName = $this->firstName($laden);
        $list = $unready->take(4)->map(function (MonthlyOffer $o): string {
            $missing = [];
            if (in_array($o->flyer_status, [MonthlyOffer::FLYER_TO_DESIGN, MonthlyOffer::FLYER_FIX_NEEDED], true)) {
                $missing[] = 'Graphic Post';
            }
            if ($o->workflow_status === MonthlyOffer::WORKFLOW_TO_SETUP) {
                $missing[] = 'Offer Workflow';
            }

            return "{$o->title} (" . implode(' + ', $missing) . ')';
        })->implode('; ');
        if ($count > 4) {
            $list .= '; +' . ($count - 4) . ' more';
        }

        $dueAt = $this->chatService->computeRealisticFutureDueAt($now, 4, true);
        $dueLabel = $dueAt->format('D, j M · g:i A') . ' AST';
        $offerPhrase = EaManagementChatService::pluralize($count, 'active offer');

        return [
            'check_key' => $checkKey,
            'unmet' => true,
            'remaining_count' => $count,
            'category' => EaManagementThread::CATEGORY_OPS_TASK,
            'priority' => EaManagementThread::PRIORITY_HIGH,
            'title' => "Offer Readiness Gap — {$count} Active " . ($count === 1 ? 'Offer' : 'Offers') . ' Incomplete',
            'due_at' => $dueAt,
            'opening_context' => 'laden_offer_readiness',
            'opening_facts' => [
                'duty' => 'Monthly Offer Readiness (Graphic Post & CRM Workflow)',
                'incomplete_count' => $count,
                'incomplete_offers' => $list,
            ],
            'opening_body' => "Hi {$firstName} — I just checked Monthly Offers and {$offerPhrase} still need pre-launch setup: {$list}. Please get those finalized before ads scale, due by {$dueLabel}.",
            'nudge_body' => "Hi {$firstName} — quick reminder past deadline: {$offerPhrase} are still not launch-ready ({$list}). Please update their Graphic Post or Offer Workflow in the CRM and confirm here.",
            'remaining_summary' => "I just checked the CRM and {$offerPhrase} are still missing graphic post or workflow readiness: {$list}.",
        ];
    }

    // =========================================================================
    // SCHEDULED NON-CRM OPERATIONAL CHECK-INS (LADEN)
    // =========================================================================

    /**
     * @param  array<string, mixed>  $summary
     * @param  list<array<string, mixed>>  $crmUsers
     */
    protected function runScheduledLadenCheckIns(
        array &$summary,
        User $laden,
        array $crmUsers,
        Carbon $now,
        string $checkpoint,
        bool $includeScheduled
    ): void {
        $isMonOrThu = $now->isMonday() || $now->isThursday();
        $isMorningCheckpoint = $includeScheduled || $checkpoint === 'morning' || $now->hour === 10;

        if (! $isMonOrThu || ! $isMorningCheckpoint) {
            return;
        }

        // 1. Mon & Thu 10:00 AM AST Google Business Profile Reviews Check-In (shared key with `ea:google-reviews-checkin`)
        $dateKey = $now->format('Y-m-d');
        $dateLabel = $now->format('D, j M Y');
        $googleKey = "google_reviews_checkin:{$dateKey}";
        $summary['checks_evaluated']++;

        $hardDeadline = $now->copy()->addHours(24);
        if ($hardDeadline->hour < 10) {
            $hardDeadline = $hardDeadline->copy()->setTime(10, 0, 0);
        } elseif ($hardDeadline->hour >= 22) {
            $hardDeadline = $hardDeadline->copy()->addDay()->setTime(10, 0, 0);
        }
        $dueLabel = $hardDeadline->format('D, j M Y · g:i A') . ' AST';

        $managers = $this->rosterService->activeBranchManagers($now);
        $oaManager = $managers['old_airport'] ?: 'Ahana';
        $wkManager = $managers['al_wakrah'] ?: 'Rhea';

        $hasExistingGoogle = Schema::hasColumn('ea_management_threads', 'idempotency_key')
            && EaManagementThread::query()
                ->production()
                ->where('staff_user_id', $laden->id)
                ->where('idempotency_key', $googleKey)
                ->exists();

        $googleFallback = implode("\n", [
            "Hi {$this->firstName($laden)} — time for our Mon/Thu Google Reviews check-in ({$dateLabel}). Please reply here by {$dueLabel} with:",
            '1. Confirmation that every new Old Airport and Al Wakrah Google review from the last 48 hours has a reply.',
            '2. The exact count of reviews you replied to across both branches.',
            "3. Confirmation that any 1 to 3 star reviews were logged in Complaints for {$oaManager} or {$wkManager}, or confirm zero negative reviews.",
        ]);

        $googleDirective = $hasExistingGoogle
            ? $googleFallback
            : $this->chatService->composeNaturalOpeningMessage(
                staffUser: $laden,
                contextLabel: 'scheduled_google_reviews_checkin',
                facts: [
                    'duty' => 'Mon/Thu Google Business Profile Reviews Check-In',
                    'date_label' => $dateLabel,
                    'branches' => 'Old Airport and Al Wakrah',
                    'branch_managers' => "{$oaManager} (Old Airport) and {$wkManager} (Al Wakrah)",
                    'reply_sla' => '48 hours',
                    'require_numbered_checklist' => true,
                    'checklist_items' => [
                        'Confirm 100% of new Old Airport and Al Wakrah Google reviews from the last 48 hours are replied to',
                        'Exact count of reviews replied to across both branches',
                        "Confirm any 1-3 star reviews were logged in Complaints for {$oaManager} or {$wkManager} (or confirm 0 negative reviews)",
                    ],
                ],
                humanFallback: $googleFallback,
                dueAt: $hardDeadline,
                targetMet: false
            )['text'];

        $res = $this->threadCreator->create(
            staffName: $laden->name,
            title: "Google Reviews Check-In ({$dateLabel}) — Old Airport & Al Wakrah",
            directive: $googleDirective,
            deadlineRaw: '24h',
            categoryRaw: EaManagementThread::CATEGORY_GOOGLE_REVIEWS_CHECKIN,
            priorityRaw: EaManagementThread::PRIORITY_HIGH,
            sourceLabel: "Autonomous Follow-Up ({$googleKey})",
            modelUsed: 'command:ea:autonomous-followup',
            nowQatar: $now,
            idempotencyKey: $googleKey,
            dueAtOverride: $hardDeadline
        );

        if (! empty($res['ok'])) {
            if (! empty($res['skipped_duplicate'])) {
                $summary['skipped_duplicate']++;
                $summary['details'][] = ['check_key' => $googleKey, 'staff' => $laden->name, 'action' => 'skipped_duplicate', 'thread_id' => $res['thread_id'] ?? null];
            } else {
                $summary['opened']++;
                $summary['opened_thread_ids'][] = (int) $res['thread_id'];
                $summary['details'][] = ['check_key' => $googleKey, 'staff' => $laden->name, 'action' => 'opened', 'thread_id' => (int) $res['thread_id']];
            }
        }

        // 2. Active Hiring & Recruitment Check-In (only when recruitment is active in Executive Memory)
        if (Schema::hasTable('ea_executive_memories')) {
            $activeHiring = EaExecutiveMemory::query()
                ->where('is_active', true)
                ->where(function ($q) use ($now) {
                    $q->whereNull('expires_at')->orWhere('expires_at', '>', $now);
                })
                ->get(['subject', 'content', 'category'])
                ->first(function (EaExecutiveMemory $m): bool {
                    $hay = strtolower(trim($m->subject . ' ' . $m->content . ' ' . $m->category));

                    return preg_match('/\b(hiring|hire|recruit|recruitment|interview|candidate|shortlist|vacancy|job post)\b/i', $hay) === 1;
                });

            if ($activeHiring) {
                $weekKey = $now->format('o-\WW');
                $recKey = self::KEY_LADEN_RECRUITMENT_PREFIX . $weekKey;
                $summary['checks_evaluated']++;

                $hasExistingRec = Schema::hasColumn('ea_management_threads', 'idempotency_key')
                    && EaManagementThread::query()
                        ->production()
                        ->where('staff_user_id', $laden->id)
                        ->where('idempotency_key', $recKey)
                        ->exists();

                $recFallback = "Hi {$this->firstName($laden)} — quick check-in on our active hiring for {$activeHiring->subject}. By {$dueLabel}, let me know where the job posts stand, how many strong CVs you've shortlisted, and which interviews or trials are booked with Afnan or Sundus.";

                $recDirective = $hasExistingRec
                    ? $recFallback
                    : $this->chatService->composeNaturalOpeningMessage(
                        staffUser: $laden,
                        contextLabel: 'scheduled_hiring_recruitment_checkin',
                        facts: [
                            'duty' => 'Active Hiring & Recruitment Pipeline Check-In',
                            'active_role' => $activeHiring->subject,
                            'owners_for_interviews' => 'Afnan or Sundus',
                            'update_needed' => 'Job post status, CVs filtered & shortlisted count, and interviews or trial runs scheduled',
                        ],
                        humanFallback: $recFallback,
                        dueAt: $hardDeadline,
                        targetMet: false
                    )['text'];

                $recRes = $this->threadCreator->create(
                    staffName: $laden->name,
                    title: "Hiring & Recruitment Pipeline Check-In ({$weekKey})",
                    directive: $recDirective,
                    deadlineRaw: '24h',
                    categoryRaw: EaManagementThread::CATEGORY_OPS_TASK,
                    priorityRaw: EaManagementThread::PRIORITY_NORMAL,
                    sourceLabel: "Autonomous Follow-Up ({$recKey})",
                    modelUsed: 'command:ea:autonomous-followup',
                    nowQatar: $now,
                    idempotencyKey: $recKey,
                    dueAtOverride: $hardDeadline
                );

                if (! empty($recRes['ok'])) {
                    if (! empty($recRes['skipped_duplicate'])) {
                        $summary['skipped_duplicate']++;
                    } else {
                        $summary['opened']++;
                        $summary['opened_thread_ids'][] = (int) $recRes['thread_id'];
                    }
                }
            }
        }
    }

    // =========================================================================
    // RECONCILIATION ENGINE (DEDUPLICATION, SINGLE PAST-SLA NUDGE, AUTO-RESOLVE)
    // =========================================================================

    /**
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $result
     */
    protected function applyLiveCheckResult(
        array &$summary,
        User $staffUser,
        array $result,
        Carbon $now
    ): void {
        $checkKey = (string) ($result['check_key'] ?? '');
        if ($checkKey === '') {
            return;
        }

        $summary['checks_evaluated']++;
        $unmet = (bool) ($result['unmet'] ?? false);

        $openThreads = EaManagementThread::query()
            ->production()
            ->where('staff_user_id', $staffUser->id)
            ->where('idempotency_key', $checkKey)
            ->where('status', '!=', EaManagementThread::STATUS_RESOLVED)
            ->with('messages')
            ->orderByDesc('id')
            ->get();

        // ---------------------------------------------------------------------
        // CASE A: Live CRM check is now SATISFIED -> Auto-Resolve open threads!
        // ---------------------------------------------------------------------
        if (! $unmet) {
            if ($openThreads->isEmpty()) {
                return;
            }

            $resolvedNote = (string) ($result['resolved_note']
                ?? 'Verified live in CRM: underlying requirement is now satisfied. Marking this thread Resolved automatically.');

            foreach ($openThreads as $thread) {
                $thread->forceFill([
                    'status' => EaManagementThread::STATUS_RESOLVED,
                    'last_ea_message_at' => $now,
                ])->save();

                EaManagementMessage::create([
                    'thread_id' => $thread->id,
                    'sender_type' => EaManagementMessage::SENDER_EA,
                    'sender_user_id' => null,
                    'body' => $resolvedNote,
                    'metadata' => [
                        'autonomous_followup' => true,
                        'autonomous_check_key' => $checkKey,
                        'autonomous_auto_resolved' => true,
                        'guardrail_triggered' => 'autonomous_crm_verified',
                        'sent_at_ast' => $now->format('H:i') . ' AST',
                    ],
                ]);

                $summary['auto_resolved']++;
                $summary['resolved_thread_ids'][] = (int) $thread->id;
                $summary['details'][] = [
                    'check_key' => $checkKey,
                    'staff' => $staffUser->name,
                    'action' => 'auto_resolved',
                    'thread_id' => (int) $thread->id,
                ];
            }

            return;
        }

        // ---------------------------------------------------------------------
        // CASE B: Live CRM check is UNMET and an open thread ALREADY exists
        //         -> Deduplicate strictly; append at most ONE polite past-SLA nudge
        // ---------------------------------------------------------------------
        if ($openThreads->isNotEmpty()) {
            /** @var EaManagementThread $existing */
            $existing = $openThreads->first();

            $alreadyNudged = $existing->messages->contains(function (EaManagementMessage $m): bool {
                return is_array($m->metadata) && ! empty($m->metadata['autonomous_past_sla_nudge']);
            });

            if ($existing->isEffectivelyEscalated($now) && ! $alreadyNudged) {
                $nudgeBody = (string) ($result['nudge_body']
                    ?? "Quick follow-up past deadline — this item is still showing open in live CRM. Please resolve it and update this thread.");

                EaManagementMessage::create([
                    'thread_id' => $existing->id,
                    'sender_type' => EaManagementMessage::SENDER_EA,
                    'sender_user_id' => null,
                    'body' => $nudgeBody,
                    'metadata' => [
                        'autonomous_followup' => true,
                        'autonomous_check_key' => $checkKey,
                        'autonomous_past_sla_nudge' => true,
                        'guardrail_triggered' => 'autonomous_past_sla_nudge',
                        'remaining_count' => (int) ($result['remaining_count'] ?? 1),
                        'sent_at_ast' => $now->format('H:i') . ' AST',
                    ],
                ]);

                $existing->forceFill(['last_ea_message_at' => $now])->save();

                $summary['nudged']++;
                $summary['nudged_thread_ids'][] = (int) $existing->id;
                $summary['details'][] = [
                    'check_key' => $checkKey,
                    'staff' => $staffUser->name,
                    'action' => 'nudged_past_sla',
                    'thread_id' => (int) $existing->id,
                ];

                return;
            }

            $summary['skipped_duplicate']++;
            $summary['details'][] = [
                'check_key' => $checkKey,
                'staff' => $staffUser->name,
                'action' => 'skipped_duplicate',
                'thread_id' => (int) $existing->id,
            ];

            return;
        }

        // ---------------------------------------------------------------------
        // CASE C: Live CRM check is UNMET and NO open thread exists -> Open thread!
        // ---------------------------------------------------------------------
        $dueAt = $result['due_at'] instanceof Carbon
            ? $result['due_at']->copy()->timezone(OpsAuditService::TIMEZONE)
            : $this->chatService->computeRealisticFutureDueAt($now, 2, true);

        $telemetry = $this->chatService->buildRoleScopedTelemetry($staffUser, $now);

        $threadAttributes = [
            'staff_user_id' => $staffUser->id,
            'category' => (string) ($result['category'] ?? EaManagementThread::CATEGORY_SLA_BREACH),
            'title' => Str::limit((string) ($result['title'] ?? 'Operational Follow-Up'), 195, ''),
            'status' => EaManagementThread::STATUS_ACTION_REQUIRED,
            'priority' => (string) ($result['priority'] ?? EaManagementThread::PRIORITY_HIGH),
            'related_task_id' => null,
            'due_at' => $dueAt,
            'last_ea_message_at' => $now,
            'is_test' => false,
        ];
        if (Schema::hasColumn('ea_management_threads', 'idempotency_key')) {
            $threadAttributes['idempotency_key'] = $checkKey;
        }

        $thread = EaManagementThread::create($threadAttributes);

        $composedOpening = $this->chatService->composeNaturalOpeningMessage(
            staffUser: $staffUser,
            contextLabel: (string) ($result['opening_context'] ?? $checkKey),
            facts: (array) ($result['opening_facts'] ?? [
                'check_key' => $checkKey,
                'title' => (string) ($result['title'] ?? ''),
                'remaining_count' => (int) ($result['remaining_count'] ?? 1),
                'detail' => (string) ($result['remaining_summary'] ?? ''),
            ]),
            humanFallback: (string) ($result['opening_body'] ?? ''),
            dueAt: $dueAt,
            targetMet: false
        );

        EaManagementMessage::create([
            'thread_id' => $thread->id,
            'sender_type' => EaManagementMessage::SENDER_EA,
            'sender_user_id' => null,
            'body' => $composedOpening['text'],
            'metadata' => [
                'autonomous_followup' => true,
                'autonomous_check_key' => $checkKey,
                'opening_model_used' => $composedOpening['model_used'],
                'opening_ai_generated' => $composedOpening['ai_generated'],
                'remaining_count' => (int) ($result['remaining_count'] ?? 1),
                'role_scope' => $telemetry['scope_boundary'] ?? '',
                'telemetry_snapshot' => $telemetry['metrics'] ?? [],
                'db_verification' => [
                    'checked' => true,
                    'verified' => false,
                    'status_label' => 'Gap Still Open',
                    'remaining_count' => (int) ($result['remaining_count'] ?? 1),
                    'detail' => (string) ($result['remaining_summary'] ?? ''),
                    'checked_at' => $now->format('H:i') . ' AST',
                ],
                'guardrail_triggered' => 'autonomous_followup_opened',
                'escalation_triggered' => false,
                'sent_at_ast' => $now->format('H:i') . ' AST',
            ],
        ]);

        $summary['opened']++;
        $summary['opened_thread_ids'][] = (int) $thread->id;
        $summary['details'][] = [
            'check_key' => $checkKey,
            'staff' => $staffUser->name,
            'action' => 'opened',
            'thread_id' => (int) $thread->id,
        ];
    }

    // =========================================================================
    // HELPERS
    // =========================================================================

    /**
     * @return array{check_key: string, unmet: false, remaining_count: int, resolved_note: string}
     */
    protected function satisfiedResult(string $checkKey, string $resolvedNote): array
    {
        return [
            'check_key' => $checkKey,
            'unmet' => false,
            'remaining_count' => 0,
            'resolved_note' => $resolvedNote,
        ];
    }

    protected function inferCheckpoint(Carbon $now): string
    {
        $h = (int) $now->hour;
        if ($h < 12) {
            return 'morning';
        }
        if ($h < 16) {
            return 'midday';
        }

        return 'evening';
    }

    protected function firstName(User $user): string
    {
        return explode(' ', trim((string) $user->name))[0] ?: (string) $user->name;
    }

    /**
     * Join chat team first names in plain English (`Areeba and Zoya` or `Areeba, Nadia, and Zoya`).
     *
     * @param  Collection<int, User>  $users
     */
    protected function formatTeamNamesNaturally(Collection $users): string
    {
        $names = $users->map(fn (User $u) => $this->firstName($u))->filter()->unique()->values()->all();
        if (empty($names)) {
            return 'Areeba and Zoya';
        }
        if (count($names) === 1) {
            return $names[0];
        }
        if (count($names) === 2) {
            return "{$names[0]} and {$names[1]}";
        }
        $last = array_pop($names);

        return implode(', ', $names) . ', and ' . $last;
    }

    /**
     * @param  list<array<string, mixed>>  $crmUsers
     * @param  Collection<int, User>  $usersById
     */
    protected function resolveSalesCoordinatorUser(array $crmUsers, Collection $usersById): ?User
    {
        foreach ($crmUsers as $u) {
            if (in_array('sales_coordinator', (array) ($u['roles'] ?? []), true)) {
                $user = $usersById->get($u['user_id']);
                if ($user) {
                    return $user;
                }
            }
        }

        foreach ($crmUsers as $u) {
            if (stripos((string) ($u['name'] ?? ''), 'laden') !== false) {
                $user = $usersById->get($u['user_id']);
                if ($user) {
                    return $user;
                }
            }
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $crmUsers
     * @param  Collection<int, User>  $usersById
     */
    protected function resolveBranchManagerUser(array $crmUsers, Collection $usersById, string $branchKey): ?User
    {
        $expectedKey = $branchKey === 'wakrah' ? 'al_wakrah' : 'old_airport';

        foreach ($crmUsers as $u) {
            $roles = (array) ($u['roles'] ?? []);
            if (! in_array('salon_manager', $roles, true) && ! in_array('manager', $roles, true)) {
                continue;
            }
            $uBranch = (string) ($u['branch_key'] ?? '');
            if ($uBranch === $expectedKey || $uBranch === $branchKey) {
                $user = $usersById->get($u['user_id']);
                if ($user) {
                    return $user;
                }
            }
        }

        // Secondary fallback by manager name/default branch when no staff branch link is populated yet
        foreach ($crmUsers as $u) {
            $roles = (array) ($u['roles'] ?? []);
            if (! in_array('salon_manager', $roles, true) && ! in_array('manager', $roles, true)) {
                continue;
            }
            $user = $usersById->get($u['user_id']);
            if ($user && KpiStaffEvaluation::defaultBranchFor($user) === $branchKey) {
                return $user;
            }
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $crmUsers
     * @param  Collection<int, User>  $usersById
     * @return Collection<int, User>
     */
    protected function resolveChatAgentUsers(array $crmUsers, Collection $usersById): Collection
    {
        return collect($crmUsers)
            ->filter(fn (array $u) => in_array('agent', (array) ($u['roles'] ?? []), true))
            ->map(fn (array $u) => $usersById->get($u['user_id']))
            ->filter()
            ->unique('id')
            ->values();
    }

    /**
     * @param  list<array<string, mixed>>  $crmUsers
     * @param  Collection<int, User>  $usersById
     * @return Collection<int, User>
     */
    protected function resolveSocialMediaAgentUsers(array $crmUsers, Collection $usersById): Collection
    {
        return collect($crmUsers)
            ->filter(fn (array $u) => in_array('social_media_agent', (array) ($u['roles'] ?? []), true))
            ->map(fn (array $u) => $usersById->get($u['user_id']))
            ->filter()
            ->unique('id')
            ->values();
    }
}
