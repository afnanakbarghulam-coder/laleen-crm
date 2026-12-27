@extends('layouts.app')
@section('title', 'Content · Marketing')

@section('content')
@php
    $setting = $scorecard['editor_scorecard']['setting'] ?? $scorecard['setting'];

    $staffOptions = $editors->isNotEmpty() ? $editors : $specialists;
    $staffIdVal = $selectedEditor?->id ?? $selectedSpecialist?->id;

    $calBaseParams = array_filter([
        'month' => $selectedMonth,
        'specialist' => ($canManage && $staffIdVal) ? $staffIdVal : null,
    ], fn ($v) => $v !== null && $v !== '');

    $calUrl = route('kpi.content-calendar.index', $calBaseParams);
    $salonCalUrl = route('kpi.content-calendar.index', array_merge($calBaseParams, ['brand' => \App\Support\ContentCalendarBrand::SALON]));
    $ritualsCalUrl = route('kpi.content-calendar.index', array_merge($calBaseParams, ['brand' => \App\Support\ContentCalendarBrand::RITUALS]));

    $kpiHubUrl = route('kpi.hub', array_filter([
        'month' => $selectedMonth,
        'specialist' => ($canManage && $staffIdVal) ? $staffIdVal : null,
    ], fn ($v) => $v !== null && $v !== ''));

    $brandProgress = $monthlyBrandProgress ?? [];
    $salonProg = $brandProgress[\App\Support\ContentCalendarBrand::SALON] ?? [
        'label' => 'Laleen Beauty Salon',
        'subtitle' => 'Doha — Old Airport & Al Wakrah',
        'stories_per_day' => 5,
        'stories_published' => 0,
        'stories_total' => 0,
        'reels_published' => 0,
        'reels_total' => 0,
    ];
    $ritualsProg = $brandProgress[\App\Support\ContentCalendarBrand::RITUALS] ?? [
        'label' => 'Laleen Rituals',
        'subtitle' => 'Pakistan E-Commerce',
        'stories_per_day' => 4,
        'stories_published' => 0,
        'stories_total' => 0,
        'reels_published' => 0,
        'reels_total' => 0,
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
                Manage 30-day Reels and Story schedules for Laleen Beauty Salon and Laleen Rituals.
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
         2. MONTHLY CONTENT CALENDAR HUB CARD (TWO-BRAND LIVE PROGRESS)
         ===================================================================== --}}
    <section aria-label="Content Workspace Modules">
        <div class="sm-ws-card sm-ws-featured">
            <div class="sm-ws-featured-head">
                <div class="d-flex align-items-start gap-3">
                    <div class="sm-ws-icon mb-0 flex-shrink-0">
                        <i class="bx bx-calendar"></i>
                    </div>
                    <div>
                        <h2 class="sm-ws-title">Monthly Content Calendar</h2>
                        <p class="sm-ws-desc">
                            Schedule and track 30-day Story stacks and Reels plans across both brands with automatic PDF sync.
                        </p>
                    </div>
                </div>
                <a href="{{ $calUrl }}" class="sm-btn-primary flex-shrink-0">
                    Open Calendar <i class="bx bx-right-arrow-alt"></i>
                </a>
            </div>

            {{-- Hairline-separated 2-Brand Progress Track (Zero nested boxes) --}}
            <div class="sm-brand-progress-grid">
                <a href="{{ $salonCalUrl }}" class="sm-brand-row">
                    <div>
                        <div class="sm-brand-name">Laleen Beauty Salon</div>
                        <div class="sm-brand-sub">{{ $salonProg['subtitle'] }} &middot; {{ $salonProg['stories_per_day'] }} Stories/day</div>
                    </div>
                    <div class="sm-brand-metrics sm-num">
                        <span>
                            <strong>{{ $salonProg['reels_published'] }}</strong>/{{ $salonProg['reels_total'] }} Reels
                        </span>
                        <span class="sm-brand-dot">&middot;</span>
                        <span>
                            <strong>{{ $salonProg['stories_published'] }}</strong>/{{ $salonProg['stories_total'] }} Stories
                        </span>
                        <i class="bx bx-chevron-right sm-brand-arrow"></i>
                    </div>
                </a>

                <a href="{{ $ritualsCalUrl }}" class="sm-brand-row">
                    <div>
                        <div class="sm-brand-name">Laleen Rituals</div>
                        <div class="sm-brand-sub">{{ $ritualsProg['subtitle'] }} &middot; {{ $ritualsProg['stories_per_day'] }} Stories/day</div>
                    </div>
                    <div class="sm-brand-metrics sm-num">
                        <span>
                            <strong>{{ $ritualsProg['reels_published'] }}</strong>/{{ $ritualsProg['reels_total'] }} Reels
                        </span>
                        <span class="sm-brand-dot">&middot;</span>
                        <span>
                            <strong>{{ $ritualsProg['stories_published'] }}</strong>/{{ $ritualsProg['stories_total'] }} Stories
                        </span>
                        <i class="bx bx-chevron-right sm-brand-arrow"></i>
                    </div>
                </a>
            </div>

            <div class="sm-ws-footer">
                <span class="sm-num">{{ $weeklyCalendar['meta_label'] ?? 'Ready for 30-day scheduling' }}</span>
                <a href="{{ $calUrl }}" class="sm-card-open text-decoration-none">Open Monthly Content Calendar <i class="bx bx-right-arrow-alt"></i></a>
            </div>
        </div>
    </section>

    @include('kpi.social-media.partials._settings-modal', [
        'settingsTitle' => 'Content Targets & Settings',
        'settingsScope' => 'content',
        'settingsReturnTo' => 'content',
        'returnSpecialistId' => $staffIdVal,
        'setting' => $setting,
    ])
</div>

<style>
    .sm-ws-featured {
        cursor: default;
        padding: 28px 30px;
    }
    .sm-ws-featured:hover {
        transform: none;
    }
    .sm-ws-featured-head {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 18px;
    }
    .sm-brand-progress-grid {
        margin-top: 24px;
        border-top: 1px solid rgba(255, 255, 255, 0.06);
    }
    .sm-brand-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 12px;
        padding: 16px 4px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        text-decoration: none;
        color: #f8efe6;
        transition: color 0.16s ease, padding-left 0.16s ease;
    }
    .sm-brand-row:last-child {
        border-bottom: none;
        padding-bottom: 4px;
    }
    .sm-brand-row:hover {
        color: #e5b8a8;
        padding-left: 6px;
    }
    .sm-brand-name {
        font-size: 0.94rem;
        font-weight: 600;
        color: inherit;
    }
    .sm-brand-sub {
        font-size: 0.77rem;
        color: #9c857d;
        margin-top: 2px;
    }
    .sm-brand-metrics {
        display: inline-flex;
        align-items: center;
        gap: 10px;
        font-size: 0.82rem;
        color: #cbb8b0;
    }
    .sm-brand-metrics strong {
        color: #f8efe6;
        font-weight: 600;
    }
    .sm-brand-dot {
        color: rgba(255, 255, 255, 0.25);
    }
    .sm-brand-arrow {
        font-size: 1.05rem;
        color: #d98f83;
    }
    @media (max-width: 767px) {
        .sm-ws-featured {
            padding: 20px;
        }
    }
</style>

@include('kpi.social-media.partials._styles')
@endsection
