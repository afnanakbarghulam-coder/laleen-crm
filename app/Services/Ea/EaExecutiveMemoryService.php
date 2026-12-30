<?php

namespace App\Services\Ea;

use App\Models\AiEaLog;
use App\Models\EaExecutiveMemory;
use App\Services\GeminiEaService;
use App\Services\OpsAuditService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Curated Executive Memory Engine (`ea_executive_memories`).
 *
 * - Extracts up to 2 high-signal durable operational facts (owner directives, team context,
 *   temporary exceptions, strategic decisions) via strict JSON schema — rejecting chatter,
 *   questions, payroll/PIN data, and duplicates.
 * - Serves up to the 20 most recent active, non-expired memories across Live Voice,
 *   Owner Command Center Chat, and MeetStream Google Meet pre-call briefs.
 */
class EaExecutiveMemoryService
{
    public const DEFAULT_INJECTION_LIMIT = 20;

    public const MAX_EXTRACTED_PER_SESSION = 2;

    public const MAX_CONTENT_LENGTH = 300;

    private const SENSITIVE_PATTERN = '/\b(base_salary|hourly_wage|contract_pin|pin\s*code|pin\s*number|salary|salaries|wages?|payroll\s+rate|compensation\s+amount)\b/i';

    private const INTERROGATIVE_PREFIX_PATTERN = '/^(?:(?:so|well|wait|hey|ok|okay|um|uh|now|actually|right|and|but)[,\s]+)*(?:what|why|how|when|where|who|which|whose|should|would|could|can|do|does|did|is|are|was|were|have|has|will\s+you)\b/i';

    /**
     * Ensure permanent standing Owner Directives (such as the strict rule against asking staff
     * to self-report CRM KPIs) exist in `ea_executive_memories` idempotently.
     */
    public function ensureStandingOwnerDirectives(): ?EaExecutiveMemory
    {
        if (! Schema::hasTable('ea_executive_memories')) {
            return null;
        }

        $subject = CrmOperationalBible::STANDING_NO_SELF_REPORTING_SUBJECT;
        $content = Str::limit(CrmOperationalBible::STANDING_NO_SELF_REPORTING_DIRECTIVE, self::MAX_CONTENT_LENGTH, '');
        $targetFp = self::normalizeFingerprint($content);

        $existing = EaExecutiveMemory::query()
            ->where('category', EaExecutiveMemory::CATEGORY_OWNER_DIRECTIVE)
            ->where('is_active', true)
            ->get()
            ->first(static function (EaExecutiveMemory $m) use ($subject, $targetFp): bool {
                if (strcasecmp(trim((string) $m->subject), $subject) === 0) {
                    return true;
                }

                return self::normalizeFingerprint((string) $m->content) === $targetFp;
            });

        if ($existing) {
            return $existing;
        }

        return EaExecutiveMemory::create([
            'category' => EaExecutiveMemory::CATEGORY_OWNER_DIRECTIVE,
            'subject' => $subject,
            'content' => $content,
            'source' => EaExecutiveMemory::SOURCE_MANUAL,
            'expires_at' => null,
            'is_active' => true,
        ]);
    }

    /**
     * Fetch the most recent active, non-expired memories.
     *
     * @return Collection<int, EaExecutiveMemory>
     */
    public function activeMemories(int $limit = self::DEFAULT_INJECTION_LIMIT, ?Carbon $asOf = null): Collection
    {
        if (! Schema::hasTable('ea_executive_memories')) {
            return collect();
        }

        return EaExecutiveMemory::query()
            ->recentActive($limit, $asOf)
            ->get();
    }

    /**
     * Compact array payload suitable for JSON snapshots (`GeminiLiveVoiceService::buildConciseVoiceSnapshot`).
     *
     * @return list<array{id: int, category: string, subject: string|null, content: string, expires_at: string|null}>
     */
    public function compactSnapshotList(int $limit = self::DEFAULT_INJECTION_LIMIT, ?Carbon $asOf = null): array
    {
        return $this->activeMemories($limit, $asOf)
            ->map(static fn (EaExecutiveMemory $m): array => [
                'id' => (int) $m->id,
                'category' => (string) $m->category,
                'subject' => $m->subject ? (string) $m->subject : null,
                'content' => (string) $m->content,
                'expires_at' => $m->expires_at
                    ? $m->expires_at->copy()->timezone(OpsAuditService::TIMEZONE)->toDateString()
                    : null,
            ])
            ->values()
            ->all();
    }

    /**
     * Compact, token-efficient prompt section for `LaleenCommandCenterService` and `EaPreCallBriefBuilder`.
     * Returns an empty string if no active memories exist.
     */
    public function formatForPrompt(int $limit = self::DEFAULT_INJECTION_LIMIT, ?Carbon $asOf = null): string
    {
        $memories = $this->activeMemories($limit, $asOf);
        if ($memories->isEmpty()) {
            return '';
        }

        $lines = ['ACTIVE EXECUTIVE MEMORIES (apply naturally as standing context & Owner directives):'];

        foreach ($memories as $m) {
            $tag = $m->categoryLabel();
            $subjectPart = $m->subject ? " [{$m->subject}]" : '';
            $expPart = $m->expires_at
                ? ' (until ' . $m->expires_at->copy()->timezone(OpsAuditService::TIMEZONE)->format('j M Y') . ')'
                : '';
            $lines[] = "- {$tag}{$subjectPart}: {$m->content}{$expPart}";
        }

        return implode("\n", $lines);
    }

    /**
     * Strictly validate and sanitize candidate memories returned by LLM extraction.
     *
     * @param  array<int, mixed>  $rawItems
     * @return list<array{category: string, subject: string|null, content: string, expires_in_days: int|null}>
     */
    public static function sanitizeExtractedMemories(array $rawItems, int $maxItems = self::MAX_EXTRACTED_PER_SESSION): array
    {
        $clean = [];
        $seen = [];

        foreach ($rawItems as $item) {
            if (! is_array($item)) {
                continue;
            }

            $category = strtolower(trim((string) ($item['category'] ?? '')));
            if (! array_key_exists($category, EaExecutiveMemory::CATEGORIES)) {
                continue;
            }

            $content = trim((string) preg_replace('/\s+/', ' ', (string) ($item['content'] ?? '')));
            if ($content === '' || mb_strlen($content) < 12) {
                continue;
            }

            // Never store questions, conversational chatter, or confidential payroll/PIN data
            if (str_contains($content, '?') || preg_match(self::INTERROGATIVE_PREFIX_PATTERN, $content) === 1) {
                continue;
            }
            if (preg_match(self::SENSITIVE_PATTERN, $content) === 1) {
                continue;
            }

            $content = Str::limit($content, self::MAX_CONTENT_LENGTH, '');
            $dedupeKey = self::normalizeFingerprint($content);
            if ($dedupeKey === '' || isset($seen[$dedupeKey])) {
                continue;
            }
            $seen[$dedupeKey] = true;

            $rawSubject = trim((string) preg_replace('/\s+/', ' ', (string) ($item['subject'] ?? '')));
            $subject = $rawSubject !== '' ? Str::limit($rawSubject, 120, '') : null;

            $expiresInDays = null;
            if (isset($item['expires_in_days']) && is_numeric($item['expires_in_days'])) {
                $days = (int) $item['expires_in_days'];
                if ($days >= 1 && $days <= 365) {
                    $expiresInDays = $days;
                }
            }

            $clean[] = [
                'category' => $category,
                'subject' => $subject,
                'content' => $content,
                'expires_in_days' => $expiresInDays,
            ];

            if (count($clean) >= max(1, $maxItems)) {
                break;
            }
        }

        return $clean;
    }

    /**
     * Persist sanitized candidate memories while strictly deduplicating against active existing rows.
     *
     * @param  array<int, mixed>  $rawItems
     * @return Collection<int, EaExecutiveMemory>
     */
    public function storeSanitizedMemories(
        array $rawItems,
        string $source = EaExecutiveMemory::SOURCE_LIVE_VOICE,
        int $maxItems = self::MAX_EXTRACTED_PER_SESSION,
        ?Carbon $now = null
    ): Collection {
        if (! Schema::hasTable('ea_executive_memories')) {
            return collect();
        }

        $safeSource = array_key_exists($source, EaExecutiveMemory::SOURCES)
            ? $source
            : EaExecutiveMemory::SOURCE_MANUAL;
        $referenceNow = $now ? $now->copy() : now();

        $sanitized = self::sanitizeExtractedMemories($rawItems, $maxItems);
        if (empty($sanitized)) {
            return collect();
        }

        $existingFingerprints = EaExecutiveMemory::query()
            ->active($referenceNow)
            ->pluck('content')
            ->map(static fn (string $c) => self::normalizeFingerprint($c))
            ->filter()
            ->flip()
            ->all();

        $created = collect();

        foreach ($sanitized as $item) {
            $fp = self::normalizeFingerprint($item['content']);
            if ($fp === '' || isset($existingFingerprints[$fp])) {
                continue;
            }

            $expiresAt = null;
            if ($item['expires_in_days'] !== null) {
                $expiresAt = $referenceNow->copy()->addDays($item['expires_in_days'])->endOfDay();
            }

            $memory = EaExecutiveMemory::create([
                'category' => $item['category'],
                'subject' => $item['subject'],
                'content' => $item['content'],
                'source' => $safeSource,
                'expires_at' => $expiresAt,
                'is_active' => true,
            ]);

            $existingFingerprints[$fp] = true;
            $created->push($memory);
        }

        return $created;
    }

    /**
     * Standalone strict JSON schema extractor for transcripts or Owner Chat wrap-ups.
     *
     * @param  list<array{source?: string, speaker?: string, role?: string, text?: string, content?: string}>  $turns
     * @return Collection<int, EaExecutiveMemory>
     */
    public function extractAndStoreFromConversation(
        array $turns,
        string $source = EaExecutiveMemory::SOURCE_OWNER_CHAT,
        ?string $contextTitle = null,
        ?Carbon $now = null
    ): Collection {
        if (! Schema::hasTable('ea_executive_memories') || empty($turns)) {
            return collect();
        }

        $lines = [];
        foreach ($turns as $turn) {
            if (! is_array($turn)) {
                continue;
            }
            $who = trim((string) ($turn['speaker'] ?? $turn['role'] ?? $turn['source'] ?? 'Speaker'));
            $text = trim((string) ($turn['text'] ?? $turn['content'] ?? ''));
            if ($text !== '') {
                $lines[] = "{$who}: {$text}";
            }
        }

        if (empty($lines)) {
            return collect();
        }

        $gemini = app(GeminiEaService::class);
        if (! $gemini->isConfigured()) {
            return collect();
        }

        $existingBlock = $this->formatForPrompt(20, $now);

        $systemPrompt = <<<SYS
You are the Executive Memory Curator for Laleen Beauty Salon & Laleen Rituals (Owner: Afnan).
Extract at most 2 HIGH-SIGNAL, DURABLE executive facts from this conversation as STRICT JSON matching the schema.

ALLOWED CATEGORIES:
- owner_directive: Standing operational rule, approval policy, or chain-of-command instruction set by Afnan.
- team_context: Durable staffing/onboarding/role fact (e.g., new hire ramping up, temporary duty handoff).
- temporary_exception: Time-bound override or approved exception (set expires_in_days when time-limited).
- strategic_decision: Concrete business/pricing/offer/marketing strategy choice to remember across future calls.

STRICT EXCLUSION RULES:
- Return [] (empty array) if there are NO genuinely durable executive facts.
- NEVER store casual chatter, greetings, status snapshots that change daily, questions, or salary/wage/PIN data.
- NEVER duplicate any memory already listed below.
- Keep each `content` concise, factual, and strictly under 300 characters.

{$existingBlock}
SYS;

        $responseSchema = [
            'type' => 'OBJECT',
            'properties' => [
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
            'required' => ['memories'],
        ];

        $userPrompt = ($contextTitle ? "CONTEXT: {$contextTitle}\n\n" : '')
            . "CONVERSATION:\n" . Str::limit(implode("\n", $lines), 16000);

        $res = $gemini->generate(
            tier: GeminiEaService::TIER_ROUTINE,
            systemPrompt: $systemPrompt,
            userPrompt: $userPrompt,
            channel: AiEaLog::CHANNEL_DM,
            promptSummary: 'Executive memory extraction (' . $source . ')',
            expectJson: true,
            maxOutputTokens: 512,
            responseSchema: $responseSchema
        );

        if (! ($res['ok'] ?? false)) {
            return collect();
        }

        $decoded = json_decode((string) ($res['text'] ?? ''), true);
        if (! is_array($decoded) || ! is_array($decoded['memories'] ?? null)) {
            return collect();
        }

        return $this->storeSanitizedMemories(
            rawItems: $decoded['memories'],
            source: $source,
            maxItems: self::MAX_EXTRACTED_PER_SESSION,
            now: $now
        );
    }

    protected static function normalizeFingerprint(string $content): string
    {
        $lower = strtolower(trim($content));
        $stripped = preg_replace('/[^a-z0-9]+/', ' ', $lower) ?? $lower;

        return trim((string) preg_replace('/\s+/', ' ', $stripped));
    }
}
