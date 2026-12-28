<?php

namespace App\Services;

use App\Models\AiEaLog;
use App\Services\Ea\CrmOperationalBible;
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
        int $maxOutputTokens = 1024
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

        foreach ($modelsToTry as $idx => $model) {
            $payload = [
                'system_instruction' => [
                    'parts' => [['text' => $systemPrompt]],
                ],
                'contents' => [
                    [
                        'role' => 'user',
                        'parts' => [['text' => $userPrompt]],
                    ],
                ],
                'generationConfig' => [
                    'temperature' => $expectJson ? 0.1 : 0.3,
                    'maxOutputTokens' => $maxOutputTokens,
                ],
            ];

            if ($expectJson) {
                $payload['generationConfig']['responseMimeType'] = 'application/json';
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
                $response = Http::connectTimeout(5)
                    ->timeout($tier === self::TIER_EXECUTIVE ? 35 : 15)
                    ->acceptJson()
                    ->when(! $verifySsl || app()->environment('local'), fn ($h) => $h->withoutVerifying())
                    ->post($endpoint, $payload);

                if (! $response->successful()) {
                    $lastError = "Gemini {$model} HTTP {$response->status()}: " . Str::limit($response->body(), 180);
                    Log::warning('GeminiEaService request failed, attempting fallback if available.', [
                        'model' => $model,
                        'status' => $response->status(),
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
                    'fallback_used' => $idx > 0,
                    'tokens_in' => $tokensIn,
                    'tokens_out' => $tokensOut,
                    'error' => null,
                ];
            } catch (Throwable $e) {
                $lastError = "Gemini {$model} exception: " . $e->getMessage();
                Log::warning('GeminiEaService exception, attempting fallback if available.', [
                    'model' => $model,
                    'exception' => $e::class,
                    'error' => $e->getMessage(),
                ]);
            }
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

        $focusInstructions = $isEvening
            ? "Cover: (1) What closed today with verified review remarks vs what slipped, (2) Chat lead follow-up rate, unassigned/stalled leads for Zoya, Areeba & Laden, (3) Content Calendar Execution to Date % & Overdue Reels/Stories for BOTH Laleen Beauty Salon & Laleen Rituals plus Red/Yellow offers, (4) Old Airport vs Al Wakrah bookings, unpaid checkout logging gaps & 14-day ad attribution revenue, (5) Top 3 concrete priorities for tomorrow morning."
            : "Cover: (1) Today's due, overdue, unassigned & stalled leads (Zoya, Areeba, Laden) + unscheduled bookings, (2) Open/overdue Ops Tracker items & missing review remarks, (3) Content Calendar Execution to Date %, Overdue Reels/Stories & missing covers across BOTH Laleen Beauty Salon & Laleen Rituals + Red/Yellow offers & paid-ad alignment flags, (4) Old Airport vs Al Wakrah bookings, unpaid payment logging gaps & 14-day ad revenue pulse, (5) Immediate Owner decisions or root-cause bottlenecks.";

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
        string $channel = AiEaLog::CHANNEL_DM
    ): array {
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
                $speaker = 'Owner (Afnan)';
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
                'model_used' => 'rule:empty-transcript',
                'tokens_in' => 0,
                'tokens_out' => 0,
            ];
        }

        $joinedTranscript = Str::limit(implode("\n", $lines), 24000);
        $bible = $this->operationalBible()->forExecutivePrompt();
        $timeRule = $this->operationalBible()->timeAndDeadlineRule();

        $system = <<<SYS
{$bible}

{$timeRule}

MEETING / CALL BRIEF EXTRACTION RULES:
Analyze the {$kind} transcript below under the Leila Hormozi COO Standard and return STRICT JSON:
{
  "summary": "Bottom line first in 2-4 short, crisp sentences: exact outcomes, numbers mentioned, and bottlenecks (plain text, zero corporate fluff, no markdown).",
  "decisions": ["Key decision 1", "Key decision 2"],
  "action_items": [
    {
      "title": "Concrete action task including exact metric & realistic future deadline",
      "owner": "Exact team member name from the official roster (Afnan, Ahana, Rhea, Laden, Zoya, Areeba, Sana, Ayan)",
      "scope": "Old Airport|Al Wakrah|Marketing & Ads|Laleen Rituals|CRM & General",
      "priority": "normal|urgent"
    }
  ]
}
Keep action_items focused and concrete (0 to 8 items). Every problem must end with who owns it, exact metric, and a realistic future deadline (never in the past). Never fabricate numbers or mention salaries/PINs.
SYS;

        $userPrompt = strtoupper($kind) . " TITLE: {$title}\n\nTRANSCRIPT:\n{$joinedTranscript}";

        $res = $this->generate(
            tier: self::TIER_EXECUTIVE,
            systemPrompt: $system,
            userPrompt: $userPrompt,
            channel: $channel,
            promptSummary: ucfirst($kind) . ' summary: ' . Str::limit($title, 120),
            expectJson: true,
            maxOutputTokens: 2048
        );

        if ($res['ok']) {
            $decoded = json_decode($res['text'], true);
            if (is_array($decoded) && ! empty($decoded['summary'])) {
                $cleanActions = [];
                foreach ((array) ($decoded['action_items'] ?? []) as $item) {
                    if (! is_array($item)) {
                        continue;
                    }
                    $t = trim((string) ($item['title'] ?? ''));
                    if ($t === '') {
                        continue;
                    }
                    $cleanActions[] = [
                        'title' => Str::limit($t, 200, ''),
                        'owner' => trim((string) ($item['owner'] ?? 'Ops Team')) ?: 'Ops Team',
                        'scope' => trim((string) ($item['scope'] ?? 'CRM & General')) ?: 'CRM & General',
                        'priority' => strtolower(trim((string) ($item['priority'] ?? 'normal'))) === 'urgent' ? 'urgent' : 'normal',
                    ];
                }

                $decisions = array_values(array_filter(array_map(
                    static fn ($d) => trim((string) $d),
                    (array) ($decoded['decisions'] ?? [])
                )));

                return [
                    'ok' => true,
                    'summary' => trim((string) $decoded['summary']),
                    'decisions' => $decisions,
                    'action_items' => $cleanActions,
                    'model_used' => $res['model_used'],
                    'tokens_in' => $res['tokens_in'],
                    'tokens_out' => $res['tokens_out'],
                ];
            }
        }

        // Deterministic fallback summary when Gemini API is unreachable or unconfigured
        $turnCount = count($lines);
        $excerpt = implode(' | ', array_slice($lines, 0, 3));
        $fallbackActions = [];
        foreach ($lines as $line) {
            if (preg_match('/\b(follow up|confirm|upload|publish|send|fix|check|assign|resolve|audit|update)\b/i', $line)) {
                $fallbackActions[] = [
                    'title' => Str::limit(preg_replace('/^[^:]{1,40}:\s*/', '', $line) ?? $line, 160, ''),
                    'owner' => 'Ops Team',
                    'scope' => 'CRM & General',
                    'priority' => 'normal',
                ];
                if (count($fallbackActions) >= 4) {
                    break;
                }
            }
        }

        return [
            'ok' => true,
            'summary' => ucfirst($kind) . " \"{$title}\" captured {$turnCount} transcript turns. Highlights: " . Str::limit($excerpt, 360),
            'decisions' => [],
            'action_items' => $fallbackActions,
            'model_used' => $res['model_used'] ?: 'fallback:deterministic',
            'tokens_in' => $res['tokens_in'],
            'tokens_out' => $res['tokens_out'],
        ];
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
            foreach (array_slice($actionItems, 0, 8) as $item) {
                $t = e((string) ($item['title'] ?? 'Task'));
                $owner = e((string) ($item['owner'] ?? 'Ops Team'));
                $scope = e((string) ($item['scope'] ?? 'CRM & General'));
                $urgentTag = (($item['priority'] ?? 'normal') === 'urgent') ? ' 🔥' : '';
                $opsRef = ! empty($item['ops_task_id']) ? ' <code>[Ops #' . (int) $item['ops_task_id'] . ']</code>' : '';
                $lines[] = "• {$t}{$urgentTag} — <b>{$owner}</b> ({$scope}){$opsRef}";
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
                $speaker = 'Afnan';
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
            '• Old Airport: <b>' . (int) ($oaBook['total_bookings'] ?? 0) . '</b> bookings (<b>' . number_format((float) ($oaBook['booked_revenue_qar'] ?? 0), 0) . ' QAR</b> · Paid: <b>' . (int) ($oaBook['paid_count'] ?? 0) . '</b>)',
            '• Al Wakrah: <b>' . (int) ($wkBook['total_bookings'] ?? 0) . '</b> bookings (<b>' . number_format((float) ($wkBook['booked_revenue_qar'] ?? 0), 0) . ' QAR</b> · Paid: <b>' . (int) ($wkBook['paid_count'] ?? 0) . '</b>)',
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
