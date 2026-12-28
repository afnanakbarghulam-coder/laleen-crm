<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Ea\MeetStreamService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
     * when `MEETSTREAM_WEBHOOK_SECRET` is configured, then returns `200 OK` immediately.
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

        $result = $this->meetStream->processWebhook(is_array($payload) ? $payload : []);

        return response()->json($result, 200);
    }
}
