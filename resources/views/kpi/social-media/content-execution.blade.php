@extends('layouts.app')
@section('title', 'Graphic Posts — Content')

@section('content')
@php
    $pContent = $scorecard['pillars']['content_execution'];
    $specialistIdVal = $selectedSpecialist?->id;

    $gfxRequested = (int) ($pContent['graphics_requested'] ?? 0);
    $gfxDelivered = (int) ($pContent['graphics_on_time'] ?? 0);
    $gfxCrmUploaded = (int) ($pContent['graphic_posts_crm_uploaded'] ?? 0);

    $platformUrl = static function (string $plat) use ($baseQuery): string {
        $params = $baseQuery;
        if ($plat !== 'all') {
            $params['platform'] = $plat;
        }
        return route('kpi.social-media.content-execution', $params);
    };
@endphp

<div class="sm-canvas" x-data="{ modalOpen: {{ ($canLogSpecialistWork && $errors->any()) ? 'true' : 'false' }} }" @keydown.escape.window="modalOpen = false">
    {{-- Calm Workspace Header --}}
    <header class="sm-header">
        <div>
            <a href="{{ route('kpi.social-media.index', $baseQuery) }}" class="sm-back-link">
                <i class="bx bx-left-arrow-alt"></i> Content
            </a>
            <h1 class="sm-display-title">Graphic Posts</h1>
            <p class="sm-subtitle">
                Track on-demand offer flyers, story cards, and CRM offer graphics delivered within 48 hours.
            </p>
        </div>

        <div class="sm-header-actions">
            <form method="GET" action="{{ route('kpi.social-media.content-execution') }}" class="d-flex align-items-center gap-2 m-0">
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

            <a href="{{ route('kpi.content-calendar.index', ['month' => $selectedMonth]) }}" class="sm-btn-ghost">
                Weekly Content Calendar <i class="bx bx-right-arrow-alt"></i>
            </a>

            @if ($canLogSpecialistWork)
                <button type="button" class="sm-btn-primary" @click="modalOpen = true">
                    <i class="bx bx-plus"></i> Add Graphic Post
                </button>
            @endif
        </div>
    </header>

    {{-- Operational Stat Strip --}}
    <section class="sm-stat-strip" aria-label="Graphic Posts Summary">
        <div class="sm-stat-cell">
            <div class="sm-stat-label">Requests This Month</div>
            <div class="sm-stat-value sm-num">{{ number_format($gfxRequested) }}</div>
            <div class="sm-stat-sub">{{ $scorecard['month_label'] }} graphic requests</div>
        </div>
        <div class="sm-stat-cell">
            <div class="sm-stat-label">48h &amp; Zero-Error</div>
            <div class="sm-stat-value sm-num">
                {{ number_format($gfxDelivered) }}@if ($gfxRequested > 0) <small>/ {{ number_format($gfxRequested) }}</small>@endif
            </div>
            <div class="sm-stat-sub">delivered on time with zero revisions</div>
        </div>
        <div class="sm-stat-cell">
            <div class="sm-stat-label">Uploaded to CRM</div>
            <div class="sm-stat-value sm-num">{{ number_format($gfxCrmUploaded) }}</div>
            <div class="sm-stat-sub">attached to active offers &amp; campaigns</div>
        </div>
    </section>

    {{-- Clean Data Table Surface --}}
    <section class="sm-table-surface">
        <div class="sm-toolbar">
            <div class="sm-filter-group" role="navigation" aria-label="Filter by platform">
                <a href="{{ $platformUrl('all') }}" class="sm-filter-pill {{ $platformFilter === 'all' ? 'is-active' : '' }}">All</a>
                @foreach ($platforms as $pKey => $pLabel)
                    <a href="{{ $platformUrl($pKey) }}" class="sm-filter-pill {{ $platformFilter === $pKey ? 'is-active' : '' }}">{{ $pLabel }}</a>
                @endforeach
            </div>

            <span class="sm-muted sm-num">
                {{ $filteredContentLogs->count() }} {{ \Illuminate\Support\Str::plural('request', $filteredContentLogs->count()) }}
            </span>
        </div>

        @if ($filteredContentLogs->isNotEmpty())
            <div class="table-responsive">
                <table class="sm-table">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Graphic Request</th>
                            <th>Branch &amp; Offer</th>
                            <th class="text-center">48h Delivery</th>
                            <th class="text-center">Zero-Error</th>
                            <th class="text-center">Uploaded to CRM</th>
                            <th>Notes</th>
                            @if ($canLogSpecialistWork)
                                <th class="text-end" style="width: 56px;"></th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($filteredContentLogs as $log)
                            <tr>
                                <td class="sm-num">{{ $log->week_start?->format('d M Y') }}</td>
                                <td>
                                    <div style="font-weight: 600; color: #f8efe6;">
                                        {{ $log->title ?: ($contentTypes[$log->content_type] ?? 'Graphic Post') }}
                                    </div>
                                    <div class="sm-muted">
                                        {{ $platforms[$log->platform] ?? ucfirst($log->platform) }}
                                        @if ($log->offer_graphics_requested > 1)
                                            &middot; <span class="sm-num">{{ $log->offer_graphics_on_time_error_free }}/{{ $log->offer_graphics_requested }} delivered</span>
                                        @endif
                                    </div>
                                </td>
                                <td>
                                    <span class="sm-chip">{{ $log->branchLabel() }}</span>
                                    @if ($log->offer_label)
                                        <div class="sm-muted mt-1">{{ $log->offer_label }}</div>
                                    @endif
                                </td>
                                <td class="text-center">
                                    @if ($canLogSpecialistWork)
                                        <form method="POST" action="{{ route('kpi.social-media.content-logs.update', $log) }}" class="m-0">
                                            @csrf
                                            @method('PATCH')
                                            <input type="hidden" name="return_platform" value="{{ $platformFilter }}">
                                            <input type="hidden" name="delivered_within_48h" value="{{ $log->delivered_within_48h ? '0' : '1' }}">
                                            <button type="submit" class="sm-toggle-pill {{ $log->delivered_within_48h ? 'is-ok' : 'is-pending' }}">
                                                {{ $log->delivered_within_48h ? '✓ ≤48h' : 'Pending' }}
                                            </button>
                                        </form>
                                    @else
                                        <span class="sm-toggle-pill is-readonly {{ $log->delivered_within_48h ? 'is-ok' : 'is-pending' }}">
                                            {{ $log->delivered_within_48h ? '✓ ≤48h' : 'Pending' }}
                                        </span>
                                    @endif
                                </td>
                                <td class="text-center">
                                    @if ($canLogSpecialistWork)
                                        <form method="POST" action="{{ route('kpi.social-media.content-logs.update', $log) }}" class="m-0">
                                            @csrf
                                            @method('PATCH')
                                            <input type="hidden" name="return_platform" value="{{ $platformFilter }}">
                                            <input type="hidden" name="zero_error_accuracy" value="{{ $log->zero_error_accuracy ? '0' : '1' }}">
                                            <button type="submit" class="sm-toggle-pill {{ $log->zero_error_accuracy ? 'is-ok' : 'is-pending' }}">
                                                {{ $log->zero_error_accuracy ? '✓ Error-Free' : 'Needs Fix' }}
                                            </button>
                                        </form>
                                    @else
                                        <span class="sm-toggle-pill is-readonly {{ $log->zero_error_accuracy ? 'is-ok' : 'is-pending' }}">
                                            {{ $log->zero_error_accuracy ? '✓ Error-Free' : 'Needs Fix' }}
                                        </span>
                                    @endif
                                </td>
                                <td class="text-center">
                                    @if ($canLogSpecialistWork)
                                        <form method="POST" action="{{ route('kpi.social-media.content-logs.update', $log) }}" class="m-0">
                                            @csrf
                                            @method('PATCH')
                                            <input type="hidden" name="return_platform" value="{{ $platformFilter }}">
                                            <input type="hidden" name="uploaded_to_crm" value="{{ $log->uploaded_to_crm ? '0' : '1' }}">
                                            <button type="submit" class="sm-toggle-pill {{ $log->uploaded_to_crm ? 'is-ok' : 'is-pending' }}">
                                                {{ $log->uploaded_to_crm ? '✓ Uploaded' : 'Not Yet' }}
                                            </button>
                                        </form>
                                    @else
                                        <span class="sm-toggle-pill is-readonly {{ $log->uploaded_to_crm ? 'is-ok' : 'is-pending' }}">
                                            {{ $log->uploaded_to_crm ? '✓ Uploaded' : 'Not Yet' }}
                                        </span>
                                    @endif
                                </td>
                                <td class="sm-muted">{{ $log->notes ?: '—' }}</td>
                                @if ($canLogSpecialistWork)
                                    <td class="text-end">
                                        <form method="POST" action="{{ route('kpi.social-media.content-logs.destroy', $log) }}" class="m-0" onsubmit="return confirm('Delete this graphic post request?')">
                                            @csrf
                                            @method('DELETE')
                                            <input type="hidden" name="return_platform" value="{{ $platformFilter }}">
                                            <button type="submit" class="sm-del-btn" title="Delete" aria-label="Delete graphic post">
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
                <p class="sm-empty-title">No graphic post requests logged</p>
                <p class="sm-empty-desc">
                    Track on-demand offer flyers, story cards, and CRM offer graphics for {{ $scorecard['month_label'] }}.
                </p>
                @if ($canLogSpecialistWork)
                    <button type="button" class="sm-btn-ghost" @click="modalOpen = true">
                        <i class="bx bx-plus"></i> Add Graphic Post
                    </button>
                @endif
            </div>
        @endif
    </section>

    {{-- Alpine.js Modal --}}
    @if ($canLogSpecialistWork)
        <template x-teleport="body">
            <div
                id="logGraphicPostModal"
                class="sm-modal-backdrop"
                x-show="modalOpen"
                x-cloak
                x-transition.opacity.duration.150ms
                @click.self="modalOpen = false"
                role="dialog"
                aria-modal="true"
                aria-labelledby="logGraphicPostTitle"
            >
                <div class="sm-modal-panel" @click.stop>
                    <div class="sm-modal-head">
                        <div>
                            <h3 class="sm-modal-title" id="logGraphicPostTitle">Add Graphic Post</h3>
                            <p class="sm-modal-sub">Log an on-demand offer flyer, story card, or CRM offer graphic.</p>
                        </div>
                        <button type="button" class="sm-modal-close" @click="modalOpen = false" aria-label="Close">
                            <i class="bx bx-x"></i>
                        </button>
                    </div>

                    <form method="POST" action="{{ route('kpi.social-media.content-logs.store') }}">
                        @csrf
                        <input type="hidden" name="month_key" value="{{ $selectedMonth }}">
                        <input type="hidden" name="content_type" value="offer_graphic">
                        <input type="hidden" name="offer_graphics_requested" value="1">
                        <input type="hidden" name="return_platform" value="{{ $platformFilter }}">
                        @if ($specialistIdVal)
                            <input type="hidden" name="specialist_id" value="{{ $specialistIdVal }}">
                        @endif

                        <div class="sm-modal-body">
                            @if ($errors->any())
                                <div class="sm-alert-error">{{ $errors->first() }}</div>
                            @endif

                            <div class="row g-3">
                                <div class="col-12">
                                    <label class="sm-field-lbl" for="gp_title">Request Title</label>
                                    <input id="gp_title" type="text" name="title" value="{{ old('title') }}" placeholder="e.g. Keratin Offer Story Card, Eid Promo Flyer" class="form-control sm-control" required>
                                </div>
                                <div class="col-md-4">
                                    <label class="sm-field-lbl" for="gp_date">Request Date</label>
                                    <input id="gp_date" type="date" name="week_start" value="{{ old('week_start', $todayQatar) }}" class="form-control sm-control" required>
                                </div>
                                <div class="col-md-4">
                                    <label class="sm-field-lbl" for="gp_branch">Branch</label>
                                    <select id="gp_branch" name="branch" class="form-select sm-control">
                                        @foreach ($graphicBranches as $bKey => $bLabel)
                                            <option value="{{ $bKey }}" {{ old('branch', 'all') === $bKey ? 'selected' : '' }}>{{ $bLabel }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-md-4">
                                    <label class="sm-field-lbl" for="gp_platform">Platform</label>
                                    <select id="gp_platform" name="platform" class="form-select sm-control">
                                        @foreach ($platforms as $pKey => $pLabel)
                                            <option value="{{ $pKey }}" {{ old('platform', $platformFilter !== 'all' ? $platformFilter : 'instagram') === $pKey ? 'selected' : '' }}>{{ $pLabel }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-12">
                                    <label class="sm-field-lbl" for="gp_offer">Linked Offer / Campaign (Optional)</label>
                                    <input id="gp_offer" type="text" name="offer_label" list="activeOffersList" value="{{ old('offer_label') }}" placeholder="Select active offer or type campaign name" class="form-control sm-control">
                                    @if ($activeOffers->isNotEmpty())
                                        <datalist id="activeOffersList">
                                            @foreach ($activeOffers as $offerTitle)
                                                <option value="{{ $offerTitle }}"></option>
                                            @endforeach
                                        </datalist>
                                    @endif
                                </div>
                                <div class="col-12">
                                    <div class="d-flex flex-column gap-2 pt-1">
                                        <label class="sm-check-lbl">
                                            <input type="hidden" name="delivered_within_48h" value="0">
                                            <input type="checkbox" name="delivered_within_48h" value="1" {{ old('delivered_within_48h', '1') == '1' ? 'checked' : '' }}>
                                            <span>Delivered within 48 hours</span>
                                        </label>
                                        <label class="sm-check-lbl">
                                            <input type="hidden" name="zero_error_accuracy" value="0">
                                            <input type="checkbox" name="zero_error_accuracy" value="1" {{ old('zero_error_accuracy', '1') == '1' ? 'checked' : '' }}>
                                            <span>Zero-error accuracy (verified pricing, dates &amp; branding)</span>
                                        </label>
                                        <label class="sm-check-lbl">
                                            <input type="hidden" name="uploaded_to_crm" value="0">
                                            <input type="checkbox" name="uploaded_to_crm" value="1" {{ old('uploaded_to_crm') ? 'checked' : '' }}>
                                            <span>Uploaded to CRM Offers</span>
                                        </label>
                                    </div>
                                </div>
                                <div class="col-12">
                                    <label class="sm-field-lbl" for="gp_notes">Notes</label>
                                    <textarea id="gp_notes" name="notes" rows="2" placeholder="Format sizes, revisions, or placement details..." class="form-control sm-control">{{ old('notes') }}</textarea>
                                </div>
                            </div>
                        </div>

                        <div class="sm-modal-foot">
                            <button type="button" class="sm-btn-ghost" @click="modalOpen = false">Cancel</button>
                            <button type="submit" class="sm-btn-primary">Save Graphic Post</button>
                        </div>
                    </form>
                </div>
            </div>
        </template>
    @endif
</div>

@include('kpi.social-media.partials._styles')
@endsection
