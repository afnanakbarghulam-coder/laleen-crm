<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiEaMeeting;
use App\Services\Ea\MeetStreamService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class MeetStreamWebhookController extends Controller
{
    public function __construct(
        private readonly MeetStreamService $meetStream
    ) {
    }

    /**
     * Ingest MeetStream.ai webhook lifecycle & transcription events (`POST /api/webhooks/meetstream`).
     *
     * Verifies HMAC-SHA256 signature from `X-MeetStream-Signature` against the raw request body
     * when `MEETSTREAM_WEBHOOK_SECRET` is configured, extracts/persists `transcript_id` if missing,
     * and returns `200 OK` immediately.
     */
    public function handle(Request $request): JsonResponse
    {
        $rawBody = (string) $request->getContent();
        $signatureHeader = $request->header('X-MeetStream-Signature');

        if (! $this->meetStream->verifyWebhookSignature($rawBody, is_string($signatureHeader) ? $signatureHeader : null)) {
            return response()->json([
                'ok' => false,
                'message' => 'Invalid MeetStream webhook signature.',
            ], 403);
        }

        $payload = $request->all();
        if (empty($payload) && $rawBody !== '') {
            $decoded = json_decode($rawBody, true);
            if (is_array($decoded)) {
                $payload = $decoded;
            }
        }

        $payload = is_array($payload) ? $payload : [];

        // Extract transcript_id from every webhook (`data.transcript_id ?? transcript_id ?? data.transcript.id`)
        // and persist it on the matching meeting if missing.
        $transcriptId = trim((string) (
            data_get($payload, 'data.transcript_id')
            ?? ($payload['transcript_id'] ?? null)
            ?? data_get($payload, 'data.transcript.id')
            ?? data_get($payload, 'transcript.id')
            ?? ''
        ));

        if ($transcriptId !== '' && Schema::hasColumn('ai_ea_meetings', 'transcript_id')) {
            $botId = trim((string) (
                $payload['bot_id']
                ?? data_get($payload, 'data.bot_id')
                ?? data_get($payload, 'data.bot.id')
                ?? ''
            ));
            $crmMeetingId = data_get($payload, 'custom_attributes.crm_meeting_id')
                ?? data_get($payload, 'data.custom_attributes.crm_meeting_id')
                ?? ($payload['meeting_id'] ?? null);

            $meeting = null;
            if ($botId !== '') {
                $meeting = AiEaMeeting::where('recall_bot_id', $botId)->orderByDesc('id')->first();
            }
            if (! $meeting && $crmMeetingId && is_numeric($crmMeetingId)) {
                $meeting = AiEaMeeting::find((int) $crmMeetingId);
            }

            if ($meeting && empty($meeting->transcript_id)) {
                $meeting->update(['transcript_id' => $transcriptId]);
            }
        }

        $result = $this->meetStream->processWebhook($payload);

        return response()->json($result, 200);
    }
}
