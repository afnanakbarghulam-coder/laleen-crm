<?php

namespace App\Services\Ea;

use App\Jobs\FinalizeMeetStreamTranscriptJob;
use App\Models\AiEaLog;
use App\Models\AiEaMeeting;
use App\Models\EaManagementThread;
use App\Models\TelegramConfig;
use App\Services\GeminiEaService;
use App\Services\OpsAuditService;
use App\Services\TelegramBotService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * MeetStream.ai API v1 Google Meet Bot Integration for Laleen AI Chief of Staff.
 *
 * Contract:
 *  - Base URL: `https://api.meetstream.ai/api/v1`
 *  - Auth Header: `Authorization: Token {MEETSTREAM_API_KEY}` (NEVER Bearer)
 *  - Endpoints:
 *      POST /bots/create_bot              (with Idempotency-Key & `meeting_link`)
 *      GET  /bots/{bot_id}/status
 *      GET  /bots/{bot_id}/detail
 *      GET  /transcript/{transcript_id}/get_transcript
 *      GET  /bots/{bot_id}/remove_bot
 *  - Webhook: `POST /api/webhooks/meetstream` verified via HMAC-SHA256 `X-MeetStream-Signature`.
 */
class MeetStreamService
{
    public const DEFAULT_BASE_URL = 'https://api.meetstream.ai/api/v1';

    /** Retry #1 delay after call completion when transcript is empty or HTTP 202 (+30s). */
    public const RETRY_DELAY_ATTEMPT_1_SECONDS = 30;

    /** Retry #2 delay after Attempt 1 (+60s -> +90s total) before finalizing fallback brief. */
    public const RETRY_DELAY_ATTEMPT_2_SECONDS = 60;

    public const MAX_TRANSCRIPT_RETRY_ATTEMPTS = 2;

    public function __construct(
        private readonly GeminiEaService $geminiEa,
        private readonly TelegramBotService $telegram,
        private ?EaPreCallBriefBuilder $preCallBriefBuilder = null
    ) {
    }

    public function preCallBriefBuilder(): EaPreCallBriefBuilder
    {
        return $this->preCallBriefBuilder ??= app(EaPreCallBriefBuilder::class);
    }

    /**
     * Compose a full COO system prompt with the Pre-Call Executive Brief appended,
     * using `MEETSTREAM_BASE_SYSTEM_PROMPT` (or the exact verbatim `CrmOperationalBible::meetStreamSystemPrompt()`).
     */
    public function composeFullSystemPrompt(string $preCallBrief): string
    {
        $base = trim((string) config('services.meetstream.base_system_prompt', ''));
        if ($base === '') {
            $base = app(CrmOperationalBible::class)->meetStreamSystemPrompt();
        }

        return trim($base) . "\n\n" . trim($preCallBrief);
    }

    public function isConfigured(): bool
    {
        return $this->apiKey() !== '';
    }

    public function botName(): string
    {
        return trim((string) config('services.meetstream.bot_name', 'Laleen EA (Chief of Staff)')) ?: 'Laleen EA (Chief of Staff)';
    }

    public function agentConfigId(): string
    {
        return trim((string) config('services.meetstream.agent_config_id', ''));
    }

    public function hasVoiceAgent(): bool
    {
        return $this->agentConfigId() !== '';
    }

    public function baseUrl(): string
    {
        $configured = rtrim(trim((string) config('services.meetstream.base_url', self::DEFAULT_BASE_URL)), '/');

        return $configured !== '' ? $configured : self::DEFAULT_BASE_URL;
    }

    public function webhookUrl(): string
    {
        return rtrim((string) config('app.url', ''), '/') . '/api/webhooks/meetstream';
    }

    protected function apiKey(): string
    {
        return trim((string) config('services.meetstream.api_key', ''));
    }

    protected function webhookSecret(): string
    {
        return trim((string) config('services.meetstream.webhook_secret', ''));
    }

    protected function httpClient()
    {
        $verifySsl = (bool) config('services.meetstream.verify_ssl', true);

        return Http::connectTimeout(5)
            ->timeout(20)
            ->acceptJson()
            ->withHeaders(['Authorization' => 'Token ' . $this->apiKey()])
            ->when(! $verifySsl || app()->environment('local'), fn ($h) => $h->withoutVerifying());
    }

    /**
     * Normalize and validate a Google Meet URL (`https://meet.google.com/...`).
     */
    public static function normalizeGoogleMeetUrl(string $raw): ?string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        if (preg_match('/^meet\.google\.com\//i', $trimmed)) {
            $trimmed = 'https://' . $trimmed;
        }

        $parsed = parse_url($trimmed);
        if (! is_array($parsed)) {
            return null;
        }

        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        $host = strtolower((string) ($parsed['host'] ?? ''));
        $path = trim((string) ($parsed['path'] ?? ''), '/');

        if (! in_array($scheme, ['https', 'http'], true) || $host !== 'meet.google.com' || $path === '') {
            return null;
        }

        return 'https://meet.google.com/' . $path . (! empty($parsed['query']) ? ('?' . $parsed['query']) : '');
    }

    /**
     * Dispatch a MeetStream.ai bot into a Google Meet call via `POST /bots/create_bot`.
     *
     * When `$enableVoiceAgent` is true and `MEETSTREAM_AGENT_CONFIG_ID` is configured:
     *  - Attaches `agent_config_id` for the hosted MeetStream MIA Realtime Voice Agent.
     *  - Compiles a live Pre-Call Executive Brief via `EaPreCallBriefBuilder` and injects it
     *    via MeetStream's official `agent_config_params` (`{{pre_call_brief}}`, `{{meeting_title}}`,
     *    `{{snapshot_time}}`) so it appends cleanly to the MeetStream Model tab prompt without overwriting it.
     *  - Strictly omits `live_audio_required` and `socket_connection_url` (per MeetStream MIA rules).
     *
     * @param  array<string, mixed>  $customAttributes
     * @return array{ok: bool, bot_id: string|null, transcript_id: string|null, status: string, voice_agent_attached: bool, pre_call_brief_injected: bool, pre_call_brief_words: int, error: string|null, raw: array<string, mixed>|null}
     */
    public function dispatchBot(string $meetUrl, string $title, array $customAttributes = [], bool $enableVoiceAgent = false): array
    {
        if (! $this->isConfigured()) {
            return [
                'ok' => false,
                'bot_id' => null,
                'transcript_id' => null,
                'status' => AiEaMeeting::STATUS_FAILED,
                'voice_agent_attached' => false,
                'pre_call_brief_injected' => false,
                'pre_call_brief_words' => 0,
                'error' => 'MEETSTREAM_API_KEY is not configured in server environment.',
                'raw' => null,
            ];
        }

        $idempotencyKey = (string) Str::uuid();
        $payload = [
            'meeting_link' => $meetUrl,
            'bot_name' => $this->botName(),
            'video_required' => false,
            'audio_separate_streams' => true,
            'callback_url' => $this->webhookUrl(),
            'recording_config' => [
                'transcript' => [
                    'provider' => [
                        'meetstream' => [
                            'language' => 'auto',
                            'translate' => false,
                        ],
                    ],
                ],
            ],
            'custom_attributes' => array_merge([
                'title' => $title,
            ], $customAttributes),
        ];

        $agentConfigId = $this->agentConfigId();
        $voiceAgentAttached = false;
        $preCallBriefInjected = false;
        $preCallBriefWords = 0;

        if ($enableVoiceAgent && $agentConfigId !== '') {
            $payload['agent_config_id'] = $agentConfigId;
            // Per MeetStream MIA API contract: never send live_audio_required or socket_connection_url
            // alongside agent_config_id, or the hosted MIA voice agent stays silent.
            unset($payload['live_audio_required'], $payload['socket_connection_url']);
            $voiceAgentAttached = true;

            try {
                $briefBundle = $this->preCallBriefBuilder()->build($title);
                if (! empty($briefBundle['brief'])) {
                    $params = [
                        'pre_call_brief' => $briefBundle['brief'],
                        'meeting_title' => $title,
                        'snapshot_time' => $briefBundle['snapshot_time'],
                    ];
                    if (! empty($briefBundle['monthly_prep_brief'])) {
                        $params['monthly_prep_brief'] = $briefBundle['monthly_prep_brief'];
                    }
                    if (! empty($briefBundle['executive_memories_block'])) {
                        $params['executive_memories'] = $briefBundle['executive_memories_block'];
                    }
                    $payload['agent_config_params'] = $params;
                    $preCallBriefInjected = true;
                    $preCallBriefWords = (int) ($briefBundle['word_count'] ?? 0);
                }
            } catch (Throwable $e) {
                Log::warning('EaPreCallBriefBuilder failed during dispatchBot; continuing without pre-call brief.', [
                    'title' => $title,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        try {
            $resp = $this->httpClient()
                ->withHeaders(['Idempotency-Key' => $idempotencyKey])
                ->post($this->baseUrl() . '/bots/create_bot', $payload);

            // Graceful fallback: if MeetStream rejects `agent_config_params` on HTTP 400/422, retry once without it so dispatch never breaks
            if ($preCallBriefInjected
                && in_array($resp->status(), [400, 422], true)
                && str_contains(strtolower($resp->body()), 'agent_config_params')
            ) {
                Log::warning('MeetStream rejected agent_config_params; retrying create_bot without dynamic params.', [
                    'status' => $resp->status(),
                    'body' => Str::limit($resp->body(), 240),
                ]);
                unset($payload['agent_config_params']);
                $preCallBriefInjected = false;
                $preCallBriefWords = 0;

                $resp = $this->httpClient()
                    ->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
                    ->post($this->baseUrl() . '/bots/create_bot', $payload);
            }

            // Per MeetStream docs: 201 Created, 200 OK, and 507 (idempotency replay) all return the bot payload
            if (! $resp->successful() && $resp->status() !== 507) {
                $err = 'MeetStream dispatch failed (HTTP ' . $resp->status() . '): ' . Str::limit($resp->body(), 240);
                Log::warning('MeetStreamService create_bot failed.', ['status' => $resp->status(), 'title' => $title]);

                return [
                    'ok' => false,
                    'bot_id' => null,
                    'transcript_id' => null,
                    'status' => AiEaMeeting::STATUS_FAILED,
                    'voice_agent_attached' => $voiceAgentAttached,
                    'pre_call_brief_injected' => $preCallBriefInjected,
                    'pre_call_brief_words' => $preCallBriefWords,
                    'error' => $err,
                    'raw' => null,
                ];
            }

            $json = is_array($resp->json()) ? $resp->json() : [];
            $botId = self::stringifyScalar($json['bot_id'] ?? $json['id'] ?? data_get($json, 'data.bot_id'));
            $transcriptId = self::stringifyScalar($json['transcript_id'] ?? data_get($json, 'data.transcript_id') ?? data_get($json, 'data.transcript.id'));

            return [
                'ok' => true,
                'bot_id' => $botId !== '' ? $botId : null,
                'transcript_id' => $transcriptId !== '' ? $transcriptId : null,
                'status' => AiEaMeeting::STATUS_JOINING,
                'voice_agent_attached' => $voiceAgentAttached,
                'pre_call_brief_injected' => $preCallBriefInjected,
                'pre_call_brief_words' => $preCallBriefWords,
                'error' => null,
                'raw' => $json,
            ];
        } catch (Throwable $e) {
            Log::warning('MeetStreamService create_bot exception.', ['error' => $e->getMessage()]);

            return [
                'ok' => false,
                'bot_id' => null,
                'transcript_id' => null,
                'status' => AiEaMeeting::STATUS_FAILED,
                'voice_agent_attached' => $voiceAgentAttached,
                'pre_call_brief_injected' => $preCallBriefInjected,
                'pre_call_brief_words' => $preCallBriefWords,
                'error' => 'MeetStream connection error: ' . $e->getMessage(),
                'raw' => null,
            ];
        }
    }

    /**
     * Dispatch a MeetStream bot for a persisted `AiEaMeeting` record and store `bot_id` + `transcript_id`.
     *
     * @param  array<string, mixed>  $customAttributes
     * @return array{ok: bool, bot_id: string|null, transcript_id: string|null, status: string, voice_agent_attached: bool, error: string|null}
     */
    public function dispatchForMeeting(AiEaMeeting $meeting, array $customAttributes = [], ?bool $enableVoiceAgent = null): array
    {
        $useVoiceAgent = $enableVoiceAgent ?? (bool) $meeting->voice_enabled;

        $res = $this->dispatchBot(
            meetUrl: $meeting->meet_url,
            title: $meeting->title,
            customAttributes: array_merge([
                'crm_meeting_id' => (string) $meeting->id,
                'voice_model' => (string) config('services.gemini.live_model', 'gemini-live-1'),
                'voice_name' => (string) config('services.gemini.live_voice', 'Nika'),
            ], $customAttributes),
            enableVoiceAgent: $useVoiceAgent
        );

        if (! $res['ok']) {
            $meeting->update([
                'provider' => 'meetstream',
                'status' => AiEaMeeting::STATUS_FAILED,
                'error_message' => $res['error'],
            ]);

            return [
                'ok' => false,
                'bot_id' => null,
                'transcript_id' => null,
                'status' => AiEaMeeting::STATUS_FAILED,
                'voice_agent_attached' => false,
                'error' => $res['error'],
            ];
        }

        $meeting->update([
            'provider' => 'meetstream',
            'recall_bot_id' => $res['bot_id'],
            'transcript_id' => $res['transcript_id'],
            'status' => AiEaMeeting::STATUS_JOINING,
            'error_message' => null,
            'started_at' => now(),
        ]);

        $this->geminiEa->recordLog(
            direction: AiEaLog::DIRECTION_OUT,
            channel: AiEaLog::CHANNEL_DM,
            modelUsed: $res['voice_agent_attached'] ? 'meetstream:mia-voice-dispatch' : 'meetstream:bot-dispatch',
            promptSummary: "Dispatched MeetStream bot to {$meeting->title} ({$meeting->meet_url})",
            responseSummary: 'Bot ID: ' . ($res['bot_id'] ?? 'n/a')
                . ' · Transcript ID: ' . ($res['transcript_id'] ?? 'pending')
                . ($res['voice_agent_attached']
                    ? (' · MIA Voice Agent attached' . ($res['pre_call_brief_injected'] ? " (Pre-Call Brief: {$res['pre_call_brief_words']}w)" : ''))
                    : ' · Transcript-only')
        );

        return [
            'ok' => true,
            'bot_id' => $res['bot_id'],
            'transcript_id' => $res['transcript_id'],
            'status' => AiEaMeeting::STATUS_JOINING,
            'voice_agent_attached' => (bool) $res['voice_agent_attached'],
            'pre_call_brief_injected' => (bool) ($res['pre_call_brief_injected'] ?? false),
            'error' => null,
        ];
    }

    /**
     * Poll MeetStream bot status (`GET /bots/{bot_id}/status`).
     *
     * @return array{ok: bool, status: string|null, raw: array<string, mixed>|null, error: string|null}
     */
    public function getBotStatus(string $botId): array
    {
        if (! $this->isConfigured() || trim($botId) === '') {
            return ['ok' => false, 'status' => null, 'raw' => null, 'error' => 'MeetStream API key or bot_id missing.'];
        }

        try {
            $resp = $this->httpClient()->get($this->baseUrl() . '/bots/' . urlencode($botId) . '/status');
            if (! $resp->successful()) {
                return ['ok' => false, 'status' => null, 'raw' => null, 'error' => 'HTTP ' . $resp->status()];
            }

            $json = is_array($resp->json()) ? $resp->json() : [];
            $status = self::stringifyScalar($json['status'] ?? $json['bot_status'] ?? data_get($json, 'data.status'));

            return [
                'ok' => true,
                'status' => $status !== '' ? $status : null,
                'raw' => $json,
                'error' => null,
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'status' => null, 'raw' => null, 'error' => $e->getMessage()];
        }
    }

    /**
     * Fetch full bot details (`GET /bots/{bot_id}/detail`) — discovers `transcript_id`,
     * optional `transcript_url`, and any inline MIA conversation/transcript history.
     *
     * @return array{
     *   ok: bool,
     *   http_status: int|null,
     *   transcript_id: string|null,
     *   transcript_url: string|null,
     *   inline_segments: list<array{speaker: string, text: string, timestamp: string|null}>,
     *   top_level_keys: list<string>,
     *   raw: array<string, mixed>|null,
     *   error: string|null
     * }
     */
    public function getBotDetail(string $botId): array
    {
        if (! $this->isConfigured() || trim($botId) === '') {
            return [
                'ok' => false,
                'http_status' => null,
                'transcript_id' => null,
                'transcript_url' => null,
                'inline_segments' => [],
                'top_level_keys' => [],
                'raw' => null,
                'error' => 'MeetStream API key or bot_id missing.',
            ];
        }

        try {
            $resp = $this->httpClient()->get($this->baseUrl() . '/bots/' . urlencode($botId) . '/detail');
            $json = is_array($resp->json()) ? $resp->json() : [];
            $topKeys = array_values(array_map('strval', array_keys($json)));

            if (! $resp->successful()) {
                return [
                    'ok' => false,
                    'http_status' => $resp->status(),
                    'transcript_id' => null,
                    'transcript_url' => null,
                    'inline_segments' => [],
                    'top_level_keys' => $topKeys,
                    'raw' => null,
                    'error' => 'HTTP ' . $resp->status(),
                ];
            }

            $tid = self::stringifyScalar(
                data_get($json, 'data.transcript_id')
                ?? ($json['transcript_id'] ?? null)
                ?? data_get($json, 'data.transcription_id')
                ?? ($json['transcription_id'] ?? null)
                ?? data_get($json, 'data.transcript.id')
                ?? data_get($json, 'transcript.id')
                ?? data_get($json, 'recording.transcript_id')
                ?? data_get($json, 'data.recording.transcript_id')
                ?? data_get($json, 'transcripts.0.id')
                ?? data_get($json, 'transcripts.0.transcript_id')
                ?? $this->findStringByKeyDeep($json, ['transcript_id', 'transcription_id', 'transcript_uuid'])
            );

            $transcriptUrl = self::stringifyScalar(
                data_get($json, 'data.transcript_url')
                ?? ($json['transcript_url'] ?? null)
                ?? data_get($json, 'recording.transcript_url')
                ?? data_get($json, 'data.recording.transcript_url')
                ?? $this->findStringByKeyDeep($json, ['transcript_url', 'transcript_file_url', 's3_transcript_url', 'presigned_transcript_url'])
            );

            $inlineSegments = $this->extractInlineTranscriptFromPayload($json);

            Log::info('MeetStream getBotDetail response keys.', [
                'bot_id' => $botId,
                'http_status' => $resp->status(),
                'top_level_keys' => $topKeys,
                'transcript_id' => $tid !== '' ? $tid : null,
                'transcript_status' => data_get($json, 'TranscriptStatus') ?? data_get($json, 'transcript_status') ?? data_get($json, 'data.transcript_status'),
                'has_transcript_url' => $transcriptUrl !== '',
                'inline_segments_count' => count($inlineSegments),
            ]);

            return [
                'ok' => true,
                'http_status' => $resp->status(),
                'transcript_id' => $tid !== '' ? $tid : null,
                'transcript_url' => $transcriptUrl !== '' ? $transcriptUrl : null,
                'inline_segments' => $inlineSegments,
                'top_level_keys' => $topKeys,
                'raw' => $json,
                'error' => null,
            ];
        } catch (Throwable $e) {
            Log::warning('MeetStreamService getBotDetail failed.', [
                'bot_id' => $botId,
                'exception' => $e::class,
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return [
                'ok' => false,
                'http_status' => null,
                'transcript_id' => null,
                'transcript_url' => null,
                'inline_segments' => [],
                'top_level_keys' => [],
                'raw' => null,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Fetch diarized transcript by `transcript_id` (`GET /transcript/{transcript_id}/get_transcript`).
     * HTTP `202` means still processing (not an error); HTTP `200` returns normalized turns.
     * Logs the raw JSON keys/shape (no PII/values) on every fetch, and automatically falls back
     * to `?raw=true` when the primary endpoint returns HTTP `200` with 0 parsed lines.
     *
     * @return array{ok: bool, ready: bool, http_status: int|null, top_level_keys: list<string>, response_shape: mixed, segments: list<array{speaker: string, text: string, timestamp: string|null}>, error: string|null}
     */
    public function getTranscript(string $transcriptId, bool $allowRawFallback = true): array
    {
        if (! $this->isConfigured() || trim($transcriptId) === '') {
            return [
                'ok' => false,
                'ready' => false,
                'http_status' => null,
                'top_level_keys' => [],
                'response_shape' => null,
                'segments' => [],
                'error' => 'MeetStream API key or transcript_id missing.',
            ];
        }

        $httpStatus = null;
        $topKeys = [];
        $shape = null;

        try {
            $url = $this->baseUrl() . '/transcript/' . urlencode($transcriptId) . '/get_transcript';
            $resp = $this->httpClient()->get($url);
            $httpStatus = $resp->status();
            $rawJson = $resp->json();
            $topKeys = is_array($rawJson)
                ? (array_is_list($rawJson) ? ['[list:' . count($rawJson) . ']'] : array_values(array_map('strval', array_keys($rawJson))))
                : [gettype($rawJson)];
            $shape = $this->describeJsonShape($rawJson);

            if ($resp->status() === 202) {
                Log::info('MeetStream get_transcript returned HTTP 202 (still processing).', [
                    'transcript_id' => $transcriptId,
                    'http_status' => 202,
                    'top_level_keys' => $topKeys,
                ]);

                return [
                    'ok' => true,
                    'ready' => false,
                    'http_status' => 202,
                    'top_level_keys' => $topKeys,
                    'response_shape' => $shape,
                    'segments' => [],
                    'error' => null,
                ];
            }

            if (! $resp->successful()) {
                Log::info('MeetStream get_transcript non-2xx response.', [
                    'transcript_id' => $transcriptId,
                    'http_status' => $resp->status(),
                    'top_level_keys' => $topKeys,
                    'raw_error_preview' => Str::limit($resp->body(), 600),
                ]);

                return [
                    'ok' => false,
                    'ready' => false,
                    'http_status' => $resp->status(),
                    'top_level_keys' => $topKeys,
                    'response_shape' => $shape,
                    'raw_json' => $rawJson,
                    'segments' => [],
                    'error' => 'HTTP ' . $resp->status(),
                ];
            }

            $segments = $this->normalizeTranscriptPayload($rawJson);

            // If MeetStream returned a pre-signed/download URL wrapper object (`url`, `transcript_url`, `download_url`, `presigned_url`), follow it cleanly
            if (empty($segments) && is_array($rawJson) && ! array_is_list($rawJson)) {
                $downloadUrl = $this->findStringByKeyDeep($rawJson, ['transcript_url', 'download_url', 'presigned_url', 'file_url', 'url']);
                if ($downloadUrl !== null && str_starts_with(strtolower($downloadUrl), 'http')) {
                    $urlSegments = $this->fetchTranscriptFromUrl($downloadUrl);
                    if (! empty($urlSegments)) {
                        $segments = $urlSegments;
                    }
                }
            }

            // Automatic `?raw=true` fallback when default endpoint returns 200 with 0 parsed lines
            if (empty($segments) && $allowRawFallback) {
                try {
                    $rawResp = $this->httpClient()->get($url . '?raw=true');
                    if ($rawResp->successful()) {
                        $rawProviderJson = $rawResp->json();
                        $rawProviderKeys = is_array($rawProviderJson)
                            ? (array_is_list($rawProviderJson) ? ['[list:' . count($rawProviderJson) . ']'] : array_values(array_map('strval', array_keys($rawProviderJson))))
                            : [gettype($rawProviderJson)];
                        $rawSegments = $this->normalizeTranscriptPayload($rawProviderJson);

                        Log::info('MeetStream get_transcript?raw=true fallback checked.', [
                            'transcript_id' => $transcriptId,
                            'http_status' => $rawResp->status(),
                            'top_level_keys' => $rawProviderKeys,
                            'response_shape' => $this->describeJsonShape($rawProviderJson),
                            'parsed_lines' => count($rawSegments),
                        ]);

                        if (! empty($rawSegments)) {
                            $segments = $rawSegments;
                            $topKeys = $rawProviderKeys;
                            $shape = $this->describeJsonShape($rawProviderJson);
                        }
                    }
                } catch (Throwable) {
                    // Ignore fallback network/fake failure cleanly and keep primary response shape
                }
            }

            if (empty($segments)) {
                Log::warning('MeetStream get_transcript returned HTTP 200 with 0 parsed lines.', [
                    'transcript_id' => $transcriptId,
                    'http_status' => $resp->status(),
                    'top_level_keys' => $topKeys,
                    'response_shape' => $shape,
                ]);
            } else {
                Log::info('MeetStream get_transcript parsed transcript lines.', [
                    'transcript_id' => $transcriptId,
                    'http_status' => $resp->status(),
                    'top_level_keys' => $topKeys,
                    'response_shape' => $shape,
                    'parsed_lines' => count($segments),
                ]);
            }

            return [
                'ok' => true,
                'ready' => true,
                'http_status' => $resp->status(),
                'top_level_keys' => $topKeys,
                'response_shape' => $shape,
                'raw_json' => $rawJson,
                'segments' => $segments,
                'error' => null,
            ];
        } catch (Throwable $e) {
            $traceFrames = array_slice(
                array_map(
                    static fn (array $f): string => ($f['file'] ?? '[internal]') . ':' . ($f['line'] ?? 0) . ' ' . ($f['function'] ?? ''),
                    $e->getTrace()
                ),
                0,
                6
            );

            Log::warning('MeetStreamService get_transcript failed.', [
                'transcript_id' => $transcriptId,
                'exception' => $e::class,
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'http_status' => $httpStatus,
                'top_level_keys' => $topKeys,
                'response_shape' => $shape,
                'trace' => $traceFrames,
            ]);

            return [
                'ok' => false,
                'ready' => false,
                'http_status' => $httpStatus,
                'top_level_keys' => $topKeys,
                'response_shape' => $shape,
                'segments' => [],
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Fetch and parse an external signed `transcript_url` if MeetStream returned one on bot detail.
     *
     * @return list<array{speaker: string, text: string, timestamp: string|null}>
     */
    protected function fetchTranscriptFromUrl(string $url): array
    {
        if (trim($url) === '' || ! str_starts_with(strtolower(trim($url)), 'http')) {
            return [];
        }

        try {
            $verifySsl = (bool) config('services.meetstream.verify_ssl', true);
            $resp = Http::connectTimeout(5)
                ->timeout(20)
                ->acceptJson()
                ->when(! $verifySsl || app()->environment('local'), fn ($h) => $h->withoutVerifying())
                ->get($url);

            if (! $resp->successful()) {
                return [];
            }

            return $this->normalizeTranscriptPayload($resp->json());
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Ask a MeetStream bot to leave the live meeting (`GET /bots/{bot_id}/remove_bot`). Data stays preserved.
     *
     * @return array{ok: bool, error: string|null}
     */
    public function removeBot(string $botId): array
    {
        if (! $this->isConfigured() || trim($botId) === '') {
            return ['ok' => false, 'error' => 'MeetStream API key or bot_id missing.'];
        }

        try {
            $resp = $this->httpClient()->get($this->baseUrl() . '/bots/' . urlencode($botId) . '/remove_bot');
            if (! $resp->successful()) {
                return ['ok' => false, 'error' => 'MeetStream remove_bot failed (HTTP ' . $resp->status() . ').'];
            }

            return ['ok' => true, 'error' => null];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Verify HMAC-SHA256 `X-MeetStream-Signature` header against raw request body using constant-time `hash_equals`.
     * Accepts both `sha256=<hex>` (official format) and bare `<hex>` digests.
     */
    public function verifyWebhookSignature(string $rawBody, ?string $signatureHeader): bool
    {
        $secret = $this->webhookSecret();
        if ($secret === '') {
            return true;
        }

        $provided = trim((string) ($signatureHeader ?? ''));
        if ($provided === '') {
            return false;
        }

        $expectedHex = hash_hmac('sha256', $rawBody, $secret);
        $expectedPrefixed = 'sha256=' . $expectedHex;

        return hash_equals($expectedPrefixed, strtolower($provided))
            || hash_equals($expectedHex, strtolower($provided));
    }

    /**
     * Process an incoming MeetStream.ai webhook event (`POST /api/webhooks/meetstream`).
     *
     * Reads event name as `bot_event ?? event`, updates `ai_ea_meetings.status` in real time,
     * ignores unknown events without erroring, and on `transcription.processed`,
     * `bot.transcriptionready`, or `bot.done` fetches the diarized transcript once, generates
     * the executive brief via `GeminiEaService`, and sends it to Owner DM (+ optional HQ topic).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function processWebhook(array $payload): array
    {
        $rawBotEvent = strtolower(self::stringifyScalar($payload['bot_event'] ?? null));
        $rawEvent = strtolower(self::stringifyScalar($payload['event'] ?? null));
        $eventName = $rawBotEvent !== '' ? $rawBotEvent : $rawEvent;

        $botId = self::stringifyScalar(
            $payload['bot_id']
            ?? data_get($payload, 'data.bot_id')
            ?? data_get($payload, 'data.bot.id')
        );
        $transcriptId = self::extractTranscriptId($payload);
        $crmMeetingId = data_get($payload, 'custom_attributes.crm_meeting_id')
            ?? data_get($payload, 'data.custom_attributes.crm_meeting_id')
            ?? ($payload['meeting_id'] ?? null);

        $meeting = null;
        if ($botId !== '') {
            $meeting = AiEaMeeting::where('recall_bot_id', $botId)->orderByDesc('id')->first();
        }
        if (! $meeting && $transcriptId !== '' && Schema::hasColumn('ai_ea_meetings', 'transcript_id')) {
            $meeting = AiEaMeeting::where('transcript_id', $transcriptId)->orderByDesc('id')->first();
        }
        if (! $meeting && $crmMeetingId && is_numeric($crmMeetingId)) {
            $meeting = AiEaMeeting::find((int) $crmMeetingId);
        }

        if (! $meeting) {
            return [
                'ok' => true,
                'ignored' => true,
                'event' => $eventName,
                'reason' => 'No matching meeting found.',
            ];
        }

        // Persist bot_id / transcript_id if newly observed on webhook
        if ($botId !== '' && ! $meeting->recall_bot_id) {
            $meeting->recall_bot_id = $botId;
        }
        if ($transcriptId !== '' && Schema::hasColumn('ai_ea_meetings', 'transcript_id') && empty($meeting->transcript_id)) {
            $meeting->transcript_id = $transcriptId;
        }

        // Capture live/real-time transcript webhook events (`transcript.data`, `transcript.final`, `bot.transcript`)
        if (in_array($eventName, ['transcript.data', 'transcript.final', 'bot.transcript', 'realtime_transcript'], true)) {
            $incomingTurns = $this->extractInlineTranscriptFromPayload($payload);
            if (! empty($incomingTurns)) {
                $existing = is_array($meeting->transcript_json) ? $meeting->transcript_json : [];
                $merged = $this->appendTranscriptTurns($existing, $incomingTurns);
                $meeting->transcript_json = $merged;
                $meeting->save();
            } elseif ($meeting->isDirty()) {
                $meeting->save();
            }

            return [
                'ok' => true,
                'event' => $eventName,
                'meeting_id' => $meeting->id,
                'status' => $meeting->status,
                'appended_turns' => count($incomingTurns),
                'transcript_turns' => count(is_array($meeting->transcript_json) ? $meeting->transcript_json : []),
            ];
        }

        $mappedStatus = $this->mapEventToStatus($eventName);
        if ($mappedStatus === null) {
            if ($meeting->isDirty()) {
                $meeting->save();
            }

            return [
                'ok' => true,
                'ignored' => true,
                'event' => $eventName,
                'meeting_id' => $meeting->id,
                'status' => $meeting->status,
            ];
        }

        // Never downgrade a finalized `done` meeting back to `processing` on late `bot.stopped`
        if (! ($meeting->status === AiEaMeeting::STATUS_DONE && $mappedStatus === AiEaMeeting::STATUS_PROCESSING)) {
            $meeting->status = $mappedStatus;
        }

        if ($mappedStatus === AiEaMeeting::STATUS_IN_CALL && ! $meeting->started_at) {
            $meeting->started_at = now();
        }
        if ($mappedStatus === AiEaMeeting::STATUS_FAILED) {
            $rawError = $payload['error']
                ?? $payload['reason']
                ?? data_get($payload, 'data.error');
            $errorText = self::extractSafeText($rawError);
            $meeting->error_message = $errorText !== '' ? $errorText : "MeetStream event: {$eventName}";
            $meeting->ended_at = now();
        }

        $meeting->save();

        // Trigger post-meeting transcript fetch + Gemini brief + Owner DM safely without premature empty briefs
        $isTranscriptionEvent = in_array($eventName, ['transcription.processed', 'bot.transcriptionready'], true);
        $isBotDoneEvent = $eventName === 'bot.done';
        $isTerminalReady = $isTranscriptionEvent || $isBotDoneEvent;

        $existingTranscript = is_array($meeting->transcript_json) ? $meeting->transcript_json : [];
        $hasPriorEmptySummary = ! empty($meeting->summary) && empty($existingTranscript);
        $shouldAttemptSummary = $isTerminalReady && (
            empty($meeting->summary)
            || ($isTranscriptionEvent && $hasPriorEmptySummary)
        );

        $summarized = false;
        $ownerNotified = false;
        $createdTasksCount = 0;

        if ($shouldAttemptSummary) {
            $meeting->update(['ended_at' => $meeting->ended_at ?: now()]);

            $resolved = $this->collectBestAvailableTranscript($meeting, $transcriptId, $payload);
            $transcript = $resolved['segments'];

            if (! empty($transcript)) {
                $meeting->update(['transcript_json' => $transcript]);
            }

            // NEVER immediately send a premature "no recorded transcript lines" brief on ANY
            // webhook (`bot.done`, `transcription.processed`, or `bot.transcriptionready`).
            // Schedule retry/backoff (+30s, then +90s total) first so MeetStream finishes processing.
            if (empty($transcript)) {
                if (! $hasPriorEmptySummary) {
                    $this->scheduleDelayedTranscriptFallback($meeting, attempt: 1);
                }

                return [
                    'ok' => true,
                    'meeting_id' => $meeting->id,
                    'event' => $eventName,
                    'status' => $meeting->status,
                    'transcript_ready' => false,
                    'transcript_turns' => 0,
                    'retry_scheduled' => ! $hasPriorEmptySummary,
                    'retry_in_seconds' => ! $hasPriorEmptySummary ? self::RETRY_DELAY_ATTEMPT_1_SECONDS : null,
                    'summarized' => false,
                    'owner_notified' => false,
                    'created_ops_tasks' => 0,
                ];
            }

            $finalized = $this->generateAndDeliverMeetingBrief(
                meeting: $meeting,
                transcript: $transcript,
                forceRedeliver: $hasPriorEmptySummary
            );

            $summarized = $finalized['summarized'];
            $ownerNotified = $finalized['owner_notified'];
            $createdTasksCount = $finalized['created_ops_tasks'];
        }

        return [
            'ok' => true,
            'meeting_id' => $meeting->id,
            'event' => $eventName,
            'status' => $meeting->status,
            'transcript_turns' => count(is_array($meeting->fresh()?->transcript_json) ? $meeting->fresh()->transcript_json : []),
            'summarized' => $summarized,
            'owner_notified' => $ownerNotified,
            'created_ops_tasks' => $createdTasksCount,
        ];
    }

    /**
     * Collect the best available transcript for a meeting using:
     *  1. `GET /transcript/{transcript_id}/get_transcript` (with automatic `?raw=true` fallback)
     *  2. `GET /bots/{bot_id}/detail` (discovers `transcript_id`, inline MIA conversation, or `transcript_url`)
     *  3. Inline webhook payload (`transcript`, `data.transcript`, `data.conversation`, `data.messages`)
     *  4. Previously captured live `transcript.data` turns on `$meeting->transcript_json`
     *
     * @param  array<string, mixed>  $webhookPayload
     * @return array{segments: list<array{speaker: string, text: string, timestamp: string|null}>, transcript_id: string|null, still_processing: bool}
     */
    protected function collectBestAvailableTranscript(
        AiEaMeeting $meeting,
        string $webhookTranscriptId = '',
        array $webhookPayload = []
    ): array {
        $existing = is_array($meeting->transcript_json) ? $meeting->transcript_json : [];
        $resolvedTranscriptId = trim((string) ($meeting->transcript_id ?: $webhookTranscriptId));
        $detail = null;
        $stillProcessing = false;
        $segments = [];

        if ($resolvedTranscriptId === '' && $meeting->recall_bot_id) {
            $detail = $this->getBotDetail($meeting->recall_bot_id);
            if (! empty($detail['transcript_id'])) {
                $resolvedTranscriptId = trim((string) $detail['transcript_id']);
            }
        }

        if ($resolvedTranscriptId !== '' && Schema::hasColumn('ai_ea_meetings', 'transcript_id') && empty($meeting->transcript_id)) {
            $meeting->update(['transcript_id' => $resolvedTranscriptId]);
        }

        // 1. Primary: MeetStream Transcript API (with automatic `?raw=true` fallback if 200 & 0 lines)
        if ($resolvedTranscriptId !== '') {
            $txRes = $this->getTranscript($resolvedTranscriptId);
            if ($txRes['ok'] && $txRes['ready'] && ! empty($txRes['segments'])) {
                $segments = $txRes['segments'];
            } elseif ($txRes['ok'] && ! $txRes['ready']) {
                $stillProcessing = true;
            }
        }

        // 2. Fallback: Check `GET /bots/{bot_id}/detail` for newly populated `transcript_id`, `transcript_url`, or inline MIA conversation
        if (empty($segments) && $meeting->recall_bot_id && $detail === null && ! $stillProcessing) {
            $detail = $this->getBotDetail($meeting->recall_bot_id);
            $detailTid = trim((string) ($detail['transcript_id'] ?? ''));
            if ($detailTid !== '' && $detailTid !== $resolvedTranscriptId) {
                $resolvedTranscriptId = $detailTid;
                if (Schema::hasColumn('ai_ea_meetings', 'transcript_id')) {
                    $meeting->update(['transcript_id' => $resolvedTranscriptId]);
                }
                $txRes2 = $this->getTranscript($resolvedTranscriptId);
                if ($txRes2['ok'] && $txRes2['ready'] && ! empty($txRes2['segments'])) {
                    $segments = $txRes2['segments'];
                } elseif ($txRes2['ok'] && ! $txRes2['ready']) {
                    $stillProcessing = true;
                }
            }
        }

        if (empty($segments) && is_array($detail)) {
            if (! empty($detail['inline_segments'])) {
                $segments = $detail['inline_segments'];
            } elseif (! empty($detail['transcript_url'])) {
                $segments = $this->fetchTranscriptFromUrl((string) $detail['transcript_url']);
            }
        }

        // 3. Fallback: Inline transcript/conversation inside the webhook payload itself
        if (empty($segments) && ! empty($webhookPayload)) {
            $segments = $this->extractInlineTranscriptFromPayload($webhookPayload);
        }

        // 4. Fallback: Previously accumulated live `transcript.data` turns
        if (empty($segments) && ! empty($existing)) {
            $segments = $existing;
        }

        return [
            'segments' => $segments,
            'transcript_id' => $resolvedTranscriptId !== '' ? $resolvedTranscriptId : null,
            'still_processing' => $stillProcessing,
        ];
    }

    /**
     * Extract `transcript_id` from any MeetStream webhook payload shape
     * (`data.transcript_id ?? transcript_id ?? data.transcript.id ?? transcript.id`).
     *
     * @param  array<string, mixed>  $payload
     */
    public static function extractTranscriptId(array $payload): string
    {
        return self::stringifyScalar(
            data_get($payload, 'data.transcript_id')
            ?? ($payload['transcript_id'] ?? null)
            ?? data_get($payload, 'data.transcription_id')
            ?? ($payload['transcription_id'] ?? null)
            ?? data_get($payload, 'data.transcript.id')
            ?? data_get($payload, 'transcript.id')
        );
    }

    /**
     * Resolve `transcript_id` from meeting record, webhook payload, or `GET /bots/{bot_id}/detail` fallback,
     * persisting it onto `$meeting->transcript_id` whenever discovered.
     */
    protected function resolveTranscriptIdForMeeting(AiEaMeeting $meeting, string $webhookTranscriptId = ''): ?string
    {
        $resolved = trim((string) ($meeting->transcript_id ?: $webhookTranscriptId));

        if ($resolved === '' && $meeting->recall_bot_id) {
            $detail = $this->getBotDetail($meeting->recall_bot_id);
            if (! empty($detail['transcript_id'])) {
                $resolved = trim((string) $detail['transcript_id']);
            }
        }

        if ($resolved !== '' && Schema::hasColumn('ai_ea_meetings', 'transcript_id') && empty($meeting->transcript_id)) {
            $meeting->update(['transcript_id' => $resolved]);
        }

        return $resolved !== '' ? $resolved : null;
    }

    /**
     * Retry/backoff handler run by `FinalizeMeetStreamTranscriptJob`:
     *  - Attempt 1 (+30s): retries transcript fetch; if still empty, schedules Attempt 2 (+60s -> +90s total) WITHOUT sending an empty brief.
     *  - Attempt 2 (+90s total): final retry; sends real brief if lines exist, or honest fallback brief only after both retries finish empty.
     * No-ops cleanly if a webhook already finalized the meeting with real transcript lines.
     *
     * @return array{ok: bool, skipped: bool, retry_scheduled: bool, summarized: bool, owner_notified: bool, created_ops_tasks: int}
     */
    public function finalizePendingMeetingTranscript(int $meetingId, int $attempt = 1): array
    {
        $meeting = AiEaMeeting::find($meetingId);
        if (! $meeting) {
            return ['ok' => true, 'skipped' => true, 'retry_scheduled' => false, 'summarized' => false, 'owner_notified' => false, 'created_ops_tasks' => 0];
        }

        $existingTranscript = is_array($meeting->transcript_json) ? $meeting->transcript_json : [];
        if (! empty($meeting->summary) && ! empty($existingTranscript)) {
            return ['ok' => true, 'skipped' => true, 'retry_scheduled' => false, 'summarized' => false, 'owner_notified' => false, 'created_ops_tasks' => 0];
        }

        $collected = $this->collectBestAvailableTranscript($meeting);
        $transcript = $collected['segments'];

        if (! empty($transcript)) {
            $meeting->update(['transcript_json' => $transcript]);
        }

        // If STILL empty on Attempt 1 (+30s), schedule Attempt 2 (+60s -> +90s total) before ever sending an empty brief
        if (empty($transcript) && $attempt < self::MAX_TRANSCRIPT_RETRY_ATTEMPTS) {
            $this->scheduleDelayedTranscriptFallback($meeting, $attempt + 1);

            return [
                'ok' => true,
                'skipped' => true,
                'retry_scheduled' => true,
                'summarized' => false,
                'owner_notified' => false,
                'created_ops_tasks' => 0,
            ];
        }

        if (empty($transcript) && ! empty($meeting->summary)) {
            return ['ok' => true, 'skipped' => true, 'retry_scheduled' => false, 'summarized' => false, 'owner_notified' => false, 'created_ops_tasks' => 0];
        }

        $res = $this->generateAndDeliverMeetingBrief(
            meeting: $meeting,
            transcript: $transcript,
            forceRedeliver: ! empty($meeting->summary) && ! empty($transcript)
        );

        return array_merge(['ok' => true, 'skipped' => false, 'retry_scheduled' => false], $res);
    }

    /**
     * Dispatch the delayed retry/backoff job (+30s for Attempt 1, +60s for Attempt 2 -> +90s total)
     * when an async queue connection is active (never executes synchronously inline during a webhook
     * when `QUEUE_CONNECTION=sync`).
     */
    protected function scheduleDelayedTranscriptFallback(AiEaMeeting $meeting, int $attempt = 1): void
    {
        $queueDriver = (string) config('queue.default', 'sync');
        $isFakeQueue = app()->bound('queue') && app('queue') instanceof \Illuminate\Support\Testing\Fakes\QueueFake;

        if ($queueDriver === 'sync' && ! $isFakeQueue) {
            return;
        }

        $delaySeconds = $attempt <= 1
            ? self::RETRY_DELAY_ATTEMPT_1_SECONDS
            : self::RETRY_DELAY_ATTEMPT_2_SECONDS;

        try {
            FinalizeMeetStreamTranscriptJob::dispatch($meeting->id, $attempt)
                ->delay(now()->addSeconds($delaySeconds));
        } catch (Throwable $e) {
            Log::warning('Could not schedule MeetStream delayed transcript fallback job.', [
                'meeting_id' => $meeting->id,
                'attempt' => $attempt,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Generate the Gemini Executive Meeting Brief, save summary/action items, optionally create Ops tasks,
     * and deliver to Owner DM (+ optional HQ topic).
     *
     * @param  list<array{speaker: string, text: string, timestamp: string|null}>  $transcript
     * @return array{summarized: bool, owner_notified: bool, created_ops_tasks: int}
     */
    protected function generateAndDeliverMeetingBrief(AiEaMeeting $meeting, array $transcript, bool $forceRedeliver = false): array
    {
        $summaryRes = $this->geminiEa->generateCallOrMeetingSummary(
            kind: 'meeting',
            title: $meeting->title,
            transcript: $transcript,
            channel: AiEaLog::CHANNEL_DM
        );

        $meeting->update([
            'status' => AiEaMeeting::STATUS_DONE,
            'summary' => $summaryRes['summary'],
            'action_items_json' => $summaryRes['action_items'],
            'ended_at' => $meeting->ended_at ?: now(),
        ]);

        $createdTasksCount = 0;
        if ($meeting->auto_create_ops_tasks && ! empty($summaryRes['action_items'])) {
            $opsRes = $this->createOpsTasksFromMeeting($meeting->fresh());
            $createdTasksCount = $opsRes['created_count'];
        }

        $tgRes = $this->sendSummaryToTelegram($meeting->fresh(), force: $forceRedeliver);

        return [
            'summarized' => true,
            'owner_notified' => $tgRes['owner_sent'],
            'created_ops_tasks' => $createdTasksCount,
        ];
    }

    /**
     * Manual/CLI sync for a specific MeetStream meeting (`php artisan ea:sync-meetstream-transcript`).
     * Fetches `getBotDetail()` + `getTranscript()`, exposes HTTP statuses and top-level JSON keys,
     * and generates/delivers the real Gemini Executive Brief + Owner DM whenever lines exist.
     *
     * @return array{
     *   meeting_id: int,
     *   bot_id: string|null,
     *   transcript_id: string|null,
     *   detail: array<string, mixed>|null,
     *   transcript: array<string, mixed>|null,
     *   parsed_lines: int,
     *   summarized: bool,
     *   owner_notified: bool,
     *   created_ops_tasks: int
     * }
     */
    public function syncMeetingTranscriptNow(AiEaMeeting $meeting, bool $forceSend = false): array
    {
        $botId = $meeting->botId();
        $detail = null;

        if ($botId) {
            $detail = $this->getBotDetail($botId);
            if (! empty($detail['transcript_id']) && Schema::hasColumn('ai_ea_meetings', 'transcript_id') && empty($meeting->transcript_id)) {
                $meeting->update(['transcript_id' => $detail['transcript_id']]);
            }
        }

        $transcriptId = trim((string) ($meeting->transcript_id ?: ($detail['transcript_id'] ?? '')));
        $txRes = null;
        $segments = [];

        if ($transcriptId !== '') {
            $txRes = $this->getTranscript($transcriptId);
            if ($txRes['ok'] && $txRes['ready'] && ! empty($txRes['segments'])) {
                $segments = $txRes['segments'];
            }
        }

        if (empty($segments) && is_array($detail)) {
            if (! empty($detail['inline_segments'])) {
                $segments = $detail['inline_segments'];
            } elseif (! empty($detail['transcript_url'])) {
                $segments = $this->fetchTranscriptFromUrl((string) $detail['transcript_url']);
            }
        }

        if (! empty($segments)) {
            $meeting->update(['transcript_json' => $segments]);
        }

        $summarized = false;
        $ownerNotified = false;
        $createdOpsTasks = 0;

        if (! empty($segments)) {
            $existingHadNoTranscript = empty($meeting->getOriginal('transcript_json'));
            $finalized = $this->generateAndDeliverMeetingBrief(
                meeting: $meeting->fresh(),
                transcript: $segments,
                forceRedeliver: $forceSend || $existingHadNoTranscript
            );
            $summarized = $finalized['summarized'];
            $ownerNotified = $finalized['owner_notified'];
            $createdOpsTasks = $finalized['created_ops_tasks'];
        }

        return [
            'meeting_id' => (int) $meeting->id,
            'bot_id' => $botId,
            'transcript_id' => $transcriptId !== '' ? $transcriptId : null,
            'detail' => $detail,
            'transcript' => $txRes,
            'parsed_lines' => count($segments),
            'summarized' => $summarized,
            'owner_notified' => $ownerNotified,
            'created_ops_tasks' => $createdOpsTasks,
        ];
    }

    /**
     * Route a meeting's extracted action items directly into the CRM EA Management Inbox
     * (`ea_management_threads`, idempotent per item — legacy Ops Tracker retired).
     *
     * @return array{ok: bool, created_count: int, task_ids: list<int>, thread_ids: list<int>}
     */
    public function createOpsTasksFromMeeting(AiEaMeeting $meeting): array
    {
        $items = is_array($meeting->action_items_json) ? $meeting->action_items_json : [];
        if (empty($items) || ! Schema::hasTable('ea_management_threads')) {
            return ['ok' => true, 'created_count' => 0, 'task_ids' => [], 'thread_ids' => []];
        }

        $creator = app(EaManagementThreadCreator::class);
        $createdIds = [];

        foreach ($items as $idx => $item) {
            if (! is_array($item) || ! empty($item['ea_thread_id']) || ! empty($item['ops_task_id'])) {
                continue;
            }
            $title = trim((string) ($item['title'] ?? ''));
            $owner = trim((string) ($item['owner'] ?? ''));
            if ($title === '' || $owner === '') {
                continue;
            }

            $priority = strtolower(trim((string) ($item['priority'] ?? 'normal'))) === 'urgent'
                ? EaManagementThread::PRIORITY_HIGH
                : EaManagementThread::PRIORITY_NORMAL;

            $res = $creator->create(
                staffName: $owner,
                title: $title,
                directive: "Action item extracted from Google Meet \"{$meeting->title}\" (Meeting #{$meeting->id}): {$title}.",
                deadlineRaw: trim((string) ($item['deadline'] ?? '48h')) ?: '48h',
                categoryRaw: EaManagementThread::CATEGORY_OPS_TASK,
                priorityRaw: $priority,
                sourceLabel: "Google Meet \"{$meeting->title}\"",
                modelUsed: 'meetstream:post-meeting-ea-inbox'
            );

            if (! empty($res['ok']) && ! empty($res['thread_id'])) {
                $tid = (int) $res['thread_id'];
                $items[$idx]['ea_thread_id'] = $tid;
                $items[$idx]['ops_task_id'] = $tid;
                $createdIds[] = $tid;
            }
        }

        if (! empty($createdIds)) {
            $meeting->update(['action_items_json' => $items]);
        }

        return [
            'ok' => true,
            'created_count' => count($createdIds),
            'task_ids' => $createdIds,
            'thread_ids' => $createdIds,
        ];
    }

    /**
     * Send meeting summary & action items to Owner DM (and optional HQ Topic).
     *
     * @return array{ok: bool, owner_sent: bool, topic_sent: bool, error: string|null}
     */
    public function sendSummaryToTelegram(AiEaMeeting $meeting, bool $force = false): array
    {
        $config = TelegramConfig::current();
        if (! $config->bot_enabled) {
            return ['ok' => false, 'owner_sent' => false, 'topic_sent' => false, 'error' => '@Laleen_bot is paused.'];
        }

        if (! $force && $meeting->summary_sent_to_owner_at !== null) {
            return ['ok' => true, 'owner_sent' => false, 'topic_sent' => false, 'error' => null];
        }

        $summary = trim((string) ($meeting->summary ?? ''));
        if ($summary === '') {
            return ['ok' => false, 'owner_sent' => false, 'topic_sent' => false, 'error' => 'Meeting has no summary yet.'];
        }

        $metaLine = 'Meet: ' . $meeting->meet_url . ' · Status: ' . $meeting->statusLabel();
        $html = $this->geminiEa->formatSummaryForTelegramHtml(
            kind: 'meeting',
            title: $meeting->title,
            summary: $summary,
            actionItems: is_array($meeting->action_items_json) ? $meeting->action_items_json : [],
            metaLine: $metaLine,
            transcript: is_array($meeting->transcript_json) ? $meeting->transcript_json : []
        );

        $ownerSent = false;
        $topicSent = false;
        $error = null;

        if ($config->owner_chat_id) {
            $res = $this->telegram->sendMessage($config->owner_chat_id, $html);
            $ownerSent = $res['ok'];
            $error = $res['error'];
            if ($ownerSent) {
                $meeting->update(['summary_sent_to_owner_at' => now()]);
            }
        } else {
            $error = 'Owner Chat ID is not bound yet.';
        }

        if ($meeting->target_topic_key && $config->hq_group_id) {
            $threadId = $config->topicThreadId($meeting->target_topic_key);
            if ($threadId !== null) {
                $tRes = $this->telegram->sendMessage($config->hq_group_id, $html, $threadId);
                $topicSent = $tRes['ok'];
            }
        }

        return [
            'ok' => $ownerSent || $topicSent,
            'owner_sent' => $ownerSent,
            'topic_sent' => $topicSent,
            'error' => $error,
        ];
    }

    protected function mapEventToStatus(string $eventName): ?string
    {
        return match ($eventName) {
            'bot.scheduled' => AiEaMeeting::STATUS_SCHEDULED,
            'bot.joining', 'bot.in_waiting_room' => AiEaMeeting::STATUS_JOINING,
            'bot.inmeeting', 'bot.recording' => AiEaMeeting::STATUS_IN_CALL,
            'bot.stopped' => AiEaMeeting::STATUS_PROCESSING,
            'transcription.processed', 'bot.transcriptionready', 'bot.done' => AiEaMeeting::STATUS_DONE,
            'bot.denied', 'bot.failed', 'bot.kicked', 'bot.notallowed' => AiEaMeeting::STATUS_FAILED,
            default => null,
        };
    }

    /**
     * Normalize MeetStream & MIA Realtime Agent transcript payloads into `{speaker, text, timestamp}` turns.
     * Supports:
     *  - `GetTranscriptionV2Schema`: `[{speaker, transcript, start_time, words:[{punctuated_word, word, text}]}]`
     *  - `GetTranscriptionSchema`: `[{speaker: 0|string, transcript, words:[...]}]`
     *  - Participant-keyed: `[{participant: {name}, words: [{text|word|punctuated_word}]}]`
     *  - MIA Realtime Agent chat history: `conversation` / `messages` / `chat_history` (`{role, content|text|message}`)
     *  - Deepgram / Raw provider (`?raw=true`): `results.channels[].alternatives[].paragraphs|words|transcript` & `results.utterances`
     *  - Speaker-keyed associative map: `{"Speaker A": [{transcript, start_time}], ...}`
     *  - Single live utterance object (`transcript.data` webhook)
     *
     * @param  mixed  $raw
     * @return list<array{speaker: string, text: string, timestamp: string|null}>
     */
    public function normalizeTranscriptPayload(mixed $raw): array
    {
        if (! is_array($raw) || empty($raw)) {
            return [];
        }

        // Deepgram / Raw provider format (`results.utterances` or `results.channels[].alternatives[]`)
        if (isset($raw['results']) && is_array($raw['results']) && ! array_is_list($raw['results'])) {
            $deepgramTurns = $this->parseDeepgramRawResults($raw['results']);
            if (! empty($deepgramTurns)) {
                return $deepgramTurns;
            }
        }

        // Single utterance object (e.g. live `transcript.data` webhook payload)
        if (! array_is_list($raw) && $this->looksLikeSingleTurn($raw)) {
            $single = $this->parseSingleTurn($raw);

            return $single !== null ? [$single] : [];
        }

        // Unwrap up to 3 layers of envelope keys (`data`, `transcript`, `conversation`, `messages`, `utterances`, `segments`, etc.)
        $list = $raw;
        for ($depth = 0; $depth < 3; $depth++) {
            if (! is_array($list) || array_is_list($list)) {
                break;
            }
            if (isset($list['results']) && is_array($list['results']) && ! array_is_list($list['results'])) {
                $deepgramTurns = $this->parseDeepgramRawResults($list['results']);
                if (! empty($deepgramTurns)) {
                    return $deepgramTurns;
                }
            }
            if ($this->looksLikeSingleTurn($list)) {
                $single = $this->parseSingleTurn($list);

                return $single !== null ? [$single] : [];
            }

            $unwrapped = false;
            foreach ([
                'transcript',
                'segments',
                'utterances',
                'conversation',
                'messages',
                'chat_history',
                'history',
                'agent_transcript',
                'monologues',
                'results',
                'items',
                'captions',
                'lines',
                'data',
            ] as $wrapper) {
                if (isset($list[$wrapper]) && is_array($list[$wrapper])) {
                    $list = $list[$wrapper];
                    $unwrapped = true;
                    break;
                }
            }
            if (! $unwrapped) {
                break;
            }
        }

        if (! is_array($list)) {
            return [];
        }

        // Speaker-keyed associative map: `{"Afnan": [{transcript, start_time}], "Laleen EA": [...]}`
        if (! array_is_list($list)) {
            $speakerMapped = [];
            foreach ($list as $speakerKey => $entries) {
                if (! is_array($entries) || ! array_is_list($entries)) {
                    continue;
                }
                foreach ($entries as $entry) {
                    if (! is_array($entry)) {
                        continue;
                    }
                    if (! isset($entry['speaker']) && ! isset($entry['participant'])) {
                        $entry['speaker'] = (string) $speakerKey;
                    }
                    $parsed = $this->parseSingleTurn($entry);
                    if ($parsed !== null) {
                        $speakerMapped[] = $parsed;
                    }
                }
            }
            if (! empty($speakerMapped)) {
                usort($speakerMapped, static fn ($a, $b) => ((float) ($a['timestamp'] ?? 0)) <=> ((float) ($b['timestamp'] ?? 0)));

                return $speakerMapped;
            }

            return [];
        }

        $out = [];
        foreach ($list as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $parsed = $this->parseSingleTurn($entry);
            if ($parsed !== null) {
                $out[] = $parsed;
            }
        }

        return $out;
    }

    /**
     * Extract any inline transcript/conversation array from a webhook or bot-detail payload.
     *
     * @param  array<string, mixed>  $payload
     * @return list<array{speaker: string, text: string, timestamp: string|null}>
     */
    protected function extractInlineTranscriptFromPayload(array $payload): array
    {
        $candidates = [
            $payload['transcript'] ?? null,
            data_get($payload, 'data.transcript'),
            $payload['conversation'] ?? null,
            data_get($payload, 'data.conversation'),
            $payload['messages'] ?? null,
            data_get($payload, 'data.messages'),
            $payload['agent_transcript'] ?? null,
            data_get($payload, 'data.agent_transcript'),
            $payload['chat_history'] ?? null,
            data_get($payload, 'data.chat_history'),
            $payload['data'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (! is_array($candidate) || empty($candidate)) {
                continue;
            }
            $parsed = $this->normalizeTranscriptPayload($candidate);
            if (! empty($parsed)) {
                return $parsed;
            }
        }

        return [];
    }

    /**
     * Append incoming live transcript turns while deduplicating identical consecutive entries.
     *
     * @param  list<array{speaker: string, text: string, timestamp: string|null}>  $existing
     * @param  list<array{speaker: string, text: string, timestamp: string|null}>  $incoming
     * @return list<array{speaker: string, text: string, timestamp: string|null}>
     */
    protected function appendTranscriptTurns(array $existing, array $incoming): array
    {
        $out = $existing;
        foreach ($incoming as $turn) {
            $last = ! empty($out) ? $out[count($out) - 1] : null;
            if (is_array($last)
                && ($last['speaker'] ?? '') === ($turn['speaker'] ?? '')
                && ($last['text'] ?? '') === ($turn['text'] ?? '')
            ) {
                continue;
            }
            $out[] = $turn;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    protected function looksLikeSingleTurn(array $entry): bool
    {
        return isset($entry['transcript']) && is_string($entry['transcript'])
            || isset($entry['text']) && is_string($entry['text'])
            || isset($entry['utterance']) && is_string($entry['utterance'])
            || (isset($entry['role']) && (isset($entry['content']) || isset($entry['message'])))
            || (isset($entry['words']) && is_array($entry['words']));
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array{speaker: string, text: string, timestamp: string|null}|null
     */
    protected function parseSingleTurn(array $entry): ?array
    {
        $rawSpeaker = data_get($entry, 'participant.name')
            ?? ($entry['participant'] ?? null)
            ?? ($entry['speaker'] ?? $entry['speaker_name'] ?? $entry['speaker_label'] ?? $entry['participant_name'] ?? $entry['role'] ?? null);

        $speaker = self::extractSafeSpeaker($rawSpeaker);

        $rawText = $entry['transcript']
            ?? $entry['text']
            ?? $entry['utterance']
            ?? $entry['content']
            ?? $entry['message']
            ?? $entry['sentence']
            ?? null;

        $text = self::extractSafeText($rawText);

        if ($text === '' && is_array($entry['words'] ?? null)) {
            $words = array_map(
                static fn ($w) => is_array($w)
                    ? self::extractSafeText($w['punctuated_word'] ?? $w['text'] ?? $w['word'] ?? $w['value'] ?? null)
                    : self::stringifyScalar($w),
                $entry['words']
            );
            $text = trim(implode(' ', array_filter($words, static fn (string $v): bool => $v !== '')));
        }

        if ($text === '' && is_array($entry['elements'] ?? null)) {
            $words = array_map(
                static fn ($w) => is_array($w)
                    ? self::extractSafeText($w['value'] ?? $w['text'] ?? $w['word'] ?? null)
                    : self::stringifyScalar($w),
                $entry['elements']
            );
            $text = trim(implode(' ', array_filter($words, static fn (string $v): bool => $v !== '')));
        }

        if ($text === '') {
            return null;
        }

        $ts = $entry['start_time']
            ?? $entry['start']
            ?? $entry['timestamp']
            ?? $entry['start_timestamp']
            ?? $entry['absolute_start_time']
            ?? data_get($entry, 'words.0.start')
            ?? data_get($entry, 'words.0.start_timestamp');

        return [
            'speaker' => $speaker !== '' ? $speaker : 'Participant',
            'text' => $text,
            'timestamp' => self::extractSafeTimestamp($ts),
        ];
    }

    /**
     * Parse native Deepgram/provider raw response (`?raw=true`) under `results`.
     *
     * @param  array<string, mixed>  $results
     * @return list<array{speaker: string, text: string, timestamp: string|null}>
     */
    protected function parseDeepgramRawResults(array $results): array
    {
        if (isset($results['utterances']) && is_array($results['utterances']) && array_is_list($results['utterances'])) {
            $out = [];
            foreach ($results['utterances'] as $u) {
                if (is_array($u) && ($parsed = $this->parseSingleTurn($u)) !== null) {
                    $out[] = $parsed;
                }
            }
            if (! empty($out)) {
                return $out;
            }
        }

        $channels = $results['channels'] ?? [];
        if (! is_array($channels) || empty($channels)) {
            return [];
        }

        $alt = data_get($channels, '0.alternatives.0', []);
        if (! is_array($alt) || empty($alt)) {
            return [];
        }

        // Prefer diarized paragraphs if available
        $paragraphs = data_get($alt, 'paragraphs.paragraphs', []);
        if (is_array($paragraphs) && ! empty($paragraphs)) {
            $out = [];
            foreach ($paragraphs as $para) {
                if (! is_array($para)) {
                    continue;
                }
                $sentences = array_filter(array_map(
                    static fn ($s) => is_array($s) ? self::extractSafeText($s['text'] ?? $s) : self::stringifyScalar($s),
                    (array) ($para['sentences'] ?? [])
                ));
                $text = trim(implode(' ', $sentences));
                if ($text === '') {
                    continue;
                }
                $out[] = [
                    'speaker' => self::extractSafeSpeaker($para['speaker'] ?? null),
                    'text' => $text,
                    'timestamp' => self::extractSafeTimestamp($para['start'] ?? $para['start_timestamp'] ?? null),
                ];
            }
            if (! empty($out)) {
                return $out;
            }
        }

        // Group word-level diarization by speaker if words exist
        if (isset($alt['words']) && is_array($alt['words']) && ! empty($alt['words'])) {
            $out = [];
            $currentSpeaker = null;
            $buffer = [];
            $startTs = null;

            foreach ($alt['words'] as $w) {
                if (! is_array($w)) {
                    continue;
                }
                $token = self::extractSafeText($w['punctuated_word'] ?? $w['word'] ?? $w['text'] ?? null);
                if ($token === '') {
                    continue;
                }
                $spk = self::extractSafeSpeaker($w['speaker'] ?? 0);

                if ($currentSpeaker !== null && $spk !== $currentSpeaker && ! empty($buffer)) {
                    $out[] = [
                        'speaker' => $currentSpeaker,
                        'text' => implode(' ', $buffer),
                        'timestamp' => self::extractSafeTimestamp($startTs),
                    ];
                    $buffer = [];
                    $startTs = null;
                }
                $currentSpeaker = $spk;
                if ($startTs === null) {
                    $startTs = $w['start'] ?? $w['start_timestamp'] ?? null;
                }
                $buffer[] = $token;
            }

            if ($currentSpeaker !== null && ! empty($buffer)) {
                $out[] = [
                    'speaker' => $currentSpeaker,
                    'text' => implode(' ', $buffer),
                    'timestamp' => self::extractSafeTimestamp($startTs),
                ];
            }

            if (! empty($out)) {
                return $out;
            }
        }

        $plain = self::extractSafeText($alt['transcript'] ?? null);
        if ($plain !== '') {
            return [[
                'speaker' => 'Participant',
                'text' => $plain,
                'timestamp' => null,
            ]];
        }

        return [];
    }

    /**
     * Safely convert a scalar (`string|int|float`) to a trimmed string; NEVER casts arrays/objects to string.
     */
    public static function stringifyScalar(mixed $value): string
    {
        if (is_string($value)) {
            return trim($value);
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return '';
    }

    /**
     * Safely extract a clean speaker display name from scalars, numeric speaker IDs, or nested speaker/participant objects.
     */
    public static function extractSafeSpeaker(mixed $raw, int $depth = 0): string
    {
        if ($depth > 3 || $raw === null || is_bool($raw)) {
            return 'Participant';
        }

        if (is_array($raw)) {
            foreach (['name', 'display_name', 'full_name', 'speaker', 'speaker_name', 'label', 'role', 'id'] as $key) {
                if (array_key_exists($key, $raw) && $raw[$key] !== null) {
                    $candidate = self::extractSafeSpeaker($raw[$key], $depth + 1);
                    if ($candidate !== '' && $candidate !== 'Participant') {
                        return $candidate;
                    }
                }
            }

            return 'Participant';
        }

        if (is_int($raw) || (is_string($raw) && ctype_digit(trim($raw)))) {
            return 'Speaker ' . (((int) $raw) + 1);
        }

        $speaker = self::stringifyScalar($raw);
        if ($speaker === '') {
            return 'Participant';
        }

        $lowerRole = strtolower($speaker);
        if (in_array($lowerRole, ['assistant', 'agent', 'bot', 'model', 'mia'], true)) {
            return 'Laleen EA';
        }
        if ($lowerRole === 'user') {
            return 'Participant';
        }

        return $speaker;
    }

    /**
     * Safely extract clean text from strings, numbers, nested text objects (`{text|value|transcript}`),
     * or arrays of text parts (`[{type: "text", text: "..."}]`) without ever throwing Array to string conversion.
     */
    public static function extractSafeText(mixed $raw, int $depth = 0): string
    {
        if ($depth > 4 || $raw === null || is_bool($raw)) {
            return '';
        }

        if (is_string($raw) || is_int($raw) || is_float($raw)) {
            return self::stringifyScalar($raw);
        }

        if (! is_array($raw) || empty($raw)) {
            return '';
        }

        if (array_is_list($raw)) {
            $parts = [];
            foreach ($raw as $item) {
                $extracted = self::extractSafeText($item, $depth + 1);
                if ($extracted !== '') {
                    $parts[] = $extracted;
                }
            }

            return trim(implode(' ', $parts));
        }

        foreach (['punctuated_word', 'transcript', 'text', 'value', 'word', 'utterance', 'content', 'message', 'sentence', 'parts'] as $key) {
            if (array_key_exists($key, $raw) && $raw[$key] !== null) {
                $extracted = self::extractSafeText($raw[$key], $depth + 1);
                if ($extracted !== '') {
                    return $extracted;
                }
            }
        }

        foreach (['words', 'elements', 'segments'] as $listKey) {
            if (isset($raw[$listKey]) && is_array($raw[$listKey])) {
                $extracted = self::extractSafeText($raw[$listKey], $depth + 1);
                if ($extracted !== '') {
                    return $extracted;
                }
            }
        }

        return '';
    }

    /**
     * Safely extract a timestamp string from numbers, ISO strings, or nested MeetStream/Recall
     * timestamp objects (`{"relative": 1.23, "absolute": "2026-..."}`).
     */
    public static function extractSafeTimestamp(mixed $raw, int $depth = 0): ?string
    {
        if ($depth > 3 || $raw === null || is_bool($raw)) {
            return null;
        }

        if (is_int($raw) || is_float($raw)) {
            return (string) $raw;
        }

        if (is_string($raw)) {
            $trimmed = trim($raw);

            return $trimmed !== '' ? $trimmed : null;
        }

        if (is_array($raw)) {
            foreach (['relative', 'start', 'seconds', 'start_time', 'absolute', 'timestamp', 'iso', 'value'] as $key) {
                if (array_key_exists($key, $raw) && $raw[$key] !== null) {
                    $extracted = self::extractSafeTimestamp($raw[$key], $depth + 1);
                    if ($extracted !== null) {
                        return $extracted;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Build a PII-free structural summary (keys and types only — never raw values/transcript text)
     * for diagnostic logging when `getTranscript()` returns HTTP 200 with 0 parsed lines.
     */
    protected function describeJsonShape(mixed $value, int $depth = 0): mixed
    {
        if ($value === null) {
            return 'null';
        }
        if (is_bool($value)) {
            return 'bool';
        }
        if (is_int($value) || is_float($value)) {
            return 'number';
        }
        if (is_string($value)) {
            return 'string(len=' . strlen($value) . ')';
        }
        if (! is_array($value)) {
            return gettype($value);
        }
        if ($depth >= 3) {
            return array_is_list($value) ? ('list(' . count($value) . ')') : ('object(' . count($value) . ' keys)');
        }
        if (array_is_list($value)) {
            $count = count($value);
            if ($count === 0) {
                return 'list(0)';
            }

            return [
                '__type' => 'list',
                '__count' => $count,
                '__first_item' => $this->describeJsonShape($value[0], $depth + 1),
            ];
        }

        $shape = [];
        foreach (array_slice($value, 0, 20, true) as $k => $v) {
            $shape[(string) $k] = $this->describeJsonShape($v, $depth + 1);
        }

        return $shape;
    }

    /**
     * Recursively locate the first non-empty string value matching any target key name (up to depth 4).
     *
     * @param  array<mixed>  $data
     * @param  list<string>  $targetKeys
     */
    protected function findStringByKeyDeep(array $data, array $targetKeys, int $depth = 0): ?string
    {
        if ($depth > 4) {
            return null;
        }

        foreach ($targetKeys as $target) {
            if (array_key_exists($target, $data) && (is_string($data[$target]) || is_int($data[$target]))) {
                $val = trim((string) $data[$target]);
                if ($val !== '') {
                    return $val;
                }
            }
        }

        foreach ($data as $v) {
            if (is_array($v)) {
                $found = $this->findStringByKeyDeep($v, $targetKeys, $depth + 1);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }
}
