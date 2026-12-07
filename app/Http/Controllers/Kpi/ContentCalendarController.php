<?php

namespace App\Http\Controllers\Kpi;

use App\Http\Controllers\Controller;
use App\Models\SocialContentPlan;
use App\Models\SocialContentWeek;
use App\Models\SocialDailyStoryLog;
use App\Models\SocialLateReplyLog;
use App\Models\User;
use App\Services\WeeklyContentPlanPdfParser;
use App\Support\SocialMediaKpiScoreService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Throwable;

class ContentCalendarController extends Controller
{
    public function __construct(private readonly SocialMediaKpiScoreService $scoreService)
    {
    }

    /**
     * Resolve a month-bounded calendar week slice in Asia/Qatar.
     *
     * Every visible calendar slice is strictly clamped to its active month
     * (`[$displayStart, $displayEnd] ⊆ [$monthStart, $monthEnd]`), while preserving
     * the canonical Monday `$canonicalWeekStart` for backward-compatible DB queries.
     *
     * @return array{
     *     anchor: Carbon,
     *     active_month: string,
     *     month_start: Carbon,
     *     month_end: Carbon,
     *     canonical_week_start: Carbon,
     *     canonical_week_end: Carbon,
     *     display_start: Carbon,
     *     display_end: Carbon,
     *     visible_days: array<int, array{day_name: string, date: Carbon, date_str: string}>,
     *     range_label: string,
     *     is_current_week: bool,
     *     prev_date: Carbon,
     *     next_date: Carbon
     * }
     */
    public static function resolveMonthBoundedSlice(
        ?string $weekParam = null,
        ?string $monthParam = null,
        ?Carbon $nowQatar = null
    ): array {
        $todayQatar = ($nowQatar ? $nowQatar->copy()->timezone('Asia/Qatar') : now('Asia/Qatar'))->startOfDay();
        $cleanWeek = trim((string) ($weekParam ?? ''));
        $cleanMonth = trim((string) ($monthParam ?? ''));

        $anchor = null;
        if ($cleanWeek !== '') {
            try {
                $anchor = Carbon::parse($cleanWeek, 'Asia/Qatar')->startOfDay();
            } catch (Throwable) {
                $anchor = null;
            }
        }

        if ($anchor === null && preg_match('/^\d{4}-\d{2}$/', $cleanMonth)) {
            if ($cleanMonth === $todayQatar->format('Y-m')) {
                $anchor = $todayQatar->copy();
            } else {
                $anchor = Carbon::createFromFormat('Y-m-d', $cleanMonth . '-01', 'Asia/Qatar')->startOfDay();
            }
        }

        if ($anchor === null) {
            $anchor = $todayQatar->copy();
        }

        $activeMonth = $anchor->format('Y-m');
        $monthStart = $anchor->copy()->startOfMonth()->startOfDay();
        $monthEnd = $anchor->copy()->endOfMonth()->startOfDay();

        $canonicalWeekStart = $anchor->copy()->startOfWeek(Carbon::MONDAY)->startOfDay();
        $canonicalWeekEnd = $canonicalWeekStart->copy()->endOfWeek(Carbon::SUNDAY)->startOfDay();

        $displayStart = $canonicalWeekStart->copy()->max($monthStart)->startOfDay();
        $displayEnd = $canonicalWeekEnd->copy()->min($monthEnd)->startOfDay();

        $visibleDays = [];
        for ($cursor = $displayStart->copy(); $cursor->lte($displayEnd); $cursor->addDay()) {
            $visibleDays[] = [
                'day_name' => $cursor->format('l'),
                'date' => $cursor->copy(),
                'date_str' => $cursor->toDateString(),
            ];
        }

        return [
            'anchor' => $anchor,
            'active_month' => $activeMonth,
            'month_start' => $monthStart,
            'month_end' => $monthEnd,
            'canonical_week_start' => $canonicalWeekStart,
            'canonical_week_end' => $canonicalWeekEnd,
            'display_start' => $displayStart,
            'display_end' => $displayEnd,
            'visible_days' => $visibleDays,
            'range_label' => self::formatSliceRange($displayStart, $displayEnd),
            'is_current_week' => $todayQatar->betweenIncluded($displayStart, $displayEnd),
            'prev_date' => $displayStart->copy()->subDay(),
            'next_date' => $displayEnd->copy()->addDay(),
        ];
    }

    public static function formatSliceRange(Carbon $displayStart, Carbon $displayEnd): string
    {
        if ($displayStart->isSameDay($displayEnd)) {
            return $displayStart->format('j M, Y');
        }

        return $displayStart->format('j M') . ' – ' . $displayEnd->format('j M, Y');
    }

    public function index(Request $request)
    {
        $nowQatar = now('Asia/Qatar');
        $slice = self::resolveMonthBoundedSlice(
            $request->filled('week') ? (string) $request->query('week') : null,
            $request->filled('month') ? (string) $request->query('month') : null,
            $nowQatar
        );

        $canonicalWeekStart = $slice['canonical_week_start'];
        $weekStartStr = $canonicalWeekStart->toDateString();
        $displayStart = $slice['display_start'];
        $displayEnd = $slice['display_end'];
        $displayStartStr = $displayStart->toDateString();
        $displayEndStr = $displayEnd->toDateString();
        $visibleDays = $slice['visible_days'];
        $activeMonth = $slice['active_month'];

        $selectedEditor = $this->resolveTargetEditor($request);
        $rawSpecialistQuery = $request->query('specialist') ?: $request->query('staff_id');
        $requestedSpecialistParam = is_numeric($rawSpecialistQuery) && (int) $rawSpecialistQuery > 0
            ? (int) $rawSpecialistQuery
            : null;

        // Auto-seed 1 base slot per visible day strictly inside [$displayStart, $displayEnd]
        foreach ($visibleDays as $dayMeta) {
            $dayName = $dayMeta['day_name'];
            $dateStr = $dayMeta['date_str'];

            $hasDayRow = SocialContentPlan::where('week_start_date', $weekStartStr)
                ->where('day_of_week', $dayName)
                ->exists();

            if (!$hasDayRow) {
                try {
                    SocialContentPlan::create([
                        'week_start_date' => $weekStartStr,
                        'day_of_week' => $dayName,
                        'sort_order' => 0,
                        'date' => $dateStr,
                        'branch' => 'All Branches',
                        'target_branch' => 'All Branches',
                        'assigned_user_id' => $selectedEditor?->id,
                        'assigned_to' => $selectedEditor?->name,
                        'platform' => 'instagram',
                        'platforms' => SocialContentPlan::DEFAULT_VIDEO_PLATFORMS,
                        'status' => 'pending',
                        'on_time' => true,
                    ]);
                } catch (QueryException $e) {
                    if (!str_contains($e->getMessage(), 'UNIQUE constraint failed') && !str_contains($e->getMessage(), 'Duplicate entry')) {
                        throw $e;
                    }
                }
            }
        }

        // Load only rows whose exact calendar date lies within [$displayStart, $displayEnd]
        $allSlicePlans = SocialContentPlan::where('week_start_date', $weekStartStr)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->filter(function (SocialContentPlan $plan) use ($displayStartStr, $displayEndStr): bool {
                $exact = $plan->exactDate()->toDateString();

                return $exact >= $displayStartStr && $exact <= $displayEndStr;
            })
            ->values();

        $daysGrouped = collect($visibleDays)->mapWithKeys(function (array $dayMeta) use ($allSlicePlans, $requestedSpecialistParam) {
            $dayName = $dayMeta['day_name'];
            $dayRows = $allSlicePlans
                ->filter(fn (SocialContentPlan $p) => SocialContentPlan::normalizeDayName($p->day_of_week) === $dayName)
                ->values();

            if ($requestedSpecialistParam !== null && $dayRows->count() > 1) {
                $scoped = $dayRows->filter(
                    fn (SocialContentPlan $p) => $p->assigned_user_id === null || (int) $p->assigned_user_id === $requestedSpecialistParam
                )->values();
                if ($scoped->isNotEmpty()) {
                    $dayRows = $scoped;
                }
            }

            return [$dayName => $dayRows];
        });

        $days = $daysGrouped->flatten(1)->values();

        $weekMeta = null;
        if (Schema::hasTable('social_content_weeks')) {
            $weekMeta = SocialContentWeek::where('week_start_date', $weekStartStr)->first();
        }

        // Load daily 4-story logs & plans strictly within [$displayStart, $displayEnd]
        $dailyStoryLogs = [];
        $dailyStoryPlans = [];
        if (Schema::hasTable('social_daily_story_logs')) {
            $editorId = $selectedEditor?->id;
            $weekStories = SocialDailyStoryLog::query()
                ->where('date', '>=', $displayStartStr)
                ->where('date', '<=', $displayEndStr)
                ->when($editorId !== null, function ($q) use ($editorId) {
                    $q->where(function ($sq) use ($editorId) {
                        $sq->where('user_id', $editorId)->orWhereNull('user_id');
                    });
                })
                ->orderBy('date')
                ->orderBy('id')
                ->get()
                ->groupBy(fn (SocialDailyStoryLog $l) => substr((string) $l->date, 0, 10));

            foreach ($weekStories as $dateKey => $group) {
                $chosen = $editorId !== null ? $group->firstWhere('user_id', $editorId) : null;
                $chosen = $chosen ?? $group->sortByDesc('stories_count')->first();
                $dailyStoryLogs[$dateKey] = max(0, (int) ($chosen?->stories_count ?? 0));
                $dailyStoryPlans[$dateKey] = (string) ($chosen?->stories_plan ?? '');
            }
        }

        $staff = User::where('is_active', true)->orderBy('name')->get(['id', 'name']);

        $monthStart = $slice['month_start']->copy()->startOfDay();
        $monthEnd = $slice['month_end']->copy()->endOfDay();

        $weekLateReplyLogs = collect();
        $monthLateReplyLogs = collect();
        if (Schema::hasTable('social_late_reply_logs')) {
            $weekLateReplyLogs = SocialLateReplyLog::with('logger:id,name')
                ->whereBetween('incident_at', [$displayStart->copy()->startOfDay(), $displayEnd->copy()->endOfDay()])
                ->orderByDesc('incident_at')
                ->orderByDesc('id')
                ->get();

            $monthLateReplyLogs = SocialLateReplyLog::with('logger:id,name')
                ->whereBetween('incident_at', [$monthStart, $monthEnd])
                ->orderByDesc('incident_at')
                ->orderByDesc('id')
                ->get();
        }

        $monthlySummary = $this->buildMonthlySummary($activeMonth, $selectedEditor);

        $prevDate = $slice['prev_date'];
        $nextDate = $slice['next_date'];

        $previousWeekUrl = route('kpi.content-calendar.index', array_filter([
            'week' => $prevDate->toDateString(),
            'month' => $prevDate->format('Y-m'),
            'specialist' => $requestedSpecialistParam,
        ], fn ($v) => $v !== null && $v !== ''));

        $nextWeekUrl = route('kpi.content-calendar.index', array_filter([
            'week' => $nextDate->toDateString(),
            'month' => $nextDate->format('Y-m'),
            'specialist' => $requestedSpecialistParam,
        ], fn ($v) => $v !== null && $v !== ''));

        $currentWeekUrl = route('kpi.content-calendar.index', array_filter([
            'week' => $nowQatar->toDateString(),
            'month' => $nowQatar->format('Y-m'),
            'specialist' => $requestedSpecialistParam,
        ], fn ($v) => $v !== null && $v !== ''));

        $socialMediaHubBackUrl = route('kpi.social-media.index', array_filter([
            'month' => $activeMonth,
            'specialist' => $requestedSpecialistParam,
        ], fn ($v) => $v !== null && $v !== ''));

        return view('kpi.content-calendar.index', [
            'weekStart' => $displayStart,
            'weekEnd' => $displayEnd,
            'displayStart' => $displayStart,
            'displayEnd' => $displayEnd,
            'canonicalWeekStart' => $canonicalWeekStart,
            'visibleDays' => $visibleDays,
            'rangeDisplay' => $slice['range_label'],
            'isCurrentWeek' => $slice['is_current_week'],
            'activeMonth' => $activeMonth,
            'weekMeta' => $weekMeta,
            'days' => $days,
            'daysGrouped' => $daysGrouped,
            'dailyStoryLogs' => $dailyStoryLogs,
            'dailyStoryPlans' => $dailyStoryPlans,
            'monthlySummary' => $monthlySummary,
            'selectedEditor' => $selectedEditor,
            'requestedSpecialistParam' => $requestedSpecialistParam,
            'todayQatarStr' => $nowQatar->toDateString(),
            'previousWeek' => $prevDate->toDateString(),
            'nextWeek' => $nextDate->toDateString(),
            'previousWeekUrl' => $previousWeekUrl,
            'nextWeekUrl' => $nextWeekUrl,
            'currentWeekUrl' => $currentWeekUrl,
            'socialMediaHubBackUrl' => $socialMediaHubBackUrl,
            'currentWeek' => $weekStartStr,
            'staff' => $staff,
            'weeklyStats' => $this->weeklyStats($weekStartStr, $displayStart, $displayEnd),
            'weekLateReplyLogs' => $weekLateReplyLogs,
            'monthLateReplyLogs' => $monthLateReplyLogs,
            'lateRepliesMonthLabel' => $monthStart->format('F Y'),
        ]);
    }

    private function resolveTargetEditor(Request $request): ?User
    {
        $user = $request->user();
        if ($user && $user->isSocialMediaEditor()) {
            return $user;
        }

        $requestedId = (int) (
            $request->query('specialist')
            ?: $request->input('specialist_id')
            ?: $request->input('user_id')
            ?: $request->query('staff_id')
            ?: 0
        );
        if ($requestedId > 0) {
            $matched = User::find($requestedId);
            if ($matched) {
                return $matched;
            }
        }

        return $this->scoreService->activeEditors()->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function buildMonthlySummary(string $monthKey, ?User $editor = null): array
    {
        $scorecard = $this->scoreService->buildEditorScorecard($monthKey, $editor);
        $pCal = $scorecard['pillars']['calendar_execution'];

        $videosPosted = (int) ($pCal['videos_posted'] ?? 0);
        $videosTarget = max(1, (int) ($pCal['videos_target'] ?? 25));
        $videosPct = min(100, (int) round(($videosPosted / $videosTarget) * 100));

        $storiesCapped = (int) ($pCal['stories_capped_total'] ?? 0);
        $storiesExpected = (int) ($pCal['stories_expected_mtd'] ?? 0);
        $dailyStoriesTarget = max(1, (int) ($pCal['daily_stories_target'] ?? 4));
        $storiesPct = min(100, (int) round((float) ($pCal['stories_pct'] ?? 0)));

        $onTimePosted = (int) ($pCal['posted_on_time_count'] ?? 0);
        $plannedCount = (int) ($pCal['planned_count'] ?? 0);
        $lateCount = (int) ($pCal['late_count'] ?? 0);
        $onTimePct = (int) round((float) ($pCal['on_time_pct'] ?? 0));

        return [
            'month_key' => $scorecard['month_key'],
            'month_label' => $scorecard['month_label'],
            'is_current_month' => (bool) $scorecard['is_current_month'],
            'elapsed_days' => (int) ($pCal['elapsed_days'] ?? 0),
            'days_in_month' => (int) ($pCal['days_in_month'] ?? 30),
            'videos_posted' => $videosPosted,
            'videos_target' => $videosTarget,
            'videos_pct' => $videosPct,
            'stories_capped_total' => $storiesCapped,
            'stories_expected_mtd' => $storiesExpected,
            'daily_stories_target' => $dailyStoriesTarget,
            'stories_pct' => $storiesPct,
            'on_time_posted' => $onTimePosted,
            'planned_count' => $plannedCount,
            'late_count' => $lateCount,
            'on_time_pct' => $onTimePct,
        ];
    }

    private function resolveSummaryMonthForPlan(Request $request, SocialContentPlan $plan): string
    {
        $raw = trim((string) ($request->input('month_key') ?? $request->query('month') ?? ''));
        if (preg_match('/^\d{4}-\d{2}$/', $raw)) {
            return $raw;
        }

        return $plan->exactDate()->format('Y-m');
    }

    /**
     * Add an additional video/post slot on a specific day of the week (multi-slot daily planning).
     */
    public function addDayItem(Request $request)
    {
        $this->requireCalendarEdit($request);

        $validated = $request->validate([
            'week_start_date' => 'required|date',
            'day_of_week' => 'required|string|max:24',
            'specialist_id' => 'nullable|integer|exists:users,id',
            'month_key' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
            'format' => 'nullable|string|max:120',
            'branch' => ['nullable', Rule::in(SocialContentPlan::BRANCHES)],
        ]);

        $weekStartCarbon = Carbon::parse($validated['week_start_date'], 'Asia/Qatar')->startOfWeek(Carbon::MONDAY);
        $weekStartStr = $weekStartCarbon->toDateString();
        $dayName = SocialContentPlan::normalizeDayName($validated['day_of_week']);

        if (!in_array($dayName, SocialContentPlan::DAYS_OF_WEEK, true)) {
            return response()->json(['message' => 'Invalid day of week.'], 422);
        }

        $dayIdx = array_search($dayName, SocialContentPlan::DAYS_OF_WEEK, true);
        $exactDate = $weekStartCarbon->copy()->addDays((int) $dayIdx)->toDateString();

        $nextSortOrder = (int) SocialContentPlan::where('week_start_date', $weekStartStr)
            ->where('day_of_week', $dayName)
            ->max('sort_order') + 1;

        $targetEditor = $this->resolveTargetEditor($request);
        $branch = SocialContentPlan::normalizeBranch($validated['branch'] ?? 'All Branches');
        $format = trim((string) ($validated['format'] ?? '')) ?: 'Reel / Short Video';

        $plan = SocialContentPlan::create([
            'week_start_date' => $weekStartStr,
            'date' => $exactDate,
            'day_of_week' => $dayName,
            'sort_order' => $nextSortOrder,
            'branch' => $branch,
            'target_branch' => $branch === 'Al Wakrah' ? 'Wakrah' : $branch,
            'assigned_user_id' => $targetEditor?->id,
            'assigned_to' => $targetEditor?->name,
            'format' => $format,
            'platform' => 'instagram',
            'platforms' => SocialContentPlan::DEFAULT_VIDEO_PLATFORMS,
            'status' => 'pending',
            'on_time' => true,
        ]);

        $monthKey = $this->resolveSummaryMonthForPlan($request, $plan);

        return response()->json([
            'message' => 'Post slot added.',
            'plan' => $this->serializePlan($plan),
            'weekly_stats' => $this->weeklyStatsForPlan($plan),
            'monthly_summary' => $this->buildMonthlySummary($monthKey, $targetEditor),
        ], 201);
    }

    /**
     * Remove an extra added post slot on a day (preserves at least 1 base slot per day).
     */
    public function destroyItem(Request $request, SocialContentPlan $plan)
    {
        $this->requireCalendarEdit($request);

        $weekStartStr = substr((string) $plan->week_start_date, 0, 10);
        $dayName = SocialContentPlan::normalizeDayName($plan->day_of_week);
        $monthKey = $this->resolveSummaryMonthForPlan($request, $plan);
        $targetEditor = $this->resolveTargetEditor($request);

        $siblingCount = SocialContentPlan::where('week_start_date', $weekStartStr)
            ->where('day_of_week', $dayName)
            ->count();

        if ($siblingCount <= 1) {
            return response()->json([
                'message' => 'Each day keeps at least one base slot. Clear its fields instead.',
            ], 422);
        }

        $deletedId = $plan->id;
        $planExactDateStr = $plan->exactDate()->toDateString();
        $plan->delete();

        $slice = self::resolveMonthBoundedSlice($planExactDateStr);

        return response()->json([
            'message' => 'Post slot removed.',
            'deleted_id' => $deletedId,
            'weekly_stats' => $this->weeklyStats(
                $slice['canonical_week_start']->toDateString(),
                $slice['display_start'],
                $slice['display_end']
            ),
            'monthly_summary' => $this->buildMonthlySummary($monthKey, $targetEditor),
        ]);
    }

    /**
     * Save daily 4-Story tracker count and/or daily Stories plan text
     * (decoupled from Reels/video slots, applies 7 days/week, preserves untouched fields).
     */
    public function updateDailyStories(Request $request)
    {
        $this->requireCalendarEdit($request);

        $validated = $request->validate([
            'date' => 'required|date',
            'stories_count' => 'nullable|integer|min:0|max:20',
            'stories_plan' => 'nullable|string|max:5000',
            'user_id' => 'nullable|integer|exists:users,id',
            'specialist_id' => 'nullable|integer|exists:users,id',
            'notes' => 'nullable|string|max:255',
            'month_key' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
        ]);

        if (
            !$request->exists('stories_count')
            && !$request->exists('stories_plan')
            && !$request->exists('notes')
        ) {
            return response()->json([
                'message' => 'Provide stories_count or stories_plan to update.',
            ], 422);
        }

        $dateCarbon = Carbon::parse($validated['date'], 'Asia/Qatar');
        $dateStr = $dateCarbon->toDateString();
        $targetEditor = $this->resolveTargetEditor($request);
        $count = ($request->exists('stories_count') && $validated['stories_count'] !== null)
            ? (int) $validated['stories_count']
            : null;

        $log = SocialDailyStoryLog::upsertForDate(
            date: $dateStr,
            userId: $targetEditor?->id,
            storiesCount: $count,
            updatedBy: $request->user()?->id,
            notes: $validated['notes'] ?? null,
            updateNotes: $request->exists('notes'),
            storiesPlan: $validated['stories_plan'] ?? null,
            updateStoriesPlan: $request->exists('stories_plan')
        );

        $monthKey = trim((string) ($validated['month_key'] ?? '')) ?: $dateCarbon->format('Y-m');
        $monthlySummary = $this->buildMonthlySummary($monthKey, $targetEditor);
        $dailyTarget = (int) ($monthlySummary['daily_stories_target'] ?? 4);

        return response()->json([
            'message' => 'Stories updated.',
            'date' => $dateStr,
            'user_id' => $log->user_id,
            'stories_count' => (int) $log->stories_count,
            'stories_plan' => (string) ($log->stories_plan ?? ''),
            'daily_target' => $dailyTarget,
            'completed' => (int) $log->stories_count >= $dailyTarget,
            'monthly_summary' => $monthlySummary,
        ]);
    }

    private function requireCalendarEdit(Request $request): void
    {
        if ($request->user()?->isSocialMediaAgent()) {
            abort(403, 'Social Media Agent has read-only access to the Weekly Content Calendar.');
        }
    }

    /**
     * Upload a 1-Week Social Media Content Plan PDF and extract structured metadata + 7 daily deliverables via Gemini.
     */
    public function importPdf(Request $request, WeeklyContentPlanPdfParser $parser)
    {
        $this->requireCalendarEdit($request);
        $validated = $request->validate([
            'week_start_date' => 'required|date',
            'plan_pdf' => 'required_without:pdf|nullable|file|mimes:pdf|max:10240',
            'pdf' => 'required_without:plan_pdf|nullable|file|mimes:pdf|max:10240',
            'auto_detect_week' => 'nullable|boolean',
        ]);

        $pdfFile = $request->file('plan_pdf') ?? $request->file('pdf');

        try {
            $extracted = $parser->parsePdf($pdfFile);
        } catch (Throwable $e) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $e->getMessage(),
                ], 422);
            }

            return redirect()
                ->back()
                ->with('error', $e->getMessage());
        }

        $autoDetect = $request->boolean('auto_detect_week', true);
        $explicitDate = trim((string) ($extracted['explicit_anchor_date'] ?? $extracted['explicit_week_start_date'] ?? ''));

        $targetAnchorStr = ($autoDetect && $explicitDate !== '')
            ? $explicitDate
            : (string) $validated['week_start_date'];

        $slice = self::resolveMonthBoundedSlice($targetAnchorStr);
        $targetMonday = $slice['canonical_week_start'];
        $weekStartStr = $targetMonday->toDateString();
        $displayStart = $slice['display_start'];
        $displayEnd = $slice['display_end'];
        $displayStartStr = $displayStart->toDateString();
        $visibleDays = $slice['visible_days'];
        $rangeLabel = $slice['range_label'];

        $weekMeta = null;

        DB::transaction(function () use ($weekStartStr, $visibleDays, $extracted, $pdfFile, &$weekMeta) {
            if (Schema::hasTable('social_content_weeks')) {
                $existingMeta = SocialContentWeek::where('week_start_date', $weekStartStr)->first();

                $weekMeta = SocialContentWeek::updateOrCreate(
                    ['week_start_date' => $weekStartStr],
                    [
                        'strategy_objective' => $extracted['strategy_objective'] ?? $existingMeta?->strategy_objective,
                        'pro_tips' => !empty($extracted['pro_tips']) ? $extracted['pro_tips'] : ($existingMeta?->pro_tips ?? []),
                        'hashtags' => $extracted['hashtags'] ?? $existingMeta?->hashtags,
                        'source_pdf_name' => $pdfFile->getClientOriginalName(),
                        'uploaded_at' => now('Asia/Qatar'),
                        'uploaded_by' => auth()->id(),
                    ]
                );
            }

            // Write parsed rows strictly for days inside the visible month-clamped [$displayStart, $displayEnd] slice
            foreach ($visibleDays as $dayMeta) {
                $dayName = $dayMeta['day_name'];
                $dateStr = $dayMeta['date_str'];
                $dayData = $extracted['days'][$dayName] ?? [];

                $existing = SocialContentPlan::where('week_start_date', $weekStartStr)
                    ->where('day_of_week', $dayName)
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->first();

                $preservedBranch = $existing ? $existing->effectiveBranch() : 'All Branches';
                $preservedAssignedTo = $existing?->assigned_to;
                $preservedAssignedUserId = $existing?->assigned_user_id;

                $alreadyPosted = $existing && $existing->isCompleted();
                $preservedProofUrl = $existing?->effectiveProofUrl() ?: null;
                $preservedStoryVerified = (bool) ($existing?->is_story_verified ?? false);
                $preservedStatus = $alreadyPosted ? 'posted' : ($existing?->status ?: 'pending');
                $preservedPostedAt = $existing?->posted_at ?? $existing?->reel_posted_at ?? $existing?->stories_posted_at;
                $preservedOnTime = $existing ? ($existing->on_time ?? true) : true;

                $plan = $existing ?: new SocialContentPlan([
                    'week_start_date' => $weekStartStr,
                    'day_of_week' => $dayName,
                    'sort_order' => 0,
                ]);

                $plan->date = $dateStr;
                $plan->branch = $preservedBranch;
                $plan->target_branch = $preservedBranch === 'Al Wakrah' ? 'Wakrah' : $preservedBranch;
                $plan->assigned_to = $preservedAssignedTo;
                $plan->assigned_user_id = $preservedAssignedUserId;

                if (filled($dayData['focus'] ?? null)) {
                    $plan->focus = $dayData['focus'];
                }
                if (filled($dayData['format'] ?? null)) {
                    $plan->format = $dayData['format'];
                }
                if (filled($dayData['visual_concept'] ?? null)) {
                    $plan->visual_concept = $dayData['visual_concept'];
                }
                if (filled($dayData['caption_cta'] ?? null)) {
                    $plan->caption_cta = $dayData['caption_cta'];
                }

                if ($plan->platforms === null) {
                    $plan->platforms = $plan->isVideo()
                        ? SocialContentPlan::DEFAULT_VIDEO_PLATFORMS
                        : ['instagram'];
                }

                $plan->proof_url = $preservedProofUrl;
                $plan->is_story_verified = $preservedStoryVerified;
                $plan->status = $preservedStatus;
                $plan->posted_at = $preservedPostedAt;
                $plan->on_time = $preservedOnTime;

                $this->syncLegacyColumns($plan);
                $plan->save();
            }
        });

        $message = "Content plan imported for {$rangeLabel}";
        $redirectParams = array_filter([
            'week' => $displayStartStr,
            'specialist' => $request->input('specialist'),
        ], fn ($v) => $v !== null && $v !== '');

        if ($request->expectsJson()) {
            session()->flash('success', $message);

            return response()->json([
                'message' => $message,
                'week_start_date' => $displayStartStr,
                'redirect_url' => route('kpi.content-calendar.index', $redirectParams),
                'week_meta' => $weekMeta,
                'weekly_stats' => $this->weeklyStats($weekStartStr, $displayStart, $displayEnd),
            ]);
        }

        return redirect()
            ->route('kpi.content-calendar.index', $redirectParams)
            ->with('success', $message);
    }

    /**
     * Permanently clear deliverable slots strictly within the active month-clamped slice
     * (never deleting prior- or next-month rows that share the same canonical Monday).
     */
    public function destroyWeek(Request $request)
    {
        abort_unless($request->user()?->isAdmin(), 403, 'Only Admin can delete a weekly content plan.');

        $validated = $request->validate([
            'week_start_date' => 'required|date',
            'month' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
            'specialist' => 'nullable|integer',
        ]);

        $slice = self::resolveMonthBoundedSlice($validated['week_start_date'], $validated['month'] ?? null);
        $canonicalWeekStartStr = $slice['canonical_week_start']->toDateString();
        $displayStartStr = $slice['display_start']->toDateString();
        $displayEndStr = $slice['display_end']->toDateString();
        $rangeLabel = $slice['range_label'];

        DB::transaction(function () use ($canonicalWeekStartStr, $displayStartStr, $displayEndStr) {
            $idsInSlice = SocialContentPlan::where('week_start_date', $canonicalWeekStartStr)
                ->get()
                ->filter(function (SocialContentPlan $plan) use ($displayStartStr, $displayEndStr): bool {
                    $exact = $plan->exactDate()->toDateString();

                    return $exact >= $displayStartStr && $exact <= $displayEndStr;
                })
                ->pluck('id')
                ->all();

            if (!empty($idsInSlice)) {
                SocialContentPlan::whereIn('id', $idsInSlice)->delete();
            }

            if (Schema::hasTable('social_content_weeks')) {
                $hasRemainingSiblingMonthRows = SocialContentPlan::where('week_start_date', $canonicalWeekStartStr)->exists();
                if (!$hasRemainingSiblingMonthRows) {
                    SocialContentWeek::where('week_start_date', $canonicalWeekStartStr)->delete();
                }
            }
        });

        $flashMessage = "Success: Content calendar for {$rangeLabel} has been deleted.";
        $redirectParams = array_filter([
            'week' => $displayStartStr,
            'month' => $validated['month'] ?? null,
            'specialist' => $validated['specialist'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');

        if ($request->expectsJson()) {
            session()->flash('success', $flashMessage);

            return response()->json([
                'message' => $flashMessage,
                'week_start_date' => $displayStartStr,
                'redirect_url' => route('kpi.content-calendar.index', $redirectParams),
            ]);
        }

        return redirect()
            ->route('kpi.content-calendar.index', $redirectParams)
            ->with('success', $flashMessage);
    }

    /**
     * Inline update for weekly strategy objective, pro-tips, and hashtags.
     */
    public function updateWeekMeta(Request $request)
    {
        $this->requireCalendarEdit($request);

        $validated = $request->validate([
            'week_start_date' => 'required|date',
            'strategy_objective' => 'nullable|string|max:10000',
            'hashtags' => 'nullable|string|max:3000',
            'pro_tips' => 'nullable',
        ]);

        $weekStartStr = Carbon::parse($validated['week_start_date'])->startOfWeek(Carbon::MONDAY)->toDateString();

        $proTips = null;
        $hasProTipsKey = $request->has('pro_tips');
        if ($hasProTipsKey) {
            $rawTips = $request->input('pro_tips');
            if (is_array($rawTips)) {
                $proTips = [];
                foreach ($rawTips as $entry) {
                    if (is_array($entry)) {
                        $title = trim((string) ($entry['title'] ?? ''));
                        $body = trim((string) ($entry['body'] ?? ''));
                        if ($title !== '' || $body !== '') {
                            $proTips[] = [
                                'title' => $title !== '' ? $title : 'Pro-Tip',
                                'body' => $body,
                            ];
                        }
                    } elseif (is_string($entry) && trim($entry) !== '') {
                        $proTips[] = ['title' => 'Pro-Tip', 'body' => trim($entry)];
                    }
                }
            } elseif (is_string($rawTips)) {
                $lines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $rawTips) ?: [])));
                $proTips = [];
                foreach ($lines as $line) {
                    if (str_contains($line, ':')) {
                        [$t, $b] = explode(':', $line, 2);
                        $proTips[] = ['title' => trim($t) ?: 'Pro-Tip', 'body' => trim($b)];
                    } else {
                        $proTips[] = ['title' => 'Pro-Tip', 'body' => $line];
                    }
                }
            }
        }

        $existing = SocialContentWeek::where('week_start_date', $weekStartStr)->first();

        $payload = [];
        if ($request->exists('strategy_objective')) {
            $val = trim((string) ($validated['strategy_objective'] ?? ''));
            $payload['strategy_objective'] = $val !== '' ? $val : null;
        }
        if ($request->exists('hashtags')) {
            $val = trim((string) ($validated['hashtags'] ?? ''));
            $payload['hashtags'] = $val !== '' ? $val : null;
        }
        if ($hasProTipsKey) {
            $payload['pro_tips'] = $proTips ?? [];
        } elseif (!$existing) {
            $payload['pro_tips'] = [];
        }

        $meta = SocialContentWeek::updateOrCreate(
            ['week_start_date' => $weekStartStr],
            $payload
        );

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Weekly strategy saved.',
                'week_meta' => [
                    'strategy_objective' => $meta->strategy_objective,
                    'hashtags' => $meta->hashtags,
                    'pro_tips' => $meta->normalizedProTips(),
                ],
            ]);
        }

        return redirect()
            ->route('kpi.content-calendar.index', ['week' => $weekStartStr])
            ->with('success', 'Weekly strategy saved.');
    }

    /**
     * Inline update for a single daily deliverable row (focus, format, visual_concept, caption_cta, branch, assigned_to, proof_url, status).
     */
    public function updateDayInline(Request $request, SocialContentPlan $plan)
    {
        $this->requireCalendarEdit($request);

        $validated = $request->validate([
            'branch' => ['nullable', Rule::in(SocialContentPlan::BRANCHES)],
            'target_branch' => ['nullable', Rule::in(SocialContentPlan::BRANCHES)],
            'assigned_user_id' => 'nullable|integer|exists:users,id',
            'assigned_to' => 'nullable|string|max:255',
            'focus' => 'nullable|string|max:255',
            'format' => 'nullable|string|max:120',
            'platform' => ['nullable', Rule::in(array_keys(SocialContentPlan::PLATFORMS))],
            'platforms' => 'nullable|array',
            'platforms.*' => ['string', Rule::in(array_keys(SocialContentPlan::PLATFORMS))],
            'visual_concept' => 'nullable|string|max:5000',
            'caption_cta' => 'nullable|string|max:5000',
            'proof_url' => 'nullable|string|max:2048',
            'is_story_verified' => 'nullable|boolean',
            'status' => ['nullable', Rule::in(SocialContentPlan::STATUSES)],
            'month_key' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
            'specialist_id' => 'nullable|integer|exists:users,id',
        ]);

        $targetEditor = $this->resolveTargetEditor($request);

        if ($request->exists('branch') || $request->exists('target_branch')) {
            $rawBranch = $validated['branch'] ?? $validated['target_branch'] ?? 'All Branches';
            $normalizedBranch = SocialContentPlan::normalizeBranch($rawBranch);
            $plan->branch = $normalizedBranch;
            $plan->target_branch = $normalizedBranch === 'Al Wakrah' ? 'Wakrah' : $normalizedBranch;
        } elseif (empty($plan->branch)) {
            $plan->branch = 'All Branches';
            $plan->target_branch = 'All Branches';
        }

        if ($request->exists('assigned_user_id')) {
            $uid = $validated['assigned_user_id'] ?? null;
            $plan->assigned_user_id = $uid ?: null;
            $plan->assigned_to = $uid ? User::where('id', $uid)->value('name') : null;
        } elseif ($request->exists('assigned_to')) {
            $assigneeName = trim((string) ($validated['assigned_to'] ?? ''));
            $plan->assigned_to = $assigneeName !== '' ? $assigneeName : null;
            $plan->assigned_user_id = $assigneeName !== ''
                ? User::where('name', $assigneeName)->value('id')
                : null;
        } elseif (empty($plan->assigned_user_id) && $targetEditor) {
            $plan->assigned_user_id = $targetEditor->id;
            $plan->assigned_to = $targetEditor->name;
        }

        if ($request->exists('focus')) {
            $val = trim((string) ($validated['focus'] ?? ''));
            $plan->focus = $val !== '' ? $val : null;
        }

        if ($request->exists('format')) {
            $val = trim((string) ($validated['format'] ?? ''));
            $plan->format = $val !== '' ? $val : null;

            if ($plan->isStoriesOnly($plan->format)) {
                $plan->content_type = SocialContentPlan::CONTENT_TYPE_STORIES_ONLY;
                $plan->is_reel_skipped = true;
                $plan->is_story_verified = false;
                $plan->proof_url = null;
                $plan->status = 'pending';
                $plan->posted_at = null;
                $plan->on_time = true;
            } else {
                $plan->is_reel_skipped = false;
                $plan->content_type = $plan->deriveContentType($plan->format);
                if (!$plan->isStoryFormat() && $plan->is_story_verified && empty($plan->proof_url)) {
                    $plan->is_story_verified = false;
                    $plan->status = 'pending';
                    $plan->posted_at = null;
                    $plan->on_time = true;
                }
            }
        }

        if ($request->exists('platforms')) {
            $cleanPlatforms = SocialContentPlan::normalizePlatforms($validated['platforms'] ?? []);
            if ($cleanPlatforms === []) {
                $cleanPlatforms = ['instagram'];
            }
            $plan->platforms = $cleanPlatforms;
            $plan->platform = $cleanPlatforms[0];
        } elseif ($request->exists('platform') && filled($validated['platform'] ?? null)) {
            $plat = strtolower(trim((string) $validated['platform']));
            $plan->platform = $plat;
            $plan->platforms = [$plat];
        }

        if ($request->exists('visual_concept')) {
            $val = trim((string) ($validated['visual_concept'] ?? ''));
            $plan->visual_concept = $val !== '' ? $val : null;
        }

        if ($request->exists('caption_cta')) {
            $val = trim((string) ($validated['caption_cta'] ?? ''));
            $plan->caption_cta = $val !== '' ? $val : null;
        }

        if ($request->exists('proof_url')) {
            $rawProof = trim((string) ($validated['proof_url'] ?? ''));
            if ($rawProof === '') {
                $plan->proof_url = null;
            } else {
                $normalizedUrl = $this->normalizeProofUrl($rawProof);
                if ($normalizedUrl === null) {
                    return response()->json([
                        'message' => 'Please enter a valid live URL (e.g., https://instagram.com/reel/...).',
                    ], 422);
                }
                $plan->proof_url = $normalizedUrl;
            }
        }

        if ($request->exists('is_story_verified')) {
            $wantsStoryVerified = $request->boolean('is_story_verified');
            if ($wantsStoryVerified && !$plan->isStoryFormat()) {
                return response()->json([
                    'message' => 'Story verification is only available for Story formats. Please attach a live Post/Reel URL.',
                ], 422);
            }
            $plan->is_story_verified = $wantsStoryVerified;
        }

        $hasValidProof = filled($plan->proof_url) && filter_var($plan->proof_url, FILTER_VALIDATE_URL) !== false;
        $hasStoryProof = $plan->isStoryFormat() && (bool) $plan->is_story_verified;

        if ($plan->isStoriesOnly()) {
            if ($request->exists('status') && ($validated['status'] ?? null) === 'posted') {
                return response()->json([
                    'message' => 'This slot is marked No Reel (Stories Only). Switch format to a post or video to mark it posted.',
                ], 422);
            }
            $plan->status = 'pending';
            $plan->posted_at = null;
            $plan->on_time = true;
            $plan->is_reel_skipped = true;
        } elseif ($request->exists('status')) {
            if ($validated['status'] === 'posted') {
                if (!$hasValidProof && !$hasStoryProof) {
                    return response()->json([
                        'message' => $this->missingProofMessage($plan),
                    ], 422);
                }
                $plan->status = 'posted';
                $plan->posted_at = $plan->posted_at ?? now('Asia/Qatar');
                $plan->on_time = $plan->computeOnTime($plan->posted_at);
            } else {
                $plan->status = 'pending';
                $plan->posted_at = null;
                $plan->on_time = true;
            }
        } elseif ($request->exists('proof_url') || $request->exists('is_story_verified')) {
            // Entering a valid live URL or checking Story Verified automatically unlocks/marks Posted
            if ($hasValidProof || $hasStoryProof) {
                $plan->status = 'posted';
                $plan->posted_at = $plan->posted_at ?? now('Asia/Qatar');
                $plan->on_time = $plan->computeOnTime($plan->posted_at);
            } else {
                $plan->status = 'pending';
                $plan->posted_at = null;
                $plan->on_time = true;
            }
        }

        $this->syncLegacyColumns($plan);
        $plan->save();

        $monthKey = $this->resolveSummaryMonthForPlan($request, $plan);

        return response()->json([
            'message' => 'Saved.',
            'plan' => $this->serializePlan($plan),
            'weekly_stats' => $this->weeklyStatsForPlan($plan),
            'monthly_summary' => $this->buildMonthlySummary($monthKey, $targetEditor),
        ]);
    }

    public function updateWeek(Request $request)
    {
        $this->requireCalendarEdit($request);

        $validated = $request->validate([
            'week_start_date' => 'required|date',
            'days' => 'nullable|array',
            'days.*.branch' => ['nullable', Rule::in(SocialContentPlan::BRANCHES)],
            'days.*.target_branch' => ['nullable', Rule::in(SocialContentPlan::BRANCHES)],
            'days.*.assigned_user_id' => 'nullable|integer|exists:users,id',
            'days.*.assigned_to' => 'nullable|string|max:255',
            'days.*.focus' => 'nullable|string|max:255',
            'days.*.format' => 'nullable|string|max:120',
            'days.*.visual_concept' => 'nullable|string|max:5000',
            'days.*.caption_cta' => 'nullable|string|max:5000',
            'days.*.proof_url' => 'nullable|string|max:2048',
            'days.*.is_story_verified' => 'nullable|boolean',
            'days.*.status' => ['nullable', Rule::in(SocialContentPlan::STATUSES)],
            'days.*.reel_pillar' => ['nullable', Rule::in(SocialContentPlan::REEL_PILLARS)],
            'days.*.reel_content' => 'nullable|string|max:5000',
            'days.*.reel_link' => 'nullable|string|max:2048',
            'days.*.stories_content' => 'nullable|string|max:5000',
            'days.*.is_reel_posted' => 'nullable|boolean',
            'days.*.are_stories_posted' => 'nullable|boolean',
            'days.*.is_reel_skipped' => 'nullable|boolean',
        ]);

        $weekStartCarbon = Carbon::parse($validated['week_start_date'], 'Asia/Qatar')->startOfWeek(Carbon::MONDAY);
        $weekStart = $weekStartCarbon->toDateString();
        $days = $validated['days'] ?? [];
        $gateErrors = [];

        $requestedSkipDays = collect(SocialContentPlan::DAYS_OF_WEEK)
            ->filter(fn ($dayName) => $request->boolean("days.{$dayName}.is_reel_skipped"));

        if ($requestedSkipDays->count() > SocialContentPlan::MAX_REEL_SKIP_DAYS) {
            $gateErrors[] = "Weekly target is 4 Reels — you can only mark up to 3 days per week as 'No Reel Scheduled'.";
        }

        $allowedSkipDays = $requestedSkipDays->take(SocialContentPlan::MAX_REEL_SKIP_DAYS);

        DB::transaction(function () use ($weekStart, $weekStartCarbon, $days, $request, $allowedSkipDays, &$gateErrors) {
            foreach (SocialContentPlan::DAYS_OF_WEEK as $idx => $dayName) {
                $content = $days[$dayName] ?? [];
                $existing = SocialContentPlan::where('week_start_date', $weekStart)
                    ->where('day_of_week', $dayName)
                    ->orderBy('sort_order')
                    ->orderBy('id')
                    ->first();

                $usesUnifiedFields = array_key_exists('focus', $content)
                    || array_key_exists('format', $content)
                    || array_key_exists('visual_concept', $content)
                    || array_key_exists('caption_cta', $content)
                    || array_key_exists('proof_url', $content)
                    || array_key_exists('status', $content)
                    || array_key_exists('is_story_verified', $content);

                $rawBranch = $content['branch'] ?? $content['target_branch'] ?? ($existing?->effectiveBranch() ?? 'All Branches');
                $normalizedBranch = SocialContentPlan::normalizeBranch($rawBranch);
                $targetBranch = $normalizedBranch === 'Al Wakrah' ? 'Wakrah' : $normalizedBranch;

                if ($usesUnifiedFields) {
                    $plan = $existing ?: new SocialContentPlan([
                        'week_start_date' => $weekStart,
                        'day_of_week' => $dayName,
                    ]);

                    $plan->date = $weekStartCarbon->copy()->addDays($idx)->toDateString();
                    $plan->branch = $normalizedBranch;
                    $plan->target_branch = $targetBranch;
                    $plan->assigned_to = $content['assigned_to'] ?? $plan->assigned_to;
                    $plan->assigned_user_id = $content['assigned_user_id'] ?? $plan->assigned_user_id;
                    $plan->focus = $content['focus'] ?? $plan->focus;
                    $plan->format = $content['format'] ?? $plan->format;
                    $plan->visual_concept = $content['visual_concept'] ?? $plan->visual_concept;
                    $plan->caption_cta = $content['caption_cta'] ?? $plan->caption_cta;

                    $rawProof = trim((string) ($content['proof_url'] ?? ''));
                    $plan->proof_url = $rawProof !== '' ? $this->normalizeProofUrl($rawProof) : null;
                    $plan->is_story_verified = $plan->isStoryFormat() && $request->boolean("days.{$dayName}.is_story_verified");

                    $wantsPosted = ($content['status'] ?? null) === 'posted'
                        || filled($plan->proof_url)
                        || $plan->is_story_verified;

                    $hasValidProof = filled($plan->proof_url) && filter_var($plan->proof_url, FILTER_VALIDATE_URL) !== false;
                    $hasStoryProof = $plan->isStoryFormat() && $plan->is_story_verified;

                    if (($content['status'] ?? null) === 'posted' && !$hasValidProof && !$hasStoryProof) {
                        $plan->status = 'pending';
                        $plan->posted_at = null;
                        $plan->on_time = true;
                        $gateErrors[] = $this->missingProofMessage($plan);
                    } elseif ($wantsPosted && ($hasValidProof || $hasStoryProof)) {
                        $plan->status = 'posted';
                        $plan->posted_at = $plan->posted_at ?? now('Asia/Qatar');
                        $plan->on_time = $plan->computeOnTime($plan->posted_at);
                    } else {
                        $plan->status = 'pending';
                        $plan->posted_at = null;
                        $plan->on_time = true;
                    }

                    $this->syncLegacyColumns($plan);
                    $plan->save();
                    continue;
                }

                // Legacy form submission compatibility
                $reelContent = $content['reel_content'] ?? null;
                $reelLink = $content['reel_link'] ?? null;
                $storiesContent = $content['stories_content'] ?? null;

                $reelSkipped = $allowedSkipDays->contains($dayName);

                $wantsReelPosted = $request->boolean("days.{$dayName}.is_reel_posted");
                $reelPosted = $wantsReelPosted && !$reelSkipped;
                if (!$reelSkipped && $wantsReelPosted && (empty($reelContent) || empty($reelLink))) {
                    $reelPosted = false;
                    $gateErrors[] = "Gatekeeper: {$dayName}'s Reel cannot be marked Posted without both a Reel Concept and a Reel Link (Drive/Live URL).";
                }

                $wantsStoriesPosted = $request->boolean("days.{$dayName}.are_stories_posted");
                $storiesPosted = $wantsStoriesPosted;
                if ($wantsStoriesPosted && empty($storiesContent)) {
                    $storiesPosted = false;
                    $gateErrors[] = "Gatekeeper: {$dayName}'s Stories cannot be marked Posted without Daily Stories content.";
                }

                SocialContentPlan::updateOrCreate(
                    ['week_start_date' => $weekStart, 'day_of_week' => $dayName],
                    [
                        'date' => $weekStartCarbon->copy()->addDays($idx)->toDateString(),
                        'branch' => $normalizedBranch,
                        'target_branch' => $targetBranch,
                        'assigned_to' => $content['assigned_to'] ?? null,
                        'reel_pillar' => $content['reel_pillar'] ?? null,
                        'reel_content' => $reelContent,
                        'reel_link' => $reelLink,
                        'stories_content' => $storiesContent,
                        'visual_concept' => $reelContent ?: $storiesContent,
                        'proof_url' => $reelLink,
                        'status' => ($reelPosted || ($storiesPosted && empty($reelContent))) ? 'posted' : 'pending',
                        'is_reel_skipped' => $reelSkipped,
                        'is_reel_posted' => $reelPosted,
                        'are_stories_posted' => $storiesPosted,
                        'reel_posted_at' => $reelPosted
                            ? ($existing && $existing->is_reel_posted ? $existing->reel_posted_at : now())
                            : null,
                        'stories_posted_at' => $storiesPosted
                            ? ($existing && $existing->are_stories_posted ? $existing->stories_posted_at : now())
                            : null,
                    ]
                );
            }
        });

        if (!empty($gateErrors)) {
            return redirect()
                ->route('kpi.content-calendar.index', ['week' => $weekStart])
                ->with('error', implode(' ', array_unique($gateErrors)));
        }

        return redirect()
            ->route('kpi.content-calendar.index', ['week' => $weekStart])
            ->with('success', 'Weekly content plan saved.');
    }

    /**
     * Toggle Posted / Story Verified status for a daily deliverable row (with legacy 'reel' / 'stories' / 'skip_reel' compatibility).
     */
    public function toggleStatus(Request $request, SocialContentPlan $plan)
    {
        $this->requireCalendarEdit($request);

        $validated = $request->validate([
            'field' => ['nullable', Rule::in(['posted', 'status', 'story_verified', 'reel', 'stories', 'skip_reel'])],
            'proof_url' => 'nullable|string|max:2048',
            'is_story_verified' => 'nullable|boolean',
            'format' => 'nullable|string|max:120',
            'reel_content' => 'nullable|string|max:5000',
            'reel_link' => 'nullable|string|max:2048',
            'stories_content' => 'nullable|string|max:5000',
        ]);

        $field = $validated['field'] ?? 'posted';

        // Unified status / story_verified toggle
        if (in_array($field, ['posted', 'status', 'story_verified'], true)) {
            if ($request->exists('format')) {
                $plan->format = trim((string) $validated['format']) ?: $plan->format;
            }

            if ($plan->isStoriesOnly()) {
                return response()->json([
                    'message' => 'This slot is marked No Reel (Stories Only). Switch format to a post or video to mark it posted.',
                ], 422);
            }

            if ($request->exists('proof_url')) {
                $rawProof = trim((string) ($validated['proof_url'] ?? ''));
                if ($rawProof === '') {
                    $plan->proof_url = null;
                } else {
                    $normalizedUrl = $this->normalizeProofUrl($rawProof);
                    if ($normalizedUrl === null) {
                        return response()->json([
                            'message' => 'Please enter a valid live URL (e.g., https://instagram.com/reel/...).',
                        ], 422);
                    }
                    $plan->proof_url = $normalizedUrl;
                }
            }

            if ($field === 'story_verified') {
                if (!$plan->isStoryFormat()) {
                    return response()->json([
                        'message' => 'Story verification is only available for Story formats. Please attach a live Post/Reel URL.',
                    ], 422);
                }

                $turningStoryOn = $request->exists('is_story_verified')
                    ? $request->boolean('is_story_verified')
                    : !$plan->is_story_verified;

                $plan->is_story_verified = $turningStoryOn;

                if ($turningStoryOn) {
                    $plan->status = 'posted';
                    $plan->posted_at = $plan->posted_at ?? now('Asia/Qatar');
                    $plan->on_time = $plan->computeOnTime($plan->posted_at);
                } elseif (empty($plan->proof_url)) {
                    $plan->status = 'pending';
                    $plan->posted_at = null;
                    $plan->on_time = true;
                }
            } else {
                if ($request->exists('is_story_verified') && $plan->isStoryFormat()) {
                    $plan->is_story_verified = $request->boolean('is_story_verified');
                }

                $turningOn = $plan->status !== 'posted';

                if ($turningOn) {
                    $hasValidProof = filled($plan->proof_url) && filter_var($plan->proof_url, FILTER_VALIDATE_URL) !== false;
                    $hasStoryProof = $plan->isStoryFormat() && (bool) $plan->is_story_verified;

                    if (!$hasValidProof && !$hasStoryProof) {
                        return response()->json([
                            'message' => $this->missingProofMessage($plan),
                        ], 422);
                    }

                    $plan->status = 'posted';
                    $plan->posted_at = $plan->posted_at ?? now('Asia/Qatar');
                    $plan->on_time = $plan->computeOnTime($plan->posted_at);
                } else {
                    $plan->status = 'pending';
                    $plan->posted_at = null;
                    $plan->on_time = true;
                    if ($plan->isStoryFormat() && empty($plan->proof_url)) {
                        $plan->is_story_verified = false;
                    }
                }
            }

            $this->syncLegacyColumns($plan);
            $plan->save();

            $monthKey = $this->resolveSummaryMonthForPlan($request, $plan);
            $targetEditor = $this->resolveTargetEditor($request);

            return response()->json([
                'plan' => $this->serializePlan($plan),
                'status' => $plan->status,
                'is_story_verified' => $plan->is_story_verified,
                'proof_url' => $plan->proof_url,
                'on_time' => (bool) ($plan->on_time ?? true),
                'weekly_stats' => $this->weeklyStatsForPlan($plan),
                'monthly_summary' => $this->buildMonthlySummary($monthKey, $targetEditor),
            ]);
        }

        // Legacy field support ('skip_reel', 'reel', 'stories')
        if ($field === 'skip_reel') {
            $turningOn = !$plan->is_reel_skipped;

            if ($turningOn) {
                $skippedCount = $this->skippedReelDaysCount($plan->week_start_date, $plan->id);

                if ($skippedCount >= SocialContentPlan::MAX_REEL_SKIP_DAYS) {
                    return response()->json([
                        'message' => "Weekly target is 4 Reels — you can only mark up to 3 days per week as 'No Reel Scheduled'.",
                    ], 422);
                }

                $plan->is_reel_skipped = true;
                $plan->is_reel_posted = false;
                $plan->reel_posted_at = null;
            } else {
                $plan->is_reel_skipped = false;
            }

            $plan->save();

            return response()->json([
                'is_reel_skipped' => $plan->is_reel_skipped,
                'is_reel_posted' => $plan->is_reel_posted,
                'reel_posted_at' => optional($plan->reel_posted_at)->toIso8601String(),
                'weekly_stats' => $this->weeklyStats($plan->week_start_date),
            ]);
        }

        if ($field === 'reel') {
            if ($plan->is_reel_skipped) {
                return response()->json([
                    'message' => "Gatekeeper: {$plan->day_of_week} is marked as a Rest Day — re-enable the Reel before marking it Posted.",
                ], 422);
            }

            $plan->reel_content = $validated['reel_content'] ?? null;
            $plan->reel_link = $validated['reel_link'] ?? null;

            $turningOn = !$plan->is_reel_posted;

            if ($turningOn) {
                if (empty($plan->reel_content) || empty($plan->reel_link)) {
                    return response()->json([
                        'message' => "Gatekeeper: {$plan->day_of_week}'s Reel cannot be marked Posted without both a Reel Concept and a Reel Link (Drive/Live URL).",
                    ], 422);
                }

                $plan->is_reel_posted = true;
                $plan->reel_posted_at = now();
                $plan->proof_url = $plan->reel_link;
                $plan->status = 'posted';
                $plan->posted_at = $plan->reel_posted_at;
            } else {
                $plan->is_reel_posted = false;
                $plan->reel_posted_at = null;
                $plan->status = 'pending';
                $plan->posted_at = null;
            }
        } else {
            $plan->stories_content = $validated['stories_content'] ?? null;

            $turningOn = !$plan->are_stories_posted;

            if ($turningOn) {
                if (empty($plan->stories_content)) {
                    return response()->json([
                        'message' => "Gatekeeper: {$plan->day_of_week}'s Stories cannot be marked Posted without Daily Stories content.",
                    ], 422);
                }

                $plan->are_stories_posted = true;
                $plan->stories_posted_at = now();
            } else {
                $plan->are_stories_posted = false;
                $plan->stories_posted_at = null;
            }
        }

        $plan->save();

        return response()->json([
            'is_reel_posted' => $plan->is_reel_posted,
            'are_stories_posted' => $plan->are_stories_posted,
            'reel_posted_at' => optional($plan->reel_posted_at)->toIso8601String(),
            'stories_posted_at' => optional($plan->stories_posted_at)->toIso8601String(),
            'weekly_stats' => $this->weeklyStats($plan->week_start_date),
        ]);
    }

    /**
     * Mirror unified deliverable columns onto legacy columns cleanly.
     * IMPORTANT: Never falsely mark `are_stories_posted = true` when a Reel/Video/Post is marked posted —
     * daily Stories are tracked independently in `social_daily_story_logs`.
     */
    private function syncLegacyColumns(SocialContentPlan $plan): void
    {
        if ($plan->isStoriesOnly()) {
            $plan->is_reel_skipped = true;
            $plan->is_reel_posted = false;
            $plan->reel_posted_at = null;

            return;
        }

        $isPosted = $plan->status === 'posted';
        $conceptText = $plan->visual_concept ?: $plan->focus;

        if ($plan->isStoryFormat()) {
            $plan->stories_content = $conceptText ?: $plan->stories_content;
            $plan->are_stories_posted = $isPosted;
            $plan->stories_posted_at = $isPosted ? ($plan->posted_at ?? now('Asia/Qatar')) : null;
            if (filled($plan->proof_url)) {
                $plan->reel_link = $plan->proof_url;
            }
        } else {
            $plan->reel_content = $conceptText ?: $plan->reel_content;
            $plan->reel_link = $plan->proof_url;
            $plan->is_reel_skipped = false;
            $plan->is_reel_posted = $isPosted;
            $plan->reel_posted_at = $isPosted ? ($plan->posted_at ?? now('Asia/Qatar')) : null;
        }
    }

    private function normalizeProofUrl(string $raw): ?string
    {
        $clean = trim($raw);
        if ($clean === '') {
            return null;
        }

        if (!preg_match('#^https?://#i', $clean) && str_contains($clean, '.') && !str_contains($clean, ' ')) {
            $clean = 'https://' . ltrim($clean, '/');
        }

        if (filter_var($clean, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $scheme = strtolower((string) parse_url($clean, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        return $clean;
    }

    private function missingProofMessage(SocialContentPlan $plan): string
    {
        if ($plan->isStoryFormat()) {
            return "Add a live URL or tick 'Story Posted' to mark {$plan->day_of_week} as Posted.";
        }

        return "Add a live Post / Reel URL to mark {$plan->day_of_week} as Posted.";
    }

    /**
     * @return array<string, mixed>
     */
    private function serializePlan(SocialContentPlan $plan): array
    {
        $postedAtQatar = $plan->posted_at
            ? $plan->posted_at->copy()->timezone('Asia/Qatar')
            : null;
        $isPosted = $plan->isCompleted();
        $isOnTime = $isPosted ? (bool) ($plan->on_time ?? true) : true;

        return [
            'id' => $plan->id,
            'day_of_week' => $plan->day_of_week,
            'sort_order' => (int) ($plan->sort_order ?? 0),
            'date' => $plan->exactDate()->toDateString(),
            'branch' => $plan->effectiveBranch(),
            'assigned_user_id' => $plan->assigned_user_id,
            'assigned_to' => $plan->assigned_to,
            'focus' => $plan->focus,
            'format' => $plan->format,
            'content_type' => $plan->content_type ?: $plan->deriveContentType(),
            'is_video' => $plan->isVideo(),
            'is_story_format' => $plan->isStoryFormat(),
            'is_stories_only' => $plan->isStoriesOnly(),
            'is_reel_skipped' => (bool) $plan->is_reel_skipped,
            'platform' => $plan->platform ?: ($plan->effectivePlatforms()[0] ?? 'instagram'),
            'platforms' => $plan->effectivePlatforms(),
            'visual_concept' => $plan->effectiveVisualConcept(),
            'caption_cta' => $plan->caption_cta,
            'proof_url' => $plan->effectiveProofUrl(),
            'is_story_verified' => (bool) $plan->is_story_verified,
            'status' => $isPosted ? 'posted' : 'pending',
            'on_time' => $isOnTime,
            'posted_at' => optional($postedAtQatar)->toIso8601String(),
            'posted_at_label' => $postedAtQatar ? $postedAtQatar->format('j M, g:i A') : null,
            'inline_url' => route('kpi.content-calendar.inline-update', $plan),
            'toggle_url' => route('kpi.content-calendar.toggle-status', $plan),
            'destroy_url' => route('kpi.content-calendar.destroy-item', $plan),
        ];
    }

    private function skippedReelDaysCount(string $weekStart, ?int $excludePlanId = null): int
    {
        return SocialContentPlan::where('week_start_date', $weekStart)
            ->where('is_reel_skipped', true)
            ->when($excludePlanId, fn ($query) => $query->where('id', '!=', $excludePlanId))
            ->count();
    }

    private function weeklyStatsForPlan(SocialContentPlan $plan): array
    {
        $slice = self::resolveMonthBoundedSlice($plan->exactDate()->toDateString());

        return $this->weeklyStats(
            $slice['canonical_week_start']->toDateString(),
            $slice['display_start'],
            $slice['display_end']
        );
    }

    private function weeklyStats(string $weekStart, ?Carbon $sliceStart = null, ?Carbon $sliceEnd = null): array
    {
        $plans = SocialContentPlan::where('week_start_date', $weekStart)->get();

        if ($sliceStart !== null && $sliceEnd !== null) {
            $minDateStr = $sliceStart->toDateString();
            $maxDateStr = $sliceEnd->toDateString();
            $plans = $plans->filter(function (SocialContentPlan $plan) use ($minDateStr, $maxDateStr): bool {
                $exact = $plan->exactDate()->toDateString();

                return $exact >= $minDateStr && $exact <= $maxDateStr;
            })->values();
            $defaultSliceDays = max(1, (int) $sliceStart->diffInDays($sliceEnd) + 1);
        } else {
            $defaultSliceDays = 7;
        }

        $activeFeedPlans = $plans->reject(fn (SocialContentPlan $p) => $p->isStoriesOnly());
        $storiesOnlyCount = $plans->count() - $activeFeedPlans->count();

        $totalDays = $plans->isEmpty() ? $defaultSliceDays : $activeFeedPlans->count();
        $completedCount = min($totalDays, $activeFeedPlans->filter(fn (SocialContentPlan $p) => $p->isCompleted())->count());
        $executionPct = $totalDays > 0 ? (int) round(($completedCount / $totalDays) * 100) : 0;

        $reelsCount = 0;
        $storiesCount = 0;
        $postsCount = 0;

        foreach ($activeFeedPlans as $plan) {
            $fmt = trim((string) ($plan->format ?? ''));
            if ($fmt === '') {
                continue;
            }
            if ($plan->isStoryFormat($fmt)) {
                $storiesCount++;
            } elseif ($plan->isReelFormat($fmt)) {
                $reelsCount++;
            } else {
                $postsCount++;
            }
        }

        $reelsSkipped = $plans->where('is_reel_skipped', true)->count();
        $reelsPosted = $plans->where('is_reel_posted', true)->where('is_reel_skipped', false)->count();
        $storiesPosted = $plans->where('are_stories_posted', true)->count();

        return [
            'completed_count' => $completedCount,
            'total_days' => $totalDays,
            'stories_only_count' => $storiesOnlyCount,
            'execution_pct' => $executionPct,
            'consistency_pct' => $executionPct,
            'reels_count' => $reelsCount,
            'posts_count' => $postsCount,
            'stories_count' => $storiesCount,
            'reels_target' => SocialContentPlan::WEEKLY_REEL_TARGET,
            'stories_target' => SocialContentPlan::WEEKLY_STORIES_TARGET,
            'max_reel_skip_days' => SocialContentPlan::MAX_REEL_SKIP_DAYS,
            'reels_posted' => $reelsPosted,
            'reels_skipped' => $reelsSkipped,
            'stories_posted' => $storiesPosted,
        ];
    }
}
