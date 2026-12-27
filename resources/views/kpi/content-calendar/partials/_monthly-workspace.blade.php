@php
    $canEdit = auth()->check()
        && (auth()->user()->canEdit('operations') || auth()->user()->canEdit('kpis'))
        && !auth()->user()->isSocialMediaAgent();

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
    $imports = $mc['imports'] ?? collect();
    $lastStoriesImport = $mc['last_stories_import'] ?? null;
    $lastReelsImport = $mc['last_reels_import'] ?? null;
    $activeBrandStat = $brandStats[$activeBrand] ?? [
        'stories_published' => 0,
        'stories_total' => 0,
        'reels_published' => 0,
        'reels_total' => 0,
        'story_days_count' => 0,
    ];
    $storiesPerDay = (int) ($brandMeta['stories_per_day'] ?? 5);
    $phases = collect($storyDays)->pluck('phase')->filter()->unique()->values()->all();
    $availableMonths = $mc['available_months'] ?? [];
@endphp

<div class="mcc-canvas" id="mccWorkspace"
     data-brand="{{ $activeBrand }}"
     data-brand-label="{{ $brandMeta['label'] }}"
     data-stories-per-day="{{ $storiesPerDay }}"
     data-active-month="{{ $mc['active_month'] }}"
     data-default-year="{{ $mc['default_year'] }}"
     data-analyze-url="{{ route('kpi.content-calendar.pdf.analyze') }}"
     data-import-url="{{ route('kpi.content-calendar.pdf.import') }}"
     data-store-story-url="{{ route('kpi.content-calendar.monthly.stories.store') }}"
     data-store-reel-url="{{ route('kpi.content-calendar.monthly.reels.store') }}"
     data-can-edit="{{ $canEdit ? '1' : '0' }}">

    {{-- 1. CLEAN LUXURY HEADER --}}
    <header class="mcc-header no-print">
        <div>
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
                <button type="button" class="mcc-btn-primary" id="mccOpenPdfModalBtn">
                    <i class="bx bx-upload"></i> + Upload Plan PDF
                </button>
                <button type="button" class="mcc-btn-ghost" id="mccOpenManualModalBtn">
                    <i class="bx bx-plus"></i> Add Item
                </button>
            @endif

            @moduleView('kpis')
                <a href="{{ $mc['kpi_hub_url'] }}" class="mcc-btn-ghost">
                    View KPIs <i class="bx bx-right-arrow-alt"></i>
                </a>
            @endmoduleView
        </div>
    </header>

    {{-- 2. BRAND SWITCHER PILLS (STRICTLY ISOLATED PER BRAND) --}}
    <div class="mcc-brand-bar no-print" role="tablist" aria-label="Select Brand">
        @foreach ($brands as $bKey => $bDef)
            @php
                $bStat = $brandStats[$bKey] ?? [];
                $isActiveBrand = $activeBrand === $bKey;
            @endphp
            <a href="{{ $mc['brand_urls'][$bKey] }}"
               class="mcc-brand-pill {{ $isActiveBrand ? 'is-active' : '' }}"
               role="tab"
               aria-selected="{{ $isActiveBrand ? 'true' : 'false' }}"
               data-brand-switch="{{ $bKey }}">
                <span class="mcc-brand-pill-name">{{ $bDef['label'] }}</span>
                <span class="mcc-brand-pill-meta mcc-num">
                    {{ (int) ($bStat['reels_total'] ?? 0) }} Reels &middot; {{ (int) ($bStat['stories_published'] ?? 0) }}/{{ (int) ($bStat['stories_total'] ?? 0) }} Stories
                </span>
            </a>
        @endforeach
    </div>

    {{-- 3. VIEW TABS + MONTH NAVIGATOR --}}
    <div class="mcc-toolbar no-print">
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
               data-mcc-tab="stories">
                <span>Stories Plan (30 Days)</span>
                <span class="mcc-tab-count mcc-num">{{ count($storyDays) }}d</span>
            </a>
            <a href="{{ $mc['tab_urls']['reels'] }}"
               class="mcc-tab {{ $activeTab === 'reels' ? 'is-active' : '' }}"
               role="tab"
               aria-selected="{{ $activeTab === 'reels' ? 'true' : 'false' }}"
               data-mcc-tab="reels">
                <span>Reels Plan (30 Days)</span>
                <span class="mcc-tab-count mcc-num">{{ count($reels) }}</span>
            </a>
        </nav>

        <div class="mcc-month-nav">
            <a href="{{ $mc['prev_month_url'] }}" class="mcc-nav-arrow" aria-label="Previous month" title="Previous month">
                <i class="bx bx-chevron-left"></i>
            </a>
            <strong class="mcc-month-label">{{ $mc['month_label'] }}</strong>
            <a href="{{ $mc['next_month_url'] }}" class="mcc-nav-arrow" aria-label="Next month" title="Next month">
                <i class="bx bx-chevron-right"></i>
            </a>
            @unless ($mc['is_current_month'])
                <a href="{{ $mc['current_month_url'] }}" class="mcc-today-link">Today</a>
            @endunless
        </div>
    </div>

    {{-- QUIET BRAND SUMMARY & SYNC STATUS STRIP (HAIRLINE, ZERO NESTING) --}}
    <div class="mcc-meta-strip">
        <div class="mcc-meta-counters mcc-num">
            <span>
                <strong id="mccStatReelsPub">{{ $activeBrandStat['reels_published'] }}</strong>/{{ $activeBrandStat['reels_total'] }} Reels Published
            </span>
            <span class="mcc-dot">&middot;</span>
            <span>
                <strong id="mccStatStoriesPub">{{ $activeBrandStat['stories_published'] }}</strong>/{{ $activeBrandStat['stories_total'] }} Stories Published
            </span>
            @if (count($availableMonths) > 1)
                <span class="mcc-dot no-print">&middot;</span>
                <span class="mcc-quick-months no-print">
                    Synced months:
                    @foreach ($availableMonths as $mKey)
                        @php $mLabel = \Carbon\Carbon::createFromFormat('Y-m', $mKey)->format('M Y'); @endphp
                        <a href="{{ route('kpi.content-calendar.index', ['brand' => $activeBrand, 'month' => $mKey, 'tab' => $activeTab]) }}"
                           class="mcc-quick-month-link {{ $mKey === $mc['active_month'] ? 'is-current' : '' }}">{{ $mLabel }}</a>
                    @endforeach
                </span>
            @endif
        </div>

        @if ($lastStoriesImport || $lastReelsImport)
            <div class="mcc-sync-meta no-print">
                @if ($lastStoriesImport)
                    <span>Stories synced {{ $lastStoriesImport->created_at?->diffForHumans() }} ({{ \Illuminate\Support\Str::limit($lastStoriesImport->original_filename, 28) }})</span>
                @endif
                @if ($lastStoriesImport && $lastReelsImport)
                    <span class="mcc-dot">&middot;</span>
                @endif
                @if ($lastReelsImport)
                    <span>Reels synced {{ $lastReelsImport->created_at?->diffForHumans() }} ({{ \Illuminate\Support\Str::limit($lastReelsImport->original_filename, 28) }})</span>
                @endif
            </div>
        @endif
    </div>

    {{-- =====================================================================
         TAB 1: MONTH CALENDAR GRID
         ===================================================================== --}}
    @if ($activeTab === 'month')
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
                                $storyTheme = $cell['story_day']['theme'] ?? null;
                                $storyPhase = $cell['story_day']['phase'] ?? null;
                            @endphp
                            <button type="button"
                                    class="mcc-day-cell js-mcc-open-day {{ $cell['in_month'] ? '' : 'is-outside' }} {{ $cell['is_today'] ? 'is-today' : '' }}"
                                    data-date="{{ $cell['date'] }}"
                                    aria-label="Open schedule for {{ $cell['date_label'] }}">
                                <div class="mcc-day-top">
                                    <span class="mcc-day-num mcc-num">{{ $cell['day_num'] }}</span>
                                    @if ($cell['is_today'])
                                        <span class="mcc-today-badge">Today</span>
                                    @elseif (!empty($cell['story_day']['day_number']))
                                        <span class="mcc-day-seq mcc-num">D{{ $cell['story_day']['day_number'] }}</span>
                                    @elseif (!empty($cellReels[0]['day_number']))
                                        <span class="mcc-day-seq mcc-num">D{{ $cellReels[0]['day_number'] }}</span>
                                    @endif
                                </div>

                                <div class="mcc-day-items">
                                    @foreach (array_slice($cellReels, 0, 2) as $rItem)
                                        <div class="mcc-cell-reel {{ ($rItem['status'] ?? '') === 'published' ? 'is-published' : '' }}">
                                            <span class="mcc-cell-reel-dot" aria-hidden="true"></span>
                                            <span class="mcc-cell-reel-text">
                                                @if (!empty($rItem['pillar']))
                                                    <span class="mcc-cell-pillar">{{ \Illuminate\Support\Str::limit($rItem['pillar'], 14, '') }}:</span>
                                                @endif
                                                {{ \Illuminate\Support\Str::limit($rItem['service_or_topic'] ?? 'Reel', 26) }}
                                            </span>
                                        </div>
                                    @endforeach
                                    @if (count($cellReels) > 2)
                                        <div class="mcc-cell-more mcc-num">+{{ count($cellReels) - 2 }} more reels</div>
                                    @endif

                                    @if ($storyTheme)
                                        <div class="mcc-cell-theme" title="{{ $storyTheme }}">{{ \Illuminate\Support\Str::limit($storyTheme, 28) }}</div>
                                    @endif
                                </div>

                                <div class="mcc-day-foot mcc-num">
                                    <span class="mcc-cell-stories {{ $allStoriesDone ? 'is-done' : ($hasStories ? 'is-planned' : '') }}"
                                          data-cell-stories-label="{{ $cell['date'] }}">
                                        {{ $cell['stories_published'] }}/{{ $cell['stories_target'] }} Stories
                                    </span>
                                    @if (!empty($cell['story_day']['dm_keyword']))
                                        <span class="mcc-cell-dm">DM: {{ $cell['story_day']['dm_keyword'] }}</span>
                                    @elseif ($storyPhase && str_contains(strtolower($storyPhase), 'phase 1'))
                                        <span class="mcc-cell-phase">P1</span>
                                    @elseif ($storyPhase && str_contains(strtolower($storyPhase), 'phase 2'))
                                        <span class="mcc-cell-phase is-launch">P2</span>
                                    @endif
                                </div>
                            </button>
                        @endforeach
                    </div>
                @endforeach
            </div>
        </section>

    {{-- =====================================================================
         TAB 2: STORIES PLAN (30 DAYS)
         ===================================================================== --}}
    @elseif ($activeTab === 'stories')
        @if (empty($storyDays))
            <section class="mcc-empty-surface">
                <div class="mcc-empty-icon"><i class="bx bx-layer"></i></div>
                <h2 class="mcc-empty-title">No 30-Day Stories Plan for {{ $brandMeta['label'] }} yet</h2>
                <p class="mcc-empty-desc">
                    Upload your {{ $brandMeta['label'] }} {{ $storiesPerDay }}-Story PDF plan to populate all 30 days automatically, or add story slots manually.
                </p>
                @if ($canEdit)
                    <div class="d-flex align-items-center justify-content-center flex-wrap gap-2">
                        <button type="button" class="mcc-btn-primary js-mcc-open-pdf-preset"
                                data-preset-brand="{{ $activeBrand }}"
                                data-preset-type="stories">
                            <i class="bx bx-upload"></i> Upload {{ $brandMeta['label'] }} Stories PDF
                        </button>
                        <button type="button" class="mcc-btn-ghost js-mcc-open-manual-preset" data-preset-kind="story">
                            <i class="bx bx-plus"></i> Add Story Manually
                        </button>
                    </div>
                @endif
            </section>
        @else
            @if (!empty($phases))
                <div class="mcc-phase-bar no-print" id="mccPhaseFilterBar">
                    <button type="button" class="mcc-phase-pill is-active" data-phase-filter="all">All Phases ({{ count($storyDays) }})</button>
                    @foreach ($phases as $ph)
                        @php $phCnt = collect($storyDays)->where('phase', $ph)->count(); @endphp
                        <button type="button" class="mcc-phase-pill" data-phase-filter="{{ $ph }}">{{ $ph }} ({{ $phCnt }})</button>
                    @endforeach
                </div>
            @endif

            <section class="mcc-list-surface" id="mccStoriesAccordion" aria-label="30-Day Stories Plan">
                @foreach ($storyDays as $idx => $sDay)
                    @php
                        $isExpanded = $idx < 3;
                        $allDone = ($sDay['total_slots'] ?? 0) > 0 && ($sDay['published_count'] ?? 0) >= ($sDay['total_slots'] ?? 0);
                    @endphp
                    <article class="mcc-story-day-block {{ $isExpanded ? 'is-open' : '' }}"
                             data-story-day-date="{{ $sDay['scheduled_date'] }}"
                             data-story-phase="{{ $sDay['phase'] ?? '' }}">
                        <button type="button" class="mcc-story-day-head js-mcc-toggle-day" aria-expanded="{{ $isExpanded ? 'true' : 'false' }}">
                            <div class="mcc-story-day-left">
                                <span class="mcc-day-pill mcc-num">
                                    {{ !empty($sDay['day_number']) ? 'Day ' . $sDay['day_number'] : $sDay['date_short'] }}
                                </span>
                                <span class="mcc-story-date mcc-num">{{ $sDay['date_label'] }}</span>
                                <span class="mcc-story-theme">{{ $sDay['theme'] ?: 'Daily Stories' }}</span>
                            </div>

                            <div class="mcc-story-day-right">
                                @if (!empty($sDay['phase']))
                                    <span class="mcc-chip is-champagne">{{ \Illuminate\Support\Str::limit($sDay['phase'], 36) }}</span>
                                @endif
                                @if (!empty($sDay['stack_code']))
                                    <span class="mcc-chip mcc-num">Stack: {{ $sDay['stack_code'] }}</span>
                                @endif
                                @if (!empty($sDay['dm_keyword']))
                                    <span class="mcc-chip is-rose">DM: {{ $sDay['dm_keyword'] }}</span>
                                @endif
                                <span class="mcc-progress-chip mcc-num {{ $allDone ? 'is-emerald' : '' }}"
                                      data-day-progress="{{ $sDay['scheduled_date'] }}">
                                    {{ $sDay['published_count'] }}/{{ max($sDay['total_slots'], $storiesPerDay) }} Published
                                </span>
                                <i class="bx bx-chevron-down mcc-accordion-caret"></i>
                            </div>
                        </button>

                        <div class="mcc-story-slots-list {{ $isExpanded ? '' : 'd-none' }}">
                            @foreach ($sDay['slots'] as $slot)
                                @php $sStatus = $slot['status'] ?? 'pending'; @endphp
                                <div class="mcc-slot-row" data-slot-id="{{ $slot['id'] }}" data-slot-date="{{ $sDay['scheduled_date'] }}">
                                    <div class="mcc-slot-meta">
                                        <span class="mcc-slot-code mcc-num">S{{ $slot['slot_number'] }}</span>
                                        @if (!empty($slot['scheduled_time']))
                                            <span class="mcc-slot-time mcc-num">{{ $slot['scheduled_time'] }}</span>
                                        @endif
                                        @if (!empty($slot['template_code']))
                                            <span class="mcc-chip is-subtle">{{ $slot['template_code'] }}</span>
                                        @endif
                                    </div>

                                    <div class="mcc-slot-body">
                                        @if (!empty($slot['footage_notes']))
                                            <div class="mcc-slot-line">
                                                <span class="mcc-field-tag">Footage</span>
                                                <span>{{ $slot['footage_notes'] }}</span>
                                            </div>
                                        @endif
                                        @if (!empty($slot['on_screen_copy']))
                                            <div class="mcc-slot-line">
                                                <span class="mcc-field-tag">Copy</span>
                                                <span class="mcc-copy-target">{{ $slot['on_screen_copy'] }}</span>
                                                <button type="button" class="mcc-inline-copy js-mcc-copy no-print" data-copy-text="{{ $slot['on_screen_copy'] }}" title="Copy on-screen copy">
                                                    <i class="bx bx-copy"></i> Copy
                                                </button>
                                            </div>
                                        @endif
                                        @if (!empty($slot['review_or_proof']))
                                            <div class="mcc-slot-line">
                                                <span class="mcc-field-tag is-champagne">5&#9733; Review</span>
                                                <span>{{ $slot['review_or_proof'] }}</span>
                                            </div>
                                        @endif
                                        @if (!empty($slot['sticker_or_cta']))
                                            <div class="mcc-slot-line">
                                                <span class="mcc-field-tag is-rose">Sticker / CTA</span>
                                                <span>{{ $slot['sticker_or_cta'] }}</span>
                                            </div>
                                        @endif
                                    </div>

                                    <div class="mcc-slot-actions no-print">
                                        @foreach (['pending' => 'Pending', 'ready' => 'Ready', 'published' => 'Published'] as $stKey => $stLbl)
                                            <button type="button"
                                                    class="mcc-status-btn js-mcc-slot-status is-{{ $stKey }} {{ $sStatus === $stKey ? 'is-active' : '' }}"
                                                    data-update-url="{{ $slot['update_url'] }}"
                                                    data-status="{{ $stKey }}"
                                                    {{ $canEdit ? '' : 'disabled' }}>
                                                {{ $stLbl }}
                                            </button>
                                        @endforeach
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </article>
                @endforeach
            </section>
        @endif

    {{-- =====================================================================
         TAB 3: REELS PLAN (30 DAYS)
         ===================================================================== --}}
    @elseif ($activeTab === 'reels')
        @if (empty($reels))
            <section class="mcc-empty-surface">
                <div class="mcc-empty-icon"><i class="bx bx-movie-play"></i></div>
                <h2 class="mcc-empty-title">No 30-Day Reels Plan for {{ $brandMeta['label'] }} yet</h2>
                <p class="mcc-empty-desc">
                    Upload the {{ $brandMeta['label'] }} 30-Day Reels Posting Plan PDF (including hooks, captions, DM CTAs, and locked cover schedule) to populate this view in seconds.
                </p>
                @if ($canEdit)
                    <div class="d-flex align-items-center justify-content-center flex-wrap gap-2">
                        <button type="button" class="mcc-btn-primary js-mcc-open-pdf-preset"
                                data-preset-brand="{{ $activeBrand }}"
                                data-preset-type="reels">
                            <i class="bx bx-upload"></i> Upload {{ $brandMeta['label'] }} Reels PDF
                        </button>
                        <button type="button" class="mcc-btn-ghost js-mcc-open-manual-preset" data-preset-kind="reel">
                            <i class="bx bx-plus"></i> Add Reel Manually
                        </button>
                    </div>
                @endif
            </section>
        @else
            <section class="mcc-list-surface" aria-label="30-Day Reels Plan">
                @foreach ($reels as $reel)
                    @php
                        $rStatus = $reel['status'] ?? 'pending';
                        $lockupLabel = trim(implode(' / ', array_filter([
                            $reel['cover_lockup_category'] ?? null,
                            $reel['cover_lockup_title'] ?? null,
                        ])));
                    @endphp
                    <article class="mcc-reel-row" data-reel-id="{{ $reel['id'] }}">
                        <div class="mcc-reel-head">
                            <div class="mcc-reel-head-left">
                                <span class="mcc-day-pill mcc-num">
                                    {{ !empty($reel['day_number']) ? 'D' . $reel['day_number'] : $reel['date_short'] }}
                                </span>
                                <span class="mcc-story-date mcc-num">{{ $reel['date_label'] }}</span>
                                @if (!empty($reel['pillar']))
                                    <span class="mcc-chip is-rose">{{ $reel['pillar'] }}</span>
                                @endif
                                <h3 class="mcc-reel-title">{{ $reel['service_or_topic'] ?: 'Scheduled Reel' }}</h3>
                            </div>

                            <div class="mcc-reel-head-right no-print">
                                @if (!empty($reel['branch_scope']))
                                    <span class="mcc-chip">{{ $reel['branch_scope'] }}</span>
                                @endif
                                <div class="mcc-status-group">
                                    @foreach (['pending' => 'Pending', 'edited' => 'Edited', 'published' => 'Published'] as $stKey => $stLbl)
                                        <button type="button"
                                                class="mcc-status-btn js-mcc-reel-status is-{{ $stKey }} {{ $rStatus === $stKey ? 'is-active' : '' }}"
                                                data-update-url="{{ $reel['update_url'] }}"
                                                data-status="{{ $stKey }}"
                                                {{ $canEdit ? '' : 'disabled' }}>
                                            {{ $stLbl }}
                                        </button>
                                    @endforeach
                                </div>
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

                        <div class="mcc-reel-body">
                            @if (!empty($reel['hook_visual']) || !empty($reel['hook_text']))
                                <div class="mcc-reel-hooks">
                                    @if (!empty($reel['hook_visual']))
                                        <div class="mcc-slot-line">
                                            <span class="mcc-field-tag">V:</span>
                                            <span>{{ $reel['hook_visual'] }}</span>
                                        </div>
                                    @endif
                                    @if (!empty($reel['hook_text']))
                                        <div class="mcc-slot-line">
                                            <span class="mcc-field-tag is-champagne">T:</span>
                                            <span>{{ $reel['hook_text'] }}</span>
                                        </div>
                                    @endif
                                </div>
                            @endif

                            @if (!empty($reel['caption']) || !empty($reel['hashtags']))
                                <div class="mcc-reel-caption-block">
                                    <div class="mcc-reel-caption-text">
                                        @if (!empty($reel['caption']))
                                            <div>{{ $reel['caption'] }}</div>
                                        @endif
                                        @if (!empty($reel['hashtags']))
                                            <div class="mcc-hashtags-line">{{ $reel['hashtags'] }}</div>
                                        @endif
                                    </div>
                                    <button type="button"
                                            class="mcc-btn-copy js-mcc-copy no-print"
                                            data-copy-text="{{ $reel['full_caption'] }}">
                                        <i class="bx bx-copy"></i> Copy Caption
                                    </button>
                                </div>
                            @endif

                            <div class="mcc-reel-foot-tags">
                                @if (!empty($reel['asset_filename']))
                                    <span class="mcc-meta-tag"><i class="bx bx-film"></i> {{ $reel['asset_filename'] }}</span>
                                @endif
                                @if (!empty($reel['dm_cta']))
                                    <span class="mcc-meta-tag is-rose"><i class="bx bx-message-rounded-dots"></i> {{ $reel['dm_cta'] }}</span>
                                @endif
                                @if ($lockupLabel !== '')
                                    <span class="mcc-meta-tag is-champagne" title="{{ $reel['cover_image_notes'] ?? '' }}">
                                        <i class="bx bx-image"></i> Cover: {{ $lockupLabel }}
                                    </span>
                                @elseif (!empty($reel['cover_image_notes']))
                                    <span class="mcc-meta-tag is-champagne">
                                        <i class="bx bx-image"></i> {{ \Illuminate\Support\Str::limit($reel['cover_image_notes'], 54) }}
                                    </span>
                                @endif
                            </div>
                        </div>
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
     3-STEP PDF UPLOAD, PREVIEW & SYNC MODAL
     ========================================================================= --}}
@if ($canEdit)
<div class="mcc-modal-backdrop d-none no-print" id="mccPdfModal" role="dialog" aria-modal="true" aria-labelledby="mccPdfModalTitle">
    <div class="mcc-modal-panel mcc-modal-lg">
        <div class="mcc-modal-head">
            <div>
                <h2 class="mcc-modal-title" id="mccPdfModalTitle">Upload Monthly Content Plan PDF</h2>
                <p class="mcc-modal-sub">Supports Laleen Beauty Salon (5-Story &amp; Reels + Covers) and Laleen Rituals (4-Story &amp; Reels).</p>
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
                        <option value="">Auto-detect from PDF</option>
                        @foreach ($brands as $bKey => $bDef)
                            <option value="{{ $bKey }}">{{ $bDef['label'] }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="mcc-field-label" for="mccPdfTypeSelect">Plan Type</label>
                    <select id="mccPdfTypeSelect" class="form-select mcc-control">
                        <option value="">Auto-detect from PDF</option>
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
            <div id="mccPreviewNotes" class="mcc-preview-notes d-none"></div>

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
                        <input type="date" id="mccManualReelDate" class="form-control mcc-control" required value="{{ now($brandMeta['timezone'])->toDateString() }}">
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
                        <input type="date" id="mccManualStoryDate" class="form-control mcc-control" required value="{{ now($brandMeta['timezone'])->toDateString() }}">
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

<div class="mcc-toast no-print" id="mccToast" role="status" aria-live="polite"></div>

<script type="application/json" id="mccDayDetailsPayload">@json($dayDetailsMap, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)</script>

<style>
    .mcc-canvas {
        max-width: 1220px;
        margin: 0 auto;
        padding: 4px 2px 56px;
        color: #f8efe6;
    }
    .mcc-num {
        font-variant-numeric: tabular-nums;
    }
    .mcc-header {
        display: flex;
        justify-content: space-between;
        align-items: flex-end;
        flex-wrap: wrap;
        gap: 16px;
        margin-bottom: 20px;
    }
    .mcc-back-link {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        font-size: 0.78rem;
        font-weight: 500;
        color: #9c857d;
        text-decoration: none;
        margin-bottom: 6px;
    }
    .mcc-back-link:hover { color: #e5b8a8; }
    .mcc-title {
        font-family: 'Playfair Display', Georgia, serif;
        font-size: 1.75rem;
        font-weight: 600;
        color: #f8efe6;
        margin: 0;
        letter-spacing: -0.015em;
    }
    .mcc-subtitle {
        font-size: 0.82rem;
        color: #9c857d;
        margin: 5px 0 0;
    }
    .mcc-header-actions {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 10px;
    }
    .mcc-btn-primary {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
        height: 38px;
        padding: 0 16px;
        border-radius: 10px;
        border: none;
        background: linear-gradient(135deg, #df998d 0%, #c67b6f 100%);
        color: #160f13 !important;
        font-size: 0.82rem;
        font-weight: 600;
        cursor: pointer;
        text-decoration: none;
        white-space: nowrap;
        transition: filter 0.14s ease, transform 0.14s ease;
    }
    .mcc-btn-primary:hover { filter: brightness(1.06); transform: translateY(-1px); }
    .mcc-btn-primary:disabled { opacity: 0.55; cursor: not-allowed; transform: none; }
    .mcc-btn-ghost {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
        height: 38px;
        padding: 0 14px;
        border-radius: 10px;
        border: 1px solid rgba(229, 184, 168, 0.22);
        background: rgba(255, 255, 255, 0.025);
        color: #e5b8a8 !important;
        font-size: 0.82rem;
        font-weight: 500;
        text-decoration: none;
        cursor: pointer;
        white-space: nowrap;
        transition: background 0.15s ease, border-color 0.15s ease;
    }
    .mcc-btn-ghost:hover {
        background: rgba(229, 184, 168, 0.10);
        border-color: rgba(229, 184, 168, 0.40);
        color: #f8efe6 !important;
    }
    .mcc-btn-xs { height: 30px; padding: 0 10px; font-size: 0.74rem; }

    /* Brand Switcher Pills */
    .mcc-brand-bar {
        display: inline-flex;
        flex-wrap: wrap;
        gap: 8px;
        margin-bottom: 18px;
    }
    .mcc-brand-pill {
        display: inline-flex;
        align-items: center;
        gap: 10px;
        padding: 9px 16px;
        border-radius: 999px;
        background: rgba(24, 16, 20, 0.85);
        border: 1px solid rgba(229, 184, 168, 0.14);
        color: #b8a29a;
        text-decoration: none;
        transition: all 0.16s ease;
    }
    .mcc-brand-pill:hover {
        border-color: rgba(229, 184, 168, 0.34);
        color: #f8efe6;
    }
    .mcc-brand-pill.is-active {
        background: rgba(217, 143, 131, 0.18);
        border-color: rgba(229, 184, 168, 0.50);
        color: #f8efe6;
    }
    .mcc-brand-pill-name { font-size: 0.85rem; font-weight: 600; }
    .mcc-brand-pill-meta { font-size: 0.74rem; color: #b8a29a; }
    .mcc-brand-pill.is-active .mcc-brand-pill-meta { color: #e5b8a8; }

    /* View Tabs & Month Nav */
    .mcc-toolbar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 14px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.08);
        padding-bottom: 10px;
        margin-bottom: 12px;
    }
    .mcc-tabs {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 18px;
    }
    .mcc-tab {
        display: inline-flex;
        align-items: center;
        gap: 7px;
        padding: 6px 2px 10px;
        margin-bottom: -11px;
        border-bottom: 2px solid transparent;
        font-size: 0.86rem;
        font-weight: 500;
        color: #9c857d;
        text-decoration: none;
        transition: color 0.15s ease, border-color 0.15s ease;
    }
    .mcc-tab:hover { color: #f8efe6; }
    .mcc-tab.is-active {
        color: #f8efe6;
        font-weight: 600;
        border-bottom-color: #d98f83;
    }
    .mcc-tab-count {
        font-size: 0.72rem;
        color: #b8a29a;
        background: rgba(255, 255, 255, 0.06);
        padding: 1px 7px;
        border-radius: 999px;
    }
    .mcc-month-nav {
        display: inline-flex;
        align-items: center;
        gap: 10px;
    }
    .mcc-nav-arrow {
        width: 30px;
        height: 30px;
        border-radius: 8px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        color: #b8a29a;
        border: 1px solid rgba(229, 184, 168, 0.16);
        text-decoration: none;
        transition: all 0.14s ease;
    }
    .mcc-nav-arrow:hover {
        color: #f8efe6;
        border-color: rgba(229, 184, 168, 0.42);
    }
    .mcc-month-label {
        font-size: 0.92rem;
        font-weight: 600;
        color: #f8efe6;
        min-width: 118px;
        text-align: center;
    }
    .mcc-today-link {
        font-size: 0.76rem;
        color: #e5b8a8;
        text-decoration: none;
        margin-left: 4px;
    }

    /* Hairline Meta Strip */
    .mcc-meta-strip {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 10px;
        font-size: 0.78rem;
        color: #9c857d;
        margin-bottom: 18px;
    }
    .mcc-meta-counters strong { color: #f8efe6; font-weight: 600; }
    .mcc-dot { color: rgba(255, 255, 255, 0.24); margin: 0 4px; }
    .mcc-quick-month-link {
        color: #b8a29a;
        text-decoration: none;
        margin-left: 6px;
        padding: 1px 7px;
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.04);
    }
    .mcc-quick-month-link.is-current,
    .mcc-quick-month-link:hover {
        color: #f8efe6;
        background: rgba(217, 143, 131, 0.20);
    }
    .mcc-sync-meta { font-size: 0.74rem; color: #8c756d; }

    /* Month Calendar Grid Surface */
    .mcc-month-surface {
        background: linear-gradient(180deg, rgba(34, 22, 27, 0.90) 0%, rgba(21, 14, 18, 0.96) 100%);
        border: 1px solid rgba(229, 184, 168, 0.14);
        border-radius: 16px;
        overflow: hidden;
    }
    .mcc-grid-scroll {
        overflow-x: auto;
        -webkit-overflow-scrolling: touch;
    }
    .mcc-weekdays-row,
    .mcc-week-row {
        display: grid;
        grid-template-columns: repeat(7, minmax(130px, 1fr));
    }
    .mcc-weekday-head {
        padding: 11px 12px;
        font-size: 0.7rem;
        font-weight: 600;
        letter-spacing: 0.08em;
        text-transform: uppercase;
        color: #9c857d;
        border-bottom: 1px solid rgba(255, 255, 255, 0.07);
        border-right: 1px solid rgba(255, 255, 255, 0.04);
    }
    .mcc-weekday-head:last-child { border-right: none; }
    .mcc-day-cell {
        appearance: none;
        background: transparent;
        border: none;
        border-bottom: 1px solid rgba(255, 255, 255, 0.05);
        border-right: 1px solid rgba(255, 255, 255, 0.05);
        min-height: 116px;
        padding: 10px 11px;
        display: flex;
        flex-direction: column;
        justify-content: space-between;
        text-align: left;
        color: #f8efe6;
        cursor: pointer;
        transition: background 0.14s ease;
    }
    .mcc-week-row:last-child .mcc-day-cell { border-bottom: none; }
    .mcc-day-cell:last-child { border-right: none; }
    .mcc-day-cell:hover { background: rgba(229, 184, 168, 0.06); }
    .mcc-day-cell.is-outside { opacity: 0.42; }
    .mcc-day-cell.is-today { background: rgba(217, 143, 131, 0.09); }
    .mcc-day-top {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 6px;
        margin-bottom: 6px;
    }
    .mcc-day-num { font-size: 0.82rem; font-weight: 600; color: #f8efe6; }
    .mcc-today-badge {
        font-size: 0.65rem;
        font-weight: 600;
        color: #e5b8a8;
        background: rgba(217, 143, 131, 0.20);
        padding: 1px 6px;
        border-radius: 999px;
    }
    .mcc-day-seq { font-size: 0.68rem; color: #9c857d; }
    .mcc-day-items {
        flex: 1 1 auto;
        display: flex;
        flex-direction: column;
        gap: 4px;
        min-width: 0;
    }
    .mcc-cell-reel {
        display: flex;
        align-items: center;
        gap: 5px;
        font-size: 0.72rem;
        line-height: 1.3;
        color: #f3d9a4;
        overflow: hidden;
    }
    .mcc-cell-reel.is-published { color: #6ee7b7; }
    .mcc-cell-reel-dot {
        width: 5px;
        height: 5px;
        border-radius: 50%;
        background: currentColor;
        flex-shrink: 0;
    }
    .mcc-cell-reel-text {
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }
    .mcc-cell-pillar { font-weight: 600; opacity: 0.85; }
    .mcc-cell-theme {
        font-size: 0.71rem;
        color: #b8a29a;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }
    .mcc-cell-more { font-size: 0.68rem; color: #9c857d; }
    .mcc-day-foot {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 4px;
        margin-top: 8px;
        padding-top: 6px;
        border-top: 1px solid rgba(255, 255, 255, 0.05);
        font-size: 0.69rem;
    }
    .mcc-cell-stories { color: #8c756d; }
    .mcc-cell-stories.is-planned { color: #e5b8a8; }
    .mcc-cell-stories.is-done { color: #6ee7b7; font-weight: 600; }
    .mcc-cell-dm { font-size: 0.65rem; color: #d98f83; }
    .mcc-cell-phase { font-size: 0.65rem; color: #d4a373; font-weight: 600; }
    .mcc-cell-phase.is-launch { color: #6ee7b7; }

    /* Phase Filter Strip */
    .mcc-phase-bar {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        margin-bottom: 14px;
    }
    .mcc-phase-pill {
        border: 1px solid rgba(229, 184, 168, 0.16);
        background: rgba(255, 255, 255, 0.025);
        color: #b8a29a;
        border-radius: 999px;
        padding: 5px 13px;
        font-size: 0.76rem;
        font-weight: 500;
        cursor: pointer;
    }
    .mcc-phase-pill.is-active {
        background: rgba(217, 143, 131, 0.18);
        border-color: rgba(229, 184, 168, 0.45);
        color: #f8efe6;
    }

    /* Editorial List Surface (Stories Plan & Reels Plan) */
    .mcc-list-surface {
        background: linear-gradient(180deg, rgba(34, 22, 27, 0.90) 0%, rgba(21, 14, 18, 0.96) 100%);
        border: 1px solid rgba(229, 184, 168, 0.14);
        border-radius: 16px;
        overflow: hidden;
    }
    .mcc-story-day-block {
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
    }
    .mcc-story-day-block:last-child { border-bottom: none; }
    .mcc-story-day-head {
        width: 100%;
        background: transparent;
        border: none;
        padding: 16px 22px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 12px;
        color: #f8efe6;
        cursor: pointer;
        text-align: left;
    }
    .mcc-story-day-head:hover { background: rgba(255, 255, 255, 0.02); }
    .mcc-story-day-left,
    .mcc-story-day-right {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 10px;
    }
    .mcc-day-pill {
        font-size: 0.72rem;
        font-weight: 700;
        color: #160f13;
        background: #e5b8a8;
        padding: 2px 9px;
        border-radius: 999px;
    }
    .mcc-story-date { font-size: 0.8rem; color: #b8a29a; }
    .mcc-story-theme { font-size: 0.92rem; font-weight: 600; color: #f8efe6; }
    .mcc-chip {
        font-size: 0.72rem;
        font-weight: 500;
        padding: 2px 9px;
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.055);
        color: #cbb8b0;
    }
    .mcc-chip.is-rose { background: rgba(217, 143, 131, 0.15); color: #f2b7ad; }
    .mcc-chip.is-champagne { background: rgba(212, 163, 115, 0.14); color: #f3d9a4; }
    .mcc-chip.is-subtle { color: #b8a29a; }
    .mcc-progress-chip {
        font-size: 0.74rem;
        font-weight: 600;
        color: #e5b8a8;
    }
    .mcc-progress-chip.is-emerald { color: #6ee7b7; }
    .mcc-accordion-caret {
        font-size: 1.1rem;
        color: #9c857d;
        transition: transform 0.18s ease;
    }
    .mcc-story-day-block.is-open .mcc-accordion-caret { transform: rotate(180deg); }

    .mcc-story-slots-list {
        border-top: 1px solid rgba(255, 255, 255, 0.05);
        padding: 4px 22px 16px;
    }
    .mcc-slot-row {
        display: grid;
        grid-template-columns: 165px minmax(0, 1fr) auto;
        gap: 14px;
        align-items: start;
        padding: 13px 0;
        border-bottom: 1px solid rgba(255, 255, 255, 0.05);
    }
    .mcc-slot-row:last-child { border-bottom: none; }
    .mcc-slot-meta {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 6px;
    }
    .mcc-slot-code {
        font-size: 0.74rem;
        font-weight: 700;
        color: #f3d9a4;
    }
    .mcc-slot-time { font-size: 0.76rem; color: #b8a29a; }
    .mcc-slot-body { display: flex; flex-direction: column; gap: 5px; font-size: 0.83rem; line-height: 1.48; }
    .mcc-slot-line { display: flex; align-items: baseline; flex-wrap: wrap; gap: 7px; color: #f0e4de; }
    .mcc-field-tag {
        font-size: 0.68rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.06em;
        color: #b8a29a;
        flex-shrink: 0;
    }
    .mcc-field-tag.is-rose { color: #e5b8a8; }
    .mcc-field-tag.is-champagne { color: #f3d9a4; }
    .mcc-inline-copy {
        border: none;
        background: transparent;
        color: #9c857d;
        font-size: 0.72rem;
        cursor: pointer;
        padding: 0 4px;
    }
    .mcc-inline-copy:hover { color: #e5b8a8; }
    .mcc-slot-actions,
    .mcc-status-group {
        display: inline-flex;
        align-items: center;
        gap: 4px;
    }
    .mcc-status-btn {
        border: 1px solid rgba(255, 255, 255, 0.09);
        background: transparent;
        color: #9c857d;
        border-radius: 999px;
        padding: 3px 9px;
        font-size: 0.71rem;
        font-weight: 600;
        cursor: pointer;
        transition: all 0.14s ease;
    }
    .mcc-status-btn:hover:not(:disabled) { color: #f8efe6; border-color: rgba(229, 184, 168, 0.35); }
    .mcc-status-btn.is-pending.is-active { background: rgba(255, 255, 255, 0.08); color: #f8efe6; border-color: rgba(255, 255, 255, 0.22); }
    .mcc-status-btn.is-ready.is-active,
    .mcc-status-btn.is-edited.is-active { background: rgba(245, 158, 11, 0.16); color: #fcd34d; border-color: rgba(245, 158, 11, 0.42); }
    .mcc-status-btn.is-published.is-active { background: rgba(52, 211, 153, 0.16); color: #6ee7b7; border-color: rgba(52, 211, 153, 0.42); }

    /* Reels List Rows */
    .mcc-reel-row {
        padding: 20px 24px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
    }
    .mcc-reel-row:last-child { border-bottom: none; }
    .mcc-reel-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 12px;
        margin-bottom: 12px;
    }
    .mcc-reel-head-left,
    .mcc-reel-head-right {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 10px;
    }
    .mcc-reel-title { font-size: 0.96rem; font-weight: 600; color: #f8efe6; margin: 0; }
    .mcc-reel-body { display: flex; flex-direction: column; gap: 10px; }
    .mcc-reel-hooks { display: flex; flex-direction: column; gap: 4px; font-size: 0.83rem; }
    .mcc-reel-caption-block {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 14px;
        padding-top: 8px;
        border-top: 1px solid rgba(255, 255, 255, 0.05);
    }
    .mcc-reel-caption-text { font-size: 0.83rem; color: #e2d4ce; line-height: 1.5; flex: 1 1 auto; }
    .mcc-hashtags-line { font-size: 0.76rem; color: #d4a373; margin-top: 4px; }
    .mcc-btn-copy {
        border: 1px solid rgba(229, 184, 168, 0.22);
        background: rgba(255, 255, 255, 0.03);
        color: #e5b8a8;
        border-radius: 999px;
        padding: 4px 11px;
        font-size: 0.74rem;
        font-weight: 600;
        display: inline-flex;
        align-items: center;
        gap: 5px;
        cursor: pointer;
        white-space: nowrap;
        flex-shrink: 0;
    }
    .mcc-btn-copy:hover { border-color: rgba(229, 184, 168, 0.50); color: #f8efe6; }
    .mcc-reel-foot-tags {
        display: flex;
        flex-wrap: wrap;
        gap: 12px;
        font-size: 0.76rem;
        color: #9c857d;
    }
    .mcc-meta-tag { display: inline-flex; align-items: center; gap: 5px; }
    .mcc-meta-tag.is-rose { color: #e5b8a8; }
    .mcc-meta-tag.is-champagne { color: #f3d9a4; }
    .mcc-icon-btn {
        border: none;
        background: transparent;
        color: #8c756d;
        padding: 4px 6px;
        cursor: pointer;
    }
    .mcc-icon-btn:hover { color: #fda4af; }

    /* Luxury Empty State */
    .mcc-empty-surface {
        background: linear-gradient(180deg, rgba(34, 22, 27, 0.90) 0%, rgba(21, 14, 18, 0.96) 100%);
        border: 1px solid rgba(229, 184, 168, 0.14);
        border-radius: 16px;
        padding: 56px 24px;
        text-align: center;
    }
    .mcc-empty-icon {
        width: 52px;
        height: 52px;
        margin: 0 auto 14px;
        border-radius: 14px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        background: rgba(217, 143, 131, 0.12);
        border: 1px solid rgba(229, 184, 168, 0.22);
        color: #e5b8a8;
        font-size: 1.5rem;
    }
    .mcc-empty-title { font-family: 'Playfair Display', Georgia, serif; font-size: 1.25rem; color: #f8efe6; margin: 0 0 8px; }
    .mcc-empty-desc { font-size: 0.84rem; color: #9c857d; max-width: 480px; margin: 0 auto 22px; line-height: 1.55; }

    /* Slide-Over Day Drawer */
    .mcc-drawer-backdrop {
        position: fixed;
        inset: 0;
        background: rgba(9, 5, 7, 0.70);
        backdrop-filter: blur(4px);
        z-index: 1060;
    }
    .mcc-drawer {
        position: fixed;
        top: 0;
        right: 0;
        bottom: 0;
        width: min(560px, 100vw);
        background: linear-gradient(180deg, #22161b 0%, #140d11 100%);
        border-left: 1px solid rgba(229, 184, 168, 0.20);
        z-index: 1065;
        transform: translateX(100%);
        transition: transform 0.22s ease;
        display: flex;
        flex-direction: column;
    }
    .mcc-drawer.is-open { transform: translateX(0); }
    .mcc-drawer-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        padding: 20px 24px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.08);
    }
    .mcc-drawer-brand-cue { font-size: 0.72rem; text-transform: uppercase; letter-spacing: 0.1em; color: #e5b8a8; }
    .mcc-drawer-title { font-family: 'Playfair Display', Georgia, serif; font-size: 1.25rem; color: #f8efe6; margin: 2px 0 0; }
    .mcc-drawer-body { padding: 20px 24px; overflow-y: auto; flex: 1 1 auto; }
    .mcc-drawer-section { margin-bottom: 24px; }
    .mcc-drawer-eyebrow {
        font-size: 0.72rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.10em;
        color: #9c857d;
        padding-bottom: 8px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.07);
        margin-bottom: 12px;
    }

    /* Modals */
    .mcc-modal-backdrop {
        position: fixed;
        inset: 0;
        z-index: 1080;
        background: rgba(9, 5, 7, 0.78);
        backdrop-filter: blur(6px);
        display: flex;
        align-items: center;
        justify-content: center;
        padding: 18px;
        overflow-y: auto;
    }
    .mcc-modal-panel {
        width: 100%;
        max-width: 600px;
        max-height: calc(100vh - 36px);
        overflow-y: auto;
        background: linear-gradient(180deg, #24171c 0%, #150e12 100%);
        border: 1px solid rgba(229, 184, 168, 0.22);
        border-radius: 18px;
        box-shadow: 0 24px 64px rgba(0, 0, 0, 0.65);
        color: #f8efe6;
    }
    .mcc-modal-lg { max-width: 760px; }
    .mcc-modal-head {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        gap: 14px;
        padding: 20px 24px 16px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.07);
    }
    .mcc-modal-title { font-family: 'Playfair Display', Georgia, serif; font-size: 1.15rem; line-height: 1.24; margin: 0; color: #f8efe6; }
    .mcc-modal-sub { font-size: 0.78rem; color: #9c857d; margin: 4px 0 0; }
    .mcc-modal-close {
        border: none;
        background: transparent;
        color: #9c857d;
        font-size: 1.45rem;
        line-height: 1;
        cursor: pointer;
    }
    .mcc-modal-close:hover { color: #f8efe6; }
    .mcc-modal-body { padding: 20px 24px; }
    .mcc-modal-foot {
        display: flex;
        justify-content: flex-end;
        align-items: center;
        gap: 10px;
        margin-top: 20px;
        padding-top: 16px;
        border-top: 1px solid rgba(255, 255, 255, 0.07);
    }
    .mcc-dropzone {
        display: block;
        border: 1px dashed rgba(229, 184, 168, 0.34);
        border-radius: 14px;
        padding: 24px 18px;
        text-align: center;
        cursor: pointer;
        background: rgba(255, 255, 255, 0.02);
        transition: border-color 0.15s ease, background 0.15s ease;
    }
    .mcc-dropzone:hover,
    .mcc-dropzone.is-dragover {
        border-color: #d98f83;
        background: rgba(217, 143, 131, 0.08);
    }
    .mcc-dropzone-icon { font-size: 1.9rem; color: #e5b8a8; margin-bottom: 6px; }
    .mcc-dropzone-title { font-size: 0.88rem; font-weight: 600; color: #f8efe6; }
    .mcc-dropzone-hint { font-size: 0.75rem; color: #9c857d; margin-top: 4px; }
    .mcc-field-label { display: block; font-size: 0.74rem; font-weight: 600; color: #b8a29a; margin-bottom: 6px; }
    .mcc-control {
        background-color: #160f13 !important;
        border: 1px solid rgba(229, 184, 168, 0.20) !important;
        color: #f8efe6 !important;
        border-radius: 10px !important;
        font-size: 0.83rem !important;
    }
    .mcc-radio-stack { display: flex; flex-direction: column; gap: 8px; }
    .mcc-radio-opt {
        display: flex;
        align-items: center;
        gap: 9px;
        font-size: 0.81rem;
        color: #e2d4ce;
        cursor: pointer;
    }
    .mcc-radio-opt input { accent-color: #d98f83; }
    .mcc-alert-error {
        background: rgba(251, 113, 133, 0.12);
        border: 1px solid rgba(251, 113, 133, 0.34);
        color: #fda4af;
        border-radius: 10px;
        padding: 10px 14px;
        font-size: 0.81rem;
    }
    .mcc-preview-summary {
        display: grid;
        grid-template-columns: repeat(4, minmax(0, 1fr));
        gap: 12px;
        padding-bottom: 14px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.08);
    }
    .mcc-prev-stat-lbl { font-size: 0.68rem; text-transform: uppercase; letter-spacing: 0.08em; color: #9c857d; }
    .mcc-prev-stat-val { font-size: 0.85rem; font-weight: 600; color: #f8efe6; margin-top: 3px; white-space: nowrap; }
    .mcc-preview-notes {
        margin-top: 12px;
        padding: 9px 12px;
        border-radius: 10px;
        background: rgba(212, 163, 115, 0.10);
        border: 1px solid rgba(212, 163, 115, 0.28);
        color: #f3d9a4;
        font-size: 0.79rem;
    }
    .mcc-preview-table-wrap {
        max-height: 290px;
        overflow: auto;
        border: 1px solid rgba(255, 255, 255, 0.07);
        border-radius: 12px;
    }
    .mcc-preview-table { width: 100%; border-collapse: collapse; font-size: 0.79rem; }
    .mcc-preview-table th {
        padding: 9px 12px;
        text-align: left;
        font-size: 0.69rem;
        text-transform: uppercase;
        letter-spacing: 0.07em;
        color: #9c857d;
        border-bottom: 1px solid rgba(255, 255, 255, 0.07);
        background: rgba(16, 10, 13, 0.9);
        position: sticky;
        top: 0;
    }
    .mcc-preview-table td {
        padding: 9px 12px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.05);
        color: #f0e4de;
        vertical-align: top;
    }
    .mcc-text-btn {
        border: none;
        background: transparent;
        color: #e5b8a8;
        font-size: 0.76rem;
        font-weight: 600;
        cursor: pointer;
        padding: 0;
    }
    .mcc-kind-switch {
        display: inline-flex;
        padding: 3px;
        border-radius: 999px;
        background: rgba(14, 9, 11, 0.8);
        border: 1px solid rgba(229, 184, 168, 0.18);
        gap: 4px;
    }
    .mcc-kind-btn {
        border: none;
        background: transparent;
        color: #b8a29a;
        border-radius: 999px;
        padding: 5px 14px;
        font-size: 0.78rem;
        font-weight: 600;
        cursor: pointer;
    }
    .mcc-kind-btn.is-active {
        background: rgba(217, 143, 131, 0.22);
        color: #f8efe6;
    }
    .mcc-toast {
        position: fixed;
        right: 22px;
        bottom: 22px;
        z-index: 1120;
        background: #23161b;
        border: 1px solid rgba(229, 184, 168, 0.34);
        color: #f8efe6;
        padding: 10px 16px;
        border-radius: 12px;
        font-size: 0.82rem;
        box-shadow: 0 12px 32px rgba(0, 0, 0, 0.55);
        opacity: 0;
        pointer-events: none;
        transition: opacity 0.2s ease;
    }
    .mcc-toast.is-visible { opacity: 1; }

    @media (max-width: 767.98px) {
        .mcc-slot-row { grid-template-columns: 1fr; gap: 8px; }
        .mcc-preview-summary { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .mcc-prev-stat-val { white-space: normal; }
        .mcc-story-day-head, .mcc-reel-row { padding: 14px 16px; }
        .mcc-story-slots-list { padding: 4px 16px 14px; }
        .mcc-brand-pill { width: 100%; justify-content: space-between; }
        .mcc-modal-backdrop { align-items: flex-start; padding: 10px; }
        .mcc-modal-panel { max-height: calc(100dvh - 20px); }
        .mcc-modal-head { padding: 14px 16px 12px; }
        .mcc-modal-body { padding: 14px 16px; }
        .mcc-dropzone { padding: 14px 12px; }
        .mcc-dropzone-icon { font-size: 1.45rem; margin-bottom: 4px; }
        .mcc-modal-foot { margin-top: 14px; padding-top: 12px; }
    }
    @media print {
        .no-print { display: none !important; }
        .mcc-canvas, .mcc-month-surface, .mcc-list-surface {
            background: #ffffff !important;
            color: #111111 !important;
            border-color: #dddddd !important;
        }
        .mcc-title, .mcc-story-theme, .mcc-reel-title, .mcc-day-num, .mcc-slot-line {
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
    const storiesPerDay = Number(root.dataset.storiesPerDay || 5);
    const canEdit = root.dataset.canEdit === '1';
    const analyzeUrl = root.dataset.analyzeUrl;
    const importUrl = root.dataset.importUrl;
    const storeStoryUrl = root.dataset.storeStoryUrl;
    const storeReelUrl = root.dataset.storeReelUrl;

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
        toastTimer = setTimeout(() => toastEl.classList.remove('is-visible'), 3000);
    }

    function escapeHtml(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    async function copyText(text) {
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
            showToast('Copied to clipboard');
        } catch (e) {
            showToast('Unable to copy automatically');
        }
    }

    // 1-click Copy delegation
    document.addEventListener('click', (e) => {
        const copyBtn = e.target.closest('.js-mcc-copy');
        if (!copyBtn) return;
        e.stopPropagation();
        const txt = copyBtn.dataset.copyText || '';
        if (txt) copyText(txt);
    });

    // Stories Plan Accordion + Phase Filter
    document.querySelectorAll('.js-mcc-toggle-day').forEach(btn => {
        btn.addEventListener('click', () => {
            const block = btn.closest('.mcc-story-day-block');
            const list = block?.querySelector('.mcc-story-slots-list');
            if (!block || !list) return;
            const open = block.classList.toggle('is-open');
            list.classList.toggle('d-none', !open);
            btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
    });

    document.querySelectorAll('[data-phase-filter]').forEach(btn => {
        btn.addEventListener('click', () => {
            const phase = btn.dataset.phaseFilter;
            document.querySelectorAll('[data-phase-filter]').forEach(b => b.classList.toggle('is-active', b === btn));
            document.querySelectorAll('.mcc-story-day-block').forEach(block => {
                const show = phase === 'all' || block.dataset.storyPhase === phase;
                block.style.display = show ? '' : 'none';
            });
        });
    });

    // Story Slot & Reel Status Toggles (works in list tabs AND inside Day Drawer!)
    async function patchSlotStatus(btn) {
        if (!canEdit || btn.disabled) return;
        const url = btn.dataset.updateUrl;
        const status = btn.dataset.status;
        if (!url || !status) return;
        const row = btn.closest('[data-slot-id]');
        const slotId = row?.dataset.slotId;
        const slotDate = row?.dataset.slotDate;
        const wasPublished = Boolean(row?.querySelector('.js-mcc-slot-status.is-published.is-active'));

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
                body: JSON.stringify({ status }),
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok || !data.ok) throw new Error(data.message || 'Unable to update story status.');

            // Sync all matching status buttons on page & drawer
            document.querySelectorAll(`[data-slot-id="${slotId}"] .js-mcc-slot-status`).forEach(b => {
                b.classList.toggle('is-active', b.dataset.status === status);
            });

            const nowPublished = status === 'published';
            const topStoriesPubEl = document.getElementById('mccStatStoriesPub');
            if (topStoriesPubEl && wasPublished !== nowPublished) {
                const cur = Number(topStoriesPubEl.textContent || 0);
                topStoriesPubEl.textContent = String(Math.max(0, cur + (nowPublished ? 1 : -1)));
            }

            if (data.story_day && slotDate) {
                const pub = Number(data.story_day.published_count || 0);
                const tot = Math.max(Number(data.story_day.total_slots || 0), storiesPerDay);
                if (dayDetailsMap[slotDate]) {
                    dayDetailsMap[slotDate].story_day = data.story_day;
                    dayDetailsMap[slotDate].stories_published = pub;
                    dayDetailsMap[slotDate].stories_scheduled = Number(data.story_day.total_slots || 0);
                    dayDetailsMap[slotDate].stories_target = tot;
                }
                const cellLbl = document.querySelector(`[data-cell-stories-label="${slotDate}"]`);
                if (cellLbl) {
                    cellLbl.textContent = `${pub}/${tot} Stories`;
                    cellLbl.classList.toggle('is-done', pub >= tot && tot > 0);
                }
                const dayProg = document.querySelector(`[data-day-progress="${slotDate}"]`);
                if (dayProg) {
                    dayProg.textContent = `${pub}/${tot} Published`;
                    dayProg.classList.toggle('is-emerald', pub >= tot && tot > 0);
                }
            }
            showToast(`Story marked ${status}`);
        } catch (err) {
            showToast(err?.message || 'Unable to update story');
        } finally {
            btn.disabled = false;
        }
    }

    async function patchReelStatus(btn) {
        if (!canEdit || btn.disabled) return;
        const url = btn.dataset.updateUrl;
        const status = btn.dataset.status;
        const row = btn.closest('[data-reel-id]');
        const reelId = row?.dataset.reelId;
        const wasPublished = Boolean(row?.querySelector('.js-mcc-reel-status.is-published.is-active'));
        if (!url || !status) return;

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
                body: JSON.stringify({ status }),
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok || !data.ok) throw new Error(data.message || 'Unable to update reel status.');

            document.querySelectorAll(`[data-reel-id="${reelId}"] .js-mcc-reel-status`).forEach(b => {
                b.classList.toggle('is-active', b.dataset.status === status);
            });

            const nowPublished = status === 'published';
            const topReelsPubEl = document.getElementById('mccStatReelsPub');
            if (topReelsPubEl && wasPublished !== nowPublished) {
                const cur = Number(topReelsPubEl.textContent || 0);
                topReelsPubEl.textContent = String(Math.max(0, cur + (nowPublished ? 1 : -1)));
            }

            if (data.reel && data.reel.scheduled_date && dayDetailsMap[data.reel.scheduled_date]) {
                const list = dayDetailsMap[data.reel.scheduled_date].reels || [];
                const idx = list.findIndex(r => String(r.id) === String(reelId));
                if (idx >= 0) list[idx] = data.reel;
            }
            showToast(`Reel marked ${status}`);
        } catch (err) {
            showToast(err?.message || 'Unable to update reel');
        } finally {
            btn.disabled = false;
        }
    }

    document.addEventListener('click', (e) => {
        const slotBtn = e.target.closest('.js-mcc-slot-status');
        if (slotBtn) {
            e.stopPropagation();
            patchSlotStatus(slotBtn);
            return;
        }
        const reelBtn = e.target.closest('.js-mcc-reel-status');
        if (reelBtn) {
            e.stopPropagation();
            patchReelStatus(reelBtn);
            return;
        }
        const delReelBtn = e.target.closest('.js-mcc-delete-reel');
        if (delReelBtn && canEdit) {
            e.stopPropagation();
            if (!window.confirm('Remove this Reel from the calendar?')) return;
            fetch(delReelBtn.dataset.destroyUrl, {
                method: 'DELETE',
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken, 'X-Requested-With': 'XMLHttpRequest' },
            }).then(r => r.json()).then(d => {
                if (d.ok) {
                    delReelBtn.closest('[data-reel-id]')?.remove();
                    showToast('Reel removed');
                }
            });
        }
    });

    // Day Detail Slide-Over Drawer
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
                const lockup = [r.cover_lockup_category, r.cover_lockup_title].filter(Boolean).join(' / ');
                return `
                    <div class="mcc-reel-row px-0 py-3" data-reel-id="${r.id}">
                        <div class="d-flex align-items-center justify-content-between gap-2 flex-wrap mb-2">
                            <div class="d-flex align-items-center gap-2 flex-wrap">
                                ${r.pillar ? `<span class="mcc-chip is-rose">${escapeHtml(r.pillar)}</span>` : ''}
                                <strong style="color:#f8efe6;">${escapeHtml(r.service_or_topic || 'Scheduled Reel')}</strong>
                            </div>
                            <div class="mcc-status-group">
                                ${['pending', 'edited', 'published'].map(st => `
                                    <button type="button" class="mcc-status-btn js-mcc-reel-status is-${st} ${r.status === st ? 'is-active' : ''}"
                                            data-update-url="${escapeHtml(r.update_url)}" data-status="${st}" ${canEdit ? '' : 'disabled'}>
                                        ${st.charAt(0).toUpperCase() + st.slice(1)}
                                    </button>
                                `).join('')}
                            </div>
                        </div>
                        ${r.hook_visual ? `<div class="mcc-slot-line mb-1"><span class="mcc-field-tag">V:</span><span>${escapeHtml(r.hook_visual)}</span></div>` : ''}
                        ${r.hook_text ? `<div class="mcc-slot-line mb-1"><span class="mcc-field-tag is-champagne">T:</span><span>${escapeHtml(r.hook_text)}</span></div>` : ''}
                        ${r.asset_filename ? `<div class="mcc-slot-line mb-1"><span class="mcc-field-tag">Asset</span><span>${escapeHtml(r.asset_filename)}</span></div>` : ''}
                        ${lockup ? `<div class="mcc-slot-line mb-1"><span class="mcc-field-tag is-champagne">Cover Lockup</span><span>${escapeHtml(lockup)}</span></div>` : ''}
                        ${r.full_caption ? `
                            <div class="mt-2 pt-2" style="border-top:1px solid rgba(255,255,255,0.06);">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <span class="mcc-field-tag">Caption</span>
                                    <button type="button" class="mcc-inline-copy js-mcc-copy" data-copy-text="${escapeHtml(r.full_caption)}"><i class="bx bx-copy"></i> Copy Caption</button>
                                </div>
                                <div style="font-size:0.81rem; color:#e2d4ce; white-space:pre-line;">${escapeHtml(r.full_caption)}</div>
                            </div>
                        ` : ''}
                        ${r.dm_cta ? `<div class="mt-2"><span class="mcc-meta-tag is-rose"><i class="bx bx-message-rounded-dots"></i> ${escapeHtml(r.dm_cta)}</span></div>` : ''}
                    </div>
                `;
            }).join('')
            : `<div class="small" style="color:#8c756d;">No Reel scheduled on this date.</div>`;

        const sDay = cell.story_day;
        const slots = sDay?.slots || [];
        const storiesHeaderMeta = sDay
            ? `<div class="d-flex flex-wrap gap-2 mb-3">
                    ${sDay.theme ? `<span class="fw-semibold" style="color:#f8efe6; font-size:0.88rem;">${escapeHtml(sDay.theme)}</span>` : ''}
                    ${sDay.phase ? `<span class="mcc-chip is-champagne">${escapeHtml(sDay.phase)}</span>` : ''}
                    ${sDay.stack_code ? `<span class="mcc-chip">Stack: ${escapeHtml(sDay.stack_code)}</span>` : ''}
                    ${sDay.dm_keyword ? `<span class="mcc-chip is-rose">DM: ${escapeHtml(sDay.dm_keyword)}</span>` : ''}
               </div>`
            : '';

        const slotsHtml = slots.length > 0
            ? slots.map(s => `
                <div class="py-3" style="border-bottom:1px solid rgba(255,255,255,0.06);" data-slot-id="${s.id}" data-slot-date="${escapeHtml(dateStr)}">
                    <div class="d-flex align-items-center justify-content-between gap-2 flex-wrap mb-2">
                        <div class="d-flex align-items-center gap-2 flex-wrap">
                            <span class="mcc-slot-code mcc-num">S${s.slot_number}</span>
                            ${s.scheduled_time ? `<span class="mcc-slot-time mcc-num">${escapeHtml(s.scheduled_time)}</span>` : ''}
                            ${s.template_code ? `<span class="mcc-chip is-subtle">${escapeHtml(s.template_code)}</span>` : ''}
                        </div>
                        <div class="mcc-status-group">
                            ${['pending', 'ready', 'published'].map(st => `
                                <button type="button" class="mcc-status-btn js-mcc-slot-status is-${st} ${s.status === st ? 'is-active' : ''}"
                                        data-update-url="${escapeHtml(s.update_url)}" data-status="${st}" ${canEdit ? '' : 'disabled'}>
                                    ${st.charAt(0).toUpperCase() + st.slice(1)}
                                </button>
                            `).join('')}
                        </div>
                    </div>
                    ${s.footage_notes ? `<div class="mcc-slot-line mb-1"><span class="mcc-field-tag">Footage</span><span>${escapeHtml(s.footage_notes)}</span></div>` : ''}
                    ${s.on_screen_copy ? `
                        <div class="mcc-slot-line mb-1">
                            <span class="mcc-field-tag">Copy</span>
                            <span>${escapeHtml(s.on_screen_copy)}</span>
                            <button type="button" class="mcc-inline-copy js-mcc-copy" data-copy-text="${escapeHtml(s.on_screen_copy)}"><i class="bx bx-copy"></i> Copy</button>
                        </div>
                    ` : ''}
                    ${s.review_or_proof ? `<div class="mcc-slot-line mb-1"><span class="mcc-field-tag is-champagne">5&#9733; Review</span><span>${escapeHtml(s.review_or_proof)}</span></div>` : ''}
                    ${s.sticker_or_cta ? `<div class="mcc-slot-line"><span class="mcc-field-tag is-rose">Sticker / CTA</span><span>${escapeHtml(s.sticker_or_cta)}</span></div>` : ''}
                </div>
            `).join('')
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

    // 3-Step PDF Upload & Preview Modal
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
    const analyzeBtn = document.getElementById('mccAnalyzePdfBtn');
    const applyBtn = document.getElementById('mccApplyPdfBtn');
    const previewSummary = document.getElementById('mccPreviewSummary');
    const previewNotes = document.getElementById('mccPreviewNotes');
    const previewThead = document.getElementById('mccPreviewThead');
    const previewTbody = document.getElementById('mccPreviewTbody');
    const togglePreviewBtn = document.getElementById('mccToggleFullPreviewBtn');

    let latestPreview = null;
    let previewExpanded = false;

    function openPdfModal(presetBrand = null, presetType = null) {
        if (!pdfModal) return;
        latestPreview = null;
        previewExpanded = false;
        pdfStep1?.classList.remove('d-none');
        pdfStep2?.classList.add('d-none');
        pdfErrorBox?.classList.add('d-none');
        applyErrorBox?.classList.add('d-none');
        if (pdfFileInput) pdfFileInput.value = '';
        if (pdfFilenameLabel) pdfFilenameLabel.textContent = 'Drop a 30-day Content Plan PDF or click to browse';
        if (pdfBrandSelect) pdfBrandSelect.value = presetBrand || '';
        if (pdfTypeSelect) pdfTypeSelect.value = presetType || '';
        pdfModal.classList.remove('d-none');
    }

    function closePdfModal() {
        pdfModal?.classList.add('d-none');
    }

    document.getElementById('mccOpenPdfModalBtn')?.addEventListener('click', () => openPdfModal(activeBrand, ''));
    document.querySelectorAll('.js-mcc-open-pdf-preset').forEach(btn => {
        btn.addEventListener('click', () => openPdfModal(btn.dataset.presetBrand || activeBrand, btn.dataset.presetType || ''));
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
            previewTbody.innerHTML = rows.map(r => {
                const lockup = [r.cover_lockup_category, r.cover_lockup_title].filter(Boolean).join(' / ');
                return `<tr>
                    <td class="mcc-num">D${escapeHtml(r.day_number ?? '')}</td>
                    <td class="mcc-num">${escapeHtml(r.scheduled_date || '')}</td>
                    <td><strong>${escapeHtml(r.service_or_topic || '')}</strong>${r.pillar ? `<div style="font-size:0.72rem; color:#b8a29a;">${escapeHtml(r.pillar)}</div>` : ''}</td>
                    <td>${lockup ? escapeHtml(lockup) : '<span style="color:#8c756d;">—</span>'}</td>
                </tr>`;
            }).join('');
            const total = (data.reels || []).length;
            if (togglePreviewBtn) {
                togglePreviewBtn.classList.toggle('d-none', total <= 8);
                togglePreviewBtn.textContent = previewExpanded ? 'Show Fewer Rows' : `Expand All ${total} Rows`;
            }
        } else {
            previewThead.innerHTML = '<tr><th>Day</th><th>Date</th><th>Theme / Phase</th><th>Slots</th></tr>';
            const rows = (data.days || []).slice(0, limit);
            previewTbody.innerHTML = rows.map(d => `<tr>
                <td class="mcc-num">Day ${escapeHtml(d.day_number ?? '')}</td>
                <td class="mcc-num">${escapeHtml(d.scheduled_date || '')}</td>
                <td><strong>${escapeHtml(d.theme || '')}</strong>${d.phase ? `<div style="font-size:0.72rem; color:#f3d9a4;">${escapeHtml(d.phase)}</div>` : ''}</td>
                <td class="mcc-num">${(d.slots || []).length} stories</td>
            </tr>`).join('');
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
        analyzeBtn.disabled = true;
        analyzeBtn.textContent = 'Analyzing...';

        const fd = new FormData();
        fd.append('plan_pdf', file);
        if (pdfBrandSelect?.value) fd.append('brand', pdfBrandSelect.value);
        if (pdfTypeSelect?.value) fd.append('plan_type', pdfTypeSelect.value);
        if (pdfYearInput?.value) fd.append('start_year', pdfYearInput.value);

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

            const rangeLabel = (data.date_range_start && data.date_range_end)
                ? `${data.date_range_start} → ${data.date_range_end}`
                : 'Not detected';
            const planLabel = data.plan_type === 'reels' ? '30-Day Reels Plan' : '30-Day Stories Plan';
            const countLabel = data.plan_type === 'reels'
                ? `${data.items_count} Reels`
                : `${data.days_count} Days · ${data.items_count} Stories`;

            if (previewSummary) {
                previewSummary.innerHTML = `
                    <div><div class="mcc-prev-stat-lbl">Brand</div><div class="mcc-prev-stat-val">${escapeHtml(data.brand_label)}</div></div>
                    <div><div class="mcc-prev-stat-lbl">Plan Type</div><div class="mcc-prev-stat-val">${escapeHtml(planLabel)}</div></div>
                    <div><div class="mcc-prev-stat-lbl">Date Range</div><div class="mcc-prev-stat-val mcc-num">${escapeHtml(rangeLabel)}</div></div>
                    <div><div class="mcc-prev-stat-lbl">Extracted</div><div class="mcc-prev-stat-val mcc-num">${escapeHtml(countLabel)}</div></div>
                `;
            }
            if (previewNotes) {
                const notesList = Array.isArray(data.notes) ? data.notes.filter(Boolean) : [];
                previewNotes.classList.toggle('d-none', notesList.length === 0);
                previewNotes.innerHTML = notesList.map(n => `<div>&bull; ${escapeHtml(n)}</div>`).join('');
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

    document.addEventListener('keydown', (e) => {
        if (e.key !== 'Escape') return;
        if (pdfModal && !pdfModal.classList.contains('d-none')) { closePdfModal(); return; }
        if (manualModal && !manualModal.classList.contains('d-none')) { closeManualModal(); return; }
        if (drawer?.classList.contains('is-open')) closeDayDrawer();
    });
})();
</script>
