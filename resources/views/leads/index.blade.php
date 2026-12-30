@extends('layouts.app')

@section('title', 'Lead Management')

<style>
    [x-cloak] {
        display: none !important;
    }

    .lm-page {
        padding: 4px 2px 40px;
        color: #f8efe6;
    }

    .lm-num {
        font-variant-numeric: tabular-nums;
    }

    /* ---- Single-Row Minimalist Header ---- */
    .lm-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 16px;
        margin-bottom: 24px;
    }

    .lm-title {
        font-family: 'Playfair Display', Georgia, serif;
        font-size: 1.85rem;
        font-weight: 600;
        letter-spacing: -0.015em;
        line-height: 1.18;
        color: #f8efe6;
        margin: 0;
    }

    .lm-subtitle {
        font-size: 0.83rem;
        color: #9c857d;
        margin: 5px 0 0;
        line-height: 1.45;
    }

    .lm-header-actions {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
    }

    .lm-util-link,
    .followup-bell-trigger {
        display: inline-flex;
        align-items: center;
        gap: 7px;
        padding: 6px 10px;
        border-radius: 8px;
        font-size: 0.82rem;
        font-weight: 500;
        background: transparent;
        border: 1px solid transparent;
        color: #b8a29a;
        text-decoration: none;
        cursor: pointer;
        transition: color 0.16s ease, background 0.16s ease;
        white-space: nowrap;
        line-height: 1.3;
    }

    .lm-util-link:hover,
    .followup-bell-trigger:hover {
        color: #f8efe6;
        background: rgba(255, 255, 255, 0.04);
    }

    .followup-bell-trigger.has-pending {
        color: #e5d8d2;
    }

    .followup-bell-trigger.is-clear {
        color: #9c857d;
    }

    .followup-bell-badge {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 19px;
        height: 19px;
        padding: 0 6px;
        border-radius: 999px;
        font-size: 11px;
        font-weight: 600;
        font-variant-numeric: tabular-nums;
        line-height: 1;
    }

    .followup-bell-badge.has-pending {
        background: rgba(221, 162, 158, 0.14);
        color: #dda29e;
        border: 1px solid rgba(221, 162, 158, 0.24);
    }

    .followup-bell-badge.is-clear {
        background: rgba(255, 255, 255, 0.05);
        color: #84726b;
    }

    .lm-header-divider {
        display: inline-block;
        width: 1px;
        height: 18px;
        background: rgba(255, 255, 255, 0.1);
        margin: 0 4px;
        flex-shrink: 0;
    }

    /* ---- Minimalist Lost / Disqualified Reason Modal ---- */
    .lm-reason-dialog {
        width: min(440px, calc(100vw - 24px));
        max-width: min(440px, calc(100vw - 24px)) !important;
        margin-left: auto;
        margin-right: auto;
    }

    .lm-reason-dialog .modal-content {
        background: linear-gradient(180deg, rgba(34, 22, 27, 0.98) 0%, rgba(21, 14, 18, 0.99) 100%);
        border: 1px solid rgba(229, 184, 168, 0.16);
        border-radius: 16px;
        color: #f8efe6;
        box-shadow: 0 24px 60px rgba(0, 0, 0, 0.55);
    }

    .lm-reason-close {
        background: transparent;
        border: none;
        color: #9c857d;
        font-size: 1.25rem;
        line-height: 1;
        padding: 4px 6px;
        border-radius: 8px;
        cursor: pointer;
        flex-shrink: 0;
        transition: color 160ms cubic-bezier(0.22, 1, 0.36, 1), background-color 160ms cubic-bezier(0.22, 1, 0.36, 1);
    }

    .lm-reason-close:hover {
        color: #f8efe6;
        background: rgba(255, 255, 255, 0.06);
    }

    .lm-reason-header {
        padding: 20px 22px 14px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 12px;
    }

    .lm-reason-title {
        font-family: 'Playfair Display', Georgia, serif;
        font-size: 1.15rem;
        font-weight: 600;
        color: #f8efe6;
        margin: 0;
        line-height: 1.25;
    }

    .lm-reason-sub {
        font-size: 0.8125rem;
        color: #9c857d;
        margin: 4px 0 0;
    }

    .lm-reason-body {
        padding: 16px 22px 18px;
    }

    .lm-reason-list {
        display: flex;
        flex-direction: column;
        gap: 6px;
    }

    .lm-reason-option {
        display: flex;
        align-items: center;
        gap: 10px;
        width: 100%;
        text-align: left;
        padding: 10px 12px;
        border-radius: 10px;
        border: 1px solid rgba(255, 255, 255, 0.07);
        background: rgba(255, 255, 255, 0.02);
        color: #eadcd5;
        font-size: 0.84rem;
        font-weight: 500;
        cursor: pointer;
        transition: border-color 160ms cubic-bezier(0.22, 1, 0.36, 1),
                    background-color 160ms cubic-bezier(0.22, 1, 0.36, 1),
                    color 160ms cubic-bezier(0.22, 1, 0.36, 1);
    }

    .lm-reason-option:hover {
        border-color: rgba(229, 184, 168, 0.28);
        background: rgba(229, 184, 168, 0.06);
        color: #ffffff;
    }

    .lm-reason-option.is-selected {
        border-color: rgba(221, 162, 158, 0.55);
        background: rgba(221, 162, 158, 0.13);
        color: #f8efe6;
    }

    .lm-reason-dot {
        width: 15px;
        height: 15px;
        border-radius: 999px;
        border: 1.5px solid rgba(229, 184, 168, 0.4);
        flex-shrink: 0;
        position: relative;
        transition: border-color 160ms cubic-bezier(0.22, 1, 0.36, 1);
    }

    .lm-reason-option.is-selected .lm-reason-dot {
        border-color: #dda29e;
    }

    .lm-reason-option.is-selected .lm-reason-dot::after {
        content: '';
        position: absolute;
        inset: 3px;
        border-radius: 999px;
        background: #dda29e;
    }

    .lm-reason-note-wrap {
        margin-top: 12px;
    }

    .lm-reason-note-input {
        width: 100%;
        padding: 9px 12px;
        border-radius: 10px;
        border: 1px solid rgba(255, 255, 255, 0.12);
        background: rgba(15, 10, 13, 0.6);
        color: #f8efe6;
        font-size: 0.84rem;
    }

    .lm-reason-note-input:focus {
        outline: none;
        border-color: rgba(221, 162, 158, 0.55);
    }

    .lm-reason-error {
        font-size: 0.8rem;
        color: #fda4af;
        margin-top: 10px;
    }

    .lm-reason-footer {
        padding: 12px 22px 18px;
        border-top: 1px solid rgba(255, 255, 255, 0.06);
        display: flex;
        justify-content: flex-end;
        align-items: center;
        gap: 10px;
    }

    .lm-reason-cancel {
        padding: 8px 14px;
        border-radius: 9px;
        border: 1px solid rgba(255, 255, 255, 0.1);
        background: transparent;
        color: #b8a29a;
        font-size: 0.82rem;
        font-weight: 500;
        cursor: pointer;
        transition: color 160ms cubic-bezier(0.22, 1, 0.36, 1), border-color 160ms cubic-bezier(0.22, 1, 0.36, 1);
    }

    .lm-reason-cancel:hover {
        color: #f8efe6;
        border-color: rgba(255, 255, 255, 0.22);
    }

    .lm-reason-submit {
        padding: 8px 16px;
        border-radius: 9px;
        border: 1px solid rgba(221, 162, 158, 0.45);
        background: rgba(221, 162, 158, 0.18);
        color: #f8efe6;
        font-size: 0.82rem;
        font-weight: 600;
        cursor: pointer;
        transition: background-color 160ms cubic-bezier(0.22, 1, 0.36, 1), border-color 160ms cubic-bezier(0.22, 1, 0.36, 1);
    }

    .lm-reason-submit:hover:not(:disabled) {
        background: rgba(221, 162, 158, 0.28);
        border-color: rgba(221, 162, 158, 0.7);
    }

    .lm-reason-submit:disabled {
        opacity: 0.45;
        cursor: not-allowed;
    }

    .lead-reason-line {
        font-size: 11.5px;
        color: #cfa9a2;
        margin-top: 3px;
        line-height: 1.35;
        max-width: 220px;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    @media (prefers-reduced-motion: reduce) {
        .lm-reason-option,
        .lm-reason-dot,
        .lm-reason-cancel,
        .lm-reason-submit {
            transition: none !important;
        }
    }

    .lm-btn-outline {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 5px;
        height: 36px;
        padding: 0 13px;
        border-radius: 9px;
        border: 1px solid rgba(255, 255, 255, 0.11);
        background: rgba(255, 255, 255, 0.02);
        color: #e5d8d2 !important;
        font-size: 0.81rem;
        font-weight: 500;
        text-decoration: none;
        cursor: pointer;
        transition: background 0.16s ease, border-color 0.16s ease, color 0.16s ease;
        white-space: nowrap;
    }

    .lm-btn-outline:hover,
    .lm-btn-outline:focus {
        background: rgba(255, 255, 255, 0.06);
        border-color: rgba(221, 162, 158, 0.36);
        color: #ffffff !important;
    }

    .lm-btn-primary {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 5px;
        height: 36px;
        padding: 0 15px;
        border-radius: 9px;
        border: 1px solid rgba(221, 162, 158, 0.45);
        background: #dda29e;
        color: #160f13 !important;
        font-size: 0.81rem;
        font-weight: 600;
        text-decoration: none;
        cursor: pointer;
        transition: filter 0.15s ease, transform 0.14s ease;
        white-space: nowrap;
    }

    .lm-btn-primary:hover,
    .lm-btn-primary:focus {
        filter: brightness(1.06);
        color: #160f13 !important;
    }

    /* ---- Unified Minimalist Navigation & Filter Bar ---- */
    .lm-nav-bar {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: 14px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.08);
        padding-bottom: 12px;
        margin-bottom: 20px;
    }

    .lm-tabs {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 4px;
    }

    .lm-tab {
        position: relative;
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 6px 12px;
        border-radius: 8px;
        font-size: 0.82rem;
        font-weight: 500;
        color: #9c857d;
        text-decoration: none;
        transition: color 0.15s ease, background 0.15s ease;
        white-space: nowrap;
    }

    .lm-tab:hover {
        color: #f8efe6;
        background: rgba(255, 255, 255, 0.035);
    }

    .lm-tab.is-active {
        color: #ffffff;
        background: rgba(255, 255, 255, 0.055);
    }

    .lm-tab.is-active::after {
        content: '';
        position: absolute;
        left: 10px;
        right: 10px;
        bottom: -13px;
        height: 2px;
        border-radius: 2px;
        background: #dda29e;
    }

    .lm-tab-count {
        font-size: 0.74rem;
        font-weight: 600;
        font-variant-numeric: tabular-nums;
        color: rgba(255, 255, 255, 0.42);
    }

    .lm-tab.is-active .lm-tab-count {
        color: rgba(255, 255, 255, 0.72);
    }

    .lm-tab-count.is-overdue-alert {
        color: #e5989b;
    }

    .lm-controls {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
    }

    .lm-date-wrap {
        display: inline-flex;
        align-items: center;
        gap: 8px;
    }

    .lm-date-label {
        font-size: 0.75rem;
        color: rgba(255, 255, 255, 0.45);
        white-space: nowrap;
        margin: 0;
    }

    .lm-date-input {
        height: 33px !important;
        padding: 0 10px !important;
        border-radius: 8px !important;
        font-size: 0.78rem !important;
        font-variant-numeric: tabular-nums;
        background: rgba(255, 255, 255, 0.025) !important;
        border: 1px solid rgba(255, 255, 255, 0.08) !important;
        color: #e5d8d2 !important;
        width: auto !important;
    }

    .lm-date-input:focus {
        border-color: rgba(221, 162, 158, 0.45) !important;
        box-shadow: none !important;
    }

    .lm-text-clear {
        font-size: 0.78rem;
        font-weight: 500;
        color: #9c857d;
        text-decoration: none;
        padding: 4px 6px;
        border-radius: 6px;
        transition: color 0.15s ease;
        white-space: nowrap;
    }

    .lm-text-clear:hover {
        color: #dda29e;
    }

    .lm-filter-btn {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        height: 33px;
        padding: 0 11px;
        border-radius: 8px;
        border: 1px solid rgba(255, 255, 255, 0.08);
        background: rgba(255, 255, 255, 0.025);
        color: #c8b8b0;
        font-size: 0.78rem;
        font-weight: 500;
        cursor: pointer;
        transition: color 0.15s ease, border-color 0.15s ease, background 0.15s ease;
        white-space: nowrap;
    }

    .lm-filter-btn:hover {
        color: #ffffff;
        border-color: rgba(255, 255, 255, 0.18);
        background: rgba(255, 255, 255, 0.05);
    }

    .lm-filter-dot {
        width: 6px;
        height: 6px;
        border-radius: 50%;
        background: #dda29e;
        flex-shrink: 0;
    }

    .lm-filter-panel {
        margin-top: -6px;
        margin-bottom: 20px;
        padding: 18px 20px;
        border-radius: 14px;
        border: 1px solid rgba(255, 255, 255, 0.06);
        background: rgba(255, 255, 255, 0.02);
    }

    /* ---- Calm, Spacious Table Card ---- */
    .lm-table-card {
        border-radius: 16px;
        border: 1px solid rgba(255, 255, 255, 0.06);
        background: rgba(255, 255, 255, 0.02);
        overflow: hidden;
    }

    .lm-table-card-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 10px;
        padding: 18px 22px 14px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
    }

    .lm-table-title {
        font-size: 0.92rem;
        font-weight: 600;
        color: #f8efe6;
        letter-spacing: -0.005em;
        margin: 0;
    }

    .lm-table-meta {
        font-size: 0.78rem;
        color: rgba(255, 255, 255, 0.42);
        font-variant-numeric: tabular-nums;
    }

    .lm-empty-state {
        padding: 56px 24px !important;
        text-align: center;
        border-bottom: 0 !important;
    }

    .lm-empty-title {
        font-size: 0.9rem;
        font-weight: 500;
        color: rgba(255, 255, 255, 0.65);
        margin: 0 0 4px;
    }

    .lm-empty-sub {
        font-size: 0.78rem;
        color: rgba(255, 255, 255, 0.38);
        margin: 0;
    }

    .followup-bell-dropdown {
        position: absolute;
        top: calc(100% + 8px);
        right: 0;
        width: 356px;
        max-width: calc(100vw - 24px);
        background: linear-gradient(180deg, rgba(34, 22, 27, 0.98) 0%, rgba(21, 14, 18, 0.99) 100%);
        border: 1px solid rgba(229, 184, 168, 0.18);
        border-radius: 16px;
        box-shadow: 0 18px 42px rgba(0, 0, 0, 0.46);
        z-index: 1060;
        overflow: hidden;
    }

    .followup-bell-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        padding: 12px 15px 10px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
    }

    .followup-bell-title {
        font-size: 13px;
        font-weight: 700;
        color: #f8efe6;
        letter-spacing: 0.01em;
    }

    .followup-bell-summary {
        font-size: 11px;
        font-weight: 600;
        color: #d4a373;
        white-space: nowrap;
    }

    .followup-bell-list {
        max-height: 290px;
        overflow-y: auto;
    }

    .followup-bell-row {
        display: flex;
        flex-direction: column;
        align-items: flex-start;
        gap: 3px;
        width: 100%;
        padding: 10px 15px;
        background: transparent;
        border: 0;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        text-align: left;
        cursor: pointer;
        transition: background 0.15s ease;
    }

    .followup-bell-row:last-child {
        border-bottom: 0;
    }

    .followup-bell-row:hover {
        background: rgba(229, 184, 168, 0.07);
    }

    .followup-row-name {
        font-size: 12.5px;
        font-weight: 700;
        color: #f8efe6;
        max-width: 215px;
    }

    .followup-row-status {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        font-size: 11px;
        font-weight: 600;
        white-space: nowrap;
        flex-shrink: 0;
    }

    .followup-status-dot {
        width: 7px;
        height: 7px;
        border-radius: 50%;
        flex-shrink: 0;
    }

    .followup-row-status.is-due-today {
        color: #fcd34d;
    }

    .followup-row-status.is-due-today .followup-status-dot {
        background: #f59e0b;
        box-shadow: 0 0 6px rgba(245, 158, 11, 0.45);
    }

    .followup-row-status.is-overdue {
        color: #fda4af;
    }

    .followup-row-status.is-overdue .followup-status-dot {
        background: #fb7185;
        box-shadow: 0 0 6px rgba(251, 113, 133, 0.45);
    }

    .followup-row-meta {
        font-size: 11.5px;
        color: #b8a29a;
        max-width: 100%;
    }

    .followup-row-phone {
        color: #e5b8a8;
        font-weight: 600;
    }

    .followup-row-sep {
        margin: 0 4px;
        opacity: 0.5;
    }

    .followup-bell-empty {
        padding: 20px 15px;
        text-align: center;
        font-size: 12px;
        color: #b8a29a;
    }

    .followup-bell-footer {
        padding: 9px 14px;
        border-top: 1px solid rgba(255, 255, 255, 0.06);
        background: rgba(21, 14, 18, 0.95);
    }

    .followup-bell-footer-btn {
        display: flex;
        align-items: center;
        justify-content: space-between;
        width: 100%;
        padding: 6px 10px;
        border-radius: 8px;
        font-size: 12px;
        font-weight: 600;
        color: #e5b8a8;
        text-decoration: none;
        transition: background 0.15s ease, color 0.15s ease;
    }

    .followup-bell-footer-btn:hover {
        background: rgba(229, 184, 168, 0.1);
        color: #f8efe6;
    }

    .lead-clear-filter-pill {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 4px 11px;
        border-radius: 999px;
        font-size: 11.5px;
        font-weight: 600;
        color: #e5b8a8;
        background: rgba(229, 184, 168, 0.1);
        border: 1px solid rgba(229, 184, 168, 0.3);
        text-decoration: none;
        transition: all 0.15s ease;
        white-space: nowrap;
    }

    .lead-clear-filter-pill:hover {
        background: rgba(229, 184, 168, 0.18);
        color: #f8efe6;
    }

    .lead-row-highlight {
        background: rgba(229, 184, 168, 0.14) !important;
        transition: background 0.4s ease;
    }

    @media print {
        #pendingFollowupsBellWrap,
        #leadQuickFilterBar {
            display: none !important;
        }
    }

    .lead-badge {
        display: inline-flex;
        align-items: center;
        padding: 2px 7px;
        border-radius: 999px;
        font-size: 11px;
        font-weight: 600;
        white-space: nowrap;
        line-height: 1.3;
    }

    .lead-badge.cat-follow_up { background: rgba(142,168,138,.15); color: #8ea88a; }
    .lead-badge.cat-inquiry { background: rgba(138,166,171,.15); color: #8aa6ab; }
    .lead-badge.cat-no_show { background: rgba(201,166,107,.15); color: #c9a66b; }
    .lead-badge.cat-cancel { background: rgba(168,82,74,.15); color: #a8524a; }
    .lead-badge.cat-combos_packages { background: rgba(201,166,107,.20); color: #f3d9a4; border: 1px solid rgba(201,166,107,.35); }
    .lead-badge.cat-more { background: rgba(201,166,107,.18); color: #f3d9a4; padding: 2px 6px; }
    .lead-badge.source-ads { background: rgba(217,143,131,.20); color: #f4c4bc; border: 1px solid rgba(217,143,131,.42); text-decoration: none; gap: 3px; }
    .lead-badge.source-ads:hover { background: rgba(217,143,131,.30); color: #fff; }
    .lead-badge.source-organic { background: rgba(110,231,183,.12); color: #a7f3d0; border: 1px solid rgba(110,231,183,.30); gap: 3px; }

    .leads-compact-table {
        width: 100% !important;
        table-layout: auto !important;
        margin-bottom: 0;
        border-collapse: collapse;
    }

    .leads-compact-table thead th {
        white-space: nowrap !important;
        vertical-align: middle !important;
        padding: 12px 14px !important;
        font-size: 11px !important;
        font-weight: 600 !important;
        text-transform: uppercase !important;
        letter-spacing: 0.06em !important;
        color: rgba(255, 255, 255, 0.45) !important;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06) !important;
        background: transparent !important;
    }

    .leads-compact-table thead th:first-child,
    .leads-compact-table tbody td:first-child {
        padding-left: 22px !important;
    }

    .leads-compact-table thead th:last-child,
    .leads-compact-table tbody td:last-child {
        padding-right: 22px !important;
    }

    .leads-compact-table tbody td {
        white-space: nowrap !important;
        vertical-align: middle !important;
        padding: 15px 14px !important;
        font-size: 13px !important;
        border-bottom: 1px solid rgba(255, 255, 255, 0.05) !important;
        background: transparent !important;
    }

    .leads-compact-table tbody:last-child tr:last-child td {
        border-bottom: 0 !important;
    }

    .leads-compact-table tbody tr {
        transition: background 0.14s ease;
    }

    .leads-compact-table tbody tr:hover td {
        background: rgba(255, 255, 255, 0.024) !important;
    }

    .lead-contact-phone {
        font-weight: 600;
        font-size: 13px;
        font-variant-numeric: tabular-nums;
        color: #f8efe6;
        line-height: 1.3;
        white-space: nowrap;
    }

    .lead-client-link {
        display: block;
        max-width: 135px;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
        font-size: 11px;
        color: rgba(255, 255, 255, 0.6);
        text-decoration: none;
        margin-top: 2px;
        line-height: 1.2;
    }

    .lead-client-link:hover {
        color: #8ea88a;
    }

    .lead-remarks-truncate {
        max-width: 180px;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
        font-size: 11px;
        color: rgba(255, 255, 255, 0.5);
        margin-top: 3px;
        line-height: 1.25;
    }

    .lead-service-tag {
        display: inline-flex;
        align-items: center;
        background: rgba(255, 255, 255, 0.05);
        border: 1px solid rgba(255, 255, 255, 0.10);
        border-radius: 4px;
        padding: 2px 6px;
        font-size: 11px;
        font-weight: 500;
        color: #e2d5cf;
        white-space: nowrap;
        line-height: 1.3;
    }

    .lead-service-more {
        background: rgba(201, 166, 107, 0.14);
        border-color: rgba(201, 166, 107, 0.32);
        color: #f3d9a4;
        font-weight: 600;
    }

    .lead-service-general {
        background: rgba(138, 166, 171, 0.16);
        border-color: rgba(138, 166, 171, 0.38);
        color: #c5e1e6;
        font-weight: 600;
    }

    .lead-retention-pill {
        display: inline-flex;
        align-items: center;
        gap: 3px;
        padding: 1px 6px;
        border-radius: 999px;
        font-size: 10.5px;
        font-weight: 600;
        line-height: 1.25;
        white-space: nowrap;
        margin-right: 4px;
    }

    .lead-retention-pill.pill-refill-due {
        background: rgba(217, 143, 131, 0.18);
        border: 1px solid rgba(231, 154, 145, 0.38);
        color: #f4c4bc;
    }

    .lead-retention-pill.pill-package-ending {
        background: rgba(138, 166, 171, 0.18);
        border: 1px solid rgba(138, 166, 171, 0.36);
        color: #b4d5db;
    }

    .lead-retention-pill.pill-missing-vip {
        background: rgba(201, 166, 107, 0.18);
        border: 1px solid rgba(201, 166, 107, 0.36);
        color: #f0d290;
    }

    .btn-ai-script {
        display: inline-flex !important;
        align-items: center !important;
        justify-content: center !important;
        gap: 4px !important;
        padding: 4px 9px !important;
        border-radius: 7px !important;
        font-size: 11.5px !important;
        font-weight: 600 !important;
        white-space: nowrap !important;
        width: auto !important;
        height: auto !important;
        line-height: 1.3 !important;
    }

    .btn-action-icon {
        display: inline-flex !important;
        align-items: center !important;
        justify-content: center !important;
        width: 28px !important;
        height: 28px !important;
        padding: 0 !important;
        border-radius: 7px !important;
        flex-shrink: 0 !important;
    }

    .ai-closer-badge {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 3px 10px;
        border-radius: 6px;
        background: rgba(201, 166, 107, 0.14);
        border: 1px solid rgba(201, 166, 107, 0.3);
        color: #f3d9a4;
        font-size: 11.5px;
        font-weight: 700;
        white-space: nowrap;
    }

    .ai-drawer-grid {
        display: grid;
        grid-template-columns: repeat(12, minmax(0, 1fr));
        gap: 12px;
        align-items: stretch;
    }

    .ai-drawer-left {
        grid-column: span 12 / span 12;
    }

    .ai-drawer-right {
        grid-column: span 12 / span 12;
    }

    @media (min-width: 992px) {
        .ai-drawer-left {
            grid-column: span 7 / span 7;
        }

        .ai-drawer-right {
            grid-column: span 5 / span 5;
        }
    }

    .ai-script-box {
        position: relative;
        min-height: 54px;
        padding: 10px 135px 10px 14px;
        border-radius: 8px;
        background: rgba(255, 255, 255, 0.04);
        border: 1px solid rgba(255, 255, 255, 0.1);
        border-left: 3px solid var(--bs-primary, #c98a7b) !important;
        font-size: 13.5px;
        line-height: 1.5;
        color: #f5ebe7;
        display: flex;
        align-items: center;
    }

    .ai-script-box[dir="rtl"] {
        padding: 10px 14px 10px 135px;
        border-left: 1px solid rgba(255, 255, 255, 0.1) !important;
        border-right: 3px solid var(--bs-primary, #c98a7b) !important;
    }

    .ai-copy-inside-btn {
        position: absolute;
        bottom: 8px;
        right: 8px;
        padding: 4px 10px !important;
        border-radius: 999px !important;
        font-size: 11.5px !important;
        font-weight: 600 !important;
        white-space: nowrap !important;
    }

    .ai-script-box[dir="rtl"] .ai-copy-inside-btn {
        right: auto;
        left: 8px;
    }

    .ai-icon-tool-btn {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        padding: 3px 9px;
        border-radius: 6px;
        font-size: 11.5px;
        font-weight: 600;
        border: 1px solid rgba(255, 255, 255, 0.14);
        background: rgba(255, 255, 255, 0.04);
        color: #cbb8b0;
        cursor: pointer;
        transition: all 0.18s ease;
        white-space: nowrap;
    }

    .ai-icon-tool-btn:hover:not(:disabled) {
        border-color: rgba(217, 143, 131, 0.5);
        color: #fff;
        background: rgba(217, 143, 131, 0.12);
    }

    .needful-done-select {
        border: 1px solid rgba(138,125,118,.28);
        border-radius: 999px;
        padding: 3px 22px 3px 8px;
        width: 155px;
        max-width: 155px;
        font-size: 11px;
        font-weight: 600;
        cursor: pointer;
        background-color: rgba(138,125,118,.18);
        color: #8a7d76;
        transition: all 0.2s ease;
        text-overflow: ellipsis;
    }

    .needful-done-select.needful-booked,
    .needful-done-badge.needful-booked {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        border-radius: 999px;
        padding: 3px 9px;
        font-size: 11px;
        font-weight: 600;
        background-color: rgba(74, 222, 128, .15);
        color: #4ade80;
        border: 1px solid rgba(74, 222, 128, .4);
        box-shadow: 0 0 12px rgba(74, 222, 128, .18);
        cursor: default;
        white-space: nowrap;
    }
    .needful-done-select.needful-yes {
        background-color: rgba(234, 179, 8, .16);
        color: #eab308;
        border-color: rgba(234, 179, 8, .35);
    }
    .needful-done-select.needful-no {
        background-color: rgba(168, 82, 74, .14);
        color: #a8524a;
        border-color: rgba(168, 82, 74, .3);
    }
    .needful-done-select.needful-disqualified {
        background-color: rgba(251, 113, 133, .14);
        color: #fda4af;
        border-color: rgba(251, 113, 133, .32);
    }

    .lead-client-link {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        font-size: 11.5px;
        color: #8ea88a;
        margin-top: 3px;
    }

    .ai-lang-toggle {
        display: inline-flex;
        align-items: center;
        background: rgba(36, 30, 28, 0.85);
        border: 1px solid rgba(201, 166, 107, 0.28);
        border-radius: 999px;
        padding: 2px;
        gap: 2px;
    }

    .ai-lang-btn {
        border: none;
        background: transparent;
        color: #b8a69e;
        font-size: 11.5px;
        font-weight: 600;
        padding: 3px 10px;
        border-radius: 999px;
        cursor: pointer;
        transition: all 0.18s ease;
        line-height: 1.3;
    }

    .ai-lang-btn:hover {
        color: #f2e6e2;
    }

    .ai-lang-btn.is-active {
        background: rgba(201, 166, 107, 0.22);
        color: #f3d9a4;
        box-shadow: 0 0 8px rgba(201, 166, 107, 0.18);
    }

    .ai-objection-chip {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 5px 12px;
        border-radius: 999px;
        font-size: 12px;
        font-weight: 600;
        border: 1px solid rgba(217, 143, 131, 0.22);
        background: rgba(36, 30, 28, 0.75);
        color: #d6c5be;
        cursor: pointer;
        transition: all 0.18s ease;
        white-space: nowrap;
    }

    .ai-objection-chip:hover:not(:disabled) {
        border-color: rgba(217, 143, 131, 0.55);
        background: rgba(217, 143, 131, 0.12);
        color: #fff;
        transform: translateY(-1px);
    }

    .ai-objection-chip.is-active {
        background: rgba(217, 143, 131, 0.22);
        border-color: #d98f83;
        color: #f7c7be;
        box-shadow: 0 0 12px rgba(217, 143, 131, 0.2);
    }

    .ai-objection-chip:disabled {
        opacity: 0.6;
        cursor: not-allowed;
    }

    .ai-reply-input {
        background: rgba(24, 19, 18, 0.78) !important;
        border: 1px solid rgba(201, 166, 107, 0.25) !important;
        color: #f2e6e2 !important;
        font-size: 12.5px !important;
    }

    .ai-reply-input::placeholder {
        color: #8f7e77 !important;
    }

    .ai-reply-input:focus {
        border-color: #d98f83 !important;
        box-shadow: 0 0 0 2px rgba(217, 143, 131, 0.15) !important;
    }

    .social-platform-pills {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 0.5rem;
    }

    @media (max-width: 576px) {
        .social-platform-pills {
            grid-template-columns: 1fr;
        }
    }

    .social-platform-pill {
        position: relative;
        margin: 0;
        cursor: pointer;
    }

    .social-platform-pill input[type="radio"] {
        position: absolute;
        opacity: 0;
        pointer-events: none;
    }

    .social-platform-pill span {
        display: flex;
        align-items: center;
        justify-content: center;
        padding: 0.55rem 0.75rem;
        border-radius: 10px;
        font-size: 13px;
        font-weight: 600;
        color: #cfc5bf;
        background: rgba(255, 255, 255, 0.03);
        border: 1px solid rgba(255, 255, 255, 0.1);
        transition: all 0.16s ease;
        text-align: center;
    }

    .social-platform-pill:hover span {
        border-color: rgba(217, 143, 131, 0.42);
        color: #f5ebe7;
    }

    .social-platform-pill input[type="radio"]:checked + span {
        background: rgba(110, 231, 183, 0.14);
        border-color: rgba(110, 231, 183, 0.55);
        color: #d1fae5;
    }

    .lead-kpi-pill {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        border-radius: 999px;
        padding: 2px 8px;
        font-size: 10.5px;
        font-weight: 600;
        letter-spacing: 0.01em;
        white-space: nowrap;
        line-height: 1.35;
    }

    .lead-kpi-pill.is-pending {
        background: rgba(252, 211, 77, 0.11);
        color: #fcd34d;
        border: 1px solid rgba(252, 211, 77, 0.26);
    }

    .lead-kpi-pill.is-qualified {
        background: rgba(110, 231, 183, 0.13);
        color: #86efac;
        border: 1px solid rgba(110, 231, 183, 0.34);
    }

    .lead-kpi-pill.is-disqualified {
        background: rgba(251, 113, 133, 0.11);
        color: #fda4af;
        border: 1px solid rgba(251, 113, 133, 0.28);
    }

    .ad-lead-saved-toast {
        position: fixed;
        right: 24px;
        bottom: 24px;
        z-index: 1085;
        max-width: 440px;
        width: calc(100vw - 32px);
        background: #241e1c;
        border: 1px solid rgba(142, 168, 138, 0.55);
        border-left: 4px solid #8ea88a;
        border-radius: 14px;
        padding: 14px 16px;
        box-shadow: 0 20px 50px rgba(0, 0, 0, 0.65);
        color: #f5ebe7;
    }

    .ad-lead-saved-toast-btn {
        background: rgba(217, 143, 131, 0.18);
        border: 1px solid rgba(217, 143, 131, 0.5);
        color: #f6cec7;
        font-size: 12px;
        font-weight: 600;
        padding: 5px 12px;
        border-radius: 999px;
        white-space: nowrap;
        transition: all 0.16s ease;
    }

    .ad-lead-saved-toast-btn:hover {
        background: rgba(217, 143, 131, 0.32);
        border-color: #d98f83;
        color: #fff;
    }

    /* ---- Admin-Only Bulk Select & Contextual Action Bar ---- */
    .leads-compact-table.has-bulk-select thead th {
        padding: 12px 7px !important;
    }

    .leads-compact-table.has-bulk-select tbody td {
        padding: 14px 7px !important;
    }

    .leads-compact-table.has-bulk-select thead th:first-child,
    .leads-compact-table.has-bulk-select tbody td:first-child {
        width: 34px !important;
        min-width: 34px !important;
        padding-left: 14px !important;
        padding-right: 4px !important;
        text-align: center !important;
    }

    .leads-compact-table.has-bulk-select thead th:last-child,
    .leads-compact-table.has-bulk-select tbody td:last-child {
        padding-right: 14px !important;
    }

    .leads-compact-table.has-bulk-select .needful-done-select {
        width: 130px !important;
        max-width: 130px !important;
    }

    .leads-compact-table.has-bulk-select .lead-remarks-truncate {
        max-width: 150px !important;
    }

    .leads-compact-table.has-bulk-select .lead-client-link {
        max-width: 118px !important;
    }

    .leads-compact-table tbody tr.is-bulk-selected td {
        background: rgba(221, 162, 158, 0.065) !important;
    }

    .lm-bulk-checkbox {
        appearance: none;
        -webkit-appearance: none;
        display: inline-grid;
        place-content: center;
        width: 16px;
        height: 16px;
        margin: 0;
        border-radius: 5px;
        border: 1px solid rgba(255, 255, 255, 0.24);
        background: rgba(255, 255, 255, 0.02);
        cursor: pointer;
        vertical-align: middle;
        transition: background-color 160ms cubic-bezier(0.22, 1, 0.36, 1),
            border-color 160ms cubic-bezier(0.22, 1, 0.36, 1);
    }

    .lm-bulk-checkbox:hover {
        border-color: #dda29e;
    }

    .lm-bulk-checkbox:focus-visible {
        outline: 2px solid rgba(221, 162, 158, 0.45);
        outline-offset: 2px;
    }

    .lm-bulk-checkbox:checked,
    .lm-bulk-checkbox:indeterminate {
        background-color: #dda29e;
        border-color: #dda29e;
    }

    .lm-bulk-checkbox:checked::after {
        content: '';
        width: 10px;
        height: 10px;
        background: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 12 12' fill='none' stroke='%23160f13' stroke-width='2.1' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='M2.2 6.3 4.8 8.9 9.8 3.2'/%3E%3C/svg%3E") center / contain no-repeat;
    }

    .lm-bulk-checkbox:indeterminate::after {
        content: '';
        width: 9px;
        height: 2px;
        border-radius: 999px;
        background-color: #160f13;
    }

    .lm-bulk-bar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 10px 16px;
        padding: 11px 22px;
        background: rgba(221, 162, 158, 0.06);
        border-bottom: 1px solid rgba(221, 162, 158, 0.16);
        opacity: 0;
        transform: translateY(-4px);
        transition: opacity 160ms cubic-bezier(0.22, 1, 0.36, 1),
            transform 160ms cubic-bezier(0.22, 1, 0.36, 1);
    }

    .lm-bulk-bar[hidden] {
        display: none !important;
    }

    .lm-bulk-bar.is-visible {
        opacity: 1;
        transform: translateY(0);
    }

    .lm-bulk-bar-left {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 10px 14px;
        font-size: 0.84rem;
        color: #f8efe6;
    }

    .lm-bulk-count {
        font-weight: 600;
        color: #f8efe6;
        font-variant-numeric: tabular-nums;
    }

    .lm-bulk-select-all-banner {
        font-size: 0.82rem;
        color: #b8a29a;
    }

    .lm-bulk-link-btn {
        background: transparent;
        border: 0;
        padding: 0;
        font-size: 0.82rem;
        font-weight: 500;
        color: #dda29e;
        cursor: pointer;
        text-decoration: none;
        transition: color 160ms cubic-bezier(0.22, 1, 0.36, 1);
    }

    .lm-bulk-link-btn:hover,
    .lm-bulk-link-btn:focus-visible {
        color: #f8efe6;
        text-decoration: underline;
        outline: none;
    }

    .lm-bulk-clear-btn {
        background: transparent;
        border: 0;
        padding: 0;
        font-size: 0.82rem;
        font-weight: 500;
        color: #a69189;
        cursor: pointer;
        transition: color 160ms cubic-bezier(0.22, 1, 0.36, 1);
    }

    .lm-bulk-clear-btn:hover,
    .lm-bulk-clear-btn:focus-visible {
        color: #f8efe6;
        outline: none;
    }

    .lm-bulk-delete-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
        height: 33px;
        padding: 0 14px;
        border-radius: 8px;
        border: 1px solid rgba(240, 140, 140, 0.36);
        background: rgba(240, 140, 140, 0.12);
        color: #f5b3b3;
        font-size: 0.82rem;
        font-weight: 600;
        cursor: pointer;
        white-space: nowrap;
        transition: background-color 160ms cubic-bezier(0.22, 1, 0.36, 1),
            border-color 160ms cubic-bezier(0.22, 1, 0.36, 1),
            color 160ms cubic-bezier(0.22, 1, 0.36, 1);
    }

    .lm-bulk-delete-btn:hover,
    .lm-bulk-delete-btn:focus-visible {
        background: rgba(240, 140, 140, 0.22);
        border-color: rgba(240, 140, 140, 0.58);
        color: #ffffff;
        outline: none;
    }

    .lm-bulk-modal .modal-content {
        background: #1b1416;
        border: 1px solid rgba(229, 184, 168, 0.16);
        border-radius: 16px;
        color: #f8efe6;
        box-shadow: 0 24px 60px rgba(0, 0, 0, 0.58);
    }

    .lm-bulk-modal .modal-header {
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        padding: 18px 22px 14px;
    }

    .lm-bulk-modal .modal-title {
        font-family: 'Poppins', sans-serif !important;
        font-size: 1rem !important;
        font-weight: 600 !important;
        color: #f8efe6 !important;
        letter-spacing: -0.005em;
    }

    .lm-bulk-modal .modal-body {
        padding: 16px 22px 18px;
        font-size: 0.875rem;
        color: #b8a29a;
        line-height: 1.55;
    }

    .lm-bulk-modal .modal-footer {
        border-top: 1px solid rgba(255, 255, 255, 0.06);
        padding: 14px 22px 18px;
        gap: 10px;
    }

    .lm-bulk-confirm-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
        height: 36px;
        padding: 0 16px;
        border-radius: 9px;
        border: 1px solid rgba(240, 140, 140, 0.52);
        background: #b94a48;
        color: #ffffff;
        font-size: 0.84rem;
        font-weight: 600;
        cursor: pointer;
        transition: background-color 160ms cubic-bezier(0.22, 1, 0.36, 1), opacity 160ms cubic-bezier(0.22, 1, 0.36, 1);
    }

    .lm-bulk-confirm-btn:hover:not(:disabled) {
        background: #cc5452;
    }

    .lm-bulk-confirm-btn:disabled {
        opacity: 0.65;
        cursor: not-allowed;
    }

    @media (prefers-reduced-motion: reduce) {
        .lm-bulk-checkbox,
        .lm-bulk-bar,
        .lm-bulk-link-btn,
        .lm-bulk-clear-btn,
        .lm-bulk-delete-btn,
        .lm-bulk-confirm-btn {
            transition-duration: 0.01ms !important;
        }
    }

    /* ---- Phase 2: Mobile-Only Lead Card View & Responsive Filters (< 1024px / < 768px) ---- */
    .lm-mobile-cards {
        display: none;
    }

    @media (max-width: 1023.98px) {
        .lm-page {
            max-width: 100%;
            min-width: 0;
        }

        .lm-nav-bar {
            width: 100%;
            max-width: 100%;
            min-width: 0;
            flex-direction: column;
            align-items: stretch;
            gap: 10px;
            padding-bottom: 10px;
            margin-bottom: 14px;
        }

        .lm-tabs {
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
            padding: 2px 1rem 4px 0;
        }

        .lm-tabs::-webkit-scrollbar {
            display: none;
        }

        .lm-tab {
            flex: 0 0 auto !important;
            white-space: nowrap !important;
            min-height: 38px;
            padding: 6px 12px;
        }

        .lm-tab.is-active::after {
            display: none;
        }

        .lm-tab.is-active {
            border: 1px solid rgba(221, 162, 158, 0.38);
            background: rgba(221, 162, 158, 0.14);
        }
    }

    @media (max-width: 767.98px) {
        .lm-page {
            padding: 0 0 24px;
        }

        .lm-header {
            flex-direction: column;
            align-items: stretch;
            gap: 10px;
            margin-bottom: 14px;
        }

        .lm-title {
            font-size: 1.42rem;
        }

        .lm-header-actions {
            width: 100%;
            gap: 8px;
        }

        .lm-header-divider {
            display: none !important;
        }

        .lm-util-link,
        .followup-bell-trigger {
            min-height: 40px;
            padding: 6px 11px;
            border-color: rgba(255, 255, 255, 0.08);
            background: rgba(255, 255, 255, 0.025);
        }

        .lm-btn-outline,
        .lm-btn-primary {
            min-height: 42px;
            height: auto;
            padding: 8px 13px;
            flex: 1 1 calc(50% - 4px);
        }

        .lm-btn-primary {
            flex: 1 1 100%;
        }

        .lm-nav-bar {
            width: 100%;
            max-width: 100%;
            min-width: 0;
            flex-direction: column;
            align-items: stretch;
            gap: 10px;
            padding-bottom: 10px;
            margin-bottom: 14px;
        }

        .lm-tabs {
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
            padding: 2px 1rem 4px 0;
        }

        .lm-tabs::-webkit-scrollbar {
            display: none;
        }

        .lm-tab {
            flex: 0 0 auto !important;
            white-space: nowrap !important;
            min-height: 38px;
            padding: 6px 12px;
        }

        .lm-tab.is-active::after {
            display: none;
        }

        .lm-tab.is-active {
            border: 1px solid rgba(221, 162, 158, 0.38);
            background: rgba(221, 162, 158, 0.14);
        }

        .lm-controls {
            width: 100%;
            gap: 8px;
        }

        .lm-date-wrap {
            flex: 1 1 100%;
            justify-content: space-between;
            width: 100%;
        }

        .lm-date-input {
            flex: 1 1 auto !important;
            min-height: 42px !important;
            height: 42px !important;
            font-size: 16px !important;
        }

        .lm-filter-btn {
            min-height: 42px;
            height: 42px;
            padding: 0 14px;
            flex: 1 1 auto;
            justify-content: center;
        }

        .lm-filter-panel {
            padding: 14px;
        }

        .lm-table-card-header {
            padding: 14px 14px 12px;
        }

        .lm-desktop-table-wrap {
            display: none !important;
        }

        .lm-mobile-cards {
            display: flex;
            flex-direction: column;
            gap: 10px;
            padding: 12px;
        }

        .lm-mcard {
            background: linear-gradient(180deg, rgba(34, 22, 27, 0.9) 0%, rgba(21, 14, 18, 0.95) 100%);
            border: 1px solid rgba(229, 184, 168, 0.14);
            border-radius: 14px;
            padding: 13px 14px;
            display: flex;
            flex-direction: column;
            gap: 9px;
        }

        .lm-mcard-top {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 8px;
        }

        .lm-mcard-ident {
            min-width: 0;
            flex: 1 1 auto;
        }

        .lm-mcard-name {
            font-size: 0.93rem;
            font-weight: 600;
            color: #f8efe6;
            line-height: 1.25;
            word-break: break-word;
        }

        .lm-mcard-phone {
            font-size: 0.8rem;
            color: #e5b8a8;
            font-variant-numeric: tabular-nums;
            margin-top: 2px;
        }

        .lm-mcard-date {
            font-size: 0.72rem;
            color: #9c857d;
            white-space: nowrap;
            flex-shrink: 0;
        }

        .lm-mcard-badges {
            display: flex;
            flex-wrap: wrap;
            gap: 5px;
        }

        .lm-mcard-meta {
            display: flex;
            flex-wrap: wrap;
            gap: 6px 12px;
            font-size: 0.76rem;
            color: #b8a29a;
        }

        .lm-mcard-meta strong {
            color: #f2e6e2;
            font-weight: 500;
        }

        .lm-mcard-notes {
            font-size: 0.78rem;
            color: #cbb8b0;
            line-height: 1.45;
            word-break: break-word;
        }

        .lm-mcard-footer {
            display: flex;
            flex-direction: column;
            gap: 8px;
            padding-top: 9px;
            border-top: 1px solid rgba(255, 255, 255, 0.06);
        }

        .lm-mcard-status-row .needful-done-select {
            width: 100% !important;
            max-width: 100% !important;
            min-height: 40px;
            font-size: 15px !important;
            padding: 6px 12px;
        }

        .lm-mcard-actions {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 6px;
        }

        .lm-mcard-action-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 5px;
            flex: 1 1 auto;
            min-height: 40px;
            padding: 6px 10px;
            border-radius: 9px;
            font-size: 0.78rem;
            font-weight: 600;
            text-decoration: none;
            border: 1px solid rgba(255, 255, 255, 0.12);
            background: rgba(255, 255, 255, 0.03);
            color: #f2e6e2 !important;
            cursor: pointer;
        }

        .lm-mcard-action-btn.is-wa {
            border-color: rgba(110, 231, 183, 0.34);
            background: rgba(16, 185, 129, 0.11);
            color: #86efac !important;
        }

        .lm-mcard-action-btn.is-call {
            border-color: rgba(221, 162, 158, 0.32);
            background: rgba(221, 162, 158, 0.10);
            color: #f4ccc8 !important;
        }

        .lm-mcard-action-btn.is-danger {
            flex: 0 0 42px;
            border-color: rgba(244, 63, 94, 0.32);
            background: rgba(244, 63, 94, 0.10);
            color: #fda4af !important;
        }
    }
</style>
@section('content')
@php
    $isOrganicEditor = !empty($isOrganicEditor);
    $canBulkDeleteLeads = (bool) (auth()->user()?->isAdmin() && !$isOrganicEditor);
    $leadsTableColspan = $canBulkDeleteLeads ? 9 : 8;
    $visibleLeadsCount = $leads->count();
    $totalFilteredLeadsCount = (int) ($totalFilteredCount ?? $visibleLeadsCount);
    $hasPanelFilters = request()->hasAny(['category', 'service_interest', 'phone_number', 'start_date', 'end_date', 'agent_id']);
    $hasNonDefaultDate = !empty($activeFollowupDate) && $activeFollowupDate !== ($todayDateStr ?? '');
    $hasClearableFilter = $hasNonDefaultDate || $hasPanelFilters || !empty($alertFilter) || request()->filled('source');
    $clearDateUrl = route('leads.index', array_filter([
        'tab' => empty($alertFilter) ? (($activeTab ?? null) === 'social_leads' ? 'social_leads' : 'all') : null,
        'alert_filter' => $alertFilter ?: null,
    ]));
@endphp

<div class="lm-page">
    @if ($isOrganicEditor)
        {{-- Scoped Social Leads Header (Social Media Editor) --}}
        <header class="lm-header">
            <div>
                <h1 class="lm-title">Social Leads</h1>
                <p class="lm-subtitle">Log Instagram, TikTok, and Facebook DM handoffs straight into the WhatsApp team&rsquo;s daily queue.</p>
            </div>
            <div class="lm-header-actions">
                <a href="{{ route('kpi.social-media.inbound-queries') }}" class="lm-util-link">
                    Inbound Queries &rarr;
                </a>
                <span class="lm-header-divider" aria-hidden="true"></span>
                <button type="button"
                    id="openAddSocialLeadBtn"
                    class="lm-btn-primary"
                    data-bs-toggle="modal"
                    data-bs-target="#addSocialLeadModal">
                    <i class="bx bx-plus"></i> Add Social Lead
                </button>
            </div>
        </header>

        <div class="lm-nav-bar">
            <nav class="lm-tabs" aria-label="Social Leads Views">
                @php $activeSrc = (string) request('source', ''); @endphp
                <a href="{{ route('leads.index', ['tab' => 'social_leads']) }}"
                    id="socialLeadsPill"
                    class="lm-tab {{ ($activeSrc === '' && ($alertFilter ?? null) !== 'booked') ? 'is-active' : '' }}">
                    <span>Social Leads</span>
                    <span class="lm-tab-count" id="socialLeadsPillCount">{{ $socialLeadsCount ?? 0 }}</span>
                </a>
                @foreach (\App\Models\Lead::ORGANIC_SOCIAL_SOURCES as $srcKey => $srcLabel)
                    <a href="{{ route('leads.index', ['tab' => 'social_leads', 'source' => $srcKey]) }}"
                        class="lm-tab {{ $activeSrc === $srcKey ? 'is-active' : '' }}">
                        <span>{{ $srcLabel }}</span>
                    </a>
                @endforeach
                <a href="{{ route('leads.index', ['alert_filter' => 'booked']) }}"
                    class="lm-tab {{ ($alertFilter ?? null) === 'booked' ? 'is-active' : '' }}">
                    <span>Booked</span>
                    <span class="lm-tab-count">{{ $bookedCount ?? 0 }}</span>
                </a>
            </nav>
        </div>
    @else
        {{-- Clean Single-Row Minimalist Header --}}
        <header class="lm-header">
            <div>
                <h1 class="lm-title">Lead Management</h1>
            </div>
            <div class="lm-header-actions">
                <div class="position-relative" id="pendingFollowupsBellWrap"
                    data-pending-ids='@json(collect($pendingFollowupItems ?? [])->pluck("id")->values())'
                    x-data="{ followupOpen: false }"
                    @click.outside="followupOpen = false"
                    @keydown.escape.window="followupOpen = false">
                    <button type="button"
                        id="pendingFollowupsBellBtn"
                        class="followup-bell-trigger {{ ($pendingFollowupsCount ?? 0) > 0 ? 'has-pending' : 'is-clear' }}"
                        @click="followupOpen = !followupOpen"
                        :aria-expanded="followupOpen ? 'true' : 'false'"
                        aria-haspopup="true">
                        <span>Follow-ups</span>
                        <span id="pendingFollowupsBellCount"
                            class="followup-bell-badge {{ ($pendingFollowupsCount ?? 0) > 0 ? 'has-pending' : 'is-clear' }}">{{ $pendingFollowupsCount ?? 0 }}</span>
                    </button>

                    <div id="pendingFollowupsDropdown"
                        class="followup-bell-dropdown"
                        x-show="followupOpen"
                        x-transition.opacity.duration.150ms
                        x-cloak
                        style="display: none;">
                        <div class="followup-bell-header">
                            <span class="followup-bell-title">Pending Follow-ups</span>
                            <span class="followup-bell-summary" id="pendingFollowupsSummaryTag">
                                {{ $pendingDueTodayCount ?? 0 }} due today &middot; {{ $pendingOverdueCount ?? 0 }} overdue
                            </span>
                        </div>

                        <div class="followup-bell-list">
                            @forelse ($pendingFollowupItems ?? [] as $fItem)
                                <button type="button"
                                    class="followup-bell-row"
                                    data-lead-id="{{ $fItem['id'] }}"
                                    @click="followupOpen = false; window.openPendingFollowupLead({{ $fItem['id'] }})">
                                    <div class="d-flex align-items-center justify-content-between gap-2 w-100">
                                        <span class="followup-row-name text-truncate">{{ $fItem['customer_name'] }}</span>
                                        <span class="followup-row-status {{ $fItem['urgency'] === 'overdue' ? 'is-overdue' : 'is-due-today' }}">
                                            <span class="followup-status-dot"></span>
                                            <span>{{ $fItem['urgency_label'] }}</span>
                                        </span>
                                    </div>
                                    <div class="followup-row-meta text-truncate">
                                        <span class="followup-row-phone">{{ $fItem['phone'] }}</span>
                                        <span class="followup-row-sep">&middot;</span>
                                        <span>{{ $fItem['service_interest'] }}</span>
                                    </div>
                                </button>
                            @empty
                                <div class="followup-bell-empty">
                                    All caught up &mdash; 0 pending follow-ups right now.
                                </div>
                            @endforelse
                        </div>

                        <div class="followup-bell-footer">
                            <a href="{{ route('leads.index', ['alert_filter' => 'pending_followups']) }}"
                                id="filterPendingFollowupsBtn"
                                class="followup-bell-footer-btn">
                                <span>Filter Table to Pending Follow-ups</span>
                                <span aria-hidden="true">&rarr;</span>
                            </a>
                        </div>
                    </div>
                </div>

                <a href="{{ route('leads.analytics') }}" class="lm-util-link">
                    Analytics
                </a>

                @moduleEdit('leads')
                    <span class="lm-header-divider" aria-hidden="true"></span>
                    <button type="button"
                        id="openAddSocialLeadBtn"
                        class="lm-btn-outline"
                        data-bs-toggle="modal"
                        data-bs-target="#addSocialLeadModal"
                        aria-label="Add Social Lead">
                        <i class="bx bx-plus"></i> Social Lead
                    </button>
                    <button type="button"
                        id="openAddAdLeadShortcutBtn"
                        class="lm-btn-outline"
                        data-bs-toggle="modal"
                        data-bs-target="#adLeadEntryModal"
                        onclick="resetAdLeadEntryForm()"
                        aria-label="Add Ad Lead">
                        <i class="bx bx-plus"></i> Ad Lead
                    </button>
                    <button type="button"
                        class="lm-btn-primary"
                        data-bs-toggle="modal"
                        data-bs-target="#addLeadModal">
                        <i class="bx bx-plus"></i> Add Lead
                    </button>
                @endmoduleEdit
            </div>
        </header>

        {{-- One Unified Minimalist Navigation & Filter Bar --}}
        <div class="lm-nav-bar">
            <nav class="lm-tabs" id="leadQuickFilterBar"
                aria-label="Lead Queues"
                data-overdue-ids='@json($overdueLeads->pluck("id")->values())'
                data-unscheduled-ids='@json($unscheduledLeads->pluck("id")->values())'>
                <a href="{{ route('leads.index', ['tab' => 'due_today']) }}"
                    class="lm-tab {{ ($activeTab ?? null) === 'due_today' ? 'is-active' : '' }}"
                    id="dueTodayLeadsPill">
                    <span>Due Today</span>
                    <span class="lm-tab-count" id="dueTodayLeadsPillCount">{{ $dueTodayCount ?? 0 }}</span>
                </a>
                <a href="{{ route('leads.index', ['tab' => 'all']) }}"
                    class="lm-tab {{ ($activeTab ?? null) === 'all' ? 'is-active' : '' }}"
                    id="allLeadsPill">
                    <span>All Leads</span>
                </a>
                <a href="{{ route('leads.index', ['tab' => 'social_leads']) }}"
                    class="lm-tab {{ ($activeTab ?? null) === 'social_leads' ? 'is-active' : '' }}"
                    id="socialLeadsPill">
                    <span>Social Leads</span>
                    <span class="lm-tab-count" id="socialLeadsPillCount">{{ $socialLeadsCount ?? 0 }}</span>
                </a>
                <a href="{{ route('leads.index', ['alert_filter' => 'overdue']) }}"
                    class="lm-tab {{ ($alertFilter ?? null) === 'overdue' ? 'is-active' : '' }}"
                    id="overdueLeadsPill">
                    <span>Overdue</span>
                    <span class="lm-tab-count {{ ($overdueCount ?? $overdueLeads->count()) > 0 ? 'is-overdue-alert' : '' }}"
                        id="overdueLeadsPillCount">{{ $overdueCount ?? $overdueLeads->count() }}</span>
                </a>
                <a href="{{ route('leads.index', ['alert_filter' => 'unscheduled']) }}"
                    class="lm-tab {{ ($alertFilter ?? null) === 'unscheduled' ? 'is-active' : '' }}"
                    id="unscheduledLeadsPill">
                    <span>Needs Date</span>
                    <span class="lm-tab-count" id="unscheduledLeadsPillCount">{{ $unscheduledCount ?? $unscheduledLeads->count() }}</span>
                </a>
                <a href="{{ route('leads.index', ['alert_filter' => 'booked']) }}"
                    class="lm-tab {{ ($alertFilter ?? null) === 'booked' ? 'is-active' : '' }}"
                    id="bookedLeadsPill">
                    <span>Booked</span>
                    <span class="lm-tab-count" id="bookedLeadsPillCount">{{ $bookedCount ?? 0 }}</span>
                </a>
                @if (($alertFilter ?? null) === 'pending_followups')
                    <span class="lm-tab is-active" id="activePendingFollowupsPill">
                        <span>Pending Follow-ups</span>
                        <span class="lm-tab-count">{{ $leads->count() }}</span>
                    </span>
                @endif
            </nav>

            <div class="lm-controls">
                <form method="GET" action="{{ route('leads.index') }}" id="followupDateForm" class="lm-date-wrap mb-0">
                    @if (($activeTab ?? null) === 'social_leads')
                        <input type="hidden" name="tab" value="social_leads">
                    @endif
                    @if (!empty($alertFilter))
                        <input type="hidden" name="alert_filter" value="{{ $alertFilter }}">
                    @endif
                    <label class="lm-date-label" for="followupDateInput">Next Follow-up Date</label>
                    <input type="date" name="followup_date" id="followupDateInput" class="form-control form-control-sm lm-date-input"
                        value="{{ $activeFollowupDate ?? '' }}"
                        onchange="if (!this.value) { window.location.href = @js($clearDateUrl); } else { this.form.submit(); }">
                </form>

                @if ($hasClearableFilter)
                    <a href="{{ route('leads.index', ['tab' => 'due_today']) }}" class="lm-text-clear" id="clearFollowupDateBtn">Clear</a>
                @endif

                <button class="lm-filter-btn" type="button" data-bs-toggle="collapse" data-bs-target="#filterCollapse"
                    aria-expanded="{{ $hasPanelFilters ? 'true' : 'false' }}" aria-controls="filterCollapse">
                    <i class="bx bx-sliders-alt" style="font-size: 14px;"></i>
                    <span>Filters</span>
                    @if ($hasPanelFilters)
                        <span class="lm-filter-dot" aria-hidden="true"></span>
                    @endif
                </button>
            </div>
        </div>

        <div class="collapse {{ $hasPanelFilters ? 'show' : '' }}" id="filterCollapse">
            <div class="lm-filter-panel">
                <form method="GET" action="{{ route('leads.index') }}">
                    @if (in_array($activeTab ?? null, ['all', 'social_leads'], true))
                        <input type="hidden" name="tab" value="{{ $activeTab }}">
                    @endif
                    @if (!empty($alertFilter))
                        <input type="hidden" name="alert_filter" value="{{ $alertFilter }}">
                    @endif
                    @if (request('followup_date'))
                        <input type="hidden" name="followup_date" value="{{ request('followup_date') }}">
                    @endif
                    <div class="leads-filter-grid">
                        <div>
                            <label class="form-label">Category</label>
                            <select name="category[]" class="form-select leads-multiselect" multiple data-placeholder="All Categories">
                                @foreach (\App\Models\Lead::CATEGORIES as $key => $label)
                                    <option value="{{ $key }}" {{ in_array($key, (array) request('category', [])) ? 'selected' : '' }}>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div>
                            <label class="form-label">Agent</label>
                            <select name="agent_id" class="form-select">
                                <option value="">All Agents</option>
                                @foreach ($agents as $agent)
                                    <option value="{{ $agent->id }}" {{ (string) request('agent_id') === (string) $agent->id ? 'selected' : '' }}>{{ $agent->name }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div>
                            <label class="form-label">From</label>
                            <input type="date" name="start_date" class="form-control" value="{{ request('start_date') }}">
                        </div>

                        <div>
                            <label class="form-label">To</label>
                            <input type="date" name="end_date" class="form-control" value="{{ request('end_date') }}">
                        </div>

                        <div>
                            <label class="form-label" for="filterLeadServiceInterest">Service Interest</label>
                            <select name="service_interest" id="filterLeadServiceInterest" class="form-select">
                                <option value="">All Services</option>
                                <optgroup label="General Inquiries">
                                    @foreach (\App\Models\Lead::GENERAL_SERVICE_INTERESTS as $generalInterest)
                                        <option value="{{ $generalInterest }}" {{ request('service_interest') === $generalInterest ? 'selected' : '' }}>
                                            {{ $generalInterest }}
                                        </option>
                                    @endforeach
                                </optgroup>
                                @if (($serviceCombos ?? collect())->isNotEmpty())
                                    <optgroup label="Service Combos">
                                        @foreach ($serviceCombos as $comboItem)
                                            @php
                                                $comboPriceVal = (float) ($comboItem->price ?? 0);
                                                $comboPriceClean = rtrim(rtrim(number_format($comboPriceVal, 2, '.', ''), '0'), '.');
                                                $comboFilterValue = "[Combo] {$comboItem->name}" . ($comboPriceVal > 0 ? " ({$comboPriceClean} QAR)" : '');
                                            @endphp
                                            <option value="{{ $comboFilterValue }}" {{ request('service_interest') === $comboFilterValue ? 'selected' : '' }}>
                                                {{ $comboFilterValue }}
                                            </option>
                                        @endforeach
                                    </optgroup>
                                @endif
                                <optgroup label="Individual Services">
                                    @foreach ($services as $serviceName)
                                        <option value="{{ $serviceName }}" {{ request('service_interest') === $serviceName ? 'selected' : '' }}>
                                            {{ $serviceName }}
                                        </option>
                                    @endforeach
                                </optgroup>
                            </select>
                        </div>

                        <div class="leads-filter-grid-span-2">
                            <label class="form-label" for="filterLeadPhoneNumber">Contact (WhatsApp Number)</label>
                            <div class="input-group">
                                <x-country-code-picker name="country_code" :value="request('country_code', '974')" inputClass="" />
                                <input type="text" name="phone_number" id="filterLeadPhoneNumber" class="form-control" placeholder="XXXXXXXX"
                                    value="{{ request('phone_number') }}">
                            </div>
                        </div>

                        <div class="d-flex gap-2 align-items-end">
                            <button type="submit" class="btn btn-primary w-100">Filter</button>
                            <a href="{{ route('leads.index', ['tab' => 'all']) }}" class="btn btn-secondary w-100">Reset</a>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <style>
        .leads-filter-grid {
            display: grid;
            grid-template-columns: repeat(1, minmax(0, 1fr));
            gap: 1rem;
            align-items: end;
        }

        @media (min-width: 768px) {
            .leads-filter-grid {
                grid-template-columns: repeat(4, minmax(0, 1fr));
            }

            .leads-filter-grid-span-2 {
                grid-column: span 2 / span 2;
            }
        }
    </style>

    {{-- Calm, Spacious Lead Table Card --}}
    <div class="lm-table-card">
        <div class="lm-table-card-header">
            <h5 class="lm-table-title" id="leadsTableHeading">{{ $tableHeading ?? 'All Leads' }}</h5>
            <div class="d-flex align-items-center gap-3">
                @if (($alertFilter ?? null) === 'pending_followups')
                    <span class="lm-table-meta">{{ $leads->count() }} due today / overdue</span>
                    <a href="{{ route('leads.index', ['tab' => 'all']) }}" class="lm-text-clear" id="clearPendingFollowupsFilterPill">
                        &times; Clear filter
                    </a>
                @else
                    <span class="lm-table-meta">{{ $leads->count() }} {{ \Illuminate\Support\Str::plural('lead', $leads->count()) }}</span>
                @endif
            </div>
        </div>
        @if ($canBulkDeleteLeads)
            <div class="lm-bulk-bar" id="leadsBulkActionBar" hidden aria-live="polite">
                <div class="lm-bulk-bar-left">
                    <span class="lm-bulk-count lm-num" id="leadsBulkSelectedCount">0 selected</span>
                    <span class="lm-bulk-select-all-banner" id="leadsBulkSelectAllBanner" hidden>
                        <span id="leadsBulkSelectAllCopy"></span>
                        <button type="button" class="lm-bulk-link-btn ms-1" id="leadsBulkSelectAllFilteredBtn"></button>
                    </span>
                    <button type="button" class="lm-bulk-clear-btn" id="leadsBulkClearBtn">Clear selection</button>
                </div>
                <button type="button" class="lm-bulk-delete-btn" id="leadsBulkDeleteBtn">
                    Delete selected
                </button>
            </div>
        @endif
        <div class="table-responsive lm-desktop-table-wrap">
            <table class="table leads-compact-table {{ $canBulkDeleteLeads ? 'has-bulk-select' : '' }} w-full table-auto">
                <thead>
                    <tr>
                        @if ($canBulkDeleteLeads)
                            <th class="lm-bulk-col">
                                <input type="checkbox"
                                    id="selectAllLeadsCheckbox"
                                    class="lm-bulk-checkbox"
                                    aria-label="Select all visible leads"
                                    {{ $visibleLeadsCount === 0 ? 'disabled' : '' }}>
                            </th>
                        @endif
                        <th class="whitespace-nowrap">DATE</th>
                        <th class="whitespace-nowrap">CONTACT</th>
                        <th class="whitespace-nowrap">CATEGORY</th>
                        <th class="whitespace-nowrap">SERVICES &amp; NOTES</th>
                        <th class="whitespace-nowrap">AGENT</th>
                        <th class="whitespace-nowrap">STATUS</th>
                        <th class="whitespace-nowrap">FOLLOW-UP</th>
                        <th class="whitespace-nowrap">{{ $isOrganicEditor ? 'KPI STATUS' : 'ACTIONS' }}</th>
                    </tr>
                </thead>
                @forelse($leads as $lead)
                    @php
                        $isBookedOrClosed = in_array($lead->needful_done, \App\Models\Lead::CLOSED_STATUSES, true)
                            || in_array(strtolower((string) ($lead->status ?? '')), ['booked', 'closed'], true);
                        $leadCategories = $lead->categories ?? ($lead->category ? [$lead->category] : []);
                        $leadCategories = \App\Models\Lead::normalizeCategories($leadCategories);
                        $visibleCategories = array_slice($leadCategories, 0, 2);
                        $extraCategoriesCount = max(0, count($leadCategories) - 2);
                        $leadCatLabel = !empty($leadCategories)
                            ? implode(' + ', array_map(fn($c) => \App\Models\Lead::CATEGORIES[$c] ?? $c, $leadCategories))
                            : 'Inquiry';
                        $leadAgeDays = max(0, (int) floor(($lead->created_at ?? now())->diffInDays(now())));
                        $servicesList = is_array($lead->service_interest) ? array_values(array_filter($lead->service_interest)) : [];
                        $visibleServices = array_slice($servicesList, 0, 2);
                        $extraServicesCount = max(0, count($servicesList) - 2);
                        $allServicesTooltip = implode(', ', $servicesList);
                    @endphp
                    <tbody class="table-border-bottom-0" x-data="{
                        showAiPanel: false,
                        isLoading: false,
                        isClosed: {{ $isBookedOrClosed ? 'true' : 'false' }},
                        script: '',
                        copied: false,
                        errorMsg: '',
                        language: 'en',
                        activeMode: 'opener',
                        activeObjection: '',
                        clientReply: '',
                        setLanguage(lang) {
                            this.language = lang;
                            if (this.script && !this.isLoading) {
                                if (this.activeMode === 'objection' && this.activeObjection) {
                                    this.generateObjection(this.activeObjection);
                                } else {
                                    this.generateScript();
                                }
                            }
                        },
                        regenerateCurrent() {
                            if (this.activeMode === 'objection' && this.activeObjection) {
                                this.generateObjection(this.activeObjection);
                            } else {
                                this.generateScript();
                            }
                        },
                        generateScript() {
                            if (this.isClosed) return;
                            this.showAiPanel = true;
                            this.isLoading = true;
                            this.errorMsg = '';
                            this.copied = false;
                            this.activeMode = 'opener';
                            this.activeObjection = '';
                            fetch('{{ route('leads.ai-script', $lead) }}', {
                                method: 'POST',
                                headers: {
                                    'Content-Type': 'application/json',
                                    'Accept': 'application/json',
                                    'X-CSRF-TOKEN': '{{ csrf_token() }}'
                                },
                                body: JSON.stringify({
                                    lead_id: {{ $lead->id }},
                                    module: 'lead_management',
                                    mode: 'opener',
                                    language: this.language,
                                    name: @js($lead->customer->name ?? $lead->name ?? ''),
                                    customer_name: @js($lead->customer->name ?? $lead->name ?? ''),
                                    categories: @js($leadCategories ?: ['inquiry']),
                                    service_interest: @js(!empty($lead->service_interest) ? implode(', ', (array) $lead->service_interest) : ''),
                                    remarks: @js($lead->customer_remarks ?? '')
                                })
                            })
                            .then(r => r.json())
                            .then(data => {
                                if (data && data.script) {
                                    this.script = data.script;
                                    if (data.language) this.language = data.language;
                                } else {
                                    this.errorMsg = 'Could not generate script. Please try again.';
                                }
                                this.isLoading = false;
                            })
                            .catch(() => {
                                this.errorMsg = 'Network error while generating AI script.';
                                this.isLoading = false;
                            })
                            .finally(() => {
                                this.isLoading = false;
                            });
                        },
                        generateObjection(type) {
                            if (this.isClosed) return;
                            this.showAiPanel = true;
                            this.isLoading = true;
                            this.errorMsg = '';
                            this.copied = false;
                            this.activeMode = 'objection';
                            this.activeObjection = type;
                            fetch('{{ route('leads.ai-script', $lead) }}', {
                                method: 'POST',
                                headers: {
                                    'Content-Type': 'application/json',
                                    'Accept': 'application/json',
                                    'X-CSRF-TOKEN': '{{ csrf_token() }}'
                                },
                                body: JSON.stringify({
                                    lead_id: {{ $lead->id }},
                                    module: 'lead_management',
                                    mode: 'objection',
                                    objection_type: type,
                                    client_reply: this.clientReply,
                                    language: this.language,
                                    name: @js($lead->customer->name ?? $lead->name ?? ''),
                                    customer_name: @js($lead->customer->name ?? $lead->name ?? ''),
                                    categories: @js($leadCategories ?: ['inquiry']),
                                    service_interest: @js(!empty($lead->service_interest) ? implode(', ', (array) $lead->service_interest) : ''),
                                    remarks: @js($lead->customer_remarks ?? '')
                                })
                            })
                            .then(r => r.json())
                            .then(data => {
                                if (data && data.script) {
                                    this.script = data.script;
                                    if (data.language) this.language = data.language;
                                } else {
                                    this.errorMsg = 'Could not generate objection reply. Please try again.';
                                }
                                this.isLoading = false;
                            })
                            .catch(() => {
                                this.errorMsg = 'Network error while generating AI reply.';
                                this.isLoading = false;
                            })
                            .finally(() => {
                                this.isLoading = false;
                            });
                        },
                        copyToWhatsApp() {
                            if (!this.script) return;
                            navigator.clipboard.writeText(this.script).then(() => {
                                this.copied = true;
                                setTimeout(() => { this.copied = false; }, 2500);
                            });
                        }
                    }" style="border-top: none;">
                        <tr id="leadRow{{ $lead->id }}" @if (!$isBookedOrClosed && !$isOrganicEditor) @click="if (!isClosed) showAiPanel = !showAiPanel" style="cursor: pointer;" @endif>
                            @if ($canBulkDeleteLeads)
                                <td class="lm-bulk-col" @click.stop>
                                    <input type="checkbox"
                                        class="lm-bulk-checkbox lm-lead-row-checkbox"
                                        value="{{ $lead->id }}"
                                        data-lead-id="{{ $lead->id }}"
                                        aria-label="Select lead {{ $lead->phone }}">
                                </td>
                            @endif
                            <!-- 1. DATE -->
                            <td class="px-2.5 py-2.5 whitespace-nowrap">
                                <div class="d-inline-flex align-items-center gap-1 whitespace-nowrap">
                                    @if (!$isBookedOrClosed && !$isOrganicEditor)
                                        <i class="bx text-muted" x-show="!isClosed" :class="showAiPanel ? 'bx-chevron-down' : 'bx-chevron-right'"></i>
                                    @endif
                                    <span>{{ $lead->created_at->format('d M y') }}</span>
                                </div>
                            </td>

                            <!-- 2. CONTACT -->
                            <td class="px-2.5 py-2.5 whitespace-nowrap" @click.stop>
                                <div class="lead-contact-phone">{{ $lead->phone }}</div>
                                @if ($lead->customer)
                                    @if ($isOrganicEditor)
                                        <span class="lead-client-link text-xs text-white/60 truncate max-w-[135px]" title="{{ $lead->customer->name ?: 'Client' }}">
                                            {{ $lead->customer->name ?: 'Client' }}
                                        </span>
                                    @else
                                        <a href="{{ route('customers.show', $lead->customer_id) }}" target="_blank"
                                            class="lead-client-link text-xs text-white/60 truncate max-w-[135px]"
                                            title="{{ $lead->customer->name ?: 'Linked client' }}">
                                            <i class="bx bx-check-circle"></i> {{ $lead->customer->name ?: 'Linked client' }}
                                        </a>
                                    @endif
                                @endif
                            </td>

                            <!-- 3. CATEGORY -->
                            @php
                                $isOrganicLead = $lead->isOrganicSocialLead();
                                $organicBadge = $isOrganicLead ? $lead->organicBadgeLabel() : null;
                                $isFromAds = !$isOrganicLead && $lead->isFromAds();
                                $adsCampaignLabel = $isFromAds ? $lead->adsCampaignLabel() : null;
                                $kpiQualStatus = $isOrganicLead
                                    ? ($lead->inbound_qualification_status ?: \App\Models\Lead::INBOUND_QUAL_PENDING)
                                    : null;
                                $kpiQualLabel = match ($kpiQualStatus) {
                                    \App\Models\Lead::INBOUND_QUAL_QUALIFIED => 'Qualified',
                                    \App\Models\Lead::INBOUND_QUAL_DISQUALIFIED => 'Disqualified',
                                    default => 'Pending WA',
                                };
                                $kpiQualClass = match ($kpiQualStatus) {
                                    \App\Models\Lead::INBOUND_QUAL_QUALIFIED => 'is-qualified',
                                    \App\Models\Lead::INBOUND_QUAL_DISQUALIFIED => 'is-disqualified',
                                    default => 'is-pending',
                                };
                            @endphp
                            <td class="px-2.5 py-2.5 whitespace-nowrap" title="{{ $leadCatLabel }}">
                                @if (!empty($visibleCategories) || $isFromAds || $isOrganicLead)
                                    <div class="d-inline-flex align-items-center gap-1 flex-nowrap">
                                        @if ($isOrganicLead)
                                            <span class="lead-badge source-organic" title="{{ $lead->organicSourceLabel() }}">
                                                {{ $organicBadge }}
                                            </span>
                                        @elseif ($isFromAds)
                                            <a href="{{ route('kpi.ads.index', ['tab' => 'leads']) }}"
                                                class="lead-badge source-ads"
                                                @click.stop
                                                title="{{ $adsCampaignLabel ? 'Ads Lead · ' . $adsCampaignLabel : 'Synced from Ads List' }}">
                                                <i class="bx bx-bullseye" style="font-size: 10px;"></i> Ads
                                            </a>
                                        @endif
                                        @foreach ($visibleCategories as $catKey)
                                            <span class="lead-badge cat-{{ $catKey }}">{{ \App\Models\Lead::CATEGORIES[$catKey] ?? $catKey }}</span>
                                        @endforeach
                                        @if ($extraCategoriesCount > 0)
                                            <span class="lead-badge cat-more" title="{{ $leadCatLabel }}">+{{ $extraCategoriesCount }}</span>
                                        @endif
                                    </div>
                                @else
                                    <span class="text-muted">—</span>
                                @endif
                            </td>

                            <!-- 4. SERVICES & NOTES -->
                            @php
                                $savedReasonPrefix = null;
                                $savedReasonText = null;
                                if ($lead->needful_done === 'no' && filled($lead->lost_reason)) {
                                    $savedReasonPrefix = 'Lost';
                                    $savedReasonText = trim((string) $lead->lost_reason);
                                } elseif ($lead->needful_done === 'disqualified' && filled($lead->disqualification_reason)) {
                                    $savedReasonPrefix = 'Disqualified';
                                    $savedReasonText = trim((string) $lead->disqualification_reason);
                                }
                            @endphp
                            <td class="px-2.5 py-2.5 whitespace-nowrap">
                                @if (!empty($visibleServices))
                                    <div class="d-flex align-items-center gap-1 flex-nowrap" title="{{ $allServicesTooltip }}">
                                        @foreach ($visibleServices as $srv)
                                            @php $isGeneralSrv = \App\Models\Lead::isGeneralInquiryLabel($srv); @endphp
                                            <span class="lead-service-tag {{ $isGeneralSrv ? 'lead-service-general' : 'bg-white/5 border border-white/10' }} rounded px-1.5 py-0.5 text-[11px]">{{ $srv }}</span>
                                        @endforeach
                                        @if ($extraServicesCount > 0)
                                            <span class="lead-service-tag lead-service-more bg-white/5 border border-white/10 rounded px-1.5 py-0.5 text-[11px]"
                                                title="{{ $allServicesTooltip }}">
                                                +{{ $extraServicesCount }}
                                            </span>
                                        @endif
                                    </div>
                                @elseif (empty($lead->customer_remarks) && !$savedReasonText)
                                    <span class="text-muted">—</span>
                                @endif

                                @if (!empty($lead->customer_remarks))
                                    @php
                                        $rawRemark = trim((string) $lead->customer_remarks);
                                        $retentionBadgeLabel = null;
                                        $retentionBadgeClass = null;
                                        $remarkDetailText = $rawRemark;

                                        if (str_contains($rawRemark, '[Refill Due]')) {
                                            $retentionBadgeLabel = '🔄 Refill Due';
                                            $retentionBadgeClass = 'pill-refill-due';
                                            $remarkDetailText = trim(str_replace('[Refill Due]', '', $rawRemark), " \t\n\r\0\x0B|·");
                                        } elseif (str_contains($rawRemark, '[Package Ending]')) {
                                            $retentionBadgeLabel = '🎟️ Package Ending';
                                            $retentionBadgeClass = 'pill-package-ending';
                                            $remarkDetailText = trim(str_replace('[Package Ending]', '', $rawRemark), " \t\n\r\0\x0B|·");
                                        } elseif (str_contains($rawRemark, '[Missing VIP]')) {
                                            $retentionBadgeLabel = '👑 Missing VIP';
                                            $retentionBadgeClass = 'pill-missing-vip';
                                            $remarkDetailText = trim(str_replace('[Missing VIP]', '', $rawRemark), " \t\n\r\0\x0B|·");
                                        }
                                    @endphp
                                    <div class="lead-remarks-truncate text-[11px] text-white/60 truncate max-w-[220px] mt-0.5"
                                        title="{{ $rawRemark }}">
                                        @if ($retentionBadgeLabel)
                                            <span class="lead-retention-pill {{ $retentionBadgeClass }}">{{ $retentionBadgeLabel }}</span>
                                            <span>{{ $remarkDetailText }}</span>
                                        @else
                                            <i class="bx bx-message-square-detail me-1" style="font-size: 10px;"></i>{{ $rawRemark }}
                                        @endif
                                    </div>
                                @endif

                                <div class="lead-reason-line {{ $savedReasonText ? '' : 'd-none' }}"
                                    data-lead-reason-line="{{ $lead->id }}"
                                    title="{{ $savedReasonText ? ($savedReasonPrefix . ': ' . $savedReasonText) : '' }}">
                                    @if ($savedReasonText)
                                        {{ $savedReasonPrefix }}: {{ $savedReasonText }}
                                    @endif
                                </div>
                            </td>

                            <!-- 5. AGENT -->
                            <td class="px-2.5 py-2.5 whitespace-nowrap">{{ $lead->agent->name ?? '—' }}</td>

                            <!-- 6. STATUS -->
                            <td class="px-2.5 py-2.5 whitespace-nowrap" @click.stop>
                                @if ($lead->needful_done === 'booked')
                                    <span class="needful-done-badge needful-booked" title="Auto-verified via Calendar Booking">
                                        <span>✅ Booked</span>
                                        <i class="bx bx-lock-alt" style="font-size: 11px; opacity: 0.85;"></i>
                                    </span>
                                @elseif ($isOrganicEditor)
                                    <span class="needful-done-select {{ $lead->needful_done ? 'needful-' . $lead->needful_done : '' }}" style="cursor: default; display: inline-block; width: auto; max-width: none; padding-right: 10px;">
                                        {{ $lead->whatsappTeamStatusLabel() }}
                                    </span>
                                @else
                                    @moduleEdit('leads')
                                        <select class="needful-done-select w-[155px] text-xs py-1 px-2 {{ $lead->needful_done ? 'needful-' . $lead->needful_done : '' }}"
                                            data-lead-id="{{ $lead->id }}"
                                            data-lead-label="{{ trim((string) ($lead->customer->name ?? '')) ?: $lead->phone }}"
                                            data-previous="{{ $lead->needful_done }}"
                                            data-lost-reason="{{ $lead->lost_reason }}"
                                            data-disqualification-reason="{{ $lead->disqualification_reason }}"
                                            data-url="{{ route('leads.needful-done', $lead->id) }}"
                                            @change="if ($event.target.value !== 'no' && $event.target.value !== 'disqualified') { isClosed = false; }">
                                            @if ($isOrganicLead)
                                                <option value="" {{ !$lead->needful_done ? 'selected' : '' }}>Pending</option>
                                                <option value="yes" {{ $lead->needful_done === 'yes' ? 'selected' : '' }}>Contacted</option>
                                            @else
                                                <option value="" {{ !$lead->needful_done ? 'selected' : '' }}>— Pending</option>
                                                @foreach (\App\Models\Lead::MANUAL_NEEDFUL_STATUSES as $key => $label)
                                                    <option value="{{ $key }}" {{ $lead->needful_done === $key ? 'selected' : '' }}>{{ $label }}</option>
                                                @endforeach
                                            @endif
                                        </select>
                                    @else
                                        <span class="needful-done-select {{ $lead->needful_done ? 'needful-' . $lead->needful_done : '' }}">
                                            @if ($isOrganicLead)
                                                {{ $lead->needful_done === 'yes' ? 'Contacted' : 'Pending' }}
                                            @else
                                                {{ $lead->needful_done ? (\App\Models\Lead::NEEDFUL_STATUSES[$lead->needful_done] ?? $lead->needful_done) : '— Pending' }}
                                            @endif
                                        </span>
                                    @endmoduleEdit
                                @endif
                                @if ($isOrganicLead && !$isOrganicEditor)
                                    <div class="mt-1">
                                        <span class="lead-kpi-pill {{ $kpiQualClass }}" data-kpi-pill-lead="{{ $lead->id }}" title="KPI 5 Inbound Query Verification">
                                            {{ $kpiQualLabel }}
                                        </span>
                                    </div>
                                @endif
                            </td>

                            <!-- 7. FOLLOW-UP -->
                            <td class="px-2.5 py-2.5 whitespace-nowrap">{{ (!in_array($lead->needful_done, \App\Models\Lead::CLOSED_STATUSES, true) && $lead->next_followup_date) ? $lead->next_followup_date->format('d M y') : '—' }}</td>

                            <!-- 8. ACTIONS -->
                            <td class="px-2.5 py-2.5 whitespace-nowrap" @click.stop>
                                @if ($isOrganicEditor)
                                    <span class="lead-kpi-pill {{ $kpiQualClass }}" data-kpi-pill-lead="{{ $lead->id }}" title="KPI 5 Inbound Query Verification">
                                        {{ $kpiQualLabel }}
                                    </span>
                                @else
                                    <div class="d-inline-flex gap-1.5 align-items-center flex-nowrap whitespace-nowrap">
                                        @if (!$isBookedOrClosed)
                                            <button type="button"
                                                class="btn btn-sm btn-primary btn-ai-script px-2.5 py-1 rounded-lg text-xs font-medium whitespace-nowrap"
                                                x-show="!isClosed"
                                                @click="generateScript()"
                                                :disabled="isLoading"
                                                title="Generate AI Closing Script">
                                                <span x-show="!isLoading">✨ AI Script</span>
                                                <span x-show="isLoading" x-cloak>
                                                    <span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>
                                                    ...
                                                </span>
                                            </button>
                                        @endif

                                        @moduleEdit('leads')
                                            <!-- Edit Button -->
                                            <button type="button" class="btn btn-sm btn-outline-primary btn-action-icon" title="Edit Lead"
                                                data-bs-toggle="modal" data-bs-target="#editLeadModal{{ $lead->id }}">
                                                <i class="bx bx-edit-alt"></i>
                                            </button>

                                            <!-- Delete Button -->
                                            <form action="{{ route('leads.destroy', $lead->id) }}" method="POST" class="d-inline m-0"
                                                onsubmit="return confirm('Are you sure you want to delete this lead?');">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="btn btn-sm btn-outline-danger btn-action-icon" title="Delete Lead">
                                                    <i class="bx bx-trash"></i>
                                                </button>
                                            </form>
                                        @endmoduleEdit
                                    </div>
                                @endif
                            </td>
                        </tr>
                        @if (!$isBookedOrClosed && !$isOrganicEditor)
                            <tr x-show="showAiPanel && !isClosed" x-cloak class="bg-dark bg-opacity-10">
                                <td colspan="{{ $leadsTableColspan }}" class="p-2" style="white-space: normal !important;">
                                    <div class="d-flex flex-column gap-2 p-3 rounded border border-secondary border-opacity-25" style="background: rgba(20, 16, 14, 0.55);">
                                        <!-- Top Toolbar (1 single flex row) -->
                                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                                            <div class="d-flex align-items-center gap-2 flex-wrap">
                                                <span class="ai-closer-badge">
                                                    ✨ AI Closer &middot; {{ $leadCatLabel }} ({{ $leadAgeDays }}d)
                                                </span>

                                                <div class="ai-lang-toggle" role="group" aria-label="Script Language">
                                                    <button type="button"
                                                        class="ai-lang-btn"
                                                        :class="{ 'is-active': language === 'en' }"
                                                        @click="setLanguage('en')">
                                                        EN
                                                    </button>
                                                    <button type="button"
                                                        class="ai-lang-btn"
                                                        :class="{ 'is-active': language === 'ar' }"
                                                        @click="setLanguage('ar')">
                                                        عربي
                                                    </button>
                                                </div>

                                                <div class="d-inline-flex align-items-center gap-1 flex-wrap">
                                                    <button type="button"
                                                        class="ai-objection-chip text-xs"
                                                        :class="{ 'is-active': activeMode === 'objection' && activeObjection === 'price_high' }"
                                                        :disabled="isLoading"
                                                        @click="generateObjection('price_high')">
                                                        💰 Price
                                                    </button>
                                                    <button type="button"
                                                        class="ai-objection-chip text-xs"
                                                        :class="{ 'is-active': activeMode === 'objection' && activeObjection === 'busy_later' }"
                                                        :disabled="isLoading"
                                                        @click="generateObjection('busy_later')">
                                                        ⏳ Busy
                                                    </button>
                                                    <button type="button"
                                                        class="ai-objection-chip text-xs"
                                                        :class="{ 'is-active': activeMode === 'objection' && activeObjection === 'price_inquiry' }"
                                                        :disabled="isLoading"
                                                        @click="generateObjection('price_inquiry')">
                                                        🤔 Price Info
                                                    </button>
                                                    <button type="button"
                                                        class="ai-objection-chip text-xs"
                                                        :class="{ 'is-active': activeMode === 'objection' && activeObjection === 'ghosted' }"
                                                        :disabled="isLoading"
                                                        @click="generateObjection('ghosted')">
                                                        👻 Follow-up
                                                    </button>
                                                </div>
                                            </div>

                                            <div class="d-flex align-items-center gap-1">
                                                <button type="button"
                                                    class="ai-icon-tool-btn"
                                                    @click="regenerateCurrent()"
                                                    :disabled="isLoading"
                                                    title="Regenerate script">
                                                    <span>↻ Regenerate</span>
                                                </button>
                                                <button type="button"
                                                    class="ai-icon-tool-btn"
                                                    x-on:click="showAiPanel = false"
                                                    title="Close AI panel">
                                                    <span>✕</span>
                                                </button>
                                            </div>
                                        </div>

                                        <!-- Bottom Content Split (7 cols script box / 5 cols custom reply input) -->
                                        <div class="ai-drawer-grid grid-cols-12 gap-3">
                                            <!-- Left (7 cols): Generated WhatsApp script box with tucked Copy to WhatsApp button -->
                                            <div class="ai-drawer-left">
                                                <div x-show="isLoading" x-cloak class="ai-script-box text-muted small">
                                                    <div class="d-flex align-items-center gap-2">
                                                        <div class="spinner-border spinner-border-sm text-secondary" role="status"></div>
                                                        <span>Writing short WhatsApp message...</span>
                                                    </div>
                                                </div>

                                                <div x-show="errorMsg && !isLoading" x-cloak class="ai-script-box text-danger small" x-text="errorMsg"></div>

                                                <div x-show="script && !isLoading" x-cloak
                                                    class="ai-script-box text-sm leading-relaxed"
                                                    :dir="language === 'ar' ? 'rtl' : 'ltr'">
                                                    <span x-text="script"></span>
                                                    <button type="button"
                                                        class="btn btn-sm btn-success ai-copy-inside-btn"
                                                        @click="copyToWhatsApp()">
                                                        <i class="bx bxl-whatsapp me-1"></i>
                                                        <span x-text="copied ? 'Copied!' : 'Copy to WhatsApp'"></span>
                                                    </button>
                                                </div>

                                                <div x-show="!script && !isLoading && !errorMsg" x-cloak class="ai-script-box text-muted small">
                                                    <span>Click <strong>✨ AI Script</strong> or pick an objection pill (`💰 Price`, `⏳ Busy`, `🤔 Price Info`, `👻 Follow-up`) to generate a 1–2 sentence reply.</span>
                                                </div>
                                            </div>

                                            <!-- Right (5 cols): Custom reply input with inline ⚡ Reply button -->
                                            <div class="ai-drawer-right d-flex align-items-center">
                                                <div class="input-group input-group-sm w-100">
                                                    <input type="text"
                                                        class="form-control ai-reply-input"
                                                        placeholder="Paste client WhatsApp reply..."
                                                        x-model="clientReply"
                                                        @keydown.enter.prevent="generateObjection('custom_reply')">
                                                    <button type="button"
                                                        class="btn btn-primary fw-semibold whitespace-nowrap"
                                                        style="border-radius: 0 6px 6px 0 !important; padding: 5px 12px !important; font-size: 12px !important;"
                                                        :disabled="isLoading"
                                                        @click="generateObjection('custom_reply')">
                                                        ⚡ Reply
                                                    </button>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        @endif
                    </tbody>
                @empty
                    <tbody class="table-border-bottom-0">
                        <tr>
                            <td colspan="{{ $leadsTableColspan }}" class="lm-empty-state">
                                <p class="lm-empty-title">No leads found</p>
                                <p class="lm-empty-sub">Adjust your view or date filter, or add a new lead above.</p>
                            </td>
                        </tr>
                    </tbody>
                @endforelse

            </table>
        </div>

        {{-- Mobile-Only Scannable Lead Card List (< 768px — Desktop >= 768px untouched) --}}
        <div class="lm-mobile-cards" id="leadsMobileCardList" aria-label="Leads mobile list">
            @forelse ($leads as $lead)
                @php
                    $mIsBookedOrClosed = in_array($lead->needful_done, \App\Models\Lead::CLOSED_STATUSES, true)
                        || in_array(strtolower((string) ($lead->status ?? '')), ['booked', 'closed'], true);
                    $mLeadCats = \App\Models\Lead::normalizeCategories($lead->categories ?? ($lead->category ? [$lead->category] : []));
                    $mServicesList = is_array($lead->service_interest) ? array_values(array_filter($lead->service_interest)) : [];
                    $mIsOrganic = $lead->isOrganicSocialLead();
                    $mIsFromAds = !$mIsOrganic && $lead->isFromAds();
                    $mCustomerName = trim((string) ($lead->customer->name ?? $lead->name ?? ''));
                    $mDigits = preg_replace('/\D+/', '', (string) ($lead->phone ?? ''));
                    $mFollowupText = (!in_array($lead->needful_done, \App\Models\Lead::CLOSED_STATUSES, true) && $lead->next_followup_date)
                        ? $lead->next_followup_date->format('d M y')
                        : '—';
                    $mKpiStatus = $mIsOrganic ? ($lead->inbound_qualification_status ?: \App\Models\Lead::INBOUND_QUAL_PENDING) : null;
                    $mKpiLabel = match ($mKpiStatus) {
                        \App\Models\Lead::INBOUND_QUAL_QUALIFIED => 'Qualified',
                        \App\Models\Lead::INBOUND_QUAL_DISQUALIFIED => 'Disqualified',
                        default => 'Pending WA',
                    };
                    $mKpiClass = match ($mKpiStatus) {
                        \App\Models\Lead::INBOUND_QUAL_QUALIFIED => 'is-qualified',
                        \App\Models\Lead::INBOUND_QUAL_DISQUALIFIED => 'is-disqualified',
                        default => 'is-pending',
                    };
                @endphp
                <article class="lm-mcard" data-mobile-lead-id="{{ $lead->id }}">
                    <div class="lm-mcard-top">
                        <div class="lm-mcard-ident">
                            <div class="lm-mcard-name">
                                @if ($mCustomerName !== '')
                                    @if (!$isOrganicEditor && $lead->customer)
                                        <a href="{{ route('customers.show', $lead->customer_id) }}" class="text-decoration-none" style="color: #f8efe6;">
                                            {{ $mCustomerName }}
                                        </a>
                                    @else
                                        {{ $mCustomerName }}
                                    @endif
                                @else
                                    {{ $lead->phone ?: 'Lead #' . $lead->id }}
                                @endif
                            </div>
                            @if ($mCustomerName !== '' && !empty($lead->phone))
                                <div class="lm-mcard-phone">{{ $lead->phone }}</div>
                            @endif
                        </div>
                        <span class="lm-mcard-date lm-num">{{ $lead->created_at->format('d M y') }}</span>
                    </div>

                    @if (!empty($mLeadCats) || $mIsOrganic || $mIsFromAds)
                        <div class="lm-mcard-badges">
                            @if ($mIsOrganic)
                                <span class="lead-badge source-organic">{{ $lead->organicBadgeLabel() }}</span>
                                <span class="lead-kpi-pill {{ $mKpiClass }}">{{ $mKpiLabel }}</span>
                            @elseif ($mIsFromAds)
                                <span class="lead-badge source-ads"><i class="bx bx-bullseye" style="font-size: 10px;"></i> Ads</span>
                            @endif
                            @foreach (array_slice($mLeadCats, 0, 3) as $catKey)
                                <span class="lead-badge cat-{{ $catKey }}">{{ \App\Models\Lead::CATEGORIES[$catKey] ?? $catKey }}</span>
                            @endforeach
                        </div>
                    @endif

                    <div class="lm-mcard-meta">
                        <span>Agent: <strong>{{ $lead->agent->name ?? 'Unassigned' }}</strong></span>
                        <span>Follow-up: <strong class="lm-num">{{ $mFollowupText }}</strong></span>
                    </div>

                    @if (!empty($mServicesList) || !empty($lead->customer_remarks))
                        <div class="lm-mcard-notes">
                            @if (!empty($mServicesList))
                                <div class="d-flex flex-wrap gap-1 mb-1">
                                    @foreach (array_slice($mServicesList, 0, 3) as $srv)
                                        <span class="lead-service-tag bg-white/5 border border-white/10 rounded px-1.5 py-0.5 text-[11px]">{{ $srv }}</span>
                                    @endforeach
                                    @if (count($mServicesList) > 3)
                                        <span class="lead-service-tag bg-white/5 border border-white/10 rounded px-1.5 py-0.5 text-[11px]">+{{ count($mServicesList) - 3 }}</span>
                                    @endif
                                </div>
                            @endif
                            @if (!empty($lead->customer_remarks))
                                <div>{{ \Illuminate\Support\Str::limit(trim((string) $lead->customer_remarks), 110) }}</div>
                            @endif
                        </div>
                    @endif

                    <div class="lm-mcard-footer">
                        <div class="lm-mcard-status-row">
                            @if ($lead->needful_done === 'booked')
                                <span class="needful-done-badge needful-booked">
                                    <span>✅ Booked</span>
                                    <i class="bx bx-lock-alt" style="font-size: 11px;"></i>
                                </span>
                            @elseif ($isOrganicEditor)
                                <span class="needful-done-select {{ $lead->needful_done ? 'needful-' . $lead->needful_done : '' }}" style="cursor: default; display: inline-block; width: auto; max-width: none;">
                                    {{ $lead->whatsappTeamStatusLabel() }}
                                </span>
                            @else
                                @moduleEdit('leads')
                                    <select class="needful-done-select {{ $lead->needful_done ? 'needful-' . $lead->needful_done : '' }}"
                                        aria-label="Lead status for {{ $mCustomerName ?: $lead->phone }}"
                                        data-lead-id="{{ $lead->id }}"
                                        data-lead-label="{{ $mCustomerName ?: $lead->phone }}"
                                        data-previous="{{ $lead->needful_done }}"
                                        data-lost-reason="{{ $lead->lost_reason }}"
                                        data-disqualification-reason="{{ $lead->disqualification_reason }}"
                                        data-url="{{ route('leads.needful-done', $lead->id) }}">
                                        @if ($mIsOrganic)
                                            <option value="" {{ !$lead->needful_done ? 'selected' : '' }}>Pending</option>
                                            <option value="yes" {{ $lead->needful_done === 'yes' ? 'selected' : '' }}>Contacted</option>
                                        @else
                                            <option value="" {{ !$lead->needful_done ? 'selected' : '' }}>— Pending</option>
                                            @foreach (\App\Models\Lead::MANUAL_NEEDFUL_STATUSES as $key => $label)
                                                <option value="{{ $key }}" {{ $lead->needful_done === $key ? 'selected' : '' }}>{{ $label }}</option>
                                            @endforeach
                                        @endif
                                    </select>
                                @else
                                    <span class="needful-done-select {{ $lead->needful_done ? 'needful-' . $lead->needful_done : '' }}">
                                        {{ $lead->needful_done ? (\App\Models\Lead::NEEDFUL_STATUSES[$lead->needful_done] ?? $lead->needful_done) : '— Pending' }}
                                    </span>
                                @endmoduleEdit
                            @endif
                        </div>

                        <div class="lm-mcard-actions">
                            @if ($mDigits !== '')
                                <a href="tel:+{{ $mDigits }}" class="lm-mcard-action-btn is-call" aria-label="Call {{ $mCustomerName ?: $lead->phone }}">
                                    <i class="bx bx-phone"></i> Call
                                </a>
                                <button type="button" class="lm-mcard-action-btn is-wa" data-copy-phone="+{{ $mDigits }}" onclick="laleenCopyLeadPhone(this)" aria-label="Copy WhatsApp number for {{ $mCustomerName ?: $lead->phone }}">
                                    <i class="bx bxl-whatsapp"></i> <span>WhatsApp</span>
                                </button>
                            @endif

                            @if (!$isOrganicEditor)
                                @moduleEdit('leads')
                                    <button type="button"
                                        class="lm-mcard-action-btn"
                                        data-bs-toggle="modal"
                                        data-bs-target="#editLeadModal{{ $lead->id }}">
                                        <i class="bx bx-edit-alt"></i> Edit
                                    </button>
                                    <form action="{{ route('leads.destroy', $lead->id) }}" method="POST" class="m-0"
                                        onsubmit="return confirm('Are you sure you want to delete this lead?');">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="lm-mcard-action-btn is-danger" title="Delete Lead" aria-label="Delete Lead">
                                            <i class="bx bx-trash"></i>
                                        </button>
                                    </form>
                                @endmoduleEdit
                            @endif
                        </div>
                    </div>
                </article>
            @empty
                <div class="lm-empty-state" style="padding: 36px 16px !important;">
                    <p class="lm-empty-title">No leads found</p>
                    <p class="lm-empty-sub">Adjust your view or date filter, or add a new lead above.</p>
                </div>
            @endforelse
        </div>
    </div>
</div>
    <!--/ Lead Table Card -->

    @if ($canBulkDeleteLeads)
        <div class="modal fade lm-bulk-modal" id="bulkDeleteLeadsModal" tabindex="-1" aria-labelledby="bulkDeleteModalTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered modal-sm" style="max-width: 420px;">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="bulkDeleteModalTitle">Delete leads?</h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p class="mb-0" id="bulkDeleteModalCopy">This permanently removes the selected leads from Lead Management.</p>
                        <div class="mt-2 small text-danger d-none" id="bulkDeleteModalError" role="alert"></div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="lm-btn-outline" data-bs-dismiss="modal" id="cancelBulkDeleteLeadsBtn">Cancel</button>
                        <button type="button" class="lm-bulk-confirm-btn" id="confirmBulkDeleteLeadsBtn">Delete leads</button>
                    </div>
                </div>
            </div>
        </div>
    @endif

    {{-- Edit modals render here rather than inside the table body above: a <form>
         placed directly in <tbody> (before any <tr>) gets corrupted by the browser's
         table foster-parenting rules, which silently drops any hidden input added to
         it by JavaScript after page load. --}}
    @moduleEdit('leads')
        @if (!$isOrganicEditor)
            @php
                $renderedEditLeadIds = $leads->pluck('id')->all();
            @endphp
            @foreach ($leads as $lead)
                @include('leads.edit', ['lead' => $lead])
            @endforeach

            {{-- Render edit modals for unscheduled & pending-followup leads outside current filter so 1-click jump always works --}}
            @foreach ($unscheduledLeads->whereNotIn('id', $renderedEditLeadIds) as $lead)
                @php $renderedEditLeadIds[] = $lead->id; @endphp
                @include('leads.edit', ['lead' => $lead])
            @endforeach

            @foreach (($pendingFollowupModels ?? collect())->whereNotIn('id', $renderedEditLeadIds) as $lead)
                @php $renderedEditLeadIds[] = $lead->id; @endphp
                @include('leads.edit', ['lead' => $lead])
            @endforeach

            @include('leads.create')
        @endif

        @include('leads._social-lead-modal')

        @if (!$isOrganicEditor)
            @include('kpi.ads._lead-entry-modal', [
                'categories' => $adLeadCategories ?? \App\Models\AdLeadEntry::availableCategories(),
                'branches' => $adLeadBranches ?? \App\Models\AdLeadEntry::BRANCHES,
                'ajaxMode' => true,
            ])
            @include('kpi.ads._send-to-followups-modal')

            {{-- Compact Dark-Luxury Lost / Disqualified Reason Modal --}}
            <div class="modal fade" id="leadStatusReasonModal" tabindex="-1" aria-labelledby="leadStatusReasonTitle" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered lm-reason-dialog">
                    <div class="modal-content">
                        <div class="lm-reason-header">
                            <div>
                                <h5 class="lm-reason-title" id="leadStatusReasonTitle">Why was this lead lost?</h5>
                                <p class="lm-reason-sub" id="leadStatusReasonSub"></p>
                            </div>
                            <button type="button" class="lm-reason-close" data-bs-dismiss="modal" aria-label="Close">&times;</button>
                        </div>
                        <div class="lm-reason-body">
                            <div class="lm-reason-list" id="leadStatusReasonOptions" role="radiogroup" aria-labelledby="leadStatusReasonTitle"></div>
                            <div class="lm-reason-note-wrap d-none" id="leadStatusReasonNoteWrap">
                                <input type="text"
                                    id="leadStatusReasonNoteInput"
                                    class="lm-reason-note-input"
                                    maxlength="80"
                                    placeholder="Short note (optional)"
                                    autocomplete="off">
                            </div>
                            <div class="lm-reason-error d-none" id="leadStatusReasonError" role="alert"></div>
                        </div>
                        <div class="lm-reason-footer">
                            <button type="button" class="lm-reason-cancel" data-bs-dismiss="modal">Cancel</button>
                            <button type="button" class="lm-reason-submit" id="leadStatusReasonSaveBtn">Save</button>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Post-save confirmation toast for Ad Lead shortcut with 1-click Send to Follow-Ups --}}
            <div id="adLeadSavedToast" class="ad-lead-saved-toast d-none" role="status" aria-live="polite">
                <div class="d-flex align-items-start justify-content-between gap-2">
                    <div class="d-flex align-items-start gap-2">
                        <i class="bx bx-check-circle fs-5 mt-0.5" style="color: #8ea88a; flex-shrink: 0;"></i>
                        <div>
                            <div class="fw-semibold" style="font-size: 13.5px;" id="adLeadSavedToastTitle">Ad lead saved to Ad Leads Log.</div>
                            <div class="text-muted small mt-0.5" id="adLeadSavedToastMeta"></div>
                        </div>
                    </div>
                    <button type="button" class="btn-close btn-close-white btn-sm" id="adLeadSavedToastClose" aria-label="Close" style="opacity: 0.7;"></button>
                </div>
                <div class="d-flex align-items-center justify-content-between gap-2 flex-wrap mt-3 pt-2 border-top" style="border-color: rgba(255, 255, 255, 0.08) !important;">
                    <span class="small text-muted">Need to follow up later?</span>
                    <button type="button" class="ad-lead-saved-toast-btn" id="adLeadSavedToastSendBtn">
                        <i class="bx bx-send me-1"></i> Send to Follow-Ups
                    </button>
                </div>
            </div>
        @endif
    @endmoduleEdit

    <script>
        // Smart client linking: as the country code / phone number change in the
        // Add or any Edit modal, check the combined number against the clients
        // table and surface a match/new badge, auto-filling the customer name.
        (function() {
            let lookupTimer = null;

            function handlePhoneChange(el) {
                const form = el.closest('form');
                const matchBox = form.querySelector('.lead-client-match');
                const newBox = form.querySelector('.lead-client-new');
                const hiddenId = form.querySelector('.lead-customer-id-input');
                const nameInput = form.querySelector('.lead-customer-name');
                const countryCode = form.querySelector('.lead-country-code').value;
                const numberVal = form.querySelector('.lead-phone-number').value;
                // Match the server's normalization: Qatar (the default/legacy
                // convention every existing client record uses) stays
                // unprefixed; only a non-Qatar code is actually prepended.
                const digits = (countryCode !== '974' ? countryCode + numberVal : numberVal).replace(/\D/g, '');

                clearTimeout(lookupTimer);
                hiddenId.value = '';
                matchBox.classList.add('d-none');
                newBox.classList.add('d-none');

                if (numberVal.replace(/\D/g, '').length < 6) return;

                lookupTimer = setTimeout(() => {
                    fetch(`{{ route('customers.lookup') }}?phone=${encodeURIComponent(digits)}`)
                        .then(res => res.json())
                        .then(data => {
                            if (data.found) {
                                hiddenId.value = data.id;
                                if (nameInput && data.name) nameInput.value = data.name;
                                matchBox.querySelector('.lead-client-visits').textContent = data.visit_count;
                                matchBox.querySelector('.lead-client-visits-wrap')?.classList.remove('d-none');
                                const profileLink = matchBox.querySelector('.lead-client-profile-link');
                                if (profileLink) profileLink.href = data.profile_url;
                                matchBox.classList.remove('d-none');
                                newBox.classList.add('d-none');
                            } else {
                                newBox.classList.remove('d-none');
                                matchBox.classList.add('d-none');
                            }
                        })
                        .catch(() => {});
                }, 400);
            }

            document.addEventListener('input', function(e) {
                if (e.target.matches('.lead-phone-number')) handlePhoneChange(e.target);
            });
            document.addEventListener('change', function(e) {
                if (e.target.matches('.lead-country-code')) handlePhoneChange(e.target);
            });
        })();

        // Open the native calendar picker on any click inside the Next
        // Follow-up Date field (icon or text area alike) instead of making
        // staff hit the small calendar glyph precisely. Delegated on
        // document since the Edit modal is repeated once per lead row.
        document.addEventListener('click', function(e) {
            const dateInput = e.target.closest('.next-followup-date-input');
            if (dateInput && typeof dateInput.showPicker === 'function') {
                try {
                    dateInput.showPicker();
                } catch (err) {
                    // Ignored - e.g. browser blocks showPicker() outside a user gesture.
                }
            }
        });

        window.updateQuickFilterPillCounts = function(leadId, oldStatus, newStatus) {
            const bar = document.getElementById('leadQuickFilterBar');
            if (!bar) return;

            const idNum = Number(leadId);
            const closedStatuses = ['booked', 'no', 'disqualified'];
            const wasClosed = closedStatuses.includes(oldStatus);
            const isNowClosed = closedStatuses.includes(newStatus);
            const isPendingStatus = (val) => {
                const clean = String(val ?? '').trim().toLowerCase();
                return clean === '' || clean === 'pending';
            };
            const wasPending = isPendingStatus(oldStatus);
            const isNowPending = isPendingStatus(newStatus);

            let overdueIds = [];
            let unscheduledIds = [];
            try { overdueIds = JSON.parse(bar.dataset.overdueIds || '[]'); } catch (e) {}
            try { unscheduledIds = JSON.parse(bar.dataset.unscheduledIds || '[]'); } catch (e) {}

            const isOverdueLead = overdueIds.includes(idNum);

            const overdueEl = document.getElementById('overdueLeadsPillCount');
            if (overdueEl && isOverdueLead && wasPending !== isNowPending) {
                const cur = Math.max(0, (parseInt(overdueEl.textContent, 10) || 0) + (isNowPending ? 1 : -1));
                overdueEl.textContent = cur;
                overdueEl.classList.toggle('is-overdue-alert', cur > 0);
            }

            const unscheduledEl = document.getElementById('unscheduledLeadsPillCount');
            if (unscheduledEl && unscheduledIds.includes(idNum) && wasClosed !== isNowClosed) {
                const cur = Math.max(0, (parseInt(unscheduledEl.textContent, 10) || 0) + (isNowClosed ? -1 : 1));
                unscheduledEl.textContent = cur;
            }

            const bookedEl = document.getElementById('bookedLeadsPillCount');
            if (bookedEl) {
                const wasBooked = oldStatus === 'booked';
                const isNowBooked = newStatus === 'booked';
                if (wasBooked !== isNowBooked) {
                    const cur = Math.max(0, (parseInt(bookedEl.textContent, 10) || 0) + (isNowBooked ? 1 : -1));
                    bookedEl.textContent = cur;
                }
            }

            const bellWrap = document.getElementById('pendingFollowupsBellWrap');
            const bellDelta = isOverdueLead
                ? (wasPending !== isNowPending ? (isNowPending ? 1 : -1) : 0)
                : (wasClosed !== isNowClosed ? (isNowClosed ? -1 : 1) : 0);
            if (bellWrap && bellDelta !== 0) {
                let pendingIds = [];
                try { pendingIds = JSON.parse(bellWrap.dataset.pendingIds || '[]'); } catch (e) {}
                if (pendingIds.includes(idNum)) {
                    const bellCountEl = document.getElementById('pendingFollowupsBellCount');
                    const bellBtnEl = document.getElementById('pendingFollowupsBellBtn');
                    if (bellCountEl) {
                        const nextCount = Math.max(0, (parseInt(bellCountEl.textContent, 10) || 0) + bellDelta);
                        bellCountEl.textContent = nextCount;
                        bellCountEl.classList.toggle('has-pending', nextCount > 0);
                        bellCountEl.classList.toggle('is-clear', nextCount === 0);
                        if (bellBtnEl) {
                            bellBtnEl.classList.toggle('has-pending', nextCount > 0);
                            bellBtnEl.classList.toggle('is-clear', nextCount === 0);
                        }
                        const sidebarBadge = document.getElementById('sidebarLeadsFollowupBadge');
                        if (sidebarBadge) {
                            sidebarBadge.textContent = nextCount;
                            sidebarBadge.style.display = nextCount > 0 ? '' : 'none';
                        }
                    }
                    const summaryTag = document.getElementById('pendingFollowupsSummaryTag');
                    if (summaryTag) {
                        const match = summaryTag.textContent.match(/(\d+)\s*due today\s*[·•]\s*(\d+)\s*overdue/i);
                        if (match) {
                            const dueTodayNum = Math.max(0, parseInt(match[1], 10) + (isOverdueLead ? 0 : bellDelta));
                            const overdueNum = Math.max(0, parseInt(match[2], 10) + (isOverdueLead ? bellDelta : 0));
                            summaryTag.textContent = `${dueTodayNum} due today · ${overdueNum} overdue`;
                        }
                    }
                }
            }
        };

        // Inline "Needful Done" toggle straight from the leads table,
        // intercepting Lost ('no') and Disqualified ('disqualified') to capture structured reasons.
        (function initNeedfulDoneInlineFlow() {
            const LOST_REASONS = @json(\App\Models\Lead::LOST_REASONS);
            const DISQUALIFICATION_REASONS = @json(\App\Models\Lead::DISQUALIFICATION_REASONS);

            const modalEl = document.getElementById('leadStatusReasonModal');
            const titleEl = document.getElementById('leadStatusReasonTitle');
            const subEl = document.getElementById('leadStatusReasonSub');
            const optionsEl = document.getElementById('leadStatusReasonOptions');
            const noteWrapEl = document.getElementById('leadStatusReasonNoteWrap');
            const noteInputEl = document.getElementById('leadStatusReasonNoteInput');
            const errorEl = document.getElementById('leadStatusReasonError');
            const saveBtnEl = document.getElementById('leadStatusReasonSaveBtn');

            let activePending = null;
            let selectedReason = '';
            let committed = false;

            function syncRowClosedVisuals(select, nextVal) {
                const tbody = select.closest('tbody');
                if (tbody && tbody._x_dataStack && tbody._x_dataStack[0]) {
                    const closed = (nextVal === 'no' || nextVal === 'disqualified');
                    tbody._x_dataStack[0].isClosed = closed;
                    if (closed) tbody._x_dataStack[0].showAiPanel = false;
                }
            }

            function updateRowReasonLine(leadId, statusVal, lostReason, disqualificationReason) {
                const lineEl = document.querySelector(`[data-lead-reason-line="${leadId}"]`);
                if (!lineEl) return;
                if (statusVal === 'no' && lostReason) {
                    const text = `Lost: ${lostReason}`;
                    lineEl.textContent = text;
                    lineEl.title = text;
                    lineEl.classList.remove('d-none');
                } else if (statusVal === 'disqualified' && disqualificationReason) {
                    const text = `Disqualified: ${disqualificationReason}`;
                    lineEl.textContent = text;
                    lineEl.title = text;
                    lineEl.classList.remove('d-none');
                } else {
                    lineEl.textContent = '';
                    lineEl.title = '';
                    lineEl.classList.add('d-none');
                }
            }

            function submitStatusPatch(select, previous, nextVal, extraPayload = {}) {
                return fetch(select.dataset.url, {
                    method: 'PATCH',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': '{{ csrf_token() }}',
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify(Object.assign({ needful_done: nextVal }, extraPayload)),
                })
                    .then(async res => {
                        const data = await res.json().catch(() => ({}));
                        if (!res.ok) {
                            const msg = (data && data.errors && Object.values(data.errors).flat()[0])
                                || (data && data.message)
                                || 'Could not update lead status. Please try again.';
                            throw new Error(msg);
                        }
                        return data;
                    })
                    .then(data => {
                        select.classList.remove('needful-booked', 'needful-yes', 'needful-no', 'needful-disqualified');
                        if (nextVal) select.classList.add('needful-' + nextVal);
                        select.dataset.previous = nextVal;
                        select.dataset.lostReason = (data && data.lost_reason) ? data.lost_reason : '';
                        select.dataset.disqualificationReason = (data && data.disqualification_reason) ? data.disqualification_reason : '';
                        syncRowClosedVisuals(select, nextVal);

                        if (select.dataset.leadId) {
                            updateRowReasonLine(
                                select.dataset.leadId,
                                nextVal,
                                data ? data.lost_reason : null,
                                data ? data.disqualification_reason : null
                            );
                        }
                        if (select.dataset.leadId && typeof window.updateQuickFilterPillCounts === 'function') {
                            window.updateQuickFilterPillCounts(select.dataset.leadId, previous, nextVal);
                        }
                        if (select.dataset.leadId && data && data.inbound_qualification_status) {
                            const kpiPill = document.querySelector(`[data-kpi-pill-lead="${select.dataset.leadId}"]`);
                            if (kpiPill) {
                                kpiPill.classList.remove('is-pending', 'is-qualified', 'is-disqualified');
                                if (data.inbound_qualification_status === 'qualified') {
                                    kpiPill.classList.add('is-qualified');
                                    kpiPill.textContent = 'Qualified';
                                } else if (data.inbound_qualification_status === 'disqualified') {
                                    kpiPill.classList.add('is-disqualified');
                                    kpiPill.textContent = 'Disqualified';
                                } else {
                                    kpiPill.classList.add('is-pending');
                                    kpiPill.textContent = 'Pending WA';
                                }
                            }
                        }
                        return data;
                    });
            }

            function renderReasonOptions(reasons, isLostMode, preselected = '') {
                if (!optionsEl) return;
                optionsEl.innerHTML = '';
                selectedReason = preselected;

                reasons.forEach(reason => {
                    const btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'lm-reason-option' + (selectedReason === reason ? ' is-selected' : '');
                    btn.setAttribute('role', 'radio');
                    btn.setAttribute('aria-checked', selectedReason === reason ? 'true' : 'false');
                    btn.dataset.reasonValue = reason;
                    btn.innerHTML = `<span class="lm-reason-dot" aria-hidden="true"></span><span></span>`;
                    btn.querySelector('span:last-child').textContent = reason;

                    btn.addEventListener('click', () => {
                        selectedReason = reason;
                        optionsEl.querySelectorAll('.lm-reason-option').forEach(item => {
                            const active = item === btn;
                            item.classList.toggle('is-selected', active);
                            item.setAttribute('aria-checked', active ? 'true' : 'false');
                        });
                        if (errorEl) {
                            errorEl.classList.add('d-none');
                            errorEl.textContent = '';
                        }
                        if (noteWrapEl) {
                            const showNote = isLostMode && reason === 'Other';
                            noteWrapEl.classList.toggle('d-none', !showNote);
                            if (showNote && noteInputEl) {
                                noteInputEl.focus();
                            }
                        }
                        if (saveBtnEl) {
                            saveBtnEl.disabled = isLostMode && !selectedReason;
                        }
                    });

                    optionsEl.appendChild(btn);
                });

                if (noteWrapEl) {
                    noteWrapEl.classList.toggle('d-none', !(isLostMode && selectedReason === 'Other'));
                }
                if (saveBtnEl) {
                    saveBtnEl.disabled = isLostMode && !selectedReason;
                }
            }

            function openReasonModal(select, previous, nextVal) {
                if (!modalEl || typeof bootstrap === 'undefined' || !bootstrap.Modal) {
                    select.value = previous;
                    return;
                }

                const isLostMode = nextVal === 'no';
                activePending = { select, previous, nextVal, isLostMode };
                committed = false;

                if (titleEl) {
                    titleEl.textContent = isLostMode ? 'Why was this lead lost?' : 'Disqualification reason';
                }
                if (subEl) {
                    const label = select.dataset.leadLabel || 'Selected lead';
                    subEl.textContent = isLostMode
                        ? `${label} · Select a reason before marking as Lost.`
                        : `${label} · Optional reason for invalid or spam leads.`;
                }
                if (saveBtnEl) {
                    saveBtnEl.textContent = isLostMode ? 'Save as Lost' : 'Save as Disqualified';
                }
                if (noteInputEl) {
                    noteInputEl.value = '';
                }
                if (errorEl) {
                    errorEl.textContent = '';
                    errorEl.classList.add('d-none');
                }

                let existing = isLostMode
                    ? (select.dataset.lostReason || '')
                    : (select.dataset.disqualificationReason || '');
                if (isLostMode && existing.startsWith('Other: ')) {
                    if (noteInputEl) noteInputEl.value = existing.slice(7);
                    existing = 'Other';
                }

                renderReasonOptions(
                    isLostMode ? LOST_REASONS : DISQUALIFICATION_REASONS,
                    isLostMode,
                    existing
                );

                bootstrap.Modal.getOrCreateInstance(modalEl).show();
            }

            if (modalEl) {
                modalEl.addEventListener('hidden.bs.modal', () => {
                    if (activePending && !committed) {
                        activePending.select.value = activePending.previous;
                        syncRowClosedVisuals(activePending.select, activePending.previous);
                    }
                    activePending = null;
                    committed = false;
                });
            }

            if (saveBtnEl) {
                saveBtnEl.addEventListener('click', () => {
                    if (!activePending) return;
                    const { select, previous, nextVal, isLostMode } = activePending;

                    if (isLostMode && !selectedReason) {
                        if (errorEl) {
                            errorEl.textContent = 'Please select a lost reason.';
                            errorEl.classList.remove('d-none');
                        }
                        return;
                    }

                    const payload = isLostMode
                        ? {
                            lost_reason: selectedReason,
                            lost_reason_note: selectedReason === 'Other' && noteInputEl ? noteInputEl.value.trim() : '',
                        }
                        : {
                            disqualification_reason: selectedReason || '',
                        };

                    saveBtnEl.disabled = true;
                    submitStatusPatch(select, previous, nextVal, payload)
                        .then(() => {
                            committed = true;
                            bootstrap.Modal.getOrCreateInstance(modalEl).hide();
                        })
                        .catch(err => {
                            if (errorEl) {
                                errorEl.textContent = err.message || 'Could not save reason. Please try again.';
                                errorEl.classList.remove('d-none');
                            }
                        })
                        .finally(() => {
                            saveBtnEl.disabled = false;
                        });
                });
            }

            document.addEventListener('change', function(e) {
                if (!e.target.matches('.needful-done-select')) return;

                const select = e.target;
                const previous = select.dataset.previous ?? '';
                const nextVal = select.value;

                if (nextVal === 'no' || nextVal === 'disqualified') {
                    openReasonModal(select, previous, nextVal);
                    return;
                }

                submitStatusPatch(select, previous, nextVal).catch(err => {
                    select.value = previous;
                    syncRowClosedVisuals(select, previous);
                    alert(err.message || 'Could not update lead status. Please try again.');
                });
            });
        })();

        // Sync Lost Reason / Disqualification Reason fields inside Edit Lead modals
        document.addEventListener('change', function(e) {
            if (e.target.matches('.js-edit-lead-status')) {
                const form = e.target.closest('form');
                if (!form) return;
                const val = e.target.value;
                const lostWrap = form.querySelector('.js-edit-lost-reason-wrap');
                const lostSel = form.querySelector('.js-edit-lost-reason-select');
                const lostNoteWrap = form.querySelector('.js-edit-lost-note-wrap');
                const disqWrap = form.querySelector('.js-edit-disq-reason-wrap');
                const followupInput = form.querySelector('.next-followup-date-input');

                if (lostWrap) lostWrap.classList.toggle('d-none', val !== 'no');
                if (lostSel) lostSel.required = (val === 'no');
                if (followupInput) followupInput.required = (val !== 'no' && val !== 'disqualified');
                if (lostNoteWrap) {
                    const showOther = val === 'no' && lostSel && lostSel.value === 'Other';
                    lostNoteWrap.classList.toggle('d-none', !showOther);
                }
                if (disqWrap) disqWrap.classList.toggle('d-none', val !== 'disqualified');
            }

            if (e.target.matches('.js-edit-lost-reason-select')) {
                const form = e.target.closest('form');
                if (!form) return;
                const lostNoteWrap = form.querySelector('.js-edit-lost-note-wrap');
                if (lostNoteWrap) {
                    lostNoteWrap.classList.toggle('d-none', e.target.value !== 'Other');
                }
            }
        });

        window.openPendingFollowupLead = function(leadId) {
            const rowEl = document.getElementById('leadRow' + leadId);
            const modalEl = document.getElementById('editLeadModal' + leadId);

            if (rowEl) {
                rowEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
                rowEl.classList.add('lead-row-highlight');
                setTimeout(() => rowEl.classList.remove('lead-row-highlight'), 2400);
            }

            if (modalEl && typeof bootstrap !== 'undefined' && bootstrap.Modal) {
                bootstrap.Modal.getOrCreateInstance(modalEl).show();
                return;
            }

            if (!rowEl) {
                window.location.href = "{{ route('leads.index', ['alert_filter' => 'pending_followups']) }}&focus_lead=" + encodeURIComponent(leadId);
            }
        };

        document.addEventListener('DOMContentLoaded', function() {
            const params = new URLSearchParams(window.location.search);
            const focusId = params.get('focus_lead');
            if (focusId) {
                window.openPendingFollowupLead(focusId);
            }

            const highlightId = params.get('highlight_lead');
            if (highlightId) {
                const rowEl = document.getElementById('leadRow' + highlightId);
                if (rowEl) {
                    rowEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    rowEl.classList.add('lead-row-highlight');
                    setTimeout(() => rowEl.classList.remove('lead-row-highlight'), 2800);
                }
            }
        });

        // Post-save toast & 1-click "Send to Follow-Ups" wiring for the "+ Add Ad Lead" shortcut
        (function initAdLeadShortcutToast() {
            const toastEl = document.getElementById('adLeadSavedToast');
            const titleEl = document.getElementById('adLeadSavedToastTitle');
            const metaEl = document.getElementById('adLeadSavedToastMeta');
            const sendBtn = document.getElementById('adLeadSavedToastSendBtn');
            const closeBtn = document.getElementById('adLeadSavedToastClose');

            if (!toastEl) return;

            let latestSavedPayload = null;
            let autoHideTimer = null;

            function hideToast() {
                toastEl.classList.add('d-none');
                if (autoHideTimer) {
                    clearTimeout(autoHideTimer);
                    autoHideTimer = null;
                }
            }

            function showToast(payload) {
                latestSavedPayload = payload || null;
                if (titleEl) {
                    titleEl.textContent = (payload && payload.message) ? payload.message : 'Ad lead saved to Ad Leads Log.';
                }
                if (metaEl && payload && payload.entry) {
                    const parts = [payload.entry.customer_name, payload.entry.phone, payload.entry.category].filter(Boolean);
                    metaEl.textContent = parts.join(' · ');
                }
                toastEl.classList.remove('d-none');

                if (autoHideTimer) clearTimeout(autoHideTimer);
                autoHideTimer = setTimeout(hideToast, 15000);
            }

            window.addEventListener('ad-lead-saved', function (ev) {
                showToast(ev.detail || {});
            });

            if (closeBtn) {
                closeBtn.addEventListener('click', hideToast);
            }

            if (sendBtn) {
                sendBtn.addEventListener('click', function () {
                    if (!latestSavedPayload || !latestSavedPayload.entry || !latestSavedPayload.send_to_followups_url) {
                        return;
                    }
                    if (autoHideTimer) {
                        clearTimeout(autoHideTimer);
                        autoHideTimer = null;
                    }
                    if (typeof window.openSendToFollowUpsModal === 'function') {
                        window.openSendToFollowUpsModal({
                            entry: latestSavedPayload.entry,
                            sendUrl: latestSavedPayload.send_to_followups_url,
                            onSuccess: function (syncData) {
                                hideToast();
                                const targetUrl = new URL('{{ route('leads.index') }}', window.location.origin);
                                if (syncData && syncData.follow_up_date) {
                                    targetUrl.searchParams.set('followup_date', syncData.follow_up_date);
                                } else {
                                    targetUrl.searchParams.set('tab', 'all');
                                }
                                if (syncData && syncData.lead_id) {
                                    targetUrl.searchParams.set('highlight_lead', String(syncData.lead_id));
                                }
                                window.location.href = targetUrl.toString();
                            },
                        });
                    }
                });
            }
        })();

        @if ($canBulkDeleteLeads)
        (function initAdminBulkLeadDelete() {
            const headerCheckbox = document.getElementById('selectAllLeadsCheckbox');
            const rowCheckboxes = Array.from(document.querySelectorAll('.lm-lead-row-checkbox'));
            const bulkBar = document.getElementById('leadsBulkActionBar');
            const countLabel = document.getElementById('leadsBulkSelectedCount');
            const selectAllBanner = document.getElementById('leadsBulkSelectAllBanner');
            const selectAllCopy = document.getElementById('leadsBulkSelectAllCopy');
            const selectAllBtn = document.getElementById('leadsBulkSelectAllFilteredBtn');
            const clearBtn = document.getElementById('leadsBulkClearBtn');
            const openDeleteBtn = document.getElementById('leadsBulkDeleteBtn');

            const modalEl = document.getElementById('bulkDeleteLeadsModal');
            const modalTitle = document.getElementById('bulkDeleteModalTitle');
            const modalCopy = document.getElementById('bulkDeleteModalCopy');
            const modalError = document.getElementById('bulkDeleteModalError');
            const cancelBtn = document.getElementById('cancelBulkDeleteLeadsBtn');
            const confirmBtn = document.getElementById('confirmBulkDeleteLeadsBtn');

            if (!headerCheckbox || !bulkBar) return;

            const totalFilteredCount = {{ $totalFilteredLeadsCount }};
            const visibleCount = rowCheckboxes.length;
            const bulkDestroyUrl = @json(route('leads.bulk-destroy'));

            const selectedIds = new Set();
            const excludedIds = new Set();
            let selectAllFiltered = false;
            let lastClickedIndex = null;
            let isSubmitting = false;

            function getEffectiveSelectedCount() {
                if (selectAllFiltered) {
                    return Math.max(0, totalFilteredCount - excludedIds.size);
                }
                return selectedIds.size;
            }

            function collectActiveFiltersFromUrl() {
                const params = new URLSearchParams(window.location.search);
                const payload = {};
                params.forEach((value, key) => {
                    if (key === 'focus_lead' || key === 'highlight_lead' || key === 'page') return;
                    if (key.endsWith('[]')) {
                        const cleanKey = key.slice(0, -2);
                        if (!Array.isArray(payload[cleanKey])) payload[cleanKey] = [];
                        payload[cleanKey].push(value);
                    } else if (Object.prototype.hasOwnProperty.call(payload, key)) {
                        if (!Array.isArray(payload[key])) payload[key] = [payload[key]];
                        payload[key].push(value);
                    } else {
                        payload[key] = value;
                    }
                });
                return payload;
            }

            function syncUi() {
                let checkedVisibleCount = 0;

                rowCheckboxes.forEach((cb) => {
                    const id = Number(cb.dataset.leadId);
                    const isChecked = selectAllFiltered ? !excludedIds.has(id) : selectedIds.has(id);
                    cb.checked = isChecked;
                    if (isChecked) checkedVisibleCount++;

                    const row = cb.closest('tr');
                    if (row) {
                        row.classList.toggle('is-bulk-selected', isChecked);
                    }
                });

                const effectiveCount = getEffectiveSelectedCount();

                if (visibleCount === 0 || effectiveCount === 0) {
                    headerCheckbox.checked = false;
                    headerCheckbox.indeterminate = false;
                } else if (checkedVisibleCount === visibleCount && (!selectAllFiltered || excludedIds.size === 0)) {
                    headerCheckbox.checked = true;
                    headerCheckbox.indeterminate = false;
                } else {
                    headerCheckbox.checked = false;
                    headerCheckbox.indeterminate = true;
                }

                if (effectiveCount > 0) {
                    countLabel.textContent = `${effectiveCount.toLocaleString()} selected`;
                    if (bulkBar.hidden) {
                        bulkBar.hidden = false;
                        requestAnimationFrame(() => bulkBar.classList.add('is-visible'));
                    } else {
                        bulkBar.classList.add('is-visible');
                    }
                } else {
                    bulkBar.classList.remove('is-visible');
                    bulkBar.hidden = true;
                }

                if (selectAllBanner && selectAllCopy && selectAllBtn) {
                    const isPaginatedView = totalFilteredCount > visibleCount && visibleCount > 0;
                    if (isPaginatedView && selectAllFiltered) {
                        selectAllBanner.hidden = false;
                        selectAllCopy.textContent = excludedIds.size > 0
                            ? `All ${totalFilteredCount.toLocaleString()} leads in this view selected (${excludedIds.size.toLocaleString()} excluded).`
                            : `All ${totalFilteredCount.toLocaleString()} leads in this view selected.`;
                        selectAllBtn.textContent = 'Select only this page';
                    } else if (isPaginatedView && checkedVisibleCount === visibleCount) {
                        selectAllBanner.hidden = false;
                        selectAllCopy.textContent = `All ${visibleCount.toLocaleString()} leads on this page selected.`;
                        selectAllBtn.textContent = `Select all ${totalFilteredCount.toLocaleString()} leads in this view`;
                    } else {
                        selectAllBanner.hidden = true;
                    }
                }
            }

            function clearSelection() {
                selectedIds.clear();
                excludedIds.clear();
                selectAllFiltered = false;
                lastClickedIndex = null;
                syncUi();
            }

            headerCheckbox.addEventListener('change', function () {
                if (headerCheckbox.checked) {
                    selectAllFiltered = false;
                    excludedIds.clear();
                    rowCheckboxes.forEach((cb) => selectedIds.add(Number(cb.dataset.leadId)));
                } else {
                    clearSelection();
                    return;
                }
                lastClickedIndex = null;
                syncUi();
            });

            rowCheckboxes.forEach((cb, index) => {
                cb.addEventListener('click', function (event) {
                    event.stopPropagation();
                    const targetChecked = cb.checked;

                    const indicesToApply = [];
                    if (event.shiftKey && lastClickedIndex !== null && lastClickedIndex !== index) {
                        const start = Math.min(lastClickedIndex, index);
                        const end = Math.max(lastClickedIndex, index);
                        for (let i = start; i <= end; i++) {
                            indicesToApply.push(i);
                        }
                    } else {
                        indicesToApply.push(index);
                    }

                    indicesToApply.forEach((i) => {
                        const id = Number(rowCheckboxes[i].dataset.leadId);
                        if (selectAllFiltered) {
                            if (targetChecked) {
                                excludedIds.delete(id);
                            } else {
                                excludedIds.add(id);
                            }
                        } else {
                            if (targetChecked) {
                                selectedIds.add(id);
                            } else {
                                selectedIds.delete(id);
                            }
                        }
                    });

                    if (selectAllFiltered && getEffectiveSelectedCount() === 0) {
                        selectAllFiltered = false;
                        excludedIds.clear();
                    }

                    lastClickedIndex = index;
                    syncUi();
                });
            });

            if (selectAllBtn) {
                selectAllBtn.addEventListener('click', function () {
                    if (selectAllFiltered) {
                        selectAllFiltered = false;
                        excludedIds.clear();
                        selectedIds.clear();
                        rowCheckboxes.forEach((cb) => selectedIds.add(Number(cb.dataset.leadId)));
                    } else {
                        selectAllFiltered = true;
                        excludedIds.clear();
                    }
                    syncUi();
                });
            }

            if (clearBtn) {
                clearBtn.addEventListener('click', clearSelection);
            }

            if (openDeleteBtn && modalEl) {
                openDeleteBtn.addEventListener('click', function () {
                    const count = getEffectiveSelectedCount();
                    if (count <= 0) return;

                    const noun = count === 1 ? 'lead' : 'leads';
                    if (modalTitle) {
                        modalTitle.textContent = `Delete ${count.toLocaleString()} ${noun}?`;
                    }
                    if (modalCopy) {
                        modalCopy.textContent = count === 1
                            ? 'This permanently removes the selected lead from Lead Management.'
                            : 'This permanently removes the selected leads from Lead Management.';
                    }
                    if (confirmBtn) {
                        confirmBtn.textContent = `Delete ${count.toLocaleString()} ${noun}`;
                        confirmBtn.disabled = false;
                    }
                    if (cancelBtn) {
                        cancelBtn.disabled = false;
                    }
                    if (modalError) {
                        modalError.textContent = '';
                        modalError.classList.add('d-none');
                    }

                    bootstrap.Modal.getOrCreateInstance(modalEl).show();
                });
            }

            if (confirmBtn) {
                confirmBtn.addEventListener('click', async function () {
                    if (isSubmitting) return;
                    const count = getEffectiveSelectedCount();
                    if (count <= 0) return;

                    isSubmitting = true;
                    const noun = count === 1 ? 'lead' : 'leads';
                    confirmBtn.disabled = true;
                    if (cancelBtn) cancelBtn.disabled = true;
                    confirmBtn.innerHTML = '<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span><span>Deleting...</span>';
                    if (modalError) {
                        modalError.textContent = '';
                        modalError.classList.add('d-none');
                    }

                    const payload = selectAllFiltered
                        ? Object.assign(collectActiveFiltersFromUrl(), {
                            select_all_filtered: true,
                            excluded_ids: Array.from(excludedIds),
                        })
                        : { ids: Array.from(selectedIds) };

                    const csrfToken = (window.LaleenCsrf && typeof window.LaleenCsrf.getToken === 'function')
                        ? window.LaleenCsrf.getToken()
                        : (document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || @json(csrf_token()));

                    try {
                        const response = await fetch(bulkDestroyUrl, {
                            method: 'DELETE',
                            headers: {
                                'Content-Type': 'application/json',
                                'Accept': 'application/json',
                                'X-Requested-With': 'XMLHttpRequest',
                                'X-CSRF-TOKEN': csrfToken,
                            },
                            body: JSON.stringify(payload),
                        });

                        const data = await response.json().catch(() => ({}));
                        if (!response.ok || !data.success) {
                            const errMsg = data.message
                                || (data.errors && data.errors.ids && data.errors.ids[0])
                                || 'Could not delete the selected leads. Please try again.';
                            throw new Error(errMsg);
                        }

                        if (modalEl) {
                            bootstrap.Modal.getOrCreateInstance(modalEl).hide();
                        }
                        window.location.reload();
                    } catch (err) {
                        isSubmitting = false;
                        confirmBtn.disabled = false;
                        if (cancelBtn) cancelBtn.disabled = false;
                        confirmBtn.textContent = `Delete ${count.toLocaleString()} ${noun}`;
                        if (modalError) {
                            modalError.textContent = err && err.message ? err.message : 'Network error while deleting leads.';
                            modalError.classList.remove('d-none');
                        }
                    }
                });
            }
        })();
        @endif

        function toggleLeadAlertAccordion(headerEl) {
            const body = headerEl.nextElementSibling;
            const chevron = headerEl.querySelector('.kpi-alert-chevron');
            const isOpening = body.style.display === 'none';
            body.style.display = isOpening ? 'block' : 'none';
            chevron.classList.toggle('is-open', isOpening);
        }

        function laleenCopyLeadPhone(btn) {
            const phone = btn && btn.dataset ? (btn.dataset.copyPhone || '') : '';
            if (!phone) return;
            const labelEl = btn.querySelector('span');
            const orig = labelEl ? labelEl.textContent : '';
            const finish = function() {
                if (labelEl) {
                    labelEl.textContent = 'Copied!';
                    setTimeout(function() { labelEl.textContent = orig || 'WhatsApp'; }, 1800);
                }
            };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(phone).then(finish).catch(function() {
                    const ta = document.createElement('textarea');
                    ta.value = phone;
                    ta.style.position = 'fixed';
                    ta.style.opacity = '0';
                    document.body.appendChild(ta);
                    ta.select();
                    try { document.execCommand('copy'); } catch (e) {}
                    document.body.removeChild(ta);
                    finish();
                });
            } else {
                const ta = document.createElement('textarea');
                ta.value = phone;
                ta.style.position = 'fixed';
                ta.style.opacity = '0';
                document.body.appendChild(ta);
                ta.select();
                try { document.execCommand('copy'); } catch (e) {}
                document.body.removeChild(ta);
                finish();
            }
        }
    </script>


    @if (session('existing_lead_id'))
        <script>
            document.addEventListener('DOMContentLoaded', function() {
                let modalId = 'editLeadModal{{ session('existing_lead_id') }}';
                let modalEl = document.getElementById(modalId);

                if (modalEl) {
                    let modal = new bootstrap.Modal(modalEl);
                    modal.show();

                    // Optional: scroll to modal for better UX
                    modalEl.scrollIntoView({
                        behavior: 'smooth',
                        block: 'center'
                    });
                }
            });
        </script>
    @endif

@endsection

@section('scripts')
    <script>
        $(document).ready(function() {
            $('.leads-multiselect').select2({
                width: '100%',
                allowClear: true,
                closeOnSelect: false,
            });
        });
    </script>
@endsection
