@php
    $voiceCallerIdentity = \App\Services\Ea\GeminiLiveVoiceService::resolveCallerIdentity(auth()->user());
    $autoOpenInlineChat = (bool) ($autoOpenInlineChat ?? false);
@endphp

<style>
    /* Dark-Luxury Live Voice Hero Stage (#140F10 surface, Blush-Rose #DDA29E / #F2C4BE / #FCF8F8) */
    .lv-hero-card {
        position: relative;
        display: flex;
        flex-direction: column;
        justify-content: space-between;
        background:
            radial-gradient(ellipse 75% 48% at 50% 42%, rgba(92, 58, 61, 0.28) 0%, rgba(20, 15, 16, 0) 70%),
            linear-gradient(180deg, #181113 0%, #140F10 56%, #110C0D 100%);
        border: 1px solid rgba(221, 162, 158, 0.18);
        border-radius: 20px;
        box-shadow: 0 24px 60px rgba(0, 0, 0, 0.48);
        overflow: hidden;
        min-height: 580px;
        transition: min-height 0.28s cubic-bezier(0.22, 1, 0.36, 1), border-radius 0.24s ease;
    }

    .lv-topbar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        padding: 16px 22px 10px;
        flex-wrap: wrap;
        z-index: 2;
    }

    .lv-topbar-left {
        display: flex;
        align-items: center;
        gap: 10px;
        min-width: 0;
        flex-wrap: wrap;
    }

    .lv-badge {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 5px 13px;
        border-radius: 999px;
        background: rgba(252, 248, 248, 0.04);
        border: 1px solid rgba(221, 162, 158, 0.20);
        font-size: 0.74rem;
        font-weight: 600;
        letter-spacing: 0.02em;
        color: #f2dfd9;
        white-space: nowrap;
    }

    .lv-model-meta {
        font-size: 0.71rem;
        font-weight: 500;
        color: #9e8780;
        white-space: nowrap;
    }

    .lv-topbar-right {
        display: flex;
        align-items: center;
        gap: 8px;
        flex-shrink: 0;
    }

    .lv-timer-pill {
        display: inline-flex;
        align-items: center;
        padding: 5px 11px;
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.03);
        border: 1px solid rgba(255, 255, 255, 0.07);
        font-size: 0.74rem;
        font-weight: 700;
        color: #e5b8a8;
    }

    .lv-drawer-toggle {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 5px 12px;
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.03);
        border: 1px solid rgba(221, 162, 158, 0.20);
        color: #d6c2bc;
        font-size: 0.74rem;
        font-weight: 600;
        cursor: pointer;
        transition: border-color 0.16s ease, color 0.16s ease, background 0.16s ease;
    }

    .lv-drawer-toggle:hover,
    .lv-drawer-toggle.is-open {
        border-color: rgba(221, 162, 158, 0.48);
        background: rgba(221, 162, 158, 0.10);
        color: #FCF8F8;
    }

    .lv-drawer-count {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 17px;
        height: 17px;
        padding: 0 5px;
        border-radius: 999px;
        font-size: 0.66rem;
        font-weight: 700;
        background: rgba(221, 162, 158, 0.20);
        color: #F2C4BE;
    }

    .lv-drawer-count:empty {
        display: none;
    }

    /* Center Stage: Orb + Status + Vertical Blush-Rose Waveform + Live Snippet */
    .lv-stage-center {
        flex: 1 1 auto;
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        padding: 8px 20px 14px;
        gap: 12px;
        text-align: center;
        min-width: 0;
        transition: padding 0.24s ease, gap 0.24s ease;
    }

    .lv-orb-stage {
        width: 100%;
        display: flex;
        align-items: center;
        justify-content: center;
        position: relative;
    }

    .lv-orb-stage .laleen-orb-host.is-lg.has-waves {
        transition: height 0.28s cubic-bezier(0.22, 1, 0.36, 1), max-width 0.28s cubic-bezier(0.22, 1, 0.36, 1);
    }

    .lv-status-label {
        font-family: 'Playfair Display', serif;
        font-size: 1.24rem;
        font-weight: 600;
        letter-spacing: 0.01em;
        color: #FCF8F8;
        margin: 0;
        min-height: 28px;
        transition: color 0.18s ease, font-size 0.24s ease;
    }

    .lv-status-label.is-speaking {
        color: #F2C4BE;
    }

    .lv-status-label.is-thinking {
        color: #e5b8a8;
    }

    .lv-status-label.is-muted {
        color: #fcd882;
    }

    .lv-wave-canvas {
        width: min(100%, 300px);
        height: 44px;
        display: block;
        transition: width 0.24s ease, height 0.24s ease;
    }

    .lv-live-snippet {
        max-width: 600px;
        min-height: 44px;
        padding: 4px 12px;
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        gap: 2px;
    }

    .lv-snippet-who {
        font-size: 0.66rem;
        font-weight: 700;
        letter-spacing: 0.09em;
        text-transform: uppercase;
        color: #DDA29E;
    }

    .lv-snippet-text {
        font-size: 0.92rem;
        line-height: 1.5;
        color: rgba(252, 248, 248, 0.90);
        margin: 0;
        display: -webkit-box;
        -webkit-line-clamp: 2;
        -webkit-box-orient: vertical;
        overflow: hidden;
        word-break: break-word;
    }

    .lv-snippet-text.is-placeholder {
        font-size: 0.84rem;
        color: #9e8780;
    }

    /* Bottom Circular Luxury Control Dock */
    .lv-dock {
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 24px;
        padding: 16px 20px 26px;
        border-top: 1px solid rgba(255, 255, 255, 0.05);
        background: linear-gradient(180deg, rgba(20, 15, 16, 0) 0%, rgba(13, 9, 10, 0.72) 100%);
        transition: padding 0.24s ease, gap 0.24s ease;
    }

    .lv-dock-slot {
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 6px;
        min-width: 68px;
    }

    .lv-dock-lbl {
        font-size: 0.70rem;
        font-weight: 600;
        color: #a68f88;
        letter-spacing: 0.02em;
    }

    .lv-dock-circle {
        width: 56px;
        height: 56px;
        border-radius: 50%;
        border: 1px solid rgba(221, 162, 158, 0.24);
        background: rgba(255, 255, 255, 0.045);
        color: #FCF8F8;
        font-size: 1.28rem;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        text-decoration: none;
        cursor: pointer;
        transition: transform 0.16s ease, border-color 0.16s ease, background 0.16s ease, color 0.16s ease, opacity 0.16s ease, width 0.22s ease, height 0.22s ease;
    }

    .lv-dock-circle:hover:not(:disabled) {
        transform: translateY(-2px);
        border-color: rgba(242, 196, 190, 0.55);
        background: rgba(221, 162, 158, 0.14);
        color: #FCF8F8;
    }

    .lv-dock-circle:disabled {
        opacity: 0.36;
        cursor: not-allowed;
    }

    .lv-dock-circle.is-muted {
        background: rgba(245, 158, 11, 0.18);
        border-color: rgba(251, 191, 36, 0.52);
        color: #fcd882;
    }

    .lv-dock-circle.is-active {
        background: rgba(221, 162, 158, 0.22);
        border-color: rgba(242, 196, 190, 0.72);
        color: #FCF8F8;
        box-shadow: 0 0 0 3px rgba(221, 162, 158, 0.16);
    }

    .lv-dock-start {
        height: 60px;
        padding: 0 32px;
        border-radius: 999px;
        border: none;
        background: linear-gradient(135deg, #F2C4BE 0%, #DDA29E 55%, #c98680 100%);
        color: #191013;
        font-size: 0.94rem;
        font-weight: 700;
        letter-spacing: 0.01em;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 9px;
        cursor: pointer;
        box-shadow: 0 10px 30px rgba(221, 162, 158, 0.30);
        transition: transform 0.16s ease, filter 0.16s ease, box-shadow 0.16s ease, opacity 0.16s ease, height 0.22s ease, padding 0.22s ease;
    }

    .lv-dock-start:hover:not(:disabled) {
        transform: translateY(-2px);
        filter: brightness(1.05);
        box-shadow: 0 14px 36px rgba(221, 162, 158, 0.42);
    }

    .lv-dock-start:disabled {
        opacity: 0.42;
        cursor: not-allowed;
        box-shadow: none;
    }

    .lv-dock-end {
        width: 64px;
        height: 64px;
        border-radius: 50%;
        border: 1px solid rgba(253, 164, 175, 0.42);
        background: linear-gradient(135deg, #ee7471 0%, #d44d56 100%);
        color: #FCF8F8;
        font-size: 1.52rem;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        box-shadow: 0 12px 32px rgba(212, 77, 86, 0.42);
        transition: transform 0.16s ease, filter 0.16s ease, box-shadow 0.16s ease, width 0.22s ease, height 0.22s ease;
    }

    .lv-dock-end:hover:not(:disabled) {
        transform: translateY(-2px) scale(1.03);
        filter: brightness(1.07);
        box-shadow: 0 16px 38px rgba(212, 77, 86, 0.55);
    }

    .lv-dock-end:disabled {
        opacity: 0.38;
        cursor: not-allowed;
        box-shadow: none;
    }

    /* Larger Desktop Orb (340px-400px) & Stage Scaling (lg / xl) */
    @media (min-width: 1024px) {
        .lv-hero-card {
            min-height: 670px;
        }
        .lv-orb-stage .laleen-orb-host.is-lg.has-waves {
            width: min(100%, 860px);
            height: 350px;
        }
        .lv-status-label {
            font-size: 1.44rem;
        }
        .lv-wave-canvas {
            width: 360px;
            height: 50px;
        }
        .lv-snippet-text {
            font-size: 0.98rem;
        }
        .lv-dock {
            gap: 32px;
            padding: 18px 24px 28px;
        }
        .lv-dock-circle {
            width: 60px;
            height: 60px;
            font-size: 1.38rem;
        }
        .lv-dock-start {
            height: 64px;
            padding: 0 36px;
            font-size: 0.98rem;
        }
        .lv-dock-end {
            width: 70px;
            height: 70px;
            font-size: 1.62rem;
        }
    }

    @media (min-width: 1280px) {
        .lv-hero-card {
            min-height: 710px;
        }
        .lv-orb-stage .laleen-orb-host.is-lg.has-waves {
            width: min(100%, 980px);
            height: 390px;
        }
    }

    /* Compact Live Voice Stage when Inline Assistant Chat is Toggled Open */
    .ea-voice-wrap.is-chat-open .lv-hero-card {
        min-height: 0;
    }

    .ea-voice-wrap.is-chat-open .lv-stage-center {
        padding: 4px 16px 8px;
        gap: 6px;
    }

    .ea-voice-wrap.is-chat-open .lv-orb-stage .laleen-orb-host.is-lg.has-waves {
        width: min(100%, 480px);
        height: 156px;
    }

    .ea-voice-wrap.is-chat-open .lv-status-label {
        font-size: 1.02rem;
        min-height: 22px;
    }

    .ea-voice-wrap.is-chat-open .lv-wave-canvas {
        width: min(100%, 220px);
        height: 28px;
    }

    .ea-voice-wrap.is-chat-open .lv-live-snippet {
        min-height: 26px;
        padding: 0 10px;
    }

    .ea-voice-wrap.is-chat-open .lv-dock {
        padding: 10px 16px 14px;
        gap: 20px;
    }

    .ea-voice-wrap.is-chat-open .lv-dock-circle {
        width: 48px;
        height: 48px;
        font-size: 1.18rem;
    }

    .ea-voice-wrap.is-chat-open .lv-dock-start {
        height: 48px;
        padding: 0 24px;
        font-size: 0.86rem;
    }

    .ea-voice-wrap.is-chat-open .lv-dock-end {
        width: 52px;
        height: 52px;
        font-size: 1.32rem;
    }

    /* Inline Assistant Chat Panel Directly Below Live Voice Stage */
    .lv-inline-chat-wrap {
        display: none;
        margin-bottom: 1.5rem;
    }

    .lv-inline-chat-wrap.is-open {
        display: block;
    }

    /* State visibility for center Call/End toggle */
    .ea-voice-wrap:not(.is-call-active) .lv-end-slot {
        display: none;
    }
    .ea-voice-wrap.is-call-active .lv-start-slot {
        display: none;
    }

    /* Collapsible Full Transcript & Text Barge-In Drawer */
    .lv-transcript-drawer {
        display: none;
        border-top: 1px solid rgba(221, 162, 158, 0.14);
        background: rgba(12, 8, 10, 0.72);
        padding: 16px 22px 18px;
    }

    .lv-transcript-drawer.is-open {
        display: block;
    }

    .lv-sr-heading {
        position: absolute;
        width: 1px;
        height: 1px;
        padding: 0;
        margin: -1px;
        overflow: hidden;
        clip: rect(0, 0, 0, 0);
        white-space: nowrap;
        border: 0;
    }

    /* Collapsible Recent Voice Sessions (Section-Level Default Collapsed + Card-Level Collapsible) */
    .lv-sessions-section-head {
        cursor: pointer;
        user-select: none;
        transition: background 0.15s ease;
    }

    .lv-sessions-section-head:hover {
        background: rgba(221, 162, 158, 0.035);
    }

    .lv-sessions-section:not(.is-section-open) .lv-sessions-section-head {
        border-bottom: none;
    }

    .lv-sessions-list-wrap {
        display: none;
    }

    .lv-sessions-section.is-section-open .lv-sessions-list-wrap {
        display: block;
    }

    .lv-sessions-section:not(.is-section-open) #eaVoiceToggleAllSessionsBtn {
        display: none !important;
    }

    .lv-section-chevron {
        font-size: 1rem;
        line-height: 1;
        transition: transform 0.2s ease;
    }

    .lv-sessions-section.is-section-open .lv-section-chevron {
        transform: rotate(180deg);
    }

    .lv-sessions-head-actions {
        display: flex;
        align-items: center;
        gap: 8px;
        flex-wrap: wrap;
        flex-shrink: 0;
    }

    .lv-session-card {
        border-bottom: 1px solid rgba(221, 162, 158, 0.14);
    }

    .lv-session-card:last-child {
        border-bottom: none;
    }

    .lv-session-header {
        width: 100%;
        border: none;
        background: transparent;
        color: inherit;
        text-align: left;
        padding: 15px 22px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        cursor: pointer;
        transition: background 0.15s ease;
    }

    .lv-session-header:hover {
        background: rgba(221, 162, 158, 0.045);
    }

    .lv-session-header-main {
        min-width: 0;
        flex: 1 1 auto;
        display: flex;
        flex-direction: column;
        gap: 6px;
    }

    .lv-session-pills {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 6px 8px;
    }

    .lv-session-chevron {
        flex-shrink: 0;
        width: 28px;
        height: 28px;
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.04);
        border: 1px solid rgba(221, 162, 158, 0.18);
        color: #c9b5ad;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 1.05rem;
        transition: transform 0.2s ease, color 0.15s ease, border-color 0.15s ease;
    }

    .lv-session-card.is-expanded .lv-session-chevron {
        transform: rotate(180deg);
        color: #F2C4BE;
        border-color: rgba(221, 162, 158, 0.45);
    }

    .lv-session-body {
        display: none;
        width: 100%;
        padding: 0 22px 18px;
        border-top: 1px solid rgba(255, 255, 255, 0.045);
    }

    .lv-session-card.is-expanded .lv-session-body {
        display: block;
    }

    .lv-session-body-inner {
        padding-top: 14px;
        width: 100%;
        min-width: 0;
    }

    .lv-session-actions {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
        margin: 12px 0;
        width: 100%;
    }

    .lv-session-actions form {
        margin: 0;
    }

    @media (max-width: 767.98px) {
        .lv-hero-card {
            min-height: calc(100dvh - 178px);
            border-radius: 16px;
        }
        .ea-voice-wrap.is-chat-open .lv-hero-card {
            min-height: 0;
        }
        .ea-voice-wrap.is-chat-open .lv-orb-stage .laleen-orb-host.is-lg.has-waves {
            height: 128px;
        }
        .lv-topbar {
            padding: 12px 14px 6px;
            gap: 8px;
        }
        .lv-badge {
            font-size: 0.69rem;
            padding: 4px 10px;
            max-width: 100%;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .lv-model-meta {
            display: none;
        }
        .lv-stage-center {
            padding: 4px 12px 8px;
            gap: 8px;
        }
        .lv-status-label {
            font-size: 1.04rem;
        }
        .lv-wave-canvas {
            width: min(100%, 240px);
            height: 36px;
        }
        .lv-snippet-text {
            font-size: 0.85rem;
        }
        .lv-dock {
            gap: 18px;
            padding: 14px 14px calc(20px + env(safe-area-inset-bottom, 0px));
        }
        .ea-voice-wrap.is-chat-open .lv-dock {
            padding: 10px 12px 14px;
            gap: 16px;
        }
        .lv-dock-slot {
            min-width: 60px;
        }
        .lv-dock-circle {
            width: 54px;
            height: 54px;
        }
        .lv-dock-start {
            height: 56px;
            padding: 0 24px;
            font-size: 0.88rem;
        }
        .lv-dock-end {
            width: 62px;
            height: 62px;
        }
        .lv-transcript-drawer {
            padding: 14px 14px 16px;
        }
        /* Mobile 100%-Width Recent Voice Sessions (Zero Squeezing) */
        .lv-session-header {
            padding: 13px 14px;
            align-items: flex-start;
        }
        .lv-session-body {
            padding: 0 14px 16px;
        }
        .lv-session-actions {
            flex-direction: column;
            align-items: stretch;
        }
        .lv-session-actions form,
        .lv-session-actions button {
            width: 100%;
            justify-content: center;
        }
    }
</style>

{{-- Phase 2A: Talk to Laleen EA (Live Voice — `gemini-live-1`) --}}
<div class="ea-voice-wrap {{ $autoOpenInlineChat ? 'is-chat-open' : '' }}"
     id="eaVoiceStudio"
     data-session-url="{{ route('ai-ea.voice.session') }}"
     data-tool-url="{{ route('ai-ea.voice.tool') }}"
     data-auto-open-chat="{{ $autoOpenInlineChat ? '1' : '0' }}"
     data-csrf="{{ csrf_token() }}"
     data-assistant-name="Laleen EA"
     data-caller-name="{{ $voiceCallerIdentity['name'] }}"
     data-caller-role="{{ $voiceCallerIdentity['role'] }}"
     data-caller-speaker="{{ $voiceCallerIdentity['speaker_label'] }}">

    @if (session('success'))
        <div class="ea-flash is-success mb-3">{{ session('success') }}</div>
    @endif
    @if (session('error'))
        <div class="ea-flash is-error mb-3">{{ session('error') }}</div>
    @endif

    {{-- CENTERED DARK-LUXURY LIVE VOICE STAGE --}}
    <section class="lv-hero-card mb-4" aria-label="Talk to Laleen EA (Live Voice)">
        <h2 class="lv-sr-heading">Talk to Laleen EA (Live Voice)</h2>

        {{-- Top Bar --}}
        <div class="lv-topbar">
            <div class="lv-topbar-left">
                <span class="lv-badge">
                    <span class="ea-voice-dot is-idle" id="eaVoiceStatusDot"></span>
                    <span>Laleen EA &middot; Live Voice &middot; Doha Time</span>
                </span>
                <span class="lv-model-meta">{{ $liveVoiceModel }} &middot; Voice: Laleen EA</span>
            </div>

            <div class="lv-topbar-right">
                <span class="lv-timer-pill ea-num" id="eaVoiceTimer">00:00</span>
                <button type="button"
                        class="lv-drawer-toggle"
                        id="eaVoiceTranscriptToggleBtn"
                        aria-expanded="false"
                        aria-controls="eaVoiceTranscriptDrawer"
                        title="Toggle full live transcript &amp; text barge-in">
                    <i class="bx bx-captions" aria-hidden="true"></i>
                    <span>Transcript</span>
                    <span class="lv-drawer-count ea-num" id="eaVoiceTranscriptCount"></span>
                </button>
            </div>
        </div>

        {{-- Center Stage: Audio-Reactive Laleen Orb + Status + Vertical Waveform + Live Snippet --}}
        <div class="lv-stage-center">
            <div class="lv-orb-stage">
                <x-laleen-orb
                    id="eaVoiceHeroOrb"
                    size="lg"
                    state="idle"
                    :show-waves="true"
                    label="Laleen EA Live Voice orb"
                />
            </div>

            <p class="lv-status-label" id="eaVoiceStatusText" aria-live="polite">
                {{ $liveVoiceConfigured ? 'Ready to talk with Laleen EA' : 'GEMINI_API_KEY missing' }}
            </p>

            <canvas id="eaVoiceWaveform"
                    class="lv-wave-canvas"
                    width="360"
                    height="50"
                    aria-label="Live audio waveform"></canvas>

            {{-- Live Tool Call Pills (e.g. "Checking Old Airport bookings...") --}}
            <div id="eaVoiceToolPills" class="ea-voice-tools-bar d-none" aria-live="polite"></div>

            {{-- Latest Live Transcript Snippet --}}
            <div class="lv-live-snippet" id="eaVoiceLiveSnippet" aria-live="polite">
                <span class="lv-snippet-who d-none" id="eaVoiceSnippetWho"></span>
                <p class="lv-snippet-text is-placeholder" id="eaVoiceSnippetText" dir="auto">
                    Tap <strong>Start Call</strong> for a live briefing with Laleen EA — interrupt naturally anytime.
                </p>
            </div>

            <audio id="eaVoiceRemoteAudio" autoplay playsinline class="d-none"></audio>
            <div id="eaVoiceErrorBox" class="ea-voice-error d-none" role="alert" style="max-width: 540px;"></div>
        </div>

        {{-- Bottom Luxury Control Dock --}}
        <div class="lv-dock" role="toolbar" aria-label="Voice call controls">
            <div class="lv-dock-slot">
                <button type="button"
                        id="eaVoiceMuteBtn"
                        class="lv-dock-circle"
                        disabled
                        title="Mute or unmute microphone"
                        aria-label="Mute microphone">
                    <i class="bx bx-microphone" aria-hidden="true"></i>
                </button>
                <span class="lv-dock-lbl" id="eaVoiceMuteLabel">Mute</span>
            </div>

            <div class="lv-dock-slot lv-start-slot">
                <button type="button"
                        id="eaVoiceStartBtn"
                        class="lv-dock-start"
                        {{ $liveVoiceConfigured ? '' : 'disabled' }}>
                    <i class="bx bx-phone-call" aria-hidden="true"></i>
                    <span>Start Call</span>
                </button>
                <span class="lv-dock-lbl">Live Call</span>
            </div>

            <div class="lv-dock-slot lv-end-slot">
                <button type="button"
                        id="eaVoiceEndBtn"
                        class="lv-dock-end"
                        disabled
                        title="End Call"
                        aria-label="End Call">
                    <i class="bx bx-phone-off" aria-hidden="true"></i>
                </button>
                <span class="lv-dock-lbl">End Call</span>
            </div>

            <div class="lv-dock-slot">
                <button type="button"
                        id="eaVoiceKeyboardBtn"
                        class="lv-dock-circle {{ $autoOpenInlineChat ? 'is-active' : '' }}"
                        aria-expanded="{{ $autoOpenInlineChat ? 'true' : 'false' }}"
                        aria-controls="eaVoiceInlineChatWrap"
                        title="Toggle inline Assistant Chat below Live Voice"
                        aria-label="Toggle inline Assistant Chat">
                    <svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <rect x="2" y="5" width="20" height="14" rx="3"></rect>
                        <path d="M6 9h.01M10 9h.01M14 9h.01M18 9h.01M6 13h.01M10 13h.01M14 13h.01M18 13h.01M8 16h8"></path>
                    </svg>
                </button>
                <span class="lv-dock-lbl" id="eaVoiceKeyboardLabel">{{ $autoOpenInlineChat ? 'Hide Chat' : 'Chat' }}</span>
            </div>
        </div>

        {{-- Collapsible Full Transcript & Mid-Call Text Barge-In Drawer --}}
        <div class="lv-transcript-drawer" id="eaVoiceTranscriptDrawer">
            <div class="ea-voice-transcript-head">
                <span class="ea-p2-eyebrow">Live Transcript</span>
                <span class="ea-voice-hint">Mid-call live transcription &amp; instant barge-in</span>
            </div>

            <div class="ea-voice-transcript-body" id="eaVoiceTranscript" aria-live="polite">
                <div class="ea-voice-transcript-empty" id="eaVoiceTranscriptEmpty">
                    Start a call to view the live English &amp; Urdu transcript with <strong>Laleen EA</strong>.
                </div>
            </div>

            <form id="eaVoiceBargeForm" class="ea-voice-barge-form">
                <input type="text"
                       id="eaVoiceBargeInput"
                       class="form-control ea-p2-input"
                       placeholder="Optional text barge-in: type to interrupt Laleen EA mid-sentence..."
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

    {{-- INLINE ASSISTANT CHAT PANEL (TOGGLED BY DOCK "CHAT" BUTTON — SHARES PERSISTENT THREADS & VISION) --}}
    <section class="lv-inline-chat-wrap {{ $autoOpenInlineChat ? 'is-open' : '' }}" id="eaVoiceInlineChatWrap" aria-label="Inline Assistant Chat">
        @include('command-center._assistant-chat-panel', ['inlineInVoice' => true])
    </section>

    {{-- RECENT SAVED VOICE SESSIONS (`ai_ea_voice_sessions`) — SECTION DEFAULT COLLAPSED + INDIVIDUAL CARDS COLLAPSIBLE --}}
    <section class="ea-p2-surface lv-sessions-section" id="eaVoiceSessionsSection" aria-label="Recent Live Voice Sessions">
        <div class="ea-p2-head lv-sessions-section-head" id="eaVoiceSessionsSectionHead" role="button" tabindex="0" aria-expanded="false" aria-controls="eaVoiceSessionsListWrap">
            <div>
                <h2 class="ea-p2-title mb-0">Recent Voice Sessions</h2>
                <p class="ea-p2-sub mt-1 mb-0">Auto-saved call summaries, transcripts, and action items.</p>
            </div>
            <div class="lv-sessions-head-actions">
                <span class="ea-p2-chip ea-num">{{ $voiceSessions->count() }} Saved</span>
                <button type="button"
                        class="lv-drawer-toggle"
                        id="eaVoiceToggleSessionsSectionBtn"
                        aria-expanded="false"
                        aria-controls="eaVoiceSessionsListWrap">
                    <span id="eaVoiceToggleSessionsSectionLabel">Show Sessions</span>
                    <i class="bx bx-chevron-down lv-section-chevron" aria-hidden="true"></i>
                </button>
                @if ($voiceSessions->isNotEmpty())
                    <button type="button"
                            class="lv-drawer-toggle"
                            id="eaVoiceToggleAllSessionsBtn"
                            data-expanded-all="0">
                        <i class="bx bx-chevrons-down" aria-hidden="true"></i>
                        <span>Expand All</span>
                    </button>
                @endif
            </div>
        </div>

        <div class="lv-sessions-list-wrap" id="eaVoiceSessionsListWrap">
        @forelse ($voiceSessions as $vs)
            @php
                $vsActions = is_array($vs->action_items_json) ? $vs->action_items_json : [];
                $vsTranscript = is_array($vs->transcript_json) ? $vs->transcript_json : [];
                $vsCaller = \App\Services\Ea\GeminiLiveVoiceService::resolveCallerIdentity($vs->user);
            @endphp
            <article class="lv-session-card" data-voice-session-card="{{ $vs->id }}">
                <button type="button"
                        class="lv-session-header js-lv-session-toggle"
                        aria-expanded="false"
                        aria-controls="lvSessionBody-{{ $vs->id }}">
                    <div class="lv-session-header-main">
                        <div class="ea-p2-row-title">Call #{{ $vs->id }} &middot; Laleen EA</div>
                        <div class="lv-session-pills">
                            @if ($vs->user)
                                <span class="ea-badge-soft m-0">{{ $vsCaller['speaker_label'] }}</span>
                            @endif
                            <span class="ea-p2-status is-{{ $vs->status }}">{{ strtoupper($vs->status) }}</span>
                            <span class="ea-p2-meta ea-num">{{ $vs->formattedDuration() }}</span>
                            <span class="ea-p2-meta">{{ optional($vs->started_at ?? $vs->created_at)->timezone('Asia/Qatar')->format('d M Y, g:i A') }} AST</span>
                            @if ($vs->sent_to_owner_at)
                                <span class="ea-p2-sent-pill">Sent to Owner DM</span>
                            @endif
                        </div>
                    </div>
                    <span class="lv-session-chevron" aria-hidden="true">
                        <i class="bx bx-chevron-down"></i>
                    </span>
                </button>

                <div class="lv-session-body" id="lvSessionBody-{{ $vs->id }}">
                    <div class="lv-session-body-inner">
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

                        <div class="lv-session-actions">
                            @if (! empty($vsActions))
                                <form action="{{ route('ai-ea.voice.create-ops', $vs) }}" method="POST">
                                    @csrf
                                    <button type="submit" class="ea-p2-btn-ghost ea-p2-btn-sm">
                                        <i class="bx bx-task"></i> Send to EA Inbox
                                    </button>
                                </form>
                            @endif
                            <form action="{{ route('ai-ea.voice.send-dm', $vs) }}" method="POST">
                                @csrf
                                <button type="submit" class="ea-p2-btn-primary ea-p2-btn-sm">
                                    <i class="bx bx-paper-plane"></i> Send Summary to Owner DM
                                </button>
                            </form>
                        </div>

                        @if (! empty($vsTranscript))
                            <details class="ea-p2-details">
                                <summary>View Full Transcript ({{ count($vsTranscript) }} {{ count($vsTranscript) === 1 ? 'turn' : 'turns' }})</summary>
                                <div class="ea-p2-transcript-dump">
                                    @foreach ($vsTranscript as $turn)
                                        @php
                                            $turnSpeaker = trim((string) ($turn['speaker'] ?? ''));
                                            if (
                                                $turnSpeaker === ''
                                                || $turnSpeaker === 'user'
                                                || $turnSpeaker === 'model'
                                                || preg_match('/^nika(?:\s*\(laleen\s*ea\))?$/i', $turnSpeaker) === 1
                                            ) {
                                                $turnSpeaker = (($turn['source'] ?? '') === 'model' || preg_match('/^nika/i', $turnSpeaker) === 1)
                                                    ? 'Laleen EA'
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
                </div>
            </article>
        @empty
            <div class="ea-p2-empty">
                No voice calls recorded yet. Start a live call above to generate your first executive voice brief.
            </div>
        @endforelse
        </div>
    </section>
</div>

<script defer src="{{ asset('js/ai-ea-voice.js') }}?v={{ @filemtime(public_path('js/ai-ea-voice.js')) ?: '5' }}"></script>
