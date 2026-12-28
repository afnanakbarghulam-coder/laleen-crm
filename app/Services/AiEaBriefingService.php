<?php

namespace App\Services;

use App\Models\AiEaLog;
use App\Models\AiEaNudge;
use App\Models\AiEaStaffMapping;
use App\Models\TelegramConfig;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Orchestrates scheduled Executive Briefs, HQ Topic Kickoffs,
 * 2-Strike Accountability Nudges, and Escalation workflows for @Laleen_bot.
 */
class AiEaBriefingService
{
    public const STRIKE_COOLDOWN_HOURS = 4;

    public function __construct(
        private readonly OpsAuditService $auditService,
        private readonly GeminiEaService $geminiService,
        private readonly TelegramBotService $telegramService
    ) {
    }

    /**
     * Build standard inline action buttons for any nudge or kickoff card.
     *
     * @return array<string, mixed>
     */
    public static function inlineKeyboardForNudge(AiEaNudge $nudge): array
    {
        return [
            'inline_keyboard' => [
                [
                    ['text' => '✅ Mark Done', 'callback_data' => "ea:done:{$nudge->id}"],
                    ['text' => '⏳ Update ETA', 'callback_data' => "ea:eta:{$nudge->id}"],
                    ['text' => '⚠️ Blocked', 'callback_data' => "ea:blocked:{$nudge->id}"],
                ],
            ],
        ];
    }

    /**
     * 09:00 Asia/Qatar — Morning Executive Brief (Owner DM) + Daily Kickoffs (HQ Topics).
     *
     * @return array<string, mixed>
     */
    public function runMorningBrief(bool $dryRun = false, bool $ownerOnly = false): array
    {
        $config = TelegramConfig::current();
        $audit = $this->auditService->runFullAudit();
        $brief = $this->geminiService->generateExecutiveBrief('morning', $audit, AiEaLog::CHANNEL_CRON);

        $ownerSent = false;
        $ownerError = null;
        $topicKickoffs = [];

        if (! $dryRun && $config->bot_enabled && $config->owner_chat_id) {
            $sendRes = $this->telegramService->sendMessage($config->owner_chat_id, $brief['text']);
            $ownerSent = $sendRes['ok'];
            $ownerError = $sendRes['error'];
        }

        if (! $ownerOnly) {
            $topicKickoffs = $this->dispatchDailyTopicKickoffs($config, $audit, $dryRun);
        }

        return [
            'type' => 'morning',
            'dry_run' => $dryRun,
            'model_used' => $brief['model_used'],
            'tokens_in' => $brief['tokens_in'],
            'tokens_out' => $brief['tokens_out'],
            'owner_brief_html' => $brief['text'],
            'owner_sent' => $ownerSent,
            'owner_error' => $ownerError,
            'topic_kickoffs' => $topicKickoffs,
            'audit' => $audit,
        ];
    }

    /**
     * 21:30 Asia/Qatar — Evening Executive Wrap-Up (Owner DM).
     *
     * @return array<string, mixed>
     */
    public function runEveningBrief(bool $dryRun = false): array
    {
        $config = TelegramConfig::current();
        $audit = $this->auditService->runFullAudit();
        $brief = $this->geminiService->generateExecutiveBrief('evening', $audit, AiEaLog::CHANNEL_CRON);

        $ownerSent = false;
        $ownerError = null;

        if (! $dryRun && $config->bot_enabled && $config->owner_chat_id) {
            $sendRes = $this->telegramService->sendMessage($config->owner_chat_id, $brief['text']);
            $ownerSent = $sendRes['ok'];
            $ownerError = $sendRes['error'];
        }

        return [
            'type' => 'evening',
            'dry_run' => $dryRun,
            'model_used' => $brief['model_used'],
            'tokens_in' => $brief['tokens_in'],
            'tokens_out' => $brief['tokens_out'],
            'owner_brief_html' => $brief['text'],
            'owner_sent' => $ownerSent,
            'owner_error' => $ownerError,
            'audit' => $audit,
        ];
    }

    /**
     * 14:00 & 18:00 Asia/Qatar — Accountability Nudge & 2-Strike Escalation Engine.
     *
     * Escalation Ladder:
     *   - Strike 1: Friendly tag in the relevant HQ topic with inline buttons.
     *   - Strike 2 (>= 4h later, still open): Final warning tag before escalation.
     *   - Escalation (Strike 2 unanswered >= 4h later): Concise breach card to `escalations` topic + immediate Owner DM alert.
     *
     * @return array<string, mixed>
     */
    public function runAccountabilityNudgeCycle(bool $dryRun = false, ?Carbon $nowQatar = null): array
    {
        $now = ($nowQatar ? $nowQatar->copy()->timezone(OpsAuditService::TIMEZONE) : now(OpsAuditService::TIMEZONE));
        $config = TelegramConfig::current();
        $audit = $this->auditService->runFullAudit($now);
        $cooldownCutoff = $now->copy()->subHours(self::STRIKE_COOLDOWN_HOURS);

        $candidates = $this->collectAccountabilityCandidates($audit, $now);
        $actions = [
            'strike_1' => [],
            'strike_2' => [],
            'escalated' => [],
            'skipped_owner_escalation' => [],
            'skipped_cooldown' => 0,
        ];

        foreach ($candidates as $cand) {
            $nudge = $this->findOrInitializeNudge($cand);

            // Already resolved or already escalated
            if (! $nudge->isOpen()) {
                continue;
            }

            // Enforce 4-hour cooldown between strikes/escalation
            if ($nudge->exists && $nudge->strike_count >= 1 && $nudge->last_nudged_at && $nudge->last_nudged_at->gt($cooldownCutoff)) {
                $actions['skipped_cooldown']++;
                continue;
            }

            $staff = $nudge->assigned_staff_id ? AiEaStaffMapping::with('user:id,name')->find($nudge->assigned_staff_id) : null;
            $mention = $staff ? $staff->telegramMentionHtml() : ('<b>' . e($cand['assignee_label']) . '</b>');
            $isOwnerOwned = $this->isOwnerOwnedItem($config, $staff, $cand);

            if ($nudge->strike_count === 0) {
                // STRIKE 1: Friendly check-in in HQ topic with inline buttons
                $nudge->strike_count = 1;
                $nudge->status = AiEaNudge::STATUS_PENDING;
                $nudge->last_nudged_at = $now;

                if (! $dryRun) {
                    $nudge->save();
                    $msgHtml = $this->formatStrikeMessageHtml(1, $mention, $cand, $nudge, $isOwnerOwned);
                    $sent = $this->sendToTopic($config, $nudge->topic_key, $msgHtml, self::inlineKeyboardForNudge($nudge));
                    if ($sent['ok']) {
                        $nudge->update([
                            'telegram_chat_id' => $config->hq_group_id,
                            'telegram_message_id' => $sent['message_id'],
                        ]);
                    }
                }

                $actions['strike_1'][] = [
                    'nudge_id' => $nudge->id,
                    'title' => $cand['title'],
                    'topic_key' => $cand['topic_key'],
                    'assignee' => $cand['assignee_label'],
                ];
            } elseif ($nudge->strike_count === 1) {
                // STRIKE 2: Final warning before escalation (or soft reminder for Owner-owned items)
                $nudge->strike_count = 2;
                $nudge->last_nudged_at = $now;

                if (! $dryRun) {
                    $nudge->save();
                    $msgHtml = $this->formatStrikeMessageHtml(2, $mention, $cand, $nudge, $isOwnerOwned);
                    $sent = $this->sendToTopic($config, $nudge->topic_key, $msgHtml, self::inlineKeyboardForNudge($nudge));
                    if ($sent['ok']) {
                        $nudge->update([
                            'telegram_chat_id' => $config->hq_group_id,
                            'telegram_message_id' => $sent['message_id'],
                        ]);
                    }
                }

                $actions['strike_2'][] = [
                    'nudge_id' => $nudge->id,
                    'title' => $cand['title'],
                    'topic_key' => $cand['topic_key'],
                    'assignee' => $cand['assignee_label'],
                ];
            } else {
                // ESCALATION: Skip redundant 2-strike escalation DMs to Owner when the overdue item belongs to Afnan himself
                if ($isOwnerOwned) {
                    $nudge->last_nudged_at = $now;
                    if (! $dryRun) {
                        $nudge->save();
                        $this->geminiService->recordLog(
                            direction: AiEaLog::DIRECTION_OUT,
                            channel: AiEaLog::CHANNEL_CRON,
                            modelUsed: 'escalation:owner-self-skipped',
                            promptSummary: 'Skipped self-escalation: ' . Str::limit($cand['title'], 140),
                            responseSummary: 'Item belongs to Owner (Afnan); skipped redundant 2-strike Owner DM escalation (surfaced in Executive Briefs).',
                            tokensIn: 0,
                            tokensOut: 0
                        );
                    }

                    $actions['skipped_owner_escalation'][] = [
                        'nudge_id' => $nudge->id,
                        'title' => $cand['title'],
                        'topic_key' => $cand['topic_key'],
                        'assignee' => $cand['assignee_label'],
                    ];
                    continue;
                }

                // ESCALATION (non-owner staff): Strike 2 remained unanswered -> Escalations topic + immediate Owner DM
                $nudge->status = AiEaNudge::STATUS_ESCALATED;
                $nudge->escalated_at = $now;
                $nudge->last_nudged_at = $now;

                if (! $dryRun) {
                    $nudge->save();
                    $breachHtml = $this->formatEscalationCardHtml($mention, $cand, $nudge);
                    $this->sendToTopic($config, 'escalations', $breachHtml);

                    if ($config->bot_enabled && $config->owner_chat_id) {
                        $this->telegramService->sendMessage($config->owner_chat_id, $breachHtml);
                    }

                    $this->geminiService->recordLog(
                        direction: AiEaLog::DIRECTION_OUT,
                        channel: AiEaLog::CHANNEL_CRON,
                        modelUsed: 'escalation:2-strike',
                        promptSummary: '2-Strike Escalation: ' . Str::limit($cand['title'], 140),
                        responseSummary: 'Posted breach card to escalations topic and Owner DM.',
                        tokensIn: 0,
                        tokensOut: 0
                    );
                }

                $actions['escalated'][] = [
                    'nudge_id' => $nudge->id,
                    'title' => $cand['title'],
                    'topic_key' => $cand['topic_key'],
                    'assignee' => $cand['assignee_label'],
                ];
            }
        }

        return [
            'dry_run' => $dryRun,
            'evaluated_candidates' => count($candidates),
            'actions' => $actions,
        ];
    }

    /**
     * Immediately escalate a staff-reported blocker (`⚠️ Blocked`) to the `escalations` topic + Owner DM.
     */
    public function escalateBlockerImmediately(AiEaNudge $nudge, string $reportedBy, ?string $blockerDetail = null): void
    {
        $config = TelegramConfig::current();
        $nudge->update([
            'status' => AiEaNudge::STATUS_ESCALATED,
            'escalated_at' => now(OpsAuditService::TIMEZONE),
            'review_remark' => $blockerDetail ?: $nudge->review_remark,
        ]);

        $title = e((string) ($nudge->title ?: ('Ops Task #' . $nudge->ops_task_id)));
        $detailLine = $blockerDetail ? ('\n• <b>Details:</b> ' . e($blockerDetail)) : '';
        $html = "🚨 <b>BLOCKER ESCALATION</b>\n"
            . "• <b>Item:</b> {$title}\n"
            . "• <b>Category:</b> " . e(AiEaNudge::CATEGORIES[$nudge->category] ?? $nudge->category) . "\n"
            . "• <b>Flagged by:</b> " . e($reportedBy)
            . ($blockerDetail ? ("\n• <b>Details:</b> " . e($blockerDetail)) : '') . "\n"
            . "• <b>Recommended Action:</b> Review and unblock directly with the assignee.";

        $this->sendToTopic($config, 'escalations', $html);

        if ($config->bot_enabled && $config->owner_chat_id) {
            $this->telegramService->sendMessage($config->owner_chat_id, $html);
        }

        $this->geminiService->recordLog(
            direction: AiEaLog::DIRECTION_OUT,
            channel: AiEaLog::CHANNEL_TOPIC,
            modelUsed: 'escalation:blocked-button',
            promptSummary: "Blocker flagged by {$reportedBy}: {$nudge->title}",
            responseSummary: Str::limit($blockerDetail ?: 'Immediate blocker escalation sent.', 240)
        );
    }

    /**
     * Dispatch morning kickoff summaries into each bound HQ topic.
     *
     * @param  array<string, mixed>  $audit
     * @return array<string, array<string, mixed>>
     */
    protected function dispatchDailyTopicKickoffs(TelegramConfig $config, array $audit, bool $dryRun): array
    {
        $results = [];
        $todayStr = $audit['meta']['date'];

        // 1. chat_leads topic -> Zoya & Areeba
        $chatAgents = AiEaStaffMapping::where('active', true)->where('role', 'chat_agent')->get();
        $chatMentions = $chatAgents->isNotEmpty()
            ? $chatAgents->map(fn (AiEaStaffMapping $s) => $s->telegramMentionHtml())->implode(' ')
            : '<b>Zoya &amp; Areeba</b>';

        $leads = $audit['chat_leads'];
        $chatMsg = "💬 <b>Daily Chat &amp; Leads Kickoff ({$audit['meta']['date_label']})</b>\n"
            . "{$chatMentions}\n\n"
            . "• Follow-ups due today: <b>{$leads['due_today_count']}</b>\n"
            . "• Overdue pending leads: <b>{$leads['overdue_count']}</b>\n"
            . "• Stalled &gt;24h: <b>{$leads['stalled_24h_count']}</b>\n"
            . "• Unscheduled bookings queue: <b>{$leads['unscheduled_bookings_count']}</b>\n\n"
            . 'Please clear due-today follow-ups before 2:00 PM AST and log outcomes in CRM.';

        $results['chat_leads'] = [
            'preview_html' => $chatMsg,
            'sent' => false,
        ];
        if (! $dryRun) {
            $sent = $this->sendToTopic($config, 'chat_leads', $chatMsg);
            $results['chat_leads']['sent'] = $sent['ok'];
        }

        // 2. content_offers topic -> Afnan (Social Media Editor) & B2B Partner
        $contentStaff = AiEaStaffMapping::where('active', true)->whereIn('role', ['social_editor', 'b2b_partner'])->get();
        $contentMentions = $contentStaff->isNotEmpty()
            ? $contentStaff->map(fn (AiEaStaffMapping $s) => $s->telegramMentionHtml())->implode(' ')
            : '<b>Afnan &amp; B2B Partner</b>';

        $content = $audit['content_and_offers'];
        $salonSt = $content['today_stories']['laleen_beauty_salon'] ?? [];
        $ritualsSt = $content['today_stories']['laleen_rituals'] ?? [];
        $salonRl = $content['today_reels']['laleen_beauty_salon'] ?? [];
        $salonExec = $content['content_execution']['laleen_beauty_salon'] ?? [];
        $ritualsExec = $content['content_execution']['laleen_rituals'] ?? [];

        $salonExecLine = ($salonExec['due_total'] ?? 0) > 0
            ? number_format((float) ($salonExec['execution_pct'] ?? 0), 1) . '% ' . ($salonExec['status_label'] ?? '') . ' (' . (int) ($salonExec['overdue_total'] ?? 0) . ' overdue)'
            : 'Scheduled';
        $ritualsExecLine = ($ritualsExec['due_total'] ?? 0) > 0
            ? number_format((float) ($ritualsExec['execution_pct'] ?? 0), 1) . '% ' . ($ritualsExec['status_label'] ?? '') . ' (' . (int) ($ritualsExec['overdue_total'] ?? 0) . ' overdue)'
            : 'Scheduled';

        $contentMsg = "🎬 <b>Daily Content &amp; Offers Kickoff ({$audit['meta']['date_label']})</b>\n"
            . "{$contentMentions}\n\n"
            . '• Execution to Date — Salon: <b>' . e($salonExecLine) . '</b> · Rituals: <b>' . e($ritualsExecLine) . "</b>\n"
            . '• Salon Stories today: <b>' . (int) ($salonSt['published_count'] ?? 0) . '/' . (int) ($salonSt['scheduled_count'] ?? 0) . '</b>'
            . (! empty($salonSt['theme']) ? ' (' . e((string) $salonSt['theme']) . ')' : '') . "\n"
            . '• Salon Reels today: <b>' . (int) ($salonRl['published_count'] ?? 0) . '/' . (int) ($salonRl['scheduled_count'] ?? 0) . "</b>\n"
            . '• Rituals Stories today: <b>' . (int) ($ritualsSt['published_count'] ?? 0) . '/' . (int) ($ritualsSt['scheduled_count'] ?? 0) . "</b>\n"
            . '• Red Offers needing updates: <b>' . count($content['red_offers'] ?? []) . '</b> · Yellow Offers: <b>' . count($content['amber_offers'] ?? []) . "</b>\n"
            . '• Paid-Ad Content Alignment flags: <b>' . count($content['paid_ads_alignment_flags'] ?? []) . '</b>';

        $results['content_offers'] = [
            'preview_html' => $contentMsg,
            'sent' => false,
        ];
        if (! $dryRun) {
            $sent = $this->sendToTopic($config, 'content_offers', $contentMsg);
            $results['content_offers']['sent'] = $sent['ok'];
        }

        // 3. Branch & Ops Tracker reminders (`old_airport` / `al_wakrah`)
        foreach (['old_airport' => 'Old Airport', 'al_wakrah' => 'Al Wakrah'] as $topicKey => $branchLabel) {
            $branchOverdue = array_values(array_filter(
                $audit['ops_tracker']['overdue_items'] ?? [],
                fn (array $item) => ($item['topic_key'] ?? '') === $topicKey
            ));
            $bPipeKey = $topicKey === 'al_wakrah' ? 'wakrah' : 'old_airport';
            $bStats = $audit['branch_and_kpi_pipeline']['today_bookings'][$bPipeKey] ?? [];
            $coord = AiEaStaffMapping::findActiveByNameOrRole(null, 'sales_coordinator');
            $coordMention = $coord ? $coord->telegramMentionHtml() : '<b>Laden</b>';

            $branchMsg = "📍 <b>{$branchLabel} Morning Pulse ({$audit['meta']['date_label']})</b>\n"
                . "{$coordMention}\n\n"
                . '• Today\'s bookings: <b>' . (int) ($bStats['total_bookings'] ?? 0) . '</b> (<b>' . number_format((float) ($bStats['booked_revenue_qar'] ?? 0), 0) . " QAR</b>)\n"
                . '• Overdue Ops Tracker items: <b>' . count($branchOverdue) . '</b>';

            foreach (array_slice($branchOverdue, 0, 3) as $bo) {
                $branchMsg .= "\n  – #" . (int) $bo['id'] . ' ' . e((string) $bo['title']);
            }

            $results[$topicKey] = [
                'preview_html' => $branchMsg,
                'sent' => false,
            ];
            if (! $dryRun) {
                $sent = $this->sendToTopic($config, $topicKey, $branchMsg);
                $results[$topicKey]['sent'] = $sent['ok'];
            }
        }

        return $results;
    }

    /**
     * Gather actionable items eligible for Strike 1 / Strike 2 / Escalation.
     *
     * @param  array<string, mixed>  $audit
     * @return list<array<string, mixed>>
     */
    protected function collectAccountabilityCandidates(array $audit, Carbon $nowQatar): array
    {
        $todayStr = $nowQatar->toDateString();
        $candidates = [];

        // 1. Overdue Ops Tracker items
        foreach (array_slice($audit['ops_tracker']['overdue_items'] ?? [], 0, 8) as $item) {
            $firstAssignee = $item['assigned_names'][0] ?? 'Ops Team';
            $staff = AiEaStaffMapping::findActiveByNameOrRole($firstAssignee, 'sales_coordinator');
            $candidates[] = [
                'ops_task_id' => (int) $item['id'],
                'reference_key' => 'ops_task:' . (int) $item['id'],
                'category' => 'ops_tracker',
                'title' => (string) $item['title'],
                'detail' => "Overdue by {$item['hours_overdue']}h (Scope: {$item['scope']}). Completion requires a concrete review remark.",
                'topic_key' => (string) ($item['topic_key'] ?: 'chat_leads'),
                'assigned_staff_id' => $staff?->id,
                'assignee_label' => $staff?->name ?? $firstAssignee,
                'assigned_user_ids' => $item['assigned_user_ids'] ?? [],
            ];
        }

        // 2. Stalled / overdue Chat Leads per agent
        foreach ($audit['chat_leads']['by_agent'] ?? [] as $agentRow) {
            $overdueCnt = (int) ($agentRow['overdue'] ?? 0);
            $stalledCnt = (int) ($agentRow['stalled_24h'] ?? 0);
            if ($overdueCnt <= 0 && $stalledCnt <= 0) {
                continue;
            }
            $agentName = (string) $agentRow['agent'];
            $staff = AiEaStaffMapping::findActiveByNameOrRole($agentName, 'chat_agent');
            $candidates[] = [
                'ops_task_id' => null,
                'reference_key' => 'chat_leads:' . Str::slug($agentName) . ':' . $todayStr,
                'category' => 'chat_leads',
                'title' => "{$agentName} — {$overdueCnt} overdue & {$stalledCnt} stalled leads",
                'detail' => "Please follow up and log updated status/remarks in CRM Leads.",
                'topic_key' => 'chat_leads',
                'assigned_staff_id' => $staff?->id,
                'assignee_label' => $staff?->name ?? $agentName,
            ];
        }

        // 3. Today's unpublished Stories / Reels -> Afnan (Social Media Editor)
        $socialEditor = AiEaStaffMapping::findActiveByNameOrRole('Afnan', 'social_editor');
        foreach ($audit['content_and_offers']['today_stories'] ?? [] as $brandKey => $st) {
            $unpublished = (int) ($st['scheduled_count'] ?? 0) - (int) ($st['published_count'] ?? 0);
            if ($unpublished > 0) {
                $brandLabel = (string) ($st['brand_label'] ?? $brandKey);
                $candidates[] = [
                    'ops_task_id' => null,
                    'reference_key' => "content_stories:{$brandKey}:{$todayStr}",
                    'category' => 'content_delivery',
                    'title' => "{$brandLabel} — {$unpublished} Stories still unpublished today",
                    'detail' => "Currently {$st['published_count']}/{$st['scheduled_count']} published. Update statuses in Monthly Content Calendar.",
                    'topic_key' => 'content_offers',
                    'assigned_staff_id' => $socialEditor?->id,
                    'assignee_label' => $socialEditor?->name ?? 'Afnan',
                ];
            }
        }

        // 4. Red Offers / Paid Ads Alignment Flags -> B2B Partner / Afnan (Social Media Editor)
        $b2b = AiEaStaffMapping::findActiveByNameOrRole(null, 'b2b_partner');
        foreach (array_slice($audit['content_and_offers']['red_offers'] ?? [], 0, 3) as $redOffer) {
            $missingStr = implode(', ', $redOffer['missing_items'] ?? []);
            $targetStaff = ! empty($redOffer['includes_paid_ads']) ? ($b2b ?: $socialEditor) : $socialEditor;
            $candidates[] = [
                'ops_task_id' => null,
                'reference_key' => 'red_offer:' . (int) $redOffer['id'] . ':' . $todayStr,
                'category' => ! empty($redOffer['includes_paid_ads']) ? 'paid_ads' : 'content_delivery',
                'title' => "Red Offer: {$redOffer['title']}",
                'detail' => "Missing required readiness items: {$missingStr}.",
                'topic_key' => 'content_offers',
                'assigned_staff_id' => $targetStaff?->id,
                'assignee_label' => $targetStaff?->name ?? 'Afnan',
            ];
        }

        return $candidates;
    }

    /**
     * @param  array<string, mixed>  $cand
     */
    protected function findOrInitializeNudge(array $cand): AiEaNudge
    {
        if (! empty($cand['ops_task_id'])) {
            $existing = AiEaNudge::where('ops_task_id', (int) $cand['ops_task_id'])
                ->orderByDesc('id')
                ->first();
            if ($existing) {
                return $existing;
            }
        }

        if (! empty($cand['reference_key'])) {
            $existing = AiEaNudge::where('reference_key', (string) $cand['reference_key'])
                ->orderByDesc('id')
                ->first();
            if ($existing) {
                return $existing;
            }
        }

        return new AiEaNudge([
            'ops_task_id' => $cand['ops_task_id'],
            'reference_key' => $cand['reference_key'],
            'category' => $cand['category'],
            'title' => Str::limit((string) $cand['title'], 250),
            'assigned_staff_id' => $cand['assigned_staff_id'],
            'topic_key' => $cand['topic_key'],
            'strike_count' => 0,
            'status' => AiEaNudge::STATUS_PENDING,
        ]);
    }

    /**
     * Determine whether an accountability item belongs to the Owner (Afnan) himself,
     * so we never fire redundant 2-strike escalation DMs to the Owner about his own tasks.
     *
     * @param  array<string, mixed>  $cand
     */
    protected function isOwnerOwnedItem(TelegramConfig $config, ?AiEaStaffMapping $staff, array $cand = []): bool
    {
        if ($staff !== null) {
            if ($staff->role === 'owner') {
                return true;
            }

            if ($config->owner_chat_id !== null && $staff->telegram_user_id !== null
                && (int) $staff->telegram_user_id === (int) $config->owner_chat_id) {
                return true;
            }

            $staffName = strtolower(trim((string) $staff->name));
            if ($staffName !== '' && str_contains($staffName, 'afnan')) {
                return true;
            }

            $linkedUserName = strtolower(trim((string) ($staff->user?->name ?? '')));
            if ($linkedUserName !== '' && str_contains($linkedUserName, 'afnan')) {
                return true;
            }

            if ($staff->user_id !== null) {
                $ownerMappedUserIds = AiEaStaffMapping::where('role', 'owner')
                    ->whereNotNull('user_id')
                    ->pluck('user_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
                if (in_array((int) $staff->user_id, $ownerMappedUserIds, true)) {
                    return true;
                }
            }
        }

        $assigneeLabel = strtolower(trim((string) ($cand['assignee_label'] ?? '')));
        if ($assigneeLabel !== '' && str_contains($assigneeLabel, 'afnan')) {
            return true;
        }

        $assignedUserIds = array_map('intval', (array) ($cand['assigned_user_ids'] ?? []));
        if (! empty($assignedUserIds)) {
            $ownerUserIds = AiEaStaffMapping::where(function ($q) use ($config) {
                $q->where('role', 'owner')
                    ->orWhereRaw('LOWER(name) LIKE ?', ['%afnan%']);
                if ($config->owner_chat_id !== null) {
                    $q->orWhere('telegram_user_id', (int) $config->owner_chat_id);
                }
            })
                ->whereNotNull('user_id')
                ->pluck('user_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            if (! empty(array_intersect($assignedUserIds, $ownerUserIds))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $cand
     */
    protected function formatStrikeMessageHtml(
        int $strike,
        string $mentionHtml,
        array $cand,
        AiEaNudge $nudge,
        bool $isOwnerOwned = false
    ): string {
        if ($strike === 1) {
            $badge = '🔔 <b>Check-In (Strike 1/2)</b>';
        } elseif ($isOwnerOwned) {
            $badge = '🔔 <b>Second Reminder (2/2)</b>';
        } else {
            $badge = '⚠️ <b>Final Warning Before Escalation (Strike 2/2)</b>';
        }

        $footerLine = '';
        if ($strike === 2) {
            $footerLine = $isOwnerOwned
                ? "<i>Tracked in your next Executive Brief (no redundant Owner DM escalation).</i>\n"
                : "<i>No response within 4 hours will automatically escalate to Owner DM &amp; Escalations.</i>\n";
        }

        return "{$badge}\n"
            . "{$mentionHtml}\n"
            . '• <b>Item:</b> ' . e((string) $cand['title']) . "\n"
            . '• <b>Status:</b> ' . e((string) $cand['detail']) . "\n"
            . $footerLine
            . 'Use a button below or reply directly to this message.';
    }

    /**
     * @param  array<string, mixed>  $cand
     */
    protected function formatEscalationCardHtml(string $mentionHtml, array $cand, AiEaNudge $nudge): string
    {
        return "🚨 <b>2-STRIKE ESCALATION BREACH</b>\n"
            . '• <b>Item:</b> ' . e((string) $cand['title']) . "\n"
            . "• <b>Owner / Assignee:</b> {$mentionHtml}\n"
            . '• <b>Bottleneck:</b> ' . e((string) $cand['detail']) . "\n"
            . '• <b>Strikes:</b> 2/2 unanswered (&gt;4h since Strike 2)' . "\n"
            . '• <b>Recommended Action:</b> Direct follow-up with assignee or reassign immediately.';
    }

    /**
     * @param  array<string, mixed>|null  $replyMarkup
     * @return array{ok: bool, message_id: int|null, error: string|null}
     */
    protected function sendToTopic(TelegramConfig $config, ?string $topicKey, string $html, ?array $replyMarkup = null): array
    {
        if (! $config->bot_enabled || ! $config->hq_group_id || ! $topicKey) {
            return ['ok' => false, 'message_id' => null, 'error' => 'HQ group or topic not bound.'];
        }

        $threadId = $config->topicThreadId($topicKey);
        if ($threadId === null) {
            return ['ok' => false, 'message_id' => null, 'error' => "Topic {$topicKey} is not bound."];
        }

        $res = $this->telegramService->sendMessage($config->hq_group_id, $html, $threadId, $replyMarkup);

        return [
            'ok' => $res['ok'],
            'message_id' => $res['message_id'],
            'error' => $res['error'],
        ];
    }
}
