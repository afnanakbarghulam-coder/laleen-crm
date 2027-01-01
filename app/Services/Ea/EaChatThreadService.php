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
        array $uploadedFiles = []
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

        // Store uploaded images under private `ea-chat-attachments/{thread_id}/`
        $storedAttachments = $this->storeUploadedAttachments($thread, $uploadedFiles);
        $effectivePromptForLlm = $cleanPrompt !== ''
            ? $cleanPrompt
            : (! empty($storedAttachments) ? self::DEFAULT_IMAGE_PROMPT : '');

        // Load prior turns from DB BEFORE saving the new user prompt.
        // Older turns stay strictly text-only (relying on EA's prior analysis + summary, never re-sending heavy base64 blobs).
        $existingMessages = $thread->messages()
            ->reorder('id', 'desc')
            ->limit(self::DB_HISTORY_TURNS_LIMIT)
            ->get()
            ->reverse()
            ->values();

        $isFirstMessage = $existingMessages->isEmpty();

        $historyForLlm = $existingMessages->isNotEmpty()
            ? $existingMessages->map(static function (EaChatMessage $m): array {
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

                return [
                    'role' => $m->role,
                    'content' => $text,
                ];
            })->all()
            : $clientHistoryFallback;

        // 1. Immediately persist user message (text and/or image attachments) & auto-generate title on first turn
        $userMessage = EaChatMessage::create([
            'thread_id' => $thread->id,
            'role' => EaChatMessage::ROLE_USER,
            'content' => $cleanPrompt,
            'mode' => $safeMode,
            'attachments' => ! empty($storedAttachments) ? $storedAttachments : null,
            'metadata' => null,
        ]);

        if ($isFirstMessage || trim((string) $thread->title) === '' || $thread->title === EaChatThread::DEFAULT_TITLE) {
            $thread->title = $cleanPrompt !== ''
                ? $this->generateShortTitle($cleanPrompt)
                : $this->generateImageOnlyTitle($storedAttachments);
        }
        $thread->last_message_at = $referenceNow;
        $thread->save();

        // 2. Call Command Center AI engine (injects Executive Memory + last 5 recent thread summaries + current-turn inlineData vision)
        $result = $commandCenter->ask(
            prompt: $effectivePromptForLlm,
            mode: $safeMode,
            history: $historyForLlm,
            actor: $user,
            currentThreadId: (int) $thread->id,
            imageAttachments: $storedAttachments
        );

        $replyText = trim((string) ($result['reply'] ?? ''));
        if ($replyText === '') {
            $replyText = 'AI Chief of Staff could not generate a response right now. Please try again.';
        }

        // 3. Immediately persist assistant reply + metadata
        $assistantMetadata = array_filter([
            'model' => $result['model'] ?? null,
            'ai_live' => $result['ai_live'] ?? false,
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

        // 4. Periodic cross-chat memory summarization (every 6 messages: 6, 12, 18, ...)
        $totalMessages = $thread->messages()->count();
        $summaryUpdated = false;
        $memoriesExtractedCount = 0;

        if (
            $totalMessages >= self::PERIODIC_SUMMARY_INTERVAL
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
            'thread_id' => (int) $thread->id,
            'thread' => $thread->toApiSummaryArray(),
            'user_message' => $userMessage->toApiArray(),
            'assistant_message' => $assistantMessage->toApiArray(),
            'summary_updated' => $summaryUpdated,
            'memories_extracted_count' => $memoriesExtractedCount,
        ]);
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
     * @param  array<int, array<string, mixed>>  $attachments
     * @return list<array{inlineData: array{mimeType: string, data: string}}>
     */
    public static function buildGeminiInlineImageParts(array $attachments): array
    {
        $parts = [];
        $disk = Storage::disk(self::ATTACHMENT_DISK);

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

            $parts[] = [
                'inlineData' => [
                    'mimeType' => $mime,
                    'data' => base64_encode($rawBytes),
                ],
            ];
        }

        return $parts;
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
