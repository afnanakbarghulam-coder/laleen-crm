<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AiEaVoiceSession;
use App\Services\Ea\GeminiLiveVoiceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class AiEaVoiceController extends Controller
{
    public function __construct(
        private readonly GeminiLiveVoiceService $voiceService
    ) {
    }

    protected function ensureAdmin(Request $request): void
    {
        abort_unless(
            $request->user()?->isAdmin(),
            403,
            'You do not have permission to access this section.'
        );
    }

    /**
     * Mint a short-lived ephemeral token & WebRTC session config for `gemini-live-1` (`Nika`).
     * `GEMINI_API_KEY` is never returned to the browser.
     */
    public function createSession(Request $request): JsonResponse
    {
        $this->ensureAdmin($request);

        $res = $this->voiceService->createEphemeralSession($request->user());

        if (! ($res['ok'] ?? false)) {
            return response()->json([
                'ok' => false,
                'message' => $res['error'] ?? 'Could not create Gemini Live voice session.',
            ], 422);
        }

        return response()->json($res);
    }

    /**
     * Execute a live CRM function call forwarded from the browser during a `gemini-live-1` voice call.
     */
    public function executeTool(Request $request): JsonResponse
    {
        $this->ensureAdmin($request);

        $validated = $request->validate([
            'tool' => ['required', 'string', 'max:80'],
            'arguments' => ['nullable', 'array'],
            'voice_session_id' => ['nullable', 'integer', 'exists:ai_ea_voice_sessions,id'],
            'call_id' => ['nullable', 'string', 'max:160'],
        ]);

        $session = ! empty($validated['voice_session_id'])
            ? AiEaVoiceSession::find((int) $validated['voice_session_id'])
            : null;

        $result = $this->voiceService->executeTool(
            toolName: (string) $validated['tool'],
            arguments: is_array($validated['arguments'] ?? null) ? $validated['arguments'] : [],
            session: $session,
            actor: $request->user()
        );

        return response()->json([
            'ok' => (bool) ($result['ok'] ?? true),
            'call_id' => $validated['call_id'] ?? null,
            'tool' => $validated['tool'],
            'result' => $result,
        ]);
    }

    /**
     * Auto-save full bilingual transcript, generate executive call summary + action items on hang-up.
     */
    public function completeSession(Request $request, AiEaVoiceSession $voiceSession): JsonResponse
    {
        $this->ensureAdmin($request);

        $validated = $request->validate([
            'transcript' => ['nullable', 'array', 'max:5000'],
            'transcript.*.source' => ['nullable', 'string', 'max:32'],
            'transcript.*.speaker' => ['nullable', 'string', 'max:120'],
            'transcript.*.text' => ['nullable', 'string', 'max:16000'],
            'transcript.*.ts' => ['nullable', 'string', 'max:32'],
            'duration_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'status' => ['nullable', 'string', 'in:completed,cancelled,failed'],
            'auto_send_dm' => ['nullable', 'boolean'],
        ]);

        $updated = $this->voiceService->finalizeSession(
            session: $voiceSession,
            transcript: is_array($validated['transcript'] ?? null) ? $validated['transcript'] : [],
            durationSeconds: (int) ($validated['duration_seconds'] ?? 0),
            status: (string) ($validated['status'] ?? AiEaVoiceSession::STATUS_COMPLETED),
            actor: $request->user()
        );

        $savedTranscript = is_array($updated->transcript_json) ? $updated->transcript_json : [];
        $dmSent = false;
        $dmError = null;

        // Auto-deliver Executive Summary + Action Items + Full Transcript to Owner DM when requested
        // and real transcript lines were captured (never auto-spam Telegram with empty transcript briefs).
        if (! empty($validated['auto_send_dm']) && ! empty($savedTranscript) && $updated->sent_to_owner_at === null) {
            $dmRes = $this->voiceService->sendSummaryToOwnerDm($updated);
            $dmSent = (bool) ($dmRes['ok'] ?? false);
            $dmError = $dmRes['error'] ?? null;
            $updated = $updated->fresh();
        }

        $callerIdentity = GeminiLiveVoiceService::resolveCallerIdentity($request->user() ?? $updated->user);

        return response()->json([
            'ok' => true,
            'session' => [
                'id' => $updated->id,
                'status' => $updated->status,
                'duration' => $updated->formattedDuration(),
                'caller_name' => $callerIdentity['name'],
                'caller_role' => $callerIdentity['role'],
                'caller_speaker_label' => $callerIdentity['speaker_label'],
                'transcript_turns' => count($savedTranscript),
                'transcript' => $savedTranscript,
                'summary' => $updated->summary,
                'action_items' => $updated->action_items_json ?? [],
                'dm_sent' => $dmSent,
                'dm_error' => $dmError,
                'send_dm_endpoint' => route('ai-ea.voice.send-dm', $updated),
                'create_ops_endpoint' => route('ai-ea.voice.create-ops', $updated),
            ],
        ]);
    }

    /**
     * 1-click "Send Summary to Owner DM" on Telegram.
     */
    public function sendSummaryToOwnerDm(Request $request, AiEaVoiceSession $voiceSession): JsonResponse|RedirectResponse
    {
        $this->ensureAdmin($request);

        $res = $this->voiceService->sendSummaryToOwnerDm($voiceSession);

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => $res['ok'],
                'message' => $res['ok']
                    ? 'Voice call summary sent to Owner DM.'
                    : ($res['error'] ?: 'Failed to send summary to Owner DM.'),
            ], $res['ok'] ? 200 : 422);
        }

        return redirect()->route('command-center.index', ['tab' => 'voice'])
            ->with($res['ok'] ? 'success' : 'error', $res['ok'] ? 'Voice call summary sent to Owner DM.' : ($res['error'] ?: 'Could not deliver Telegram DM.'));
    }

    /**
     * Open tracked EA Management Inbox threads from a saved voice session's action items.
     */
    public function createOpsTasks(Request $request, AiEaVoiceSession $voiceSession): JsonResponse|RedirectResponse
    {
        $this->ensureAdmin($request);

        $res = $this->voiceService->createOpsTasksFromSession($voiceSession);

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'created_count' => $res['created_count'],
                'task_ids' => $res['task_ids'],
                'thread_ids' => $res['thread_ids'] ?? $res['task_ids'],
                'message' => $res['created_count'] > 0
                    ? "Opened {$res['created_count']} EA Inbox thread(s)."
                    : 'All action items from this call are already in the EA Management Inbox.',
            ]);
        }

        return redirect()->route('command-center.index', ['tab' => 'voice'])
            ->with('success', $res['created_count'] > 0 ? "Opened {$res['created_count']} EA Inbox thread(s)." : 'All action items already sent to EA Inbox.');
    }
}
