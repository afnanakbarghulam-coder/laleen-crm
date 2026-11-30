@extends('layouts.app')
@section('title', 'Ads — Marketing')

@section('content')
<div class="ads-hub-canvas">
    <header class="ads-hub-header">
        <div>
            <a href="{{ route('kpi.marketing.index') }}" class="ads-hub-back">
                <i class="bx bx-left-arrow-alt"></i> Marketing
            </a>
            <h1 class="ads-hub-title">Ads</h1>
            <p class="ads-hub-subtitle">Track paid ad conversions and manage monthly creative batches.</p>
        </div>
    </header>

    <section class="ads-hub-grid" aria-label="Paid Advertising Modules">
        <a href="{{ route('kpi.ads.index') }}" class="kpi-hub-card ads-hub-card">
            <div class="kpi-hub-icon"><i class="bx bx-trending-up"></i></div>
            <h6 class="mb-2">Ads Conversion Report</h6>
            <p class="text-muted small mb-0">Leads-to-booking conversion by category, branch split, and 20% target tracking.</p>
        </a>

        <a href="{{ route('kpi.ads-plan.index') }}" class="kpi-hub-card ads-hub-card">
            <div class="kpi-hub-icon"><i class="bx bx-rocket"></i></div>
            <h6 class="mb-2">Monthly Ads Plan</h6>
            <p class="text-muted small mb-0">Creative pipeline tracking batches through Planning, Testing, and Scaling.</p>
        </a>
    </section>
</div>

<style>
    .ads-hub-canvas {
        max-width: 896px;
        padding: 8px 0 48px;
        color: #f8efe6;
    }
    .ads-hub-header {
        margin-bottom: 28px;
    }
    .ads-hub-back {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        font-size: 0.78rem;
        font-weight: 500;
        color: #9c857d;
        text-decoration: none;
        margin-bottom: 8px;
        transition: color 0.16s ease;
    }
    .ads-hub-back:hover {
        color: #e5b8a8;
    }
    .ads-hub-title {
        font-family: 'Playfair Display', Georgia, serif;
        font-size: 1.9rem;
        font-weight: 600;
        letter-spacing: -0.015em;
        line-height: 1.18;
        color: #f8efe6;
        margin: 0;
    }
    .ads-hub-subtitle {
        font-size: 0.84rem;
        color: #9c857d;
        margin: 6px 0 0;
        line-height: 1.45;
    }
    .ads-hub-grid {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 24px;
        align-items: stretch;
    }
    .ads-hub-card {
        display: flex;
        flex-direction: column;
        height: 100%;
    }
    @media (max-width: 767px) {
        .ads-hub-grid {
            grid-template-columns: 1fr;
            gap: 16px;
        }
    }
</style>
@endsection
