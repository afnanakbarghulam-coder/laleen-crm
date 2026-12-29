@extends('layouts.app')

@section('title', 'EA Management — Laleen Ops')

@section('content')
<style>
    .eam-wrap {
        max-width: 1120px;
        margin: 0 auto;
        padding: 4px 0 40px;
        font-family: 'Poppins', sans-serif;
        color: #f8efe6;
    }
    .eam-num { font-variant-numeric: tabular-nums; }

    .eam-top-bar {
        display: flex;
        align-items: flex-end;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 14px;
        margin-bottom: 16px;
    }
    .eam-title {
        font-family: 'Playfair Display', serif;
        font-size: 1.55rem;
        font-weight: 700;
        color: #f8efe6;
        margin: 0 0 3px;
        letter-spacing: -0.01em;
    }
    .eam-sub {
        font-size: 0.82rem;
        color: #b8a29a;
        margin: 0;
    }

    .eam-btn-primary {
        display: inline-flex;
        align-items: center;
        gap: 7px;
        background: linear-gradient(135deg, #e5b8a8 0%, #d98f83 100%);
        color: #191013;
        border: none;
        border-radius: 999px;
        padding: 8px 18px;
        font-size: 0.81rem;
        font-weight: 700;
        text-decoration: none;
        cursor: pointer;
        transition: filter 0.15s ease, transform 0.15s ease;
    }
    .eam-btn-primary:hover { filter: brightness(1.06); transform: translateY(-1px); color: #191013; }
    .eam-btn-primary:disabled { opacity: 0.45; cursor: not-allowed; transform: none; }

    .eam-btn-ghost {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        background: rgba(255, 255, 255, 0.03);
        color: #e5d5ce;
        border: 1px solid rgba(229, 184, 168, 0.22);
        border-radius: 999px;
        padding: 7px 14px;
        font-size: 0.78rem;
        font-weight: 600;
        text-decoration: none;
        cursor: pointer;
        transition: border-color 0.15s ease, color 0.15s ease;
    }
    .eam-btn-ghost:hover { border-color: rgba(229, 184, 168, 0.48); color: #f8efe6; }

    .eam-flash {
        padding: 10px 15px;
        border-radius: 12px;
        font-size: 0.82rem;
        font-weight: 500;
        margin-bottom: 14px;
    }
    .eam-flash.is-success {
        background: rgba(16, 185, 129, 0.10);
        border: 1px solid rgba(110, 231, 183, 0.34);
        color: #6ee7b7;
    }
    .eam-flash.is-error {
        background: rgba(244, 63, 94, 0.10);
        border: 1px solid rgba(253, 164, 175, 0.34);
        color: #fda4af;
    }

    /* Horizontal Status Filter Pills */
    .eam-filter-bar {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
        margin-bottom: 14px;
    }
    .eam-filter-pill {
        display: inline-flex;
        align-items: center;
        gap: 7px;
        padding: 6px 14px;
        border-radius: 999px;
        font-size: 0.78rem;
        font-weight: 600;
        color: #b8a29a;
        background: rgba(255, 255, 255, 0.03);
        border: 1px solid rgba(255, 255, 255, 0.07);
        text-decoration: none;
        transition: all 0.15s ease;
    }
    .eam-filter-pill:hover { color: #f8efe6; border-color: rgba(229, 184, 168, 0.30); }
    .eam-filter-pill.active {
        background: rgba(229, 184, 168, 0.16);
        border-color: rgba(229, 184, 168, 0.42);
        color: #f8efe6;
    }
    .eam-filter-count {
        font-size: 0.7rem;
        padding: 1px 7px;
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.07);
        color: #e5d5ce;
    }
    .eam-filter-pill.is-alert .eam-filter-count {
        background: rgba(244, 63, 94, 0.20);
        color: #fda4af;
    }

    /* Main 2-Column Unified Surface (Single Bordered Shell, Hairline Divided) */
    .eam-shell {
        display: grid;
        grid-template-columns: 330px minmax(0, 1fr);
        min-height: calc(100vh - 235px);
        max-height: calc(100vh - 195px);
        background: linear-gradient(180deg, rgba(34, 22, 27, 0.92) 0%, rgba(21, 14, 18, 0.96) 100%);
        border: 1px solid rgba(229, 184, 168, 0.14);
        border-radius: 16px;
        box-shadow: 0 20px 50px rgba(0, 0, 0, 0.38);
        overflow: hidden;
    }

    /* Left Thread List */
    .eam-list-col {
        border-right: 1px solid rgba(255, 255, 255, 0.06);
        display: flex;
        flex-direction: column;
        overflow: hidden;
    }
    .eam-list-head {
        padding: 14px 16px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        display: flex;
        align-items: center;
        justify-content: space-between;
        font-size: 0.74rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.07em;
        color: #b8a29a;
    }
    .eam-list-scroll {
        flex: 1;
        overflow-y: auto;
    }
    .eam-thread-item {
        display: block;
        padding: 14px 16px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.05);
        text-decoration: none;
        color: inherit;
        transition: background 0.14s ease;
        border-left: 2px solid transparent;
    }
    .eam-thread-item:hover {
        background: rgba(255, 255, 255, 0.03);
        color: inherit;
    }
    .eam-thread-item.is-active {
        background: rgba(229, 184, 168, 0.08);
        border-left-color: #e5b8a8;
    }
    .eam-thread-item.is-escalated {
        border-left-color: #fda4af;
    }
    .eam-item-top {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        margin-bottom: 5px;
    }
    .eam-item-title {
        font-size: 0.84rem;
        font-weight: 600;
        color: #f8efe6;
        line-height: 1.35;
        margin-bottom: 4px;
    }
    .eam-item-snippet {
        font-size: 0.75rem;
        color: #9e8981;
        line-height: 1.4;
        display: -webkit-box;
        -webkit-line-clamp: 2;
        -webkit-box-orient: vertical;
        overflow: hidden;
    }
    .eam-item-due {
        margin-top: 6px;
        font-size: 0.7rem;
        color: #d4a373;
        display: inline-flex;
        align-items: center;
        gap: 4px;
    }

    /* Status & Category Pills */
    .eam-status {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 2px 9px;
        border-radius: 999px;
        font-size: 0.68rem;
        font-weight: 700;
        letter-spacing: 0.03em;
        text-transform: uppercase;
    }
    .eam-status.is-action_required {
        background: rgba(229, 184, 168, 0.16);
        color: #f4ccc8;
    }
    .eam-status.is-escalated {
        background: rgba(244, 63, 94, 0.18);
        color: #fda4af;
    }
    .eam-status.is-awaiting_verification {
        background: rgba(212, 163, 115, 0.18);
        color: #f3cfa4;
    }
    .eam-status.is-resolved {
        background: rgba(16, 185, 129, 0.15);
        color: #6ee7b7;
    }
    .eam-cat {
        font-size: 0.69rem;
        font-weight: 600;
        color: #b8a29a;
    }

    /* Right Active Thread Column */
    .eam-detail-col {
        display: flex;
        flex-direction: column;
        overflow: hidden;
        min-width: 0;
    }
    .eam-detail-head {
        padding: 16px 22px 14px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 12px;
        flex-wrap: wrap;
    }
    .eam-detail-title {
        font-family: 'Playfair Display', serif;
        font-size: 1.12rem;
        font-weight: 700;
        color: #f8efe6;
        margin: 0 0 6px;
    }
    .eam-detail-meta {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 10px;
        font-size: 0.76rem;
        color: #b8a29a;
    }

    /* Single-Line Live Metric Verification Strip */
    .eam-verify-strip {
        padding: 10px 22px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        background: rgba(255, 255, 255, 0.02);
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 10px;
        font-size: 0.78rem;
    }
    .eam-verify-badge {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 2px 10px;
        border-radius: 999px;
        font-size: 0.7rem;
        font-weight: 700;
        flex-shrink: 0;
    }
    .eam-verify-badge.is-ok {
        background: rgba(16, 185, 129, 0.14);
        color: #6ee7b7;
    }
    .eam-verify-badge.is-gap {
        background: rgba(244, 63, 94, 0.15);
        color: #fda4af;
    }
    .eam-verify-text {
        color: #dfd0c8;
        flex: 1;
        min-width: 200px;
    }

    /* Messages Stream */
    .eam-messages {
        flex: 1;
        overflow-y: auto;
        padding: 20px 22px;
        display: flex;
        flex-direction: column;
        gap: 14px;
    }
    .eam-msg {
        display: flex;
        flex-direction: column;
        max-width: 84%;
        gap: 4px;
    }
    .eam-msg.is-staff { align-self: flex-end; align-items: flex-end; }
    .eam-msg.is-ea,
    .eam-msg.is-owner { align-self: flex-start; align-items: flex-start; }

    .eam-bubble {
        padding: 11px 15px;
        border-radius: 14px;
        font-size: 0.84rem;
        line-height: 1.58;
        white-space: pre-line;
        word-break: break-word;
    }
    .eam-msg.is-ea .eam-bubble {
        background: rgba(255, 255, 255, 0.04);
        border: 1px solid rgba(255, 255, 255, 0.07);
        color: #f8efe6;
        border-bottom-left-radius: 4px;
    }
    .eam-msg.is-staff .eam-bubble {
        background: linear-gradient(135deg, rgba(217, 143, 131, 0.24), rgba(212, 163, 115, 0.18));
        border: 1px solid rgba(229, 184, 168, 0.28);
        color: #f8efe6;
        border-bottom-right-radius: 4px;
    }
    .eam-msg.is-owner .eam-bubble {
        background: rgba(212, 163, 115, 0.14);
        border: 1px solid rgba(212, 163, 115, 0.36);
        color: #f8efe6;
        border-bottom-left-radius: 4px;
    }
    .eam-msg-meta {
        font-size: 0.7rem;
        color: #9e8981;
        padding: 0 4px;
    }
    .eam-msg.is-owner .eam-msg-meta { color: #e2bc8e; font-weight: 600; }

    /* Reply Composer */
    .eam-composer {
        padding: 14px 20px 16px;
        border-top: 1px solid rgba(255, 255, 255, 0.06);
        background: rgba(15, 10, 13, 0.55);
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
        max-height: 130px;
        padding: 10px 14px;
        border-radius: 12px;
        border: 1px solid rgba(229, 184, 168, 0.22);
        background: rgba(255, 255, 255, 0.04);
        color: #f8efe6;
        font-family: 'Poppins', sans-serif;
        font-size: 0.84rem;
        line-height: 1.45;
        outline: none;
    }
    .eam-textarea:focus { border-color: rgba(229, 184, 168, 0.48); }
    .eam-textarea::placeholder { color: #8c756d; }
    .eam-composer-hint {
        margin-top: 6px;
        font-size: 0.72rem;
        color: #8f7b74;
    }

    .eam-empty {
        margin: auto;
        text-align: center;
        padding: 40px 24px;
        max-width: 420px;
    }
    .eam-empty-title {
        font-family: 'Playfair Display', serif;
        font-size: 1.15rem;
        color: #f8efe6;
        margin-bottom: 6px;
    }
    .eam-empty-copy {
        font-size: 0.82rem;
        color: #a9938b;
        line-height: 1.55;
        margin-bottom: 16px;
    }

    /* Blocker Modal Styling */
    .eam-modal-content {
        background: #1b1216;
        border: 1px solid rgba(229, 184, 168, 0.24);
        border-radius: 16px;
        color: #f8efe6;
    }
    .eam-modal-header {
        border-bottom: 1px solid rgba(255, 255, 255, 0.07);
        padding: 16px 20px;
    }
    .eam-modal-body { padding: 18px 20px; }
    .eam-modal-footer {
        border-top: 1px solid rgba(255, 255, 255, 0.07);
        padding: 12px 20px;
    }
    .eam-input {
        background: rgba(255, 255, 255, 0.04) !important;
        border: 1px solid rgba(229, 184, 168, 0.22) !important;
        color: #f8efe6 !important;
        border-radius: 10px !important;
        font-size: 0.84rem !important;
    }
    .eam-input::placeholder { color: #8c756d !important; }

    @media (max-width: 900px) {
        .eam-shell {
            grid-template-columns: 1fr;
            max-height: none;
            min-height: auto;
        }
        .eam-list-col {
            border-right: none;
            border-bottom: 1px solid rgba(255, 255, 255, 0.06);
            max-height: 290px;
        }
        .eam-messages { min-height: 280px; max-height: 420px; }
        .eam-msg { max-width: 94%; }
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
        .eam-list-col,
        .eam-filter-bar,
        .eam-composer,
        .no-print { display: none !important; }
        .eam-title, .eam-detail-title, .eam-bubble { color: #111111 !important; }
    }
</style>

<div class="eam-wrap">
    <header class="eam-top-bar">
        <div>
            <h1 class="eam-title">EA Management</h1>
            <p class="eam-sub">
                Your shift check-ins, live targets, and action items from Laleen EA &middot; Doha Time (AST)
            </p>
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

    {{-- Status Filter Pills --}}
    <nav class="eam-filter-bar no-print" aria-label="Filter threads by status">
        @php
            $filterPills = [
                'all' => 'All',
                'escalations' => 'Escalations',
                'action_required' => 'Action Required',
                'awaiting_verification' => 'Awaiting Verification',
                'resolved' => 'Resolved',
            ];
        @endphp
        @foreach ($filterPills as $key => $label)
            @php $count = (int) ($statusCounts[$key] ?? 0); @endphp
            <a href="{{ route('ea-management.index', ['status' => $key]) }}"
               class="eam-filter-pill {{ ($statusFilter ?? 'all') === $key ? 'active' : '' }} {{ in_array($key, ['action_required', 'escalated', 'escalations'], true) && $count > 0 ? 'is-alert' : '' }}">
                <span>{{ $label }}</span>
                <span class="eam-filter-count eam-num">{{ $count }}</span>
            </a>
        @endforeach
    </nav>

    <div class="eam-shell">
        {{-- Left Column: Assigned Threads --}}
        <aside class="eam-list-col" aria-label="Assigned threads">
            <div class="eam-list-head">
                <span>Assigned Threads</span>
                <span class="eam-num">{{ $threads->count() }}</span>
            </div>

            <div class="eam-list-scroll">
                @forelse ($threads as $thread)
                    @php
                        $isActive = $activeThread && (int) $activeThread->id === (int) $thread->id;
                        $snippet = $thread->latestMessage?->body ?: '';
                        $isOverdue = $thread->isOverdue();
                    @endphp
                    <a href="{{ route('ea-management.index', ['status' => $statusFilter, 'thread' => $thread->id]) }}"
                       class="eam-thread-item {{ $isActive ? 'is-active' : '' }} {{ ($thread->status === 'escalated' || $isOverdue) ? 'is-escalated' : '' }}">
                        <div class="eam-item-top">
                            <span class="eam-status is-{{ $thread->status }}">{{ $thread->statusLabel() }}{{ ($isOverdue && $thread->status !== 'escalated') ? ' · Overdue' : '' }}</span>
                            <span class="eam-cat">{{ $thread->categoryLabel() }}</span>
                        </div>
                        <div class="eam-item-title">{{ $thread->title }}</div>
                        @if ($snippet !== '')
                            <div class="eam-item-snippet">{{ \Illuminate\Support\Str::limit($snippet, 92) }}</div>
                        @endif
                        @if ($thread->dueLabelAst())
                            <div class="eam-item-due eam-num">
                                <i class="bx bx-time-five"></i>
                                <span>Due {{ $thread->dueLabelAst() }}</span>
                            </div>
                        @endif
                    </a>
                @empty
                    <div class="eam-empty">
                        <div class="eam-empty-title">All caught up</div>
                        <p class="eam-empty-copy">
                            No threads match this filter right now. Morning briefs and live action check-ins will appear here automatically.
                        </p>
                    </div>
                @endforelse
            </div>
        </aside>

        {{-- Right Column: Selected Thread Detail & Reply Box --}}
        <section class="eam-detail-col" aria-label="Active thread conversation">
            @if ($activeThread)
                <div class="eam-detail-head">
                    <div>
                        <h2 class="eam-detail-title">{{ $activeThread->title }}</h2>
                        <div class="eam-detail-meta">
                            <span id="eamActiveStatusBadge" class="eam-status is-{{ $activeThread->status }}">
                                {{ $activeThread->statusLabel() }}
                            </span>
                            <span>{{ $activeThread->categoryLabel() }}</span>
                            @if ($activeThread->dueLabelAst())
                                <span class="eam-num" style="color: #d4a373;">
                                    <i class="bx bx-time-five"></i> Due {{ $activeThread->dueLabelAst() }}
                                </span>
                            @endif
                        </div>
                    </div>
                </div>

                @if ($liveVerification)
                    <div class="eam-verify-strip" id="eamVerifyStrip">
                        <span id="eamVerifyBadge" class="eam-verify-badge {{ ($liveVerification['verified'] ?? false) ? 'is-ok' : 'is-gap' }}">
                            <i class="bx {{ ($liveVerification['verified'] ?? false) ? 'bx-check-circle' : 'bx-error' }}"></i>
                            <span>{{ $liveVerification['status_label'] ?? 'Checked' }}</span>
                        </span>
                        <span id="eamVerifyDetail" class="eam-verify-text">{{ $liveVerification['detail'] ?? '' }}</span>
                        <span id="eamVerifyTime" class="eam-num" style="color: #8f7b74; font-size: 0.72rem;">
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
                            <div class="eam-bubble">{{ $msg->body }}</div>
                            <div class="eam-msg-meta eam-num">{{ $senderLabel }} &middot; {{ $timeAst }}</div>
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
                            rows="2"
                            required
                            placeholder="Reply with your status, exact blocker, or confirm once updated in the CRM..."
                        ></textarea>
                        <button type="submit" id="eamReplyBtn" class="eam-btn-primary">
                            <i class="bx bx-send"></i>
                            <span>Send</span>
                        </button>
                    </form>
                    <div class="eam-composer-hint">
                        Laleen EA verifies live CRM records before marking action items resolved.
                    </div>
                </div>
            @else
                <div class="eam-empty">
                    <div class="eam-empty-title">No active EA thread selected</div>
                    <p class="eam-empty-copy">
                        When Laleen EA opens your Morning Shift Brief or flags an urgent target, it will show up here. Stuck on a shift issue right now?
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

{{-- Structured "Report a Blocker" Modal (No open-ended AI chat sandbox) --}}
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

        const bubble = document.createElement('div');
        bubble.className = 'eam-bubble';
        bubble.textContent = body || '';

        const meta = document.createElement('div');
        meta.className = 'eam-msg-meta eam-num';
        meta.textContent = (senderLabel || 'Laleen EA') + (timeAst ? ' · ' + timeAst : '');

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
