@php
    $org = $orgChartData ?? [];
    $leaders = $org['leadership'] ?? [];
    $eaNode = $org['ea_node'] ?? null;
    $departments = $org['departments'] ?? [];

    // Build flat node registry keyed by node_id for instant O(1) drawer inspection
    $ocNodeRegistry = [];
    foreach ($leaders as $leader) {
        if (! empty($leader['node_id'])) {
            $ocNodeRegistry[$leader['node_id']] = $leader;
        }
    }
    if ($eaNode && ! empty($eaNode['node_id'])) {
        $ocNodeRegistry[$eaNode['node_id']] = $eaNode;
    }
    foreach ($departments as $dept) {
        if (! empty($dept['lead']['node_id'])) {
            $ocNodeRegistry[$dept['lead']['node_id']] = $dept['lead'];
        }
        foreach (($dept['reports'] ?? []) as $rep) {
            if (! empty($rep['node_id'])) {
                $ocNodeRegistry[$rep['node_id']] = $rep;
            }
        }
    }
@endphp

<style>
    /* =========================================================================
       LALEEN LUXURY ORGANIZATION CHART — ZERO-OVERFLOW + 60FPS MOTION + DRAWER
       ========================================================================= */
    .oc-canvas {
        --oc-bg: #140E0E;
        --oc-surface: #1D1414;
        --oc-surface-elevated: #24191A;
        --oc-ink: #FCF8F8;
        --oc-blush: #DDA29E;
        --oc-champagne: #D8B480;
        --oc-muted: #A39393;
        --oc-hairline: rgba(255, 255, 255, 0.07);
        --oc-ease: cubic-bezier(0.22, 1, 0.36, 1);

        position: relative;
        background:
            radial-gradient(620px 280px at 50% 6%, rgba(216, 180, 128, 0.11), transparent 72%),
            radial-gradient(480px 260px at 50% 24%, rgba(221, 162, 158, 0.09), transparent 74%),
            var(--oc-bg);
        border: 1px solid rgba(221, 162, 158, 0.16);
        border-radius: 18px;
        padding: 26px 24px 32px;
        color: var(--oc-ink);
        overflow: hidden;
        box-sizing: border-box;
        container-type: inline-size;
    }
    .oc-canvas *, .oc-canvas *::before, .oc-canvas *::after {
        box-sizing: border-box;
    }

    /* Header */
    .oc-head {
        display: flex;
        align-items: flex-end;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 14px;
        padding-bottom: 18px;
        margin-bottom: 18px;
        border-bottom: 1px solid var(--oc-hairline);
    }
    .oc-title {
        font-family: 'Playfair Display', serif;
        font-size: 1.38rem;
        font-weight: 700;
        letter-spacing: 0.01em;
        color: var(--oc-ink);
        margin: 0 0 4px;
    }
    .oc-sub {
        font-size: 0.8rem;
        color: var(--oc-muted);
        margin: 0;
        max-width: 640px;
        line-height: 1.45;
    }
    .oc-head-meta {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
    }
    .oc-stat-pill {
        display: inline-flex;
        align-items: center;
        gap: 7px;
        font-size: 0.74rem;
        font-weight: 600;
        color: var(--oc-blush);
        padding: 5px 12px;
        border-radius: 999px;
        background: rgba(221, 162, 158, 0.10);
        border: 1px solid rgba(221, 162, 158, 0.24);
        white-space: nowrap;
    }
    .oc-stat-pill-dot {
        width: 7px;
        height: 7px;
        border-radius: 50%;
        background: #6EE7B7;
        box-shadow: 0 0 8px rgba(110, 231, 183, 0.65);
    }

    /* Interactive Toolbar: Filter Pills, Search, Floor Toggle, Layout Toggle */
    .oc-toolbar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 12px;
        padding: 11px 14px;
        margin-bottom: 26px;
        border-radius: 14px;
        background: rgba(29, 20, 20, 0.78);
        border: 1px solid rgba(255, 255, 255, 0.06);
    }
    .oc-filter-group {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 6px;
    }
    .oc-filter-pill {
        appearance: none;
        border: 1px solid rgba(255, 255, 255, 0.08);
        background: rgba(255, 255, 255, 0.025);
        color: var(--oc-muted);
        font-size: 0.74rem;
        font-weight: 600;
        padding: 6px 12px;
        border-radius: 999px;
        cursor: pointer;
        transition: all 0.2s var(--oc-ease);
        white-space: nowrap;
    }
    .oc-filter-pill:hover {
        color: var(--oc-ink);
        border-color: rgba(221, 162, 158, 0.34);
        background: rgba(221, 162, 158, 0.08);
    }
    .oc-filter-pill.is-active {
        color: #140E0E;
        background: linear-gradient(135deg, #E5B8A8, #DDA29E);
        border-color: transparent;
        box-shadow: 0 4px 14px -4px rgba(221, 162, 158, 0.55);
    }

    .oc-controls-right {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
        flex: 1 1 auto;
        justify-content: flex-end;
        min-width: 0;
    }
    .oc-search-wrap {
        position: relative;
        flex: 0 1 230px;
        min-width: 170px;
    }
    .oc-search-icon {
        position: absolute;
        left: 11px;
        top: 50%;
        transform: translateY(-50%);
        color: var(--oc-muted);
        font-size: 0.92rem;
        pointer-events: none;
    }
    .oc-search-input {
        width: 100%;
        background: rgba(20, 14, 14, 0.92);
        border: 1px solid rgba(255, 255, 255, 0.09);
        border-radius: 999px;
        color: var(--oc-ink);
        font-size: 0.76rem;
        padding: 6px 28px 6px 32px;
        outline: none;
        transition: border-color 0.2s ease, box-shadow 0.2s ease;
    }
    .oc-search-input::placeholder {
        color: #827272;
    }
    .oc-search-input:focus {
        border-color: rgba(221, 162, 158, 0.55);
        box-shadow: 0 0 0 3px rgba(221, 162, 158, 0.12);
    }
    .oc-search-clear {
        position: absolute;
        right: 8px;
        top: 50%;
        transform: translateY(-50%);
        border: none;
        background: transparent;
        color: var(--oc-muted);
        font-size: 0.95rem;
        line-height: 1;
        cursor: pointer;
        padding: 2px 4px;
    }
    .oc-search-clear:hover { color: var(--oc-ink); }

    .oc-ctrl-btn {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        border: 1px solid rgba(255, 255, 255, 0.09);
        background: rgba(255, 255, 255, 0.03);
        color: #E5D7D5;
        font-size: 0.73rem;
        font-weight: 600;
        padding: 6px 11px;
        border-radius: 999px;
        cursor: pointer;
        transition: all 0.2s var(--oc-ease);
        white-space: nowrap;
    }
    .oc-ctrl-btn:hover {
        border-color: rgba(221, 162, 158, 0.4);
        color: var(--oc-ink);
        background: rgba(221, 162, 158, 0.09);
    }
    .oc-ctrl-btn.is-active {
        border-color: rgba(221, 162, 158, 0.5);
        color: var(--oc-blush);
        background: rgba(221, 162, 158, 0.14);
    }

    .oc-seg-group {
        display: inline-flex;
        padding: 2px;
        border-radius: 999px;
        background: rgba(20, 14, 14, 0.85);
        border: 1px solid rgba(255, 255, 255, 0.08);
    }
    .oc-seg-btn {
        border: none;
        background: transparent;
        color: var(--oc-muted);
        font-size: 0.71rem;
        font-weight: 600;
        padding: 4px 10px;
        border-radius: 999px;
        cursor: pointer;
        transition: all 0.18s ease;
        white-space: nowrap;
    }
    .oc-seg-btn.is-active {
        background: rgba(221, 162, 158, 0.18);
        color: var(--oc-ink);
    }

    .oc-search-meta {
        font-size: 0.73rem;
        color: var(--oc-champagne);
        margin: -16px 0 16px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        padding: 0 4px;
    }

    /* Tier Labels */
    .oc-tier-label {
        font-size: 0.67rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.14em;
        color: var(--oc-champagne);
        text-align: center;
        margin-bottom: 12px;
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 10px;
    }
    .oc-tier-label::before,
    .oc-tier-label::after {
        content: "";
        width: 28px;
        height: 1px;
        background: linear-gradient(90deg, transparent, rgba(216, 180, 128, 0.45));
    }
    .oc-tier-label::after {
        background: linear-gradient(90deg, rgba(216, 180, 128, 0.45), transparent);
    }

    /* Tier 1: Executive Leadership */
    .oc-exec-tier {
        position: relative;
        z-index: 2;
    }
    .oc-exec-pair {
        display: flex;
        align-items: stretch;
        justify-content: center;
        flex-wrap: wrap;
        gap: 16px;
    }
    .oc-node-wrap-exec {
        position: relative;
        padding: 1px;
        border-radius: 15px;
        background: linear-gradient(135deg, rgba(216, 180, 128, 0.75) 0%, rgba(221, 162, 158, 0.62) 55%, rgba(216, 180, 128, 0.35) 100%);
        box-shadow: 0 12px 32px -14px rgba(216, 180, 128, 0.34);
        transition: transform 0.24s var(--oc-ease), box-shadow 0.24s var(--oc-ease), opacity 0.22s ease;
        min-width: 250px;
        max-width: 320px;
        flex: 0 1 285px;
    }
    .oc-node-wrap-exec:hover {
        transform: translateY(-2px);
        box-shadow: 0 16px 36px -12px rgba(221, 162, 158, 0.44);
    }
    .oc-node-wrap-exec.is-path-active {
        box-shadow: 0 0 0 1px rgba(216, 180, 128, 0.7), 0 14px 36px -10px rgba(216, 180, 128, 0.52);
    }

    /* Tier 2: Operations Bridge (Laleen EA Glowing Hub) */
    .oc-ea-row {
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        position: relative;
        z-index: 2;
    }
    .oc-ea-shell {
        position: relative;
        padding: 1.5px;
        border-radius: 16px;
        background: linear-gradient(120deg, rgba(221, 162, 158, 0.35), rgba(216, 180, 128, 0.85), rgba(244, 162, 162, 0.75), rgba(221, 162, 158, 0.35));
        background-size: 240% 240%;
        animation: ocShimmerBorder 6s ease-in-out infinite;
        box-shadow: 0 14px 38px -12px rgba(221, 162, 158, 0.36);
        transition: transform 0.24s var(--oc-ease), box-shadow 0.24s var(--oc-ease), opacity 0.22s ease;
        min-width: 280px;
        max-width: 380px;
        width: 100%;
    }
    .oc-ea-shell:hover,
    .oc-ea-shell.is-path-active {
        transform: translateY(-2px);
        box-shadow: 0 0 0 1px rgba(221, 162, 158, 0.65), 0 18px 42px -10px rgba(221, 162, 158, 0.52);
    }
    .oc-ea-card {
        display: flex;
        align-items: center;
        gap: 13px;
        padding: 14px 16px;
        border-radius: 14.5px;
        background: linear-gradient(135deg, rgba(38, 24, 26, 0.92) 0%, rgba(23, 15, 16, 0.96) 100%);
        backdrop-filter: blur(12px);
        -webkit-backdrop-filter: blur(12px);
        color: var(--oc-ink);
        text-decoration: none;
        width: 100%;
        min-width: 0;
        overflow: hidden;
        cursor: pointer;
    }
    .oc-ea-card:hover { color: #FFFFFF; }
    .oc-ea-orb {
        width: 42px;
        height: 42px;
        border-radius: 12px;
        background: linear-gradient(135deg, rgba(221, 162, 158, 0.24), rgba(216, 180, 128, 0.22));
        border: 1px solid rgba(221, 162, 158, 0.42);
        color: #F2CFC8;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        position: relative;
    }
    .oc-ea-live-badge {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        font-size: 0.65rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.08em;
        color: #6EE7B7;
        padding: 3px 9px;
        border-radius: 999px;
        background: rgba(110, 231, 183, 0.10);
        border: 1px solid rgba(110, 231, 183, 0.26);
        flex-shrink: 0;
        white-space: nowrap;
    }
    .oc-pulse-dot {
        width: 6px;
        height: 6px;
        border-radius: 50%;
        background: #6EE7B7;
        position: relative;
    }
    .oc-pulse-dot::after {
        content: "";
        position: absolute;
        inset: -3px;
        border-radius: 50%;
        border: 1.5px solid rgba(110, 231, 183, 0.75);
        animation: ocPulseRing 2.2s cubic-bezier(0.22, 1, 0.36, 1) infinite;
    }

    /* Animated SVG Hierarchy Connectors */
    .oc-svg-connector {
        display: block;
        width: 100%;
        overflow: hidden;
        pointer-events: none;
        user-select: none;
    }
    .oc-svg-exec-to-ea {
        height: 44px;
        max-width: 420px;
        margin: 0 auto;
    }
    .oc-svg-ea-to-depts {
        height: 46px;
        max-width: 960px;
        margin: 0 auto 4px;
    }
    .oc-conn-base {
        fill: none;
        stroke: rgba(221, 162, 158, 0.24);
        stroke-width: 1.35;
        stroke-linecap: round;
        transition: stroke 0.25s ease, stroke-width 0.25s ease;
    }
    .oc-conn-pulse {
        fill: none;
        stroke: url(#ocPulseGrad);
        stroke-width: 2;
        stroke-linecap: round;
        stroke-dasharray: 28 190;
        animation: ocFlowPulse 3.6s linear infinite;
    }
    .oc-svg-connector.is-path-active .oc-conn-base {
        stroke: rgba(221, 162, 158, 0.72);
        stroke-width: 1.8;
    }

    /* Staff & Lead Node Cards — STRICT ZERO-OVERFLOW GEOMETRY */
    .oc-node {
        display: flex;
        align-items: flex-start;
        gap: 11px;
        padding: 12px 13px;
        border-radius: 13px;
        background: var(--oc-surface);
        border: 1px solid rgba(255, 255, 255, 0.07);
        color: var(--oc-ink);
        text-decoration: none;
        width: 100%;
        min-width: 0;
        max-width: 100%;
        overflow: hidden;
        cursor: pointer;
        position: relative;
        transition: transform 0.22s var(--oc-ease), border-color 0.22s ease, background 0.22s ease, box-shadow 0.22s ease, opacity 0.22s ease;
    }
    .oc-node:hover,
    .oc-node:focus-visible {
        border-color: rgba(221, 162, 158, 0.52);
        background: var(--oc-surface-elevated);
        transform: translateY(-2px);
        box-shadow: 0 10px 26px -12px rgba(221, 162, 158, 0.34);
        color: #FFFFFF;
        outline: none;
    }
    .oc-node.is-exec {
        border: none;
        border-radius: 14px;
        background: linear-gradient(165deg, rgba(38, 25, 26, 0.98) 0%, rgba(22, 15, 16, 0.99) 100%);
        padding: 14px 15px;
    }
    .oc-node.is-exec:hover {
        transform: none;
        box-shadow: none;
        background: linear-gradient(165deg, rgba(45, 30, 31, 0.98) 0%, rgba(26, 18, 19, 0.99) 100%);
    }
    .oc-node.is-lead {
        background: rgba(29, 20, 20, 0.96);
        border-color: rgba(255, 255, 255, 0.085);
        padding: 12px 13px;
    }
    .oc-node.is-report {
        padding: 9px 11px;
        border-radius: 11px;
        background: rgba(255, 255, 255, 0.025);
        border-color: rgba(255, 255, 255, 0.055);
    }
    .oc-node.is-report:hover {
        background: rgba(221, 162, 158, 0.075);
    }
    .oc-node.is-search-hit {
        border-color: #DDA29E !important;
        background: rgba(221, 162, 158, 0.14) !important;
        box-shadow: 0 0 0 1px rgba(221, 162, 158, 0.45), 0 8px 24px -8px rgba(221, 162, 158, 0.45) !important;
    }
    .oc-node.is-dimmed,
    .oc-node-wrap-exec.is-dimmed,
    .oc-ea-shell.is-dimmed,
    .oc-dept-col.is-dimmed {
        opacity: 0.28;
        filter: saturate(0.55);
    }

    /* Avatar */
    .oc-avatar {
        width: 38px;
        height: 38px;
        border-radius: 11px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 0.78rem;
        font-weight: 700;
        letter-spacing: 0.02em;
        background: rgba(221, 162, 158, 0.15);
        color: var(--oc-blush);
        border: 1px solid rgba(221, 162, 158, 0.22);
        flex-shrink: 0;
    }
    .oc-node.is-exec .oc-avatar {
        width: 42px;
        height: 42px;
        background: linear-gradient(135deg, rgba(216, 180, 128, 0.22), rgba(221, 162, 158, 0.18));
        border-color: rgba(216, 180, 128, 0.36);
        color: #F3DEC0;
    }
    .oc-node.is-report .oc-avatar {
        width: 31px;
        height: 31px;
        border-radius: 9px;
        font-size: 0.7rem;
    }

    /* Text block inside cards — guaranteed min-w-0 flex-1, breathable zero-clip wrap */
    .oc-text-block {
        flex: 1 1 0%;
        min-width: 0;
        overflow: hidden;
    }
    .oc-node-head-row {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 8px;
        min-width: 0;
    }
    .oc-name {
        font-size: 0.855rem;
        font-weight: 700;
        color: var(--oc-ink);
        line-height: 1.28;
        min-width: 0;
        overflow: hidden;
        display: -webkit-box;
        -webkit-line-clamp: 2;
        -webkit-box-orient: vertical;
        word-break: break-word;
    }
    .oc-node.is-report .oc-name {
        font-size: 0.8rem;
        font-weight: 600;
    }
    .oc-role {
        font-size: 0.725rem;
        color: var(--oc-muted);
        line-height: 1.32;
        margin-top: 2px;
        overflow: hidden;
        display: -webkit-box;
        -webkit-line-clamp: 2;
        -webkit-box-orient: vertical;
        word-break: break-word;
    }
    .oc-meta-row {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 6px;
        margin-top: 6px;
    }

    /* Inside-Card Top-Right Badge Stack (NEVER overflows card border) */
    .oc-badges-inline {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        flex-shrink: 0;
        margin-left: auto;
    }
    .oc-kpi-chip {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        padding: 2px 7px;
        border-radius: 999px;
        font-size: 0.66rem;
        font-weight: 700;
        letter-spacing: 0.01em;
        white-space: nowrap;
        flex-shrink: 0;
    }
    .oc-kpi-chip.is-good {
        background: rgba(110, 231, 183, 0.12);
        color: #6EE7B7;
        border: 1px solid rgba(110, 231, 183, 0.24);
    }
    .oc-kpi-chip.is-warn {
        background: rgba(226, 180, 120, 0.14);
        color: #E2B478;
        border: 1px solid rgba(226, 180, 120, 0.28);
    }
    .oc-kpi-chip.is-risk {
        background: rgba(251, 113, 133, 0.14);
        color: #FDA4AF;
        border: 1px solid rgba(251, 113, 133, 0.28);
    }
    .oc-kpi-chip.is-neutral {
        background: rgba(255, 255, 255, 0.05);
        color: var(--oc-muted);
        border: 1px solid rgba(255, 255, 255, 0.09);
    }
    .oc-ea-badge {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 22px;
        height: 22px;
        padding: 0 7px;
        border-radius: 999px;
        font-size: 0.67rem;
        font-weight: 700;
        background: rgba(244, 63, 94, 0.20);
        border: 1px solid rgba(253, 164, 175, 0.34);
        color: #FDA4AF;
        white-space: nowrap;
        flex-shrink: 0;
    }

    /* Tier 3: Breathable Responsive Department Grid (3×2 default, Panorama 6-Col optional) */
    .oc-dept-viewport {
        width: 100%;
        max-width: 100%;
        overflow: visible;
    }
    .oc-dept-viewport.is-panorama {
        overflow-x: auto;
        overflow-y: visible;
        padding-bottom: 12px;
        scrollbar-width: thin;
        scrollbar-color: rgba(221, 162, 158, 0.32) transparent;
    }
    .oc-dept-grid {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 16px;
        align-items: start;
        width: 100%;
    }
    .oc-dept-viewport.is-panorama .oc-dept-grid {
        grid-template-columns: repeat(6, minmax(265px, 1fr));
        width: max-content;
        min-width: 100%;
    }
    .oc-dept-viewport.is-panorama.is-zoom-85 .oc-dept-grid {
        grid-template-columns: repeat(6, minmax(232px, 1fr));
        gap: 11px;
    }
    .oc-dept-viewport.is-panorama.is-zoom-85 .oc-dept-col {
        padding: 13px 11px 12px;
        gap: 9px;
    }
    .oc-dept-viewport.is-panorama.is-zoom-85 .oc-node.is-lead {
        padding: 10px 10px;
    }
    .oc-dept-viewport.is-panorama.is-zoom-85 .oc-node.is-report {
        padding: 8px 9px;
    }

    /* Department Cards + Subtle Luxury Accent Tints */
    .oc-dept-col {
        --dept-accent: #DDA29E;
        --dept-accent-soft: rgba(221, 162, 158, 0.12);
        --dept-accent-border: rgba(221, 162, 158, 0.28);

        background: linear-gradient(180deg, rgba(29, 20, 20, 0.90) 0%, rgba(20, 14, 14, 0.94) 100%);
        border: 1px solid rgba(255, 255, 255, 0.065);
        border-top: 2px solid var(--dept-accent);
        border-radius: 16px;
        padding: 16px 15px 15px;
        display: flex;
        flex-direction: column;
        gap: 12px;
        min-width: 0;
        transition: border-color 0.22s ease, box-shadow 0.22s ease, transform 0.22s var(--oc-ease), opacity 0.22s ease;
    }
    .oc-dept-col:hover,
    .oc-dept-col.is-path-active {
        border-color: var(--dept-accent-border);
        border-top-color: var(--dept-accent);
        box-shadow: 0 14px 32px -18px var(--dept-accent-border);
    }

    /* Exact Department Accent Palette */
    .oc-dept-col[data-dept-accent="blush"] {
        --dept-accent: #DDA29E;
        --dept-accent-soft: rgba(221, 162, 158, 0.13);
        --dept-accent-border: rgba(221, 162, 158, 0.34);
    }
    .oc-dept-col[data-dept-accent="champagne"] {
        --dept-accent: #E2B478;
        --dept-accent-soft: rgba(226, 180, 120, 0.13);
        --dept-accent-border: rgba(226, 180, 120, 0.34);
    }
    .oc-dept-col[data-dept-accent="emerald"] {
        --dept-accent: #6EE7B7;
        --dept-accent-soft: rgba(110, 231, 183, 0.11);
        --dept-accent-border: rgba(110, 231, 183, 0.30);
    }
    .oc-dept-col[data-dept-accent="coral"] {
        --dept-accent: #F4A2A2;
        --dept-accent-soft: rgba(244, 162, 162, 0.13);
        --dept-accent-border: rgba(244, 162, 162, 0.34);
    }
    .oc-dept-col[data-dept-accent="lavender"] {
        --dept-accent: #A5B4FC;
        --dept-accent-soft: rgba(165, 180, 252, 0.12);
        --dept-accent-border: rgba(165, 180, 252, 0.32);
    }

    .oc-dept-col .oc-node.is-lead .oc-avatar {
        background: var(--dept-accent-soft);
        border-color: var(--dept-accent-border);
        color: var(--dept-accent);
    }

    .oc-dept-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        min-width: 0;
    }
    .oc-dept-title-wrap {
        display: flex;
        align-items: center;
        gap: 9px;
        min-width: 0;
        flex: 1 1 0%;
    }
    .oc-dept-icon {
        width: 28px;
        height: 28px;
        border-radius: 8px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        background: var(--dept-accent-soft);
        border: 1px solid var(--dept-accent-border);
        color: var(--dept-accent);
        font-size: 0.92rem;
        flex-shrink: 0;
    }
    .oc-dept-title {
        font-size: 0.75rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.09em;
        color: var(--oc-ink);
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }
    .oc-dept-count-pill {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 24px;
        height: 22px;
        padding: 0 8px;
        border-radius: 999px;
        font-size: 0.7rem;
        font-weight: 700;
        color: var(--dept-accent);
        background: var(--dept-accent-soft);
        border: 1px solid var(--dept-accent-border);
        flex-shrink: 0;
    }

    /* Smooth Accordion for Direct Reports / Floor Staff */
    .oc-reports-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        padding-top: 2px;
    }
    .oc-reports-label {
        font-size: 0.67rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.08em;
        color: #938282;
    }
    .oc-collapse-btn {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        border: none;
        background: transparent;
        color: var(--oc-muted);
        font-size: 0.69rem;
        font-weight: 600;
        padding: 2px 6px;
        border-radius: 6px;
        cursor: pointer;
        transition: color 0.18s ease, background 0.18s ease;
    }
    .oc-collapse-btn:hover {
        color: var(--oc-ink);
        background: rgba(255, 255, 255, 0.05);
    }
    .oc-collapse-btn i {
        transition: transform 0.28s var(--oc-ease);
        font-size: 0.9rem;
    }
    .oc-reports-accordion {
        display: grid;
        grid-template-rows: 1fr;
        transition: grid-template-rows 0.32s var(--oc-ease), opacity 0.24s ease;
        opacity: 1;
    }
    .oc-reports-accordion.is-collapsed {
        grid-template-rows: 0fr;
        opacity: 0;
    }
    .oc-reports-accordion-inner {
        overflow: hidden;
        min-height: 0;
    }
    .oc-reports-list {
        padding-left: 11px;
        margin-left: 8px;
        border-left: 1px solid var(--dept-accent-border);
        display: flex;
        flex-direction: column;
        gap: 7px;
        padding-top: 2px;
        padding-bottom: 2px;
    }
    .oc-dept-col.is-reports-collapsed .oc-collapse-btn i {
        transform: rotate(-90deg);
    }
    .oc-empty-slot {
        font-size: 0.75rem;
        color: #8A7A7A;
        padding: 10px 12px;
        border-radius: 10px;
        background: rgba(255, 255, 255, 0.02);
        border: 1px dashed rgba(255, 255, 255, 0.07);
    }

    /* Staggered 60fps Entrance Animation */
    .oc-animate-in {
        opacity: 0;
        transform: translateY(12px);
        animation: ocRevealUp 0.52s var(--oc-ease) forwards;
        animation-delay: var(--oc-delay, 0ms);
    }

    @keyframes ocRevealUp {
        from { opacity: 0; transform: translateY(12px); }
        to   { opacity: 1; transform: translateY(0); }
    }
    @keyframes ocShimmerBorder {
        0%   { background-position: 0% 50%; }
        50%  { background-position: 100% 50%; }
        100% { background-position: 0% 50%; }
    }
    @keyframes ocPulseRing {
        0%   { transform: scale(0.9); opacity: 0.85; }
        70%  { transform: scale(2.1); opacity: 0; }
        100% { transform: scale(2.1); opacity: 0; }
    }
    @keyframes ocFlowPulse {
        0%   { stroke-dashoffset: 218; }
        100% { stroke-dashoffset: 0; }
    }

    /* =========================================================================
       INTERACTIVE CLICK-TO-INSPECT SLIDE-OVER DRAWER
       ========================================================================= */
    .oc-drawer-backdrop {
        position: fixed;
        inset: 0;
        z-index: 1080;
        background: rgba(9, 6, 6, 0.68);
        backdrop-filter: blur(4px);
        -webkit-backdrop-filter: blur(4px);
        opacity: 0;
        pointer-events: none;
        transition: opacity 0.25s ease;
    }
    .oc-drawer-backdrop.is-open {
        opacity: 1;
        pointer-events: auto;
    }
    .oc-drawer {
        position: fixed;
        top: 0;
        right: 0;
        bottom: 0;
        z-index: 1085;
        width: min(440px, 94vw);
        background: linear-gradient(180deg, #1B1313 0%, #140E0E 100%);
        border-left: 1px solid rgba(221, 162, 158, 0.22);
        box-shadow: -20px 0 56px rgba(0, 0, 0, 0.65);
        color: #FCF8F8;
        display: flex;
        flex-direction: column;
        transform: translateX(102%);
        transition: transform 0.32s cubic-bezier(0.22, 1, 0.36, 1);
        overflow: hidden;
    }
    .oc-drawer.is-open {
        transform: translateX(0);
    }
    .oc-drawer-head {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 14px;
        padding: 22px 22px 18px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.07);
        background: radial-gradient(360px 140px at 10% 0%, rgba(221, 162, 158, 0.14), transparent 72%);
    }
    .oc-drawer-identity {
        display: flex;
        align-items: center;
        gap: 13px;
        min-width: 0;
        flex: 1 1 0%;
    }
    .oc-drawer-avatar {
        width: 48px;
        height: 48px;
        border-radius: 14px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 1rem;
        font-weight: 700;
        background: linear-gradient(135deg, rgba(221, 162, 158, 0.24), rgba(216, 180, 128, 0.18));
        border: 1px solid rgba(221, 162, 158, 0.38);
        color: #FCF8F8;
        flex-shrink: 0;
    }
    .oc-drawer-name {
        font-family: 'Playfair Display', serif;
        font-size: 1.2rem;
        font-weight: 700;
        color: #FCF8F8;
        margin: 0 0 2px;
        line-height: 1.25;
        word-break: break-word;
    }
    .oc-drawer-role {
        font-size: 0.8rem;
        color: #DDA29E;
        font-weight: 600;
    }
    .oc-drawer-branch {
        font-size: 0.73rem;
        color: #A39393;
        margin-top: 2px;
    }
    .oc-drawer-close {
        border: 1px solid rgba(255, 255, 255, 0.10);
        background: rgba(255, 255, 255, 0.04);
        color: #D8C7C5;
        width: 32px;
        height: 32px;
        border-radius: 10px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        flex-shrink: 0;
        transition: all 0.18s ease;
    }
    .oc-drawer-close:hover {
        background: rgba(221, 162, 158, 0.16);
        border-color: rgba(221, 162, 158, 0.4);
        color: #FFFFFF;
    }

    .oc-drawer-body {
        flex: 1 1 auto;
        overflow-y: auto;
        padding: 18px 22px 24px;
        display: flex;
        flex-direction: column;
        gap: 18px;
    }
    .oc-drawer-section {
        display: flex;
        flex-direction: column;
        gap: 9px;
        padding-bottom: 16px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
    }
    .oc-drawer-section:last-child {
        border-bottom: none;
        padding-bottom: 0;
    }
    .oc-drawer-label {
        font-size: 0.67rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.11em;
        color: #D8B480;
    }
    .oc-drawer-kpi-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        padding: 12px 14px;
        border-radius: 12px;
        background: rgba(255, 255, 255, 0.03);
        border: 1px solid rgba(255, 255, 255, 0.07);
    }
    .oc-drawer-kpi-score {
        font-size: 1.45rem;
        font-weight: 800;
        line-height: 1.1;
    }
    .oc-drawer-kpi-score.is-good { color: #6EE7B7; }
    .oc-drawer-kpi-score.is-warn { color: #E2B478; }
    .oc-drawer-kpi-score.is-risk { color: #FDA4AF; }
    .oc-drawer-kpi-score.is-neutral { color: #DDA29E; }
    .oc-drawer-pillars {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 8px;
    }
    .oc-drawer-pillar-item {
        padding: 8px 10px;
        border-radius: 10px;
        background: rgba(255, 255, 255, 0.025);
        border: 1px solid rgba(255, 255, 255, 0.055);
        min-width: 0;
    }
    .oc-drawer-pillar-k {
        font-size: 0.68rem;
        color: #A39393;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }
    .oc-drawer-pillar-v {
        font-size: 0.82rem;
        font-weight: 700;
        color: #FCF8F8;
        margin-top: 2px;
    }

    .oc-drawer-chain-btn {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        width: 100%;
        padding: 9px 12px;
        border-radius: 10px;
        background: rgba(255, 255, 255, 0.03);
        border: 1px solid rgba(255, 255, 255, 0.07);
        color: #FCF8F8;
        text-align: left;
        cursor: pointer;
        transition: all 0.18s ease;
    }
    .oc-drawer-chain-btn:hover {
        border-color: rgba(221, 162, 158, 0.42);
        background: rgba(221, 162, 158, 0.09);
    }
    .oc-drawer-reports-grid {
        display: flex;
        flex-direction: column;
        gap: 6px;
        max-height: 210px;
        overflow-y: auto;
    }

    .oc-drawer-bullets {
        list-style: none;
        padding: 0;
        margin: 0;
        display: flex;
        flex-direction: column;
        gap: 8px;
    }
    .oc-drawer-bullets li {
        position: relative;
        padding-left: 16px;
        font-size: 0.8rem;
        line-height: 1.45;
        color: #E5D7D5;
    }
    .oc-drawer-bullets li::before {
        content: "";
        position: absolute;
        left: 0;
        top: 8px;
        width: 6px;
        height: 6px;
        border-radius: 50%;
        background: #DDA29E;
    }
    .oc-drawer-cadence {
        font-size: 0.74rem;
        color: #D8B480;
        padding: 9px 12px;
        border-radius: 10px;
        background: rgba(216, 180, 128, 0.08);
        border-left: 2px solid rgba(216, 180, 128, 0.65);
        line-height: 1.45;
    }

    .oc-drawer-footer {
        padding: 15px 22px 18px;
        border-top: 1px solid rgba(255, 255, 255, 0.07);
        background: rgba(20, 14, 14, 0.96);
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
    }
    .oc-drawer-cta {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 7px;
        flex: 1 1 130px;
        padding: 9px 13px;
        border-radius: 10px;
        font-size: 0.77rem;
        font-weight: 700;
        text-decoration: none;
        transition: all 0.18s ease;
        white-space: nowrap;
    }
    .oc-drawer-cta.is-primary {
        background: linear-gradient(135deg, #E5B8A8, #DDA29E);
        color: #140E0E;
    }
    .oc-drawer-cta.is-primary:hover {
        filter: brightness(1.06);
        color: #140E0E;
    }
    .oc-drawer-cta.is-ghost {
        background: rgba(255, 255, 255, 0.045);
        border: 1px solid rgba(221, 162, 158, 0.28);
        color: #FCF8F8;
    }
    .oc-drawer-cta.is-ghost:hover {
        background: rgba(221, 162, 158, 0.14);
        border-color: rgba(221, 162, 158, 0.5);
        color: #FFFFFF;
    }

    /* Container-Query & Responsive Breakpoints — Guaranteed Zero Horizontal Overflow */
    @container (max-width: 860px) {
        .oc-dept-grid {
            grid-template-columns: repeat(2, minmax(0, 1fr));
        }
    }
    @container (max-width: 560px) {
        .oc-dept-grid {
            grid-template-columns: 1fr;
        }
        .oc-node-wrap-exec {
            min-width: 0;
            max-width: 100%;
            flex: 1 1 100%;
        }
        .oc-ea-shell {
            min-width: 0;
            max-width: 100%;
        }
        .oc-svg-ea-to-depts {
            display: none;
        }
    }
    @media (max-width: 1199px) {
        .oc-dept-grid {
            grid-template-columns: repeat(2, minmax(0, 1fr));
        }
    }
    @media (max-width: 767px) {
        .oc-canvas {
            padding: 18px 14px 24px;
        }
        .oc-dept-grid {
            grid-template-columns: 1fr;
        }
        .oc-node-wrap-exec {
            min-width: 0;
            max-width: 100%;
            flex: 1 1 100%;
        }
        .oc-ea-shell {
            max-width: 100%;
            min-width: 0;
        }
        .oc-svg-ea-to-depts {
            display: none;
        }
        .oc-controls-right {
            justify-content: flex-start;
        }
        .oc-search-wrap {
            min-width: 0;
            flex: 1 1 100%;
        }
    }

    /* Accessibility: Respect Reduced Motion */
    @media (prefers-reduced-motion: reduce) {
        .oc-animate-in {
            opacity: 1 !important;
            transform: none !important;
            animation: none !important;
        }
        .oc-ea-shell,
        .oc-pulse-dot::after,
        .oc-conn-pulse {
            animation: none !important;
        }
        .oc-node,
        .oc-node-wrap-exec,
        .oc-ea-shell,
        .oc-dept-col,
        .oc-reports-accordion,
        .oc-drawer,
        .oc-drawer-backdrop {
            transition: none !important;
        }
    }
</style>

<div class="oc-canvas" id="orgChartCanvas">
    <div class="oc-head">
        <div>
            <h2 class="oc-title">Organization Chart</h2>
            <p class="oc-sub">Live reporting structure across Laleen Beauty Salon &amp; remote operations. Click any team member to inspect live KPIs, ownership scope, and direct profile links.</p>
        </div>
        <div class="oc-head-meta">
            <span class="oc-stat-pill">
                <span class="oc-stat-pill-dot" aria-hidden="true"></span>
                {{ (int) ($org['active_count'] ?? 0) }} Active Team Members
            </span>
        </div>
    </div>

    {{-- Top Interactive Filter, Search & Layout Control Bar --}}
    <div class="oc-toolbar" id="ocToolbar">
        <div class="oc-filter-group" role="tablist" aria-label="Filter organization chart">
            <button type="button" class="oc-filter-pill is-active" data-oc-filter="all">All</button>
            <button type="button" class="oc-filter-pill" data-oc-filter="leadership">Leadership</button>
            <button type="button" class="oc-filter-pill" data-oc-filter="old_airport">Old Airport</button>
            <button type="button" class="oc-filter-pill" data-oc-filter="al_wakrah">Al Wakrah</button>
            <button type="button" class="oc-filter-pill" data-oc-filter="remote">Remote Team</button>
        </div>

        <div class="oc-controls-right">
            <div class="oc-search-wrap">
                <i class="bx bx-search oc-search-icon" aria-hidden="true"></i>
                <input type="text"
                       class="oc-search-input"
                       id="ocSearchInput"
                       placeholder="Search name or role..."
                       autocomplete="off"
                       aria-label="Search organization chart by name or role">
                <button type="button" class="oc-search-clear d-none" id="ocSearchClear" aria-label="Clear search">&times;</button>
            </div>

            <button type="button" class="oc-ctrl-btn" id="ocToggleFloorBtn" data-floor-expanded="true" title="Toggle branch floor staff lists">
                <i class="bx bx-collapse-vertical"></i>
                <span>Collapse Floor Staff</span>
            </button>

            <div class="oc-seg-group" aria-label="Department grid layout">
                <button type="button" class="oc-seg-btn is-active" data-oc-layout="grid" title="Responsive 3×2 Grid">Grid</button>
                <button type="button" class="oc-seg-btn" data-oc-layout="panorama" title="All 6 Departments Side-by-Side">6-Col</button>
            </div>

            <button type="button" class="oc-ctrl-btn d-none" id="ocZoomToggleBtn" data-zoom="100" title="Toggle 6-column zoom">
                <i class="bx bx-zoom-out"></i>
                <span>85%</span>
            </button>
        </div>
    </div>

    <div class="oc-search-meta d-none" id="ocSearchMeta">
        <span id="ocSearchMetaText"></span>
        <button type="button" class="oc-collapse-btn" id="ocResetFiltersBtn">Reset view</button>
    </div>

    {{-- Tier 1 (Top): Executive Leadership — Co-Owners centered side-by-side --}}
    <div class="oc-exec-tier" data-org-tier="executive">
        <div class="oc-tier-label">Executive Leadership</div>
        <div class="oc-exec-pair">
            @foreach ($leaders as $idx => $leader)
                @php
                    $leaderNodeId = $leader['node_id'] ?? ('exec-' . $idx);
                    $leaderHref = ! empty($leader['profile_url']) ? $leader['profile_url'] : '#';
                    $leaderSearch = strtolower(trim(($leader['name'] ?? '') . ' ' . ($leader['role_label'] ?? '') . ' executive leadership'));
                @endphp
                <div class="oc-node-wrap-exec oc-animate-in"
                     style="--oc-delay: {{ 40 + ($idx * 60) }}ms;"
                     data-oc-exec-card
                     data-oc-filter-group="leadership"
                     data-oc-node-id="{{ $leaderNodeId }}">
                    <a href="{{ $leaderHref }}"
                       class="oc-node is-exec"
                       data-oc-inspect="{{ $leaderNodeId }}"
                       data-oc-search="{{ $leaderSearch }}"
                       title="{{ $leader['name'] }} — {{ $leader['role_label'] }}">
                        <div class="oc-avatar">{{ $leader['initials'] }}</div>
                        <div class="oc-text-block">
                            <div class="oc-node-head-row">
                                <div class="oc-name">{{ $leader['name'] }}</div>
                                @if (($leader['ea_unread'] ?? 0) > 0)
                                    <span class="oc-ea-badge" title="Active EA Inbox items">{{ $leader['ea_unread'] }}</span>
                                @endif
                            </div>
                            <div class="oc-role">{{ $leader['role_label'] }}</div>
                            @if (! empty($leader['kpi_label']))
                                <div class="oc-meta-row">
                                    <span class="oc-kpi-chip is-{{ $leader['kpi_tone'] ?? 'neutral' }}" title="Live KPI Score">KPI {{ $leader['kpi_label'] }}</span>
                                </div>
                            @endif
                        </div>
                    </a>
                </div>
            @endforeach
        </div>
    </div>

    {{-- Animated SVG Connector: Tier 1 Executive Leadership -> Tier 2 Laleen EA --}}
    <svg class="oc-svg-connector oc-svg-exec-to-ea" id="ocSvgExecToEa" viewBox="0 0 420 44" preserveAspectRatio="none" aria-hidden="true">
        <defs>
            <linearGradient id="ocPulseGrad" x1="0%" y1="0%" x2="100%" y2="0%">
                <stop offset="0%" stop-color="#DDA29E" stop-opacity="0" />
                <stop offset="50%" stop-color="#F6D5B0" stop-opacity="0.95" />
                <stop offset="100%" stop-color="#DDA29E" stop-opacity="0" />
            </linearGradient>
        </defs>
        <path class="oc-conn-base" d="M 120 0 C 120 22, 210 18, 210 44" />
        <path class="oc-conn-base" d="M 300 0 C 300 22, 210 18, 210 44" />
        <path class="oc-conn-pulse" d="M 120 0 C 120 22, 210 18, 210 44" />
        <path class="oc-conn-pulse" d="M 300 0 C 300 22, 210 18, 210 44" style="animation-delay: 0.45s;" />
    </svg>

    {{-- Tier 2 (Middle): Operations Bridge — Laleen EA Glowing Rose-Gold Hub --}}
    @if ($eaNode)
        @php
            $eaNodeId = $eaNode['node_id'] ?? 'ea-hub';
            $eaSearch = strtolower(trim(($eaNode['name'] ?? '') . ' ' . ($eaNode['role_label'] ?? '') . ' ai chief of staff operations bridge'));
        @endphp
        <div class="oc-ea-row" data-org-tier="operations-bridge">
            <div class="oc-ea-shell oc-animate-in"
                 style="--oc-delay: 150ms;"
                 id="ocEaHubShell"
                 data-oc-filter-group="leadership"
                 data-oc-node-id="{{ $eaNodeId }}">
                <a href="{{ $eaNode['profile_url'] }}"
                   class="oc-ea-card"
                   data-oc-inspect="{{ $eaNodeId }}"
                   data-oc-search="{{ $eaSearch }}"
                   title="{{ $eaNode['name'] }} — {{ $eaNode['role_label'] }}">
                    <div class="oc-ea-orb"><i class="bx bx-radar fs-5"></i></div>
                    <div class="oc-text-block">
                        <div class="oc-name">{{ $eaNode['name'] }}</div>
                        <div class="oc-role">{{ $eaNode['role_label'] }}</div>
                    </div>
                    <div class="oc-badges-inline">
                        <span class="oc-ea-live-badge" title="Active AI Chief of Staff orchestration">
                            <span class="oc-pulse-dot" aria-hidden="true"></span>
                            Live
                        </span>
                        @if (($eaNode['ea_unread'] ?? 0) > 0)
                            <span class="oc-ea-badge" title="Open EA Inbox team threads">{{ $eaNode['ea_unread'] }}</span>
                        @endif
                    </div>
                </a>
            </div>
        </div>

        {{-- Animated SVG Connector: Tier 2 Laleen EA -> Tier 3 Departments --}}
        <svg class="oc-svg-connector oc-svg-ea-to-depts" id="ocSvgEaToDepts" viewBox="0 0 960 46" preserveAspectRatio="none" aria-hidden="true">
            <path class="oc-conn-base" d="M 480 0 L 480 22" />
            <path class="oc-conn-base" d="M 160 46 C 160 22, 480 22, 480 22 C 480 22, 800 22, 800 46" />
            <path class="oc-conn-base" d="M 480 22 L 480 46" />
            <path class="oc-conn-pulse" d="M 480 0 L 480 22 C 480 22, 160 22, 160 46" />
            <path class="oc-conn-pulse" d="M 480 0 L 480 46" style="animation-delay: 0.6s;" />
            <path class="oc-conn-pulse" d="M 480 0 L 480 22 C 480 22, 800 22, 800 46" style="animation-delay: 1.2s;" />
        </svg>
    @endif

    {{-- Tier 3 (Bottom): 6 Breathable Department Cards (3×2 default, Panorama 6-Col optional) --}}
    <div class="oc-dept-viewport" id="ocDeptViewport">
        <div class="oc-dept-grid" id="ocDeptGrid" data-org-tier="departments">
            @foreach ($departments as $deptIdx => $dept)
                @php
                    $deptKey = $dept['key'] ?? ('dept-' . $deptIdx);
                    $deptAccent = $dept['accent'] ?? 'blush';
                    $deptIcon = $dept['icon'] ?? 'bx-briefcase';
                    $deptGroup = $dept['filter_group'] ?? 'remote';
                    $isCollapsible = ! empty($dept['collapsible_reports']);
                    $reports = $dept['reports'] ?? [];
                @endphp
                <section class="oc-dept-col oc-animate-in"
                         style="--oc-delay: {{ 210 + ($deptIdx * 55) }}ms;"
                         data-org-dept="{{ $deptKey }}"
                         data-dept-accent="{{ $deptAccent }}"
                         data-oc-filter-group="{{ $deptGroup }}">
                    <div class="oc-dept-header">
                        <div class="oc-dept-title-wrap">
                            <span class="oc-dept-icon" aria-hidden="true"><i class="bx {{ $deptIcon }}"></i></span>
                            <span class="oc-dept-title" title="{{ $dept['title'] }}">{{ $dept['title'] }}</span>
                        </div>
                        @if (! empty($dept['headcount']))
                            <span class="oc-dept-count-pill" title="{{ $dept['headcount'] }} active team {{ $dept['headcount'] === 1 ? 'member' : 'members' }}">{{ $dept['headcount'] }}</span>
                        @endif
                    </div>

                    {{-- Department Lead / Branch Manager --}}
                    @if (! empty($dept['lead']))
                        @php
                            $lead = $dept['lead'];
                            $leadNodeId = $lead['node_id'] ?? ('lead-' . $deptKey);
                            $leadHref = ! empty($lead['profile_url']) ? $lead['profile_url'] : '#';
                            $leadSearch = strtolower(trim(($lead['name'] ?? '') . ' ' . ($lead['role_label'] ?? '') . ' ' . ($dept['title'] ?? '')));
                        @endphp
                        <a href="{{ $leadHref }}"
                           class="oc-node is-lead"
                           data-oc-inspect="{{ $leadNodeId }}"
                           data-oc-node-id="{{ $leadNodeId }}"
                           data-oc-search="{{ $leadSearch }}"
                           data-oc-dept-key="{{ $deptKey }}"
                           title="{{ $lead['name'] }} — {{ $lead['role_label'] }}">
                            <div class="oc-avatar">{{ $lead['initials'] }}</div>
                            <div class="oc-text-block">
                                <div class="oc-node-head-row">
                                    <div class="oc-name">{{ $lead['name'] }}</div>
                                    @if (($lead['ea_unread'] ?? 0) > 0)
                                        <span class="oc-ea-badge" title="{{ $lead['ea_unread'] }} active EA Inbox {{ $lead['ea_unread'] === 1 ? 'item' : 'items' }}">{{ $lead['ea_unread'] }}</span>
                                    @endif
                                </div>
                                <div class="oc-role">{{ $lead['role_label'] }}</div>
                                @if (! empty($lead['kpi_label']))
                                    <div class="oc-meta-row">
                                        <span class="oc-kpi-chip is-{{ $lead['kpi_tone'] ?? 'neutral' }}" title="Live KPI Score: {{ $lead['kpi_badge'] ?? $lead['kpi_label'] }}">KPI {{ $lead['kpi_label'] }}</span>
                                    </div>
                                @endif
                            </div>
                        </a>
                    @else
                        <div class="oc-empty-slot">No active lead assigned</div>
                    @endif

                    {{-- Direct Reports / Branch Floor Staff --}}
                    @if (! empty($dept['reports_label']))
                        <div class="oc-reports-header">
                            <span class="oc-reports-label">{{ $dept['reports_label'] }} ({{ count($reports) }})</span>
                            @if ($isCollapsible)
                                <button type="button"
                                        class="oc-collapse-btn"
                                        data-oc-dept-toggle="{{ $deptKey }}"
                                        aria-expanded="true">
                                    <span>Hide</span>
                                    <i class="bx bx-chevron-down"></i>
                                </button>
                            @endif
                        </div>

                        <div class="oc-reports-accordion" data-oc-reports-panel="{{ $deptKey }}" @if ($isCollapsible) data-oc-floor-panel="1" @endif>
                            <div class="oc-reports-accordion-inner">
                                <div class="oc-reports-list">
                                    @forelse ($reports as $repIdx => $rep)
                                        @php
                                            $repNodeId = $rep['node_id'] ?? ('rep-' . $deptKey . '-' . $repIdx);
                                            $repHref = ! empty($rep['profile_url']) ? $rep['profile_url'] : '#';
                                            $repSearch = strtolower(trim(($rep['name'] ?? '') . ' ' . ($rep['role_label'] ?? '') . ' ' . ($dept['title'] ?? '')));
                                        @endphp
                                        <a href="{{ $repHref }}"
                                           class="oc-node is-report oc-animate-in"
                                           style="--oc-delay: {{ 270 + ($deptIdx * 45) + min($repIdx * 24, 240) }}ms;"
                                           data-oc-inspect="{{ $repNodeId }}"
                                           data-oc-node-id="{{ $repNodeId }}"
                                           data-oc-search="{{ $repSearch }}"
                                           data-oc-dept-key="{{ $deptKey }}"
                                           title="{{ $rep['name'] }} — {{ $rep['role_label'] }}">
                                            <div class="oc-avatar">{{ $rep['initials'] }}</div>
                                            <div class="oc-text-block">
                                                <div class="oc-node-head-row">
                                                    <div class="oc-name">{{ $rep['name'] }}</div>
                                                    @if (($rep['ea_unread'] ?? 0) > 0)
                                                        <span class="oc-ea-badge" title="{{ $rep['ea_unread'] }} active EA Inbox {{ $rep['ea_unread'] === 1 ? 'item' : 'items' }}">{{ $rep['ea_unread'] }}</span>
                                                    @endif
                                                </div>
                                                <div class="oc-role">{{ $rep['role_label'] }}</div>
                                                @if (! empty($rep['kpi_label']))
                                                    <div class="oc-meta-row">
                                                        <span class="oc-kpi-chip is-{{ $rep['kpi_tone'] ?? 'neutral' }}" title="Live KPI Score: {{ $rep['kpi_badge'] ?? $rep['kpi_label'] }}">KPI {{ $rep['kpi_label'] }}</span>
                                                    </div>
                                                @endif
                                            </div>
                                        </a>
                                    @empty
                                        <div class="oc-empty-slot">No active team members</div>
                                    @endforelse
                                </div>
                            </div>
                        </div>
                    @endif
                </section>
            @endforeach
        </div>
    </div>
</div>

{{-- Interactive Click-to-Inspect Slide-Over Drawer --}}
<div class="oc-drawer-backdrop" id="ocDrawerBackdrop" aria-hidden="true"></div>
<aside class="oc-drawer" id="ocInspectorDrawer" role="dialog" aria-modal="true" aria-labelledby="ocDrawerName" aria-hidden="true">
    <div class="oc-drawer-head">
        <div class="oc-drawer-identity">
            <div class="oc-drawer-avatar" id="ocDrawerAvatar">LA</div>
            <div class="oc-text-block">
                <h3 class="oc-drawer-name" id="ocDrawerName">Team Member</h3>
                <div class="oc-drawer-role" id="ocDrawerRole">Role</div>
                <div class="oc-drawer-branch" id="ocDrawerBranch">Department</div>
            </div>
        </div>
        <button type="button" class="oc-drawer-close" id="ocDrawerClose" aria-label="Close inspector">
            <i class="bx bx-x fs-5"></i>
        </button>
    </div>

    <div class="oc-drawer-body" id="ocDrawerBody"></div>

    <div class="oc-drawer-footer" id="ocDrawerFooter"></div>
</aside>

<script>
(function () {
    const canvas = document.getElementById('orgChartCanvas');
    if (!canvas || canvas.dataset.ocBound === '1') return;
    canvas.dataset.ocBound = '1';

    const OC_NODES = @json($ocNodeRegistry);
    const filterPills = canvas.querySelectorAll('[data-oc-filter]');
    const searchInput = document.getElementById('ocSearchInput');
    const searchClear = document.getElementById('ocSearchClear');
    const searchMeta = document.getElementById('ocSearchMeta');
    const searchMetaText = document.getElementById('ocSearchMetaText');
    const resetFiltersBtn = document.getElementById('ocResetFiltersBtn');
    const toggleFloorBtn = document.getElementById('ocToggleFloorBtn');
    const layoutBtns = canvas.querySelectorAll('[data-oc-layout]');
    const zoomToggleBtn = document.getElementById('ocZoomToggleBtn');
    const deptViewport = document.getElementById('ocDeptViewport');
    const svgExecToEa = document.getElementById('ocSvgExecToEa');
    const svgEaToDepts = document.getElementById('ocSvgEaToDepts');
    const eaHubShell = document.getElementById('ocEaHubShell');
    const execCards = canvas.querySelectorAll('[data-oc-exec-card]');
    const deptCols = canvas.querySelectorAll('.oc-dept-col');
    const allInspectable = canvas.querySelectorAll('[data-oc-inspect]');

    const drawerBackdrop = document.getElementById('ocDrawerBackdrop');
    const drawer = document.getElementById('ocInspectorDrawer');
    const drawerAvatar = document.getElementById('ocDrawerAvatar');
    const drawerName = document.getElementById('ocDrawerName');
    const drawerRole = document.getElementById('ocDrawerRole');
    const drawerBranch = document.getElementById('ocDrawerBranch');
    const drawerBody = document.getElementById('ocDrawerBody');
    const drawerFooter = document.getElementById('ocDrawerFooter');
    const drawerClose = document.getElementById('ocDrawerClose');

    let activeFilter = 'all';
    let searchQuery = '';

    function esc(str) {
        const div = document.createElement('div');
        div.textContent = str == null ? '' : String(str);
        return div.innerHTML;
    }

    /* ---------- 1. PER-DEPARTMENT & GLOBAL FLOOR ACCORDION ---------- */
    function setDeptCollapsed(deptKey, collapsed) {
        const panel = canvas.querySelector(`[data-oc-reports-panel="${deptKey}"]`);
        const col = canvas.querySelector(`.oc-dept-col[data-org-dept="${deptKey}"]`);
        const btn = canvas.querySelector(`[data-oc-dept-toggle="${deptKey}"]`);
        if (!panel || !col) return;
        panel.classList.toggle('is-collapsed', collapsed);
        col.classList.toggle('is-reports-collapsed', collapsed);
        if (btn) {
            btn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
            const label = btn.querySelector('span');
            if (label) label.textContent = collapsed ? 'Show' : 'Hide';
        }
    }

    function syncGlobalFloorBtn() {
        if (!toggleFloorBtn) return;
        const floorPanels = Array.from(canvas.querySelectorAll('[data-oc-floor-panel="1"]'));
        if (!floorPanels.length) {
            toggleFloorBtn.classList.add('d-none');
            return;
        }
        const anyExpanded = floorPanels.some(p => !p.classList.contains('is-collapsed'));
        toggleFloorBtn.dataset.floorExpanded = anyExpanded ? 'true' : 'false';
        const icon = toggleFloorBtn.querySelector('i');
        const span = toggleFloorBtn.querySelector('span');
        if (icon) icon.className = anyExpanded ? 'bx bx-collapse-vertical' : 'bx bx-expand-vertical';
        if (span) span.textContent = anyExpanded ? 'Collapse Floor Staff' : 'Expand All';
    }

    canvas.querySelectorAll('[data-oc-dept-toggle]').forEach(btn => {
        btn.addEventListener('click', () => {
            const key = btn.getAttribute('data-oc-dept-toggle');
            const panel = canvas.querySelector(`[data-oc-reports-panel="${key}"]`);
            if (!panel) return;
            setDeptCollapsed(key, !panel.classList.contains('is-collapsed'));
            syncGlobalFloorBtn();
        });
    });

    toggleFloorBtn?.addEventListener('click', () => {
        const currentlyExpanded = toggleFloorBtn.dataset.floorExpanded === 'true';
        canvas.querySelectorAll('[data-oc-floor-panel="1"]').forEach(panel => {
            setDeptCollapsed(panel.getAttribute('data-oc-reports-panel'), currentlyExpanded);
        });
        syncGlobalFloorBtn();
    });
    syncGlobalFloorBtn();

    /* ---------- 2. LAYOUT & PANORAMA ZOOM TOGGLE ---------- */
    layoutBtns.forEach(btn => {
        btn.addEventListener('click', () => {
            const mode = btn.getAttribute('data-oc-layout');
            layoutBtns.forEach(b => b.classList.toggle('is-active', b === btn));
            const isPanorama = mode === 'panorama';
            deptViewport?.classList.toggle('is-panorama', isPanorama);
            if (!isPanorama) {
                deptViewport?.classList.remove('is-zoom-85');
            }
            zoomToggleBtn?.classList.toggle('d-none', !isPanorama);
        });
    });

    zoomToggleBtn?.addEventListener('click', () => {
        const is85 = deptViewport?.classList.toggle('is-zoom-85');
        const span = zoomToggleBtn.querySelector('span');
        const icon = zoomToggleBtn.querySelector('i');
        zoomToggleBtn.classList.toggle('is-active', Boolean(is85));
        if (span) span.textContent = is85 ? '100%' : '85%';
        if (icon) icon.className = is85 ? 'bx bx-zoom-in' : 'bx bx-zoom-out';
    });

    /* ---------- 3. FILTER PILLS & INSTANT SEARCH ---------- */
    function applyFiltersAndSearch(scrollToFirst) {
        const q = searchQuery.trim().toLowerCase();
        searchClear?.classList.toggle('d-none', q === '');

        let matchCount = 0;
        let firstMatchEl = null;

        // Reset states
        execCards.forEach(el => {
            const matchFilter = activeFilter === 'all' || activeFilter === 'leadership';
            const link = el.querySelector('[data-oc-search]');
            const matchSearch = q === '' || (link?.dataset.ocSearch || '').includes(q);
            el.classList.toggle('is-dimmed', !(matchFilter && matchSearch));
            link?.classList.toggle('is-search-hit', q !== '' && matchSearch);
            if (q !== '' && matchSearch) {
                matchCount++;
                if (!firstMatchEl) firstMatchEl = el;
            }
        });

        if (eaHubShell) {
            const matchFilter = activeFilter === 'all' || activeFilter === 'leadership';
            const link = eaHubShell.querySelector('[data-oc-search]');
            const matchSearch = q === '' || (link?.dataset.ocSearch || '').includes(q);
            eaHubShell.classList.toggle('is-dimmed', !(matchFilter && matchSearch));
            link?.classList.toggle('is-search-hit', q !== '' && matchSearch);
            if (q !== '' && matchSearch) {
                matchCount++;
                if (!firstMatchEl) firstMatchEl = eaHubShell;
            }
        }

        deptCols.forEach(col => {
            const group = col.getAttribute('data-oc-filter-group') || 'remote';
            const deptKey = col.getAttribute('data-org-dept') || '';
            const filterMatch = activeFilter === 'all' || group === activeFilter;

            const nodes = col.querySelectorAll('[data-oc-search]');
            let deptHasSearchHit = false;

            nodes.forEach(nodeEl => {
                const hay = nodeEl.dataset.ocSearch || '';
                const hit = q !== '' && hay.includes(q);
                nodeEl.classList.toggle('is-search-hit', hit);
                nodeEl.classList.toggle('is-dimmed', q !== '' && !hit);
                if (hit) {
                    deptHasSearchHit = true;
                    matchCount++;
                    if (!firstMatchEl) firstMatchEl = nodeEl;
                }
            });

            if (q !== '' && deptHasSearchHit) {
                setDeptCollapsed(deptKey, false);
                syncGlobalFloorBtn();
            }

            const showCol = q !== '' ? deptHasSearchHit : filterMatch;
            col.classList.toggle('is-dimmed', !showCol);
        });

        const isFiltering = activeFilter !== 'all' || q !== '';
        if (searchMeta && searchMetaText) {
            if (q !== '') {
                searchMeta.classList.remove('d-none');
                searchMetaText.textContent = matchCount > 0
                    ? `Found ${matchCount} matching team ${matchCount === 1 ? 'member' : 'members'} for "${searchQuery.trim()}".`
                    : `No team members matched "${searchQuery.trim()}".`;
            } else if (activeFilter !== 'all') {
                const activePillLabel = canvas.querySelector(`.oc-filter-pill[data-oc-filter="${activeFilter}"]`)?.textContent?.trim() || activeFilter;
                searchMeta.classList.remove('d-none');
                searchMetaText.textContent = `Highlighting: ${activePillLabel}`;
            } else {
                searchMeta.classList.add('d-none');
            }
        }

        if (scrollToFirst && firstMatchEl) {
            firstMatchEl.scrollIntoView({ behavior: 'smooth', block: 'center', inline: 'center' });
        }
    }

    filterPills.forEach(pill => {
        pill.addEventListener('click', () => {
            activeFilter = pill.getAttribute('data-oc-filter') || 'all';
            filterPills.forEach(p => p.classList.toggle('is-active', p === pill));
            applyFiltersAndSearch(false);
        });
    });

    searchInput?.addEventListener('input', () => {
        searchQuery = searchInput.value;
        applyFiltersAndSearch(false);
    });
    searchInput?.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            applyFiltersAndSearch(true);
        } else if (e.key === 'Escape') {
            searchInput.value = '';
            searchQuery = '';
            applyFiltersAndSearch(false);
        }
    });
    searchClear?.addEventListener('click', () => {
        if (searchInput) {
            searchInput.value = '';
            searchInput.focus();
        }
        searchQuery = '';
        applyFiltersAndSearch(false);
    });
    resetFiltersBtn?.addEventListener('click', () => {
        activeFilter = 'all';
        searchQuery = '';
        if (searchInput) searchInput.value = '';
        filterPills.forEach(p => p.classList.toggle('is-active', p.getAttribute('data-oc-filter') === 'all'));
        applyFiltersAndSearch(false);
    });

    /* ---------- 4. HOVER REPORTING-LINE HIGHLIGHT ---------- */
    function highlightReportingPath(deptCol, active) {
        if (deptCol) deptCol.classList.toggle('is-path-active', active);
        svgEaToDepts?.classList.toggle('is-path-active', active);
        svgExecToEa?.classList.toggle('is-path-active', active);
        eaHubShell?.classList.toggle('is-path-active', active);
        execCards.forEach(c => c.classList.toggle('is-path-active', active));
    }

    deptCols.forEach(col => {
        col.addEventListener('mouseenter', () => highlightReportingPath(col, true));
        col.addEventListener('mouseleave', () => highlightReportingPath(col, false));
    });
    if (eaHubShell) {
        eaHubShell.addEventListener('mouseenter', () => {
            svgExecToEa?.classList.toggle('is-path-active', true);
            execCards.forEach(c => c.classList.toggle('is-path-active', true));
        });
        eaHubShell.addEventListener('mouseleave', () => {
            svgExecToEa?.classList.toggle('is-path-active', false);
            execCards.forEach(c => c.classList.toggle('is-path-active', false));
        });
    }

    /* ---------- 5. CLICK-TO-INSPECT SLIDE-OVER DRAWER ---------- */
    function ensureDrawerInBody() {
        if (drawerBackdrop && drawerBackdrop.parentElement !== document.body) {
            document.body.appendChild(drawerBackdrop);
        }
        if (drawer && drawer.parentElement !== document.body) {
            document.body.appendChild(drawer);
        }
    }

    function openInspector(nodeId) {
        const node = OC_NODES[nodeId];
        if (!node || !drawer) return;

        ensureDrawerInBody();

        drawerAvatar.innerHTML = node.tier === 'bridge'
            ? '<i class="bx bx-radar fs-4"></i>'
            : esc(node.initials || 'L');
        drawerName.textContent = node.name || 'Team Member';
        drawerRole.textContent = node.role_label || '';
        drawerBranch.textContent = [node.department_label, node.branch_label && node.branch_label !== node.department_label ? node.branch_label : '']
            .filter(Boolean)
            .join(' · ');

        const sections = [];

        // A. Live KPI Score & Pillar Summary
        if (node.kpi_label || (node.kpi_pillars && node.kpi_pillars.length)) {
            const tone = node.kpi_tone || 'neutral';
            const scoreDisplay = node.kpi_score != null ? `${Number(node.kpi_score).toFixed(0)}%` : (node.kpi_label || 'Live');
            const pillarsHtml = (node.kpi_pillars || []).map(p => `
                <div class="oc-drawer-pillar-item">
                    <div class="oc-drawer-pillar-k" title="${esc(p.label)}">${esc(p.label)}</div>
                    <div class="oc-drawer-pillar-v">${esc(p.value)}</div>
                </div>
            `).join('');

            sections.push(`
                <div class="oc-drawer-section">
                    <div class="oc-drawer-label">Live KPI Snapshot</div>
                    <div class="oc-drawer-kpi-row">
                        <div>
                            <div class="oc-drawer-kpi-score is-${esc(tone)}">${esc(scoreDisplay)}</div>
                            <div style="font-size:0.74rem; color:#A39393; margin-top:2px;">${esc(node.kpi_badge || 'Current Month Attainment')}</div>
                        </div>
                        ${Number(node.ea_unread || 0) > 0 ? `<span class="oc-ea-badge" title="Active EA Inbox items">${Number(node.ea_unread)} EA Inbox</span>` : ''}
                    </div>
                    ${pillarsHtml ? `<div class="oc-drawer-pillars">${pillarsHtml}</div>` : ''}
                </div>
            `);
        } else if (Number(node.ea_unread || 0) > 0) {
            sections.push(`
                <div class="oc-drawer-section">
                    <div class="oc-drawer-label">EA Inbox Activity</div>
                    <div class="oc-drawer-kpi-row">
                        <span style="font-size:0.8rem; color:#E5D7D5;">Active threads awaiting follow-up</span>
                        <span class="oc-ea-badge">${Number(node.ea_unread)} Open</span>
                    </div>
                </div>
            `);
        }

        // B. Reporting Line (Reports To + Direct Reports)
        const repLines = [];
        if (node.reports_to && node.reports_to.name) {
            const targetId = node.reports_to.node_id && OC_NODES[node.reports_to.node_id] ? node.reports_to.node_id : '';
            repLines.push(`
                <div>
                    <div style="font-size:0.69rem; color:#9E8D8D; margin-bottom:5px;">Reports To</div>
                    <button type="button" class="oc-drawer-chain-btn" ${targetId ? `data-oc-jump="${esc(targetId)}"` : 'disabled'}>
                        <div class="oc-text-block">
                            <div class="oc-name" style="font-size:0.82rem;">${esc(node.reports_to.name)}</div>
                            <div class="oc-role">${esc(node.reports_to.role_label || '')}</div>
                        </div>
                        ${targetId ? '<i class="bx bx-chevron-right text-muted"></i>' : ''}
                    </button>
                </div>
            `);
        }
        if (Array.isArray(node.direct_reports) && node.direct_reports.length) {
            const directHtml = node.direct_reports.map(r => `
                <button type="button" class="oc-drawer-chain-btn" data-oc-jump="${esc(r.node_id)}">
                    <div class="oc-text-block">
                        <div class="oc-name" style="font-size:0.8rem;">${esc(r.name)}</div>
                        <div class="oc-role">${esc(r.role_label || '')}</div>
                    </div>
                    <div class="oc-badges-inline">
                        ${r.kpi_label ? `<span class="oc-kpi-chip is-neutral">${esc(r.kpi_label)}</span>` : ''}
                        <i class="bx bx-chevron-right text-muted"></i>
                    </div>
                </button>
            `).join('');
            repLines.push(`
                <div>
                    <div style="font-size:0.69rem; color:#9E8D8D; margin-bottom:5px;">Direct Reports (${node.direct_reports.length})</div>
                    <div class="oc-drawer-reports-grid">${directHtml}</div>
                </div>
            `);
        }
        if (repLines.length) {
            sections.push(`
                <div class="oc-drawer-section">
                    <div class="oc-drawer-label">Reporting Line</div>
                    ${repLines.join('')}
                </div>
            `);
        }

        // C. Non-KPI Operational Ownership (Single Source of Truth)
        const ownItems = Array.isArray(node.ownership_items) ? node.ownership_items : [];
        if (ownItems.length || node.monthly_prep_cadence) {
            sections.push(`
                <div class="oc-drawer-section">
                    <div class="oc-drawer-label">Operational Ownership</div>
                    ${ownItems.length ? `<ul class="oc-drawer-bullets">${ownItems.map(item => `<li>${esc(item)}</li>`).join('')}</ul>` : ''}
                    ${node.monthly_prep_cadence ? `<div class="oc-drawer-cadence">${esc(node.monthly_prep_cadence)}</div>` : ''}
                </div>
            `);
        }

        drawerBody.innerHTML = sections.join('') || '<div class="oc-empty-slot">No additional details available.</div>';

        // Quick Action Buttons Footer
        const actions = [];
        if (node.kpi_url) {
            actions.push(`<a href="${esc(node.kpi_url)}" class="oc-drawer-cta is-primary"><i class="bx bx-line-chart"></i>View KPI Scorecard</a>`);
        }
        if (node.profile_url) {
            const profileLabel = node.tier === 'bridge' ? 'Open AI Chief of Staff' : 'Open Staff Profile';
            actions.push(`<a href="${esc(node.profile_url)}" class="oc-drawer-cta ${!node.kpi_url ? 'is-primary' : 'is-ghost'}"><i class="bx bx-user-circle"></i>${profileLabel}</a>`);
        }
        if (node.ea_inbox_url) {
            const unreadBadge = Number(node.ea_unread || 0) > 0 ? ` (${Number(node.ea_unread)})` : '';
            actions.push(`<a href="${esc(node.ea_inbox_url)}" class="oc-drawer-cta is-ghost"><i class="bx bx-envelope"></i>Open EA Inbox${unreadBadge}</a>`);
        }
        drawerFooter.innerHTML = actions.join('');
        drawerFooter.classList.toggle('d-none', actions.length === 0);

        drawerBody.querySelectorAll('[data-oc-jump]').forEach(btn => {
            btn.addEventListener('click', () => {
                const target = btn.getAttribute('data-oc-jump');
                if (target && OC_NODES[target]) openInspector(target);
            });
        });

        drawerBackdrop?.classList.add('is-open');
        drawer.classList.add('is-open');
        drawerBackdrop?.setAttribute('aria-hidden', 'false');
        drawer.setAttribute('aria-hidden', 'false');
    }

    function closeInspector() {
        drawerBackdrop?.classList.remove('is-open');
        drawer?.classList.remove('is-open');
        drawerBackdrop?.setAttribute('aria-hidden', 'true');
        drawer?.setAttribute('aria-hidden', 'true');
    }

    allInspectable.forEach(el => {
        el.addEventListener('click', (e) => {
            // Preserve native middle/cmd/ctrl-click to open profile URL in new tab
            if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) {
                return;
            }
            const nodeId = el.getAttribute('data-oc-inspect');
            if (nodeId && OC_NODES[nodeId]) {
                e.preventDefault();
                openInspector(nodeId);
            }
        });
    });

    drawerClose?.addEventListener('click', closeInspector);
    drawerBackdrop?.addEventListener('click', closeInspector);
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && drawer?.classList.contains('is-open')) {
            closeInspector();
        }
    });
})();
</script>
