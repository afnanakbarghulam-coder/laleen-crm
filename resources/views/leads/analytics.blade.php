@extends('layouts.app')

@section('title', 'Lead Analytics')

@section('content')
<style>
    .la-page {
        --la-surface: rgba(255, 255, 255, 0.022);
        --la-surface-hover: rgba(255, 255, 255, 0.045);
        --la-hairline: rgba(255, 255, 255, 0.07);
        --la-hairline-strong: rgba(255, 255, 255, 0.13);
        --la-ink: #f8efe6;
        --la-body: #e7dbd5;
        --la-muted: #a69189;
        --la-accent: #dda29e;
        --la-accent-ink: #160f13;
        --la-green: #6ee7b7;
        --la-red: #f08c8c;
        --la-ease: cubic-bezier(0.22, 1, 0.36, 1);

        max-width: 1180px;
        margin: 0 auto;
        padding: 4px 2px 36px;
        color: var(--la-body);
        font-family: var(--font-sans);
    }

    .la-num {
        font-variant-numeric: tabular-nums;
    }

    /* ---- Page Header ---- */
    .la-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 12px;
        margin-bottom: 20px;
    }

    .la-page h1.la-title {
        font-family: var(--font-serif);
        font-size: 1.75rem;
        font-weight: 600;
        letter-spacing: -0.015em;
        line-height: 1.2;
        color: var(--la-ink) !important;
        margin: 0;
    }

    .la-back-link {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        height: 36px;
        padding: 0 13px;
        border-radius: 9px;
        border: 1px solid var(--la-hairline-strong);
        background: transparent;
        color: var(--la-body);
        font-size: 0.875rem;
        font-weight: 500;
        text-decoration: none;
        white-space: nowrap;
        transition: background-color 160ms var(--la-ease), border-color 160ms var(--la-ease), color 160ms var(--la-ease);
    }

    .la-back-link:hover,
    .la-back-link:focus-visible {
        background: var(--la-surface-hover);
        border-color: rgba(221, 162, 158, 0.38);
        color: var(--la-ink);
        outline: none;
    }

    /* ---- A. Compact Single-Line Filter Bar ---- */
    .la-filter-bar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 12px 16px;
        padding: 12px 16px;
        margin-bottom: 20px;
        border-radius: 12px;
        border: 1px solid var(--la-hairline);
        background: var(--la-surface);
    }

    .la-filter-form {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 10px 14px;
        margin: 0;
    }

    .la-field {
        display: inline-flex;
        align-items: center;
        gap: 8px;
    }

    .la-field-label {
        font-size: 0.8125rem;
        font-weight: 500;
        color: var(--la-muted);
        white-space: nowrap;
        margin: 0;
        text-transform: none;
        letter-spacing: 0;
    }

    .la-control {
        height: 36px;
        padding: 0 11px;
        border-radius: 8px;
        border: 1px solid var(--la-hairline-strong);
        background: #1b1513;
        color: var(--la-ink);
        font-family: var(--font-sans);
        font-size: 0.875rem;
        font-weight: 400;
        font-variant-numeric: tabular-nums;
        line-height: 1.3;
        transition: border-color 160ms var(--la-ease), background-color 160ms var(--la-ease);
    }

    .la-control:hover {
        border-color: rgba(221, 162, 158, 0.32);
    }

    .la-control:focus {
        outline: none;
        border-color: var(--la-accent);
        background: #201917;
    }

    select.la-control {
        padding: 0 28px 0 11px;
        line-height: 34px;
        vertical-align: middle;
        cursor: pointer;
        color-scheme: dark;
    }

    input[type="date"].la-control {
        color-scheme: dark;
    }

    .la-filter-actions {
        display: inline-flex;
        align-items: center;
        gap: 10px;
    }

    .la-btn-apply {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        height: 36px;
        padding: 0 16px;
        border-radius: 8px;
        border: 1px solid rgba(221, 162, 158, 0.5);
        background: var(--la-accent);
        color: var(--la-accent-ink);
        font-family: var(--font-sans);
        font-size: 0.875rem;
        font-weight: 600;
        cursor: pointer;
        white-space: nowrap;
        transition: opacity 160ms var(--la-ease), background-color 160ms var(--la-ease);
    }

    .la-btn-apply:hover,
    .la-btn-apply:focus-visible {
        background: #e6b3af;
        outline: none;
    }

    .la-reset-link {
        font-size: 0.8125rem;
        font-weight: 500;
        color: var(--la-muted);
        text-decoration: none;
        padding: 4px 2px;
        transition: color 160ms var(--la-ease);
    }

    .la-reset-link:hover,
    .la-reset-link:focus-visible {
        color: var(--la-ink);
        outline: none;
    }

    .la-range-meta {
        font-size: 0.8125rem;
        color: var(--la-muted);
        font-variant-numeric: tabular-nums;
        white-space: nowrap;
        margin-left: auto;
    }

    /* ---- B. 3-Metric Summary Strip ---- */
    .la-summary-strip {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        border-radius: 14px;
        border: 1px solid var(--la-hairline);
        background: var(--la-surface);
        overflow: hidden;
        margin-bottom: 24px;
    }

    .la-metric {
        display: flex;
        flex-direction: column;
        justify-content: space-between;
        padding: 22px 26px;
        min-width: 0;
    }

    .la-metric + .la-metric {
        border-left: 1px solid var(--la-hairline);
    }

    .la-metric-link {
        text-decoration: none;
        color: inherit;
        cursor: pointer;
        transition: background-color 160ms var(--la-ease);
    }

    .la-metric-link:hover,
    .la-metric-link:focus-visible {
        background: var(--la-surface-hover);
        outline: none;
    }

    .la-metric-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        margin-bottom: 10px;
    }

    .la-metric-label {
        font-size: 0.8125rem;
        font-weight: 500;
        color: var(--la-muted);
        text-transform: none;
        letter-spacing: 0;
        line-height: 1.35;
    }

    .la-metric-arrow {
        font-size: 0.875rem;
        color: var(--la-muted);
        transition: transform 160ms var(--la-ease), color 160ms var(--la-ease);
    }

    .la-metric-link:hover .la-metric-arrow,
    .la-metric-link:focus-visible .la-metric-arrow {
        color: var(--la-ink);
        transform: translate(2px, -2px);
    }

    .la-metric-value-row {
        display: flex;
        align-items: baseline;
        gap: 10px;
        flex-wrap: wrap;
    }

    .la-metric-value {
        font-size: 2rem;
        font-weight: 600;
        letter-spacing: -0.02em;
        line-height: 1.12;
        color: var(--la-ink);
        font-variant-numeric: tabular-nums;
    }

    .la-metric-value.is-overdue {
        color: var(--la-red);
    }

    .la-metric-rate {
        font-size: 1rem;
        font-weight: 600;
        color: var(--la-green);
        font-variant-numeric: tabular-nums;
        line-height: 1.2;
    }

    .la-metric-sub {
        margin-top: 8px;
        font-size: 0.8125rem;
        color: var(--la-muted);
        line-height: 1.4;
    }

    /* ---- C & D. Two-Column Analytics Split ---- */
    .la-split {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 24px;
        align-items: start;
    }

    .la-panel {
        border-radius: 14px;
        border: 1px solid var(--la-hairline);
        background: var(--la-surface);
        padding: 22px 24px;
        min-width: 0;
    }

    .la-panel-header {
        display: flex;
        align-items: baseline;
        justify-content: space-between;
        gap: 12px;
        padding-bottom: 14px;
        margin-bottom: 18px;
        border-bottom: 1px solid var(--la-hairline);
    }

    .la-page h2.la-section-title {
        font-family: var(--font-sans);
        font-size: 1rem;
        font-weight: 600;
        color: var(--la-ink) !important;
        letter-spacing: -0.005em;
        line-height: 1.3;
        margin: 0;
    }

    .la-section-meta {
        font-size: 0.8125rem;
        color: var(--la-muted);
        white-space: nowrap;
    }

    /* ---- C. Ranked Category Breakdown ---- */
    .la-category-list {
        list-style: none;
        margin: 0;
        padding: 0;
        display: flex;
        flex-direction: column;
        gap: 16px;
    }

    .la-category-item {
        display: flex;
        flex-direction: column;
        gap: 7px;
    }

    .la-category-top {
        display: flex;
        align-items: baseline;
        justify-content: space-between;
        gap: 12px;
    }

    .la-category-name {
        font-size: 0.875rem;
        font-weight: 500;
        color: var(--la-ink);
        line-height: 1.35;
        min-width: 0;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .la-category-figures {
        display: inline-flex;
        align-items: baseline;
        gap: 10px;
        flex-shrink: 0;
        font-variant-numeric: tabular-nums;
    }

    .la-category-count {
        font-size: 0.875rem;
        font-weight: 500;
        color: var(--la-ink);
        white-space: nowrap;
    }

    .la-category-share {
        color: var(--la-muted);
        font-weight: 400;
    }

    .la-category-booked {
        font-size: 0.8125rem;
        color: var(--la-muted);
        white-space: nowrap;
    }

    .la-bar-track {
        width: 100%;
        height: 4px;
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.06);
        overflow: hidden;
    }

    .la-bar-fill {
        height: 100%;
        border-radius: 999px;
        background: var(--la-accent);
        transition: width 160ms var(--la-ease);
    }

    /* ---- D. Minimal Hairline Agent Table ---- */
    .la-table-wrap {
        width: 100%;
        overflow-x: auto;
        overflow-y: hidden;
        -webkit-overflow-scrolling: touch;
    }

    .la-table {
        width: 100%;
        border-collapse: collapse;
        margin: 0;
    }

    .la-table thead th {
        font-family: var(--font-sans);
        font-size: 0.8125rem;
        font-weight: 500;
        color: var(--la-muted);
        text-transform: none !important;
        letter-spacing: 0 !important;
        padding: 0 10px 11px;
        border-bottom: 1px solid var(--la-hairline);
        white-space: nowrap;
        background: transparent;
    }

    .la-table thead th:first-child {
        padding-left: 0;
        text-align: left;
    }

    .la-table thead th:last-child {
        padding-right: 0;
    }

    .la-table tbody td {
        font-size: 0.875rem;
        color: var(--la-body);
        padding: 13px 10px;
        border-bottom: 1px solid var(--la-hairline);
        vertical-align: middle;
        background: transparent;
    }

    .la-table tbody tr:last-child td {
        border-bottom: none;
        padding-bottom: 2px;
    }

    .la-table tbody td:first-child {
        padding-left: 0;
        font-weight: 500;
        color: var(--la-ink);
    }

    .la-table tbody td:last-child {
        padding-right: 0;
    }

    .la-col-num {
        text-align: right;
        font-variant-numeric: tabular-nums;
        white-space: nowrap;
    }

    .la-booked-cell {
        display: inline-flex;
        align-items: baseline;
        justify-content: flex-end;
        gap: 6px;
    }

    .la-booked-count {
        font-weight: 500;
        color: var(--la-ink);
    }

    .la-booked-rate {
        font-size: 0.8125rem;
        color: var(--la-muted);
    }

    .la-overdue-link {
        color: var(--la-red);
        font-weight: 600;
        text-decoration: none;
        padding: 2px 0;
        border-bottom: 1px solid transparent;
        transition: border-color 160ms var(--la-ease), color 160ms var(--la-ease);
    }

    .la-overdue-link:hover,
    .la-overdue-link:focus-visible {
        color: #f6b0b0;
        border-bottom-color: rgba(240, 140, 140, 0.55);
        outline: none;
    }

    .la-zero {
        color: var(--la-muted);
    }

    .la-empty {
        padding: 24px 0 8px;
        font-size: 0.875rem;
        color: var(--la-muted);
        margin: 0;
    }

    /* ---- Responsive Breakpoints ---- */
    @media (max-width: 991.98px) {
        .la-split {
            grid-template-columns: minmax(0, 1fr);
            gap: 18px;
        }

        .la-range-meta {
            margin-left: 0;
        }
    }

    @media (max-width: 767.98px) {
        .la-page {
            padding: 2px 0 28px;
        }

        .la-page h1.la-title {
            font-size: 1.5rem;
        }

        .la-filter-bar {
            padding: 14px;
        }

        .la-filter-form {
            width: 100%;
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 10px;
        }

        .la-field-preset,
        .la-filter-actions {
            grid-column: 1 / -1;
        }

        .la-field {
            flex-direction: column;
            align-items: stretch;
            gap: 5px;
            min-width: 0;
        }

        .la-control {
            width: 100%;
            min-width: 0;
        }

        .la-btn-apply {
            flex: 1 1 auto;
        }

        .la-summary-strip {
            grid-template-columns: minmax(0, 1fr);
        }

        .la-metric {
            padding: 18px 20px;
        }

        .la-metric + .la-metric {
            border-left: none;
            border-top: 1px solid var(--la-hairline);
        }

        .la-panel {
            padding: 18px 16px;
        }

        .la-category-top {
            flex-wrap: wrap;
            gap: 4px 10px;
        }

        .la-table thead th,
        .la-table tbody td {
            padding-left: 8px;
            padding-right: 6px;
        }
    }

    @media (prefers-reduced-motion: reduce) {
        .la-page *,
        .la-page *::before,
        .la-page *::after {
            transition-duration: 0.01ms !important;
        }
    }

    @media print {
        .la-page {
            color: #111111;
            max-width: 100%;
            padding: 0;
        }

        .la-back-link,
        .la-filter-bar {
            display: none !important;
        }

        .la-title,
        .la-metric-value,
        .la-section-title,
        .la-category-name,
        .la-category-count,
        .la-booked-count,
        .la-table tbody td:first-child {
            color: #111111 !important;
        }

        .la-summary-strip,
        .la-panel {
            background: #ffffff !important;
            border-color: #dddddd !important;
        }

        .la-metric + .la-metric,
        .la-panel-header,
        .la-table thead th,
        .la-table tbody td {
            border-color: #dddddd !important;
        }

        .la-metric-label,
        .la-metric-sub,
        .la-section-meta,
        .la-category-share,
        .la-category-booked,
        .la-booked-rate,
        .la-zero,
        .la-table thead th {
            color: #555555 !important;
        }

        .la-metric-rate {
            color: #15803d !important;
        }

        .la-metric-value.is-overdue,
        .la-overdue-link {
            color: #b91c1c !important;
        }
    }
</style>

<div class="la-page">
    <div class="la-header">
        <h1 class="la-title">Lead analytics</h1>
        <a href="{{ route('leads.index') }}" class="la-back-link">
            <i class="bx bx-arrow-back" aria-hidden="true"></i>
            <span>Back to leads</span>
        </a>
    </div>

    {{-- A. Compact Single-Line Filter Bar --}}
    <div class="la-filter-bar">
        <form method="GET" action="{{ route('leads.analytics') }}" id="laFilterForm" class="la-filter-form">
            <div class="la-field la-field-preset">
                <label class="la-field-label" for="laPeriod">Date preset</label>
                <select id="laPeriod" name="period" class="la-control"
                    onchange="const f = document.getElementById('laFilterForm'); f.querySelector('[name=start_date]').value=''; f.querySelector('[name=end_date]').value=''; f.submit();">
                    @if (!empty($isCustomRange))
                        <option value="custom" selected disabled>Custom range</option>
                    @endif
                    @foreach (\App\Http\Controllers\LeadController::PERIOD_LABELS as $key => $label)
                        <option value="{{ $key }}" {{ $period === $key ? 'selected' : '' }}>{{ $label }}</option>
                    @endforeach
                </select>
            </div>

            <div class="la-field">
                <label class="la-field-label" for="laStartDate">From</label>
                <input type="date" id="laStartDate" name="start_date" class="la-control" value="{{ $startDate ?? '' }}">
            </div>

            <div class="la-field">
                <label class="la-field-label" for="laEndDate">To</label>
                <input type="date" id="laEndDate" name="end_date" class="la-control" value="{{ $endDate ?? '' }}">
            </div>

            <div class="la-filter-actions">
                <button type="submit" class="la-btn-apply">Apply</button>
                @if (!empty($isCustomRange))
                    <a href="{{ route('leads.analytics') }}" class="la-reset-link">Reset</a>
                @endif
            </div>
        </form>

        <span class="la-range-meta">{{ $from->format('d M Y') }} to {{ $to->format('d M Y') }}</span>
    </div>

    {{-- B. 3-Metric Summary Strip --}}
    <section class="la-summary-strip" aria-label="Lead summary metrics">
        <div class="la-metric">
            <div class="la-metric-head">
                <span class="la-metric-label">Total leads</span>
            </div>
            <div class="la-metric-value-row">
                <span class="la-metric-value">{{ number_format($totalLeads) }}</span>
            </div>
            <div class="la-metric-sub">Created in selected period</div>
        </div>

        <div class="la-metric">
            <div class="la-metric-head">
                <span class="la-metric-label">Converted to booking</span>
            </div>
            <div class="la-metric-value-row">
                <span class="la-metric-value">{{ number_format($bookedLeadsCount) }}</span>
                <span class="la-metric-rate">{{ number_format($conversionRate, 1) }}%</span>
            </div>
            <div class="la-metric-sub">Target 30%</div>
        </div>

        <a href="{{ route('leads.index', ['alert_filter' => 'overdue']) }}" class="la-metric la-metric-link" id="laOverdueMetricLink">
            <div class="la-metric-head">
                <span class="la-metric-label">Overdue</span>
                <span class="la-metric-arrow" aria-hidden="true">&#8599;</span>
            </div>
            <div class="la-metric-value-row">
                <span class="la-metric-value {{ $overdueCount > 0 ? 'is-overdue' : '' }}">{{ number_format($overdueCount) }}</span>
            </div>
            <div class="la-metric-sub">Untouched pending leads</div>
        </a>
    </section>

    {{-- C & D. Two-Column Split: Leads by category + By agent --}}
    <div class="la-split">
        <section class="la-panel" aria-labelledby="laCategoryHeading">
            <div class="la-panel-header">
                <h2 class="la-section-title" id="laCategoryHeading">Leads by category</h2>
                <span class="la-section-meta la-num">{{ number_format($totalLeads) }} total</span>
            </div>

            @php
                $barOpacities = [1.0, 0.78, 0.60, 0.45, 0.34, 0.26];
            @endphp

            @if (!empty($categoryBreakdown))
                <ul class="la-category-list">
                    @foreach ($categoryBreakdown as $idx => $cat)
                        @php
                            $barOpacity = $barOpacities[$idx] ?? 0.24;
                        @endphp
                        <li class="la-category-item"
                            title="{{ $cat['label'] }}: {{ number_format($cat['count']) }} leads ({{ number_format($cat['share'], 1) }}%), {{ number_format($cat['booked']) }} booked">
                            <div class="la-category-top">
                                <span class="la-category-name">{{ $cat['label'] }}</span>
                                <span class="la-category-figures">
                                    <span class="la-category-count">
                                        {{ number_format($cat['count']) }} <span class="la-category-share">&middot; {{ number_format($cat['share'], 1) }}%</span>
                                    </span>
                                    <span class="la-category-booked">{{ number_format($cat['booked']) }} booked</span>
                                </span>
                            </div>
                            <div class="la-bar-track" aria-hidden="true">
                                <div class="la-bar-fill" style="width: {{ $cat['bar_width'] }}%; opacity: {{ $barOpacity }};"></div>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @else
                <p class="la-empty">No leads recorded in this period.</p>
            @endif
        </section>

        <section class="la-panel" aria-labelledby="laAgentHeading">
            <div class="la-panel-header">
                <h2 class="la-section-title" id="laAgentHeading">By agent</h2>
                <span class="la-section-meta">Selected period and live overdue</span>
            </div>

            <div class="la-table-wrap">
                <table class="la-table">
                    <thead>
                        <tr>
                            <th>Agent</th>
                            <th class="la-col-num">Leads</th>
                            <th class="la-col-num">Booked</th>
                            <th class="la-col-num">Overdue</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($agentLeaderboard ?? [] as $row)
                            <tr>
                                <td>{{ $row['name'] }}</td>
                                <td class="la-col-num">{{ number_format($row['assigned']) }}</td>
                                <td class="la-col-num">
                                    <span class="la-booked-cell">
                                        <span class="la-booked-count">{{ number_format($row['booked']) }}</span>
                                        <span class="la-booked-rate">{{ number_format($row['conversion_rate'], 1) }}%</span>
                                    </span>
                                </td>
                                <td class="la-col-num">
                                    @if ($row['overdue'] > 0)
                                        <a href="{{ route('leads.index', ['alert_filter' => 'overdue', 'agent_id' => $row['id'] ?? 'unassigned']) }}"
                                            class="la-overdue-link"
                                            title="View overdue pending leads for {{ $row['name'] }}">
                                            {{ number_format($row['overdue']) }}
                                        </a>
                                    @else
                                        <span class="la-zero">0</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="la-empty">No agents found.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</div>
@endsection
