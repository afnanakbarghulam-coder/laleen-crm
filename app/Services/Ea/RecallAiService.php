<?php

namespace App\Services\Ea;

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
 * Recall.ai Google Meet Live Participant Integration for Laleen AI Chief of Staff.
 *
 * Dispatches "Laleen EA (Chief of Staff)" to any `meet.google.com/...` URL, ingests
 * real-time status & transcript webhooks (`POST /api/webhooks/recall`), generates
 * an executive Meeting Brief + Action Items via GeminiEaService, optionally creates
 * OpsActionItem records, and delivers the brief to Owner DM (and optional HQ Topic).
 */
class RecallAiService
{
    public function __construct(
        private readonly GeminiEaService $geminiEa,
        private readonly TelegramBotService $telegram
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->apiKey() !== '';
    }

    public function region(): string
    {
        $raw = trim((string) config('services.recall.region', 'us-west-2'));

        return preg_match('/^[a-z0-9\-]+$/i', $raw) ? strtolower($raw) : 'us-west-2';
    }

    public function botName(): string
    {
        return trim((string) config('services.recall.bot_name', 'Laleen EA (Chief of Staff)')) ?: 'Laleen EA (Chief of Staff)';
    }

    public function apiBaseUrl(?string $region = null): string
    {
        $r = $region && preg_match('/^[a-z0-9\-]+$/i', $region) ? strtolower($region) : $this->region();

        return "https://{$r}.recall.ai/api/v1";
    }

    protected function apiKey(): string
    {
        return trim((string) config('services.recall.api_key', ''));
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
     * Dispatch a Recall.ai bot ("Laleen EA (Chief of Staff)") to join a Google Meet call.
     *
     * @return array{ok: bool, bot_id: string|null, status: string, error: string|null}
     */
    public function dispatchBot(AiEaMeeting $meeting): array
    {
        $apiKey = $this->apiKey();
        $region = $this->region();

        if ($apiKey === '') {
            $meeting->update([
                'status' => AiEaMeeting::STATUS_FAILED,
                'recall_region' => $region,
                'error_message' => 'RECALL_API_KEY is not configured in server environment.',
            ]);

            return [
                'ok' => false,
                'bot_id' => null,
                'status' => AiEaMeeting::STATUS_FAILED,
                'error' => 'RECALL_API_KEY is not configured in server environment.',
            ];
        }

        $webhookUrl = rtrim((string) config('app.url', ''), '/') . '/api/webhooks/recall';
        $payload = [
            'meeting_url' => $meeting->meet_url,
            'bot_name' => $this->botName(),
            'recording_config' => [
                'transcript' => [
                    'provider' => [
                        'meeting_captions' => (object) [],
                    ],
                ],
                'realtime_endpoints' => [
                    [
                        'type' => 'webhook',
                        'url' => $webhookUrl,
                        'events' => ['transcript.data', 'transcript.partial_data'],
                    ],
                ],
            ],
            'metadata' => [
                'crm_meeting_id' => (string) $meeting->id,
                'title' => $meeting->title,
                'voice_model' => (string) config('services.gemini.live_model', 'gemini-live-1'),
                'voice_name' => (string) config('services.gemini.live_voice', 'Nika'),
            ],
        ];

        $outputMediaUrl = trim((string) config('services.recall.output_media_url', ''));
        if ($meeting->voice_enabled && $outputMediaUrl !== '') {
            $payload['output_media'] = [
                'camera' => [
                    'kind' => 'webpage',
                    'config' => [
                        'url' => $outputMediaUrl,
                    ],
                ],
            ];
        }

        $verifySsl = (bool) config('services.recall.verify_ssl', true);

        try {
            $resp = Http::connectTimeout(5)
                ->timeout(20)
                ->acceptJson()
                ->withHeaders(['Authorization' => 'Token ' . $apiKey])
                ->when(! $verifySsl || app()->environment('local'), fn ($h) => $h->withoutVerifying())
                ->post($this->apiBaseUrl($region) . '/bot/', $payload);

            if (! $resp->successful()) {
                $err = 'Recall.ai dispatch failed (HTTP ' . $resp->status() . '): ' . Str::limit($resp->body(), 240);
                $meeting->update([
                    'status' => AiEaMeeting::STATUS_FAILED,
                    'recall_region' => $region,
                    'error_message' => $err,
                ]);
                Log::warning('RecallAiService bot dispatch failed.', ['meeting_id' => $meeting->id, 'status' => $resp->status()]);

                return [
                    'ok' => false,
                    'bot_id' => null,
                    'status' => AiEaMeeting::STATUS_FAILED,
                    'error' => $err,
                ];
            }

            $botId = trim((string) data_get($resp->json(), 'id', ''));
            $meeting->update([
                'recall_bot_id' => $botId !== '' ? $botId : null,
                'recall_region' => $region,
                'status' => AiEaMeeting::STATUS_JOINING,
                'error_message' => null,
                'started_at' => now(),
            ]);

            $this->geminiEa->recordLog(
                direction: AiEaLog::DIRECTION_OUT,
                channel: AiEaLog::CHANNEL_DM,
                modelUsed: 'recall:bot-dispatch',
                promptSummary: "Dispatched Recall.ai bot to {$meeting->title} ({$meeting->meet_url})",
                responseSummary: "Bot ID: {$botId} (region {$region})"
            );

            return [
                'ok' => true,
                'bot_id' => $botId !== '' ? $botId : null,
                'status' => AiEaMeeting::STATUS_JOINING,
                'error' => null,
            ];
        } catch (Throwable $e) {
            $err = 'Recall.ai connection error: ' . $e->getMessage();
            $meeting->update([
                'status' => AiEaMeeting::STATUS_FAILED,
                'recall_region' => $region,
                'error_message' => $err,
            ]);

            return [
                'ok' => false,
                'bot_id' => null,
                'status' => AiEaMeeting::STATUS_FAILED,
                'error' => $err,
            ];
        }
    }

    /**
     * Fetch full finalized transcript segments from Recall.ai for a completed bot.
     *
     * @return list<array{speaker: string, text: string, timestamp: string|null}>
     */
    public function fetchBotTranscript(string $botId, ?string $region = null): array
    {
        $apiKey = $this->apiKey();
        if ($apiKey === '' || trim($botId) === '') {
            return [];
        }

        $verifySsl = (bool) config('services.recall.verify_ssl', true);

        try {
            $resp = Http::connectTimeout(5)
                ->timeout(20)
                ->acceptJson()
                ->withHeaders(['Authorization' => 'Token ' . $apiKey])
                ->when(! $verifySsl || app()->environment('local'), fn ($h) => $h->withoutVerifying())
                ->get($this->apiBaseUrl($region) . '/bot/' . urlencode($botId) . '/transcript/');

            if (! $resp->successful()) {
                return [];
            }

            return $this->normalizeTranscriptPayload($resp->json());
        } catch (Throwable $e) {
            Log::warning('RecallAiService transcript fetch failed.', ['bot_id' => $botId, 'error' => $e->getMessage()]);

            return [];
        }
    }

    /**
     * Process an incoming Recall.ai webhook payload (`POST /api/webhooks/recall`).
     * Supports Recall.ai v1/v2 event envelopes (`event`, `data.bot.id`, `data.data.code`,
     * `transcript.data`) as well as flat status/transcript payloads.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function processWebhook(array $payload): array
    {
        $event = strtolower(trim((string) ($payload['event'] ?? '')));
        $botId = trim((string) (
            data_get($payload, 'data.bot.id')
            ?? data_get($payload, 'data.bot_id')
            ?? ($payload['bot_id'] ?? '')
        ));
        $crmMeetingId = data_get($payload, 'data.bot.metadata.crm_meeting_id')
            ?? ($payload['meeting_id'] ?? null);

        $meeting = null;
        if ($botId !== '') {
            $meeting = AiEaMeeting::where('recall_bot_id', $botId)->orderByDesc('id')->first();
        }
        if (! $meeting && $crmMeetingId && is_numeric($crmMeetingId)) {
            $meeting = AiEaMeeting::find((int) $crmMeetingId);
            if ($meeting && $botId !== '' && ! $meeting->recall_bot_id) {
                $meeting->update(['recall_bot_id' => $botId]);
            }
        }

        if (! $meeting) {
            return [
                'ok' => true,
                'ignored' => true,
                'reason' => 'No matching meeting found for bot_id.',
            ];
        }

        // 1. Capture any incoming live or batch transcript segments
        $incomingTranscript = $this->extractWebhookTranscriptSegments($payload);
        if (! empty($incomingTranscript)) {
            $existing = is_array($meeting->transcript_json) ? $meeting->transcript_json : [];
            $merged = array_merge($existing, $incomingTranscript);
            $meeting->transcript_json = array_slice($merged, -500);
        }

        // 2. Map Recall status/event code to our clean meeting status lifecycle
        $rawCode = strtolower(trim((string) (
            data_get($payload, 'data.data.code')
            ?? data_get($payload, 'data.status.code')
            ?? ($payload['status'] ?? $event)
        )));

        $mappedStatus = $this->mapRecallStatusCode($rawCode, $event);
        if ($mappedStatus !== null) {
            $meeting->status = $mappedStatus;
            if ($mappedStatus === AiEaMeeting::STATUS_IN_CALL && ! $meeting->started_at) {
                $meeting->started_at = now();
            }
            if ($mappedStatus === AiEaMeeting::STATUS_FAILED) {
                $meeting->error_message = (string) (
                    data_get($payload, 'data.data.sub_code')
                    ?? data_get($payload, 'data.status.message')
                    ?? ($payload['error'] ?? 'Recall.ai reported a fatal bot error.')
                );
                $meeting->ended_at = now();
            }
        }

        $meeting->save();

        // 3. Post-meeting automation when the call finishes (`done`)
        $summarized = false;
        $ownerNotified = false;
        $createdTasksCount = 0;

        if ($meeting->status === AiEaMeeting::STATUS_DONE && empty($meeting->summary)) {
            $meeting->update(['ended_at' => $meeting->ended_at ?: now()]);

            $transcript = is_array($meeting->transcript_json) ? $meeting->transcript_json : [];
            if (empty($transcript) && $meeting->recall_bot_id) {
                $fetched = $this->fetchBotTranscript($meeting->recall_bot_id, $meeting->recall_region);
                if (! empty($fetched)) {
                    $transcript = $fetched;
                    $meeting->update(['transcript_json' => $transcript]);
                }
            }

            $summaryRes = $this->geminiEa->generateCallOrMeetingSummary(
                kind: 'meeting',
                title: $meeting->title,
                transcript: $transcript,
                channel: AiEaLog::CHANNEL_DM
            );

            $meeting->update([
                'summary' => $summaryRes['summary'],
                'action_items_json' => $summaryRes['action_items'],
                'ended_at' => $meeting->ended_at ?: now(),
            ]);
            $summarized = true;

            if ($meeting->auto_create_ops_tasks && ! empty($summaryRes['action_items'])) {
                $opsRes = $this->createOpsTasksFromMeeting($meeting->fresh());
                $createdTasksCount = $opsRes['created_count'];
            }

            $tgRes = $this->sendSummaryToTelegram($meeting->fresh());
            $ownerNotified = $tgRes['owner_sent'];
        }

        return [
            'ok' => true,
            'meeting_id' => $meeting->id,
            'status' => $meeting->status,
            'transcript_turns' => count(is_array($meeting->transcript_json) ? $meeting->transcript_json : []),
            'summarized' => $summarized,
            'owner_notified' => $ownerNotified,
            'created_ops_tasks' => $createdTasksCount,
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

    protected function mapRecallStatusCode(string $rawCode, string $event): ?string
    {
        $combined = $rawCode !== '' ? $rawCode : $event;

        return match (true) {
            str_contains($combined, 'fatal') || str_contains($combined, 'failed') || str_contains($combined, 'error') => AiEaMeeting::STATUS_FAILED,
            in_array($combined, ['done', 'bot.done', 'call_ended', 'bot.call_ended', 'analysis_done', 'recording_done'], true) => AiEaMeeting::STATUS_DONE,
            str_contains($combined, 'in_call') || str_contains($combined, 'recording') => AiEaMeeting::STATUS_IN_CALL,
            str_contains($combined, 'joining') || str_contains($combined, 'waiting_room') => AiEaMeeting::STATUS_JOINING,
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<array{speaker: string, text: string, timestamp: string|null}>
     */
    protected function extractWebhookTranscriptSegments(array $payload): array
    {
        // Recall real-time `transcript.data` shape: data.data.{participant, words}
        $rtData = data_get($payload, 'data.data');
        if (is_array($rtData) && ! empty($rtData['words'])) {
            $speaker = trim((string) (data_get($rtData, 'participant.name') ?? $rtData['speaker'] ?? 'Participant'));
            $words = array_map(
                static fn ($w) => is_array($w) ? trim((string) ($w['text'] ?? '')) : trim((string) $w),
                (array) $rtData['words']
            );
            $text = trim(implode(' ', array_filter($words)));
            if ($text !== '') {
                return [[
                    'speaker' => $speaker !== '' ? $speaker : 'Participant',
                    'text' => $text,
                    'timestamp' => now(OpsAuditService::TIMEZONE)->format('H:i:s'),
                ]];
            }
        }

        // Batch / simplified transcript array on webhook payload
        $rawList = $payload['transcript'] ?? data_get($payload, 'data.transcript');
        if (is_array($rawList)) {
            return $this->normalizeTranscriptPayload($rawList);
        }

        return [];
    }

    /**
     * Normalize Recall.ai transcript array into crisp `{speaker, text, timestamp}` turns.
     *
     * @param  mixed  $raw
     * @return list<array{speaker: string, text: string, timestamp: string|null}>
     */
    protected function normalizeTranscriptPayload(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $speaker = trim((string) (
                data_get($entry, 'participant.name')
                ?? ($entry['speaker'] ?? 'Participant')
            ));
            $text = trim((string) ($entry['text'] ?? ''));
            if ($text === '' && is_array($entry['words'] ?? null)) {
                $words = array_map(
                    static fn ($w) => is_array($w) ? trim((string) ($w['text'] ?? '')) : trim((string) $w),
                    $entry['words']
                );
                $text = trim(implode(' ', array_filter($words)));
            }
            if ($text === '') {
                continue;
            }
            $out[] = [
                'speaker' => $speaker !== '' ? $speaker : 'Participant',
                'text' => $text,
                'timestamp' => isset($entry['timestamp']) ? (string) $entry['timestamp'] : null,
            ];
        }

        return $out;
    }
}
