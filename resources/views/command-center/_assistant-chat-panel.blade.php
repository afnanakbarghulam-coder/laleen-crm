@php
    $inlineInVoice = (bool) ($inlineInVoice ?? false);
@endphp

<div class="cc-shell {{ $inlineInVoice ? 'is-inline-voice' : '' }}" id="ccChatShell">
    {{-- Drag & Drop Screenshot Overlay --}}
    <div class="cc-drop-overlay" id="ccDropOverlay" aria-hidden="true">
        <i class="bx bx-image-add"></i>
        <div class="cc-drop-overlay-title">Drop screenshots or images</div>
        <div class="cc-drop-overlay-sub">JPG, PNG, or WEBP &middot; up to 4 images (max 10MB each)</div>
    </div>

    {{-- 1. Header --}}
    <div class="cc-header">
        <div class="cc-header-left">
            <div class="cc-header-orb-slot" id="ccHeaderOrbSlot" aria-hidden="true">
                <x-laleen-orb
                    id="ccHeaderCompactOrb"
                    size="sm"
                    state="idle"
                    :show-waves="false"
                    label="Laleen EA Assistant status orb"
                />
            </div>
            <span class="cc-status-pill" id="ccStatusPill">
                <span class="cc-status-dot {{ $aiConfigured ? 'online' : 'snapshot' }}"></span>
                <span>{{ $inlineInVoice ? 'Assistant Chat · Live CRM' : ($aiConfigured ? 'Ready · Live CRM' : 'Live CRM Summary') }}</span>
            </span>
            <span class="cc-thread-title-chip" id="ccActiveThreadTitle" title=""></span>
        </div>

        <div class="cc-header-actions">
            @if (! $inlineInVoice)
                <a href="{{ route('command-center.index', ['tab' => 'voice']) }}" class="ea-p2-btn-primary ea-p2-btn-sm">
                    <i class="bx bx-phone-call"></i>
                    <span>Talk to Laleen EA</span>
                </a>
            @endif
            <div class="cc-mode-switch" role="group" aria-label="Response depth">
                <button type="button" class="cc-mode-btn active" data-cc-mode="fast">Concise</button>
                <button type="button" class="cc-mode-btn" data-cc-mode="deep">Deep Analysis</button>
            </div>

            <div class="cc-history-wrap" id="ccHistoryWrap">
                <button type="button"
                        class="cc-clear-btn cc-history-btn"
                        id="ccHistoryToggleBtn"
                        aria-haspopup="true"
                        aria-expanded="false"
                        title="Browse and reopen previous chats">
                    <i class="bx bx-history" aria-hidden="true"></i>
                    <span>History</span>
                    <span class="cc-history-count ea-num" id="ccHistoryCount">{{ !empty($initialChatThreads) ? count($initialChatThreads) : '' }}</span>
                </button>
                <div class="cc-history-backdrop" id="ccHistoryBackdrop"></div>
                <div class="cc-history-popover" id="ccHistoryPopover" role="menu" aria-label="Chat history">
                    <div class="cc-history-head">
                        <span class="cc-history-head-title">Recent Chats</span>
                        <button type="button" class="cc-history-new-link" id="ccHistoryNewLink">
                            <i class="bx bx-plus" aria-hidden="true"></i>
                            <span>New Chat</span>
                        </button>
                    </div>
                    <div class="cc-history-list" id="ccHistoryList"></div>
                </div>
            </div>

            <button type="button" class="cc-clear-btn cc-copy-btn" id="ccCopyChatBtn" disabled title="Copy full conversation transcript">
                <i class="bx bx-copy" aria-hidden="true"></i>
                <span>Copy Chat</span>
            </button>
            <button type="button" class="cc-clear-btn" id="ccNewChatBtn" title="Save summary & start a fresh chat with cross-chat continuity">
                <i class="bx bx-plus" aria-hidden="true"></i>
                <span>New Chat</span>
            </button>
            @if ($inlineInVoice)
                <button type="button"
                        class="cc-clear-btn"
                        id="eaVoiceInlineChatCloseBtn"
                        title="Hide inline Assistant Chat"
                        aria-label="Hide inline Assistant Chat">
                    <i class="bx bx-x" aria-hidden="true"></i>
                </button>
            @endif
        </div>
    </div>

    {{-- 2. Message Thread & Empty State --}}
    <div class="cc-thread" id="ccMessageThread">
        <div class="cc-empty-state" id="ccEmptyState">
            @if (! $inlineInVoice)
                <x-laleen-orb
                    id="ccEmptyHeroOrb"
                    size="md"
                    state="idle"
                    :show-waves="true"
                    label="Laleen EA luminous welcome orb"
                />
            @endif
            <h2 class="cc-empty-heading">How can I help with salon operations today?</h2>
            <p class="cc-empty-sub">
                Ask anything across Old Airport and Wakrah—leads, branch bookings, pending ops actions, ad performance, or floor upsells.
            </p>
            @if (!$aiConfigured)
                <p class="cc-inline-credential-note" id="ccCredentialNote">
                    AI assistant key is not configured — instant live CRM summaries are active.
                </p>
            @endif
            <div class="cc-chips-row">
                <button type="button" class="cc-prompt-chip" data-prompt="Today's Leads Summary">Today's Leads Summary</button>
                <button type="button" class="cc-prompt-chip" data-prompt="Pending Ops Actions">Pending Ops Actions</button>
                <button type="button" class="cc-prompt-chip" data-prompt="Branch Bookings Overview">Branch Bookings Overview</button>
                <button type="button" class="cc-prompt-chip" data-prompt="Ad & Follow-Up Check">Ad &amp; Follow-Up Check</button>
            </div>
        </div>

        <div class="cc-typing" id="ccTypingIndicator" aria-live="polite" aria-label="AI Chief of Staff is replying">
            <span class="cc-typing-dot"></span>
            <span class="cc-typing-dot"></span>
            <span class="cc-typing-dot"></span>
        </div>
    </div>

    {{-- 3. Bottom Text & Image Input Bar --}}
    <div class="cc-composer">
        <div class="cc-upload-notice" id="ccUploadNotice" role="alert"></div>
        <div class="cc-attachment-tray" id="ccAttachmentTray" aria-label="Selected image previews"></div>
        <form id="ccChatForm" class="cc-composer-form">
            @csrf
            <input
                type="file"
                id="ccImageFileInput"
                accept="image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp"
                multiple
                hidden
            >
            <button
                type="button"
                id="ccAttachImageBtn"
                class="cc-attach-btn"
                title="Attach screenshots or images (Ctrl+V paste or drag &amp; drop supported)"
                aria-label="Attach images"
            >
                <i class="bx bx-image-add" aria-hidden="true"></i>
                <span class="cc-attach-badge ea-num" id="ccAttachBadge"></span>
            </button>
            <textarea
                id="ccPromptInput"
                class="cc-textarea"
                rows="1"
                placeholder="Ask AI Chief of Staff anything about leads, bookings, ops, or staff..."
                autocomplete="off"
            ></textarea>
            <button type="submit" id="ccSendBtn" class="cc-send-btn">Send</button>
        </form>
    </div>
</div>

{{-- Click-to-Expand Image Preview Lightbox --}}
<div class="cc-lightbox" id="ccImageLightbox" role="dialog" aria-modal="true" aria-label="Image preview">
    <img src="" alt="" class="cc-lightbox-img" id="ccLightboxImg">
    <div class="cc-lightbox-bar">
        <span id="ccLightboxCaption"></span>
        <a href="#" target="_blank" rel="noopener noreferrer" class="cc-lightbox-link" id="ccLightboxOpenLink">Open original ↗</a>
        <button type="button" class="cc-lightbox-close" id="ccLightboxCloseBtn">Close</button>
    </div>
</div>
