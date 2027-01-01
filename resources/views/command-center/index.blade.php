@extends('layouts.app')

@section('title', 'AI Chief of Staff — Laleen Ops')

@section('content')
<style>
    .cc-wrap {
        max-width: 1120px;
        margin: 0 auto;
        padding: 4px 0 40px;
        font-family: 'Poppins', sans-serif;
        color: #f8efe6;
    }

    .cc-top-bar {
        display: flex;
        align-items: flex-end;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 14px;
        margin-bottom: 16px;
    }

    .cc-page-title {
        font-family: 'Playfair Display', serif;
        font-size: 1.55rem;
        font-weight: 700;
        color: #f8efe6;
        margin: 0 0 3px;
        letter-spacing: -0.01em;
    }

    .cc-page-sub {
        font-size: 0.82rem;
        color: #b8a29a;
        margin: 0;
    }

    .cc-top-controls {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 10px;
    }

    .cc-tab-bar {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        padding: 4px;
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.04);
        border: 1px solid rgba(229, 184, 168, 0.16);
    }

    .cc-tab-pill {
        display: inline-flex;
        align-items: center;
        gap: 7px;
        padding: 6px 15px;
        border-radius: 999px;
        font-size: 0.8rem;
        font-weight: 600;
        color: #b8a29a;
        text-decoration: none;
        transition: all 0.16s ease;
    }

    .cc-tab-pill:hover {
        color: #f8efe6;
    }

    .cc-tab-pill.active {
        background: linear-gradient(135deg, #e5b8a8 0%, #d98f83 100%);
        color: #191013;
        font-weight: 700;
    }

    .cc-shell {
        position: relative;
        min-height: calc(100vh - 210px);
        max-height: calc(100vh - 180px);
        display: flex;
        flex-direction: column;
        background: linear-gradient(180deg, rgba(34, 22, 27, 0.92) 0%, rgba(21, 14, 18, 0.96) 100%);
        border: 1px solid rgba(229, 184, 168, 0.14);
        border-radius: 16px;
        box-shadow: 0 20px 50px rgba(0, 0, 0, 0.42);
        overflow: hidden;
    }

    .cc-shell.is-inline-voice {
        min-height: 440px;
        max-height: 62vh;
        border-radius: 18px;
        border-color: rgba(221, 162, 158, 0.22);
    }

    /* 1. Compact Header */
    .cc-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        padding: 16px 22px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        flex-wrap: wrap;
    }

    .cc-header-left {
        display: flex;
        align-items: center;
        gap: 10px;
        flex-wrap: wrap;
        min-width: 0;
    }

    .cc-header-orb-slot {
        display: none;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
    }

    .cc-header-orb-slot.is-visible {
        display: inline-flex;
    }

    .cc-title {
        font-family: 'Playfair Display', serif;
        font-size: 20px;
        font-weight: 700;
        color: #f8efe6;
        margin: 0;
        letter-spacing: 0.02em;
    }

    .cc-status-pill {
        display: inline-flex;
        align-items: center;
        gap: 7px;
        font-size: 11.5px;
        font-weight: 500;
        color: #b8a29a;
        padding: 3px 10px;
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.03);
    }

    .cc-status-dot {
        width: 7px;
        height: 7px;
        border-radius: 50%;
        flex-shrink: 0;
    }

    .cc-status-dot.online {
        background: #6ee7b7;
        box-shadow: 0 0 8px rgba(110, 231, 183, 0.55);
    }

    .cc-status-dot.snapshot {
        background: #d4a373;
        box-shadow: 0 0 8px rgba(212, 163, 115, 0.45);
    }

    .cc-header-actions {
        display: flex;
        align-items: center;
        gap: 10px;
    }

    .cc-clear-btn {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        border: 1px solid rgba(229, 184, 168, 0.18);
        background: transparent;
        color: #b8a29a;
        font-size: 12px;
        font-weight: 500;
        padding: 5px 13px;
        border-radius: 999px;
        cursor: pointer;
        transition: color 0.16s ease, border-color 0.16s ease, background 0.16s ease, opacity 0.16s ease;
    }

    .cc-clear-btn:hover:not(:disabled) {
        color: #f8efe6;
        border-color: rgba(229, 184, 168, 0.38);
        background: rgba(229, 184, 168, 0.08);
    }

    .cc-clear-btn:disabled {
        opacity: 0.4;
        cursor: not-allowed;
        pointer-events: none;
    }

    .cc-copy-btn i {
        font-size: 13.5px;
        line-height: 1;
    }

    .cc-copy-btn.is-copied,
    .cc-copy-btn.is-copied:hover {
        color: #6ee7b7;
        border-color: rgba(110, 231, 183, 0.42);
        background: rgba(110, 231, 183, 0.10);
    }

    /* Active Thread Title Chip & History Dropdown */
    .cc-thread-title-chip {
        display: none;
        align-items: center;
        gap: 6px;
        max-width: 260px;
        font-size: 12px;
        font-weight: 500;
        color: #e6d7cf;
        padding: 3px 10px;
        border-radius: 999px;
        background: rgba(229, 184, 168, 0.08);
        border: 1px solid rgba(229, 184, 168, 0.16);
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }

    .cc-thread-title-chip.is-visible {
        display: inline-flex;
    }

    .cc-history-wrap {
        position: relative;
        display: inline-flex;
        align-items: center;
    }

    .cc-history-btn.is-open {
        color: #f8efe6;
        border-color: rgba(229, 184, 168, 0.46);
        background: rgba(229, 184, 168, 0.12);
    }

    .cc-history-count {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 17px;
        height: 17px;
        padding: 0 5px;
        border-radius: 999px;
        font-size: 10.5px;
        font-weight: 700;
        background: rgba(229, 184, 168, 0.16);
        color: #e5b8a8;
    }

    .cc-history-count:empty {
        display: none;
    }

    .cc-history-backdrop {
        display: none;
    }

    .cc-history-popover {
        display: none;
        position: absolute;
        top: calc(100% + 8px);
        right: 0;
        width: 332px;
        max-height: min(390px, calc(100vh - 280px));
        flex-direction: column;
        background: #171013;
        border: 1px solid rgba(229, 184, 168, 0.24);
        border-radius: 14px;
        box-shadow: 0 22px 54px rgba(0, 0, 0, 0.65);
        z-index: 45;
        overflow: hidden;
    }

    .cc-history-popover.is-open {
        display: flex;
    }

    .cc-history-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        padding: 11px 14px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
    }

    .cc-history-head-title {
        font-size: 11.5px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.07em;
        color: #c9b5ad;
    }

    .cc-history-new-link {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        border: none;
        background: transparent;
        color: #e5b8a8;
        font-size: 11.5px;
        font-weight: 600;
        padding: 2px 6px;
        border-radius: 999px;
        cursor: pointer;
    }

    .cc-history-new-link:hover {
        background: rgba(229, 184, 168, 0.12);
        color: #f8efe6;
    }

    .cc-history-list {
        flex: 1 1 auto;
        overflow-y: auto;
        padding: 6px;
        display: flex;
        flex-direction: column;
        gap: 2px;
    }

    .cc-history-empty {
        padding: 24px 14px;
        text-align: center;
        font-size: 12.5px;
        color: #8f7b74;
    }

    .cc-history-item {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        padding: 8px 10px;
        border-radius: 10px;
        border: 1px solid transparent;
        cursor: pointer;
        transition: background 0.14s ease, border-color 0.14s ease;
    }

    .cc-history-item:hover {
        background: rgba(255, 255, 255, 0.045);
    }

    .cc-history-item.is-active {
        background: rgba(229, 184, 168, 0.11);
        border-color: rgba(229, 184, 168, 0.28);
    }

    .cc-history-item-main {
        min-width: 0;
        flex: 1 1 auto;
        display: flex;
        flex-direction: column;
        gap: 2px;
    }

    .cc-history-item-title {
        font-size: 12.5px;
        font-weight: 600;
        color: #f8efe6;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }

    .cc-history-item-meta {
        font-size: 11px;
        color: #9b857e;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }

    .cc-history-del-btn {
        flex-shrink: 0;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 26px;
        height: 26px;
        padding: 0 6px;
        border: 1px solid transparent;
        border-radius: 8px;
        background: transparent;
        color: #8f7b74;
        font-size: 13.5px;
        cursor: pointer;
        opacity: 0.6;
        transition: all 0.14s ease;
    }

    .cc-history-item:hover .cc-history-del-btn,
    .cc-history-del-btn:focus-visible,
    .cc-history-del-btn.is-armed {
        opacity: 1;
    }

    .cc-history-del-btn:hover {
        color: #fda4af;
        background: rgba(244, 63, 94, 0.12);
        border-color: rgba(244, 63, 94, 0.30);
    }

    .cc-history-del-btn.is-armed {
        color: #fda4af;
        background: rgba(244, 63, 94, 0.18);
        border-color: rgba(244, 63, 94, 0.45);
        font-size: 10.5px;
        font-weight: 700;
        padding: 0 8px;
    }

    /* 2. Scrollable Message Thread & Empty State */
    .cc-thread {
        flex: 1;
        overflow-y: auto;
        padding: 24px 22px;
        display: flex;
        flex-direction: column;
        gap: 16px;
        scroll-behavior: smooth;
    }

    .cc-empty-state {
        margin: auto 0;
        text-align: center;
        padding: 28px 16px;
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 16px;
    }

    .cc-empty-heading {
        font-family: 'Playfair Display', serif;
        font-size: 21px;
        font-weight: 600;
        color: #f8efe6;
        margin: 0;
    }

    .cc-empty-sub {
        font-size: 13px;
        color: #b8a29a;
        max-width: 500px;
        line-height: 1.55;
        margin: 0;
    }

    .cc-inline-credential-note {
        font-size: 12px;
        color: #d4a373;
        margin: 0;
    }

    .cc-chips-row {
        display: flex;
        flex-wrap: wrap;
        justify-content: center;
        gap: 9px;
        max-width: 680px;
        margin-top: 4px;
    }

    .cc-prompt-chip {
        border: 1px solid rgba(229, 184, 168, 0.20);
        background: rgba(229, 184, 168, 0.06);
        color: #f8efe6;
        font-size: 12.5px;
        font-weight: 500;
        padding: 8px 15px;
        border-radius: 999px;
        cursor: pointer;
        transition: background 0.16s ease, border-color 0.16s ease, transform 0.16s ease;
    }

    .cc-prompt-chip:hover {
        background: rgba(229, 184, 168, 0.15);
        border-color: rgba(229, 184, 168, 0.42);
        transform: translateY(-1px);
    }

    /* Message Rows & Bubbles */
    .cc-msg-row {
        display: flex;
        flex-direction: column;
        max-width: 82%;
        gap: 4px;
    }

    .cc-msg-row.user {
        align-self: flex-end;
        align-items: flex-end;
    }

    .cc-msg-row.assistant {
        align-self: flex-start;
        align-items: flex-start;
    }

    .cc-bubble {
        padding: 12px 16px;
        border-radius: 14px;
        font-size: 13.5px;
        line-height: 1.62;
        word-break: break-word;
    }

    .cc-msg-row.user .cc-bubble {
        background: linear-gradient(135deg, rgba(217, 143, 131, 0.24), rgba(212, 163, 115, 0.18));
        border: 1px solid rgba(229, 184, 168, 0.28);
        color: #f8efe6;
        border-bottom-right-radius: 4px;
    }

    .cc-msg-row.assistant .cc-bubble {
        background: rgba(255, 255, 255, 0.035);
        border: 1px solid rgba(255, 255, 255, 0.07);
        color: #f8efe6;
        border-bottom-left-radius: 4px;
    }

    .cc-msg-row.user.is-failed .cc-bubble {
        border-color: rgba(244, 63, 94, 0.42);
        opacity: 0.85;
    }

    .cc-msg-row.assistant.is-error .cc-bubble {
        background: rgba(244, 63, 94, 0.08);
        border-color: rgba(244, 63, 94, 0.28);
    }

    .cc-retry-bar {
        display: flex;
        align-items: center;
        gap: 10px;
        margin-top: 10px;
        padding-top: 8px;
        border-top: 1px solid rgba(244, 63, 94, 0.18);
    }

    .cc-retry-btn {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 5px 12px;
        border-radius: 999px;
        border: 1px solid rgba(229, 184, 168, 0.36);
        background: rgba(229, 184, 168, 0.12);
        color: #f8efe6;
        font-size: 12px;
        font-weight: 600;
        cursor: pointer;
        transition: background 0.16s ease, border-color 0.16s ease;
    }

    .cc-retry-btn:hover:not(:disabled) {
        background: rgba(229, 184, 168, 0.22);
        border-color: rgba(229, 184, 168, 0.56);
    }

    .cc-retry-btn:disabled {
        opacity: 0.45;
        cursor: not-allowed;
    }

    .cc-retry-hint {
        font-size: 11.5px;
        color: #b8a29a;
    }

    .cc-error-diag {
        margin-top: 6px;
        font-size: 11px;
        font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
        color: #a89088;
        opacity: 0.85;
        word-break: break-word;
    }

    .cc-bubble p {
        margin: 0 0 8px;
    }

    .cc-bubble p:last-child {
        margin-bottom: 0;
    }

    .cc-bubble ul,
    .cc-bubble ol {
        margin: 6px 0 8px;
        padding-left: 18px;
    }

    .cc-bubble ul:last-child,
    .cc-bubble ol:last-child {
        margin-bottom: 0;
    }

    .cc-bubble li {
        margin-bottom: 4px;
    }

    .cc-bubble strong {
        color: #e5b8a8;
        font-weight: 600;
    }

    .cc-bubble blockquote {
        margin: 8px 0 0;
        padding-left: 11px;
        border-left: 2px solid rgba(229, 184, 168, 0.45);
        color: #e6d7cf;
        font-size: 13px;
    }

    .cc-msg-meta {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        font-size: 11px;
        color: #8f7b74;
        padding: 0 4px;
    }

    .cc-msg-copy-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        border: none;
        background: transparent;
        color: #8f7b74;
        padding: 2px 4px;
        border-radius: 6px;
        cursor: pointer;
        font-size: 13px;
        line-height: 1;
        opacity: 0;
        transition: opacity 0.15s ease, color 0.15s ease, background 0.15s ease;
    }

    .cc-msg-row:hover .cc-msg-copy-btn,
    .cc-msg-row:focus-within .cc-msg-copy-btn,
    .cc-msg-copy-btn:focus-visible,
    .cc-msg-copy-btn.is-copied {
        opacity: 1;
    }

    .cc-msg-copy-btn:hover {
        color: #f8efe6;
        background: rgba(229, 184, 168, 0.10);
    }

    .cc-msg-copy-btn.is-copied {
        color: #6ee7b7;
    }

    @media (hover: none) {
        .cc-msg-copy-btn {
            opacity: 0.55;
        }
    }

    .cc-wa-inline {
        display: inline-flex;
        align-items: center;
        gap: 10px;
        margin-top: 6px;
        font-size: 12px;
    }

    .cc-wa-link {
        color: #6ee7b7 !important;
        font-weight: 600;
        text-decoration: none !important;
    }

    .cc-wa-link:hover {
        text-decoration: underline !important;
    }

    .cc-wa-copy {
        border: none;
        background: transparent;
        color: #b8a29a;
        font-size: 11.5px;
        padding: 0;
        cursor: pointer;
    }

    .cc-wa-copy:hover {
        color: #f8efe6;
    }

    /* Typing Indicator */
    .cc-typing {
        display: none;
        align-self: flex-start;
        align-items: center;
        gap: 6px;
        padding: 10px 14px;
        border-radius: 14px;
        background: rgba(255, 255, 255, 0.035);
        border: 1px solid rgba(255, 255, 255, 0.07);
    }

    .cc-typing.visible {
        display: inline-flex;
    }

    .cc-typing-dot {
        width: 6px;
        height: 6px;
        border-radius: 50%;
        background: #e5b8a8;
        opacity: 0.4;
        animation: ccPulse 1.2s infinite ease-in-out;
    }

    .cc-typing-dot:nth-child(2) {
        animation-delay: 0.2s;
    }

    .cc-typing-dot:nth-child(3) {
        animation-delay: 0.4s;
    }

    @keyframes ccPulse {
        0%, 80%, 100% { opacity: 0.3; transform: translateY(0); }
        40% { opacity: 1; transform: translateY(-2px); }
    }

    /* 3. Bottom Input Bar & Image Attachments */
    .cc-composer {
        padding: 12px 20px 16px;
        border-top: 1px solid rgba(255, 255, 255, 0.06);
        background: rgba(16, 11, 14, 0.65);
    }

    .cc-upload-notice {
        display: none;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        margin-bottom: 8px;
        padding: 7px 12px;
        border-radius: 10px;
        font-size: 12px;
        color: #fda4af;
        background: rgba(244, 63, 94, 0.12);
        border: 1px solid rgba(244, 63, 94, 0.30);
    }

    .cc-upload-notice.is-visible {
        display: flex;
    }

    .cc-attachment-tray {
        display: none;
        flex-wrap: wrap;
        align-items: center;
        gap: 10px;
        margin-bottom: 10px;
    }

    .cc-attachment-tray.has-items {
        display: flex;
    }

    .cc-att-thumb {
        position: relative;
        width: 66px;
        height: 66px;
        border-radius: 10px;
        overflow: hidden;
        border: 1px solid rgba(229, 184, 168, 0.30);
        background: rgba(255, 255, 255, 0.04);
        flex-shrink: 0;
    }

    .cc-att-thumb img {
        width: 100%;
        height: 100%;
        object-fit: cover;
        display: block;
    }

    .cc-att-remove {
        position: absolute;
        top: 3px;
        right: 3px;
        width: 20px;
        height: 20px;
        border: none;
        border-radius: 999px;
        background: rgba(16, 10, 12, 0.86);
        color: #f8efe6;
        font-size: 13px;
        line-height: 1;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        transition: background 0.14s ease, color 0.14s ease;
    }

    .cc-att-remove:hover {
        background: rgba(244, 63, 94, 0.9);
        color: #ffffff;
    }

    .cc-composer-form {
        display: flex;
        align-items: flex-end;
        gap: 10px;
    }

    .cc-attach-btn {
        position: relative;
        width: 42px;
        height: 42px;
        border-radius: 12px;
        border: 1px solid rgba(229, 184, 168, 0.22);
        background: rgba(255, 255, 255, 0.035);
        color: #d7c3bc;
        font-size: 19px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        flex-shrink: 0;
        transition: border-color 0.15s ease, color 0.15s ease, background 0.15s ease;
    }

    .cc-attach-btn:hover:not(:disabled) {
        border-color: rgba(229, 184, 168, 0.50);
        background: rgba(229, 184, 168, 0.10);
        color: #f8efe6;
    }

    .cc-attach-btn:disabled {
        opacity: 0.45;
        cursor: not-allowed;
    }

    .cc-attach-badge {
        display: none;
        position: absolute;
        top: -5px;
        right: -5px;
        min-width: 17px;
        height: 17px;
        padding: 0 4px;
        border-radius: 999px;
        font-size: 10px;
        font-weight: 700;
        background: linear-gradient(135deg, #e5b8a8 0%, #d98f83 100%);
        color: #191013;
        align-items: center;
        justify-content: center;
    }

    .cc-attach-badge.is-visible {
        display: inline-flex;
    }

    .cc-msg-attachments {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        margin-bottom: 8px;
    }

    .cc-msg-attachments.is-only {
        margin-bottom: 0;
    }

    .cc-msg-att-btn {
        padding: 0;
        border: 1px solid rgba(229, 184, 168, 0.30);
        border-radius: 10px;
        background: rgba(12, 8, 10, 0.45);
        overflow: hidden;
        cursor: zoom-in;
        display: block;
        max-width: 210px;
        transition: transform 0.14s ease, border-color 0.14s ease;
    }

    .cc-msg-att-btn:hover {
        transform: translateY(-1px);
        border-color: rgba(229, 184, 168, 0.62);
    }

    .cc-msg-att-btn img {
        display: block;
        max-width: 210px;
        max-height: 175px;
        width: auto;
        height: auto;
        object-fit: cover;
    }

    /* Drag & Drop Overlay */
    .cc-drop-overlay {
        display: none;
        position: absolute;
        inset: 10px;
        z-index: 60;
        border-radius: 14px;
        border: 2px dashed rgba(229, 184, 168, 0.65);
        background: rgba(18, 11, 14, 0.88);
        backdrop-filter: blur(4px);
        align-items: center;
        justify-content: center;
        flex-direction: column;
        gap: 8px;
        text-align: center;
        padding: 20px;
        pointer-events: none;
    }

    .cc-drop-overlay.is-active {
        display: flex;
    }

    .cc-drop-overlay i {
        font-size: 36px;
        color: #e5b8a8;
    }

    .cc-drop-overlay-title {
        font-family: 'Playfair Display', serif;
        font-size: 18px;
        font-weight: 700;
        color: #f8efe6;
    }

    .cc-drop-overlay-sub {
        font-size: 12.5px;
        color: #b8a29a;
    }

    /* Click-to-Expand Image Lightbox */
    .cc-lightbox {
        display: none;
        position: fixed;
        inset: 0;
        z-index: 2000;
        background: rgba(10, 6, 8, 0.90);
        backdrop-filter: blur(6px);
        padding: 24px;
        align-items: center;
        justify-content: center;
        flex-direction: column;
        gap: 14px;
    }

    .cc-lightbox.is-open {
        display: flex;
    }

    .cc-lightbox-img {
        max-width: min(92vw, 1100px);
        max-height: 80vh;
        border-radius: 12px;
        border: 1px solid rgba(229, 184, 168, 0.28);
        box-shadow: 0 24px 64px rgba(0, 0, 0, 0.7);
        object-fit: contain;
    }

    .cc-lightbox-bar {
        display: flex;
        align-items: center;
        justify-content: center;
        flex-wrap: wrap;
        gap: 12px;
        font-size: 12.5px;
        color: #e6d7cf;
    }

    .cc-lightbox-link {
        color: #e5b8a8 !important;
        font-weight: 600;
        text-decoration: none !important;
    }

    .cc-lightbox-link:hover {
        text-decoration: underline !important;
    }

    .cc-lightbox-close {
        border: 1px solid rgba(229, 184, 168, 0.30);
        background: rgba(255, 255, 255, 0.06);
        color: #f8efe6;
        border-radius: 999px;
        padding: 5px 14px;
        font-size: 12px;
        font-weight: 600;
        cursor: pointer;
    }

    .cc-lightbox-close:hover {
        background: rgba(229, 184, 168, 0.16);
    }

    .cc-textarea {
        flex: 1;
        resize: none;
        min-height: 42px;
        max-height: 140px;
        padding: 10px 14px;
        border-radius: 12px;
        border: 1px solid rgba(229, 184, 168, 0.20);
        background: rgba(255, 255, 255, 0.035);
        color: #f8efe6;
        font-family: 'Poppins', sans-serif;
        font-size: 13.5px;
        line-height: 1.45;
        outline: none;
        transition: border-color 0.16s ease;
    }

    .cc-textarea:focus {
        border-color: rgba(229, 184, 168, 0.48);
    }

    .cc-textarea::placeholder {
        color: #8f7b74;
    }

    .cc-send-btn {
        height: 42px;
        padding: 0 20px;
        border: none;
        border-radius: 12px;
        background: linear-gradient(135deg, #d98f83, #d4a373);
        color: #1c1215;
        font-size: 13px;
        font-weight: 600;
        cursor: pointer;
        flex-shrink: 0;
        transition: opacity 0.16s ease;
    }

    .cc-send-btn:disabled {
        opacity: 0.5;
        cursor: not-allowed;
    }

    /* Phase 2 Shared Luxury Surfaces: Live Voice Studio & Google Meet Participant */
    .ea-num { font-variant-numeric: tabular-nums; }
    .ea-flash {
        padding: 11px 16px;
        border-radius: 12px;
        font-size: 0.83rem;
        font-weight: 500;
    }
    .ea-flash.is-success {
        background: rgba(16, 185, 129, 0.11);
        border: 1px solid rgba(52, 211, 153, 0.34);
        color: #6ee7b7;
    }
    .ea-flash.is-error {
        background: rgba(244, 63, 94, 0.11);
        border: 1px solid rgba(244, 63, 94, 0.36);
        color: #fda4af;
    }
    .ea-p2-surface {
        background: #161012;
        border: 1px solid rgba(221, 162, 158, 0.16);
        border-radius: 16px;
        overflow: hidden;
    }
    .ea-p2-head {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 12px;
        padding: 18px 22px;
        border-bottom: 1px solid rgba(221, 162, 158, 0.14);
    }
    .ea-p2-title {
        font-family: 'Playfair Display', serif;
        font-size: 1.15rem;
        font-weight: 700;
        color: #f8efe6;
    }
    .ea-p2-sub {
        font-size: 0.8rem;
        color: #a9938b;
        line-height: 1.5;
    }
    .ea-p2-eyebrow {
        font-size: 0.67rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.08em;
        color: #c9a79b;
    }
    .ea-p2-chip {
        display: inline-flex;
        align-items: center;
        padding: 3px 10px;
        border-radius: 999px;
        font-size: 0.72rem;
        font-weight: 600;
        background: rgba(221, 162, 158, 0.13);
        border: 1px solid rgba(221, 162, 158, 0.34);
        color: #f4ccc8;
    }
    .ea-p2-btn-primary {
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
        transition: filter 0.15s ease, transform 0.15s ease, opacity 0.15s ease;
    }
    .ea-p2-btn-primary:hover:not(:disabled) { filter: brightness(1.06); transform: translateY(-1px); color: #191013; }
    .ea-p2-btn-primary:disabled { opacity: 0.42; cursor: not-allowed; }
    .ea-p2-btn-ghost {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        background: rgba(255, 255, 255, 0.03);
        color: #e5d5ce;
        border: 1px solid rgba(221, 162, 158, 0.24);
        border-radius: 999px;
        padding: 8px 15px;
        font-size: 0.8rem;
        font-weight: 600;
        text-decoration: none;
        cursor: pointer;
        transition: border-color 0.15s ease, color 0.15s ease, background 0.15s ease;
    }
    .ea-p2-btn-ghost:hover:not(:disabled) { border-color: rgba(221, 162, 158, 0.48); color: #f8efe6; }
    .ea-p2-btn-ghost:disabled { opacity: 0.4; cursor: not-allowed; }
    .ea-p2-btn-ghost.is-muted {
        background: rgba(245, 158, 11, 0.14);
        border-color: rgba(251, 191, 36, 0.42);
        color: #fcd882;
    }
    .ea-p2-btn-danger {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        background: rgba(244, 63, 94, 0.12);
        color: #fda4af;
        border: 1px solid rgba(244, 63, 94, 0.38);
        border-radius: 999px;
        padding: 8px 16px;
        font-size: 0.8rem;
        font-weight: 600;
        cursor: pointer;
        transition: background 0.15s ease, opacity 0.15s ease;
    }
    .ea-p2-btn-danger:hover:not(:disabled) { background: rgba(244, 63, 94, 0.22); }
    .ea-p2-btn-danger:disabled { opacity: 0.38; cursor: not-allowed; }
    .ea-p2-btn-sm { padding: 6px 13px; font-size: 0.75rem; }
    .ea-p2-icon-danger {
        background: transparent;
        border: 1px solid rgba(255, 255, 255, 0.08);
        color: #9b857e;
        border-radius: 8px;
        padding: 5px 8px;
        cursor: pointer;
    }
    .ea-p2-icon-danger:hover { color: #fda4af; border-color: rgba(244, 63, 94, 0.38); }
    .ea-p2-label {
        display: block;
        font-size: 0.72rem;
        font-weight: 600;
        color: #c9b5ad;
        margin-bottom: 5px;
    }
    .ea-p2-input {
        background: rgba(255, 255, 255, 0.04) !important;
        border: 1px solid rgba(221, 162, 158, 0.22) !important;
        color: #f8efe6 !important;
        border-radius: 10px !important;
        font-size: 0.83rem !important;
    }
    .ea-p2-input::placeholder { color: #7d6861 !important; }
    .ea-p2-select option { background: #191014; color: #f8efe6; }
    .ea-p2-form-body { padding: 18px 22px 20px; }

    /* Live Voice Stage */
    .ea-voice-status-box {
        display: inline-flex;
        align-items: center;
        gap: 9px;
        padding: 6px 14px;
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.035);
        border: 1px solid rgba(255, 255, 255, 0.08);
    }
    .ea-voice-dot {
        width: 8px;
        height: 8px;
        border-radius: 50%;
        background: #9b857e;
        flex-shrink: 0;
    }
    .ea-voice-dot.is-live { background: #6ee7b7; box-shadow: 0 0 9px rgba(110, 231, 183, 0.7); }
    .ea-voice-dot.is-speaking { background: #34d399; box-shadow: 0 0 12px rgba(52, 211, 153, 0.85); }
    .ea-voice-dot.is-connecting,
    .ea-voice-dot.is-tool,
    .ea-voice-dot.is-saving { background: #fbbf24; box-shadow: 0 0 9px rgba(251, 191, 36, 0.65); }
    .ea-voice-dot.is-muted { background: #f59e0b; }
    .ea-voice-dot.is-error { background: #fb7185; box-shadow: 0 0 9px rgba(244, 63, 94, 0.6); }
    .ea-voice-status-lbl { font-size: 0.77rem; font-weight: 600; color: #e5d5ce; }
    .ea-voice-timer { font-size: 0.78rem; font-weight: 700; color: #e5b8a8; padding-left: 4px; border-left: 1px solid rgba(255, 255, 255, 0.1); }
    .ea-voice-stage {
        padding: 22px 22px 18px;
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 16px;
        border-bottom: 1px solid rgba(221, 162, 158, 0.14);
        background: radial-gradient(circle at top, rgba(221, 162, 158, 0.08), transparent 65%);
    }
    .ea-voice-canvas {
        width: 100%;
        max-width: 520px;
        height: 56px;
        display: block;
    }
    .ea-voice-controls {
        display: flex;
        align-items: center;
        justify-content: center;
        flex-wrap: wrap;
        gap: 10px;
    }
    .ea-voice-error {
        width: 100%;
        padding: 10px 14px;
        border-radius: 10px;
        background: rgba(244, 63, 94, 0.12);
        border: 1px solid rgba(244, 63, 94, 0.36);
        color: #fda4af;
        font-size: 0.79rem;
    }
    .ea-voice-tools-bar {
        display: flex;
        align-items: center;
        justify-content: center;
        flex-wrap: wrap;
        gap: 8px;
    }
    .ea-voice-tool-pill {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 4px 11px;
        border-radius: 999px;
        font-size: 0.73rem;
        font-weight: 600;
        background: rgba(221, 162, 158, 0.12);
        border: 1px solid rgba(221, 162, 158, 0.34);
        color: #f4ccc8;
    }
    .ea-voice-tool-pill.is-done {
        background: rgba(16, 185, 129, 0.12);
        border-color: rgba(52, 211, 153, 0.36);
        color: #6ee7b7;
    }
    .ea-voice-tool-pill.is-error {
        background: rgba(244, 63, 94, 0.12);
        border-color: rgba(244, 63, 94, 0.36);
        color: #fda4af;
    }
    .ea-voice-spin {
        width: 8px;
        height: 8px;
        border-radius: 50%;
        border: 2px solid rgba(244, 204, 200, 0.3);
        border-top-color: #f4ccc8;
        animation: eaSpin 0.8s linear infinite;
    }
    @keyframes eaSpin { to { transform: rotate(360deg); } }

    .ea-voice-transcript-zone { padding: 16px 22px 18px; }
    .ea-voice-transcript-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 8px;
        margin-bottom: 10px;
    }
    .ea-voice-hint { font-size: 0.72rem; color: #8c756d; }
    .ea-voice-transcript-body {
        min-height: 150px;
        max-height: 290px;
        overflow-y: auto;
        padding: 12px 14px;
        border-radius: 12px;
        background: rgba(10, 6, 8, 0.5);
        border: 1px solid rgba(255, 255, 255, 0.06);
        display: flex;
        flex-direction: column;
        gap: 10px;
    }
    .ea-voice-transcript-empty {
        margin: auto 0;
        text-align: center;
        font-size: 0.81rem;
        color: #9b857e;
        line-height: 1.55;
        padding: 16px;
    }
    .ea-vt-row {
        max-width: 86%;
        padding: 9px 13px;
        border-radius: 12px;
        font-size: 0.83rem;
        line-height: 1.5;
    }
    .ea-vt-row.is-user {
        align-self: flex-end;
        background: rgba(221, 162, 158, 0.14);
        border: 1px solid rgba(221, 162, 158, 0.28);
        color: #f8efe6;
    }
    .ea-vt-row.is-model {
        align-self: flex-start;
        background: rgba(255, 255, 255, 0.04);
        border: 1px solid rgba(255, 255, 255, 0.08);
        color: #f4e6de;
    }
    .ea-vt-who {
        font-size: 0.67rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.06em;
        color: #e5b8a8;
        margin-bottom: 3px;
    }
    .ea-vt-row.is-model .ea-vt-who { color: #6ee7b7; }
    .ea-voice-barge-form {
        display: flex;
        align-items: center;
        gap: 8px;
        margin-top: 12px;
    }
    .ea-voice-postcall {
        padding: 16px 22px 18px;
        border-top: 1px solid rgba(52, 211, 153, 0.25);
        background: rgba(16, 185, 129, 0.05);
    }

    /* Status Strip & List Rows (Voice History + Meetings) */
    .ea-p2-status-strip {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
    }
    .ea-p2-stat-item {
        padding: 14px 18px;
        border-right: 1px solid rgba(255, 255, 255, 0.06);
    }
    .ea-p2-stat-item:last-child { border-right: none; }
    .ea-p2-stat-val {
        display: flex;
        align-items: center;
        gap: 8px;
        margin-top: 4px;
        font-size: 0.84rem;
        font-weight: 600;
        color: #f8efe6;
        word-break: break-word;
    }
    .ea-p2-list-row {
        padding: 16px 22px;
        border-bottom: 1px solid rgba(221, 162, 158, 0.14);
    }
    .ea-p2-list-row:last-child { border-bottom: none; }
    .ea-p2-row-title { font-size: 0.92rem; font-weight: 700; color: #f8efe6; }
    .ea-p2-meta { font-size: 0.74rem; color: #9b857e; }
    .ea-p2-summary-copy { font-size: 0.83rem; line-height: 1.56; color: #e2d4cc; }
    .ea-p2-status {
        display: inline-flex;
        align-items: center;
        padding: 2px 9px;
        border-radius: 999px;
        font-size: 0.69rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.04em;
        background: rgba(255, 255, 255, 0.06);
        color: #cbb8b0;
    }
    .ea-p2-status.is-completed,
    .ea-p2-status.is-done {
        background: rgba(16, 185, 129, 0.14);
        border: 1px solid rgba(52, 211, 153, 0.38);
        color: #6ee7b7;
    }
    .ea-p2-status.is-in_call,
    .ea-p2-status.is-joining,
    .ea-p2-status.is-active {
        background: rgba(245, 158, 11, 0.14);
        border: 1px solid rgba(251, 191, 36, 0.40);
        color: #fcd882;
    }
    .ea-p2-status.is-failed {
        background: rgba(244, 63, 94, 0.14);
        border: 1px solid rgba(244, 63, 94, 0.40);
        color: #fda4af;
    }
    .ea-p2-sent-pill {
        display: inline-flex;
        padding: 2px 8px;
        border-radius: 999px;
        font-size: 0.68rem;
        font-weight: 600;
        background: rgba(56, 189, 248, 0.13);
        border: 1px solid rgba(56, 189, 248, 0.34);
        color: #b4e4fd;
    }
    .ea-p2-bot-code {
        font-size: 0.7rem;
        color: #c9a79b;
        background: rgba(255, 255, 255, 0.05);
        padding: 1px 6px;
        border-radius: 5px;
    }
    .ea-p2-action-list {
        padding-left: 18px;
        font-size: 0.8rem;
        color: #dfd2cc;
        display: flex;
        flex-direction: column;
        gap: 4px;
    }
    .ea-badge-soft {
        display: inline-flex;
        padding: 1px 7px;
        border-radius: 999px;
        font-size: 0.68rem;
        background: rgba(221, 162, 158, 0.12);
        color: #e5b8a8;
        margin-left: 4px;
    }
    .ea-badge-ops {
        display: inline-flex;
        padding: 1px 7px;
        border-radius: 999px;
        font-size: 0.68rem;
        font-weight: 700;
        background: rgba(16, 185, 129, 0.14);
        color: #6ee7b7;
        margin-left: 4px;
    }
    .ea-p2-details summary {
        font-size: 0.76rem;
        font-weight: 600;
        color: #e5b8a8;
        cursor: pointer;
    }
    .ea-p2-transcript-dump {
        margin-top: 8px;
        padding: 12px 14px;
        border-radius: 10px;
        background: rgba(10, 6, 8, 0.45);
        border: 1px solid rgba(255, 255, 255, 0.06);
        max-height: 460px;
        overflow-y: auto;
        font-size: 0.79rem;
        line-height: 1.5;
        color: #cbb8b0;
        display: flex;
        flex-direction: column;
        gap: 7px;
    }
    .ea-p2-inline-ok { font-size: 0.78rem; font-weight: 600; color: #6ee7b7; }
    .ea-p2-empty { padding: 34px 22px; text-align: center; font-size: 0.83rem; color: #9b857e; }
    .ea-muted-note { list-style: none; color: #9b857e; font-size: 0.78rem; }

    @media (max-width: 1023.98px) {
        .cc-top-bar {
            align-items: flex-start;
            gap: 10px;
            margin-bottom: 12px;
            min-width: 0;
            max-width: 100%;
        }
        .cc-page-title {
            font-size: 1.32rem;
        }
        .cc-page-sub {
            font-size: 0.76rem;
        }
        .cc-top-controls {
            width: 100%;
            max-width: 100%;
            min-width: 0;
            display: flex;
            flex-wrap: nowrap;
            align-items: center;
            overflow-x: auto;
            overflow-y: hidden;
            -webkit-overflow-scrolling: touch;
            touch-action: pan-x;
            scrollbar-width: none;
            gap: 6px;
            padding: 4px 1rem 4px 4px;
            border-radius: 14px;
            background: rgba(255, 255, 255, 0.03);
            border: 1px solid rgba(255, 255, 255, 0.08);
        }
        .cc-top-controls::-webkit-scrollbar {
            display: none;
        }
        .cc-tab-bar {
            display: inline-flex;
            flex-wrap: nowrap;
            flex: 0 0 auto;
            width: auto !important;
            max-width: none !important;
            background: transparent !important;
            border: none !important;
            padding: 0 !important;
            border-radius: 0 !important;
            overflow: visible !important;
        }
        .cc-tab-pill {
            min-height: 40px;
            padding: 7px 14px;
            white-space: nowrap;
            flex: 0 0 auto;
        }
        .em-trigger-btn {
            min-height: 40px;
            white-space: nowrap;
            flex: 0 0 auto;
        }
        .cc-thread {
            min-height: 0;
            overflow-y: auto;
            -webkit-overflow-scrolling: touch;
            touch-action: pan-y;
            overscroll-behavior-y: contain;
        }
    }

    @media (max-width: 767.98px) {
        .cc-wrap {
            padding: 0 0 18px;
        }
        .cc-shell {
            height: auto;
            min-height: calc(100dvh - 196px);
            max-height: none;
            overflow: visible;
            border-radius: 14px;
        }
        .cc-shell.is-inline-voice {
            min-height: 410px;
            max-height: none;
        }
        .cc-header {
            padding: 12px 14px;
            gap: 8px;
        }
        .cc-header-actions {
            width: 100%;
            flex-wrap: wrap;
            gap: 7px;
        }
        .cc-header-actions .ea-p2-btn-primary {
            white-space: nowrap;
            min-height: 38px;
            padding: 6px 13px;
        }
        .cc-clear-btn {
            min-height: 36px;
            white-space: nowrap;
        }
        .cc-thread-title-chip {
            max-width: 175px;
        }
        .cc-history-backdrop.is-open {
            display: block;
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, 0.58);
            backdrop-filter: blur(2px);
            z-index: 1050;
        }
        .cc-history-popover {
            position: fixed;
            top: auto;
            left: 12px;
            right: 12px;
            bottom: calc(12px + env(safe-area-inset-bottom, 0px));
            width: auto;
            max-height: 68dvh;
            z-index: 1055;
            border-radius: 16px;
        }
        .cc-history-item {
            padding: 11px 12px;
        }
        .cc-history-del-btn {
            min-width: 34px;
            height: 34px;
            opacity: 0.85;
        }
        .cc-thread {
            flex: 1 1 auto;
            min-height: 300px;
            max-height: 58dvh;
            overflow-y: auto !important;
            overflow-x: hidden !important;
            -webkit-overflow-scrolling: touch;
            touch-action: pan-y;
            overscroll-behavior-y: contain;
            padding: 14px 12px 18px;
            gap: 12px;
        }
        .cc-msg-row {
            max-width: 88%;
        }
        .cc-composer {
            position: relative;
            bottom: auto;
            padding: 10px 12px calc(1.25rem + env(safe-area-inset-bottom, 0px));
            border-radius: 0 0 14px 14px;
        }
        .cc-textarea {
            font-size: 16px !important;
            min-height: 44px;
        }
        .cc-send-btn {
            min-height: 44px;
            padding: 0 16px;
        }
        .cc-chips-row {
            justify-content: center;
            flex-wrap: wrap;
            overflow: visible;
            width: 100%;
            max-width: 100%;
            gap: 6px;
            padding: 0 4px 4px;
        }
        .cc-prompt-chip {
            white-space: normal;
            text-align: center;
            min-height: 36px;
            padding: 6px 11px;
            font-size: 0.75rem;
        }

        /* Live Voice Studio Mobile Ergonomics */
        .ea-p2-head {
            padding: 14px 14px;
        }
        .ea-voice-transcript-body {
            min-height: 160px;
            max-height: 40dvh;
        }
        .ea-vt-row {
            max-width: 92%;
        }
        .ea-voice-barge-form {
            flex-wrap: nowrap;
        }
        .ea-voice-barge-form .ea-p2-input {
            min-height: 44px;
            font-size: 16px !important;
        }
        .ea-voice-barge-form button {
            min-height: 44px;
            padding: 0 14px;
            flex-shrink: 0;
        }
        .ea-p2-list-row {
            padding: 14px;
        }
    }

    @media print {
        .cc-shell {
            background: #ffffff !important;
            color: #111111 !important;
            border: 1px solid #dddddd !important;
            box-shadow: none !important;
            max-height: none !important;
        }
        .cc-title,
        .cc-bubble,
        .cc-bubble strong {
            color: #111111 !important;
        }
        .cc-header-actions,
        .cc-composer,
        .cc-chips-row {
            display: none !important;
        }
    }
</style>

<div class="cc-wrap">
    {{-- Unified Page Header & Horizontal Mode Pills --}}
    <header class="cc-top-bar no-print">
        <div>
            <h1 class="cc-page-title">AI Chief of Staff</h1>
            <p class="cc-page-sub">
                Command Center &middot; Remote Operations Lead (@Laleen_bot) &middot; Doha Time (Asia/Qatar)
            </p>
        </div>

        <div class="cc-top-controls">
            <nav class="cc-tab-bar" aria-label="AI Chief of Staff views">
                <a href="{{ route('command-center.index', ['tab' => 'voice']) }}"
                   class="cc-tab-pill {{ ($activeTab ?? 'voice') === 'voice' ? 'active' : '' }}">
                    <i class="bx bx-phone-call"></i>
                    <span>Live Voice</span>
                </a>
                <a href="{{ route('command-center.index', ['tab' => 'meetings']) }}"
                   class="cc-tab-pill {{ ($activeTab ?? 'voice') === 'meetings' ? 'active' : '' }}">
                    <i class="bx bx-video"></i>
                    <span>Meetings</span>
                </a>
                <a href="{{ route('command-center.index', ['tab' => 'oversight']) }}"
                   class="cc-tab-pill {{ ($activeTab ?? 'voice') === 'oversight' ? 'active' : '' }}">
                    <i class="bx bx-group"></i>
                    <span>Team Oversight</span>
                    @if (($oversightEscalatedCount ?? 0) > 0)
                        <span class="ea-num" style="padding: 1px 6px; border-radius: 999px; font-size: 0.68rem; font-weight: 700; background: rgba(244, 63, 94, 0.24); color: {{ ($activeTab ?? 'voice') === 'oversight' ? '#191013' : '#fda4af' }};">
                            {{ $oversightEscalatedCount }}
                        </span>
                    @endif
                </a>
                <a href="{{ route('command-center.index', ['tab' => 'bot']) }}"
                   class="cc-tab-pill {{ ($activeTab ?? 'voice') === 'bot' ? 'active' : '' }}">
                    <i class="bx bx-bot"></i>
                    <span>@Laleen_bot Console</span>
                </a>
            </nav>

            <button type="button"
                    class="em-trigger-btn"
                    data-bs-toggle="modal"
                    data-bs-target="#executiveMemoryModal"
                    title="Manage curated executive memories across Voice, Chat, and Google Meet">
                <i class="bx bx-brain" style="color: #DDA29E;"></i>
                <span>Executive Memory</span>
                <span class="em-count-pill ea-num">{{ isset($activeExecutiveMemories) ? $activeExecutiveMemories->count() : 0 }}</span>
            </button>

            @if (($activeTab ?? 'voice') === 'bot')
                <a href="{{ route('command-center.index', ['tab' => 'bot', 'refresh' => 1]) }}" class="ea-btn-ghost">
                    <i class="bx bx-refresh"></i> Refresh Status
                </a>
                <form action="{{ route('admin.ai-ea.test-brief') }}" method="POST" class="m-0 d-inline-flex">
                    @csrf
                    <input type="hidden" name="brief_type" value="morning">
                    <button type="submit" class="ea-btn-primary" {{ $config->owner_chat_id ? '' : 'disabled' }}
                            title="{{ $config->owner_chat_id ? 'Send live Morning Executive Brief to Owner DM' : 'Bind Owner Chat ID first' }}">
                        <i class="bx bx-paper-plane"></i> Send Test Brief to Owner DM
                    </button>
                </form>
            @endif
        </div>
    </header>

    @if (($activeTab ?? 'voice') === 'bot')
        @include('admin.ai-ea._console')
    @elseif (($activeTab ?? 'voice') === 'meetings')
        @include('admin.ai-ea._meetings-panel')
    @elseif (($activeTab ?? 'voice') === 'oversight')
        @include('admin.ai-ea._oversight-panel')
    @else
        @include('admin.ai-ea._voice-panel')
    @endif
</div>

@include('admin.ai-ea._memory-modal')

@if (($activeTab ?? 'voice') === 'voice')
@php
    $ccEndpoint = route('command-center.ask');
    $ccThreadsEndpoint = route('command-center.threads.index');
    $ccThreadsStoreEndpoint = route('command-center.threads.store');
    $ccThreadShowTemplate = route('command-center.threads.show', ['thread' => 999999]);
    $ccThreadMessagesTemplate = route('command-center.threads.messages.store', ['thread' => 999999]);
    $ccThreadDestroyTemplate = route('command-center.threads.destroy', ['thread' => 999999]);
    $ccCsrf = csrf_token();
    $ccUserId = (int) (auth()->id() ?? 0);
@endphp

<script>
(function () {
    const askUrl = {{ \Illuminate\Support\Js::from($ccEndpoint) }};
    const threadsUrl = {{ \Illuminate\Support\Js::from($ccThreadsEndpoint) }};
    const threadsStoreUrl = {{ \Illuminate\Support\Js::from($ccThreadsStoreEndpoint) }};
    const threadShowTemplate = {{ \Illuminate\Support\Js::from($ccThreadShowTemplate) }};
    const threadMessagesTemplate = {{ \Illuminate\Support\Js::from($ccThreadMessagesTemplate) }};
    const threadDestroyTemplate = {{ \Illuminate\Support\Js::from($ccThreadDestroyTemplate) }};
    const csrfToken = {{ \Illuminate\Support\Js::from($ccCsrf) }};
    const currentUserId = {{ \Illuminate\Support\Js::from($ccUserId) }};
    const storageKey = 'laleen_ea_active_thread_id_' + currentUserId;

    const initialThreads = {{ \Illuminate\Support\Js::from($initialChatThreads ?? []) }};
    const initialActiveThread = {{ \Illuminate\Support\Js::from($initialActiveThread ?? null) }};
    const initialActiveMessages = {{ \Illuminate\Support\Js::from($initialActiveMessages ?? []) }};

    const shellEl = document.getElementById('ccChatShell');
    const dropOverlayEl = document.getElementById('ccDropOverlay');
    const headerOrbSlotEl = document.getElementById('ccHeaderOrbSlot');
    const threadEl = document.getElementById('ccMessageThread');
    const emptyStateEl = document.getElementById('ccEmptyState');
    const typingEl = document.getElementById('ccTypingIndicator');
    const formEl = document.getElementById('ccChatForm');
    const inputEl = document.getElementById('ccPromptInput');
    const sendBtnEl = document.getElementById('ccSendBtn');
    const attachBtnEl = document.getElementById('ccAttachImageBtn');
    const attachBadgeEl = document.getElementById('ccAttachBadge');
    const fileInputEl = document.getElementById('ccImageFileInput');
    const attachmentTrayEl = document.getElementById('ccAttachmentTray');
    const uploadNoticeEl = document.getElementById('ccUploadNotice');
    const lightboxEl = document.getElementById('ccImageLightbox');
    const lightboxImgEl = document.getElementById('ccLightboxImg');
    const lightboxCaptionEl = document.getElementById('ccLightboxCaption');
    const lightboxOpenLinkEl = document.getElementById('ccLightboxOpenLink');
    const lightboxCloseBtnEl = document.getElementById('ccLightboxCloseBtn');
    const copyChatBtnEl = document.getElementById('ccCopyChatBtn');
    const newChatBtnEl = document.getElementById('ccNewChatBtn');
    const activeTitleEl = document.getElementById('ccActiveThreadTitle');
    const historyWrapEl = document.getElementById('ccHistoryWrap');
    const historyToggleBtnEl = document.getElementById('ccHistoryToggleBtn');
    const historyCountEl = document.getElementById('ccHistoryCount');
    const historyPopoverEl = document.getElementById('ccHistoryPopover');
    const historyBackdropEl = document.getElementById('ccHistoryBackdrop');
    const historyListEl = document.getElementById('ccHistoryList');
    const historyNewLinkEl = document.getElementById('ccHistoryNewLink');
    const chipBtns = document.querySelectorAll('.cc-prompt-chip');

    const MAX_IMAGES = 4;
    const MAX_IMAGE_BYTES = 10 * 1024 * 1024;
    const MAX_IMAGE_DIMENSION = 1600;
    const IMAGE_COMPRESSION_QUALITY = 0.82;
    const ALLOWED_IMAGE_MIMES = ['image/jpeg', 'image/jpg', 'image/png', 'image/webp'];
    const ASSISTANT_CHAT_MODE = 'deep';
    const FETCH_TIMEOUT_MS = 120000;

    let isSending = false;
    let isOptimizingImages = false;
    let isCreatingThread = false;
    let activeThreadId = null;
    let threadsList = Array.isArray(initialThreads) ? initialThreads.slice() : [];
    let chatHistory = [];
    let visibleMessages = [];
    let pendingAttachments = [];
    let pendingIdCounter = 1;
    let uploadNoticeTimer = null;
    let dragDepth = 0;
    let copyChatTimer = null;
    let armedDeleteThreadId = null;
    let armedDeleteTimer = null;

    function buildThreadUrl(template, threadId) {
        return String(template).replace('999999', String(threadId));
    }

    function readStoredThreadId() {
        try {
            const raw = window.localStorage.getItem(storageKey);
            const parsed = raw ? parseInt(raw, 10) : NaN;
            return Number.isFinite(parsed) && parsed > 0 ? parsed : null;
        } catch (e) {
            return null;
        }
    }

    function writeStoredThreadId(threadId) {
        try {
            if (threadId && Number(threadId) > 0) {
                window.localStorage.setItem(storageKey, String(threadId));
            } else {
                window.localStorage.removeItem(storageKey);
            }
        } catch (e) {}
    }

    function syncExecutiveMemoryBadge(count) {
        if (typeof count !== 'number' || !Number.isFinite(count)) {
            return;
        }
        document.querySelectorAll('.em-count-pill').forEach(function (el) {
            el.textContent = String(count);
        });
    }

    function updateActiveThreadTitleChip(threadObj) {
        if (!activeTitleEl) {
            return;
        }
        const title = threadObj && threadObj.title ? String(threadObj.title).trim() : '';
        if (!title || title === 'New Chat') {
            activeTitleEl.textContent = '';
            activeTitleEl.removeAttribute('title');
            activeTitleEl.classList.remove('is-visible');
            return;
        }
        activeTitleEl.textContent = title;
        activeTitleEl.setAttribute('title', title);
        activeTitleEl.classList.add('is-visible');
    }

    function upsertThreadInList(threadObj) {
        if (!threadObj || !threadObj.id) {
            return;
        }
        const idNum = Number(threadObj.id);
        threadsList = threadsList.filter(function (item) {
            return Number(item.id) !== idNum;
        });
        threadsList.unshift(threadObj);
        renderHistoryList();
    }

    function setHistoryOpen(open) {
        if (!historyPopoverEl || !historyToggleBtnEl) {
            return;
        }
        const shouldOpen = Boolean(open);
        historyPopoverEl.classList.toggle('is-open', shouldOpen);
        historyToggleBtnEl.classList.toggle('is-open', shouldOpen);
        historyToggleBtnEl.setAttribute('aria-expanded', shouldOpen ? 'true' : 'false');
        if (historyBackdropEl) {
            historyBackdropEl.classList.toggle('is-open', shouldOpen);
        }
        if (!shouldOpen) {
            clearArmedDelete();
        }
    }

    function clearArmedDelete() {
        armedDeleteThreadId = null;
        if (armedDeleteTimer) {
            clearTimeout(armedDeleteTimer);
            armedDeleteTimer = null;
        }
    }

    function renderHistoryList() {
        if (!historyListEl) {
            return;
        }

        if (historyCountEl) {
            historyCountEl.textContent = threadsList.length > 0 ? String(threadsList.length) : '';
        }

        historyListEl.innerHTML = '';

        if (!threadsList.length) {
            const empty = document.createElement('div');
            empty.className = 'cc-history-empty';
            empty.textContent = 'No saved conversations yet.';
            historyListEl.appendChild(empty);
            return;
        }

        threadsList.forEach(function (item) {
            const row = document.createElement('div');
            const isActive = activeThreadId !== null && Number(item.id) === Number(activeThreadId);
            row.className = 'cc-history-item' + (isActive ? ' is-active' : '');
            row.setAttribute('role', 'menuitem');
            row.setAttribute('data-thread-id', String(item.id));

            const main = document.createElement('div');
            main.className = 'cc-history-item-main';

            const titleEl = document.createElement('div');
            titleEl.className = 'cc-history-item-title';
            titleEl.textContent = item.title || 'New Chat';
            titleEl.setAttribute('title', item.title || 'New Chat');
            main.appendChild(titleEl);

            const metaEl = document.createElement('div');
            metaEl.className = 'cc-history-item-meta ea-num';
            const msgCount = Number(item.messages_count || 0);
            const parts = [];
            if (item.date_label) {
                parts.push(item.date_label);
            }
            if (msgCount > 0) {
                parts.push(msgCount + (msgCount === 1 ? ' msg' : ' msgs'));
            }
            metaEl.textContent = parts.join(' · ') || 'Empty';
            main.appendChild(metaEl);

            row.appendChild(main);

            const delBtn = document.createElement('button');
            delBtn.type = 'button';
            const isArmed = armedDeleteThreadId !== null && Number(armedDeleteThreadId) === Number(item.id);
            delBtn.className = 'cc-history-del-btn' + (isArmed ? ' is-armed' : '');
            delBtn.setAttribute('aria-label', isArmed ? 'Confirm delete chat' : 'Delete chat');
            delBtn.setAttribute('title', isArmed ? 'Click again to delete' : 'Delete chat');
            delBtn.innerHTML = isArmed
                ? 'Delete?'
                : '<i class="bx bx-trash" aria-hidden="true"></i>';

            delBtn.addEventListener('click', function (e) {
                e.stopPropagation();
                const idNum = Number(item.id);
                if (armedDeleteThreadId !== idNum) {
                    clearArmedDelete();
                    armedDeleteThreadId = idNum;
                    renderHistoryList();
                    armedDeleteTimer = setTimeout(function () {
                        clearArmedDelete();
                        renderHistoryList();
                    }, 3500);
                    return;
                }
                clearArmedDelete();
                deleteThread(idNum);
            });
            row.appendChild(delBtn);

            row.addEventListener('click', function () {
                setHistoryOpen(false);
                loadThread(Number(item.id));
            });

            historyListEl.appendChild(row);
        });
    }

    function escapeHtml(raw) {
        return String(raw || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function formatInlineMarkdown(escapedLine) {
        return escapedLine
            .replace(/\[([^\]]+)\]\((\/[a-zA-Z0-9_\/?&amp;=#.-]+)\)/g, '<a href="$2" style="color:#DDA29E;text-decoration:underline;font-weight:600;">$1</a>')
            .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');
    }

    function formatMessageHtml(text) {
        const lines = String(text || '').replace(/\r\n/g, '\n').split('\n');
        const htmlParts = [];
        let listType = null;

        function closeList() {
            if (listType) {
                htmlParts.push('</' + listType + '>');
                listType = null;
            }
        }

        for (let i = 0; i < lines.length; i++) {
            const trimmed = lines[i].trim();

            if (!trimmed) {
                closeList();
                continue;
            }

            const bulletMatch = trimmed.match(/^[-*•]\s+(.+)$/);
            if (bulletMatch) {
                if (listType !== 'ul') {
                    closeList();
                    listType = 'ul';
                    htmlParts.push('<ul>');
                }
                htmlParts.push('<li>' + formatInlineMarkdown(escapeHtml(bulletMatch[1])) + '</li>');
                continue;
            }

            const numMatch = trimmed.match(/^\d+\.\s+(.+)$/);
            if (numMatch) {
                if (listType !== 'ol') {
                    closeList();
                    listType = 'ol';
                    htmlParts.push('<ol>');
                }
                htmlParts.push('<li>' + formatInlineMarkdown(escapeHtml(numMatch[1])) + '</li>');
                continue;
            }

            closeList();

            if (trimmed.startsWith('>')) {
                const quoteBody = trimmed.replace(/^>\s*/, '');
                htmlParts.push('<blockquote>' + formatInlineMarkdown(escapeHtml(quoteBody)) + '</blockquote>');
            } else {
                const headingClean = trimmed.replace(/^#{1,3}\s+/, '');
                if (headingClean !== trimmed) {
                    htmlParts.push('<p><strong>' + formatInlineMarkdown(escapeHtml(headingClean)) + '</strong></p>');
                } else {
                    htmlParts.push('<p>' + formatInlineMarkdown(escapeHtml(trimmed)) + '</p>');
                }
            }
        }

        closeList();

        return htmlParts.join('') || '<p>' + escapeHtml(text) + '</p>';
    }

    function formatTimestamp(date) {
        try {
            const d = date instanceof Date ? date : new Date();
            return d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
        } catch (e) {
            return '';
        }
    }

    function formatTimestamp24(date) {
        const d = date instanceof Date ? date : new Date();
        const hh = String(d.getHours()).padStart(2, '0');
        const mm = String(d.getMinutes()).padStart(2, '0');
        return hh + ':' + mm;
    }

    function toCleanPlainText(raw) {
        return String(raw || '')
            .replace(/\r\n/g, '\n')
            .replace(/\*\*(.+?)\*\*/g, '$1')
            .replace(/^#{1,3}\s+/gm, '')
            .trim();
    }

    function fallbackCopyText(text) {
        return new Promise(function (resolve, reject) {
            try {
                const ta = document.createElement('textarea');
                ta.value = text;
                ta.setAttribute('readonly', '');
                ta.style.position = 'fixed';
                ta.style.top = '-9999px';
                ta.style.left = '-9999px';
                ta.style.opacity = '0';
                document.body.appendChild(ta);
                ta.focus();
                ta.select();
                ta.setSelectionRange(0, text.length);
                const ok = document.execCommand('copy');
                document.body.removeChild(ta);
                if (ok) {
                    resolve();
                } else {
                    reject(new Error('Clipboard fallback copy failed'));
                }
            } catch (err) {
                reject(err);
            }
        });
    }

    function copyToClipboard(text) {
        if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function' && window.isSecureContext) {
            return navigator.clipboard.writeText(text).catch(function () {
                return fallbackCopyText(text);
            });
        }
        return fallbackCopyText(text);
    }

    function resetCopyChatBtn() {
        if (!copyChatBtnEl) {
            return;
        }
        copyChatBtnEl.classList.remove('is-copied');
        copyChatBtnEl.innerHTML = '<i class="bx bx-copy" aria-hidden="true"></i><span>Copy Chat</span>';
    }

    function syncCopyChatState() {
        if (!copyChatBtnEl) {
            return;
        }
        copyChatBtnEl.disabled = visibleMessages.length === 0;
    }

    function autoResizeInput() {
        inputEl.style.height = 'auto';
        inputEl.style.height = Math.min(inputEl.scrollHeight, 140) + 'px';
    }

    function scrollToBottom() {
        if (!threadEl) return;
        threadEl.scrollTop = threadEl.scrollHeight;
        window.requestAnimationFrame(() => {
            threadEl.scrollTop = threadEl.scrollHeight;
        });
    }

    function getEmptyOrb() {
        return window.LaleenOrb ? window.LaleenOrb.get('ccEmptyHeroOrb') : null;
    }

    function getHeaderOrb() {
        return window.LaleenOrb ? window.LaleenOrb.get('ccHeaderCompactOrb') : null;
    }

    function syncAssistantOrbs() {
        const hasMessages = visibleMessages.length > 0;
        if (headerOrbSlotEl) {
            headerOrbSlotEl.classList.toggle('is-visible', hasMessages);
        }
        const emptyOrb = getEmptyOrb();
        const headerOrb = getHeaderOrb();
        if (hasMessages) {
            if (emptyOrb) emptyOrb.pause();
            if (headerOrb) {
                headerOrb.setState(isSending ? 'thinking' : 'idle');
                headerOrb.wake();
            }
        } else {
            if (headerOrb) headerOrb.pause();
            if (emptyOrb) {
                emptyOrb.setState('idle');
                emptyOrb.wake();
            }
        }
    }

    function clearRenderedMessages() {
        chatHistory = [];
        visibleMessages = [];
        if (copyChatTimer) {
            clearTimeout(copyChatTimer);
            copyChatTimer = null;
        }
        resetCopyChatBtn();
        syncCopyChatState();
        typingEl.classList.remove('visible');
        threadEl.querySelectorAll('.cc-msg-row').forEach(function (r) { r.remove(); });
        if (emptyStateEl) {
            emptyStateEl.style.display = 'flex';
        }
        syncAssistantOrbs();
    }

    function showUploadNotice(msg) {
        if (!uploadNoticeEl) {
            return;
        }
        uploadNoticeEl.textContent = String(msg || '');
        uploadNoticeEl.classList.add('is-visible');
        if (uploadNoticeTimer) {
            clearTimeout(uploadNoticeTimer);
        }
        uploadNoticeTimer = setTimeout(function () {
            uploadNoticeEl.classList.remove('is-visible');
            uploadNoticeEl.textContent = '';
            uploadNoticeTimer = null;
        }, 4200);
    }

    function openLightbox(url, caption) {
        if (!lightboxEl || !lightboxImgEl || !url) {
            return;
        }
        lightboxImgEl.src = url;
        lightboxImgEl.alt = caption || 'Uploaded image';
        if (lightboxCaptionEl) {
            lightboxCaptionEl.textContent = caption || 'Image Preview';
        }
        if (lightboxOpenLinkEl) {
            lightboxOpenLinkEl.href = url;
        }
        lightboxEl.classList.add('is-open');
    }

    function closeLightbox() {
        if (!lightboxEl) {
            return;
        }
        lightboxEl.classList.remove('is-open');
        if (lightboxImgEl) {
            lightboxImgEl.src = '';
        }
    }

    function renderPendingAttachments() {
        if (!attachmentTrayEl) {
            return;
        }
        attachmentTrayEl.innerHTML = '';
        const count = pendingAttachments.length;
        attachmentTrayEl.classList.toggle('has-items', count > 0);

        if (attachBadgeEl) {
            attachBadgeEl.textContent = count > 0 ? String(count) : '';
            attachBadgeEl.classList.toggle('is-visible', count > 0);
        }

        pendingAttachments.forEach(function (item) {
            const card = document.createElement('div');
            card.className = 'cc-att-thumb';
            card.setAttribute('title', item.name);

            const img = document.createElement('img');
            img.src = item.objectUrl;
            img.alt = item.name;
            img.addEventListener('click', function () {
                openLightbox(item.objectUrl, item.name);
            });
            card.appendChild(img);

            const rmBtn = document.createElement('button');
            rmBtn.type = 'button';
            rmBtn.className = 'cc-att-remove';
            rmBtn.setAttribute('aria-label', 'Remove ' + item.name);
            rmBtn.setAttribute('title', 'Remove');
            rmBtn.innerHTML = '&times;';
            rmBtn.addEventListener('click', function () {
                removePendingAttachment(item.id);
            });
            card.appendChild(rmBtn);

            attachmentTrayEl.appendChild(card);
        });
    }

    function removePendingAttachment(id) {
        const idx = pendingAttachments.findIndex(function (p) { return p.id === id; });
        if (idx === -1) {
            return;
        }
        const removed = pendingAttachments.splice(idx, 1)[0];
        if (removed && removed.objectUrl) {
            try { URL.revokeObjectURL(removed.objectUrl); } catch (e) {}
        }
        renderPendingAttachments();
    }

    function clearPendingAttachments(revokeUrls) {
        if (revokeUrls) {
            pendingAttachments.forEach(function (p) {
                if (p && p.objectUrl) {
                    try { URL.revokeObjectURL(p.objectUrl); } catch (e) {}
                }
            });
        }
        pendingAttachments = [];
        renderPendingAttachments();
    }

    function isSupportedImageFile(file) {
        if (!file) {
            return false;
        }
        const mime = String(file.type || '').toLowerCase();
        if (ALLOWED_IMAGE_MIMES.indexOf(mime) !== -1) {
            return true;
        }
        const name = String(file.name || '').toLowerCase();
        return /\.(jpe?g|png|webp)$/.test(name);
    }

    function compressImageForUpload(file) {
        return new Promise(function (resolve) {
            if (!file || typeof document === 'undefined') {
                resolve(file);
                return;
            }

            const origMime = String(file.type || '').toLowerCase();
            const isSmallAlready = file.size <= 250 * 1024 && (origMime === 'image/jpeg' || origMime === 'image/webp');
            const objectUrl = URL.createObjectURL(file);
            const img = new Image();

            img.onload = function () {
                try {
                    const origW = img.naturalWidth || img.width || 0;
                    const origH = img.naturalHeight || img.height || 0;
                    const longest = Math.max(origW, origH);

                    if (origW <= 0 || origH <= 0 || (isSmallAlready && longest <= MAX_IMAGE_DIMENSION)) {
                        URL.revokeObjectURL(objectUrl);
                        resolve(file);
                        return;
                    }

                    const scale = longest > MAX_IMAGE_DIMENSION ? (MAX_IMAGE_DIMENSION / longest) : 1;
                    const targetW = Math.max(1, Math.round(origW * scale));
                    const targetH = Math.max(1, Math.round(origH * scale));

                    const canvas = document.createElement('canvas');
                    canvas.width = targetW;
                    canvas.height = targetH;
                    const ctx = canvas.getContext('2d');
                    if (!ctx) {
                        URL.revokeObjectURL(objectUrl);
                        resolve(file);
                        return;
                    }

                    ctx.fillStyle = '#ffffff';
                    ctx.fillRect(0, 0, targetW, targetH);
                    ctx.drawImage(img, 0, 0, targetW, targetH);

                    canvas.toBlob(function (blob) {
                        URL.revokeObjectURL(objectUrl);
                        if (!blob || blob.size === 0 || (scale === 1 && blob.size >= file.size && origMime === 'image/jpeg')) {
                            resolve(file);
                            return;
                        }

                        const baseName = String(file.name || 'screenshot').replace(/\.(png|jpe?g|webp)$/i, '');
                        const compressedName = (baseName || 'screenshot') + '.jpg';
                        try {
                            resolve(new File([blob], compressedName, { type: 'image/jpeg', lastModified: Date.now() }));
                        } catch (e) {
                            blob.name = compressedName;
                            resolve(blob);
                        }
                    }, 'image/jpeg', IMAGE_COMPRESSION_QUALITY);
                } catch (err) {
                    URL.revokeObjectURL(objectUrl);
                    resolve(file);
                }
            };

            img.onerror = function () {
                URL.revokeObjectURL(objectUrl);
                resolve(file);
            };

            img.src = objectUrl;
        });
    }

    async function addCandidateImageFiles(fileList) {
        const files = Array.from(fileList || []);
        if (!files.length) {
            return;
        }

        let skippedType = 0;
        let skippedSize = 0;
        let skippedLimit = 0;
        const accepted = [];

        files.forEach(function (file) {
            if (!isSupportedImageFile(file)) {
                skippedType++;
                return;
            }
            if (file.size > MAX_IMAGE_BYTES) {
                skippedSize++;
                return;
            }
            if ((pendingAttachments.length + accepted.length) >= MAX_IMAGES) {
                skippedLimit++;
                return;
            }
            accepted.push(file);
        });

        if (accepted.length > 0) {
            isOptimizingImages = true;
            if (sendBtnEl) {
                sendBtnEl.disabled = true;
            }
            try {
                for (let i = 0; i < accepted.length; i++) {
                    const file = accepted[i];
                    let namedFile = file;
                    const rawName = String(file.name || '').trim();
                    if (!rawName || /^image\.(png|jpe?g|webp)$/i.test(rawName)) {
                        const ext = (String(file.type || '').toLowerCase() === 'image/jpeg')
                            ? 'jpg'
                            : (String(file.type || '').toLowerCase() === 'image/webp' ? 'webp' : 'png');
                        const stamp = formatTimestamp24(new Date()).replace(':', '');
                        const friendlyName = 'screenshot-' + stamp + '-' + pendingIdCounter + '.' + ext;
                        try {
                            namedFile = new File([file], friendlyName, { type: file.type || ('image/' + ext) });
                        } catch (e) {
                            namedFile = file;
                        }
                    }

                    const optimizedFile = await compressImageForUpload(namedFile);
                    pendingAttachments.push({
                        id: pendingIdCounter++,
                        file: optimizedFile,
                        name: optimizedFile.name || namedFile.name || 'screenshot.jpg',
                        objectUrl: URL.createObjectURL(optimizedFile)
                    });
                }
            } finally {
                isOptimizingImages = false;
                if (sendBtnEl && !isSending) {
                    sendBtnEl.disabled = false;
                }
            }
            renderPendingAttachments();
        }

        if (skippedLimit > 0) {
            showUploadNotice('Maximum ' + MAX_IMAGES + ' images per message.');
        } else if (skippedSize > 0) {
            showUploadNotice('Each image must be 10MB or smaller.');
        } else if (skippedType > 0) {
            showUploadNotice('Only JPG, PNG, and WEBP images are supported.');
        }
    }

    function appendMessage(role, content, whatsappAction, metaOverrides) {
        if (emptyStateEl) {
            emptyStateEl.style.display = 'none';
        }

        const now = new Date();
        const normalizedRole = role === 'user' ? 'user' : 'assistant';
        const attachments = (metaOverrides && Array.isArray(metaOverrides.attachments))
            ? metaOverrides.attachments
            : [];
        const plainMessage = toCleanPlainText(content);
        const copySummary = plainMessage !== ''
            ? (attachments.length > 0 ? plainMessage + ' [Attached ' + attachments.length + (attachments.length === 1 ? ' image' : ' images') + ']' : plainMessage)
            : (attachments.length > 0 ? '[Attached ' + attachments.length + (attachments.length === 1 ? ' image' : ' images') + ']' : '');
        const hhmm = (metaOverrides && metaOverrides.hhmm) ? String(metaOverrides.hhmm) : formatTimestamp24(now);
        const timeLabel = (metaOverrides && metaOverrides.time_label) ? String(metaOverrides.time_label) : formatTimestamp(now);

        const isFailedAssistantBubble = Boolean(metaOverrides && metaOverrides.failed && normalizedRole === 'assistant');
        if (!isFailedAssistantBubble) {
            visibleMessages.push({
                role: normalizedRole,
                content: copySummary,
                hhmm: hhmm
            });
        }
        syncCopyChatState();
        syncAssistantOrbs();

        const row = document.createElement('div');
        row.className = 'cc-msg-row ' + normalizedRole;

        const bubble = document.createElement('div');
        bubble.className = 'cc-bubble';

        if (attachments.length > 0) {
            const attGrid = document.createElement('div');
            attGrid.className = 'cc-msg-attachments' + (plainMessage === '' ? ' is-only' : '');

            attachments.forEach(function (att, idx) {
                const imgUrl = att.url || att.objectUrl || '';
                if (!imgUrl) {
                    return;
                }
                const imgName = att.original_name || att.name || ('Image ' + (idx + 1));
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'cc-msg-att-btn';
                btn.setAttribute('title', 'Click to expand: ' + imgName);

                const imgEl = document.createElement('img');
                imgEl.src = imgUrl;
                imgEl.alt = imgName;
                imgEl.loading = 'lazy';
                imgEl.setAttribute('data-att-idx', String(idx));
                btn.appendChild(imgEl);

                btn.addEventListener('click', function () {
                    openLightbox(imgEl.src, imgName);
                });

                attGrid.appendChild(btn);
            });

            bubble.appendChild(attGrid);
        }

        if (normalizedRole === 'user') {
            if (plainMessage !== '') {
                const textEl = document.createElement('p');
                textEl.innerHTML = escapeHtml(content).replace(/\n/g, '<br>');
                bubble.appendChild(textEl);
            }
            if (metaOverrides && metaOverrides.failed) {
                row.classList.add('is-failed');
            }
        } else {
            const bodyWrap = document.createElement('div');
            bodyWrap.innerHTML = formatMessageHtml(content);
            bubble.appendChild(bodyWrap);

            if (metaOverrides && metaOverrides.failed) {
                row.classList.add('is-error');
                if (metaOverrides.diagnosticError) {
                    const diagEl = document.createElement('div');
                    diagEl.className = 'cc-error-diag';
                    diagEl.textContent = String(metaOverrides.diagnosticError);
                    bubble.appendChild(diagEl);
                }
                if (typeof metaOverrides.onRetry === 'function') {
                    const retryBar = document.createElement('div');
                    retryBar.className = 'cc-retry-bar';

                    const retryBtn = document.createElement('button');
                    retryBtn.type = 'button';
                    retryBtn.className = 'cc-retry-btn';
                    retryBtn.innerHTML = '<i class="bx bx-refresh" aria-hidden="true"></i><span>Retry</span>';
                    retryBtn.addEventListener('click', function () {
                        if (isSending) {
                            return;
                        }
                        metaOverrides.onRetry(row);
                    });
                    retryBar.appendChild(retryBtn);

                    const retryHint = document.createElement('span');
                    retryHint.className = 'cc-retry-hint';
                    retryHint.textContent = 'Re-send without duplicating your message';
                    retryBar.appendChild(retryHint);

                    bubble.appendChild(retryBar);
                }
            }
        }
        row.appendChild(bubble);

        if (normalizedRole === 'assistant' && whatsappAction && whatsappAction.whatsapp_url && whatsappAction.whatsapp_message) {
            const waBar = document.createElement('div');
            waBar.className = 'cc-wa-inline';

            const waLink = document.createElement('a');
            waLink.className = 'cc-wa-link';
            waLink.href = whatsappAction.whatsapp_url;
            waLink.target = '_blank';
            waLink.rel = 'noopener noreferrer';
            waLink.textContent = 'Open in WhatsApp (' + (whatsappAction.client_name || 'Client') + ') ↗';
            waBar.appendChild(waLink);

            const copyBtn = document.createElement('button');
            copyBtn.type = 'button';
            copyBtn.className = 'cc-wa-copy';
            copyBtn.textContent = 'Copy message';
            copyBtn.addEventListener('click', function () {
                copyToClipboard(whatsappAction.whatsapp_message).then(function () {
                    copyBtn.textContent = 'Copied';
                    setTimeout(function () { copyBtn.textContent = 'Copy message'; }, 1500);
                }).catch(function () {});
            });
            waBar.appendChild(copyBtn);

            row.appendChild(waBar);
        }

        const meta = document.createElement('div');
        meta.className = 'cc-msg-meta';

        const metaText = document.createElement('span');
        metaText.textContent = (normalizedRole === 'user' ? 'You' : 'AI Chief of Staff') + ' · ' + timeLabel;
        meta.appendChild(metaText);

        const msgCopyBtn = document.createElement('button');
        msgCopyBtn.type = 'button';
        msgCopyBtn.className = 'cc-msg-copy-btn';
        msgCopyBtn.setAttribute('title', 'Copy message');
        msgCopyBtn.setAttribute('aria-label', 'Copy message');
        msgCopyBtn.innerHTML = '<i class="bx bx-copy" aria-hidden="true"></i>';

        let msgCopyTimer = null;
        msgCopyBtn.addEventListener('click', function () {
            copyToClipboard(copySummary).then(function () {
                if (msgCopyTimer) {
                    clearTimeout(msgCopyTimer);
                }
                msgCopyBtn.classList.add('is-copied');
                msgCopyBtn.innerHTML = '<i class="bx bx-check" aria-hidden="true"></i>';
                msgCopyTimer = setTimeout(function () {
                    msgCopyBtn.classList.remove('is-copied');
                    msgCopyBtn.innerHTML = '<i class="bx bx-copy" aria-hidden="true"></i>';
                    msgCopyTimer = null;
                }, 1500);
            }).catch(function () {});
        });
        meta.appendChild(msgCopyBtn);

        row.appendChild(meta);

        threadEl.insertBefore(row, typingEl);
        scrollToBottom();
        return row;
    }

    function applyThreadState(threadObj, messagesArr) {
        clearRenderedMessages();
        clearPendingAttachments(true);

        if (!threadObj || !threadObj.id) {
            activeThreadId = null;
            writeStoredThreadId(null);
            updateActiveThreadTitleChip(null);
            renderHistoryList();
            return;
        }

        activeThreadId = Number(threadObj.id);
        writeStoredThreadId(activeThreadId);
        updateActiveThreadTitleChip(threadObj);

        const list = Array.isArray(messagesArr) ? messagesArr : [];
        let lastUserRowEl = null;
        let lastUserMsg = null;

        list.forEach(function (msg, idx) {
            const role = msg.role === 'user' ? 'user' : 'assistant';
            const content = String(msg.content || '');
            const attachments = Array.isArray(msg.attachments) ? msg.attachments : [];
            const meta = (msg.metadata && typeof msg.metadata === 'object') ? msg.metadata : {};
            const isFailed = Boolean(meta.failed);

            if (!content && attachments.length === 0) {
                return;
            }

            if (role === 'user') {
                const nextMsg = list[idx + 1] || null;
                const isOrphanedUnanswered = !nextMsg || nextMsg.role === 'user';
                const rowEl = appendMessage('user', content, null, {
                    hhmm: msg.hhmm || null,
                    time_label: msg.time_label || null,
                    attachments: attachments,
                    failed: isFailed || isOrphanedUnanswered
                });
                lastUserRowEl = rowEl;
                lastUserMsg = msg;

                // If a prior request crashed mid-flight leaving an unanswered user row with no assistant bubble,
                // surface an inline Retry bubble without pushing the orphaned prompt into active chatHistory.
                if (isOrphanedUnanswered) {
                    const orphanRowRef = rowEl;
                    const orphanPrompt = content;
                    const orphanMsgId = msg.id ? Number(msg.id) : null;
                    appendMessage(
                        'assistant',
                        'That previous request timed out before a reply was received. Click Retry to resend it.',
                        null,
                        {
                            failed: true,
                            onRetry: function (errRowEl) {
                                retryFailedTurn({
                                    prompt: orphanPrompt,
                                    files: [],
                                    userRowEl: orphanRowRef,
                                    errorRowEl: errRowEl,
                                    retryMessageId: orphanMsgId
                                });
                            }
                        }
                    );
                }
                return;
            }

            if (isFailed) {
                const linkedUserRow = lastUserRowEl;
                const retryPromptText = String(meta.retry_prompt || (lastUserMsg ? lastUserMsg.content : '') || '');
                const failedUserMsgId = meta.failed_user_message_id
                    ? Number(meta.failed_user_message_id)
                    : (lastUserMsg && lastUserMsg.id ? Number(lastUserMsg.id) : null);

                appendMessage('assistant', content, msg.whatsapp_action || null, {
                    hhmm: msg.hhmm || null,
                    time_label: msg.time_label || null,
                    failed: true,
                    diagnosticError: meta.diagnostic_error || null,
                    onRetry: (retryPromptText !== '' || failedUserMsgId) ? function (errRowEl) {
                        retryFailedTurn({
                            prompt: retryPromptText,
                            files: [],
                            userRowEl: linkedUserRow,
                            errorRowEl: errRowEl,
                            retryMessageId: failedUserMsgId
                        });
                    } : null
                });
                return;
            }

            appendMessage('assistant', content, msg.whatsapp_action || null, {
                hhmm: msg.hhmm || null,
                time_label: msg.time_label || null,
                attachments: attachments
            });

            if (lastUserMsg && !Boolean((lastUserMsg.metadata && lastUserMsg.metadata.failed))) {
                const uAtts = Array.isArray(lastUserMsg.attachments) ? lastUserMsg.attachments : [];
                const uContent = String(lastUserMsg.content || '');
                chatHistory.push({
                    role: 'user',
                    content: uContent !== '' ? uContent : ('[Attached ' + uAtts.length + (uAtts.length === 1 ? ' image' : ' images') + ']')
                });
                lastUserMsg = null;
            }
            chatHistory.push({
                role: 'assistant',
                content: content
            });
        });

        renderHistoryList();
        scrollToBottom();
    }

    async function loadThread(threadId) {
        if (!threadId || isSending) {
            return;
        }

        try {
            const res = await fetch(buildThreadUrl(threadShowTemplate, threadId), {
                method: 'GET',
                headers: { 'Accept': 'application/json' }
            });
            if (!res.ok) {
                if (res.status === 404) {
                    threadsList = threadsList.filter(function (t) { return Number(t.id) !== Number(threadId); });
                    if (threadsList.length) {
                        await loadThread(Number(threadsList[0].id));
                    } else {
                        applyThreadState(null, []);
                    }
                }
                return;
            }
            const data = await res.json();
            if (data && data.ok && data.thread) {
                applyThreadState(data.thread, data.messages || []);
            }
        } catch (err) {}
    }

    async function startNewChat() {
        if (isSending || isCreatingThread) {
            return;
        }

        setHistoryOpen(false);

        // If the current thread is already an empty "New Chat", just focus the input without creating duplicates
        if (activeThreadId !== null && visibleMessages.length === 0) {
            inputEl.focus();
            return;
        }

        isCreatingThread = true;
        const prevBtnHtml = newChatBtnEl ? newChatBtnEl.innerHTML : '';
        if (newChatBtnEl) {
            newChatBtnEl.disabled = true;
            newChatBtnEl.innerHTML = '<i class="bx bx-loader-alt bx-spin" aria-hidden="true"></i><span>Saving…</span>';
        }

        try {
            const payload = {};
            if (activeThreadId !== null) {
                payload.previous_thread_id = activeThreadId;
            }

            const res = await fetch(threadsStoreUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                },
                body: JSON.stringify(payload)
            });

            if (res.ok) {
                const data = await res.json();
                if (data && data.ok && data.thread) {
                    upsertThreadInList(data.thread);
                    applyThreadState(data.thread, []);
                    if (typeof data.active_memories_count === 'number') {
                        syncExecutiveMemoryBadge(data.active_memories_count);
                    }
                }
            }
        } catch (err) {
            applyThreadState(null, []);
        } finally {
            isCreatingThread = false;
            if (newChatBtnEl) {
                newChatBtnEl.disabled = false;
                newChatBtnEl.innerHTML = prevBtnHtml;
            }
            inputEl.focus();
        }
    }

    async function deleteThread(threadId) {
        if (!threadId || isSending) {
            return;
        }

        try {
            const res = await fetch(buildThreadUrl(threadDestroyTemplate, threadId), {
                method: 'DELETE',
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                }
            });

            if (!res.ok) {
                return;
            }

            threadsList = threadsList.filter(function (item) {
                return Number(item.id) !== Number(threadId);
            });

            if (activeThreadId !== null && Number(activeThreadId) === Number(threadId)) {
                if (threadsList.length > 0) {
                    await loadThread(Number(threadsList[0].id));
                } else {
                    applyThreadState(null, []);
                }
            } else {
                renderHistoryList();
            }
        } catch (err) {}
    }

    function retryFailedTurn(opts) {
        if (!opts || isSending) {
            return;
        }
        if (opts.errorRowEl && opts.errorRowEl.parentNode) {
            opts.errorRowEl.parentNode.removeChild(opts.errorRowEl);
        }
        if (opts.userRowEl) {
            opts.userRowEl.classList.remove('is-failed');
        }
        sendPrompt(opts.prompt || '', {
            reuseUserRowEl: opts.userRowEl || null,
            retryFiles: Array.isArray(opts.files) ? opts.files : [],
            retryMessageId: opts.retryMessageId || null
        });
    }

    async function sendPrompt(rawText, retryOpts) {
        const isRetry = Boolean(retryOpts && retryOpts.reuseUserRowEl);
        const prompt = String(rawText || '').trim();
        const filesToSend = isRetry
            ? (Array.isArray(retryOpts.retryFiles) ? retryOpts.retryFiles.slice() : [])
            : pendingAttachments.slice();
        const retryMessageId = (retryOpts && retryOpts.retryMessageId) ? Number(retryOpts.retryMessageId) : null;

        if ((!prompt && filesToSend.length === 0 && !retryMessageId) || isSending || isOptimizingImages) {
            return;
        }

        setHistoryOpen(false);
        isSending = true;
        sendBtnEl.disabled = true;
        if (attachBtnEl) {
            attachBtnEl.disabled = true;
        }
        if (!isRetry) {
            inputEl.value = '';
            autoResizeInput();
            // Clear tray visually while keeping local objectUrls until server returns permanent authenticated URLs
            clearPendingAttachments(false);
        }

        const optimisticAttachments = filesToSend.map(function (item) {
            return {
                objectUrl: item.objectUrl,
                original_name: item.name
            };
        });

        const userRowEl = isRetry
            ? retryOpts.reuseUserRowEl
            : appendMessage('user', prompt, null, {
                attachments: optimisticAttachments
            });
        typingEl.classList.add('visible');
        syncAssistantOrbs();
        scrollToBottom();

        const abortController = (typeof AbortController !== 'undefined') ? new AbortController() : null;
        const timeoutHandle = abortController
            ? setTimeout(function () {
                try { abortController.abort(); } catch (e) {}
            }, FETCH_TIMEOUT_MS)
            : null;

        try {
            const endpoint = activeThreadId !== null
                ? buildThreadUrl(threadMessagesTemplate, activeThreadId)
                : askUrl;

            let fetchOptions;
            if (filesToSend.length > 0) {
                const fd = new FormData();
                fd.append('prompt', prompt);
                fd.append('mode', ASSISTANT_CHAT_MODE);
                if (retryMessageId) {
                    fd.append('retry_message_id', String(retryMessageId));
                }
                if (isRetry) {
                    fd.append('is_retry', '1');
                }
                filesToSend.forEach(function (item) {
                    fd.append('images[]', item.file, item.name);
                });
                fetchOptions = {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrfToken
                    },
                    body: fd
                };
            } else {
                const bodyPayload = {
                    prompt: prompt,
                    mode: ASSISTANT_CHAT_MODE
                };
                if (retryMessageId) {
                    bodyPayload.retry_message_id = retryMessageId;
                }
                if (isRetry) {
                    bodyPayload.is_retry = true;
                }
                if (activeThreadId === null) {
                    bodyPayload.history = chatHistory.slice(-8);
                }
                fetchOptions = {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrfToken
                    },
                    body: JSON.stringify(bodyPayload)
                };
            }

            if (abortController) {
                fetchOptions.signal = abortController.signal;
            }

            const response = await fetch(endpoint, fetchOptions);

            let data = {};
            try {
                data = await response.json();
            } catch (parseErr) {
                data = {};
            }

            typingEl.classList.remove('visible');

            // Swap optimistic blob URLs to permanent authenticated server attachment URLs
            if (
                userRowEl
                && data
                && data.user_message
                && Array.isArray(data.user_message.attachments)
                && data.user_message.attachments.length > 0
            ) {
                const savedAtts = data.user_message.attachments;
                userRowEl.querySelectorAll('img[data-att-idx]').forEach(function (imgEl) {
                    const idx = parseInt(imgEl.getAttribute('data-att-idx') || '-1', 10);
                    if (savedAtts[idx] && savedAtts[idx].url) {
                        imgEl.src = savedAtts[idx].url;
                    }
                });
                filesToSend.forEach(function (item) {
                    if (item && item.objectUrl) {
                        try { URL.revokeObjectURL(item.objectUrl); } catch (e) {}
                    }
                });
            }

            if (data && data.thread && data.thread.id) {
                activeThreadId = Number(data.thread.id);
                writeStoredThreadId(activeThreadId);
                updateActiveThreadTitleChip(data.thread);
                upsertThreadInList(data.thread);
            }

            if (typeof data.active_memories_count === 'number') {
                syncExecutiveMemoryBadge(data.active_memories_count);
            }

            const serverFailed = !response.ok || Boolean(data && data.failed);
            const replyText = (data && (data.reply || data.message))
                ? String(data.reply || data.message)
                : 'AI Chief of Staff could not process that request right now. Click Retry below to try again.';

            const assistantMeta = (data && data.assistant_message) ? {
                hhmm: data.assistant_message.hhmm,
                time_label: data.assistant_message.time_label
            } : {};

            if (serverFailed) {
                if (userRowEl) {
                    userRowEl.classList.add('is-failed');
                }
                const savedFailedUserId = (data && data.failed_user_message_id)
                    ? Number(data.failed_user_message_id)
                    : ((data && data.user_message && data.user_message.id) ? Number(data.user_message.id) : retryMessageId);

                const httpStatusDiag = !response.ok
                    ? ('Error: HTTP ' + response.status + (response.statusText ? ' ' + response.statusText : ''))
                    : null;
                const diagText = (data && data.diagnostic_error)
                    ? String(data.diagnostic_error)
                    : httpStatusDiag;

                appendMessage('assistant', replyText, data ? data.whatsapp_action : null, Object.assign({}, assistantMeta, {
                    failed: true,
                    diagnosticError: diagText,
                    onRetry: function (errRowEl) {
                        retryFailedTurn({
                            prompt: prompt,
                            files: savedFailedUserId ? [] : filesToSend,
                            userRowEl: userRowEl,
                            errorRowEl: errRowEl,
                            retryMessageId: savedFailedUserId
                        });
                    }
                }));
            } else {
                if (userRowEl) {
                    userRowEl.classList.remove('is-failed');
                }
                appendMessage('assistant', replyText, data ? data.whatsapp_action : null, assistantMeta);

                if (data && data.reply) {
                    chatHistory.push({
                        role: 'user',
                        content: prompt !== '' ? prompt : ('[Attached ' + filesToSend.length + (filesToSend.length === 1 ? ' image' : ' images') + ']')
                    });
                    chatHistory.push({ role: 'assistant', content: replyText });
                }
            }
        } catch (networkErr) {
            typingEl.classList.remove('visible');
            if (userRowEl) {
                userRowEl.classList.add('is-failed');
            }
            const isTimeoutAbort = Boolean(networkErr && networkErr.name === 'AbortError');
            const errMessage = isTimeoutAbort
                ? 'That Deep Analysis request timed out after 2 minutes. Click Retry below to resend your message.'
                : 'Connection interrupted while reaching AI Chief of Staff. Click Retry below to resend your message.';
            const netDiag = isTimeoutAbort
                ? 'Error: Client Timeout (120s)'
                : ('Error: Network Interrupted' + (networkErr && networkErr.message ? ' — ' + String(networkErr.message).slice(0, 90) : ''));

            appendMessage('assistant', errMessage, null, {
                failed: true,
                diagnosticError: netDiag,
                onRetry: function (errRowEl) {
                    retryFailedTurn({
                        prompt: prompt,
                        files: filesToSend,
                        userRowEl: userRowEl,
                        errorRowEl: errRowEl,
                        retryMessageId: retryMessageId
                    });
                }
            });
        } finally {
            if (timeoutHandle !== null) {
                clearTimeout(timeoutHandle);
            }
            isSending = false;
            sendBtnEl.disabled = false;
            if (attachBtnEl) {
                attachBtnEl.disabled = false;
            }
            syncAssistantOrbs();
            inputEl.focus();
        }
    }

    chipBtns.forEach(function (chip) {
        chip.addEventListener('click', function () {
            const text = chip.getAttribute('data-prompt') || chip.textContent;
            sendPrompt(text);
        });
    });

    async function refreshThreadsList() {
        try {
            const res = await fetch(threadsUrl, {
                method: 'GET',
                headers: { 'Accept': 'application/json' }
            });
            if (!res.ok) {
                return;
            }
            const data = await res.json();
            if (data && data.ok && Array.isArray(data.threads)) {
                threadsList = data.threads;
                renderHistoryList();
            }
        } catch (err) {}
    }

    if (historyToggleBtnEl) {
        historyToggleBtnEl.addEventListener('click', function (e) {
            e.stopPropagation();
            const isOpen = historyPopoverEl && historyPopoverEl.classList.contains('is-open');
            setHistoryOpen(!isOpen);
            if (!isOpen) {
                refreshThreadsList();
            }
        });
    }

    if (historyBackdropEl) {
        historyBackdropEl.addEventListener('click', function () {
            setHistoryOpen(false);
        });
    }

    if (historyNewLinkEl) {
        historyNewLinkEl.addEventListener('click', function () {
            startNewChat();
        });
    }

    document.addEventListener('click', function (e) {
        if (!historyWrapEl || !historyPopoverEl || !historyPopoverEl.classList.contains('is-open')) {
            return;
        }
        if (!historyWrapEl.contains(e.target)) {
            setHistoryOpen(false);
        }
    });

    // Image Attach Button, File Picker, Ctrl+V Paste, Drag & Drop, and Lightbox
    if (attachBtnEl && fileInputEl) {
        attachBtnEl.addEventListener('click', function () {
            if (!isSending) {
                fileInputEl.click();
            }
        });
        fileInputEl.addEventListener('change', function () {
            if (fileInputEl.files && fileInputEl.files.length) {
                addCandidateImageFiles(fileInputEl.files);
            }
            fileInputEl.value = '';
        });
    }

    if (inputEl) {
        inputEl.addEventListener('paste', function (e) {
            const clipboard = e.clipboardData || window.clipboardData;
            if (!clipboard || !clipboard.items) {
                return;
            }
            const pastedImages = [];
            for (let i = 0; i < clipboard.items.length; i++) {
                const item = clipboard.items[i];
                if (item && item.kind === 'file' && String(item.type || '').toLowerCase().startsWith('image/')) {
                    const f = item.getAsFile();
                    if (f) {
                        pastedImages.push(f);
                    }
                }
            }
            if (pastedImages.length > 0) {
                e.preventDefault();
                addCandidateImageFiles(pastedImages);
            }
        });
    }

    if (shellEl && dropOverlayEl) {
        function hasDraggedFiles(e) {
            const types = e.dataTransfer && e.dataTransfer.types ? Array.from(e.dataTransfer.types) : [];
            return types.indexOf('Files') !== -1;
        }

        shellEl.addEventListener('dragenter', function (e) {
            if (!hasDraggedFiles(e)) {
                return;
            }
            e.preventDefault();
            dragDepth++;
            dropOverlayEl.classList.add('is-active');
        });

        shellEl.addEventListener('dragover', function (e) {
            if (!hasDraggedFiles(e)) {
                return;
            }
            e.preventDefault();
            if (e.dataTransfer) {
                e.dataTransfer.dropEffect = 'copy';
            }
        });

        shellEl.addEventListener('dragleave', function (e) {
            if (!hasDraggedFiles(e)) {
                return;
            }
            e.preventDefault();
            dragDepth = Math.max(0, dragDepth - 1);
            if (dragDepth === 0) {
                dropOverlayEl.classList.remove('is-active');
            }
        });

        shellEl.addEventListener('drop', function (e) {
            if (!hasDraggedFiles(e)) {
                return;
            }
            e.preventDefault();
            dragDepth = 0;
            dropOverlayEl.classList.remove('is-active');
            if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length) {
                addCandidateImageFiles(e.dataTransfer.files);
            }
        });
    }

    if (lightboxEl) {
        lightboxEl.addEventListener('click', function (e) {
            if (e.target === lightboxEl) {
                closeLightbox();
            }
        });
    }

    if (lightboxCloseBtnEl) {
        lightboxCloseBtnEl.addEventListener('click', function () {
            closeLightbox();
        });
    }

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            if (lightboxEl && lightboxEl.classList.contains('is-open')) {
                closeLightbox();
                return;
            }
            if (historyPopoverEl && historyPopoverEl.classList.contains('is-open')) {
                setHistoryOpen(false);
            }
        }
    });

    if (copyChatBtnEl) {
        copyChatBtnEl.addEventListener('click', function () {
            if (!visibleMessages.length) {
                return;
            }

            const transcript = visibleMessages
                .map(function (entry) {
                    const speaker = entry.role === 'user' ? 'You' : 'Laleen EA';
                    return '[' + entry.hhmm + '] ' + speaker + ': ' + entry.content;
                })
                .join('\n\n');

            copyToClipboard(transcript).then(function () {
                if (copyChatTimer) {
                    clearTimeout(copyChatTimer);
                }
                copyChatBtnEl.classList.add('is-copied');
                copyChatBtnEl.innerHTML = '<i class="bx bx-check" aria-hidden="true"></i><span>Copied!</span>';
                copyChatTimer = setTimeout(function () {
                    resetCopyChatBtn();
                    copyChatTimer = null;
                }, 2000);
            }).catch(function () {});
        });
    }

    if (newChatBtnEl) {
        newChatBtnEl.addEventListener('click', function () {
            startNewChat();
        });
    }

    // Hydrate the user's most recent active thread on mount (localStorage with DB fallback)
    (function hydrateOnMount() {
        renderHistoryList();
        const storedId = readStoredThreadId();

        if (storedId && initialActiveThread && Number(initialActiveThread.id) === storedId) {
            applyThreadState(initialActiveThread, initialActiveMessages);
            return;
        }

        if (storedId && threadsList.some(function (t) { return Number(t.id) === storedId; })) {
            loadThread(storedId);
            return;
        }

        if (initialActiveThread && initialActiveThread.id) {
            applyThreadState(initialActiveThread, initialActiveMessages);
            return;
        }

        syncCopyChatState();
        syncAssistantOrbs();
    })();

    document.addEventListener('DOMContentLoaded', function () {
        syncAssistantOrbs();
    });

    window.LaleenAssistantChat = {
        onInlineReveal: function () {
            syncAssistantOrbs();
            scrollToBottom();
            refreshThreadsList();
            if (inputEl) {
                setTimeout(function () { inputEl.focus(); }, 120);
            }
        },
        refreshHistory: refreshThreadsList,
        syncOrbs: syncAssistantOrbs,
    };

    inputEl.addEventListener('input', autoResizeInput);

    inputEl.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && !e.shiftKey) {
            e.preventDefault();
            sendPrompt(inputEl.value);
        }
    });

    formEl.addEventListener('submit', function (e) {
        e.preventDefault();
        sendPrompt(inputEl.value);
    });
})();
</script>
@endif
@endsection
