@php
    $viewer = auth()->user();
    $isAdmin = $viewer !== null && $viewer->isAdmin();
    $canEdit = $viewer !== null
        && ($viewer->canEdit('operations') || $viewer->canEdit('kpis'))
        && ($viewer->isAdmin() || $viewer->isSocialMediaEditor() || ! $viewer->isSocialMediaAgent());

    $mc = $monthlyCalendar;
    $activeBrand = $mc['brand'];
    $brandMeta = $mc['brand_meta'];
    $brands = $mc['brands'];
    $brandStats = $mc['brand_stats'];
    $activeTab = in_array($activeTab ?? 'month', ['month', 'stories', 'reels'], true) ? $activeTab : 'month';
    $storyDays = $mc['story_days'] ?? [];
    $reels = $mc['reels'] ?? [];
    $calendarWeeks = $mc['calendar_weeks'] ?? [];
    $dayDetailsMap = $mc['day_details_map'] ?? [];
    $lastStoriesImport = $mc['last_stories_import'] ?? null;
    $lastReelsImport = $mc['last_reels_import'] ?? null;
    $reelsBlueprint = $mc['reels_blueprint'] ?? null;
    $storiesBlueprint = $mc['stories_blueprint'] ?? null;
    $storyRotationForBrand = is_array($storiesBlueprint?->weekly_master_rotation) ? $storiesBlueprint->weekly_master_rotation : null;
    $slotCategories = $mc['slot_categories'] ?? \App\Models\MonthlyStorySlot::categoriesForBrand($activeBrand, $storyRotationForBrand);
    $weeklyThemesByLabel = [];
    if ($storiesBlueprint && is_array($storiesBlueprint->weekly_themes)) {
        foreach ($storiesBlueprint->weekly_themes as $wt) {
            if (! empty($wt['week_label'])) {
                $weeklyThemesByLabel[strtolower(trim((string) $wt['week_label']))] = $wt;
            }
        }
    }
    $maxImportedSlots = ! empty($storyDays)
        ? max(array_map(static fn (array $d): int => (int) ($d['total_slots'] ?? 0), $storyDays))
        : 0;
    $storiesPerDay = $maxImportedSlots > 0
        ? $maxImportedSlots
        : (count($slotCategories) > 0 ? count($slotCategories) : (int) ($brandMeta['stories_per_day'] ?? 5));
    $availableMonths = $mc['available_months'] ?? [];
    $isRituals = $activeBrand === \App\Support\ContentCalendarBrand::RITUALS;
    $todayBrandStr = $mc['today_date'] ?? \Carbon\Carbon::now($brandMeta['timezone'] ?? 'Asia/Qatar')->toDateString();
    $execution = $mc['execution'] ?? [
        'today_date' => $todayBrandStr,
        'has_plan_items' => false,
        'total_month_items' => 0,
        'due_reels' => 0,
        'published_due_reels' => 0,
        'due_stories' => 0,
        'published_due_stories' => 0,
        'due_total' => 0,
        'published_due_total' => 0,
        'execution_pct' => 0,
        'status_key' => 'scheduled',
        'status_label' => 'No Plan',
    ];
    $hasPlanItems = (bool) ($execution['has_plan_items'] ?? ((int) ($execution['total_month_items'] ?? 0) > 0 || (int) ($execution['due_total'] ?? 0) > 0));
    $execPctVal = $execution['execution_pct'];
    $execPctText = $execPctVal === null
        ? '—'
        : (fmod((float) $execPctVal, 1.0) === 0.0
            ? number_format((float) $execPctVal, 0) . '%'
            : number_format((float) $execPctVal, 1) . '%');
    $execFillWidth = $execPctVal === null ? 0 : max(0, min(100, (float) $execPctVal));
    $execStatusKey = $execution['status_key'] ?? 'scheduled';
    $execStatusLabel = $execution['status_label'] ?? ($hasPlanItems ? 'Scheduled' : 'No Plan');

    $activeMonthCarbon = \Carbon\Carbon::createFromFormat('Y-m', $mc['active_month']);
    $activeMonthLabel = $activeMonthCarbon->format('M Y');
    $activeMonthFullLabel = $activeMonthCarbon->format('F Y');
    $activeMonthStart = $activeMonthCarbon->copy()->startOfMonth()->toDateString();
    $activeMonthEnd = $activeMonthCarbon->copy()->endOfMonth()->toDateString();
    $defaultManualDate = ! empty($mc['is_current_month']) ? $todayBrandStr : $activeMonthStart;

    $storyDates = collect($storyDays)->pluck('scheduled_date')->filter()->sort()->values();
    $storiesRangeStart = $storyDates->first();
    $storiesRangeEnd = $storyDates->last();
    $storiesTotalSlots = array_sum(array_map(static fn (array $d): int => (int) ($d['total_slots'] ?? 0), $storyDays));
    $storiesRangeLabel = ($storiesRangeStart && $storiesRangeEnd)
        ? (\Carbon\Carbon::parse($storiesRangeStart)->format('j M') . ' – ' . \Carbon\Carbon::parse($storiesRangeEnd)->format('j M Y'))
        : $activeMonthLabel;
    $storiesInMonth = collect($storyDays)->filter(fn ($d) => substr((string) ($d['scheduled_date'] ?? ''), 0, 7) === $mc['active_month']);
    $storiesInMonthDaysCount = $storiesInMonth->count();
    $storiesInMonthSlotsCount = (int) $storiesInMonth->sum(fn ($d) => (int) ($d['total_slots'] ?? 0));
    $storiesCrossesMonths = $storiesRangeStart && $storiesRangeEnd
        && (substr($storiesRangeStart, 0, 7) !== substr($storiesRangeEnd, 0, 7) || substr($storiesRangeStart, 0, 7) !== $mc['active_month']);

    $reelDates = collect($reels)->pluck('scheduled_date')->filter()->sort()->values();
    $reelsRangeStart = $reelDates->first();
    $reelsRangeEnd = $reelDates->last();
    $reelsRangeLabel = ($reelsRangeStart && $reelsRangeEnd)
        ? (\Carbon\Carbon::parse($reelsRangeStart)->format('j M') . ' – ' . \Carbon\Carbon::parse($reelsRangeEnd)->format('j M Y'))
        : $activeMonthLabel;
    $reelsInMonthCount = collect($reels)->filter(fn ($r) => substr((string) ($r['scheduled_date'] ?? ''), 0, 7) === $mc['active_month'])->count();
    $reelsCrossesMonths = $reelsRangeStart && $reelsRangeEnd
        && (substr($reelsRangeStart, 0, 7) !== substr($reelsRangeEnd, 0, 7) || substr($reelsRangeStart, 0, 7) !== $mc['active_month']);

    // Auto-expand Today if present in the Stories plan, otherwise Day 1 (index 0)
    $defaultExpandedDate = null;
    foreach ($storyDays as $sdItem) {
        if (($sdItem['scheduled_date'] ?? '') === $todayBrandStr) {
            $defaultExpandedDate = $todayBrandStr;
            break;
        }
    }
    if ($defaultExpandedDate === null && ! empty($storyDays)) {
        $defaultExpandedDate = $storyDays[0]['scheduled_date'] ?? null;
    }

    // Concise phase classifier for legacy Laleen Rituals 4-Story plans ("Pre-Launch" | "Launch")
    $classifyPhase = static function (?string $rawPhase, ?int $dayNumber = null): ?array {
        $clean = strtolower(trim((string) $rawPhase));
        if ($clean === '' || str_starts_with($clean, 'week ')) {
            return null;
        }
        if (str_contains($clean, 'phase 1') || str_contains($clean, 'pre-launch') || str_contains($clean, 'warm-up') || str_contains($clean, 'waitlist')) {
            return ['key' => 'phase_1', 'short' => 'Pre-Launch', 'filter_label' => 'Phase 1: Pre-Launch'];
        }
        if (str_contains($clean, 'phase 2') || str_contains($clean, 'official launch') || str_contains($clean, 'sales push') || str_contains($clean, 'launch')) {
            return ['key' => 'phase_2', 'short' => 'Launch', 'filter_label' => 'Phase 2: Launch'];
        }
        if ($dayNumber !== null) {
            return $dayNumber <= 14
                ? ['key' => 'phase_1', 'short' => 'Pre-Launch', 'filter_label' => 'Phase 1: Pre-Launch']
                : ['key' => 'phase_2', 'short' => 'Launch', 'filter_label' => 'Phase 2: Launch'];
        }

        return null;
    };

    $phase1Count = 0;
    $phase2Count = 0;
    if ($isRituals && ! empty($storyDays)) {
        foreach ($storyDays as $sdItem) {
            $pInfo = $classifyPhase($sdItem['phase'] ?? null, isset($sdItem['day_number']) ? (int) $sdItem['day_number'] : null);
            if (($pInfo['key'] ?? '') === 'phase_1') {
                $phase1Count++;
            } elseif (($pInfo['key'] ?? '') === 'phase_2') {
                $phase2Count++;
            }
        }
    }

    // Compact template badge formatter ("1Q (16s Paced)" -> "1Q · 16s", "1A" -> "1A")
    $formatTemplateBadge = static function (?string $raw): ?string {
        $clean = trim((string) $raw);
        if ($clean === '') {
            return null;
        }
        if (preg_match('/^([1-5][A-Z]{1,2})\s*\(\s*(\d+\s*s)\b/i', $clean, $m)) {
            return strtoupper($m[1]) . ' · ' . strtolower(str_replace(' ', '', $m[2]));
        }

        return \Illuminate\Support\Str::limit($clean, 14, '');
    };

    // Restrained luxury color-coding for Reel content pillars (brand-agnostic)
    $classifyReelPillar = static function (?string $pillar): string {
        $p = strtolower(trim((string) $pillar));
        if ($p === '') {
            return 'is-pillar-default';
        }
        if (str_contains($p, 'transform')) {
            return 'is-pillar-transformation';
        }
        if (str_contains($p, 'giveaway') || str_contains($p, 'offer') || str_contains($p, 'promo')) {
            return 'is-pillar-giveaway';
        }
        if (str_contains($p, 'problem') || str_contains($p, 'edu') || str_contains($p, 'tutorial') || str_contains($p, 'tip')) {
            return 'is-pillar-education';
        }
        if (str_contains($p, 'ugc') || str_contains($p, 'social proof') || str_contains($p, 'review') || str_contains($p, 'testimonial')) {
            return 'is-pillar-ugc';
        }
        if (str_contains($p, 'luxury') || str_contains($p, 'asmr') || str_contains($p, 'aesthetic') || str_contains($p, 'ritual')) {
            return 'is-pillar-luxury';
        }

        return 'is-pillar-default';
    };

    // Latest sync timestamp for subtle control-bar cue
    $latestSyncAt = collect([$lastStoriesImport?->created_at, $lastReelsImport?->created_at])
        ->filter()
        ->sortDesc()
        ->first();
@endphp

<div class="mcc-canvas" id="mccWorkspace"
     data-brand="{{ $activeBrand }}"
     data-brand-label="{{ $brandMeta['label'] }}"
     data-stories-per-day="{{ $storiesPerDay }}"
     data-today-date="{{ $todayBrandStr }}"
     data-active-month="{{ $mc['active_month'] }}"
     data-default-year="{{ $mc['default_year'] }}"
     data-analyze-url="{{ route('kpi.content-calendar.pdf.analyze') }}"
     data-import-url="{{ route('kpi.content-calendar.pdf.import') }}"
     data-store-story-url="{{ route('kpi.content-calendar.monthly.stories.store') }}"
     data-store-reel-url="{{ route('kpi.content-calendar.monthly.reels.store') }}"
     @if ($isAdmin) data-delete-plan-url="{{ route('kpi.content-calendar.monthly.plan.destroy') }}" @endif
     data-can-edit="{{ $canEdit ? '1' : '0' }}">

    {{-- ROW 1: CLEAN PAGE HEADER --}}
    <header class="mcc-header no-print">
        <div class="mcc-header-left">
            <a href="{{ $socialMediaHubBackUrl }}" class="mcc-back-link">
                <i class="bx bx-left-arrow-alt"></i> Content
            </a>
            <h1 class="mcc-title">Monthly Content Calendar</h1>
            <p class="mcc-subtitle">
                {{ $brandMeta['label'] }} &middot; {{ $brandMeta['subtitle'] }} &middot; {{ $storiesPerDay }} Stories/day ({{ $brandMeta['timezone_short'] }})
            </p>
        </div>

        <div class="mcc-header-actions">
            @if ($canEdit)
                <button type="button" class="mcc-btn-ghost mcc-btn-sm" id="mccOpenManualModalBtn">
                    <i class="bx bx-plus"></i> Add Item
                </button>
            @endif

            @moduleView('kpis')
                <a href="{{ $mc['kpi_hub_url'] }}" class="mcc-btn-ghost mcc-btn-sm">
                    View KPIs <i class="bx bx-right-arrow-alt"></i>
                </a>
            @endmoduleView
        </div>
    </header>

    {{-- TIER 1: PRIMARY BRAND BAR (BORDERLESS UNDERLINE TABS OVER 1PX HAIRLINE) --}}
    <nav class="mcc-brand-tabs no-print" role="tablist" aria-label="Select Brand">
        @foreach ($brands as $bKey => $bDef)
            @php $isActiveBrand = $activeBrand === $bKey; @endphp
            <a href="{{ $mc['brand_urls'][$bKey] }}"
               class="mcc-brand-utab {{ $isActiveBrand ? 'is-active' : '' }}"
               role="tab"
               aria-selected="{{ $isActiveBrand ? 'true' : 'false' }}"
               data-brand-switch="{{ $bKey }}">
                {{ $bDef['label'] }}
            </a>
        @endforeach
    </nav>

    {{-- TIER 2: UNIFIED VIEW SEGMENTED CONTROL + MINIMAL MONTH SWITCHER --}}
    @php
        $activeBrandStat = $brandStats[$activeBrand] ?? [];
        $activeStoriesPub = (int) ($activeBrandStat['stories_published'] ?? 0);
        $activeStoriesTotal = (int) ($activeBrandStat['stories_total'] ?? 0);
        $storiesTabBadge = $activeStoriesTotal > 0
            ? ($activeStoriesPub . '/' . $activeStoriesTotal)
            : '0/0';
    @endphp
    <div class="mcc-toolbar-row no-print">
        <nav class="mcc-tabs" role="tablist" aria-label="Calendar Views">
            <a href="{{ $mc['tab_urls']['month'] }}"
               class="mcc-tab {{ $activeTab === 'month' ? 'is-active' : '' }}"
               role="tab"
               aria-selected="{{ $activeTab === 'month' ? 'true' : 'false' }}"
               data-mcc-tab="month">
                <span>Month Calendar</span>
            </a>
            <a href="{{ $mc['tab_urls']['stories'] }}"
               class="mcc-tab {{ $activeTab === 'stories' ? 'is-active' : '' }}"
               role="tab"
               aria-selected="{{ $activeTab === 'stories' ? 'true' : 'false' }}"
               aria-label="Stories Plan (30 Days)"
               data-mcc-tab="stories">
                <span>Stories</span>
                <span class="mcc-tab-count mcc-num"
                      data-stories-tab-counter="{{ $activeBrand }}"
                      data-stories-pub="{{ $activeStoriesPub }}"
                      data-stories-total="{{ $activeStoriesTotal }}">{{ $storiesTabBadge }}</span>
            </a>
            <a href="{{ $mc['tab_urls']['reels'] }}"
               class="mcc-tab {{ $activeTab === 'reels' ? 'is-active' : '' }}"
               role="tab"
               aria-selected="{{ $activeTab === 'reels' ? 'true' : 'false' }}"
               aria-label="Reels Plan (30 Days)"
               data-mcc-tab="reels">
                <span>Reels</span>
                <span class="mcc-tab-count mcc-num">{{ count($reels) }}</span>
            </a>
        </nav>

        <div class="mcc-month-cluster">
            <div class="mcc-month-nav">
                <a href="{{ $mc['prev_month_url'] }}" class="mcc-nav-arrow-min" aria-label="Previous month" title="Previous month">
                    <i class="bx bx-chevron-left"></i>
                </a>
                <strong class="mcc-month-label">{{ \Carbon\Carbon::createFromFormat('Y-m', $mc['active_month'])->format('M Y') }}</strong>
                <a href="{{ $mc['next_month_url'] }}" class="mcc-nav-arrow-min" aria-label="Next month" title="Next month">
                    <i class="bx bx-chevron-right"></i>
                </a>
            </div>
            @unless ($mc['is_current_month'])
                <a href="{{ $mc['current_month_url'] }}" class="mcc-today-link">Today</a>
            @endunless
        </div>
    </div>

    {{-- LIVE EXECUTION TO DATE — NEON GLOW PROGRESS BAR + MOVING LIGHT DOT --}}
    <section class="mcc-exec-card no-print" id="mccExecutionBar"
             data-exec-status="{{ $execStatusKey }}"
             data-exec-pct="{{ $execPctVal !== null ? $execPctVal : '' }}"
             data-due-total="{{ (int) ($execution['due_total'] ?? 0) }}"
             aria-label="Content Execution to Date">
        <div class="mcc-exec-top">
            <div class="mcc-exec-left">
                <span class="mcc-exec-label">Execution to Date</span>
                <span class="mcc-exec-status-pill is-{{ $execStatusKey }}" id="mccExecStatusPill">{{ $execStatusLabel }}</span>
            </div>
            <div class="mcc-exec-right mcc-num">
                <span class="mcc-exec-breakdown" id="mccExecBreakdown">
                    @if ((int) ($execution['due_total'] ?? 0) > 0)
                        Reels {{ (int) $execution['published_due_reels'] }}/{{ (int) $execution['due_reels'] }} &middot; Stories {{ (int) $execution['published_due_stories'] }}/{{ (int) $execution['due_stories'] }}
                    @elseif ($hasPlanItems)
                        0 due yet
                    @else
                        Reels 0 &middot; Stories 0/0
                    @endif
                </span>
                <strong class="mcc-exec-pct is-{{ $execStatusKey }}" id="mccExecPct">{{ $execPctText }}</strong>
            </div>
        </div>

        <div class="mcc-exec-track-wrap">
            <div class="mcc-exec-track">
                <div class="mcc-exec-fill is-{{ $execStatusKey }}" id="mccExecFill" style="width: {{ $execFillWidth }}%;">
                    <div class="mcc-exec-comet {{ $execFillWidth > 0 ? '' : 'd-none' }}" id="mccExecComet" aria-hidden="true">
                        <span class="mcc-exec-comet-tail"></span>
                        <span class="mcc-exec-comet-orb"></span>
                    </div>
                </div>
            </div>
        </div>
    </section>

    {{-- =====================================================================
         TAB 1: MINIMALISTIC MONTH CALENDAR GRID
         ===================================================================== --}}
    @if ($activeTab === 'month')
        @if (count($availableMonths) > 1 || (! empty($availableMonths) && ! in_array($mc['active_month'], $availableMonths, true)))
            <div class="mcc-subbar mcc-subbar-quiet no-print">
                <div class="mcc-quick-months">
                    <span class="mcc-quick-months-lbl">Synced:</span>
                    @foreach ($availableMonths as $mKey)
                        @php $mLabel = \Carbon\Carbon::createFromFormat('Y-m', $mKey)->format('M Y'); @endphp
                        <a href="{{ route('kpi.content-calendar.index', ['brand' => $activeBrand, 'month' => $mKey, 'tab' => $activeTab]) }}"
                           class="mcc-quick-month-link {{ $mKey === $mc['active_month'] ? 'is-current' : '' }}">{{ $mLabel }}</a>
                    @endforeach
                </div>
            </div>
        @endif

        @if (empty($storyDays) && empty($reels))
            <section class="mcc-empty-surface">
                <div class="mcc-empty-icon"><i class="bx bx-calendar"></i></div>
                <h2 class="mcc-empty-title">No content plan uploaded for {{ $activeMonthFullLabel }} yet</h2>
                <p class="mcc-empty-desc">
                    Upload {{ $brandMeta['label'] }}'s Stories or Reels PDF for {{ $activeMonthFullLabel }} to populate this calendar, or add items manually.
                </p>
                @if ($canEdit)
                    <div class="d-flex align-items-center justify-content-center flex-wrap gap-2">
                        <button type="button" class="mcc-btn-primary js-mcc-open-pdf-preset"
                                data-preset-brand="{{ $activeBrand }}"
                                data-preset-type="">
                            <i class="bx bx-upload"></i> Upload / Update PDF
                        </button>
                        <button type="button" class="mcc-btn-ghost js-mcc-open-manual-preset" data-preset-kind="reel">
                            <i class="bx bx-plus"></i> Add Item
                        </button>
                    </div>
                @endif
            </section>
        @else
        <section class="mcc-month-surface" aria-label="Monthly Content Grid">
            <div class="mcc-grid-scroll">
                <div class="mcc-weekdays-row">
                    @foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $wd)
                        <div class="mcc-weekday-head">{{ $wd }}</div>
                    @endforeach
                </div>

                @foreach ($calendarWeeks as $weekRow)
                    <div class="mcc-week-row">
                        @foreach ($weekRow as $cell)
                            @php
                                $hasStories = ($cell['stories_scheduled'] ?? 0) > 0;
                                $allStoriesDone = $hasStories && $cell['stories_published'] >= $cell['stories_scheduled'];
                                $cellReels = $cell['reels'] ?? [];
                                $hasReels = ! empty($cellReels);
                                $isEmptyCell = ! $hasStories && ! $hasReels;
                                $storyTheme = $cell['story_day']['theme'] ?? null;
                                $hasOverdue = ! empty($cell['has_overdue']);
                                $hasOverdueStories = ! empty($cell['has_overdue_stories']);
                            @endphp
                            <button type="button"
                                    class="mcc-day-cell js-mcc-open-day {{ $cell['in_month'] ? '' : 'is-outside' }} {{ $cell['is_today'] ? 'is-today' : '' }} {{ $isEmptyCell ? 'is-empty' : '' }} {{ $hasOverdue ? 'has-overdue' : '' }}"
                                    data-date="{{ $cell['date'] }}"
                                    aria-label="Open schedule for {{ $cell['date_label'] }}">
                                <div class="mcc-day-top">
                                    <span class="mcc-day-num mcc-num">{{ $cell['day_num'] }}</span>
                                    @if ($cell['is_today'])
                                        <span class="mcc-today-badge">Today</span>
                                    @else
                                        <span class="mcc-cell-overdue-marker {{ $hasOverdue ? '' : 'd-none' }}"
                                              data-cell-overdue-dot="{{ $cell['date'] }}"
                                              title="Overdue unpublished content">
                                            <span class="mcc-cell-overdue-dot" aria-hidden="true"></span>
                                            <span class="mcc-cell-overdue-lbl">Overdue</span>
                                        </span>
                                    @endif
                                </div>

                                @unless ($isEmptyCell)
                                    <div class="mcc-day-items">
                                        @foreach (array_slice($cellReels, 0, 2) as $rItem)
                                            @php
                                                $rPub = ($rItem['status'] ?? '') === 'published';
                                                $rOvd = ! empty($rItem['is_overdue']);
                                            @endphp
                                            <div class="mcc-cell-reel-chip {{ $rPub ? 'is-published' : ($rOvd ? 'is-overdue' : '') }}"
                                                 data-cell-reel-id="{{ $rItem['id'] }}"
                                                 title="{{ $rItem['service_or_topic'] ?? 'Reel' }}">
                                                <span class="mcc-cell-reel-dot" aria-hidden="true"></span>
                                                <span class="mcc-cell-reel-title">{{ $rItem['service_or_topic'] ?? 'Reel' }}</span>
                                            </div>
                                        @endforeach
                                        @if (count($cellReels) > 2)
                                            <div class="mcc-cell-more mcc-num">+{{ count($cellReels) - 2 }} more</div>
                                        @endif

                                        @if ($hasStories)
                                            <div class="mcc-cell-story-row">
                                                @if ($storyTheme)
                                                    <span class="mcc-cell-theme-line" title="{{ $storyTheme }}">{{ $storyTheme }}</span>
                                                @endif
                                                <span class="mcc-cell-story-pill mcc-num {{ $allStoriesDone ? 'is-done' : ($hasOverdueStories ? 'is-overdue' : '') }}"
                                                      data-cell-stories-label="{{ $cell['date'] }}">
                                                    {{ $cell['stories_published'] }}/{{ $cell['stories_scheduled'] }}
                                                </span>
                                            </div>
                                        @endif
                                    </div>
                                @endunless
                            </button>
                        @endforeach
                    </div>
                @endforeach
            </div>
        </section>
        @endif

    {{-- =====================================================================
         TAB 2: STORIES PLAN (30 DAYS) — STREAMLINED MINIMALIST ACCORDION
         ===================================================================== --}}
    @elseif ($activeTab === 'stories')
        @if (empty($storyDays))
            <section class="mcc-empty-surface">
                <div class="mcc-empty-icon"><i class="bx bx-layer"></i></div>
                <h2 class="mcc-empty-title">No content plan uploaded for {{ $activeMonthFullLabel }} yet</h2>
                <p class="mcc-empty-desc">
                    No 30-Day Stories Plan for {{ $brandMeta['label'] }} yet in {{ $activeMonthFullLabel }}. Upload your Stories PDF to populate this month automatically, or add story slots manually.
                </p>
                @if ($canEdit)
                    <div class="d-flex align-items-center justify-content-center flex-wrap gap-2">
                        <button type="button" class="mcc-btn-primary js-mcc-open-pdf-preset"
                                data-preset-brand="{{ $activeBrand }}"
                                data-preset-type="stories"
                                aria-label="Upload {{ $brandMeta['label'] }} Stories PDF">
                            <i class="bx bx-upload"></i> Upload / Update PDF
                        </button>
                        <button type="button" class="mcc-btn-ghost js-mcc-open-manual-preset" data-preset-kind="story">
                            <i class="bx bx-plus"></i> Add Story Manually
                        </button>
                    </div>
                @endif
            </section>
        @else
            {{-- ROW 3: RITUALS PHASE FILTER (OR RANGE SUMMARY) + INLINE TAB ACTIONS --}}
            <div class="mcc-subbar no-print">
                <div class="mcc-phase-bar" id="mccPhaseFilterBar">
                    @if ($isRituals && ($phase1Count > 0 || $phase2Count > 0))
                        <button type="button" class="mcc-phase-pill is-active" data-phase-filter="all">
                            All ({{ count($storyDays) }})
                        </button>
                        @if ($phase1Count > 0)
                            <button type="button" class="mcc-phase-pill" data-phase-filter="phase_1">
                                Phase 1: Pre-Launch ({{ $phase1Count }})
                            </button>
                        @endif
                        @if ($phase2Count > 0)
                            <button type="button" class="mcc-phase-pill" data-phase-filter="phase_2">
                                Phase 2: Launch ({{ $phase2Count }})
                            </button>
                        @endif
                    @else
                        <span class="mcc-subbar-meta mcc-num" @if ($latestSyncAt) title="Last synced {{ $latestSyncAt->diffForHumans() }}" @endif>
                            {{ count($storyDays) }} Days &middot; {{ $storiesTotalSlots }} Stories &middot; {{ $storiesRangeLabel }}
                        </span>
                    @endif
                </div>

                <div class="mcc-subbar-actions">
                    <button type="button" class="mcc-text-btn" id="mccExpandCollapseAllBtn" data-expanded="0">
                        Expand All
                    </button>
                    @if ($canEdit)
                        <button type="button" class="mcc-btn-ghost mcc-btn-xs js-mcc-open-pdf-preset"
                                data-preset-brand="{{ $activeBrand }}"
                                data-preset-type="stories">
                            <i class="bx bx-upload"></i> Upload / Update PDF
                        </button>
                    @endif
                    @if ($isAdmin)
                        <button type="button" class="mcc-btn-danger-ghost mcc-btn-xs js-mcc-open-delete-plan"
                                data-delete-brand="{{ $activeBrand }}"
                                data-delete-brand-label="{{ $brandMeta['label'] }}"
                                data-delete-type="stories"
                                data-delete-range-start="{{ $storiesRangeStart }}"
                                data-delete-range-end="{{ $storiesRangeEnd }}"
                                data-delete-range-label="{{ $storiesRangeLabel }}"
                                data-delete-days-count="{{ count($storyDays) }}"
                                data-delete-items-count="{{ $storiesTotalSlots }}"
                                data-delete-month="{{ $mc['active_month'] }}"
                                data-delete-month-label="{{ $activeMonthLabel }}"
                                data-delete-month-start="{{ $activeMonthStart }}"
                                data-delete-month-end="{{ $activeMonthEnd }}"
                                data-delete-month-days="{{ $storiesInMonthDaysCount }}"
                                data-delete-month-items="{{ $storiesInMonthSlotsCount }}"
                                data-delete-crosses-months="{{ $storiesCrossesMonths ? '1' : '0' }}">
                            <i class="bx bx-trash"></i> Delete Plan
                        </button>
                    @endif
                </div>
            </div>

            @if ($storiesBlueprint && $storiesBlueprint->hasAnyStoriesContent())
                @include('kpi.content-calendar.partials._stories-blueprint-panel', [
                    'storiesBlueprint' => $storiesBlueprint,
                    'activeBrand' => $activeBrand,
                    'slotCategories' => $slotCategories,
                ])
            @endif

            <section class="mcc-stories-stack" id="mccStoriesAccordion" aria-label="30-Day Stories Plan">
                @php
                    $renderedWeekHeader = null;
                    $weekHeaderCount = 0;
                @endphp
                @foreach ($storyDays as $sDay)
                    @php
                        $isExpanded = ($sDay['scheduled_date'] ?? '') === $defaultExpandedDate;
                        $slotCount = (int) ($sDay['total_slots'] ?? 0);
                        $pubCount = (int) ($sDay['published_count'] ?? 0);
                        $targetCount = $slotCount > 0 ? $slotCount : $storiesPerDay;
                        $allDone = $slotCount > 0 && $pubCount >= $targetCount;
                        $shortDateLabel = \Carbon\Carbon::parse($sDay['scheduled_date'])->format('D, j M');
                        $phaseInfo = $isRituals
                            ? $classifyPhase($sDay['phase'] ?? null, isset($sDay['day_number']) ? (int) $sDay['day_number'] : null)
                            : null;

                        // Group cleanly under extracted Week 1–4 Theme headers when blueprint has weekly_themes
                        $dayWeekKey = null;
                        $dayWeekInfo = null;
                        if (! empty($weeklyThemesByLabel)) {
                            $rawPhaseLower = strtolower(trim((string) ($sDay['phase'] ?? '')));
                            if ($rawPhaseLower !== '' && isset($weeklyThemesByLabel[$rawPhaseLower])) {
                                $dayWeekKey = $rawPhaseLower;
                                $dayWeekInfo = $weeklyThemesByLabel[$rawPhaseLower];
                            } elseif (! empty($sDay['day_number'])) {
                                $wkNum = min(count($weeklyThemesByLabel), (int) ceil(((int) $sDay['day_number']) / 7));
                                $wkGuess = 'week ' . max(1, $wkNum);
                                if (isset($weeklyThemesByLabel[$wkGuess])) {
                                    $dayWeekKey = $wkGuess;
                                    $dayWeekInfo = $weeklyThemesByLabel[$wkGuess];
                                }
                            }
                        }
                        $showWeekDivider = $dayWeekKey !== null && $dayWeekKey !== $renderedWeekHeader;
                        if ($showWeekDivider) {
                            $renderedWeekHeader = $dayWeekKey;
                            $weekHeaderCount++;
                        }
                    @endphp
                    @if ($showWeekDivider && $dayWeekInfo)
                        <div class="mcc-week-group-head {{ $weekHeaderCount > 1 ? 'is-week-break' : '' }}">
                            <span class="mcc-week-group-tag">{{ $dayWeekInfo['week_label'] }}</span>
                            @if (! empty($dayWeekInfo['date_range']))
                                <span class="mcc-week-group-range mcc-num">{{ $dayWeekInfo['date_range'] }}</span>
                            @endif
                            <span class="mcc-week-group-theme">{{ $dayWeekInfo['theme'] }}</span>
                        </div>
                    @endif
                    @php
                        $isDayOverdue = ! empty($sDay['is_overdue']);
                        $dayBlockClasses = trim('mcc-story-day-block' . ($isExpanded ? ' is-open' : '') . ($isDayOverdue ? ' is-overdue' : ''));
                    @endphp
                    <article class="{{ $dayBlockClasses }}"
                             data-story-day-date="{{ $sDay['scheduled_date'] }}"
                             data-story-day-overdue="{{ $isDayOverdue ? '1' : '0' }}"
                             data-story-phase-key="{{ $phaseInfo['key'] ?? '' }}">
                        <button type="button" class="mcc-story-day-head js-mcc-toggle-day" aria-expanded="{{ $isExpanded ? 'true' : 'false' }}">
                            <div class="mcc-story-day-left">
                                <span class="mcc-day-pill mcc-num">
                                    {{ !empty($sDay['day_number']) ? 'Day ' . $sDay['day_number'] : $sDay['date_short'] }}
                                </span>
                                <span class="mcc-story-date mcc-num">{{ $shortDateLabel }}</span>
                                <span class="mcc-story-theme">{{ $sDay['theme'] ?: 'Daily Stories' }}</span>

                                {{-- At most ONE subtle muted context pill --}}
                                @if ($phaseInfo !== null)
                                    <span class="mcc-muted-pill {{ $phaseInfo['key'] === 'phase_2' ? 'is-emerald' : 'is-champagne' }}">
                                        {{ $phaseInfo['short'] }}
                                    </span>
                                @elseif (! empty($sDay['dm_keyword']))
                                    <span class="mcc-muted-pill is-rose">{{ $isRituals ? $sDay['dm_keyword'] : ('DM: ' . $sDay['dm_keyword']) }}</span>
                                @endif
                            </div>

                            <div class="mcc-story-day-right">
                                <span class="mcc-overdue-pill js-mcc-day-overdue-pill {{ $isDayOverdue ? '' : 'd-none' }}"
                                      data-day-overdue-pill="{{ $sDay['scheduled_date'] }}">Overdue</span>
                                <span class="mcc-day-fraction mcc-num {{ $allDone ? 'is-done' : '' }}"
                                      data-day-progress="{{ $sDay['scheduled_date'] }}"
                                      data-day-target="{{ $targetCount }}">
                                    {{ $pubCount }}/{{ $targetCount }}
                                </span>
                                <i class="bx bx-chevron-down mcc-accordion-caret"></i>
                            </div>
                        </button>

                        <div class="mcc-story-slots-list {{ $isExpanded ? '' : 'd-none' }}">
                            @foreach ($sDay['slots'] as $slot)
                                @php
                                    $sStatus = \App\Models\MonthlyStorySlot::normalizedStatus($slot['status'] ?? 'pending');
                                    $isSlotOverdue = ! empty($slot['is_overdue']);
                                    $slotNum = (int) ($slot['slot_number'] ?? 1);
                                    $slotTypeLabel = $slot['slot_type']
                                        ?? ($slotCategories[$slotNum]['label'] ?? \App\Models\MonthlyStorySlot::typeLabelForSlot($slotNum, $activeBrand, $storyRotationForBrand));
                                    $slotTone = $slot['slot_tone']
                                        ?? ($slotCategories[$slotNum]['tone'] ?? \App\Models\MonthlyStorySlot::toneForSlot($slotNum, $activeBrand, $storyRotationForBrand));
                                    $tplBadge = $formatTemplateBadge($slot['template_code'] ?? null);
                                    $hasCopy = ! empty($slot['on_screen_copy']);
                                    $hasReview = ! empty($slot['review_or_proof']);
                                    $hasFootage = ! empty($slot['footage_notes']);
                                    $hasSticker = ! empty($slot['sticker_or_cta']);
                                    $copyPayload = $slot['on_screen_copy']
                                        ?: ($slot['review_or_proof'] ?: ($slot['footage_notes'] ?? ''));
                                @endphp
                                @php
                                    $slotRowClasses = trim('mcc-slot-row' . ($sStatus === 'published' ? ' is-published' : '') . ($isSlotOverdue ? ' is-overdue' : ''));
                                @endphp
                                <div class="{{ $slotRowClasses }}"
                                     data-slot-id="{{ $slot['id'] }}"
                                     data-slot-date="{{ $sDay['scheduled_date'] }}"
                                     data-slot-status="{{ $sStatus }}"
                                     data-slot-overdue="{{ $isSlotOverdue ? '1' : '0' }}">
                                    {{-- Left column: S1 · 11:30 AM + Template Code + Brand-Aware Story Category Badge --}}
                                    <div class="mcc-slot-left">
                                        <div class="mcc-slot-code-line mcc-num">
                                            <span class="mcc-slot-code">S{{ $slotNum }}</span>
                                            @if (!empty($slot['scheduled_time']))
                                                <span class="mcc-slot-sep">&middot;</span>
                                                <span class="mcc-slot-time">{{ $slot['scheduled_time'] }}</span>
                                            @endif
                                        </div>
                                        <div class="mcc-slot-meta-badges">
                                            @if ($tplBadge)
                                                <span class="mcc-tpl-badge mcc-num" title="{{ $slot['template_code'] }}">{{ $tplBadge }}</span>
                                            @endif
                                            <span class="mcc-slot-type-pill is-tone-{{ $slotTone }}">{{ $slotTypeLabel }}</span>
                                            <span class="mcc-overdue-tag js-mcc-slot-overdue-tag {{ $isSlotOverdue ? '' : 'd-none' }}">Overdue</span>
                                        </div>
                                    </div>

                                    {{-- Center column: Explicit quiet micro-labels (COPY / REVIEW / FOOTAGE / STICKER) --}}
                                    <div class="mcc-slot-center">
                                        @if ($hasCopy)
                                            <div class="mcc-slot-field">
                                                <span class="mcc-slot-field-lbl is-copy">Copy</span>
                                                <span class="mcc-slot-copy-text">{{ $slot['on_screen_copy'] }}</span>
                                            </div>
                                        @endif

                                        @if ($hasReview)
                                            <div class="mcc-slot-review-block">
                                                <span class="mcc-slot-field-lbl is-review">Review</span>
                                                <span class="mcc-slot-review-text">{{ $slot['review_or_proof'] }}</span>
                                            </div>
                                        @endif

                                        @if ($hasFootage)
                                            <div class="mcc-slot-field">
                                                <span class="mcc-slot-field-lbl is-footage">Footage</span>
                                                <span class="mcc-slot-footage-text">{{ $slot['footage_notes'] }}</span>
                                            </div>
                                        @endif

                                        @if ($hasSticker)
                                            <div class="mcc-slot-field is-sticker-row">
                                                <span class="mcc-slot-field-lbl is-sticker">Sticker</span>
                                                <span class="mcc-sticker-pill">{{ $slot['sticker_or_cta'] }}</span>
                                            </div>
                                        @endif
                                    </div>

                                    {{-- Right column: subtle Copy button + interactive single-line Status dropdown --}}
                                    <div class="mcc-slot-right no-print">
                                        @if ($copyPayload !== '')
                                            <button type="button"
                                                    class="mcc-icon-copy js-mcc-copy"
                                                    data-copy-text="{{ $copyPayload }}"
                                                    title="Copy story text"
                                                    aria-label="Copy story text">
                                                <i class="bx bx-copy"></i>
                                            </button>
                                        @endif
                                        <select class="mcc-reel-status-select js-mcc-slot-status-select is-{{ $sStatus }}"
                                                data-update-url="{{ $slot['update_url'] }}"
                                                data-prev-status="{{ $sStatus }}"
                                                aria-label="Status for S{{ $slotNum }} {{ $slotTypeLabel }}"
                                                {{ $canEdit ? '' : 'disabled' }}>
                                            <option value="pending" {{ $sStatus === 'pending' ? 'selected' : '' }}>Pending</option>
                                            <option value="edited" {{ $sStatus === 'edited' ? 'selected' : '' }}>Edited</option>
                                            <option value="published" {{ $sStatus === 'published' ? 'selected' : '' }}>Published</option>
                                        </select>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </article>
                @endforeach
            </section>
        @endif

    {{-- =====================================================================
         TAB 3: REELS PLAN (30 DAYS) — STREAMLINED MINIMALIST CARDS
         ===================================================================== --}}
    @elseif ($activeTab === 'reels')
        @if (empty($reels))
            <section class="mcc-empty-surface">
                <div class="mcc-empty-icon"><i class="bx bx-movie-play"></i></div>
                <h2 class="mcc-empty-title">No content plan uploaded for {{ $activeMonthFullLabel }} yet</h2>
                <p class="mcc-empty-desc">
                    No 30-Day Reels Plan for {{ $brandMeta['label'] }} yet in {{ $activeMonthFullLabel }}. Upload the {{ $brandMeta['label'] }} Reels PDF (hooks, captions, DM CTAs, and cover schedule) to populate this month.
                </p>
                @if ($canEdit)
                    <div class="d-flex align-items-center justify-content-center flex-wrap gap-2">
                        <button type="button" class="mcc-btn-primary js-mcc-open-pdf-preset"
                                data-preset-brand="{{ $activeBrand }}"
                                data-preset-type="reels"
                                aria-label="Upload {{ $brandMeta['label'] }} Reels PDF">
                            <i class="bx bx-upload"></i> Upload / Update PDF
                        </button>
                        <button type="button" class="mcc-btn-ghost js-mcc-open-manual-preset" data-preset-kind="reel">
                            <i class="bx bx-plus"></i> Add Reel Manually
                        </button>
                    </div>
                @endif
            </section>
        @else
            <div class="mcc-subbar no-print">
                <span class="mcc-subbar-meta mcc-num" @if ($latestSyncAt) title="Last synced {{ $latestSyncAt->diffForHumans() }}" @endif>
                    {{ count($reels) }} {{ count($reels) === 1 ? 'Reel' : 'Reels' }} &middot; {{ $reelsRangeLabel }}
                </span>

                <div class="mcc-subbar-actions">
                    @if ($canEdit)
                        <button type="button" class="mcc-btn-ghost mcc-btn-xs js-mcc-open-pdf-preset"
                                data-preset-brand="{{ $activeBrand }}"
                                data-preset-type="reels">
                            <i class="bx bx-upload"></i> Upload / Update PDF
                        </button>
                    @endif
                    @if ($isAdmin)
                        <button type="button" class="mcc-btn-danger-ghost mcc-btn-xs js-mcc-open-delete-plan"
                                data-delete-brand="{{ $activeBrand }}"
                                data-delete-brand-label="{{ $brandMeta['label'] }}"
                                data-delete-type="reels"
                                data-delete-range-start="{{ $reelsRangeStart }}"
                                data-delete-range-end="{{ $reelsRangeEnd }}"
                                data-delete-range-label="{{ $reelsRangeLabel }}"
                                data-delete-days-count="{{ count($reels) }}"
                                data-delete-items-count="{{ count($reels) }}"
                                data-delete-month="{{ $mc['active_month'] }}"
                                data-delete-month-label="{{ $activeMonthLabel }}"
                                data-delete-month-start="{{ $activeMonthStart }}"
                                data-delete-month-end="{{ $activeMonthEnd }}"
                                data-delete-month-days="{{ $reelsInMonthCount }}"
                                data-delete-month-items="{{ $reelsInMonthCount }}"
                                data-delete-crosses-months="{{ $reelsCrossesMonths ? '1' : '0' }}">
                            <i class="bx bx-trash"></i> Delete Plan
                        </button>
                    @endif
                </div>
            </div>

            @if ($reelsBlueprint && $reelsBlueprint->hasAnyReelsContent())
                @include('kpi.content-calendar.partials._reels-blueprint-panel', ['reelsBlueprint' => $reelsBlueprint])
            @endif

            <section class="mcc-reel-cards-stack" aria-label="30-Day Reels Plan">
                @foreach ($reels as $reel)
                    @php
                        $rStatus = in_array($reel['status'] ?? 'pending', ['pending', 'edited', 'published'], true)
                            ? $reel['status']
                            : 'pending';
                        $rCoverReady = ! empty($reel['cover_ready']);
                        $rIsOverdue = ! empty($reel['is_overdue']);
                        $shortReelDate = \Carbon\Carbon::parse($reel['scheduled_date'])->format('D, j M');
                        $pillarToneClass = $classifyReelPillar($reel['pillar'] ?? null);
                    @endphp
                    @php
                        $reelCardClasses = trim('mcc-reel-card' . ($rStatus === 'published' ? ' is-published' : '') . ($rIsOverdue ? ' is-overdue' : ''));
                    @endphp
                    <article class="{{ $reelCardClasses }}"
                             data-reel-id="{{ $reel['id'] }}"
                             data-reel-date="{{ $reel['scheduled_date'] }}"
                             data-reel-status="{{ $rStatus }}"
                             data-reel-overdue="{{ $rIsOverdue ? '1' : '0' }}"
                             data-reel-cover-ready="{{ $rCoverReady ? '1' : '0' }}">
                        <div class="mcc-reel-head">
                            <div class="mcc-reel-head-left">
                                <span class="mcc-day-pill mcc-num">
                                    {{ !empty($reel['day_number']) ? 'D' . $reel['day_number'] : $reel['date_short'] }}
                                </span>
                                <span class="mcc-story-date mcc-num">{{ $shortReelDate }}</span>
                                <span class="mcc-overdue-pill js-mcc-reel-overdue-pill {{ $rIsOverdue ? '' : 'd-none' }}">Overdue</span>
                                @if (!empty($reel['pillar']))
                                    <span class="mcc-reel-pillar-badge {{ $pillarToneClass }}">{{ $reel['pillar'] }}</span>
                                @endif
                                <h3 class="mcc-reel-title">{{ $reel['service_or_topic'] ?: 'Scheduled Reel' }}</h3>
                            </div>

                            <div class="mcc-reel-head-right no-print">
                                @if (!empty($reel['branch_scope']))
                                    <span class="mcc-reel-branch-cue">{{ $reel['branch_scope'] }}</span>
                                @endif

                                <button type="button"
                                        class="{{ trim('mcc-cover-toggle js-mcc-reel-cover-toggle' . ($rCoverReady ? ' is-ready' : '')) }}"
                                        data-update-url="{{ $reel['update_url'] }}"
                                        data-cover-ready="{{ $rCoverReady ? '1' : '0' }}"
                                        aria-pressed="{{ $rCoverReady ? 'true' : 'false' }}"
                                        title="Toggle Instagram Reel cover readiness"
                                        {{ $canEdit ? '' : 'disabled' }}>
                                    <span class="js-cover-icon" aria-hidden="true">{{ $rCoverReady ? '✓' : '○' }}</span>
                                    <span class="js-cover-label">{{ $rCoverReady ? 'Cover Ready' : 'Cover' }}</span>
                                </button>

                                <select class="mcc-reel-status-select js-mcc-reel-status-select is-{{ $rStatus }}"
                                        data-update-url="{{ $reel['update_url'] }}"
                                        data-prev-status="{{ $rStatus }}"
                                        aria-label="Reel status for {{ $reel['service_or_topic'] ?: 'Reel' }}"
                                        {{ $canEdit ? '' : 'disabled' }}>
                                    <option value="pending" {{ $rStatus === 'pending' ? 'selected' : '' }}>Pending</option>
                                    <option value="edited" {{ $rStatus === 'edited' ? 'selected' : '' }}>Edited</option>
                                    <option value="published" {{ $rStatus === 'published' ? 'selected' : '' }}>Published</option>
                                </select>

                                @if ($canEdit)
                                    <button type="button"
                                            class="mcc-icon-btn js-mcc-delete-reel"
                                            data-destroy-url="{{ $reel['destroy_url'] }}"
                                            title="Remove Reel"
                                            aria-label="Remove Reel">
                                        <i class="bx bx-trash"></i>
                                    </button>
                                @endif
                            </div>
                        </div>

                        @if (!empty($reel['hook_visual']) || !empty($reel['hook_text']))
                            <div class="mcc-reel-body">
                                <div class="mcc-reel-hooks">
                                    @if (!empty($reel['hook_visual']))
                                        <div class="mcc-hook-line">
                                            <span class="mcc-reel-field-lbl is-visual">Visual</span>
                                            <span class="mcc-reel-visual-text">{{ $reel['hook_visual'] }}</span>
                                        </div>
                                    @endif
                                    @if (!empty($reel['hook_text']))
                                        <div class="mcc-hook-line">
                                            <span class="mcc-reel-field-lbl is-onscreen">On-Screen</span>
                                            <span class="mcc-reel-onscreen-text">{{ $reel['hook_text'] }}</span>
                                        </div>
                                    @endif
                                </div>
                            </div>
                        @endif

                        @if (!empty($reel['caption']) || !empty($reel['hashtags']))
                            <div class="mcc-caption-toggle-wrap">
                                <div class="mcc-caption-bar">
                                    <button type="button" class="mcc-caption-toggle js-mcc-toggle-caption" aria-expanded="false">
                                        <span>Caption &amp; Hashtags</span>
                                        <i class="bx bx-chevron-down"></i>
                                    </button>
                                    <button type="button"
                                            class="mcc-icon-copy js-mcc-copy no-print"
                                            data-copy-text="{{ $reel['full_caption'] }}"
                                            title="Copy caption & hashtags"
                                            aria-label="Copy caption & hashtags">
                                        <i class="bx bx-copy"></i>
                                    </button>
                                </div>
                                <div class="mcc-caption-drawer d-none">
                                    @if (!empty($reel['caption']))
                                        <div class="mcc-caption-copy">{{ $reel['caption'] }}</div>
                                    @endif
                                    @if (!empty($reel['hashtags']))
                                        <div class="mcc-hashtags-line">{{ $reel['hashtags'] }}</div>
                                    @endif
                                </div>
                            </div>
                        @endif
                    </article>
                @endforeach
            </section>
        @endif
    @endif
</div>

{{-- =========================================================================
     DAY DETAIL SLIDE-OVER DRAWER (CLICK ANY MONTH CALENDAR DATE)
     ========================================================================= --}}
<div class="mcc-drawer-backdrop d-none no-print" id="mccDayDrawerBackdrop"></div>
<aside class="mcc-drawer no-print" id="mccDayDrawer" role="dialog" aria-modal="true" aria-labelledby="mccDrawerDateTitle" aria-hidden="true">
    <div class="mcc-drawer-head">
        <div>
            <div class="mcc-drawer-brand-cue">{{ $brandMeta['label'] }}</div>
            <h2 class="mcc-drawer-title" id="mccDrawerDateTitle">Schedule</h2>
        </div>
        <div class="d-flex align-items-center gap-2">
            @if ($canEdit)
                <button type="button" class="mcc-btn-ghost mcc-btn-xs" id="mccDrawerAddReelBtn">+ Reel</button>
                <button type="button" class="mcc-btn-ghost mcc-btn-xs" id="mccDrawerAddStoryBtn">+ Story</button>
            @endif
            <button type="button" class="mcc-modal-close" id="mccDrawerCloseBtn" aria-label="Close">&times;</button>
        </div>
    </div>
    <div class="mcc-drawer-body" id="mccDrawerBody"></div>
</aside>

{{-- =========================================================================
     3-STEP PDF UPLOAD, PREVIEW & SYNC MODAL (AUTO-DETECT DEFAULT + EMPTY GUARDRAIL)
     ========================================================================= --}}
@if ($canEdit)
<div class="mcc-modal-backdrop d-none no-print" id="mccPdfModal" role="dialog" aria-modal="true" aria-labelledby="mccPdfModalTitle">
    <div class="mcc-modal-panel mcc-modal-lg">
        <div class="mcc-modal-head">
            <div>
                <h2 class="mcc-modal-title" id="mccPdfModalTitle">Upload Monthly Content Plan PDF</h2>
                <p class="mcc-modal-sub">Supports Laleen Beauty Salon &amp; Laleen Rituals (Unified 5-Story Daily Plan &amp; 30-Day Reels + Editorial Moodboard).</p>
            </div>
            <button type="button" class="mcc-modal-close" id="mccClosePdfModalBtn" aria-label="Close">&times;</button>
        </div>

        {{-- STEP 1: FILE & OPTIONS --}}
        <div id="mccPdfStep1" class="mcc-modal-body">
            <label for="mccPdfFileInput" class="mcc-dropzone" id="mccPdfDropzone">
                <input type="file" id="mccPdfFileInput" accept="application/pdf,.pdf" class="d-none">
                <div class="mcc-dropzone-icon"><i class="bx bxs-file-pdf"></i></div>
                <div class="mcc-dropzone-title" id="mccPdfFilenameLabel">Drop a 30-day Content Plan PDF or click to browse</div>
                <div class="mcc-dropzone-hint">PDF up to 20 MB &middot; Brand, plan type, and Dec &rarr; Jan year rollover auto-detected</div>
            </label>

            <div class="row g-3 mt-2">
                <div class="col-md-4">
                    <label class="mcc-field-label" for="mccPdfBrandSelect">Brand</label>
                    <select id="mccPdfBrandSelect" class="form-select mcc-control">
                        <option value="">Auto-Detect (Recommended)</option>
                        @foreach ($brands as $bKey => $bDef)
                            <option value="{{ $bKey }}">{{ $bDef['label'] }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="mcc-field-label" for="mccPdfTypeSelect">Plan Type</label>
                    <select id="mccPdfTypeSelect" class="form-select mcc-control">
                        <option value="">Auto-Detect (Recommended)</option>
                        <option value="stories">30-Day Stories Plan</option>
                        <option value="reels">30-Day Reels Posting Plan</option>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="mcc-field-label" for="mccPdfYearInput">Start Year</label>
                    <input type="number" id="mccPdfYearInput" class="form-control mcc-control mcc-num" min="2020" max="2040" value="{{ $mc['default_year'] }}" placeholder="Auto">
                </div>
            </div>

            <div class="mt-3">
                <span class="mcc-field-label">Import Mode</span>
                <div class="mcc-radio-stack">
                    <label class="mcc-radio-opt">
                        <input type="radio" name="mcc_import_mode" value="merge" checked>
                        <span>
                            <strong>Update &amp; Merge matching dates</strong> — preserve existing Published checkmarks
                        </span>
                    </label>
                    <label class="mcc-radio-opt">
                        <input type="radio" name="mcc_import_mode" value="replace">
                        <span>
                            <strong>Replace all entries in date range</strong> — reset statuses for imported dates
                        </span>
                    </label>
                </div>
            </div>

            <div class="mcc-alert-error d-none mt-3" id="mccPdfErrorBox" role="alert"></div>

            <div class="mcc-modal-foot">
                <button type="button" class="mcc-btn-ghost" id="mccCancelPdfBtn">Cancel</button>
                <button type="button" class="mcc-btn-primary" id="mccAnalyzePdfBtn">
                    <i class="bx bx-search-alt"></i> Analyze PDF
                </button>
            </div>
        </div>

        {{-- STEP 2: IMPORT PREVIEW --}}
        <div id="mccPdfStep2" class="mcc-modal-body d-none">
            <div class="mcc-preview-summary" id="mccPreviewSummary"></div>
            <div id="mccPreviewBadges" class="mcc-preview-badges d-none"></div>
            <div id="mccPreviewNotes" class="mcc-preview-notes d-none"></div>
            <div id="mccPreviewEmptyWarn" class="mcc-alert-error d-none mt-2" role="alert"></div>

            <div class="d-flex align-items-center justify-content-between gap-2 mt-3 mb-2">
                <span class="mcc-field-label mb-0">Parsed Schedule Preview</span>
                <button type="button" class="mcc-text-btn" id="mccToggleFullPreviewBtn">Expand All Rows</button>
            </div>

            <div class="mcc-preview-table-wrap">
                <table class="mcc-preview-table">
                    <thead id="mccPreviewThead"></thead>
                    <tbody id="mccPreviewTbody"></tbody>
                </table>
            </div>

            <div class="mcc-alert-error d-none mt-3" id="mccApplyErrorBox" role="alert"></div>

            <div class="mcc-modal-foot">
                <button type="button" class="mcc-btn-ghost" id="mccBackToStep1Btn">&larr; Back</button>
                <button type="button" class="mcc-btn-primary" id="mccApplyPdfBtn">
                    <i class="bx bx-check"></i> Apply to Calendar
                </button>
            </div>
        </div>
    </div>
</div>

{{-- =========================================================================
     MANUAL ADD STORY / REEL MODAL
     ========================================================================= --}}
<div class="mcc-modal-backdrop d-none no-print" id="mccManualModal" role="dialog" aria-modal="true" aria-labelledby="mccManualModalTitle">
    <div class="mcc-modal-panel">
        <div class="mcc-modal-head">
            <div>
                <h2 class="mcc-modal-title" id="mccManualModalTitle">Add Content Item</h2>
                <p class="mcc-modal-sub">{{ $brandMeta['label'] }} &middot; Saved directly to Monthly Content Calendar</p>
            </div>
            <button type="button" class="mcc-modal-close" id="mccCloseManualModalBtn" aria-label="Close">&times;</button>
        </div>

        <div class="mcc-modal-body">
            <div class="mcc-kind-switch mb-3" role="tablist">
                <button type="button" class="mcc-kind-btn is-active" data-manual-kind="reel">Reel</button>
                <button type="button" class="mcc-kind-btn" data-manual-kind="story">Story Slot</button>
            </div>

            <form id="mccManualReelForm">
                <div class="row g-3">
                    <div class="col-md-5">
                        <label class="mcc-field-label" for="mccManualReelDate">Date</label>
                        <input type="date" id="mccManualReelDate" class="form-control mcc-control" required value="{{ $defaultManualDate }}">
                    </div>
                    <div class="col-md-7">
                        <label class="mcc-field-label" for="mccManualReelPillar">Pillar</label>
                        <input type="text" id="mccManualReelPillar" class="form-control mcc-control" placeholder="e.g. Transformation, Paid Ad Hero, Education">
                    </div>
                    <div class="col-12">
                        <label class="mcc-field-label" for="mccManualReelTopic">Service / Topic *</label>
                        <input type="text" id="mccManualReelTopic" class="form-control mcc-control" required placeholder="e.g. Keratin Glass Hair Transformation">
                    </div>
                    <div class="col-md-6">
                        <label class="mcc-field-label" for="mccManualReelHookV">Visual Hook (V:)</label>
                        <input type="text" id="mccManualReelHookV" class="form-control mcc-control" placeholder="0-3s opening shot">
                    </div>
                    <div class="col-md-6">
                        <label class="mcc-field-label" for="mccManualReelHookT">On-Screen Text (T:)</label>
                        <input type="text" id="mccManualReelHookT" class="form-control mcc-control" placeholder="Opening text overlay">
                    </div>
                    <div class="col-md-6">
                        <label class="mcc-field-label" for="mccManualReelAsset">Asset Filename</label>
                        <input type="text" id="mccManualReelAsset" class="form-control mcc-control" placeholder="e.g. D01_Hair_Gloss.mp4">
                    </div>
                    <div class="col-md-6">
                        <label class="mcc-field-label" for="mccManualReelCta">DM CTA</label>
                        <input type="text" id="mccManualReelCta" class="form-control mcc-control" placeholder="e.g. DM HAIR to book">
                    </div>
                    <div class="col-12">
                        <label class="mcc-field-label" for="mccManualReelCaption">Caption</label>
                        <textarea id="mccManualReelCaption" rows="3" class="form-control mcc-control" placeholder="Caption copy..."></textarea>
                    </div>
                    <div class="col-12">
                        <label class="mcc-field-label" for="mccManualReelHashtags">Hashtags</label>
                        <input type="text" id="mccManualReelHashtags" class="form-control mcc-control" placeholder="#LaleenBeautySalon #DohaSalons">
                    </div>
                </div>
                <div class="mcc-alert-error d-none mt-3" id="mccManualReelError"></div>
                <div class="mcc-modal-foot">
                    <button type="button" class="mcc-btn-ghost js-mcc-close-manual">Cancel</button>
                    <button type="submit" class="mcc-btn-primary">Save Reel</button>
                </div>
            </form>

            <form id="mccManualStoryForm" class="d-none">
                <div class="row g-3">
                    <div class="col-md-5">
                        <label class="mcc-field-label" for="mccManualStoryDate">Date</label>
                        <input type="date" id="mccManualStoryDate" class="form-control mcc-control" required value="{{ $defaultManualDate }}">
                    </div>
                    <div class="col-md-3">
                        <label class="mcc-field-label" for="mccManualStorySlot">Slot</label>
                        <select id="mccManualStorySlot" class="form-select mcc-control">
                            @for ($sn = 1; $sn <= $storiesPerDay; $sn++)
                                <option value="{{ $sn }}">S{{ $sn }} ({{ $brandMeta['default_slot_times'][$sn] ?? '' }})</option>
                            @endfor
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="mcc-field-label" for="mccManualStoryTemplate">Template</label>
                        <input type="text" id="mccManualStoryTemplate" class="form-control mcc-control" placeholder="e.g. 1A or 1Q (16s)">
                    </div>
                    <div class="col-md-8">
                        <label class="mcc-field-label" for="mccManualStoryTheme">Day Theme</label>
                        <input type="text" id="mccManualStoryTheme" class="form-control mcc-control" placeholder="e.g. Hair Treatment (Paid Ad Hero)">
                    </div>
                    <div class="col-md-4">
                        <label class="mcc-field-label" for="mccManualStoryDm">DM Keyword</label>
                        <input type="text" id="mccManualStoryDm" class="form-control mcc-control" placeholder="e.g. HAIR">
                    </div>
                    <div class="col-12">
                        <label class="mcc-field-label" for="mccManualStoryFootage">Footage Notes</label>
                        <input type="text" id="mccManualStoryFootage" class="form-control mcc-control" placeholder="Clip or visual direction">
                    </div>
                    <div class="col-12">
                        <label class="mcc-field-label" for="mccManualStoryCopy">On-Screen Copy *</label>
                        <textarea id="mccManualStoryCopy" rows="3" class="form-control mcc-control" required placeholder="Text displayed on story frame..."></textarea>
                    </div>
                    <div class="col-12">
                        <label class="mcc-field-label" for="mccManualStorySticker">Sticker / CTA</label>
                        <input type="text" id="mccManualStorySticker" class="form-control mcc-control" placeholder="Poll, Question Box, or Link Sticker">
                    </div>
                </div>
                <div class="mcc-alert-error d-none mt-3" id="mccManualStoryError"></div>
                <div class="mcc-modal-foot">
                    <button type="button" class="mcc-btn-ghost js-mcc-close-manual">Cancel</button>
                    <button type="submit" class="mcc-btn-primary">Save Story</button>
                </div>
            </form>
        </div>
    </div>
</div>
@endif

@if ($isAdmin)
{{-- =========================================================================
     ADMIN-ONLY SCOPED DELETE CONTENT PLAN CONFIRMATION MODAL
     ========================================================================= --}}
<div class="mcc-modal-backdrop d-none no-print" id="mccDeletePlanModal" role="dialog" aria-modal="true" aria-labelledby="mccDeletePlanModalTitle">
    <div class="mcc-modal-panel">
        <div class="mcc-modal-head">
            <div>
                <h2 class="mcc-modal-title" id="mccDeletePlanModalTitle">Delete Content Plan</h2>
                <p class="mcc-modal-sub" id="mccDeletePlanSubtitle">Confirm scoped removal for this brand and plan type.</p>
            </div>
            <button type="button" class="mcc-modal-close" id="mccCloseDeletePlanBtn" aria-label="Close">&times;</button>
        </div>

        <div class="mcc-modal-body">
            <p class="mb-3" id="mccDeletePlanHeadline" style="font-size: 0.9rem; font-weight: 600; color: #f8efe6;"></p>

            <div id="mccDeleteScopePicker" class="mb-3 d-none">
                <span class="mcc-field-label">Select Deletion Scope</span>
                <div class="mcc-radio-stack">
                    <label class="mcc-radio-opt">
                        <input type="radio" name="mcc_delete_scope" value="full_range" checked>
                        <span id="mccDeleteScopeFullLabel">Full imported plan range</span>
                    </label>
                    <label class="mcc-radio-opt" id="mccDeleteScopeMonthWrap">
                        <input type="radio" name="mcc_delete_scope" value="active_month" id="mccDeleteScopeMonthRadio">
                        <span id="mccDeleteScopeMonthLabel">Selected month only</span>
                    </label>
                </div>
            </div>

            <p id="mccDeletePlanGuardNote" style="font-size: 0.78rem; color: #b8a29a; margin: 0;"></p>

            <div class="mcc-alert-error d-none mt-3" id="mccDeletePlanError" role="alert"></div>

            <div class="mcc-modal-foot">
                <button type="button" class="mcc-btn-ghost" id="mccCancelDeletePlanBtn">Cancel</button>
                <button type="button" class="mcc-btn-danger-solid" id="mccConfirmDeletePlanBtn">
                    <i class="bx bx-trash"></i> Delete Plan
                </button>
            </div>
        </div>
    </div>
</div>
@endif

{{-- Visual Reference Click-to-Zoom Lightbox Modal --}}
<div class="mcc-lightbox-backdrop d-none no-print" id="mccVisualLightbox" role="dialog" aria-modal="true" aria-label="Visual Reference Preview">
    <div class="mcc-lightbox-inner">
        <button type="button" class="mcc-lightbox-close" id="mccCloseLightboxBtn" aria-label="Close preview">
            <i class="bx bx-x"></i>
        </button>
        <img id="mccLightboxImg" src="" alt="Approved Visual Reference Grid">
        <p id="mccLightboxCaption" class="mcc-lightbox-caption d-none"></p>
    </div>
</div>

<div class="mcc-toast no-print" id="mccToast" role="status" aria-live="polite"></div>

<script type="application/json" id="mccDayDetailsPayload">@json($dayDetailsMap, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)</script>
<script type="application/json" id="mccSlotCategoriesPayload">@json($slotCategories, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)</script>

<style>
    .mcc-canvas {
        max-width: 1180px;
        margin: 0 auto;
        padding: 4px 2px 56px;
        color: #f8efe6;
    }
    .mcc-num { font-variant-numeric: tabular-nums; }

    /* Row 1: Header */
    .mcc-header {
        display: flex;
        justify-content: space-between;
        align-items: flex-end;
        flex-wrap: wrap;
        gap: 14px;
        margin-bottom: 18px;
    }
    .mcc-back-link {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        font-size: 0.78rem;
        font-weight: 600;
        color: #b8a29a;
        text-decoration: none;
        margin-bottom: 4px;
    }
    .mcc-back-link:hover { color: #e5b8a8; }
    .mcc-title {
        font-size: 1.55rem;
        font-weight: 700;
        letter-spacing: -0.02em;
        color: #f8efe6;
        margin: 0 0 3px;
    }
    .mcc-subtitle {
        font-size: 0.84rem;
        color: #b8a29a;
        margin: 0;
    }
    .mcc-header-actions {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
    }
    .mcc-btn-primary {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        background: linear-gradient(135deg, #e5b8a8 0%, #d98f83 100%);
        color: #191013;
        border: none;
        border-radius: 999px;
        padding: 8px 16px;
        font-size: 0.81rem;
        font-weight: 700;
        text-decoration: none;
        cursor: pointer;
        transition: transform 0.14s ease, filter 0.14s ease, opacity 0.14s ease;
    }
    .mcc-btn-primary:hover:not(:disabled) { filter: brightness(1.05); transform: translateY(-1px); color: #191013; }
    .mcc-btn-primary:disabled { opacity: 0.42; cursor: not-allowed; }
    .mcc-btn-ghost {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        background: rgba(255, 255, 255, 0.03);
        color: #e5d5ce;
        border: 1px solid rgba(229, 184, 168, 0.22);
        border-radius: 999px;
        padding: 7px 14px;
        font-size: 0.8rem;
        font-weight: 600;
        text-decoration: none;
        cursor: pointer;
        transition: border-color 0.14s ease, color 0.14s ease;
    }
    .mcc-btn-ghost:hover { border-color: rgba(229, 184, 168, 0.45); color: #f8efe6; }
    .mcc-btn-sm { padding: 6px 13px; font-size: 0.78rem; }
    .mcc-btn-xs { padding: 5px 11px; font-size: 0.74rem; line-height: 1.25; }

    /* Tier 1: Primary Brand Underline Bar */
    .mcc-brand-tabs {
        display: flex;
        align-items: center;
        gap: 28px;
        flex-wrap: wrap;
        border-bottom: 1px solid rgba(255, 255, 255, 0.08);
        margin-bottom: 14px;
    }
    .mcc-brand-utab {
        position: relative;
        display: inline-flex;
        align-items: center;
        padding: 4px 2px 12px;
        margin-bottom: -1px;
        font-size: 0.9rem;
        font-weight: 500;
        color: #8c756d;
        text-decoration: none;
        border-bottom: 1.5px solid transparent;
        transition: color 0.14s ease, border-color 0.14s ease;
    }
    .mcc-brand-utab:hover { color: #e5d5ce; }
    .mcc-brand-utab.is-active {
        color: #f8efe6;
        font-weight: 600;
        border-bottom-color: #e5b8a8;
    }

    /* Tier 2: Unified View Segmented Control + Minimal Month Switcher */
    .mcc-toolbar-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 12px;
        margin-bottom: 16px;
    }
    .mcc-tabs {
        display: inline-flex;
        align-items: center;
        gap: 2px;
        padding: 3px;
        border-radius: 10px;
        background: rgba(18, 11, 14, 0.65);
        border: 1px solid rgba(255, 255, 255, 0.07);
    }
    .mcc-tab {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 6px 13px;
        border-radius: 8px;
        font-size: 0.78rem;
        font-weight: 500;
        color: #9b857e;
        text-decoration: none;
        white-space: nowrap;
        transition: all 0.14s ease;
    }
    .mcc-tab:hover { color: #f8efe6; }
    .mcc-tab.is-active {
        background: rgba(229, 184, 168, 0.14);
        color: #f8efe6;
        font-weight: 600;
    }
    .mcc-tab-count {
        font-size: 0.7rem;
        color: #8c756d;
    }
    .mcc-tab.is-active .mcc-tab-count { color: #e5b8a8; }

    .mcc-month-cluster {
        display: inline-flex;
        align-items: center;
        gap: 10px;
    }
    .mcc-month-nav {
        display: inline-flex;
        align-items: center;
        gap: 4px;
    }
    .mcc-nav-arrow-min {
        width: 28px;
        height: 28px;
        border-radius: 8px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        color: #9b857e;
        border: none;
        background: transparent;
        text-decoration: none;
        font-size: 1.1rem;
        transition: color 0.14s ease, background 0.14s ease;
    }
    .mcc-nav-arrow-min:hover { background: rgba(255, 255, 255, 0.05); color: #f8efe6; }
    .mcc-month-label {
        font-size: 0.84rem;
        font-weight: 600;
        color: #f8efe6;
        min-width: 72px;
        text-align: center;
        letter-spacing: 0.01em;
    }
    .mcc-today-link {
        font-size: 0.74rem;
        font-weight: 600;
        color: #e5b8a8;
        text-decoration: none;
    }
    .mcc-today-link:hover { text-decoration: underline; }

    /* Quiet Context & Action Sub-Bar */
    .mcc-subbar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 10px;
        margin-bottom: 14px;
    }
    .mcc-phase-bar {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 6px;
    }
    .mcc-phase-pill {
        background: transparent;
        border: 1px solid rgba(229, 184, 168, 0.16);
        color: #b8a29a;
        border-radius: 999px;
        padding: 4px 12px;
        font-size: 0.74rem;
        font-weight: 600;
        cursor: pointer;
        transition: all 0.14s ease;
    }
    .mcc-phase-pill:hover { color: #f8efe6; border-color: rgba(229, 184, 168, 0.36); }
    .mcc-phase-pill.is-active {
        background: rgba(212, 163, 115, 0.16);
        border-color: rgba(212, 163, 115, 0.45);
        color: #f3d9a4;
    }
    .mcc-text-btn {
        background: none;
        border: none;
        color: #b8a29a;
        font-size: 0.76rem;
        font-weight: 600;
        cursor: pointer;
        padding: 2px 4px;
    }
    .mcc-text-btn:hover { color: #e5b8a8; }
    .mcc-subbar-meta {
        font-size: 0.78rem;
        color: #9b857e;
        font-weight: 500;
    }
    .mcc-subbar-actions {
        display: inline-flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
        margin-left: auto;
    }
    .mcc-btn-danger-ghost {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        background: rgba(253, 164, 175, 0.06);
        color: #fda4af;
        border: 1px solid rgba(253, 164, 175, 0.28);
        border-radius: 999px;
        padding: 7px 14px;
        font-size: 0.8rem;
        font-weight: 600;
        cursor: pointer;
        text-decoration: none;
        transition: border-color 0.16s ease, background 0.16s ease;
    }
    .mcc-btn-danger-ghost:hover {
        border-color: rgba(253, 164, 175, 0.52);
        background: rgba(253, 164, 175, 0.13);
        color: #fecdd3;
    }
    .mcc-btn-danger-solid {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        background: linear-gradient(135deg, #f43f5e 0%, #be123c 100%);
        color: #fff5f7;
        border: none;
        border-radius: 999px;
        padding: 8px 16px;
        font-size: 0.81rem;
        font-weight: 700;
        cursor: pointer;
    }
    .mcc-btn-danger-solid:disabled { opacity: 0.5; cursor: not-allowed; }
    .mcc-btn-danger-ghost.mcc-btn-xs { padding: 4px 11px; font-size: 0.74rem; }

    /* Unified Blueprint Panels (Minimal Editorial Surface — Collapsed by Default) */
    .mcc-bp-surface {
        background: linear-gradient(180deg, rgba(30, 19, 24, 0.88) 0%, rgba(19, 13, 16, 0.94) 100%);
        border: 1px solid rgba(229, 184, 168, 0.14);
        border-radius: 14px;
        overflow: hidden;
        transition: border-color 0.16s ease;
    }
    .mcc-bp-surface:hover { border-color: rgba(229, 184, 168, 0.24); }
    .mcc-bp-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        padding: 13px 20px;
    }
    .mcc-bp-surface.is-open .mcc-bp-head {
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
    }
    .mcc-bp-head-trigger {
        appearance: none;
        border: none;
        background: transparent;
        padding: 0;
        text-align: left;
        cursor: pointer;
        flex: 1;
        min-width: 0;
    }
    .mcc-bp-title {
        font-size: 0.92rem;
        font-weight: 600;
        line-height: 1.3 !important;
        letter-spacing: 0.01em;
        color: #f8efe6;
        margin: 0 !important;
    }
    .mcc-bp-head-right {
        display: inline-flex;
        align-items: center;
        gap: 14px;
        flex-shrink: 0;
    }
    .mcc-bp-ghost-link {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        font-size: 0.76rem;
        font-weight: 500;
        color: #b8a29a;
        text-decoration: none;
        padding: 4px 10px;
        border-radius: 999px;
        border: 1px solid rgba(229, 184, 168, 0.16);
        transition: color 0.14s ease, border-color 0.14s ease;
    }
    .mcc-bp-ghost-link:hover { color: #f8efe6; border-color: rgba(229, 184, 168, 0.38); }
    .mcc-bp-toggle-btn {
        appearance: none;
        border: none;
        background: transparent;
        display: inline-flex;
        align-items: center;
        gap: 4px;
        padding: 4px 2px;
        font-size: 0.76rem;
        font-weight: 500;
        color: #b8a29a;
        cursor: pointer;
        transition: color 0.14s ease;
    }
    .mcc-bp-toggle-btn:hover { color: #e5b8a8; }
    .mcc-bp-caret {
        font-size: 1.05rem;
        transition: transform 0.16s ease;
    }
    .mcc-bp-surface.is-open .mcc-bp-caret { transform: rotate(180deg); color: #e5b8a8; }

    .mcc-bp-body { padding: 0 20px 22px; }

    /* Borderless Underline Sub-Tabs */
    .mcc-bp-underline-tabs {
        display: flex;
        align-items: center;
        gap: 22px;
        flex-wrap: wrap;
        border-bottom: 1px solid rgba(255, 255, 255, 0.08);
        margin-bottom: 20px;
    }
    .mcc-bp-utab {
        appearance: none;
        border: none;
        border-bottom: 1.5px solid transparent;
        margin-bottom: -1px;
        background: transparent;
        color: #9b857e;
        font-size: 0.8rem;
        font-weight: 500;
        padding: 12px 2px 10px;
        cursor: pointer;
        transition: color 0.14s ease, border-color 0.14s ease;
    }
    .mcc-bp-utab:hover { color: #f3e4da; }
    .mcc-bp-utab.is-active {
        color: #f8efe6;
        font-weight: 600;
        border-bottom-color: #e5b8a8;
    }

    .mcc-bp-doc-meta { margin-bottom: 16px; }
    .mcc-bp-doc-title {
        font-size: 0.88rem;
        font-weight: 600;
        color: #f8efe6;
    }
    .mcc-bp-doc-sub {
        font-size: 0.76rem;
        color: #9b857e;
        margin-top: 2px;
        line-height: 1.5;
    }
    .mcc-bp-eyebrow {
        font-size: 0.67rem;
        font-weight: 700;
        letter-spacing: 0.08em;
        text-transform: uppercase;
        color: #c9a79b;
        margin-bottom: 6px;
    }
    .mcc-bp-eyebrow.is-blush { color: #e8b5b0; }
    .mcc-bp-eyebrow.is-amber { color: #fcd378; }
    .mcc-bp-strong {
        color: #fff6f0;
        font-weight: 600;
    }

    /* Subtle Tinted Callout Surface (Compliance & Distribution / Color Grading) */
    .mcc-bp-callout {
        background: rgba(255, 255, 255, 0.025);
        border-left: 2px solid rgba(221, 162, 158, 0.62);
        border-radius: 0 10px 10px 0;
        padding: 14px 18px;
        max-width: 60rem;
        margin-bottom: 22px;
    }
    .mcc-bp-callout.is-grading {
        background: rgba(255, 255, 255, 0.02);
        border-left-color: rgba(221, 162, 158, 0.50);
    }
    .mcc-bp-note-block {
        border-left: 1px solid rgba(229, 184, 168, 0.52);
        padding-left: 16px;
        max-width: 56rem;
        margin-bottom: 22px;
    }
    .mcc-bp-note-prose {
        font-size: 0.82rem;
        color: #d2c1b9;
        line-height: 1.72;
        margin: 0;
    }
    .mcc-bp-lead-prose {
        font-size: 0.83rem;
        color: #cbb8b0;
        line-height: 1.65;
        max-width: 52rem;
        margin: 0 0 18px;
    }
    .mcc-bp-hairline-airy {
        border-top: 1px solid rgba(255, 255, 255, 0.06);
        margin: 22px 0;
    }
    .mcc-bp-hairline-tinted {
        border-top: 1px solid rgba(221, 162, 158, 0.20);
        margin: 22px 0;
    }

    /* Airy Minimal Tables with Visible Blush-Rose Dividers */
    .mcc-bp-table-wrap { overflow-x: auto; -webkit-overflow-scrolling: touch; }
    .mcc-bp-table {
        width: 100%;
        border-collapse: collapse;
        font-size: 0.81rem;
    }
    .mcc-bp-table th {
        text-align: left;
        font-size: 0.67rem;
        font-weight: 700;
        letter-spacing: 0.07em;
        text-transform: uppercase;
        color: #9b857e;
        padding: 8px 12px 10px;
        border-bottom: 1px solid rgba(221, 162, 158, 0.24);
    }
    .mcc-bp-table.mcc-bp-table-airy th:first-child,
    .mcc-bp-table.mcc-bp-table-airy td:first-child { padding-left: 0; }
    .mcc-bp-table.mcc-bp-table-airy td {
        padding: 14px 12px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        vertical-align: middle;
    }
    .mcc-bp-table.mcc-bp-table-tinted tbody td {
        border-bottom: 1px solid rgba(221, 162, 158, 0.20);
    }
    .mcc-bp-table.mcc-bp-table-templates tbody tr.is-slot-group-end td {
        border-bottom: 1px solid rgba(221, 162, 158, 0.28);
        padding-bottom: 16px;
    }
    .mcc-bp-table tbody tr:last-child td { border-bottom: none; }
    .mcc-bp-mix-pct { color: #ffffff; font-weight: 700; font-size: 0.86rem; }
    .mcc-bp-mix-reels { color: #9b857e; font-size: 0.78rem; font-weight: 500; }

    /* Moodboard 5-Column Balanced Swatch Cards */
    .mcc-swatch-grid-5 {
        display: grid;
        grid-template-columns: repeat(5, minmax(0, 1fr));
        gap: 12px;
    }
    .mcc-swatch-card {
        display: flex;
        flex-direction: column;
        gap: 9px;
        min-width: 0;
        background: rgba(255, 255, 255, 0.02);
        border: 1px solid rgba(255, 255, 255, 0.08);
        border-radius: 12px;
        padding: 14px;
    }
    .mcc-swatch-col-head {
        display: flex;
        align-items: center;
        gap: 10px;
        min-width: 0;
    }
    .mcc-swatch-dot {
        width: 26px;
        height: 26px;
        border-radius: 50%;
        border: 1px solid rgba(255, 255, 255, 0.28);
        box-shadow: 0 2px 6px rgba(0, 0, 0, 0.35);
        flex-shrink: 0;
    }
    .mcc-swatch-role {
        font-size: 0.8rem;
        font-weight: 700;
        color: #ffffff;
        line-height: 1.3;
    }
    .mcc-swatch-hex-mono {
        font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
        font-size: 0.73rem;
        color: #9b857e;
        letter-spacing: 0.02em;
    }
    .mcc-swatch-hex-mono.is-crisp { color: #e2d0c8; font-weight: 600; margin-top: 2px; }
    .mcc-swatch-usage {
        font-size: 0.75rem;
        color: #b7a299;
        line-height: 1.56;
    }

    /* Moodboard 3-Column Motion/Pacing/Sonic + Cover Brief Spec Cards */
    .mcc-bp-motion-3col {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 14px;
    }
    .mcc-bp-spec-card {
        display: flex;
        flex-direction: column;
        gap: 7px;
        background: rgba(255, 255, 255, 0.02);
        border: 1px solid rgba(255, 255, 255, 0.07);
        border-radius: 12px;
        padding: 16px;
    }
    .mcc-bp-kv { display: flex; flex-direction: column; gap: 5px; }
    .mcc-bp-kv-key {
        font-size: 0.75rem;
        font-weight: 700;
        letter-spacing: 0.02em;
        color: #e5b8a8;
    }
    .mcc-bp-kv-key.is-accent-blush { color: #f4ccc8; }
    .mcc-bp-kv-key.is-accent-amber { color: #fcd882; }
    .mcc-bp-kv-key.is-accent-sky { color: #b4e4fd; }
    .mcc-bp-kv-val {
        font-size: 0.8rem;
        color: #cbb8b0;
        line-height: 1.65;
    }

    /* Story Blueprint: Category Legend, Tinted Template Code Pills, Keyword Pills & Campaign Callout */
    .mcc-story-legend-bar {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
        margin-bottom: 16px;
        padding-bottom: 12px;
        border-bottom: 1px solid rgba(221, 162, 158, 0.16);
    }
    .mcc-legend-pill { gap: 5px; }
    .mcc-stack-pills-row {
        display: inline-flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 5px;
    }
    .mcc-stack-code-pill {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 28px;
        padding: 2px 7px;
        border-radius: 6px;
        font-size: 11px;
        font-weight: 700;
        line-height: 1.3;
        border: 1px solid rgba(221, 162, 158, 0.34);
        background: rgba(221, 162, 158, 0.12);
        color: #f0cfc9;
    }
    .mcc-stack-code-pill.is-s1,
    .mcc-stack-code-pill.is-tone-blush { background: rgba(221, 162, 158, 0.16); border-color: rgba(221, 162, 158, 0.44); color: #f4ccc8; }
    .mcc-stack-code-pill.is-s2,
    .mcc-stack-code-pill.is-tone-violet { background: rgba(167, 139, 250, 0.15); border-color: rgba(167, 139, 250, 0.42); color: #ddd0ff; }
    .mcc-stack-code-pill.is-s3,
    .mcc-stack-code-pill.is-tone-gold { background: rgba(245, 158, 11, 0.15); border-color: rgba(245, 158, 11, 0.42); color: #fcd882; }
    .mcc-stack-code-pill.is-s4,
    .mcc-stack-code-pill.is-tone-coral { background: rgba(240, 136, 114, 0.17); border-color: rgba(240, 136, 114, 0.45); color: #fab9aa; }
    .mcc-stack-code-pill.is-s5,
    .mcc-stack-code-pill.is-tone-sky { background: rgba(56, 189, 248, 0.15); border-color: rgba(56, 189, 248, 0.42); color: #b4e4fd; }

    .mcc-keyword-pill {
        display: inline-flex;
        align-items: center;
        padding: 2px 9px;
        border-radius: 999px;
        font-size: 11px;
        font-weight: 700;
        letter-spacing: 0.04em;
        background: rgba(221, 162, 158, 0.15);
        border: 1px solid rgba(221, 162, 158, 0.38);
        color: #f6d5d1;
    }
    .mcc-tpl-slot-cell {
        display: inline-flex;
        align-items: center;
        gap: 8px;
    }
    .mcc-tpl-slot-num {
        font-size: 0.78rem;
        font-weight: 700;
        color: #e5d5ce;
        min-width: 20px;
    }
    .mcc-comp-id-mono {
        font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
        font-size: 0.76rem;
        font-weight: 500;
        color: #efe2db;
        letter-spacing: 0.01em;
    }

    /* Active Campaign Amber Callout Card */
    .mcc-campaign-callout {
        background: rgba(245, 158, 11, 0.05);
        border: 1px solid rgba(251, 191, 36, 0.20);
        border-left: 2px solid rgba(251, 191, 36, 0.72);
        border-radius: 12px;
        padding: 20px 22px;
    }
    .mcc-campaign-head {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 10px 16px;
        padding-bottom: 14px;
        border-bottom: 1px solid rgba(251, 191, 36, 0.16);
    }
    .mcc-campaign-title {
        font-size: 1rem;
        font-weight: 700;
        color: #ffffff;
        margin: 0 !important;
        line-height: 1.35 !important;
    }
    .mcc-campaign-badge {
        display: inline-flex;
        align-items: center;
        padding: 3px 10px;
        border-radius: 999px;
        font-size: 0.72rem;
        font-weight: 600;
        background: rgba(251, 191, 36, 0.14);
        border: 1px solid rgba(251, 191, 36, 0.40);
        color: #fde68a;
        white-space: nowrap;
    }
    .mcc-campaign-segments {
        display: flex;
        flex-direction: column;
        gap: 14px;
        padding-top: 14px;
    }
    .mcc-campaign-seg {
        display: grid;
        grid-template-columns: 168px minmax(0, 1fr);
        gap: 14px;
        align-items: baseline;
        padding-bottom: 12px;
        border-bottom: 1px solid rgba(251, 191, 36, 0.11);
    }
    .mcc-campaign-seg:last-child {
        padding-bottom: 0;
        border-bottom: none;
    }
    .mcc-campaign-seg-lbl {
        font-size: 0.68rem;
        font-weight: 700;
        letter-spacing: 0.07em;
        text-transform: uppercase;
        color: #fcd378;
    }
    .mcc-campaign-seg-text {
        font-size: 0.84rem;
        line-height: 1.66;
        color: #e2d4cc;
        margin: 0;
    }

    /* Cover Editing Brief — Balanced 2-Side Editorial Layout (~65% Left / ~35% Right) */
    .mcc-cover-brief-split {
        display: grid;
        grid-template-columns: minmax(0, 1.85fr) minmax(240px, 1fr);
        gap: 24px;
        align-items: start;
    }
    .mcc-cover-brief-rules {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 14px;
    }
    .mcc-cover-rule-span { grid-column: 1 / -1; }
    .mcc-cover-brief-visual {
        display: flex;
        flex-direction: column;
        align-items: flex-start;
        padding-left: 24px;
        border-left: 1px solid rgba(221, 162, 158, 0.20);
    }
    .mcc-visual-zoom-trigger {
        position: relative;
        appearance: none;
        border: 1px solid rgba(229, 184, 168, 0.18);
        background: rgba(14, 9, 12, 0.55);
        border-radius: 12px;
        padding: 6px;
        cursor: zoom-in;
        display: inline-flex;
        max-width: 100%;
        overflow: hidden;
        transition: border-color 0.16s ease, transform 0.16s ease;
    }
    .mcc-visual-zoom-trigger:hover {
        border-color: rgba(229, 184, 168, 0.45);
        transform: translateY(-1px);
    }
    .mcc-visual-zoom-trigger img {
        display: block;
        max-width: 100%;
        max-height: 360px;
        width: auto;
        height: auto;
        object-fit: contain;
        border-radius: 8px;
    }
    .mcc-visual-zoom-hint {
        position: absolute;
        bottom: 12px;
        right: 12px;
        display: inline-flex;
        align-items: center;
        gap: 4px;
        padding: 3px 9px;
        border-radius: 999px;
        font-size: 0.7rem;
        font-weight: 600;
        background: rgba(18, 11, 14, 0.84);
        border: 1px solid rgba(229, 184, 168, 0.3);
        color: #f8efe6;
    }
    .mcc-cover-visual-caption {
        font-size: 0.75rem;
        color: #a9938b;
        line-height: 1.55;
        margin: 10px 0 0;
    }

    /* Click-to-Zoom Lightbox Modal */
    .mcc-lightbox-backdrop {
        position: fixed;
        inset: 0;
        z-index: 2080;
        background: rgba(8, 5, 7, 0.88);
        display: flex;
        align-items: center;
        justify-content: center;
        padding: 24px;
    }
    .mcc-lightbox-inner {
        position: relative;
        max-width: min(820px, 94vw);
        max-height: 92vh;
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 12px;
    }
    .mcc-lightbox-inner img {
        max-width: 100%;
        max-height: 80vh;
        width: auto;
        height: auto;
        object-fit: contain;
        border-radius: 14px;
        border: 1px solid rgba(229, 184, 168, 0.25);
        box-shadow: 0 24px 60px rgba(0, 0, 0, 0.65);
    }
    .mcc-lightbox-caption {
        max-width: 640px;
        text-align: center;
        font-size: 0.8rem;
        color: #cbb8b0;
        line-height: 1.5;
        margin: 0;
    }
    .mcc-lightbox-close {
        position: absolute;
        top: -12px;
        right: -12px;
        width: 34px;
        height: 34px;
        border-radius: 50%;
        border: 1px solid rgba(229, 184, 168, 0.3);
        background: #1b1216;
        color: #f8efe6;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 1.25rem;
        cursor: pointer;
    }
    .mcc-lightbox-close:hover { border-color: #e5b8a8; color: #e5b8a8; }

    /* Stories Separated Cards & Clear Week Theme Dividers */
    .mcc-stories-stack {
        display: flex;
        flex-direction: column;
        gap: 10px;
    }
    .mcc-week-group-head {
        display: flex;
        align-items: baseline;
        flex-wrap: wrap;
        gap: 8px 10px;
        padding: 4px 2px 6px;
        margin-top: 2px;
    }
    .mcc-week-group-head.is-week-break,
    .mcc-week-group-head:not(:first-child) {
        margin-top: 28px;
        padding-top: 22px;
        border-top: 1px solid rgba(221, 162, 158, 0.28);
    }
    .mcc-week-group-tag {
        font-size: 0.72rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.08em;
        color: #e5b8a8;
    }
    .mcc-week-group-range { font-size: 0.75rem; color: #9b857e; }
    .mcc-week-group-theme { font-size: 0.86rem; font-weight: 600; color: #f8efe6; }
    .mcc-preview-badges {
        display: flex;
        flex-wrap: wrap;
        gap: 6px;
        margin-top: 10px;
    }
    .mcc-preview-badge-pill {
        display: inline-flex;
        align-items: center;
        padding: 3px 10px;
        border-radius: 999px;
        font-size: 0.73rem;
        font-weight: 600;
        background: rgba(110, 231, 183, 0.11);
        border: 1px solid rgba(110, 231, 183, 0.28);
        color: #6ee7b7;
    }
    select.mcc-control {
        appearance: none !important;
        -webkit-appearance: none !important;
        white-space: nowrap !important;
        overflow: hidden !important;
        text-overflow: ellipsis !important;
        padding-right: 2.1rem !important;
        background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 16 16' fill='none'%3E%3Cpath d='M4 6l4 4 4-4' stroke='%23e5b8a8' stroke-width='1.75' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E") !important;
        background-repeat: no-repeat !important;
        background-position: right 0.65rem center !important;
        background-size: 12px 12px !important;
    }
    select.mcc-control::picker-icon { display: none !important; }
    /* Live Execution to Date — Neon Glow Progress Bar + Moving Light Comet */
    .mcc-exec-card {
        background: #161012;
        border: 1px solid rgba(255, 255, 255, 0.08);
        border-radius: 12px;
        padding: 13px 16px 14px;
        margin-bottom: 16px;
        overflow: visible;
    }
    .mcc-exec-top {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 8px 14px;
        margin-bottom: 10px;
    }
    .mcc-exec-left,
    .mcc-exec-right {
        display: inline-flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 10px;
    }
    .mcc-exec-label {
        font-size: 0.81rem;
        font-weight: 600;
        color: #f8efe6;
        letter-spacing: 0.01em;
    }
    .mcc-exec-status-pill {
        display: inline-flex;
        align-items: center;
        padding: 2px 9px;
        border-radius: 999px;
        font-size: 0.69rem;
        font-weight: 700;
        letter-spacing: 0.04em;
        text-transform: uppercase;
        border: 1px solid rgba(255, 255, 255, 0.12);
        background: rgba(255, 255, 255, 0.04);
        color: #b8a29a;
    }
    .mcc-exec-status-pill.is-on_track {
        background: rgba(16, 185, 129, 0.14);
        border-color: rgba(52, 211, 153, 0.42);
        color: #6ee7b7;
    }
    .mcc-exec-status-pill.is-in_progress {
        background: rgba(245, 158, 11, 0.14);
        border-color: rgba(251, 191, 36, 0.42);
        color: #fcd882;
    }
    .mcc-exec-status-pill.is-behind {
        background: rgba(244, 63, 94, 0.13);
        border-color: rgba(244, 63, 94, 0.40);
        color: #fda4af;
    }
    .mcc-exec-breakdown {
        font-size: 0.76rem;
        color: #a9938b;
        font-weight: 500;
    }
    .mcc-exec-pct {
        font-size: 0.94rem;
        font-weight: 700;
        color: #f8efe6;
        letter-spacing: -0.01em;
    }
    .mcc-exec-pct.is-on_track { color: #6ee7b7; }
    .mcc-exec-pct.is-in_progress { color: #fcd882; }
    .mcc-exec-pct.is-behind { color: #fda4af; }
    .mcc-exec-track-wrap {
        position: relative;
        padding: 3px 0;
        overflow: visible;
    }
    .mcc-exec-track {
        position: relative;
        width: 100%;
        height: 8px;
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.06);
        overflow: visible;
    }
    .mcc-exec-fill {
        position: relative;
        height: 100%;
        border-radius: 999px;
        min-width: 0;
        background: linear-gradient(90deg, #d97593 0%, #DDA29E 35%, #FFC857 70%, #6ee7b7 100%);
        background-size: 200% 100%;
        box-shadow:
            0 0 8px rgba(221, 162, 158, 0.36),
            0 0 14px rgba(110, 231, 183, 0.24);
        transition: width 0.45s cubic-bezier(0.22, 1, 0.36, 1);
        animation: mccNeonEnergyFlow 2.8s linear infinite;
    }
    .mcc-exec-fill.is-on_track {
        background: linear-gradient(90deg, #DDA29E 0%, #FFC857 38%, #34d399 72%, #6ee7b7 100%);
        background-size: 200% 100%;
        box-shadow:
            0 0 9px rgba(52, 211, 153, 0.46),
            0 0 18px rgba(16, 185, 129, 0.28);
    }
    .mcc-exec-fill.is-in_progress {
        background: linear-gradient(90deg, #d97593 0%, #DDA29E 35%, #FFC857 72%, #fde68a 100%);
        background-size: 200% 100%;
        box-shadow:
            0 0 8px rgba(244, 143, 177, 0.36),
            0 0 14px rgba(255, 200, 87, 0.26);
    }
    .mcc-exec-fill.is-behind {
        background: linear-gradient(90deg, #e11d48 0%, #f43f5e 38%, #F48FB1 74%, #DDA29E 100%);
        background-size: 200% 100%;
        box-shadow:
            0 0 8px rgba(244, 63, 94, 0.42),
            0 0 15px rgba(244, 143, 177, 0.24);
    }
    .mcc-exec-comet {
        position: absolute;
        top: 50%;
        left: 3%;
        transform: translate(-50%, -50%);
        pointer-events: none;
        z-index: 4;
        will-change: left;
        animation: mccNeonCometGlide 2.6s ease-in-out infinite alternate;
    }
    .mcc-exec-comet-tail {
        position: absolute;
        top: 50%;
        left: 50%;
        width: 52px;
        height: 6px;
        border-radius: 999px;
        transform: translate(-50%, -50%);
        background: linear-gradient(
            90deg,
            rgba(255, 255, 255, 0) 0%,
            rgba(255, 255, 255, 0.48) 50%,
            rgba(255, 255, 255, 0) 100%
        );
        filter: blur(0.6px);
    }
    .mcc-exec-comet-orb {
        position: relative;
        display: block;
        width: 8px;
        height: 8px;
        border-radius: 999px;
        background: #ffffff;
        box-shadow:
            0 0 6px rgba(255, 255, 255, 0.92),
            0 0 12px rgba(244, 143, 177, 0.55),
            0 0 18px rgba(110, 231, 183, 0.35);
    }
    @keyframes mccNeonCometGlide {
        0% { left: 4%; }
        100% { left: 96%; }
    }
    @keyframes mccNeonEnergyFlow {
        0% { background-position: 200% 0; }
        100% { background-position: 0% 0; }
    }

    /* Overdue Alert Badges & Accents */
    .mcc-overdue-pill {
        display: inline-flex;
        align-items: center;
        padding: 2px 8px;
        border-radius: 999px;
        font-size: 10.5px;
        font-weight: 700;
        letter-spacing: 0.04em;
        text-transform: uppercase;
        background: rgba(244, 63, 94, 0.14);
        border: 1px solid rgba(244, 63, 94, 0.44);
        color: #fda4af;
        white-space: nowrap;
    }
    .mcc-overdue-tag {
        display: inline-flex;
        align-items: center;
        padding: 1px 6px;
        border-radius: 5px;
        font-size: 10px;
        font-weight: 700;
        letter-spacing: 0.04em;
        text-transform: uppercase;
        background: rgba(244, 63, 94, 0.13);
        border: 1px solid rgba(244, 63, 94, 0.40);
        color: #fda4af;
        white-space: nowrap;
    }

    .mcc-subbar-quiet { margin-bottom: 10px; }
    .mcc-quick-months {
        display: inline-flex;
        align-items: center;
        gap: 10px;
        flex-wrap: wrap;
        font-size: 0.74rem;
        color: #7d6861;
    }
    .mcc-quick-months-lbl { font-weight: 500; }
    .mcc-quick-month-link {
        color: #9b857e;
        text-decoration: none;
        padding: 1px 2px;
        border-bottom: 1px solid transparent;
        transition: color 0.14s ease, border-color 0.14s ease;
    }
    .mcc-quick-month-link:hover { color: #f8efe6; }
    .mcc-quick-month-link.is-current {
        color: #e5b8a8;
        font-weight: 600;
        border-bottom-color: rgba(221, 162, 158, 0.55);
    }

    /* Main Surfaces (Single-Level Container — Anti-Nesting Compliant) */
    .mcc-month-surface,
    .mcc-list-surface,
    .mcc-empty-surface {
        background: #161012;
        border: 1px solid rgba(255, 255, 255, 0.07);
        border-radius: 16px;
        overflow: hidden;
    }
    .mcc-empty-surface {
        padding: 52px 24px;
        text-align: center;
    }
    .mcc-empty-icon { font-size: 2.2rem; color: #d4a373; margin-bottom: 10px; }
    .mcc-empty-title { font-size: 1.12rem; font-weight: 700; color: #f8efe6; margin: 0 0 8px; }
    .mcc-empty-desc {
        font-size: 0.85rem;
        color: #b8a29a;
        max-width: 480px;
        margin: 0 auto 20px;
        line-height: 1.55;
    }

    /* Minimalistic Month Calendar Grid */
    .mcc-grid-scroll { overflow-x: auto; }
    .mcc-weekdays-row,
    .mcc-week-row {
        display: grid;
        grid-template-columns: repeat(7, minmax(126px, 1fr));
    }
    .mcc-weekdays-row {
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        background: rgba(12, 8, 10, 0.55);
    }
    .mcc-weekday-head {
        padding: 10px 12px;
        font-size: 0.68rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.08em;
        color: #8c756d;
    }
    .mcc-week-row { border-bottom: 1px solid rgba(255, 255, 255, 0.045); }
    .mcc-week-row:last-child { border-bottom: none; }
    .mcc-day-cell {
        appearance: none;
        background: transparent;
        border: none;
        border-right: 1px solid rgba(255, 255, 255, 0.045);
        min-height: 104px;
        padding: 11px 12px;
        text-align: left;
        display: flex;
        flex-direction: column;
        justify-content: space-between;
        gap: 8px;
        cursor: pointer;
        color: #f8efe6;
        transition: background 0.14s ease;
    }
    .mcc-day-cell:last-child { border-right: none; }
    .mcc-day-cell:hover { background: rgba(221, 162, 158, 0.055); }
    .mcc-day-cell.is-outside { opacity: 0.30; }
    .mcc-day-cell.is-empty { justify-content: flex-start; }
    .mcc-day-cell.is-empty .mcc-day-num { color: #6d5852; font-weight: 500; }
    .mcc-day-cell.is-today {
        background: rgba(221, 162, 158, 0.075);
        box-shadow: inset 0 2px 0 #DDA29E;
    }
    .mcc-day-top { display: flex; align-items: center; justify-content: space-between; gap: 6px; }
    .mcc-day-num { font-size: 0.82rem; font-weight: 700; color: #f8efe6; }
    .mcc-today-badge {
        font-size: 0.62rem;
        font-weight: 700;
        padding: 1px 7px;
        border-radius: 999px;
        background: rgba(221, 162, 158, 0.20);
        border: 1px solid rgba(221, 162, 158, 0.36);
        color: #f4ccc8;
    }
    .mcc-cell-overdue-marker {
        display: inline-flex;
        align-items: center;
        gap: 4px;
    }
    .mcc-cell-overdue-dot {
        width: 6px;
        height: 6px;
        border-radius: 999px;
        background: #fb7185;
        box-shadow: 0 0 6px rgba(244, 63, 94, 0.65);
        flex-shrink: 0;
    }
    .mcc-cell-overdue-lbl {
        font-size: 0.6rem;
        font-weight: 700;
        letter-spacing: 0.04em;
        text-transform: uppercase;
        color: #fda4af;
    }
    .mcc-day-items {
        display: flex;
        flex-direction: column;
        gap: 6px;
        min-width: 0;
        margin-top: auto;
    }
    .mcc-cell-reel-chip {
        display: flex;
        align-items: center;
        gap: 6px;
        padding: 3px 7px;
        border-radius: 6px;
        background: rgba(255, 255, 255, 0.035);
        border: 1px solid rgba(255, 255, 255, 0.06);
        font-size: 0.71rem;
        line-height: 1.3;
        color: #f4e6de;
        min-width: 0;
    }
    .mcc-cell-reel-chip.is-published {
        background: rgba(16, 185, 129, 0.10);
        border-color: rgba(52, 211, 153, 0.28);
        color: #a7f3d0;
    }
    .mcc-cell-reel-chip.is-overdue {
        background: rgba(244, 63, 94, 0.08);
        border-color: rgba(244, 63, 94, 0.28);
    }
    .mcc-cell-reel-dot {
        width: 5px;
        height: 5px;
        border-radius: 50%;
        background: #DDA29E;
        flex-shrink: 0;
    }
    .mcc-cell-reel-chip.is-published .mcc-cell-reel-dot { background: #34d399; }
    .mcc-cell-reel-chip.is-overdue .mcc-cell-reel-dot { background: #fb7185; }
    .mcc-cell-reel-title {
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
        min-width: 0;
    }
    .mcc-cell-more { font-size: 0.66rem; color: #8c756d; padding-left: 2px; }
    .mcc-cell-story-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 6px;
        min-width: 0;
    }
    .mcc-cell-theme-line {
        font-size: 0.7rem;
        color: #9b857e;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
        min-width: 0;
        flex: 1;
    }
    .mcc-cell-story-pill {
        display: inline-flex;
        align-items: center;
        padding: 1px 7px;
        border-radius: 999px;
        font-size: 0.66rem;
        font-weight: 700;
        background: rgba(255, 255, 255, 0.05);
        border: 1px solid rgba(255, 255, 255, 0.09);
        color: #cbb8b0;
        flex-shrink: 0;
    }
    .mcc-cell-story-pill.is-done {
        background: rgba(16, 185, 129, 0.14);
        border-color: rgba(52, 211, 153, 0.38);
        color: #6ee7b7;
    }
    .mcc-cell-story-pill.is-overdue {
        background: rgba(244, 63, 94, 0.10);
        border-color: rgba(244, 63, 94, 0.34);
        color: #fda4af;
    }

    /* Stories Tab — Distinct Closed vs. Opened Day Cards */
    .mcc-story-day-block {
        background: #161012;
        border: 1px solid rgba(255, 255, 255, 0.07);
        border-radius: 14px;
        overflow: hidden;
        transition: background-color 0.18s ease, border-color 0.18s ease, box-shadow 0.18s ease;
    }
    .mcc-story-day-block:hover {
        border-color: rgba(221, 162, 158, 0.22);
    }
    .mcc-story-day-block.is-open {
        background: linear-gradient(180deg, #21161A 0%, #191114 100%);
        border-color: rgba(221, 162, 158, 0.36);
        box-shadow: 0 10px 28px rgba(0, 0, 0, 0.28);
    }
    .mcc-story-day-head {
        width: 100%;
        background: transparent;
        border: none;
        padding: 14px 20px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        text-align: left;
        cursor: pointer;
        color: #f8efe6;
        transition: background-color 0.16s ease, border-color 0.16s ease;
    }
    .mcc-story-day-head:hover { background: rgba(221, 162, 158, 0.05); }
    .mcc-story-day-block.is-open .mcc-story-day-head {
        background: #24181B;
        border-bottom: 1px solid rgba(221, 162, 158, 0.24);
    }
    .mcc-story-day-block.is-open .mcc-story-day-head:hover { background: #291B1F; }
    .mcc-story-day-left {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 10px;
        min-width: 0;
    }
    .mcc-story-day-right {
        display: flex;
        align-items: center;
        gap: 10px;
        flex-shrink: 0;
    }
    .mcc-day-pill {
        display: inline-flex;
        align-items: center;
        padding: 2px 9px;
        border-radius: 999px;
        font-size: 0.72rem;
        font-weight: 700;
        background: rgba(229, 184, 168, 0.12);
        color: #e5b8a8;
    }
    .mcc-story-date {
        font-size: 0.79rem;
        font-weight: 600;
        color: #9b857e;
        white-space: nowrap;
    }
    .mcc-story-theme {
        font-size: 0.9rem;
        font-weight: 600;
        color: #f8efe6;
    }
    .mcc-muted-pill {
        display: inline-flex;
        align-items: center;
        padding: 2px 8px;
        border-radius: 999px;
        font-size: 0.69rem;
        font-weight: 600;
        background: rgba(255, 255, 255, 0.05);
        color: #b8a29a;
    }
    .mcc-muted-pill.is-rose { background: rgba(229, 184, 168, 0.12); color: #e5b8a8; }
    .mcc-muted-pill.is-champagne { background: rgba(212, 163, 115, 0.12); color: #d4a373; }
    .mcc-muted-pill.is-emerald { background: rgba(110, 231, 183, 0.12); color: #6ee7b7; }
    .mcc-day-fraction {
        font-size: 0.79rem;
        font-weight: 700;
        color: #b8a29a;
    }
    .mcc-day-fraction.is-done { color: #6ee7b7; }
    .mcc-accordion-caret {
        font-size: 1.05rem;
        color: #8c756d;
        transition: transform 0.15s ease;
    }
    .mcc-story-day-block.is-open .mcc-accordion-caret { transform: rotate(180deg); color: #e5b8a8; }

    /* Minimalist 3-Column Story Slot Rows with Tinted Dividers & Emerald Published State */
    .mcc-story-slots-list {
        padding: 0;
        background: rgba(18, 12, 15, 0.38);
    }
    .mcc-slot-row {
        display: grid;
        grid-template-columns: 186px minmax(0, 1fr) auto;
        gap: 18px;
        align-items: start;
        padding: 15px 20px;
        border-bottom: 1px solid rgba(221, 162, 158, 0.22);
        border-left: 2px solid transparent;
        transition: background-color 0.16s ease, border-left-color 0.16s ease;
    }
    .mcc-slot-row:last-child { border-bottom: none; }
    .mcc-slot-row.is-overdue {
        border-left-color: rgba(244, 63, 94, 0.58);
    }
    .mcc-slot-row.is-published,
    .mcc-slot-row[data-slot-status="published"] {
        background: rgba(16, 185, 129, 0.07);
        border-left-color: rgba(52, 211, 153, 0.72);
    }
    .mcc-drawer-slot-row {
        padding: 14px 12px;
        margin: 0 -12px;
        border-bottom: 1px solid rgba(221, 162, 158, 0.22);
        border-left: 2px solid transparent;
        transition: background-color 0.16s ease, border-left-color 0.16s ease;
    }
    .mcc-drawer-slot-row:last-child { border-bottom: none; }
    .mcc-drawer-slot-row.is-overdue {
        border-left-color: rgba(244, 63, 94, 0.58);
    }
    .mcc-drawer-slot-row.is-published,
    .mcc-drawer-slot-row[data-slot-status="published"] {
        background: rgba(16, 185, 129, 0.07);
        border-left-color: rgba(52, 211, 153, 0.72);
    }
    .mcc-slot-left {
        display: flex;
        flex-direction: column;
        align-items: flex-start;
        gap: 7px;
        padding-top: 1px;
    }
    .mcc-slot-code-line {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        font-size: 0.79rem;
        white-space: nowrap;
    }
    .mcc-slot-code { font-weight: 700; color: #e5b8a8; }
    .mcc-slot-sep { color: #6d5852; }
    .mcc-slot-time { color: #9b857e; font-size: 0.74rem; }
    .mcc-slot-meta-badges {
        display: inline-flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 6px;
    }
    .mcc-tpl-badge {
        display: inline-flex;
        align-items: center;
        padding: 2px 7px;
        border-radius: 6px;
        font-size: 0.7rem;
        font-weight: 600;
        line-height: 1.3;
        background: rgba(255, 255, 255, 0.07);
        color: #dfd2cc;
    }
    .mcc-slot-type-pill {
        display: inline-flex;
        align-items: center;
        padding: 2px 8px;
        border-radius: 6px;
        font-size: 11.2px;
        font-weight: 600;
        line-height: 1.3;
        letter-spacing: 0.04em;
        text-transform: uppercase;
        border: 1px solid rgba(221, 162, 158, 0.34);
        background: rgba(221, 162, 158, 0.12);
        color: #f0cfc9;
        white-space: nowrap;
    }
    /* Distinct Restrained Luxury Tints for Brand-Aware Story Categories */
    .mcc-slot-type-pill.is-s1,
    .mcc-slot-type-pill.is-tone-blush {
        background: rgba(221, 162, 158, 0.16);
        border-color: rgba(221, 162, 158, 0.44);
        color: #f4ccc8;
    }
    .mcc-slot-type-pill.is-s2,
    .mcc-slot-type-pill.is-tone-violet {
        background: rgba(167, 139, 250, 0.15);
        border-color: rgba(167, 139, 250, 0.42);
        color: #ddd0ff;
    }
    .mcc-slot-type-pill.is-s3,
    .mcc-slot-type-pill.is-tone-gold {
        background: rgba(245, 158, 11, 0.15);
        border-color: rgba(245, 158, 11, 0.42);
        color: #fcd882;
    }
    .mcc-slot-type-pill.is-s4,
    .mcc-slot-type-pill.is-tone-coral {
        background: rgba(240, 136, 114, 0.17);
        border-color: rgba(240, 136, 114, 0.45);
        color: #fab9aa;
    }
    .mcc-slot-type-pill.is-s5,
    .mcc-slot-type-pill.is-tone-sky {
        background: rgba(56, 189, 248, 0.15);
        border-color: rgba(56, 189, 248, 0.42);
        color: #b4e4fd;
    }

    .mcc-slot-center {
        min-width: 0;
        display: flex;
        flex-direction: column;
        gap: 7px;
    }
    .mcc-slot-field {
        display: flex;
        align-items: baseline;
        gap: 9px;
        min-width: 0;
    }
    .mcc-slot-field.is-sticker-row { align-items: center; }
    .mcc-slot-field-lbl {
        flex-shrink: 0;
        width: 58px;
        font-size: 0.61rem;
        font-weight: 700;
        letter-spacing: 0.08em;
        text-transform: uppercase;
        color: #7d6861;
    }
    .mcc-slot-field-lbl.is-copy { color: #c9a79b; }
    .mcc-slot-field-lbl.is-review { color: #d4a373; width: auto; }
    .mcc-slot-field-lbl.is-footage { color: #7d6861; }
    .mcc-slot-field-lbl.is-sticker { color: #b89488; }

    .mcc-slot-copy-text {
        font-size: 0.87rem;
        line-height: 1.54;
        color: #f8efe6;
        font-weight: 500;
        word-break: break-word;
    }
    .mcc-slot-footage-text {
        font-size: 0.77rem;
        line-height: 1.5;
        color: #9b857e;
        word-break: break-word;
    }
    .mcc-slot-review-block {
        display: flex;
        flex-direction: column;
        gap: 3px;
        border-left: 1.5px solid rgba(212, 163, 115, 0.55);
        padding-left: 11px;
        margin: 1px 0;
    }
    .mcc-slot-review-text {
        font-size: 0.84rem;
        line-height: 1.56;
        color: #f3e0c2;
        word-break: break-word;
    }
    .mcc-sticker-pill {
        display: inline-flex;
        align-items: center;
        padding: 2px 9px;
        border-radius: 999px;
        font-size: 0.72rem;
        font-weight: 500;
        background: rgba(229, 184, 168, 0.10);
        border: 1px solid rgba(229, 184, 168, 0.22);
        color: #e5b8a8;
    }

    .mcc-slot-right {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        flex-shrink: 0;
        padding-top: 1px;
    }
    .mcc-icon-copy {
        width: 28px;
        height: 28px;
        border-radius: 8px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        background: transparent;
        border: 1px solid rgba(255, 255, 255, 0.08);
        color: #9b857e;
        font-size: 0.9rem;
        cursor: pointer;
        transition: all 0.14s ease;
    }
    .mcc-icon-copy:hover { border-color: rgba(229, 184, 168, 0.36); color: #f8efe6; }
    .mcc-icon-copy.is-copied { border-color: rgba(110, 231, 183, 0.45); color: #6ee7b7; }

    /* Single Clickable Cycling Status Pill */
    .mcc-cycle-pill {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
        min-width: 92px;
        padding: 5px 12px;
        border-radius: 999px;
        font-size: 0.73rem;
        font-weight: 600;
        cursor: pointer;
        transition: all 0.15s ease;
        user-select: none;
    }
    .mcc-cycle-pill:disabled { opacity: 0.55; cursor: default; }
    .mcc-status-dot {
        width: 6px;
        height: 6px;
        border-radius: 50%;
        flex-shrink: 0;
    }
    .mcc-cycle-pill.is-pending {
        background: rgba(255, 255, 255, 0.04);
        border: 1px solid rgba(255, 255, 255, 0.12);
        color: #b8a29a;
    }
    .mcc-cycle-pill.is-pending .mcc-status-dot { background: #9b857e; }
    .mcc-cycle-pill.is-pending:hover:not(:disabled) { border-color: rgba(229, 184, 168, 0.32); color: #f8efe6; }

    .mcc-cycle-pill.is-ready,
    .mcc-cycle-pill.is-edited {
        background: rgba(245, 158, 11, 0.12);
        border: 1px solid rgba(245, 158, 11, 0.34);
        color: #fbbf24;
    }
    .mcc-cycle-pill.is-ready .mcc-status-dot,
    .mcc-cycle-pill.is-edited .mcc-status-dot { background: #fbbf24; }

    .mcc-cycle-pill.is-published {
        background: rgba(110, 231, 183, 0.13);
        border: 1px solid rgba(110, 231, 183, 0.38);
        color: #6ee7b7;
    }
    .mcc-cycle-pill.is-published .mcc-status-dot { background: #6ee7b7; }

    /* Reels Tab — Distinct Separated Editorial Cards with Green Published & Open Caption States */
    .mcc-reel-cards-stack {
        display: flex;
        flex-direction: column;
        gap: 16px;
    }
    .mcc-reel-card {
        position: relative;
        overflow: hidden;
        background: #161012;
        border: 1px solid rgba(255, 255, 255, 0.08);
        border-radius: 14px;
        padding: 0;
        transition: background-color 0.18s ease, border-color 0.18s ease, box-shadow 0.18s ease;
    }
    .mcc-reel-card:hover {
        border-color: rgba(221, 162, 158, 0.24);
    }
    .mcc-reel-card.is-caption-open {
        background: linear-gradient(180deg, #21161A 0%, #191114 100%);
        border-color: rgba(221, 162, 158, 0.36);
        box-shadow: 0 10px 28px rgba(0, 0, 0, 0.28);
    }
    .mcc-reel-card.is-overdue {
        border-left: 2px solid rgba(244, 63, 94, 0.72);
    }
    .mcc-reel-card.is-published,
    .mcc-reel-card[data-reel-status="published"] {
        background: linear-gradient(180deg, rgba(16, 185, 129, 0.07) 0%, rgba(16, 185, 129, 0.05) 100%), #161012;
        border-left: 2px solid rgba(52, 211, 153, 0.72);
    }
    .mcc-reel-card.is-caption-open.is-published,
    .mcc-reel-card.is-caption-open[data-reel-status="published"] {
        background: linear-gradient(180deg, rgba(16, 185, 129, 0.08) 0%, rgba(16, 185, 129, 0.05) 100%), #21161A;
        border-color: rgba(221, 162, 158, 0.36);
        border-left: 2px solid rgba(52, 211, 153, 0.78);
    }
    .mcc-drawer-reel-row {
        padding: 14px 12px;
        margin: 0 -12px;
        border-bottom: 1px solid rgba(221, 162, 158, 0.20);
        border-left: 2px solid transparent;
        transition: background-color 0.16s ease, border-left-color 0.16s ease;
    }
    .mcc-drawer-reel-row:last-child { border-bottom: none; }
    .mcc-drawer-reel-row.is-overdue {
        border-left-color: rgba(244, 63, 94, 0.72);
    }
    .mcc-drawer-reel-row.is-published,
    .mcc-drawer-reel-row[data-reel-status="published"] {
        background: rgba(16, 185, 129, 0.07);
        border-left-color: rgba(52, 211, 153, 0.72);
    }
    .mcc-reel-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 12px;
        padding: 15px 20px;
        border-bottom: 1px solid rgba(221, 162, 158, 0.20);
        transition: background-color 0.16s ease;
    }
    .mcc-reel-card.is-caption-open .mcc-reel-head {
        background: #24181B;
        border-bottom-color: rgba(221, 162, 158, 0.26);
    }
    .mcc-reel-card.is-published .mcc-reel-head,
    .mcc-reel-card[data-reel-status="published"] .mcc-reel-head {
        background: rgba(16, 185, 129, 0.04);
    }
    .mcc-reel-card.is-caption-open.is-published .mcc-reel-head,
    .mcc-reel-card.is-caption-open[data-reel-status="published"] .mcc-reel-head {
        background: rgba(16, 185, 129, 0.06);
    }
    .mcc-reel-head-left,
    .mcc-reel-head-right {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px 10px;
    }
    /* Color-Coded Reel Pillar / Category Badges (Matching Stories Category Badges) */
    .mcc-reel-pillar-badge {
        display: inline-flex;
        align-items: center;
        padding: 2px 8px;
        border-radius: 6px;
        font-size: 11.2px;
        font-weight: 600;
        line-height: 1.3;
        letter-spacing: 0.03em;
        border: 1px solid rgba(221, 162, 158, 0.36);
        background: rgba(221, 162, 158, 0.14);
        color: #f0cfc9;
        white-space: nowrap;
    }
    .mcc-reel-pillar-badge.is-pillar-transformation {
        background: rgba(167, 139, 250, 0.15);
        border-color: rgba(167, 139, 250, 0.42);
        color: #ddd0ff;
    }
    .mcc-reel-pillar-badge.is-pillar-giveaway {
        background: rgba(245, 158, 11, 0.15);
        border-color: rgba(245, 158, 11, 0.42);
        color: #fcd882;
    }
    .mcc-reel-pillar-badge.is-pillar-education {
        background: rgba(56, 189, 248, 0.15);
        border-color: rgba(56, 189, 248, 0.42);
        color: #b4e4fd;
    }
    .mcc-reel-pillar-badge.is-pillar-ugc {
        background: rgba(221, 162, 158, 0.16);
        border-color: rgba(221, 162, 158, 0.44);
        color: #f4ccc8;
    }
    .mcc-reel-pillar-badge.is-pillar-luxury {
        background: rgba(240, 136, 114, 0.17);
        border-color: rgba(240, 136, 114, 0.45);
        color: #fab9aa;
    }
    .mcc-reel-title {
        font-size: 0.98rem;
        font-weight: 700;
        line-height: 1.35 !important;
        color: #f8efe6;
        margin: 0 !important;
        letter-spacing: -0.005em;
    }
    .mcc-reel-branch-cue {
        font-size: 0.72rem;
        color: #8c756d;
        margin-right: 2px;
    }

    /* Cover Ready Toggle Pill — Restrained Red When Missing -> Crisp Green When Ready */
    .mcc-cover-toggle {
        appearance: none;
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 5px 11px;
        border-radius: 999px;
        font-size: 0.73rem;
        font-weight: 600;
        background: rgba(244, 63, 94, 0.10);
        border: 1px solid rgba(244, 63, 94, 0.35);
        color: #fda4af;
        cursor: pointer;
        white-space: nowrap;
        transition: all 0.16s ease;
    }
    .mcc-cover-toggle:hover:not(:disabled) {
        background: rgba(244, 63, 94, 0.16);
        border-color: rgba(244, 63, 94, 0.52);
        color: #fecdd3;
    }
    .mcc-cover-toggle.is-ready {
        background: rgba(16, 185, 129, 0.15);
        border-color: rgba(52, 211, 153, 0.44);
        color: #6ee7b7;
        box-shadow: inset 0 0 0 1px rgba(52, 211, 153, 0.14);
    }
    .mcc-cover-toggle.is-ready:hover:not(:disabled) {
        background: rgba(16, 185, 129, 0.22);
        border-color: rgba(52, 211, 153, 0.60);
        color: #a7f3d0;
    }
    .mcc-cover-toggle.is-ready .js-cover-icon { font-weight: 800; }
    .mcc-cover-toggle:disabled { opacity: 0.55; cursor: default; }

    /* Interactive Single-Line Reel Status Select Dropdown */
    .mcc-reel-status-select {
        appearance: none !important;
        -webkit-appearance: none !important;
        border-radius: 999px;
        padding: 5px 26px 5px 12px;
        font-size: 0.73rem;
        font-weight: 600;
        line-height: 1.25;
        cursor: pointer;
        outline: none;
        white-space: nowrap;
        background-repeat: no-repeat;
        background-position: right 9px center;
        background-size: 10px 10px;
        background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='10' height='10' viewBox='0 0 16 16' fill='none'%3E%3Cpath d='M4 6l4 4 4-4' stroke='%23b8a29a' stroke-width='1.8' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E");
        transition: all 0.15s ease;
    }
    .mcc-reel-status-select::picker-icon { display: none !important; }
    .mcc-reel-status-select option { background: #191014; color: #f8efe6; }
    .mcc-reel-status-select.is-pending {
        background-color: rgba(255, 255, 255, 0.04);
        border: 1px solid rgba(255, 255, 255, 0.14);
        color: #c7b4ad;
    }
    .mcc-reel-status-select.is-edited {
        background-color: rgba(245, 158, 11, 0.12);
        border: 1px solid rgba(245, 158, 11, 0.36);
        color: #fbbf24;
    }
    .mcc-reel-status-select.is-published {
        background-color: rgba(110, 231, 183, 0.13);
        border: 1px solid rgba(110, 231, 183, 0.40);
        color: #6ee7b7;
    }
    .mcc-reel-status-select:hover:not(:disabled) { filter: brightness(1.08); }
    .mcc-reel-status-select:disabled { opacity: 0.55; cursor: default; }

    .mcc-icon-btn {
        background: transparent;
        border: none;
        color: #8c756d;
        padding: 4px 6px;
        border-radius: 8px;
        cursor: pointer;
    }
    .mcc-icon-btn:hover { color: #fda4af; background: rgba(253, 164, 175, 0.08); }
    .mcc-reel-body {
        display: flex;
        flex-direction: column;
        gap: 12px;
        padding: 16px 20px;
    }
    .mcc-reel-hooks {
        display: flex;
        flex-direction: column;
        gap: 8px;
    }
    .mcc-hook-line {
        display: flex;
        align-items: baseline;
        gap: 12px;
        min-width: 0;
    }
    .mcc-reel-field-lbl {
        flex-shrink: 0;
        width: 78px;
        font-size: 0.62rem;
        font-weight: 700;
        letter-spacing: 0.08em;
        text-transform: uppercase;
        color: #8c756d;
    }
    .mcc-reel-field-lbl.is-visual { color: #c9a79b; }
    .mcc-reel-field-lbl.is-onscreen { color: #d4a373; }
    .mcc-reel-visual-text {
        font-size: 0.87rem;
        line-height: 1.54;
        color: #f8efe6;
        font-weight: 500;
        word-break: break-word;
    }
    .mcc-reel-onscreen-text {
        font-size: 0.82rem;
        line-height: 1.52;
        color: #b8a29a;
        font-weight: 400;
        word-break: break-word;
    }

    .mcc-caption-toggle-wrap {
        padding: 12px 20px;
        border-top: 1px solid rgba(221, 162, 158, 0.20);
        transition: background-color 0.16s ease, border-color 0.16s ease;
    }
    .mcc-caption-toggle-wrap.is-open {
        background: rgba(36, 24, 27, 0.56);
        border-top-color: rgba(221, 162, 158, 0.26);
    }
    .mcc-drawer-reel-row .mcc-caption-toggle-wrap {
        padding: 10px 0 0;
        margin-top: 10px;
        background: transparent;
    }
    .mcc-caption-bar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
    }
    .mcc-caption-toggle {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        background: none;
        border: none;
        padding: 0;
        font-size: 0.77rem;
        font-weight: 600;
        color: #b8a29a;
        cursor: pointer;
    }
    .mcc-caption-toggle:hover,
    .mcc-caption-toggle[aria-expanded="true"] { color: #e5b8a8; }
    .mcc-caption-toggle[aria-expanded="true"] i { transform: rotate(180deg); }
    .mcc-caption-drawer {
        margin-top: 10px;
        padding-top: 10px;
        border-top: 1px solid rgba(221, 162, 158, 0.14);
        font-size: 0.83rem;
        line-height: 1.58;
        color: #e9ddd6;
    }
    .mcc-hashtags-line {
        font-size: 0.75rem;
        color: #d4a373;
        margin-top: 6px;
    }

    /* Slide-Over Day Drawer */
    .mcc-drawer-backdrop {
        position: fixed;
        inset: 0;
        background: rgba(8, 5, 6, 0.62);
        z-index: 2040;
    }
    .mcc-drawer {
        position: fixed;
        top: 0;
        right: 0;
        bottom: 0;
        width: min(520px, 96vw);
        background: #171013;
        border-left: 1px solid rgba(229, 184, 168, 0.18);
        z-index: 2045;
        display: flex;
        flex-direction: column;
        transform: translateX(102%);
        transition: transform 0.2s ease;
    }
    .mcc-drawer.is-open { transform: translateX(0); }
    .mcc-drawer-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        padding: 16px 20px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
    }
    .mcc-drawer-brand-cue {
        font-size: 0.7rem;
        font-weight: 700;
        letter-spacing: 0.08em;
        text-transform: uppercase;
        color: #d4a373;
    }
    .mcc-drawer-title { font-size: 1.08rem; font-weight: 700; color: #f8efe6; margin: 2px 0 0; }
    .mcc-drawer-body { flex: 1; overflow-y: auto; padding: 16px 20px 32px; }
    .mcc-drawer-section {
        padding-bottom: 16px;
        margin-bottom: 16px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
    }
    .mcc-drawer-section:last-child { border-bottom: none; margin-bottom: 0; }
    .mcc-drawer-eyebrow {
        font-size: 0.7rem;
        font-weight: 700;
        letter-spacing: 0.08em;
        text-transform: uppercase;
        color: #9b857e;
        margin-bottom: 10px;
    }

    /* Modals */
    .mcc-modal-backdrop {
        position: fixed;
        inset: 0;
        background: rgba(8, 5, 6, 0.74);
        z-index: 2060;
        display: flex;
        align-items: center;
        justify-content: center;
        padding: 16px;
        overflow-y: auto;
    }
    .mcc-modal-panel {
        width: min(600px, 100%);
        max-height: calc(100dvh - 32px);
        background: #191114;
        border: 1px solid rgba(229, 184, 168, 0.22);
        border-radius: 18px;
        display: flex;
        flex-direction: column;
        overflow: hidden;
    }
    .mcc-modal-lg { width: min(760px, 100%); }
    .mcc-modal-head {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        gap: 12px;
        padding: 18px 22px 14px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        flex-shrink: 0;
    }
    .mcc-modal-title { font-size: 1.06rem; font-weight: 700; color: #f8efe6; margin: 0 0 2px; }
    .mcc-modal-sub { font-size: 0.78rem; color: #b8a29a; margin: 0; }
    .mcc-modal-close {
        background: none;
        border: none;
        color: #b8a29a;
        font-size: 1.5rem;
        line-height: 1;
        cursor: pointer;
    }
    .mcc-modal-close:hover { color: #f8efe6; }
    .mcc-modal-body {
        padding: 18px 22px;
        overflow-y: auto;
        flex: 1 1 auto;
        min-height: 0;
    }
    .mcc-modal-foot {
        display: flex;
        justify-content: flex-end;
        align-items: center;
        gap: 10px;
        margin-top: 18px;
        padding-top: 14px;
        border-top: 1px solid rgba(255, 255, 255, 0.06);
    }
    .mcc-dropzone {
        display: block;
        border: 1px dashed rgba(229, 184, 168, 0.34);
        border-radius: 14px;
        padding: 22px 18px;
        text-align: center;
        cursor: pointer;
        background: rgba(255, 255, 255, 0.02);
        transition: border-color 0.14s ease, background 0.14s ease;
    }
    .mcc-dropzone:hover,
    .mcc-dropzone.is-dragover {
        border-color: #e5b8a8;
        background: rgba(229, 184, 168, 0.06);
    }
    .mcc-dropzone-icon { font-size: 1.9rem; color: #d98f83; margin-bottom: 6px; }
    .mcc-dropzone-title { font-size: 0.88rem; font-weight: 600; color: #f8efe6; }
    .mcc-dropzone-hint { font-size: 0.74rem; color: #9b857e; margin-top: 4px; }
    .mcc-field-label {
        display: block;
        font-size: 0.72rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.06em;
        color: #b8a29a;
        margin-bottom: 5px;
    }
    .mcc-control {
        background: #120c0e !important;
        border: 1px solid rgba(229, 184, 168, 0.2) !important;
        color: #f8efe6 !important;
        border-radius: 10px !important;
        font-size: 0.84rem !important;
    }
    .mcc-control:focus {
        border-color: #e5b8a8 !important;
        box-shadow: 0 0 0 2px rgba(229, 184, 168, 0.15) !important;
    }
    .mcc-control option { background: #120c0e; color: #f8efe6; }
    .mcc-radio-stack { display: flex; flex-direction: column; gap: 7px; margin-top: 4px; }
    .mcc-radio-opt {
        display: flex;
        align-items: flex-start;
        gap: 9px;
        font-size: 0.81rem;
        color: #e5d5ce;
        cursor: pointer;
    }
    .mcc-radio-opt input { margin-top: 3px; accent-color: #d98f83; }
    .mcc-alert-error {
        padding: 10px 14px;
        border-radius: 10px;
        background: rgba(253, 164, 175, 0.1);
        border: 1px solid rgba(253, 164, 175, 0.35);
        color: #fda4af;
        font-size: 0.8rem;
    }
    .mcc-preview-summary {
        display: grid;
        grid-template-columns: repeat(4, minmax(0, 1fr));
        gap: 10px;
        padding-bottom: 14px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
    }
    .mcc-prev-stat-lbl {
        font-size: 0.68rem;
        text-transform: uppercase;
        letter-spacing: 0.06em;
        color: #9b857e;
    }
    .mcc-prev-stat-val {
        font-size: 0.88rem;
        font-weight: 700;
        color: #f8efe6;
        margin-top: 2px;
    }
    .mcc-preview-notes {
        margin-top: 10px;
        padding: 9px 12px;
        border-radius: 10px;
        background: rgba(212, 163, 115, 0.11);
        border: 1px solid rgba(212, 163, 115, 0.28);
        color: #f3d9a4;
        font-size: 0.78rem;
    }
    .mcc-preview-table-wrap {
        max-height: 290px;
        overflow-y: auto;
        border-top: 1px solid rgba(255, 255, 255, 0.06);
    }
    .mcc-preview-table { width: 100%; border-collapse: collapse; font-size: 0.78rem; }
    .mcc-preview-table th {
        text-align: left;
        padding: 8px 10px;
        color: #9b857e;
        font-size: 0.68rem;
        text-transform: uppercase;
        letter-spacing: 0.06em;
        border-bottom: 1px solid rgba(255, 255, 255, 0.08);
        position: sticky;
        top: 0;
        background: #191114;
    }
    .mcc-preview-table td {
        padding: 8px 10px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.05);
        color: #f4e6de;
        vertical-align: top;
    }
    .mcc-kind-switch {
        display: inline-flex;
        padding: 3px;
        border-radius: 999px;
        background: rgba(18, 11, 14, 0.8);
        border: 1px solid rgba(255, 255, 255, 0.08);
    }
    .mcc-kind-btn {
        border: none;
        background: transparent;
        color: #b8a29a;
        padding: 5px 16px;
        border-radius: 999px;
        font-size: 0.78rem;
        font-weight: 600;
        cursor: pointer;
    }
    .mcc-kind-btn.is-active { background: rgba(229, 184, 168, 0.18); color: #f8efe6; }

    .mcc-toast {
        position: fixed;
        bottom: 22px;
        right: 22px;
        z-index: 2090;
        padding: 9px 16px;
        border-radius: 999px;
        background: #23171b;
        border: 1px solid rgba(229, 184, 168, 0.36);
        color: #f8efe6;
        font-size: 0.8rem;
        font-weight: 600;
        opacity: 0;
        pointer-events: none;
        transition: opacity 0.18s ease;
    }
    .mcc-toast.is-visible { opacity: 1; }

    @media (max-width: 1023.98px) {
        .mcc-swatch-grid-5 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .mcc-bp-motion-3col { grid-template-columns: 1fr; gap: 14px; }
        .mcc-cover-brief-split { grid-template-columns: 1fr; gap: 20px; }
        .mcc-cover-brief-visual { padding-left: 0; padding-top: 18px; border-left: none; border-top: 1px solid rgba(221, 162, 158, 0.20); }
    }
    @media (max-width: 639.98px) {
        .mcc-swatch-grid-5 { grid-template-columns: 1fr; }
        .mcc-cover-brief-rules { grid-template-columns: 1fr; }
        .mcc-campaign-seg { grid-template-columns: 1fr; gap: 4px; }
    }
    @media (max-width: 767.98px) {
        .mcc-brand-tabs { gap: 20px; }
        .mcc-toolbar-row { flex-direction: column; align-items: stretch; gap: 10px; }
        .mcc-tabs { width: 100%; justify-content: space-between; }
        .mcc-tab { flex: 1; justify-content: center; padding: 6px 8px; font-size: 0.75rem; }
        .mcc-month-cluster { justify-content: space-between; }
        .mcc-slot-row { grid-template-columns: 1fr; gap: 10px; padding: 13px 15px; }
        .mcc-slot-left { flex-direction: row; align-items: center; justify-content: space-between; width: 100%; }
        .mcc-slot-field { flex-direction: column; gap: 2px; }
        .mcc-slot-field.is-sticker-row { flex-direction: row; align-items: center; gap: 8px; }
        .mcc-slot-field-lbl,
        .mcc-reel-field-lbl { width: auto; }
        .mcc-hook-line { flex-direction: column; gap: 2px; }
        .mcc-slot-right { justify-content: flex-end; }
        .mcc-story-day-head { padding: 14px 15px; }
        .mcc-reel-head, .mcc-reel-body { padding: 14px 15px; }
        .mcc-caption-toggle-wrap { padding: 11px 15px; }
        .mcc-bp-head { padding: 12px 15px; flex-wrap: wrap; row-gap: 8px; }
        .mcc-bp-head-trigger { flex-basis: auto; }
        .mcc-bp-body { padding: 0 15px 18px; }
        .mcc-story-slots-list { padding: 0; }
        .mcc-week-group-head.is-week-break,
        .mcc-week-group-head:not(:first-child) { margin-top: 22px; padding-top: 18px; }
        .mcc-preview-summary { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .mcc-modal-backdrop { align-items: flex-start; padding: 10px; }
        .mcc-modal-panel { max-height: calc(100dvh - 20px); }
        .mcc-modal-head { padding: 14px 16px 12px; }
        .mcc-modal-body { padding: 14px 16px; }
        .mcc-dropzone { padding: 14px 12px; }
        .mcc-modal-foot { margin-top: 14px; padding-top: 12px; }
    }
    @media print {
        .no-print { display: none !important; }
        .mcc-canvas, .mcc-month-surface, .mcc-list-surface, .mcc-bp-surface, .mcc-bp-callout, .mcc-bp-spec-card, .mcc-swatch-card, .mcc-campaign-callout, .mcc-reel-card, .mcc-reel-card.is-caption-open, .mcc-reel-card.is-caption-open .mcc-reel-head, .mcc-caption-toggle-wrap.is-open, .mcc-story-day-block, .mcc-story-day-block.is-open, .mcc-story-day-block.is-open .mcc-story-day-head, .mcc-story-slots-list {
            background: #ffffff !important;
            color: #111111 !important;
            border-color: #dddddd !important;
            box-shadow: none !important;
        }
        .mcc-slot-row.is-published,
        .mcc-reel-card.is-published {
            background: #f0fdf4 !important;
            border-left-color: #10b981 !important;
        }
        .mcc-title, .mcc-story-theme, .mcc-reel-title, .mcc-day-num, .mcc-slot-copy-text, .mcc-slot-review-text, .mcc-slot-footage-text, .mcc-reel-visual-text, .mcc-reel-onscreen-text, .mcc-reel-pillar-badge, .mcc-hook-line, .mcc-bp-title, .mcc-bp-note-prose, .mcc-bp-kv-val, .mcc-bp-strong, .mcc-bp-mix-pct, .mcc-swatch-role, .mcc-swatch-hex-mono, .mcc-comp-id-mono, .mcc-campaign-title, .mcc-campaign-seg-text, .mcc-slot-type-pill, .mcc-stack-code-pill, .mcc-keyword-pill {
            color: #111111 !important;
        }
    }
</style>

<script>
(function () {
    const root = document.getElementById('mccWorkspace');
    if (!root) return;

    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '{{ csrf_token() }}';
    const activeBrand = root.dataset.brand;
    const activeMonth = root.dataset.activeMonth || '';
    const storiesPerDay = Number(root.dataset.storiesPerDay || 5);
    const todayDate = root.dataset.todayDate || '';
    const canEdit = root.dataset.canEdit === '1';
    const analyzeUrl = root.dataset.analyzeUrl;
    const importUrl = root.dataset.importUrl;
    const storeStoryUrl = root.dataset.storeStoryUrl;
    const storeReelUrl = root.dataset.storeReelUrl;
    const deletePlanUrl = root.dataset.deletePlanUrl;

    const SLOT_CYCLE = ['pending', 'ready', 'published'];
    const REEL_CYCLE = ['pending', 'edited', 'published'];

    let dayDetailsMap = {};
    try {
        dayDetailsMap = JSON.parse(document.getElementById('mccDayDetailsPayload')?.textContent || '{}');
    } catch (e) {
        dayDetailsMap = {};
    }

    const toastEl = document.getElementById('mccToast');
    let toastTimer = null;
    function showToast(msg) {
        if (!toastEl) return;
        toastEl.textContent = msg;
        toastEl.classList.add('is-visible');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => toastEl.classList.remove('is-visible'), 2800);
    }

    function escapeHtml(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function formatTemplateBadge(raw) {
        const clean = String(raw || '').trim();
        if (!clean) return '';
        const m = clean.match(/^([1-5][A-Z]{1,2})\s*\(\s*(\d+\s*s)\b/i);
        if (m) return `${m[1].toUpperCase()} · ${m[2].replace(/\s+/g, '').toLowerCase()}`;
        return clean.length > 14 ? clean.slice(0, 14) : clean;
    }

    let slotCategoriesMap = {};
    try {
        slotCategoriesMap = JSON.parse(document.getElementById('mccSlotCategoriesPayload')?.textContent || '{}');
    } catch (e) {
        slotCategoriesMap = {};
    }

    const STORY_TYPE_LABELS = { 1: 'Hook', 2: 'Transformation', 3: 'Review', 4: 'Offer CTA', 5: 'Engagement' };
    const STORY_TYPE_TONES = { 1: 'blush', 2: 'violet', 3: 'gold', 4: 'coral', 5: 'sky' };

    function storyTypeLabel(slotNum, explicitLabel) {
        if (explicitLabel) return explicitLabel;
        const cat = slotCategoriesMap[String(slotNum)] || slotCategoriesMap[Number(slotNum)];
        if (cat && cat.label) return cat.label;
        return STORY_TYPE_LABELS[Number(slotNum)] || `Story ${slotNum}`;
    }

    function storyTypeTone(slotNum, explicitTone) {
        if (explicitTone) return explicitTone;
        const cat = slotCategoriesMap[String(slotNum)] || slotCategoriesMap[Number(slotNum)];
        if (cat && cat.tone) return cat.tone;
        return STORY_TYPE_TONES[Number(slotNum)] || 'blush';
    }

    function reelPillarToneClass(pillar) {
        const p = String(pillar || '').toLowerCase().trim();
        if (!p) return 'is-pillar-default';
        if (p.includes('transform')) return 'is-pillar-transformation';
        if (p.includes('giveaway') || p.includes('offer') || p.includes('promo')) return 'is-pillar-giveaway';
        if (p.includes('problem') || p.includes('edu') || p.includes('tutorial') || p.includes('tip')) return 'is-pillar-education';
        if (p.includes('ugc') || p.includes('social proof') || p.includes('review') || p.includes('testimonial')) return 'is-pillar-ugc';
        if (p.includes('luxury') || p.includes('asmr') || p.includes('aesthetic') || p.includes('ritual')) return 'is-pillar-luxury';
        return 'is-pillar-default';
    }

    function normalizeSlotStatus(st) {
        const s = String(st || 'pending').toLowerCase();
        if (s === 'ready' || s === 'edited') return 'edited';
        if (s === 'published') return 'published';
        return 'pending';
    }

    function statusLabel(st) {
        const s = normalizeSlotStatus(st);
        return s.charAt(0).toUpperCase() + s.slice(1);
    }

    function formatExecPct(val) {
        if (val === null || val === undefined || val === '') return '—';
        const num = Number(val);
        if (Number.isNaN(num)) return '—';
        return Number.isInteger(num) ? `${num}%` : `${num.toFixed(1)}%`;
    }

    function applyExecutionSnapshot(exec) {
        if (!exec || typeof exec !== 'object') return;
        const bar = document.getElementById('mccExecutionBar');
        const pill = document.getElementById('mccExecStatusPill');
        const breakdown = document.getElementById('mccExecBreakdown');
        const pctEl = document.getElementById('mccExecPct');
        const fill = document.getElementById('mccExecFill');
        const comet = document.getElementById('mccExecComet');
        if (!bar) return;

        const statusKey = exec.status_key || 'scheduled';
        const statusLbl = exec.status_label || 'Scheduled';
        const dueTotal = Number(exec.due_total || 0);
        const pct = exec.execution_pct;
        const fillWidth = pct === null || pct === undefined ? 0 : Math.max(0, Math.min(100, Number(pct)));

        bar.dataset.execStatus = statusKey;
        bar.dataset.execPct = pct === null || pct === undefined ? '' : String(pct);
        bar.dataset.dueTotal = String(dueTotal);

        if (pill) {
            pill.textContent = statusLbl;
            pill.classList.remove('is-scheduled', 'is-on_track', 'is-in_progress', 'is-behind');
            pill.classList.add(`is-${statusKey}`);
        }
        if (breakdown) {
            if (dueTotal > 0) {
                breakdown.textContent = `Reels ${Number(exec.published_due_reels || 0)}/${Number(exec.due_reels || 0)} · Stories ${Number(exec.published_due_stories || 0)}/${Number(exec.due_stories || 0)}`;
            } else if (exec.has_plan_items === false) {
                breakdown.textContent = 'Reels 0 · Stories 0/0';
            } else {
                breakdown.textContent = '0 due yet';
            }
        }
        if (pctEl) {
            pctEl.textContent = formatExecPct(pct);
            pctEl.classList.remove('is-scheduled', 'is-on_track', 'is-in_progress', 'is-behind');
            pctEl.classList.add(`is-${statusKey}`);
        }
        if (fill) {
            fill.style.width = `${fillWidth}%`;
            fill.classList.remove('is-scheduled', 'is-on_track', 'is-in_progress', 'is-behind');
            fill.classList.add(`is-${statusKey}`);
        }
        if (comet) {
            comet.classList.toggle('d-none', fillWidth <= 0);
        }
    }

    function refreshMonthCellOverdue(dateStr) {
        if (!dateStr) return;
        const cell = dayDetailsMap[dateStr];
        if (!cell) return;
        const isPast = todayDate !== '' && dateStr < todayDate;
        const reels = cell.reels || [];
        const hasOverdueReel = isPast && reels.some(r => (r.status || 'pending') !== 'published');
        const schedStories = Number(cell.stories_scheduled || 0);
        const pubStories = Number(cell.stories_published || 0);
        const hasOverdueStories = isPast && schedStories > 0 && pubStories < schedStories;
        const hasOverdue = hasOverdueReel || hasOverdueStories;

        cell.has_overdue_reel = hasOverdueReel;
        cell.has_overdue_stories = hasOverdueStories;
        cell.has_overdue = hasOverdue;

        const cellBtn = document.querySelector(`.mcc-day-cell[data-date="${dateStr}"]`);
        cellBtn?.classList.toggle('has-overdue', hasOverdue);
        const dotEl = document.querySelector(`[data-cell-overdue-dot="${dateStr}"]`);
        dotEl?.classList.toggle('d-none', !hasOverdue);

        const storyPill = document.querySelector(`[data-cell-stories-label="${dateStr}"]`);
        if (storyPill) {
            storyPill.classList.toggle('is-overdue', hasOverdueStories);
        }
    }

    function updateStoriesTabCounterDelta(deltaStoriesPublished) {
        if (!deltaStoriesPublished) return;
        const el = document.querySelector(`[data-stories-tab-counter="${activeBrand}"]`);
        if (!el) return;
        const storiesTotal = Number(el.dataset.storiesTotal || 0);
        const nextPub = Math.max(0, Number(el.dataset.storiesPub || 0) + deltaStoriesPublished);
        el.dataset.storiesPub = String(nextPub);
        if (storiesTotal > 0) {
            el.textContent = `${nextPub}/${storiesTotal}`;
        }
    }

    async function copyTextWithFeedback(text, btn) {
        try {
            if (navigator.clipboard && navigator.clipboard.writeText) {
                await navigator.clipboard.writeText(text);
            } else {
                const ta = document.createElement('textarea');
                ta.value = text;
                document.body.appendChild(ta);
                ta.select();
                document.execCommand('copy');
                ta.remove();
            }
            if (btn) {
                const icon = btn.querySelector('i');
                btn.classList.add('is-copied');
                if (icon) icon.className = 'bx bx-check';
                setTimeout(() => {
                    btn.classList.remove('is-copied');
                    if (icon) icon.className = 'bx bx-copy';
                }, 1400);
            }
            showToast('Copied to clipboard');
        } catch (e) {
            showToast('Unable to copy automatically');
        }
    }

    // Copy + Caption collapse + Single-pill status cycling delegation
    document.addEventListener('click', (e) => {
        const copyBtn = e.target.closest('.js-mcc-copy');
        if (copyBtn) {
            e.stopPropagation();
            const txt = copyBtn.dataset.copyText || '';
            if (txt) copyTextWithFeedback(txt, copyBtn);
            return;
        }

        const capBtn = e.target.closest('.js-mcc-toggle-caption');
        if (capBtn) {
            e.stopPropagation();
            const wrap = capBtn.closest('.mcc-caption-toggle-wrap');
            const drawerEl = wrap?.querySelector('.mcc-caption-drawer');
            if (!drawerEl) return;
            const willOpen = drawerEl.classList.contains('d-none');
            drawerEl.classList.toggle('d-none', !willOpen);
            wrap.classList.toggle('is-open', willOpen);
            capBtn.closest('.mcc-reel-card')?.classList.toggle('is-caption-open', willOpen);
            capBtn.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
            return;
        }

        const reelCoverBtn = e.target.closest('.js-mcc-reel-cover-toggle');
        if (reelCoverBtn) {
            e.stopPropagation();
            toggleReelCoverReady(reelCoverBtn);
            return;
        }

        const lightboxBtn = e.target.closest('.js-mcc-open-lightbox');
        if (lightboxBtn) {
            e.stopPropagation();
            openVisualLightbox(lightboxBtn.dataset.lightboxSrc, lightboxBtn.dataset.lightboxCaption || '');
            return;
        }

        const delReelBtn = e.target.closest('.js-mcc-delete-reel');
        if (delReelBtn && canEdit) {
            e.stopPropagation();
            if (!window.confirm('Remove this Reel from the calendar?')) return;
            fetch(delReelBtn.dataset.destroyUrl, {
                method: 'DELETE',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken, 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({ month: activeMonth }),
            }).then(r => r.json()).then(d => {
                if (d.ok) {
                    delReelBtn.closest('[data-reel-id]')?.remove();
                    if (d.execution) applyExecutionSnapshot(d.execution);
                    showToast('Reel removed');
                }
            });
        }
    });

    document.addEventListener('change', (e) => {
        const slotStatusSelect = e.target.closest('.js-mcc-slot-status-select');
        if (slotStatusSelect) {
            updateSlotStatus(slotStatusSelect);
            return;
        }

        const statusSelect = e.target.closest('.js-mcc-reel-status-select');
        if (statusSelect) {
            updateReelStatus(statusSelect);
        }
    });

    // Stories Accordion (Single day toggle + Expand All / Collapse All + Rituals Phase Filter)
    function setDayBlockOpen(block, open) {
        const list = block.querySelector('.mcc-story-slots-list');
        const headBtn = block.querySelector('.js-mcc-toggle-day');
        if (!list) return;
        block.classList.toggle('is-open', open);
        list.classList.toggle('d-none', !open);
        headBtn?.setAttribute('aria-expanded', open ? 'true' : 'false');
    }

    document.querySelectorAll('.js-mcc-toggle-day').forEach(btn => {
        btn.addEventListener('click', () => {
            const block = btn.closest('.mcc-story-day-block');
            if (!block) return;
            setDayBlockOpen(block, !block.classList.contains('is-open'));
        });
    });

    const expandAllBtn = document.getElementById('mccExpandCollapseAllBtn');
    expandAllBtn?.addEventListener('click', () => {
        const willExpand = expandAllBtn.dataset.expanded !== '1';
        document.querySelectorAll('.mcc-story-day-block').forEach(block => {
            if (block.style.display === 'none') return;
            setDayBlockOpen(block, willExpand);
        });
        expandAllBtn.dataset.expanded = willExpand ? '1' : '0';
        expandAllBtn.textContent = willExpand ? 'Collapse All' : 'Expand All';
    });

    document.querySelectorAll('[data-phase-filter]').forEach(btn => {
        btn.addEventListener('click', () => {
            const phaseKey = btn.dataset.phaseFilter;
            document.querySelectorAll('[data-phase-filter]').forEach(b => b.classList.toggle('is-active', b === btn));
            document.querySelectorAll('.mcc-story-day-block').forEach(block => {
                const show = phaseKey === 'all' || block.dataset.storyPhaseKey === phaseKey;
                block.style.display = show ? '' : 'none';
            });
        });
    });

    // Interactive Story Slot Status Dropdown: Pending / Edited / Published
    async function updateSlotStatus(selectEl) {
        if (!canEdit || selectEl.disabled) return;
        const url = selectEl.dataset.updateUrl;
        const nextStatus = normalizeSlotStatus(selectEl.value);
        const prevStatus = normalizeSlotStatus(selectEl.dataset.prevStatus || 'pending');
        if (!url) return;

        const row = selectEl.closest('[data-slot-id]');
        const slotId = row?.dataset.slotId;
        const slotDate = row?.dataset.slotDate;
        const wasPublished = prevStatus === 'published';

        selectEl.disabled = true;
        try {
            const res = await fetch(url, {
                method: 'PATCH',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({ status: nextStatus, month: activeMonth }),
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok || !data.ok) throw new Error(data.message || 'Unable to update story status.');

            // Sync all matching dropdowns (list view + slide-over drawer)
            document.querySelectorAll(`[data-slot-id="${slotId}"] .js-mcc-slot-status-select`).forEach(sel => {
                sel.value = nextStatus;
                sel.dataset.prevStatus = nextStatus;
                sel.classList.remove('is-pending', 'is-edited', 'is-ready', 'is-published');
                sel.classList.add(`is-${nextStatus}`);
            });
            const isSlotOverdue = Boolean(data.slot?.is_overdue ?? (todayDate !== '' && slotDate && slotDate < todayDate && nextStatus !== 'published'));
            document.querySelectorAll(`[data-slot-id="${slotId}"]`).forEach(el => {
                el.dataset.slotStatus = nextStatus;
                el.classList.toggle('is-published', nextStatus === 'published');
                el.classList.toggle('is-overdue', isSlotOverdue);
                el.querySelector('.js-mcc-slot-overdue-tag')?.classList.toggle('d-none', !isSlotOverdue);
            });

            const nowPublished = nextStatus === 'published';
            if (wasPublished !== nowPublished) {
                updateStoriesTabCounterDelta(nowPublished ? 1 : -1);
            }

            if (data.story_day && slotDate) {
                const pub = Number(data.story_day.published_count || 0);
                const tot = Number(data.story_day.total_slots || 0) || storiesPerDay;
                const isDayOverdue = Boolean(data.story_day.is_overdue ?? (todayDate !== '' && slotDate < todayDate && tot > 0 && pub < tot));
                if (dayDetailsMap[slotDate]) {
                    dayDetailsMap[slotDate].story_day = data.story_day;
                    dayDetailsMap[slotDate].stories_published = pub;
                    dayDetailsMap[slotDate].stories_scheduled = Number(data.story_day.total_slots || 0);
                    dayDetailsMap[slotDate].stories_target = tot;
                }
                const cellLbl = document.querySelector(`[data-cell-stories-label="${slotDate}"]`);
                if (cellLbl) {
                    cellLbl.textContent = `${pub}/${tot}`;
                    cellLbl.classList.toggle('is-done', pub >= tot && tot > 0);
                    cellLbl.classList.toggle('is-overdue', isDayOverdue);
                }
                const dayProg = document.querySelector(`[data-day-progress="${slotDate}"]`);
                if (dayProg) {
                    dayProg.textContent = `${pub}/${tot}`;
                    dayProg.classList.toggle('is-done', pub >= tot && tot > 0);
                }
                const dayBlock = document.querySelector(`.mcc-story-day-block[data-story-day-date="${slotDate}"]`);
                dayBlock?.classList.toggle('is-overdue', isDayOverdue);
                const dayOverduePill = document.querySelector(`[data-day-overdue-pill="${slotDate}"]`);
                dayOverduePill?.classList.toggle('d-none', !isDayOverdue);
                refreshMonthCellOverdue(slotDate);
            }

            if (data.execution) {
                applyExecutionSnapshot(data.execution);
            }

            showToast(`Story marked ${statusLabel(nextStatus)}`);
        } catch (err) {
            selectEl.value = prevStatus;
            showToast(err?.message || 'Unable to update story');
        } finally {
            selectEl.disabled = false;
        }
    }

    // Interactive Reel Status Dropdown (Pending / Edited / Published)
    async function updateReelStatus(selectEl) {
        if (!canEdit || selectEl.disabled) return;
        const url = selectEl.dataset.updateUrl;
        const nextStatus = selectEl.value;
        const prevStatus = selectEl.dataset.prevStatus || 'pending';
        if (!url || !nextStatus) return;

        const card = selectEl.closest('[data-reel-id]');
        const reelId = card?.dataset.reelId;

        selectEl.disabled = true;
        try {
            const res = await fetch(url, {
                method: 'PATCH',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({ status: nextStatus, month: activeMonth }),
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok || !data.ok) throw new Error(data.message || 'Unable to update reel status.');

            document.querySelectorAll(`[data-reel-id="${reelId}"] .js-mcc-reel-status-select`).forEach(sel => {
                sel.value = nextStatus;
                sel.dataset.prevStatus = nextStatus;
                sel.classList.remove('is-pending', 'is-edited', 'is-published');
                sel.classList.add(`is-${nextStatus}`);
            });
            const reelDate = data.reel?.scheduled_date || card?.dataset.reelDate || '';
            const isReelOverdue = Boolean(data.reel?.is_overdue ?? (todayDate !== '' && reelDate && reelDate < todayDate && nextStatus !== 'published'));
            document.querySelectorAll(`[data-reel-id="${reelId}"]`).forEach(el => {
                el.dataset.reelStatus = nextStatus;
                el.classList.toggle('is-published', nextStatus === 'published');
                el.classList.toggle('is-overdue', isReelOverdue);
                el.querySelector('.js-mcc-reel-overdue-pill')?.classList.toggle('d-none', !isReelOverdue);
            });

            const cellChip = document.querySelector(`[data-cell-reel-id="${reelId}"]`);
            if (cellChip) {
                cellChip.classList.toggle('is-published', nextStatus === 'published');
                cellChip.classList.toggle('is-overdue', isReelOverdue);
            }

            if (data.reel && data.reel.scheduled_date && dayDetailsMap[data.reel.scheduled_date]) {
                const list = dayDetailsMap[data.reel.scheduled_date].reels || [];
                const idx = list.findIndex(r => String(r.id) === String(reelId));
                if (idx >= 0) list[idx] = data.reel;
                refreshMonthCellOverdue(data.reel.scheduled_date);
            }
            if (data.execution) {
                applyExecutionSnapshot(data.execution);
            }
            showToast(`Reel marked ${statusLabel(nextStatus)}`);
        } catch (err) {
            selectEl.value = prevStatus;
            showToast(err?.message || 'Unable to update reel');
        } finally {
            selectEl.disabled = false;
        }
    }

    // Interactive Reel Cover Ready Toggle (independent of video status)
    async function toggleReelCoverReady(btn) {
        if (!canEdit || btn.disabled) return;
        const url = btn.dataset.updateUrl;
        const currentReady = btn.dataset.coverReady === '1';
        const nextReady = !currentReady;
        if (!url) return;

        const card = btn.closest('[data-reel-id]');
        const reelId = card?.dataset.reelId;

        btn.disabled = true;
        try {
            const res = await fetch(url, {
                method: 'PATCH',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({ cover_ready: nextReady, month: activeMonth }),
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok || !data.ok) throw new Error(data.message || 'Unable to update cover status.');

            document.querySelectorAll(`[data-reel-id="${reelId}"] .js-mcc-reel-cover-toggle`).forEach(pill => {
                pill.dataset.coverReady = nextReady ? '1' : '0';
                pill.setAttribute('aria-pressed', nextReady ? 'true' : 'false');
                pill.classList.toggle('is-ready', nextReady);
                const icon = pill.querySelector('.js-cover-icon');
                const lbl = pill.querySelector('.js-cover-label');
                if (icon) icon.textContent = nextReady ? '✓' : '○';
                if (lbl) lbl.textContent = nextReady ? 'Cover Ready' : 'Cover';
            });
            document.querySelectorAll(`[data-reel-id="${reelId}"]`).forEach(el => {
                el.dataset.reelCoverReady = nextReady ? '1' : '0';
            });

            if (data.reel && data.reel.scheduled_date && dayDetailsMap[data.reel.scheduled_date]) {
                const list = dayDetailsMap[data.reel.scheduled_date].reels || [];
                const idx = list.findIndex(r => String(r.id) === String(reelId));
                if (idx >= 0) list[idx] = data.reel;
            }
            showToast(nextReady ? 'Cover marked ready' : 'Cover marked pending');
        } catch (err) {
            showToast(err?.message || 'Unable to update cover status');
        } finally {
            btn.disabled = false;
        }
    }

    // Visual Reference Lightbox
    const visualLightbox = document.getElementById('mccVisualLightbox');
    const lightboxImg = document.getElementById('mccLightboxImg');
    const lightboxCaption = document.getElementById('mccLightboxCaption');

    function openVisualLightbox(src, caption) {
        if (!visualLightbox || !lightboxImg || !src) return;
        lightboxImg.src = src;
        if (lightboxCaption) {
            lightboxCaption.textContent = caption || '';
            lightboxCaption.classList.toggle('d-none', !caption);
        }
        visualLightbox.classList.remove('d-none');
    }

    function closeVisualLightbox() {
        visualLightbox?.classList.add('d-none');
    }

    document.getElementById('mccCloseLightboxBtn')?.addEventListener('click', closeVisualLightbox);
    visualLightbox?.addEventListener('click', (e) => {
        if (e.target === visualLightbox) closeVisualLightbox();
    });

    // Day Detail Slide-Over Drawer (Minimalist + Interactive Controls)
    const drawer = document.getElementById('mccDayDrawer');
    const drawerBackdrop = document.getElementById('mccDayDrawerBackdrop');
    const drawerTitle = document.getElementById('mccDrawerDateTitle');
    const drawerBody = document.getElementById('mccDrawerBody');
    let activeDrawerDate = null;

    function openDayDrawer(dateStr) {
        const cell = dayDetailsMap[dateStr] || { date: dateStr, date_label: dateStr, reels: [], story_day: null };
        activeDrawerDate = dateStr;
        if (drawerTitle) drawerTitle.textContent = cell.date_label || dateStr;

        const reelsHtml = (cell.reels || []).length > 0
            ? cell.reels.map(r => {
                const st = r.status || 'pending';
                const cReady = Boolean(r.cover_ready);
                const rOverdue = Boolean(r.is_overdue);
                const pillarTone = reelPillarToneClass(r.pillar);
                return `
                    <div class="mcc-drawer-reel-row ${st === 'published' ? 'is-published' : ''} ${rOverdue ? 'is-overdue' : ''}" data-reel-id="${r.id}" data-reel-date="${escapeHtml(r.scheduled_date || dateStr)}" data-reel-status="${escapeHtml(st)}" data-reel-cover-ready="${cReady ? '1' : '0'}">
                        <div class="d-flex align-items-center justify-content-between gap-2 flex-wrap mb-2">
                            <div class="d-flex align-items-center gap-2 flex-wrap">
                                ${r.pillar ? `<span class="mcc-reel-pillar-badge ${pillarTone}">${escapeHtml(r.pillar)}</span>` : ''}
                                <strong style="color:#f8efe6; font-size:0.9rem;">${escapeHtml(r.service_or_topic || 'Scheduled Reel')}</strong>
                                <span class="mcc-overdue-pill js-mcc-reel-overdue-pill ${rOverdue ? '' : 'd-none'}">Overdue</span>
                            </div>
                            <div class="d-flex align-items-center gap-2 flex-wrap">
                                <button type="button" class="mcc-cover-toggle js-mcc-reel-cover-toggle ${cReady ? 'is-ready' : ''}"
                                        data-update-url="${escapeHtml(r.update_url)}" data-cover-ready="${cReady ? '1' : '0'}"
                                        aria-pressed="${cReady ? 'true' : 'false'}" ${canEdit ? '' : 'disabled'}>
                                    <span class="js-cover-icon">${cReady ? '✓' : '○'}</span>
                                    <span class="js-cover-label">${cReady ? 'Cover Ready' : 'Cover'}</span>
                                </button>
                                <select class="mcc-reel-status-select js-mcc-reel-status-select is-${escapeHtml(st)}"
                                        data-update-url="${escapeHtml(r.update_url)}" data-prev-status="${escapeHtml(st)}" ${canEdit ? '' : 'disabled'}>
                                    <option value="pending" ${st === 'pending' ? 'selected' : ''}>Pending</option>
                                    <option value="edited" ${st === 'edited' ? 'selected' : ''}>Edited</option>
                                    <option value="published" ${st === 'published' ? 'selected' : ''}>Published</option>
                                </select>
                            </div>
                        </div>
                        <div class="mcc-reel-hooks">
                            ${r.hook_visual ? `<div class="mcc-hook-line"><span class="mcc-reel-field-lbl is-visual">Visual</span><span class="mcc-reel-visual-text">${escapeHtml(r.hook_visual)}</span></div>` : ''}
                            ${r.hook_text ? `<div class="mcc-hook-line"><span class="mcc-reel-field-lbl is-onscreen">On-Screen</span><span class="mcc-reel-onscreen-text">${escapeHtml(r.hook_text)}</span></div>` : ''}
                        </div>
                        ${r.full_caption ? `
                            <div class="mcc-caption-toggle-wrap mt-2">
                                <div class="mcc-caption-bar">
                                    <button type="button" class="mcc-caption-toggle js-mcc-toggle-caption" aria-expanded="false">
                                        <span>Caption &amp; Hashtags</span><i class="bx bx-chevron-down"></i>
                                    </button>
                                    <button type="button" class="mcc-icon-copy js-mcc-copy" data-copy-text="${escapeHtml(r.full_caption)}" title="Copy caption">
                                        <i class="bx bx-copy"></i>
                                    </button>
                                </div>
                                <div class="mcc-caption-drawer d-none">${escapeHtml(r.full_caption)}</div>
                            </div>
                        ` : ''}
                    </div>
                `;
            }).join('')
            : `<div class="small" style="color:#8c756d;">No Reel scheduled on this date.</div>`;

        const sDay = cell.story_day;
        const slots = sDay?.slots || [];
        const shortPhase = sDay?.phase
            ? (String(sDay.phase).toLowerCase().includes('phase 1') || String(sDay.phase).toLowerCase().includes('pre-launch') ? 'Pre-Launch' : 'Launch')
            : '';

        const storiesHeaderMeta = sDay
            ? `<div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                    ${sDay.theme ? `<span class="fw-semibold" style="color:#f8efe6; font-size:0.88rem;">${escapeHtml(sDay.theme)}</span>` : ''}
                    ${shortPhase ? `<span class="mcc-muted-pill ${shortPhase === 'Launch' ? 'is-emerald' : 'is-champagne'}">${escapeHtml(shortPhase)}</span>` : ''}
                    ${!shortPhase && sDay.dm_keyword ? `<span class="mcc-muted-pill is-rose">DM: ${escapeHtml(sDay.dm_keyword)}</span>` : ''}
               </div>`
            : '';

        const slotsHtml = slots.length > 0
            ? slots.map(s => {
                const st = normalizeSlotStatus(s.status);
                const sOverdue = Boolean(s.is_overdue);
                const tpl = formatTemplateBadge(s.template_code);
                const sType = storyTypeLabel(s.slot_number, s.slot_type);
                const sTone = storyTypeTone(s.slot_number, s.slot_tone);
                const copyPayload = s.on_screen_copy || s.review_or_proof || s.footage_notes || '';
                return `
                    <div class="mcc-drawer-slot-row ${st === 'published' ? 'is-published' : ''} ${sOverdue ? 'is-overdue' : ''}" data-slot-id="${s.id}" data-slot-date="${escapeHtml(dateStr)}" data-slot-status="${escapeHtml(st)}">
                        <div class="d-flex align-items-center justify-content-between gap-2 mb-2 flex-wrap">
                            <div class="d-flex align-items-center gap-2 flex-wrap">
                                <span class="mcc-slot-code mcc-num">S${s.slot_number}</span>
                                ${s.scheduled_time ? `<span class="mcc-slot-time mcc-num">${escapeHtml(s.scheduled_time)}</span>` : ''}
                                ${tpl ? `<span class="mcc-tpl-badge mcc-num" title="${escapeHtml(s.template_code || '')}">${escapeHtml(tpl)}</span>` : ''}
                                <span class="mcc-slot-type-pill is-tone-${escapeHtml(sTone)}">${escapeHtml(sType)}</span>
                                <span class="mcc-overdue-tag js-mcc-slot-overdue-tag ${sOverdue ? '' : 'd-none'}">Overdue</span>
                            </div>
                            <div class="d-flex align-items-center gap-2">
                                ${copyPayload ? `<button type="button" class="mcc-icon-copy js-mcc-copy" data-copy-text="${escapeHtml(copyPayload)}" title="Copy story text"><i class="bx bx-copy"></i></button>` : ''}
                                <select class="mcc-reel-status-select js-mcc-slot-status-select is-${escapeHtml(st)}"
                                        data-update-url="${escapeHtml(s.update_url)}" data-prev-status="${escapeHtml(st)}" ${canEdit ? '' : 'disabled'}>
                                    <option value="pending" ${st === 'pending' ? 'selected' : ''}>Pending</option>
                                    <option value="edited" ${st === 'edited' ? 'selected' : ''}>Edited</option>
                                    <option value="published" ${st === 'published' ? 'selected' : ''}>Published</option>
                                </select>
                            </div>
                        </div>
                        <div class="mcc-slot-center">
                            ${s.on_screen_copy ? `<div class="mcc-slot-field"><span class="mcc-slot-field-lbl is-copy">Copy</span><span class="mcc-slot-copy-text">${escapeHtml(s.on_screen_copy)}</span></div>` : ''}
                            ${s.review_or_proof ? `<div class="mcc-slot-review-block"><span class="mcc-slot-field-lbl is-review">Review</span><span class="mcc-slot-review-text">${escapeHtml(s.review_or_proof)}</span></div>` : ''}
                            ${s.footage_notes ? `<div class="mcc-slot-field"><span class="mcc-slot-field-lbl is-footage">Footage</span><span class="mcc-slot-footage-text">${escapeHtml(s.footage_notes)}</span></div>` : ''}
                            ${s.sticker_or_cta ? `<div class="mcc-slot-field is-sticker-row"><span class="mcc-slot-field-lbl is-sticker">Sticker</span><span class="mcc-sticker-pill">${escapeHtml(s.sticker_or_cta)}</span></div>` : ''}
                        </div>
                    </div>
                `;
            }).join('')
            : `<div class="small" style="color:#8c756d;">No Story slots scheduled on this date.</div>`;

        if (drawerBody) {
            drawerBody.innerHTML = `
                <div class="mcc-drawer-section">
                    <div class="mcc-drawer-eyebrow">Scheduled Reel</div>
                    ${reelsHtml}
                </div>
                <div class="mcc-drawer-section">
                    <div class="mcc-drawer-eyebrow">Stories (${slots.length}/${storiesPerDay})</div>
                    ${storiesHeaderMeta}
                    ${slotsHtml}
                </div>
            `;
        }

        drawerBackdrop?.classList.remove('d-none');
        drawer?.classList.add('is-open');
        drawer?.setAttribute('aria-hidden', 'false');
    }

    function closeDayDrawer() {
        drawer?.classList.remove('is-open');
        drawer?.setAttribute('aria-hidden', 'true');
        drawerBackdrop?.classList.add('d-none');
    }

    document.querySelectorAll('.js-mcc-open-day').forEach(btn => {
        btn.addEventListener('click', () => openDayDrawer(btn.dataset.date));
    });
    document.getElementById('mccDrawerCloseBtn')?.addEventListener('click', closeDayDrawer);
    drawerBackdrop?.addEventListener('click', closeDayDrawer);

    // 3-Step PDF Upload & Preview Modal (Auto-Detect Default + Empty Guardrail)
    const pdfModal = document.getElementById('mccPdfModal');
    const pdfStep1 = document.getElementById('mccPdfStep1');
    const pdfStep2 = document.getElementById('mccPdfStep2');
    const pdfFileInput = document.getElementById('mccPdfFileInput');
    const pdfDropzone = document.getElementById('mccPdfDropzone');
    const pdfFilenameLabel = document.getElementById('mccPdfFilenameLabel');
    const pdfBrandSelect = document.getElementById('mccPdfBrandSelect');
    const pdfTypeSelect = document.getElementById('mccPdfTypeSelect');
    const pdfYearInput = document.getElementById('mccPdfYearInput');
    const pdfErrorBox = document.getElementById('mccPdfErrorBox');
    const applyErrorBox = document.getElementById('mccApplyErrorBox');
    const previewEmptyWarn = document.getElementById('mccPreviewEmptyWarn');
    const analyzeBtn = document.getElementById('mccAnalyzePdfBtn');
    const applyBtn = document.getElementById('mccApplyPdfBtn');
    const previewSummary = document.getElementById('mccPreviewSummary');
    const previewBadges = document.getElementById('mccPreviewBadges');
    const previewNotes = document.getElementById('mccPreviewNotes');
    const previewThead = document.getElementById('mccPreviewThead');
    const previewTbody = document.getElementById('mccPreviewTbody');
    const togglePreviewBtn = document.getElementById('mccToggleFullPreviewBtn');

    let latestPreview = null;
    let previewExpanded = false;

    function openPdfModal(presetBrand = '', presetType = '') {
        if (!pdfModal) return;
        latestPreview = null;
        previewExpanded = false;
        pdfStep1?.classList.remove('d-none');
        pdfStep2?.classList.add('d-none');
        pdfErrorBox?.classList.add('d-none');
        applyErrorBox?.classList.add('d-none');
        previewEmptyWarn?.classList.add('d-none');
        if (pdfFileInput) pdfFileInput.value = '';
        if (pdfFilenameLabel) pdfFilenameLabel.textContent = 'Drop a 30-day Content Plan PDF or click to browse';
        if (pdfBrandSelect) pdfBrandSelect.value = presetBrand || '';
        if (pdfTypeSelect) pdfTypeSelect.value = presetType || '';
        if (applyBtn) {
            applyBtn.disabled = false;
            applyBtn.innerHTML = '<i class="bx bx-check"></i> Apply to Calendar';
        }
        pdfModal.classList.remove('d-none');
    }

    function closePdfModal() { pdfModal?.classList.add('d-none'); }

    document.querySelectorAll('.js-mcc-open-pdf-preset').forEach(btn => {
        btn.addEventListener('click', () => openPdfModal(btn.dataset.presetBrand || '', btn.dataset.presetType || ''));
    });
    document.getElementById('mccClosePdfModalBtn')?.addEventListener('click', closePdfModal);
    document.getElementById('mccCancelPdfBtn')?.addEventListener('click', closePdfModal);
    pdfModal?.addEventListener('click', (e) => { if (e.target === pdfModal) closePdfModal(); });
    document.getElementById('mccBackToStep1Btn')?.addEventListener('click', () => {
        pdfStep2?.classList.add('d-none');
        pdfStep1?.classList.remove('d-none');
    });

    pdfFileInput?.addEventListener('change', () => {
        const f = pdfFileInput.files?.[0];
        if (f && pdfFilenameLabel) pdfFilenameLabel.textContent = f.name;
    });

    if (pdfDropzone && pdfFileInput) {
        ['dragenter', 'dragover'].forEach(evt => pdfDropzone.addEventListener(evt, (e) => {
            e.preventDefault();
            pdfDropzone.classList.add('is-dragover');
        }));
        ['dragleave', 'drop'].forEach(evt => pdfDropzone.addEventListener(evt, (e) => {
            e.preventDefault();
            pdfDropzone.classList.remove('is-dragover');
        }));
        pdfDropzone.addEventListener('drop', (e) => {
            const f = e.dataTransfer?.files?.[0];
            if (!f) return;
            const dt = new DataTransfer();
            dt.items.add(f);
            pdfFileInput.files = dt.files;
            if (pdfFilenameLabel) pdfFilenameLabel.textContent = f.name;
        });
    }

    function renderPreviewTable(data) {
        if (!previewThead || !previewTbody) return;
        const limit = previewExpanded ? 100 : 8;
        if (data.plan_type === 'reels') {
            previewThead.innerHTML = '<tr><th>Day</th><th>Date</th><th>Pillar &amp; Topic</th><th>Cover Lockup</th></tr>';
            const rows = (data.reels || []).slice(0, limit);
            previewTbody.innerHTML = rows.length
                ? rows.map(r => {
                    const lockup = [r.cover_lockup_category, r.cover_lockup_title].filter(Boolean).join(' · ');
                    return `<tr>
                        <td class="mcc-num">D${escapeHtml(r.day_number ?? '')}</td>
                        <td class="mcc-num">${escapeHtml(r.scheduled_date || '')}</td>
                        <td><strong>${escapeHtml(r.service_or_topic || '')}</strong>${r.pillar ? `<div style="font-size:0.72rem; color:#b8a29a;">${escapeHtml(r.pillar)}</div>` : ''}</td>
                        <td>${lockup ? escapeHtml(lockup) : '<span style="color:#8c756d;">—</span>'}</td>
                    </tr>`;
                }).join('')
                : '<tr><td colspan="4" class="text-center py-3" style="color:#8c756d;">No reels extracted.</td></tr>';
            const total = (data.reels || []).length;
            if (togglePreviewBtn) {
                togglePreviewBtn.classList.toggle('d-none', total <= 8);
                togglePreviewBtn.textContent = previewExpanded ? 'Show Fewer Rows' : `Expand All ${total} Rows`;
            }
        } else {
            previewThead.innerHTML = '<tr><th>Day</th><th>Date</th><th>Theme</th><th>Slots</th></tr>';
            const rows = (data.days || []).slice(0, limit);
            previewTbody.innerHTML = rows.length
                ? rows.map(d => `<tr>
                    <td class="mcc-num">Day ${escapeHtml(d.day_number ?? '')}</td>
                    <td class="mcc-num">${escapeHtml(d.scheduled_date || '')}</td>
                    <td><strong>${escapeHtml(d.theme || '')}</strong>${d.phase ? `<div style="font-size:0.72rem; color:#d4a373;">${escapeHtml(d.phase)}</div>` : ''}</td>
                    <td class="mcc-num">${(d.slots || []).length} stories</td>
                </tr>`).join('')
                : '<tr><td colspan="4" class="text-center py-3" style="color:#8c756d;">No story days extracted.</td></tr>';
            const total = (data.days || []).length;
            if (togglePreviewBtn) {
                togglePreviewBtn.classList.toggle('d-none', total <= 8);
                togglePreviewBtn.textContent = previewExpanded ? 'Show Fewer Rows' : `Expand All ${total} Rows`;
            }
        }
    }

    togglePreviewBtn?.addEventListener('click', () => {
        if (!latestPreview) return;
        previewExpanded = !previewExpanded;
        renderPreviewTable(latestPreview);
    });

    analyzeBtn?.addEventListener('click', async () => {
        const file = pdfFileInput?.files?.[0];
        if (!file) {
            if (pdfErrorBox) {
                pdfErrorBox.textContent = 'Please select a PDF file first.';
                pdfErrorBox.classList.remove('d-none');
            }
            return;
        }
        pdfErrorBox?.classList.add('d-none');
        applyErrorBox?.classList.add('d-none');
        analyzeBtn.disabled = true;
        analyzeBtn.textContent = 'Analyzing...';

        const fd = new FormData();
        fd.append('plan_pdf', file);
        if (pdfBrandSelect?.value) fd.append('brand', pdfBrandSelect.value);
        if (pdfTypeSelect?.value) fd.append('plan_type', pdfTypeSelect.value);
        if (pdfYearInput?.value) fd.append('start_year', pdfYearInput.value);
        if (activeMonth) fd.append('target_month', activeMonth);

        try {
            const res = await fetch(analyzeUrl, {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken, 'X-Requested-With': 'XMLHttpRequest' },
                body: fd,
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok || !data.ok) {
                throw new Error(data.message || 'Unable to analyze PDF.');
            }
            latestPreview = data;
            previewExpanded = false;

            const daysCount = Number(data.days_count || 0);
            const itemsCount = Number(data.items_count || 0);
            const isEmptyExtract = daysCount <= 0 || itemsCount <= 0;

            const rangeLabel = data.date_range_label
                || ((data.date_range_start && data.date_range_end)
                    ? `${data.date_range_start} – ${data.date_range_end}`
                    : 'Not detected');
            const planLabel = data.plan_type === 'reels' ? '30-Day Reels Plan' : '30-Day Stories Plan';
            const countLabel = data.plan_type === 'reels'
                ? `${itemsCount} Reels`
                : `${daysCount} Days · ${itemsCount} Stories`;

            if (previewSummary) {
                previewSummary.innerHTML = `
                    <div><div class="mcc-prev-stat-lbl">Brand</div><div class="mcc-prev-stat-val">${escapeHtml(data.brand_label)}</div></div>
                    <div><div class="mcc-prev-stat-lbl">Plan Type</div><div class="mcc-prev-stat-val">${escapeHtml(planLabel)}</div></div>
                    <div><div class="mcc-prev-stat-lbl">Date Range</div><div class="mcc-prev-stat-val mcc-num">${escapeHtml(rangeLabel)}</div></div>
                    <div><div class="mcc-prev-stat-lbl">Extracted</div><div class="mcc-prev-stat-val mcc-num">${escapeHtml(countLabel)}</div></div>
                `;
            }
            if (previewBadges) {
                const badgesList = Array.isArray(data.blueprint_badges) ? data.blueprint_badges.filter(Boolean) : [];
                previewBadges.classList.toggle('d-none', badgesList.length === 0);
                previewBadges.innerHTML = badgesList
                    .map(b => `<span class="mcc-preview-badge-pill">${escapeHtml(b)}</span>`)
                    .join('');
            }
            if (previewNotes) {
                const notesList = Array.isArray(data.notes) ? data.notes.filter(Boolean) : [];
                previewNotes.classList.toggle('d-none', notesList.length === 0);
                previewNotes.innerHTML = notesList.map(n => `<div>&bull; ${escapeHtml(n)}</div>`).join('');
            }
            if (previewEmptyWarn) {
                previewEmptyWarn.classList.toggle('d-none', !isEmptyExtract);
                previewEmptyWarn.textContent = isEmptyExtract
                    ? 'No calendar days or items were extracted from this PDF. Check the file format or select Auto-Detect before trying again.'
                    : '';
            }
            if (applyBtn) {
                applyBtn.disabled = isEmptyExtract;
                applyBtn.innerHTML = '<i class="bx bx-check"></i> Apply to Calendar';
            }

            renderPreviewTable(data);
            pdfStep1?.classList.add('d-none');
            pdfStep2?.classList.remove('d-none');
        } catch (err) {
            if (pdfErrorBox) {
                pdfErrorBox.textContent = err?.message || 'Unable to analyze PDF.';
                pdfErrorBox.classList.remove('d-none');
            }
        } finally {
            analyzeBtn.disabled = false;
            analyzeBtn.innerHTML = '<i class="bx bx-search-alt"></i> Analyze PDF';
        }
    });

    applyBtn?.addEventListener('click', async () => {
        if (!latestPreview?.preview_token) return;
        if (Number(latestPreview.days_count || 0) <= 0 || Number(latestPreview.items_count || 0) <= 0) return;

        const mode = document.querySelector('input[name="mcc_import_mode"]:checked')?.value || 'merge';
        applyErrorBox?.classList.add('d-none');
        applyBtn.disabled = true;
        applyBtn.textContent = 'Applying...';

        try {
            const res = await fetch(importUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({
                    preview_token: latestPreview.preview_token,
                    brand: latestPreview.brand,
                    plan_type: latestPreview.plan_type,
                    target_month: activeMonth || null,
                    import_mode: mode,
                }),
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok || !data.ok) {
                throw new Error(data.message || 'Unable to apply plan to calendar.');
            }
            showToast(data.message || 'Content plan synced.');
            window.location.href = data.redirect_url || window.location.href;
        } catch (err) {
            if (applyErrorBox) {
                applyErrorBox.textContent = err?.message || 'Unable to apply plan to calendar.';
                applyErrorBox.classList.remove('d-none');
            }
            applyBtn.disabled = false;
            applyBtn.innerHTML = '<i class="bx bx-check"></i> Apply to Calendar';
        }
    });

    // Manual Add Modal
    const manualModal = document.getElementById('mccManualModal');
    const reelForm = document.getElementById('mccManualReelForm');
    const storyForm = document.getElementById('mccManualStoryForm');

    function setManualKind(kind) {
        const isStory = kind === 'story';
        document.querySelectorAll('[data-manual-kind]').forEach(b => b.classList.toggle('is-active', b.dataset.manualKind === (isStory ? 'story' : 'reel')));
        reelForm?.classList.toggle('d-none', isStory);
        storyForm?.classList.toggle('d-none', !isStory);
    }

    function openManualModal(kind = 'reel', dateOverride = null) {
        if (!manualModal) return;
        setManualKind(kind);
        if (dateOverride) {
            const rd = document.getElementById('mccManualReelDate');
            const sd = document.getElementById('mccManualStoryDate');
            if (rd) rd.value = dateOverride;
            if (sd) sd.value = dateOverride;
        }
        manualModal.classList.remove('d-none');
    }

    function closeManualModal() { manualModal?.classList.add('d-none'); }

    document.getElementById('mccOpenManualModalBtn')?.addEventListener('click', () => openManualModal('reel'));
    document.querySelectorAll('.js-mcc-open-manual-preset').forEach(btn => {
        btn.addEventListener('click', () => openManualModal(btn.dataset.presetKind || 'reel'));
    });
    document.getElementById('mccDrawerAddReelBtn')?.addEventListener('click', () => openManualModal('reel', activeDrawerDate));
    document.getElementById('mccDrawerAddStoryBtn')?.addEventListener('click', () => openManualModal('story', activeDrawerDate));
    document.getElementById('mccCloseManualModalBtn')?.addEventListener('click', closeManualModal);
    document.querySelectorAll('.js-mcc-close-manual').forEach(b => b.addEventListener('click', closeManualModal));
    manualModal?.addEventListener('click', (e) => { if (e.target === manualModal) closeManualModal(); });
    document.querySelectorAll('[data-manual-kind]').forEach(b => b.addEventListener('click', () => setManualKind(b.dataset.manualKind)));

    reelForm?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const errBox = document.getElementById('mccManualReelError');
        errBox?.classList.add('d-none');
        try {
            const res = await fetch(storeReelUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken, 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({
                    brand: activeBrand,
                    scheduled_date: document.getElementById('mccManualReelDate')?.value,
                    pillar: document.getElementById('mccManualReelPillar')?.value,
                    service_or_topic: document.getElementById('mccManualReelTopic')?.value,
                    hook_visual: document.getElementById('mccManualReelHookV')?.value,
                    hook_text: document.getElementById('mccManualReelHookT')?.value,
                    asset_filename: document.getElementById('mccManualReelAsset')?.value,
                    dm_cta: document.getElementById('mccManualReelCta')?.value,
                    caption: document.getElementById('mccManualReelCaption')?.value,
                    hashtags: document.getElementById('mccManualReelHashtags')?.value,
                }),
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok || !data.ok) throw new Error(data.message || 'Unable to save Reel.');
            showToast('Reel added');
            window.location.reload();
        } catch (err) {
            if (errBox) { errBox.textContent = err?.message || 'Error saving Reel.'; errBox.classList.remove('d-none'); }
        }
    });

    storyForm?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const errBox = document.getElementById('mccManualStoryError');
        errBox?.classList.add('d-none');
        try {
            const res = await fetch(storeStoryUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken, 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({
                    brand: activeBrand,
                    scheduled_date: document.getElementById('mccManualStoryDate')?.value,
                    slot_number: Number(document.getElementById('mccManualStorySlot')?.value || 1),
                    template_code: document.getElementById('mccManualStoryTemplate')?.value,
                    theme: document.getElementById('mccManualStoryTheme')?.value,
                    dm_keyword: document.getElementById('mccManualStoryDm')?.value,
                    footage_notes: document.getElementById('mccManualStoryFootage')?.value,
                    on_screen_copy: document.getElementById('mccManualStoryCopy')?.value,
                    sticker_or_cta: document.getElementById('mccManualStorySticker')?.value,
                }),
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok || !data.ok) throw new Error(data.message || 'Unable to save Story.');
            showToast('Story saved');
            window.location.reload();
        } catch (err) {
            if (errBox) { errBox.textContent = err?.message || 'Error saving Story.'; errBox.classList.remove('d-none'); }
        }
    });

    @if ($isAdmin)
    // Admin-only Scoped Delete Content Plan Modal
    const deletePlanModal = document.getElementById('mccDeletePlanModal');
    const deletePlanHeadline = document.getElementById('mccDeletePlanHeadline');
    const deletePlanSubtitle = document.getElementById('mccDeletePlanSubtitle');
    const deleteScopePicker = document.getElementById('mccDeleteScopePicker');
    const deleteScopeFullLabel = document.getElementById('mccDeleteScopeFullLabel');
    const deleteScopeMonthLabel = document.getElementById('mccDeleteScopeMonthLabel');
    const deleteScopeMonthRadio = document.getElementById('mccDeleteScopeMonthRadio');
    const deleteScopeMonthWrap = document.getElementById('mccDeleteScopeMonthWrap');
    const deletePlanGuardNote = document.getElementById('mccDeletePlanGuardNote');
    const deletePlanError = document.getElementById('mccDeletePlanError');
    const confirmDeletePlanBtn = document.getElementById('mccConfirmDeletePlanBtn');
    let activeDeletePayload = null;

    function openDeletePlanModal(btn) {
        if (!deletePlanModal || !btn) return;
        const brand = btn.dataset.deleteBrand || activeBrand;
        const brandLabel = btn.dataset.deleteBrandLabel || root.dataset.brandLabel || 'Selected Brand';
        const planType = btn.dataset.deleteType === 'reels' ? 'reels' : 'stories';
        const rangeStart = btn.dataset.deleteRangeStart || '';
        const rangeEnd = btn.dataset.deleteRangeEnd || '';
        const rangeLabel = btn.dataset.deleteRangeLabel || btn.dataset.deleteMonthLabel || '';
        const daysCount = Number(btn.dataset.deleteDaysCount || 0);
        const itemsCount = Number(btn.dataset.deleteItemsCount || 0);
        const month = btn.dataset.deleteMonth || root.dataset.activeMonth || '';
        const monthLabel = btn.dataset.deleteMonthLabel || month;
        const monthStart = btn.dataset.deleteMonthStart || '';
        const monthEnd = btn.dataset.deleteMonthEnd || '';
        const monthDays = Number(btn.dataset.deleteMonthDays || 0);
        const monthItems = Number(btn.dataset.deleteMonthItems || 0);
        const crossesMonths = btn.dataset.deleteCrossesMonths === '1';

        activeDeletePayload = {
            brand, brandLabel, planType, rangeStart, rangeEnd, rangeLabel,
            month, monthLabel, monthStart, monthEnd, crossesMonths,
        };

        const typeTitle = planType === 'reels' ? 'Reels' : '30-day Stories';
        const otherType = planType === 'reels' ? 'Stories' : 'Reels';
        if (deletePlanSubtitle) {
            deletePlanSubtitle.textContent = `${brandLabel} · ${planType === 'reels' ? 'Reels Plan' : 'Stories Plan'}`;
        }
        if (deletePlanHeadline) {
            deletePlanHeadline.textContent = crossesMonths
                ? `Delete ${typeTitle} for ${brandLabel} (${rangeLabel})?`
                : `Delete all ${planType === 'reels' ? `${itemsCount} Reels` : `${daysCount}-day Stories (${itemsCount} slots)`} for ${brandLabel} (${monthLabel})?`;
        }
        if (deleteScopePicker) {
            deleteScopePicker.classList.toggle('d-none', !crossesMonths);
            const fullRadio = deleteScopePicker.querySelector('input[value="full_range"]');
            if (fullRadio) fullRadio.checked = true;
            if (deleteScopeFullLabel) {
                deleteScopeFullLabel.innerHTML = `<strong>Full plan (${escapeHtml(rangeLabel)})</strong> — ${planType === 'reels' ? `${itemsCount} reels` : `${daysCount} days / ${itemsCount} stories`}`;
            }
            if (deleteScopeMonthLabel) {
                deleteScopeMonthLabel.innerHTML = `<strong>${escapeHtml(monthLabel)} only</strong> — ${planType === 'reels' ? `${monthItems} reels` : `${monthDays} days / ${monthItems} stories`}`;
            }
            if (deleteScopeMonthRadio && deleteScopeMonthWrap) {
                const emptyMonth = monthItems <= 0;
                deleteScopeMonthRadio.disabled = emptyMonth;
                deleteScopeMonthWrap.style.opacity = emptyMonth ? '0.45' : '1';
            }
        }
        if (deletePlanGuardNote) {
            deletePlanGuardNote.textContent = `Only ${planType === 'reels' ? 'Reels' : 'Stories'} for ${brandLabel} in the chosen date range will be deleted. ${otherType} and the other brand will remain untouched.`;
        }
        deletePlanError?.classList.add('d-none');
        if (confirmDeletePlanBtn) {
            confirmDeletePlanBtn.disabled = false;
            confirmDeletePlanBtn.innerHTML = '<i class="bx bx-trash"></i> Delete Plan';
        }
        deletePlanModal.classList.remove('d-none');
    }

    function closeDeletePlanModal() { deletePlanModal?.classList.add('d-none'); }

    document.querySelectorAll('.js-mcc-open-delete-plan').forEach(btn => {
        btn.addEventListener('click', () => openDeletePlanModal(btn));
    });
    document.getElementById('mccCloseDeletePlanBtn')?.addEventListener('click', closeDeletePlanModal);
    document.getElementById('mccCancelDeletePlanBtn')?.addEventListener('click', closeDeletePlanModal);
    deletePlanModal?.addEventListener('click', (e) => { if (e.target === deletePlanModal) closeDeletePlanModal(); });

    confirmDeletePlanBtn?.addEventListener('click', async () => {
        if (!activeDeletePayload || !deletePlanUrl) return;
        const selectedScope = activeDeletePayload.crossesMonths
            ? (document.querySelector('input[name="mcc_delete_scope"]:checked')?.value || 'full_range')
            : 'full_range';

        const body = {
            brand: activeDeletePayload.brand,
            plan_type: activeDeletePayload.planType,
            month: activeDeletePayload.month,
            date_from: selectedScope === 'active_month' ? activeDeletePayload.monthStart : activeDeletePayload.rangeStart,
            date_to: selectedScope === 'active_month' ? activeDeletePayload.monthEnd : activeDeletePayload.rangeEnd,
        };

        deletePlanError?.classList.add('d-none');
        confirmDeletePlanBtn.disabled = true;
        confirmDeletePlanBtn.textContent = 'Deleting...';

        try {
            const res = await fetch(deletePlanUrl, {
                method: 'DELETE',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify(body),
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok || !data.ok) {
                throw new Error(data.message || 'Unable to delete content plan.');
            }
            showToast(data.message || 'Content plan deleted.');
            window.location.href = data.redirect_url || window.location.href;
        } catch (err) {
            if (deletePlanError) {
                deletePlanError.textContent = err?.message || 'Unable to delete content plan.';
                deletePlanError.classList.remove('d-none');
            }
            confirmDeletePlanBtn.disabled = false;
            confirmDeletePlanBtn.innerHTML = '<i class="bx bx-trash"></i> Delete Plan';
        }
    });
    @endif

    // Collapsible Blueprint Panels (Creative Bible & Story Blueprint — Collapsed by Default) + Underline Sub-Tabs
    document.querySelectorAll('.js-mcc-bp-collapse').forEach(btn => {
        btn.addEventListener('click', () => {
            const panel = btn.closest('.mcc-bp-surface');
            const body = panel?.querySelector('.mcc-bp-body');
            if (!panel || !body) return;
            const willOpen = body.classList.contains('d-none');
            body.classList.toggle('d-none', !willOpen);
            panel.classList.toggle('is-open', willOpen);
            panel.querySelectorAll('.js-mcc-bp-collapse').forEach(ctrl => {
                ctrl.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
            });
            const lbl = panel.querySelector('.js-bp-toggle-label');
            if (lbl) lbl.textContent = willOpen ? 'Collapse' : 'Expand';
        });
    });

    document.querySelectorAll('[data-bp-tab-group]').forEach(group => {
        const panel = group.closest('.mcc-bp-surface');
        group.querySelectorAll('[data-bp-tab]').forEach(tabBtn => {
            tabBtn.addEventListener('click', () => {
                const target = tabBtn.dataset.bpTab;
                group.querySelectorAll('[data-bp-tab]').forEach(b => b.classList.toggle('is-active', b === tabBtn));
                panel?.querySelectorAll('[data-bp-pane]').forEach(p => {
                    p.classList.toggle('d-none', p.dataset.bpPane !== target);
                });
            });
        });
    });

    document.addEventListener('keydown', (e) => {
        if (e.key !== 'Escape') return;
        if (visualLightbox && !visualLightbox.classList.contains('d-none')) { closeVisualLightbox(); return; }
        @if ($isAdmin)
        if (deletePlanModal && !deletePlanModal.classList.contains('d-none')) { closeDeletePlanModal(); return; }
        @endif
        if (pdfModal && !pdfModal.classList.contains('d-none')) { closePdfModal(); return; }
        if (manualModal && !manualModal.classList.contains('d-none')) { closeManualModal(); return; }
        if (drawer?.classList.contains('is-open')) closeDayDrawer();
    });
})();
</script>
