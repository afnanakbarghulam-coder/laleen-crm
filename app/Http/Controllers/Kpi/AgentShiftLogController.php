<?php

namespace App\Http\Controllers\Kpi;

use App\Http\Controllers\Controller;
use App\Models\AgentShiftLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class AgentShiftLogController extends Controller
{
    private function canManageAllShifts(?User $user): bool
    {
        return (bool) ($user && ($user->isAdmin() || $user->isSalesCoordinator()));
    }

    /**
     * 1-Click Shift Check-In stamping live Asia/Qatar time.
     * Chat Agents may only check in for themselves; Admin & Sales Coordinator
     * may check in for any active Chat Agent. Blocks duplicate open shifts.
     */
    public function checkIn(Request $request)
    {
        $user = $request->user();
        $isManager = $this->canManageAllShifts($user);
        abort_unless($user && ($isManager || $user->hasRole('agent')), 403);

        if (!$isManager) {
            if ($request->filled('user_id') && (int) $request->input('user_id') !== (int) $user->id) {
                abort(403, 'Chat agents may only check in for their own account.');
            }
            $targetUserId = (int) $user->id;
        } else {
            $request->validate([
                'user_id' => [
                    'required',
                    'integer',
                    'exists:users,id',
                    function (string $attribute, mixed $value, \Closure $fail) {
                        $u = User::find((int) $value);
                        if (! $u || ! $u->hasRole('agent')) {
                            $fail('The selected user does not hold the Chat Agent role.');
                        }
                    },
                ],
            ], [
                'user_id.required' => 'Please select a Chat Agent to check in.',
            ]);
            $targetUserId = (int) $request->input('user_id');
        }

        $validated = $request->validate([
            'shift' => ['required', Rule::in(array_keys(AgentShiftLog::SHIFTS))],
        ]);

        $qatarNow = now(AgentShiftLog::SHIFT_TIMEZONE);
        $todayQatar = $qatarNow->toDateString();
        $nowTime = $qatarNow->format('H:i');

        $existingOpen = AgentShiftLog::query()
            ->where('user_id', $targetUserId)
            ->whereDate('date', $todayQatar)
            ->whereNull('check_out_time')
            ->first();

        if ($existingOpen) {
            $msg = 'An open shift is already active today. Please check out before checking in again.';
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => $msg], 422);
            }
            return redirect()->back()->withErrors(['shift' => $msg]);
        }

        $duplicateShift = AgentShiftLog::query()
            ->where('user_id', $targetUserId)
            ->whereDate('date', $todayQatar)
            ->where('shift', $validated['shift'])
            ->exists();

        if ($duplicateShift) {
            $shiftLabel = AgentShiftLog::SHIFTS[$validated['shift']] ?? ucfirst($validated['shift']);
            $msg = "{$shiftLabel} shift is already logged for today.";
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => $msg], 422);
            }
            return redirect()->back()->withErrors(['shift' => $msg]);
        }

        $log = AgentShiftLog::create([
            'user_id' => $targetUserId,
            'date' => $todayQatar,
            'shift' => $validated['shift'],
            'check_in_time' => $nowTime,
            'check_out_time' => null,
            'created_by' => $user->id,
        ]);

        $shiftLabel = AgentShiftLog::SHIFTS[$log->shift] ?? ucfirst($log->shift);
        $formattedTime = Carbon::parse($log->check_in_time, AgentShiftLog::SHIFT_TIMEZONE)->format('g:i A');
        $message = "Checked in for {$shiftLabel} shift at {$formattedTime} (Qatar time).";

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'log' => [
                    'id' => $log->id,
                    'user_id' => $log->user_id,
                    'date' => $log->date->format('Y-m-d'),
                    'shift' => $log->shift,
                    'shift_label' => $shiftLabel,
                    'check_in_time' => $log->check_in_time,
                    'check_in_label' => $formattedTime,
                    'check_in_iso' => $log->windowStart()->toIso8601String(),
                    'check_out_url' => route('kpi.agent-shift-logs.check-out', $log),
                ],
            ]);
        }

        return redirect()->back()->with('success', $message);
    }

    /**
     * 1-Click Shift Check-Out stamping live Asia/Qatar time and calculating worked hours.
     */
    public function checkOut(Request $request, AgentShiftLog $agentShiftLog)
    {
        $user = $request->user();
        $isManager = $this->canManageAllShifts($user);
        abort_unless($user && ($isManager || $user->hasRole('agent')), 403);

        if (!$isManager && (int) $agentShiftLog->user_id !== (int) $user->id) {
            abort(403, 'Chat agents may only check out their own shift.');
        }

        if (!empty($agentShiftLog->check_out_time)) {
            $msg = 'This shift is already checked out.';
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => $msg], 422);
            }
            return redirect()->back()->withErrors(['shift' => $msg]);
        }

        $qatarNow = now(AgentShiftLog::SHIFT_TIMEZONE);
        $checkOutTime = $qatarNow->format('H:i');

        $agentShiftLog->update([
            'check_out_time' => $checkOutTime,
        ]);
        $agentShiftLog->refresh();

        $workedMinutes = $agentShiftLog->workedMinutes() ?? 0;
        $workedLabel = $agentShiftLog->workedHoursFormatted() ?? '0m';
        $hoursStatus = $agentShiftLog->hoursStatus() ?? 'short';
        $formattedOut = Carbon::parse($agentShiftLog->check_out_time, AgentShiftLog::SHIFT_TIMEZONE)->format('g:i A');
        $message = "Checked out at {$formattedOut} ({$workedLabel} logged).";

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'log' => [
                    'id' => $agentShiftLog->id,
                    'check_out_time' => $agentShiftLog->check_out_time,
                    'check_out_label' => $formattedOut,
                    'worked_minutes' => $workedMinutes,
                    'worked_label' => $workedLabel,
                    'hours_status' => $hoursStatus,
                ],
            ]);
        }

        return redirect()->back()->with('success', $message);
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $isManager = $this->canManageAllShifts($user);
        abort_unless($user && ($isManager || $user->hasRole('agent')), 403);

        if (!$isManager) {
            $todayQatar = now(AgentShiftLog::SHIFT_TIMEZONE)->toDateString();

            if ($request->filled('user_id') && (int) $request->input('user_id') !== (int) $user->id) {
                abort(403, 'Chat agents may only check in for their own account.');
            }

            if ($request->filled('date')) {
                try {
                    $submittedDate = Carbon::parse($request->input('date'))->toDateString();
                } catch (\Throwable) {
                    $submittedDate = (string) $request->input('date');
                }

                if ($submittedDate !== $todayQatar) {
                    abort(403, 'Chat agents may only check in for today (Asia/Qatar).');
                }
            }

            $request->merge([
                'user_id' => $user->id,
                'date' => $todayQatar,
            ]);
        }

        $validated = $this->validated($request);

        AgentShiftLog::create($validated + ['created_by' => $user->id]);

        return redirect()->route('kpi.agents.index')->with('success', 'Shift sign-in logged.');
    }

    public function update(Request $request, AgentShiftLog $agentShiftLog)
    {
        abort_unless($this->canManageAllShifts($request->user()), 403);

        $agentShiftLog->update($this->validated($request, $agentShiftLog));

        return redirect()->route('kpi.agents.index')->with('success', 'Shift sign-in updated.');
    }

    public function destroy(Request $request, AgentShiftLog $agentShiftLog)
    {
        abort_unless($this->canManageAllShifts($request->user()), 403);

        $agentShiftLog->delete();

        return redirect()->route('kpi.agents.index')->with('success', 'Shift sign-in deleted.');
    }

    private function validated(Request $request, ?AgentShiftLog $agentShiftLog = null): array
    {
        return $request->validate([
            'date' => 'required|date',
            'user_id' => [
                'required',
                'integer',
                'exists:users,id',
                function (string $attribute, mixed $value, \Closure $fail) {
                    $u = User::find((int) $value);
                    if (! $u || ! $u->hasRole('agent')) {
                        $fail('The selected user does not hold the Chat Agent role.');
                    }
                },
                Rule::unique('agent_shift_logs', 'user_id')
                    ->where('date', $request->date)
                    ->where('shift', $request->shift)
                    ->ignore($agentShiftLog?->id),
            ],
            'shift' => ['required', Rule::in(array_keys(AgentShiftLog::SHIFTS))],
            'check_in_time' => 'required|date_format:H:i',
            'check_out_time' => 'nullable|date_format:H:i|after:check_in_time',
        ], [
            'user_id.unique' => 'This agent already has this shift logged for that date.',
            'check_out_time.after' => 'Check-out time must be after check-in time.',
        ]);
    }
}
