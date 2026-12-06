@extends('layouts.app')
@section('title', 'Content · Marketing')

@section('content')
@php
    $pillars = $scorecard['pillars'];
    $pDrive = $pillars['drive_audits'];
    $pContent = $pillars['content_execution'];
    $setting = $scorecard['editor_scorecard']['setting'] ?? $scorecard['setting'];

    $staffOptions = $editors->isNotEmpty() ? $editors : $specialists;
    $staffIdVal = $selectedEditor?->id ?? $selectedSpecialist?->id;
    $cardQuery = $contentBaseQuery ?? $baseQuery;

    $calUrl = route('kpi.content-calendar.index', array_filter([
        'month' => $selectedMonth,
        'specialist' => ($canManage && $staffIdVal) ? $staffIdVal : null,
        'week' => $weeklyCalendar['is_current_week'] ? null : $weeklyCalendar['week_start'],
    ], fn ($v) => $v !== null && $v !== ''));

    $kpiHubUrl = route('kpi.hub', array_filter([
        'month' => $selectedMonth,
        'specialist' => ($canManage && $staffIdVal) ? $staffIdVal : null,
    ], fn ($v) => $v !== null && $v !== ''));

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

    $workspaceCards = [
        [
            'icon' => 'bx-calendar',
            'title' => 'Weekly Content Calendar',
            'desc' => 'Schedule and publish daily Reels and Stories across Instagram, TikTok, and Facebook.',
            'meta' => $weeklyCalendar['meta_label'] ?? ($weeklyCalendar['completed_count'] . ' / ' . $weeklyCalendar['total_days'] . ' posted ' . ($weeklyCalendar['is_current_week'] ? 'this week' : 'that week')),
            'url' => $calUrl,
        ],
        [
            'icon' => 'bx-image-alt',
            'title' => 'Graphic Posts',
            'desc' => 'Track on-demand offer flyers, story cards, and CRM offer graphics.',
            'meta' => $gfxMeta,
            'url' => route('kpi.social-media.content-execution', $cardQuery),
        ],
        [
            'icon' => 'bx-folder-open',
            'title' => 'Asset Management',
            'desc' => 'Organize raw branch footage and finalized content in Google Drive.',
            'meta' => $driveMeta,
            'url' => route('kpi.social-media.asset-management', $cardQuery),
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
                Manage weekly schedules, graphic posts, and Drive assets.
            </p>
        </div>

        <div class="sm-header-actions">
            <form method="GET" action="{{ route('kpi.social-media.index') }}" class="d-flex align-items-center gap-2 m-0">
                @if ($canManage && $staffOptions->isNotEmpty())
                    <select name="specialist" class="form-select sm-control sm-control-compact" onchange="this.form.submit()" aria-label="Select Content Staff">
                        @foreach ($staffOptions as $sp)
                            <option value="{{ $sp->id }}" {{ $staffIdVal === $sp->id ? 'selected' : '' }}>
                                {{ $sp->name }}
                            </option>
                        @endforeach
                    </select>
                @elseif ($canManage && $staffIdVal)
                    <input type="hidden" name="specialist" value="{{ $staffIdVal }}">
                @endif
                <input type="month" name="month" value="{{ $selectedMonth }}" class="form-control sm-control sm-control-compact" onchange="this.form.submit()" aria-label="Select Month">
            </form>

            @if ($canManage)
                <button type="button" class="sm-btn-ghost" @click="settingsOpen = true">
                    <i class="bx bx-slider-alt"></i> Settings
                </button>
            @endif

            @moduleView('kpis')
                <a href="{{ $kpiHubUrl }}" class="sm-btn-ghost">
                    View KPIs <i class="bx bx-right-arrow-alt"></i>
                </a>
            @endmoduleView
        </div>
    </header>

    {{-- =====================================================================
         2. 3 EQUAL-HEIGHT CONTENT PRODUCTION CARDS (Balanced 3-Column Grid)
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

    @include('kpi.social-media.partials._settings-modal', [
        'settingsTitle' => 'Content Targets & Settings',
        'settingsScope' => 'content',
        'settingsReturnTo' => 'content',
        'returnSpecialistId' => $staffIdVal,
        'setting' => $setting,
    ])
</div>

@include('kpi.social-media.partials._styles')
@endsection
