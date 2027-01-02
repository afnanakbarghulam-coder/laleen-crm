<?php

namespace App\Services\Ea;

use App\Models\AiEaLog;
use App\Models\EaManagementMessage;
use App\Models\EaManagementThread;
use App\Models\User;
use App\Services\GeminiEaService;
use App\Services\OpsAuditService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Single-Source-of-Truth Creator for Owner-Authorized CRM `EA Management` Inbox Threads.
 *
 * Shared by:
 *  - In-CRM Live Voice (`GeminiLiveVoiceService::toolCreateEaManagementThread`)
 *  - Owner CRM Chat (`LaleenCommandCenterService::create_ea_management_thread`)
 *
 * Opens a tracked accountability thread (`ea_management_threads` + opening `ea_management_messages`)
 * directly inside the staff member's CRM `EA Management` Inbox with a guaranteed future Asia/Qatar
 * operating-hours `due_at`, eliminating duplicate legacy Ops Tracker task creation.
 */
class EaManagementThreadCreator
{
    public const SAME_SESSION_DEDUPE_MINUTES = 15;

    /**
     * Common filler words ignored when comparing recent thread titles for same-topic deduplication.
     *
     * @var list<string>
     */
    private const TOPIC_STOPWORDS = [
        'the', 'and', 'for', 'with', 'from', 'this', 'that', 'into', 'onto', 'about', 'over',
        'your', 'our', 'her', 'his', 'their', 'please', 'must', 'need', 'needs', 'should',
        'today', 'tomorrow', 'tonight', 'ast', 'deadline', 'urgent', 'high', 'priority',
        'follow', 'followup', 'update', 'updated', 'check', 'confirm', 'review', 'handle',
        'action', 'item', 'task', 'thread', 'inbox', 'management', 'team', 'staff', 'crm',
        'all', 'now', 'still', 'also', 'more', 'details', 'detail', 'instructions', 'instruction',
    ];

    public function __construct(
        private readonly EaRosterAndKpiTelemetryService $rosterService,
        private readonly EaChainOfCommandResolver $chainOfCommand,
        private readonly EaManagementChatService $chatService,
        private readonly OpsTaskCreator $opsTaskCreator,
        private readonly GeminiEaService $geminiEa
    ) {
    }

    /**
     * Create a production `EaManagementThread` assigned to an active CRM team member.
     *
     * If an open production thread for the same direct report on the same topic was already
     * created within the last `$dedupeWindowMinutes` minutes (default 15, i.e., current call session),
     * automatically appends/updates that existing thread instead of creating a duplicate thread.
     *
     * @return array<string, mixed>
     */
    public function create(
        string $staffName,
        string $title,
        string $directive = '',
        string $deadlineRaw = '',
        string $categoryRaw = EaManagementThread::CATEGORY_OPS_TASK,
        string $priorityRaw = EaManagementThread::PRIORITY_HIGH,
        string $sourceLabel = 'AI Chief of Staff',
        string $modelUsed = 'ea:create_ea_management_thread',
        ?Carbon $nowQatar = null,
        ?string $idempotencyKey = null,
        ?Carbon $dueAtOverride = null,
        int $dedupeWindowMinutes = self::SAME_SESSION_DEDUPE_MINUTES,
        bool $allowNoDeadline = false,
        bool $allowOwnerRecipient = false,
        ?User $actor = null
    ): array {
        $cleanStaff = trim($staffName);
        $cleanTitle = trim($title);
        $cleanDirective = trim($directive);
        $cleanDeadline = trim($deadlineRaw);

        if ($cleanStaff === '' || $cleanTitle === '') {
            return [
                'ok' => false,
                'error' => 'staff_name and title are required to open an EA Management Inbox thread.',
            ];
        }

        if (! Schema::hasTable('ea_management_threads') || ! Schema::hasTable('ea_management_messages') || ! Schema::hasTable('users')) {
            return [
                'ok' => false,
                'error' => 'EA Management Inbox tables are unavailable.',
            ];
        }

        $now = ($nowQatar ? $nowQatar->copy()->timezone(OpsAuditService::TIMEZONE) : now(OpsAuditService::TIMEZONE));

        // Strict Chain of Command enforcement:
        // Direct reports (`Ahana`, `Rhea`, `Laden`, `Ayan`, `Minal`, `Shaukat`) receive threads directly.
        // Owner/Admin (`Afnan Akbar` / `Sundus`) is permitted ONLY when `$allowOwnerRecipient = true`
        // (explicit Owner-authorized action items / personal reminders).
        // Any attempt targeting a Chat Agent routes automatically to Laden Khan;
        // any attempt targeting branch floor staff routes automatically to Ahana (Old Airport) or Rhea (Al Wakrah).
        $resolved = $this->chainOfCommand->resolveRecipientForTarget(
            needleRaw: $cleanStaff,
            nowQatar: $now,
            allowOwnerRecipient: $allowOwnerRecipient,
            actor: $actor
        );
        if (! ($resolved['ok'] ?? false) || ! ($resolved['recipient'] instanceof User)) {
            return [
                'ok' => false,
                'error' => (string) ($resolved['error'] ?? "Could not resolve an authorized direct report for \"{$cleanStaff}\"."),
            ];
        }

        /** @var User $targetUser */
        $targetUser = $resolved['recipient'];
        $isOwnerRecipient = (bool) ($resolved['is_owner_recipient'] ?? false)
            || $targetUser->isAdmin()
            || in_array('owner', $targetUser->allRoles(), true);
        $routedViaManager = (bool) ($resolved['routed_via_manager'] ?? false);
        $requestedSubject = $resolved['subject_name'] ?? null;
        $routingReason = $resolved['routing_reason'] ?? null;

        // When auto-routed via Chain of Command, ensure the subordinate's name is explicitly preserved in title
        if ($routedViaManager && is_string($requestedSubject) && $requestedSubject !== '') {
            $subjectFirst = explode(' ', trim($requestedSubject))[0] ?: $requestedSubject;
            if (! str_contains(strtolower($cleanTitle), strtolower($subjectFirst))) {
                $cleanTitle = "{$requestedSubject} — {$cleanTitle}";
            }
        }

        $category = $this->normalizeCategory($categoryRaw);
        $priority = $this->normalizePriority($priorityRaw);
        $isUrgent = in_array($priority, [EaManagementThread::PRIORITY_HIGH, EaManagementThread::PRIORITY_CRITICAL], true);
        $cleanIdempotencyKey = $idempotencyKey !== null ? trim($idempotencyKey) : null;
        if ($cleanIdempotencyKey === '') {
            $cleanIdempotencyKey = null;
        }

        // Strict idempotency guard (e.g. `monthly_prep:{YYYY-MM}` per staff member)
        if ($cleanIdempotencyKey !== null && Schema::hasColumn('ea_management_threads', 'idempotency_key')) {
            $existing = EaManagementThread::query()
                ->production()
                ->where('staff_user_id', $targetUser->id)
                ->where('idempotency_key', $cleanIdempotencyKey)
                ->first();

            if ($existing) {
                $existingDueLabel = $existing->dueLabelAst() ?? 'N/A';

                return [
                    'ok' => true,
                    'skipped_duplicate' => true,
                    'tool' => 'create_ea_management_thread',
                    'thread_id' => (int) $existing->id,
                    'summary' => sprintf(
                        'Existing EA Management Inbox thread #%d already open for %s (%s).',
                        (int) $existing->id,
                        $targetUser->name,
                        $cleanIdempotencyKey
                    ),
                    'spoken_summary' => "Thread #{$existing->id} already exists for {$targetUser->name}.",
                    'thread' => [
                        'id' => (int) $existing->id,
                        'staff_user_id' => (int) $targetUser->id,
                        'staff_name' => (string) $targetUser->name,
                        'pronouns' => EaRosterAndKpiTelemetryService::resolvePronouns((string) $targetUser->name),
                        'title' => (string) $existing->title,
                        'category' => (string) $existing->category,
                        'priority' => (string) $existing->priority,
                        'status' => (string) $existing->status,
                        'idempotency_key' => $cleanIdempotencyKey,
                        'due_at' => $existing->due_at?->toIso8601String(),
                        'due_label' => $existingDueLabel,
                    ],
                ];
            }
        }

        // Same-session upsert guard: if an open thread for the same direct report on the same topic
        // was already created in the last N minutes (default 15 min), append/update it instead of duplicating!
        if ($cleanIdempotencyKey === null && $dedupeWindowMinutes > 0) {
            $recentMatch = $this->findRecentSameTopicOpenThread(
                targetUser: $targetUser,
                candidateTitle: $cleanTitle,
                candidateCategory: $category,
                nowQatar: $now,
                windowMinutes: $dedupeWindowMinutes
            );

            if ($recentMatch) {
                return $this->updateThread(
                    threadId: (int) $recentMatch->id,
                    instructions: $cleanDirective !== '' ? $cleanDirective : $cleanTitle,
                    staffName: $targetUser->name,
                    title: null,
                    deadlineRaw: $cleanDeadline,
                    priorityRaw: $priorityRaw,
                    sourceLabel: $sourceLabel,
                    modelUsed: $modelUsed,
                    nowQatar: $now,
                    dueAtOverride: $dueAtOverride,
                    routedViaManager: $routedViaManager,
                    requestedSubject: is_string($requestedSubject) ? $requestedSubject : null,
                    allowOwnerRecipient: $allowOwnerRecipient,
                    actor: $actor
                );
            }
        }

        $explicitNoDeadline = $this->isExplicitNoDeadlineValue($cleanDeadline)
            || ($allowNoDeadline && $cleanDeadline === '' && $dueAtOverride === null);

        if ($explicitNoDeadline) {
            $dueAt = null;
            $dueLabel = 'No deadline set';
        } else {
            $dueAt = $dueAtOverride
                ? $this->snapToOperatingHoursFuture($dueAtOverride, $now, $isUrgent)
                : ($cleanDeadline !== ''
                    ? $this->parseOperatingHoursFutureDeadline($cleanDeadline, $now, $isUrgent)
                    : $this->chatService->computeRealisticFutureDueAt($now, $isUrgent ? 2 : 4, $isUrgent));

            $dueLabel = $dueAt->copy()->timezone(OpsAuditService::TIMEZONE)->format('D, j M Y · g:i A') . ' AST';
        }

        $firstName = explode(' ', trim((string) $targetUser->name))[0] ?: $targetUser->name;

        if ($routedViaManager && is_string($requestedSubject) && $requestedSubject !== '') {
            if ($cleanDirective !== '') {
                $directiveLower = strtolower($cleanDirective);
                $hasManagerAddr = str_contains($directiveLower, strtolower($firstName));
                $hasSubjectAddr = str_contains($directiveLower, strtolower(explode(' ', trim($requestedSubject))[0] ?: $requestedSubject));
                $openingBody = ($hasManagerAddr && $hasSubjectAddr)
                    ? $cleanDirective
                    : "Hi {$firstName} — routing this follow-up regarding {$requestedSubject} through you per Chain of Command: {$cleanDirective}";
            } else {
                $openingBody = $dueAt !== null
                    ? "Hi {$firstName} — routing this follow-up regarding {$requestedSubject} through you per Chain of Command: {$cleanTitle}. Please address this with {$requestedSubject} and confirm once completed by {$dueLabel}."
                    : "Hi {$firstName} — routing this follow-up regarding {$requestedSubject} through you per Chain of Command: {$cleanTitle}. Please address this with {$requestedSubject} and reply here with your update.";
            }
        } elseif ($isOwnerRecipient) {
            $openingBody = $cleanDirective !== ''
                ? $cleanDirective
                : ($dueAt !== null
                    ? "Hi {$firstName} — logged this Owner action item in your EA Management Inbox as requested: {$cleanTitle}. Target deadline: {$dueLabel}."
                    : "Hi {$firstName} — logged this Owner action item in your EA Management Inbox as requested: {$cleanTitle}. Reply here anytime with updates or mark resolved once complete.");
        } else {
            $openingBody = $cleanDirective !== ''
                ? $cleanDirective
                : ($dueAt !== null
                    ? "Hi {$firstName} — Afnan asked me to track this directly with you: {$cleanTitle}. Please reply here with your exact update and confirm once complete by {$dueLabel}."
                    : "Hi {$firstName} — Afnan asked me to track this directly with you: {$cleanTitle}. Please reply here with your update.");
        }

        if ($dueAt !== null && ! str_contains(strtolower($openingBody), 'ast') && ! str_contains(strtolower($openingBody), strtolower($dueAt->format('g:i')))) {
            $openingBody .= " Deadline: {$dueLabel}.";
        }

        $telemetry = $this->chatService->buildRoleScopedTelemetry($targetUser, $now);

        $threadAttributes = [
            'staff_user_id' => $targetUser->id,
            'category' => $category,
            'title' => Str::limit($cleanTitle, 195, ''),
            'status' => EaManagementThread::STATUS_ACTION_REQUIRED,
            'priority' => $priority,
            'related_task_id' => null,
            'due_at' => $dueAt,
            'last_ea_message_at' => $now,
            'is_test' => false,
        ];
        if ($cleanIdempotencyKey !== null && Schema::hasColumn('ea_management_threads', 'idempotency_key')) {
            $threadAttributes['idempotency_key'] = $cleanIdempotencyKey;
        }

        $thread = EaManagementThread::create($threadAttributes);

        $verification = $this->chatService->verifyThreadCompletion($thread, $targetUser, $now);

        EaManagementMessage::create([
            'thread_id' => $thread->id,
            'sender_type' => EaManagementMessage::SENDER_EA,
            'sender_user_id' => null,
            'body' => $openingBody,
            'metadata' => [
                'role_scope' => $telemetry['scope_boundary'],
                'telemetry_snapshot' => $telemetry['metrics'],
                'db_verification' => $verification,
                'created_via_owner_tool' => true,
                'is_owner_thread' => $isOwnerRecipient,
                'routed_via_chain_of_command' => $routedViaManager,
                'requested_subject' => $requestedSubject,
                'routing_reason' => $routingReason,
                'idempotency_key' => $cleanIdempotencyKey,
                'source' => $sourceLabel,
                'deadline_requested' => $cleanDeadline !== '' ? $cleanDeadline : null,
                'guardrail_triggered' => $category === EaManagementThread::CATEGORY_MONTHLY_PREP ? 'monthly_prep_request' : 'owner_assigned_thread',
                'escalation_triggered' => false,
                'sent_at_ast' => $now->format('H:i') . ' AST',
            ],
        ]);

        $dueSummaryClause = $dueAt !== null ? "due {$dueLabel}" : 'no deadline set';
        $summary = $routedViaManager && is_string($requestedSubject)
            ? sprintf(
                'Per Chain of Command, routed %s follow-up to %s — opened EA Management Inbox thread #%d: "%s" (%s priority, %s).',
                $requestedSubject,
                $targetUser->name,
                (int) $thread->id,
                $thread->title,
                $priority,
                $dueSummaryClause
            )
            : ($isOwnerRecipient
                ? sprintf(
                    'Opened Owner EA Management Inbox thread #%d for %s: "%s" (%s priority, %s).',
                    (int) $thread->id,
                    $targetUser->name,
                    $thread->title,
                    $priority,
                    $dueSummaryClause
                )
                : sprintf(
                    'Opened EA Management Inbox thread #%d for %s: "%s" (%s priority, %s).',
                    (int) $thread->id,
                    $targetUser->name,
                    $thread->title,
                    $priority,
                    $dueSummaryClause
                ));

        $threadUrl = $this->buildOversightThreadUrl((int) $thread->id);

        $this->geminiEa->recordLog(
            direction: AiEaLog::DIRECTION_IN,
            channel: AiEaLog::CHANNEL_DM,
            modelUsed: $modelUsed,
            promptSummary: "{$sourceLabel} create_ea_management_thread: {$thread->title} (staff={$targetUser->name}" . ($routedViaManager ? ", routed_for={$requestedSubject}" : '') . ", due={$dueLabel})",
            responseSummary: $summary
        );

        return [
            'ok' => true,
            'skipped_duplicate' => false,
            'updated_existing' => false,
            'routed_via_chain_of_command' => $routedViaManager,
            'requested_subject' => $requestedSubject,
            'routing_reason' => $routingReason,
            'tool' => 'create_ea_management_thread',
            'thread_id' => (int) $thread->id,
            'thread_url' => $threadUrl,
            'summary' => $summary,
            'spoken_summary' => $summary,
            'thread' => [
                'id' => (int) $thread->id,
                'staff_user_id' => (int) $targetUser->id,
                'staff_name' => (string) $targetUser->name,
                'is_owner_recipient' => $isOwnerRecipient,
                'pronouns' => EaRosterAndKpiTelemetryService::resolvePronouns((string) $targetUser->name),
                'title' => (string) $thread->title,
                'category' => $category,
                'priority' => $priority,
                'status' => $thread->status,
                'idempotency_key' => $cleanIdempotencyKey,
                'routed_via_chain_of_command' => $routedViaManager,
                'requested_subject' => $requestedSubject,
                'due_at' => $dueAt?->toIso8601String(),
                'due_label' => $dueLabel,
                'url' => $threadUrl,
            ],
        ];
    }

    /**
     * Append updated instructions / deadline / priority to an existing open `EaManagementThread`
     * instead of opening a duplicate thread.
     *
     * Can target by explicit `$threadId` OR resolve the most recent open thread for `$staffName`
     * (optionally matching `$title` topic).
     *
     * @return array<string, mixed>
     */
    public function updateThread(
        ?int $threadId = null,
        string $instructions = '',
        ?string $staffName = null,
        ?string $title = null,
        string $deadlineRaw = '',
        ?string $priorityRaw = null,
        string $sourceLabel = 'AI Chief of Staff',
        string $modelUsed = 'ea:update_ea_thread',
        ?Carbon $nowQatar = null,
        ?Carbon $dueAtOverride = null,
        bool $routedViaManager = false,
        ?string $requestedSubject = null,
        bool $allowOwnerRecipient = false,
        ?User $actor = null
    ): array {
        if (! Schema::hasTable('ea_management_threads') || ! Schema::hasTable('ea_management_messages')) {
            return [
                'ok' => false,
                'error' => 'EA Management Inbox tables are unavailable.',
            ];
        }

        $cleanInstructions = trim($instructions);
        $cleanTitle = trim((string) ($title ?? ''));
        $cleanDeadline = trim($deadlineRaw);

        if ($cleanInstructions === '' && $cleanTitle === '' && $cleanDeadline === '') {
            return [
                'ok' => false,
                'error' => 'Provide updated instructions, title, or deadline to update an existing EA Management thread.',
            ];
        }

        $now = ($nowQatar ? $nowQatar->copy()->timezone(OpsAuditService::TIMEZONE) : now(OpsAuditService::TIMEZONE));
        $thread = null;

        if ($threadId !== null && $threadId > 0) {
            $thread = EaManagementThread::query()->production()->with('staffUser')->find($threadId);
        }

        if (! $thread && trim((string) ($staffName ?? '')) !== '') {
            $resolved = $this->chainOfCommand->resolveRecipientForTarget(
                needleRaw: trim((string) $staffName),
                nowQatar: $now,
                allowOwnerRecipient: $allowOwnerRecipient,
                actor: $actor
            );
            if (($resolved['ok'] ?? false) && ($resolved['recipient'] instanceof User)) {
                /** @var User $recipient */
                $recipient = $resolved['recipient'];
                $routedViaManager = $routedViaManager || (bool) ($resolved['routed_via_manager'] ?? false);
                $requestedSubject = $requestedSubject ?: ($resolved['subject_name'] ?? null);

                $openThreads = EaManagementThread::query()
                    ->production()
                    ->where('staff_user_id', $recipient->id)
                    ->where('status', '!=', EaManagementThread::STATUS_RESOLVED)
                    ->orderByDesc('id')
                    ->limit(10)
                    ->get();

                if ($cleanTitle !== '') {
                    foreach ($openThreads as $cand) {
                        if ($this->titlesShareTopic((string) $cand->title, $cleanTitle, (string) $cand->category, (string) $cand->category, $recipient->name)) {
                            $thread = $cand;
                            break;
                        }
                    }
                }

                if (! $thread) {
                    $thread = $openThreads->first();
                }
            }
        }

        if (! $thread) {
            return [
                'ok' => false,
                'error' => $threadId
                    ? "Open EA Management thread #{$threadId} was not found."
                    : 'No matching open EA Management thread found to update.',
            ];
        }

        $targetUser = $thread->staffUser ?: User::find($thread->staff_user_id);
        $targetName = (string) ($targetUser?->name ?: 'Team Member');
        $firstName = explode(' ', trim($targetName))[0] ?: $targetName;

        $updates = [
            'last_ea_message_at' => $now,
        ];
        if ($thread->status === EaManagementThread::STATUS_RESOLVED) {
            $updates['status'] = EaManagementThread::STATUS_ACTION_REQUIRED;
        }
        if ($cleanTitle !== '' && mb_strlen($cleanTitle) >= 6) {
            $updates['title'] = Str::limit($cleanTitle, 195, '');
        }

        $priorityRank = [
            EaManagementThread::PRIORITY_NORMAL => 1,
            EaManagementThread::PRIORITY_HIGH => 2,
            EaManagementThread::PRIORITY_CRITICAL => 3,
        ];
        $effectivePriority = (string) ($thread->priority ?: EaManagementThread::PRIORITY_HIGH);
        if ($priorityRaw !== null && trim($priorityRaw) !== '') {
            $normPrio = $this->normalizePriority($priorityRaw);
            if (($priorityRank[$normPrio] ?? 1) > ($priorityRank[$effectivePriority] ?? 1)) {
                $effectivePriority = $normPrio;
                $updates['priority'] = $normPrio;
            }
        }

        $isUrgent = in_array($effectivePriority, [EaManagementThread::PRIORITY_HIGH, EaManagementThread::PRIORITY_CRITICAL], true);
        $dueAt = $thread->due_at ? $thread->due_at->copy()->timezone(OpsAuditService::TIMEZONE) : null;
        if ($dueAtOverride !== null) {
            $dueAt = $this->snapToOperatingHoursFuture($dueAtOverride, $now, $isUrgent);
            $updates['due_at'] = $dueAt;
        } elseif ($cleanDeadline !== '') {
            $dueAt = $this->parseOperatingHoursFutureDeadline($cleanDeadline, $now, $isUrgent);
            $updates['due_at'] = $dueAt;
        }

        $thread->forceFill($updates)->save();
        $dueLabel = $dueAt
            ? $dueAt->copy()->timezone(OpsAuditService::TIMEZONE)->format('D, j M Y · g:i A') . ' AST'
            : ($thread->dueLabelAst() ?? 'current deadline');

        $appendBody = $cleanInstructions !== ''
            ? $cleanInstructions
            : ($cleanTitle !== '' ? "Updated scope: {$cleanTitle}." : "Updated deadline to {$dueLabel}.");

        if ($routedViaManager && is_string($requestedSubject) && $requestedSubject !== '' && ! str_contains(strtolower($appendBody), strtolower(explode(' ', trim($requestedSubject))[0] ?: $requestedSubject))) {
            $appendBody = "Additional follow-up regarding {$requestedSubject}: {$appendBody}";
        }

        $formattedMessage = "Update for {$firstName}: {$appendBody}";
        if ($cleanDeadline !== '' && ! str_contains(strtolower($formattedMessage), 'ast')) {
            $formattedMessage .= " Updated deadline: {$dueLabel}.";
        }

        $verification = $targetUser ? $this->chatService->verifyThreadCompletion($thread, $targetUser, $now) : null;

        $appendedMsg = EaManagementMessage::create([
            'thread_id' => $thread->id,
            'sender_type' => EaManagementMessage::SENDER_EA,
            'sender_user_id' => null,
            'body' => $formattedMessage,
            'metadata' => [
                'updated_via_owner_tool' => true,
                'appended_to_existing_thread' => true,
                'source' => $sourceLabel,
                'db_verification' => $verification,
                'deadline_requested' => $cleanDeadline !== '' ? $cleanDeadline : null,
                'guardrail_triggered' => 'owner_thread_updated',
                'sent_at_ast' => $now->format('H:i') . ' AST',
            ],
        ]);

        $summary = sprintf(
            'Updated existing EA Management Inbox thread #%d for %s ("%s") — appended new instructions instead of creating a duplicate (due %s).',
            (int) $thread->id,
            $targetName,
            (string) $thread->title,
            $dueLabel
        );

        $this->geminiEa->recordLog(
            direction: AiEaLog::DIRECTION_IN,
            channel: AiEaLog::CHANNEL_DM,
            modelUsed: $modelUsed,
            promptSummary: "{$sourceLabel} update_ea_thread #{$thread->id}: {$thread->title} (staff={$targetName})",
            responseSummary: $summary
        );

        $threadUrl = $this->buildOversightThreadUrl((int) $thread->id);

        return [
            'ok' => true,
            'skipped_duplicate' => false,
            'updated_existing' => true,
            'routed_via_chain_of_command' => $routedViaManager,
            'requested_subject' => $requestedSubject,
            'tool' => 'update_ea_thread',
            'thread_id' => (int) $thread->id,
            'thread_url' => $threadUrl,
            'message_id' => (int) $appendedMsg->id,
            'summary' => $summary,
            'spoken_summary' => $summary,
            'thread' => [
                'id' => (int) $thread->id,
                'staff_user_id' => (int) $thread->staff_user_id,
                'staff_name' => $targetName,
                'pronouns' => EaRosterAndKpiTelemetryService::resolvePronouns($targetName),
                'title' => (string) $thread->title,
                'category' => (string) $thread->category,
                'priority' => (string) $thread->priority,
                'status' => (string) $thread->status,
                'due_at' => $thread->due_at?->toIso8601String(),
                'due_label' => $dueLabel,
                'url' => $threadUrl,
            ],
        ];
    }

    /**
     * Find an open production thread for the same direct report created within the last `$windowMinutes`
     * minutes that covers the same operational topic.
     */
    protected function findRecentSameTopicOpenThread(
        User $targetUser,
        string $candidateTitle,
        string $candidateCategory,
        Carbon $nowQatar,
        int $windowMinutes = self::SAME_SESSION_DEDUPE_MINUTES
    ): ?EaManagementThread {
        $cutoff = $nowQatar->copy()->subMinutes(max(1, $windowMinutes));

        $recent = EaManagementThread::query()
            ->production()
            ->where('staff_user_id', $targetUser->id)
            ->where('status', '!=', EaManagementThread::STATUS_RESOLVED)
            ->where('created_at', '>=', $cutoff)
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        foreach ($recent as $existing) {
            if ($this->titlesShareTopic(
                existingTitle: (string) $existing->title,
                candidateTitle: $candidateTitle,
                existingCategory: (string) $existing->category,
                candidateCategory: $candidateCategory,
                staffName: (string) $targetUser->name
            )) {
                return $existing;
            }
        }

        return null;
    }

    /**
     * Determine whether two thread titles (for the same direct report within one call session)
     * refer to the same operational topic.
     */
    protected function titlesShareTopic(
        string $existingTitle,
        string $candidateTitle,
        string $existingCategory,
        string $candidateCategory,
        string $staffName = ''
    ): bool {
        $normA = strtolower(trim((string) preg_replace('/[^a-z0-9\s]+/i', ' ', $existingTitle)));
        $normB = strtolower(trim((string) preg_replace('/[^a-z0-9\s]+/i', ' ', $candidateTitle)));
        $normA = trim((string) preg_replace('/\s+/', ' ', $normA));
        $normB = trim((string) preg_replace('/\s+/', ' ', $normB));

        if ($normA === '' || $normB === '') {
            return false;
        }

        if ($normA === $normB || str_contains($normA, $normB) || str_contains($normB, $normA)) {
            return true;
        }

        // Same narrow single-topic category within the same 15-minute call window (e.g. pos_audit or lead_backlog)
        $narrowSingleTopicCategories = [
            EaManagementThread::CATEGORY_POS_AUDIT,
            EaManagementThread::CATEGORY_LEAD_BACKLOG,
            EaManagementThread::CATEGORY_MONTHLY_PREP,
            EaManagementThread::CATEGORY_GOOGLE_REVIEWS_CHECKIN,
        ];
        if (
            $existingCategory === $candidateCategory
            && in_array($candidateCategory, $narrowSingleTopicCategories, true)
        ) {
            return true;
        }

        $staffTokens = array_values(array_filter(explode(' ', strtolower(trim($staffName)))));
        $stopMap = array_flip(array_merge(self::TOPIC_STOPWORDS, $staffTokens));

        $extractTokens = static function (string $normalized) use ($stopMap): array {
            $raw = array_values(array_filter(explode(' ', $normalized)));
            $out = [];
            foreach ($raw as $tok) {
                if (strlen($tok) < 3 || isset($stopMap[$tok])) {
                    continue;
                }
                // Simple singularization so "offers"/"offer", "leads"/"lead", "scripts"/"script" match cleanly
                $stem = (strlen($tok) > 4 && str_ends_with($tok, 's') && ! str_ends_with($tok, 'ss'))
                    ? substr($tok, 0, -1)
                    : $tok;
                $out[$stem] = true;
            }

            return array_keys($out);
        };

        $tokensA = $extractTokens($normA);
        $tokensB = $extractTokens($normB);
        if (empty($tokensA) || empty($tokensB)) {
            return false;
        }

        $shared = array_intersect($tokensA, $tokensB);
        $sharedCount = count($shared);
        $minLen = min(count($tokensA), count($tokensB));

        return $sharedCount >= 2 || ($minLen >= 1 && ($sharedCount / $minLen) >= 0.5);
    }

    protected function resolveActiveStaffUser(string $needleRaw, Carbon $nowQatar): ?User
    {
        $needle = strtolower(trim($needleRaw));
        if ($needle === '') {
            return null;
        }

        // First try dynamic roster lookup (handles full names, first names, branch & role aliases cleanly)
        $member = $this->rosterService->findActiveMember($needle, $nowQatar);
        if ($member && ! empty($member['user_id'])) {
            $user = User::query()->where('is_active', true)->find((int) $member['user_id']);
            if ($user && ! EaRosterAndKpiTelemetryService::isLegacyRetiredName((string) $user->name)) {
                return $user;
            }
        }

        // Secondary fallback: direct active `users` table match by name or email local-part
        $users = User::query()
            ->where(function ($q) {
                $q->where('is_active', true)->orWhereNull('is_active');
            })
            ->orderBy('id')
            ->get();

        foreach ($users as $u) {
            if (EaRosterAndKpiTelemetryService::isLegacyRetiredName((string) $u->name)) {
                continue;
            }
            $nameLower = strtolower(trim((string) $u->name));
            $emailLocal = strtolower(trim(explode('@', (string) ($u->email ?? ''))[0] ?? ''));
            if (
                $nameLower === $needle
                || str_contains($nameLower, $needle)
                || ($emailLocal !== '' && str_contains($emailLocal, $needle))
            ) {
                return $u;
            }
        }

        return null;
    }

    protected function normalizeCategory(string $raw): string
    {
        $clean = strtolower(trim($raw));
        if (array_key_exists($clean, EaManagementThread::CATEGORIES)) {
            return $clean;
        }

        return match (true) {
            str_contains($clean, 'google_reviews') || str_contains($clean, 'google review') => EaManagementThread::CATEGORY_GOOGLE_REVIEWS_CHECKIN,
            str_contains($clean, 'monthly_prep') || str_contains($clean, 'monthly prep') || str_contains($clean, 'prep') => EaManagementThread::CATEGORY_MONTHLY_PREP,
            str_contains($clean, 'pos') || str_contains($clean, 'eod') || str_contains($clean, 'checkout') => EaManagementThread::CATEGORY_POS_AUDIT,
            str_contains($clean, 'lead') || str_contains($clean, 'chat') => EaManagementThread::CATEGORY_LEAD_BACKLOG,
            str_contains($clean, 'kpi') || str_contains($clean, 'review') || str_contains($clean, 'eval') => EaManagementThread::CATEGORY_KPI_REVIEW,
            str_contains($clean, 'sla') || str_contains($clean, 'breach') || str_contains($clean, 'complaint') => EaManagementThread::CATEGORY_SLA_BREACH,
            str_contains($clean, 'block') => EaManagementThread::CATEGORY_BLOCKER,
            str_contains($clean, 'brief') || str_contains($clean, 'morning') => EaManagementThread::CATEGORY_MORNING_BRIEF,
            default => EaManagementThread::CATEGORY_OPS_TASK,
        };
    }

    protected function normalizePriority(string $raw): string
    {
        $clean = strtolower(trim($raw));

        return match ($clean) {
            'critical', 'p0' => EaManagementThread::PRIORITY_CRITICAL,
            'high', 'urgent', 'p1' => EaManagementThread::PRIORITY_HIGH,
            'normal', 'low', 'medium' => EaManagementThread::PRIORITY_NORMAL,
            default => EaManagementThread::PRIORITY_HIGH,
        };
    }

    protected function isExplicitNoDeadlineValue(string $raw): bool
    {
        $norm = strtolower(trim($raw));
        if ($norm === '') {
            return false;
        }

        return in_array($norm, [
            'none',
            'no',
            'null',
            'n/a',
            'na',
            '-',
            'tbd',
            'unset',
            'not set',
            'no deadline',
            'no_deadline',
            'no deadline yet',
            'without deadline',
            'open-ended',
            'open ended',
        ], true);
    }

    protected function buildOversightThreadUrl(int $threadId): string
    {
        return '/command-center?tab=oversight&thread=' . $threadId;
    }

    protected function parseOperatingHoursFutureDeadline(string $raw, Carbon $now, bool $isUrgent): Carbon
    {
        $parsed = $this->opsTaskCreator->parseFutureDeadline($raw, $now)->copy()->timezone(OpsAuditService::TIMEZONE);

        return $this->snapToOperatingHoursFuture($parsed, $now, $isUrgent);
    }

    protected function snapToOperatingHoursFuture(Carbon $candidate, Carbon $now, bool $isUrgent): Carbon
    {
        $parsed = $candidate->copy()->timezone(OpsAuditService::TIMEZONE);

        // Snap pre-opening deadlines (00:00–09:59 AST) to salon operating hours (10:00 AM urgent / 12:00 PM standard)
        if ($parsed->hour < EaManagementChatService::BRANCH_OPENING_HOUR_AST) {
            $parsed = $parsed->copy()->setTime($isUrgent ? 10 : 12, 0, 0);
        } elseif ($parsed->hour >= OpsTaskCreator::BRANCH_CLOSING_HOUR_AST) {
            $parsed = $parsed->copy()->addDay()->setTime($isUrgent ? 10 : 12, 0, 0);
        }

        if ($parsed->lte($now)) {
            return $this->chatService->computeRealisticFutureDueAt($now, $isUrgent ? 2 : 4, $isUrgent);
        }

        return $parsed;
    }
}
