<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Ea\RecallAiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RecallWebhookController extends Controller
{
    public function __construct(
        private readonly RecallAiService $recallService
    ) {
    }

    /**
     * Ingest Recall.ai live status updates (`joining`, `in_call`, `done`, `failed`)
     * and live/final transcripts (`POST /api/webhooks/recall`).
     */
    public function handle(Request $request): JsonResponse
    {
        $expectedSecret = trim((string) config('services.recall.webhook_secret', ''));
        if ($expectedSecret !== '') {
            $provided = trim((string) (
                $request->header('X-Recall-Webhook-Secret')
                ?: $request->header('X-Webhook-Secret')
                ?: $request->query('secret', '')
            ));

            if ($provided === '' || ! hash_equals($expectedSecret, $provided)) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Invalid Recall webhook secret.',
                ], 403);
            }
        }

        $result = $this->recallService->processWebhook($request->all());

        return response()->json($result);
    }
}
