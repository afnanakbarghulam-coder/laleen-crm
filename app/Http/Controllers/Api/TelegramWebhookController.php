<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiEaLog;
use App\Models\AiEaMeeting;
use App\Models\AiEaNudge;
use App\Models\AiEaStaffMapping;
use App\Models\OpsActionItem;
use App\Models\TelegramConfig;
use App\Services\AiEaBriefingService;
use App\Services\Ea\MeetStreamService;
use App\Services\GeminiEaService;
use App\Services\OpsAuditService;
use App\Services\TelegramBotService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class TelegramWebhookController extends Controller
{
    public function __construct(
        private readonly TelegramBotService $telegram,
        private readonly GeminiEaService $gemini,
        private readonly OpsAuditService $auditService,
        private readonly AiEaBriefingService $briefingService,
        private readonly MeetStreamService $meetStream
    ) {
    }

    /**
     * Handle incoming Telegram Bot API webhook updates (`POST /api/telegram/webhook`).
     */
    public function handle(Request $request): JsonResponse
    {
        // Optional secret token verification via X-Telegram-Bot-Api-Secret-Token
        $expectedSecret = trim((string) config('services.telegram.webhook_secret', ''));
        if ($expectedSecret !== '') {
            $providedSecret = (string) $request->header('X-Telegram-Bot-Api-Secret-Token', '');
            if (! hash_equals($expectedSecret, $providedSecret)) {
                return response()->json(['ok' => false, 'message' => 'Invalid webhook secret token.'], 403);
            }
        }

        $config = TelegramConfig::current();
        if (! $config->bot_enabled) {
            return response()->json(['ok' => true, 'ignored' => 'bot_disabled']);
        }

        $payload = $request->all();

        if (! empty($payload['callback_query']) && is_array($payload['callback_query'])) {
            $this->handleCallbackQuery($payload['callback_query'], $config);

            return response()->json(['ok' => true, 'handled' => 'callback_query']);
        }

        $message = $payload['message'] ?? $payload['edited_message'] ?? null;
        if (is_array($message)) {
            $this->handleMessage($message, $config);

            return response()->json(['ok' => true, 'handled' => 'message']);
        }

        return response()->json(['ok' => true, 'handled' => 'ignored']);
    }

    /**
     * Handle standard Telegram messages (commands, Owner DMs, and HQ Topic staff replies).
     *
     * @param  array<string, mixed>  $message
     */
    protected function handleMessage(array $message, TelegramConfig $config): void
    {
        $chat = is_array($message['chat'] ?? null) ? $message['chat'] : [];
        $from = is_array($message['from'] ?? null) ? $message['from'] : [];

        // Ignore messages sent by bots to prevent infinite feedback loops
        if (! empty($from['is_bot'])) {
            return;
        }

        $chatId = isset($chat['id']) ? (int) $chat['id'] : null;
        $chatType = strtolower((string) ($chat['type'] ?? 'private'));
        $chatTitle = trim((string) ($chat['title'] ?? ''));
        $threadId = isset($message['message_thread_id']) ? (int) $message['message_thread_id'] : null;
        $text = trim((string) ($message['text'] ?? ''));

        if ($chatId === null || $text === '') {
            return;
        }

        // Auto-capture HQ group ID if the bot observes activity in "Laleen Ops HQ"
        if (in_array($chatType, ['group', 'supergroup'], true)
            && $config->hq_group_id === null
            && str_contains(strtolower($chatTitle), 'laleen ops hq')) {
            $config->hq_group_id = $chatId;
            $config->save();
        }

        // 1. Slash Commands: /start, /bind_topic, /whoami
        if (str_starts_with($text, '/')) {
            $this->handleSlashCommand($text, $chatId, $chatType, $threadId, $from, $config);

            return;
        }

        // 2. Private Chat -> Owner DM Natural-Language Queries
        if ($chatType === 'private') {
            $this->handlePrivateMessage($chatId, $text, $from, $config);

            return;
        }

        // 3. Group / Forum Topic -> Staff Reply matching open ai_ea_nudges
        if (in_array($chatType, ['group', 'supergroup'], true)) {
            $this->handleTopicReply($message, $chatId, $threadId, $text, $from, $config);
        }
    }

    /**
     * @param  array<string, mixed>  $from
     */
    protected function handleSlashCommand(
        string $text,
        int $chatId,
        string $chatType,
        ?int $threadId,
        array $from,
        TelegramConfig $config
    ): void {
        // Strip optional `@Laleen_bot` suffix on slash commands
        $parts = preg_split('/\s+/', trim($text), 2) ?: [];
        $rawCmd = strtolower(explode('@', (string) ($parts[0] ?? ''))[0]);
        $arg = trim((string) ($parts[1] ?? ''));

        if ($rawCmd === '/start') {
            if ($chatType === 'private') {
                if ($config->owner_chat_id === null) {
                    $config->owner_chat_id = $chatId;
                    $config->save();

                    $this->gemini->recordLog(
                        direction: AiEaLog::DIRECTION_IN,
                        channel: AiEaLog::CHANNEL_DM,
                        modelUsed: 'command:start',
                        promptSummary: "/start bound owner_chat_id={$chatId}",
                        responseSummary: 'Owner DM chat bound automatically.'
                    );

                    $this->telegram->sendMessage(
                        $chatId,
                        "👑 <b>Laleen AI Chief of Staff Active</b>\n\n"
                        . "Your Owner DM chat (<code>{$chatId}</code>) is now bound.\n"
                        . "You will receive Morning (09:00 AST) &amp; Evening (21:30 AST) Executive Briefs and 2-strike escalations here.\n\n"
                        . "<b>Try asking me right now:</b>\n"
                        . "• <i>Who is behind today?</i>\n"
                        . "• <i>Status on Zoya &amp; Areeba leads?</i>\n"
                        . "• <i>Any red offers or unpaid ad gaps?</i>\n\n"
                        . "<b>HQ Group Setup:</b> Inside each topic of <b>Laleen Ops HQ</b>, run:\n"
                        . '<code>/bind_topic old_airport</code> | <code>al_wakrah</code> | <code>chat_leads</code> | <code>content_offers</code> | <code>escalations</code>'
                    );

                    return;
                }

                if ($config->owner_chat_id === $chatId) {
                    $this->telegram->sendMessage(
                        $chatId,
                        "✅ <b>Connected as Owner</b> (<code>{$chatId}</code>).\nAsk me anything about today's ops, leads, offers, content, or branches."
                    );

                    return;
                }

                $uid = (int) ($from['id'] ?? $chatId);
                $username = ! empty($from['username']) ? '@' . e((string) $from['username']) : '(no username)';
                $this->telegram->sendMessage(
                    $chatId,
                    "👋 Hello from <b>@Laleen_bot</b>.\n"
                    . "Your Telegram User ID is <code>{$uid}</code> ({$username}).\n"
                    . 'Share this ID with Admin to link your profile in Laleen CRM.'
                );

                return;
            }

            $this->telegram->sendMessage(
                $chatId,
                '👋 <b>@Laleen_bot</b> is online. Use <code>/bind_topic &lt;key&gt;</code> inside a topic or <code>/whoami</code> to view your Telegram ID.',
                $threadId
            );

            return;
        }

        if ($rawCmd === '/whoami') {
            $uid = (int) ($from['id'] ?? 0);
            $username = trim((string) ($from['username'] ?? ''));
            $fullName = trim(((string) ($from['first_name'] ?? '')) . ' ' . ((string) ($from['last_name'] ?? '')));
            $mapped = AiEaStaffMapping::findByTelegramIdentity($uid, $username);

            $statusLine = $mapped
                ? ('Mapped as <b>' . e($mapped->name) . '</b> (' . e($mapped->roleLabel()) . ')')
                : 'Not yet mapped in CRM (add in <code>/admin/ai-ea</code>)';

            $this->telegram->sendMessage(
                $chatId,
                "🪪 <b>Telegram Identity</b>\n"
                . "• <b>User ID:</b> <code>{$uid}</code>\n"
                . '• <b>Username:</b> ' . ($username !== '' ? '@' . e($username) : '<i>none</i>') . "\n"
                . '• <b>Name:</b> ' . e($fullName !== '' ? $fullName : 'Unknown') . "\n"
                . "• <b>CRM Mapping:</b> {$statusLine}",
                $threadId
            );

            return;
        }

        if ($rawCmd === '/bind_topic') {
            $topicKey = strtolower(trim($arg));
            $validKeys = array_keys(TelegramConfig::TOPIC_KEYS);

            if (! in_array($chatType, ['group', 'supergroup'], true)) {
                $this->telegram->sendMessage(
                    $chatId,
                    '⚠️ Run <code>/bind_topic &lt;key&gt;</code> inside a topic of the <b>Laleen Ops HQ</b> group.'
                );

                return;
            }

            if (! in_array($topicKey, $validKeys, true)) {
                $this->telegram->sendMessage(
                    $chatId,
                    '⚠️ Invalid topic key. Allowed keys: <code>' . implode('</code>, <code>', $validKeys) . '</code>',
                    $threadId
                );

                return;
            }

            $config->hq_group_id = $chatId;
            $config->setTopicThreadId($topicKey, $threadId ?? 0);
            $config->save();

            $label = TelegramConfig::TOPIC_KEYS[$topicKey];
            $this->gemini->recordLog(
                direction: AiEaLog::DIRECTION_IN,
                channel: AiEaLog::CHANNEL_TOPIC,
                modelUsed: 'command:bind_topic',
                promptSummary: "/bind_topic {$topicKey} (group={$chatId}, thread=" . ($threadId ?? 0) . ')',
                responseSummary: "Bound {$label} topic."
            );

            $this->telegram->sendMessage(
                $chatId,
                "✅ Bound topic <b>" . e($label) . "</b> (<code>{$topicKey}</code>)\n"
                . "• <b>HQ Group ID:</b> <code>{$chatId}</code>\n"
                . '• <b>Thread ID:</b> <code>' . ($threadId ?? 0) . '</code>',
                $threadId
            );

            return;
        }

        if ($rawCmd === '/join_meet') {
            if ($chatType !== 'private' || ($config->owner_chat_id !== null && $config->owner_chat_id !== $chatId)) {
                $this->telegram->sendMessage(
                    $chatId,
                    '🔒 <code>/join_meet &lt;meet_url&gt;</code> is restricted to the Owner DM.',
                    $threadId
                );

                return;
            }

            if ($config->owner_chat_id === null) {
                $config->owner_chat_id = $chatId;
                $config->save();
            }

            $argParts = preg_split('/\s+/', trim($arg), 2) ?: [];
            $rawUrl = trim((string) ($argParts[0] ?? ''));
            $customTitle = trim((string) ($argParts[1] ?? ''));
            $normalizedUrl = MeetStreamService::normalizeGoogleMeetUrl($rawUrl);

            if ($normalizedUrl === null) {
                $this->telegram->sendMessage(
                    $chatId,
                    "⚠️ Please pass a valid Google Meet URL.\nExample: <code>/join_meet https://meet.google.com/abc-defg-hij Weekly Branch Sync</code>"
                );

                return;
            }

            $title = $customTitle !== ''
                ? Str::limit($customTitle, 180, '')
                : ('Executive Sync · ' . now(OpsAuditService::TIMEZONE)->format('j M, g:i A'));

            $meeting = AiEaMeeting::create([
                'meet_url' => $normalizedUrl,
                'title' => $title,
                'status' => AiEaMeeting::STATUS_SCHEDULED,
                'provider' => 'meetstream',
                'auto_create_ops_tasks' => false,
                'voice_enabled' => true,
            ]);

            $dispatch = $this->meetStream->dispatchForMeeting(
                meeting: $meeting,
                enableVoiceAgent: (bool) $meeting->voice_enabled
            );
            $meeting->refresh();

            if (! $dispatch['ok']) {
                $this->telegram->sendMessage(
                    $chatId,
                    "⚠️ <b>Could not dispatch Laleen EA to Google Meet</b>\n"
                    . '• <b>Meeting:</b> ' . e($meeting->title) . "\n"
                    . '• <b>Error:</b> ' . e((string) ($dispatch['error'] ?: 'Unknown error'))
                );

                return;
            }

            $voiceLine = ! empty($dispatch['voice_agent_attached'])
                ? "• <b>Voice Agent:</b> MeetStream MIA (Sulafat) active\n"
                : '';

            $this->telegram->sendMessage(
                $chatId,
                "🎥 <b>Laleen EA (Chief of Staff) Joining Google Meet</b>\n"
                . '• <b>Title:</b> ' . e($meeting->title) . "\n"
                . '• <b>Link:</b> ' . e($meeting->meet_url) . "\n"
                . '• <b>MeetStream Bot ID:</b> <code>' . e((string) ($dispatch['bot_id'] ?? 'pending')) . "</code>\n"
                . $voiceLine
                . '• Once the call ends, I will send your Executive Meeting Brief &amp; Action Items right here.'
            );
        }
    }

    /**
     * Owner DM Natural-Language Q&A powered by live `OpsAuditService` + `GeminiEaService` (Gemini 4 Neon).
     *
     * @param  array<string, mixed>  $from
     */
    protected function handlePrivateMessage(int $chatId, string $text, array $from, TelegramConfig $config): void
    {
        if ($config->owner_chat_id !== null && $config->owner_chat_id !== $chatId) {
            $uid = (int) ($from['id'] ?? $chatId);
            $this->telegram->sendMessage(
                $chatId,
                "🔒 Direct executive queries are restricted to the Owner DM. Your Telegram ID is <code>{$uid}</code>. Please reply to task cards inside <b>Laleen Ops HQ</b> topics."
            );

            return;
        }

        // Auto-bind if Owner DM wasn't bound yet
        if ($config->owner_chat_id === null) {
            $config->owner_chat_id = $chatId;
            $config->save();
        }

        $this->gemini->recordLog(
            direction: AiEaLog::DIRECTION_IN,
            channel: AiEaLog::CHANNEL_DM,
            modelUsed: null,
            promptSummary: 'Owner DM: ' . Str::limit($text, 220),
            responseSummary: 'Fetching live CRM snapshot...'
        );

        $audit = $this->auditService->runFullAudit();
        $answer = $this->gemini->answerOwnerQuery($text, $audit, AiEaLog::CHANNEL_DM);

        $this->telegram->sendMessage($chatId, $answer['text']);
    }

    /**
     * Handle inline action buttons (`✅ Mark Done`, `⏳ Update ETA`, `⚠️ Blocked`).
     *
     * @param  array<string, mixed>  $cb
     */
    protected function handleCallbackQuery(array $cb, TelegramConfig $config): void
    {
        $callbackId = (string) ($cb['id'] ?? '');
        $data = trim((string) ($cb['data'] ?? ''));
        $from = is_array($cb['from'] ?? null) ? $cb['from'] : [];
        $msg = is_array($cb['message'] ?? null) ? $cb['message'] : [];
        $chatId = isset($msg['chat']['id']) ? (int) $msg['chat']['id'] : null;
        $messageId = isset($msg['message_id']) ? (int) $msg['message_id'] : null;
        $threadId = isset($msg['message_thread_id']) ? (int) $msg['message_thread_id'] : null;

        if (! preg_match('/^ea:(done|eta|blocked):(\d+)$/', $data, $m)) {
            $this->telegram->answerCallbackQuery($callbackId, 'Action recognized.');

            return;
        }

        $action = $m[1];
        $nudgeId = (int) $m[2];
        $nudge = AiEaNudge::find($nudgeId);

        if (! $nudge) {
            $this->telegram->answerCallbackQuery($callbackId, 'Task nudge not found.', true);

            return;
        }

        $senderId = (int) ($from['id'] ?? 0);
        $senderUsername = trim((string) ($from['username'] ?? ''));
        $mappedStaff = AiEaStaffMapping::findByTelegramIdentity($senderId, $senderUsername);
        $actorName = $mappedStaff?->name
            ?: trim(((string) ($from['first_name'] ?? '')) . ' ' . ((string) ($from['last_name'] ?? '')))
            ?: ($senderUsername !== '' ? '@' . $senderUsername : 'Team Member');

        $this->gemini->recordLog(
            direction: AiEaLog::DIRECTION_IN,
            channel: AiEaLog::CHANNEL_TOPIC,
            modelUsed: "callback:{$action}",
            promptSummary: "{$actorName} clicked [{$action}] on nudge #{$nudge->id} ({$nudge->title})",
            responseSummary: null
        );

        if ($action === 'done') {
            // Enforce mandatory review remark on Ops Tracker items before closing
            if ($nudge->requiresReviewRemark() && mb_strlen(trim((string) $nudge->review_remark)) < 10) {
                $nudge->update([
                    'awaiting_reply_type' => 'remark',
                ]);

                $this->telegram->answerCallbackQuery(
                    $callbackId,
                    'Review remark required! Reply to this message with what was completed.',
                    true
                );

                if ($chatId !== null) {
                    $this->telegram->sendMessage(
                        $chatId,
                        '📝 <b>Review Remark Required</b> — ' . e($actorName) . "\n"
                        . 'To mark <b>' . e((string) $nudge->title) . '</b> as completed for review, please reply in this topic with a brief concrete remark of what was done/verified.',
                        $threadId
                    );
                }

                return;
            }

            $nudge->update([
                'status' => AiEaNudge::STATUS_COMPLETED_PENDING_REVIEW,
                'awaiting_reply_type' => null,
            ]);

            $this->telegram->answerCallbackQuery($callbackId, 'Marked Completed (Pending Review).');

            if ($chatId !== null && $messageId !== null) {
                $this->telegram->editMessageText(
                    $chatId,
                    $messageId,
                    "✅ <b>Completed (Pending Review)</b>\n"
                    . '• <b>Item:</b> ' . e((string) $nudge->title) . "\n"
                    . '• <b>Updated by:</b> ' . e($actorName)
                    . ($nudge->review_remark ? ("\n• <b>Remark:</b> " . e($nudge->review_remark)) : '')
                );
            }

            return;
        }

        if ($action === 'eta') {
            $nudge->update([
                'status' => AiEaNudge::STATUS_ACKNOWLEDGED,
                'awaiting_reply_type' => 'eta',
                'last_nudged_at' => now(OpsAuditService::TIMEZONE),
            ]);

            $this->telegram->answerCallbackQuery($callbackId, 'Reply with your new ETA and reason.');

            if ($chatId !== null) {
                $this->telegram->sendMessage(
                    $chatId,
                    '⏳ <b>ETA Update Requested</b> — ' . e($actorName) . "\n"
                    . 'Please reply in this topic with your updated ETA &amp; brief reason for <b>' . e((string) $nudge->title) . '</b>.',
                    $threadId
                );
            }

            return;
        }

        if ($action === 'blocked') {
            $nudge->update(['awaiting_reply_type' => 'blocked']);
            $this->briefingService->escalateBlockerImmediately(
                $nudge,
                $actorName,
                'Flagged via ⚠️ Blocked inline button in Telegram.'
            );

            $this->telegram->answerCallbackQuery($callbackId, 'Blocker escalated to Escalations & Owner DM.', true);

            if ($chatId !== null && $messageId !== null) {
                $this->telegram->editMessageText(
                    $chatId,
                    $messageId,
                    "⚠️ <b>BLOCKED — Escalated to Owner &amp; Escalations</b>\n"
                    . '• <b>Item:</b> ' . e((string) $nudge->title) . "\n"
                    . '• <b>Flagged by:</b> ' . e($actorName) . "\n"
                    . '<i>Reply below with exact blocker details so Owner can unblock immediately.</i>'
                );
            }
        }
    }

    /**
     * Match a staff reply in an HQ topic to an open `ai_ea_nudges` record, validate remark if completing,
     * update linked CRM Ops Action Item safely, and confirm in-thread.
     *
     * @param  array<string, mixed>  $message
     * @param  array<string, mixed>  $from
     */
    protected function handleTopicReply(
        array $message,
        int $chatId,
        ?int $threadId,
        string $text,
        array $from,
        TelegramConfig $config
    ): void {
        if ($config->hq_group_id !== null && $config->hq_group_id !== $chatId) {
            return;
        }

        $senderId = (int) ($from['id'] ?? 0);
        $senderUsername = trim((string) ($from['username'] ?? ''));
        $mappedStaff = AiEaStaffMapping::findByTelegramIdentity($senderId, $senderUsername);
        $actorName = $mappedStaff?->name
            ?: trim(((string) ($from['first_name'] ?? '')) . ' ' . ((string) ($from['last_name'] ?? '')))
            ?: ($senderUsername !== '' ? '@' . $senderUsername : 'Team Member');

        $replyToMsgId = isset($message['reply_to_message']['message_id'])
            ? (int) $message['reply_to_message']['message_id']
            : null;
        $topicKey = $config->resolveTopicKeyByThreadId($threadId);

        $nudge = $this->resolveMatchingOpenNudge($replyToMsgId, $topicKey, $mappedStaff?->id);
        if (! $nudge) {
            return;
        }

        $this->gemini->recordLog(
            direction: AiEaLog::DIRECTION_IN,
            channel: AiEaLog::CHANNEL_TOPIC,
            modelUsed: null,
            promptSummary: "Topic reply ({$actorName} on nudge #{$nudge->id}): " . Str::limit($text, 200),
            responseSummary: null
        );

        $awaiting = $nudge->awaiting_reply_type;

        // Branch A: Explicit remark awaited after clicking Mark Done
        if ($awaiting === 'remark') {
            $this->processCompletionRemark($nudge, $text, $actorName, $chatId, $threadId);

            return;
        }

        // Branch B: Explicit ETA update awaited after clicking Update ETA
        if ($awaiting === 'eta') {
            $nudge->update([
                'status' => AiEaNudge::STATUS_ACKNOWLEDGED,
                'awaiting_reply_type' => null,
                'review_remark' => 'ETA Update (' . $actorName . '): ' . Str::limit($text, 500),
                'last_nudged_at' => now(OpsAuditService::TIMEZONE),
            ]);

            $this->telegram->sendMessage(
                $chatId,
                '⏳ <b>ETA Logged</b> for <b>' . e((string) $nudge->title) . "</b>\n"
                . '• ' . e($text),
                $threadId
            );

            return;
        }

        // Branch C: Explicit blocker detail awaited after clicking Blocked
        if ($awaiting === 'blocked') {
            $nudge->update([
                'awaiting_reply_type' => null,
                'review_remark' => 'Blocker (' . $actorName . '): ' . Str::limit($text, 500),
            ]);
            $this->briefingService->escalateBlockerImmediately($nudge, $actorName, $text);
            $this->telegram->sendMessage(
                $chatId,
                '🚨 Blocker details forwarded to <b>Escalations</b> and <b>Owner DM</b>.',
                $threadId
            );

            return;
        }

        // Branch D: General reply to an open nudge -> classify via Gemini Flash-Lite
        $parsed = $this->gemini->parseStaffReply(
            (string) ($nudge->title ?: 'Ops Task'),
            $text,
            $nudge->requiresReviewRemark(),
            AiEaLog::CHANNEL_TOPIC
        );

        if ($parsed['intent'] === 'completed') {
            $this->processCompletionRemark($nudge, $text, $actorName, $chatId, $threadId);

            return;
        }

        if ($parsed['intent'] === 'blocked') {
            $this->briefingService->escalateBlockerImmediately($nudge, $actorName, $text);
            $this->telegram->sendMessage(
                $chatId,
                '🚨 Blocker logged and escalated to <b>Escalations</b> &amp; <b>Owner DM</b>.',
                $threadId
            );

            return;
        }

        if ($parsed['intent'] === 'eta_update') {
            $nudge->update([
                'status' => AiEaNudge::STATUS_ACKNOWLEDGED,
                'review_remark' => 'ETA (' . $actorName . '): ' . Str::limit($text, 500),
                'last_nudged_at' => now(OpsAuditService::TIMEZONE),
            ]);
            $this->telegram->sendMessage(
                $chatId,
                '⏳ <b>ETA Recorded</b> for <b>' . e((string) $nudge->title) . '</b>.',
                $threadId
            );

            return;
        }

        if ($parsed['intent'] === 'acknowledged') {
            $nudge->update([
                'status' => AiEaNudge::STATUS_ACKNOWLEDGED,
                'last_nudged_at' => now(OpsAuditService::TIMEZONE),
            ]);
        }
    }

    protected function processCompletionRemark(
        AiEaNudge $nudge,
        string $text,
        string $actorName,
        int $chatId,
        ?int $threadId
    ): void {
        $validation = $this->gemini->validateReviewRemark(
            (string) ($nudge->title ?: 'Ops Task'),
            $text,
            AiEaLog::CHANNEL_TOPIC
        );

        if ($nudge->requiresReviewRemark() && ! $validation['is_valid']) {
            $nudge->update(['awaiting_reply_type' => 'remark']);
            $this->telegram->sendMessage(
                $chatId,
                '⚠️ <b>Cannot close without a specific review remark.</b>\n'
                . e($validation['reason']),
                $threadId
            );

            return;
        }

        $cleanRemark = $validation['clean_remark'] ?: trim($text);
        $nudge->update([
            'status' => AiEaNudge::STATUS_COMPLETED_PENDING_REVIEW,
            'awaiting_reply_type' => null,
            'review_remark' => $cleanRemark,
        ]);

        // Safely update linked CRM OpsActionItem completion_remarks (preserving verification audit trail)
        $crmUpdated = false;
        if ($nudge->ops_task_id) {
            $opsTask = OpsActionItem::find($nudge->ops_task_id);
            if ($opsTask) {
                $stampedRemark = "[Telegram @Laleen_bot — {$actorName}] {$cleanRemark}";
                $existingRemarks = trim((string) ($opsTask->completion_remarks ?? ''));
                $opsTask->completion_remarks = $existingRemarks !== ''
                    ? ($existingRemarks . "\n" . $stampedRemark)
                    : $stampedRemark;
                if (trim((string) ($opsTask->proof_note ?? '')) === '') {
                    $opsTask->proof_note = $cleanRemark;
                }
                $opsTask->save();
                $crmUpdated = true;
            }
        }

        $this->telegram->sendMessage(
            $chatId,
            "✅ <b>Marked Completed (Pending Review)</b>\n"
            . '• <b>Item:</b> ' . e((string) $nudge->title) . "\n"
            . '• <b>Remark:</b> ' . e($cleanRemark) . "\n"
            . ($crmUpdated ? '• <b>CRM Sync:</b> Review remark saved to Ops Tracker.' : '• Logged for Executive Wrap-Up.'),
            $threadId
        );
    }

    protected function resolveMatchingOpenNudge(?int $replyToMsgId, ?string $topicKey, ?int $staffMappingId): ?AiEaNudge
    {
        if ($replyToMsgId !== null && $replyToMsgId > 0) {
            $byReply = AiEaNudge::where('telegram_message_id', $replyToMsgId)
                ->whereIn('status', [AiEaNudge::STATUS_PENDING, AiEaNudge::STATUS_ACKNOWLEDGED, AiEaNudge::STATUS_ESCALATED])
                ->orderByDesc('id')
                ->first();
            if ($byReply) {
                return $byReply;
            }
        }

        // Next prefer an open nudge in this topic actively awaiting a reply (remark/eta/blocked)
        if ($topicKey !== null) {
            $awaiting = AiEaNudge::where('topic_key', $topicKey)
                ->whereNotNull('awaiting_reply_type')
                ->when($staffMappingId !== null, fn ($q) => $q->orderByRaw('CASE WHEN assigned_staff_id = ? THEN 0 ELSE 1 END', [$staffMappingId]))
                ->orderByDesc('updated_at')
                ->first();
            if ($awaiting) {
                return $awaiting;
            }

            // Otherwise match most recent open nudge in this topic assigned to this staff member
            if ($staffMappingId !== null) {
                $assignedOpen = AiEaNudge::where('topic_key', $topicKey)
                    ->where('assigned_staff_id', $staffMappingId)
                    ->whereIn('status', AiEaNudge::OPEN_STATUSES)
                    ->orderByDesc('last_nudged_at')
                    ->first();
                if ($assignedOpen) {
                    return $assignedOpen;
                }
            }
        }

        return null;
    }
}
