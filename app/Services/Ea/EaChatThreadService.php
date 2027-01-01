<?php

namespace App\Services\Ea;

use App\Models\AiEaLog;
use App\Models\EaChatMessage;
use App\Models\EaChatThread;
use App\Models\EaExecutiveMemory;
use App\Models\User;
use App\Services\GeminiEaService;
use App\Services\LaleenCommandCenterService;
use App\Services\OpsAuditService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Persistent Assistant Chat Thread & Cross-Chat Memory Service.
 *
 * Responsibilities:
 *  - Manages per-admin `ea_chat_threads` & `ea_chat_messages` (list, fetch, create, persist, archive/delete).
 *  - Auto-generates crisp thread titles on the first user message.
 *  - Summarizes threads (2–4 concise bullet points) on "New Chat" and every 6 messages in an active thread,
 *    while extracting high-signal durable owner directives into `ea_executive_memories` (deduplicated).
 *  - Formats the last 5 recent summarized threads (excluding the active thread) for system prompt injection.
 */
class EaChatThreadService
{
    public const PERIODIC_SUMMARY_INTERVAL = 6;

    public const RECENT_THREAD_SUMMARY_LIMIT = 5;

    public const DB_HISTORY_TURNS_LIMIT = 10;

    public const ATTACHMENT_DISK = 'local';

    public const ATTACHMENT_BASE_DIR = 'ea-chat-attachments';

    public const MAX_IMAGES_PER_MESSAGE = 4;

    public const MAX_IMAGE_SIZE_KB = 10240;

    public const GEMINI_IMAGE_MAX_DIMENSION = 1600;

    public const GEMINI_IMAGE_COMPRESS_THRESHOLD_BYTES = 512000; // 500 KB

    public const GEMINI_IMAGE_JPEG_QUALITY = 82;

    public const GEMINI_TOTAL_INLINE_RAW_BYTES_CAP = 6291456; // 6 MB raw (~8 MB base64)

    public const DEFAULT_IMAGE_PROMPT = 'Analyze this image';

    private const SENSITIVE_PATTERN = '/\b(base_salary|hourly_wage|contract_pin|pin\s*code|pin\s*number|salary|salaries|wages?|payroll\s+rate|compensation\s+amount)\b/i';

    /**
     * List active (non-archived) chat threads for an admin user, newest activity first.
     *
     * @return Collection<int, EaChatThread>
     */
    public function listThreads(User $user, int $limit = 40): Collection
    {
        if (! Schema::hasTable('ea_chat_threads')) {
            return collect();
        }

        return EaChatThread::query()
            ->forUser($user)
            ->active()
            ->withCount('messages')
            ->orderByRecentActivity()
            ->limit(max(1, $limit))
            ->get();
    }

    /**
     * Fetch the user's most recent active thread (with its messages eager-loaded).
     */
    public function latestActiveThread(User $user): ?EaChatThread
    {
        if (! Schema::hasTable('ea_chat_threads') || ! Schema::hasTable('ea_chat_messages')) {
            return null;
        }

        return EaChatThread::query()
            ->forUser($user)
            ->active()
            ->with('messages')
            ->withCount('messages')
            ->orderByRecentActivity()
            ->first();
    }

    /**
     * Strictly fetch an active thread owned by the given admin user (404 otherwise).
     */
    public function findOwnedThread(User $user, int $threadId, bool $withMessages = false): EaChatThread
    {
        $query = EaChatThread::query()
            ->forUser($user)
            ->active()
            ->withCount('messages');

        if ($withMessages) {
            $query->with('messages');
        }

        return $query->findOrFail($threadId);
    }

    /**
     * Create a brand-new active thread for the user.
     * Before opening the new thread, summarizes the previous active thread (if it has unsummarized turns)
     * and extracts any durable Owner directives into Executive Memory (deduplicated).
     *
     * @return array{thread: EaChatThread, previous_thread_id: int|null, previous_summary_updated: bool, memories_extracted_count: int}
     */
    public function createThread(
        User $user,
        ?string $title = null,
        ?int $previousThreadId = null,
        ?Carbon $now = null
    ): array {
        $prevSummaryUpdated = false;
        $memoriesExtractedCount = 0;
        $summarizedPrevId = null;

        if (Schema::hasTable('ea_chat_threads') && Schema::hasTable('ea_chat_messages')) {
            $previousThread = null;
            if ($previousThreadId !== null && $previousThreadId > 0) {
                $previousThread = EaChatThread::query()
                    ->forUser($user)
                    ->active()
                    ->find($previousThreadId);
            }

            if (! $previousThread) {
                $previousThread = EaChatThread::query()
                    ->forUser($user)
                    ->active()
                    ->has('messages', '>=', 2)
                    ->orderByRecentActivity()
                    ->first();
            }

            if ($previousThread) {
                $sumResult = $this->summarizeAndExtractMemory($previousThread, false, $now);
                $prevSummaryUpdated = (bool) ($sumResult['summary_updated'] ?? false);
                $memoriesExtractedCount = (int) ($sumResult['memories_extracted_count'] ?? 0);
                if ($prevSummaryUpdated) {
                    $summarizedPrevId = (int) $previousThread->id;
                }
            }
        }

        $cleanTitle = trim((string) ($title ?? ''));
        $thread = EaChatThread::create([
            'user_id' => $user->id,
            'title' => $cleanTitle !== '' ? Str::limit($cleanTitle, 120, '') : EaChatThread::DEFAULT_TITLE,
            'summary' => null,
            'summarized_messages_count' => 0,
            'last_message_at' => null,
        ]);
        $thread->setAttribute('messages_count', 0);

        return [
            'thread' => $thread,
            'previous_thread_id' => $summarizedPrevId,
            'previous_summary_updated' => $prevSummaryUpdated,
            'memories_extracted_count' => $memoriesExtractedCount,
        ];
    }

    /**
     * Persist a user prompt (text and/or uploaded images), invoke LaleenCommandCenterService
     * with DB text history + current-turn multimodal inlineData + cross-chat memory,
     * immediately persist the assistant reply, and run periodic summarization every 6 messages.
     *
     * @param  array<int, array<string, mixed>>  $clientHistoryFallback
     * @param  array<int, UploadedFile>  $uploadedFiles
     * @return array<string, mixed>
     */
    public function sendMessage(
        User $user,
        ?EaChatThread $thread,
        string $prompt,
        string $mode = 'deep',
        ?LaleenCommandCenterService $commandCenter = null,
        array $clientHistoryFallback = [],
        ?Carbon $now = null,
        array $uploadedFiles = [],
        ?int $retryMessageId = null,
        bool $isRetry = false
    ): array {
        $commandCenter ??= app(LaleenCommandCenterService::class);
        $cleanPrompt = trim($prompt);
        // Lock Assistant Chat strictly to Deep Analysis mode
        $safeMode = 'deep';
        $referenceNow = $now ? $now->copy() : now();

        if (! $thread) {
            $thread = EaChatThread::create([
                'user_id' => $user->id,
                'title' => $cleanPrompt !== '' ? $this->generateShortTitle($cleanPrompt) : EaChatThread::DEFAULT_TITLE,
                'summary' => null,
                'summarized_messages_count' => 0,
                'last_message_at' => $referenceNow,
            ]);
        }

        // Support clean in-place retry of a previously failed or orphaned user message without duplicating the user bubble in DB
        $reusedUserMessage = null;
        if ($retryMessageId !== null && $retryMessageId > 0) {
            $candidate = $thread->messages()
                ->where('id', $retryMessageId)
                ->where('role', EaChatMessage::ROLE_USER)
                ->first();
            if ($candidate) {
                $reusedUserMessage = $candidate;
            }
        } elseif ($isRetry) {
            // If a prior request hit a gateway 504/timeout after persisting the user row (so client never got failed_user_message_id),
            // match and reuse the latest unanswered/failed user message in this thread to avoid duplicates.
            $latestMsg = $thread->messages()->reorder('id', 'desc')->first();
            if (
                $latestMsg
                && $latestMsg->role === EaChatMessage::ROLE_USER
                && trim((string) $latestMsg->content) === $cleanPrompt
                && $latestMsg->created_at
                && $latestMsg->created_at->gte(now()->subMinutes(15))
            ) {
                $reusedUserMessage = $latestMsg;
            }
        }

        if ($reusedUserMessage) {
            if ($cleanPrompt === '') {
                $cleanPrompt = trim((string) $reusedUserMessage->content);
            }
            // Remove any prior failed error assistant bubble attached to this retried user message
            $priorErrorIds = $thread->messages()
                ->where('role', EaChatMessage::ROLE_ASSISTANT)
                ->where('id', '>', $reusedUserMessage->id)
                ->get()
                ->filter(static fn (EaChatMessage $m): bool => ! empty($m->metadata['failed'])
                    && (int) ($m->metadata['failed_user_message_id'] ?? 0) === (int) $reusedUserMessage->id)
                ->pluck('id')
                ->all();
            if (! empty($priorErrorIds)) {
                EaChatMessage::whereIn('id', $priorErrorIds)->delete();
            }
        }

        // Store uploaded images under private `ea-chat-attachments/{thread_id}/` (or reload failed turn's saved attachments on Retry)
        $storedAttachments = ! empty($uploadedFiles)
            ? $this->storeUploadedAttachments($thread, $uploadedFiles)
            : ($reusedUserMessage && is_array($reusedUserMessage->attachments) ? array_values($reusedUserMessage->attachments) : []);

        $effectivePromptForLlm = $cleanPrompt !== ''
            ? $cleanPrompt
            : (! empty($storedAttachments) ? self::DEFAULT_IMAGE_PROMPT : '');

        // Load prior turns from DB BEFORE saving/retrying the current user prompt.
        // Strictly excludes failed turns and orphaned unanswered user messages so a previously failed
        // or timed-out prompt can NEVER hijack the next message (e.g., "hi").
        $priorQuery = $thread->messages()->reorder('id', 'desc');
        if ($reusedUserMessage) {
            $priorQuery->where('id', '<', $reusedUserMessage->id);
        }
        $existingMessages = $priorQuery
            ->limit(self::DB_HISTORY_TURNS_LIMIT * 2)
            ->get()
            ->reverse()
            ->values();

        $isFirstMessage = $existingMessages->isEmpty();

        $historyForLlm = $existingMessages->isNotEmpty()
            ? $this->buildCleanLlmHistoryFromMessages($existingMessages)
            : $this->sanitizeClientHistoryFallback($clientHistoryFallback);

        // 1. Persist (or reuse on retry) user message & auto-generate title on first turn
        if ($reusedUserMessage) {
            $meta = is_array($reusedUserMessage->metadata) ? $reusedUserMessage->metadata : [];
            unset($meta['failed'], $meta['failure_reason'], $meta['diagnostic_error']);
            $reusedUserMessage->content = $cleanPrompt;
            $reusedUserMessage->mode = $safeMode;
            if (! empty($storedAttachments)) {
                $reusedUserMessage->attachments = $storedAttachments;
            }
            $reusedUserMessage->metadata = ! empty($meta) ? $meta : null;
            $reusedUserMessage->save();
            $userMessage = $reusedUserMessage;
        } else {
            $userMessage = EaChatMessage::create([
                'thread_id' => $thread->id,
                'role' => EaChatMessage::ROLE_USER,
                'content' => $cleanPrompt,
                'mode' => $safeMode,
                'attachments' => ! empty($storedAttachments) ? $storedAttachments : null,
                'metadata' => null,
            ]);
        }

        if ($isFirstMessage || trim((string) $thread->title) === '' || $thread->title === EaChatThread::DEFAULT_TITLE) {
            $thread->title = $cleanPrompt !== ''
                ? $this->generateShortTitle($cleanPrompt)
                : $this->generateImageOnlyTitle($storedAttachments);
        }
        $thread->last_message_at = $referenceNow;
        $thread->save();

        // 2. Call Command Center AI engine (injects Executive Memory + last 5 recent thread summaries + current-turn inlineData vision)
        $turnFailed = false;
        $failureReason = null;
        $diagnosticError = null;

        try {
            $result = $commandCenter->ask(
                prompt: $effectivePromptForLlm,
                mode: $safeMode,
                history: $historyForLlm,
                actor: $user,
                currentThreadId: (int) $thread->id,
                imageAttachments: $storedAttachments
            );

            if (! empty($result['ai_failed'])) {
                $turnFailed = true;
                $failureReason = 'gemini_unavailable_after_retry';
                $diagnosticError = trim((string) ($result['diagnostic_error'] ?? '')) ?: 'Error: Gemini unavailable after retry';
            }
        } catch (\Throwable $e) {
            $turnFailed = true;
            $failureReason = $e::class . ': ' . Str::limit($e->getMessage(), 180);
            $diagnosticError = 'Error: ' . class_basename($e) . ' — ' . Str::limit($e->getMessage(), 120);
            Log::warning('EaChatThreadService caught exception during Command Center ask; marking user turn failed.', [
                'thread_id' => $thread->id,
                'user_message_id' => $userMessage->id,
                'attachments_count' => count($storedAttachments),
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ]);

            $result = [
                'ok' => true,
                'reply' => 'AI Chief of Staff encountered a temporary issue reaching the assistant service. Click Retry below to resend your message.',
                'mode' => $safeMode,
                'model' => (string) config('services.gemini.thinking_model', 'gemini-4-neon'),
                'ai_live' => false,
                'ai_failed' => true,
                'retryable' => true,
                'diagnostic_error' => $diagnosticError,
                'tools_used' => [],
                'tool_badges' => [],
                'whatsapp_action' => null,
            ];
        }

        $replyText = trim((string) ($result['reply'] ?? ''));
        if ($replyText === '') {
            $turnFailed = true;
            $failureReason ??= 'empty_reply';
            $diagnosticError ??= 'Error: Empty response from Gemini';
            $replyText = 'AI Chief of Staff could not generate a response right now. Click Retry below to try again.';
        }

        // If Gemini failed to answer this turn, tag the user message as failed so it is NEVER left
        // as an orphaned active turn that hijacks the next message in the thread.
        if ($turnFailed) {
            $uMeta = is_array($userMessage->metadata) ? $userMessage->metadata : [];
            $uMeta['failed'] = true;
            $uMeta['failure_reason'] = $failureReason ?: 'gemini_request_failed';
            if ($diagnosticError !== null) {
                $uMeta['diagnostic_error'] = $diagnosticError;
            }
            $userMessage->metadata = $uMeta;
            $userMessage->save();
        }

        // 3. Immediately persist assistant reply + metadata (marked failed/retryable when Gemini failed)
        $assistantMetadata = array_filter([
            'model' => $result['model'] ?? null,
            'ai_live' => $result['ai_live'] ?? false,
            'failed' => $turnFailed ? true : null,
            'retryable' => $turnFailed ? true : null,
            'failed_user_message_id' => $turnFailed ? (int) $userMessage->id : null,
            'retry_prompt' => $turnFailed ? $cleanPrompt : null,
            'diagnostic_error' => $turnFailed ? $diagnosticError : null,
            'tools_used' => $result['tools_used'] ?? [],
            'tool_badges' => $result['tool_badges'] ?? [],
            'whatsapp_action' => $result['whatsapp_action'] ?? null,
            'privacy_blocked' => ! empty($result['privacy_blocked']) ? true : null,
            'vision_used' => ! empty($storedAttachments) ? true : null,
        ], static fn ($v) => $v !== null);

        $assistantMessage = EaChatMessage::create([
            'thread_id' => $thread->id,
            'role' => EaChatMessage::ROLE_ASSISTANT,
            'content' => $replyText,
            'mode' => $safeMode,
            'attachments' => null,
            'metadata' => $assistantMetadata,
        ]);

        $thread->last_message_at = now();
        $thread->save();

        // 4. Periodic cross-chat memory summarization (every 6 successful messages: 6, 12, 18, ...)
        $totalMessages = $thread->messages()->count();
        $summaryUpdated = false;
        $memoriesExtractedCount = 0;

        if (
            ! $turnFailed
            && $totalMessages >= self::PERIODIC_SUMMARY_INTERVAL
            && ($totalMessages - (int) $thread->summarized_messages_count) >= self::PERIODIC_SUMMARY_INTERVAL
        ) {
            try {
                $sumResult = $this->summarizeAndExtractMemory($thread, false, $now);
                $summaryUpdated = (bool) ($sumResult['summary_updated'] ?? false);
                $memoriesExtractedCount = (int) ($sumResult['memories_extracted_count'] ?? 0);
            } catch (\Throwable $e) {
                Log::warning('Periodic EA chat thread summarization skipped after unexpected error.', [
                    'thread_id' => $thread->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $thread->refresh();
        $thread->setAttribute('messages_count', $totalMessages);

        return array_merge($result, [
            'failed' => $turnFailed,
            'retryable' => $turnFailed,
            'diagnostic_error' => $turnFailed ? $diagnosticError : null,
            'failed_user_message_id' => $turnFailed ? (int) $userMessage->id : null,
            'retry_prompt' => $turnFailed ? $cleanPrompt : null,
            'thread_id' => (int) $thread->id,
            'thread' => $thread->toApiSummaryArray(),
            'user_message' => $userMessage->toApiArray(),
            'assistant_message' => $assistantMessage->toApiArray(),
            'summary_updated' => $summaryUpdated,
            'memories_extracted_count' => $memoriesExtractedCount,
        ]);
    }

    /**
     * Build a clean, strictly paired LLM conversation history from persisted messages.
     * Excludes any message flagged `metadata.failed = true` AND excludes any orphaned unanswered
     * `user` message (e.g., left behind after a timeout/crash) so it can never hijack the next prompt.
     *
     * @param  Collection<int, EaChatMessage>  $messages
     * @return list<array{role: string, content: string}>
     */
    public function buildCleanLlmHistoryFromMessages(Collection $messages): array
    {
        $clean = [];
        $pendingUser = null;

        foreach ($messages as $m) {
            $meta = is_array($m->metadata) ? $m->metadata : [];
            if (! empty($meta['failed'])) {
                if ($m->role === EaChatMessage::ROLE_ASSISTANT) {
                    $pendingUser = null;
                }
                continue;
            }

            $text = trim((string) $m->content);
            $attList = is_array($m->attachments) ? $m->attachments : [];
            if (! empty($attList)) {
                $names = array_values(array_filter(array_map(
                    static fn ($a) => is_array($a) ? trim((string) ($a['original_name'] ?? '')) : '',
                    $attList
                )));
                $count = count($attList);
                $tag = '[Attached ' . $count . ($count === 1 ? ' image' : ' images')
                    . (! empty($names) ? ': ' . implode(', ', array_slice($names, 0, 4)) : '')
                    . ']';
                $text = $text !== '' ? "{$text}\n{$tag}" : $tag;
            }

            if ($text === '') {
                continue;
            }

            if ($m->role === EaChatMessage::ROLE_USER) {
                // Hold until paired with a non-failed assistant reply (replaces any earlier unanswered orphan)
                $pendingUser = [
                    'role' => EaChatMessage::ROLE_USER,
                    'content' => $text,
                ];
            } else {
                if ($pendingUser !== null) {
                    $clean[] = $pendingUser;
                    $pendingUser = null;
                }
                $clean[] = [
                    'role' => EaChatMessage::ROLE_ASSISTANT,
                    'content' => $text,
                ];
            }
        }

        return array_slice($clean, -self::DB_HISTORY_TURNS_LIMIT);
    }

    /**
     * Strip failed or trailing unanswered user entries from a client-supplied history fallback.
     *
     * @param  array<int, array<string, mixed>>  $history
     * @return list<array{role: string, content: string}>
     */
    protected function sanitizeClientHistoryFallback(array $history): array
    {
        $clean = [];
        foreach ($history as $turn) {
            if (! is_array($turn) || ! empty($turn['failed']) || ! empty($turn['metadata']['failed'])) {
                continue;
            }
            $role = strtolower((string) ($turn['role'] ?? 'user')) === 'assistant' ? 'assistant' : 'user';
            $content = trim((string) ($turn['content'] ?? $turn['text'] ?? ''));
            if ($content !== '') {
                $clean[] = ['role' => $role, 'content' => $content];
            }
        }

        while (! empty($clean) && $clean[count($clean) - 1]['role'] === 'user') {
            array_pop($clean);
        }

        return $clean;
    }

    /**
     * Run a lightweight summarization pass on a thread (2–4 concise bullet points of decisions,
     * open items, and context) AND extract any durable owner directives into Executive Memory (deduplicated).
     *
     * @return array{summary_updated: bool, summary: string|null, memories_extracted_count: int}
     */
    public function summarizeAndExtractMemory(
        EaChatThread $thread,
        bool $force = false,
        ?Carbon $now = null
    ): array {
        $messages = $thread->messages()->orderBy('id')->get();
        $msgCount = $messages->count();

        if ($msgCount === 0 || (! $force && $msgCount < 2)) {
            return [
                'summary_updated' => false,
                'summary' => $thread->summary,
                'memories_extracted_count' => 0,
            ];
        }

        if (
            ! $force
            && trim((string) $thread->summary) !== ''
            && (int) $thread->summarized_messages_count >= $msgCount
        ) {
            return [
                'summary_updated' => false,
                'summary' => $thread->summary,
                'memories_extracted_count' => 0,
            ];
        }

        $transcriptLines = [];
        foreach ($messages->slice(-24) as $m) {
            $mMeta = is_array($m->metadata) ? $m->metadata : [];
            if (! empty($mMeta['failed'])) {
                continue;
            }
            $speaker = $m->role === EaChatMessage::ROLE_USER ? 'Owner' : 'Laleen EA';
            $cleanText = trim((string) preg_replace('/\s+/', ' ', (string) $m->content));
            $attList = is_array($m->attachments) ? $m->attachments : [];
            $attNote = '';
            if (! empty($attList)) {
                $names = array_values(array_filter(array_map(
                    static fn ($a) => is_array($a) ? trim((string) ($a['original_name'] ?? '')) : '',
                    $attList
                )));
                $attNote = '[Attached ' . count($attList) . (count($attList) === 1 ? ' image' : ' images')
                    . (! empty($names) ? ': ' . implode(', ', array_slice($names, 0, 4)) : '')
                    . ']';
            }

            $combined = trim($cleanText . ($cleanText !== '' && $attNote !== '' ? ' ' : '') . $attNote);
            if ($combined !== '' && preg_match(self::SENSITIVE_PATTERN, $combined) !== 1) {
                $transcriptLines[] = "{$speaker}: " . Str::limit($combined, 700, '...');
            }
        }

        if (empty($transcriptLines)) {
            return [
                'summary_updated' => false,
                'summary' => $thread->summary,
                'memories_extracted_count' => 0,
            ];
        }

        $summaryBullets = [];
        $extractedMemoriesCount = 0;

        $gemini = app(GeminiEaService::class);
        $memoryService = app(EaExecutiveMemoryService::class);

        if ($gemini->isConfigured()) {
            $existingMemoriesBlock = $memoryService->formatForPrompt(
                EaExecutiveMemoryService::DEFAULT_INJECTION_LIMIT,
                $now
            );

            $systemPrompt = <<<SYS
You are the Cross-Chat Continuity & Executive Memory Curator for Laleen Beauty Salon & Laleen Rituals (AI Chief of Staff).
Given an Assistant chat thread between an Owner (Afnan or Sundus) and Laleen EA, return STRICT JSON matching the schema:

1. `summary_bullets`: 2 to 4 crisp, high-signal bullet strings (max 160 chars each, no leading bullet characters) capturing:
   - Concrete decisions made or actions approved/queued
   - Visual findings extracted from uploaded screenshots or images (if any)
   - Open operational items, blockers, or deadlines still pending
   - Key context/numbers discussed that matter in the next conversation
2. `memories`: 0 to 2 genuinely DURABLE executive facts for long-term Executive Memory (`owner_directive`, `team_context`, `temporary_exception`, `strategic_decision`).
   - Return [] if there are NO durable long-term directives or strategic decisions.
   - NEVER store daily fluctuating snapshots, casual chatter, questions, or salary/wage/PIN data.
   - NEVER duplicate any active memory already listed below.

{$existingMemoriesBlock}
SYS;

            $responseSchema = [
                'type' => 'OBJECT',
                'properties' => [
                    'summary_bullets' => [
                        'type' => 'ARRAY',
                        'items' => ['type' => 'STRING'],
                    ],
                    'memories' => [
                        'type' => 'ARRAY',
                        'items' => [
                            'type' => 'OBJECT',
                            'properties' => [
                                'category' => [
                                    'type' => 'STRING',
                                    'enum' => array_keys(EaExecutiveMemory::CATEGORIES),
                                ],
                                'subject' => ['type' => 'STRING'],
                                'content' => ['type' => 'STRING'],
                                'expires_in_days' => ['type' => 'INTEGER'],
                            ],
                            'required' => ['category', 'content'],
                        ],
                    ],
                ],
                'required' => ['summary_bullets', 'memories'],
            ];

            $userPrompt = "THREAD TITLE: {$thread->title}\n\nTRANSCRIPT:\n" . Str::limit(implode("\n", $transcriptLines), 12000);

            try {
                $res = $gemini->generate(
                    tier: GeminiEaService::TIER_ROUTINE,
                    systemPrompt: $systemPrompt,
                    userPrompt: $userPrompt,
                    channel: AiEaLog::CHANNEL_DM,
                    promptSummary: 'EA Assistant thread summary & memory (' . $thread->id . ')',
                    expectJson: true,
                    maxOutputTokens: 600,
                    responseSchema: $responseSchema
                );

                if (($res['ok'] ?? false) && trim((string) ($res['text'] ?? '')) !== '') {
                    $decoded = json_decode((string) $res['text'], true);
                    if (is_array($decoded)) {
                        $summaryBullets = $this->sanitizeSummaryBullets((array) ($decoded['summary_bullets'] ?? []));

                        if (is_array($decoded['memories'] ?? null) && ! empty($decoded['memories'])) {
                            $stored = $memoryService->storeSanitizedMemories(
                                rawItems: $decoded['memories'],
                                source: EaExecutiveMemory::SOURCE_OWNER_CHAT,
                                maxItems: EaExecutiveMemoryService::MAX_EXTRACTED_PER_SESSION,
                                now: $now
                            );
                            $extractedMemoriesCount = $stored->count();
                        }
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('EA chat thread Gemini summarization failed; falling back to deterministic summary.', [
                    'thread_id' => $thread->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Deterministic fallback if Gemini is unconfigured or failed — guarantees cross-chat continuity never drops
        if (empty($summaryBullets)) {
            $summaryBullets = $this->buildDeterministicSummaryBullets($messages);
        }

        if (empty($summaryBullets)) {
            return [
                'summary_updated' => false,
                'summary' => $thread->summary,
                'memories_extracted_count' => $extractedMemoriesCount,
            ];
        }

        $formattedSummary = implode("\n", array_map(static fn (string $b): string => '- ' . $b, $summaryBullets));

        $thread->summary = Str::limit($formattedSummary, 950, '');
        $thread->summarized_messages_count = $msgCount;
        $thread->save();

        return [
            'summary_updated' => true,
            'summary' => $thread->summary,
            'memories_extracted_count' => $extractedMemoriesCount,
        ];
    }

    /**
     * Format the summaries of the user's last 5 recent summarized threads (excluding the active thread)
     * for clean injection into the EA system prompt.
     */
    public function formatRecentThreadSummariesForPrompt(
        ?User $user,
        ?int $excludeThreadId = null,
        int $limit = self::RECENT_THREAD_SUMMARY_LIMIT,
        ?Carbon $nowQatar = null
    ): string {
        if (! $user || ! Schema::hasTable('ea_chat_threads')) {
            return '';
        }

        $threads = EaChatThread::query()
            ->recentSummarizedForUser($user, $excludeThreadId, $limit)
            ->get();

        if ($threads->isEmpty()) {
            return '';
        }

        $lines = [
            'RECENT ASSISTANT CHAT SUMMARIES (continuity from your last ' . $threads->count() . ' conversations — use naturally as background context without repeating verbatim unless asked):',
        ];

        foreach ($threads as $t) {
            $ts = ($t->last_message_at ?? $t->updated_at ?? $t->created_at);
            $dateStr = $ts
                ? $ts->copy()->timezone(OpsAuditService::TIMEZONE)->format('j M Y')
                : 'Recent';
            $title = trim((string) ($t->title ?: EaChatThread::DEFAULT_TITLE));
            $lines[] = "[{$dateStr} · {$title}]";

            $bulletLines = preg_split('/\r\n|\r|\n/', trim((string) $t->summary)) ?: [];
            foreach (array_slice($bulletLines, 0, 4) as $bl) {
                $clean = ltrim(trim($bl), "-•* \t");
                if ($clean !== '') {
                    $lines[] = '  • ' . Str::limit($clean, 220, '...');
                }
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Store uploaded multipart image attachments privately under `ea-chat-attachments/{thread_id}/`
     * and return normalized metadata arrays ready for `ea_chat_messages.attachments`.
     *
     * @param  array<int, UploadedFile>  $uploadedFiles
     * @return list<array{path: string, url: string, mime_type: string, original_name: string, size: int}>
     */
    public function storeUploadedAttachments(EaChatThread $thread, array $uploadedFiles): array
    {
        $stored = [];
        $disk = Storage::disk(self::ATTACHMENT_DISK);
        $dir = self::ATTACHMENT_BASE_DIR . '/' . $thread->id;

        foreach (array_slice($uploadedFiles, 0, self::MAX_IMAGES_PER_MESSAGE) as $file) {
            if (! $file instanceof UploadedFile || ! $file->isValid()) {
                continue;
            }

            $mimeType = $this->normalizeImageMimeType($file);
            $ext = match ($mimeType) {
                'image/png' => 'png',
                'image/webp' => 'webp',
                default => 'jpg',
            };

            $storedFilename = Str::uuid()->toString() . '.' . $ext;
            $relativePath = $dir . '/' . $storedFilename;

            $disk->putFileAs($dir, $file, $storedFilename);

            $originalName = trim((string) $file->getClientOriginalName());
            if ($originalName === '') {
                $originalName = 'image.' . $ext;
            }

            $size = (int) ($file->getSize() ?: ($disk->exists($relativePath) ? $disk->size($relativePath) : 0));

            $stored[] = [
                'path' => $relativePath,
                'url' => route('command-center.threads.attachments.show', [
                    'thread' => $thread->id,
                    'filename' => $storedFilename,
                ]),
                'mime_type' => $mimeType,
                'original_name' => Str::limit($originalName, 180, ''),
                'size' => $size,
            ];
        }

        return $stored;
    }

    /**
     * Encode stored attachment metadata arrays into Gemini REST multimodal `inlineData` parts
     * (`{ inlineData: { mimeType, data } }`) for the current user turn ONLY.
     *
     * Safety net: automatically resizes/compresses any image exceeding 500 KB or 1600px (JPEG 82%)
     * and enforces a clean 6 MB raw total cap across up to 4 screenshots so multi-image turns never
     * breach Gemini's inline payload limit or stall Deep Analysis requests.
     *
     * @param  array<int, array<string, mixed>>  $attachments
     * @return list<array{inlineData: array{mimeType: string, data: string}}>
     */
    public static function buildGeminiInlineImageParts(array $attachments): array
    {
        $disk = Storage::disk(self::ATTACHMENT_DISK);
        $prepared = [];
        $originalTotalBytes = 0;
        $compressedCount = 0;

        foreach (array_slice($attachments, 0, self::MAX_IMAGES_PER_MESSAGE) as $att) {
            if (! is_array($att)) {
                continue;
            }

            $path = trim((string) ($att['path'] ?? ''));
            if ($path === '' || ! $disk->exists($path)) {
                continue;
            }

            $rawBytes = $disk->get($path);
            if (! is_string($rawBytes) || $rawBytes === '') {
                continue;
            }

            $mime = strtolower(trim((string) ($att['mime_type'] ?? '')));
            if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
                $mime = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
                    'png' => 'image/png',
                    'webp' => 'image/webp',
                    default => 'image/jpeg',
                };
            }

            $originalTotalBytes += strlen($rawBytes);
            $optimized = self::optimizeImageBytesForGemini(
                rawBytes: $rawBytes,
                mimeType: $mime,
                maxDimension: self::GEMINI_IMAGE_MAX_DIMENSION,
                jpegQuality: self::GEMINI_IMAGE_JPEG_QUALITY,
                compressThresholdBytes: self::GEMINI_IMAGE_COMPRESS_THRESHOLD_BYTES
            );

            if ($optimized['compressed']) {
                $compressedCount++;
            }

            $prepared[] = $optimized;
        }

        if (empty($prepared)) {
            return [];
        }

        // Progressive total-payload cap enforcement so 4 dense screenshots stay comfortably inside Gemini's inline limit
        $totalBytes = array_sum(array_map(static fn (array $item): int => strlen($item['bytes']), $prepared));
        if ($totalBytes > self::GEMINI_TOTAL_INLINE_RAW_BYTES_CAP) {
            foreach ([[1280, 72], [1024, 65]] as [$capDim, $capQuality]) {
                foreach ($prepared as $idx => $item) {
                    $recompressed = self::optimizeImageBytesForGemini(
                        rawBytes: $item['bytes'],
                        mimeType: $item['mime'],
                        maxDimension: $capDim,
                        jpegQuality: $capQuality,
                        compressThresholdBytes: 0
                    );
                    if (strlen($recompressed['bytes']) < strlen($item['bytes'])) {
                        $prepared[$idx] = $recompressed;
                        $compressedCount++;
                    }
                }
                $totalBytes = array_sum(array_map(static fn (array $item): int => strlen($item['bytes']), $prepared));
                if ($totalBytes <= self::GEMINI_TOTAL_INLINE_RAW_BYTES_CAP) {
                    break;
                }
            }
        }

        if ($compressedCount > 0 || count($prepared) > 1) {
            Log::info('EA Chat prepared multimodal inlineData images for Gemini.', [
                'images_count' => count($prepared),
                'compressed_count' => $compressedCount,
                'original_total_kb' => round($originalTotalBytes / 1024, 1),
                'final_total_kb' => round($totalBytes / 1024, 1),
            ]);
        }

        $parts = [];
        $runningBytes = 0;
        foreach ($prepared as $item) {
            $len = strlen($item['bytes']);
            if ($runningBytes > 0 && ($runningBytes + $len) > (self::GEMINI_TOTAL_INLINE_RAW_BYTES_CAP * 2)) {
                Log::warning('EA Chat skipped an oversized inline image to protect Gemini payload limit.', [
                    'skipped_kb' => round($len / 1024, 1),
                    'running_kb' => round($runningBytes / 1024, 1),
                ]);
                continue;
            }
            $runningBytes += $len;
            $parts[] = [
                'inlineData' => [
                    'mimeType' => $item['mime'],
                    'data' => base64_encode($item['bytes']),
                ],
            ];
        }

        return $parts;
    }

    /**
     * Resize and JPEG-compress oversized or high-resolution images with PHP GD before base64 encoding.
     * Leaves already-compact images (<= 500 KB AND <= 1600px on both edges) untouched.
     *
     * @return array{bytes: string, mime: string, compressed: bool, width: int|null, height: int|null}
     */
    public static function optimizeImageBytesForGemini(
        string $rawBytes,
        string $mimeType,
        int $maxDimension = self::GEMINI_IMAGE_MAX_DIMENSION,
        int $jpegQuality = self::GEMINI_IMAGE_JPEG_QUALITY,
        int $compressThresholdBytes = self::GEMINI_IMAGE_COMPRESS_THRESHOLD_BYTES
    ): array {
        $origSize = strlen($rawBytes);
        if ($origSize === 0 || ! function_exists('imagecreatefromstring') || ! function_exists('imagejpeg')) {
            return [
                'bytes' => $rawBytes,
                'mime' => $mimeType,
                'compressed' => false,
                'width' => null,
                'height' => null,
            ];
        }

        $info = @getimagesizefromstring($rawBytes);
        $origW = is_array($info) ? (int) ($info[0] ?? 0) : 0;
        $origH = is_array($info) ? (int) ($info[1] ?? 0) : 0;
        $longestEdge = max($origW, $origH);

        $needsResize = $longestEdge > $maxDimension;
        $needsCompress = $origSize > $compressThresholdBytes;

        if (! $needsResize && ! $needsCompress) {
            return [
                'bytes' => $rawBytes,
                'mime' => $mimeType,
                'compressed' => false,
                'width' => $origW > 0 ? $origW : null,
                'height' => $origH > 0 ? $origH : null,
            ];
        }

        $src = @imagecreatefromstring($rawBytes);
        if (! $src) {
            return [
                'bytes' => $rawBytes,
                'mime' => $mimeType,
                'compressed' => false,
                'width' => $origW > 0 ? $origW : null,
                'height' => $origH > 0 ? $origH : null,
            ];
        }

        $srcW = imagesx($src);
        $srcH = imagesy($src);
        if ($srcW <= 0 || $srcH <= 0) {
            imagedestroy($src);

            return [
                'bytes' => $rawBytes,
                'mime' => $mimeType,
                'compressed' => false,
                'width' => null,
                'height' => null,
            ];
        }

        $scale = max($srcW, $srcH) > $maxDimension
            ? ($maxDimension / max($srcW, $srcH))
            : 1.0;
        $dstW = max(1, (int) round($srcW * $scale));
        $dstH = max(1, (int) round($srcH * $scale));

        $dst = imagecreatetruecolor($dstW, $dstH);
        if (! $dst) {
            imagedestroy($src);

            return [
                'bytes' => $rawBytes,
                'mime' => $mimeType,
                'compressed' => false,
                'width' => $srcW,
                'height' => $srcH,
            ];
        }

        // Fill opaque canvas background before flattening alpha PNGs/WEBPs to JPEG
        $bg = imagecolorallocate($dst, 255, 255, 255);
        imagefilledrectangle($dst, 0, 0, $dstW, $dstH, $bg);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);

        ob_start();
        $encodedOk = imagejpeg($dst, null, max(50, min(95, $jpegQuality)));
        $jpegBytes = ob_get_clean();

        imagedestroy($dst);
        imagedestroy($src);

        if (! $encodedOk || ! is_string($jpegBytes) || $jpegBytes === '') {
            return [
                'bytes' => $rawBytes,
                'mime' => $mimeType,
                'compressed' => false,
                'width' => $srcW,
                'height' => $srcH,
            ];
        }

        // Keep compressed JPEG whenever we resized OR actually shrank the byte payload
        if ($needsResize || strlen($jpegBytes) < $origSize) {
            return [
                'bytes' => $jpegBytes,
                'mime' => 'image/jpeg',
                'compressed' => true,
                'width' => $dstW,
                'height' => $dstH,
            ];
        }

        return [
            'bytes' => $rawBytes,
            'mime' => $mimeType,
            'compressed' => false,
            'width' => $srcW,
            'height' => $srcH,
        ];
    }

    /**
     * Delete (default, including stored attachment directory) or archive an owned thread.
     */
    public function deleteOrArchiveThread(EaChatThread $thread, bool $archive = false): bool
    {
        if ($archive) {
            $thread->archived_at = now();
            $thread->save();

            return true;
        }

        $threadDir = self::ATTACHMENT_BASE_DIR . '/' . $thread->id;
        $deleted = (bool) $thread->delete();

        if ($deleted) {
            try {
                Storage::disk(self::ATTACHMENT_DISK)->deleteDirectory($threadDir);
            } catch (\Throwable $e) {
                Log::warning('Failed to clean up deleted EA chat attachment directory.', [
                    'dir' => $threadDir,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $deleted;
    }

    /**
     * Generate a concise title when the thread starts with an image-only message.
     *
     * @param  array<int, array<string, mixed>>  $attachments
     */
    public function generateImageOnlyTitle(array $attachments): string
    {
        $first = $attachments[0] ?? null;
        $origName = is_array($first) ? trim((string) ($first['original_name'] ?? '')) : '';
        $stem = trim((string) pathinfo($origName, PATHINFO_FILENAME));
        $stem = trim((string) preg_replace('/[_\-]+/', ' ', $stem));
        $stem = trim((string) preg_replace('/\s+/', ' ', $stem));

        $isGeneric = $stem === ''
            || preg_match('/^(?:image|img|photo|picture|screenshot|pasted|clipboard|capture|whatsapp\s+image|dcim)[\s0-9]*$/i', $stem) === 1;

        if (! $isGeneric && mb_strlen($stem) >= 3) {
            $label = mb_strtoupper(mb_substr($stem, 0, 1)) . mb_substr($stem, 1);

            return Str::limit('Image: ' . $label, 58, '…');
        }

        return count($attachments) > 1 ? 'Visual Analysis (' . count($attachments) . ' Images)' : 'Screenshot Analysis';
    }

    private function normalizeImageMimeType(UploadedFile $file): string
    {
        $mime = strtolower(trim((string) ($file->getMimeType() ?: $file->getClientMimeType())));
        if ($mime === 'image/jpg') {
            return 'image/jpeg';
        }
        if (in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            return $mime;
        }

        $ext = strtolower(trim((string) $file->getClientOriginalExtension()));

        return match ($ext) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };
    }

    /**
     * Generate a crisp, human-readable short title (max 60 chars) from the first user prompt.
     */
    public function generateShortTitle(string $firstUserMessage): string
    {
        $clean = trim((string) preg_replace('/[\r\n\t]+/', ' ', $firstUserMessage));
        $clean = trim((string) preg_replace('/\*\*|__|`|#+/', '', $clean));
        $clean = trim((string) preg_replace('/\s+/', ' ', $clean));

        // Strip conversational greeting + polite filler openers sequentially when substantial topic text follows
        foreach ([
            '/^(?:hey|hi|hello|dear)\s+(?:laleen(?:\s+ea)?|nika)[,:\s\-]+/i',
            '/^(?:(?:please|pls)\s+|can\s+you\s+(?:please\s+)?|could\s+you\s+(?:please\s+)?)/i',
        ] as $prefixPattern) {
            $stripped = (string) preg_replace($prefixPattern, '', $clean);
            if (mb_strlen(trim($stripped)) >= 8) {
                $clean = trim($stripped);
            }
        }

        $clean = rtrim($clean, " \t\n\r\0\x0B?!.:;");

        if ($clean === '') {
            return 'Executive Chat';
        }

        $firstChar = mb_strtoupper(mb_substr($clean, 0, 1));
        $clean = $firstChar . mb_substr($clean, 1);

        if (mb_strlen($clean) <= 58) {
            return $clean;
        }

        $cut = mb_substr($clean, 0, 56);
        $lastSpace = mb_strrpos($cut, ' ');
        if ($lastSpace !== false && $lastSpace >= 24) {
            $cut = mb_substr($cut, 0, $lastSpace);
        }

        return rtrim($cut, " ,;:-") . '…';
    }

    /**
     * Sanitize 2–4 summary bullets from Gemini output.
     *
     * @param  array<int, mixed>  $rawBullets
     * @return list<string>
     */
    private function sanitizeSummaryBullets(array $rawBullets): array
    {
        $clean = [];
        $seen = [];

        foreach ($rawBullets as $raw) {
            if (! is_string($raw)) {
                continue;
            }
            $line = ltrim(trim((string) preg_replace('/\s+/', ' ', $raw)), "-•* \t");
            $line = trim((string) preg_replace('/\*\*(.+?)\*\*/', '$1', $line));
            if ($line === '' || mb_strlen($line) < 8) {
                continue;
            }
            if (preg_match(self::SENSITIVE_PATTERN, $line) === 1) {
                continue;
            }
            $key = strtolower($line);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $clean[] = Str::limit($line, 200, '...');
            if (count($clean) >= 4) {
                break;
            }
        }

        return $clean;
    }

    /**
     * Deterministic 2–4 bullet summary fallback when Gemini is unavailable or unconfigured.
     *
     * @param  Collection<int, EaChatMessage>  $messages
     * @return list<string>
     */
    private function buildDeterministicSummaryBullets(Collection $messages): array
    {
        $bullets = [];

        $userTopics = $messages
            ->where('role', EaChatMessage::ROLE_USER)
            ->pluck('content')
            ->map(fn (string $c) => trim((string) preg_replace('/\s+/', ' ', $c)))
            ->filter(fn (string $c) => $c !== '' && preg_match(self::SENSITIVE_PATTERN, $c) !== 1)
            ->values();

        if ($userTopics->isNotEmpty()) {
            $firstTopic = Str::limit((string) $userTopics->first(), 140, '...');
            $bullets[] = 'Topic raised: ' . $firstTopic;
            if ($userTopics->count() > 1) {
                $lastTopic = Str::limit((string) $userTopics->last(), 140, '...');
                if (strcasecmp($firstTopic, $lastTopic) !== 0) {
                    $bullets[] = 'Latest follow-up: ' . $lastTopic;
                }
            }
        }

        $lastAssistant = $messages
            ->where('role', EaChatMessage::ROLE_ASSISTANT)
            ->last();

        if ($lastAssistant) {
            $cleanReply = trim((string) preg_replace('/\*\*(.+?)\*\*/', '$1', (string) $lastAssistant->content));
            $replyLines = array_values(array_filter(array_map(
                static fn (string $l) => ltrim(trim($l), "-•*# \t"),
                preg_split('/\r\n|\r|\n/', $cleanReply) ?: []
            ), static fn (string $l) => $l !== '' && mb_strlen($l) >= 10 && preg_match(self::SENSITIVE_PATTERN, $l) !== 1));

            foreach (array_slice($replyLines, 0, 2) as $rl) {
                $bullets[] = 'EA takeaway: ' . Str::limit($rl, 165, '...');
                if (count($bullets) >= 4) {
                    break;
                }
            }
        }

        return array_slice($bullets, 0, 4);
    }
}
