<?php

namespace App\Http\Controllers\Kpi;

use App\Http\Controllers\Controller;
use App\Models\MonthlyOffer;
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
                'specialist' => $this->isManager($user) ? $request->query('specialist') : null,
                'branch' => $request->query('branch'),
                'platform' => $request->query('platform'),
            ], fn ($v) => $v !== null && $v !== '');

            return redirect()->route(self::SECTION_ROUTE_MAP[$legacySection], $params);
        }

        return view('kpi.social-media.index', $this->buildSharedContext($request));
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
     * Level 2 — KPI 4: Influencer Collaborations (2 Qualified per Branch, 20% Weight).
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
        ]));
    }

    /**
     * Level 2 — KPI 5: Qualified Inbound Queries (IG/TikTok/FB, 30% Weight).
     */
    public function inboundQueries(Request $request)
    {
        $this->requireWorkspaceAccess($request->user());

        $ctx = $this->buildSharedContext($request);
        $platformFilter = strtolower(trim((string) $request->query('platform', 'all')));
        if (!in_array($platformFilter, ['all', 'instagram', 'tiktok', 'facebook'], true)) {
            $platformFilter = 'all';
        }

        $queries = $ctx['scorecard']['records']['inbound_queries'];
        if ($platformFilter !== 'all') {
            $queries = $queries->where('platform', $platformFilter)->values();
        }

        return view('kpi.social-media.inbound-queries', array_merge($ctx, [
            'platformFilter' => $platformFilter,
            'filteredInboundQueries' => $queries,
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
            'min_reels_per_week' => ['nullable', 'integer', 'min:0', 'max:50'],
            'min_stories_per_day' => ['nullable', 'integer', 'min:0', 'max:50'],
            'min_offer_stories_per_day' => ['required', 'integer', 'min:0', 'max:30'],
            'inbound_queries_target' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'is_baseline_month' => ['nullable', 'boolean'],
            'employment_stage' => ['required', Rule::in(array_keys(SocialMediaKpiSetting::EMPLOYMENT_STAGES))],
            'working_hours' => ['nullable', 'string', 'max:120'],
            'weekly_off' => ['nullable', 'string', 'max:60'],
        ]);

        $targetUserId = !empty($validated['user_id']) ? (int) $validated['user_id'] : null;

        SocialMediaKpiSetting::updateOrCreate(
            [
                'month_key' => $validated['month_key'],
                'user_id' => $targetUserId,
            ],
            [
                'min_reels_per_week' => $validated['min_reels_per_week'] ?? null,
                'min_stories_per_day' => $validated['min_stories_per_day'] ?? null,
                'min_offer_stories_per_day' => (int) $validated['min_offer_stories_per_day'],
                'inbound_queries_target' => $validated['inbound_queries_target'] ?? null,
                'is_baseline_month' => $request->boolean('is_baseline_month'),
                'employment_stage' => $validated['employment_stage'],
                'working_hours' => filled($validated['working_hours'] ?? null) ? trim((string) $validated['working_hours']) : null,
                'weekly_off' => filled($validated['weekly_off'] ?? null) ? trim((string) $validated['weekly_off']) : null,
                'updated_by' => $user->id,
            ]
        );

        return $this->redirectToModule($request, 'kpi.social-media.index', $validated['month_key'], $targetUserId)
            ->with('success', 'Monthly Social Media KPI targets & settings saved.');
    }

    /**
     * KPI 1 — Log Friday Drive Audit (Admin / Operations Manager ONLY).
     */
    public function storeDriveAudit(Request $request)
    {
        $user = $request->user();
        $this->requireManager($user);

        $validated = $request->validate([
            'audit_date' => ['required', 'date'],
            'specialist_id' => ['nullable', 'integer', 'exists:users,id'],
            'passed' => ['required', 'boolean'],
            'unfiled_clips_count' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'within_48h_sla' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $auditDate = Carbon::parse($validated['audit_date']);
        $monthKey = $auditDate->format('Y-m');
        $specialistId = !empty($validated['specialist_id']) ? (int) $validated['specialist_id'] : null;

        SocialMediaDriveAudit::create([
            'audit_date' => $auditDate->toDateString(),
            'month_key' => $monthKey,
            'specialist_id' => $specialistId,
            'passed' => $request->boolean('passed'),
            'unfiled_clips_count' => (int) ($validated['unfiled_clips_count'] ?? 0),
            'within_48h_sla' => $request->has('within_48h_sla') ? $request->boolean('within_48h_sla') : true,
            'notes' => filled($validated['notes'] ?? null) ? trim((string) $validated['notes']) : null,
            'checked_by' => $user->id,
        ]);

        return $this->redirectToModule($request, 'kpi.social-media.asset-management', $monthKey, $specialistId)
            ->with('success', 'Friday Drive Audit logged.');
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
        $this->requireSpecialistMutation($user);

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
        $this->requireSpecialistMutation($user);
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
        $this->requireSpecialistMutation($user);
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
        $this->requireSpecialistMutation($user);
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
     * KPI 4 — Add Influencer Collaboration record.
     */
    public function storeInfluencer(Request $request)
    {
        $user = $request->user();
        $this->requireSpecialistMutation($user);

        if (!$this->isManager($user) && $request->boolean('audience_approved_by_management')) {
            abort(403, 'Only Admin or Operations Manager can approve influencer audience qualification.');
        }

        $validated = $request->validate([
            'month_key' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'specialist_id' => ['nullable', 'integer', 'exists:users,id'],
            'branch' => ['required', Rule::in(array_keys(SocialMediaInfluencerCollab::BRANCHES))],
            'influencer_name' => ['required', 'string', 'max:150'],
            'handle' => ['nullable', 'string', 'max:120'],
            'platform' => ['required', Rule::in(array_keys(SocialMediaKpiSetting::PLATFORMS))],
            'visit_date' => ['nullable', 'date'],
            'tracked_link_or_code' => ['nullable', 'string', 'max:180'],
            'audience_approved_by_management' => ['nullable', 'boolean'],
            'posted_within_72h_with_link' => ['nullable', 'boolean'],
            'clean_video_saved_to_drive' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $specialistId = $this->resolveTargetSpecialistId($user, $validated['specialist_id'] ?? null);
        $approved = $this->isManager($user) && $request->boolean('audience_approved_by_management');

        SocialMediaInfluencerCollab::create([
            'month_key' => $validated['month_key'],
            'specialist_id' => $specialistId,
            'branch' => $validated['branch'],
            'influencer_name' => trim((string) $validated['influencer_name']),
            'handle' => filled($validated['handle'] ?? null) ? trim((string) $validated['handle']) : null,
            'platform' => $validated['platform'],
            'visit_date' => !empty($validated['visit_date']) ? Carbon::parse($validated['visit_date'])->toDateString() : null,
            'tracked_link_or_code' => filled($validated['tracked_link_or_code'] ?? null) ? trim((string) $validated['tracked_link_or_code']) : null,
            'audience_approved_by_management' => $approved,
            'posted_within_72h_with_link' => $request->boolean('posted_within_72h_with_link'),
            'clean_video_saved_to_drive' => $request->boolean('clean_video_saved_to_drive'),
            'notes' => filled($validated['notes'] ?? null) ? trim((string) $validated['notes']) : null,
            'approved_by' => $approved ? $user->id : null,
            'created_by' => $user->id,
        ]);

        return $this->redirectToModule($request, 'kpi.social-media.influencers', $validated['month_key'], $specialistId)
            ->with('success', 'Influencer collaboration added.');
    }

    /**
     * KPI 4 — Update Influencer Checklist items.
     */
    public function updateInfluencer(Request $request, SocialMediaInfluencerCollab $collab)
    {
        $user = $request->user();
        $this->requireSpecialistMutation($user);
        $this->requireOwnOrManager($user, $collab->specialist_id);

        if (
            !$this->isManager($user)
            && $request->has('audience_approved_by_management')
            && $request->boolean('audience_approved_by_management') !== (bool) $collab->audience_approved_by_management
        ) {
            abort(403, 'Only Admin or Operations Manager can change management audience approval.');
        }

        $validated = $request->validate([
            'branch' => ['nullable', Rule::in(array_keys(SocialMediaInfluencerCollab::BRANCHES))],
            'influencer_name' => ['nullable', 'string', 'max:150'],
            'handle' => ['nullable', 'string', 'max:120'],
            'platform' => ['nullable', Rule::in(array_keys(SocialMediaKpiSetting::PLATFORMS))],
            'visit_date' => ['nullable', 'date'],
            'tracked_link_or_code' => ['nullable', 'string', 'max:180'],
            'audience_approved_by_management' => ['nullable', 'boolean'],
            'posted_within_72h_with_link' => ['nullable', 'boolean'],
            'clean_video_saved_to_drive' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $patch = [];
        if (array_key_exists('branch', $validated) && $validated['branch'] !== null) {
            $patch['branch'] = $validated['branch'];
        }
        if (array_key_exists('influencer_name', $validated) && filled($validated['influencer_name'])) {
            $patch['influencer_name'] = trim((string) $validated['influencer_name']);
        }
        if (array_key_exists('handle', $validated)) {
            $patch['handle'] = filled($validated['handle']) ? trim((string) $validated['handle']) : null;
        }
        if (array_key_exists('platform', $validated) && $validated['platform'] !== null) {
            $patch['platform'] = $validated['platform'];
        }
        if (array_key_exists('visit_date', $validated)) {
            $patch['visit_date'] = !empty($validated['visit_date']) ? Carbon::parse($validated['visit_date'])->toDateString() : null;
        }
        if (array_key_exists('tracked_link_or_code', $validated)) {
            $patch['tracked_link_or_code'] = filled($validated['tracked_link_or_code']) ? trim((string) $validated['tracked_link_or_code']) : null;
        }
        if ($request->has('posted_within_72h_with_link')) {
            $patch['posted_within_72h_with_link'] = $request->boolean('posted_within_72h_with_link');
        }
        if ($request->has('clean_video_saved_to_drive')) {
            $patch['clean_video_saved_to_drive'] = $request->boolean('clean_video_saved_to_drive');
        }
        if ($this->isManager($user) && $request->has('audience_approved_by_management')) {
            $newApproved = $request->boolean('audience_approved_by_management');
            $patch['audience_approved_by_management'] = $newApproved;
            $patch['approved_by'] = $newApproved ? $user->id : null;
        }
        if (array_key_exists('notes', $validated)) {
            $patch['notes'] = filled($validated['notes']) ? trim((string) $validated['notes']) : null;
        }

        if ($patch !== []) {
            $collab->update($patch);
        }

        return $this->redirectToModule($request, 'kpi.social-media.influencers', $collab->month_key, $collab->specialist_id)
            ->with('success', 'Influencer checklist updated.');
    }

    /**
     * KPI 4 — Dedicated Management Audience Approval toggle (Admin / Operations Manager ONLY).
     */
    public function toggleInfluencerApproval(Request $request, SocialMediaInfluencerCollab $collab)
    {
        $user = $request->user();
        $this->requireManager($user);

        $approved = $request->has('audience_approved_by_management')
            ? $request->boolean('audience_approved_by_management')
            : !$collab->audience_approved_by_management;

        $collab->update([
            'audience_approved_by_management' => $approved,
            'approved_by' => $approved ? $user->id : null,
        ]);

        return $this->redirectToModule($request, 'kpi.social-media.influencers', $collab->month_key, $collab->specialist_id)
            ->with('success', $approved ? 'Influencer audience approved by management.' : 'Influencer audience approval removed.');
    }

    public function destroyInfluencer(Request $request, SocialMediaInfluencerCollab $collab)
    {
        $user = $request->user();
        $this->requireSpecialistMutation($user);
        $this->requireOwnOrManager($user, $collab->specialist_id);

        if (!$this->isManager($user) && $collab->audience_approved_by_management) {
            abort(403, 'Management-approved influencer collaborations can only be deleted by Admin or Operations Manager.');
        }

        $monthKey = $collab->month_key;
        $specialistId = $collab->specialist_id;
        $collab->delete();

        return $this->redirectToModule($request, 'kpi.social-media.influencers', $monthKey, $specialistId)
            ->with('success', 'Influencer collaboration removed.');
    }

    /**
     * KPI 5 — Log Qualified Inbound Queries (IG / TikTok / FB).
     */
    public function storeInboundQuery(Request $request)
    {
        $user = $request->user();
        $this->requireSpecialistMutation($user);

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
        $this->requireSpecialistMutation($user);
        $this->requireOwnOrManager($user, $query->specialist_id);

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
        $specialists = $this->scoreService->activeSpecialists();

        $selectedSpecialist = null;
        if ($this->isSpecialist($user)) {
            $selectedSpecialist = $user;
        } else {
            $requestedId = (int) $request->query('specialist', 0);
            if ($requestedId > 0) {
                $selectedSpecialist = $specialists->firstWhere('id', $requestedId);
            }
            if (!$selectedSpecialist && $specialists->isNotEmpty()) {
                $selectedSpecialist = $specialists->first();
            }
        }

        $scorecard = $this->scoreService->buildForMonth($selectedMonth, $selectedSpecialist);

        $nowQatar = now('Asia/Qatar');
        $defaultFriday = $nowQatar->isFriday()
            ? $nowQatar->toDateString()
            : $nowQatar->copy()->previous(Carbon::FRIDAY)->toDateString();

        $canManage = $this->isManager($user);
        $baseQuery = array_filter([
            'month' => $selectedMonth,
            'specialist' => ($canManage && $selectedSpecialist) ? $selectedSpecialist->id : null,
        ], fn ($v) => $v !== null && $v !== '');

        return [
            'selectedMonth' => $selectedMonth,
            'specialists' => $specialists,
            'selectedSpecialist' => $selectedSpecialist,
            'scorecard' => $scorecard,
            'weeklyCalendar' => $this->buildWeeklyCalendarSummary($selectedMonth),
            'isAdmin' => (bool) ($user && $user->isAdmin()),
            'canManage' => $canManage,
            'canLogSpecialistWork' => $this->canMutateSpecialistLogs($user),
            'baseQuery' => $baseQuery,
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
     * Build a live weekly summary from `social_content_plans` for the 6th planner card on the Hub.
     * Strictly informational — does NOT modify the 5-pillar 100-point KPI scorecard math.
     *
     * @return array{week_start: string, week_label: string, is_current_week: bool, completed_count: int, total_days: int, pct: int}
     */
    private function buildWeeklyCalendarSummary(string $selectedMonth): array
    {
        $nowQatar = now('Asia/Qatar');
        $currentMonday = $nowQatar->copy()->startOfWeek(Carbon::MONDAY);
        $isCurrentMonth = $selectedMonth === $nowQatar->format('Y-m');

        $targetMonday = $currentMonday->copy();
        if (!$isCurrentMonth) {
            $monthStart = Carbon::createFromFormat('Y-m-d', $selectedMonth . '-01', 'Asia/Qatar')->startOfMonth();
            $monthEnd = $monthStart->copy()->endOfMonth();
            $firstMonday = $monthStart->copy()->startOfWeek(Carbon::MONDAY);
            $lastMonday = $monthEnd->copy()->startOfWeek(Carbon::MONDAY);

            $latestWeekInMonth = Schema::hasTable('social_content_plans')
                ? SocialContentPlan::query()
                    ->whereDate('week_start_date', '>=', $firstMonday->toDateString())
                    ->whereDate('week_start_date', '<=', $lastMonday->toDateString())
                    ->orderByDesc('week_start_date')
                    ->value('week_start_date')
                : null;

            $targetMonday = $latestWeekInMonth
                ? Carbon::parse($latestWeekInMonth, 'Asia/Qatar')->startOfWeek(Carbon::MONDAY)
                : $firstMonday;
        }

        $weekStartStr = $targetMonday->toDateString();
        $totalDays = 7;
        $completedCount = 0;

        if (Schema::hasTable('social_content_plans')) {
            $plans = SocialContentPlan::where('week_start_date', $weekStartStr)->get();
            $completedCount = min($totalDays, $plans->filter(fn (SocialContentPlan $p) => $p->isCompleted())->count());
        }

        return [
            'week_start' => $weekStartStr,
            'week_label' => $targetMonday->format('j M') . ' – ' . $targetMonday->copy()->addDays(6)->format('j M'),
            'is_current_week' => $weekStartStr === $currentMonday->toDateString(),
            'completed_count' => $completedCount,
            'total_days' => $totalDays,
            'pct' => (int) round(($completedCount / $totalDays) * 100),
        ];
    }

    private function isManager(?User $user): bool
    {
        if (!$user) {
            return false;
        }

        return $user->isAdmin() || in_array(strtolower(trim((string) $user->role)), ['ops_lead'], true);
    }

    private function isSpecialist(?User $user): bool
    {
        return $user !== null && strtolower(trim((string) $user->role)) === 'social_media_editor';
    }

    private function canMutateSpecialistLogs(?User $user): bool
    {
        return $this->isManager($user) || $this->isSpecialist($user);
    }

    private function requireWorkspaceAccess(?User $user): void
    {
        if (!$user) {
            abort(403);
        }

        $role = strtolower(trim((string) $user->role));
        $allowed = $this->isManager($user)
            || $role === 'social_media_editor'
            || $role === 'marketing_specialist';

        if (!$allowed) {
            abort(403, 'You do not have permission to access Social Media KPIs.');
        }
    }

    private function requireManager(?User $user): void
    {
        if (!$this->isManager($user)) {
            abort(403, 'Only Admin or Operations Manager can perform this action.');
        }
    }

    private function requireSpecialistMutation(?User $user): void
    {
        if (!$this->canMutateSpecialistLogs($user)) {
            abort(403, 'You do not have permission to log or edit Social Media KPI records.');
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
