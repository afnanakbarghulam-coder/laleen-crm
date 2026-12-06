@extends('layouts.app')
@section('title', 'Social Media Management · Marketing')

@section('content')
@php
    $pillars = $scorecard['pillars'];
    $pDm = $pillars['dm_management'];
    $pInf = $pillars['influencers'];
    $pInbound = $pillars['inbound_queries'];
    $setting = $scorecard['agent_scorecard']['setting'] ?? $scorecard['setting'];

    $staffOptions = $agents->isNotEmpty() ? $agents : $specialists;
    $staffIdVal = $selectedAgent?->id ?? $selectedSpecialist?->id;
    $cardQuery = $smmBaseQuery ?? $baseQuery;

    $kpiHubUrl = route('kpi.hub', array_filter([
        'month' => $selectedMonth,
        'specialist' => ($canManage && $staffIdVal) ? $staffIdVal : null,
    ], fn ($v) => $v !== null && $v !== ''));

    $dmCount = (int) ($pDm['total_checks'] ?? 0);
    $dmMeta = $dmCount . ' ' . \Illuminate\Support\Str::plural('check', $dmCount) . ' this month';

    $inboundCount = (int) ($pInbound['total_qualified'] ?? 0);
    $inboundPending = (int) ($pInbound['pending_count'] ?? 0);
    $inboundMeta = $inboundPending > 0
        ? (number_format($inboundCount) . ' qualified · ' . number_format($inboundPending) . ' pending')
        : (number_format($inboundCount) . ' qualified ' . \Illuminate\Support\Str::plural('query', $inboundCount));

    $workspaceCards = [
        [
            'icon' => 'bx-group',
            'title' => 'Influencer Collaborations',
            'desc' => 'Manage Doha influencer approvals, branch visits, deliverables, and Drive files.',
            'meta' => 'Old Airport ' . $pInf['old_airport_qualified'] . '/' . max(1, (int) ($pInf['old_airport_target'] ?? 2)) . ' · Al Wakrah ' . $pInf['wakrah_qualified'] . '/' . max(1, (int) ($pInf['wakrah_target'] ?? 2)),
            'url' => route('kpi.social-media.influencers', $cardQuery),
        ],
        [
            'icon' => 'bx-message-rounded-dots',
            'title' => 'DM & Comment Management',
            'desc' => 'Track 15-minute response checks and WhatsApp routing across IG, TikTok, and FB.',
            'meta' => $dmMeta,
            'url' => route('kpi.social-media.dm-management', $cardQuery),
        ],
        [
            'icon' => 'bx-trending-up',
            'title' => 'Qualified Inbound Queries',
            'desc' => 'Auto-synced organic DM handoffs and WhatsApp inquiries from CRM Leads.',
            'meta' => $inboundMeta,
            'url' => route('kpi.social-media.inbound-queries', $cardQuery),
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
            <h1 class="sm-display-title">Social Media Management</h1>
            <p class="sm-subtitle">
                Manage influencer collaborations, DM &amp; comment checks, and qualified inbound queries.
            </p>
        </div>

        <div class="sm-header-actions">
            <form method="GET" action="{{ route('marketing.social-media-management.index') }}" class="d-flex align-items-center gap-2 m-0">
                @if ($canManage && $staffOptions->isNotEmpty())
                    <select name="specialist" class="form-select sm-control sm-control-compact" onchange="this.form.submit()" aria-label="Select Social Media Agent">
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
         2. 3 EQUAL-HEIGHT SOCIAL MEDIA MANAGEMENT CARDS (Balanced 3-Column Grid)
         ===================================================================== --}}
    <section class="sm-hub-grid" aria-label="Social Media Management Modules">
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
        'settingsTitle' => 'Social Media Management Settings',
        'settingsScope' => 'social_media_management',
        'settingsReturnTo' => 'social_media_management',
        'returnSpecialistId' => $staffIdVal,
        'setting' => $setting,
    ])
</div>

@include('kpi.social-media.partials._styles')
@endsection
