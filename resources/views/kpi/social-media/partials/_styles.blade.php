<style>
    /* =========================================================================
       Laleen Minimalist Social Media KPIs — Dark-Luxury Design System
       ========================================================================= */
    .sm-canvas {
        max-width: 1120px;
        margin: 0 auto;
        padding: 8px 4px 56px;
        color: #f8efe6;
    }

    .sm-num {
        font-variant-numeric: tabular-nums;
    }

    /* ---- Top Header (Single Compact Row) ---- */
    .sm-header {
        display: flex;
        justify-content: space-between;
        align-items: flex-end;
        flex-wrap: wrap;
        gap: 20px;
        margin-bottom: 28px;
    }

    .sm-back-link {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        font-size: 0.78rem;
        font-weight: 500;
        color: #9c857d;
        text-decoration: none;
        margin-bottom: 8px;
        transition: color 0.16s ease;
    }

    .sm-back-link:hover {
        color: #e5b8a8;
    }

    .sm-display-title {
        font-family: 'Playfair Display', Georgia, serif;
        font-size: 1.9rem;
        font-weight: 600;
        letter-spacing: -0.015em;
        line-height: 1.18;
        color: #f8efe6;
        margin: 0;
    }

    .sm-subtitle {
        font-size: 0.84rem;
        color: #9c857d;
        margin: 6px 0 0;
        line-height: 1.45;
    }

    .sm-header-actions {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 10px;
    }

    /* ---- Controls & Buttons ---- */
    .sm-control {
        background-color: #160f13 !important;
        border: 1px solid rgba(229, 184, 168, 0.18) !important;
        color: #f8efe6 !important;
        border-radius: 10px !important;
        font-size: 0.83rem !important;
        padding: 8px 12px !important;
        transition: border-color 0.16s ease, box-shadow 0.16s ease;
    }

    .sm-control:focus {
        border-color: #d98f83 !important;
        box-shadow: 0 0 0 2px rgba(217, 143, 131, 0.18) !important;
        outline: none !important;
    }

    .sm-control-compact {
        height: 38px;
        padding: 0 12px !important;
    }

    .sm-btn-primary {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
        height: 38px;
        padding: 0 16px;
        border-radius: 10px;
        border: none;
        background: linear-gradient(135deg, #df998d 0%, #c67b6f 100%);
        color: #160f13 !important;
        font-size: 0.82rem;
        font-weight: 600;
        text-decoration: none;
        cursor: pointer;
        transition: transform 0.14s ease, filter 0.14s ease;
        white-space: nowrap;
    }

    .sm-btn-primary:hover {
        filter: brightness(1.06);
        transform: translateY(-1px);
    }

    .sm-btn-ghost {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
        height: 38px;
        padding: 0 15px;
        border-radius: 10px;
        border: 1px solid rgba(229, 184, 168, 0.2);
        background: rgba(255, 255, 255, 0.025);
        color: #e5b8a8 !important;
        font-size: 0.82rem;
        font-weight: 500;
        text-decoration: none;
        cursor: pointer;
        transition: background 0.16s ease, border-color 0.16s ease;
        white-space: nowrap;
    }

    .sm-btn-ghost:hover {
        background: rgba(229, 184, 168, 0.1);
        border-color: rgba(229, 184, 168, 0.36);
        color: #f8efe6 !important;
    }

    /* ---- Overall Score Strip (Level 1 Hub) ---- */
    .sm-score-banner {
        background: linear-gradient(180deg, rgba(33, 21, 26, 0.92) 0%, rgba(20, 13, 17, 0.96) 100%);
        border: 1px solid rgba(229, 184, 168, 0.13);
        border-radius: 18px;
        padding: 24px 28px;
        margin-bottom: 28px;
    }

    .sm-score-row {
        display: flex;
        justify-content: space-between;
        align-items: baseline;
        flex-wrap: wrap;
        gap: 14px;
    }

    .sm-score-left {
        display: flex;
        align-items: baseline;
        flex-wrap: wrap;
        gap: 10px;
    }

    .sm-score-value {
        font-size: 2.35rem;
        font-weight: 700;
        line-height: 1;
        letter-spacing: -0.02em;
        color: #f8efe6;
    }

    .sm-score-denom {
        font-size: 0.96rem;
        font-weight: 500;
        color: #9c857d;
    }

    .sm-score-note {
        font-size: 0.81rem;
        color: #9c857d;
    }

    .sm-band-pill {
        display: inline-flex;
        align-items: center;
        font-size: 0.72rem;
        font-weight: 600;
        letter-spacing: 0.02em;
        padding: 4px 11px;
        border-radius: 999px;
        vertical-align: middle;
    }

    .sm-band-emerald {
        background: rgba(52, 211, 153, 0.12);
        border: 1px solid rgba(52, 211, 153, 0.32);
        color: #6ee7b7;
    }

    .sm-band-amber {
        background: rgba(245, 158, 11, 0.12);
        border: 1px solid rgba(245, 158, 11, 0.32);
        color: #fcd34d;
    }

    .sm-band-rose {
        background: rgba(251, 113, 133, 0.12);
        border: 1px solid rgba(251, 113, 133, 0.32);
        color: #fda4af;
    }

    /* ---- Thin Progress Track ---- */
    .sm-progress-track {
        width: 100%;
        height: 4px;
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.06);
        overflow: hidden;
    }

    .sm-progress-fill {
        height: 100%;
        border-radius: 999px;
        transition: width 0.25s ease;
    }

    .sm-fill-emerald { background: linear-gradient(90deg, #34d399, #6ee7b7); }
    .sm-fill-amber { background: linear-gradient(90deg, #d4a373, #f59e0b); }
    .sm-fill-rose { background: linear-gradient(90deg, #d98f83, #fb7185); }
    .sm-fill-neutral { background: linear-gradient(90deg, #c9a66b, #e5b8a8); opacity: 0.7; }

    /* ---- Relaxed 1 / 2 / 3 Column Workspace Cards Grid (Content Hub) ---- */
    .sm-hub-grid {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 24px;
        align-items: stretch;
    }

    @media (max-width: 1099px) {
        .sm-hub-grid {
            grid-template-columns: repeat(2, minmax(0, 1fr));
        }
    }

    @media (max-width: 767px) {
        .sm-hub-grid {
            grid-template-columns: 1fr;
            gap: 18px;
        }
    }

    .sm-ws-card {
        display: flex;
        flex-direction: column;
        justify-content: space-between;
        height: 100%;
        text-decoration: none;
        background: linear-gradient(180deg, rgba(34, 22, 27, 0.92) 0%, rgba(21, 14, 18, 0.96) 100%);
        border: 1px solid rgba(229, 184, 168, 0.14);
        border-radius: 16px;
        padding: 24px 26px;
        color: #f8efe6;
        transition: border-color 0.2s ease, transform 0.2s ease, box-shadow 0.2s ease;
    }

    .sm-ws-card:hover {
        border-color: rgba(229, 184, 168, 0.42);
        transform: translateY(-3px);
        box-shadow: 0 14px 32px rgba(0, 0, 0, 0.34);
        color: #f8efe6;
    }

    .sm-ws-icon {
        width: 44px;
        height: 44px;
        border-radius: 12px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 1.25rem;
        color: #e5b8a8;
        background: rgba(217, 143, 131, 0.12);
        border: 1px solid rgba(229, 184, 168, 0.2);
        margin-bottom: 16px;
    }

    .sm-ws-title {
        font-size: 1.04rem;
        font-weight: 600;
        color: #f8efe6;
        margin: 0;
        line-height: 1.3;
    }

    .sm-ws-desc {
        font-size: 0.81rem;
        color: #9c857d;
        margin: 8px 0 0;
        line-height: 1.5;
    }

    .sm-ws-footer {
        margin-top: 22px;
        padding-top: 14px;
        border-top: 1px solid rgba(255, 255, 255, 0.06);
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 12px;
        font-size: 0.77rem;
        color: #b8a29a;
    }

    .sm-card-open {
        display: inline-flex;
        align-items: center;
        gap: 3px;
        font-weight: 600;
        color: #b8a29a;
        white-space: nowrap;
        transition: color 0.16s ease, transform 0.16s ease;
    }

    .sm-ws-card:hover .sm-card-open {
        color: #e5b8a8;
        transform: translateX(3px);
    }

    /* ---- Level 2: Single-Row Minimal Stat Strip (Zero Nesting) ---- */
    .sm-stat-strip {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        background: linear-gradient(180deg, rgba(33, 21, 26, 0.9) 0%, rgba(20, 13, 17, 0.95) 100%);
        border: 1px solid rgba(229, 184, 168, 0.13);
        border-radius: 16px;
        margin-bottom: 24px;
        overflow: hidden;
    }

    .sm-stat-cell {
        padding: 20px 24px;
        border-right: 1px solid rgba(255, 255, 255, 0.06);
    }

    .sm-stat-cell:last-child {
        border-right: none;
    }

    .sm-stat-label {
        font-size: 0.7rem;
        font-weight: 600;
        letter-spacing: 0.07em;
        text-transform: uppercase;
        color: #9c857d;
    }

    .sm-stat-value {
        font-size: 1.55rem;
        font-weight: 700;
        line-height: 1.2;
        color: #f8efe6;
        margin-top: 6px;
    }

    .sm-stat-value small {
        font-size: 0.88rem;
        font-weight: 500;
        color: #9c857d;
    }

    .sm-stat-sub {
        font-size: 0.76rem;
        color: #9c857d;
        margin-top: 4px;
    }

    @media (max-width: 767px) {
        .sm-stat-strip {
            grid-template-columns: 1fr;
        }
        .sm-stat-cell {
            border-right: none;
            border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        }
        .sm-stat-cell:last-child {
            border-bottom: none;
        }
    }

    /* ---- Level 2: Clean Data Table Surface ---- */
    .sm-table-surface {
        background: linear-gradient(180deg, rgba(33, 21, 26, 0.88) 0%, rgba(20, 13, 17, 0.95) 100%);
        border: 1px solid rgba(229, 184, 168, 0.13);
        border-radius: 18px;
        overflow: hidden;
    }

    .sm-toolbar {
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 12px;
        padding: 16px 22px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
    }

    .sm-filter-group {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 6px;
    }

    .sm-filter-pill {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 5px 13px;
        border-radius: 999px;
        font-size: 0.77rem;
        font-weight: 500;
        color: #9c857d;
        text-decoration: none;
        border: 1px solid transparent;
        transition: all 0.15s ease;
    }

    .sm-filter-pill:hover {
        color: #f8efe6;
        background: rgba(255, 255, 255, 0.04);
    }

    .sm-filter-pill.is-active {
        color: #f8efe6;
        background: rgba(217, 143, 131, 0.16);
        border-color: rgba(229, 184, 168, 0.34);
    }

    .sm-subtle-link {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        font-size: 0.78rem;
        font-weight: 500;
        color: #b8a29a;
        text-decoration: none;
        transition: color 0.15s ease;
    }

    .sm-subtle-link:hover {
        color: #e5b8a8;
    }

    .sm-table {
        width: 100%;
        margin: 0;
        border-collapse: collapse;
    }

    .sm-table th {
        background: transparent;
        color: #9c857d;
        font-size: 0.69rem;
        font-weight: 600;
        letter-spacing: 0.06em;
        text-transform: uppercase;
        padding: 14px 20px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.07);
        white-space: nowrap;
    }

    .sm-table td {
        background: transparent;
        color: #f8efe6;
        font-size: 0.84rem;
        padding: 16px 20px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.05);
        vertical-align: middle;
    }

    .sm-table tbody tr:last-child td {
        border-bottom: none;
    }

    .sm-table tbody tr:hover td {
        background: rgba(255, 255, 255, 0.018);
    }

    .sm-chip {
        display: inline-block;
        font-size: 0.71rem;
        font-weight: 500;
        padding: 3px 9px;
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.055);
        color: #e5b8a8;
    }

    .sm-status-pill {
        display: inline-flex;
        align-items: center;
        font-size: 0.71rem;
        font-weight: 600;
        padding: 3px 10px;
        border-radius: 999px;
        white-space: nowrap;
    }

    .sm-status-pill.is-emerald {
        background: rgba(52, 211, 153, 0.12);
        color: #6ee7b7;
        border: 1px solid rgba(52, 211, 153, 0.3);
    }

    .sm-status-pill.is-amber {
        background: rgba(245, 158, 11, 0.12);
        color: #fcd34d;
        border: 1px solid rgba(245, 158, 11, 0.3);
    }

    .sm-status-pill.is-rose {
        background: rgba(251, 113, 133, 0.12);
        color: #fda4af;
        border: 1px solid rgba(251, 113, 133, 0.3);
    }

    .sm-toggle-pill {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        font-size: 0.73rem;
        font-weight: 600;
        padding: 4px 11px;
        border-radius: 999px;
        border: 1px solid transparent;
        background: transparent;
        cursor: pointer;
        transition: all 0.15s ease;
        white-space: nowrap;
    }

    .sm-toggle-pill.is-readonly {
        cursor: default;
    }

    .sm-toggle-pill.is-ok {
        background: rgba(52, 211, 153, 0.12);
        border-color: rgba(52, 211, 153, 0.32);
        color: #6ee7b7;
    }

    .sm-toggle-pill.is-pending {
        background: rgba(255, 255, 255, 0.04);
        border-color: rgba(229, 184, 168, 0.2);
        color: #9c857d;
    }

    .sm-toggle-pill:not(.is-readonly):hover {
        border-color: rgba(229, 184, 168, 0.5);
        color: #f8efe6;
    }

    .sm-del-btn {
        background: transparent;
        border: none;
        color: #7d6962;
        padding: 5px 7px;
        border-radius: 8px;
        cursor: pointer;
        transition: color 0.15s ease, background 0.15s ease;
    }

    .sm-del-btn:hover {
        color: #fda4af;
        background: rgba(251, 113, 133, 0.12);
    }

    .sm-muted {
        color: #9c857d;
        font-size: 0.79rem;
    }

    /* ---- Calm Empty State ---- */
    .sm-empty {
        padding: 56px 24px;
        text-align: center;
    }

    .sm-empty-title {
        font-size: 0.95rem;
        font-weight: 600;
        color: #e5d8d2;
        margin: 0 0 6px;
    }

    .sm-empty-desc {
        font-size: 0.82rem;
        color: #9c857d;
        margin: 0 auto 18px;
        max-width: 420px;
    }

    /* ---- Alpine.js Dark-Luxury Modal ---- */
    .sm-modal-backdrop {
        position: fixed;
        inset: 0;
        z-index: 1080;
        background: rgba(9, 5, 7, 0.76);
        backdrop-filter: blur(6px);
        display: flex;
        align-items: center;
        justify-content: center;
        padding: 20px;
        overflow-y: auto;
    }

    .sm-modal-panel {
        width: 100%;
        max-width: 560px;
        max-height: calc(100vh - 40px);
        overflow-y: auto;
        background: linear-gradient(180deg, #24171c 0%, #150e12 100%);
        border: 1px solid rgba(229, 184, 168, 0.22);
        border-radius: 20px;
        box-shadow: 0 24px 64px rgba(0, 0, 0, 0.65);
        color: #f8efe6;
    }

    .sm-modal-head {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        gap: 16px;
        padding: 22px 26px 18px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.07);
    }

    .sm-modal-title {
        font-family: 'Playfair Display', Georgia, serif;
        font-size: 1.2rem;
        font-weight: 600;
        color: #f8efe6;
        margin: 0;
    }

    .sm-modal-sub {
        font-size: 0.78rem;
        color: #9c857d;
        margin: 4px 0 0;
    }

    .sm-modal-close {
        background: transparent;
        border: none;
        color: #9c857d;
        font-size: 1.35rem;
        line-height: 1;
        padding: 2px;
        cursor: pointer;
        transition: color 0.15s ease;
    }

    .sm-modal-close:hover {
        color: #f8efe6;
    }

    .sm-modal-body {
        padding: 22px 26px;
    }

    .sm-modal-foot {
        display: flex;
        justify-content: flex-end;
        align-items: center;
        gap: 10px;
        padding: 16px 26px 20px;
        border-top: 1px solid rgba(255, 255, 255, 0.07);
    }

    .sm-field-lbl {
        display: block;
        font-size: 0.74rem;
        font-weight: 600;
        color: #b8a29a;
        margin-bottom: 6px;
    }

    .sm-check-lbl {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        font-size: 0.82rem;
        color: #e5d8d2;
        cursor: pointer;
    }

    .sm-check-lbl input[type="checkbox"] {
        accent-color: #d98f83;
        width: 15px;
        height: 15px;
    }

    .sm-alert-error {
        background: rgba(251, 113, 133, 0.12);
        border: 1px solid rgba(251, 113, 133, 0.3);
        color: #fda4af;
        border-radius: 12px;
        padding: 10px 14px;
        font-size: 0.81rem;
        margin-bottom: 16px;
    }

    .sm-divider-box {
        padding: 14px 16px;
        border-radius: 12px;
        background: rgba(212, 163, 115, 0.07);
        border: 1px solid rgba(212, 163, 115, 0.2);
    }

    /* ---- Graphic Posts Workflow Helpers (laleen-minimal-ui) ---- */
    .gp-preset-grid {
        display: grid;
        grid-template-columns: repeat(4, minmax(0, 1fr));
        gap: 8px;
    }

    @media (max-width: 575px) {
        .gp-preset-grid {
            grid-template-columns: repeat(2, minmax(0, 1fr));
        }
    }

    .gp-preset-pill {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        height: 36px;
        padding: 0 10px;
        border-radius: 10px;
        border: 1px solid rgba(229, 184, 168, 0.2);
        background: rgba(255, 255, 255, 0.03);
        color: #b8a29a;
        font-size: 0.78rem;
        font-weight: 500;
        cursor: pointer;
        transition: all 0.15s ease;
    }

    .gp-preset-pill:hover {
        border-color: rgba(229, 184, 168, 0.42);
        color: #f8efe6;
    }

    .gp-preset-pill.is-selected {
        background: rgba(217, 143, 131, 0.2);
        border-color: #d98f83;
        color: #f8efe6;
        font-weight: 600;
    }

    .gp-due-preview {
        font-size: 0.77rem;
        color: #d4a373;
        margin-top: 8px;
    }

    .gp-desc-clamp {
        display: -webkit-box;
        -webkit-line-clamp: 2;
        -webkit-box-orient: vertical;
        overflow: hidden;
    }

    .gp-expand-btn {
        background: transparent;
        border: none;
        padding: 0;
        color: #d98f83;
        font-size: 0.74rem;
        font-weight: 500;
        cursor: pointer;
        margin-top: 3px;
    }

    .gp-expand-btn:hover {
        color: #f8efe6;
    }

    .gp-thumb-wrap {
        display: inline-flex;
        align-items: center;
        gap: 8px;
    }

    .gp-thumb-btn {
        position: relative;
        width: 44px;
        height: 44px;
        padding: 0;
        border-radius: 10px;
        border: 1px solid rgba(229, 184, 168, 0.24);
        background: rgba(255, 255, 255, 0.04);
        overflow: hidden;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        color: #e5b8a8;
        transition: border-color 0.15s ease, transform 0.15s ease;
    }

    .gp-thumb-btn:hover {
        border-color: #e5b8a8;
        transform: translateY(-1px);
    }

    .gp-thumb-btn img {
        width: 100%;
        height: 100%;
        object-fit: cover;
        display: block;
    }

    .gp-file-count-badge {
        position: absolute;
        right: 2px;
        bottom: 2px;
        font-size: 0.63rem;
        font-weight: 700;
        line-height: 1;
        padding: 2px 4px;
        border-radius: 6px;
        background: rgba(16, 10, 13, 0.88);
        color: #f8efe6;
    }

    .gp-icon-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 30px;
        height: 30px;
        border-radius: 8px;
        border: 1px solid rgba(229, 184, 168, 0.16);
        background: rgba(255, 255, 255, 0.025);
        color: #b8a29a;
        text-decoration: none;
        cursor: pointer;
        transition: all 0.15s ease;
    }

    .gp-icon-btn:hover {
        color: #f8efe6;
        border-color: rgba(229, 184, 168, 0.4);
        background: rgba(229, 184, 168, 0.1);
    }

    .gp-action-rose {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        height: 32px;
        padding: 0 12px;
        border-radius: 9px;
        border: 1px solid rgba(217, 143, 131, 0.42);
        background: rgba(217, 143, 131, 0.16);
        color: #f4c4bc;
        font-size: 0.76rem;
        font-weight: 600;
        cursor: pointer;
        transition: all 0.15s ease;
        white-space: nowrap;
    }

    .gp-action-rose:hover {
        background: rgba(217, 143, 131, 0.28);
        border-color: #e5b8a8;
        color: #fff;
    }

    .gp-dropzone {
        border: 1.5px dashed rgba(229, 184, 168, 0.3);
        border-radius: 14px;
        padding: 24px 18px;
        text-align: center;
        background: rgba(255, 255, 255, 0.02);
        cursor: pointer;
        transition: border-color 0.16s ease, background 0.16s ease;
    }

    .gp-dropzone.is-dragover,
    .gp-dropzone:hover {
        border-color: #d98f83;
        background: rgba(217, 143, 131, 0.06);
    }

    .gp-preview-strip {
        display: flex;
        flex-wrap: wrap;
        gap: 10px;
        margin-top: 12px;
    }

    .gp-preview-item {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 6px 10px 6px 6px;
        border-radius: 10px;
        background: rgba(255, 255, 255, 0.04);
        border: 1px solid rgba(229, 184, 168, 0.16);
        max-width: 100%;
    }

    .gp-preview-item img {
        width: 34px;
        height: 34px;
        border-radius: 7px;
        object-fit: cover;
    }

    .gp-summary-strip {
        padding-bottom: 16px;
        margin-bottom: 18px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.07);
    }

    .gp-lightbox-panel {
        width: 100%;
        max-width: 860px;
        max-height: calc(100vh - 40px);
        overflow-y: auto;
        background: linear-gradient(180deg, #21151a 0%, #130c10 100%);
        border: 1px solid rgba(229, 184, 168, 0.22);
        border-radius: 20px;
        box-shadow: 0 24px 64px rgba(0, 0, 0, 0.72);
        color: #f8efe6;
    }

    .gp-lightbox-stage {
        padding: 20px 26px 24px;
        text-align: center;
    }

    .gp-lightbox-stage img {
        max-width: 100%;
        max-height: 66vh;
        border-radius: 12px;
        border: 1px solid rgba(255, 255, 255, 0.08);
    }

    /* ---- Influencer 6-Section Form & Collaboration Brief (laleen-minimal-ui) ---- */
    .sm-canvas-narrow {
        max-width: 960px;
    }

    .inf-surface {
        background: linear-gradient(180deg, rgba(33, 21, 26, 0.9) 0%, rgba(20, 13, 17, 0.95) 100%);
        border: 1px solid rgba(229, 184, 168, 0.14);
        border-radius: 18px;
        overflow: visible;
    }

    .inf-section {
        padding: 24px 28px;
        border-top: 1px solid rgba(255, 255, 255, 0.06);
    }

    .inf-section:first-child {
        border-top: none;
    }

    .inf-section-head {
        display: flex;
        align-items: baseline;
        gap: 10px;
        margin-bottom: 18px;
    }

    .inf-section-num {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 24px;
        height: 24px;
        border-radius: 999px;
        font-size: 0.73rem;
        font-weight: 700;
        color: #160f13;
        background: linear-gradient(135deg, #e5b8a8 0%, #c67b6f 100%);
        flex-shrink: 0;
    }

    .inf-section-title {
        font-family: 'Playfair Display', Georgia, serif;
        font-size: 1.06rem;
        font-weight: 600;
        color: #f8efe6;
        margin: 0;
    }

    .inf-form-foot {
        display: flex;
        justify-content: flex-end;
        align-items: center;
        flex-wrap: wrap;
        gap: 10px;
        padding: 18px 28px;
        border-top: 1px solid rgba(255, 255, 255, 0.07);
        background: rgba(255, 255, 255, 0.015);
        border-radius: 0 0 18px 18px;
    }

    .inf-readonly-field {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        min-height: 41px;
        padding: 9px 13px;
        border-radius: 10px;
        background: rgba(255, 255, 255, 0.025);
        border: 1px solid rgba(229, 184, 168, 0.14);
        font-size: 0.86rem;
        font-weight: 500;
        color: #f8efe6;
    }

    .inf-readonly-field.is-empty {
        color: #9c857d;
        font-style: italic;
        font-weight: 400;
    }

    .inf-role-tag {
        font-size: 0.68rem;
        font-weight: 600;
        letter-spacing: 0.04em;
        text-transform: uppercase;
        color: #e5b8a8;
        background: rgba(229, 184, 168, 0.1);
        border: 1px solid rgba(229, 184, 168, 0.18);
        border-radius: 999px;
        padding: 2px 9px;
        white-space: nowrap;
    }

    /* Searchable Dark-Luxury CRM Service Combobox */
    .inf-svc-combo {
        position: relative;
    }

    .inf-svc-input-wrap {
        position: relative;
        display: flex;
        align-items: center;
    }

    .inf-svc-input {
        padding-right: 34px !important;
    }

    .inf-svc-input.has-selection {
        border-color: rgba(229, 184, 168, 0.34) !important;
    }

    .inf-svc-clear {
        position: absolute;
        right: 8px;
        top: 50%;
        transform: translateY(-50%);
        width: 22px;
        height: 22px;
        border-radius: 999px;
        border: none;
        background: rgba(255, 255, 255, 0.07);
        color: #d7c3bc;
        font-size: 0.95rem;
        line-height: 1;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        transition: background 0.14s ease, color 0.14s ease;
    }

    .inf-svc-clear:hover {
        background: rgba(251, 113, 133, 0.22);
        color: #fda4af;
    }

    .inf-svc-selected-meta {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        margin-top: 6px;
        padding: 0 2px;
        font-size: 0.74rem;
        color: #9c857d;
    }

    .inf-svc-dropdown {
        position: absolute;
        left: 0;
        right: 0;
        top: calc(100% + 6px);
        z-index: 70;
        background: #1c1216;
        border: 1px solid rgba(229, 184, 168, 0.24);
        border-radius: 12px;
        box-shadow: 0 18px 40px rgba(0, 0, 0, 0.58);
        max-height: 248px;
        overflow-y: auto;
        padding: 6px;
    }

    .inf-svc-option {
        width: 100%;
        border: none;
        background: transparent;
        text-align: left;
        padding: 9px 11px;
        border-radius: 8px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        color: #f8efe6;
        cursor: pointer;
        transition: background 0.12s ease;
    }

    .inf-svc-option:hover,
    .inf-svc-option.is-selected {
        background: rgba(229, 184, 168, 0.13);
    }

    .inf-svc-opt-main {
        display: flex;
        flex-direction: column;
        min-width: 0;
    }

    .inf-svc-opt-name {
        font-size: 0.83rem;
        font-weight: 500;
        color: #f8efe6;
        line-height: 1.3;
    }

    .inf-svc-opt-cat {
        font-size: 0.71rem;
        color: #9c857d;
        margin-top: 2px;
    }

    .inf-svc-opt-price {
        font-size: 0.79rem;
        font-weight: 600;
        color: #e5b8a8;
        white-space: nowrap;
        flex-shrink: 0;
    }

    .inf-svc-empty {
        padding: 12px;
        text-align: center;
        font-size: 0.8rem;
        color: #9c857d;
    }

    .inf-total-bar {
        margin-top: 20px;
        padding-top: 16px;
        border-top: 1px solid rgba(255, 255, 255, 0.06);
        display: flex;
        justify-content: space-between;
        align-items: baseline;
        flex-wrap: wrap;
        gap: 12px;
    }

    .inf-total-breakdown {
        font-size: 0.79rem;
        color: #b8a29a;
        line-height: 1.45;
    }

    .inf-total-figure {
        font-size: 1.28rem;
        font-weight: 700;
        color: #f8efe6;
        letter-spacing: -0.01em;
        white-space: nowrap;
    }

    .inf-kv-grid {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 16px 28px;
    }

    @media (max-width: 767px) {
        .inf-kv-grid {
            grid-template-columns: 1fr;
        }
        .inf-section {
            padding: 20px 18px;
        }
    }

    .inf-kv-label {
        font-size: 0.7rem;
        font-weight: 600;
        letter-spacing: 0.06em;
        text-transform: uppercase;
        color: #9c857d;
        margin-bottom: 4px;
    }

    .inf-kv-val {
        font-size: 0.87rem;
        color: #f8efe6;
        line-height: 1.45;
    }

    /* ---- Overflow Menu (⋯) ---- */
    .inf-overflow {
        position: relative;
    }

    .inf-overflow-btn {
        width: 38px;
        height: 38px;
        border-radius: 10px;
        border: 1px solid rgba(255, 255, 255, 0.11);
        background: rgba(255, 255, 255, 0.03);
        color: #d7c3bc;
        font-size: 1.15rem;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        transition: border-color 0.15s ease, color 0.15s ease, background 0.15s ease;
    }

    .inf-overflow-btn:hover {
        border-color: rgba(229, 184, 168, 0.36);
        color: #f8efe6;
        background: rgba(255, 255, 255, 0.06);
    }

    .inf-overflow-menu {
        position: absolute;
        right: 0;
        top: calc(100% + 6px);
        min-width: 172px;
        z-index: 80;
        background: #1c1216;
        border: 1px solid rgba(229, 184, 168, 0.22);
        border-radius: 12px;
        box-shadow: 0 18px 40px rgba(0, 0, 0, 0.58);
        padding: 6px;
    }

    .inf-overflow-item {
        width: 100%;
        border: none;
        background: transparent;
        color: #f8efe6 !important;
        text-decoration: none !important;
        font-size: 0.82rem;
        font-weight: 500;
        padding: 8px 11px;
        border-radius: 8px;
        display: flex;
        align-items: center;
        gap: 9px;
        cursor: pointer;
        transition: background 0.12s ease;
    }

    .inf-overflow-item:hover {
        background: rgba(229, 184, 168, 0.12);
    }

    .inf-overflow-item.is-danger {
        color: #fda4af !important;
    }

    .inf-overflow-item.is-danger:hover {
        background: rgba(251, 113, 133, 0.14);
    }

    .inf-overflow-sep {
        height: 1px;
        background: rgba(255, 255, 255, 0.07);
        margin: 5px 4px;
    }

    /* ---- Borderless 3-Dot Progressive Track ---- */
    .inf-track {
        display: flex;
        align-items: center;
        gap: 12px;
        margin: 0 0 18px;
        padding: 4px 2px;
    }

    .inf-track-step {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        white-space: nowrap;
        flex-shrink: 0;
    }

    .inf-track-dot {
        width: 24px;
        height: 24px;
        border-radius: 999px;
        font-size: 0.72rem;
        font-weight: 700;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        background: rgba(255, 255, 255, 0.06);
        border: 1px solid rgba(255, 255, 255, 0.12);
        color: #9c857d;
    }

    .inf-track-lbl {
        font-size: 0.78rem;
        font-weight: 500;
        color: #9c857d;
    }

    .inf-track-step.is-active .inf-track-dot {
        background: linear-gradient(135deg, #e5b8a8 0%, #c67b6f 100%);
        border-color: transparent;
        color: #160f13;
    }

    .inf-track-step.is-active .inf-track-lbl {
        color: #f8efe6;
        font-weight: 600;
    }

    .inf-track-step.is-done .inf-track-dot {
        background: rgba(52, 211, 153, 0.16);
        border-color: rgba(52, 211, 153, 0.4);
        color: #6ee7b7;
        font-size: 0.9rem;
    }

    .inf-track-step.is-done .inf-track-lbl {
        color: #d7c3bc;
    }

    .inf-track-step.is-declined .inf-track-dot {
        background: rgba(251, 113, 133, 0.16);
        border-color: rgba(251, 113, 133, 0.36);
        color: #fda4af;
        font-size: 0.9rem;
    }

    .inf-track-line {
        flex: 1 1 auto;
        height: 1px;
        background: rgba(255, 255, 255, 0.09);
        min-width: 24px;
    }

    .inf-track-line.is-done {
        background: rgba(110, 231, 183, 0.34);
    }

    /* ---- Single Contextual Workflow Action Card ---- */
    .inf-action-card {
        background: linear-gradient(180deg, rgba(35, 22, 28, 0.92) 0%, rgba(21, 14, 18, 0.96) 100%);
        border: 1px solid rgba(229, 184, 168, 0.18);
        border-radius: 16px;
        padding: 20px 24px;
        margin-bottom: 22px;
    }

    .inf-action-card.is-amber {
        border-color: rgba(252, 211, 77, 0.28);
        background: linear-gradient(180deg, rgba(44, 32, 22, 0.82) 0%, rgba(24, 17, 16, 0.94) 100%);
    }

    .inf-action-card.is-emerald {
        border-color: rgba(52, 211, 153, 0.28);
        background: linear-gradient(180deg, rgba(20, 36, 32, 0.78) 0%, rgba(16, 22, 22, 0.94) 100%);
    }

    .inf-action-card.is-muted {
        border-color: rgba(251, 113, 133, 0.22);
    }

    .inf-action-row {
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 14px 18px;
    }

    .inf-action-kicker {
        font-size: 0.7rem;
        font-weight: 700;
        letter-spacing: 0.07em;
        text-transform: uppercase;
    }

    .inf-action-msg {
        font-size: 0.89rem;
        color: #f8efe6;
        line-height: 1.45;
    }

    .inf-action-btns {
        display: inline-flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 10px;
    }

    .inf-text-link {
        border: none;
        background: transparent;
        padding: 6px 8px;
        font-size: 0.82rem;
        font-weight: 500;
        color: #b8a29a;
        cursor: pointer;
        text-decoration: none;
        transition: color 0.14s ease;
    }

    .inf-text-link:hover {
        color: #f8efe6;
    }

    .inf-text-link.is-danger {
        color: #c78b95;
    }

    .inf-text-link.is-danger:hover {
        color: #fda4af;
    }

    .inf-inline-drawer {
        margin-top: 16px;
        padding-top: 16px;
        border-top: 1px solid rgba(255, 255, 255, 0.07);
    }

    .inf-field-hint {
        font-size: 0.74rem;
        color: #9c857d;
        margin-top: 5px;
    }

    .inf-qualified-bar {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 10px;
        font-size: 0.86rem;
    }

    .inf-q-item {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        color: #b8a29a;
        font-weight: 500;
    }

    .inf-q-item.is-ok {
        color: #6ee7b7;
        font-weight: 600;
    }

    .inf-q-link {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        color: #e5b8a8 !important;
        font-weight: 500;
        text-decoration: none !important;
    }

    .inf-q-link:hover {
        color: #f8efe6 !important;
        text-decoration: underline !important;
    }

    .inf-q-sep {
        color: rgba(255, 255, 255, 0.22);
    }

    /* ---- Condensed Unified Brief Details Card ---- */
    .inf-brief-group {
        padding: 22px 26px;
        border-top: 1px solid rgba(255, 255, 255, 0.06);
    }

    .inf-brief-group:first-child {
        border-top: none;
    }

    .inf-brief-group-title {
        font-size: 0.72rem;
        font-weight: 700;
        letter-spacing: 0.08em;
        text-transform: uppercase;
        color: #e5b8a8;
        margin: 0 0 14px;
    }

    .inf-services-summary {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        flex-wrap: wrap;
        gap: 16px 24px;
    }

    .inf-svc-chips {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
    }

    .inf-svc-chip {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 6px 12px;
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.04);
        border: 1px solid rgba(229, 184, 168, 0.16);
        font-size: 0.81rem;
        color: #f8efe6;
    }

    .inf-svc-chip-price {
        font-size: 0.75rem;
        color: #e5b8a8;
        font-weight: 600;
    }

    .inf-services-total {
        text-align: right;
    }

    @media (max-width: 767px) {
        .inf-brief-group {
            padding: 18px;
        }
        .inf-services-total {
            text-align: left;
        }
        .inf-track {
            gap: 8px;
        }
        .inf-track-lbl {
            font-size: 0.72rem;
        }
    }

    .inf-verify-strip {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        background: linear-gradient(180deg, rgba(33, 21, 26, 0.9) 0%, rgba(20, 13, 17, 0.95) 100%);
        border: 1px solid rgba(229, 184, 168, 0.14);
        border-radius: 16px;
        margin-bottom: 24px;
        overflow: hidden;
    }

    .inf-verify-cell {
        padding: 20px 22px;
        border-right: 1px solid rgba(255, 255, 255, 0.06);
        display: flex;
        flex-direction: column;
        justify-content: space-between;
        gap: 12px;
    }

    .inf-verify-cell:last-child {
        border-right: none;
    }

    @media (max-width: 991px) {
        .inf-verify-strip {
            grid-template-columns: 1fr;
        }
        .inf-verify-cell {
            border-right: none;
            border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        }
        .inf-verify-cell:last-child {
            border-bottom: none;
        }
    }

    @media print {
        .inf-surface,
        .inf-verify-strip {
            background: #ffffff !important;
            color: #111111 !important;
            border-color: #d4cbc6 !important;
        }
        .inf-section-title,
        .inf-brief-group-title,
        .inf-kv-val,
        .inf-total-figure,
        .inf-svc-chip {
            color: #111111 !important;
        }
        .inf-svc-chip {
            background: #f5f2f0 !important;
            border-color: #d4cbc6 !important;
        }
        .inf-kv-label,
        .inf-svc-chip-price {
            color: #5c4e4a !important;
        }
        .inf-no-print {
            display: none !important;
        }
    }

    @media print {
        .sm-header-actions,
        .sm-back-link,
        .sm-btn-primary,
        .sm-btn-ghost,
        .sm-del-btn,
        .sm-modal-backdrop {
            display: none !important;
        }
        .sm-canvas,
        .sm-score-banner,
        .sm-module-card,
        .sm-stat-strip,
        .sm-table-surface {
            background: #ffffff !important;
            color: #1f1719 !important;
            border-color: #d8cfc9 !important;
            box-shadow: none !important;
        }
        .sm-display-title,
        .sm-score-value,
        .sm-card-title,
        .sm-card-figure,
        .sm-stat-value,
        .sm-table td {
            color: #1f1719 !important;
        }
        .sm-subtitle,
        .sm-card-kicker,
        .sm-card-desc,
        .sm-card-footer,
        .sm-stat-label,
        .sm-stat-sub,
        .sm-table th,
        .sm-muted {
            color: #5c4e4a !important;
        }
    }
</style>
