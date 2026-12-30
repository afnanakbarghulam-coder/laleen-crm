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
     * (DM & Comment Management, Qualified Inbound Queries).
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
     * Level 2 — DM & Comment Management (Twice-Weekly Spot Checks, 40% Weight).
     */
    public function dmManagement(Request $request)
    {
        $this->requireWorkspaceAccess($request->user());

        return view('kpi.social-media.dm-management', $this->buildSharedContext($request));
    }

    /**
     * Level 2 — Qualified Inbound Queries (Auto-Synced From CRM Organic Social Leads, 60% Weight).
     */
    public function inboundQueries(Request $request)
    {
        $user = $request->user();
        $this->requireWorkspaceAccess($user);

        $ctx = $this->buildSharedContext($request);
        $allowedFilters = ['all', 'instagram', 'tiktok', 'facebook', 'booked'];

        $rawFilter = strtolower(trim((string) $request->query('filter', '')));
        if ($rawFilter === '' && $request->filled('platform')) {
            $rawFilter = strtolower(trim((string) $request->query('platform', 'all')));
        }
        $activeFilter = in_array($rawFilter, $allowedFilters, true) ? $rawFilter : 'all';

        // Qualified Inbound Queries page shows qualified organic queries only (Pending Contact & Disqualified excluded)
        $queries = $ctx['scorecard']['records']['inbound_queries']
            ->filter(static fn ($lead): bool => ($lead->inbound_qualification_status ?: \App\Models\Lead::INBOUND_QUAL_PENDING) === \App\Models\Lead::INBOUND_QUAL_QUALIFIED)
            ->values();

        if (in_array($activeFilter, ['instagram', 'tiktok', 'facebook'], true)) {
            $queries = $queries->filter(static fn ($lead): bool => $lead->organicPlatformKey() === $activeFilter)->values();
        } elseif ($activeFilter === 'booked') {
            $queries = $queries->filter(static fn ($lead): bool => $lead->isBookedConversion())->values();
        }

        $canOpenLeadRow = (bool) ($user && ($user->isAdmin() || ! $user->isSocialMediaTeam()) && $user->canView('leads'));
        $canOpenLeadsModule = (bool) ($user && ($user->isAdmin() || ! $user->isSocialMediaEditor() || $user->isSocialMediaAgent()) && $user->canView('leads'));

        return view('kpi.social-media.inbound-queries', array_merge($ctx, [
            'activeFilter' => $activeFilter,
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
            'branches' => ['old_airport' => 'Old Airport', 'wakrah' => 'Al Wakrah'],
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

    private function requireOwnOrManager(User $user, ?int $recordSpecialistId): void
    {
        if ($this->isManager($user)) {
            return;
        }

        if ($recordSpecialistId !== null && $recordSpecialistId !== (int) $user->id) {
            abort(403, 'You can only modify your own Social Media KPI logs.');
        }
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
