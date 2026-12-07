<style>
    /* =========================================================================
       SHARED LUXURY-MINIMALIST ROLE MANUAL STYLES (`/guide` + Portal Drawers)
       Enforces single-layer cards, borderless tracks, and hairline dividers.
       ========================================================================= */
    .rm-scope {
        --rm-bg-1: rgba(34, 22, 27, 0.92);
        --rm-bg-2: rgba(21, 14, 18, 0.96);
        --rm-border: rgba(229, 184, 168, 0.14);
        --rm-border-strong: rgba(229, 184, 168, 0.30);
        --rm-hairline: rgba(255, 255, 255, 0.06);
        --rm-rose: #e5b8a8;
        --rm-champagne: #d4a373;
        --rm-cream: #f8efe6;
        --rm-muted: #b8a29a;
        color: var(--rm-cream);
    }

    .g-ui-pill,
    .ui-chip {
        display: inline-flex;
        align-items: center;
        padding: 1px 7px;
        margin: 0 1px;
        border-radius: 6px;
        font-size: 11.5px;
        font-weight: 700;
        line-height: 1.45;
        background: rgba(229, 184, 168, 0.14);
        border: 1px solid rgba(229, 184, 168, 0.32);
        color: #fcefe9;
        white-space: nowrap;
    }

    /* SINGLE-ROW ROLE SELECTOR TOOLBAR (CUSTOM MINIMALIST DROPDOWN) */
    .rm-toolbar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        margin-bottom: 22px;
    }

    .rm-toolbar-left {
        display: flex;
        align-items: center;
        gap: 12px;
        min-width: 0;
    }

    .rm-toolbar-right {
        display: flex;
        align-items: center;
        gap: 8px;
        flex-shrink: 0;
    }

    .rm-role-dropdown {
        position: relative;
        flex-shrink: 0;
    }

    .rm-role-trigger {
        display: inline-flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        height: 38px;
        min-width: 240px;
        max-width: 100%;
        padding: 0 13px;
        border-radius: 10px;
        border: 1px solid rgba(229, 184, 168, 0.22);
        background-color: #160f13;
        color: var(--rm-cream);
        font-size: 13px;
        font-weight: 600;
        line-height: 1;
        text-align: left;
        cursor: pointer;
        white-space: nowrap;
        transition: border-color 0.16s ease, box-shadow 0.16s ease, background-color 0.16s ease;
    }

    .rm-role-trigger:hover {
        border-color: rgba(229, 184, 168, 0.40);
        background-color: #1c1318;
    }

    .rm-role-trigger:focus-visible,
    .rm-role-dropdown.is-open .rm-role-trigger {
        border-color: #d98f83;
        box-shadow: 0 0 0 2px rgba(217, 143, 131, 0.18);
        outline: none;
    }

    .rm-role-trigger-text {
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .rm-role-chevron {
        font-size: 16px;
        color: var(--rm-rose);
        flex-shrink: 0;
        transition: transform 0.16s ease;
    }

    .rm-role-dropdown.is-open .rm-role-chevron {
        transform: rotate(180deg);
    }

    .rm-role-menu {
        position: absolute;
        top: calc(100% + 6px);
        left: 0;
        z-index: 1060;
        min-width: 260px;
        width: 100%;
        max-height: 360px;
        overflow-y: auto;
        padding: 6px;
        border-radius: 12px;
        border: 1px solid rgba(229, 184, 168, 0.24);
        background: #1a1116;
        box-shadow: 0 18px 42px rgba(0, 0, 0, 0.56);
    }

    .rm-role-option {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        width: 100%;
        padding: 8px 10px;
        border: none;
        border-radius: 8px;
        background: transparent;
        color: #dfd0c9;
        font-size: 13px;
        font-weight: 500;
        text-align: left;
        text-decoration: none;
        cursor: pointer;
        transition: background-color 0.12s ease, color 0.12s ease;
    }

    .rm-role-option:hover {
        background: rgba(229, 184, 168, 0.10);
        color: var(--rm-cream);
    }

    .rm-role-option.is-selected {
        background: rgba(229, 184, 168, 0.15);
        color: var(--rm-cream);
        font-weight: 600;
    }

    .rm-role-option-label {
        display: inline-flex;
        align-items: baseline;
        gap: 6px;
        min-width: 0;
    }

    .rm-role-own-meta {
        font-size: 11.5px;
        font-weight: 500;
        color: #9c857d;
    }

    .rm-role-option.is-selected .rm-role-own-meta {
        color: var(--rm-rose);
    }

    .rm-role-option-check {
        font-size: 16px;
        color: var(--rm-rose);
        flex-shrink: 0;
        opacity: 0;
    }

    .rm-role-option.is-selected .rm-role-option-check {
        opacity: 1;
    }

    .rm-my-role-link {
        display: inline-flex;
        align-items: center;
        padding: 4px 2px;
        border: none;
        background: transparent;
        color: var(--rm-rose);
        font-size: 12.5px;
        font-weight: 600;
        text-decoration: none;
        cursor: pointer;
        white-space: nowrap;
        transition: color 0.15s ease;
    }

    .rm-my-role-link:hover {
        color: var(--rm-cream);
        text-decoration: underline;
        text-underline-offset: 3px;
    }

    .rm-drawer-toolbar {
        display: flex;
        align-items: center;
        gap: 12px;
        margin-bottom: 18px;
    }

    @media (max-width: 767.98px) {
        .rm-toolbar {
            flex-direction: column;
            align-items: stretch;
            gap: 10px;
            margin-bottom: 18px;
        }

        .rm-toolbar-left {
            width: 100%;
        }

        .rm-role-dropdown {
            flex: 1 1 auto;
            min-width: 0;
        }

        .rm-role-trigger {
            width: 100%;
            min-width: 0;
        }

        .rm-role-menu {
            min-width: 100%;
        }

        .rm-toolbar-right {
            width: 100%;
        }

        .rm-drawer-toolbar {
            width: 100%;
        }
    }

    /* ACTIVE ROLE BANNER */
    .rm-role-header {
        margin-bottom: 22px;
        padding-bottom: 16px;
        border-bottom: 1px solid var(--rm-hairline);
    }

    .rm-role-heading-row {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 10px;
        margin-bottom: 5px;
    }

    .rm-role-orb {
        width: 36px;
        height: 36px;
        border-radius: 10px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        background: rgba(229, 184, 168, 0.12);
        color: var(--rm-rose);
        font-size: 19px;
        flex-shrink: 0;
    }

    .rm-role-title {
        font-family: 'Playfair Display', Georgia, serif;
        font-size: 24px;
        font-weight: 700;
        color: var(--rm-cream);
        letter-spacing: -0.015em;
        margin: 0;
    }

    .rm-your-role-pill {
        display: inline-flex;
        align-items: center;
        padding: 3px 10px;
        border-radius: 999px;
        font-size: 10.5px;
        font-weight: 700;
        letter-spacing: 0.04em;
        text-transform: uppercase;
        background: rgba(52, 211, 153, 0.12);
        border: 1px solid rgba(52, 211, 153, 0.30);
        color: #6ee7b7;
    }

    .rm-role-mission {
        font-size: 13.5px;
        line-height: 1.55;
        color: #dfd0c9;
        margin: 4px 0 8px;
        max-width: 860px;
    }

    .rm-role-hub-line {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        font-size: 12px;
        color: var(--rm-muted);
    }

    .rm-role-hub-line i {
        color: var(--rm-champagne);
        font-size: 14px;
    }

    /* SECTION SHELLS */
    .rm-sections-stack {
        display: flex;
        flex-direction: column;
        gap: 22px;
    }

    .rm-section-label {
        font-size: 11px;
        font-weight: 700;
        letter-spacing: 0.09em;
        text-transform: uppercase;
        color: var(--rm-rose);
        margin-bottom: 10px;
    }

    .rm-card {
        background: linear-gradient(180deg, var(--rm-bg-1) 0%, var(--rm-bg-2) 100%);
        border: 1px solid var(--rm-border);
        border-radius: 16px;
        padding: 20px 24px;
        box-shadow: 0 8px 24px rgba(0, 0, 0, 0.24);
    }

    /* BLOCK 1: YOUR ROUTINE (3 BORDERLESS COLUMNS) */
    .rm-routine-grid {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 22px;
    }

    .rm-routine-col {
        min-width: 0;
    }

    .rm-routine-col + .rm-routine-col {
        padding-left: 22px;
        border-left: 1px solid var(--rm-hairline);
    }

    .rm-routine-head {
        display: flex;
        align-items: center;
        gap: 7px;
        font-size: 13px;
        font-weight: 700;
        color: var(--rm-cream);
        margin-bottom: 10px;
    }

    .rm-routine-head i {
        color: var(--rm-champagne);
        font-size: 16px;
    }

    .rm-routine-list {
        list-style: none;
        padding: 0;
        margin: 0;
        display: flex;
        flex-direction: column;
        gap: 8px;
    }

    .rm-routine-list li {
        position: relative;
        padding-left: 14px;
        font-size: 12.5px;
        line-height: 1.5;
        color: #dcd0ca;
    }

    .rm-routine-list li::before {
        content: "";
        position: absolute;
        left: 0;
        top: 7px;
        width: 5px;
        height: 5px;
        border-radius: 50%;
        background: var(--rm-rose);
    }

    @media (max-width: 900px) {
        .rm-routine-grid {
            grid-template-columns: 1fr;
            gap: 16px;
        }
        .rm-routine-col + .rm-routine-col {
            padding-left: 0;
            padding-top: 16px;
            border-left: none;
            border-top: 1px solid var(--rm-hairline);
        }
    }

    /* BLOCK 2: WORKFLOW CARDS (1 ─── 2 ─── 3 HORIZONTAL TRACK) */
    .rm-workflows-stack {
        display: flex;
        flex-direction: column;
        gap: 14px;
    }

    .rm-wf-head {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 12px;
        flex-wrap: wrap;
        margin-bottom: 16px;
    }

    .rm-wf-head-left {
        display: flex;
        align-items: flex-start;
        gap: 11px;
        min-width: 0;
    }

    .rm-wf-orb {
        width: 34px;
        height: 34px;
        border-radius: 10px;
        flex-shrink: 0;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        background: rgba(229, 184, 168, 0.12);
        color: var(--rm-rose);
        font-size: 18px;
    }

    .rm-wf-title-row {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
    }

    .rm-wf-title {
        font-size: 15.5px;
        font-weight: 800;
        color: var(--rm-cream);
        margin: 0;
    }

    .rm-target-chip {
        font-size: 11px;
        font-weight: 600;
        padding: 2px 9px;
        border-radius: 999px;
        background: rgba(212, 163, 115, 0.13);
        color: #f3d9a4;
    }

    .rm-crm-path {
        font-size: 11.5px;
        color: var(--rm-muted);
        margin-top: 3px;
    }

    .rm-action-btn {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 5px 12px;
        border-radius: 8px;
        font-size: 12px;
        font-weight: 700;
        text-decoration: none;
        background: linear-gradient(135deg, #d98f83, #c19a8c);
        color: #1c110f !important;
        border: none;
        cursor: pointer;
        white-space: nowrap;
        transition: opacity 0.15s ease;
    }

    .rm-action-btn:hover {
        opacity: 0.92;
    }

    .rm-track {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 20px;
    }

    .rm-track-step {
        min-width: 0;
    }

    .rm-track-head {
        display: flex;
        align-items: center;
        gap: 10px;
        margin-bottom: 8px;
    }

    .rm-track-dot {
        width: 24px;
        height: 24px;
        border-radius: 50%;
        flex-shrink: 0;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 11.5px;
        font-weight: 800;
        background: rgba(229, 184, 168, 0.18);
        border: 1px solid rgba(229, 184, 168, 0.42);
        color: var(--rm-cream);
    }

    .rm-track-line {
        flex: 1;
        height: 1px;
        background: linear-gradient(90deg, rgba(229, 184, 168, 0.34), rgba(229, 184, 168, 0.06));
    }

    .rm-track-title {
        font-size: 13.5px;
        font-weight: 700;
        color: var(--rm-cream);
        margin-bottom: 3px;
    }

    .rm-track-desc {
        font-size: 12.5px;
        line-height: 1.5;
        color: #d8c8c1;
    }

    @media (max-width: 767.98px) {
        .rm-track {
            grid-template-columns: 1fr;
            gap: 14px;
        }
        .rm-track-line {
            display: none;
        }
    }

    /* BLOCK 3: HOW YOUR KPI SCORE WORKS (HAIRLINE TABLE + BANDS STRIP) */
    .rm-kpi-head {
        margin-bottom: 14px;
    }

    .rm-kpi-headline {
        font-size: 15.5px;
        font-weight: 800;
        color: var(--rm-cream);
        margin: 0 0 3px;
    }

    .rm-kpi-note {
        font-size: 12.5px;
        color: var(--rm-muted);
        margin: 0;
    }

    .rm-kpi-rows {
        display: flex;
        flex-direction: column;
    }

    .rm-kpi-row {
        display: grid;
        grid-template-columns: minmax(170px, 1.15fr) minmax(110px, 0.55fr) minmax(160px, 0.95fr) minmax(200px, 1.55fr);
        gap: 10px 16px;
        align-items: baseline;
        padding: 12px 0;
        border-top: 1px solid var(--rm-hairline);
    }

    .rm-kpi-pillar-name {
        font-size: 13.5px;
        font-weight: 700;
        color: var(--rm-cream);
    }

    .rm-kpi-weight {
        display: inline-flex;
        align-items: center;
        width: fit-content;
        padding: 2px 9px;
        border-radius: 999px;
        font-size: 11px;
        font-weight: 700;
        background: rgba(229, 184, 168, 0.13);
        color: var(--rm-rose);
    }

    .rm-kpi-target {
        font-size: 12.5px;
        font-weight: 700;
        color: #f3d9a4;
    }

    .rm-kpi-details {
        font-size: 12.5px;
        line-height: 1.48;
        color: #d6c7c0;
    }

    @media (max-width: 820px) {
        .rm-kpi-row {
            grid-template-columns: 1fr;
            gap: 5px;
        }
    }

    .rm-standards-note {
        margin-top: 12px;
        padding-top: 12px;
        border-top: 1px solid var(--rm-hairline);
        font-size: 12.5px;
        line-height: 1.5;
        color: #dfd0c9;
    }

    .rm-bands-strip {
        margin-top: 14px;
        padding-top: 14px;
        border-top: 1px solid var(--rm-hairline);
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px 10px;
    }

    .rm-band-pill {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 4px 11px;
        border-radius: 999px;
        font-size: 11.5px;
        font-weight: 600;
    }

    .rm-band-emerald {
        background: rgba(52, 211, 153, 0.12);
        color: #6ee7b7;
    }

    .rm-band-amber {
        background: rgba(245, 158, 11, 0.13);
        color: #fcd34d;
    }

    .rm-band-rose {
        background: rgba(244, 63, 94, 0.13);
        color: #fda4af;
    }

    /* BLOCK 4: NON-NEGOTIABLE RULES */
    .rm-rules-list {
        display: flex;
        flex-direction: column;
    }

    .rm-rule-row {
        display: flex;
        align-items: baseline;
        gap: 10px;
        padding: 9px 0;
        font-size: 13px;
        line-height: 1.5;
    }

    .rm-rule-row + .rm-rule-row {
        border-top: 1px solid var(--rm-hairline);
    }

    .rm-rule-do {
        color: #dff0e9;
    }

    .rm-rule-dont {
        color: #eed6da;
    }

    .rm-rule-mark-do {
        color: #6ee7b7;
        font-weight: 800;
        flex-shrink: 0;
    }

    .rm-rule-mark-dont {
        color: #fda4af;
        font-weight: 800;
        flex-shrink: 0;
    }

    /* BLOCK 5: QUICK ACCESS LINKS */
    .rm-links-row {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 9px;
    }

    .rm-quick-link {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 7px 14px;
        border-radius: 999px;
        border: 1px solid var(--rm-border-strong);
        background: rgba(229, 184, 168, 0.08);
        color: var(--rm-cream) !important;
        font-size: 12.5px;
        font-weight: 600;
        text-decoration: none;
        transition: background 0.15s ease, border-color 0.15s ease;
        white-space: nowrap;
    }

    .rm-quick-link:hover {
        background: rgba(229, 184, 168, 0.18);
        border-color: var(--rm-rose);
    }

    .rm-quick-link i {
        color: var(--rm-rose);
        font-size: 15px;
    }

    /* ISOLATED PORTAL SLIDE-OVER DRAWER */
    .rm-drawer-backdrop {
        position: fixed;
        inset: 0;
        z-index: 2060;
        background: rgba(9, 5, 7, 0.78);
        backdrop-filter: blur(5px);
        display: flex;
        justify-content: flex-end;
    }

    .rm-drawer-panel {
        width: min(920px, 100vw);
        height: 100vh;
        background: radial-gradient(circle at top right, rgba(217, 143, 131, 0.10), transparent 46%), #140d10;
        border-left: 1px solid rgba(229, 184, 168, 0.22);
        box-shadow: -16px 0 56px rgba(0, 0, 0, 0.65);
        display: flex;
        flex-direction: column;
        overflow: hidden;
    }

    .rm-drawer-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        padding: 16px 22px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.07);
        flex-shrink: 0;
    }

    .rm-drawer-body {
        flex: 1 1 auto;
        overflow-y: auto;
        padding: 20px 24px 36px;
    }

    .rm-drawer-close {
        width: 34px;
        height: 34px;
        border-radius: 10px;
        border: 1px solid rgba(229, 184, 168, 0.26);
        background: rgba(255, 255, 255, 0.04);
        color: #f8efe6;
        font-size: 20px;
        line-height: 1;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
    }

    .rm-drawer-close:hover {
        background: rgba(229, 184, 168, 0.16);
    }

    .rm-drawer-trigger-btn {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 6px 13px;
        border-radius: 999px;
        border: 1px solid rgba(217, 143, 131, 0.36);
        background: rgba(36, 26, 28, 0.78);
        color: #f3d9d2;
        font-size: 12.5px;
        font-weight: 600;
        cursor: pointer;
        transition: all 0.15s ease;
        white-space: nowrap;
    }

    .rm-drawer-trigger-btn:hover {
        background: rgba(217, 143, 131, 0.18);
        border-color: rgba(217, 143, 131, 0.56);
        color: #ffffff;
    }

    @media (max-width: 575.98px) {
        .rm-card {
            padding: 16px 16px;
        }
        .rm-drawer-body {
            padding: 16px 16px 28px;
        }
    }
</style>
