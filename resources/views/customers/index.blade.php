@extends('layouts.app')
@section('title', 'Clients')

<style>
    /* Unified Toolbar: 2-Zone Hairline Layout (Branch Pills + Search / Segment Tabs) */
    .clients-toolbar {
        display: flex;
        flex-direction: column;
        gap: 0;
        padding: 9px 12px;
        border-radius: 14px;
        background: rgba(28, 23, 22, 0.72);
        border: 1px solid rgba(217, 143, 131, 0.14);
        margin-bottom: 18px;
    }

    .clients-toolbar-top {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        flex-wrap: wrap;
    }

    .clients-toolbar-bottom {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        flex-wrap: wrap;
        margin-top: 8px;
        padding-top: 8px;
        border-top: 1px solid rgba(255, 255, 255, 0.06);
    }

    .clients-tabs {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 4px;
    }

    .clients-tab {
        display: inline-flex;
        align-items: center;
        gap: 7px;
        padding: 6px 12px;
        border-radius: 9px;
        border: 1px solid transparent;
        background: transparent;
        color: #b8a39d;
        font-size: 13px;
        font-weight: 500;
        text-decoration: none;
        white-space: nowrap;
        transition: all 0.15s ease;
    }

    .clients-tab:hover {
        color: #f4eae6;
        background: rgba(255, 255, 255, 0.04);
    }

    .clients-tab.active {
        background: rgba(217, 143, 131, 0.18);
        border-color: rgba(231, 154, 145, 0.42);
        color: #fff;
        font-weight: 600;
    }

    .clients-tab-count {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 20px;
        height: 19px;
        padding: 0 6px;
        border-radius: 999px;
        font-size: 11px;
        font-weight: 600;
        background: rgba(255, 255, 255, 0.07);
        color: #d6c3bd;
    }

    .clients-tab.active .clients-tab-count,
    .clients-branch-pill.active .clients-tab-count {
        background: rgba(231, 154, 145, 0.28);
        color: #fff;
    }

    .clients-branch-switcher {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 4px;
    }

    .clients-branch-pill {
        display: inline-flex;
        align-items: center;
        gap: 7px;
        padding: 6px 12px;
        border-radius: 9px;
        border: 1px solid transparent;
        background: transparent;
        font-size: 12.5px;
        font-weight: 500;
        color: #b8a29a;
        text-decoration: none;
        white-space: nowrap;
        transition: all 0.15s ease;
    }

    .clients-branch-pill:hover {
        color: #f8efe6;
        background: rgba(255, 255, 255, 0.04);
    }

    .clients-branch-pill.active {
        background: rgba(217, 143, 131, 0.18);
        border-color: rgba(231, 154, 145, 0.42);
        color: #fff;
        font-weight: 600;
    }

    .clients-branch-pill-unassigned {
        color: #9e8780;
    }

    .clients-search-form {
        display: flex;
        align-items: center;
        gap: 6px;
        margin: 0;
        min-width: 240px;
    }

    .clients-search-wrap {
        position: relative;
        flex: 1;
    }

    .clients-search-wrap i {
        position: absolute;
        left: 11px;
        top: 50%;
        transform: translateY(-50%);
        color: #9e8780;
        font-size: 15px;
        pointer-events: none;
    }

    .clients-search-input {
        width: 100%;
        padding: 6px 12px 6px 32px;
        border-radius: 9px;
        border: 1px solid rgba(217, 143, 131, 0.18);
        background: rgba(18, 14, 13, 0.55);
        color: #f4eae6;
        font-size: 13px;
        outline: none;
        transition: border-color 0.15s ease;
    }

    .clients-search-input::placeholder {
        color: #8c7670;
    }

    .clients-search-input:focus {
        border-color: rgba(231, 154, 145, 0.5);
    }

    /* Clean Borderless Table Card */
    .clients-table-card {
        border-radius: 14px;
        background: rgba(28, 23, 22, 0.62);
        border: 1px solid rgba(217, 143, 131, 0.13);
        overflow: visible;
    }

    .clients-clean-table {
        width: 100%;
        margin-bottom: 0;
        border-collapse: collapse;
    }

    .clients-clean-table thead th {
        border: none !important;
        border-bottom: 1px solid rgba(255, 255, 255, 0.07) !important;
        padding: 13px 16px !important;
        font-size: 11px;
        font-weight: 600;
        letter-spacing: 0.06em;
        text-transform: uppercase;
        color: #a99089;
        white-space: nowrap;
        background: transparent !important;
    }

    .clients-clean-table tbody td {
        border: none !important;
        border-bottom: 1px solid rgba(255, 255, 255, 0.045) !important;
        padding: 14px 16px !important;
        vertical-align: middle;
        font-size: 13.5px;
    }

    .clients-clean-table tbody tr:last-child td {
        border-bottom: none !important;
    }

    .clients-clean-table tbody tr {
        transition: background 0.14s ease;
    }

    .clients-clean-table tbody tr:hover {
        background: rgba(217, 143, 131, 0.045);
    }

    .client-name-link {
        color: #f5ebe7;
        font-weight: 600;
        text-decoration: none;
        font-size: 14px;
        transition: color 0.14s ease;
    }

    .client-name-link:hover {
        color: #e79a91;
    }

    .client-phone-sub {
        font-size: 12px;
        color: #9e8780;
        margin-top: 2px;
    }

    .client-branch-badge {
        display: inline-flex;
        align-items: center;
        padding: 1px 8px;
        border-radius: 999px;
        font-size: 11px;
        font-weight: 500;
        color: #cbb5ad;
        background: rgba(229, 184, 168, 0.08);
        border: 1px solid rgba(229, 184, 168, 0.18);
        white-space: nowrap;
        line-height: 1.35;
    }

    @media print {
        .clients-toolbar,
        .btn-header-subtle,
        .row-actions-group {
            display: none !important;
        }
        .clients-table-card {
            background: #ffffff !important;
            border-color: #dddddd !important;
            color: #111111 !important;
        }
    }

    /* Compact single-line status pills */
    .status-pill {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        padding: 3px 9px;
        border-radius: 999px;
        font-size: 11.5px;
        font-weight: 600;
        white-space: nowrap;
        line-height: 1.3;
    }

    .status-pill-vip {
        background: rgba(201, 166, 107, 0.16);
        color: #f0d290;
        border: 1px solid rgba(201, 166, 107, 0.32);
    }

    .status-pill-slipping {
        background: rgba(186, 84, 75, 0.18);
        color: #f29b94;
        border: 1px solid rgba(186, 84, 75, 0.36);
    }

    .status-pill-second {
        background: rgba(217, 130, 95, 0.16);
        color: #f5b094;
        border: 1px solid rgba(217, 130, 95, 0.34);
    }

    .status-pill-package {
        background: rgba(138, 166, 171, 0.16);
        color: #b4d5db;
        border: 1px solid rgba(138, 166, 171, 0.34);
    }

    .status-pill-refill {
        background: rgba(217, 143, 131, 0.18);
        color: #f4c4bc;
        border: 1px solid rgba(231, 154, 145, 0.38);
    }

    .status-dot-active {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        font-size: 12.5px;
        color: #96827c;
        white-space: nowrap;
    }

    .status-dot-active::before {
        content: '';
        width: 6px;
        height: 6px;
        border-radius: 50%;
        background: #8ea88a;
        display: inline-block;
    }

    .points-chip {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        padding: 3px 9px;
        border-radius: 999px;
        font-size: 12px;
        font-weight: 600;
        background: rgba(201, 166, 107, 0.1);
        color: #e4c485;
        white-space: nowrap;
    }

    /* Compact Single-Line Row Action Buttons */
    .row-actions-group {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        white-space: nowrap;
        flex-wrap: nowrap;
    }

    .btn-row-action {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 5px 10px;
        border-radius: 8px;
        font-size: 12px;
        font-weight: 500;
        text-decoration: none;
        white-space: nowrap;
        transition: all 0.14s ease;
        line-height: 1.2;
    }

    .btn-row-ai {
        background: rgba(217, 143, 131, 0.14);
        border: 1px solid rgba(231, 154, 145, 0.38);
        color: #f4c4bc;
        cursor: pointer;
    }

    .btn-row-ai:hover {
        background: rgba(217, 143, 131, 0.28);
        border-color: rgba(231, 154, 145, 0.65);
        color: #fff;
    }

    .btn-row-profile {
        background: rgba(255, 255, 255, 0.04);
        border: 1px solid rgba(255, 255, 255, 0.1);
        color: #cbb8b2;
    }

    .btn-row-profile:hover {
        background: rgba(255, 255, 255, 0.1);
        color: #fff;
    }

    /* Leads-style AI Script Modal */
    #clientAiScriptModal .modal-dialog {
        max-width: min(500px, calc(100vw - 24px));
        margin: 12px auto;
    }

    .ai-modal-card {
        background: #1c1615;
        border: 1px solid rgba(229, 184, 168, 0.24);
        border-radius: 16px;
        color: #f8efe6;
        box-shadow: 0 24px 60px rgba(0, 0, 0, 0.72);
    }

    .ai-modal-close {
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

    .ai-modal-close:hover {
        color: #f8efe6;
        border-color: rgba(229, 184, 168, 0.48);
        background: rgba(229, 184, 168, 0.08);
    }

    .ai-context-line {
        font-size: 13px;
        color: #b8a29a;
        font-variant-numeric: tabular-nums;
    }

    .ai-dnd-notice {
        padding: 10px 12px;
        border-radius: 10px;
        border: 1px solid rgba(253, 164, 175, 0.32);
        background: rgba(253, 164, 175, 0.08);
        color: #fda4af;
        font-size: 13px;
        line-height: 1.45;
    }

    .ai-lang-toggle {
        display: inline-flex;
        border-radius: 9px;
        padding: 2px;
        background: rgba(255, 255, 255, 0.04);
        border: 1px solid rgba(229, 184, 168, 0.2);
    }

    .ai-lang-btn {
        border: none;
        background: transparent;
        color: #b8a29a;
        font-size: 12.5px;
        font-weight: 600;
        padding: 4px 11px;
        border-radius: 7px;
        cursor: pointer;
        transition: color 160ms cubic-bezier(0.22, 1, 0.36, 1), background-color 160ms cubic-bezier(0.22, 1, 0.36, 1);
    }

    .ai-lang-btn.active {
        background: rgba(217, 143, 131, 0.24);
        color: #f8efe6;
    }

    .ai-script-box {
        background: rgba(14, 11, 10, 0.65);
        border: 1px solid rgba(229, 184, 168, 0.2);
        border-radius: 12px;
        padding: 13px 15px;
        min-height: 100px;
        font-size: 14px;
        line-height: 1.55;
        color: #f8efe6;
        resize: vertical;
        width: 100%;
    }

    .ai-script-box:focus {
        border-color: rgba(229, 184, 168, 0.5);
        outline: none;
    }

    .ai-btn-primary {
        padding: 9px 14px;
        border-radius: 10px;
        border: 1px solid rgba(229, 184, 168, 0.55);
        background: #d98f83;
        color: #181211;
        font-size: 13.5px;
        font-weight: 600;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 7px;
        cursor: pointer;
        transition: background-color 160ms cubic-bezier(0.22, 1, 0.36, 1), opacity 160ms cubic-bezier(0.22, 1, 0.36, 1);
    }

    .ai-btn-primary:hover:not(:disabled) {
        background: #e5b8a8;
    }

    .ai-btn-primary:disabled {
        opacity: 0.42;
        cursor: not-allowed;
    }

    .ai-btn-secondary {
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

    .ai-btn-secondary:hover:not(:disabled) {
        border-color: rgba(229, 184, 168, 0.5);
        background: rgba(229, 184, 168, 0.09);
    }

    .ai-btn-secondary:disabled {
        opacity: 0.42;
        cursor: not-allowed;
    }

    .ai-btn-ghost {
        border: none;
        background: transparent;
        color: #b8a29a;
        font-size: 13px;
        font-weight: 500;
        padding: 6px 8px;
        cursor: pointer;
        transition: color 160ms cubic-bezier(0.22, 1, 0.36, 1);
    }

    .ai-btn-ghost:hover:not(:disabled) {
        color: #f8efe6;
    }

    .ai-footer-bar {
        border-top: 1px solid rgba(229, 184, 168, 0.14);
        padding-top: 12px;
        margin-top: 14px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        flex-wrap: wrap;
    }

    .ai-chip-btn {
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

    .ai-chip-btn:hover:not(:disabled) {
        border-color: rgba(212, 163, 115, 0.55);
        background: rgba(212, 163, 115, 0.12);
        color: #f8efe6;
    }

    .ai-dnd-trigger {
        border: 1px solid rgba(253, 164, 175, 0.28);
        background: transparent;
        color: #fda4af;
        font-size: 13px;
        font-weight: 500;
        padding: 4px 10px;
        border-radius: 7px;
        cursor: pointer;
        transition: background-color 160ms cubic-bezier(0.22, 1, 0.36, 1), border-color 160ms cubic-bezier(0.22, 1, 0.36, 1);
    }

    .ai-dnd-trigger:hover:not(:disabled) {
        background: rgba(253, 164, 175, 0.12);
        border-color: rgba(253, 164, 175, 0.52);
    }

    .ai-dnd-confirm {
        margin-top: 12px;
        border: 1px solid rgba(253, 164, 175, 0.3);
        background: rgba(253, 164, 175, 0.06);
        border-radius: 10px;
        padding: 12px;
    }

    .ai-modal-feedback {
        font-size: 13px;
        color: #6ee7b7;
        margin-top: 8px;
    }

    .ai-modal-feedback.is-error {
        color: #fda4af;
    }

    .client-dnd-tag {
        font-size: 11.5px;
        font-weight: 600;
        color: #fda4af;
        border: 1px solid rgba(253, 164, 175, 0.3);
        background: rgba(253, 164, 175, 0.08);
        padding: 1px 7px;
        border-radius: 6px;
    }

    @media (prefers-reduced-motion: reduce) {
        #clientAiScriptModal * {
            transition: none !important;
        }
    }

    .btn-header-subtle {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 7px 13px;
        border-radius: 9px;
        font-size: 13px;
        font-weight: 500;
        background: rgba(255, 255, 255, 0.04);
        border: 1px solid rgba(217, 143, 131, 0.22);
        color: #dfcfca;
        text-decoration: none;
        transition: all 0.15s ease;
    }

    .btn-header-subtle:hover {
        background: rgba(217, 143, 131, 0.12);
        border-color: rgba(231, 154, 145, 0.45);
        color: #fff;
    }

    /* Phase 3: Outbound Reactivation Toolbar Strip & Row Actions */
    .clients-tabs-divider {
        width: 1px;
        height: 20px;
        background: rgba(229, 184, 168, 0.18);
        margin: 0 4px;
        flex-shrink: 0;
    }

    .clients-outbound-strip {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        flex-wrap: wrap;
        margin-top: 8px;
        padding-top: 10px;
        border-top: 1px solid rgba(255, 255, 255, 0.06);
        font-size: 13px;
    }

    .outreach-progress-line {
        display: inline-flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
        color: #b8a29a;
        font-variant-numeric: tabular-nums;
    }

    .outreach-progress-line strong {
        color: #f8efe6;
        font-weight: 600;
    }

    .outreach-progress-metric {
        color: #e5b8a8;
        font-weight: 600;
    }

    .outreach-progress-metric.is-replied {
        color: #d4a373;
    }

    .outreach-progress-metric.is-booked {
        color: #6ee7b7;
    }

    .outreach-inline-controls {
        display: inline-flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
    }

    .outreach-inline-group {
        display: inline-flex;
        align-items: center;
        gap: 2px;
        padding: 2px;
        border-radius: 8px;
        border: 1px solid rgba(229, 184, 168, 0.16);
        background: rgba(14, 11, 10, 0.42);
    }

    .outreach-chip-link {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 4px 9px;
        border-radius: 6px;
        font-size: 12.5px;
        font-weight: 500;
        color: #b8a29a;
        text-decoration: none;
        white-space: nowrap;
        font-variant-numeric: tabular-nums;
        transition: color 160ms cubic-bezier(0.22, 1, 0.36, 1), background-color 160ms cubic-bezier(0.22, 1, 0.36, 1);
    }

    .outreach-chip-link:hover {
        color: #f8efe6;
        background: rgba(255, 255, 255, 0.05);
    }

    .outreach-chip-link.active {
        background: rgba(217, 143, 131, 0.22);
        color: #f8efe6;
        font-weight: 600;
    }

    .outreach-inline-select {
        background: rgba(14, 11, 10, 0.55);
        border: 1px solid rgba(229, 184, 168, 0.2);
        border-radius: 8px;
        color: #f8efe6;
        font-size: 12.5px;
        padding: 4px 10px;
        cursor: pointer;
    }

    .outreach-inline-select:focus {
        border-color: rgba(229, 184, 168, 0.5);
        outline: none;
    }

    .outreach-export-link {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 4px 10px;
        border-radius: 8px;
        border: 1px solid rgba(229, 184, 168, 0.24);
        background: transparent;
        color: #e5b8a8;
        font-size: 12.5px;
        font-weight: 500;
        text-decoration: none;
        white-space: nowrap;
        transition: border-color 160ms cubic-bezier(0.22, 1, 0.36, 1), background-color 160ms cubic-bezier(0.22, 1, 0.36, 1), color 160ms cubic-bezier(0.22, 1, 0.36, 1);
    }

    .outreach-export-link:hover {
        border-color: rgba(229, 184, 168, 0.52);
        background: rgba(229, 184, 168, 0.1);
        color: #f8efe6;
    }

    .btn-row-book {
        background: rgba(110, 231, 183, 0.08);
        border: 1px solid rgba(110, 231, 183, 0.28);
        color: #a7f3d0;
    }

    .btn-row-book:hover {
        background: rgba(110, 231, 183, 0.18);
        border-color: rgba(110, 231, 183, 0.52);
        color: #f8efe6;
    }

    .btn-row-promote {
        background: rgba(212, 163, 115, 0.1);
        border: 1px solid rgba(212, 163, 115, 0.32);
        color: #ecd1a8;
        cursor: pointer;
    }

    .btn-row-promote:hover {
        background: rgba(212, 163, 115, 0.22);
        border-color: rgba(212, 163, 115, 0.56);
        color: #f8efe6;
    }

    .outbound-toast-bar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        flex-wrap: wrap;
        padding: 10px 14px;
        margin-bottom: 14px;
        border-radius: 10px;
        border: 1px solid rgba(110, 231, 183, 0.3);
        background: rgba(110, 231, 183, 0.08);
        color: #f8efe6;
        font-size: 13.5px;
    }

    .outbound-toast-link {
        color: #6ee7b7;
        font-weight: 600;
        text-decoration: none;
        white-space: nowrap;
    }

    .outbound-toast-link:hover {
        color: #f8efe6;
        text-decoration: underline;
    }

    #promoteToLeadModal .modal-dialog {
        max-width: min(460px, calc(100vw - 24px));
        margin: 12px auto;
    }

    .clients-table-card .table-responsive {
        overflow: visible;
    }

    @media (max-width: 1023.98px) {
        .clients-toolbar,
        .clients-toolbar-top,
        .clients-toolbar-bottom {
            width: 100%;
            max-width: 100%;
            min-width: 0;
        }
        .clients-toolbar-top {
            flex-direction: column;
            align-items: stretch;
            gap: 10px;
        }
        .clients-branch-switcher,
        .clients-tabs {
            display: flex !important;
            flex-wrap: nowrap !important;
            width: 100% !important;
            max-width: 100% !important;
            min-width: 0 !important;
            overflow-x: auto !important;
            overflow-y: hidden !important;
            -webkit-overflow-scrolling: touch;
            touch-action: pan-x;
            scrollbar-width: none;
            gap: 6px;
            padding-right: 1rem;
        }
        .clients-branch-switcher::-webkit-scrollbar,
        .clients-tabs::-webkit-scrollbar {
            display: none;
        }
        .clients-branch-pill,
        .clients-tab {
            flex: 0 0 auto !important;
            white-space: nowrap !important;
            min-height: 38px;
        }
        .clients-search-form {
            width: 100%;
            display: flex;
            gap: 8px;
        }
        .clients-search-wrap {
            flex: 1 1 auto;
            min-width: 0;
            width: 100%;
        }
        .clients-search-input {
            width: 100% !important;
            min-height: 42px;
            font-size: 16px !important;
        }
        .clients-table-card {
            max-width: 100%;
            overflow: hidden;
        }
        .clients-table-card .table-responsive {
            overflow-x: auto !important;
            -webkit-overflow-scrolling: touch;
            touch-action: pan-x;
            max-width: 100%;
        }
        .clients-tabs-divider {
            display: none;
        }
    }

    @media (max-width: 767.98px) {
        .clients-outbound-strip {
            flex-direction: column;
            align-items: stretch;
            gap: 8px;
        }
        #clientsImportCsvBtn,
        .clients-search-form .btn {
            min-height: 42px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }
        #clientAiScriptModal .modal-body,
        #promoteToLeadModal .modal-body {
            max-height: 80vh;
            overflow-y: auto;
        }
    }

    @media (prefers-reduced-motion: reduce) {
        .outreach-chip-link,
        .outreach-export-link,
        .btn-row-action {
            transition: none !important;
        }
    }
</style>

@section('content')
    @if (session('success'))
        <div class="alert alert-success alert-dismissible fade show mb-3" role="alert">
            {{ session('success') }}
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    @endif

    @php
        $currentSegment = $activeSegment ?? request('segment', 'all');
        $currentBranch = $activeBranch ?? \App\Models\Customer::normalizeBranchFilter(request('branch'));
        $currentTier = $activeTier ?? 'all';
        $currentSort = $activeSort ?? 'vip_first';
        $currentVipOnly = !empty($activeVipOnly);
        $currentBatchSize = $activeBatchSize ?? 30;
        $counts = $segmentCounts ?? [
            'all' => $customers->total(),
            'ltv' => $customers->total(),
            'due_for_refill' => 0,
            'silent_clients' => 0,
            'legacy_database' => 0,
            'package_renewal' => 0,
            'bleeding_vips' => 0,
        ];
        $bCounts = $branchCounts ?? [
            'all' => $counts['all'],
            'old_airport' => 0,
            'wakrah' => 0,
            'unassigned' => 0,
        ];
        $tierCounts = $silentTierCounts ?? ['all' => 0, '30_59' => 0, '60_89' => 0, '90_plus' => 0];
        $legacyInfo = $legacyMeta ?? ['batch_size' => 30, 'eligible_remaining' => 0, 'showing_count' => 0];
        $progressStats = $dailyOutreachStats ?? ['sent' => 0, 'replied' => 0, 'booked' => 0];

        $retentionSegments = ['due_for_refill', 'silent_clients', 'legacy_database', 'package_renewal'];
        $isRetentionSegment = in_array($currentSegment, $retentionSegments, true);
        $segmentToAiMode = [
            'due_for_refill' => 'maintenance',
            'silent_clients' => 'silent_winback',
            'legacy_database' => 'legacy_reintro',
            'package_renewal' => 'package_expiry',
        ];
        $segmentLabels = [
            'due_for_refill' => 'Due Back',
            'silent_clients' => 'Silent Clients',
            'legacy_database' => 'Legacy 7k DB',
            'package_renewal' => 'Package Renewals',
        ];
        $segmentToPipeline = [
            'due_for_refill' => 'beauty_planner',
            'silent_clients' => 'silent_client',
            'legacy_database' => 'legacy_7k',
            'package_renewal' => 'package_renewal',
        ];
        $activeAiMode = $segmentToAiMode[$currentSegment] ?? 'maintenance';
        $activeBucketLabel = $segmentLabels[$currentSegment] ?? 'Outbound Queue';
        $activeOutreachPipeline = $segmentToPipeline[$currentSegment] ?? 'legacy_7k';
        $canEditClients = auth()->user()?->canEdit('clients') ?? false;
        $isAdminUser = auth()->user()?->isAdmin() ?? false;

        $baseQueryParams = array_filter([
            'branch' => $currentBranch,
            'search' => request('search'),
            'outreach_agent_id' => $activeOutreachAgentId ?? null,
        ], fn ($v) => $v !== null && $v !== '');

        $activeFilterParams = array_filter([
            'segment' => $currentSegment !== 'all' ? $currentSegment : null,
            'search' => request('search'),
            'tier' => ($currentSegment === 'silent_clients' && $currentTier !== 'all') ? $currentTier : null,
            'sort' => ($currentSegment === 'silent_clients' && $currentSort !== 'vip_first') ? $currentSort : null,
            'vip_only' => ($currentSegment === 'silent_clients' && $currentVipOnly) ? 1 : null,
            'batch_size' => ($currentSegment === 'legacy_database' && $currentBatchSize !== 30) ? $currentBatchSize : null,
            'outreach_agent_id' => $activeOutreachAgentId ?? null,
        ], fn ($v) => $v !== null && $v !== '');
    @endphp

    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-3">
        <div>
            <h4 class="fw-bold mb-1">Clients</h4>
            <div class="text-muted small">Client directory and outbound reactivation queue</div>
        </div>
        <div class="d-flex align-items-center flex-wrap gap-2">
            @if ($isAdminUser)
                <a href="{{ route('customers.import.index') }}" class="btn-header-subtle" id="clientsImportCsvBtn">
                    <i class="bx bx-upload"></i>
                    <span>Import CSV</span>
                </a>
            @endif
            <a href="{{ route('appointments.calendar') }}" class="btn btn-primary">
                <i class="bx bx-plus me-1"></i> Book Appointment
            </a>
        </div>
    </div>

    <!-- Unified Toolbar: Branch Scope + Search (Top) / Directory & Outbound Tabs (Bottom) / Contextual Outbound Bar -->
    <div class="clients-toolbar" role="navigation" aria-label="Client Filters">
        <div class="clients-toolbar-top">
            <div class="clients-branch-switcher" role="group" aria-label="Branch Filter">
                <a href="{{ route('customers.index', $activeFilterParams) }}"
                    class="clients-branch-pill {{ $currentBranch === null ? 'active' : '' }}"
                    data-branch-pill="all">
                    <span>All Branches</span>
                    <span class="clients-tab-count" data-branch-count="all">{{ number_format($bCounts['all']) }}</span>
                </a>
                <a href="{{ route('customers.index', array_merge(['branch' => 'old_airport'], $activeFilterParams)) }}"
                    class="clients-branch-pill {{ $currentBranch === 'old_airport' ? 'active' : '' }}"
                    data-branch-pill="old_airport">
                    <span>Old Airport</span>
                    <span class="clients-tab-count" data-branch-count="old_airport">{{ number_format($bCounts['old_airport']) }}</span>
                </a>
                <a href="{{ route('customers.index', array_merge(['branch' => 'wakrah'], $activeFilterParams)) }}"
                    class="clients-branch-pill {{ $currentBranch === 'wakrah' ? 'active' : '' }}"
                    data-branch-pill="wakrah">
                    <span>Al Wakrah</span>
                    <span class="clients-tab-count" data-branch-count="wakrah">{{ number_format($bCounts['wakrah']) }}</span>
                </a>
                @if (($bCounts['unassigned'] ?? 0) > 0 || $currentBranch === 'unassigned')
                    <a href="{{ route('customers.index', array_merge(['branch' => 'unassigned'], $activeFilterParams)) }}"
                        class="clients-branch-pill clients-branch-pill-unassigned {{ $currentBranch === 'unassigned' ? 'active' : '' }} tooltip-bottom"
                        data-branch-pill="unassigned"
                        data-tooltip="Clients with no branch set on their profile or bookings yet.">
                        <span>Unassigned</span>
                        <span class="clients-tab-count" data-branch-count="unassigned">{{ number_format($bCounts['unassigned']) }}</span>
                    </a>
                @endif
            </div>

            <form method="GET" action="{{ route('customers.index') }}" class="clients-search-form">
                @if ($currentBranch)
                    <input type="hidden" name="branch" value="{{ $currentBranch }}">
                @endif
                @if ($currentSegment !== 'all')
                    <input type="hidden" name="segment" value="{{ $currentSegment }}">
                @endif
                @if ($currentSegment === 'silent_clients')
                    @if ($currentTier !== 'all')
                        <input type="hidden" name="tier" value="{{ $currentTier }}">
                    @endif
                    @if ($currentSort !== 'vip_first')
                        <input type="hidden" name="sort" value="{{ $currentSort }}">
                    @endif
                    @if ($currentVipOnly)
                        <input type="hidden" name="vip_only" value="1">
                    @endif
                @endif
                @if ($currentSegment === 'legacy_database' && $currentBatchSize !== 30)
                    <input type="hidden" name="batch_size" value="{{ $currentBatchSize }}">
                @endif
                @if (!empty($activeOutreachAgentId))
                    <input type="hidden" name="outreach_agent_id" value="{{ $activeOutreachAgentId }}">
                @endif
                <div class="clients-search-wrap">
                    <i class="bx bx-search"></i>
                    <input type="text" name="search" class="clients-search-input"
                        placeholder="Search name or phone..." value="{{ request('search') }}">
                </div>
                @if (request('search') || $currentSegment !== 'all' || $currentBranch)
                    <a href="{{ route('customers.index') }}" class="btn btn-sm btn-outline-secondary">Reset</a>
                @endif
            </form>
        </div>

        <div class="clients-toolbar-bottom">
            <div class="clients-tabs">
                <a href="{{ route('customers.index', array_merge($baseQueryParams, ['segment' => 'all'])) }}"
                    class="clients-tab {{ $currentSegment === 'all' ? 'active' : '' }} tooltip-bottom tooltip-align-left"
                    data-tooltip="Every client in your database.">
                    <span>All Clients</span>
                    <span class="clients-tab-count">{{ number_format($counts['all']) }}</span>
                </a>
                <a href="{{ route('customers.index', array_merge($baseQueryParams, ['segment' => 'ltv'])) }}"
                    class="clients-tab {{ $currentSegment === 'ltv' ? 'active' : '' }} tooltip-bottom"
                    data-tooltip="Clients ranked from highest total spend to lowest.">
                    <span>Top LTV</span>
                    <span class="clients-tab-count">{{ number_format($counts['all']) }}</span>
                </a>
                <span class="clients-tabs-divider" aria-hidden="true"></span>
                <a href="{{ route('customers.index', array_merge($baseQueryParams, ['segment' => 'due_for_refill'])) }}"
                    class="clients-tab {{ $currentSegment === 'due_for_refill' ? 'active' : '' }} tooltip-bottom"
                    data-tooltip="Due or overdue for roots, nails, or facial maintenance.">
                    <span>Due Back</span>
                    <span class="clients-tab-count">{{ number_format($counts['due_for_refill']) }}</span>
                </a>
                <a href="{{ route('customers.index', array_merge($baseQueryParams, ['segment' => 'silent_clients'])) }}"
                    class="clients-tab {{ $currentSegment === 'silent_clients' ? 'active' : '' }} tooltip-bottom"
                    data-tooltip="Past clients with no visit in 30+ days and no upcoming booking.">
                    <span>Silent Clients</span>
                    <span class="clients-tab-count">{{ number_format($counts['silent_clients']) }}</span>
                </a>
                <a href="{{ route('customers.index', array_merge($baseQueryParams, ['segment' => 'legacy_database'])) }}"
                    class="clients-tab {{ $currentSegment === 'legacy_database' ? 'active' : '' }} tooltip-bottom"
                    data-tooltip="Imported legacy contacts with no appointments yet, served in daily batches.">
                    <span>Legacy 7k DB</span>
                    <span class="clients-tab-count">{{ number_format($counts['legacy_database']) }}</span>
                </a>
                <a href="{{ route('customers.index', array_merge($baseQueryParams, ['segment' => 'package_renewal'])) }}"
                    class="clients-tab {{ $currentSegment === 'package_renewal' ? 'active' : '' }} tooltip-bottom"
                    data-tooltip="Has 1 package session left or expires within 3 weeks.">
                    <span>Package Renewals</span>
                    <span class="clients-tab-count">{{ number_format($counts['package_renewal']) }}</span>
                </a>
            </div>
        </div>

        @if ($isRetentionSegment)
            <div class="clients-outbound-strip" id="outboundContextBar">
                <div class="outreach-progress-line" id="dailyOutreachBar">
                    <span>Today's outreach:</span>
                    <span>
                        <span class="outreach-progress-metric" id="dailyOutreachSent">{{ number_format($progressStats['sent']) }}</span> sent
                        · <span class="outreach-progress-metric is-replied" id="dailyOutreachReplied">{{ number_format($progressStats['replied']) }}</span> replied
                        · <span class="outreach-progress-metric is-booked" id="dailyOutreachBooked">{{ number_format($progressStats['booked']) }}</span> booked
                    </span>
                    @if (!empty($canFilterOutreachAgent) && isset($outreachAgents) && $outreachAgents->isNotEmpty())
                        <select class="outreach-inline-select" id="outreachAgentFilter" aria-label="Filter daily outreach by agent">
                            <option value="">All agents</option>
                            @foreach ($outreachAgents as $ag)
                                <option value="{{ $ag->id }}" {{ (int) ($activeOutreachAgentId ?? 0) === (int) $ag->id ? 'selected' : '' }}>
                                    {{ $ag->name }}
                                </option>
                            @endforeach
                        </select>
                    @endif
                </div>

                <div class="outreach-inline-controls">
                    @if ($currentSegment === 'silent_clients')
                        @php
                            $silentBaseParams = array_filter([
                                'segment' => 'silent_clients',
                                'branch' => $currentBranch,
                                'search' => request('search'),
                                'sort' => $currentSort !== 'vip_first' ? $currentSort : null,
                                'vip_only' => $currentVipOnly ? 1 : null,
                                'outreach_agent_id' => $activeOutreachAgentId ?? null,
                            ], fn ($v) => $v !== null && $v !== '');
                        @endphp
                        <div class="outreach-inline-group" role="group" aria-label="Inactivity tier">
                            @foreach (['all' => 'All (30d+)', '30_59' => '30–59d', '60_89' => '60–89d', '90_plus' => '90d+'] as $tierKey => $tierLabel)
                                <a href="{{ route('customers.index', array_merge($silentBaseParams, $tierKey !== 'all' ? ['tier' => $tierKey] : [])) }}"
                                    class="outreach-chip-link {{ $currentTier === $tierKey ? 'active' : '' }}">
                                    <span>{{ $tierLabel }}</span>
                                    <span style="opacity: 0.72;">{{ number_format($tierCounts[$tierKey] ?? 0) }}</span>
                                </a>
                            @endforeach
                        </div>

                        <select class="outreach-inline-select" id="silentSortSelect" aria-label="Sort silent clients">
                            <option value="vip_first" {{ $currentSort === 'vip_first' ? 'selected' : '' }}>VIP First</option>
                            <option value="most_recent" {{ $currentSort === 'most_recent' ? 'selected' : '' }}>Most Recent</option>
                            <option value="longest_away" {{ $currentSort === 'longest_away' ? 'selected' : '' }}>Longest Away</option>
                        </select>

                        <a href="{{ route('customers.index', array_filter([
                                'segment' => 'silent_clients',
                                'branch' => $currentBranch,
                                'search' => request('search'),
                                'tier' => $currentTier !== 'all' ? $currentTier : null,
                                'sort' => $currentSort !== 'vip_first' ? $currentSort : null,
                                'vip_only' => $currentVipOnly ? 0 : 1,
                                'outreach_agent_id' => $activeOutreachAgentId ?? null,
                            ], fn ($v) => $v !== null && $v !== '')) }}"
                            class="outreach-chip-link {{ $currentVipOnly ? 'active' : '' }}"
                            style="border: 1px solid rgba(229, 184, 168, 0.22);">
                            VIP only
                        </a>
                    @elseif ($currentSegment === 'legacy_database')
                        <span style="color: #b8a29a; font-variant-numeric: tabular-nums;" id="legacyBatchSummary">
                            Showing batch of {{ number_format($legacyInfo['showing_count']) }} · {{ number_format($legacyInfo['eligible_remaining']) }} eligible remaining
                        </span>
                        <div class="outreach-inline-group" role="group" aria-label="Daily batch size">
                            @foreach ([30, 50] as $bSize)
                                <a href="{{ route('customers.index', array_filter([
                                        'segment' => 'legacy_database',
                                        'branch' => $currentBranch,
                                        'search' => request('search'),
                                        'batch_size' => $bSize,
                                        'outreach_agent_id' => $activeOutreachAgentId ?? null,
                                    ], fn ($v) => $v !== null && $v !== '')) }}"
                                    class="outreach-chip-link {{ (int) $currentBatchSize === $bSize ? 'active' : '' }}">
                                    {{ $bSize }} / batch
                                </a>
                            @endforeach
                        </div>
                    @endif

                    @if ($isAdminUser)
                        @php
                            $exportParams = array_filter([
                                'segment' => $currentSegment,
                                'branch' => $currentBranch,
                                'tier' => ($currentSegment === 'silent_clients' && $currentTier !== 'all') ? $currentTier : null,
                                'sort' => ($currentSegment === 'silent_clients' && $currentSort !== 'vip_first') ? $currentSort : null,
                                'vip_only' => ($currentSegment === 'silent_clients' && $currentVipOnly) ? 1 : null,
                                'search' => request('search'),
                            ], fn ($v) => $v !== null && $v !== '');
                        @endphp
                        <a href="{{ route('customers.export-outreach-csv', $exportParams) }}"
                            class="outreach-export-link" id="exportOutreachCsvBtn">
                            Export CSV
                        </a>
                    @endif
                </div>
            </div>
        @endif
    </div>

    <div class="outbound-toast-bar d-none" id="outboundActionToast" role="status" aria-live="polite">
        <span id="outboundActionToastMsg"></span>
        <a href="{{ route('leads.index', ['tab' => 'all']) }}" class="outbound-toast-link" id="outboundActionToastLink">Open Leads &rarr;</a>
    </div>

    <div class="clients-table-card mb-3">
        <div class="table-responsive">
            <table class="clients-clean-table">
                <thead>
                    <tr>
                        <th>CLIENT</th>
                        <th>STATUS</th>
                        <th>POINTS</th>
                        <th>VISITS</th>
                        <th>LAST VISIT</th>
                        <th>TOTAL SPENT</th>
                        <th class="text-end">ACTIONS</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($customers as $customer)
                        @php
                            $tierInfo = $customerTiers[$customer->id] ?? ['badges' => [], 'wa_phone' => preg_replace('/\D+/', '', (string) $customer->phone)];
                            $points = (int) ($customer->loyalty_points ?? 0);
                            $lastVisitFormatted = ($lastVisit[$customer->id] ?? null)
                                ? \Illuminate\Support\Carbon::parse($lastVisit[$customer->id])->format('d M Y')
                                : 'No past visit';
                        @endphp
                        <tr data-customer-row="{{ $customer->id }}">
                            <td>
                                <div class="d-flex align-items-center gap-2">
                                    <div>
                                        <a href="{{ route('customers.show', $customer->id) }}" class="client-name-link">
                                            {{ $customer->name ?? 'Unnamed' }}
                                        </a>
                                        @if ($dueCustomerIds->contains($customer->id))
                                            <span class="badge bg-warning text-dark ms-1"
                                                data-tooltip="Due for a service touch-up"><i class="bx bx-bell"></i></span>
                                        @endif
                                        <div class="client-phone-sub d-flex align-items-center flex-wrap gap-2">
                                            <span>{{ $customer->phone }}</span>
                                            @php
                                                $rowBranchBadge = $tierInfo['branch_badge'] ?? $customer->branch_label;
                                            @endphp
                                            @if ($rowBranchBadge)
                                                <span class="client-branch-badge">{{ $rowBranchBadge }}</span>
                                            @endif
                                            @if ($customer->isDnd())
                                                <span class="client-dnd-tag">DND</span>
                                            @endif
                                        </div>
                                    </div>
                                </div>
                            </td>
                            <td class="text-nowrap">
                                <div class="d-inline-flex align-items-center gap-1 flex-nowrap">
                                    @forelse ($tierInfo['badges'] as $badge)
                                        <span class="status-pill {{ $badge['class'] }}"
                                            data-tooltip="{{ $badge['tooltip'] ?? '' }}">
                                            {{ $badge['label'] }}
                                        </span>
                                    @empty
                                        <span class="status-dot-active">Active</span>
                                    @endforelse
                                </div>
                            </td>
                            <td class="text-nowrap">
                                @if ($points > 0)
                                    <span class="points-chip" data-tooltip="1 point = 1 QAR discount at checkout.">
                                        💎 {{ $points }} pts
                                    </span>
                                @else
                                    <span class="text-muted">—</span>
                                @endif
                            </td>
                            <td class="text-nowrap">{{ $customer->appointments_count }}</td>
                            <td class="text-nowrap">
                                @if ($lastVisit[$customer->id] ?? null)
                                    {{ \Illuminate\Support\Carbon::parse($lastVisit[$customer->id])->format('d M Y') }}
                                @else
                                    <span class="text-muted">—</span>
                                @endif
                            </td>
                            <td class="text-nowrap fw-semibold">
                                {{ number_format($ltv[$customer->id] ?? 0, 2) }} QAR
                            </td>
                            <td class="text-end text-nowrap">
                                <div class="row-actions-group">
                                    @if ($isRetentionSegment)
                                        @php
                                            $rowE164Phone = \App\Models\Customer::normalizePhoneE164($customer->phone) ?: $customer->phone;
                                            $rowBranchCode = $tierInfo['primary_branch'] ?? \App\Models\Customer::normalizeBranch($tierInfo['last_branch'] ?? null) ?? ($currentBranch !== 'unassigned' ? $currentBranch : null);
                                            $bookNowParams = array_filter([
                                                'open_booking' => 1,
                                                'customer_id' => $customer->id,
                                                'name' => $customer->name,
                                                'phone' => $rowE164Phone,
                                                'branch' => $rowBranchCode,
                                            ], fn ($v) => $v !== null && $v !== '');
                                        @endphp
                                        <button type="button"
                                            class="btn-row-action btn-row-ai js-open-client-ai-script"
                                            data-customer-id="{{ $customer->id }}"
                                            data-endpoint="{{ route('customers.ai-retention-script', $customer->id) }}"
                                            data-outreach-url="{{ route('customers.outreach-logs.store', $customer->id) }}"
                                            data-pipeline="{{ $activeOutreachPipeline }}"
                                            data-client-name="{{ $customer->name ?? 'Valued Client' }}"
                                            data-client-phone="{{ $customer->phone }}"
                                            data-whatsapp-digits="{{ \App\Models\Customer::whatsappDigits($customer->phone) }}"
                                            data-is-dnd="{{ $customer->isDnd() ? '1' : '0' }}"
                                            data-dnd-reason="{{ $customer->dnd_reason ?? '' }}"
                                            data-bucket-label="{{ $activeBucketLabel }}"
                                            data-mode="{{ $activeAiMode }}"
                                            data-last-visit="{{ $lastVisitFormatted }}"
                                            data-points="{{ $points }}"
                                            data-service="{{ $tierInfo['last_service'] ?? 'Signature Salon Ritual' }}"
                                            data-staff="{{ $tierInfo['last_staff'] ?? 'your stylist' }}"
                                            data-branch="{{ $rowBranchCode ?? 'old_airport' }}"
                                            data-days-overdue="{{ $tierInfo['days_since'] ?? 30 }}"
                                            data-tooltip="Preview personalized WhatsApp script">
                                            ✨ AI Script
                                        </button>
                                        <a href="{{ route('appointments.calendar', $bookNowParams) }}"
                                            class="btn-row-action btn-row-book"
                                            data-tooltip="Book appointment with client details prefilled">
                                            Book Now
                                        </a>
                                        @if ($canEditClients)
                                            <button type="button"
                                                class="btn-row-action btn-row-promote js-open-promote-lead"
                                                data-customer-id="{{ $customer->id }}"
                                                data-promote-url="{{ route('customers.promote-to-lead', $customer->id) }}"
                                                data-pipeline="{{ $activeOutreachPipeline }}"
                                                data-bucket-label="{{ $activeBucketLabel }}"
                                                data-client-name="{{ $customer->name ?? 'Valued Client' }}"
                                                data-client-phone="{{ $rowE164Phone }}"
                                                data-branch="{{ $rowBranchCode ?? '' }}"
                                                data-service="{{ $tierInfo['last_service'] ?? '' }}"
                                                data-tooltip="Client replied, move into active Leads follow-up">
                                                Client Replied
                                            </button>
                                        @endif
                                    @endif
                                    <a href="{{ route('customers.show', $customer->id) }}"
                                        class="btn-row-action btn-row-profile tooltip-align-right"
                                        data-tooltip="Open client profile">
                                        Profile
                                    </a>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="text-center text-muted py-4">No clients found</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    {{ $customers->links() }}

    @if ($isRetentionSegment)
        <!-- Minimalist AI Warm Outreach Script Modal -->
        <div class="modal fade" id="clientAiScriptModal" tabindex="-1" aria-labelledby="clientAiScriptModalLabel" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content ai-modal-card">
                    <div class="modal-header border-0 pb-2 d-flex justify-content-between align-items-start gap-2">
                        <div class="min-w-0">
                            <h6 class="modal-title fw-semibold mb-1" id="clientAiScriptModalLabel" style="font-size: 16px; color: #f8efe6;">
                                Outreach script · <span id="aiModalClientName">Client</span>
                            </h6>
                            <div class="ai-context-line" id="aiModalClientPhone"></div>
                        </div>
                        <div class="d-flex align-items-center gap-2 flex-shrink-0">
                            <div class="ai-lang-toggle" role="group" aria-label="Script language">
                                <button type="button" class="ai-lang-btn active" data-lang="en">EN</button>
                                <button type="button" class="ai-lang-btn" data-lang="ar">عربي</button>
                            </div>
                            <button type="button" class="ai-modal-close" data-bs-dismiss="modal" aria-label="Close">&times;</button>
                        </div>
                    </div>
                    <div class="modal-body pt-2 pb-3">
                        <div class="ai-dnd-notice d-none mb-3" id="aiModalDndNotice" role="alert">
                            Do Not Disturb active — opted out of promotional outreach<span id="aiModalDndReasonSuffix"></span>
                        </div>

                        <div class="ai-context-line mb-2" id="aiModalBucketContext"></div>

                        <textarea class="ai-script-box" id="aiModalScriptOutput" rows="4" aria-label="Outreach script">Generating personalized script...</textarea>

                        <div class="ai-modal-feedback d-none" id="aiModalFeedback" role="status" aria-live="polite"></div>

                        <div class="d-flex flex-column gap-2 mt-3">
                            @if ($canEditClients)
                                <button type="button" class="ai-btn-primary w-100" id="aiModalOpenLogBtn">
                                    <span>Open WhatsApp &amp; Log Sent</span>
                                </button>
                            @endif
                            <div class="d-flex align-items-center justify-content-between gap-2 flex-wrap">
                                @if ($canEditClients)
                                    <button type="button" class="ai-btn-secondary flex-grow-1" id="aiModalCopyLogBtn">
                                        <i class="bx bx-check"></i>
                                        <span>Copy &amp; Log Sent</span>
                                    </button>
                                @endif
                                <button type="button" class="ai-btn-ghost" id="aiModalCopyOnlyBtn">Copy Only</button>
                                <button type="button" class="ai-btn-ghost" id="aiModalRegenerateBtn">Regenerate</button>
                            </div>
                        </div>

                        @if ($canEditClients)
                            <div class="ai-footer-bar">
                                <div class="d-inline-flex align-items-center gap-2" role="group" aria-label="Snooze client">
                                    <span style="font-size: 13px; color: #b8a29a;">Snooze</span>
                                    <button type="button" class="ai-chip-btn js-ai-snooze" data-snooze-days="7">7d</button>
                                    <button type="button" class="ai-chip-btn js-ai-snooze" data-snooze-days="14">14d</button>
                                    <button type="button" class="ai-chip-btn js-ai-snooze" data-snooze-days="30">30d</button>
                                </div>
                                <button type="button" class="ai-dnd-trigger" id="aiModalMarkDndBtn">Mark DND</button>
                            </div>

                            <div class="ai-dnd-confirm d-none" id="aiModalDndConfirm">
                                <div style="font-size: 13px; color: #f8efe6; font-weight: 500;" class="mb-2">
                                    Confirm Do Not Disturb? This permanently excludes the client from promotional outreach.
                                </div>
                                <input type="text" id="aiModalDndReasonInput" class="form-control form-control-sm mb-2"
                                    maxlength="180" placeholder="Optional reason (e.g. asked not to be contacted)"
                                    style="background: rgba(14, 11, 10, 0.7); border-color: rgba(253, 164, 175, 0.3); color: #f8efe6;">
                                <div class="d-flex align-items-center justify-content-end gap-2">
                                    <button type="button" class="ai-btn-ghost" id="aiModalDndCancelBtn">Cancel</button>
                                    <button type="button" class="ai-dnd-trigger" id="aiModalDndConfirmBtn"
                                        style="background: rgba(253, 164, 175, 0.16); font-weight: 600;">Confirm DND</button>
                                </div>
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        </div>

        @if ($canEditClients)
            <!-- Compact Client Replied -> Move to Leads Modal -->
            <div class="modal fade" id="promoteToLeadModal" tabindex="-1" aria-labelledby="promoteToLeadModalLabel" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content ai-modal-card">
                        <div class="modal-header border-0 pb-2 d-flex justify-content-between align-items-start gap-2">
                            <div class="min-w-0">
                                <h6 class="modal-title fw-semibold mb-1" id="promoteToLeadModalLabel" style="font-size: 16px; color: #f8efe6;">
                                    Move to Leads · <span id="promoteClientName">Client</span>
                                </h6>
                                <div class="ai-context-line" id="promoteClientMeta"></div>
                            </div>
                            <button type="button" class="ai-modal-close" data-bs-dismiss="modal" aria-label="Close">&times;</button>
                        </div>
                        <div class="modal-body pt-2 pb-3">
                            <div class="mb-3">
                                <label class="form-label small" for="promoteNoteInput" style="color: #b8a29a;">
                                    Reply note (optional)
                                </label>
                                <textarea id="promoteNoteInput" class="ai-script-box" rows="3" maxlength="500"
                                    placeholder="What did the client ask about? (e.g. asked for Balayage slots Thursday evening)"></textarea>
                            </div>
                            <div class="mb-3">
                                <label class="form-label small" for="promoteBranchSelect" style="color: #b8a29a;">
                                    Branch
                                </label>
                                <select id="promoteBranchSelect" class="form-select form-select-sm"
                                    style="background: rgba(14, 11, 10, 0.65); border-color: rgba(229, 184, 168, 0.22); color: #f8efe6;">
                                    <option value="">Unspecified / Auto</option>
                                    <option value="old_airport">Old Airport</option>
                                    <option value="wakrah">Al Wakrah</option>
                                </select>
                            </div>
                            <div class="ai-modal-feedback d-none mb-2" id="promoteFeedback" role="status" aria-live="polite"></div>
                            <div class="d-flex align-items-center justify-content-end gap-2">
                                <button type="button" class="ai-btn-ghost" data-bs-dismiss="modal">Cancel</button>
                                <button type="button" class="ai-btn-primary" id="promoteSubmitBtn">Move to Leads</button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        @endif

        <script>
            document.addEventListener('DOMContentLoaded', function () {
                const modalEl = document.getElementById('clientAiScriptModal');
                if (!modalEl) return;

                const canEdit = @json($canEditClients);
                const nameEl = document.getElementById('aiModalClientName');
                const phoneEl = document.getElementById('aiModalClientPhone');
                const contextEl = document.getElementById('aiModalBucketContext');
                const outputEl = document.getElementById('aiModalScriptOutput');
                const feedbackEl = document.getElementById('aiModalFeedback');
                const dndNoticeEl = document.getElementById('aiModalDndNotice');
                const dndReasonSuffixEl = document.getElementById('aiModalDndReasonSuffix');
                const openLogBtn = document.getElementById('aiModalOpenLogBtn');
                const copyLogBtn = document.getElementById('aiModalCopyLogBtn');
                const copyOnlyBtn = document.getElementById('aiModalCopyOnlyBtn');
                const regenBtn = document.getElementById('aiModalRegenerateBtn');
                const markDndBtn = document.getElementById('aiModalMarkDndBtn');
                const dndConfirmEl = document.getElementById('aiModalDndConfirm');
                const dndReasonInput = document.getElementById('aiModalDndReasonInput');
                const dndCancelBtn = document.getElementById('aiModalDndCancelBtn');
                const dndConfirmBtn = document.getElementById('aiModalDndConfirmBtn');
                const snoozeBtns = modalEl.querySelectorAll('.js-ai-snooze');
                const langBtns = modalEl.querySelectorAll('.ai-lang-btn');

                let activeState = {
                    customerId: null,
                    endpoint: '',
                    outreachUrl: '',
                    pipeline: 'beauty_planner',
                    whatsappDigits: '',
                    phone: '',
                    mode: 'maintenance',
                    service: 'Signature Salon Ritual',
                    staff: 'your stylist',
                    branch: 'old_airport',
                    daysOverdue: 30,
                    language: 'en',
                    isDnd: false,
                    dndReason: ''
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

                function applyDndState(isDnd, reason) {
                    activeState.isDnd = Boolean(isDnd);
                    activeState.dndReason = reason || '';
                    if (dndNoticeEl) dndNoticeEl.classList.toggle('d-none', !activeState.isDnd);
                    if (dndReasonSuffixEl) dndReasonSuffixEl.textContent = activeState.dndReason ? ' · ' + activeState.dndReason : '';
                    if (openLogBtn) {
                        openLogBtn.disabled = activeState.isDnd;
                        openLogBtn.title = activeState.isDnd ? 'Disabled — Do Not Disturb active' : '';
                    }
                    if (copyLogBtn) {
                        copyLogBtn.disabled = activeState.isDnd;
                        copyLogBtn.title = activeState.isDnd ? 'Disabled — Do Not Disturb active' : '';
                    }
                    if (markDndBtn) markDndBtn.classList.toggle('d-none', activeState.isDnd);
                    if (dndConfirmEl) dndConfirmEl.classList.add('d-none');
                }

                function setBusy(busy) {
                    if (openLogBtn) openLogBtn.disabled = busy || activeState.isDnd;
                    if (copyLogBtn) copyLogBtn.disabled = busy || activeState.isDnd;
                    if (markDndBtn) markDndBtn.disabled = busy;
                    if (dndConfirmBtn) dndConfirmBtn.disabled = busy;
                    snoozeBtns.forEach(b => { b.disabled = busy; });
                }

                function removeSuppressedRow(customerId) {
                    if (!customerId) return;
                    const row = document.querySelector('tr[data-customer-row="' + customerId + '"]');
                    if (row) {
                        row.style.transition = 'opacity 160ms cubic-bezier(0.22, 1, 0.36, 1)';
                        row.style.opacity = '0';
                        setTimeout(() => row.remove(), 180);
                    }
                    const activeTabCount = document.querySelector('.clients-tab.active .clients-tab-count');
                    if (activeTabCount) {
                        const n = parseInt(activeTabCount.textContent.replace(/\D/g, ''), 10);
                        if (!Number.isNaN(n) && n > 0) {
                            activeTabCount.textContent = String(n - 1);
                        }
                    }
                }

                async function logOutreach(payload) {
                    if (!activeState.outreachUrl) return null;
                    setBusy(true);
                    try {
                        const resp = await fetch(activeState.outreachUrl, {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': getCsrfToken()
                            },
                            body: JSON.stringify(payload)
                        });
                        const data = await resp.json().catch(() => ({}));
                        if (!resp.ok || !data.success) {
                            showFeedback(data.message || 'Could not save outreach log.', true);
                            return null;
                        }
                        return data;
                    } catch (err) {
                        showFeedback('Network error while logging outreach.', true);
                        return null;
                    } finally {
                        setBusy(false);
                    }
                }

                function fetchAiScript() {
                    if (!activeState.endpoint) return;
                    outputEl.value = activeState.language === 'ar'
                        ? 'جاري كتابة رسالة مخصصة...'
                        : 'Generating personalized script...';
                    outputEl.setAttribute('dir', activeState.language === 'ar' ? 'rtl' : 'ltr');
                    regenBtn.disabled = true;

                    fetch(activeState.endpoint, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': getCsrfToken()
                        },
                        body: JSON.stringify({
                            mode: activeState.mode,
                            language: activeState.language,
                            service_name: activeState.service,
                            last_staff_name: activeState.staff,
                            branch: activeState.branch,
                            days_overdue: activeState.daysOverdue
                        })
                    })
                    .then(r => r.json())
                    .then(data => {
                        outputEl.value = data.script || 'Could not generate script. Please try again.';
                        if (typeof data.is_dnd === 'boolean') {
                            applyDndState(data.is_dnd, data.dnd_reason || '');
                        }
                        if (data.whatsapp_digits) {
                            activeState.whatsappDigits = data.whatsapp_digits;
                        }
                    })
                    .catch(() => {
                        outputEl.value = 'Could not generate script right now. Please try again.';
                    })
                    .finally(() => {
                        regenBtn.disabled = false;
                    });
                }

                document.querySelectorAll('.js-open-client-ai-script').forEach(btn => {
                    btn.addEventListener('click', function () {
                        activeState.customerId = this.dataset.customerId || null;
                        activeState.endpoint = this.dataset.endpoint || '';
                        activeState.outreachUrl = this.dataset.outreachUrl || '';
                        activeState.pipeline = this.dataset.pipeline || 'beauty_planner';
                        activeState.whatsappDigits = this.dataset.whatsappDigits || '';
                        activeState.phone = this.dataset.clientPhone || '';
                        activeState.mode = this.dataset.mode || 'maintenance';
                        activeState.service = this.dataset.service || 'Signature Salon Ritual';
                        activeState.staff = this.dataset.staff || 'your stylist';
                        activeState.branch = this.dataset.branch || 'old_airport';
                        activeState.daysOverdue = parseInt(this.dataset.daysOverdue || '30', 10);

                        nameEl.textContent = this.dataset.clientName || 'Client';
                        phoneEl.textContent = this.dataset.clientPhone || '';

                        const parts = [this.dataset.bucketLabel || 'Retention'];
                        if (this.dataset.lastVisit) {
                            parts.push('Last visit ' + this.dataset.lastVisit);
                        }
                        if (parseInt(this.dataset.points || '0', 10) > 0) {
                            parts.push(this.dataset.points + ' pts');
                        }
                        contextEl.textContent = parts.join(' · ');

                        clearFeedback();
                        if (dndReasonInput) dndReasonInput.value = '';
                        applyDndState(this.dataset.isDnd === '1', this.dataset.dndReason || '');

                        const bsModal = bootstrap.Modal.getOrCreateInstance(modalEl);
                        bsModal.show();
                        fetchAiScript();
                    });
                });

                langBtns.forEach(btn => {
                    btn.addEventListener('click', function () {
                        langBtns.forEach(b => b.classList.remove('active'));
                        this.classList.add('active');
                        activeState.language = this.dataset.lang || 'en';
                        fetchAiScript();
                    });
                });

                regenBtn.addEventListener('click', function () {
                    fetchAiScript();
                });

                copyOnlyBtn.addEventListener('click', function () {
                    const text = (outputEl.value || '').trim();
                    if (!text) return;
                    copyText(text).then(() => {
                        showFeedback('Copied without logging.');
                    });
                });

                if (canEdit && openLogBtn) {
                    openLogBtn.addEventListener('click', async function () {
                        if (activeState.isDnd) return;
                        const text = (outputEl.value || '').trim();
                        if (!text) return;
                        let digits = (activeState.whatsappDigits || activeState.phone || '').replace(/\D/g, '');
                        if (digits.length > 0 && digits.length <= 8) digits = '974' + digits;
                        if (digits) {
                            window.open('https://wa.me/' + digits + '?text=' + encodeURIComponent(text), '_blank', 'noopener');
                        }
                        const res = await logOutreach({
                            pipeline: activeState.pipeline,
                            channel: 'whatsapp',
                            outcome: 'sent',
                            notes: 'WhatsApp script sent (' + activeState.service + ')'
                        });
                        if (res) {
                            showFeedback('WhatsApp opened & outreach logged.');
                            bumpDailyMetric('dailyOutreachSent');
                            removeSuppressedRow(activeState.customerId);
                            setTimeout(() => bootstrap.Modal.getOrCreateInstance(modalEl).hide(), 750);
                        }
                    });
                }

                if (canEdit && copyLogBtn) {
                    copyLogBtn.addEventListener('click', async function () {
                        if (activeState.isDnd) return;
                        const text = (outputEl.value || '').trim();
                        if (!text) return;
                        await copyText(text);
                        const res = await logOutreach({
                            pipeline: activeState.pipeline,
                            channel: 'whatsapp',
                            outcome: 'sent',
                            notes: 'Copied & logged (' + activeState.service + ')'
                        });
                        if (res) {
                            showFeedback('Copied & logged as sent.');
                            bumpDailyMetric('dailyOutreachSent');
                            removeSuppressedRow(activeState.customerId);
                            setTimeout(() => bootstrap.Modal.getOrCreateInstance(modalEl).hide(), 750);
                        }
                    });
                }

                if (canEdit) {
                    snoozeBtns.forEach(btn => {
                        btn.addEventListener('click', async function () {
                            const days = parseInt(this.dataset.snoozeDays || '7', 10);
                            const res = await logOutreach({
                                pipeline: activeState.pipeline,
                                channel: 'whatsapp',
                                outcome: 'snoozed',
                                snooze_days: days,
                                notes: 'Snoozed for ' + days + ' days'
                            });
                            if (res) {
                                const untilLabel = res.log?.snooze_until_label || (days + ' days');
                                showFeedback('Snoozed until ' + untilLabel + '.');
                                removeSuppressedRow(activeState.customerId);
                                setTimeout(() => bootstrap.Modal.getOrCreateInstance(modalEl).hide(), 750);
                            }
                        });
                    });

                    if (markDndBtn && dndConfirmEl) {
                        markDndBtn.addEventListener('click', function () {
                            dndConfirmEl.classList.remove('d-none');
                            dndReasonInput?.focus();
                        });
                    }

                    if (dndCancelBtn && dndConfirmEl) {
                        dndCancelBtn.addEventListener('click', function () {
                            dndConfirmEl.classList.add('d-none');
                        });
                    }

                    if (dndConfirmBtn) {
                        dndConfirmBtn.addEventListener('click', async function () {
                            const reason = (dndReasonInput?.value || '').trim();
                            const res = await logOutreach({
                                pipeline: activeState.pipeline,
                                channel: 'whatsapp',
                                outcome: 'dnd',
                                notes: reason || 'Marked Do Not Disturb'
                            });
                            if (res) {
                                applyDndState(true, res.customer_state?.dnd_reason || reason);
                                showFeedback('Marked Do Not Disturb.');
                                removeSuppressedRow(activeState.customerId);
                                setTimeout(() => bootstrap.Modal.getOrCreateInstance(modalEl).hide(), 800);
                            }
                        });
                    }
                }
                function bumpDailyMetric(elementId) {
                    const el = document.getElementById(elementId);
                    if (!el) return;
                    const n = parseInt((el.textContent || '').replace(/\D/g, ''), 10);
                    if (!Number.isNaN(n)) {
                        el.textContent = (n + 1).toLocaleString();
                    }
                }

                // Inline Silent Clients sort + Daily Outreach agent filter redirects
                const silentSortSelect = document.getElementById('silentSortSelect');
                if (silentSortSelect) {
                    silentSortSelect.addEventListener('change', function () {
                        const url = new URL(window.location.href);
                        url.searchParams.set('segment', 'silent_clients');
                        url.searchParams.set('sort', this.value);
                        url.searchParams.delete('page');
                        window.location.href = url.toString();
                    });
                }

                const outreachAgentFilter = document.getElementById('outreachAgentFilter');
                if (outreachAgentFilter) {
                    outreachAgentFilter.addEventListener('change', function () {
                        const url = new URL(window.location.href);
                        if (this.value) {
                            url.searchParams.set('outreach_agent_id', this.value);
                        } else {
                            url.searchParams.delete('outreach_agent_id');
                        }
                        window.location.href = url.toString();
                    });
                }

                // Client Replied -> Move to Leads modal handler
                const promoteModalEl = document.getElementById('promoteToLeadModal');
                if (canEdit && promoteModalEl) {
                    const pNameEl = document.getElementById('promoteClientName');
                    const pMetaEl = document.getElementById('promoteClientMeta');
                    const pNoteInput = document.getElementById('promoteNoteInput');
                    const pBranchSelect = document.getElementById('promoteBranchSelect');
                    const pFeedbackEl = document.getElementById('promoteFeedback');
                    const pSubmitBtn = document.getElementById('promoteSubmitBtn');
                    const toastBar = document.getElementById('outboundActionToast');
                    const toastMsg = document.getElementById('outboundActionToastMsg');
                    const toastLink = document.getElementById('outboundActionToastLink');

                    let promoteState = {
                        customerId: null,
                        url: '',
                        pipeline: 'manual_360',
                        service: '',
                        name: ''
                    };

                    document.querySelectorAll('.js-open-promote-lead').forEach(btn => {
                        btn.addEventListener('click', function () {
                            promoteState = {
                                customerId: this.dataset.customerId || null,
                                url: this.dataset.promoteUrl || '',
                                pipeline: this.dataset.pipeline || 'manual_360',
                                service: this.dataset.service || '',
                                name: this.dataset.clientName || 'Client'
                            };
                            pNameEl.textContent = promoteState.name;
                            const metaParts = [this.dataset.bucketLabel || 'Outbound Queue'];
                            if (this.dataset.clientPhone) metaParts.push(this.dataset.clientPhone);
                            pMetaEl.textContent = metaParts.join(' · ');
                            pNoteInput.value = '';
                            pBranchSelect.value = this.dataset.branch || '';
                            if (pFeedbackEl) {
                                pFeedbackEl.textContent = '';
                                pFeedbackEl.classList.add('d-none');
                                pFeedbackEl.classList.remove('is-error');
                            }
                            bootstrap.Modal.getOrCreateInstance(promoteModalEl).show();
                            setTimeout(() => pNoteInput?.focus(), 180);
                        });
                    });

                    if (pSubmitBtn) {
                        pSubmitBtn.addEventListener('click', async function () {
                            if (!promoteState.url) return;
                            pSubmitBtn.disabled = true;
                            try {
                                const resp = await fetch(promoteState.url, {
                                    method: 'POST',
                                    headers: {
                                        'Content-Type': 'application/json',
                                        'Accept': 'application/json',
                                        'X-CSRF-TOKEN': getCsrfToken()
                                    },
                                    body: JSON.stringify({
                                        pipeline: promoteState.pipeline,
                                        notes: (pNoteInput.value || '').trim() || null,
                                        branch: pBranchSelect.value || null,
                                        service_interest: promoteState.service || null
                                    })
                                });
                                const data = await resp.json().catch(() => ({}));
                                if (!resp.ok || !data.success) {
                                    if (pFeedbackEl) {
                                        pFeedbackEl.textContent = data.message || 'Could not move client to Leads.';
                                        pFeedbackEl.classList.add('is-error');
                                        pFeedbackEl.classList.remove('d-none');
                                    }
                                    return;
                                }

                                bumpDailyMetric('dailyOutreachReplied');
                                removeSuppressedRow(promoteState.customerId);
                                bootstrap.Modal.getOrCreateInstance(promoteModalEl).hide();

                                if (toastBar && toastMsg) {
                                    toastMsg.textContent = promoteState.name + ': ' + (data.message || 'Moved to Leads.');
                                    if (toastLink && data.leads_url) {
                                        toastLink.href = data.leads_url;
                                    }
                                    toastBar.classList.remove('d-none');
                                }
                            } catch (err) {
                                if (pFeedbackEl) {
                                    pFeedbackEl.textContent = 'Network error while moving client to Leads.';
                                    pFeedbackEl.classList.add('is-error');
                                    pFeedbackEl.classList.remove('d-none');
                                }
                            } finally {
                                pSubmitBtn.disabled = false;
                            }
                        });
                    }
                }
            });
        </script>
    @endif
@endsection
