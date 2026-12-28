<?php

namespace App\Services\Ea;

use App\Models\AiEaLog;
use App\Models\AiEaVoiceSession;
use App\Models\OpsActionItem;
use App\Models\TelegramConfig;
use App\Models\User;
use App\Services\GeminiEaService;
use App\Services\OpsAuditService;
use App\Services\TelegramBotService;
use App\Support\StaffKpiScorecardService;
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
                'description' => 'Fetch live current-month KPI status and bottleneck flags for key Laleen team members (Ahana, Rhea, Laden, Zoya, Areeba, Sana, Ayan, Afnan, Arbab, Sundus) without any confidential salary or PIN data.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'staff_name' => [
                            'type' => 'string',
                            'description' => 'Optional team member name or role (e.g. Ahana, Rhea, Laden, Zoya, Areeba, Sana, Ayan, Afnan, Arbab, Sundus). Leave empty for all key owners.',
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'name' => 'create_ops_action_item',
                'description' => 'Create a new action item in the Laleen-CRM Ops Tracker. IMPORTANT: Always ask the Owner to verbally confirm the title and assignee FIRST, and only set confirmed_by_owner=true after the Owner explicitly agrees.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'title' => [
                            'type' => 'string',
                            'description' => 'Clear, actionable task title (max 200 characters).',
                        ],
                        'assigned_to' => [
                            'type' => 'string',
                            'description' => 'Owner/staff assignee name (e.g. Ahana, Rhea, Laden, Zoya, Areeba, Sana, Ayan, Arbab, Afnan).',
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
        $conciseSnapshot = $this->buildConciseVoiceSnapshot($auditSnapshot);
        $snapshotJson = json_encode($conciseSnapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return <<<SYS
{$biblePrompt}

IN-CRM CALLING / VOICE DELIVERY RULES (Voice: {$voiceName}):
- Speak naturally with zero markdown, asterisks, bullet symbols, underscores, URLs, or raw JSON keys read aloud. Say "Qatari Riyals" or "QAR" naturally and round long decimals cleanly.
- If Afnan interrupts you mid-sentence, stop immediately and answer the new question directly.
- Call your live tools (`get_live_ops_audit`, `get_branch_pulse`, `get_staff_kpi_status`) whenever Afnan asks for deeper breakdowns or refreshed numbers; if a metric isn't available via your tools, say plainly that you don't have live access to it yet and offer to create an ops task for the responsible staff member instead (never promise ad-hoc post-call Telegram pulls).
- Confirm owner, exact metric/task, and deadline verbally with Afnan before calling `create_ops_action_item` with `confirmed_by_owner=true`.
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

        $session->update([
            'status' => $safeStatus,
            'transcript_json' => $cleanTranscript,
            'summary' => $summaryResult['summary'],
            'action_items_json' => $summaryResult['action_items'],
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
        $now = Carbon::now(OpsAuditService::TIMEZONE);
        $selectedMonth = $now->format('Y-m');
        $monthStart = $now->copy()->startOfMonth()->startOfDay();
        $monthEnd = $now->copy()->endOfMonth()->endOfDay();

        $scorecard = app(StaffKpiScorecardService::class)->buildExecutiveScorecard(
            selectedMonth: $selectedMonth,
            monthStart: $monthStart,
            monthEnd: $monthEnd,
            isCurrentMonth: true
        );

        $audit = $this->auditService->runFullAudit($now);
        $needle = strtolower(trim((string) ($staffName ?? '')));

        $summaryMap = [
            'zoya' => [
                'name' => 'Zoya',
                'role' => 'Chat Agent',
                'kpi' => $this->compactScorecardEntry($scorecard['zoya'] ?? []),
            ],
            'areeba' => [
                'name' => 'Areeba',
                'role' => 'Chat Agent',
                'kpi' => $this->compactScorecardEntry($scorecard['areeba'] ?? []),
            ],
            'laden' => [
                'name' => 'Laden',
                'role' => 'Google Reviews & Marketing Coordinator',
                'kpi' => $this->compactScorecardEntry($scorecard['laden'] ?? []),
            ],
            'ahana' => [
                'name' => 'Ahana',
                'role' => 'Old Airport Branch Manager',
                'kpi' => $this->compactScorecardEntry($scorecard['ahana'] ?? []),
            ],
            'rhea' => [
                'name' => 'Rhea',
                'role' => 'Al Wakrah Branch Manager',
                'kpi' => $this->compactScorecardEntry($scorecard['rhea'] ?? []),
            ],
            'ayan' => [
                'name' => 'Ayan',
                'role' => 'Marketing Specialist / Paid Ads',
                'kpi' => $this->compactScorecardEntry($scorecard['ayan'] ?? []),
            ],
            'arbab' => [
                'name' => 'Arbab',
                'role' => 'Ops Lead',
                'kpi' => $this->compactScorecardEntry($scorecard['arbab'] ?? []),
            ],
            'sundus' => [
                'name' => 'Sundus',
                'role' => 'Admin / Branch Auditor',
                'kpi' => $this->compactScorecardEntry($scorecard['sundus'] ?? []),
            ],
            'sana_afnan_content' => [
                'name' => 'Afnan / Sana (Social Media & Content)',
                'role' => 'Social Media Editor',
                'kpi' => $this->compactScorecardEntry($scorecard['sana'] ?? []),
                'monthly_content_execution' => $audit['content_and_offers']['content_execution'] ?? [],
            ],
        ];

        $matched = $summaryMap;
        if ($needle !== '') {
            $filtered = [];
            foreach ($summaryMap as $key => $row) {
                $hay = strtolower($key . ' ' . $row['name'] . ' ' . $row['role']);
                if (str_contains($hay, $needle)) {
                    $filtered[$key] = $row;
                }
            }
            if (! empty($filtered)) {
                $matched = $filtered;
            }
        }

        return [
            'ok' => true,
            'month' => $selectedMonth,
            'period_label' => $scorecard['period_range_label'] ?? $selectedMonth,
            'staff_kpis' => array_values($matched),
            'lead_queue_by_agent' => $audit['chat_leads']['by_agent'] ?? [],
            'spoken_summary' => 'Loaded current-month KPI status for ' . ($needle !== '' ? $staffName : 'all key team owners') . '.',
        ];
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

        return [
            'meta' => $audit['meta'] ?? [],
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
