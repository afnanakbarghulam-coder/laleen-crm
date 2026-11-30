@extends('layouts.app')
@section('title', 'Qualified Inbound Queries — Content')

@section('content')
@php
    $pInbound = $scorecard['pillars']['inbound_queries'];
    $specialistIdVal = $selectedSpecialist?->id;

    $platformUrl = static function (string $plat) use ($baseQuery): string {
        $params = $baseQuery;
        if ($plat !== 'all') {
            $params['platform'] = $plat;
        }
        return route('kpi.social-media.inbound-queries', $params);
    };
@endphp

<div class="sm-canvas" x-data="{ modalOpen: {{ ($canLogSpecialistWork && $errors->any()) ? 'true' : 'false' }} }" @keydown.escape.window="modalOpen = false">
    {{-- Top Header --}}
    <header class="sm-header">
        <div>
            <a href="{{ route('kpi.social-media.index', $baseQuery) }}" class="sm-back-link">
                <i class="bx bx-left-arrow-alt"></i> Content
            </a>
            <h1 class="sm-display-title">Qualified Inbound Queries</h1>
            <p class="sm-subtitle">
                Log organic WhatsApp link clicks and DM booking handoffs across Instagram, TikTok, and Facebook.
            </p>
        </div>

        <div class="sm-header-actions">
            <form method="GET" action="{{ route('kpi.social-media.inbound-queries') }}" class="d-flex align-items-center gap-2 m-0">
                @if ($platformFilter !== 'all')
                    <input type="hidden" name="platform" value="{{ $platformFilter }}">
                @endif
                @if ($canManage && $specialists->count() > 1)
                    <select name="specialist" class="form-select sm-control sm-control-compact" onchange="this.form.submit()" aria-label="Select Specialist">
                        @foreach ($specialists as $sp)
                            <option value="{{ $sp->id }}" {{ $specialistIdVal === $sp->id ? 'selected' : '' }}>{{ $sp->name }}</option>
                        @endforeach
                    </select>
                @elseif ($canManage && $specialistIdVal)
                    <input type="hidden" name="specialist" value="{{ $specialistIdVal }}">
                @endif
                <input type="month" name="month" value="{{ $selectedMonth }}" class="form-control sm-control sm-control-compact" onchange="this.form.submit()" aria-label="Select Month">
            </form>

            @if ($canLogSpecialistWork)
                <button type="button" class="sm-btn-primary" @click="modalOpen = true">
                    <i class="bx bx-plus"></i> Log Queries
                </button>
            @endif
        </div>
    </header>

    {{-- Operational Stat Strip --}}
    <section class="sm-stat-strip" aria-label="Inbound Queries Summary">
        <div class="sm-stat-cell">
            <div class="sm-stat-label">Total Inquiries</div>
            <div class="sm-stat-value sm-num">{{ number_format((int) $pInbound['total_qualified']) }}</div>
            <div class="sm-stat-sub">logged in {{ $scorecard['month_label'] }}</div>
        </div>
        <div class="sm-stat-cell">
            <div class="sm-stat-label">WhatsApp vs. DM</div>
            <div class="sm-stat-value sm-num" style="font-size: 1.3rem; padding-top: 3px;">
                {{ number_format((int) $pInbound['whatsapp_link_clicks']) }} WA &middot; {{ number_format((int) $pInbound['dm_handoffs']) }} DM
            </div>
            <div class="sm-stat-sub">link clicks &amp; chat handoffs</div>
        </div>
        <div class="sm-stat-cell">
            <div class="sm-stat-label">Platform Split</div>
            <div class="sm-stat-value sm-num" style="font-size: 1.25rem; padding-top: 4px;">
                IG {{ number_format($pInbound['platforms']['instagram']['total']) }}
                &middot; TT {{ number_format($pInbound['platforms']['tiktok']['total']) }}
                &middot; FB {{ number_format($pInbound['platforms']['facebook']['total']) }}
            </div>
            <div class="sm-stat-sub">organic channel volume</div>
        </div>
    </section>

    {{-- Clean Data Table Surface --}}
    <section class="sm-table-surface">
        <div class="sm-toolbar">
            <div class="sm-filter-group" role="navigation" aria-label="Filter by platform">
                <a href="{{ $platformUrl('all') }}" class="sm-filter-pill {{ $platformFilter === 'all' ? 'is-active' : '' }}">All</a>
                @foreach ($platforms as $pKey => $pLabel)
                    <a href="{{ $platformUrl($pKey) }}" class="sm-filter-pill {{ $platformFilter === $pKey ? 'is-active' : '' }}">
                        {{ $pLabel }} ({{ number_format($pInbound['platforms'][$pKey]['total'] ?? 0) }})
                    </a>
                @endforeach
            </div>

            <span class="sm-muted sm-num">
                {{ $filteredInboundQueries->count() }} {{ \Illuminate\Support\Str::plural('entry', $filteredInboundQueries->count()) }}
            </span>
        </div>

        @if ($filteredInboundQueries->isNotEmpty())
            <div class="table-responsive">
                <table class="sm-table">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Platform</th>
                            <th class="text-end">WhatsApp Clicks</th>
                            <th class="text-end">DM Handoffs</th>
                            <th class="text-end">Total Qualified</th>
                            <th>Notes</th>
                            @if ($canLogSpecialistWork)
                                <th class="text-end" style="width: 56px;"></th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($filteredInboundQueries as $q)
                            <tr>
                                <td class="sm-num">{{ $q->log_date?->format('d M Y') }}</td>
                                <td><span class="sm-chip">{{ $platforms[$q->platform] ?? ucfirst($q->platform) }}</span></td>
                                <td class="text-end sm-num">{{ number_format($q->whatsapp_link_clicks) }}</td>
                                <td class="text-end sm-num">{{ number_format($q->dm_handoffs) }}</td>
                                <td class="text-end sm-num" style="font-weight: 600; color: #6ee7b7;">{{ number_format($q->total_qualified) }}</td>
                                <td class="sm-muted">{{ $q->notes ?: '—' }}</td>
                                @if ($canLogSpecialistWork)
                                    <td class="text-end">
                                        <form method="POST" action="{{ route('kpi.social-media.inbound-queries.destroy', $q) }}" class="m-0" onsubmit="return confirm('Delete this inbound query log?')">
                                            @csrf
                                            @method('DELETE')
                                            <input type="hidden" name="return_platform" value="{{ $platformFilter }}">
                                            <button type="submit" class="sm-del-btn" title="Delete" aria-label="Delete inbound query log">
                                                <i class="bx bx-trash"></i>
                                            </button>
                                        </form>
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <div class="sm-empty">
                <p class="sm-empty-title">No inbound queries logged</p>
                <p class="sm-empty-desc">
                    Record organic WhatsApp link clicks and DM booking handoffs from Instagram, TikTok, and Facebook for {{ $scorecard['month_label'] }}.
                </p>
                @if ($canLogSpecialistWork)
                    <button type="button" class="sm-btn-ghost" @click="modalOpen = true">
                        <i class="bx bx-plus"></i> Log Queries
                    </button>
                @endif
            </div>
        @endif
    </section>

    {{-- Alpine.js Modal --}}
    @if ($canLogSpecialistWork)
        <template x-teleport="body">
            <div
                id="logInboundQueryModal"
                class="sm-modal-backdrop"
                x-show="modalOpen"
                x-cloak
                x-transition.opacity.duration.150ms
                @click.self="modalOpen = false"
                role="dialog"
                aria-modal="true"
                aria-labelledby="logInboundQueryTitle"
            >
                <div class="sm-modal-panel" @click.stop>
                    <div class="sm-modal-head">
                        <div>
                            <h3 class="sm-modal-title" id="logInboundQueryTitle">Log Qualified Inbound Queries</h3>
                            <p class="sm-modal-sub">Add daily or weekly organic WhatsApp link clicks and DM handoffs.</p>
                        </div>
                        <button type="button" class="sm-modal-close" @click="modalOpen = false" aria-label="Close">
                            <i class="bx bx-x"></i>
                        </button>
                    </div>

                    <form method="POST" action="{{ route('kpi.social-media.inbound-queries.store') }}">
                        @csrf
                        <input type="hidden" name="return_platform" value="{{ $platformFilter }}">
                        @if ($specialistIdVal)
                            <input type="hidden" name="specialist_id" value="{{ $specialistIdVal }}">
                        @endif

                        <div class="sm-modal-body">
                            @if ($errors->any())
                                <div class="sm-alert-error">{{ $errors->first() }}</div>
                            @endif

                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label class="sm-field-lbl" for="iq_date">Log Date</label>
                                    <input id="iq_date" type="date" name="log_date" value="{{ old('log_date', $todayQatar) }}" class="form-control sm-control" required>
                                </div>
                                <div class="col-md-6">
                                    <label class="sm-field-lbl" for="iq_platform">Platform</label>
                                    <select id="iq_platform" name="platform" class="form-select sm-control" required>
                                        @foreach ($platforms as $pKey => $pLabel)
                                            <option value="{{ $pKey }}" {{ old('platform', $platformFilter !== 'all' ? $platformFilter : 'instagram') === $pKey ? 'selected' : '' }}>{{ $pLabel }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-md-6">
                                    <label class="sm-field-lbl" for="iq_clicks">WhatsApp Link Clicks</label>
                                    <input id="iq_clicks" type="number" name="whatsapp_link_clicks" min="0" value="{{ old('whatsapp_link_clicks', 0) }}" class="form-control sm-control" required>
                                </div>
                                <div class="col-md-6">
                                    <label class="sm-field-lbl" for="iq_dms">DM Handoffs</label>
                                    <input id="iq_dms" type="number" name="dm_handoffs" min="0" value="{{ old('dm_handoffs', 0) }}" class="form-control sm-control" required>
                                </div>
                                <div class="col-12">
                                    <label class="sm-field-lbl" for="iq_notes">Notes</label>
                                    <textarea id="iq_notes" name="notes" rows="2" placeholder="e.g. Bio link clicks + story swipe-ups..." class="form-control sm-control">{{ old('notes') }}</textarea>
                                </div>
                            </div>
                        </div>

                        <div class="sm-modal-foot">
                            <button type="button" class="sm-btn-ghost" @click="modalOpen = false">Cancel</button>
                            <button type="submit" class="sm-btn-primary">Save Queries</button>
                        </div>
                    </form>
                </div>
            </div>
        </template>
    @endif
</div>

@include('kpi.social-media.partials._styles')
@endsection
