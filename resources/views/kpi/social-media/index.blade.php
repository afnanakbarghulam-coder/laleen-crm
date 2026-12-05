@extends('layouts.app')
@section('title', 'Content — Marketing')

@section('content')
@php
    $pillars = $scorecard['pillars'];
    $pDrive = $pillars['drive_audits'];
    $pContent = $pillars['content_execution'];
    $pDm = $pillars['dm_management'];
    $pInf = $pillars['influencers'];
    $pInbound = $pillars['inbound_queries'];
    $setting = $scorecard['setting'];
    $specialistIdVal = $selectedSpecialist?->id;

    $calUrl = route('kpi.content-calendar.index', array_filter([
        'month' => $selectedMonth,
        'week' => $weeklyCalendar['is_current_week'] ? null : $weeklyCalendar['week_start'],
    ]));

    $reqTotal = (int) ($pContent['graphic_requests_total'] ?? 0);
    $reqCompleted = (int) ($pContent['graphic_requests_completed'] ?? 0);
    $reqPending = (int) ($pContent['graphic_requests_pending'] ?? 0);
    $gfxRequested = (int) ($pContent['graphics_requested'] ?? 0);
    $gfxDelivered = (int) ($pContent['graphics_on_time'] ?? 0);
    $gfxMeta = $reqTotal > 0
        ? ($reqPending > 0 ? "{$reqPending} pending · {$reqCompleted} completed" : "{$reqCompleted} / {$reqTotal} completed")
        : ($gfxRequested > 0 ? "{$gfxDelivered} / {$gfxRequested} delivered" : '0 requests this month');

    $driveCount = (int) ($pDrive['total_audits'] ?? 0);
    $driveMeta = $driveCount > 0
        ? ($driveCount . ' Drive ' . \Illuminate\Support\Str::plural('check', $driveCount))
        : 'No checks yet';

    $dmCount = (int) ($pDm['total_checks'] ?? 0);
    $dmMeta = $dmCount . ' ' . \Illuminate\Support\Str::plural('check', $dmCount) . ' this month';

    $inboundCount = (int) ($pInbound['total_qualified'] ?? 0);
    $inboundPending = (int) ($pInbound['pending_count'] ?? 0);
    $inboundMeta = $inboundPending > 0
        ? (number_format($inboundCount) . ' qualified · ' . number_format($inboundPending) . ' pending')
        : (number_format($inboundCount) . ' qualified ' . \Illuminate\Support\Str::plural('query', $inboundCount));

    $workspaceCards = [
        [
            'icon' => 'bx-calendar',
            'title' => 'Weekly Content Calendar',
            'desc' => 'Schedule and publish daily Reels and Stories across Instagram, TikTok, and Facebook.',
            'meta' => $weeklyCalendar['completed_count'] . ' / ' . $weeklyCalendar['total_days'] . ' posted ' . ($weeklyCalendar['is_current_week'] ? 'this week' : 'that week'),
            'url' => $calUrl,
        ],
        [
            'icon' => 'bx-image-alt',
            'title' => 'Graphic Posts',
            'desc' => 'Track on-demand offer flyers, story cards, and CRM offer graphics.',
            'meta' => $gfxMeta,
            'url' => route('kpi.social-media.content-execution', $baseQuery),
        ],
        [
            'icon' => 'bx-folder-open',
            'title' => 'Asset Management',
            'desc' => 'Organize raw branch footage and finalized content in Google Drive.',
            'meta' => $driveMeta,
            'url' => route('kpi.social-media.asset-management', $baseQuery),
        ],
        [
            'icon' => 'bx-group',
            'title' => 'Influencer Collaborations',
            'desc' => 'Manage Doha influencer approvals, branch visits, deliverables, and Drive files.',
            'meta' => 'Old Airport ' . $pInf['old_airport_qualified'] . '/' . max(1, (int) ($pInf['old_airport_target'] ?? 2)) . ' · Al Wakrah ' . $pInf['wakrah_qualified'] . '/' . max(1, (int) ($pInf['wakrah_target'] ?? 2)),
            'url' => route('kpi.social-media.influencers', $baseQuery),
        ],
        [
            'icon' => 'bx-message-rounded-dots',
            'title' => 'DM & Comment Management',
            'desc' => 'Track 15-minute response checks and WhatsApp routing across IG, TikTok, and FB.',
            'meta' => $dmMeta,
            'url' => route('kpi.social-media.dm-management', $baseQuery),
        ],
        [
            'icon' => 'bx-trending-up',
            'title' => 'Qualified Inbound Queries',
            'desc' => 'Auto-synced organic DM handoffs and WhatsApp inquiries from CRM Leads.',
            'meta' => $inboundMeta,
            'url' => route('kpi.social-media.inbound-queries', $baseQuery),
        ],
    ];
@endphp

<div class="sm-canvas" x-data="{ settingsOpen: {{ ($canManage && $errors->any()) ? 'true' : 'false' }} }" @keydown.escape.window="settingsOpen = false">
    {{-- =====================================================================
         1. CLEAN LALEEN-MINIMAL-UI WORKSPACE HEADER
         ===================================================================== --}}
    <header class="sm-header">
        <div>
            @if (auth()->user()?->canView('operations') || auth()->user()?->canView('kpis'))
                <a href="{{ route('kpi.marketing.index') }}" class="sm-back-link">
                    <i class="bx bx-left-arrow-alt"></i> Marketing
                </a>
            @elseif (auth()->user()?->isSalonStaff() && \Illuminate\Support\Facades\Route::has('portal.profile'))
                <a href="{{ route('portal.profile') }}" class="sm-back-link">
                    <i class="bx bx-left-arrow-alt"></i> My Profile
                </a>
            @endif
            <h1 class="sm-display-title">Content</h1>
            <p class="sm-subtitle">
                Manage weekly schedules, graphic posts, Drive assets, influencers, DMs, and organic inquiries.
            </p>
        </div>

        <div class="sm-header-actions">
            <form method="GET" action="{{ route('kpi.social-media.index') }}" class="d-flex align-items-center gap-2 m-0">
                @if ($canManage && $specialists->count() > 1)
                    <select name="specialist" class="form-select sm-control sm-control-compact" onchange="this.form.submit()" aria-label="Select Content Specialist">
                        @foreach ($specialists as $sp)
                            <option value="{{ $sp->id }}" {{ $specialistIdVal === $sp->id ? 'selected' : '' }}>
                                {{ $sp->name }}
                            </option>
                        @endforeach
                    </select>
                @elseif ($canManage && $specialistIdVal)
                    <input type="hidden" name="specialist" value="{{ $specialistIdVal }}">
                @endif
                <input type="month" name="month" value="{{ $selectedMonth }}" class="form-control sm-control sm-control-compact" onchange="this.form.submit()" aria-label="Select Month">
            </form>

            @if ($canManage)
                <button type="button" class="sm-btn-ghost" @click="settingsOpen = true">
                    <i class="bx bx-slider-alt"></i> Settings
                </button>
            @endif

            @moduleView('kpis')
                <a href="{{ route('kpi.hub', ['month' => $selectedMonth]) }}" class="sm-btn-ghost">
                    View KPIs <i class="bx bx-right-arrow-alt"></i>
                </a>
            @endmoduleView
        </div>
    </header>

    {{-- =====================================================================
         2. 6 EQUAL-HEIGHT CONTENT WORKSPACE CARDS (3×2 Minimalist Grid)
         ===================================================================== --}}
    <section class="sm-hub-grid" aria-label="Content Workspace Modules">
        @foreach ($workspaceCards as $card)
            <a href="{{ $card['url'] }}" class="sm-ws-card">
                <div>
                    <div class="sm-ws-icon">
                        <i class="bx {{ $card['icon'] }}"></i>
                    </div>
                    <h2 class="sm-ws-title">{{ $card['title'] }}</h2>
                    <p class="sm-ws-desc">{{ $card['desc'] }}</p>
                </div>

                <div class="sm-ws-footer">
                    <span class="sm-num">{{ $card['meta'] }}</span>
                    <span class="sm-card-open">Open <i class="bx bx-right-arrow-alt"></i></span>
                </div>
            </a>
        @endforeach
    </section>

    {{-- =====================================================================
         TARGETS & SCHEDULE SETTINGS MODAL (Admin / Operations Manager ONLY)
         ===================================================================== --}}
    @if ($canManage)
        <template x-teleport="body">
            <div
                id="socialMediaKpiSettingsModal"
                class="sm-modal-backdrop"
                x-show="settingsOpen"
                x-cloak
                x-transition.opacity.duration.150ms
                @click.self="settingsOpen = false"
                role="dialog"
                aria-modal="true"
                aria-labelledby="socialMediaKpiSettingsLabel"
            >
                <div class="sm-modal-panel" @click.stop>
                    <div class="sm-modal-head">
                        <div>
                            <h3 class="sm-modal-title" id="socialMediaKpiSettingsLabel">Content Targets &amp; Settings</h3>
                            <p class="sm-modal-sub">{{ $scorecard['month_label'] }} &middot; Settings carry forward automatically unless overridden.</p>
                        </div>
                        <button type="button" class="sm-modal-close" @click="settingsOpen = false" aria-label="Close">
                            <i class="bx bx-x"></i>
                        </button>
                    </div>

                    <form method="POST" action="{{ route('kpi.social-media.settings.save') }}">
                        @csrf
                        <input type="hidden" name="month_key" value="{{ $selectedMonth }}">

                        <div class="sm-modal-body">
                            @if ($errors->any())
                                <div class="sm-alert-error">{{ $errors->first() }}</div>
                            @endif

                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label class="sm-field-lbl" for="sm_stage">Employment Stage</label>
                                    <select id="sm_stage" name="employment_stage" class="form-select sm-control">
                                        @foreach ($employmentStages as $stKey => $stLabel)
                                            <option value="{{ $stKey }}" {{ old('employment_stage', $setting->employment_stage) === $stKey ? 'selected' : '' }}>
                                                {{ $stLabel }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-md-6">
                                    <label class="sm-field-lbl" for="sm_offer_stories">Min Offer Stories / Day</label>
                                    <input id="sm_offer_stories" type="number" name="min_offer_stories_per_day" min="0" max="30" value="{{ old('min_offer_stories_per_day', $setting->min_offer_stories_per_day ?? 2) }}" class="form-control sm-control" required>
                                </div>
                                <div class="col-md-6">
                                    <label class="sm-field-lbl" for="sm_min_reels">Min Reels / Week (Optional)</label>
                                    <input id="sm_min_reels" type="number" name="min_reels_per_week" min="0" max="50" value="{{ old('min_reels_per_week', $setting->min_reels_per_week) }}" placeholder="e.g. 4" class="form-control sm-control">
                                </div>
                                <div class="col-md-6">
                                    <label class="sm-field-lbl" for="sm_min_stories">Min Stories / Day (Optional)</label>
                                    <input id="sm_min_stories" type="number" name="min_stories_per_day" min="0" max="50" value="{{ old('min_stories_per_day', $setting->min_stories_per_day) }}" placeholder="e.g. 5" class="form-control sm-control">
                                </div>
                                <div class="col-12">
                                    <div class="sm-divider-box">
                                        <label class="sm-check-lbl mb-2">
                                            <input type="checkbox" name="is_baseline_month" value="1" {{ old('is_baseline_month', $setting->is_baseline_month) ? 'checked' : '' }}>
                                            <span style="color: #f8efe6; font-weight: 600;">Month 1 Baseline Mode</span>
                                        </label>
                                        <p class="sm-muted mb-3">Inbound Queries are recorded without penalizing the Social Media Agent KPI score while enabled.</p>
                                        <div class="row g-3">
                                            <div class="col-md-6">
                                                <label class="sm-field-lbl" for="sm_inbound_target">Month 2+ Inbound Queries Target</label>
                                                <input id="sm_inbound_target" type="number" name="inbound_queries_target" min="1" max="100000" value="{{ old('inbound_queries_target', $setting->inbound_queries_target) }}" placeholder="e.g. 120" class="form-control sm-control">
                                            </div>
                                            <div class="col-md-6">
                                                <label class="sm-field-lbl" for="sm_inf_branch_target">Influencers / Branch Target</label>
                                                <input id="sm_inf_branch_target" type="number" name="influencers_per_branch_target" min="1" max="20" value="{{ old('influencers_per_branch_target', $setting->influencers_per_branch_target ?? 2) }}" class="form-control sm-control" required>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <label class="sm-field-lbl" for="sm_hours">Working Hours</label>
                                    <input id="sm_hours" type="text" name="working_hours" value="{{ old('working_hours', $setting->working_hours) }}" placeholder="e.g. 10:00 AM – 7:00 PM QAT" class="form-control sm-control">
                                </div>
                                <div class="col-md-6">
                                    <label class="sm-field-lbl" for="sm_off">Weekly Off</label>
                                    <input id="sm_off" type="text" name="weekly_off" value="{{ old('weekly_off', $setting->weekly_off) }}" placeholder="e.g. Sunday" class="form-control sm-control">
                                </div>
                            </div>
                        </div>

                        <div class="sm-modal-foot">
                            <button type="button" class="sm-btn-ghost" @click="settingsOpen = false">Cancel</button>
                            <button type="submit" class="sm-btn-primary">Save Settings</button>
                        </div>
                    </form>
                </div>
            </div>
        </template>
    @endif
</div>

@include('kpi.social-media.partials._styles')
@endsection
