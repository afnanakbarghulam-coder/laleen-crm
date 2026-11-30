@extends('layouts.app')
@section('title', 'Asset Management — Content')

@section('content')
@php
    $pDrive = $scorecard['pillars']['drive_audits'];
    $audits = $scorecard['records']['drive_audits'];
    $specialistIdVal = $selectedSpecialist?->id;
@endphp

<div class="sm-canvas" x-data="{ modalOpen: {{ ($canManage && $errors->any()) ? 'true' : 'false' }} }" @keydown.escape.window="modalOpen = false">
    {{-- Top Header --}}
    <header class="sm-header">
        <div>
            <a href="{{ route('kpi.social-media.index', $baseQuery) }}" class="sm-back-link">
                <i class="bx bx-left-arrow-alt"></i> Content
            </a>
            <h1 class="sm-display-title">Asset Management</h1>
            <p class="sm-subtitle">
                Weekly Friday Google Drive checks confirming raw branch footage and finalized content are filed within 48 hours.
            </p>
        </div>

        <div class="sm-header-actions">
            <form method="GET" action="{{ route('kpi.social-media.asset-management') }}" class="d-flex align-items-center gap-2 m-0">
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

            @if ($canManage)
                <button type="button" class="sm-btn-primary" @click="modalOpen = true">
                    <i class="bx bx-plus"></i> Log Drive Check
                </button>
            @endif
        </div>
    </header>

    {{-- Operational Stat Strip --}}
    <section class="sm-stat-strip" aria-label="Asset Management Summary">
        <div class="sm-stat-cell">
            <div class="sm-stat-label">Drive Checks</div>
            <div class="sm-stat-value sm-num">{{ number_format((int) $pDrive['total_audits']) }}</div>
            <div class="sm-stat-sub sm-num">{{ $pDrive['passed_audits'] }} passed &middot; {{ $pDrive['failed_audits'] }} flagged</div>
        </div>
        <div class="sm-stat-cell">
            <div class="sm-stat-label">48h Filing SLA</div>
            <div class="sm-stat-value sm-num">
                {{ number_format((int) ($pDrive['within_48h_count'] ?? 0)) }}@if ($pDrive['total_audits'] > 0) <small>/ {{ number_format((int) $pDrive['total_audits']) }}</small>@endif
            </div>
            <div class="sm-stat-sub">raw &amp; final clips organized within 48h</div>
        </div>
        <div class="sm-stat-cell">
            <div class="sm-stat-label">Unfiled Clips</div>
            <div class="sm-stat-value sm-num">{{ number_format((int) $pDrive['unfiled_clips_total']) }}</div>
            <div class="sm-stat-sub">flagged in {{ $scorecard['month_label'] }}</div>
        </div>
    </section>

    {{-- Clean Data Table --}}
    <section class="sm-table-surface">
        @if ($audits->isNotEmpty())
            <div class="table-responsive">
                <table class="sm-table">
                    <thead>
                        <tr>
                            <th>Audit Date</th>
                            <th>Result</th>
                            <th class="text-end">Unfiled Clips</th>
                            <th>48h SLA</th>
                            <th>Notes</th>
                            <th>Checked By</th>
                            @if ($canManage)
                                <th class="text-end" style="width: 56px;"></th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($audits as $audit)
                            <tr>
                                <td class="sm-num">{{ $audit->audit_date?->format('D, d M Y') }}</td>
                                <td>
                                    <span class="sm-status-pill {{ $audit->passed ? 'is-emerald' : 'is-rose' }}">
                                        {{ $audit->passed ? 'Pass' : 'Fail' }}
                                    </span>
                                </td>
                                <td class="text-end sm-num">{{ $audit->unfiled_clips_count }}</td>
                                <td>
                                    <span class="sm-muted" style="color: {{ $audit->within_48h_sla ? '#6ee7b7' : '#fda4af' }};">
                                        {{ $audit->within_48h_sla ? 'Within 48h' : 'Missed 48h' }}
                                    </span>
                                </td>
                                <td class="sm-muted">{{ $audit->notes ?: '—' }}</td>
                                <td class="sm-muted">{{ $audit->checker?->name ?: 'Admin' }}</td>
                                @if ($canManage)
                                    <td class="text-end">
                                        <form method="POST" action="{{ route('kpi.social-media.drive-audits.destroy', $audit) }}" class="m-0" onsubmit="return confirm('Delete this Friday Drive Audit?')">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="sm-del-btn" title="Delete" aria-label="Delete audit">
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
                <p class="sm-empty-title">No Drive checks logged</p>
                <p class="sm-empty-desc">
                    Weekly Friday checks confirming raw footage and finalized content are organized in Google Drive within 48 hours will appear here for {{ $scorecard['month_label'] }}.
                </p>
                @if ($canManage)
                    <button type="button" class="sm-btn-ghost" @click="modalOpen = true">
                        <i class="bx bx-plus"></i> Log Drive Check
                    </button>
                @endif
            </div>
        @endif
    </section>

    {{-- Alpine.js Modal (Admin / Operations Manager ONLY) --}}
    @if ($canManage)
        <template x-teleport="body">
            <div
                id="logDriveAuditModal"
                class="sm-modal-backdrop"
                x-show="modalOpen"
                x-cloak
                x-transition.opacity.duration.150ms
                @click.self="modalOpen = false"
                role="dialog"
                aria-modal="true"
                aria-labelledby="logDriveAuditTitle"
            >
                <div class="sm-modal-panel" @click.stop>
                    <div class="sm-modal-head">
                        <div>
                            <h3 class="sm-modal-title" id="logDriveAuditTitle">Log Friday Drive Audit</h3>
                            <p class="sm-modal-sub">Verify raw clips &amp; finals are neatly filed within the 48h SLA.</p>
                        </div>
                        <button type="button" class="sm-modal-close" @click="modalOpen = false" aria-label="Close">
                            <i class="bx bx-x"></i>
                        </button>
                    </div>

                    <form method="POST" action="{{ route('kpi.social-media.drive-audits.store') }}">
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
                                    <label class="sm-field-lbl" for="da_date">Audit Date (Friday)</label>
                                    <input id="da_date" type="date" name="audit_date" value="{{ old('audit_date', $defaultFriday) }}" class="form-control sm-control" required>
                                </div>
                                <div class="col-md-6">
                                    <label class="sm-field-lbl" for="da_passed">Audit Result</label>
                                    <select id="da_passed" name="passed" class="form-select sm-control">
                                        <option value="1" {{ old('passed', '1') == '1' ? 'selected' : '' }}>Pass</option>
                                        <option value="0" {{ old('passed') === '0' ? 'selected' : '' }}>Fail</option>
                                    </select>
                                </div>
                                <div class="col-md-6">
                                    <label class="sm-field-lbl" for="da_unfiled">Unfiled Clips</label>
                                    <input id="da_unfiled" type="number" name="unfiled_clips_count" min="0" value="{{ old('unfiled_clips_count', 0) }}" class="form-control sm-control">
                                </div>
                                <div class="col-md-6">
                                    <label class="sm-field-lbl" for="da_sla">Within 48h SLA</label>
                                    <select id="da_sla" name="within_48h_sla" class="form-select sm-control">
                                        <option value="1" {{ old('within_48h_sla', '1') == '1' ? 'selected' : '' }}>Yes (&le;48h)</option>
                                        <option value="0" {{ old('within_48h_sla') === '0' ? 'selected' : '' }}>No (Late)</option>
                                    </select>
                                </div>
                                <div class="col-12">
                                    <label class="sm-field-lbl" for="da_notes">Notes</label>
                                    <textarea id="da_notes" name="notes" rows="2" placeholder="Folder naming, missing clips, or observations..." class="form-control sm-control">{{ old('notes') }}</textarea>
                                </div>
                            </div>
                        </div>

                        <div class="sm-modal-foot">
                            <button type="button" class="sm-btn-ghost" @click="modalOpen = false">Cancel</button>
                            <button type="submit" class="sm-btn-primary">Save Audit</button>
                        </div>
                    </form>
                </div>
            </div>
        </template>
    @endif
</div>

@include('kpi.social-media.partials._styles')
@endsection
