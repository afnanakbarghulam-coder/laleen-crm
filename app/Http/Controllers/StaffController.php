<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Staff;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\Appointment;
use App\Models\AppointmentService;
use App\Models\EaManagementThread;
use App\Models\Expense;
use App\Models\StaffAttendance;
use App\Models\StaffComplaint;
use App\Models\StaffContract;
use App\Models\StaffDeduction;
use App\Models\StaffLeave;
use App\Services\Ea\EaRosterAndKpiTelemetryService;
use App\Support\StaffKpiScorecardService;
use App\Support\StaffPayrollCalculator;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class StaffController extends Controller
{
    public function index(Request $request)
    {
        $isAdminViewer = (bool) ($request->user() && $request->user()->isAdmin());
        $rawTab = strtolower(trim((string) $request->query('tab', 'directory')));

        if ($rawTab === 'payroll') {
            abort_unless($isAdminViewer, 403, 'Only administrators can access Payroll & Wage Settings.');
        }

        $directorySubView = match ($rawTab) {
            'workspace' => 'workspace',
            'org_chart' => 'org_chart',
            default => 'directory',
        };
        $payrollSubView = ($rawTab === 'payroll' && $isAdminViewer) ? 'payroll' : 'contracts';
        $shiftsOpsSubView = match ($rawTab) {
            'attendance' => 'attendance',
            'leaves' => $isAdminViewer ? 'leaves' : 'shifts',
            default => 'shifts',
        };
        $hrSubView = ($rawTab === 'deductions' || $request->query('hr_sub') === 'deductions') ? 'deductions' : 'complaints';

        if (in_array($rawTab, ['workspace', 'org_chart'], true)) {
            $activeTab = 'directory';
        } elseif (in_array($rawTab, ['contracts', 'payroll'], true)) {
            $activeTab = 'payroll';
        } elseif (in_array($rawTab, ['shifts_ops', 'shifts', 'attendance', 'leaves'], true)) {
            $activeTab = 'shifts_ops';
        } elseif (in_array($rawTab, ['notices', 'complaints', 'hr', 'deductions'], true)) {
            $activeTab = 'complaints';
        } else {
            $activeTab = 'directory';
        }

        // ---- Staff Directory & Shift Roster Relations ----
        $hasDirectoryFilter = $request->filled('branch') || $request->filled('status') || $request->filled('search');
        $query = Staff::with([
            'user',
            'services:id',
            'shiftPatterns.blocks',
            'timeOffs' => fn ($q) => $q->orderByDesc('start_date'),
        ]);

        if ($request->filled('branch')) {
            if ($request->branch === 'remote') {
                $query->where(function ($q) {
                    $q->where('is_remote', true)
                        ->orWhereNull('branch')
                        ->orWhere('branch', 'remote');
                });
            } else {
                $query->where('branch', $request->branch)
                    ->where(function ($q) {
                        $q->where('is_remote', false)->orWhereNull('is_remote');
                    });
            }
        }

        if ($request->filled('status')) {
            $query->where('availability_status', $request->status);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        $staff = $query->orderBy('name')->get();
        $services = Service::orderBy('name')->get();
        $categories = ServiceCategory::with('services')->orderBy('sort_order')->get();

        // Full roster, used by the pickers in Payroll/Shifts/Complaints tabs.
        $allStaff = $hasDirectoryFilter
            ? Staff::with([
                'user',
                'services:id',
                'shiftPatterns.blocks',
                'timeOffs' => fn ($q) => $q->orderByDesc('start_date'),
            ])->orderBy('name')->get()
            : $staff;

        // Plain-array projections for the tabs' JS (never pass a chained/argument
        // expression to Blade's @json() directly — see StaffPayrollCalculator's
        // sibling views for why; compute the array here instead).
        $allStaffOptions = $allStaff->map(fn ($s) => [
            'id' => $s->id,
            'name' => $s->name,
            'branch' => $s->branch_key,
            'is_remote' => $s->isRemote(),
            'location_label' => $s->location_label,
            'base_salary' => $isAdminViewer ? (float) ($s->base_salary ?? 0) : 0.0,
            'hourly_wage' => $isAdminViewer ? (float) ($s->hourly_wage ?? 0) : 0.0,
        ])->values();

        // For the Complaints & Feedback "Services Received" searchable multi-select (Services + Combos + Freebies).
        $serviceOptions = $services->map(fn ($s) => [
            'id' => $s->id,
            'name' => $s->name,
        ])->values();

        $complaintComboOptions = \App\Models\Combo::query()
            ->where(function ($q) {
                $q->where('status', 'active')->orWhereNull('status');
            })
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn ($c) => [
                'id' => (int) $c->id,
                'name' => (string) $c->name,
            ])->values();

        $complaintFreebieOptions = \App\Models\ServiceFreebiePackage::query()
            ->active()
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn ($p) => [
                'id' => (int) $p->id,
                'name' => (string) $p->name,
            ])->values();

        $complaintCatalogOptions = [
            'services' => $serviceOptions,
            'combos' => $complaintComboOptions,
            'freebie_packages' => $complaintFreebieOptions,
        ];

        // For the Staff Workspace tab's staff picker - each member's current
        // Services/Location/Settings, so the JS can populate the form
        // in-place without a round trip when the admin switches who they're
        // editing.
        $staffWorkspaceOptions = $allStaff->map(fn ($s) => [
            'id' => $s->id,
            'name' => $s->name,
            'branch' => $s->branch_key,
            'is_remote' => $s->isRemote(),
            'location_label' => $s->location_label,
            'bookable' => (bool) $s->bookable,
            'service_ids' => $s->services->pluck('id'),
        ])->values();
        $selectedWorkspaceStaffId = $request->filled('staff') && $allStaff->contains('id', (int) $request->staff)
            ? (int) $request->staff
            : optional($allStaff->first())->id;

        // ---- Payroll & Wage Settings ----
        $payrollBranch = $request->filled('payroll_branch') && in_array($request->payroll_branch, ['old_airport', 'wakrah'], true)
            ? $request->payroll_branch
            : null;
        $payrollFrom = $request->date('payroll_from') ?? now()->startOfMonth();
        $payrollTo = $request->date('payroll_to') ?? now()->endOfMonth();

        if ($isAdminViewer) {
            $payrollCalculator = new StaffPayrollCalculator($payrollFrom, $payrollTo);
            $payrollStaffQuery = Staff::active()->orderBy('name');
            if ($payrollBranch) {
                $payrollStaffQuery->where(fn ($q) => $q->where('branch', $payrollBranch)->orWhere('branch', 'both'));
            }
            $payrollRows = $payrollCalculator->payrollFor($payrollStaffQuery->get());
        } else {
            $payrollRows = collect();
        }

        // ---- Scheduled Shifts Sub-Tab (In-Memory Roster from Eager-Loaded $allStaff) ----
        $shiftWeekParam = $request->input('shift_week');
        try {
            $shiftWeekStart = $shiftWeekParam
                ? Carbon::parse($shiftWeekParam)->startOfWeek(Carbon::SUNDAY)
                : Carbon::now()->startOfWeek(Carbon::SUNDAY);
        } catch (\Throwable) {
            $shiftWeekStart = Carbon::now()->startOfWeek(Carbon::SUNDAY);
        }
        $shiftWeekEnd = $shiftWeekStart->copy()->addDays(6);
        $shiftDays = collect(range(0, 6))->map(fn ($i) => $shiftWeekStart->copy()->addDays($i));
        $shiftBranch = $request->filled('shift_branch') && in_array($request->shift_branch, ['old_airport', 'wakrah', 'both'], true)
            ? $request->shift_branch
            : '';

        // Strictly scope Scheduled Shifts to physical branch salon staff (Old Airport & Al Wakrah — exclude all remote team)
        $branchSalonStaff = $allStaff->filter(fn (Staff $s) => $s->isBranchSalonStaff())->values();

        $shiftStaffMembers = $shiftBranch !== ''
            ? $branchSalonStaff->filter(fn (Staff $s) => in_array($s->branch, [$shiftBranch, 'both'], true))->values()
            : $branchSalonStaff;

        $shiftRoster = [];
        $rawShiftDayTotals = array_fill_keys($shiftDays->map->format('Y-m-d')->all(), 0);
        $shiftConfigs = [];

        foreach ($branchSalonStaff as $member) {
            $activePatternNow = $member->activePatternFor(Carbon::now());
            $shiftConfigs[$member->id] = [
                'name' => $member->name,
                'pattern' => $activePatternNow ? [
                    'repeat_frequency' => $activePatternNow->repeat_frequency,
                    'start_date' => optional($activePatternNow->start_date)->format('Y-m-d'),
                    'end_date' => optional($activePatternNow->end_date)->format('Y-m-d'),
                    'blocks' => $activePatternNow->blocks->map(fn ($b) => [
                        'day_of_week' => $b->day_of_week,
                        'start_time' => substr($b->start_time, 0, 5),
                        'end_time' => substr($b->end_time, 0, 5),
                    ])->values()->all(),
                ] : null,
                'time_offs' => $member->timeOffs->map(fn ($t) => [
                    'id' => $t->id,
                    'start_date' => $t->start_date->format('Y-m-d'),
                    'end_date' => $t->end_date->format('Y-m-d'),
                    'reason' => $t->reason,
                    'notes' => $t->notes,
                ])->values()->all(),
            ];
        }

        foreach ($shiftStaffMembers as $member) {
            $weeklyMinutes = 0;
            $cells = [];

            foreach ($shiftDays as $date) {
                $dateKey = $date->format('Y-m-d');
                $timeOff = $member->timeOffs->first(fn ($t) => $t->coversDate($date));

                if ($timeOff) {
                    $cells[$dateKey] = ['type' => 'timeoff', 'reason' => $timeOff->reason, 'blocks' => []];
                    continue;
                }

                $pattern = $member->activePatternFor($date);
                $blocks = $pattern
                    ? $pattern->blocks->where('day_of_week', $date->dayOfWeek)->sortBy('start_time')
                    : collect();

                if ($blocks->isEmpty()) {
                    $cells[$dateKey] = ['type' => 'off', 'blocks' => []];
                    continue;
                }

                $formatted = $blocks->map(function ($block) use (&$weeklyMinutes, &$rawShiftDayTotals, $dateKey) {
                    $minutes = $block->durationMinutes();
                    $weeklyMinutes += $minutes;
                    $rawShiftDayTotals[$dateKey] += $minutes;

                    return [
                        'label' => $this->formatShiftTimeRange($block->start_time, $block->end_time),
                    ];
                });

                $cells[$dateKey] = ['type' => 'working', 'blocks' => $formatted->values()->all()];
            }

            $shiftRoster[] = [
                'staff' => $member,
                'weekly_hours' => round($weeklyMinutes / 60, 1),
                'cells' => $cells,
            ];
        }

        $shiftDayTotals = collect($rawShiftDayTotals)->map(fn ($m) => round($m / 60, 1))->all();

        // ---- HR & Disciplinary (Complaints & Deductions) ----
        // Reuse the full complaints list already fetched for the deduction quick-add dropdown
        // so computing overall total & dynamic branch options adds zero extra SQL queries.
        $openComplaints = StaffComplaint::with('staffMembers')->orderByDesc('complaint_date')->get();
        $totalComplaintsCount = $openComplaints->count();

        $complaintBranchOptions = StaffComplaint::BRANCHES;
        foreach ($openComplaints->pluck('branch')->filter()->unique() as $storedBranch) {
            $trimmedBranch = trim((string) $storedBranch);
            if ($trimmedBranch === '') {
                continue;
            }
            $normStored = strtolower(str_replace([' ', '-'], '_', $trimmedBranch));
            if (in_array($normStored, ['old_airport', 'wakrah', 'al_wakrah'], true)) {
                continue;
            }
            if (!array_key_exists($trimmedBranch, $complaintBranchOptions)) {
                $complaintBranchOptions[$trimmedBranch] = $trimmedBranch;
            }
        }

        $complaintsStaffFilter = $request->filled('complaints_staff') ? (int) $request->complaints_staff : null;
        $rawComplaintsBranchInput = trim((string) $request->input('complaints_branch', ''));
        $normComplaintsBranch = strtolower(str_replace([' ', '-'], '_', $rawComplaintsBranchInput));
        $complaintsBranchFilter = match ($normComplaintsBranch) {
            'old_airport' => 'old_airport',
            'wakrah', 'al_wakrah' => 'wakrah',
            '' => null,
            default => array_key_exists($rawComplaintsBranchInput, $complaintBranchOptions) ? $rawComplaintsBranchInput : null,
        };
        $complaintsSearch = $request->filled('complaints_search') ? trim((string) $request->input('complaints_search')) : null;
        $complaintsDate = $request->filled('complaints_date') ? $request->input('complaints_date') : null;
        $complaintsFrom = $request->filled('complaints_from') ? $request->input('complaints_from') : null;
        $complaintsTo = $request->filled('complaints_to') ? $request->input('complaints_to') : null;

        $deductionsDate = $request->filled('deductions_date') ? $request->input('deductions_date') : null;
        $deductionsFrom = $request->filled('deductions_from') ? $request->input('deductions_from') : null;
        $deductionsTo = $request->filled('deductions_to') ? $request->input('deductions_to') : null;

        $hrFilterParams = array_filter([
            'complaints_staff' => $complaintsStaffFilter,
            'complaints_branch' => $complaintsBranchFilter,
            'complaints_search' => $complaintsSearch,
            'complaints_date' => $complaintsDate,
            'complaints_from' => $complaintsFrom,
            'complaints_to' => $complaintsTo,
            'deductions_date' => $deductionsDate,
            'deductions_from' => $deductionsFrom,
            'deductions_to' => $deductionsTo,
        ]);

        $complaints = StaffComplaint::with(['staffMembers', 'customer', 'service', 'deductions.staff', 'notices.staff'])
            ->when($complaintsStaffFilter, fn ($q) => $q->whereHas('staffMembers', fn ($s) => $s->where('staff.id', $complaintsStaffFilter)))
            ->when($complaintsBranchFilter, function ($q) use ($complaintsBranchFilter) {
                if ($complaintsBranchFilter === 'old_airport') {
                    $q->whereRaw("LOWER(TRIM(branch)) IN ('old_airport', 'old airport', 'old-airport')");
                } elseif ($complaintsBranchFilter === 'wakrah') {
                    $q->whereRaw("LOWER(TRIM(branch)) IN ('wakrah', 'al_wakrah', 'al wakrah', 'al-wakrah')");
                } else {
                    $q->whereRaw('LOWER(TRIM(branch)) = ?', [strtolower($complaintsBranchFilter)]);
                }
            })
            ->when($complaintsSearch, function ($q) use ($complaintsSearch) {
                $q->where(function ($sub) use ($complaintsSearch) {
                    $sub->where('reference_number', 'like', "%{$complaintsSearch}%")
                        ->orWhere('customer_name', 'like', "%{$complaintsSearch}%")
                        ->orWhere('customer_phone', 'like', "%{$complaintsSearch}%")
                        ->orWhere('category', 'like', "%{$complaintsSearch}%");
                });
            })
            ->when($complaintsDate, fn ($q) => $q->whereDate('complaint_date', $complaintsDate))
            ->when($complaintsFrom, fn ($q) => $q->whereDate('complaint_date', '>=', $complaintsFrom))
            ->when($complaintsTo, fn ($q) => $q->whereDate('complaint_date', '<=', $complaintsTo))
            ->orderByDesc('complaint_date')->orderByDesc('id')
            ->paginate(15, ['*'], 'complaints_page')
            ->appends(array_merge($hrFilterParams, ['tab' => 'complaints']));

        $filteredComplaintsCount = $complaints->total();

        $deductions = StaffDeduction::with(['staff', 'complaint'])
            ->when($complaintsStaffFilter, fn ($q) => $q->where('staff_id', $complaintsStaffFilter))
            ->when($deductionsDate, fn ($q) => $q->whereDate('deduction_date', $deductionsDate))
            ->when($deductionsFrom, fn ($q) => $q->whereDate('deduction_date', '>=', $deductionsFrom))
            ->when($deductionsTo, fn ($q) => $q->whereDate('deduction_date', '<=', $deductionsTo))
            ->orderByDesc('deduction_date')->orderByDesc('id')
            ->paginate(15, ['*'], 'deductions_page')
            ->appends(array_merge($hrFilterParams, ['tab' => 'deductions']));

        // For the deduction quick-add's "link to penalty" dropdown.
        $openComplaintOptions = $openComplaints->map(fn ($c) => [
            'id' => $c->id,
            'reference_number' => $c->reference_number,
            'staff_name' => $c->staffMembers->pluck('name')->implode(', ') ?: '—',
            'category' => $c->category,
            'complaint_date_label' => $c->complaint_date->format('d M Y'),
        ])->values();

        // ---- Ops & Action Tracker retired (all action items live strictly in EA Management Inbox) ----
        $pendingOwnerActionCount = 0;
        $pendingOwnerCount = 0;
        $openOpsTasksCount = 0;

        $isAdminViewer = (bool) ($request->user() && $request->user()->isAdmin());
        $orgChartData = $this->buildOrgChartData($request->user(), $isAdminViewer);
        $staffContracts = collect();
        $contractSalonMembers = collect();
        $contractAccessMembers = collect();

        if ($isAdminViewer) {
            try {
                $todayDate = now('Asia/Qatar')->startOfDay();
                $activeSalonStaff = $allStaff->filter(function (Staff $s) use ($todayDate) {
                    return !$s->end_date || $s->end_date->gte($todayDate);
                })->values();

                $contractSalonMembers = $activeSalonStaff->map(function (Staff $s) {
                    $isRemote = $s->isRemote();
                    $branchKey = $isRemote
                        ? 'remote'
                        : (array_key_exists((string) $s->branch, StaffContract::BRANCHES)
                            ? (string) $s->branch
                            : 'old_airport');
                    $isAgentUser = $s->user && strtolower(trim((string) $s->user->role)) === 'agent';

                    return [
                        'key' => 'staff:' . $s->id,
                        'type' => 'staff',
                        'id' => $s->id,
                        'name' => $s->name,
                        'tag' => $isRemote ? 'Remote' : (StaffContract::BRANCHES[$branchKey] ?? 'Salon Staff'),
                        'template_key' => ($isRemote || $isAgentUser) ? 'remote_chat_creative' : 'salon_beautician',
                        'role_title' => $isAgentUser ? 'Chat Agent' : ($isRemote ? 'Remote Team Member' : 'Salon Beautician'),
                        'branch' => $branchKey,
                        'currency' => ($isRemote || $isAgentUser) ? 'PKR' : 'QAR',
                        'base_salary' => 0.0,
                        'has_custom_pin' => $s->hasCustomContractPin(),
                    ];
                })->values();

                $linkedUserIds = $allStaff->pluck('user_id')
                    ->filter()
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->all();

                $linkedStaffEmails = $allStaff->pluck('email')
                    ->filter()
                    ->map(fn ($email) => strtolower(trim((string) $email)))
                    ->unique()
                    ->all();

                $accessUsers = User::where('is_active', true)
                    ->orderByRaw("CASE role WHEN 'manager' THEN 1 WHEN 'agent' THEN 2 WHEN 'staff' THEN 3 WHEN 'user' THEN 4 WHEN 'admin' THEN 5 ELSE 6 END ASC")
                    ->orderBy('name')
                    ->get();

                $contractAccessMembers = $accessUsers
                    ->reject(function (User $u) use ($linkedUserIds, $linkedStaffEmails) {
                        if (in_array((int) $u->id, $linkedUserIds, true)) {
                            return true;
                        }
                        $cleanEmail = strtolower(trim((string) $u->email));
                        return $cleanEmail !== '' && in_array($cleanEmail, $linkedStaffEmails, true);
                    })
                    ->map(function (User $u) {
                        $profile = StaffContract::resolveUserContractProfile($u);

                        return [
                            'key' => 'user:' . $u->id,
                            'type' => 'user',
                            'id' => $u->id,
                            'name' => $u->name,
                            'tag' => $profile['tag'],
                            'template_key' => $profile['template_key'],
                            'role_title' => $profile['role_title'],
                            'branch' => $profile['branch'],
                            'currency' => $profile['currency'],
                            'base_salary' => 0.0,
                            'has_custom_pin' => $u->hasCustomContractPin(),
                        ];
                    })
                    ->values();

                $allStaffById = $allStaff->keyBy('id');
                $staffContracts = StaffContract::with(['staff', 'user'])
                    ->orderByDesc('id')
                    ->get()
                    ->each(function (StaffContract $c) use ($allStaffById) {
                        if ($c->staff_id && $allStaffById->has($c->staff_id)) {
                            $c->setRelation('staff', $allStaffById->get($c->staff_id));
                        }
                    });
            } catch (\Throwable) {
                $staffContracts = collect();
            }
        } elseif ($actor = $request->user()) {
            try {
                $actorStaffIds = Staff::where('user_id', $actor->id)->pluck('id')->all();
                $allStaffById = $allStaff->keyBy('id');
                $staffContracts = StaffContract::with(['staff', 'user'])
                    ->where(function ($q) use ($actor, $actorStaffIds) {
                        $q->where('user_id', $actor->id);
                        if (!empty($actorStaffIds)) {
                            $q->orWhereIn('staff_id', $actorStaffIds);
                        }
                    })
                    ->orderByDesc('id')
                    ->get()
                    ->each(function (StaffContract $c) use ($allStaffById) {
                        if ($c->staff_id && $allStaffById->has($c->staff_id)) {
                            $c->setRelation('staff', $allStaffById->get($c->staff_id));
                        }
                    });
            } catch (\Throwable) {
                $staffContracts = collect();
            }
        }
        $contractTemplates = $isAdminViewer
            ? StaffContract::allTemplates()
            : StaffContract::TEMPLATES;

        $todayQatar = now('Asia/Qatar')->toDateString();
        $activeStaffForDeductions = $allStaff->filter(function (Staff $s) use ($todayQatar) {
            if (! $s->bookable) {
                return false;
            }
            $startOk = ! $s->start_date || Carbon::parse($s->start_date)->toDateString() <= $todayQatar;
            $endOk = ! $s->end_date || Carbon::parse($s->end_date)->toDateString() >= $todayQatar;

            return $startOk && $endOk;
        })->values();
        $canManageManualDeductions = StaffDeductionController::canManage($request->user());

        // ---- Attendance Log & Leave Requests Queue (scoped cleanly to keep /staffs?tab=payroll query budget low) ----
        $nowQatar = Carbon::now('Asia/Qatar');
        $attDateParam = (string) $request->input('att_date', $todayQatar);
        try {
            $attendanceDate = Carbon::parse($attDateParam, 'Asia/Qatar')->toDateString();
        } catch (\Throwable) {
            $attendanceDate = $todayQatar;
        }
        $isAttendanceToday = $attendanceDate === $todayQatar;

        // Branch auto-scoping for Salon Managers (Ahana -> Old Airport, Rhea -> Al Wakrah)
        $attendanceScopedBranch = $request->user()?->managedSalonBranch();
        if ($attendanceScopedBranch !== null) {
            $attendanceBranch = $attendanceScopedBranch;
        } else {
            $rawAttBranch = strtolower(trim((string) $request->input('att_branch', '')));
            $attendanceBranch = in_array($rawAttBranch, ['old_airport', 'wakrah', 'remote'], true) ? $rawAttBranch : '';
        }

        $attendanceStaffMembers = $attendanceBranch !== ''
            ? $allStaff->filter(function (Staff $s) use ($attendanceBranch) {
                if ($attendanceBranch === 'remote') {
                    return $s->isRemote();
                }

                return !$s->isRemote() && in_array($s->branch, [$attendanceBranch, 'both'], true);
            })->values()
            : $allStaff;

        $attendanceMap = collect();
        $attendanceShiftsByStaffId = [];
        $pendingLeavesCount = 0;
        $staffLeaves = collect();
        $leaveConflictsById = [];
        $leaveDeductionSuggestionsById = [];
        $leaveEligibleStaff = $allStaff->filter(fn (Staff $s) => $s->isLeaveEligible())->values();

        if ($activeTab === 'shifts_ops' || $rawTab === 'directory') {
            if (Schema::hasTable('staff_leaves') && $isAdminViewer) {
                if ($activeTab === 'shifts_ops') {
                    $staffLeaves = StaffLeave::with(['staff.user', 'reviewer:id,name', 'deduction'])
                        ->orderByRaw("CASE status WHEN 'pending' THEN 1 WHEN 'approved' THEN 2 WHEN 'rejected' THEN 3 ELSE 4 END ASC")
                        ->orderByDesc('start_date')
                        ->get();
                    $pendingLeavesCount = $staffLeaves->where('status', StaffLeave::STATUS_PENDING)->count();

                    // Single O(1) batch lookup of active QAR contracts for pro-rata sick-leave deduction prefill
                    $activeContractSalaryMap = [];
                    $leaveStaffIds = $staffLeaves->pluck('staff_id')->filter()->unique()->values()->all();
                    if (!empty($leaveStaffIds) && Schema::hasTable('staff_contracts')) {
                        StaffContract::query()
                            ->whereIn('staff_id', $leaveStaffIds)
                            ->where('status', StaffContract::STATUS_ACTIVE)
                            ->whereRaw("UPPER(COALESCE(currency, 'QAR')) = 'QAR'")
                            ->orderByDesc('id')
                            ->get(['staff_id', 'base_salary'])
                            ->each(function (StaffContract $c) use (&$activeContractSalaryMap) {
                                if ($c->staff_id && !isset($activeContractSalaryMap[$c->staff_id]) && (float) $c->base_salary > 0) {
                                    $activeContractSalaryMap[$c->staff_id] = (float) $c->base_salary;
                                }
                            });
                    }

                    foreach ($staffLeaves as $lv) {
                        if ($lv->status === StaffLeave::STATUS_PENDING) {
                            $leaveConflictsById[$lv->id] = StaffLeaveController::findBookingConflicts(
                                (int) $lv->staff_id,
                                $lv->start_date->toDateString(),
                                $lv->end_date->toDateString()
                            );
                        }
                        if ($lv->isSick() && $lv->staff) {
                            $monthlyQar = StaffLeaveController::resolveMonthlySalaryQar($lv->staff, $activeContractSalaryMap);
                            $leaveDeductionSuggestionsById[$lv->id] = [
                                'monthly_salary' => $monthlyQar,
                                'suggested_amount' => StaffLeaveController::suggestedDeductionAmount($monthlyQar, (int) $lv->total_days),
                                'default_reason' => $lv->defaultDeductionReason(),
                            ];
                        }
                    }
                } else {
                    $pendingLeavesCount = StaffLeave::pending()->count();
                }
            }

            if ($activeTab === 'shifts_ops' && Schema::hasTable('staff_attendances')) {
                $attendanceMap = StaffAttendance::whereDate('attendance_date', $attendanceDate)
                    ->get()
                    ->keyBy('staff_id');

                $approvedLeavesForDate = Schema::hasTable('staff_leaves')
                    ? StaffLeave::query()
                        ->approved()
                        ->coveringDate($attendanceDate)
                        ->get()
                        ->groupBy('staff_id')
                    : collect();

                foreach ($attendanceStaffMembers as $attMember) {
                    $memberLeaves = $approvedLeavesForDate->get($attMember->id, collect());
                    $attendanceShiftsByStaffId[$attMember->id] = $attMember->resolveShiftForDate($attendanceDate, $memberLeaves);
                }
            }
        }

        $qatarServerEpochMs = $nowQatar->getTimestampMs();
        $qatarClockInitialLabel = $nowQatar->format('g:i A · D, d M Y');

        return view('staff.index', compact(
            'staff', 'services', 'categories', 'activeTab',
            'directorySubView', 'payrollSubView', 'shiftsOpsSubView', 'hrSubView',
            'orgChartData',
            'allStaff', 'allStaffOptions', 'serviceOptions', 'complaintCatalogOptions',
            'activeStaffForDeductions', 'canManageManualDeductions',
            'staffWorkspaceOptions', 'selectedWorkspaceStaffId',
            'payrollBranch', 'payrollFrom', 'payrollTo', 'payrollRows',
            'shiftWeekStart', 'shiftWeekEnd', 'shiftDays', 'shiftRoster', 'shiftDayTotals', 'shiftConfigs', 'shiftBranch', 'branchSalonStaff',
            'attendanceDate', 'attendanceBranch', 'attendanceScopedBranch', 'isAttendanceToday',
            'attendanceStaffMembers', 'attendanceMap', 'attendanceShiftsByStaffId',
            'qatarServerEpochMs', 'qatarClockInitialLabel',
            'pendingLeavesCount', 'staffLeaves', 'leaveConflictsById', 'leaveDeductionSuggestionsById', 'leaveEligibleStaff',
            'staffContracts', 'contractTemplates', 'contractSalonMembers', 'contractAccessMembers', 'isAdminViewer',
            'complaints', 'deductions', 'complaintsStaffFilter', 'complaintsBranchFilter',
            'complaintBranchOptions', 'totalComplaintsCount', 'filteredComplaintsCount', 'complaintsSearch',
            'complaintsDate', 'complaintsFrom', 'complaintsTo',
            'deductionsDate', 'deductionsFrom', 'deductionsTo',
            'openComplaints', 'openComplaintOptions',
            'pendingOwnerActionCount', 'pendingOwnerCount', 'openOpsTasksCount'
        ));
    }

    /**
     * Build the live, database-backed Organization Chart hierarchy (excluding inactive & retired accounts),
     * linking every clickable staff card straight to their Staff Profile (`Performance` & `EA Inbox`).
     *
     * @return array<string, mixed>
     */
    protected function buildOrgChartData(?User $viewer, bool $isAdminViewer): array
    {
        $nowQatar = Carbon::now('Asia/Qatar');
        $rosterService = app(EaRosterAndKpiTelemetryService::class);
        $roster = $rosterService->activeRoster($nowQatar);
        $ownershipMap = $rosterService->nonKpiOperationalOwnershipMap($nowQatar);

        $crmUsers = collect($roster['crm_users'] ?? []);
        $floorStaff = collect($roster['salon_floor_staff'] ?? [])
            ->reject(fn (array $s) => EaRosterAndKpiTelemetryService::isLegacyRetiredName((string) ($s['name'] ?? '')))
            ->values();

        // Map linked staff_id per user_id so profile URLs prefer Staff-backed preview when present
        $staffIdByUserId = Schema::hasTable('staff')
            ? Staff::query()->whereNotNull('user_id')->pluck('id', 'user_id')->all()
            : [];

        // Live unread EA Inbox counts per user_id
        $eaUnreadByUserId = [];
        $totalEaUnread = 0;
        if (Schema::hasTable('ea_management_threads')) {
            $eaUnreadByUserId = EaManagementThread::query()
                ->production()
                ->needsStaffAttention()
                ->selectRaw('staff_user_id, COUNT(*) as cnt')
                ->groupBy('staff_user_id')
                ->pluck('cnt', 'staff_user_id')
                ->map(fn ($v) => (int) $v)
                ->all();
            $totalEaUnread = array_sum($eaUnreadByUserId);
        }

        // Pull live Executive KPI view-models once from the Single Source of Truth (defensive)
        $kpiModelsByKey = [];
        $kpiKeyByUserId = [];
        $kpiKeyByStaffId = [];
        $selectedMonth = $nowQatar->format('Y-m');
        $viewerCanViewKpis = $isAdminViewer
            || ($viewer && method_exists($viewer, 'canAccessModule') && $viewer->canAccessModule('kpis'));

        try {
            $scorecardSvc = app(StaffKpiScorecardService::class);
            $monthStart = $nowQatar->copy()->startOfMonth();
            $monthEnd = $nowQatar->copy()->endOfMonth();
            $rawScorecard = $scorecardSvc->buildExecutiveScorecard(
                selectedMonth: $selectedMonth,
                monthStart: $monthStart,
                monthEnd: $monthEnd,
                isCurrentMonth: true
            );
            $kpiModelsByKey = $scorecardSvc->buildAllExecutiveViewModels($rawScorecard, $viewer);

            foreach (($rawScorecard['social_media_list'] ?? []) as $smRow) {
                $uid = ! empty($smRow['user_id']) ? (int) $smRow['user_id'] : null;
                $ok = (string) ($smRow['owner_key'] ?? '');
                if ($uid && $ok !== '') {
                    $kpiKeyByUserId[$uid] = $ok;
                }
            }
            foreach (($rawScorecard['legal_team_list'] ?? []) as $ltRow) {
                $uid = ! empty($ltRow['user_id']) ? (int) $ltRow['user_id'] : null;
                $ok = (string) ($ltRow['owner_key'] ?? '');
                if ($uid && $ok !== '') {
                    $kpiKeyByUserId[$uid] = $ok;
                }
            }
            foreach (($rawScorecard['salon_staff_list'] ?? []) as $stRow) {
                $sid = ! empty($stRow['staff_id']) ? (int) $stRow['staff_id'] : null;
                $ok = (string) ($stRow['owner_key'] ?? '');
                if ($sid && $ok !== '') {
                    $kpiKeyByStaffId[$sid] = $ok;
                }
            }
        } catch (\Throwable $e) {
            // Never fail directory render if an optional KPI table is unavailable
            $kpiModelsByKey = [];
        }

        $initialsFor = static function (string $name): string {
            return collect(preg_split('/\s+/', trim($name)))
                ->filter()
                ->take(2)
                ->map(fn ($p) => mb_strtoupper(mb_substr($p, 0, 1)))
                ->implode('') ?: 'L';
        };

        $profileUrlFor = static function (?int $userId, ?int $staffId) use ($viewer, $isAdminViewer, $staffIdByUserId): ?string {
            $resolvedStaffId = $staffId ?? ($userId !== null ? ($staffIdByUserId[$userId] ?? null) : null);

            if ($isAdminViewer) {
                if ($resolvedStaffId !== null) {
                    return route('portal.admin-preview', ['staff' => $resolvedStaffId]);
                }
                if ($userId !== null) {
                    return route('portal.admin-preview-user', ['user' => $userId]);
                }

                return null;
            }

            if ($viewer && $userId !== null && (int) $viewer->id === $userId) {
                return route('portal.profile');
            }

            return null;
        };

        $tabUrlFor = static function (?string $baseUrl, string $tab): ?string {
            if (! $baseUrl) {
                return null;
            }

            $sep = str_contains($baseUrl, '?') ? '&' : '?';

            return $baseUrl . $sep . 'tab=' . urlencode($tab);
        };

        $resolveKpiPayload = static function (
            ?string $explicitOwnerKey,
            ?int $userId,
            ?int $staffId,
            string $name,
            ?string $profileUrl
        ) use ($kpiModelsByKey, $kpiKeyByUserId, $kpiKeyByStaffId, $viewerCanViewKpis, $selectedMonth, $tabUrlFor): array {
            $ownerKey = $explicitOwnerKey;

            if (! $ownerKey && $userId !== null && isset($kpiKeyByUserId[$userId])) {
                $ownerKey = $kpiKeyByUserId[$userId];
            }
            if (! $ownerKey && $staffId !== null && isset($kpiKeyByStaffId[$staffId])) {
                $ownerKey = $kpiKeyByStaffId[$staffId];
            }
            if (! $ownerKey) {
                $lower = strtolower(trim($name));
                foreach (['ahana', 'rhea', 'laden', 'ayan', 'areeba', 'zoya'] as $fixedKey) {
                    if (preg_match('/\b' . preg_quote($fixedKey, '/') . '\b/i', $lower) === 1 && isset($kpiModelsByKey[$fixedKey])) {
                        $ownerKey = $fixedKey;
                        break;
                    }
                }
            }

            $vm = ($ownerKey && isset($kpiModelsByKey[$ownerKey])) ? $kpiModelsByKey[$ownerKey] : null;
            if (! $vm) {
                return [
                    'kpi_owner_key' => null,
                    'kpi_score' => null,
                    'kpi_label' => null,
                    'kpi_badge' => null,
                    'kpi_tone' => 'neutral',
                    'kpi_pillars' => [],
                    'kpi_url' => null,
                ];
            }

            $rawPct = $vm['overall_pct'] ?? null;
            $score = is_numeric($rawPct) ? round((float) $rawPct, 1) : null;
            $tone = $score === null
                ? 'neutral'
                : ($score >= 85.0 ? 'good' : ($score >= 65.0 ? 'warn' : 'risk'));

            $pillars = [];
            foreach (array_slice((array) ($vm['cards'] ?? []), 0, 4) as $card) {
                $label = trim((string) ($card['label'] ?? ''));
                $main = trim((string) ($card['hero_main'] ?? ''));
                $unit = trim((string) ($card['hero_unit'] ?? ''));
                if ($label !== '') {
                    $pillars[] = [
                        'label' => $label,
                        'value' => trim($main . ($unit !== '' ? ' ' . $unit : '')),
                    ];
                }
            }

            $kpiUrl = null;
            if ($viewerCanViewKpis && $ownerKey) {
                $kpiUrl = route('kpi.hub', ['month' => $selectedMonth, 'owner' => $ownerKey]);
            } elseif ($profileUrl) {
                $kpiUrl = $tabUrlFor($profileUrl, 'performance');
            }

            return [
                'kpi_owner_key' => $ownerKey,
                'kpi_score' => $score,
                'kpi_label' => $score !== null ? (number_format($score, 0) . '%') : 'Pending',
                'kpi_badge' => (string) ($vm['overall_badge'] ?? ($score !== null ? number_format($score, 1) . '% Overall' : 'Pending')),
                'kpi_tone' => $tone,
                'kpi_pillars' => $pillars,
                'kpi_url' => $kpiUrl,
            ];
        };

        $resolveOwnershipFor = static function (string $name, array $roles, ?string $explicitMapKey = null) use ($ownershipMap): array {
            $key = $explicitMapKey;
            $lower = strtolower(trim($name));

            if (! $key) {
                if (in_array('sales_coordinator', $roles, true) || str_contains($lower, 'laden')) {
                    $key = 'sales_coordinator';
                } elseif (in_array('marketing_specialist', $roles, true) || str_contains($lower, 'ayan')) {
                    $key = 'marketing_specialist';
                } elseif (in_array('salon_manager', $roles, true) || in_array('manager', $roles, true)) {
                    $key = 'salon_manager';
                } elseif (in_array('agent', $roles, true)) {
                    if (str_contains($lower, 'areeba')) {
                        $key = 'chat_agent_morning';
                    } elseif (str_contains($lower, 'zoya')) {
                        $key = 'chat_agent_evening';
                    }
                }
            }

            if ($key && isset($ownershipMap[$key])) {
                return [
                    'ownership_items' => array_values((array) ($ownershipMap[$key]['responsibilities'] ?? [])),
                    'monthly_prep_cadence' => (string) ($ownershipMap[$key]['monthly_prep_cadence'] ?? ''),
                ];
            }

            return [
                'ownership_items' => [],
                'monthly_prep_cadence' => '',
            ];
        };

        $makeUserNode = static function (
            array $u,
            string $roleOverride = '',
            array $meta = []
        ) use ($initialsFor, $profileUrlFor, $tabUrlFor, $eaUnreadByUserId, $resolveKpiPayload, $resolveOwnershipFor): array {
            $uid = (int) $u['user_id'];
            $name = (string) $u['name'];
            $roles = (array) ($u['roles'] ?? []);
            $roleLabel = $roleOverride !== '' ? $roleOverride : implode(' · ', (array) ($u['role_labels'] ?? ['Staff']));
            $profileUrl = $profileUrlFor($uid, null);
            $kpi = $resolveKpiPayload(
                $meta['kpi_owner_key'] ?? null,
                $uid,
                null,
                $name,
                $profileUrl
            );
            $ownership = $resolveOwnershipFor($name, $roles, $meta['ownership_key'] ?? null);
            $ownershipItems = ! empty($meta['ownership_items'])
                ? $meta['ownership_items']
                : $ownership['ownership_items'];

            return array_merge([
                'node_id' => $meta['node_id'] ?? ('user-' . $uid),
                'tier' => $meta['tier'] ?? 'department_lead',
                'filter_group' => $meta['filter_group'] ?? 'remote',
                'department_key' => $meta['department_key'] ?? null,
                'department_label' => $meta['department_label'] ?? (string) ($u['branch_label'] ?? 'Remote Operations'),
                'branch_label' => (string) ($u['branch_label'] ?? 'Remote'),
                'user_id' => $uid,
                'name' => $name,
                'initials' => $initialsFor($name),
                'role_label' => $roleLabel,
                'ea_unread' => (int) ($eaUnreadByUserId[$uid] ?? 0),
                'profile_url' => $profileUrl,
                'ea_inbox_url' => $tabUrlFor($profileUrl, 'ea_inbox'),
                'reports_to' => $meta['reports_to'] ?? null,
                'direct_reports' => $meta['direct_reports'] ?? [],
                'ownership_items' => $ownershipItems,
                'monthly_prep_cadence' => $ownership['monthly_prep_cadence'],
                'summary_note' => $meta['summary_note'] ?? (string) ($u['responsibilities'] ?? ''),
            ], $kpi);
        };

        $normalizeFloorRoleLabel = static function (?string $raw): string {
            $clean = trim((string) $raw);
            if ($clean === '') {
                return 'Salon Staff';
            }

            $slug = strtolower(preg_replace('/[\s\-]+/', '_', $clean));
            $genericEmploymentSlugs = [
                'full_time',
                'part_time',
                'freelance',
                'freelancer',
                'contract',
                'contractor',
                'intern',
                'temporary',
                'temp',
                'commissioned',
                'commission',
                'salaried',
                'salary',
                'hourly',
                'salon_staff',
                'staff',
                'employee',
            ];

            if (in_array($slug, $genericEmploymentSlugs, true)) {
                return 'Salon Staff';
            }

            // Convert any raw underscore slug (e.g. senior_stylist) to readable Title Case
            if (str_contains($clean, '_')) {
                return ucwords(str_replace('_', ' ', strtolower($clean)));
            }

            return $clean;
        };

        $makeFloorNode = static function (array $s, array $meta = []) use ($initialsFor, $profileUrlFor, $tabUrlFor, $eaUnreadByUserId, $normalizeFloorRoleLabel, $resolveKpiPayload): array {
            $uid = isset($s['user_id']) && $s['user_id'] ? (int) $s['user_id'] : null;
            $sid = (int) $s['staff_id'];
            $name = (string) $s['name'];
            $profileUrl = $profileUrlFor($uid, $sid);
            $kpi = $resolveKpiPayload(null, $uid, $sid, $name, $profileUrl);

            return array_merge([
                'node_id' => 'staff-' . $sid,
                'tier' => 'report',
                'filter_group' => $meta['filter_group'] ?? 'old_airport',
                'department_key' => $meta['department_key'] ?? 'old_airport',
                'department_label' => $meta['department_label'] ?? (string) ($s['branch_label'] ?? 'Salon Branch'),
                'branch_label' => (string) ($s['branch_label'] ?? 'Salon Branch'),
                'staff_id' => $sid,
                'user_id' => $uid,
                'name' => $name,
                'initials' => $initialsFor($name),
                'role_label' => $normalizeFloorRoleLabel($s['employment_type'] ?? null),
                'ea_unread' => $uid !== null ? (int) ($eaUnreadByUserId[$uid] ?? 0) : 0,
                'profile_url' => $profileUrl,
                'ea_inbox_url' => $uid !== null ? $tabUrlFor($profileUrl, 'ea_inbox') : null,
                'reports_to' => $meta['reports_to'] ?? null,
                'direct_reports' => [],
                'ownership_items' => [
                    'Deliver high-standard booked salon services with 0 preventable complaints.',
                    'Maintain on-time shift attendance and station readiness.',
                    'Support client rebooking and in-salon service care.',
                ],
                'monthly_prep_cadence' => '',
                'summary_note' => 'Salon Floor Specialist',
            ], $kpi);
        };

        // 1. Executive Leadership (Afnan + Co-Owner) & Laleen EA
        $adminUsers = $crmUsers->filter(fn (array $u) => in_array('admin', (array) $u['roles'], true))->values();
        $leadership = [];
        $afnanUser = $adminUsers->first(fn (array $u) => stripos((string) $u['name'], 'afnan') !== false) ?? $adminUsers->first();
        if ($afnanUser) {
            $leadership[] = $makeUserNode($afnanUser, 'Owner & Social Media Editor', [
                'node_id' => 'exec-afnan',
                'tier' => 'executive',
                'filter_group' => 'leadership',
                'department_key' => 'executive',
                'department_label' => 'Executive Leadership',
                'ownership_items' => [
                    'Overall company strategy, growth investments, and final escalation authority.',
                    'Dual-brand content direction across Laleen Beauty Salon & Laleen Rituals.',
                    'Final approval on major offers, hiring decisions, and HR resolutions.',
                ],
            ]);
        } else {
            $leadership[] = [
                'node_id' => 'exec-afnan',
                'tier' => 'executive',
                'filter_group' => 'leadership',
                'department_key' => 'executive',
                'department_label' => 'Executive Leadership',
                'branch_label' => 'Executive',
                'name' => 'Afnan',
                'initials' => 'AF',
                'role_label' => 'Owner',
                'ea_unread' => 0,
                'profile_url' => null,
                'ea_inbox_url' => null,
                'reports_to' => null,
                'direct_reports' => [],
                'kpi_owner_key' => null,
                'kpi_score' => null,
                'kpi_label' => null,
                'kpi_badge' => null,
                'kpi_tone' => 'neutral',
                'kpi_pillars' => [],
                'kpi_url' => $viewerCanViewKpis ? route('kpi.hub', ['month' => $selectedMonth]) : null,
                'ownership_items' => [
                    'Overall company strategy, growth investments, and final escalation authority.',
                ],
                'monthly_prep_cadence' => '',
                'summary_note' => 'Executive Leadership',
            ];
        }

        $coOwnerUsers = $adminUsers->reject(fn (array $u) => $afnanUser && (int) $u['user_id'] === (int) $afnanUser['user_id'])->values();
        if ($coOwnerUsers->isNotEmpty()) {
            foreach ($coOwnerUsers as $idx => $co) {
                $leadership[] = $makeUserNode($co, 'Co-Owner', [
                    'node_id' => 'exec-co-' . ($idx + 1),
                    'tier' => 'executive',
                    'filter_group' => 'leadership',
                    'department_key' => 'executive',
                    'department_label' => 'Executive Leadership',
                    'ownership_items' => [
                        'Co-Owner strategic oversight across Old Airport & Al Wakrah branches.',
                        'Brand standards, luxury client experience, and senior hiring interviews.',
                    ],
                ]);
            }
        } else {
            $sundusUser = Schema::hasTable('users')
                ? User::query()->where('is_active', true)->whereRaw('LOWER(name) LIKE ?', ['%sundus%'])->first(['id'])
                : null;
            $sundusProfileUrl = $sundusUser ? $profileUrlFor((int) $sundusUser->id, null) : null;
            $leadership[] = [
                'node_id' => 'exec-sundus',
                'tier' => 'executive',
                'filter_group' => 'leadership',
                'department_key' => 'executive',
                'department_label' => 'Executive Leadership',
                'branch_label' => 'Executive',
                'name' => 'Sundus',
                'initials' => 'S',
                'role_label' => 'Co-Owner',
                'ea_unread' => $sundusUser ? (int) ($eaUnreadByUserId[(int) $sundusUser->id] ?? 0) : 0,
                'profile_url' => $sundusProfileUrl,
                'ea_inbox_url' => $sundusUser ? $tabUrlFor($sundusProfileUrl, 'ea_inbox') : null,
                'reports_to' => null,
                'direct_reports' => [],
                'kpi_owner_key' => null,
                'kpi_score' => null,
                'kpi_label' => null,
                'kpi_badge' => null,
                'kpi_tone' => 'neutral',
                'kpi_pillars' => [],
                'kpi_url' => $viewerCanViewKpis ? route('kpi.hub', ['month' => $selectedMonth]) : null,
                'ownership_items' => [
                    'Co-Owner strategic oversight across Old Airport & Al Wakrah branches.',
                    'Brand standards, luxury client experience, and senior hiring interviews.',
                ],
                'monthly_prep_cadence' => '',
                'summary_note' => 'Executive Leadership',
            ];
        }

        $execNamesSummary = collect($leadership)->pluck('name')->implode(' & ');
        $eaReportsTo = [
            'name' => $execNamesSummary ?: 'Executive Leadership',
            'role_label' => 'Executive Leadership',
            'node_id' => $leadership[0]['node_id'] ?? 'exec-afnan',
        ];
        $eaRef = [
            'name' => 'Laleen EA',
            'role_label' => 'AI Chief of Staff',
            'node_id' => 'ea-hub',
        ];

        // 2. Old Airport & Al Wakrah Branch Managers + Floor Staff
        $managers = $crmUsers->filter(fn (array $u) => in_array('salon_manager', (array) $u['roles'], true) || in_array('manager', (array) $u['roles'], true));
        $oaManager = $managers->first(fn (array $u) => $u['branch_key'] === 'old_airport' || stripos((string) $u['name'], 'ahana') !== false);
        $wkManager = $managers->first(fn (array $u) => $u['branch_key'] === 'al_wakrah' || stripos((string) $u['name'], 'rhea') !== false);

        $oaLeadNodeId = $oaManager ? ('user-' . (int) $oaManager['user_id']) : 'ea-hub';
        $wkLeadNodeId = $wkManager ? ('user-' . (int) $wkManager['user_id']) : 'ea-hub';
        $oaManagerNameLower = $oaManager ? strtolower(trim((string) $oaManager['name'])) : '';
        $wkManagerNameLower = $wkManager ? strtolower(trim((string) $wkManager['name'])) : '';

        $oaFloor = $floorStaff
            ->filter(fn (array $s) => in_array($s['branch_key'], ['old_airport', 'both'], true))
            ->reject(function (array $s) use ($oaManager, $oaManagerNameLower): bool {
                if (! $oaManager) {
                    return false;
                }
                if (! empty($s['user_id']) && (int) $s['user_id'] === (int) $oaManager['user_id']) {
                    return true;
                }

                return $oaManagerNameLower !== '' && strtolower(trim((string) ($s['name'] ?? ''))) === $oaManagerNameLower;
            })
            ->map(fn (array $s) => $makeFloorNode($s, [
                'filter_group' => 'old_airport',
                'department_key' => 'old_airport',
                'department_label' => 'Old Airport Branch',
                'reports_to' => $oaManager
                    ? ['name' => (string) $oaManager['name'], 'role_label' => 'Old Airport Manager', 'node_id' => $oaLeadNodeId]
                    : $eaRef,
            ]))
            ->values()
            ->all();

        $wkFloor = $floorStaff
            ->filter(fn (array $s) => in_array($s['branch_key'], ['al_wakrah', 'both'], true))
            ->reject(function (array $s) use ($wkManager, $wkManagerNameLower): bool {
                if (! $wkManager) {
                    return false;
                }
                if (! empty($s['user_id']) && (int) $s['user_id'] === (int) $wkManager['user_id']) {
                    return true;
                }

                return $wkManagerNameLower !== '' && strtolower(trim((string) ($s['name'] ?? ''))) === $wkManagerNameLower;
            })
            ->map(fn (array $s) => $makeFloorNode($s, [
                'filter_group' => 'al_wakrah',
                'department_key' => 'al_wakrah',
                'department_label' => 'Al Wakrah Branch',
                'reports_to' => $wkManager
                    ? ['name' => (string) $wkManager['name'], 'role_label' => 'Al Wakrah Manager', 'node_id' => $wkLeadNodeId]
                    : $eaRef,
            ]))
            ->values()
            ->all();

        $oaLeadNode = $oaManager ? $makeUserNode($oaManager, 'Salon Manager', [
            'node_id' => $oaLeadNodeId,
            'tier' => 'department_lead',
            'filter_group' => 'old_airport',
            'department_key' => 'old_airport',
            'department_label' => 'Old Airport Branch',
            'kpi_owner_key' => 'ahana',
            'ownership_key' => 'salon_manager',
            'reports_to' => $eaRef,
            'direct_reports' => array_map(fn (array $r) => [
                'node_id' => $r['node_id'],
                'name' => $r['name'],
                'role_label' => $r['role_label'],
                'initials' => $r['initials'],
                'kpi_label' => $r['kpi_label'] ?? null,
            ], $oaFloor),
        ]) : null;

        $wkLeadNode = $wkManager ? $makeUserNode($wkManager, 'Salon Manager', [
            'node_id' => $wkLeadNodeId,
            'tier' => 'department_lead',
            'filter_group' => 'al_wakrah',
            'department_key' => 'al_wakrah',
            'department_label' => 'Al Wakrah Branch',
            'kpi_owner_key' => 'rhea',
            'ownership_key' => 'salon_manager',
            'reports_to' => $eaRef,
            'direct_reports' => array_map(fn (array $r) => [
                'node_id' => $r['node_id'],
                'name' => $r['name'],
                'role_label' => $r['role_label'],
                'initials' => $r['initials'],
                'kpi_label' => $r['kpi_label'] ?? null,
            ], $wkFloor),
        ]) : null;

        // 3. Sales & CS (Laden -> Zoya & Areeba / Chat Agents)
        $ladenUser = $crmUsers->first(fn (array $u) => in_array('sales_coordinator', (array) $u['roles'], true) || stripos((string) $u['name'], 'laden') !== false);
        $ladenNodeId = $ladenUser ? ('user-' . (int) $ladenUser['user_id']) : 'ea-hub';

        $chatAgents = $crmUsers
            ->filter(fn (array $u) => in_array('agent', (array) $u['roles'], true))
            ->map(function (array $u) use ($makeUserNode, $ladenUser, $ladenNodeId, $eaRef): array {
                $lower = strtolower((string) $u['name']);
                $shiftRole = str_contains($lower, 'areeba')
                    ? 'Chat Agent · Morning'
                    : (str_contains($lower, 'zoya') ? 'Chat Agent · Evening' : 'Chat Agent');

                return $makeUserNode($u, $shiftRole, [
                    'tier' => 'report',
                    'filter_group' => 'remote',
                    'department_key' => 'sales_cs',
                    'department_label' => 'Sales & CS',
                    'reports_to' => $ladenUser
                        ? ['name' => (string) $ladenUser['name'], 'role_label' => 'Sales & Chat Coordinator', 'node_id' => $ladenNodeId]
                        : $eaRef,
                ]);
            })
            ->values()
            ->all();

        $ladenLeadNode = $ladenUser ? $makeUserNode($ladenUser, 'Sales & Chat Coordinator', [
            'node_id' => $ladenNodeId,
            'tier' => 'department_lead',
            'filter_group' => 'remote',
            'department_key' => 'sales_cs',
            'department_label' => 'Sales & CS',
            'kpi_owner_key' => 'laden',
            'ownership_key' => 'sales_coordinator',
            'reports_to' => $eaRef,
            'direct_reports' => array_map(fn (array $r) => [
                'node_id' => $r['node_id'],
                'name' => $r['name'],
                'role_label' => $r['role_label'],
                'initials' => $r['initials'],
                'kpi_label' => $r['kpi_label'] ?? null,
            ], $chatAgents),
        ]) : null;

        // 4. Paid Ads & Growth (Ayan)
        $ayanUser = $crmUsers->first(fn (array $u) => in_array('marketing_specialist', (array) $u['roles'], true) || stripos((string) $u['name'], 'ayan') !== false);
        $ayanLeadNode = $ayanUser ? $makeUserNode($ayanUser, 'Marketing Specialist', [
            'tier' => 'department_lead',
            'filter_group' => 'remote',
            'department_key' => 'paid_ads',
            'department_label' => 'Paid Ads & Growth',
            'kpi_owner_key' => 'ayan',
            'ownership_key' => 'marketing_specialist',
            'reports_to' => $eaRef,
        ]) : null;

        // 5. Social Media (Active Social Media Agents — e.g. Minal Abid Hussain)
        $socialMediaUsers = $crmUsers
            ->filter(function (array $u): bool {
                $roles = (array) ($u['roles'] ?? []);
                if (in_array('admin', $roles, true)) {
                    return false;
                }

                return in_array('social_media_agent', $roles, true)
                    || in_array('social_media_editor', $roles, true)
                    || in_array('social_media_specialist', $roles, true);
            })
            ->values();
        $socialMediaLeadUser = $socialMediaUsers->first();
        $smLeadNodeId = $socialMediaLeadUser ? ('user-' . (int) $socialMediaLeadUser['user_id']) : 'ea-hub';

        $socialMediaReports = $socialMediaUsers
            ->slice(1)
            ->map(fn (array $u) => $makeUserNode(
                $u,
                in_array('social_media_agent', (array) $u['roles'], true) ? 'Social Media Agent' : 'Social Media',
                [
                    'tier' => 'report',
                    'filter_group' => 'remote',
                    'department_key' => 'social_media',
                    'department_label' => 'Social Media',
                    'reports_to' => $socialMediaLeadUser
                        ? ['name' => (string) $socialMediaLeadUser['name'], 'role_label' => 'Social Media Lead', 'node_id' => $smLeadNodeId]
                        : $eaRef,
                ]
            ))
            ->values()
            ->all();

        $socialMediaLeadNode = $socialMediaLeadUser ? $makeUserNode(
            $socialMediaLeadUser,
            in_array('social_media_agent', (array) $socialMediaLeadUser['roles'], true) ? 'Social Media Agent' : 'Social Media',
            [
                'node_id' => $smLeadNodeId,
                'tier' => 'department_lead',
                'filter_group' => 'remote',
                'department_key' => 'social_media',
                'department_label' => 'Social Media',
                'reports_to' => $eaRef,
                'direct_reports' => array_map(fn (array $r) => [
                    'node_id' => $r['node_id'],
                    'name' => $r['name'],
                    'role_label' => $r['role_label'],
                    'initials' => $r['initials'],
                    'kpi_label' => $r['kpi_label'] ?? null,
                ], $socialMediaReports),
                'ownership_items' => [
                    'Qualify organic Instagram, TikTok & Facebook inbound queries and hand off warm leads.',
                    'Maintain strict DM & comment response SLA across Laleen Beauty Salon & Laleen Rituals.',
                ],
            ]
        ) : null;

        // 6. Legal & Compliance (Shaukat)
        $shaukatUser = $crmUsers->first(fn (array $u) => in_array('legal_team', (array) $u['roles'], true) || stripos((string) $u['name'], 'shaukat') !== false);
        $legalLeadNode = $shaukatUser ? $makeUserNode($shaukatUser, 'Legal Team', [
            'tier' => 'department_lead',
            'filter_group' => 'remote',
            'department_key' => 'legal',
            'department_label' => 'Legal & Compliance',
            'reports_to' => $eaRef,
            'ownership_items' => [
                'Commercial contracts, MOCI compliance reviews, and lease/licensing documentation.',
                'Keep all legal tasks scheduled with clear deadlines and on-time completion.',
            ],
        ]) : null;

        $departments = [
            [
                'key' => 'old_airport',
                'title' => 'Old Airport Branch',
                'accent' => 'blush',
                'icon' => 'bx-store-alt',
                'filter_group' => 'old_airport',
                'collapsible_reports' => count($oaFloor) > 0,
                'headcount' => ($oaLeadNode ? 1 : 0) + count($oaFloor),
                'lead' => $oaLeadNode,
                'reports_label' => 'Old Airport Floor Staff',
                'reports' => $oaFloor,
            ],
            [
                'key' => 'al_wakrah',
                'title' => 'Al Wakrah Branch',
                'accent' => 'blush',
                'icon' => 'bx-store-alt',
                'filter_group' => 'al_wakrah',
                'collapsible_reports' => count($wkFloor) > 0,
                'headcount' => ($wkLeadNode ? 1 : 0) + count($wkFloor),
                'lead' => $wkLeadNode,
                'reports_label' => 'Al Wakrah Floor Staff',
                'reports' => $wkFloor,
            ],
            [
                'key' => 'sales_cs',
                'title' => 'Sales & CS',
                'accent' => 'champagne',
                'icon' => 'bx-support',
                'filter_group' => 'remote',
                'collapsible_reports' => false,
                'headcount' => ($ladenLeadNode ? 1 : 0) + count($chatAgents),
                'lead' => $ladenLeadNode,
                'reports_label' => 'Chat Agents',
                'reports' => $chatAgents,
            ],
            [
                'key' => 'paid_ads',
                'title' => 'Paid Ads & Growth',
                'accent' => 'emerald',
                'icon' => 'bx-trending-up',
                'filter_group' => 'remote',
                'collapsible_reports' => false,
                'headcount' => $ayanLeadNode ? 1 : 0,
                'lead' => $ayanLeadNode,
                'reports_label' => null,
                'reports' => [],
            ],
            [
                'key' => 'social_media',
                'title' => 'Social Media',
                'accent' => 'coral',
                'icon' => 'bx-movie-play',
                'filter_group' => 'remote',
                'collapsible_reports' => false,
                'headcount' => $socialMediaUsers->count(),
                'lead' => $socialMediaLeadNode,
                'reports_label' => ! empty($socialMediaReports) ? 'Social Media Agents' : null,
                'reports' => $socialMediaReports,
            ],
            [
                'key' => 'legal',
                'title' => 'Legal & Compliance',
                'accent' => 'lavender',
                'icon' => 'bx-shield-quarter',
                'filter_group' => 'remote',
                'collapsible_reports' => false,
                'headcount' => $legalLeadNode ? 1 : 0,
                'lead' => $legalLeadNode,
                'reports_label' => null,
                'reports' => [],
            ],
        ];

        $eaDirectReports = [];
        foreach ($departments as $dept) {
            if (! empty($dept['lead'])) {
                $eaDirectReports[] = [
                    'node_id' => $dept['lead']['node_id'],
                    'name' => $dept['lead']['name'],
                    'role_label' => $dept['title'] . ' · ' . $dept['lead']['role_label'],
                    'initials' => $dept['lead']['initials'],
                    'kpi_label' => $dept['lead']['kpi_label'] ?? null,
                ];
            }
        }

        $eaNode = [
            'node_id' => 'ea-hub',
            'tier' => 'bridge',
            'filter_group' => 'leadership',
            'department_key' => 'operations_bridge',
            'department_label' => 'Operations Bridge · AI Chief of Staff',
            'branch_label' => 'All Branches & Remote Ops',
            'name' => 'Laleen EA',
            'initials' => 'EA',
            'role_label' => 'AI Chief of Staff',
            'ea_unread' => $totalEaUnread,
            'profile_url' => $isAdminViewer ? route('command-center.index') : route('portal.profile', ['tab' => 'ea_inbox']),
            'ea_inbox_url' => $isAdminViewer ? route('command-center.index', ['tab' => 'oversight']) : route('portal.profile', ['tab' => 'ea_inbox']),
            'kpi_url' => $viewerCanViewKpis ? route('kpi.hub', ['month' => $selectedMonth]) : null,
            'kpi_score' => null,
            'kpi_label' => 'Live 24/7',
            'kpi_badge' => $totalEaUnread > 0 ? "{$totalEaUnread} active team threads" : 'All team threads clear',
            'kpi_tone' => $totalEaUnread > 0 ? 'warn' : 'good',
            'kpi_pillars' => [
                ['label' => 'Managed Pillars', 'value' => count($departments) . ' Departments'],
                ['label' => 'Active Team Threads', 'value' => (string) $totalEaUnread],
            ],
            'reports_to' => $eaReportsTo,
            'direct_reports' => $eaDirectReports,
            'ownership_items' => [
                'Proactive daily KPI audits, POS checkout checks, and SLA follow-ups via EA Management Inbox.',
                'Automated Mon & Thu Google Reviews checks and 24th-of-month Sales & Marketing prep triggers.',
                'Live Voice executive briefings, Google Meet participation, and Tier-2 Owner Telegram escalations.',
            ],
            'monthly_prep_cadence' => 'Auto-dispatches monthly Sales & Marketing prep threads on the 24th at 10:00 AM AST.',
            'summary_note' => 'Autonomous Operations Bridge connecting Executive Leadership to every branch & remote department.',
        ];

        // Link Executive Leaders' direct reports to Laleen EA
        foreach ($leadership as &$leader) {
            $leader['direct_reports'] = [
                [
                    'node_id' => 'ea-hub',
                    'name' => 'Laleen EA',
                    'role_label' => 'AI Chief of Staff',
                    'initials' => 'EA',
                    'kpi_label' => 'Live',
                ],
            ];
        }
        unset($leader);

        $uniqueActiveCount = $crmUsers->count() + $floorStaff->filter(fn (array $s) => empty($s['user_id']))->count();

        return [
            'active_count' => $uniqueActiveCount,
            'ea_unread_total' => $totalEaUnread,
            'leadership' => $leadership,
            'ea_node' => $eaNode,
            'departments' => $departments,
        ];
    }

    public function store(Request $request)
    {
        $this->authorizeAccessSync($request, null);

        $validated = $this->validated($request);
        $profilePath = $this->handlePhoto($request);

        $requestedBranch = strtolower(trim((string) ($validated['branch'] ?? '')));
        $isRemoteAccess = ($request->boolean('has_access') || $request->boolean('login_access'))
            && Staff::isRemoteRole((string) $request->input('access_role', ''));

        if ($requestedBranch === 'remote' || ($isRemoteAccess && !in_array($requestedBranch, Staff::PHYSICAL_BRANCHES, true))) {
            $validated['branch'] = null;
            $validated['is_remote'] = true;
            $validated['bookable'] = false;
        } elseif (in_array($requestedBranch, Staff::PHYSICAL_BRANCHES, true)) {
            $validated['branch'] = $requestedBranch;
            $validated['is_remote'] = false;
        } else {
            $validated['branch'] = 'old_airport';
            $validated['is_remote'] = false;
        }

        $staff = Staff::create(array_merge($validated, [
            'name' => $this->fullName($validated),
            'profile_picture' => $profilePath,
        ]));

        if ($request->filled('service_ids') || $request->filled('skills')) {
            $rawSkills = collect($request->input('service_ids', $request->input('skills', [])))->filter();
            $numericIds = $rawSkills->filter(fn ($v) => is_numeric($v))->map(fn ($v) => (int) $v);
            $stringNames = $rawSkills->reject(fn ($v) => is_numeric($v))->values();
            $resolvedIds = $numericIds;
            if ($stringNames->isNotEmpty()) {
                $resolvedIds = $resolvedIds->merge(Service::whereIn('name', $stringNames)->pluck('id'));
            }
            $staff->services()->sync($resolvedIds->unique()->values()->all());
        }

        $this->syncAccess($request, $staff);

        return redirect()->back()->with('success', 'Staff member added.');
    }

    public function update(Request $request, Staff $staff)
    {
        $this->authorizeAccessSync($request, $staff);

        $validated = $this->validated($request);

        if ($request->hasFile('profile_picture')) {
            if ($staff->profile_picture && file_exists(public_path($staff->profile_picture))) {
                unlink(public_path($staff->profile_picture));
            }
            $validated['profile_picture'] = $this->handlePhoto($request);
        }

        $validated['name'] = $this->fullName($validated);

        if ($request->filled('branch')) {
            $requestedBranch = strtolower(trim((string) $validated['branch']));
            if ($requestedBranch === 'remote') {
                $validated['branch'] = null;
                $validated['is_remote'] = true;
                $validated['bookable'] = false;
            } else {
                $validated['branch'] = $requestedBranch;
                $validated['is_remote'] = false;
            }
        } else {
            unset($validated['branch']);
        }

        $staff->update($validated);
        $this->syncAccess($request, $staff);

        return redirect()->back()->with('success', 'Staff updated.');
    }

    /**
     * Saves the Services/Location/Settings trio from the standalone Staff
     * Workspace tab. Split out from update() because that method's
     * validation requires the full HR profile (first_name, etc.) - the
     * Workspace form only ever submits these three fields for whichever
     * staff member is currently selected.
     */
    public function updateWorkspace(Request $request, Staff $staff)
    {
        $validated = $request->validate([
            'branch' => ['required', Rule::in(['old_airport', 'wakrah', 'both', 'remote'])],
            'bookable' => 'nullable|boolean',
        ]);

        $isRemote = $validated['branch'] === 'remote';
        $isAgent = $staff->user && strtolower(trim((string) $staff->user->role)) === 'agent';

        $staff->update([
            'branch' => $isRemote ? null : $validated['branch'],
            'is_remote' => $isRemote,
            'bookable' => ($isRemote || $isAgent) ? false : $request->boolean('bookable'),
        ]);
        $staff->services()->sync($request->input('service_ids', []));

        return redirect()->route('staffs.index', ['tab' => 'workspace', 'staff' => $staff->id])
            ->with('success', 'Workspace updated for ' . $staff->name . '.');
    }

    /**
     * Quick-edit a team member's Base Salary and Commission Rate
     * directly from the Payroll & Overtime tab.
     */
    public function updateWages(Request $request, Staff $staff)
    {
        abort_unless($request->user()?->isAdmin(), 403, 'Only administrators can edit staff wages.');

        $validated = $request->validate([
            'base_salary' => 'nullable|numeric|min:0',
            'commission_rate' => 'nullable|numeric|min:0|max:100',
        ]);

        $staff->update([
            'base_salary' => $validated['base_salary'] ?? 0,
            'commission_rate' => $validated['commission_rate'] ?? 0,
        ]);

        return redirect()->back()->with('success', 'Wage settings updated for ' . $staff->name . '.');
    }

    public function destroy(Request $request, Staff $staff)
    {
        $existingUser = $staff->user_id ? ($staff->user ?? User::find($staff->user_id)) : null;
        $actor = $request->user();
        $actorIsAdmin = $actor && ($actor->isSuperAdmin() || $actor->isAdmin());

        if ($existingUser && ($existingUser->isAdmin() || $existingUser->isSuperAdmin()) && !$actorIsAdmin) {
            abort(403, 'Only an administrator can remove or deactivate an admin account.');
        }

        DB::transaction(function () use ($staff) {
            if ($staff->user_id) {
                User::where('id', $staff->user_id)->update(['is_active' => false]);
                if (Schema::hasTable('sessions')) {
                    DB::table('sessions')->where('user_id', $staff->user_id)->delete();
                }
            }

            // Move any open/upcoming appointments assigned to this staff member
            // into the Unscheduled Queue (start_time = null) so deleting a staff
            // member never leaves invisible ghost bookings on the Calendar.
            $openAppointments = Appointment::with('appointmentServices')
                ->whereNotIn('status', ['completed', 'cancelled', 'no_show'])
                ->where(function ($q) use ($staff) {
                    $q->where('staff_id', $staff->id)
                        ->orWhereHas('appointmentServices', fn ($sq) => $sq->where('staff_id', $staff->id));
                })
                ->get();

            foreach ($openAppointments as $appointment) {
                AppointmentService::where('appointment_id', $appointment->id)
                    ->where('staff_id', $staff->id)
                    ->update(['staff_id' => null]);

                $remainingStaffId = AppointmentService::where('appointment_id', $appointment->id)
                    ->whereNotNull('staff_id')
                    ->value('staff_id');

                if ($remainingStaffId) {
                    $appointment->update(['staff_id' => $remainingStaffId]);
                } else {
                    $bookingDate = $appointment->booking_date
                        ?: ($appointment->appointment_datetime ? Carbon::parse($appointment->appointment_datetime)->toDateString() : now()->toDateString());

                    $appointment->update([
                        'staff_id' => null,
                        'start_time' => null,
                        'booking_date' => $bookingDate,
                    ]);
                }
            }

            $staff->delete();
        });

        return redirect()->back()->with('success', 'Staff removed.');
    }

    /**
     * Post calculated Net Payroll for the selected period & branch into the
     * Finance Expenses table ('Salaries & Wages') idempotently using a
     * deterministic period tag so repeat clicks update the existing record.
     */
    public function postPayrollToFinance(Request $request)
    {
        abort_unless($request->user()?->isAdmin(), 403, 'Only administrators can post payroll to Finance.');

        $from = $request->date('payroll_from') ?? $request->date('from') ?? now()->startOfMonth();
        $to = $request->date('payroll_to') ?? $request->date('to') ?? now()->endOfMonth();
        if ($from->gt($to)) {
            [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
        }

        $rawBranch = $request->input('payroll_branch') ?? $request->input('branch');
        $payrollBranch = in_array($rawBranch, ['old_airport', 'wakrah'], true) ? $rawBranch : null;

        $calculator = new StaffPayrollCalculator($from, $to);
        $allActiveStaff = Staff::active()->orderBy('name')->get();
        $allRows = $calculator->payrollFor($allActiveStaff);

        $branchBuckets = [
            'old_airport' => ['label' => 'Old Airport', 'amount' => 0.0, 'count' => 0],
            'wakrah' => ['label' => 'Al Wakrah', 'amount' => 0.0, 'count' => 0],
        ];

        foreach ($allRows as $row) {
            $net = round((float) ($row['net_salary'] ?? 0), 2);
            $staffBranch = strtolower(trim((string) ($row['branch'] ?? '')));

            if ($staffBranch === '' || $staffBranch === 'remote' || !empty($row['is_remote'])) {
                continue;
            }

            if ($staffBranch === 'both') {
                $oaShare = round($net * 0.5, 2);
                $wkShare = round($net - $oaShare, 2);
                $branchBuckets['old_airport']['amount'] = round($branchBuckets['old_airport']['amount'] + $oaShare, 2);
                $branchBuckets['old_airport']['count']++;
                $branchBuckets['wakrah']['amount'] = round($branchBuckets['wakrah']['amount'] + $wkShare, 2);
                $branchBuckets['wakrah']['count']++;
            } elseif ($staffBranch === 'wakrah') {
                $branchBuckets['wakrah']['amount'] = round($branchBuckets['wakrah']['amount'] + $net, 2);
                $branchBuckets['wakrah']['count']++;
            } else {
                $branchBuckets['old_airport']['amount'] = round($branchBuckets['old_airport']['amount'] + $net, 2);
                $branchBuckets['old_airport']['count']++;
            }
        }

        $tag = sprintf('[Payroll: %s to %s]', $from->format('Y-m-d'), $to->format('Y-m-d'));

        $targetBranches = $payrollBranch
            ? [$payrollBranch]
            : ['old_airport', 'wakrah'];

        $totalNetPayroll = round(collect($targetBranches)->sum(fn (string $b) => $branchBuckets[$b]['amount']), 2);

        $expense = DB::transaction(function () use ($tag, $payrollBranch, $targetBranches, $branchBuckets, $to) {
            // Remove any legacy unallocated (branch IS NULL) payroll rows for the same period
            // so switching between "All Branches" and per-branch posting never double-posts.
            Expense::where('category', 'Salaries & Wages')
                ->whereNull('branch')
                ->where('description', 'like', '%' . $tag . '%')
                ->lockForUpdate()
                ->delete();

            $primaryExpense = null;

            foreach ($targetBranches as $branchKey) {
                $bucket = $branchBuckets[$branchKey];
                $description = sprintf('%s Staff Payroll (%d staff) %s', $bucket['label'], $bucket['count'], $tag);

                $existing = Expense::where('category', 'Salaries & Wages')
                    ->where('branch', $branchKey)
                    ->where('description', 'like', '%' . $tag . '%')
                    ->lockForUpdate()
                    ->first();

                if ($payrollBranch === null && $bucket['count'] === 0 && $bucket['amount'] <= 0) {
                    if ($existing) {
                        $existing->delete();
                    }
                    continue;
                }

                if ($existing) {
                    $existing->update([
                        'amount' => $bucket['amount'],
                        'expense_date' => $to->toDateString(),
                        'description' => $description,
                    ]);
                    $primaryExpense = $primaryExpense ?? $existing;
                } else {
                    $created = Expense::create([
                        'branch' => $branchKey,
                        'category' => 'Salaries & Wages',
                        'amount' => $bucket['amount'],
                        'expense_date' => $to->toDateString(),
                        'description' => $description,
                        'created_by' => auth()->id(),
                    ]);
                    $primaryExpense = $primaryExpense ?? $created;
                }
            }

            return $primaryExpense;
        });

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => "Posted QAR " . number_format($totalNetPayroll, 2) . " payroll to Finance Expenses.",
                'expense_id' => $expense?->id,
                'amount' => (float) $totalNetPayroll,
            ]);
        }

        return redirect()->route('staffs.index', array_filter([
            'tab' => 'payroll',
            'payroll_branch' => $payrollBranch,
            'payroll_from' => $from->format('Y-m-d'),
            'payroll_to' => $to->format('Y-m-d'),
        ]))->with('success', "Posted QAR " . number_format($totalNetPayroll, 2) . " payroll to Finance Expenses.");
    }

    private function fullName(array $validated): string
    {
        return trim($validated['first_name'] . ' ' . ($validated['last_name'] ?? ''));
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'first_name' => 'required|string|max:100',
            'last_name' => 'nullable|string|max:100',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:30',
            'birthday' => 'nullable|date',
            'address_line1' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:100',
            'country' => 'nullable|string|max:100',
            'emergency_contact_name' => 'nullable|string|max:255',
            'emergency_contact_phone' => 'nullable|string|max:30',
            'emergency_contact_relationship' => 'nullable|string|max:100',

            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'branch' => ['nullable', Rule::in(['old_airport', 'wakrah', 'both', 'remote'])],
            'annual_leave_days' => 'nullable|integer|min:0|max:90',
            'employment_type' => 'nullable|string|max:30',
            'staff_member_id' => 'nullable|string|max:100',
            'internal_notes' => 'nullable|string|max:1000',
            'hourly_wage' => 'nullable|numeric|min:0',
            'commission_rate' => 'nullable|numeric|min:0|max:100',
            'base_salary' => 'nullable|numeric|min:0',

            'profile_picture' => 'nullable|image|max:2048',
        ]);

        unset($data['profile_picture']);

        if (!$request->user()?->isAdmin()) {
            unset($data['hourly_wage'], $data['commission_rate'], $data['base_salary'], $data['annual_leave_days']);
        } else {
            foreach (['hourly_wage', 'commission_rate', 'base_salary', 'annual_leave_days'] as $adminField) {
                if (!$request->has($adminField) || $request->input($adminField) === null || $request->input($adminField) === '') {
                    unset($data[$adminField]);
                }
            }
        }

        return $data;
    }

    private function handlePhoto(Request $request): ?string
    {
        if (!$request->hasFile('profile_picture')) {
            return null;
        }

        $destinationPath = public_path('staff/profile-picture');
        if (!file_exists($destinationPath)) {
            mkdir($destinationPath, 0755, true);
        }

        $file = $request->file('profile_picture');
        $fileName = time() . '_' . $file->getClientOriginalName();
        $file->move($destinationPath, $fileName);

        return 'staff/profile-picture/' . $fileName;
    }

    /**
     * Block non-admin staff managers from assigning role='admin' or mutating/revoking
     * an existing admin or super-admin account via the Staff Management form.
     */
    private function authorizeAccessSync(Request $request, ?Staff $staff): void
    {
        $actor = $request->user();
        $actorIsAdmin = $actor && ($actor->isSuperAdmin() || $actor->isAdmin());

        if ($actorIsAdmin) {
            return;
        }

        $hasAccess = $request->boolean('has_access') || $request->boolean('login_access');
        $requestedRole = strtolower(trim((string) $request->input('access_role', '')));

        if ($hasAccess && in_array($requestedRole, ['admin', 'owner', 'super_admin'], true)) {
            abort(403, 'Only an administrator can assign the admin role.');
        }

        if ($staff && $staff->user_id) {
            $existingUser = $staff->user ?? User::find($staff->user_id);
            if ($existingUser && ($existingUser->isAdmin() || $existingUser->isSuperAdmin())) {
                abort(403, 'Only an administrator can modify or revoke an admin account.');
            }
        }
    }

    /**
     * Grant, update, or revoke this team member's CRM login + role.
     * Revoking unlinks the account without deleting it, so access can be
     * restored later without losing the user's history.
     */
    private function syncAccess(Request $request, Staff $staff): void
    {
        $this->authorizeAccessSync($request, $staff);

        $hasAccess = $request->boolean('has_access') || $request->boolean('login_access');

        if (!$hasAccess) {
            if ($staff->user_id) {
                $deactivatedUserId = $staff->user_id;
                User::where('id', $deactivatedUserId)->update(['is_active' => false]);
                if (Schema::hasTable('sessions')) {
                    DB::table('sessions')->where('user_id', $deactivatedUserId)->delete();
                }
                $staff->update(['user_id' => null]);
            }
            return;
        }

        $existingUserId = $staff->user_id;

        $request->validate([
            'access_role' => ['required', Rule::in(User::validRoleSlugs())],
            'access_email' => [
                $existingUserId ? 'nullable' : 'required',
                'nullable',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($existingUserId),
            ],
            'access_password' => 'nullable|string|min:8',
        ]);

        if ($existingUserId) {
            $user = $staff->user ?? User::find($existingUserId);
            if ($user) {
                $user->role = $request->access_role;
                $user->is_active = true;
                if ($request->filled('access_email')) {
                    $user->email = $request->access_email;
                }
                if ($request->filled('access_password')) {
                    $user->password = Hash::make($request->access_password);
                }
                $user->save();
                return;
            }
        }

        $user = User::create([
            'name' => $staff->name,
            'email' => $request->access_email,
            'password' => Hash::make($request->access_password ?: str()->random(12)),
            'role' => $request->access_role,
            'permissions' => User::defaultPermissionsForRole($request->access_role),
            'is_active' => true,
        ]);

        $staff->update(['user_id' => $user->id]);
    }

    /**
     * Admin-only: Create a Self-Service Portal / CRM login directly from
     * Staff Management -> Directory & Profiles and link it 1-to-1 to $staff.
     */
    public function createPortalLogin(Request $request, Staff $staff)
    {
        abort_unless($request->user()?->isAdmin(), 403, 'Only administrators can create staff portal logins.');

        if ($staff->user_id && User::whereKey($staff->user_id)->exists()) {
            $msg = 'This team member already has a portal login.';
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => $msg], 422);
            }

            return redirect()->back()->with('error', $msg);
        }

        $allowedRoles = array_values(array_diff(User::validRoleSlugs(), ['admin']));
        if ($request->user()->isAdmin()) {
            $allowedRoles = User::validRoleSlugs();
        }

        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'password' => ['required', 'string', 'min:8', 'max:128'],
            'role' => ['required', Rule::in($allowedRoles)],
        ]);

        $user = DB::transaction(function () use ($staff, $validated) {
            $created = User::create([
                'name' => $staff->name,
                'email' => strtolower(trim($validated['email'])),
                'password' => Hash::make($validated['password']),
                'role' => $validated['role'],
                'permissions' => User::defaultPermissionsForRole($validated['role']),
                'is_active' => true,
            ]);

            $staffUpdates = ['user_id' => $created->id];
            if (empty($staff->email)) {
                $staffUpdates['email'] = $created->email;
            }
            $staff->update($staffUpdates);

            return $created;
        });

        $displayRole = $user->role === 'agent' ? 'Chat Agent' : $user->roleBadgeLabel();

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => "Portal login created for {$staff->name} ({$displayRole}).",
                'user' => [
                    'id' => $user->id,
                    'email' => $user->email,
                    'role' => $user->role,
                    'role_label' => $displayRole,
                    'is_active' => (bool) $user->is_active,
                ],
            ], 201);
        }

        return redirect()->back()->with('success', "Portal login created for {$staff->name} ({$displayRole}).");
    }

    /**
     * Admin-only: Toggle a linked staff member's portal login between Active and Disabled.
     * Disabling immediately purges all stored DB sessions (and EnsureActiveUser blocks any active session).
     */
    public function togglePortalAccess(Request $request, Staff $staff)
    {
        abort_unless($request->user()?->isAdmin(), 403, 'Only administrators can manage staff portal access.');

        $user = $staff->user_id ? ($staff->user ?? User::find($staff->user_id)) : null;
        if (!$user) {
            $msg = 'This team member does not have a portal login yet.';
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => $msg], 422);
            }

            return redirect()->back()->with('error', $msg);
        }

        if ((int) $user->id === (int) $request->user()->id) {
            $msg = 'You cannot disable your own account.';
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => $msg], 422);
            }

            return redirect()->back()->with('error', $msg);
        }

        $user->is_active = !$user->is_active;
        $user->save();

        if (!$user->is_active && Schema::hasTable('sessions')) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }

        $statusWord = $user->is_active ? 'activated' : 'disabled';
        $message = "Portal access {$statusWord} for {$staff->name}.";

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'is_active' => (bool) $user->is_active,
                'message' => $message,
            ]);
        }

        return redirect()->back()->with('success', $message);
    }

    /**
     * Admin-only: Reset the password of a linked staff member's portal login.
     */
    public function resetPortalPassword(Request $request, Staff $staff)
    {
        abort_unless($request->user()?->isAdmin(), 403, 'Only administrators can reset staff portal passwords.');

        $user = $staff->user_id ? ($staff->user ?? User::find($staff->user_id)) : null;
        if (!$user) {
            $msg = 'This team member does not have a portal login yet.';
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => $msg], 422);
            }

            return redirect()->back()->with('error', $msg);
        }

        $validated = $request->validate([
            'password' => ['required', 'string', 'min:8', 'max:128'],
        ]);

        $user->forceFill([
            'password' => Hash::make($validated['password']),
        ])->save();

        $message = "Password reset for {$staff->name}.";

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => $message,
            ]);
        }

        return redirect()->back()->with('success', $message);
    }

    private function formatShiftTimeRange(string $start, string $end): string
    {
        $format = function (string $t): string {
            $carbon = Carbon::createFromFormat('H:i:s', strlen($t) === 5 ? $t . ':00' : $t);
            return strtolower($carbon->format($carbon->minute === 0 ? 'ga' : 'g:ia'));
        };

        return $format($start) . ' - ' . $format($end);
    }
}
