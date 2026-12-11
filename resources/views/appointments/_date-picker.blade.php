{{-- Shared Dark-Luxury Month & Year Date Picker enhancer for booking & rescheduling date inputs.
     Enhances any <input type="date"> with a subtle calendar trigger button that opens a floating
     Month & Year popover (position: fixed so modals/drawers never clip it) and dispatches native
     input + change events when a date is chosen so availability loaders react immediately. --}}
<style>
    .laleen-dp-wrap {
        position: relative;
        display: flex;
        align-items: stretch;
        width: 100%;
    }
    .laleen-dp-wrap > input[type="date"] {
        flex: 1 1 auto;
        min-width: 0;
        border-top-right-radius: 0 !important;
        border-bottom-right-radius: 0 !important;
    }
    .laleen-dp-trigger {
        flex: 0 0 auto;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 34px;
        border: 1px solid rgba(229, 184, 168, 0.24);
        border-left: none;
        border-top-right-radius: 6px;
        border-bottom-right-radius: 6px;
        background: rgba(34, 22, 27, 0.92);
        color: #e5b8a8;
        cursor: pointer;
        padding: 0;
        transition: background 0.15s ease, color 0.15s ease, border-color 0.15s ease;
    }
    .laleen-dp-trigger:hover,
    .laleen-dp-trigger[aria-expanded="true"] {
        background: rgba(217, 143, 131, 0.18);
        color: #f8efe6;
        border-color: rgba(229, 184, 168, 0.45);
    }
    .laleen-dp-trigger i {
        font-size: 15px;
        line-height: 1;
    }

    .laleen-dp-popover {
        position: fixed;
        z-index: 1090;
        width: 276px;
        padding: 12px;
        border-radius: 14px;
        background: linear-gradient(180deg, #24191c 0%, #171113 100%);
        border: 1px solid rgba(229, 184, 168, 0.24);
        box-shadow: 0 18px 44px rgba(0, 0, 0, 0.62);
        color: #f8efe6;
        user-select: none;
    }
    .laleen-dp-popover.d-none {
        display: none !important;
    }
    .laleen-dp-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 6px;
        margin-bottom: 10px;
    }
    .laleen-dp-nav-btn {
        width: 28px;
        height: 28px;
        border-radius: 8px;
        border: 1px solid rgba(255, 255, 255, 0.08);
        background: rgba(255, 255, 255, 0.03);
        color: #d9c3ba;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        flex-shrink: 0;
        padding: 0;
        transition: background 0.14s ease, color 0.14s ease, border-color 0.14s ease;
    }
    .laleen-dp-nav-btn:hover {
        background: rgba(217, 143, 131, 0.16);
        border-color: rgba(229, 184, 168, 0.35);
        color: #f8efe6;
    }
    .laleen-dp-selects {
        display: flex;
        align-items: center;
        gap: 5px;
        flex: 1 1 auto;
        min-width: 0;
    }
    .laleen-dp-select {
        appearance: none;
        -webkit-appearance: none;
        background: rgba(255, 255, 255, 0.04);
        border: 1px solid rgba(229, 184, 168, 0.18);
        border-radius: 7px;
        color: #f8efe6;
        font-size: 12px;
        font-weight: 600;
        height: 28px;
        padding: 0 8px;
        cursor: pointer;
        outline: none;
        min-width: 0;
    }
    .laleen-dp-select:focus {
        border-color: rgba(217, 143, 131, 0.55);
    }
    .laleen-dp-select option {
        background: #1e1618;
        color: #f8efe6;
    }
    .laleen-dp-select-month {
        flex: 1 1 auto;
    }
    .laleen-dp-select-year {
        width: 72px;
        flex-shrink: 0;
    }

    .laleen-dp-weekdays {
        display: grid;
        grid-template-columns: repeat(7, minmax(0, 1fr));
        gap: 2px;
        margin-bottom: 4px;
    }
    .laleen-dp-wd {
        text-align: center;
        font-size: 10px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.04em;
        color: #9e8a83;
        padding: 3px 0;
    }
    .laleen-dp-days {
        display: grid;
        grid-template-columns: repeat(7, minmax(0, 1fr));
        gap: 2px;
    }
    .laleen-dp-day {
        height: 31px;
        border: 1px solid transparent;
        border-radius: 8px;
        background: transparent;
        color: #ede1dc;
        font-size: 12px;
        font-weight: 500;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        padding: 0;
        transition: background 0.12s ease, color 0.12s ease, border-color 0.12s ease;
    }
    .laleen-dp-day:hover {
        background: rgba(217, 143, 131, 0.16);
        color: #fff;
    }
    .laleen-dp-day.is-out {
        color: #6b5a54;
    }
    .laleen-dp-day.is-today {
        border-color: rgba(212, 163, 115, 0.55);
        color: #e9c9a2;
        font-weight: 700;
    }
    .laleen-dp-day.is-selected {
        background: #d98f83;
        border-color: #d98f83;
        color: #1c1315;
        font-weight: 700;
    }
    .laleen-dp-foot {
        display: flex;
        align-items: center;
        justify-content: space-between;
        margin-top: 10px;
        padding-top: 8px;
        border-top: 1px solid rgba(255, 255, 255, 0.06);
    }
    .laleen-dp-foot-btn {
        border: none;
        background: transparent;
        color: #e5b8a8;
        font-size: 11.5px;
        font-weight: 600;
        padding: 3px 8px;
        border-radius: 6px;
        cursor: pointer;
        transition: background 0.12s ease, color 0.12s ease;
    }
    .laleen-dp-foot-btn:hover {
        background: rgba(217, 143, 131, 0.14);
        color: #f8efe6;
    }
    .laleen-dp-foot-btn.muted {
        color: #9e8a83;
    }
</style>

<script>
    (function () {
        if (window.LaleenDatePicker) return;

        const MONTHS = [
            'January', 'February', 'March', 'April', 'May', 'June',
            'July', 'August', 'September', 'October', 'November', 'December'
        ];
        const WEEKDAYS = ['Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa'];

        let popoverEl = null;
        let activeInput = null;
        let activeTrigger = null;
        let viewYear = new Date().getFullYear();
        let viewMonth = new Date().getMonth();

        function pad2(n) {
            return String(n).padStart(2, '0');
        }

        function toIsoDate(d) {
            return `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())}`;
        }

        function parseIsoDate(str) {
            if (!str || !/^\d{4}-\d{2}-\d{2}$/.test(str)) return null;
            const [y, m, d] = str.split('-').map(Number);
            const dt = new Date(y, m - 1, d);
            return (dt.getFullYear() === y && dt.getMonth() === m - 1 && dt.getDate() === d) ? dt : null;
        }

        function ensurePopover() {
            if (popoverEl) return popoverEl;
            popoverEl = document.createElement('div');
            popoverEl.className = 'laleen-dp-popover d-none';
            popoverEl.setAttribute('role', 'dialog');
            popoverEl.setAttribute('aria-label', 'Choose date');
            popoverEl.innerHTML = `
                <div class="laleen-dp-head">
                    <button type="button" class="laleen-dp-nav-btn" data-dp-nav="-1" title="Previous month"><i class="bx bx-chevron-left"></i></button>
                    <div class="laleen-dp-selects">
                        <select class="laleen-dp-select laleen-dp-select-month" data-dp-month aria-label="Month"></select>
                        <select class="laleen-dp-select laleen-dp-select-year" data-dp-year aria-label="Year"></select>
                    </div>
                    <button type="button" class="laleen-dp-nav-btn" data-dp-nav="1" title="Next month"><i class="bx bx-chevron-right"></i></button>
                </div>
                <div class="laleen-dp-weekdays">${WEEKDAYS.map(w => `<div class="laleen-dp-wd">${w}</div>`).join('')}</div>
                <div class="laleen-dp-days" data-dp-days></div>
                <div class="laleen-dp-foot">
                    <button type="button" class="laleen-dp-foot-btn" data-dp-today>Today</button>
                    <button type="button" class="laleen-dp-foot-btn muted" data-dp-close>Close</button>
                </div>
            `;
            document.body.appendChild(popoverEl);

            const monthSel = popoverEl.querySelector('[data-dp-month]');
            monthSel.innerHTML = MONTHS.map((label, idx) => `<option value="${idx}">${label}</option>`).join('');

            monthSel.addEventListener('change', () => {
                viewMonth = Number(monthSel.value);
                renderCalendar();
            });
            popoverEl.querySelector('[data-dp-year]').addEventListener('change', (e) => {
                viewYear = Number(e.target.value);
                renderCalendar();
            });
            popoverEl.querySelectorAll('[data-dp-nav]').forEach(btn => {
                btn.addEventListener('click', (e) => {
                    e.stopPropagation();
                    const delta = Number(btn.dataset.dpNav);
                    const next = new Date(viewYear, viewMonth + delta, 1);
                    viewYear = next.getFullYear();
                    viewMonth = next.getMonth();
                    renderCalendar();
                });
            });
            popoverEl.querySelector('[data-dp-today]').addEventListener('click', (e) => {
                e.stopPropagation();
                selectDate(toIsoDate(new Date()));
            });
            popoverEl.querySelector('[data-dp-close]').addEventListener('click', (e) => {
                e.stopPropagation();
                closePopover();
            });
            popoverEl.addEventListener('mousedown', (e) => {
                e.stopPropagation();
            });

            document.addEventListener('mousedown', (e) => {
                if (!popoverEl || popoverEl.classList.contains('d-none')) return;
                if (popoverEl.contains(e.target)) return;
                if (activeTrigger && activeTrigger.contains(e.target)) return;
                if (activeInput && activeInput.contains(e.target)) return;
                closePopover();
            });
            document.addEventListener('keydown', (e) => {
                if (e.key === 'Escape' && popoverEl && !popoverEl.classList.contains('d-none')) {
                    closePopover();
                }
            });
            window.addEventListener('resize', () => {
                if (popoverEl && !popoverEl.classList.contains('d-none')) positionPopover();
            });
            window.addEventListener('scroll', () => {
                if (popoverEl && !popoverEl.classList.contains('d-none')) positionPopover();
            }, true);

            return popoverEl;
        }

        function populateYearSelect() {
            const yearSel = popoverEl.querySelector('[data-dp-year]');
            const nowYear = new Date().getFullYear();
            const minY = Math.min(nowYear - 2, viewYear - 2);
            const maxY = Math.max(nowYear + 5, viewYear + 3);
            let html = '';
            for (let y = minY; y <= maxY; y++) {
                html += `<option value="${y}"${y === viewYear ? ' selected' : ''}>${y}</option>`;
            }
            yearSel.innerHTML = html;
        }

        function renderCalendar() {
            if (!popoverEl) return;
            populateYearSelect();
            popoverEl.querySelector('[data-dp-month]').value = String(viewMonth);

            const daysWrap = popoverEl.querySelector('[data-dp-days]');
            const todayIso = toIsoDate(new Date());
            const selectedIso = activeInput ? activeInput.value : '';

            const firstOfMonth = new Date(viewYear, viewMonth, 1);
            const startDow = firstOfMonth.getDay();
            const gridStart = new Date(viewYear, viewMonth, 1 - startDow);

            let html = '';
            for (let i = 0; i < 42; i++) {
                const cellDate = new Date(gridStart.getFullYear(), gridStart.getMonth(), gridStart.getDate() + i);
                const iso = toIsoDate(cellDate);
                const cls = ['laleen-dp-day'];
                if (cellDate.getMonth() !== viewMonth) cls.push('is-out');
                if (iso === todayIso) cls.push('is-today');
                if (iso === selectedIso) cls.push('is-selected');
                html += `<button type="button" class="${cls.join(' ')}" data-dp-iso="${iso}">${cellDate.getDate()}</button>`;
            }
            daysWrap.innerHTML = html;

            daysWrap.querySelectorAll('[data-dp-iso]').forEach(btn => {
                btn.addEventListener('click', (e) => {
                    e.stopPropagation();
                    selectDate(btn.dataset.dpIso);
                });
            });
        }

        function positionPopover() {
            if (!popoverEl || !activeInput) return;
            const anchorEl = activeInput.closest('.laleen-dp-wrap') || activeInput;
            const rect = anchorEl.getBoundingClientRect();
            const popW = 276;
            const popH = popoverEl.offsetHeight || 312;

            let left = rect.left;
            if (left + popW > window.innerWidth - 10) {
                left = Math.max(10, window.innerWidth - popW - 10);
            }
            if (left < 10) left = 10;

            let top = rect.bottom + 6;
            if (top + popH > window.innerHeight - 10 && rect.top - popH - 6 > 10) {
                top = rect.top - popH - 6;
            }

            popoverEl.style.left = `${Math.round(left)}px`;
            popoverEl.style.top = `${Math.round(top)}px`;
        }

        function openPopover(inputEl, triggerBtn) {
            ensurePopover();
            if (activeInput === inputEl && !popoverEl.classList.contains('d-none')) {
                closePopover();
                return;
            }
            if (activeTrigger) activeTrigger.setAttribute('aria-expanded', 'false');

            activeInput = inputEl;
            activeTrigger = triggerBtn;
            if (activeTrigger) activeTrigger.setAttribute('aria-expanded', 'true');

            const parsed = parseIsoDate(inputEl.value) || new Date();
            viewYear = parsed.getFullYear();
            viewMonth = parsed.getMonth();

            popoverEl.classList.remove('d-none');
            renderCalendar();
            positionPopover();
        }

        function closePopover() {
            if (popoverEl) popoverEl.classList.add('d-none');
            if (activeTrigger) activeTrigger.setAttribute('aria-expanded', 'false');
            activeInput = null;
            activeTrigger = null;
        }

        function selectDate(iso) {
            if (!activeInput) return;
            const target = activeInput;
            target.value = iso;
            closePopover();
            target.dispatchEvent(new Event('input', { bubbles: true }));
            target.dispatchEvent(new Event('change', { bubbles: true }));
        }

        window.LaleenDatePicker = {
            attach(inputOrId) {
                const inputEl = typeof inputOrId === 'string'
                    ? document.getElementById(inputOrId)
                    : inputOrId;
                if (!inputEl || inputEl.dataset.laleenDpAttached === '1') return;
                inputEl.dataset.laleenDpAttached = '1';

                const wrap = document.createElement('div');
                wrap.className = 'laleen-dp-wrap';
                inputEl.parentNode.insertBefore(wrap, inputEl);
                wrap.appendChild(inputEl);

                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'laleen-dp-trigger';
                btn.setAttribute('data-laleen-dp-trigger', inputEl.id || '');
                btn.setAttribute('aria-label', 'Open month & year date picker');
                btn.setAttribute('aria-expanded', 'false');
                btn.title = 'Pick date (Month & Year)';
                btn.innerHTML = '<i class="bx bx-calendar"></i>';
                wrap.appendChild(btn);

                btn.addEventListener('click', (e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    if (inputEl.disabled) return;
                    openPopover(inputEl, btn);
                });
            },
            close: closePopover,
        };
    })();
</script>
