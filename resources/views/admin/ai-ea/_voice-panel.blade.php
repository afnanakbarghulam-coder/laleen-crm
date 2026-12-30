@php
    $voiceCallerIdentity = \App\Services\Ea\GeminiLiveVoiceService::resolveCallerIdentity(auth()->user());
@endphp

{{-- Phase 2A: Talk to Laleen EA (Live Voice — `gemini-live-1` + `Nika`) --}}
<div class="ea-voice-wrap"
     id="eaVoiceStudio"
     data-session-url="{{ route('ai-ea.voice.session') }}"
     data-tool-url="{{ route('ai-ea.voice.tool') }}"
     data-csrf="{{ csrf_token() }}"
     data-voice-name="{{ $liveVoiceName }}"
     data-caller-name="{{ $voiceCallerIdentity['name'] }}"
     data-caller-role="{{ $voiceCallerIdentity['role'] }}"
     data-caller-speaker="{{ $voiceCallerIdentity['speaker_label'] }}">

    @if (session('success'))
        <div class="ea-flash is-success mb-3">{{ session('success') }}</div>
    @endif
    @if (session('error'))
        <div class="ea-flash is-error mb-3">{{ session('error') }}</div>
    @endif

    {{-- LIVE VOICE CALL STUDIO (SINGLE-LEVEL SURFACE) --}}
    <section class="ea-p2-surface mb-4" aria-label="Talk to Laleen EA Live Voice">
        <div class="ea-p2-head">
            <div>
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <h2 class="ea-p2-title mb-0">Talk to Laleen EA (Live Voice)</h2>
                    <span class="ea-p2-chip">{{ $liveVoiceModel }} &middot; Voice: {{ $liveVoiceName }}</span>
                </div>
                <p class="ea-p2-sub mt-1 mb-0">
                    Real-time WebRTC call grounded in Laleen CRM Operational Bible &amp; live telemetry. Interrupt {{ $liveVoiceName }} anytime (instant barge-in).
                </p>
            </div>

            <div class="ea-voice-status-box">
                <span class="ea-voice-dot is-idle" id="eaVoiceStatusDot"></span>
                <span class="ea-voice-status-lbl" id="eaVoiceStatusText">
                    {{ $liveVoiceConfigured ? 'Ready to connect' : 'GEMINI_API_KEY missing' }}
                </span>
                <span class="ea-voice-timer ea-num" id="eaVoiceTimer">00:00</span>
            </div>
        </div>

        {{-- Waveform & Controls Bar --}}
        <div class="ea-voice-stage">
            <canvas id="eaVoiceWaveform" class="ea-voice-canvas" width="520" height="56" aria-label="Live audio waveform"></canvas>

            <div class="ea-voice-controls">
                <button type="button"
                        id="eaVoiceStartBtn"
                        class="ea-p2-btn-primary"
                        {{ $liveVoiceConfigured ? '' : 'disabled' }}>
                    <i class="bx bx-phone-call"></i>
                    <span>Start Call</span>
                </button>

                <button type="button" id="eaVoiceMuteBtn" class="ea-p2-btn-ghost" disabled>
                    <i class="bx bx-volume-full"></i>
                    <span>Mute</span>
                </button>

                <button type="button" id="eaVoiceEndBtn" class="ea-p2-btn-danger" disabled>
                    <i class="bx bx-phone-off"></i>
                    <span>End Call</span>
                </button>
            </div>

            <audio id="eaVoiceRemoteAudio" autoplay playsinline class="d-none"></audio>

            <div id="eaVoiceErrorBox" class="ea-voice-error d-none" role="alert"></div>

            {{-- Live Tool Call Pills (e.g. "Checking Old Airport bookings...") --}}
            <div id="eaVoiceToolPills" class="ea-voice-tools-bar d-none" aria-live="polite"></div>
        </div>

        {{-- Live Scrolling Transcript + Mid-Call Text Barge-In --}}
        <div class="ea-voice-transcript-zone">
            <div class="ea-voice-transcript-head">
                <span class="ea-p2-eyebrow">Live Transcript</span>
                <span class="ea-voice-hint">Live Tools: Ops Audit &middot; Branch Pulse &middot; Staff KPIs &middot; Ops Tracker</span>
            </div>

            <div class="ea-voice-transcript-body" id="eaVoiceTranscript" aria-live="polite">
                <div class="ea-voice-transcript-empty" id="eaVoiceTranscriptEmpty">
                    Click <strong>Start Call</strong> to brief with <strong>{{ $liveVoiceName }}</strong>. Ask about Old Airport vs. Al Wakrah bookings, unpaid checkouts, Zoya &amp; Areeba leads, Content Calendar Execution %, or confirm a new Ops Tracker item.
                </div>
            </div>

            <form id="eaVoiceBargeForm" class="ea-voice-barge-form">
                <input type="text"
                       id="eaVoiceBargeInput"
                       class="form-control ea-p2-input"
                       placeholder="Optional text barge-in: type to interrupt {{ $liveVoiceName }} mid-sentence..."
                       autocomplete="off"
                       disabled>
                <button type="submit" class="ea-p2-btn-ghost ea-p2-btn-sm">Send</button>
            </form>
        </div>

        {{-- Post-Call Summary & 1-Click Owner DM Delivery (Auto-Populated on Hang-Up) --}}
        <div id="eaVoicePostCallCard" class="ea-voice-postcall d-none">
            <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2">
                <span class="ea-p2-eyebrow" style="color: #6ee7b7;">Call Saved &middot; Executive Summary</span>
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <button type="button" id="eaVoicePostCallCreateOpsBtn" class="ea-p2-btn-ghost ea-p2-btn-sm">
                        <i class="bx bx-task"></i> Send to EA Inbox
                    </button>
                    <button type="button" id="eaVoicePostCallSendDmBtn" class="ea-p2-btn-primary ea-p2-btn-sm">
                        <i class="bx bx-paper-plane"></i> Send Summary to Owner DM
                    </button>
                </div>
            </div>
            <p id="eaVoicePostCallSummary" class="ea-p2-summary-copy mb-2"></p>
            <ul id="eaVoicePostCallActions" class="ea-p2-action-list mb-2"></ul>
            <details id="eaVoicePostCallTranscriptDetails" class="ea-p2-details d-none mt-2">
                <summary id="eaVoicePostCallTranscriptSummary">View Full Transcript (0 turns)</summary>
                <div id="eaVoicePostCallTranscriptDump" class="ea-p2-transcript-dump"></div>
            </details>
            <div id="eaVoicePostCallFeedback" class="ea-p2-inline-ok d-none mt-2"></div>
        </div>
    </section>

    {{-- RECENT SAVED VOICE SESSIONS (`ai_ea_voice_sessions`) --}}
    <section class="ea-p2-surface" aria-label="Recent Live Voice Sessions">
        <div class="ea-p2-head">
            <div>
                <h2 class="ea-p2-title mb-0">Recent Voice Sessions</h2>
                <p class="ea-p2-sub mt-1 mb-0">Auto-saved call summaries, transcripts, and action items.</p>
            </div>
            <span class="ea-p2-chip ea-num">{{ $voiceSessions->count() }} Saved</span>
        </div>

        @forelse ($voiceSessions as $vs)
            @php
                $vsActions = is_array($vs->action_items_json) ? $vs->action_items_json : [];
                $vsTranscript = is_array($vs->transcript_json) ? $vs->transcript_json : [];
                $vsCaller = \App\Services\Ea\GeminiLiveVoiceService::resolveCallerIdentity($vs->user);
            @endphp
            <div class="ea-p2-list-row">
                <div class="d-flex align-items-start justify-content-between gap-3 flex-wrap">
                    <div style="min-width: 0; flex: 1;">
                        <div class="d-flex align-items-center gap-2 flex-wrap mb-1">
                            <span class="ea-p2-row-title">Call #{{ $vs->id }} &middot; {{ $vs->voice_name ?: 'Nika' }}</span>
                            @if ($vs->user)
                                <span class="ea-badge-soft">{{ $vsCaller['speaker_label'] }}</span>
                            @endif
                            <span class="ea-p2-status is-{{ $vs->status }}">{{ ucfirst($vs->status) }}</span>
                            <span class="ea-p2-meta ea-num">{{ $vs->formattedDuration() }}</span>
                            <span class="ea-p2-meta">{{ optional($vs->started_at ?? $vs->created_at)->timezone('Asia/Qatar')->format('d M Y, g:i A') }} AST</span>
                            @if ($vs->sent_to_owner_at)
                                <span class="ea-p2-sent-pill">Sent to Owner DM</span>
                            @endif
                        </div>

                        @if ($vs->summary)
                            <p class="ea-p2-summary-copy mb-2">{{ $vs->summary }}</p>
                        @endif

                        @if (! empty($vsActions))
                            <ul class="ea-p2-action-list mb-2">
                                @foreach ($vsActions as $act)
                                    <li>
                                        <strong>{{ $act['title'] ?? 'Task' }}</strong>
                                        — {{ $act['owner'] ?? 'Assigned Owner' }}
                                        <span class="ea-badge-soft">{{ $act['scope'] ?? 'CRM & General' }}</span>
                                        @if (! empty($act['deadline']))
                                            <span class="ea-badge-soft">Due {{ $act['deadline'] }}</span>
                                        @endif
                                        @if (! empty($act['ea_thread_id']))
                                            <span class="ea-badge-ops">EA #{{ (int) $act['ea_thread_id'] }}</span>
                                        @elseif (! empty($act['ops_task_id']))
                                            <span class="ea-badge-ops">EA #{{ (int) $act['ops_task_id'] }}</span>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        @endif

                        @if (! empty($vsTranscript))
                            <details class="ea-p2-details">
                                <summary>View Full Transcript ({{ count($vsTranscript) }} {{ count($vsTranscript) === 1 ? 'turn' : 'turns' }})</summary>
                                <div class="ea-p2-transcript-dump">
                                    @foreach ($vsTranscript as $turn)
                                        @php
                                            $turnSpeaker = trim((string) ($turn['speaker'] ?? ''));
                                            if ($turnSpeaker === '' || $turnSpeaker === 'user' || $turnSpeaker === 'model') {
                                                $turnSpeaker = ($turn['source'] ?? '') === 'model'
                                                    ? (($vs->voice_name ?: 'Nika') . ' (Laleen EA)')
                                                    : $vsCaller['speaker_label'];
                                            }
                                        @endphp
                                        <div class="ea-p2-dump-line" dir="auto">
                                            <strong>{{ $turnSpeaker }}:</strong>
                                            {{ $turn['text'] ?? '' }}
                                        </div>
                                    @endforeach
                                </div>
                            </details>
                        @endif
                    </div>

                    <div class="d-flex align-items-center gap-2 flex-wrap flex-shrink-0">
                        @if (! empty($vsActions))
                            <form action="{{ route('ai-ea.voice.create-ops', $vs) }}" method="POST" class="m-0">
                                @csrf
                                <button type="submit" class="ea-p2-btn-ghost ea-p2-btn-sm">
                                    <i class="bx bx-task"></i> Send to EA Inbox
                                </button>
                            </form>
                        @endif
                        <form action="{{ route('ai-ea.voice.send-dm', $vs) }}" method="POST" class="m-0">
                            @csrf
                            <button type="submit" class="ea-p2-btn-primary ea-p2-btn-sm">
                                <i class="bx bx-paper-plane"></i> Send Summary to Owner DM
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        @empty
            <div class="ea-p2-empty">
                No voice calls recorded yet. Start a live call above to generate your first executive voice brief.
            </div>
        @endforelse
    </section>
</div>

<script defer src="{{ asset('js/ai-ea-voice.js') }}?v={{ @filemtime(public_path('js/ai-ea-voice.js')) ?: '2' }}"></script>
