<?php

namespace App\Http\Controllers;

use App\Models\EaManagementThread;
use App\Services\Ea\EaManagementChatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

/**
 * Staff-facing EA Management Accountability Inbox (`/ea-management`).
 *
 * Strictly enforces:
 * - Users see ONLY their own assigned `staff_user_id === auth()->id()` threads.
 * - Strictly excludes ALL `is_test = true` simulator threads.
 * - No open-ended "New AI Chat" sandbox — staff can only reply to assigned EA threads
 *   or open a structured "Report a Blocker" thread.
 */
class EaManagementInboxController extends Controller
{
    public function index(Request $request, EaManagementChatService $chatService): View
    {
        $user = $request->user();
        $selectedId = (int) $request->query('thread', 0);
        $statusFilter = strtolower(trim((string) $request->query('status', 'all')));

        $threads = collect();
        $activeThread = null;
        $statusCounts = [
            'all' => 0,
            'escalations' => 0,
            'action_required' => 0,
            'awaiting_verification' => 0,
            'escalated' => 0,
            'resolved' => 0,
        ];

        if (Schema::hasTable('ea_management_threads')) {
            $baseQuery = EaManagementThread::query()
                ->production()
                ->forStaff($user);

            $nowUtc = now();
            $allMine = (clone $baseQuery)->get(['id', 'status', 'due_at']);
            $statusCounts['all'] = $allMine->count();
            foreach ($allMine as $row) {
                if (isset($statusCounts[$row->status])) {
                    $statusCounts[$row->status]++;
                }
                if (
                    $row->status === EaManagementThread::STATUS_ESCALATED
                    || ($row->status !== EaManagementThread::STATUS_RESOLVED && $row->due_at !== null && $row->due_at->lte($nowUtc))
                ) {
                    $statusCounts['escalations']++;
                }
            }

            $listQuery = (clone $baseQuery)
                ->with(['staffUser:id,name,role,additional_roles', 'relatedTask:id,title,is_completed']);

            if ($statusFilter === 'escalations') {
                $listQuery
                    ->escalatedOrOverdue()
                    ->orderByRaw("CASE status WHEN 'escalated' THEN 0 ELSE 1 END ASC")
                    ->orderBy('due_at')
                    ->orderByDesc('updated_at');
            } else {
                $listQuery->inboxOrdered();
                if (in_array($statusFilter, [
                    EaManagementThread::STATUS_ACTION_REQUIRED,
                    EaManagementThread::STATUS_AWAITING_VERIFICATION,
                    EaManagementThread::STATUS_ESCALATED,
                    EaManagementThread::STATUS_RESOLVED,
                ], true)) {
                    $listQuery->where('status', $statusFilter);
                }
            }

            $threads = $listQuery->limit(50)->get();

            if ($selectedId > 0) {
                $activeThread = EaManagementThread::query()
                    ->production()
                    ->forStaff($user)
                    ->with(['staffUser:id,name,role,additional_roles', 'messages.senderUser:id,name', 'relatedTask:id,title,is_completed,due_at'])
                    ->find($selectedId);
            }

            if (! $activeThread && $threads->isNotEmpty()) {
                $activeThread = EaManagementThread::query()
                    ->production()
                    ->forStaff($user)
                    ->with(['staffUser:id,name,role,additional_roles', 'messages.senderUser:id,name', 'relatedTask:id,title,is_completed,due_at'])
                    ->find($threads->first()->id);
            }
        }

        $scopedTelemetry = $chatService->buildRoleScopedTelemetry($user);
        $liveVerification = $activeThread
            ? $chatService->verifyThreadCompletion($activeThread, $user)
            : null;

        return view('ea-management.index', [
            'threads' => $threads,
            'activeThread' => $activeThread,
            'statusFilter' => $statusFilter,
            'statusCounts' => $statusCounts,
            'scopedTelemetry' => $scopedTelemetry,
            'liveVerification' => $liveVerification,
        ]);
    }

    public function show(Request $request, EaManagementThread $thread): RedirectResponse
    {
        $this->authorizeStaffThreadAccess($request, $thread);

        return redirect()->route('portal.profile', ['tab' => 'ea_inbox', 'thread' => $thread->id]);
    }

    public function reply(
        Request $request,
        EaManagementThread $thread,
        EaManagementChatService $chatService
    ): JsonResponse|RedirectResponse {
        $this->authorizeStaffThreadAccess($request, $thread);

        $validated = $request->validate([
            'body' => ['required', 'string', 'min:1', 'max:2500'],
        ]);

        $res = $chatService->handleStaffReply(
            thread: $thread,
            staffUser: $request->user(),
            replyBody: (string) $validated['body'],
            sendRealTestTelegram: false
        );

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'thread' => [
                    'id' => $res['thread']->id,
                    'status' => $res['thread']->status,
                    'status_label' => $res['thread']->statusLabel(),
                    'escalation_reason' => $res['thread']->escalation_reason,
                ],
                'staff_message' => [
                    'id' => $res['staff_message']->id,
                    'sender_type' => $res['staff_message']->sender_type,
                    'sender_label' => 'You',
                    'body' => $res['staff_message']->body,
                    'time_ast' => $res['staff_message']->metadata['sent_at_ast'] ?? '',
                ],
                'ea_message' => [
                    'id' => $res['ea_message']->id,
                    'sender_type' => $res['ea_message']->sender_type,
                    'sender_label' => 'Laleen EA',
                    'body' => $res['ea_message']->body,
                    'time_ast' => $res['ea_message']->metadata['sent_at_ast'] ?? '',
                    'db_verification' => $res['db_verification'],
                ],
            ]);
        }

        if ($request->boolean('from_portal')) {
            return redirect()
                ->route('portal.profile', ['tab' => 'ea_inbox', 'thread' => $thread->id])
                ->with('success', 'Reply sent to Laleen EA.');
        }

        return redirect()
            ->route('ea-management.index', ['thread' => $thread->id])
            ->with('success', 'Reply sent to Laleen EA.');
    }

    public function storeBlocker(Request $request, EaManagementChatService $chatService): RedirectResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'min:3', 'max:180'],
            'details' => ['required', 'string', 'min:5', 'max:2500'],
        ]);

        $res = $chatService->openStaffBlockerThread(
            staffUser: $request->user(),
            title: (string) $validated['title'],
            details: (string) $validated['details']
        );

        if ($request->boolean('from_portal')) {
            return redirect()
                ->route('portal.profile', ['tab' => 'ea_inbox', 'thread' => $res['thread']->id])
                ->with('success', 'Blocker logged with Laleen EA.');
        }

        return redirect()
            ->route('ea-management.index', ['thread' => $res['thread']->id])
            ->with('success', 'Blocker logged with Laleen EA.');
    }

    /**
     * Strict staff thread ownership & production-only isolation check.
     */
    protected function authorizeStaffThreadAccess(Request $request, EaManagementThread $thread): void
    {
        $user = $request->user();

        abort_if(
            ! $user || (bool) $thread->is_test || (int) $thread->staff_user_id !== (int) $user->id,
            403,
            'You do not have permission to access this thread.'
        );
    }
}
