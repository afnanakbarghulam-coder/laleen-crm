@php
    $filterActionUrl = $filterActionUrl ?? route('kpi.ads.index');
    $isStandaloneEcommerce = $isStandaloneEcommerce ?? false;
    $showBranchFilter = $showBranchFilter ?? false;
    $snapshotPeriodLabel = $snapshotPeriodLabel ?? null;
    $hasUniformPeriod = $hasUniformPeriod ?? true;
    $lastUpdatedHuman = $lastUpdatedHuman ?? null;
    $availableSnapshots = $availableSnapshots ?? collect();
    $activeSnapshotKey = $activeSnapshotKey ?? null;
    $allCampaignMetrics = $allCampaignMetrics ?? $campaignMetrics;
    $activeCampaignCount = $activeCampaignCount ?? $allCampaignMetrics->filter(fn ($r) => $r->isActiveOrWithSpend())->count();
    $totalCampaignCount = $totalCampaignCount ?? $allCampaignMetrics->count();
    $showAllCampaigns = (bool) ($showAllCampaigns ?? false);

    $canEditMetrics = $metricsWorkspace === 'ecommerce'
        ? (auth()->check() && (auth()->user()->canEdit('ecommerce') || auth()->user()->canEdit('kpis')))
        : (auth()->check() && auth()->user()->canEdit('kpis'));

    $accCurr = strtoupper((string) ($metricsSummary['account_currency'] ?? 'USD'));
    $locCurr = strtoupper((string) ($metricsSummary['local_currency'] ?? 'QAR'));
    $currSym = \App\Models\AdCampaignMetric::currencySymbol($accCurr);
    $fxRateVal = (float) ($metricsSummary['fx_rate_to_local'] ?? \App\Services\MetaCsvAdMetricsParser::DEFAULT_USD_TO_QAR);
    $fxRateClean = rtrim(rtrim(number_format($fxRateVal, 4, '.', ''), '0'), '.');

    $fmtMoney = static function (?float $val, string $sym): string {
        if ($val === null) {
            return '—';
        }
        return $sym . number_format($val, 2);
    };

    $fmtPct = static function (?float $val): string {
        if ($val === null) {
            return '—';
        }
        return number_format($val, 2) . '%';
    };

    $fmtInt = static function (?int $val): string {
        if ($val === null) {
            return '—';
        }
        return number_format($val);
    };

    $hasRevenueData = $allCampaignMetrics->contains(fn ($r) => $r->revenue !== null || $r->revenue_local !== null);

    // Build URL helper for filter toggles while preserving snapshot, branch, and region params
    $buildTrackerUrl = static function (array $overrides = []) use (
        $filterActionUrl,
        $isStandaloneEcommerce,
        $metricsRegion,
        $activeSnapshotKey,
        $metricsBranch,
        $showAllCampaigns
    ): string {
        $params = [];
        if (!$isStandaloneEcommerce) {
            $params['tab'] = 'metrics';
        } else {
            $params['region'] = $metricsRegion;
        }
        if ($activeSnapshotKey) {
            $params['snapshot'] = $activeSnapshotKey;
        }
        if ($metricsBranch !== '') {
            $params['metrics_branch'] = $metricsBranch;
        }
        if ($showAllCampaigns) {
            $params['show_all'] = '1';
        }
        foreach ($overrides as $k => $v) {
            if ($v === null || $v === '' || $v === false) {
                unset($params[$k]);
            } else {
                $params[$k] = $v;
            }
        }
        $qs = http_build_query($params);

        return $qs !== '' ? ($filterActionUrl . '?' . $qs) : $filterActionUrl;
    };

    // Compute footer totals across currently displayed rows (sums + exact blended ratios)
    $footerSummary = \App\Http\Controllers\Kpi\AdCampaignMetricsController::computeSummaryCards($campaignMetrics, $locCurr);
    $footerCurrSym = \App\Models\AdCampaignMetric::currencySymbol($footerSummary['account_currency'] ?? $accCurr);
@endphp

<div class="laleen-tracker-root">
    @if ($isStandaloneEcommerce)
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3 no-print">
            <div class="d-flex align-items-center flex-wrap gap-2">
                <h4 class="mb-0" style="color: #f8efe6; font-weight: 600;">Ad Metrics</h4>
                <div class="d-inline-flex gap-1 ms-2">
                    <a href="{{ route('ecommerce.marketing.ad-metrics', ['region' => 'pk']) }}"
                       class="btn btn-sm py-1 px-2 {{ $metricsRegion === 'pk' ? 'laleen-rose-btn' : 'laleen-ghost-btn' }}">PK (PKR)</a>
                    <a href="{{ route('ecommerce.marketing.ad-metrics', ['region' => 'qa']) }}"
                       class="btn btn-sm py-1 px-2 {{ $metricsRegion === 'qa' ? 'laleen-rose-btn' : 'laleen-ghost-btn' }}">QA (QAR)</a>
                </div>
            </div>
            <div class="d-flex align-items-center gap-2">
                <a href="{{ route('ecommerce.marketing', ['region' => $metricsRegion]) }}" class="btn btn-sm laleen-ghost-btn">
                    Back to Marketing
                </a>
                @if ($canEditMetrics)
                    <button type="button" class="btn btn-sm laleen-rose-btn" data-bs-toggle="modal" data-bs-target="#adCsvImportModal">
                        <i class="bx bx-upload me-1"></i> Upload CSV
                    </button>
                @endif
            </div>
        </div>
    @endif

    @if ($errors->has('csv_file'))
        <div class="laleen-inline-alert is-err mb-3" role="alert">
            {{ $errors->first('csv_file') }}
        </div>
    @endif

    {{-- Top Snapshot Switcher, Period Pill & Active/All Campaign Filter Controls --}}
    @if ($availableSnapshots->isNotEmpty() || $snapshotPeriodLabel || $lastUpdatedHuman || $showBranchFilter || $totalCampaignCount > 0)
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
            <div class="d-flex align-items-center flex-wrap gap-2">
                @if ($availableSnapshots->count() > 1)
                    <form method="GET" action="{{ $filterActionUrl }}" class="no-print m-0 d-inline-flex align-items-center gap-2">
                        @if (!$isStandaloneEcommerce)
                            <input type="hidden" name="tab" value="metrics">
                        @else
                            <input type="hidden" name="region" value="{{ $metricsRegion }}">
                        @endif
                        @if ($showAllCampaigns)
                            <input type="hidden" name="show_all" value="1">
                        @endif
                        @if ($metricsBranch !== '')
                            <input type="hidden" name="metrics_branch" value="{{ $metricsBranch }}">
                        @endif
                        <label for="adSnapshotSwitcher" class="laleen-label mb-0">Snapshot</label>
                        <select id="adSnapshotSwitcher"
                                name="snapshot"
                                class="form-select form-select-sm laleen-branch-pill-select"
                                onchange="this.form.submit()"
                                aria-label="Switch saved Meta CSV snapshot">
                            @foreach ($availableSnapshots as $snap)
                                <option value="{{ $snap['snapshot_key'] }}" {{ $snap['snapshot_key'] === $activeSnapshotKey ? 'selected' : '' }}>
                                    {{ $snap['period_label'] }} &middot; {{ $snap['currency'] }} ({{ $snap['rows_count'] }})
                                </option>
                            @endforeach
                        </select>
                    </form>
                    @if ($lastUpdatedHuman)
                        <span class="laleen-snapshot-badge">Updated {{ $lastUpdatedHuman }}</span>
                    @endif
                @elseif ($snapshotPeriodLabel || $lastUpdatedHuman)
                    <span class="laleen-snapshot-badge">
                        @if ($snapshotPeriodLabel)
                            Snapshot: <strong style="color:#f8efe6; font-weight:600;">{{ $snapshotPeriodLabel }}</strong>
                        @endif
                        @if ($totalCampaignCount > 0)
                            &middot; <span style="color:#e5b8a8; font-weight:600;">{{ $accCurr }}</span>
                        @endif
                        @if ($lastUpdatedHuman)
                            &middot; Updated {{ $lastUpdatedHuman }}
                        @endif
                    </span>
                @endif
            </div>

            <div class="d-flex align-items-center flex-wrap gap-2 no-print">
                @if ($totalCampaignCount > 0)
                    <div class="laleen-seg-toggle" role="group" aria-label="Filter campaigns by delivery and spend">
                        <a href="{{ $buildTrackerUrl(['show_all' => null]) }}"
                           class="laleen-seg-btn {{ !$showAllCampaigns ? 'is-active' : '' }}">
                            Active / With Spend ({{ $activeCampaignCount }})
                        </a>
                        <a href="{{ $buildTrackerUrl(['show_all' => '1']) }}"
                           class="laleen-seg-btn {{ $showAllCampaigns ? 'is-active' : '' }}">
                            Show All Campaigns ({{ $totalCampaignCount }})
                        </a>
                    </div>
                @endif

                @if (!$isStandaloneEcommerce && $showBranchFilter)
                    <form method="GET" action="{{ $filterActionUrl }}" class="m-0">
                        <input type="hidden" name="tab" value="metrics">
                        @if ($activeSnapshotKey)
                            <input type="hidden" name="snapshot" value="{{ $activeSnapshotKey }}">
                        @endif
                        @if ($showAllCampaigns)
                            <input type="hidden" name="show_all" value="1">
                        @endif
                        <select name="metrics_branch" class="form-select form-select-sm laleen-branch-pill-select" onchange="this.form.submit()" aria-label="Filter by branch">
                            <option value="" {{ $metricsBranch === '' ? 'selected' : '' }}>All Branches</option>
                            <option value="old_airport" {{ $metricsBranch === 'old_airport' ? 'selected' : '' }}>Old Airport</option>
                            <option value="wakrah" {{ $metricsBranch === 'wakrah' ? 'selected' : '' }}>Al Wakrah</option>
                            <option value="both" {{ $metricsBranch === 'both' ? 'selected' : '' }}>Both Branches</option>
                        </select>
                    </form>
                @endif
            </div>
        </div>
    @endif

    @if ($totalCampaignCount === 0)
        <div class="laleen-quiet-empty">
            No campaign metrics for this period yet.
        </div>
    @else
        {{-- 4 Executive Summary KPI Cards (Computed Dynamically From Parsed Snapshot Rows) --}}
        <div class="row g-3 mb-3">
            {{-- 1. Amount Spent --}}
            <div class="col-12 col-sm-6 col-xl-3">
                <div class="laleen-kpi-tile h-100">
                    <div class="d-flex justify-content-between align-items-center gap-2">
                        <span class="laleen-kpi-label">Amount Spent</span>
                        @if ($metricsSummary['is_spend_estimated_only'] ?? false)
                            <span class="laleen-est-pill">est. from CPM</span>
                        @else
                            <span class="laleen-curr-pill">{{ $accCurr }}</span>
                        @endif
                    </div>
                    <div class="laleen-kpi-value laleen-num mt-1">
                        @if (($metricsSummary['spend_account'] ?? null) !== null)
                            {{ $currSym }}{{ number_format((float) $metricsSummary['spend_account'], 2) }}
                            <small>{{ $accCurr }}</small>
                        @else
                            —
                        @endif
                    </div>
                    <div class="laleen-kpi-sub laleen-num">
                        @if ($accCurr !== $locCurr && ($metricsSummary['spend_local'] ?? null) !== null)
                            <span>&approx; {{ number_format((float) $metricsSummary['spend_local'], 2) }} {{ $locCurr }} @ {{ $fxRateClean }}</span>
                        @endif
                        @if (($metricsSummary['cpm'] ?? null) !== null)
                            @if ($accCurr !== $locCurr && ($metricsSummary['spend_local'] ?? null) !== null)
                                <br>
                            @endif
                            <span>Blended CPM: <strong style="color:#f8efe6;">{{ $fmtMoney((float) $metricsSummary['cpm'], $currSym) }}</strong></span>
                        @endif
                    </div>
                </div>
            </div>

            {{-- 2. Impressions & Reach --}}
            <div class="col-12 col-sm-6 col-xl-3">
                <div class="laleen-kpi-tile h-100">
                    <div class="d-flex justify-content-between align-items-center gap-2">
                        <span class="laleen-kpi-label">Impressions &amp; Reach</span>
                        <span class="laleen-curr-pill">DELIVERY</span>
                    </div>
                    <div class="laleen-kpi-value laleen-num mt-1">
                        {{ $fmtInt($metricsSummary['impressions'] ?? null) }}
                    </div>
                    <div class="laleen-kpi-sub laleen-num">
                        <span>Reach: <strong style="color:#f8efe6;">{{ $fmtInt($metricsSummary['reach'] ?? null) }}</strong></span>
                        &middot;
                        <span>Freq: <strong style="color:#f8efe6;">{{ ($metricsSummary['frequency'] ?? null) !== null ? number_format((float) $metricsSummary['frequency'], 2) : '—' }}</strong></span>
                    </div>
                </div>
            </div>

            {{-- 3. Clicks & Engagement --}}
            <div class="col-12 col-sm-6 col-xl-3">
                <div class="laleen-kpi-tile h-100">
                    <div class="d-flex justify-content-between align-items-center gap-2">
                        <span class="laleen-kpi-label">Clicks &amp; Engagement</span>
                        <span class="laleen-curr-pill">TRAFFIC</span>
                    </div>
                    <div class="laleen-kpi-value laleen-num mt-1">
                        @if (($metricsSummary['link_clicks'] ?? null) !== null)
                            {{ number_format((int) $metricsSummary['link_clicks']) }}
                            <small>Link Clicks</small>
                        @elseif (($metricsSummary['clicks_all'] ?? null) !== null)
                            {{ number_format((int) $metricsSummary['clicks_all']) }}
                            <small>Clicks (All)</small>
                        @else
                            —
                        @endif
                    </div>
                    <div class="laleen-kpi-sub laleen-num">
                        <span>Link CTR: <strong style="color:#f8efe6;">{{ $fmtPct($metricsSummary['ctr'] ?? null) }}</strong></span>
                        &middot;
                        <span>Link CPC: <strong style="color:#f8efe6;">{{ $fmtMoney($metricsSummary['cpc'] ?? null, $currSym) }}</strong></span>
                        @if (($metricsSummary['clicks_all'] ?? null) !== null)
                            <br>
                            <span>Clicks (all): {{ number_format((int) $metricsSummary['clicks_all']) }} &middot; CTR (all): {{ $fmtPct($metricsSummary['ctr_all'] ?? null) }} &middot; CPC (all): {{ $fmtMoney($metricsSummary['cpc_all'] ?? null, $currSym) }}</span>
                        @endif
                    </div>
                </div>
            </div>

            {{-- 4. Results & Conversions --}}
            <div class="col-12 col-sm-6 col-xl-3">
                <div class="laleen-kpi-tile h-100">
                    <div class="d-flex justify-content-between align-items-center gap-2">
                        <span class="laleen-kpi-label">Results &amp; Conversions</span>
                        @if (!empty($metricsSummary['primary_result_label']))
                            <span class="laleen-est-pill text-truncate" style="max-width: 155px;" title="{{ $metricsSummary['primary_result_label'] }}">
                                {{ $metricsSummary['primary_result_label'] }}
                            </span>
                        @elseif ($hasRevenueData)
                            <span class="laleen-est-pill">REVENUE</span>
                        @endif
                    </div>
                    @php
                        $primaryOutcomeVal = $metricsSummary['results_count']
                            ?? $metricsSummary['purchases']
                            ?? $metricsSummary['leads_count']
                            ?? null;
                        $displayCpr = $metricsSummary['cost_per_result'] ?? $metricsSummary['cpl_or_cpr'] ?? null;
                        $displayCvr = $metricsSummary['click_to_result_cvr'] ?? $metricsSummary['cvr'] ?? null;
                    @endphp
                    <div class="laleen-kpi-value laleen-num mt-1">
                        {{ $fmtInt($primaryOutcomeVal) }}
                        @if ($primaryOutcomeVal !== null)
                            <small>{{ ($metricsSummary['results_count'] ?? null) !== null ? 'Results' : (($metricsSummary['purchases'] ?? null) !== null ? 'Purchases' : 'Leads') }}</small>
                        @endif
                    </div>
                    <div class="laleen-kpi-sub laleen-num">
                        <span>Cost/Result: <strong style="color:#f8efe6;">{{ $fmtMoney($displayCpr, $currSym) }}</strong></span>
                        @if ($displayCvr !== null)
                            &middot;
                            <span>CVR: <strong style="color:#6ee7b7;">{{ number_format((float) $displayCvr, 2) }}%</strong></span>
                        @endif
                        @php
                            $extraResultSub = [];
                            if (($metricsSummary['landing_page_views'] ?? 0) > 0) {
                                $extraResultSub[] = 'LPV: ' . number_format((int) $metricsSummary['landing_page_views']);
                            }
                            if (($metricsSummary['shop_clicks'] ?? 0) > 0) {
                                $extraResultSub[] = 'Shop Clicks: ' . number_format((int) $metricsSummary['shop_clicks']);
                            }
                            if ($hasRevenueData && ($metricsSummary['roas'] ?? null) !== null) {
                                $extraResultSub[] = 'ROAS: ' . number_format((float) $metricsSummary['roas'], 2) . 'x';
                            }
                        @endphp
                        @if ($extraResultSub !== [])
                            <br>
                            <span>{{ implode(' · ', $extraResultSub) }}</span>
                        @endif
                    </div>
                </div>
            </div>
        </div>

        {{-- Full-Metrics Campaign Table (Sticky Campaign Column + All CSV Metric Columns + Totals/Blended Footer) --}}
        @if ($campaignMetrics->isEmpty())
            <div class="laleen-surface-card p-4 text-center mb-4">
                <div class="mb-2" style="color:#b8a29a;">No active campaigns or campaigns with spend/impressions in this snapshot.</div>
                <a href="{{ $buildTrackerUrl(['show_all' => '1']) }}" class="btn btn-sm laleen-ghost-btn">
                    Show All Campaigns ({{ $totalCampaignCount }})
                </a>
            </div>
        @else
            <div class="laleen-surface-card p-0 mb-4" style="overflow: hidden;">
                <div class="table-responsive laleen-metrics-scroll">
                    <table class="table laleen-metrics-table align-middle mb-0" id="adCampaignMetricsTable">
                        <thead>
                            <tr>
                                <th class="laleen-sticky-col" style="min-width: 260px;">Campaign</th>
                                <th data-col-key="delivery_status" style="min-width: 96px;">Delivery</th>
                                <th data-col-key="ad_set_budget" style="min-width: 130px;">Budget</th>
                                <th class="text-end" data-col-key="amount_spent" style="min-width: 118px;">Spend</th>
                                <th class="text-end" data-col-key="results_count" style="min-width: 90px;">Results</th>
                                <th data-col-key="result_indicator" style="min-width: 155px;">Result Type</th>
                                <th class="text-end" data-col-key="cost_per_result" style="min-width: 108px;">Cost / Result</th>
                                <th class="text-end" data-col-key="reach" style="min-width: 96px;">Reach</th>
                                <th class="text-end" data-col-key="impressions" style="min-width: 108px;">Impressions</th>
                                <th class="text-end" data-col-key="frequency" style="min-width: 94px;">Frequency</th>
                                <th class="text-end" data-col-key="cpm" style="min-width: 90px;">CPM</th>
                                <th class="text-end" data-col-key="link_clicks" style="min-width: 98px;">Link Clicks</th>
                                <th class="text-end" data-col-key="cpc" style="min-width: 98px;">CPC (Link)</th>
                                <th class="text-end" data-col-key="ctr" style="min-width: 94px;">CTR (Link)</th>
                                <th class="text-end" data-col-key="clicks_all" style="min-width: 98px;">Clicks (All)</th>
                                <th class="text-end" data-col-key="ctr_all" style="min-width: 90px;">CTR (All)</th>
                                <th class="text-end" data-col-key="cpc_all" style="min-width: 94px;">CPC (All)</th>
                                <th class="text-end" data-col-key="shop_clicks" style="min-width: 98px;">Shop Clicks</th>
                                <th class="text-end" data-col-key="landing_page_views" style="min-width: 132px;">Landing Page Views</th>
                                <th class="text-end" data-col-key="cost_per_lpv" style="min-width: 96px;">Cost / LPV</th>
                                <th class="text-end" data-col-key="results_initial" style="min-width: 120px;">Initial Results</th>
                                <th data-col-key="attribution_setting" style="min-width: 165px;">Attribution</th>
                                <th data-col-key="ends_at_label" style="min-width: 104px;">Ends</th>
                                @if ($hasRevenueData)
                                    <th class="text-end" data-col-key="revenue" style="min-width: 112px;">Revenue</th>
                                    <th class="text-end" data-col-key="roas" style="min-width: 86px;">ROAS</th>
                                    <th class="text-end" data-col-key="roi" style="min-width: 90px;">ROI</th>
                                    <th class="text-end" data-col-key="cvr" style="min-width: 84px;">CVR</th>
                                @endif
                                @if ($canEditMetrics)
                                    <th class="text-end no-print" style="width: 56px;"></th>
                                @endif
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($campaignMetrics as $row)
                                @php
                                    $rowAcc = strtoupper((string) ($row->account_currency ?: 'USD'));
                                    $rowLoc = strtoupper((string) ($row->local_currency ?: $locCurr));
                                    $rowSym = \App\Models\AdCampaignMetric::currencySymbol($rowAcc);
                                    $delivery = $row->deliveryBadge();
                                    $budgetText = $row->formattedBudget($rowSym);
                                    $resultTypeLabel = $row->humanResultIndicator();
                                    $initialResultTypeLabel = $row->humanInitialResultIndicator();
                                    $branchTitle = match ($row->branch) {
                                        'old_airport' => 'Old Airport',
                                        'wakrah' => 'Al Wakrah',
                                        default => null,
                                    };
                                    $isInactiveZero = !$row->isActiveOrWithSpend();
                                @endphp
                                <tr class="{{ $isInactiveZero ? 'is-muted-row' : '' }}">
                                    {{-- Sticky Campaign Column --}}
                                    <td class="laleen-sticky-col">
                                        <div class="d-flex align-items-center gap-2">
                                            <span class="fw-semibold text-truncate" style="color:#f8efe6; max-width: 240px;" title="{{ $row->campaign_name }}">
                                                {{ $row->campaign_name }}
                                            </span>
                                        </div>
                                        <div class="d-flex flex-wrap align-items-center gap-1 mt-1">
                                            @if ($delivery['label'] !== '—')
                                                <span class="laleen-delivery-pill is-{{ $delivery['tone'] }}">{{ $delivery['label'] }}</span>
                                            @endif
                                            @if ($budgetText)
                                                <span class="laleen-mini-tag">{{ $budgetText }}</span>
                                            @endif
                                            @if ($row->ends_at_label)
                                                <span class="laleen-row-sub">Ends: {{ $row->ends_at_label }}</span>
                                            @endif
                                            @if ($branchTitle && $metricsWorkspace === 'salon')
                                                <span class="laleen-mini-tag">{{ $branchTitle }}</span>
                                            @endif
                                            @if ($row->ad_category)
                                                <span class="laleen-mini-tag is-gold">
                                                    {{ $row->ad_category }}{{ $row->link_crm_revenue ? ' · CRM QAR' : '' }}
                                                </span>
                                            @endif
                                        </div>
                                        @if ($row->attribution_setting)
                                            <div class="laleen-row-sub mt-1 text-truncate" style="max-width: 245px;" title="{{ $row->attribution_setting }}">
                                                {{ $row->attribution_setting }}
                                            </div>
                                        @endif
                                    </td>

                                    {{-- 1. Delivery --}}
                                    <td data-col-key="delivery_status">
                                        @if ($delivery['label'] !== '—')
                                            <span class="laleen-delivery-pill is-{{ $delivery['tone'] }}">{{ $delivery['label'] }}</span>
                                        @else
                                            <span class="laleen-dash">—</span>
                                        @endif
                                    </td>

                                    {{-- 2. Budget --}}
                                    <td data-col-key="ad_set_budget">
                                        @if ($budgetText)
                                            <span style="color:#e5d8d2;">{{ $budgetText }}</span>
                                        @else
                                            <span class="laleen-dash">—</span>
                                        @endif
                                    </td>

                                    {{-- 3. Spend --}}
                                    <td class="text-end laleen-num" data-col-key="amount_spent">
                                        @if ($row->amount_spent !== null)
                                            <div class="fw-semibold" style="color:#f8efe6;">
                                                {{ $rowSym }}{{ number_format((float) $row->amount_spent, 2) }}
                                            </div>
                                            @if ($rowAcc !== $rowLoc && $row->amount_spent_local !== null)
                                                <div class="laleen-row-sub">{{ number_format((float) $row->amount_spent_local, 2) }} {{ $rowLoc }}</div>
                                            @endif
                                        @elseif ($row->est_amount_spent !== null)
                                            <div class="fw-semibold" style="color:#d4a373;" title="Estimated from Impressions × CPM">
                                                ~{{ $rowSym }}{{ number_format((float) $row->est_amount_spent, 2) }}
                                            </div>
                                            @if ($rowAcc !== $rowLoc && $row->est_amount_spent_local !== null)
                                                <div class="laleen-row-sub">~{{ number_format((float) $row->est_amount_spent_local, 2) }} {{ $rowLoc }}</div>
                                            @endif
                                        @else
                                            <span class="laleen-dash">—</span>
                                        @endif
                                    </td>

                                    {{-- 4. Results --}}
                                    <td class="text-end laleen-num" data-col-key="results_count">
                                        @if ($row->results_count !== null)
                                            <span class="fw-semibold" style="color:#6ee7b7;">{{ number_format((int) $row->results_count) }}</span>
                                        @else
                                            <span class="laleen-dash">—</span>
                                        @endif
                                    </td>

                                    {{-- 5. Result Type --}}
                                    <td data-col-key="result_indicator">
                                        @if ($resultTypeLabel)
                                            <span class="laleen-mini-tag is-gold" title="{{ $row->result_indicator }}">{{ $resultTypeLabel }}</span>
                                        @else
                                            <span class="laleen-dash">—</span>
                                        @endif
                                    </td>

                                    {{-- 6. Cost / Result --}}
                                    <td class="text-end laleen-num" data-col-key="cost_per_result">
                                        <span style="color:#f8efe6;">{{ $fmtMoney($row->cost_per_result, $rowSym) }}</span>
                                    </td>

                                    {{-- 7. Reach --}}
                                    <td class="text-end laleen-num" data-col-key="reach">
                                        <span style="color:#f8efe6;">{{ $fmtInt($row->reach) }}</span>
                                    </td>

                                    {{-- 8. Impressions --}}
                                    <td class="text-end laleen-num" data-col-key="impressions">
                                        <span style="color:#f8efe6;">{{ $fmtInt($row->impressions) }}</span>
                                    </td>

                                    {{-- 9. Frequency --}}
                                    <td class="text-end laleen-num" data-col-key="frequency">
                                        <span style="color:#f8efe6;">{{ $row->frequency !== null ? number_format((float) $row->frequency, 2) : '—' }}</span>
                                    </td>

                                    {{-- 10. CPM --}}
                                    <td class="text-end laleen-num" data-col-key="cpm">
                                        <span style="color:#f8efe6;">{{ $fmtMoney($row->cpm, $rowSym) }}</span>
                                    </td>

                                    {{-- 11. Link Clicks --}}
                                    <td class="text-end laleen-num" data-col-key="link_clicks">
                                        <span style="color:#f8efe6;">{{ $fmtInt($row->link_clicks) }}</span>
                                    </td>

                                    {{-- 12. CPC (Link) --}}
                                    <td class="text-end laleen-num" data-col-key="cpc">
                                        <span style="color:#f8efe6;">{{ $fmtMoney($row->cpc, $rowSym) }}</span>
                                    </td>

                                    {{-- 13. CTR (Link) --}}
                                    <td class="text-end laleen-num" data-col-key="ctr">
                                        <span style="color:#f8efe6;">{{ $fmtPct($row->ctr) }}</span>
                                    </td>

                                    {{-- 14. Clicks (All) --}}
                                    <td class="text-end laleen-num" data-col-key="clicks_all">
                                        <span style="color:#f8efe6;">{{ $fmtInt($row->clicks_all) }}</span>
                                    </td>

                                    {{-- 15. CTR (All) --}}
                                    <td class="text-end laleen-num" data-col-key="ctr_all">
                                        <span style="color:#f8efe6;">{{ $fmtPct($row->ctr_all) }}</span>
                                    </td>

                                    {{-- 16. CPC (All) --}}
                                    <td class="text-end laleen-num" data-col-key="cpc_all">
                                        <span style="color:#f8efe6;">{{ $fmtMoney($row->cpc_all, $rowSym) }}</span>
                                    </td>

                                    {{-- 17. Shop Clicks --}}
                                    <td class="text-end laleen-num" data-col-key="shop_clicks">
                                        <span style="color:#f8efe6;">{{ $fmtInt($row->shop_clicks) }}</span>
                                    </td>

                                    {{-- 18. Landing Page Views --}}
                                    <td class="text-end laleen-num" data-col-key="landing_page_views">
                                        <span style="color:#f8efe6;">{{ $fmtInt($row->landing_page_views) }}</span>
                                    </td>

                                    {{-- 19. Cost / LPV --}}
                                    <td class="text-end laleen-num" data-col-key="cost_per_lpv">
                                        <span style="color:#f8efe6;">{{ $fmtMoney($row->cost_per_lpv, $rowSym) }}</span>
                                    </td>

                                    {{-- 20. Initial Results --}}
                                    <td class="text-end laleen-num" data-col-key="results_initial">
                                        @if ($row->results_initial !== null)
                                            <div style="color:#f8efe6;">{{ number_format((int) $row->results_initial) }}</div>
                                            @if ($initialResultTypeLabel)
                                                <div class="laleen-row-sub" title="{{ $row->results_initial_indicator }}">{{ $initialResultTypeLabel }}</div>
                                            @endif
                                        @else
                                            <span class="laleen-dash">—</span>
                                        @endif
                                    </td>

                                    {{-- 21. Attribution --}}
                                    <td data-col-key="attribution_setting">
                                        @if ($row->attribution_setting)
                                            <span class="laleen-row-sub" style="color:#d6c6bf;">{{ $row->attribution_setting }}</span>
                                        @else
                                            <span class="laleen-dash">—</span>
                                        @endif
                                    </td>

                                    {{-- 22. Ends --}}
                                    <td data-col-key="ends_at_label">
                                        @if ($row->ends_at_label)
                                            <span style="color:#e5d8d2;">{{ $row->ends_at_label }}</span>
                                        @else
                                            <span class="laleen-dash">—</span>
                                        @endif
                                    </td>

                                    @if ($hasRevenueData)
                                        <td class="text-end laleen-num" data-col-key="revenue">
                                            @if ($row->revenue !== null)
                                                <div class="fw-semibold" style="color:#6ee7b7;">{{ $rowSym }}{{ number_format((float) $row->revenue, 2) }}</div>
                                                @if ($rowAcc !== $rowLoc && $row->revenue_local !== null)
                                                    <div class="laleen-row-sub">{{ number_format((float) $row->revenue_local, 2) }} {{ $rowLoc }}</div>
                                                @endif
                                            @elseif ($row->revenue_local !== null)
                                                <div class="fw-semibold" style="color:#6ee7b7;">{{ number_format((float) $row->revenue_local, 2) }} {{ $rowLoc }}</div>
                                                <div class="laleen-row-sub">CRM Verified</div>
                                            @else
                                                <span class="laleen-dash">—</span>
                                            @endif
                                        </td>
                                        <td class="text-end laleen-num" data-col-key="roas">
                                            @if ($row->roas !== null)
                                                <span class="fw-semibold" style="color:#e5b8a8;">{{ number_format((float) $row->roas, 2) }}x</span>
                                            @else
                                                <span class="laleen-dash">—</span>
                                            @endif
                                        </td>
                                        <td class="text-end laleen-num" data-col-key="roi">
                                            @if ($row->roi !== null)
                                                <span style="color:{{ (float) $row->roi >= 0 ? '#6ee7b7' : '#fda4af' }}; font-weight:600;">
                                                    {{ (float) $row->roi > 0 ? '+' : '' }}{{ number_format((float) $row->roi, 2) }}%
                                                </span>
                                            @else
                                                <span class="laleen-dash">—</span>
                                            @endif
                                        </td>
                                        <td class="text-end laleen-num" data-col-key="cvr">
                                            <span style="color:#f8efe6;">{{ $fmtPct($row->cvr) }}</span>
                                        </td>
                                    @endif

                                    @if ($canEditMetrics)
                                        <td class="text-end no-print">
                                            <div class="d-inline-flex align-items-center gap-1" data-del-wrap="{{ $row->id }}">
                                                <button type="button" class="laleen-icon-del" data-ask-del="{{ $row->id }}" title="Remove row">
                                                    <i class="bx bx-trash"></i>
                                                </button>
                                                <form method="POST" action="{{ route('kpi.ad-metrics.destroy', $row) }}" class="d-none" data-confirm-del="{{ $row->id }}">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit" class="btn btn-sm laleen-confirm-del-pill">Remove?</button>
                                                    <button type="button" class="btn btn-sm laleen-ghost-btn py-0 px-2" data-cancel-del="{{ $row->id }}">✕</button>
                                                </form>
                                            </div>
                                        </td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr class="laleen-totals-row">
                                <td class="laleen-sticky-col">
                                    <div class="fw-bold" style="color:#f8efe6;">Totals / Blended</div>
                                    <div class="laleen-row-sub">
                                        {{ $campaignMetrics->count() }} {{ \Illuminate\Support\Str::plural('campaign', $campaignMetrics->count()) }} shown
                                    </div>
                                </td>
                                <td><span class="laleen-dash">—</span></td>
                                <td><span class="laleen-dash">—</span></td>
                                <td class="text-end laleen-num">
                                    @if (($footerSummary['spend_account'] ?? null) !== null)
                                        <div class="fw-bold" style="color:#f8efe6;">{{ $footerCurrSym }}{{ number_format((float) $footerSummary['spend_account'], 2) }}</div>
                                        @if ($accCurr !== $locCurr && ($footerSummary['spend_local'] ?? null) !== null)
                                            <div class="laleen-row-sub">{{ number_format((float) $footerSummary['spend_local'], 2) }} {{ $locCurr }}</div>
                                        @endif
                                    @else
                                        <span class="laleen-dash">—</span>
                                    @endif
                                </td>
                                <td class="text-end laleen-num fw-bold" style="color:#6ee7b7;">{{ $fmtInt($footerSummary['results_count'] ?? null) }}</td>
                                <td>
                                    @if (!empty($footerSummary['primary_result_label']))
                                        <span class="laleen-row-sub" style="color:#d4a373;">{{ $footerSummary['primary_result_label'] }}</span>
                                    @else
                                        <span class="laleen-dash">—</span>
                                    @endif
                                </td>
                                <td class="text-end laleen-num fw-bold">{{ $fmtMoney($footerSummary['cost_per_result'] ?? null, $footerCurrSym) }}</td>
                                <td class="text-end laleen-num fw-bold">{{ $fmtInt($footerSummary['reach'] ?? null) }}</td>
                                <td class="text-end laleen-num fw-bold">{{ $fmtInt($footerSummary['impressions'] ?? null) }}</td>
                                <td class="text-end laleen-num fw-bold">{{ ($footerSummary['frequency'] ?? null) !== null ? number_format((float) $footerSummary['frequency'], 2) : '—' }}</td>
                                <td class="text-end laleen-num fw-bold">{{ $fmtMoney($footerSummary['cpm'] ?? null, $footerCurrSym) }}</td>
                                <td class="text-end laleen-num fw-bold">{{ $fmtInt($footerSummary['link_clicks'] ?? null) }}</td>
                                <td class="text-end laleen-num fw-bold">{{ $fmtMoney($footerSummary['cpc'] ?? null, $footerCurrSym) }}</td>
                                <td class="text-end laleen-num fw-bold">{{ $fmtPct($footerSummary['ctr'] ?? null) }}</td>
                                <td class="text-end laleen-num fw-bold">{{ $fmtInt($footerSummary['clicks_all'] ?? null) }}</td>
                                <td class="text-end laleen-num fw-bold">{{ $fmtPct($footerSummary['ctr_all'] ?? null) }}</td>
                                <td class="text-end laleen-num fw-bold">{{ $fmtMoney($footerSummary['cpc_all'] ?? null, $footerCurrSym) }}</td>
                                <td class="text-end laleen-num fw-bold">{{ $fmtInt($footerSummary['shop_clicks'] ?? null) }}</td>
                                <td class="text-end laleen-num fw-bold">{{ $fmtInt($footerSummary['landing_page_views'] ?? null) }}</td>
                                <td class="text-end laleen-num fw-bold">{{ $fmtMoney($footerSummary['cost_per_lpv'] ?? null, $footerCurrSym) }}</td>
                                <td class="text-end laleen-num fw-bold">{{ $fmtInt($footerSummary['results_initial'] ?? null) }}</td>
                                <td><span class="laleen-dash">—</span></td>
                                <td><span class="laleen-dash">—</span></td>
                                @if ($hasRevenueData)
                                    <td class="text-end laleen-num fw-bold" style="color:#6ee7b7;">{{ $fmtMoney($footerSummary['revenue_account'] ?? null, $footerCurrSym) }}</td>
                                    <td class="text-end laleen-num fw-bold" style="color:#e5b8a8;">{{ ($footerSummary['roas'] ?? null) !== null ? (number_format((float) $footerSummary['roas'], 2) . 'x') : '—' }}</td>
                                    <td class="text-end laleen-num fw-bold">{{ ($footerSummary['roi'] ?? null) !== null ? ((float) $footerSummary['roi'] > 0 ? '+' : '') . number_format((float) $footerSummary['roi'], 1) . '%' : '—' }}</td>
                                    <td class="text-end laleen-num fw-bold">{{ $fmtPct($footerSummary['cvr'] ?? null) }}</td>
                                @endif
                                @if ($canEditMetrics)
                                    <td class="no-print"></td>
                                @endif
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        @endif
    @endif
</div>

<style>
    .laleen-surface-card,
    .laleen-kpi-tile,
    .laleen-ad-modal {
        background: linear-gradient(180deg, #22161b 0%, #150e12 100%);
        border: 1px solid rgba(229, 184, 168, 0.14);
        border-radius: 16px;
        color: #f8efe6;
    }

    .laleen-num {
        font-variant-numeric: tabular-nums;
    }

    .laleen-dash {
        color: rgba(184, 162, 154, 0.45);
    }

    .laleen-snapshot-badge {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 5px 12px;
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.03);
        border: 1px solid rgba(229, 184, 168, 0.14);
        font-size: 0.78rem;
        color: #b8a29a;
    }

    .laleen-seg-toggle {
        display: inline-flex;
        align-items: center;
        padding: 3px;
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.03);
        border: 1px solid rgba(229, 184, 168, 0.16);
        gap: 2px;
    }

    .laleen-seg-btn {
        display: inline-flex;
        align-items: center;
        padding: 4px 12px;
        border-radius: 999px;
        font-size: 0.76rem;
        font-weight: 600;
        color: #b8a29a;
        text-decoration: none;
        white-space: nowrap;
        transition: all 0.15s ease;
    }
    .laleen-seg-btn:hover {
        color: #f8efe6;
    }
    .laleen-seg-btn.is-active {
        background: linear-gradient(135deg, rgba(217, 143, 131, 0.28), rgba(212, 163, 115, 0.16));
        color: #f8efe6;
        border: 1px solid rgba(229, 184, 168, 0.34);
    }

    .laleen-branch-pill-select {
        background-color: #181014 !important;
        border: 1px solid rgba(229, 184, 168, 0.2) !important;
        color: #e5b8a8 !important;
        border-radius: 999px !important;
        padding: 4px 30px 4px 12px !important;
        font-size: 0.78rem !important;
        font-weight: 500;
        cursor: pointer;
    }

    .laleen-quiet-empty {
        padding: 28px 20px;
        text-align: center;
        color: #b8a29a;
        font-size: 0.88rem;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
    }

    .laleen-rose-btn {
        background: linear-gradient(135deg, #d98f83 0%, #c4776b 100%);
        color: #180f13 !important;
        font-weight: 600;
        border: none;
        border-radius: 10px;
        padding: 7px 15px;
        transition: opacity 0.15s ease;
    }
    .laleen-rose-btn:hover {
        opacity: 0.92;
        color: #180f13 !important;
    }

    .laleen-ghost-btn {
        background: rgba(255, 255, 255, 0.04);
        color: #e5b8a8 !important;
        border: 1px solid rgba(229, 184, 168, 0.2);
        border-radius: 10px;
        font-weight: 500;
    }
    .laleen-ghost-btn:hover {
        background: rgba(229, 184, 168, 0.12);
    }

    .laleen-label {
        font-size: 0.75rem;
        font-weight: 600;
        color: #b8a29a;
    }

    .laleen-input {
        background-color: #120b0f !important;
        border: 1px solid rgba(229, 184, 168, 0.18) !important;
        color: #f8efe6 !important;
        border-radius: 9px;
    }
    .laleen-input:focus {
        border-color: #d98f83 !important;
        box-shadow: 0 0 0 2px rgba(217, 143, 131, 0.18) !important;
    }

    .laleen-live-fx-pill {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        min-height: 31px;
        padding: 4px 11px;
        border-radius: 9px;
        background: rgba(255, 255, 255, 0.03);
        border: 1px solid rgba(229, 184, 168, 0.16);
        font-size: 0.78rem;
        color: #e5b8a8;
        white-space: nowrap;
    }
    .laleen-fx-dot {
        width: 6px;
        height: 6px;
        border-radius: 999px;
        background: #6ee7b7;
        flex-shrink: 0;
    }
    .laleen-fx-bare-input {
        width: 62px;
        background: transparent;
        border: none;
        border-bottom: 1px dashed rgba(229, 184, 168, 0.35);
        color: #f8efe6;
        font-weight: 600;
        font-size: 0.79rem;
        text-align: center;
        padding: 0 2px;
        outline: none;
    }
    .laleen-fx-bare-input:focus {
        border-bottom-color: #d98f83;
    }

    .laleen-kpi-tile {
        padding: 15px 18px;
    }
    .laleen-kpi-label {
        font-size: 0.75rem;
        font-weight: 600;
        color: #b8a29a;
    }
    .laleen-kpi-value {
        font-size: 1.42rem;
        font-weight: 700;
        color: #f8efe6;
        line-height: 1.2;
    }
    .laleen-kpi-value small {
        font-size: 0.78rem;
        font-weight: 600;
        color: #d4a373;
    }
    .laleen-kpi-sub {
        font-size: 0.75rem;
        color: #b8a29a;
        margin-top: 5px;
        line-height: 1.45;
    }

    .laleen-curr-pill {
        font-size: 0.64rem;
        font-weight: 700;
        letter-spacing: 0.06em;
        padding: 2px 7px;
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.05);
        border: 1px solid rgba(229, 184, 168, 0.16);
        color: #b8a29a;
    }

    .laleen-est-pill {
        font-size: 0.67rem;
        font-weight: 600;
        padding: 2px 8px;
        border-radius: 999px;
        background: rgba(212, 163, 115, 0.16);
        color: #d4a373;
    }

    .laleen-delivery-pill {
        display: inline-flex;
        align-items: center;
        font-size: 0.67rem;
        font-weight: 600;
        padding: 1px 7px;
        border-radius: 999px;
        white-space: nowrap;
    }
    .laleen-delivery-pill.is-active {
        background: rgba(110, 231, 183, 0.14);
        border: 1px solid rgba(110, 231, 183, 0.34);
        color: #6ee7b7;
    }
    .laleen-delivery-pill.is-inactive {
        background: rgba(255, 255, 255, 0.05);
        border: 1px solid rgba(255, 255, 255, 0.12);
        color: #a38e87;
    }
    .laleen-delivery-pill.is-completed {
        background: rgba(212, 163, 115, 0.15);
        border: 1px solid rgba(212, 163, 115, 0.3);
        color: #d4a373;
    }
    .laleen-delivery-pill.is-muted {
        background: rgba(255, 255, 255, 0.04);
        color: #b8a29a;
    }

    .laleen-metrics-scroll {
        overflow-x: auto;
        -webkit-overflow-scrolling: touch;
        scrollbar-color: rgba(229, 184, 168, 0.32) #150e12;
        scrollbar-width: thin;
    }

    .laleen-metrics-table th {
        background-color: #1c1216;
        color: #b8a29a;
        font-size: 0.72rem;
        font-weight: 600;
        letter-spacing: 0.02em;
        border-bottom: 1px solid rgba(255, 255, 255, 0.07);
        padding: 11px 12px;
        white-space: nowrap;
    }
    .laleen-metrics-table td {
        padding: 11px 12px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.05);
        vertical-align: middle;
        white-space: nowrap;
        background-color: #181014;
        font-size: 0.84rem;
    }
    .laleen-metrics-table tbody tr.is-muted-row td {
        opacity: 0.68;
    }
    .laleen-metrics-table tbody tr:hover td {
        background-color: #22171c;
        opacity: 1;
    }

    .laleen-metrics-table tfoot tr.laleen-totals-row td {
        background-color: #201419 !important;
        border-top: 1px solid rgba(229, 184, 168, 0.28);
        border-bottom: none;
        color: #f8efe6;
        padding: 13px 12px;
    }

    /* Solid opaque sticky Campaign column — prevents horizontal bleed-through */
    .laleen-metrics-table th.laleen-sticky-col {
        position: sticky;
        left: 0;
        z-index: 4;
        background-color: #1c1216 !important;
        border-right: 1px solid rgba(229, 184, 168, 0.16);
        box-shadow: 6px 0 14px rgba(0, 0, 0, 0.36);
    }
    .laleen-metrics-table td.laleen-sticky-col {
        position: sticky;
        left: 0;
        z-index: 3;
        background-color: #181014 !important;
        border-right: 1px solid rgba(229, 184, 168, 0.16);
        box-shadow: 6px 0 14px rgba(0, 0, 0, 0.36);
    }
    .laleen-metrics-table tbody tr:hover td.laleen-sticky-col {
        background-color: #22171c !important;
    }
    .laleen-metrics-table tfoot tr.laleen-totals-row td.laleen-sticky-col {
        background-color: #201419 !important;
        z-index: 4;
    }

    .laleen-row-sub {
        font-size: 0.71rem;
        color: #b8a29a;
    }
    .laleen-mini-tag {
        font-size: 0.67rem;
        padding: 1px 7px;
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.06);
        color: #e5b8a8;
    }
    .laleen-mini-tag.is-gold {
        background: rgba(212, 163, 115, 0.15);
        color: #d4a373;
    }

    .laleen-icon-del {
        background: transparent;
        border: none;
        color: #b8a29a;
        padding: 4px 6px;
        border-radius: 6px;
    }
    .laleen-icon-del:hover {
        color: #fda4af;
        background: rgba(253, 164, 175, 0.1);
    }
    .laleen-confirm-del-pill {
        background: rgba(253, 164, 175, 0.18);
        color: #fda4af;
        border: 1px solid rgba(253, 164, 175, 0.35);
        font-size: 0.72rem;
        padding: 2px 8px;
        border-radius: 999px;
    }

    .laleen-ad-modal-header {
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        padding: 16px 22px;
    }
    .laleen-ad-modal-footer {
        border-top: 1px solid rgba(255, 255, 255, 0.06);
        padding: 12px 22px;
    }

    .laleen-dropzone {
        border: 1px dashed rgba(229, 184, 168, 0.3);
        border-radius: 12px;
        padding: 28px 18px;
        text-align: center;
        cursor: pointer;
        background: rgba(255, 255, 255, 0.02);
        transition: border-color 0.15s ease, background 0.15s ease;
    }
    .laleen-dropzone:hover,
    .laleen-dropzone.is-dragover {
        border-color: #d98f83;
        background: rgba(217, 143, 131, 0.06);
    }
    .laleen-link-accent {
        color: #e5b8a8;
        text-decoration: underline;
    }

    .laleen-file-chip {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 5px 12px;
        border-radius: 999px;
        background: rgba(229, 184, 168, 0.12);
        color: #f8efe6;
        font-size: 0.8rem;
    }
    .laleen-chip-remove {
        background: transparent;
        border: none;
        color: #fda4af;
        font-size: 1rem;
        line-height: 1;
        padding: 0 2px;
    }

    .laleen-inline-alert {
        padding: 10px 14px;
        border-radius: 10px;
        font-size: 0.83rem;
    }
    .laleen-inline-alert.is-err {
        background: rgba(253, 164, 175, 0.12);
        color: #fda4af;
        border: 1px solid rgba(253, 164, 175, 0.28);
    }
    .laleen-inline-alert.is-ok {
        background: rgba(110, 231, 183, 0.12);
        color: #6ee7b7;
        border: 1px solid rgba(110, 231, 183, 0.28);
    }

    @media print {
        .no-print {
            display: none !important;
        }
        .laleen-surface-card,
        .laleen-kpi-tile {
            background: #ffffff !important;
            color: #111111 !important;
            border: 1px solid #dddddd !important;
        }
        .laleen-kpi-value,
        .laleen-metrics-table td,
        .laleen-metrics-table th {
            color: #111111 !important;
            background: #ffffff !important;
        }
        .laleen-metrics-table th.laleen-sticky-col,
        .laleen-metrics-table td.laleen-sticky-col {
            position: static !important;
            background: #ffffff !important;
            box-shadow: none !important;
        }
    }
</style>

<script>
(function () {
    document.addEventListener('DOMContentLoaded', () => {
        document.querySelectorAll('[data-ask-del]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const id = btn.getAttribute('data-ask-del');
                btn.classList.add('d-none');
                document.querySelector(`[data-confirm-del="${id}"]`)?.classList.remove('d-none');
            });
        });

        document.querySelectorAll('[data-cancel-del]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const id = btn.getAttribute('data-cancel-del');
                document.querySelector(`[data-confirm-del="${id}"]`)?.classList.add('d-none');
                document.querySelector(`[data-ask-del="${id}"]`)?.classList.remove('d-none');
            });
        });
    });
})();
</script>
