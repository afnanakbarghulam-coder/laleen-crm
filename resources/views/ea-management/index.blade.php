@extends('layouts.app')

@section('title', 'EA Management — Laleen Ops')

@section('content')
@php
    $resolveRoleLabel = static function (?\App\Models\User $u): string {
        if (! $u) {
            return 'Team Member';
        }
        $roles = $u->allRoles();
        if (empty($roles)) {
            $roles = [\App\Models\User::normalizeRoleSlug((string) $u->role)];
        }
        $labels = array_values(array_unique(array_filter(array_map(
            static fn (string $slug) => \App\Models\User::ROLES[$slug] ?? ucwords(str_replace('_', ' ', $slug)),
            $roles
        ))));

        return implode(' · ', $labels) ?: 'Team Member';
    };
    $activeStaffUser = $activeThread?->staffUser ?? auth()->user();
    $activeRoleLabel = $resolveRoleLabel($activeStaffUser);
    $activeIsBreached = $activeThread && ($activeThread->status === 'escalated' || $activeThread->isOverdue());
    $activeBreachLabel = $activeThread?->slaBreachDurationLabel();
@endphp

<style>
    .eam-wrap {
        max-width: 1180px;
        margin: 0 auto;
        padding: 4px 0 36px;
        font-family: 'Poppins', sans-serif;
        color: #f6ede8;
    }
    .eam-num { font-variant-numeric: tabular-nums; }

    .eam-top-bar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 14px;
        margin-bottom: 18px;
    }
    .eam-title {
        font-family: 'Playfair Display', serif;
        font-size: 1.55rem;
        font-weight: 700;
        color: #f8efe6;
        margin: 0 0 2px;
        letter-spacing: -0.01em;
    }
    .eam-sub {
        font-size: 0.8rem;
        color: #9e8c85;
        margin: 0;
    }

    .eam-btn-primary {
        display: inline-flex;
        align-items: center;
        gap: 7px;
        background: #DDA29E;
        color: #111111;
        border: none;
        border-radius: 999px;
        padding: 8px 18px;
        font-size: 0.8rem;
        font-weight: 700;
        text-decoration: none;
        cursor: pointer;
        transition: filter 0.15s ease, transform 0.15s ease;
    }
    .eam-btn-primary:hover { filter: brightness(1.06); transform: translateY(-1px); color: #111111; }
    .eam-btn-primary:disabled { opacity: 0.45; cursor: not-allowed; transform: none; }

    .eam-btn-ghost {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        background: transparent;
        color: #dfd0c8;
        border: 1px solid rgba(221, 162, 158, 0.24);
        border-radius: 999px;
        padding: 7px 14px;
        font-size: 0.78rem;
        font-weight: 600;
        text-decoration: none;
        cursor: pointer;
        transition: border-color 0.15s ease, color 0.15s ease;
    }
    .eam-btn-ghost:hover { border-color: rgba(221, 162, 158, 0.52); color: #ffffff; }

    .eam-flash {
        padding: 10px 16px;
        border-radius: 12px;
        font-size: 0.82rem;
        font-weight: 500;
        margin-bottom: 14px;
    }
    .eam-flash.is-success {
        background: rgba(16, 185, 129, 0.10);
        border: 1px solid rgba(110, 231, 183, 0.30);
        color: #6ee7b7;
    }
    .eam-flash.is-error {
        background: rgba(244, 63, 94, 0.10);
        border: 1px solid rgba(253, 164, 175, 0.30);
        color: #fda4af;
    }

    /* Split-Pane Minimal Shell (#111111 canvas + #1b1615 left rail) */
    .eam-shell {
        display: grid;
        grid-template-columns: 350px minmax(0, 1fr);
        min-height: calc(100vh - 205px);
        max-height: calc(100vh - 170px);
        background: #111111;
        border: 1px solid rgba(221, 162, 158, 0.14);
        border-radius: 16px;
        box-shadow: 0 24px 60px rgba(0, 0, 0, 0.48);
        overflow: hidden;
    }

    /* Left Rail: Filter Pills + Clean Thread Cards */
    .eam-rail {
        background: #1b1615;
        border-right: 1px solid rgba(255, 255, 255, 0.06);
        display: flex;
        flex-direction: column;
        overflow: hidden;
    }
    .eam-rail-filters {
        padding: 14px 14px 12px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        display: flex;
        flex-wrap: wrap;
        gap: 6px;
    }
    .eam-fpill {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 5px 11px;
        border-radius: 999px;
        font-size: 0.73rem;
        font-weight: 600;
        color: #a8958e;
        background: rgba(255, 255, 255, 0.03);
        border: 1px solid rgba(255, 255, 255, 0.06);
        text-decoration: none;
        transition: all 0.14s ease;
    }
    .eam-fpill:hover { color: #f8efe6; border-color: rgba(221, 162, 158, 0.30); }
    .eam-fpill.active {
        background: rgba(221, 162, 158, 0.16);
        border-color: rgba(221, 162, 158, 0.46);
        color: #f8efe6;
    }
    .eam-fpill.is-esc-pill.active,
    .eam-fpill.is-esc-pill.has-count {
        border-color: rgba(244, 63, 94, 0.36);
        color: #fda4af;
    }
    .eam-fpill.is-esc-pill.active {
        background: rgba(244, 63, 94, 0.16);
        color: #ffe4e6;
    }
    .eam-fpill-count {
        font-size: 0.67rem;
        font-weight: 700;
        padding: 0 6px;
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.07);
        color: inherit;
    }
    .eam-fpill.is-esc-pill.has-count .eam-fpill-count {
        background: rgba(244, 63, 94, 0.24);
        color: #fecdd3;
    }

    .eam-rail-list {
        flex: 1;
        overflow-y: auto;
        padding: 8px;
        display: flex;
        flex-direction: column;
        gap: 4px;
    }
    .eam-card {
        display: block;
        padding: 13px 14px;
        border-radius: 11px;
        border-left: 3px solid transparent;
        text-decoration: none;
        color: inherit;
        background: transparent;
        transition: background 0.14s ease, border-color 0.14s ease;
    }
    .eam-card:hover {
        background: rgba(255, 255, 255, 0.035);
        color: inherit;
    }
    .eam-card.is-active {
        background: rgba(221, 162, 158, 0.09);
        border-left-color: #DDA29E;
    }
    .eam-card.is-breached {
        background: rgba(244, 63, 94, 0.045);
        border-left-color: #f43f5e;
    }
    .eam-card.is-breached.is-active {
        background: rgba(244, 63, 94, 0.10);
        border-left-color: #fb7185;
    }
    .eam-card-top {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        margin-bottom: 5px;
    }
    .eam-card-staff {
        font-size: 0.74rem;
        font-weight: 700;
        color: #DDA29E;
        letter-spacing: 0.01em;
    }
    .eam-card-title {
        font-size: 0.84rem;
        font-weight: 600;
        color: #f8efe6;
        line-height: 1.38;
        margin-bottom: 7px;
        display: -webkit-box;
        -webkit-line-clamp: 2;
        -webkit-box-orient: vertical;
        overflow: hidden;
    }
    .eam-card-sla {
        font-size: 0.71rem;
        font-weight: 500;
        color: #a8958e;
        display: inline-flex;
        align-items: center;
        gap: 5px;
    }
    .eam-card-sla.is-breached {
        color: #fda4af;
        font-weight: 600;
    }

    /* Status Pills */
    .eam-status {
        display: inline-flex;
        align-items: center;
        padding: 2px 8px;
        border-radius: 999px;
        font-size: 0.65rem;
        font-weight: 700;
        letter-spacing: 0.04em;
        text-transform: uppercase;
        white-space: nowrap;
    }
    .eam-status.is-action_required { background: rgba(221, 162, 158, 0.16); color: #f4ccc8; }
    .eam-status.is-escalated { background: rgba(244, 63, 94, 0.20); color: #fda4af; }
    .eam-status.is-awaiting_verification { background: rgba(212, 163, 115, 0.18); color: #f3cfa4; }
    .eam-status.is-resolved { background: rgba(16, 185, 129, 0.15); color: #6ee7b7; }
    .eam-breach-pill {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        padding: 2px 9px;
        border-radius: 999px;
        font-size: 0.68rem;
        font-weight: 700;
        background: rgba(244, 63, 94, 0.15);
        color: #fda4af;
    }

    /* Right Pane: Active Thread */
    .eam-pane {
        display: flex;
        flex-direction: column;
        overflow: hidden;
        min-width: 0;
        background: #111111;
    }
    .eam-pane-head {
        padding: 18px 26px 16px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 14px;
        flex-wrap: wrap;
        background: rgba(27, 22, 21, 0.55);
    }
    .eam-pane-head.is-breached {
        border-left: 3px solid #f43f5e;
        background: linear-gradient(90deg, rgba(244, 63, 94, 0.08) 0%, rgba(27, 22, 21, 0.55) 45%);
    }
    .eam-pane-who {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
        margin-bottom: 6px;
    }
    .eam-pane-staff {
        font-size: 0.85rem;
        font-weight: 700;
        color: #DDA29E;
    }
    .eam-pane-role {
        font-size: 0.74rem;
        color: #9e8c85;
    }
    .eam-pane-title {
        font-family: 'Playfair Display', serif;
        font-size: 1.15rem;
        font-weight: 700;
        color: #f8efe6;
        margin: 0 0 8px;
        line-height: 1.3;
    }
    .eam-pane-deadline {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        font-size: 0.75rem;
        color: #d4a373;
    }

    /* Subtle single-line verification hairline */
    .eam-verify-strip {
        padding: 9px 26px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.05);
        background: rgba(255, 255, 255, 0.015);
        display: flex;
        align-items: center;
        gap: 10px;
        flex-wrap: wrap;
        font-size: 0.76rem;
    }
    .eam-verify-badge {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        padding: 2px 9px;
        border-radius: 999px;
        font-size: 0.67rem;
        font-weight: 700;
        flex-shrink: 0;
    }
    .eam-verify-badge.is-ok { background: rgba(16, 185, 129, 0.14); color: #6ee7b7; }
    .eam-verify-badge.is-gap { background: rgba(244, 63, 94, 0.15); color: #fda4af; }
    .eam-verify-text { color: #cbbcb5; flex: 1; min-width: 180px; }

    /* Airy Message Stream */
    .eam-messages {
        flex: 1;
        overflow-y: auto;
        padding: 24px 26px;
        display: flex;
        flex-direction: column;
        gap: 18px;
    }
    .eam-msg {
        display: flex;
        flex-direction: column;
        max-width: 78%;
        gap: 5px;
    }
    .eam-msg.is-staff { align-self: flex-end; align-items: flex-end; }
    .eam-msg.is-ea,
    .eam-msg.is-owner { align-self: flex-start; align-items: flex-start; }

    .eam-msg-sender {
        font-size: 0.68rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.07em;
        padding: 0 4px;
        color: #DDA29E;
    }
    .eam-msg.is-staff .eam-msg-sender { color: #9e8c85; }
    .eam-msg.is-owner .eam-msg-sender { color: #e2bc8e; }

    .eam-bubble {
        padding: 13px 17px;
        border-radius: 15px;
        font-size: 0.85rem;
        line-height: 1.62;
        white-space: pre-line;
        word-break: break-word;
    }
    .eam-msg.is-ea .eam-bubble {
        background: #1b1615;
        border: 1px solid rgba(255, 255, 255, 0.06);
        border-left: 2px solid rgba(221, 162, 158, 0.58);
        color: #f6ede8;
        border-bottom-left-radius: 4px;
    }
    .eam-msg.is-staff .eam-bubble {
        background: rgba(221, 162, 158, 0.14);
        border: 1px solid rgba(221, 162, 158, 0.28);
        color: #fff8f5;
        border-bottom-right-radius: 4px;
    }
    .eam-msg.is-owner .eam-bubble {
        background: rgba(212, 163, 115, 0.13);
        border: 1px solid rgba(212, 163, 115, 0.34);
        color: #fdf6ec;
        border-bottom-left-radius: 4px;
    }
    .eam-msg-meta {
        font-size: 0.69rem;
        color: #7d6d67;
        padding: 0 4px;
    }

    /* Sticky Compact Reply Composer */
    .eam-composer {
        position: sticky;
        bottom: 0;
        padding: 14px 24px 16px;
        border-top: 1px solid rgba(255, 255, 255, 0.06);
        background: #161211;
    }
    .eam-composer-form {
        display: flex;
        align-items: flex-end;
        gap: 10px;
    }
    .eam-textarea {
        flex: 1;
        resize: none;
        min-height: 44px;
        max-height: 120px;
        padding: 10px 14px;
        border-radius: 12px;
        border: 1px solid rgba(221, 162, 158, 0.20);
        background: #111111;
        color: #f8efe6;
        font-family: 'Poppins', sans-serif;
        font-size: 0.84rem;
        line-height: 1.45;
        outline: none;
        transition: border-color 0.15s ease;
    }
    .eam-textarea:focus { border-color: rgba(221, 162, 158, 0.55); }
    .eam-textarea::placeholder { color: #786862; }

    .eam-empty {
        margin: auto;
        text-align: center;
        padding: 44px 24px;
        max-width: 380px;
    }
    .eam-empty-title {
        font-family: 'Playfair Display', serif;
        font-size: 1.12rem;
        color: #f8efe6;
        margin-bottom: 6px;
    }
    .eam-empty-copy {
        font-size: 0.81rem;
        color: #9e8c85;
        line-height: 1.55;
        margin-bottom: 16px;
    }

    /* Blocker Modal */
    .eam-modal-content {
        background: #1b1615;
        border: 1px solid rgba(221, 162, 158, 0.22);
        border-radius: 16px;
        color: #f8efe6;
    }
    .eam-modal-header { border-bottom: 1px solid rgba(255, 255, 255, 0.06); padding: 16px 20px; }
    .eam-modal-body { padding: 18px 20px; }
    .eam-modal-footer { border-top: 1px solid rgba(255, 255, 255, 0.06); padding: 12px 20px; }
    .eam-input {
        background: #111111 !important;
        border: 1px solid rgba(221, 162, 158, 0.22) !important;
        color: #f8efe6 !important;
        border-radius: 10px !important;
        font-size: 0.84rem !important;
    }
    .eam-input::placeholder { color: #786862 !important; }

    @media (max-width: 900px) {
        .eam-shell {
            grid-template-columns: 1fr;
            max-height: none;
            min-height: auto;
        }
        .eam-rail {
            border-right: none;
            border-bottom: 1px solid rgba(255, 255, 255, 0.06);
            max-height: 310px;
        }
        .eam-messages { min-height: 280px; max-height: 440px; padding: 18px 16px; }
        .eam-pane-head, .eam-composer { padding-left: 16px; padding-right: 16px; }
        .eam-msg { max-width: 92%; }
    }

    @media print {
        .eam-shell {
            background: #ffffff !important;
            color: #111111 !important;
            border: 1px solid #dddddd !important;
            box-shadow: none !important;
            max-height: none !important;
            grid-template-columns: 1fr !important;
        }
        .eam-rail, .eam-composer, .no-print { display: none !important; }
        .eam-title, .eam-pane-title, .eam-bubble { color: #111111 !important; background: #ffffff !important; }
    }
</style>

<div class="eam-wrap">
    <header class="eam-top-bar">
        <div>
            <h1 class="eam-title">EA Management</h1>
            <p class="eam-sub">Shift briefs, deliverables, and SLA check-ins &middot; Doha Time (AST)</p>
        </div>

        <div class="no-print">
            <button type="button" class="eam-btn-primary" data-bs-toggle="modal" data-bs-target="#eamReportBlockerModal">
                <i class="bx bx-error-circle"></i>
                <span>Report a Blocker</span>
            </button>
        </div>
    </header>

    @if (session('success'))
        <div class="eam-flash is-success">{{ session('success') }}</div>
    @endif
    @if ($errors->any())
        <div class="eam-flash is-error">{{ $errors->first() }}</div>
    @endif

    <div class="eam-shell">
        {{-- Left Rail: Crisp Filter Pills + Minimal Thread Cards --}}
        <aside class="eam-rail" aria-label="Assigned threads">
            <nav class="eam-rail-filters no-print" aria-label="Filter threads">
                @php
                    $filterPills = [
                        'all' => 'All',
                        'action_required' => 'Action Required',
                        'escalations' => 'Escalations',
                        'resolved' => 'Resolved',
                    ];
                @endphp
                @foreach ($filterPills as $key => $label)
                    @php
                        $count = (int) ($statusCounts[$key] ?? 0);
                        $isEscPill = $key === 'escalations';
                    @endphp
                    <a href="{{ route('ea-management.index', ['status' => $key]) }}"
                       class="eam-fpill {{ ($statusFilter ?? 'all') === $key ? 'active' : '' }} {{ $isEscPill ? 'is-esc-pill' : '' }} {{ $count > 0 ? 'has-count' : '' }}">
                        <span>{{ $label }}</span>
                        <span class="eam-fpill-count eam-num">{{ $count }}</span>
                    </a>
                @endforeach
            </nav>

            <div class="eam-rail-list">
                @forelse ($threads as $thread)
                    @php
                        $isActive = $activeThread && (int) $activeThread->id === (int) $thread->id;
                        $isBreached = $thread->status === 'escalated' || $thread->isOverdue();
                        $staffLabel = $thread->staffUser?->name ?? auth()->user()?->name ?? 'You';
                        $slaText = $isBreached
                            ? ($thread->slaBreachDurationLabel() ?: $thread->slaCountdownLabel())
                            : $thread->slaCountdownLabel();
                    @endphp
                    <a href="{{ route('ea-management.index', ['status' => $statusFilter, 'thread' => $thread->id]) }}"
                       class="eam-card {{ $isActive ? 'is-active' : '' }} {{ $isBreached ? 'is-breached' : '' }}">
                        <div class="eam-card-top">
                            <span class="eam-card-staff">{{ $staffLabel }}</span>
                            <span class="eam-status is-{{ $thread->status }}">{{ $thread->statusLabel() }}</span>
                        </div>
                        <div class="eam-card-title">{{ $thread->title }}</div>
                        @if ($slaText)
                            <div class="eam-card-sla eam-num {{ $isBreached ? 'is-breached' : '' }}">
                                <i class="bx {{ $isBreached ? 'bx-error-circle' : 'bx-time-five' }}"></i>
                                <span>{{ $slaText }}</span>
                            </div>
                        @endif
                    </a>
                @empty
                    <div class="eam-empty">
                        <div class="eam-empty-title">All caught up</div>
                        <p class="eam-empty-copy">No threads match this filter right now.</p>
                    </div>
                @endforelse
            </div>
        </aside>

        {{-- Right Pane: Active Thread Conversation --}}
        <section class="eam-pane" aria-label="Active thread conversation">
            @if ($activeThread)
                <div class="eam-pane-head {{ $activeIsBreached ? 'is-breached' : '' }}">
                    <div>
                        <div class="eam-pane-who">
                            <span class="eam-pane-staff">{{ $activeStaffUser?->name ?? 'You' }}</span>
                            <span class="eam-pane-role">&middot; {{ $activeRoleLabel }}</span>
                            <span id="eamActiveStatusBadge" class="eam-status is-{{ $activeThread->status }}">
                                {{ $activeThread->statusLabel() }}
                            </span>
                            @if ($activeIsBreached && $activeBreachLabel)
                                <span class="eam-breach-pill eam-num">
                                    <i class="bx bx-error-circle"></i> {{ $activeBreachLabel }}
                                </span>
                            @endif
                        </div>
                        <h2 class="eam-pane-title">{{ $activeThread->title }}</h2>
                        @if ($activeThread->dueLabelAst())
                            <div class="eam-pane-deadline eam-num">
                                <i class="bx bx-calendar-event"></i>
                                <span>Hard Deadline: {{ $activeThread->dueLabelAst() }}</span>
                            </div>
                        @endif
                    </div>
                </div>

                @if ($liveVerification)
                    <div class="eam-verify-strip" id="eamVerifyStrip">
                        <span id="eamVerifyBadge" class="eam-verify-badge {{ ($liveVerification['verified'] ?? false) ? 'is-ok' : 'is-gap' }}">
                            <i class="bx {{ ($liveVerification['verified'] ?? false) ? 'bx-check-circle' : 'bx-error' }}"></i>
                            <span>{{ $liveVerification['status_label'] ?? 'Checked' }}</span>
                        </span>
                        <span id="eamVerifyDetail" class="eam-verify-text">{{ $liveVerification['detail'] ?? '' }}</span>
                        <span id="eamVerifyTime" class="eam-num" style="color: #7d6d67; font-size: 0.7rem;">
                            {{ $liveVerification['checked_at'] ?? '' }}
                        </span>
                    </div>
                @endif

                <div class="eam-messages" id="eamMessageList">
                    @foreach ($activeThread->messages as $msg)
                        @php
                            $senderClass = $msg->sender_type === 'staff' ? 'is-staff' : ($msg->sender_type === 'owner' ? 'is-owner' : 'is-ea');
                            $senderLabel = $msg->sender_type === 'staff' ? 'You' : $msg->senderLabel();
                            $timeAst = $msg->metadata['sent_at_ast'] ?? $msg->created_at?->copy()->timezone('Asia/Qatar')->format('H:i') . ' AST';
                        @endphp
                        <div class="eam-msg {{ $senderClass }}">
                            <div class="eam-msg-sender">{{ $senderLabel }}</div>
                            <div class="eam-bubble">{{ $msg->body }}</div>
                            <div class="eam-msg-meta eam-num">{{ $timeAst }}</div>
                        </div>
                    @endforeach
                </div>

                <div class="eam-composer no-print">
                    <form id="eamReplyForm"
                          action="{{ route('ea-management.reply', $activeThread) }}"
                          method="POST"
                          class="eam-composer-form">
                        @csrf
                        <textarea
                            id="eamReplyInput"
                            name="body"
                            class="eam-textarea"
                            rows="1"
                            required
                            placeholder="Reply with your update, blocker, or confirm once completed in CRM..."
                        ></textarea>
                        <button type="submit" id="eamReplyBtn" class="eam-btn-primary">
                            <i class="bx bx-send"></i>
                            <span>Send</span>
                        </button>
                    </form>
                </div>
            @else
                <div class="eam-empty">
                    <div class="eam-empty-title">No active EA thread selected</div>
                    <p class="eam-empty-copy">
                        Morning briefs and assigned deliverables appear here automatically. Hit a blocker right now?
                    </p>
                    <button type="button" class="eam-btn-primary" data-bs-toggle="modal" data-bs-target="#eamReportBlockerModal">
                        <i class="bx bx-error-circle"></i>
                        <span>Report a Blocker</span>
                    </button>
                </div>
            @endif
        </section>
    </div>
</div>

{{-- Structured "Report a Blocker" Modal --}}
<div class="modal fade" id="eamReportBlockerModal" tabindex="-1" aria-labelledby="eamReportBlockerLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content eam-modal-content">
            <form action="{{ route('ea-management.blockers.store') }}" method="POST">
                @csrf
                <div class="modal-header eam-modal-header">
                    <h5 class="modal-title" id="eamReportBlockerLabel" style="font-family: 'Playfair Display', serif; font-size: 1.1rem; color: #f8efe6;">
                        Report an Operational Blocker
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body eam-modal-body">
                    <div class="mb-3">
                        <label for="eamBlockerTitle" class="form-label" style="font-size: 0.78rem; color: #c9b5ad; font-weight: 600;">
                            What is blocked?
                        </label>
                        <input
                            type="text"
                            id="eamBlockerTitle"
                            name="title"
                            class="form-control eam-input"
                            required
                            maxlength="180"
                            placeholder="e.g., POS terminal disconnected at front desk"
                        >
                    </div>
                    <div>
                        <label for="eamBlockerDetails" class="form-label" style="font-size: 0.78rem; color: #c9b5ad; font-weight: 600;">
                            Exact details &amp; what you need to unblock it
                        </label>
                        <textarea
                            id="eamBlockerDetails"
                            name="details"
                            rows="4"
                            class="form-control eam-input"
                            required
                            maxlength="2500"
                            placeholder="State what happened, what you already tried, and what decision or fix is needed..."
                        ></textarea>
                    </div>
                </div>
                <div class="modal-footer eam-modal-footer">
                    <button type="button" class="eam-btn-ghost" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="eam-btn-primary">
                        <i class="bx bx-send"></i>
                        <span>Submit Blocker</span>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

@if ($activeThread)
<script>
(function () {
    const form = document.getElementById('eamReplyForm');
    const input = document.getElementById('eamReplyInput');
    const btn = document.getElementById('eamReplyBtn');
    const list = document.getElementById('eamMessageList');
    const statusBadge = document.getElementById('eamActiveStatusBadge');
    const verifyBadge = document.getElementById('eamVerifyBadge');
    const verifyDetail = document.getElementById('eamVerifyDetail');
    const verifyTime = document.getElementById('eamVerifyTime');

    if (list) {
        list.scrollTop = list.scrollHeight;
    }
    if (!form || !input || !btn || !list) {
        return;
    }

    function appendBubble(senderType, senderLabel, body, timeAst) {
        const wrap = document.createElement('div');
        wrap.className = 'eam-msg ' + (senderType === 'staff' ? 'is-staff' : (senderType === 'owner' ? 'is-owner' : 'is-ea'));

        const sender = document.createElement('div');
        sender.className = 'eam-msg-sender';
        sender.textContent = senderLabel || 'Laleen EA';

        const bubble = document.createElement('div');
        bubble.className = 'eam-bubble';
        bubble.textContent = body || '';

        const meta = document.createElement('div');
        meta.className = 'eam-msg-meta eam-num';
        meta.textContent = timeAst || '';

        wrap.appendChild(sender);
        wrap.appendChild(bubble);
        wrap.appendChild(meta);
        list.appendChild(wrap);
        list.scrollTop = list.scrollHeight;
    }

    form.addEventListener('submit', async function (e) {
        e.preventDefault();
        const text = (input.value || '').trim();
        if (!text) return;

        btn.disabled = true;
        input.disabled = true;

        try {
            const resp = await fetch(form.action, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': form.querySelector('input[name="_token"]').value
                },
                body: JSON.stringify({ body: text })
            });

            if (!resp.ok) {
                form.submit();
                return;
            }

            const data = await resp.json();
            if (data.staff_message) {
                appendBubble('staff', 'You', data.staff_message.body, data.staff_message.time_ast);
            }
            if (data.ea_message) {
                appendBubble('ea', 'Laleen EA', data.ea_message.body, data.ea_message.time_ast);
                const v = data.ea_message.db_verification;
                if (v && verifyBadge && verifyDetail) {
                    verifyBadge.className = 'eam-verify-badge ' + (v.verified ? 'is-ok' : 'is-gap');
                    verifyBadge.innerHTML = '<i class="bx ' + (v.verified ? 'bx-check-circle' : 'bx-error') + '"></i><span>' + (v.status_label || 'Checked') + '</span>';
                    verifyDetail.textContent = v.detail || '';
                    if (verifyTime && v.checked_at) verifyTime.textContent = v.checked_at;
                }
            }
            if (data.thread && statusBadge) {
                statusBadge.className = 'eam-status is-' + data.thread.status;
                statusBadge.textContent = data.thread.status_label || data.thread.status;
            }
            input.value = '';
        } catch (err) {
            form.submit();
            return;
        } finally {
            btn.disabled = false;
            input.disabled = false;
            input.focus();
        }
    });

    input.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && !e.shiftKey) {
            e.preventDefault();
            form.requestSubmit();
        }
    });
})();
</script>
@endif
@endsection
