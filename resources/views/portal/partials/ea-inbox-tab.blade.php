@php
    $eaData = $eaInboxPayload ?? [];
    $eaThreads = $eaData['threads'] ?? collect();
    $eaActive = $eaData['active_thread'] ?? null;
    $eaFilter = $eaData['status_filter'] ?? 'all';
    $eaCounts = $eaData['status_counts'] ?? ['all' => 0, 'action_required' => 0, 'escalations' => 0, 'resolved' => 0];
    $eaVerify = $eaData['live_verification'] ?? null;
    $eaActiveIsBreached = $eaActive && ($eaActive->status === 'escalated' || $eaActive->isOverdue());
    $eaActiveBreachLabel = $eaActive?->slaBreachDurationLabel();
@endphp

<style>
    .mp-ea-shell {
        display: grid;
        grid-template-columns: 320px minmax(0, 1fr);
        min-height: 520px;
        max-height: 680px;
        background: #111111;
        border: 1px solid rgba(221, 162, 158, 0.16);
        border-radius: 16px;
        overflow: hidden;
    }
    .mp-ea-rail {
        background: #1b1615;
        border-right: 1px solid rgba(255, 255, 255, 0.06);
        display: flex;
        flex-direction: column;
        overflow: hidden;
    }
    .mp-ea-rail-head {
        padding: 12px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        display: flex;
        flex-wrap: wrap;
        gap: 6px;
    }
    .mp-ea-fpill {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 4px 10px;
        border-radius: 999px;
        font-size: 0.72rem;
        font-weight: 600;
        color: #a8958e;
        background: rgba(255, 255, 255, 0.03);
        border: 1px solid rgba(255, 255, 255, 0.06);
        text-decoration: none;
        transition: all 0.14s ease;
    }
    .mp-ea-fpill:hover { color: #f8efe6; border-color: rgba(221, 162, 158, 0.30); }
    .mp-ea-fpill.active {
        background: rgba(221, 162, 158, 0.16);
        border-color: rgba(221, 162, 158, 0.45);
        color: #f8efe6;
    }
    .mp-ea-fpill.is-esc { border-color: rgba(244, 63, 94, 0.34); color: #fda4af; }
    .mp-ea-fpill.is-esc.active { background: rgba(244, 63, 94, 0.18); color: #ffe4e6; }

    .mp-ea-list {
        flex: 1;
        overflow-y: auto;
        padding: 8px;
        display: flex;
        flex-direction: column;
        gap: 4px;
    }
    .mp-ea-card {
        display: block;
        padding: 12px 13px;
        border-radius: 11px;
        border-left: 3px solid transparent;
        text-decoration: none;
        color: inherit;
        transition: background 0.14s ease;
    }
    .mp-ea-card:hover { background: rgba(255, 255, 255, 0.035); color: inherit; }
    .mp-ea-card.is-active { background: rgba(221, 162, 158, 0.09); border-left-color: #DDA29E; }
    .mp-ea-card.is-breached { background: rgba(244, 63, 94, 0.045); border-left-color: #f43f5e; }
    .mp-ea-card.is-breached.is-active { background: rgba(244, 63, 94, 0.11); border-left-color: #fb7185; }

    .mp-ea-status {
        display: inline-flex;
        align-items: center;
        padding: 2px 8px;
        border-radius: 999px;
        font-size: 0.64rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.04em;
        white-space: nowrap;
    }
    .mp-ea-status.is-action_required { background: rgba(221, 162, 158, 0.16); color: #f4ccc8; }
    .mp-ea-status.is-escalated { background: rgba(244, 63, 94, 0.20); color: #fda4af; }
    .mp-ea-status.is-awaiting_verification { background: rgba(212, 163, 115, 0.18); color: #f3cfa4; }
    .mp-ea-status.is-resolved { background: rgba(16, 185, 129, 0.15); color: #6ee7b7; }

    .mp-ea-pane {
        display: flex;
        flex-direction: column;
        overflow: hidden;
        min-width: 0;
        background: #111111;
    }
    .mp-ea-pane-head {
        padding: 16px 22px 14px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        background: rgba(27, 22, 21, 0.55);
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 10px;
    }
    .mp-ea-pane-head.is-breached {
        border-left: 3px solid #f43f5e;
        background: linear-gradient(90deg, rgba(244, 63, 94, 0.08) 0%, rgba(27, 22, 21, 0.55) 45%);
    }
    .mp-ea-messages {
        flex: 1;
        overflow-y: auto;
        padding: 20px 22px;
        display: flex;
        flex-direction: column;
        gap: 15px;
    }
    .mp-ea-msg {
        display: flex;
        flex-direction: column;
        max-width: 82%;
        gap: 4px;
    }
    .mp-ea-msg.is-ea { align-self: flex-start; align-items: flex-start; }
    .mp-ea-msg.is-staff { align-self: flex-end; align-items: flex-end; }
    .mp-ea-msg.is-owner { align-self: flex-start; align-items: flex-start; }
    .mp-ea-sender {
        font-size: 0.67rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.07em;
        color: #DDA29E;
        padding: 0 4px;
    }
    .mp-ea-msg.is-staff .mp-ea-sender { color: #a8958e; }
    .mp-ea-msg.is-owner .mp-ea-sender { color: #e2bc8e; }
    .mp-ea-bubble {
        padding: 12px 16px;
        border-radius: 14px;
        font-size: 0.84rem;
        line-height: 1.58;
        white-space: pre-line;
        word-break: break-word;
    }
    .mp-ea-msg.is-ea .mp-ea-bubble {
        background: #1b1615;
        border: 1px solid rgba(255, 255, 255, 0.06);
        border-left: 2px solid rgba(221, 162, 158, 0.58);
        color: #f6ede8;
        border-bottom-left-radius: 4px;
    }
    .mp-ea-msg.is-staff .mp-ea-bubble {
        background: rgba(221, 162, 158, 0.14);
        border: 1px solid rgba(221, 162, 158, 0.28);
        color: #fff8f5;
        border-bottom-right-radius: 4px;
    }
    .mp-ea-msg.is-owner .mp-ea-bubble {
        background: rgba(212, 163, 115, 0.14);
        border: 1px solid rgba(212, 163, 115, 0.36);
        color: #fdf6ec;
        border-bottom-left-radius: 4px;
    }
    .mp-ea-composer {
        position: sticky;
        bottom: 0;
        padding: 12px 20px 14px;
        border-top: 1px solid rgba(255, 255, 255, 0.06);
        background: #161211;
    }
    .mp-ea-textarea {
        flex: 1;
        resize: none;
        min-height: 42px;
        max-height: 120px;
        padding: 9px 13px;
        border-radius: 11px;
        border: 1px solid rgba(221, 162, 158, 0.22);
        background: #111111;
        color: #f8efe6;
        font-size: 0.84rem;
        line-height: 1.45;
        outline: none;
    }
    .mp-ea-textarea:focus { border-color: rgba(221, 162, 158, 0.55); }
    .mp-ea-textarea::placeholder { color: #786862; }

    @media (max-width: 860px) {
        .mp-ea-shell { grid-template-columns: 1fr; max-height: none; }
        .mp-ea-rail { border-right: none; border-bottom: 1px solid rgba(255, 255, 255, 0.06); max-height: 270px; }
        .mp-ea-messages { min-height: 240px; max-height: 380px; }
        .mp-ea-msg { max-width: 92%; }
    }
</style>

<div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
    <div>
        <h2 style="font-family: 'Playfair Display', serif; font-size: 1.2rem; font-weight: 700; color: #f8efe6; margin: 0;">
            EA Inbox
        </h2>
        <div style="font-size: 0.78rem; color: #9e8c85;">
            Directives, deadlines, and live SLA check-ins from Laleen EA &middot; Doha Time (AST)
        </div>
    </div>

    @if (!$isAdminPreview)
        <button type="button" class="mp-btn-rosegold" data-bs-toggle="modal" data-bs-target="#mpReportBlockerModal">
            <i class="bx bx-error-circle"></i>
            <span>Report a Blocker</span>
        </button>
    @endif
</div>

<div class="mp-ea-shell">
    {{-- Left Rail --}}
    <aside class="mp-ea-rail" aria-label="Profile EA Inbox threads">
        <nav class="mp-ea-rail-head" aria-label="Filter EA Inbox threads">
            @php
                $eaFilterPills = [
                    'all' => ['label' => 'All', 'esc' => false],
                    'action_required' => ['label' => 'Action Required', 'esc' => false],
                    'escalations' => ['label' => 'Escalations', 'esc' => true],
                    'resolved' => ['label' => 'Resolved', 'esc' => false],
                ];
            @endphp
            @foreach ($eaFilterPills as $fKey => $fMeta)
                <a href="{{ $makeTabUrl('ea_inbox', ['ea_status' => $fKey]) }}"
                   class="mp-ea-fpill {{ $eaFilter === $fKey ? 'active' : '' }} {{ $fMeta['esc'] ? 'is-esc' : '' }}">
                    <span>{{ $fMeta['label'] }}</span>
                    <span class="mp-num" style="opacity: 0.85;">{{ (int) ($eaCounts[$fKey] ?? 0) }}</span>
                </a>
            @endforeach
        </nav>

        <div class="mp-ea-list">
            @forelse ($eaThreads as $th)
                @php
                    $isSel = $eaActive && (int) $eaActive->id === (int) $th->id;
                    $isBr = $th->status === 'escalated' || $th->isOverdue();
                    $slaTxt = $isBr ? ($th->slaBreachDurationLabel() ?: $th->slaCountdownLabel()) : $th->slaCountdownLabel();
                @endphp
                <a href="{{ $makeTabUrl('ea_inbox', ['ea_status' => $eaFilter, 'thread' => $th->id]) }}"
                   class="mp-ea-card {{ $isSel ? 'is-active' : '' }} {{ $isBr ? 'is-breached' : '' }}">
                    <div class="d-flex align-items-center justify-content-between gap-2 mb-1">
                        <span style="font-size: 0.74rem; font-weight: 700; color: #DDA29E;">{{ $profile['name'] }}</span>
                        <span class="mp-ea-status is-{{ $th->status }}">{{ $th->statusLabel() }}</span>
                    </div>
                    <div style="font-size: 0.83rem; font-weight: 600; color: #f8efe6; line-height: 1.35; margin-bottom: 6px;">
                        {{ $th->title }}
                    </div>
                    @if ($slaTxt)
                        <div class="mp-num" style="font-size: 0.7rem; color: {{ $isBr ? '#fda4af' : '#a8958e' }}; font-weight: {{ $isBr ? '600' : '500' }};">
                            <i class="bx {{ $isBr ? 'bx-error-circle' : 'bx-time-five' }}"></i> {{ $slaTxt }}
                        </div>
                    @endif
                </a>
            @empty
                <div class="text-center py-5 px-3" style="font-size: 0.8rem; color: #9e8c85;">
                    No EA threads match this filter right now.
                </div>
            @endforelse
        </div>
    </aside>

    {{-- Right Pane --}}
    <section class="mp-ea-pane" aria-label="Active EA Inbox thread">
        @if ($eaActive)
            <div class="mp-ea-pane-head {{ $eaActiveIsBreached ? 'is-breached' : '' }}">
                <div>
                    <div class="d-flex align-items-center flex-wrap gap-2 mb-1">
                        <span style="font-size: 0.82rem; font-weight: 700; color: #DDA29E;">{{ $profile['name'] }}</span>
                        <span style="font-size: 0.73rem; color: #9e8c85;">&middot; {{ $profile['role_badge'] }}</span>
                        <span id="mpEaStatusBadge" class="mp-ea-status is-{{ $eaActive->status }}">{{ $eaActive->statusLabel() }}</span>
                        @if ($eaActiveIsBreached && $eaActiveBreachLabel)
                            <span class="mp-num" style="padding: 2px 8px; border-radius: 999px; font-size: 0.67rem; font-weight: 700; background: rgba(244, 63, 94, 0.16); color: #fda4af;">
                                {{ $eaActiveBreachLabel }}
                            </span>
                        @endif
                    </div>
                    <div style="font-family: 'Playfair Display', serif; font-size: 1.08rem; font-weight: 700; color: #f8efe6; margin-bottom: 4px;">
                        {{ $eaActive->title }}
                    </div>
                    @if ($eaActive->dueLabelAst())
                        <div class="mp-num" style="font-size: 0.74rem; color: #d4a373;">
                            <i class="bx bx-calendar-event"></i> Hard Deadline: {{ $eaActive->dueLabelAst() }}
                        </div>
                    @endif
                </div>

                @if ($isAdminPreview && $eaActive->status !== 'resolved')
                    <form action="{{ route('ai-ea.oversight.resolve', $eaActive) }}" method="POST" class="m-0">
                        @csrf
                        <button type="submit" class="mp-btn-ghost py-1 px-3" style="border-color: rgba(110, 231, 183, 0.38); color: #6ee7b7;">
                            <i class="bx bx-check-double"></i> Mark Resolved
                        </button>
                    </form>
                @endif
            </div>

            @if ($eaVerify)
                <div class="px-4 py-2 d-flex align-items-center gap-2 flex-wrap"
                     style="border-bottom: 1px solid rgba(255, 255, 255, 0.05); background: rgba(255, 255, 255, 0.015); font-size: 0.75rem;">
                    <span id="mpEaVerifyBadge" style="padding: 2px 8px; border-radius: 999px; font-size: 0.66rem; font-weight: 700; background: {{ ($eaVerify['verified'] ?? false) ? 'rgba(16, 185, 129, 0.14)' : 'rgba(244, 63, 94, 0.15)' }}; color: {{ ($eaVerify['verified'] ?? false) ? '#6ee7b7' : '#fda4af' }};">
                        {{ $eaVerify['status_label'] ?? 'Checked' }}
                    </span>
                    <span id="mpEaVerifyDetail" style="color: #cbbcb5;">{{ $eaVerify['detail'] ?? '' }}</span>
                </div>
            @endif

            <div class="mp-ea-messages" id="mpEaMessageList">
                @foreach ($eaActive->messages as $msg)
                    @php
                        $sCls = $msg->sender_type === 'staff' ? 'is-staff' : ($msg->sender_type === 'owner' ? 'is-owner' : 'is-ea');
                        $sLbl = (!$isAdminPreview && $msg->sender_type === 'staff') ? 'You' : $msg->senderLabel();
                        $sTime = $msg->metadata['sent_at_ast'] ?? $msg->created_at?->copy()->timezone('Asia/Qatar')->format('H:i') . ' AST';
                    @endphp
                    <div class="mp-ea-msg {{ $sCls }}">
                        <div class="mp-ea-sender">{{ $sLbl }}</div>
                        <div class="mp-ea-bubble">{{ $msg->body }}</div>
                        <div class="mp-num" style="font-size: 0.68rem; color: #7d6d67; padding: 0 4px;">{{ $sTime }}</div>
                    </div>
                @endforeach
            </div>

            <div class="mp-ea-composer">
                @if ($isAdminPreview)
                    <form action="{{ route('ai-ea.oversight.owner-reply', $eaActive) }}" method="POST" class="d-flex align-items-end gap-2">
                        @csrf
                        <textarea name="body" rows="1" required class="mp-ea-textarea" placeholder="Reply directly as Owner (Afnan)..."></textarea>
                        <button type="submit" class="mp-btn-rosegold" style="white-space: nowrap;">
                            <i class="bx bx-send"></i> Reply as Owner
                        </button>
                    </form>
                @else
                    <form id="mpEaReplyForm" action="{{ route('ea-management.reply', $eaActive) }}" method="POST" class="d-flex align-items-end gap-2">
                        @csrf
                        <input type="hidden" name="from_portal" value="1">
                        <textarea id="mpEaReplyInput" name="body" rows="1" required class="mp-ea-textarea"
                                  placeholder="Reply with your update, blocker, or confirm once completed in CRM..."></textarea>
                        <button type="submit" id="mpEaReplyBtn" class="mp-btn-rosegold" style="white-space: nowrap;">
                            <i class="bx bx-send"></i> Send
                        </button>
                    </form>
                @endif
            </div>
        @else
            <div class="text-center my-auto px-4 py-5" style="color: #9e8c85;">
                <div style="font-family: 'Playfair Display', serif; font-size: 1.08rem; color: #f8efe6; margin-bottom: 6px;">
                    All caught up
                </div>
                <p style="font-size: 0.8rem; max-width: 340px; margin: 0 auto 14px;">
                    No active EA directives or deadlines in this filter.
                </p>
                @if (!$isAdminPreview)
                    <button type="button" class="mp-btn-rosegold" data-bs-toggle="modal" data-bs-target="#mpReportBlockerModal">
                        <i class="bx bx-error-circle"></i> Report a Blocker
                    </button>
                @endif
            </div>
        @endif
    </section>
</div>

@if (!$isAdminPreview)
<div class="modal fade mp-modal" id="mpReportBlockerModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form action="{{ route('ea-management.blockers.store') }}" method="POST">
                @csrf
                <input type="hidden" name="from_portal" value="1">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold mb-0">Report an Operational Blocker</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label" for="mpBlockerTitle">What is blocked? *</label>
                        <input type="text" id="mpBlockerTitle" name="title" class="form-control" required maxlength="180" placeholder="e.g., POS terminal disconnected at front desk">
                    </div>
                    <div>
                        <label class="form-label" for="mpBlockerDetails">Exact details &amp; what you need *</label>
                        <textarea id="mpBlockerDetails" name="details" rows="4" class="form-control" required maxlength="2500" placeholder="Describe the blocker and what decision or fix is needed..."></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="mp-btn-ghost" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="mp-btn-rosegold"><i class="bx bx-send"></i> Submit Blocker</button>
                </div>
            </form>
        </div>
    </div>
</div>
@endif

@if ($eaActive && !$isAdminPreview)
<script>
(function () {
    const form = document.getElementById('mpEaReplyForm');
    const input = document.getElementById('mpEaReplyInput');
    const btn = document.getElementById('mpEaReplyBtn');
    const list = document.getElementById('mpEaMessageList');
    const statusBadge = document.getElementById('mpEaStatusBadge');
    const verifyBadge = document.getElementById('mpEaVerifyBadge');
    const verifyDetail = document.getElementById('mpEaVerifyDetail');

    if (list) list.scrollTop = list.scrollHeight;
    if (!form || !input || !btn || !list) return;

    function addBubble(senderType, label, body, timeAst) {
        const wrap = document.createElement('div');
        wrap.className = 'mp-ea-msg ' + (senderType === 'staff' ? 'is-staff' : (senderType === 'owner' ? 'is-owner' : 'is-ea'));
        const s = document.createElement('div');
        s.className = 'mp-ea-sender';
        s.textContent = label || 'Laleen EA';
        const b = document.createElement('div');
        b.className = 'mp-ea-bubble';
        b.textContent = body || '';
        const m = document.createElement('div');
        m.className = 'mp-num';
        m.style.cssText = 'font-size: 0.68rem; color: #7d6d67; padding: 0 4px;';
        m.textContent = timeAst || '';
        wrap.appendChild(s);
        wrap.appendChild(b);
        wrap.appendChild(m);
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
            if (!resp.ok) { form.submit(); return; }
            const data = await resp.json();
            if (data.staff_message) addBubble('staff', 'You', data.staff_message.body, data.staff_message.time_ast);
            if (data.ea_message) {
                addBubble('ea', 'Laleen EA', data.ea_message.body, data.ea_message.time_ast);
                const v = data.ea_message.db_verification;
                if (v && verifyBadge && verifyDetail) {
                    verifyBadge.textContent = v.status_label || 'Checked';
                    verifyBadge.style.background = v.verified ? 'rgba(16, 185, 129, 0.14)' : 'rgba(244, 63, 94, 0.15)';
                    verifyBadge.style.color = v.verified ? '#6ee7b7' : '#fda4af';
                    verifyDetail.textContent = v.detail || '';
                }
            }
            if (data.thread && statusBadge) {
                statusBadge.className = 'mp-ea-status is-' + data.thread.status;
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
