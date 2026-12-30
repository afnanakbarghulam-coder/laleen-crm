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
        ?Carbon $dueAtOverride = null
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
        // Only EA's 6 direct reports (`Ahana`, `Rhea`, `Laden`, `Ayan`, `Minal`, `Shaukat`) may receive
        // EA Inbox threads. Any attempt targeting a Chat Agent routes automatically to Laden Khan;
        // any attempt targeting branch floor staff routes automatically to Ahana (Old Airport) or Rhea (Al Wakrah).
        $resolved = $this->chainOfCommand->resolveRecipientForTarget($cleanStaff, $now);
        if (! ($resolved['ok'] ?? false) || ! ($resolved['recipient'] instanceof User)) {
            return [
                'ok' => false,
                'error' => (string) ($resolved['error'] ?? "Could not resolve an authorized direct report for \"{$cleanStaff}\"."),
            ];
        }

        /** @var User $targetUser */
        $targetUser = $resolved['recipient'];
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

        $dueAt = $dueAtOverride
            ? $this->snapToOperatingHoursFuture($dueAtOverride, $now, $isUrgent)
            : ($cleanDeadline !== ''
                ? $this->parseOperatingHoursFutureDeadline($cleanDeadline, $now, $isUrgent)
                : $this->chatService->computeRealisticFutureDueAt($now, $isUrgent ? 2 : 4, $isUrgent));

        $dueLabel = $dueAt->copy()->timezone(OpsAuditService::TIMEZONE)->format('D, j M Y · g:i A') . ' AST';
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
                $openingBody = "Hi {$firstName} — routing this follow-up regarding {$requestedSubject} through you per Chain of Command: {$cleanTitle}. Please address this with {$requestedSubject} and confirm once completed by {$dueLabel}.";
            }
        } else {
            $openingBody = $cleanDirective !== ''
                ? $cleanDirective
                : "Hi {$firstName} — Afnan asked me to track this directly with you: {$cleanTitle}. Please reply here with your exact update and confirm once complete by {$dueLabel}.";
        }

        if (! str_contains(strtolower($openingBody), 'ast') && ! str_contains(strtolower($openingBody), strtolower($dueAt->format('g:i')))) {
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

        $summary = $routedViaManager && is_string($requestedSubject)
            ? sprintf(
                'Per Chain of Command, routed %s follow-up to %s — opened EA Management Inbox thread #%d: "%s" (%s priority), due %s.',
                $requestedSubject,
                $targetUser->name,
                (int) $thread->id,
                $thread->title,
                $priority,
                $dueLabel
            )
            : sprintf(
                'Opened EA Management Inbox thread #%d for %s: "%s" (%s priority), due %s.',
                (int) $thread->id,
                $targetUser->name,
                $thread->title,
                $priority,
                $dueLabel
            );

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
            'routed_via_chain_of_command' => $routedViaManager,
            'requested_subject' => $requestedSubject,
            'routing_reason' => $routingReason,
            'tool' => 'create_ea_management_thread',
            'thread_id' => (int) $thread->id,
            'summary' => $summary,
            'spoken_summary' => $summary,
            'thread' => [
                'id' => (int) $thread->id,
                'staff_user_id' => (int) $targetUser->id,
                'staff_name' => (string) $targetUser->name,
                'pronouns' => EaRosterAndKpiTelemetryService::resolvePronouns((string) $targetUser->name),
                'title' => (string) $thread->title,
                'category' => $category,
                'priority' => $priority,
                'status' => $thread->status,
                'idempotency_key' => $cleanIdempotencyKey,
                'routed_via_chain_of_command' => $routedViaManager,
                'requested_subject' => $requestedSubject,
                'due_at' => $dueAt->toIso8601String(),
                'due_label' => $dueLabel,
            ],
        ];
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
