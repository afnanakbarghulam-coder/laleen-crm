<?php

namespace App\Http\Controllers\Kpi;

use App\Http\Controllers\Controller;
use App\Models\ContentPlanImport;
use App\Models\MonthlyOffer;
use App\Models\MonthlyReelItem;
use App\Models\MonthlyStoryDay;
use App\Models\MonthlyStorySlot;
use App\Models\Service;
use App\Models\SocialContentPlan;
use App\Models\SocialMediaContentLog;
use App\Models\SocialMediaDmSpotCheck;
use App\Models\SocialMediaDriveAudit;
use App\Models\SocialMediaGraphicRequest;
use App\Models\SocialMediaInboundQuery;
use App\Models\SocialMediaInfluencerCollab;
use App\Models\SocialMediaKpiSetting;
use App\Models\User;
use App\Support\ContentCalendarBrand;
use App\Support\SocialMediaKpiScoreService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SocialMediaKpiController extends Controller
{
    private const SECTION_ROUTE_MAP = [
        'drive' => 'kpi.social-media.asset-management',
        'asset-management' => 'kpi.social-media.asset-management',
        'content' => 'kpi.social-media.content-execution',
        'content-execution' => 'kpi.social-media.content-execution',
        'dm' => 'kpi.social-media.dm-management',
        'dm-management' => 'kpi.social-media.dm-management',
        'influencers' => 'kpi.social-media.influencers',
        'inbound' => 'kpi.social-media.inbound-queries',
        'inbound-queries' => 'kpi.social-media.inbound-queries',
    ];

    public function __construct(private readonly SocialMediaKpiScoreService $scoreService)
    {
    }

    /**
     * Level 1: Minimalist Social Media KPIs Hub.
     * Redirects legacy `?section=...` links cleanly to their dedicated Level 2 module route.
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $this->requireWorkspaceAccess($user);

        $legacySection = strtolower(trim((string) $request->query('section', '')));
        if ($legacySection !== '' && isset(self::SECTION_ROUTE_MAP[$legacySection])) {
            $params = array_filter([
                'month' => $request->query('month'),
                'specialist' => $this->isManager($user) ? ($request->query('specialist') ?: $request->query('staff_id')) : null,
                'branch' => $request->query('branch'),
                'platform' => $request->query('platform'),
            ], fn ($v) => $v !== null && $v !== '');

            return redirect()->route(self::SECTION_ROUTE_MAP[$legacySection], $params);
        }

        return view('kpi.social-media.index', $this->buildSharedContext($request));
    }

    /**
     * Level 1: Minimalist Social Media Management Hub
     * (Influencer Collaborations, DM & Comment Management, Qualified Inbound Queries).
     */
    public function socialMediaManagement(Request $request)
    {
        $user = $request->user();
        $this->requireWorkspaceAccess($user);

        return view('kpi.social-media.social-media-management', $this->buildSharedContext($request));
    }

    /**
     * Level 2 — KPI 1: Asset Management (Weekly Friday Google Drive Audits, 10% Weight).
     */
    public function assetManagement(Request $request)
    {
        $this->requireWorkspaceAccess($request->user());

        return view('kpi.social-media.asset-management', $this->buildSharedContext($request));
    }

    /**
     * Level 2 — Graphic Posts (Request -> Upload Graphic -> Mark Completed workflow).
     */
    public function contentExecution(Request $request)
    {
        $this->requireWorkspaceAccess($request->user());

        $ctx = $this->buildSharedContext($request);
        $nowQatar = now('Asia/Qatar');

        $statusFilter = strtolower(trim((string) $request->query('status', 'all')));
        if (!in_array($statusFilter, ['all', 'pending', 'completed', 'overdue'], true)) {
            $statusFilter = 'all';
        }

        $allRequests = $ctx['scorecard']['records']['graphic_requests'];
        $filteredRequests = match ($statusFilter) {
            'pending' => $allRequests->filter(fn (SocialMediaGraphicRequest $r) => $r->isPendingOrRevision())->values(),
            'completed' => $allRequests->filter(fn (SocialMediaGraphicRequest $r) => $r->isCompleted())->values(),
            'overdue' => $allRequests->filter(fn (SocialMediaGraphicRequest $r) => $r->isOverdue($nowQatar))->values(),
            default => $allRequests,
        };

        $crmServices = Schema::hasTable('services')
            ? Service::query()->orderBy('name')->get(['id', 'name', 'price'])
            : collect();

        $activeOffers = Schema::hasTable('monthly_offers')
            ? MonthlyOffer::query()->where('is_active', true)->orderBy('title')->pluck('title')
            : collect();

        return view('kpi.social-media.content-execution', array_merge($ctx, [
            'statusFilter' => $statusFilter,
            'graphicRequests' => $filteredRequests,
            'allGraphicRequests' => $allRequests,
            'crmServices' => $crmServices,
            'activeOffers' => $activeOffers,
            'graphicPlatforms' => SocialMediaGraphicRequest::PLATFORMS,
            'nowQatar' => $nowQatar,
        ]));
    }

    /**
     * Level 2 — KPI 3: DM & Comment Management (Twice-Weekly Spot Checks, 15% Weight).
     */
    public function dmManagement(Request $request)
    {
        $this->requireWorkspaceAccess($request->user());

        return view('kpi.social-media.dm-management', $this->buildSharedContext($request));
    }

    /**
     * Level 2 — KPI 4: Influencer Collaborations List (2 Qualified per Branch, 20% Weight).
     */
    public function influencers(Request $request)
    {
        $this->requireWorkspaceAccess($request->user());

        $ctx = $this->buildSharedContext($request);
        $branchFilter = strtolower(trim((string) $request->query('branch', 'all')));
        if (!in_array($branchFilter, ['all', 'old_airport', 'wakrah'], true)) {
            $branchFilter = 'all';
        }

        $collabs = $ctx['scorecard']['records']['influencers'];
        if ($branchFilter !== 'all') {
            $collabs = $collabs->where('branch', $branchFilter)->values();
        }

        return view('kpi.social-media.influencers', array_merge($ctx, [
            'branchFilter' => $branchFilter,
            'influencersFiltered' => $collabs,
            'influencerPlatforms' => SocialMediaInfluencerCollab::PLATFORMS,
        ]));
    }

    /**
     * Dedicated 6-Section Influencer Collaboration Form — Create.
     */
    public function createInfluencer(Request $request)
    {
        $user = $request->user();
        $this->requireAgentMutation($user);

        $ctx = $this->buildSharedContext($request);

        return view('kpi.social-media.influencers-form', array_merge($ctx, [
            'collab' => null,
            'isEdit' => false,
            'crmServices' => $this->crmServicesForPicker(),
            'socialMediaAgents' => $ctx['agents'],
            'influencerPlatforms' => SocialMediaInfluencerCollab::PLATFORMS,
            'videoTypes' => SocialMediaInfluencerCollab::VIDEO_TYPES,
            'filmingOptions' => SocialMediaInfluencerCollab::FILMING_OPTIONS,
            'equipmentOptions' => SocialMediaInfluencerCollab::EQUIPMENT_OPTIONS,
            'expectedResultsOptions' => SocialMediaInfluencerCollab::EXPECTED_RESULTS_OPTIONS,
            'rawFootageOptions' => SocialMediaInfluencerCollab::RAW_FOOTAGE_OPTIONS,
            'brandAestheticFitOptions' => SocialMediaInfluencerCollab::BRAND_AESTHETIC_FIT_OPTIONS,
            'hairLengthOptions' => SocialMediaInfluencerCollab::HAIR_LENGTH_OPTIONS,
            'spokenLanguageOptions' => SocialMediaInfluencerCollab::SPOKEN_LANGUAGE_OPTIONS,
        ]));
    }

    /**
     * Dedicated Collaboration Brief Detail View (Approval + Branch Brief + 3-Step Verification).
     */
    public function showInfluencer(Request $request, SocialMediaInfluencerCollab $collab)
    {
        $user = $request->user();
        $this->requireWorkspaceAccess($user);

        $collab->loadMissing(['approver:id,name', 'creator:id,name', 'specialist:id,name', 'service1:id,name,price', 'service2:id,name,price', 'service3:id,name,price']);
        $request->merge(['month' => $request->query('month', $collab->month_key)]);
        $ctx = $this->buildSharedContext($request);
        $ctx['selectedMonth'] = $collab->month_key;
        $ctx['baseQuery'] = array_filter([
            'month' => $collab->month_key,
            'specialist' => ($ctx['canManage'] && $collab->specialist_id) ? $collab->specialist_id : ($ctx['baseQuery']['specialist'] ?? null),
        ], fn ($v) => $v !== null && $v !== '');

        $isOwnerOrUnassigned = $collab->specialist_id === null || (int) $collab->specialist_id === (int) $user->id;
        $canEditBrief = $ctx['canManage']
            || ($this->isAgentRole($user) && $isOwnerOrUnassigned && $collab->canBeEditedBySpecialist());
        $canEditDeliverables = $ctx['canManage']
            || ($this->isAgentRole($user) && $isOwnerOrUnassigned);
        $canDeleteBrief = $collab->isLockedForNonAdminDelete()
            ? $ctx['isAdmin']
            : $ctx['canManage'];

        return view('kpi.social-media.influencers-show', array_merge($ctx, [
            'collab' => $collab,
            'canEditBrief' => $canEditBrief,
            'canEditDeliverables' => $canEditDeliverables,
            'canDeleteBrief' => $canDeleteBrief,
            'nowQatar' => now('Asia/Qatar'),
        ]));
    }

    /**
     * Dedicated 6-Section Influencer Collaboration Form — Edit.
     */
    public function editInfluencer(Request $request, SocialMediaInfluencerCollab $collab)
    {
        $user = $request->user();
        $this->requireAgentMutation($user);
        $this->requireOwnOrManager($user, $collab->specialist_id);

        if (!$this->isManager($user) && !$collab->canBeEditedBySpecialist()) {
            abort(403, 'Approved or declined collaborations can only be edited by Admin or Operations Manager.');
        }

        $ctx = $this->buildSharedContext($request);
        $ctx['selectedMonth'] = $collab->month_key;
        $ctx['baseQuery'] = array_filter([
            'month' => $collab->month_key,
            'specialist' => ($ctx['canManage'] && $collab->specialist_id) ? $collab->specialist_id : ($ctx['baseQuery']['specialist'] ?? null),
        ], fn ($v) => $v !== null && $v !== '');

        return view('kpi.social-media.influencers-form', array_merge($ctx, [
            'collab' => $collab,
            'isEdit' => true,
            'crmServices' => $this->crmServicesForPicker(),
            'socialMediaAgents' => $ctx['agents'],
            'influencerPlatforms' => SocialMediaInfluencerCollab::PLATFORMS,
            'videoTypes' => SocialMediaInfluencerCollab::VIDEO_TYPES,
            'filmingOptions' => SocialMediaInfluencerCollab::FILMING_OPTIONS,
            'equipmentOptions' => SocialMediaInfluencerCollab::EQUIPMENT_OPTIONS,
            'expectedResultsOptions' => SocialMediaInfluencerCollab::EXPECTED_RESULTS_OPTIONS,
            'rawFootageOptions' => SocialMediaInfluencerCollab::RAW_FOOTAGE_OPTIONS,
            'brandAestheticFitOptions' => SocialMediaInfluencerCollab::BRAND_AESTHETIC_FIT_OPTIONS,
            'hairLengthOptions' => SocialMediaInfluencerCollab::HAIR_LENGTH_OPTIONS,
            'spokenLanguageOptions' => SocialMediaInfluencerCollab::SPOKEN_LANGUAGE_OPTIONS,
        ]));
    }

    /**
     * Level 2 — KPI 5: Qualified Inbound Queries (Auto-Synced From CRM Organic Social Leads, 30% Weight).
     */
    public function inboundQueries(Request $request)
    {
        $user = $request->user();
        $this->requireWorkspaceAccess($user);

        $ctx = $this->buildSharedContext($request);
        $platformFilter = strtolower(trim((string) $request->query('platform', 'all')));
        if (!in_array($platformFilter, ['all', 'instagram', 'tiktok', 'facebook'], true)) {
            $platformFilter = 'all';
        }

        $statusFilter = strtolower(trim((string) $request->query('status', 'all')));
        if (!in_array($statusFilter, ['all', 'qualified', 'pending', 'disqualified'], true)) {
            $statusFilter = 'all';
        }

        $queries = $ctx['scorecard']['records']['inbound_queries'];
        if ($platformFilter !== 'all') {
            $queries = $queries->filter(fn ($lead) => $lead->organicPlatformKey() === $platformFilter)->values();
        }
        if ($statusFilter !== 'all') {
            $queries = $queries->filter(function ($lead) use ($statusFilter): bool {
                $st = $lead->inbound_qualification_status ?: \App\Models\Lead::INBOUND_QUAL_PENDING;
                return $st === $statusFilter;
            })->values();
        }

        $canOpenLeadRow = (bool) ($user && ($user->isAdmin() || ! $user->isSocialMediaTeam()) && $user->canView('leads'));
        $canOpenLeadsModule = (bool) ($user && ($user->isAdmin() || ! $user->isSocialMediaEditor() || $user->isSocialMediaAgent()) && $user->canView('leads'));

        return view('kpi.social-media.inbound-queries', array_merge($ctx, [
            'platformFilter' => $platformFilter,
            'statusFilter' => $statusFilter,
            'filteredInboundQueries' => $queries,
            'canOpenLeadRow' => $canOpenLeadRow,
            'canOpenLeadsModule' => $canOpenLeadsModule,
        ]));
    }

    /**
     * Save monthly KPI Targets & Settings (Admin / Operations Manager ONLY).
     */
    public function saveSettings(Request $request)
    {
        $user = $request->user();
        $this->requireManager($user);

        $validated = $request->validate([
            'month_key' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'settings_scope' => ['nullable', Rule::in(['content', 'social_media_management', 'all'])],
            'monthly_videos_target' => ['nullable', 'integer', 'min:1', 'max:200'],
            'daily_stories_target' => ['nullable', 'integer', 'min:1', 'max:30'],
            'min_reels_per_week' => ['nullable', 'integer', 'min:0', 'max:50'],
            'min_stories_per_day' => ['nullable', 'integer', 'min:0', 'max:50'],
            'min_offer_stories_per_day' => ['nullable', 'integer', 'min:0', 'max:30'],
            'inbound_queries_target' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'influencers_per_branch_target' => ['nullable', 'integer', 'min:1', 'max:20'],
            'is_baseline_month' => ['nullable', 'boolean'],
            'employment_stage' => ['required', Rule::in(array_keys(SocialMediaKpiSetting::EMPLOYMENT_STAGES))],
            'working_hours' => ['nullable', 'string', 'max:120'],
            'weekly_off' => ['nullable', 'string', 'max:60'],
        ]);

        $targetUserId = !empty($validated['user_id']) ? (int) $validated['user_id'] : null;
        $scope = strtolower(trim((string) ($validated['settings_scope'] ?? 'all')));
        $existing = SocialMediaKpiSetting::where('month_key', $validated['month_key'])
            ->where(function ($q) use ($targetUserId) {
                if ($targetUserId === null) {
                    $q->whereNull('user_id');
                } else {
                    $q->where('user_id', $targetUserId);
                }
            })
            ->first();

        $effectiveFallback = $existing ?? SocialMediaKpiSetting::resolveEffective($validated['month_key'], $targetUserId);

        $payload = [
            'employment_stage' => $validated['employment_stage'],
            'working_hours' => filled($validated['working_hours'] ?? null) ? trim((string) $validated['working_hours']) : null,
            'weekly_off' => filled($validated['weekly_off'] ?? null) ? trim((string) $validated['weekly_off']) : null,
            'updated_by' => $user->id,
        ];

        if ($scope === 'content') {
            if (Schema::hasColumn('social_media_kpi_settings', 'monthly_videos_target')) {
                $payload['monthly_videos_target'] = max(1, (int) ($validated['monthly_videos_target'] ?? $effectiveFallback->monthlyVideosTarget()));
            }
            if (Schema::hasColumn('social_media_kpi_settings', 'daily_stories_target')) {
                $payload['daily_stories_target'] = max(1, (int) ($validated['daily_stories_target'] ?? $effectiveFallback->dailyStoriesTarget()));
            }
            // Preserve non-Content fields on existing row / defaults
            $payload['min_offer_stories_per_day'] = $existing ? (int) ($existing->min_offer_stories_per_day ?? 0) : 0;
            $payload['is_baseline_month'] = (bool) ($existing?->is_baseline_month ?? false);
            $payload['inbound_queries_target'] = $existing?->inbound_queries_target;
            if (Schema::hasColumn('social_media_kpi_settings', 'influencers_per_branch_target')) {
                $payload['influencers_per_branch_target'] = max(1, (int) ($existing?->influencers_per_branch_target ?? 2));
            }
        } elseif ($scope === 'social_media_management') {
            $payload['is_baseline_month'] = $request->boolean('is_baseline_month');
            $payload['inbound_queries_target'] = $validated['inbound_queries_target'] ?? null;
            if (Schema::hasColumn('social_media_kpi_settings', 'influencers_per_branch_target')) {
                $payload['influencers_per_branch_target'] = max(1, (int) ($validated['influencers_per_branch_target'] ?? 2));
            }
            // Preserve Editor targets cleanly
            if (Schema::hasColumn('social_media_kpi_settings', 'monthly_videos_target')) {
                $payload['monthly_videos_target'] = $effectiveFallback->monthlyVideosTarget();
            }
            if (Schema::hasColumn('social_media_kpi_settings', 'daily_stories_target')) {
                $payload['daily_stories_target'] = $effectiveFallback->dailyStoriesTarget();
            }
            $payload['min_offer_stories_per_day'] = $existing ? (int) ($existing->min_offer_stories_per_day ?? 0) : 0;
        } else {
            if (Schema::hasColumn('social_media_kpi_settings', 'monthly_videos_target')) {
                $payload['monthly_videos_target'] = max(1, (int) ($validated['monthly_videos_target'] ?? $effectiveFallback->monthlyVideosTarget()));
            }
            if (Schema::hasColumn('social_media_kpi_settings', 'daily_stories_target')) {
                $payload['daily_stories_target'] = max(1, (int) ($validated['daily_stories_target'] ?? $effectiveFallback->dailyStoriesTarget()));
            }
            $payload['min_reels_per_week'] = $validated['min_reels_per_week'] ?? null;
            $payload['min_stories_per_day'] = $validated['min_stories_per_day'] ?? null;
            $payload['min_offer_stories_per_day'] = (int) ($validated['min_offer_stories_per_day'] ?? 0);
            $payload['inbound_queries_target'] = $validated['inbound_queries_target'] ?? null;
            $payload['is_baseline_month'] = $request->boolean('is_baseline_month');
            if (Schema::hasColumn('social_media_kpi_settings', 'influencers_per_branch_target')) {
                $payload['influencers_per_branch_target'] = max(1, (int) ($validated['influencers_per_branch_target'] ?? 2));
            }
        }

        if ($existing) {
            $existing->update($payload);
        } else {
            SocialMediaKpiSetting::create(array_merge([
                'month_key' => $validated['month_key'],
                'user_id' => $targetUserId,
            ], $payload));
        }

        $returnTo = strtolower(trim((string) $request->input('return_to', 'content')));
        $targetRoute = $returnTo === 'social_media_management'
            ? 'marketing.social-media-management.index'
            : 'kpi.social-media.index';
        $returnSpecialist = $request->filled('return_specialist')
            ? (int) $request->input('return_specialist')
            : $targetUserId;

        return $this->redirectToModule($request, $targetRoute, $validated['month_key'], $returnSpecialist)
            ->with('success', 'Monthly Social Media KPI targets & settings saved.');
    }

    /**
     * KPI 1 — Log Friday Drive Check (Admin / Operations Manager ONLY).
     * Automatically derives `passed` from the two binary KPI rules:
     *   within_48h_sla === true AND unfiled_clips_count === 0.
     */
    public function storeDriveAudit(Request $request)
    {
        $user = $request->user();
        $this->requireManager($user);

        $validated = $request->validate([
            'audit_date' => ['required', 'date'],
            'specialist_id' => ['nullable', 'integer', 'exists:users,id'],
            'passed' => ['nullable', 'boolean'],
            'unfiled_clips_count' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'within_48h_sla' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $auditDate = Carbon::parse($validated['audit_date']);
        $monthKey = $auditDate->format('Y-m');
        $specialistId = !empty($validated['specialist_id']) ? (int) $validated['specialist_id'] : null;
        $unfiledClips = max(0, (int) ($validated['unfiled_clips_count'] ?? 0));
        $within48h = $request->has('within_48h_sla') ? $request->boolean('within_48h_sla') : true;
        $passed = $within48h && $unfiledClips === 0;

        SocialMediaDriveAudit::create([
            'audit_date' => $auditDate->toDateString(),
            'month_key' => $monthKey,
            'specialist_id' => $specialistId,
            'passed' => $passed,
            'unfiled_clips_count' => $unfiledClips,
            'within_48h_sla' => $within48h,
            'notes' => filled($validated['notes'] ?? null) ? trim((string) $validated['notes']) : null,
            'checked_by' => $user->id,
        ]);

        return $this->redirectToModule($request, 'kpi.social-media.asset-management', $monthKey, $specialistId)
            ->with('success', $passed ? 'Drive check logged (Pass).' : 'Drive check logged (Fail).');
    }

    public function destroyDriveAudit(Request $request, SocialMediaDriveAudit $audit)
    {
        $this->requireManager($request->user());

        $monthKey = $audit->month_key;
        $specialistId = $audit->specialist_id;
        $audit->delete();

        return $this->redirectToModule($request, 'kpi.social-media.asset-management', $monthKey, $specialistId)
            ->with('success', 'Drive Audit entry removed.');
    }

    /**
     * Graphic Posts — Log an on-demand offer graphic / flyer request (also backward-compatible with weekly content logs).
     */
    public function storeContentLog(Request $request)
    {
        $user = $request->user();
        $this->requireEditorMutation($user);

        $validated = $request->validate([
            'week_start' => ['required', 'date'],
            'month_key' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
            'specialist_id' => ['nullable', 'integer', 'exists:users,id'],
            'platform' => ['required', Rule::in(array_keys(SocialMediaKpiSetting::PLATFORMS))],
            'content_type' => ['nullable', Rule::in(array_keys(SocialMediaContentLog::CONTENT_TYPES))],
            'title' => ['nullable', 'string', 'max:180'],
            'branch' => ['nullable', Rule::in(array_keys(SocialMediaContentLog::BRANCHES))],
            'offer_label' => ['nullable', 'string', 'max:180'],
            'delivered_within_48h' => ['nullable', 'boolean'],
            'zero_error_accuracy' => ['nullable', 'boolean'],
            'uploaded_to_crm' => ['nullable', 'boolean'],
            'planned_count' => ['nullable', 'integer', 'min:0', 'max:500'],
            'posted_on_time_count' => ['nullable', 'integer', 'min:0', 'max:500'],
            'offer_stories_compliant_days' => ['nullable', 'integer', 'min:0', 'max:31'],
            'offer_graphics_requested' => ['nullable', 'integer', 'min:0', 'max:500'],
            'offer_graphics_on_time_error_free' => ['nullable', 'integer', 'min:0', 'max:500'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $weekStart = Carbon::parse($validated['week_start']);
        $monthKey = !empty($validated['month_key']) ? $validated['month_key'] : $weekStart->format('Y-m');
        $specialistId = $this->resolveTargetSpecialistId($user, $validated['specialist_id'] ?? null);

        $contentType = $validated['content_type'] ?? 'offer_graphic';
        $isGraphicPostRequest = ($contentType === 'offer_graphic') || filled($validated['title'] ?? null);
        $delivered48h = $request->has('delivered_within_48h') ? $request->boolean('delivered_within_48h') : true;
        $zeroError = $request->has('zero_error_accuracy') ? $request->boolean('zero_error_accuracy') : true;
        $uploadedCrm = $request->boolean('uploaded_to_crm');

        $gfxRequested = array_key_exists('offer_graphics_requested', $validated) && $validated['offer_graphics_requested'] !== null
            ? (int) $validated['offer_graphics_requested']
            : ($isGraphicPostRequest ? 1 : 0);

        $gfxOnTime = array_key_exists('offer_graphics_on_time_error_free', $validated) && $validated['offer_graphics_on_time_error_free'] !== null
            ? (int) $validated['offer_graphics_on_time_error_free']
            : ($isGraphicPostRequest ? (($delivered48h && $zeroError) ? $gfxRequested : 0) : 0);

        SocialMediaContentLog::create([
            'month_key' => $monthKey,
            'week_start' => $weekStart->toDateString(),
            'specialist_id' => $specialistId,
            'platform' => $validated['platform'],
            'content_type' => $contentType,
            'title' => filled($validated['title'] ?? null) ? trim((string) $validated['title']) : null,
            'branch' => $validated['branch'] ?? 'all',
            'offer_label' => filled($validated['offer_label'] ?? null) ? trim((string) $validated['offer_label']) : null,
            'planned_count' => (int) ($validated['planned_count'] ?? 0),
            'posted_on_time_count' => (int) ($validated['posted_on_time_count'] ?? 0),
            'offer_stories_compliant_days' => (int) ($validated['offer_stories_compliant_days'] ?? 0),
            'offer_graphics_requested' => $gfxRequested,
            'offer_graphics_on_time_error_free' => $gfxOnTime,
            'delivered_within_48h' => $delivered48h,
            'zero_error_accuracy' => $zeroError,
            'uploaded_to_crm' => $uploadedCrm,
            'notes' => filled($validated['notes'] ?? null) ? trim((string) $validated['notes']) : null,
            'logged_by' => $user->id,
        ]);

        return $this->redirectToModule($request, 'kpi.social-media.content-execution', $monthKey, $specialistId)
            ->with('success', 'Graphic post request saved.');
    }

    public function updateContentLog(Request $request, SocialMediaContentLog $log)
    {
        $user = $request->user();
        $this->requireEditorMutation($user);
        $this->requireOwnOrManager($user, $log->specialist_id);

        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:180'],
            'branch' => ['nullable', Rule::in(array_keys(SocialMediaContentLog::BRANCHES))],
            'offer_label' => ['nullable', 'string', 'max:180'],
            'delivered_within_48h' => ['nullable', 'boolean'],
            'zero_error_accuracy' => ['nullable', 'boolean'],
            'uploaded_to_crm' => ['nullable', 'boolean'],
            'planned_count' => ['nullable', 'integer', 'min:0', 'max:500'],
            'posted_on_time_count' => ['nullable', 'integer', 'min:0', 'max:500'],
            'offer_stories_compliant_days' => ['nullable', 'integer', 'min:0', 'max:31'],
            'offer_graphics_requested' => ['nullable', 'integer', 'min:0', 'max:500'],
            'offer_graphics_on_time_error_free' => ['nullable', 'integer', 'min:0', 'max:500'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $newDelivered = $request->has('delivered_within_48h')
            ? $request->boolean('delivered_within_48h')
            : (bool) $log->delivered_within_48h;
        $newZeroError = $request->has('zero_error_accuracy')
            ? $request->boolean('zero_error_accuracy')
            : (bool) $log->zero_error_accuracy;
        $newUploaded = $request->has('uploaded_to_crm')
            ? $request->boolean('uploaded_to_crm')
            : (bool) $log->uploaded_to_crm;

        $gfxReq = (int) ($validated['offer_graphics_requested'] ?? $log->offer_graphics_requested);
        $gfxOk = array_key_exists('offer_graphics_on_time_error_free', $validated) && $validated['offer_graphics_on_time_error_free'] !== null
            ? (int) $validated['offer_graphics_on_time_error_free']
            : (($gfxReq === 1 && (int) $log->planned_count === 0 && ($request->has('delivered_within_48h') || $request->has('zero_error_accuracy')))
                ? (($newDelivered && $newZeroError) ? 1 : 0)
                : (int) $log->offer_graphics_on_time_error_free);

        $log->update([
            'title' => array_key_exists('title', $validated) ? (filled($validated['title']) ? trim((string) $validated['title']) : null) : $log->title,
            'branch' => $validated['branch'] ?? $log->branch,
            'offer_label' => array_key_exists('offer_label', $validated) ? (filled($validated['offer_label']) ? trim((string) $validated['offer_label']) : null) : $log->offer_label,
            'delivered_within_48h' => $newDelivered,
            'zero_error_accuracy' => $newZeroError,
            'uploaded_to_crm' => $newUploaded,
            'planned_count' => (int) ($validated['planned_count'] ?? $log->planned_count),
            'posted_on_time_count' => (int) ($validated['posted_on_time_count'] ?? $log->posted_on_time_count),
            'offer_stories_compliant_days' => (int) ($validated['offer_stories_compliant_days'] ?? $log->offer_stories_compliant_days),
            'offer_graphics_requested' => $gfxReq,
            'offer_graphics_on_time_error_free' => $gfxOk,
            'notes' => array_key_exists('notes', $validated) ? (filled($validated['notes']) ? trim((string) $validated['notes']) : null) : $log->notes,
        ]);

        return $this->redirectToModule($request, 'kpi.social-media.content-execution', $log->month_key, $log->specialist_id)
            ->with('success', 'Graphic post updated.');
    }

    public function destroyContentLog(Request $request, SocialMediaContentLog $log)
    {
        $user = $request->user();
        $this->requireEditorMutation($user);
        $this->requireOwnOrManager($user, $log->specialist_id);

        $monthKey = $log->month_key;
        $specialistId = $log->specialist_id;
        $log->delete();

        return $this->redirectToModule($request, 'kpi.social-media.content-execution', $monthKey, $specialistId)
            ->with('success', 'Graphic post removed.');
    }

    // =========================================================================
    // Graphic Posts Workflow — Request -> Upload Graphic -> Mark Completed
    // =========================================================================

    /**
     * Create a new Graphic Post request (Admin / Operations Manager ONLY).
     */
    public function storeGraphicRequest(Request $request)
    {
        $user = $request->user();
        $this->requireManager($user);

        $validated = $request->validate([
            'service_name' => ['required', 'string', 'max:180'],
            'service_id' => ['nullable', 'integer', 'exists:services,id'],
            'description' => ['required', 'string', 'max:3000'],
            'timeframe_preset' => ['nullable', Rule::in(['24h', '48h', '72h', 'custom'])],
            'custom_due_at' => ['required_if:timeframe_preset,custom', 'nullable', 'date'],
            'due_at' => ['nullable', 'date'],
            'platform' => ['nullable', Rule::in(array_keys(SocialMediaGraphicRequest::PLATFORMS))],
            'specialist_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $nowQatar = now('Asia/Qatar');
        $preset = $validated['timeframe_preset'] ?? (!empty($validated['due_at']) ? 'custom' : '48h');
        [$dueAt, $timeframeLabel] = $this->resolveGraphicDeadline($preset, $validated['custom_due_at'] ?? $validated['due_at'] ?? null, $nowQatar);

        $cleanServiceName = trim((string) $validated['service_name']);
        $serviceId = !empty($validated['service_id']) ? (int) $validated['service_id'] : null;
        if ($serviceId === null && Schema::hasTable('services')) {
            $matchedId = Service::query()
                ->whereRaw('LOWER(name) = ?', [strtolower($cleanServiceName)])
                ->value('id');
            $serviceId = $matchedId ? (int) $matchedId : null;
        }

        $specialistId = !empty($validated['specialist_id']) ? (int) $validated['specialist_id'] : null;
        $monthKey = $dueAt->copy()->timezone('Asia/Qatar')->format('Y-m');

        SocialMediaGraphicRequest::create([
            'month_key' => $monthKey,
            'specialist_id' => $specialistId,
            'service_id' => $serviceId,
            'service_name' => $cleanServiceName,
            'description' => trim((string) $validated['description']),
            'timeframe_label' => $timeframeLabel,
            'due_at' => $dueAt,
            'platform' => $validated['platform'] ?? 'all',
            'status' => SocialMediaGraphicRequest::STATUS_PENDING,
            'has_revisions' => false,
            'error_free' => true,
            'uploaded_to_crm' => false,
            'requested_by' => $user->id,
        ]);

        return $this->redirectToModule($request, 'kpi.social-media.content-execution', $monthKey, $specialistId)
            ->with('success', 'Graphic post request created.');
    }

    /**
     * Edit an existing Graphic Post request (Admin / Operations Manager ONLY).
     */
    public function updateGraphicRequest(Request $request, SocialMediaGraphicRequest $graphicRequest)
    {
        $this->requireManager($request->user());

        $validated = $request->validate([
            'service_name' => ['nullable', 'string', 'max:180'],
            'service_id' => ['nullable', 'integer', 'exists:services,id'],
            'description' => ['nullable', 'string', 'max:3000'],
            'timeframe_preset' => ['nullable', Rule::in(['24h', '48h', '72h', 'custom'])],
            'custom_due_at' => ['nullable', 'date'],
            'due_at' => ['nullable', 'date'],
            'platform' => ['nullable', Rule::in(array_keys(SocialMediaGraphicRequest::PLATFORMS))],
            'uploaded_to_crm' => ['nullable', 'boolean'],
        ]);

        $patch = [];
        if (array_key_exists('service_name', $validated) && filled($validated['service_name'])) {
            $cleanName = trim((string) $validated['service_name']);
            $patch['service_name'] = $cleanName;
            if (array_key_exists('service_id', $validated) && !empty($validated['service_id'])) {
                $patch['service_id'] = (int) $validated['service_id'];
            } elseif (Schema::hasTable('services')) {
                $matchedId = Service::query()->whereRaw('LOWER(name) = ?', [strtolower($cleanName)])->value('id');
                $patch['service_id'] = $matchedId ? (int) $matchedId : null;
            }
        }
        if (array_key_exists('description', $validated) && filled($validated['description'])) {
            $patch['description'] = trim((string) $validated['description']);
        }
        if (array_key_exists('platform', $validated) && $validated['platform'] !== null) {
            $patch['platform'] = $validated['platform'];
        }
        if ($request->has('uploaded_to_crm')) {
            $patch['uploaded_to_crm'] = $request->boolean('uploaded_to_crm');
        }

        if (!empty($validated['timeframe_preset']) || !empty($validated['custom_due_at']) || !empty($validated['due_at'])) {
            $preset = $validated['timeframe_preset'] ?? 'custom';
            [$newDueAt, $newLabel] = $this->resolveGraphicDeadline(
                $preset,
                $validated['custom_due_at'] ?? $validated['due_at'] ?? null,
                now('Asia/Qatar')
            );
            $patch['due_at'] = $newDueAt;
            $patch['timeframe_label'] = $newLabel;
            $patch['month_key'] = $newDueAt->copy()->timezone('Asia/Qatar')->format('Y-m');

            if ($graphicRequest->isCompleted() && $graphicRequest->completed_at) {
                $patch['delivered_on_time'] = $graphicRequest->completedAtQatar()->lte($newDueAt->copy()->timezone('Asia/Qatar'));
            }
        }

        if ($patch !== []) {
            $graphicRequest->update($patch);
        }

        return $this->redirectToModule($request, 'kpi.social-media.content-execution', $graphicRequest->month_key, $graphicRequest->specialist_id)
            ->with('success', 'Graphic post request updated.');
    }

    /**
     * Upload finished graphic file(s) and mark request Completed (Specialist + Admin/Ops Manager).
     */
    public function completeGraphicRequest(Request $request, SocialMediaGraphicRequest $graphicRequest)
    {
        $user = $request->user();
        $this->requireEditorMutation($user);
        $this->requireOwnOrManager($user, $graphicRequest->specialist_id);

        if (!$this->isManager($user)) {
            foreach (['due_at', 'custom_due_at', 'timeframe_preset', 'delivered_on_time', 'has_revisions', 'error_free'] as $forbiddenField) {
                if ($request->has($forbiddenField)) {
                    abort(403, 'Only Admin or Operations Manager can change deadlines or KPI compliance flags.');
                }
            }

            if ($graphicRequest->isCompleted()) {
                abort(403, 'Completed graphic requests can only be reopened by Admin or Operations Manager.');
            }
        }

        $validated = $request->validate([
            'graphic_files' => ['nullable', 'array', 'max:10'],
            'graphic_files.*' => ['file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
            'graphic_file' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:10240'],
            'uploaded_to_crm' => ['nullable', 'boolean'],
        ]);

        $uploadedFiles = [];
        if ($request->hasFile('graphic_files')) {
            foreach ((array) $request->file('graphic_files') as $file) {
                if ($file && $file->isValid()) {
                    $uploadedFiles[] = $file;
                }
            }
        }
        if ($request->hasFile('graphic_file') && $request->file('graphic_file')->isValid()) {
            $uploadedFiles[] = $request->file('graphic_file');
        }

        if ($uploadedFiles === []) {
            throw ValidationException::withMessages([
                'graphic_files' => 'Please upload at least one finished graphic file (JPG, PNG, WebP, or PDF) before marking completed.',
            ]);
        }

        $completedAt = now('Asia/Qatar');
        $storageDir = 'graphic-posts/' . ($graphicRequest->month_key ?: $completedAt->format('Y-m'));
        $storedEntries = [];

        foreach ($uploadedFiles as $file) {
            $storedPath = $file->store($storageDir, 'public');
            $storedEntries[] = [
                'path' => $storedPath,
                'original_name' => $file->getClientOriginalName(),
                'mime' => (string) $file->getClientMimeType(),
                'size' => (int) $file->getSize(),
                'uploaded_at' => $completedAt->toIso8601String(),
                'uploaded_by' => $user->id,
            ];
        }

        $deliveredOnTime = $graphicRequest->due_at
            ? $completedAt->lte($graphicRequest->dueAtQatar())
            : true;

        $updatePayload = [
            'status' => SocialMediaGraphicRequest::STATUS_COMPLETED,
            'graphic_files' => $storedEntries,
            'graphic_path' => $storedEntries[0]['path'],
            'completed_at' => $completedAt,
            'completed_by' => $user->id,
            'delivered_on_time' => $deliveredOnTime,
        ];

        if ($request->has('uploaded_to_crm')) {
            $updatePayload['uploaded_to_crm'] = $request->boolean('uploaded_to_crm');
        }

        $graphicRequest->update($updatePayload);

        $flashMessage = $deliveredOnTime
            ? 'Graphic post uploaded & completed on time.'
            : 'Graphic post uploaded & completed (past timeframe).';

        return $this->redirectToModule($request, 'kpi.social-media.content-execution', $graphicRequest->month_key, $graphicRequest->specialist_id)
            ->with('success', $flashMessage);
    }

    /**
     * Request a revision on a Graphic Post (Admin / Operations Manager ONLY).
     */
    public function requestGraphicRevision(Request $request, SocialMediaGraphicRequest $graphicRequest)
    {
        $this->requireManager($request->user());

        $validated = $request->validate([
            'revision_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $graphicRequest->update([
            'status' => SocialMediaGraphicRequest::STATUS_REVISION_REQUESTED,
            'has_revisions' => true,
            'error_free' => false,
            'revision_notes' => filled($validated['revision_notes'] ?? null)
                ? trim((string) $validated['revision_notes'])
                : 'Revision requested by management.',
        ]);

        return $this->redirectToModule($request, 'kpi.social-media.content-execution', $graphicRequest->month_key, $graphicRequest->specialist_id)
            ->with('success', 'Revision requested. Specialist can now upload a revised graphic.');
    }

    /**
     * Toggle Uploaded to CRM flag (Admin / Operations Manager ONLY).
     */
    public function toggleGraphicCrmUpload(Request $request, SocialMediaGraphicRequest $graphicRequest)
    {
        $this->requireManager($request->user());

        $newVal = $request->has('uploaded_to_crm')
            ? $request->boolean('uploaded_to_crm')
            : !$graphicRequest->uploaded_to_crm;

        $graphicRequest->update(['uploaded_to_crm' => $newVal]);

        return $this->redirectToModule($request, 'kpi.social-media.content-execution', $graphicRequest->month_key, $graphicRequest->specialist_id)
            ->with('success', $newVal ? 'Marked as uploaded to CRM.' : 'Unmarked CRM upload status.');
    }

    /**
     * Delete a Graphic Post request & clean up stored files.
     * Once a graphic has been uploaded, ONLY Admin may delete the item or its file(s).
     */
    public function destroyGraphicRequest(Request $request, SocialMediaGraphicRequest $graphicRequest)
    {
        $user = $request->user();

        if ($graphicRequest->hasUploadedGraphic()) {
            abort_unless($user && $user->isAdmin(), 403, 'Only Admin can delete a graphic post once a graphic has been uploaded.');
        } else {
            $this->requireManager($user);
        }

        $pathsToDelete = [];
        foreach ($graphicRequest->filesList() as $file) {
            if (!empty($file['path'])) {
                $pathsToDelete[] = (string) $file['path'];
            }
        }
        if (filled($graphicRequest->graphic_path)) {
            $pathsToDelete[] = (string) $graphicRequest->graphic_path;
        }

        foreach (array_values(array_unique($pathsToDelete)) as $path) {
            if (Storage::disk('public')->exists($path)) {
                Storage::disk('public')->delete($path);
            }
        }

        $monthKey = $graphicRequest->month_key;
        $specialistId = $graphicRequest->specialist_id;
        $graphicRequest->delete();

        return $this->redirectToModule($request, 'kpi.social-media.content-execution', $monthKey, $specialistId)
            ->with('success', 'Graphic post request deleted.');
    }

    /**
     * Serve or download an uploaded graphic file safely for authorized workspace users.
     */
    public function serveGraphicFile(Request $request, SocialMediaGraphicRequest $graphicRequest, int $index)
    {
        $this->requireWorkspaceAccess($request->user());

        $files = $graphicRequest->filesList();
        if (!isset($files[$index])) {
            abort(404);
        }

        $file = $files[$index];
        $path = $file['path'];
        if (!Storage::disk('public')->exists($path)) {
            abort(404);
        }

        if ($request->boolean('download')) {
            return Storage::disk('public')->download($path, $file['original_name'] ?: basename($path));
        }

        return Storage::disk('public')->response($path);
    }

    /**
     * @return array{0: Carbon, 1: string}
     */
    private function resolveGraphicDeadline(string $preset, mixed $customDueRaw, Carbon $nowQatar): array
    {
        if ($preset === 'custom' && filled($customDueRaw)) {
            $dueAt = Carbon::parse((string) $customDueRaw, 'Asia/Qatar')->timezone('Asia/Qatar');

            return [$dueAt, SocialMediaGraphicRequest::TIMEFRAME_LABELS['custom']];
        }

        $hours = SocialMediaGraphicRequest::TIMEFRAME_HOURS[$preset] ?? 48;
        $label = SocialMediaGraphicRequest::TIMEFRAME_LABELS[$preset] ?? '48 Hours';

        return [$nowQatar->copy()->addHours($hours), $label];
    }

    /**
     * KPI 3 — Log Twice-Weekly DM & Comment Spot Check (Admin / Operations Manager ONLY).
     */
    public function storeDmSpotCheck(Request $request)
    {
        $user = $request->user();
        $this->requireManager($user);

        $validated = $request->validate([
            'check_date' => ['required', 'date'],
            'specialist_id' => ['nullable', 'integer', 'exists:users,id'],
            'platforms_checked' => ['nullable', 'array'],
            'platforms_checked.*' => [Rule::in(array_keys(SocialMediaKpiSetting::PLATFORMS))],
            'replied_within_15_min' => ['required', 'boolean'],
            'routed_to_whatsapp_100' => ['required', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $checkDate = Carbon::parse($validated['check_date']);
        $monthKey = $checkDate->format('Y-m');
        $specialistId = !empty($validated['specialist_id']) ? (int) $validated['specialist_id'] : null;
        $platforms = !empty($validated['platforms_checked'])
            ? array_values(array_unique($validated['platforms_checked']))
            : ['instagram', 'tiktok', 'facebook'];

        $within15 = $request->boolean('replied_within_15_min');
        $routed100 = $request->boolean('routed_to_whatsapp_100');

        SocialMediaDmSpotCheck::create([
            'check_date' => $checkDate->toDateString(),
            'month_key' => $monthKey,
            'specialist_id' => $specialistId,
            'platforms_checked' => $platforms,
            'replied_within_15_min' => $within15,
            'routed_to_whatsapp_100' => $routed100,
            'passed' => $within15 && $routed100,
            'notes' => filled($validated['notes'] ?? null) ? trim((string) $validated['notes']) : null,
            'checked_by' => $user->id,
        ]);

        return $this->redirectToModule($request, 'kpi.social-media.dm-management', $monthKey, $specialistId)
            ->with('success', 'DM & Comment Spot Check logged.');
    }

    public function destroyDmSpotCheck(Request $request, SocialMediaDmSpotCheck $check)
    {
        $this->requireManager($request->user());

        $monthKey = $check->month_key;
        $specialistId = $check->specialist_id;
        $check->delete();

        return $this->redirectToModule($request, 'kpi.social-media.dm-management', $monthKey, $specialistId)
            ->with('success', 'DM Spot Check removed.');
    }

    /**
     * KPI 4 — Store a new 6-section Influencer Collaboration Form submission.
     *
     * Rules enforced authoritatively on the server:
     *   - Coordinator Name & specialist_id are resolved strictly from active `social_media_editor` users.
     *   - `request_date` is always stamped to today in `Asia/Qatar`, ignoring any client input.
     *   - Services 1-3 & `estimated_services_value_qar` are resolved from CRM `services` records.
     *   - Every new submission always starts as `pending_approval` (`audience_approved_by_management = false`).
     */
    public function storeInfluencer(Request $request)
    {
        $user = $request->user();
        $this->requireAgentMutation($user);

        if (!$user->isAdmin()) {
            if (
                $request->boolean('audience_approved_by_management')
                || in_array((string) $request->input('approval_status', ''), [
                    SocialMediaInfluencerCollab::APPROVAL_APPROVED,
                    SocialMediaInfluencerCollab::APPROVAL_DECLINED,
                ], true)
            ) {
                abort(403, 'Only Admin can approve or decline influencer collaborations.');
            }
        }

        $validated = $request->validate([
            'month_key' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
            'specialist_id' => ['nullable', 'integer', 'exists:users,id'],
            'branch' => ['required', Rule::in(array_keys(SocialMediaInfluencerCollab::BRANCHES))],
            'influencer_name' => ['required', 'string', 'max:150'],
            'handle' => ['nullable', 'string', 'max:120'],
            'platform' => ['required', Rule::in(array_keys(SocialMediaInfluencerCollab::PLATFORMS))],
            'follower_engagement' => ['nullable', 'string', 'max:120'],
            'brand_aesthetic_fit' => ['nullable', Rule::in(array_keys(SocialMediaInfluencerCollab::BRAND_AESTHETIC_FIT_OPTIONS))],
            'hair_length' => ['nullable', Rule::in(array_keys(SocialMediaInfluencerCollab::HAIR_LENGTH_OPTIONS))],
            'spoken_language' => ['nullable', Rule::in(array_keys(SocialMediaInfluencerCollab::SPOKEN_LANGUAGE_OPTIONS))],
            'shoot_dress_code' => ['nullable', 'string', 'max:255'],
            'dress_code_confirmed' => ['nullable', 'boolean'],
            'visit_date' => ['nullable', 'date'],
            'arrival_time' => ['nullable', 'string', 'max:32'],
            'estimated_duration' => ['nullable', 'string', 'max:80'],
            'service_1_id' => ['nullable', 'integer', 'exists:services,id'],
            'service_2_id' => ['nullable', 'integer', 'exists:services,id'],
            'service_3_id' => ['nullable', 'integer', 'exists:services,id'],
            'primary_focus' => ['nullable', 'string', 'max:180'],
            'video_type' => ['nullable', 'string', 'max:120'],
            'video_type_detail' => ['nullable', 'string', 'max:180'],
            'reels_tiktoks_qty' => ['nullable', 'string', 'max:60'],
            'stories_qty' => ['nullable', 'string', 'max:60'],
            'static_posts_qty' => ['nullable', 'string', 'max:60'],
            'filming_by' => ['nullable', 'string', 'max:120'],
            'equipment_expectations' => ['nullable', 'string', 'max:150'],
            'lighting_needs' => ['nullable', 'string', 'max:255'],
            'expected_live_date' => ['nullable', 'date'],
            'required_tags_mentions' => ['nullable', 'string', 'max:180'],
            'expected_results_kpi' => ['nullable', 'string', 'max:150'],
            'receive_raw_footage' => ['nullable', 'string', 'max:32'],
            'tracked_link_or_code' => ['nullable', 'string', 'max:180'],
            'live_post_url' => ['nullable', 'string', 'max:500'],
            'drive_folder_url' => ['nullable', 'string', 'max:500'],
            'posted_within_72h_with_link' => ['nullable', 'boolean'],
            'clean_video_saved_to_drive' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $visitDate = !empty($validated['visit_date']) ? Carbon::parse($validated['visit_date'])->toDateString() : null;
        $requestDate = now('Asia/Qatar')->toDateString();
        $monthKey = !empty($validated['month_key'])
            ? $validated['month_key']
            : Carbon::parse($visitDate ?? $requestDate)->format('Y-m');

        $coordinatorEditor = $this->resolveCoordinatorEditor($user, $validated['specialist_id'] ?? null);
        $specialistId = $coordinatorEditor?->id;
        $coordinatorName = $coordinatorEditor?->name;

        $serviceData = $this->resolveSelectedCrmServices($validated);

        $collab = SocialMediaInfluencerCollab::create([
            'month_key' => $monthKey,
            'specialist_id' => $specialistId,
            'coordinator_name' => $coordinatorName,
            'request_date' => $requestDate,
            'approval_status' => SocialMediaInfluencerCollab::APPROVAL_PENDING,
            'branch' => $validated['branch'],
            'influencer_name' => trim((string) $validated['influencer_name']),
            'handle' => filled($validated['handle'] ?? null) ? trim((string) $validated['handle']) : null,
            'platform' => $validated['platform'],
            'follower_engagement' => filled($validated['follower_engagement'] ?? null) ? trim((string) $validated['follower_engagement']) : null,
            'brand_aesthetic_fit' => filled($validated['brand_aesthetic_fit'] ?? null) ? trim((string) $validated['brand_aesthetic_fit']) : null,
            'hair_length' => filled($validated['hair_length'] ?? null) ? trim((string) $validated['hair_length']) : null,
            'spoken_language' => filled($validated['spoken_language'] ?? null) ? trim((string) $validated['spoken_language']) : null,
            'shoot_dress_code' => filled($validated['shoot_dress_code'] ?? null) ? trim((string) $validated['shoot_dress_code']) : null,
            'dress_code_confirmed' => $request->boolean('dress_code_confirmed'),
            'visit_date' => $visitDate,
            'arrival_time' => filled($validated['arrival_time'] ?? null) ? trim((string) $validated['arrival_time']) : null,
            'estimated_duration' => filled($validated['estimated_duration'] ?? null) ? trim((string) $validated['estimated_duration']) : null,
            'service_1_id' => $serviceData['service_1_id'],
            'service_1' => $serviceData['service_1'],
            'service_2_id' => $serviceData['service_2_id'],
            'service_2' => $serviceData['service_2'],
            'service_3_id' => $serviceData['service_3_id'],
            'service_3' => $serviceData['service_3'],
            'estimated_services_value_qar' => $serviceData['estimated_services_value_qar'],
            'primary_focus' => filled($validated['primary_focus'] ?? null) ? trim((string) $validated['primary_focus']) : null,
            'video_type' => filled($validated['video_type'] ?? null) ? trim((string) $validated['video_type']) : null,
            'video_type_detail' => filled($validated['video_type_detail'] ?? null) ? trim((string) $validated['video_type_detail']) : null,
            'reels_tiktoks_qty' => filled($validated['reels_tiktoks_qty'] ?? null) ? trim((string) $validated['reels_tiktoks_qty']) : null,
            'stories_qty' => filled($validated['stories_qty'] ?? null) ? trim((string) $validated['stories_qty']) : null,
            'static_posts_qty' => filled($validated['static_posts_qty'] ?? null) ? trim((string) $validated['static_posts_qty']) : null,
            'filming_by' => filled($validated['filming_by'] ?? null) ? trim((string) $validated['filming_by']) : null,
            'equipment_expectations' => filled($validated['equipment_expectations'] ?? null) ? trim((string) $validated['equipment_expectations']) : null,
            'lighting_needs' => filled($validated['lighting_needs'] ?? null) ? trim((string) $validated['lighting_needs']) : null,
            'expected_live_date' => !empty($validated['expected_live_date']) ? Carbon::parse($validated['expected_live_date'])->toDateString() : null,
            'required_tags_mentions' => filled($validated['required_tags_mentions'] ?? null) ? trim((string) $validated['required_tags_mentions']) : '@laleenbeautysalon',
            'expected_results_kpi' => filled($validated['expected_results_kpi'] ?? null) ? trim((string) $validated['expected_results_kpi']) : null,
            'receive_raw_footage' => filled($validated['receive_raw_footage'] ?? null) ? trim((string) $validated['receive_raw_footage']) : null,
            'tracked_link_or_code' => filled($validated['tracked_link_or_code'] ?? null) ? trim((string) $validated['tracked_link_or_code']) : null,
            'live_post_url' => filled($validated['live_post_url'] ?? null) ? trim((string) $validated['live_post_url']) : null,
            'drive_folder_url' => filled($validated['drive_folder_url'] ?? null) ? trim((string) $validated['drive_folder_url']) : null,
            'audience_approved_by_management' => false,
            'posted_within_72h_with_link' => $request->boolean('posted_within_72h_with_link'),
            'clean_video_saved_to_drive' => $request->boolean('clean_video_saved_to_drive'),
            'notes' => filled($validated['notes'] ?? null) ? trim((string) $validated['notes']) : null,
            'approved_by' => null,
            'approved_at' => null,
            'created_by' => $user->id,
        ]);

        if ($request->input('_redirect') === 'show') {
            return redirect()
                ->route('kpi.social-media.influencers.show', $collab)
                ->with('success', 'Collaboration brief submitted for Admin approval.');
        }

        return $this->redirectToModule($request, 'kpi.social-media.influencers', $monthKey, $specialistId)
            ->with('success', 'Influencer collaboration submitted for Admin approval.');
    }

    /**
     * KPI 4 — Update Influencer Collaboration Brief (full 6-section edit or post-visit Steps 2 & 3 proof).
     * Original `request_date` is always preserved; services & QAR total are recomputed from CRM `services`;
     * approval status changes remain strictly Admin-only.
     */
    public function updateInfluencer(Request $request, SocialMediaInfluencerCollab $collab)
    {
        $user = $request->user();
        $this->requireAgentMutation($user);
        $this->requireOwnOrManager($user, $collab->specialist_id);

        if (!$user->isAdmin()) {
            if (
                ($request->has('audience_approved_by_management')
                    && $request->boolean('audience_approved_by_management') !== (bool) $collab->audience_approved_by_management)
                || ($request->has('approval_status')
                    && (string) $request->input('approval_status') !== (string) $collab->approval_status)
            ) {
                abort(403, 'Only Admin can change influencer approval status.');
            }
        }

        if (!$this->isManager($user)) {
            $lockedBriefFields = [
                'specialist_id',
                'coordinator_name',
                'request_date',
                'branch',
                'influencer_name',
                'handle',
                'platform',
                'follower_engagement',
                'brand_aesthetic_fit',
                'hair_length',
                'spoken_language',
                'shoot_dress_code',
                'dress_code_confirmed',
                'visit_date',
                'arrival_time',
                'estimated_duration',
                'service_1_id',
                'service_1',
                'service_2_id',
                'service_2',
                'service_3_id',
                'service_3',
                'estimated_services_value_qar',
                'primary_focus',
                'video_type',
                'video_type_detail',
                'reels_tiktoks_qty',
                'stories_qty',
                'static_posts_qty',
                'filming_by',
                'equipment_expectations',
                'lighting_needs',
                'expected_live_date',
                'required_tags_mentions',
                'expected_results_kpi',
                'receive_raw_footage',
            ];
            $attemptingBriefMutation = $request->boolean('_form_edit')
                || collect($lockedBriefFields)->contains(fn (string $field) => $request->has($field));

            if ($attemptingBriefMutation && !$collab->canBeEditedBySpecialist()) {
                abort(403, 'Approved or declined collaborations can only be edited by Admin or Operations Manager.');
            }
        }

        // Progressive workflow enforcement: deliverables (Steps 2 & 3) cannot be submitted until Admin approves the collaboration
        $submittingDeliverables = $request->boolean('_deliverables_submit')
            || $request->filled('live_post_url')
            || $request->filled('drive_folder_url')
            || ($request->has('posted_within_72h_with_link')
                && $request->boolean('posted_within_72h_with_link') !== (bool) $collab->posted_within_72h_with_link)
            || ($request->has('clean_video_saved_to_drive')
                && $request->boolean('clean_video_saved_to_drive') !== (bool) $collab->clean_video_saved_to_drive);

        if ($submittingDeliverables && $collab->approval_status !== SocialMediaInfluencerCollab::APPROVAL_APPROVED) {
            abort(422, 'Deliverables can only be submitted after Admin approves this collaboration.');
        }

        $validated = $request->validate([
            'specialist_id' => ['nullable', 'integer', 'exists:users,id'],
            'branch' => ['nullable', Rule::in(array_keys(SocialMediaInfluencerCollab::BRANCHES))],
            'influencer_name' => ['nullable', 'string', 'max:150'],
            'handle' => ['nullable', 'string', 'max:120'],
            'platform' => ['nullable', Rule::in(array_keys(SocialMediaInfluencerCollab::PLATFORMS))],
            'follower_engagement' => ['nullable', 'string', 'max:120'],
            'brand_aesthetic_fit' => ['nullable', Rule::in(array_keys(SocialMediaInfluencerCollab::BRAND_AESTHETIC_FIT_OPTIONS))],
            'hair_length' => ['nullable', Rule::in(array_keys(SocialMediaInfluencerCollab::HAIR_LENGTH_OPTIONS))],
            'spoken_language' => ['nullable', Rule::in(array_keys(SocialMediaInfluencerCollab::SPOKEN_LANGUAGE_OPTIONS))],
            'shoot_dress_code' => ['nullable', 'string', 'max:255'],
            'dress_code_confirmed' => ['nullable', 'boolean'],
            'visit_date' => ['nullable', 'date'],
            'arrival_time' => ['nullable', 'string', 'max:32'],
            'estimated_duration' => ['nullable', 'string', 'max:80'],
            'service_1_id' => ['nullable', 'integer', 'exists:services,id'],
            'service_2_id' => ['nullable', 'integer', 'exists:services,id'],
            'service_3_id' => ['nullable', 'integer', 'exists:services,id'],
            'primary_focus' => ['nullable', 'string', 'max:180'],
            'video_type' => ['nullable', 'string', 'max:120'],
            'video_type_detail' => ['nullable', 'string', 'max:180'],
            'reels_tiktoks_qty' => ['nullable', 'string', 'max:60'],
            'stories_qty' => ['nullable', 'string', 'max:60'],
            'static_posts_qty' => ['nullable', 'string', 'max:60'],
            'filming_by' => ['nullable', 'string', 'max:120'],
            'equipment_expectations' => ['nullable', 'string', 'max:150'],
            'lighting_needs' => ['nullable', 'string', 'max:255'],
            'expected_live_date' => ['nullable', 'date'],
            'required_tags_mentions' => ['nullable', 'string', 'max:180'],
            'expected_results_kpi' => ['nullable', 'string', 'max:150'],
            'receive_raw_footage' => ['nullable', 'string', 'max:32'],
            'tracked_link_or_code' => ['nullable', 'string', 'max:180'],
            'live_post_url' => ['nullable', 'url', 'max:500'],
            'drive_folder_url' => ['nullable', 'url', 'max:500'],
            'audience_approved_by_management' => ['nullable', 'boolean'],
            'posted_within_72h_with_link' => ['nullable', 'boolean'],
            'clean_video_saved_to_drive' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $patch = [];
        $nullableStrings = [
            'handle',
            'follower_engagement',
            'brand_aesthetic_fit',
            'hair_length',
            'spoken_language',
            'shoot_dress_code',
            'arrival_time',
            'estimated_duration',
            'primary_focus',
            'video_type',
            'video_type_detail',
            'reels_tiktoks_qty',
            'stories_qty',
            'static_posts_qty',
            'filming_by',
            'equipment_expectations',
            'lighting_needs',
            'required_tags_mentions',
            'expected_results_kpi',
            'receive_raw_footage',
            'tracked_link_or_code',
            'live_post_url',
            'drive_folder_url',
            'notes',
        ];
        foreach ($nullableStrings as $field) {
            if (array_key_exists($field, $validated)) {
                $patch[$field] = filled($validated[$field]) ? trim((string) $validated[$field]) : null;
            }
        }

        // Resolve coordinator strictly from active Social Media Editor users when editing the brief
        if ($request->boolean('_form_edit') || $request->has('specialist_id')) {
            $coordinatorEditor = $this->resolveCoordinatorEditor($user, $validated['specialist_id'] ?? $collab->specialist_id);
            if ($coordinatorEditor) {
                $patch['specialist_id'] = $coordinatorEditor->id;
                $patch['coordinator_name'] = $coordinatorEditor->name;
            }
        }

        // Resolve Services 1-3 & auto-computed QAR sum strictly from CRM `services` table
        if ($request->boolean('_form_edit') || $request->hasAny(['service_1_id', 'service_2_id', 'service_3_id'])) {
            $serviceData = $this->resolveSelectedCrmServices([
                'service_1_id' => $request->has('service_1_id') ? ($validated['service_1_id'] ?? null) : ($request->boolean('_form_edit') ? null : $collab->service_1_id),
                'service_2_id' => $request->has('service_2_id') ? ($validated['service_2_id'] ?? null) : ($request->boolean('_form_edit') ? null : $collab->service_2_id),
                'service_3_id' => $request->has('service_3_id') ? ($validated['service_3_id'] ?? null) : ($request->boolean('_form_edit') ? null : $collab->service_3_id),
            ]);
            $patch = array_merge($patch, $serviceData);
        }

        if (array_key_exists('branch', $validated) && $validated['branch'] !== null) {
            $patch['branch'] = $validated['branch'];
        }
        if (array_key_exists('influencer_name', $validated) && filled($validated['influencer_name'])) {
            $patch['influencer_name'] = trim((string) $validated['influencer_name']);
        }
        if (array_key_exists('platform', $validated) && $validated['platform'] !== null) {
            $patch['platform'] = $validated['platform'];
        }
        if (array_key_exists('visit_date', $validated)) {
            $visitStr = !empty($validated['visit_date']) ? Carbon::parse($validated['visit_date'])->toDateString() : null;
            $patch['visit_date'] = $visitStr;
            if ($visitStr !== null && $request->boolean('_form_edit')) {
                $patch['month_key'] = Carbon::parse($visitStr)->format('Y-m');
            }
        }
        if (array_key_exists('expected_live_date', $validated)) {
            $patch['expected_live_date'] = !empty($validated['expected_live_date']) ? Carbon::parse($validated['expected_live_date'])->toDateString() : null;
        }
        if (!$request->boolean('_deliverables_submit') && ($request->boolean('_form_edit') || $request->has('dress_code_confirmed'))) {
            $patch['dress_code_confirmed'] = $request->boolean('dress_code_confirmed');
        }

        if ($request->boolean('_deliverables_submit')) {
            $liveUrl = array_key_exists('live_post_url', $patch) ? $patch['live_post_url'] : $collab->live_post_url;
            $driveUrl = array_key_exists('drive_folder_url', $patch) ? $patch['drive_folder_url'] : $collab->drive_folder_url;

            if ($liveUrl !== null) {
                $patch['posted_within_72h_with_link'] = true;
            } elseif ($request->has('live_post_url') && !$request->boolean('posted_within_72h_with_link')) {
                $patch['posted_within_72h_with_link'] = false;
            }

            if ($driveUrl !== null) {
                $patch['clean_video_saved_to_drive'] = true;
            } elseif ($request->has('drive_folder_url') && !$request->boolean('clean_video_saved_to_drive')) {
                $patch['clean_video_saved_to_drive'] = false;
            }
        } else {
            if ($request->has('posted_within_72h_with_link')) {
                $patch['posted_within_72h_with_link'] = $request->boolean('posted_within_72h_with_link');
            } elseif (!empty($patch['live_post_url'])) {
                $patch['posted_within_72h_with_link'] = true;
            }

            if ($request->has('clean_video_saved_to_drive')) {
                $patch['clean_video_saved_to_drive'] = $request->boolean('clean_video_saved_to_drive');
            } elseif (!empty($patch['drive_folder_url'])) {
                $patch['clean_video_saved_to_drive'] = true;
            }
        }
        if ($user->isAdmin() && $request->has('audience_approved_by_management')) {
            $newApproved = $request->boolean('audience_approved_by_management');
            $patch['audience_approved_by_management'] = $newApproved;
            $patch['approval_status'] = $newApproved
                ? SocialMediaInfluencerCollab::APPROVAL_APPROVED
                : SocialMediaInfluencerCollab::APPROVAL_PENDING;
            $patch['approved_by'] = $newApproved ? $user->id : null;
            $patch['approved_at'] = $newApproved ? now('Asia/Qatar') : null;
        }

        // Resubmitting a `changes_requested` brief from the edit form puts it cleanly back in `pending_approval`
        if ($request->boolean('_form_edit') && $collab->approval_status === SocialMediaInfluencerCollab::APPROVAL_CHANGES) {
            $patch['approval_status'] = SocialMediaInfluencerCollab::APPROVAL_PENDING;
            $patch['approval_notes'] = null;
        }

        if ($patch !== []) {
            $collab->update($patch);
        }

        if ($request->input('_redirect') === 'show') {
            $collab->refresh();
            $successMsg = $request->boolean('_form_edit')
                ? 'Collaboration brief updated.'
                : ($collab->is_qualified
                    ? 'Deliverables saved — collaboration is now Completed & Qualified.'
                    : 'Deliverables saved.');

            return redirect()
                ->route('kpi.social-media.influencers.show', $collab)
                ->with('success', $successMsg);
        }

        return $this->redirectToModule($request, 'kpi.social-media.influencers', $collab->month_key, $collab->specialist_id)
            ->with('success', 'Influencer checklist updated.');
    }

    /**
     * KPI 4 — Dedicated Admin-Only Milestone 1 Audience Approval toggle.
     */
    public function toggleInfluencerApproval(Request $request, SocialMediaInfluencerCollab $collab)
    {
        $user = $request->user();
        abort_unless($user && $user->isAdmin(), 403, 'Only Admin can approve influencer collaborations.');

        $approved = $request->has('audience_approved_by_management')
            ? $request->boolean('audience_approved_by_management')
            : !$collab->audience_approved_by_management;

        $collab->update([
            'audience_approved_by_management' => $approved,
            'approval_status' => $approved
                ? SocialMediaInfluencerCollab::APPROVAL_APPROVED
                : SocialMediaInfluencerCollab::APPROVAL_PENDING,
            'approved_by' => $approved ? $user->id : null,
            'approved_at' => $approved ? now('Asia/Qatar') : null,
        ]);

        if ($request->input('_redirect') === 'show') {
            return redirect()
                ->route('kpi.social-media.influencers.show', $collab)
                ->with('success', $approved ? 'Collaboration approved by Admin.' : 'Admin approval removed.');
        }

        return $this->redirectToModule($request, 'kpi.social-media.influencers', $collab->month_key, $collab->specialist_id)
            ->with('success', $approved ? 'Influencer audience approved by Admin.' : 'Influencer audience approval removed.');
    }

    /**
     * KPI 4 — Structured Admin-Only Decision: Approve / Request Changes / Decline / Reopen.
     */
    public function decideInfluencerApproval(Request $request, SocialMediaInfluencerCollab $collab)
    {
        $user = $request->user();
        abort_unless($user && $user->isAdmin(), 403, 'Only Admin can approve, request changes, or decline influencer collaborations.');

        $validated = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'request_changes', 'decline', 'reopen'])],
            'approval_notes' => ['required_if:decision,request_changes', 'nullable', 'string', 'max:2000'],
        ]);

        $notes = filled($validated['approval_notes'] ?? null) ? trim((string) $validated['approval_notes']) : null;

        if ($validated['decision'] === 'approve') {
            $collab->update([
                'approval_status' => SocialMediaInfluencerCollab::APPROVAL_APPROVED,
                'audience_approved_by_management' => true,
                'approved_by' => $user->id,
                'approved_at' => now('Asia/Qatar'),
                'approval_notes' => $notes,
            ]);
            $msg = 'Collaboration approved. Branch brief is ready to share.';
        } elseif ($validated['decision'] === 'request_changes') {
            $collab->update([
                'approval_status' => SocialMediaInfluencerCollab::APPROVAL_CHANGES,
                'audience_approved_by_management' => false,
                'approved_by' => null,
                'approved_at' => null,
                'approval_notes' => $notes,
            ]);
            $msg = 'Changes requested. Specialist can now update and resubmit the brief.';
        } elseif ($validated['decision'] === 'reopen') {
            $collab->update([
                'approval_status' => SocialMediaInfluencerCollab::APPROVAL_PENDING,
                'audience_approved_by_management' => false,
                'approved_by' => null,
                'approved_at' => null,
                'approval_notes' => null,
            ]);
            $msg = 'Collaboration reopened for Admin review.';
        } else {
            $collab->update([
                'approval_status' => SocialMediaInfluencerCollab::APPROVAL_DECLINED,
                'audience_approved_by_management' => false,
                'approved_by' => null,
                'approved_at' => null,
                'approval_notes' => $notes,
            ]);
            $msg = 'Collaboration declined.';
        }

        return redirect()
            ->route('kpi.social-media.influencers.show', $collab)
            ->with('success', $msg);
    }

    public function destroyInfluencer(Request $request, SocialMediaInfluencerCollab $collab)
    {
        $user = $request->user();

        if ($collab->isLockedForNonAdminDelete()) {
            abort_unless($user && $user->isAdmin(), 403, 'Approved or qualified influencer collaborations can only be deleted by Admin.');
        } else {
            $this->requireManager($user);
        }

        $monthKey = $collab->month_key;
        $specialistId = $collab->specialist_id;
        $collab->delete();

        return $this->redirectToModule($request, 'kpi.social-media.influencers', $monthKey, $specialistId)
            ->with('success', 'Influencer collaboration removed.');
    }

    /**
     * Qualified Inbound Queries — Manual override endpoint (Admin / Operations Manager ONLY;
     * organic queries auto-sync live from CRM Social Leads).
     */
    public function storeInboundQuery(Request $request)
    {
        $user = $request->user();
        $this->requireManager($user);

        $validated = $request->validate([
            'log_date' => ['required', 'date'],
            'specialist_id' => ['nullable', 'integer', 'exists:users,id'],
            'platform' => ['required', Rule::in(array_keys(SocialMediaKpiSetting::PLATFORMS))],
            'whatsapp_link_clicks' => ['required', 'integer', 'min:0', 'max:100000'],
            'dm_handoffs' => ['required', 'integer', 'min:0', 'max:100000'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $logDate = Carbon::parse($validated['log_date']);
        $monthKey = $logDate->format('Y-m');
        $specialistId = $this->resolveTargetSpecialistId($user, $validated['specialist_id'] ?? null);

        SocialMediaInboundQuery::create([
            'log_date' => $logDate->toDateString(),
            'month_key' => $monthKey,
            'specialist_id' => $specialistId,
            'platform' => $validated['platform'],
            'whatsapp_link_clicks' => (int) $validated['whatsapp_link_clicks'],
            'dm_handoffs' => (int) $validated['dm_handoffs'],
            'notes' => filled($validated['notes'] ?? null) ? trim((string) $validated['notes']) : null,
            'logged_by' => $user->id,
        ]);

        return $this->redirectToModule($request, 'kpi.social-media.inbound-queries', $monthKey, $specialistId)
            ->with('success', 'Qualified inbound query log saved.');
    }

    public function destroyInboundQuery(Request $request, SocialMediaInboundQuery $query)
    {
        $user = $request->user();
        $this->requireManager($user);

        $monthKey = $query->month_key;
        $specialistId = $query->specialist_id;
        $query->delete();

        return $this->redirectToModule($request, 'kpi.social-media.inbound-queries', $monthKey, $specialistId)
            ->with('success', 'Inbound query log removed.');
    }

    // =========================================================================
    // Shared View Data Builder + Strict RBAC
    // =========================================================================

    /**
     * @return array<string, mixed>
     */
    private function buildSharedContext(Request $request): array
    {
        $user = $request->user();
        $selectedMonth = $this->resolveMonthKey($request->query('month'));
        $editors = $this->scoreService->activeEditors();
        $agents = $this->scoreService->activeAgents();
        $specialists = $this->scoreService->activeSpecialists();

        $canManage = $this->isManager($user);
        $requestedId = (int) ($request->query('specialist') ?: $request->query('staff_id') ?: 0);

        $selectedEditor = null;
        if ($user && ! $canManage && $user->isSocialMediaEditor()) {
            $selectedEditor = $user;
        } elseif ($requestedId > 0 && $editors->firstWhere('id', $requestedId)) {
            $selectedEditor = $editors->firstWhere('id', $requestedId);
        } elseif ($user && $user->isSocialMediaEditor()) {
            $selectedEditor = $user;
        } elseif ($editors->isNotEmpty()) {
            $selectedEditor = $editors->first();
        }

        $selectedAgent = null;
        if ($user && ! $canManage && $user->isSocialMediaAgent()) {
            $selectedAgent = $user;
        } elseif ($requestedId > 0 && $agents->firstWhere('id', $requestedId)) {
            $selectedAgent = $agents->firstWhere('id', $requestedId);
        } elseif ($user && $user->isSocialMediaAgent()) {
            $selectedAgent = $user;
        } elseif ($agents->isNotEmpty()) {
            $selectedAgent = $agents->first();
        }

        $selectedSpecialist = null;
        if ($user && ! $canManage && $user->isSocialMediaTeam()) {
            $selectedSpecialist = $user;
        } elseif ($requestedId > 0 && $specialists->firstWhere('id', $requestedId)) {
            $selectedSpecialist = $specialists->firstWhere('id', $requestedId);
        } elseif ($user && $user->isSocialMediaTeam()) {
            $selectedSpecialist = $user;
        } elseif ($specialists->isNotEmpty()) {
            $selectedSpecialist = $specialists->first();
        }

        $scorecard = $this->scoreService->buildForMonth($selectedMonth, $selectedEditor, $selectedAgent);

        $nowQatar = now('Asia/Qatar');
        $defaultFriday = $nowQatar->isFriday()
            ? $nowQatar->toDateString()
            : $nowQatar->copy()->previous(Carbon::FRIDAY)->toDateString();

        $baseQuery = array_filter([
            'month' => $selectedMonth,
            'specialist' => ($canManage && $selectedSpecialist) ? $selectedSpecialist->id : null,
        ], fn ($v) => $v !== null && $v !== '');

        $contentStaffId = $selectedEditor?->id ?? $selectedSpecialist?->id;
        $contentBaseQuery = array_filter([
            'month' => $selectedMonth,
            'specialist' => ($canManage && $contentStaffId) ? $contentStaffId : null,
        ], fn ($v) => $v !== null && $v !== '');

        $smmStaffId = $selectedAgent?->id ?? $selectedSpecialist?->id;
        $smmBaseQuery = array_filter([
            'month' => $selectedMonth,
            'specialist' => ($canManage && $smmStaffId) ? $smmStaffId : null,
        ], fn ($v) => $v !== null && $v !== '');

        return [
            'selectedMonth' => $selectedMonth,
            'editors' => $editors,
            'agents' => $agents,
            'specialists' => $specialists,
            'selectedEditor' => $selectedEditor,
            'selectedAgent' => $selectedAgent,
            'selectedSpecialist' => $selectedSpecialist,
            'scorecard' => $scorecard,
            'weeklyCalendar' => $this->buildWeeklyCalendarSummary($selectedMonth, $scorecard['editor_scorecard'] ?? []),
            'monthlyBrandProgress' => $this->buildMonthlyBrandProgress($selectedMonth),
            'isAdmin' => (bool) ($user && $user->isAdmin()),
            'canManage' => $canManage,
            'canUploadGraphics' => $this->canExecuteEditorWork($user),
            'canMutateInfluencers' => $this->canExecuteAgentWork($user),
            'canLogSpecialistWork' => $this->canExecuteEditorWork($user) || $this->canExecuteAgentWork($user),
            'baseQuery' => $baseQuery,
            'contentBaseQuery' => $contentBaseQuery,
            'smmBaseQuery' => $smmBaseQuery,
            'defaultFriday' => $defaultFriday,
            'defaultWeekStart' => $nowQatar->copy()->startOfWeek(Carbon::MONDAY)->toDateString(),
            'todayQatar' => $nowQatar->toDateString(),
            'platforms' => SocialMediaKpiSetting::PLATFORMS,
            'employmentStages' => SocialMediaKpiSetting::EMPLOYMENT_STAGES,
            'contentTypes' => SocialMediaContentLog::CONTENT_TYPES,
            'branches' => SocialMediaInfluencerCollab::BRANCHES,
        ];
    }

    /**
     * Build a live Content Calendar summary for the Marketing -> Content hub card,
     * scoped to the selected Editor and Month:
     *   - Current month: "X / 25 videos · Y / 4 stories today"
     *   - Past month:    "X / 25 videos · Y% stories"
     *
     * @param  array<string, mixed>  $editorScorecard
     * @return array<string, mixed>
     */
    private function buildWeeklyCalendarSummary(string $selectedMonth, array $editorScorecard = []): array
    {
        $nowQatar = now('Asia/Qatar');
        $isCurrentMonth = $selectedMonth === $nowQatar->format('Y-m');

        $anchorDateStr = null;
        if (!$isCurrentMonth) {
            $monthStart = Carbon::createFromFormat('Y-m-d', $selectedMonth . '-01', 'Asia/Qatar')->startOfMonth()->startOfDay();
            $monthEnd = $monthStart->copy()->endOfMonth()->startOfDay();
            $minDateStr = $monthStart->toDateString();
            $maxDateStr = $monthEnd->toDateString();
            $firstMonday = $monthStart->copy()->startOfWeek(Carbon::MONDAY);
            $lastMonday = $monthEnd->copy()->startOfWeek(Carbon::MONDAY);

            $latestInMonthDate = Schema::hasTable('social_content_plans')
                ? SocialContentPlan::query()
                    ->whereDate('week_start_date', '>=', $firstMonday->toDateString())
                    ->whereDate('week_start_date', '<=', $lastMonday->toDateString())
                    ->get()
                    ->map(fn (SocialContentPlan $p) => $p->exactDate()->toDateString())
                    ->filter(fn (string $d) => $d >= $minDateStr && $d <= $maxDateStr)
                    ->sortDesc()
                    ->first()
                : null;

            $anchorDateStr = $latestInMonthDate ?: $minDateStr;
        }

        $slice = ContentCalendarController::resolveMonthBoundedSlice($anchorDateStr, $selectedMonth, $nowQatar);
        $canonicalWeekStartStr = $slice['canonical_week_start']->toDateString();
        $displayStart = $slice['display_start'];
        $displayEnd = $slice['display_end'];
        $displayStartStr = $displayStart->toDateString();
        $displayEndStr = $displayEnd->toDateString();

        $totalDays = count($slice['visible_days']);
        $completedCount = 0;

        if (Schema::hasTable('social_content_plans')) {
            $plans = SocialContentPlan::where('week_start_date', $canonicalWeekStartStr)
                ->get()
                ->filter(function (SocialContentPlan $p) use ($displayStartStr, $displayEndStr): bool {
                    $exact = $p->exactDate()->toDateString();

                    return $exact >= $displayStartStr && $exact <= $displayEndStr;
                });

            $activeFeedPlans = $plans->reject(fn (SocialContentPlan $p) => $p->isStoriesOnly());
            $totalDays = $plans->isEmpty() ? count($slice['visible_days']) : $activeFeedPlans->count();
            $completedCount = min($totalDays, $activeFeedPlans->filter(fn (SocialContentPlan $p) => $p->isCompleted())->count());
        }

        $pSalon = $editorScorecard['pillars'][ContentCalendarBrand::SALON] ?? [];
        $pRituals = $editorScorecard['pillars'][ContentCalendarBrand::RITUALS] ?? [];

        $videosPosted = (int) ($pSalon['videos_completed'] ?? 0) + (int) ($pRituals['videos_completed'] ?? 0);
        $videosTarget = max(1, (int) ($pSalon['videos_due'] ?? 0) + (int) ($pRituals['videos_due'] ?? 0));
        $storiesDone = (int) ($pSalon['stories_completed'] ?? 0) + (int) ($pRituals['stories_completed'] ?? 0);
        $storiesDue = (int) ($pSalon['stories_due'] ?? 0) + (int) ($pRituals['stories_due'] ?? 0);
        $storiesPct = $storiesDue > 0 ? (int) round(($storiesDone / $storiesDue) * 100) : 0;

        $salonLabel = !empty($pSalon['scored']) ? ('Salon ' . number_format((float) $pSalon['pct'], 0) . '%') : 'Salon —';
        $ritualsLabel = !empty($pRituals['scored']) ? ('Rituals ' . number_format((float) $pRituals['pct'], 0) . '%') : 'Rituals —';
        $metaLabel = "{$salonLabel} · {$ritualsLabel} · {$videosPosted} reels · {$storiesDone} stories";

        return [
            'week_start' => $displayStartStr,
            'week_label' => $slice['range_label'],
            'is_current_week' => $slice['is_current_week'],
            'completed_count' => $completedCount,
            'total_days' => $totalDays,
            'pct' => $totalDays > 0 ? (int) round(($completedCount / $totalDays) * 100) : 0,
            'videos_posted' => $videosPosted,
            'videos_target' => $videosTarget,
            'today_stories_count' => $storiesDone,
            'daily_stories_target' => max(1, $storiesDue),
            'stories_pct' => $storiesPct,
            'meta_label' => $metaLabel,
        ];
    }

    /**
     * Live Monthly Content Calendar progress for both brands (Laleen Beauty Salon & Laleen Rituals)
     * displayed on the Marketing -> Content hub card.
     *
     * @return array<string, array<string, mixed>>
     */
    private function buildMonthlyBrandProgress(string $selectedMonth): array
    {
        $monthStart = Carbon::createFromFormat('Y-m-d', $selectedMonth . '-01', 'Asia/Qatar')->startOfMonth()->toDateString();
        $monthEnd = Carbon::createFromFormat('Y-m-d', $selectedMonth . '-01', 'Asia/Qatar')->endOfMonth()->toDateString();

        $hasStoryDays = Schema::hasTable('monthly_story_days');
        $hasStorySlots = Schema::hasTable('monthly_story_slots');
        $hasReels = Schema::hasTable('monthly_reel_items');
        $hasImports = Schema::hasTable('content_plan_imports');

        $out = [];
        foreach (ContentCalendarBrand::DEFINITIONS as $brandKey => $meta) {
            $storyDaysCount = 0;
            $storiesTotal = 0;
            $storiesPublished = 0;
            $reelsTotal = 0;
            $reelsPublished = 0;
            $lastImport = null;

            if ($hasStoryDays) {
                $storyDaysCount = MonthlyStoryDay::where('brand', $brandKey)
                    ->whereBetween('scheduled_date', [$monthStart, $monthEnd])
                    ->count();
                if ($storyDaysCount === 0) {
                    $storyDaysCount = MonthlyStoryDay::where('brand', $brandKey)->count();
                }
            }

            if ($hasStorySlots) {
                $inMonthSlots = MonthlyStorySlot::where('brand', $brandKey)
                    ->whereBetween('scheduled_date', [$monthStart, $monthEnd]);
                $storiesTotal = (clone $inMonthSlots)->count();
                if ($storiesTotal > 0) {
                    $storiesPublished = (clone $inMonthSlots)->where('status', MonthlyStorySlot::STATUS_PUBLISHED)->count();
                } else {
                    $allSlots = MonthlyStorySlot::where('brand', $brandKey);
                    $storiesTotal = (clone $allSlots)->count();
                    $storiesPublished = (clone $allSlots)->where('status', MonthlyStorySlot::STATUS_PUBLISHED)->count();
                }
            }

            if ($hasReels) {
                $inMonthReels = MonthlyReelItem::where('brand', $brandKey)
                    ->whereBetween('scheduled_date', [$monthStart, $monthEnd]);
                $reelsTotal = (clone $inMonthReels)->count();
                if ($reelsTotal > 0) {
                    $reelsPublished = (clone $inMonthReels)->where('status', MonthlyReelItem::STATUS_PUBLISHED)->count();
                } else {
                    $allReels = MonthlyReelItem::where('brand', $brandKey);
                    $reelsTotal = (clone $allReels)->count();
                    $reelsPublished = (clone $allReels)->where('status', MonthlyReelItem::STATUS_PUBLISHED)->count();
                }
            }

            if ($hasImports) {
                $lastImport = ContentPlanImport::where('brand', $brandKey)
                    ->orderByDesc('created_at')
                    ->first();
            }

            $out[$brandKey] = [
                'key' => $brandKey,
                'label' => $meta['label'],
                'subtitle' => $meta['subtitle'],
                'stories_per_day' => $meta['stories_per_day'],
                'story_days_count' => $storyDaysCount,
                'stories_total' => $storiesTotal,
                'stories_published' => $storiesPublished,
                'reels_total' => $reelsTotal,
                'reels_published' => $reelsPublished,
                'last_import_at' => $lastImport?->created_at?->diffForHumans(),
                'last_import_type' => $lastImport?->plan_type,
            ];
        }

        return $out;
    }

    private function isManager(?User $user): bool
    {
        if (!$user) {
            return false;
        }

        return $user->isAdmin() || $user->isOpsLead();
    }

    private function isEditorRole(?User $user): bool
    {
        return $user !== null && ($user->isSocialMediaEditor() || $user->isLegacySocialMediaSpecialist());
    }

    private function isAgentRole(?User $user): bool
    {
        return $user !== null && ($user->isSocialMediaAgent() || $user->isLegacySocialMediaSpecialist());
    }

    private function isSpecialist(?User $user): bool
    {
        return $user !== null && $user->isSocialMediaTeam();
    }

    private function canExecuteEditorWork(?User $user): bool
    {
        return $this->isManager($user) || $this->isEditorRole($user);
    }

    private function canExecuteAgentWork(?User $user): bool
    {
        return $this->isManager($user) || $this->isAgentRole($user);
    }

    private function requireWorkspaceAccess(?User $user): void
    {
        if (!$user) {
            abort(403);
        }
    }

    private function requireManager(?User $user): void
    {
        if (!$this->isManager($user)) {
            abort(403, 'Only Admin or Operations Manager can perform this action.');
        }
    }

    private function requireEditorMutation(?User $user): void
    {
        if (!$this->canExecuteEditorWork($user)) {
            abort(403, 'Only Social Media Editor, Admin, or Operations Manager can perform this action.');
        }
    }

    private function requireAgentMutation(?User $user): void
    {
        if (!$this->canExecuteAgentWork($user)) {
            abort(403, 'Only Social Media Agent, Admin, or Operations Manager can perform this action.');
        }
    }

    private function requireOwnOrManager(User $user, ?int $recordSpecialistId): void
    {
        if ($this->isManager($user)) {
            return;
        }

        if ($recordSpecialistId !== null && $recordSpecialistId !== (int) $user->id) {
            abort(403, 'You can only modify your own Social Media KPI logs.');
        }
    }

    /**
     * Load active CRM Services with category name and QAR price for searchable Alpine pickers.
     *
     * @return list<array{id: int, name: string, category: string, price: float}>
     */
    private function crmServicesForPicker(): array
    {
        if (!Schema::hasTable('services')) {
            return [];
        }

        return Service::query()
            ->with('category:id,name')
            ->orderBy('name')
            ->get(['id', 'name', 'category_id', 'price'])
            ->map(static fn (Service $svc): array => [
                'id' => (int) $svc->id,
                'name' => (string) $svc->name,
                'category' => (string) ($svc->category?->name ?? ''),
                'price' => round((float) ($svc->price ?? 0), 2),
            ])
            ->values()
            ->all();
    }

    /**
     * Resolve the active Social Media Agent (`social_media_agent`) user for Influencer Coordinator Name & specialist_id.
     *   - 0 active agents: returns null (never defaults to Admin / Editor / logged-in non-agent).
     *   - 1 active agent: always returns that agent, even when Admin submits.
     *   - 2+ active agents: returns the matching requested active agent, else acting user (if agent), else first agent.
     */
    private function resolveCoordinatorEditor(User $actingUser, mixed $requestedSpecialistId = null): ?User
    {
        $agents = $this->scoreService->activeAgents();
        if ($agents->isEmpty()) {
            return null;
        }

        if ($agents->count() === 1) {
            return $agents->first();
        }

        if (is_numeric($requestedSpecialistId)) {
            $matched = $agents->firstWhere('id', (int) $requestedSpecialistId);
            if ($matched) {
                return $matched;
            }
        }

        if ($this->isAgentRole($actingUser)) {
            return $agents->firstWhere('id', (int) $actingUser->id) ?? $actingUser;
        }

        return $agents->first();
    }

    /**
     * Authoritatively look up selected CRM service IDs and compute the exact summed QAR value.
     *
     * @param  array<string, mixed>  $validated
     * @return array{service_1_id: ?int, service_1: ?string, service_2_id: ?int, service_2: ?string, service_3_id: ?int, service_3: ?string, estimated_services_value_qar: ?float}
     */
    private function resolveSelectedCrmServices(array $validated): array
    {
        $slotIds = [
            1 => !empty($validated['service_1_id']) ? (int) $validated['service_1_id'] : null,
            2 => !empty($validated['service_2_id']) ? (int) $validated['service_2_id'] : null,
            3 => !empty($validated['service_3_id']) ? (int) $validated['service_3_id'] : null,
        ];

        $uniqueIds = array_values(array_unique(array_filter($slotIds, static fn (?int $id): bool => $id !== null)));
        $servicesById = ($uniqueIds !== [] && Schema::hasTable('services'))
            ? Service::query()->whereIn('id', $uniqueIds)->get(['id', 'name', 'price'])->keyBy('id')
            : collect();

        $resolved = [];
        $totalQar = 0.0;
        $selectedCount = 0;

        foreach ($slotIds as $slot => $id) {
            $svc = $id !== null ? $servicesById->get($id) : null;
            if ($svc) {
                $resolved["service_{$slot}_id"] = (int) $svc->id;
                $resolved["service_{$slot}"] = (string) $svc->name;
                $totalQar += (float) ($svc->price ?? 0);
                $selectedCount++;
            } else {
                $resolved["service_{$slot}_id"] = null;
                $resolved["service_{$slot}"] = null;
            }
        }

        $resolved['estimated_services_value_qar'] = $selectedCount > 0 ? round($totalQar, 2) : null;

        return $resolved;
    }

    private function resolveTargetSpecialistId(User $user, mixed $requestedId): ?int
    {
        if ($this->isSpecialist($user)) {
            return (int) $user->id;
        }

        return !empty($requestedId) ? (int) $requestedId : null;
    }

    private function resolveMonthKey(mixed $raw): string
    {
        $str = trim((string) ($raw ?? ''));

        return preg_match('/^\d{4}-\d{2}$/', $str) ? $str : now('Asia/Qatar')->format('Y-m');
    }

    private function redirectToModule(Request $request, string $routeName, string $monthKey, ?int $specialistId)
    {
        $params = ['month' => $monthKey];
        if ($specialistId !== null && $this->isManager($request->user())) {
            $params['specialist'] = $specialistId;
        }
        if ($request->filled('return_branch') && $request->input('return_branch') !== 'all') {
            $params['branch'] = $request->input('return_branch');
        }
        if ($request->filled('return_platform') && $request->input('return_platform') !== 'all') {
            $params['platform'] = $request->input('return_platform');
        }
        if ($request->filled('return_status') && $request->input('return_status') !== 'all') {
            $params['status'] = $request->input('return_status');
        }

        return redirect()->route($routeName, $params);
    }
}
