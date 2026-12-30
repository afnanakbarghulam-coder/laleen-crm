<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdLeadEntry;
use App\Models\AiEaLog;
use App\Models\Appointment;
use App\Models\BranchEvaluation;
use App\Models\EaManagementThread;
use App\Models\KpiChatEvaluation;
use App\Models\KpiStaffEvaluation;
use App\Models\Lead;
use App\Models\LegalTask;
use App\Models\MonthlyReelItem;
use App\Models\MonthlyStorySlot;
use App\Models\StaffComplaint;
use App\Models\User;
use App\Services\Ea\EaManagementThreadCreator;
use App\Services\Ea\EaRosterAndKpiTelemetryService;
use App\Services\Ea\GeminiLiveVoiceService;
use App\Services\GeminiEaService;
use App\Services\OpsAuditService;
use App\Support\ContentCalendarBrand;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Live CRM Tool Endpoints for the MeetStream.ai MIA Realtime Voice Agent (`/api/ea/tools/*`).
 *
 * Secured by static Bearer token (`MEETSTREAM_TOOLS_TOKEN` via `config('services.meetstream.tools_token')`).
 * Strictly grounded in real Laleen-CRM tables with zero fabricated numbers and zero salary/PIN leakage.
 */
class MeetStreamToolController extends Controller
{
    public function __construct(
        private readonly GeminiLiveVoiceService $liveVoiceService,
        private readonly GeminiEaService $geminiEa
    ) {
    }

    /**
     * Validate static Bearer token (`Authorization: Bearer <MEETSTREAM_TOOLS_TOKEN>`).
     * Fail-closed: returns 401 if token is unconfigured on the server OR missing/mismatched.
     */
    protected function authorizeBearerToken(Request $request): ?JsonResponse
    {
        $expected = trim((string) config('services.meetstream.tools_token', ''));
        $provided = trim((string) $request->bearerToken());

        if ($expected === '' || $provided === '' || ! hash_equals($expected, $provided)) {
            return response()->json([
                'ok' => false,
                'error' => 'Unauthorized: missing or invalid MeetStream tools Bearer token.',
            ], 401);
        }

        return null;
    }

    /**
     * Tool 1: `POST /api/ea/tools/branch-snapshot` (`get_branch_snapshot`)
     *
     * Optional `branch` (`old_airport`, `al_wakrah`, or `all`) and `date` (`YYYY-MM-DD`, defaults to today AST).
     * Returns bookings count, booked/paid revenue (QAR), paid count, and cancellations/no-shows.
     */
    public function branchSnapshot(Request $request): JsonResponse
    {
        if ($unauth = $this->authorizeBearerToken($request)) {
            return $unauth;
        }

        $branchFilter = $this->normalizeBranchFilter((string) $request->input('branch', 'all'));
        $rawDate = trim((string) $request->input('date', ''));

        try {
            $targetDate = $rawDate !== ''
                ? Carbon::parse($rawDate, OpsAuditService::TIMEZONE)->startOfDay()
                : now(OpsAuditService::TIMEZONE)->startOfDay();
        } catch (Throwable) {
            return response()->json([
                'ok' => false,
                'error' => 'Invalid date format. Expected YYYY-MM-DD.',
            ], 422);
        }

        $dateStr = $targetDate->toDateString();
        $managers = app(EaRosterAndKpiTelemetryService::class)->activeBranchManagers($targetDate);

        $branches = [
            'old_airport' => [
                'branch' => 'old_airport',
                'branch_label' => 'Old Airport',
                'manager' => $managers['old_airport'],
                'bookings_count' => 0,
                'revenue_qar' => 0.0,
                'paid_revenue_qar' => 0.0,
                'unpaid_revenue_qar' => 0.0,
                'paid_count' => 0,
                'unpaid_count' => 0,
                'cancellations_count' => 0,
                'no_shows_count' => 0,
                'cancellations_or_no_shows' => 0,
            ],
            'al_wakrah' => [
                'branch' => 'al_wakrah',
                'branch_label' => 'Al Wakrah',
                'manager' => $managers['al_wakrah'],
                'bookings_count' => 0,
                'revenue_qar' => 0.0,
                'paid_revenue_qar' => 0.0,
                'unpaid_revenue_qar' => 0.0,
                'paid_count' => 0,
                'unpaid_count' => 0,
                'cancellations_count' => 0,
                'no_shows_count' => 0,
                'cancellations_or_no_shows' => 0,
            ],
        ];

        if (Schema::hasTable('appointments')) {
            $appts = Appointment::query()
                ->where(function ($q) use ($dateStr) {
                    $q->whereDate('booking_date', $dateStr)
                        ->orWhereDate('appointment_datetime', $dateStr);
                })
                ->get(['id', 'branch', 'status', 'price', 'paid_at']);

            foreach ($appts as $ap) {
                $key = $this->canonicalBranchKey($ap->branch);
                $status = strtolower(trim((string) ($ap->status ?? '')));
                $price = round(max(0.0, (float) ($ap->price ?? 0)), 2);

                if ($status === 'cancelled') {
                    $branches[$key]['cancellations_count']++;
                    $branches[$key]['cancellations_or_no_shows']++;
                    continue;
                }
                if ($status === 'no_show') {
                    $branches[$key]['no_shows_count']++;
                    $branches[$key]['cancellations_or_no_shows']++;
                    continue;
                }

                $branches[$key]['bookings_count']++;
                $branches[$key]['revenue_qar'] = round($branches[$key]['revenue_qar'] + $price, 2);

                if ($ap->paid_at !== null || in_array($status, ['paid', 'completed'], true)) {
                    $branches[$key]['paid_count']++;
                    $branches[$key]['paid_revenue_qar'] = round($branches[$key]['paid_revenue_qar'] + $price, 2);
                } else {
                    $branches[$key]['unpaid_count']++;
                    $branches[$key]['unpaid_revenue_qar'] = round($branches[$key]['unpaid_revenue_qar'] + $price, 2);
                }
            }
        }

        $selected = $branchFilter === 'all'
            ? $branches
            : [$branchFilter => $branches[$branchFilter]];

        $totals = [
            'bookings_count' => 0,
            'revenue_qar' => 0.0,
            'paid_revenue_qar' => 0.0,
            'unpaid_revenue_qar' => 0.0,
            'paid_count' => 0,
            'unpaid_count' => 0,
            'cancellations_or_no_shows' => 0,
        ];
        $diagnostics = [];

        foreach ($selected as $b) {
            $totals['bookings_count'] += $b['bookings_count'];
            $totals['revenue_qar'] = round($totals['revenue_qar'] + $b['revenue_qar'], 2);
            $totals['paid_revenue_qar'] = round($totals['paid_revenue_qar'] + $b['paid_revenue_qar'], 2);
            $totals['unpaid_revenue_qar'] = round($totals['unpaid_revenue_qar'] + $b['unpaid_revenue_qar'], 2);
            $totals['paid_count'] += $b['paid_count'];
            $totals['unpaid_count'] += $b['unpaid_count'];
            $totals['cancellations_or_no_shows'] += $b['cancellations_or_no_shows'];

            if ($b['bookings_count'] > 0 && $b['paid_count'] === 0) {
                $diagnostics[] = "{$b['branch_label']} ({$b['manager']}) has {$b['bookings_count']} bookings with 0 paid logged — likely front desk missed POS checkout logging, not zero revenue.";
            }
        }

        return response()->json([
            'ok' => true,
            'tool' => 'get_branch_snapshot',
            'date' => $dateStr,
            'timezone' => OpsAuditService::TIMEZONE,
            'branch_filter' => $branchFilter,
            'branches' => $selected,
            'totals' => $totals,
            'diagnostics' => $diagnostics,
        ]);
    }

    /**
     * Tool 2: `POST /api/ea/tools/overdue-leads` (`get_overdue_leads`)
     *
     * Optional `branch`, `agent`, and `include_phone` (default false).
     * Returns exact count of overdue leads, breakdown by branch & agent, and top 5 oldest summaries.
     */
    public function overdueLeads(Request $request): JsonResponse
    {
        if ($unauth = $this->authorizeBearerToken($request)) {
            return $unauth;
        }

        $rawBranch = trim((string) $request->input('branch', ''));
        $branchFilter = $rawBranch !== '' ? $this->normalizeBranchFilter($rawBranch) : 'all';
        $agentFilter = strtolower(trim((string) $request->input('agent', '')));
        $includePhone = filter_var($request->input('include_phone', false), FILTER_VALIDATE_BOOLEAN);

        $todayStart = now(OpsAuditService::TIMEZONE)->startOfDay();
        $byBranch = [];
        $byAgent = [];
        $topOldest = [];
        $overdueCount = 0;

        if (Schema::hasTable('leads')) {
            $rows = Lead::query()
                ->with(['agent:id,name', 'customer:id,name'])
                ->overdue($todayStart)
                ->orderBy('next_followup_date')
                ->orderBy('id')
                ->get();

            foreach ($rows as $lead) {
                $leadBranchKey = $this->canonicalBranchKeyNullable($lead->branch);
                $agentName = trim((string) ($lead->agent?->name ?: 'Unassigned'));

                if ($branchFilter !== 'all' && $leadBranchKey !== $branchFilter) {
                    continue;
                }
                if ($agentFilter !== '' && ! str_contains(strtolower($agentName), $agentFilter)) {
                    continue;
                }

                $overdueCount++;
                $byBranch[$leadBranchKey] = ($byBranch[$leadBranchKey] ?? 0) + 1;
                $byAgent[$agentName] = ($byAgent[$agentName] ?? 0) + 1;

                if (count($topOldest) < 5) {
                    $followupCarbon = $lead->next_followup_date
                        ? Carbon::parse($lead->next_followup_date, OpsAuditService::TIMEZONE)->startOfDay()
                        : null;
                    $daysOverdue = $followupCarbon ? max(1, (int) $followupCarbon->diffInDays($todayStart)) : null;

                    $entry = [
                        'id' => (int) $lead->id,
                        'client_name' => trim((string) ($lead->customer?->name ?: 'Unnamed Client')),
                        'branch' => $leadBranchKey,
                        'agent' => $agentName,
                        'followup_date' => $followupCarbon?->toDateString(),
                        'days_overdue' => $daysOverdue,
                        'category' => (string) ($lead->category ?: 'inquiry'),
                        'status' => (string) ($lead->needful_done ?: 'pending'),
                    ];
                    if ($includePhone) {
                        $entry['phone'] = (string) ($lead->phone ?? '');
                    }
                    $topOldest[] = $entry;
                }
            }
        }

        return response()->json([
            'ok' => true,
            'tool' => 'get_overdue_leads',
            'as_of_date' => $todayStart->toDateString(),
            'filters' => [
                'branch' => $branchFilter,
                'agent' => $agentFilter !== '' ? $agentFilter : 'all',
            ],
            'overdue_count' => $overdueCount,
            'by_branch' => $byBranch,
            'by_agent' => $byAgent,
            'top_oldest' => $topOldest,
        ]);
    }

    /**
     * Tool 3: `POST /api/ea/tools/staff-kpi` (`get_staff_kpi`)
     *
     * Accepts `staff_name` (e.g. Afnan, Ahana, Rhea, Laden, Zoya, Areeba, Ayan) and `period` (`today`, `7d`, `30d`; default `7d`).
     * Queries real CRM activity + monthly KPI scorecard without fabricating missing numbers or leaking salary/PIN data.
     */
    public function staffKpi(Request $request): JsonResponse
    {
        if ($unauth = $this->authorizeBearerToken($request)) {
            return $unauth;
        }

        $staffName = trim((string) $request->input('staff_name', ''));
        if ($staffName === '') {
            return response()->json([
                'ok' => false,
                'error' => 'staff_name is required (e.g. Afnan, Ahana, Rhea, Laden, Zoya, Areeba, Ayan).',
            ], 422);
        }

        $rawPeriod = strtolower(trim((string) $request->input('period', '7d')));
        $period = in_array($rawPeriod, ['today', '7d', '30d'], true) ? $rawPeriod : '7d';

        $now = now(OpsAuditService::TIMEZONE);
        $windowEnd = $now->copy()->endOfDay();
        $windowStart = match ($period) {
            'today' => $now->copy()->startOfDay(),
            '30d' => $now->copy()->subDays(29)->startOfDay(),
            default => $now->copy()->subDays(6)->startOfDay(),
        };

        $needle = strtolower($staffName);
        $rosterService = app(EaRosterAndKpiTelemetryService::class);
        $dbMember = $rosterService->findActiveMember($staffName, $now);

        // 1. Reuse dynamic PII-scrubbed monthly KPI scorecard + role KPI structure
        $voiceKpiRes = $this->liveVoiceService->executeTool('get_staff_kpi_status', ['staff_name' => $staffName]);
        $matchedScorecards = array_values((array) ($voiceKpiRes['staff_kpis'] ?? []));

        // 2. Compute exact period activity directly from real CRM tables using live DB roles & branch
        $periodMetrics = $this->computeRealPeriodMetricsForStaff($staffName, $needle, $windowStart, $windowEnd, $dbMember);

        $hasActivityRecords = (bool) ($periodMetrics['has_records'] ?? false);
        $hasScorecardData = ! empty($matchedScorecards)
            && collect($matchedScorecards)->contains(fn ($sc) => ! empty($sc['kpi']));

        $hasRecords = $hasActivityRecords || $hasScorecardData;

        $kpiStructures = $dbMember['kpi_structures']
            ?? ($matchedScorecards[0]['kpi_structure'] ?? []);

        return response()->json([
            'ok' => true,
            'tool' => 'get_staff_kpi',
            'staff_name' => $dbMember['name'] ?? $staffName,
            'period' => $period,
            'window' => [
                'from' => $windowStart->toDateString(),
                'to' => $windowEnd->toDateString(),
                'timezone' => OpsAuditService::TIMEZONE,
            ],
            'member_profile' => $dbMember ? [
                'name' => $dbMember['name'],
                'roles' => $dbMember['role_labels'],
                'branch' => $dbMember['branch_label'],
                'responsibilities' => $dbMember['responsibilities'],
            ] : null,
            'kpi_structure' => $kpiStructures,
            'has_records' => $hasRecords,
            'status_note' => $hasActivityRecords
                ? 'Live CRM activity loaded.'
                : 'no records logged for this period',
            'period_metrics' => $periodMetrics['metrics'],
            'monthly_scorecard' => $matchedScorecards,
        ]);
    }

    /**
     * Tool 4: `POST /api/ea/tools/create-ops-task` (`create_ops_task`)
     *
     * Accepts `title`, `owner` (staff name), `deadline`, and optional `branch` / `notes` / `priority`.
     * Creates a real Ops Tracker task (`ops_action_items`) and returns `{ok, task_id, summary}`.
     */
    /**
     * Tool 4: `POST /api/ea/tools/create-ops-task` (`create_ops_task` -> CRM `EA Management` Inbox)
     *
     * Opens a real tracked `EaManagementThread` in the staff member's CRM EA Management Inbox
     * (replacing legacy Ops Tracker) and returns `{ok, thread_id, task_id, summary}`.
     */
    public function createOpsTask(Request $request): JsonResponse
    {
        if ($unauth = $this->authorizeBearerToken($request)) {
            return $unauth;
        }

        $title = trim((string) $request->input('title', ''));
        $owner = trim((string) $request->input('owner', ''));
        $deadlineRaw = trim((string) $request->input('deadline', ''));
        $branchRaw = trim((string) $request->input('branch', ''));
        $notesRaw = trim((string) $request->input('notes', ''));
        $priorityRaw = strtolower(trim((string) $request->input('priority', 'high')));

        if ($title === '' || $owner === '' || $deadlineRaw === '') {
            return response()->json([
                'ok' => false,
                'error' => 'title, owner, and deadline are required.',
            ], 422);
        }

        $directiveParts = [];
        if ($notesRaw !== '') {
            $directiveParts[] = $notesRaw;
        }
        if ($branchRaw !== '') {
            $directiveParts[] = "Branch/Scope: {$branchRaw}.";
        }
        $directive = implode(' ', $directiveParts);

        $mappedPriority = in_array($priorityRaw, ['urgent', 'critical'], true)
            ? EaManagementThread::PRIORITY_CRITICAL
            : ($priorityRaw === 'normal' ? EaManagementThread::PRIORITY_NORMAL : EaManagementThread::PRIORITY_HIGH);

        $result = app(EaManagementThreadCreator::class)->create(
            staffName: $owner,
            title: $title,
            directive: $directive,
            deadlineRaw: $deadlineRaw,
            categoryRaw: EaManagementThread::CATEGORY_OPS_TASK,
            priorityRaw: $mappedPriority,
            sourceLabel: 'MeetStream MIA Voice Agent',
            modelUsed: 'meetstream:mia-tool-create-ea-thread'
        );

        if (empty($result['ok'])) {
            return response()->json($result, 500);
        }

        // Preserve `task_id` alias alongside `thread_id` for existing MeetStream tool prompt contracts.
        $result['task_id'] = $result['thread_id'];

        return response()->json($result);
    }

    /**
     * Compute real CRM period metrics dynamically based on the member's live DB roles and branch,
     * with safe fallback for canonical names in minimal unseeded test environments.
     *
     * @param  array<string, mixed>|null  $dbMember
     * @return array{has_records: bool, metrics: array<string, mixed>}
     */
    protected function computeRealPeriodMetricsForStaff(
        string $staffName,
        string $needle,
        Carbon $windowStart,
        Carbon $windowEnd,
        ?array $dbMember = null
    ): array {
        $startDate = $windowStart->toDateString();
        $endDate = $windowEnd->toDateString();
        $metrics = [];
        $recordCount = 0;

        $roles = (array) ($dbMember['roles'] ?? []);
        $branchKeyFromDb = (string) ($dbMember['branch_key'] ?? '');
        $memberUserId = $dbMember['user_id'] ?? null;
        $memberStaffId = $dbMember['staff_id'] ?? null;

        // Infer roles only if no active DB user/staff record exists (e.g. minimal unit-test DB)
        $isBranchManager = in_array('salon_manager', $roles, true)
            || in_array('manager', $roles, true)
            || (empty($roles) && (str_contains($needle, 'ahana') || str_contains($needle, 'rhea')));
        $isChatAgent = in_array('agent', $roles, true)
            || (empty($roles) && (str_contains($needle, 'zoya') || str_contains($needle, 'areeba')));
        $isCoordinator = in_array('sales_coordinator', $roles, true)
            || (empty($roles) && str_contains($needle, 'laden'));
        $isPaidAds = in_array('marketing_specialist', $roles, true)
            || (empty($roles) && str_contains($needle, 'ayan'));
        $isContentEditor = in_array('social_media_editor', $roles, true)
            || in_array('admin', $roles, true)
            || (empty($roles) && str_contains($needle, 'afnan'));
        $isSalonStaff = in_array('salon_staff', $roles, true) && ! $isBranchManager;
        $isLegalTeam = in_array('legal_team', $roles, true);

        if ($dbMember) {
            $metrics['role'] = implode(' + ', (array) ($dbMember['role_labels'] ?? []));
            $metrics['branch'] = $branchKeyFromDb !== '' ? $branchKeyFromDb : 'remote';
        }

        // Branch Managers (dynamically scoped to their DB branch)
        if ($isBranchManager) {
            $branchKey = in_array($branchKeyFromDb, ['old_airport', 'al_wakrah'], true)
                ? $branchKeyFromDb
                : (str_contains($needle, 'rhea') ? 'al_wakrah' : 'old_airport');
            $branchLabel = $branchKey === 'al_wakrah' ? 'Al Wakrah' : 'Old Airport';
            $metrics['role'] = $metrics['role'] ?? "{$branchLabel} Branch Manager";
            $metrics['branch'] = $branchKey;

            $bookings = 0;
            $paid = 0;
            $bookedRev = 0.0;
            $paidRev = 0.0;
            if (Schema::hasTable('appointments')) {
                $appts = Appointment::query()
                    ->where(function ($q) use ($startDate, $endDate) {
                        $q->whereBetween('booking_date', [$startDate, $endDate])
                            ->orWhereBetween('appointment_datetime', [$startDate . ' 00:00:00', $endDate . ' 23:59:59']);
                    })
                    ->whereNotIn('status', ['cancelled', 'no_show'])
                    ->get(['branch', 'status', 'price', 'paid_at']);

                foreach ($appts as $ap) {
                    if ($this->canonicalBranchKey($ap->branch) !== $branchKey) {
                        continue;
                    }
                    $bookings++;
                    $price = round(max(0.0, (float) ($ap->price ?? 0)), 2);
                    $bookedRev = round($bookedRev + $price, 2);
                    if ($ap->paid_at !== null || in_array(strtolower((string) $ap->status), ['paid', 'completed'], true)) {
                        $paid++;
                        $paidRev = round($paidRev + $price, 2);
                    }
                }
            }

            $branchEvals = 0;
            if (Schema::hasTable('branch_evaluations')) {
                $branchEvals = BranchEvaluation::query()
                    ->whereBetween('created_at', [$windowStart, $windowEnd])
                    ->get(['branch'])
                    ->filter(fn ($e) => $this->canonicalBranchKey($e->branch) === $branchKey)
                    ->count();
            }

            $staffEvals = 0;
            if (Schema::hasTable('kpi_staff_evaluations')) {
                $staffEvals = KpiStaffEvaluation::query()
                    ->whereBetween('created_at', [$windowStart, $windowEnd])
                    ->count();
            }

            $openComplaints = 0;
            if (Schema::hasTable('staff_complaints')) {
                $openComplaints = StaffComplaint::query()
                    ->whereNull('resolved_at')
                    ->get(['branch'])
                    ->filter(fn ($c) => $this->canonicalBranchKey($c->branch ?? '') === $branchKey)
                    ->count();
            }

            $metrics['branch_bookings'] = $bookings;
            $metrics['branch_paid_bookings'] = $paid;
            $metrics['branch_unpaid_bookings'] = max(0, $bookings - $paid);
            $metrics['branch_booked_revenue_qar'] = $bookedRev;
            $metrics['branch_paid_revenue_qar'] = $paidRev;
            $metrics['branch_evaluations_logged'] = $branchEvals;
            $metrics['staff_evaluations_logged_crm'] = $staffEvals;
            $metrics['open_branch_complaints'] = $openComplaints;
            $recordCount += $bookings + $branchEvals + $openComplaints;
        }

        // Chat Support Agents (dynamically matched by user_id and name to handle multi-account/test aliases cleanly)
        if ($isChatAgent) {
            $metrics['role'] = $metrics['role'] ?? 'Chat Agent';
            $userIds = Schema::hasTable('users')
                ? User::query()->whereRaw('LOWER(name) LIKE ?', ["%{$needle}%"])->pluck('id')->map(fn ($id) => (int) $id)->all()
                : [];
            if ($memberUserId && ! in_array((int) $memberUserId, $userIds, true)) {
                $userIds[] = (int) $memberUserId;
            }

            $bookings = 0;
            $bookedRev = 0.0;
            if (Schema::hasTable('appointments') && ! empty($userIds)) {
                $appts = Appointment::query()
                    ->whereIn('booking_agent_id', $userIds)
                    ->whereBetween('created_at', [$windowStart, $windowEnd])
                    ->whereNotIn('status', ['cancelled', 'no_show'])
                    ->get(['price']);
                $bookings = $appts->count();
                $bookedRev = round((float) $appts->sum('price'), 2);
            }

            $overdueLeads = 0;
            $openLeads = 0;
            $bookedLeads = 0;
            if (Schema::hasTable('leads') && ! empty($userIds)) {
                $openLeads = Lead::query()->whereIn('assigned_agent_id', $userIds)->open()->count();
                $overdueLeads = Lead::query()->whereIn('assigned_agent_id', $userIds)->overdue($windowEnd->copy()->startOfDay())->count();
                $bookedLeads = Lead::query()
                    ->whereIn('assigned_agent_id', $userIds)
                    ->where('needful_done', 'booked')
                    ->whereBetween('updated_at', [$windowStart, $windowEnd])
                    ->count();
            }

            $metrics['bookings_created'] = $bookings;
            $metrics['booked_revenue_qar'] = $bookedRev;
            $metrics['open_leads_assigned'] = $openLeads;
            $metrics['overdue_leads_assigned'] = $overdueLeads;
            $metrics['leads_booked_in_period'] = $bookedLeads;
            $recordCount += $bookings + $openLeads + $bookedLeads;
        }

        // Sales & Chat Coordinator / Google Reviews (4 active 25% KPI pillars: Bookings, Chat QA, Lead Conversion, Company-Wide Complaints SLA)
        if ($isCoordinator) {
            $metrics['role'] = $metrics['role'] ?? 'Sales Coordinator';
            $complaintsInPeriod = 0;
            $resolvedComplaints = 0;
            if (Schema::hasTable('staff_complaints')) {
                $complaints = StaffComplaint::query()
                    ->whereBetween('created_at', [$windowStart, $windowEnd])
                    ->get(['resolved_at']);
                $complaintsInPeriod = $complaints->count();
                $resolvedComplaints = $complaints->filter(fn ($c) => $c->resolved_at !== null)->count();
            }

            $chatEvalsCount = 0;
            $chatEvalsAvgPct = 0.0;
            if (Schema::hasTable('kpi_chat_evaluations')) {
                $chatEvals = KpiChatEvaluation::query()
                    ->whereDate('evaluation_date', '>=', $startDate)
                    ->whereDate('evaluation_date', '<=', $endDate)
                    ->get(['percentage']);
                $chatEvalsCount = $chatEvals->count();
                $chatEvalsAvgPct = $chatEvalsCount > 0
                    ? round((float) $chatEvals->avg('percentage'), 1)
                    : 0.0;
            }

            $metrics['complaints_logged_in_period'] = $complaintsInPeriod;
            $metrics['complaints_resolved_in_period'] = $resolvedComplaints;
            $metrics['chat_evaluations_count'] = $chatEvalsCount;
            $metrics['chat_evaluations_avg_pct'] = $chatEvalsAvgPct;
            $recordCount += $complaintsInPeriod + $chatEvalsCount;
        }

        // Paid Ads / Marketing Specialist
        if ($isPaidAds) {
            $metrics['role'] = $metrics['role'] ?? 'Marketing Specialist';
            $totalAdLeads = 0;
            $bookedAdLeads = 0;
            $attrRev = 0.0;
            if (Schema::hasTable('ad_lead_entries')) {
                $entries = AdLeadEntry::query()
                    ->whereDate('date', '>=', $startDate)
                    ->whereDate('date', '<=', $endDate)
                    ->get(['status', 'ticket_amount', 'old_airport_amount', 'wakrah_amount']);
                $totalAdLeads = $entries->count();
                foreach ($entries as $e) {
                    if (strtolower((string) $e->status) === 'booked') {
                        $bookedAdLeads++;
                    }
                    if ($e->old_airport_amount !== null || $e->wakrah_amount !== null) {
                        $attrRev += max(0.0, (float) $e->old_airport_amount) + max(0.0, (float) $e->wakrah_amount);
                    } else {
                        $attrRev += max(0.0, (float) ($e->ticket_amount ?? 0));
                    }
                }
            }
            $metrics['ad_leads_total'] = $totalAdLeads;
            $metrics['ad_leads_booked'] = $bookedAdLeads;
            $metrics['ad_conversion_pct'] = $totalAdLeads > 0 ? round(($bookedAdLeads / $totalAdLeads) * 100, 1) : 0.0;
            $metrics['attributed_ad_revenue_qar'] = round($attrRev, 2);
            $recordCount += $totalAdLeads;
        }

        // Social Media Editor / Content Owner — report Laleen Beauty Salon (50%) and Laleen Rituals (50%) separately
        if ($isContentEditor) {
            $metrics['role'] = $metrics['role'] ?? 'Owner & Social Media Editor';
            $byBrand = [];
            $totalDue = 0;
            $totalPub = 0;
            $totalReelsDue = 0;
            $totalReelsPub = 0;
            $totalStoriesDue = 0;
            $totalStoriesPub = 0;

            foreach (\App\Support\ContentCalendarBrand::keys() as $brandKey) {
                $bReelsDue = 0;
                $bReelsPub = 0;
                $bStoriesDue = 0;
                $bStoriesPub = 0;

                if (Schema::hasTable('monthly_reel_items')) {
                    $reels = MonthlyReelItem::query()
                        ->where('brand', $brandKey)
                        ->whereBetween('scheduled_date', [$startDate, $endDate])
                        ->get(['status']);
                    $bReelsDue = $reels->count();
                    $bReelsPub = $reels->where('status', MonthlyReelItem::STATUS_PUBLISHED)->count();
                }

                if (Schema::hasTable('monthly_story_slots')) {
                    $slots = MonthlyStorySlot::query()
                        ->where('brand', $brandKey)
                        ->whereBetween('scheduled_date', [$startDate, $endDate])
                        ->get(['status']);
                    $bStoriesDue = $slots->count();
                    $bStoriesPub = $slots->where('status', MonthlyStorySlot::STATUS_PUBLISHED)->count();
                }

                $bDue = $bReelsDue + $bStoriesDue;
                $bPub = $bReelsPub + $bStoriesPub;
                $bPct = $bDue > 0 ? round(($bPub / $bDue) * 100, 1) : 0.0;

                $byBrand[$brandKey] = [
                    'brand_label' => \App\Support\ContentCalendarBrand::label($brandKey),
                    'weight_pct' => 50,
                    'reels_scheduled' => $bReelsDue,
                    'reels_published' => $bReelsPub,
                    'stories_scheduled' => $bStoriesDue,
                    'stories_published' => $bStoriesPub,
                    'execution_pct' => $bPct,
                ];

                $totalReelsDue += $bReelsDue;
                $totalReelsPub += $bReelsPub;
                $totalStoriesDue += $bStoriesDue;
                $totalStoriesPub += $bStoriesPub;
                $totalDue += $bDue;
                $totalPub += $bPub;
            }

            $metrics['by_brand'] = $byBrand;
            $metrics['laleen_beauty_salon'] = $byBrand[\App\Support\ContentCalendarBrand::SALON] ?? [];
            $metrics['laleen_rituals'] = $byBrand[\App\Support\ContentCalendarBrand::RITUALS] ?? [];
            $metrics['reels_scheduled'] = $totalReelsDue;
            $metrics['reels_published'] = $totalReelsPub;
            $metrics['stories_scheduled'] = $totalStoriesDue;
            $metrics['stories_published'] = $totalStoriesPub;
            $metrics['content_execution_pct'] = $totalDue > 0 ? round(($totalPub / $totalDue) * 100, 1) : 0.0;
            $recordCount += $totalDue;
        }

        // Salon Floor Staff / Stylists (dynamic from `staff` table)
        if ($isSalonStaff && $memberStaffId) {
            $evals = Schema::hasTable('kpi_staff_evaluations')
                ? KpiStaffEvaluation::query()
                    ->where('staff_id', $memberStaffId)
                    ->whereDate('evaluation_date', '>=', $startDate)
                    ->whereDate('evaluation_date', '<=', $endDate)
                    ->get(['overall_average'])
                : collect();

            $appts = Schema::hasTable('appointments')
                ? Appointment::query()
                    ->where('staff_id', $memberStaffId)
                    ->where(function ($q) use ($startDate, $endDate) {
                        $q->whereBetween('booking_date', [$startDate, $endDate])
                            ->orWhereBetween('appointment_datetime', [$startDate . ' 00:00:00', $endDate . ' 23:59:59']);
                    })
                    ->whereNotIn('status', ['cancelled', 'no_show'])
                    ->get(['price'])
                : collect();

            $metrics['stylist_appointments'] = $appts->count();
            $metrics['stylist_service_revenue_qar'] = round((float) $appts->sum('price'), 2);
            $metrics['evaluations_in_period'] = $evals->count();
            $metrics['evaluation_avg'] = $evals->isNotEmpty() ? round((float) $evals->avg('overall_average'), 2) : null;
            $recordCount += $appts->count() + $evals->count();
        }

        // Legal Team
        if ($isLegalTeam && Schema::hasTable('legal_tasks')) {
            $openLegal = LegalTask::query()->where('status', '!=', LegalTask::STATUS_COMPLETED)->count();
            $overdueLegal = LegalTask::query()
                ->where('status', '!=', LegalTask::STATUS_COMPLETED)
                ->whereNotNull('deadline')
                ->whereDate('deadline', '<', $endDate)
                ->count();
            $metrics['legal_tasks_open'] = $openLegal;
            $metrics['legal_tasks_overdue'] = $overdueLegal;
            $recordCount += $openLegal;
        }

        // EA Management Inbox threads owned by this person (single accountability hub)
        $inboxOpen = 0;
        $inboxOverdue = 0;
        $inboxResolvedInPeriod = 0;
        if (Schema::hasTable('ea_management_threads')) {
            $threadQuery = EaManagementThread::query()->production();
            if ($memberUserId) {
                $threadQuery->where('staff_user_id', $memberUserId);
            } else {
                $threadQuery->whereHas('staffUser', fn ($q) => $q->whereRaw('LOWER(name) LIKE ?', ["%{$needle}%"]));
            }

            foreach ($threadQuery->get(['status', 'due_at', 'updated_at']) as $thread) {
                if ($thread->status !== EaManagementThread::STATUS_RESOLVED) {
                    $inboxOpen++;
                    if (
                        $thread->status === EaManagementThread::STATUS_ESCALATED
                        || ($thread->due_at && $thread->due_at->lte($windowEnd))
                    ) {
                        $inboxOverdue++;
                    }
                } elseif ($thread->updated_at && $thread->updated_at->between($windowStart, $windowEnd)) {
                    $inboxResolvedInPeriod++;
                }
            }
        }

        $metrics['ea_inbox_open'] = $inboxOpen;
        $metrics['ea_inbox_overdue'] = $inboxOverdue;
        $metrics['ea_inbox_resolved_in_period'] = $inboxResolvedInPeriod;
        $recordCount += $inboxOpen + $inboxResolvedInPeriod;

        return [
            'has_records' => $recordCount > 0,
            'metrics' => $metrics,
        ];
    }

    protected function normalizeBranchFilter(string $raw): string
    {
        $clean = strtolower(trim($raw));
        if ($clean === '' || $clean === 'all' || $clean === 'both') {
            return 'all';
        }
        if (str_contains($clean, 'wakrah')) {
            return 'al_wakrah';
        }
        if (str_contains($clean, 'airport') || $clean === 'oa') {
            return 'old_airport';
        }

        return 'all';
    }

    protected function canonicalBranchKey(?string $raw): string
    {
        $clean = strtolower(trim((string) $raw));

        return str_contains($clean, 'wakrah') ? 'al_wakrah' : 'old_airport';
    }

    protected function canonicalBranchKeyNullable(?string $raw): string
    {
        $clean = strtolower(trim((string) $raw));
        if ($clean === '') {
            return 'unspecified';
        }
        if (str_contains($clean, 'wakrah')) {
            return 'al_wakrah';
        }
        if (str_contains($clean, 'airport') || $clean === 'oa') {
            return 'old_airport';
        }

        return $clean;
    }

    protected function mapBranchToOpsScope(string $branchRaw, string $owner): string
    {
        $clean = strtolower(trim($branchRaw));
        if (str_contains($clean, 'airport') || $clean === 'oa') {
            return 'Old Airport';
        }
        if (str_contains($clean, 'wakrah')) {
            return 'Al Wakrah';
        }
        if (str_contains($clean, 'ritual')) {
            return 'Laleen Rituals';
        }
        if (str_contains($clean, 'market') || str_contains($clean, 'ad') || str_contains($clean, 'content')) {
            return 'Marketing & Ads';
        }

        // Smart default from owner role when branch is omitted
        $ownerLower = strtolower($owner);
        if (str_contains($ownerLower, 'ahana')) {
            return 'Old Airport';
        }
        if (str_contains($ownerLower, 'rhea')) {
            return 'Al Wakrah';
        }
        if (str_contains($ownerLower, 'ayan') || str_contains($ownerLower, 'laden')) {
            return 'Marketing & Ads';
        }

        return 'CRM & General';
    }

    protected function parseDeadline(string $raw, Carbon $now): Carbon
    {
        $clean = trim($raw);

        // Relative hour shortcuts like "6h", "24h", "48 hours", "in 4 hours"
        if (preg_match('/^(?:in\s+)?(\d{1,3})\s*(?:h|hr|hrs|hour|hours)$/i', $clean, $m)) {
            return $now->copy()->addHours(max(1, (int) $m[1]));
        }
        // Relative day shortcuts like "2d", "3 days", "in 2 days"
        if (preg_match('/^(?:in\s+)?(\d{1,2})\s*(?:d|day|days)$/i', $clean, $m)) {
            return $now->copy()->addDays(max(1, (int) $m[1]))->setTime(18, 0);
        }

        try {
            $parsed = Carbon::parse($clean, OpsAuditService::TIMEZONE);
            // If only a calendar date was passed (midnight), default to 18:00 AST end-of-day
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $clean)) {
                $parsed = $parsed->setTime(18, 0);
            }

            return $parsed;
        } catch (Throwable) {
            return $now->copy()->addHours(48);
        }
    }
}
