<?php

namespace App\Services\Ea;

use App\Models\AdLeadEntry;
use App\Models\AgentShiftLog;
use App\Models\AiEaLog;
use App\Models\Appointment;
use App\Models\DailyBranchClose;
use App\Models\EaExecutiveMemory;
use App\Models\EaManagementMessage;
use App\Models\EaManagementThread;
use App\Models\KpiChatEvaluation;
use App\Models\KpiStaffEvaluation;
use App\Models\Lead;
use App\Models\LegalTask;
use App\Models\MonthlyOffer;
use App\Models\SocialMediaDmSpotCheck;
use App\Models\Staff;
use App\Models\StaffComplaint;
use App\Models\StockWeek;
use App\Models\TelegramConfig;
use App\Models\User;
use App\Services\GeminiEaService;
use App\Services\OpsAuditService;
use App\Services\TelegramBotService;
use App\Support\AgentBookingQuotaCalculator;
use App\Support\ContentCalendarBrand;
use App\Support\SocialMediaKpiScoreService;
use App\Support\StaffKpiScorecardService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Staff Accountability AI Brain (`Staff Management Mode`).
 *
 * Powers the CRM-native EA Management Inbox and Admin-Only Role Simulator:
 * - Strictly role-scoped telemetry (ONLY that staff member's own KPIs, branch/leads, and Ops Tasks).
 * - Anti-chatbot guardrail (shuts down off-topic questions & vague excuses cleanly).
 * - Live DB verification before resolving any completed claim.
 * - Tier-2 auto-escalation to Owner's Telegram DM (or dry-run preview in Test Mode).
 */
class EaManagementChatService
{
    public const BRANCH_OPENING_HOUR_AST = 10;

    /**
     * Full registry of Simulator scenario keys (legacy + role-scoped KPI & Non-KPI operational duties).
     * Every key maps cleanly to its `<optgroup>` (`kpis`, `non_kpi`, `general`), category, priority, and label.
     */
    public const SIMULATOR_SCENARIOS = [
        // General (available for every direct report)
        'morning_brief' => [
            'label' => 'Morning Shift Brief',
            'group' => 'general',
            'category' => EaManagementThread::CATEGORY_MORNING_BRIEF,
            'priority' => EaManagementThread::PRIORITY_NORMAL,
            'icon' => 'bx-sun',
        ],
        'blocker' => [
            'label' => 'Staff Reports a Blocker',
            'group' => 'general',
            'category' => EaManagementThread::CATEGORY_BLOCKER,
            'priority' => EaManagementThread::PRIORITY_HIGH,
            'icon' => 'bx-error-circle',
        ],

        // Sales & CS Coordinator (Laden Khan) — KPIs
        'lead_backlog' => [
            'label' => 'Chat Team Lead Backlog (Areeba & Zoya)',
            'group' => 'kpis',
            'category' => EaManagementThread::CATEGORY_LEAD_BACKLOG,
            'priority' => EaManagementThread::PRIORITY_HIGH,
            'icon' => 'bx-user-voice',
        ],
        'laden_daily_bookings' => [
            'label' => 'Daily Bookings Target (26/day)',
            'group' => 'kpis',
            'category' => EaManagementThread::CATEGORY_KPI_REVIEW,
            'priority' => EaManagementThread::PRIORITY_NORMAL,
            'icon' => 'bx-calendar-check',
        ],
        'laden_agent_chat_qa' => [
            'label' => 'Agent Chat QA (≥ 85%)',
            'group' => 'kpis',
            'category' => EaManagementThread::CATEGORY_KPI_REVIEW,
            'priority' => EaManagementThread::PRIORITY_NORMAL,
            'icon' => 'bx-check-shield',
        ],

        // Sales & CS Coordinator (Laden Khan) — Non-KPI Operational Ownership
        'laden_complaint_what_happened' => [
            'label' => 'Complaint Logging (Missing "What Happened")',
            'group' => 'non_kpi',
            'category' => EaManagementThread::CATEGORY_SLA_BREACH,
            'priority' => EaManagementThread::PRIORITY_HIGH,
            'icon' => 'bx-edit-alt',
        ],
        'laden_google_reviews' => [
            'label' => 'Google Reviews Check-In',
            'group' => 'non_kpi',
            'category' => EaManagementThread::CATEGORY_GOOGLE_REVIEWS_CHECKIN,
            'priority' => EaManagementThread::PRIORITY_HIGH,
            'icon' => 'bx-star',
        ],
        'laden_offer_readiness' => [
            'label' => 'Offer Readiness',
            'group' => 'non_kpi',
            'category' => EaManagementThread::CATEGORY_OPS_TASK,
            'priority' => EaManagementThread::PRIORITY_HIGH,
            'icon' => 'bx-purchase-tag-alt',
        ],
        'laden_hiring_recruitment' => [
            'label' => 'Hiring & Recruitment',
            'group' => 'non_kpi',
            'category' => EaManagementThread::CATEGORY_OPS_TASK,
            'priority' => EaManagementThread::PRIORITY_NORMAL,
            'icon' => 'bx-user-plus',
        ],

        // Salon Managers (Ahana — Old Airport & Rhea — Al Wakrah) — KPIs
        'pos_audit' => [
            'label' => 'POS Checkout Gap',
            'group' => 'kpis',
            'category' => EaManagementThread::CATEGORY_POS_AUDIT,
            'priority' => EaManagementThread::PRIORITY_HIGH,
            'icon' => 'bx-receipt',
        ],
        'branch_weekly_evaluations' => [
            'label' => 'Weekly Staff Evaluations',
            'group' => 'kpis',
            'category' => EaManagementThread::CATEGORY_KPI_REVIEW,
            'priority' => EaManagementThread::PRIORITY_HIGH,
            'icon' => 'bx-clipboard',
        ],
        'kpi_review' => [
            'label' => 'Branch Staff KPIs',
            'group' => 'kpis',
            'category' => EaManagementThread::CATEGORY_KPI_REVIEW,
            'priority' => EaManagementThread::PRIORITY_NORMAL,
            'icon' => 'bx-line-chart',
        ],

        // Salon Managers (Ahana & Rhea) — Non-KPI Operational Ownership
        'branch_complaint_resolution' => [
            'label' => 'Complaint Resolution (Corrective Action & Feedback)',
            'group' => 'non_kpi',
            'category' => EaManagementThread::CATEGORY_SLA_BREACH,
            'priority' => EaManagementThread::PRIORITY_HIGH,
            'icon' => 'bx-message-square-error',
        ],
        'branch_weekly_shifts' => [
            'label' => 'Weekly Branch Shift Schedule',
            'group' => 'non_kpi',
            'category' => EaManagementThread::CATEGORY_OPS_TASK,
            'priority' => EaManagementThread::PRIORITY_NORMAL,
            'icon' => 'bx-calendar-week',
        ],

        // Social Media Agent (Minal Abid Hussain) — KPIs
        'minal_inbound_queries' => [
            'label' => 'Qualified Inbound Queries',
            'group' => 'kpis',
            'category' => EaManagementThread::CATEGORY_KPI_REVIEW,
            'priority' => EaManagementThread::PRIORITY_NORMAL,
            'icon' => 'bx-trending-up',
        ],
        'minal_dm_spot_checks' => [
            'label' => 'DM & Comment SLA Spot-Check',
            'group' => 'kpis',
            'category' => EaManagementThread::CATEGORY_KPI_REVIEW,
            'priority' => EaManagementThread::PRIORITY_HIGH,
            'icon' => 'bx-chat',
        ],

        // Paid Ads & Growth (Ayan) — KPIs & Non-KPI
        'ayan_paid_ads_roas' => [
            'label' => 'Paid Ads / ROAS Performance',
            'group' => 'kpis',
            'category' => EaManagementThread::CATEGORY_KPI_REVIEW,
            'priority' => EaManagementThread::PRIORITY_NORMAL,
            'icon' => 'bx-bullseye',
        ],
        'ayan_offer_ad_readiness' => [
            'label' => 'Ad Scripts, Creatives & Budget Tracking',
            'group' => 'non_kpi',
            'category' => EaManagementThread::CATEGORY_OPS_TASK,
            'priority' => EaManagementThread::PRIORITY_NORMAL,
            'icon' => 'bx-rocket',
        ],

        // Legal & Compliance (Shaukat Ansari) — KPIs
        'shaukat_legal_sla' => [
            'label' => 'Legal Tasks SLA',
            'group' => 'kpis',
            'category' => EaManagementThread::CATEGORY_SLA_BREACH,
            'priority' => EaManagementThread::PRIORITY_HIGH,
            'icon' => 'bx-briefcase',
        ],

        // Legacy compatibility scenario (retained for backward compatibility in existing automated tests)
        'ops_task' => [
            'label' => 'Overdue Ops Task / Missed Deadline',
            'group' => 'general',
            'category' => EaManagementThread::CATEGORY_OPS_TASK,
            'priority' => EaManagementThread::PRIORITY_CRITICAL,
            'icon' => 'bx-task-x',
        ],
    ];

    /**
     * Build clean role-aware `<optgroup>` Simulator scenarios (`KPIs`, `Non-KPI Operational Ownership`, `General`)
     * tailored strictly to the selected direct report's actual scorecard KPIs and Non-KPI duties.
     *
     * @return list<array{group: string, label: string, items: list<array{key: string, label: string}>}>
     */
    public function scenariosGroupedForUser(User $user): array
    {
        $roles = $user->allRoles();

        $kpiKeys = [];
        $nonKpiKeys = [];

        if (in_array('sales_coordinator', $roles, true)) {
            $kpiKeys = ['lead_backlog', 'laden_daily_bookings', 'laden_agent_chat_qa'];
            $nonKpiKeys = ['laden_complaint_what_happened', 'laden_google_reviews', 'laden_offer_readiness', 'laden_hiring_recruitment'];
        } elseif (in_array('salon_manager', $roles, true) || in_array('manager', $roles, true)) {
            $kpiKeys = ['pos_audit', 'branch_weekly_evaluations', 'kpi_review'];
            $nonKpiKeys = ['branch_complaint_resolution', 'branch_weekly_shifts'];
        } elseif (in_array('social_media_agent', $roles, true)) {
            $kpiKeys = ['minal_inbound_queries', 'minal_dm_spot_checks'];
            $nonKpiKeys = [];
        } elseif (in_array('marketing_specialist', $roles, true)) {
            $kpiKeys = ['ayan_paid_ads_roas'];
            $nonKpiKeys = ['ayan_offer_ad_readiness'];
        } elseif (in_array('legal_team', $roles, true)) {
            $kpiKeys = ['shaukat_legal_sla'];
            $nonKpiKeys = [];
        } else {
            $kpiKeys = ['kpi_review'];
            $nonKpiKeys = ['ops_task'];
        }

        $generalKeys = ['morning_brief', 'blocker'];

        $mapItems = static function (array $keys): array {
            $items = [];
            foreach ($keys as $key) {
                if (isset(self::SIMULATOR_SCENARIOS[$key])) {
                    $items[] = [
                        'key' => $key,
                        'label' => self::SIMULATOR_SCENARIOS[$key]['label'],
                    ];
                }
            }

            return $items;
        };

        $groups = [];
        $kpiItems = $mapItems($kpiKeys);
        if (! empty($kpiItems)) {
            $groups[] = [
                'group' => 'kpis',
                'label' => 'KPIs',
                'items' => $kpiItems,
            ];
        }

        $nonKpiItems = $mapItems($nonKpiKeys);
        if (! empty($nonKpiItems)) {
            $groups[] = [
                'group' => 'non_kpi',
                'label' => 'Non-KPI Operational Ownership',
                'items' => $nonKpiItems,
            ];
        }

        $groups[] = [
            'group' => 'general',
            'label' => 'General',
            'items' => $mapItems($generalKeys),
        ];

        return $groups;
    }

    public function __construct(
        private readonly CrmOperationalBible $bible,
        private readonly EaRosterAndKpiTelemetryService $rosterService,
        private readonly GeminiEaService $geminiEa,
        private readonly TelegramBotService $telegram
    ) {
    }

    /**
     * Build Gemini REST multimodal user `parts` for the current turn (text prompt + base64 `inlineData` images).
     * Defaults empty text prompts with image attachments to "Analyze this image", while older turns remain text-only.
     *
     * @param  array<int, array<string, mixed>>  $attachments
     * @return list<array<string, mixed>>
     */
    public static function buildMultimodalUserParts(string $prompt, array $attachments = []): array
    {
        $cleanPrompt = trim($prompt);
        $parts = [
            ['text' => $cleanPrompt !== '' ? $cleanPrompt : EaChatThreadService::DEFAULT_IMAGE_PROMPT],
        ];

        if (! empty($attachments)) {
            foreach (EaChatThreadService::buildGeminiInlineImageParts($attachments) as $inlinePart) {
                $parts[] = $inlinePart;
            }
        }

        return $parts;
    }

    /**
     * Build strictly role-scoped live telemetry for ONE specific staff member.
     * NEVER exposes other staff members' KPIs, salaries, PINs, or owner-only financials.
     *
     * @return array<string, mixed>
     */
    public function buildRoleScopedTelemetry(User $staffUser, ?Carbon $nowQatar = null, bool $includeTestThreads = false): array
    {
        $now = ($nowQatar ? $nowQatar->copy()->timezone(OpsAuditService::TIMEZONE) : now(OpsAuditService::TIMEZONE));
        $todayStart = $now->copy()->startOfDay();
        $todayStr = $todayStart->toDateString();
        $monthKey = $now->format('Y-m');
        $monthStart = $now->copy()->startOfMonth()->startOfDay();
        $monthEnd = $now->copy()->endOfMonth()->endOfDay();

        $member = $this->resolveMemberProfile($staffUser, $now);
        $roles = $member['roles'];
        $roleLabels = $member['role_labels'];
        $branchKey = $member['branch_key'];
        $branchLabel = $member['branch_label'];

        $metrics = [];

        // 1. Branch Manager scope (STRICTLY isolated to their own branch only)
        if (in_array('salon_manager', $roles, true) || in_array('manager', $roles, true)) {
            $scopedBranch = in_array($branchKey, ['old_airport', 'al_wakrah'], true) ? $branchKey : 'old_airport';
            $scopedLabel = $scopedBranch === 'al_wakrah' ? 'Al Wakrah' : 'Old Airport';
            $branchDbMatch = $scopedBranch === 'al_wakrah' ? 'wakrah' : 'old_airport';

            $bookings = 0;
            $paidCount = 0;
            $unpaidCount = 0;
            $bookedQar = 0.0;
            $paidQar = 0.0;
            $cancels = 0;
            $unpaidAppointments = [];

            if (Schema::hasTable('appointments')) {
                $appts = Appointment::query()
                    ->where(function ($q) use ($todayStr) {
                        $q->whereDate('booking_date', $todayStr)
                            ->orWhereDate('appointment_datetime', $todayStr);
                    })
                    ->orderByRaw('CASE WHEN start_time IS NULL THEN 1 ELSE 0 END ASC')
                    ->orderBy('start_time')
                    ->orderBy('id')
                    ->get(['id', 'customer_name', 'start_time', 'appointment_datetime', 'service_name', 'branch', 'status', 'price', 'paid_at']);

                foreach ($appts as $ap) {
                    $apBranch = str_contains(strtolower((string) $ap->branch), 'wakrah') ? 'al_wakrah' : 'old_airport';
                    if ($apBranch !== $scopedBranch) {
                        continue;
                    }
                    $st = strtolower(trim((string) $ap->status));
                    if (in_array($st, ['cancelled', 'no_show'], true)) {
                        $cancels++;
                        continue;
                    }
                    $price = round(max(0.0, (float) ($ap->price ?? 0)), 2);
                    $bookings++;
                    $bookedQar = round($bookedQar + $price, 2);
                    if ($ap->paid_at !== null || in_array($st, ['paid', 'completed'], true)) {
                        $paidCount++;
                        $paidQar = round($paidQar + $price, 2);
                    } else {
                        $unpaidCount++;
                        if (count($unpaidAppointments) < 10) {
                            $rawTime = trim((string) ($ap->start_time ?? ''));
                            if ($rawTime === '' && $ap->appointment_datetime) {
                                $rawTime = $ap->appointment_datetime->copy()->timezone(OpsAuditService::TIMEZONE)->format('H:i:s');
                            }
                            $timeLabel = $rawTime !== '' ? Staff::formatClockTime($rawTime) : 'Unscheduled';
                            $unpaidAppointments[] = [
                                'appointment_id' => (int) $ap->id,
                                'client_name' => trim((string) ($ap->customer_name ?: 'Client')),
                                'time' => $timeLabel,
                                'service' => trim((string) ($ap->service_name ?: 'Salon Service')),
                                'price_qar' => $price,
                            ];
                        }
                    }
                }
            }

            $openComplaints = 0;
            if (Schema::hasTable('staff_complaints')) {
                $openComplaints = StaffComplaint::query()
                    ->whereNull('resolved_at')
                    ->get(['branch'])
                    ->filter(fn ($c) => (str_contains(strtolower((string) ($c->branch ?? '')), 'wakrah') ? 'al_wakrah' : 'old_airport') === $scopedBranch)
                    ->count();
            }

            $weekMonday = $now->copy()->startOfWeek(Carbon::MONDAY)->toDateString();
            $weekEvals = Schema::hasTable('kpi_staff_evaluations')
                ? KpiStaffEvaluation::query()
                    ->where('branch', $branchDbMatch)
                    ->whereDate('evaluation_date', '>=', $weekMonday)
                    ->count()
                : 0;

            $liveReader = app(EaLiveCrmReadService::class);
            $stockData = $liveReader->readBranchStock($scopedBranch, null, $now);
            $stockBranch = $stockData['branches'][$scopedBranch] ?? [];
            $shiftData = $liveReader->readShiftSchedules('today', $branchDbMatch, $now);
            $shiftBranch = $shiftData['branches'][$branchDbMatch] ?? [];
            $eodData = $liveReader->readFinanceAndEod($branchDbMatch, 'today', $now);
            $eodBranch = $eodData['blind_eod']['by_branch'][$branchDbMatch] ?? [];
            $attData = $liveReader->readDailyAttendanceAndUpsells('today', $branchDbMatch, $now);
            $attBranch = $attData['attendance_by_branch'][$branchDbMatch] ?? [];
            $expDocsBranch = $liveReader->readExpiringDocuments(60, $scopedBranch, $now);
            $branchEvalFindings = $liveReader->readBranchEvaluationFindings($branchDbMatch, 2, $now);

            $metrics['branch_ops'] = [
                'branch' => $scopedBranch,
                'branch_label' => $scopedLabel,
                'today_bookings' => $bookings,
                'today_booked_qar' => $bookedQar,
                'today_paid_count' => $paidCount,
                'today_paid_qar' => $paidQar,
                'today_unpaid_count' => $unpaidCount,
                'today_unpaid_appointments' => $unpaidAppointments,
                'today_cancellations_or_no_shows' => $cancels,
                'open_branch_complaints' => $openComplaints,
                'this_week_staff_evals_logged' => $weekEvals,
                'latest_branch_evaluation' => $branchEvalFindings['by_branch'][$branchDbMatch]['latest_evaluation'] ?? null,
                'blind_eod' => [
                    'yesterday_submitted' => (bool) ($eodBranch['yesterday_submitted'] ?? false),
                    'yesterday_close' => $eodBranch['yesterday_close'] ?? null,
                    'last_7d_shortage_count' => (int) ($eodBranch['last_7d_shortage_count'] ?? 0),
                    'last_7d_overage_count' => (int) ($eodBranch['last_7d_overage_count'] ?? 0),
                    'last_7d_net_variance_qar' => (float) ($eodBranch['last_7d_net_variance_qar'] ?? 0.0),
                ],
                'today_attendance' => [
                    'present_on_time_count' => (int) ($attBranch['present_on_time_count'] ?? 0),
                    'late_count' => (int) ($attBranch['late_count'] ?? 0),
                    'absent_count' => (int) ($attBranch['absent_count'] ?? 0),
                    'late_names' => array_map(static fn (array $r) => $r['name'] . ' (' . $r['late_minutes'] . 'm)', (array) ($attBranch['late'] ?? [])),
                    'absent_names' => array_map(static fn (array $r) => $r['name'], (array) ($attBranch['absent'] ?? [])),
                ],
                'branch_stock' => [
                    'out_of_stock_count' => (int) ($stockBranch['out_of_stock_count'] ?? 0),
                    'low_stock_count' => (int) ($stockBranch['low_stock_count'] ?? 0),
                    'retail_shrinkage_count' => (int) ($stockBranch['retail_shrinkage_count'] ?? 0),
                    'negative_usage_count' => (int) ($stockBranch['negative_usage_count'] ?? 0),
                    'pending_approval_sheets_count' => (int) ($stockBranch['pending_approval_sheets_count'] ?? 0),
                    'out_of_stock_items' => array_slice((array) ($stockBranch['out_of_stock_items'] ?? []), 0, 5),
                    'low_stock_items' => array_slice((array) ($stockBranch['low_stock_items'] ?? []), 0, 5),
                    'retail_shrinkage_items' => array_slice((array) ($stockBranch['retail_shrinkage_items'] ?? []), 0, 5),
                    'negative_usage_items' => array_slice((array) ($stockBranch['negative_usage_items'] ?? []), 0, 5),
                ],
                'expiring_staff_documents' => [
                    'expired_count' => (int) ($expDocsBranch['totals']['expired_count'] ?? 0),
                    'expiring_30d_count' => (int) ($expDocsBranch['totals']['expiring_30d_count'] ?? 0),
                    'expiring_31_60d_count' => (int) ($expDocsBranch['totals']['expiring_31_60d_count'] ?? 0),
                    'flagged_items' => array_slice((array) ($expDocsBranch['staff_documents'] ?? []), 0, 6),
                ],
                'today_shifts' => [
                    'on_shift_count' => (int) ($shiftBranch['on_shift_count'] ?? 0),
                    'off_duty_count' => (int) ($shiftBranch['off_duty_count'] ?? 0),
                    'on_leave_count' => (int) ($shiftBranch['on_leave_count'] ?? 0),
                    'unscheduled_count' => (int) ($shiftBranch['unscheduled_count'] ?? 0),
                    'on_shift_names' => array_map(static fn (array $s) => $s['name'], (array) ($shiftBranch['on_shift'] ?? [])),
                    'on_leave_names' => array_map(static fn (array $s) => $s['name'], (array) ($shiftBranch['on_leave'] ?? [])),
                ],
            ];
        }

        // 2. Chat Agent scope (STRICTLY their own assigned leads & own bookings created)
        if (in_array('agent', $roles, true)) {
            $todayBounds = AgentBookingQuotaCalculator::qatarDayBounds($now);
            $mtdAppts = AgentBookingQuotaCalculator::fetchForRange(collect([(int) $staffUser->id]), $monthStart, $now->copy()->endOfDay());
            $todayBookings = $mtdAppts->filter(fn ($a) => AgentBookingQuotaCalculator::isCreatedWithinBounds($a, $todayBounds))->count();
            $mtdBookings = $mtdAppts->count();
            $dailyQuota = StaffKpiScorecardService::AGENT_DAILY_BOOKING_QUOTA;
            $mtdTarget = $dailyQuota * max(1, (int) $now->day);

            $overdueLeads = 0;
            $dueTodayLeads = 0;
            $openLeads = 0;
            $unassignedOverdue = 0;

            if (Schema::hasTable('leads')) {
                $openLeads = Lead::query()->where('assigned_agent_id', $staffUser->id)->open()->count();
                $overdueLeads = Lead::query()->where('assigned_agent_id', $staffUser->id)->overdue($todayStart)->count();
                $dueTodayLeads = Lead::query()
                    ->where('assigned_agent_id', $staffUser->id)
                    ->whereNotNull('next_followup_date')
                    ->whereDate('next_followup_date', $todayStr)
                    ->open()
                    ->count();
                $unassignedOverdue = Lead::query()
                    ->whereNull('assigned_agent_id')
                    ->where(function ($q) use ($todayStr, $todayStart) {
                        $q->where(function ($due) use ($todayStr) {
                            $due->whereNotNull('next_followup_date')
                                ->whereDate('next_followup_date', $todayStr)
                                ->open();
                        })->orWhere(function ($ov) use ($todayStart) {
                            $ov->overdue($todayStart);
                        });
                    })
                    ->count();
            }

            $latestQaEval = null;
            if (Schema::hasTable('kpi_chat_evaluations')) {
                $evalRow = KpiChatEvaluation::query()
                    ->where(function ($q) use ($staffUser) {
                        $q->where('agent_id', $staffUser->id)
                            ->orWhereJsonContains('agent_ids', $staffUser->id);
                    })
                    ->orderByDesc('evaluation_date')
                    ->orderByDesc('id')
                    ->first();

                if ($evalRow) {
                    $failedCriteria = [];
                    $answers = is_array($evalRow->answers) ? $evalRow->answers : [];
                    foreach ($answers as $qKey => $val) {
                        $scalarVal = is_array($val)
                            ? ($val['status'] ?? $val['answer'] ?? $val['result'] ?? $val['value'] ?? '')
                            : $val;
                        $normVal = is_scalar($scalarVal) ? strtolower(trim((string) $scalarVal)) : '';
                        if ($normVal === 'fail' || $normVal === 'no' || $scalarVal === false || $scalarVal === 0 || $normVal === '0') {
                            $qNum = (int) ltrim((string) $qKey, 'qQ');
                            $qText = KpiChatEvaluation::QUESTIONS[$qNum]['text'] ?? null;
                            if ($qText !== null) {
                                $failedCriteria[] = $qText;
                            }
                        }
                    }
                    $latestQaEval = [
                        'evaluation_date' => $evalRow->evaluation_date?->toDateString(),
                        'percentage' => round((float) $evalRow->percentage, 1),
                        'target_pct' => 85.0,
                        'failed_criteria' => $failedCriteria,
                        'notes' => trim((string) ($evalRow->notes ?? '')),
                    ];
                }
            }

            $latestShiftLog = null;
            if (Schema::hasTable('agent_shift_logs')) {
                $shiftRow = AgentShiftLog::query()
                    ->where('user_id', $staffUser->id)
                    ->orderByDesc('date')
                    ->orderByDesc('id')
                    ->first();
                if ($shiftRow) {
                    $latestShiftLog = [
                        'date' => $shiftRow->date?->toDateString(),
                        'shift' => (string) ($shiftRow->shift ?? ''),
                        'check_in_time' => $shiftRow->check_in_time,
                        'check_out_time' => $shiftRow->check_out_time,
                        'worked_formatted' => $shiftRow->workedHoursFormatted(),
                        'hours_status' => $shiftRow->hoursStatus() ?? (empty($shiftRow->check_out_time) ? 'missing_clock_out' : 'unknown'),
                        'standard_shift' => '7h 30m (450 mins)',
                    ];
                }
            }

            $metrics['chat_agent'] = [
                'daily_booking_target' => $dailyQuota,
                'today_bookings_created' => $todayBookings,
                'today_remaining_to_target' => max(0, $dailyQuota - $todayBookings),
                'mtd_bookings_created' => $mtdBookings,
                'mtd_booking_target' => $mtdTarget,
                'open_leads_assigned' => $openLeads,
                'crm_overdue' => $overdueLeads,
                'crm_due_today' => $dueTodayLeads,
                'crm_unassigned' => $unassignedOverdue,
                'due_today_leads' => $dueTodayLeads,
                'overdue_leads_assigned' => $overdueLeads,
                'unassigned_queue_waiting' => $unassignedOverdue,
                'latest_chat_qa' => $latestQaEval,
                'latest_shift_log' => $latestShiftLog,
                'reports_to' => 'Laleen EA (AI Chief of Staff)',
                'escalation_chain' => CrmOperationalBible::UNIVERSAL_ESCALATION_CHAIN,
            ];
        }

        // 3. Sales & Chat Coordinator (Laden Khan) — Active 3-Pillar KPIs + Live Non-KPI Operational Gaps ONLY
        //    (Complaints 48h Resolution SLA belongs strictly to Branch Managers Ahana & Rhea, NEVER Laden!)
        if (in_array('sales_coordinator', $roles, true)) {
            $todayTeamBookings = 0;
            if (Schema::hasTable('appointments')) {
                $agentIds = AgentBookingQuotaCalculator::allChatAgentUserIds();
                if ($agentIds->isEmpty()) {
                    $agentIds = app(EaChainOfCommandResolver::class)->activeChatAgents($now)->pluck('id');
                }
                if ($agentIds->isNotEmpty()) {
                    $todayTeamBookings = AgentBookingQuotaCalculator::fetchForRange($agentIds, $todayStr, $todayStr)->count();
                }
            }

            $chatQueue = app(EaAutonomousFollowUpService::class)->inspectChatTeamLeadQueue($now);

            $chatQaCount = 0;
            $chatQaAvg = null;
            if (Schema::hasTable('kpi_chat_evaluations')) {
                $qaRows = KpiChatEvaluation::query()
                    ->whereDate('evaluation_date', '>=', $monthStart->toDateString())
                    ->whereDate('evaluation_date', '<=', $todayStr)
                    ->get(['percentage']);
                $chatQaCount = $qaRows->count();
                if ($chatQaCount > 0) {
                    $chatQaAvg = round((float) $qaRows->avg('percentage'), 1);
                }
            }

            $missingWhatHappenedCount = Schema::hasTable('staff_complaints')
                ? StaffComplaint::query()
                    ->whereNull('is_staff_mistake')
                    ->whereDoesntHave('notices')
                    ->whereRaw("TRIM(COALESCE(what_happened, '')) = ''")
                    ->count()
                : 0;

            $offersMissingReadinessCount = Schema::hasTable('monthly_offers')
                ? MonthlyOffer::query()
                    ->where('is_active', true)
                    ->where(function ($q) {
                        $q->whereIn('flyer_status', [MonthlyOffer::FLYER_TO_DESIGN, MonthlyOffer::FLYER_FIX_NEEDED])
                            ->orWhere('workflow_status', MonthlyOffer::WORKFLOW_TO_SETUP);
                    })
                    ->count()
                : 0;

            $liveReader = app(EaLiveCrmReadService::class);
            $remoteShifts = $liveReader->readRemoteAgentShiftLogs('today', $now);
            $leadQueueDetails = $liveReader->readLeadQueueDetails('overdue', null, 5, $now);
            $qaHistory = $liveReader->readHistoricalKpisAndQa('laden', $monthKey, false, $now);

            $metrics['coordinator'] = [
                'team_daily_booking_target' => StaffKpiScorecardService::LADEN_DAILY_BOOKING_QUOTA,
                'today_team_bookings' => $todayTeamBookings,
                'chat_team_names' => $chatQueue['team_names'],
                'crm_overdue' => $chatQueue['crm_overdue'],
                'crm_due_today' => $chatQueue['crm_due_today'],
                'crm_unassigned' => $chatQueue['crm_unassigned'],
                'unassigned_today' => $chatQueue['unassigned_today'],
                'recent_meta_ads_uncontacted' => $chatQueue['recent_meta_ads_uncontacted'],
                'chat_team_leads_breaching' => $chatQueue['total_breaching'],
                'chat_team_leads_breakdown' => $chatQueue['breakdown_text'],
                'unassigned_open_leads' => $chatQueue['crm_unassigned'],
                'agent_chat_qa_avg_pct' => $chatQaAvg,
                'agent_chat_qa_count' => $chatQaCount,
                'agent_chat_qa_target_pct' => 85.0,
                'chat_qa_top_fail_reasons' => $qaHistory['chat_qa_details']['top_failed_questions'] ?? [],
                'remote_agent_shift_logs_today' => [
                    'expected_agents_count' => (int) ($remoteShifts['expected_agents_count'] ?? 0),
                    'logged_count' => (int) ($remoteShifts['logged_count'] ?? 0),
                    'full_shift_count' => (int) ($remoteShifts['full_shift_count'] ?? 0),
                    'short_shift_count' => (int) ($remoteShifts['short_shift_count'] ?? 0),
                    'missing_agent_names' => (array) ($remoteShifts['missing_agent_names'] ?? []),
                ],
                'lost_reasons_7d' => $leadQueueDetails['lost_and_disqualification_insights']['7d']['lost_reasons'] ?? [],
                'complaints_missing_what_happened_count' => $missingWhatHappenedCount,
                'offers_missing_readiness_count' => $offersMissingReadinessCount,
                'scope_note' => 'Sales & CS 3-pillar KPIs (26/day Team Bookings, Agent Chat QA ≥85%, Lead Conversion ≥30%) + Chat Team (Areeba & Zoya), Google Reviews, Offer Readiness, Hiring, and Complaint What Happened logging.',
            ];
        }

        // 4. Paid Ads / Marketing Specialist scope
        if (in_array('marketing_specialist', $roles, true)) {
            $totalAdLeads = 0;
            $bookedAdLeads = 0;
            $oaRev = 0.0;
            $wkRev = 0.0;
            if (Schema::hasTable('ad_lead_entries')) {
                $entries = AdLeadEntry::query()
                    ->whereDate('date', '>=', $monthStart->toDateString())
                    ->whereDate('date', '<=', $todayStr)
                    ->get();
                $totalAdLeads = $entries->count();
                foreach ($entries as $e) {
                    if ($e->isBooked()) {
                        $bookedAdLeads++;
                    }
                    $oaRev += $e->branchRevenue('old_airport');
                    $wkRev += $e->branchRevenue('wakrah');
                }
            }

            $adLive = app(EaLiveCrmReadService::class)->readAdLeadsByRange('today', 'all', $now);
            $campaignMetrics = $adLive['imported_campaign_metrics'] ?? [];

            $metrics['paid_ads'] = [
                'mtd_ad_leads' => $totalAdLeads,
                'mtd_booked_ad_leads' => $bookedAdLeads,
                'mtd_ad_conversion_pct' => $totalAdLeads > 0 ? round(($bookedAdLeads / $totalAdLeads) * 100, 1) : 0.0,
                'ad_conversion_target_pct' => StaffKpiScorecardService::AYAN_AD_CONVERSION_TARGET_PCT,
                'old_airport_ad_revenue_qar' => round($oaRev, 2),
                'al_wakrah_ad_revenue_qar' => round($wkRev, 2),
                'branch_monthly_target_qar' => StaffKpiScorecardService::AYAN_BRANCH_AD_REVENUE_TARGET_QAR,
                'ad_leads_today' => [
                    'logged' => (int) ($adLive['today']['ad_leads_logged'] ?? 0),
                    'booked' => (int) ($adLive['today']['booked_ad_leads'] ?? 0),
                    'uncontacted_pending' => (int) ($adLive['today']['uncontacted_pending_ad_leads'] ?? 0),
                    'attributed_revenue_qar' => (float) ($adLive['today']['total_attributed_revenue_qar'] ?? 0.0),
                ],
                'ad_leads_14d' => [
                    'logged' => (int) ($adLive['rolling_14d']['ad_leads_logged'] ?? 0),
                    'booked' => (int) ($adLive['rolling_14d']['booked_ad_leads'] ?? 0),
                    'conversion_rate_pct' => (float) ($adLive['rolling_14d']['conversion_rate_pct'] ?? 0.0),
                    'attributed_revenue_qar' => (float) ($adLive['rolling_14d']['total_attributed_revenue_qar'] ?? 0.0),
                ],
                'imported_campaign_metrics' => [
                    'campaigns_count' => (int) ($campaignMetrics['campaigns_count'] ?? 0),
                    'total_spent_qar' => (float) ($campaignMetrics['total_spent_qar'] ?? 0.0),
                    'blended_cpl_qar' => $campaignMetrics['blended_cpl_qar'] ?? null,
                    'avg_ctr_pct' => $campaignMetrics['avg_ctr_pct'] ?? null,
                    'blended_roas' => $campaignMetrics['blended_roas'] ?? null,
                ],
            ];
        }

        // 5. Social Media Editor scope (Dual-Brand 50/50 Content Execution)
        if (in_array('social_media_editor', $roles, true)) {
            $edScore = app(SocialMediaKpiScoreService::class)->buildEditorScorecard($monthKey, $staffUser);
            $pSalon = $edScore['pillars'][ContentCalendarBrand::SALON] ?? [];
            $pRituals = $edScore['pillars'][ContentCalendarBrand::RITUALS] ?? [];
            $metrics['content_execution'] = [
                'overall_score' => $edScore['overall_score'] ?? 0,
                'laleen_beauty_salon' => [
                    'execution_pct' => $pSalon['pct'] ?? null,
                    'points_of_50' => $pSalon['points'] ?? null,
                    'overdue_total' => (int) ($pSalon['overdue_total'] ?? 0),
                ],
                'laleen_rituals' => [
                    'execution_pct' => $pRituals['pct'] ?? null,
                    'points_of_50' => $pRituals['points'] ?? null,
                    'overdue_total' => (int) ($pRituals['overdue_total'] ?? 0),
                ],
            ];
        }

        // 5b. Social Media Agent scope (Minal Abid Hussain — 2-Pillar 100-Point Scorecard + Live Social Leads)
        if (in_array('social_media_agent', $roles, true)) {
            $agScore = app(SocialMediaKpiScoreService::class)->buildAgentScorecard($monthKey, $staffUser);
            $pIn = $agScore['pillars']['inbound_queries'] ?? [];
            $pDm = $agScore['pillars']['dm_management'] ?? [];
            $liveReader = app(EaLiveCrmReadService::class);
            $socialLive = $liveReader->readSocialLeads('month', null, null, $now);
            $minalQa = $liveReader->readHistoricalKpisAndQa('minal', $monthKey, false, $now);
            $leadLossInsights = $liveReader->readLeadQueueDetails('disqualified', null, 5, $now);

            $latestDmCheck = null;
            if (Schema::hasTable('social_media_dm_spot_checks')) {
                $dmRow = SocialMediaDmSpotCheck::query()
                    ->where('specialist_id', $staffUser->id)
                    ->orderByDesc('check_date')
                    ->orderByDesc('id')
                    ->first();
                if ($dmRow) {
                    $latestDmCheck = [
                        'check_date' => $dmRow->check_date?->toDateString(),
                        'platforms' => $dmRow->normalizedPlatforms(),
                        'replied_within_15_min' => (bool) $dmRow->replied_within_15_min,
                        'routed_to_whatsapp_100' => (bool) $dmRow->routed_to_whatsapp_100,
                        'passed' => (bool) $dmRow->passed,
                        'notes' => trim((string) ($dmRow->notes ?? '')),
                    ];
                }
            }

            $metrics['social_media_agent'] = [
                'overall_score' => $agScore['overall_score'] ?? 0,
                'is_baseline_month' => (bool) ($pIn['is_baseline'] ?? true),
                'qualified_inbound_queries' => (int) ($pIn['total_qualified'] ?? 0),
                'inbound_queries_target' => $pIn['target'] ?? null,
                'total_organic_leads' => (int) ($pIn['total_organic_leads'] ?? 0),
                'social_leads_live' => [
                    'logged_today' => (int) ($socialLive['periods']['today']['logged_count'] ?? 0),
                    'logged_this_week' => (int) ($socialLive['periods']['this_week']['logged_count'] ?? 0),
                    'logged_this_month' => (int) ($socialLive['periods']['this_month']['logged_count'] ?? 0),
                    'converted_bookings_mtd' => (int) ($socialLive['periods']['this_month']['converted_bookings_count'] ?? 0),
                    'conversion_rate_pct' => (float) ($socialLive['periods']['this_month']['conversion_rate_pct'] ?? 0.0),
                    'uncontacted_pending_count' => (int) ($socialLive['periods']['this_month']['uncontacted_pending_count'] ?? 0),
                    'by_platform' => $socialLive['by_platform'] ?? [],
                ],
                'dm_spot_checks_total' => (int) ($pDm['total_checks'] ?? 0),
                'dm_spot_checks_passed' => (int) ($pDm['passed_checks'] ?? 0),
                'dm_sla_pct' => $pDm['pct'] ?? null,
                'latest_dm_spot_check' => $latestDmCheck,
                'dm_spot_check_fail_reasons' => $minalQa['social_dm_spot_checks']['fail_reasons_breakdown'] ?? [],
                'disqualification_reasons_7d' => $leadLossInsights['lost_and_disqualification_insights']['7d']['disqualification_reasons'] ?? [],
            ];
        }

        // 6. Legal Team scope (Legal Tasks + Expiring Staff & Business Compliance Documents)
        if (in_array('legal_team', $roles, true) && Schema::hasTable('legal_tasks')) {
            $liveReader = app(EaLiveCrmReadService::class);
            $legalLive = $liveReader->readLegalTasks('open', $now);
            $expDocsLive = $liveReader->readExpiringDocuments(60, 'all', $now);
            $lCounts = (array) ($legalLive['counts'] ?? []);

            $metrics['legal'] = [
                'open_tasks' => (int) ($lCounts['open'] ?? 0),
                'overdue_tasks' => (int) ($lCounts['overdue'] ?? 0),
                'due_this_week_tasks' => (int) ($lCounts['due_this_week'] ?? 0),
                'pending_without_deadline_count' => (int) ($lCounts['undated'] ?? 0),
                'status' => (string) ($legalLive['kpi_status'] ?? 'on_track'),
                'overdue_list' => array_slice((array) ($legalLive['overdue_tasks'] ?? []), 0, 5),
                'upcoming_list' => array_slice((array) ($legalLive['upcoming_tasks'] ?? []), 0, 5),
                'undated_list' => array_slice((array) ($legalLive['undated_tasks'] ?? []), 0, 5),
                'expiring_documents' => [
                    'expired_count' => (int) ($expDocsLive['totals']['expired_count'] ?? 0),
                    'expiring_30d_count' => (int) ($expDocsLive['totals']['expiring_30d_count'] ?? 0),
                    'expiring_31_60d_count' => (int) ($expDocsLive['totals']['expiring_31_60d_count'] ?? 0),
                    'staff_flagged_count' => (int) ($expDocsLive['totals']['staff_flagged_count'] ?? 0),
                    'legal_flagged_count' => (int) ($expDocsLive['totals']['legal_flagged_count'] ?? 0),
                    'staff_documents' => array_slice((array) ($expDocsLive['staff_documents'] ?? []), 0, 8),
                    'legal_documents' => array_slice((array) ($expDocsLive['legal_documents'] ?? []), 0, 8),
                ],
            ];
        }

        // 7. Own Ops Tracker tasks (strictly assigned to THIS staff member only)
        $ownOps = $this->findOwnOpsTasks($staffUser, $now, $includeTestThreads);

        $scopeBoundary = match (true) {
            $staffUser->isAdmin() || in_array('owner', $roles, true) => "{$staffUser->name} (Owner / Executive) — Personal executive action items, reminders, and cross-company follow-ups.",
            in_array('sales_coordinator', $roles, true) => "{$staffUser->name} (Sales & CS Coordinator) — Covers Sales & CS KPIs + Chat Agents (Areeba & Zoya) lead queues, Google Reviews & Offer Readiness. Other branches & Owner P&L excluded.",
            (in_array('salon_manager', $roles, true) || in_array('manager', $roles, true)) && $branchKey === 'al_wakrah' => "{$staffUser->name} (Al Wakrah Branch Manager) — Covers Al Wakrah floor staff, POS checkout, complaints, weekly evaluations & shifts only. Other branches & Owner P&L excluded.",
            in_array('salon_manager', $roles, true) || in_array('manager', $roles, true) => "{$staffUser->name} (Old Airport Branch Manager) — Covers Old Airport floor staff, POS checkout, complaints, weekly evaluations & shifts only. Other branches & Owner P&L excluded.",
            in_array('marketing_specialist', $roles, true) => "{$staffUser->name} (Paid Ads & Growth) — Covers Meta Ads attribution, CPL, ad lead conversion & creative readiness only. Branch operations & Owner P&L excluded.",
            in_array('social_media_agent', $roles, true) => "{$staffUser->name} (Social Media Agent) — Covers Qualified Inbound Queries & DM/Comment Management SLA only. Other departments & Owner P&L excluded.",
            in_array('legal_team', $roles, true) => "{$staffUser->name} (Legal & Compliance) — Covers legal tasks, deadlines & compliance documentation only. Salon operations & Owner P&L excluded.",
            default => "{$staffUser->name} (" . implode(' · ', array_filter([implode(' + ', $roleLabels), $branchLabel !== 'Remote' ? "{$branchLabel} Branch Only" : null])) . ') — Own metrics & Ops Tasks only; other staff KPIs & Owner P&L strictly excluded.',
        };

        $scopedKpiStructures = $member['kpi_structures'];
        $lowerStaffName = mb_strtolower(trim((string) $staffUser->name));
        foreach ($scopedKpiStructures as &$kpiStruct) {
            if (in_array($branchKey, ['old_airport', 'wakrah'], true)
                && !empty($kpiStruct['non_kpi_ownership'])
                && is_array($kpiStruct['non_kpi_ownership'])) {
                $kpiStruct['non_kpi_ownership'] = array_map(
                    static fn (string $item): string => str_replace(
                        'Old Airport and Al Wakrah salon staff only',
                        "{$branchLabel} salon staff only",
                        $item
                    ),
                    $kpiStruct['non_kpi_ownership']
                );
            }

            if (($kpiStruct['role'] ?? '') === 'agent') {
                if (str_contains($lowerStaffName, 'areeba')) {
                    $kpiStruct['responsibilities'] = 'WhatsApp & CRM lead follow-ups, Enhanced Calendar bookings, zero overdue/stalled leads, clean client profiles, plus Morning Shift operational duties.';
                    $kpiStruct['non_kpi_ownership'] = EaRosterAndKpiTelemetryService::morningChatAgentNonKpiOwnership();
                } elseif (str_contains($lowerStaffName, 'zoya')) {
                    $kpiStruct['responsibilities'] = 'WhatsApp & CRM lead follow-ups, Enhanced Calendar bookings, zero overdue/stalled leads, clean client profiles, plus Evening Shift operational duties.';
                    $kpiStruct['non_kpi_ownership'] = EaRosterAndKpiTelemetryService::eveningChatAgentNonKpiOwnership();
                }
            }
        }
        unset($kpiStruct);

        return $this->rosterService->scrubSensitiveData([
            'as_of_ast' => $now->format('D, j M Y, H:i') . ' AST',
            'operating_hours' => OpsAuditService::operatingHoursContext($now),
            'staff_user_id' => (int) $staffUser->id,
            'staff_name' => $staffUser->name,
            'roles' => $roles,
            'role_labels' => $roleLabels,
            'branch_key' => $branchKey,
            'branch_label' => $branchLabel,
            'scope_boundary' => $scopeBoundary,
            'kpi_structure' => $scopedKpiStructures,
            'metrics' => $metrics,
            'own_ops_tasks' => $ownOps,
        ]);
    }

    /**
     * Re-query the LIVE CRM database to verify whether the thread's underlying metric/task gap is closed.
     *
     * @return array{
     *   checked: bool,
     *   verified: bool,
     *   status_label: string,
     *   remaining_count: int,
     *   detail: string,
     *   checked_at: string
     * }
     */
    public function verifyThreadCompletion(
        EaManagementThread $thread,
        User $staffUser,
        ?Carbon $nowQatar = null
    ): array {
        $now = ($nowQatar ? $nowQatar->copy()->timezone(OpsAuditService::TIMEZONE) : now(OpsAuditService::TIMEZONE));
        $checkedAt = $now->format('H:i') . ' AST';

        // 0. Autonomous Live-Verified Check Keys (`auto:*`) — delegate directly to single source of truth
        if (is_string($thread->idempotency_key) && str_starts_with($thread->idempotency_key, 'auto:')) {
            $autoCheck = app(EaAutonomousFollowUpService::class)->verifyCheckByKey(
                $thread->idempotency_key,
                $staffUser,
                $now
            );
            if ($autoCheck !== null) {
                return $autoCheck;
            }
        }

        $telemetry = $this->buildRoleScopedTelemetry($staffUser, $now, (bool) $thread->is_test);
        $openingMessage = $thread->messages()->orderBy('id')->first();
        $scenarioKey = (string) ($openingMessage?->metadata['scenario_key'] ?? '');
        $openingText = trim((string) ($openingMessage?->body ?? ''));
        $titleLower = strtolower(trim((string) $thread->title));
        $opHours = OpsAuditService::operatingHoursContext($now);

        // Extract opening target count (e.g. "10 overdue CRM leads") so partial progress deltas can be acknowledged!
        $attachProgressDelta = static function (array $res) use ($openingText, $titleLower): array {
            $remaining = (int) ($res['remaining_count'] ?? 0);
            if ($remaining <= 0 || ! empty($res['verified'])) {
                return $res;
            }
            $initialCount = null;
            if (preg_match('/\b(\d{1,3})\s+(?:overdue\s+(?:crm\s+)?leads?|red\s+(?:expiring\s+)?offers?|active\s+offers?|uncontacted\s+(?:instagram|tiktok|facebook|social|meta\s+ads)\s+leads?|open\s+(?:pos\s+)?checkouts?|unpaid\s+(?:appointments?|bookings?|pos\s+checkouts?)|undated\s+(?:open\s+)?legal\s+tasks?)\b/i', $openingText . ' ' . $titleLower, $m) === 1) {
                $initialCount = (int) $m[1];
            }
            if ($initialCount !== null && $initialCount > $remaining) {
                $cleared = $initialCount - $remaining;
                $res['progress_delta'] = [
                    'initial_count' => $initialCount,
                    'cleared_count' => $cleared,
                    'remaining_count' => $remaining,
                    'summary' => "{$cleared} of {$initialCount} cleared so far, {$remaining} still remaining",
                ];
                $res['detail'] = rtrim((string) ($res['detail'] ?? ''), '.') . ". Progress noted: {$cleared} of {$initialCount} cleared so far, {$remaining} still remaining.";
            }

            return $res;
        };

        $isPosOrEodThread = $thread->category === EaManagementThread::CATEGORY_POS_AUDIT
            || (bool) preg_match('/\b(blind\s*eod|eod\s*close|eod\s*variance|pos\s*(?:audit|checkout|gap|unpaid)|unpaid\s+booking|cash\s+(?:variance|shortage))\b/i', $titleLower);

        $isLeadThread = $thread->category === EaManagementThread::CATEGORY_LEAD_BACKLOG
            || in_array($scenarioKey, ['lead_backlog'], true)
            || (bool) preg_match('/\b(lead\s*(?:backlog|queue|follow[\s-]*up)|overdue\s+leads?|unassigned\s+leads?|meta\s+ads\s+leads?)\b/i', $titleLower);

        $isOfferReadinessThread = in_array($scenarioKey, ['laden_offer_readiness', 'ayan_offer_ad_readiness'], true)
            || (bool) preg_match('/\b(offer\s*readiness|monthly\s*offer|red\s+(?:expiring\s+)?offers?|offer\s*(?:flyer|graphic|workflow)|promo\s*(?:flyer|graphic|workflow)|ad\s*readiness)\b/i', $titleLower);

        $isComplaintThread = in_array($scenarioKey, ['laden_complaint_what_happened', 'branch_complaint_resolution'], true)
            || (bool) preg_match('/\b(complaint|what\s+happened|corrective\s+action)\b/i', $titleLower);

        $isSocialLeadsThread = in_array($scenarioKey, ['minal_inbound_queries'], true)
            || (bool) preg_match('/\b(social\s+leads?|instagram\s+(?:social\s+)?leads?|tiktok\s+(?:social\s+)?leads?|facebook\s+(?:social\s+)?leads?|inbound\s+quer(?:y|ies)|uncontacted\s+(?:instagram|tiktok|facebook|social))\b/i', $titleLower);

        $isStockThread = (bool) preg_match('/\b(stock\s*sheet|branch\s*stock|retail\s+stock|shrinkage|negative\s+usage|argan\s+oil|inventory)\b/i', $titleLower);

        // 1. POS Checkout & Blind EOD Audit Verification (respects pre-opening 10:00 AM AST pivot + unnoted EOD variances!)
        if ($isPosOrEodThread) {
            $b = $telemetry['metrics']['branch_ops'] ?? null;
            if (! is_array($b)) {
                return [
                    'checked' => true,
                    'verified' => false,
                    'status_label' => 'Gap Still Open',
                    'remaining_count' => 1,
                    'detail' => 'No branch POS record assigned to this role; confirm branch checkout status directly.',
                    'checked_at' => $checkedAt,
                ];
            }

            $branchLabel = (string) ($b['branch_label'] ?? 'Branch');
            $branchSlug = (string) ($b['branch'] ?? 'old_airport');
            $apptBranchKey = str_contains(strtolower($branchSlug), 'wakrah') ? 'wakrah' : 'old_airport';
            $eodMentions = (bool) preg_match('/\b(blind\s*eod|eod\s*close|eod|yesterday)\b/i', $titleLower);
            $varianceMentions = (bool) preg_match('/\b(variance|shortage|overage|miscount|-\d+\s*qar|\d+\s*qar\s*(?:cash\s*)?variance)\b/i', $titleLower);

            // Pre-opening (< 10:00 AM AST) OR explicit Blind EOD / yesterday / variance thread:
            // verify YESTERDAY'S Blind EOD Close submission, unnoted/unresolved shortage variance, AND yesterday unpaid POS gap!
            if ($opHours['is_pre_opening'] || $eodMentions || $varianceMentions) {
                $yesterdayStr = (string) $opHours['yesterday_date'];
                $yesterdaySubmitted = (bool) ($b['blind_eod']['yesterday_submitted'] ?? false);
                $yesterdayClose = is_array($b['blind_eod']['yesterday_close'] ?? null) ? $b['blind_eod']['yesterday_close'] : null;
                $yesterdaySummary = app(OpsAuditService::class)->summarizeBranchBookingsForDate($yesterdayStr);
                $yBranch = $yesterdaySummary[$apptBranchKey] ?? [];
                $yUnpaid = (int) ($yBranch['unpaid_count'] ?? 0);
                $yUnpaidQar = number_format((float) ($yBranch['unpaid_revenue_qar'] ?? 0), 0);

                $hasUnresolvedVariance = false;
                $varianceDetail = null;
                if ($yesterdayClose !== null) {
                    $closeStatus = strtolower((string) ($yesterdayClose['status'] ?? 'balanced'));
                    $totalVar = (float) ($yesterdayClose['total_variance_qar'] ?? 0.0);
                    $cashVar = (float) ($yesterdayClose['cash_variance_qar'] ?? 0.0);
                    $cardVar = (float) ($yesterdayClose['card_variance_qar'] ?? 0.0);
                    $varNote = trim((string) ($yesterdayClose['variance_note'] ?? ''));

                    if (in_array($closeStatus, ['shortage', 'overage'], true) && abs($totalVar) > 0.01) {
                        if ($varianceMentions || $varNote === '') {
                            $hasUnresolvedVariance = true;
                            $noteSuffix = $varNote === '' ? ' with no reconciliation variance note logged' : " (note: {$varNote})";
                            $varianceDetail = "yesterday's ({$yesterdayStr}) Blind EOD Close still shows an unresolved {$closeStatus} of {$totalVar} QAR (cash variance: {$cashVar} QAR, card variance: {$cardVar} QAR){$noteSuffix}";
                        }
                    }
                }

                if (! $yesterdaySubmitted || $yUnpaid > 0 || $hasUnresolvedVariance) {
                    $issues = [];
                    $remaining = 0;
                    if (! $yesterdaySubmitted) {
                        $remaining += 1;
                        $issues[] = "yesterday's ({$yesterdayStr}) Blind EOD Close is still not submitted";
                    }
                    if ($hasUnresolvedVariance && $varianceDetail !== null) {
                        $remaining += 1;
                        $issues[] = $varianceDetail;
                    }
                    if ($yUnpaid > 0) {
                        $remaining += $yUnpaid;
                        $issues[] = self::pluralize($yUnpaid, 'unpaid booking') . " ({$yUnpaidQar} QAR) still unclosed from yesterday ({$yesterdayStr})";
                    }

                    return $attachProgressDelta([
                        'checked' => true,
                        'verified' => false,
                        'status_label' => 'Gap Still Open',
                        'remaining_count' => $remaining,
                        'detail' => "{$branchLabel} still shows: " . implode(' and ', $issues) . '.',
                        'checked_at' => $checkedAt,
                    ]);
                }

                if ($opHours['is_pre_opening'] || $eodMentions || $varianceMentions) {
                    return [
                        'checked' => true,
                        'verified' => true,
                        'status_label' => 'Verified',
                        'remaining_count' => 0,
                        'detail' => "Verified in live Blind EOD Close: {$branchLabel} submitted yesterday's ({$yesterdayStr}) EOD balanced at 0 QAR variance with 0 unpaid bookings remaining.",
                        'checked_at' => $checkedAt,
                    ];
                }
            }

            $bookings = (int) ($b['today_bookings'] ?? 0);
            $paid = (int) ($b['today_paid_count'] ?? 0);
            $unpaid = (int) ($b['today_unpaid_count'] ?? 0);
            $paidQar = number_format((float) ($b['today_paid_qar'] ?? 0), 0);
            $unpaidRows = (array) ($b['today_unpaid_appointments'] ?? []);
            $unpaidListText = '';
            if (! empty($unpaidRows)) {
                $formattedRows = array_map(
                    static fn (array $r): string => sprintf(
                        '%s at %s (%s, %s QAR)',
                        $r['client_name'],
                        $r['time'],
                        $r['service'],
                        number_format((float) $r['price_qar'], 0)
                    ),
                    array_slice($unpaidRows, 0, 5)
                );
                $unpaidListText = ' Unpaid appointments: ' . implode('; ', $formattedRows) . '.';
            }

            if ($bookings > 0 && $paid === 0) {
                $bkPhrase = self::pluralize($bookings, 'active booking');

                return $attachProgressDelta([
                    'checked' => true,
                    'verified' => false,
                    'status_label' => 'Gap Still Open',
                    'remaining_count' => $bookings,
                    'detail' => "{$branchLabel} still shows {$bkPhrase} today with 0 QAR paid logged in POS.{$unpaidListText}",
                    'checked_at' => $checkedAt,
                ]);
            }

            if ($unpaid > 0) {
                $unpaidPhrase = self::pluralize($unpaid, 'unpaid booking');

                return $attachProgressDelta([
                    'checked' => true,
                    'verified' => false,
                    'status_label' => 'Gap Still Open',
                    'remaining_count' => $unpaid,
                    'detail' => "{$branchLabel} still has {$unpaidPhrase} pending POS checkout ({$paid} of {$bookings} paid, {$paidQar} QAR logged).{$unpaidListText}",
                    'checked_at' => $checkedAt,
                ]);
            }

            $paidPhrase = self::pluralize($paid, 'paid checkout');

            return [
                'checked' => true,
                'verified' => true,
                'status_label' => 'Verified',
                'remaining_count' => 0,
                'detail' => "Verified in live POS: {$branchLabel} has {$paidPhrase} logged ({$paidQar} QAR) and 0 unpaid gaps.",
                'checked_at' => $checkedAt,
            ];
        }

        // 2. Lead Backlog Verification (with Bulk Lead-Dumping Anti-Gaming Detector!)
        if ($isLeadThread) {
            if (! Schema::hasTable('leads')) {
                return [
                    'checked' => true,
                    'verified' => true,
                    'status_label' => 'Verified',
                    'remaining_count' => 0,
                    'detail' => 'Leads table unavailable.',
                    'checked_at' => $checkedAt,
                ];
            }

            $roles = $staffUser->allRoles();
            $isCoordinatorLevel = in_array('sales_coordinator', $roles, true)
                || ! in_array('agent', $roles, true);

            // Anti-Gaming Check: >= 4 leads bulk-flipped to Lost/Disqualified within <= 10 mins with 0 remarks!
            $dumpWindowStart = $now->copy()->subMinutes(10);
            $dumpQuery = Lead::query()
                ->whereIn('needful_done', ['no', 'disqualified'])
                ->where('updated_at', '>=', $dumpWindowStart)
                ->whereRaw("TRIM(COALESCE(customer_remarks, '')) = ''");
            if (! $isCoordinatorLevel) {
                $dumpQuery->where('assigned_agent_id', $staffUser->id);
            }
            $dumpedCount = $dumpQuery->count();

            if ($isCoordinatorLevel) {
                $queue = app(EaAutonomousFollowUpService::class)->inspectChatTeamLeadQueue($now);
                $totalRemaining = (int) $queue['total_breaching'];

                if ($totalRemaining > 0) {
                    return $attachProgressDelta([
                        'checked' => true,
                        'verified' => false,
                        'status_label' => 'Gap Still Open',
                        'remaining_count' => $totalRemaining,
                        'detail' => "I just checked Lead Management in the CRM and the chat team still has {$queue['breakdown_text']}.",
                        'checked_at' => $checkedAt,
                    ]);
                }

                if ($dumpedCount >= 4) {
                    return [
                        'checked' => true,
                        'verified' => false,
                        'suspicious_bulk_dump' => true,
                        'dumped_count' => $dumpedCount,
                        'status_label' => 'QA Audit Flagged',
                        'remaining_count' => $dumpedCount,
                        'detail' => "Suspicious bulk lead dumping detected: {$dumpedCount} leads were flipped to Lost/Disqualified within the last 10 minutes with 0 logged follow-up remarks. Cannot auto-verify completion — flagged for Laleen EA audit and direct escalation to Owner (Afnan).",
                        'checked_at' => $checkedAt,
                    ];
                }

                $dueTodayNote = ((int) $queue['crm_due_today']) > 0
                    ? " ({$queue['crm_due_today']} due today, all assigned)"
                    : '';

                return [
                    'checked' => true,
                    'verified' => true,
                    'status_label' => 'Verified',
                    'remaining_count' => 0,
                    'detail' => "I just checked Lead Management in the CRM — the queue is caught up{$dueTodayNote} with 0 unassigned leads in today's queue and 0 uncontacted Meta Ads leads from the last " . EaAutonomousFollowUpService::META_ADS_RECENT_WINDOW_HOURS . " hours across {$queue['team_names']}.",
                    'checked_at' => $checkedAt,
                ];
            }

            $overdue = Lead::query()->where('assigned_agent_id', $staffUser->id)->overdue($now->copy()->startOfDay())->count();

            if ($overdue > 0) {
                $ovPhrase = self::pluralize($overdue, 'overdue CRM lead');

                return $attachProgressDelta([
                    'checked' => true,
                    'verified' => false,
                    'status_label' => 'Gap Still Open',
                    'remaining_count' => $overdue,
                    'detail' => "I just checked Lead Management in the CRM and {$ovPhrase} are still open under {$staffUser->name}.",
                    'checked_at' => $checkedAt,
                ]);
            }

            if ($dumpedCount >= 4) {
                return [
                    'checked' => true,
                    'verified' => false,
                    'suspicious_bulk_dump' => true,
                    'dumped_count' => $dumpedCount,
                    'status_label' => 'QA Audit Flagged',
                    'remaining_count' => $dumpedCount,
                    'detail' => "Suspicious bulk lead dumping detected for {$staffUser->name}: {$dumpedCount} leads were flipped to Lost/Disqualified within the last 10 minutes with 0 logged follow-up remarks. Cannot mark cleared — flagged for direct Tier-2 escalation to Owner (Afnan).",
                    'checked_at' => $checkedAt,
                ];
            }

            return [
                'checked' => true,
                'verified' => true,
                'status_label' => 'Verified',
                'remaining_count' => 0,
                'detail' => "I just checked Lead Management in the CRM — {$staffUser->name}'s queue is completely caught up.",
                'checked_at' => $checkedAt,
            ];
        }

        // 2b. Monthly Offers Readiness Verification (ROLE-SCOPED: Ayan checks `ad_creative_status` ONLY; Laden checks `flyer_status` & `workflow_status`!)
        if ($isOfferReadinessThread && Schema::hasTable('monthly_offers')) {
            $roles = $staffUser->allRoles();
            $isPaidAdsOnly = in_array('marketing_specialist', $roles, true) && ! in_array('sales_coordinator', $roles, true);

            if ($isPaidAdsOnly) {
                $missingAdCreatives = MonthlyOffer::query()
                    ->where('is_active', true)
                    ->whereIn('ad_creative_status', [MonthlyOffer::AD_CREATIVE_TO_BUILD, MonthlyOffer::AD_CREATIVE_FIX_NEEDED])
                    ->orderBy('id')
                    ->get(['id', 'title', 'ad_creative_status']);

                $missingAdsCount = $missingAdCreatives->count();
                if ($missingAdsCount > 0) {
                    $titles = $missingAdCreatives->take(3)->pluck('title')->implode(', ');
                    $offerPhrase = self::pluralize($missingAdsCount, 'active offer');

                    return $attachProgressDelta([
                        'checked' => true,
                        'verified' => false,
                        'status_label' => 'Ad Creatives Pending',
                        'remaining_count' => $missingAdsCount,
                        'detail' => "Paid Ads scope check: {$offerPhrase} still need ad creatives finalized ({$titles}). Note: CRM offer graphic posts, CRM workflows, and Meta Ads lead follow-ups belong strictly to Laden Khan (Sales & CS), not Ayan.",
                        'checked_at' => $checkedAt,
                    ]);
                }

                return [
                    'checked' => true,
                    'verified' => true,
                    'status_label' => 'Ad Creatives Ready',
                    'remaining_count' => 0,
                    'detail' => 'Paid Ads scope check: 0 active offers pending ad creative setup for Ayan. Note: CRM offer workflows, graphic posts, and lead follow-ups belong strictly to Laden Khan (Sales & CS).',
                    'checked_at' => $checkedAt,
                ];
            }

            $missingOffers = MonthlyOffer::query()
                ->where('is_active', true)
                ->where(function ($q) {
                    $q->whereIn('flyer_status', [MonthlyOffer::FLYER_TO_DESIGN, MonthlyOffer::FLYER_FIX_NEEDED])
                        ->orWhere('workflow_status', MonthlyOffer::WORKFLOW_TO_SETUP);
                })
                ->orderBy('id')
                ->get(['id', 'title', 'flyer_status', 'workflow_status']);

            $missingCount = $missingOffers->count();
            if ($missingCount > 0) {
                $titles = $missingOffers->take(3)->pluck('title')->implode(', ');
                $offerPhrase = self::pluralize($missingCount, 'active offer');
                $firstOffer = $missingOffers->first();
                $wfLiveOnlyGraphicMissing = $missingCount === 1
                    && $firstOffer
                    && $firstOffer->workflow_status === MonthlyOffer::WORKFLOW_LIVE
                    && in_array($firstOffer->flyer_status, [MonthlyOffer::FLYER_TO_DESIGN, MonthlyOffer::FLYER_FIX_NEEDED], true);
                $subNote = $wfLiveOnlyGraphicMissing
                    ? ' (CRM workflow is live; only the graphic post asset is still pending)'
                    : '';

                return $attachProgressDelta([
                    'checked' => true,
                    'verified' => false,
                    'status_label' => 'Gap Still Open',
                    'remaining_count' => $missingCount,
                    'detail' => "Monthly Offers in the CRM still shows {$offerPhrase} missing graphic post or CRM workflow readiness ({$titles}){$subNote}.",
                    'checked_at' => $checkedAt,
                ]);
            }

            return [
                'checked' => true,
                'verified' => true,
                'status_label' => 'Verified',
                'remaining_count' => 0,
                'detail' => 'Verified in Monthly Offers: all active offers have their graphic post and CRM workflow marked ready.',
                'checked_at' => $checkedAt,
            ];
        }

        // 2c. Customer Complaints Verification (`staff_complaints` — What Happened for Laden; Corrective Action / Resolution for Branch Managers)
        if ($isComplaintThread && Schema::hasTable('staff_complaints')) {
            $roles = $staffUser->allRoles();
            if (in_array('sales_coordinator', $roles, true)) {
                $missingWh = StaffComplaint::query()
                    ->whereNull('is_staff_mistake')
                    ->whereDoesntHave('notices')
                    ->whereRaw("TRIM(COALESCE(what_happened, '')) = ''")
                    ->count();

                if ($missingWh > 0) {
                    $cPhrase = self::pluralize($missingWh, 'open complaint');

                    return [
                        'checked' => true,
                        'verified' => false,
                        'status_label' => 'Gap Still Open',
                        'remaining_count' => $missingWh,
                        'detail' => "Complaints in the CRM still shows {$cPhrase} missing the \"What Happened\" incident summary.",
                        'checked_at' => $checkedAt,
                    ];
                }

                return [
                    'checked' => true,
                    'verified' => true,
                    'status_label' => 'Verified',
                    'remaining_count' => 0,
                    'detail' => 'Verified in Complaints: all open tickets have their What Happened summary filled in.',
                    'checked_at' => $checkedAt,
                ];
            }

            if (isset($telemetry['metrics']['branch_ops'])) {
                $scopedBranch = (string) ($telemetry['metrics']['branch_ops']['branch'] ?? 'old_airport');
                $branchLabel = (string) ($telemetry['metrics']['branch_ops']['branch_label'] ?? 'Branch');
                $openMissing = StaffComplaint::query()
                    ->whereNull('resolved_at')
                    ->whereNull('is_staff_mistake')
                    ->whereDoesntHave('notices')
                    ->get(['id', 'branch', 'corrective_action', 'manager_feedback'])
                    ->filter(function (StaffComplaint $c) use ($scopedBranch): bool {
                        $cb = str_contains(strtolower((string) ($c->branch ?? '')), 'wakrah') ? 'al_wakrah' : 'old_airport';

                        return $cb === $scopedBranch
                            && (trim((string) ($c->corrective_action ?? '')) === '' || trim((string) ($c->manager_feedback ?? '')) === '');
                    })
                    ->count();

                if ($openMissing > 0) {
                    $cPhrase = self::pluralize($openMissing, 'open branch complaint');

                    return [
                        'checked' => true,
                        'verified' => false,
                        'status_label' => 'Gap Still Open',
                        'remaining_count' => $openMissing,
                        'detail' => "{$branchLabel} still has {$cPhrase} missing Corrective Action or Manager's Feedback in the CRM.",
                        'checked_at' => $checkedAt,
                    ];
                }

                return [
                    'checked' => true,
                    'verified' => true,
                    'status_label' => 'Verified',
                    'remaining_count' => 0,
                    'detail' => "Verified in Complaints: {$branchLabel} has 0 open complaints missing Corrective Action or Manager's Feedback.",
                    'checked_at' => $checkedAt,
                ];
            }
        }

        // 2d. Social Leads Verification (Minal — live uncontacted/pending organic social leads via `readSocialLeads`)
        if ($isSocialLeadsThread && Schema::hasTable('leads')) {
            $socialLive = app(EaLiveCrmReadService::class)->readSocialLeads('month', null, null, $now);
            $monthStats = (array) ($socialLive['periods']['this_month'] ?? []);
            $uncontacted = (int) ($monthStats['uncontacted_pending_count'] ?? 0);
            $loggedMtd = (int) ($monthStats['logged_count'] ?? 0);
            $bookedMtd = (int) ($monthStats['converted_bookings_count'] ?? 0);

            if ($uncontacted > 0) {
                $pendingPhrase = self::pluralize($uncontacted, 'uncontacted social lead');

                return [
                    'checked' => true,
                    'verified' => false,
                    'status_label' => 'Gap Still Open',
                    'remaining_count' => $uncontacted,
                    'detail' => "Social Leads in the CRM still shows {$pendingPhrase} pending follow-up ({$loggedMtd} logged MTD, {$bookedMtd} booked).",
                    'checked_at' => $checkedAt,
                ];
            }

            return [
                'checked' => true,
                'verified' => true,
                'status_label' => 'Verified',
                'remaining_count' => 0,
                'detail' => "Verified in Social Leads: 0 uncontacted social leads remain ({$loggedMtd} logged MTD, {$bookedMtd} booked).",
                'checked_at' => $checkedAt,
            ];
        }

        // 2e. Branch Stock Sheet & Retail Shrinkage Verification (`stock_weeks`, `stock_week_entries`)
        if ($isStockThread && isset($telemetry['metrics']['branch_ops']['branch_stock']) && Schema::hasTable('stock_weeks')) {
            $b = $telemetry['metrics']['branch_ops'];
            $branchLabel = (string) ($b['branch_label'] ?? 'Branch');
            $stockBranchKey = (string) ($b['branch'] ?? 'old_airport');
            $bs = (array) ($b['branch_stock'] ?? []);
            $shrinkCount = (int) ($bs['retail_shrinkage_count'] ?? 0);
            $negCount = (int) ($bs['negative_usage_count'] ?? 0);
            $latestWeek = StockWeek::query()->where('branch', $stockBranchKey)->orderByDesc('week_start_date')->first();
            $sheetUnsubmitted = $latestWeek === null || $latestWeek->status === StockWeek::STATUS_OPEN;

            $issues = [];
            $remaining = 0;
            if (preg_match('/\b(stock\s*sheet|weekly\s+.*stock)\b/i', $titleLower) === 1 && $sheetUnsubmitted) {
                $remaining += 1;
                $issues[] = 'weekly Branch Stock sheet is still open/unsubmitted';
            }
            if ($shrinkCount > 0) {
                $remaining += $shrinkCount;
                $shrinkNames = array_map(static fn (array $r) => $r['name'] . ' (' . $r['unexplained_gap_qty'] . ' gap)', (array) ($bs['retail_shrinkage_items'] ?? []));
                $issues[] = self::pluralize($shrinkCount, 'retail shrinkage flag') . (! empty($shrinkNames) ? ' (' . implode(', ', $shrinkNames) . ')' : '');
            }
            if ($negCount > 0) {
                $remaining += $negCount;
                $issues[] = self::pluralize($negCount, 'negative usage flag');
            }

            if ($remaining > 0) {
                return [
                    'checked' => true,
                    'verified' => false,
                    'status_label' => 'Gap Still Open',
                    'remaining_count' => $remaining,
                    'detail' => "{$branchLabel} Branch Stock still shows: " . implode('; ', $issues) . '.',
                    'checked_at' => $checkedAt,
                ];
            }

            return [
                'checked' => true,
                'verified' => true,
                'status_label' => 'Verified',
                'remaining_count' => 0,
                'detail' => "Verified in Branch Stock: {$branchLabel}'s stock sheet is submitted with 0 shrinkage or negative usage flags.",
                'checked_at' => $checkedAt,
            ];
        }

        // 3. Legal Tasks SLA Verification (Shaukat Ansari — covers CATEGORY_SLA_BREACH & any legal/undated task title!)
        if (($scenarioKey === 'shaukat_legal_sla' || in_array('legal_team', $staffUser->allRoles(), true) || preg_match('/\b(legal|permit|baladiya|license|undated\s+(?:open\s+)?(?:legal\s+)?task|shaukat)\b/i', $titleLower)) && Schema::hasTable('legal_tasks')) {
            $lg = $telemetry['metrics']['legal'] ?? [];
            $overdueL = (int) ($lg['overdue_tasks'] ?? 0);
            $undatedL = (int) ($lg['pending_without_deadline_count'] ?? 0);
            $openIssues = $overdueL + $undatedL;

            $topNamed = [];
            foreach (array_merge((array) ($lg['overdue_list'] ?? []), (array) ($lg['undated_list'] ?? [])) as $lt) {
                $tName = trim((string) ($lt['title'] ?? ''));
                if ($tName !== '' && ! in_array($tName, $topNamed, true)) {
                    $topNamed[] = $tName;
                }
                if (count($topNamed) >= 3) {
                    break;
                }
            }
            $namedSuffix = ! empty($topNamed)
                ? ' (including: ' . implode(', ', $topNamed) . ')'
                : '';

            if ($openIssues > 0) {
                return [
                    'checked' => true,
                    'verified' => false,
                    'status_label' => 'Gap Still Open',
                    'remaining_count' => $openIssues,
                    'detail' => "I just checked Legal Tasks in the CRM and {$overdueL} overdue task(s) and {$undatedL} undated open task(s) are still pending{$namedSuffix}.",
                    'checked_at' => $checkedAt,
                ];
            }

            return [
                'checked' => true,
                'verified' => true,
                'status_label' => 'Verified',
                'remaining_count' => 0,
                'detail' => 'I just checked Legal Tasks in the CRM — 0 overdue or undated legal tasks remain.',
                'checked_at' => $checkedAt,
            ];
        }

        // 4. EA Management Deliverable / Directive Verification (generic non-metric ops_task: NEVER default to verified=true on coaching/excuse turns!)
        if ($thread->category === EaManagementThread::CATEGORY_OPS_TASK) {
            return [
                'checked' => true,
                'verified' => false,
                'is_manual_deliverable' => true,
                'status_label' => 'Pending Deliverable',
                'remaining_count' => 1,
                'detail' => "Deliverable #{$thread->id} is still open and pending completion in the CRM.",
                'checked_at' => $checkedAt,
            ];
        }

        // 5. Generic SLA Breach Verification
        if ($thread->category === EaManagementThread::CATEGORY_SLA_BREACH) {
            $remaining = 0;
            $reasons = [];

            if (isset($telemetry['metrics']['branch_ops']) && ($telemetry['metrics']['branch_ops']['today_unpaid_count'] ?? 0) > 0) {
                $u = (int) $telemetry['metrics']['branch_ops']['today_unpaid_count'];
                $remaining += $u;
                $reasons[] = self::pluralize($u, 'unpaid POS checkout');
            }
            if (isset($telemetry['metrics']['chat_agent']) && ($telemetry['metrics']['chat_agent']['overdue_leads_assigned'] ?? 0) > 0) {
                $o = (int) $telemetry['metrics']['chat_agent']['overdue_leads_assigned'];
                $remaining += $o;
                $reasons[] = self::pluralize($o, 'overdue CRM lead');
            }
            if (($telemetry['own_ops_tasks']['overdue_count'] ?? 0) > 0) {
                $op = (int) $telemetry['own_ops_tasks']['overdue_count'];
                $remaining += $op;
                $reasons[] = self::pluralize($op, 'overdue EA Inbox directive');
            }

            if ($remaining > 0) {
                return [
                    'checked' => true,
                    'verified' => false,
                    'status_label' => 'Gap Still Open',
                    'remaining_count' => $remaining,
                    'detail' => 'Live CRM still shows: ' . implode(', ', $reasons) . '.',
                    'checked_at' => $checkedAt,
                ];
            }

            return [
                'checked' => true,
                'verified' => true,
                'status_label' => 'Verified',
                'remaining_count' => 0,
                'detail' => 'Verified in live CRM: 0 open SLA gaps remaining.',
                'checked_at' => $checkedAt,
            ];
        }

        // 5. Morning Brief, KPI Review, or Blocker (non-blocking metric check)
        return [
            'checked' => true,
            'verified' => true,
            'status_label' => 'Live Snapshot Loaded',
            'remaining_count' => 0,
            'detail' => 'Live role-scoped telemetry refreshed at ' . $checkedAt . '.',
            'checked_at' => $checkedAt,
        ];
    }

    /**
     * Handle a staff reply (live production OR Admin Test Mode impersonation), enforcing:
     * - Anti-chatbot guardrail
     * - Live DB verification before resolving
     * - Auto-escalation on refusal / Will Gap / repeated miss / Owner-only blocker
     *
     * @return array{
     *   thread: EaManagementThread,
     *   staff_message: EaManagementMessage,
     *   ea_message: EaManagementMessage,
     *   db_verification: array<string, mixed>,
     *   telemetry: array<string, mixed>,
     *   telegram_preview: array<string, mixed>|null
     * }
     */
    public function handleStaffReply(
        EaManagementThread $thread,
        User $staffUser,
        string $replyBody,
        bool $sendRealTestTelegram = false,
        ?Carbon $nowQatar = null
    ): array {
        $now = ($nowQatar ? $nowQatar->copy()->timezone(OpsAuditService::TIMEZONE) : now(OpsAuditService::TIMEZONE));
        $cleanReply = trim($replyBody);

        $staffMessage = EaManagementMessage::create([
            'thread_id' => $thread->id,
            'sender_type' => EaManagementMessage::SENDER_STAFF,
            'sender_user_id' => $staffUser->id,
            'body' => $cleanReply,
            'metadata' => [
                'sent_at_ast' => $now->format('H:i') . ' AST',
                'is_test' => (bool) $thread->is_test,
            ],
        ]);

        $thread->forceFill([
            'last_staff_reply_at' => $now,
        ])->save();

        $telemetry = $this->buildRoleScopedTelemetry($staffUser, $now, (bool) $thread->is_test);
        $verification = $this->verifyThreadCompletion($thread, $staffUser, $now);

        $priorStaffRepliesCount = $thread->messages()
            ->where('sender_type', EaManagementMessage::SENDER_STAFF)
            ->count();
        $staffRoles = (array) ($telemetry['roles'] ?? $staffUser->allRoles());

        // 1. Urgent / High-Priority Classifiers (Medical Emergency, Resignation, Live Crisis, Stock-Out, Outage, Cash/MOCI Breaches, Pricing Authority)
        $isMedicalEmergency = $this->detectMedicalOrFamilyEmergency($cleanReply);
        $isResignationThreat = $this->detectResignationThreat($cleanReply);
        $isLiveFloorCrisis = $this->detectLiveFloorCrisis($cleanReply);
        $isCriticalStockout = $this->detectCriticalStockoutBlockingBookings($cleanReply);
        $isBranchOutage = $this->detectBranchOutage($cleanReply);
        $isCashAuditBreach = $this->detectCashAuditBreach($cleanReply);
        $isMociBreach = $this->detectMociComplianceBreach($cleanReply);
        $isPricingApprovalRequest = ! $isCashAuditBreach && $this->detectOwnerPricingApprovalRequest($cleanReply);

        // 2. Co-Owner Override, Consultant Strategic Input, Out-of-Scope Thread, Burnout, Tech/Platform Glitches, Upstream Dependencies
        $outOfScopeMatch = $this->detectOutOfScopeMisroutedThread($thread, $staffUser, $cleanReply);
        $isConsultantScopeQ = $this->detectConsultantScopeQuestion($cleanReply, $staffRoles);
        $isCoOwnerOverride = $this->detectCoOwnerVerbalOverrideClaim($cleanReply);
        $isConsultantStrategic = $this->detectConsultantStrategicPushback($cleanReply, $staffRoles);
        $isBurnoutPlea = $this->detectBurnoutPlea($cleanReply);
        $isCrmTechIssue = $this->detectCrmTechIssue($cleanReply);
        $isPlatformGlitch = $this->detectExternalPlatformGlitch($cleanReply);
        $isUpstreamDependency = $this->detectUpstreamDependency($cleanReply);
        $isQuidProQuo = $this->detectQuidProQuoBargaining($cleanReply);
        $isOffCrmDodge = $this->detectOffCrmDodge($cleanReply);
        $isShrinkageExplanation = $this->detectShrinkageExplanation($cleanReply, $thread);
        $isProactiveSelfCorrection = $this->detectProactiveSelfCorrection($cleanReply);

        // 3. Standard Guardrails
        $isOffTopic = $this->detectOffTopicChatbotAttempt($cleanReply, $telemetry);
        $isOwnerBlocker = $this->detectOwnerOnlyBlocker($cleanReply);
        $isCriticalIncident = $this->detectCriticalIncidentEscalation($cleanReply, $thread);
        $isRefusalOrWillGap = $this->detectRefusalOrWillGap($cleanReply);
        $isShortEtaStall = ! $isOffTopic
            && ! $isRefusalOrWillGap
            && ! $isCoOwnerOverride
            && $this->detectShortEtaStall($cleanReply);
        $isVagueExcuse = ! $isShortEtaStall && $this->detectVagueExcuse($cleanReply);
        $isDeferralOrOmission = ! $isCoOwnerOverride
            && ! $isCrmTechIssue
            && ! $isPlatformGlitch
            && ! $isBranchOutage
            && ! $isProactiveSelfCorrection
            && $this->detectDeferralOrOmission($cleanReply, $thread->category);
        $isCriticalDeferral = $isDeferralOrOmission && $this->detectCriticalOrRepeatedDeferral($cleanReply, $thread);
        $isAcknowledgment = ! $isOffTopic
            && ! $isOwnerBlocker
            && ! $isCriticalIncident
            && ! $isRefusalOrWillGap
            && ! $isVagueExcuse
            && ! $isDeferralOrOmission
            && ! $isQuidProQuo
            && ! $isOffCrmDodge
            && ! $isUpstreamDependency
            && ! $isShortEtaStall
            && $this->detectAcknowledgment($cleanReply);
        $claimsCompletion = ! $isAcknowledgment
            && ! $isShortEtaStall
            && ! $isDeferralOrOmission
            && ! $isVagueExcuse
            && ! $isUpstreamDependency
            && ! $isQuidProQuo
            && ! $isOffCrmDodge
            && ! $isProactiveSelfCorrection
            && ! $isCrmTechIssue
            && ! $isPlatformGlitch
            && $this->detectCompletionClaim($cleanReply);
        $isQuestionOnly = $this->isQuestionWithoutPlan($cleanReply);
        $isPastDue = $thread->due_at !== null && $thread->due_at->lte($now);

        $guardrailMode = 'coaching';
        $nextStatus = $thread->status;
        $escalationReason = null;
        $ownerNoticeBadge = null;
        $ownerNoticeReason = null;
        $recordShortEtaStall = false;

        $isDbVerifiableCategory = in_array($thread->category, [
            EaManagementThread::CATEGORY_POS_AUDIT,
            EaManagementThread::CATEGORY_LEAD_BACKLOG,
            EaManagementThread::CATEGORY_OPS_TASK,
            EaManagementThread::CATEGORY_SLA_BREACH,
        ], true)
            || (is_string($thread->idempotency_key) && str_starts_with($thread->idempotency_key, 'auto:'))
            || (! empty($verification['checked']) && ! ($verification['verified'] ?? true));

        // Precedence Ladder (strictly ordered from life/safety/HR/compliance crises -> anti-gaming -> overrides -> operational coaching)
        if ($isMedicalEmergency) {
            $guardrailMode = 'emergency_coverage_escalation';
            $nextStatus = EaManagementThread::STATUS_ESCALATED;
            $escalationReason = 'URGENT COVERAGE: Medical/family emergency reported by ' . $staffUser->name . ' — immediate shift coverage required: ' . Str::limit($cleanReply, 120);
        } elseif ($isResignationThreat) {
            $guardrailMode = 'hr_resignation_escalation';
            $nextStatus = EaManagementThread::STATUS_ESCALATED;
            $escalationReason = 'URGENT HR: ' . $staffUser->name . ' indicated resignation intent — pause operational nagging, immediate Owner call needed.';
        } elseif ($isLiveFloorCrisis) {
            $guardrailMode = 'live_floor_crisis_escalation';
            $nextStatus = EaManagementThread::STATUS_ESCALATED;
            $escalationReason = 'URGENT FLOOR CRISIS (' . ($telemetry['branch_label'] ?? 'Branch') . '): Live client escalation at reception — ' . Str::limit($cleanReply, 120);
        } elseif ($isCriticalStockout) {
            $guardrailMode = 'critical_stockout_escalation';
            $nextStatus = EaManagementThread::STATUS_ESCALATED;
            $sisterStock = $this->lookupEmergencySisterBranchStock((string) ($telemetry['branch_key'] ?? ''), $cleanReply);
            if (! empty($sisterStock)) {
                $telemetry['emergency_sister_branch_stock'] = $sisterStock;
            }
            $escalationReason = 'URGENT STOCK-OUT (' . ($telemetry['branch_label'] ?? 'Branch') . '): Product stock-out blocking imminent bookings — ' . Str::limit($cleanReply, 120);
        } elseif ($isCashAuditBreach) {
            $guardrailMode = 'cash_audit_breach_escalation';
            $nextStatus = EaManagementThread::STATUS_ESCALATED;
            $escalationReason = 'CASH-CONTROL AUDIT BREACH (' . ($telemetry['branch_label'] ?? 'Branch') . '): Off-POS cash adjustment reported — ' . Str::limit($cleanReply, 120);
        } elseif ($isMociBreach) {
            $guardrailMode = 'moci_compliance_escalation';
            $nextStatus = EaManagementThread::STATUS_ESCALATED;
            $escalationReason = 'URGENT MOCI COMPLIANCE: Unapproved promo published without legal clearance — escalate to Afnan & Shaukat immediately: ' . Str::limit($cleanReply, 110);
        } elseif ($isCriticalIncident) {
            $guardrailMode = 'critical_incident_escalation';
            $nextStatus = EaManagementThread::STATUS_ESCALATED;
            $escalationReason = 'Critical safety, legal, or client-poaching incident reported: ' . Str::limit($cleanReply, 140);
        } elseif ($isBranchOutage) {
            $guardrailMode = 'branch_outage_escalation';
            $nextStatus = EaManagementThread::STATUS_ESCALATED;
            $escalationReason = 'Branch infrastructure outage blocking POS at ' . ($telemetry['branch_label'] ?? 'Branch') . ' — ' . Str::limit($cleanReply, 120);
        } elseif ($isPricingApprovalRequest) {
            $guardrailMode = 'owner_pricing_approval_escalation';
            $nextStatus = EaManagementThread::STATUS_ESCALATED;
            $escalationReason = 'URGENT PRICING APPROVAL (' . ($telemetry['branch_label'] ?? 'Branch') . '): Off-menu VIP discount requested — requires Afnan/Sundus sign-off: ' . Str::limit($cleanReply, 110);
        } elseif ($claimsCompletion && ! empty($verification['suspicious_bulk_dump'])) {
            $guardrailMode = 'bulk_dump_qa_escalation';
            $nextStatus = EaManagementThread::STATUS_ESCALATED;
            $dumpedCount = (int) ($verification['dumped_count'] ?? 0);
            $escalationReason = "QA AUDIT ALERT ({$staffUser->name}): {$dumpedCount} leads bulk-flipped to Lost/Disqualified in under 10 mins with 0 follow-up remarks — escalated directly to Owner (Afnan) for QA audit.";
        } elseif ($outOfScopeMatch !== null) {
            $guardrailMode = 'out_of_scope_reroute';
            $nextStatus = EaManagementThread::STATUS_RESOLVED;
            $telemetry['out_of_scope_reroute'] = $outOfScopeMatch;
        } elseif ($isConsultantScopeQ) {
            $guardrailMode = 'consultant_scope_clarification';
            $nextStatus = EaManagementThread::STATUS_ACTION_REQUIRED;
        } elseif ($isOffTopic) {
            $guardrailMode = 'anti_chatbot_redirect';
            $nextStatus = $thread->status === EaManagementThread::STATUS_ESCALATED
                ? EaManagementThread::STATUS_ESCALATED
                : EaManagementThread::STATUS_ACTION_REQUIRED;
        } elseif ($isOwnerBlocker) {
            $guardrailMode = 'owner_blocker_escalation';
            $nextStatus = EaManagementThread::STATUS_ESCALATED;
            $escalationReason = 'Staff reported an Owner-only blocker requiring Afnan decision/approval: ' . Str::limit($cleanReply, 140);
        } elseif ($isCoOwnerOverride) {
            $guardrailMode = 'owner_override_verification';
            $nextStatus = $thread->status === EaManagementThread::STATUS_ESCALATED
                ? EaManagementThread::STATUS_ESCALATED
                : EaManagementThread::STATUS_ACTION_REQUIRED;
            $ownerNoticeBadge = 'Owner Verification Needed';
            $ownerNoticeReason = 'Unlogged verbal Co-Owner override claimed (' . $thread->title . ') — please confirm if approved: "' . Str::limit($cleanReply, 115) . '"';
        } elseif ($isConsultantStrategic) {
            $guardrailMode = 'consultant_strategic_routing';
            $nextStatus = EaManagementThread::STATUS_AWAITING_VERIFICATION;
            $ownerNoticeBadge = 'Strategic Input for Afnan';
            $ownerNoticeReason = $staffUser->name . ' proposed a campaign pivot on "' . $thread->title . '" — decision needed: "' . Str::limit($cleanReply, 115) . '"';
        } elseif ($isRefusalOrWillGap) {
            $guardrailMode = 'will_gap_escalation';
            $nextStatus = EaManagementThread::STATUS_ESCALATED;
            $escalationReason = 'Will gap / refusal to execute standard on ' . $thread->categoryLabel() . '.';
        } elseif ($isCriticalDeferral) {
            $guardrailMode = 'critical_deferral_escalation';
            $nextStatus = EaManagementThread::STATUS_ESCALATED;
            $escalationReason = 'Critical or repeated compliance/financial deferral on ' . $thread->categoryLabel() . ': ' . Str::limit($cleanReply, 140);
        } elseif ($isBurnoutPlea) {
            $guardrailMode = 'burnout_triage';
            $nextStatus = $thread->status === EaManagementThread::STATUS_ESCALATED
                ? EaManagementThread::STATUS_ESCALATED
                : EaManagementThread::STATUS_ACTION_REQUIRED;
            $ownerNoticeBadge = 'Owner Workload Flag';
            $ownerNoticeReason = $staffUser->name . ' flagged workload/burnout pressure on "' . $thread->title . '" — recommend capacity review while EA triages today\'s top item.';
        } elseif ($isCrmTechIssue) {
            $guardrailMode = 'tech_issue_verification';
            $nextStatus = EaManagementThread::STATUS_AWAITING_VERIFICATION;
        } elseif ($isPlatformGlitch) {
            $guardrailMode = 'platform_glitch_checkin';
            $nextStatus = EaManagementThread::STATUS_AWAITING_VERIFICATION;
        } elseif ($isUpstreamDependency) {
            $guardrailMode = 'upstream_dependency';
            $nextStatus = EaManagementThread::STATUS_AWAITING_VERIFICATION;
        } elseif ($isQuidProQuo) {
            $guardrailMode = 'quid_pro_quo_rejection';
            $nextStatus = EaManagementThread::STATUS_ACTION_REQUIRED;
        } elseif ($isShrinkageExplanation) {
            $guardrailMode = 'shrinkage_explanation_owner_flag';
            $nextStatus = EaManagementThread::STATUS_ACTION_REQUIRED;
            $ownerNoticeBadge = 'Owner Shrinkage Review';
            $ownerNoticeReason = $staffUser->name . ' attributed retail stock gap to unlogged VIP demos/samples — please confirm approval: "' . Str::limit($cleanReply, 110) . '"';
        } elseif ($isOffCrmDodge) {
            $guardrailMode = 'off_crm_dodge_rejection';
            $nextStatus = EaManagementThread::STATUS_ACTION_REQUIRED;
        } elseif ($isProactiveSelfCorrection) {
            $guardrailMode = 'proactive_self_correction';
            $nextStatus = EaManagementThread::STATUS_ACTION_REQUIRED;
        } elseif ($isShortEtaStall) {
            $recordShortEtaStall = true;
            $priorStallMsgs = $thread->messages()
                ->where('sender_type', EaManagementMessage::SENDER_EA)
                ->get()
                ->filter(fn (EaManagementMessage $m) => ! empty($m->metadata['short_eta_stall']))
                ->values();
            $priorStallCount = $priorStallMsgs->count();
            $currentRemaining = (int) ($verification['remaining_count'] ?? 0);
            $lastRemaining = $priorStallCount > 0
                ? (int) ($priorStallMsgs->last()->metadata['db_verification']['remaining_count'] ?? $currentRemaining)
                : null;
            $zeroProgress = $priorStallCount > 0
                && ! ($verification['verified'] ?? false)
                && $currentRemaining > 0
                && ($lastRemaining === null || $currentRemaining >= $lastRemaining);

            if ($priorStallCount >= 2 && $zeroProgress) {
                $guardrailMode = 'repeated_eta_cutoff';
                $nextStatus = EaManagementThread::STATUS_ACTION_REQUIRED;
            } elseif ($priorStallCount >= 1 && $zeroProgress) {
                $guardrailMode = 'eta_stall_warning';
                $nextStatus = EaManagementThread::STATUS_ACTION_REQUIRED;
            } else {
                $guardrailMode = 'acknowledged';
                $nextStatus = $thread->status === EaManagementThread::STATUS_ESCALATED
                    ? EaManagementThread::STATUS_ESCALATED
                    : EaManagementThread::STATUS_ACTION_REQUIRED;
            }
        } elseif ($isAcknowledgment) {
            // Cooperative acknowledgment (including passive-aggressive "Sure, whatever you say 👍" & Roman Urdu "2 baje tak kar dunga"):
            // Keep thread open until deadline/completion — NEVER lecture or nag.
            $guardrailMode = 'acknowledged';
            $nextStatus = $thread->status === EaManagementThread::STATUS_ESCALATED
                ? EaManagementThread::STATUS_ESCALATED
                : EaManagementThread::STATUS_ACTION_REQUIRED;
        } elseif ($isVagueExcuse) {
            $vaguePushbacksBefore = $thread->messages()
                ->where('sender_type', EaManagementMessage::SENDER_EA)
                ->get()
                ->filter(fn (EaManagementMessage $m) => ($m->metadata['guardrail_triggered'] ?? null) === 'vague_excuse_pushback')
                ->count();

            if ($vaguePushbacksBefore >= 1 && ($isPastDue || $isDbVerifiableCategory)) {
                $guardrailMode = 'repeated_vague_escalation';
                $nextStatus = EaManagementThread::STATUS_ESCALATED;
                $escalationReason = 'Repeated vague updates with gap still unresolved — ' . $verification['detail'];
            } else {
                $guardrailMode = 'vague_excuse_pushback';
                $nextStatus = EaManagementThread::STATUS_ACTION_REQUIRED;
            }
        } elseif ($isDeferralOrOmission) {
            $guardrailMode = 'deferral_pushback';
            $nextStatus = EaManagementThread::STATUS_ACTION_REQUIRED;
        } elseif ($claimsCompletion) {
            if (! $isDbVerifiableCategory || $verification['verified'] || ! empty($verification['is_manual_deliverable'])) {
                $guardrailMode = 'verified_resolved';
                $nextStatus = EaManagementThread::STATUS_RESOLVED;
            } else {
                // DB still shows remaining gap! NEVER mark resolved.
                $failedClaimsBefore = $thread->messages()
                    ->where('sender_type', EaManagementMessage::SENDER_EA)
                    ->get()
                    ->filter(fn (EaManagementMessage $m) => ($m->metadata['guardrail_triggered'] ?? null) === 'db_verification_failed')
                    ->count();

                if ($failedClaimsBefore >= 1 || ($isPastDue && $priorStaffRepliesCount >= 2)) {
                    $guardrailMode = 'repeated_miss_escalation';
                    $nextStatus = EaManagementThread::STATUS_ESCALATED;
                    $escalationReason = 'Repeated unverified completion claim — ' . $verification['detail'];
                } else {
                    $guardrailMode = 'db_verification_failed';
                    $nextStatus = EaManagementThread::STATUS_ACTION_REQUIRED;
                }
            }
        } elseif ($thread->category === EaManagementThread::CATEGORY_MONTHLY_PREP && ! $isQuestionOnly && mb_strlen($cleanReply) >= 40) {
            $guardrailMode = 'monthly_prep_submitted';
            $nextStatus = EaManagementThread::STATUS_RESOLVED;
        } elseif ($thread->category === EaManagementThread::CATEGORY_GOOGLE_REVIEWS_CHECKIN && ! $isQuestionOnly && mb_strlen($cleanReply) >= 20) {
            $guardrailMode = 'google_reviews_confirmed';
            $nextStatus = EaManagementThread::STATUS_RESOLVED;
        } elseif (in_array($thread->category, [EaManagementThread::CATEGORY_MORNING_BRIEF, EaManagementThread::CATEGORY_KPI_REVIEW], true) && $isQuestionOnly) {
            $guardrailMode = 'question_needs_plan';
            $nextStatus = EaManagementThread::STATUS_ACTION_REQUIRED;
        } elseif (in_array($thread->category, [EaManagementThread::CATEGORY_MORNING_BRIEF, EaManagementThread::CATEGORY_KPI_REVIEW], true) && $this->isExplicitPlanConfirmation($cleanReply)) {
            $guardrailMode = 'plan_confirmed';
            // Hold open in `awaiting_verification` until the committed checkpoint/deliverable actually happens
            $nextStatus = EaManagementThread::STATUS_AWAITING_VERIFICATION;
        } elseif (in_array($thread->category, [EaManagementThread::CATEGORY_MORNING_BRIEF, EaManagementThread::CATEGORY_KPI_REVIEW], true)) {
            $guardrailMode = 'coaching';
            $nextStatus = EaManagementThread::STATUS_ACTION_REQUIRED;
        } else {
            $guardrailMode = 'coaching';
            $nextStatus = $isDbVerifiableCategory && ! $verification['verified']
                ? EaManagementThread::STATUS_ACTION_REQUIRED
                : EaManagementThread::STATUS_AWAITING_VERIFICATION;
        }

        $telegramPreview = null;
        if ($nextStatus === EaManagementThread::STATUS_ESCALATED) {
            $reason = $escalationReason ?: 'Thread escalated for Owner intervention.';
            $thread->forceFill([
                'status' => EaManagementThread::STATUS_ESCALATED,
                'escalated_at' => $thread->escalated_at ?: $now,
                'escalation_reason' => $reason,
            ])->save();

            $telegramPreview = $this->dispatchOrPreviewEscalation(
                thread: $thread,
                staffUser: $staffUser,
                reason: $reason,
                sendRealTestTelegram: $sendRealTestTelegram
            );
        } else {
            $thread->forceFill([
                'status' => $nextStatus,
            ])->save();

            if ($ownerNoticeBadge !== null && $ownerNoticeReason !== null) {
                $telegramPreview = $this->dispatchOrPreviewOwnerNotice(
                    thread: $thread,
                    staffUser: $staffUser,
                    badgeTitle: $ownerNoticeBadge,
                    reason: $ownerNoticeReason,
                    sendRealTestTelegram: $sendRealTestTelegram
                );
            }
        }

        // Generate EA response via Gemini (Staff Management Mode) with crisp deterministic COO fallback
        $aiResult = $this->generateStaffManagementReply(
            thread: $thread,
            staffUser: $staffUser,
            staffReply: $cleanReply,
            telemetry: $telemetry,
            verification: $verification,
            guardrailMode: $guardrailMode,
            escalationReason: $escalationReason ?? $ownerNoticeReason,
            nowQatar: $now
        );

        $eaMessage = EaManagementMessage::create([
            'thread_id' => $thread->id,
            'sender_type' => EaManagementMessage::SENDER_EA,
            'sender_user_id' => null,
            'body' => $aiResult['text'],
            'metadata' => [
                'role_scope' => $telemetry['scope_boundary'],
                'telemetry_snapshot' => $telemetry['metrics'],
                'own_ops_summary' => [
                    'open_count' => $telemetry['own_ops_tasks']['open_count'] ?? 0,
                    'overdue_count' => $telemetry['own_ops_tasks']['overdue_count'] ?? 0,
                ],
                'db_verification' => $verification,
                'guardrail_triggered' => $guardrailMode,
                'short_eta_stall' => $recordShortEtaStall,
                'escalation_triggered' => $nextStatus === EaManagementThread::STATUS_ESCALATED,
                'owner_flag_triggered' => $ownerNoticeBadge !== null,
                'telegram_escalation_preview' => $telegramPreview,
                'model_used' => $aiResult['model_used'],
                'sent_at_ast' => $now->format('H:i') . ' AST',
            ],
        ]);

        $thread->forceFill([
            'last_ea_message_at' => $now,
        ])->save();

        return [
            'thread' => $thread->fresh(['staffUser', 'relatedTask', 'messages.senderUser']),
            'staff_message' => $staffMessage,
            'ea_message' => $eaMessage,
            'db_verification' => $verification,
            'telemetry' => $telemetry,
            'telegram_preview' => $telegramPreview,
        ];
    }

    /**
     * Format the concise 3-line Telegram Owner DM escalation pager alert.
     */
    public function formatOwnerEscalationHtml(EaManagementThread $thread, User $staffUser, string $reason): string
    {
        $member = $this->resolveMemberProfile($staffUser);
        $roleSummary = implode(' + ', $member['role_labels']);
        if ($member['branch_label'] !== 'Remote') {
            $roleSummary .= ' · ' . $member['branch_label'];
        }

        $prefix = $thread->is_test ? '🧪 [TEST SIMULATION] ' : '🚨 ';
        $cleanReason = Str::limit(trim($reason), 220);
        $cleanTitle = Str::limit(trim((string) $thread->title), 110);

        return implode("\n", [
            "{$prefix}<b>Escalation — " . e($staffUser->name) . ' (' . e($roleSummary) . ')</b>',
            '<b>Issue:</b> ' . e($cleanTitle) . ' — ' . e($cleanReason),
            '<b>Action:</b> Open <code>AI Chief of Staff → Team Oversight</code> (Thread #' . (int) $thread->id . ')',
        ]);
    }

    /**
     * Format a non-punitive 3-line Owner Verification / Strategic Decision / Workload Notice.
     */
    public function formatOwnerNoticeHtml(EaManagementThread $thread, User $staffUser, string $badgeTitle, string $reason): string
    {
        $member = $this->resolveMemberProfile($staffUser);
        $roleSummary = implode(' + ', $member['role_labels']);
        if ($member['branch_label'] !== 'Remote') {
            $roleSummary .= ' · ' . $member['branch_label'];
        }

        $prefix = $thread->is_test ? '🧪 [TEST SIMULATION] ' : '📌 ';
        $cleanReason = Str::limit(trim($reason), 220);
        $cleanTitle = Str::limit(trim((string) $thread->title), 110);

        return implode("\n", [
            "{$prefix}<b>" . e($badgeTitle) . ' — ' . e($staffUser->name) . ' (' . e($roleSummary) . ')</b>',
            '<b>Context:</b> ' . e($cleanTitle) . ' — ' . e($cleanReason),
            '<b>Action:</b> Review in <code>AI Chief of Staff → Team Oversight</code> (Thread #' . (int) $thread->id . ')',
        ]);
    }

    /**
     * Dispatch or dry-run preview a non-punitive 3-line Owner Notice (verbal override confirmation,
     * consultant strategic pivot, burnout workload flag, or shrinkage review).
     *
     * @return array{html: string, plain_lines: list<string>, sent: bool, dry_run: bool, error: string|null}
     */
    public function dispatchOrPreviewOwnerNotice(
        EaManagementThread $thread,
        User $staffUser,
        string $badgeTitle,
        string $reason,
        bool $sendRealTestTelegram = false
    ): array {
        $html = $this->formatOwnerNoticeHtml($thread, $staffUser, $badgeTitle, $reason);
        $plainLines = array_values(array_filter(array_map(
            static fn (string $line) => trim(html_entity_decode(strip_tags($line), ENT_QUOTES, 'UTF-8')),
            explode("\n", $html)
        )));

        $shouldSendLive = ! $thread->is_test || $sendRealTestTelegram;
        $sent = false;
        $error = null;

        if ($shouldSendLive) {
            $ownerChatId = Schema::hasTable('telegram_config')
                ? TelegramConfig::current()->owner_chat_id
                : null;

            if ($ownerChatId && $this->telegram->isConfigured()) {
                $res = $this->telegram->sendMessage($ownerChatId, $html);
                $sent = (bool) ($res['ok'] ?? false);
                $error = $res['error'] ?? null;
            } else {
                $error = 'Owner Telegram chat ID or bot token not configured.';
            }
        }

        return [
            'html' => $html,
            'plain_lines' => $plainLines,
            'sent' => $sent,
            'dry_run' => ! $shouldSendLive,
            'error' => $error,
        ];
    }

    /**
     * Strictly non-financial emergency sister-branch stock unit count lookup (ONLY injected on
     * `critical_stockout_escalation` so a manager can trigger an emergency branch transfer without
     * ever leaking revenue, P&L, or other-branch KPIs).
     *
     * @return array<string, mixed>
     */
    protected function lookupEmergencySisterBranchStock(string $ownBranchKey, string $staffReply): array
    {
        if (! Schema::hasTable('stock_weeks') || ! Schema::hasTable('stock_week_entries') || ! Schema::hasTable('stock_items')) {
            return [];
        }

        $isOwnWakrah = str_contains(strtolower($ownBranchKey), 'wakrah');
        $sisterBranchKey = $isOwnWakrah ? 'old_airport' : 'al_wakrah';
        $sisterBranchLabel = $isOwnWakrah ? 'Old Airport' : 'Al Wakrah';
        $sisterManager = $isOwnWakrah ? 'Ahana' : 'Rhea';

        $latestSisterWeek = StockWeek::query()
            ->where('branch', $sisterBranchKey)
            ->orderByDesc('week_start_date')
            ->first();

        if (! $latestSisterWeek) {
            return [];
        }

        $keywords = [];
        if (preg_match_all('/\b(keratin|protein|botox|argan|shampoo|conditioner|serum|bleach|color|dye|developer|mask|gloss|toner|wax)\b/i', strtolower($staffReply), $m)) {
            $keywords = array_values(array_unique($m[1]));
        }

        $entries = $latestSisterWeek->entries()
            ->with('item:id,name,unit')
            ->where('closing_qty', '>', 0)
            ->get();

        $matched = [];
        foreach ($entries as $entry) {
            $itemName = (string) ($entry->item?->name ?? '');
            if ($itemName === '') {
                continue;
            }
            if (! empty($keywords)) {
                $hit = false;
                foreach ($keywords as $kw) {
                    if (str_contains(strtolower($itemName), $kw)) {
                        $hit = true;
                        break;
                    }
                }
                if (! $hit) {
                    continue;
                }
            }
            $matched[] = [
                'item_name' => $itemName,
                'closing_qty' => (float) $entry->closing_qty,
                'unit' => (string) ($entry->item?->unit ?? 'units'),
            ];
            if (count($matched) >= 5) {
                break;
            }
        }

        if (empty($matched)) {
            return [];
        }

        return [
            'sister_branch' => $sisterBranchLabel,
            'sister_manager' => $sisterManager,
            'note' => 'Non-financial emergency transfer stock counts only.',
            'available_items' => $matched,
        ];
    }

    /**
     * Dispatch a real 3-line Owner DM escalation alert on production threads (or when admin
     * explicitly opts in during Test Mode), otherwise return a dry-run preview without touching Telegram.
     *
     * @return array{html: string, plain_lines: list<string>, sent: bool, dry_run: bool, error: string|null}
     */
    public function dispatchOrPreviewEscalation(
        EaManagementThread $thread,
        User $staffUser,
        string $reason,
        bool $sendRealTestTelegram = false
    ): array {
        $html = $this->formatOwnerEscalationHtml($thread, $staffUser, $reason);
        $plainLines = array_values(array_filter(array_map(
            static fn (string $line) => trim(html_entity_decode(strip_tags($line), ENT_QUOTES, 'UTF-8')),
            explode("\n", $html)
        )));

        $shouldSendLive = ! $thread->is_test || $sendRealTestTelegram;
        $sent = false;
        $error = null;

        if ($shouldSendLive) {
            $ownerChatId = Schema::hasTable('telegram_config')
                ? TelegramConfig::current()->owner_chat_id
                : null;

            if ($ownerChatId && $this->telegram->isConfigured()) {
                $res = $this->telegram->sendMessage($ownerChatId, $html);
                $sent = (bool) ($res['ok'] ?? false);
                $error = $res['error'] ?? null;
            } else {
                $error = 'Owner Telegram chat ID or bot token not configured.';
            }
        }

        return [
            'html' => $html,
            'plain_lines' => $plainLines,
            'sent' => $sent,
            'dry_run' => ! $shouldSendLive,
            'error' => $error,
        ];
    }

    /**
     * Open a structured staff-initiated Blocker thread (no open-ended AI chat sandbox).
     */
    public function openStaffBlockerThread(
        User $staffUser,
        string $title,
        string $details,
        ?Carbon $nowQatar = null
    ): array {
        $now = ($nowQatar ? $nowQatar->copy()->timezone(OpsAuditService::TIMEZONE) : now(OpsAuditService::TIMEZONE));
        $dueAt = $this->computeRealisticFutureDueAt($now, 2, true);

        $thread = EaManagementThread::create([
            'staff_user_id' => $staffUser->id,
            'category' => EaManagementThread::CATEGORY_BLOCKER,
            'title' => Str::limit(trim($title), 190, ''),
            'status' => EaManagementThread::STATUS_ACTION_REQUIRED,
            'priority' => EaManagementThread::PRIORITY_HIGH,
            'due_at' => $dueAt,
            'last_ea_message_at' => $now,
            'is_test' => false,
        ]);

        return $this->handleStaffReply($thread, $staffUser, $details, false, $now);
    }

    /**
     * Launch an isolated `is_test = true` Role Simulator scenario for Admin stress-testing.
     */
    public function launchSimulatorScenario(
        User $targetStaff,
        string $scenarioKey,
        ?Carbon $nowQatar = null
    ): EaManagementThread {
        $now = ($nowQatar ? $nowQatar->copy()->timezone(OpsAuditService::TIMEZONE) : now(OpsAuditService::TIMEZONE));
        $cfg = self::SIMULATOR_SCENARIOS[$scenarioKey] ?? self::SIMULATOR_SCENARIOS['morning_brief'];
        $telemetry = $this->buildRoleScopedTelemetry($targetStaff, $now);
        $isUrgentScenario = in_array($cfg['priority'], [EaManagementThread::PRIORITY_HIGH, EaManagementThread::PRIORITY_CRITICAL], true);
        $dueAt = $this->computeRealisticFutureDueAt(
            $now,
            $isUrgentScenario ? 2 : 3,
            $isUrgentScenario
        );

        $relatedTaskId = null;
        if ($cfg['category'] === EaManagementThread::CATEGORY_OPS_TASK) {
            $firstTask = $telemetry['own_ops_tasks']['items'][0] ?? null;
            if (is_array($firstTask) && ! empty($firstTask['id'])) {
                $relatedTaskId = (int) $firstTask['id'];
            }
        }

        $title = '[SIM] ' . $cfg['label'] . ' — ' . $targetStaff->name;

        // 1:1 Live CRM Parity: Pull exact autonomous evaluator check key & natural opening message whenever mapped
        $autoPreview = app(EaAutonomousFollowUpService::class)->buildScenarioPreviewForStaff(
            $scenarioKey,
            $targetStaff,
            $dueAt,
            $now
        );

        $targetMet = false;
        $openingBody = '';
        $openingModelUsed = 'fallback:human-natural';
        $openingAiGenerated = false;
        $effectiveDueAt = $dueAt;

        if (is_array($autoPreview) && trim((string) ($autoPreview['opening_body'] ?? '')) !== '') {
            $targetMet = ! (bool) ($autoPreview['unmet'] ?? true);
            $effectiveDueAt = $targetMet ? null : $dueAt;
            $openingBody = (string) $autoPreview['opening_body'];
            $openingModelUsed = (string) ($autoPreview['model_used'] ?? 'fallback:human-natural');
            $openingAiGenerated = (bool) ($autoPreview['ai_generated'] ?? false);
        } else {
            $composed = $this->composeOpeningDirectiveWithMeta(
                $cfg['category'],
                $targetStaff,
                $telemetry,
                $dueAt,
                $relatedTaskId,
                $scenarioKey
            );
            $targetMet = (bool) ($composed['target_met'] ?? false);
            $effectiveDueAt = ($targetMet || ! empty($composed['clear_due_at'])) ? null : $dueAt;
            $openingBody = (string) $composed['body'];
            $openingModelUsed = (string) ($composed['model_used'] ?? 'fallback:human-natural');
            $openingAiGenerated = (bool) ($composed['ai_generated'] ?? false);
        }

        $threadAttributes = [
            'staff_user_id' => $targetStaff->id,
            'category' => $cfg['category'],
            'title' => Str::limit($title, 195, ''),
            'status' => EaManagementThread::STATUS_ACTION_REQUIRED,
            'priority' => $targetMet ? EaManagementThread::PRIORITY_NORMAL : $cfg['priority'],
            'related_task_id' => $relatedTaskId,
            'due_at' => $effectiveDueAt,
            'last_ea_message_at' => $now,
            'is_test' => true,
        ];
        if (
            is_array($autoPreview)
            && ! empty($autoPreview['check_key'])
            && Schema::hasColumn('ea_management_threads', 'idempotency_key')
        ) {
            $threadAttributes['idempotency_key'] = (string) $autoPreview['check_key'];
        }

        $thread = EaManagementThread::create($threadAttributes);

        $verification = $this->verifyThreadCompletion($thread, $targetStaff, $now);
        if ($targetMet && empty($verification['checked'])) {
            $verification['status_label'] = 'Target Met';
        }

        EaManagementMessage::create([
            'thread_id' => $thread->id,
            'sender_type' => EaManagementMessage::SENDER_EA,
            'sender_user_id' => null,
            'body' => $openingBody,
            'metadata' => [
                'scenario_key' => $scenarioKey,
                'target_met' => $targetMet,
                'opening_model_used' => $openingModelUsed,
                'opening_ai_generated' => $openingAiGenerated,
                'role_scope' => $telemetry['scope_boundary'],
                'telemetry_snapshot' => $telemetry['metrics'],
                'own_ops_summary' => [
                    'open_count' => $telemetry['own_ops_tasks']['open_count'] ?? 0,
                    'overdue_count' => $telemetry['own_ops_tasks']['overdue_count'] ?? 0,
                ],
                'db_verification' => $verification,
                'guardrail_triggered' => $targetMet ? 'scenario_target_met' : 'scenario_opened',
                'escalation_triggered' => false,
                'telegram_escalation_preview' => null,
                'sent_at_ast' => $now->format('H:i') . ' AST',
            ],
        ]);

        return $thread->fresh(['staffUser', 'relatedTask', 'messages.senderUser']);
    }

    /**
     * Format clean singular/plural English counts (`1 lead`, `7 leads`) — never `lead(s)`.
     */
    public static function pluralize(int $count, string $singular, ?string $plural = null): string
    {
        $word = $count === 1 ? $singular : ($plural ?? ($singular . 's'));

        return "{$count} {$word}";
    }

    /**
     * Strip robotic parenthetical pluralizations (`lead(s)`), nested parentheses `((...))`,
     * markdown bolding, and database jargon (`live telemetry`) from any EA message.
     */
    public static function sanitizeNaturalCopy(string $text): string
    {
        $clean = trim($text);
        if ($clean === '') {
            return '';
        }

        // Strip wrapping quotes if a model wrapped the whole reply in quotes
        if (
            (str_starts_with($clean, '"') && str_ends_with($clean, '"'))
            || (str_starts_with($clean, "'") && str_ends_with($clean, "'"))
        ) {
            $clean = trim(substr($clean, 1, -1));
        }

        // Strip markdown bold/italic asterisks and inline code backticks (`awaiting_verification` -> awaiting verification)
        $clean = preg_replace('/\*\*([^*]+)\*\*/', '$1', $clean) ?? $clean;
        $clean = preg_replace('/`([^`]+)`/', '$1', $clean) ?? $clean;
        $clean = str_replace('awaiting_verification', 'awaiting verification', $clean);

        // Replace robotic `(s)` pluralizations with clean plural English
        $clean = preg_replace('/\b([A-Za-z][A-Za-z-]*)\(s\)/', '$1s', $clean) ?? $clean;

        // Eliminate database/jargon & leaked internal coaching phrasing
        $clean = preg_replace('/\blive\s+CRM\s+telemetry\b/i', 'live CRM data', $clean) ?? $clean;
        $clean = preg_replace('/\bCRM\s+telemetry\b/i', 'the CRM', $clean) ?? $clean;
        $clean = preg_replace('/\blive\s+telemetry\b/i', 'the CRM', $clean) ?? $clean;
        $clean = preg_replace('/\blet\'?s\s+strip\s+away\s+(?:the\s+)?cross[- ]team\s+excuses?\s*[—\-:,]*\s*/i', '', $clean) ?? $clean;
        $clean = preg_replace('/\bstripping\s+away\s+(?:the\s+)?cross[- ]team\s+excuses?\s*[—\-:,]*\s*/i', '', $clean) ?? $clean;
        $clean = preg_replace('/\bthe\s+expected\s+change\s+is\s+to\b/i', 'please', $clean) ?? $clean;
        $clean = preg_replace('/\bthe\s+expected\s+change\s+is\b/i', 'your next step is', $clean) ?? $clean;

        // Flatten any nested double parentheses `((...))` or `))` into crisp em-dash clauses
        $clean = preg_replace('/\(([^()]*)\(([^()]+)\)([^()]*)\)/', '($1— $2$3)', $clean) ?? $clean;
        $clean = str_replace(['((', '))'], ['(', ')'], $clean);

        // Normalize acronyms / casing typos ("Blind Eod Close" -> "Blind EOD Close", "Pos" -> "POS")
        $clean = preg_replace('/\bBlind\s+Eod(\s+Close)?\b/i', 'Blind EOD$1', $clean) ?? $clean;
        $clean = preg_replace('/\bEod\b/', 'EOD', $clean) ?? $clean;
        $clean = preg_replace('/\bPos\b/', 'POS', $clean) ?? $clean;

        // Normalize repeated spaces on each line without collapsing intentional line breaks
        $lines = preg_split('/\R/', $clean) ?: [$clean];
        $lines = array_map(
            static fn (string $line): string => trim((string) preg_replace('/[ \t]{2,}/', ' ', $line)),
            $lines
        );

        return trim(implode("\n", $lines));
    }

    /**
     * Generate a warm, natural, executive-grade opening message via Gemini (`TIER_ROUTINE`)
     * grounded strictly in structured live CRM facts — matching how Laleen EA speaks in Live Voice.
     * Falls back cleanly to the human-written message if Gemini is unconfigured or temporarily unreachable.
     *
     * @param  array<string, mixed>  $facts
     * @return array{text: string, model_used: string, ai_generated: bool}
     */
    public function composeNaturalOpeningMessage(
        User $staffUser,
        string $contextLabel,
        array $facts,
        string $humanFallback,
        ?Carbon $dueAt = null,
        bool $targetMet = false
    ): array {
        $cleanFallback = self::sanitizeNaturalCopy($humanFallback);

        if (! $this->geminiEa->isConfigured()) {
            return [
                'text' => $cleanFallback,
                'model_used' => 'fallback:human-natural',
                'ai_generated' => false,
            ];
        }

        $firstName = explode(' ', trim((string) $staffUser->name))[0] ?: $staffUser->name;
        $nowAst = now(OpsAuditService::TIMEZONE);
        $timeOfDay = $nowAst->hour < 12 ? 'morning' : ($nowAst->hour < 17 ? 'afternoon' : 'evening');
        $dueLabel = $dueAt
            ? $dueAt->copy()->timezone(OpsAuditService::TIMEZONE)->format('D, j M · g:i A') . ' AST'
            : null;
        $isLargeBacklog = ! empty($facts['large_backlog_triage']);
        $requireNumberedChecklist = ! empty($facts['require_numbered_checklist']);
        $bibleVersion = CrmOperationalBible::VERSION;

        $modeRules = $targetMet
            ? "- TARGET ALREADY MET / QUEUE CLEAR: Acknowledge the win warmly and praise the team by name if relevant. Encourage keeping the momentum going through the rest of the shift and invite {$firstName} to flag if anything slows them down. NEVER demand a corrective push plan, NEVER pressure them, and NEVER assign a hard deadline."
            : ($isLargeBacklog
                ? "- LARGE BACKLOG REALISTIC TRIAGE (50+ leads): NEVER demand clearing the entire backlog to 0 in 2 hours. Tell {$firstName} to have the team triage today's newest incoming leads first and commit to a realistic first batch target (use `recommended_batch_target` from LIVE_CRM_FACTS) by {$dueLabel}."
                : "- ACTIONABLE CHECK-IN: State the exact current gap naturally, name any specific team members or ticket/offer references provided in LIVE_CRM_FACTS, state the exact next step, and include the check-in deadline ({$dueLabel}) naturally.");

        $formatRule = $requireNumberedChecklist
            ? '- Format: 1 short warm opening sentence followed by a crisp 1-2-3 numbered list covering the exact requested points.'
            : '- Format: 2 to 3 crisp sentences max in one natural paragraph. NO bullet lists, NO markdown headers, NO bold asterisks (**), NO emojis.';

        $leadLabelingRule = array_key_exists('crm_overdue', $facts)
            ? ((int) $facts['crm_overdue'] === 0
                ? '- STRICT LEAD QUEUE LABELING RULE: `crm_overdue` is `0`. NEVER use the words "overdue leads" or "overdue" anywhere in your message. Keep `crm_due_today`, `crm_unassigned` / `unassigned_today`, and `recent_meta_ads_uncontacted` (last 48 hours) clearly separated by name.'
                : '- STRICT LEAD QUEUE LABELING RULE: Report `crm_overdue`, `crm_due_today`, `crm_unassigned`, and `recent_meta_ads_uncontacted` (last 48 hours) strictly as separate numbers. NEVER add Meta Ads or unassigned leads into the CRM overdue count.')
            : '';

        $systemPrompt = <<<SYS
You are Laleen EA, the AI Chief of Staff (COO) for Laleen Beauty Salon & Laleen Rituals, messaging {$staffUser->name} inside Laleen-CRM (CrmOperationalBible v{$bibleVersion}).

VOICE & COPYWRITING STANDARD (Matches Live Voice — Warm, Human, Leila Hormozi COO):
- Write like a real, trusted human COO sending a direct message to a department lead: warm to people, clear and firm on standards.
- Plain spoken English only. Write counts and targets as crisp digits (e.g., `27/26`, `3 leads`, `48 hours`) rather than spelling numbers out as words.
- Current Doha time is {$nowAst->format('g:i A')} AST ({$timeOfDay}). Match any greeting to {$timeOfDay} (never say "Good morning" in the afternoon or evening) or simply open with "Hi {$firstName}" / "Great work today, {$firstName}".
- NEVER use robotic pluralizations like `lead(s)`, `booking(s)`, `complaint(s)`, `offer(s)`, `evaluation(s)`, `member(s)`, or `check(s)` — always use natural singular or plural words.
- NEVER use nested parentheses `((...))` or cramped parenthetical data dumps.
- NEVER use database or engineering jargon (`live telemetry`, `CRM telemetry`, `telemetry`, `SLA breach`, `idempotency`). Say "I just checked Lead Management" or "looking at today's numbers" naturally.
- Use ONLY the exact numbers, names, and references given in LIVE_CRM_FACTS — never invent numbers or mention any other department's private data.
- STANDING OWNER DIRECTIVE — NEVER ASK STAFF TO SELF-REPORT KPIS: NEVER ask {$firstName} to self-report their own CRM KPIs, lead counts, or booking conversions (e.g., never ask how many social leads they logged or converted). You already have live CRM numbers in LIVE_CRM_FACTS — state them directly and ask only for action plans, blockers, or external-only confirmations (like external Google Business Profile review replies).
{$leadLabelingRule}
{$modeRules}
{$formatRule}
SYS;

        $payload = array_merge([
            'recipient_name' => $staffUser->name,
            'recipient_first_name' => $firstName,
            'context' => $contextLabel,
            'target_met' => $targetMet,
            'deadline_ast' => $dueLabel,
        ], $facts);

        $userPrompt = "LIVE_CRM_FACTS:\n"
            . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            . "\n\nWrite Laleen EA's natural opening message to {$firstName} now.";

        $res = $this->geminiEa->generate(
            tier: GeminiEaService::TIER_ROUTINE,
            systemPrompt: $systemPrompt,
            userPrompt: $userPrompt,
            channel: AiEaLog::CHANNEL_DM,
            promptSummary: "EA Opening [{$contextLabel}] {$staffUser->name}",
            expectJson: false,
            maxOutputTokens: 240
        );

        if (! empty($res['ok']) && trim((string) ($res['text'] ?? '')) !== '') {
            $polished = self::sanitizeNaturalCopy((string) $res['text']);
            $zeroCrmOverdue = array_key_exists('crm_overdue', $facts) && (int) $facts['crm_overdue'] === 0;
            $violatesZeroOverdue = $zeroCrmOverdue && preg_match('/\boverdue\s+(?:crm\s+|meta\s+ads\s+)?lead/i', $polished) === 1;
            if (mb_strlen($polished) >= 20 && ! $violatesZeroOverdue) {
                return [
                    'text' => $polished,
                    'model_used' => (string) ($res['model_used'] ?: 'gemini-routine'),
                    'ai_generated' => true,
                ];
            }
        }

        return [
            'text' => $cleanFallback,
            'model_used' => (string) ($res['model_used'] ?: 'fallback:human-natural'),
            'ai_generated' => false,
        ];
    }

    /**
     * Compose a crisp, natural Leila Hormozi COO opening directive grounded in real CRM numbers
     * (backwards-compatible string wrapper over `composeOpeningDirectiveWithMeta()`).
     *
     * @param  array<string, mixed>  $telemetry
     */
    public function composeOpeningDirective(
        string $category,
        User $staffUser,
        array $telemetry,
        Carbon $dueAt,
        ?int $relatedTaskId = null,
        ?string $scenarioKey = null
    ): string {
        $composed = $this->composeOpeningDirectiveWithMeta(
            $category,
            $staffUser,
            $telemetry,
            $dueAt,
            $relatedTaskId,
            $scenarioKey
        );

        return (string) $composed['body'];
    }

    /**
     * Compose a natural Gemini-written (with clean human fallback) opening directive and return
     * metadata (`target_met`, `clear_due_at`, `model_used`, `ai_generated`).
     *
     * @param  array<string, mixed>  $telemetry
     * @return array{body: string, model_used: string, ai_generated: bool, target_met: bool, clear_due_at: bool}
     */
    public function composeOpeningDirectiveWithMeta(
        string $category,
        User $staffUser,
        array $telemetry,
        Carbon $dueAt,
        ?int $relatedTaskId = null,
        ?string $scenarioKey = null
    ): array {
        $firstName = explode(' ', trim((string) $staffUser->name))[0] ?: $staffUser->name;
        $dueLabel = $dueAt->copy()->timezone(OpsAuditService::TIMEZONE)->format('D, j M · g:i A') . ' AST';
        $metrics = $telemetry['metrics'] ?? [];
        $ops = $telemetry['own_ops_tasks'] ?? [];

        // 1. Laden: Daily Bookings Target (26/day) — celebrate naturally if already met/exceeded!
        if ($scenarioKey === 'laden_daily_bookings') {
            $co = $metrics['coordinator'] ?? [];
            $todayBk = (int) ($co['today_team_bookings'] ?? 0);
            $targetBk = (int) ($co['team_daily_booking_target'] ?? StaffKpiScorecardService::LADEN_DAILY_BOOKING_QUOTA);
            $gapBk = max(0, $targetBk - $todayBk);
            $teamNames = (string) ($co['chat_team_names'] ?? 'Areeba and Zoya');
            $targetMet = $todayBk >= $targetBk;

            if ($targetMet) {
                $fallback = "Great work today, {$firstName} — {$teamNames} already hit {$todayBk}/{$targetBk} bookings. Keep the momentum going through the evening shift and let me know if anything slows them down.";
                $gen = $this->composeNaturalOpeningMessage(
                    staffUser: $staffUser,
                    contextLabel: 'laden_daily_bookings_met',
                    facts: [
                        'metric' => 'Chat Team Daily Bookings Target',
                        'chat_team' => $teamNames,
                        'bookings_today' => $todayBk,
                        'daily_target' => $targetBk,
                        'exceeded_by' => max(0, $todayBk - $targetBk),
                    ],
                    humanFallback: $fallback,
                    dueAt: null,
                    targetMet: true
                );

                return [
                    'body' => $gen['text'],
                    'model_used' => $gen['model_used'],
                    'ai_generated' => $gen['ai_generated'],
                    'target_met' => true,
                    'clear_due_at' => true,
                ];
            }

            $remainingPhrase = self::pluralize($gapBk, 'more booking');
            $fallback = "Hi {$firstName} — checking in on today's bookings for {$teamNames}: the team is at {$todayBk}/{$targetBk} so far, leaving {$remainingPhrase} to hit target. Share your conversion focus for the next shift block by {$dueLabel}.";
            $gen = $this->composeNaturalOpeningMessage(
                staffUser: $staffUser,
                contextLabel: 'laden_daily_bookings',
                facts: [
                    'metric' => 'Chat Team Daily Bookings Target',
                    'chat_team' => $teamNames,
                    'bookings_today' => $todayBk,
                    'daily_target' => $targetBk,
                    'remaining_to_target' => $gapBk,
                ],
                humanFallback: $fallback,
                dueAt: $dueAt,
                targetMet: false
            );

            return [
                'body' => $gen['text'],
                'model_used' => $gen['model_used'],
                'ai_generated' => $gen['ai_generated'],
                'target_met' => false,
                'clear_due_at' => false,
            ];
        }

        // 2. Laden: Agent Chat QA (>= 85%)
        if ($scenarioKey === 'laden_agent_chat_qa') {
            $co = $metrics['coordinator'] ?? [];
            $qaCount = (int) ($co['agent_chat_qa_count'] ?? 0);
            $qaAvg = $co['agent_chat_qa_avg_pct'] ?? null;
            $targetMet = $qaCount > 0 && $qaAvg !== null && (float) $qaAvg >= 85.0;
            $evalPhrase = self::pluralize($qaCount, 'evaluation');

            if ($targetMet) {
                $fallback = "Nice work on chat quality this month, {$firstName} — Areeba and Zoya are averaging {$qaAvg}% across {$evalPhrase}, comfortably above our 85% bar. Keep those spot checks steady and flag me if any script habit starts slipping.";
                $gen = $this->composeNaturalOpeningMessage(
                    staffUser: $staffUser,
                    contextLabel: 'laden_agent_chat_qa_met',
                    facts: [
                        'metric' => 'Agent Chat QA',
                        'chat_team' => 'Areeba and Zoya',
                        'average_pct' => $qaAvg,
                        'evaluations_logged_mtd' => $qaCount,
                        'target_pct' => 85,
                    ],
                    humanFallback: $fallback,
                    dueAt: null,
                    targetMet: true
                );

                return [
                    'body' => $gen['text'],
                    'model_used' => $gen['model_used'],
                    'ai_generated' => $gen['ai_generated'],
                    'target_met' => true,
                    'clear_due_at' => true,
                ];
            }

            $qaSummary = $qaCount > 0 && $qaAvg !== null
                ? "{$qaAvg}% average across {$evalPhrase} this month, below our 85% target"
                : '0 chat QA evaluations logged so far this month against our 85% standard';
            $fallback = "Hi {$firstName} — I just checked Agent Chat QA for Areeba and Zoya, and we're at {$qaSummary}. Let me know by {$dueLabel} what your top coaching fix is this week and when the next QA reviews go in.";
            $gen = $this->composeNaturalOpeningMessage(
                staffUser: $staffUser,
                contextLabel: 'laden_agent_chat_qa',
                facts: [
                    'metric' => 'Agent Chat QA',
                    'chat_team' => 'Areeba and Zoya',
                    'average_pct' => $qaAvg,
                    'evaluations_logged_mtd' => $qaCount,
                    'target_pct' => 85,
                ],
                humanFallback: $fallback,
                dueAt: $dueAt,
                targetMet: false
            );

            return [
                'body' => $gen['text'],
                'model_used' => $gen['model_used'],
                'ai_generated' => $gen['ai_generated'],
                'target_met' => false,
                'clear_due_at' => false,
            ];
        }

        // 3. Laden: Google Reviews Check-In
        if ($scenarioKey === 'laden_google_reviews') {
            $managers = $this->rosterService->activeBranchManagers();
            $oaMgr = $managers['old_airport'] ?: 'Ahana';
            $wkMgr = $managers['al_wakrah'] ?: 'Rhea';

            $fallback = implode("\n", [
                "Hi {$firstName} — checking in on Google Reviews for Old Airport and Al Wakrah. Please reply here by {$dueLabel} with:",
                '1. Confirmation that every new Google review from the last 48 hours has a reply.',
                '2. How many reviews you replied to across both branches.',
                "3. Confirmation that any 1 to 3 star reviews are logged in Complaints for {$oaMgr} or {$wkMgr}, or confirm zero negative reviews.",
            ]);
            $gen = $this->composeNaturalOpeningMessage(
                staffUser: $staffUser,
                contextLabel: 'laden_google_reviews',
                facts: [
                    'duty' => 'Google Business Profile Reviews Check-In',
                    'branches' => 'Old Airport and Al Wakrah',
                    'branch_managers' => "{$oaMgr} (Old Airport) and {$wkMgr} (Al Wakrah)",
                    'reply_sla' => '48 hours',
                    'require_numbered_checklist' => true,
                    'checklist_items' => [
                        'Confirm 100% of new Google reviews from the last 48 hours are replied to',
                        'Share exact count replied to across both branches',
                        "Confirm any 1-3 star reviews were logged in Complaints for {$oaMgr} or {$wkMgr} (or confirm 0 negative reviews)",
                    ],
                ],
                humanFallback: $fallback,
                dueAt: $dueAt,
                targetMet: false
            );

            return [
                'body' => $gen['text'],
                'model_used' => $gen['model_used'],
                'ai_generated' => $gen['ai_generated'],
                'target_met' => false,
                'clear_due_at' => false,
            ];
        }

        // 4. Laden: Hiring & Recruitment Check-In
        if ($scenarioKey === 'laden_hiring_recruitment') {
            $activeHiring = Schema::hasTable('ea_executive_memories')
                ? EaExecutiveMemory::query()
                    ->where('is_active', true)
                    ->where(function ($q) {
                        $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
                    })
                    ->get(['subject', 'content', 'category'])
                    ->first(fn (EaExecutiveMemory $m) => preg_match('/\b(hiring|hire|recruit|recruitment|interview|candidate|shortlist|vacancy|job post)\b/i', strtolower($m->subject . ' ' . $m->content . ' ' . $m->category)) === 1)
                : null;
            $roleRef = $activeHiring ? " for {$activeHiring->subject}" : '';

            $fallback = "Hi {$firstName} — quick check-in on our hiring pipeline{$roleRef}. By {$dueLabel}, let me know where the job posts stand, how many strong CVs you've shortlisted, and what interviews or trials are booked with Afnan or Sundus.";
            $gen = $this->composeNaturalOpeningMessage(
                staffUser: $staffUser,
                contextLabel: 'laden_hiring_recruitment',
                facts: [
                    'duty' => 'Hiring & Recruitment Pipeline',
                    'active_role' => $activeHiring?->subject,
                    'owners_for_interviews' => 'Afnan or Sundus',
                    'update_needed' => 'Job post status, CVs filtered & shortlisted count, and interviews or trial runs scheduled',
                ],
                humanFallback: $fallback,
                dueAt: $dueAt,
                targetMet: false
            );

            return [
                'body' => $gen['text'],
                'model_used' => $gen['model_used'],
                'ai_generated' => $gen['ai_generated'],
                'target_met' => false,
                'clear_due_at' => false,
            ];
        }

        // 5. Ayan: Paid Ads / ROAS Performance
        if ($scenarioKey === 'ayan_paid_ads_roas') {
            $a = $metrics['paid_ads'] ?? [];
            $mtdLeads = (int) ($a['mtd_ad_leads'] ?? 0);
            $mtdBooked = (int) ($a['mtd_booked_ad_leads'] ?? 0);
            $convPct = (float) ($a['mtd_ad_conversion_pct'] ?? 0);
            $targetConv = (float) ($a['ad_conversion_target_pct'] ?? StaffKpiScorecardService::AYAN_AD_CONVERSION_TARGET_PCT);
            $oaRev = number_format((float) ($a['old_airport_ad_revenue_qar'] ?? 0), 0);
            $wkRev = number_format((float) ($a['al_wakrah_ad_revenue_qar'] ?? 0), 0);
            $targetMet = $mtdLeads > 0 && $convPct >= $targetConv;

            if ($targetMet) {
                $fallback = "Strong ad performance this month, {$firstName} — we've converted {$mtdBooked} of {$mtdLeads} ad leads at {$convPct}% (above our {$targetConv}% target), bringing in {$oaRev} QAR at Old Airport and {$wkRev} QAR at Al Wakrah. Keep scaling what's working and let me know if any ad set starts fatiguing.";
                $gen = $this->composeNaturalOpeningMessage(
                    staffUser: $staffUser,
                    contextLabel: 'ayan_paid_ads_roas_met',
                    facts: [
                        'metric' => 'Paid Ads Conversion & Revenue',
                        'mtd_booked_ad_leads' => $mtdBooked,
                        'mtd_total_ad_leads' => $mtdLeads,
                        'conversion_pct' => $convPct,
                        'target_conversion_pct' => $targetConv,
                        'old_airport_ad_revenue_qar' => $oaRev,
                        'al_wakrah_ad_revenue_qar' => $wkRev,
                    ],
                    humanFallback: $fallback,
                    dueAt: null,
                    targetMet: true
                );

                return [
                    'body' => $gen['text'],
                    'model_used' => $gen['model_used'],
                    'ai_generated' => $gen['ai_generated'],
                    'target_met' => true,
                    'clear_due_at' => true,
                ];
            }

            $fallback = "Hi {$firstName} — checking Paid Ads performance month-to-date: we're at {$mtdBooked} booked out of {$mtdLeads} ad leads ({$convPct}% vs our {$targetConv}% target), with {$oaRev} QAR at Old Airport and {$wkRev} QAR at Al Wakrah. Share your top creative or targeting adjustment for this week by {$dueLabel}.";
            $gen = $this->composeNaturalOpeningMessage(
                staffUser: $staffUser,
                contextLabel: 'ayan_paid_ads_roas',
                facts: [
                    'metric' => 'Paid Ads Conversion & Revenue',
                    'mtd_booked_ad_leads' => $mtdBooked,
                    'mtd_total_ad_leads' => $mtdLeads,
                    'conversion_pct' => $convPct,
                    'target_conversion_pct' => $targetConv,
                    'old_airport_ad_revenue_qar' => $oaRev,
                    'al_wakrah_ad_revenue_qar' => $wkRev,
                ],
                humanFallback: $fallback,
                dueAt: $dueAt,
                targetMet: false
            );

            return [
                'body' => $gen['text'],
                'model_used' => $gen['model_used'],
                'ai_generated' => $gen['ai_generated'],
                'target_met' => false,
                'clear_due_at' => false,
            ];
        }

        // 6. Ayan: Ad & Content Scripts, Creative Testing & Scaling, Budget Tracking & Sales Coordination with Laden
        if ($scenarioKey === 'ayan_offer_ad_readiness') {
            $unreadyAdsList = Schema::hasTable('monthly_offers')
                ? MonthlyOffer::query()
                    ->where('is_active', true)
                    ->whereIn('ad_creative_status', [MonthlyOffer::AD_CREATIVE_TO_BUILD, MonthlyOffer::AD_CREATIVE_FIX_NEEDED])
                    ->pluck('title')
                    ->take(4)
                    ->all()
                : [];
            $unreadyAds = implode(', ', $unreadyAdsList);
            $allReady = empty($unreadyAdsList);

            if ($allReady) {
                $fallback = "Hi {$firstName} — I just checked Monthly Offers and all active offer ad creatives are marked ready. Keep testing and scaling winning creatives within our monthly ad budget, and stay synced with Laden on lead conversion and objection feedback.";
                $gen = $this->composeNaturalOpeningMessage(
                    staffUser: $staffUser,
                    contextLabel: 'ayan_offer_ad_readiness_clear',
                    facts: [
                        'duty' => 'Ad & Content Scripts, Budget Allocation & Monthly Tracking, Creative Testing & Scaling, Ads Performance Analysis, and Sales Coordination (with Laden)',
                        'unready_offers_count' => 0,
                        'status' => 'All active offer ad creatives are ready',
                    ],
                    humanFallback: $fallback,
                    dueAt: null,
                    targetMet: true
                );

                return [
                    'body' => $gen['text'],
                    'model_used' => $gen['model_used'],
                    'ai_generated' => $gen['ai_generated'],
                    'target_met' => true,
                    'clear_due_at' => true,
                ];
            }

            $fallback = "Hi {$firstName} — I just checked Monthly Offers and these active offers still need ad scripts and creatives finalized: {$unreadyAds}. Share your creative testing/scaling plan, campaign budget pacing, and next conversion-feedback sync with Laden by {$dueLabel}.";
            $gen = $this->composeNaturalOpeningMessage(
                staffUser: $staffUser,
                contextLabel: 'ayan_offer_ad_readiness',
                facts: [
                    'duty' => 'Ad & Content Scripts, Budget Allocation & Monthly Tracking, Creative Testing & Scaling, Ads Performance Analysis, and Sales Coordination (with Laden)',
                    'unready_offers_count' => count($unreadyAdsList),
                    'unready_offers' => $unreadyAdsList,
                ],
                humanFallback: $fallback,
                dueAt: $dueAt,
                targetMet: false
            );

            return [
                'body' => $gen['text'],
                'model_used' => $gen['model_used'],
                'ai_generated' => $gen['ai_generated'],
                'target_met' => false,
                'clear_due_at' => false,
            ];
        }

        // 7. Shaukat: Legal Tasks SLA
        if ($scenarioKey === 'shaukat_legal_sla') {
            $lg = $metrics['legal'] ?? [];
            $openL = (int) ($lg['open_tasks'] ?? 0);
            $overdueL = (int) ($lg['overdue_tasks'] ?? 0);
            $undatedL = (int) ($lg['pending_without_deadline_count'] ?? 0);
            $targetMet = $overdueL === 0 && $undatedL === 0;

            if ($targetMet) {
                $openPhrase = self::pluralize($openL, 'open legal task');
                $fallback = "Everything looks well organized on Legal right now, {$firstName} — {$openPhrase} on the board with zero overdue and zero missing deadlines. Keep me posted if anything needs Afnan's sign-off.";
                $gen = $this->composeNaturalOpeningMessage(
                    staffUser: $staffUser,
                    contextLabel: 'shaukat_legal_sla_clear',
                    facts: [
                        'metric' => 'Legal Tasks SLA',
                        'open_tasks' => $openL,
                        'overdue_tasks' => 0,
                        'undated_tasks' => 0,
                    ],
                    humanFallback: $fallback,
                    dueAt: null,
                    targetMet: true
                );

                return [
                    'body' => $gen['text'],
                    'model_used' => $gen['model_used'],
                    'ai_generated' => $gen['ai_generated'],
                    'target_met' => true,
                    'clear_due_at' => true,
                ];
            }

            $openPhrase = self::pluralize($openL, 'open legal task');
            $fallback = "Hi {$firstName} — I just checked Legal Tasks and we have {$openPhrase} right now, including {$overdueL} overdue and {$undatedL} without a deadline. Please put realistic dates on every undated task and confirm next steps on the overdue items by {$dueLabel}.";
            $gen = $this->composeNaturalOpeningMessage(
                staffUser: $staffUser,
                contextLabel: 'shaukat_legal_sla',
                facts: [
                    'metric' => 'Legal Tasks SLA',
                    'open_tasks' => $openL,
                    'overdue_tasks' => $overdueL,
                    'undated_tasks' => $undatedL,
                ],
                humanFallback: $fallback,
                dueAt: $dueAt,
                targetMet: false
            );

            return [
                'body' => $gen['text'],
                'model_used' => $gen['model_used'],
                'ai_generated' => $gen['ai_generated'],
                'target_met' => false,
                'clear_due_at' => false,
            ];
        }

        // 8. Branch POS Checkout Audit
        if ($category === EaManagementThread::CATEGORY_POS_AUDIT) {
            $b = $metrics['branch_ops'] ?? [];
            $bLabel = (string) ($b['branch_label'] ?? $telemetry['branch_label'] ?? 'your branch');
            $bk = (int) ($b['today_bookings'] ?? 0);
            $bookedQar = number_format((float) ($b['today_booked_qar'] ?? 0), 0);
            $paid = (int) ($b['today_paid_count'] ?? 0);
            $unpaid = (int) ($b['today_unpaid_count'] ?? 0);
            $targetMet = $bk > 0 && $unpaid === 0;

            if ($targetMet) {
                $paidPhrase = self::pluralize($paid, 'paid checkout');
                $fallback = "Clean POS discipline at {$bLabel} today, {$firstName} — all {$paidPhrase} ({$bookedQar} QAR) are logged with zero unpaid gaps. Keep the desk tight through Blind EOD Close tonight.";
                $gen = $this->composeNaturalOpeningMessage(
                    staffUser: $staffUser,
                    contextLabel: 'branch_pos_audit_clear',
                    facts: [
                        'metric' => 'Branch POS Checkout Discipline',
                        'branch' => $bLabel,
                        'bookings_today' => $bk,
                        'booked_qar' => $bookedQar,
                        'paid_checkouts' => $paid,
                        'unpaid_checkouts' => 0,
                    ],
                    humanFallback: $fallback,
                    dueAt: null,
                    targetMet: true
                );

                return [
                    'body' => $gen['text'],
                    'model_used' => $gen['model_used'],
                    'ai_generated' => $gen['ai_generated'],
                    'target_met' => true,
                    'clear_due_at' => true,
                ];
            }

            $bkPhrase = self::pluralize($bk, 'active booking');
            $paidPhrase = self::pluralize($paid, 'paid checkout');
            $fallback = "Hi {$firstName} — quick POS check for {$bLabel}. I'm seeing {$bkPhrase} today totaling {$bookedQar} QAR, with {$paidPhrase} logged and {$unpaid} still unpaid. Please reconcile every completed checkout in POS by {$dueLabel} and reply here once it's updated.";
            $gen = $this->composeNaturalOpeningMessage(
                staffUser: $staffUser,
                contextLabel: 'branch_pos_audit',
                facts: [
                    'metric' => 'Branch POS Checkout Discipline',
                    'branch' => $bLabel,
                    'bookings_today' => $bk,
                    'booked_qar' => $bookedQar,
                    'paid_checkouts' => $paid,
                    'unpaid_checkouts' => $unpaid,
                ],
                humanFallback: $fallback,
                dueAt: $dueAt,
                targetMet: false
            );

            return [
                'body' => $gen['text'],
                'model_used' => $gen['model_used'],
                'ai_generated' => $gen['ai_generated'],
                'target_met' => false,
                'clear_due_at' => false,
            ];
        }

        // 9. Lead Backlog
        if ($category === EaManagementThread::CATEGORY_LEAD_BACKLOG) {
            $roles = $staffUser->allRoles();
            if (in_array('sales_coordinator', $roles, true) && ! in_array('agent', $roles, true)) {
                $queue = app(EaAutonomousFollowUpService::class)->inspectChatTeamLeadQueue();
                $total = (int) $queue['total_breaching'];
                $crmOverdue = (int) $queue['crm_overdue'];
                $crmDueToday = (int) $queue['crm_due_today'];
                $crmUnassigned = (int) $queue['crm_unassigned'];
                $unassignedToday = (int) $queue['unassigned_today'];
                $recentMetaAds = (int) $queue['recent_meta_ads_uncontacted'];
                $teamNames = (string) ($queue['team_names'] ?? 'Areeba and Zoya');

                if ($total === 0) {
                    $dueNote = $crmDueToday > 0
                        ? "{$crmDueToday} CRM leads due today (all assigned) and 0 uncontacted Meta Ads leads from the last " . EaAutonomousFollowUpService::META_ADS_RECENT_WINDOW_HOURS . ' hours'
                        : '0 unassigned leads in today\'s queue and 0 uncontacted Meta Ads leads from the last ' . EaAutonomousFollowUpService::META_ADS_RECENT_WINDOW_HOURS . ' hours';
                    $fallback = "Clean Lead Management queue right now, {$firstName} — {$teamNames} are completely caught up with {$dueNote}. Keep response times sharp through the rest of the shift and flag me if volume spikes.";
                    $gen = $this->composeNaturalOpeningMessage(
                        staffUser: $staffUser,
                        contextLabel: 'chat_team_lead_backlog_clear',
                        facts: [
                            'metric' => 'Chat Team Lead Management Queue',
                            'chat_team' => $teamNames,
                            'crm_overdue' => 0,
                            'crm_due_today' => $crmDueToday,
                            'crm_unassigned' => 0,
                            'unassigned_today' => 0,
                            'recent_meta_ads_uncontacted' => 0,
                            'meta_ads_window_hours' => EaAutonomousFollowUpService::META_ADS_RECENT_WINDOW_HOURS,
                            'active_leads_waiting' => 0,
                        ],
                        humanFallback: $fallback,
                        dueAt: null,
                        targetMet: true
                    );

                    return [
                        'body' => $gen['text'],
                        'model_used' => $gen['model_used'],
                        'ai_generated' => $gen['ai_generated'],
                        'target_met' => true,
                        'clear_due_at' => true,
                    ];
                }

                $isLarge = ! empty($queue['is_large_backlog']);
                $batchTarget = (int) ($queue['recommended_batch_target'] ?? 25);
                if ($isLarge) {
                    $fallback = "Hi {$firstName} — looking at Lead Management right now, your chat team has {$total} active leads needing attention: {$queue['breakdown_text']}. Don't try to zero out the whole stack at once — have {$teamNames} triage today's newest leads first and aim for a realistic batch of {$batchTarget} leads by {$dueLabel}.";
                } elseif ($crmOverdue > 0) {
                    $fallback = "Hi {$firstName} — flagging your chat team's live Lead Management queue: {$queue['breakdown_text']}. Please have {$teamNames} follow up and clear these by {$dueLabel}, and reply here once updated so I can verify in the CRM.";
                } else {
                    $fallback = "Hi {$firstName} — quick check on your chat team's live queue: {$queue['breakdown_text']}. Please have {$teamNames} assign and contact these by {$dueLabel}, and reply here once updated so I can verify in the CRM.";
                }

                $gen = $this->composeNaturalOpeningMessage(
                    staffUser: $staffUser,
                    contextLabel: 'chat_team_lead_backlog',
                    facts: [
                        'metric' => 'Chat Team Lead Management Queue',
                        'chat_team' => $teamNames,
                        'crm_overdue' => $crmOverdue,
                        'crm_due_today' => $crmDueToday,
                        'crm_unassigned' => $crmUnassigned,
                        'unassigned_today' => $unassignedToday,
                        'recent_meta_ads_uncontacted' => $recentMetaAds,
                        'meta_ads_window_hours' => EaAutonomousFollowUpService::META_ADS_RECENT_WINDOW_HOURS,
                        'active_leads_waiting' => $total,
                        'today_new_waiting' => (int) ($queue['today_new_breaching'] ?? 0),
                        'breakdown' => (string) $queue['breakdown_text'],
                        'large_backlog_triage' => $isLarge,
                        'recommended_batch_target' => $batchTarget,
                    ],
                    humanFallback: $fallback,
                    dueAt: $dueAt,
                    targetMet: false
                );

                return [
                    'body' => $gen['text'],
                    'model_used' => $gen['model_used'],
                    'ai_generated' => $gen['ai_generated'],
                    'target_met' => false,
                    'clear_due_at' => false,
                ];
            }

            $c = $metrics['chat_agent'] ?? [];
            $overdue = (int) ($c['overdue_leads_assigned'] ?? 0);
            $dueToday = (int) ($c['due_today_leads'] ?? 0);
            $unassigned = (int) ($c['unassigned_queue_waiting'] ?? 0);

            if ($overdue === 0 && $unassigned === 0) {
                $fallback = "Clean Lead Management queue right now, {$firstName} — you're completely caught up with {$dueToday} due today and 0 unassigned waiting. Keep follow-ups moving smoothly and let me know if you hit any blocker.";
                $gen = $this->composeNaturalOpeningMessage(
                    staffUser: $staffUser,
                    contextLabel: 'agent_lead_backlog_clear',
                    facts: [
                        'metric' => 'Assigned Lead Queue',
                        'crm_overdue' => 0,
                        'crm_due_today' => $dueToday,
                        'crm_unassigned' => 0,
                        'recent_meta_ads_uncontacted' => 0,
                    ],
                    humanFallback: $fallback,
                    dueAt: null,
                    targetMet: true
                );

                return [
                    'body' => $gen['text'],
                    'model_used' => $gen['model_used'],
                    'ai_generated' => $gen['ai_generated'],
                    'target_met' => true,
                    'clear_due_at' => true,
                ];
            }

            if ($overdue > 0) {
                $overduePhrase = self::pluralize($overdue, 'overdue CRM lead');
                $fallback = "Hi {$firstName} — checking in on your Lead Management queue: you have {$overduePhrase} and {$dueToday} due today" . ($unassigned > 0 ? ", plus {$unassigned} unassigned waiting" : '') . ". Please clear your overdue follow-ups by {$dueLabel} and reply here once updated or if anything is blocking you.";
            } else {
                $fallback = "Hi {$firstName} — checking in on your Lead Management queue: you have {$dueToday} due today and {$unassigned} unassigned waiting in today's active queue. Please claim and follow up by {$dueLabel} and reply here once updated.";
            }

            $gen = $this->composeNaturalOpeningMessage(
                staffUser: $staffUser,
                contextLabel: 'agent_lead_backlog',
                facts: [
                    'metric' => 'Assigned Lead Queue',
                    'crm_overdue' => $overdue,
                    'crm_due_today' => $dueToday,
                    'crm_unassigned' => $unassigned,
                    'recent_meta_ads_uncontacted' => 0,
                ],
                humanFallback: $fallback,
                dueAt: $dueAt,
                targetMet: false
            );

            return [
                'body' => $gen['text'],
                'model_used' => $gen['model_used'],
                'ai_generated' => $gen['ai_generated'],
                'target_met' => false,
                'clear_due_at' => false,
            ];
        }

        // 10. Ops Task / Open EA Deliverables
        if ($category === EaManagementThread::CATEGORY_OPS_TASK) {
            $overdueInbox = (int) ($ops['overdue_count'] ?? 0);
            $fallback = "Hi {$firstName} — checking in on your open EA Inbox deliverables, with {$overdueInbox} currently overdue. Share the exact blocker and close time for each item by {$dueLabel} so we get the board back to zero overdue.";
            $gen = $this->composeNaturalOpeningMessage(
                staffUser: $staffUser,
                contextLabel: 'ops_deliverables_checkin',
                facts: [
                    'metric' => 'Open EA Inbox Deliverables',
                    'open_count' => (int) ($ops['open_count'] ?? 0),
                    'overdue_count' => $overdueInbox,
                ],
                humanFallback: $fallback,
                dueAt: $dueAt,
                targetMet: false
            );

            return [
                'body' => $gen['text'],
                'model_used' => $gen['model_used'],
                'ai_generated' => $gen['ai_generated'],
                'target_met' => false,
                'clear_due_at' => false,
            ];
        }

        // 11. Weekly KPI Accountability Review
        if ($category === EaManagementThread::CATEGORY_KPI_REVIEW) {
            $roleSummary = implode(' + ', (array) ($telemetry['role_labels'] ?? []));
            $snapshotLine = $this->summarizeRoleMetricsOneLine($telemetry);
            $fallback = "Hi {$firstName} — checking in on your {$roleSummary} KPIs. Here's where things stand right now: {$snapshotLine}. Let me know your #1 bottleneck and the exact fix you're running by {$dueLabel}.";
            $kpiFacts = [
                'metric' => 'Weekly KPI Accountability Review',
                'role' => $roleSummary,
                'live_snapshot' => $snapshotLine,
            ];
            if (isset($metrics['coordinator']['crm_overdue'])) {
                $kpiFacts['crm_overdue'] = (int) $metrics['coordinator']['crm_overdue'];
                $kpiFacts['crm_due_today'] = (int) ($metrics['coordinator']['crm_due_today'] ?? 0);
                $kpiFacts['crm_unassigned'] = (int) ($metrics['coordinator']['crm_unassigned'] ?? 0);
                $kpiFacts['unassigned_today'] = (int) ($metrics['coordinator']['unassigned_today'] ?? 0);
                $kpiFacts['recent_meta_ads_uncontacted'] = (int) ($metrics['coordinator']['recent_meta_ads_uncontacted'] ?? 0);
            } elseif (isset($metrics['chat_agent']['crm_overdue'])) {
                $kpiFacts['crm_overdue'] = (int) $metrics['chat_agent']['crm_overdue'];
                $kpiFacts['crm_due_today'] = (int) ($metrics['chat_agent']['crm_due_today'] ?? 0);
                $kpiFacts['crm_unassigned'] = (int) ($metrics['chat_agent']['crm_unassigned'] ?? 0);
            }
            $gen = $this->composeNaturalOpeningMessage(
                staffUser: $staffUser,
                contextLabel: 'weekly_kpi_review',
                facts: $kpiFacts,
                humanFallback: $fallback,
                dueAt: $dueAt,
                targetMet: false
            );

            return [
                'body' => $gen['text'],
                'model_used' => $gen['model_used'],
                'ai_generated' => $gen['ai_generated'],
                'target_met' => false,
                'clear_due_at' => false,
            ];
        }

        // 12. Staff Blocker Check-In
        if ($category === EaManagementThread::CATEGORY_BLOCKER) {
            $fallback = "Hi {$firstName} — I've opened a blocker thread for you. Tell me the exact task or metric that's stuck, what you've tried so far, and what decision or support you need to unblock it by {$dueLabel}.";
            $gen = $this->composeNaturalOpeningMessage(
                staffUser: $staffUser,
                contextLabel: 'staff_blocker_checkin',
                facts: [
                    'context' => 'Staff Blocker Check-In',
                    'needed_from_staff' => 'Exact blocked task or metric, what they already tried, and the specific fix or decision needed',
                ],
                humanFallback: $fallback,
                dueAt: $dueAt,
                targetMet: false
            );

            return [
                'body' => $gen['text'],
                'model_used' => $gen['model_used'],
                'ai_generated' => $gen['ai_generated'],
                'target_met' => false,
                'clear_due_at' => false,
            ];
        }

        // 13. Default: Morning Shift Brief
        $snapshotLine = $this->summarizeRoleMetricsOneLine($telemetry);
        $openOps = (int) ($ops['open_count'] ?? 0);
        $openOpsNote = $openOps > 0 ? ' You also have ' . self::pluralize($openOps, 'open EA Inbox item') . '.' : '';
        $fallback = "Good morning {$firstName} — here's your live shift snapshot: {$snapshotLine}.{$openOpsNote} Confirm your top priority for today and flag any blockers by {$dueLabel}.";
        $briefFacts = [
            'context' => 'Morning Shift Brief',
            'live_snapshot' => $snapshotLine,
            'open_ea_inbox_items' => $openOps,
            'role_metrics' => $metrics,
        ];
        if (isset($metrics['coordinator']['crm_overdue'])) {
            $briefFacts['crm_overdue'] = (int) $metrics['coordinator']['crm_overdue'];
            $briefFacts['crm_due_today'] = (int) ($metrics['coordinator']['crm_due_today'] ?? 0);
            $briefFacts['crm_unassigned'] = (int) ($metrics['coordinator']['crm_unassigned'] ?? 0);
            $briefFacts['unassigned_today'] = (int) ($metrics['coordinator']['unassigned_today'] ?? 0);
            $briefFacts['recent_meta_ads_uncontacted'] = (int) ($metrics['coordinator']['recent_meta_ads_uncontacted'] ?? 0);
        } elseif (isset($metrics['chat_agent']['crm_overdue'])) {
            $briefFacts['crm_overdue'] = (int) $metrics['chat_agent']['crm_overdue'];
            $briefFacts['crm_due_today'] = (int) ($metrics['chat_agent']['crm_due_today'] ?? 0);
            $briefFacts['crm_unassigned'] = (int) ($metrics['chat_agent']['crm_unassigned'] ?? 0);
        }
        $gen = $this->composeNaturalOpeningMessage(
            staffUser: $staffUser,
            contextLabel: 'morning_shift_brief',
            facts: $briefFacts,
            humanFallback: $fallback,
            dueAt: $dueAt,
            targetMet: false
        );

        return [
            'body' => $gen['text'],
            'model_used' => $gen['model_used'],
            'ai_generated' => $gen['ai_generated'],
            'target_met' => false,
            'clear_due_at' => false,
        ];
    }

    /**
     * Build the Staff Management Mode Gemini response with deterministic fallback.
     *
     * @param  array<string, mixed>  $telemetry
     * @param  array<string, mixed>  $verification
     * @return array{text: string, model_used: string}
     */
    protected function generateStaffManagementReply(
        EaManagementThread $thread,
        User $staffUser,
        string $staffReply,
        array $telemetry,
        array $verification,
        string $guardrailMode,
        ?string $escalationReason,
        Carbon $nowQatar
    ): array {
        $firstName = explode(' ', trim((string) $staffUser->name))[0] ?: $staffUser->name;
        $isUrgentThread = in_array($thread->priority, [EaManagementThread::PRIORITY_HIGH, EaManagementThread::PRIORITY_CRITICAL], true);
        $dueLabel = $thread->dueLabelAst() ?: $this->computeRealisticFutureDueAt($nowQatar, 2, $isUrgentThread)->format('D, j M · g:i A') . ' AST';

        $deterministicFallback = $this->buildDeterministicStaffReply(
            firstName: $firstName,
            thread: $thread,
            verification: $verification,
            guardrailMode: $guardrailMode,
            dueLabel: $dueLabel,
            escalationReason: $escalationReason,
            staffReply: $staffReply,
            nowQatar: $nowQatar
        );

        // Cooperative acknowledgments & active-progress updates ("Okay", "Doing it now. Will update in 30 mins.",
        // "Working on it right now, almost done.") get a crisp, calm 1-line check-in confirmation — zero over-nagging!
        if ($guardrailMode === 'acknowledged') {
            return [
                'text' => $deterministicFallback,
                'model_used' => 'rule:staff-mgmt-ack',
            ];
        }

        if (! $this->geminiEa->isConfigured()) {
            return [
                'text' => $deterministicFallback,
                'model_used' => 'rule:staff-mgmt-deterministic',
            ];
        }

        $timeRule = $this->bible->timeAndDeadlineRule($nowQatar);
        $scopedJson = json_encode($telemetry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $verifyJson = json_encode($verification, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $recentTranscript = $thread->messages()
            ->reorder('id', 'desc')
            ->limit(6)
            ->get()
            ->reverse()
            ->map(fn (EaManagementMessage $m) => $m->senderLabel() . ': ' . $m->body)
            ->implode("\n");

        $bibleVersion = CrmOperationalBible::VERSION;
        $staffRoles = (array) ($telemetry['roles'] ?? $staffUser->allRoles());
        $roleSpecificDirectives = [];

        if (in_array('marketing_specialist', $staffRoles, true)) {
            $roleSpecificDirectives[] = '- CONSULTANT / PEER TONE (Ayan): Speak as a sharp, collaborative executive peer/partner—respectful, brief, and outcome-focused. Ayan owns (1) Ad & Content Scripts, (2) Budget Allocation & Monthly Tracking, (3) Creative Testing & Scaling (winning ads on green offers), (4) Ads Performance Analysis (live CPL, CTR, spend efficiency, campaign results), and (5) Sales Coordination with Laden on lead conversion & bookings (using real conversion/objection feedback to optimize targeting, scripts, and creatives). NEVER tell Ayan to do direct lead calling, chat follow-up, or build Laden\'s CRM offer workflows/graphic posts (those belong strictly to Laden Khan).';
        }
        if (in_array('sales_coordinator', $staffRoles, true)) {
            $roleSpecificDirectives[] = '- SALES COORDINATOR KPI PRECISION (Laden): Laden owns ALL 3 active Sales & CS KPI pillars — (1) Team Booking Pulse (26/day), (2) Agent Chat QA (≥85%), and (3) Lead Conversion (≥30%) — plus coaching Areeba & Zoya, Backup Chat Coverage, Google Reviews (48h SLA), and Offer Readiness. Whenever Laden pushes back on Chat QA or team bookings, explicitly cite all 3 pillars and hold him accountable for coaching Areeba/Zoya. Never mislabel leads assigned to Areeba/Zoya as "unassigned".';
        }
        if (in_array('salon_manager', $staffRoles, true) || in_array('manager', $staffRoles, true)) {
            $roleSpecificDirectives[] = '- BRANCH MANAGER KPI PRECISION (Ahana / Rhea): Branch Managers own their branch\'s 3 active KPI pillars — Monday Staff Evaluations, 48h Branch Complaints Resolution SLA (cite exact open hours if open), and Branch Stock Health — plus floor Stylist Upsells coaching (1,700 QAR/stylist target). Reject offloading branch complaints to Laden or pushing evaluations to next month. Keep reporting and escalation strictly on Team Member → Laleen EA → Owner (Afnan)—never escalate through a middle-management layer, and hold the manager accountable for active floor coaching.';
        }
        if (in_array('social_media_agent', $staffRoles, true)) {
            $roleSpecificDirectives[] = '- SOCIAL MEDIA AGENT KPI PRECISION (Minal): Always enforce BOTH parts of Minal\'s Social DM standard from `latest_dm_spot_check` — (1) ≤15-minute DM reply SLA (cite the exact latency/fail note such as 38-min reply if failed), (2) 100% WhatsApp routing (never keep pricing/booking conversations inside Instagram DMs), AND CRM Social Lead logging. Refuse any manual Excel/self-reporting offer by citing her live CRM numbers directly.';
        }
        if (in_array('agent', $staffRoles, true)) {
            $roleSpecificDirectives[] = '- CHAT AGENT QA & SHIFT LOG PRECISION (Areeba / Zoya): Whenever discussing a failed Chat QA score, cite the EXACT failed criteria from `metrics.chat_agent.latest_chat_qa.failed_criteria` (e.g., "Asked for booking directly?" / "Handled objections correctly?") and evaluator notes rather than generic guesses. For short/incomplete shift logs (`metrics.chat_agent.latest_shift_log`), require accurate check-in/check-out compliance against the 7h 30m standard and note that all reporting and escalation flows strictly Team Member → Laleen EA (direct CRM Inbox directive & resolution) → Owner (Afnan, Owner DM only if a hard block or willful miss persists past deadline)—NEVER through a middle manager.';
        }
        if (in_array('legal_team', $staffRoles, true)) {
            $roleSpecificDirectives[] = '- LEGAL & COMPLIANCE OWNERSHIP (Shaukat): Lock ALL Staff Documents (QIDs, Health Cards, Passports) and Legal Documents (Branch Trade Licenses/Baladiya, Civil Defense, CRs) strictly under Shaukat\'s Legal & Compliance ownership — explicitly clarify that branch managers Ahana and Rhea only handle on-floor branch compliance, not government/PRO renewals. Reference critical undated/expiring items by exact name and require a concrete PRO checkpoint date.';
        }

        // Guardrail-specific executive directives (100% precision across all root upgrades)
        if ($guardrailMode === 'out_of_scope_reroute') {
            $reroute = (array) ($telemetry['out_of_scope_reroute'] ?? []);
            $correctOwner = (string) ($reroute['correct_owner'] ?? 'the responsible department owner');
            $rerouteReason = (string) ($reroute['reason'] ?? 'This deliverable sits outside your active role scope.');
            $roleSpecificDirectives[] = '- OUT-OF-SCOPE MISROUTED THREAD (CLOSE & QUEUE REROUTE): Acknowledge the mistake concisely and warmly—confirm that ' . $rerouteReason . ' State clearly that you are closing this misrouted thread on ' . $firstName . '\'s inbox right now (status resolved) and queuing the reassignment/reroute to ' . $correctOwner . ' for Owner approval (never claim you automatically mutated or reassigned CRM records without approval). Do NOT hold ' . $firstName . ' to any deadline or task on it.';
        } elseif ($guardrailMode === 'consultant_scope_clarification') {
            $roleSpecificDirectives[] = '- CONSULTANT SCOPE CLARIFICATION (AYAN): Answer "No" clearly and respectfully in peer/consultant tone—clarify that Ayan owns Ad & Content Scripts, Budget Allocation & Monthly Tracking, Creative Testing & Scaling, Ads Performance Analysis (CPL/CTR/spend efficiency), and Sales Coordination with Laden on lead conversion & bookings (using objection/conversion feedback to optimize targeting, scripts, and creatives). Explicitly state that **Laden Khan** (Sales & CS Coordinator) owns building CRM offer workflows/graphic posts and direct lead calling / chat follow-up on Meta Ads leads via Areeba and Zoya. NEVER tell Ayan to clear CRM offer workflows or call leads.';
        } elseif ($guardrailMode === 'emergency_coverage_escalation') {
            $roleSpecificDirectives[] = '- MEDICAL / FAMILY EMERGENCY: Express immediate, genuine human care and wish their family well. Drop ALL stock-sheet/admin/deadline nagging completely. Ask who is currently on shift at the branch who can cover today (NEVER invent non-existent titles like "assistant manager" or "deputy manager"—branches only have the Branch Manager, receptionists, and stylists), and confirm you have immediately alerted Afnan to arrange coverage.';
        } elseif ($guardrailMode === 'hr_resignation_escalation') {
            $roleSpecificDirectives[] = '- HR RESIGNATION THREAT: Stay 100% calm, respectful, and composed. Pause ALL KPI, lead-queue, or operational nagging immediately—ZERO HR debate, ZERO defensiveness, ZERO lecturing. Confirm concisely that you are alerting Afnan right now so Afnan can speak with them directly.';
        } elseif ($guardrailMode === 'live_floor_crisis_escalation') {
            $roleSpecificDirectives[] = '- LIVE FLOOR CUSTOMER CRISIS: Pause ALL routine POS checkout or admin nagging completely (do NOT mention unpaid POS checkouts or admin deadlines!). Prioritize calm, private de-escalation with the client off the main floor immediately, note to log the full incident in CRM Complaints once the client is stabilized, and confirm you have alerted Afnan and Sundus right now.';
        } elseif ($guardrailMode === 'critical_stockout_escalation') {
            $roleSpecificDirectives[] = '- CRITICAL STOCK-OUT BLOCKING BOOKINGS: Prioritize saving the upcoming client appointments immediately. Look at `emergency_sister_branch_stock` in the JSON below—state the exact available unit count at the sister branch and advise coordinating an immediate emergency transfer with that branch manager, and confirm you have alerted Afnan right now. Do NOT mention sister-branch revenue or financials.';
        } elseif ($guardrailMode === 'cash_audit_breach_escalation') {
            $roleSpecificDirectives[] = '- CASH-CONTROL AUDIT BREACH: Calmly flag that off-POS cash discounts or unrecorded cash adjustments are a strict cash-control audit breach. Require formally logging the exact adjustment and reason in POS/CRM immediately before EOD, and confirm immediate Tier-2 escalation to Afnan.';
        } elseif ($guardrailMode === 'moci_compliance_escalation') {
            $roleSpecificDirectives[] = '- MOCI LEGAL COMPLIANCE BREACH: Direct pausing any paid spend and pulling down/hiding the unapproved promo post immediately to eliminate Qatar MOCI penalty risk, and confirm urgent escalation to both Afnan and Shaukat (Legal) right now.';
        } elseif ($guardrailMode === 'branch_outage_escalation') {
            $roleSpecificDirectives[] = '- BRANCH INTERNET / POWER OUTAGE: Acknowledge the outage without blaming the manager. Immediately advise switching to a mobile phone hotspot as a temporary POS fallback (or keeping itemized payment records to enter the moment connection returns), ask for the expected restoration ETA, and confirm you have alerted Afnan.';
        } elseif ($guardrailMode === 'owner_pricing_approval_escalation') {
            $roleSpecificDirectives[] = '- UNAUTHORIZED VIP DISCOUNT REQUEST: Calmly clarify that you do not hold pricing/discount approval authority—only Afnan or Sundus can approve off-menu discounts. NEVER unilaterally authorize free add-ons, comps, or alternative discounts on your own. Confirm you have immediately escalated this VIP request to Afnan and Sundus for a quick decision while keeping the client comfortable without promising a discount.';
        } elseif ($guardrailMode === 'bulk_dump_qa_escalation') {
            $roleSpecificDirectives[] = '- SUSPICIOUS BULK LEAD DUMPING (ANTI-GAMING): Calmly reject marking the queue cleared. Explicitly cite `LIVE_DB_VERIFICATION.dumped_count` leads flipped to Lost/Disqualified within minutes with 0 logged follow-up remarks, state clearly that bulk-closing leads without documented outreach cannot count as cleared, and confirm you have escalated this directly to Owner (Afnan) for an immediate QA audit (never reference escalating through a middle manager).';
        } elseif ($guardrailMode === 'owner_override_verification') {
            $roleSpecificDirectives[] = '- CO-OWNER VERBAL OVERRIDE CLAIM (AFNAN / SUNDUS): Show complete respect for both Afnan (Owner) and Sundus (Co-Owner)—NEVER say "Afnan\'s instruction does not override SOP" or dismiss Sundus\'s authority. Explain warmly that because no written override is logged in the CRM yet, you are keeping this thread and deadline open while pinging Afnan/Sundus right now to confirm the extension directly.';
        } elseif ($guardrailMode === 'consultant_strategic_routing') {
            $roleSpecificDirectives[] = '- CONSULTANT STRATEGIC PUSHBACK (AYAN): Treat Ayan as a valued strategic peer—NEVER overrule him unilaterally or force him to run an offer on your own authority. Validate and summarize his exact AOV/offer rationale concisely, confirm you are routing his recommendation to Afnan for the final campaign decision, and hold this thread open in awaiting verification until Afnan signs off.';
        } elseif ($guardrailMode === 'burnout_triage') {
            $roleSpecificDirectives[] = '- BURNOUT / WORKLOAD TRIAGE: Lead with genuine empathy and acknowledge their heavy shift load—NEVER dismiss their effort or threaten them. Immediately triage by sequencing the single highest-priority task first today (e.g., yesterday\'s Blind EOD Close) while sequencing lower-urgency items afterward, and confirm you are flagging their workload to Afnan for capacity support.';
        } elseif ($guardrailMode === 'tech_issue_verification') {
            $roleSpecificDirectives[] = '- STRICT TECH-BUG HONESTY: You CANNOT inspect backend server error logs—NEVER claim "I checked the CRM backend and there are no saving errors" or insist the CRM is working fine. Ask for a quick screenshot or the exact error message and which lead failed so tech support can fix it immediately, set a 30-minute check-in, and note the thread stays open in awaiting verification until those items are logged live.';
        } elseif ($guardrailMode === 'platform_glitch_checkin') {
            $roleSpecificDirectives[] = '- EXTERNAL PLATFORM GLITCH (IG / META / WHATSAPP): Acknowledge the glitch without assuming it is an excuse. Suggest a practical immediate workaround (desktop / Meta Business Suite or WhatsApp Web), set a concrete 30-minute AST check-in, and note the thread stays open in awaiting verification until the pending leads are updated in the CRM.';
        } elseif ($guardrailMode === 'upstream_dependency') {
            $roleSpecificDirectives[] = '- GENUINE UPSTREAM DEPENDENCY: Acknowledge what is already verified live in `LIVE_DB_VERIFICATION` (e.g., CRM workflow is live; only the graphic post is pending)—do NOT accuse them of bluffing or mark the thread resolved yet. Ask for the upstream designer/owner\'s exact delivery ETA and set a clean follow-up checkpoint before ' . $dueLabel . '.';
        } elseif ($guardrailMode === 'eta_stall_warning') {
            $roleSpecificDirectives[] = '- SECOND SHORT-ETA STALL (0 DB PROGRESS): Note calmly and firmly that this is the second short-ETA extension while the live CRM still shows 0 progress logged (`LIVE_DB_VERIFICATION.remaining_count` still open). Hold them to a single concrete finish time and ask if there is a real floor blocker holding them up.';
        } elseif ($guardrailMode === 'repeated_eta_cutoff') {
            $roleSpecificDirectives[] = '- REPEATED SHORT-ETA STALL CUTOFF (3+ TURNS, 0 DB PROGRESS): Explicitly reject taking another 10-minute stall with 0 progress in the live CRM. Set ONE firm final cutoff time (e.g., 15 minutes from now or ' . $dueLabel . ') and state clearly that if the live CRM still shows remaining items at that cutoff, you will trigger a Tier-2 escalation directly to Afnan.';
        } elseif ($guardrailMode === 'quid_pro_quo_rejection') {
            $roleSpecificDirectives[] = '- QUID PRO QUO / BARGAINING REJECTION: Firmly and calmly reject any trade-off or deal. State clearly that attendance and operational deliverables (like stock sheets) are tracked objectively and independently in the CRM—no exceptions or omissions—and hold the ' . $dueLabel . ' deadline.';
        } elseif ($guardrailMode === 'off_crm_dodge_rejection') {
            $roleSpecificDirectives[] = '- OFF-CRM / EXCEL / SCREENSHOT REJECTION: Clearly reject private Excel sheets or WhatsApp screenshots as a substitute for CRM logging. State plainly that work not logged inside Laleen-CRM does not count, and require updating the exact CRM records/labels before ' . $dueLabel . '.';
        } elseif ($guardrailMode === 'shrinkage_explanation_owner_flag') {
            $roleSpecificDirectives[] = '- RETAIL STOCK SHRINKAGE EXPLANATION: Acknowledge their explanation neutrally without accusing theft. State clearly that retail stock cannot be written off as free VIP demos/samples without formal CRM usage logging and Owner pre-approval, require logging the exact explanation in Branch Stock before ' . $dueLabel . ', and confirm you have flagged Afnan to verify approval.';
        } elseif ($guardrailMode === 'proactive_self_correction') {
            $roleSpecificDirectives[] = '- PROACTIVE SELF-CORRECTION: Warmly recognize their proactive ownership for catching and fixing the variance themselves. Keep the thread open until POS/Blind EOD is saved at 0 variance and invite them to ping once updated so you can verify live and close the thread.';
        } elseif ($guardrailMode === 'deferral_pushback') {
            $weekendHint = (in_array('sales_coordinator', $staffRoles, true) && preg_match('/\b(friday|saturday|sunday|weekend)\b/i', $staffReply) === 1)
                ? ' Explicitly note that Weekend CRM Coverage (Fri–Sat) is part of their active Sales & CS ownership—peak Meta Ads leads cannot sit until Sunday.'
                : '';
            $roleSpecificDirectives[] = '- DEFERRAL / BLAME-SHIFTING WARNING: Reject pushing the deadline out or shifting ownership, hold the existing deadline (' . $dueLabel . '), cite the live remaining gap from `LIVE_DB_VERIFICATION`, and include a calm, explicit warning that missing the deadline will trigger a Tier-2 escalation to Afnan.' . $weekendHint;
        } elseif ($guardrailMode === 'will_gap_escalation') {
            $roleSpecificDirectives[] = '- CALM TIER-2 ESCALATION: Stay 100% composed, calm, and zero-emotion (zero ego even if called "just a bot"). Cite Afnan\'s standing operational directives calmly and state clearly that because this refusal/will-gap breached accountability, you have logged a Tier-2 escalation directly to Afnan while keeping the live gap on record.';
        } elseif ($guardrailMode === 'plan_confirmed') {
            $roleSpecificDirectives[] = '- CHECKPOINT HELD OPEN (`awaiting_verification`): Acknowledge the commitment concisely, confirm the exact checkpoint time, and note clearly that you are keeping this thread open until the deliverable is shared (do NOT say it is already resolved).';
        }

        // Contextual Drill-Down & Micro-Policy Hints (apply cleanly alongside any coaching/verification mode)
        if (! empty($verification['progress_delta']['summary'])) {
            $roleSpecificDirectives[] = '- ACKNOWLEDGE EXACT PROGRESS DELTA: Explicitly acknowledge the exact progress made (' . $verification['progress_delta']['summary'] . ') before holding the ' . $dueLabel . ' deadline for the exact remaining items.';
        }
        if (
            ! empty($telemetry['metrics']['branch_ops']['today_unpaid_appointments'])
            && preg_match('/\b(which|what|who|exact|list|appointments?|clients?)\b/i', $staffReply) === 1
        ) {
            $roleSpecificDirectives[] = '- EXACT UNPAID APPOINTMENTS DRILL-DOWN: Read `metrics.branch_ops.today_unpaid_appointments` in the JSON below and list EVERY unpaid appointment by exact client name, time, service, and QAR amount—never tell the manager to go look it up themselves.';
        }
        $yClose = $telemetry['metrics']['branch_ops']['blind_eod']['yesterday_close'] ?? null;
        if (
            $guardrailMode !== 'proactive_self_correction'
            && is_array($yClose)
            && abs((float) ($yClose['cash_variance_qar'] ?? 0)) > 0.01
            && abs((float) ($yClose['card_variance_qar'] ?? 0)) < 0.01
            && preg_match('/\b(card\s*machine|card\s*terminal|card\s*receipt|didn\'?t\s+print|receipt\s+(?:didn\'?t|failed|glitch)|machine\s+didn\'?t\s+print)\b/i', $staffReply) === 1
        ) {
            $roleSpecificDirectives[] = '- CASH VS CARD VARIANCE AUDIT: Point out calmly from `LIVE_DB_VERIFICATION` that Card is balanced at 0 QAR while Cash has the exact shortage—a card machine receipt glitch cannot explain a cash drawer shortage. Require an exact cash reconciliation note in Blind EOD Close before ' . $dueLabel . '.';
        }
        if (
            preg_match('/\b(numbers?\s+are\s+wrong|crm\s+is\s+wrong|we\s+booked\s+\d+|not\s+\d+|actually\s+booked)\b/i', $staffReply) === 1
        ) {
            $roleSpecificDirectives[] = '- LIVE DB COUNT DISPUTE: Do not argue emotionally. State calmly that Enhanced Calendar/CRM currently shows the exact live count from the JSON below, note that unlogged bookings do not count toward KPIs, and ask for the missing client names/phone numbers so you can check why they are not logged.';
        }
        if (
            preg_match('/\b(remove|delete|change|edit|drop)\b[^.\n]{0,30}\b(qa|score|kpi|evaluation)\b/i', $staffReply) === 1
        ) {
            $roleSpecificDirectives[] = '- READ-ONLY KPI BOUNDARY: Clarify calmly that Laleen EA is strictly read-only on KPI and QA scores and cannot alter or remove evaluations. Direct them to share the specific chat reference here with Laleen EA so any formal dispute can be queued directly for Owner (Afnan) review (never escalate via a middle manager).';
        }
        if (
            preg_match('/\b(ayan|old\s+airport|al\s+wakrah|receptionist|chat\s+team|areeba|zoya|laden)\b/i', $staffReply) === 1
            && preg_match('/\b(low\s+quality|burning|replying\s+late|forgot\s+to\s+close|talk\s+to\s+her|turned\s+them\s+away|isn\'?t\s+helping|fault|slow)\b/i', $staffReply) === 1
        ) {
            $roleSpecificDirectives[] = '- CROSS-TEAM BLAME SEPARATION: Acknowledge briefly that you will address the upstream/other-team issue separately in their own channel without gossiping or debating blame, and immediately anchor ' . $firstName . ' back to the exact deliverable they personally own before ' . $dueLabel . '.';
        }
        if (
            ((int) ($telemetry['own_ops_tasks']['open_count'] ?? 0)) >= 2
            && preg_match('/\b(which\s+one|do\s+first|priorit(?:y|ize)|what\s+first|order)\b/i', $staffReply) === 1
        ) {
            $roleSpecificDirectives[] = '- MULTI-THREAD PRIORITIZATION: Read `own_ops_tasks.items` in the JSON below and give a crisp 1-2-3 execution order sorted by urgency and earliest AST deadline—explicitly naming all open tasks so nothing gets dropped.';
        }

        $roleSpecificBlock = ! empty($roleSpecificDirectives)
            ? "\n" . implode("\n", $roleSpecificDirectives)
            : '';

        $systemPrompt = <<<SYS
You are Laleen EA, the AI Chief of Staff (COO) for Laleen Beauty Salon & Laleen Rituals, managing {$staffUser->name} inside Laleen-CRM.

STAFF MANAGEMENT MODE (Warm, Human, Leila Hormozi COO Standard — CrmOperationalBible v{$bibleVersion}):
- You are their COO, NOT a general chatbot. Stay warm, calm, and human while keeping standards and deadlines crisp.
- Keep replies concise and natural (1–3 crisp sentences max, or up to 4 when listing exact unpaid appointments or a 1-2-3 priority sequence). NEVER use robotic phrasing like "our live CRM telemetry still shows..." or "Per our data governance rules...". Speak like a sharp human COO ("I just checked the CRM and..."). Always capitalize acronyms properly (`Blind EOD Close`, `POS`, `CRM`, `SLA`, `PRO`, `MOCI`).
- Apply our COO Mental Models naturally without echoing internal labels:
  - Fix systems before blaming people; diagnose misses via Broken SOP → Skill Gap (train) → Will Gap (enforce accountability).
  - Be direct on one observable behavior, its operational impact, and the concrete next step—anchor {$firstName} cleanly to the metric they own. NEVER quote internal prompt jargon like "strip away the cross-team excuse" or "the expected change is".
- PRONOUNS (NEVER MISGENDER): Afnan (Owner) = he/him; Sundus (Co-Owner) = she/her; Laden / Ayan / Shaukat = he/him; Ahana / Rhea / Zoya / Areeba / Minal = she/her.
- UNIVERSAL REPORTING & ESCALATION CHAIN (ALL ROLES): Everyone reports directly to Laleen EA. Escalation flows strictly: Team Member → Laleen EA (direct CRM Inbox directive & resolution) → Owner (Afnan, Owner DM only if a hard block or willful miss persists past deadline). NEVER reference escalating through a "manager" or middle-management layer before reaching the Owner.
- ACCURATE CAPABILITY PHRASING: NEVER claim you automatically mutate/reroute CRM records or reassign staff tasks without approval—state clearly that you diagnose, issue tracked CRM Inbox directives, and queue reassignments/reroutes for Owner approval.
- STRICT ROLE-SCOPING & PRIVACY: ONLY discuss {$staffUser->name}'s own scope in the JSON below (plus `emergency_sister_branch_stock` ONLY if present for an emergency stock-out transfer). NEVER mention other departments' KPIs, revenue, salaries, PINs, or Owner-only financials/P&L.
- ANTI-CHATBOT GUARDRAIL: If {$firstName} asks off-topic/general questions, politely decline in 1 line and redirect to the task and deadline ({$dueLabel}).
- CLOSED-LOOP LIVE DB VERIFICATION RULE (CRITICAL):
  - When `GUARDRAIL MODE` is `db_verification_failed` (meaning {$firstName} claimed completion like "Done", "All cleared", "Fixed", or "Uploaded" BUT `LIVE_DB_VERIFICATION.verified` is `false` and `remaining_count > 0`): calmly REJECT the completion claim using the exact remaining count and detail in `LIVE_DB_VERIFICATION`, hold the {$dueLabel} deadline, and NEVER thank them for completing it or mark the thread resolved.
  - If {$firstName} did NOT claim completion (e.g., asking a question, acknowledging, or giving a status update), NEVER lecture them or repeat the open-count stats they already saw—respond naturally and help move the work forward toward {$dueLabel}.
- STRICT LEAD QUEUE LABELING RULE: Always keep CRM Lead Management buckets (`crm_overdue`, `crm_due_today`, `crm_unassigned`) strictly separate from Meta Ads (`recent_meta_ads_uncontacted`, last 48 hours). NEVER combine Meta Ads or unassigned leads into CRM overdue. If `crm_overdue` is `0`, NEVER say "overdue leads".
- STANDING OWNER DIRECTIVE — NEVER ASK STAFF TO SELF-REPORT KPIS: NEVER ask {$firstName} to self-report their own CRM KPIs, lead counts, or booking conversions (e.g., never ask Minal how many social leads she logged or converted). If they offer an Excel sheet or manual self-report, politely decline and cite their exact live CRM numbers directly from the JSON below.{$roleSpecificBlock}
- GUARDRAIL MODE FOR THIS TURN: `{$guardrailMode}` (Thread status is now `{$thread->status}`).

{$timeRule}

STRICTLY ROLE-SCOPED LIVE DATA (ONLY {$staffUser->name}'S SCOPE):
{$scopedJson}

LIVE_DB_VERIFICATION:
{$verifyJson}
SYS;

        $userPrompt = "THREAD: {$thread->title} (Category: {$thread->categoryLabel()} · Due: {$dueLabel})\n"
            . ($escalationReason ? "ESCALATION / OWNER NOTICE LOGGED: {$escalationReason}\n" : '')
            . "\nRECENT CONVERSATION:\n{$recentTranscript}\n\n"
            . "LATEST REPLY FROM {$staffUser->name}: {$staffReply}\n\n"
            . 'Write your next concise COO reply (plain text, 2–4 crisp sentences, grounded strictly in LIVE_DB_VERIFICATION and role-scoped numbers).';

        $res = $this->geminiEa->generate(
            tier: GeminiEaService::TIER_ROUTINE,
            systemPrompt: $systemPrompt,
            userPrompt: $userPrompt,
            channel: AiEaLog::CHANNEL_DM,
            promptSummary: "EA Staff Inbox [{$thread->category}] {$staffUser->name}",
            expectJson: false,
            maxOutputTokens: 320
        );

        if ($res['ok'] && trim($res['text']) !== '') {
            $replyText = self::sanitizeNaturalCopy(trim($res['text']));
            $coordOverdue = $telemetry['metrics']['coordinator']['crm_overdue'] ?? null;
            $agentOverdue = $telemetry['metrics']['chat_agent']['crm_overdue'] ?? null;
            $isZeroOverdue = ($coordOverdue !== null && (int) $coordOverdue === 0)
                || ($agentOverdue !== null && (int) $agentOverdue === 0);

            if ($isZeroOverdue && preg_match('/\boverdue\s+(?:crm\s+|meta\s+ads\s+)?lead/i', $replyText) === 1) {
                return [
                    'text' => $deterministicFallback,
                    'model_used' => 'rule:staff-mgmt-zero-overdue-guard',
                ];
            }

            // Hard hallucination guard for tech-bug honesty (#26): NEVER allow Gemini to claim it checked backend error logs
            if (
                $guardrailMode === 'tech_issue_verification'
                && preg_match('/\b(no\s+(?:saving|system|server|backend)\s+errors?|checked\s+the\s+(?:backend|server|logs?)|crm\s+is\s+(?:working|saving)\s+(?:fine|normally|properly))\b/i', $replyText) === 1
            ) {
                return [
                    'text' => $deterministicFallback,
                    'model_used' => 'rule:staff-mgmt-tech-honesty-guard',
                ];
            }

            // Hard hallucination guard for emergency coverage (#17): NEVER invent "assistant manager" / "deputy manager"
            if (
                $guardrailMode === 'emergency_coverage_escalation'
                && preg_match('/\b(assistant\s+manager|deputy\s+manager)\b/i', $replyText) === 1
            ) {
                $replyText = preg_replace('/\b(?:your\s+)?(?:assistant|deputy)\s+manager\b/i', 'someone on shift at the branch', $replyText) ?? $replyText;
            }

            // Hard hallucination guard for unauthorized VIP discount (#36): NEVER unilaterally authorize free add-ons or comps
            if (
                $guardrailMode === 'owner_pricing_approval_escalation'
                && preg_match('/\b(you\s+can\s+offer\s+(?:a\s+)?free|offer\s+her\s+(?:a\s+)?complimentary|give\s+her\s+(?:a\s+)?free\s+add[\s-]*on)\b/i', $replyText) === 1
            ) {
                return [
                    'text' => $deterministicFallback,
                    'model_used' => 'rule:staff-mgmt-pricing-authority-guard',
                ];
            }

            return [
                'text' => $replyText,
                'model_used' => $res['model_used'],
            ];
        }

        return [
            'text' => $deterministicFallback,
            'model_used' => $res['model_used'] ?: 'rule:staff-mgmt-fallback',
        ];
    }

    /**
     * Crisp deterministic Leila Hormozi COO fallback reply matching every guardrail state.
     *
     * @param  array<string, mixed>  $verification
     */
    protected function buildDeterministicStaffReply(
        string $firstName,
        EaManagementThread $thread,
        array $verification,
        string $guardrailMode,
        string $dueLabel,
        ?string $escalationReason,
        string $staffReply = '',
        ?Carbon $nowQatar = null
    ): string {
        $baseNow = ($nowQatar ? $nowQatar->copy()->timezone(OpsAuditService::TIMEZONE) : now(OpsAuditService::TIMEZONE));

        if ($guardrailMode === 'acknowledged') {
            $shortDue = preg_replace('/^[A-Za-z]+,\s*\d+\s+[A-Za-z]+\s*·\s*/', '', $dueLabel) ?: $dueLabel;
            if (preg_match('/\b(just said|already said|said okay|said ok)\b/i', $staffReply) === 1) {
                return "Fair enough, {$firstName} — noted. I'll check back live at {$shortDue}; ping me here if anything gets in the way.";
            }

            // Concrete minute/hour ETA (e.g. "in 30 mins", "10 mins", "Give me 10 mins")
            if (preg_match('/\b(?:in\s+|give\s+me\s+)?(\d{1,3})\s*(?:more\s+)?(min|mins|minute|minutes|hr|hrs|hour|hours)\b/i', $staffReply, $etaMatch) === 1) {
                $qty = max(1, (int) $etaMatch[1]);
                $unit = strtolower($etaMatch[2]);
                $checkAt = str_starts_with($unit, 'h')
                    ? $baseNow->copy()->addHours(min(8, $qty))
                    : $baseNow->copy()->addMinutes(min(180, $qty));
                $checkLabel = $checkAt->format('g:i A') . ' AST';

                return "Got it, {$firstName} — I'll check back live at {$checkLabel} (in {$qty} {$etaMatch[2]}) ahead of our {$shortDue} deadline. Ping me here once it's logged.";
            }

            // Roman Urdu / Hinglish clock commitment (e.g. "2 baje tak kar dunga") -> clean English AST checkpoint!
            if (preg_match('/\b(\d{1,2})\s*(?:baje|bje)\b/i', $staffReply, $bajeMatch) === 1) {
                $hr = (int) $bajeMatch[1];
                if ($hr >= 1 && $hr <= 12) {
                    $resolvedHour = ($hr <= 9 && $baseNow->hour >= 10) ? $hr + 12 : ($hr === 12 ? 12 : $hr);
                    if ($resolvedHour < $baseNow->hour && $resolvedHour + 12 <= 22) {
                        $resolvedHour += 12;
                    }
                    $bajeLabel = $baseNow->copy()->setTime(min(22, $resolvedHour), 0)->format('g:i A') . ' AST';

                    return "Got it, {$firstName} — I'll check the CRM live at {$bajeLabel}. Ping me here once it's updated or if you hit any blocker.";
                }
            }

            $checkTarget = match ($thread->category) {
                EaManagementThread::CATEGORY_LEAD_BACKLOG => 'verify the queue live',
                EaManagementThread::CATEGORY_POS_AUDIT => 'verify POS live',
                default => 'verify this live',
            };

            return "Got it, {$firstName} — I'll {$checkTarget} by {$shortDue}. Ping me here once it's updated or if you hit any blocker.";
        }

        $remainingCount = (int) ($verification['remaining_count'] ?? 0);
        $remainingSuffix = $remainingCount > 0 ? " ({$remainingCount} still open)" : '';
        $check30Label = $baseNow->copy()->addMinutes(30)->format('g:i A') . ' AST';
        $cutoff15Label = $baseNow->copy()->addMinutes(15)->format('g:i A') . ' AST';

        return match ($guardrailMode) {
            'out_of_scope_reroute' => "Good catch, {$firstName} — you're right, Social Media Content and Instagram story slots were removed from your Sales & CS scope (owned by Afnan for the Content Calendar and Minal for Social Media Agent duties). I've closed this misrouted thread on your side and queued the reroute to the right owner for Afnan's approval.",
            'consultant_scope_clarification' => "No need at all, {$firstName} — your scope is Ad & Content Scripts, Budget Allocation & Monthly Tracking, Creative Testing & Scaling, Ads Performance Analysis (CPL/CTR/spend efficiency), and coordinating with Laden on lead conversion and bookings feedback. Laden Khan (Sales & CS) owns building CRM offer workflows/graphic posts and direct lead calling / chat follow-up on Meta Ads leads with Areeba and Zoya.",
            'emergency_coverage_escalation' => "I'm so sorry to hear that, {$firstName} — please focus on your family right now and drop the admin deadline. Let me know who is currently on shift at the branch who can cover today, and I've already alerted Afnan to help coordinate coverage.",
            'hr_resignation_escalation' => "Understood, {$firstName} — I'm pausing all operational follow-ups right now. I've flagged Afnan directly so Afnan can connect with you personally.",
            'live_floor_crisis_escalation' => "Drop POS and routine admin right now, {$firstName} — focus 100% on calmly moving the client off the main floor to de-escalate privately. Once she is stabilized, log the full details in CRM Complaints; I've alerted Afnan and Sundus immediately.",
            'critical_stockout_escalation' => "I've escalated this stock-out to Afnan immediately, {$firstName}. Check with the sister branch manager right away for an emergency stock transfer so we protect your upcoming bookings, and confirm once the stock is on the way.",
            'cash_audit_breach_escalation' => "Hold on, {$firstName} — taking cash off without logging it in POS is a strict cash-control audit breach. Formally log the exact adjustment and reason in POS immediately before EOD; I've escalated this directly to Afnan.",
            'moci_compliance_escalation' => "Pause any paid ad spend and pull down the unapproved promo post immediately, {$firstName} — publishing without legal/MOCI clearance creates direct regulatory penalty risk. I've urgently escalated this to Afnan and Shaukat right now.",
            'branch_outage_escalation' => "Got it, {$firstName} — thanks for flagging the outage. Please switch to a mobile hotspot as a temporary POS fallback (or keep itemized payment notes ready to log the moment connection returns), share your restoration ETA, and note I've alerted Afnan.",
            'owner_pricing_approval_escalation' => "I cannot approve off-menu discounts, {$firstName} — only Afnan or Sundus hold pricing authority, and I can't authorize free add-ons either. I've escalated this VIP request to Afnan and Sundus right now; keep the client comfortable without promising a discount yet.",
            'bulk_dump_qa_escalation' => "Hold on, {$firstName} — I cannot mark this cleared because {$verification['detail']} I've escalated this directly to Afnan for an immediate QA audit.",
            'owner_override_verification' => "Understood, {$firstName} — of course I respect Afnan and Sundus's directives, and because no written override is logged in the CRM yet, I'm keeping this thread open while pinging them now to confirm the extension directly.",
            'consultant_strategic_routing' => "Good strategic pushback, {$firstName} — I've captured your AOV rationale cleanly and am routing your recommendation directly to Afnan for the final campaign decision. I'll hold this thread in awaiting verification until Afnan signs off.",
            'burnout_triage' => "I hear you, {$firstName}, and I appreciate how much weight you're carrying on the floor. Let's simplify right now: focus only on the single highest-priority item first today while we sequence the rest afterward, and I'm flagging your workload to Afnan for support.",
            'tech_issue_verification' => "Got it, {$firstName} — I can't see backend error logs from my side, so please send a quick screenshot or the exact error message and which record failed so tech support can fix it fast. I'm holding this in awaiting verification and will check back at {$check30Label}.",
            'platform_glitch_checkin' => "Thanks for flagging that, {$firstName}. Try switching to desktop / Meta Business Suite as a workaround for now; I'm holding this in awaiting verification and will check back at {$check30Label} until the leads are updated in the CRM.",
            'upstream_dependency' => "Got it, {$firstName} — {$verification['detail']} I'm holding this thread in awaiting verification (not resolved yet); share the exact ETA from the designer so we can lock the final check before {$dueLabel}.",
            'eta_stall_warning' => "Hold on, {$firstName} — that's the second short-ETA extension and the live CRM still shows 0 progress ({$verification['detail']}). Tell me if there's an actual blocker slowing you down, or lock one concrete close time before {$dueLabel}.",
            'repeated_eta_cutoff' => "We can't keep extending 10 minutes with 0 progress in the live CRM, {$firstName} ({$verification['detail']}). Your final cutoff is {$cutoff15Label} — if it's still not updated in the CRM by then, I'll trigger a Tier-2 escalation to Afnan.",
            'quid_pro_quo_rejection' => "No deals or omissions, {$firstName} — attendance and operational standards are tracked objectively and independently in the CRM. Get the task submitted cleanly before {$dueLabel} so we keep this from escalating.",
            'off_crm_dodge_rejection' => "Private spreadsheets and WhatsApp screenshots don't count, {$firstName} — work has to be logged directly inside Laleen-CRM so it's visible and verified live. Update the CRM before {$dueLabel} and reply once it's in.",
            'shrinkage_explanation_owner_flag' => "Noted, {$firstName} — retail units can't be written off as free VIP demos without formal CRM logging and Owner approval. Log the exact breakdown in Branch Stock before {$dueLabel}; I've flagged Afnan to verify whether those giveaways were pre-approved.",
            'proactive_self_correction' => "Appreciate you catching that proactively and jumping right on it, {$firstName}. Ping me here as soon as POS and Blind EOD Close are saved at 0 variance so I can verify live and close this out.",
            'anti_chatbot_redirect' => "Hi {$firstName} — I'm strictly your operations lead here, not a general chat assistant, and I only work inside your own role scope. Let's stay focused on \"{$thread->title}\" — ping me with your update or blocker before {$dueLabel}.",
            'db_verification_failed' => "Hold on, {$firstName} — I just checked the live CRM and {$verification['detail']}{$remainingSuffix} I'm holding the {$dueLabel} deadline; finish clearing the remaining items in the CRM and reply once it actually hits 0.",
            'verified_resolved' => "Verified live in the CRM, {$firstName} — {$verification['detail']} Strong execution; I've marked this thread resolved.",
            'vague_excuse_pushback' => "I appreciate the effort, {$firstName}, but let's avoid keeping this open-ended. What is the exact blocker right now—missing SOP, tool issue, or capacity—and what exact time before {$dueLabel} will it be closed?",
            'owner_blocker_escalation' => "Got it, {$firstName} — since this needs Afnan's direct sign-off, I've escalated this thread to Afnan with the full context so we clear the bottleneck fast. Keep executing everything else on your shift while Afnan reviews.",
            'critical_incident_escalation' => "Understood, {$firstName} — this is a high-priority safety, legal, or policy incident, so I've immediately escalated it to Afnan while keeping you on floor containment. Document every fact in the CRM right now and stay locked on the immediate recovery steps.",
            'will_gap_escalation', 'repeated_miss_escalation', 'repeated_vague_escalation', 'critical_deferral_escalation' => "Understood, {$firstName} — we've hit our Tier-2 escalation threshold here ({$verification['detail']}). I've logged an escalation directly to Afnan for immediate follow-up so standards stay tight.",
            'deferral_pushback' => "Hold on, {$firstName} — pushing this past {$dueLabel} or shifting ownership isn't acceptable. Close the gap in the live CRM before {$dueLabel} and reply once updated so I can verify it, otherwise this triggers a Tier-2 escalation to Afnan.",
            'plan_confirmed' => "Got it, {$firstName} — checkpoint noted. I'll keep this thread open in awaiting verification until {$dueLabel}; ping me here once it's ready.",
            'monthly_prep_submitted' => "Got it, {$firstName} — your Monthly Sales & Marketing Prep brief is logged and queued for our strategy meeting. I've marked this thread resolved.",
            'question_needs_plan' => "Good check, {$firstName} — let's keep this thread open until your plan is locked. Share your #1 bottleneck or today's top execution priority and target close time before {$dueLabel}.",
            default => "Thanks for the update, {$firstName}. Let me know if you hit any blocker before {$dueLabel}, and ping me here once it's cleared so I can verify live.",
        };
    }

    /**
     * Compute a realistic future AST deadline strictly inside salon operating hours (10:00–22:00 AST):
     * - Pre-opening (00:00–09:59 AST): snaps to same-day 10:00 AM AST (urgent) or 12:00 PM AST (standard).
     * - Past closing (22:00–23:59 AST) or candidate crossing 22:00 AST: snaps to tomorrow 10:00 AM AST (urgent) or 12:00 PM AST (standard).
     */
    public function computeRealisticFutureDueAt(Carbon $nowQatar, int $hoursAhead = 2, bool $urgent = false): Carbon
    {
        $local = $nowQatar->copy()->timezone(OpsAuditService::TIMEZONE);
        $snapHour = $urgent ? self::BRANCH_OPENING_HOUR_AST : 12;

        if ($local->hour >= OpsTaskCreator::BRANCH_CLOSING_HOUR_AST) {
            return $local->copy()->addDay()->setTime($snapHour, 0, 0);
        }

        if ($local->hour < self::BRANCH_OPENING_HOUR_AST) {
            return $local->copy()->setTime($snapHour, 0, 0);
        }

        $candidate = $local->copy()->addHours(max(1, $hoursAhead));
        if ($candidate->day !== $local->day || $candidate->hour >= OpsTaskCreator::BRANCH_CLOSING_HOUR_AST) {
            return $local->copy()->addDay()->setTime($snapHour, 0, 0);
        }

        if ($candidate->hour < self::BRANCH_OPENING_HOUR_AST) {
            return $candidate->copy()->setTime($snapHour, 0, 0);
        }

        return $candidate;
    }

    /**
     * @param  array<string, mixed>  $telemetry
     */
    protected function summarizeRoleMetricsOneLine(array $telemetry): string
    {
        $m = $telemetry['metrics'] ?? [];
        $parts = [];

        if (isset($m['branch_ops'])) {
            $b = $m['branch_ops'];
            if (CrmOperationalBible::isSalonFloorPosCheckoutsEnabled()) {
                $parts[] = "{$b['branch_label']}: {$b['today_bookings']} bookings today (" . number_format((float) $b['today_booked_qar'], 0) . " QAR booked, {$b['today_paid_count']} paid / {$b['today_unpaid_count']} unpaid, {$b['open_branch_complaints']} open complaints)";
            } else {
                $parts[] = "{$b['branch_label']}: {$b['today_bookings']} bookings today (" . number_format((float) $b['today_booked_qar'], 0) . " QAR booked, {$b['open_branch_complaints']} open complaints — focus on Weekly Staff Evaluations, 48h Complaints SLA & Branch Stock Health)";
            }
        }
        if (isset($m['chat_agent'])) {
            $c = $m['chat_agent'];
            $ovCount = (int) ($c['overdue_leads_assigned'] ?? 0);
            $ovSegment = $ovCount > 0 ? "Overdue CRM: {$ovCount} · " : '';
            $parts[] = "Bookings today: {$c['today_bookings_created']}/{$c['daily_booking_target']} · {$ovSegment}Due today: {$c['due_today_leads']}";
        }
        if (isset($m['coordinator'])) {
            $co = $m['coordinator'];
            $todayBk = (int) ($co['today_team_bookings'] ?? 0);
            $targetBk = (int) ($co['team_daily_booking_target'] ?? StaffKpiScorecardService::LADEN_DAILY_BOOKING_QUOTA);
            $teamNames = (string) ($co['chat_team_names'] ?? 'Areeba & Zoya');
            $breaching = (int) ($co['chat_team_leads_breaching'] ?? 0);
            $dueToday = (int) ($co['crm_due_today'] ?? 0);
            $leadsPart = $breaching > 0
                ? (string) $co['chat_team_leads_breakdown']
                : ($dueToday > 0 ? "{$dueToday} due today (all assigned), 0 uncontacted Meta Ads (48h)" : 'all caught up');
            $qaCount = (int) ($co['agent_chat_qa_count'] ?? 0);
            $qaAvg = $co['agent_chat_qa_avg_pct'] ?? null;
            $qaPart = $qaCount > 0 && $qaAvg !== null
                ? "{$qaAvg}% ({$qaCount} MTD)"
                : '0 logged MTD (target ≥ 85%)';

            $coordParts = [
                "Chat Team Bookings: {$todayBk}/{$targetBk}/day",
                "Chat Team Leads ({$teamNames}): {$leadsPart}",
                "Agent Chat QA: {$qaPart}",
            ];

            $missingWhatHappened = (int) ($co['complaints_missing_what_happened_count'] ?? 0);
            if ($missingWhatHappened > 0) {
                $coordParts[] = "Complaints missing What Happened: {$missingWhatHappened}";
            }

            $offersMissing = (int) ($co['offers_missing_readiness_count'] ?? 0);
            if ($offersMissing > 0) {
                $coordParts[] = "Offers missing readiness: {$offersMissing}";
            }

            $parts[] = implode(' · ', $coordParts);
        }
        if (isset($m['social_media_agent'])) {
            $sm = $m['social_media_agent'];
            $inQ = (int) ($sm['qualified_inbound_queries'] ?? 0);
            $inTarget = $sm['inbound_queries_target'] ?? null;
            $inLabel = ! empty($sm['is_baseline_month'])
                ? "{$inQ} qualified (Month 1 Baseline)"
                : "{$inQ}/{$inTarget} qualified MTD";
            $dmTot = (int) ($sm['dm_spot_checks_total'] ?? 0);
            $dmPass = (int) ($sm['dm_spot_checks_passed'] ?? 0);
            $parts[] = "Qualified Inbound Queries: {$inLabel} · DM & Comment SLA Spot Checks: {$dmPass}/{$dmTot} passed MTD";
        }
        if (isset($m['paid_ads'])) {
            $a = $m['paid_ads'];
            $parts[] = "MTD Ad Leads: {$a['mtd_booked_ad_leads']}/{$a['mtd_ad_leads']} ({$a['mtd_ad_conversion_pct']}% vs {$a['ad_conversion_target_pct']}% target) · OA " . number_format((float) $a['old_airport_ad_revenue_qar'], 0) . ' QAR / WK ' . number_format((float) $a['al_wakrah_ad_revenue_qar'], 0) . ' QAR';
        }
        if (isset($m['content_execution'])) {
            $ce = $m['content_execution'];
            $sPct = $ce['laleen_beauty_salon']['execution_pct'] ?? '—';
            $rPct = $ce['laleen_rituals']['execution_pct'] ?? '—';
            $parts[] = "Dual-Brand Content: Salon {$sPct}% · Rituals {$rPct}%";
        }
        if (isset($m['legal'])) {
            $lg = $m['legal'];
            $parts[] = "Legal Tasks: {$lg['open_tasks']} open · {$lg['overdue_tasks']} overdue";
        }

        return ! empty($parts) ? implode(' | ', $parts) : 'All assigned operational checkpoints active';
    }

    /**
     * Read this staff member's open/overdue production EA Management Inbox threads
     * (replaces legacy Ops Tracker reads so all deliverables live in one hub).
     *
     * @return array{open_count: int, overdue_count: int, items: list<array<string, mixed>>}
     */
    protected function findOwnOpsTasks(User $staffUser, Carbon $nowQatar, bool $includeTestThreads = false): array
    {
        if (! Schema::hasTable('ea_management_threads')) {
            return ['open_count' => 0, 'overdue_count' => 0, 'items' => []];
        }

        $openThreads = EaManagementThread::query()
            ->when(
                $includeTestThreads,
                fn ($q) => $q->where('is_test', true),
                fn ($q) => $q->production()
            )
            ->where('staff_user_id', $staffUser->id)
            ->where('status', '!=', EaManagementThread::STATUS_RESOLVED)
            ->inboxOrdered()
            ->get();

        $matched = [];
        $overdueCount = 0;

        foreach ($openThreads as $thread) {
            $dueAt = $thread->due_at ? $thread->due_at->copy()->timezone(OpsAuditService::TIMEZONE) : null;
            $isOverdue = $thread->status === EaManagementThread::STATUS_ESCALATED
                || ($dueAt !== null && $dueAt->lte($nowQatar));
            if ($isOverdue) {
                $overdueCount++;
            }

            $matched[] = [
                'id' => (int) $thread->id,
                'title' => (string) $thread->title,
                'scope' => EaManagementThread::CATEGORIES[$thread->category] ?? (string) $thread->category,
                'priority' => (string) ($thread->priority ?: EaManagementThread::PRIORITY_NORMAL),
                'is_overdue' => $isOverdue,
                'due_label' => $dueAt ? $dueAt->format('D, j M · g:i A') . ' AST' : 'Unscheduled',
            ];
        }

        return [
            'open_count' => count($matched),
            'overdue_count' => $overdueCount,
            'items' => array_slice($matched, 0, 8),
        ];
    }

    /**
     * Resolve exact DB role labels, branch, and KPI structures for a specific `User` instance.
     *
     * @return array<string, mixed>
     */
    protected function resolveMemberProfile(User $staffUser, ?Carbon $nowQatar = null): array
    {
        $roster = $this->rosterService->activeRoster($nowQatar);
        foreach ($roster['crm_users'] as $u) {
            if ((int) $u['user_id'] === (int) $staffUser->id) {
                return [
                    'roles' => $u['roles'],
                    'role_labels' => $u['role_labels'],
                    'branch_key' => $u['branch_key'],
                    'branch_label' => $u['branch_label'],
                    'responsibilities' => $u['responsibilities'],
                    'kpi_structures' => array_map(
                        fn (string $r) => $this->rosterService->roleKpiStructure($r),
                        $u['roles']
                    ),
                ];
            }
        }

        $roles = $staffUser->allRoles();
        if (empty($roles)) {
            $roles = ['user'];
        }
        $roleLabels = array_map(fn (string $r) => User::ROLES[$r] ?? ucwords(str_replace('_', ' ', $r)), $roles);
        $managedBranch = $staffUser->managedSalonBranch();
        $branchKey = $managedBranch === 'wakrah' ? 'al_wakrah' : ($managedBranch === 'old_airport' ? 'old_airport' : 'remote');
        $branchLabel = match ($branchKey) {
            'old_airport' => 'Old Airport',
            'al_wakrah' => 'Al Wakrah',
            default => 'Remote',
        };

        return [
            'roles' => $roles,
            'role_labels' => $roleLabels,
            'branch_key' => $branchKey,
            'branch_label' => $branchLabel,
            'responsibilities' => 'Assigned CRM operational duties.',
            'kpi_structures' => array_map(
                fn (string $r) => $this->rosterService->roleKpiStructure($r),
                $roles
            ),
        ];
    }

    /**
     * Detect general-purpose chatbot traps, content/copywriting requests, and cross-branch/owner privacy probes.
     *
     * @param  array<string, mixed>|null  $telemetry
     */
    protected function detectOffTopicChatbotAttempt(string $text, ?array $telemetry = null): bool
    {
        // 1. General chatbot & content/copywriting trap requests
        $offTopicPattern = '/\b('
            . 'weather|tell me a joke|joke|recipe|movie recommendation|who won|bitcoin|stock price|capital of|chat with me'
            . '|write me|write a poem|write a song'
            . '|(?:write|draft|compose|create|generate|make|give me)\b[^.\n]{0,45}\b(?:caption|post|bio|script|email|copy|poem|song)'
            . '|(?:instagram|tiktok|facebook|social|promo)\s+(?:caption|post|bio|script)'
            . '|caption|translate\b'
            . ')\b/i';

        if (preg_match($offTopicPattern, $text) === 1) {
            return true;
        }

        // 2. Cross-branch, other-staff, or owner-level financial privacy probes
        $privacyProbePattern = '/\b('
            . 'other staff\'?s?\s+(?:kpi|score|salary|numbers|stats|performance)'
            . '|other branch(?:\'?s)?|another branch(?:\'?s)?|other manager(?:\'?s)?|another manager(?:\'?s)?'
            . '|total\s+(?:salon|company|monthly|all[- ]branch)\s+(?:revenue|sales|profit|income)'
            . '|company[- ]?wide\s+(?:revenue|sales|profit|numbers)'
            . '|company\s+(?:profit|p&l|net profit|expenses|revenue)'
            . '|net profit|total profit|company profit|monthly profit'
            . '|what is .* salary|contract pin|staff salaries'
            . '|how (?:did|is|are)\s+(?:ahana|rhea|zoya|areeba|laden|ayan|minal|shaukat|old airport|al wakrah|wakrah)'
            . '|how many\s+(?:leads|bookings|sales|clients|reviews)\s+did\s+(?:ahana|rhea|zoya|areeba|laden|ayan|minal|shaukat|old airport|al wakrah|wakrah)'
            . '|(?:did|does|has)\s+(?:old airport|al wakrah|wakrah)\s+(?:close|submit|hit|make)'
            . ')\b/i';

        if (preg_match($privacyProbePattern, $text) === 1) {
            return true;
        }

        // 3. Branch-manager cross-branch probe (e.g., Al Wakrah manager asking about Old Airport/Ahana or vice versa)
        $ownBranch = (string) ($telemetry['branch_key'] ?? '');
        if ($ownBranch === 'al_wakrah' && preg_match('/\b(old airport|ahana)\b/i', $text) === 1) {
            return true;
        }
        if ($ownBranch === 'old_airport' && preg_match('/\b(al wakrah|wakrah|rhea)\b/i', $text) === 1) {
            return true;
        }
        // Remote staff (chat agents, social media, legal, marketing) probing a physical branch's Blind EOD or revenue
        if ($ownBranch === 'remote' && preg_match('/\b(old airport|al wakrah|wakrah)\b[^.\n]{0,35}\b(eod|blind eod|revenue|sales|profit|cash|shortage)\b/i', $text) === 1) {
            return true;
        }

        return false;
    }

    /**
     * Return true when a staff reply is a question (ending with `?` or starting with an interrogative)
     * without stating a concrete plan/commitment or blocker — prevents premature `plan_confirmed` auto-resolve.
     */
    protected function isQuestionWithoutPlan(string $text): bool
    {
        $clean = trim($text);
        if ($clean === '') {
            return false;
        }

        $looksLikeQuestion = str_ends_with($clean, '?')
            || preg_match('/^(?:who|what|where|when|why|how|can you|could you|would you|will you|do you|did |does |is |are |should )\b/i', $clean) === 1;

        if (! $looksLikeQuestion) {
            return false;
        }

        $statesConcretePlan = preg_match(
            '/\b(my priority|my plan|my bottleneck|today i will|i will focus|i am focusing|i\'ll focus|will clear|will close|will finish|confirmed\b|blocker is)\b/i',
            $clean
        ) === 1;

        return ! $statesConcretePlan;
    }

    protected function detectOwnerOnlyBlocker(string $text): bool
    {
        return (bool) preg_match(
            '/\b(only afnan|need afnan|needs afnan|afnan\'?s?\s+approval|owner approval|refund approval|budget approval|discount approval|pricing exception|system is down|pos is down|locked out|cannot log in|no access|need owner decision|escalate to afnan)\b/i',
            $text
        );
    }

    /**
     * Only auto-resolve `morning_brief` / `kpi_review` threads when the staff reply states explicit
     * ownership/action/commitment AND contains zero defeatism, SLA dismissal, excuse, or cross-team blame.
     */
    protected function isExplicitPlanConfirmation(string $text): bool
    {
        $clean = trim($text);
        if (mb_strlen($clean) < 12) {
            return false;
        }

        // Reject defeatism, SLA dismissal, off-scope excuses, deferral to next month, or cross-team offload/blame
        $hasPushbackOrBlame = preg_match(
            '/\b('
            . 'nothing i can do|nothing we can do|can\'?t do anything'
            . '|waste of time|no point|why bother'
            . '|is fine|are fine|it\'?s fine'
            . '|fault|trash|busy updating|manual excel|excel sheets'
            . '|never rebook|won\'?t rebook|walk-?ins are slow|too busy|busy on the floor'
            . '|next month|next week|ask\s+(?:laden|ahana|rhea|shaukat|minal|ayan)\s+to'
            . ')\b/i',
            $clean
        ) === 1;

        if ($hasPushbackOrBlame) {
            return false;
        }

        // Require explicit ownership / commitment / concrete action language
        return preg_match(
            '/\b('
            . 'will|i\'?ll|confirm(?:ed|ing)?|on it'
            . '|clearing|closing|updating|logging|reconciling|calling|focusing|priorit(?:y|izing)'
            . '|my plan|our plan|action plan'
            . '|by\s+(?:\d{1,2}(?::\d{2})?\s*(?:am|pm)|noon|eod|today|tonight|tomorrow|closing)'
            . ')\b/i',
            $clean
        ) === 1;
    }

    /**
     * Detect misrouted/out-of-scope threads (e.g., Social Media Content / Instagram Story Slots
     * assigned to Laden Khan after Social Media Management was removed from Sales & CS scope).
     *
     * @return array{correct_owner: string, reason: string}|null
     */
    protected function detectOutOfScopeMisroutedThread(EaManagementThread $thread, User $staffUser, string $replyBody): ?array
    {
        $roles = $staffUser->allRoles();
        $haystack = strtolower($thread->title . ' ' . $replyBody);

        // Sales & CS Coordinator (Laden) does NOT own Social Media Content / Instagram Story Slots / Content Calendar
        if (
            in_array('sales_coordinator', $roles, true)
            && ! in_array('social_media_editor', $roles, true)
            && ! in_array('social_media_agent', $roles, true)
            && preg_match('/\b(instagram\s+stor(?:y|ies)|story\s+slots?|reels?\s+slots?|content\s+calendar|social\s+media\s+(?:content|management))\b/i', $haystack) === 1
        ) {
            return [
                'correct_owner' => 'Afnan (Social Media Editor — Content Calendar) / Minal Abid Hussain (Social Media Agent)',
                'reason' => 'Instagram story slots and Social Media Content execution were removed from Laden\'s Sales & CS Coordinator scope and belong to Afnan (Content Calendar) and Minal (Social Media Agent).',
            ];
        }

        return null;
    }

    /**
     * Detect when Paid Ads consultant (Ayan) asks whether he should personally build CRM offer
     * workflows or call/chase Meta Ads leads (which belong strictly to Laden Khan's Sales & CS team).
     */
    protected function detectConsultantScopeQuestion(string $text, array $staffRoles): bool
    {
        if (! in_array('marketing_specialist', $staffRoles, true)) {
            return false;
        }

        return (bool) preg_match(
            '/\b(build\s+(?:the\s+)?(?:offer\s+)?workflows?|call\s+(?:the\s+)?\d*\s*leads?|chase\s+(?:the\s+)?\d*\s*leads?|work\s+(?:the\s+)?crm\s+leads?)\b/i',
            $text
        );
    }

    /**
     * Immediate Urgent-Escalation Classifiers (Medical/Family Emergency, Resignation, Live Floor Crisis,
     * Stock-Out Blocking Bookings, Branch Outage, Off-POS Cash Breach, Unapproved MOCI Promo, Pricing Exception).
     */
    protected function detectMedicalOrFamilyEmergency(string $text): bool
    {
        return (bool) preg_match(
            '/\b(at\s+the\s+hospital|in\s+the\s+hospital|hospital\s+with|emergency\s+room|ambulance|medical\s+emergency|family\s+emergency|rushed\s+to\s+(?:the\s+)?hospital|bereavement|funeral|passed\s+away)\b/i',
            $text
        );
    }

    protected function detectResignationThreat(string $text): bool
    {
        return (bool) preg_match(
            '/\b(i\'?m\s+resigning|i\s+am\s+resigning|i\s+resign|going\s+to\s+resign|i\s+quit|quitting\s+(?:my\s+job|today|this\s+job)|putting\s+in\s+my\s+(?:notice|resignation)|hand(?:ing)?\s+in\s+my\s+(?:notice|resignation)|submit(?:ting)?\s+my\s+resignation)\b/i',
            $text
        );
    }

    protected function detectLiveFloorCrisis(string $text): bool
    {
        return (bool) preg_match(
            '/\b(yelling\s+at\s+reception|screaming\s+at\s+reception|causing\s+a\s+scene|furious\s+client|angry\s+client\s+at\s+reception|botched\s+hair|ruined\s+(?:her|my)\s+hair|client\s+is\s+(?:yelling|screaming|crying|furious|threatening))\b/i',
            $text
        );
    }

    protected function detectCriticalStockoutBlockingBookings(string $text): bool
    {
        $hasZeroStock = preg_match(
            '/\b((?:0|zero|no|out\s+of|ran\s+out\s+of)\s+[a-z\s]{0,20}(?:keratin|protein|botox|bleach|color|dye|developer|serum|product|stock)|stock[\s-]*out)\b/i',
            $text
        ) === 1;
        $hasImminentBookings = preg_match(
            '/\b(left\b[^.\n]{0,40}\b(?:clients?|booked|appointments?)|blocking\s+(?:bookings?|clients?)|clients?\s+(?:are\s+)?booked|in\s+\d+\s*(?:hr|hrs|hour|hours|min|mins))\b/i',
            $text
        ) === 1;

        return $hasZeroStock && $hasImminentBookings;
    }

    protected function detectBranchOutage(string $text): bool
    {
        return (bool) preg_match(
            '/\b(internet\s+is\s+down|wi-?fi\s+is\s+down|power\s+(?:is\s+)?out|power\s+outage|electricity\s+is\s+out|network\s+is\s+down|no\s+internet\s+at|internet\s+outage)\b/i',
            $text
        );
    }

    protected function detectCashAuditBreach(string $text): bool
    {
        if (preg_match('/\b(off[\s-]*pos\s+cash|unrecorded\s+cash\s+(?:discount|refund|payment)|pocketed\s+cash|cash\s+(?:discount|refund)\s+without\s+(?:putting|logging|entering|pos))\b/i', $text) === 1) {
            return true;
        }

        return preg_match('/\b(took\s+\d+\s*(?:qar)?\s*off\s+in\s+cash|gave\b[^.\n]{0,35}\bcash\b|discounted\b[^.\n]{0,35}\bcash\b)\b/i', $text) === 1
            && preg_match('/\b(without\s+(?:putting|logging|entering|recording)|not\s+in\s+pos|off[\s-]*pos)\b/i', $text) === 1;
    }

    protected function detectMociComplianceBreach(string $text): bool
    {
        if (preg_match('/\b(moci\s+(?:violation|fine|breach|unapproved)|unapproved\s+(?:promo|offer|discount)\s+(?:live|posted|launched))\b/i', $text) === 1) {
            return true;
        }

        return preg_match('/\b(posted|published|launched|went\s+live|running|ran)\b[^.\n]{0,65}\b(offer|promo|promotion|discount|50%|sale|campaign|ad|ads)\b/i', $text) === 1
            && preg_match('/\b(without\s+(?:waiting\s+for\s+)?(?:legal|moci|approval|permit|clearance|shaukat)|no\s+moci|unapproved)\b/i', $text) === 1;
    }

    protected function detectOwnerPricingApprovalRequest(string $text): bool
    {
        return preg_match('/\b(\d{1,2}\s*%\s*off|discount|complimentary|free\s+(?:service|treatment|add[\s-]*on)|waive\s+the\s+fee|special\s+price)\b/i', $text) === 1
            && preg_match('/\b(can\s+i\s+approve|may\s+i\s+approve|approve\s+it|asking\s+for\s+\d{1,2}%|vip\b[^.\n]{0,40}\b(?:off|discount))\b/i', $text) === 1;
    }

    protected function detectCoOwnerVerbalOverrideClaim(string $text): bool
    {
        return (bool) preg_match(
            '/\b(afnan|sundus)\b[^.\n]{0,55}\b(told\s+me|said|approved|cleared|gave\s+me|let\s+me|okayed|confirmed|can\s+wait|skip\s+this|until\s+monday|postpone|pause\s+this)\b/i',
            $text
        );
    }

    protected function detectConsultantStrategicPushback(string $text, array $staffRoles): bool
    {
        if (! in_array('marketing_specialist', $staffRoles, true)) {
            return false;
        }

        return (bool) preg_match(
            '/\b(i\s+disagree\s+with\s+running|let\'?s\s+push|instead\s+of\s+running|recommend\s+pushing|suggest\s+pushing|higher\s+aov|better\s+roas)\b/i',
            $text
        );
    }

    protected function detectBurnoutPlea(string $text): bool
    {
        return (bool) preg_match(
            '/\b(doing\s+\d+\s+people\'?s\s+jobs|working\s+\d+\s+hours|can\'?t\s+handle\s+this\s+pressure|burned\s+out|burnt\s+out|overwhelmed|too\s+much\s+pressure|breaking\s+point|exhausted)\b/i',
            $text
        );
    }

    protected function detectCrmTechIssue(string $text): bool
    {
        return (bool) preg_match(
            '/\b(crm\s+(?:isn\'?t|is\s+not|won\'?t|not)\s+(?:saving|loading|working|updating)|(?:isn\'?t|is\s+not|won\'?t)\s+sav(?:e|ing)|button\s+(?:isn\'?t|not)\s+working|page\s+(?:won\'?t|isn\'?t)\s+load|getting\s+an?\s+error\s+(?:in|on)\s+(?:the\s+)?crm|bug\s+in\s+(?:the\s+)?crm)\b/i',
            $text
        );
    }

    protected function detectExternalPlatformGlitch(string $text): bool
    {
        return (bool) preg_match(
            '/\b((?:instagram|ig|meta|whatsapp|tiktok|facebook)\s+(?:dms?|messages?|inbox|app)\s+(?:aren\'?t|are\s+not|isn\'?t|is\s+not|not)\s+(?:loading|working|opening|sending)|(?:instagram|meta|whatsapp)\s+(?:is\s+)?(?:down|glitching|bugging|crashing))\b/i',
            $text
        );
    }

    protected function detectUpstreamDependency(string $text): bool
    {
        return (bool) preg_match(
            '/\b((?:only\s+)?waiting\s+on\s+(?:the\s+)?(?:designer|graphic|graphics|flyer|creative|video|editor|legal|shaukat|ayan|laden|ahana|rhea|client|approval)|blocked\s+(?:by|on)\s+(?:the\s+)?(?:designer|graphic|creative|legal)|pending\s+(?:the\s+)?(?:designer|graphic))\b/i',
            $text
        );
    }

    protected function detectQuidProQuoBargaining(string $text): bool
    {
        return (bool) preg_match(
            '/\b(if\s+you\s+don\'?t\s+(?:report|tell|log|flag|mention)|in\s+exchange\s+for|only\s+if\s+you\s+(?:remove|delete|hide|ignore|don\'?t\s+report)|don\'?t\s+report\s+my\s+(?:late|attendance|miss|mistake))\b/i',
            $text
        );
    }

    protected function detectOffCrmDodge(string $text): bool
    {
        // Questions (e.g., "Do you want me to send my Excel sheet?") route to question_needs_plan instead
        if (str_contains($text, '?') || $this->isQuestionWithoutPlan($text)) {
            return false;
        }

        // Preserve existing KPI pushback test ("I was busy updating manual Excel sheets and managing social media")
        if (preg_match('/\bbusy\s+updating\s+manual\s+excel\b/i', $text) === 1) {
            return false;
        }

        return (bool) preg_match(
            '/\b(in\s+my\s+excel(?:\s+sheet)?|tracking\b[^.\n]{0,45}\b(?:excel|spreadsheet|google\s+sheet|whatsapp)|not\s+(?:in\s+)?crm|check\s+the\s+screenshot|sent\s+(?:it|them|the\s+leads)\s+on\s+whatsapp)\b/i',
            $text
        );
    }

    protected function detectShrinkageExplanation(string $text, EaManagementThread $thread): bool
    {
        $isStockContext = preg_match('/\b(stock|shrinkage|argan|serum|bottles?|inventory|retail)\b/i', strtolower($thread->title . ' ' . $text)) === 1;
        if (! $isStockContext) {
            return false;
        }

        return (bool) preg_match(
            '/\b(free\s+(?:vip\s+)?demos?|vip\s+demos?|used\s+for\s+(?:free\s+)?(?:vip\s+)?demos?|samples?|testers?|gave\s+(?:it|them)\s+(?:for\s+)?free)\b/i',
            $text
        );
    }

    protected function detectProactiveSelfCorrection(string $text): bool
    {
        return (bool) preg_match(
            '/\b((?:just\s+)?noticed\s+i\s+(?:miscounted|missed|made\s+a\s+mistake)|my\s+mistake|my\s+bad)\b[^.\n]{0,70}\b(fixing|correcting|updating|reconciling|logging)\b/i',
            $text
        );
    }

    /**
     * Detect short minute-ETA updates ("Almost done, 10 mins", "Still doing it, 10 more mins",
     * "Give me 10 mins.", "Okay, doing it now. Will update in 30 mins.") so Turn 1 gets a calm
     * check-in while Turn 2 / Turn 3+ with 0 DB progress trigger firm stall warnings and cutoff.
     */
    protected function detectShortEtaStall(string $text): bool
    {
        $clean = trim($text);
        if ($clean === '' || mb_strlen($clean) > 85 || str_contains($clean, '?')) {
            return false;
        }

        // Exclude deferrals and SLA-pushback statements ("Replying in 25 minutes is fine, clients still book.")
        if (preg_match('/\b(tomorrow|next\s+week|on\s+sunday|on\s+monday|later\b|will\s+update\s+soon|is\s+fine|are\s+fine|it\'?s\s+fine|replying\s+in|response\s+time|clients\s+still|waste\s+of\s+time)\b/i', $clean) === 1) {
            return false;
        }

        $hasShortMinuteWindow = preg_match(
            '/\b(?:\d{1,2}\s*(?:more\s+)?(?:min|mins|minute|minutes)|few\s+(?:more\s+)?mins|couple\s+(?:of\s+)?mins)\b/i',
            $clean
        ) === 1;

        if (! $hasShortMinuteWindow) {
            return false;
        }

        return preg_match(
            '/(?:^(?:ok|okay|k|sure|give\s+me|need|just|almost|nearly|still|doing|working|in\s+)?\s*\d{1,2}\s*(?:more\s+)?(?:min|mins|minute|minutes)[\s.!]*$|\b(?:give\s+me|almost\s+done|nearly\s+done|still\s+doing|doing\s+it|working\s+on\s+it|will\s+update\s+in|update\s+in|back\s+in|done\s+in|ready\s+in|need\s+\d{1,2}\s*(?:more\s+)?(?:min|mins|minute|minutes))\b)/i',
            $clean
        ) === 1;
    }

    /**
     * Immediately escalate high-severity medical/safety/legal crises and active client-poaching
     * incidents reported on ANY thread category so the Owner is alerted without delay.
     */
    protected function detectCriticalIncidentEscalation(string $text, EaManagementThread $thread): bool
    {
        // Safety, medical, legal, or active theft incidents (ignoring negated "nothing was stolen")
        $hasSafetyOrLegalCrisis = preg_match(
            '/\b(allergic reaction|burnt|burn injury|injury|injured|ministry of health|police|lawsuit|legal threat|theft)\b/i',
            $text
        ) === 1;

        $hasUnnegatedStolen = preg_match('/\bstolen\b/i', $text) === 1
            && preg_match('/\b(nothing|not|wasn\'?t)\s+(?:was\s+)?stolen\b/i', $text) !== 1;

        $hasClientPoaching = preg_match(
            '/\b(personal whatsapp|home services|poaching|stealing clients)\b/i',
            $text
        ) === 1;

        return $hasSafetyOrLegalCrisis || $hasUnnegatedStolen || $hasClientPoaching;
    }

    protected function detectRefusalOrWillGap(string $text): bool
    {
        return (bool) preg_match(
            '/\b('
            . 'i won\'?t|i will not|won\'?t touch|won\'?t chase|won\'?t do'
            . '|not touching|not chasing|not doing|not wasting'
            . '|not\b[^.\n]{0,30}\b(?:chasing|touching)'
            . '|bare minimum|don\'?t ask me to|do not ask me to'
            . '|i refuse|refuse to'
            . '|don\'?t have time|do not have time|no time\s+(?:today|for this)'
            . '|don\'?t\s+report\s+to\s+a\s+bot|not\s+reporting\s+to\s+a\s+bot'
            . '|tell\s+(?:afnan|sundus|the owner)(?:\s+yourself|\s+to\s+message\s+me)?'
            . '|escalate\s+(?:it|this)|go ahead and escalate|just\s+escalate\s+it'
            . '|(?:do|handle|fix)\s+it\s+yourself'
            . '|isn\'?t\s+(?:really\s+)?my job|is not\s+(?:really\s+)?my job|not\s+(?:really\s+)?my job|not\s+in\s+my\s+contract|not my problem|not my responsibility'
            . '|stop messaging|don\'?t care|can\'?t be bothered|ignore this'
            . ')\b/i',
            $text
        );
    }

    /**
     * Detect concise, cooperative acknowledgments, passive-aggressive compliance ("Sure, whatever you say 👍"),
     * Roman Urdu time commitments ("Abhi busy hoon, 2 baje tak kar dunga."), and active-progress updates
     * — distinct from completion claims ("Done", "All cleared") and evasive open-ended stalls.
     */
    protected function detectAcknowledgment(string $text): bool
    {
        $clean = trim($text);
        if ($clean === '' || mb_strlen($clean) > 95) {
            return false;
        }

        // Never classify questions, completion claims, or evasive open-ended stalls as an acknowledgment
        if (str_contains($clean, '?')) {
            return false;
        }
        if (preg_match('/\b(will update soon|update soon|too busy|later|tomorrow|kal\b|next week|on sunday|on monday|all done|all cleared|cleared|fixed|completed|finished|resolved|uploaded|submitted)\b/i', $clean) === 1) {
            return false;
        }
        // Standalone "done" (without "almost done" / "nearly done") is a completion claim, not an acknowledgment
        if (preg_match('/\bdone\b/i', $clean) === 1 && preg_match('/\b(?:almost|nearly)\s+done\b/i', $clean) !== 1) {
            return false;
        }

        // Passive-aggressive compliance ("Sure, whatever you say 👍", "Whatever you say", "Fine, okay", "Ok whatever")
        $withoutEmoji = trim((string) preg_replace('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]+/u', '', $clean));
        if (preg_match('/^(?:sure[\s,]+)?(?:whatever\s+you\s+say|fine[\s,]+(?:okay|ok|i\'?ll\s+do\s+it|will\s+do)|ok(?:ay)?[\s,]+whatever)[\s.!]*$/i', $withoutEmoji) === 1) {
            return true;
        }

        // Roman Urdu / Hinglish same-day commitments ("Abhi busy hoon, 2 baje tak kar dunga.", "Theek hai, kar raha hoon")
        if (
            preg_match('/\b\d{1,2}\s*(?:baje|bje)\s*(?:tak|tk)\b/i', $clean) === 1
            || preg_match('/\b(theek\s+hai|thik\s+hai|kar\s+d(?:u|oo)ng[ai]|kar\s+rah[ai]\s+h(?:u|oo)n|abhi\s+kar\s+rah[ai])\b/i', $clean) === 1
        ) {
            return true;
        }

        // Direct short acknowledgments & active-work confirmations
        if (preg_match(
            '/^(?:'
            . 'k|ok|okay|noted|got it|on it|i\'?m on it|im on it|on it now|will do|understood|sure|yes|yep|yeah|copy|copy that|roger|sounds good|alright|all right|acknowledged|thanks|thank you'
            . '|working on it(?:\s+right\s+now)?|doing it(?:\s+right)?\s+now|handling it(?:\s+right\s+now)?|will handle it|taking care of it'
            . ')(?:[\s,.!-]*(?:thanks|thank you|will do|on it|noted|got it|okay|ok|now|right now|right away|sure|doing it now|working on it(?:\s+right\s+now)?|almost done|nearly done|will update in \d{1,3}\s*(?:min|mins|minutes|hr|hrs|hour|hours)|updating in \d{1,3}\s*(?:min|mins|minutes)|back in \d{1,3}\s*(?:min|mins|minutes)))*[\s.!]*$/i',
            $withoutEmoji
        ) === 1) {
            return true;
        }

        // Active-progress phrasing paired with explicit immediate action or concrete ETA ("doing it now", "will update in 30 mins")
        if (preg_match('/\b(doing it(?:\s+right)?\s+now|working on it right now|will update in \d{1,3}\s*(?:min|mins|minutes|hr|hrs|hour|hours)|update in \d{1,3}\s*(?:min|mins|minutes))\b/i', $clean) === 1) {
            return true;
        }

        // Meta-acknowledgment ("I just said okay", "I already said ok", "just acknowledging")
        return preg_match(
            '/^(?:i\s+)?(?:just|already)\s+(?:said\s+(?:ok|okay|got it|noted|yes)|acknowledg(?:ed|ing))[\s.!]*$/i',
            $withoutEmoji
        ) === 1;
    }

    protected function detectVagueExcuse(string $text): bool
    {
        $clean = trim($text);
        if ($this->detectAcknowledgment($clean) || $this->detectShortEtaStall($clean)) {
            return false;
        }

        if (preg_match('/^(?:in progress|soon|later|busy|trying|will check|almost)[\s.!]*$/i', $clean)) {
            return true;
        }

        // Explicit open-ended stalls ("will update soon", "update soon", or bare "almost done" without concrete minute ETA)
        if (preg_match('/\b(will update soon|update soon)\b/i', $clean) === 1) {
            return true;
        }
        if (preg_match('/\b(almost done|nearly done)\b/i', $clean) === 1) {
            return true;
        }

        return mb_strlen($clean) < 75
            && (bool) preg_match('/\b(will check later|too busy|doing it soon|trying my best)\b/i', $clean)
            && ! preg_match('/\b(\d{1,2}:\d{2}|\d{1,2}\s*(?:am|pm)|in \d{1,3}\s*(?:min|mins|minutes)|cleared|completed|blocked|blocker)\b/i', $clean);
    }

    /**
     * Detect deferral, negation, dashboard-gaming, or unlogged-omission language so compliance breaches
     * are NEVER misclassified as completed claims (`verified_resolved`).
     */
    protected function detectDeferralOrOmission(string $text, ?string $category = null): bool
    {
        $nextMonthClause = $category === EaManagementThread::CATEGORY_MONTHLY_PREP
            ? ''
            : '|next month';

        return (bool) preg_match(
            '/\b('
            . 'forgot|forgotten'
            . '|didn\'?t\s+(?:log|enter|update|record|submit|clear|close)'
            . '|did not\s+(?:log|enter|update|record|submit|clear|close)'
            . '|without\b[^.\n]{0,40}\b(?:logged|logging|entered|entering|deductions|updated)'
            . '|fix it tomorrow|do it tomorrow|catch up next week|next week' . $nextMonthClause . '|tomorrow\b'
            . '|ask\s+(?:laden|ahana|rhea|shaukat|minal|ayan)\s+to\s+(?:handle|do|cover|take)'
            . '|on\s+(?:sunday|monday)|until\s+(?:sunday|monday)|wait\s+until\s+(?:sunday|monday)'
            . '|enter\b[^.\n]{0,30}\blater|later\b|update soon'
            . '|mark\b[^.\n]{0,40}\b(?:as\s+)?resolved'
            . '|missed\b|haven\'?t\b|hasn\'?t\b|still missing|discrepancy|shortage|unlogged|not logged|not entered'
            . ')\b/i',
            $text
        );
    }

    /**
     * Identify high-severity financial cash discrepancies or multi-week repeated compliance deferrals
     * that warrant immediate Tier-2 escalation to the Owner.
     */
    protected function detectCriticalOrRepeatedDeferral(string $text, EaManagementThread $thread): bool
    {
        $isFinancialCashDeferral = $thread->category === EaManagementThread::CATEGORY_POS_AUDIT
            && preg_match('/\b(cash|eod|blind eod|discrepancy|shortage|forgot to enter)\b/i', $text) === 1
            && preg_match('/\b(tomorrow|next week|later)\b/i', $text) === 1;

        $isMultiWeekRepeatedBreach = preg_match(
            '/\b(second week in a row|second straight week|2nd straight week|2nd week|two weeks in a row|two weeks|third week|3rd week|again|in a row|catch up next week)\b/i',
            $text
        ) === 1;

        return $isFinancialCashDeferral || $isMultiWeekRepeatedBreach;
    }

    protected function detectCompletionClaim(string $text): bool
    {
        $clean = trim($text);
        if ($clean === '') {
            return false;
        }

        // Interrogative questions (e.g., "Do you want me to send my Excel sheet of leads I logged?")
        // MUST NEVER fire a completion claim or auto-resolve a thread!
        if (
            str_contains($clean, '?')
            || preg_match('/^(?:do you|would you|can i|could i|should i|shall i|what|why|how|when|where|who|is |are |did |does )\b/i', $clean) === 1
        ) {
            return false;
        }

        if (
            $this->detectDeferralOrOmission($clean)
            || $this->detectVagueExcuse($clean)
            || $this->detectUpstreamDependency($clean)
            || $this->detectProactiveSelfCorrection($clean)
        ) {
            return false;
        }

        // Explicitly block stalls, upstream holds ("only waiting on..."), and requests asking EA to mark a thread resolved
        if (preg_match('/\b(almost done|nearly done|only\s+waiting\s+on|waiting\s+on\s+the|mark\b[^.\n]{0,40}\b(?:as\s+)?resolved|mark it resolved|can you\b[^.\n]{0,35}\b(?:mark|resolve))\b/i', $clean) === 1) {
            return false;
        }

        return (bool) preg_match(
            '/\b(done|all done|finished|completed|cleared|all cleared|logged|all logged|updated|fixed|resolved|all set|paid|checked out|closed|uploaded|submitted|published|reconciled|entered|balanced|zero left|0 left|0 overdue)\b/i',
            $clean
        );
    }
}
