<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Admin\AiEaAdminController;
use App\Models\AiEaMeeting;
use App\Models\AiEaVoiceSession;
use App\Models\EaExecutiveMemory;
use App\Models\EaManagementThread;
use App\Models\TelegramConfig;
use App\Models\User;
use App\Services\Ea\EaChainOfCommandResolver;
use App\Services\Ea\EaChatThreadService;
use App\Services\Ea\EaExecutiveMemoryService;
use App\Services\Ea\EaManagementChatService;
use App\Services\Ea\EaRosterAndKpiTelemetryService;
use App\Services\Ea\GeminiLiveVoiceService;
use App\Services\Ea\MeetStreamService;
use App\Services\LaleenCommandCenterService;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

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

        $rawTab = strtolower(trim((string) $request->query('tab', 'voice')));
        $autoOpenInlineChat = in_array($rawTab, ['chat', 'assistant'], true);
        $normalizedTab = $autoOpenInlineChat ? 'voice' : $rawTab;
        $activeTab = in_array($normalizedTab, ['voice', 'meetings', 'oversight', 'bot'], true) ? $normalizedTab : 'voice';

        $apiKey = trim((string) (config('services.gemini.api_key') ?: config('services.gemini.key')));
        $aiConfigured = $apiKey !== '';
        $commandModel = (string) config('services.gemini.command_model', config('services.gemini.model', 'gemini-helium'));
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

        $oversightData = $this->buildOversightViewData($request, $activeTab === 'oversight');
        $activeExecutiveMemories = app(EaExecutiveMemoryService::class)->activeMemories(50);

        $chatThreadService = app(EaChatThreadService::class);
        $loadAssistantChat = $activeTab === 'voice' && $request->user();
        $chatThreads = $loadAssistantChat
            ? $chatThreadService->listThreads($request->user(), 40)
            : collect();
        $initialChatThread = $loadAssistantChat
            ? $chatThreadService->latestActiveThread($request->user())
            : null;

        return view('command-center.index', array_merge($eaData, $oversightData, [
            'activeTab' => $activeTab,
            'autoOpenInlineChat' => $autoOpenInlineChat,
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
            'activeExecutiveMemories' => $activeExecutiveMemories,
            'executiveMemoryCategories' => EaExecutiveMemory::CATEGORIES,
            'autonomousFollowupEnabled' => TelegramConfig::isAutonomousFollowupEnabled(),
            'initialChatThreads' => $chatThreads->map(fn ($t) => $t->toApiSummaryArray())->values()->all(),
            'initialActiveThread' => $initialChatThread ? $initialChatThread->toApiSummaryArray() : null,
            'initialActiveMessages' => $initialChatThread
                ? $initialChatThread->messages->map(fn ($m) => $m->toApiArray())->values()->all()
                : [],
        ]));
    }

    /**
     * Build live Team Oversight & Admin Role Simulator view data cleanly with zero external API calls.
     *
     * @return array<string, mixed>
     */
    protected function buildOversightViewData(Request $request, bool $isActiveTab): array
    {
        $hasTables = Schema::hasTable('ea_management_threads') && Schema::hasTable('ea_management_messages');
        $escalatedCount = $hasTables
            ? EaManagementThread::query()->production()->escalatedOrOverdue()->count()
            : 0;

        if (! $isActiveTab || ! $hasTables) {
            return [
                'oversightEscalatedCount' => $escalatedCount,
            ];
        }

        $rawView = strtolower(trim((string) $request->query('view', 'live')));
        $oversightView = in_array($rawView, ['live', 'escalations', 'simulator'], true) ? $rawView : 'live';
        $statusFilter = $oversightView === 'escalations'
            ? 'escalations'
            : strtolower(trim((string) $request->query('status', 'all')));
        $staffFilter = (int) $request->query('staff_id', 0);

        $rosterService = app(EaRosterAndKpiTelemetryService::class);
        $chainOfCommand = app(EaChainOfCommandResolver::class);
        $chatService = app(EaManagementChatService::class);
        $activeRoster = $rosterService->activeRoster();

        // Direct Reports First (Chain of Command): Scope Simulator staff picker to EA's 6 direct reports
        // (Laden Khan, Ahana, Rhea, Ayan, Minal Abid Hussain, Shaukat Ansari) with concise department labels.
        $directReportIds = $chainOfCommand->directReportUsers()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $roleSortOrder = [
            'sales_coordinator' => 1,
            'salon_manager' => 2,
            'marketing_specialist' => 3,
            'social_media_agent' => 4,
            'legal_team' => 5,
            'manager' => 6,
        ];

        $formatSimOption = static function (array $u) use ($roleSortOrder): array {
            $roles = (array) ($u['roles'] ?? []);
            $branchKey = strtolower(trim((string) ($u['branch_key'] ?? '')));
            $nameLower = strtolower((string) ($u['name'] ?? ''));
            $isBranchMgr = in_array('salon_manager', $roles, true) || in_array('manager', $roles, true);
            $isWakrah = str_contains($branchKey, 'wakrah') || str_contains($nameLower, 'rhea');
            $deptTag = match (true) {
                in_array('sales_coordinator', $roles, true) => 'Sales & CS',
                $isBranchMgr && $isWakrah => 'Al Wakrah',
                $isBranchMgr => 'Old Airport',
                in_array('marketing_specialist', $roles, true) => 'Paid Ads',
                in_array('social_media_agent', $roles, true) => 'Social Media',
                in_array('legal_team', $roles, true) => 'Legal',
                default => (string) (($u['role_labels'][0] ?? null) ?: 'Staff'),
            };
            $rank = 99;
            foreach ($roles as $r) {
                if (isset($roleSortOrder[$r])) {
                    $rank = min($rank, $roleSortOrder[$r]);
                }
            }

            return array_merge($u, [
                'dept_tag' => $deptTag,
                '_sort_rank' => $rank,
            ]);
        };

        $simulatorStaffOptions = collect($activeRoster['crm_users'])
            ->filter(fn (array $u) => in_array((int) ($u['user_id'] ?? 0), $directReportIds, true))
            ->map($formatSimOption)
            ->sort(function (array $a, array $b): int {
                if ($a['_sort_rank'] !== $b['_sort_rank']) {
                    return $a['_sort_rank'] <=> $b['_sort_rank'];
                }

                return strcasecmp((string) $a['name'], (string) $b['name']);
            })
            ->values()
            ->all();

        // Fallback: if 0 direct reports exist in a minimal test DB, allow non-admin CRM users
        if (empty($simulatorStaffOptions)) {
            $simulatorStaffOptions = collect($activeRoster['crm_users'])
                ->filter(fn (array $u) => ! in_array('admin', (array) ($u['roles'] ?? []), true))
                ->map($formatSimOption)
                ->values()
                ->all();
        }
        if (empty($simulatorStaffOptions)) {
            $simulatorStaffOptions = collect($activeRoster['crm_users'])->map($formatSimOption)->values()->all();
        }

        // Live production threads — mutually exclusive buckets:
        // All = Action Required (within SLA) + Escalations (breached SLA / escalated) + Resolved
        $nowUtc = now();
        $allLive = EaManagementThread::query()->production()->get(['id', 'status', 'due_at']);
        $escalationsCombinedCount = $allLive->filter(fn (EaManagementThread $t) => $t->isEffectivelyEscalated($nowUtc))->count();
        $actionRequiredWithinSlaCount = $allLive->filter(fn (EaManagementThread $t) => $t->isPendingWithinSla($nowUtc))->count();
        $overdueOnlyCount = $allLive->filter(fn (EaManagementThread $t) => $t->isOverdue($nowUtc))->count();
        $resolvedCount = $allLive->where('status', EaManagementThread::STATUS_RESOLVED)->count();

        $liveStatusCounts = [
            'all' => $allLive->count(),
            'escalations' => $escalationsCombinedCount,
            'escalated' => $allLive->where('status', EaManagementThread::STATUS_ESCALATED)->count(),
            'overdue' => $overdueOnlyCount,
            'action_required' => $actionRequiredWithinSlaCount,
            'awaiting_verification' => $allLive->where('status', EaManagementThread::STATUS_AWAITING_VERIFICATION)->count(),
            'resolved' => $resolvedCount,
        ];

        $liveQuery = EaManagementThread::query()
            ->production()
            ->with(['staffUser:id,name,role,additional_roles', 'staffUser.staff:id,user_id,branch', 'latestMessage', 'relatedTask:id,title,is_completed']);

        if ($oversightView === 'escalations' || $statusFilter === 'escalations') {
            $liveQuery
                ->escalatedOrOverdue()
                ->orderByRaw("CASE status WHEN 'escalated' THEN 0 ELSE 1 END ASC")
                ->orderBy('due_at')
                ->orderByDesc('updated_at');
        } elseif ($statusFilter === EaManagementThread::STATUS_ACTION_REQUIRED) {
            $liveQuery
                ->pendingWithinSla()
                ->inboxOrdered();
        } else {
            $liveQuery->inboxOrdered();
            if (in_array($statusFilter, [
                EaManagementThread::STATUS_ESCALATED,
                EaManagementThread::STATUS_AWAITING_VERIFICATION,
                EaManagementThread::STATUS_RESOLVED,
            ], true)) {
                $liveQuery->where('status', $statusFilter);
            }
        }

        if ($staffFilter > 0) {
            $liveQuery->where('staff_user_id', $staffFilter);
        }

        $liveThreads = $liveQuery->limit(200)->get();

        // Build urgency-sorted collapsible staff groups for the streamlined left rail:
        //  - Inside each group: Escalated (0) -> Action Required / Pending (1) -> Resolved (2), then earliest due_at.
        //  - Across groups: most Escalated first -> most Pending first -> total count -> alphabetical name.
        $rosterBranchByUserId = collect($activeRoster['crm_users'] ?? [])
            ->mapWithKeys(fn (array $u) => [(int) $u['user_id'] => (string) ($u['branch_key'] ?? '')])
            ->all();

        $liveStaffGroups = $liveThreads
            ->groupBy('staff_user_id')
            ->map(function ($groupThreads, $staffUserId) use ($nowUtc, $rosterBranchByUserId): array {
                /** @var \Illuminate\Support\Collection<int, EaManagementThread> $groupThreads */
                $staffUser = $groupThreads->first()?->staffUser;
                $name = trim((string) ($staffUser?->name ?? 'Staff'));
                $nameParts = array_values(array_filter(preg_split('/\s+/', $name) ?: []));
                $initials = count($nameParts) >= 2
                    ? strtoupper(mb_substr($nameParts[0], 0, 1) . mb_substr($nameParts[1], 0, 1))
                    : strtoupper(mb_substr($name !== '' ? $name : 'S', 0, 1));

                $roles = $staffUser ? $staffUser->allRoles() : [];
                $isOwnerGroup = $staffUser && ($staffUser->isAdmin() || in_array('admin', $roles, true) || in_array('owner', $roles, true));
                $ownerRoleLabel = EaRosterAndKpiTelemetryService::isCoOwnerName($name) ? 'Co-Owner' : 'Owner';
                $displayName = $isOwnerGroup
                    ? "{$ownerRoleLabel} (" . ($name !== '' ? $name : 'Admin') . ')'
                    : ($name !== '' ? $name : 'Staff');

                $branchKey = strtolower(trim((string) ($rosterBranchByUserId[(int) $staffUserId] ?? ($staffUser?->staff?->branch ?? ''))));
                $isBranchMgr = in_array('salon_manager', $roles, true) || in_array('manager', $roles, true);
                $isWakrah = str_contains($branchKey, 'wakrah') || str_contains(strtolower($name), 'rhea');
                $deptTag = match (true) {
                    $isOwnerGroup => 'Executive',
                    $isBranchMgr && $isWakrah => 'Al Wakrah',
                    $isBranchMgr => 'Old Airport',
                    in_array('sales_coordinator', $roles, true) => 'Sales & CS',
                    in_array('marketing_specialist', $roles, true) => 'Paid Ads',
                    in_array('social_media_agent', $roles, true) => 'Social Media',
                    in_array('legal_team', $roles, true) => 'Legal',
                    in_array('agent', $roles, true) => 'Chat Agent',
                    default => ($staffUser ? (User::ROLES[$roles[0] ?? ''] ?? 'Staff') : 'Staff'),
                };

                $sortedThreads = $groupThreads
                    ->sort(function (EaManagementThread $a, EaManagementThread $b) use ($nowUtc): int {
                        $rankA = $a->isEffectivelyEscalated($nowUtc) ? 0 : ($a->status === EaManagementThread::STATUS_RESOLVED ? 2 : 1);
                        $rankB = $b->isEffectivelyEscalated($nowUtc) ? 0 : ($b->status === EaManagementThread::STATUS_RESOLVED ? 2 : 1);
                        if ($rankA !== $rankB) {
                            return $rankA <=> $rankB;
                        }
                        $dueA = $a->due_at?->getTimestamp() ?? PHP_INT_MAX;
                        $dueB = $b->due_at?->getTimestamp() ?? PHP_INT_MAX;
                        if ($dueA !== $dueB) {
                            return $dueA <=> $dueB;
                        }

                        return (int) $b->id <=> (int) $a->id;
                    })
                    ->values();

                $escCount = $sortedThreads->filter(fn (EaManagementThread $t) => $t->isEffectivelyEscalated($nowUtc))->count();
                $pendCount = $sortedThreads->filter(fn (EaManagementThread $t) => $t->isPendingWithinSla($nowUtc))->count();
                $resCount = $sortedThreads->where('status', EaManagementThread::STATUS_RESOLVED)->count();

                return [
                    'staff_user_id' => (int) $staffUserId,
                    'staff_name' => $displayName,
                    'raw_name' => $name !== '' ? $name : 'Staff',
                    'is_owner' => $isOwnerGroup,
                    'initials' => $initials,
                    'dept_tag' => $deptTag,
                    'total_count' => $sortedThreads->count(),
                    'escalated_count' => $escCount,
                    'pending_count' => $pendCount,
                    'resolved_count' => $resCount,
                    'threads' => $sortedThreads,
                ];
            })
            ->sort(function (array $a, array $b): int {
                if ($a['escalated_count'] !== $b['escalated_count']) {
                    return $b['escalated_count'] <=> $a['escalated_count'];
                }
                if ($a['pending_count'] !== $b['pending_count']) {
                    return $b['pending_count'] <=> $a['pending_count'];
                }
                if ($a['total_count'] !== $b['total_count']) {
                    return $b['total_count'] <=> $a['total_count'];
                }

                return strcasecmp($a['staff_name'], $b['staff_name']);
            })
            ->values();

        $firstGroup = $liveStaffGroups->first();
        $defaultFirstThreadId = (int) (is_array($firstGroup)
            ? ($firstGroup['threads']->first()?->id ?? 0)
            : ($liveThreads->first()?->id ?? 0));
        $selectedLiveId = (int) $request->query('thread', 0);
        $activeLiveThread = $selectedLiveId > 0
            ? EaManagementThread::query()->production()->with(['staffUser.staff:id,user_id,branch', 'messages.senderUser:id,name', 'relatedTask'])->find($selectedLiveId)
            : ($defaultFirstThreadId > 0
                ? EaManagementThread::query()->production()->with(['staffUser.staff:id,user_id,branch', 'messages.senderUser:id,name', 'relatedTask'])->find($defaultFirstThreadId)
                : null);

        // Simulator Test Mode threads (`is_test = true`)
        $testThreads = EaManagementThread::query()
            ->testMode()
            ->with(['staffUser:id,name,role,additional_roles', 'latestMessage'])
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        $selectedSimId = (int) $request->query('sim_thread', 0);
        $activeSimThread = $selectedSimId > 0
            ? EaManagementThread::query()->testMode()->with(['staffUser', 'messages.senderUser:id,name', 'relatedTask'])->find($selectedSimId)
            : ($testThreads->isNotEmpty()
                ? EaManagementThread::query()->testMode()->with(['staffUser', 'messages.senderUser:id,name', 'relatedTask'])->find($testThreads->first()->id)
                : null);

        $selectedSimStaffId = (int) $request->query('sim_staff', $activeSimThread?->staff_user_id ?? ($simulatorStaffOptions[0]['user_id'] ?? 0));
        $simInspector = null;
        if ($activeSimThread && $activeSimThread->staffUser) {
            $simTelemetry = $chatService->buildRoleScopedTelemetry($activeSimThread->staffUser);
            $simVerification = $chatService->verifyThreadCompletion($activeSimThread, $activeSimThread->staffUser);
            $lastMeta = $activeSimThread->latestEaMetadata();
            $tgPreview = $lastMeta['telegram_escalation_preview'] ?? null;
            if ($tgPreview === null) {
                $previewReason = $activeSimThread->escalation_reason ?: 'If unresolved >2h or past deadline, EA sends this 3-line pager to Afnan.';
                $previewHtml = $chatService->formatOwnerEscalationHtml($activeSimThread, $activeSimThread->staffUser, $previewReason);
                $tgPreview = [
                    'html' => $previewHtml,
                    'plain_lines' => array_values(array_filter(array_map(
                        static fn (string $line) => trim(strip_tags(html_entity_decode($line, ENT_QUOTES, 'UTF-8'))),
                        explode("\n", $previewHtml)
                    ))),
                    'sent' => false,
                    'dry_run' => true,
                    'triggered' => false,
                ];
            } else {
                $tgPreview['triggered'] = true;
            }

            $simInspector = [
                'staff_name' => $activeSimThread->staffUser->name,
                'role_scope' => $simTelemetry['scope_boundary'],
                'db_verification' => $simVerification,
                'thread_status' => $activeSimThread->status,
                'thread_status_label' => $activeSimThread->statusLabel(),
                'escalation_reason' => $activeSimThread->escalation_reason,
                'telegram_preview' => $tgPreview,
                'last_guardrail' => $lastMeta['guardrail_triggered'] ?? null,
            ];
        }

        // Precompute role-aware KPI / Non-KPI / General Simulator scenarios for each selectable direct report
        $simOptionUserIds = array_values(array_unique(array_filter(array_column($simulatorStaffOptions, 'user_id'))));
        $simOptionUsers = ! empty($simOptionUserIds)
            ? User::query()->whereIn('id', $simOptionUserIds)->get()->keyBy('id')
            : collect();
        $simulatorScenariosByUserId = [];
        foreach ($simulatorStaffOptions as $opt) {
            $uid = (int) ($opt['user_id'] ?? 0);
            $uModel = $simOptionUsers->get($uid);
            if ($uModel) {
                $simulatorScenariosByUserId[$uid] = $chatService->scenariosGroupedForUser($uModel);
            }
        }
        $selectedSimScenarioGroups = $simulatorScenariosByUserId[$selectedSimStaffId]
            ?? (reset($simulatorScenariosByUserId) ?: []);

        return [
            'oversightEscalatedCount' => $escalatedCount,
            'oversightView' => $oversightView,
            'oversightStatusFilter' => $statusFilter,
            'oversightStaffFilter' => $staffFilter,
            'liveStatusCounts' => $liveStatusCounts,
            'liveThreads' => $liveThreads,
            'liveStaffGroups' => $liveStaffGroups,
            'activeLiveThread' => $activeLiveThread,
            'simulatorStaffOptions' => $simulatorStaffOptions,
            'simulatorScenarios' => EaManagementChatService::SIMULATOR_SCENARIOS,
            'simulatorScenariosByUserId' => $simulatorScenariosByUserId,
            'selectedSimScenarioGroups' => $selectedSimScenarioGroups,
            'testThreads' => $testThreads,
            'activeSimThread' => $activeSimThread,
            'selectedSimStaffId' => $selectedSimStaffId,
            'simInspector' => $simInspector,
        ];
    }

    /**
     * List the authenticated admin's persistent Assistant chat threads (newest first).
     */
    public function threads(Request $request, EaChatThreadService $threadService)
    {
        abort_unless(
            $request->user()?->isAdmin(),
            403,
            'You do not have permission to access this section.'
        );

        $threads = $threadService->listThreads($request->user(), 40);

        return response()->json([
            'ok' => true,
            'threads' => $threads->map(fn ($t) => $t->toApiSummaryArray())->values()->all(),
            'latest_thread_id' => $threads->first() ? (int) $threads->first()->id : null,
        ]);
    }

    /**
     * Create a new persistent Assistant chat thread.
     * Summarizes the previous thread (if any) and extracts durable Executive Memories first.
     */
    public function storeThread(Request $request, EaChatThreadService $threadService)
    {
        abort_unless(
            $request->user()?->isAdmin(),
            403,
            'You do not have permission to access this section.'
        );

        $validated = $request->validate([
            'title' => 'nullable|string|max:120',
            'previous_thread_id' => 'nullable|integer|min:1',
        ]);

        $created = $threadService->createThread(
            user: $request->user(),
            title: isset($validated['title']) ? (string) $validated['title'] : null,
            previousThreadId: isset($validated['previous_thread_id']) ? (int) $validated['previous_thread_id'] : null
        );

        $activeMemoriesCount = app(EaExecutiveMemoryService::class)->activeMemories(50)->count();

        return response()->json([
            'ok' => true,
            'thread' => $created['thread']->toApiSummaryArray(),
            'messages' => [],
            'previous_thread_id' => $created['previous_thread_id'],
            'previous_summary_updated' => $created['previous_summary_updated'],
            'memories_extracted_count' => $created['memories_extracted_count'],
            'active_memories_count' => $activeMemoriesCount,
        ], 201);
    }

    /**
     * Fetch a specific owned Assistant chat thread along with all persisted messages.
     */
    public function showThread(Request $request, int $thread, EaChatThreadService $threadService)
    {
        abort_unless(
            $request->user()?->isAdmin(),
            403,
            'You do not have permission to access this section.'
        );

        $model = $threadService->findOwnedThread($request->user(), $thread, withMessages: true);

        return response()->json([
            'ok' => true,
            'thread' => $model->toApiSummaryArray(),
            'messages' => $model->messages->map(fn ($m) => $m->toApiArray())->values()->all(),
        ]);
    }

    /**
     * Persist a user prompt (text and/or up to 4 images) to an owned thread,
     * generate Laleen EA's reply with multimodal vision + cross-chat memory,
     * and persist the assistant message immediately.
     */
    public function sendThreadMessage(
        Request $request,
        int $thread,
        LaleenCommandCenterService $service,
        EaChatThreadService $threadService
    ) {
        abort_unless(
            $request->user()?->isAdmin(),
            403,
            'You do not have permission to access this section.'
        );

        if (function_exists('set_time_limit')) {
            @set_time_limit(120);
        }

        $validated = $request->validate([
            'prompt' => 'nullable|string|max:4000',
            'message' => 'nullable|string|max:4000',
            'mode' => 'nullable|string|in:fast,deep,deep_analysis',
            'retry_message_id' => 'nullable|integer|min:1',
            'is_retry' => 'nullable|boolean',
            'images' => 'nullable|array|max:' . EaChatThreadService::MAX_IMAGES_PER_MESSAGE,
            'images.*' => 'file|mimes:jpg,jpeg,png,webp|max:' . EaChatThreadService::MAX_IMAGE_SIZE_KB,
            'attachments' => 'nullable|array|max:' . EaChatThreadService::MAX_IMAGES_PER_MESSAGE,
            'attachments.*' => 'file|mimes:jpg,jpeg,png,webp|max:' . EaChatThreadService::MAX_IMAGE_SIZE_KB,
        ]);

        $prompt = trim((string) ($validated['prompt'] ?? $validated['message'] ?? ''));
        $retryMessageId = isset($validated['retry_message_id']) ? (int) $validated['retry_message_id'] : null;
        $isRetry = filter_var($validated['is_retry'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $uploadedFiles = $this->extractUploadedImages($request);

        if (count($uploadedFiles) > EaChatThreadService::MAX_IMAGES_PER_MESSAGE) {
            return response()->json([
                'ok' => false,
                'message' => 'You can attach up to ' . EaChatThreadService::MAX_IMAGES_PER_MESSAGE . ' images per message.',
                'errors' => ['images' => ['You can attach up to ' . EaChatThreadService::MAX_IMAGES_PER_MESSAGE . ' images per message.']],
            ], 422);
        }

        if ($prompt === '' && empty($uploadedFiles) && $retryMessageId === null) {
            return response()->json([
                'ok' => false,
                'message' => 'Please enter a message or attach an image for AI Chief of Staff.',
                'reply' => 'Please enter a message or attach an image for AI Chief of Staff.',
            ], 422);
        }

        $model = $threadService->findOwnedThread($request->user(), $thread);
        $mode = 'deep';

        try {
            $result = $threadService->sendMessage(
                user: $request->user(),
                thread: $model,
                prompt: $prompt,
                mode: $mode,
                commandCenter: $service,
                uploadedFiles: $uploadedFiles,
                retryMessageId: $retryMessageId,
                isRetry: $isRetry
            );

            $result['active_memories_count'] = app(EaExecutiveMemoryService::class)->activeMemories(50)->count();

            return response()->json($result);
        } catch (\Throwable $e) {
            Log::warning('AI Chief of Staff thread message endpoint handled unexpected error gracefully.', [
                'thread_id' => $model->id,
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'ok' => true,
                'reply' => 'AI Chief of Staff encountered a temporary issue reaching the assistant service. Please try your question again in a moment.',
                'mode' => $mode,
                'ai_live' => false,
                'failed' => true,
                'retryable' => true,
                'diagnostic_error' => 'Error: ' . class_basename($e) . ' — ' . \Illuminate\Support\Str::limit($e->getMessage(), 120),
                'retry_prompt' => $prompt,
                'tools_used' => [],
                'tool_badges' => [],
                'whatsapp_action' => null,
                'thread_id' => (int) $model->id,
                'thread' => $model->fresh()->toApiSummaryArray(),
            ], 200);
        }
    }

    /**
     * Serve an uploaded chat image attachment strictly to the authenticated admin who owns the thread.
     */
    public function showThreadAttachment(
        Request $request,
        int $thread,
        string $filename,
        EaChatThreadService $threadService
    ) {
        abort_unless(
            $request->user()?->isAdmin(),
            403,
            'You do not have permission to access this section.'
        );

        // Strictly verify thread ownership (returns 404 for foreign/deleted threads)
        $model = $threadService->findOwnedThread($request->user(), $thread);

        // Guard strictly against any path traversal
        if (
            $filename === ''
            || basename($filename) !== $filename
            || str_contains($filename, '..')
            || preg_match('/^[A-Za-z0-9._-]+$/', $filename) !== 1
        ) {
            abort(404);
        }

        $relativePath = EaChatThreadService::ATTACHMENT_BASE_DIR . '/' . $model->id . '/' . $filename;
        $disk = Storage::disk(EaChatThreadService::ATTACHMENT_DISK);

        if (! $disk->exists($relativePath)) {
            abort(404);
        }

        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $contentType = match ($ext) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };

        return response()->file($disk->path($relativePath), [
            'Content-Type' => $contentType,
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Delete (default) or archive (`?archive=1`) an owned Assistant chat thread.
     */
    public function destroyThread(Request $request, int $thread, EaChatThreadService $threadService)
    {
        abort_unless(
            $request->user()?->isAdmin(),
            403,
            'You do not have permission to access this section.'
        );

        $model = $threadService->findOwnedThread($request->user(), $thread);
        $archive = $request->boolean('archive', false);
        $deletedId = (int) $model->id;

        $threadService->deleteOrArchiveThread($model, $archive);

        return response()->json([
            'ok' => true,
            'deleted_id' => $deletedId,
            'archived' => $archive,
        ]);
    }

    /**
     * Process a text and/or image chat message against read-only CRM operational context (Admin-only).
     * Supports optional `thread_id` and persists turns automatically to `ea_chat_threads` / `ea_chat_messages`.
     */
    public function ask(Request $request, LaleenCommandCenterService $service, EaChatThreadService $threadService)
    {
        abort_unless(
            $request->user()?->isAdmin(),
            403,
            'You do not have permission to access this section.'
        );

        if (function_exists('set_time_limit')) {
            @set_time_limit(120);
        }

        $validated = $request->validate([
            'prompt' => 'nullable|string|max:4000',
            'message' => 'nullable|string|max:4000',
            'mode' => 'nullable|string|in:fast,deep,deep_analysis',
            'thread_id' => 'nullable|integer|min:1',
            'retry_message_id' => 'nullable|integer|min:1',
            'is_retry' => 'nullable|boolean',
            'images' => 'nullable|array|max:' . EaChatThreadService::MAX_IMAGES_PER_MESSAGE,
            'images.*' => 'file|mimes:jpg,jpeg,png,webp|max:' . EaChatThreadService::MAX_IMAGE_SIZE_KB,
            'attachments' => 'nullable|array|max:' . EaChatThreadService::MAX_IMAGES_PER_MESSAGE,
            'attachments.*' => 'file|mimes:jpg,jpeg,png,webp|max:' . EaChatThreadService::MAX_IMAGE_SIZE_KB,
            'history' => 'nullable|array|max:12',
            'history.*.role' => 'nullable|string|max:20',
            'history.*.content' => 'nullable|string|max:4000',
            'history.*.text' => 'nullable|string|max:4000',
        ]);

        $prompt = trim((string) ($validated['prompt'] ?? $validated['message'] ?? ''));
        $retryMessageId = isset($validated['retry_message_id']) ? (int) $validated['retry_message_id'] : null;
        $isRetry = filter_var($validated['is_retry'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $uploadedFiles = $this->extractUploadedImages($request);

        if (count($uploadedFiles) > EaChatThreadService::MAX_IMAGES_PER_MESSAGE) {
            return response()->json([
                'ok' => false,
                'message' => 'You can attach up to ' . EaChatThreadService::MAX_IMAGES_PER_MESSAGE . ' images per message.',
                'errors' => ['images' => ['You can attach up to ' . EaChatThreadService::MAX_IMAGES_PER_MESSAGE . ' images per message.']],
            ], 422);
        }

        if ($prompt === '' && empty($uploadedFiles) && $retryMessageId === null) {
            return response()->json([
                'ok' => false,
                'message' => 'Please enter a message for AI Chief of Staff.',
                'reply' => 'Please enter a message for AI Chief of Staff.',
            ], 422);
        }

        $mode = 'deep';
        $clientHistory = is_array($validated['history'] ?? null) ? $validated['history'] : [];
        $hasChatTables = Schema::hasTable('ea_chat_threads') && Schema::hasTable('ea_chat_messages');
        $thread = ($hasChatTables && isset($validated['thread_id']))
            ? $threadService->findOwnedThread($request->user(), (int) $validated['thread_id'])
            : null;

        try {
            if ($hasChatTables) {
                $result = $threadService->sendMessage(
                    user: $request->user(),
                    thread: $thread,
                    prompt: $prompt,
                    mode: $mode,
                    commandCenter: $service,
                    clientHistoryFallback: $clientHistory,
                    uploadedFiles: $uploadedFiles,
                    retryMessageId: $retryMessageId,
                    isRetry: $isRetry
                );
                $result['active_memories_count'] = app(EaExecutiveMemoryService::class)->activeMemories(50)->count();

                return response()->json($result);
            }

            $result = $service->ask(
                prompt: $prompt,
                mode: $mode,
                history: $clientHistory,
                actor: $request->user()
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
                'mode' => $mode,
                'ai_live' => false,
                'failed' => true,
                'retryable' => true,
                'diagnostic_error' => 'Error: ' . class_basename($e) . ' — ' . \Illuminate\Support\Str::limit($e->getMessage(), 120),
                'retry_prompt' => $prompt,
                'tools_used' => [],
                'tool_badges' => [],
                'whatsapp_action' => null,
            ], 200);
        }
    }

    /**
     * Collect uploaded image files from `images` and/or `attachments` multipart fields.
     *
     * @return list<UploadedFile>
     */
    protected function extractUploadedImages(Request $request): array
    {
        $files = [];
        foreach (['images', 'attachments'] as $key) {
            $incoming = $request->file($key);
            if ($incoming instanceof UploadedFile) {
                $files[] = $incoming;
            } elseif (is_array($incoming)) {
                foreach ($incoming as $item) {
                    if ($item instanceof UploadedFile) {
                        $files[] = $item;
                    }
                }
            }
        }

        return $files;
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
