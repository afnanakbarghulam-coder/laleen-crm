@php
    $org = $orgChartData ?? [];
    $leaders = $org['leadership'] ?? [];
    $eaNode = $org['ea_node'] ?? null;
    $departments = $org['departments'] ?? [];
@endphp

<style>
    .oc-canvas {
        background: #111111;
        border: 1px solid rgba(221, 162, 158, 0.14);
        border-radius: 16px;
        padding: 28px 22px 32px;
        color: #f8efe6;
    }
    .oc-head {
        display: flex;
        align-items: flex-end;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 12px;
        padding-bottom: 18px;
        margin-bottom: 24px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
    }
    .oc-title {
        font-family: 'Playfair Display', serif;
        font-size: 1.28rem;
        font-weight: 700;
        color: #f8efe6;
        margin: 0 0 3px;
    }
    .oc-sub {
        font-size: 0.78rem;
        color: #9e8c85;
        margin: 0;
    }
    .oc-tier-label {
        font-size: 0.67rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.1em;
        color: #DDA29E;
        text-align: center;
        margin-bottom: 10px;
    }

    /* Tier 1: Executive Leadership (Centered Co-Owners) */
    .oc-exec-row {
        display: flex;
        align-items: center;
        justify-content: center;
        flex-wrap: wrap;
        gap: 14px;
        position: relative;
    }
    .oc-exec-pair {
        display: flex;
        align-items: stretch;
        justify-content: center;
        flex-wrap: wrap;
        gap: 14px;
    }
    /* Tier 2: Operations Bridge (Laleen EA centered on its own row) */
    .oc-ea-row {
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
    }
    .oc-trunk {
        width: 1px;
        height: 24px;
        margin: 0 auto;
        background: linear-gradient(180deg, rgba(221, 162, 158, 0.58), rgba(221, 162, 158, 0.24));
    }
    .oc-trunk.is-bridge {
        height: 22px;
        background: linear-gradient(180deg, rgba(212, 163, 115, 0.58), rgba(221, 162, 158, 0.30));
    }
    .oc-branch-bar {
        height: 1px;
        width: 84%;
        margin: 0 auto 20px;
        background: linear-gradient(90deg, transparent 0%, rgba(221, 162, 158, 0.34) 10%, rgba(221, 162, 158, 0.34) 90%, transparent 100%);
    }

    /* Staff Node Cards */
    .oc-node {
        display: flex;
        align-items: center;
        gap: 11px;
        padding: 12px 15px;
        border-radius: 13px;
        background: #1b1615;
        border: 1px solid rgba(255, 255, 255, 0.07);
        color: #f8efe6;
        text-decoration: none;
        min-width: 210px;
        transition: border-color 0.15s ease, transform 0.15s ease, background 0.15s ease;
    }
    a.oc-node:hover {
        border-color: rgba(221, 162, 158, 0.55);
        background: #231b19;
        transform: translateY(-1px);
        color: #ffffff;
    }
    .oc-node.is-exec {
        border-color: rgba(221, 162, 158, 0.32);
        background: linear-gradient(180deg, rgba(41, 28, 30, 0.94) 0%, rgba(25, 18, 19, 0.98) 100%);
    }
    .oc-node.is-ea {
        border-style: dashed;
        border-color: rgba(212, 163, 115, 0.45);
        background: rgba(212, 163, 115, 0.06);
    }
    .oc-node.is-report {
        min-width: 0;
        width: 100%;
        padding: 9px 12px;
        border-radius: 10px;
        background: rgba(255, 255, 255, 0.025);
        border-color: rgba(255, 255, 255, 0.06);
    }
    .oc-avatar {
        width: 36px;
        height: 36px;
        border-radius: 10px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 0.78rem;
        font-weight: 700;
        background: rgba(221, 162, 158, 0.15);
        color: #DDA29E;
        flex-shrink: 0;
    }
    .oc-node.is-ea .oc-avatar {
        background: rgba(212, 163, 115, 0.18);
        color: #e2bc8e;
    }
    .oc-node.is-report .oc-avatar {
        width: 30px;
        height: 30px;
        border-radius: 8px;
        font-size: 0.7rem;
    }
    .oc-name {
        font-size: 0.85rem;
        font-weight: 700;
        color: #f8efe6;
        line-height: 1.25;
    }
    .oc-node.is-report .oc-name {
        font-size: 0.8rem;
        font-weight: 600;
    }
    .oc-role {
        font-size: 0.71rem;
        color: #a8958e;
        line-height: 1.3;
    }
    .oc-ea-dot {
        margin-left: auto;
        padding: 2px 7px;
        border-radius: 999px;
        font-size: 0.65rem;
        font-weight: 700;
        background: rgba(244, 63, 94, 0.20);
        color: #fda4af;
        white-space: nowrap;
    }

    /* 6-Department Responsive Grid */
    .oc-dept-grid {
        display: grid;
        grid-template-columns: repeat(6, minmax(0, 1fr));
        gap: 12px;
        align-items: start;
    }
    .oc-dept-col {
        background: rgba(27, 22, 21, 0.55);
        border: 1px solid rgba(255, 255, 255, 0.06);
        border-top: 2px solid rgba(221, 162, 158, 0.36);
        border-radius: 14px;
        padding: 14px 12px;
        display: flex;
        flex-direction: column;
        gap: 10px;
    }
    .oc-dept-title {
        font-size: 0.7rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.08em;
        color: #DDA29E;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 6px;
    }
    .oc-dept-count {
        font-size: 0.67rem;
        color: #9e8c85;
        font-weight: 600;
    }
    .oc-reports-wrap {
        padding-left: 10px;
        margin-left: 8px;
        border-left: 1px solid rgba(221, 162, 158, 0.22);
        display: flex;
        flex-direction: column;
        gap: 6px;
    }
    .oc-reports-label {
        font-size: 0.66rem;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.07em;
        color: #8c7a74;
        margin-bottom: 2px;
    }
    .oc-empty-slot {
        font-size: 0.74rem;
        color: #8c7a74;
        padding: 8px 10px;
        border-radius: 9px;
        background: rgba(255, 255, 255, 0.02);
    }

    @media (max-width: 1440px) {
        .oc-dept-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
    }
    @media (max-width: 900px) {
        .oc-dept-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    }
    @media (max-width: 640px) {
        .oc-dept-grid { grid-template-columns: 1fr; }
        .oc-branch-bar { display: none; }
        .oc-node { width: 100%; }
    }
</style>

<div class="oc-canvas" id="orgChartCanvas">
    <div class="oc-head">
        <div>
            <h2 class="oc-title">Organization Chart</h2>
            <p class="oc-sub">Live active reporting structure across Laleen Beauty Salon &amp; remote operations. Click any team member to open their Staff Profile, Performance, and EA Inbox.</p>
        </div>
        <span style="font-size: 0.74rem; color: #DDA29E; padding: 4px 12px; border-radius: 999px; background: rgba(221, 162, 158, 0.10); border: 1px solid rgba(221, 162, 158, 0.24);">
            {{ (int) ($org['active_count'] ?? 0) }} Active Team Members
        </span>
    </div>

    {{-- Tier 1 (Top): Executive Leadership — Co-Owners centered side-by-side --}}
    <div data-org-tier="executive">
        <div class="oc-tier-label">Executive Leadership</div>
        <div class="oc-exec-row">
            <div class="oc-exec-pair">
                @foreach ($leaders as $leader)
                    @if (!empty($leader['profile_url']))
                        <a href="{{ $leader['profile_url'] }}" class="oc-node is-exec">
                            <div class="oc-avatar">{{ $leader['initials'] }}</div>
                            <div class="min-w-0">
                                <div class="oc-name">{{ $leader['name'] }}</div>
                                <div class="oc-role">{{ $leader['role_label'] }}</div>
                            </div>
                        </a>
                    @else
                        <div class="oc-node is-exec">
                            <div class="oc-avatar">{{ $leader['initials'] }}</div>
                            <div class="min-w-0">
                                <div class="oc-name">{{ $leader['name'] }}</div>
                                <div class="oc-role">{{ $leader['role_label'] }}</div>
                            </div>
                        </div>
                    @endif
                @endforeach
            </div>
        </div>
    </div>

    {{-- Vertical line from Tier 1 -> Tier 2 --}}
    <div class="oc-trunk" aria-hidden="true"></div>

    {{-- Tier 2 (Middle): Operations Bridge — Laleen EA centered directly beneath Co-Owners --}}
    @if ($eaNode)
        <div class="oc-ea-row" data-org-tier="operations-bridge">
            <a href="{{ $eaNode['profile_url'] }}" class="oc-node is-ea">
                <div class="oc-avatar"><i class="bx bx-radar fs-5"></i></div>
                <div class="min-w-0">
                    <div class="oc-name">{{ $eaNode['name'] }}</div>
                    <div class="oc-role">{{ $eaNode['role_label'] }}</div>
                </div>
            </a>
        </div>
        {{-- Vertical line from Laleen EA -> Tier 3 Departments --}}
        <div class="oc-trunk is-bridge" aria-hidden="true"></div>
    @endif

    <div class="oc-branch-bar" aria-hidden="true"></div>

    {{-- Tier 3 (Bottom): 6 Functional & Branch Pillars --}}
    <div class="oc-dept-grid" data-org-tier="departments">
        @foreach ($departments as $dept)
            <div class="oc-dept-col" data-org-dept="{{ $dept['key'] ?? '' }}">
                <div class="oc-dept-title">
                    <span>{{ $dept['title'] }}</span>
                    @if (!empty($dept['headcount']))
                        <span class="oc-dept-count">{{ $dept['headcount'] }}</span>
                    @endif
                </div>

                {{-- Department Lead / Branch Manager --}}
                @if (!empty($dept['lead']))
                    @php $lead = $dept['lead']; @endphp
                    @if (!empty($lead['profile_url']))
                        <a href="{{ $lead['profile_url'] }}" class="oc-node" style="min-width: 0; width: 100%;" title="{{ $lead['name'] }}">
                            <div class="oc-avatar">{{ $lead['initials'] }}</div>
                            <div class="min-w-0">
                                <div class="oc-name text-truncate">{{ $lead['name'] }}</div>
                                <div class="oc-role text-truncate">{{ $lead['role_label'] }}</div>
                            </div>
                            @if (($lead['ea_unread'] ?? 0) > 0)
                                <span class="oc-ea-dot" title="Active EA Inbox items">{{ $lead['ea_unread'] }}</span>
                            @endif
                        </a>
                    @else
                        <div class="oc-node" style="min-width: 0; width: 100%;" title="{{ $lead['name'] }}">
                            <div class="oc-avatar">{{ $lead['initials'] }}</div>
                            <div class="min-w-0">
                                <div class="oc-name text-truncate">{{ $lead['name'] }}</div>
                                <div class="oc-role text-truncate">{{ $lead['role_label'] }}</div>
                            </div>
                        </div>
                    @endif
                @else
                    <div class="oc-empty-slot">No active lead assigned</div>
                @endif

                {{-- Direct Reports --}}
                @if (!empty($dept['reports_label']))
                    <div class="oc-reports-wrap">
                        <div class="oc-reports-label">{{ $dept['reports_label'] }}</div>
                        @forelse (($dept['reports'] ?? []) as $rep)
                            @if (!empty($rep['profile_url']))
                                <a href="{{ $rep['profile_url'] }}" class="oc-node is-report">
                                    <div class="oc-avatar">{{ $rep['initials'] }}</div>
                                    <div class="min-w-0">
                                        <div class="oc-name text-truncate">{{ $rep['name'] }}</div>
                                        <div class="oc-role text-truncate">{{ $rep['role_label'] }}</div>
                                    </div>
                                    @if (($rep['ea_unread'] ?? 0) > 0)
                                        <span class="oc-ea-dot" title="Active EA Inbox items">{{ $rep['ea_unread'] }}</span>
                                    @endif
                                </a>
                            @else
                                <div class="oc-node is-report">
                                    <div class="oc-avatar">{{ $rep['initials'] }}</div>
                                    <div class="min-w-0">
                                        <div class="oc-name text-truncate">{{ $rep['name'] }}</div>
                                        <div class="oc-role text-truncate">{{ $rep['role_label'] }}</div>
                                    </div>
                                </div>
                            @endif
                        @empty
                            <div class="oc-empty-slot">No active team members</div>
                        @endforelse
                    </div>
                @endif
            </div>
        @endforeach
    </div>
</div>
