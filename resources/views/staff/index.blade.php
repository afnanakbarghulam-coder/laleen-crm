@extends('layouts.app')
@section('title', 'Staff Management')

<style>
    .select2-container--open {
        z-index: 1060 !important;
    }

    .team-table thead th {
        font-size: 11.5px;
        text-transform: uppercase;
        letter-spacing: .03em;
        color: var(--luxe-muted);
        border-bottom: 1px solid var(--luxe-border-strong);
    }

    .team-table td {
        vertical-align: middle;
    }

    .team-avatar {
        width: 38px;
        height: 38px;
        border-radius: 50%;
        object-fit: cover;
    }

    .team-name {
        font-weight: 700;
        color: var(--luxe-ink);
    }

    .team-contact a {
        display: block;
        font-size: 12.5px;
        color: var(--luxe-accent);
        text-decoration: none;
    }

    .team-contact .phone {
        color: var(--luxe-muted);
    }

    .team-rating {
        color: var(--luxe-muted);
        font-size: 12.5px;
    }

    .access-badge {
        font-size: 10.5px;
        font-weight: 700;
        padding: 2px 8px;
        border-radius: 999px;
    }

    .access-badge.admin { background: rgba(168, 82, 74, 0.16); color: #d4948c; }
    .access-badge.manager { background: rgba(185, 142, 163, 0.16); color: #b98ea3; }
    .access-badge.agent { background: rgba(217, 143, 131, 0.14); color: var(--luxe-accent); }
    .access-badge.staff { background: rgba(142, 168, 138, 0.16); color: #b7cdb3; }
    .access-badge.salon_staff { background: rgba(212, 163, 115, 0.18); color: #f3d9a4; border: 1px solid rgba(212, 163, 115, 0.34); }
    .access-badge.user { background: var(--luxe-surface-2); color: var(--luxe-muted); }

    .portal-access-cell {
        display: flex;
        flex-direction: column;
        gap: 5px;
        min-width: 210px;
    }

    .portal-access-top {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 6px;
    }

    .portal-status-pill {
        font-size: 10px;
        font-weight: 700;
        padding: 2px 7px;
        border-radius: 999px;
        letter-spacing: 0.02em;
    }

    .portal-status-pill.is-active {
        background: rgba(110, 231, 183, 0.13);
        color: #6ee7b7;
        border: 1px solid rgba(110, 231, 183, 0.32);
    }

    .portal-status-pill.is-disabled {
        background: rgba(253, 164, 175, 0.13);
        color: #fda4af;
        border: 1px solid rgba(253, 164, 175, 0.34);
    }

    .portal-login-email {
        font-size: 11.5px;
        color: #cbb8b0;
        word-break: break-all;
    }

    .portal-access-controls {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
        margin-top: 2px;
    }

    .portal-switch-wrap {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        font-size: 11px;
        color: #b8a29a;
        margin: 0;
        cursor: pointer;
    }

    .portal-switch-wrap .form-check-input {
        margin: 0;
        cursor: pointer;
    }

    .portal-mini-btn {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        padding: 3px 9px;
        border-radius: 999px;
        font-size: 11px;
        font-weight: 600;
        border: 1px solid rgba(229, 184, 168, 0.28);
        background: rgba(229, 184, 168, 0.08);
        color: #f3dfd7;
        cursor: pointer;
        transition: all 0.14s ease;
    }

    .portal-mini-btn:hover {
        background: rgba(229, 184, 168, 0.18);
        border-color: #d98f83;
        color: #fff;
    }

    .portal-create-btn {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 4px 11px;
        border-radius: 999px;
        font-size: 11.5px;
        font-weight: 700;
        border: none;
        background: linear-gradient(135deg, #d98f83, #c19a8c);
        color: #1c110f;
        cursor: pointer;
        width: fit-content;
        transition: filter 0.14s ease;
    }

    .portal-create-btn:hover { filter: brightness(1.06); }

    .staff-quick-add-row td {
        background: rgba(217, 143, 131, 0.06);
        vertical-align: middle;
        padding-top: 6px;
        padding-bottom: 6px;
    }

    .staff-quick-add-row input, .staff-quick-add-row select {
        min-width: 100px;
    }

    .staff-toast-container {
        position: fixed;
        top: 16px;
        right: 16px;
        z-index: 2000;
    }

    .staff-toast {
        background: #241e1c;
        border: 1px solid rgba(217, 143, 131, 0.24);
        color: #e9dfda;
        border-radius: 8px;
        padding: 10px 16px;
        margin-bottom: 8px;
        font-size: 13px;
        box-shadow: 0 4px 14px rgba(0,0,0,.3);
    }

    .staff-toast.error {
        border-color: rgba(168, 82, 74, 0.5);
        color: #e79a91;
    }

    /* HR Resolution Full-Width Expandable Corrective Action Editor */
    .hr-corrective-fullwrap {
        width: 100%;
        margin-top: 10px;
        padding-top: 10px;
        border-top: 1px solid rgba(255, 255, 255, 0.08);
    }

    .hr-corrective-textarea {
        width: 100%;
        min-height: 84px;
        resize: vertical;
        line-height: 1.5;
        font-size: 0.82rem;
        border-radius: 8px;
        background: rgba(16, 12, 11, 0.65) !important;
        border: 1px solid rgba(229, 184, 168, 0.2) !important;
        color: #f5efea !important;
        transition: border-color 0.15s ease, height 0.14s ease;
    }

    .hr-corrective-textarea:focus {
        border-color: rgba(212, 163, 115, 0.52) !important;
        box-shadow: 0 0 0 2px rgba(212, 163, 115, 0.12) !important;
    }

    .hr-corrective-textarea.is-expanded {
        min-height: 260px;
    }

    .hr-corrective-expand-btn {
        background: rgba(255, 255, 255, 0.04);
        border: 1px solid rgba(255, 255, 255, 0.12);
        border-radius: 999px;
        color: #b8a29a;
        font-size: 0.7rem;
        font-weight: 500;
        line-height: 1;
        padding: 3px 9px;
        cursor: pointer;
        transition: color 0.15s ease, border-color 0.15s ease, background 0.15s ease;
    }

    .hr-corrective-expand-btn:hover,
    .hr-corrective-expand-btn.is-active {
        color: #f8efe6;
        border-color: rgba(212, 163, 115, 0.45);
        background: rgba(212, 163, 115, 0.14);
    }

    .severity-badge, .status-badge, .ack-badge {
        font-size: 10.5px;
        font-weight: 700;
        padding: 2px 8px;
        border-radius: 999px;
        white-space: nowrap;
    }

    .severity-badge.low { background: rgba(142, 168, 138, 0.16); color: #b7cdb3; }
    .severity-badge.medium { background: rgba(217, 172, 89, 0.18); color: #e0b96b; }
    .severity-badge.high { background: rgba(168, 82, 74, 0.16); color: #d4948c; }
    .status-badge.open { background: rgba(168, 82, 74, 0.16); color: #d4948c; }
    .status-badge.resolved { background: rgba(142, 168, 138, 0.16); color: #b7cdb3; }
    .status-badge.pending-review { background: rgba(217, 172, 89, 0.14); color: #d9b677; }
    .hr-admin-only-badge {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        font-size: 10px;
        font-weight: 600;
        letter-spacing: 0.04em;
        text-transform: uppercase;
        padding: 2px 8px;
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.04);
        border: 1px solid rgba(255, 255, 255, 0.09);
        color: #9e8c84;
        white-space: nowrap;
    }
    .hr-readonly-empty {
        padding: 12px 14px;
        border-radius: 8px;
        border: 1px solid rgba(255, 255, 255, 0.07);
        background: rgba(20, 16, 14, 0.32);
    }
    .ack-badge.y { background: rgba(142, 168, 138, 0.16); color: #b7cdb3; }
    .ack-badge.n { background: var(--luxe-surface-2); color: var(--luxe-muted); }

    .ref-badge {
        font-family: monospace;
        font-size: 11.5px;
        font-weight: 700;
        color: var(--luxe-accent);
        background: rgba(217, 143, 131, 0.1);
        padding: 2px 6px;
        border-radius: 4px;
        white-space: nowrap;
    }

    .ref-badge-action {
        cursor: pointer;
        border: 1px solid rgba(217, 143, 131, 0.25);
        transition: all .15s ease;
        display: inline-flex;
        align-items: center;
        gap: 4px;
    }

    .ref-badge-action:hover {
        background: rgba(217, 143, 131, 0.22);
        border-color: var(--luxe-accent);
        color: #f2e6e2;
    }

    .client-picker {
        position: relative;
    }

    .client-picker-results {
        position: absolute;
        top: 100%;
        left: 0;
        right: 0;
        z-index: 60;
        background: #241e1c;
        border: 1px solid rgba(217, 143, 131, 0.24);
        border-radius: 6px;
        max-height: 220px;
        overflow-y: auto;
        margin-top: 2px;
        box-shadow: 0 4px 14px rgba(0, 0, 0, .35);
    }

    .client-picker-result {
        padding: 6px 10px;
        cursor: pointer;
        font-size: 12.5px;
        color: #e9dfda;
    }

    .client-picker-result:hover {
        background: rgba(217, 143, 131, 0.12);
    }

    .client-picker-result .cpr-phone {
        color: var(--luxe-muted);
        font-size: 11px;
        margin-left: 4px;
    }

    .staff-tagselect {
        position: relative;
        min-width: 170px;
    }

    .staff-tagselect-control {
        min-height: 31px;
        border: 1px solid var(--luxe-border-strong);
        border-radius: 6px;
        background: var(--luxe-surface-2);
        padding: 3px 8px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 4px;
        cursor: pointer;
    }

    .staff-tagselect-control i {
        color: var(--luxe-muted);
        font-size: 16px;
        flex-shrink: 0;
    }

    .staff-tagselect-chips {
        display: flex;
        flex-wrap: wrap;
        gap: 4px;
        flex: 1;
    }

    .staff-tagselect-placeholder {
        color: var(--luxe-muted);
        font-size: 12.5px;
    }

    .staff-tag-chip {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        background: rgba(217, 143, 131, 0.16);
        color: var(--luxe-accent);
        border-radius: 999px;
        padding: 1px 6px 1px 9px;
        font-size: 11.5px;
        font-weight: 700;
        white-space: nowrap;
    }

    .staff-tag-remove {
        background: none;
        border: none;
        color: inherit;
        line-height: 1;
        font-size: 14px;
        cursor: pointer;
        padding: 0;
        opacity: .7;
    }

    .staff-tag-remove:hover {
        opacity: 1;
    }

    .staff-tagselect-dropdown {
        position: absolute;
        top: 100%;
        left: 0;
        right: 0;
        z-index: 60;
        background: #241e1c;
        border: 1px solid rgba(217, 143, 131, 0.24);
        border-radius: 6px;
        margin-top: 2px;
        padding: 6px;
        box-shadow: 0 4px 14px rgba(0, 0, 0, .35);
        min-width: 200px;
    }

    .staff-tagselect-options {
        max-height: 180px;
        overflow-y: auto;
        margin-top: 6px;
    }

    .staff-tagselect-option {
        display: flex;
        align-items: center;
        gap: 6px;
        padding: 5px 6px;
        border-radius: 4px;
        cursor: pointer;
        font-size: 12.5px;
        color: #e9dfda;
    }

    .staff-tagselect-option:hover {
        background: rgba(217, 143, 131, 0.12);
    }

    .staff-tagselect-option input[type="checkbox"] {
        margin: 0;
    }

    .staff-tagselect-empty {
        padding: 8px;
        color: var(--luxe-muted);
        font-size: 12px;
    }

    /* Searchable Service Combobox (Dark Laleen Ops Modal Theme) */
    .svc-combobox {
        position: relative;
        width: 100%;
    }

    .svc-combobox-control {
        position: relative;
        display: flex;
        align-items: center;
        background: var(--luxe-surface-2, #1b1615);
        border: 1px solid var(--luxe-border-strong, rgba(217, 143, 131, 0.28));
        border-radius: 6px;
        transition: border-color 0.15s ease, box-shadow 0.15s ease;
    }

    .svc-combobox.is-open .svc-combobox-control,
    .svc-combobox-control:focus-within {
        border-color: rgba(217, 143, 131, 0.62);
        box-shadow: 0 0 0 2px rgba(217, 143, 131, 0.14);
    }

    .svc-combobox.is-invalid .svc-combobox-control {
        border-color: rgba(244, 63, 94, 0.72);
        box-shadow: 0 0 0 2px rgba(244, 63, 94, 0.15);
    }

    .svc-combobox-input {
        width: 100%;
        background: transparent !important;
        border: none !important;
        box-shadow: none !important;
        color: #f2e6e2 !important;
        font-size: 0.9rem;
        padding: 0.48rem 56px 0.48rem 0.78rem;
        outline: none;
        line-height: 1.4;
    }

    .svc-combobox.is-sm .svc-combobox-input {
        font-size: 0.82rem;
        padding: 0.28rem 48px 0.28rem 0.55rem;
    }

    .svc-combobox-input::placeholder {
        color: var(--luxe-muted, #a7928b);
    }

    .svc-combobox-actions {
        position: absolute;
        right: 6px;
        top: 50%;
        transform: translateY(-50%);
        display: inline-flex;
        align-items: center;
        gap: 2px;
    }

    .svc-combobox-clear,
    .svc-combobox-toggle {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 24px;
        height: 24px;
        border: none;
        background: transparent;
        color: var(--luxe-muted, #a7928b);
        border-radius: 999px;
        padding: 0;
        cursor: pointer;
        transition: color 0.14s ease, background 0.14s ease, transform 0.16s ease;
    }

    .svc-combobox-clear {
        font-size: 16px;
        line-height: 1;
    }

    .svc-combobox-clear:hover {
        color: #fda4af;
        background: rgba(244, 63, 94, 0.14);
    }

    .svc-combobox-toggle {
        font-size: 17px;
        line-height: 1;
    }

    .svc-combobox-toggle:hover {
        color: #f2e6e2;
        background: rgba(217, 143, 131, 0.12);
    }

    .svc-combobox.is-open .svc-combobox-toggle {
        transform: rotate(180deg);
        color: #e5b8a8;
    }

    .svc-combobox-menu {
        position: absolute;
        top: calc(100% + 4px);
        left: 0;
        right: 0;
        z-index: 1080;
        background: #211a18;
        border: 1px solid rgba(217, 143, 131, 0.30);
        border-radius: 8px;
        max-height: 15rem; /* max-h-60 */
        overflow-y: auto;
        padding: 4px;
        box-shadow: 0 12px 32px rgba(0, 0, 0, 0.55);
        scrollbar-width: thin;
        scrollbar-color: rgba(217, 143, 131, 0.32) transparent;
    }

    .svc-combobox-menu::-webkit-scrollbar {
        width: 6px;
    }

    .svc-combobox-menu::-webkit-scrollbar-thumb {
        background: rgba(217, 143, 131, 0.30);
        border-radius: 999px;
    }

    .svc-combobox-option {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        padding: 7px 10px;
        border-radius: 6px;
        font-size: 13px;
        color: #e9dfda;
        cursor: pointer;
        user-select: none;
        transition: background 0.1s ease, color 0.1s ease;
    }

    .svc-combobox-option:hover,
    .svc-combobox-option.is-highlighted {
        background: rgba(217, 143, 131, 0.17);
        color: #ffffff;
    }

    .svc-combobox-option.is-selected {
        background: rgba(217, 143, 131, 0.22);
        color: #f8d4cc;
        font-weight: 600;
    }

    .svc-combobox-check {
        color: #e5b8a8;
        font-size: 15px;
        flex-shrink: 0;
    }

    .svc-combobox-group-label {
        font-size: 10px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.08em;
        color: #d4a373;
        padding: 7px 10px 3px;
        margin-top: 3px;
        border-top: 1px solid rgba(255, 255, 255, 0.06);
    }

    .svc-combobox-group-label:first-child {
        border-top: none;
        margin-top: 0;
    }

    .svc-combobox-opt-meta {
        font-size: 11px;
        color: #a7928b;
        white-space: nowrap;
        flex-shrink: 0;
    }

    .svc-multi-chips {
        display: flex;
        flex-wrap: wrap;
        gap: 6px;
        margin-bottom: 6px;
    }

    .svc-chip {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 3px 9px;
        border-radius: 999px;
        font-size: 12px;
        font-weight: 600;
        color: #f8efe6;
        background: rgba(217, 143, 131, 0.16);
        border: 1px solid rgba(229, 184, 168, 0.34);
    }

    .svc-chip-combo {
        background: rgba(212, 163, 115, 0.16);
        border-color: rgba(212, 163, 115, 0.38);
        color: #f4dfc4;
    }

    .svc-chip-freebie {
        background: rgba(110, 231, 183, 0.12);
        border-color: rgba(110, 231, 183, 0.36);
        color: #a7f3d0;
    }

    .svc-chip-tag {
        font-size: 10px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.04em;
        opacity: 0.85;
    }

    .svc-chip-remove {
        border: none;
        background: transparent;
        color: inherit;
        opacity: 0.72;
        padding: 0 2px;
        line-height: 1;
        font-size: 14px;
        cursor: pointer;
    }

    .svc-chip-remove:hover {
        opacity: 1;
    }

    .svc-freebie-section {
        margin-top: 6px;
        padding-top: 6px;
        border-top: 1px dashed rgba(110, 231, 183, 0.24);
    }

    .svc-freebie-heading {
        font-size: 10.5px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.06em;
        color: #6ee7b7;
        margin-bottom: 4px;
    }

    .cmp-autopull-banner {
        display: flex;
        align-items: center;
        gap: 8px;
        padding: 8px 12px;
        border-radius: 8px;
        font-size: 12.5px;
        line-height: 1.4;
        margin-bottom: 12px;
        border: 1px solid rgba(229, 184, 168, 0.22);
        background: rgba(255, 255, 255, 0.03);
        color: #e9dfda;
    }

    .cmp-autopull-banner.is-found {
        border-color: rgba(110, 231, 183, 0.34);
        background: rgba(110, 231, 183, 0.08);
        color: #bbf7d0;
    }

    .cmp-autopull-banner.is-empty {
        border-color: rgba(212, 163, 115, 0.28);
        background: rgba(212, 163, 115, 0.07);
        color: #e8c7a1;
    }

    .svc-combobox-empty {
        padding: 14px 12px;
        text-align: center;
        color: var(--luxe-muted, #a7928b);
        font-size: 12.5px;
    }

    /* ---------------- STAFF WORKSPACE ---------------- */
    .svc-catalog-row {
        display: flex;
        justify-content: space-between;
        align-items: center;
        padding: 7px 8px;
        border-radius: 6px;
        font-size: 13px;
    }

    .svc-catalog-row:hover {
        background: rgba(217, 143, 131, 0.06);
    }

    .svc-catalog-row .meta {
        font-size: 11px;
        color: var(--luxe-muted);
    }

    .svc-cat-header {
        font-weight: 700;
        font-size: 12.5px;
        color: var(--luxe-ink);
        background: rgba(217, 143, 131, 0.06);
        border-radius: 6px;
    }

    .ws-subtab-pane {
        display: none;
    }

    .ws-subtab-pane.active {
        display: block;
    }

    .ws-staff-picker {
        position: relative;
    }

    .ws-staff-trigger {
        display: flex;
        align-items: center;
        gap: 10px;
        padding: 8px 10px;
        background-color: rgba(20, 16, 14, 0.5);
        border: 1px solid var(--luxe-border-strong);
        border-radius: 8px;
        cursor: pointer;
        transition: border-color .15s ease;
    }

    .ws-staff-trigger:hover {
        border-color: rgba(217, 143, 131, 0.5);
    }

    .ws-staff-avatar {
        width: 34px;
        height: 34px;
        border-radius: 50%;
        background: rgba(185, 142, 163, 0.14);
        color: #b98ea3;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 14px;
        font-weight: 700;
        flex-shrink: 0;
    }

    .ws-staff-name {
        font-weight: 700;
        font-size: 13.5px;
        color: var(--luxe-ink);
    }

    .ws-staff-sub {
        font-size: 11.5px;
        color: var(--luxe-muted);
    }

    .ws-staff-panel {
        position: absolute;
        top: calc(100% + 6px);
        left: 0;
        width: 100%;
        min-width: 260px;
        z-index: 1070;
        background: #1c1715;
        border: 1px solid var(--luxe-border-strong);
        border-radius: 10px;
        box-shadow: 0 12px 32px rgba(0, 0, 0, .35);
        padding: 10px;
        max-height: 360px;
        overflow-y: auto;
    }

    .ws-staff-search-wrap {
        position: relative;
        margin-bottom: 6px;
    }

    .ws-staff-search-wrap i {
        position: absolute;
        left: 10px;
        top: 50%;
        transform: translateY(-50%);
        color: var(--luxe-muted);
        font-size: 14px;
    }

    .ws-staff-search-wrap input {
        width: 100%;
        background-color: #241e1c;
        border: 1px solid rgba(217, 143, 131, 0.2);
        border-radius: 6px;
        padding: 6px 10px 6px 30px;
        color: var(--luxe-ink);
        font-size: 13px;
    }

    .ws-staff-search-wrap input:focus {
        outline: none;
        border-color: var(--luxe-accent);
    }

    .ws-staff-row {
        display: flex;
        align-items: center;
        gap: 8px;
        padding: 7px 6px;
        border-radius: 6px;
        cursor: pointer;
        font-size: 13px;
    }

    .ws-staff-row:hover {
        background: rgba(217, 143, 131, 0.08);
    }

    .ws-staff-row.active {
        background: rgba(217, 143, 131, 0.14);
    }

    .ws-staff-row-avatar {
        width: 26px;
        height: 26px;
        border-radius: 50%;
        background: rgba(217, 143, 131, 0.14);
        color: var(--luxe-ink);
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 11.5px;
        font-weight: 700;
        flex-shrink: 0;
    }

    .ws-staff-row-sub {
        font-size: 11px;
        color: var(--luxe-muted);
    }

    .payroll-summary-row {
        cursor: pointer;
        transition: background-color .15s ease;
    }

    .payroll-summary-row:hover {
        background-color: rgba(217, 143, 131, 0.06);
    }

    .payroll-chevron {
        display: inline-block;
        transition: transform .2s ease;
        color: var(--luxe-muted);
    }

    .payroll-summary-row[aria-expanded="true"] .payroll-chevron {
        transform: rotate(90deg);
        color: var(--luxe-accent);
    }

    .payroll-detail-row > td {
        background: rgba(20, 16, 14, 0.45);
        border-bottom: 1px solid var(--luxe-border-strong);
    }

    .payroll-subcard {
        border: 1px solid rgba(217, 143, 131, 0.16);
        border-radius: 10px;
        background: rgba(36, 30, 28, 0.65);
        padding: 12px 14px;
        height: 100%;
    }

    .btn-download-notice {
        background: rgba(217, 143, 131, 0.14) !important;
        border: 1px solid var(--luxe-accent, #d98f83) !important;
        color: #f2e6e2 !important;
        font-weight: 600;
        padding: 5px 14px;
        border-radius: 999px;
        transition: all .2s ease;
    }

    .btn-download-notice:hover,
    .btn-download-notice:focus {
        background: var(--luxe-accent, #d98f83) !important;
        border-color: var(--luxe-accent, #d98f83) !important;
        color: #241a16 !important;
        transform: translateY(-1px);
        box-shadow: 0 4px 14px rgba(217, 143, 131, 0.28);
    }

    /* ---------------- HR & DISCIPLINARY MINIMALISTIC POLISH ---------------- */
    #hr-subpane-complaints {
        --cmp-surface: rgba(255, 255, 255, 0.022);
        --cmp-hairline: rgba(255, 255, 255, 0.07);
        --cmp-hairline-strong: rgba(255, 255, 255, 0.14);
        --cmp-ink: #f8efe6;
        --cmp-muted: #a69189;
        --cmp-accent: #dda29e;
        --cmp-accent-ink: #160f13;
        --cmp-ease: cubic-bezier(0.22, 1, 0.36, 1);
    }

    #hr-subpane-complaints .cmp-num {
        font-variant-numeric: tabular-nums;
    }

    #hr-subpane-complaints .cmp-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 10px 16px;
        margin-bottom: 14px;
    }

    #hr-subpane-complaints .cmp-header-left {
        display: flex;
        align-items: baseline;
        flex-wrap: wrap;
        gap: 4px 14px;
        min-width: 0;
    }

    #hr-subpane-complaints h1.cmp-title {
        font-family: var(--font-serif);
        font-size: 1.5rem;
        font-weight: 600;
        letter-spacing: -0.015em;
        line-height: 1.22;
        color: var(--cmp-ink) !important;
        margin: 0;
    }

    #hr-subpane-complaints .cmp-count-summary {
        font-size: 0.875rem;
        font-weight: 400;
        color: var(--cmp-muted);
        font-variant-numeric: tabular-nums;
        line-height: 1.4;
        margin: 0;
    }

    #hr-subpane-complaints .cmp-btn-primary {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
        height: 36px;
        padding: 0 15px;
        border-radius: 9px;
        border: 1px solid rgba(221, 162, 158, 0.5);
        background: var(--cmp-accent);
        color: var(--cmp-accent-ink);
        font-family: var(--font-sans);
        font-size: 0.875rem;
        font-weight: 600;
        white-space: nowrap;
        cursor: pointer;
        transition: background-color 160ms var(--cmp-ease), border-color 160ms var(--cmp-ease);
    }

    #hr-subpane-complaints .cmp-btn-primary:hover,
    #hr-subpane-complaints .cmp-btn-primary:focus-visible {
        background: #e6b3af;
        border-color: rgba(221, 162, 158, 0.72);
        outline: none;
    }

    #hr-subpane-complaints .cmp-filter-bar {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 10px;
        padding: 10px 14px;
        margin-bottom: 16px;
        border-radius: 10px;
        border: 1px solid var(--cmp-hairline);
        background: var(--cmp-surface);
    }

    #hr-subpane-complaints .cmp-search-wrap {
        position: relative;
        flex: 1 1 200px;
        min-width: 175px;
    }

    #hr-subpane-complaints .cmp-search-icon {
        position: absolute;
        left: 11px;
        top: 50%;
        transform: translateY(-50%);
        font-size: 0.95rem;
        color: var(--cmp-muted);
        pointer-events: none;
    }

    #hr-subpane-complaints .cmp-control {
        height: 36px;
        padding: 0 11px;
        border-radius: 8px;
        border: 1px solid var(--cmp-hairline-strong);
        background: #1b1513;
        color: var(--cmp-ink);
        font-family: var(--font-sans);
        font-size: 0.875rem;
        font-weight: 400;
        font-variant-numeric: tabular-nums;
        line-height: 1.3;
        color-scheme: dark;
        min-width: 0;
        transition: border-color 160ms var(--cmp-ease), background-color 160ms var(--cmp-ease);
    }

    #hr-subpane-complaints .cmp-control::placeholder {
        color: var(--cmp-muted);
        opacity: 0.85;
    }

    #hr-subpane-complaints .cmp-control:hover {
        border-color: rgba(221, 162, 158, 0.34);
    }

    #hr-subpane-complaints .cmp-control:focus {
        outline: none;
        border-color: var(--cmp-accent);
        background: #201917;
    }

    #hr-subpane-complaints .cmp-search-input {
        width: 100%;
        padding-left: 33px;
    }

    #hr-subpane-complaints select.cmp-control {
        padding: 0 28px 0 11px;
        line-height: 34px;
        vertical-align: middle;
        cursor: pointer;
    }

    #hr-subpane-complaints .cmp-branch-select {
        flex: 0 1 146px;
        min-width: 134px;
    }

    #hr-subpane-complaints .cmp-staff-select {
        flex: 0 1 162px;
        min-width: 138px;
    }

    #hr-subpane-complaints .cmp-date-field {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        flex: 0 0 auto;
    }

    #hr-subpane-complaints .cmp-date-label {
        font-size: 0.8125rem;
        font-weight: 500;
        color: var(--cmp-muted);
        text-transform: none;
        letter-spacing: 0;
        margin: 0;
        white-space: nowrap;
    }

    #hr-subpane-complaints .cmp-date-input {
        width: 136px;
    }

    #hr-subpane-complaints .cmp-filter-actions {
        display: inline-flex;
        align-items: center;
        gap: 10px;
        margin-left: auto;
        flex-shrink: 0;
    }

    #hr-subpane-complaints .cmp-btn-apply {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        height: 36px;
        padding: 0 14px;
        border-radius: 8px;
        border: 1px solid var(--cmp-hairline-strong);
        background: rgba(255, 255, 255, 0.045);
        color: var(--cmp-ink);
        font-family: var(--font-sans);
        font-size: 0.875rem;
        font-weight: 500;
        white-space: nowrap;
        cursor: pointer;
        transition: background-color 160ms var(--cmp-ease), border-color 160ms var(--cmp-ease), color 160ms var(--cmp-ease);
    }

    #hr-subpane-complaints .cmp-btn-apply:hover,
    #hr-subpane-complaints .cmp-btn-apply:focus-visible {
        background: rgba(255, 255, 255, 0.085);
        border-color: rgba(221, 162, 158, 0.4);
        color: #ffffff;
        outline: none;
    }

    #hr-subpane-complaints .cmp-reset-link {
        font-size: 0.8125rem;
        font-weight: 500;
        color: var(--cmp-muted);
        text-decoration: none;
        padding: 4px 2px;
        white-space: nowrap;
        transition: color 160ms var(--cmp-ease);
    }

    #hr-subpane-complaints .cmp-reset-link:hover,
    #hr-subpane-complaints .cmp-reset-link:focus-visible {
        color: var(--cmp-ink);
        outline: none;
    }

    #hr-subpane-complaints .cmp-table-bar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        padding: 10px 16px;
        border-bottom: 1px solid var(--cmp-hairline);
        font-size: 0.8125rem;
        color: var(--cmp-muted);
    }

    @media (min-width: 1280px) {
        #hr-subpane-complaints .cmp-filter-bar {
            flex-wrap: nowrap;
        }
    }

    @media (max-width: 767.98px) {
        #hr-subpane-complaints h1.cmp-title {
            font-size: 1.35rem;
        }

        #hr-subpane-complaints .cmp-filter-bar {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 10px;
            padding: 12px;
        }

        #hr-subpane-complaints .cmp-search-wrap,
        #hr-subpane-complaints .cmp-filter-actions {
            grid-column: 1 / -1;
            min-width: 0;
        }

        #hr-subpane-complaints .cmp-branch-select,
        #hr-subpane-complaints .cmp-staff-select {
            width: 100%;
            min-width: 0;
        }

        #hr-subpane-complaints .cmp-date-field {
            flex-direction: column;
            align-items: stretch;
            gap: 4px;
            min-width: 0;
        }

        #hr-subpane-complaints .cmp-date-input {
            width: 100%;
        }

        #hr-subpane-complaints .cmp-filter-actions {
            margin-left: 0;
        }

        #hr-subpane-complaints .cmp-btn-apply {
            flex: 1 1 auto;
        }
    }

    @media (prefers-reduced-motion: reduce) {
        #hr-subpane-complaints *,
        #hr-subpane-complaints *::before,
        #hr-subpane-complaints *::after {
            transition-duration: 0.01ms !important;
        }
    }

    #staff-pane-complaints .hr-filter-bar .form-label {
        font-size: 11px;
        text-transform: uppercase;
        letter-spacing: .04em;
        color: var(--luxe-muted);
        margin-bottom: 3px;
    }

    #staff-pane-complaints .hr-table-card {
        border: 1px solid rgba(217, 143, 131, 0.14) !important;
        border-radius: 12px !important;
        background: rgba(36, 30, 28, 0.5) !important;
        overflow: hidden;
    }

    #staff-pane-complaints .team-table thead th {
        font-size: 11px;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: .04em;
        color: var(--luxe-muted);
        padding: 10px 14px;
        background: rgba(20, 16, 14, 0.35);
        border-bottom: 1px solid rgba(217, 143, 131, 0.16);
    }

    #staff-pane-complaints .team-table > tbody > tr > td {
        padding: 10px 14px;
        font-size: 13px;
        color: var(--luxe-body);
        border-color: rgba(217, 143, 131, 0.1);
    }

    .ded-manual-pill {
        display: inline-flex;
        align-items: center;
        padding: 2px 9px;
        border-radius: 999px;
        font-size: 11px;
        font-weight: 600;
        letter-spacing: 0.02em;
        color: #b8a29a;
        background: rgba(255, 255, 255, 0.055);
        border: 1px solid rgba(255, 255, 255, 0.11);
    }

    .ded-action-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 28px;
        height: 28px;
        border-radius: 8px;
        border: 1px solid rgba(229, 184, 168, 0.16);
        background: transparent;
        color: #b8a29a;
        padding: 0;
        cursor: pointer;
        transition: color 0.14s ease, border-color 0.14s ease, background 0.14s ease;
    }

    .ded-action-btn:hover {
        color: #e5b8a8;
        border-color: rgba(229, 184, 168, 0.45);
        background: rgba(229, 184, 168, 0.1);
    }

    .ded-action-btn.is-danger:hover {
        color: #fda4af;
        border-color: rgba(253, 164, 175, 0.48);
        background: rgba(253, 164, 175, 0.1);
    }

    .sa-modal .modal-content,
    #addDeductionModal .modal-content,
    #createPortalLoginModal .modal-content,
    #resetPortalPasswordModal .modal-content {
        background: #1b1315 !important;
        backdrop-filter: none !important;
        -webkit-backdrop-filter: none !important;
        border: 1px solid rgba(229, 184, 168, 0.22) !important;
        border-radius: 16px !important;
        box-shadow: 0 24px 60px rgba(0, 0, 0, 0.72) !important;
        color: #f8efe6;
    }

    .sa-modal .modal-header,
    #addDeductionModal .modal-header,
    #createPortalLoginModal .modal-header,
    #resetPortalPasswordModal .modal-header {
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        padding: 16px 20px 14px;
    }

    .sa-modal .modal-body,
    #addDeductionModal .modal-body,
    #createPortalLoginModal .modal-body,
    #resetPortalPasswordModal .modal-body {
        padding: 18px 20px;
    }

    .sa-modal .modal-footer,
    #addDeductionModal .modal-footer,
    #createPortalLoginModal .modal-footer,
    #resetPortalPasswordModal .modal-footer {
        border-top: 1px solid rgba(255, 255, 255, 0.06);
        padding: 12px 20px 16px;
    }

    .sa-modal .form-label,
    #addDeductionModal .form-label,
    #createPortalLoginModal .form-label,
    #resetPortalPasswordModal .form-label {
        font-size: 12px;
        font-weight: 600;
        color: #d6c3bc;
        margin-bottom: 5px;
    }

    .sa-modal .form-control,
    .sa-modal .form-select {
        background-color: #130d0f !important;
        border: 1px solid rgba(229, 184, 168, 0.22) !important;
        color: #f8efe6 !important;
        border-radius: 10px;
        color-scheme: dark;
    }

    .sa-modal .form-select {
        padding-right: 2.25rem !important;
        white-space: nowrap;
    }

    .sa-modal .form-control:focus,
    .sa-modal .form-select:focus {
        border-color: #d98f83 !important;
        box-shadow: 0 0 0 2px rgba(217, 143, 131, 0.18) !important;
    }

    #addDeductionModal .form-control,
    #addDeductionModal .form-select,
    #createPortalLoginModal .form-control,
    #createPortalLoginModal .form-select,
    #resetPortalPasswordModal .form-control,
    #resetPortalPasswordModal .form-select {
        background-color: #130d0f !important;
        border: 1px solid rgba(229, 184, 168, 0.2) !important;
        color: #f8efe6 !important;
        border-radius: 10px;
    }

    #addDeductionModal .form-control:focus,
    #addDeductionModal .form-select:focus,
    #createPortalLoginModal .form-control:focus,
    #createPortalLoginModal .form-select:focus,
    #resetPortalPasswordModal .form-control:focus,
    #resetPortalPasswordModal .form-select:focus {
        border-color: #d98f83 !important;
        box-shadow: 0 0 0 2px rgba(217, 143, 131, 0.18) !important;
    }

    #addDeductionModal .form-control::placeholder,
    #createPortalLoginModal .form-control::placeholder,
    #resetPortalPasswordModal .form-control::placeholder {
        color: #8f7a73;
    }

    .ded-modal-error {
        padding: 8px 12px;
        border-radius: 10px;
        background: rgba(253, 164, 175, 0.12);
        border: 1px solid rgba(253, 164, 175, 0.36);
        color: #fda4af;
        font-size: 12.5px;
        margin-bottom: 14px;
    }

    /* ---- Laleen Minimal UI: Contracts, Inline Sub-Views & 3-Column Track ---- */
    .laleen-contract-card,
    .laleen-ops-hub-card {
        background: linear-gradient(180deg, rgba(34, 22, 27, 0.92) 0%, rgba(21, 14, 18, 0.96) 100%);
        border: 1px solid rgba(229, 184, 168, 0.14);
        border-radius: 16px;
        padding: 20px 22px 16px;
    }

    .laleen-contract-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 12px;
        padding-bottom: 14px;
        margin-bottom: 10px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
    }

    .laleen-contract-guardrail {
        display: flex;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 10px;
        padding-top: 12px;
        margin-top: 10px;
        border-top: 1px solid rgba(255, 255, 255, 0.06);
        font-size: 12px;
        font-weight: 500;
    }

    .sc-inline-chip {
        display: inline-flex;
        align-items: center;
        padding: 3px 10px;
        border-radius: 999px;
        font-size: 11.5px;
        font-weight: 600;
        background: rgba(229, 184, 168, 0.09);
        color: #e5b8a8;
        border: 1px solid rgba(229, 184, 168, 0.18);
    }

    .sc-btn-rosegold {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 7px 16px;
        border-radius: 999px;
        border: none;
        background: linear-gradient(135deg, #d98f83, #c19a8c);
        color: #1c110f !important;
        font-size: 12.5px;
        font-weight: 700;
        text-decoration: none;
        cursor: pointer;
        transition: filter 0.15s ease;
    }

    .sc-btn-rosegold:hover { filter: brightness(1.06); }

    .sc-btn-ghost {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 6px 13px;
        border-radius: 999px;
        border: 1px solid rgba(229, 184, 168, 0.22);
        background: rgba(255, 255, 255, 0.03);
        color: #f8efe6;
        font-size: 12px;
        font-weight: 600;
        text-decoration: none;
        cursor: pointer;
    }

    .sc-btn-ghost:hover {
        background: rgba(229, 184, 168, 0.1);
        color: #f8efe6;
    }

    .sc-status-badge {
        display: inline-flex;
        align-items: center;
        padding: 3px 10px;
        border-radius: 999px;
        font-size: 11.5px;
        font-weight: 700;
    }

    .sc-status-active {
        background: rgba(110, 231, 183, 0.12);
        color: #6ee7b7;
        border: 1px solid rgba(110, 231, 183, 0.28);
    }

    .sc-status-pending_signature {
        background: rgba(212, 163, 115, 0.14);
        color: #d4a373;
        border: 1px solid rgba(212, 163, 115, 0.32);
    }

    .sc-status-draft {
        background: rgba(184, 162, 154, 0.12);
        color: #b8a29a;
        border: 1px solid rgba(184, 162, 154, 0.24);
    }

    .sc-action-pill {
        display: inline-flex;
        align-items: center;
        padding: 4px 10px;
        border-radius: 999px;
        border: 1px solid rgba(229, 184, 168, 0.2);
        background: rgba(255, 255, 255, 0.03);
        color: #f8efe6;
        font-size: 11.5px;
        font-weight: 600;
        text-decoration: none;
        cursor: pointer;
    }

    .sc-action-pill:hover {
        background: rgba(229, 184, 168, 0.12);
        color: #f8efe6;
    }

    .sc-action-send {
        color: #d4a373;
        border-color: rgba(212, 163, 115, 0.35);
    }

    .sc-action-danger {
        color: #fda4af;
        border-color: rgba(253, 164, 175, 0.28);
    }

    .dir-inline-switch,
    .cp-subnav-bar,
    .hr-subnav-bar {
        display: inline-flex;
        flex-wrap: wrap;
        gap: 8px;
        align-items: center;
    }

    .cp-subnav-bar,
    .hr-subnav-bar {
        padding-bottom: 14px;
        margin-bottom: 18px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        width: 100%;
    }

    .dir-sub-pill,
    .cp-sub-pill,
    .hr-sub-pill {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 6px 15px;
        border-radius: 999px;
        border: 1px solid rgba(229, 184, 168, 0.16);
        background: rgba(34, 22, 27, 0.72);
        color: #b8a29a;
        font-size: 12.5px;
        font-weight: 600;
        cursor: pointer;
        transition: all 0.16s ease;
    }

    .dir-sub-pill:hover,
    .cp-sub-pill:hover,
    .hr-sub-pill:hover {
        color: #f8efe6;
        border-color: rgba(229, 184, 168, 0.3);
        background: rgba(229, 184, 168, 0.1);
    }

    .dir-sub-pill.active,
    .cp-sub-pill.active,
    .hr-sub-pill.active {
        background: linear-gradient(135deg, #d98f83, #c19a8c) !important;
        color: #1c110f !important;
        border-color: rgba(248, 239, 230, 0.24);
        font-weight: 700;
        box-shadow: 0 3px 12px rgba(217, 143, 131, 0.2);
    }

    .ops-hub-stepper {
        display: grid;
        grid-template-columns: repeat(3, 1fr);
        gap: 20px;
        padding: 14px 0 8px;
    }

    @media (max-width: 768px) {
        .ops-hub-stepper { grid-template-columns: 1fr; }
    }

    .ops-hub-step-num {
        display: inline-flex;
        width: 24px;
        height: 24px;
        border-radius: 50%;
        align-items: center;
        justify-content: center;
        background: linear-gradient(135deg, #d98f83, #c19a8c);
        color: #1c110f;
        font-size: 12px;
        font-weight: 800;
        margin-bottom: 8px;
    }

    .laleen-top-pill-wrap .laleen-staff-pill-bar {
        margin-bottom: 0;
    }

    /* Phase 3: Mobile-Only Staff Directory & Complaints Card Lists (< 768px — Desktop untouched) */
    .st-mobile-cards,
    .cmp-mobile-cards {
        display: none;
    }

    @media (max-width: 1023.98px) {
        .dir-inline-switch,
        .hr-subnav-bar {
            display: flex !important;
            width: 100%;
            max-width: 100%;
            min-width: 0;
            flex-wrap: nowrap !important;
            overflow-x: auto;
            overflow-y: hidden;
            -webkit-overflow-scrolling: touch;
            touch-action: pan-x;
            scrollbar-width: none;
            gap: 6px;
            padding-right: 1rem;
        }
        .dir-inline-switch::-webkit-scrollbar,
        .hr-subnav-bar::-webkit-scrollbar {
            display: none;
        }
        .dir-sub-pill,
        .hr-sub-pill {
            flex: 0 0 auto;
            white-space: nowrap;
            min-height: 40px;
        }
    }

    @media (max-width: 767.98px) {
        #dirFilterBtnWrap {
            width: 100%;
            display: grid !important;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 8px !important;
        }
        #dirFilterBtnWrap > button {
            width: 100%;
            min-height: 42px;
            justify-content: center;
        }
        #filterCollapse .form-select,
        #filterCollapse .form-control {
            font-size: 16px !important;
            min-height: 42px;
        }
        #filterCollapse .btn {
            min-height: 42px;
        }

        .st-desktop-table-wrap,
        .cmp-desktop-table-wrap {
            display: none !important;
        }
        .st-mobile-cards,
        .cmp-mobile-cards {
            display: flex;
            flex-direction: column;
            gap: 10px;
            padding: 12px;
        }

        /* Staff Directory Mobile Cards */
        .st-mcard {
            background: linear-gradient(180deg, rgba(34, 22, 27, 0.92) 0%, rgba(21, 14, 18, 0.96) 100%);
            border: 1px solid rgba(229, 184, 168, 0.14);
            border-radius: 14px;
            padding: 13px 14px;
            display: flex;
            flex-direction: column;
            gap: 9px;
        }
        .st-mcard-top {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 8px;
        }
        .st-mcard-ident {
            display: flex;
            align-items: center;
            gap: 10px;
            min-width: 0;
            flex: 1 1 auto;
        }
        .st-mcard-name {
            font-size: 0.94rem;
            font-weight: 700;
            color: #f8efe6;
            line-height: 1.25;
            word-break: break-word;
        }
        .st-mcard-loc {
            font-size: 0.76rem;
            color: #b8a29a;
            margin-top: 2px;
        }
        .st-mcard-badges {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            align-items: center;
        }
        .st-mcard-contact {
            display: flex;
            flex-direction: column;
            gap: 3px;
            font-size: 0.78rem;
            color: #d6c3bc;
            word-break: break-word;
        }
        .st-mcard-contact a {
            color: #e5b8a8;
            text-decoration: none;
        }
        .st-mcard-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            padding-top: 9px;
            border-top: 1px solid rgba(255, 255, 255, 0.06);
        }
        .st-mcard-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 5px;
            flex: 1 1 auto;
            min-height: 38px;
            padding: 6px 11px;
            border-radius: 10px;
            border: 1px solid rgba(229, 184, 168, 0.22);
            background: rgba(255, 255, 255, 0.03);
            color: #f8efe6;
            font-size: 0.78rem;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
        }
        .st-mcard-btn.is-danger {
            flex: 0 0 auto;
            border-color: rgba(244, 63, 94, 0.34);
            color: #fda4af;
            background: rgba(244, 63, 94, 0.08);
        }

        /* Complaints Header, Filters & Mobile Cards */
        .cmp-header {
            flex-direction: column;
            align-items: stretch !important;
            gap: 10px;
        }
        .cmp-btn-primary {
            width: 100%;
            min-height: 44px;
            justify-content: center;
        }
        .cmp-filter-bar {
            display: grid !important;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 8px !important;
            padding: 12px !important;
        }
        .cmp-search-wrap {
            grid-column: 1 / -1;
            width: 100% !important;
            min-width: 0 !important;
        }
        .cmp-branch-select,
        .cmp-staff-select,
        .cmp-search-input,
        .cmp-date-input {
            width: 100% !important;
            min-width: 0 !important;
            min-height: 42px !important;
            height: 42px !important;
            font-size: 16px !important;
        }
        .cmp-date-field {
            width: 100%;
            flex-direction: column;
            align-items: stretch !important;
            gap: 3px !important;
        }
        .cmp-filter-actions {
            grid-column: 1 / -1;
            width: 100%;
            display: flex;
            gap: 8px;
        }
        .cmp-btn-apply {
            flex: 1 1 auto;
            min-height: 42px !important;
            height: 42px !important;
        }
        .cmp-reset-link {
            min-height: 42px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 0 14px;
        }
        .cmp-table-bar-desktop-hint {
            display: none;
        }

        .cmp-mcard {
            background: linear-gradient(180deg, rgba(34, 22, 27, 0.92) 0%, rgba(21, 14, 18, 0.96) 100%);
            border: 1px solid rgba(229, 184, 168, 0.14);
            border-radius: 14px;
            padding: 13px 14px;
            display: flex;
            flex-direction: column;
            gap: 8px;
        }
        .cmp-mcard-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 6px;
        }
        .cmp-mcard-client {
            font-size: 0.94rem;
            font-weight: 700;
            color: #f8efe6;
            line-height: 1.25;
            word-break: break-word;
        }
        .cmp-mcard-meta {
            display: flex;
            flex-wrap: wrap;
            gap: 5px 10px;
            font-size: 0.76rem;
            color: #b8a29a;
        }
        .cmp-mcard-meta strong {
            color: #f2e6e2;
            font-weight: 600;
        }
        .cmp-mcard-summary {
            font-size: 0.81rem;
            line-height: 1.48;
            color: #e5d5ce;
            background: rgba(255, 255, 255, 0.025);
            border-left: 2px solid rgba(221, 162, 158, 0.42);
            border-radius: 0 8px 8px 0;
            padding: 8px 10px;
            word-break: break-word;
        }
        .cmp-mcard-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            padding-top: 8px;
            border-top: 1px solid rgba(255, 255, 255, 0.06);
        }
        .cmp-mcard-resolve-box {
            margin-top: 4px;
            padding: 11px;
            border-radius: 10px;
            background: rgba(14, 9, 11, 0.78);
            border: 1px solid rgba(229, 184, 168, 0.22);
        }
        .sa-modal .modal-body {
            max-height: 75vh;
            overflow-y: auto;
        }
    }
</style>

@section('content')
    <style>
        /* Guaranteed post-theme opaque dark espresso modal styling for Staff Management modals */
        .sa-modal.show {
            opacity: 1 !important;
        }
        .sa-modal .modal-content {
            background: #1b1315 !important;
            background-color: #1b1315 !important;
            backdrop-filter: none !important;
            -webkit-backdrop-filter: none !important;
            opacity: 1 !important;
            border: 1px solid rgba(229, 184, 168, 0.24) !important;
            border-radius: 16px !important;
            box-shadow: 0 28px 70px rgba(0, 0, 0, 0.82) !important;
            color: #f8efe6 !important;
        }
        .sa-modal .modal-header {
            border-bottom: 1px solid rgba(255, 255, 255, 0.07) !important;
            padding: 16px 20px 14px !important;
            align-items: flex-start !important;
        }
        .sa-modal .modal-header .btn-close {
            position: static !important;
            transform: none !important;
            margin: 2px 0 0 auto !important;
            background-color: transparent !important;
            box-shadow: none !important;
            opacity: 0.72 !important;
        }
        .sa-modal .modal-header .btn-close:hover {
            opacity: 1 !important;
        }
        .sa-modal .modal-body {
            padding: 18px 20px !important;
        }
        .sa-modal .modal-footer {
            border-top: 1px solid rgba(255, 255, 255, 0.07) !important;
            padding: 12px 20px 16px !important;
        }
        .sa-modal .form-label {
            font-size: 12px !important;
            font-weight: 600 !important;
            color: #d6c3bc !important;
            margin-bottom: 5px !important;
        }
        .sa-modal .form-control,
        .sa-modal .form-select {
            background: #130d0f !important;
            background-color: #130d0f !important;
            border: 1px solid rgba(229, 184, 168, 0.24) !important;
            color: #f8efe6 !important;
            border-radius: 10px !important;
            color-scheme: dark;
        }
        .sa-modal .form-select {
            -webkit-appearance: none !important;
            -moz-appearance: none !important;
            appearance: none !important;
            background-image: url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'%3e%3cpath fill='none' stroke='%23e5b8a8' stroke-linecap='round' stroke-linejoin='round' stroke-width='2' d='m2 5 6 6 6-6'/%3e%3c/svg%3e") !important;
            background-repeat: no-repeat !important;
            background-position: right 0.85rem center !important;
            background-size: 12px 10px !important;
            padding: 0.5rem 2.25rem 0.5rem 0.85rem !important;
            line-height: 1.45 !important;
        }
        .sa-modal .form-select option {
            background-color: #130d0f !important;
            color: #f8efe6 !important;
        }
        .sa-modal .form-control:focus,
        .sa-modal .form-select:focus {
            background: #130d0f !important;
            border-color: #d98f83 !important;
            box-shadow: 0 0 0 2px rgba(217, 143, 131, 0.22) !important;
        }
    </style>

    @php
        $currentDirSub = $directorySubView ?? 'directory';
        $currentPayrollSub = $payrollSubView ?? 'contracts';
        $currentShiftsOpsSub = $shiftsOpsSubView ?? 'shifts';
        $currentHrSub = $hrSubView ?? 'complaints';
    @endphp

    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 pt-1 mb-4">
        <div class="laleen-top-pill-wrap">
            @include('staff.partials.top-pill-nav', ['inPlaceTabs' => true, 'activePill' => $activeTab])
        </div>
    </div>

    {{-- ================= 1. DIRECTORY & PROFILES (COMBINES DIRECTORY + WORKSPACE) ================= --}}
    <div id="staff-pane-directory" class="staff-tab-pane {{ $activeTab === 'directory' ? '' : 'd-none' }}">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
            <div class="dir-inline-switch">
                <button type="button" class="dir-sub-pill {{ $currentDirSub === 'directory' ? 'active' : '' }}" data-dir-sub="directory">
                    Team Directory
                </button>
                @moduleEdit('staff_management')
                    <button type="button" class="dir-sub-pill {{ $currentDirSub === 'workspace' ? 'active' : '' }}" data-dir-sub="workspace">
                        Service &amp; Branch Profiles
                    </button>
                @endmoduleEdit
                <button type="button" class="dir-sub-pill {{ $currentDirSub === 'org_chart' ? 'active' : '' }}" data-dir-sub="org_chart">
                    Org Chart
                </button>
            </div>

            <div id="dirFilterBtnWrap" class="d-flex align-items-center gap-2 {{ $currentDirSub === 'directory' ? '' : 'd-none' }}">
                <button class="btn btn-outline-secondary btn-sm" type="button" data-bs-toggle="collapse" data-bs-target="#filterCollapse">
                    <i class="bx bx-filter-alt me-1"></i> Filters
                </button>
                @moduleEdit('staff_management')
                    <button id="globalAddStaffBtn" type="button" class="sc-btn-rosegold" data-bs-toggle="modal" data-bs-target="#addStaffModal" onclick="resetStaffForm()">
                        + Add Staff
                    </button>
                @endmoduleEdit
            </div>
        </div>

        <div id="dir-subpane-directory" class="{{ $currentDirSub === 'directory' ? '' : 'd-none' }}">
        <div class="mb-3">
            <div class="collapse mt-2 {{ request()->hasAny(['branch', 'status', 'search']) ? 'show' : '' }}" id="filterCollapse">
                <div class="card card-body shadow-sm border-0">
                    <form method="GET" action="{{ route('staffs.index') }}">
                        <input type="hidden" name="tab" value="directory">
                        <div class="row g-3 align-items-end">
                            <div class="col-md-3">
                                <label class="form-label">Location</label>
                                <select name="branch" class="form-select">
                                    <option value="">All Locations</option>
                                    <option value="old_airport" {{ request('branch') == 'old_airport' ? 'selected' : '' }}>Old Airport</option>
                                    <option value="wakrah" {{ request('branch') == 'wakrah' ? 'selected' : '' }}>Al Wakrah</option>
                                    <option value="both" {{ request('branch') == 'both' ? 'selected' : '' }}>Both Branches</option>
                                    <option value="remote" {{ request('branch') == 'remote' ? 'selected' : '' }}>Remote</option>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label">Status</label>
                                <select name="status" class="form-select">
                                    <option value="">All</option>
                                    <option value="present" {{ request('status') == 'present' ? 'selected' : '' }}>Present</option>
                                    <option value="on-leave" {{ request('status') == 'on-leave' ? 'selected' : '' }}>On Leave</option>
                                    <option value="sick" {{ request('status') == 'sick' ? 'selected' : '' }}>Sick</option>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">Search team members</label>
                                <input type="text" name="search" class="form-control" value="{{ request('search') }}" placeholder="Name, email or phone">
                            </div>
                            <div class="col-md-2 d-flex gap-2">
                                <button type="submit" class="btn btn-primary w-100">Apply</button>
                                <a href="{{ route('staffs.index', ['tab' => 'directory']) }}" class="btn btn-secondary w-100">Reset</a>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="table-responsive st-desktop-table-wrap">
                <table class="table team-table align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th>Contact</th>
                            <th>Portal Access</th>
                            <th>Rating</th>
                            <th>Status</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($staff as $member)
                            <tr>
                                <td>
                                    <div class="d-flex align-items-center gap-2">
                                        @include('partials.avatar', [
                                            'src' => $member->profile_picture,
                                            'name' => $member->name,
                                            'size' => 38,
                                        ])
                                        <div>
                                            <div class="team-name">{{ $member->name }}</div>
                                            <div class="text-muted small">{{ $member->location_label }}</div>
                                        </div>
                                    </div>
                                </td>
                                <td class="team-contact">
                                    @if ($member->email)
                                        <a href="mailto:{{ $member->email }}">{{ $member->email }}</a>
                                    @endif
                                    @if ($member->phone)
                                        <span class="phone">{{ $member->phone }}</span>
                                    @endif
                                    @if (!$member->email && !$member->phone)
                                        <span class="text-muted">—</span>
                                    @endif
                                </td>
                                <td data-portal-cell="{{ $member->id }}">
                                    @php
                                        $linkedUser = $member->user;
                                        $portalRoleText = $linkedUser
                                            ? ($linkedUser->role === 'agent' ? 'Chat Agent' : $linkedUser->roleBadgeLabel())
                                            : null;
                                        $portalAdditionalRoles = $linkedUser ? $linkedUser->additionalRoles() : [];
                                    @endphp
                                    @if ($linkedUser)
                                        <div class="d-flex align-items-center flex-wrap gap-2">
                                            <span class="portal-status-pill {{ $linkedUser->is_active ? 'is-active' : 'is-disabled' }}"
                                                data-portal-status-badge="{{ $member->id }}"
                                                title="{{ $linkedUser->email }}">
                                                {{ $portalRoleText }} &middot; {{ $linkedUser->is_active ? 'Active' : 'Disabled' }}
                                            </span>
                                            @foreach ($portalAdditionalRoles as $extraRole)
                                                <span class="badge rounded-pill" style="background: rgba(229,184,168,0.1); color: #e5b8a8; border: 1px dashed rgba(229,184,168,0.3); font-size: 10.5px; font-weight: 600;">
                                                    + {{ $extraRole === 'agent' ? 'Chat Agent' : \App\Models\User::roleLabel($extraRole) }}
                                                </span>
                                            @endforeach
                                            @if ($isAdminViewer)
                                                <button type="button"
                                                    class="portal-mini-btn"
                                                    onclick="openManageAccessModal({{ $linkedUser->id }})">
                                                    Manage
                                                </button>
                                            @endif
                                        </div>
                                    @else
                                        @if ($isAdminViewer)
                                            <button type="button"
                                                class="portal-create-btn"
                                                onclick="openAddLoginModal({ mode: 'existing_staff', staffId: {{ $member->id }} })">
                                                <i class="bx bx-plus"></i> Grant Access
                                            </button>
                                        @else
                                            <span class="text-muted small">No portal login</span>
                                        @endif
                                    @endif
                                </td>
                                <td class="team-rating">No reviews yet</td>
                                <td>
                                    @php $todayOff = $member->timeOffs->first(fn ($t) => $t->coversDate(now())); @endphp
                                    @if ($todayOff)
                                        <span class="badge {{ $todayOff->reason === 'sick' ? 'bg-danger' : 'bg-warning' }}">
                                            {{ $todayOff->reason === 'sick' ? 'Sick' : ($todayOff->reason === 'unpaid' ? 'Unpaid leave' : ($todayOff->reason === 'other' ? 'Time off' : 'On leave')) }}
                                        </span>
                                    @else
                                        <span class="badge bg-success">Present</span>
                                    @endif
                                    @if (!$member->bookable)
                                        <span class="badge bg-light text-dark border">Not bookable</span>
                                    @endif
                                </td>
                                <td class="text-end">
                                    @moduleEdit('staff_management')
                                        <div class="dropdown">
                                            <button class="btn btn-sm btn-outline-secondary dropdown-toggle" data-bs-toggle="dropdown">
                                                Actions
                                            </button>
                                            <div class="dropdown-menu dropdown-menu-end">
                                                <button type="button" class="dropdown-item edit-btn"
                                                    data-staff='@json($member->makeHidden(["base_salary", "hourly_wage", "commission_rate"]))'
                                                    data-has-access="{{ $member->user ? 1 : 0 }}"
                                                    data-access-role="{{ $member->user->role ?? '' }}"
                                                    data-access-email="{{ $member->user->email ?? '' }}">
                                                    <i class="bx bx-edit-alt me-1"></i> Edit
                                                </button>
                                                @if ($isAdminViewer)
                                                    <button type="button" class="dropdown-item"
                                                        onclick="openStaffDocumentsModal({{ $member->id }}, {{ \Illuminate\Support\Js::from($member->name) }}, {{ \Illuminate\Support\Js::from($member->location_label) }})">
                                                        <i class="bx bx-folder me-1"></i> Documents
                                                    </button>
                                                @endif
                                                <form action="{{ route('staffs.destroy', $member->id) }}" method="POST"
                                                    onsubmit="return confirm('Remove this team member?');">
                                                    @csrf @method('DELETE')
                                                    <button class="dropdown-item text-danger" type="submit">
                                                        <i class="bx bx-trash me-1"></i> Remove
                                                    </button>
                                                </form>
                                            </div>
                                        </div>
                                    @else
                                        <span class="text-muted small">—</span>
                                    @endmoduleEdit
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="text-center text-muted py-4">No team members found.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            {{-- Phase 3: Mobile-Only Staff Directory Card List (< 768px — Desktop >= 768px untouched) --}}
            <div class="st-mobile-cards" id="staffDirectoryMobileList" aria-label="Staff directory mobile list">
                @forelse ($staff as $member)
                    @php
                        $mLinkedUser = $member->user;
                        $mPortalRoleText = $mLinkedUser
                            ? ($mLinkedUser->role === 'agent' ? 'Chat Agent' : $mLinkedUser->roleBadgeLabel())
                            : null;
                        $mTodayOff = $member->timeOffs->first(fn ($t) => $t->coversDate(now()));
                        $mIsRemote = ($member->branch === 'remote') || (bool) ($member->is_remote ?? false);
                    @endphp
                    <article class="st-mcard">
                        <div class="st-mcard-top">
                            <div class="st-mcard-ident">
                                @include('partials.avatar', [
                                    'src' => $member->profile_picture,
                                    'name' => $member->name,
                                    'size' => 40,
                                ])
                                <div style="min-width: 0;">
                                    <div class="st-mcard-name">{{ $member->name }}</div>
                                    <div class="st-mcard-loc">
                                        {{ $member->location_label }}
                                        @if ($mPortalRoleText)
                                            &middot; {{ $mPortalRoleText }}
                                        @endif
                                    </div>
                                </div>
                            </div>

                            <div class="d-flex flex-column align-items-end gap-1" style="flex-shrink: 0;">
                                @if ($mTodayOff)
                                    <span class="badge {{ $mTodayOff->reason === 'sick' ? 'bg-danger' : 'bg-warning' }}">
                                        {{ $mTodayOff->reason === 'sick' ? 'Sick' : ($mTodayOff->reason === 'unpaid' ? 'Unpaid leave' : ($mTodayOff->reason === 'other' ? 'Time off' : 'On leave')) }}
                                    </span>
                                @else
                                    <span class="badge bg-success">Present</span>
                                @endif
                            </div>
                        </div>

                        <div class="st-mcard-badges">
                            @if ($mLinkedUser)
                                <span class="portal-status-pill {{ $mLinkedUser->is_active ? 'is-active' : 'is-disabled' }}">
                                    {{ $mPortalRoleText }} &middot; {{ $mLinkedUser->is_active ? 'Active' : 'Disabled' }}
                                </span>
                            @endif
                            @if ($mIsRemote)
                                <span class="badge rounded-pill" style="background: rgba(138, 166, 171, 0.16); color: #a5d8dd; border: 1px solid rgba(138, 166, 171, 0.3);">Remote</span>
                            @endif
                            @if (!$member->bookable)
                                <span class="badge bg-light text-dark border">Not bookable</span>
                            @endif
                        </div>

                        @if ($member->email || $member->phone)
                            <div class="st-mcard-contact">
                                @if ($member->email)
                                    <a href="mailto:{{ $member->email }}"><i class="bx bx-envelope me-1"></i>{{ $member->email }}</a>
                                @endif
                                @if ($member->phone)
                                    <a href="tel:{{ preg_replace('/[^0-9+]/', '', (string) $member->phone) }}"><i class="bx bx-phone me-1"></i>{{ $member->phone }}</a>
                                @endif
                            </div>
                        @endif

                        @moduleEdit('staff_management')
                            <div class="st-mcard-actions">
                                <button type="button" class="st-mcard-btn edit-btn"
                                    data-staff='@json($member->makeHidden(["base_salary", "hourly_wage", "commission_rate"]))'
                                    data-has-access="{{ $member->user ? 1 : 0 }}"
                                    data-access-role="{{ $member->user->role ?? '' }}"
                                    data-access-email="{{ $member->user->email ?? '' }}">
                                    <i class="bx bx-edit-alt"></i> Edit
                                </button>
                                @if ($isAdminViewer && $mLinkedUser)
                                    <button type="button" class="st-mcard-btn" onclick="openManageAccessModal({{ $mLinkedUser->id }})">
                                        <i class="bx bx-shield-quarter"></i> Access
                                    </button>
                                @elseif ($isAdminViewer)
                                    <button type="button" class="st-mcard-btn" onclick="openAddLoginModal({ mode: 'existing_staff', staffId: {{ $member->id }} })">
                                        <i class="bx bx-plus"></i> Login
                                    </button>
                                @endif
                                @if ($isAdminViewer)
                                    <button type="button" class="st-mcard-btn"
                                        onclick="openStaffDocumentsModal({{ $member->id }}, {{ \Illuminate\Support\Js::from($member->name) }}, {{ \Illuminate\Support\Js::from($member->location_label) }})">
                                        <i class="bx bx-folder"></i> Docs
                                    </button>
                                @endif
                                <form action="{{ route('staffs.destroy', $member->id) }}" method="POST" class="m-0"
                                    onsubmit="return confirm('Remove this team member?');">
                                    @csrf @method('DELETE')
                                    <button type="submit" class="st-mcard-btn is-danger" title="Remove" aria-label="Remove {{ $member->name }}">
                                        <i class="bx bx-trash"></i>
                                    </button>
                                </form>
                            </div>
                        @endmoduleEdit
                    </article>
                @empty
                    <div class="text-center text-muted py-4">No team members found.</div>
                @endforelse
            </div>
        </div>
        </div>

        {{-- Inline Service & Branch Profiles (Workspace) inside Directory & Profiles --}}
        <div id="dir-subpane-workspace" class="{{ $currentDirSub === 'workspace' ? '' : 'd-none' }}">
            @moduleEdit('staff_management')
            <div class="row g-3">
                <div class="col-md-4 col-lg-3">
                    <div class="ws-staff-picker" id="wsStaffPicker">
                        <label class="form-label small text-muted mb-1">Select staff member</label>
                        <div class="ws-staff-trigger" id="wsStaffTrigger">
                            <div class="ws-staff-avatar" id="wsStaffAvatar">?</div>
                            <div class="flex-grow-1">
                                <div class="ws-staff-name" id="wsStaffName">Select a team member</div>
                                <div class="ws-staff-sub" id="wsStaffSub">Click to search</div>
                            </div>
                            <i class="bx bx-chevron-down"></i>
                        </div>

                        <div class="ws-staff-panel d-none" id="wsStaffPanel">
                            <div class="ws-staff-search-wrap">
                                <i class="bx bx-search"></i>
                                <input type="text" id="wsStaffSearch" placeholder="Search team members">
                            </div>
                            <div id="wsStaffResults" class="ws-staff-results"></div>
                        </div>
                    </div>
                </div>

                <div class="col-md-8 col-lg-9">
                    <div id="wsNoStaffNotice" class="alert alert-light border small {{ $selectedWorkspaceStaffId ? 'd-none' : '' }}">
                        No team members yet — add one from Staff Directory first.
                    </div>

                    <form method="POST" id="wsForm" class="{{ $selectedWorkspaceStaffId ? '' : 'd-none' }}">
                        @csrf
                        <input type="hidden" name="_method" value="PUT">

                        <div class="d-flex gap-2 mb-3">
                            <button type="button" class="ws-subtab-btn btn btn-sm btn-dark" data-ws-pane="services">Services <span class="badge rounded-pill" id="wsServiceCount">0</span></button>
                            <button type="button" class="ws-subtab-btn btn btn-sm btn-outline-secondary" data-ws-pane="location">Location</button>
                            <button type="button" class="ws-subtab-btn btn btn-sm btn-outline-secondary" data-ws-pane="settings">Settings</button>
                        </div>

                        <!-- SERVICES -->
                        <div class="ws-subtab-pane active" id="ws-services">
                            <h6 class="fw-bold">Services</h6>
                            <p class="text-muted small">Choose the services this team member provides. This controls who shows up as available on the booking calendar.</p>

                            <input type="text" id="wsServiceSearch" class="form-control form-control-sm mb-2" placeholder="Search services">

                            <div class="svc-catalog-row svc-cat-header">
                                <label class="mb-0 flex-grow-1"><input type="checkbox" id="wsAllServices" class="form-check-input me-2">All services</label>
                            </div>

                            <div id="wsServiceList" style="max-height:360px; overflow-y:auto;">
                                @foreach ($categories as $cat)
                                    <div class="svc-cat-block" data-cat-name="{{ strtolower($cat->name) }}">
                                        <div class="svc-catalog-row svc-cat-header mt-2">
                                            <label class="mb-0 flex-grow-1">
                                                <input type="checkbox" class="form-check-input me-2 ws-cat-checkbox" data-cat="{{ $cat->id }}">
                                                {{ $cat->name }} <span class="text-muted">({{ $cat->services->count() }})</span>
                                            </label>
                                        </div>
                                        @foreach ($cat->services as $svc)
                                            <div class="svc-catalog-row" data-svc-name="{{ strtolower($svc->name) }}" data-cat="{{ $cat->id }}">
                                                <label class="mb-0 flex-grow-1">
                                                    <input type="checkbox" name="service_ids[]" value="{{ $svc->id }}" class="form-check-input me-2 ws-svc-checkbox" data-cat="{{ $cat->id }}">
                                                    {{ $svc->name }}
                                                    <span class="meta">{{ $svc->duration }}min</span>
                                                </label>
                                                <span>{{ number_format($svc->price, 2) }} QAR</span>
                                            </div>
                                        @endforeach
                                    </div>
                                @endforeach

                                @php $wsUncategorized = $services->whereNull('category_id'); @endphp
                                @if ($wsUncategorized->count())
                                    <div class="svc-cat-block" data-cat-name="uncategorized">
                                        <div class="svc-catalog-row svc-cat-header mt-2">
                                            <span>Uncategorized</span>
                                        </div>
                                        @foreach ($wsUncategorized as $svc)
                                            <div class="svc-catalog-row" data-svc-name="{{ strtolower($svc->name) }}">
                                                <label class="mb-0 flex-grow-1">
                                                    <input type="checkbox" name="service_ids[]" value="{{ $svc->id }}" class="form-check-input me-2 ws-svc-checkbox">
                                                    {{ $svc->name }}
                                                    <span class="meta">{{ $svc->duration }}min</span>
                                                </label>
                                                <span>{{ number_format($svc->price, 2) }} QAR</span>
                                            </div>
                                        @endforeach
                                    </div>
                                @endif
                            </div>
                        </div>

                        <!-- LOCATION -->
                        <div class="ws-subtab-pane" id="ws-location">
                            <h6 class="fw-bold">Location</h6>
                            <p class="text-muted small">Which branch does this team member work from?</p>

                            <select name="branch" id="wsBranch" class="form-select" style="max-width: 320px;" required>
                                <option value="old_airport">Old Airport</option>
                                <option value="wakrah">Al Wakrah</option>
                                <option value="both">Both Branches</option>
                                <option value="remote">Remote</option>
                            </select>
                        </div>

                        <!-- SETTINGS -->
                        <div class="ws-subtab-pane" id="ws-settings">
                            <h6 class="fw-bold">Settings</h6>
                            <p class="text-muted small">Calendar bookability</p>

                            <div class="form-check form-switch mb-3">
                                <input class="form-check-input" type="checkbox" name="bookable" id="wsBookable" value="1">
                                <label class="form-check-label" for="wsBookable">
                                    Bookable on the calendar
                                    <div class="text-muted small">Turn off for staff who don't provide services directly (e.g. receptionists, managers)</div>
                                </label>
                            </div>

                            <div class="alert alert-light border small mb-0">
                                <i class="bx bx-info-circle me-1"></i>
                                Working hours and time off are managed in
                                <a href="{{ route('shifts.index') }}">Scheduled shifts</a>.
                            </div>
                        </div>

                        <div class="mt-3">
                            <button type="submit" class="btn btn-dark">Save Workspace</button>
                        </div>
                    </form>
                </div>
            </div>
            @endmoduleEdit
        </div>

        {{-- Inline Org Chart inside Directory & Profiles --}}
        <div id="dir-subpane-org_chart" class="{{ $currentDirSub === 'org_chart' ? '' : 'd-none' }}">
            @include('staff.partials.org-chart-subpane')
        </div>
    </div>

    {{-- ================= 2. CONTRACTS & PAYROLL ================= --}}
    <div id="staff-pane-payroll" class="staff-tab-pane {{ $activeTab === 'payroll' ? '' : 'd-none' }}">
        @if (auth()->user()?->isAdmin())
            <div class="cp-subnav-bar" role="tablist" aria-label="Contracts and Payroll Sub-Navigation">
                <button type="button"
                    class="ui-chip cp-sub-pill {{ $currentPayrollSub === 'contracts' ? 'active' : '' }}"
                    data-cp-sub="contracts">
                    📄 Staff Contracts
                </button>
                <button type="button"
                    class="ui-chip cp-sub-pill {{ $currentPayrollSub === 'payroll' ? 'active' : '' }}"
                    data-cp-sub="payroll">
                    💰 Payroll &amp; Wage Settings
                </button>
            </div>
        @endif

        {{-- Isolated Sub-Tab 1: Staff Contracts (Default Active) --}}
        <div id="cp-subpane-contracts" class="cp-sub-pane {{ $currentPayrollSub === 'contracts' ? '' : 'd-none' }}">
            @include('staff.partials.contracts-section')
        </div>

        @if (auth()->user()?->isAdmin())
        {{-- Isolated Sub-Tab 2: Payroll & Wage Settings (Admin Only) --}}
        <div id="cp-subpane-payroll" class="cp-sub-pane {{ $currentPayrollSub === 'payroll' ? '' : 'd-none' }}">
        <div class="mb-3">
            <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
                <div>
                    <h6 class="fw-bold mb-1">Payroll &amp; Wage Settings</h6>
                    <p class="text-muted small mb-0">Net Salary = Base Salary + Overtime Pay &minus; Deductions. Click any staff row to expand their overtime entries and deductions for the selected date range.</p>
                </div>
                @moduleEdit('staff_management')
                    <div class="d-flex gap-2 align-items-center">
                        <form method="POST" action="{{ route('staff.payroll.post-to-finance') }}" class="m-0">
                            @csrf
                            <input type="hidden" name="payroll_branch" value="{{ $payrollBranch }}">
                            <input type="hidden" name="payroll_from" value="{{ $payrollFrom->format('Y-m-d') }}">
                            <input type="hidden" name="payroll_to" value="{{ $payrollTo->format('Y-m-d') }}">
                            <button type="submit" class="btn btn-outline-success btn-sm">
                                💳 Post Payroll to Finance
                            </button>
                        </form>
                        <button type="button" class="btn btn-primary btn-sm" onclick="openLogOvertimeModal()">
                            <i class="bx bx-plus me-1"></i> Log Overtime
                        </button>
                    </div>
                @endmoduleEdit
            </div>

            <form method="GET" action="{{ route('staffs.index') }}" class="row g-3 align-items-end">
                <input type="hidden" name="tab" value="payroll">
                <div class="col-md-3">
                    <label class="form-label">Branch</label>
                    <select name="payroll_branch" class="form-select">
                        <option value="">Both branches</option>
                        <option value="old_airport" {{ $payrollBranch === 'old_airport' ? 'selected' : '' }}>Old Airport</option>
                        <option value="wakrah" {{ $payrollBranch === 'wakrah' ? 'selected' : '' }}>Al Wakrah</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label">From</label>
                    <input type="date" name="payroll_from" class="form-control" value="{{ $payrollFrom->format('Y-m-d') }}">
                </div>
                <div class="col-md-3">
                    <label class="form-label">To</label>
                    <input type="date" name="payroll_to" class="form-control" value="{{ $payrollTo->format('Y-m-d') }}">
                </div>
                <div class="col-md-3 d-flex gap-2">
                    <button type="submit" class="btn btn-primary w-100">Apply</button>
                    <a href="{{ route('staffs.index', ['tab' => 'payroll']) }}" class="btn btn-outline-secondary w-100">Reset</a>
                </div>
            </form>
        </div>

        <div class="card mb-4">
            <div class="table-responsive">
                <table class="table team-table align-middle mb-0" id="payrollAccordionTable">
                    <thead>
                        <tr>
                            <th>Staff</th>
                            <th class="text-end">Base Salary</th>
                            <th class="text-end">Overtime Hours</th>
                            <th class="text-end">Overtime Pay</th>
                            <th class="text-end">Deductions</th>
                            <th class="text-end">Net Salary</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($payrollRows as $row)
                            @php
                                $rowOtEntries = $row['overtime_entries'] ?? collect();
                                $rowDedEntries = $row['deduction_entries'] ?? collect();
                            @endphp
                            <tr class="payroll-summary-row" data-bs-toggle="collapse" data-bs-target="#payroll-details-{{ $row['staff_id'] }}" aria-expanded="false" aria-controls="payroll-details-{{ $row['staff_id'] }}">
                                <td>
                                    <div class="d-flex align-items-center">
                                        <i class="bx bx-chevron-right payroll-chevron me-2"></i>
                                        <div>
                                            <div class="team-name">{{ $row['name'] }}</div>
                                            <div class="text-muted small">{{ $row['location_label'] ?? ($row['branch'] ? ucwords(str_replace('_', ' ', $row['branch'])) : 'Remote') }}</div>
                                        </div>
                                    </div>
                                </td>
                                <td class="text-end text-nowrap">
                                    QAR {{ number_format($row['base_salary'], 2) }}
                                    @moduleEdit('staff_management')
                                        <button type="button" class="btn btn-sm btn-link text-warning p-0 ms-1"
                                            title="Quick-edit wages &amp; commission"
                                            onclick='event.stopPropagation(); openEditWagesModal({{ $row["staff_id"] }}, @json($row["name"]), {{ (float) $row["base_salary"] }}, {{ (float) $row["commission_rate"] }})'>
                                            <i class="bi bi-pencil-square"></i>
                                        </button>
                                    @endmoduleEdit
                                </td>
                                <td class="text-end">{{ number_format($row['overtime_hours'], 2) }}</td>
                                <td class="text-end">QAR {{ number_format($row['overtime_pay'], 2) }}</td>
                                <td class="text-end text-danger">
                                    - QAR {{ number_format($row['deductions'], 2) }}
                                    @if (!empty($row['unpaid_leave_days']) && $row['unpaid_leave_days'] > 0)
                                        <div class="text-muted" style="font-size: 11px;">incl. {{ $row['unpaid_leave_days'] }}d unpaid leave</div>
                                    @endif
                                </td>
                                <td class="text-end fw-bold">QAR {{ number_format($row['net_salary'], 2) }}</td>
                            </tr>
                            <tr class="collapse payroll-detail-row" id="payroll-details-{{ $row['staff_id'] }}">
                                <td colspan="6" class="p-3">
                                    <div class="row g-3">
                                        <div class="col-lg-6">
                                            <div class="payroll-subcard">
                                                <div class="d-flex justify-content-between align-items-center mb-2">
                                                    <span class="fw-bold small text-uppercase text-muted">
                                                        <i class="bx bx-time-five me-1"></i> Overtime Entries ({{ $payrollFrom->format('d M Y') }} &ndash; {{ $payrollTo->format('d M Y') }})
                                                    </span>
                                                    @moduleEdit('staff_management')
                                                        <button type="button" class="btn btn-xs btn-outline-primary py-0 px-2"
                                                            onclick="openLogOvertimeModal({{ $row['staff_id'] }})">
                                                            <i class="bx bx-plus"></i> Add Overtime
                                                        </button>
                                                    @endmoduleEdit
                                                </div>
                                                @if ($rowOtEntries->count())
                                                    <div class="table-responsive">
                                                        <table class="table table-sm mb-0 align-middle">
                                                            <thead>
                                                                <tr>
                                                                    <th>Date</th>
                                                                    <th class="text-end">Hours</th>
                                                                    <th class="text-end">Rate</th>
                                                                    <th class="text-end">Pay</th>
                                                                    <th>Customer</th>
                                                                    <th>Note</th>
                                                                    <th></th>
                                                                </tr>
                                                            </thead>
                                                            <tbody>
                                                                @foreach ($rowOtEntries as $entry)
                                                                    <tr data-ot-row="{{ $entry->id }}">
                                                                        <td class="text-nowrap">{{ $entry->entry_date->format('d M Y') }}</td>
                                                                        <td class="text-end">{{ number_format($entry->hours, 2) }}</td>
                                                                        <td class="text-end">QAR {{ number_format($entry->effectiveRate(), 2) }}</td>
                                                                        <td class="text-end fw-semibold">QAR {{ number_format($entry->pay(), 2) }}</td>
                                                                        <td class="small">{{ $entry->customer_name ?: '—' }}</td>
                                                                        <td class="small text-muted">{{ $entry->note ?: '—' }}</td>
                                                                        <td class="text-end">
                                                                            @moduleEdit('staff_management')
                                                                                <button type="button" class="btn btn-sm btn-link text-danger p-0"
                                                                                    onclick="deleteOt({{ $entry->id }})" title="Delete overtime entry">
                                                                                    <i class="bi bi-trash"></i>
                                                                                </button>
                                                                            @endmoduleEdit
                                                                        </td>
                                                                    </tr>
                                                                @endforeach
                                                            </tbody>
                                                        </table>
                                                    </div>
                                                @else
                                                    <p class="text-muted small mb-0">No overtime entries for {{ $row['name'] }} in this period.</p>
                                                @endif
                                            </div>
                                        </div>

                                        <div class="col-lg-6">
                                            <div class="payroll-subcard">
                                                <div class="d-flex justify-content-between align-items-center mb-2">
                                                    <span class="fw-bold small text-uppercase text-muted">
                                                        <i class="bx bx-minus-circle me-1"></i> Deductions ({{ $payrollFrom->format('d M Y') }} &ndash; {{ $payrollTo->format('d M Y') }})
                                                    </span>
                                                    <span class="small text-danger fw-semibold">Total: - QAR {{ number_format($row['deductions'], 2) }}</span>
                                                </div>
                                                @if ($rowDedEntries->count())
                                                    <div class="table-responsive">
                                                        <table class="table table-sm mb-0 align-middle">
                                                            <thead>
                                                                <tr>
                                                                    <th>Date</th>
                                                                    <th class="text-end">Amount</th>
                                                                    <th>Reason</th>
                                                                    <th>Complaint Ref</th>
                                                                </tr>
                                                            </thead>
                                                            <tbody>
                                                                @foreach ($rowDedEntries as $deduction)
                                                                    <tr>
                                                                        <td class="text-nowrap">{{ $deduction->deduction_date->format('d M Y') }}</td>
                                                                        <td class="text-end text-danger fw-semibold">- QAR {{ number_format($deduction->amount, 2) }}</td>
                                                                        <td>{{ $deduction->reason }}</td>
                                                                        <td>
                                                                            @if ($deduction->complaint)
                                                                                <span class="ref-badge">{{ $deduction->complaint->reference_number }}</span>
                                                                            @else
                                                                                <span class="ded-manual-pill">Manual</span>
                                                                            @endif
                                                                        </td>
                                                                    </tr>
                                                                @endforeach
                                                            </tbody>
                                                        </table>
                                                    </div>
                                                @else
                                                    <p class="text-muted small mb-0">No deductions recorded for {{ $row['name'] }} in this period.</p>
                                                @endif
                                            </div>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="text-center text-muted py-4">No active staff match this branch filter.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
        </div>
        @endif
    </div>

    {{-- ================= 3. SHIFTS & OPS ACTIONS ================= --}}
    <div id="staff-pane-shifts_ops" class="staff-tab-pane {{ $activeTab === 'shifts_ops' ? '' : 'd-none' }}">
        @include('staff.partials.shifts-ops-subnav', ['inPlaceSubTabs' => true, 'activeSub' => $currentShiftsOpsSub])

        {{-- Isolated Sub-Tab 1: Scheduled Shifts (Default Active) --}}
        <div id="so-subpane-shifts" class="so-sub-pane {{ $currentShiftsOpsSub === 'shifts' ? '' : 'd-none' }}">
            @include('staff.partials.shifts-subpane')
        </div>

        {{-- Isolated Sub-Tab 2: Daily Attendance Log (Branch + Remote) --}}
        <div id="so-subpane-attendance" class="so-sub-pane {{ $currentShiftsOpsSub === 'attendance' ? '' : 'd-none' }}">
            @include('staff.partials.attendance-subpane')
        </div>

        {{-- Isolated Sub-Tab 3: Admin Leave Requests Queue --}}
        @if ($isAdminViewer)
            <div id="so-subpane-leaves" class="so-sub-pane {{ $currentShiftsOpsSub === 'leaves' ? '' : 'd-none' }}">
                @include('staff.partials.leaves-subpane')
            </div>
        @endif
    </div>

    {{-- ================= 4. HR & DISCIPLINARY (COMPLAINTS & DEDUCTIONS) ================= --}}
    <div id="staff-pane-complaints" class="staff-tab-pane {{ $activeTab === 'complaints' ? '' : 'd-none' }}">
        <div class="hr-subnav-bar" role="tablist" aria-label="HR and Disciplinary Sub-Navigation">
            <button type="button"
                class="ui-chip hr-sub-pill {{ $currentHrSub === 'complaints' ? 'active' : '' }}"
                data-hr-sub="complaints">
                📋 Complaints &amp; Feedback
            </button>
            <button type="button"
                class="ui-chip hr-sub-pill {{ $currentHrSub === 'deductions' ? 'active' : '' }}"
                data-hr-sub="deductions">
                💸 Deductions &amp; Penalties
            </button>
        </div>

        {{-- Isolated Sub-Tab 1: Complaints & Feedback (Default Active) --}}
        <div id="hr-subpane-complaints" class="hr-sub-pane {{ $currentHrSub === 'complaints' ? '' : 'd-none' }}">
        @php
            $cmpTotalCount = (int) ($totalComplaintsCount ?? 0);
            $cmpFilteredCount = (int) ($filteredComplaintsCount ?? $complaints->total());
            $cmpBranchOpts = $complaintBranchOptions ?? \App\Models\StaffComplaint::BRANCHES;
            $cmpSelectedBranchLabel = !empty($complaintsBranchFilter)
                ? ($cmpBranchOpts[$complaintsBranchFilter] ?? $complaintsBranchFilter)
                : null;
            $cmpHasNonBranchFilter = (bool) ($complaintsStaffFilter || $complaintsSearch || $complaintsDate || $complaintsFrom || $complaintsTo);
            $cmpHasAnyFilter = (bool) ($complaintsBranchFilter || $cmpHasNonBranchFilter);
            $cmpFilteredNoun = \Illuminate\Support\Str::plural('complaint', $cmpFilteredCount);
            $cmpTotalNoun = \Illuminate\Support\Str::plural('complaint', $cmpTotalCount);

            if (!$cmpHasAnyFilter) {
                $cmpSummaryText = 'Total: ' . number_format($cmpTotalCount) . ' ' . $cmpTotalNoun;
            } elseif ($cmpSelectedBranchLabel && !$cmpHasNonBranchFilter) {
                $cmpSummaryText = $cmpSelectedBranchLabel . ': ' . number_format($cmpFilteredCount) . ' ' . $cmpFilteredNoun . ' (' . number_format($cmpTotalCount) . ' total)';
            } elseif ($cmpSelectedBranchLabel) {
                $cmpSummaryText = $cmpSelectedBranchLabel . ': ' . number_format($cmpFilteredCount) . ' of ' . number_format($cmpTotalCount) . ' total';
            } else {
                $cmpSummaryText = 'Showing ' . number_format($cmpFilteredCount) . ' of ' . number_format($cmpTotalCount) . ' total';
            }

            $cmpTableCountText = $cmpHasAnyFilter
                ? number_format($cmpFilteredCount) . ' of ' . number_format($cmpTotalCount)
                : number_format($cmpTotalCount) . ' ' . $cmpTotalNoun;
        @endphp

        <div class="cmp-header">
            <div class="cmp-header-left">
                <h1 class="cmp-title">Complaints &amp; Feedback</h1>
                <p class="cmp-count-summary" id="complaintsCountSummary">{{ $cmpSummaryText }}</p>
            </div>
            @moduleEdit('staff_management')
                <button type="button" class="cmp-btn-primary" id="openLogComplaintBtn" data-bs-toggle="modal" data-bs-target="#logComplaintModal">
                    <i class="bx bx-plus" aria-hidden="true"></i>
                    <span>Log Complaint</span>
                </button>
            @endmoduleEdit
        </div>

        <form method="GET" action="{{ route('staffs.index') }}" id="complaintsFilterForm" class="cmp-filter-bar">
            <input type="hidden" name="tab" value="complaints">
            @if ($deductionsDate)
                <input type="hidden" name="deductions_date" value="{{ $deductionsDate }}">
            @endif
            @if ($deductionsFrom)
                <input type="hidden" name="deductions_from" value="{{ $deductionsFrom }}">
            @endif
            @if ($deductionsTo)
                <input type="hidden" name="deductions_to" value="{{ $deductionsTo }}">
            @endif

            <div class="cmp-search-wrap">
                <i class="bx bx-search cmp-search-icon" aria-hidden="true"></i>
                <input type="text"
                    name="complaints_search"
                    id="complaintsSearchInput"
                    class="cmp-control cmp-search-input"
                    value="{{ $complaintsSearch }}"
                    placeholder="Search ref # or client"
                    aria-label="Search ref # or client">
            </div>

            <select name="complaints_branch"
                id="complaintsBranchSelect"
                class="cmp-control cmp-branch-select"
                aria-label="Branch">
                <option value="">All branches</option>
                @foreach ($cmpBranchOpts as $branchKey => $branchName)
                    <option value="{{ $branchKey }}" {{ ($complaintsBranchFilter ?? null) === $branchKey ? 'selected' : '' }}>{{ $branchName }}</option>
                @endforeach
            </select>

            <select name="complaints_staff"
                id="complaintsStaffSelect"
                class="cmp-control cmp-staff-select"
                aria-label="Staff member">
                <option value="">All staff</option>
                @foreach ($allStaff as $s)
                    <option value="{{ $s->id }}" {{ $complaintsStaffFilter === $s->id ? 'selected' : '' }}>{{ $s->name }}</option>
                @endforeach
            </select>

            <div class="cmp-date-field">
                <label class="cmp-date-label" for="complaintsFromInput">From</label>
                <input type="date"
                    id="complaintsFromInput"
                    name="complaints_from"
                    class="cmp-control cmp-date-input"
                    value="{{ $complaintsFrom ?: $complaintsDate }}">
            </div>

            <div class="cmp-date-field">
                <label class="cmp-date-label" for="complaintsToInput">To</label>
                <input type="date"
                    id="complaintsToInput"
                    name="complaints_to"
                    class="cmp-control cmp-date-input"
                    value="{{ $complaintsTo ?: $complaintsDate }}">
            </div>

            <div class="cmp-filter-actions">
                <button type="submit" class="cmp-btn-apply" id="complaintsApplyFilterBtn">Apply</button>
                @if ($cmpHasAnyFilter)
                    <a href="{{ route('staffs.index', array_filter(['tab' => 'complaints', 'deductions_date' => $deductionsDate, 'deductions_from' => $deductionsFrom, 'deductions_to' => $deductionsTo])) }}"
                        class="cmp-reset-link"
                        id="complaintsResetFilterLink">Reset</a>
                @endif
            </div>
        </form>

        <div class="card hr-table-card p-0 mb-2">
            <div class="cmp-table-bar">
                <span class="cmp-table-bar-desktop-hint">Click a row to expand</span>
                <span class="cmp-num" id="complaintsTableCount">{{ $cmpTableCountText }}</span>
            </div>
            <div class="table-responsive cmp-desktop-table-wrap">
                <table class="table team-table mb-0" id="complaintsTable">
                    <thead>
                        <tr>
                            <th style="min-width:125px;">Ref #</th>
                            <th style="min-width:140px;">Date &amp; Time</th>
                            <th style="min-width:120px;">Branch</th>
                            <th style="min-width:200px;">Client</th>
                            <th style="min-width:150px;">Service Received</th>
                            <th style="min-width:150px;">Category</th>
                            <th style="min-width:150px;">Staff Involved</th>
                            <th style="min-width:120px;">Deduction</th>
                            <th style="min-width:200px;">What Happened</th>
                            <th style="min-width:130px;"></th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($complaints as $complaint)
                            @php
                                $incidentDeductions = $complaint->deductions ?? collect();
                                $incidentNotices = $complaint->notices ?? collect();
                                $isResolved = $complaint->is_staff_mistake !== null || $incidentNotices->count() > 0;
                                $whatHappenedText = $complaint->what_happened ?: $complaint->description;
                                $clientDisplayName = $complaint->customer->name ?? $complaint->customer_name ?: '—';
                                $paidServices = $complaint->paidServicesReceived();
                                $freebieServices = $complaint->freebieServicesReceived();
                                $serviceDisplayName = $complaint->servicesReceivedSummary();
                                $apptDateDisplay = $complaint->complaint_date->format('d M Y');
                                $noticePayloads = $incidentNotices->map(fn ($n) => array_merge($n->toEditPayload(), [
                                    'client_name' => $clientDisplayName,
                                    'service_received' => $serviceDisplayName,
                                    'appt_date' => $apptDateDisplay,
                                ]))->values();
                            @endphp
                            <tr class="payroll-summary-row" data-entry-row="{{ $complaint->id }}" data-entry='@json($complaint->toEditPayload())'
                                data-bs-toggle="collapse" data-bs-target="#complaint-details-{{ $complaint->id }}" aria-expanded="false" aria-controls="complaint-details-{{ $complaint->id }}">
                                <td>
                                    <div class="d-flex align-items-center">
                                        <i class="bx bx-chevron-right payroll-chevron me-1"></i>
                                        <div>
                                            <span class="ref-badge">{{ $complaint->reference_number }}</span>
                                            @if ($isResolved)
                                                <div class="mt-1"><span class="status-badge resolved">Resolved</span></div>
                                            @else
                                                <div class="mt-1"><span class="status-badge open">Pending HR</span></div>
                                            @endif
                                        </div>
                                    </div>
                                </td>
                                <td>{{ $complaint->complaint_date->format('d M Y') }}<div class="text-muted small">{{ $complaint->timeLabel() }}</div></td>
                                <td>{{ \App\Models\StaffComplaint::BRANCHES[$complaint->branch] ?? $complaint->branch }}</td>
                                <td>{{ $complaint->customer_name }}<div class="text-muted small">{{ $complaint->customer_phone ?: '—' }}</div></td>
                                <td>
                                    @if (empty($paidServices) && empty($freebieServices))
                                        —
                                    @else
                                        <div class="d-flex flex-wrap gap-1 align-items-center">
                                            @foreach ($paidServices as $ps)
                                                <span>{{ $ps['name'] }}@if (!$loop->last || !empty($freebieServices)),@endif</span>
                                            @endforeach
                                            @foreach ($freebieServices as $fs)
                                                <span class="svc-chip svc-chip-freebie" style="padding: 1px 7px; font-size: 11px;">
                                                    {{ $fs['name'] }} <span class="svc-chip-tag">Freebie</span>
                                                </span>
                                            @endforeach
                                        </div>
                                    @endif
                                </td>
                                <td>{{ $complaint->category }}</td>
                                <td class="fw-semibold">{{ $complaint->staffMembers->pluck('name')->implode(', ') ?: '—' }}</td>
                                <td>
                                    @if ($complaint->deduction_applied === 'Y')
                                        <span class="status-badge open">QAR {{ number_format($complaint->deduction_amount, 2) }}</span>
                                    @else
                                        <span class="text-muted small">No</span>
                                    @endif
                                </td>
                                <td>{{ \Illuminate\Support\Str::limit($whatHappenedText, 70) }}</td>
                                <td class="text-end" onclick="event.stopPropagation();">
                                    @moduleEdit('staff_management')
                                        <div class="d-flex gap-1 justify-content-end">
                                            <button type="button" class="btn btn-sm btn-outline-warning" onclick="event.stopPropagation(); openEditComplaintModal({{ $complaint->id }})" title="Edit Incident Details"><i class="bi bi-pencil-square"></i></button>
                                            <button type="button" class="btn btn-sm btn-outline-danger" onclick="event.stopPropagation(); deleteCo({{ $complaint->id }})" title="Delete"><i class="bi bi-trash"></i></button>
                                        </div>
                                    @endmoduleEdit
                                </td>
                            </tr>
                            <tr class="collapse payroll-detail-row" id="complaint-details-{{ $complaint->id }}">
                                <td colspan="10" class="p-3">
                                    <div class="row g-3">
                                        <!-- Section 1 (Left): Full Incident Detail -->
                                        <div class="col-lg-3">
                                            <div class="payroll-subcard">
                                                <div class="d-flex justify-content-between align-items-center mb-3 gap-2">
                                                    <span class="fw-bold small text-uppercase text-muted">
                                                        <i class="bx bx-info-circle me-1"></i> Full Incident Detail
                                                    </span>
                                                    <div class="d-flex align-items-center gap-2">
                                                        <span class="ref-badge">{{ $complaint->reference_number }}</span>
                                                        @moduleEdit('staff_management')
                                                            <button type="button" class="btn btn-sm btn-link text-warning p-0"
                                                                onclick="openEditComplaintModal({{ $complaint->id }})" title="Edit Incident Details">
                                                                <i class="bi bi-pencil-square"></i>
                                                            </button>
                                                        @endmoduleEdit
                                                    </div>
                                                </div>
                                                <div class="small d-flex flex-column gap-2">
                                                    <div class="d-flex justify-content-between border-bottom border-secondary border-opacity-25 pb-1">
                                                        <span class="text-muted">Client</span>
                                                        <span class="fw-semibold text-end">{{ $complaint->customer_name }} <span class="text-muted">({{ $complaint->customer_phone ?: '—' }})</span></span>
                                                    </div>
                                                    <div class="border-bottom border-secondary border-opacity-25 pb-2">
                                                        <div class="text-muted mb-1">Services Received</div>
                                                        @if (!empty($paidServices))
                                                            <div class="d-flex flex-wrap gap-1">
                                                                @foreach ($paidServices as $ps)
                                                                    <span class="svc-chip {{ ($ps['type'] ?? '') === 'combo' ? 'svc-chip-combo' : '' }}" style="padding: 2px 8px; font-size: 11.5px;">
                                                                        {{ $ps['name'] }}
                                                                        @if (!empty($ps['source_label']))
                                                                            <span class="svc-chip-tag">&middot; {{ $ps['source_label'] }}</span>
                                                                        @endif
                                                                    </span>
                                                                @endforeach
                                                            </div>
                                                        @elseif (empty($freebieServices))
                                                            <span class="fw-semibold">—</span>
                                                        @endif
                                                        @if (!empty($freebieServices))
                                                            <div class="svc-freebie-section">
                                                                <div class="svc-freebie-heading">Freebies Included</div>
                                                                <div class="d-flex flex-wrap gap-1">
                                                                    @foreach ($freebieServices as $fs)
                                                                        <span class="svc-chip svc-chip-freebie" style="padding: 2px 8px; font-size: 11.5px;">
                                                                            {{ $fs['name'] }} <span class="svc-chip-tag">Freebie</span>
                                                                        </span>
                                                                    @endforeach
                                                                </div>
                                                            </div>
                                                        @endif
                                                    </div>
                                                    <div class="d-flex justify-content-between border-bottom border-secondary border-opacity-25 pb-1">
                                                        <span class="text-muted">Category</span>
                                                        <span class="fw-semibold text-end">{{ $complaint->category }}</span>
                                                    </div>
                                                    <div class="d-flex justify-content-between border-bottom border-secondary border-opacity-25 pb-1">
                                                        <span class="text-muted">Branch &amp; Date</span>
                                                        <span class="text-end">{{ \App\Models\StaffComplaint::BRANCHES[$complaint->branch] ?? $complaint->branch }} &bull; {{ $complaint->complaint_date->format('d M Y') }}@if ($complaint->complaint_time) &bull; {{ $complaint->timeLabel() }}@endif</span>
                                                    </div>
                                                    <div class="d-flex justify-content-between">
                                                        <span class="text-muted">Staff Involved</span>
                                                        <span class="fw-semibold text-end">{{ $complaint->staffMembers->pluck('name')->implode(', ') ?: '—' }}</span>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- Section 2 (Middle): What Happened, Corrective Action & Manager Feedback -->
                                        <div class="col-lg-4">
                                            <div class="payroll-subcard d-flex flex-column gap-3">
                                                <div>
                                                    <div class="d-flex justify-content-between align-items-center mb-1">
                                                        <span class="fw-bold small text-uppercase text-muted">
                                                            <i class="bx bx-message-square-detail me-1"></i> What Happened
                                                        </span>
                                                        @moduleEdit('staff_management')
                                                            <button type="button" class="btn btn-sm btn-link text-warning p-0"
                                                                onclick="openEditComplaintModal({{ $complaint->id }})" title="Edit What Happened, Corrective Action &amp; Manager Feedback">
                                                                <i class="bi bi-pencil-square"></i>
                                                            </button>
                                                        @endmoduleEdit
                                                    </div>
                                                    <div class="p-2 rounded border border-secondary border-opacity-25 small" style="white-space: pre-wrap; background: rgba(20, 16, 14, 0.35);">{{ $whatHappenedText ?: '—' }}</div>
                                                </div>
                                                <div>
                                                    <div class="fw-bold small text-uppercase text-muted mb-1">
                                                        <i class="bx bx-check-shield me-1"></i> Corrective Action to be taken
                                                    </div>
                                                    <div class="p-2 rounded border border-secondary border-opacity-25 small" style="white-space: pre-wrap; background: rgba(20, 16, 14, 0.35);">{{ $complaint->corrective_action ?: '—' }}</div>
                                                </div>
                                                <div>
                                                    <div class="fw-bold small text-uppercase text-muted mb-1">
                                                        <i class="bx bx-user-voice me-1"></i>
                                                        @if ($complaint->branch === 'wakrah' || $complaint->branch === 'Wakrah' || $complaint->branch === 'Al Wakrah')
                                                            MANAGER FEEDBACK: RHEA
                                                        @elseif ($complaint->branch === 'old_airport' || $complaint->branch === 'Old Airport')
                                                            MANAGER FEEDBACK: AHANA
                                                        @else
                                                            MANAGER FEEDBACK
                                                        @endif
                                                    </div>
                                                    <div class="p-2 rounded border border-secondary border-opacity-25 small" style="white-space: pre-wrap; background: rgba(20, 16, 14, 0.35);">
                                                        @if (!empty($complaint->manager_feedback))
                                                            {{ $complaint->manager_feedback }}
                                                        @else
                                                            <span class="text-muted">— No feedback provided yet.</span>
                                                        @endif
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- Section 3 (Right): HR Resolution (Per-Staff Grid) -->
                                        @php
                                            $canManageHrResolution = (bool) auth()->user()?->isAdmin();
                                        @endphp
                                        <div class="col-lg-5">
                                            @if ($canManageHrResolution)
                                                <div class="payroll-subcard" x-data="{ editMode: {{ $complaint->is_resolved ? 'false' : 'true' }} }">
                                                    <div class="d-flex justify-content-between align-items-center mb-3">
                                                        <span class="fw-bold small text-uppercase text-muted">
                                                            <i class="bx bx-gavel me-1"></i> HR Resolution
                                                        </span>
                                                        <div class="d-flex align-items-center gap-2">
                                                            @if ($complaint->is_resolved)
                                                                <span class="status-badge resolved">Resolved</span>
                                                            @else
                                                                <span class="status-badge open">Action Required</span>
                                                            @endif
                                                            <button type="button" class="btn btn-sm btn-link text-warning p-0"
                                                                x-show="!editMode" x-cloak
                                                                @click="editMode = true; $nextTick(() => window.refreshHrCorrectiveTextareas && window.refreshHrCorrectiveTextareas())"
                                                                title="Edit HR Resolution">
                                                                <i class="bi bi-pencil-square"></i>
                                                            </button>
                                                        </div>
                                                    </div>

                                                    @php
                                                        $initialStaffState = [];
                                                        foreach ($complaint->staff as $staffMember) {
                                                            $staffDed = $incidentDeductions->firstWhere('staff_id', $staffMember->id);
                                                            $staffNotice = $incidentNotices->firstWhere('staff_id', $staffMember->id);
                                                            $hasDed = $staffDed && $staffDed->amount > 0;
                                                            $hasNotice = (bool) $staffNotice;
                                                            $initialStaffState[$staffMember->id] = [
                                                                'mistake' => ($hasDed || $hasNotice || $complaint->is_staff_mistake) ? 'yes' : 'no',
                                                                'deduction' => $hasDed ? 'yes' : 'no',
                                                                'deduction_amount' => $hasDed ? (float) $staffDed->amount : '',
                                                                'notice' => $hasNotice,
                                                                'corrective_action' => $staffNotice ? ($staffNotice->corrective_actions ?? '') : '',
                                                            ];
                                                        }
                                                    @endphp

                                                    <!-- Read-Only Saved State -->
                                                    <div x-show="!editMode" x-cloak>
                                                        <div class="small d-flex flex-column gap-2">
                                                        @forelse ($complaint->staff as $staff)
                                                            @php
                                                                $staffDed = $incidentDeductions->firstWhere('staff_id', $staff->id);
                                                                $staffNotice = $incidentNotices->firstWhere('staff_id', $staff->id);
                                                                $hasDed = $staffDed && $staffDed->amount > 0;
                                                                $hasNotice = (bool) $staffNotice;
                                                                $staffMistake = ($hasDed || $hasNotice || $complaint->is_staff_mistake);
                                                            @endphp
                                                            <div class="p-2 rounded border border-secondary border-opacity-25" style="background: rgba(20, 16, 14, 0.35);">
                                                                <div class="fw-semibold mb-1">{{ $staff->name }}</div>
                                                                <div class="text-muted">
                                                                    Mistake: <span class="fw-semibold {{ $staffMistake ? 'text-warning' : 'text-body' }}">{{ $staffMistake ? 'Yes' : 'No' }}</span>
                                                                    | Deduction: <span class="fw-semibold {{ $hasDed ? 'text-danger' : 'text-body' }}">{{ $hasDed ? 'QAR ' . number_format($staffDed->amount, 2) : 'None' }}</span>
                                                                    | Notice: <span class="fw-semibold {{ $hasNotice ? 'text-info' : 'text-body' }}">{{ $hasNotice ? 'Issued' : 'None' }}</span>
                                                                </div>
                                                                @if ($hasNotice && !empty($staffNotice->corrective_actions))
                                                                    <div class="text-muted mt-1">
                                                                        <span class="d-block mb-1">Corrective Action:</span>
                                                                        <div class="text-body" style="line-height: 1.5; word-break: break-word;">{!! nl2br(e($staffNotice->corrective_actions)) !!}</div>
                                                                    </div>
                                                                @endif
                                                            </div>
                                                        @empty
                                                            <p class="text-muted small mb-0">No staff members attached to this complaint.</p>
                                                        @endforelse

                                                        @if ($incidentNotices->count())
                                                            <div class="mt-1">
                                                                <a href="javascript:void(0)" class="btn btn-sm btn-outline-info w-100"
                                                                    onclick='openViewNoticeModal(@json($complaint->reference_number), @json($noticePayloads))'>
                                                                    <i class="bi bi-file-earmark-text me-1"></i> View Generated Staff Notice{{ $incidentNotices->count() > 1 ? 's (' . $incidentNotices->count() . ')' : '' }}
                                                                </a>
                                                            </div>
                                                        @endif
                                                        </div>
                                                    </div>

                                                    <!-- Interactive Edit Form (Admin Only) -->
                                                    <div x-show="editMode" x-cloak>
                                                        <form action="{{ route('complaints.resolve', $complaint->id) }}" method="POST" x-data="hrResolution(@js($initialStaffState))">
                                                            @csrf
                                                            <div class="d-flex flex-column gap-2 mb-3">
                                                                @forelse ($complaint->staff as $staff)
                                                                    <div class="p-2 rounded border border-secondary border-opacity-25" style="background: rgba(20, 16, 14, 0.35);">
                                                                        <div class="row g-2 align-items-start">
                                                                            <!-- Staff Name -->
                                                                            <div class="col-md-3">
                                                                                <label class="form-label small text-muted mb-1">Staff Member</label>
                                                                                <div class="fw-semibold small pt-1">{{ $staff->name }}</div>
                                                                            </div>

                                                                            <!-- Pillar 1: Staff Mistake -->
                                                                            <div class="col-md-3">
                                                                                <label class="form-label small text-muted mb-1 d-block">Staff Mistake</label>
                                                                                <div class="d-flex gap-2 align-items-center pt-1">
                                                                                    <div class="form-check form-check-inline mb-0 me-1">
                                                                                        <input class="form-check-input" type="radio"
                                                                                            name="staff[{{ $staff->id }}][mistake]"
                                                                                            id="mistakeYes-{{ $complaint->id }}-{{ $staff->id }}"
                                                                                            value="yes"
                                                                                            x-model="staff[{{ $staff->id }}].mistake">
                                                                                        <label class="form-check-label small" for="mistakeYes-{{ $complaint->id }}-{{ $staff->id }}">Yes</label>
                                                                                    </div>
                                                                                    <div class="form-check form-check-inline mb-0">
                                                                                        <input class="form-check-input" type="radio"
                                                                                            name="staff[{{ $staff->id }}][mistake]"
                                                                                            id="mistakeNo-{{ $complaint->id }}-{{ $staff->id }}"
                                                                                            value="no"
                                                                                            x-model="staff[{{ $staff->id }}].mistake">
                                                                                        <label class="form-check-label small" for="mistakeNo-{{ $complaint->id }}-{{ $staff->id }}">No</label>
                                                                                    </div>
                                                                                </div>
                                                                            </div>

                                                                            <!-- Pillar 2: Deduction (strictly shown when Mistake == 'yes') -->
                                                                            <div class="col-md-3" x-show="staff[{{ $staff->id }}].mistake == 'yes'" x-cloak>
                                                                                <label class="form-label small text-muted mb-1 d-block">Deduction</label>
                                                                                <div class="d-flex gap-2 align-items-center pt-1">
                                                                                    <div class="form-check form-check-inline mb-0 me-1">
                                                                                        <input class="form-check-input" type="radio"
                                                                                            name="staff[{{ $staff->id }}][deduction]"
                                                                                            id="dedYes-{{ $complaint->id }}-{{ $staff->id }}"
                                                                                            value="yes"
                                                                                            x-model="staff[{{ $staff->id }}].deduction">
                                                                                        <label class="form-check-label small" for="dedYes-{{ $complaint->id }}-{{ $staff->id }}">Yes</label>
                                                                                    </div>
                                                                                    <div class="form-check form-check-inline mb-0">
                                                                                        <input class="form-check-input" type="radio"
                                                                                            name="staff[{{ $staff->id }}][deduction]"
                                                                                            id="dedNo-{{ $complaint->id }}-{{ $staff->id }}"
                                                                                            value="no"
                                                                                            x-model="staff[{{ $staff->id }}].deduction">
                                                                                        <label class="form-check-label small" for="dedNo-{{ $complaint->id }}-{{ $staff->id }}">No</label>
                                                                                    </div>
                                                                                </div>
                                                                                <div class="mt-2" x-show="staff[{{ $staff->id }}].deduction == 'yes'" x-cloak>
                                                                                    <input type="number" class="form-control form-control-sm"
                                                                                        name="staff[{{ $staff->id }}][deduction_amount]"
                                                                                        x-model="staff[{{ $staff->id }}].deduction_amount"
                                                                                        min="0" step="0.01" placeholder="Amount (QAR)">
                                                                                </div>
                                                                            </div>

                                                                            <!-- Pillar 3: Generate Notice (strictly shown when Mistake == 'yes') -->
                                                                            <div class="col-md-3" x-show="staff[{{ $staff->id }}].mistake == 'yes'" x-cloak>
                                                                                <label class="form-label small text-muted mb-1 d-block">Notice</label>
                                                                                <div class="form-check pt-1 mb-0">
                                                                                    <input class="form-check-input" type="checkbox"
                                                                                        name="staff[{{ $staff->id }}][notice]"
                                                                                        id="noticeChk-{{ $complaint->id }}-{{ $staff->id }}"
                                                                                        value="1"
                                                                                        x-model="staff[{{ $staff->id }}].notice"
                                                                                        @change="if ($event.target.checked) { $nextTick(() => window.autoGrowHrCorrective && window.autoGrowHrCorrective(document.getElementById('hrCorrective-{{ $complaint->id }}-{{ $staff->id }}'))) }">
                                                                                    <label class="form-check-label small" for="noticeChk-{{ $complaint->id }}-{{ $staff->id }}">Generate Notice</label>
                                                                                </div>
                                                                            </div>
                                                                        </div>

                                                                        <!-- Full-Width Expandable Corrective Action Block Underneath the 4-Column Row -->
                                                                        <div class="hr-corrective-fullwrap col-span-full w-full"
                                                                            x-show="staff[{{ $staff->id }}].mistake == 'yes' && staff[{{ $staff->id }}].notice == true"
                                                                            x-cloak>
                                                                            <div class="d-flex justify-content-between align-items-center gap-2 mb-1">
                                                                                <label class="form-label small text-muted mb-0" for="hrCorrective-{{ $complaint->id }}-{{ $staff->id }}">Corrective action to be taken</label>
                                                                                <button type="button"
                                                                                    class="hr-corrective-expand-btn"
                                                                                    data-hr-corrective-expand="hrCorrective-{{ $complaint->id }}-{{ $staff->id }}"
                                                                                    aria-expanded="false">⤢ Expand</button>
                                                                            </div>
                                                                            <textarea
                                                                                class="form-control hr-corrective-textarea w-full resize-y"
                                                                                id="hrCorrective-{{ $complaint->id }}-{{ $staff->id }}"
                                                                                name="staff[{{ $staff->id }}][corrective_action]"
                                                                                x-model="staff[{{ $staff->id }}].corrective_action"
                                                                                rows="3"
                                                                                data-hr-corrective-autogrow
                                                                                placeholder="Write clear corrective steps or coaching points..."></textarea>
                                                                        </div>
                                                                    </div>
                                                                @empty
                                                                    <p class="text-muted small mb-0">No staff members attached to this complaint.</p>
                                                                @endforelse
                                                            </div>

                                                            <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap">
                                                                @if ($incidentNotices->count())
                                                                    <a href="javascript:void(0)" class="btn btn-sm btn-outline-info"
                                                                        onclick='openViewNoticeModal(@json($complaint->reference_number), @json($noticePayloads))'>
                                                                        <i class="bi bi-file-earmark-text me-1"></i> View Notice{{ $incidentNotices->count() > 1 ? 's (' . $incidentNotices->count() . ')' : '' }}
                                                                    </a>
                                                                @else
                                                                    <span></span>
                                                                @endif

                                                                <div class="d-flex gap-2 ms-auto">
                                                                    @if ($complaint->is_resolved)
                                                                        <button type="button" class="btn btn-outline-secondary btn-sm" @click="editMode = false">
                                                                            Cancel
                                                                        </button>
                                                                    @endif
                                                                    @if ($complaint->staff->count())
                                                                        <button type="submit" class="btn btn-primary btn-sm">
                                                                            <i class="bi bi-check2-circle me-1"></i> Save Resolutions
                                                                        </button>
                                                                    @endif
                                                                </div>
                                                            </div>
                                                        </form>
                                                    </div>
                                                </div>
                                            @else
                                                <div class="payroll-subcard">
                                                    <div class="d-flex justify-content-between align-items-center gap-2 flex-wrap mb-3">
                                                        <div class="d-flex align-items-center gap-2 flex-wrap">
                                                            <span class="fw-bold small text-uppercase text-muted">
                                                                <i class="bx bx-gavel me-1"></i> HR Resolution
                                                            </span>
                                                            <span class="hr-admin-only-badge">
                                                                <i class="bi bi-lock" aria-hidden="true"></i> Admin Only
                                                            </span>
                                                        </div>
                                                        @if ($complaint->is_resolved)
                                                            <span class="status-badge resolved">Resolved</span>
                                                        @else
                                                            <span class="status-badge pending-review">Pending</span>
                                                        @endif
                                                    </div>

                                                    @if ($complaint->is_resolved)
                                                        <div class="small d-flex flex-column gap-2">
                                                            @forelse ($complaint->staff as $staff)
                                                                @php
                                                                    $staffDed = $incidentDeductions->firstWhere('staff_id', $staff->id);
                                                                    $staffNotice = $incidentNotices->firstWhere('staff_id', $staff->id);
                                                                    $hasDed = $staffDed && $staffDed->amount > 0;
                                                                    $hasNotice = (bool) $staffNotice;
                                                                    $staffMistake = ($hasDed || $hasNotice || $complaint->is_staff_mistake);
                                                                @endphp
                                                                <div class="p-2 rounded border border-secondary border-opacity-25" style="background: rgba(20, 16, 14, 0.35);">
                                                                    <div class="fw-semibold mb-1">{{ $staff->name }}</div>
                                                                    <div class="text-muted">
                                                                        Mistake: <span class="fw-semibold {{ $staffMistake ? 'text-warning' : 'text-body' }}">{{ $staffMistake ? 'Yes' : 'No' }}</span>
                                                                        | Deduction: <span class="fw-semibold {{ $hasDed ? 'text-danger' : 'text-body' }}">{{ $hasDed ? 'QAR ' . number_format($staffDed->amount, 2) : 'None' }}</span>
                                                                        | Notice: <span class="fw-semibold {{ $hasNotice ? 'text-info' : 'text-body' }}">{{ $hasNotice ? 'Issued' : 'None' }}</span>
                                                                    </div>
                                                                    @if ($hasNotice && !empty($staffNotice->corrective_actions))
                                                                        <div class="text-muted mt-1">
                                                                            <span class="d-block mb-1">Corrective Action:</span>
                                                                            <div class="text-body" style="line-height: 1.5; word-break: break-word;">{!! nl2br(e($staffNotice->corrective_actions)) !!}</div>
                                                                        </div>
                                                                    @endif
                                                                </div>
                                                            @empty
                                                                <p class="text-muted small mb-0">No staff members attached to this complaint.</p>
                                                            @endforelse

                                                            @if ($incidentNotices->count())
                                                                <div class="mt-1">
                                                                    <a href="javascript:void(0)" class="btn btn-sm btn-outline-info w-100"
                                                                        onclick='openViewNoticeModal(@json($complaint->reference_number), @json($noticePayloads))'>
                                                                        <i class="bi bi-file-earmark-text me-1"></i> View Generated Staff Notice{{ $incidentNotices->count() > 1 ? 's (' . $incidentNotices->count() . ')' : '' }}
                                                                    </a>
                                                                </div>
                                                            @endif
                                                        </div>
                                                    @else
                                                        <div class="hr-readonly-empty small">
                                                            <div class="fw-semibold" style="color: #e5d8d1;">Pending Admin Review</div>
                                                            <div class="text-muted mt-1" style="font-size: 0.78rem; line-height: 1.45;">
                                                                Staff mistake, deduction, and notice decisions are submitted by Admin.
                                                            </div>
                                                        </div>
                                                    @endif
                                                </div>
                                            @endif
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr id="coEmptyRow"><td colspan="10" class="text-center text-muted py-4">No complaints logged.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            {{-- Phase 3: Mobile-Only Complaints Card List (< 768px — Desktop >= 768px untouched) --}}
            <div class="cmp-mobile-cards" id="complaintsMobileCardList" aria-label="Complaints mobile list">
                @forelse ($complaints as $complaint)
                    @php
                        $mcDeductions = $complaint->deductions ?? collect();
                        $mcNotices = $complaint->notices ?? collect();
                        $mcResolved = $complaint->is_staff_mistake !== null || $mcNotices->count() > 0;
                        $mcSummary = $complaint->what_happened ?: $complaint->description;
                        $mcBranchLabel = \App\Models\StaffComplaint::BRANCHES[$complaint->branch] ?? $complaint->branch;
                        $mcManager = $complaint->branch === 'old_airport' ? 'Ahana' : ($complaint->branch === 'wakrah' ? 'Rhea' : 'Branch Manager');
                        $mcPaid = $complaint->paidServicesReceived();
                        $mcFreebies = $complaint->freebieServicesReceived();
                        $mcClientName = $complaint->customer->name ?? $complaint->customer_name ?: 'Client';
                        $mcNoticePayloads = $mcNotices->map(fn ($n) => array_merge($n->toEditPayload(), [
                            'client_name' => $mcClientName,
                            'service_received' => $complaint->servicesReceivedSummary(),
                            'appt_date' => $complaint->complaint_date->format('d M Y'),
                        ]))->values();
                    @endphp
                    <article class="cmp-mcard">
                        <div class="cmp-mcard-top">
                            <div class="d-flex align-items-center gap-2">
                                <span class="ref-badge">{{ $complaint->reference_number }}</span>
                                @if ($mcResolved)
                                    <span class="status-badge resolved">Resolved</span>
                                @else
                                    <span class="status-badge open">Open</span>
                                @endif
                            </div>
                            <span class="small text-muted">{{ $complaint->complaint_date->format('d M Y') }}</span>
                        </div>

                        <div>
                            <div class="cmp-mcard-client">{{ $complaint->customer_name ?: '—' }}</div>
                            @if ($complaint->customer_phone)
                                <div class="small" style="color: #c9a39a;">{{ $complaint->customer_phone }}</div>
                            @endif
                        </div>

                        <div class="cmp-mcard-meta">
                            <span>Branch: <strong>{{ $mcBranchLabel }}</strong></span>
                            <span>Manager: <strong>{{ $mcManager }}</strong></span>
                            <span>Category: <strong>{{ $complaint->category ?: '—' }}</strong></span>
                            <span>Staff: <strong>{{ $complaint->staffMembers->pluck('name')->implode(', ') ?: '—' }}</strong></span>
                            @if ($complaint->deduction_applied === 'Y')
                                <span>Deduction: <strong style="color: #fda4af;">QAR {{ number_format($complaint->deduction_amount, 2) }}</strong></span>
                            @endif
                        </div>

                        @if (!empty($mcPaid) || !empty($mcFreebies))
                            <div class="d-flex flex-wrap gap-1 align-items-center">
                                @foreach ($mcPaid as $ps)
                                    <span class="svc-chip" style="padding: 2px 7px; font-size: 11px;">{{ $ps['name'] }}</span>
                                @endforeach
                                @foreach ($mcFreebies as $fs)
                                    <span class="svc-chip svc-chip-freebie" style="padding: 2px 7px; font-size: 11px;">
                                        {{ $fs['name'] }} <span class="svc-chip-tag">Freebie</span>
                                    </span>
                                @endforeach
                            </div>
                        @endif

                        @if (!empty($mcSummary))
                            <div class="cmp-mcard-summary">{{ \Illuminate\Support\Str::limit($mcSummary, 160) }}</div>
                        @endif

                        @moduleEdit('staff_management')
                            <div class="cmp-mcard-actions">
                                <button type="button" class="st-mcard-btn" onclick="openEditComplaintModal({{ $complaint->id }})">
                                    <i class="bi bi-pencil-square"></i> Edit Details
                                </button>
                                @if ($isAdminViewer)
                                    <button type="button" class="st-mcard-btn"
                                        style="border-color: rgba(110, 231, 183, 0.34); color: #6ee7b7; background: rgba(16, 185, 129, 0.08);"
                                        data-bs-toggle="collapse"
                                        data-bs-target="#mobile-cmp-resolve-{{ $complaint->id }}"
                                        aria-expanded="false">
                                        <i class="bx bx-check-circle"></i> {{ $mcResolved ? 'Update HR' : 'Resolve' }}
                                    </button>
                                @endif
                                @if ($mcNotices->count())
                                    <button type="button" class="st-mcard-btn"
                                        onclick='openViewNoticeModal(@json($complaint->reference_number), @json($mcNoticePayloads))'>
                                        <i class="bi bi-file-earmark-text"></i> Notice
                                    </button>
                                @endif
                                <button type="button" class="st-mcard-btn is-danger" onclick="deleteCo({{ $complaint->id }})" title="Delete">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </div>
                        @endmoduleEdit

                        @if ($isAdminViewer)
                            <div class="collapse" id="mobile-cmp-resolve-{{ $complaint->id }}">
                                <div class="cmp-mcard-resolve-box">
                                    <form action="{{ route('complaints.resolve', $complaint->id) }}" method="POST">
                                        @csrf
                                        <div class="small fw-semibold mb-2" style="color: #e5b8a8;">HR Resolution &amp; Staff Assessment</div>
                                        @forelse ($complaint->staff as $mStaff)
                                            @php
                                                $mStaffDed = $mcDeductions->firstWhere('staff_id', $mStaff->id);
                                                $mHasDed = $mStaffDed && $mStaffDed->amount > 0;
                                                $mMistakeYes = $mHasDed || $mcNotices->firstWhere('staff_id', $mStaff->id) || $complaint->is_staff_mistake;
                                            @endphp
                                            <div class="mb-2 pb-2 border-bottom border-secondary border-opacity-25">
                                                <div class="small fw-semibold mb-1" style="color: #f8efe6;">{{ $mStaff->name }}</div>
                                                <div class="d-flex gap-3 mb-2 small">
                                                    <label class="d-inline-flex align-items-center gap-1">
                                                        <input type="radio" name="staff[{{ $mStaff->id }}][mistake]" value="yes" {{ $mMistakeYes ? 'checked' : '' }}> Mistake
                                                    </label>
                                                    <label class="d-inline-flex align-items-center gap-1">
                                                        <input type="radio" name="staff[{{ $mStaff->id }}][mistake]" value="no" {{ !$mMistakeYes ? 'checked' : '' }}> No Mistake
                                                    </label>
                                                </div>
                                                <input type="hidden" name="staff[{{ $mStaff->id }}][deduction]" value="{{ $mHasDed ? 'yes' : 'no' }}">
                                            </div>
                                        @empty
                                            <p class="text-muted small mb-2">No staff attached — saving marks incident reviewed.</p>
                                        @endforelse
                                        <button type="submit" class="btn btn-sm btn-primary w-100" style="min-height: 40px;">
                                            Save Resolution
                                        </button>
                                    </form>
                                </div>
                            </div>
                        @endif
                    </article>
                @empty
                    <div class="text-center text-muted py-4">No complaints logged.</div>
                @endforelse
            </div>
        </div>
        <div class="mb-3">{{ $complaints->links() }}</div>
        </div>

        {{-- Isolated Sub-Tab 2: Deductions & Penalties --}}
        <div id="hr-subpane-deductions" class="hr-sub-pane {{ $currentHrSub === 'deductions' ? '' : 'd-none' }}">
        <div class="d-flex justify-content-between align-items-end flex-wrap gap-3 mb-3">
            <div>
                <h6 class="fw-bold mb-1">Deductions &amp; Penalties</h6>
                <p class="text-muted small mb-0">Manage complaint-linked and manual staff deductions. Click any linked complaint reference to jump to or copy it.</p>
            </div>
            <div class="d-flex align-items-end flex-wrap gap-2">
                <form method="GET" action="{{ route('staffs.index') }}" class="d-flex align-items-end flex-wrap gap-2 hr-filter-bar m-0">
                    <input type="hidden" name="tab" value="deductions">
                    @if ($complaintsStaffFilter)
                        <input type="hidden" name="complaints_staff" value="{{ $complaintsStaffFilter }}">
                    @endif
                    @if (!empty($complaintsBranchFilter))
                        <input type="hidden" name="complaints_branch" value="{{ $complaintsBranchFilter }}">
                    @endif
                    @if ($complaintsSearch)
                        <input type="hidden" name="complaints_search" value="{{ $complaintsSearch }}">
                    @endif
                    @if ($complaintsDate)
                        <input type="hidden" name="complaints_date" value="{{ $complaintsDate }}">
                    @endif
                    @if ($complaintsFrom)
                        <input type="hidden" name="complaints_from" value="{{ $complaintsFrom }}">
                    @endif
                    @if ($complaintsTo)
                        <input type="hidden" name="complaints_to" value="{{ $complaintsTo }}">
                    @endif

                    <div>
                        <label class="form-label">From Date</label>
                        <input type="date" name="deductions_from" class="form-control form-control-sm" style="min-width:142px;" value="{{ $deductionsFrom ?: $deductionsDate }}">
                    </div>
                    <div>
                        <label class="form-label">To Date</label>
                        <input type="date" name="deductions_to" class="form-control form-control-sm" style="min-width:142px;" value="{{ $deductionsTo ?: $deductionsDate }}">
                    </div>
                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-sm btn-primary px-3">Filter</button>
                        @if ($deductionsDate || $deductionsFrom || $deductionsTo)
                            <a href="{{ route('staffs.index', array_filter(['tab' => 'deductions', 'complaints_staff' => $complaintsStaffFilter, 'complaints_branch' => $complaintsBranchFilter ?? null, 'complaints_search' => $complaintsSearch, 'complaints_date' => $complaintsDate, 'complaints_from' => $complaintsFrom, 'complaints_to' => $complaintsTo])) }}" class="btn btn-sm btn-outline-secondary">Reset</a>
                        @endif
                    </div>
                </form>
                @if ($canManageManualDeductions)
                    <button type="button" id="openAddManualDeductionBtn" class="sc-btn-rosegold text-nowrap" style="height: 31px; padding: 0 15px;" onclick="openManualDeductionModal()">
                        <i class="bx bx-plus"></i> Add Deduction
                    </button>
                @endif
            </div>
        </div>
        <div class="card hr-table-card p-0 mb-2">
            <div class="table-responsive">
                <table class="table team-table mb-0" id="deductionsTable">
                    <thead>
                        <tr>
                            <th style="min-width:130px;">Date</th>
                            <th style="min-width:150px;">Staff</th>
                            <th style="min-width:110px;">Amount</th>
                            <th style="min-width:200px;">Reason</th>
                            <th style="min-width:160px;">Linked complaint</th>
                            @if ($canManageManualDeductions)
                                <th class="text-end" style="width:92px;">Actions</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($deductions as $deduction)
                            <tr data-entry-row="{{ $deduction->id }}" data-entry='@json($deduction->toEditPayload())'>
                                <td class="text-nowrap">{{ $deduction->deduction_date->format('d M Y') }}</td>
                                <td class="fw-semibold">{{ $deduction->staff->name ?? '—' }}</td>
                                <td class="text-nowrap">QAR {{ number_format($deduction->amount, 2) }}</td>
                                <td>{{ $deduction->reason }}</td>
                                <td>
                                    @if ($deduction->complaint && $deduction->complaint->reference_number)
                                        <span class="ref-badge ref-badge-action"
                                            title="Click to copy &amp; filter by {{ $deduction->complaint->reference_number }}"
                                            onclick='filterByComplaintRef(@json($deduction->complaint->reference_number))'>
                                            {{ $deduction->complaint->reference_number }}
                                            <i class="bi bi-copy" style="font-size: 10px;"></i>
                                        </span>
                                    @else
                                        <span class="ded-manual-pill">Manual</span>
                                    @endif
                                </td>
                                @if ($canManageManualDeductions)
                                    <td class="text-end text-nowrap">
                                        @if ($deduction->isManual())
                                            <div class="d-inline-flex align-items-center gap-1">
                                                <button type="button" class="ded-action-btn" title="Edit manual deduction" aria-label="Edit manual deduction" onclick="openManualDeductionModal({{ $deduction->id }})">
                                                    <i class="bx bx-pencil"></i>
                                                </button>
                                                <button type="button" class="ded-action-btn is-danger" title="Delete manual deduction" aria-label="Delete manual deduction" onclick="deleteManualDeduction({{ $deduction->id }})">
                                                    <i class="bx bx-trash"></i>
                                                </button>
                                            </div>
                                        @else
                                            <span class="text-muted small" title="Managed via complaint HR Resolution">—</span>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @empty
                            <tr id="dedEmptyRow"><td colspan="{{ $canManageManualDeductions ? 6 : 5 }}" class="text-center text-muted py-4">No deductions logged.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
        <div class="mb-4">{{ $deductions->links() }}</div>
        </div>
    </div>

    @moduleEdit('staff_management')
        @if (auth()->user()?->isAdmin())
        <!-- Quick-Edit Wage Settings Modal -->
        <div class="modal fade" id="editWagesModal" tabindex="-1">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <form method="POST" id="editWagesForm">
                        @csrf
                        @method('PUT')
                        <div class="modal-header">
                            <h5 class="modal-title" id="editWagesModalTitle">Edit Wage Settings</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                        </div>
                        <div class="modal-body">
                            <div class="mb-3">
                                <label class="form-label">Base Salary (QAR / period)</label>
                                <input type="number" name="base_salary" id="ewBaseSalary" class="form-control" min="0" step="0.01" required>
                            </div>
                            <div class="mb-1">
                                <label class="form-label">Commission Rate (%)</label>
                                <input type="number" name="commission_rate" id="ewCommissionRate" class="form-control" min="0" max="100" step="0.1" required>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-primary">Save Wages</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <!-- Log Overtime Modal -->
        <div class="modal fade" id="logOvertimeModal" tabindex="-1">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title">Log Overtime Entry</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <label class="form-label">Date *</label>
                                <input type="date" class="form-control" id="otQaDate" value="{{ now()->format('Y-m-d') }}">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Staff Member *</label>
                                <select class="form-select" id="otQaStaff">
                                    <option value="" data-base-salary="">Select staff</option>
                                    @foreach ($allStaff as $s)
                                        <option value="{{ $s->id }}" data-base-salary="{{ (float) ($s->base_salary ?? 0) }}">{{ $s->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                        <div class="row g-3 mb-3">
                            <div class="col-md-4">
                                <label class="form-label">Hours *</label>
                                <input type="number" min="0" max="24" step="1" class="form-control" id="otQaHours" placeholder="0">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">Minutes (0-59)</label>
                                <input type="number" min="0" max="59" step="1" class="form-control" id="otQaMinutes" placeholder="0">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">Rate (QAR/hr)</label>
                                <input type="number" min="0" step="0.01" class="form-control" id="otQaRate" placeholder="Auto-calculated" readonly style="cursor: not-allowed; opacity: .85;">
                            </div>
                        </div>
                        <div class="p-2 rounded border border-secondary border-opacity-25 small mb-3 d-none" id="otQaCalcPreview" style="background: rgba(20, 16, 14, 0.35);"></div>
                        <div class="mb-3">
                            <label class="form-label">Customer Name *</label>
                            <input type="text" class="form-control" id="otQaCustomerName" placeholder="Enter customer name" required>
                        </div>
                        <div class="mb-1">
                            <label class="form-label">Note <span class="text-muted small">(optional)</span></label>
                            <input type="text" class="form-control" id="otQaNote" placeholder="Reason or shift note">
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="button" class="btn btn-primary" id="otQaSaveBtn">Save Overtime</button>
                    </div>
                </div>
            </div>
        </div>
        @endif

        <!-- Log Complaint Modal -->
        <div class="modal fade" id="logComplaintModal" tabindex="-1">
            <div class="modal-dialog modal-dialog-centered modal-lg">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title">Log Complaint</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <!-- Step 1: Client + Appointment Date at top (auto-pulls Branch & Services from that exact date) -->
                        <div class="row g-3 mb-3">
                            <div class="col-md-5">
                                <label class="form-label">Client *</label>
                                <div class="client-picker">
                                    <input type="text" class="form-control" id="coQaClientQuery" placeholder="Search client (name/phone)" autocomplete="off">
                                    <input type="hidden" id="coQaClientId">
                                    <input type="hidden" id="coQaClientName">
                                    <input type="hidden" id="coQaClientPhone">
                                    <input type="hidden" id="coQaAppointmentId">
                                    <div class="client-picker-results d-none" id="coQaClientResults"></div>
                                </div>
                                <button type="button" class="btn btn-link btn-sm p-0 mt-1" onclick="openQuickAddClientModal('coQa')">+ Add new client</button>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">Appointment Date *</label>
                                <input type="date" class="form-control" id="coQaDate" value="{{ now()->format('Y-m-d') }}">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label">Time</label>
                                <input type="time" class="form-control" id="coQaTime" value="{{ now()->format('H:i') }}">
                            </div>
                        </div>

                        <div class="cmp-autopull-banner d-none" id="coQaBookingLookupStatus" role="status" aria-live="polite"></div>

                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <label class="form-label">Branch *</label>
                                <select class="form-select" id="coQaBranch">
                                    <option value="">Select branch</option>
                                    @foreach (\App\Models\StaffComplaint::BRANCHES as $val => $label)
                                        <option value="{{ $val }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Category *</label>
                                <select class="form-select" id="coQaCategory">
                                    @foreach (\App\Models\StaffComplaint::CATEGORIES as $cat)
                                        <option value="{{ $cat }}">{{ $cat }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label" for="coQaServiceInput">Services Received *</label>
                            <div class="svc-combobox" id="coQaServiceWrap">
                                <div class="svc-multi-chips d-none" id="coQaServiceChips"></div>
                                <div class="svc-freebie-section d-none" id="coQaFreebieChipsWrap">
                                    <div class="svc-freebie-heading">Freebies Included</div>
                                    <div class="svc-multi-chips mb-1" id="coQaFreebieChips"></div>
                                </div>
                                <div class="svc-combobox-control">
                                    <input type="text"
                                           class="svc-combobox-input"
                                           id="coQaServiceInput"
                                           placeholder="Search &amp; add Individual Services, Combo Offers, or Services + Freebies..."
                                           autocomplete="off"
                                           role="combobox"
                                           aria-autocomplete="list"
                                           aria-expanded="false"
                                           aria-controls="coQaServiceMenu">
                                    <div class="svc-combobox-actions">
                                        <button type="button"
                                                class="svc-combobox-clear d-none"
                                                id="coQaServiceClear"
                                                title="Clear all selected services"
                                                aria-label="Clear all selected services">&times;</button>
                                        <button type="button"
                                                class="svc-combobox-toggle"
                                                id="coQaServiceToggle"
                                                tabindex="-1"
                                                aria-label="Toggle service list">
                                            <i class="bx bx-chevron-down"></i>
                                        </button>
                                    </div>
                                </div>
                                <div class="svc-combobox-menu d-none" id="coQaServiceMenu" role="listbox"></div>
                                <input type="hidden" name="service_id" id="coQaService" value="">
                                <input type="hidden" name="services_received" id="coQaServicesReceivedJson" value="[]">
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label">Staff Involved *</label>
                            <div class="staff-tagselect" id="coQaStaffWrap">
                                <div class="staff-tagselect-control" onclick="toggleStaffDropdown('coQa')">
                                    <div class="staff-tagselect-chips" id="coQaStaffChips">
                                        <span class="staff-tagselect-placeholder">Select staff...</span>
                                    </div>
                                    <i class="bx bx-chevron-down"></i>
                                </div>
                                <div class="staff-tagselect-dropdown d-none" id="coQaStaffDropdown">
                                    <input type="text" class="form-control form-control-sm" placeholder="Search staff..." id="coQaStaffSearch" oninput="filterStaffOptions('coQa')">
                                    <div class="staff-tagselect-options" id="coQaStaffOptions"></div>
                                </div>
                                <input type="hidden" data-field="staff_ids" data-multi="1" id="coQaStaffValue" value="">
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label">What Happened *</label>
                            <textarea class="form-control" id="coQaWhatHappened" rows="3" placeholder="Describe what happened..."></textarea>
                        </div>

                        <div class="mb-1">
                            <label class="form-label">Corrective Action to be taken <span class="text-muted small">(optional)</span></label>
                            <textarea class="form-control" id="coQaCorrectiveAction" rows="3" placeholder="Optional global corrective action (can also be customized per staff member during HR Resolution)..."></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="button" class="btn btn-primary" id="coQaSaveBtn">Save Complaint</button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Edit Incident Details Modal (Metadata, Services Received, Staff Involved, What Happened, Corrective Action & Manager Feedback) -->
        <div class="modal fade" id="editComplaintModal" tabindex="-1">
            <div class="modal-dialog modal-dialog-centered modal-lg">
                <form method="POST" id="editComplaintForm" class="modal-content">
                    @csrf
                    @method('PUT')
                    <div class="modal-header">
                        <h5 class="modal-title" id="editComplaintModalTitle">Edit Incident Details</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <div class="row g-3 mb-3">
                            <div class="col-md-4">
                                <label class="form-label" for="editCoDate">Date *</label>
                                <input type="date" class="form-control" name="complaint_date" id="editCoDate" required>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label" for="editCoTime">Time</label>
                                <input type="time" class="form-control" name="complaint_time" id="editCoTime">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label" for="editCoBranch">Branch *</label>
                                <select class="form-select" name="branch" id="editCoBranch" required>
                                    @foreach (\App\Models\StaffComplaint::BRANCHES as $val => $label)
                                        <option value="{{ $val }}">{{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <label class="form-label" for="editCoCategory">Category *</label>
                                <select class="form-select" name="category" id="editCoCategory" required>
                                    @foreach (\App\Models\StaffComplaint::CATEGORIES as $cat)
                                        <option value="{{ $cat }}">{{ $cat }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">Staff Involved *</label>
                                <div class="staff-tagselect" id="editCoStaffWrap">
                                    <div class="staff-tagselect-control" onclick="toggleStaffDropdown('editCo')">
                                        <div class="staff-tagselect-chips" id="editCoStaffChips">
                                            <span class="staff-tagselect-placeholder">Select staff...</span>
                                        </div>
                                        <i class="bx bx-chevron-down"></i>
                                    </div>
                                    <div class="staff-tagselect-dropdown d-none" id="editCoStaffDropdown">
                                        <input type="text" class="form-control form-control-sm" placeholder="Search staff..." id="editCoStaffSearch" oninput="filterStaffOptions('editCo')">
                                        <div class="staff-tagselect-options" id="editCoStaffOptions"></div>
                                    </div>
                                    <input type="hidden" id="editCoStaffValue" value="">
                                    <div id="editCoStaffHiddenInputs"></div>
                                </div>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label" for="editCoServiceInput">Services Received *</label>
                            <div class="svc-combobox" id="editCoServiceWrap">
                                <div class="svc-multi-chips d-none" id="editCoServiceChips"></div>
                                <div class="svc-freebie-section d-none" id="editCoFreebieChipsWrap">
                                    <div class="svc-freebie-heading">Freebies Included</div>
                                    <div class="svc-multi-chips mb-1" id="editCoFreebieChips"></div>
                                </div>
                                <div class="svc-combobox-control">
                                    <input type="text"
                                           class="svc-combobox-input"
                                           id="editCoServiceInput"
                                           placeholder="Search &amp; add Individual Services, Combo Offers, or Services + Freebies..."
                                           autocomplete="off"
                                           role="combobox"
                                           aria-autocomplete="list"
                                           aria-expanded="false"
                                           aria-controls="editCoServiceMenu">
                                    <div class="svc-combobox-actions">
                                        <button type="button"
                                                class="svc-combobox-clear d-none"
                                                id="editCoServiceClear"
                                                title="Clear all selected services"
                                                aria-label="Clear all selected services">&times;</button>
                                        <button type="button"
                                                class="svc-combobox-toggle"
                                                id="editCoServiceToggle"
                                                tabindex="-1"
                                                aria-label="Toggle service list">
                                            <i class="bx bx-chevron-down"></i>
                                        </button>
                                    </div>
                                </div>
                                <div class="svc-combobox-menu d-none" id="editCoServiceMenu" role="listbox"></div>
                                <input type="hidden" name="service_id" id="editCoService" value="">
                                <input type="hidden" name="services_received" id="editCoServicesReceivedJson" value="[]">
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label">What Happened *</label>
                            <textarea class="form-control" name="what_happened" id="editCoWhatHappened" rows="4" required placeholder="Describe what happened..."></textarea>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Corrective Action <span class="text-muted small">(optional)</span></label>
                            <textarea class="form-control" name="corrective_action" id="editCoCorrectiveAction" rows="3" placeholder="Optional global corrective action..."></textarea>
                        </div>
                        <div class="mb-1">
                            <label class="form-label"><span id="editCoManagerFeedbackLabel">MANAGER FEEDBACK</span> <span class="text-muted small">(optional)</span></label>
                            <textarea class="form-control" name="manager_feedback" id="editCoManagerFeedback" rows="3" placeholder="Enter manager feedback..."></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary"><i class="bx bx-check me-1"></i>Save Changes</button>
                    </div>
                </form>
            </div>
        </div>

        @if ($canManageManualDeductions)
        <!-- Manual Deduction Modal (Add / Edit) -->
        <div class="modal fade" id="addDeductionModal" tabindex="-1" aria-labelledby="addDeductionModalTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <form class="modal-content" id="manualDeductionForm" novalidate>
                    <input type="hidden" id="dedQaId" value="">
                    <div class="modal-header">
                        <h5 class="modal-title fw-bold mb-0" id="addDeductionModalTitle">Add Deduction</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div id="dedQaError" class="ded-modal-error d-none" role="alert"></div>
                        <div class="row g-3 mb-3">
                            <div class="col-sm-6">
                                <label class="form-label" for="dedQaDate">Date <span class="text-danger">*</span></label>
                                <input type="date" class="form-control" id="dedQaDate" name="date" value="{{ now()->format('Y-m-d') }}" required>
                            </div>
                            <div class="col-sm-6">
                                <label class="form-label" for="dedQaAmount">Amount (QAR) <span class="text-danger">*</span></label>
                                <input type="number" min="0.01" step="0.01" inputmode="decimal" class="form-control" id="dedQaAmount" name="amount" placeholder="e.g., 50.00" required>
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="dedQaStaff">Staff <span class="text-danger">*</span></label>
                            <select class="form-select" id="dedQaStaff" name="staff_id" required>
                                <option value="">Select active staff...</option>
                                @foreach ($activeStaffForDeductions as $s)
                                    <option value="{{ $s->id }}">{{ $s->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="mb-1">
                            <label class="form-label" for="dedQaReason">Reason <span class="text-danger">*</span></label>
                            <textarea class="form-control" id="dedQaReason" name="reason" rows="3" maxlength="500" placeholder="e.g., Left AC on after closing, late arrival, dress code violation" required></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary btn-sm px-3" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="sc-btn-rosegold" id="dedQaSaveBtn">Save Deduction</button>
                    </div>
                </form>
            </div>
        </div>
        @endif

        <div class="modal fade" id="quickAddClientModal" tabindex="-1">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title">Add new client</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label">Client name</label>
                            <input type="text" class="form-control" id="qacName">
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Contact number</label>
                            <input type="text" class="form-control" id="qacPhone">
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="button" class="btn btn-primary" id="qacConfirmBtn">Add Client</button>
                    </div>
                </div>
            </div>
        </div>

        @if ($isAdminViewer)
        <div class="modal fade" id="generateNoticeModal" tabindex="-1">
            <div class="modal-dialog modal-dialog-centered modal-lg">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title">Generate staff notice</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <p class="text-muted small mb-3" id="gnContext"></p>

                        <div class="mb-3">
                            <label class="form-label">Notify</label>
                            <div id="gnStaffChecks"></div>
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-md-4">
                                <label class="form-label">Notice type</label>
                                <select class="form-select" id="gnType">
                                    @foreach (\App\Models\StaffNotice::TYPES as $t)
                                        <option value="{{ $t }}">{{ $t }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-8">
                                <label class="form-label">Subject</label>
                                <input type="text" class="form-control" id="gnSubject">
                            </div>
                        </div>

                        <p class="small mb-2 d-none" id="gnAiStatus"></p>

                        <div class="mb-3">
                            <label class="form-label">Summary of what happened</label>
                            <textarea class="form-control" id="gnSummary" rows="4"></textarea>
                        </div>

                        <div class="mb-3">
                            <label class="form-label">Corrective actions to be taken</label>
                            <textarea class="form-control" id="gnCorrectiveActions" rows="3" placeholder="e.g. Re-training on service standards, formal apology to client, schedule adjustment..."></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="button" class="btn btn-primary" id="gnConfirmBtn">Draft Notice(s)</button>
                    </div>
                </div>
            </div>
        </div>
        @endif

        @if ($isAdminViewer)
            @php
                $dirAccessUsersMap = [];
                foreach ($allStaff as $stRow) {
                    if ($stRow->user) {
                        $u = $stRow->user;
                        $dirAccessUsersMap[(string) $u->id] = [
                            'id' => (int) $u->id,
                            'name' => (string) $u->name,
                            'email' => (string) $u->email,
                            'role' => (string) $u->role,
                            'additional_roles' => $u->additionalRoles(),
                            'is_active' => (bool) $u->is_active,
                            'staff_id' => (int) $stRow->id,
                            'permissions' => $u->effectivePermissionsMap(),
                        ];
                    }
                }
            @endphp
            @include('users.partials.unified-access-modals', [
                'linkableStaffList' => $allStaff,
                'accessUsersMap' => $dirAccessUsersMap,
            ])
            @include('staff.partials.documents-modal')
        @endif

        @include('staff.main-form')

        <script>
            document.querySelectorAll('.edit-btn').forEach(btn => {
                btn.addEventListener('click', function() {
                    editStaff(
                        JSON.parse(this.dataset.staff),
                        this.dataset.hasAccess === '1',
                        this.dataset.accessRole,
                        this.dataset.accessEmail
                    );
                });
            });
        </script>
    @endmoduleEdit

    <!-- View Generated Staff Notice Modal -->
    <div class="modal fade" id="viewNoticeModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="viewNoticeModalTitle">Generated Staff Notice</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body" id="viewNoticeModalBody"></div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/html2canvas@1.4.1/dist/html2canvas.min.js"></script>
    <script>
        document.querySelectorAll('.staff-tab-btn').forEach(btn => {
            btn.addEventListener('click', function () {
                document.querySelectorAll('.staff-tab-btn').forEach(b => {
                    b.classList.remove('active');
                });
                this.classList.add('active');

                document.querySelectorAll('.staff-tab-pane').forEach(p => p.classList.add('d-none'));
                const targetPane = document.getElementById('staff-pane-' + this.dataset.tab);
                if (targetPane) {
                    targetPane.classList.remove('d-none');
                }

                const globalAddBtn = document.getElementById('globalAddStaffBtn');
                if (globalAddBtn) {
                    globalAddBtn.classList.toggle('d-none', this.dataset.tab !== 'directory');
                }

                const url = new URL(window.location.href);
                if (this.dataset.tab === 'payroll') {
                    const activeCpPill = document.querySelector('.cp-sub-pill.active');
                    url.searchParams.set('tab', activeCpPill?.dataset?.cpSub === 'payroll' ? 'payroll' : 'contracts');
                } else if (this.dataset.tab === 'directory') {
                    const activeDirPill = document.querySelector('.dir-sub-pill.active');
                    const dirSub = activeDirPill?.dataset?.dirSub;
                    url.searchParams.set('tab', ['workspace', 'org_chart'].includes(dirSub) ? dirSub : 'directory');
                } else if (this.dataset.tab === 'shifts_ops') {
                    url.searchParams.set('tab', 'shifts');
                } else if (this.dataset.tab === 'complaints') {
                    const activeHrPill = document.querySelector('.hr-sub-pill.active');
                    url.searchParams.set('tab', activeHrPill?.dataset?.hrSub === 'deductions' ? 'deductions' : 'complaints');
                } else {
                    url.searchParams.set('tab', this.dataset.tab);
                }
                history.replaceState(null, '', url.toString());
            });
        });

        document.querySelectorAll('.dir-sub-pill').forEach(pill => {
            pill.addEventListener('click', function () {
                document.querySelectorAll('.dir-sub-pill').forEach(p => p.classList.remove('active'));
                this.classList.add('active');

                const mode = this.dataset.dirSub;
                document.getElementById('dir-subpane-directory')?.classList.toggle('d-none', mode !== 'directory');
                document.getElementById('dir-subpane-workspace')?.classList.toggle('d-none', mode !== 'workspace');
                document.getElementById('dir-subpane-org_chart')?.classList.toggle('d-none', mode !== 'org_chart');
                document.getElementById('dirFilterBtnWrap')?.classList.toggle('d-none', mode !== 'directory');

                const url = new URL(window.location.href);
                url.searchParams.set('tab', mode === 'workspace' ? 'workspace' : (mode === 'org_chart' ? 'org_chart' : 'directory'));
                history.replaceState(null, '', url.toString());
            });
        });

        document.querySelectorAll('.cp-sub-pill').forEach(pill => {
            pill.addEventListener('click', function () {
                document.querySelectorAll('.cp-sub-pill').forEach(p => p.classList.remove('active'));
                this.classList.add('active');

                const mode = this.dataset.cpSub;
                document.getElementById('cp-subpane-contracts')?.classList.toggle('d-none', mode !== 'contracts');
                document.getElementById('cp-subpane-payroll')?.classList.toggle('d-none', mode !== 'payroll');

                const url = new URL(window.location.href);
                url.searchParams.set('tab', mode === 'payroll' ? 'payroll' : 'contracts');
                history.replaceState(null, '', url.toString());
            });
        });

        document.querySelectorAll('.so-sub-pill[data-so-sub]').forEach(pill => {
            pill.addEventListener('click', function () {
                document.querySelectorAll('.so-sub-pill[data-so-sub]').forEach(p => p.classList.remove('active'));
                this.classList.add('active');

                const mode = this.dataset.soSub;
                document.getElementById('so-subpane-shifts')?.classList.toggle('d-none', mode !== 'shifts');
                document.getElementById('so-subpane-attendance')?.classList.toggle('d-none', mode !== 'attendance');
                document.getElementById('so-subpane-leaves')?.classList.toggle('d-none', mode !== 'leaves');

                const url = new URL(window.location.href);
                url.searchParams.set('tab', 'shifts');
                history.replaceState(null, '', url.toString());
            });
        });

        document.querySelectorAll('.hr-sub-pill').forEach(pill => {
            pill.addEventListener('click', function () {
                document.querySelectorAll('.hr-sub-pill').forEach(p => p.classList.remove('active'));
                this.classList.add('active');

                const mode = this.dataset.hrSub;
                document.getElementById('hr-subpane-complaints')?.classList.toggle('d-none', mode !== 'complaints');
                document.getElementById('hr-subpane-deductions')?.classList.toggle('d-none', mode !== 'deductions');

                const url = new URL(window.location.href);
                url.searchParams.set('tab', mode === 'deductions' ? 'deductions' : 'complaints');
                history.replaceState(null, '', url.toString());
            });
        });

        window.openEditWagesModal = function (staffId, staffName, baseSalary, commissionRate) {
            const modalEl = document.getElementById('editWagesModal');
            if (!modalEl) return;
            document.getElementById('editWagesModalTitle').textContent = `Edit Wage Settings — ${staffName}`;
            document.getElementById('editWagesForm').action = `/staffs/${staffId}/wages`;
            document.getElementById('ewBaseSalary').value = Number(baseSalary || 0).toFixed(2);
            document.getElementById('ewCommissionRate').value = Number(commissionRate || 0).toFixed(1);
            bootstrap.Modal.getOrCreateInstance(modalEl).show();
        };

        function getDaysInMonthFromDateStr(dateStr) {
            if (!dateStr) {
                const now = new Date();
                return new Date(now.getFullYear(), now.getMonth() + 1, 0).getDate();
            }
            const parts = dateStr.split('-').map(Number);
            if (parts.length >= 2 && parts[0] && parts[1]) {
                return new Date(parts[0], parts[1], 0).getDate();
            }
            return 30;
        }

        function updateOvertimeRateAndPreview() {
            const dateInput = document.getElementById('otQaDate');
            const staffSelect = document.getElementById('otQaStaff');
            const rateInput = document.getElementById('otQaRate');
            const hoursInput = document.getElementById('otQaHours');
            const minutesInput = document.getElementById('otQaMinutes');
            const previewEl = document.getElementById('otQaCalcPreview');
            if (!staffSelect || !rateInput) return;

            const selectedOpt = staffSelect.options[staffSelect.selectedIndex];
            const staffId = Number(staffSelect.value || 0);
            const staffObj = (typeof ALL_STAFF !== 'undefined' ? ALL_STAFF : []).find(s => s.id === staffId);
            const baseSalary = staffObj !== undefined
                ? Number(staffObj.base_salary || 0)
                : Number(selectedOpt?.dataset?.baseSalary || 0);

            const dateStr = dateInput?.value || '';
            const daysInMonth = getDaysInMonthFromDateStr(dateStr);
            const shiftHours = 9;
            const hourlyWage = staffObj !== undefined ? Number(staffObj.hourly_wage || 0) : 0;
            const dynamicRate = staffId
                ? (baseSalary > 0 ? ((baseSalary / daysInMonth) / shiftHours) : hourlyWage)
                : 0;

            rateInput.value = staffId ? dynamicRate.toFixed(2) : '';

            if (previewEl) {
                const hrs = Number(hoursInput?.value || 0);
                const mins = Number(minutesInput?.value || 0);
                const totalDec = hrs + (mins / 60);

                if (staffId) {
                    const rateRounded = Number(dynamicRate.toFixed(2));
                    const estPay = (totalDec * rateRounded).toFixed(2);
                    previewEl.innerHTML = `
                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-1">
                            <span class="text-muted">Formula: (QAR ${baseSalary.toFixed(2)} &divide; ${daysInMonth} days) &divide; ${shiftHours}h = <strong class="text-body">QAR ${rateRounded.toFixed(2)}/hr</strong></span>
                            <span class="fw-bold text-primary">Expected Payout: QAR ${estPay}</span>
                        </div>
                    `;
                    previewEl.classList.remove('d-none');
                } else {
                    previewEl.innerHTML = '';
                    previewEl.classList.add('d-none');
                }
            }
        }

        document.getElementById('otQaDate')?.addEventListener('change', () => updateOvertimeRateAndPreview());
        document.getElementById('otQaDate')?.addEventListener('input', () => updateOvertimeRateAndPreview());
        document.getElementById('otQaStaff')?.addEventListener('change', () => updateOvertimeRateAndPreview());
        document.getElementById('otQaHours')?.addEventListener('input', () => updateOvertimeRateAndPreview());
        document.getElementById('otQaMinutes')?.addEventListener('input', () => updateOvertimeRateAndPreview());

        window.openLogOvertimeModal = function (preselectedStaffId = '') {
            const modalEl = document.getElementById('logOvertimeModal');
            if (!modalEl) return;
            const staffSelect = document.getElementById('otQaStaff');
            if (staffSelect) {
                staffSelect.value = preselectedStaffId ? String(preselectedStaffId) : '';
            }
            document.getElementById('otQaHours').value = '';
            document.getElementById('otQaMinutes').value = '0';
            document.getElementById('otQaCustomerName').value = '';
            document.getElementById('otQaNote').value = '';
            updateOvertimeRateAndPreview();
            bootstrap.Modal.getOrCreateInstance(modalEl).show();
        };

        /* ---------------- STAFF WORKSPACE ---------------- */
        (function() {
            const picker = document.getElementById('wsStaffPicker');
            if (!picker) return; // view-only users don't get the Workspace form at all

            const STAFF_WORKSPACE_DATA = @json($staffWorkspaceOptions);
            let wsSelectedStaffId = @json($selectedWorkspaceStaffId);

            function wsBranchLabel(branch) {
                if (branch === 'remote' || !branch) return 'Remote';
                return branch === 'old_airport' ? 'Old Airport' : branch === 'wakrah' ? 'Al Wakrah' : 'Old Airport & Al Wakrah';
            }

            function wsInitials(name) {
                return name ? name.charAt(0).toUpperCase() : '?';
            }

            function wsOpenPanel() {
                document.getElementById('wsStaffPanel').classList.remove('d-none');
                document.getElementById('wsStaffSearch').value = '';
                wsRenderStaffResults('');
            }

            function wsClosePanel() {
                document.getElementById('wsStaffPanel').classList.add('d-none');
            }

            document.getElementById('wsStaffTrigger').addEventListener('click', function(e) {
                e.stopPropagation();
                const panel = document.getElementById('wsStaffPanel');
                panel.classList.contains('d-none') ? wsOpenPanel() : wsClosePanel();
            });
            document.getElementById('wsStaffPanel').addEventListener('click', e => e.stopPropagation());
            document.addEventListener('click', wsClosePanel);

            function wsRenderStaffResults(query) {
                const q = query.trim().toLowerCase();
                const box = document.getElementById('wsStaffResults');
                const matches = STAFF_WORKSPACE_DATA.filter(s => s.name.toLowerCase().includes(q));

                if (!matches.length) {
                    box.innerHTML = '<div class="text-muted small px-2">No team members found.</div>';
                    return;
                }

                box.innerHTML = matches.map(s => `
                    <div class="ws-staff-row ${s.id === wsSelectedStaffId ? 'active' : ''}" data-id="${s.id}">
                        <div class="ws-staff-row-avatar">${wsInitials(s.name)}</div>
                        <div>
                            <div>${s.name}</div>
                            <div class="ws-staff-row-sub">${wsBranchLabel(s.branch)}</div>
                        </div>
                    </div>
                `).join('');

                box.querySelectorAll('.ws-staff-row').forEach(row => {
                    row.addEventListener('click', () => wsSelectStaff(Number(row.dataset.id)));
                });
            }

            document.getElementById('wsStaffSearch').addEventListener('input', function() {
                wsRenderStaffResults(this.value);
            });

            function wsUpdateServiceCount() {
                document.getElementById('wsServiceCount').textContent =
                    document.querySelectorAll('.ws-svc-checkbox:checked').length;
            }

            function wsSelectStaff(id) {
                const member = STAFF_WORKSPACE_DATA.find(s => s.id === id);
                if (!member) return;
                wsSelectedStaffId = id;

                document.getElementById('wsStaffAvatar').textContent = wsInitials(member.name);
                document.getElementById('wsStaffName').textContent = member.name;
                document.getElementById('wsStaffSub').textContent = wsBranchLabel(member.branch);

                document.getElementById('wsForm').action = `/staffs/${id}/workspace`;
                document.getElementById('wsBranch').value = member.branch;
                document.getElementById('wsBookable').checked = !!member.bookable;

                document.querySelectorAll('.ws-svc-checkbox').forEach(cb => {
                    cb.checked = member.service_ids.includes(Number(cb.value));
                });
                document.querySelectorAll('.ws-cat-checkbox').forEach(cb => {
                    const catBoxes = document.querySelectorAll(`.ws-svc-checkbox[data-cat="${cb.dataset.cat}"]`);
                    cb.checked = catBoxes.length > 0 && [...catBoxes].every(b => b.checked);
                });
                document.getElementById('wsAllServices').checked =
                    document.querySelectorAll('.ws-svc-checkbox').length > 0 &&
                    [...document.querySelectorAll('.ws-svc-checkbox')].every(b => b.checked);
                wsUpdateServiceCount();

                document.getElementById('wsNoStaffNotice').classList.add('d-none');
                document.getElementById('wsForm').classList.remove('d-none');

                wsClosePanel();
            }

            document.getElementById('wsAllServices').addEventListener('change', function() {
                document.querySelectorAll('.ws-svc-checkbox, .ws-cat-checkbox').forEach(cb => cb.checked = this.checked);
                wsUpdateServiceCount();
            });
            document.querySelectorAll('.ws-cat-checkbox').forEach(cb => {
                cb.addEventListener('change', function() {
                    document.querySelectorAll(`.ws-svc-checkbox[data-cat="${this.dataset.cat}"]`).forEach(sc => sc.checked = this.checked);
                    wsUpdateServiceCount();
                });
            });
            document.querySelectorAll('.ws-svc-checkbox').forEach(cb => cb.addEventListener('change', wsUpdateServiceCount));

            document.getElementById('wsServiceSearch').addEventListener('input', function() {
                const q = this.value.trim().toLowerCase();
                document.querySelectorAll('#wsServiceList .svc-catalog-row[data-svc-name]').forEach(row => {
                    row.style.display = row.dataset.svcName.includes(q) ? '' : 'none';
                });
            });

            document.querySelectorAll('.ws-subtab-btn').forEach(btn => {
                btn.addEventListener('click', function() {
                    document.querySelectorAll('.ws-subtab-btn').forEach(b => {
                        b.classList.remove('btn-dark');
                        b.classList.add('btn-outline-secondary');
                    });
                    this.classList.remove('btn-outline-secondary');
                    this.classList.add('btn-dark');
                    document.querySelectorAll('.ws-subtab-pane').forEach(p => p.classList.remove('active'));
                    document.getElementById('ws-' + this.dataset.wsPane).classList.add('active');
                });
            });

            if (wsSelectedStaffId) {
                wsSelectStaff(wsSelectedStaffId);
            }
        })();

        /* ---------------- PAYROLL & OPERATIONS: INLINE LEDGERS ---------------- */
        window.hrResolution = function (initialStaff = {}) {
            return {
                staff: initialStaff
            };
        };

        const CAN_EDIT_STAFF = @json(auth()->check() && auth()->user()->canEdit('staff_management'));
        const CAN_MANAGE_HR_RESOLUTION = @json(auth()->check() && auth()->user()->isAdmin());
        const CSRF_TOKEN = '{{ csrf_token() }}';
        const ALL_STAFF = @json($allStaffOptions);
        const ALL_SERVICES = @json($serviceOptions);
        const COMPLAINT_CATALOG = @json($complaintCatalogOptions ?? ['services' => $serviceOptions, 'combos' => [], 'freebie_packages' => []]);
        const COMPLAINT_LOOKUP_URL = "{{ route('staff-complaints.lookup-bookings') }}";
        const OPEN_COMPLAINTS = @json($openComplaintOptions);
        const COMPLAINT_CATEGORIES = @json(\App\Models\StaffComplaint::CATEGORIES);
        const COMPLAINT_BRANCHES = @json(\App\Models\StaffComplaint::BRANCHES);
        const NOTICE_TYPES = @json(\App\Models\StaffNotice::TYPES);
        const CUSTOMER_SEARCH_URL = "{{ route('customers.search') }}";

        function escapeHtml(value) {
            if (value === null || value === undefined) return '';
            const div = document.createElement('div');
            div.textContent = value;
            return div.innerHTML;
        }

        function showStaffToast(message, type = 'success') {
            let container = document.querySelector('.staff-toast-container');
            if (!container) {
                container = document.createElement('div');
                container.className = 'staff-toast-container';
                document.body.appendChild(container);
            }
            const toast = document.createElement('div');
            toast.className = 'staff-toast' + (type === 'error' ? ' error' : '');
            toast.textContent = message;
            container.appendChild(toast);
            setTimeout(() => toast.remove(), 3500);
        }

        function staffOptionsHtml(selectedId) {
            let opts = '<option value="">Select staff</option>';
            opts += ALL_STAFF.map(s => `<option value="${s.id}" ${s.id === selectedId ? 'selected' : ''}>${escapeHtml(s.name)}</option>`).join('');
            return opts;
        }

        /* ---------- STAFF INVOLVED: tag-style multi-select (search + checkable list + removable chips) ---------- */
        function staffTagSelectHtml(prefix, selectedIds) {
            const ids = (selectedIds || []).join(',');
            return `
                <div class="staff-tagselect" id="${prefix}StaffWrap">
                    <div class="staff-tagselect-control" onclick="toggleStaffDropdown('${prefix}')">
                        <div class="staff-tagselect-chips" id="${prefix}StaffChips"></div>
                        <i class="bx bx-chevron-down"></i>
                    </div>
                    <div class="staff-tagselect-dropdown d-none" id="${prefix}StaffDropdown">
                        <input type="text" class="form-control form-control-sm" placeholder="Search staff..." id="${prefix}StaffSearch" oninput="filterStaffOptions('${prefix}')">
                        <div class="staff-tagselect-options" id="${prefix}StaffOptions"></div>
                    </div>
                    <input type="hidden" data-field="staff_ids" data-multi="1" id="${prefix}StaffValue" value="${ids}">
                </div>
            `;
        }

        function staffTagSelectedIds(prefix) {
            const value = document.getElementById(prefix + 'StaffValue')?.value || '';
            return value ? value.split(',').map(Number) : [];
        }

        function renderStaffTagChips(prefix) {
            const ids = staffTagSelectedIds(prefix);
            const box = document.getElementById(prefix + 'StaffChips');
            if (!box) return;
            if (!ids.length) {
                box.innerHTML = '<span class="staff-tagselect-placeholder">Select staff...</span>';
                return;
            }
            box.innerHTML = ids.map(id => {
                const staff = ALL_STAFF.find(s => s.id === id);
                if (!staff) return '';
                return `<span class="staff-tag-chip">${escapeHtml(staff.name)}<button type="button" class="staff-tag-remove" onclick="event.stopPropagation(); removeStaffTag('${prefix}', ${id})">&times;</button></span>`;
            }).join('');
        }

        function renderStaffTagOptions(prefix, filter = '') {
            const ids = staffTagSelectedIds(prefix);
            const box = document.getElementById(prefix + 'StaffOptions');
            if (!box) return;
            const q = filter.trim().toLowerCase();
            const list = ALL_STAFF.filter(s => !q || s.name.toLowerCase().includes(q));
            if (!list.length) {
                box.innerHTML = '<div class="staff-tagselect-empty">No matches.</div>';
                return;
            }
            box.innerHTML = list.map(s => `
                <label class="staff-tagselect-option">
                    <input type="checkbox" value="${s.id}" ${ids.includes(s.id) ? 'checked' : ''} onchange="toggleStaffTag('${prefix}', ${s.id}, this.checked)">
                    ${escapeHtml(s.name)}
                </label>
            `).join('');
        }

        function renderStaffTagSelect(prefix) {
            renderStaffTagChips(prefix);
            renderStaffTagOptions(prefix);
        }

        window.toggleStaffDropdown = function (prefix) {
            const dropdown = document.getElementById(prefix + 'StaffDropdown');
            if (!dropdown) return;
            const wasHidden = dropdown.classList.contains('d-none');
            document.querySelectorAll('.staff-tagselect-dropdown').forEach(d => d.classList.add('d-none'));
            if (wasHidden) {
                dropdown.classList.remove('d-none');
                renderStaffTagOptions(prefix);
                document.getElementById(prefix + 'StaffSearch')?.focus();
            }
        };

        window.filterStaffOptions = function (prefix) {
            renderStaffTagOptions(prefix, document.getElementById(prefix + 'StaffSearch')?.value || '');
        };

        window.toggleStaffTag = function (prefix, staffId, checked) {
            const valueInput = document.getElementById(prefix + 'StaffValue');
            let ids = staffTagSelectedIds(prefix);
            ids = checked ? [...new Set([...ids, staffId])] : ids.filter(id => id !== staffId);
            valueInput.value = ids.join(',');
            renderStaffTagChips(prefix);
            document.getElementById(prefix + 'StaffSearch')?.focus();
        };

        window.removeStaffTag = function (prefix, staffId) {
            const valueInput = document.getElementById(prefix + 'StaffValue');
            valueInput.value = staffTagSelectedIds(prefix).filter(id => id !== staffId).join(',');
            renderStaffTagSelect(prefix);
        };

        document.addEventListener('click', function (e) {
            document.querySelectorAll('.staff-tagselect').forEach(wrap => {
                if (!wrap.contains(e.target)) {
                    wrap.querySelector('.staff-tagselect-dropdown')?.classList.add('d-none');
                }
            });
        });

        function serviceOptionsHtml(selectedId) {
            let opts = '<option value="">Select service</option>';
            opts += ALL_SERVICES.map(s => `<option value="${s.id}" ${s.id === selectedId ? 'selected' : ''}>${escapeHtml(s.name)}</option>`).join('');
            return opts;
        }

        /* ---------- SEARCHABLE SERVICE COMBOBOX (Log / Edit Complaint Modals & Inline Edit) ---------- */
        const serviceComboboxState = {};

        function serviceComboboxCellHtml(prefix, selectedId) {
            return `
                <div class="svc-combobox is-sm" id="${prefix}ServiceWrap">
                    <div class="svc-combobox-control">
                        <input type="text"
                               class="svc-combobox-input"
                               id="${prefix}ServiceInput"
                               placeholder="Search service..."
                               autocomplete="off"
                               role="combobox"
                               aria-autocomplete="list"
                               aria-expanded="false"
                               aria-controls="${prefix}ServiceMenu">
                        <div class="svc-combobox-actions">
                            <button type="button" class="svc-combobox-clear d-none" id="${prefix}ServiceClear" title="Clear service" aria-label="Clear service">&times;</button>
                            <button type="button" class="svc-combobox-toggle" id="${prefix}ServiceToggle" tabindex="-1" aria-label="Toggle services"><i class="bx bx-chevron-down"></i></button>
                        </div>
                    </div>
                    <div class="svc-combobox-menu d-none" id="${prefix}ServiceMenu" role="listbox"></div>
                    <input type="hidden" data-field="service_id" name="service_id" id="${prefix}Service" value="${selectedId ? Number(selectedId) : ''}" required>
                </div>
            `;
        }

        const complaintMultiServiceState = {};

        function buildComplaintCatalogList() {
            const list = [];
            (COMPLAINT_CATALOG.services || ALL_SERVICES || []).forEach(s => {
                list.push({
                    key: `service:${s.id}`,
                    type: 'service',
                    id: Number(s.id),
                    name: String(s.name || ''),
                    group: 'Individual Services',
                    meta: 'Service',
                    is_freebie: false,
                    source_label: null,
                });
            });
            (COMPLAINT_CATALOG.combos || []).forEach(c => {
                list.push({
                    key: `combo:${c.id}`,
                    type: 'combo',
                    id: Number(c.id),
                    name: String(c.name || ''),
                    group: 'Combo Offers',
                    meta: 'Combo Offer',
                    is_freebie: false,
                    source_label: null,
                });
            });
            (COMPLAINT_CATALOG.freebie_packages || []).forEach(p => {
                list.push({
                    key: `freebie_package:${p.id}`,
                    type: 'freebie_package',
                    id: Number(p.id),
                    name: String(p.name || ''),
                    group: 'Services + Freebies',
                    meta: '+ Freebies',
                    is_freebie: false,
                    source_label: null,
                });
            });
            return list;
        }

        function syncMultiServiceHiddenFields(prefix) {
            const st = complaintMultiServiceState[prefix];
            if (!st) return;
            const items = st.selected || [];
            if (st.jsonInput) {
                st.jsonInput.value = JSON.stringify(items);
            }
            const firstSvc = items.find(i => i.type === 'service' && i.id && !i.is_freebie)
                || items.find(i => i.type === 'service' && i.id);
            if (st.hidden) {
                st.hidden.value = firstSvc ? String(firstSvc.id) : '';
            }
            st.clearBtn?.classList.toggle('d-none', items.length === 0);
            if (items.length > 0) {
                st.wrap?.classList.remove('is-invalid');
            }
        }

        function renderMultiServiceChips(prefix) {
            const st = complaintMultiServiceState[prefix];
            if (!st) return;
            const paid = (st.selected || []).filter(i => !i.is_freebie);
            const freebies = (st.selected || []).filter(i => i.is_freebie);

            if (st.chipsEl) {
                st.chipsEl.classList.toggle('d-none', paid.length === 0);
                st.chipsEl.innerHTML = paid.map(item => {
                    const cls = item.type === 'combo' ? 'svc-chip svc-chip-combo' : 'svc-chip';
                    const tag = item.source_label
                        ? `<span class="svc-chip-tag">&middot; ${escapeHtml(item.source_label)}</span>`
                        : (item.type === 'combo'
                            ? '<span class="svc-chip-tag">Combo</span>'
                            : (item.type === 'freebie_package' ? '<span class="svc-chip-tag">+ Freebies</span>' : ''));
                    return `
                        <span class="${cls}">
                            <span>${escapeHtml(item.name)}</span>
                            ${tag}
                            <button type="button" class="svc-chip-remove" data-remove-key="${escapeHtml(item.key)}" aria-label="Remove ${escapeHtml(item.name)}">&times;</button>
                        </span>
                    `;
                }).join('');
            }

            if (st.freebieWrapEl && st.freebieChipsEl) {
                st.freebieWrapEl.classList.toggle('d-none', freebies.length === 0);
                st.freebieChipsEl.innerHTML = freebies.map(item => `
                    <span class="svc-chip svc-chip-freebie">
                        <span>${escapeHtml(item.name)}</span>
                        <span class="svc-chip-tag">Freebie</span>
                        <button type="button" class="svc-chip-remove" data-remove-key="${escapeHtml(item.key)}" aria-label="Remove freebie ${escapeHtml(item.name)}">&times;</button>
                    </span>
                `).join('');
            }

            syncMultiServiceHiddenFields(prefix);
        }

        function closeMultiServiceCombobox(prefix) {
            const st = complaintMultiServiceState[prefix];
            if (!st) return;
            st.isOpen = false;
            st.highlightedIdx = -1;
            st.wrap.classList.remove('is-open');
            st.menu.classList.add('d-none');
            st.input.setAttribute('aria-expanded', 'false');
        }

        function renderMultiServiceMenu(prefix, queryText) {
            const st = complaintMultiServiceState[prefix];
            if (!st) return;
            const q = String(queryText || '').trim().toLowerCase();
            const catalog = buildComplaintCatalogList();
            const filtered = q === ''
                ? catalog
                : catalog.filter(item => item.name.toLowerCase().includes(q) || item.group.toLowerCase().includes(q));
            st.filtered = filtered;

            if (!filtered.length) {
                st.highlightedIdx = -1;
                st.menu.innerHTML = '<div class="svc-combobox-empty">No matching services or offers</div>';
                return;
            }

            const selectedKeys = new Set((st.selected || []).map(i => i.key));
            let html = '';
            let lastGroup = '';
            filtered.forEach((item, idx) => {
                if (item.group !== lastGroup) {
                    lastGroup = item.group;
                    html += `<div class="svc-combobox-group-label">${escapeHtml(lastGroup)}</div>`;
                }
                const isSelected = selectedKeys.has(item.key);
                const isHi = idx === st.highlightedIdx;
                html += `
                    <div class="svc-combobox-option ${isSelected ? 'is-selected' : ''} ${isHi ? 'is-highlighted' : ''}"
                         role="option"
                         aria-selected="${isSelected ? 'true' : 'false'}"
                         data-multi-idx="${idx}">
                        <span class="text-truncate">${escapeHtml(item.name)}</span>
                        <span class="d-inline-flex align-items-center gap-2">
                            <span class="svc-combobox-opt-meta">${escapeHtml(item.meta)}</span>
                            ${isSelected ? '<i class="bx bx-check svc-combobox-check" aria-hidden="true"></i>' : ''}
                        </span>
                    </div>
                `;
            });
            st.menu.innerHTML = html;
        }

        function openMultiServiceCombobox(prefix, showAll = false) {
            const st = complaintMultiServiceState[prefix];
            if (!st) return;
            Object.keys(complaintMultiServiceState).forEach(k => {
                if (k !== prefix) closeMultiServiceCombobox(k);
            });
            st.isOpen = true;
            st.wrap.classList.add('is-open');
            st.menu.classList.remove('d-none');
            st.input.setAttribute('aria-expanded', 'true');
            renderMultiServiceMenu(prefix, showAll ? '' : st.input.value);
        }

        window.setMultiServiceSelection = function (prefix, items) {
            const st = complaintMultiServiceState[prefix];
            if (!st) return;
            const clean = [];
            const seen = new Set();
            (Array.isArray(items) ? items : []).forEach(raw => {
                if (!raw || !raw.name) return;
                const type = raw.type || 'service';
                const id = raw.id ? Number(raw.id) : null;
                const isFreebie = Boolean(raw.is_freebie);
                const baseKey = id ? `${type}:${id}` : `${type}:${String(raw.name).toLowerCase()}`;
                const key = raw.key || (isFreebie ? `${baseKey}:freebie` : baseKey);
                if (seen.has(key)) return;
                seen.add(key);
                clean.push({
                    key,
                    type,
                    id,
                    name: String(raw.name),
                    is_freebie: isFreebie,
                    source_label: raw.source_label || null,
                });
            });
            st.selected = clean;
            st.input.value = '';
            renderMultiServiceChips(prefix);
            if (st.isOpen) {
                renderMultiServiceMenu(prefix, '');
            }
        };

        window.getMultiServiceSelection = function (prefix) {
            return (complaintMultiServiceState[prefix]?.selected || []).slice();
        };

        function wireMultiServiceCombobox(prefix) {
            const wrap = document.getElementById(`${prefix}ServiceWrap`);
            const input = document.getElementById(`${prefix}ServiceInput`);
            const menu = document.getElementById(`${prefix}ServiceMenu`);
            const hidden = document.getElementById(`${prefix}Service`);
            const jsonInput = document.getElementById(`${prefix}ServicesReceivedJson`);
            const chipsEl = document.getElementById(`${prefix}ServiceChips`);
            const freebieWrapEl = document.getElementById(`${prefix}FreebieChipsWrap`);
            const freebieChipsEl = document.getElementById(`${prefix}FreebieChips`);
            const clearBtn = document.getElementById(`${prefix}ServiceClear`);
            const toggleBtn = document.getElementById(`${prefix}ServiceToggle`);
            if (!wrap || !input || !menu) return;
            if (wrap.dataset.multiWired === '1') return;
            wrap.dataset.multiWired = '1';

            complaintMultiServiceState[prefix] = {
                wrap, input, menu, hidden, jsonInput, chipsEl, freebieWrapEl, freebieChipsEl, clearBtn, toggleBtn,
                isOpen: false,
                highlightedIdx: -1,
                filtered: [],
                selected: [],
            };

            const toggleItem = (item) => {
                const st = complaintMultiServiceState[prefix];
                const exists = st.selected.some(s => s.key === item.key);
                if (exists) {
                    st.selected = st.selected.filter(s => s.key !== item.key);
                } else {
                    st.selected.push({
                        key: item.key,
                        type: item.type,
                        id: item.id,
                        name: item.name,
                        is_freebie: Boolean(item.is_freebie),
                        source_label: item.source_label || null,
                    });
                }
                input.value = '';
                renderMultiServiceChips(prefix);
                renderMultiServiceMenu(prefix, '');
                input.focus();
            };

            input.addEventListener('focus', () => openMultiServiceCombobox(prefix, true));
            input.addEventListener('click', () => {
                if (!complaintMultiServiceState[prefix].isOpen) openMultiServiceCombobox(prefix, true);
            });
            input.addEventListener('input', () => {
                complaintMultiServiceState[prefix].highlightedIdx = 0;
                openMultiServiceCombobox(prefix, false);
            });
            input.addEventListener('keydown', (e) => {
                const st = complaintMultiServiceState[prefix];
                if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    if (!st.isOpen) openMultiServiceCombobox(prefix, true);
                    if (!st.filtered.length) return;
                    st.highlightedIdx = (st.highlightedIdx + 1) % st.filtered.length;
                    renderMultiServiceMenu(prefix, input.value);
                } else if (e.key === 'ArrowUp') {
                    e.preventDefault();
                    if (!st.isOpen) openMultiServiceCombobox(prefix, true);
                    if (!st.filtered.length) return;
                    st.highlightedIdx = st.highlightedIdx <= 0 ? st.filtered.length - 1 : st.highlightedIdx - 1;
                    renderMultiServiceMenu(prefix, input.value);
                } else if (e.key === 'Enter' && st.isOpen) {
                    e.preventDefault();
                    const pick = st.filtered[st.highlightedIdx] || (st.filtered.length === 1 ? st.filtered[0] : null);
                    if (pick) toggleItem(pick);
                } else if (e.key === 'Escape' && st.isOpen) {
                    e.preventDefault();
                    e.stopPropagation();
                    closeMultiServiceCombobox(prefix);
                }
            });

            menu.addEventListener('mousedown', (e) => {
                const opt = e.target.closest('.svc-combobox-option');
                if (!opt) return;
                e.preventDefault();
                const idx = Number(opt.dataset.multiIdx);
                const pick = complaintMultiServiceState[prefix].filtered[idx];
                if (pick) toggleItem(pick);
            });

            const onChipRemoveClick = (e) => {
                const btn = e.target.closest('.svc-chip-remove');
                if (!btn) return;
                e.preventDefault();
                const key = btn.dataset.removeKey;
                const st = complaintMultiServiceState[prefix];
                st.selected = st.selected.filter(i => i.key !== key);
                renderMultiServiceChips(prefix);
                if (st.isOpen) renderMultiServiceMenu(prefix, input.value);
            };
            chipsEl?.addEventListener('click', onChipRemoveClick);
            freebieChipsEl?.addEventListener('click', onChipRemoveClick);

            clearBtn?.addEventListener('click', (e) => {
                e.preventDefault();
                e.stopPropagation();
                setMultiServiceSelection(prefix, []);
                input.focus();
                openMultiServiceCombobox(prefix, true);
            });

            toggleBtn?.addEventListener('mousedown', (e) => {
                e.preventDefault();
                const st = complaintMultiServiceState[prefix];
                if (st.isOpen) closeMultiServiceCombobox(prefix);
                else {
                    input.focus();
                    openMultiServiceCombobox(prefix, true);
                }
            });

            document.addEventListener('mousedown', (e) => {
                if (!wrap.contains(e.target)) closeMultiServiceCombobox(prefix);
            });
        }

        function triggerComplaintBookingAutoPull() {
            const dateVal = document.getElementById('coQaDate')?.value || '';
            const customerId = document.getElementById('coQaClientId')?.value || '';
            const customerName = document.getElementById('coQaClientName')?.value || '';
            const customerPhone = document.getElementById('coQaClientPhone')?.value || '';
            const banner = document.getElementById('coQaBookingLookupStatus');
            const apptIdInput = document.getElementById('coQaAppointmentId');

            if (!dateVal || (!customerId && !customerPhone && !customerName)) {
                if (banner) {
                    banner.classList.add('d-none');
                    banner.textContent = '';
                }
                if (apptIdInput) apptIdInput.value = '';
                return;
            }

            if (banner) {
                banner.className = 'cmp-autopull-banner';
                banner.innerHTML = '<span class="spinner-border spinner-border-sm"></span><span>Checking bookings for this client on ' + escapeHtml(dateVal) + '...</span>';
            }

            const params = new URLSearchParams({ date: dateVal });
            if (customerId) params.set('customer_id', customerId);
            if (customerPhone) params.set('customer_phone', customerPhone);
            if (customerName) params.set('customer_name', customerName);

            fetch(`${COMPLAINT_LOOKUP_URL}?${params.toString()}`, {
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            })
                .then(r => r.json())
                .then(data => {
                    if (!data || !data.found) {
                        if (apptIdInput) apptIdInput.value = '';
                        if (banner) {
                            banner.className = 'cmp-autopull-banner is-empty';
                            banner.innerHTML = '<i class="bx bx-info-circle"></i><span>No booking found for this client on <strong>' + escapeHtml(dateVal) + '</strong> — select Branch and Services Received manually.</span>';
                        }
                        return;
                    }

                    if (apptIdInput) apptIdInput.value = data.appointment_id ? String(data.appointment_id) : '';
                    const branchSel = document.getElementById('coQaBranch');
                    if (branchSel && data.branch) branchSel.value = data.branch;
                    const timeEl = document.getElementById('coQaTime');
                    if (timeEl && data.time) timeEl.value = data.time;

                    if (Array.isArray(data.services_received) && data.services_received.length) {
                        setMultiServiceSelection('coQa', data.services_received);
                    }

                    if (Array.isArray(data.staff_ids) && data.staff_ids.length) {
                        const staffValInput = document.getElementById('coQaStaffValue');
                        if (staffValInput && !staffValInput.value) {
                            staffValInput.value = data.staff_ids.join(',');
                            renderStaffTagSelect('coQa');
                        }
                    }

                    const paidCount = (data.paid_services || []).length;
                    const freebieCount = (data.freebie_services || []).length;
                    const parts = [];
                    if (paidCount > 0) parts.push(`${paidCount} ${paidCount === 1 ? 'service' : 'services'}`);
                    if (freebieCount > 0) parts.push(`${freebieCount} ${freebieCount === 1 ? 'freebie' : 'freebies'}`);
                    const countText = parts.length ? ` (${parts.join(' + ')})` : '';
                    const branchText = data.branch_label ? ` at ${data.branch_label}` : '';

                    if (banner) {
                        banner.className = 'cmp-autopull-banner is-found';
                        banner.innerHTML = `<i class="bx bx-check-circle"></i><span>Auto-pulled from ${data.bookings_count > 1 ? data.bookings_count + ' bookings' : 'booking'} on <strong>${escapeHtml(dateVal)}</strong>${escapeHtml(branchText)}${escapeHtml(countText)}. You can edit Services Received below if needed.</span>`;
                    }
                })
                .catch(() => {
                    if (banner) banner.classList.add('d-none');
                });
        }

        function findServiceById(serviceId) {
            if (serviceId === null || serviceId === undefined || serviceId === '') return null;
            const numId = Number(serviceId);
            return ALL_SERVICES.find(s => Number(s.id) === numId) || null;
        }

        function closeServiceCombobox(prefix, restoreCommitted = true) {
            const st = serviceComboboxState[prefix];
            if (!st) return;
            st.isOpen = false;
            st.highlightedIdx = -1;
            st.wrap.classList.remove('is-open');
            st.menu.classList.add('d-none');
            st.input.setAttribute('aria-expanded', 'false');

            if (restoreCommitted) {
                const committed = findServiceById(st.hidden.value);
                st.input.value = committed ? committed.name : '';
                st.clearBtn?.classList.toggle('d-none', !committed);
            }
        }

        function renderServiceComboboxOptions(prefix, queryText) {
            const st = serviceComboboxState[prefix];
            if (!st) return;
            const q = String(queryText || '').trim().toLowerCase();
            const currentId = st.hidden.value ? Number(st.hidden.value) : null;

            const filtered = q === ''
                ? ALL_SERVICES
                : ALL_SERVICES.filter(s => String(s.name || '').toLowerCase().includes(q));
            st.filtered = filtered;

            if (!filtered.length) {
                st.highlightedIdx = -1;
                st.menu.innerHTML = '<div class="svc-combobox-empty">No matching services</div>';
                return;
            }

            if (st.highlightedIdx >= filtered.length) {
                st.highlightedIdx = 0;
            }
            if (st.highlightedIdx < 0) {
                const selectedIdx = currentId ? filtered.findIndex(s => Number(s.id) === currentId) : -1;
                st.highlightedIdx = selectedIdx >= 0 ? selectedIdx : (q !== '' ? 0 : -1);
            }

            st.menu.innerHTML = filtered.map((svc, idx) => {
                const isSelected = currentId !== null && Number(svc.id) === currentId;
                const isHi = idx === st.highlightedIdx;
                return `
                    <div class="svc-combobox-option ${isSelected ? 'is-selected' : ''} ${isHi ? 'is-highlighted' : ''}"
                         role="option"
                         aria-selected="${isSelected ? 'true' : 'false'}"
                         data-svc-id="${svc.id}"
                         data-svc-idx="${idx}">
                        <span>${escapeHtml(svc.name)}</span>
                        ${isSelected ? '<i class="bx bx-check svc-combobox-check" aria-hidden="true"></i>' : ''}
                    </div>
                `;
            }).join('');

            if (st.highlightedIdx >= 0) {
                const activeEl = st.menu.querySelector(`.svc-combobox-option[data-svc-idx="${st.highlightedIdx}"]`);
                activeEl?.scrollIntoView({ block: 'nearest' });
            }
        }

        function openServiceCombobox(prefix, showAll = false) {
            const st = serviceComboboxState[prefix];
            if (!st) return;
            Object.keys(serviceComboboxState).forEach(k => {
                if (k !== prefix) closeServiceCombobox(k, true);
            });
            st.isOpen = true;
            st.wrap.classList.add('is-open');
            st.menu.classList.remove('d-none');
            st.input.setAttribute('aria-expanded', 'true');
            renderServiceComboboxOptions(prefix, showAll ? '' : st.input.value);
        }

        window.setServiceComboboxValue = function (prefix, serviceId, fallbackName = '') {
            const st = serviceComboboxState[prefix];
            if (!st) return;
            const svc = findServiceById(serviceId);
            if (svc) {
                st.hidden.value = String(svc.id);
                st.input.value = svc.name;
                st.clearBtn?.classList.remove('d-none');
                st.wrap.classList.remove('is-invalid');
            } else if (fallbackName && fallbackName !== '—') {
                const byName = ALL_SERVICES.find(s => String(s.name || '').toLowerCase() === String(fallbackName).trim().toLowerCase());
                if (byName) {
                    st.hidden.value = String(byName.id);
                    st.input.value = byName.name;
                    st.clearBtn?.classList.remove('d-none');
                    st.wrap.classList.remove('is-invalid');
                } else {
                    st.hidden.value = '';
                    st.input.value = '';
                    st.clearBtn?.classList.add('d-none');
                    st.wrap.classList.remove('is-invalid');
                }
            } else {
                st.hidden.value = '';
                st.input.value = '';
                st.clearBtn?.classList.add('d-none');
                st.wrap.classList.remove('is-invalid');
            }
            closeServiceCombobox(prefix, false);
        };

        function wireServiceCombobox(prefix, initialServiceId = null) {
            const wrap = document.getElementById(`${prefix}ServiceWrap`);
            const input = document.getElementById(`${prefix}ServiceInput`);
            const menu = document.getElementById(`${prefix}ServiceMenu`);
            const hidden = document.getElementById(`${prefix}Service`);
            const clearBtn = document.getElementById(`${prefix}ServiceClear`);
            const toggleBtn = document.getElementById(`${prefix}ServiceToggle`);
            if (!wrap || !input || !menu || !hidden) return;

            if (wrap.dataset.wired === '1') {
                if (initialServiceId !== null) {
                    setServiceComboboxValue(prefix, initialServiceId);
                }
                return;
            }
            wrap.dataset.wired = '1';

            serviceComboboxState[prefix] = {
                wrap,
                input,
                menu,
                hidden,
                clearBtn,
                toggleBtn,
                isOpen: false,
                highlightedIdx: -1,
                filtered: ALL_SERVICES.slice(),
            };

            const selectOptionById = (svcId) => {
                setServiceComboboxValue(prefix, svcId);
                hidden.dispatchEvent(new Event('change', { bubbles: true }));
            };

            input.addEventListener('focus', () => {
                // When a service is already committed, show all options so the user can easily switch
                const hasCommitted = Boolean(hidden.value);
                openServiceCombobox(prefix, hasCommitted);
            });

            input.addEventListener('click', () => {
                const st = serviceComboboxState[prefix];
                if (!st.isOpen) {
                    openServiceCombobox(prefix, Boolean(hidden.value));
                }
            });

            input.addEventListener('input', () => {
                const st = serviceComboboxState[prefix];
                const rawVal = input.value;
                const committed = findServiceById(hidden.value);

                // Clear hidden value whenever the typed text diverges from the committed service
                if (!committed || committed.name.toLowerCase() !== rawVal.trim().toLowerCase()) {
                    hidden.value = '';
                }
                clearBtn?.classList.toggle('d-none', rawVal.trim() === '');
                wrap.classList.remove('is-invalid');
                st.highlightedIdx = 0;
                openServiceCombobox(prefix, false);
            });

            input.addEventListener('keydown', (e) => {
                const st = serviceComboboxState[prefix];
                if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    if (!st.isOpen) {
                        openServiceCombobox(prefix, Boolean(hidden.value));
                        if (st.filtered.length) {
                            st.highlightedIdx = st.highlightedIdx >= 0 ? st.highlightedIdx : 0;
                            renderServiceComboboxOptions(prefix, hidden.value ? '' : input.value);
                        }
                        return;
                    }
                    if (!st.filtered.length) return;
                    st.highlightedIdx = (st.highlightedIdx + 1) % st.filtered.length;
                    renderServiceComboboxOptions(prefix, hidden.value && input.value === findServiceById(hidden.value)?.name ? '' : input.value);
                } else if (e.key === 'ArrowUp') {
                    e.preventDefault();
                    if (!st.isOpen) {
                        openServiceCombobox(prefix, Boolean(hidden.value));
                        if (st.filtered.length) {
                            st.highlightedIdx = st.filtered.length - 1;
                            renderServiceComboboxOptions(prefix, hidden.value ? '' : input.value);
                        }
                        return;
                    }
                    if (!st.filtered.length) return;
                    st.highlightedIdx = st.highlightedIdx <= 0 ? st.filtered.length - 1 : st.highlightedIdx - 1;
                    renderServiceComboboxOptions(prefix, hidden.value && input.value === findServiceById(hidden.value)?.name ? '' : input.value);
                } else if (e.key === 'Enter') {
                    if (st.isOpen) {
                        e.preventDefault();
                        const pick = st.filtered[st.highlightedIdx] || (st.filtered.length === 1 ? st.filtered[0] : null);
                        if (pick) {
                            selectOptionById(pick.id);
                        }
                    }
                } else if (e.key === 'Escape') {
                    if (st.isOpen) {
                        e.preventDefault();
                        e.stopPropagation();
                        closeServiceCombobox(prefix, true);
                    }
                } else if (e.key === 'Tab') {
                    closeServiceCombobox(prefix, true);
                }
            });

            menu.addEventListener('mousedown', (e) => {
                const optionEl = e.target.closest('.svc-combobox-option');
                if (!optionEl) return;
                e.preventDefault();
                selectOptionById(optionEl.dataset.svcId);
            });

            clearBtn?.addEventListener('click', (e) => {
                e.preventDefault();
                e.stopPropagation();
                hidden.value = '';
                input.value = '';
                clearBtn.classList.add('d-none');
                wrap.classList.remove('is-invalid');
                input.focus();
                openServiceCombobox(prefix, true);
            });

            toggleBtn?.addEventListener('mousedown', (e) => {
                e.preventDefault();
                const st = serviceComboboxState[prefix];
                if (st.isOpen) {
                    closeServiceCombobox(prefix, true);
                } else {
                    input.focus();
                    openServiceCombobox(prefix, Boolean(hidden.value));
                }
            });

            const seedId = initialServiceId !== null ? initialServiceId : hidden.value;
            if (seedId) {
                setServiceComboboxValue(prefix, seedId);
            }
        }

        document.addEventListener('mousedown', function (e) {
            Object.keys(serviceComboboxState).forEach(prefix => {
                const st = serviceComboboxState[prefix];
                if (st && st.isOpen && !st.wrap.contains(e.target)) {
                    closeServiceCombobox(prefix, true);
                }
            });
        });

        function plainOptionsHtml(list, selected) {
            return list.map(v => `<option value="${v}" ${v === selected ? 'selected' : ''}>${v}</option>`).join('');
        }

        function branchLabel(code) {
            return COMPLAINT_BRANCHES[code] || code || '—';
        }

        function branchOptionsHtml(selected) {
            let opts = '<option value="">Select branch</option>';
            opts += Object.keys(COMPLAINT_BRANCHES).map(code => `<option value="${code}" ${code === selected ? 'selected' : ''}>${COMPLAINT_BRANCHES[code]}</option>`).join('');
            return opts;
        }

        function complaintOptionsHtml(selectedId) {
            let opts = '<option value="">No linked complaint</option>';
            opts += OPEN_COMPLAINTS.map(c => `<option value="${c.id}" ${c.id === selectedId ? 'selected' : ''}>${escapeHtml(c.reference_number)} — ${escapeHtml(c.staff_name)} (${c.complaint_date_label})</option>`).join('');
            return opts;
        }

        function complaintLabel(id) {
            if (!id) return '—';
            const c = OPEN_COMPLAINTS.find(x => x.id === id);
            return c ? escapeHtml(c.reference_number) : '—';
        }

        /* ---------- CLIENT PICKER (search existing customers / quick-add new) ---------- */
        const clientPickerTimers = {};

        function clientPickerCellHtml(prefix, name, phone) {
            const display = name ? (phone ? `${name} (${phone})` : name) : '';
            return `
                <div class="client-picker">
                    <input type="text" class="form-control form-control-sm" id="${prefix}ClientQuery" placeholder="Search client (name/phone)" autocomplete="off" value="${escapeHtml(display)}">
                    <input type="hidden" data-field="customer_name" id="${prefix}ClientName" value="${escapeHtml(name || '')}">
                    <input type="hidden" data-field="customer_phone" id="${prefix}ClientPhone" value="${escapeHtml(phone || '')}">
                    <div class="client-picker-results d-none" id="${prefix}ClientResults"></div>
                </div>
                <button type="button" class="btn btn-link btn-sm p-0 mt-1" onclick="openQuickAddClientModal('${prefix}')">+ Add new client</button>
            `;
        }

        function wireClientPicker(prefix) {
            const input = document.getElementById(prefix + 'ClientQuery');
            if (!input || input.dataset.wired) return;
            input.dataset.wired = '1';

            input.addEventListener('input', function () {
                const nameField = document.getElementById(prefix + 'ClientName');
                const phoneField = document.getElementById(prefix + 'ClientPhone');
                const idField = document.getElementById(prefix + 'ClientId');
                if (nameField) nameField.value = '';
                if (phoneField) phoneField.value = '';
                if (idField) idField.value = '';
                if (prefix === 'coQa') {
                    document.getElementById('coQaBookingLookupStatus')?.classList.add('d-none');
                }

                clearTimeout(clientPickerTimers[prefix]);
                const q = this.value.trim();
                const results = document.getElementById(prefix + 'ClientResults');
                if (!q) {
                    results?.classList.add('d-none');
                    if (results) results.innerHTML = '';
                    return;
                }
                clientPickerTimers[prefix] = setTimeout(() => searchClients(prefix, q), 300);
            });

            input.addEventListener('blur', function () {
                setTimeout(() => document.getElementById(prefix + 'ClientResults')?.classList.add('d-none'), 150);
            });
        }

        function searchClients(prefix, q) {
            fetch(`${CUSTOMER_SEARCH_URL}?q=` + encodeURIComponent(q))
                .then(r => r.json())
                .then(list => {
                    const box = document.getElementById(prefix + 'ClientResults');
                    if (!box) return;
                    if (!list.length) {
                        box.innerHTML = '<div class="client-picker-result text-muted">No matches — use "+ Add new client".</div>';
                    } else {
                        box.innerHTML = list.map(c => `
                            <div class="client-picker-result" data-id="${c.id}" data-name="${escapeHtml(c.name)}" data-phone="${escapeHtml(c.phone)}">
                                ${escapeHtml(c.name)} <span class="cpr-phone">${escapeHtml(c.phone)}</span>
                            </div>
                        `).join('');
                        box.querySelectorAll('.client-picker-result').forEach(row => {
                            row.addEventListener('mousedown', function (e) {
                                e.preventDefault();
                                selectClient(prefix, this.dataset.name, this.dataset.phone, this.dataset.id);
                            });
                        });
                    }
                    box.classList.remove('d-none');
                });
        }

        function selectClient(prefix, name, phone, customerId = '') {
            const query = document.getElementById(prefix + 'ClientQuery');
            const nameField = document.getElementById(prefix + 'ClientName');
            const phoneField = document.getElementById(prefix + 'ClientPhone');
            const idField = document.getElementById(prefix + 'ClientId');
            if (query) query.value = phone ? `${name} (${phone})` : name;
            if (nameField) nameField.value = name || '';
            if (phoneField) phoneField.value = phone || '';
            if (idField) idField.value = customerId || '';
            document.getElementById(prefix + 'ClientResults')?.classList.add('d-none');
            if (prefix === 'coQa') {
                triggerComplaintBookingAutoPull();
            }
        }

        let activeClientPrefix = null;
        window.openQuickAddClientModal = function (prefix) {
            activeClientPrefix = prefix;
            document.getElementById('qacName').value = '';
            document.getElementById('qacPhone').value = '';
            new bootstrap.Modal(document.getElementById('quickAddClientModal')).show();
        };

        const qacConfirmBtn = document.getElementById('qacConfirmBtn');
        if (qacConfirmBtn) {
            qacConfirmBtn.addEventListener('click', function () {
                const name = document.getElementById('qacName').value.trim();
                const phone = document.getElementById('qacPhone').value.trim();
                if (!name || !phone) {
                    showStaffToast('Enter both a name and a contact number.', 'error');
                    return;
                }
                if (activeClientPrefix) selectClient(activeClientPrefix, name, phone);
                bootstrap.Modal.getInstance(document.getElementById('quickAddClientModal'))?.hide();
            });
        }

        window.toggleDeductionAmount = function (prefix, value) {
            const amountInput = document.getElementById(prefix + 'DeductionAmount');
            if (!amountInput) return;
            amountInput.classList.toggle('d-none', value !== 'Y');
            if (value !== 'Y') amountInput.value = '';
        };

        function readRowFields(row) {
            const fields = {};
            row.querySelectorAll('[data-field]').forEach(input => {
                if (input.dataset.multi === '1') {
                    fields[input.dataset.field] = input.value ? input.value.split(',') : [];
                } else if (input.tagName === 'SELECT' && input.multiple) {
                    fields[input.dataset.field] = Array.from(input.selectedOptions).map(o => o.value);
                } else {
                    fields[input.dataset.field] = input.value;
                }
            });
            return fields;
        }

        function jsonFetch(url, method, body) {
            return fetch(url, {
                    method,
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': CSRF_TOKEN,
                        'Accept': 'application/json'
                    },
                    body: JSON.stringify(body)
                })
                .then(r => r.json().then(data => ({ ok: r.ok, data })));
        }

        function jsonDelete(url) {
            return fetch(url, { method: 'DELETE', headers: { 'X-CSRF-TOKEN': CSRF_TOKEN, 'Accept': 'application/json' } })
                .then(r => r.json().then(data => ({ ok: r.ok, data })));
        }

        function maybeShowEmptyState(tableSelector, emptyId, colspan, message) {
            const tbody = document.querySelector(`${tableSelector} tbody`);
            if (tbody.querySelectorAll('tr[data-entry-row]').length === 0 && !document.getElementById(emptyId)) {
                const tr = document.createElement('tr');
                tr.id = emptyId;
                tr.innerHTML = `<td colspan="${colspan}" class="text-center text-muted py-4">${message}</td>`;
                tbody.appendChild(tr);
            }
        }

        function actionsHtml(id, mode, editFn, deleteFn, saveFn, cancelFn) {
            if (!CAN_EDIT_STAFF) return '';
            if (mode === 'edit') {
                return `<div class="d-flex gap-1 justify-content-end">
                    <button type="button" class="btn btn-sm btn-primary" onclick="${saveFn}(${id})" title="Save"><i class="bi bi-check-lg"></i></button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="${cancelFn}(${id})" title="Cancel"><i class="bi bi-x-lg"></i></button>
                </div>`;
            }
            return `<div class="d-flex gap-1 justify-content-end">
                <button type="button" class="btn btn-sm btn-outline-warning" onclick="${editFn}(${id})" title="Edit"><i class="bi bi-pencil-square"></i></button>
                <button type="button" class="btn btn-sm btn-outline-danger" onclick="${deleteFn}(${id})" title="Delete"><i class="bi bi-trash"></i></button>
            </div>`;
        }

        /* ---------- OVERTIME ---------- */
        let otEntries = {};
        document.querySelectorAll('#overtimeTable tr[data-entry-row]').forEach(row => {
            const entry = JSON.parse(row.dataset.entry);
            otEntries[entry.id] = entry;
        });

        function otViewRowHtml(e) {
            return `
                <td>${e.entry_date_label}</td>
                <td class="fw-semibold">${escapeHtml(e.staff_name)}</td>
                <td>${e.hours}</td>
                <td>${e.rate !== null ? 'QAR ' + Number(e.rate).toFixed(2) : 'Default'}</td>
                <td>QAR ${Number(e.pay).toFixed(2)}</td>
                <td>${escapeHtml(e.note) || '—'}</td>
                <td class="text-end">${actionsHtml(e.id, 'view', 'startEditOt', 'deleteOt')}</td>
            `;
        }

        function otEditRowHtml(e) {
            return `
                <td><input type="date" class="form-control form-control-sm" data-field="entry_date" value="${e.entry_date}"></td>
                <td><select class="form-select form-select-sm" data-field="staff_id">${staffOptionsHtml(e.staff_id)}</select></td>
                <td><input type="number" min="0.25" max="24" step="0.25" class="form-control form-control-sm" data-field="hours" value="${e.hours}"></td>
                <td><input type="number" min="0" step="0.01" class="form-control form-control-sm" data-field="rate" placeholder="Default" value="${e.rate !== null ? e.rate : ''}"></td>
                <td class="text-muted small">—</td>
                <td><input type="text" class="form-control form-control-sm" data-field="note" value="${escapeHtml(e.note || '')}"></td>
                <td class="text-end">${actionsHtml(e.id, 'edit', '', '', 'saveEditOt', 'cancelEditOt')}</td>
            `;
        }

        window.startEditOt = function (id) {
            const row = document.querySelector(`#overtimeTable tr[data-entry-row="${id}"]`);
            if (row) row.innerHTML = otEditRowHtml(otEntries[id]);
        };
        window.cancelEditOt = function (id) {
            const row = document.querySelector(`#overtimeTable tr[data-entry-row="${id}"]`);
            if (row) row.innerHTML = otViewRowHtml(otEntries[id]);
        };
        window.saveEditOt = function (id) {
            const row = document.querySelector(`#overtimeTable tr[data-entry-row="${id}"]`);
            jsonFetch(`/staff-overtime/${id}`, 'PUT', readRowFields(row)).then(({ ok, data }) => {
                if (ok && data.success) {
                    otEntries[id] = data.entry;
                    row.innerHTML = otViewRowHtml(data.entry);
                    showStaffToast(data.message || 'Overtime entry updated.');
                } else {
                    const firstError = data.errors ? Object.values(data.errors)[0][0] : (data.message || 'Could not update entry.');
                    showStaffToast(firstError, 'error');
                }
            });
        };
        window.deleteOt = function (id) {
            if (!confirm('Delete this overtime entry?')) return;
            jsonDelete(`/staff-overtime/${id}`).then(({ ok, data }) => {
                if (ok && data.success) {
                    showStaffToast(data.message || 'Overtime entry deleted.');
                    window.location.reload();
                } else {
                    showStaffToast(data.message || 'Could not delete entry.', 'error');
                }
            });
        };

        const otQaSaveBtn = document.getElementById('otQaSaveBtn');
        if (otQaSaveBtn) {
            otQaSaveBtn.addEventListener('click', function () {
                const hoursVal = Number(document.getElementById('otQaHours').value || 0);
                const minutesVal = Number(document.getElementById('otQaMinutes').value || 0);
                const customerInput = document.getElementById('otQaCustomerName');
                const fields = {
                    entry_date: document.getElementById('otQaDate').value,
                    staff_id: document.getElementById('otQaStaff').value,
                    hours: hoursVal,
                    minutes: minutesVal,
                    rate: document.getElementById('otQaRate').value,
                    customer_name: customerInput ? customerInput.value.trim() : '',
                    note: document.getElementById('otQaNote').value,
                };
                if (customerInput && !customerInput.checkValidity()) {
                    customerInput.reportValidity();
                    return;
                }
                if (!fields.entry_date || !fields.staff_id || (hoursVal <= 0 && minutesVal <= 0) || !fields.customer_name) {
                    showStaffToast('Date, staff, overtime duration (hours or minutes), and customer name are required.', 'error');
                    return;
                }
                if (minutesVal < 0 || minutesVal > 59) {
                    showStaffToast('Minutes must be between 0 and 59.', 'error');
                    return;
                }
                jsonFetch(`{{ route('staff-overtime.store') }}`, 'POST', fields).then(({ ok, data }) => {
                    if (ok && data.success) {
                        bootstrap.Modal.getInstance(document.getElementById('logOvertimeModal'))?.hide();
                        showStaffToast(data.message || 'Overtime entry logged.');
                        window.location.reload();
                    } else {
                        const firstError = data.errors ? Object.values(data.errors)[0][0] : (data.message || 'Could not add entry.');
                        showStaffToast(firstError, 'error');
                    }
                });
            });
        }

        /* ---------- COMPLAINTS ---------- */
        let coEntries = {};
        document.querySelectorAll('#complaintsTable tr[data-entry-row]').forEach(row => {
            const entry = JSON.parse(row.dataset.entry);
            coEntries[entry.id] = entry;
        });

        function coActionsHtml(id, mode) {
            if (!CAN_EDIT_STAFF) return '';
            if (mode === 'edit') {
                return `<div class="d-flex gap-1 justify-content-end" onclick="event.stopPropagation();">
                    <button type="button" class="btn btn-sm btn-primary" onclick="event.stopPropagation(); saveEditCo(${id})" title="Save"><i class="bi bi-check-lg"></i></button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="event.stopPropagation(); cancelEditCo(${id})" title="Cancel"><i class="bi bi-x-lg"></i></button>
                </div>`;
            }
            const noticeBtn = CAN_MANAGE_HR_RESOLUTION
                ? `<button type="button" class="btn btn-sm btn-outline-info" onclick="event.stopPropagation(); openGenerateNoticeModal(${id})" title="Generate staff notice"><i class="bi bi-file-earmark-text"></i></button>`
                : '';
            return `<div class="d-flex gap-1 justify-content-end" onclick="event.stopPropagation();">
                ${noticeBtn}
                <button type="button" class="btn btn-sm btn-outline-warning" onclick="event.stopPropagation(); openEditComplaintModal(${id})" title="Edit What Happened & Corrective Action"><i class="bi bi-pencil-square"></i></button>
                <button type="button" class="btn btn-sm btn-outline-danger" onclick="event.stopPropagation(); deleteCo(${id})" title="Delete"><i class="bi bi-trash"></i></button>
            </div>`;
        }

        function coDeductionCellHtml(e) {
            return e.deduction_applied === 'Y'
                ? `<span class="status-badge open">QAR ${Number(e.deduction_amount).toFixed(2)}</span>`
                : '<span class="text-muted small">No</span>';
        }

        function coViewRowHtml(e) {
            return `
                <td>
                    <div class="d-flex align-items-center">
                        <i class="bx bx-chevron-right payroll-chevron me-1"></i>
                        <div>
                            <span class="ref-badge">${escapeHtml(e.reference_number)}</span>
                            ${e.notice_count > 0 ? `<div class="text-muted small mt-1">${e.notice_count} notice${e.notice_count > 1 ? 's' : ''}</div>` : ''}
                        </div>
                    </div>
                </td>
                <td>${e.complaint_date_label}<div class="text-muted small">${e.time_label}</div></td>
                <td>${branchLabel(e.branch)}</td>
                <td>${escapeHtml(e.customer_name)}<div class="text-muted small">${escapeHtml(e.customer_phone) || '—'}</div></td>
                <td>${escapeHtml(e.service_name) || '—'}</td>
                <td>${escapeHtml(e.category)}</td>
                <td class="fw-semibold">${escapeHtml(e.staff_names)}</td>
                <td>${coDeductionCellHtml(e)}</td>
                <td>${escapeHtml(e.description)}</td>
                <td class="text-end" onclick="event.stopPropagation();">${coActionsHtml(e.id, 'view')}</td>
            `;
        }

        function coEditRowHtml(e) {
            const prefix = `coEdit${e.id}`;
            return `
                <td class="text-muted small">${escapeHtml(e.reference_number)}</td>
                <td>
                    <input type="date" class="form-control form-control-sm mb-1" data-field="complaint_date" value="${e.complaint_date}">
                    <input type="time" class="form-control form-control-sm" data-field="complaint_time" value="${e.complaint_time || ''}">
                </td>
                <td><select class="form-select form-select-sm" data-field="branch">${branchOptionsHtml(e.branch)}</select></td>
                <td>${clientPickerCellHtml(prefix, e.customer_name, e.customer_phone)}</td>
                <td>${serviceComboboxCellHtml(prefix, e.service_id)}</td>
                <td><select class="form-select form-select-sm" data-field="category">${plainOptionsHtml(COMPLAINT_CATEGORIES, e.category)}</select></td>
                <td>${staffTagSelectHtml(prefix, e.staff_ids)}</td>
                <td>${CAN_MANAGE_HR_RESOLUTION ? `
                    <select class="form-select form-select-sm" data-field="deduction_applied" onchange="toggleDeductionAmount('${prefix}', this.value)">
                        <option value="N" ${e.deduction_applied === 'N' ? 'selected' : ''}>No</option>
                        <option value="Y" ${e.deduction_applied === 'Y' ? 'selected' : ''}>Yes</option>
                    </select>
                    <input type="number" min="0" step="0.01" class="form-control form-control-sm mt-1 ${e.deduction_applied === 'Y' ? '' : 'd-none'}" data-field="deduction_amount" id="${prefix}DeductionAmount" placeholder="QAR" value="${e.deduction_amount || ''}">
                ` : coDeductionCellHtml(e)}</td>
                <td><input type="text" class="form-control form-control-sm" data-field="description" value="${escapeHtml(e.description)}"></td>
                <td class="text-end" onclick="event.stopPropagation();">${coActionsHtml(e.id, 'edit')}</td>
            `;
        }

        window.startEditCo = function (id) {
            const row = document.querySelector(`#complaintsTable tr[data-entry-row="${id}"]`);
            if (!row) return;
            row.removeAttribute('data-bs-toggle');
            row.innerHTML = coEditRowHtml(coEntries[id]);
            wireClientPicker(`coEdit${id}`);
            wireServiceCombobox(`coEdit${id}`, coEntries[id]?.service_id || null);
            renderStaffTagSelect(`coEdit${id}`);
        };
        window.cancelEditCo = function (id) {
            const row = document.querySelector(`#complaintsTable tr[data-entry-row="${id}"]`);
            if (!row) return;
            row.setAttribute('data-bs-toggle', 'collapse');
            row.innerHTML = coViewRowHtml(coEntries[id]);
        };
        window.saveEditCo = function (id) {
            const row = document.querySelector(`#complaintsTable tr[data-entry-row="${id}"]`);
            const fields = readRowFields(row);
            if (!fields.staff_ids || !fields.staff_ids.length) {
                showStaffToast('Select at least one staff member involved.', 'error');
                return;
            }
            if (fields.deduction_applied === 'Y' && !fields.deduction_amount) {
                showStaffToast('Enter a deduction amount, or set Deduction Applied to No.', 'error');
                return;
            }
            jsonFetch(`/staff-complaints/${id}`, 'PUT', fields).then(({ ok, data }) => {
                if (ok && data.success) {
                    showStaffToast(data.message || 'Complaint updated.');
                    window.location.reload();
                } else {
                    const firstError = data.errors ? Object.values(data.errors)[0][0] : (data.message || 'Could not update complaint.');
                    showStaffToast(firstError, 'error');
                }
            });
        };
        window.deleteCo = function (id) {
            if (!confirm('Delete this complaint? Any linked deduction will be removed too.')) return;
            jsonDelete(`/staff-complaints/${id}`).then(({ ok, data }) => {
                if (ok && data.success) {
                    document.querySelector(`#complaintsTable tr[data-entry-row="${id}"]`)?.remove();
                    document.getElementById(`complaint-details-${id}`)?.remove();
                    delete coEntries[id];
                    showStaffToast(data.message || 'Complaint deleted.');
                    maybeShowEmptyState('#complaintsTable', 'coEmptyRow', 10, 'No complaints logged.');
                } else {
                    showStaffToast(data.message || 'Could not delete complaint.', 'error');
                }
            });
        };

        /* ---------- GENERATE STAFF NOTICE MODAL (from a complaint) ---------- */
        let activeNoticeComplaintId = null;

        window.openGenerateNoticeModal = function (id) {
            if (!CAN_MANAGE_HR_RESOLUTION) return;
            const e = coEntries[id];
            if (!e) return;
            activeNoticeComplaintId = id;

            document.getElementById('gnContext').textContent = `${e.reference_number} — ${e.staff_names}`;
            document.getElementById('gnStaffChecks').innerHTML = (e.staff_ids || []).map(staffId => {
                const staff = ALL_STAFF.find(s => s.id === Number(staffId));
                if (!staff) return '';
                return `<div class="form-check">
                    <input class="form-check-input" type="checkbox" value="${staff.id}" id="gnStaff${staff.id}" checked>
                    <label class="form-check-label" for="gnStaff${staff.id}">${escapeHtml(staff.name)}</label>
                </div>`;
            }).join('');

            document.getElementById('gnType').value = 'Written Warning';
            document.getElementById('gnSubject').value = `Complaint ${e.reference_number}: ${e.category}`;

            // Instant local draft so the modal isn't blank while the AI call is in flight.
            let fallbackSummary = `Complaint ${e.reference_number} logged on ${e.complaint_date_label} at ${branchLabel(e.branch)}.`;
            if (e.service_name) fallbackSummary += ` Service: ${e.service_name}.`;
            fallbackSummary += `\n\n${e.description}`;

            const summaryField = document.getElementById('gnSummary');
            const correctiveField = document.getElementById('gnCorrectiveActions');
            summaryField.value = fallbackSummary;
            correctiveField.value = '';

            new bootstrap.Modal(document.getElementById('generateNoticeModal')).show();
            requestAiNoticeDraft(id, fallbackSummary);
        };

        function requestAiNoticeDraft(complaintId, fallbackSummary) {
            const summaryField = document.getElementById('gnSummary');
            const correctiveField = document.getElementById('gnCorrectiveActions');
            const status = document.getElementById('gnAiStatus');
            const confirmBtn = document.getElementById('gnConfirmBtn');

            status.textContent = 'Drafting with AI…';
            status.classList.remove('d-none', 'text-danger');
            status.classList.add('text-muted');
            summaryField.disabled = true;
            correctiveField.disabled = true;
            confirmBtn.disabled = true;

            fetch(`/staff-complaints/${complaintId}/draft-notice-ai`, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': CSRF_TOKEN, 'Accept': 'application/json' },
                    body: '{}',
                })
                .then(r => r.json().then(data => ({ ok: r.ok, data })))
                .then(({ ok, data }) => {
                    // Only apply the draft if this response still matches the open modal
                    // (guards against a stray response landing after the user moved on).
                    if (activeNoticeComplaintId !== complaintId) return;

                    if (ok && data.success) {
                        summaryField.value = data.summary || fallbackSummary;
                        correctiveField.value = data.corrective_actions || '';
                        if (data.source === 'ai') {
                            status.textContent = 'Drafted with AI — review before sending.';
                            status.classList.remove('text-danger');
                        } else {
                            status.textContent = (data.note || 'Used a standard template — review before sending.');
                            status.classList.add('text-danger');
                        }
                    } else {
                        status.textContent = 'Could not reach AI — using the standard template. Review before sending.';
                        status.classList.add('text-danger');
                    }
                })
                .catch(() => {
                    if (activeNoticeComplaintId !== complaintId) return;
                    status.textContent = 'Could not reach AI — using the standard template. Review before sending.';
                    status.classList.add('text-danger');
                })
                .finally(() => {
                    if (activeNoticeComplaintId !== complaintId) return;
                    summaryField.disabled = false;
                    correctiveField.disabled = false;
                    confirmBtn.disabled = false;
                });
        }

        const gnConfirmBtn = document.getElementById('gnConfirmBtn');
        if (gnConfirmBtn) {
            gnConfirmBtn.addEventListener('click', function () {
                const staffIds = Array.from(document.querySelectorAll('#gnStaffChecks input:checked')).map(c => c.value);
                const fields = {
                    staff_ids: staffIds,
                    type: document.getElementById('gnType').value,
                    subject: document.getElementById('gnSubject').value,
                    summary: document.getElementById('gnSummary').value,
                    corrective_actions: document.getElementById('gnCorrectiveActions').value,
                };
                if (!staffIds.length) {
                    showStaffToast('Select at least one staff member to notify.', 'error');
                    return;
                }
                if (!fields.subject.trim() || !fields.summary.trim()) {
                    showStaffToast('Subject and summary are required.', 'error');
                    return;
                }
                jsonFetch(`/staff-complaints/${activeNoticeComplaintId}/generate-notice`, 'POST', fields).then(({ ok, data }) => {
                    if (ok && data.success) {
                        bootstrap.Modal.getInstance(document.getElementById('generateNoticeModal'))?.hide();
                        showStaffToast(data.message || 'Staff notice(s) issued.');
                        window.location.reload();
                    } else {
                        const firstError = data.errors ? Object.values(data.errors)[0][0] : (data.message || 'Could not draft notice.');
                        showStaffToast(firstError, 'error');
                    }
                });
            });
        }

        window.toggleHrResolutionDeduction = function (complaintId, value) {
            const wrap = document.getElementById(`hrResDedWrap-${complaintId}`);
            const input = document.getElementById(`hrResDedInput-${complaintId}`);
            if (!wrap || !input) return;
            const show = value === 'Y';
            wrap.classList.toggle('d-none', !show);
            input.required = show;
            if (!show) {
                input.value = '';
            }
        };

        function updateEditManagerFeedbackLabel(branchVal) {
            const labelEl = document.getElementById('editCoManagerFeedbackLabel');
            if (!labelEl) return;
            const branchNorm = String(branchVal || '').toLowerCase();
            if (branchNorm === 'wakrah' || branchNorm === 'al wakrah') {
                labelEl.textContent = 'MANAGER FEEDBACK: RHEA';
            } else if (branchNorm === 'old_airport' || branchNorm === 'old airport') {
                labelEl.textContent = 'MANAGER FEEDBACK: AHANA';
            } else {
                labelEl.textContent = 'MANAGER FEEDBACK';
            }
        }

        function syncEditCoStaffHiddenInputs() {
            const wrap = document.getElementById('editCoStaffHiddenInputs');
            if (!wrap) return;
            const ids = staffTagSelectedIds('editCo');
            wrap.innerHTML = ids.map(id => `<input type="hidden" name="staff_ids[]" value="${id}">`).join('');
        }

        window.openEditComplaintModal = function (id) {
            const e = coEntries[id];
            if (!e) return;
            const modalEl = document.getElementById('editComplaintModal');
            const formEl = document.getElementById('editComplaintForm');
            const titleEl = document.getElementById('editComplaintModalTitle');
            const dateEl = document.getElementById('editCoDate');
            const timeEl = document.getElementById('editCoTime');
            const branchEl = document.getElementById('editCoBranch');
            const categoryEl = document.getElementById('editCoCategory');
            const staffValEl = document.getElementById('editCoStaffValue');
            const whatHappenedEl = document.getElementById('editCoWhatHappened');
            const correctiveActionEl = document.getElementById('editCoCorrectiveAction');
            const managerFeedbackEl = document.getElementById('editCoManagerFeedback');
            if (!modalEl || !formEl) return;

            formEl.action = `/staff-complaints/${id}`;
            wireMultiServiceCombobox('editCo');
            if (dateEl) dateEl.value = e.complaint_date || '';
            if (timeEl) timeEl.value = e.complaint_time || '';
            if (branchEl) branchEl.value = e.branch || 'old_airport';
            if (categoryEl) categoryEl.value = e.category || COMPLAINT_CATEGORIES[0] || 'Other';

            if (staffValEl) {
                staffValEl.value = Array.isArray(e.staff_ids) ? e.staff_ids.join(',') : '';
                renderStaffTagSelect('editCo');
                syncEditCoStaffHiddenInputs();
            }

            const existingServices = Array.isArray(e.services_received) && e.services_received.length
                ? e.services_received
                : (e.service_id ? [{ key: `service:${e.service_id}`, type: 'service', id: Number(e.service_id), name: e.service_name || '', is_freebie: false, source_label: null }] : []);
            setMultiServiceSelection('editCo', existingServices);

            if (titleEl) {
                titleEl.textContent = `Edit Incident Details — ${e.reference_number || ''}`;
            }
            if (whatHappenedEl) {
                whatHappenedEl.value = e.what_happened || e.description || '';
            }
            if (correctiveActionEl) {
                correctiveActionEl.value = e.corrective_action || '';
            }
            if (managerFeedbackEl) {
                managerFeedbackEl.value = e.manager_feedback || '';
            }
            updateEditManagerFeedbackLabel(e.branch || '');

            bootstrap.Modal.getOrCreateInstance(modalEl).show();
        };

        document.getElementById('editCoBranch')?.addEventListener('change', function () {
            updateEditManagerFeedbackLabel(this.value);
        });

        const editComplaintFormEl = document.getElementById('editComplaintForm');
        if (editComplaintFormEl) {
            wireMultiServiceCombobox('editCo');
            renderStaffTagSelect('editCo');
            editComplaintFormEl.addEventListener('submit', function (ev) {
                syncEditCoStaffHiddenInputs();
                const staffIds = staffTagSelectedIds('editCo');
                if (!staffIds.length) {
                    ev.preventDefault();
                    showStaffToast('Please select at least one Staff Involved member.', 'error');
                    return;
                }
                const selectedSvcs = getMultiServiceSelection('editCo');
                if (!selectedSvcs.length) {
                    ev.preventDefault();
                    document.getElementById('editCoServiceWrap')?.classList.add('is-invalid');
                    document.getElementById('editCoServiceInput')?.focus();
                    openMultiServiceCombobox('editCo', true);
                    showStaffToast('Please select at least one Service Received.', 'error');
                }
            });
        }

        const editComplaintModalEl = document.getElementById('editComplaintModal');
        if (editComplaintModalEl) {
            editComplaintModalEl.addEventListener('hidden.bs.modal', function () {
                closeMultiServiceCombobox('editCo');
            });
        }

        const logComplaintModalEl = document.getElementById('logComplaintModal');
        if (logComplaintModalEl) {
            wireMultiServiceCombobox('coQa');
            document.getElementById('coQaDate')?.addEventListener('change', triggerComplaintBookingAutoPull);
            logComplaintModalEl.addEventListener('show.bs.modal', function () {
                const ca = document.getElementById('coQaCorrectiveAction');
                if (ca) ca.value = '';
                const apptId = document.getElementById('coQaAppointmentId');
                if (apptId) apptId.value = '';
                const banner = document.getElementById('coQaBookingLookupStatus');
                if (banner) {
                    banner.classList.add('d-none');
                    banner.textContent = '';
                }
                setMultiServiceSelection('coQa', []);
            });
            logComplaintModalEl.addEventListener('hidden.bs.modal', function () {
                closeMultiServiceCombobox('coQa');
            });
        }

        const NOTICE_MANAGERS = @json(\App\Models\StaffNotice::MANAGERS);
        let noticeStore = {};

        function renderNoticeAckHtml(n) {
            const isAck = (n.acknowledged === 'Y') || !!n.acknowledged_by;
            if (isAck) {
                const byName = n.acknowledged_by || 'Manager';
                const onDate = n.acknowledged_at_label || n.notice_date_label || '';
                const label = n.acknowledged_by
                    ? `Acknowledged by ${escapeHtml(byName)}${onDate ? ' on ' + escapeHtml(onDate) : ''}`
                    : 'Acknowledged';
                return `<span class="ack-badge y"><i class="bi bi-check-circle-fill me-1"></i>${label}</span>`;
            }

            if (!CAN_EDIT_STAFF) {
                return `<span class="ack-badge n">Pending Acknowledgment</span>`;
            }

            const opts = NOTICE_MANAGERS.map(m => `<option value="${escapeHtml(m)}">${escapeHtml(m)}</option>`).join('');
            return `
                <div class="d-flex align-items-center gap-1" data-html2canvas-ignore="true">
                    <select class="form-select form-select-sm py-0 px-2" id="ack-manager-${n.id}" style="width: auto; min-width: 95px; height: 28px; font-size: 12px;">
                        ${opts}
                    </select>
                    <button type="button" class="btn btn-sm btn-primary py-0 px-2" id="ack-btn-${n.id}" style="height: 28px; font-size: 12px;" onclick="acknowledgeNotice(${n.id})">
                        <i class="bi bi-check2 me-1"></i>Acknowledge
                    </button>
                </div>
            `;
        }

        window.openViewNoticeModal = function (referenceNumber, notices) {
            const modalEl = document.getElementById('viewNoticeModal');
            const titleEl = document.getElementById('viewNoticeModalTitle');
            const bodyEl = document.getElementById('viewNoticeModalBody');
            if (!modalEl || !bodyEl) return;

            titleEl.textContent = `Staff Notice — ${referenceNumber}`;
            const list = Array.isArray(notices) ? notices : [];

            if (!list.length) {
                bodyEl.innerHTML = '<p class="text-muted small mb-0">No staff notices found for this incident.</p>';
            } else {
                list.forEach(item => {
                    if (item && item.id) {
                        noticeStore[item.id] = Object.assign({}, item, noticeStore[item.id] || {});
                    }
                });

                bodyEl.innerHTML = list.map(raw => {
                    const n = (raw && raw.id && noticeStore[raw.id]) ? noticeStore[raw.id] : raw;
                    return `
                        <div class="payroll-subcard mb-3" id="notice-card-${n.id}" data-notice-card="${n.id}" data-staff-name="${escapeHtml(n.staff_name || 'Staff')}" data-notice-date="${escapeHtml(n.notice_date || n.notice_date_label || '')}">
                            <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-2">
                                <div>
                                    <div class="fw-bold">${escapeHtml(n.staff_name || '—')} &bull; <span class="text-warning">${escapeHtml(n.type || 'Written Warning')}</span></div>
                                    <div class="text-muted small">${escapeHtml(n.notice_date_label || '')} &mdash; ${escapeHtml(n.subject || '')}</div>
                                    <div class="text-muted small mt-1">Client: ${escapeHtml(n.client_name || '—')} | Service: ${escapeHtml(n.service_received || '—')} | Appt Date: ${escapeHtml(n.appt_date || '—')}</div>
                                </div>
                                <div id="notice-ack-wrap-${n.id}">
                                    ${renderNoticeAckHtml(n)}
                                </div>
                            </div>
                            <div class="mb-2">
                                <div class="fw-bold small text-uppercase text-muted mb-1">What Happened</div>
                                <div class="p-2 rounded border border-secondary border-opacity-25 small whitespace-pre-line" style="line-height: 1.55; word-break: break-word;">${escapeHtml(n.description || '—').replace(/\r\n|\r|\n/g, '<br>')}</div>
                            </div>
                            <div class="mb-2">
                                <div class="fw-bold small text-uppercase text-muted mb-1">Corrective Action to be taken</div>
                                <div class="p-2 rounded border border-secondary border-opacity-25 small whitespace-pre-line" style="line-height: 1.55; word-break: break-word;">${escapeHtml(n.corrective_actions || '—').replace(/\r\n|\r|\n/g, '<br>')}</div>
                            </div>
                            <div class="d-flex justify-content-end mt-2 pt-2 border-top border-secondary border-opacity-25" data-html2canvas-ignore="true">
                                <button type="button" class="btn btn-sm btn-outline-primary btn-download-notice" id="download-jpg-btn-${n.id}" onclick="downloadNoticeJpg(${n.id})">
                                    <i class="bi bi-download me-1"></i> Download JPG
                                </button>
                            </div>
                        </div>
                    `;
                }).join('');
            }

            bootstrap.Modal.getOrCreateInstance(modalEl).show();
        };

        window.acknowledgeNotice = function (noticeId) {
            const selectEl = document.getElementById(`ack-manager-${noticeId}`);
            const btnEl = document.getElementById(`ack-btn-${noticeId}`);
            const wrapEl = document.getElementById(`notice-ack-wrap-${noticeId}`);
            const manager = selectEl?.value || '';

            if (!manager) {
                showStaffToast('Please select a manager.', 'error');
                return;
            }

            if (btnEl) btnEl.disabled = true;
            if (selectEl) selectEl.disabled = true;

            jsonFetch(`/staff-notices/${noticeId}/acknowledge`, 'POST', { acknowledged_by: manager })
                .then(({ ok, data }) => {
                    if (ok && data.success && data.entry) {
                        noticeStore[noticeId] = Object.assign({}, noticeStore[noticeId] || {}, data.entry);
                        if (wrapEl) {
                            wrapEl.innerHTML = renderNoticeAckHtml(noticeStore[noticeId]);
                        }
                        showStaffToast(data.message || `Acknowledged by ${manager}.`);
                    } else {
                        const firstError = data.errors ? Object.values(data.errors)[0][0] : (data.message || 'Could not acknowledge notice.');
                        showStaffToast(firstError, 'error');
                        if (btnEl) btnEl.disabled = false;
                        if (selectEl) selectEl.disabled = false;
                    }
                })
                .catch(() => {
                    showStaffToast('Network error while acknowledging notice.', 'error');
                    if (btnEl) btnEl.disabled = false;
                    if (selectEl) selectEl.disabled = false;
                });
        };

        window.downloadNoticeJpg = function (noticeId) {
            const cardEl = document.getElementById(`notice-card-${noticeId}`);
            const btnEl = document.getElementById(`download-jpg-btn-${noticeId}`);
            if (!cardEl) return;

            if (typeof html2canvas === 'undefined') {
                showStaffToast('Image export library is still loading. Please try again in a moment.', 'error');
                return;
            }

            const stored = noticeStore[noticeId] || {};
            const rawStaff = stored.staff_name || cardEl.dataset.staffName || 'Staff';
            const rawDate = stored.notice_date || stored.notice_date_label || cardEl.dataset.noticeDate || new Date().toISOString().slice(0, 10);

            const cleanStaff = String(rawStaff).trim().replace(/[^a-zA-Z0-9]+/g, '-').replace(/^-+|-+$/g, '') || 'Staff';
            const cleanDate = String(rawDate).trim().replace(/[^a-zA-Z0-9]+/g, '-').replace(/^-+|-+$/g, '') || 'Date';
            const filename = `Staff-Notice-${cleanStaff}-${cleanDate}.jpg`;

            const origHtml = btnEl ? btnEl.innerHTML : '';
            if (btnEl) {
                btnEl.disabled = true;
                btnEl.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Exporting...';
            }

            html2canvas(cardEl, {
                scale: 2,
                useCORS: true,
                backgroundColor: '#241e1c',
                logging: false,
            }).then(canvas => {
                const link = document.createElement('a');
                link.download = filename;
                link.href = canvas.toDataURL('image/jpeg', 0.95);
                document.body.appendChild(link);
                link.click();
                link.remove();
            }).catch(() => {
                showStaffToast('Could not generate JPG image.', 'error');
            }).finally(() => {
                if (btnEl) {
                    btnEl.disabled = false;
                    btnEl.innerHTML = origHtml;
                }
            });
        };

        const coQaSaveBtn = document.getElementById('coQaSaveBtn');
        if (coQaSaveBtn) {
            wireClientPicker('coQa');
            wireMultiServiceCombobox('coQa');
            renderStaffTagSelect('coQa');
            coQaSaveBtn.addEventListener('click', function () {
                const whatHappened = document.getElementById('coQaWhatHappened')?.value || '';
                const correctiveAction = document.getElementById('coQaCorrectiveAction')?.value || '';
                const selectedServices = getMultiServiceSelection('coQa');
                const apptIdRaw = document.getElementById('coQaAppointmentId')?.value || '';
                const fields = {
                    complaint_date: document.getElementById('coQaDate').value,
                    complaint_time: document.getElementById('coQaTime').value,
                    branch: document.getElementById('coQaBranch').value,
                    staff_ids: staffTagSelectedIds('coQa'),
                    customer_name: document.getElementById('coQaClientName').value,
                    customer_phone: document.getElementById('coQaClientPhone').value,
                    appointment_id: apptIdRaw ? Number(apptIdRaw) : null,
                    service_id: document.getElementById('coQaService').value || null,
                    services_received: selectedServices,
                    category: document.getElementById('coQaCategory').value,
                    what_happened: whatHappened,
                    description: whatHappened,
                    corrective_action: correctiveAction,
                };
                if (!selectedServices.length) {
                    document.getElementById('coQaServiceWrap')?.classList.add('is-invalid');
                }
                if (!fields.complaint_date || !fields.branch || !fields.staff_ids.length || !fields.customer_name.trim() || !selectedServices.length || !fields.category || !fields.what_happened.trim()) {
                    showStaffToast('Client, appointment date, branch, staff involved, services received, category, and What Happened are required.', 'error');
                    if (!selectedServices.length) {
                        document.getElementById('coQaServiceInput')?.focus();
                    }
                    return;
                }
                jsonFetch(`{{ route('staff-complaints.store') }}`, 'POST', fields).then(({ ok, data }) => {
                    if (ok && data.success) {
                        bootstrap.Modal.getInstance(document.getElementById('logComplaintModal'))?.hide();
                        showStaffToast(data.message || 'Complaint logged.');
                        window.location.reload();
                    } else {
                        const firstError = data.errors ? Object.values(data.errors)[0][0] : (data.message || 'Could not add complaint.');
                        showStaffToast(firstError, 'error');
                    }
                });
            });
        }

        /* ---------- DEDUCTIONS ---------- */
        window.filterByComplaintRef = function (referenceNumber) {
            if (!referenceNumber) return;

            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(referenceNumber).catch(() => {});
            }

            // Switch from Deductions sub-tab to Complaints & Feedback sub-tab before locating row
            const complaintsSubPill = document.querySelector('.hr-sub-pill[data-hr-sub="complaints"]');
            if (complaintsSubPill && !complaintsSubPill.classList.contains('active')) {
                complaintsSubPill.click();
            }

            // Check if the complaint row is already visible on the current page
            const matchingEntry = Object.values(coEntries).find(e => e.reference_number === referenceNumber);
            if (matchingEntry) {
                const row = document.querySelector(`#complaintsTable tr[data-entry-row="${matchingEntry.id}"]`);
                const detailEl = document.getElementById(`complaint-details-${matchingEntry.id}`);
                if (row) {
                    const searchInput = document.getElementById('complaintsSearchInput');
                    if (searchInput) searchInput.value = referenceNumber;
                    showStaffToast(`Copied ${referenceNumber} & jumped to complaint.`);
                    row.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    if (detailEl && !detailEl.classList.contains('show')) {
                        bootstrap.Collapse.getOrCreateInstance(detailEl).show();
                    }
                    return;
                }
            }

            // Otherwise submit the filter form to load that complaint
            const searchInput = document.getElementById('complaintsSearchInput');
            const filterForm = document.getElementById('complaintsFilterForm');
            if (searchInput && filterForm) {
                searchInput.value = referenceNumber;
                filterForm.submit();
            }
        };

        let dedEntries = {};
        document.querySelectorAll('#deductionsTable tr[data-entry-row]').forEach(row => {
            const entry = JSON.parse(row.dataset.entry);
            dedEntries[entry.id] = entry;
        });

        function refreshDeductionsView() {
            const url = new URL(window.location.href);
            url.searchParams.set('tab', 'deductions');
            window.location.assign(url.toString());
        }

        function setDedModalError(msg) {
            const box = document.getElementById('dedQaError');
            if (!box) return;
            if (msg) {
                box.textContent = msg;
                box.classList.remove('d-none');
            } else {
                box.textContent = '';
                box.classList.add('d-none');
            }
        }

        window.openManualDeductionModal = function (id = null) {
            const modalEl = document.getElementById('addDeductionModal');
            if (!modalEl) return;

            const titleEl = document.getElementById('addDeductionModalTitle');
            const idInput = document.getElementById('dedQaId');
            const dateInput = document.getElementById('dedQaDate');
            const staffSelect = document.getElementById('dedQaStaff');
            const amountInput = document.getElementById('dedQaAmount');
            const reasonInput = document.getElementById('dedQaReason');
            const saveBtn = document.getElementById('dedQaSaveBtn');

            setDedModalError('');

            // Clean up any temporary inactive-staff option added during a previous edit
            staffSelect.querySelectorAll('option[data-temp-staff="1"]').forEach(o => o.remove());

            if (id && dedEntries[id]) {
                const entry = dedEntries[id];
                if (entry.complaint_id) {
                    showStaffToast('Complaint-linked deductions are managed via the complaint HR Resolution panel.', 'error');
                    return;
                }
                idInput.value = String(entry.id);
                titleEl.textContent = 'Edit Deduction';
                saveBtn.textContent = 'Save Changes';
                dateInput.value = entry.deduction_date || entry.date || '';
                amountInput.value = Number(entry.amount || 0).toFixed(2);
                reasonInput.value = entry.reason || '';

                const targetStaffId = String(entry.staff_id || '');
                if (targetStaffId && ![...staffSelect.options].some(o => String(o.value) === targetStaffId)) {
                    const opt = document.createElement('option');
                    opt.value = targetStaffId;
                    opt.textContent = entry.staff_name || `Staff #${targetStaffId}`;
                    opt.dataset.tempStaff = '1';
                    staffSelect.appendChild(opt);
                }
                staffSelect.value = targetStaffId;
            } else {
                idInput.value = '';
                titleEl.textContent = 'Add Deduction';
                saveBtn.textContent = 'Save Deduction';
                dateInput.value = `{{ now()->format('Y-m-d') }}`;
                staffSelect.value = '';
                amountInput.value = '';
                reasonInput.value = '';
            }

            saveBtn.disabled = false;
            bootstrap.Modal.getOrCreateInstance(modalEl).show();
        };

        window.deleteManualDeduction = function (id) {
            const entry = dedEntries[id];
            if (!entry) return;
            if (entry.complaint_id) {
                showStaffToast('Complaint-linked deductions must be managed via the complaint HR Resolution panel.', 'error');
                return;
            }
            const label = `QAR ${Number(entry.amount || 0).toFixed(2)} for ${entry.staff_name || 'this staff member'}`;
            if (!confirm(`Delete manual deduction of ${label}?`)) return;

            jsonDelete(`/staff-deductions/${id}`).then(({ ok, data }) => {
                if (ok && data.success) {
                    showStaffToast(data.message || 'Manual deduction deleted.');
                    refreshDeductionsView();
                } else {
                    showStaffToast((data && data.message) || 'Could not delete deduction.', 'error');
                }
            }).catch(() => {
                showStaffToast('Network error while deleting deduction.', 'error');
            });
        };

        const manualDeductionForm = document.getElementById('manualDeductionForm');
        let dedSubmitting = false;
        if (manualDeductionForm) {
            manualDeductionForm.addEventListener('submit', function (ev) {
                ev.preventDefault();
                if (dedSubmitting) return;

                setDedModalError('');

                const editId = document.getElementById('dedQaId').value.trim();
                const dateVal = document.getElementById('dedQaDate').value;
                const staffId = document.getElementById('dedQaStaff').value;
                const amountRaw = document.getElementById('dedQaAmount').value;
                const amountNum = parseFloat(amountRaw);
                const reasonVal = document.getElementById('dedQaReason').value.trim();

                if (!dateVal) {
                    setDedModalError('Please select a deduction date.');
                    return;
                }
                if (!staffId) {
                    setDedModalError('Please select a staff member.');
                    return;
                }
                if (!amountRaw || Number.isNaN(amountNum) || amountNum < 0.01) {
                    setDedModalError('Please enter a valid deduction amount greater than 0.');
                    return;
                }
                if (!reasonVal) {
                    setDedModalError('Please enter the reason for this deduction.');
                    return;
                }
                if (reasonVal.length > 500) {
                    setDedModalError('Reason must be 500 characters or fewer.');
                    return;
                }

                const saveBtn = document.getElementById('dedQaSaveBtn');
                const idleLabel = editId ? 'Save Changes' : 'Save Deduction';
                dedSubmitting = true;
                saveBtn.disabled = true;
                saveBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>Saving...';

                const url = editId ? `/staff-deductions/${editId}` : `{{ route('staff-deductions.store') }}`;
                const method = editId ? 'PUT' : 'POST';

                jsonFetch(url, method, {
                    date: dateVal,
                    staff_id: staffId,
                    amount: amountRaw,
                    reason: reasonVal,
                }).then(({ ok, data }) => {
                    if (ok && data.success) {
                        bootstrap.Modal.getInstance(document.getElementById('addDeductionModal'))?.hide();
                        showStaffToast(data.message || (editId ? 'Manual deduction updated.' : 'Manual deduction logged.'));
                        refreshDeductionsView();
                    } else {
                        const firstError = data && data.errors
                            ? Object.values(data.errors)[0][0]
                            : ((data && data.message) || 'Could not save deduction.');
                        setDedModalError(firstError);
                        showStaffToast(firstError, 'error');
                        dedSubmitting = false;
                        saveBtn.disabled = false;
                        saveBtn.textContent = idleLabel;
                    }
                }).catch(() => {
                    setDedModalError('Network error while saving deduction. Please try again.');
                    showStaffToast('Network error while saving deduction.', 'error');
                    dedSubmitting = false;
                    saveBtn.disabled = false;
                    saveBtn.textContent = idleLabel;
                });
            });
        }

        /* ---------- NOTICES ---------- */
        window.deleteNo = function (id) {
            if (!confirm('Delete this notice?')) return;
            jsonDelete(`/staff-notices/${id}`).then(({ ok, data }) => {
                if (ok && data.success) {
                    document.querySelector(`[data-notice-card="${id}"]`)?.remove();
                    showStaffToast(data.message || 'Notice deleted.');
                    window.location.reload();
                } else {
                    showStaffToast(data.message || 'Could not delete notice.', 'error');
                }
            });
        };

        /* ---------- HR RESOLUTION: CHAT-STYLE AUTO-GROW + EXPAND TOGGLE ---------- */
        window.autoGrowHrCorrective = function (el) {
            if (!el) return;
            if (el.classList.contains('is-expanded')) {
                el.style.height = Math.max(260, Math.min(el.scrollHeight, 420)) + 'px';
                el.style.overflowY = 'auto';
                return;
            }
            el.style.height = 'auto';
            const nextHeight = Math.max(84, Math.min(el.scrollHeight || 84, 260));
            el.style.height = nextHeight + 'px';
            el.style.overflowY = (el.scrollHeight || 0) > 260 ? 'auto' : 'hidden';
        };

        window.refreshHrCorrectiveTextareas = function () {
            document.querySelectorAll('[data-hr-corrective-autogrow]').forEach(function (ta) {
                window.autoGrowHrCorrective(ta);
            });
        };

        document.querySelectorAll('[data-hr-corrective-autogrow]').forEach(function (ta) {
            window.autoGrowHrCorrective(ta);
            ta.addEventListener('input', function () {
                window.autoGrowHrCorrective(ta);
            });
            ta.addEventListener('paste', function () {
                requestAnimationFrame(function () {
                    window.autoGrowHrCorrective(ta);
                });
            });
        });

        document.addEventListener('click', function (e) {
            const btn = e.target.closest('[data-hr-corrective-expand]');
            if (!btn) return;
            e.preventDefault();
            const targetId = btn.getAttribute('data-hr-corrective-expand');
            const textarea = targetId ? document.getElementById(targetId) : null;
            if (!textarea) return;

            const expanding = !textarea.classList.contains('is-expanded');
            textarea.classList.toggle('is-expanded', expanding);
            btn.classList.toggle('is-active', expanding);
            btn.setAttribute('aria-expanded', expanding ? 'true' : 'false');
            btn.textContent = expanding ? '⤡ Compact' : '⤢ Expand';

            if (expanding) {
                textarea.style.height = '260px';
                textarea.style.overflowY = 'auto';
                textarea.focus();
            } else {
                textarea.style.height = '84px';
                textarea.style.overflowY = textarea.scrollHeight > 84 ? 'auto' : 'hidden';
            }
        });

        document.querySelectorAll('.payroll-detail-row').forEach(function (collapseRow) {
            collapseRow.addEventListener('shown.bs.collapse', function () {
                requestAnimationFrame(function () {
                    window.refreshHrCorrectiveTextareas();
                });
            });
        });

    </script>
@endsection
