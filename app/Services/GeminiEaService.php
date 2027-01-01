<?php

namespace App\Services;

use App\Models\AiEaLog;
use App\Models\EaExecutiveMemory;
use App\Services\Ea\CrmOperationalBible;
use App\Services\Ea\EaChatThreadService;
use App\Services\Ea\EaExecutiveMemoryService;
use App\Services\OpsAuditService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

class GeminiEaService
{
    public const TIER_ROUTINE = 'routine';
    public const TIER_EXECUTIVE = 'executive';

    public function __construct(
        private ?CrmOperationalBible $bible = null
    ) {
    }

    public function operationalBible(): CrmOperationalBible
    {
        return $this->bible ??= app(CrmOperationalBible::class);
    }

    public function isConfigured(): bool
    {
        return $this->apiKey() !== '';
    }

    public function fastModel(): string
    {
        return trim((string) config('services.gemini.ea_fast_model', 'gemini-3.5-flash-lite')) ?: 'gemini-3.5-flash-lite';
    }

    public function briefModel(): string
    {
        return trim((string) config('services.gemini.ea_brief_model', 'gemini-4-neon')) ?: 'gemini-4-neon';
    }

    public function fallbackModel(): string
    {
        return trim((string) config('services.gemini.ea_fallback_model', 'gemini-3.5-flash-lite')) ?: 'gemini-3.5-flash-lite';
    }

    protected function apiKey(): string
    {
        return trim((string) (config('services.gemini.key') ?: config('services.gemini.api_key', '')));
    }

    /**
     * Extract an Asia/Qatar Carbon timestamp from an OpsAuditService snapshot when present.
     *
     * @param  array<string, mixed>  $auditSnapshot
     */
    protected function parseAuditTimestamp(array $auditSnapshot): ?Carbon
    {
        $raw = trim((string) data_get($auditSnapshot, 'meta.generated_at', ''));
        if ($raw === '') {
            return null;
        }

        try {
            return Carbon::parse($raw, OpsAuditService::TIMEZONE);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Core hybrid-routed Gemini REST completion with automatic fallback and `ai_ea_logs` token telemetry.
     *
     * - TIER_ROUTINE   -> `gemini-3.5-flash-lite` (`thinkingLevel: minimal` for ultra-low cost)
     * - TIER_EXECUTIVE -> `gemini-4-neon` (`thinkingLevel: low`, falls back cleanly to `gemini-3.5-flash-lite` on timeout/error)
     *
     * @return array{ok: bool, text: string, model_used: string, fallback_used: bool, tokens_in: int, tokens_out: int, error: string|null}
     */
    public function generate(
        string $tier,
        string $systemPrompt,
        string $userPrompt,
        string $channel = AiEaLog::CHANNEL_DM,
        string $promptSummary = '',
        bool $expectJson = false,
        int $maxOutputTokens = 1024,
        ?array $responseSchema = null,
        array $inlineAttachments = []
    ): array {
        $primaryModel = $tier === self::TIER_EXECUTIVE ? $this->briefModel() : $this->fastModel();
        $modelsToTry = $tier === self::TIER_EXECUTIVE
            ? array_values(array_unique([$primaryModel, $this->fallbackModel()]))
            : [$primaryModel];

        $apiKey = $this->apiKey();
        if ($apiKey === '') {
            $this->recordLog(
                direction: AiEaLog::DIRECTION_OUT,
                channel: $channel,
                modelUsed: 'fallback:no-key',
                promptSummary: $promptSummary ?: Str::limit($userPrompt, 180),
                responseSummary: 'GEMINI_API_KEY missing; deterministic fallback used.',
                tokensIn: 0,
                tokensOut: 0
            );

            return [
                'ok' => false,
                'text' => '',
                'model_used' => 'fallback:no-key',
                'fallback_used' => true,
                'tokens_in' => 0,
                'tokens_out' => 0,
                'error' => 'GEMINI_API_KEY is not configured.',
            ];
        }

        $lastError = null;
        $verifySsl = (bool) config('services.gemini.verify_ssl', true);

        $userParts = [
            ['text' => trim($userPrompt) !== '' ? $userPrompt : EaChatThreadService::DEFAULT_IMAGE_PROMPT],
        ];
        if (! empty($inlineAttachments)) {
            foreach (EaChatThreadService::buildGeminiInlineImageParts($inlineAttachments) as $imgPart) {
                $userParts[] = $imgPart;
            }
        }

        for ($pass = 0; $pass < 2; $pass++) {
            $sawTransientError = false;

            foreach ($modelsToTry as $idx => $model) {
                $payload = [
                    'system_instruction' => [
                        'parts' => [['text' => $systemPrompt]],
                    ],
                    'contents' => [
                        [
                            'role' => 'user',
                            'parts' => $userParts,
                        ],
                    ],
                    'generationConfig' => [
                        'temperature' => $expectJson ? 0.1 : 0.3,
                        'maxOutputTokens' => $maxOutputTokens,
                    ],
                ];

                if ($expectJson) {
                    $payload['generationConfig']['responseMimeType'] = 'application/json';
                    if ($responseSchema !== null) {
                        $payload['generationConfig']['responseSchema'] = $responseSchema;
                    }
                }

                // Keep thinking cost & latency tightly aligned to each model's documented thinkingLevel support:
                // - `gemini-3.5-flash-lite` supports: minimal (default), low, medium, high -> use `minimal`
                // - `gemini-4-neon` supports: low, medium, high (default), xhigh -> use `low` (never `minimal`)
                if (str_contains($model, 'flash-lite')) {
                    $payload['generationConfig']['thinkingConfig'] = [
                        'thinkingLevel' => 'minimal',
                    ];
                } elseif ($tier === self::TIER_EXECUTIVE) {
                    $payload['generationConfig']['thinkingConfig'] = [
                        'thinkingLevel' => 'low',
                    ];
                }

                $endpoint = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$apiKey}";

                try {
                    $response = Http::connectTimeout(15)
                        ->timeout($tier === self::TIER_EXECUTIVE ? 90 : 30)
                        ->acceptJson()
                        ->when(! $verifySsl || app()->environment('local'), fn ($h) => $h->withoutVerifying())
                        ->post($endpoint, $payload);

                    if (! $response->successful()) {
                        if ($response->serverError() || $response->status() === 408) {
                            $sawTransientError = true;
                        }
                        $lastError = "Gemini {$model} HTTP {$response->status()}: " . Str::limit($response->body(), 180);
                        Log::warning('GeminiEaService request failed, attempting fallback if available.', [
                            'model' => $model,
                            'status' => $response->status(),
                            'pass' => $pass,
                        ]);
                        continue;
                    }

                    $json = $response->json();
                    $text = $this->extractTextFromResponse($json);
                    $tokensIn = (int) data_get($json, 'usageMetadata.promptTokenCount', 0);
                    $tokensOut = (int) data_get($json, 'usageMetadata.candidatesTokenCount', 0)
                        + (int) data_get($json, 'usageMetadata.thoughtsTokenCount', 0);

                    if ($text === '') {
                        $lastError = "Gemini {$model} returned empty text.";
                        continue;
                    }

                    $this->recordLog(
                        direction: AiEaLog::DIRECTION_OUT,
                        channel: $channel,
                        modelUsed: $model,
                        promptSummary: $promptSummary ?: Str::limit($userPrompt, 200),
                        responseSummary: Str::limit(strip_tags($text), 300),
                        tokensIn: $tokensIn,
                        tokensOut: $tokensOut
                    );

                    return [
                        'ok' => true,
                        'text' => $text,
                        'model_used' => $model,
                        'fallback_used' => $idx > 0 || $pass > 0,
                        'tokens_in' => $tokensIn,
                        'tokens_out' => $tokensOut,
                        'error' => null,
                    ];
                } catch (Throwable $e) {
                    $sawTransientError = true;
                    $lastError = "Gemini {$model} exception: " . $e->getMessage();
                    Log::warning('GeminiEaService exception, attempting fallback if available.', [
                        'model' => $model,
                        'pass' => $pass,
                        'exception' => $e::class,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            if ($sawTransientError && $pass === 0) {
                if (! app()->runningUnitTests()) {
                    usleep(1500000);
                }
                continue;
            }

            break;
        }

        $this->recordLog(
            direction: AiEaLog::DIRECTION_OUT,
            channel: $channel,
            modelUsed: 'fallback:error',
            promptSummary: $promptSummary ?: Str::limit($userPrompt, 200),
            responseSummary: Str::limit((string) $lastError, 260),
            tokensIn: 0,
            tokensOut: 0
        );

        return [
            'ok' => false,
            'text' => '',
            'model_used' => 'fallback:error',
            'fallback_used' => true,
            'tokens_in' => 0,
            'tokens_out' => 0,
            'error' => $lastError,
        ];
    }

    /**
     * Generate Morning or Evening Executive Brief for Owner DM (`gemini-4-neon` -> fallback `gemini-3.5-flash-lite`).
     *
     * @param  array<string, mixed>  $auditSnapshot
     * @return array{ok: bool, text: string, model_used: string, fallback_used: bool, tokens_in: int, tokens_out: int}
     */
    public function generateExecutiveBrief(string $briefType, array $auditSnapshot, string $channel = AiEaLog::CHANNEL_CRON): array
    {
        $isEvening = strtolower($briefType) === 'evening';
        $title = $isEvening ? 'Evening Executive Wrap-Up' : 'Morning Executive Brief';

        $biblePrompt = $this->operationalBible()->forExecutivePrompt();
        $asOf = $this->parseAuditTimestamp($auditSnapshot);
        $timeRule = $this->operationalBible()->timeAndDeadlineRule($asOf);

        $system = <<<SYS
{$biblePrompt}

{$timeRule}

CHANNEL & BRIEF FORMATTING RULES (Telegram Owner DM):
- Write a warm, human, sharp Telegram HTML executive brief for Afnan.
- Use ONLY valid Telegram HTML tags: <b>, <i>, <code>. Never use Markdown (** or # or ```).
- Lead with the bottom line first, then clean scannable bullets with <b>bold</b> numbers, then the bottleneck.
- Every operational problem MUST name: who owns it, the exact metric, and a realistic future deadline (NEVER a past clock time; after 22:00 AST default urgent deadlines to tomorrow morning such as Tomorrow, 10:00 AM AST).
- Keep the brief concise, scannable, and under 2,600 characters. Zero robotic stiffness, corporate fluff, or bureaucratic policy disclaimers.
SYS;

        $posEnabled = CrmOperationalBible::isSalonFloorPosCheckoutsEnabled();
        $branchSectionEvening = $posEnabled
            ? '(4) Old Airport vs Al Wakrah bookings, unpaid checkout logging gaps & 14-day ad attribution revenue'
            : '(4) Old Airport vs Al Wakrah bookings, Weekly Staff Evaluations, 48h Complaints SLA, Branch Stock Health & 14-day ad attribution revenue (exclude POS checkout completion — salon floor POS checkouts are offline)';
        $branchSectionMorning = $posEnabled
            ? '(4) Old Airport vs Al Wakrah bookings, unpaid payment logging gaps & 14-day ad revenue pulse'
            : '(4) Old Airport vs Al Wakrah bookings, Weekly Staff Evaluations, 48h Complaints SLA, Branch Stock Health & 14-day ad revenue pulse (exclude POS checkout completion — salon floor POS checkouts are offline)';

        $focusInstructions = $isEvening
            ? "Cover: (1) What closed today with verified review remarks vs what slipped, (2) Chat lead follow-up rate, unassigned/stalled leads for Zoya, Areeba & Laden, (3) Content Calendar Execution to Date % & Overdue Reels/Stories for BOTH Laleen Beauty Salon & Laleen Rituals plus Red/Yellow offers, {$branchSectionEvening}, (5) Top 3 concrete priorities for tomorrow morning."
            : "Cover: (1) Today's due, overdue, unassigned & stalled leads (Zoya, Areeba, Laden) + unscheduled bookings, (2) Open/overdue Ops Tracker items & missing review remarks, (3) Content Calendar Execution to Date %, Overdue Reels/Stories & missing covers across BOTH Laleen Beauty Salon & Laleen Rituals + Red/Yellow offers & paid-ad alignment flags, {$branchSectionMorning}, (5) Immediate Owner decisions or root-cause bottlenecks.";

        $userPrompt = "{$title} ({$auditSnapshot['meta']['date_label']} · Asia/Qatar)\n"
            . "{$focusInstructions}\n\n"
            . "LIVE CRM AUDIT JSON:\n"
            . json_encode($auditSnapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $res = $this->generate(
            tier: self::TIER_EXECUTIVE,
            systemPrompt: $system,
            userPrompt: $userPrompt,
            channel: $channel,
            promptSummary: "{$title} ({$auditSnapshot['meta']['date']})",
            expectJson: false,
            maxOutputTokens: 4096
        );

        if ($res['ok'] && trim($res['text']) !== '') {
            return $res;
        }

        // Deterministic fallback brief so scheduled briefs never fail silently even if API is down
        return [
            'ok' => true,
            'text' => $this->buildDeterministicBriefHtml($briefType, $auditSnapshot),
            'model_used' => $res['model_used'],
            'fallback_used' => true,
            'tokens_in' => $res['tokens_in'],
            'tokens_out' => $res['tokens_out'],
        ];
    }

    /**
     * Answer Owner DM natural-language CRM queries (`gemini-4-neon` -> fallback `gemini-3.5-flash-lite`).
     *
     * @param  array<string, mixed>  $auditSnapshot
     * @return array{ok: bool, text: string, model_used: string, fallback_used: bool, tokens_in: int, tokens_out: int}
     */
    public function answerOwnerQuery(string $question, array $auditSnapshot, string $channel = AiEaLog::CHANNEL_DM): array
    {
        $biblePrompt = $this->operationalBible()->forExecutivePrompt();
        $asOf = $this->parseAuditTimestamp($auditSnapshot);
        $timeRule = $this->operationalBible()->timeAndDeadlineRule($asOf);

        $system = <<<SYS
{$biblePrompt}

{$timeRule}

CHANNEL & RESPONSE RULES (Telegram Owner DM Q&A):
- Answer Afnan's operational question warmly and directly using the live CRM JSON snapshot below.
- Use ONLY valid Telegram HTML tags (<b>, <i>, <code>). Never output Markdown syntax.
- Lead with the bottom line first, then clean scannable bullets with <b>bold</b> numbers, then the bottleneck—ending any problem with Owner + Metric + a realistic future Deadline (NEVER a past clock time).
- Never guess, bluff, or sound bureaucratic/policy-bound. If a metric isn't in the live JSON snapshot, speak warmly and plainly like a real human COO (e.g., "I don't have live access to that yet, and I won't promise a manual pull I can't automate—here's what I can see right now...") and suggest an ops task for the responsible staff member.
- Stay crisp and executive-ready (short lead + scannable bullets unless a deep dive is requested; always under 1,800 characters).
SYS;

        $userPrompt = "OWNER QUESTION:\n{$question}\n\n"
            . "LIVE CRM SNAPSHOT ({$auditSnapshot['meta']['generated_at']} Asia/Qatar):\n"
            . json_encode($auditSnapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $res = $this->generate(
            tier: self::TIER_EXECUTIVE,
            systemPrompt: $system,
            userPrompt: $userPrompt,
            channel: $channel,
            promptSummary: 'Owner Q&A: ' . Str::limit($question, 160),
            expectJson: false,
            maxOutputTokens: 2500
        );

        if ($res['ok'] && trim($res['text']) !== '') {
            return $res;
        }

        return [
            'ok' => true,
            'text' => $this->buildDeterministicBriefHtml('morning', $auditSnapshot),
            'model_used' => $res['model_used'],
            'fallback_used' => true,
            'tokens_in' => $res['tokens_in'],
            'tokens_out' => $res['tokens_out'],
        ];
    }

    /**
     * Validate whether a staff completion remark is specific enough to close an Ops Tracker item (`gemini-3.5-flash-lite`).
     *
     * @return array{is_valid: bool, reason: string, clean_remark: string, model_used: string}
     */
    public function validateReviewRemark(string $taskTitle, string $remarkText, string $channel = AiEaLog::CHANNEL_TOPIC): array
    {
        $clean = trim(preg_replace('/\s+/', ' ', $remarkText) ?? $remarkText);

        // Fast local rejection of empty or generic one-word replies ("done", "ok", "fixed", "yes")
        $lowEffortPattern = '/^(?:done|ok|okay|k|fixed|completed|finished|yes|yep|sure|updated|noted|check|checked|all good|sorted)[\s.!✅]*$/i';
        if (mb_strlen($clean) < 10 || preg_match($lowEffortPattern, $clean) === 1) {
            return [
                'is_valid' => false,
                'reason' => 'Please include a brief, concrete remark explaining what was completed or verified (at least 10 characters, not just "done").',
                'clean_remark' => $clean,
                'model_used' => 'rule:min-remark',
            ];
        }

        if (! $this->isConfigured()) {
            return [
                'is_valid' => true,
                'reason' => 'Accepted.',
                'clean_remark' => $clean,
                'model_used' => 'rule:accepted',
            ];
        }

        $system = $this->operationalBible()->forRoutineClassificationPrompt()
            . "\n\nYou validate Ops Tracker completion remarks for Laleen-CRM. Return strict JSON: {\"is_valid\": boolean, \"reason\": string, \"clean_remark\": string}. Reject vague/filler replies (\"done\", \"ok\", \"working on it\", \"will do\"). Accept any concrete completion summary describing what action/proof/outcome was delivered.";
        $prompt = "Task: {$taskTitle}\nStaff reply: {$clean}";

        $res = $this->generate(
            tier: self::TIER_ROUTINE,
            systemPrompt: $system,
            userPrompt: $prompt,
            channel: $channel,
            promptSummary: 'Validate remark: ' . Str::limit($taskTitle, 120),
            expectJson: true,
            maxOutputTokens: 350
        );

        if ($res['ok']) {
            $decoded = json_decode($res['text'], true);
            if (is_array($decoded) && array_key_exists('is_valid', $decoded)) {
                return [
                    'is_valid' => (bool) $decoded['is_valid'],
                    'reason' => trim((string) ($decoded['reason'] ?? '')) ?: 'Please provide a specific completion remark.',
                    'clean_remark' => trim((string) ($decoded['clean_remark'] ?? $clean)) ?: $clean,
                    'model_used' => $res['model_used'],
                ];
            }
        }

        return [
            'is_valid' => true,
            'reason' => 'Accepted.',
            'clean_remark' => $clean,
            'model_used' => $res['model_used'],
        ];
    }

    /**
     * Classify a staff member's natural-language reply in an HQ topic (`gemini-3.5-flash-lite`).
     *
     * @return array{intent: string, summary: string, has_valid_remark: bool, model_used: string}
     */
    public function parseStaffReply(
        string $taskTitle,
        string $replyText,
        bool $requiresRemark,
        string $channel = AiEaLog::CHANNEL_TOPIC
    ): array {
        $clean = trim(preg_replace('/\s+/', ' ', $replyText) ?? $replyText);
        $lower = mb_strtolower($clean);

        // Quick deterministic fallback classifier if API is unavailable or fails
        $heuristic = static function () use ($clean, $lower, $requiresRemark): array {
            if (preg_match('/\b(blocked|stuck|cannot|can\'t|waiting on|issue|problem|need approval)\b/i', $lower)) {
                return ['intent' => 'blocked', 'summary' => $clean, 'has_valid_remark' => false, 'model_used' => 'rule:heuristic'];
            }
            if (preg_match('/\b(eta|tomorrow|by\s+\d|at\s+\d|later today|in\s+\d+\s*(?:h|hr|hour|min)|delay|reschedul)\b/i', $lower)) {
                return ['intent' => 'eta_update', 'summary' => $clean, 'has_valid_remark' => false, 'model_used' => 'rule:heuristic'];
            }
            if (preg_match('/\b(done|completed|finished|uploaded|published|sent|booked|resolved|updated|posted|fixed)\b/i', $lower)) {
                $isConcrete = mb_strlen($clean) >= 12 && ! preg_match('/^(?:done|completed|finished|fixed|updated|ok)[\s.!✅]*$/i', $clean);

                return [
                    'intent' => 'completed',
                    'summary' => $clean,
                    'has_valid_remark' => ! $requiresRemark || $isConcrete,
                    'model_used' => 'rule:heuristic',
                ];
            }

            return ['intent' => 'acknowledged', 'summary' => $clean, 'has_valid_remark' => false, 'model_used' => 'rule:heuristic'];
        };

        if (! $this->isConfigured()) {
            return $heuristic();
        }

        $system = $this->operationalBible()->forRoutineClassificationPrompt()
            . "\n\nClassify a Laleen staff reply to an accountability task nudge. Return strict JSON: {\"intent\": \"completed\"|\"eta_update\"|\"blocked\"|\"acknowledged\"|\"unrelated\", \"summary\": string, \"has_valid_remark\": boolean}. Set has_valid_remark=true ONLY if intent==\"completed\" AND the reply gives concrete proof/details of what was completed (not just \"done\" or \"ok\").";
        $prompt = "Task: {$taskTitle}\nRequires concrete remark: " . ($requiresRemark ? 'yes' : 'no') . "\nReply: {$clean}";

        $res = $this->generate(
            tier: self::TIER_ROUTINE,
            systemPrompt: $system,
            userPrompt: $prompt,
            channel: $channel,
            promptSummary: 'Parse topic reply: ' . Str::limit($clean, 140),
            expectJson: true,
            maxOutputTokens: 350
        );

        if ($res['ok']) {
            $decoded = json_decode($res['text'], true);
            $allowed = ['completed', 'eta_update', 'blocked', 'acknowledged', 'unrelated'];
            if (is_array($decoded) && in_array($decoded['intent'] ?? '', $allowed, true)) {
                return [
                    'intent' => (string) $decoded['intent'],
                    'summary' => trim((string) ($decoded['summary'] ?? $clean)) ?: $clean,
                    'has_valid_remark' => (bool) ($decoded['has_valid_remark'] ?? false),
                    'model_used' => $res['model_used'],
                ];
            }
        }

        return $heuristic();
    }

    /**
     * Generate a concise executive summary + structured action items from a Live Voice call
     * or Google Meet transcript (`gemini-4-neon` -> fallback `gemini-3.5-flash-lite` -> deterministic fallback).
     *
     * @param  list<array<string, mixed>>  $transcript
     * @return array{
     *   ok: bool,
     *   summary: string,
     *   decisions: list<string>,
     *   action_items: list<array{title: string, owner: string, scope: string, priority: string}>,
     *   model_used: string,
     *   tokens_in: int,
     *   tokens_out: int
     * }
     */
    public function generateCallOrMeetingSummary(
        string $kind,
        string $title,
        array $transcript,
        string $channel = AiEaLog::CHANNEL_DM,
        ?string $callerName = null,
        ?string $callerRole = null
    ): array {
        $resolvedCallerName = trim((string) ($callerName ?? ''));
        $resolvedCallerRole = trim((string) ($callerRole ?? ''));
        $fallbackUserSpeaker = $resolvedCallerName !== ''
            ? ($resolvedCallerRole !== '' ? "{$resolvedCallerRole} ({$resolvedCallerName})" : $resolvedCallerName)
            : 'Owner';

        $lines = [];
        foreach ($transcript as $turn) {
            if (! is_array($turn)) {
                continue;
            }
            $rawSpeaker = $turn['speaker'] ?? $turn['source'] ?? 'Speaker';
            $speaker = is_scalar($rawSpeaker) ? trim((string) $rawSpeaker) : 'Speaker';
            if ($speaker === 'model') {
                $speaker = 'Nika (Laleen EA)';
            } elseif ($speaker === 'user') {
                $speaker = $fallbackUserSpeaker;
            }
            $rawText = $turn['text'] ?? '';
            $text = is_scalar($rawText) ? trim((string) $rawText) : '';
            if ($text !== '') {
                $lines[] = "{$speaker}: {$text}";
            }
        }

        if (empty($lines)) {
            return [
                'ok' => true,
                'summary' => "Completed {$kind} session ({$title}) with no recorded transcript lines.",
                'decisions' => [],
                'action_items' => [],
                'executive_memories' => [],
                'model_used' => 'rule:empty-transcript',
                'tokens_in' => 0,
                'tokens_out' => 0,
            ];
        }

        // Preserve complete long bilingual (English + Urdu) transcripts without silently truncating half the call.
        $joinedTranscript = Str::limit(implode("\n", $lines), 180000);
        $bible = $this->operationalBible()->forExecutivePrompt();
        $timeRule = $this->operationalBible()->timeAndDeadlineRule();
        $handoffDetected = self::detectCoOwnerHandoffInTranscript($lines, $resolvedCallerName);
        $handoffNote = $handoffDetected !== null
            ? "- DETECTED CO-OWNER HANDOFF IN TRANSCRIPT: Line #{$handoffDetected['line_number']} explicitly hands the mic to Co-Owner **{$handoffDetected['handoff_to']}** (\"{$handoffDetected['excerpt']}\"). Attribute ALL statements, creative decisions, founder reel scripts, and personal commitments from that point onward to **{$handoffDetected['handoff_to']}**—NEVER lump {$handoffDetected['handoff_to']}'s commitments under {$resolvedCallerName}.\n"
            : '';

        $callerAttributionBlock = $resolvedCallerName !== ''
            ? "ACTIVE CALLER / CO-OWNER SPEAKER ATTRIBUTION:\n"
                . "- The logged-in host who started this {$kind} is {$resolvedCallerName}" . ($resolvedCallerRole !== '' ? " ({$resolvedCallerRole})" : '') . ".\n"
                . "- Attribute executive decisions, approvals, and directives made directly by {$resolvedCallerName} to {$resolvedCallerName}.\n"
                . "- CO-OWNER HANDOFF RULE (CRITICAL): If the transcript explicitly indicates a handoff to the other Co-Owner (for example, \"Sundus will talk to you\", \"here's Sundus\", \"this is Sundus\", or handing over to Afnan), attribute all subsequent comments, creative directions, and personal commitments (such as Sundus's founder reel scripts, content shoots, or brand approvals) strictly to **Sundus** (or **Afnan** if handed back), setting `\"owner\": \"Sundus\"` on Sundus's action items—NEVER misattribute Sundus's commitments to Afnan.\n"
                . $handoffNote . "\n"
            : '';

        $system = <<<SYS
{$bible}

{$timeRule}

{$callerAttributionBlock}MEETING / CALL BRIEF EXTRACTION RULES:
Analyze the complete {$kind} transcript below (which may contain English, Urdu/اردو, and Roman Urdu code-switching—interpret all bilingual turns accurately and output clean English) under the Leila Hormozi COO Standard and return STRICT JSON matching the response schema:
{
  "summary": "Bottom line first in 2-4 short, crisp sentences: exact outcomes, decisions attributed to the exact speaker, numbers mentioned, and bottlenecks (plain text, zero corporate fluff, no markdown).",
  "decisions": ["Key decision 1", "Key decision 2"],
  "action_items": [
    {
      "title": "Imperative verb + concrete deliverable & exact metric (e.g., 'Post stylist job ad and schedule branch trial runs for Old Airport replacement')",
      "owner": "Exact team member name from the official roster (Afnan, Sundus, Ahana, Rhea, Laden, Zoya, Areeba, Ayan, Minal, Shaukat)",
      "deadline": "Realistic future deadline in Asia/Qatar time (e.g., 'Today, 5:00 PM AST' or 'Tomorrow, 10:00 AM AST')",
      "scope": "Old Airport|Al Wakrah|Marketing & Ads|Laleen Rituals|CRM & General",
      "priority": "normal|urgent"
    }
  ],
  "executive_memories": [
    {
      "category": "owner_directive|team_context|temporary_exception|strategic_decision",
      "subject": "Optional staff/branch/module tag (e.g. Old Airport, Laden, Offers)",
      "content": "Concise durable fact worth retaining across future calls (max 300 chars; NEVER casual chatter, questions, daily numbers, or salary/PIN info)",
      "expires_in_days": 14
    }
  ]
}
STRICT ACTION ITEM RULES:
- Capture EVERY concrete verbal operational, HR, or recruitment commitment agreed upon during the call (for example: tasking Laden to post a job opening, filter CVs, and set up stylist trial runs when a branch stylist resigns; tasking Ahana/Rhea on branch coverage or complaint follow-ups; tasking Ayan on ad scripts; tasking Minal on DM/inbound follow-ups) with exact assignee, branch/department (`scope`), realistic future deadline (`deadline`), and priority.
- Every action item MUST have an imperative action verb, a specific named owner from the roster, AND a realistic future deadline (never in the past; if the caller agreed to an urgent operational/hiring action without naming an exact hour, assign the next realistic salon-hours deadline per the Doha Time Rule, e.g., 'Tomorrow, 10:00 AM AST').
- NEVER extract questions, interrogative sentences, casual brainstorming, or conversational prompts (e.g., "So, what would you send him...", "Should we...", "Can you check...").
- NEVER use generic placeholder owners like "Ops Team", "Team", or "Staff".
- If no concrete commitments with an owner were agreed on the call, return "action_items": [].
- Keep every action item `title` crisp and complete (under 180 characters). If referencing an EA Inbox thread ID (e.g., `(Thread 30)`), always write the full closing parenthesis cleanly—never truncate mid-parenthesis.
- Keep action_items thorough and focused (0 to 10 items). Never fabricate numbers or mention salaries/PINs.
STRICT EXECUTIVE MEMORY RULES:
- Extract 0 to 2 HIGH-SIGNAL durable executive context facts ONLY (e.g., onboarding exceptions, standing chain-of-command directives, temporary overrides, or concrete strategic decisions). Return "executive_memories": [] when nothing durable was decided.
SYS;

        $responseSchema = [
            'type' => 'OBJECT',
            'properties' => [
                'summary' => ['type' => 'STRING'],
                'decisions' => [
                    'type' => 'ARRAY',
                    'items' => ['type' => 'STRING'],
                ],
                'action_items' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'title' => ['type' => 'STRING'],
                            'owner' => ['type' => 'STRING'],
                            'deadline' => ['type' => 'STRING'],
                            'scope' => [
                                'type' => 'STRING',
                                'enum' => ['Old Airport', 'Al Wakrah', 'Marketing & Ads', 'Laleen Rituals', 'CRM & General'],
                            ],
                            'priority' => [
                                'type' => 'STRING',
                                'enum' => ['normal', 'urgent'],
                            ],
                        ],
                        'required' => ['title', 'owner', 'deadline', 'scope', 'priority'],
                    ],
                ],
                'executive_memories' => [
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
            'required' => ['summary', 'decisions', 'action_items'],
        ];

        $userPrompt = strtoupper($kind) . " TITLE: {$title}\n\nTRANSCRIPT:\n{$joinedTranscript}";

        $res = $this->generate(
            tier: self::TIER_EXECUTIVE,
            systemPrompt: $system,
            userPrompt: $userPrompt,
            channel: $channel,
            promptSummary: ucfirst($kind) . ' summary: ' . Str::limit($title, 120),
            expectJson: true,
            maxOutputTokens: 3072,
            responseSchema: $responseSchema
        );

        if ($res['ok']) {
            $decoded = json_decode($res['text'], true);
            if (is_array($decoded) && ! empty($decoded['summary'])) {
                $cleanActions = self::sanitizeExtractedActionItems((array) ($decoded['action_items'] ?? []));
                $cleanMemories = EaExecutiveMemoryService::sanitizeExtractedMemories(
                    (array) ($decoded['executive_memories'] ?? []),
                    EaExecutiveMemoryService::MAX_EXTRACTED_PER_SESSION
                );

                $decisions = array_values(array_filter(array_map(
                    static fn ($d) => trim((string) $d),
                    (array) ($decoded['decisions'] ?? [])
                )));

                return [
                    'ok' => true,
                    'summary' => trim((string) $decoded['summary']),
                    'decisions' => $decisions,
                    'action_items' => $cleanActions,
                    'executive_memories' => $cleanMemories,
                    'model_used' => $res['model_used'],
                    'tokens_in' => $res['tokens_in'],
                    'tokens_out' => $res['tokens_out'],
                ];
            }
        }

        // Deterministic fallback summary when Gemini API is unreachable or unconfigured.
        // STRICT RULE: NEVER scrape raw transcript turns or user questions into action_items.
        $turnCount = count($lines);
        $excerpt = implode(' | ', array_slice($lines, 0, 3));

        return [
            'ok' => true,
            'summary' => ucfirst($kind) . " \"{$title}\" captured {$turnCount} transcript turns. Highlights: " . Str::limit($excerpt, 360),
            'decisions' => [],
            'action_items' => [],
            'executive_memories' => [],
            'model_used' => $res['model_used'] ?: 'fallback:deterministic',
            'tokens_in' => $res['tokens_in'],
            'tokens_out' => $res['tokens_out'],
        ];
    }

    /**
     * Strictly validate and sanitize extracted post-call/post-meeting action items.
     *
     * Rejects:
     *  - Questions / interrogatives (anything containing `?` or opening with question words even after fillers like "So, what would you...").
     *  - Non-actionable remarks lacking a concrete operational verb.
     *  - Missing or generic placeholder owners ("Ops Team", "Team", "Staff", "Unassigned", "TBD").
     *  - Empty or vague placeholder deadlines ("TBD", "none", "later") whenever a `deadline` key is supplied or `$requireDeadline` is true.
     *
     * @param  array<int, mixed>  $rawItems
     * @return list<array<string, string>>
     */
    public static function sanitizeExtractedActionItems(array $rawItems, bool $requireDeadline = false): array
    {
        $genericOwners = [
            '',
            'ops team',
            'ops',
            'team',
            'staff',
            'all staff',
            'someone',
            'anyone',
            'everyone',
            'unassigned',
            'unknown',
            'tbd',
            'n/a',
            'na',
            'none',
            'null',
            'general',
            'all',
            'owner',
            'manager',
        ];

        $vagueDeadlines = [
            '',
            'tbd',
            'n/a',
            'na',
            'none',
            'null',
            'unknown',
            'unassigned',
            'later',
            'soon',
            'whenever',
            'asap',
            'no deadline',
        ];

        $interrogativePrefixPattern = '/^(?:(?:so|well|wait|hey|ok|okay|um|uh|now|actually|right|btw|by\s+the\s+way|and|but)[,\s]+)*(?:what|why|how|when|where|who|which|whose|should|would|could|can|do|does|did|is|are|was|were|have|has|will\s+you|won\'t\s+you|tell\s+me|let\s+me\s+know\s+(?:what|how|if|when)|i\s+was\s+wondering|wondering\s+if|maybe\s+we)\b/i';

        $actionVerbPattern = '/\b(?:send|follow[\s-]?up|call|contact|message|email|schedule|assign|clear|close|log|update|audit|review|resolve|fix|complete|submit|upload|publish|create|open|draft|prepare|verify|confirm|escalate|rebook|refund|collect|set|add|remove|clean|train|coach|deliver|check|reconcile|renew|file|finalize|approve|launch|pause|stop|notify|remind|share|compile|track|issue|request|respond|reply|chase|recover|redistribute|coordinate|prioritize|enforce|book|post|finish|edit|film|shoot|ping|hold|pull|build|run|hire|recruit|shortlist|interview|trial|replace|onboard|arrange|source|advertise|filter)\b/i';

        $allowedScopes = ['Old Airport', 'Al Wakrah', 'Marketing & Ads', 'Laleen Rituals', 'CRM & General'];

        $clean = [];
        $seenTitles = [];

        foreach ($rawItems as $item) {
            if (! is_array($item)) {
                continue;
            }

            $title = trim((string) preg_replace('/\s+/', ' ', (string) ($item['title'] ?? '')));
            if ($title === '' || mb_strlen($title) < 8) {
                continue;
            }

            // 1. Reject any question or interrogative phrasing
            if (str_contains($title, '?') || preg_match($interrogativePrefixPattern, $title) === 1) {
                continue;
            }

            // 2. Require a concrete operational action verb
            if (preg_match($actionVerbPattern, $title) !== 1) {
                continue;
            }

            // 3. Require a specific named owner (never generic "Ops Team" / empty)
            $owner = trim((string) preg_replace('/\s+/', ' ', (string) ($item['owner'] ?? '')));
            if (in_array(strtolower($owner), $genericOwners, true)) {
                continue;
            }

            // 4. Validate deadline when explicitly provided (strict schema responses) or required
            $hasDeadlineKey = array_key_exists('deadline', $item);
            $deadline = $hasDeadlineKey ? trim((string) preg_replace('/\s+/', ' ', (string) ($item['deadline'] ?? ''))) : '';
            if (($hasDeadlineKey || $requireDeadline) && in_array(strtolower($deadline), $vagueDeadlines, true)) {
                // Allow if a concrete time/date deadline is already embedded inside the title itself
                $titleHasDeadline = preg_match('/\b(?:today|tomorrow|tonight|eod|end\s+of\s+day|before\s+\w+|by\s+\w+|within\s+\d+\s*(?:h|hr|hrs|hour|hours|d|day|days)|\d{1,2}(?::\d{2})?\s*(?:am|pm)|ast|monday|tuesday|wednesday|thursday|friday|saturday|sunday|mon|tue|wed|thu|fri|sat|sun)\b/i', $title) === 1;
                if (! $titleHasDeadline) {
                    continue;
                }
                $deadline = '';
            }

            $dedupeKey = strtolower($title);
            if (isset($seenTitles[$dedupeKey])) {
                continue;
            }
            $seenTitles[$dedupeKey] = true;

            $rawScope = trim((string) ($item['scope'] ?? 'CRM & General'));
            $scope = in_array($rawScope, $allowedScopes, true) ? $rawScope : 'CRM & General';
            $priority = strtolower(trim((string) ($item['priority'] ?? 'normal'))) === 'urgent' ? 'urgent' : 'normal';

            $itemThreadId = ! empty($item['ea_thread_id'])
                ? (int) $item['ea_thread_id']
                : (! empty($item['thread_id']) ? (int) $item['thread_id'] : (! empty($item['ops_task_id']) ? (int) $item['ops_task_id'] : null));

            $cleanTitle = self::cleanActionItemTitle($title, $itemThreadId, 280);

            $entry = [
                'title' => $cleanTitle,
                'owner' => Str::limit($owner, 80, ''),
                'scope' => $scope,
                'priority' => $priority,
            ];

            if ($deadline !== '') {
                $entry['deadline'] = Str::limit($deadline, 80, '');
            }
            if ($itemThreadId !== null && $itemThreadId > 0) {
                $entry['ea_thread_id'] = $itemThreadId;
            }

            $clean[] = $entry;

            if (count($clean) >= 10) {
                break;
            }
        }

        return $clean;
    }

    /**
     * Clean and safely bound an action-item title so trailing parenthetical thread references
     * like `(Thread 30)` or `(EA #30)` are NEVER sliced mid-token into `(Thread`.
     * Also repairs already-truncated trailing open parentheses cleanly.
     */
    public static function cleanActionItemTitle(string $rawTitle, ?int $knownThreadId = null, int $maxLength = 280): string
    {
        $title = trim((string) preg_replace('/\s+/', ' ', $rawTitle));
        if ($title === '') {
            return '';
        }

        // 1. Repair dangling/unclosed trailing parenthetical thread references (e.g. "... (Thread" or "... (EA #")
        if (preg_match('/\s*\((?:EA\s+(?:Inbox\s+)?)?(?:Thread|Inbox|EA)\s*#?$/i', $title) === 1) {
            $base = rtrim((string) preg_replace('/\s*\((?:EA\s+(?:Inbox\s+)?)?(?:Thread|Inbox|EA)\s*#?$/i', '', $title));
            $title = ($knownThreadId !== null && $knownThreadId > 0)
                ? "{$base} (Thread {$knownThreadId})"
                : $base;
        } elseif (substr_count($title, '(') > substr_count($title, ')')) {
            // Strip any other broken unclosed trailing "(..." fragment
            $lastOpen = strrpos($title, '(');
            if ($lastOpen !== false && strrpos($title, ')') < $lastOpen) {
                $tail = substr($title, $lastOpen);
                if (preg_match('/^\((?:EA\s+)?(?:Thread|Inbox)\b/i', $tail) === 1 && $knownThreadId !== null && $knownThreadId > 0) {
                    $title = rtrim(substr($title, 0, $lastOpen)) . " (Thread {$knownThreadId})";
                } else {
                    $title = rtrim(substr($title, 0, $lastOpen));
                }
            }
        }

        if (mb_strlen($title) <= $maxLength) {
            return $title;
        }

        // 2. Preserve any complete trailing parenthetical thread tag intact when truncating long titles
        $trailingTag = '';
        $body = $title;
        if (preg_match('/(\s*\((?:EA\s+(?:Inbox\s+)?)?(?:Thread|Inbox|EA)\s*#?\d+\))\s*$/i', $title, $m) === 1) {
            $trailingTag = ' ' . trim($m[1]);
            $body = rtrim(substr($title, 0, -strlen($m[0])));
        }

        $budget = max(24, $maxLength - mb_strlen($trailingTag));
        if (mb_strlen($body) > $budget) {
            $sliced = mb_substr($body, 0, $budget);
            // Cut cleanly at last word boundary if reasonable so we never split words or open parentheses
            $lastSpace = mb_strrpos($sliced, ' ');
            if ($lastSpace !== false && $lastSpace >= (int) floor($budget * 0.65)) {
                $sliced = mb_substr($sliced, 0, $lastSpace);
            }
            $body = rtrim($sliced, " \t\n\r\0\x0B,;:(-–—");
            // Ensure no unclosed parenthesis remains in truncated body
            if (substr_count($body, '(') > substr_count($body, ')')) {
                $openPos = mb_strrpos($body, '(');
                if ($openPos !== false) {
                    $body = rtrim(mb_substr($body, 0, $openPos), " \t\n\r\0\x0B,;:-–—");
                }
            }
        }

        return trim($body . $trailingTag);
    }

    /**
     * Detect an explicit mid-call Co-Owner mic handoff in the transcript
     * (e.g. Afnan saying "Sundus will talk to you" or Sundus introducing herself).
     *
     * @param  list<string>  $lines
     * @return array{handoff_to: string, line_number: int, excerpt: string}|null
     */
    public static function detectCoOwnerHandoffInTranscript(array $lines, string $initialCallerName = ''): ?array
    {
        $initialLower = strtolower(trim($initialCallerName));
        $otherCoOwner = str_contains($initialLower, 'sundus') ? 'Afnan' : 'Sundus';
        $pattern = $otherCoOwner === 'Sundus'
            ? '/\b(sundus\s+(?:will|is\s+going\s+to|wants\s+to|is\s+here|speaking|talking)|(?:hand(?:ing)?|pass(?:ing)?|give|giving)\b[^.\n]{0,25}\bsundus|(?:here\'?s|this\s+is|i\'?m|it\'?s)\s+sundus|talk\s+to\s+sundus)\b/i'
            : '/\b(afnan\s+(?:will|is\s+going\s+to|wants\s+to|is\s+here|speaking|talking)|(?:hand(?:ing)?|pass(?:ing)?|give|giving)\b[^.\n]{0,25}\bafnan|(?:here\'?s|this\s+is|i\'?m|it\'?s)\s+afnan|talk\s+to\s+afnan)\b/i';

        foreach ($lines as $idx => $line) {
            if (preg_match($pattern, $line) === 1) {
                return [
                    'handoff_to' => $otherCoOwner,
                    'line_number' => $idx + 1,
                    'excerpt' => Str::limit(trim($line), 140),
                ];
            }
        }

        return null;
    }

    /**
     * Format a Voice Call or Google Meet summary, action items, and full clean transcript
     * into Telegram HTML (auto-chunked cleanly under Telegram's 4096-char limit by TelegramBotService).
     *
     * @param  list<array<string, mixed>>  $actionItems
     * @param  list<array<string, mixed>>  $transcript
     */
    public function formatSummaryForTelegramHtml(
        string $kind,
        string $title,
        string $summary,
        array $actionItems = [],
        ?string $metaLine = null,
        array $transcript = []
    ): string {
        $icon = $kind === 'meeting' ? '🎥' : '🎙️';
        $label = $kind === 'meeting' ? 'Google Meet Brief' : 'Live Voice Call Brief';

        $lines = [
            "{$icon} <b>{$label}: " . e($title) . '</b>',
        ];
        if ($metaLine) {
            $lines[] = '<i>' . e($metaLine) . '</i>';
        }
        $lines[] = '';
        $lines[] = '<b>Executive Summary</b>';
        $lines[] = e($summary);

        if (! empty($actionItems)) {
            $lines[] = '';
            $lines[] = '<b>Action Items (' . count($actionItems) . ')</b>';
            foreach (array_slice($actionItems, 0, 10) as $item) {
                $itemTid = ! empty($item['ea_thread_id'])
                    ? (int) $item['ea_thread_id']
                    : (! empty($item['thread_id']) ? (int) $item['thread_id'] : (! empty($item['ops_task_id']) ? (int) $item['ops_task_id'] : null));
                $rawTitle = self::cleanActionItemTitle((string) ($item['title'] ?? 'Task'), $itemTid, 280);
                $t = e($rawTitle);
                $owner = e((string) ($item['owner'] ?? 'Assigned Owner'));
                $scope = e((string) ($item['scope'] ?? 'CRM & General'));
                $rawDeadline = trim((string) ($item['deadline'] ?? ''));
                $deadlinePart = ($rawDeadline !== '' && ! str_contains(strtolower($rawTitle), strtolower($rawDeadline)))
                    ? ' · Due ' . e($rawDeadline)
                    : '';
                $urgentTag = (($item['priority'] ?? 'normal') === 'urgent') ? ' 🔥' : '';
                $opsRef = $itemTid !== null && $itemTid > 0 && ! str_contains(strtolower($rawTitle), "thread {$itemTid}") && ! str_contains(strtolower($rawTitle), "thread #{$itemTid}")
                    ? ' <code>[EA #' . $itemTid . ']</code>'
                    : '';
                $lines[] = "• {$t}{$deadlinePart}{$urgentTag} — <b>{$owner}</b> ({$scope}){$opsRef}";
            }
        }

        // Collapse consecutive micro-turns by the same speaker into clean, readable transcript paragraphs
        $cleanTurns = [];
        foreach ($transcript as $turn) {
            if (! is_array($turn)) {
                continue;
            }
            $rawSpeaker = $turn['speaker'] ?? $turn['source'] ?? 'Participant';
            $speaker = is_scalar($rawSpeaker) ? trim((string) $rawSpeaker) : 'Participant';
            if ($speaker === 'model') {
                $speaker = 'Laleen EA';
            } elseif ($speaker === 'user') {
                $speaker = 'Owner';
            } elseif ($speaker === '') {
                $speaker = 'Participant';
            }

            $rawText = $turn['text'] ?? $turn['transcript'] ?? '';
            $text = is_scalar($rawText)
                ? trim(preg_replace('/\s+/', ' ', (string) $rawText) ?? '')
                : '';
            if ($text === '') {
                continue;
            }

            $lastIdx = count($cleanTurns) - 1;
            if ($lastIdx >= 0 && strcasecmp($cleanTurns[$lastIdx]['speaker'], $speaker) === 0) {
                $cleanTurns[$lastIdx]['text'] .= ' ' . $text;
            } else {
                $cleanTurns[] = [
                    'speaker' => $speaker,
                    'text' => $text,
                ];
            }
        }

        if (! empty($cleanTurns)) {
            $lines[] = '';
            $lines[] = '<b>Full Transcript (' . count($cleanTurns) . ' ' . (count($cleanTurns) === 1 ? 'turn' : 'turns') . ')</b>';
            foreach ($cleanTurns as $ct) {
                $lines[] = '<b>' . e($ct['speaker']) . ':</b> ' . e($ct['text']);
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Build a deterministic HTML executive brief when Gemini is offline or unconfigured.
     *
     * @param  array<string, mixed>  $audit
     */
    public function buildDeterministicBriefHtml(string $briefType, array $audit): string
    {
        $isEvening = strtolower($briefType) === 'evening';
        $header = $isEvening
            ? "🌙 <b>Evening Executive Wrap-Up — {$audit['meta']['date_label']}</b>"
            : "☀️ <b>Morning Executive Brief — {$audit['meta']['date_label']}</b>";

        $ops = $audit['ops_tracker'] ?? [];
        $leads = $audit['chat_leads'] ?? [];
        $content = $audit['content_and_offers'] ?? [];
        $pipe = $audit['branch_and_kpi_pipeline'] ?? [];

        $oaBook = $pipe['today_bookings']['old_airport'] ?? [];
        $wkBook = $pipe['today_bookings']['wakrah'] ?? [];
        $ads14 = $pipe['ad_attribution_14d'] ?? [];

        $salonStories = $content['today_stories']['laleen_beauty_salon'] ?? [];
        $ritualsStories = $content['today_stories']['laleen_rituals'] ?? [];
        $salonReels = $content['today_reels']['laleen_beauty_salon'] ?? [];
        $salonExec = $content['content_execution']['laleen_beauty_salon'] ?? [];
        $ritualsExec = $content['content_execution']['laleen_rituals'] ?? [];

        $formatExec = static function (array $ex): string {
            if (($ex['due_total'] ?? 0) === 0) {
                return 'Scheduled (0 due yet)';
            }
            $pct = number_format((float) ($ex['execution_pct'] ?? 0), 1) . '%';
            $overdue = (int) ($ex['overdue_total'] ?? 0);
            $overdueSuffix = $overdue > 0 ? " · {$overdue} Overdue" : '';

            return "{$pct} " . ($ex['status_label'] ?? '') . " (Reels " . (int) ($ex['published_due_reels'] ?? 0) . '/' . (int) ($ex['due_reels'] ?? 0)
                . ' · Stories ' . (int) ($ex['published_due_stories'] ?? 0) . '/' . (int) ($ex['due_stories'] ?? 0) . ')' . $overdueSuffix;
        };

        $oaPaidPart = CrmOperationalBible::isSalonFloorPosCheckoutsEnabled()
            ? ' · Paid: <b>' . (int) ($oaBook['paid_count'] ?? 0) . '</b>'
            : '';
        $wkPaidPart = CrmOperationalBible::isSalonFloorPosCheckoutsEnabled()
            ? ' · Paid: <b>' . (int) ($wkBook['paid_count'] ?? 0) . '</b>'
            : '';

        $lines = [
            $header,
            '',
            '<b>1. Ops Tracker &amp; Action Items</b>',
            '• Open: <b>' . (int) ($ops['open_count'] ?? 0) . '</b> · Overdue: <b>' . (int) ($ops['overdue_count'] ?? 0) . '</b> · Stalled &gt;24h: <b>' . (int) ($ops['stalled_24h_count'] ?? 0) . '</b>',
            '• Completed missing review remarks: <b>' . (int) ($ops['missing_remarks_count'] ?? 0) . '</b> · Closed today: <b>' . (int) ($ops['completed_today_count'] ?? 0) . '</b>',
            '',
            '<b>2. Chat Support &amp; Lead Follow-Ups</b>',
            '• Due today: <b>' . (int) ($leads['due_today_count'] ?? 0) . '</b> · Overdue: <b>' . (int) ($leads['overdue_count'] ?? 0) . '</b> · Stalled &gt;24h: <b>' . (int) ($leads['stalled_24h_count'] ?? 0) . '</b> · Unassigned: <b>' . (int) ($leads['unassigned_open_leads_count'] ?? 0) . '</b>',
            '• Booked today: <b>' . (int) ($leads['booked_today_count'] ?? 0) . '</b> · Unscheduled queue: <b>' . (int) ($leads['unscheduled_bookings_count'] ?? 0) . '</b>',
            '',
            '<b>3. Content Delivery &amp; Offers</b>',
            '• Salon Execution to Date: <b>' . e($formatExec($salonExec)) . '</b>',
            '• Rituals Execution to Date: <b>' . e($formatExec($ritualsExec)) . '</b>',
            '• Today — Salon Stories: <b>' . (int) ($salonStories['published_count'] ?? 0) . '/' . (int) ($salonStories['scheduled_count'] ?? 0) . '</b> · Salon Reels: <b>' . (int) ($salonReels['published_count'] ?? 0) . '/' . (int) ($salonReels['scheduled_count'] ?? 0) . '</b> · Rituals Stories: <b>' . (int) ($ritualsStories['published_count'] ?? 0) . '/' . (int) ($ritualsStories['scheduled_count'] ?? 0) . '</b>',
            '• Red Offers: <b>' . count($content['red_offers'] ?? []) . '</b> · Yellow Offers: <b>' . count($content['amber_offers'] ?? []) . '</b> · Paid-Ad Alignment Flags: <b>' . count($content['paid_ads_alignment_flags'] ?? []) . '</b>',
            '',
            '<b>4. Branch &amp; 14-Day Paid Ads Pipeline</b>',
            '• Old Airport: <b>' . (int) ($oaBook['total_bookings'] ?? 0) . '</b> bookings (<b>' . number_format((float) ($oaBook['booked_revenue_qar'] ?? 0), 0) . ' QAR</b>' . $oaPaidPart . ')',
            '• Al Wakrah: <b>' . (int) ($wkBook['total_bookings'] ?? 0) . '</b> bookings (<b>' . number_format((float) ($wkBook['booked_revenue_qar'] ?? 0), 0) . ' QAR</b>' . $wkPaidPart . ')',
            '• 14d Ad Leads: <b>' . (int) ($ads14['booked_ad_leads'] ?? 0) . '/' . (int) ($ads14['total_ad_leads'] ?? 0) . '</b> booked (<b>' . number_format((float) ($ads14['conversion_rate_pct'] ?? 0), 1) . '%</b>) · Attributed Revenue: <b>' . number_format((float) ($ads14['total_attributed_revenue_qar'] ?? 0), 0) . ' QAR</b>',
        ];

        $redOffers = $content['red_offers'] ?? [];
        if (! empty($redOffers)) {
            $lines[] = '';
            $lines[] = '<b>⚠️ Red Offers Needing Attention</b>';
            foreach (array_slice($redOffers, 0, 4) as $ro) {
                $lines[] = '• ' . e((string) $ro['title']) . ' — missing: ' . e(implode(', ', $ro['missing_items'] ?? []));
            }
        }

        $overdueOps = $ops['overdue_items'] ?? [];
        if (! empty($overdueOps)) {
            $lines[] = '';
            $lines[] = '<b>🚨 Top Overdue Ops Items</b>';
            foreach (array_slice($overdueOps, 0, 4) as $oi) {
                $assignees = ! empty($oi['assigned_names']) ? implode(', ', $oi['assigned_names']) : 'Unassigned';
                $lines[] = '• #' . (int) $oi['id'] . ' ' . e((string) $oi['title']) . ' (' . e($assignees) . ')';
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Record any inbound or outbound AI EA log entry safely.
     */
    public function recordLog(
        string $direction,
        string $channel,
        ?string $modelUsed,
        ?string $promptSummary,
        ?string $responseSummary,
        int $tokensIn = 0,
        int $tokensOut = 0
    ): void {
        if (! Schema::hasTable('ai_ea_logs')) {
            return;
        }

        try {
            AiEaLog::create([
                'direction' => in_array($direction, [AiEaLog::DIRECTION_IN, AiEaLog::DIRECTION_OUT], true)
                    ? $direction
                    : AiEaLog::DIRECTION_OUT,
                'channel' => in_array($channel, [AiEaLog::CHANNEL_DM, AiEaLog::CHANNEL_TOPIC, AiEaLog::CHANNEL_CRON], true)
                    ? $channel
                    : AiEaLog::CHANNEL_DM,
                'model_used' => $modelUsed ? Str::limit($modelUsed, 80, '') : null,
                'prompt_summary' => $promptSummary ? Str::limit($promptSummary, 1000) : null,
                'response_summary' => $responseSummary ? Str::limit($responseSummary, 1000) : null,
                'tokens_in' => max(0, $tokensIn),
                'tokens_out' => max(0, $tokensOut),
            ]);
        } catch (Throwable $e) {
            Log::warning('Failed to persist ai_ea_logs row', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Extract clean non-thought text fragments from a Gemini REST response.
     *
     * @param  mixed  $json
     */
    protected function extractTextFromResponse(mixed $json): string
    {
        $parts = data_get($json, 'candidates.0.content.parts', []);
        if (! is_array($parts)) {
            return '';
        }

        $chunks = [];
        foreach ($parts as $part) {
            if (! is_array($part) || ! empty($part['thought'])) {
                continue;
            }
            $t = trim((string) ($part['text'] ?? ''));
            if ($t !== '') {
                $chunks[] = $t;
            }
        }

        return trim(implode("\n\n", $chunks));
    }
}
