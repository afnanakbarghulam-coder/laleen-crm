@extends('layouts.app')
@section('title', 'DM & Comment Management · Social Media Management')

@section('content')
@php
    $pDm = $scorecard['pillars']['dm_management'];
    $checks = $scorecard['records']['dm_checks'];
    $specialistIdVal = $selectedAgent?->id;
    $oldPlatforms = (array) old('platforms_checked', ['instagram', 'tiktok', 'facebook']);
@endphp

<div class="sm-canvas" x-data="{ modalOpen: {{ ($canManage && $errors->any()) ? 'true' : 'false' }} }" @keydown.escape.window="modalOpen = false">
    {{-- Top Header --}}
    <header class="sm-header">
        <div>
            <a href="{{ route('marketing.social-media-management.index', $smmBaseQuery ?? $baseQuery) }}" class="sm-back-link">
                <i class="bx bx-left-arrow-alt"></i> Social Media Management
            </a>
            <h1 class="sm-display-title">DM &amp; Comment Management</h1>
            <p class="sm-subtitle">
                Track twice-weekly 15-minute response checks and 100% WhatsApp routing across IG, TikTok, and Facebook.
            </p>
        </div>

        <div class="sm-header-actions">
            <form method="GET" action="{{ route('kpi.social-media.dm-management') }}" class="d-flex align-items-center gap-2 m-0">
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

            @if ($canManage)
                <button type="button" class="sm-btn-primary" @click="modalOpen = true">
                    <i class="bx bx-plus"></i> Log Spot Check
                </button>
            @endif
        </div>
    </header>

    {{-- Operational Stat Strip --}}
    <section class="sm-stat-strip" aria-label="DM & Comment Summary">
        <div class="sm-stat-cell">
            <div class="sm-stat-label">Spot Checks</div>
            <div class="sm-stat-value sm-num">{{ number_format((int) $pDm['total_checks']) }}</div>
            <div class="sm-stat-sub sm-num">{{ $pDm['passed_checks'] }} passed in {{ $scorecard['month_label'] }}</div>
        </div>
        <div class="sm-stat-cell">
            <div class="sm-stat-label">&le;15 Min Response</div>
            <div class="sm-stat-value sm-num">
                {{ number_format((int) $pDm['within_15_min_count']) }}@if ($pDm['total_checks'] > 0) <small>/ {{ number_format((int) $pDm['total_checks']) }}</small>@endif
            </div>
            <div class="sm-stat-sub">checks meeting 15-minute reply window</div>
        </div>
        <div class="sm-stat-cell">
            <div class="sm-stat-label">WhatsApp Routing</div>
            <div class="sm-stat-value sm-num">
                {{ number_format((int) $pDm['whatsapp_100_count']) }}@if ($pDm['total_checks'] > 0) <small>/ {{ number_format((int) $pDm['total_checks']) }}</small>@endif
            </div>
            <div class="sm-stat-sub">100% booking handoff compliance</div>
        </div>
    </section>

    {{-- Clean Data Table --}}
    <section class="sm-table-surface">
        @if ($checks->isNotEmpty())
            <div class="table-responsive">
                <table class="sm-table">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Platforms</th>
                            <th>&le;15 Min SLA</th>
                            <th>100% WA Route</th>
                            <th>Result</th>
                            <th>Notes</th>
                            <th>Checked By</th>
                            @if ($canManage)
                                <th class="text-end" style="width: 56px;"></th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($checks as $chk)
                            <tr>
                                <td class="sm-num">{{ $chk->check_date?->format('d M Y') }}</td>
                                <td>
                                    @foreach ($chk->normalizedPlatforms() as $pl)
                                        <span class="sm-chip me-1">{{ $platforms[$pl] ?? ucfirst($pl) }}</span>
                                    @endforeach
                                </td>
                                <td style="color: {{ $chk->replied_within_15_min ? '#6ee7b7' : '#fda4af' }};">
                                    {{ $chk->replied_within_15_min ? 'Pass' : 'Fail' }}
                                </td>
                                <td style="color: {{ $chk->routed_to_whatsapp_100 ? '#6ee7b7' : '#fda4af' }};">
                                    {{ $chk->routed_to_whatsapp_100 ? 'Pass' : 'Fail' }}
                                </td>
                                <td>
                                    <span class="sm-status-pill {{ $chk->passed ? 'is-emerald' : 'is-rose' }}">
                                        {{ $chk->passed ? 'Pass' : 'Fail' }}
                                    </span>
                                </td>
                                <td class="sm-muted">{{ $chk->notes ?: '—' }}</td>
                                <td class="sm-muted">{{ $chk->checker?->name ?: 'Admin' }}</td>
                                @if ($canManage)
                                    <td class="text-end">
                                        <form method="POST" action="{{ route('kpi.social-media.dm-checks.destroy', $chk) }}" class="m-0" onsubmit="return confirm('Delete this DM spot check?')">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="sm-del-btn" title="Delete" aria-label="Delete spot check">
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
                <p class="sm-empty-title">No DM &amp; Comment spot checks logged</p>
                <p class="sm-empty-desc">
                    Log twice-weekly spot checks verifying replies within 15 minutes and 100% WhatsApp routing for {{ $scorecard['month_label'] }}.
                </p>
                @if ($canManage)
                    <button type="button" class="sm-btn-ghost" @click="modalOpen = true">
                        <i class="bx bx-plus"></i> Log Spot Check
                    </button>
                @endif
            </div>
        @endif
    </section>

    {{-- Alpine.js Modal (Admin / Operations Manager ONLY) --}}
    @if ($canManage)
        <template x-teleport="body">
            <div
                id="logDmSpotCheckModal"
                class="sm-modal-backdrop"
                x-show="modalOpen"
                x-cloak
                x-transition.opacity.duration.150ms
                @click.self="modalOpen = false"
                role="dialog"
                aria-modal="true"
                aria-labelledby="logDmSpotCheckTitle"
            >
                <div class="sm-modal-panel" @click.stop>
                    <div class="sm-modal-head">
                        <div>
                            <h3 class="sm-modal-title" id="logDmSpotCheckTitle">Log DM &amp; Comment Spot Check</h3>
                            <p class="sm-modal-sub">Passes only when both &le;15 min reply speed and 100% WhatsApp routing are met.</p>
                        </div>
                        <button type="button" class="sm-modal-close" @click="modalOpen = false" aria-label="Close">
                            <i class="bx bx-x"></i>
                        </button>
                    </div>

                    <form method="POST" action="{{ route('kpi.social-media.dm-checks.store') }}">
                        @csrf
                        @if ($specialistIdVal)
                            <input type="hidden" name="specialist_id" value="{{ $specialistIdVal }}">
                        @endif

                        <div class="sm-modal-body">
                            @if ($errors->any())
                                <div class="sm-alert-error">{{ $errors->first() }}</div>
                            @endif

                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label class="sm-field-lbl" for="dm_date">Check Date</label>
                                    <input id="dm_date" type="date" name="check_date" value="{{ old('check_date', $todayQatar) }}" class="form-control sm-control" required>
                                </div>
                                <div class="col-md-6">
                                    <label class="sm-field-lbl">Platforms Checked</label>
                                    <div class="d-flex flex-wrap gap-3 pt-2">
                                        @foreach ($platforms as $pKey => $pLabel)
                                            <label class="sm-check-lbl">
                                                <input type="checkbox" name="platforms_checked[]" value="{{ $pKey }}" {{ in_array($pKey, $oldPlatforms, true) ? 'checked' : '' }}>
                                                <span>{{ $pLabel }}</span>
                                            </label>
                                        @endforeach
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <label class="sm-field-lbl" for="dm_15m">Replied Within 15 Min</label>
                                    <select id="dm_15m" name="replied_within_15_min" class="form-select sm-control">
                                        <option value="1" {{ old('replied_within_15_min', '1') == '1' ? 'selected' : '' }}>Pass (&le;15 min)</option>
                                        <option value="0" {{ old('replied_within_15_min') === '0' ? 'selected' : '' }}>Fail (&gt;15 min)</option>
                                    </select>
                                </div>
                                <div class="col-md-6">
                                    <label class="sm-field-lbl" for="dm_wa">100% WhatsApp Routing</label>
                                    <select id="dm_wa" name="routed_to_whatsapp_100" class="form-select sm-control">
                                        <option value="1" {{ old('routed_to_whatsapp_100', '1') == '1' ? 'selected' : '' }}>Pass (100%)</option>
                                        <option value="0" {{ old('routed_to_whatsapp_100') === '0' ? 'selected' : '' }}>Fail (Missed)</option>
                                    </select>
                                </div>
                                <div class="col-12">
                                    <label class="sm-field-lbl" for="dm_notes">Notes</label>
                                    <textarea id="dm_notes" name="notes" rows="2" placeholder="Sample messages checked or routing notes..." class="form-control sm-control">{{ old('notes') }}</textarea>
                                </div>
                            </div>
                        </div>

                        <div class="sm-modal-foot">
                            <button type="button" class="sm-btn-ghost" @click="modalOpen = false">Cancel</button>
                            <button type="submit" class="sm-btn-primary">Save Spot Check</button>
                        </div>
                    </form>
                </div>
            </div>
        </template>
    @endif
</div>

@include('kpi.social-media.partials._styles')
@endsection
