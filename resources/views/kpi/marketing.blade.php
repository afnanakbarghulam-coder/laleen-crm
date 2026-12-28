@extends('layouts.app')
@section('title', 'Marketing')

@section('content')
    @php
        $viewer = auth()->user();
        $isAdminViewer = $viewer?->isAdmin() ?? false;
        $isEditorOnly = ! $isAdminViewer && ($viewer?->isSocialMediaEditor() ?? false) && ! ($viewer?->isSocialMediaAgent() ?? false);
        $isAgentOnly = ! $isAdminViewer && ($viewer?->isSocialMediaAgent() ?? false) && ! ($viewer?->isSocialMediaEditor() ?? false);
        $isSocialTeam = ! $isAdminViewer && ($viewer?->isSocialMediaTeam() ?? false);

        $showContentCard = !$isAgentOnly;
        $showSmmCard = !$isEditorOnly;
        $showAdsCard = !$isSocialTeam;
    @endphp

    <div class="kpi-header">
        <div>
            <h4>Marketing</h4>
            <p>Manage content production, social media management, and paid advertising campaigns.</p>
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
        @if ($showContentCard)
            <a href="{{ route('kpi.social-media.index') }}" class="kpi-hub-card mkt-pillar-card">
                <div class="kpi-hub-icon"><i class="bx bx-award"></i></div>
                <h6 class="mb-2">Content</h6>
                <p class="text-muted small mb-0">Monthly content calendar for Laleen Beauty Salon and Laleen Rituals.</p>
            </a>
        @endif

        @if ($showSmmCard)
            <a href="{{ route('marketing.social-media-management.index') }}" class="kpi-hub-card mkt-pillar-card">
                <div class="kpi-hub-icon"><i class="bx bx-chat"></i></div>
                <h6 class="mb-2">Social Media Management</h6>
                <p class="text-muted small mb-0">Influencer collaborations, DM &amp; comment checks, and qualified inbound queries.</p>
            </a>
        @endif

        @if ($showAdsCard)
            <a href="{{ route('marketing.ads.index') }}" class="kpi-hub-card mkt-pillar-card">
                <div class="kpi-hub-icon"><i class="bx bx-trending-up"></i></div>
                <h6 class="mb-2">Ads</h6>
                <p class="text-muted small mb-0">Paid ad conversion reports and monthly creative testing plans.</p>
            </a>
        @endif
    </div>

    <style>
        .mkt-pillars-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 24px;
            max-width: 1120px;
            align-items: stretch;
        }
        .mkt-pillar-card {
            display: flex;
            flex-direction: column;
            height: 100%;
        }
        @media (max-width: 991px) {
            .mkt-pillars-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 20px;
            }
        }
        @media (max-width: 767px) {
            .mkt-pillars-grid {
                grid-template-columns: 1fr;
                gap: 16px;
            }
        }
    </style>
@endsection
