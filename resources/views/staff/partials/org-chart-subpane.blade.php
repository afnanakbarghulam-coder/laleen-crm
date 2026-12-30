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
       LALEEN LUXURY ORGANIZATION CHART — SINGLE-VIEWPORT 6-COL + ZERO-OVERFLOW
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
        width: 100%;
        max-width: 100%;
        background:
            radial-gradient(620px 260px at 50% 4%, rgba(216, 180, 128, 0.11), transparent 72%),
            radial-gradient(480px 240px at 50% 22%, rgba(221, 162, 158, 0.09), transparent 74%),
            var(--oc-bg);
        border: 1px solid rgba(221, 162, 158, 0.16);
        border-radius: 18px;
        padding: 20px 16px 24px;
        color: var(--oc-ink);
        overflow: hidden;
        box-sizing: border-box;
    }
    .oc-canvas *, .oc-canvas *::before, .oc-canvas *::after {
        box-sizing: border-box;
    }

    /* Clean Minimal Header */
    .oc-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 10px;
        padding-bottom: 14px;
        margin-bottom: 18px;
        border-bottom: 1px solid var(--oc-hairline);
    }
    .oc-title {
        font-family: 'Playfair Display', serif;
        font-size: 1.28rem;
        font-weight: 700;
        letter-spacing: 0.01em;
        color: var(--oc-ink);
        margin: 0 0 2px;
    }
    .oc-sub {
        font-size: 0.76rem;
        color: var(--oc-muted);
        margin: 0;
        line-height: 1.4;
    }
    .oc-stat-pill {
        display: inline-flex;
        align-items: center;
        gap: 7px;
        font-size: 0.72rem;
        font-weight: 600;
        color: var(--oc-blush);
        padding: 4px 11px;
        border-radius: 999px;
        background: rgba(221, 162, 158, 0.10);
        border: 1px solid rgba(221, 162, 158, 0.24);
        white-space: nowrap;
        flex-shrink: 0;
    }
    .oc-stat-pill-dot {
        width: 7px;
        height: 7px;
        border-radius: 50%;
        background: #6EE7B7;
        box-shadow: 0 0 8px rgba(110, 231, 183, 0.65);
    }

    /* Tier Labels */
    .oc-tier-label {
        font-size: 0.64rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.14em;
        color: var(--oc-champagne);
        text-align: center;
        margin-bottom: 10px;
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

    /* Tier 1: Executive Leadership — Identical Height & Uniform 1px Border (Zero Bottom Artifact) */
    .oc-exec-tier {
        position: relative;
        z-index: 2;
    }
    .oc-exec-pair {
        display: flex;
        align-items: stretch;
        justify-content: center;
        flex-wrap: wrap;
        gap: 14px;
    }
    .oc-node-wrap-exec {
        position: relative;
        display: flex;
        flex-direction: column;
        padding: 1px;
        border-radius: 15px;
        background: linear-gradient(135deg, rgba(216, 180, 128, 0.72) 0%, rgba(221, 162, 158, 0.60) 55%, rgba(216, 180, 128, 0.36) 100%);
        box-shadow: 0 12px 30px -14px rgba(216, 180, 128, 0.34);
        transition: transform 0.24s var(--oc-ease), box-shadow 0.24s var(--oc-ease);
        min-width: 240px;
        max-width: 310px;
        flex: 0 1 280px;
    }
    .oc-node-wrap-exec:hover {
        transform: translateY(-2px);
        box-shadow: 0 16px 34px -12px rgba(221, 162, 158, 0.44);
    }
    .oc-node-wrap-exec.is-path-active {
        box-shadow: 0 0 0 1px rgba(216, 180, 128, 0.7), 0 14px 34px -10px rgba(216, 180, 128, 0.52);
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
        display: flex;
        flex-direction: column;
        padding: 1.5px;
        border-radius: 15px;
        background: linear-gradient(120deg, rgba(221, 162, 158, 0.35), rgba(216, 180, 128, 0.85), rgba(244, 162, 162, 0.75), rgba(221, 162, 158, 0.35));
        background-size: 240% 240%;
        animation: ocShimmerBorder 6s ease-in-out infinite;
        box-shadow: 0 14px 34px -12px rgba(221, 162, 158, 0.36);
        transition: transform 0.24s var(--oc-ease), box-shadow 0.24s var(--oc-ease);
        min-width: 260px;
        max-width: 350px;
        width: 100%;
    }
    .oc-ea-shell:hover,
    .oc-ea-shell.is-path-active {
        transform: translateY(-2px);
        box-shadow: 0 0 0 1px rgba(221, 162, 158, 0.65), 0 18px 40px -10px rgba(221, 162, 158, 0.52);
    }
    .oc-ea-card {
        display: flex;
        align-items: center;
        gap: 11px;
        padding: 12px 14px;
        border-radius: 13.5px;
        background: linear-gradient(135deg, rgba(38, 24, 26, 0.94) 0%, rgba(23, 15, 16, 0.97) 100%);
        backdrop-filter: blur(12px);
        -webkit-backdrop-filter: blur(12px);
        color: var(--oc-ink);
        text-decoration: none;
        width: 100%;
        height: 100%;
        min-width: 0;
        overflow: hidden;
        cursor: pointer;
    }
    .oc-ea-card:hover { color: #FFFFFF; }
    .oc-ea-orb {
        width: 38px;
        height: 38px;
        border-radius: 11px;
        background: linear-gradient(135deg, rgba(221, 162, 158, 0.24), rgba(216, 180, 128, 0.22));
        border: 1px solid rgba(221, 162, 158, 0.42);
        color: #F2CFC8;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
    }
    .oc-ea-live-badge {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        font-size: 0.62rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.08em;
        color: #6EE7B7;
        padding: 3px 8px;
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

    /* Animated SVG Hierarchy Connectors (Executive -> Laleen EA -> All 6 Columns) */
    .oc-svg-connector {
        display: block;
        width: 100%;
        overflow: hidden;
        pointer-events: none;
        user-select: none;
    }
    .oc-svg-exec-to-ea {
        height: 36px;
        max-width: 380px;
        margin: 0 auto;
    }
    .oc-svg-ea-to-depts {
        height: 40px;
        width: 100%;
        margin: 0 auto 2px;
    }
    .oc-conn-base {
        fill: none;
        stroke: rgba(221, 162, 158, 0.25);
        stroke-width: 1.35;
        stroke-linecap: round;
        transition: stroke 0.25s ease, stroke-width 0.25s ease;
    }
    .oc-conn-pulse {
        fill: none;
        stroke: url(#ocPulseGrad);
        stroke-width: 2;
        stroke-linecap: round;
        stroke-dasharray: 28 210;
        animation: ocFlowPulse 3.6s linear infinite;
    }
    .oc-svg-connector.is-path-active .oc-conn-base {
        stroke: rgba(221, 162, 158, 0.72);
        stroke-width: 1.75;
    }

    /* Staff & Lead Node Cards — Compact Single-Screen 6-Column Geometry */
    .oc-node {
        display: flex;
        align-items: flex-start;
        gap: 8px;
        padding: 9px 9px;
        border-radius: 11px;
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
        transition: transform 0.22s var(--oc-ease), border-color 0.22s ease, background 0.22s ease, box-shadow 0.22s ease;
    }
    .oc-node:hover,
    .oc-node:focus-visible {
        border-color: rgba(221, 162, 158, 0.52);
        background: var(--oc-surface-elevated);
        transform: translateY(-2px);
        box-shadow: 0 8px 22px -12px rgba(221, 162, 158, 0.34);
        color: #FFFFFF;
        outline: none;
    }
    /* Executive Card: Stretches 100% height inside its 1px gradient border wrapper */
    .oc-node.is-exec {
        flex: 1 1 auto;
        height: 100%;
        align-items: center;
        gap: 11px;
        border: none;
        border-radius: 14px;
        background: linear-gradient(165deg, rgba(38, 25, 26, 0.99) 0%, rgba(22, 15, 16, 1) 100%);
        padding: 13px 15px;
    }
    .oc-node.is-exec:hover {
        transform: none;
        box-shadow: none;
        background: linear-gradient(165deg, rgba(45, 30, 31, 0.99) 0%, rgba(26, 18, 19, 1) 100%);
    }
    .oc-node.is-lead {
        background: rgba(29, 20, 20, 0.96);
        border-color: rgba(255, 255, 255, 0.085);
        padding: 9px 8px;
    }
    .oc-node.is-report {
        padding: 7px 8px;
        gap: 7px;
        border-radius: 9px;
        background: rgba(255, 255, 255, 0.025);
        border-color: rgba(255, 255, 255, 0.055);
    }
    .oc-node.is-report:hover {
        background: rgba(221, 162, 158, 0.08);
    }

    /* Compact Avatars */
    .oc-avatar {
        width: 28px;
        height: 28px;
        border-radius: 8px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 0.66rem;
        font-weight: 700;
        letter-spacing: 0.02em;
        background: rgba(221, 162, 158, 0.15);
        color: var(--oc-blush);
        border: 1px solid rgba(221, 162, 158, 0.22);
        flex-shrink: 0;
    }
    .oc-node.is-exec .oc-avatar {
        width: 40px;
        height: 40px;
        border-radius: 11px;
        font-size: 0.8rem;
        background: linear-gradient(135deg, rgba(216, 180, 128, 0.22), rgba(221, 162, 158, 0.18));
        border-color: rgba(216, 180, 128, 0.36);
        color: #F3DEC0;
    }
    .oc-node.is-report .oc-avatar {
        width: 24px;
        height: 24px;
        border-radius: 7px;
        font-size: 0.6rem;
    }

    /* Text block inside cards — guaranteed min-w-0 flex-1, zero horizontal clipping */
    .oc-text-block {
        flex: 1 1 0%;
        min-width: 0;
        overflow: hidden;
    }
    .oc-node-head-row {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 5px;
        min-width: 0;
    }
    .oc-name {
        font-size: 0.75rem;
        font-weight: 700;
        color: var(--oc-ink);
        line-height: 1.24;
        min-width: 0;
        overflow-wrap: break-word;
        word-break: normal;
    }
    .oc-node.is-exec .oc-name {
        font-size: 0.88rem;
    }
    .oc-ea-card .oc-name {
        font-size: 0.86rem;
    }
    .oc-node.is-report .oc-name {
        font-size: 0.72rem;
        font-weight: 600;
        line-height: 1.22;
    }
    .oc-role {
        font-size: 0.67rem;
        color: var(--oc-muted);
        line-height: 1.25;
        margin-top: 2px;
        overflow-wrap: break-word;
        word-break: normal;
    }
    .oc-node.is-exec .oc-role,
    .oc-ea-card .oc-role {
        font-size: 0.73rem;
    }
    .oc-meta-row {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 4px;
        margin-top: 5px;
    }

    /* Inside-Card Badge Stack (strictly inside card border) */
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
        padding: 1.5px 6px;
        border-radius: 999px;
        font-size: 0.61rem;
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
        min-width: 18px;
        height: 18px;
        padding: 0 5px;
        border-radius: 999px;
        font-size: 0.62rem;
        font-weight: 700;
        background: rgba(244, 63, 94, 0.20);
        border: 1px solid rgba(253, 164, 175, 0.34);
        color: #FDA4AF;
        white-space: nowrap;
        flex-shrink: 0;
    }

    /* Tier 3: Single-Screen 6-Column Desktop Grid (Zero Horizontal Scroll) */
    .oc-dept-grid {
        display: grid;
        grid-template-columns: repeat(6, minmax(0, 1fr));
        gap: 10px;
        align-items: start;
        width: 100%;
        max-width: 100%;
    }
    @media (min-width: 1400px) {
        .oc-canvas {
            padding: 22px 20px 26px;
        }
        .oc-dept-grid {
            gap: 12px;
        }
    }

    /* Department Cards + Subtle Luxury Accent Tints */
    .oc-dept-col {
        --dept-accent: #DDA29E;
        --dept-accent-soft: rgba(221, 162, 158, 0.12);
        --dept-accent-border: rgba(221, 162, 158, 0.28);

        background: linear-gradient(180deg, rgba(29, 20, 20, 0.90) 0%, rgba(20, 14, 14, 0.95) 100%);
        border: 1px solid rgba(255, 255, 255, 0.065);
        border-top: 2px solid var(--dept-accent);
        border-radius: 14px;
        padding: 11px 9px 11px;
        display: flex;
        flex-direction: column;
        gap: 9px;
        min-width: 0;
        max-width: 100%;
        overflow: hidden;
        transition: border-color 0.22s ease, box-shadow 0.22s ease;
    }
    .oc-dept-col:hover,
    .oc-dept-col.is-path-active {
        border-color: var(--dept-accent-border);
        border-top-color: var(--dept-accent);
        box-shadow: 0 12px 28px -16px var(--dept-accent-border);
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
        gap: 6px;
        min-width: 0;
    }
    .oc-dept-title-wrap {
        display: flex;
        align-items: center;
        gap: 6px;
        min-width: 0;
        flex: 1 1 0%;
    }
    .oc-dept-icon {
        width: 22px;
        height: 22px;
        border-radius: 6px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        background: var(--dept-accent-soft);
        border: 1px solid var(--dept-accent-border);
        color: var(--dept-accent);
        font-size: 0.78rem;
        flex-shrink: 0;
    }
    .oc-dept-title {
        font-size: 0.67rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.055em;
        line-height: 1.2;
        color: var(--oc-ink);
        min-width: 0;
        overflow-wrap: break-word;
    }
    .oc-dept-count-pill {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 20px;
        height: 19px;
        padding: 0 6px;
        border-radius: 999px;
        font-size: 0.64rem;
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
        gap: 4px;
        padding-top: 2px;
        min-width: 0;
    }
    .oc-reports-label {
        font-size: 0.61rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.06em;
        color: #938282;
        min-width: 0;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }
    .oc-collapse-btn {
        display: inline-flex;
        align-items: center;
        gap: 2px;
        border: none;
        background: transparent;
        color: var(--oc-muted);
        font-size: 0.63rem;
        font-weight: 600;
        padding: 1px 4px;
        border-radius: 5px;
        cursor: pointer;
        flex-shrink: 0;
        transition: color 0.18s ease, background 0.18s ease;
    }
    .oc-collapse-btn:hover {
        color: var(--oc-ink);
        background: rgba(255, 255, 255, 0.05);
    }
    .oc-collapse-btn i {
        transition: transform 0.28s var(--oc-ease);
        font-size: 0.85rem;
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
        padding-left: 7px;
        margin-left: 4px;
        border-left: 1px solid var(--dept-accent-border);
        display: flex;
        flex-direction: column;
        gap: 5px;
        padding-top: 2px;
        padding-bottom: 2px;
    }
    .oc-dept-col.is-reports-collapsed .oc-collapse-btn i {
        transform: rotate(-90deg);
    }
    .oc-empty-slot {
        font-size: 0.7rem;
        color: #8A7A7A;
        padding: 8px 9px;
        border-radius: 9px;
        background: rgba(255, 255, 255, 0.02);
        border: 1px dashed rgba(255, 255, 255, 0.07);
    }

    /* Staggered 60fps Entrance Animation */
    .oc-animate-in {
        opacity: 0;
        transform: translateY(10px);
        animation: ocRevealUp 0.48s var(--oc-ease) forwards;
        animation-delay: var(--oc-delay, 0ms);
    }

    @keyframes ocRevealUp {
        from { opacity: 0; transform: translateY(10px); }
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
        0%   { stroke-dashoffset: 238; }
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

    /* Responsive Breakpoints Below Desktop (6-col locked on >= 1100px, incl. 1280px & 1440px) */
    @media (max-width: 1360px) and (min-width: 1100px) {
        .oc-collapse-btn span {
            display: none;
        }
    }
    @media (max-width: 1099px) {
        .oc-dept-grid {
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 12px;
        }
        .oc-svg-ea-to-depts {
            display: none;
        }
    }
    @media (max-width: 767.98px) {
        .oc-canvas {
            padding: 16px 12px 22px;
            border-radius: 14px;
        }
        .oc-head {
            gap: 8px;
            margin-bottom: 14px;
        }
        .oc-exec-pair {
            flex-direction: column;
            align-items: stretch;
            gap: 10px;
        }
        .oc-node-wrap-exec {
            min-width: 0;
            max-width: 100%;
            width: 100%;
            flex: 1 1 auto;
        }
        .oc-svg-exec-to-ea {
            height: 28px;
        }
        .oc-ea-shell {
            max-width: 100%;
            min-width: 0;
            width: 100%;
        }
        .oc-svg-ea-to-depts {
            display: none !important;
        }
        .oc-dept-grid {
            grid-template-columns: 1fr !important;
            gap: 12px;
            margin-top: 14px;
        }
        .oc-dept-col {
            padding: 13px 12px;
            gap: 10px;
        }
        .oc-dept-title {
            font-size: 0.74rem;
        }
        .oc-node {
            padding: 10px 11px;
            min-height: 48px;
        }
        .oc-name {
            font-size: 0.84rem;
        }
        .oc-role {
            font-size: 0.74rem;
        }
        .oc-node.is-report {
            padding: 9px 10px;
            min-height: 44px;
        }
        .oc-node.is-report .oc-name {
            font-size: 0.79rem;
        }
        .oc-collapse-btn {
            min-height: 32px;
            padding: 4px 8px;
            font-size: 0.72rem;
        }
        .oc-drawer {
            width: 100vw;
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
        <span class="oc-stat-pill">
            <span class="oc-stat-pill-dot" aria-hidden="true"></span>
            {{ (int) ($org['active_count'] ?? 0) }} Active Team Members
        </span>
    </div>

    {{-- Tier 1 (Top): Executive Leadership — Co-Owners centered side-by-side with identical card height --}}
    <div class="oc-exec-tier" data-org-tier="executive">
        <div class="oc-tier-label">Executive Leadership</div>
        <div class="oc-exec-pair">
            @foreach ($leaders as $idx => $leader)
                @php
                    $leaderNodeId = $leader['node_id'] ?? ('exec-' . $idx);
                    $leaderHref = ! empty($leader['profile_url']) ? $leader['profile_url'] : '#';
                @endphp
                <div class="oc-node-wrap-exec oc-animate-in"
                     style="--oc-delay: {{ 30 + ($idx * 55) }}ms;"
                     data-oc-exec-card
                     data-oc-node-id="{{ $leaderNodeId }}">
                    <a href="{{ $leaderHref }}"
                       class="oc-node is-exec"
                       data-oc-inspect="{{ $leaderNodeId }}"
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
    <svg class="oc-svg-connector oc-svg-exec-to-ea" id="ocSvgExecToEa" viewBox="0 0 380 36" preserveAspectRatio="none" aria-hidden="true">
        <defs>
            <linearGradient id="ocPulseGrad" x1="0%" y1="0%" x2="100%" y2="0%">
                <stop offset="0%" stop-color="#DDA29E" stop-opacity="0" />
                <stop offset="50%" stop-color="#F6D5B0" stop-opacity="0.95" />
                <stop offset="100%" stop-color="#DDA29E" stop-opacity="0" />
            </linearGradient>
        </defs>
        <path class="oc-conn-base" d="M 105 0 C 105 18, 190 15, 190 36" />
        <path class="oc-conn-base" d="M 275 0 C 275 18, 190 15, 190 36" />
        <path class="oc-conn-pulse" d="M 105 0 C 105 18, 190 15, 190 36" />
        <path class="oc-conn-pulse" d="M 275 0 C 275 18, 190 15, 190 36" style="animation-delay: 0.45s;" />
    </svg>

    {{-- Tier 2 (Middle): Operations Bridge — Laleen EA Glowing Rose-Gold Hub --}}
    @if ($eaNode)
        @php
            $eaNodeId = $eaNode['node_id'] ?? 'ea-hub';
        @endphp
        <div class="oc-ea-row" data-org-tier="operations-bridge">
            <div class="oc-ea-shell oc-animate-in"
                 style="--oc-delay: 120ms;"
                 id="ocEaHubShell"
                 data-oc-node-id="{{ $eaNodeId }}">
                <a href="{{ $eaNode['profile_url'] }}"
                   class="oc-ea-card"
                   data-oc-inspect="{{ $eaNodeId }}"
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

        {{-- Animated 6-Branch SVG Connector: Tier 2 Laleen EA -> All 6 Departments (Exact Column Centers) --}}
        <svg class="oc-svg-connector oc-svg-ea-to-depts" id="ocSvgEaToDepts" viewBox="0 0 1200 40" preserveAspectRatio="none" aria-hidden="true">
            <path class="oc-conn-base" d="M 600 0 L 600 18" />
            <path class="oc-conn-base" d="M 94.5 40 L 94.5 22 Q 94.5 18 106.5 18 L 1093.5 18 Q 1105.5 18 1105.5 22 L 1105.5 40" />
            <path class="oc-conn-base" d="M 296.7 18 L 296.7 40" />
            <path class="oc-conn-base" d="M 498.9 18 L 498.9 40" />
            <path class="oc-conn-base" d="M 701.1 18 L 701.1 40" />
            <path class="oc-conn-base" d="M 903.3 18 L 903.3 40" />
            <path class="oc-conn-pulse" d="M 600 0 L 600 18 L 106.5 18 Q 94.5 18 94.5 22 L 94.5 40" />
            <path class="oc-conn-pulse" d="M 600 0 L 600 18 L 498.9 18 L 498.9 40" style="animation-delay: 0.55s;" />
            <path class="oc-conn-pulse" d="M 600 0 L 600 18 L 1093.5 18 Q 1105.5 18 1105.5 22 L 1105.5 40" style="animation-delay: 1.1s;" />
        </svg>
    @endif

    {{-- Tier 3 (Bottom): All 6 Departments Side-by-Side in One Horizontal Desktop Display --}}
    <div class="oc-dept-grid" id="ocDeptGrid" data-org-tier="departments">
        @foreach ($departments as $deptIdx => $dept)
            @php
                $deptKey = $dept['key'] ?? ('dept-' . $deptIdx);
                $deptAccent = $dept['accent'] ?? 'blush';
                $deptIcon = $dept['icon'] ?? 'bx-briefcase';
                $isCollapsible = ! empty($dept['collapsible_reports']);
                $reports = $dept['reports'] ?? [];
            @endphp
            <section class="oc-dept-col oc-animate-in"
                     style="--oc-delay: {{ 170 + ($deptIdx * 45) }}ms;"
                     data-org-dept="{{ $deptKey }}"
                     data-dept-accent="{{ $deptAccent }}">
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
                    @endphp
                    <a href="{{ $leadHref }}"
                       class="oc-node is-lead"
                       data-oc-inspect="{{ $leadNodeId }}"
                       data-oc-node-id="{{ $leadNodeId }}"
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
                    @php
                        $shortReportsLabel = preg_replace('/^(?:Old Airport|Al Wakrah)\s+/i', '', (string) $dept['reports_label']);
                    @endphp
                    <div class="oc-reports-header">
                        <span class="oc-reports-label" title="{{ $dept['reports_label'] }} ({{ count($reports) }})">{{ $shortReportsLabel }} ({{ count($reports) }})</span>
                        @if ($isCollapsible)
                            <button type="button"
                                    class="oc-collapse-btn"
                                    data-oc-dept-toggle="{{ $deptKey }}"
                                    aria-expanded="true"
                                    title="Toggle {{ $dept['reports_label'] }}">
                                <span>Hide</span>
                                <i class="bx bx-chevron-down"></i>
                            </button>
                        @endif
                    </div>

                    <div class="oc-reports-accordion" data-oc-reports-panel="{{ $deptKey }}">
                        <div class="oc-reports-accordion-inner">
                            <div class="oc-reports-list">
                                @forelse ($reports as $repIdx => $rep)
                                    @php
                                        $repNodeId = $rep['node_id'] ?? ('rep-' . $deptKey . '-' . $repIdx);
                                        $repHref = ! empty($rep['profile_url']) ? $rep['profile_url'] : '#';
                                    @endphp
                                    <a href="{{ $repHref }}"
                                       class="oc-node is-report oc-animate-in"
                                       style="--oc-delay: {{ 230 + ($deptIdx * 35) + min($repIdx * 20, 200) }}ms;"
                                       data-oc-inspect="{{ $repNodeId }}"
                                       data-oc-node-id="{{ $repNodeId }}"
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

    function esc(str) {
        const div = document.createElement('div');
        div.textContent = str == null ? '' : String(str);
        return div.innerHTML;
    }

    /* ---------- 1. PER-DEPARTMENT SMOOTH FLOOR ACCORDION ---------- */
    canvas.querySelectorAll('[data-oc-dept-toggle]').forEach(btn => {
        btn.addEventListener('click', () => {
            const key = btn.getAttribute('data-oc-dept-toggle');
            const panel = canvas.querySelector(`[data-oc-reports-panel="${key}"]`);
            const col = canvas.querySelector(`.oc-dept-col[data-org-dept="${key}"]`);
            if (!panel || !col) return;
            const collapsed = panel.classList.toggle('is-collapsed');
            col.classList.toggle('is-reports-collapsed', collapsed);
            btn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
            const label = btn.querySelector('span');
            if (label) label.textContent = collapsed ? 'Show' : 'Hide';
        });
    });

    /* ---------- 2. HOVER REPORTING-LINE HIGHLIGHT ---------- */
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

    /* ---------- 3. CLICK-TO-INSPECT SLIDE-OVER DRAWER ---------- */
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
