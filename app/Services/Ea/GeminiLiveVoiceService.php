<?php

namespace App\Services\Ea;

use App\Models\AiEaLog;
use App\Models\AiEaVoiceSession;
use App\Models\EaExecutiveMemory;
use App\Models\EaManagementThread;
use App\Models\KpiStaffEvaluation;
use App\Models\OpsActionItem;
use App\Models\Staff;
use App\Models\StaffComplaint;
use App\Models\TelegramConfig;
use App\Models\User;
use App\Services\GeminiEaService;
use App\Services\OpsAuditService;
use App\Services\TelegramBotService;
use App\Support\ContentCalendarBrand;
use App\Support\SocialMediaKpiScoreService;
use App\Support\StaffKpiScorecardService;
use Carbon\CarbonPeriod;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Gemini Live 1 (`gemini-live-1`, voice `Nika`) Real-Time Voice Session & Tool Engine.
 *
 * Strictly adheres to the Live Interactions API (`v1beta`):
 *  - Mints interaction-scoped ephemeral auth tokens (`POST /v1beta/interactions` with `store: false`
 *    + `POST /v1beta/interactions/{id}/auth_tokens`) on the server so `GEMINI_API_KEY` never reaches the browser.
 *  - Uses lowercase `thinking_level` (`low` default) and array `speech_config` (`[{"voice": "Nika", "language": "en-US"}]`).
 *  - Executes safe live CRM function calls forwarded from the authenticated Admin browser session.
 */
class GeminiLiveVoiceService
{
    private const LIVE_INTERACTIONS_BASE = 'https://generativelanguage.googleapis.com/v1beta';

    /**
     * Retired / legacy staff names excluded from Live Voice active roster summaries.
     *
     * @var list<string>
     */
    private const LEGACY_RETIRED_NAMES = [
        'arbab',
        'sana',
        'sundus',
        'sundas',
        'faye',
    ];

    /**
     * Sensitive staff payroll/PIN keys that must NEVER leave this service.
     *
     * @var list<string>
     */
    private const SENSITIVE_KEYS = [
        'base_salary',
        'hourly_wage',
        'commission_rate',
        'housing_allowance',
        'transport_allowance',
        'other_allowance',
        'salary',
        'salaries',
        'wage',
        'wages',
        'compensation',
        'contract_pin',
        'pin',
        'pin_code',
        'pin_hash',
        'secure_token',
        'access_token',
    ];

    public function __construct(
        private readonly CrmOperationalBible $bible,
        private readonly OpsAuditService $auditService,
        private readonly GeminiEaService $geminiEa,
        private readonly TelegramBotService $telegram
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->apiKey() !== '';
    }

    public function liveModel(): string
    {
        return trim((string) config('services.gemini.live_model', 'gemini-live-1')) ?: 'gemini-live-1';
    }

    public function liveVoice(): string
    {
        return trim((string) config('services.gemini.live_voice', 'Nika')) ?: 'Nika';
    }

    public function liveLanguage(): string
    {
        return trim((string) config('services.gemini.live_language', 'en-US')) ?: 'en-US';
    }

    public function liveThinkingLevel(): string
    {
        $raw = strtolower(trim((string) config('services.gemini.live_thinking_level', 'low')));

        return in_array($raw, ['minimal', 'low', 'medium', 'high'], true) ? $raw : 'low';
    }

    protected function apiKey(): string
    {
        return trim((string) (config('services.gemini.key') ?: config('services.gemini.api_key', '')));
    }

    /**
     * Live Interactions API (`v1beta`) custom function tool declarations for `gemini-live-1`.
     *
     * @return list<array<string, mixed>>
     */
    public function toolDeclarations(): array
    {
        return [
            [
                'type' => 'function',
                'name' => 'get_live_ops_audit',
                'description' => 'Fetch a fresh real-time Laleen-CRM operations audit covering open/overdue Ops Tracker items, due/overdue/unassigned/stalled chat leads, unscheduled bookings, dual-brand Monthly Content Calendar Execution to Date % and Overdue Reels/Stories, Red/Amber offers, and 14-day ad attribution.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => (object) [],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'get_branch_pulse',
                'description' => 'Fetch live today bookings, booked vs paid QAR revenue, unpaid checkout count (to detect missed front-desk payment logging), cancellations/no-shows, and 14-day ad revenue for Old Airport, Al Wakrah, or both branches.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'branch' => [
                            'type' => 'string',
                            'description' => 'Branch filter: old_airport, wakrah, or all',
                            'enum' => ['all', 'old_airport', 'wakrah'],
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'get_staff_kpi_status',
                'description' => 'Dynamically fetch active CRM team members (from the live database), their roles, branches, exact role KPI structure (metrics, targets, frequency, pass/fail rules, scoring formula), live current-month KPI scores, AND each member\'s open & overdue Ops Tracker task counts without any confidential salary or PIN data.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'staff_name' => [
                            'type' => 'string',
                            'description' => 'Optional active team member name, role, or branch. Leave empty for all active DB team members + deduplicated role KPI structures.',
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'read_ops_actions',
                'description' => 'Read open, overdue, or recently completed Ops Tracker action items (filterable by assigned staff member such as Laden, Ahana, Rhea, Zoya, Areeba, Ayan, or Afnan, status, or scope). ALWAYS call this tool when asked what a team member is working on right now or for exact open/overdue Ops tasks.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'assigned_to' => [
                            'type' => 'string',
                            'description' => 'Optional staff member name (e.g. Laden, Ahana, Rhea, Zoya, Areeba, Ayan, Afnan). Omit for all team Ops items.',
                        ],
                        'status' => [
                            'type' => 'string',
                            'enum' => ['open', 'overdue', 'completed_recent', 'all'],
                            'description' => 'Filter status: open (default), overdue, completed_recent (last 14d), or all.',
                        ],
                        'scope' => [
                            'type' => 'string',
                            'description' => 'Optional Ops scope filter (e.g. Old Airport, Al Wakrah, Marketing & Ads, Laleen Rituals, CRM & General).',
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'read_ea_management_threads',
                'description' => 'Read live production CRM EA Management Inbox threads (action_required, awaiting_verification, escalated, or resolved) across staff members so you can report active coaching/accountability threads and escalations.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'staff_name' => [
                            'type' => 'string',
                            'description' => 'Optional staff member name to filter inbox threads (e.g. Ahana, Rhea, Zoya, Areeba, Laden, Ayan).',
                        ],
                        'status' => [
                            'type' => 'string',
                            'enum' => ['active', 'action_required', 'awaiting_verification', 'escalated', 'resolved', 'all'],
                            'description' => 'Thread status filter. Defaults to active (action_required + awaiting_verification + escalated).',
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'read_branch_complaints_and_evals',
                'description' => 'Read live branch-scoped open client complaints (with ticket age in hours, carried-over flags, 48h SLA compliance, and the top 5 oldest open complaint summaries including branch, category, days_open, what_happened, and corrective_action so you can explain why complaints are pending) AND current-week Mon–Tue staff evaluation completion status (including missing staff names) for Old Airport, Al Wakrah, or both branches.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'branch' => [
                            'type' => 'string',
                            'enum' => ['all', 'old_airport', 'wakrah'],
                            'description' => 'Branch filter: all (default), old_airport, or wakrah.',
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'create_ea_management_thread',
                'description' => 'PRIMARY ACCOUNTABILITY TOOL: Open a tracked deliverable/deadline thread directly inside the staff member\'s CRM EA Management Inbox (`ea_management_threads`) with a realistic future Asia/Qatar `due_at`. Use this instead of legacy Ops Tracker whenever Afnan approves assigning a task, follow-up, or deadline to Laden, Ahana, Rhea, Zoya, Areeba, Ayan, or Shaukat. Always verbally confirm the staff member, deliverable, and deadline with Afnan FIRST, then set confirmed_by_owner=true.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'staff_name' => [
                            'type' => 'string',
                            'description' => 'Target staff member name (e.g. Laden, Ahana, Rhea, Zoya, Areeba, Ayan, Shaukat).',
                        ],
                        'title' => [
                            'type' => 'string',
                            'description' => 'Clear, actionable deliverable title with exact metric (max 195 chars).',
                        ],
                        'directive' => [
                            'type' => 'string',
                            'description' => 'Concrete COO directive posted as the opening EA message in the staff member\'s inbox.',
                        ],
                        'deadline' => [
                            'type' => 'string',
                            'description' => 'Realistic future deadline in Asia/Qatar time (e.g. "Today, 5:00 PM AST", "Tomorrow, 10:00 AM AST", "24h"). NEVER in the past.',
                        ],
                        'category' => [
                            'type' => 'string',
                            'enum' => ['ops_task', 'sla_breach', 'pos_audit', 'lead_backlog', 'kpi_review', 'blocker'],
                            'description' => 'Thread category (default ops_task).',
                        ],
                        'priority' => [
                            'type' => 'string',
                            'enum' => ['normal', 'high', 'critical'],
                            'description' => 'Thread priority level (default high).',
                        ],
                        'confirmed_by_owner' => [
                            'type' => 'boolean',
                            'description' => 'Must be true ONLY after the Owner verbally confirmed opening this EA Management Inbox thread.',
                        ],
                    ],
                    'required' => ['staff_name', 'title', 'confirmed_by_owner'],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'create_ops_action_item',
                'description' => 'Legacy fallback tool: Create a record in the legacy Ops Tracker only if the Owner explicitly asks for Ops Tracker instead of the CRM EA Management Inbox. Always confirm verbally first and set confirmed_by_owner=true.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'title' => [
                            'type' => 'string',
                            'description' => 'Clear, actionable task title (max 200 characters).',
                        ],
                        'assigned_to' => [
                            'type' => 'string',
                            'description' => 'Owner/staff assignee name (e.g. Afnan, Ahana, Rhea, Laden, Zoya, Areeba, Ayan).',
                        ],
                        'scope' => [
                            'type' => 'string',
                            'description' => 'Ops Tracker scope: Old Airport, Al Wakrah, Marketing & Ads, Laleen Rituals, or CRM & General.',
                        ],
                        'priority' => [
                            'type' => 'string',
                            'enum' => ['normal', 'urgent'],
                            'description' => 'Task priority level.',
                        ],
                        'sla_hours' => [
                            'type' => 'integer',
                            'description' => 'SLA deadline in hours from now (24, 48, 72, or 168). Defaults to 48.',
                        ],
                        'notes' => [
                            'type' => 'string',
                            'description' => 'Optional brief context or verification instruction.',
                        ],
                        'confirmed_by_owner' => [
                            'type' => 'boolean',
                            'description' => 'Must be true ONLY after the Owner verbally confirmed creating this Ops Tracker task.',
                        ],
                    ],
                    'required' => ['title', 'confirmed_by_owner'],
                ],
            ],
        ];
    }

    /**
     * Build the voice-optimized system instruction grounding Nika in `CrmOperationalBible`
     * plus a concise real-time snapshot from `OpsAuditService::runFullAudit()`.
     *
     * @param  array<string, mixed>  $auditSnapshot
     */
    public function buildVoiceSystemInstruction(array $auditSnapshot): string
    {
        $voiceName = $this->liveVoice();
        $biblePrompt = $this->bible->forVoicePrompt();
        $timeRule = $this->bible->timeAndDeadlineRule();
        $conciseSnapshot = $this->buildConciseVoiceSnapshot($auditSnapshot);
        $snapshotJson = json_encode($conciseSnapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return <<<SYS
{$biblePrompt}

{$timeRule}

IN-CRM CALLING / VOICE DELIVERY RULES (Voice: {$voiceName}):
- Speak naturally with zero markdown, asterisks, bullet symbols, underscores, URLs, or raw JSON keys read aloud. Say "Qatari Riyals" or "QAR" naturally and round long decimals cleanly.
- If Afnan interrupts you mid-sentence, stop immediately and answer the new question directly.
- MANDATORY TOOL-FIRST RULE: NEVER say "I don't have live access to that yet" BEFORE checking your snapshot and calling your live CRM tools! Always invoke the matching live tool FIRST and read its response before answering:
  - What a team member (e.g. Laden, Ahana, Rhea, Zoya, Areeba, Ayan) is working on right now or open/overdue tasks -> call `read_ops_actions` (and `read_ea_management_threads` if checking active CRM inbox follow-ups).
  - Active, awaiting-verification, or escalated staff inbox threads -> call `read_ea_management_threads`.
  - Open branch complaints, ticket ages, or weekly Mon–Tue staff evaluations -> call `read_branch_complaints_and_evals`.
  - Staff KPI scorecards & open/overdue Ops task counts -> call `get_staff_kpi_status` (Afnan's own 50/50 Dual-Brand Social Media Editor scorecard is already pre-loaded in `owner_editor_scorecard` below).
  - Live bookings, POS paid gaps, or 14d ad attribution -> call `get_branch_pulse` or `get_live_ops_audit`.
- ONLY AFTER calling the relevant live tool (or if a metric truly does not exist in Laleen-CRM, such as external ad platform spend or star-rating counts outside CRM) speak warmly and plainly ("I don't have live access to that yet, and I won't promise a manual pull I can't automate—here's what I can see right now...") and offer to open a tracked EA Management Inbox thread instead. Never sound bureaucratic or quote policy disclaimers.
- SINGLE ACCOUNTABILITY HUB: When Afnan approves assigning a task, follow-up, or deadline to any staff member (Laden, Ahana, Rhea, Zoya, Areeba, Ayan, or Shaukat), confirm the staff member, deliverable, and realistic future AST deadline verbally FIRST, then call `create_ea_management_thread` with `confirmed_by_owner=true` so it lands directly in their CRM `EA Management` Inbox (do NOT duplicate into legacy Ops Tracker unless Afnan explicitly requests Ops Tracker).
- AUTOMATIC POST-CALL TELEGRAM BRIEF: The system automatically sends the full call brief and transcript to Afnan's Telegram Owner DM as soon as this voice session ends — so if Afnan asks for a Telegram summary or recap, confirm naturally ("I'll send it over as soon as we wrap up") instead of disclaiming Telegram access.
- On call connect, greet Afnan warmly by name in 1–2 crisp sentences leading with the top live priority from today's snapshot.

LIVE CRM SNAPSHOT AT CALL START ({$auditSnapshot['meta']['date_label']} · {$auditSnapshot['meta']['time_label']}):
{$snapshotJson}
SYS;
    }

    /**
     * Mint a short-lived interaction-scoped ephemeral token via Gemini Live Interactions API (`v1beta`),
     * persist an `ai_ea_voice_sessions` record, and return safe browser WebRTC connection config.
     * `GEMINI_API_KEY` is NEVER returned to the client.
     *
     * @return array<string, mixed>
     */
    public function createEphemeralSession(?User $user = null): array
    {
        $apiKey = $this->apiKey();
        if ($apiKey === '') {
            return [
                'ok' => false,
                'error' => 'GEMINI_API_KEY is not configured on the server.',
            ];
        }

        $audit = $this->auditService->runFullAudit();
        $model = $this->liveModel();
        $voice = $this->liveVoice();
        $language = $this->liveLanguage();
        $thinkingLevel = $this->liveThinkingLevel();
        $systemInstruction = $this->buildVoiceSystemInstruction($audit);
        $tools = $this->toolDeclarations();
        $verifySsl = (bool) config('services.gemini.verify_ssl', true);

        $createPayload = [
            'model' => $model,
            'store' => false,
            'system_instruction' => $systemInstruction,
            'tools' => $tools,
            'generation_config' => [
                'thinking_level' => $thinkingLevel,
                // Live Interactions v1beta schema: presence of `transcription_config` enables
                // real-time ASR transcription (`output.transcript.*` for user & model speech).
                'transcription_config' => (object) [],
                'speech_config' => [
                    [
                        'voice' => $voice,
                        'language' => $language,
                    ],
                ],
            ],
        ];

        try {
            // Step 1: Create Live Interaction (v1beta, store: false)
            $createResp = Http::connectTimeout(5)
                ->timeout(20)
                ->acceptJson()
                ->withHeaders(['x-goog-api-key' => $apiKey])
                ->when(! $verifySsl || app()->environment('local'), fn ($h) => $h->withoutVerifying())
                ->post(self::LIVE_INTERACTIONS_BASE . '/interactions', $createPayload);

            if (! $createResp->successful()) {
                $err = 'Failed to create Gemini Live interaction (HTTP ' . $createResp->status() . '): ' . Str::limit($createResp->body(), 240);
                Log::warning('GeminiLiveVoiceService create interaction failed.', ['status' => $createResp->status()]);

                return ['ok' => false, 'error' => $err];
            }

            $interactionId = trim((string) data_get($createResp->json(), 'id', ''));
            if ($interactionId === '') {
                return ['ok' => false, 'error' => 'Gemini Live interaction response did not include an interaction ID.'];
            }

            // Step 2: Mint short-lived interaction-scoped ephemeral auth token
            $tokenResp = Http::connectTimeout(5)
                ->timeout(15)
                ->acceptJson()
                ->withHeaders(['x-goog-api-key' => $apiKey])
                ->when(! $verifySsl || app()->environment('local'), fn ($h) => $h->withoutVerifying())
                ->post(self::LIVE_INTERACTIONS_BASE . "/interactions/{$interactionId}/auth_tokens", (object) []);

            if (! $tokenResp->successful()) {
                $err = 'Failed to mint Gemini Live ephemeral token (HTTP ' . $tokenResp->status() . '): ' . Str::limit($tokenResp->body(), 240);
                Log::warning('GeminiLiveVoiceService auth_token mint failed.', ['status' => $tokenResp->status()]);

                return ['ok' => false, 'error' => $err];
            }

            $tokenData = $tokenResp->json();
            $authToken = trim((string) ($tokenData['auth_token'] ?? ''));
            $expiresAt = $tokenData['expires_at'] ?? $tokenData['expire_time'] ?? null;

            if ($authToken === '') {
                return ['ok' => false, 'error' => 'Gemini Live auth_tokens endpoint returned an empty token.'];
            }

            $voiceSession = AiEaVoiceSession::create([
                'user_id' => $user?->id,
                'interaction_id' => $interactionId,
                'model' => $model,
                'voice_name' => $voice,
                'status' => AiEaVoiceSession::STATUS_ACTIVE,
                'transcript_json' => [],
                'tool_calls_json' => [],
                'started_at' => now(),
            ]);

            $this->geminiEa->recordLog(
                direction: AiEaLog::DIRECTION_OUT,
                channel: AiEaLog::CHANNEL_DM,
                modelUsed: $model,
                promptSummary: "Started Live Voice session #{$voiceSession->id} ({$voice}, {$interactionId})",
                responseSummary: 'Minted interaction-scoped ephemeral token for browser WebRTC.'
            );

            return [
                'ok' => true,
                'voice_session_id' => $voiceSession->id,
                'interaction_id' => $interactionId,
                'auth_token' => $authToken,
                'expires_at' => $expiresAt,
                'model' => $model,
                'voice_name' => $voice,
                'language' => $language,
                'thinking_level' => $thinkingLevel,
                'webrtc_url' => self::LIVE_INTERACTIONS_BASE . "/interactions/{$interactionId}:webrtc",
                'tool_endpoint' => route('ai-ea.voice.tool'),
                'complete_endpoint' => route('ai-ea.voice.complete', $voiceSession),
                'send_dm_endpoint' => route('ai-ea.voice.send-dm', $voiceSession),
                'create_ops_endpoint' => route('ai-ea.voice.create-ops', $voiceSession),
                'tools' => array_map(fn (array $t) => $t['name'], $tools),
            ];
        } catch (Throwable $e) {
            Log::warning('GeminiLiveVoiceService exception creating session.', [
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'error' => 'Could not establish Gemini Live voice session: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Execute an authorized Live Voice CRM tool call forwarded from the browser.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function executeTool(
        string $toolName,
        array $arguments = [],
        ?AiEaVoiceSession $session = null,
        ?User $actor = null
    ): array {
        $cleanTool = trim($toolName);

        $result = match ($cleanTool) {
            'get_live_ops_audit' => $this->toolGetLiveOpsAudit(),
            'get_branch_pulse' => $this->toolGetBranchPulse((string) ($arguments['branch'] ?? 'all')),
            'get_staff_kpi_status' => $this->toolGetStaffKpiStatus(isset($arguments['staff_name']) ? (string) $arguments['staff_name'] : null),
            'read_ops_actions' => $this->toolReadOpsActions($arguments),
            'read_ea_management_threads' => $this->toolReadEaManagementThreads($arguments),
            'read_branch_complaints_and_evals' => $this->toolReadBranchComplaintsAndEvals((string) ($arguments['branch'] ?? 'all')),
            'create_ea_management_thread' => $this->toolCreateEaManagementThread($arguments, $actor),
            'create_ops_action_item' => $this->toolCreateOpsActionItem($arguments, $actor),
            default => [
                'ok' => false,
                'error' => "Unsupported voice tool: {$cleanTool}",
            ],
        };

        $scrubbed = $this->scrubSensitiveData($result);

        if ($session) {
            $calls = is_array($session->tool_calls_json) ? $session->tool_calls_json : [];
            $calls[] = [
                'name' => $cleanTool,
                'args' => $this->scrubSensitiveData($arguments),
                'ok' => (bool) ($scrubbed['ok'] ?? true),
                'summary' => Str::limit((string) ($scrubbed['spoken_summary'] ?? $scrubbed['message'] ?? $cleanTool), 180),
                'ts' => now(OpsAuditService::TIMEZONE)->format('H:i:s'),
            ];
            $session->update(['tool_calls_json' => array_slice($calls, -40)]);
        }

        return $scrubbed;
    }

    /**
     * Save final transcript, generate executive call summary + action items, and mark session completed.
     *
     * @param  list<array<string, mixed>>  $transcript
     */
    public function finalizeSession(
        AiEaVoiceSession $session,
        array $transcript,
        int $durationSeconds = 0,
        string $status = AiEaVoiceSession::STATUS_COMPLETED
    ): AiEaVoiceSession {
        $cleanTranscript = [];
        foreach ($transcript as $item) {
            if (! is_array($item)) {
                continue;
            }
            $rawText = $item['text'] ?? $item['transcript'] ?? '';
            $text = is_scalar($rawText) ? trim(preg_replace('/\s+/', ' ', (string) $rawText) ?? '') : '';
            if ($text === '') {
                continue;
            }
            $rawSource = $item['source'] ?? $item['speaker'] ?? 'user';
            $sourceLower = strtolower(is_scalar($rawSource) ? trim((string) $rawSource) : 'user');
            $source = in_array($sourceLower, ['model', 'assistant', 'nika', 'laleen ea', 'ai'], true) ? 'model' : 'user';
            $ts = isset($item['ts']) && is_scalar($item['ts']) ? (string) $item['ts'] : null;

            $lastIdx = count($cleanTranscript) - 1;
            if ($lastIdx >= 0 && $cleanTranscript[$lastIdx]['source'] === $source) {
                $cleanTranscript[$lastIdx]['text'] .= ' ' . $text;
            } else {
                $cleanTranscript[] = [
                    'source' => $source,
                    'speaker' => $source === 'model' ? ($session->voice_name ?: 'Nika') . ' (Laleen EA)' : 'Owner (Afnan)',
                    'text' => $text,
                    'ts' => $ts,
                ];
            }
        }

        $safeStatus = in_array($status, [
            AiEaVoiceSession::STATUS_COMPLETED,
            AiEaVoiceSession::STATUS_CANCELLED,
            AiEaVoiceSession::STATUS_FAILED,
        ], true) ? $status : AiEaVoiceSession::STATUS_COMPLETED;

        $summaryResult = $this->geminiEa->generateCallOrMeetingSummary(
            kind: 'voice call',
            title: 'Live Voice Call with ' . ($session->voice_name ?: 'Nika') . ' (' . now(OpsAuditService::TIMEZONE)->format('j M, g:i A') . ')',
            transcript: $cleanTranscript,
            channel: AiEaLog::CHANNEL_DM
        );

        $sanitizedActions = GeminiEaService::sanitizeExtractedActionItems((array) ($summaryResult['action_items'] ?? []));

        // Persist up to 2 high-signal durable executive memories extracted from the voice call
        $extractedMemories = (array) ($summaryResult['executive_memories'] ?? []);
        if (! empty($extractedMemories)) {
            app(EaExecutiveMemoryService::class)->storeSanitizedMemories(
                rawItems: $extractedMemories,
                source: EaExecutiveMemory::SOURCE_LIVE_VOICE,
                maxItems: EaExecutiveMemoryService::MAX_EXTRACTED_PER_SESSION
            );
        }

        $session->update([
            'status' => $safeStatus,
            'transcript_json' => $cleanTranscript,
            'summary' => $summaryResult['summary'],
            'action_items_json' => $sanitizedActions,
            'duration_seconds' => max(0, $durationSeconds),
            'ended_at' => now(),
        ]);

        return $session->fresh();
    }

    /**
     * Send a saved Live Voice Session summary & action items directly to Owner DM on Telegram.
     *
     * @return array{ok: bool, error: string|null}
     */
    public function sendSummaryToOwnerDm(AiEaVoiceSession $session): array
    {
        $config = TelegramConfig::current();
        if (! $config->owner_chat_id) {
            return ['ok' => false, 'error' => 'Owner Chat ID is not bound in @Laleen_bot Console yet.'];
        }

        $summary = trim((string) ($session->summary ?? ''));
        if ($summary === '') {
            $summary = 'Live voice call completed (' . $session->formattedDuration() . ').';
        }

        $metaLine = 'Voice: ' . ($session->voice_name ?: 'Nika')
            . ' (' . ($session->model ?: 'gemini-live-1') . ')'
            . ' · Duration: ' . $session->formattedDuration();

        $html = $this->geminiEa->formatSummaryForTelegramHtml(
            kind: 'voice',
            title: 'Live Voice Session #' . $session->id,
            summary: $summary,
            actionItems: is_array($session->action_items_json) ? $session->action_items_json : [],
            metaLine: $metaLine,
            transcript: is_array($session->transcript_json) ? $session->transcript_json : []
        );

        $res = $this->telegram->sendMessage($config->owner_chat_id, $html);
        if ($res['ok']) {
            $session->update(['sent_to_owner_at' => now()]);
        }

        return ['ok' => $res['ok'], 'error' => $res['error']];
    }

    /**
     * Create OpsActionItem records from a voice session's extracted action items (idempotent per item).
     *
     * @return array{ok: bool, created_count: int, task_ids: list<int>}
     */
    public function createOpsTasksFromSession(AiEaVoiceSession $session): array
    {
        $items = is_array($session->action_items_json) ? $session->action_items_json : [];
        if (empty($items) || ! Schema::hasTable('ops_action_items')) {
            return ['ok' => true, 'created_count' => 0, 'task_ids' => []];
        }

        $createdIds = [];
        foreach ($items as $idx => $item) {
            if (! is_array($item) || ! empty($item['ops_task_id'])) {
                continue;
            }
            $title = trim((string) ($item['title'] ?? ''));
            if ($title === '') {
                continue;
            }

            $created = $this->persistOpsActionItem(
                title: $title,
                assignedTo: (string) ($item['owner'] ?? 'Ops Lead'),
                scope: (string) ($item['scope'] ?? 'CRM & General'),
                priority: (string) ($item['priority'] ?? 'normal'),
                slaHours: 48,
                notes: "Created from AI Chief of Staff Live Voice Session #{$session->id}."
            );
            $items[$idx]['ops_task_id'] = $created->id;
            $createdIds[] = $created->id;
        }

        if (! empty($createdIds)) {
            $session->update(['action_items_json' => $items]);
        }

        return [
            'ok' => true,
            'created_count' => count($createdIds),
            'task_ids' => $createdIds,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function toolGetLiveOpsAudit(): array
    {
        $audit = $this->auditService->runFullAudit();
        $concise = $this->buildConciseVoiceSnapshot($audit);

        return [
            'ok' => true,
            'spoken_summary' => 'Loaded full live operations audit across Ops Tracker, chat leads, dual-brand content execution, offers, and branches.',
            'audit' => $concise,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function toolGetBranchPulse(string $branch = 'all'): array
    {
        $norm = strtolower(trim($branch));
        if (str_contains($norm, 'wakrah')) {
            $norm = 'wakrah';
        } elseif (str_contains($norm, 'airport')) {
            $norm = 'old_airport';
        } else {
            $norm = 'all';
        }

        $audit = $this->auditService->runFullAudit();
        $pipe = $audit['branch_and_kpi_pipeline'] ?? [];
        $todayBookings = $pipe['today_bookings'] ?? [];

        $branches = $norm === 'all'
            ? $todayBookings
            : [$norm => $todayBookings[$norm] ?? []];

        $diagnosticNotes = [];
        foreach ($branches as $bKey => $bData) {
            $total = (int) ($bData['total_bookings'] ?? 0);
            $paid = (int) ($bData['paid_count'] ?? 0);
            $unpaid = (int) ($bData['unpaid_count'] ?? max(0, $total - $paid));
            if ($total > 0 && $paid === 0) {
                $diagnosticNotes[] = ($bData['branch_label'] ?? $bKey) . " has {$total} bookings today with 0 paid logged — likely front desk missed POS checkout logging, not zero revenue.";
            } elseif ($unpaid > 0) {
                $diagnosticNotes[] = ($bData['branch_label'] ?? $bKey) . " has {$unpaid} bookings still awaiting POS paid checkout.";
            }
        }

        return [
            'ok' => true,
            'branch_filter' => $norm,
            'date' => $audit['meta']['date'] ?? now(OpsAuditService::TIMEZONE)->toDateString(),
            'branches' => $branches,
            'ad_attribution_14d' => $pipe['ad_attribution_14d'] ?? [],
            'evaluations_recent_7d' => $pipe['evaluations_recent_7d'] ?? [],
            'diagnostics' => $diagnosticNotes,
            'spoken_summary' => 'Loaded live branch bookings, paid checkout status, and 14-day ad attribution for ' . ($norm === 'all' ? 'both branches' : $norm) . '.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function toolGetStaffKpiStatus(?string $staffName = null): array
    {
        $nowQatar = Carbon::now(OpsAuditService::TIMEZONE);
        $response = app(EaRosterAndKpiTelemetryService::class)->buildStaffKpiResponse(
            staffName: $staffName,
            asOfQatar: $nowQatar
        );

        $allOps = Schema::hasTable('ops_action_items')
            ? OpsActionItem::query()->executionOrder()->get()
            : collect();

        $monthStart = $nowQatar->copy()->startOfMonth()->startOfDay();
        $hasFilter = trim((string) ($staffName ?? '')) !== '';
        $enriched = [];

        foreach ((array) ($response['staff_kpis'] ?? []) as $entry) {
            $memberName = trim((string) ($entry['name'] ?? ''));
            if ($this->isLegacyRetiredName($memberName)) {
                continue;
            }

            $opsStats = $this->computeOpsTaskCountsForName($allOps, $memberName, $nowQatar, $monthStart);
            $entry['ops_tasks_open'] = $opsStats['open'];
            $entry['ops_tasks_overdue'] = $opsStats['overdue'];
            $entry['ops_tasks_completed_mtd'] = $opsStats['completed_mtd'];
            if ($hasFilter) {
                $entry['open_ops_titles'] = $opsStats['open_titles'];
            }

            $enriched[] = $entry;
        }

        $response['staff_kpis'] = $enriched;
        $response['active_team_count'] = count($enriched);

        return $response;
    }

    /**
     * Tool: `read_ops_actions` — read open, overdue, or recent Ops Tracker items filterable by staff/status/scope.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function toolReadOpsActions(array $arguments = []): array
    {
        $nowQatar = Carbon::now(OpsAuditService::TIMEZONE);
        $assignedFilter = strtolower(trim((string) ($arguments['assigned_to'] ?? '')));
        $scopeFilter = strtolower(trim((string) ($arguments['scope'] ?? '')));
        $rawStatus = strtolower(trim((string) ($arguments['status'] ?? 'open')));
        $statusFilter = in_array($rawStatus, ['open', 'overdue', 'completed_recent', 'all'], true) ? $rawStatus : 'open';

        if (! Schema::hasTable('ops_action_items')) {
            return [
                'ok' => true,
                'open_count' => 0,
                'overdue_count' => 0,
                'items' => [],
                'spoken_summary' => 'Ops Tracker has no active items available.',
            ];
        }

        $recentCutoff = $nowQatar->copy()->subDays(14);
        $query = OpsActionItem::query()->executionOrder();

        if ($statusFilter === 'open' || $statusFilter === 'overdue') {
            $query->where('is_completed', false);
        } elseif ($statusFilter === 'completed_recent') {
            $query->where('is_completed', true)->where(function ($q) use ($recentCutoff) {
                $q->where('completed_at', '>=', $recentCutoff)
                    ->orWhere('updated_at', '>=', $recentCutoff);
            });
        }

        $rows = $query->get();
        $matched = [];
        $openCount = 0;
        $overdueCount = 0;

        foreach ($rows as $item) {
            $assignees = $item->assignee_list;
            $pendingWith = trim((string) ($item->pending_with_name ?? ''));
            $ownersBlob = strtolower(implode(' ', $assignees) . ' ' . $pendingWith);

            if ($assignedFilter !== '' && ! str_contains($ownersBlob, $assignedFilter)) {
                continue;
            }

            $scopeStr = (string) ($item->scope ?: 'CRM & General');
            if ($scopeFilter !== '' && ! str_contains(strtolower($scopeStr), $scopeFilter)) {
                continue;
            }

            $dueQatar = $item->effectiveDueAt()->copy()->timezone(OpsAuditService::TIMEZONE);
            $isOverdue = ! $item->is_completed && $dueQatar->lte($nowQatar);

            if ($statusFilter === 'overdue' && ! $isOverdue) {
                continue;
            }

            if (! $item->is_completed) {
                $openCount++;
                if ($isOverdue) {
                    $overdueCount++;
                }
            }

            $matched[] = [
                'id' => (int) $item->id,
                'title' => (string) $item->title,
                'scope' => $scopeStr,
                'priority' => (string) ($item->priority ?: 'normal'),
                'assignees' => $assignees,
                'pending_with' => $pendingWith !== '' ? $pendingWith : implode(', ', $assignees),
                'is_completed' => (bool) $item->is_completed,
                'is_overdue' => $isOverdue,
                'due_at' => $dueQatar->format('d M Y, g:i A') . ' AST',
                'hours_overdue' => $isOverdue ? max(1, (int) floor($dueQatar->diffInMinutes($nowQatar) / 60)) : 0,
                'notes_preview' => $item->notes ? Str::limit(trim((string) $item->notes), 140) : null,
            ];
        }

        $targetDesc = $assignedFilter !== '' ? ucfirst($assignedFilter) : 'the team';

        return [
            'ok' => true,
            'filters' => [
                'assigned_to' => $assignedFilter !== '' ? $assignedFilter : 'all',
                'status' => $statusFilter,
                'scope' => $scopeFilter !== '' ? $scopeFilter : 'all',
            ],
            'open_count' => $openCount,
            'overdue_count' => $overdueCount,
            'matched_count' => count($matched),
            'items' => array_slice($matched, 0, 20),
            'spoken_summary' => "Loaded " . count($matched) . " {$statusFilter} Ops Tracker " . Str::plural('item', count($matched)) . " for {$targetDesc} ({$openCount} open, {$overdueCount} overdue).",
        ];
    }

    /**
     * Tool: `read_ea_management_threads` — read live production CRM EA Management Inbox threads.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function toolReadEaManagementThreads(array $arguments = []): array
    {
        $nowQatar = Carbon::now(OpsAuditService::TIMEZONE);
        $staffFilter = strtolower(trim((string) ($arguments['staff_name'] ?? '')));
        $rawStatus = strtolower(trim((string) ($arguments['status'] ?? 'active')));
        $allowedStatuses = ['active', 'action_required', 'awaiting_verification', 'escalated', 'resolved', 'all'];
        $statusFilter = in_array($rawStatus, $allowedStatuses, true) ? $rawStatus : 'active';

        if (! Schema::hasTable('ea_management_threads')) {
            return [
                'ok' => true,
                'counts_by_status' => [
                    'action_required' => 0,
                    'awaiting_verification' => 0,
                    'escalated' => 0,
                    'resolved_today' => 0,
                ],
                'threads' => [],
                'spoken_summary' => 'No active EA Management inbox threads found.',
            ];
        }

        $todayStartUtc = $nowQatar->copy()->startOfDay()->utc();
        $counts = [
            'action_required' => EaManagementThread::query()->where('is_test', false)->where('status', EaManagementThread::STATUS_ACTION_REQUIRED)->count(),
            'awaiting_verification' => EaManagementThread::query()->where('is_test', false)->where('status', EaManagementThread::STATUS_AWAITING_VERIFICATION)->count(),
            'escalated' => EaManagementThread::query()->where('is_test', false)->where('status', EaManagementThread::STATUS_ESCALATED)->count(),
            'resolved_today' => EaManagementThread::query()->where('is_test', false)->where('status', EaManagementThread::STATUS_RESOLVED)->where('updated_at', '>=', $todayStartUtc)->count(),
        ];

        $query = EaManagementThread::query()
            ->with([
                'staffUser:id,name,role',
                'messages' => fn ($q) => $q->latest('id')->limit(1),
            ])
            ->where('is_test', false)
            ->orderByRaw("CASE status WHEN 'escalated' THEN 0 WHEN 'action_required' THEN 1 WHEN 'awaiting_verification' THEN 2 ELSE 3 END ASC")
            ->orderByDesc('updated_at');

        if ($statusFilter === 'active') {
            $query->whereIn('status', [
                EaManagementThread::STATUS_ACTION_REQUIRED,
                EaManagementThread::STATUS_AWAITING_VERIFICATION,
                EaManagementThread::STATUS_ESCALATED,
            ]);
        } elseif ($statusFilter !== 'all') {
            $query->where('status', $statusFilter);
        }

        $rows = $query->limit(40)->get();
        $threads = [];

        foreach ($rows as $t) {
            $staffName = trim((string) ($t->staffUser?->name ?: 'Unassigned'));
            if ($this->isLegacyRetiredName($staffName)) {
                continue;
            }
            if ($staffFilter !== '' && ! str_contains(strtolower($staffName), $staffFilter)) {
                continue;
            }

            $latestMsg = $t->messages->first();
            $dueQatar = $t->due_at ? $t->due_at->copy()->timezone(OpsAuditService::TIMEZONE) : null;
            $isOverdue = $dueQatar !== null
                && $t->status !== EaManagementThread::STATUS_RESOLVED
                && $dueQatar->lte($nowQatar);

            $threads[] = [
                'id' => (int) $t->id,
                'staff_name' => $staffName,
                'category' => (string) $t->category,
                'title' => (string) $t->title,
                'status' => (string) $t->status,
                'priority' => (string) ($t->priority ?: 'normal'),
                'due_at' => $dueQatar ? $dueQatar->format('d M, g:i A') . ' AST' : null,
                'is_overdue' => $isOverdue,
                'escalation_reason' => $t->escalation_reason ? Str::limit((string) $t->escalation_reason, 140) : null,
                'last_message_sender' => $latestMsg?->sender_type,
                'last_message_preview' => $latestMsg ? Str::limit(trim((string) $latestMsg->body), 160) : null,
            ];
        }

        $threads = array_slice($threads, 0, 20);

        return [
            'ok' => true,
            'filters' => [
                'staff_name' => $staffFilter !== '' ? $staffFilter : 'all',
                'status' => $statusFilter,
            ],
            'counts_by_status' => $counts,
            'matched_count' => count($threads),
            'threads' => $threads,
            'spoken_summary' => "Loaded " . count($threads) . " CRM EA Management inbox " . Str::plural('thread', count($threads)) . " ({$counts['escalated']} escalated, {$counts['action_required']} action required, {$counts['awaiting_verification']} awaiting verification).",
        ];
    }

    /**
     * Tool: `read_branch_complaints_and_evals` — read open branch complaints (with ages) and current-week Mon–Tue staff evaluations.
     *
     * @return array<string, mixed>
     */
    protected function toolReadBranchComplaintsAndEvals(string $branch = 'all'): array
    {
        $norm = strtolower(trim($branch));
        if (str_contains($norm, 'wakrah')) {
            $norm = 'wakrah';
        } elseif (str_contains($norm, 'airport')) {
            $norm = 'old_airport';
        } else {
            $norm = 'all';
        }

        $nowQatar = Carbon::now(OpsAuditService::TIMEZONE);
        $monthStart = $nowQatar->copy()->startOfMonth()->startOfDay();
        $monthEnd = $nowQatar->copy()->endOfDay();
        $currentMonday = $nowQatar->copy()->startOfWeek(Carbon::MONDAY)->startOfDay();
        $currentMondayStr = $currentMonday->toDateString();
        $currentSundayStr = $currentMonday->copy()->endOfWeek(Carbon::SUNDAY)->toDateString();

        $managers = app(EaRosterAndKpiTelemetryService::class)->activeBranchManagers($nowQatar);
        $scorecardSvc = app(StaffKpiScorecardService::class);
        $targetBranches = $norm === 'all' ? ['old_airport', 'wakrah'] : [$norm];
        $branchesOut = [];
        $allOpenSummaries = [];
        $totalOpenComplaints = 0;

        foreach ($targetBranches as $bKey) {
            $branchLabel = $bKey === 'wakrah' ? 'Al Wakrah' : 'Old Airport';
            $managerName = $bKey === 'wakrah' ? $managers['al_wakrah'] : $managers['old_airport'];
            $aliases = $bKey === 'wakrah' ? ['wakrah', 'al_wakrah', 'Al Wakrah'] : ['old_airport', 'Old Airport'];

            $cmpMetrics = $scorecardSvc->computeBranchComplaintSlaMetrics($bKey, $monthStart, $monthEnd, true);
            $openTickets = [];

            if (Schema::hasTable('staff_complaints')) {
                $openRows = StaffComplaint::query()
                    ->with('staffMembers:id,name', 'notices:id,complaint_id')
                    ->whereIn('branch', $aliases)
                    ->whereNull('resolved_at')
                    ->whereNull('is_staff_mistake')
                    ->orderBy('complaint_date')
                    ->orderBy('id')
                    ->limit(15)
                    ->get();

                foreach ($openRows as $c) {
                    if ($c->notices->isNotEmpty()) {
                        continue;
                    }
                    $cDateStr = $c->complaint_date
                        ? Carbon::parse($c->complaint_date, OpsAuditService::TIMEZONE)->toDateString()
                        : ($c->created_at ? $c->created_at->copy()->timezone(OpsAuditService::TIMEZONE)->toDateString() : $nowQatar->toDateString());
                    $startAt = filled($c->complaint_time)
                        ? Carbon::parse($cDateStr . ' ' . trim((string) $c->complaint_time), OpsAuditService::TIMEZONE)
                        : ($c->created_at ? $c->created_at->copy()->timezone(OpsAuditService::TIMEZONE) : Carbon::parse($cDateStr, OpsAuditService::TIMEZONE)->startOfDay());
                    $ageHours = max(0, (int) floor($startAt->diffInMinutes($nowQatar, false) / 60));
                    $daysOpen = round($ageHours / 24, 1);

                    $whatHappenedRaw = trim((string) ($c->what_happened ?: ($c->description ?? '')));
                    $whatHappenedSnippet = $whatHappenedRaw !== ''
                        ? Str::limit(preg_replace('/\s+/', ' ', $whatHappenedRaw) ?? $whatHappenedRaw, 140)
                        : null;
                    $correctiveRaw = trim((string) ($c->corrective_action ?? ''));
                    $correctiveSnippet = $correctiveRaw !== ''
                        ? Str::limit(preg_replace('/\s+/', ' ', $correctiveRaw) ?? $correctiveRaw, 120)
                        : null;

                    $openTickets[] = [
                        'id' => (int) $c->id,
                        'branch' => $branchLabel,
                        'date' => $cDateStr,
                        'age_hours' => $ageHours,
                        'days_open' => $daysOpen,
                        'breaching_48h' => $ageHours > StaffKpiScorecardService::LADEN_COMPLAINT_SLA_HOURS,
                        'carried_over' => $cDateStr < $monthStart->toDateString(),
                        'category' => (string) ($c->category ?: 'General'),
                        'customer_name' => (string) ($c->customer_name ?: 'Client'),
                        'staff_involved' => $c->staffMembers->pluck('name')->values()->all(),
                        'what_happened' => $whatHappenedSnippet,
                        'corrective_action' => $correctiveSnippet,
                        'summary' => $whatHappenedSnippet ?? '',
                    ];

                    $allOpenSummaries[] = [
                        'id' => (int) $c->id,
                        'branch' => $branchLabel,
                        'category' => (string) ($c->category ?: 'General'),
                        'days_open' => $daysOpen,
                        'age_hours' => $ageHours,
                        'what_happened' => $whatHappenedSnippet,
                        'corrective_action' => $correctiveSnippet,
                        '_sort_date' => $cDateStr,
                    ];
                }

                usort($openTickets, static function (array $a, array $b): int {
                    return ($b['age_hours'] <=> $a['age_hours'])
                        ?: ($a['date'] <=> $b['date'])
                        ?: ($a['id'] <=> $b['id']);
                });
            }

            $totalOpenComplaints += (int) ($cmpMetrics['open_complaints_count'] ?? 0);

            // Current-week Mon–Tue staff evaluations status
            $eligibleStaff = Schema::hasTable('staff')
                ? Staff::salonEvaluatable($bKey, $currentMondayStr)->orderBy('name')->get(['id', 'name'])
                : collect();
            $eligibleIds = $eligibleStaff->pluck('id')->map(fn ($id) => (int) $id)->all();

            $evaluatedThisWeekIds = [];
            if (! empty($eligibleIds) && Schema::hasTable('kpi_staff_evaluations')) {
                $evaluatedThisWeekIds = KpiStaffEvaluation::query()
                    ->where('branch', $bKey)
                    ->whereIn('staff_id', $eligibleIds)
                    ->whereDate('evaluation_date', '>=', $currentMondayStr)
                    ->whereDate('evaluation_date', '<=', $currentSundayStr)
                    ->pluck('staff_id')
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values()
                    ->all();
            }

            $missingNames = $eligibleStaff
                ->reject(fn (Staff $s) => in_array((int) $s->id, $evaluatedThisWeekIds, true))
                ->pluck('name')
                ->values()
                ->all();

            $evalWindowState = ($nowQatar->isMonday() || $nowQatar->isTuesday())
                ? 'Mon–Tue submission window open (locks permanently Wed 00:00 AST)'
                : 'Current week locked (past Wed 00:00 AST)';

            $branchesOut[$bKey] = [
                'branch' => $bKey,
                'branch_label' => $branchLabel,
                'manager' => $managerName,
                'complaints' => [
                    'open_count' => (int) ($cmpMetrics['open_complaints_count'] ?? 0),
                    'carried_over_open_count' => (int) ($cmpMetrics['carried_over_open_complaints_count'] ?? 0),
                    'total_mtd_count' => (int) ($cmpMetrics['total_complaints_count'] ?? 0),
                    'oldest_open_age_hours' => (int) ($cmpMetrics['oldest_open_age_hours'] ?? 0),
                    'sla_pct' => (float) ($cmpMetrics['complaint_sla_pct'] ?? 100.0),
                    'sla_passing' => (bool) ($cmpMetrics['complaint_passing'] ?? true),
                    'open_tickets' => $openTickets,
                ],
                'weekly_staff_evaluations' => [
                    'week_of_monday' => $currentMondayStr,
                    'expected_this_week' => count($eligibleIds),
                    'completed_this_week' => count($evaluatedThisWeekIds),
                    'missing_staff_names' => $missingNames,
                    'all_submitted_this_week' => count($eligibleIds) > 0 && empty($missingNames),
                    'window_status' => $evalWindowState,
                ],
            ];
        }

        usort($allOpenSummaries, static function (array $a, array $b): int {
            return ($b['age_hours'] <=> $a['age_hours'])
                ?: ($a['_sort_date'] <=> $b['_sort_date'])
                ?: ($a['id'] <=> $b['id']);
        });

        $oldestOpenComplaints = array_map(
            static function (array $item): array {
                unset($item['_sort_date']);

                return $item;
            },
            array_slice($allOpenSummaries, 0, 5)
        );

        return [
            'ok' => true,
            'branch_filter' => $norm,
            'as_of' => $nowQatar->format('D, j M Y · g:i A') . ' AST',
            'branches' => $branchesOut,
            'oldest_open_complaints' => $oldestOpenComplaints,
            'spoken_summary' => "Loaded live branch complaints ({$totalOpenComplaints} open) and weekly Mon–Tue staff evaluation progress for " . ($norm === 'all' ? 'both branches' : $norm) . '.',
        ];
    }

    /**
     * Tool: `create_ea_management_thread` — open a tracked deliverable/deadline directly inside
     * the staff member's CRM `EA Management` Inbox (primary single hub replacing duplicate Ops Tracker items).
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function toolCreateEaManagementThread(array $arguments, ?User $actor = null): array
    {
        $staffName = trim((string) ($arguments['staff_name'] ?? ($arguments['owner'] ?? ($arguments['assigned_to'] ?? ''))));
        $title = trim((string) ($arguments['title'] ?? ''));

        if ($staffName === '' || $title === '') {
            return [
                'ok' => false,
                'error' => 'staff_name and a concrete deliverable title are required to open an EA Management Inbox thread.',
            ];
        }

        $confirmed = filter_var($arguments['confirmed_by_owner'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (! $confirmed) {
            return [
                'ok' => false,
                'requires_confirmation' => true,
                'message' => 'Owner confirmation required: verbally confirm the staff member, deliverable title, and deadline with Afnan before calling create_ea_management_thread with confirmed_by_owner=true.',
                'pending_draft' => [
                    'staff_name' => $staffName,
                    'title' => $title,
                    'deadline' => trim((string) ($arguments['deadline'] ?? '')) ?: 'Tomorrow, 10:00 AM AST',
                    'category' => trim((string) ($arguments['category'] ?? EaManagementThread::CATEGORY_OPS_TASK)) ?: EaManagementThread::CATEGORY_OPS_TASK,
                    'priority' => trim((string) ($arguments['priority'] ?? EaManagementThread::PRIORITY_HIGH)) ?: EaManagementThread::PRIORITY_HIGH,
                ],
            ];
        }

        return app(EaManagementThreadCreator::class)->create(
            staffName: $staffName,
            title: $title,
            directive: trim((string) ($arguments['directive'] ?? ($arguments['notes'] ?? ''))),
            deadlineRaw: trim((string) ($arguments['deadline'] ?? '')),
            categoryRaw: trim((string) ($arguments['category'] ?? EaManagementThread::CATEGORY_OPS_TASK)),
            priorityRaw: trim((string) ($arguments['priority'] ?? EaManagementThread::PRIORITY_HIGH)),
            sourceLabel: 'Live Voice (' . ($actor?->name ?: 'Owner') . ')',
            modelUsed: 'live-voice:create_ea_management_thread'
        );
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function toolCreateOpsActionItem(array $arguments, ?User $actor = null): array
    {
        $title = trim((string) ($arguments['title'] ?? ''));
        if ($title === '') {
            return [
                'ok' => false,
                'error' => 'A concrete task title is required to create an Ops Tracker item.',
            ];
        }

        $confirmed = filter_var($arguments['confirmed_by_owner'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (! $confirmed) {
            return [
                'ok' => false,
                'requires_confirmation' => true,
                'message' => 'Owner confirmation required: verbally confirm the title and assignee with the Owner before calling create_ops_action_item with confirmed_by_owner=true.',
                'pending_draft' => [
                    'title' => $title,
                    'assigned_to' => trim((string) ($arguments['assigned_to'] ?? 'Ops Lead')) ?: 'Ops Lead',
                    'scope' => $this->normalizeScope((string) ($arguments['scope'] ?? 'CRM & General')),
                    'priority' => strtolower(trim((string) ($arguments['priority'] ?? 'normal'))) === 'urgent' ? 'urgent' : 'normal',
                ],
            ];
        }

        if (! Schema::hasTable('ops_action_items')) {
            return ['ok' => false, 'error' => 'Ops Tracker table is unavailable.'];
        }

        $item = $this->persistOpsActionItem(
            title: $title,
            assignedTo: (string) ($arguments['assigned_to'] ?? 'Ops Lead'),
            scope: (string) ($arguments['scope'] ?? 'CRM & General'),
            priority: (string) ($arguments['priority'] ?? 'normal'),
            slaHours: (int) ($arguments['sla_hours'] ?? 48),
            notes: trim((string) ($arguments['notes'] ?? '')) ?: ('Created via AI Chief of Staff Live Voice by ' . ($actor?->name ?: 'Owner'))
        );

        return [
            'ok' => true,
            'task' => [
                'id' => $item->id,
                'title' => $item->title,
                'scope' => $item->scope,
                'priority' => $item->priority,
                'assigned_names' => $item->assignee_list,
                'due_at' => $item->effectiveDueAt()->timezone(OpsAuditService::TIMEZONE)->format('d M Y, g:i A') . ' AST',
            ],
            'spoken_summary' => "Created Ops Tracker item #{$item->id}: {$item->title}.",
        ];
    }

    protected function persistOpsActionItem(
        string $title,
        string $assignedTo,
        string $scope,
        string $priority = 'normal',
        int $slaHours = 48,
        ?string $notes = null
    ): OpsActionItem {
        $cleanScope = $this->normalizeScope($scope);
        $cleanPriority = strtolower(trim($priority)) === 'urgent' ? 'urgent' : 'normal';
        $cleanSla = in_array($slaHours, [24, 48, 72, 168], true) ? $slaHours : 48;

        $assigneeNames = array_values(array_filter(array_map('trim', explode(',', $assignedTo))));
        if (empty($assigneeNames)) {
            $assigneeNames = ['Ops Lead'];
        }

        $matchedUserIds = [];
        if (Schema::hasTable('users')) {
            foreach ($assigneeNames as $name) {
                $u = User::where('is_active', true)
                    ->whereRaw('LOWER(name) LIKE ?', ['%' . strtolower($name) . '%'])
                    ->first(['id']);
                if ($u) {
                    $matchedUserIds[] = (int) $u->id;
                }
            }
        }

        $now = now(OpsAuditService::TIMEZONE);

        return OpsActionItem::create([
            'title' => Str::limit(trim($title), 200, ''),
            'notes' => $notes ? Str::limit($notes, 1000) : null,
            'scope' => $cleanScope,
            'priority' => $cleanPriority,
            'assigned_names' => $assigneeNames,
            'assigned_user_ids' => array_values(array_unique($matchedUserIds)),
            'pending_with_name' => implode(', ', $assigneeNames),
            'sla_hours' => $cleanSla,
            'ball_assigned_at' => $now,
            'due_at' => $now->copy()->addHours($cleanSla),
            'week_start_date' => $now->copy()->startOfWeek(Carbon::MONDAY)->toDateString(),
            'is_completed' => false,
        ]);
    }

    protected function normalizeScope(string $raw): string
    {
        $lower = strtolower(trim($raw));
        if (str_contains($lower, 'old airport') || str_contains($lower, 'airport')) {
            return 'Old Airport';
        }
        if (str_contains($lower, 'wakrah')) {
            return 'Al Wakrah';
        }
        if (str_contains($lower, 'ritual') || str_contains($lower, 'pakistan') || str_contains($lower, 'ecom')) {
            return 'Laleen Rituals';
        }
        if (str_contains($lower, 'market') || str_contains($lower, 'ad') || str_contains($lower, 'content') || str_contains($lower, 'offer')) {
            return 'Marketing & Ads';
        }

        return 'CRM & General';
    }

    /**
     * Build a concise, token-efficient digest of the live audit for voice call initialization.
     * Includes Afnan's live 50/50 Dual-Brand Social Media Editor scorecard and excludes retired legacy users.
     *
     * @param  array<string, mixed>  $audit
     * @return array<string, mixed>
     */
    protected function buildConciseVoiceSnapshot(array $audit): array
    {
        $ops = $audit['ops_tracker'] ?? [];
        $leads = $audit['chat_leads'] ?? [];
        $content = $audit['content_and_offers'] ?? [];
        $pipe = $audit['branch_and_kpi_pipeline'] ?? [];

        $rawRoster = $audit['team_roster'] ?? app(EaRosterAndKpiTelemetryService::class)->compactRosterSnapshot();
        $filteredRoster = $this->filterLegacyRosterSnapshot(is_array($rawRoster) ? $rawRoster : []);

        $nowQatar = Carbon::now(OpsAuditService::TIMEZONE);
        $editorScorecard = app(SocialMediaKpiScoreService::class)->buildEditorScorecard($nowQatar->format('Y-m'));
        $salonP = (array) ($editorScorecard['pillars'][ContentCalendarBrand::SALON] ?? []);
        $ritualsP = (array) ($editorScorecard['pillars'][ContentCalendarBrand::RITUALS] ?? []);
        $executiveMemories = app(EaExecutiveMemoryService::class)->compactSnapshotList(
            EaExecutiveMemoryService::DEFAULT_INJECTION_LIMIT,
            $nowQatar
        );

        return [
            'meta' => $audit['meta'] ?? [],
            'team_roster' => $filteredRoster,
            'executive_memories' => $executiveMemories,
            'owner_editor_scorecard' => [
                'owner' => 'Afnan',
                'role' => 'Owner & Social Media Editor (Dual-Brand 50/50)',
                'month' => (string) ($editorScorecard['month_key'] ?? $nowQatar->format('Y-m')),
                'overall_score' => (float) ($editorScorecard['overall_score'] ?? 0.0),
                'grade_band' => (string) data_get($editorScorecard, 'band.label', 'Underperforming'),
                'grade_sublabel' => (string) data_get($editorScorecard, 'band.sublabel', ''),
                'laleen_beauty_salon' => [
                    'weight_pct' => SocialMediaKpiScoreService::EDITOR_WEIGHT_SALON,
                    'scored' => (bool) ($salonP['scored'] ?? false),
                    'execution_pct' => $salonP['pct'] ?? null,
                    'points' => $salonP['points'] ?? null,
                    'on_time_pct' => (float) ($salonP['on_time_pct'] ?? 0.0),
                    'reels_done' => (int) ($salonP['videos_completed'] ?? 0),
                    'reels_due' => (int) ($salonP['videos_due'] ?? 0),
                    'stories_done' => (int) ($salonP['stories_completed'] ?? 0),
                    'stories_due' => (int) ($salonP['stories_due'] ?? 0),
                    'overdue_total' => (int) ($salonP['overdue_total'] ?? 0),
                    'passing' => (bool) ($salonP['passing'] ?? false),
                ],
                'laleen_rituals' => [
                    'weight_pct' => SocialMediaKpiScoreService::EDITOR_WEIGHT_RITUALS,
                    'scored' => (bool) ($ritualsP['scored'] ?? false),
                    'execution_pct' => $ritualsP['pct'] ?? null,
                    'points' => $ritualsP['points'] ?? null,
                    'on_time_pct' => (float) ($ritualsP['on_time_pct'] ?? 0.0),
                    'reels_done' => (int) ($ritualsP['videos_completed'] ?? 0),
                    'reels_due' => (int) ($ritualsP['videos_due'] ?? 0),
                    'stories_done' => (int) ($ritualsP['stories_completed'] ?? 0),
                    'stories_due' => (int) ($ritualsP['stories_due'] ?? 0),
                    'overdue_total' => (int) ($ritualsP['overdue_total'] ?? 0),
                    'passing' => (bool) ($ritualsP['passing'] ?? false),
                ],
            ],
            'ops_tracker' => [
                'open_count' => $ops['open_count'] ?? 0,
                'overdue_count' => $ops['overdue_count'] ?? 0,
                'stalled_24h_count' => $ops['stalled_24h_count'] ?? 0,
                'missing_remarks_count' => $ops['missing_remarks_count'] ?? 0,
                'top_overdue' => array_slice($ops['overdue_items'] ?? [], 0, 5),
            ],
            'chat_leads' => [
                'due_today_count' => $leads['due_today_count'] ?? 0,
                'overdue_count' => $leads['overdue_count'] ?? 0,
                'stalled_24h_count' => $leads['stalled_24h_count'] ?? 0,
                'unassigned_open_leads_count' => $leads['unassigned_open_leads_count'] ?? 0,
                'booked_today_count' => $leads['booked_today_count'] ?? 0,
                'unscheduled_bookings_count' => $leads['unscheduled_bookings_count'] ?? 0,
                'by_agent' => $leads['by_agent'] ?? [],
            ],
            'content_and_offers' => [
                'content_execution' => $content['content_execution'] ?? [],
                'total_overdue_content_items' => $content['total_overdue_content_items'] ?? 0,
                'red_offers_count' => count($content['red_offers'] ?? []),
                'red_offers' => array_slice($content['red_offers'] ?? [], 0, 4),
                'amber_offers_count' => count($content['amber_offers'] ?? []),
                'paid_ads_alignment_flags' => array_slice($content['paid_ads_alignment_flags'] ?? [], 0, 4),
            ],
            'branches_and_ads' => [
                'today_bookings' => $pipe['today_bookings'] ?? [],
                'ad_attribution_14d' => $pipe['ad_attribution_14d'] ?? [],
            ],
        ];
    }

    /**
     * Exclude retired/legacy staff names (`Arbab`, `Sana`, `Sundus`, `Faye`) from active voice roster summaries.
     *
     * @param  array<string, mixed>  $roster
     * @return array<string, mixed>
     */
    protected function filterLegacyRosterSnapshot(array $roster): array
    {
        if (isset($roster['active_team']) && is_array($roster['active_team'])) {
            $roster['active_team'] = array_values(array_filter(
                $roster['active_team'],
                fn (mixed $member): bool => is_array($member) && ! $this->isLegacyRetiredName((string) ($member['name'] ?? ''))
            ));
        }

        if (isset($roster['branch_managers']) && is_array($roster['branch_managers'])) {
            if ($this->isLegacyRetiredName((string) ($roster['branch_managers']['old_airport'] ?? ''))) {
                $roster['branch_managers']['old_airport'] = 'Ahana';
            }
            if ($this->isLegacyRetiredName((string) ($roster['branch_managers']['al_wakrah'] ?? ''))) {
                $roster['branch_managers']['al_wakrah'] = 'Rhea';
            }
        }

        return $roster;
    }

    protected function isLegacyRetiredName(string $name): bool
    {
        $clean = strtolower(trim($name));
        if ($clean === '') {
            return false;
        }

        foreach (self::LEGACY_RETIRED_NAMES as $legacy) {
            if (preg_match('/\b' . preg_quote($legacy, '/') . '\b/i', $clean) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Compute live open, overdue, and MTD completed Ops Tracker task counts for a team member.
     *
     * @param  \Illuminate\Support\Collection<int, OpsActionItem>  $allOps
     * @return array{open: int, overdue: int, completed_mtd: int, open_titles: list<string>}
     */
    protected function computeOpsTaskCountsForName($allOps, string $memberName, Carbon $nowQatar, Carbon $monthStart): array
    {
        $fullLower = strtolower(trim($memberName));
        $firstWord = explode(' ', $fullLower)[0] ?? '';
        $tokens = array_values(array_unique(array_filter([
            $fullLower,
            strlen($firstWord) >= 3 ? $firstWord : null,
        ])));

        if (empty($tokens)) {
            return ['open' => 0, 'overdue' => 0, 'completed_mtd' => 0, 'open_titles' => []];
        }

        $open = 0;
        $overdue = 0;
        $completedMtd = 0;
        $openTitles = [];

        foreach ($allOps as $item) {
            $ownersBlob = strtolower(implode(' ', $item->assignee_list) . ' ' . trim((string) ($item->pending_with_name ?? '')));
            if ($ownersBlob === '') {
                continue;
            }

            $matched = false;
            foreach ($tokens as $tok) {
                if (preg_match('/\b' . preg_quote($tok, '/') . '\b/i', $ownersBlob) === 1) {
                    $matched = true;
                    break;
                }
            }
            if (! $matched) {
                continue;
            }

            if (! $item->is_completed) {
                $open++;
                $isOverdue = $item->effectiveDueAt()->copy()->timezone(OpsAuditService::TIMEZONE)->lte($nowQatar);
                if ($isOverdue) {
                    $overdue++;
                }
                if (count($openTitles) < 5) {
                    $openTitles[] = ($isOverdue ? '[OVERDUE] ' : '') . (string) $item->title;
                }
            } else {
                $closedAt = $item->completed_at ?: $item->updated_at;
                if ($closedAt && Carbon::parse($closedAt)->timezone(OpsAuditService::TIMEZONE)->gte($monthStart)) {
                    $completedMtd++;
                }
            }
        }

        return [
            'open' => $open,
            'overdue' => $overdue,
            'completed_mtd' => $completedMtd,
            'open_titles' => $openTitles,
        ];
    }

    /**
     * Extract compact KPI fields from a StaffKpiScorecardService section while removing raw heavy lists.
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    protected function compactScorecardEntry(array $entry): array
    {
        $keep = [];
        foreach ($entry as $k => $v) {
            if (is_scalar($v) || $v === null) {
                $keep[$k] = $v;
            } elseif (is_array($v) && count($v) <= 8) {
                $allScalar = true;
                foreach ($v as $sub) {
                    if (! is_scalar($sub) && $sub !== null) {
                        $allScalar = false;
                        break;
                    }
                }
                if ($allScalar) {
                    $keep[$k] = $v;
                }
            }
        }

        return $this->scrubSensitiveData($keep);
    }

    /**
     * Recursively strip any sensitive salary, wage, compensation, or PIN keys.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function scrubSensitiveData(array $payload): array
    {
        $clean = [];
        foreach ($payload as $key => $value) {
            if (is_string($key) && in_array(strtolower(trim($key)), self::SENSITIVE_KEYS, true)) {
                continue;
            }
            $clean[$key] = is_array($value) ? $this->scrubSensitiveData($value) : $value;
        }

        return $clean;
    }
}
