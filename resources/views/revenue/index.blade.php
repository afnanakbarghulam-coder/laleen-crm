@extends('layouts.app')
@section('title', 'Finance')

<style>
    :root {
        --fin-border: rgba(217, 143, 131,0.16);
        --fin-border-strong: rgba(217, 143, 131,0.3);
        --fin-muted: #c9a39a;
        --fin-ink: #e79a91;
        --fin-primary: #d98f83;
        --fin-success: #8ea88a;
        --fin-danger: #a8524a;
        --fin-warning: #c9a66b;
        --fin-info: #8aa6ab;
    }

    .fin-header {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 12px;
        margin-bottom: 18px;
    }

    .fin-header h4 {
        margin-bottom: 2px;
    }

    .fin-header p {
        color: var(--fin-muted);
        margin-bottom: 0;
        font-size: 13.5px;
    }

    /* ---------------- FILTER BAR ---------------- */
    .fin-filter-card {
        background: rgba(36, 30, 28, 0.6);
        backdrop-filter: blur(16px);
        -webkit-backdrop-filter: blur(16px);
        border: 1px solid var(--fin-border);
        border-radius: 16px;
        padding: 14px 18px;
        margin-bottom: 20px;
        box-shadow: 0 1px 2px rgba(16, 24, 40, .04);
    }

    .fin-filter-row {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 10px;
    }

    .fin-preset-group {
        display: inline-flex;
        background: rgba(217, 143, 131,0.08);
        border-radius: 9px;
        padding: 3px;
        flex-wrap: wrap;
    }

    .fin-preset-btn {
        border: none;
        background: transparent;
        padding: 0 12px;
        height: 36px;
        font-size: 12.5px;
        font-weight: 600;
        border-radius: 7px;
        color: #c9a39a;
        transition: all .15s ease;
        white-space: nowrap;
    }

    .fin-preset-btn.active {
        background: #241e1c;
        color: var(--fin-ink);
        box-shadow: 0 1px 3px rgba(16, 24, 40, .12);
    }

    .fin-filter-divider {
        width: 1px;
        align-self: stretch;
        min-height: 26px;
        background: var(--fin-border);
        margin: 0 2px;
    }

    .fin-date-input, .fin-branch-select {
        height: 36px;
        border: 1px solid var(--fin-border-strong);
        border-radius: 9px;
        padding: 0 10px;
        font-size: 13px;
        font-weight: 600;
        color: var(--fin-ink);
        background-color: #241e1c;
    }

    .fin-date-input:focus, .fin-branch-select:focus {
        outline: none;
        border-color: var(--fin-primary);
        box-shadow: 0 0 0 3px rgba(217, 143, 131, .15);
    }

    .fin-apply-btn {
        height: 36px;
        border-radius: 9px;
        font-weight: 700;
        font-size: 13px;
        padding: 0 16px;
    }

    /* ---------------- KPI CARDS ---------------- */
    .fin-kpi-card {
        background: rgba(36, 30, 28, 0.6);
        backdrop-filter: blur(16px);
        -webkit-backdrop-filter: blur(16px);
        border: 1px solid var(--fin-border);
        border-radius: 16px;
        padding: 18px 20px;
        height: 100%;
        transition: all .2s ease;
    }

    .fin-kpi-card:hover {
        box-shadow: 0 8px 24px rgba(16, 24, 40, .08);
        transform: translateY(-2px);
    }

    .fin-kpi-top {
        display: flex;
        align-items: center;
        justify-content: space-between;
        margin-bottom: 10px;
    }

    .fin-kpi-label {
        font-size: 12px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: .03em;
        color: var(--fin-muted);
    }

    .fin-kpi-icon {
        width: 38px;
        height: 38px;
        border-radius: 10px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 18px;
        flex-shrink: 0;
    }

    .fin-kpi-value {
        font-size: 26px;
        font-weight: 700;
        color: var(--fin-ink);
        letter-spacing: -.01em;
        line-height: 1.2;
    }

    .fin-kpi-sub {
        display: flex;
        gap: 14px;
        margin-top: 10px;
        font-size: 12.5px;
        color: var(--fin-muted);
    }

    .fin-kpi-sub b {
        color: var(--fin-ink);
        font-weight: 700;
    }

    /* ---------------- CHART CARDS ---------------- */
    .fin-chart-card {
        background: rgba(36, 30, 28, 0.6);
        backdrop-filter: blur(16px);
        -webkit-backdrop-filter: blur(16px);
        border: 1px solid var(--fin-border);
        border-radius: 16px;
        padding: 18px 20px;
        height: 100%;
    }

    .fin-chart-card h6 {
        font-weight: 700;
        margin-bottom: 2px;
    }

    .fin-chart-card .fin-chart-sub {
        font-size: 12.5px;
        color: var(--fin-muted);
        margin-bottom: 10px;
    }

    /* ---------------- BRANCH TABLE ---------------- */
    .fin-branch-table th {
        font-size: 11px;
        text-transform: uppercase;
        letter-spacing: .03em;
        color: var(--fin-muted);
        font-weight: 700;
        border-top: none;
    }

    .fin-branch-table td {
        font-size: 13.5px;
        vertical-align: middle;
    }

    /* ---------------- SECTION CARDS / TABLES ---------------- */
    .fin-section-card {
        background: rgba(36, 30, 28, 0.6);
        backdrop-filter: blur(16px);
        -webkit-backdrop-filter: blur(16px);
        border: 1px solid var(--fin-border);
        border-radius: 16px;
        overflow: hidden;
        margin-bottom: 20px;
    }

    .fin-section-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        padding: 16px 20px;
        border-bottom: 1px solid var(--fin-border);
    }

    .fin-section-head h6 {
        margin-bottom: 0;
        font-weight: 700;
    }

    .fin-table {
        margin-bottom: 0;
    }

    .fin-table thead th {
        font-size: 11px;
        text-transform: uppercase;
        letter-spacing: .03em;
        color: var(--fin-muted);
        font-weight: 700;
        border-top: none;
        background: rgba(217, 143, 131,0.05);
        white-space: nowrap;
    }

    .fin-table tbody td {
        font-size: 13.5px;
        vertical-align: middle;
    }

    .fin-item-chip {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        font-size: 11.5px;
        font-weight: 600;
        padding: 2px 8px;
        border-radius: 999px;
        margin: 1px 2px 1px 0;
        white-space: nowrap;
    }

    .fin-item-chip.service {
        background: rgba(217, 143, 131, .1);
        color: var(--fin-primary);
    }

    .fin-item-chip.product {
        background: rgba(138,166,171, .1);
        color: #8aa6ab;
    }

    .fin-item-chip.package {
        background: rgba(201,166,107, .12);
        color: #c9a66b;
    }

    .fin-pay-chip {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        font-size: 11.5px;
        font-weight: 600;
        padding: 2px 8px;
        border-radius: 999px;
        margin: 1px 2px 1px 0;
        white-space: nowrap;
        background: rgba(217, 143, 131,0.08);
        color: #cbb8b0;
    }

    .fin-category-badge {
        display: inline-block;
        font-size: 11.5px;
        font-weight: 600;
        padding: 3px 10px;
        border-radius: 999px;
        background: rgba(168,82,74, .08);
        color: #c9a66b;
    }

    /* ---------------- TABS ---------------- */
    .fin-tabs-bar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 12px;
        margin-bottom: 20px;
    }

    .fin-tabs-nav {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        background: rgba(36, 30, 28, 0.6);
        backdrop-filter: blur(16px);
        -webkit-backdrop-filter: blur(16px);
        border: 1px solid var(--fin-border);
        border-radius: 12px;
        padding: 5px;
        flex-wrap: wrap;
    }

    .fin-tab-btn {
        border: none;
        background: transparent;
        color: var(--fin-muted);
        font-size: 13.5px;
        font-weight: 700;
        padding: 8px 18px;
        border-radius: 8px;
        transition: all .15s ease;
        display: inline-flex;
        align-items: center;
        gap: 6px;
    }

    .fin-tab-btn:hover {
        color: var(--fin-ink);
        background: rgba(217, 143, 131, 0.08);
    }

    .fin-tab-btn.active {
        background: var(--fin-primary);
        color: #1b1513;
        box-shadow: 0 2px 8px rgba(217, 143, 131, 0.25);
    }

    /* Phase 3: Mobile-Only Finance KPI Grid & Transaction Card Lists (< 768px — Desktop untouched) */
    .fin-mobile-cards {
        display: none;
    }

    @media (max-width: 767.98px) {
        .fin-header {
            gap: 10px;
            margin-bottom: 14px;
        }
        .fin-header > div:last-child {
            width: 100%;
        }
        .fin-header .fin-apply-btn {
            width: 100%;
            min-height: 42px;
            height: 42px;
            justify-content: center;
        }
        .fin-filter-card {
            padding: 12px;
            border-radius: 14px;
            margin-bottom: 14px;
        }
        .fin-filter-row {
            gap: 8px;
        }
        .fin-preset-group {
            display: flex;
            width: 100%;
            max-width: 100%;
            min-width: 0;
            flex-wrap: nowrap;
            overflow-x: auto;
            overflow-y: hidden;
            -webkit-overflow-scrolling: touch;
            touch-action: pan-x;
            scrollbar-width: none;
            padding-right: 1rem;
        }
        .fin-preset-group::-webkit-scrollbar {
            display: none;
        }
        .fin-preset-btn {
            flex: 0 0 auto;
            white-space: nowrap;
            min-height: 36px;
        }
        .fin-filter-divider {
            display: none !important;
        }
        .fin-date-input {
            flex: 1 1 calc(50% - 14px);
            min-width: 0;
            height: 42px;
            font-size: 16px !important;
        }
        .fin-branch-select,
        #staff-filter-wrapper {
            width: 100%;
            flex: 1 1 100%;
        }
        .fin-branch-select {
            height: 42px;
            font-size: 16px !important;
        }
        .fin-filter-row .fin-apply-btn {
            flex: 1 1 auto;
            min-height: 42px;
            height: 42px;
            justify-content: center;
        }
        .fin-tabs-bar {
            gap: 8px;
            margin-bottom: 14px;
        }
        .fin-tabs-nav {
            width: 100%;
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 4px;
        }
        .fin-tab-btn {
            justify-content: center;
            min-height: 40px;
            padding: 7px 6px;
            font-size: 12px;
            white-space: nowrap;
        }

        /* 2-Column Compact Finance KPI Scorecards */
        .fin-kpi-row {
            --bs-gutter-x: 10px;
            --bs-gutter-y: 10px;
        }
        .fin-kpi-row > [class*="col-"] {
            flex: 0 0 50%;
            max-width: 50%;
        }
        .fin-kpi-card {
            padding: 13px 12px;
            border-radius: 14px;
        }
        .fin-kpi-top {
            margin-bottom: 7px;
            gap: 6px;
        }
        .fin-kpi-label {
            font-size: 10.5px;
            line-height: 1.25;
        }
        .fin-kpi-icon {
            width: 30px;
            height: 30px;
            font-size: 15px;
            border-radius: 8px;
        }
        .fin-kpi-value {
            font-size: 17.5px;
            line-height: 1.2;
            word-break: break-word;
        }
        .fin-kpi-value small {
            font-size: 11px !important;
        }
        .fin-kpi-sub {
            flex-direction: column;
            gap: 3px;
            margin-top: 8px;
            font-size: 11px;
            line-height: 1.3;
        }

        #finPaymentSplitsBar {
            padding: 12px !important;
        }
        #finPaymentSplitsBar .fin-pay-chip {
            width: 100%;
            justify-content: space-between;
            padding: 6px 12px !important;
        }
        .fin-chart-card {
            padding: 14px 12px;
            border-radius: 14px;
            overflow: hidden;
        }
        .fin-section-head {
            padding: 13px 14px;
        }
        .fin-section-head .fin-apply-btn {
            width: 100%;
            min-height: 42px;
            height: 42px;
            justify-content: center;
        }

        .fin-desktop-table-wrap {
            display: none !important;
        }
        .fin-mobile-cards {
            display: flex;
            flex-direction: column;
            gap: 10px;
            padding: 12px;
        }
        .fin-mcard {
            background: linear-gradient(180deg, rgba(34, 22, 27, 0.92) 0%, rgba(21, 14, 18, 0.96) 100%);
            border: 1px solid rgba(229, 184, 168, 0.14);
            border-radius: 14px;
            padding: 13px 14px;
            display: flex;
            flex-direction: column;
            gap: 8px;
        }
        .fin-mcard-top {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 8px;
        }
        .fin-mcard-title {
            font-size: 0.92rem;
            font-weight: 700;
            color: #f8efe6;
            line-height: 1.25;
            word-break: break-word;
        }
        .fin-mcard-date {
            font-size: 0.74rem;
            color: #b8a29a;
            margin-top: 2px;
        }
        .fin-mcard-amount {
            font-size: 0.96rem;
            font-weight: 800;
            font-variant-numeric: tabular-nums;
            white-space: nowrap;
            flex-shrink: 0;
        }
        .fin-mcard-amount.is-revenue { color: #6ee7b7; }
        .fin-mcard-amount.is-expense { color: #fda4af; }
        .fin-mcard-meta {
            display: flex;
            flex-wrap: wrap;
            gap: 5px 10px;
            font-size: 0.76rem;
            color: #b8a29a;
        }
        .fin-mcard-meta strong {
            color: #f2e6e2;
            font-weight: 600;
        }
        .fin-mcard-chips {
            display: flex;
            flex-wrap: wrap;
            gap: 4px;
        }
        .fin-mcard-footer {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            padding-top: 8px;
            border-top: 1px solid rgba(255, 255, 255, 0.06);
        }
        .fin-mcard-total-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 11px 14px;
            border-radius: 12px;
            background: rgba(217, 143, 131, 0.10);
            border: 1px solid rgba(217, 143, 131, 0.24);
            font-size: 0.85rem;
            font-weight: 700;
            color: #f8efe6;
        }
        #addExpenseModal .modal-body {
            max-height: 75vh;
            overflow-y: auto;
        }
        #addExpenseModal .form-control,
        #addExpenseModal .form-select {
            font-size: 16px !important;
        }
    }
</style>

@section('content')

    @php
        $isBlindManagerOnly = (bool) ($isBlindManagerOnly ?? false);
        $hideBlindPaymentTotals = (bool) ($hideBlindPaymentTotals ?? false);
        $rawTab = request('tab', $isBlindManagerOnly ? 'sales-ledger' : 'overview');
        if ($rawTab === 'sales') {
            $rawTab = 'sales-ledger';
        }
        $activeTab = $isBlindManagerOnly
            ? 'sales-ledger'
            : (in_array($rawTab, ['overview', 'sales-ledger', 'expenses'], true) ? $rawTab : 'overview');
        $activeBranchLabel = $branch ? ($branches[$branch] ?? ($branch === 'general' ? 'General / Shared' : $branch)) : 'All Branches';
        $activeStaffName = $staffId ? $staffList->firstWhere('id', $staffId)?->name : null;
        $cashTotal = (float) ($paymentTotals['cash'] ?? 0);
        $cardTotal = (float) ($paymentTotals['card'] ?? 0);
        $onlineTransferTotal = (float) ($paymentTotals['online_transfer'] ?? 0);
    @endphp

    <div class="fin-header">
        <div>
            <h4>{{ $isBlindManagerOnly ? 'Branch Sales Ledger & EOD Close' : 'Finance' }}</h4>
            <p>{{ $isBlindManagerOnly ? 'Submit your daily End-of-Day cash & POS Z-Report close and inspect branch transactions.' : 'Live profit & loss, revenue trends and expense tracking across your branches.' }}</p>
            @if ($branch || $staffId)
                <div class="mt-1">
                    @if ($branch)
                        <span class="fin-pay-chip">Branch: {{ $activeBranchLabel }}</span>
                    @endif
                    @if ($staffId && !$isBlindManagerOnly)
                        <span class="fin-pay-chip {{ $activeTab === 'sales-ledger' ? '' : 'd-none' }}" id="finHeaderStaffChip">Staff: {{ $activeStaffName }}</span>
                    @endif
                </div>
            @endif
        </div>
        @if (!$isBlindManagerOnly)
            <div class="d-flex align-items-center gap-2">
                <button type="button" class="btn btn-outline-secondary fin-apply-btn d-inline-flex align-items-center"
                    data-bs-toggle="collapse" data-bs-target="#finFilterCollapse" aria-expanded="false" aria-controls="finFilterCollapse">
                    <i class="bx bx-filter-alt me-1"></i> Filters
                </button>
            </div>
        @endif
    </div>

    @if (!$isBlindManagerOnly)
    <!-- COLLAPSIBLE FILTER BAR -->
    <div class="collapse" id="finFilterCollapse">
        <div class="fin-filter-card">
            <form method="GET" action="{{ route('appointments.revenue.index') }}" id="finFilterForm">
                <input type="hidden" name="tab" id="finActiveTab" value="{{ $activeTab }}">
                <div class="fin-filter-row">
                    <div class="fin-preset-group" id="finPresetGroup">
                        <button type="button" class="fin-preset-btn" data-preset="today">Today</button>
                        <button type="button" class="fin-preset-btn" data-preset="yesterday">Yesterday</button>
                        <button type="button" class="fin-preset-btn" data-preset="this_week">This Week</button>
                        <button type="button" class="fin-preset-btn" data-preset="this_month">This Month</button>
                        <button type="button" class="fin-preset-btn" data-preset="last_month">Last Month</button>
                    </div>

                    <div class="fin-filter-divider"></div>

                    <input type="date" name="from" id="finFrom" class="fin-date-input" value="{{ $from->format('Y-m-d') }}">
                    <span class="text-muted small">to</span>
                    <input type="date" name="to" id="finTo" class="fin-date-input" value="{{ $to->format('Y-m-d') }}">

                    <div class="fin-filter-divider"></div>

                    <select name="branch" class="fin-branch-select">
                        <option value="">All Branches</option>
                        @foreach ($branches as $key => $label)
                            <option value="{{ $key }}" {{ $branch === $key ? 'selected' : '' }}>{{ $label }}</option>
                        @endforeach
                    </select>

                    <div id="staff-filter-wrapper" class="{{ $activeTab === 'sales-ledger' ? '' : 'd-none' }}">
                        <select name="staff_id" class="fin-branch-select">
                            <option value="">All Staff</option>
                            @foreach ($staffList as $staffMember)
                                <option value="{{ $staffMember->id }}" {{ $staffId === $staffMember->id ? 'selected' : '' }}>{{ $staffMember->name }}</option>
                            @endforeach
                        </select>
                    </div>

                    <button type="submit" class="btn btn-primary fin-apply-btn">Apply</button>
                    @if ($branch || $staffId || request()->hasAny(['from', 'to']))
                        <a href="{{ route('appointments.revenue.index') }}" class="btn btn-outline-secondary fin-apply-btn d-inline-flex align-items-center">Reset</a>
                    @endif
                </div>
            </form>
        </div>
    </div>

    <!-- TAB NAVIGATION & ACTIVE FILTER SUMMARY -->
    <div class="fin-tabs-bar">
        <div class="fin-tabs-nav" role="tablist">
            <button type="button" class="fin-tab-btn {{ $activeTab === 'overview' ? 'active' : '' }}" data-tab="overview">
                <i class="bx bx-bar-chart-alt-2"></i> Overview
            </button>
            <button type="button" class="fin-tab-btn {{ $activeTab === 'sales-ledger' ? 'active' : '' }}" data-tab="sales-ledger">
                <i class="bx bx-list-ul"></i> Sales Ledger
            </button>
            <button type="button" class="fin-tab-btn {{ $activeTab === 'expenses' ? 'active' : '' }}" data-tab="expenses">
                <i class="bx bx-wallet"></i> Expenses
            </button>
        </div>
        <span class="text-muted small" id="finShowingSummary"
            data-base-summary="Showing: {{ $from->format('d/m/Y') }} - {{ $to->format('d/m/Y') }} | {{ $activeBranchLabel }}"
            data-staff-name="{{ $activeStaffName ?? '' }}">
            Showing: {{ $from->format('d/m/Y') }} - {{ $to->format('d/m/Y') }} | {{ $activeBranchLabel }}{{ ($activeTab === 'sales-ledger' && $activeStaffName) ? ' | ' . $activeStaffName : '' }}
        </span>
    </div>
    @endif

    @if (!$isBlindManagerOnly)
    <!-- TAB 1: OVERVIEW -->
    <div id="fin-tab-overview" class="fin-tab-pane {{ $activeTab === 'overview' ? '' : 'd-none' }}">
    <!-- KPI CARDS -->
    <div class="row g-3 mb-3 fin-kpi-row">
        <div class="col-md-6 col-xl-3">
            <div class="fin-kpi-card">
                <div class="fin-kpi-top">
                    <span class="fin-kpi-label">Gross Sales</span>
                    <span class="fin-kpi-icon" style="background:rgba(217, 143, 131,.1); color:var(--fin-primary);">
                        <i class="bx bx-trending-up"></i>
                    </span>
                </div>
                <div class="fin-kpi-value">{{ number_format($grossSales, 2) }} <small class="fs-6 fw-semibold text-muted">QAR</small></div>
                <div class="fin-kpi-sub flex-wrap">
                    <span>Services <b>{{ number_format($grossServices, 2) }}</b></span>
                    <span>Products <b>{{ number_format($grossProducts, 2) }}</b></span>
                    <span>Packages <b>{{ number_format($grossPackages ?? 0, 2) }}</b></span>
                </div>
            </div>
        </div>

        <div class="col-md-6 col-xl-3">
            <div class="fin-kpi-card">
                <div class="fin-kpi-top">
                    <span class="fin-kpi-label">Total Expenses</span>
                    <span class="fin-kpi-icon" style="background:rgba(168,82,74,.1); color:var(--fin-danger);">
                        <i class="bx bx-receipt"></i>
                    </span>
                </div>
                <div class="fin-kpi-value">{{ number_format($totalExpenses, 2) }} <small class="fs-6 fw-semibold text-muted">QAR</small></div>
                <div class="fin-kpi-sub">
                    <span>{{ $expenses->count() }} recorded {{ Str::plural('expense', $expenses->count()) }}</span>
                </div>
            </div>
        </div>

        <div class="col-md-6 col-xl-3">
            <div class="fin-kpi-card">
                <div class="fin-kpi-top">
                    <span class="fin-kpi-label">Net Profit</span>
                    <span class="fin-kpi-icon" style="background:rgba(142,168,138,.12); color:#7fa876;">
                        <i class="bx bx-line-chart"></i>
                    </span>
                </div>
                <div class="fin-kpi-value" style="color: {{ $netProfit >= 0 ? '#7fa876' : 'var(--fin-danger)' }};">
                    {{ number_format($netProfit, 2) }} <small class="fs-6 fw-semibold text-muted">QAR</small>
                </div>
                <div class="fin-kpi-sub">
                    <span>Gross Sales &minus; Expenses</span>
                </div>
            </div>
        </div>

        <div class="col-md-6 col-xl-3">
            <div class="fin-kpi-card">
                <div class="fin-kpi-top">
                    <span class="fin-kpi-label">Profit Margin</span>
                    <span class="fin-kpi-icon" style="background:rgba(138,166,171,.1); color:#8aa6ab;">
                        <i class="bx bx-pie-chart-alt-2"></i>
                    </span>
                </div>
                <div class="fin-kpi-value">{{ number_format($profitMargin, 1) }}%</div>
                <div class="fin-kpi-sub">
                    <span>Discounts given <b>{{ number_format($totalDiscounts, 2) }}</b></span>
                    <span>Tips <b>{{ number_format($totalTips, 2) }}</b></span>
                </div>
            </div>
        </div>
    </div>

    <!-- PAYMENT METHOD SPLITS SUMMARY BAR -->
    <div class="fin-filter-card py-2 px-3 mb-3 d-flex align-items-center justify-content-between flex-wrap gap-2" id="finPaymentSplitsBar">
        <div class="d-flex align-items-center gap-2">
            <span class="fin-kpi-label mb-0"><i class="bx bx-credit-card-front me-1"></i> Collected by Payment Method</span>
            <span class="text-muted small">(Includes Tips)</span>
        </div>
        <div class="d-flex align-items-center flex-wrap gap-2">
            <span class="fin-pay-chip px-3 py-1">
                <i class="bx bx-money" style="color:#8ea88a;"></i>
                Cash: <b class="ms-1 text-white">{{ number_format($cashTotal, 2) }} QAR</b>
            </span>
            <span class="fin-pay-chip px-3 py-1">
                <i class="bx bx-credit-card" style="color:#d98f83;"></i>
                Card: <b class="ms-1 text-white">{{ number_format($cardTotal, 2) }} QAR</b>
            </span>
            <span class="fin-pay-chip px-3 py-1">
                <i class="bx bx-transfer" style="color:#8aa6ab;"></i>
                Online Transfer: <b class="ms-1 text-white">{{ number_format($onlineTransferTotal, 2) }} QAR</b>
            </span>
        </div>
    </div>

    <!-- CHARTS ROW 1 -->
    <div class="row g-3 mb-3">
        <div class="col-xl-8">
            <div class="fin-chart-card">
                <h6>Revenue vs Expense Trend</h6>
                <div class="fin-chart-sub">{{ $from->format('d M Y') }} &ndash; {{ $to->format('d M Y') }}</div>
                <div id="finTrendChart"></div>
            </div>
        </div>
        <div class="col-xl-4">
            <div class="fin-chart-card">
                <h6>Revenue Breakdown</h6>
                <div class="fin-chart-sub">Services, Retail Products &amp; Packages</div>
                <div id="finDonutChart"></div>
            </div>
        </div>
    </div>

    <!-- CHARTS ROW 2: BRANCH COMPARISON -->
    <div class="row g-3 mb-3">
        <div class="col-12">
            <div class="fin-chart-card">
                <h6>Branch Performance</h6>
                <div class="fin-chart-sub">Gross sales vs. expenses by branch &middot; {{ $from->format('d M Y') }} &ndash; {{ $to->format('d M Y') }}</div>
                <div class="row g-4 align-items-center">
                    <div class="col-lg-8">
                        <div id="finBranchChart"></div>
                    </div>
                    <div class="col-lg-4">
                        <div class="table-responsive">
                            <table class="table fin-branch-table">
                                <thead>
                                    <tr>
                                        <th>Branch</th>
                                        <th class="text-end">Sales</th>
                                        <th class="text-end">Profit</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($branchBreakdown as $row)
                                        <tr>
                                            <td class="fw-semibold">{{ $row['label'] }}</td>
                                            <td class="text-end">{{ number_format($row['sales'], 0) }}</td>
                                            <td class="text-end fw-semibold" style="color: {{ $row['profit'] >= 0 ? '#7fa876' : 'var(--fin-danger)' }};">
                                                {{ number_format($row['profit'], 0) }}
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    </div>
    <!-- /TAB 1: OVERVIEW -->
    @endif

    <!-- TAB 2: SALES LEDGER -->
    <div id="fin-tab-sales-ledger" class="fin-tab-pane {{ $activeTab === 'sales-ledger' ? '' : 'd-none' }}">
    @if ($isAdminViewer || $isSalonManagerViewer)
        @include('revenue.partials.eod-close')
    @endif

    <!-- DAILY SALES LEDGER -->
    <div class="fin-section-card">
        <div class="fin-section-head flex-wrap gap-2">
            <div>
                <h6><i class="bx bx-list-ul me-1"></i> Daily Sales Ledger</h6>
                <span class="text-muted small">{{ $sales->count() }} {{ Str::plural('transaction', $sales->count()) }}</span>
            </div>
            <div class="d-flex align-items-center flex-wrap gap-2">
                @if ($hideBlindPaymentTotals)
                    <span class="fin-pay-chip"><i class="bx bx-lock-alt"></i> Payment totals hidden until End-of-Day Close is submitted</span>
                @else
                    <span class="fin-pay-chip"><i class="bx bx-money"></i> Cash: {{ number_format($cashTotal, 2) }} QAR</span>
                    <span class="fin-pay-chip"><i class="bx bx-credit-card"></i> Card: {{ number_format($cardTotal, 2) }} QAR</span>
                    <span class="fin-pay-chip"><i class="bx bx-transfer"></i> Online Transfer: {{ number_format($onlineTransferTotal, 2) }} QAR</span>
                @endif
            </div>
        </div>
        <div class="table-responsive fin-desktop-table-wrap">
            <table class="table fin-table">
                <thead>
                    <tr>
                        <th>Time</th>
                        <th>Client</th>
                        <th>Staff</th>
                        <th>Branch</th>
                        <th>Items Sold</th>
                        <th>Payment</th>
                        <th class="text-end">Total (QAR)</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($sales as $sale)
                        @php
                            $maskRowForBlindEod = $hideBlindPaymentTotals
                                && $sale->created_at
                                && $sale->created_at->timezone('Asia/Qatar')->toDateString() === $eodDate;
                        @endphp
                        <tr>
                            <td class="text-nowrap">{{ $sale->created_at->format('d M, h:i A') }}</td>
                            <td>{{ $sale->customer->name ?? $sale->appointment?->customer_name ?? 'Walk-in' }}</td>
                            <td>{{ $sale->staff->name ?? '—' }}</td>
                            <td>{{ $branches[$sale->branch] ?? ucwords(str_replace('_', ' ', $sale->branch ?? '')) }}</td>
                            <td>
                                @foreach ($sale->items as $item)
                                    <span class="fin-item-chip {{ $item->type }}">
                                        <i class="bx {{ $item->type === 'service' ? 'bx-cut' : 'bx-package' }}"></i>
                                        {{ $item->name }}{{ $item->type === 'product' && $item->quantity > 1 ? ' × ' . $item->quantity : '' }}
                                    </span>
                                @endforeach
                            </td>
                            <td>
                                @if ($maskRowForBlindEod)
                                    <span class="fin-pay-chip"><i class="bx bx-hide"></i> Hidden until EOD Close</span>
                                @else
                                    @foreach ($sale->payments as $payment)
                                        <span class="fin-pay-chip">
                                            <i class="bx {{ $payment->method === 'cash' ? 'bx-money' : ($payment->method === 'card' ? 'bx-credit-card' : 'bx-transfer') }}"></i>
                                            {{ ucfirst(str_replace('_', ' ', $payment->method)) }}: {{ number_format($payment->amount, 2) }}
                                        </span>
                                    @endforeach
                                @endif
                            </td>
                            @php
                                $ledgerRowTotal = ($staffId && isset($staffSaleFigures[$sale->id]))
                                    ? (float) $staffSaleFigures[$sale->id]['net']
                                    : (float) $sale->total_amount;
                            @endphp
                            <td class="text-end fw-semibold">{{ $maskRowForBlindEod ? '—' : number_format($ledgerRowTotal, 2) }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="text-center text-muted py-4">No sales recorded for this period.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{-- Phase 3: Mobile-Only Sales Ledger Cards (< 768px — Desktop >= 768px untouched) --}}
        <div class="fin-mobile-cards" id="financeSalesMobileList" aria-label="Sales ledger mobile list">
            @forelse ($sales as $sale)
                @php
                    $mMaskSale = $hideBlindPaymentTotals
                        && $sale->created_at
                        && $sale->created_at->timezone('Asia/Qatar')->toDateString() === $eodDate;
                    $mSaleTotal = ($staffId && isset($staffSaleFigures[$sale->id]))
                        ? (float) $staffSaleFigures[$sale->id]['net']
                        : (float) $sale->total_amount;
                    $mSaleBranch = $branches[$sale->branch] ?? ucwords(str_replace('_', ' ', $sale->branch ?? ''));
                @endphp
                <article class="fin-mcard">
                    <div class="fin-mcard-top">
                        <div style="min-width: 0;">
                            <div class="fin-mcard-title">{{ $sale->customer->name ?? $sale->appointment?->customer_name ?? 'Walk-in' }}</div>
                            <div class="fin-mcard-date">{{ $sale->created_at->format('d M Y, h:i A') }}</div>
                        </div>
                        <div class="fin-mcard-amount is-revenue">
                            {{ $mMaskSale ? '—' : '+' . number_format($mSaleTotal, 2) . ' QAR' }}
                        </div>
                    </div>

                    <div class="fin-mcard-meta">
                        <span>Branch: <strong>{{ $mSaleBranch ?: '—' }}</strong></span>
                        <span>Staff: <strong>{{ $sale->staff->name ?? '—' }}</strong></span>
                    </div>

                    @if ($sale->items->isNotEmpty())
                        <div class="fin-mcard-chips">
                            @foreach ($sale->items as $item)
                                <span class="fin-item-chip {{ $item->type }}">
                                    <i class="bx {{ $item->type === 'service' ? 'bx-cut' : 'bx-package' }}"></i>
                                    {{ $item->name }}{{ $item->type === 'product' && $item->quantity > 1 ? ' × ' . $item->quantity : '' }}
                                </span>
                            @endforeach
                        </div>
                    @endif

                    <div class="fin-mcard-chips">
                        @if ($mMaskSale)
                            <span class="fin-pay-chip"><i class="bx bx-hide"></i> Hidden until EOD Close</span>
                        @else
                            @foreach ($sale->payments as $payment)
                                <span class="fin-pay-chip">
                                    <i class="bx {{ $payment->method === 'cash' ? 'bx-money' : ($payment->method === 'card' ? 'bx-credit-card' : 'bx-transfer') }}"></i>
                                    {{ ucfirst(str_replace('_', ' ', $payment->method)) }}: {{ number_format($payment->amount, 2) }}
                                </span>
                            @endforeach
                        @endif
                    </div>
                </article>
            @empty
                <div class="text-center text-muted py-4">No sales recorded for this period.</div>
            @endforelse
        </div>
    </div>
    </div>
    <!-- /TAB 2: SALES LEDGER -->

    @if (!$isBlindManagerOnly)
    <!-- TAB 3: EXPENSES -->
    <div id="fin-tab-expenses" class="fin-tab-pane {{ $activeTab === 'expenses' ? '' : 'd-none' }}">
    <!-- EXPENSE TRACKER -->
    <div class="fin-section-card">
        <div class="fin-section-head flex-wrap gap-2">
            <div>
                <h6><i class="bx bx-wallet me-1"></i> Expense Tracker</h6>
                <span class="text-muted small">{{ $expenses->count() }} {{ Str::plural('expense', $expenses->count()) }} &middot; Total: {{ number_format($totalExpenses, 2) }} QAR</span>
            </div>
            @moduleEdit('finance')
                <button type="button" class="btn btn-primary fin-apply-btn d-inline-flex align-items-center" data-bs-toggle="modal" data-bs-target="#addExpenseModal">
                    <i class="bx bx-plus me-1"></i> Add Expense
                </button>
            @endmoduleEdit
        </div>
        <div class="table-responsive fin-desktop-table-wrap">
            <table class="table fin-table">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Branch</th>
                        <th>Category</th>
                        <th>Description</th>
                        <th>Added By</th>
                        <th class="text-end">Amount (QAR)</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($expenses as $expense)
                        <tr>
                            <td class="text-nowrap">{{ $expense->expense_date->format('d M Y') }}</td>
                            <td>{{ $expense->branch ? ($branches[$expense->branch] ?? $expense->branch) : 'General' }}</td>
                            <td><span class="fin-category-badge">{{ $expense->category }}</span></td>
                            <td>{{ $expense->description ?? '—' }}</td>
                            <td>{{ $expense->creator->name ?? '—' }}</td>
                            <td class="text-end fw-semibold">{{ number_format($expense->amount, 2) }}</td>
                            <td class="text-end">
                                @moduleEdit('finance')
                                    <form action="{{ route('expenses.destroy', $expense->id) }}" method="POST" class="d-inline" onsubmit="return confirm('Delete this expense?')">
                                        @csrf @method('DELETE')
                                        <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete">
                                            <i class="bx bx-trash"></i>
                                        </button>
                                    </form>
                                @else
                                    <span class="text-muted small">—</span>
                                @endmoduleEdit
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="text-center text-muted py-4">No expenses recorded for this period.</td>
                        </tr>
                    @endforelse
                </tbody>
                @if ($expenses->count())
                    <tfoot>
                        <tr>
                            <td colspan="5" class="text-end fw-semibold">Total Expenses</td>
                            <td class="text-end fw-bold">{{ number_format($totalExpenses, 2) }}</td>
                            <td></td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>

        {{-- Phase 3: Mobile-Only Expense Tracker Cards (< 768px — Desktop >= 768px untouched) --}}
        <div class="fin-mobile-cards" id="financeExpensesMobileList" aria-label="Expenses mobile list">
            @forelse ($expenses as $expense)
                @php
                    $mExpBranch = $expense->branch ? ($branches[$expense->branch] ?? $expense->branch) : 'General';
                @endphp
                <article class="fin-mcard">
                    <div class="fin-mcard-top">
                        <div style="min-width: 0;">
                            <div class="mb-1"><span class="fin-category-badge">{{ $expense->category }}</span></div>
                            <div class="fin-mcard-date">{{ $expense->expense_date->format('d M Y') }}</div>
                        </div>
                        <div class="fin-mcard-amount is-expense">
                            &minus;{{ number_format($expense->amount, 2) }} QAR
                        </div>
                    </div>

                    @if (!empty($expense->description))
                        <div style="font-size: 0.82rem; color: #f2e6e2; line-height: 1.45; word-break: break-word;">
                            {{ $expense->description }}
                        </div>
                    @endif

                    <div class="fin-mcard-footer">
                        <div class="fin-mcard-meta">
                            <span>Branch: <strong>{{ $mExpBranch }}</strong></span>
                            <span>By: <strong>{{ $expense->creator->name ?? '—' }}</strong></span>
                        </div>
                        @moduleEdit('finance')
                            <form action="{{ route('expenses.destroy', $expense->id) }}" method="POST" class="m-0" onsubmit="return confirm('Delete this expense?')">
                                @csrf @method('DELETE')
                                <button type="submit" class="btn btn-sm btn-outline-danger" style="min-height: 36px; min-width: 36px;" title="Delete" aria-label="Delete expense">
                                    <i class="bx bx-trash"></i>
                                </button>
                            </form>
                        @endmoduleEdit
                    </div>
                </article>
            @empty
                <div class="text-center text-muted py-4">No expenses recorded for this period.</div>
            @endforelse

            @if ($expenses->count())
                <div class="fin-mcard-total-bar">
                    <span>Total Expenses</span>
                    <span style="color: #fda4af;">{{ number_format($totalExpenses, 2) }} QAR</span>
                </div>
            @endif
        </div>
    </div>
    </div>
    <!-- /TAB 3: EXPENSES -->
    @endif

    <!-- ADD EXPENSE MODAL -->
    @moduleEdit('finance')
    <div class="modal fade" id="addExpenseModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <form action="{{ route('expenses.store') }}" method="POST">
                    @csrf
                    <div class="modal-header">
                        <h5 class="modal-title">Add Expense</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label">Date</label>
                                <input type="date" name="expense_date" class="form-control" value="{{ now()->format('Y-m-d') }}" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Branch</label>
                                <select name="branch" class="form-select">
                                    <option value="">General (all branches)</option>
                                    @foreach ($branches as $key => $label)
                                        <option value="{{ $key }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Category</label>
                                <select name="category" class="form-select" required>
                                    @foreach ($expenseCategories as $category)
                                        <option value="{{ $category }}">{{ $category }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Amount (QAR)</label>
                                <input type="number" name="amount" class="form-control" min="0.01" step="0.01" required>
                            </div>
                            <div class="col-12">
                                <label class="form-label">Description <span class="text-muted">(optional)</span></label>
                                <textarea name="description" class="form-control" rows="2"></textarea>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Save Expense</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    @endmoduleEdit

@endsection

@section('scripts')
    <script>
        function toLocalISODate(d) {
            const y = d.getFullYear();
            const m = String(d.getMonth() + 1).padStart(2, '0');
            const day = String(d.getDate()).padStart(2, '0');
            return `${y}-${m}-${day}`;
        }

        document.querySelectorAll('.fin-preset-btn').forEach(btn => {
            btn.addEventListener('click', function() {
                const today = new Date();
                let from = new Date(today);
                let to = new Date(today);

                switch (this.dataset.preset) {
                    case 'today':
                        break;
                    case 'yesterday':
                        from.setDate(from.getDate() - 1);
                        to.setDate(to.getDate() - 1);
                        break;
                    case 'this_week':
                        from.setDate(from.getDate() - from.getDay());
                        break;
                    case 'this_month':
                        from = new Date(today.getFullYear(), today.getMonth(), 1);
                        break;
                    case 'last_month':
                        from = new Date(today.getFullYear(), today.getMonth() - 1, 1);
                        to = new Date(today.getFullYear(), today.getMonth(), 0);
                        break;
                }

                document.getElementById('finFrom').value = toLocalISODate(from);
                document.getElementById('finTo').value = toLocalISODate(to);
                document.getElementById('finFilterForm').submit();
            });
        });

        // Revenue vs Expense trend
        if (document.querySelector('#finTrendChart')) {
            new ApexCharts(document.querySelector('#finTrendChart'), {
                chart: { type: 'area', height: 320, toolbar: { show: false }, fontFamily: 'inherit' },
                series: [
                    { name: 'Revenue', data: @json($trendRevenue) },
                    { name: 'Expenses', data: @json($trendExpenses) },
                ],
                xaxis: { categories: @json($trendLabels), labels: { rotate: -45, style: { fontSize: '11px' } } },
                yaxis: { labels: { formatter: (v) => v.toFixed(0) } },
                colors: ['#d98f83', '#a8524a'],
                fill: { type: 'gradient', gradient: { opacityFrom: .35, opacityTo: .05 } },
                stroke: { curve: 'smooth', width: 2.5 },
                dataLabels: { enabled: false },
                legend: { position: 'top', horizontalAlign: 'left' },
                tooltip: { y: { formatter: (v) => v.toFixed(2) + ' QAR' } },
                grid: { borderColor: 'rgba(217, 143, 131,0.16)' },
            }).render();
        }

        // Revenue breakdown donut
        if (document.querySelector('#finDonutChart')) {
            new ApexCharts(document.querySelector('#finDonutChart'), {
                chart: { type: 'donut', height: 320, fontFamily: 'inherit' },
                series: [{{ $grossServices }}, {{ $grossProducts }}, {{ $grossPackages ?? 0 }}],
                labels: ['Services', 'Products', 'Packages'],
                colors: ['#d98f83', '#8aa6ab', '#c9a66b'],
                dataLabels: { enabled: true, formatter: (val) => val.toFixed(1) + '%' },
                legend: { position: 'bottom' },
                tooltip: { y: { formatter: (v) => v.toFixed(2) + ' QAR' } },
                plotOptions: {
                    pie: {
                        donut: {
                            labels: {
                                show: true,
                                total: {
                                    show: true,
                                    label: 'Gross Sales',
                                    formatter: () => '{{ number_format($grossSales, 2) }}',
                                }
                            }
                        }
                    }
                },
            }).render();
        }

        // Branch comparison
        if (document.querySelector('#finBranchChart')) {
            new ApexCharts(document.querySelector('#finBranchChart'), {
                chart: { type: 'bar', height: 300, toolbar: { show: false }, fontFamily: 'inherit' },
                series: [
                    { name: 'Gross Sales', data: @json(array_column($branchBreakdown, 'sales')) },
                    { name: 'Expenses', data: @json(array_column($branchBreakdown, 'expenses')) },
                ],
                xaxis: { categories: @json(array_column($branchBreakdown, 'label')) },
                colors: ['#d98f83', '#a8524a'],
                plotOptions: { bar: { columnWidth: '45%', borderRadius: 6 } },
                dataLabels: { enabled: false },
                legend: { position: 'top', horizontalAlign: 'left' },
                tooltip: { y: { formatter: (v) => v.toFixed(2) + ' QAR' } },
                grid: { borderColor: 'rgba(217, 143, 131,0.16)' },
            }).render();
        }

        // Multi-tab switching logic
        const finTabBtns = document.querySelectorAll('.fin-tab-btn');
        const finTabPanes = document.querySelectorAll('.fin-tab-pane');
        const finActiveTabInput = document.getElementById('finActiveTab');
        const staffFilterWrapper = document.getElementById('staff-filter-wrapper');
        const finShowingSummary = document.getElementById('finShowingSummary');
        const finHeaderStaffChip = document.getElementById('finHeaderStaffChip');

        function syncTabFilterUI(tab) {
            const isSalesLedger = tab === 'sales-ledger';

            if (staffFilterWrapper) {
                staffFilterWrapper.classList.toggle('d-none', !isSalesLedger);
            }

            if (finHeaderStaffChip) {
                finHeaderStaffChip.classList.toggle('d-none', !isSalesLedger);
            }

            if (finShowingSummary) {
                const baseSummary = finShowingSummary.dataset.baseSummary || '';
                const staffName = finShowingSummary.dataset.staffName || '';
                finShowingSummary.textContent = (isSalesLedger && staffName)
                    ? `${baseSummary} | ${staffName}`
                    : baseSummary;
            }
        }

        // Run on initial page load so Staff dropdown and Showing summary match the initial tab
        syncTabFilterUI(finActiveTabInput ? finActiveTabInput.value : 'overview');

        finTabBtns.forEach(btn => {
            btn.addEventListener('click', function () {
                const tab = this.dataset.tab;

                finTabBtns.forEach(b => b.classList.toggle('active', b === this));

                finTabPanes.forEach(pane => {
                    pane.classList.toggle('d-none', pane.id !== 'fin-tab-' + tab);
                });

                if (finActiveTabInput) {
                    finActiveTabInput.value = tab;
                }

                syncTabFilterUI(tab);

                const url = new URL(window.location.href);
                url.searchParams.set('tab', tab);
                history.replaceState(null, '', url.toString());

                if (tab === 'overview') {
                    window.dispatchEvent(new Event('resize'));
                }
            });
        });
    </script>
@endsection
