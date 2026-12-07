@extends('layouts.app')
@section('title', 'Influencer Collaborations · Social Media Management')

@section('content')
@php
    $pInf = $scorecard['pillars']['influencers'];
    $specialistIdVal = $selectedAgent?->id;
    $allCollabs = $scorecard['records']['influencers'];
    $oaBranchTarget = max(1, (int) ($pInf['old_airport_target'] ?? 2));
    $wkBranchTarget = max(1, (int) ($pInf['wakrah_target'] ?? 2));
    $pendingApprovalsCount = $allCollabs->where('approval_status', \App\Models\SocialMediaInfluencerCollab::APPROVAL_PENDING)->count();
    $changesRequestedCount = $allCollabs->where('approval_status', \App\Models\SocialMediaInfluencerCollab::APPROVAL_CHANGES)->count();
    $completedCollabsCount = $allCollabs->filter(fn ($c) => $c->is_qualified)->count();

    $branchUrl = static function (string $br) use ($baseQuery): string {
        $params = $baseQuery;
        if ($br !== 'all') {
            $params['branch'] = $br;
        }
        return route('kpi.social-media.influencers', $params);
    };

    $createUrl = route('kpi.social-media.influencers.create', array_merge($baseQuery, $branchFilter !== 'all' ? ['branch' => $branchFilter] : []));
@endphp

<div class="sm-canvas">
    {{-- Top Header --}}
    <header class="sm-header">
        <div>
            <a href="{{ route('marketing.social-media-management.index', $smmBaseQuery ?? $baseQuery) }}" class="sm-back-link">
                <i class="bx bx-left-arrow-alt"></i> Social Media Management
            </a>
            <h1 class="sm-display-title">Influencer Collaborations</h1>
            <p class="sm-subtitle">
                Manage Doha influencer briefs, management approvals, branch visits, and 3-step delivery verification.
            </p>
        </div>

        <div class="sm-header-actions">
            <form method="GET" action="{{ route('kpi.social-media.influencers') }}" class="d-flex align-items-center gap-2 m-0">
                @if ($branchFilter !== 'all')
                    <input type="hidden" name="branch" value="{{ $branchFilter }}">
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

            @if ($canMutateInfluencers)
                <a href="{{ $createUrl }}" class="sm-btn-primary">
                    <i class="bx bx-plus"></i> Add Influencer
                </a>
            @endif
        </div>
    </header>

    {{-- Operational Stat Strip --}}
    <section class="sm-stat-strip" aria-label="Influencer Collaboration Summary">
        <div class="sm-stat-cell">
            <div class="sm-stat-label">Old Airport</div>
            <div class="sm-stat-value sm-num">{{ $pInf['old_airport_qualified'] }} <small>/ {{ $oaBranchTarget }}</small></div>
            <div class="sm-stat-sub sm-num">{{ $pInf['old_airport_total'] }} logged this month</div>
        </div>
        <div class="sm-stat-cell">
            <div class="sm-stat-label">Al Wakrah</div>
            <div class="sm-stat-value sm-num">{{ $pInf['wakrah_qualified'] }} <small>/ {{ $wkBranchTarget }}</small></div>
            <div class="sm-stat-sub sm-num">{{ $pInf['wakrah_total'] }} logged this month</div>
        </div>
        <div class="sm-stat-cell">
            <div class="sm-stat-label">Pending Approvals</div>
            <div class="sm-stat-value sm-num" style="color: {{ $pendingApprovalsCount > 0 ? '#fcd34d' : '#f8efe6' }};">
                {{ $pendingApprovalsCount }}
            </div>
            <div class="sm-stat-sub sm-num">
                {{ $completedCollabsCount }} qualified 3/3
                @if ($changesRequestedCount > 0)
                    &middot; {{ $changesRequestedCount }} changes requested
                @endif
            </div>
        </div>
    </section>

    {{-- Clean Scannable Table Surface --}}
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

            <span class="sm-muted">Submit brief &rarr; Management approval &rarr; 3-step delivery</span>
        </div>

        @if ($influencersFiltered->isNotEmpty())
            <div class="table-responsive">
                <table class="sm-table">
                    <thead>
                        <tr>
                            <th>Branch</th>
                            <th>Influencer &amp; Handle</th>
                            <th>Visit Date &amp; Services</th>
                            <th>Approval Status</th>
                            <th>3-Step Progress</th>
                            <th class="text-end">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($influencersFiltered as $collab)
                            @php
                                $doneSteps = $collab->completedStepsCount();
                                $servicesText = $collab->servicesSummary();
                                $approvalPillClass = match ($collab->approval_status) {
                                    \App\Models\SocialMediaInfluencerCollab::APPROVAL_APPROVED => 'is-emerald',
                                    \App\Models\SocialMediaInfluencerCollab::APPROVAL_CHANGES,
                                    \App\Models\SocialMediaInfluencerCollab::APPROVAL_DECLINED => 'is-rose',
                                    default => 'is-amber',
                                };
                                $canDeleteRow = $collab->isLockedForNonAdminDelete()
                                    ? $isAdmin
                                    : $canManage;
                            @endphp
                            <tr>
                                <td><span class="sm-chip">{{ $collab->branchLabel() }}</span></td>
                                <td>
                                    <a href="{{ route('kpi.social-media.influencers.show', $collab) }}" style="font-weight: 600; color: #f8efe6; text-decoration: none;">
                                        {{ $collab->influencer_name }}
                                    </a>
                                    <div class="sm-muted">
                                        {{ $collab->handle ?: '—' }} &middot; {{ $collab->platformLabel() }}
                                    </div>
                                    @if ($collab->hasScreeningDetails())
                                        <div class="d-flex flex-wrap align-items-center gap-1 mt-1">
                                            @if ($collab->brandAestheticFitLabel())
                                                <span class="sm-status-pill {{ $collab->brandAestheticFitTone() }}" style="font-size: 0.66rem; padding: 1px 7px;">
                                                    {{ $collab->brandAestheticFitLabel() }}
                                                </span>
                                            @endif
                                            @if ($collab->spokenLanguageLabel())
                                                <span class="sm-chip" style="font-size: 0.66rem; padding: 1px 7px;">
                                                    {{ $collab->spokenLanguageLabel() }}
                                                </span>
                                            @endif
                                            @if ($collab->hairLengthLabel() && $collab->hair_length !== 'na')
                                                <span class="sm-chip" style="font-size: 0.66rem; padding: 1px 7px;">
                                                    Hair: {{ $collab->hairLengthLabel() }}
                                                </span>
                                            @endif
                                            @if ($collab->dress_code_confirmed)
                                                <span class="sm-status-pill is-emerald" style="font-size: 0.66rem; padding: 1px 7px;">
                                                    &#10003; Dress Code
                                                </span>
                                            @endif
                                        </div>
                                    @endif
                                </td>
                                <td class="sm-num">
                                    <div style="color: #f8efe6;">
                                        {{ $collab->visit_date ? $collab->visit_date->format('d M Y') : 'Visit TBD' }}
                                        @if ($collab->estimated_services_value_qar !== null)
                                            <span class="sm-muted">&middot; {{ number_format((float) $collab->estimated_services_value_qar, 0) }} QAR</span>
                                        @endif
                                    </div>
                                    @if ($servicesText !== '')
                                        <div class="sm-muted">{{ \Illuminate\Support\Str::limit($servicesText, 54) }}</div>
                                    @elseif ($collab->tracked_link_or_code)
                                        <div style="font-size: 0.76rem; color: #e5b8a8;">{{ $collab->tracked_link_or_code }}</div>
                                    @endif
                                </td>
                                <td>
                                    <span class="sm-status-pill {{ $approvalPillClass }}">
                                        {{ $collab->approvalStatusLabel() }}
                                    </span>
                                </td>
                                <td>
                                    @if ($collab->is_qualified)
                                        <span class="sm-status-pill is-emerald sm-num">3/3 Qualified</span>
                                    @else
                                        <span class="sm-muted sm-num">{{ $doneSteps }}/3 steps</span>
                                    @endif
                                </td>
                                <td class="text-end">
                                    <div class="d-inline-flex align-items-center justify-content-end gap-2">
                                        <a href="{{ route('kpi.social-media.influencers.show', $collab) }}" class="sm-subtle-link" style="color: #e5b8a8;">
                                            View Brief <i class="bx bx-right-arrow-alt"></i>
                                        </a>

                                        @if ($canDeleteRow)
                                            <form
                                                method="POST"
                                                action="{{ route('kpi.social-media.influencers.destroy', $collab) }}"
                                                class="m-0"
                                                onsubmit="return confirm('{{ $collab->isLockedForNonAdminDelete() ? 'Delete this approved influencer collaboration?' : 'Remove this influencer collaboration brief?' }}')"
                                            >
                                                @csrf
                                                @method('DELETE')
                                                <input type="hidden" name="return_branch" value="{{ $branchFilter }}">
                                                <button type="submit" class="sm-del-btn" title="Delete" aria-label="Delete collaboration">
                                                    <i class="bx bx-trash"></i>
                                                </button>
                                            </form>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <div class="sm-empty">
                <p class="sm-empty-title">No influencer collaborations logged</p>
                <p class="sm-empty-desc">
                    Submit a structured collaboration brief for Old Airport or Al Wakrah for {{ $scorecard['month_label'] }}.
                </p>
                @if ($canMutateInfluencers)
                    <a href="{{ $createUrl }}" class="sm-btn-ghost">
                        <i class="bx bx-plus"></i> Add Influencer
                    </a>
                @endif
            </div>
        @endif
    </section>
</div>

@include('kpi.social-media.partials._styles')
@endsection
