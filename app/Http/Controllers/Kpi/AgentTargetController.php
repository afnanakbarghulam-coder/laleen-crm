<?php

namespace App\Http\Controllers\Kpi;

use App\Http\Controllers\Controller;
use App\Models\AgentShiftLog;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\KpiAgentTargetReport;
use App\Models\User;
use App\Support\AgentBookingQuotaCalculator;
use Carbon\CarbonPeriod;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class AgentTargetController extends Controller
{
    public function index(Request $request)
    {
        $activeTab = in_array($request->query('tab'), ['shifts', 'reports'], true)
            ? $request->query('tab')
            : 'shifts';

        $reports = KpiAgentTargetReport::orderByDesc('date_to')->orderByDesc('id')
            ->paginate(15)
            ->appends(['tab' => 'reports']);

        $qatarNow = now(AgentShiftLog::SHIFT_TIMEZONE);
        $todayQatarStr = $qatarNow->toDateString();

        $agents = User::query()
            ->whereRaw("LOWER(TRIM(COALESCE(role, ''))) = 'agent'")
            ->where(function ($q) {
                $q->where('is_active', true)->orWhereNull('is_active');
            })
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        // Resolve agent filter (?agent={id|name|all}). Chat Agents default to their own scorecard when unspecified.
        $rawAgentParam = $request->query('agent');
        $viewer = $request->user();
        $selectedAgent = null;

        if ($rawAgentParam === null && $viewer && $viewer->role === 'agent') {
            $selectedAgent = $agents->firstWhere('id', (int) $viewer->id);
        } elseif (is_string($rawAgentParam) && trim($rawAgentParam) !== '' && strtolower(trim($rawAgentParam)) !== 'all') {
            $trimmed = trim($rawAgentParam);
            if (ctype_digit($trimmed)) {
                $selectedAgent = $agents->firstWhere('id', (int) $trimmed);
            } else {
                $needle = mb_strtolower($trimmed);
                $selectedAgent = $agents->first(function (User $u) use ($needle) {
                    $name = mb_strtolower(trim((string) $u->name));
                    $first = explode(' ', $name)[0] ?? '';
                    $emailLocal = mb_strtolower(explode('@', (string) $u->email)[0] ?? '');

                    return $name === $needle || $first === $needle || $emailLocal === $needle || str_contains($name, $needle);
                });
            }
        }

        // Resolve period range (?from=&to=, backward-compatible ?logs_from=&logs_to=, or ?month=YYYY-MM).
        $selectedMonth = is_string($request->query('month')) && preg_match('/^\d{4}-\d{2}$/', $request->query('month'))
            ? $request->query('month')
            : null;

        $parseDate = static function ($raw): ?Carbon {
            if (!is_string($raw) || trim($raw) === '') {
                return null;
            }
            try {
                return Carbon::parse($raw, AgentShiftLog::SHIFT_TIMEZONE)->startOfDay();
            } catch (\Throwable) {
                return null;
            }
        };

        $periodFrom = $parseDate($request->query('from')) ?? $parseDate($request->query('logs_from'));
        $periodTo = $parseDate($request->query('to')) ?? $parseDate($request->query('logs_to'));
        $hasExplicitFilter = $request->filled('from') || $request->filled('to') || $request->filled('logs_from') || $request->filled('logs_to') || $selectedMonth !== null || $selectedAgent !== null;

        if (!$periodFrom && !$periodTo) {
            if ($selectedMonth) {
                $monthStart = Carbon::createFromFormat('Y-m-d', $selectedMonth . '-01', AgentShiftLog::SHIFT_TIMEZONE)->startOfMonth()->startOfDay();
                $periodFrom = $monthStart->copy();
                $periodTo = ($selectedMonth === $qatarNow->format('Y-m'))
                    ? $qatarNow->copy()->startOfDay()
                    : $monthStart->copy()->endOfMonth()->startOfDay();
            } else {
                $periodFrom = $qatarNow->copy()->startOfMonth()->startOfDay();
                $periodTo = $qatarNow->copy()->startOfDay();
            }
        } elseif ($periodFrom && !$periodTo) {
            $periodTo = $periodFrom->copy()->max($qatarNow->copy()->startOfDay());
        } elseif (!$periodFrom && $periodTo) {
            $periodFrom = $periodTo->copy()->startOfMonth()->startOfDay();
        }

        if ($periodFrom->gt($periodTo)) {
            [$periodFrom, $periodTo] = [$periodTo, $periodFrom];
        }

        // Safety cap to prevent accidental multi-year memory blowups (max 366 days).
        if ($periodFrom->diffInDays($periodTo) > 365) {
            $periodFrom = $periodTo->copy()->subDays(365);
        }

        $logsFrom = $periodFrom->copy();
        $logsTo = $periodTo->copy();

        $targetAgents = $selectedAgent ? collect([$selectedAgent]) : $agents;
        $targetAgentIds = $targetAgents->pluck('id')->map(fn ($id) => (int) $id)->values();

        // Fetch shift logs & exact Qatar-day bookings for the selected agent(s) & date range.
        $periodShiftLogs = $targetAgentIds->isEmpty()
            ? collect()
            : AgentShiftLog::with('agent')
                ->whereIn('user_id', $targetAgentIds)
                ->whereDate('date', '>=', $periodFrom->toDateString())
                ->whereDate('date', '<=', $periodTo->toDateString())
                ->orderBy('check_in_time')
                ->orderBy('id')
                ->get();

        $shiftLogsByAgentDate = $periodShiftLogs->groupBy(
            fn (AgentShiftLog $log) => (int) $log->user_id . '|' . $log->date->format('Y-m-d')
        );

        $periodAppointments = $targetAgentIds->isEmpty()
            ? collect()
            : AgentBookingQuotaCalculator::fetchForRange(
                $targetAgentIds,
                $periodFrom->toDateString(),
                $periodTo->toDateString()
            );

        $appointmentsByAgentDate = [];
        foreach ($periodAppointments as $appt) {
            $agentId = (int) $appt->booking_agent_id;
            $createdQatar = AgentBookingQuotaCalculator::createdAtQatar($appt);
            if (!$agentId || !$createdQatar) {
                continue;
            }
            $dateKey = $agentId . '|' . $createdQatar->format('Y-m-d');
            $appointmentsByAgentDate[$dateKey][] = $appt;
        }

        $dailyTarget = KpiAgentTargetReport::DAILY_TARGET_PER_SHIFT; // 13
        $branchLabels = [
            'old_airport' => 'Old Airport',
            'wakrah' => 'Al Wakrah',
        ];

        $datesDesc = collect(iterator_to_array(CarbonPeriod::create($periodFrom, $periodTo)))
            ->reverse()
            ->values();

        $dailyLedgerRows = [];
        $totalBookings = 0;
        $totalWorkedMinutes = 0;
        $daysHitTarget = 0;
        $totalAgentDays = $datesDesc->count() * $targetAgents->count();

        foreach ($datesDesc as $dayCarbon) {
            $dateStr = $dayCarbon->format('Y-m-d');
            $isToday = ($dateStr === $todayQatarStr);

            foreach ($targetAgents as $agent) {
                $key = $agent->id . '|' . $dateStr;
                $dayAppts = collect($appointmentsByAgentDate[$key] ?? [])->sortBy(
                    fn (Appointment $a) => AgentBookingQuotaCalculator::createdAtQatar($a)?->getTimestamp() ?? 0
                )->values();

                $bookingsCount = $dayAppts->count();
                $pendingTimeCount = $dayAppts->filter(fn (Appointment $a) => AgentBookingQuotaCalculator::isPendingTime($a))->count();
                $totalBookings += $bookingsCount;
                if ($bookingsCount >= $dailyTarget) {
                    $daysHitTarget++;
                }

                $bookingsDetail = $dayAppts->map(function (Appointment $a) use ($branchLabels) {
                    $createdQatar = AgentBookingQuotaCalculator::createdAtQatar($a);
                    $normBranch = Customer::normalizeBranch($a->branch) ?? (string) $a->branch;
                    $isPending = AgentBookingQuotaCalculator::isPendingTime($a);
                    $apptLabel = $a->booking_date
                        ? Carbon::parse($a->booking_date)->format('d M') . ($isPending ? ' · Pending time' : ($a->start_time ? ' · ' . Carbon::parse($a->start_time)->format('g:i A') : ''))
                        : ($a->appointment_datetime ? Carbon::parse($a->appointment_datetime)->format('d M · g:i A') : '—');

                    return [
                        'id' => $a->id,
                        'customer_name' => $a->customer_name ?: 'Walk-in',
                        'phone' => $a->phone ?: '',
                        'service_name' => $a->decide_in_salon ? 'Decide in Salon' : ($a->service_name ?: 'Service'),
                        'branch_label' => $branchLabels[$normBranch] ?? ($normBranch ?: '—'),
                        'appt_label' => $apptLabel,
                        'created_label' => $createdQatar ? $createdQatar->format('g:i A') : '—',
                        'status' => ucfirst(str_replace('_', ' ', (string) ($a->status ?: 'pending'))),
                        'is_pending_time' => $isPending,
                    ];
                })->all();

                $dayShiftLogs = $shiftLogsByAgentDate->get($key, collect());

                if ($dayShiftLogs->isEmpty()) {
                    $dailyLedgerRows[] = [
                        'row_key' => "d-{$dateStr}-a-{$agent->id}-0",
                        'date' => $dateStr,
                        'date_label' => $dayCarbon->format('D, d M Y'),
                        'is_today' => $isToday,
                        'agent' => $agent,
                        'shift_log' => null,
                        'shift_label' => null,
                        'check_in_label' => null,
                        'check_out_label' => null,
                        'is_open_shift' => false,
                        'worked_minutes' => null,
                        'worked_label' => null,
                        'hours_status' => null,
                        'bookings_count' => $bookingsCount,
                        'pending_time_count' => $pendingTimeCount,
                        'daily_target' => $dailyTarget,
                        'bookings_list' => $bookingsDetail,
                        'is_secondary_shift' => false,
                    ];
                } else {
                    foreach ($dayShiftLogs->values() as $idx => $log) {
                        $workedMins = $log->workedMinutes();
                        if ($workedMins !== null) {
                            $totalWorkedMinutes += $workedMins;
                        }
                        $isSecondary = $idx > 0;
                        $dailyLedgerRows[] = [
                            'row_key' => "d-{$dateStr}-a-{$agent->id}-s-{$log->id}",
                            'date' => $dateStr,
                            'date_label' => $dayCarbon->format('D, d M Y'),
                            'is_today' => $isToday,
                            'agent' => $agent,
                            'shift_log' => $log,
                            'shift_label' => AgentShiftLog::SHIFTS[$log->shift] ?? ucfirst($log->shift),
                            'check_in_label' => $log->check_in_time ? Carbon::parse($log->check_in_time, AgentShiftLog::SHIFT_TIMEZONE)->format('g:i A') : null,
                            'check_out_label' => $log->check_out_time ? Carbon::parse($log->check_out_time, AgentShiftLog::SHIFT_TIMEZONE)->format('g:i A') : null,
                            'is_open_shift' => !empty($log->check_in_time) && empty($log->check_out_time),
                            'worked_minutes' => $workedMins,
                            'worked_label' => $log->workedHoursFormatted(),
                            'hours_status' => $log->hoursStatus(),
                            'bookings_count' => $isSecondary ? null : $bookingsCount,
                            'pending_time_count' => $isSecondary ? 0 : $pendingTimeCount,
                            'daily_target' => $dailyTarget,
                            'bookings_list' => $isSecondary ? [] : $bookingsDetail,
                            'is_secondary_shift' => $isSecondary,
                        ];
                    }
                }
            }
        }

        $periodTarget = $dailyTarget * max(0, $totalAgentDays);
        $ledgerSummary = [
            'days_count' => $datesDesc->count(),
            'agent_count' => $targetAgents->count(),
            'total_agent_days' => $totalAgentDays,
            'total_bookings' => $totalBookings,
            'period_target' => $periodTarget,
            'attainment_pct' => $periodTarget > 0 ? round(($totalBookings / $periodTarget) * 100, 1) : 0.0,
            'avg_bookings_per_day' => $totalAgentDays > 0 ? round($totalBookings / $totalAgentDays, 1) : 0.0,
            'days_hit_target' => $daysHitTarget,
            'total_worked_minutes' => $totalWorkedMinutes,
            'total_worked_label' => $totalWorkedMinutes > 0
                ? AgentShiftLog::formatDurationMinutes($totalWorkedMinutes)
                : '0h',
        ];

        // Active open shift today for 1-Click Check-In / Check-Out Bar
        $punchAgent = null;
        if ($viewer && $viewer->role === 'agent') {
            $punchAgent = $agents->firstWhere('id', (int) $viewer->id) ?? $viewer;
        } elseif ($selectedAgent) {
            $punchAgent = $selectedAgent;
        }

        $activeOpenShift = $punchAgent
            ? AgentShiftLog::query()
                ->where('user_id', $punchAgent->id)
                ->whereDate('date', $todayQatarStr)
                ->whereNull('check_out_time')
                ->latest('id')
                ->first()
            : null;

        $todayOpenShiftsByAgent = AgentShiftLog::query()
            ->whereDate('date', $todayQatarStr)
            ->whereNull('check_out_time')
            ->get()
            ->keyBy('user_id');

        $defaultShiftChoice = ((int) $qatarNow->format('H') < 14) ? 'morning' : 'evening';

        $agentScorecards = KpiAgentTargetReport::liveAgentScorecards($selectedMonth);
        if ($selectedAgent) {
            $agentScorecards = array_values(array_filter(
                $agentScorecards,
                fn (array $card) => (int) ($card['id'] ?? 0) === (int) $selectedAgent->id
            ));
        }

        return view('kpi.agents.index', compact(
            'reports',
            'logsFrom',
            'logsTo',
            'agents',
            'selectedAgent',
            'selectedMonth',
            'hasExplicitFilter',
            'dailyLedgerRows',
            'ledgerSummary',
            'punchAgent',
            'activeOpenShift',
            'todayOpenShiftsByAgent',
            'defaultShiftChoice',
            'qatarNow',
            'agentScorecards',
            'activeTab'
        ));
    }

    public function store(Request $request)
    {
        abort_unless($request->user()?->isAdmin(), 403);

        $validated = $request->validate([
            'date_from' => 'required|date',
            'date_to' => 'required|date|after_or_equal:date_from',
        ]);

        $report = KpiAgentTargetReport::create([
            'date_from' => $validated['date_from'],
            'date_to' => $validated['date_to'],
            'created_by' => auth()->id(),
        ]);

        return redirect()->route('kpi.agents.show', $report)->with('success', 'Agents target report generated from shift logs.');
    }

    public function show(KpiAgentTargetReport $report)
    {
        return view('kpi.agents.show', compact('report'));
    }

    public function destroy(Request $request, KpiAgentTargetReport $report)
    {
        abort_unless($request->user()?->isAdmin(), 403);

        $report->delete();

        return redirect()->route('kpi.agents.index', ['tab' => 'reports'])->with('success', 'Report deleted.');
    }
}
