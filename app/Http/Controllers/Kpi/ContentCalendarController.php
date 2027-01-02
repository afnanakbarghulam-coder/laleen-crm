<?php

namespace App\Http\Controllers\Kpi;

use App\Http\Controllers\Controller;
use App\Models\ContentPlanImport;
use App\Models\MonthlyContentPlanBlueprint;
use App\Models\MonthlyReelItem;
use App\Models\MonthlyStoryDay;
use App\Models\MonthlyStorySlot;
use App\Models\SocialContentPlan;
use App\Models\SocialContentWeek;
use App\Models\SocialDailyStoryLog;
use App\Models\SocialLateReplyLog;
use App\Models\User;
use App\Services\ContentPlanBlueprintExtractor;
use App\Services\ContentPlanPdfParser;
use App\Services\WeeklyContentPlanPdfParser;
use App\Support\ContentCalendarBrand;
use App\Support\SocialMediaKpiScoreService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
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

        $activeBrand = ContentCalendarBrand::normalize($request->query('brand'));
        $rawTab = strtolower(trim((string) $request->query('tab', '')));
        $isLegacyWeeklyView = $request->filled('week')
            && ! $request->filled('brand')
            && ($rawTab === '' || $rawTab === 'weekly');
        $activeTab = in_array($rawTab, ['month', 'stories', 'reels', 'weekly'], true)
            ? $rawTab
            : ($isLegacyWeeklyView ? 'weekly' : 'month');

        $monthlyCalendar = $this->buildMonthlyCalendarContext(
            $activeBrand,
            $activeMonth,
            $activeTab,
            $requestedSpecialistParam,
            $selectedEditor
        );

        return view('kpi.content-calendar.index', [
            'calendarMode' => $activeTab === 'weekly' ? 'weekly' : 'monthly',
            'activeBrand' => $activeBrand,
            'activeTab' => $activeTab,
            'monthlyCalendar' => $monthlyCalendar,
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
        if ($user && ! $user->isAdmin() && $user->isSocialMediaEditor()) {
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

        if ($user && $user->isSocialMediaEditor()) {
            return $user;
        }

        return $this->scoreService->activeEditors()->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function buildMonthlySummary(string $monthKey, ?User $editor = null): array
    {
        $scorecard = $this->scoreService->buildEditorScorecard($monthKey, $editor);
        $pSalon = $scorecard['pillars'][ContentCalendarBrand::SALON] ?? [];
        $pRituals = $scorecard['pillars'][ContentCalendarBrand::RITUALS] ?? [];

        $videosPosted = (int) ($pSalon['videos_completed'] ?? 0) + (int) ($pRituals['videos_completed'] ?? 0);
        $videosDue = (int) ($pSalon['videos_due'] ?? 0) + (int) ($pRituals['videos_due'] ?? 0);
        $videosTarget = max(1, $videosDue);
        $videosPct = $videosDue > 0 ? min(100, (int) round(($videosPosted / $videosDue) * 100)) : 0;

        $storiesCompleted = (int) ($pSalon['stories_completed'] ?? 0) + (int) ($pRituals['stories_completed'] ?? 0);
        $storiesDue = (int) ($pSalon['stories_due'] ?? 0) + (int) ($pRituals['stories_due'] ?? 0);
        $storiesPct = $storiesDue > 0 ? min(100, (int) round(($storiesCompleted / $storiesDue) * 100)) : 0;

        $onTimePosted = (int) ($pSalon['on_time_count'] ?? 0) + (int) ($pRituals['on_time_count'] ?? 0);
        $plannedCount = (int) ($pSalon['due_total'] ?? 0) + (int) ($pRituals['due_total'] ?? 0);
        $lateCount = (int) ($pSalon['late_count'] ?? 0) + (int) ($pRituals['late_count'] ?? 0);
        $onTimePct = $plannedCount > 0 ? (int) round(($onTimePosted / $plannedCount) * 100) : 0;

        return [
            'month_key' => $scorecard['month_key'],
            'month_label' => $scorecard['month_label'],
            'is_current_month' => (bool) $scorecard['is_current_month'],
            'elapsed_days' => (int) ($scorecard['elapsed_days'] ?? 0),
            'days_in_month' => (int) ($scorecard['days_in_month'] ?? 30),
            'overall_score' => (float) ($scorecard['overall_score'] ?? 0.0),
            'salon_pct' => $pSalon['pct'] ?? null,
            'rituals_pct' => $pRituals['pct'] ?? null,
            'videos_posted' => $videosPosted,
            'videos_target' => $videosTarget,
            'videos_pct' => $videosPct,
            'stories_capped_total' => $storiesCompleted,
            'stories_expected_mtd' => $storiesDue,
            'daily_stories_target' => ContentCalendarBrand::storiesPerDay(ContentCalendarBrand::SALON),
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
        $user = $request->user();
        if ($user && ! $user->isAdmin() && ! $user->isSocialMediaEditor() && $user->isSocialMediaAgent()) {
            abort(403, 'Social Media Agent has read-only access to the Monthly Content Calendar.');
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

    // =========================================================================
    // MONTHLY CONTENT CALENDAR — MULTI-BRAND (SALON + RITUALS) & PDF SYNC
    // =========================================================================

    /**
     * Build the full Monthly Content Calendar payload for the active brand & month.
     *
     * @return array<string, mixed>
     */
    private function buildMonthlyCalendarContext(
        string $brand,
        string $activeMonth,
        string $activeTab,
        ?int $requestedSpecialistParam,
        ?User $selectedEditor
    ): array {
        $brandMeta = ContentCalendarBrand::meta($brand);
        $tz = $brandMeta['timezone'];
        $todayBrand = Carbon::now($tz)->startOfDay();
        $monthStart = Carbon::createFromFormat('Y-m-d', $activeMonth . '-01', $tz)->startOfMonth()->startOfDay();
        $monthEnd = $monthStart->copy()->endOfMonth()->startOfDay();
        $monthStartStr = $monthStart->toDateString();
        $monthEndStr = $monthEnd->toDateString();
        $gridStart = $monthStart->copy()->startOfWeek(Carbon::MONDAY);
        $gridEnd = $monthEnd->copy()->endOfWeek(Carbon::SUNDAY);

        $hasStoryDays = Schema::hasTable('monthly_story_days');
        $hasStorySlots = Schema::hasTable('monthly_story_slots');
        $hasReels = Schema::hasTable('monthly_reel_items');
        $hasImports = Schema::hasTable('content_plan_imports');
        $hasBlueprints = Schema::hasTable('monthly_content_plan_blueprints');

        // Strictly scope story days & reels to the selected brand and calendar month [$monthStartStr, $monthEndStr]
        $monthStoryDays = $hasStoryDays
            ? MonthlyStoryDay::with(['slots' => fn ($q) => $q->orderBy('slot_number')])
                ->where('brand', $brand)
                ->whereDate('scheduled_date', '>=', $monthStartStr)
                ->whereDate('scheduled_date', '<=', $monthEndStr)
                ->orderBy('scheduled_date')
                ->orderBy('day_number')
                ->get()
            : collect();

        $monthReels = $hasReels
            ? MonthlyReelItem::where('brand', $brand)
                ->whereDate('scheduled_date', '>=', $monthStartStr)
                ->whereDate('scheduled_date', '<=', $monthEndStr)
                ->orderBy('scheduled_date')
                ->orderBy('day_number')
                ->orderBy('id')
                ->get()
            : collect();

        $reelsBlueprint = null;
        $storiesBlueprint = null;
        if ($hasBlueprints) {
            $reelsBlueprint = $this->resolveBlueprintForBrand(
                $brand,
                ContentCalendarBrand::PLAN_REELS,
                $activeMonth,
                $monthReels->isNotEmpty()
            );
            $storiesBlueprint = $this->resolveBlueprintForBrand(
                $brand,
                ContentCalendarBrand::PLAN_STORIES,
                $activeMonth,
                $monthStoryDays->isNotEmpty()
            );
        }
        $storyRotation = is_array($storiesBlueprint?->weekly_master_rotation) ? $storiesBlueprint->weekly_master_rotation : null;
        $slotCategories = MonthlyStorySlot::categoriesForBrand($brand, $storyRotation);

        $storyDaysByDate = $monthStoryDays->keyBy(fn (MonthlyStoryDay $d) => $d->dateString());
        $reelsByDate = $monthReels->groupBy(fn (MonthlyReelItem $r) => $r->dateString());
        $todayDateStr = $todayBrand->toDateString();
        $execution = $this->buildBrandExecutionSnapshot(
            $brand,
            $monthReels,
            $monthStoryDays,
            $todayDateStr,
            $activeMonth
        );

        // Build full month grid cells (Mon..Sun); strictly keep outside-month cells clean of other months' plans
        $calendarWeeks = [];
        $currentWeek = [];
        for ($cursor = $gridStart->copy(); $cursor->lte($gridEnd); $cursor->addDay()) {
            $dateStr = $cursor->toDateString();
            $inMonth = $cursor->format('Y-m') === $activeMonth;
            /** @var MonthlyStoryDay|null $storyDay */
            $storyDay = $inMonth ? $storyDaysByDate->get($dateStr) : null;
            $dayReels = $inMonth ? $reelsByDate->get($dateStr, collect()) : collect();
            $slots = $storyDay ? $storyDay->slots : collect();

            $storiesPublished = $slots->where('status', MonthlyStorySlot::STATUS_PUBLISHED)->count();
            $storiesTarget = $slots->count() > 0 ? $slots->count() : count($slotCategories);
            $isPast = $dateStr < $todayDateStr;
            $overdueReelsCount = $isPast ? $dayReels->where('status', '!=', MonthlyReelItem::STATUS_PUBLISHED)->count() : 0;
            $overdueStoriesCount = ($isPast && $slots->isNotEmpty()) ? max(0, $slots->count() - $storiesPublished) : 0;

            $currentWeek[] = [
                'date' => $dateStr,
                'day_num' => (int) $cursor->day,
                'day_short' => $cursor->format('D'),
                'date_label' => $cursor->format('D, j M Y'),
                'in_month' => $inMonth,
                'is_today' => $dateStr === $todayDateStr,
                'is_past' => $isPast,
                'has_overdue_reel' => $overdueReelsCount > 0,
                'has_overdue_stories' => $overdueStoriesCount > 0,
                'has_overdue' => ($overdueReelsCount + $overdueStoriesCount) > 0,
                'overdue_count' => $overdueReelsCount + $overdueStoriesCount,
                'story_day' => $storyDay ? $this->serializeStoryDay($storyDay, $storyRotation, $todayDateStr) : null,
                'stories_published' => $storiesPublished,
                'stories_scheduled' => $slots->count(),
                'stories_target' => $storiesTarget,
                'reels' => $dayReels->map(fn (MonthlyReelItem $r) => $this->serializeReelItem($r, $todayDateStr))->values()->all(),
            ];

            if (count($currentWeek) === 7) {
                $calendarWeeks[] = $currentWeek;
                $currentWeek = [];
            }
        }

        // Map of visible month dates for the clickable Day Drawer (strictly scoped to selected month)
        $dayDetailsMap = [];
        foreach ($calendarWeeks as $wk) {
            foreach ($wk as $cell) {
                $dayDetailsMap[$cell['date']] = $cell;
            }
        }

        // Brand summary counters strictly isolated per brand AND selected calendar month [$monthStartStr, $monthEndStr]
        $brandStats = [];
        foreach (ContentCalendarBrand::DEFINITIONS as $bKey => $bMeta) {
            $sTotal = $hasStorySlots
                ? MonthlyStorySlot::where('brand', $bKey)
                    ->whereDate('scheduled_date', '>=', $monthStartStr)
                    ->whereDate('scheduled_date', '<=', $monthEndStr)
                    ->count()
                : 0;
            $sPub = $hasStorySlots
                ? MonthlyStorySlot::where('brand', $bKey)
                    ->whereDate('scheduled_date', '>=', $monthStartStr)
                    ->whereDate('scheduled_date', '<=', $monthEndStr)
                    ->where('status', MonthlyStorySlot::STATUS_PUBLISHED)
                    ->count()
                : 0;
            $sDays = $hasStoryDays
                ? MonthlyStoryDay::where('brand', $bKey)
                    ->whereDate('scheduled_date', '>=', $monthStartStr)
                    ->whereDate('scheduled_date', '<=', $monthEndStr)
                    ->count()
                : 0;
            $rTotal = $hasReels
                ? MonthlyReelItem::where('brand', $bKey)
                    ->whereDate('scheduled_date', '>=', $monthStartStr)
                    ->whereDate('scheduled_date', '<=', $monthEndStr)
                    ->count()
                : 0;
            $rPub = $hasReels
                ? MonthlyReelItem::where('brand', $bKey)
                    ->whereDate('scheduled_date', '>=', $monthStartStr)
                    ->whereDate('scheduled_date', '<=', $monthEndStr)
                    ->where('status', MonthlyReelItem::STATUS_PUBLISHED)
                    ->count()
                : 0;
            $brandStats[$bKey] = [
                'key' => $bKey,
                'label' => $bMeta['label'],
                'subtitle' => $bMeta['subtitle'],
                'timezone_short' => $bMeta['timezone_short'],
                'stories_per_day' => $bMeta['stories_per_day'],
                'story_days_count' => $sDays,
                'stories_total' => $sTotal,
                'stories_published' => $sPub,
                'reels_total' => $rTotal,
                'reels_published' => $rPub,
            ];
        }

        // Imports strictly scoped to those overlapping the selected month
        $imports = $hasImports
            ? ContentPlanImport::with('uploader:id,name')
                ->where('brand', $brand)
                ->where(function ($q) use ($monthStartStr, $monthEndStr): void {
                    $q->whereNotNull('date_range_start')
                        ->whereNotNull('date_range_end')
                        ->whereDate('date_range_start', '<=', $monthEndStr)
                        ->whereDate('date_range_end', '>=', $monthStartStr);
                })
                ->orderByDesc('created_at')
                ->limit(6)
                ->get()
            : collect();

        $lastStoriesImport = $imports->firstWhere('plan_type', ContentCalendarBrand::PLAN_STORIES);
        $lastReelsImport = $imports->firstWhere('plan_type', ContentCalendarBrand::PLAN_REELS);

        $prevMonth = $monthStart->copy()->subMonth()->format('Y-m');
        $nextMonth = $monthStart->copy()->addMonth()->format('Y-m');

        $urlFor = fn (array $overrides = []) => route('kpi.content-calendar.index', array_filter(array_merge([
            'brand' => $brand,
            'month' => $activeMonth,
            'tab' => $activeTab,
            'specialist' => $requestedSpecialistParam,
        ], $overrides), fn ($v) => $v !== null && $v !== ''));

        $kpiHubUrl = route('kpi.hub', array_filter([
            'month' => $activeMonth,
            'specialist' => $requestedSpecialistParam ?? $selectedEditor?->id,
        ], fn ($v) => $v !== null && $v !== ''));

        // Suggested months that have imported content for this brand (helps jumping cleanly between Dec -> Jan)
        $availableMonthKeys = collect();
        if ($hasStoryDays) {
            $availableMonthKeys = $availableMonthKeys->merge(
                MonthlyStoryDay::where('brand', $brand)
                    ->pluck('scheduled_date')
                    ->map(fn ($d) => substr(trim((string) $d), 0, 7))
            );
        }
        if ($hasReels) {
            $availableMonthKeys = $availableMonthKeys->merge(
                MonthlyReelItem::where('brand', $brand)
                    ->pluck('scheduled_date')
                    ->map(fn ($d) => substr(trim((string) $d), 0, 7))
            );
        }
        if ($hasBlueprints) {
            $availableMonthKeys = $availableMonthKeys->merge(
                MonthlyContentPlanBlueprint::where('brand', $brand)
                    ->whereNotNull('month_key')
                    ->pluck('month_key')
            );
        }
        $availableMonths = $availableMonthKeys
            ->filter(fn ($m) => preg_match('/^\d{4}-\d{2}$/', (string) $m))
            ->unique()
            ->sort()
            ->values()
            ->all();

        return [
            'brand' => $brand,
            'brand_meta' => $brandMeta,
            'brands' => ContentCalendarBrand::DEFINITIONS,
            'brand_stats' => $brandStats,
            'active_month' => $activeMonth,
            'month_label' => $monthStart->format('F Y'),
            'prev_month_url' => $urlFor(['month' => $prevMonth]),
            'next_month_url' => $urlFor(['month' => $nextMonth]),
            'current_month_url' => $urlFor(['month' => $todayBrand->format('Y-m')]),
            'is_current_month' => $activeMonth === $todayBrand->format('Y-m'),
            'available_months' => $availableMonths,
            'calendar_weeks' => $calendarWeeks,
            'day_details_map' => $dayDetailsMap,
            'story_days' => $monthStoryDays->map(fn (MonthlyStoryDay $d) => $this->serializeStoryDay($d, $storyRotation, $todayDateStr))->values()->all(),
            'reels' => $monthReels->map(fn (MonthlyReelItem $r) => $this->serializeReelItem($r, $todayDateStr))->values()->all(),
            'slot_categories' => $slotCategories,
            'today_date' => $todayDateStr,
            'execution' => $execution,
            'imports' => $imports,
            'last_stories_import' => $lastStoriesImport,
            'last_reels_import' => $lastReelsImport,
            'reels_blueprint' => $reelsBlueprint,
            'stories_blueprint' => $storiesBlueprint,
            'kpi_hub_url' => $kpiHubUrl,
            'default_year' => (int) $monthStart->year,
            'tab_urls' => [
                'month' => $urlFor(['tab' => 'month']),
                'stories' => $urlFor(['tab' => 'stories']),
                'reels' => $urlFor(['tab' => 'reels']),
            ],
            'brand_urls' => [
                ContentCalendarBrand::SALON => $urlFor(['brand' => ContentCalendarBrand::SALON]),
                ContentCalendarBrand::RITUALS => $urlFor(['brand' => ContentCalendarBrand::RITUALS]),
            ],
        ];
    }

    /**
     * Step 2 of PDF Import Modal: Analyze uploaded PDF without writing to DB and return a structured preview.
     */
    public function analyzePlanPdf(Request $request, ContentPlanPdfParser $parser)
    {
        $this->requireCalendarEdit($request);

        $brandInput = strtolower(trim((string) $request->input('brand', '')));
        $planTypeInput = strtolower(trim((string) $request->input('plan_type', '')));
        $request->merge([
            'brand' => ($brandInput === '' || $brandInput === 'auto') ? null : $brandInput,
            'plan_type' => ($planTypeInput === '' || $planTypeInput === 'auto') ? null : $planTypeInput,
        ]);

        $validated = $request->validate([
            'plan_pdf' => ['required_without:pdf', 'nullable', 'file', 'mimes:pdf', 'max:20480'],
            'pdf' => ['required_without:plan_pdf', 'nullable', 'file', 'mimes:pdf', 'max:20480'],
            'brand' => ['nullable', Rule::in(ContentCalendarBrand::keys())],
            'plan_type' => ['nullable', Rule::in([ContentCalendarBrand::PLAN_STORIES, ContentCalendarBrand::PLAN_REELS])],
            'start_year' => ['nullable', 'integer', 'min:2020', 'max:2040'],
            'target_month' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
        ]);

        $pdfFile = $request->file('plan_pdf') ?? $request->file('pdf');
        $targetMonth = $validated['target_month'] ?? null;

        try {
            $parsed = $parser->parseFile($pdfFile, [
                'brand' => $validated['brand'] ?? null,
                'plan_type' => $validated['plan_type'] ?? null,
                'start_year' => $validated['start_year'] ?? null,
                'target_month' => $targetMonth,
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        $originalFilename = Str::limit((string) $pdfFile->getClientOriginalName(), 255, '');
        $previewToken = Str::uuid()->toString();
        $cacheKey = $this->pdfPreviewCacheKey((int) $request->user()->id, $previewToken);

        // Stage uploaded PDF temporarily so Apply can archive it into storage/app/public/content-plans/
        $stagedPdfPath = null;
        try {
            $rawBytes = @file_get_contents($pdfFile->getRealPath());
            if (is_string($rawBytes) && $rawBytes !== '') {
                $stagedPdfPath = "content-plan-previews/{$previewToken}.pdf";
                Storage::disk('local')->put($stagedPdfPath, $rawBytes);
            }
        } catch (Throwable) {
            $stagedPdfPath = null;
        }

        $payloadToCache = array_merge($parsed, [
            'original_filename' => $originalFilename,
            'staged_pdf_path' => $stagedPdfPath,
            'target_month' => $targetMonth,
        ]);

        Cache::put($cacheKey, $payloadToCache, now()->addMinutes(30));

        return response()->json([
            'ok' => true,
            'preview_token' => $previewToken,
            'original_filename' => $originalFilename,
            'brand' => $parsed['brand'],
            'brand_label' => $parsed['brand_label'],
            'detected_brand' => $parsed['detected_brand'],
            'plan_type' => $parsed['plan_type'],
            'detected_plan_type' => $parsed['detected_plan_type'],
            'auto_recovered_plan_type' => (bool) ($parsed['auto_recovered_plan_type'] ?? false),
            'extraction_method' => $parsed['extraction_method'] ?? null,
            'start_year' => $parsed['start_year'],
            'date_range_start' => $parsed['date_range_start'],
            'date_range_end' => $parsed['date_range_end'],
            'date_range_label' => $parsed['date_range_label'] ?? null,
            'days_count' => $parsed['days_count'],
            'items_count' => $parsed['items_count'],
            'duplicates_skipped' => $parsed['duplicates_skipped'],
            'notes' => $parsed['notes'],
            'blueprint' => $parsed['blueprint'] ?? [],
            'blueprint_badges' => $parsed['blueprint_badges'] ?? [],
            'days' => $parsed['days'],
            'reels' => $parsed['reels'],
        ]);
    }

    /**
     * Step 3 of PDF Import Modal: Persist analyzed (or directly uploaded) plan + blueprint + source PDF
     * into the database in a transaction and record an entry in `content_plan_imports`.
     */
    public function applyPlanPdf(Request $request, ContentPlanPdfParser $parser, ContentPlanBlueprintExtractor $blueprintExtractor)
    {
        $this->requireCalendarEdit($request);

        $brandInput = strtolower(trim((string) $request->input('brand', '')));
        $planTypeInput = strtolower(trim((string) $request->input('plan_type', '')));
        $request->merge([
            'brand' => ($brandInput === '' || $brandInput === 'auto') ? null : $brandInput,
            'plan_type' => ($planTypeInput === '' || $planTypeInput === 'auto') ? null : $planTypeInput,
        ]);

        $validated = $request->validate([
            'preview_token' => ['nullable', 'string', 'max:100'],
            'plan_pdf' => ['required_without_all:preview_token,pdf', 'nullable', 'file', 'mimes:pdf', 'max:20480'],
            'pdf' => ['required_without_all:preview_token,plan_pdf', 'nullable', 'file', 'mimes:pdf', 'max:20480'],
            'brand' => ['nullable', Rule::in(ContentCalendarBrand::keys())],
            'plan_type' => ['nullable', Rule::in([ContentCalendarBrand::PLAN_STORIES, ContentCalendarBrand::PLAN_REELS])],
            'start_year' => ['nullable', 'integer', 'min:2020', 'max:2048'],
            'target_month' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
            'import_mode' => ['nullable', Rule::in(['merge', 'replace'])],
        ]);

        $importMode = $validated['import_mode'] ?? 'merge';
        $userId = (int) $request->user()->id;
        $parsed = null;
        $originalFilename = 'content-plan.pdf';
        $stagedPdfPath = null;
        $directPdfBytes = null;
        $requestedTargetMonth = $validated['target_month'] ?? null;

        if (! empty($validated['preview_token'])) {
            $cacheKey = $this->pdfPreviewCacheKey($userId, (string) $validated['preview_token']);
            $cached = Cache::get($cacheKey);
            if (! is_array($cached)) {
                return response()->json([
                    'ok' => false,
                    'message' => 'This PDF preview expired. Please click Analyze PDF again.',
                ], 422);
            }
            $parsed = $cached;
            $originalFilename = (string) ($cached['original_filename'] ?? $originalFilename);
            $stagedPdfPath = isset($cached['staged_pdf_path']) ? (string) $cached['staged_pdf_path'] : null;
            if ($requestedTargetMonth === null && ! empty($cached['target_month']) && preg_match('/^\d{4}-\d{2}$/', (string) $cached['target_month'])) {
                $requestedTargetMonth = (string) $cached['target_month'];
            }
            Cache::forget($cacheKey);
        } else {
            $pdfFile = $request->file('plan_pdf') ?? $request->file('pdf');
            $originalFilename = Str::limit((string) $pdfFile->getClientOriginalName(), 255, '');
            $directPdfBytes = @file_get_contents($pdfFile->getRealPath()) ?: null;
            try {
                $parsed = $parser->parseFile($pdfFile, [
                    'brand' => $validated['brand'] ?? null,
                    'plan_type' => $validated['plan_type'] ?? null,
                    'start_year' => $validated['start_year'] ?? null,
                    'target_month' => $requestedTargetMonth,
                ]);
            } catch (Throwable $e) {
                return response()->json([
                    'ok' => false,
                    'message' => $e->getMessage(),
                ], 422);
            }
        }

        // Preserve auto-recovered plan_type from preview rather than reverting to a stale manual value
        $brand = ! empty($validated['brand']) ? $validated['brand'] : (string) $parsed['brand'];
        $planType = ! empty($parsed['auto_recovered_plan_type'])
            ? (string) $parsed['plan_type']
            : (! empty($validated['plan_type']) ? $validated['plan_type'] : (string) $parsed['plan_type']);
        $days = is_array($parsed['days'] ?? null) ? $parsed['days'] : [];
        $reels = is_array($parsed['reels'] ?? null) ? $parsed['reels'] : [];

        $parsedDaysCount = (int) ($parsed['days_count'] ?? ($planType === ContentCalendarBrand::PLAN_REELS ? count($reels) : count($days)));
        $parsedItemsCount = (int) ($parsed['items_count'] ?? ($planType === ContentCalendarBrand::PLAN_REELS
            ? count($reels)
            : array_sum(array_map(static fn (array $d): int => count($d['slots'] ?? []), $days))));

        if ($parsedDaysCount <= 0 || $parsedItemsCount <= 0) {
            return response()->json([
                'ok' => false,
                'message' => 'Cannot apply an empty PDF parse result (0 days or 0 items extracted). Please check the PDF format.',
            ], 422);
        }

        if ($planType === ContentCalendarBrand::PLAN_STORIES && empty($days)) {
            return response()->json([
                'ok' => false,
                'message' => 'No story days were found to import. Check that Brand and Plan Type match the PDF.',
            ], 422);
        }

        if ($planType === ContentCalendarBrand::PLAN_REELS && empty($reels)) {
            return response()->json([
                'ok' => false,
                'message' => 'No reels were found to import. Check that Brand and Plan Type match the PDF.',
            ], 422);
        }

        // Archive original source PDF to storage/app/public/content-plans/ and extract embedded reference image if present
        $storedPdfPath = null;
        $storedVisualPath = null;
        $pdfBytesToSave = $directPdfBytes;
        if ($pdfBytesToSave === null && $stagedPdfPath !== null && Storage::disk('local')->exists($stagedPdfPath)) {
            $pdfBytesToSave = Storage::disk('local')->get($stagedPdfPath);
        }
        if (is_string($pdfBytesToSave) && $pdfBytesToSave !== '') {
            $stem = Str::slug(pathinfo($originalFilename, PATHINFO_FILENAME)) ?: 'content-plan';
            $uid = Str::lower(Str::random(8));
            $monthSlug = ! empty($parsed['date_range_start']) ? substr((string) $parsed['date_range_start'], 0, 7) : now()->format('Y-m');
            $storedPdfPath = "content-plans/{$brand}/{$planType}/{$monthSlug}-{$stem}-{$uid}.pdf";
            Storage::disk('public')->put($storedPdfPath, $pdfBytesToSave);

            try {
                $fullStoredPath = Storage::disk('public')->path($storedPdfPath);
                $extractedImg = $blueprintExtractor->extractEmbeddedVisualReferenceImage($fullStoredPath);
                if ($extractedImg !== null && ! empty($extractedImg['bytes'])) {
                    $ext = $extractedImg['extension'] ?: 'jpg';
                    $storedVisualPath = "content-plans/{$brand}/{$planType}/visual-{$monthSlug}-{$uid}.{$ext}";
                    Storage::disk('public')->put($storedVisualPath, $extractedImg['bytes']);
                }
            } catch (Throwable) {
                $storedVisualPath = null;
            }
        }
        if ($stagedPdfPath !== null && Storage::disk('local')->exists($stagedPdfPath)) {
            Storage::disk('local')->delete($stagedPdfPath);
        }

        $importRecord = null;
        $blueprintRecord = null;
        $daysImported = 0;
        $itemsImported = 0;

        DB::transaction(function () use (
            $brand,
            $planType,
            $importMode,
            $originalFilename,
            $parsed,
            $days,
            $reels,
            $userId,
            $storedPdfPath,
            $storedVisualPath,
            $requestedTargetMonth,
            &$importRecord,
            &$blueprintRecord,
            &$daysImported,
            &$itemsImported
        ) {
            $dateStart = $parsed['date_range_start'] ?? null;
            $dateEnd = $parsed['date_range_end'] ?? null;

            $importRecord = ContentPlanImport::create([
                'brand' => $brand,
                'plan_type' => $planType,
                'original_filename' => $originalFilename,
                'date_range_start' => $dateStart,
                'date_range_end' => $dateEnd,
                'days_imported' => 0,
                'items_imported' => 0,
                'import_mode' => $importMode,
                'notes' => $parsed['notes'] ?? [],
                'uploaded_by' => $userId,
            ]);

            if ($planType === ContentCalendarBrand::PLAN_STORIES) {
                if ($importMode === 'replace' && $dateStart && $dateEnd) {
                    MonthlyStoryDay::where('brand', $brand)
                        ->whereBetween('scheduled_date', [$dateStart, $dateEnd])
                        ->delete();
                }

                foreach ($days as $dayData) {
                    $dateStr = substr((string) ($dayData['scheduled_date'] ?? ''), 0, 10);
                    if ($dateStr === '') {
                        continue;
                    }

                    $storyDay = MonthlyStoryDay::updateOrCreate(
                        [
                            'brand' => $brand,
                            'scheduled_date' => $dateStr,
                        ],
                        [
                            'day_number' => $dayData['day_number'] ?? null,
                            'phase' => $dayData['phase'] ?? null,
                            'theme' => $dayData['theme'] ?? null,
                            'stack_code' => $dayData['stack_code'] ?? null,
                            'dm_keyword' => $dayData['dm_keyword'] ?? null,
                            'import_id' => $importRecord->id,
                        ]
                    );
                    $daysImported++;

                    foreach (($dayData['slots'] ?? []) as $slotData) {
                        $slotNum = max(1, min(5, (int) ($slotData['slot_number'] ?? 1)));
                        $existingSlot = MonthlyStorySlot::where('monthly_story_day_id', $storyDay->id)
                            ->where('slot_number', $slotNum)
                            ->first();

                        $slotAttrs = [
                            'brand' => $brand,
                            'scheduled_date' => $dateStr,
                            'scheduled_time' => $slotData['scheduled_time'] ?? null,
                            'template_code' => $slotData['template_code'] ?? null,
                            'footage_notes' => $slotData['footage_notes'] ?? null,
                            'on_screen_copy' => $slotData['on_screen_copy'] ?? null,
                            'review_or_proof' => $slotData['review_or_proof'] ?? null,
                            'sticker_or_cta' => $slotData['sticker_or_cta'] ?? null,
                            'dm_keyword' => $slotData['dm_keyword'] ?? ($dayData['dm_keyword'] ?? null),
                            'phase' => $slotData['phase'] ?? ($dayData['phase'] ?? null),
                            'updated_by' => $userId,
                        ];

                        if ($existingSlot) {
                            if ($importMode === 'replace') {
                                $slotAttrs['status'] = MonthlyStorySlot::STATUS_PENDING;
                                $slotAttrs['published_at'] = null;
                            }
                            // In 'merge' mode, existing status & published_at are strictly preserved!
                            $existingSlot->update($slotAttrs);
                        } else {
                            MonthlyStorySlot::create(array_merge($slotAttrs, [
                                'monthly_story_day_id' => $storyDay->id,
                                'slot_number' => $slotNum,
                                'status' => MonthlyStorySlot::STATUS_PENDING,
                                'published_at' => null,
                            ]));
                        }
                        $itemsImported++;
                    }
                }
            } else {
                if ($importMode === 'replace' && $dateStart && $dateEnd) {
                    MonthlyReelItem::where('brand', $brand)
                        ->whereBetween('scheduled_date', [$dateStart, $dateEnd])
                        ->delete();
                }

                foreach ($reels as $reelData) {
                    $dateStr = substr((string) ($reelData['scheduled_date'] ?? ''), 0, 10);
                    if ($dateStr === '') {
                        continue;
                    }

                    $existingReel = MonthlyReelItem::where('brand', $brand)
                        ->where('scheduled_date', $dateStr)
                        ->orderBy('id')
                        ->first();

                    $reelAttrs = [
                        'brand' => $brand,
                        'day_number' => $reelData['day_number'] ?? null,
                        'scheduled_date' => $dateStr,
                        'pillar' => $reelData['pillar'] ?? null,
                        'service_or_topic' => $reelData['service_or_topic'] ?? null,
                        'hook_visual' => $reelData['hook_visual'] ?? null,
                        'hook_text' => $reelData['hook_text'] ?? null,
                        'asset_filename' => $reelData['asset_filename'] ?? null,
                        'branch_scope' => $reelData['branch_scope'] ?? null,
                        'caption' => $reelData['caption'] ?? null,
                        'hashtags' => $reelData['hashtags'] ?? null,
                        'dm_cta' => $reelData['dm_cta'] ?? null,
                        'cover_image_notes' => $reelData['cover_image_notes'] ?? null,
                        'cover_lockup_category' => $reelData['cover_lockup_category'] ?? null,
                        'cover_lockup_title' => $reelData['cover_lockup_title'] ?? null,
                        'import_id' => $importRecord->id,
                        'updated_by' => $userId,
                    ];

                    if ($existingReel && $importMode === 'merge') {
                        // Strictly preserve existing status, published_at, and live_url in merge mode
                        $existingReel->update($reelAttrs);
                    } elseif ($existingReel && $importMode === 'replace') {
                        $existingReel->update(array_merge($reelAttrs, [
                            'status' => MonthlyReelItem::STATUS_PENDING,
                            'cover_ready' => false,
                            'published_at' => null,
                            'live_url' => null,
                        ]));
                    } else {
                        MonthlyReelItem::create(array_merge($reelAttrs, [
                            'status' => MonthlyReelItem::STATUS_PENDING,
                            'cover_ready' => false,
                            'published_at' => null,
                        ]));
                    }
                    $daysImported++;
                    $itemsImported++;
                }
            }

            $importRecord->update([
                'days_imported' => $daysImported,
                'items_imported' => $itemsImported,
            ]);

            if (Schema::hasTable('monthly_content_plan_blueprints')) {
                $bpData = is_array($parsed['blueprint'] ?? null) ? $parsed['blueprint'] : [];
                $parsedStartMonth = $dateStart ? substr((string) $dateStart, 0, 7) : null;
                $parsedEndMonth = $dateEnd ? substr((string) $dateEnd, 0, 7) : $parsedStartMonth;
                $monthKey = $parsedStartMonth
                    ?: $requestedTargetMonth
                    ?: Carbon::now(ContentCalendarBrand::timezone($brand))->format('Y-m');

                // If user explicitly uploaded from a month inside a multi-month range (e.g. Jan 2027), keep start month for the blueprint
                // and NEVER match or overwrite another month's blueprint record.
                $existingBp = MonthlyContentPlanBlueprint::where('brand', $brand)
                    ->where('plan_type', $planType)
                    ->where('month_key', $monthKey)
                    ->orderByDesc('id')
                    ->first();

                $bpPayload = [
                    'brand' => $brand,
                    'plan_type' => $planType,
                    'date_from' => $dateStart,
                    'date_to' => $dateEnd,
                    'month_key' => $monthKey,
                    'import_id' => $importRecord->id,
                    'title' => $bpData['title'] ?? null,
                    'subtitle' => $bpData['subtitle'] ?? null,
                    'compliance_standard' => $bpData['compliance_standard'] ?? null,
                    'campaign_banner' => $bpData['campaign_banner'] ?? null,
                    'pillar_architecture' => ! empty($bpData['pillar_architecture']) ? $bpData['pillar_architecture'] : null,
                    'editorial_moodboard' => ! empty($bpData['editorial_moodboard']) ? $bpData['editorial_moodboard'] : null,
                    'weekly_master_rotation' => ! empty($bpData['weekly_master_rotation']) ? $bpData['weekly_master_rotation'] : null,
                    'weekly_themes' => ! empty($bpData['weekly_themes']) ? $bpData['weekly_themes'] : null,
                    'template_reference' => ! empty($bpData['template_reference']) ? $bpData['template_reference'] : null,
                    'source_pdf_filename' => $originalFilename,
                    'updated_by' => $userId,
                ];

                if ($storedPdfPath !== null) {
                    $bpPayload['source_pdf_path'] = $storedPdfPath;
                }
                if ($storedVisualPath !== null) {
                    $bpPayload['visual_reference_image_path'] = $storedVisualPath;
                }

                if ($existingBp) {
                    if ($storedPdfPath !== null && $existingBp->source_pdf_path && $existingBp->source_pdf_path !== $storedPdfPath) {
                        Storage::disk('public')->delete($existingBp->source_pdf_path);
                    }
                    if ($storedVisualPath !== null && $existingBp->visual_reference_image_path && $existingBp->visual_reference_image_path !== $storedVisualPath) {
                        Storage::disk('public')->delete($existingBp->visual_reference_image_path);
                    }
                    $existingBp->update($bpPayload);
                    $blueprintRecord = $existingBp->fresh();
                } else {
                    $blueprintRecord = MonthlyContentPlanBlueprint::create($bpPayload);
                }
            }
        });

        $brandLabel = ContentCalendarBrand::label($brand);
        $parsedStartMonth = ! empty($parsed['date_range_start']) ? substr((string) $parsed['date_range_start'], 0, 7) : null;
        $parsedEndMonth = ! empty($parsed['date_range_end']) ? substr((string) $parsed['date_range_end'], 0, 7) : $parsedStartMonth;
        $targetMonth = ($requestedTargetMonth !== null && $parsedStartMonth !== null && $parsedEndMonth !== null && $requestedTargetMonth >= $parsedStartMonth && $requestedTargetMonth <= $parsedEndMonth)
            ? $requestedTargetMonth
            : ($parsedStartMonth ?: ($requestedTargetMonth ?: Carbon::now(ContentCalendarBrand::timezone($brand))->format('Y-m')));
        $targetTab = $planType === ContentCalendarBrand::PLAN_REELS ? 'reels' : 'stories';

        $message = $planType === ContentCalendarBrand::PLAN_REELS
            ? "Imported {$itemsImported} Reels for {$brandLabel}."
            : "Imported {$daysImported} days ({$itemsImported} Stories) for {$brandLabel}.";

        return response()->json([
            'ok' => true,
            'message' => $message,
            'brand' => $brand,
            'plan_type' => $planType,
            'days_imported' => $daysImported,
            'items_imported' => $itemsImported,
            'import_id' => $importRecord?->id,
            'blueprint_id' => $blueprintRecord?->id,
            'blueprint_badges' => $parsed['blueprint_badges'] ?? [],
            'redirect_url' => route('kpi.content-calendar.index', [
                'brand' => $brand,
                'month' => $targetMonth,
                'tab' => $targetTab,
            ]),
        ]);
    }

    /**
     * Manual add/upsert of a Story slot inside the Monthly Content Calendar.
     */
    public function storeStorySlot(Request $request)
    {
        $this->requireCalendarEdit($request);

        $validated = $request->validate([
            'brand' => ['required', Rule::in(ContentCalendarBrand::keys())],
            'scheduled_date' => ['required', 'date'],
            'slot_number' => ['required', 'integer', 'min:1', 'max:5'],
            'scheduled_time' => ['nullable', 'string', 'max:40'],
            'template_code' => ['nullable', 'string', 'max:80'],
            'theme' => ['nullable', 'string', 'max:255'],
            'phase' => ['nullable', 'string', 'max:120'],
            'stack_code' => ['nullable', 'string', 'max:120'],
            'dm_keyword' => ['nullable', 'string', 'max:80'],
            'footage_notes' => ['nullable', 'string', 'max:3000'],
            'on_screen_copy' => ['nullable', 'string', 'max:5000'],
            'review_or_proof' => ['nullable', 'string', 'max:3000'],
            'sticker_or_cta' => ['nullable', 'string', 'max:2000'],
            'status' => ['nullable', Rule::in(array_keys(MonthlyStorySlot::STATUSES))],
        ]);

        $brand = $validated['brand'];
        $maxSlots = ContentCalendarBrand::storiesPerDay($brand);
        $slotNum = min($maxSlots, (int) $validated['slot_number']);
        $dateStr = Carbon::parse($validated['scheduled_date'])->toDateString();
        $defaultTimes = ContentCalendarBrand::meta($brand)['default_slot_times'];

        $storyDay = MonthlyStoryDay::firstOrCreate(
            ['brand' => $brand, 'scheduled_date' => $dateStr],
            [
                'theme' => $validated['theme'] ?? null,
                'phase' => $validated['phase'] ?? null,
                'stack_code' => $validated['stack_code'] ?? null,
                'dm_keyword' => $validated['dm_keyword'] ?? null,
            ]
        );

        $dayUpdates = [];
        foreach (['theme', 'phase', 'stack_code', 'dm_keyword'] as $f) {
            if (array_key_exists($f, $validated) && filled($validated[$f])) {
                $dayUpdates[$f] = trim((string) $validated[$f]);
            }
        }
        if ($dayUpdates !== []) {
            $storyDay->update($dayUpdates);
        }

        $status = MonthlyStorySlot::normalizedStatus($validated['status'] ?? MonthlyStorySlot::STATUS_PENDING);
        $slot = MonthlyStorySlot::updateOrCreate(
            [
                'monthly_story_day_id' => $storyDay->id,
                'slot_number' => $slotNum,
            ],
            [
                'brand' => $brand,
                'scheduled_date' => $dateStr,
                'scheduled_time' => filled($validated['scheduled_time'] ?? null)
                    ? trim((string) $validated['scheduled_time'])
                    : ($defaultTimes[$slotNum] ?? null),
                'template_code' => filled($validated['template_code'] ?? null) ? trim((string) $validated['template_code']) : null,
                'footage_notes' => filled($validated['footage_notes'] ?? null) ? trim((string) $validated['footage_notes']) : null,
                'on_screen_copy' => filled($validated['on_screen_copy'] ?? null) ? trim((string) $validated['on_screen_copy']) : null,
                'review_or_proof' => filled($validated['review_or_proof'] ?? null) ? trim((string) $validated['review_or_proof']) : null,
                'sticker_or_cta' => filled($validated['sticker_or_cta'] ?? null) ? trim((string) $validated['sticker_or_cta']) : null,
                'dm_keyword' => filled($validated['dm_keyword'] ?? null) ? trim((string) $validated['dm_keyword']) : $storyDay->dm_keyword,
                'phase' => filled($validated['phase'] ?? null) ? trim((string) $validated['phase']) : $storyDay->phase,
                'status' => $status,
                'published_at' => $status === MonthlyStorySlot::STATUS_PUBLISHED ? now(ContentCalendarBrand::timezone($brand)) : null,
                'updated_by' => $request->user()?->id,
            ]
        );

        $this->syncSalonDailyStoryKpi($storyDay, $request);

        return response()->json([
            'ok' => true,
            'message' => 'Story slot saved.',
            'slot' => $this->serializeStorySlot($slot),
            'story_day' => $this->serializeStoryDay($storyDay->fresh('slots')),
        ], 201);
    }

    /**
     * Inline update / status toggle for a single Monthly Story Slot.
     */
    public function updateStorySlot(Request $request, MonthlyStorySlot $slot)
    {
        $this->requireCalendarEdit($request);

        $validated = $request->validate([
            'scheduled_time' => ['sometimes', 'nullable', 'string', 'max:40'],
            'template_code' => ['sometimes', 'nullable', 'string', 'max:80'],
            'footage_notes' => ['sometimes', 'nullable', 'string', 'max:3000'],
            'on_screen_copy' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'review_or_proof' => ['sometimes', 'nullable', 'string', 'max:3000'],
            'sticker_or_cta' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'dm_keyword' => ['sometimes', 'nullable', 'string', 'max:80'],
            'status' => ['sometimes', Rule::in(array_keys(MonthlyStorySlot::STATUSES))],
        ]);

        $updates = ['updated_by' => $request->user()?->id];
        foreach (['scheduled_time', 'template_code', 'footage_notes', 'on_screen_copy', 'review_or_proof', 'sticker_or_cta', 'dm_keyword'] as $field) {
            if (array_key_exists($field, $validated)) {
                $clean = trim((string) ($validated[$field] ?? ''));
                $updates[$field] = $clean !== '' ? $clean : null;
            }
        }

        if (array_key_exists('cover_ready', $validated)) {
            $updates['cover_ready'] = $request->boolean('cover_ready');
        }

        if (array_key_exists('status', $validated)) {
            $normalizedStatus = MonthlyStorySlot::normalizedStatus($validated['status']);
            $updates['status'] = $normalizedStatus;
            $updates['published_at'] = $normalizedStatus === MonthlyStorySlot::STATUS_PUBLISHED
                ? ($slot->published_at ?? now(ContentCalendarBrand::timezone($slot->brand)))
                : null;
        }

        $slot->update($updates);
        $storyDay = $slot->storyDay()->with('slots')->first();
        if ($storyDay) {
            $this->syncSalonDailyStoryKpi($storyDay, $request);
        }

        $slotMonth = trim((string) $request->input('month', ''));
        $execMonth = preg_match('/^\d{4}-\d{2}$/', $slotMonth) ? $slotMonth : substr($slot->dateString(), 0, 7);

        return response()->json([
            'ok' => true,
            'message' => 'Story updated.',
            'slot' => $this->serializeStorySlot($slot->fresh()),
            'story_day' => $storyDay ? $this->serializeStoryDay($storyDay) : null,
            'execution' => $this->buildBrandExecutionSnapshot($slot->brand, activeMonth: $execMonth),
        ]);
    }

    public function destroyStorySlot(Request $request, MonthlyStorySlot $slot)
    {
        $this->requireCalendarEdit($request);

        $storyDay = $slot->storyDay;
        $brand = $slot->brand;
        $slotMonth = trim((string) $request->input('month', ''));
        $execMonth = preg_match('/^\d{4}-\d{2}$/', $slotMonth) ? $slotMonth : substr($slot->dateString(), 0, 7);
        $deletedId = $slot->id;
        $slot->delete();

        if ($storyDay) {
            $storyDay->load('slots');
            $this->syncSalonDailyStoryKpi($storyDay, $request);
            if ($storyDay->slots->isEmpty()) {
                $storyDay->delete();
            }
        }

        return response()->json([
            'ok' => true,
            'deleted_id' => $deletedId,
            'message' => 'Story slot removed.',
            'execution' => $this->buildBrandExecutionSnapshot($brand, activeMonth: $execMonth),
        ]);
    }

    /**
     * Manual create for a Monthly Reel item.
     */
    public function storeReelItem(Request $request)
    {
        $this->requireCalendarEdit($request);

        $validated = $request->validate([
            'brand' => ['required', Rule::in(ContentCalendarBrand::keys())],
            'scheduled_date' => ['required', 'date'],
            'day_number' => ['nullable', 'integer', 'min:1', 'max:31'],
            'pillar' => ['nullable', 'string', 'max:120'],
            'service_or_topic' => ['required', 'string', 'max:255'],
            'hook_visual' => ['nullable', 'string', 'max:3000'],
            'hook_text' => ['nullable', 'string', 'max:3000'],
            'asset_filename' => ['nullable', 'string', 'max:255'],
            'branch_scope' => ['nullable', 'string', 'max:120'],
            'caption' => ['nullable', 'string', 'max:6000'],
            'hashtags' => ['nullable', 'string', 'max:3000'],
            'dm_cta' => ['nullable', 'string', 'max:255'],
            'cover_image_notes' => ['nullable', 'string', 'max:2000'],
            'cover_lockup_category' => ['nullable', 'string', 'max:120'],
            'cover_lockup_title' => ['nullable', 'string', 'max:255'],
            'cover_ready' => ['nullable', 'boolean'],
            'live_url' => ['nullable', 'string', 'max:2048'],
            'status' => ['nullable', Rule::in(array_keys(MonthlyReelItem::STATUSES))],
        ]);

        $brand = $validated['brand'];
        $status = $validated['status'] ?? MonthlyReelItem::STATUS_PENDING;
        $liveUrl = filled($validated['live_url'] ?? null) ? $this->normalizeProofUrl((string) $validated['live_url']) : null;

        $reel = MonthlyReelItem::create([
            'brand' => $brand,
            'day_number' => $validated['day_number'] ?? null,
            'scheduled_date' => Carbon::parse($validated['scheduled_date'])->toDateString(),
            'pillar' => filled($validated['pillar'] ?? null) ? trim((string) $validated['pillar']) : null,
            'service_or_topic' => trim((string) $validated['service_or_topic']),
            'hook_visual' => filled($validated['hook_visual'] ?? null) ? trim((string) $validated['hook_visual']) : null,
            'hook_text' => filled($validated['hook_text'] ?? null) ? trim((string) $validated['hook_text']) : null,
            'asset_filename' => filled($validated['asset_filename'] ?? null) ? trim((string) $validated['asset_filename']) : null,
            'branch_scope' => filled($validated['branch_scope'] ?? null) ? trim((string) $validated['branch_scope']) : null,
            'caption' => filled($validated['caption'] ?? null) ? trim((string) $validated['caption']) : null,
            'hashtags' => filled($validated['hashtags'] ?? null) ? trim((string) $validated['hashtags']) : null,
            'dm_cta' => filled($validated['dm_cta'] ?? null) ? trim((string) $validated['dm_cta']) : null,
            'cover_image_notes' => filled($validated['cover_image_notes'] ?? null) ? trim((string) $validated['cover_image_notes']) : null,
            'cover_lockup_category' => filled($validated['cover_lockup_category'] ?? null) ? trim((string) $validated['cover_lockup_category']) : null,
            'cover_lockup_title' => filled($validated['cover_lockup_title'] ?? null) ? trim((string) $validated['cover_lockup_title']) : null,
            'cover_ready' => $request->boolean('cover_ready'),
            'live_url' => $liveUrl,
            'status' => $status,
            'published_at' => $status === MonthlyReelItem::STATUS_PUBLISHED ? now(ContentCalendarBrand::timezone($brand)) : null,
            'updated_by' => $request->user()?->id,
        ]);

        return response()->json([
            'ok' => true,
            'message' => 'Reel added to calendar.',
            'reel' => $this->serializeReelItem($reel),
        ], 201);
    }

    /**
     * Inline update / status toggle for a Monthly Reel item.
     */
    public function updateReelItem(Request $request, MonthlyReelItem $reel)
    {
        $this->requireCalendarEdit($request);

        $validated = $request->validate([
            'scheduled_date' => ['sometimes', 'date'],
            'pillar' => ['sometimes', 'nullable', 'string', 'max:120'],
            'service_or_topic' => ['sometimes', 'nullable', 'string', 'max:255'],
            'hook_visual' => ['sometimes', 'nullable', 'string', 'max:3000'],
            'hook_text' => ['sometimes', 'nullable', 'string', 'max:3000'],
            'asset_filename' => ['sometimes', 'nullable', 'string', 'max:255'],
            'branch_scope' => ['sometimes', 'nullable', 'string', 'max:120'],
            'caption' => ['sometimes', 'nullable', 'string', 'max:6000'],
            'hashtags' => ['sometimes', 'nullable', 'string', 'max:3000'],
            'dm_cta' => ['sometimes', 'nullable', 'string', 'max:255'],
            'cover_image_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'cover_lockup_category' => ['sometimes', 'nullable', 'string', 'max:120'],
            'cover_lockup_title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'cover_ready' => ['sometimes', 'boolean'],
            'live_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'status' => ['sometimes', Rule::in(array_keys(MonthlyReelItem::STATUSES))],
        ]);

        $updates = ['updated_by' => $request->user()?->id];
        if (array_key_exists('scheduled_date', $validated)) {
            $updates['scheduled_date'] = Carbon::parse($validated['scheduled_date'])->toDateString();
        }
        foreach ([
            'pillar', 'service_or_topic', 'hook_visual', 'hook_text', 'asset_filename',
            'branch_scope', 'caption', 'hashtags', 'dm_cta',
            'cover_image_notes', 'cover_lockup_category', 'cover_lockup_title',
        ] as $field) {
            if (array_key_exists($field, $validated)) {
                $clean = trim((string) ($validated[$field] ?? ''));
                $updates[$field] = $clean !== '' ? $clean : null;
            }
        }

        if (array_key_exists('live_url', $validated)) {
            $rawUrl = trim((string) ($validated['live_url'] ?? ''));
            if ($rawUrl === '') {
                $updates['live_url'] = null;
            } else {
                $norm = $this->normalizeProofUrl($rawUrl);
                if ($norm === null) {
                    return response()->json(['ok' => false, 'message' => 'Please enter a valid live URL.'], 422);
                }
                $updates['live_url'] = $norm;
            }
        }

        if (array_key_exists('cover_ready', $validated)) {
            $updates['cover_ready'] = $request->boolean('cover_ready');
        }

        if (array_key_exists('status', $validated)) {
            $updates['status'] = $validated['status'];
            $updates['published_at'] = $validated['status'] === MonthlyReelItem::STATUS_PUBLISHED
                ? ($reel->published_at ?? now(ContentCalendarBrand::timezone($reel->brand)))
                : null;
        }

        $reel->update($updates);
        $reelFresh = $reel->fresh();
        $reelMonth = trim((string) $request->input('month', ''));
        $execMonth = preg_match('/^\d{4}-\d{2}$/', $reelMonth) ? $reelMonth : substr($reelFresh->dateString(), 0, 7);

        return response()->json([
            'ok' => true,
            'message' => 'Reel updated.',
            'reel' => $this->serializeReelItem($reelFresh),
            'execution' => $this->buildBrandExecutionSnapshot($reel->brand, activeMonth: $execMonth),
        ]);
    }

    public function destroyReelItem(Request $request, MonthlyReelItem $reel)
    {
        $this->requireCalendarEdit($request);

        $brand = $reel->brand;
        $reelMonth = trim((string) $request->input('month', ''));
        $execMonth = preg_match('/^\d{4}-\d{2}$/', $reelMonth) ? $reelMonth : substr($reel->dateString(), 0, 7);
        $deletedId = $reel->id;
        $reel->delete();

        return response()->json([
            'ok' => true,
            'deleted_id' => $deletedId,
            'message' => 'Reel removed.',
            'execution' => $this->buildBrandExecutionSnapshot($brand, activeMonth: $execMonth),
        ]);
    }

    /**
     * Admin-only scoped deletion of a brand's Stories OR Reels plan for a given month or date range.
     * Strictly isolated by `brand`, `plan_type`, and `[date_from..date_to]` so other brands and plan types are never touched.
     */
    public function destroyMonthlyPlan(Request $request)
    {
        abort_unless(
            $request->user()?->isAdmin(),
            403,
            'Only administrators can delete a monthly content plan.'
        );

        $validated = $request->validate([
            'brand' => ['required', Rule::in(ContentCalendarBrand::keys())],
            'plan_type' => ['required', Rule::in([ContentCalendarBrand::PLAN_STORIES, ContentCalendarBrand::PLAN_REELS])],
            'month' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
        ]);

        $brand = $validated['brand'];
        $planType = $validated['plan_type'];
        $activeMonth = $validated['month'] ?? null;

        if (! empty($validated['date_from']) && ! empty($validated['date_to'])) {
            $startStr = Carbon::parse($validated['date_from'])->toDateString();
            $endStr = Carbon::parse($validated['date_to'])->toDateString();
        } elseif (! empty($activeMonth)) {
            $monthCarbon = Carbon::createFromFormat('Y-m', $activeMonth)->startOfMonth();
            $startStr = $monthCarbon->copy()->startOfMonth()->toDateString();
            $endStr = $monthCarbon->copy()->endOfMonth()->toDateString();
        } else {
            return response()->json([
                'ok' => false,
                'message' => 'A valid month or date range is required to delete a content plan.',
            ], 422);
        }

        $deletedDays = 0;
        $deletedItems = 0;
        $deletedBlueprints = 0;
        $blueprintsToCleanupFiles = [];

        DB::transaction(function () use (
            $brand,
            $planType,
            $startStr,
            $endStr,
            $activeMonth,
            &$deletedDays,
            &$deletedItems,
            &$deletedBlueprints,
            &$blueprintsToCleanupFiles
        ): void {
            if ($planType === ContentCalendarBrand::PLAN_STORIES) {
                $dayIds = Schema::hasTable('monthly_story_days')
                    ? MonthlyStoryDay::where('brand', $brand)
                        ->whereDate('scheduled_date', '>=', $startStr)
                        ->whereDate('scheduled_date', '<=', $endStr)
                        ->pluck('id')
                        ->all()
                    : [];

                if (Schema::hasTable('monthly_story_slots')) {
                    $deletedItems = MonthlyStorySlot::where('brand', $brand)
                        ->where(function ($q) use ($startStr, $endStr, $dayIds): void {
                            $q->where(function ($dq) use ($startStr, $endStr): void {
                                $dq->whereDate('scheduled_date', '>=', $startStr)
                                    ->whereDate('scheduled_date', '<=', $endStr);
                            });
                            if (! empty($dayIds)) {
                                $q->orWhereIn('monthly_story_day_id', $dayIds);
                            }
                        })
                        ->delete();
                }

                if (! empty($dayIds)) {
                    $deletedDays = MonthlyStoryDay::where('brand', $brand)
                        ->whereIn('id', $dayIds)
                        ->delete();
                }

                if (Schema::hasTable('content_plan_imports') && MonthlyStoryDay::where('brand', $brand)->count() === 0) {
                    ContentPlanImport::where('brand', $brand)
                        ->where('plan_type', ContentCalendarBrand::PLAN_STORIES)
                        ->delete();
                }
            } else {
                if (Schema::hasTable('monthly_reel_items')) {
                    $deletedItems = MonthlyReelItem::where('brand', $brand)
                        ->whereDate('scheduled_date', '>=', $startStr)
                        ->whereDate('scheduled_date', '<=', $endStr)
                        ->delete();
                    $deletedDays = $deletedItems;
                }

                if (Schema::hasTable('content_plan_imports') && MonthlyReelItem::where('brand', $brand)->count() === 0) {
                    ContentPlanImport::where('brand', $brand)
                        ->where('plan_type', ContentCalendarBrand::PLAN_REELS)
                        ->delete();
                }
            }

            // Delete matching blueprint records (and queue stored PDF/visual files for removal) strictly scoped to brand + plan_type + range
            if (Schema::hasTable('monthly_content_plan_blueprints')) {
                $remainingCount = $planType === ContentCalendarBrand::PLAN_STORIES
                    ? (Schema::hasTable('monthly_story_days') ? MonthlyStoryDay::where('brand', $brand)->count() : 0)
                    : (Schema::hasTable('monthly_reel_items') ? MonthlyReelItem::where('brand', $brand)->count() : 0);

                $bpQuery = MonthlyContentPlanBlueprint::where('brand', $brand)
                    ->where('plan_type', $planType);

                if ($remainingCount > 0) {
                    $bpQuery->where(function ($q) use ($startStr, $endStr, $activeMonth): void {
                        $q->where(function ($rq) use ($startStr, $endStr): void {
                            $rq->whereNotNull('date_from')
                                ->whereNotNull('date_to')
                                ->whereDate('date_from', '<=', $endStr)
                                ->whereDate('date_to', '>=', $startStr);
                        });
                        if ($activeMonth) {
                            $q->orWhere('month_key', $activeMonth);
                        }
                    });
                }

                $matchingBlueprints = $bpQuery->get();
                foreach ($matchingBlueprints as $bp) {
                    $blueprintsToCleanupFiles[] = $bp;
                    $bp->delete();
                    $deletedBlueprints++;
                }
            }
        });

        foreach ($blueprintsToCleanupFiles as $bp) {
            $bp->deleteStoredFiles();
        }

        $brandLabel = ContentCalendarBrand::label($brand);
        $planLabel = $planType === ContentCalendarBrand::PLAN_REELS ? 'Reels' : 'Stories';
        $rangePretty = Carbon::parse($startStr)->format('j M Y') . ' – ' . Carbon::parse($endStr)->format('j M Y');
        $targetMonth = $activeMonth ?: substr($startStr, 0, 7);

        return response()->json([
            'ok' => true,
            'brand' => $brand,
            'plan_type' => $planType,
            'date_from' => $startStr,
            'date_to' => $endStr,
            'deleted_days' => $deletedDays,
            'deleted_items' => $deletedItems,
            'deleted_blueprints' => $deletedBlueprints,
            'message' => "Deleted {$deletedItems} {$planLabel} for {$brandLabel} ({$rangePretty}).",
            'redirect_url' => route('kpi.content-calendar.index', [
                'brand' => $brand,
                'month' => $targetMonth,
                'tab' => $planType === ContentCalendarBrand::PLAN_REELS ? 'reels' : 'stories',
            ]),
        ]);
    }

    /**
     * Stream the stored original PDF for a Monthly Content Plan Blueprint inline in the browser.
     */
    public function streamBlueprintPdf(MonthlyContentPlanBlueprint $blueprint)
    {
        if (! $blueprint->hasSourcePdf()) {
            abort(404, 'Original plan PDF not found.');
        }

        $path = Storage::disk('public')->path((string) $blueprint->source_pdf_path);
        $filename = $blueprint->source_pdf_filename ?: basename($path);

        return response()->file($path, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . addslashes($filename) . '"',
        ]);
    }

    /**
     * Stream an extracted visual reference image (e.g. approved IG 3-column grid preview) for a Blueprint.
     */
    public function streamBlueprintVisual(MonthlyContentPlanBlueprint $blueprint)
    {
        if (! $blueprint->hasVisualReferenceImage()) {
            abort(404, 'Visual reference image not found.');
        }

        $path = Storage::disk('public')->path((string) $blueprint->visual_reference_image_path);

        return response()->file($path, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    /**
     * Resolve the active Blueprint strictly for the selected brand + plan_type + month.
     * NEVER falls back to another month's latest blueprint when the selected month has no plan.
     */
    private function resolveBlueprintForBrand(
        string $brand,
        string $planType,
        string $activeMonth,
        bool $hasMonthItems = true
    ): ?MonthlyContentPlanBlueprint {
        $monthStart = Carbon::createFromFormat('Y-m', $activeMonth)->startOfMonth()->toDateString();
        $monthEnd = Carbon::createFromFormat('Y-m', $activeMonth)->endOfMonth()->toDateString();

        // 1. Exact month_key match always wins
        $exactMatch = MonthlyContentPlanBlueprint::where('brand', $brand)
            ->where('plan_type', $planType)
            ->where('month_key', $activeMonth)
            ->orderByDesc('id')
            ->first();

        if ($exactMatch) {
            return $exactMatch;
        }

        // 2. For multi-month rolling plans (e.g. 23 Dec – 21 Jan), allow date_from..date_to overlap
        //    strictly when this month actually has scheduled items in that calendar month.
        if (! $hasMonthItems) {
            return null;
        }

        return MonthlyContentPlanBlueprint::where('brand', $brand)
            ->where('plan_type', $planType)
            ->whereNotNull('date_from')
            ->whereNotNull('date_to')
            ->whereDate('date_from', '<=', $monthEnd)
            ->whereDate('date_to', '>=', $monthStart)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Keep the Salon daily story KPI log in sync whenever Salon story slots are marked published.
     */
    private function syncSalonDailyStoryKpi(MonthlyStoryDay $storyDay, Request $request): void
    {
        if ($storyDay->brand !== ContentCalendarBrand::SALON || ! Schema::hasTable('social_daily_story_logs')) {
            return;
        }

        $publishedCount = $storyDay->slots()
            ->where('status', MonthlyStorySlot::STATUS_PUBLISHED)
            ->count();

        $editor = $this->resolveTargetEditor($request);
        SocialDailyStoryLog::upsertForDate(
            date: $storyDay->dateString(),
            userId: $editor?->id,
            storiesCount: $publishedCount,
            updatedBy: $request->user()?->id
        );
    }

    private function pdfPreviewCacheKey(int $userId, string $token): string
    {
        return "monthly_content_pdf_preview:{$userId}:{$token}";
    }

    /**
     * Compute authoritative To-Date Execution metrics strictly scoped to the selected calendar month
     * (`monthStart <= scheduled_date <= min(monthEnd, today)`) for a brand.
     * Prior months' overdue items never bleed into an empty or new month, and future scheduled items
     * never penalize the execution percentage.
     *
     * @param  \Illuminate\Support\Collection<int, MonthlyReelItem>|null  $preloadedReels
     * @param  \Illuminate\Support\Collection<int, MonthlyStoryDay>|null  $preloadedStoryDays
     * @return array<string, mixed>
     */
    private function buildBrandExecutionSnapshot(
        string $brand,
        ?\Illuminate\Support\Collection $preloadedReels = null,
        ?\Illuminate\Support\Collection $preloadedStoryDays = null,
        ?string $todayDateStr = null,
        ?string $activeMonth = null
    ): array {
        $tz = ContentCalendarBrand::timezone($brand);
        $todayStr = $todayDateStr ?? Carbon::now($tz)->toDateString();
        $cleanMonth = ($activeMonth !== null && preg_match('/^\d{4}-\d{2}$/', $activeMonth))
            ? $activeMonth
            : substr($todayStr, 0, 7);
        $monthStartCarbon = Carbon::createFromFormat('Y-m-d', $cleanMonth . '-01', $tz)->startOfMonth();
        $monthStartStr = $monthStartCarbon->toDateString();
        $monthEndStr = $monthStartCarbon->copy()->endOfMonth()->toDateString();
        $dueCutoffStr = min($monthEndStr, $todayStr);

        $totalMonthReels = 0;
        $dueReels = 0;
        $publishedDueReels = 0;
        if ($preloadedReels !== null) {
            foreach ($preloadedReels as $r) {
                $dStr = $r->dateString();
                if ($dStr < $monthStartStr || $dStr > $monthEndStr) {
                    continue;
                }
                $totalMonthReels++;
                if ($dStr <= $dueCutoffStr) {
                    $dueReels++;
                    if ($r->status === MonthlyReelItem::STATUS_PUBLISHED) {
                        $publishedDueReels++;
                    }
                }
            }
        } elseif (Schema::hasTable('monthly_reel_items')) {
            $reels = MonthlyReelItem::where('brand', $brand)
                ->whereDate('scheduled_date', '>=', $monthStartStr)
                ->whereDate('scheduled_date', '<=', $monthEndStr)
                ->get(['id', 'scheduled_date', 'status']);
            $totalMonthReels = $reels->count();
            foreach ($reels as $r) {
                if ($r->dateString() <= $dueCutoffStr) {
                    $dueReels++;
                    if ($r->status === MonthlyReelItem::STATUS_PUBLISHED) {
                        $publishedDueReels++;
                    }
                }
            }
        }

        $totalMonthStories = 0;
        $dueStories = 0;
        $publishedDueStories = 0;
        if ($preloadedStoryDays !== null) {
            foreach ($preloadedStoryDays as $day) {
                $dStr = $day->dateString();
                if ($dStr < $monthStartStr || $dStr > $monthEndStr) {
                    continue;
                }
                foreach ($day->slots as $slot) {
                    $totalMonthStories++;
                    if ($dStr <= $dueCutoffStr) {
                        $dueStories++;
                        if ($slot->status === MonthlyStorySlot::STATUS_PUBLISHED) {
                            $publishedDueStories++;
                        }
                    }
                }
            }
        } elseif (Schema::hasTable('monthly_story_slots')) {
            $slots = MonthlyStorySlot::where('brand', $brand)
                ->whereDate('scheduled_date', '>=', $monthStartStr)
                ->whereDate('scheduled_date', '<=', $monthEndStr)
                ->get(['id', 'scheduled_date', 'status']);
            $totalMonthStories = $slots->count();
            foreach ($slots as $slot) {
                if ($slot->dateString() <= $dueCutoffStr) {
                    $dueStories++;
                    if ($slot->status === MonthlyStorySlot::STATUS_PUBLISHED) {
                        $publishedDueStories++;
                    }
                }
            }
        }

        $totalMonthItems = $totalMonthReels + $totalMonthStories;
        $dueTotal = $dueReels + $dueStories;
        $publishedDueTotal = $publishedDueReels + $publishedDueStories;

        if ($totalMonthItems === 0) {
            $pct = 0.0;
            $statusKey = 'scheduled';
            $statusLabel = 'No Plan';
        } elseif ($dueTotal === 0) {
            $pct = null;
            $statusKey = 'scheduled';
            $statusLabel = 'Scheduled';
        } else {
            $pct = round(($publishedDueTotal / $dueTotal) * 100, 1);
            if ($pct >= 100.0) {
                $statusKey = 'on_track';
                $statusLabel = 'On Track';
            } elseif ($pct >= 70.0) {
                $statusKey = 'in_progress';
                $statusLabel = 'In Progress';
            } else {
                $statusKey = 'behind';
                $statusLabel = 'Behind';
            }
        }

        return [
            'active_month' => $cleanMonth,
            'today_date' => $todayStr,
            'has_plan_items' => $totalMonthItems > 0,
            'total_month_items' => $totalMonthItems,
            'total_month_reels' => $totalMonthReels,
            'total_month_stories' => $totalMonthStories,
            'due_reels' => $dueReels,
            'published_due_reels' => $publishedDueReels,
            'due_stories' => $dueStories,
            'published_due_stories' => $publishedDueStories,
            'due_total' => $dueTotal,
            'published_due_total' => $publishedDueTotal,
            'execution_pct' => $pct,
            'status_key' => $statusKey,
            'status_label' => $statusLabel,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $storyRotation
     * @return array<string, mixed>
     */
    private function serializeStoryDay(MonthlyStoryDay $day, ?array $storyRotation = null, ?string $todayDateStr = null): array
    {
        $slots = $day->relationLoaded('slots') ? $day->slots : $day->slots()->orderBy('slot_number')->get();
        $dateStr = $day->dateString();
        $tz = ContentCalendarBrand::timezone($day->brand);
        $todayStr = $todayDateStr ?? Carbon::now($tz)->toDateString();
        $c = Carbon::parse($dateStr, $tz);
        $publishedCount = $slots->where('status', MonthlyStorySlot::STATUS_PUBLISHED)->count();
        $totalSlots = $slots->count();
        $isOverdue = $dateStr < $todayStr && $totalSlots > 0 && $publishedCount < $totalSlots;

        return [
            'id' => $day->id,
            'brand' => $day->brand,
            'day_number' => $day->day_number,
            'scheduled_date' => $dateStr,
            'date_label' => $c->format('D, j M Y'),
            'date_short' => $c->format('j M'),
            'phase' => $day->phase,
            'theme' => $day->theme,
            'stack_code' => $day->stack_code,
            'dm_keyword' => $day->dm_keyword,
            'published_count' => $publishedCount,
            'total_slots' => $totalSlots,
            'is_overdue' => $isOverdue,
            'is_due_to_date' => $dateStr <= $todayStr,
            'slots' => $slots->map(fn (MonthlyStorySlot $s) => $this->serializeStorySlot($s, $storyRotation, $todayStr))->values()->all(),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $storyRotation
     * @return array<string, mixed>
     */
    private function serializeStorySlot(MonthlyStorySlot $slot, ?array $storyRotation = null, ?string $todayDateStr = null): array
    {
        $slotNum = (int) $slot->slot_number;
        $dateStr = $slot->dateString();
        $todayStr = $todayDateStr ?? Carbon::now(ContentCalendarBrand::timezone($slot->brand))->toDateString();
        $normalizedStatus = MonthlyStorySlot::normalizedStatus($slot->status);
        $isOverdue = $dateStr < $todayStr && $normalizedStatus !== MonthlyStorySlot::STATUS_PUBLISHED;

        return [
            'id' => $slot->id,
            'monthly_story_day_id' => $slot->monthly_story_day_id,
            'brand' => $slot->brand,
            'scheduled_date' => $dateStr,
            'slot_number' => $slotNum,
            'slot_type' => MonthlyStorySlot::typeLabelForSlot($slotNum, $slot->brand, $storyRotation),
            'slot_tone' => MonthlyStorySlot::toneForSlot($slotNum, $slot->brand, $storyRotation),
            'scheduled_time' => $slot->scheduled_time,
            'template_code' => $slot->template_code,
            'footage_notes' => $slot->footage_notes,
            'on_screen_copy' => $slot->on_screen_copy,
            'review_or_proof' => $slot->review_or_proof,
            'sticker_or_cta' => $slot->sticker_or_cta,
            'dm_keyword' => $slot->dm_keyword,
            'phase' => $slot->phase,
            'status' => $normalizedStatus,
            'is_overdue' => $isOverdue,
            'is_due_to_date' => $dateStr <= $todayStr,
            'published_at' => optional($slot->published_at)->toIso8601String(),
            'update_url' => route('kpi.content-calendar.monthly.stories.update', $slot),
            'destroy_url' => route('kpi.content-calendar.monthly.stories.destroy', $slot),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeReelItem(MonthlyReelItem $reel, ?string $todayDateStr = null): array
    {
        $dateStr = $reel->dateString();
        $tz = ContentCalendarBrand::timezone($reel->brand);
        $todayStr = $todayDateStr ?? Carbon::now($tz)->toDateString();
        $c = Carbon::parse($dateStr, $tz);
        $status = $reel->status ?: MonthlyReelItem::STATUS_PENDING;
        $isOverdue = $dateStr < $todayStr && $status !== MonthlyReelItem::STATUS_PUBLISHED;

        return [
            'id' => $reel->id,
            'brand' => $reel->brand,
            'day_number' => $reel->day_number,
            'scheduled_date' => $dateStr,
            'date_label' => $c->format('D, j M Y'),
            'date_short' => $c->format('j M'),
            'pillar' => $reel->pillar,
            'service_or_topic' => $reel->service_or_topic,
            'hook_visual' => $reel->hook_visual,
            'hook_text' => $reel->hook_text,
            'asset_filename' => $reel->asset_filename,
            'branch_scope' => $reel->branch_scope,
            'caption' => $reel->caption,
            'hashtags' => $reel->hashtags,
            'full_caption' => $reel->fullCaptionWithHashtags(),
            'dm_cta' => $reel->dm_cta,
            'cover_image_notes' => $reel->cover_image_notes,
            'cover_lockup_category' => $reel->cover_lockup_category,
            'cover_lockup_title' => $reel->cover_lockup_title,
            'cover_ready' => (bool) ($reel->cover_ready ?? false),
            'live_url' => $reel->live_url,
            'status' => $status,
            'is_overdue' => $isOverdue,
            'is_due_to_date' => $dateStr <= $todayStr,
            'published_at' => optional($reel->published_at)->toIso8601String(),
            'update_url' => route('kpi.content-calendar.monthly.reels.update', $reel),
            'destroy_url' => route('kpi.content-calendar.monthly.reels.destroy', $reel),
        ];
    }
}
