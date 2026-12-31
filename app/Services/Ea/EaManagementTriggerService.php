<?php

namespace App\Services\Ea;

use App\Models\Appointment;
use App\Models\EaManagementMessage;
use App\Models\EaManagementThread;
use App\Models\Lead;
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
 *  - 15:00 AST: Midday SLA Audit (overdue/unassigned chat-team lead backlog -> Laden Khan; POS checkout alerts excluded while Salon Floor POS checkouts are offline).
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
        private readonly EaChainOfCommandResolver $chainOfCommand,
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
        // 1. POS Checkout Breach — EXCLUDED by default under Standing Owner Directive:
        //    "Salon floor POS checkouts are NOT yet rolled out in Laleen-CRM."
        //    Only runs if Owner explicitly enables `services.ea.salon_floor_pos_checkouts_enabled`.
        // ---------------------------------------------------------------------
        if (CrmOperationalBible::isSalonFloorPosCheckoutsEnabled() && Schema::hasTable('appointments')) {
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
        // 2. STRICT CHAIN OF COMMAND — Chat Team Lead Backlog routed to Laden Khan
        //    Delegates to `EaAutonomousFollowUpService::inspectChatTeamLeadQueue()`
        //    so Midday SLA Audit matches Lead Management (`/leads`) 1:1 with
        //    Meta Ads (last 48h) cleanly separated.
        // ---------------------------------------------------------------------
        if (Schema::hasTable('leads')) {
            $queue = app(EaAutonomousFollowUpService::class)->inspectChatTeamLeadQueue($now);
            $totalTeamBreaching = (int) ($queue['total_breaching'] ?? 0);
            $crmOverdue = (int) ($queue['crm_overdue'] ?? 0);
            $crmDueToday = (int) ($queue['crm_due_today'] ?? 0);
            $crmUnassigned = (int) ($queue['crm_unassigned'] ?? 0);
            $unassignedToday = (int) ($queue['unassigned_today'] ?? 0);
            $recentMetaAds = (int) ($queue['recent_meta_ads_uncontacted'] ?? 0);
            $ladenUser = $this->chainOfCommand->resolveSalesCoordinator($now);

            if ($totalTeamBreaching > 0 && $ladenUser) {
                if ($this->hasTodayProductionThread($ladenUser->id, EaManagementThread::CATEGORY_LEAD_BACKLOG, null, $now)) {
                    $skipped++;
                } else {
                    $dueAt = $now->copy()->setTime(17, 30);
                    if ($dueAt->lte($now)) {
                        $dueAt = $this->chatService->computeRealisticFutureDueAt($now, 2, true);
                    }
                    $dueLabel = $dueAt->format('D, j M · g:i A') . ' AST';
                    $ladenFirst = explode(' ', trim((string) $ladenUser->name))[0] ?: $ladenUser->name;
                    $teamNames = (string) ($queue['team_names'] ?? 'Areeba and Zoya');
                    $isLarge = ! empty($queue['is_large_backlog']);
                    $batchTarget = (int) ($queue['recommended_batch_target'] ?? 25);
                    $leadPhrase = EaManagementChatService::pluralize($totalTeamBreaching, 'active lead');

                    if ($isLarge) {
                        $humanFallback = "Hi {$ladenFirst} — looking at Lead Management right now, your chat team has {$leadPhrase} needing attention: {$queue['breakdown_text']}. Don't try to zero everything out at once — have {$teamNames} triage today's newest incoming leads first and commit to a realistic first batch of {$batchTarget} leads by {$dueLabel}.";
                    } elseif ($crmOverdue > 0) {
                        $humanFallback = "Hi {$ladenFirst} — flagging your chat team's live Lead Management queue: {$queue['breakdown_text']}. Please have {$teamNames} follow up and clear these by {$dueLabel}, and reply here once updated so I can verify in the CRM.";
                    } else {
                        $humanFallback = "Hi {$ladenFirst} — quick check on your chat team's live queue: {$queue['breakdown_text']}. Please have {$teamNames} assign and contact these by {$dueLabel}, and reply here once updated so I can verify in the CRM.";
                    }

                    $composed = $this->chatService->composeNaturalOpeningMessage(
                        staffUser: $ladenUser,
                        contextLabel: 'midday_chat_team_lead_backlog',
                        facts: [
                            'metric' => 'Chat Team Lead Management Queue',
                            'chat_team' => $teamNames,
                            'crm_overdue' => $crmOverdue,
                            'crm_due_today' => $crmDueToday,
                            'crm_unassigned' => $crmUnassigned,
                            'unassigned_today' => $unassignedToday,
                            'recent_meta_ads_uncontacted' => $recentMetaAds,
                            'meta_ads_window_hours' => EaAutonomousFollowUpService::META_ADS_RECENT_WINDOW_HOURS,
                            'active_leads_waiting' => $totalTeamBreaching,
                            'today_new_waiting' => (int) ($queue['today_new_breaching'] ?? 0),
                            'breakdown' => (string) $queue['breakdown_text'],
                            'large_backlog_triage' => $isLarge,
                            'recommended_batch_target' => $batchTarget,
                        ],
                        humanFallback: $humanFallback,
                        dueAt: $dueAt,
                        targetMet: false
                    );

                    $telemetry = $this->chatService->buildRoleScopedTelemetry($ladenUser, $now);
                    $title = "Chat Team Lead Queue — {$totalTeamBreaching} Active (" . implode(', ', (array) $queue['short_tags']) . ')';

                    $thread = $this->createProactiveThread(
                        staffUser: $ladenUser,
                        category: EaManagementThread::CATEGORY_LEAD_BACKLOG,
                        title: $title,
                        priority: EaManagementThread::PRIORITY_HIGH,
                        dueAt: $dueAt,
                        openingBody: $composed['text'],
                        telemetry: $telemetry,
                        nowQatar: $now
                    );

                    $leadCreated++;
                    $threadIds[] = (int) $thread->id;
                }
            }
        }

        // ---------------------------------------------------------------------
        // 3. Legacy Ops Tracker retired — all operational deliverables live
        //    strictly in `ea_management_threads` (zero `ops_action_items` reads).
        // ---------------------------------------------------------------------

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

            $overdueMins = $pastDueUnresolved && $thread->due_at
                ? max(1, (int) $thread->due_at->diffInMinutes($now))
                : 0;
            $silentMins = $noReplyOver2h && $thread->last_ea_message_at
                ? max(1, (int) $thread->last_ea_message_at->diffInMinutes($now))
                : 0;

            $liveVerify = $this->chatService->verifyThreadCompletion($thread, $thread->staffUser, $now);
            $liveRemaining = (int) ($liveVerify['remaining_count'] ?? 0);
            $liveGapSuffix = $liveRemaining > 0
                ? " ({$liveRemaining} open item" . ($liveRemaining === 1 ? '' : 's') . ' still unresolved in CRM)'
                : '';

            $overdueLabel = $overdueMins >= 60
                ? sprintf('%dh %dm', intdiv($overdueMins, 60), $overdueMins % 60)
                : "{$overdueMins}m";
            $silentLabel = $silentMins >= 60
                ? sprintf('%dh %dm silent', intdiv($silentMins, 60), $silentMins % 60)
                : "{$silentMins}m silent";

            $reason = $pastDueUnresolved && $noReplyOver2h
                ? "Past due by {$overdueLabel} (deadline {$thread->dueLabelAst()}), {$silentLabel} with 0 staff replies{$liveGapSuffix}."
                : ($pastDueUnresolved
                    ? "Passed deadline ({$thread->dueLabelAst()}) by {$overdueLabel}, still unresolved{$liveGapSuffix}."
                    : "No staff reply for {$silentLabel} since EA check-in{$liveGapSuffix}.");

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
     * Strictly Laleen EA's 6 direct reports resolved dynamically from the CRM DB
     * (`Ahana`, `Rhea`, `Laden Khan`, `Ayan`, `Minal Abid Hussain`, `Shaukat Ansari`).
     * Enforces Chain of Command: NEVER includes Chat Agents (`Areeba`, `Zoya`),
     * Branch Floor Staff (`salon_staff`), or Owners/Admins.
     *
     * @return Collection<int, User>
     */
    public function activeManagedStaffUsers(?Carbon $nowQatar = null): Collection
    {
        return $this->chainOfCommand->directReportUsers($nowQatar);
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
}
