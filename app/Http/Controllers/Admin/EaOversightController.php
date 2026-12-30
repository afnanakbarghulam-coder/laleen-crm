<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\EaManagementMessage;
use App\Models\EaManagementThread;
use App\Models\TelegramConfig;
use App\Models\User;
use App\Services\Ea\EaManagementChatService;
use App\Services\Ea\EaManagementTriggerService;
use App\Services\Ea\GeminiLiveVoiceService;
use App\Services\OpsAuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Strictly Admin-Only Controller for:
 *  1. Owner Team Oversight (`AI Chief of Staff -> Team Oversight`) — view live staff threads,
 *     jump in directly as Owner, mark resolved, or manually fire proactive trigger sweeps.
 *  2. Admin-Only Role Simulator (Test Mode) — impersonate any active DB staff member across
 *     6 one-click scenarios in isolated `is_test = true` threads with live DB verification &
 *     dry-run Telegram escalation previews.
 */
class EaOversightController extends Controller
{
    public function ownerReply(Request $request, EaManagementThread $thread): JsonResponse|RedirectResponse
    {
        $this->ensureAdmin($request);

        $validated = $request->validate([
            'body' => ['required', 'string', 'min:1', 'max:2500'],
            'resolve_after' => ['nullable', 'boolean'],
        ]);

        $now = now(OpsAuditService::TIMEZONE);
        $owner = $request->user();

        $msg = EaManagementMessage::create([
            'thread_id' => $thread->id,
            'sender_type' => EaManagementMessage::SENDER_OWNER,
            'sender_user_id' => $owner->id,
            'body' => trim((string) $validated['body']),
            'metadata' => [
                'sent_at_ast' => $now->format('H:i') . ' AST',
                'owner_intervention' => true,
            ],
        ]);

        if ($request->boolean('resolve_after')) {
            $thread->forceFill(['status' => EaManagementThread::STATUS_RESOLVED])->save();
        } else {
            $thread->touch();
        }

        $callerLabel = GeminiLiveVoiceService::resolveCallerIdentity($owner)['speaker_label'];

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'thread' => [
                    'id' => $thread->id,
                    'status' => $thread->status,
                    'status_label' => $thread->statusLabel(),
                ],
                'message' => [
                    'id' => $msg->id,
                    'sender_type' => $msg->sender_type,
                    'sender_label' => $callerLabel,
                    'body' => $msg->body,
                    'time_ast' => $now->format('H:i') . ' AST',
                ],
            ]);
        }

        return redirect()
            ->route('command-center.index', ['tab' => 'oversight', 'view' => 'live', 'thread' => $thread->id])
            ->with('success', 'Owner message posted to thread.');
    }

    public function markResolved(Request $request, EaManagementThread $thread): JsonResponse|RedirectResponse
    {
        $this->ensureAdmin($request);

        $now = now(OpsAuditService::TIMEZONE);
        $thread->forceFill([
            'status' => EaManagementThread::STATUS_RESOLVED,
        ])->save();

        $callerLabel = GeminiLiveVoiceService::resolveCallerIdentity($request->user())['speaker_label'];

        EaManagementMessage::create([
            'thread_id' => $thread->id,
            'sender_type' => EaManagementMessage::SENDER_OWNER,
            'sender_user_id' => $request->user()->id,
            'body' => "Marked resolved by {$callerLabel}.",
            'metadata' => [
                'sent_at_ast' => $now->format('H:i') . ' AST',
                'marked_resolved_by_owner' => true,
            ],
        ]);

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'thread' => [
                    'id' => $thread->id,
                    'status' => $thread->status,
                    'status_label' => $thread->statusLabel(),
                ],
            ]);
        }

        return redirect()
            ->route('command-center.index', array_filter([
                'tab' => 'oversight',
                'view' => $thread->is_test ? 'simulator' : 'live',
                'thread' => $thread->is_test ? null : $thread->id,
                'sim_thread' => $thread->is_test ? $thread->id : null,
            ]))
            ->with('success', 'Thread marked resolved.');
    }

    /**
     * Permanently delete an EA Management Inbox / Escalation thread and all of its messages
     * (strictly Admin-only: Owners Afnan & Sundus). Removes the thread immediately from both
     * Admin Oversight and the assigned staff member's EA Inbox.
     */
    public function destroy(Request $request, EaManagementThread $thread): JsonResponse|RedirectResponse
    {
        $this->ensureAdmin($request);

        $threadId = (int) $thread->id;
        $isTest = (bool) $thread->is_test;
        $staffName = $thread->staffUser?->name ?? 'Staff';

        DB::transaction(function () use ($thread): void {
            $thread->messages()->delete();
            $thread->delete();
        });

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'deleted_thread_id' => $threadId,
                'message' => 'Thread permanently deleted.',
            ]);
        }

        $view = strtolower(trim((string) $request->input('view', $isTest ? 'simulator' : 'live')));
        if (! in_array($view, ['live', 'escalations', 'simulator'], true)) {
            $view = $isTest ? 'simulator' : 'live';
        }
        $status = strtolower(trim((string) $request->input('status', '')));
        $staffId = (int) $request->input('staff_id', 0);

        return redirect()
            ->route('command-center.index', array_filter([
                'tab' => 'oversight',
                'view' => $view,
                'status' => $status !== '' && $status !== 'all' ? $status : null,
                'staff_id' => $staffId > 0 ? $staffId : null,
            ]))
            ->with('success', "Permanently deleted thread #{$threadId} ({$staffName}) from Oversight and EA Inbox.");
    }

    /**
     * Admin-only ON/OFF toggle for Autonomous EA KPI & Non-KPI Operational Ownership follow-ups.
     */
    public function toggleAutonomousFollowups(Request $request): JsonResponse|RedirectResponse
    {
        $this->ensureAdmin($request);

        $config = TelegramConfig::current();
        $nextState = $request->has('enabled')
            ? $request->boolean('enabled')
            : ! TelegramConfig::isAutonomousFollowupEnabled();

        if (Schema::hasColumn('telegram_config', 'autonomous_followup_enabled')) {
            $config->autonomous_followup_enabled = $nextState;
            $config->save();
        }

        $statusLabel = $nextState ? 'Autonomous EA Follow-Ups enabled.' : 'Autonomous EA Follow-Ups paused.';

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'enabled' => $nextState,
                'label' => $nextState ? 'ON' : 'Paused',
                'message' => $statusLabel,
            ]);
        }

        $returnTab = strtolower(trim((string) $request->input('return_tab', 'oversight')));
        if (! in_array($returnTab, ['oversight', 'bot', 'chat'], true)) {
            $returnTab = 'oversight';
        }

        return redirect()
            ->route('command-center.index', array_filter([
                'tab' => $returnTab,
                'view' => $returnTab === 'oversight' ? (string) $request->input('view', 'live') : null,
                'status' => $returnTab === 'oversight' && $request->filled('status') ? (string) $request->input('status') : null,
                'staff_id' => $returnTab === 'oversight' && (int) $request->input('staff_id', 0) > 0 ? (int) $request->input('staff_id') : null,
            ]))
            ->with('success', $statusLabel);
    }

    public function runTrigger(
        Request $request,
        string $action,
        EaManagementTriggerService $triggerService
    ): RedirectResponse {
        $this->ensureAdmin($request);

        $summary = match (strtolower(trim($action))) {
            'morning-brief' => (function () use ($triggerService): string {
                $r = $triggerService->runMorningShiftBriefs();

                return "Morning Shift Briefs sent: {$r['created']} created ({$r['skipped_duplicate']} already sent today).";
            })(),
            'midday-sla' => (function () use ($triggerService): string {
                $r = $triggerService->runMiddaySlaAudit();

                return "Midday SLA Audit completed: {$r['pos_audit_created']} POS, {$r['lead_backlog_created']} Lead Backlog, {$r['ops_task_created']} Ops Task threads opened.";
            })(),
            'escalation-sweep' => (function () use ($triggerService): string {
                $r = $triggerService->runEscalationSweep();

                return "Escalation Sweep completed: {$r['escalated']} thread(s) escalated ({$r['telegram_sent']} Owner DM alert sent).";
            })(),
            default => abort(404),
        };

        return redirect()
            ->route('command-center.index', ['tab' => 'oversight', 'view' => 'live'])
            ->with('success', $summary);
    }

    public function launchSimulator(Request $request, EaManagementChatService $chatService): RedirectResponse|JsonResponse
    {
        $this->ensureAdmin($request);

        $validated = $request->validate([
            'staff_user_id' => ['required', 'integer', 'exists:users,id'],
            'scenario' => ['required', 'string', 'in:' . implode(',', array_keys(EaManagementChatService::SIMULATOR_SCENARIOS))],
        ]);

        $targetStaff = User::findOrFail((int) $validated['staff_user_id']);
        $thread = $chatService->launchSimulatorScenario($targetStaff, (string) $validated['scenario']);

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'thread_id' => $thread->id,
                'redirect_url' => route('command-center.index', [
                    'tab' => 'oversight',
                    'view' => 'simulator',
                    'sim_thread' => $thread->id,
                    'sim_staff' => $targetStaff->id,
                ]),
            ]);
        }

        return redirect()
            ->route('command-center.index', [
                'tab' => 'oversight',
                'view' => 'simulator',
                'sim_thread' => $thread->id,
                'sim_staff' => $targetStaff->id,
            ])
            ->with('success', "Launched Test Mode scenario for {$targetStaff->name}.");
    }

    public function simulatorReply(
        Request $request,
        EaManagementThread $thread,
        EaManagementChatService $chatService
    ): JsonResponse|RedirectResponse {
        $this->ensureAdmin($request);

        abort_unless((bool) $thread->is_test, 422, 'Simulator replies are only permitted on Test Mode threads.');

        $validated = $request->validate([
            'body' => ['required', 'string', 'min:1', 'max:2500'],
            'send_real_telegram' => ['nullable', 'boolean'],
        ]);

        $targetStaff = $thread->staffUser()->firstOrFail();

        $res = $chatService->handleStaffReply(
            thread: $thread,
            staffUser: $targetStaff,
            replyBody: (string) $validated['body'],
            sendRealTestTelegram: $request->boolean('send_real_telegram')
        );

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'thread' => [
                    'id' => $res['thread']->id,
                    'status' => $res['thread']->status,
                    'status_label' => $res['thread']->statusLabel(),
                    'escalated_at' => $res['thread']->escalated_at?->toIso8601String(),
                    'escalation_reason' => $res['thread']->escalation_reason,
                ],
                'staff_message' => [
                    'id' => $res['staff_message']->id,
                    'sender_type' => $res['staff_message']->sender_type,
                    'sender_label' => $targetStaff->name . ' (Simulated)',
                    'body' => $res['staff_message']->body,
                    'time_ast' => $res['staff_message']->metadata['sent_at_ast'] ?? '',
                ],
                'ea_message' => [
                    'id' => $res['ea_message']->id,
                    'sender_type' => $res['ea_message']->sender_type,
                    'sender_label' => 'Laleen EA',
                    'body' => $res['ea_message']->body,
                    'time_ast' => $res['ea_message']->metadata['sent_at_ast'] ?? '',
                    'guardrail_triggered' => $res['ea_message']->metadata['guardrail_triggered'] ?? null,
                    'model_used' => $res['ea_message']->metadata['model_used'] ?? null,
                ],
                'inspector' => [
                    'role_scope' => $res['telemetry']['scope_boundary'] ?? '',
                    'db_verification' => $res['db_verification'],
                    'telegram_preview' => $res['telegram_preview'],
                    'thread_status' => $res['thread']->status,
                    'thread_status_label' => $res['thread']->statusLabel(),
                    'escalation_reason' => $res['thread']->escalation_reason,
                ],
            ]);
        }

        return redirect()
            ->route('command-center.index', [
                'tab' => 'oversight',
                'view' => 'simulator',
                'sim_thread' => $thread->id,
                'sim_staff' => $targetStaff->id,
            ]);
    }

    public function resetSimulatorThread(
        Request $request,
        EaManagementThread $thread,
        EaManagementChatService $chatService
    ): RedirectResponse {
        $this->ensureAdmin($request);
        abort_unless((bool) $thread->is_test, 422, 'Only Test Mode threads can be reset.');

        $targetStaff = $thread->staffUser()->firstOrFail();
        $firstMeta = $thread->messages()->orderBy('id')->first()?->metadata ?? [];
        $scenarioKey = (string) ($firstMeta['scenario_key'] ?? $thread->category ?? 'morning_brief');
        if (! array_key_exists($scenarioKey, EaManagementChatService::SIMULATOR_SCENARIOS)) {
            $scenarioKey = 'morning_brief';
        }

        $thread->delete();
        $freshThread = $chatService->launchSimulatorScenario($targetStaff, $scenarioKey);

        return redirect()
            ->route('command-center.index', [
                'tab' => 'oversight',
                'view' => 'simulator',
                'sim_thread' => $freshThread->id,
                'sim_staff' => $targetStaff->id,
            ])
            ->with('success', 'Scenario reset cleanly.');
    }

    public function clearAllTestThreads(Request $request): RedirectResponse|JsonResponse
    {
        $this->ensureAdmin($request);

        $deleted = EaManagementThread::query()->testMode()->delete();

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'deleted_count' => $deleted,
            ]);
        }

        return redirect()
            ->route('command-center.index', ['tab' => 'oversight', 'view' => 'simulator'])
            ->with('success', "Cleared {$deleted} Test Mode thread(s).");
    }

    protected function ensureAdmin(Request $request): void
    {
        abort_unless(
            $request->user()?->isAdmin(),
            403,
            'Admin access required.'
        );
    }
}
