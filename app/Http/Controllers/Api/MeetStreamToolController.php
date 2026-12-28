<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdLeadEntry;
use App\Models\AiEaLog;
use App\Models\Appointment;
use App\Models\BranchEvaluation;
use App\Models\KpiStaffEvaluation;
use App\Models\Lead;
use App\Models\MonthlyReelItem;
use App\Models\MonthlyStorySlot;
use App\Models\OpsActionItem;
use App\Models\StaffComplaint;
use App\Models\User;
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
        $branches = [
            'old_airport' => [
                'branch' => 'old_airport',
                'branch_label' => 'Old Airport',
                'manager' => 'Ahana',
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
                'manager' => 'Rhea',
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
     * Accepts `staff_name` (e.g. Ahana, Rhea, Laden, Zoya, Areeba, Sana, Ayan) and `period` (`today`, `7d`, `30d`; default `7d`).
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
                'error' => 'staff_name is required (e.g. Ahana, Rhea, Laden, Zoya, Areeba, Sana, Ayan).',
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

        // 1. Reuse existing PII-scrubbed GeminiLiveVoiceService monthly KPI scorecard query
        $voiceKpiRes = $this->liveVoiceService->executeTool('get_staff_kpi_status', ['staff_name' => $staffName]);
        $matchedScorecards = [];
        foreach ((array) ($voiceKpiRes['staff_kpis'] ?? []) as $row) {
            $hay = strtolower((string) ($row['name'] ?? '') . ' ' . (string) ($row['role'] ?? ''));
            if (str_contains($hay, $needle)) {
                $matchedScorecards[] = $row;
            }
        }

        // 2. Compute exact period activity directly from real CRM tables
        $periodMetrics = $this->computeRealPeriodMetricsForStaff($staffName, $needle, $windowStart, $windowEnd);

        $hasActivityRecords = (bool) ($periodMetrics['has_records'] ?? false);
        $hasScorecardData = ! empty($matchedScorecards)
            && collect($matchedScorecards)->contains(fn ($sc) => ! empty($sc['kpi']));

        $hasRecords = $hasActivityRecords || $hasScorecardData;

        return response()->json([
            'ok' => true,
            'tool' => 'get_staff_kpi',
            'staff_name' => $staffName,
            'period' => $period,
            'window' => [
                'from' => $windowStart->toDateString(),
                'to' => $windowEnd->toDateString(),
                'timezone' => OpsAuditService::TIMEZONE,
            ],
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
        $priorityRaw = strtolower(trim((string) $request->input('priority', 'normal')));

        if ($title === '' || $owner === '' || $deadlineRaw === '') {
            return response()->json([
                'ok' => false,
                'error' => 'title, owner, and deadline are required.',
            ], 422);
        }

        if (! Schema::hasTable('ops_action_items')) {
            return response()->json([
                'ok' => false,
                'error' => 'ops_action_items table is unavailable.',
            ], 500);
        }

        $now = now(OpsAuditService::TIMEZONE);
        $dueAt = $this->parseDeadline($deadlineRaw, $now);
        $slaHours = max(1, (int) ceil($now->diffInMinutes($dueAt, false) / 60));
        if ($dueAt->lte($now)) {
            $slaHours = 24;
        }

        $scope = $this->mapBranchToOpsScope($branchRaw, $owner);
        $priority = $priorityRaw === 'urgent' ? 'urgent' : 'normal';

        // Link matching User ID when present (without failing if external/non-user name)
        $matchedUserIds = [];
        if (Schema::hasTable('users')) {
            $matchedUser = User::query()
                ->whereRaw('LOWER(name) LIKE ?', ['%' . strtolower($owner) . '%'])
                ->orderBy('id')
                ->first(['id']);
            if ($matchedUser) {
                $matchedUserIds[] = (int) $matchedUser->id;
            }
        }

        $notesParts = [];
        if ($notesRaw !== '') {
            $notesParts[] = $notesRaw;
        }
        $notesParts[] = "Deadline requested: {$deadlineRaw} (via MeetStream MIA Voice Agent).";

        $task = OpsActionItem::create([
            'title' => Str::limit($title, 200, ''),
            'notes' => implode(' ', $notesParts),
            'scope' => $scope,
            'priority' => $priority,
            'assigned_user_ids' => $matchedUserIds,
            'assigned_names' => [$owner],
            'pending_with_name' => $owner,
            'sla_hours' => $slaHours,
            'ball_assigned_at' => $now,
            'due_at' => $dueAt,
            'week_start_date' => $now->copy()->startOfWeek(Carbon::MONDAY)->toDateString(),
            'is_completed' => false,
        ]);

        $summary = sprintf(
            'Created Ops Tracker task #%d: "%s" owned by %s (%s), due %s AST.',
            (int) $task->id,
            $task->title,
            $owner,
            $scope,
            $dueAt->copy()->timezone(OpsAuditService::TIMEZONE)->format('D, j M Y g:i A')
        );

        $this->geminiEa->recordLog(
            direction: AiEaLog::DIRECTION_IN,
            channel: AiEaLog::CHANNEL_DM,
            modelUsed: 'meetstream:mia-tool-create-ops',
            promptSummary: "MIA create_ops_task: {$task->title} (owner={$owner}, deadline={$deadlineRaw})",
            responseSummary: $summary
        );

        return response()->json([
            'ok' => true,
            'tool' => 'create_ops_task',
            'task_id' => (int) $task->id,
            'summary' => $summary,
            'task' => [
                'id' => (int) $task->id,
                'title' => (string) $task->title,
                'owner' => $owner,
                'scope' => $scope,
                'priority' => $priority,
                'due_at' => $dueAt->toIso8601String(),
                'due_label' => $dueAt->copy()->timezone(OpsAuditService::TIMEZONE)->format('D, j M Y g:i A') . ' AST',
            ],
        ]);
    }

    /**
     * Compute real CRM period metrics per staff member with zero fabrication.
     *
     * @return array{has_records: bool, metrics: array<string, mixed>}
     */
    protected function computeRealPeriodMetricsForStaff(
        string $staffName,
        string $needle,
        Carbon $windowStart,
        Carbon $windowEnd
    ): array {
        $startDate = $windowStart->toDateString();
        $endDate = $windowEnd->toDateString();
        $metrics = [];
        $recordCount = 0;

        // Branch managers: Ahana (Old Airport) & Rhea (Al Wakrah)
        if (str_contains($needle, 'ahana') || str_contains($needle, 'rhea')) {
            $isWakrah = str_contains($needle, 'rhea');
            $branchKey = $isWakrah ? 'al_wakrah' : 'old_airport';
            $branchLabel = $isWakrah ? 'Al Wakrah' : 'Old Airport';
            $metrics['role'] = "{$branchLabel} Branch Manager";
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

        // Chat Support Agents: Zoya & Areeba
        if (str_contains($needle, 'zoya') || str_contains($needle, 'areeba')) {
            $metrics['role'] = 'Chat Support Agent';
            $userIds = Schema::hasTable('users')
                ? User::query()->whereRaw('LOWER(name) LIKE ?', ["%{$needle}%"])->pluck('id')->all()
                : [];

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

        // Laden: Google Reviews & Marketing Coordinator (no manual lead tracking / no staff management)
        if (str_contains($needle, 'laden')) {
            $metrics['role'] = 'Google Reviews & Marketing Coordinator';
            $complaintsInPeriod = 0;
            $resolvedComplaints = 0;
            if (Schema::hasTable('staff_complaints')) {
                $complaints = StaffComplaint::query()
                    ->whereBetween('created_at', [$windowStart, $windowEnd])
                    ->get(['resolved_at']);
                $complaintsInPeriod = $complaints->count();
                $resolvedComplaints = $complaints->filter(fn ($c) => $c->resolved_at !== null)->count();
            }
            $metrics['complaints_logged_in_period'] = $complaintsInPeriod;
            $metrics['complaints_resolved_in_period'] = $resolvedComplaints;
            $recordCount += $complaintsInPeriod;
        }

        // Paid Ads: Ayan
        if (str_contains($needle, 'ayan')) {
            $metrics['role'] = 'Paid Ads Specialist';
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

        // Content Creator / Social Media Editor: Sana (or Afnan)
        if (str_contains($needle, 'sana') || str_contains($needle, 'afnan')) {
            $metrics['role'] = str_contains($needle, 'sana') ? 'Content Creator' : 'Owner / Content Oversight';
            $reelsDue = 0;
            $reelsPub = 0;
            $storiesDue = 0;
            $storiesPub = 0;
            if (Schema::hasTable('monthly_reel_items')) {
                $reels = MonthlyReelItem::query()
                    ->whereBetween('scheduled_date', [$startDate, $endDate])
                    ->get(['status']);
                $reelsDue = $reels->count();
                $reelsPub = $reels->where('status', MonthlyReelItem::STATUS_PUBLISHED)->count();
            }
            if (Schema::hasTable('monthly_story_slots')) {
                $slots = MonthlyStorySlot::query()
                    ->whereBetween('scheduled_date', [$startDate, $endDate])
                    ->get(['status']);
                $storiesDue = $slots->count();
                $storiesPub = $slots->where('status', MonthlyStorySlot::STATUS_PUBLISHED)->count();
            }
            $totalDue = $reelsDue + $storiesDue;
            $totalPub = $reelsPub + $storiesPub;
            $metrics['reels_scheduled'] = $reelsDue;
            $metrics['reels_published'] = $reelsPub;
            $metrics['stories_scheduled'] = $storiesDue;
            $metrics['stories_published'] = $storiesPub;
            $metrics['content_execution_pct'] = $totalDue > 0 ? round(($totalPub / $totalDue) * 100, 1) : 0.0;
            $recordCount += $totalDue;
        }

        // Ops Tracker items owned by this person (applies to every team member)
        $opsOpen = 0;
        $opsOverdue = 0;
        $opsClosedInPeriod = 0;
        if (Schema::hasTable('ops_action_items')) {
            $allOps = OpsActionItem::query()->get();
            foreach ($allOps as $item) {
                $ownersStr = strtolower(implode(' ', $item->assignee_list) . ' ' . (string) $item->pending_with_name);
                if (! str_contains($ownersStr, $needle)) {
                    continue;
                }
                if (! $item->is_completed) {
                    $opsOpen++;
                    if ($item->effectiveDueAt()->lte($windowEnd)) {
                        $opsOverdue++;
                    }
                } else {
                    $closedAt = $item->completed_at ?: $item->updated_at;
                    if ($closedAt && $closedAt->between($windowStart, $windowEnd)) {
                        $opsClosedInPeriod++;
                    }
                }
            }
        }

        $metrics['ops_tasks_open'] = $opsOpen;
        $metrics['ops_tasks_overdue'] = $opsOverdue;
        $metrics['ops_tasks_completed_in_period'] = $opsClosedInPeriod;
        $recordCount += $opsOpen + $opsClosedInPeriod;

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
        if (str_contains($ownerLower, 'ayan') || str_contains($ownerLower, 'sana') || str_contains($ownerLower, 'laden')) {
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
