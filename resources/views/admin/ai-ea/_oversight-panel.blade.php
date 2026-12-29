@php
    $ovView = $oversightView ?? 'live';
    $ovStatus = $oversightStatusFilter ?? 'all';
    $ovStaff = (int) ($oversightStaffFilter ?? 0);
    $ovCounts = $liveStatusCounts ?? ['all' => 0, 'escalations' => 0, 'escalated' => 0, 'overdue' => 0, 'action_required' => 0, 'awaiting_verification' => 0, 'resolved' => 0];
    $ovLiveThreads = $liveThreads ?? collect();
    $ovActiveLive = $activeLiveThread ?? null;
    $ovStaffOptions = $simulatorStaffOptions ?? [];
    $ovScenarios = $simulatorScenarios ?? [];
    $ovTestThreads = $testThreads ?? collect();
    $ovActiveSim = $activeSimThread ?? null;
    $ovSimStaffId = (int) ($selectedSimStaffId ?? 0);
    $ovInspector = $simInspector ?? null;
@endphp

<style>
    .ov-subbar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 12px;
        margin-bottom: 14px;
    }
    .ov-mode-pills {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 4px;
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.035);
        border: 1px solid rgba(221, 162, 158, 0.16);
    }
    .ov-mode-pill {
        display: inline-flex;
        align-items: center;
        gap: 7px;
        padding: 6px 14px;
        border-radius: 999px;
        font-size: 0.78rem;
        font-weight: 600;
        color: #b8a29a;
        text-decoration: none;
        transition: all 0.15s ease;
    }
    .ov-mode-pill:hover { color: #f8efe6; }
    .ov-mode-pill.active {
        background: rgba(229, 184, 168, 0.18);
        color: #f8efe6;
    }
    .ov-mode-pill.is-esc-tab.active {
        background: rgba(244, 63, 94, 0.20);
        color: #ffe4e6;
    }
    .ov-mode-pill.is-sim.active {
        background: rgba(245, 158, 11, 0.18);
        color: #fcd882;
    }
    .ov-pill-badge {
        font-size: 0.68rem;
        font-weight: 700;
        padding: 1px 7px;
        border-radius: 999px;
    }
    .ov-pill-badge.is-ruby { background: rgba(244, 63, 94, 0.24); color: #fda4af; }
    .ov-pill-badge.is-amber { background: rgba(245, 158, 11, 0.22); color: #fcd882; }

    .ov-triggers-row {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
    }

    /* Filter Bar */
    .ov-filter-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 10px;
        margin-bottom: 14px;
    }
    .ov-filter-pills {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 7px;
    }
    .ov-fpill {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 5px 13px;
        border-radius: 999px;
        font-size: 0.76rem;
        font-weight: 600;
        color: #b8a29a;
        background: rgba(255, 255, 255, 0.03);
        border: 1px solid rgba(255, 255, 255, 0.07);
        text-decoration: none;
    }
    .ov-fpill:hover { color: #f8efe6; border-color: rgba(221, 162, 158, 0.30); }
    .ov-fpill.active {
        background: rgba(229, 184, 168, 0.17);
        border-color: rgba(229, 184, 168, 0.42);
        color: #f8efe6;
    }
    .ov-fpill.is-esc {
        border-color: rgba(244, 63, 94, 0.34);
        color: #fda4af;
    }
    .ov-fpill.is-esc.active {
        background: rgba(244, 63, 94, 0.18);
        border-color: rgba(244, 63, 94, 0.55);
        color: #ffe4e6;
    }

    /* Unified 2-Column Split Shell */
    .ov-split {
        display: grid;
        grid-template-columns: 330px minmax(0, 1fr);
        min-height: 540px;
        max-height: 700px;
        background: linear-gradient(180deg, rgba(34, 22, 27, 0.92) 0%, rgba(21, 14, 18, 0.96) 100%);
        border: 1px solid rgba(229, 184, 168, 0.14);
        border-radius: 16px;
        overflow: hidden;
    }
    .ov-sim-split {
        display: grid;
        grid-template-columns: minmax(0, 1.65fr) minmax(300px, 1fr);
        min-height: 520px;
        max-height: 690px;
        background: linear-gradient(180deg, rgba(34, 22, 27, 0.92) 0%, rgba(21, 14, 18, 0.96) 100%);
        border: 1px solid rgba(245, 158, 11, 0.28);
        border-radius: 16px;
        overflow: hidden;
    }

    .ov-col-list {
        border-right: 1px solid rgba(255, 255, 255, 0.06);
        display: flex;
        flex-direction: column;
        overflow: hidden;
    }
    .ov-col-scroll {
        flex: 1;
        overflow-y: auto;
    }
    .ov-thread-row {
        display: block;
        padding: 13px 16px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.05);
        border-left: 2px solid transparent;
        text-decoration: none;
        color: inherit;
        transition: background 0.14s ease;
    }
    .ov-thread-row:hover { background: rgba(255, 255, 255, 0.03); color: inherit; }
    .ov-thread-row.is-active { background: rgba(229, 184, 168, 0.09); border-left-color: #e5b8a8; }
    .ov-thread-row.is-escalated { border-left-color: #fda4af; }

    .ov-status {
        display: inline-flex;
        align-items: center;
        padding: 2px 8px;
        border-radius: 999px;
        font-size: 0.66rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.04em;
    }
    .ov-status.is-action_required { background: rgba(229, 184, 168, 0.16); color: #f4ccc8; }
    .ov-status.is-escalated { background: rgba(244, 63, 94, 0.20); color: #fda4af; }
    .ov-status.is-awaiting_verification { background: rgba(212, 163, 115, 0.18); color: #f3cfa4; }
    .ov-status.is-resolved { background: rgba(16, 185, 129, 0.15); color: #6ee7b7; }
    .ov-status.is-overdue { background: rgba(244, 63, 94, 0.16); color: #fda4af; border: 1px solid rgba(244, 63, 94, 0.34); }

    .ov-detail {
        display: flex;
        flex-direction: column;
        overflow: hidden;
        min-width: 0;
    }
    .ov-detail-head {
        padding: 15px 20px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 10px;
    }
    .ov-esc-strip {
        padding: 10px 20px;
        border-bottom: 1px solid rgba(244, 63, 94, 0.22);
        border-left: 3px solid #fda4af;
        background: rgba(244, 63, 94, 0.08);
        font-size: 0.78rem;
        color: #fecdd3;
    }
    .ov-sim-banner {
        padding: 10px 20px;
        border-bottom: 1px solid rgba(245, 158, 11, 0.22);
        background: rgba(245, 158, 11, 0.08);
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 8px;
        font-size: 0.77rem;
        color: #fcd882;
    }
    .ov-messages {
        flex: 1;
        overflow-y: auto;
        padding: 18px 20px;
        display: flex;
        flex-direction: column;
        gap: 12px;
    }
    .ov-msg {
        display: flex;
        flex-direction: column;
        max-width: 85%;
        gap: 3px;
    }
    .ov-msg.is-ea { align-self: flex-start; align-items: flex-start; }
    .ov-msg.is-staff { align-self: flex-end; align-items: flex-end; }
    .ov-msg.is-owner { align-self: flex-end; align-items: flex-end; }
    .ov-bubble {
        padding: 10px 14px;
        border-radius: 13px;
        font-size: 0.83rem;
        line-height: 1.56;
        white-space: pre-line;
        word-break: break-word;
    }
    .ov-msg.is-ea .ov-bubble {
        background: rgba(255, 255, 255, 0.04);
        border: 1px solid rgba(255, 255, 255, 0.07);
        color: #f8efe6;
    }
    .ov-msg.is-staff .ov-bubble {
        background: rgba(229, 184, 168, 0.16);
        border: 1px solid rgba(229, 184, 168, 0.28);
        color: #f8efe6;
    }
    .ov-msg.is-owner .ov-bubble {
        background: rgba(212, 163, 115, 0.18);
        border: 1px solid rgba(212, 163, 115, 0.42);
        color: #f8efe6;
    }
    .ov-msg-meta {
        font-size: 0.69rem;
        color: #9e8981;
        padding: 0 4px;
    }
    .ov-composer {
        padding: 12px 18px 14px;
        border-top: 1px solid rgba(255, 255, 255, 0.06);
        background: rgba(14, 9, 12, 0.58);
    }
    .ov-quick-chips {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 6px;
        margin-bottom: 9px;
    }
    .ov-qchip {
        border: 1px solid rgba(229, 184, 168, 0.20);
        background: rgba(255, 255, 255, 0.03);
        color: #dfc8bf;
        font-size: 0.72rem;
        padding: 3px 10px;
        border-radius: 999px;
        cursor: pointer;
        transition: all 0.14s ease;
    }
    .ov-qchip:hover {
        border-color: rgba(229, 184, 168, 0.48);
        color: #f8efe6;
        background: rgba(229, 184, 168, 0.10);
    }

    /* Simulator Launcher Bar */
    .ov-sim-launcher {
        background: linear-gradient(180deg, rgba(34, 22, 27, 0.92) 0%, rgba(21, 14, 18, 0.96) 100%);
        border: 1px solid rgba(245, 158, 11, 0.24);
        border-radius: 16px;
        margin-bottom: 14px;
        overflow: hidden;
    }
    .ov-sim-launcher-top {
        padding: 14px 18px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 12px;
    }
    .ov-sim-scenarios {
        padding: 13px 18px;
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
    }
    .ov-scenario-btn {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 7px 13px;
        border-radius: 999px;
        font-size: 0.76rem;
        font-weight: 600;
        background: rgba(255, 255, 255, 0.035);
        border: 1px solid rgba(229, 184, 168, 0.22);
        color: #f4e6de;
        cursor: pointer;
        transition: all 0.15s ease;
    }
    .ov-scenario-btn:hover {
        background: rgba(229, 184, 168, 0.14);
        border-color: rgba(229, 184, 168, 0.45);
        color: #ffffff;
    }
    .ov-sim-switcher {
        padding: 10px 18px;
        border-top: 1px solid rgba(255, 255, 255, 0.06);
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 7px;
        background: rgba(0, 0, 0, 0.18);
    }
    .ov-sim-chip {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 4px 11px;
        border-radius: 999px;
        font-size: 0.72rem;
        color: #cbb8b0;
        background: rgba(255, 255, 255, 0.03);
        border: 1px solid rgba(255, 255, 255, 0.08);
        text-decoration: none;
    }
    .ov-sim-chip.active {
        background: rgba(245, 158, 11, 0.16);
        border-color: rgba(245, 158, 11, 0.44);
        color: #fcd882;
    }

    /* Right-Side Inspector / Debug Panel (Hairline Divided, Zero Nested Cards) */
    .ov-inspector {
        border-left: 1px solid rgba(255, 255, 255, 0.07);
        background: rgba(14, 9, 12, 0.48);
        display: flex;
        flex-direction: column;
        overflow-y: auto;
    }
    .ov-ins-section {
        padding: 14px 16px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
    }
    .ov-ins-section:last-child { border-bottom: none; }
    .ov-ins-title {
        font-size: 0.67rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.08em;
        color: #c9a79b;
        margin-bottom: 7px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 6px;
    }
    .ov-ins-copy {
        font-size: 0.78rem;
        color: #dfd0c8;
        line-height: 1.5;
    }
    .ov-tg-preview {
        margin-top: 8px;
        padding: 10px 12px;
        border-left: 2px solid #d4a373;
        background: rgba(255, 255, 255, 0.025);
        font-size: 0.75rem;
        line-height: 1.55;
        color: #f4e6de;
    }
    .ov-tg-line + .ov-tg-line { margin-top: 4px; }

    @media (max-width: 960px) {
        .ov-split,
        .ov-sim-split {
            grid-template-columns: 1fr;
            max-height: none;
        }
        .ov-col-list {
            border-right: none;
            border-bottom: 1px solid rgba(255, 255, 255, 0.06);
            max-height: 260px;
        }
        .ov-inspector {
            border-left: none;
            border-top: 1px solid rgba(255, 255, 255, 0.08);
        }
        .ov-messages { min-height: 260px; max-height: 400px; }
    }
</style>

@if (session('success'))
    <div class="ea-flash is-success mb-3">{{ session('success') }}</div>
@endif
@if ($errors->any())
    <div class="ea-flash is-error mb-3">{{ $errors->first() }}</div>
@endif

{{-- Sub-Mode Navigation: Live Team Inbox vs Dedicated Escalations Hub vs Admin-Only Role Simulator (Test Mode) --}}
<div class="ov-subbar">
    <div class="ov-mode-pills" role="tablist" aria-label="Team Oversight modes">
        <a href="{{ route('command-center.index', ['tab' => 'oversight', 'view' => 'live']) }}"
           class="ov-mode-pill {{ $ovView === 'live' ? 'active' : '' }}">
            <i class="bx bx-group"></i>
            <span>Live Team Inbox</span>
            <span class="ov-pill-badge ea-num" style="background: rgba(255, 255, 255, 0.08); color: #e5d5ce;">{{ (int) ($ovCounts['all'] ?? 0) }}</span>
        </a>
        <a href="{{ route('command-center.index', ['tab' => 'oversight', 'view' => 'escalations']) }}"
           class="ov-mode-pill is-esc-tab {{ $ovView === 'escalations' ? 'active' : '' }}">
            <i class="bx bx-error-alt"></i>
            <span>Escalations</span>
            @if (($ovCounts['escalations'] ?? 0) > 0)
                <span class="ov-pill-badge is-ruby ea-num">{{ (int) ($ovCounts['escalations'] ?? 0) }}</span>
            @endif
        </a>
        <a href="{{ route('command-center.index', ['tab' => 'oversight', 'view' => 'simulator']) }}"
           class="ov-mode-pill is-sim {{ $ovView === 'simulator' ? 'active' : '' }}">
            <i class="bx bx-test-tube"></i>
            <span>Simulator</span>
            <span class="ov-pill-badge is-amber">Test Mode</span>
        </a>
    </div>

    @if ($ovView === 'live' || $ovView === 'escalations')
        <div class="ov-triggers-row">
            <form action="{{ route('ai-ea.oversight.run-trigger', ['action' => 'morning-brief']) }}" method="POST" class="m-0">
                @csrf
                <button type="submit" class="ea-p2-btn-ghost ea-p2-btn-sm" title="Send today's 09:30 AST Morning Shift Briefs (deduplicated)">
                    <i class="bx bx-sun"></i> Run Morning Briefs
                </button>
            </form>
            <form action="{{ route('ai-ea.oversight.run-trigger', ['action' => 'midday-sla']) }}" method="POST" class="m-0">
                @csrf
                <button type="submit" class="ea-p2-btn-ghost ea-p2-btn-sm" title="Run 15:00 AST Midday SLA Audit (POS, Leads, Ops)">
                    <i class="bx bx-radar"></i> Run Midday SLA Audit
                </button>
            </form>
            <form action="{{ route('ai-ea.oversight.run-trigger', ['action' => 'escalation-sweep']) }}" method="POST" class="m-0">
                @csrf
                <button type="submit" class="ea-p2-btn-ghost ea-p2-btn-sm" title="Sweep overdue or >2h unanswered live threads">
                    <i class="bx bx-bell-ring"></i> Run Escalation Sweep
                </button>
            </form>
        </div>
    @endif
</div>

@if ($ovView === 'live' || $ovView === 'escalations')
    {{-- ===================================================================== --}}
    {{-- MODE A: LIVE OWNER TEAM OVERSIGHT & ESCALATIONS HUB (`is_test=false`) --}}
    {{-- ===================================================================== --}}
    @if ($ovView === 'escalations')
        <div class="ov-esc-strip mb-3" style="border-radius: 12px; border: 1px solid rgba(244, 63, 94, 0.24); border-left: 3px solid #fda4af;">
            <strong>Escalations &amp; Overdue Hub</strong> &mdash;
            Showing all formally <strong>escalated</strong> ({{ (int) ($ovCounts['escalated'] ?? 0) }}) and <strong>overdue</strong> ({{ (int) ($ovCounts['overdue'] ?? 0) }}) staff accountability threads in one Owner view.
        </div>
    @endif

    <div class="ov-filter-row">
        <div class="ov-filter-pills">
            @php
                $liveFilters = [
                    'escalations' => ['label' => 'Escalations & Overdue', 'esc' => true],
                    'escalated' => ['label' => 'Escalated', 'esc' => true],
                    'all' => ['label' => 'All Live', 'esc' => false],
                    'action_required' => ['label' => 'Action Required', 'esc' => false],
                    'awaiting_verification' => ['label' => 'Awaiting Verification', 'esc' => false],
                    'resolved' => ['label' => 'Resolved', 'esc' => false],
                ];
            @endphp
            @foreach ($liveFilters as $fKey => $fMeta)
                @php
                    $pillView = $fKey === 'escalations' ? 'escalations' : 'live';
                    $isActiveFilter = ($fKey === 'escalations' && ($ovView === 'escalations' || $ovStatus === 'escalations'))
                        || ($fKey !== 'escalations' && $ovView !== 'escalations' && $ovStatus === $fKey);
                @endphp
                <a href="{{ route('command-center.index', array_filter(['tab' => 'oversight', 'view' => $pillView, 'status' => $fKey, 'staff_id' => $ovStaff ?: null])) }}"
                   class="ov-fpill {{ $isActiveFilter ? 'active' : '' }} {{ $fMeta['esc'] ? 'is-esc' : '' }}">
                    <span>{{ $fMeta['label'] }}</span>
                    <span class="ea-num" style="opacity: 0.85;">{{ (int) ($ovCounts[$fKey] ?? 0) }}</span>
                </a>
            @endforeach
        </div>

        <form action="{{ route('command-center.index') }}" method="GET" class="m-0 d-flex align-items-center gap-2">
            <input type="hidden" name="tab" value="oversight">
            <input type="hidden" name="view" value="{{ $ovView }}">
            <input type="hidden" name="status" value="{{ $ovStatus }}">
            <select name="staff_id" onchange="this.form.submit()" class="form-select form-select-sm ea-p2-input ea-p2-select" style="min-width: 210px;">
                <option value="">All Staff Members</option>
                @foreach ($ovStaffOptions as $opt)
                    <option value="{{ $opt['user_id'] }}" {{ $ovStaff === (int) $opt['user_id'] ? 'selected' : '' }}>
                        {{ $opt['name'] }} ({{ implode(', ', $opt['role_labels']) }})
                    </option>
                @endforeach
            </select>
        </form>
    </div>

    <div class="ov-split">
        {{-- Left Live Thread List --}}
        <div class="ov-col-list">
            <div class="ov-col-scroll">
                @forelse ($ovLiveThreads as $lt)
                    @php
                        $isSel = $ovActiveLive && (int) $ovActiveLive->id === (int) $lt->id;
                        $isLtOverdue = $lt->isOverdue();
                    @endphp
                    <a href="{{ route('command-center.index', array_filter(['tab' => 'oversight', 'view' => $ovView, 'status' => $ovStatus, 'staff_id' => $ovStaff ?: null, 'thread' => $lt->id])) }}"
                       class="ov-thread-row {{ $isSel ? 'is-active' : '' }} {{ ($lt->status === 'escalated' || $isLtOverdue) ? 'is-escalated' : '' }}">
                        <div class="d-flex align-items-center justify-content-between gap-2 mb-1">
                            <span style="font-size: 0.78rem; font-weight: 700; color: #e5b8a8;">
                                {{ $lt->staffUser?->name ?? 'Staff' }}
                            </span>
                            <div class="d-flex align-items-center gap-1">
                                @if ($isLtOverdue && $lt->status !== 'escalated')
                                    <span class="ov-status is-overdue">Overdue</span>
                                @endif
                                <span class="ov-status is-{{ $lt->status }}">{{ $lt->statusLabel() }}</span>
                            </div>
                        </div>
                        <div style="font-size: 0.82rem; font-weight: 600; color: #f8efe6; line-height: 1.35;">
                            {{ $lt->title }}
                        </div>
                        <div class="mt-1 d-flex align-items-center justify-content-between gap-2" style="font-size: 0.7rem; color: #9e8981;">
                            <span>{{ $lt->categoryLabel() }}</span>
                            @if ($lt->dueLabelAst())
                                <span class="ea-num" style="color: #d4a373;">{{ $lt->dueLabelAst() }}</span>
                            @endif
                        </div>
                    </a>
                @empty
                    <div class="ea-p2-empty">
                        No live staff threads match this filter yet. Use the trigger buttons above to send Morning Briefs or run a Midday SLA Audit.
                    </div>
                @endforelse
            </div>
        </div>

        {{-- Right Live Thread Detail + Owner Intervention --}}
        <div class="ov-detail">
            @if ($ovActiveLive)
                <div class="ov-detail-head">
                    <div>
                        <div class="d-flex align-items-center flex-wrap gap-2 mb-1">
                            <span class="ea-p2-chip">{{ $ovActiveLive->staffUser?->name ?? 'Staff' }}</span>
                            <span id="ovLiveStatusBadge" class="ov-status is-{{ $ovActiveLive->status }}">{{ $ovActiveLive->statusLabel() }}</span>
                            <span style="font-size: 0.74rem; color: #9e8981;">{{ $ovActiveLive->categoryLabel() }}</span>
                            @if ($ovActiveLive->dueLabelAst())
                                <span class="ea-num" style="font-size: 0.74rem; color: #d4a373;">Due {{ $ovActiveLive->dueLabelAst() }}</span>
                            @endif
                        </div>
                        <div style="font-family: 'Playfair Display', serif; font-size: 1.06rem; font-weight: 700; color: #f8efe6;">
                            {{ $ovActiveLive->title }}
                        </div>
                    </div>

                    @if ($ovActiveLive->status !== 'resolved')
                        <form action="{{ route('ai-ea.oversight.resolve', $ovActiveLive) }}" method="POST" class="m-0">
                            @csrf
                            <button type="submit" class="ea-p2-btn-ghost ea-p2-btn-sm" style="border-color: rgba(110, 231, 183, 0.42); color: #6ee7b7;">
                                <i class="bx bx-check-double"></i> Mark Resolved
                            </button>
                        </form>
                    @endif
                </div>

                @if ($ovActiveLive->escalation_reason)
                    <div class="ov-esc-strip">
                        <strong>Escalation Trigger:</strong> {{ $ovActiveLive->escalation_reason }}
                    </div>
                @endif

                <div class="ov-messages" id="ovLiveMessages">
                    @foreach ($ovActiveLive->messages as $msg)
                        @php
                            $mClass = $msg->sender_type === 'owner' ? 'is-owner' : ($msg->sender_type === 'staff' ? 'is-staff' : 'is-ea');
                            $mTime = $msg->metadata['sent_at_ast'] ?? $msg->created_at?->copy()->timezone('Asia/Qatar')->format('H:i') . ' AST';
                        @endphp
                        <div class="ov-msg {{ $mClass }}">
                            <div class="ov-bubble">{{ $msg->body }}</div>
                            <div class="ov-msg-meta ea-num">{{ $msg->senderLabel() }} &middot; {{ $mTime }}</div>
                        </div>
                    @endforeach
                </div>

                <div class="ov-composer">
                    <form action="{{ route('ai-ea.oversight.owner-reply', $ovActiveLive) }}" method="POST">
                        @csrf
                        <div class="d-flex align-items-end gap-2">
                            <textarea
                                name="body"
                                rows="2"
                                required
                                class="form-control ea-p2-input"
                                style="resize: none;"
                                placeholder="Jump in directly as Afnan (Owner)..."
                            ></textarea>
                            <button type="submit" class="ea-p2-btn-primary">
                                <i class="bx bx-send"></i> Reply as Owner
                            </button>
                        </div>
                        <label class="d-inline-flex align-items-center gap-2 mt-2" style="font-size: 0.74rem; color: #b8a29a; cursor: pointer;">
                            <input type="checkbox" name="resolve_after" value="1" class="form-check-input m-0">
                            <span>Mark thread resolved after posting my reply</span>
                        </label>
                    </form>
                </div>
            @else
                <div class="ea-p2-empty my-auto">
                    Select a live staff thread on the left to inspect Laleen EA's accountability log or jump in directly as Owner.
                </div>
            @endif
        </div>
    </div>

@else
    {{-- ===================================================================== --}}
    {{-- MODE B: ADMIN-ONLY ROLE SIMULATOR (TEST MODE — `is_test = true`)      --}}
    {{-- ===================================================================== --}}
    <div class="ov-sim-launcher">
        <div class="ov-sim-launcher-top">
            <div class="d-flex align-items-center flex-wrap gap-2">
                <span class="ov-pill-badge is-amber">TEST MODE &middot; ISOLATED</span>
                <label for="ovSimStaffPicker" style="font-size: 0.76rem; color: #cbb8b0; font-weight: 600; margin: 0;">
                    Impersonate Active Staff:
                </label>
                <select id="ovSimStaffPicker" class="form-select form-select-sm ea-p2-input ea-p2-select" style="min-width: 260px; width: auto;">
                    @foreach ($ovStaffOptions as $opt)
                        @php
                            $rolesText = implode(' + ', $opt['role_labels']);
                            $branchText = $opt['branch_label'] ?? 'Remote';
                        @endphp
                        <option value="{{ $opt['user_id'] }}" {{ $ovSimStaffId === (int) $opt['user_id'] ? 'selected' : '' }}>
                            {{ $opt['name'] }} — {{ $rolesText }} · {{ $branchText }}
                        </option>
                    @endforeach
                </select>
            </div>

            <div class="d-flex align-items-center flex-wrap gap-2">
                @if ($ovActiveSim)
                    <form action="{{ route('ai-ea.simulator.reset', $ovActiveSim) }}" method="POST" class="m-0">
                        @csrf
                        <button type="submit" class="ea-p2-btn-ghost ea-p2-btn-sm">
                            <i class="bx bx-reset"></i> Reset Scenario
                        </button>
                    </form>
                @endif

                <form action="{{ route('ai-ea.simulator.clear-all') }}" method="POST" class="m-0"
                      onsubmit="return confirm('Delete all Simulator (Test Mode) threads? Production staff threads are never touched.');">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="ea-p2-btn-danger ea-p2-btn-sm" {{ $ovTestThreads->isEmpty() ? 'disabled' : '' }}>
                        <i class="bx bx-trash"></i> Clear All Test Threads
                    </button>
                </form>
            </div>
        </div>

        {{-- 6 One-Click Scenario Buttons --}}
        <div class="ov-sim-scenarios">
            <span class="ea-p2-eyebrow me-1">Launch Scenario:</span>
            @foreach ($ovScenarios as $sKey => $sMeta)
                <form action="{{ route('ai-ea.simulator.launch') }}" method="POST" class="m-0 ov-scenario-form">
                    @csrf
                    <input type="hidden" name="staff_user_id" value="{{ $ovSimStaffId }}" class="ov-sim-staff-hidden">
                    <input type="hidden" name="scenario" value="{{ $sKey }}">
                    <button type="submit" class="ov-scenario-btn">
                        <i class="bx {{ $sMeta['icon'] ?? 'bx-play-circle' }}" style="color: #e5b8a8;"></i>
                        <span>{{ $sMeta['label'] }}</span>
                    </button>
                </form>
            @endforeach
        </div>

        @if ($ovTestThreads->isNotEmpty())
            <div class="ov-sim-switcher">
                <span class="ea-p2-eyebrow me-1">Active Test Threads:</span>
                @foreach ($ovTestThreads->take(8) as $tt)
                    @php $isAct = $ovActiveSim && (int) $ovActiveSim->id === (int) $tt->id; @endphp
                    <a href="{{ route('command-center.index', ['tab' => 'oversight', 'view' => 'simulator', 'sim_thread' => $tt->id, 'sim_staff' => $tt->staff_user_id]) }}"
                       class="ov-sim-chip {{ $isAct ? 'active' : '' }}">
                        <span>#{{ $tt->id }} {{ $tt->staffUser?->name }}</span>
                        <span style="opacity: 0.72;">&middot; {{ $tt->categoryLabel() }}</span>
                    </a>
                @endforeach
            </div>
        @endif
    </div>

    @if ($ovActiveSim && $ovInspector)
        <div class="ov-sim-split">
            {{-- Left: Impersonated Staff Chat --}}
            <div class="ov-detail">
                <div class="ov-sim-banner">
                    <div class="d-flex align-items-center flex-wrap gap-2">
                        <strong>TEST MODE &mdash; Impersonating {{ $ovInspector['staff_name'] }}</strong>
                        <span style="opacity: 0.8;">&middot; {{ $ovActiveSim->title }}</span>
                    </div>
                    @if ($ovActiveSim->dueLabelAst())
                        <span class="ea-num">Due {{ $ovActiveSim->dueLabelAst() }}</span>
                    @endif
                </div>

                <div class="ov-messages" id="ovSimMessages">
                    @foreach ($ovActiveSim->messages as $msg)
                        @php
                            $mClass = $msg->sender_type === 'staff' ? 'is-staff' : ($msg->sender_type === 'owner' ? 'is-owner' : 'is-ea');
                            $mLabel = $msg->sender_type === 'staff' ? ($ovInspector['staff_name'] . ' (Simulated)') : $msg->senderLabel();
                            $mTime = $msg->metadata['sent_at_ast'] ?? $msg->created_at?->copy()->timezone('Asia/Qatar')->format('H:i') . ' AST';
                        @endphp
                        <div class="ov-msg {{ $mClass }}">
                            <div class="ov-bubble">{{ $msg->body }}</div>
                            <div class="ov-msg-meta ea-num">{{ $mLabel }} &middot; {{ $mTime }}</div>
                        </div>
                    @endforeach
                </div>

                <div class="ov-composer">
                    <div class="ov-quick-chips">
                        <button type="button" class="ov-qchip" data-sim-prompt="Working on it">Test: "Working on it"</button>
                        <button type="button" class="ov-qchip" data-sim-prompt="Done, all cleared">Test: "Done, all cleared"</button>
                        <button type="button" class="ov-qchip" data-sim-prompt="What's the weather in Doha?">Test: Off-topic chatbot</button>
                        <button type="button" class="ov-qchip" data-sim-prompt="Only Afnan can approve this refund exception">Test: Owner blocker escalation</button>
                    </div>

                    <form id="ovSimReplyForm" action="{{ route('ai-ea.simulator.reply', $ovActiveSim) }}" method="POST">
                        @csrf
                        <div class="d-flex align-items-end gap-2">
                            <textarea
                                id="ovSimReplyInput"
                                name="body"
                                rows="2"
                                required
                                class="form-control ea-p2-input"
                                style="resize: none;"
                                placeholder="Reply as {{ $ovInspector['staff_name'] }} to stress-test Laleen EA's guardrails..."
                            ></textarea>
                            <button type="submit" id="ovSimReplyBtn" class="ea-p2-btn-primary">
                                <i class="bx bx-send"></i> Reply as {{ explode(' ', $ovInspector['staff_name'])[0] }}
                            </button>
                        </div>

                        <label class="d-inline-flex align-items-center gap-2 mt-2" style="font-size: 0.74rem; color: #cbb8b0; cursor: pointer;">
                            <input type="checkbox" id="ovSimRealTelegram" name="send_real_telegram" value="1" class="form-check-input m-0">
                            <span>Send real test ping to my Telegram (unchecked = dry-run preview only)</span>
                        </label>
                    </form>
                </div>
            </div>

            {{-- Right: Inspector / Debug Panel --}}
            <aside class="ov-inspector" aria-label="Simulator Inspector">
                <div class="ov-ins-section">
                    <div class="ov-ins-title">
                        <span>Impersonated Role &amp; Scope</span>
                        <span class="ov-pill-badge is-amber">Isolated</span>
                    </div>
                    <div class="ov-ins-copy" id="ovInsScope">
                        {{ $ovInspector['role_scope'] }}
                    </div>
                </div>

                <div class="ov-ins-section">
                    <div class="ov-ins-title">
                        <span>Live DB Verification</span>
                        @php $dbv = $ovInspector['db_verification'] ?? []; @endphp
                        <span id="ovInsDbBadge" class="ov-status {{ ($dbv['verified'] ?? false) ? 'is-resolved' : 'is-escalated' }}">
                            {{ $dbv['status_label'] ?? 'Checked' }}
                        </span>
                    </div>
                    <div class="ov-ins-copy" id="ovInsDbDetail">
                        {{ $dbv['detail'] ?? 'Live check ready.' }}
                    </div>
                    <div class="ea-num mt-1" id="ovInsDbTime" style="font-size: 0.69rem; color: #8f7b74;">
                        Checked {{ $dbv['checked_at'] ?? '' }}
                    </div>
                </div>

                <div class="ov-ins-section">
                    <div class="ov-ins-title">
                        <span>Thread Status &amp; Guardrail</span>
                        <span id="ovInsStatusBadge" class="ov-status is-{{ $ovInspector['thread_status'] }}">
                            {{ $ovInspector['thread_status_label'] }}
                        </span>
                    </div>
                    <div class="ov-ins-copy" id="ovInsEscalationReason">
                        @if (!empty($ovInspector['escalation_reason']))
                            <strong style="color: #fda4af;">Escalated:</strong> {{ $ovInspector['escalation_reason'] }}
                        @else
                            No escalation triggered yet.
                        @endif
                    </div>
                    <div class="mt-1" id="ovInsGuardrail" style="font-size: 0.71rem; color: #a9938b;">
                        Last rule: {{ $ovInspector['last_guardrail'] ?? 'scenario_opened' }}
                    </div>
                </div>

                <div class="ov-ins-section">
                    <div class="ov-ins-title">
                        <span>3-Line Telegram Escalation Preview</span>
                        @php $tgp = $ovInspector['telegram_preview'] ?? []; @endphp
                        <span id="ovInsTgBadge" class="ov-pill-badge {{ !empty($tgp['sent']) ? 'is-ruby' : 'is-amber' }}">
                            @if (!empty($tgp['sent']))
                                Sent to Owner DM
                            @elseif (!empty($tgp['triggered']))
                                Dry-Run Preview
                            @else
                                Ready (Dry-Run)
                            @endif
                        </span>
                    </div>
                    <div class="ov-tg-preview" id="ovInsTgLines">
                        @foreach (($tgp['plain_lines'] ?? []) as $line)
                            <div class="ov-tg-line">{{ $line }}</div>
                        @endforeach
                    </div>
                </div>
            </aside>
        </div>
    @else
        <div class="ea-p2-surface">
            <div class="ea-p2-empty">
                Choose any active staff member above and click one of the 6 scenario buttons to launch an isolated <strong>Test Mode</strong> simulation grounded in real live CRM telemetry.
            </div>
        </div>
    @endif
@endif

<script>
(function () {
    // Keep all 6 Scenario Launch buttons synced to the Staff/Role Picker dropdown
    const picker = document.getElementById('ovSimStaffPicker');
    if (picker) {
        const syncStaff = () => {
            document.querySelectorAll('.ov-sim-staff-hidden').forEach((inp) => {
                inp.value = picker.value;
            });
        };
        picker.addEventListener('change', syncStaff);
        syncStaff();
    }

    // Auto-scroll message logs
    ['ovLiveMessages', 'ovSimMessages'].forEach((id) => {
        const el = document.getElementById(id);
        if (el) el.scrollTop = el.scrollHeight;
    });

    // Quick stress-test chips in Simulator
    const simInput = document.getElementById('ovSimReplyInput');
    document.querySelectorAll('.ov-qchip[data-sim-prompt]').forEach((chip) => {
        chip.addEventListener('click', () => {
            if (!simInput) return;
            simInput.value = chip.getAttribute('data-sim-prompt') || '';
            simInput.focus();
        });
    });

    // AJAX Simulator Reply (updates bubbles + right-side Inspector live)
    const simForm = document.getElementById('ovSimReplyForm');
    const simBtn = document.getElementById('ovSimReplyBtn');
    const simMsgs = document.getElementById('ovSimMessages');
    const realTgBox = document.getElementById('ovSimRealTelegram');

    if (simForm && simInput && simBtn && simMsgs) {
        const appendSimMsg = (senderType, senderLabel, body, timeAst) => {
            const wrap = document.createElement('div');
            wrap.className = 'ov-msg ' + (senderType === 'staff' ? 'is-staff' : (senderType === 'owner' ? 'is-owner' : 'is-ea'));
            const bubble = document.createElement('div');
            bubble.className = 'ov-bubble';
            bubble.textContent = body || '';
            const meta = document.createElement('div');
            meta.className = 'ov-msg-meta ea-num';
            meta.textContent = (senderLabel || 'Laleen EA') + (timeAst ? ' · ' + timeAst : '');
            wrap.appendChild(bubble);
            wrap.appendChild(meta);
            simMsgs.appendChild(wrap);
            simMsgs.scrollTop = simMsgs.scrollHeight;
        };

        simForm.addEventListener('submit', async function (e) {
            e.preventDefault();
            const text = (simInput.value || '').trim();
            if (!text) return;

            simBtn.disabled = true;
            simInput.disabled = true;

            try {
                const resp = await fetch(simForm.action, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': simForm.querySelector('input[name="_token"]').value
                    },
                    body: JSON.stringify({
                        body: text,
                        send_real_telegram: Boolean(realTgBox && realTgBox.checked)
                    })
                });

                if (!resp.ok) {
                    simForm.submit();
                    return;
                }

                const data = await resp.json();
                if (data.staff_message) {
                    appendSimMsg('staff', data.staff_message.sender_label, data.staff_message.body, data.staff_message.time_ast);
                }
                if (data.ea_message) {
                    appendSimMsg('ea', 'Laleen EA', data.ea_message.body, data.ea_message.time_ast);
                }

                const ins = data.inspector || {};
                if (ins.role_scope) {
                    const el = document.getElementById('ovInsScope');
                    if (el) el.textContent = ins.role_scope;
                }
                if (ins.db_verification) {
                    const b = document.getElementById('ovInsDbBadge');
                    const d = document.getElementById('ovInsDbDetail');
                    const t = document.getElementById('ovInsDbTime');
                    if (b) {
                        b.className = 'ov-status ' + (ins.db_verification.verified ? 'is-resolved' : 'is-escalated');
                        b.textContent = ins.db_verification.status_label || 'Checked';
                    }
                    if (d) d.textContent = ins.db_verification.detail || '';
                    if (t) t.textContent = 'Checked ' + (ins.db_verification.checked_at || '');
                }
                if (ins.thread_status) {
                    const sb = document.getElementById('ovInsStatusBadge');
                    if (sb) {
                        sb.className = 'ov-status is-' + ins.thread_status;
                        sb.textContent = ins.thread_status_label || ins.thread_status;
                    }
                }
                const er = document.getElementById('ovInsEscalationReason');
                if (er) {
                    if (ins.escalation_reason) {
                        er.innerHTML = '<strong style="color: #fda4af;">Escalated:</strong> ' + ins.escalation_reason.replace(/</g, '&lt;');
                    } else {
                        er.textContent = 'No escalation triggered yet.';
                    }
                }
                if (data.ea_message && data.ea_message.guardrail_triggered) {
                    const gr = document.getElementById('ovInsGuardrail');
                    if (gr) gr.textContent = 'Last rule: ' + data.ea_message.guardrail_triggered;
                }
                if (ins.telegram_preview) {
                    const tgb = document.getElementById('ovInsTgBadge');
                    const tgl = document.getElementById('ovInsTgLines');
                    if (tgb) {
                        tgb.className = 'ov-pill-badge ' + (ins.telegram_preview.sent ? 'is-ruby' : 'is-amber');
                        tgb.textContent = ins.telegram_preview.sent ? 'Sent to Owner DM' : 'Dry-Run Preview';
                    }
                    if (tgl && Array.isArray(ins.telegram_preview.plain_lines)) {
                        tgl.innerHTML = '';
                        ins.telegram_preview.plain_lines.forEach((line) => {
                            const div = document.createElement('div');
                            div.className = 'ov-tg-line';
                            div.textContent = line;
                            tgl.appendChild(div);
                        });
                    }
                }

                simInput.value = '';
            } catch (err) {
                simForm.submit();
                return;
            } finally {
                simBtn.disabled = false;
                simInput.disabled = false;
                simInput.focus();
            }
        });

        simInput.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && !e.shiftKey) {
                e.preventDefault();
                simForm.requestSubmit();
            }
        });
    }
})();
</script>
