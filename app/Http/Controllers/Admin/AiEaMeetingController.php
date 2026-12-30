<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AiEaMeeting;
use App\Models\TelegramConfig;
use App\Services\Ea\MeetStreamService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AiEaMeetingController extends Controller
{
    public function __construct(
        private readonly MeetStreamService $meetStream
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
     * Create a Google Meet record and dispatch MeetStream.ai ("Laleen EA (Chief of Staff)").
     */
    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $this->ensureAdmin($request);

        $validated = $request->validate([
            'meet_url' => ['required', 'string', 'max:500'],
            'title' => ['required', 'string', 'max:200'],
            'target_topic_key' => ['nullable', 'string', Rule::in(array_keys(TelegramConfig::TOPIC_KEYS))],
            'auto_create_ops_tasks' => ['nullable', 'boolean'],
            'voice_enabled' => ['nullable', 'boolean'],
        ]);

        $normalizedUrl = MeetStreamService::normalizeGoogleMeetUrl((string) $validated['meet_url']);
        if ($normalizedUrl === null) {
            if ($request->expectsJson()) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Please enter a valid Google Meet link (https://meet.google.com/...).',
                ], 422);
            }

            return redirect()->route('command-center.index', ['tab' => 'meetings'])
                ->withInput()
                ->with('error', 'Please enter a valid Google Meet link (https://meet.google.com/...).');
        }

        $meeting = AiEaMeeting::create([
            'created_by' => $request->user()?->id,
            'meet_url' => $normalizedUrl,
            'title' => trim($validated['title']),
            'status' => AiEaMeeting::STATUS_SCHEDULED,
            'provider' => 'meetstream',
            'target_topic_key' => filled($validated['target_topic_key'] ?? null) ? (string) $validated['target_topic_key'] : null,
            'auto_create_ops_tasks' => $request->boolean('auto_create_ops_tasks', false),
            'voice_enabled' => $request->has('voice_enabled') ? $request->boolean('voice_enabled') : true,
        ]);

        $dispatch = $this->meetStream->dispatchForMeeting(
            meeting: $meeting,
            enableVoiceAgent: (bool) $meeting->voice_enabled
        );
        $meeting->refresh();

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => $dispatch['ok'],
                'meeting' => $meeting,
                'bot_id' => $dispatch['bot_id'],
                'transcript_id' => $dispatch['transcript_id'],
                'voice_agent_attached' => (bool) ($dispatch['voice_agent_attached'] ?? false),
                'error' => $dispatch['error'],
            ], $dispatch['ok'] ? 200 : 422);
        }

        if (! $dispatch['ok']) {
            return redirect()->route('command-center.index', ['tab' => 'meetings'])
                ->with('error', 'Meeting saved, but MeetStream.ai dispatch failed: ' . ($dispatch['error'] ?: 'Unknown error'));
        }

        $voiceNote = ! empty($dispatch['voice_agent_attached']) ? ' · MIA Voice Agent active' : '';

        return redirect()->route('command-center.index', ['tab' => 'meetings'])
            ->with('success', "Dispatched Laleen EA (Chief of Staff) to \"{$meeting->title}\" via MeetStream.ai (Bot {$dispatch['bot_id']}{$voiceNote}).");
    }

    /**
     * Ask the active MeetStream.ai bot to leave the call (`GET /bots/{bot_id}/remove_bot`).
     */
    public function leave(Request $request, AiEaMeeting $meeting): JsonResponse|RedirectResponse
    {
        $this->ensureAdmin($request);

        $botId = $meeting->botId();
        if (! $botId) {
            $msg = 'This meeting does not have an active MeetStream bot ID.';

            return $request->expectsJson()
                ? response()->json(['ok' => false, 'message' => $msg], 422)
                : redirect()->route('command-center.index', ['tab' => 'meetings'])->with('error', $msg);
        }

        $res = $this->meetStream->removeBot($botId);
        if ($res['ok']) {
            $meeting->update(['status' => AiEaMeeting::STATUS_PROCESSING]);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => $res['ok'],
                'message' => $res['ok'] ? 'Requested MeetStream bot to leave the call.' : ($res['error'] ?: 'Could not remove bot.'),
            ], $res['ok'] ? 200 : 422);
        }

        return redirect()->route('command-center.index', ['tab' => 'meetings'])
            ->with($res['ok'] ? 'success' : 'error', $res['ok'] ? 'Requested Laleen EA to leave the call.' : ($res['error'] ?: 'Could not remove bot.'));
    }

    /**
     * Send or resend a completed meeting's executive brief & action items to Owner DM (+ optional HQ topic).
     */
    public function sendSummary(Request $request, AiEaMeeting $meeting): JsonResponse|RedirectResponse
    {
        $this->ensureAdmin($request);

        $res = $this->meetStream->sendSummaryToTelegram($meeting, force: true);

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => $res['ok'],
                'owner_sent' => $res['owner_sent'],
                'topic_sent' => $res['topic_sent'],
                'message' => $res['ok'] ? 'Meeting brief sent to Telegram.' : ($res['error'] ?: 'Could not deliver brief.'),
            ], $res['ok'] ? 200 : 422);
        }

        return redirect()->route('command-center.index', ['tab' => 'meetings'])
            ->with($res['ok'] ? 'success' : 'error', $res['ok'] ? 'Meeting brief sent to Owner DM.' : ($res['error'] ?: 'Could not deliver meeting brief.'));
    }

    /**
     * Open tracked EA Management Inbox threads from extracted meeting action items.
     */
    public function createOpsTasks(Request $request, AiEaMeeting $meeting): JsonResponse|RedirectResponse
    {
        $this->ensureAdmin($request);

        $res = $this->meetStream->createOpsTasksFromMeeting($meeting);

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'created_count' => $res['created_count'],
                'task_ids' => $res['task_ids'],
                'thread_ids' => $res['thread_ids'] ?? $res['task_ids'],
            ]);
        }

        return redirect()->route('command-center.index', ['tab' => 'meetings'])
            ->with('success', $res['created_count'] > 0
                ? "Opened {$res['created_count']} EA Inbox thread(s) from \"{$meeting->title}\"."
                : 'All extracted action items are already in the EA Management Inbox.');
    }

    public function destroy(Request $request, AiEaMeeting $meeting): RedirectResponse
    {
        $this->ensureAdmin($request);

        $title = $meeting->title;
        $meeting->delete();

        return redirect()->route('command-center.index', ['tab' => 'meetings'])
            ->with('success', "Removed meeting record \"{$title}\".");
    }
}
