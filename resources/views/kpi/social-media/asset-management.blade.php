@extends('layouts.app')
@section('title', 'Asset Management — Content')

@section('content')
@php
    $pDrive = $scorecard['pillars']['drive_audits'];
    $audits = $scorecard['records']['drive_audits'];
    $specialistIdVal = $selectedEditor?->id;

    $totalChecks = (int) ($pDrive['total_audits'] ?? 0);
    $passedChecks = (int) ($pDrive['passed_audits'] ?? 0);
    $failedChecks = (int) ($pDrive['failed_audits'] ?? 0);
    $passRate = $totalChecks > 0 ? (int) round(($passedChecks / $totalChecks) * 100) : 0;
    $failedUnfiledTotal = (int) $audits->where('passed', false)->sum('unfiled_clips_count');
@endphp

<div
    class="sm-canvas"
    x-data="{
        modalOpen: {{ ($canManage && $errors->any()) ? 'true' : 'false' }},
        within48h: {{ old('within_48h_sla', '1') == '1' ? 'true' : 'false' }},
        unfiledClips: {{ (int) old('unfiled_clips_count', 0) }},
        get willPass() {
            return this.within48h && Number(this.unfiledClips || 0) === 0;
        }
    }"
    @keydown.escape.window="modalOpen = false"
>
    {{-- Top Header --}}
    <header class="sm-header">
        <div>
            <a href="{{ route('kpi.social-media.index', $contentBaseQuery ?? $baseQuery) }}" class="sm-back-link">
                <i class="bx bx-left-arrow-alt"></i> Content
            </a>
            <h1 class="sm-display-title">Asset Management</h1>
            <p class="sm-subtitle">
                Weekly Friday Google Drive checks confirming raw branch footage and finalized content are filed within 48 hours.
            </p>
        </div>

        <div class="sm-header-actions">
            <form method="GET" action="{{ route('kpi.social-media.asset-management') }}" class="d-flex align-items-center gap-2 m-0">
                @if ($canManage && $editors->count() > 1)
                    <select name="specialist" class="form-select sm-control sm-control-compact" onchange="this.form.submit()" aria-label="Select Editor">
                        @foreach ($editors as $sp)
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

    {{-- Simplified Plain-English 3-Column Summary Bar --}}
    <section class="sm-stat-strip" aria-label="Asset Management Summary">
        <div class="sm-stat-cell">
            <div class="sm-stat-label">Total Checks</div>
            <div class="sm-stat-value sm-num">{{ number_format($totalChecks) }}</div>
            <div class="sm-stat-sub">logged in {{ $scorecard['month_label'] }}</div>
        </div>
        <div class="sm-stat-cell">
            <div class="sm-stat-label">Passed</div>
            <div class="sm-stat-value sm-num" style="color: {{ $passedChecks > 0 ? '#6ee7b7' : '#f8efe6' }};">
                {{ number_format($passedChecks) }}
            </div>
            <div class="sm-stat-sub sm-num">
                @if ($totalChecks > 0)
                    {{ $passRate }}% &middot; organized within 48h
                @else
                    no checks logged yet
                @endif
            </div>
        </div>
        <div class="sm-stat-cell">
            <div class="sm-stat-label">Failed</div>
            <div class="sm-stat-value sm-num" style="color: {{ $failedChecks > 0 ? '#DDA29E' : '#7d6962' }};">
                {{ number_format($failedChecks) }}
            </div>
            <div class="sm-stat-sub sm-num">
                @if ($failedChecks > 0)
                    @if ($failedUnfiledTotal > 0)
                        {{ number_format($failedUnfiledTotal) }} unfiled {{ \Illuminate\Support\Str::plural('clip', $failedUnfiledTotal) }}
                    @else
                        late or unfiled clips
                    @endif
                @else
                    all checks passed
                @endif
            </div>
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
                            <th>48h Rule</th>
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
                                        {{ $audit->within_48h_sla ? 'Within 48h' : 'Late' }}
                                    </span>
                                </td>
                                <td class="sm-muted">{{ $audit->notes ?: '—' }}</td>
                                <td class="sm-muted">{{ $audit->checker?->name ?: 'Admin' }}</td>
                                @if ($canManage)
                                    <td class="text-end">
                                        <form method="POST" action="{{ route('kpi.social-media.drive-audits.destroy', $audit) }}" class="m-0" onsubmit="return confirm('Delete this Drive check?')">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="sm-del-btn" title="Delete" aria-label="Delete check">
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
                            <h3 class="sm-modal-title" id="logDriveAuditTitle">Log Drive Check</h3>
                            <p class="sm-modal-sub">Passes automatically when files are organized within 48 hours with 0 unfiled clips.</p>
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
                        <input type="hidden" name="within_48h_sla" :value="within48h ? '1' : '0'">

                        <div class="sm-modal-body">
                            @if ($errors->any())
                                <div class="sm-alert-error">{{ $errors->first() }}</div>
                            @endif

                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label class="sm-field-lbl" for="da_date">Check Date (Friday)</label>
                                    <input id="da_date" type="date" name="audit_date" value="{{ old('audit_date', $defaultFriday) }}" class="form-control sm-control" required>
                                </div>
                                <div class="col-md-6">
                                    <label class="sm-field-lbl" for="da_unfiled">Unfiled Clips</label>
                                    <input
                                        id="da_unfiled"
                                        type="number"
                                        name="unfiled_clips_count"
                                        min="0"
                                        x-model.number="unfiledClips"
                                        class="form-control sm-control"
                                        required
                                    >
                                </div>
                                <div class="col-12">
                                    <label class="sm-check-lbl">
                                        <input type="checkbox" x-model="within48h">
                                        <span>Organized within 48 hours (48h Rule)</span>
                                    </label>
                                </div>
                                <div class="col-12">
                                    <div class="d-flex justify-content-between align-items-center pt-2" style="border-top: 1px solid rgba(255, 255, 255, 0.06);">
                                        <span class="sm-muted">Auto-calculated Result</span>
                                        <span
                                            class="sm-status-pill"
                                            :class="willPass ? 'is-emerald' : 'is-rose'"
                                            x-text="willPass ? 'Result: Pass' : 'Result: Fail'"
                                        ></span>
                                    </div>
                                </div>
                                <div class="col-12">
                                    <label class="sm-field-lbl" for="da_notes">Notes</label>
                                    <textarea id="da_notes" name="notes" rows="2" placeholder="Folder naming, missing clips, or observations..." class="form-control sm-control">{{ old('notes') }}</textarea>
                                </div>
                            </div>
                        </div>

                        <div class="sm-modal-foot">
                            <button type="button" class="sm-btn-ghost" @click="modalOpen = false">Cancel</button>
                            <button type="submit" class="sm-btn-primary">Save Check</button>
                        </div>
                    </form>
                </div>
            </div>
        </template>
    @endif
</div>

@include('kpi.social-media.partials._styles')
@endsection
