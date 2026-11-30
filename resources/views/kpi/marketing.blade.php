@extends('layouts.app')
@section('title', 'Marketing')

@section('content')
    <div class="kpi-header">
        <div>
            <h4>Marketing</h4>
            <p>Manage organic content performance and paid advertising campaigns.</p>
        </div>
        <div class="d-flex gap-2">
            <a href="{{ route('operations.index') }}" class="btn btn-sm btn-outline-secondary">
                <i class="bx bx-arrow-back me-1"></i>Back to Operations
            </a>
            @moduleView('kpis')
                <a href="{{ route('kpi.hub') }}" class="btn btn-sm btn-outline-primary">
                    <i class="bx bx-line-chart me-1"></i>Executive KPIs
                </a>
            @endmoduleView
        </div>
    </div>

    <div class="mkt-pillars-grid">
        <a href="{{ route('kpi.social-media.index') }}" class="kpi-hub-card mkt-pillar-card">
            <div class="kpi-hub-icon"><i class="bx bx-award"></i></div>
            <h6 class="mb-2">Content</h6>
            <p class="text-muted small mb-0">Social media KPIs, weekly content calendar, influencers, and inbound queries.</p>
        </a>

        @unless (auth()->user()?->isSocialMediaTeam())
            <a href="{{ route('marketing.ads.index') }}" class="kpi-hub-card mkt-pillar-card">
                <div class="kpi-hub-icon"><i class="bx bx-trending-up"></i></div>
                <h6 class="mb-2">Ads</h6>
                <p class="text-muted small mb-0">Paid ad conversion reports and monthly creative testing plans.</p>
            </a>
        @endunless
    </div>

    <style>
        .mkt-pillars-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 24px;
            max-width: 896px;
            align-items: stretch;
        }
        .mkt-pillar-card {
            display: flex;
            flex-direction: column;
            height: 100%;
        }
        @media (max-width: 767px) {
            .mkt-pillars-grid {
                grid-template-columns: 1fr;
                gap: 16px;
            }
        }
    </style>
@endsection
