@php
    $ovView = $oversightView ?? 'live';
    $ovStatus = $oversightStatusFilter ?? 'all';
    $ovStaff = (int) ($oversightStaffFilter ?? 0);
    $ovCounts = $liveStatusCounts ?? ['all' => 0, 'escalations' => 0, 'escalated' => 0, 'overdue' => 0, 'action_required' => 0, 'awaiting_verification' => 0, 'resolved' => 0];
    $ovLiveThreads = $liveThreads ?? collect();
    $ovStaffGroups = $liveStaffGroups ?? collect();
    $ovActiveLive = $activeLiveThread ?? null;
    $ovStaffOptions = $simulatorStaffOptions ?? [];
    $ovScenarios = $simulatorScenarios ?? [];
    $ovScenariosByUser = $simulatorScenariosByUserId ?? [];
    $ovSelectedSimGroups = $selectedSimScenarioGroups ?? [];
    $ovTestThreads = $testThreads ?? collect();
    $ovActiveSim = $activeSimThread ?? null;
    $ovSimStaffId = (int) ($selectedSimStaffId ?? 0);
    $ovInspector = $simInspector ?? null;

    $ovResolveRole = static function (?\App\Models\User $u): string {
        if (! $u) {
            return 'Staff';
        }
        $roles = $u->allRoles();
        if (empty($roles)) {
            $roles = [\App\Models\User::normalizeRoleSlug((string) $u->role)];
        }
        if ($u->isAdmin() || in_array('admin', $roles, true) || in_array('owner', $roles, true)) {
            return \App\Services\Ea\EaRosterAndKpiTelemetryService::isCoOwnerName((string) $u->name)
                ? 'Co-Owner · Executive'
                : 'Owner · Executive';
        }
        $labels = array_values(array_unique(array_filter(array_map(
            static fn (string $slug) => \App\Models\User::ROLES[$slug] ?? ucwords(str_replace('_', ' ', $slug)),
            $roles
        ))));

        return implode(' · ', $labels) ?: 'Staff';
    };

    $ovFormatRecipientName = static function (?\App\Models\User $u): string {
        if (! $u) {
            return 'Staff';
        }
        $name = trim((string) $u->name) ?: 'Staff';
        $roles = $u->allRoles();
        if ($u->isAdmin() || in_array('admin', $roles, true) || in_array('owner', $roles, true)) {
            $prefix = \App\Services\Ea\EaRosterAndKpiTelemetryService::isCoOwnerName($name) ? 'Co-Owner' : 'Owner';

            return "{$prefix} ({$name})";
        }

        return $name;
    };

    $ovActiveIsBreached = $ovActiveLive && $ovActiveLive->isEffectivelyEscalated();
    $ovActiveBreachLabel = $ovActiveLive?->slaBreachDurationLabel();
    $ovCallerIdentity = \App\Services\Ea\GeminiLiveVoiceService::resolveCallerIdentity(auth()->user());
    $ovAutoEnabled = (bool) ($autonomousFollowupEnabled ?? \App\Models\TelegramConfig::isAutonomousFollowupEnabled());
    $ovIsAdmin = (bool) auth()->user()?->isAdmin();
@endphp

<style>
    .ov-subbar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 10px;
        margin-bottom: 12px;
        padding-bottom: 10px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
    }
    .ov-mode-pills {
        display: inline-flex;
        align-items: center;
        gap: 3px;
        padding: 3px;
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.025);
        border: 1px solid rgba(255, 255, 255, 0.07);
    }
    .ov-mode-pill {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 5px 12px;
        border-radius: 999px;
        font-size: 0.75rem;
        font-weight: 600;
        color: #9e8c85;
        text-decoration: none;
        transition: all 0.15s ease;
    }
    .ov-mode-pill:hover { color: #f8efe6; }
    .ov-mode-pill.active {
        background: rgba(221, 162, 158, 0.14);
        color: #f8efe6;
    }
    .ov-mode-pill.is-esc-tab.active {
        background: rgba(244, 63, 94, 0.16);
        color: #ffe4e6;
    }
    .ov-mode-pill.is-sim.active {
        background: rgba(245, 158, 11, 0.14);
        color: #fcd882;
    }
    .ov-pill-badge {
        font-size: 0.65rem;
        font-weight: 700;
        padding: 1px 6px;
        border-radius: 999px;
    }
    .ov-pill-badge.is-ruby { background: rgba(244, 63, 94, 0.22); color: #fda4af; }
    .ov-pill-badge.is-amber { background: rgba(245, 158, 11, 0.18); color: #fcd882; }

    .ov-triggers-row {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 7px;
    }

    /* Autonomous EA Follow-Ups Toggle Pill (Slim & Quiet) */
    .ov-auto-toggle-form {
        display: inline-flex;
        align-items: center;
        margin: 0;
    }
    .ov-auto-pill {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 5px 11px 5px 10px;
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.025);
        border: 1px solid rgba(255, 255, 255, 0.08);
        color: #dfd0c8;
        font-size: 0.73rem;
        font-weight: 600;
        cursor: pointer;
        transition: border-color 0.16s ease, background 0.16s ease, color 0.16s ease;
    }
    .ov-auto-pill:hover:not(:disabled) {
        border-color: rgba(221, 162, 158, 0.34);
        color: #f8efe6;
    }
    .ov-auto-pill:disabled { opacity: 0.6; cursor: wait; }
    .ov-auto-pill.is-on {
        border-color: rgba(110, 231, 183, 0.24);
        background: rgba(16, 185, 129, 0.06);
    }
    .ov-auto-pill.is-off {
        border-color: rgba(245, 158, 11, 0.24);
        background: rgba(245, 158, 11, 0.05);
    }
    .ov-auto-dot {
        width: 6px;
        height: 6px;
        border-radius: 50%;
        flex-shrink: 0;
        background: #f59e0b;
        transition: background 0.16s ease, box-shadow 0.16s ease;
    }
    .ov-auto-pill.is-on .ov-auto-dot {
        background: #6ee7b7;
        box-shadow: 0 0 7px rgba(110, 231, 183, 0.6);
    }
    .ov-auto-track {
        position: relative;
        width: 28px;
        height: 16px;
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.13);
        transition: background 0.18s ease;
        flex-shrink: 0;
    }
    .ov-auto-pill.is-on .ov-auto-track {
        background: rgba(16, 185, 129, 0.50);
    }
    .ov-auto-knob {
        position: absolute;
        top: 2px;
        left: 2px;
        width: 12px;
        height: 12px;
        border-radius: 50%;
        background: #f8efe6;
        transition: transform 0.18s ease;
    }
    .ov-auto-pill.is-on .ov-auto-knob {
        transform: translateX(12px);
    }
    .ov-auto-state {
        font-size: 0.64rem;
        font-weight: 700;
        letter-spacing: 0.05em;
        text-transform: uppercase;
        color: #fcd882;
        min-width: 38px;
        text-align: left;
    }
    .ov-auto-pill.is-on .ov-auto-state {
        color: #6ee7b7;
    }

    /* Escalations Banner (Compact Single Line) */
    .ov-esc-banner {
        padding: 8px 14px;
        border-radius: 10px;
        border: 1px solid rgba(244, 63, 94, 0.18);
        border-left: 2px solid #f43f5e;
        background: rgba(244, 63, 94, 0.05);
        font-size: 0.75rem;
        color: #fecdd3;
        margin-bottom: 10px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 8px;
    }

    /* Minimal Split-Pane Shell (#111111 canvas + #171312 rail) — Bounded Viewport Height for Independent Scrolling */
    .ov-split {
        display: grid;
        grid-template-columns: clamp(362px, 33%, 396px) minmax(0, 1fr);
        grid-template-rows: minmax(0, 1fr);
        height: clamp(560px, calc(100vh - 205px), 800px);
        background: #111111;
        border: 1px solid rgba(255, 255, 255, 0.07);
        border-radius: 14px;
        overflow: hidden;
        transition: grid-template-columns 0.2s ease;
    }
    .ov-split.is-detail-collapsed {
        grid-template-columns: minmax(0, 1fr);
        height: auto;
        min-height: 0;
        max-height: clamp(560px, calc(100vh - 205px), 800px);
    }
    .ov-split.is-detail-collapsed .ov-rail {
        border-right: none;
        height: auto;
    }
    .ov-split.is-detail-collapsed .ov-rail-pills {
        justify-content: flex-start;
        gap: 6px;
    }
    .ov-split.is-detail-collapsed .ov-detail {
        display: none !important;
    }
    .ov-rail-collapsed-hint {
        display: none;
        padding: 12px 14px 4px;
        font-size: 0.74rem;
        color: #8f7e77;
        text-align: center;
    }
    .ov-split.is-detail-collapsed .ov-rail-collapsed-hint {
        display: block;
    }
    .ov-sim-shell {
        display: flex;
        flex-direction: column;
        width: 100%;
        height: clamp(540px, calc(100vh - 215px), 780px);
        background: #111111;
        border: 1px solid rgba(255, 255, 255, 0.08);
        border-radius: 14px;
        overflow: hidden;
    }
    .ov-sim-shell .ov-messages {
        padding: 22px 28px;
    }
    .ov-sim-messages-inner {
        width: 100%;
        max-width: 880px;
        margin: 0 auto;
        display: flex;
        flex-direction: column;
        gap: 14px;
    }
    .ov-sim-composer-inner {
        width: 100%;
        max-width: 880px;
        margin: 0 auto;
    }

    /* Left Rail */
    .ov-rail {
        background: #171312;
        border-right: 1px solid rgba(255, 255, 255, 0.06);
        display: flex;
        flex-direction: column;
        height: 100%;
        min-height: 0;
        overflow: hidden;
    }
    .ov-rail-head {
        flex-shrink: 0;
        padding: 10px 10px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        background: #171312;
        z-index: 2;
    }
    /* Single-Row Compact Filter Pills (Zero Wrapping) */
    .ov-rail-pills {
        display: flex;
        flex-wrap: nowrap;
        align-items: center;
        justify-content: space-between;
        gap: 3px;
        width: 100%;
    }
    .ov-fpill {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 3.5px;
        padding: 4px 6.5px;
        border-radius: 999px;
        font-size: 0.675rem;
        font-weight: 600;
        line-height: 1.25;
        white-space: nowrap;
        flex-shrink: 0;
        color: #9e8c85;
        background: transparent;
        border: 1px solid rgba(255, 255, 255, 0.06);
        text-decoration: none;
        transition: all 0.14s ease;
    }
    .ov-fpill:hover { color: #f8efe6; border-color: rgba(221, 162, 158, 0.28); background: rgba(255, 255, 255, 0.03); }
    .ov-fpill.active {
        background: rgba(221, 162, 158, 0.16);
        border-color: rgba(221, 162, 158, 0.42);
        color: #f8efe6;
    }
    .ov-fpill.is-esc {
        border-color: rgba(244, 63, 94, 0.24);
        color: #f7a6b2;
    }
    .ov-fpill.is-esc.active {
        background: rgba(244, 63, 94, 0.18);
        border-color: rgba(244, 63, 94, 0.50);
        color: #ffe4e6;
    }
    .ov-fpill-num {
        font-size: 0.64rem;
        opacity: 0.82;
    }

    .ov-col-scroll {
        flex: 1 1 0%;
        min-height: 0;
        overflow-y: auto;
        overscroll-behavior: contain;
        padding: 6px 0 18px;
        display: flex;
        flex-direction: column;
        scrollbar-width: thin;
        scrollbar-color: rgba(221, 162, 158, 0.26) transparent;
    }
    .ov-col-scroll::-webkit-scrollbar,
    .ov-messages::-webkit-scrollbar {
        width: 5px;
    }
    .ov-col-scroll::-webkit-scrollbar-thumb,
    .ov-messages::-webkit-scrollbar-thumb {
        background: rgba(221, 162, 158, 0.24);
        border-radius: 999px;
    }
    .ov-col-scroll::-webkit-scrollbar-track,
    .ov-messages::-webkit-scrollbar-track {
        background: transparent;
    }

    /* Collapsible Staff Groups (Hairline Separated, Zero Nested Box Clutter) */
    .ov-group {
        flex-shrink: 0;
        border-bottom: 1px solid rgba(255, 255, 255, 0.055);
    }
    .ov-group.is-owner .ov-avatar {
        background: rgba(212, 163, 115, 0.18);
        border-color: rgba(212, 163, 115, 0.42);
        color: #f3d9a4;
    }
    .ov-group.is-owner .ov-group-role {
        color: #d4a373;
    }
    .ov-group:last-child {
        border-bottom: none;
    }
    .ov-group-head {
        width: 100%;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        padding: 10px 12px;
        background: transparent;
        border: none;
        color: inherit;
        text-align: left;
        cursor: pointer;
        transition: background 0.14s ease;
    }
    .ov-group-head:hover {
        background: rgba(255, 255, 255, 0.025);
    }
    .ov-group-left {
        display: flex;
        align-items: center;
        gap: 8px;
        min-width: 0;
        flex: 1;
    }
    .ov-avatar {
        width: 24px;
        height: 24px;
        border-radius: 50%;
        flex-shrink: 0;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 0.64rem;
        font-weight: 700;
        letter-spacing: 0.02em;
        background: rgba(221, 162, 158, 0.14);
        border: 1px solid rgba(221, 162, 158, 0.26);
        color: #f0cbc6;
    }
    .ov-group.has-esc .ov-avatar {
        background: rgba(244, 63, 94, 0.15);
        border-color: rgba(244, 63, 94, 0.36);
        color: #fda4af;
    }
    .ov-group-ident {
        display: flex;
        align-items: baseline;
        gap: 6px;
        min-width: 0;
        flex: 1;
    }
    .ov-group-name {
        font-size: 0.79rem;
        font-weight: 600;
        color: #f8efe6;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }
    .ov-group-role {
        font-size: 0.67rem;
        font-weight: 500;
        color: #8f7e77;
        white-space: nowrap;
        flex-shrink: 0;
    }
    .ov-group-right {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        flex-shrink: 0;
    }
    .ov-gcount {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        padding: 2px 7px;
        border-radius: 999px;
        font-size: 0.65rem;
        font-weight: 700;
        color: #bfb0a9;
        background: rgba(255, 255, 255, 0.06);
        white-space: nowrap;
    }
    .ov-gcount.is-esc {
        background: rgba(225, 29, 72, 0.18);
        border: 1px solid rgba(244, 63, 94, 0.34);
        color: #fda4af;
    }
    .ov-gdot {
        width: 5px;
        height: 5px;
        border-radius: 50%;
        background: #fb7185;
        flex-shrink: 0;
    }
    .ov-gchev {
        font-size: 0.95rem;
        color: #84736c;
        transition: transform 0.18s ease;
    }
    .ov-group.is-collapsed .ov-gchev {
        transform: rotate(-90deg);
    }

    /* Smooth Expand / Collapse Container */
    .ov-group-body {
        display: grid;
        grid-template-rows: 1fr;
        opacity: 1;
        transition: grid-template-rows 0.2s ease, opacity 0.18s ease;
    }
    .ov-group.is-collapsed .ov-group-body {
        grid-template-rows: 0fr;
        opacity: 0;
    }
    .ov-group-inner {
        overflow: hidden;
        padding: 0 8px 8px;
        display: flex;
        flex-direction: column;
        gap: 2px;
    }
    .ov-group.is-collapsed .ov-group-inner {
        padding-bottom: 0;
    }

    /* Ultra-Minimalistic Task Rows */
    .ov-row-wrap {
        position: relative;
        flex-shrink: 0;
    }
    .ov-row {
        display: flex;
        align-items: flex-start;
        gap: 9px;
        padding: 8px 30px 8px 10px;
        border-radius: 9px;
        border-left: 2px solid transparent;
        text-decoration: none;
        color: inherit;
        transition: background 0.13s ease, border-color 0.13s ease;
    }
    .ov-row:hover {
        background: rgba(255, 255, 255, 0.038);
        color: inherit;
    }
    .ov-row.is-active {
        background: rgba(221, 162, 158, 0.10);
        border-left-color: #DDA29E;
    }
    .ov-row.is-breached.is-active {
        background: rgba(244, 63, 94, 0.11);
        border-left-color: #fb7185;
    }
    .ov-row-dot {
        width: 7px;
        height: 7px;
        border-radius: 50%;
        flex-shrink: 0;
        margin-top: 5px;
    }
    .ov-row-dot.is-escalated {
        background: #fb7185;
        box-shadow: 0 0 6px rgba(244, 63, 94, 0.55);
    }
    .ov-row-dot.is-action_required,
    .ov-row-dot.is-awaiting_verification {
        background: #fbbf24;
    }
    .ov-row-dot.is-resolved {
        background: #34d399;
    }
    .ov-row-content {
        min-width: 0;
        flex: 1;
    }
    .ov-row-title {
        font-size: 0.785rem;
        font-weight: 500;
        color: #ebe0da;
        line-height: 1.36;
        display: -webkit-box;
        -webkit-line-clamp: 2;
        -webkit-box-orient: vertical;
        overflow: hidden;
    }
    .ov-row.is-active .ov-row-title {
        color: #ffffff;
        font-weight: 600;
    }
    .ov-row-sla {
        margin-top: 3px;
        font-size: 0.68rem;
        color: #8f807a;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }
    .ov-row-sla.is-breached {
        color: #f398a6;
        font-weight: 500;
    }
    .ov-row-sla.is-resolved {
        color: #6ea894;
    }
    .ov-card-del {
        position: absolute;
        right: 6px;
        top: 50%;
        transform: translateY(-50%);
        width: 24px;
        height: 24px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        border-radius: 6px;
        border: 1px solid rgba(244, 63, 94, 0.26);
        background: rgba(23, 15, 17, 0.94);
        color: #c8a2a8;
        font-size: 0.82rem;
        cursor: pointer;
        opacity: 0;
        pointer-events: none;
        transition: opacity 0.14s ease, color 0.14s ease, border-color 0.14s ease, background 0.14s ease;
        z-index: 3;
    }
    .ov-row-wrap:hover .ov-card-del,
    .ov-row-wrap:focus-within .ov-card-del {
        opacity: 1;
        pointer-events: auto;
    }
    .ov-card-del:hover {
        color: #fda4af;
        border-color: rgba(244, 63, 94, 0.62);
        background: rgba(225, 29, 72, 0.22);
    }
    @media (hover: none) {
        .ov-card-del {
            opacity: 0.72;
            pointer-events: auto;
        }
    }

    /* Admin Delete Confirmation Modal (Luxury Dark Theme) */
    .ov-del-modal .modal-content {
        background: #181214;
        border: 1px solid rgba(244, 63, 94, 0.34);
        border-radius: 16px;
        color: #f8efe6;
        box-shadow: 0 24px 60px rgba(0, 0, 0, 0.65);
    }
    .ov-del-modal .modal-header {
        border-bottom: 1px solid rgba(255, 255, 255, 0.07);
        padding: 16px 20px;
        display: flex;
        align-items: center;
        justify-content: space-between;
    }
    .ov-del-close {
        width: 30px;
        height: 30px;
        border-radius: 8px;
        border: 1px solid rgba(255, 255, 255, 0.09);
        background: rgba(255, 255, 255, 0.03);
        color: #b8a29a;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 1.15rem;
        cursor: pointer;
        transition: color 0.15s ease, border-color 0.15s ease, background 0.15s ease;
    }
    .ov-del-close:hover {
        color: #f8efe6;
        border-color: rgba(221, 162, 158, 0.36);
        background: rgba(221, 162, 158, 0.10);
    }
    .ov-del-modal .modal-body {
        padding: 18px 20px;
    }
    .ov-del-modal .modal-footer {
        border-top: 1px solid rgba(255, 255, 255, 0.07);
        padding: 14px 20px;
        gap: 8px;
    }
    .ov-del-context {
        margin-top: 12px;
        padding: 10px 13px;
        border-radius: 10px;
        background: rgba(255, 255, 255, 0.03);
        border-left: 2px solid rgba(244, 63, 94, 0.55);
        font-size: 0.78rem;
        color: #dfc8bf;
    }

    .ov-status {
        display: inline-flex;
        align-items: center;
        padding: 2px 8px;
        border-radius: 999px;
        font-size: 0.62rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.05em;
        white-space: nowrap;
    }
    .ov-status.is-action_required {
        background: rgba(245, 158, 11, 0.15);
        border: 1px solid rgba(245, 158, 11, 0.32);
        color: #fcd882;
    }
    .ov-status.is-escalated {
        background: rgba(225, 29, 72, 0.22);
        border: 1px solid rgba(244, 63, 94, 0.48);
        color: #fda4af;
    }
    .ov-status.is-awaiting_verification {
        background: rgba(212, 163, 115, 0.18);
        border: 1px solid rgba(212, 163, 115, 0.30);
        color: #f3cfa4;
    }
    .ov-status.is-resolved {
        background: rgba(16, 185, 129, 0.15);
        border: 1px solid rgba(16, 185, 129, 0.28);
        color: #6ee7b7;
    }

    /* Right Pane */
    .ov-detail {
        display: flex;
        flex-direction: column;
        height: 100%;
        min-height: 0;
        overflow: hidden;
        min-width: 0;
        background: #111111;
    }
    /* Sleek Single-Band Right Header */
    .ov-detail-head {
        flex-shrink: 0;
        padding: 15px 22px 13px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        background: rgba(23, 19, 18, 0.65);
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        flex-wrap: nowrap;
        gap: 16px;
    }
    .ov-detail-head.is-breached {
        border-left: 2px solid #f43f5e;
        background: linear-gradient(90deg, rgba(244, 63, 94, 0.06) 0%, rgba(23, 19, 18, 0.65) 38%);
    }
    .ov-detail-head-main {
        min-width: 0;
        flex: 1;
    }
    .ov-detail-head-actions {
        flex-shrink: 0;
        display: inline-flex;
        align-items: center;
        gap: 7px;
        padding-top: 2px;
    }
    .ov-detail-title {
        font-family: 'Playfair Display', serif;
        font-size: 1.06rem;
        font-weight: 700;
        color: #f8efe6;
        line-height: 1.32;
        margin: 4px 0 5px;
    }
    .ov-detail-meta-line {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
        font-size: 0.72rem;
        color: #b8a29a;
    }
    .ov-detail-sla-breach {
        color: #fda4af;
        font-weight: 600;
        display: inline-flex;
        align-items: center;
        gap: 3px;
    }
    .ov-esc-strip {
        flex-shrink: 0;
        padding: 9px 24px;
        border-bottom: 1px solid rgba(244, 63, 94, 0.18);
        border-left: 3px solid #f43f5e;
        background: rgba(244, 63, 94, 0.06);
        font-size: 0.77rem;
        color: #fecdd3;
    }
    .ov-sim-banner {
        flex-shrink: 0;
        padding: 10px 20px;
        border-bottom: 1px solid rgba(245, 158, 11, 0.22);
        background: rgba(245, 158, 11, 0.08);
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 8px;
        font-size: 0.77rem;
        color: #fcd882;
    }
    .ov-messages {
        flex: 1 1 0%;
        min-height: 0;
        overflow-y: auto;
        overscroll-behavior: contain;
        padding: 22px 24px;
        display: flex;
        flex-direction: column;
        gap: 16px;
        scrollbar-width: thin;
        scrollbar-color: rgba(221, 162, 158, 0.28) transparent;
    }
    .ov-msg {
        display: flex;
        flex-direction: column;
        max-width: 80%;
        gap: 4px;
    }
    .ov-msg.is-ea { align-self: flex-start; align-items: flex-start; }
    .ov-msg.is-staff { align-self: flex-end; align-items: flex-end; }
    .ov-msg.is-owner { align-self: flex-end; align-items: flex-end; }
    .ov-msg-sender {
        font-size: 0.67rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.07em;
        padding: 0 4px;
        color: #DDA29E;
    }
    .ov-msg.is-staff .ov-msg-sender { color: #b8a29a; }
    .ov-msg.is-owner .ov-msg-sender { color: #e2bc8e; }
    .ov-bubble {
        padding: 12px 16px;
        border-radius: 14px;
        font-size: 0.84rem;
        line-height: 1.6;
        white-space: pre-line;
        word-break: break-word;
    }
    .ov-msg.is-ea .ov-bubble {
        background: #1b1615;
        border: 1px solid rgba(255, 255, 255, 0.06);
        border-left: 2px solid rgba(221, 162, 158, 0.58);
        color: #f6ede8;
        border-bottom-left-radius: 4px;
    }
    .ov-msg.is-staff .ov-bubble {
        background: rgba(221, 162, 158, 0.14);
        border: 1px solid rgba(221, 162, 158, 0.28);
        color: #fff8f5;
        border-bottom-right-radius: 4px;
    }
    .ov-msg.is-owner .ov-bubble {
        background: rgba(212, 163, 115, 0.15);
        border: 1px solid rgba(212, 163, 115, 0.38);
        color: #fdf6ec;
        border-bottom-right-radius: 4px;
    }
    .ov-msg-meta {
        font-size: 0.68rem;
        color: #7d6d67;
        padding: 0 4px;
    }
    .ov-composer {
        flex-shrink: 0;
        padding: 13px 22px 14px;
        border-top: 1px solid rgba(255, 255, 255, 0.06);
        background: #161211;
    }
    .ov-quick-chips {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 6px;
        margin-bottom: 9px;
    }
    .ov-qchip {
        border: 1px solid rgba(221, 162, 158, 0.20);
        background: rgba(255, 255, 255, 0.03);
        color: #dfc8bf;
        font-size: 0.72rem;
        padding: 3px 10px;
        border-radius: 999px;
        cursor: pointer;
        transition: all 0.14s ease;
    }
    .ov-qchip:hover {
        border-color: rgba(221, 162, 158, 0.48);
        color: #f8efe6;
        background: rgba(221, 162, 158, 0.10);
    }

    /* Streamlined Single-Row Simulator Control Bar */
    .ov-sim-bar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: nowrap;
        gap: 10px;
        padding: 9px 12px;
        margin-bottom: 12px;
        border-radius: 12px;
        background: #171312;
        border: 1px solid rgba(255, 255, 255, 0.07);
    }
    .ov-sim-bar-left {
        display: flex;
        align-items: center;
        flex-wrap: nowrap;
        gap: 7px;
        min-width: 0;
        flex: 1;
    }
    .ov-sim-launch-form {
        display: inline-flex;
        align-items: center;
        flex-wrap: nowrap;
        gap: 7px;
        margin: 0;
        min-width: 0;
    }
    .ov-sim-select {
        background-color: #111111 !important;
        background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 12 8' fill='none'%3E%3Cpath d='M1 1.5L6 6.5L11 1.5' stroke='%23a3928b' stroke-width='1.5' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E") !important;
        background-repeat: no-repeat !important;
        background-position: right 9px center !important;
        background-size: 10px 6px !important;
        appearance: none !important;
        -webkit-appearance: none !important;
        border: 1px solid rgba(255, 255, 255, 0.09) !important;
        color: #f3e8e2 !important;
        border-radius: 9px !important;
        font-size: 0.75rem !important;
        padding: 0 26px 0 10px !important;
        height: 31px;
        line-height: 29px;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }
    .ov-sim-select:focus {
        border-color: rgba(221, 162, 158, 0.45) !important;
        box-shadow: none !important;
    }
    .ov-sim-select option {
        background: #161112;
        color: #f8efe6;
    }
    .ov-sim-select optgroup {
        background: #120e0f;
        color: #DDA29E;
        font-weight: 700;
        font-style: normal;
    }
    .ov-sim-select.is-staff { width: 225px; max-width: 250px; }
    .ov-sim-select.is-scenario { width: 270px; max-width: 300px; }
    .ov-sim-bar-right {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        flex-shrink: 0;
    }
    .ov-sim-launch-btn {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        height: 31px;
        padding: 0 13px;
        border-radius: 9px;
        border: none;
        background: linear-gradient(135deg, #e5b8a8 0%, #d98f83 100%);
        color: #191013;
        font-size: 0.75rem;
        font-weight: 700;
        cursor: pointer;
        white-space: nowrap;
        flex-shrink: 0;
        transition: filter 0.14s ease;
    }
    .ov-sim-launch-btn:hover { filter: brightness(1.06); }

    /* Clean Single-Band Simulator Chat Header */
    .ov-sim-head {
        flex-shrink: 0;
        padding: 11px 18px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        background: rgba(23, 19, 18, 0.72);
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
    }
    .ov-sim-head-left {
        display: flex;
        align-items: center;
        gap: 8px;
        min-width: 0;
        flex: 1;
    }
    .ov-sim-tag {
        display: inline-flex;
        align-items: center;
        padding: 2px 7px;
        border-radius: 6px;
        font-size: 0.63rem;
        font-weight: 700;
        letter-spacing: 0.06em;
        background: rgba(245, 158, 11, 0.16);
        border: 1px solid rgba(245, 158, 11, 0.34);
        color: #fcd882;
        flex-shrink: 0;
    }
    .ov-sim-head-title {
        font-size: 0.82rem;
        font-weight: 600;
        color: #f8efe6;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }
    .ov-sim-head-right {
        display: inline-flex;
        align-items: center;
        gap: 10px;
        flex-shrink: 0;
        font-size: 0.72rem;
        color: #b8a29a;
    }
    .ov-sim-copy-btn {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 3px 10px;
        border-radius: 999px;
        border: 1px solid rgba(255, 255, 255, 0.10);
        background: rgba(255, 255, 255, 0.03);
        color: #cbb8b0;
        font-size: 0.70rem;
        font-weight: 600;
        line-height: 1.3;
        white-space: nowrap;
        cursor: pointer;
        transition: border-color 0.14s ease, color 0.14s ease, background 0.14s ease;
    }
    .ov-sim-copy-btn:hover:not(:disabled) {
        border-color: rgba(221, 162, 158, 0.42);
        background: rgba(221, 162, 158, 0.10);
        color: #f8efe6;
    }
    .ov-sim-copy-btn.is-copied,
    .ov-sim-copy-btn.is-copied:hover {
        border-color: rgba(110, 231, 183, 0.44);
        background: rgba(16, 185, 129, 0.14);
        color: #6ee7b7;
    }
    .ov-sim-copy-btn:disabled {
        opacity: 0.42;
        cursor: not-allowed;
    }

    .ov-mobile-back-btn {
        display: none;
    }

    @media (max-width: 1100px) {
        .ov-sim-bar { flex-wrap: wrap; }
        .ov-sim-bar-left { flex-wrap: wrap; }
    }

    /* Phase 2: Master-Detail Mobile Pattern & Simulator Mobile Layout (< 1024px) */
    @media (max-width: 1023.98px) {
        .ov-subbar {
            flex-direction: column;
            align-items: stretch;
            gap: 8px;
        }
        .ov-mode-pills {
            width: 100%;
            max-width: 100%;
            min-width: 0;
            justify-content: flex-start;
            overflow-x: auto;
            overflow-y: hidden;
            -webkit-overflow-scrolling: touch;
            touch-action: pan-x;
            flex-wrap: nowrap;
            scrollbar-width: none;
            padding-right: 1rem;
        }
        .ov-mode-pills::-webkit-scrollbar {
            display: none;
        }
        .ov-mode-pill {
            min-height: 40px;
            flex: 0 0 auto;
            white-space: nowrap;
        }
        .ov-auto-toggle-form {
            width: 100%;
        }
        .ov-auto-pill {
            width: 100%;
            justify-content: space-between;
            min-height: 40px;
            padding: 6px 12px;
        }

        /* Master-Detail: Show ONE pane at a time on mobile/tablet (< 1024px) */
        .ov-split {
            display: block;
            height: auto;
            overflow: visible;
        }
        .ov-split.is-mobile-list .ov-rail {
            display: flex;
            width: 100%;
            height: auto;
            max-height: none;
            border-right: none;
            border-bottom: none;
            border-radius: 14px;
        }
        .ov-split.is-mobile-list .ov-detail {
            display: none !important;
        }
        .ov-split.is-mobile-detail .ov-rail {
            display: none !important;
        }
        .ov-split.is-mobile-detail .ov-detail {
            display: flex;
            flex-direction: column;
            width: 100%;
            height: auto !important;
            min-height: 0 !important;
            max-height: none !important;
            border-radius: 14px;
            overflow: visible !important;
        }
        .ov-rail-pills {
            width: 100%;
            max-width: 100%;
            min-width: 0;
            justify-content: flex-start;
            overflow-x: auto;
            overflow-y: hidden;
            -webkit-overflow-scrolling: touch;
            touch-action: pan-x;
            flex-wrap: nowrap !important;
            scrollbar-width: none;
            gap: 6px;
            padding: 0 1rem 2px 0;
        }
        .ov-rail-pills::-webkit-scrollbar {
            display: none;
        }
        .ov-fpill {
            min-height: 36px;
            padding: 5px 11px;
            font-size: 0.74rem;
            flex: 0 0 auto;
            white-space: nowrap;
        }
        .ov-group-head {
            min-height: 48px;
            padding: 11px 14px;
        }
        .ov-row {
            min-height: 46px;
            padding: 10px 38px 10px 12px;
        }
        .ov-card-del {
            opacity: 0.7;
            width: 34px;
            height: 34px;
        }
        .ov-mobile-back-btn {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 6px 12px;
            margin-bottom: 8px;
            border-radius: 999px;
            border: 1px solid rgba(221, 162, 158, 0.30);
            background: rgba(221, 162, 158, 0.10);
            color: #f4ccc8;
            font-size: 0.76rem;
            font-weight: 600;
            text-decoration: none;
            min-height: 36px;
            align-self: flex-start;
        }
        .ov-mobile-back-btn:hover {
            background: rgba(221, 162, 158, 0.20);
            color: #ffffff;
        }
        .ov-detail-head {
            flex-direction: column;
            align-items: stretch;
            gap: 10px;
            padding: 12px 14px;
        }
        .ov-detail-head-actions {
            width: 100%;
            justify-content: flex-start;
            flex-wrap: wrap;
            gap: 8px;
        }
        .ov-messages {
            flex: 0 1 auto;
            min-height: 300px;
            max-height: 55dvh;
            overflow-y: auto !important;
            overflow-x: hidden !important;
            -webkit-overflow-scrolling: touch;
            touch-action: pan-y;
            overscroll-behavior-y: contain;
            padding: 14px 12px 18px;
        }
        .ov-composer {
            position: relative;
            bottom: auto;
            padding: 10px 12px calc(1.5rem + env(safe-area-inset-bottom, 0px)) !important;
            border-radius: 0 0 14px 14px;
        }
        .ov-composer .d-flex {
            flex-direction: column !important;
            align-items: stretch !important;
            gap: 7px !important;
        }
        .ov-composer textarea.ea-p2-input {
            width: 100% !important;
            min-height: 48px !important;
            padding: 9px 12px !important;
            font-size: 16px !important;
            line-height: 1.38 !important;
        }
        .ov-composer .ea-p2-btn-primary {
            width: 100%;
            justify-content: center;
            min-height: 42px;
        }
        .ov-msg {
            max-width: 88%;
        }

        /* Simulator (Test Mode) Compact Mobile Controls & Unblocked Scrollable Chat */
        .ov-sim-bar {
            flex-direction: column;
            align-items: stretch;
            gap: 6px;
            padding: 8px 10px;
            margin-bottom: 8px;
        }
        .ov-sim-bar-left {
            width: 100%;
            flex-direction: column;
            align-items: stretch;
            gap: 6px;
        }
        .ov-sim-tag {
            align-self: flex-start;
        }
        .ov-sim-launch-form {
            width: 100%;
            flex-direction: column;
            align-items: stretch;
            gap: 6px;
        }
        .ov-sim-select.is-staff,
        .ov-sim-select.is-scenario {
            width: 100% !important;
            max-width: 100% !important;
            height: 38px !important;
            line-height: 36px !important;
            font-size: 16px !important;
        }
        .ov-sim-launch-btn {
            width: 100%;
            justify-content: center;
            height: 38px;
            font-size: 0.82rem;
        }
        .ov-sim-bar-right {
            width: 100%;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .ov-sim-bar-right form {
            flex: 1 1 0%;
        }
        .ov-sim-bar-right button {
            width: 100%;
            justify-content: center;
            height: 36px !important;
            min-height: 36px !important;
            padding: 0 10px !important;
            font-size: 0.74rem;
        }
        .ov-sim-shell {
            height: auto !important;
            min-height: 0 !important;
            max-height: none !important;
            overflow: visible !important;
        }
        .ov-sim-shell > .ov-detail {
            height: auto !important;
            min-height: 0 !important;
            overflow: visible !important;
            border-radius: 14px;
        }
        .ov-sim-shell .ov-messages,
        #ovSimMessages {
            flex: 0 1 auto;
            min-height: 360px !important;
            max-height: 58dvh !important;
            overflow-y: auto !important;
            overflow-x: hidden !important;
            -webkit-overflow-scrolling: touch;
            touch-action: pan-y;
            overscroll-behavior-y: contain;
            padding: 14px 12px 18px;
        }
        .ov-sim-head {
            flex-wrap: wrap;
            padding: 9px 12px;
            gap: 6px;
            border-radius: 14px 14px 0 0;
        }
        .ov-sim-head-right {
            width: 100%;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 6px;
        }
        .ov-sim-copy-btn {
            min-height: 34px;
            padding: 4px 11px;
            font-size: 0.74rem;
        }
        .ov-quick-chips {
            width: 100%;
            max-width: 100%;
            min-width: 0;
            flex-wrap: nowrap;
            overflow-x: auto;
            overflow-y: hidden;
            -webkit-overflow-scrolling: touch;
            touch-action: pan-x;
            scrollbar-width: none;
            padding: 0 1rem 4px 0;
            margin-bottom: 6px;
        }
        .ov-quick-chips::-webkit-scrollbar {
            display: none;
        }
        .ov-quick-chips .ov-qchip,
        .ov-qchip {
            flex: 0 0 auto;
            white-space: nowrap;
            min-height: 34px;
            padding: 4px 11px;
        }
    }
</style>

@if (session('success'))
    <div class="ea-flash is-success mb-3">{{ session('success') }}</div>
@endif
@if ($errors->any())
    <div class="ea-flash is-error mb-3">{{ $errors->first() }}</div>
@endif

{{-- Sub-Mode Bar: Live Team Inbox | Simulator (Test Mode) + Autonomous EA Follow-Ups Toggle --}}
<div class="ov-subbar">
    <div class="ov-mode-pills" role="tablist" aria-label="Team Oversight modes">
        <a href="{{ route('command-center.index', ['tab' => 'oversight', 'view' => 'live']) }}"
           class="ov-mode-pill {{ ($ovView === 'live' || $ovView === 'escalations') ? 'active' : '' }}">
            <i class="bx bx-group"></i>
            <span>Live Team Inbox</span>
            <span class="ov-pill-badge ea-num" style="background: rgba(255, 255, 255, 0.08); color: #e5d5ce;">{{ (int) ($ovCounts['all'] ?? 0) }}</span>
        </a>
        <a href="{{ route('command-center.index', ['tab' => 'oversight', 'view' => 'simulator']) }}"
           class="ov-mode-pill is-sim {{ $ovView === 'simulator' ? 'active' : '' }}">
            <i class="bx bx-test-tube"></i>
            <span>Simulator</span>
            <span class="ov-pill-badge is-amber">Test Mode</span>
        </a>
    </div>

    @if ($ovIsAdmin)
        <form id="ovAutoToggleForm"
              action="{{ route('ai-ea.oversight.autonomous-toggle') }}"
              method="POST"
              class="ov-auto-toggle-form">
            @csrf
            <input type="hidden" name="return_tab" value="oversight">
            <input type="hidden" name="view" value="{{ $ovView }}">
            <input type="hidden" name="status" value="{{ $ovStatus }}">
            <input type="hidden" name="staff_id" value="{{ $ovStaff }}">
            <input type="hidden" name="enabled" id="ovAutoToggleInput" value="{{ $ovAutoEnabled ? '0' : '1' }}">
            <button type="submit"
                    id="ovAutoToggleBtn"
                    class="ov-auto-pill {{ $ovAutoEnabled ? 'is-on' : 'is-off' }}"
                    role="switch"
                    aria-checked="{{ $ovAutoEnabled ? 'true' : 'false' }}"
                    data-autonomous-enabled="{{ $ovAutoEnabled ? '1' : '0' }}"
                    title="Pause or resume scheduled Autonomous EA KPI & Operational Ownership follow-ups (10:00 AM, 2:00 PM, 6:00 PM AST)">
                <span class="ov-auto-dot" aria-hidden="true"></span>
                <span>Autonomous EA Follow-Ups</span>
                <span class="ov-auto-track" aria-hidden="true"><span class="ov-auto-knob"></span></span>
                <span class="ov-auto-state" id="ovAutoToggleState">{{ $ovAutoEnabled ? 'ON' : 'Paused' }}</span>
            </button>
        </form>
    @endif
</div>

@if ($ovView === 'live' || $ovView === 'escalations')
    @if ($ovView === 'escalations' || $ovStatus === 'escalations')
        <div class="ov-esc-banner">
            <div>
                <strong>Escalations &amp; Overdue Hub</strong> &mdash;
                <span class="ea-num">{{ (int) ($ovCounts['escalated'] ?? 0) }} escalated</span> &middot;
                <span class="ea-num">{{ (int) ($ovCounts['overdue'] ?? 0) }} past SLA deadline</span>
            </div>
            <span style="font-size: 0.72rem; opacity: 0.85;">Sorted by severity &amp; oldest breach</span>
        </div>
    @endif

    @php
        $ovMobileShowDetail = request()->filled('thread') && $ovActiveLive !== null;
        $ovDetailCollapsed = $ovActiveLive === null;
        $ovBackToListUrl = route('command-center.index', array_filter([
            'tab' => 'oversight',
            'view' => $ovView,
            'status' => $ovStatus,
        ]));
    @endphp
    <div class="ov-split {{ $ovMobileShowDetail ? 'is-mobile-detail' : 'is-mobile-list' }} {{ $ovDetailCollapsed ? 'is-detail-collapsed' : '' }}"
         id="ovLiveSplit"
         data-active-thread-id="{{ $ovActiveLive ? (int) $ovActiveLive->id : '' }}">
        {{-- Left Rail: Single-Row Filter Pills + Collapsible Staff Groups --}}
        <aside class="ov-rail" aria-label="Team accountability threads">
            <div class="ov-rail-head">
                <div class="ov-rail-pills" id="ovRailFilterBar">
                    @php
                        $railFilters = [
                            'all' => ['label' => 'All', 'esc' => false],
                            'action_required' => ['label' => 'Action Required', 'esc' => false],
                            'escalations' => ['label' => 'Escalations', 'esc' => true],
                            'resolved' => ['label' => 'Resolved', 'esc' => false],
                        ];
                    @endphp
                    @foreach ($railFilters as $fKey => $fMeta)
                        @php
                            $isActiveFilter = ($fKey === 'escalations' && ($ovView === 'escalations' || $ovStatus === 'escalations'))
                                || ($fKey !== 'escalations' && $ovView !== 'escalations' && $ovStatus === $fKey);
                        @endphp
                        <a href="{{ route('command-center.index', array_filter(['tab' => 'oversight', 'view' => 'live', 'status' => $fKey])) }}"
                           data-ov-filter="{{ $fKey }}"
                           class="ov-fpill {{ $isActiveFilter ? 'active' : '' }} {{ $fMeta['esc'] ? 'is-esc' : '' }}">
                            <span>{{ $fMeta['label'] }}</span>
                            <span class="ov-fpill-num ea-num">{{ (int) ($ovCounts[$fKey] ?? 0) }}</span>
                        </a>
                    @endforeach
                </div>
            </div>

            <div class="ov-col-scroll" id="ovLiveThreadList">
                @forelse ($ovStaffGroups as $grp)
                    @php
                        $grpHasActive = $ovActiveLive && (int) $ovActiveLive->staff_user_id === (int) $grp['staff_user_id'];
                        $grpEsc = (int) ($grp['escalated_count'] ?? 0);
                        $grpPend = (int) ($grp['pending_count'] ?? 0);
                        $grpTotal = (int) ($grp['total_count'] ?? 0);
                        $grpExpanded = $grpHasActive || $grpEsc > 0 || $grpPend > 0 || $ovStatus === 'resolved';
                        $grpCountLabel = $grpEsc > 0
                            ? ($grpPend > 0 ? "{$grpEsc} esc · {$grpPend}" : "{$grpEsc} esc")
                            : (string) $grpTotal;
                    @endphp
                    <div class="ov-group {{ ! empty($grp['is_owner']) ? 'is-owner' : '' }} {{ $grpEsc > 0 ? 'has-esc' : '' }} {{ $grpExpanded ? '' : 'is-collapsed' }}"
                         data-ov-staff-group="{{ $grp['staff_user_id'] }}">
                        <button type="button"
                                class="ov-group-head"
                                data-ov-group-toggle
                                aria-expanded="{{ $grpExpanded ? 'true' : 'false' }}">
                            <span class="ov-group-left">
                                <span class="ov-avatar" aria-hidden="true">{{ $grp['initials'] }}</span>
                                <span class="ov-group-ident">
                                    <span class="ov-group-name">{{ $grp['staff_name'] }}</span>
                                    <span class="ov-group-role">{{ $grp['dept_tag'] }}</span>
                                </span>
                            </span>
                            <span class="ov-group-right">
                                <span class="ov-gcount ea-num {{ $grpEsc > 0 ? 'is-esc' : '' }}"
                                      title="{{ $grpTotal }} total ({{ $grpEsc }} escalated, {{ $grpPend }} pending)">
                                    @if ($grpEsc > 0)
                                        <span class="ov-gdot" aria-hidden="true"></span>
                                    @endif
                                    <span>{{ $grpCountLabel }}</span>
                                </span>
                                <i class="bx bx-chevron-down ov-gchev" aria-hidden="true"></i>
                            </span>
                        </button>

                        <div class="ov-group-body">
                            <div class="ov-group-inner">
                                @foreach ($grp['threads'] as $lt)
                                    @php
                                        $isSel = $ovActiveLive && (int) $ovActiveLive->id === (int) $lt->id;
                                        $isBreached = $lt->isEffectivelyEscalated();
                                        $effectiveStatus = $lt->effectiveStatus();
                                        $slaText = $isBreached
                                            ? ($lt->slaBreachDurationLabel() ?: $lt->slaCountdownLabel())
                                            : $lt->slaCountdownLabel();
                                    @endphp
                                    <div class="ov-row-wrap">
                                        <a href="{{ route('command-center.index', array_filter(['tab' => 'oversight', 'view' => $ovView, 'status' => $ovStatus, 'thread' => $lt->id])) }}"
                                           data-ov-thread-id="{{ $lt->id }}"
                                           data-ov-effective-status="{{ $effectiveStatus }}"
                                           class="ov-row {{ $isSel ? 'is-active' : '' }} {{ $isBreached ? 'is-breached' : '' }}">
                                            <span class="ov-row-dot is-{{ $effectiveStatus }}"
                                                  title="{{ $lt->effectiveStatusLabel() }}"
                                                  aria-hidden="true"></span>
                                            <span class="ov-row-content">
                                                <span class="ov-row-title">{{ $lt->title }}</span>
                                                @if ($slaText)
                                                    <span class="ov-row-sla ea-num {{ $isBreached ? 'is-breached' : ($effectiveStatus === 'resolved' ? 'is-resolved' : '') }}">
                                                        {{ $slaText }}
                                                    </span>
                                                @endif
                                            </span>
                                        </a>
                                        @if ($ovIsAdmin)
                                            <button type="button"
                                                    class="ov-card-del"
                                                    data-ov-delete-trigger
                                                    data-delete-url="{{ route('ai-ea.oversight.destroy', $lt) }}"
                                                    data-thread-title="{{ $lt->title }}"
                                                    data-thread-staff="{{ $grp['staff_name'] }}"
                                                    title="Delete thread permanently"
                                                    aria-label="Delete thread {{ $lt->title }}">
                                                <i class="bx bx-trash"></i>
                                            </button>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    </div>
                @empty
                    <div class="ea-p2-empty">
                        No live staff threads match this filter right now.
                    </div>
                @endforelse
                @if ($ovStaffGroups->isNotEmpty())
                    <div class="ov-rail-collapsed-hint" id="ovRailCollapsedHint">
                        Expand any staff group and select a thread to open the conversation.
                    </div>
                @endif
            </div>
        </aside>

        {{-- Right Pane: Single-Band Header, Airy Conversation & Sticky Owner Composer --}}
        <section class="ov-detail" id="ovLiveDetailPane" aria-label="Active team thread" aria-hidden="{{ $ovDetailCollapsed ? 'true' : 'false' }}">
            @if ($ovActiveLive)
                @php
                    $ovActiveEffStatus = $ovActiveLive->effectiveStatus();
                    $ovActiveEffLabel = $ovActiveLive->effectiveStatusLabel();
                @endphp
                <div class="ov-detail-head {{ $ovActiveIsBreached ? 'is-breached' : '' }}">
                    <a href="{{ $ovBackToListUrl }}"
                       id="ovMobileBackBtn"
                       class="ov-mobile-back-btn"
                       aria-label="Back to Team Oversight inbox">
                        <i class="bx bx-arrow-back"></i>
                        <span>Back to Inbox</span>
                    </a>
                    <div class="ov-detail-head-main">
                        <div class="d-flex align-items-center flex-wrap gap-2">
                            <span style="font-size: 0.82rem; font-weight: 700; color: {{ $ovActiveLive->staffUser?->isAdmin() ? '#f3d9a4' : '#DDA29E' }};">
                                {{ $ovFormatRecipientName($ovActiveLive->staffUser) }}
                            </span>
                            <span style="font-size: 0.72rem; color: #96847d;">
                                &middot; {{ $ovResolveRole($ovActiveLive->staffUser) }}
                            </span>
                            <span id="ovLiveStatusBadge" class="ov-status is-{{ $ovActiveEffStatus }}">
                                {{ $ovActiveEffLabel }}
                            </span>
                        </div>
                        <div class="ov-detail-title">{{ $ovActiveLive->title }}</div>
                        @if ($ovActiveLive->dueLabelAst() || ($ovActiveIsBreached && $ovActiveBreachLabel))
                            <div class="ov-detail-meta-line ea-num">
                                @if ($ovActiveLive->dueLabelAst())
                                    <span style="color: #d4a373;">
                                        <i class="bx bx-calendar-event"></i> Hard Deadline: {{ $ovActiveLive->dueLabelAst() }}
                                    </span>
                                @endif
                                @if ($ovActiveLive->dueLabelAst() && $ovActiveIsBreached && $ovActiveBreachLabel)
                                    <span style="opacity: 0.45;">&middot;</span>
                                @endif
                                @if ($ovActiveIsBreached && $ovActiveBreachLabel)
                                    <span class="ov-detail-sla-breach">
                                        <i class="bx bx-error-circle"></i> {{ $ovActiveBreachLabel }}
                                    </span>
                                @endif
                            </div>
                        @endif
                    </div>

                    <div class="ov-detail-head-actions">
                        @if ($ovActiveLive->status !== 'resolved')
                            <form action="{{ route('ai-ea.oversight.resolve', $ovActiveLive) }}" method="POST" class="m-0">
                                @csrf
                                <button type="submit" id="ovHeaderResolveBtn" class="ea-p2-btn-ghost ea-p2-btn-sm" style="border-color: rgba(110, 231, 183, 0.36); color: #6ee7b7; white-space: nowrap;">
                                    <i class="bx bx-check-double"></i> Mark Resolved
                                </button>
                            </form>
                        @endif

                        @if ($ovIsAdmin)
                            <button type="button"
                                    id="ovHeaderDeleteBtn"
                                    class="ea-p2-btn-danger ea-p2-btn-sm"
                                    style="white-space: nowrap;"
                                    data-ov-delete-trigger
                                    data-delete-url="{{ route('ai-ea.oversight.destroy', $ovActiveLive) }}"
                                    data-thread-title="{{ $ovActiveLive->title }}"
                                    data-thread-staff="{{ $ovActiveLive->staffUser?->name ?? 'Staff' }}">
                                <i class="bx bx-trash"></i> Delete
                            </button>
                        @endif
                    </div>
                </div>

                @if ($ovActiveLive->escalation_reason)
                    <div class="ov-esc-strip">
                        <strong>Escalation Trigger:</strong> {{ $ovActiveLive->escalation_reason }}
                    </div>
                @endif

                <div class="ov-messages" id="ovLiveMessages">
                    @foreach ($ovActiveLive->messages as $msg)
                        @php
                            $mClass = $msg->sender_type === 'owner' ? 'is-owner' : ($msg->sender_type === 'staff' ? 'is-staff' : 'is-ea');
                            $mTime = $msg->metadata['sent_at_ast'] ?? $msg->created_at?->copy()->timezone('Asia/Qatar')->format('H:i') . ' AST';
                        @endphp
                        <div class="ov-msg {{ $mClass }}">
                            <div class="ov-msg-sender">{{ $msg->senderLabel() }}</div>
                            <div class="ov-bubble">{{ $msg->body }}</div>
                            <div class="ov-msg-meta ea-num">{{ $mTime }}</div>
                        </div>
                    @endforeach
                </div>

                <div class="ov-composer">
                    <form action="{{ route('ai-ea.oversight.owner-reply', $ovActiveLive) }}" method="POST">
                        @csrf
                        <div class="d-flex align-items-end gap-2">
                            <textarea
                                name="body"
                                rows="1"
                                required
                                class="form-control ea-p2-input"
                                style="resize: none; background: #111111 !important;"
                                placeholder="Jump in directly as {{ $ovCallerIdentity['speaker_label'] }}..."
                            ></textarea>
                            <button type="submit" class="ea-p2-btn-primary" style="white-space: nowrap;">
                                <i class="bx bx-send"></i> Reply as Owner
                            </button>
                        </div>
                        <label class="d-inline-flex align-items-center gap-2 mt-2" style="font-size: 0.73rem; color: #9e8c85; cursor: pointer;">
                            <input type="checkbox" name="resolve_after" value="1" class="form-check-input m-0">
                            <span>Mark thread resolved after posting my reply</span>
                        </label>
                    </form>
                </div>
            @else
                <div class="ea-p2-empty my-auto">
                    Select a thread on the left to review EA directives or reply directly as Owner.
                </div>
            @endif
        </section>
    </div>

@else
    {{-- ===================================================================== --}}
    {{-- MODE B: ADMIN-ONLY ROLE SIMULATOR (STREAMLINED SINGLE-ROW + 70/30)    --}}
    {{-- ===================================================================== --}}
    <div class="ov-sim-bar" id="ovSimControlBar">
        <div class="ov-sim-bar-left">
            <span class="ov-sim-tag" title="Isolated Test Mode — zero production impact">TEST MODE</span>
            <form action="{{ route('ai-ea.simulator.launch') }}" method="POST" id="ovSimLaunchForm" class="ov-sim-launch-form">
                @csrf
                <select id="ovSimStaffPicker"
                        name="staff_user_id"
                        aria-label="Impersonate direct report"
                        class="form-select form-select-sm ov-sim-select is-staff">
                    @foreach ($ovStaffOptions as $opt)
                        @php
                            $deptTag = $opt['dept_tag'] ?? (implode(' · ', (array) ($opt['role_labels'] ?? [])) ?: 'Staff');
                        @endphp
                        <option value="{{ $opt['user_id'] }}" {{ $ovSimStaffId === (int) $opt['user_id'] ? 'selected' : '' }}>
                            {{ $opt['name'] }} — {{ $deptTag }}
                        </option>
                    @endforeach
                </select>

                @php
                    $activeScenarioKey = $ovActiveSim
                        ? (string) ($ovActiveSim->messages->first()?->metadata['scenario_key'] ?? $ovActiveSim->category)
                        : '';
                @endphp
                <select id="ovSimScenarioPicker"
                        name="scenario"
                        required
                        aria-label="Select simulator scenario"
                        class="form-select form-select-sm ov-sim-select is-scenario">
                    <option value="" disabled {{ $activeScenarioKey === '' ? 'selected' : '' }}>Select scenario...</option>
                    @foreach ($ovSelectedSimGroups as $sGroup)
                        <optgroup label="{{ $sGroup['label'] }}">
                            @foreach ($sGroup['items'] as $sItem)
                                <option value="{{ $sItem['key'] }}" {{ $activeScenarioKey === $sItem['key'] ? 'selected' : '' }}>
                                    {{ $sItem['label'] }}
                                </option>
                            @endforeach
                        </optgroup>
                    @endforeach
                </select>

                <button type="submit" id="ovSimLaunchBtn" class="ov-sim-launch-btn">
                    <i class="bx bx-play"></i>
                    <span>Launch</span>
                </button>
            </form>
        </div>

        <div class="ov-sim-bar-right">
            @if ($ovActiveSim)
                <form action="{{ route('ai-ea.simulator.reset', $ovActiveSim) }}" method="POST" class="m-0">
                    @csrf
                    <button type="submit" id="ovSimResetBtn" class="ea-p2-btn-ghost ea-p2-btn-sm" style="height: 31px; padding: 0 11px;">
                        <i class="bx bx-reset"></i> Reset
                    </button>
                </form>
            @endif

            <form action="{{ route('ai-ea.simulator.clear-all') }}" method="POST" class="m-0"
                  onsubmit="return confirm('Delete all Simulator (Test Mode) threads? Production staff threads are never touched.');">
                @csrf
                @method('DELETE')
                <button type="submit" id="ovSimClearBtn" class="ea-p2-btn-danger ea-p2-btn-sm" style="height: 31px; padding: 0 11px;" {{ $ovTestThreads->isEmpty() ? 'disabled' : '' }}>
                    <i class="bx bx-trash"></i> Clear All
                </button>
            </form>
        </div>
    </div>

    @if ($ovActiveSim && $ovInspector)
        @php
            $cleanSimTitle = preg_replace('/^\[SIM\]\s*/i', '', (string) $ovActiveSim->title);
            $cleanSimTitle = preg_replace('/\s*—\s*' . preg_quote((string) $ovInspector['staff_name'], '/') . '$/i', '', (string) $cleanSimTitle);
        @endphp
        <div class="ov-sim-shell w-full" id="ovSimShell">
            <div class="ov-detail">
                <div class="ov-sim-head">
                    <div class="ov-sim-head-left">
                        <span class="ov-sim-tag">SIM</span>
                        <span class="ov-sim-head-title" title="{{ $ovInspector['staff_name'] }} · {{ $cleanSimTitle }}">
                            <span style="color: #DDA29E;">{{ $ovInspector['staff_name'] }}</span>
                            <span style="opacity: 0.45; margin: 0 5px;">&middot;</span>
                            <span>{{ $cleanSimTitle }}</span>
                        </span>
                    </div>
                    <div class="ov-sim-head-right">
                        @if ($ovActiveSim->dueLabelAst())
                            <span class="ea-num" style="color: #d4a373; white-space: nowrap;">
                                <i class="bx bx-time-five"></i> {{ $ovActiveSim->dueLabelAst() }}
                            </span>
                        @elseif (! empty($ovActiveSim->messages->first()?->metadata['target_met']))
                            <span class="ea-num" style="color: #6ee7b7; background: rgba(16, 185, 129, 0.12); border: 1px solid rgba(110, 231, 183, 0.30); border-radius: 999px; padding: 2px 9px; font-size: 0.70rem; font-weight: 700; white-space: nowrap;">
                                <i class="bx bx-check-circle"></i> Target Met
                            </span>
                        @endif
                        <button type="button"
                                id="ovSimCopyBtn"
                                class="ov-sim-copy-btn"
                                data-sim-header="[SIM] {{ $ovInspector['staff_name'] }} — {{ $cleanSimTitle }}"
                                {{ $ovActiveSim->messages->isEmpty() ? 'disabled' : '' }}
                                title="Copy full simulated conversation">
                            <i class="bx bx-copy"></i>
                            <span>Copy Chat</span>
                        </button>
                    </div>
                </div>

                <div class="ov-messages" id="ovSimMessages">
                    <div class="ov-sim-messages-inner" id="ovSimMessagesInner">
                        @foreach ($ovActiveSim->messages as $msg)
                            @php
                                $mClass = $msg->sender_type === 'staff' ? 'is-staff' : ($msg->sender_type === 'owner' ? 'is-owner' : 'is-ea');
                                $mLabel = $msg->sender_type === 'staff' ? ($ovInspector['staff_name'] . ' (Simulated)') : $msg->senderLabel();
                                $mTime = $msg->metadata['sent_at_ast'] ?? $msg->created_at?->copy()->timezone('Asia/Qatar')->format('H:i') . ' AST';
                            @endphp
                            <div class="ov-msg {{ $mClass }}">
                                <div class="ov-msg-sender">{{ $mLabel }}</div>
                                <div class="ov-bubble">{{ $msg->body }}</div>
                                <div class="ov-msg-meta ea-num">{{ $mTime }}</div>
                            </div>
                        @endforeach
                    </div>
                </div>

                <div class="ov-composer">
                    <div class="ov-sim-composer-inner">
                        <div class="ov-quick-chips">
                            <button type="button" class="ov-qchip" data-sim-prompt="Okay, on it">Okay, on it</button>
                            <button type="button" class="ov-qchip" data-sim-prompt="Working on it">Working on it</button>
                            <button type="button" class="ov-qchip" data-sim-prompt="Done, all cleared">Done, all cleared</button>
                            <button type="button" class="ov-qchip" data-sim-prompt="Only Afnan can approve this refund exception">Report blocker</button>
                        </div>

                        <form id="ovSimReplyForm" action="{{ route('ai-ea.simulator.reply', $ovActiveSim) }}" method="POST">
                            @csrf
                            <div class="d-flex align-items-end gap-2">
                                <textarea
                                    id="ovSimReplyInput"
                                    name="body"
                                    rows="1"
                                    required
                                    class="form-control ea-p2-input"
                                    style="resize: none; background: #111111 !important;"
                                    placeholder="Reply as {{ $ovInspector['staff_name'] }}..."
                                ></textarea>
                                <button type="submit" id="ovSimReplyBtn" class="ea-p2-btn-primary" style="white-space: nowrap;">
                                    <i class="bx bx-send"></i> Reply as {{ explode(' ', $ovInspector['staff_name'])[0] }}
                                </button>
                            </div>

                            <label class="d-inline-flex align-items-center gap-2 mt-2" style="font-size: 0.71rem; color: #9e8c85; cursor: pointer;">
                                <input type="checkbox" id="ovSimRealTelegram" name="send_real_telegram" value="1" class="form-check-input m-0">
                                <span>Send real Telegram ping on escalation (unchecked = dry-run preview)</span>
                            </label>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    @else
        <div class="ea-p2-surface">
            <div class="ea-p2-empty">
                Select a direct report and scenario above, then click <strong>Launch</strong> to start an isolated Test Mode simulation grounded in live CRM data.
            </div>
        </div>
    @endif
@endif

{{-- Admin-Only Permanent Thread Delete Confirmation Modal --}}
@if ($ovIsAdmin)
<div class="modal fade ov-del-modal" id="ovDeleteThreadModal" tabindex="-1" aria-labelledby="ovDeleteThreadModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title d-flex align-items-center gap-2" id="ovDeleteThreadModalLabel" style="font-family: 'Playfair Display', serif; font-size: 1.08rem; font-weight: 700; color: #ffe4e6;">
                    <i class="bx bx-trash" style="color: #fb7185;"></i>
                    <span>Delete Thread Permanently?</span>
                </h5>
                <button type="button" class="ov-del-close" data-bs-dismiss="modal" aria-label="Close">
                    <i class="bx bx-x"></i>
                </button>
            </div>
            <div class="modal-body">
                <p class="mb-0" style="font-size: 0.85rem; line-height: 1.58; color: #e8d8d0;">
                    Delete this thread permanently? This will remove it from both Oversight and the staff member's EA Inbox.
                </p>
                <div class="ov-del-context">
                    <div id="ovDelModalStaff" style="font-weight: 700; color: #DDA29E;"></div>
                    <div id="ovDelModalTitle" style="color: #f8efe6; margin-top: 2px;"></div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="ea-p2-btn-ghost ea-p2-btn-sm" data-bs-dismiss="modal">Cancel</button>
                <form id="ovDeleteThreadForm" action="#" method="POST" class="m-0">
                    @csrf
                    @method('DELETE')
                    <input type="hidden" name="view" value="{{ $ovView }}">
                    <input type="hidden" name="status" value="{{ $ovStatus }}">
                    <input type="hidden" name="staff_id" value="{{ $ovStaff }}">
                    <button type="submit" id="ovConfirmDeleteBtn" class="ea-p2-btn-danger ea-p2-btn-sm" style="background: rgba(225, 29, 72, 0.28); border-color: rgba(244, 63, 94, 0.65); color: #ffe4e6;">
                        <i class="bx bx-trash"></i> Delete Permanently
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>
@endif

<script>
(function () {
    // 0. Collapsible Staff Groups (sync right-hand message detail pane with group collapse state)
    const liveSplitEl = document.getElementById('ovLiveSplit');
    const liveDetailPane = document.getElementById('ovLiveDetailPane');

    const collapseLiveDetailPane = () => {
        if (!liveSplitEl) return;
        liveSplitEl.classList.add('is-detail-collapsed');
        liveSplitEl.classList.remove('is-mobile-detail');
        liveSplitEl.classList.add('is-mobile-list');
        liveSplitEl.setAttribute('data-active-thread-id', '');

        if (liveDetailPane) {
            liveDetailPane.setAttribute('aria-hidden', 'true');
        }

        document.querySelectorAll('#ovLiveThreadList .ov-row.is-active').forEach((row) => {
            row.classList.remove('is-active');
        });

        // Remove stale ?thread= query param so refreshing does not resurrect a closed thread
        try {
            const url = new URL(window.location.href);
            if (url.searchParams.has('thread')) {
                url.searchParams.delete('thread');
                window.history.replaceState({}, '', url.toString());
            }
        } catch (err) {}
    };

    const syncDetailWithGroupCollapseState = (toggledGroup, justCollapsed) => {
        if (!liveSplitEl) return;
        const activeId = (liveSplitEl.getAttribute('data-active-thread-id') || '').trim();
        const allGroups = Array.from(document.querySelectorAll('#ovLiveThreadList .ov-group'));
        const allCollapsed = allGroups.length > 0 && allGroups.every((g) => g.classList.contains('is-collapsed'));

        let collapsedActiveGroup = false;
        if (justCollapsed && toggledGroup) {
            if (toggledGroup.querySelector('.ov-row.is-active')) {
                collapsedActiveGroup = true;
            } else if (activeId !== '' && toggledGroup.querySelector(`.ov-row[data-ov-thread-id="${activeId}"]`)) {
                collapsedActiveGroup = true;
            }
        }

        if (allCollapsed || collapsedActiveGroup) {
            collapseLiveDetailPane();
        }
    };

    document.querySelectorAll('[data-ov-group-toggle]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const grp = btn.closest('.ov-group');
            if (!grp) return;
            const collapsed = grp.classList.toggle('is-collapsed');
            btn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
            syncDetailWithGroupCollapseState(grp, collapsed);
        });
    });

    // If all groups are collapsed on initial load (e.g. no active thread), ensure detail pane is collapsed too
    if (liveSplitEl) {
        const initGroups = Array.from(document.querySelectorAll('#ovLiveThreadList .ov-group'));
        if (initGroups.length > 0 && initGroups.every((g) => g.classList.contains('is-collapsed'))) {
            collapseLiveDetailPane();
        }
    }

    // 1. Admin Autonomous EA Follow-Ups ON/OFF Toggle (async with graceful form fallback)
    const autoForm = document.getElementById('ovAutoToggleForm');
    const autoBtn = document.getElementById('ovAutoToggleBtn');
    const autoInput = document.getElementById('ovAutoToggleInput');
    const autoState = document.getElementById('ovAutoToggleState');

    if (autoForm && autoBtn && autoInput && autoState) {
        autoForm.addEventListener('submit', async function (e) {
            e.preventDefault();
            const desiredEnabled = autoInput.value === '1';
            autoBtn.disabled = true;

            try {
                const resp = await fetch(autoForm.action, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': autoForm.querySelector('input[name="_token"]').value
                    },
                    body: JSON.stringify({ enabled: desiredEnabled })
                });

                if (!resp.ok) {
                    autoForm.submit();
                    return;
                }

                const data = await resp.json();
                const isOn = Boolean(data.enabled);
                autoBtn.classList.toggle('is-on', isOn);
                autoBtn.classList.toggle('is-off', !isOn);
                autoBtn.setAttribute('aria-checked', isOn ? 'true' : 'false');
                autoBtn.setAttribute('data-autonomous-enabled', isOn ? '1' : '0');
                autoState.textContent = isOn ? 'ON' : 'Paused';
                autoInput.value = isOn ? '0' : '1';
            } catch (err) {
                autoForm.submit();
                return;
            } finally {
                autoBtn.disabled = false;
            }
        });
    }

    // 2. Admin-Only Thread Delete Confirmation Modal
    const delModalEl = document.getElementById('ovDeleteThreadModal');
    const delFormEl = document.getElementById('ovDeleteThreadForm');
    const delStaffEl = document.getElementById('ovDelModalStaff');
    const delTitleEl = document.getElementById('ovDelModalTitle');

    if (delModalEl && delFormEl) {
        document.querySelectorAll('[data-ov-delete-trigger]').forEach((btn) => {
            btn.addEventListener('click', (e) => {
                e.preventDefault();
                e.stopPropagation();
                const url = btn.getAttribute('data-delete-url') || '#';
                const staff = btn.getAttribute('data-thread-staff') || 'Staff';
                const title = btn.getAttribute('data-thread-title') || 'Accountability Thread';

                delFormEl.setAttribute('action', url);
                if (delStaffEl) delStaffEl.textContent = staff;
                if (delTitleEl) delTitleEl.textContent = title;

                if (window.bootstrap && window.bootstrap.Modal) {
                    window.bootstrap.Modal.getOrCreateInstance(delModalEl).show();
                } else {
                    if (window.confirm("Delete this thread permanently? This will remove it from both Oversight and the staff member's EA Inbox.")) {
                        delFormEl.submit();
                    }
                }
            });
        });
    }

    // 3. Dynamic Role-Aware KPI / Non-KPI / General Simulator Scenario Dropdown
    const simStaffPicker = document.getElementById('ovSimStaffPicker');
    const simScenarioPicker = document.getElementById('ovSimScenarioPicker');
    const simScenariosByUser = {{ \Illuminate\Support\Js::from($ovScenariosByUser) }};

    if (simStaffPicker && simScenarioPicker && simScenariosByUser && typeof simScenariosByUser === 'object') {
        const rebuildScenarioDropdown = (userId, preserveKey) => {
            const groups = simScenariosByUser[String(userId)] || simScenariosByUser[Number(userId)] || [];
            simScenarioPicker.innerHTML = '';

            const placeholder = document.createElement('option');
            placeholder.value = '';
            placeholder.disabled = true;
            placeholder.textContent = 'Select scenario...';
            simScenarioPicker.appendChild(placeholder);

            let matched = false;
            groups.forEach((grp) => {
                if (!grp || !Array.isArray(grp.items) || grp.items.length === 0) return;
                const optgroup = document.createElement('optgroup');
                optgroup.label = grp.label || 'Scenarios';
                grp.items.forEach((item) => {
                    const opt = document.createElement('option');
                    opt.value = item.key;
                    opt.textContent = item.label;
                    if (preserveKey && preserveKey === item.key) {
                        opt.selected = true;
                        matched = true;
                    }
                    optgroup.appendChild(opt);
                });
                simScenarioPicker.appendChild(optgroup);
            });

            if (!matched) {
                placeholder.selected = true;
                simScenarioPicker.value = '';
            }
        };

        simStaffPicker.addEventListener('change', () => {
            rebuildScenarioDropdown(simStaffPicker.value, '');
        });
    }

    const scrollChatToBottom = (el) => {
        if (!el) return;
        el.scrollTop = el.scrollHeight;
        window.requestAnimationFrame(() => {
            el.scrollTop = el.scrollHeight;
        });
    };

    ['ovLiveMessages', 'ovSimMessages'].forEach((id) => {
        scrollChatToBottom(document.getElementById(id));
    });

    const simInput = document.getElementById('ovSimReplyInput');
    document.querySelectorAll('.ov-qchip[data-sim-prompt]').forEach((chip) => {
        chip.addEventListener('click', () => {
            if (!simInput) return;
            simInput.value = chip.getAttribute('data-sim-prompt') || '';
            simInput.focus();
        });
    });

    const simForm = document.getElementById('ovSimReplyForm');
    const simBtn = document.getElementById('ovSimReplyBtn');
    const simMsgs = document.getElementById('ovSimMessages');
    const simMsgsInner = document.getElementById('ovSimMessagesInner');
    const simCopyBtn = document.getElementById('ovSimCopyBtn');
    const realTgBox = document.getElementById('ovSimRealTelegram');

    const syncSimCopyState = () => {
        if (!simCopyBtn) return;
        const container = simMsgsInner || simMsgs;
        const count = container ? container.querySelectorAll('.ov-msg').length : 0;
        simCopyBtn.disabled = count === 0;
    };

    const buildSimTranscriptText = () => {
        const container = simMsgsInner || simMsgs;
        if (!container) return '';
        const nodes = Array.from(container.querySelectorAll('.ov-msg'));
        if (nodes.length === 0) return '';

        const header = (simCopyBtn && simCopyBtn.getAttribute('data-sim-header')) || '[SIM] Simulator Chat';
        const blocks = [header];

        nodes.forEach((node) => {
            const speaker = (node.querySelector('.ov-msg-sender')?.textContent || 'Laleen EA').trim();
            const ts = (node.querySelector('.ov-msg-meta')?.textContent || '').trim();
            const body = (node.querySelector('.ov-bubble')?.textContent || '').trim();
            const heading = ts ? `${speaker} (${ts}):` : `${speaker}:`;
            blocks.push(`${heading}\n${body}`);
        });

        return blocks.join('\n\n');
    };

    const fallbackCopyText = (text) => {
        const ta = document.createElement('textarea');
        ta.value = text;
        ta.setAttribute('readonly', '');
        ta.style.position = 'fixed';
        ta.style.top = '-9999px';
        ta.style.left = '-9999px';
        document.body.appendChild(ta);
        ta.select();
        let ok = false;
        try {
            ok = document.execCommand('copy');
        } catch (err) {
            ok = false;
        }
        document.body.removeChild(ta);
        return ok;
    };

    if (simCopyBtn) {
        let copyTimer = null;
        const defaultCopyHtml = '<i class="bx bx-copy"></i><span>Copy Chat</span>';
        const copiedHtml = '<span>Copied! \u2713</span>';

        syncSimCopyState();

        simCopyBtn.addEventListener('click', async () => {
            const transcript = buildSimTranscriptText();
            if (!transcript) return;

            let copied = false;
            if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
                try {
                    await navigator.clipboard.writeText(transcript);
                    copied = true;
                } catch (err) {
                    copied = fallbackCopyText(transcript);
                }
            } else {
                copied = fallbackCopyText(transcript);
            }

            if (copied) {
                simCopyBtn.classList.add('is-copied');
                simCopyBtn.innerHTML = copiedHtml;
                if (copyTimer) window.clearTimeout(copyTimer);
                copyTimer = window.setTimeout(() => {
                    simCopyBtn.classList.remove('is-copied');
                    simCopyBtn.innerHTML = defaultCopyHtml;
                }, 2000);
            }
        });
    }

    if (simForm && simInput && simBtn && simMsgs) {
        const appendSimMsg = (senderType, senderLabel, body, timeAst) => {
            const wrap = document.createElement('div');
            wrap.className = 'ov-msg ' + (senderType === 'staff' ? 'is-staff' : (senderType === 'owner' ? 'is-owner' : 'is-ea'));
            const sender = document.createElement('div');
            sender.className = 'ov-msg-sender';
            sender.textContent = senderLabel || 'Laleen EA';
            const bubble = document.createElement('div');
            bubble.className = 'ov-bubble';
            bubble.textContent = body || '';
            const meta = document.createElement('div');
            meta.className = 'ov-msg-meta ea-num';
            meta.textContent = timeAst || '';
            wrap.appendChild(sender);
            wrap.appendChild(bubble);
            wrap.appendChild(meta);
            (simMsgsInner || simMsgs).appendChild(wrap);
            scrollChatToBottom(simMsgs);
            syncSimCopyState();
        };

        simForm.addEventListener('submit', async function (e) {
            e.preventDefault();
            const text = (simInput.value || '').trim();
            if (!text) return;

            simBtn.disabled = true;
            simInput.disabled = true;

            try {
                const resp = await fetch(simForm.action, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': simForm.querySelector('input[name="_token"]').value
                    },
                    body: JSON.stringify({
                        body: text,
                        send_real_telegram: Boolean(realTgBox && realTgBox.checked)
                    })
                });

                if (!resp.ok) {
                    simForm.submit();
                    return;
                }

                const data = await resp.json();
                if (data.staff_message) {
                    appendSimMsg('staff', data.staff_message.sender_label, data.staff_message.body, data.staff_message.time_ast);
                }
                if (data.ea_message) {
                    appendSimMsg('ea', 'Laleen EA', data.ea_message.body, data.ea_message.time_ast);
                }

                simInput.value = '';
            } catch (err) {
                simForm.submit();
                return;
            } finally {
                simBtn.disabled = false;
                simInput.disabled = false;
                simInput.focus();
            }
        });

        simInput.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && !e.shiftKey) {
                e.preventDefault();
                simForm.requestSubmit();
            }
        });
    }
})();
</script>
