<?php

namespace App\Services\Ea;

use App\Models\AiEaLog;
use App\Models\OpsActionItem;
use App\Models\User;
use App\Services\GeminiEaService;
use App\Services\OpsAuditService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Shared Ops Tracker creation service used by both CRM Assistant Chat
 * (`LaleenCommandCenterService::create_ops_task`) and MeetStream MIA Voice Agent
 * (`MeetStreamToolController::createOpsTask`).
 *
 * Guarantees every logged deadline is strictly in the future (Asia/Qatar AST)
 * and defaults urgent/past-closing-time (after 22:00 AST) deadlines cleanly
 * to tomorrow morning.
 */
class OpsTaskCreator
{
    public const BRANCH_CLOSING_HOUR_AST = 22;

    public function __construct(
        private readonly GeminiEaService $geminiEa
    ) {
    }

    /**
     * Create a real `OpsActionItem` record and return structured metadata with the real `task_id`.
     *
     * @return array<string, mixed>
     */
    public function create(
        string $title,
        string $owner,
        string $deadlineRaw,
        string $branchRaw = '',
        string $priorityRaw = 'normal',
        string $notesRaw = '',
        string $sourceLabel = 'AI Chief of Staff',
        string $modelUsed = 'ea:create_ops_task',
        ?Carbon $nowQatar = null
    ): array {
        $cleanTitle = trim($title);
        $cleanOwner = trim($owner);
        $cleanDeadline = trim($deadlineRaw);

        if ($cleanTitle === '' || $cleanOwner === '' || $cleanDeadline === '') {
            return [
                'ok' => false,
                'error' => 'title, owner, and deadline are required.',
            ];
        }

        if (! Schema::hasTable('ops_action_items')) {
            return [
                'ok' => false,
                'error' => 'ops_action_items table is unavailable.',
            ];
        }

        $now = ($nowQatar ? $nowQatar->copy()->timezone(OpsAuditService::TIMEZONE) : now(OpsAuditService::TIMEZONE));
        $dueAt = $this->parseFutureDeadline($cleanDeadline, $now);
        $slaHours = max(1, (int) ceil($now->diffInMinutes($dueAt, false) / 60));

        $scope = $this->mapBranchToOpsScope($branchRaw, $cleanOwner);
        $priority = strtolower(trim($priorityRaw)) === 'urgent' ? 'urgent' : 'normal';

        $matchedUserIds = [];
        if (Schema::hasTable('users')) {
            $matchedUser = User::query()
                ->whereRaw('LOWER(name) LIKE ?', ['%' . strtolower($cleanOwner) . '%'])
                ->orderBy('id')
                ->first(['id']);
            if ($matchedUser) {
                $matchedUserIds[] = (int) $matchedUser->id;
            }
        }

        $notesParts = [];
        if (trim($notesRaw) !== '') {
            $notesParts[] = trim($notesRaw);
        }
        $notesParts[] = "Deadline requested: {$cleanDeadline} (via {$sourceLabel}).";

        $task = OpsActionItem::create([
            'title' => Str::limit($cleanTitle, 200, ''),
            'notes' => implode(' ', $notesParts),
            'scope' => $scope,
            'priority' => $priority,
            'assigned_user_ids' => $matchedUserIds,
            'assigned_names' => [$cleanOwner],
            'pending_with_name' => $cleanOwner,
            'sla_hours' => $slaHours,
            'ball_assigned_at' => $now,
            'due_at' => $dueAt,
            'week_start_date' => $now->copy()->startOfWeek(Carbon::MONDAY)->toDateString(),
            'is_completed' => false,
        ]);

        $dueLabel = $dueAt->copy()->timezone(OpsAuditService::TIMEZONE)->format('D, j M Y g:i A') . ' AST';
        $summary = sprintf(
            'Created Ops Tracker task #%d: "%s" owned by %s (%s), due %s.',
            (int) $task->id,
            $task->title,
            $cleanOwner,
            $scope,
            $dueLabel
        );

        $this->geminiEa->recordLog(
            direction: AiEaLog::DIRECTION_IN,
            channel: AiEaLog::CHANNEL_DM,
            modelUsed: $modelUsed,
            promptSummary: "{$sourceLabel} create_ops_task: {$task->title} (owner={$cleanOwner}, deadline={$cleanDeadline})",
            responseSummary: $summary
        );

        return [
            'ok' => true,
            'tool' => 'create_ops_task',
            'task_id' => (int) $task->id,
            'summary' => $summary,
            'task' => [
                'id' => (int) $task->id,
                'title' => (string) $task->title,
                'owner' => $cleanOwner,
                'scope' => $scope,
                'priority' => $priority,
                'due_at' => $dueAt->toIso8601String(),
                'due_label' => $dueLabel,
            ],
        ];
    }

    public function mapBranchToOpsScope(string $branchRaw, string $owner): string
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

    /**
     * Parse natural/ISO deadline strings in Asia/Qatar and guarantee the resulting Carbon
     * is strictly in the future (never in the past). If it is past branch closing time
     * (22:00 AST) and a past/same-day time was supplied, snaps cleanly to Tomorrow 10:00 AM AST.
     */
    public function parseFutureDeadline(string $raw, Carbon $now): Carbon
    {
        $clean = trim($raw);
        $lower = strtolower($clean);

        // Relative hour shortcuts: "6h", "24h", "48 hours", "in 4 hours"
        if (preg_match('/^(?:in\s+)?(\d{1,3})\s*(?:h|hr|hrs|hour|hours)$/i', $clean, $m)) {
            return $now->copy()->addHours(max(1, (int) $m[1]));
        }

        // Relative day shortcuts: "2d", "3 days", "in 2 days"
        if (preg_match('/^(?:in\s+)?(\d{1,2})\s*(?:d|day|days)$/i', $clean, $m)) {
            return $now->copy()->addDays(max(1, (int) $m[1]))->setTime(18, 0);
        }

        // Natural "tomorrow morning / noon / afternoon / evening" shortcuts
        if (preg_match('/^tomorrow\s*(?:morning)?$/i', $clean)) {
            return $now->copy()->addDay()->setTime(10, 0);
        }
        if (preg_match('/^tomorrow\s+(?:noon|midday)$/i', $clean)) {
            return $now->copy()->addDay()->setTime(12, 0);
        }

        // Strip trailing timezone abbreviations like "AST", "QAT", "(Asia/Qatar)" before Carbon parsing
        $sanitized = trim((string) preg_replace('/\b(?:AST|QAT|DOHA)\b|\(Asia\/Qatar\)/i', '', $clean));
        $sanitized = trim((string) preg_replace('/\s+/', ' ', $sanitized), " ,.");

        $parsed = null;
        try {
            if (preg_match('/^tomorrow[,\s]+(.+)$/i', $sanitized, $tm)) {
                $base = $now->copy()->addDay();
                $timeParsed = Carbon::parse($tm[1], OpsAuditService::TIMEZONE);
                $parsed = $base->setTime($timeParsed->hour, $timeParsed->minute, 0);
            } elseif (preg_match('/^today[,\s]+(.+)$/i', $sanitized, $td)) {
                $base = $now->copy();
                $timeParsed = Carbon::parse($td[1], OpsAuditService::TIMEZONE);
                $parsed = $base->setTime($timeParsed->hour, $timeParsed->minute, 0);
            } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $sanitized)) {
                $parsed = Carbon::parse($sanitized, OpsAuditService::TIMEZONE)->setTime(18, 0);
            } else {
                $parsed = Carbon::parse($sanitized !== '' ? $sanitized : $clean, OpsAuditService::TIMEZONE);
            }
        } catch (Throwable) {
            $parsed = null;
        }

        if (! $parsed instanceof Carbon) {
            return $now->hour >= self::BRANCH_CLOSING_HOUR_AST
                ? $now->copy()->addDay()->setTime(10, 0)
                : $now->copy()->addHours(24);
        }

        // Strict guard: NEVER return a deadline in the past
        if ($parsed->lte($now)) {
            if ($now->hour >= self::BRANCH_CLOSING_HOUR_AST) {
                return $now->copy()->addDay()->setTime(10, 0);
            }

            $tomorrowSameTime = $now->copy()->addDay()->setTime($parsed->hour, $parsed->minute, 0);
            if ($tomorrowSameTime->gt($now) && $parsed->hour >= 9 && $parsed->hour <= 21) {
                return $tomorrowSameTime;
            }

            return $now->copy()->addDay()->setTime(10, 0);
        }

        return $parsed;
    }
}
