<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Admin\AiEaAdminController;
use App\Models\AiEaMeeting;
use App\Models\AiEaVoiceSession;
use App\Services\Ea\GeminiLiveVoiceService;
use App\Services\Ea\MeetStreamService;
use App\Services\LaleenCommandCenterService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class CommandCenterController extends Controller
{
    /**
     * Render the unified Admin-only AI Chief of Staff workspace
     * (Command Center live CRM Assistant + @Laleen_bot Telegram/Gemini Operations Console).
     *
     * Note: Default `chat` tab makes zero synchronous external API calls on GET render;
     * live Telegram `getMe()` / `getWebhookInfo()` checks run only when viewing the `bot` tab.
     */
    public function index(
        Request $request,
        AiEaAdminController $aiEaController,
        GeminiLiveVoiceService $liveVoiceService,
        MeetStreamService $meetStreamService
    ) {
        abort_unless(
            $request->user()?->isAdmin(),
            403,
            'You do not have permission to access this section.'
        );

        $rawTab = strtolower(trim((string) $request->query('tab', 'chat')));
        $activeTab = in_array($rawTab, ['chat', 'voice', 'meetings', 'bot'], true) ? $rawTab : 'chat';

        $apiKey = trim((string) (config('services.gemini.api_key') ?: config('services.gemini.key')));
        $aiConfigured = $apiKey !== '';
        $commandModel = (string) config('services.gemini.command_model', config('services.gemini.model', 'gemini-3.5-flash-lite'));
        $thinkingModel = (string) config('services.gemini.thinking_model', 'gemini-4-neon');

        $eaData = $aiEaController->buildConsoleData(
            fetchLiveTelegram: $activeTab === 'bot',
            forceRefresh: $request->boolean('refresh')
        );

        $voiceSessions = Schema::hasTable('ai_ea_voice_sessions')
            ? AiEaVoiceSession::with('user:id,name')->orderByDesc('id')->limit(15)->get()
            : collect();

        $meetings = Schema::hasTable('ai_ea_meetings')
            ? AiEaMeeting::with('creator:id,name')->orderByDesc('id')->limit(20)->get()
            : collect();

        return view('command-center.index', array_merge($eaData, [
            'activeTab' => $activeTab,
            'aiConfigured' => $aiConfigured,
            'commandModel' => $commandModel,
            'thinkingModel' => $thinkingModel,
            'liveVoiceConfigured' => $liveVoiceService->isConfigured(),
            'liveVoiceModel' => $liveVoiceService->liveModel(),
            'liveVoiceName' => $liveVoiceService->liveVoice(),
            'liveVoiceLanguage' => $liveVoiceService->liveLanguage(),
            'voiceSessions' => $voiceSessions,
            'meetings' => $meetings,
            'meetStreamConfigured' => $meetStreamService->isConfigured(),
            'meetStreamVoiceAgentConfigured' => $meetStreamService->hasVoiceAgent(),
            'meetStreamBotName' => $meetStreamService->botName(),
            'meetStreamWebhookUrl' => $meetStreamService->webhookUrl(),
        ]));
    }

    /**
     * Process a text chat message against read-only CRM operational context (Admin-only).
     */
    public function ask(Request $request, LaleenCommandCenterService $service)
    {
        abort_unless(
            $request->user()?->isAdmin(),
            403,
            'You do not have permission to access this section.'
        );

        $validated = $request->validate([
            'prompt' => 'nullable|string|max:4000',
            'message' => 'nullable|string|max:4000',
            'mode' => 'nullable|string|in:fast,deep',
            'history' => 'nullable|array|max:12',
            'history.*.role' => 'nullable|string|max:20',
            'history.*.content' => 'nullable|string|max:4000',
            'history.*.text' => 'nullable|string|max:4000',
        ]);

        $prompt = trim((string) ($validated['prompt'] ?? $validated['message'] ?? ''));

        if ($prompt === '') {
            return response()->json([
                'ok' => false,
                'message' => 'Please enter a message for AI Chief of Staff.',
                'reply' => 'Please enter a message for AI Chief of Staff.',
            ], 422);
        }

        try {
            $result = $service->ask(
                prompt: $prompt,
                mode: (string) ($validated['mode'] ?? 'fast'),
                history: is_array($validated['history'] ?? null) ? $validated['history'] : []
            );

            return response()->json($result);
        } catch (\Throwable $e) {
            Log::warning('AI Chief of Staff chat endpoint handled unexpected error gracefully.', [
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'ok' => true,
                'reply' => 'AI Chief of Staff encountered a temporary issue reaching the assistant service. Please try your question again in a moment.',
                'mode' => (string) ($validated['mode'] ?? 'fast'),
                'ai_live' => false,
                'tools_used' => [],
                'tool_badges' => [],
                'whatsapp_action' => null,
            ], 200);
        }
    }

    /**
     * Read-only JSON telemetry snapshot endpoint (Admin-only).
     */
    public function telemetry(Request $request, LaleenCommandCenterService $service)
    {
        abort_unless(
            $request->user()?->isAdmin(),
            403,
            'You do not have permission to access this section.'
        );

        try {
            $telemetry = $service->getLiveTelemetrySnapshot();
        } catch (\Throwable $e) {
            Log::warning('AI Chief of Staff telemetry endpoint fallback activated.', [
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ]);
            $telemetry = [];
        }

        return response()->json([
            'status' => 'online',
            'read_only' => true,
            'telemetry' => $telemetry,
        ]);
    }
}
