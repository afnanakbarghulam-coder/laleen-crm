@extends('layouts.app')
@section('title', 'Qualified Inbound Queries · Social Media Management')

@section('content')
@php
    $pInbound = $scorecard['pillars']['inbound_queries'];
    $specialistIdVal = $selectedAgent?->id;

    $totalQualified = (int) ($pInbound['total_qualified'] ?? 0);
    $pendingCount = (int) ($pInbound['pending_count'] ?? 0);
    $disqualifiedCount = (int) ($pInbound['disqualified_count'] ?? 0);
    $bookedCount = (int) ($pInbound['booked_count'] ?? 0);
    $bookedPct = (float) ($pInbound['booked_conversion_pct'] ?? 0.0);

    $igQualified = (int) ($pInbound['platforms']['instagram']['total'] ?? 0);
    $ttQualified = (int) ($pInbound['platforms']['tiktok']['total'] ?? 0);
    $fbQualified = (int) ($pInbound['platforms']['facebook']['total'] ?? 0);

    $filterUrl = static function (?string $plat = null, ?string $status = null) use ($baseQuery, $platformFilter, $statusFilter): string {
        $nextPlat = $plat ?? $platformFilter;
        $nextStatus = $status ?? $statusFilter;
        $params = $baseQuery;
        if ($nextPlat !== 'all') {
            $params['platform'] = $nextPlat;
        }
        if ($nextStatus !== 'all') {
            $params['status'] = $nextStatus;
        }
        return route('kpi.social-media.inbound-queries', $params);
    };

    $branchLabels = [
        'old_airport' => 'Old Airport',
        'wakrah' => 'Al Wakrah',
    ];
@endphp

<div class="sm-canvas">
    {{-- Top Header (Read-Only Automated Tracker + Open Leads CTA) --}}
    <header class="sm-header">
        <div>
            <a href="{{ route('marketing.social-media-management.index', $smmBaseQuery ?? $baseQuery) }}" class="sm-back-link">
                <i class="bx bx-left-arrow-alt"></i> Social Media Management
            </a>
            <h1 class="sm-display-title">Qualified Inbound Queries</h1>
            <p class="sm-subtitle">
                Live organic Instagram, TikTok, and Facebook inquiries auto-synced from CRM Leads as the WhatsApp team qualifies them.
            </p>
        </div>

        <div class="sm-header-actions">
            <form method="GET" action="{{ route('kpi.social-media.inbound-queries') }}" class="d-flex align-items-center gap-2 m-0">
                @if ($platformFilter !== 'all')
                    <input type="hidden" name="platform" value="{{ $platformFilter }}">
                @endif
                @if ($statusFilter !== 'all')
                    <input type="hidden" name="status" value="{{ $statusFilter }}">
                @endif
                @if ($canManage && $agents->count() > 1)
                    <select name="specialist" class="form-select sm-control sm-control-compact" onchange="this.form.submit()" aria-label="Select Agent">
                        @foreach ($agents as $sp)
                            <option value="{{ $sp->id }}" {{ $specialistIdVal === $sp->id ? 'selected' : '' }}>{{ $sp->name }}</option>
                        @endforeach
                    </select>
                @elseif ($canManage && $specialistIdVal)
                    <input type="hidden" name="specialist" value="{{ $specialistIdVal }}">
                @endif
                <input type="month" name="month" value="{{ $selectedMonth }}" class="form-control sm-control sm-control-compact" onchange="this.form.submit()" aria-label="Select Month">
            </form>

            @if ($canOpenLeadsModule)
                <a href="{{ route('leads.index', ['tab' => 'social_leads']) }}" class="sm-btn-ghost">
                    Open Social Leads <i class="bx bx-right-arrow-alt"></i>
                </a>
            @endif
        </div>
    </header>

    {{-- Top 3 Live Stat Cards (Auto-Synced From CRM Leads) --}}
    <section class="sm-stat-strip" aria-label="Qualified Inbound Queries Summary">
        <div class="sm-stat-cell">
            <div class="sm-stat-label">Qualified Queries</div>
            <div class="sm-stat-value sm-num">{{ number_format($totalQualified) }}</div>
            <div class="sm-stat-sub sm-num">{{ number_format($pendingCount) }} waiting for WhatsApp contact</div>
        </div>
        <div class="sm-stat-cell">
            <div class="sm-stat-label">Booked From Organic</div>
            <div class="sm-stat-value sm-num" style="color: {{ $bookedCount > 0 ? '#6ee7b7' : '#f8efe6' }};">
                {{ number_format($bookedCount) }}
            </div>
            <div class="sm-stat-sub sm-num">
                {{ $totalQualified > 0 ? (number_format($bookedPct, 1) . '% conversion') : 'no qualified leads yet' }}
            </div>
        </div>
        <div class="sm-stat-cell">
            <div class="sm-stat-label">Platform Split</div>
            <div class="sm-stat-value sm-num" style="font-size: 1.25rem; padding-top: 4px;">
                IG {{ number_format($igQualified) }}
                &middot; TT {{ number_format($ttQualified) }}
                &middot; FB {{ number_format($fbQualified) }}
            </div>
            <div class="sm-stat-sub">auto-synced from CRM Leads</div>
        </div>
    </section>

    {{-- Live Auto-Synced Leads Table Surface --}}
    <section class="sm-table-surface">
        <div class="sm-toolbar">
            <div class="d-flex align-items-center flex-wrap gap-3">
                {{-- Platform Filter Pills --}}
                <div class="sm-filter-group" role="navigation" aria-label="Filter by platform">
                    <a href="{{ $filterUrl('all', $statusFilter) }}" class="sm-filter-pill {{ $platformFilter === 'all' ? 'is-active' : '' }}">All</a>
                    @foreach ($platforms as $pKey => $pLabel)
                        <a href="{{ $filterUrl($pKey, $statusFilter) }}" class="sm-filter-pill {{ $platformFilter === $pKey ? 'is-active' : '' }}">
                            {{ $pLabel }}
                        </a>
                    @endforeach
                </div>

                {{-- Status Filter Pills --}}
                <div class="sm-filter-group" role="navigation" aria-label="Filter by KPI status">
                    <a href="{{ $filterUrl($platformFilter, 'all') }}" class="sm-filter-pill {{ $statusFilter === 'all' ? 'is-active' : '' }}">
                        All Statuses
                    </a>
                    <a href="{{ $filterUrl($platformFilter, 'qualified') }}" class="sm-filter-pill {{ $statusFilter === 'qualified' ? 'is-active' : '' }}">
                        Qualified ({{ number_format($totalQualified) }})
                    </a>
                    <a href="{{ $filterUrl($platformFilter, 'pending') }}" class="sm-filter-pill {{ $statusFilter === 'pending' ? 'is-active' : '' }}">
                        Pending Contact ({{ number_format($pendingCount) }})
                    </a>
                    <a href="{{ $filterUrl($platformFilter, 'disqualified') }}" class="sm-filter-pill {{ $statusFilter === 'disqualified' ? 'is-active' : '' }}">
                        Disqualified ({{ number_format($disqualifiedCount) }})
                    </a>
                </div>
            </div>

            <span class="sm-muted sm-num">
                {{ $filteredInboundQueries->count() }} {{ \Illuminate\Support\Str::plural('lead', $filteredInboundQueries->count()) }}
            </span>
        </div>

        @if ($filteredInboundQueries->isNotEmpty())
            <div class="table-responsive">
                <table class="sm-table">
                    <thead>
                        <tr>
                            <th>Date Logged</th>
                            <th>Client &amp; Phone</th>
                            <th>Platform</th>
                            <th>Branch &amp; Service</th>
                            <th>WhatsApp Team Status</th>
                            <th class="text-end">KPI Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($filteredInboundQueries as $lead)
                            @php
                                $qStatus = $lead->inbound_qualification_status ?: \App\Models\Lead::INBOUND_QUAL_PENDING;
                                $qLabel = \App\Models\Lead::INBOUND_QUAL_STATUSES[$qStatus] ?? 'Pending Contact';
                                $qPillClass = match ($qStatus) {
                                    \App\Models\Lead::INBOUND_QUAL_QUALIFIED => 'is-emerald',
                                    \App\Models\Lead::INBOUND_QUAL_DISQUALIFIED => 'is-rose',
                                    default => 'is-amber',
                                };
                                $isDuplicate = (bool) $lead->getAttribute('is_duplicate_phone');
                                $clientName = $lead->customer?->name ?: 'Client Inquiry';
                                $phoneDisplay = $lead->canonicalNormalizedPhone() ?: ($lead->phone ?: '—');
                                $servicesText = is_array($lead->service_interest)
                                    ? implode(', ', array_values(array_filter($lead->service_interest)))
                                    : '';
                                $branchDisplay = $branchLabels[$lead->branch] ?? ($lead->branch ? ucfirst(str_replace('_', ' ', $lead->branch)) : null);
                                $leadDeepLink = $canOpenLeadRow
                                    ? route('leads.index', ['tab' => 'social_leads', 'highlight_lead' => $lead->id])
                                    : null;
                                $waStatus = $lead->whatsappTeamStatusLabel();
                            @endphp
                            <tr @if ($leadDeepLink) onclick="window.location.href='{{ $leadDeepLink }}'" style="cursor: pointer;" @endif>
                                <td class="sm-num">
                                    {{ $lead->created_at ? $lead->created_at->copy()->timezone('Asia/Qatar')->format('d M Y') : '—' }}
                                </td>
                                <td>
                                    @if ($leadDeepLink)
                                        <a href="{{ $leadDeepLink }}" style="font-weight: 600; color: #f8efe6; text-decoration: none;" onclick="event.stopPropagation()">
                                            {{ $clientName }}
                                        </a>
                                    @else
                                        <div style="font-weight: 600; color: #f8efe6;">{{ $clientName }}</div>
                                    @endif
                                    <div class="sm-muted sm-num">{{ $phoneDisplay }}</div>
                                </td>
                                <td>
                                    <span class="sm-chip">{{ $lead->organicPlatformShortLabel() ?: 'Organic' }}</span>
                                </td>
                                <td>
                                    @if ($branchDisplay)
                                        <div style="color: #f8efe6;">{{ $branchDisplay }}</div>
                                    @endif
                                    <div class="sm-muted">{{ $servicesText !== '' ? \Illuminate\Support\Str::limit($servicesText, 48) : '—' }}</div>
                                </td>
                                <td>
                                    <div style="color: {{ $lead->isBookedConversion() ? '#6ee7b7' : '#f8efe6' }}; font-weight: {{ $lead->isBookedConversion() ? '600' : '500' }};">
                                        {{ $waStatus }}
                                    </div>
                                    @if ($lead->agent)
                                        <div class="sm-muted">{{ $lead->agent->name }}</div>
                                    @elseif ($qStatus === \App\Models\Lead::INBOUND_QUAL_DISQUALIFIED && filled($lead->disqualification_reason))
                                        <div class="sm-muted">{{ $lead->disqualification_reason }}</div>
                                    @endif
                                </td>
                                <td class="text-end">
                                    <div class="d-inline-flex align-items-center justify-content-end gap-2 flex-wrap">
                                        @if ($isDuplicate)
                                            <span class="sm-chip" style="color: #fcd34d; border-color: rgba(252,211,77,0.28); font-size: 0.7rem;" title="Repeat phone number in {{ $scorecard['month_label'] }} — counted once in KPI 5">
                                                Duplicate
                                            </span>
                                        @endif
                                        <span class="sm-status-pill {{ $qPillClass }}">{{ $qLabel }}</span>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <div class="sm-empty">
                <p class="sm-empty-title">No organic social leads for {{ $scorecard['month_label'] }}</p>
                <p class="sm-empty-desc">
                    Organic Instagram, TikTok, and Facebook leads logged in CRM Leads appear here automatically once contacted by the WhatsApp team.
                </p>
                @if ($canOpenLeadsModule)
                    <a href="{{ route('leads.index', ['tab' => 'social_leads']) }}" class="sm-btn-ghost">
                        Open Social Leads <i class="bx bx-right-arrow-alt"></i>
                    </a>
                @endif
            </div>
        @endif
    </section>
</div>

@include('kpi.social-media.partials._styles')
@endsection
