<?php

namespace App\Services\Ea;

use App\Models\Appointment;
use App\Models\EaManagementMessage;
use App\Models\EaManagementThread;
use App\Models\Lead;
use App\Models\OpsActionItem;
use App\Models\User;
use App\Services\OpsAuditService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Proactive Trigger Engine for the EA-Led Team Management & Accountability Inbox.
 *
 * Scheduled in `Asia/Qatar` timezone:
 *  - 09:30 AST: Morning Shift Briefs to every active non-admin staff member (resolved dynamically from DB).
 *  - 15:00 AST: Midday SLA Audit (POS 0 QAR checkouts, overdue/unassigned lead backlog, overdue Ops Tracker tasks).
 *  - Hourly (09:00–22:00 AST): Escalation Sweep (>2h unanswered or past `due_at` unresolved -> `escalated` + 3-line Telegram Owner DM).
 *
 * Deduplicates strictly per-day (never spams duplicate threads) and strictly ignores `is_test = true`
 * threads during all production sweeps.
 */
class EaManagementTriggerService
{
    public const UNANSWERED_ESCALATION_HOURS = 2;

    public function __construct(
        private readonly EaRosterAndKpiTelemetryService $rosterService,
        private readonly EaManagementChatService $chatService
    ) {
    }

    /**
     * 09:30 AST — Send each active non-admin operational staff member their exact live daily targets.
     *
     * @return array{created: int, skipped_duplicate: int, staff_checked: int, thread_ids: list<int>}
     */
    public function runMorningShiftBriefs(?Carbon $nowQatar = null): array
    {
        $now = ($nowQatar ? $nowQatar->copy()->timezone(OpsAuditService::TIMEZONE) : now(OpsAuditService::TIMEZONE));
        $managedUsers = $this->activeManagedStaffUsers($now);

        $created = 0;
        $skipped = 0;
        $threadIds = [];

        foreach ($managedUsers as $user) {
            if ($this->hasTodayProductionThread($user->id, EaManagementThread::CATEGORY_MORNING_BRIEF, null, $now)) {
                $skipped++;
                continue;
            }

            $dueAt = $now->copy()->setTime(11, 30);
            if ($dueAt->lte($now)) {
                $dueAt = $this->chatService->computeRealisticFutureDueAt($now, 2, false);
            }

            $telemetry = $this->chatService->buildRoleScopedTelemetry($user, $now);
            $title = 'Morning Shift Brief — ' . $now->format('D, j M');
            $body = $this->chatService->composeOpeningDirective(
                EaManagementThread::CATEGORY_MORNING_BRIEF,
                $user,
                $telemetry,
                $dueAt
            );

            $thread = $this->createProactiveThread(
                staffUser: $user,
                category: EaManagementThread::CATEGORY_MORNING_BRIEF,
                title: $title,
                priority: EaManagementThread::PRIORITY_NORMAL,
                dueAt: $dueAt,
                openingBody: $body,
                telemetry: $telemetry,
                nowQatar: $now
            );

            $created++;
            $threadIds[] = (int) $thread->id;
        }

        return [
            'created' => $created,
            'skipped_duplicate' => $skipped,
            'staff_checked' => $managedUsers->count(),
            'thread_ids' => $threadIds,
        ];
    }

    /**
     * 15:00 AST — Midday SLA Audit across POS Checkouts, Lead Backlog, and Overdue Ops Tasks.
     *
     * @return array{
     *   pos_audit_created: int,
     *   lead_backlog_created: int,
     *   ops_task_created: int,
     *   skipped_duplicate: int,
     *   thread_ids: list<int>
     * }
     */
    public function runMiddaySlaAudit(?Carbon $nowQatar = null): array
    {
        $now = ($nowQatar ? $nowQatar->copy()->timezone(OpsAuditService::TIMEZONE) : now(OpsAuditService::TIMEZONE));
        $todayStart = $now->copy()->startOfDay();
        $todayStr = $todayStart->toDateString();

        $posCreated = 0;
        $leadCreated = 0;
        $opsCreated = 0;
        $skipped = 0;
        $threadIds = [];

        $roster = $this->rosterService->activeRoster($now);
        $usersById = User::whereIn('id', array_column($roster['crm_users'], 'user_id'))->get()->keyBy('id');

        // ---------------------------------------------------------------------
        // 1. POS Checkout Breach: Active today bookings with 0 QAR paid logged
        // ---------------------------------------------------------------------
        if (Schema::hasTable('appointments')) {
            $todayAppts = Appointment::query()
                ->where(function ($q) use ($todayStr) {
                    $q->whereDate('booking_date', $todayStr)
                        ->orWhereDate('appointment_datetime', $todayStr);
                })
                ->whereNotIn('status', ['cancelled', 'no_show'])
                ->get(['branch', 'status', 'price', 'paid_at']);

            $branchStats = [
                'old_airport' => ['bookings' => 0, 'paid_qar' => 0.0, 'paid_count' => 0, 'booked_qar' => 0.0],
                'al_wakrah' => ['bookings' => 0, 'paid_qar' => 0.0, 'paid_count' => 0, 'booked_qar' => 0.0],
            ];

            foreach ($todayAppts as $ap) {
                $bKey = str_contains(strtolower((string) $ap->branch), 'wakrah') ? 'al_wakrah' : 'old_airport';
                $price = round(max(0.0, (float) ($ap->price ?? 0)), 2);
                $branchStats[$bKey]['bookings']++;
                $branchStats[$bKey]['booked_qar'] += $price;
                if ($ap->paid_at !== null || in_array(strtolower((string) $ap->status), ['paid', 'completed'], true)) {
                    $branchStats[$bKey]['paid_count']++;
                    $branchStats[$bKey]['paid_qar'] += $price;
                }
            }

            foreach (['old_airport', 'al_wakrah'] as $bKey) {
                if ($branchStats[$bKey]['bookings'] <= 0 || $branchStats[$bKey]['paid_qar'] > 0) {
                    continue;
                }

                $managerUser = $this->findActiveBranchManagerUser($roster['crm_users'], $usersById, $bKey);
                if (! $managerUser) {
                    continue;
                }

                if ($this->hasTodayProductionThread($managerUser->id, EaManagementThread::CATEGORY_POS_AUDIT, null, $now)) {
                    $skipped++;
                    continue;
                }

                $dueAt = $now->copy()->setTime(18, 0);
                if ($dueAt->lte($now)) {
                    $dueAt = $this->chatService->computeRealisticFutureDueAt($now, 2, true);
                }

                $bLabel = $bKey === 'al_wakrah' ? 'Al Wakrah' : 'Old Airport';
                $telemetry = $this->chatService->buildRoleScopedTelemetry($managerUser, $now);
                $body = $this->chatService->composeOpeningDirective(
                    EaManagementThread::CATEGORY_POS_AUDIT,
                    $managerUser,
                    $telemetry,
                    $dueAt
                );

                $thread = $this->createProactiveThread(
                    staffUser: $managerUser,
                    category: EaManagementThread::CATEGORY_POS_AUDIT,
                    title: "{$bLabel} POS Checkout Gap — 0 QAR Logged ({$branchStats[$bKey]['bookings']} Bookings)",
                    priority: EaManagementThread::PRIORITY_HIGH,
                    dueAt: $dueAt,
                    openingBody: $body,
                    telemetry: $telemetry,
                    nowQatar: $now
                );

                $posCreated++;
                $threadIds[] = (int) $thread->id;
            }
        }

        // ---------------------------------------------------------------------
        // 2. Chat Agent Lead Backlog: Overdue follow-ups OR unassigned SLA breach
        // ---------------------------------------------------------------------
        if (Schema::hasTable('leads')) {
            $unassignedBreachingCount = Lead::query()
                ->whereNull('assigned_agent_id')
                ->open()
                ->where(function ($q) use ($todayStr, $now) {
                    $q->whereDate('next_followup_date', '<=', $todayStr)
                        ->orWhere('created_at', '<=', $now->copy()->subHours(2));
                })
                ->count();

            $activeAgents = collect($roster['crm_users'])
                ->filter(fn (array $u) => in_array('agent', $u['roles'], true))
                ->map(fn (array $u) => $usersById->get($u['user_id']))
                ->filter()
                ->values();

            foreach ($activeAgents as $agentUser) {
                $overdueForAgent = Lead::query()
                    ->where('assigned_agent_id', $agentUser->id)
                    ->overdue($todayStart)
                    ->count();

                if ($overdueForAgent <= 0 && $unassignedBreachingCount <= 0) {
                    continue;
                }

                if ($this->hasTodayProductionThread($agentUser->id, EaManagementThread::CATEGORY_LEAD_BACKLOG, null, $now)) {
                    $skipped++;
                    continue;
                }

                $dueAt = $now->copy()->setTime(17, 30);
                if ($dueAt->lte($now)) {
                    $dueAt = $this->chatService->computeRealisticFutureDueAt($now, 2, true);
                }

                $telemetry = $this->chatService->buildRoleScopedTelemetry($agentUser, $now);
                $body = $this->chatService->composeOpeningDirective(
                    EaManagementThread::CATEGORY_LEAD_BACKLOG,
                    $agentUser,
                    $telemetry,
                    $dueAt
                );

                $title = $overdueForAgent > 0
                    ? "Lead Backlog Alert — {$overdueForAgent} Overdue Follow-Up(s)"
                    : "Unassigned Lead SLA Alert — {$unassignedBreachingCount} Waiting";

                $thread = $this->createProactiveThread(
                    staffUser: $agentUser,
                    category: EaManagementThread::CATEGORY_LEAD_BACKLOG,
                    title: $title,
                    priority: EaManagementThread::PRIORITY_HIGH,
                    dueAt: $dueAt,
                    openingBody: $body,
                    telemetry: $telemetry,
                    nowQatar: $now
                );

                $leadCreated++;
                $threadIds[] = (int) $thread->id;
            }
        }

        // ---------------------------------------------------------------------
        // 3. Overdue Ops Tracker Tasks
        // ---------------------------------------------------------------------
        if (Schema::hasTable('ops_action_items')) {
            $openOps = OpsActionItem::query()
                ->where('is_completed', false)
                ->executionOrder()
                ->get();

            foreach ($openOps as $task) {
                if ($task->effectiveDueAt()->gt($now)) {
                    continue;
                }

                $assigneeUser = $this->resolveOpsTaskOwnerUser($task, $roster['crm_users'], $usersById);
                if (! $assigneeUser || $assigneeUser->isAdmin()) {
                    continue;
                }

                if ($this->hasTodayProductionThread($assigneeUser->id, EaManagementThread::CATEGORY_OPS_TASK, (int) $task->id, $now)) {
                    $skipped++;
                    continue;
                }

                $dueAt = $this->chatService->computeRealisticFutureDueAt($now, 2, true);
                $telemetry = $this->chatService->buildRoleScopedTelemetry($assigneeUser, $now);
                $body = $this->chatService->composeOpeningDirective(
                    EaManagementThread::CATEGORY_OPS_TASK,
                    $assigneeUser,
                    $telemetry,
                    $dueAt,
                    (int) $task->id
                );

                $thread = $this->createProactiveThread(
                    staffUser: $assigneeUser,
                    category: EaManagementThread::CATEGORY_OPS_TASK,
                    title: Str::limit("Overdue Ops Task #{$task->id}: {$task->title}", 195, ''),
                    priority: ($task->priority === 'urgent') ? EaManagementThread::PRIORITY_CRITICAL : EaManagementThread::PRIORITY_HIGH,
                    dueAt: $dueAt,
                    openingBody: $body,
                    telemetry: $telemetry,
                    nowQatar: $now,
                    relatedTaskId: (int) $task->id
                );

                $opsCreated++;
                $threadIds[] = (int) $thread->id;
            }
        }

        return [
            'pos_audit_created' => $posCreated,
            'lead_backlog_created' => $leadCreated,
            'ops_task_created' => $opsCreated,
            'skipped_duplicate' => $skipped,
            'thread_ids' => $threadIds,
        ];
    }

    /**
     * Hourly (09:00–22:00 AST) Escalation Sweep.
     * Strictly ignores `is_test = true` threads!
     * Escalates any production `action_required` thread with:
     *   - No staff reply for > 2 hours past `last_ea_message_at`, OR
     *   - Past `due_at` unresolved.
     *
     * @return array{checked: int, escalated: int, telegram_sent: int, escalated_thread_ids: list<int>}
     */
    public function runEscalationSweep(?Carbon $nowQatar = null): array
    {
        $now = ($nowQatar ? $nowQatar->copy()->timezone(OpsAuditService::TIMEZONE) : now(OpsAuditService::TIMEZONE));
        $silenceCutoff = $now->copy()->subHours(self::UNANSWERED_ESCALATION_HOURS);

        $candidates = EaManagementThread::query()
            ->production()
            ->actionRequired()
            ->with('staffUser')
            ->get();

        $escalated = 0;
        $telegramSent = 0;
        $escalatedIds = [];

        foreach ($candidates as $thread) {
            if (! $thread->staffUser) {
                continue;
            }

            $noReplyOver2h = $thread->last_ea_message_at !== null
                && $thread->last_ea_message_at->lte($silenceCutoff)
                && ($thread->last_staff_reply_at === null || $thread->last_staff_reply_at->lt($thread->last_ea_message_at));

            $pastDueUnresolved = $thread->due_at !== null && $thread->due_at->lt($now);

            if (! $noReplyOver2h && ! $pastDueUnresolved) {
                continue;
            }

            $reason = $pastDueUnresolved && $noReplyOver2h
                ? 'Past due (' . $thread->dueLabelAst() . ') with no staff reply for >2h.'
                : ($pastDueUnresolved
                    ? 'Passed deadline (' . $thread->dueLabelAst() . ') still unresolved.'
                    : 'No staff reply for >2 hours since EA check-in.');

            $thread->forceFill([
                'status' => EaManagementThread::STATUS_ESCALATED,
                'escalated_at' => $now,
                'escalation_reason' => $reason,
            ])->save();

            $tgResult = $this->chatService->dispatchOrPreviewEscalation(
                thread: $thread,
                staffUser: $thread->staffUser,
                reason: $reason,
                sendRealTestTelegram: false
            );

            EaManagementMessage::create([
                'thread_id' => $thread->id,
                'sender_type' => EaManagementMessage::SENDER_EA,
                'sender_user_id' => null,
                'body' => "This thread has been escalated to Afnan ({$reason}). Please respond immediately with your exact blocker and close time.",
                'metadata' => [
                    'guardrail_triggered' => 'scheduled_escalation_sweep',
                    'escalation_triggered' => true,
                    'telegram_escalation_preview' => $tgResult,
                    'sent_at_ast' => $now->format('H:i') . ' AST',
                ],
            ]);

            $thread->forceFill(['last_ea_message_at' => $now])->save();

            $escalated++;
            if (! empty($tgResult['sent'])) {
                $telegramSent++;
            }
            $escalatedIds[] = (int) $thread->id;
        }

        return [
            'checked' => $candidates->count(),
            'escalated' => $escalated,
            'telegram_sent' => $telegramSent,
            'escalated_thread_ids' => $escalatedIds,
        ];
    }

    /**
     * Active non-admin managed staff users resolved dynamically from the CRM DB.
     *
     * @return Collection<int, User>
     */
    public function activeManagedStaffUsers(?Carbon $nowQatar = null): Collection
    {
        $roster = $this->rosterService->activeRoster($nowQatar);
        $ids = [];

        foreach ($roster['crm_users'] as $u) {
            if (in_array('admin', $u['roles'], true) || in_array('owner', $u['roles'], true)) {
                continue;
            }
            // Include active operational staff roles (managers, agents, coordinator, paid ads, legal, social)
            $ids[] = (int) $u['user_id'];
        }

        if (empty($ids) || ! Schema::hasTable('users')) {
            return collect();
        }

        return User::query()
            ->whereIn('id', $ids)
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
    }

    protected function hasTodayProductionThread(
        int $staffUserId,
        string $category,
        ?int $relatedTaskId,
        Carbon $nowQatar
    ): bool {
        if (! Schema::hasTable('ea_management_threads')) {
            return false;
        }

        $appTz = config('app.timezone', OpsAuditService::TIMEZONE);
        $dayStart = $nowQatar->copy()->startOfDay()->timezone($appTz);
        $dayEnd = $nowQatar->copy()->endOfDay()->timezone($appTz);

        $query = EaManagementThread::query()
            ->production()
            ->where('staff_user_id', $staffUserId)
            ->where('category', $category)
            ->whereBetween('created_at', [$dayStart, $dayEnd]);

        if ($relatedTaskId !== null) {
            $query->where('related_task_id', $relatedTaskId);
        }

        return $query->exists();
    }

    /**
     * @param  array<string, mixed>  $telemetry
     */
    protected function createProactiveThread(
        User $staffUser,
        string $category,
        string $title,
        string $priority,
        Carbon $dueAt,
        string $openingBody,
        array $telemetry,
        Carbon $nowQatar,
        ?int $relatedTaskId = null
    ): EaManagementThread {
        $thread = EaManagementThread::create([
            'staff_user_id' => $staffUser->id,
            'category' => $category,
            'title' => Str::limit($title, 195, ''),
            'status' => EaManagementThread::STATUS_ACTION_REQUIRED,
            'priority' => $priority,
            'related_task_id' => $relatedTaskId,
            'due_at' => $dueAt,
            'last_ea_message_at' => $nowQatar,
            'is_test' => false,
        ]);

        $verification = $this->chatService->verifyThreadCompletion($thread, $staffUser, $nowQatar);

        EaManagementMessage::create([
            'thread_id' => $thread->id,
            'sender_type' => EaManagementMessage::SENDER_EA,
            'sender_user_id' => null,
            'body' => $openingBody,
            'metadata' => [
                'role_scope' => $telemetry['scope_boundary'],
                'telemetry_snapshot' => $telemetry['metrics'],
                'own_ops_summary' => [
                    'open_count' => $telemetry['own_ops_tasks']['open_count'] ?? 0,
                    'overdue_count' => $telemetry['own_ops_tasks']['overdue_count'] ?? 0,
                ],
                'db_verification' => $verification,
                'guardrail_triggered' => 'proactive_trigger',
                'escalation_triggered' => false,
                'sent_at_ast' => $nowQatar->format('H:i') . ' AST',
            ],
        ]);

        return $thread;
    }

    /**
     * @param  list<array<string, mixed>>  $crmUsers
     * @param  Collection<int, User>  $usersById
     */
    protected function findActiveBranchManagerUser(array $crmUsers, Collection $usersById, string $branchKey): ?User
    {
        foreach ($crmUsers as $u) {
            if (! in_array('salon_manager', $u['roles'], true) && ! in_array('manager', $u['roles'], true)) {
                continue;
            }
            if ($u['branch_key'] === $branchKey) {
                return $usersById->get($u['user_id']);
            }
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $crmUsers
     * @param  Collection<int, User>  $usersById
     */
    protected function resolveOpsTaskOwnerUser(OpsActionItem $task, array $crmUsers, Collection $usersById): ?User
    {
        foreach ((array) ($task->assigned_user_ids ?? []) as $uid) {
            $found = $usersById->get((int) $uid);
            if ($found && ! $found->isAdmin()) {
                return $found;
            }
        }

        $namesBlob = strtolower(implode(' ', $task->assignee_list) . ' ' . (string) $task->pending_with_name);
        if (trim($namesBlob) === '') {
            return null;
        }

        foreach ($crmUsers as $u) {
            if (in_array('admin', $u['roles'], true)) {
                continue;
            }
            $first = strtolower(explode(' ', trim((string) $u['name']))[0] ?? '');
            if (strlen($first) >= 3 && preg_match('/\b' . preg_quote($first, '/') . '\b/i', $namesBlob) === 1) {
                return $usersById->get($u['user_id']);
            }
        }

        return null;
    }
}
