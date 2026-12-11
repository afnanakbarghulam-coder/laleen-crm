@extends('layouts.app')
@section('title', 'Agent Scorecard & Shift Log')

@section('content')
    @php
        $viewer = auth()->user();
        $isAdminShiftUser = (bool) ($viewer?->isAdmin());
        $canManageAllShifts = (bool) ($viewer && ($viewer->isAdmin() || $viewer->isSalesCoordinator()));
        $isChatAgentViewer = (bool) ($viewer && $viewer->role === 'agent');
        $canUseOneClickPunch = $isChatAgentViewer || $canManageAllShifts;
        $showAgentColumn = !$selectedAgent;
        $ledgerColspan = 6 + ($showAgentColumn ? 1 : 0) + ($canManageAllShifts ? 1 : 0);

        $baseQuery = [
            'tab' => 'shifts',
            'from' => $logsFrom->format('Y-m-d'),
            'to' => $logsTo->format('Y-m-d'),
        ];
        if ($selectedMonth) {
            $baseQuery['month'] = $selectedMonth;
        }

        $openShiftMapForJs = $todayOpenShiftsByAgent->mapWithKeys(function ($log, $uid) {
            return [
                (string) $uid => [
                    'id' => $log->id,
                    'shift' => $log->shift,
                    'shift_label' => \App\Models\AgentShiftLog::SHIFTS[$log->shift] ?? ucfirst($log->shift),
                    'check_in_label' => $log->check_in_time
                        ? \Illuminate\Support\Carbon::parse($log->check_in_time, \App\Models\AgentShiftLog::SHIFT_TIMEZONE)->format('g:i A')
                        : '—',
                    'check_in_iso' => $log->windowStart()->toIso8601String(),
                    'check_out_url' => route('kpi.agent-shift-logs.check-out', $log),
                ],
            ];
        })->all();
    @endphp

    <style>
        .ag-tabs {
            display: flex;
            align-items: center;
            gap: 22px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.08);
            margin-bottom: 22px;
        }
        .ag-tab-btn {
            position: relative;
            background: transparent;
            border: none;
            padding: 0 0 11px;
            font-size: 13.5px;
            font-weight: 600;
            color: #a8968f;
            cursor: pointer;
            transition: color 0.15s ease;
        }
        .ag-tab-btn:hover { color: #f8efe6; }
        .ag-tab-btn.is-active { color: #f8efe6; }
        .ag-tab-btn.is-active::after {
            content: '';
            position: absolute;
            left: 0;
            right: 0;
            bottom: -1px;
            height: 2px;
            background: #d98f83;
            border-radius: 2px;
        }

        .ag-page-head {
            display: flex;
            align-items: flex-end;
            justify-content: space-between;
            gap: 14px;
            flex-wrap: wrap;
            margin-bottom: 18px;
        }
        .ag-page-title {
            font-size: 20px;
            font-weight: 700;
            color: #f8efe6;
            margin: 0 0 4px;
            letter-spacing: -0.01em;
        }
        .ag-page-sub {
            font-size: 12.5px;
            color: #b8a29a;
            margin: 0;
        }

        /* 1-Click Shift Check-In / Check-Out Bar */
        .ag-shift-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 14px;
            flex-wrap: wrap;
            padding: 14px 18px;
            border-radius: 16px;
            background: linear-gradient(180deg, rgba(34, 22, 27, 0.92) 0%, rgba(21, 14, 18, 0.96) 100%);
            border: 1px solid rgba(229, 184, 168, 0.18);
            margin-bottom: 18px;
        }
        .ag-shift-bar.is-live {
            border-color: rgba(110, 231, 183, 0.3);
        }
        .ag-shift-bar-left {
            display: flex;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
            min-width: 0;
        }
        .ag-shift-bar-right {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }
        .ag-shift-date-chip {
            font-size: 12px;
            font-weight: 600;
            color: #d9c3ba;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .ag-shift-date-chip i { color: #d98f83; font-size: 15px; }
        .ag-live-dot {
            width: 8px;
            height: 8px;
            border-radius: 50%;
            background: #6ee7b7;
            box-shadow: 0 0 0 4px rgba(110, 231, 183, 0.18);
            display: inline-block;
            flex-shrink: 0;
        }
        .ag-live-status-text {
            font-size: 13px;
            font-weight: 600;
            color: #f8efe6;
        }
        .ag-live-status-text .ag-elapsed {
            color: #6ee7b7;
            font-weight: 700;
        }
        .ag-shift-seg {
            display: inline-flex;
            padding: 3px;
            border-radius: 10px;
            background: rgba(255, 255, 255, 0.04);
            border: 1px solid rgba(255, 255, 255, 0.08);
            gap: 2px;
        }
        .ag-shift-seg-btn {
            border: none;
            background: transparent;
            color: #b8a29a;
            font-size: 12px;
            font-weight: 600;
            padding: 5px 12px;
            border-radius: 7px;
            cursor: pointer;
            transition: all 0.14s ease;
        }
        .ag-shift-seg-btn.is-selected {
            background: rgba(217, 143, 131, 0.2);
            color: #f8efe6;
        }
        .ag-shift-agent-select {
            background: rgba(255, 255, 255, 0.04);
            border: 1px solid rgba(229, 184, 168, 0.2);
            border-radius: 9px;
            color: #f8efe6;
            font-size: 12.5px;
            font-weight: 600;
            height: 34px;
            padding: 0 10px;
            outline: none;
        }
        .ag-shift-agent-select option { background: #1e1618; color: #f8efe6; }
        .ag-punch-btn {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            height: 36px;
            padding: 0 16px;
            border-radius: 10px;
            font-size: 13px;
            font-weight: 700;
            border: 1px solid transparent;
            cursor: pointer;
            transition: all 0.15s ease;
            white-space: nowrap;
        }
        .ag-punch-btn.is-in {
            background: #d98f83;
            color: #1c1315;
        }
        .ag-punch-btn.is-in:hover {
            background: #e5b8a8;
        }
        .ag-punch-btn.is-out {
            background: rgba(212, 163, 115, 0.18);
            border-color: rgba(212, 163, 115, 0.45);
            color: #f4d6b0;
        }
        .ag-punch-btn.is-out:hover {
            background: rgba(212, 163, 115, 0.3);
            color: #fff;
        }
        .ag-punch-btn:disabled {
            opacity: 0.6;
            cursor: wait;
        }
        .ag-punch-msg {
            font-size: 12px;
            padding: 4px 10px;
            border-radius: 8px;
        }
        .ag-punch-msg.is-ok {
            color: #6ee7b7;
            background: rgba(110, 231, 183, 0.1);
        }
        .ag-punch-msg.is-err {
            color: #fda4af;
            background: rgba(253, 164, 175, 0.12);
        }

        /* Toolbar: Agent Pills + Period Range */
        .ag-filter-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
            margin-bottom: 16px;
        }
        .ag-agent-pills {
            display: flex;
            align-items: center;
            gap: 6px;
            flex-wrap: wrap;
        }
        .ag-agent-pill {
            display: inline-flex;
            align-items: center;
            height: 32px;
            padding: 0 12px;
            border-radius: 999px;
            font-size: 12.5px;
            font-weight: 600;
            text-decoration: none;
            color: #b8a29a;
            background: rgba(255, 255, 255, 0.03);
            border: 1px solid rgba(255, 255, 255, 0.08);
            transition: all 0.14s ease;
        }
        .ag-agent-pill:hover {
            color: #f8efe6;
            border-color: rgba(229, 184, 168, 0.3);
        }
        .ag-agent-pill.is-active {
            color: #1c1315;
            background: #e5b8a8;
            border-color: #e5b8a8;
        }
        .ag-date-form {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }
        .ag-date-input {
            height: 32px;
            padding: 0 10px;
            border-radius: 8px;
            background: rgba(255, 255, 255, 0.04);
            border: 1px solid rgba(255, 255, 255, 0.1);
            color: #f8efe6;
            font-size: 12.5px;
            outline: none;
        }
        .ag-date-input:focus { border-color: rgba(217, 143, 131, 0.5); }
        .ag-btn-subtle {
            height: 32px;
            padding: 0 12px;
            border-radius: 8px;
            font-size: 12.5px;
            font-weight: 600;
            background: rgba(217, 143, 131, 0.14);
            border: 1px solid rgba(229, 184, 168, 0.28);
            color: #f8efe6;
            display: inline-flex;
            align-items: center;
            gap: 5px;
            cursor: pointer;
            text-decoration: none;
            transition: all 0.14s ease;
        }
        .ag-btn-subtle:hover {
            background: rgba(217, 143, 131, 0.24);
            color: #fff;
        }
        .ag-btn-ghost {
            height: 32px;
            padding: 0 10px;
            border-radius: 8px;
            font-size: 12px;
            font-weight: 600;
            background: transparent;
            border: 1px solid rgba(255, 255, 255, 0.1);
            color: #b8a29a;
            display: inline-flex;
            align-items: center;
            gap: 5px;
            cursor: pointer;
            text-decoration: none;
        }
        .ag-btn-ghost:hover {
            color: #f8efe6;
            border-color: rgba(229, 184, 168, 0.3);
        }

        /* Minimalist 4-Metric Period Summary Strip */
        .ag-summary-strip {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 12px;
            margin-bottom: 18px;
        }
        .ag-summary-tile {
            padding: 13px 16px;
            border-radius: 14px;
            background: linear-gradient(180deg, rgba(34, 22, 27, 0.85) 0%, rgba(21, 14, 18, 0.92) 100%);
            border: 1px solid rgba(229, 184, 168, 0.13);
        }
        .ag-summary-label {
            font-size: 11px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: #9f8c85;
            margin-bottom: 5px;
        }
        .ag-summary-val {
            font-size: 20px;
            font-weight: 700;
            color: #f8efe6;
            line-height: 1.15;
        }
        .ag-summary-val .ag-unit {
            font-size: 13px;
            font-weight: 500;
            color: #9f8c85;
        }
        .ag-summary-meta {
            font-size: 11.5px;
            color: #b8a29a;
            margin-top: 4px;
        }

        /* Daily Ledger Hairline Table */
        .ag-ledger-card {
            border-radius: 16px;
            background: linear-gradient(180deg, rgba(34, 22, 27, 0.9) 0%, rgba(21, 14, 18, 0.95) 100%);
            border: 1px solid rgba(229, 184, 168, 0.14);
            overflow: hidden;
        }
        .ag-ledger-table {
            width: 100%;
            border-collapse: collapse;
            margin: 0;
        }
        .ag-ledger-table thead th {
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: #9f8c85;
            padding: 12px 14px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.07);
            white-space: nowrap;
        }
        .ag-ledger-table tbody tr.ag-ledger-row td {
            padding: 11px 14px;
            font-size: 13px;
            color: #ede1dc;
            border-bottom: 1px solid rgba(255, 255, 255, 0.05);
            vertical-align: middle;
        }
        .ag-ledger-table tbody tr.ag-ledger-row:hover td {
            background: rgba(229, 184, 168, 0.035);
        }
        .ag-ledger-table tbody tr.ag-ledger-row.is-today td {
            background: rgba(217, 143, 131, 0.055);
        }
        .ag-ledger-table tfoot td {
            padding: 13px 14px;
            font-size: 13px;
            font-weight: 700;
            color: #f8efe6;
            background: rgba(255, 255, 255, 0.03);
            border-top: 1px solid rgba(229, 184, 168, 0.2);
        }
        .ag-today-tag {
            display: inline-block;
            font-size: 10px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: #e5b8a8;
            background: rgba(217, 143, 131, 0.16);
            padding: 1px 6px;
            border-radius: 999px;
            margin-left: 6px;
        }
        .ag-hours-pill {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            font-size: 12px;
            font-weight: 600;
            padding: 2px 8px;
            border-radius: 999px;
            white-space: nowrap;
        }
        .ag-hours-pill.is-full { color: #6ee7b7; background: rgba(110, 231, 183, 0.1); }
        .ag-hours-pill.is-short { color: #f4c67a; background: rgba(217, 172, 89, 0.14); }
        .ag-hours-pill.is-live { color: #6ee7b7; background: rgba(110, 231, 183, 0.08); border: 1px dashed rgba(110, 231, 183, 0.35); }

        .ag-bk-pill {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 3px 10px;
            border-radius: 999px;
            font-size: 12.5px;
            font-weight: 700;
            border: 1px solid transparent;
            background: transparent;
            cursor: default;
            transition: all 0.14s ease;
            white-space: nowrap;
        }
        .ag-bk-pill.is-clickable { cursor: pointer; }
        .ag-bk-pill.is-hit {
            color: #6ee7b7;
            background: rgba(110, 231, 183, 0.12);
            border-color: rgba(110, 231, 183, 0.25);
        }
        .ag-bk-pill.is-partial {
            color: #f4c67a;
            background: rgba(217, 172, 89, 0.14);
            border-color: rgba(217, 172, 89, 0.26);
        }
        .ag-bk-pill.is-zero {
            color: #8f7d76;
            background: rgba(255, 255, 255, 0.03);
            border-color: rgba(255, 255, 255, 0.07);
        }
        .ag-bk-pill.is-clickable:hover {
            filter: brightness(1.15);
            transform: translateY(-1px);
        }
        .ag-pending-note {
            display: block;
            font-size: 10.5px;
            color: #a8968f;
            margin-top: 2px;
        }

        /* Inline Expandable Booking Detail Row */
        .ag-detail-row td {
            padding: 0 14px 12px !important;
            background: rgba(16, 11, 14, 0.65);
            border-bottom: 1px solid rgba(255, 255, 255, 0.07);
        }
        .ag-detail-list {
            padding: 10px 12px;
            border-top: 1px solid rgba(229, 184, 168, 0.14);
            display: flex;
            flex-direction: column;
            gap: 6px;
        }
        .ag-detail-item {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
            font-size: 12px;
            padding: 5px 0;
            border-bottom: 1px solid rgba(255, 255, 255, 0.04);
        }
        .ag-detail-item:last-child { border-bottom: none; padding-bottom: 0; }

        .ag-icon-btn {
            width: 28px;
            height: 28px;
            border-radius: 7px;
            border: 1px solid rgba(255, 255, 255, 0.09);
            background: rgba(255, 255, 255, 0.03);
            color: #c9b5ad;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 0;
            cursor: pointer;
            transition: all 0.14s ease;
        }
        .ag-icon-btn:hover { background: rgba(217, 143, 131, 0.16); color: #f8efe6; border-color: rgba(229, 184, 168, 0.35); }
        .ag-icon-btn.is-danger:hover { background: rgba(253, 164, 175, 0.16); color: #fda4af; border-color: rgba(253, 164, 175, 0.35); }

        @media (max-width: 991px) {
            .ag-summary-strip {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }
        @media (max-width: 575px) {
            .ag-summary-strip {
                grid-template-columns: 1fr;
            }
            .ag-shift-bar {
                padding: 12px 14px;
            }
        }
    </style>

    <div class="ag-tabs" role="tablist">
        <button type="button" class="agents-tab-btn ag-tab-btn {{ $activeTab === 'shifts' ? 'is-active' : '' }}" data-tab="shifts" role="tab">Agent Shift Log</button>
        <button type="button" class="agents-tab-btn ag-tab-btn {{ $activeTab === 'reports' ? 'is-active' : '' }}" data-tab="reports" role="tab">Agent Target Reports</button>
    </div>

    {{-- ================= AGENT SHIFT LOG & DAILY PERFORMANCE LEDGER ================= --}}
    <div id="agents-pane-shifts" class="agents-tab-pane {{ $activeTab === 'shifts' ? '' : 'd-none' }}">
        <div class="ag-page-head">
            <div>
                <h4 class="ag-page-title">
                    Agent Scorecard &amp; Shift Log
                    @if ($selectedAgent)
                        <span style="color:#d98f83;font-weight:600;">&mdash; {{ $selectedAgent->name }}</span>
                    @endif
                </h4>
                <p class="ag-page-sub" title="{{ \App\Support\AgentBookingQuotaCalculator::UI_TOOLTIP_COPY }}">
                    Day-by-day bookings (12 AM&ndash;12 AM Qatar time, explicit <strong>Booking Agent</strong>, excluding cancelled) paired with live shift punches.
                </p>
            </div>
            @if ($canManageAllShifts)
                <button type="button" class="ag-btn-ghost" id="manualShiftLogBtn" data-bs-toggle="modal" data-bs-target="#shiftLogModal" onclick="resetShiftLogForm()">
                    <i class="bx bx-plus"></i> Manual Log
                </button>
            @endif
        </div>

        {{-- 1-Click Shift Check-In / Check-Out Bar --}}
        @if ($canUseOneClickPunch && ($isChatAgentViewer || $agents->isNotEmpty()))
            @php
                $initialBarAgent = $punchAgent ?: $agents->first();
                $initialBarOpenShift = $initialBarAgent ? ($todayOpenShiftsByAgent->get($initialBarAgent->id)) : null;
            @endphp
            <div class="ag-shift-bar {{ $initialBarOpenShift ? 'is-live' : '' }}" id="oneClickShiftBar"
                data-check-in-url="{{ route('kpi.agent-shift-logs.check-in') }}"
                data-default-shift="{{ $defaultShiftChoice }}"
                data-is-manager="{{ $canManageAllShifts ? '1' : '0' }}">
                <div class="ag-shift-bar-left">
                    <span class="ag-shift-date-chip">
                        <i class="bx bx-time-five"></i>
                        {{ $qatarNow->format('D, d M Y') }} &middot; Qatar Time
                    </span>

                    @if ($canManageAllShifts && !$selectedAgent)
                        <select id="oneClickAgentSelect" class="ag-shift-agent-select" aria-label="Select agent for quick shift punch">
                            @foreach ($agents as $ag)
                                <option value="{{ $ag->id }}" {{ $initialBarAgent && $initialBarAgent->id === $ag->id ? 'selected' : '' }}>{{ $ag->name }}</option>
                            @endforeach
                        </select>
                    @else
                        <input type="hidden" id="oneClickAgentSelect" value="{{ $initialBarAgent?->id ?? auth()->id() }}">
                        @if ($initialBarAgent && !$isChatAgentViewer)
                            <span style="font-size:12.5px;font-weight:700;color:#e5b8a8;">{{ $initialBarAgent->name }}</span>
                        @endif
                    @endif

                    {{-- Idle State Controls (Shift Toggle) --}}
                    <div id="oneClickIdleControls" class="d-flex align-items-center gap-2 {{ $initialBarOpenShift ? 'd-none' : '' }}">
                        <div class="ag-shift-seg" role="group" aria-label="Select shift">
                            <button type="button" class="ag-shift-seg-btn {{ $defaultShiftChoice === 'morning' ? 'is-selected' : '' }}" data-shift-choice="morning">Morning</button>
                            <button type="button" class="ag-shift-seg-btn {{ $defaultShiftChoice === 'evening' ? 'is-selected' : '' }}" data-shift-choice="evening">Evening</button>
                        </div>
                    </div>

                    {{-- Active Live Status Strip --}}
                    <div id="oneClickLiveControls" class="d-flex align-items-center gap-2 {{ $initialBarOpenShift ? '' : 'd-none' }}">
                        <span class="ag-live-dot" aria-hidden="true"></span>
                        <span class="ag-live-status-text" id="oneClickLiveText"
                            data-checkin-iso="{{ $initialBarOpenShift ? $initialBarOpenShift->windowStart()->toIso8601String() : '' }}">
                            @if ($initialBarOpenShift)
                                Checked in at {{ \Illuminate\Support\Carbon::parse($initialBarOpenShift->check_in_time, \App\Models\AgentShiftLog::SHIFT_TIMEZONE)->format('g:i A') }}
                                &middot; {{ \App\Models\AgentShiftLog::SHIFTS[$initialBarOpenShift->shift] ?? ucfirst($initialBarOpenShift->shift) }} Shift
                                &middot; Elapsed <span class="ag-elapsed" id="oneClickElapsedLabel">{{ \App\Models\AgentShiftLog::formatDurationMinutes($initialBarOpenShift->elapsedMinutes($qatarNow) ?? 0) }}</span>
                            @endif
                        </span>
                    </div>
                </div>

                <div class="ag-shift-bar-right">
                    <span id="oneClickPunchFeedback" class="ag-punch-msg d-none" role="status"></span>
                    <button type="button" id="oneClickCheckInBtn" class="ag-punch-btn is-in {{ $initialBarOpenShift ? 'd-none' : '' }}">
                        <i class="bx bx-log-in-circle"></i> Check In
                    </button>
                    <button type="button" id="oneClickCheckOutBtn" class="ag-punch-btn is-out {{ $initialBarOpenShift ? '' : 'd-none' }}"
                        data-checkout-url="{{ $initialBarOpenShift ? route('kpi.agent-shift-logs.check-out', $initialBarOpenShift) : '' }}">
                        <i class="bx bx-log-out-circle"></i> Check Out
                    </button>
                </div>
            </div>
        @endif

        {{-- Agent Quick-Switch Pills + Date Range Filter --}}
        <div class="ag-filter-bar">
            <div class="ag-agent-pills" aria-label="Filter by Chat Agent">
                <a href="{{ route('kpi.agents.index', array_merge($baseQuery, ['agent' => 'all'])) }}"
                    class="ag-agent-pill {{ !$selectedAgent ? 'is-active' : '' }}">All Agents</a>
                @foreach ($agents as $ag)
                    <a href="{{ route('kpi.agents.index', array_merge($baseQuery, ['agent' => $ag->id])) }}"
                        class="ag-agent-pill {{ $selectedAgent && $selectedAgent->id === $ag->id ? 'is-active' : '' }}">
                        {{ $ag->name }}
                    </a>
                @endforeach
            </div>

            <form method="GET" action="{{ route('kpi.agents.index') }}" class="ag-date-form">
                <input type="hidden" name="tab" value="shifts">
                <input type="hidden" name="agent" value="{{ $selectedAgent ? $selectedAgent->id : 'all' }}">
                <input type="date" name="from" class="ag-date-input" value="{{ $logsFrom->format('Y-m-d') }}" aria-label="From date">
                <span style="color:#8f7d76;font-size:12px;">to</span>
                <input type="date" name="to" class="ag-date-input" value="{{ $logsTo->format('Y-m-d') }}" aria-label="To date">
                <button type="submit" class="ag-btn-subtle">Apply</button>
                @if ($hasExplicitFilter)
                    <a href="{{ route('kpi.agents.index', ['tab' => 'shifts']) }}" class="ag-btn-ghost">Reset</a>
                @endif
            </form>
        </div>

        {{-- 4-Metric Period Summary Strip --}}
        <div class="ag-summary-strip">
            <div class="ag-summary-tile">
                <div class="ag-summary-label">Total Bookings</div>
                <div class="ag-summary-val">
                    {{ $ledgerSummary['total_bookings'] }}
                    <span class="ag-unit">/ {{ $ledgerSummary['period_target'] }}</span>
                </div>
                <div class="ag-summary-meta">
                    <span style="color:{{ $ledgerSummary['attainment_pct'] >= 85 ? '#6ee7b7' : ($ledgerSummary['attainment_pct'] >= 65 ? '#f4c67a' : '#fda4af') }};font-weight:600;">
                        {{ number_format($ledgerSummary['attainment_pct'], 1) }}%
                    </span>
                    of period target ({{ $logsFrom->format('d M') }} &ndash; {{ $logsTo->format('d M') }})
                </div>
            </div>
            <div class="ag-summary-tile">
                <div class="ag-summary-label">Avg Bookings / Day</div>
                <div class="ag-summary-val">
                    {{ number_format($ledgerSummary['avg_bookings_per_day'], 1) }}
                    <span class="ag-unit">/ 13</span>
                </div>
                <div class="ag-summary-meta">Across {{ $ledgerSummary['days_count'] }} calendar {{ \Illuminate\Support\Str::plural('day', $ledgerSummary['days_count']) }}</div>
            </div>
            <div class="ag-summary-tile">
                <div class="ag-summary-label">Days Hit Target (&ge; 13)</div>
                <div class="ag-summary-val">
                    {{ $ledgerSummary['days_hit_target'] }}
                    <span class="ag-unit">/ {{ $ledgerSummary['total_agent_days'] }}</span>
                </div>
                <div class="ag-summary-meta">13 confirmed bookings/day quota</div>
            </div>
            <div class="ag-summary-tile">
                <div class="ag-summary-label">Total Logged Hours</div>
                <div class="ag-summary-val">{{ $ledgerSummary['total_worked_label'] }}</div>
                <div class="ag-summary-meta">Standard shift: 7.5h / day</div>
            </div>
        </div>

        {{-- Daily Performance & Shift Ledger --}}
        <div class="ag-ledger-card mb-4">
            <div class="table-responsive">
                <table class="ag-ledger-table" id="dailyPerformanceLedger">
                    <thead>
                        <tr>
                            <th>Date</th>
                            @if ($showAgentColumn)
                                <th>Agent</th>
                            @endif
                            <th>Shift</th>
                            <th>Check-In</th>
                            <th>Check-Out</th>
                            <th>Hours</th>
                            <th>Bookings</th>
                            @if ($canManageAllShifts)
                                <th class="text-end">Actions</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($dailyLedgerRows as $row)
                            @php
                                $log = $row['shift_log'];
                                $bkCount = $row['bookings_count'];
                                $bkTarget = $row['daily_target'];
                                $bkClass = $bkCount === null
                                    ? 'is-zero'
                                    : ($bkCount >= $bkTarget ? 'is-hit' : ($bkCount > 0 ? 'is-partial' : 'is-zero'));
                                $hasBookingsList = !empty($row['bookings_list']);
                            @endphp
                            <tr class="ag-ledger-row {{ $row['is_today'] ? 'is-today' : '' }}" data-ledger-date="{{ $row['date'] }}" data-agent-id="{{ $row['agent']->id }}">
                                <td class="text-nowrap">
                                    <span style="font-weight:600;color:#f8efe6;">{{ $row['date_label'] }}</span>
                                    @if ($row['is_today'])
                                        <span class="ag-today-tag">Today</span>
                                    @endif
                                </td>
                                @if ($showAgentColumn)
                                    <td class="text-nowrap">{{ $row['agent']->name }}</td>
                                @endif
                                <td>
                                    @if ($log)
                                        <span class="kpi-badge {{ $log->shift === 'morning' ? 'kpi-badge-green' : 'kpi-badge-amber' }}">
                                            {{ $row['shift_label'] }}
                                        </span>
                                    @else
                                        <span class="text-muted">&mdash;</span>
                                    @endif
                                </td>
                                <td class="text-nowrap">
                                    {{ $row['check_in_label'] ?? '—' }}
                                </td>
                                <td class="text-nowrap">
                                    @if ($row['check_out_label'])
                                        {{ $row['check_out_label'] }}
                                    @elseif ($row['is_open_shift'])
                                        <span class="kpi-badge kpi-badge-amber">In progress</span>
                                    @else
                                        <span class="text-muted">&mdash;</span>
                                    @endif
                                </td>
                                <td class="text-nowrap">
                                    @if ($row['worked_label'])
                                        <span class="ag-hours-pill {{ $row['hours_status'] === 'full' ? 'is-full' : 'is-short' }}"
                                            title="{{ $row['hours_status'] === 'full' ? 'Met 7.5h shift standard' : 'Under 7.5h shift standard' }}">
                                            {{ $row['worked_label'] }}
                                        </span>
                                    @elseif ($row['is_open_shift'])
                                        <span class="ag-hours-pill is-live">Live</span>
                                    @else
                                        <span class="text-muted">&mdash;</span>
                                    @endif
                                </td>
                                <td>
                                    @if ($row['is_secondary_shift'])
                                        <span class="text-muted small">Incl. in day total</span>
                                    @else
                                        <button type="button"
                                            class="ag-bk-pill {{ $bkClass }} {{ $hasBookingsList ? 'is-clickable ag-bk-toggle' : '' }}"
                                            @if ($hasBookingsList)
                                                data-detail-target="detail-{{ $row['row_key'] }}"
                                                aria-expanded="false"
                                                title="Click to inspect {{ $bkCount }} counted {{ \Illuminate\Support\Str::plural('booking', $bkCount) }}"
                                            @endif>
                                            <span>{{ $bkCount }} / {{ $bkTarget }}</span>
                                            @if ($hasBookingsList)
                                                <i class="bx bx-chevron-down" style="font-size:13px;"></i>
                                            @endif
                                        </button>
                                        @if (($row['pending_time_count'] ?? 0) > 0)
                                            <span class="ag-pending-note">incl. {{ $row['pending_time_count'] }} pending time</span>
                                        @endif
                                    @endif
                                </td>
                                @if ($canManageAllShifts)
                                    <td class="text-end text-nowrap">
                                        @if ($log)
                                            <div class="d-inline-flex align-items-center gap-1">
                                                @if ($row['is_open_shift'])
                                                    <form action="{{ route('kpi.agent-shift-logs.check-out', $log) }}" method="POST" class="d-inline">
                                                        @csrf
                                                        <button type="submit" class="ag-icon-btn" title="Check Out Now">
                                                            <i class="bx bx-log-out-circle"></i>
                                                        </button>
                                                    </form>
                                                @endif
                                                <button type="button" class="ag-icon-btn shift-log-edit-btn"
                                                    data-log='@json($log->toEditPayload())'
                                                    title="Edit Shift Log">
                                                    <i class="bi bi-pencil-square"></i>
                                                </button>
                                                <form action="{{ route('kpi.agent-shift-logs.destroy', $log) }}" method="POST" class="d-inline" onsubmit="return confirm('Delete this shift log entry?')">
                                                    @csrf @method('DELETE')
                                                    <button type="submit" class="ag-icon-btn is-danger" title="Delete Shift Log">
                                                        <i class="bi bi-trash"></i>
                                                    </button>
                                                </form>
                                            </div>
                                        @else
                                            <button type="button" class="ag-btn-ghost"
                                                style="height:26px;padding:0 8px;font-size:11.5px;"
                                                onclick="openManualShiftLogFor('{{ $row['date'] }}', {{ $row['agent']->id }})"
                                                title="Backfill shift log for {{ $row['agent']->name }} on {{ $row['date'] }}">
                                                + Log
                                            </button>
                                        @endif
                                    </td>
                                @endif
                            </tr>

                            @if ($hasBookingsList)
                                <tr class="ag-detail-row d-none" id="detail-{{ $row['row_key'] }}">
                                    <td colspan="{{ $ledgerColspan }}">
                                        <div class="ag-detail-list">
                                            <div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;color:#a8968f;margin-bottom:2px;">
                                                Counted Bookings &middot; {{ $row['agent']->name }} &middot; {{ $row['date_label'] }} ({{ count($row['bookings_list']) }})
                                            </div>
                                            @foreach ($row['bookings_list'] as $bk)
                                                <div class="ag-detail-item">
                                                    <div>
                                                        <strong style="color:#f8efe6;">{{ $bk['customer_name'] }}</strong>
                                                        @if ($bk['phone'])
                                                            <span style="color:#9f8c85;">&middot; {{ $bk['phone'] }}</span>
                                                        @endif
                                                        <span style="color:#cbb8b0;">&mdash; {{ $bk['service_name'] }}</span>
                                                    </div>
                                                    <div class="d-flex align-items-center gap-2 text-muted">
                                                        <span>{{ $bk['branch_label'] }}</span>
                                                        <span>&middot; Appt {{ $bk['appt_label'] }}</span>
                                                        <span>&middot; Booked {{ $bk['created_label'] }}</span>
                                                        <span class="kpi-badge {{ strtolower($bk['status']) === 'completed' ? 'kpi-badge-green' : 'kpi-badge-amber' }}">{{ $bk['status'] }}</span>
                                                    </div>
                                                </div>
                                            @endforeach
                                        </div>
                                    </td>
                                </tr>
                            @endif
                        @empty
                            <tr>
                                <td colspan="{{ $ledgerColspan }}" class="text-center text-muted py-4">
                                    No active Chat Agents found for this period.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                    @if (!empty($dailyLedgerRows))
                        <tfoot>
                            <tr>
                                <td colspan="{{ $showAgentColumn ? 5 : 4 }}">
                                    Period Summary &middot; {{ $ledgerSummary['days_count'] }} {{ \Illuminate\Support\Str::plural('day', $ledgerSummary['days_count']) }}
                                    <span style="font-weight:500;color:#b8a29a;margin-left:8px;">
                                        Avg {{ number_format($ledgerSummary['avg_bookings_per_day'], 1) }}/day &middot; {{ $ledgerSummary['days_hit_target'] }}/{{ $ledgerSummary['total_agent_days'] }} days hit &ge; 13
                                    </span>
                                </td>
                                <td class="text-nowrap">{{ $ledgerSummary['total_worked_label'] }}</td>
                                <td class="text-nowrap">
                                    {{ $ledgerSummary['total_bookings'] }} / {{ $ledgerSummary['period_target'] }}
                                    <span style="font-weight:500;color:#b8a29a;">({{ number_format($ledgerSummary['attainment_pct'], 1) }}%)</span>
                                </td>
                                @if ($canManageAllShifts)
                                    <td></td>
                                @endif
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>
        </div>

        @if ($canManageAllShifts)
            @include('kpi.agents._shift-log-modal')
        @endif
    </div>

    {{-- ================= AGENT TARGET REPORTS ================= --}}
    <div id="agents-pane-reports" class="agents-tab-pane {{ $activeTab === 'reports' ? '' : 'd-none' }}">
        <div class="kpi-header">
            <div>
                <h4>Agent Target Reports</h4>
                <p>Pick a date range and generate a saved snapshot &mdash; Morning/Evening bookings, targets, and achievement % are calculated automatically from the Agent Shift Log and explicit Booking Agent calendar bookings.</p>
            </div>
        </div>

        @if ($isAdminShiftUser)
            <div class="kpi-panel mb-3">
                <form method="POST" action="{{ route('kpi.agents.store') }}" class="row g-3 align-items-end">
                    @csrf
                    <div class="col-md-3">
                        <label class="form-label">From</label>
                        <input type="date" name="date_from" class="form-control" required>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">To</label>
                        <input type="date" name="date_to" class="form-control" required>
                    </div>
                    <div class="col-md-3">
                        <button type="submit" class="btn btn-primary"><i class="bx bx-plus me-1"></i> Generate Report</button>
                    </div>
                </form>
            </div>
        @endif

        <div class="kpi-panel p-0" style="overflow:hidden;">
            <div class="table-responsive">
                <table class="table kpi-table mb-0">
                    <thead>
                        <tr>
                            <th>Period</th>
                            <th class="text-end">Morning %</th>
                            <th class="text-end">Evening %</th>
                            <th class="text-end">Combined %</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($reports as $report)
                            @php $shifts = $report->shiftStats(); $combined = $report->combined(); @endphp
                            <tr>
                                <td><a href="{{ route('kpi.agents.show', $report) }}">{{ $report->date_from->format('d M Y') }} &ndash; {{ $report->date_to->format('d M Y') }}</a></td>
                                <td class="text-end">
                                    <span class="kpi-badge kpi-badge-{{ $shifts['morning']['border'] }}">{{ $shifts['morning']['pct'] }}%</span>
                                </td>
                                <td class="text-end">
                                    <span class="kpi-badge kpi-badge-{{ $shifts['evening']['border'] }}">{{ $shifts['evening']['pct'] }}%</span>
                                </td>
                                <td class="text-end">
                                    <span class="kpi-badge {{ $combined['pct'] >= 85 ? 'kpi-badge-green' : ($combined['pct'] >= 70 ? 'kpi-badge-amber' : 'kpi-badge-red') }}">{{ $combined['pct'] }}%</span>
                                </td>
                                <td class="text-end">
                                    @if ($isAdminShiftUser)
                                        <form action="{{ route('kpi.agents.destroy', $report) }}" method="POST" onsubmit="return confirm('Delete this report?')">
                                            @csrf @method('DELETE')
                                            <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bx bx-trash"></i></button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-center text-muted py-4">No reports saved yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="mt-3">{{ $reports->links() }}</div>
    </div>

    <script>
        (function () {
            // Sub-tab switcher
            document.querySelectorAll('.agents-tab-btn').forEach(btn => {
                btn.addEventListener('click', function () {
                    document.querySelectorAll('.agents-tab-btn').forEach(b => b.classList.remove('is-active'));
                    this.classList.add('is-active');
                    document.querySelectorAll('.agents-tab-pane').forEach(p => p.classList.add('d-none'));
                    document.getElementById('agents-pane-' + this.dataset.tab)?.classList.remove('d-none');
                });
            });

            // Expandable per-day bookings breakdown
            document.querySelectorAll('.ag-bk-toggle').forEach(btn => {
                btn.addEventListener('click', function () {
                    const targetId = this.dataset.detailTarget;
                    const row = targetId ? document.getElementById(targetId) : null;
                    if (!row) return;
                    const isOpen = !row.classList.contains('d-none');
                    row.classList.toggle('d-none', isOpen);
                    this.setAttribute('aria-expanded', isOpen ? 'false' : 'true');
                    const icon = this.querySelector('i');
                    if (icon) {
                        icon.className = isOpen ? 'bx bx-chevron-down' : 'bx bx-chevron-up';
                    }
                });
            });

            // 1-Click Shift Check-In / Check-Out Bar
            const bar = document.getElementById('oneClickShiftBar');
            if (!bar) return;

            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '{{ csrf_token() }}';
            const openShiftsByAgent = @json($openShiftMapForJs);
            const agentEl = document.getElementById('oneClickAgentSelect');
            const idleEl = document.getElementById('oneClickIdleControls');
            const liveEl = document.getElementById('oneClickLiveControls');
            const liveTextEl = document.getElementById('oneClickLiveText');
            const checkInBtn = document.getElementById('oneClickCheckInBtn');
            const checkOutBtn = document.getElementById('oneClickCheckOutBtn');
            const feedbackEl = document.getElementById('oneClickPunchFeedback');

            let selectedShift = bar.dataset.defaultShift || 'morning';

            function formatElapsed(isoStr) {
                if (!isoStr) return '0m';
                const startMs = Date.parse(isoStr);
                if (Number.isNaN(startMs)) return '0m';
                const mins = Math.max(0, Math.floor((Date.now() - startMs) / 60000));
                const h = Math.floor(mins / 60);
                const m = mins % 60;
                if (h === 0) return `${m}m`;
                if (m === 0) return `${h}h`;
                return `${h}h ${m}m`;
            }

            function refreshElapsedTicker() {
                const iso = liveTextEl?.dataset.checkinIso;
                const el = document.getElementById('oneClickElapsedLabel');
                if (iso && el) {
                    el.textContent = formatElapsed(iso);
                }
            }

            function showFeedback(text, isError) {
                if (!feedbackEl) return;
                feedbackEl.textContent = text;
                feedbackEl.classList.remove('d-none', 'is-ok', 'is-err');
                feedbackEl.classList.add(isError ? 'is-err' : 'is-ok');
            }

            function syncBarForAgent(agentId) {
                const openLog = openShiftsByAgent[String(agentId)] || null;
                if (openLog) {
                    bar.classList.add('is-live');
                    idleEl?.classList.add('d-none');
                    checkInBtn?.classList.add('d-none');
                    liveEl?.classList.remove('d-none');
                    checkOutBtn?.classList.remove('d-none');
                    if (checkOutBtn) checkOutBtn.dataset.checkoutUrl = openLog.check_out_url;
                    if (liveTextEl) {
                        liveTextEl.dataset.checkinIso = openLog.check_in_iso || '';
                        liveTextEl.innerHTML = `Checked in at ${openLog.check_in_label} &middot; ${openLog.shift_label} Shift &middot; Elapsed <span class="ag-elapsed" id="oneClickElapsedLabel">${formatElapsed(openLog.check_in_iso)}</span>`;
                    }
                } else {
                    bar.classList.remove('is-live');
                    idleEl?.classList.remove('d-none');
                    checkInBtn?.classList.remove('d-none');
                    liveEl?.classList.add('d-none');
                    checkOutBtn?.classList.add('d-none');
                    if (checkOutBtn) checkOutBtn.dataset.checkoutUrl = '';
                    if (liveTextEl) liveTextEl.dataset.checkinIso = '';
                }
            }

            document.querySelectorAll('[data-shift-choice]').forEach(btn => {
                btn.addEventListener('click', function () {
                    selectedShift = this.dataset.shiftChoice;
                    document.querySelectorAll('[data-shift-choice]').forEach(b => b.classList.remove('is-selected'));
                    this.classList.add('is-selected');
                });
            });

            if (agentEl && agentEl.tagName === 'SELECT') {
                agentEl.addEventListener('change', () => {
                    feedbackEl?.classList.add('d-none');
                    syncBarForAgent(agentEl.value);
                });
            }

            checkInBtn?.addEventListener('click', async function () {
                const targetAgentId = agentEl ? agentEl.value : '';
                checkInBtn.disabled = true;
                try {
                    const res = await fetch(bar.dataset.checkInUrl, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                        },
                        body: JSON.stringify({
                            shift: selectedShift,
                            user_id: targetAgentId || undefined,
                        }),
                    });
                    const data = await res.json();
                    if (!res.ok || !data.success) {
                        showFeedback(data.message || 'Could not check in.', true);
                        checkInBtn.disabled = false;
                        return;
                    }
                    if (data.log) {
                        openShiftsByAgent[String(data.log.user_id)] = data.log;
                        syncBarForAgent(data.log.user_id);
                    }
                    showFeedback(data.message || 'Checked in.', false);
                    setTimeout(() => window.location.reload(), 600);
                } catch (err) {
                    showFeedback('Network error while checking in.', true);
                    checkInBtn.disabled = false;
                }
            });

            checkOutBtn?.addEventListener('click', async function () {
                const url = checkOutBtn.dataset.checkoutUrl;
                if (!url) return;
                checkOutBtn.disabled = true;
                try {
                    const res = await fetch(url, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                        },
                        body: JSON.stringify({}),
                    });
                    const data = await res.json();
                    if (!res.ok || !data.success) {
                        showFeedback(data.message || 'Could not check out.', true);
                        checkOutBtn.disabled = false;
                        return;
                    }
                    const targetAgentId = agentEl ? String(agentEl.value) : '';
                    if (targetAgentId) delete openShiftsByAgent[targetAgentId];
                    syncBarForAgent(targetAgentId);
                    showFeedback(data.message || 'Checked out.', false);
                    setTimeout(() => window.location.reload(), 600);
                } catch (err) {
                    showFeedback('Network error while checking out.', true);
                    checkOutBtn.disabled = false;
                }
            });

            setInterval(refreshElapsedTicker, 30000);
        })();
    </script>
@endsection
