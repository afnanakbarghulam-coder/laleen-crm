@extends('layouts.app')
@section('title', 'Weekly Content Calendar')

@php
    $canEdit = auth()->check()
        && (auth()->user()->canEdit('operations') || auth()->user()->canEdit('kpis'))
        && !auth()->user()->isSocialMediaAgent();
    $canDeletePlan = auth()->check() && auth()->user()->isAdmin();
    $todayQatarStr = $todayQatarStr ?? now('Asia/Qatar')->toDateString();
    $displayStart = $displayStart ?? $weekStart;
    $displayEnd = $displayEnd ?? $weekEnd;
    $isCurrentWeek = $isCurrentWeek ?? now('Asia/Qatar')->startOfDay()->betweenIncluded($displayStart->copy()->startOfDay(), $displayEnd->copy()->startOfDay());
    $rangeDisplay = $rangeDisplay ?? \App\Http\Controllers\Kpi\ContentCalendarController::formatSliceRange($displayStart, $displayEnd);
    $activeMonth = $activeMonth ?? $displayStart->format('Y-m');

    if (!isset($visibleDays)) {
        $visibleDays = [];
        for ($cursor = $displayStart->copy()->startOfDay(); $cursor->lte($displayEnd->copy()->startOfDay()); $cursor->addDay()) {
            $visibleDays[] = [
                'day_name' => $cursor->format('l'),
                'date' => $cursor->copy(),
                'date_str' => $cursor->toDateString(),
            ];
        }
    }
    $visibleDayCount = count($visibleDays);
    $sliceDaysRangeLabel = $displayStart->isSameDay($displayEnd)
        ? $displayStart->format('l')
        : ($displayStart->format('l') . '–' . $displayEnd->format('l'));

    $proTipsList = $weekMeta ? $weekMeta->normalizedProTips() : [];
    $hasWeekMeta = $weekMeta && ($weekMeta->hasAnyMetadata() || filled($weekMeta->source_pdf_name));
    $hasDayData = $days->contains(function ($p) {
        if (!$p) {
            return false;
        }

        return filled($p->focus)
            || filled($p->format)
            || filled($p->effectiveVisualConcept())
            || filled($p->caption_cta)
            || filled($p->effectiveProofUrl())
            || $p->isCompleted()
            || $p->isStoriesOnly();
    });
    $hasWeekData = $hasWeekMeta || $hasDayData;

    $proTipsTextareaValue = collect($proTipsList)
        ->map(fn ($tip) => ($tip['title'] && $tip['title'] !== 'Pro-Tip') ? "{$tip['title']}: {$tip['body']}" : $tip['body'])
        ->implode("\n");

    $presetFormats = \App\Models\SocialContentPlan::FORMATS;
    $platformMap = \App\Models\SocialContentPlan::PLATFORMS;

    $dailyStoryLogs = $dailyStoryLogs ?? [];
    $dailyStoryPlans = $dailyStoryPlans ?? [];
    $selectedEditor = $selectedEditor ?? null;
    $requestedSpecialistParam = $requestedSpecialistParam ?? null;
    $activeEditorId = $selectedEditor?->id;

    $monthlySummary = $monthlySummary ?? [
        'month_key' => $weekStart->format('Y-m'),
        'month_label' => $weekStart->format('F Y'),
        'is_current_month' => true,
        'elapsed_days' => 1,
        'days_in_month' => $weekStart->daysInMonth,
        'videos_posted' => 0,
        'videos_target' => 25,
        'videos_pct' => 0,
        'stories_capped_total' => 0,
        'stories_expected_mtd' => 4,
        'daily_stories_target' => 4,
        'stories_pct' => 0,
        'on_time_posted' => 0,
        'planned_count' => 0,
        'late_count' => 0,
        'on_time_pct' => 0,
    ];
    $dailyStoriesTarget = max(1, (int) ($monthlySummary['daily_stories_target'] ?? 4));
    $storyPillNumbers = range(1, min(10, max(4, $dailyStoriesTarget)));

    $daysGrouped = $daysGrouped ?? collect($visibleDays)->mapWithKeys(function (array $dayMeta) use ($days) {
        $dayName = $dayMeta['day_name'];

        return [$dayName => $days->filter(fn ($p) => $p && \App\Models\SocialContentPlan::normalizeDayName($p->day_of_week) === $dayName)->values()];
    });

    $prevFallbackDate = $displayStart->copy()->subDay();
    $nextFallbackDate = $displayEnd->copy()->addDay();
    $todayQatarCarbon = \Carbon\Carbon::parse($todayQatarStr, 'Asia/Qatar');

    $previousWeekUrl = $previousWeekUrl ?? route('kpi.content-calendar.index', array_filter([
        'week' => $previousWeek ?? $prevFallbackDate->toDateString(),
        'month' => $prevFallbackDate->format('Y-m'),
        'specialist' => $requestedSpecialistParam,
    ], fn ($v) => $v !== null && $v !== ''));

    $nextWeekUrl = $nextWeekUrl ?? route('kpi.content-calendar.index', array_filter([
        'week' => $nextWeek ?? $nextFallbackDate->toDateString(),
        'month' => $nextFallbackDate->format('Y-m'),
        'specialist' => $requestedSpecialistParam,
    ], fn ($v) => $v !== null && $v !== ''));

    $currentWeekUrl = $currentWeekUrl ?? route('kpi.content-calendar.index', array_filter([
        'week' => $todayQatarCarbon->toDateString(),
        'month' => $todayQatarCarbon->format('Y-m'),
        'specialist' => $requestedSpecialistParam,
    ], fn ($v) => $v !== null && $v !== ''));

    $socialMediaHubBackUrl = $socialMediaHubBackUrl ?? route('kpi.social-media.index', array_filter([
        'month' => $activeMonth,
        'specialist' => $requestedSpecialistParam,
    ], fn ($v) => $v !== null && $v !== ''));
@endphp

@section('content')
<div class="wcc-flat-wrap">
    {{-- ROW 1: PAGE TITLE & QUIET TEXT ACTIONS --}}
    <div class="wcc-top-row no-print">
        <h1 class="wcc-page-title">Weekly Content Calendar</h1>

        <div class="wcc-quiet-actions">
            <span id="wccSaveIndicator" class="wcc-save-indicator" aria-live="polite"></span>

            @if ($hasWeekData)
                <button
                    type="button"
                    class="wcc-text-action {{ filled($weekMeta?->hashtags) ? '' : 'd-none' }}"
                    id="wccCopyHashtagsBtn"
                    data-hashtags="{{ $weekMeta?->hashtags }}"
                >Copy Hashtags</button>
                <span class="wcc-sep {{ filled($weekMeta?->hashtags) ? '' : 'd-none' }}" id="wccCopyHashtagsSep">&middot;</span>

                <button
                    type="button"
                    class="wcc-text-action"
                    id="wccToggleStrategyBtn"
                    aria-expanded="false"
                >Strategy &amp; Tips &#9662;</button>
                <span class="wcc-sep">&middot;</span>
            @endif

            @if ($canEdit)
                <button type="button" class="wcc-text-action is-accent" id="wccOpenPdfModalBtn">
                    &uarr; Upload PDF
                </button>
                <span class="wcc-sep">&middot;</span>
            @endif

            @if ($canDeletePlan && $hasWeekData)
                <button
                    type="button"
                    class="wcc-delete-plan-btn text-xs text-white/50 hover:text-rose-400 transition cursor-pointer"
                    id="wccOpenDeleteModalBtn"
                >Delete Plan</button>
                <span class="wcc-sep">&middot;</span>
            @endif

            <a href="{{ $socialMediaHubBackUrl }}" class="wcc-text-action">
                &larr; Content
            </a>
        </div>
    </div>

    {{-- MONTHLY TARGET PROGRESS BAR (Minimalist 3-Column Strip) --}}
    <div
        class="wcc-monthly-strip"
        id="wccMonthlySummaryStrip"
        data-month-key="{{ $monthlySummary['month_key'] }}"
        data-month-label="{{ $monthlySummary['month_label'] }}"
        aria-label="Monthly Editor Targets"
    >
        <div class="wcc-monthly-col">
            <div class="wcc-monthly-head">
                <span class="wcc-monthly-label">
                    Videos
                    @if (empty($monthlySummary['is_current_month']))
                        <span class="wcc-monthly-sub">&middot; {{ $monthlySummary['month_label'] }}</span>
                    @endif
                </span>
                <span class="wcc-monthly-value">
                    <strong id="wccMonthlyVideosPosted">{{ $monthlySummary['videos_posted'] }}</strong> / <span id="wccMonthlyVideosTarget">{{ $monthlySummary['videos_target'] }}</span> this month
                </span>
            </div>
            <div class="wcc-mini-track">
                <div
                    id="wccMonthlyVideosBar"
                    class="wcc-mini-fill {{ $monthlySummary['videos_pct'] >= 100 ? 'is-complete' : ($monthlySummary['videos_pct'] > 0 ? 'is-in-progress' : 'is-empty') }}"
                    style="width: {{ $monthlySummary['videos_pct'] }}%;"
                ></div>
            </div>
        </div>

        <div class="wcc-monthly-col">
            <div class="wcc-monthly-head">
                <span class="wcc-monthly-label">Daily Stories</span>
                <span class="wcc-monthly-value">
                    <strong id="wccMonthlyStoriesTotal">{{ $monthlySummary['stories_capped_total'] }}</strong> / <span id="wccMonthlyStoriesExpected">{{ $monthlySummary['stories_expected_mtd'] }}</span> to date
                </span>
            </div>
            <div class="wcc-mini-track">
                <div
                    id="wccMonthlyStoriesBar"
                    class="wcc-mini-fill {{ $monthlySummary['stories_pct'] >= 100 ? 'is-complete' : ($monthlySummary['stories_pct'] > 0 ? 'is-in-progress' : 'is-empty') }}"
                    style="width: {{ $monthlySummary['stories_pct'] }}%;"
                ></div>
            </div>
        </div>

        <div class="wcc-monthly-col">
            <div class="wcc-monthly-head">
                <span class="wcc-monthly-label">On-Time Plan Execution</span>
                <span class="wcc-monthly-value">
                    <strong id="wccMonthlyOnTimePct">{{ $monthlySummary['on_time_pct'] }}%</strong>
                    <span class="wcc-monthly-sub">(<span id="wccMonthlyOnTimeCount">{{ $monthlySummary['on_time_posted'] }}</span>/<span id="wccMonthlyPlannedCount">{{ $monthlySummary['planned_count'] }}</span>)</span>
                </span>
            </div>
            <div class="wcc-mini-track">
                <div
                    id="wccMonthlyOnTimeBar"
                    class="wcc-mini-fill {{ $monthlySummary['on_time_pct'] >= 100 ? 'is-complete' : ($monthlySummary['on_time_pct'] > 0 ? 'is-in-progress' : 'is-empty') }}"
                    style="width: {{ $monthlySummary['on_time_pct'] }}%;"
                ></div>
            </div>
        </div>
    </div>

    {{-- ROW 2: FLAT WEEK & EXECUTION SUMMARY + FULL-WIDTH PROGRESS BAR --}}
    @php
        $wccTotalDays = max(0, (int) ($weeklyStats['total_days'] ?? 0));
        $wccCompletedDays = max(0, (int) ($weeklyStats['completed_count'] ?? 0));
        $wccProgressPct = $wccTotalDays > 0
            ? max(0, min(100, (int) ($weeklyStats['execution_pct'] ?? (int) round(($wccCompletedDays / $wccTotalDays) * 100))))
            : 0;
        $wccProgressStateClass = $wccProgressPct >= 100
            ? 'is-complete'
            : ($wccProgressPct > 0 ? 'is-in-progress' : 'is-empty');
    @endphp
    <div class="wcc-week-strip">
        <div class="wcc-week-left">
            <a href="{{ $previousWeekUrl }}" class="wcc-week-nav-link no-print">&lt; Previous</a>
            <span class="wcc-sep no-print">&middot;</span>
            <strong class="wcc-week-label">{{ $rangeDisplay }}</strong>
            <span class="wcc-sep no-print">&middot;</span>
            <a href="{{ $nextWeekUrl }}" class="wcc-week-nav-link no-print">Next &gt;</a>
            @unless ($isCurrentWeek)
                <span class="wcc-sep no-print">&middot;</span>
                <a href="{{ $currentWeekUrl }}" class="wcc-week-today-link no-print">Current Week</a>
            @endunless
        </div>

        <div class="wcc-week-right">
            <span id="wccWeekPostedSummary"><strong id="wccCompletedCount">{{ $wccCompletedDays }}</strong>/{{ $wccTotalDays }} Posted (<span id="wccExecutionPct">{{ $wccProgressPct }}%</span>)</span>
            <span class="wcc-sep">&middot;</span>
            <span class="wcc-breakdown-text">
                <span id="wccReelsCount">{{ $weeklyStats['reels_count'] }}</span> Reels
                &middot; <span id="wccPostsCount">{{ $weeklyStats['posts_count'] }}</span> Posts
                &middot; <span id="wccStoriesCount">{{ $weeklyStats['stories_count'] }}</span> Stories
            </span>
        </div>
    </div>

    <div
        id="wccProgressTrack"
        class="wcc-progress-track"
        role="progressbar"
        aria-label="Weekly content plan posting progress"
        aria-valuenow="{{ $wccProgressPct }}"
        aria-valuemin="0"
        aria-valuemax="100"
    >
        <div
            id="wccProgressFill"
            class="wcc-progress-fill {{ $wccProgressStateClass }}"
            style="width: {{ $wccProgressPct }}%;"
        ></div>
    </div>

    {{-- HIDDEN-BY-DEFAULT STRATEGY & TIPS PLAIN-TEXT PANEL (Only Expands When Clicked) --}}
    @if ($hasWeekMeta || $canEdit)
        <div class="wcc-strategy-drawer d-none border-b border-white/10 pb-4 mb-3" id="wccStrategyBody">
            <div id="wccStrategyReadView" class="{{ !$hasWeekMeta && $canEdit ? 'd-none' : '' }}">
                <div class="wcc-strategy-columns">
                    <div>
                        <div class="wcc-plain-eyebrow">Strategy Objective</div>
                        <p class="wcc-plain-copy" id="wccStrategyObjectiveDisplay">{{ $weekMeta?->strategy_objective ?: '—' }}</p>
                    </div>
                    <div>
                        <div class="wcc-plain-eyebrow">Pro-Tips</div>
                        <div id="wccProTipsDisplay" class="wcc-plain-tips">
                            @forelse ($proTipsList as $tip)
                                <div class="wcc-plain-tip-line">
                                    <strong>{{ $tip['title'] }}:</strong> {{ $tip['body'] }}
                                </div>
                            @empty
                                <span class="wcc-muted-text">No pro-tips configured.</span>
                            @endforelse
                        </div>
                    </div>
                </div>

                <div class="wcc-strategy-hashtags-line">
                    <div class="wcc-hashtags-inline">
                        <span class="wcc-plain-eyebrow me-2">Hashtags</span>
                        <span id="wccHashtagsDisplay" class="wcc-hashtags-copy">{{ $weekMeta?->hashtags ?: '—' }}</span>
                    </div>
                    @if ($canEdit)
                        <button type="button" class="wcc-text-action no-print" id="wccEditStrategyBtn">Edit</button>
                    @endif
                </div>
            </div>

            @if ($canEdit)
                <div id="wccStrategyEditView" class="{{ !$hasWeekMeta ? '' : 'd-none' }} no-print">
                    <div class="wcc-strategy-columns">
                        <div>
                            <label class="wcc-plain-eyebrow" for="wccInputStrategyObjective">Strategy Objective</label>
                            <textarea
                                id="wccInputStrategyObjective"
                                class="wcc-flat-textarea js-wcc-autosize bg-transparent border-0 ring-0 focus:ring-0 focus:outline-none p-0 resize-none overflow-hidden w-full text-sm leading-relaxed"
                                rows="2"
                                placeholder="Weekly campaign focus, offer positioning, and Roman Urdu / English notes..."
                            >{{ $weekMeta?->strategy_objective }}</textarea>
                        </div>
                        <div>
                            <label class="wcc-plain-eyebrow" for="wccInputProTips">Pro-Tips (Title: Recommendation per line)</label>
                            <textarea
                                id="wccInputProTips"
                                class="wcc-flat-textarea js-wcc-autosize bg-transparent border-0 ring-0 focus:ring-0 focus:outline-none p-0 resize-none overflow-hidden w-full text-sm leading-relaxed"
                                rows="2"
                                placeholder="Pin Best Performers: Pin the 99 QAR Reel to top of profile"
                            >{{ $proTipsTextareaValue }}</textarea>
                        </div>
                    </div>

                    <div class="wcc-strategy-edit-bar">
                        <input
                            type="text"
                            id="wccInputHashtags"
                            class="wcc-url-line-input bg-transparent border-0 border-b border-white/10 focus:border-white/30 p-0 pb-1 text-xs w-full"
                            style="max-width: 520px;"
                            placeholder="#LaleenBeautySalon #DohaSalons #QatarBeauty #DohaHair #QatarOffers"
                            value="{{ $weekMeta?->hashtags }}"
                        >
                        <div class="d-flex align-items-center gap-3">
                            <button type="button" class="wcc-text-action" id="wccCancelStrategyBtn">Cancel</button>
                            <button type="button" class="wcc-text-action is-accent" id="wccSaveStrategyBtn">Save Strategy</button>
                        </div>
                    </div>
                </div>
            @endif
        </div>
    @endif

    {{-- READ-ONLY MONTHLY SLA BREACH FEEDBACK (Flat Hairline Only When Present) --}}
    @php
        $ccMonthBreaches = collect($monthLateReplyLogs ?? []);
        $ccWeekBreaches = collect($weekLateReplyLogs ?? []);
    @endphp
    @if ($ccMonthBreaches->isNotEmpty())
        <div class="wcc-sla-flat border-b border-white/10 pb-3 mb-2">
            <div class="wcc-sla-flat-title">
                Social Reply SLA Breaches ({{ $ccMonthBreaches->count() }} in {{ $lateRepliesMonthLabel ?? $weekStart->format('F Y') }}
                @if ($ccWeekBreaches->isNotEmpty())
                    &middot; {{ $ccWeekBreaches->count() }} this week
                @endif
                )
            </div>
            @foreach ($ccMonthBreaches as $breachLog)
                @php
                    $ccProofUrl = $breachLog->screenshotUrl();
                    $ccIncidentStr = $breachLog->incident_at
                        ? $breachLog->incident_at->copy()->setTimezone('Asia/Qatar')->format('d M Y, g:i A')
                        : '—';
                @endphp
                <div class="wcc-sla-flat-item">
                    <span>
                        <strong>{{ $ccIncidentStr }} (Doha)</strong>
                        @if (filled($breachLog->notes))
                            &mdash; {{ $breachLog->notes }}
                        @endif
                        <span class="wcc-muted-text">(Logged by {{ $breachLog->logger?->name ?? 'Admin' }})</span>
                    </span>
                    @if ($ccProofUrl && auth()->user()?->canView('kpis'))
                        <a href="{{ $ccProofUrl }}" target="_blank" rel="noopener" class="wcc-text-action">View Screenshot &nearr;</a>
                    @endif
                </div>
            @endforeach
        </div>
    @endif

    {{-- 2. BORDERLESS EDITORIAL 7-DAY TABLE --}}
    <div class="wcc-table-wrap">
        <table class="wcc-flat-table" id="wccDeliverablesTable">
            <thead>
                <tr class="border-b border-white/10">
                    <th class="wcc-th-day">Day &amp; Stories</th>
                    <th class="wcc-th-focus">Focus &amp; Format</th>
                    <th class="wcc-th-visual">Visual / Video Concept</th>
                    <th class="wcc-th-caption">Caption Hook &amp; CTA</th>
                    <th class="wcc-th-proof">Proof &amp; Status</th>
                </tr>
            </thead>
            <tbody id="wccTableBody">
                @foreach ($visibleDays as $dayMeta)
                    @php
                        $dayName = $dayMeta['day_name'];
                        $rowDate = $dayMeta['date'];
                        $rowDateStr = $dayMeta['date_str'];
                        $dayPlans = collect($daysGrouped->get($dayName) ?? []);
                        $isToday = $rowDateStr === $todayQatarStr;
                        $storiesCountForDay = (int) ($dailyStoryLogs[$rowDateStr] ?? 0);
                        $storiesPlanForDay = (string) ($dailyStoryPlans[$rowDateStr] ?? '');
                        $isStoryComplete = $storiesCountForDay >= $dailyStoriesTarget;
                    @endphp
                    @foreach ($dayPlans as $slotIndex => $plan)
                        @php
                            $isPrimarySlot = $slotIndex === 0;
                            $isLastInDay = $slotIndex === ($dayPlans->count() - 1);
                            $currentFormat = trim((string) ($plan->format ?? ''));
                            $isStoriesOnlyRow = $plan->isStoriesOnly($currentFormat !== '' ? $currentFormat : null);
                            $isStoryRow = !$isStoriesOnlyRow && $plan->isStoryFormat($currentFormat);
                            $isPostedRow = !$isStoriesOnlyRow && $plan->isCompleted();
                            $isOnTimeRow = $isPostedRow ? (bool) ($plan->on_time ?? true) : true;
                            $postedAtLabel = $plan->posted_at
                                ? $plan->posted_at->copy()->timezone('Asia/Qatar')->format('j M, g:i A')
                                : null;
                            $statusTooltip = $isPostedRow
                                ? ($isOnTimeRow
                                    ? ('Posted on ' . ($postedAtLabel ?: $rowDate->format('j M')) . ' (On Time)')
                                    : ('Posted late on ' . ($postedAtLabel ?: 'after due date') . ' (Scheduled ' . $rowDate->format('j M') . ')'))
                                : 'Click after pasting live URL to mark Posted';
                            $visualValue = $plan->effectiveVisualConcept();
                            $proofValue = $plan->effectiveProofUrl();
                            $activePlatforms = $plan->effectivePlatforms();
                        @endphp
                        <tr
                            class="wcc-day-row {{ $isLastInDay ? 'wcc-day-group-end' : 'wcc-day-slot-mid' }} {{ $isToday ? 'is-today' : '' }} {{ $isPrimarySlot ? 'is-primary-slot' : 'is-extra-slot' }} {{ $isStoriesOnlyRow ? 'is-stories-only' : '' }}"
                            data-plan-id="{{ $plan->id }}"
                            data-inline-url="{{ route('kpi.content-calendar.inline-update', $plan) }}"
                            data-toggle-url="{{ route('kpi.content-calendar.toggle-status', $plan) }}"
                            data-destroy-url="{{ route('kpi.content-calendar.destroy-item', $plan) }}"
                            data-day-name="{{ $dayName }}"
                            data-row-date="{{ $rowDateStr }}"
                            data-slot-index="{{ $slotIndex }}"
                        >
                            {{-- COL 1: DAY, 4-STORY TRACKER & STORIES PLAN --}}
                            <td class="py-5 align-top wcc-td-day">
                                @if ($isPrimarySlot)
                                    <div class="wcc-day-head">
                                        <div>
                                            <div class="wcc-day-name">{{ strtoupper($dayName) }}</div>
                                            <div class="wcc-day-sub">
                                                {{ $rowDate->format('d M') }}
                                                @if ($isToday)
                                                    <span class="wcc-today-dot">&middot; Today</span>
                                                @endif
                                            </div>
                                        </div>
                                    </div>

                                    {{-- DECOUPLED 4-STORY DAILY TRACKER (7 DAYS/WEEK) --}}
                                    <div
                                        class="wcc-story-tracker {{ $isStoryComplete ? 'is-complete' : '' }}"
                                        data-story-date="{{ $rowDateStr }}"
                                        data-story-count="{{ $storiesCountForDay }}"
                                        data-story-target="{{ $dailyStoriesTarget }}"
                                    >
                                        <div class="wcc-story-pills" role="group" aria-label="{{ $dayName }} Stories">
                                            @foreach ($storyPillNumbers as $pillNum)
                                                <button
                                                    type="button"
                                                    class="wcc-story-pill js-wcc-story-pill {{ $storiesCountForDay >= $pillNum ? 'is-filled' : '' }} {{ $isStoryComplete ? 'is-complete' : '' }}"
                                                    data-story-value="{{ $pillNum }}"
                                                    title="Log {{ $pillNum }}/{{ $dailyStoriesTarget }} stories for {{ $rowDate->format('d M') }}"
                                                    {{ $canEdit ? '' : 'disabled' }}
                                                >{{ $pillNum }}</button>
                                            @endforeach
                                        </div>
                                        <span class="wcc-story-count js-wcc-story-count">{{ $storiesCountForDay }}/{{ $dailyStoriesTarget }}</span>
                                    </div>

                                    {{-- EDITABLE DAILY STORIES PLAN (SHARED FOR REEL+STORIES, MULTI-REEL, AND STORIES-ONLY DAYS) --}}
                                    <textarea
                                        class="wcc-story-plan-input js-wcc-story-plan js-wcc-autosize bg-transparent border-0 ring-0 focus:ring-0 focus:outline-none p-0 resize-none overflow-hidden w-full"
                                        data-story-date="{{ $rowDateStr }}"
                                        rows="1"
                                        placeholder="Stories plan..."
                                        aria-label="{{ $dayName }} Stories Plan"
                                        {{ $canEdit ? '' : 'readonly' }}
                                    >{{ $storiesPlanForDay }}</textarea>

                                    @if ($canEdit)
                                        <button
                                            type="button"
                                            class="wcc-add-slot-btn js-wcc-add-slot no-print"
                                            data-day-name="{{ $dayName }}"
                                            title="Add another video or post on {{ $dayName }}"
                                        >+ Add Post</button>
                                    @endif
                                @else
                                    <div class="wcc-extra-slot-head">
                                        <span class="wcc-extra-slot-badge">Post #{{ $slotIndex + 1 }}</span>
                                        @if ($canEdit)
                                            <button
                                                type="button"
                                                class="wcc-remove-slot-btn js-wcc-remove-slot no-print"
                                                title="Remove extra post slot"
                                                aria-label="Remove {{ $dayName }} post #{{ $slotIndex + 1 }}"
                                            >&times; Remove</button>
                                        @endif
                                    </div>
                                @endif
                            </td>

                            {{-- COL 2: FOCUS, FORMAT & PLATFORMS --}}
                            <td class="py-5 align-top wcc-td-focus">
                                <input
                                    type="text"
                                    class="wcc-flat-focus wcc-feed-only js-wcc-text-field text-sm font-medium bg-transparent border-0 p-0 focus:ring-0 focus:outline-none w-full"
                                    data-field="focus"
                                    value="{{ $plan->focus }}"
                                    placeholder="Topic or offer..."
                                    aria-label="{{ $dayName }} Focus"
                                    {{ $canEdit ? '' : 'readonly' }}
                                >

                                <div class="wcc-format-wrap">
                                    @if ($canEdit)
                                        <select
                                            class="wcc-flat-select js-wcc-format bg-transparent border-0 p-0 pr-4 text-xs opacity-75 hover:opacity-100 focus:ring-0 cursor-pointer"
                                            data-field="format"
                                            aria-label="{{ $dayName }} Format"
                                        >
                                            <option value="">Format</option>
                                            @foreach ($presetFormats as $fmtOption)
                                                <option value="{{ $fmtOption }}" @selected($currentFormat === $fmtOption)>{{ $fmtOption }}</option>
                                            @endforeach
                                            @if ($currentFormat !== '' && !in_array($currentFormat, $presetFormats, true))
                                                <option value="{{ $currentFormat }}" selected>{{ $currentFormat }}</option>
                                            @endif
                                        </select>
                                    @else
                                        <span class="text-xs opacity-75">{{ $currentFormat ?: '—' }}</span>
                                    @endif
                                </div>

                                {{-- COMPACT PLATFORM TOGGLES (IG · TT · FB) --}}
                                <div class="wcc-platform-row wcc-feed-only" role="group" aria-label="{{ $dayName }} Platforms">
                                    @foreach ($platformMap as $platKey => $platShort)
                                        @php $isPlatOn = in_array($platKey, $activePlatforms, true); @endphp
                                        <button
                                            type="button"
                                            class="wcc-plat-pill js-wcc-platform-pill {{ $isPlatOn ? 'is-active' : '' }}"
                                            data-platform="{{ $platKey }}"
                                            aria-pressed="{{ $isPlatOn ? 'true' : 'false' }}"
                                            {{ $canEdit ? '' : 'disabled' }}
                                        >{{ $platShort }}</button>
                                    @endforeach
                                </div>
                            </td>

                            {{-- COL 3: VISUAL / VIDEO CONCEPT --}}
                            <td class="py-5 align-top wcc-td-visual">
                                <span class="wcc-stories-only-dash">&mdash;</span>
                                <textarea
                                    class="wcc-flat-textarea wcc-feed-only js-wcc-text-field js-wcc-autosize bg-transparent border-0 ring-0 focus:ring-0 focus:outline-none p-0 resize-none overflow-hidden w-full text-sm leading-relaxed"
                                    data-field="visual_concept"
                                    rows="1"
                                    placeholder="Visual or video concept..."
                                    aria-label="{{ $dayName }} Visual Concept"
                                    {{ $canEdit ? '' : 'readonly' }}
                                >{{ $visualValue }}</textarea>
                            </td>

                            {{-- COL 4: CAPTION HOOK & CTA --}}
                            <td class="py-5 align-top wcc-td-caption">
                                <span class="wcc-stories-only-dash">&mdash;</span>
                                <textarea
                                    class="wcc-flat-textarea wcc-feed-only js-wcc-text-field js-wcc-autosize js-wcc-caption-input bg-transparent border-0 ring-0 focus:ring-0 focus:outline-none p-0 resize-none overflow-hidden w-full text-sm leading-relaxed"
                                    data-field="caption_cta"
                                    rows="1"
                                    placeholder="Caption hook & CTA..."
                                    aria-label="{{ $dayName }} Caption Hook & CTA"
                                    {{ $canEdit ? '' : 'readonly' }}
                                >{{ $plan->caption_cta }}</textarea>

                                <button
                                    type="button"
                                    class="wcc-copy-caption wcc-feed-only js-wcc-copy-caption text-xs opacity-45 hover:opacity-100 mt-1.5 inline-block no-print"
                                    aria-label="Copy {{ $dayName }} caption"
                                >Copy caption</button>
                            </td>

                            {{-- COL 5: PROOF & ON-TIME STATUS --}}
                            <td class="py-5 align-top wcc-td-proof">
                                <span class="wcc-stories-only-badge">Stories Only</span>

                                <div class="wcc-status-line wcc-feed-only">
                                    <button
                                        type="button"
                                        class="wcc-plain-status js-wcc-status-btn {{ $isPostedRow ? ($isOnTimeRow ? 'is-posted is-on-time' : 'is-posted is-late') : '' }}"
                                        data-status="{{ $isPostedRow ? 'posted' : 'pending' }}"
                                        data-on-time="{{ $isOnTimeRow ? '1' : '0' }}"
                                        title="{{ $statusTooltip }}"
                                        {{ $canEdit ? '' : 'disabled' }}
                                    >{!! $isPostedRow ? ($isOnTimeRow ? '&#10003; On Time' : '&#10003; Late') : 'Pending' !!}</button>

                                    @if ($canEdit)
                                        <button
                                            type="button"
                                            class="wcc-story-inline js-wcc-story-btn {{ ($isStoryRow && !$isPostedRow) ? '' : 'd-none' }}"
                                            data-verified="{{ $plan->is_story_verified ? '1' : '0' }}"
                                            title="Mark 24h Story as Posted"
                                        >&middot; Mark Posted</button>
                                    @endif
                                </div>

                                <div class="wcc-url-line wcc-feed-only mt-2">
                                    <input
                                        type="url"
                                        class="wcc-url-line-input js-wcc-proof-input bg-transparent border-0 border-b border-white/10 focus:border-white/30 p-0 pb-1 text-xs w-full"
                                        data-field="proof_url"
                                        value="{{ $proofValue }}"
                                        placeholder="Paste live URL..."
                                        aria-label="{{ $dayName }} Live URL"
                                        {{ $canEdit ? '' : 'readonly' }}
                                    >
                                    <a
                                        href="{{ $proofValue ?: '#' }}"
                                        target="_blank"
                                        rel="noopener"
                                        class="wcc-open-url js-wcc-open-proof {{ filled($proofValue) ? '' : 'd-none' }} no-print"
                                        title="Open live post"
                                    >&nearr;</a>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                @endforeach
            </tbody>
        </table>
    </div>
</div>

{{-- MINIMALIST UPLOAD PDF MODAL --}}
@if ($canEdit)
    <div class="wcc-modal-backdrop d-none no-print" id="wccPdfModal" role="dialog" aria-modal="true" aria-labelledby="wccPdfModalTitle">
        <div class="wcc-modal-dialog">
            <div class="wcc-modal-head">
                <div>
                    <h2 class="wcc-modal-title" id="wccPdfModalTitle">Upload Plan PDF</h2>
                    <p class="wcc-modal-sub">Imports {{ $sliceDaysRangeLabel }} deliverables, strategy objective, pro-tips &amp; hashtags into <strong>{{ $rangeDisplay }}</strong>.</p>
                </div>
                <button type="button" class="wcc-modal-close" id="wccClosePdfModalBtn" aria-label="Close">&times;</button>
            </div>

            <form
                method="POST"
                action="{{ route('kpi.content-calendar.import-pdf') }}"
                enctype="multipart/form-data"
                id="wccPdfUploadForm"
            >
                @csrf
                <input type="hidden" name="week_start_date" value="{{ $displayStart->toDateString() }}">
                @if ($requestedSpecialistParam)
                    <input type="hidden" name="specialist" value="{{ $requestedSpecialistParam }}">
                @endif

                <label for="wccPdfFileInput" class="wcc-dropzone" id="wccDropzone">
                    <input
                        type="file"
                        id="wccPdfFileInput"
                        name="plan_pdf"
                        accept="application/pdf,.pdf"
                        class="wcc-file-hidden"
                        required
                    >
                    <div id="wccDropzoneIdle">
                        <div class="wcc-dropzone-title" id="wccSelectedFileName">Select or drop weekly plan PDF</div>
                        <div class="wcc-dropzone-hint">PDF up to 10 MB &middot; Preserves existing branch, assignee &amp; posted URLs</div>
                    </div>
                    <div class="d-none" id="wccDropzoneLoading">
                        <span class="wcc-spinner" aria-hidden="true"></span>
                        <div class="wcc-dropzone-title">Extracting 7-Day Plan...</div>
                        <div class="wcc-dropzone-hint">Parsing strategy, pro-tips, hashtags &amp; daily deliverables</div>
                    </div>
                </label>

                <label class="wcc-autodetect-row">
                    <input type="checkbox" name="auto_detect_week" value="1" checked>
                    <span>Auto-map to explicit calendar week if dates appear in PDF</span>
                </label>

                <div class="wcc-modal-error d-none" id="wccPdfModalError" role="alert"></div>

                <div class="wcc-modal-foot">
                    <button type="button" class="wcc-text-action" id="wccCancelPdfModalBtn">Cancel</button>
                    <button type="submit" class="wcc-upload-submit-btn" id="wccSubmitPdfBtn">Import PDF</button>
                </div>
            </form>
        </div>
    </div>

    @if ($hasWeekData)
        <div class="wcc-modal-backdrop d-none no-print" id="wccDeleteModal" role="dialog" aria-modal="true" aria-labelledby="wccDeleteModalTitle">
            <div class="wcc-modal-dialog" style="max-width: 430px;">
                <div class="wcc-modal-head">
                    <div>
                        <h2 class="wcc-modal-title" id="wccDeleteModalTitle">Delete Weekly Content Plan?</h2>
                    </div>
                    <button type="button" class="wcc-modal-close" id="wccCloseDeleteModalBtn" aria-label="Close">&times;</button>
                </div>

                <p class="wcc-modal-sub" style="margin-bottom: 18px;">
                    This will permanently clear all {{ $visibleDayCount }} daily {{ \Illuminate\Support\Str::plural('slot', $visibleDayCount) }}, captions, strategy notes, and hashtags for <strong>{{ $rangeDisplay }}</strong>. Other weeks and months will not be affected.
                </p>

                <form method="POST" action="{{ route('kpi.content-calendar.destroy-week') }}" id="wccDeleteWeekForm">
                    @csrf
                    @method('DELETE')
                    <input type="hidden" name="week_start_date" value="{{ $displayStart->toDateString() }}">
                    <input type="hidden" name="month" value="{{ $activeMonth }}">
                    @if ($requestedSpecialistParam)
                        <input type="hidden" name="specialist" value="{{ $requestedSpecialistParam }}">
                    @endif

                    <div class="wcc-modal-foot">
                        <button type="button" class="wcc-text-action" id="wccCancelDeleteModalBtn">Cancel</button>
                        <button type="submit" class="wcc-delete-confirm-btn" id="wccConfirmDeleteBtn">Delete Plan</button>
                    </div>
                </form>
            </div>
        </div>
    @endif
@endif

<div class="wcc-toast no-print" id="wccToast" role="status" aria-live="polite"></div>

<style>
    .wcc-flat-wrap {
        width: 100%;
        max-width: 100%;
        min-width: 0;
        color: #f8efe6;
    }

    /* Row 1: Page Title & Quiet Actions */
    .wcc-top-row {
        display: flex;
        align-items: baseline;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 12px;
        margin-bottom: 14px;
    }
    .wcc-page-title {
        font-size: 1.15rem;
        font-weight: 600;
        color: #f8efe6;
        letter-spacing: -0.01em;
        margin: 0;
    }
    .wcc-quiet-actions {
        display: inline-flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 10px;
    }
    .wcc-text-action {
        background: transparent;
        border: none;
        padding: 0;
        font-size: 0.8rem;
        font-weight: 500;
        color: #b8a29a;
        text-decoration: none;
        cursor: pointer;
        transition: color 0.15s ease;
    }
    .wcc-text-action:hover {
        color: #f8efe6;
    }
    .wcc-text-action.is-accent {
        color: #e5b8a8;
    }
    .wcc-text-action.is-accent:hover {
        color: #f8efe6;
    }
    .wcc-delete-plan-btn {
        background: transparent;
        border: 0;
        padding: 0;
        font-size: 0.75rem;
        font-weight: 500;
        color: rgba(255, 255, 255, 0.50);
        cursor: pointer;
        transition: color 0.15s ease;
    }
    .wcc-delete-plan-btn:hover {
        color: #fb7185;
    }
    .wcc-delete-confirm-btn {
        background: transparent;
        border: 0;
        border-bottom: 1px solid #fb7185;
        padding: 2px 0;
        font-size: 0.82rem;
        font-weight: 600;
        color: #fda4af;
        cursor: pointer;
        transition: color 0.15s ease, opacity 0.15s ease;
    }
    .wcc-delete-confirm-btn:hover:not(:disabled) {
        color: #fff;
    }
    .wcc-delete-confirm-btn:disabled {
        opacity: 0.5;
        cursor: wait;
    }
    .wcc-sep {
        color: rgba(255, 255, 255, 0.18);
        font-size: 0.78rem;
        user-select: none;
    }
    .wcc-save-indicator {
        font-size: 0.75rem;
        color: #9e8981;
        opacity: 0;
        transition: opacity 0.2s ease;
    }
    .wcc-save-indicator.is-visible {
        opacity: 1;
    }

    /* Flat Notices */
    .wcc-flat-notice {
        font-size: 0.8rem;
        padding: 0 0 10px 0;
        margin-bottom: 10px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.10);
    }
    .wcc-flat-notice.is-success {
        color: #6ee7b7;
    }
    .wcc-flat-notice.is-error {
        color: #fda4af;
    }

    /* Monthly Target Progress Bar (laleen-minimal-ui — open 3-column strip, zero nested boxes) */
    .wcc-monthly-strip {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 20px;
        padding: 14px 18px;
        margin-bottom: 18px;
        border-radius: 14px;
        background: linear-gradient(180deg, rgba(34, 22, 27, 0.90) 0%, rgba(21, 14, 18, 0.95) 100%);
        border: 1px solid rgba(229, 184, 168, 0.14);
    }
    @media (max-width: 768px) {
        .wcc-monthly-strip {
            grid-template-columns: 1fr;
            gap: 14px;
            padding: 14px 15px;
        }
    }
    .wcc-monthly-col {
        display: flex;
        flex-direction: column;
        gap: 7px;
        min-width: 0;
    }
    @media (min-width: 769px) {
        .wcc-monthly-col + .wcc-monthly-col {
            padding-left: 20px;
            border-left: 1px solid rgba(255, 255, 255, 0.06);
        }
    }
    .wcc-monthly-head {
        display: flex;
        align-items: baseline;
        justify-content: space-between;
        gap: 8px;
        flex-wrap: wrap;
    }
    .wcc-monthly-label {
        font-size: 0.72rem;
        font-weight: 500;
        text-transform: uppercase;
        letter-spacing: 0.05em;
        color: #9e8981;
    }
    .wcc-monthly-value {
        font-size: 0.8rem;
        color: #b8a29a;
        font-variant-numeric: tabular-nums;
    }
    .wcc-monthly-value strong {
        color: #f8efe6;
        font-weight: 600;
    }
    .wcc-monthly-sub {
        font-size: 0.73rem;
        color: #8a756e;
        margin-left: 3px;
    }
    .wcc-mini-track {
        width: 100%;
        height: 4px;
        border-radius: 9999px;
        background: rgba(255, 255, 255, 0.08);
        overflow: hidden;
    }
    .wcc-mini-fill {
        height: 100%;
        border-radius: 9999px;
        transition: width 400ms cubic-bezier(0.22, 1, 0.36, 1), background-color 250ms ease;
    }
    .wcc-mini-fill.is-in-progress {
        background: #DDA29E;
    }
    .wcc-mini-fill.is-complete {
        background: #6ee7b7;
    }
    .wcc-mini-fill.is-empty {
        background: transparent;
    }

    /* Row 2: Flat Week & Execution Summary + Minimalist Progress Bar */
    .wcc-week-strip {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 12px;
        padding-bottom: 0;
        margin-bottom: 0;
    }
    .wcc-week-left,
    .wcc-week-right {
        display: inline-flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
        font-size: 0.82rem;
        color: #9e8981;
    }
    .wcc-week-right {
        font-variant-numeric: tabular-nums;
    }
    .wcc-week-label {
        color: #f8efe6;
        font-weight: 600;
        font-size: 0.86rem;
    }
    .wcc-week-nav-link {
        color: #9e8981;
        text-decoration: none;
        transition: color 0.15s ease;
    }
    .wcc-week-nav-link:hover {
        color: #f8efe6;
    }
    .wcc-week-today-link {
        color: #e5b8a8;
        font-size: 0.76rem;
        text-decoration: none;
    }
    .wcc-week-today-link:hover {
        color: #f8efe6;
    }
    .wcc-week-right strong,
    #wccExecutionPct {
        color: #f8efe6;
        font-weight: 600;
        font-variant-numeric: tabular-nums;
    }
    .wcc-breakdown-text {
        color: #8a756e;
    }

    /* Full-Width Content Plan Posting Progress Bar (laleen-minimal-ui) */
    .wcc-progress-track {
        width: 100%;
        height: 8px;
        margin-top: 12px;
        margin-bottom: 20px;
        border-radius: 9999px;
        background: rgba(255, 255, 255, 0.08);
        overflow: hidden;
    }
    .wcc-progress-fill {
        height: 100%;
        border-radius: 9999px;
        transition: width 500ms cubic-bezier(0.22, 1, 0.36, 1), background-color 300ms ease;
    }
    .wcc-progress-fill.is-in-progress {
        background: #DDA29E;
    }
    .wcc-progress-fill.is-complete {
        background: #6ee7b7;
    }
    .wcc-progress-fill.is-empty {
        background: transparent;
    }

    /* Hidden-by-Default Plain Strategy Block */
    .wcc-strategy-drawer {
        padding-top: 12px;
        padding-bottom: 16px;
        margin-bottom: 8px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.10);
    }
    .wcc-strategy-columns {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
        gap: 24px;
    }
    .wcc-plain-eyebrow {
        display: block;
        font-size: 0.7rem;
        font-weight: 500;
        text-transform: uppercase;
        letter-spacing: 0.06em;
        color: #9e8981;
        margin-bottom: 4px;
    }
    .wcc-plain-copy {
        font-size: 0.84rem;
        line-height: 1.6;
        color: #d8c7c0;
        white-space: pre-line;
        margin: 0;
    }
    .wcc-plain-tips {
        display: flex;
        flex-direction: column;
        gap: 4px;
        font-size: 0.83rem;
        line-height: 1.55;
        color: #d8c7c0;
    }
    .wcc-plain-tip-line strong {
        color: #f8efe6;
        font-weight: 500;
    }
    .wcc-strategy-hashtags-line {
        display: flex;
        align-items: baseline;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 12px;
        margin-top: 12px;
    }
    .wcc-hashtags-inline {
        display: flex;
        align-items: baseline;
        flex-wrap: wrap;
        gap: 8px;
    }
    .wcc-hashtags-copy {
        font-size: 0.8rem;
        color: #b8a29a;
    }
    .wcc-strategy-edit-bar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 14px;
        margin-top: 12px;
    }

    /* Flat SLA Strip */
    .wcc-sla-flat {
        padding: 8px 0 12px 0;
        border-bottom: 1px solid rgba(255, 255, 255, 0.10);
        font-size: 0.79rem;
    }
    .wcc-sla-flat-title {
        color: #fda4af;
        font-weight: 600;
        margin-bottom: 4px;
    }
    .wcc-sla-flat-item {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 8px;
        color: #d8c7c0;
        padding: 2px 0;
    }
    .wcc-muted-text {
        color: #8a756e;
    }

    /* Borderless Editorial 7-Day Table */
    .wcc-table-wrap {
        width: 100%;
        max-width: 100%;
        overflow-x: visible;
    }
    @media (max-width: 900px) {
        .layout-page,
        .content-wrapper,
        .container-xxl {
            min-width: 0 !important;
            max-width: 100vw !important;
            overflow-x: hidden !important;
        }
        .wcc-flat-wrap {
            overflow-x: hidden;
        }
        .wcc-table-wrap {
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
        }
    }

    .wcc-flat-table {
        width: 100%;
        border-collapse: collapse;
        table-layout: fixed;
    }
    @media (max-width: 900px) {
        .wcc-flat-table {
            min-width: 820px;
        }
    }

    .wcc-flat-table thead th {
        text-align: left;
        font-size: 0.75rem;
        font-weight: 500;
        color: #9e8981;
        padding: 10px 18px 10px 0;
        border-bottom: 1px solid rgba(255, 255, 255, 0.10);
        white-space: nowrap;
    }
    .wcc-flat-table thead th:last-child,
    .wcc-flat-table tbody td:last-child {
        padding-right: 0;
    }

    .wcc-th-day { width: 21%; }
    .wcc-th-focus { width: 18%; }
    .wcc-th-visual { width: 23%; }
    .wcc-th-caption { width: 23%; }
    .wcc-th-proof { width: 15%; }

    .wcc-flat-table tbody tr.wcc-day-group-end {
        border-bottom: 1px solid rgba(255, 255, 255, 0.10);
    }
    .wcc-flat-table tbody tr.wcc-day-slot-mid {
        border-bottom: 1px dashed rgba(255, 255, 255, 0.06);
    }
    .wcc-flat-table tbody td {
        padding: 18px 16px 18px 0;
        vertical-align: top;
        color: #f8efe6;
    }
    .wcc-flat-table tbody tr.is-extra-slot td {
        padding-top: 12px;
        padding-bottom: 16px;
    }

    /* Column 1: Day, 4-Story Daily Tracker & Multi-Slot Controls */
    .wcc-day-name {
        font-size: 0.76rem;
        font-weight: 600;
        letter-spacing: 0.05em;
        color: #f8efe6;
    }
    .wcc-day-sub {
        font-size: 0.75rem;
        color: #8a756e;
        margin-top: 1px;
        font-variant-numeric: tabular-nums;
    }
    .wcc-today-dot {
        color: #e5b8a8;
        font-weight: 500;
    }

    .wcc-story-tracker {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        margin-top: 8px;
        flex-wrap: wrap;
    }
    .wcc-story-pills {
        display: inline-flex;
        align-items: center;
        gap: 3px;
    }
    .wcc-story-pill {
        width: 20px;
        height: 20px;
        padding: 0;
        border-radius: 5px;
        border: 1px solid rgba(255, 255, 255, 0.14);
        background: rgba(255, 255, 255, 0.03);
        color: #8a756e;
        font-size: 0.68rem;
        font-weight: 600;
        line-height: 1;
        cursor: pointer;
        font-variant-numeric: tabular-nums;
        transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease;
    }
    .wcc-story-pill:hover:not(:disabled) {
        border-color: rgba(229, 184, 168, 0.45);
        color: #f8efe6;
    }
    .wcc-story-pill.is-filled {
        background: rgba(229, 184, 168, 0.22);
        border-color: rgba(229, 184, 168, 0.55);
        color: #f8efe6;
    }
    .wcc-story-pill.is-filled.is-complete {
        background: rgba(110, 231, 183, 0.18);
        border-color: rgba(110, 231, 183, 0.55);
        color: #6ee7b7;
    }
    .wcc-story-pill:disabled {
        cursor: default;
        opacity: 0.7;
    }
    .wcc-story-count {
        font-size: 0.7rem;
        font-weight: 600;
        color: #8a756e;
        font-variant-numeric: tabular-nums;
    }
    .wcc-story-tracker.is-complete .wcc-story-count {
        color: #6ee7b7;
    }

    /* Borderless Auto-Growing Daily Stories Plan Textarea */
    .wcc-story-plan-input {
        display: block;
        width: 100%;
        min-height: 20px;
        margin-top: 8px !important;
        padding: 0 0 3px 0 !important;
        background: transparent !important;
        border: 0 !important;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06) !important;
        border-radius: 0 !important;
        box-shadow: none !important;
        outline: none !important;
        resize: none !important;
        overflow: hidden !important;
        scrollbar-width: none !important;
        -ms-overflow-style: none !important;
        color: #d8c7c0;
        font-size: 0.77rem;
        line-height: 1.5;
        transition: border-color 0.15s ease, color 0.15s ease;
    }
    .wcc-story-plan-input:focus {
        border-bottom-color: rgba(229, 184, 168, 0.42) !important;
        color: #f8efe6;
    }
    .wcc-story-plan-input::placeholder {
        color: #705d57;
    }
    .wcc-story-plan-input::-webkit-scrollbar,
    .wcc-story-plan-input::-webkit-resizer {
        display: none !important;
        width: 0 !important;
        height: 0 !important;
    }

    /* "No Reel (Stories Only)" Row State — Clean & Uncluttered */
    .wcc-format-wrap {
        margin-top: 6px;
    }
    .wcc-day-row.is-stories-only .wcc-format-wrap {
        margin-top: 0;
    }
    .wcc-day-row.is-stories-only .wcc-feed-only {
        display: none !important;
    }
    .wcc-stories-only-dash {
        display: none;
        font-size: 0.85rem;
        color: rgba(158, 137, 129, 0.42);
        user-select: none;
    }
    .wcc-day-row.is-stories-only .wcc-stories-only-dash {
        display: inline-block;
    }
    .wcc-stories-only-badge {
        display: none;
        align-items: center;
        padding: 3px 9px;
        border-radius: 9999px;
        background: rgba(212, 163, 115, 0.12);
        border: 1px solid rgba(212, 163, 115, 0.28);
        color: #d4a373;
        font-size: 0.72rem;
        font-weight: 500;
        letter-spacing: 0.01em;
        white-space: nowrap;
    }
    .wcc-day-row.is-stories-only .wcc-stories-only-badge {
        display: inline-flex;
    }

    .wcc-add-slot-btn {
        display: inline-block;
        margin-top: 8px;
        padding: 0;
        background: transparent;
        border: 0;
        font-size: 0.72rem;
        font-weight: 500;
        color: #e5b8a8;
        opacity: 0.8;
        cursor: pointer;
        transition: opacity 0.15s ease, color 0.15s ease;
    }
    .wcc-add-slot-btn:hover {
        opacity: 1;
        color: #f8efe6;
    }
    .wcc-extra-slot-head {
        display: flex;
        align-items: center;
        flex-wrap: nowrap;
        white-space: nowrap;
        gap: 6px;
        margin-bottom: 4px;
    }
    .wcc-extra-slot-badge {
        font-size: 0.69rem;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.05em;
        color: #9e8981;
    }
    .wcc-remove-slot-btn {
        background: transparent;
        border: 0;
        padding: 0;
        font-size: 0.71rem;
        color: rgba(253, 164, 175, 0.7);
        cursor: pointer;
        transition: color 0.15s ease;
    }
    .wcc-remove-slot-btn:hover {
        color: #fda4af;
    }

    /* Compact Platform Toggles (IG · TT · FB) */
    .wcc-platform-row {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        margin-top: 7px;
    }
    .wcc-plat-pill {
        padding: 2px 6px;
        border-radius: 4px;
        border: 1px solid rgba(255, 255, 255, 0.10);
        background: transparent;
        color: #7c6963;
        font-size: 0.65rem;
        font-weight: 600;
        letter-spacing: 0.04em;
        line-height: 1.3;
        cursor: pointer;
        transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease;
    }
    .wcc-plat-pill:hover:not(:disabled) {
        border-color: rgba(229, 184, 168, 0.40);
        color: #d8c7c0;
    }
    .wcc-plat-pill.is-active {
        background: rgba(229, 184, 168, 0.16);
        border-color: rgba(229, 184, 168, 0.42);
        color: #e5b8a8;
    }
    .wcc-plat-pill:disabled {
        cursor: default;
        opacity: 0.7;
    }

    .wcc-select-stack {
        display: flex;
        flex-direction: column;
        align-items: flex-start;
        gap: 3px;
        margin-top: 8px;
    }

    /* Borderless Inline Selects (Identical to R&D & Sourcing) */
    .wcc-flat-select {
        background-color: transparent !important;
        border: 0 !important;
        box-shadow: none !important;
        outline: none !important;
        border-radius: 0 !important;
        color: #d8c7c0;
        font-size: 0.76rem;
        line-height: 1.4;
        padding: 0 14px 0 0 !important;
        max-width: 100%;
        opacity: 0.75;
        cursor: pointer;
        transition: opacity 0.15s ease, color 0.15s ease;
    }
    .wcc-flat-select:hover,
    .wcc-flat-select:focus {
        opacity: 1;
        color: #f8efe6;
    }
    .wcc-flat-select option {
        background-color: #191115;
        color: #f8efe6;
    }

    /* Column 2: Bold Borderless Focus */
    .wcc-flat-focus {
        background: transparent !important;
        border: 0 !important;
        box-shadow: none !important;
        outline: none !important;
        padding: 0 !important;
        color: #f8efe6;
        font-size: 0.875rem;
        font-weight: 500;
        line-height: 1.45;
        width: 100%;
    }
    .wcc-flat-focus::placeholder {
        color: #6e5c56;
        font-weight: 400;
    }

    /* Column 3 & 4: Full-Height Borderless Auto-Sizing Textareas (Zero Scrollbars, Zero Resize Handles) */
    .wcc-flat-textarea {
        background: transparent !important;
        border: 0 !important;
        box-shadow: none !important;
        outline: none !important;
        padding: 0 !important;
        margin: 0 !important;
        width: 100%;
        min-height: 22px;
        resize: none !important;
        overflow: hidden !important;
        scrollbar-width: none !important;
        -ms-overflow-style: none !important;
        color: #d8c7c0;
        font-size: 0.855rem;
        line-height: 1.625;
        display: block;
    }
    .wcc-flat-textarea:focus {
        color: #f8efe6;
    }
    .wcc-flat-textarea::placeholder {
        color: #6e5c56;
    }
    .wcc-flat-textarea::-webkit-scrollbar,
    .wcc-flat-textarea::-webkit-resizer {
        display: none !important;
        width: 0 !important;
        height: 0 !important;
    }

    .wcc-copy-caption {
        background: transparent;
        border: 0;
        padding: 0;
        margin-top: 6px;
        font-size: 0.74rem;
        color: #d8c7c0;
        opacity: 0.45;
        cursor: pointer;
        transition: opacity 0.15s ease, color 0.15s ease;
    }
    .wcc-copy-caption:hover {
        opacity: 1;
        color: #f8efe6;
    }

    /* Column 5: Minimalist Proof & Status */
    .wcc-status-line {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 6px;
        line-height: 1.4;
    }
    .wcc-plain-status {
        background: transparent !important;
        border: 0 !important;
        box-shadow: none !important;
        padding: 0 !important;
        font-size: 0.8rem;
        font-weight: 400;
        color: #8a756e;
        cursor: pointer;
        transition: color 0.15s ease;
    }
    .wcc-plain-status:hover:not(:disabled) {
        color: #d8c7c0;
    }
    .wcc-plain-status.is-posted,
    .wcc-plain-status.is-on-time {
        color: #6ee7b7;
        font-weight: 500;
    }
    .wcc-plain-status.is-late {
        color: #d4a373;
        font-weight: 500;
    }
    .wcc-story-inline {
        background: transparent;
        border: 0;
        padding: 0;
        font-size: 0.75rem;
        color: #b8a29a;
        opacity: 0.75;
        cursor: pointer;
        transition: opacity 0.15s ease, color 0.15s ease;
    }
    .wcc-story-inline:hover {
        opacity: 1;
        color: #6ee7b7;
    }

    .wcc-url-line {
        display: flex;
        align-items: center;
        gap: 6px;
        margin-top: 8px;
    }
    .wcc-url-line-input {
        background: transparent !important;
        border: 0 !important;
        border-bottom: 1px solid rgba(255, 255, 255, 0.10) !important;
        border-radius: 0 !important;
        box-shadow: none !important;
        outline: none !important;
        padding: 0 0 4px 0 !important;
        font-size: 0.75rem;
        color: #d8c7c0;
        width: 100%;
        transition: border-color 0.15s ease, color 0.15s ease;
    }
    .wcc-url-line-input::placeholder {
        color: #6e5c56;
    }
    .wcc-url-line-input:focus {
        border-bottom-color: rgba(255, 255, 255, 0.32) !important;
        color: #f8efe6;
    }
    .wcc-open-url {
        color: #b8a29a;
        font-size: 0.78rem;
        text-decoration: none;
        flex-shrink: 0;
    }
    .wcc-open-url:hover {
        color: #f8efe6;
    }

    /* Minimalist PDF Modal */
    .wcc-modal-backdrop {
        position: fixed;
        inset: 0;
        z-index: 2050;
        background: rgba(12, 8, 10, 0.78);
        backdrop-filter: blur(3px);
        display: flex;
        align-items: center;
        justify-content: center;
        padding: 1rem;
    }
    .wcc-modal-dialog {
        width: 100%;
        max-width: 460px;
        background: #191115;
        border: 1px solid rgba(255, 255, 255, 0.10);
        border-radius: 8px;
        padding: 1.35rem 1.45rem;
        color: #f8efe6;
    }
    .wcc-modal-head {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 12px;
        margin-bottom: 14px;
    }
    .wcc-modal-title {
        font-size: 0.96rem;
        font-weight: 600;
        margin: 0 0 4px 0;
        color: #f8efe6;
    }
    .wcc-modal-sub {
        font-size: 0.77rem;
        color: #9e8981;
        margin: 0;
        line-height: 1.45;
    }
    .wcc-modal-close {
        background: transparent;
        border: 0;
        color: #9e8981;
        font-size: 1.3rem;
        line-height: 1;
        padding: 0;
        cursor: pointer;
    }
    .wcc-dropzone {
        display: block;
        border-top: 1px solid rgba(255, 255, 255, 0.10);
        border-bottom: 1px solid rgba(255, 255, 255, 0.10);
        padding: 1.4rem 0.75rem;
        text-align: center;
        cursor: pointer;
        transition: border-color 0.15s ease;
    }
    .wcc-dropzone:hover,
    .wcc-dropzone.is-dragover {
        border-color: rgba(229, 184, 168, 0.45);
    }
    .wcc-file-hidden {
        position: absolute;
        width: 1px;
        height: 1px;
        opacity: 0;
        pointer-events: none;
    }
    .wcc-dropzone-title {
        font-size: 0.84rem;
        font-weight: 500;
        color: #f8efe6;
        margin-bottom: 3px;
    }
    .wcc-dropzone-hint {
        font-size: 0.73rem;
        color: #8a756e;
    }
    .wcc-spinner {
        display: inline-block;
        width: 18px;
        height: 18px;
        border: 2px solid rgba(229, 184, 168, 0.22);
        border-top-color: #e5b8a8;
        border-radius: 50%;
        animation: wccSpin 0.75s linear infinite;
        margin-bottom: 6px;
    }
    @keyframes wccSpin {
        to { transform: rotate(360deg); }
    }
    .wcc-autodetect-row {
        display: flex;
        align-items: center;
        gap: 8px;
        font-size: 0.75rem;
        color: #9e8981;
        margin-top: 12px;
        cursor: pointer;
    }
    .wcc-modal-error {
        margin-top: 10px;
        font-size: 0.77rem;
        color: #fda4af;
    }
    .wcc-modal-foot {
        display: flex;
        align-items: center;
        justify-content: flex-end;
        gap: 16px;
        margin-top: 16px;
    }
    .wcc-upload-submit-btn {
        background: transparent;
        border: 0;
        border-bottom: 1px solid #e5b8a8;
        padding: 2px 0;
        font-size: 0.82rem;
        font-weight: 600;
        color: #f8efe6;
        cursor: pointer;
    }
    .wcc-upload-submit-btn:disabled {
        opacity: 0.5;
        cursor: wait;
    }

    /* Subtle Bottom Toast */
    .wcc-toast {
        position: fixed;
        right: 1.25rem;
        bottom: 1.25rem;
        z-index: 2100;
        padding: 6px 12px;
        background: #191115;
        border-bottom: 1px solid rgba(229, 184, 168, 0.45);
        color: #f8efe6;
        font-size: 0.77rem;
        opacity: 0;
        transform: translateY(6px);
        pointer-events: none;
        transition: opacity 0.16s ease, transform 0.16s ease;
    }
    .wcc-toast.is-visible {
        opacity: 1;
        transform: translateY(0);
    }
    .wcc-toast.is-error {
        border-bottom-color: #fda4af;
        color: #fda4af;
    }

    @media print {
        .no-print {
            display: none !important;
        }
        .wcc-flat-wrap,
        .wcc-flat-table tbody td,
        .wcc-flat-focus,
        .wcc-flat-textarea,
        .wcc-flat-select,
        .wcc-url-line-input,
        .wcc-day-name,
        .wcc-week-label {
            color: #111 !important;
            background: transparent !important;
        }
        .wcc-week-strip,
        .wcc-flat-table thead th,
        .wcc-flat-table tbody tr {
            border-bottom-color: #ccc !important;
        }
        .wcc-progress-track {
            background: #e5e5e5 !important;
            print-color-adjust: exact;
            -webkit-print-color-adjust: exact;
        }
        .wcc-progress-fill.is-in-progress {
            background: #c98680 !important;
        }
        .wcc-progress-fill.is-complete {
            background: #10b981 !important;
        }
    }
</style>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')
        || '{{ csrf_token() }}';
    const currentWeek = @json($currentWeek);
    const visibleDayCount = @json($visibleDayCount);
    const activeMonthKey = @json($activeMonth);
    const activeEditorId = @json($activeEditorId);
    const metaUpdateUrl = @json(route('kpi.content-calendar.update-meta'));
    const dailyStoriesUrl = @json(route('kpi.content-calendar.daily-stories'));
    const addItemUrl = @json(route('kpi.content-calendar.add-item'));
    const canEditCalendar = @json($canEdit);
    const presetFormats = @json($presetFormats);
    const platformEntries = @json($platformMap);
    const tableBody = document.getElementById('wccTableBody');

    const toastEl = document.getElementById('wccToast');
    const saveIndicator = document.getElementById('wccSaveIndicator');
    let toastTimer = null;
    let saveTimer = null;

    function flashSaved(label = 'Saved') {
        if (!saveIndicator) return;
        saveIndicator.textContent = label;
        saveIndicator.classList.add('is-visible');
        clearTimeout(saveTimer);
        saveTimer = setTimeout(() => {
            saveIndicator.classList.remove('is-visible');
        }, 1600);
    }

    function showToast(message, isError = false) {
        if (!isError) {
            flashSaved(message);
            return;
        }
        if (!toastEl || !message) return;
        toastEl.textContent = message;
        toastEl.classList.toggle('is-error', Boolean(isError));
        toastEl.classList.add('is-visible');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => {
            toastEl.classList.remove('is-visible');
        }, 3000);
    }

    // Full-height auto-sizing textareas (zero scrollbars, zero cut-off lines)
    function autoResizeTextarea(el) {
        if (!el) return;
        el.style.height = 'auto';
        el.style.height = el.scrollHeight + 'px';
    }

    function autoResizeAllTextareas() {
        document.querySelectorAll('.js-wcc-autosize').forEach(autoResizeTextarea);
    }

    autoResizeAllTextareas();
    requestAnimationFrame(autoResizeAllTextareas);
    window.addEventListener('load', autoResizeAllTextareas);
    window.addEventListener('resize', autoResizeAllTextareas);
    if (document.fonts && document.fonts.ready) {
        document.fonts.ready.then(autoResizeAllTextareas);
    }

    document.querySelectorAll('.js-wcc-autosize').forEach((ta) => {
        ta.addEventListener('input', () => autoResizeTextarea(ta));
        ta.addEventListener('focus', () => autoResizeTextarea(ta));
    });

    function setBarState(fillEl, pct) {
        if (!fillEl) return;
        const clamped = Math.max(0, Math.min(100, Number.isFinite(pct) ? pct : 0));
        fillEl.style.width = clamped + '%';
        fillEl.classList.remove('is-complete', 'is-in-progress', 'is-empty');
        if (clamped >= 100) {
            fillEl.classList.add('is-complete');
        } else if (clamped > 0) {
            fillEl.classList.add('is-in-progress');
        } else {
            fillEl.classList.add('is-empty');
        }
    }

    function updateMonthlySummaryStrip(summary) {
        if (!summary) return;
        const vPosted = document.getElementById('wccMonthlyVideosPosted');
        const vTarget = document.getElementById('wccMonthlyVideosTarget');
        const vBar = document.getElementById('wccMonthlyVideosBar');
        const sTotal = document.getElementById('wccMonthlyStoriesTotal');
        const sExp = document.getElementById('wccMonthlyStoriesExpected');
        const sBar = document.getElementById('wccMonthlyStoriesBar');
        const oPct = document.getElementById('wccMonthlyOnTimePct');
        const oCnt = document.getElementById('wccMonthlyOnTimeCount');
        const oPlan = document.getElementById('wccMonthlyPlannedCount');
        const oBar = document.getElementById('wccMonthlyOnTimeBar');

        if (vPosted && typeof summary.videos_posted !== 'undefined') vPosted.textContent = summary.videos_posted;
        if (vTarget && typeof summary.videos_target !== 'undefined') vTarget.textContent = summary.videos_target;
        if (typeof summary.videos_pct !== 'undefined') setBarState(vBar, Number(summary.videos_pct));

        if (sTotal && typeof summary.stories_capped_total !== 'undefined') sTotal.textContent = summary.stories_capped_total;
        if (sExp && typeof summary.stories_expected_mtd !== 'undefined') sExp.textContent = summary.stories_expected_mtd;
        if (typeof summary.stories_pct !== 'undefined') setBarState(sBar, Number(summary.stories_pct));

        if (oPct && typeof summary.on_time_pct !== 'undefined') oPct.textContent = summary.on_time_pct + '%';
        if (oCnt && typeof summary.on_time_posted !== 'undefined') oCnt.textContent = summary.on_time_posted;
        if (oPlan && typeof summary.planned_count !== 'undefined') oPlan.textContent = summary.planned_count;
        if (typeof summary.on_time_pct !== 'undefined') setBarState(oBar, Number(summary.on_time_pct));
    }

    function updateWeeklyStatsBanner(stats) {
        if (!stats) return;
        const summaryEl = document.getElementById('wccWeekPostedSummary');
        const reelsEl = document.getElementById('wccReelsCount');
        const postsEl = document.getElementById('wccPostsCount');
        const storiesEl = document.getElementById('wccStoriesCount');
        const trackEl = document.getElementById('wccProgressTrack');
        const fillEl = document.getElementById('wccProgressFill');

        const rawTotal = typeof stats.total_days !== 'undefined' ? Number(stats.total_days) : visibleDayCount;
        const rawCompleted = typeof stats.completed_count !== 'undefined' ? Number(stats.completed_count) : 0;
        let clampedPct = 0;
        if (rawTotal > 0) {
            const computedPct = typeof stats.execution_pct !== 'undefined'
                ? Number(stats.execution_pct)
                : Math.round((rawCompleted / rawTotal) * 100);
            clampedPct = Math.max(0, Math.min(100, Number.isFinite(computedPct) ? computedPct : 0));
        }

        if (summaryEl) {
            summaryEl.innerHTML = `<strong id="wccCompletedCount">${rawCompleted}</strong>/${rawTotal} Posted (<span id="wccExecutionPct">${clampedPct}%</span>)`;
        }
        if (trackEl) {
            trackEl.setAttribute('aria-valuenow', String(clampedPct));
        }
        setBarState(fillEl, clampedPct);
        if (reelsEl && typeof stats.reels_count !== 'undefined') {
            reelsEl.textContent = stats.reels_count;
        }
        if (postsEl && typeof stats.posts_count !== 'undefined') {
            postsEl.textContent = stats.posts_count;
        }
        if (storiesEl && typeof stats.stories_count !== 'undefined') {
            storiesEl.textContent = stats.stories_count;
        }
    }

    function isStoriesOnlyValue(formatStr) {
        const clean = (formatStr || '').trim().toLowerCase();
        return clean.includes('no reel') || clean.includes('stories only');
    }

    function isStoryFormatValue(formatStr) {
        if (isStoriesOnlyValue(formatStr)) return false;
        return (formatStr || '').trim().toLowerCase().includes('story');
    }

    function syncRowUi(row, plan) {
        if (!row || !plan) return;
        const isStoriesOnly = Boolean(plan.is_stories_only) || isStoriesOnlyValue(plan.format);
        const isPosted = !isStoriesOnly && plan.status === 'posted';
        const isOnTime = plan.on_time !== false;

        row.classList.toggle('is-stories-only', isStoriesOnly);

        const statusBtn = row.querySelector('.js-wcc-status-btn');
        if (statusBtn) {
            statusBtn.dataset.status = isPosted ? 'posted' : 'pending';
            statusBtn.dataset.onTime = isOnTime ? '1' : '0';
            statusBtn.classList.toggle('is-posted', isPosted);
            statusBtn.classList.toggle('is-on-time', isPosted && isOnTime);
            statusBtn.classList.toggle('is-late', isPosted && !isOnTime);
            statusBtn.innerHTML = isPosted
                ? (isOnTime ? '&#10003; On Time' : '&#10003; Late')
                : 'Pending';
            statusBtn.title = isPosted
                ? (isOnTime
                    ? ('Posted on ' + (plan.posted_at_label || plan.date || '') + ' (On Time)')
                    : ('Posted late on ' + (plan.posted_at_label || '') + ' (Scheduled ' + (plan.date || '') + ')'))
                : 'Click after pasting live URL to mark Posted';
        }

        const proofInput = row.querySelector('.js-wcc-proof-input');
        const openLink = row.querySelector('.js-wcc-open-proof');
        if (proofInput && typeof plan.proof_url === 'string') {
            proofInput.value = plan.proof_url;
            proofInput.dataset.lastSaved = plan.proof_url;
        }
        if (openLink) {
            if (plan.proof_url && !isStoriesOnly) {
                openLink.href = plan.proof_url;
                openLink.classList.remove('d-none');
            } else {
                openLink.href = '#';
                openLink.classList.add('d-none');
            }
        }

        const storyBtn = row.querySelector('.js-wcc-story-btn');
        if (storyBtn) {
            storyBtn.classList.toggle('d-none', !(!isStoriesOnly && plan.is_story_format && !isPosted));
            storyBtn.dataset.verified = plan.is_story_verified ? '1' : '0';
        }

        if (Array.isArray(plan.platforms)) {
            row.querySelectorAll('.js-wcc-platform-pill').forEach((pill) => {
                const on = plan.platforms.includes(pill.dataset.platform);
                pill.classList.toggle('is-active', on);
                pill.setAttribute('aria-pressed', on ? 'true' : 'false');
            });
        }

        if (!isStoriesOnly) {
            requestAnimationFrame(() => {
                row.querySelectorAll('.js-wcc-autosize').forEach(autoResizeTextarea);
            });
        }
    }

    async function patchRow(row, payload) {
        const res = await fetch(row.dataset.inlineUrl, {
            method: 'PATCH',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': csrfToken,
            },
            body: JSON.stringify({
                ...payload,
                month_key: activeMonthKey,
                specialist_id: activeEditorId,
            }),
        });

        const data = await res.json().catch(() => ({}));
        if (!res.ok) {
            throw new Error(data.message || 'Unable to save update.');
        }

        syncRowUi(row, data.plan);
        updateWeeklyStatsBanner(data.weekly_stats);
        updateMonthlySummaryStrip(data.monthly_summary);
        return data;
    }

    function escapeHtml(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function refreshDayGroupBorders(dayName) {
        if (!tableBody) return;
        const rows = Array.from(tableBody.querySelectorAll(`.wcc-day-row[data-day-name="${dayName}"]`));
        rows.forEach((r, idx) => {
            const isLast = idx === rows.length - 1;
            r.classList.toggle('wcc-day-group-end', isLast);
            r.classList.toggle('wcc-day-slot-mid', !isLast);
            r.dataset.slotIndex = String(idx);
            const badge = r.querySelector('.wcc-extra-slot-badge');
            if (badge && idx > 0) {
                badge.textContent = `Post #${idx + 1}`;
            }
        });
    }

    function buildExtraSlotRowHtml(plan, slotIdx) {
        const dayName = plan.day_of_week;
        const formatOptsHtml = `<option value="">Format</option>` + presetFormats.map((f) =>
            `<option value="${escapeHtml(f)}" ${plan.format === f ? 'selected' : ''}>${escapeHtml(f)}</option>`
        ).join('');
        const activePlats = Array.isArray(plan.platforms) ? plan.platforms : ['instagram', 'tiktok', 'facebook'];
        const platHtml = Object.entries(platformEntries).map(([key, label]) => {
            const on = activePlats.includes(key);
            return `<button type="button" class="wcc-plat-pill js-wcc-platform-pill ${on ? 'is-active' : ''}" data-platform="${escapeHtml(key)}" aria-pressed="${on ? 'true' : 'false'}">${escapeHtml(label)}</button>`;
        }).join('');

        return `
            <tr
                class="wcc-day-row wcc-day-group-end is-extra-slot"
                data-plan-id="${plan.id}"
                data-inline-url="${escapeHtml(plan.inline_url)}"
                data-toggle-url="${escapeHtml(plan.toggle_url)}"
                data-destroy-url="${escapeHtml(plan.destroy_url)}"
                data-day-name="${escapeHtml(dayName)}"
                data-row-date="${escapeHtml(plan.date || '')}"
                data-slot-index="${slotIdx}"
            >
                <td class="py-5 align-top wcc-td-day">
                    <div class="wcc-extra-slot-head">
                        <span class="wcc-extra-slot-badge">Post #${slotIdx + 1}</span>
                        <button type="button" class="wcc-remove-slot-btn js-wcc-remove-slot no-print" title="Remove extra post slot">&times; Remove</button>
                    </div>
                </td>
                <td class="py-5 align-top wcc-td-focus">
                    <input type="text" class="wcc-flat-focus wcc-feed-only js-wcc-text-field text-sm font-medium bg-transparent border-0 p-0 focus:ring-0 focus:outline-none w-full" data-field="focus" value="${escapeHtml(plan.focus || '')}" placeholder="Topic or offer...">
                    <div class="wcc-format-wrap">
                        <select class="wcc-flat-select js-wcc-format bg-transparent border-0 p-0 pr-4 text-xs opacity-75 hover:opacity-100 focus:ring-0 cursor-pointer" data-field="format">${formatOptsHtml}</select>
                    </div>
                    <div class="wcc-platform-row wcc-feed-only" role="group">${platHtml}</div>
                </td>
                <td class="py-5 align-top wcc-td-visual">
                    <span class="wcc-stories-only-dash">&mdash;</span>
                    <textarea class="wcc-flat-textarea wcc-feed-only js-wcc-text-field js-wcc-autosize bg-transparent border-0 ring-0 focus:ring-0 focus:outline-none p-0 resize-none overflow-hidden w-full text-sm leading-relaxed" data-field="visual_concept" rows="1" placeholder="Visual or video concept..."></textarea>
                </td>
                <td class="py-5 align-top wcc-td-caption">
                    <span class="wcc-stories-only-dash">&mdash;</span>
                    <textarea class="wcc-flat-textarea wcc-feed-only js-wcc-text-field js-wcc-autosize js-wcc-caption-input bg-transparent border-0 ring-0 focus:ring-0 focus:outline-none p-0 resize-none overflow-hidden w-full text-sm leading-relaxed" data-field="caption_cta" rows="1" placeholder="Caption hook & CTA..."></textarea>
                    <button type="button" class="wcc-copy-caption wcc-feed-only js-wcc-copy-caption text-xs opacity-45 hover:opacity-100 mt-1.5 inline-block no-print">Copy caption</button>
                </td>
                <td class="py-5 align-top wcc-td-proof">
                    <span class="wcc-stories-only-badge">Stories Only</span>
                    <div class="wcc-status-line wcc-feed-only">
                        <button type="button" class="wcc-plain-status js-wcc-status-btn" data-status="pending" data-on-time="1">Pending</button>
                        <button type="button" class="wcc-story-inline js-wcc-story-btn d-none" data-verified="0">&middot; Mark Posted</button>
                    </div>
                    <div class="wcc-url-line wcc-feed-only mt-2">
                        <input type="url" class="wcc-url-line-input js-wcc-proof-input bg-transparent border-0 border-b border-white/10 focus:border-white/30 p-0 pb-1 text-xs w-full" data-field="proof_url" value="" placeholder="Paste live URL...">
                        <a href="#" target="_blank" rel="noopener" class="wcc-open-url js-wcc-open-proof d-none no-print" title="Open live post">&nearr;</a>
                    </div>
                </td>
            </tr>`;
    }

    function bindRowEvents(row) {
        if (!row || row.dataset.bound === '1') return;
        row.dataset.bound = '1';

        row.querySelectorAll('.js-wcc-autosize').forEach((ta) => {
            autoResizeTextarea(ta);
            ta.addEventListener('input', () => autoResizeTextarea(ta));
            ta.addEventListener('focus', () => autoResizeTextarea(ta));
        });

        row.querySelectorAll('.js-wcc-field').forEach((sel) => {
            sel.addEventListener('change', async () => {
                const field = sel.dataset.field;
                try {
                    await patchRow(row, { [field]: sel.value });
                    flashSaved('Saved');
                } catch (err) {
                    showToast(err.message, true);
                }
            });
        });

        row.querySelectorAll('.js-wcc-format').forEach((sel) => {
            sel.addEventListener('change', async () => {
                const statusBtn = row.querySelector('.js-wcc-status-btn');
                const storyBtn = row.querySelector('.js-wcc-story-btn');
                const isStoriesOnly = isStoriesOnlyValue(sel.value);
                const isPosted = !isStoriesOnly && statusBtn?.dataset.status === 'posted';
                row.classList.toggle('is-stories-only', isStoriesOnly);
                if (storyBtn) {
                    storyBtn.classList.toggle('d-none', !(!isStoriesOnly && isStoryFormatValue(sel.value) && !isPosted));
                }
                if (!isStoriesOnly) {
                    requestAnimationFrame(() => {
                        row.querySelectorAll('.js-wcc-autosize').forEach(autoResizeTextarea);
                    });
                }
                try {
                    await patchRow(row, { format: sel.value });
                    flashSaved(isStoriesOnly ? 'Stories Only' : 'Saved');
                } catch (err) {
                    showToast(err.message, true);
                }
            });
        });

        row.querySelectorAll('.js-wcc-platform-pill').forEach((pill) => {
            pill.addEventListener('click', async () => {
                if (pill.disabled) return;
                const allPills = Array.from(row.querySelectorAll('.js-wcc-platform-pill'));
                const willBeActive = !pill.classList.contains('is-active');
                const activeCount = allPills.filter((p) => p.classList.contains('is-active')).length;
                if (!willBeActive && activeCount <= 1) {
                    return; // Keep at least 1 platform active
                }
                pill.classList.toggle('is-active', willBeActive);
                pill.setAttribute('aria-pressed', willBeActive ? 'true' : 'false');
                const selectedPlatforms = allPills
                    .filter((p) => p.classList.contains('is-active'))
                    .map((p) => p.dataset.platform);
                try {
                    await patchRow(row, { platforms: selectedPlatforms });
                    flashSaved('Saved');
                } catch (err) {
                    showToast(err.message, true);
                }
            });
        });

        row.querySelectorAll('.js-wcc-text-field').forEach((input) => {
            input.dataset.lastSaved = input.value;
            if (input.tagName === 'INPUT') {
                input.addEventListener('keydown', (e) => {
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        input.blur();
                    }
                });
            }
            input.addEventListener('blur', async () => {
                if (input.readOnly) return;
                if (input.value === input.dataset.lastSaved) return;
                const field = input.dataset.field;
                try {
                    await patchRow(row, { [field]: input.value });
                    input.dataset.lastSaved = input.value;
                    flashSaved('Saved');
                } catch (err) {
                    showToast(err.message, true);
                }
            });
        });

        row.querySelectorAll('.js-wcc-proof-input').forEach((input) => {
            input.dataset.lastSaved = input.value;
            input.addEventListener('keydown', (e) => {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    input.blur();
                }
            });
            input.addEventListener('blur', async () => {
                if (input.readOnly) return;
                const trimmed = input.value.trim();
                if (trimmed === (input.dataset.lastSaved || '').trim()) return;
                try {
                    const data = await patchRow(row, { proof_url: trimmed });
                    input.dataset.lastSaved = data.plan?.proof_url || '';
                    flashSaved(data.plan?.status === 'posted' ? (data.plan?.on_time ? 'On Time' : 'Posted Late') : 'Saved');
                } catch (err) {
                    showToast(err.message, true);
                }
            });
        });

        row.querySelectorAll('.js-wcc-status-btn').forEach((btn) => {
            btn.addEventListener('click', async () => {
                const proofInput = row.querySelector('.js-wcc-proof-input');
                const formatSelect = row.querySelector('.js-wcc-format');
                try {
                    const res = await fetch(row.dataset.toggleUrl, {
                        method: 'PATCH',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                        },
                        body: JSON.stringify({
                            field: 'posted',
                            proof_url: proofInput ? proofInput.value.trim() : '',
                            format: formatSelect ? formatSelect.value : '',
                            month_key: activeMonthKey,
                            specialist_id: activeEditorId,
                        }),
                    });
                    const data = await res.json().catch(() => ({}));
                    if (!res.ok) {
                        throw new Error(data.message || 'Paste a live URL first to mark Posted.');
                    }
                    syncRowUi(row, data.plan);
                    updateWeeklyStatsBanner(data.weekly_stats);
                    updateMonthlySummaryStrip(data.monthly_summary);
                    flashSaved(data.plan?.status === 'posted' ? (data.plan?.on_time ? 'On Time' : 'Posted Late') : 'Pending');
                } catch (err) {
                    showToast(err.message, true);
                }
            });
        });

        row.querySelectorAll('.js-wcc-story-btn').forEach((btn) => {
            btn.addEventListener('click', async () => {
                const formatSelect = row.querySelector('.js-wcc-format');
                try {
                    const res = await fetch(row.dataset.toggleUrl, {
                        method: 'PATCH',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                        },
                        body: JSON.stringify({
                            field: 'story_verified',
                            is_story_verified: true,
                            format: formatSelect ? formatSelect.value : '',
                            month_key: activeMonthKey,
                            specialist_id: activeEditorId,
                        }),
                    });
                    const data = await res.json().catch(() => ({}));
                    if (!res.ok) {
                        throw new Error(data.message || 'Unable to verify story.');
                    }
                    syncRowUi(row, data.plan);
                    updateWeeklyStatsBanner(data.weekly_stats);
                    updateMonthlySummaryStrip(data.monthly_summary);
                    flashSaved('Story Posted');
                } catch (err) {
                    showToast(err.message, true);
                }
            });
        });

        row.querySelectorAll('.js-wcc-copy-caption').forEach((btn) => {
            btn.addEventListener('click', async () => {
                const ta = row.querySelector('.js-wcc-caption-input');
                const text = (ta?.value || '').trim();
                if (!text) {
                    showToast('No caption text to copy yet.', true);
                    return;
                }
                try {
                    await copyToClipboard(text);
                    btn.textContent = '✓ Copied';
                    setTimeout(() => { btn.textContent = 'Copy caption'; }, 1500);
                } catch (_) {
                    showToast('Could not copy caption.', true);
                }
            });
        });

        row.querySelectorAll('.js-wcc-remove-slot').forEach((btn) => {
            btn.addEventListener('click', async () => {
                const dayName = row.dataset.dayName;
                btn.disabled = true;
                try {
                    const res = await fetch(row.dataset.destroyUrl, {
                        method: 'DELETE',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                        },
                        body: JSON.stringify({
                            month_key: activeMonthKey,
                            specialist_id: activeEditorId,
                        }),
                    });
                    const data = await res.json().catch(() => ({}));
                    if (!res.ok) {
                        throw new Error(data.message || 'Unable to remove post slot.');
                    }
                    row.remove();
                    refreshDayGroupBorders(dayName);
                    updateWeeklyStatsBanner(data.weekly_stats);
                    updateMonthlySummaryStrip(data.monthly_summary);
                    flashSaved('Removed');
                } catch (err) {
                    btn.disabled = false;
                    showToast(err.message, true);
                }
            });
        });
    }

    // Bind all initial rows
    document.querySelectorAll('.wcc-day-row').forEach(bindRowEvents);

    // Editable Daily Stories Plan autosave on blur (preserves stories_count cleanly)
    document.querySelectorAll('.js-wcc-story-plan').forEach((ta) => {
        ta.dataset.lastSaved = ta.value;
        ta.addEventListener('blur', async () => {
            if (ta.readOnly) return;
            if (ta.value === ta.dataset.lastSaved) return;
            const dateStr = ta.dataset.storyDate;
            try {
                const res = await fetch(dailyStoriesUrl, {
                    method: 'PATCH',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrfToken,
                    },
                    body: JSON.stringify({
                        date: dateStr,
                        stories_plan: ta.value,
                        user_id: activeEditorId,
                        month_key: activeMonthKey,
                    }),
                });
                const data = await res.json().catch(() => ({}));
                if (!res.ok) {
                    throw new Error(data.message || 'Unable to save stories plan.');
                }
                ta.dataset.lastSaved = ta.value;
                flashSaved('Stories plan saved');
            } catch (err) {
                showToast(err.message, true);
            }
        });
    });

    // Decoupled 4-Story Daily Tracker (click pill k to set k; click active top pill k to decrement to k-1)
    document.querySelectorAll('.wcc-story-tracker').forEach((tracker) => {
        tracker.querySelectorAll('.js-wcc-story-pill').forEach((pill) => {
            pill.addEventListener('click', async () => {
                if (pill.disabled) return;
                const dateStr = tracker.dataset.storyDate;
                const currentCount = Number(tracker.dataset.storyCount || 0);
                const targetCount = Number(tracker.dataset.storyTarget || 4);
                const clickedVal = Number(pill.dataset.storyValue || 0);
                const nextCount = clickedVal === currentCount ? Math.max(0, clickedVal - 1) : clickedVal;

                try {
                    const res = await fetch(dailyStoriesUrl, {
                        method: 'PATCH',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                        },
                        body: JSON.stringify({
                            date: dateStr,
                            stories_count: nextCount,
                            user_id: activeEditorId,
                            month_key: activeMonthKey,
                        }),
                    });
                    const data = await res.json().catch(() => ({}));
                    if (!res.ok) {
                        throw new Error(data.message || 'Unable to update daily stories.');
                    }

                    const savedCount = Number(data.stories_count ?? nextCount);
                    const savedTarget = Number(data.daily_target ?? targetCount);
                    const isComplete = savedCount >= savedTarget;

                    tracker.dataset.storyCount = String(savedCount);
                    tracker.classList.toggle('is-complete', isComplete);
                    const countEl = tracker.querySelector('.js-wcc-story-count');
                    if (countEl) {
                        countEl.textContent = `${savedCount}/${savedTarget}`;
                    }
                    tracker.querySelectorAll('.js-wcc-story-pill').forEach((p) => {
                        const v = Number(p.dataset.storyValue || 0);
                        p.classList.toggle('is-filled', savedCount >= v);
                        p.classList.toggle('is-complete', isComplete);
                    });

                    updateMonthlySummaryStrip(data.monthly_summary);
                    flashSaved(`Stories ${savedCount}/${savedTarget}`);
                } catch (err) {
                    showToast(err.message, true);
                }
            });
        });
    });

    // "+ Add Post" button per day (multi-slot daily video/post planning)
    document.querySelectorAll('.js-wcc-add-slot').forEach((btn) => {
        btn.addEventListener('click', async () => {
            if (!canEditCalendar) return;
            const dayName = btn.dataset.dayName;
            btn.disabled = true;
            try {
                const res = await fetch(addItemUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrfToken,
                    },
                    body: JSON.stringify({
                        week_start_date: currentWeek,
                        day_of_week: dayName,
                        specialist_id: activeEditorId,
                        month_key: activeMonthKey,
                    }),
                });
                const data = await res.json().catch(() => ({}));
                if (!res.ok) {
                    throw new Error(data.message || 'Unable to add post slot.');
                }

                const existingDayRows = tableBody
                    ? Array.from(tableBody.querySelectorAll(`.wcc-day-row[data-day-name="${dayName}"]`))
                    : [];
                const lastDayRow = existingDayRows[existingDayRows.length - 1];
                if (lastDayRow && data.plan) {
                    const slotIdx = existingDayRows.length;
                    const tempTbody = document.createElement('tbody');
                    tempTbody.innerHTML = buildExtraSlotRowHtml(data.plan, slotIdx);
                    const newRow = tempTbody.firstElementChild;
                    if (newRow) {
                        lastDayRow.insertAdjacentElement('afterend', newRow);
                        bindRowEvents(newRow);
                        refreshDayGroupBorders(dayName);
                        newRow.querySelector('.js-wcc-text-field')?.focus();
                    }
                }

                updateWeeklyStatsBanner(data.weekly_stats);
                updateMonthlySummaryStrip(data.monthly_summary);
                flashSaved('Slot added');
            } catch (err) {
                showToast(err.message, true);
            } finally {
                btn.disabled = false;
            }
        });
    });

    // Clipboard helper
    async function copyToClipboard(text) {
        if (navigator.clipboard && window.isSecureContext) {
            await navigator.clipboard.writeText(text);
            return;
        }
        const ta = document.createElement('textarea');
        ta.value = text;
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        document.execCommand('copy');
        document.body.removeChild(ta);
    }

    // Strategy & Tips Toggle + Copy Hashtags + Inline Save
    const toggleStrategyBtn = document.getElementById('wccToggleStrategyBtn');
    const strategyBody = document.getElementById('wccStrategyBody');
    const copyHashtagsBtn = document.getElementById('wccCopyHashtagsBtn');
    const copyHashtagsSep = document.getElementById('wccCopyHashtagsSep');
    const editStrategyBtn = document.getElementById('wccEditStrategyBtn');
    const cancelStrategyBtn = document.getElementById('wccCancelStrategyBtn');
    const saveStrategyBtn = document.getElementById('wccSaveStrategyBtn');
    const readView = document.getElementById('wccStrategyReadView');
    const editView = document.getElementById('wccStrategyEditView');

    if (toggleStrategyBtn && strategyBody) {
        toggleStrategyBtn.addEventListener('click', () => {
            const isHidden = strategyBody.classList.toggle('d-none');
            toggleStrategyBtn.setAttribute('aria-expanded', String(!isHidden));
            toggleStrategyBtn.innerHTML = isHidden
                ? 'Strategy &amp; Tips &#9662;'
                : 'Strategy &amp; Tips &#9652;';
            if (!isHidden) {
                requestAnimationFrame(autoResizeAllTextareas);
            }
        });
    }

    if (copyHashtagsBtn) {
        copyHashtagsBtn.addEventListener('click', async () => {
            const tags = (copyHashtagsBtn.dataset.hashtags || '').trim();
            if (!tags) return;
            try {
                await copyToClipboard(tags);
                copyHashtagsBtn.textContent = '✓ Copied';
                setTimeout(() => { copyHashtagsBtn.textContent = 'Copy Hashtags'; }, 1500);
            } catch (_) {
                showToast('Could not copy hashtags.', true);
            }
        });
    }

    if (editStrategyBtn && readView && editView) {
        editStrategyBtn.addEventListener('click', () => {
            readView.classList.add('d-none');
            editView.classList.remove('d-none');
            requestAnimationFrame(autoResizeAllTextareas);
        });
    }

    if (cancelStrategyBtn && readView && editView) {
        cancelStrategyBtn.addEventListener('click', () => {
            editView.classList.add('d-none');
            readView.classList.remove('d-none');
        });
    }

    if (saveStrategyBtn) {
        saveStrategyBtn.addEventListener('click', async () => {
            const objective = document.getElementById('wccInputStrategyObjective')?.value || '';
            const proTipsRaw = document.getElementById('wccInputProTips')?.value || '';
            const hashtags = document.getElementById('wccInputHashtags')?.value || '';

            saveStrategyBtn.disabled = true;
            try {
                const res = await fetch(metaUpdateUrl, {
                    method: 'PATCH',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrfToken,
                    },
                    body: JSON.stringify({
                        week_start_date: currentWeek,
                        strategy_objective: objective,
                        pro_tips: proTipsRaw,
                        hashtags: hashtags,
                    }),
                });
                const data = await res.json().catch(() => ({}));
                if (!res.ok) {
                    throw new Error(data.message || 'Unable to save strategy.');
                }

                const meta = data.week_meta || {};
                const objDisp = document.getElementById('wccStrategyObjectiveDisplay');
                const tagsDisp = document.getElementById('wccHashtagsDisplay');
                const tipsContainer = document.getElementById('wccProTipsDisplay');

                if (objDisp) objDisp.textContent = meta.strategy_objective || '—';
                if (tagsDisp) tagsDisp.textContent = meta.hashtags || '—';
                if (copyHashtagsBtn) {
                    copyHashtagsBtn.dataset.hashtags = meta.hashtags || '';
                    copyHashtagsBtn.classList.toggle('d-none', !meta.hashtags);
                    copyHashtagsSep?.classList.toggle('d-none', !meta.hashtags);
                }
                if (tipsContainer) {
                    const tips = Array.isArray(meta.pro_tips) ? meta.pro_tips : [];
                    if (tips.length === 0) {
                        tipsContainer.innerHTML = '<span class="wcc-muted-text">No pro-tips configured.</span>';
                    } else {
                        tipsContainer.innerHTML = '';
                        tips.forEach((tip) => {
                            const div = document.createElement('div');
                            div.className = 'wcc-plain-tip-line';
                            const strong = document.createElement('strong');
                            strong.textContent = (tip.title || 'Pro-Tip') + ': ';
                            div.appendChild(strong);
                            div.appendChild(document.createTextNode(tip.body || ''));
                            tipsContainer.appendChild(div);
                        });
                    }
                }

                if (editView && readView) {
                    editView.classList.add('d-none');
                    readView.classList.remove('d-none');
                }
                flashSaved('Strategy saved');
            } catch (err) {
                showToast(err.message, true);
            } finally {
                saveStrategyBtn.disabled = false;
            }
        });
    }

    // Upload PDF Modal
    const pdfModal = document.getElementById('wccPdfModal');
    const openPdfBtn = document.getElementById('wccOpenPdfModalBtn');
    const closePdfBtn = document.getElementById('wccClosePdfModalBtn');
    const cancelPdfBtn = document.getElementById('wccCancelPdfModalBtn');
    const pdfForm = document.getElementById('wccPdfUploadForm');
    const pdfFileInput = document.getElementById('wccPdfFileInput');
    const selectedFileName = document.getElementById('wccSelectedFileName');
    const dropzone = document.getElementById('wccDropzone');
    const dropzoneIdle = document.getElementById('wccDropzoneIdle');
    const dropzoneLoading = document.getElementById('wccDropzoneLoading');
    const submitPdfBtn = document.getElementById('wccSubmitPdfBtn');
    const modalError = document.getElementById('wccPdfModalError');

    if (pdfModal && pdfModal.parentElement !== document.body) {
        document.body.appendChild(pdfModal);
    }
    if (toastEl && toastEl.parentElement !== document.body) {
        document.body.appendChild(toastEl);
    }

    function openPdfModal() {
        if (!pdfModal) return;
        if (modalError) {
            modalError.classList.add('d-none');
            modalError.textContent = '';
        }
        pdfModal.classList.remove('d-none');
    }

    function closePdfModal() {
        if (!pdfModal) return;
        pdfModal.classList.add('d-none');
    }

    openPdfBtn?.addEventListener('click', openPdfModal);
    closePdfBtn?.addEventListener('click', closePdfModal);
    cancelPdfBtn?.addEventListener('click', closePdfModal);
    pdfModal?.addEventListener('click', (e) => {
        if (e.target === pdfModal) closePdfModal();
    });

    pdfFileInput?.addEventListener('change', () => {
        const file = pdfFileInput.files?.[0];
        if (file && selectedFileName) {
            selectedFileName.textContent = file.name;
        }
    });

    if (dropzone && pdfFileInput) {
        ['dragenter', 'dragover'].forEach((evt) => {
            dropzone.addEventListener(evt, (e) => {
                e.preventDefault();
                dropzone.classList.add('is-dragover');
            });
        });
        ['dragleave', 'drop'].forEach((evt) => {
            dropzone.addEventListener(evt, (e) => {
                e.preventDefault();
                dropzone.classList.remove('is-dragover');
            });
        });
        dropzone.addEventListener('drop', (e) => {
            const files = e.dataTransfer?.files;
            if (files && files.length > 0) {
                pdfFileInput.files = files;
                if (selectedFileName) {
                    selectedFileName.textContent = files[0].name;
                }
            }
        });
    }

    pdfForm?.addEventListener('submit', async (e) => {
        e.preventDefault();
        if (!pdfFileInput?.files?.length) {
            if (modalError) {
                modalError.textContent = 'Please select a PDF file.';
                modalError.classList.remove('d-none');
            }
            return;
        }

        if (modalError) modalError.classList.add('d-none');
        dropzoneIdle?.classList.add('d-none');
        dropzoneLoading?.classList.remove('d-none');
        if (submitPdfBtn) submitPdfBtn.disabled = true;

        try {
            const formData = new FormData(pdfForm);
            const res = await fetch(pdfForm.action, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
                body: formData,
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok) {
                const errMsg = data.errors
                    ? Object.values(data.errors).flat().join(' ')
                    : (data.message || 'Failed to parse PDF plan.');
                throw new Error(errMsg);
            }

            flashSaved('Imported');
            autoResizeAllTextareas();
            window.location.href = data.redirect_url || window.location.href;
        } catch (err) {
            dropzoneLoading?.classList.add('d-none');
            dropzoneIdle?.classList.remove('d-none');
            if (submitPdfBtn) submitPdfBtn.disabled = false;
            if (modalError) {
                modalError.textContent = err.message;
                modalError.classList.remove('d-none');
            }
        }
    });

    // Weekly Reset Confirmation Modal
    const deleteModal = document.getElementById('wccDeleteModal');
    const openDeleteBtn = document.getElementById('wccOpenDeleteModalBtn');
    const closeDeleteBtn = document.getElementById('wccCloseDeleteModalBtn');
    const cancelDeleteBtn = document.getElementById('wccCancelDeleteModalBtn');
    const deleteForm = document.getElementById('wccDeleteWeekForm');
    const confirmDeleteBtn = document.getElementById('wccConfirmDeleteBtn');

    if (deleteModal && deleteModal.parentElement !== document.body) {
        document.body.appendChild(deleteModal);
    }

    function openDeleteModal() {
        if (!deleteModal) return;
        deleteModal.classList.remove('d-none');
    }

    function closeDeleteModal() {
        if (!deleteModal) return;
        deleteModal.classList.add('d-none');
    }

    openDeleteBtn?.addEventListener('click', openDeleteModal);
    closeDeleteBtn?.addEventListener('click', closeDeleteModal);
    cancelDeleteBtn?.addEventListener('click', closeDeleteModal);
    deleteModal?.addEventListener('click', (e) => {
        if (e.target === deleteModal) closeDeleteModal();
    });

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            if (deleteModal && !deleteModal.classList.contains('d-none')) {
                closeDeleteModal();
            }
            if (pdfModal && !pdfModal.classList.contains('d-none')) {
                closePdfModal();
            }
        }
    });

    deleteForm?.addEventListener('submit', () => {
        if (confirmDeleteBtn) {
            confirmDeleteBtn.disabled = true;
            confirmDeleteBtn.textContent = 'Deleting...';
        }
    });

    // Auto-fade top confirmation flash banner cleanly after 5 seconds if untouched
    document.querySelectorAll('.flash-msg').forEach((banner) => {
        let fadeTimer = null;
        const scheduleFade = () => {
            clearTimeout(fadeTimer);
            fadeTimer = setTimeout(() => {
                banner.classList.add('flash-hide');
                setTimeout(() => banner.remove(), 700);
            }, 5000);
        };
        scheduleFade();
        banner.addEventListener('mouseenter', () => clearTimeout(fadeTimer));
        banner.addEventListener('mouseleave', scheduleFade);
        banner.querySelector('.btn-close')?.addEventListener('click', () => {
            clearTimeout(fadeTimer);
            banner.remove();
        });
    });
});
</script>
@endsection
