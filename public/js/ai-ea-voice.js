/**
 * Laleen AI Chief of Staff — Phase 2 Real-Time Voice Client (`gemini-live-1`).
 *
 * Uses the Live Interactions API (`v1beta`) over native browser WebRTC with
 * server-minted interaction-scoped ephemeral auth tokens (`auth_tokens/...`).
 * `GEMINI_API_KEY` is NEVER present in the browser.
 */
(function () {
    'use strict';

    const root = document.getElementById('eaVoiceStudio');
    if (!root) {
        return;
    }

    const sessionEndpoint = root.getAttribute('data-session-url') || '';
    const defaultToolEndpoint = root.getAttribute('data-tool-url') || '';
    const autoOpenChat = root.getAttribute('data-auto-open-chat') === '1';
    const csrfToken = root.getAttribute('data-csrf') || '';
    const assistantLabel = root.getAttribute('data-assistant-name') || 'Laleen EA';
    let callerSpeakerLabel = root.getAttribute('data-caller-speaker') || root.getAttribute('data-caller-name') || 'Owner';

    const startBtn = document.getElementById('eaVoiceStartBtn');
    const muteBtn = document.getElementById('eaVoiceMuteBtn');
    const muteLabelEl = document.getElementById('eaVoiceMuteLabel');
    const endBtn = document.getElementById('eaVoiceEndBtn');
    const keyboardBtn = document.getElementById('eaVoiceKeyboardBtn');
    const keyboardLabelEl = document.getElementById('eaVoiceKeyboardLabel');
    const inlineChatWrapEl = document.getElementById('eaVoiceInlineChatWrap');
    const inlineChatCloseBtn = document.getElementById('eaVoiceInlineChatCloseBtn');
    const sessionsSectionEl = document.getElementById('eaVoiceSessionsSection');
    const sessionsSectionHeadEl = document.getElementById('eaVoiceSessionsSectionHead');
    const toggleSessionsSectionBtn = document.getElementById('eaVoiceToggleSessionsSectionBtn');
    const toggleSessionsSectionLabel = document.getElementById('eaVoiceToggleSessionsSectionLabel');
    const toggleAllSessionsBtn = document.getElementById('eaVoiceToggleAllSessionsBtn');
    const transcriptToggleBtn = document.getElementById('eaVoiceTranscriptToggleBtn');
    const transcriptCountEl = document.getElementById('eaVoiceTranscriptCount');
    const transcriptDrawerEl = document.getElementById('eaVoiceTranscriptDrawer');
    const snippetWhoEl = document.getElementById('eaVoiceSnippetWho');
    const snippetTextEl = document.getElementById('eaVoiceSnippetText');
    const bargeForm = document.getElementById('eaVoiceBargeForm');
    const bargeInput = document.getElementById('eaVoiceBargeInput');
    const statusDot = document.getElementById('eaVoiceStatusDot');
    const statusText = document.getElementById('eaVoiceStatusText');
    const timerEl = document.getElementById('eaVoiceTimer');
    const errorEl = document.getElementById('eaVoiceErrorBox');
    const toolBarEl = document.getElementById('eaVoiceToolPills');
    const transcriptEl = document.getElementById('eaVoiceTranscript');
    const emptyTranscriptEl = document.getElementById('eaVoiceTranscriptEmpty');
    const remoteAudioEl = document.getElementById('eaVoiceRemoteAudio');
    const waveCanvas = document.getElementById('eaVoiceWaveform');

    let heroOrbController = null;
    function getHeroOrb() {
        if (!heroOrbController && window.LaleenOrb) {
            heroOrbController = window.LaleenOrb.get('eaVoiceHeroOrb');
        }
        return heroOrbController;
    }

    const SESSIONS_SECTION_STORAGE_KEY = 'laleen_ea_voice_sessions_open';
    let isInlineChatOpen = autoOpenChat || Boolean(inlineChatWrapEl && inlineChatWrapEl.classList.contains('is-open'));
    let isSessionsSectionOpen = false;

    function setSessionsSectionOpen(open, persist) {
        if (!sessionsSectionEl) return;
        isSessionsSectionOpen = Boolean(open);
        sessionsSectionEl.classList.toggle('is-section-open', isSessionsSectionOpen);
        if (sessionsSectionHeadEl) {
            sessionsSectionHeadEl.setAttribute('aria-expanded', isSessionsSectionOpen ? 'true' : 'false');
        }
        if (toggleSessionsSectionBtn) {
            toggleSessionsSectionBtn.setAttribute('aria-expanded', isSessionsSectionOpen ? 'true' : 'false');
            toggleSessionsSectionBtn.classList.toggle('is-open', isSessionsSectionOpen);
        }
        if (toggleSessionsSectionLabel) {
            toggleSessionsSectionLabel.textContent = isSessionsSectionOpen ? 'Hide Sessions' : 'Show Sessions';
        }
        if (persist) {
            try {
                window.localStorage.setItem(SESSIONS_SECTION_STORAGE_KEY, isSessionsSectionOpen ? '1' : '0');
            } catch (e) {}
        }
    }

    function setInlineChatOpen(open) {
        if (!inlineChatWrapEl) return;
        isInlineChatOpen = Boolean(open);
        root.classList.toggle('is-chat-open', isInlineChatOpen);
        inlineChatWrapEl.classList.toggle('is-open', isInlineChatOpen);
        if (keyboardBtn) {
            keyboardBtn.classList.toggle('is-active', isInlineChatOpen);
            keyboardBtn.setAttribute('aria-expanded', isInlineChatOpen ? 'true' : 'false');
        }
        if (keyboardLabelEl) {
            keyboardLabelEl.textContent = isInlineChatOpen ? 'Hide Chat' : 'Chat';
        }
        if (isInlineChatOpen) {
            if (window.LaleenAssistantChat && typeof window.LaleenAssistantChat.onInlineReveal === 'function') {
                window.LaleenAssistantChat.onInlineReveal();
            }
            setTimeout(() => {
                try {
                    inlineChatWrapEl.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                } catch (e) {}
            }, 100);
        }
    }

    function syncExpandAllSessionsBtn() {
        if (!toggleAllSessionsBtn) return;
        const cards = Array.from(document.querySelectorAll('[data-voice-session-card]'));
        if (!cards.length) return;
        const allOpen = cards.every((c) => c.classList.contains('is-expanded'));
        toggleAllSessionsBtn.setAttribute('data-expanded-all', allOpen ? '1' : '0');
        toggleAllSessionsBtn.innerHTML = allOpen
            ? '<i class="bx bx-chevrons-up" aria-hidden="true"></i><span>Collapse All</span>'
            : '<i class="bx bx-chevrons-down" aria-hidden="true"></i><span>Expand All</span>';
    }

    function setDrawerOpen(open) {
        if (!transcriptDrawerEl) return;
        const next = Boolean(open);
        transcriptDrawerEl.classList.toggle('is-open', next);
        if (transcriptToggleBtn) {
            transcriptToggleBtn.classList.toggle('is-open', next);
            transcriptToggleBtn.setAttribute('aria-expanded', next ? 'true' : 'false');
        }
    }

    function updateLiveSnippet(speaker, text) {
        if (!snippetTextEl) return;
        const clean = String(text || '').trim();
        if (!clean) {
            if (snippetWhoEl) {
                snippetWhoEl.textContent = '';
                snippetWhoEl.classList.add('d-none');
            }
            snippetTextEl.classList.add('is-placeholder');
            snippetTextEl.innerHTML = 'Tap <strong>Start Call</strong> for a live briefing with ' + escapeHtml(assistantLabel) + ' — interrupt naturally anytime.';
            return;
        }
        if (snippetWhoEl) {
            snippetWhoEl.textContent = speaker || assistantLabel;
            snippetWhoEl.classList.remove('d-none');
        }
        snippetTextEl.classList.remove('is-placeholder');
        snippetTextEl.textContent = clean;
    }

    const postCallCard = document.getElementById('eaVoicePostCallCard');
    const postCallSummary = document.getElementById('eaVoicePostCallSummary');
    const postCallActionsList = document.getElementById('eaVoicePostCallActions');
    const postCallTranscriptDetails = document.getElementById('eaVoicePostCallTranscriptDetails');
    const postCallTranscriptSummary = document.getElementById('eaVoicePostCallTranscriptSummary');
    const postCallTranscriptDump = document.getElementById('eaVoicePostCallTranscriptDump');
    const postCallSendDmBtn = document.getElementById('eaVoicePostCallSendDmBtn');
    const postCallCreateOpsBtn = document.getElementById('eaVoicePostCallCreateOpsBtn');
    const postCallFeedback = document.getElementById('eaVoicePostCallFeedback');

    const TOOL_LABELS = {
        get_live_ops_audit: 'Checking live Ops audit...',
        get_branch_pulse: 'Checking branch bookings & revenue...',
        get_staff_kpi_status: 'Checking staff KPI status...',
        read_ops_actions: 'Checking Ops Tracker tasks...',
        read_ea_management_threads: 'Checking EA Management inbox...',
        read_branch_complaints_and_evals: 'Checking branch complaints & evals...',
        create_ea_management_thread: 'Opening EA Management Inbox thread...',
        create_ops_action_item: 'Updating Ops Tracker...',
    };

    let pc = null;
    let eventsChannel = null;
    let localStream = null;
    let audioCtx = null;
    let localAnalyser = null;
    let remoteAnalyser = null;
    let rafId = null;
    let timerInterval = null;

    let activeSession = null;
    let callStartedAt = null;
    let isCallActive = false;
    let isMuted = false;
    let isModelSpeaking = false;

    const transcriptRowsById = new Map();
    const transcriptOrder = [];
    const transcriptHistory = [];
    const stepMetaByIndex = new Map();
    const textDecoder = (typeof TextDecoder !== 'undefined') ? new TextDecoder('utf-8') : null;

    function setError(message) {
        if (!errorEl) return;
        if (!message) {
            errorEl.textContent = '';
            errorEl.classList.add('d-none');
            return;
        }
        errorEl.textContent = message;
        errorEl.classList.remove('d-none');
    }

    function setStatus(state, label) {
        if (statusDot) {
            statusDot.className = 'ea-voice-dot is-' + state;
        }
        if (statusText) {
            statusText.textContent = label;
            statusText.classList.remove('is-speaking', 'is-thinking', 'is-muted');
            if (state === 'speaking') {
                statusText.classList.add('is-speaking');
            } else if (state === 'tool' || state === 'connecting' || state === 'saving') {
                statusText.classList.add('is-thinking');
            } else if (state === 'muted') {
                statusText.classList.add('is-muted');
            }
        }
        const orb = getHeroOrb();
        if (orb) {
            if (state === 'speaking') {
                orb.setState('speaking');
            } else if (state === 'tool' || state === 'connecting' || state === 'saving') {
                orb.setState('thinking');
            } else if (state === 'live') {
                orb.setState('listening');
            } else {
                orb.setState('idle');
                orb.setAudioLevel(0);
            }
        }
    }

    function formatClock(totalSeconds) {
        const secs = Math.max(0, Math.floor(totalSeconds));
        const m = Math.floor(secs / 60);
        const s = secs % 60;
        return String(m).padStart(2, '0') + ':' + String(s).padStart(2, '0');
    }

    function nowTimeStr() {
        try {
            return new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
        } catch (e) {
            return '';
        }
    }

    function escapeHtml(raw) {
        return String(raw || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function updateControlsUI() {
        root.classList.toggle('is-call-active', isCallActive);
        if (startBtn) startBtn.disabled = isCallActive;
        if (muteBtn) {
            muteBtn.disabled = !isCallActive;
            muteBtn.classList.toggle('is-muted', isMuted);
            muteBtn.setAttribute('aria-label', isMuted ? 'Unmute microphone' : 'Mute microphone');
            muteBtn.innerHTML = isMuted
                ? '<i class="bx bx-microphone-off" aria-hidden="true"></i>'
                : '<i class="bx bx-microphone" aria-hidden="true"></i>';
        }
        if (muteLabelEl) {
            muteLabelEl.textContent = isMuted ? 'Unmute' : 'Mute';
        }
        if (endBtn) endBtn.disabled = !isCallActive;
        if (bargeInput) bargeInput.disabled = !isCallActive;
        if (keyboardLabelEl) {
            keyboardLabelEl.textContent = isInlineChatOpen ? 'Hide Chat' : 'Chat';
        }
    }

    function showToolPill(callId, toolName, args, state) {
        if (!toolBarEl) return;
        toolBarEl.classList.remove('d-none');

        let label = TOOL_LABELS[toolName] || ('Running ' + toolName + '...');
        if (toolName === 'get_branch_pulse' && args && args.branch) {
            if (String(args.branch).toLowerCase().includes('airport')) {
                label = 'Checking Old Airport bookings...';
            } else if (String(args.branch).toLowerCase().includes('wakrah')) {
                label = 'Checking Al Wakrah bookings...';
            }
        } else if (toolName === 'get_staff_kpi_status' && args && args.staff_name) {
            label = 'Checking ' + args.staff_name + ' KPI status...';
        } else if (toolName === 'read_ops_actions' && args && args.assigned_to) {
            label = 'Checking ' + args.assigned_to + '\'s Ops tasks...';
        } else if (toolName === 'read_ea_management_threads' && args && args.staff_name) {
            label = 'Checking ' + args.staff_name + '\'s EA Inbox...';
        } else if (toolName === 'create_ea_management_thread' && args && args.staff_name) {
            label = 'Opening EA Inbox thread for ' + args.staff_name + '...';
        } else if (toolName === 'read_branch_complaints_and_evals' && args && args.branch) {
            if (String(args.branch).toLowerCase().includes('airport')) {
                label = 'Checking Old Airport complaints & evals...';
            } else if (String(args.branch).toLowerCase().includes('wakrah')) {
                label = 'Checking Al Wakrah complaints & evals...';
            }
        }

        const pillId = 'ea-tool-pill-' + String(callId || Date.now()).replace(/[^a-zA-Z0-9_-]/g, '');
        let pill = document.getElementById(pillId);
        if (!pill) {
            pill = document.createElement('span');
            pill.id = pillId;
            pill.className = 'ea-voice-tool-pill';
            toolBarEl.appendChild(pill);
        }

        if (state === 'done') {
            pill.classList.remove('is-running');
            pill.classList.add('is-done');
            pill.innerHTML = '<i class="bx bx-check"></i><span>' + escapeHtml(label.replace(/\.\.\.$/, '')) + '</span>';
        } else if (state === 'error') {
            pill.classList.remove('is-running');
            pill.classList.add('is-error');
            pill.innerHTML = '<i class="bx bx-error-circle"></i><span>' + escapeHtml(label) + '</span>';
        } else {
            pill.classList.add('is-running');
            pill.innerHTML = '<span class="ea-voice-spin"></span><span>' + escapeHtml(label) + '</span>';
        }
    }

    function normalizeSpeakerSource(rawSource, fallbackSource) {
        if (!rawSource) {
            return fallbackSource || 'model';
        }
        const s = String(rawSource).toLowerCase().trim();
        if (s === 'user' || s === 'owner' || s === 'human' || s === 'input' || s === 'user_input') {
            return 'user';
        }
        return 'model';
    }

    function upsertTranscriptRow(transcriptId, source, textChunk, mode, isFinal) {
        if (!transcriptEl) return;
        if (emptyTranscriptEl) {
            emptyTranscriptEl.classList.add('d-none');
        }

        const key = String(transcriptId || ((source || 'model') + '_' + Date.now()));
        let entry = transcriptRowsById.get(key);

        if (!entry) {
            const normSource = normalizeSpeakerSource(source, 'model');
            const row = document.createElement('div');
            row.className = 'ea-vt-row is-' + normSource;

            const who = document.createElement('div');
            who.className = 'ea-vt-who';
            who.textContent = normSource === 'model' ? assistantLabel : callerSpeakerLabel;

            const body = document.createElement('div');
            body.className = 'ea-vt-text';
            body.setAttribute('dir', 'auto');

            row.appendChild(who);
            row.appendChild(body);
            transcriptEl.appendChild(row);

            entry = {
                id: key,
                source: normSource,
                finalText: '',
                interimText: '',
                text: '',
                ts: nowTimeStr(),
                row: row,
                bodyEl: body,
                savedIndex: null,
            };
            transcriptRowsById.set(key, entry);
            transcriptOrder.push(entry);
        } else if (source) {
            // Only update speaker source if explicitly provided (output.transcript.delta omits `source`)
            const explicitSource = normalizeSpeakerSource(source, entry.source);
            if (explicitSource !== entry.source) {
                entry.source = explicitSource;
                entry.row.className = 'ea-vt-row is-' + explicitSource + (entry.row.classList.contains('is-final') ? ' is-final' : '');
                const whoEl = entry.row.querySelector('.ea-vt-who');
                if (whoEl) {
                    whoEl.textContent = explicitSource === 'model' ? assistantLabel : callerSpeakerLabel;
                }
            }
        }

        const chunkStr = (typeof textChunk === 'string') ? textChunk : '';
        if (chunkStr !== '') {
            if (mode === 'interim') {
                entry.interimText = chunkStr;
            } else if (mode === 'delta') {
                entry.finalText += chunkStr;
                entry.interimText = '';
            } else {
                entry.finalText = chunkStr;
                entry.interimText = '';
            }
        }

        if (isFinal && entry.finalText.trim() === '' && entry.interimText.trim() !== '') {
            entry.finalText = entry.interimText;
            entry.interimText = '';
        }

        const joined = entry.finalText && entry.interimText
            ? (entry.finalText + (/\s$/.test(entry.finalText) || /^\s/.test(entry.interimText) ? '' : ' ') + entry.interimText)
            : (entry.finalText || entry.interimText);
        entry.text = joined;
        entry.bodyEl.textContent = joined;

        if (joined.trim() !== '') {
            updateLiveSnippet(
                entry.source === 'model' ? assistantLabel : callerSpeakerLabel,
                joined.trim()
            );
        }

        if (transcriptCountEl) {
            transcriptCountEl.textContent = transcriptOrder.length > 0 ? String(transcriptOrder.length) : '';
        }

        if (isFinal && entry.text.trim() !== '') {
            entry.row.classList.add('is-final');
            if (entry.savedIndex === null) {
                entry.savedIndex = transcriptHistory.length;
                transcriptHistory.push({
                    source: entry.source,
                    text: entry.text.trim(),
                    ts: entry.ts,
                });
            } else {
                transcriptHistory[entry.savedIndex].text = entry.text.trim();
            }
        }

        transcriptEl.scrollTop = transcriptEl.scrollHeight;
    }

    function sendEvent(payload) {
        if (eventsChannel && eventsChannel.readyState === 'open') {
            eventsChannel.send(JSON.stringify(payload));
            return true;
        }
        return false;
    }

    async function handleToolCallEvent(ev) {
        const callId = ev.call_id || ev.id || ('call_' + Date.now());
        const toolName = ev.name || '';
        const args = (ev.arguments && typeof ev.arguments === 'object') ? ev.arguments : {};

        showToolPill(callId, toolName, args, 'running');
        setStatus('tool', TOOL_LABELS[toolName] || ('Running ' + toolName + '...'));

        const toolUrl = (activeSession && activeSession.tool_endpoint) || defaultToolEndpoint;

        try {
            const resp = await fetch(toolUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
                body: JSON.stringify({
                    tool: toolName,
                    arguments: args,
                    call_id: callId,
                    voice_session_id: activeSession ? activeSession.voice_session_id : null,
                }),
            });

            const data = await resp.json().catch(() => ({}));
            const ok = resp.ok && data && data.ok !== false;
            showToolPill(callId, toolName, args, ok ? 'done' : 'error');

            sendEvent({
                event_type: 'function_result',
                call_id: callId,
                name: toolName,
                is_error: !ok,
                result: data.result || data || { ok: false, error: 'Tool execution failed.' },
            });
        } catch (err) {
            showToolPill(callId, toolName, args, 'error');
            sendEvent({
                event_type: 'function_result',
                call_id: callId,
                name: toolName,
                is_error: true,
                result: { ok: false, error: 'Network error calling CRM tool.' },
            });
        } finally {
            if (isCallActive) {
                setStatus('live', 'Connected · Listening');
            }
        }
    }

    async function decodeEventPayload(rawData) {
        if (typeof rawData === 'string') {
            return rawData;
        }
        if (rawData instanceof ArrayBuffer) {
            return textDecoder ? textDecoder.decode(new Uint8Array(rawData)) : '';
        }
        if (ArrayBuffer.isView(rawData)) {
            return textDecoder ? textDecoder.decode(rawData) : '';
        }
        if (typeof Blob !== 'undefined' && rawData instanceof Blob) {
            return await rawData.text();
        }
        return '';
    }

    function dispatchSingleServerEvent(ev) {
        if (!ev || typeof ev !== 'object') {
            return;
        }

        // Unwrap batched event envelopes if present
        if (Array.isArray(ev.events)) {
            ev.events.forEach((sub) => dispatchSingleServerEvent(sub));
            return;
        }

        const type = ev.event_type || ev.type || '';

        // 1. Live Interactions v1beta transcription events (`output.transcript.*` & `input.transcript.*`)
        if (type === 'output.transcript.start' || type === 'input.transcript.start') {
            const defaultSource = type.startsWith('input.') ? 'user' : (ev.source || 'model');
            const initialText = ev.text || (ev.transcript && ev.transcript.text) || '';
            upsertTranscriptRow(ev.transcript_id || ev.id, ev.source || defaultSource, initialText, 'replace', false);
        } else if (type === 'output.transcript.delta' || type === 'input.transcript.delta') {
            const explicitSource = ev.source || (type.startsWith('input.') ? 'user' : null);
            const deltaText = ev.text || (ev.delta && ev.delta.text) || '';
            const isInterim = ev.transcription_type === 'interim';
            const isFinal = ev.transcription_type === 'final' || ev.is_final === true;
            upsertTranscriptRow(
                ev.transcript_id || ev.id,
                explicitSource,
                deltaText,
                isInterim ? 'interim' : 'delta',
                isFinal
            );
        } else if (type === 'output.transcript.stop' || type === 'input.transcript.stop') {
            const explicitSource = ev.source || (type.startsWith('input.') ? 'user' : null);
            const finalText = ev.text || '';
            upsertTranscriptRow(
                ev.transcript_id || ev.id,
                explicitSource,
                finalText,
                finalText ? 'replace' : 'delta',
                true
            );
        } else if (type === 'step.start') {
            // Capture Live Interactions step metadata (`user_input` vs `model_output`) in case text arrives via `step.delta`
            const idx = ev.index !== undefined ? String(ev.index) : String(Date.now());
            const stepType = (ev.step && ev.step.type) || '';
            if (stepType === 'user_input' || stepType === 'model_output') {
                const src = stepType === 'user_input' ? 'user' : 'model';
                stepMetaByIndex.set(idx, { source: src, id: 'step_' + idx });
                if (ev.step && Array.isArray(ev.step.content)) {
                    const txt = ev.step.content
                        .map((c) => (c && c.type === 'text' && c.text) ? c.text : '')
                        .filter(Boolean)
                        .join(' ');
                    if (txt) {
                        upsertTranscriptRow('step_' + idx, src, txt, 'replace', true);
                    }
                }
            }
        } else if (type === 'step.delta') {
            const idx = ev.index !== undefined ? String(ev.index) : null;
            const meta = idx !== null ? stepMetaByIndex.get(idx) : null;
            if (meta && ev.delta && ev.delta.type === 'text' && ev.delta.text) {
                upsertTranscriptRow(meta.id, meta.source, ev.delta.text, 'delta', false);
            }
        } else if (type === 'step.stop') {
            const idx = ev.index !== undefined ? String(ev.index) : null;
            const meta = idx !== null ? stepMetaByIndex.get(idx) : null;
            if (meta && transcriptRowsById.has(meta.id)) {
                upsertTranscriptRow(meta.id, meta.source, '', 'delta', true);
            }
        } else if (ev.serverContent || ev.server_content) {
            // Defensive support for BidiGenerateContent-style transcription envelopes if ever bridged
            const sc = ev.serverContent || ev.server_content;
            const inTx = sc.inputTranscription || sc.input_transcription;
            const outTx = sc.outputTranscription || sc.output_transcription;
            if (inTx && inTx.text) {
                upsertTranscriptRow('sc_in_' + Date.now(), 'user', inTx.text, 'delta', Boolean(inTx.finished));
            }
            if (outTx && outTx.text) {
                upsertTranscriptRow('sc_out_' + Date.now(), 'model', outTx.text, 'delta', Boolean(outTx.finished));
            }
        } else if (type === 'output.interrupted') {
            // Immediate barge-in: user interrupted Laleen EA mid-sentence
            isModelSpeaking = false;
            setStatus('live', 'Listening...');
        } else if (type === 'interaction.status_update') {
            const st = String(ev.status || '').toLowerCase();
            if (st === 'in_progress') {
                isModelSpeaking = true;
                setStatus('speaking', assistantLabel + ' is speaking...');
            } else if (st === 'requires_action') {
                setStatus('tool', 'Thinking...');
            } else if (st === 'idle') {
                isModelSpeaking = false;
                setStatus(isMuted ? 'muted' : 'live', isMuted ? 'Microphone muted' : 'Listening...');
            }
        } else if (type === 'function_call') {
            handleToolCallEvent(ev);
        } else if (type === 'interaction.requires_reconnection') {
            setStatus('connecting', 'Reconnecting live stream...');
            reconnectWebRtc().catch(() => {
                setError('Live voice stream dropped and could not reconnect automatically.');
                endCall('failed');
            });
        } else if (type === 'error') {
            const msg = (ev.error && ev.error.message) || ev.message || 'Live voice session error.';
            setError(msg);
        }
    }

    async function handleServerEvent(rawData) {
        let text = '';
        try {
            text = await decodeEventPayload(rawData);
        } catch (e) {
            return;
        }
        if (!text || text.trim() === '') {
            return;
        }

        let parsed = null;
        try {
            parsed = JSON.parse(text);
        } catch (e) {
            return;
        }
        dispatchSingleServerEvent(parsed);
    }

    function drawWaveformFrame() {
        if (document.hidden && isCallActive) {
            rafId = null;
            return;
        }

        let dataArr = null;
        let audioLevel = 0;
        const activeAnalyser = (isModelSpeaking && remoteAnalyser)
            ? remoteAnalyser
            : (!isMuted ? localAnalyser : null);

        if (activeAnalyser && isCallActive) {
            dataArr = new Uint8Array(activeAnalyser.frequencyBinCount);
            activeAnalyser.getByteFrequencyData(dataArr);
            let sum = 0;
            const sampleLen = Math.max(1, Math.floor(dataArr.length * 0.65));
            for (let k = 0; k < sampleLen; k++) {
                sum += dataArr[k] || 0;
            }
            const avg = sum / (sampleLen * 255);
            audioLevel = Math.max(0, Math.min(1, avg * 2.35));
        } else if (isCallActive && isModelSpeaking) {
            audioLevel = 0.25 + Math.abs(Math.sin(Date.now() / 220)) * 0.35;
        }

        const orb = getHeroOrb();
        if (orb) {
            orb.setAudioLevel(isCallActive ? audioLevel : 0);
        }

        if (waveCanvas) {
            const ctx = waveCanvas.getContext('2d');
            if (ctx) {
                const rect = waveCanvas.getBoundingClientRect();
                const cssW = Math.max(180, Math.round(rect.width || 280));
                const cssH = Math.max(28, Math.round(rect.height || 40));
                const dpr = Math.min(window.devicePixelRatio || 1, 2);
                const targetW = Math.round(cssW * dpr);
                const targetH = Math.round(cssH * dpr);
                if (waveCanvas.width !== targetW || waveCanvas.height !== targetH) {
                    waveCanvas.width = targetW;
                    waveCanvas.height = targetH;
                }

                ctx.save();
                ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
                ctx.clearRect(0, 0, cssW, cssH);

                const bars = 26;
                const gap = 5;
                const barW = Math.max(3, Math.floor((cssW - gap * (bars - 1)) / bars));
                const startX = Math.floor((cssW - (barW * bars + gap * (bars - 1))) / 2);
                const nowMs = Date.now();

                for (let i = 0; i < bars; i++) {
                    const centerWeight = 0.42 + 0.58 * Math.sin((i / (bars - 1)) * Math.PI);
                    let amp = 0.08 * centerWeight;
                    if (dataArr && isCallActive) {
                        const mirrorIdx = Math.abs(i - (bars - 1) / 2) / ((bars - 1) / 2);
                        const bin = Math.min(dataArr.length - 1, Math.floor(mirrorIdx * (dataArr.length * 0.55)));
                        const binVal = (dataArr[bin] || 0) / 255;
                        amp = Math.max(0.10, (binVal * 0.85 + audioLevel * 0.35) * centerWeight);
                    } else if (isCallActive && !isMuted) {
                        amp = (0.14 + Math.abs(Math.sin(nowMs / 230 + i * 0.48)) * 0.24) * centerWeight;
                    }

                    const barH = Math.max(4, Math.round(Math.min(1, amp) * (cssH - 6)));
                    const x = startX + i * (barW + gap);
                    const y = Math.floor((cssH - barH) / 2);

                    if (isModelSpeaking) {
                        ctx.fillStyle = 'rgba(242, 196, 190, ' + (0.48 + centerWeight * 0.46).toFixed(2) + ')';
                    } else if (isCallActive && !isMuted) {
                        ctx.fillStyle = 'rgba(221, 162, 158, ' + (0.44 + centerWeight * 0.46).toFixed(2) + ')';
                    } else {
                        ctx.fillStyle = 'rgba(221, 162, 158, 0.22)';
                    }

                    if (ctx.roundRect) {
                        ctx.beginPath();
                        ctx.roundRect(x, y, barW, barH, 999);
                        ctx.fill();
                    } else {
                        ctx.fillRect(x, y, barW, barH);
                    }
                }
                ctx.restore();
            }
        }

        if (isCallActive && !document.hidden) {
            rafId = requestAnimationFrame(drawWaveformFrame);
        } else {
            rafId = null;
        }
    }

    document.addEventListener('visibilitychange', () => {
        if (document.hidden) {
            if (rafId) {
                cancelAnimationFrame(rafId);
                rafId = null;
            }
        } else if (isCallActive && !rafId) {
            drawWaveformFrame();
        }
    });

    function waitForIceGatheringComplete(peer) {
        return new Promise((resolve) => {
            if (peer.iceGatheringState === 'complete') {
                resolve();
                return;
            }
            const timer = setTimeout(resolve, 1800);
            peer.addEventListener('icegatheringstatechange', function onChange() {
                if (peer.iceGatheringState === 'complete') {
                    clearTimeout(timer);
                    peer.removeEventListener('icegatheringstatechange', onChange);
                    resolve();
                }
            });
        });
    }

    async function connectWebRtc(sessionConfig) {
        const peer = new RTCPeerConnection({
            iceServers: [{ urls: 'stun:stun.l.google.com:19302' }],
        });
        pc = peer;

        localStream.getTracks().forEach((track) => {
            peer.addTrack(track, localStream);
        });

        peer.ontrack = (event) => {
            const remoteStream = event.streams && event.streams[0] ? event.streams[0] : new MediaStream([event.track]);
            if (remoteAudioEl) {
                remoteAudioEl.srcObject = remoteStream;
                remoteAudioEl.play().catch(() => {});
            }
            if (audioCtx) {
                try {
                    const src = audioCtx.createMediaStreamSource(remoteStream);
                    remoteAnalyser = audioCtx.createAnalyser();
                    remoteAnalyser.fftSize = 128;
                    src.connect(remoteAnalyser);
                } catch (e) {
                    remoteAnalyser = null;
                }
            }
        };

        function bindEventsChannel(ch) {
            if (!ch) return;
            eventsChannel = ch;
            try { ch.binaryType = 'arraybuffer'; } catch (e) {}
            ch.onopen = () => {
                setStatus('live', 'Listening...');
            };
            ch.onmessage = (e) => {
                handleServerEvent(e.data);
            };
            ch.onclose = () => {
                if (isCallActive) {
                    setStatus('idle', 'Stream closed');
                }
            };
        }

        // Listen for BOTH client-created and server-created WebRTC DataChannels
        peer.ondatachannel = (e) => {
            if (e && e.channel) {
                bindEventsChannel(e.channel);
            }
        };

        bindEventsChannel(peer.createDataChannel('events', { ordered: true }));

        const offer = await peer.createOffer({ offerToReceiveAudio: true });
        await peer.setLocalDescription(offer);
        await waitForIceGatheringComplete(peer);

        const sdpResp = await fetch(sessionConfig.webrtc_url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'x-goog-api-key': sessionConfig.auth_token,
            },
            body: JSON.stringify({
                offer_sdp: peer.localDescription.sdp,
            }),
        });

        const sdpJson = await sdpResp.json().catch(() => ({}));
        if (!sdpResp.ok || !sdpJson.answer_sdp) {
            throw new Error((sdpJson.error && sdpJson.error.message) || ('WebRTC SDP handshake failed (HTTP ' + sdpResp.status + ').'));
        }

        await peer.setRemoteDescription({
            type: 'answer',
            sdp: sdpJson.answer_sdp,
        });
    }

    async function reconnectWebRtc() {
        if (!activeSession || !localStream) return;
        if (pc) {
            try { pc.close(); } catch (e) {}
            pc = null;
        }
        await connectWebRtc(activeSession);
        setStatus('live', 'Reconnected · Listening');
    }

    async function startCall() {
        if (isCallActive) return;
        setError('');
        if (postCallCard) postCallCard.classList.add('d-none');
        if (toolBarEl) {
            toolBarEl.innerHTML = '';
            toolBarEl.classList.add('d-none');
        }
        transcriptRowsById.clear();
        transcriptOrder.length = 0;
        transcriptHistory.length = 0;
        stepMetaByIndex.clear();
        if (transcriptEl) {
            transcriptEl.querySelectorAll('.ea-vt-row').forEach((n) => n.remove());
        }
        if (emptyTranscriptEl) emptyTranscriptEl.classList.remove('d-none');
        if (transcriptCountEl) transcriptCountEl.textContent = '';
        updateLiveSnippet(assistantLabel, 'Connecting to live voice session...');

        setStatus('connecting', 'Connecting...');
        if (startBtn) startBtn.disabled = true;

        try {
            // 1. Acquire microphone with echo cancellation & noise suppression for clean barge-in
            const mediaDevices = navigator.mediaDevices;
            if (!mediaDevices || !mediaDevices.getUserMedia) {
                throw new Error('Browser microphone access requires HTTPS or localhost.');
            }

            localStream = await mediaDevices.getUserMedia({
                audio: {
                    echoCancellation: true,
                    noiseSuppression: true,
                    autoGainControl: true,
                },
            });

            const AudioContextCtor = window.AudioContext || window.webkitAudioContext;
            if (AudioContextCtor) {
                audioCtx = new AudioContextCtor();
                const localSrc = audioCtx.createMediaStreamSource(localStream);
                localAnalyser = audioCtx.createAnalyser();
                localAnalyser.fftSize = 128;
                localSrc.connect(localAnalyser);
            }

            // 2. Mint interaction-scoped ephemeral token from Laravel backend (zero API key in browser)
            const resp = await fetch(sessionEndpoint, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
                body: JSON.stringify({}),
            });

            const cfg = await resp.json().catch(() => ({}));
            if (!resp.ok || !cfg.ok || !cfg.auth_token || !cfg.webrtc_url) {
                throw new Error(cfg.message || cfg.error || 'Could not initialize Gemini Live voice session.');
            }

            activeSession = cfg;
            if (cfg.caller_speaker_label) {
                callerSpeakerLabel = cfg.caller_speaker_label;
            }
            setStatus('connecting', 'Connecting to ' + assistantLabel + '...');

            await connectWebRtc(cfg);

            isCallActive = true;
            isMuted = false;
            callStartedAt = Date.now();
            updateControlsUI();

            if (timerInterval) clearInterval(timerInterval);
            timerInterval = setInterval(() => {
                if (timerEl && callStartedAt) {
                    timerEl.textContent = formatClock((Date.now() - callStartedAt) / 1000);
                }
            }, 1000);

            setStatus('live', 'Listening...');
            updateLiveSnippet(assistantLabel, 'Listening — go ahead whenever you are ready.');
            drawWaveformFrame();
        } catch (err) {
            setError(err && err.message ? err.message : 'Unable to start live voice call.');
            cleanupMedia();
            isCallActive = false;
            updateControlsUI();
            setStatus('idle', 'Ready to talk with ' + assistantLabel);
            updateLiveSnippet('', '');
        }
    }

    function cleanupMedia() {
        if (rafId) {
            cancelAnimationFrame(rafId);
            rafId = null;
        }
        if (timerInterval) {
            clearInterval(timerInterval);
            timerInterval = null;
        }
        if (eventsChannel) {
            try { eventsChannel.close(); } catch (e) {}
            eventsChannel = null;
        }
        if (pc) {
            try { pc.close(); } catch (e) {}
            pc = null;
        }
        if (localStream) {
            localStream.getTracks().forEach((t) => {
                try { t.stop(); } catch (e) {}
            });
            localStream = null;
        }
        if (remoteAudioEl) {
            remoteAudioEl.srcObject = null;
        }
        if (audioCtx) {
            try { audioCtx.close(); } catch (e) {}
            audioCtx = null;
            localAnalyser = null;
            remoteAnalyser = null;
        }
        isModelSpeaking = false;
        drawWaveformFrame();
    }

    async function endCall(status) {
        const finalStatus = status || 'completed';
        const durationSeconds = callStartedAt ? Math.max(1, Math.round((Date.now() - callStartedAt) / 1000)) : 0;

        // Build ordered, complete transcript payload including any in-flight/unstopped turns
        const finalTranscriptPayload = [];
        transcriptOrder.forEach((entry) => {
            const txt = String(entry.text || entry.finalText || entry.interimText || '').trim();
            if (txt !== '') {
                finalTranscriptPayload.push({
                    source: entry.source,
                    speaker: entry.source === 'model' ? assistantLabel : callerSpeakerLabel,
                    text: txt,
                    ts: entry.ts,
                });
            }
        });

        sendEvent({ event_type: 'interaction.complete' });
        cleanupMedia();

        isCallActive = false;
        isMuted = false;
        callStartedAt = null;
        updateControlsUI();
        setStatus('saving', 'Saving transcript & generating brief...');

        const sess = activeSession;
        activeSession = null;

        if (!sess || !sess.complete_endpoint) {
            setStatus('idle', 'Call ended');
            return;
        }

        try {
            const resp = await fetch(sess.complete_endpoint, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
                body: JSON.stringify({
                    transcript: finalTranscriptPayload,
                    duration_seconds: durationSeconds,
                    status: finalStatus,
                    auto_send_dm: finalTranscriptPayload.length > 0,
                }),
            });

            const data = await resp.json().catch(() => ({}));
            if (resp.ok && data.ok && data.session) {
                renderPostCallSummary(data.session);
                const turnsLabel = data.session.transcript_turns > 0
                    ? (' · ' + data.session.transcript_turns + ' turns')
                    : '';
                setStatus('idle', 'Call saved (' + data.session.duration + turnsLabel + ')');
            } else {
                setStatus('idle', 'Call ended');
            }
        } catch (err) {
            setStatus('idle', 'Call ended');
        }
    }

    function renderPostCallSummary(session) {
        if (!postCallCard) return;
        postCallCard.classList.remove('d-none');

        if (postCallSummary) {
            postCallSummary.textContent = session.summary || 'Call completed.';
        }

        if (postCallActionsList) {
            postCallActionsList.innerHTML = '';
            const items = Array.isArray(session.action_items) ? session.action_items : [];
            if (items.length === 0) {
                const li = document.createElement('li');
                li.className = 'ea-muted-note';
                li.textContent = 'No action items extracted from this call.';
                postCallActionsList.appendChild(li);
            } else {
                items.forEach((item) => {
                    const li = document.createElement('li');
                    const dueHtml = item.deadline
                        ? ' <span class="ea-badge-soft">Due ' + escapeHtml(item.deadline) + '</span>'
                        : '';
                    li.innerHTML = '<strong>' + escapeHtml(item.title) + '</strong> — '
                        + escapeHtml(item.owner || 'Assigned Owner')
                        + ' <span class="ea-badge-soft">' + escapeHtml(item.scope || 'CRM & General') + '</span>'
                        + dueHtml;
                    postCallActionsList.appendChild(li);
                });
            }
        }

        if (postCallTranscriptDetails && postCallTranscriptSummary && postCallTranscriptDump) {
            const turns = Array.isArray(session.transcript) ? session.transcript : [];
            if (turns.length > 0) {
                const turnWord = turns.length === 1 ? 'turn' : 'turns';
                postCallTranscriptSummary.textContent = 'View Full Transcript (' + turns.length + ' ' + turnWord + ')';
                postCallTranscriptDump.innerHTML = '';
                turns.forEach((t) => {
                    const line = document.createElement('div');
                    line.className = 'ea-p2-dump-line';
                    line.setAttribute('dir', 'auto');
                    const rawSp = String(t.speaker || '').trim();
                    const sp = (rawSp && !/^nika(?:\s*\(laleen\s*ea\))?$/i.test(rawSp))
                        ? rawSp
                        : (t.source === 'model' ? assistantLabel : callerSpeakerLabel);
                    line.innerHTML = '<strong>' + escapeHtml(sp) + ':</strong> ' + escapeHtml(t.text || '');
                    postCallTranscriptDump.appendChild(line);
                });
                postCallTranscriptDetails.classList.remove('d-none');
            } else {
                postCallTranscriptDetails.classList.add('d-none');
            }
        }

        if (postCallSendDmBtn) {
            postCallSendDmBtn.setAttribute('data-url', session.send_dm_endpoint || '');
            postCallSendDmBtn.disabled = false;
        }
        if (postCallCreateOpsBtn) {
            postCallCreateOpsBtn.setAttribute('data-url', session.create_ops_endpoint || '');
            postCallCreateOpsBtn.disabled = !(Array.isArray(session.action_items) && session.action_items.length > 0);
        }
        if (postCallFeedback) {
            if (session.dm_sent) {
                postCallFeedback.textContent = 'Executive Summary & Full Transcript (' + (session.transcript_turns || 0) + ' turns) sent to Telegram Owner DM.';
                postCallFeedback.classList.remove('d-none');
            } else {
                postCallFeedback.textContent = '';
                postCallFeedback.classList.add('d-none');
            }
        }
    }

    if (startBtn) {
        startBtn.addEventListener('click', () => startCall());
    }

    if (muteBtn) {
        muteBtn.addEventListener('click', () => {
            if (!isCallActive || !localStream) return;
            isMuted = !isMuted;
            localStream.getAudioTracks().forEach((t) => {
                t.enabled = !isMuted;
            });
            updateControlsUI();
            setStatus(isMuted ? 'muted' : 'live', isMuted ? 'Microphone muted' : 'Listening...');
        });
    }

    if (endBtn) {
        endBtn.addEventListener('click', () => endCall('completed'));
    }

    if (transcriptToggleBtn) {
        transcriptToggleBtn.addEventListener('click', () => {
            const isOpen = transcriptDrawerEl && transcriptDrawerEl.classList.contains('is-open');
            setDrawerOpen(!isOpen);
        });
    }

    if (keyboardBtn) {
        keyboardBtn.addEventListener('click', () => {
            setInlineChatOpen(!isInlineChatOpen);
        });
    }

    if (inlineChatCloseBtn) {
        inlineChatCloseBtn.addEventListener('click', () => {
            setInlineChatOpen(false);
        });
    }

    // Section-level collapsible Recent Voice Sessions (default collapsed, localStorage-persisted)
    (function initSessionsSectionState() {
        let initialOpen = false;
        try {
            initialOpen = window.localStorage.getItem(SESSIONS_SECTION_STORAGE_KEY) === '1';
        } catch (e) {}
        setSessionsSectionOpen(initialOpen, false);
    })();

    if (sessionsSectionHeadEl) {
        sessionsSectionHeadEl.addEventListener('click', (e) => {
            // Do not toggle the outer section when clicking the inner Expand All / Collapse All button
            if (toggleAllSessionsBtn && (e.target === toggleAllSessionsBtn || toggleAllSessionsBtn.contains(e.target))) {
                return;
            }
            setSessionsSectionOpen(!isSessionsSectionOpen, true);
        });
        sessionsSectionHeadEl.addEventListener('keydown', (e) => {
            if (e.target !== sessionsSectionHeadEl) {
                return;
            }
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                setSessionsSectionOpen(!isSessionsSectionOpen, true);
            }
        });
    }

    // Auto-open inline Assistant Chat cleanly when landing from legacy `?tab=chat` or `?tab=assistant`
    if (autoOpenChat) {
        setInlineChatOpen(true);
    }

    // Collapsible Recent Voice Sessions (individual cards collapsed by default + Expand All / Collapse All)
    document.querySelectorAll('.js-lv-session-toggle').forEach((headerBtn) => {
        headerBtn.addEventListener('click', () => {
            const card = headerBtn.closest('[data-voice-session-card]');
            if (!card) return;
            const willExpand = !card.classList.contains('is-expanded');
            card.classList.toggle('is-expanded', willExpand);
            headerBtn.setAttribute('aria-expanded', willExpand ? 'true' : 'false');
            syncExpandAllSessionsBtn();
        });
    });

    if (toggleAllSessionsBtn) {
        toggleAllSessionsBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            const cards = Array.from(document.querySelectorAll('[data-voice-session-card]'));
            const shouldExpandAll = toggleAllSessionsBtn.getAttribute('data-expanded-all') !== '1';
            cards.forEach((card) => {
                card.classList.toggle('is-expanded', shouldExpandAll);
                const btn = card.querySelector('.js-lv-session-toggle');
                if (btn) btn.setAttribute('aria-expanded', shouldExpandAll ? 'true' : 'false');
            });
            syncExpandAllSessionsBtn();
        });
    }

    if (bargeForm && bargeInput) {
        bargeForm.addEventListener('submit', (e) => {
            e.preventDefault();
            const text = String(bargeInput.value || '').trim();
            if (!text || !isCallActive) return;

            // Text barge-in (`mode: "immediate"`) interrupts Laleen EA immediately on gemini-live-1
            const sent = sendEvent({
                event_type: 'input',
                content: [{ type: 'text', text: text }],
                mode: 'immediate',
            });

            if (sent) {
                upsertTranscriptRow('barge_' + Date.now(), 'user', text, 'replace', true);
                bargeInput.value = '';
            }
        });
    }

    if (postCallSendDmBtn) {
        postCallSendDmBtn.addEventListener('click', async () => {
            const url = postCallSendDmBtn.getAttribute('data-url');
            if (!url) return;
            postCallSendDmBtn.disabled = true;
            try {
                const resp = await fetch(url, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                });
                const data = await resp.json().catch(() => ({}));
                if (postCallFeedback) {
                    postCallFeedback.textContent = data.message || (resp.ok ? 'Sent to Owner DM.' : 'Failed to send.');
                    postCallFeedback.classList.remove('d-none');
                }
                if (!resp.ok) postCallSendDmBtn.disabled = false;
            } catch (e) {
                postCallSendDmBtn.disabled = false;
            }
        });
    }

    if (postCallCreateOpsBtn) {
        postCallCreateOpsBtn.addEventListener('click', async () => {
            const url = postCallCreateOpsBtn.getAttribute('data-url');
            if (!url) return;
            postCallCreateOpsBtn.disabled = true;
            try {
                const resp = await fetch(url, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken },
                });
                const data = await resp.json().catch(() => ({}));
                if (postCallFeedback) {
                    postCallFeedback.textContent = data.message || 'Ops Tracker tasks updated.';
                    postCallFeedback.classList.remove('d-none');
                }
            } catch (e) {
                postCallCreateOpsBtn.disabled = false;
            }
        });
    }

    // Initial idle waveform render
    updateControlsUI();
    drawWaveformFrame();
})();
