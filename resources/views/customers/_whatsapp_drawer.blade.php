<style>
    #waDrawer {
        background: #1a1514;
        border-left: 1px solid rgba(229, 184, 168, 0.22);
        color: #f8efe6;
        width: min(440px, 100vw);
    }

    #waDrawer .offcanvas-header {
        border-bottom: 1px solid rgba(229, 184, 168, 0.14);
        padding: 16px 20px;
    }

    #waDrawer .offcanvas-title {
        font-size: 16px;
        font-weight: 600;
        color: #f8efe6;
        letter-spacing: -0.01em;
    }

    #waDrawer .wa-close-btn {
        background: transparent;
        border: 1px solid rgba(229, 184, 168, 0.2);
        color: #b8a29a;
        width: 30px;
        height: 30px;
        border-radius: 8px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 18px;
        line-height: 1;
        cursor: pointer;
        transition: color 160ms cubic-bezier(0.22, 1, 0.36, 1), border-color 160ms cubic-bezier(0.22, 1, 0.36, 1), background-color 160ms cubic-bezier(0.22, 1, 0.36, 1);
    }

    #waDrawer .wa-close-btn:hover {
        color: #f8efe6;
        border-color: rgba(229, 184, 168, 0.48);
        background: rgba(229, 184, 168, 0.08);
    }

    #waDrawer .offcanvas-body {
        padding: 18px 20px 22px;
        display: flex;
        flex-direction: column;
        gap: 14px;
    }

    #waDrawer .wa-meta {
        font-size: 13px;
        color: #b8a29a;
        font-variant-numeric: tabular-nums;
    }

    #waDrawer .wa-dnd-notice {
        padding: 10px 12px;
        border-radius: 10px;
        border: 1px solid rgba(253, 164, 175, 0.32);
        background: rgba(253, 164, 175, 0.08);
        color: #fda4af;
        font-size: 13px;
        line-height: 1.45;
    }

    #waDrawer .wa-tone-strip {
        display: grid;
        grid-template-columns: repeat(3, 1fr);
        gap: 6px;
        padding: 3px;
        border-radius: 10px;
        border: 1px solid rgba(229, 184, 168, 0.16);
        background: rgba(14, 11, 10, 0.5);
    }

    #waDrawer .wa-tone {
        border: 1px solid transparent;
        background: transparent;
        color: #b8a29a;
        font-size: 13px;
        font-weight: 500;
        padding: 7px 8px;
        border-radius: 7px;
        cursor: pointer;
        transition: color 160ms cubic-bezier(0.22, 1, 0.36, 1), background-color 160ms cubic-bezier(0.22, 1, 0.36, 1), border-color 160ms cubic-bezier(0.22, 1, 0.36, 1);
    }

    #waDrawer .wa-tone:hover {
        color: #f8efe6;
    }

    #waDrawer .wa-tone.active {
        background: rgba(217, 143, 131, 0.22);
        border-color: rgba(229, 184, 168, 0.42);
        color: #f8efe6;
        font-weight: 600;
    }

    #waDrawer #waScript {
        background: rgba(14, 11, 10, 0.65);
        border: 1px solid rgba(229, 184, 168, 0.2);
        border-radius: 12px;
        color: #f8efe6;
        font-size: 14px;
        line-height: 1.55;
        padding: 12px 14px;
        resize: vertical;
    }

    #waDrawer #waScript:focus {
        border-color: rgba(229, 184, 168, 0.5);
        box-shadow: none;
        outline: none;
    }

    #waDrawer .wa-primary-actions {
        display: flex;
        flex-direction: column;
        gap: 8px;
    }

    #waDrawer .wa-btn-primary {
        width: 100%;
        padding: 10px 14px;
        border-radius: 10px;
        border: 1px solid rgba(229, 184, 168, 0.55);
        background: #d98f83;
        color: #181211;
        font-size: 13.5px;
        font-weight: 600;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 8px;
        cursor: pointer;
        transition: background-color 160ms cubic-bezier(0.22, 1, 0.36, 1), opacity 160ms cubic-bezier(0.22, 1, 0.36, 1);
    }

    #waDrawer .wa-btn-primary:hover:not(:disabled) {
        background: #e5b8a8;
    }

    #waDrawer .wa-btn-primary:disabled {
        opacity: 0.42;
        cursor: not-allowed;
    }

    #waDrawer .wa-secondary-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
    }

    #waDrawer .wa-btn-secondary {
        flex: 1;
        padding: 8px 12px;
        border-radius: 9px;
        border: 1px solid rgba(229, 184, 168, 0.26);
        background: rgba(255, 255, 255, 0.03);
        color: #f8efe6;
        font-size: 13px;
        font-weight: 500;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
        cursor: pointer;
        transition: border-color 160ms cubic-bezier(0.22, 1, 0.36, 1), background-color 160ms cubic-bezier(0.22, 1, 0.36, 1), opacity 160ms cubic-bezier(0.22, 1, 0.36, 1);
    }

    #waDrawer .wa-btn-secondary:hover:not(:disabled) {
        border-color: rgba(229, 184, 168, 0.5);
        background: rgba(229, 184, 168, 0.09);
    }

    #waDrawer .wa-btn-secondary:disabled {
        opacity: 0.42;
        cursor: not-allowed;
    }

    #waDrawer .wa-btn-ghost {
        border: none;
        background: transparent;
        color: #b8a29a;
        font-size: 13px;
        font-weight: 500;
        padding: 6px 8px;
        cursor: pointer;
        transition: color 160ms cubic-bezier(0.22, 1, 0.36, 1);
    }

    #waDrawer .wa-btn-ghost:hover {
        color: #f8efe6;
    }

    #waDrawer .wa-footer-controls {
        border-top: 1px solid rgba(229, 184, 168, 0.14);
        padding-top: 12px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        flex-wrap: wrap;
    }

    #waDrawer .wa-snooze-group {
        display: inline-flex;
        align-items: center;
        gap: 6px;
    }

    #waDrawer .wa-snooze-label {
        font-size: 13px;
        color: #b8a29a;
    }

    #waDrawer .wa-chip-btn {
        border: 1px solid rgba(229, 184, 168, 0.22);
        background: transparent;
        color: #e5d6cf;
        font-size: 13px;
        font-variant-numeric: tabular-nums;
        padding: 4px 10px;
        border-radius: 7px;
        cursor: pointer;
        transition: border-color 160ms cubic-bezier(0.22, 1, 0.36, 1), background-color 160ms cubic-bezier(0.22, 1, 0.36, 1), color 160ms cubic-bezier(0.22, 1, 0.36, 1);
    }

    #waDrawer .wa-chip-btn:hover:not(:disabled) {
        border-color: rgba(212, 163, 115, 0.55);
        background: rgba(212, 163, 115, 0.12);
        color: #f8efe6;
    }

    #waDrawer .wa-dnd-trigger {
        border: 1px solid rgba(253, 164, 175, 0.26);
        background: transparent;
        color: #fda4af;
        font-size: 13px;
        font-weight: 500;
        padding: 4px 10px;
        border-radius: 7px;
        cursor: pointer;
        transition: background-color 160ms cubic-bezier(0.22, 1, 0.36, 1), border-color 160ms cubic-bezier(0.22, 1, 0.36, 1);
    }

    #waDrawer .wa-dnd-trigger:hover:not(:disabled) {
        background: rgba(253, 164, 175, 0.12);
        border-color: rgba(253, 164, 175, 0.5);
    }

    #waDrawer .wa-dnd-confirm {
        border: 1px solid rgba(253, 164, 175, 0.28);
        background: rgba(253, 164, 175, 0.06);
        border-radius: 10px;
        padding: 12px;
        display: flex;
        flex-direction: column;
        gap: 8px;
    }

    #waDrawer .wa-feedback {
        font-size: 13px;
        min-height: 20px;
        color: #6ee7b7;
    }

    #waDrawer .wa-feedback.is-error {
        color: #fda4af;
    }

    @media (prefers-reduced-motion: reduce) {
        #waDrawer * {
            transition: none !important;
        }
    }
</style>

@php
    $waCanEditClients = auth()->user()?->canEdit('clients') ?? false;
@endphp

<div class="offcanvas offcanvas-end" tabindex="-1" id="waDrawer" aria-labelledby="waDrawerLabel">
    <div class="offcanvas-header">
        <h5 class="offcanvas-title" id="waDrawerLabel">Follow-up script · <span id="waClientName"></span></h5>
        <button type="button" class="wa-close-btn" data-bs-dismiss="offcanvas" aria-label="Close">&times;</button>
    </div>
    <div class="offcanvas-body">
        <div class="wa-meta" id="waClientMeta"></div>

        <div class="wa-dnd-notice d-none" id="waDndNotice" role="alert">
            Do Not Disturb active — opted out of promotional outreach<span id="waDndReasonSuffix"></span>
        </div>

        <div class="wa-tone-strip" role="group" aria-label="Message tone">
            <button type="button" class="wa-tone active" data-tone="friendly">Friendly</button>
            <button type="button" class="wa-tone" data-tone="urgency">Limited slots</button>
            <button type="button" class="wa-tone" data-tone="loyalty">Loyalty perk</button>
        </div>

        <textarea id="waScript" class="form-control" rows="6" aria-label="WhatsApp outreach script"></textarea>

        <div class="wa-primary-actions">
            @if ($waCanEditClients)
                <button type="button" class="wa-btn-primary" id="waOpenLogBtn">
                    <i class="bx bxl-whatsapp"></i>
                    <span>Open WhatsApp &amp; Log Sent</span>
                </button>
            @endif
            <div class="wa-secondary-row">
                @if ($waCanEditClients)
                    <button type="button" class="wa-btn-secondary" id="waCopyLogBtn">
                        <i class="bx bx-check"></i>
                        <span>Copy &amp; Log Sent</span>
                    </button>
                @endif
                <button type="button" class="wa-btn-ghost" id="waCopyOnlyBtn">Copy Only</button>
            </div>
        </div>

        <div class="wa-feedback d-none" id="waFeedback" role="status" aria-live="polite"></div>

        @if ($waCanEditClients)
            <div class="wa-footer-controls" id="waFooterControls">
                <div class="wa-snooze-group" role="group" aria-label="Snooze outreach">
                    <span class="wa-snooze-label">Snooze</span>
                    <button type="button" class="wa-chip-btn js-wa-snooze" data-snooze-days="7">7d</button>
                    <button type="button" class="wa-chip-btn js-wa-snooze" data-snooze-days="14">14d</button>
                    <button type="button" class="wa-chip-btn js-wa-snooze" data-snooze-days="30">30d</button>
                </div>
                <button type="button" class="wa-dnd-trigger" id="waMarkDndBtn">Mark DND</button>
            </div>

            <div class="wa-dnd-confirm d-none" id="waDndConfirmBox">
                <div style="font-size: 13px; color: #f8efe6; font-weight: 500;">
                    Confirm Do Not Disturb? This permanently hides the client from promotional outreach lists.
                </div>
                <input type="text" id="waDndReasonInput" class="form-control form-control-sm"
                    maxlength="180" placeholder="Optional reason (e.g. asked not to be messaged)"
                    style="background: rgba(14, 11, 10, 0.7); border-color: rgba(253, 164, 175, 0.3); color: #f8efe6;">
                <div class="d-flex align-items-center justify-content-end gap-2">
                    <button type="button" class="wa-btn-ghost" id="waDndCancelBtn">Cancel</button>
                    <button type="button" class="wa-dnd-trigger" id="waDndConfirmBtn"
                        style="background: rgba(253, 164, 175, 0.16); font-weight: 600;">Confirm DND</button>
                </div>
            </div>
        @endif
    </div>
</div>

<script>
(function () {
    const drawerEl = document.getElementById('waDrawer');
    if (!drawerEl) return;

    let current = null;
    const canEdit = @json($waCanEditClients);

    const scriptEl = document.getElementById('waScript');
    const nameEl = document.getElementById('waClientName');
    const metaEl = document.getElementById('waClientMeta');
    const dndNoticeEl = document.getElementById('waDndNotice');
    const dndReasonSuffixEl = document.getElementById('waDndReasonSuffix');
    const feedbackEl = document.getElementById('waFeedback');
    const openLogBtn = document.getElementById('waOpenLogBtn');
    const copyLogBtn = document.getElementById('waCopyLogBtn');
    const copyOnlyBtn = document.getElementById('waCopyOnlyBtn');
    const markDndBtn = document.getElementById('waMarkDndBtn');
    const dndConfirmBox = document.getElementById('waDndConfirmBox');
    const dndReasonInput = document.getElementById('waDndReasonInput');
    const dndCancelBtn = document.getElementById('waDndCancelBtn');
    const dndConfirmBtn = document.getElementById('waDndConfirmBtn');
    const snoozeBtns = drawerEl.querySelectorAll('.js-wa-snooze');

    const TEMPLATES = {
        friendly: (d) => `Hi ${d.name}! \u{1F44B} It's been ${d.daysSince} day${d.daysSince == 1 ? '' : 's'} since your ${d.service}${d.branch ? ' at ' + d.branch : ''}. Most clients love to refresh this every ${d.interval || 'few'} days — want me to hold a spot for you this week?`,
        urgency: (d) => `Hi ${d.name}, quick heads up — we've got a few slots opening up this week for ${d.service} and thought of you first since you're about due for your next visit. Want me to reserve one before they fill up?`,
        loyalty: (d) => `Hi ${d.name}! You're due for your ${d.service} soon, and you're sitting on ${d.loyalty} loyalty points \u{1F48E} — more than enough for a nice reward when you rebook. Should I pencil you in?`,
    };

    function getCsrfToken() {
        if (window.LaleenCsrf && typeof window.LaleenCsrf.getToken === 'function') {
            return window.LaleenCsrf.getToken();
        }
        return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '{{ csrf_token() }}';
    }

    function showFeedback(message, isError = false) {
        if (!feedbackEl) return;
        feedbackEl.textContent = message;
        feedbackEl.classList.toggle('is-error', isError);
        feedbackEl.classList.remove('d-none');
    }

    function clearFeedback() {
        if (!feedbackEl) return;
        feedbackEl.textContent = '';
        feedbackEl.classList.add('d-none');
        feedbackEl.classList.remove('is-error');
    }

    function copyText(text) {
        if (navigator.clipboard && navigator.clipboard.writeText) {
            return navigator.clipboard.writeText(text).catch(() => fallbackCopy(text));
        }
        return Promise.resolve(fallbackCopy(text));
    }

    function fallbackCopy(text) {
        const ta = document.createElement('textarea');
        ta.value = text;
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        try { document.execCommand('copy'); } catch (e) {}
        document.body.removeChild(ta);
    }

    function applyDndUi(isDnd, reason) {
        if (current) {
            current.isDnd = Boolean(isDnd);
            current.dndReason = reason || '';
        }
        if (dndNoticeEl) {
            dndNoticeEl.classList.toggle('d-none', !isDnd);
        }
        if (dndReasonSuffixEl) {
            dndReasonSuffixEl.textContent = reason ? ' · ' + reason : '';
        }
        if (openLogBtn) {
            openLogBtn.disabled = Boolean(isDnd);
            openLogBtn.title = isDnd ? 'Disabled — Do Not Disturb active' : '';
        }
        if (copyLogBtn) {
            copyLogBtn.disabled = Boolean(isDnd);
            copyLogBtn.title = isDnd ? 'Disabled — Do Not Disturb active' : '';
        }
        if (markDndBtn) {
            markDndBtn.classList.toggle('d-none', Boolean(isDnd));
        }
        if (dndConfirmBox) {
            dndConfirmBox.classList.add('d-none');
        }
    }

    function setBusy(busy) {
        const isDnd = current ? Boolean(current.isDnd) : false;
        if (openLogBtn) openLogBtn.disabled = busy || isDnd;
        if (copyLogBtn) copyLogBtn.disabled = busy || isDnd;
        if (markDndBtn) markDndBtn.disabled = busy;
        if (dndConfirmBtn) dndConfirmBtn.disabled = busy;
        snoozeBtns.forEach((b) => { b.disabled = busy; });
    }

    function render() {
        if (!current) return;
        const activeTone = drawerEl.querySelector('.wa-tone.active');
        const tone = activeTone ? activeTone.dataset.tone : 'friendly';
        scriptEl.value = TEMPLATES[tone](current);
    }

    async function postOutreachLog(payload) {
        if (!current || !current.outreachUrl) return null;
        setBusy(true);
        try {
            const resp = await fetch(current.outreachUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': getCsrfToken(),
                },
                body: JSON.stringify(payload),
            });
            const data = await resp.json().catch(() => ({}));
            if (!resp.ok || !data.success) {
                showFeedback(data.message || 'Could not save outreach log.', true);
                return null;
            }
            if (window.LaleenOutreachUi) {
                if (data.log && typeof window.LaleenOutreachUi.prependLog === 'function') {
                    window.LaleenOutreachUi.prependLog(data.log);
                }
                if (data.customer_state && typeof window.LaleenOutreachUi.syncDndState === 'function') {
                    window.LaleenOutreachUi.syncDndState(data.customer_state);
                }
            }
            return data;
        } catch (err) {
            showFeedback('Network error while logging outreach.', true);
            return null;
        } finally {
            setBusy(false);
        }
    }

    function resolveWhatsappDigits() {
        if (!current) return '';
        let digits = (current.whatsappDigits || current.phone || '').replace(/\D/g, '');
        if (digits.length > 0 && digits.length <= 8) digits = '974' + digits;
        return digits;
    }

    document.querySelectorAll('.wa-trigger').forEach((btn) => {
        btn.addEventListener('click', function () {
            const liveDndState = window.LaleenOutreachUi && typeof window.LaleenOutreachUi.getDndState === 'function'
                ? window.LaleenOutreachUi.getDndState()
                : null;

            current = {
                name: this.dataset.name || 'there',
                phone: this.dataset.phone || '',
                whatsappDigits: this.dataset.whatsappDigits || '',
                service: this.dataset.service || 'your treatment',
                lastVisit: this.dataset.lastVisit || '',
                daysSince: this.dataset.daysSince || '0',
                loyalty: this.dataset.loyalty || 0,
                branch: this.dataset.branch || '',
                interval: this.dataset.interval || '',
                outreachUrl: this.dataset.outreachUrl || '',
                pipeline: this.dataset.pipeline || 'beauty_planner',
                isDnd: liveDndState ? Boolean(liveDndState.isDnd) : this.dataset.isDnd === '1',
                dndReason: liveDndState ? (liveDndState.reason || '') : (this.dataset.dndReason || ''),
            };

            nameEl.textContent = current.name;
            const metaParts = [current.service];
            if (current.lastVisit) metaParts.push('Last visit ' + current.lastVisit);
            if (current.phone) metaParts.push(current.phone);
            metaEl.textContent = metaParts.join(' · ');

            drawerEl.querySelectorAll('.wa-tone').forEach((t) => t.classList.remove('active'));
            drawerEl.querySelector('.wa-tone[data-tone="friendly"]')?.classList.add('active');
            clearFeedback();
            if (dndReasonInput) dndReasonInput.value = '';
            applyDndUi(current.isDnd, current.dndReason);
            render();

            bootstrap.Offcanvas.getOrCreateInstance(drawerEl).show();
        });
    });

    drawerEl.querySelectorAll('.wa-tone').forEach((btn) => {
        btn.addEventListener('click', function () {
            drawerEl.querySelectorAll('.wa-tone').forEach((t) => t.classList.remove('active'));
            this.classList.add('active');
            render();
        });
    });

    if (copyOnlyBtn) {
        copyOnlyBtn.addEventListener('click', function () {
            const text = (scriptEl.value || '').trim();
            if (!text) return;
            copyText(text).then(() => {
                showFeedback('Copied without logging.');
            });
        });
    }

    if (canEdit && openLogBtn) {
        openLogBtn.addEventListener('click', async function () {
            if (!current || current.isDnd) return;
            const text = (scriptEl.value || '').trim();
            if (!text) return;
            const digits = resolveWhatsappDigits();
            if (digits) {
                window.open('https://wa.me/' + digits + '?text=' + encodeURIComponent(text), '_blank', 'noopener');
            }
            const res = await postOutreachLog({
                pipeline: current.pipeline,
                channel: 'whatsapp',
                outcome: 'sent',
                notes: current.service ? ('WhatsApp follow-up: ' + current.service) : 'WhatsApp follow-up',
            });
            if (res) {
                showFeedback('WhatsApp opened & outreach logged.');
            }
        });
    }

    if (canEdit && copyLogBtn) {
        copyLogBtn.addEventListener('click', async function () {
            if (!current || current.isDnd) return;
            const text = (scriptEl.value || '').trim();
            if (!text) return;
            await copyText(text);
            const res = await postOutreachLog({
                pipeline: current.pipeline,
                channel: 'whatsapp',
                outcome: 'sent',
                notes: current.service ? ('Copied & sent: ' + current.service) : 'Copied & sent via WhatsApp',
            });
            if (res) {
                showFeedback('Copied & logged as sent.');
            }
        });
    }

    if (canEdit) {
        snoozeBtns.forEach((btn) => {
            btn.addEventListener('click', async function () {
                if (!current) return;
                const days = parseInt(this.dataset.snoozeDays || '7', 10);
                const res = await postOutreachLog({
                    pipeline: current.pipeline,
                    channel: 'whatsapp',
                    outcome: 'snoozed',
                    snooze_days: days,
                    notes: 'Snoozed for ' + days + ' days',
                });
                if (res) {
                    const untilLabel = res.log?.snooze_until_label || (days + ' days');
                    showFeedback('Snoozed until ' + untilLabel + '.');
                }
            });
        });

        if (markDndBtn && dndConfirmBox) {
            markDndBtn.addEventListener('click', function () {
                dndConfirmBox.classList.remove('d-none');
                dndReasonInput?.focus();
            });
        }

        if (dndCancelBtn && dndConfirmBox) {
            dndCancelBtn.addEventListener('click', function () {
                dndConfirmBox.classList.add('d-none');
            });
        }

        if (dndConfirmBtn) {
            dndConfirmBtn.addEventListener('click', async function () {
                if (!current) return;
                const reason = (dndReasonInput?.value || '').trim();
                const res = await postOutreachLog({
                    pipeline: current.pipeline,
                    channel: 'whatsapp',
                    outcome: 'dnd',
                    notes: reason || 'Marked Do Not Disturb',
                });
                if (res) {
                    applyDndUi(true, res.customer_state?.dnd_reason || reason);
                    showFeedback('Marked Do Not Disturb.');
                }
            });
        }
    }

    window.addEventListener('laleen:customer-dnd-changed', function (ev) {
        if (!ev.detail) return;
        applyDndUi(Boolean(ev.detail.isDnd), ev.detail.reason || '');
    });
})();
</script>
