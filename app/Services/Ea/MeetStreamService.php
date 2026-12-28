<?php

namespace App\Services\Ea;

use App\Jobs\FinalizeMeetStreamTranscriptJob;
use App\Models\AiEaLog;
use App\Models\AiEaMeeting;
use App\Models\OpsActionItem;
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

    public function __construct(
        private readonly GeminiEaService $geminiEa,
        private readonly TelegramBotService $telegram
    ) {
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
     * When `$enableVoiceAgent` is true and `MEETSTREAM_AGENT_CONFIG_ID` is configured,
     * attaches `agent_config_id` for the hosted MeetStream MIA Realtime Voice Agent and
     * strictly omits `live_audio_required` and `socket_connection_url` (per MeetStream MIA rules).
     *
     * @param  array<string, mixed>  $customAttributes
     * @return array{ok: bool, bot_id: string|null, transcript_id: string|null, status: string, voice_agent_attached: bool, error: string|null, raw: array<string, mixed>|null}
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
        if ($enableVoiceAgent && $agentConfigId !== '') {
            $payload['agent_config_id'] = $agentConfigId;
            // Per MeetStream MIA API contract: never send live_audio_required or socket_connection_url
            // alongside agent_config_id, or the hosted MIA voice agent stays silent.
            unset($payload['live_audio_required'], $payload['socket_connection_url']);
            $voiceAgentAttached = true;
        }

        try {
            $resp = $this->httpClient()
                ->withHeaders(['Idempotency-Key' => $idempotencyKey])
                ->post($this->baseUrl() . '/bots/create_bot', $payload);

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
                    'error' => $err,
                    'raw' => null,
                ];
            }

            $json = is_array($resp->json()) ? $resp->json() : [];
            $botId = trim((string) ($json['bot_id'] ?? $json['id'] ?? data_get($json, 'data.bot_id', '')));
            $transcriptId = trim((string) ($json['transcript_id'] ?? data_get($json, 'data.transcript_id', '')));

            return [
                'ok' => true,
                'bot_id' => $botId !== '' ? $botId : null,
                'transcript_id' => $transcriptId !== '' ? $transcriptId : null,
                'status' => AiEaMeeting::STATUS_JOINING,
                'voice_agent_attached' => $voiceAgentAttached,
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
                . ($res['voice_agent_attached'] ? ' · MIA Voice Agent attached' : ' · Transcript-only')
        );

        return [
            'ok' => true,
            'bot_id' => $res['bot_id'],
            'transcript_id' => $res['transcript_id'],
            'status' => AiEaMeeting::STATUS_JOINING,
            'voice_agent_attached' => (bool) $res['voice_agent_attached'],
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
            $status = (string) ($json['status'] ?? $json['bot_status'] ?? data_get($json, 'data.status', ''));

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
     * Fetch full bot details (`GET /bots/{bot_id}/detail`) — used as a fallback to discover `transcript_id`.
     *
     * @return array{ok: bool, http_status: int|null, transcript_id: string|null, top_level_keys: list<string>, raw: array<string, mixed>|null, error: string|null}
     */
    public function getBotDetail(string $botId): array
    {
        if (! $this->isConfigured() || trim($botId) === '') {
            return ['ok' => false, 'http_status' => null, 'transcript_id' => null, 'top_level_keys' => [], 'raw' => null, 'error' => 'MeetStream API key or bot_id missing.'];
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
                    'top_level_keys' => $topKeys,
                    'raw' => null,
                    'error' => 'HTTP ' . $resp->status(),
                ];
            }

            $tid = trim((string) (
                data_get($json, 'data.transcript_id')
                ?? ($json['transcript_id'] ?? null)
                ?? data_get($json, 'data.transcript.id')
                ?? data_get($json, 'transcript.id')
                ?? data_get($json, 'recording.transcript_id')
                ?? data_get($json, 'data.recording.transcript_id')
                ?? ''
            ));

            return [
                'ok' => true,
                'http_status' => $resp->status(),
                'transcript_id' => $tid !== '' ? $tid : null,
                'top_level_keys' => $topKeys,
                'raw' => $json,
                'error' => null,
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'http_status' => null, 'transcript_id' => null, 'top_level_keys' => [], 'raw' => null, 'error' => $e->getMessage()];
        }
    }

    /**
     * Fetch diarized transcript by `transcript_id` (`GET /transcript/{transcript_id}/get_transcript`).
     * HTTP `202` means still processing (not an error); HTTP `200` returns normalized turns.
     * Logs the raw JSON key structure (no PII/values) whenever HTTP `200` yields 0 parsed lines.
     *
     * @return array{ok: bool, ready: bool, http_status: int|null, top_level_keys: list<string>, response_shape: mixed, segments: list<array{speaker: string, text: string, timestamp: string|null}>, error: string|null}
     */
    public function getTranscript(string $transcriptId): array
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

        try {
            $resp = $this->httpClient()->get($this->baseUrl() . '/transcript/' . urlencode($transcriptId) . '/get_transcript');
            $rawJson = $resp->json();
            $topKeys = is_array($rawJson)
                ? (array_is_list($rawJson) ? ['[list:' . count($rawJson) . ']'] : array_values(array_map('strval', array_keys($rawJson))))
                : [gettype($rawJson)];
            $shape = $this->describeJsonShape($rawJson);

            if ($resp->status() === 202) {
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
                return [
                    'ok' => false,
                    'ready' => false,
                    'http_status' => $resp->status(),
                    'top_level_keys' => $topKeys,
                    'response_shape' => $shape,
                    'segments' => [],
                    'error' => 'HTTP ' . $resp->status(),
                ];
            }

            $segments = $this->normalizeTranscriptPayload($rawJson);

            if (empty($segments)) {
                Log::warning('MeetStream get_transcript returned HTTP 200 with 0 parsed lines.', [
                    'transcript_id' => $transcriptId,
                    'http_status' => $resp->status(),
                    'response_shape' => $shape,
                ]);
            }

            return [
                'ok' => true,
                'ready' => true,
                'http_status' => $resp->status(),
                'top_level_keys' => $topKeys,
                'response_shape' => $shape,
                'segments' => $segments,
                'error' => null,
            ];
        } catch (Throwable $e) {
            Log::warning('MeetStreamService get_transcript failed.', ['transcript_id' => $transcriptId, 'error' => $e->getMessage()]);

            return [
                'ok' => false,
                'ready' => false,
                'http_status' => null,
                'top_level_keys' => [],
                'response_shape' => null,
                'segments' => [],
                'error' => $e->getMessage(),
            ];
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
        $rawBotEvent = strtolower(trim((string) ($payload['bot_event'] ?? '')));
        $rawEvent = strtolower(trim((string) ($payload['event'] ?? '')));
        $eventName = $rawBotEvent !== '' ? $rawBotEvent : $rawEvent;

        $botId = trim((string) (
            $payload['bot_id']
            ?? data_get($payload, 'data.bot_id')
            ?? data_get($payload, 'data.bot.id')
            ?? ''
        ));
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
            $meeting->error_message = (string) (
                $payload['error']
                ?? $payload['reason']
                ?? data_get($payload, 'data.error')
                ?? "MeetStream event: {$eventName}"
            );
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

            $resolvedTranscriptId = $this->resolveTranscriptIdForMeeting($meeting, $transcriptId);
            $transcript = $existingTranscript;
            $transcriptStillProcessing = false;

            // Prefer fresh diarized transcript fetched from MeetStream API
            if ($resolvedTranscriptId) {
                $txRes = $this->getTranscript($resolvedTranscriptId);
                if ($txRes['ok'] && $txRes['ready'] && ! empty($txRes['segments'])) {
                    $transcript = $txRes['segments'];
                    $meeting->update(['transcript_json' => $transcript]);
                } elseif ($txRes['ok'] && ! $txRes['ready']) {
                    // HTTP 202: MeetStream is still processing the transcript
                    $transcriptStillProcessing = true;
                }
            }

            // Fallback to any inline transcript payload attached on webhook
            if (empty($transcript)) {
                $inline = $payload['transcript'] ?? data_get($payload, 'data.transcript');
                if (is_array($inline)) {
                    $transcript = $this->normalizeTranscriptPayload($inline);
                    if (! empty($transcript)) {
                        $meeting->update(['transcript_json' => $transcript]);
                    }
                }
            }

            // Never generate or send a premature "no recorded transcript lines" brief on `bot.done`
            // (or whenever MeetStream explicitly reports HTTP 202 still processing).
            // Leave `summary` & `summary_sent_to_owner_at` unset so `transcription.processed` /
            // `bot.transcriptionready` (or the 45s delayed fallback check) delivers the real brief.
            if (empty($transcript) && ($isBotDoneEvent || $transcriptStillProcessing)) {
                $this->scheduleDelayedTranscriptFallback($meeting);

                return [
                    'ok' => true,
                    'meeting_id' => $meeting->id,
                    'event' => $eventName,
                    'status' => $meeting->status,
                    'transcript_ready' => false,
                    'transcript_turns' => 0,
                    'summarized' => false,
                    'owner_notified' => false,
                    'created_ops_tasks' => 0,
                ];
            }

            // If we already had an empty-transcript fallback summary and `transcription.processed`
            // still produced 0 lines, avoid resending a duplicate empty brief.
            if (empty($transcript) && $hasPriorEmptySummary) {
                return [
                    'ok' => true,
                    'meeting_id' => $meeting->id,
                    'event' => $eventName,
                    'status' => $meeting->status,
                    'transcript_ready' => true,
                    'transcript_turns' => 0,
                    'summarized' => false,
                    'owner_notified' => false,
                    'created_ops_tasks' => 0,
                ];
            }

            $finalized = $this->generateAndDeliverMeetingBrief(
                meeting: $meeting,
                transcript: $transcript,
                forceRedeliver: $hasPriorEmptySummary && ! empty($transcript)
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
     * Extract `transcript_id` from any MeetStream webhook payload shape
     * (`data.transcript_id ?? transcript_id ?? data.transcript.id ?? transcript.id`).
     *
     * @param  array<string, mixed>  $payload
     */
    public static function extractTranscriptId(array $payload): string
    {
        return trim((string) (
            data_get($payload, 'data.transcript_id')
            ?? ($payload['transcript_id'] ?? null)
            ?? data_get($payload, 'data.transcript.id')
            ?? data_get($payload, 'transcript.id')
            ?? ''
        ));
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
     * Delayed fallback check (45s after `bot.done`) run by `FinalizeMeetStreamTranscriptJob`.
     * No-ops if `transcription.processed` already summarized the meeting with a real transcript.
     *
     * @return array{ok: bool, skipped: bool, summarized: bool, owner_notified: bool, created_ops_tasks: int}
     */
    public function finalizePendingMeetingTranscript(int $meetingId, int $attempt = 1): array
    {
        $meeting = AiEaMeeting::find($meetingId);
        if (! $meeting) {
            return ['ok' => true, 'skipped' => true, 'summarized' => false, 'owner_notified' => false, 'created_ops_tasks' => 0];
        }

        $existingTranscript = is_array($meeting->transcript_json) ? $meeting->transcript_json : [];
        if (! empty($meeting->summary) && ! empty($existingTranscript)) {
            return ['ok' => true, 'skipped' => true, 'summarized' => false, 'owner_notified' => false, 'created_ops_tasks' => 0];
        }

        $resolvedTranscriptId = $this->resolveTranscriptIdForMeeting($meeting);
        $transcript = $existingTranscript;
        $stillProcessing = false;

        if ($resolvedTranscriptId) {
            $txRes = $this->getTranscript($resolvedTranscriptId);
            if ($txRes['ok'] && $txRes['ready'] && ! empty($txRes['segments'])) {
                $transcript = $txRes['segments'];
                $meeting->update(['transcript_json' => $transcript]);
            } elseif ($txRes['ok'] && ! $txRes['ready']) {
                $stillProcessing = true;
            }
        }

        // If MeetStream still reports HTTP 202 on first delayed attempt, wait one more 45s cycle
        if (empty($transcript) && $stillProcessing && $attempt < 2) {
            $this->scheduleDelayedTranscriptFallback($meeting, $attempt + 1);

            return ['ok' => true, 'skipped' => true, 'summarized' => false, 'owner_notified' => false, 'created_ops_tasks' => 0];
        }

        if (empty($transcript) && ! empty($meeting->summary)) {
            return ['ok' => true, 'skipped' => true, 'summarized' => false, 'owner_notified' => false, 'created_ops_tasks' => 0];
        }

        $res = $this->generateAndDeliverMeetingBrief(
            meeting: $meeting,
            transcript: $transcript,
            forceRedeliver: ! empty($meeting->summary) && ! empty($transcript)
        );

        return array_merge(['ok' => true, 'skipped' => false], $res);
    }

    /**
     * Dispatch a 45-second delayed fallback check when an async queue connection is active
     * (never executes synchronously inline during `bot.done` when `QUEUE_CONNECTION=sync`).
     */
    protected function scheduleDelayedTranscriptFallback(AiEaMeeting $meeting, int $attempt = 1): void
    {
        $queueDriver = (string) config('queue.default', 'sync');
        $isFakeQueue = app()->bound('queue') && app('queue') instanceof \Illuminate\Support\Testing\Fakes\QueueFake;

        if ($queueDriver === 'sync' && ! $isFakeQueue) {
            return;
        }

        try {
            FinalizeMeetStreamTranscriptJob::dispatch($meeting->id, $attempt)
                ->delay(now()->addSeconds(45));
        } catch (Throwable $e) {
            Log::warning('Could not schedule MeetStream delayed transcript fallback job.', [
                'meeting_id' => $meeting->id,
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
                $meeting->update(['transcript_json' => $segments]);
            }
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
     * Create OpsActionItem records from a meeting's extracted action items (idempotent).
     *
     * @return array{ok: bool, created_count: int, task_ids: list<int>}
     */
    public function createOpsTasksFromMeeting(AiEaMeeting $meeting): array
    {
        $items = is_array($meeting->action_items_json) ? $meeting->action_items_json : [];
        if (empty($items) || ! Schema::hasTable('ops_action_items')) {
            return ['ok' => true, 'created_count' => 0, 'task_ids' => []];
        }

        $now = now(OpsAuditService::TIMEZONE);
        $createdIds = [];

        foreach ($items as $idx => $item) {
            if (! is_array($item) || ! empty($item['ops_task_id'])) {
                continue;
            }
            $title = trim((string) ($item['title'] ?? ''));
            if ($title === '') {
                continue;
            }

            $owner = trim((string) ($item['owner'] ?? 'Ops Lead')) ?: 'Ops Lead';
            $scope = trim((string) ($item['scope'] ?? 'CRM & General')) ?: 'CRM & General';
            if (! in_array($scope, OpsActionItem::SCOPES, true)) {
                $scope = 'CRM & General';
            }
            $priority = strtolower(trim((string) ($item['priority'] ?? 'normal'))) === 'urgent' ? 'urgent' : 'normal';

            $task = OpsActionItem::create([
                'title' => Str::limit($title, 200, ''),
                'notes' => "Extracted from Google Meet \"{$meeting->title}\" (Meeting #{$meeting->id}).",
                'scope' => $scope,
                'priority' => $priority,
                'assigned_names' => [$owner],
                'pending_with_name' => $owner,
                'sla_hours' => 48,
                'ball_assigned_at' => $now,
                'due_at' => $now->copy()->addHours(48),
                'week_start_date' => $now->copy()->startOfWeek(Carbon::MONDAY)->toDateString(),
                'is_completed' => false,
            ]);

            $items[$idx]['ops_task_id'] = $task->id;
            $createdIds[] = $task->id;
        }

        if (! empty($createdIds)) {
            $meeting->update(['action_items_json' => $items]);
        }

        return [
            'ok' => true,
            'created_count' => count($createdIds),
            'task_ids' => $createdIds,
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
            metaLine: $metaLine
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
     * Normalize MeetStream diarized transcript payload into `{speaker, text, timestamp}` turns.
     * Supports BOTH MeetStream formats and nested wrapper envelopes:
     *  - Modern: `participant.name` + `words[].text` joined
     *  - Legacy: `{speaker, transcript, start_time}` or `{speaker, text}`
     *
     * @param  mixed  $raw
     * @return list<array{speaker: string, text: string, timestamp: string|null}>
     */
    public function normalizeTranscriptPayload(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        // Unwrap up to 3 layers of envelope keys (`data`, `transcript`, `segments`, `utterances`, `results`, `items`, `captions`, `lines`)
        $list = $raw;
        for ($depth = 0; $depth < 3; $depth++) {
            if (! is_array($list) || array_is_list($list)) {
                break;
            }
            $unwrapped = false;
            foreach (['transcript', 'segments', 'utterances', 'results', 'items', 'captions', 'lines', 'data'] as $wrapper) {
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

        if (! is_array($list) || ! array_is_list($list)) {
            return [];
        }

        $out = [];
        foreach ($list as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $speaker = trim((string) (
                data_get($entry, 'participant.name')
                ?? ($entry['speaker'] ?? $entry['speaker_name'] ?? $entry['speaker_label'] ?? $entry['participant_name'] ?? 'Participant')
            ));

            $text = trim((string) (
                $entry['transcript']
                ?? $entry['text']
                ?? $entry['utterance']
                ?? $entry['content']
                ?? $entry['sentence']
                ?? ''
            ));
            if ($text === '' && is_array($entry['words'] ?? null)) {
                $words = array_map(
                    static fn ($w) => is_array($w) ? trim((string) ($w['text'] ?? $w['word'] ?? '')) : trim((string) $w),
                    $entry['words']
                );
                $text = trim(implode(' ', array_filter($words)));
            }

            if ($text === '') {
                continue;
            }

            $ts = $entry['start_time'] ?? $entry['timestamp'] ?? data_get($entry, 'words.0.start_timestamp');

            $out[] = [
                'speaker' => $speaker !== '' ? $speaker : 'Participant',
                'text' => $text,
                'timestamp' => $ts !== null ? (string) $ts : null,
            ];
        }

        return $out;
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
}
