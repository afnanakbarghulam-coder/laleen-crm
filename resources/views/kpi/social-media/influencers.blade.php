@extends('layouts.app')
@section('title', 'Influencer Collaborations — Content')

@section('content')
@php
    $pInf = $scorecard['pillars']['influencers'];
    $specialistIdVal = $selectedSpecialist?->id;

    $branchUrl = static function (string $br) use ($baseQuery): string {
        $params = $baseQuery;
        if ($br !== 'all') {
            $params['branch'] = $br;
        }
        return route('kpi.social-media.influencers', $params);
    };
@endphp

<div class="sm-canvas" x-data="{ modalOpen: {{ ($canLogSpecialistWork && $errors->any()) ? 'true' : 'false' }} }" @keydown.escape.window="modalOpen = false">
    {{-- Top Header --}}
    <header class="sm-header">
        <div>
            <a href="{{ route('kpi.social-media.index', $baseQuery) }}" class="sm-back-link">
                <i class="bx bx-left-arrow-alt"></i> Content
            </a>
            <h1 class="sm-display-title">Influencer Collaborations</h1>
            <p class="sm-subtitle">
                Manage Doha influencer approvals, branch visits, 72-hour post links, and clean Drive video files.
            </p>
        </div>

        <div class="sm-header-actions">
            <form method="GET" action="{{ route('kpi.social-media.influencers') }}" class="d-flex align-items-center gap-2 m-0">
                @if ($branchFilter !== 'all')
                    <input type="hidden" name="branch" value="{{ $branchFilter }}">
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
                    <i class="bx bx-plus"></i> Add Influencer
                </button>
            @endif
        </div>
    </header>

    {{-- Operational Stat Strip --}}
    @php
        $allCollabs = $scorecard['records']['influencers'];
        $pendingApprovalsCount = $allCollabs->where('audience_approved_by_management', false)->count();
        $completedCollabsCount = $allCollabs->filter(fn ($c) => $c->is_qualified)->count();
    @endphp
    <section class="sm-stat-strip" aria-label="Influencer Collaboration Summary">
        <div class="sm-stat-cell">
            <div class="sm-stat-label">Old Airport</div>
            <div class="sm-stat-value sm-num">{{ $pInf['old_airport_qualified'] }} <small>/ 2</small></div>
            <div class="sm-stat-sub sm-num">{{ $pInf['old_airport_total'] }} logged this month</div>
        </div>
        <div class="sm-stat-cell">
            <div class="sm-stat-label">Al Wakrah</div>
            <div class="sm-stat-value sm-num">{{ $pInf['wakrah_qualified'] }} <small>/ 2</small></div>
            <div class="sm-stat-sub sm-num">{{ $pInf['wakrah_total'] }} logged this month</div>
        </div>
        <div class="sm-stat-cell">
            <div class="sm-stat-label">Pending Approvals</div>
            <div class="sm-stat-value sm-num">{{ $pendingApprovalsCount }}</div>
            <div class="sm-stat-sub sm-num">{{ $completedCollabsCount }} completed all 3 steps</div>
        </div>
    </section>

    {{-- Clean Data Table Surface --}}
    <section class="sm-table-surface">
        <div class="sm-toolbar">
            <div class="sm-filter-group" role="navigation" aria-label="Filter by branch">
                <a href="{{ $branchUrl('all') }}" class="sm-filter-pill {{ $branchFilter === 'all' ? 'is-active' : '' }}">
                    All ({{ $pInf['total_logged'] }})
                </a>
                <a href="{{ $branchUrl('old_airport') }}" class="sm-filter-pill {{ $branchFilter === 'old_airport' ? 'is-active' : '' }}">
                    Old Airport ({{ $pInf['old_airport_total'] }})
                </a>
                <a href="{{ $branchUrl('wakrah') }}" class="sm-filter-pill {{ $branchFilter === 'wakrah' ? 'is-active' : '' }}">
                    Al Wakrah ({{ $pInf['wakrah_total'] }})
                </a>
            </div>

            <span class="sm-muted">3-step verification &middot; 2 collaborations per branch</span>
        </div>

        @if ($influencersFiltered->isNotEmpty())
            <div class="table-responsive">
                <table class="sm-table">
                    <thead>
                        <tr>
                            <th>Branch</th>
                            <th>Influencer</th>
                            <th>Visit &amp; Link</th>
                            <th class="text-center">1. Audience Approved</th>
                            <th class="text-center">2. Posted &le;72h</th>
                            <th class="text-center">3. Drive Video</th>
                            <th>Status</th>
                            @if ($canLogSpecialistWork)
                                <th class="text-end" style="width: 56px;"></th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($influencersFiltered as $collab)
                            @php
                                $doneSteps = ($collab->audience_approved_by_management ? 1 : 0)
                                    + ($collab->posted_within_72h_with_link ? 1 : 0)
                                    + ($collab->clean_video_saved_to_drive ? 1 : 0);
                            @endphp
                            <tr>
                                <td><span class="sm-chip">{{ $collab->branchLabel() }}</span></td>
                                <td>
                                    <div style="font-weight: 600; color: #f8efe6;">{{ $collab->influencer_name }}</div>
                                    <div class="sm-muted">{{ $collab->handle ?: '—' }} &middot; {{ $platforms[$collab->platform] ?? ucfirst($collab->platform) }}</div>
                                </td>
                                <td class="sm-muted sm-num">
                                    <div>{{ $collab->visit_date ? $collab->visit_date->format('d M Y') : '—' }}</div>
                                    @if ($collab->tracked_link_or_code)
                                        <div style="color: #e5b8a8;">{{ $collab->tracked_link_or_code }}</div>
                                    @endif
                                </td>
                                <td class="text-center">
                                    @if ($canManage)
                                        <form method="POST" action="{{ route('kpi.social-media.influencers.approve', $collab) }}" class="m-0">
                                            @csrf
                                            @method('PATCH')
                                            <input type="hidden" name="return_branch" value="{{ $branchFilter }}">
                                            <input type="hidden" name="audience_approved_by_management" value="{{ $collab->audience_approved_by_management ? '0' : '1' }}">
                                            <button type="submit" class="sm-toggle-pill {{ $collab->audience_approved_by_management ? 'is-ok' : 'is-pending' }}">
                                                {{ $collab->audience_approved_by_management ? '✓ Approved' : 'Approve' }}
                                            </button>
                                        </form>
                                    @else
                                        <span class="sm-toggle-pill is-readonly {{ $collab->audience_approved_by_management ? 'is-ok' : 'is-pending' }}">
                                            {{ $collab->audience_approved_by_management ? '✓ Approved' : 'Awaiting Mgmt' }}
                                        </span>
                                    @endif
                                </td>
                                <td class="text-center">
                                    @if ($canLogSpecialistWork)
                                        <form method="POST" action="{{ route('kpi.social-media.influencers.update', $collab) }}" class="m-0">
                                            @csrf
                                            @method('PATCH')
                                            <input type="hidden" name="return_branch" value="{{ $branchFilter }}">
                                            <input type="hidden" name="posted_within_72h_with_link" value="{{ $collab->posted_within_72h_with_link ? '0' : '1' }}">
                                            <button type="submit" class="sm-toggle-pill {{ $collab->posted_within_72h_with_link ? 'is-ok' : 'is-pending' }}">
                                                {{ $collab->posted_within_72h_with_link ? '✓ Posted' : 'Pending' }}
                                            </button>
                                        </form>
                                    @else
                                        <span class="sm-toggle-pill is-readonly {{ $collab->posted_within_72h_with_link ? 'is-ok' : 'is-pending' }}">
                                            {{ $collab->posted_within_72h_with_link ? '✓ Posted' : 'Pending' }}
                                        </span>
                                    @endif
                                </td>
                                <td class="text-center">
                                    @if ($canLogSpecialistWork)
                                        <form method="POST" action="{{ route('kpi.social-media.influencers.update', $collab) }}" class="m-0">
                                            @csrf
                                            @method('PATCH')
                                            <input type="hidden" name="return_branch" value="{{ $branchFilter }}">
                                            <input type="hidden" name="clean_video_saved_to_drive" value="{{ $collab->clean_video_saved_to_drive ? '0' : '1' }}">
                                            <button type="submit" class="sm-toggle-pill {{ $collab->clean_video_saved_to_drive ? 'is-ok' : 'is-pending' }}">
                                                {{ $collab->clean_video_saved_to_drive ? '✓ Saved' : 'Pending' }}
                                            </button>
                                        </form>
                                    @else
                                        <span class="sm-toggle-pill is-readonly {{ $collab->clean_video_saved_to_drive ? 'is-ok' : 'is-pending' }}">
                                            {{ $collab->clean_video_saved_to_drive ? '✓ Saved' : 'Pending' }}
                                        </span>
                                    @endif
                                </td>
                                <td>
                                    @if ($collab->is_qualified)
                                        <span class="sm-status-pill is-emerald">Qualified</span>
                                    @else
                                        <span class="sm-status-pill is-amber">Pending ({{ $doneSteps }}/3)</span>
                                    @endif
                                </td>
                                @if ($canLogSpecialistWork)
                                    <td class="text-end">
                                        @if ($canManage || !$collab->audience_approved_by_management)
                                            <form method="POST" action="{{ route('kpi.social-media.influencers.destroy', $collab) }}" class="m-0" onsubmit="return confirm('Remove this influencer record?')">
                                                @csrf
                                                @method('DELETE')
                                                <input type="hidden" name="return_branch" value="{{ $branchFilter }}">
                                                <button type="submit" class="sm-del-btn" title="Delete" aria-label="Delete influencer">
                                                    <i class="bx bx-trash"></i>
                                                </button>
                                            </form>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <div class="sm-empty">
                <p class="sm-empty-title">No influencer collaborations logged</p>
                <p class="sm-empty-desc">
                    Track branch collaborations for Old Airport and Al Wakrah across all 3 qualification milestones for {{ $scorecard['month_label'] }}.
                </p>
                @if ($canLogSpecialistWork)
                    <button type="button" class="sm-btn-ghost" @click="modalOpen = true">
                        <i class="bx bx-plus"></i> Add Influencer
                    </button>
                @endif
            </div>
        @endif
    </section>

    {{-- Alpine.js Modal --}}
    @if ($canLogSpecialistWork)
        <template x-teleport="body">
            <div
                id="addInfluencerModal"
                class="sm-modal-backdrop"
                x-show="modalOpen"
                x-cloak
                x-transition.opacity.duration.150ms
                @click.self="modalOpen = false"
                role="dialog"
                aria-modal="true"
                aria-labelledby="addInfluencerTitle"
            >
                <div class="sm-modal-panel" @click.stop>
                    <div class="sm-modal-head">
                        <div>
                            <h3 class="sm-modal-title" id="addInfluencerTitle">Add Influencer Collaboration</h3>
                            <p class="sm-modal-sub">All 3 verification milestones must be completed for KPI credit.</p>
                        </div>
                        <button type="button" class="sm-modal-close" @click="modalOpen = false" aria-label="Close">
                            <i class="bx bx-x"></i>
                        </button>
                    </div>

                    <form method="POST" action="{{ route('kpi.social-media.influencers.store') }}">
                        @csrf
                        <input type="hidden" name="month_key" value="{{ $selectedMonth }}">
                        <input type="hidden" name="return_branch" value="{{ $branchFilter }}">
                        @if ($specialistIdVal)
                            <input type="hidden" name="specialist_id" value="{{ $specialistIdVal }}">
                        @endif

                        <div class="sm-modal-body">
                            @if ($errors->any())
                                <div class="sm-alert-error">{{ $errors->first() }}</div>
                            @endif

                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label class="sm-field-lbl" for="inf_branch">Branch</label>
                                    <select id="inf_branch" name="branch" class="form-select sm-control" required>
                                        @foreach ($branches as $bKey => $bLabel)
                                            <option value="{{ $bKey }}" {{ old('branch', $branchFilter !== 'all' ? $branchFilter : 'old_airport') === $bKey ? 'selected' : '' }}>{{ $bLabel }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-md-6">
                                    <label class="sm-field-lbl" for="inf_platform">Platform</label>
                                    <select id="inf_platform" name="platform" class="form-select sm-control">
                                        @foreach ($platforms as $pKey => $pLabel)
                                            <option value="{{ $pKey }}" {{ old('platform', 'instagram') === $pKey ? 'selected' : '' }}>{{ $pLabel }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-md-6">
                                    <label class="sm-field-lbl" for="inf_name">Influencer Name</label>
                                    <input id="inf_name" type="text" name="influencer_name" value="{{ old('influencer_name') }}" placeholder="e.g. Noor Al-Ali" class="form-control sm-control" required>
                                </div>
                                <div class="col-md-6">
                                    <label class="sm-field-lbl" for="inf_handle">Handle</label>
                                    <input id="inf_handle" type="text" name="handle" value="{{ old('handle') }}" placeholder="@handle" class="form-control sm-control">
                                </div>
                                <div class="col-md-6">
                                    <label class="sm-field-lbl" for="inf_visit">Visit Date</label>
                                    <input id="inf_visit" type="date" name="visit_date" value="{{ old('visit_date', $todayQatar) }}" class="form-control sm-control">
                                </div>
                                <div class="col-md-6">
                                    <label class="sm-field-lbl" for="inf_code">Tracked Link / Code</label>
                                    <input id="inf_code" type="text" name="tracked_link_or_code" value="{{ old('tracked_link_or_code') }}" placeholder="e.g. NOOR15" class="form-control sm-control">
                                </div>
                                <div class="col-12">
                                    <div class="d-flex flex-column gap-2 pt-1">
                                        @if ($canManage)
                                            <label class="sm-check-lbl">
                                                <input type="checkbox" name="audience_approved_by_management" value="1" {{ old('audience_approved_by_management') ? 'checked' : '' }}>
                                                <span>1. Audience Approved (Management)</span>
                                            </label>
                                        @endif
                                        <label class="sm-check-lbl">
                                            <input type="checkbox" name="posted_within_72h_with_link" value="1" {{ old('posted_within_72h_with_link') ? 'checked' : '' }}>
                                            <span>2. Posted &le;72h with Tracked Link</span>
                                        </label>
                                        <label class="sm-check-lbl">
                                            <input type="checkbox" name="clean_video_saved_to_drive" value="1" {{ old('clean_video_saved_to_drive') ? 'checked' : '' }}>
                                            <span>3. Clean Video Saved to Google Drive</span>
                                        </label>
                                    </div>
                                </div>
                                <div class="col-12">
                                    <label class="sm-field-lbl" for="inf_notes">Notes</label>
                                    <textarea id="inf_notes" name="notes" rows="2" placeholder="Deliverables, treatment featured, or outreach notes..." class="form-control sm-control">{{ old('notes') }}</textarea>
                                </div>
                            </div>
                        </div>

                        <div class="sm-modal-foot">
                            <button type="button" class="sm-btn-ghost" @click="modalOpen = false">Cancel</button>
                            <button type="submit" class="sm-btn-primary">Save Influencer</button>
                        </div>
                    </form>
                </div>
            </div>
        </template>
    @endif
</div>

@include('kpi.social-media.partials._styles')
@endsection
