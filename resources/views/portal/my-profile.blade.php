@php
    $isAdminPreview = (bool) ($isAdminPreview ?? false);
    $isLeaveEligible = (bool) ($isLeaveEligible ?? false);
    $isSkillsEligible = (bool) ($isSkillsEligible ?? false);
    $layoutView = (!$isAdminPreview && ($isSalonStaff ?? false)) ? 'layouts.portal' : 'layouts.app';
    $makeTabUrl = $portalTabRoute ?? fn (string $tab, array $extra = []) => route('portal.profile', array_merge(['tab' => $tab], $extra));

    $dedMonthTotal = (float) ($deductionsPayload['month_total'] ?? 0);
    $dedDecimals = abs($dedMonthTotal - round($dedMonthTotal)) < 0.005 ? 0 : 2;
    $dedFormattedSummary = $dedMonthTotal > 0
        ? ('-' . number_format($dedMonthTotal, $dedDecimals) . ' QAR')
        : '0 QAR';
    $dedItemsCount = count($deductionsPayload['items'] ?? []);
@endphp

@extends($layoutView)

@section('title', $isAdminPreview ? ("Admin Preview — {$profile['name']}'s Portal Profile") : 'My Profile — Laleen Staff Portal')

@section('content')
@include('kpi.partials.scorecard-styles')
<style>
    .mp-wrap {
        max-width: 1080px;
        margin: 0 auto;
        font-family: 'Poppins', -apple-system, BlinkMacSystemFont, sans-serif;
    }

    .mp-num {
        font-family: 'Poppins', -apple-system, BlinkMacSystemFont, sans-serif;
        font-variant-numeric: tabular-nums;
    }

    .mp-card {
        background: linear-gradient(180deg, rgba(33, 21, 26, 0.94) 0%, rgba(21, 14, 18, 0.98) 100%);
        border: 1px solid rgba(255, 255, 255, 0.07);
        border-radius: 16px;
        padding: 20px 22px;
        color: #f8efe6;
        position: relative;
    }

    /* Compact Single-Row Profile Header */
    .mp-header-bar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 14px;
        padding: 15px 20px;
        margin-bottom: 16px;
    }

    .mp-header-left {
        display: flex;
        align-items: center;
        gap: 14px;
        min-width: 0;
        flex: 1 1 320px;
    }

    .mp-name {
        font-family: 'Playfair Display', serif;
        font-size: 20px;
        font-weight: 700;
        color: #f8efe6;
        line-height: 1.2;
        margin: 0;
    }

    .mp-meta-line {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 6px 8px;
        margin-top: 5px;
        font-size: 12.5px;
        color: #b8a29a;
    }

    .mp-meta-sep {
        color: rgba(255, 255, 255, 0.22);
        user-select: none;
    }

    .mp-meta-text {
        color: #cbb8b0;
        font-weight: 500;
    }

    .mp-meta-email {
        color: #9e8780;
        word-break: break-all;
    }

    .mp-pill {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 2.5px 9px;
        border-radius: 999px;
        font-size: 11px;
        font-weight: 600;
        white-space: nowrap;
        line-height: 1.4;
    }

    .mp-pill-role {
        background: rgba(212, 163, 115, 0.14);
        color: #f3d9a4;
        border: 1px solid rgba(212, 163, 115, 0.30);
    }

    .mp-pill-emerald {
        background: rgba(52, 211, 153, 0.12);
        color: #6ee7b7;
        border: 1px solid rgba(52, 211, 153, 0.28);
    }

    .mp-pill-amber {
        background: rgba(245, 158, 11, 0.14);
        color: #fbbf24;
        border: 1px solid rgba(245, 158, 11, 0.30);
    }

    .mp-pill-danger {
        background: rgba(251, 113, 133, 0.14);
        color: #fda4af;
        border: 1px solid rgba(251, 113, 133, 0.30);
    }

    .mp-pill-muted {
        background: rgba(255, 255, 255, 0.045);
        color: #cbb8b0;
        border: 1px solid rgba(255, 255, 255, 0.08);
    }

    /* Tabs */
    .mp-tabs {
        display: flex;
        align-items: center;
        gap: 8px;
        overflow-x: auto;
        padding-bottom: 4px;
        margin-bottom: 20px;
        -webkit-overflow-scrolling: touch;
    }

    .mp-tab-link {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 7px 15px;
        border-radius: 999px;
        font-size: 12.5px;
        font-weight: 600;
        text-decoration: none;
        white-space: nowrap;
        border: 1px solid rgba(255, 255, 255, 0.08);
        background: rgba(29, 18, 22, 0.7);
        color: #b8a29a;
        transition: all 0.15s ease;
    }

    .mp-tab-link:hover {
        color: #f8efe6;
        border-color: rgba(229, 184, 168, 0.32);
    }

    .mp-tab-link.is-active {
        background: linear-gradient(135deg, #d98f83, #c19a8c);
        color: #1c110f;
        border-color: transparent;
    }

    /* Row 1: 4-Column Summary Strip (Uniform height, sans-serif tabular-nums) */
    .mp-stat-card {
        background: linear-gradient(180deg, rgba(33, 21, 26, 0.94) 0%, rgba(21, 14, 18, 0.98) 100%);
        border: 1px solid rgba(255, 255, 255, 0.07);
        border-radius: 16px;
        padding: 18px 18px 16px;
        display: flex;
        flex-direction: column;
        justify-content: space-between;
        min-height: 132px;
        height: 100%;
    }

    .mp-stat-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        margin-bottom: 12px;
    }

    .mp-stat-label-wrap {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        min-width: 0;
    }

    .mp-stat-icon {
        width: 28px;
        height: 28px;
        border-radius: 8px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        background: rgba(229, 184, 168, 0.10);
        border: 1px solid rgba(229, 184, 168, 0.18);
        color: #e5b8a8;
        font-size: 14px;
        flex-shrink: 0;
    }

    .mp-stat-label {
        font-size: 11.5px;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.05em;
        color: #a8938b;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }

    .mp-stat-value {
        font-family: 'Poppins', sans-serif;
        font-variant-numeric: tabular-nums;
        font-size: 23px;
        font-weight: 700;
        letter-spacing: -0.02em;
        color: #f8efe6;
        line-height: 1.15;
        margin-bottom: 6px;
    }

    .mp-stat-sub {
        font-size: 12px;
        color: #9e8780;
        line-height: 1.35;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }

    .mp-eye-btn {
        width: 28px;
        height: 28px;
        border-radius: 8px;
        border: 1px solid rgba(255, 255, 255, 0.09);
        background: rgba(255, 255, 255, 0.03);
        color: #cbb8b0;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        padding: 0;
        flex-shrink: 0;
        transition: all 0.15s ease;
    }

    .mp-eye-btn:hover {
        background: rgba(229, 184, 168, 0.12);
        border-color: rgba(229, 184, 168, 0.35);
        color: #f8efe6;
    }

    /* Section Header & Clean Hairline Blocks */
    .mp-section-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 10px;
        padding-bottom: 12px;
        margin-bottom: 16px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
    }

    .mp-section-title {
        display: inline-flex;
        align-items: center;
        gap: 9px;
        font-size: 14.5px;
        font-weight: 600;
        color: #f8efe6;
        margin: 0;
    }

    .mp-icon-badge {
        width: 28px;
        height: 28px;
        border-radius: 8px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        background: rgba(229, 184, 168, 0.10);
        border: 1px solid rgba(229, 184, 168, 0.18);
        color: #e5b8a8;
        font-size: 15px;
        flex-shrink: 0;
    }

    .mp-sub-heading {
        font-size: 11px;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.06em;
        color: #9e8780;
        margin-bottom: 8px;
    }

    .mp-zone {
        padding-top: 14px;
        margin-top: 14px;
        border-top: 1px solid rgba(255, 255, 255, 0.06);
    }

    .mp-skill-grid {
        display: flex;
        flex-wrap: wrap;
        gap: 7px;
    }

    .mp-skill-chip {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 4px 11px;
        border-radius: 999px;
        font-size: 12px;
        font-weight: 500;
        background: rgba(229, 184, 168, 0.07);
        border: 1px solid rgba(229, 184, 168, 0.16);
        color: #f8efe6;
    }

    .mp-skill-meta { font-size: 11px; color: #a8938b; }

    .mp-list-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 8px 12px;
        padding: 9px 0;
        border-bottom: 1px solid rgba(255, 255, 255, 0.05);
        font-size: 12.5px;
    }
    .mp-list-row:first-child { padding-top: 2px; }
    .mp-list-row:last-child { border-bottom: none; padding-bottom: 0; }

    /* Clean 7-Day Weekly Shift Schedule Rows (Saturday -> Friday) */
    .mp-sched-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        padding: 9px 10px;
        margin: 0 -10px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.05);
        font-size: 13px;
        border-radius: 10px;
    }
    .mp-sched-row:last-child { border-bottom: none; }
    .mp-sched-row.is-today {
        background: rgba(217, 143, 131, 0.10);
        border: 1px solid rgba(217, 143, 131, 0.24);
        margin-top: 2px;
        margin-bottom: 2px;
    }

    /* Tables */
    .mp-table {
        width: 100%;
        color: #f8efe6;
        margin-bottom: 0;
    }
    .mp-table thead th {
        font-size: 11px;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.06em;
        color: #9e8780;
        border-bottom: 1px solid rgba(255, 255, 255, 0.07);
        padding: 8px 10px;
    }
    .mp-table tbody td {
        font-size: 13px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.05);
        padding: 10px;
        vertical-align: middle;
    }
    .mp-table tbody tr:last-child td { border-bottom: none; }

    /* Buttons & Modals */
    .mp-btn-ghost {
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
        cursor: pointer;
        text-decoration: none;
        transition: all 0.15s ease;
        white-space: nowrap;
    }

    .mp-btn-ghost:hover {
        background: rgba(229, 184, 168, 0.12);
        border-color: rgba(229, 184, 168, 0.42);
        color: #fff;
    }

    .mp-btn-rosegold {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 7px 16px;
        border-radius: 999px;
        border: none;
        background: linear-gradient(135deg, #d98f83, #c19a8c);
        color: #1c110f;
        font-size: 12.5px;
        font-weight: 700;
        cursor: pointer;
        text-decoration: none;
        white-space: nowrap;
    }

    .mp-btn-disabled-pill {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 6px 14px;
        border-radius: 999px;
        border: 1px solid rgba(255, 255, 255, 0.10);
        background: rgba(255, 255, 255, 0.035);
        color: #9e8780;
        font-size: 12px;
        font-weight: 600;
        cursor: not-allowed;
        opacity: 0.78;
        white-space: nowrap;
    }

    .mp-policy-notice {
        display: flex;
        align-items: flex-start;
        gap: 10px;
        padding: 11px 14px;
        border-radius: 12px;
        background: rgba(245, 158, 11, 0.08);
        border: 1px solid rgba(245, 158, 11, 0.24);
        color: #f4d9ab;
        font-size: 12.5px;
        line-height: 1.5;
    }

    .mp-policy-notice i {
        color: #fbbf24;
        font-size: 16px;
        margin-top: 2px;
        flex-shrink: 0;
    }

    .mp-skill-cat-block {
        padding-top: 16px;
        margin-top: 16px;
        border-top: 1px solid rgba(255, 255, 255, 0.06);
    }

    .mp-skill-cat-block:first-child {
        padding-top: 0;
        margin-top: 0;
        border-top: none;
    }

    .mp-modal .modal-content {
        background: #1b1315 !important;
        backdrop-filter: none !important;
        -webkit-backdrop-filter: none !important;
        border: 1px solid rgba(229, 184, 168, 0.22) !important;
        border-radius: 16px !important;
        box-shadow: 0 24px 60px rgba(0, 0, 0, 0.72) !important;
        color: #f8efe6;
    }

    .mp-modal .modal-header {
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        align-items: flex-start;
    }
    .mp-modal .modal-header .btn-close {
        position: static !important;
        transform: none !important;
        margin: 2px 0 0 auto !important;
        background-color: transparent !important;
        box-shadow: none !important;
    }
    .mp-modal .modal-footer { border-top: 1px solid rgba(255, 255, 255, 0.06); }
    .mp-modal .form-label { font-size: 12px; font-weight: 600; color: #d6c3bc; }
    .mp-modal .form-control,
    .mp-modal .form-select {
        background: #130d0f !important;
        background-color: #130d0f !important;
        border: 1px solid rgba(229, 184, 168, 0.22) !important;
        color: #f8efe6 !important;
        border-radius: 10px;
        color-scheme: dark;
    }
    .mp-modal .form-select {
        -webkit-appearance: none !important;
        -moz-appearance: none !important;
        appearance: none !important;
        background-image: url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'%3e%3cpath fill='none' stroke='%23e5b8a8' stroke-linecap='round' stroke-linejoin='round' stroke-width='2' d='m2 5 6 6 6-6'/%3e%3c/svg%3e") !important;
        background-repeat: no-repeat !important;
        background-position: right 0.85rem center !important;
        background-size: 12px 10px !important;
        padding-right: 2.25rem !important;
    }
    .mp-modal .form-select option {
        background: #130d0f;
        color: #f8efe6;
    }
    .mp-modal .form-control:focus,
    .mp-modal .form-select:focus {
        border-color: #d98f83 !important;
        box-shadow: 0 0 0 2px rgba(217, 143, 131, 0.18) !important;
    }
</style>

<div class="mp-wrap">
    @if ($isAdminPreview)
        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3 px-3 py-2"
             style="border-radius:14px; background:rgba(212,163,115,0.11); border:1px solid rgba(212,163,115,0.32);">
            <div class="d-flex align-items-center gap-2" style="font-size:12.5px; color:#f3d9a4; font-weight:600;">
                <i class="bx bx-show fs-5"></i>
                <span>Admin Preview &mdash; Viewing {{ $profile['name'] }}'s Portal Profile</span>
            </div>
            <a href="{{ route('users.index') }}" class="mp-btn-ghost py-1 px-3">
                <i class="bx bx-arrow-back"></i>
                <span>Back to Roles &amp; Access</span>
            </a>
        </div>
    @endif

    {{-- Compressed Single-Row Luxury Dark Profile Header --}}
    <div class="mp-card mp-header-bar">
        <div class="mp-header-left">
            @include('partials.avatar', [
                'src' => $profile['avatar_raw'] ?? null,
                'name' => $profile['name'],
                'size' => 50,
            ])
            <div class="min-w-0">
                <h1 class="mp-name text-truncate">{{ $profile['name'] }}</h1>
                <div class="mp-meta-line">
                    <span class="mp-pill mp-pill-role">{{ $profile['role_badge'] }}</span>
                    <span class="mp-meta-sep" aria-hidden="true">&middot;</span>
                    <span class="mp-meta-text">{{ $branchInfo['label'] }}</span>
                    <span class="mp-meta-sep" aria-hidden="true">&middot;</span>
                    <span class="mp-pill mp-pill-{{ $profile['status_tone'] }}">{{ $profile['status_label'] }}</span>
                    @if ($profile['employment_type'])
                        <span class="mp-meta-sep" aria-hidden="true">&middot;</span>
                        <span class="mp-meta-text">{{ $profile['employment_type'] }}</span>
                    @endif
                    @if ($profile['email'])
                        <span class="mp-meta-sep" aria-hidden="true">&middot;</span>
                        <span class="mp-meta-email">{{ $profile['email'] }}</span>
                    @endif
                </div>
            </div>
        </div>

        @if (!$isAdminPreview)
            <div class="d-flex align-items-center flex-wrap gap-2">
                @if (!empty($portalRoleManuals))
                    <button type="button" class="mp-btn-ghost"
                            data-open-manuals-drawer="{{ $portalDefaultManualRole ?? 'salon_staff' }}"
                            style="border-color: rgba(217, 143, 131, 0.38); color: #f3d9d2;"
                            title="Open Role Manuals">
                        <i class="bx bx-help-circle"></i>
                        <span>Role Manuals</span>
                    </button>
                @endif
                @if (auth()->user()?->canViewMonthlyOffers())
                    <a href="{{ route('offers.index') }}" class="mp-btn-ghost"
                       style="border-color: rgba(212, 163, 115, 0.34); color: #f3d9a4;">
                        <i class="bx bx-purchase-tag-alt"></i>
                        <span>Monthly Offers</span>
                    </a>
                @endif
                <button type="button" class="mp-btn-ghost" data-bs-toggle="modal" data-bs-target="#portalChangePasswordModal">
                    <i class="bx bx-lock-alt"></i>
                    <span>Change Password</span>
                </button>
            </div>
        @endif
    </div>

    {{-- Navigation Tabs: Overview | Performance | Skills (salon roles) | Contracts | Documents | Leaves (salon roles) --}}
    <nav class="mp-tabs" role="tablist" aria-label="My Profile Sections">
        <a href="{{ $makeTabUrl('overview') }}"
           class="mp-tab-link {{ $activeTab === 'overview' ? 'is-active' : '' }}" role="tab">
            <i class="bx bx-user"></i>
            <span>Overview</span>
        </a>
        <a href="{{ $makeTabUrl('performance') }}"
           class="mp-tab-link {{ $activeTab === 'performance' ? 'is-active' : '' }}" role="tab">
            <i class="bx bx-bar-chart-alt-2"></i>
            <span>Performance</span>
        </a>
        <a href="{{ $makeTabUrl('ea_inbox') }}"
           class="mp-tab-link {{ $activeTab === 'ea_inbox' ? 'is-active' : '' }}" role="tab">
            <i class="bx bx-shield-quarter"></i>
            <span>EA Inbox</span>
            @if (($eaInboxUnreadCount ?? 0) > 0)
                <span class="badge rounded-pill mp-num" style="background: rgba(244, 63, 94, 0.24); color: {{ $activeTab === 'ea_inbox' ? '#1c110f' : '#fda4af' }}; font-size: 10.5px;">{{ (int) $eaInboxUnreadCount }}</span>
            @endif
        </a>
        @if ($isSkillsEligible)
            <a href="{{ $makeTabUrl('skills') }}"
               class="mp-tab-link {{ $activeTab === 'skills' ? 'is-active' : '' }}" role="tab">
                <i class="bx bx-spa"></i>
                <span>Skills</span>
                @if (!empty($skillsPayload['total_count']))
                    <span class="badge rounded-pill mp-num" style="background:rgba(0,0,0,0.22); color:inherit; font-size:10.5px;">{{ $skillsPayload['total_count'] }}</span>
                @endif
            </a>
        @endif
        <a href="{{ $makeTabUrl('contracts') }}"
           class="mp-tab-link {{ $activeTab === 'contracts' ? 'is-active' : '' }}" role="tab">
            <i class="bx bx-file"></i>
            <span>Contracts</span>
        </a>
        <a href="{{ $makeTabUrl('documents') }}"
           class="mp-tab-link {{ $activeTab === 'documents' ? 'is-active' : '' }}" role="tab">
            <i class="bx bx-folder"></i>
            <span>Documents</span>
            @if (!empty($documentsPayload))
                <span class="badge rounded-pill mp-num" style="background:rgba(0,0,0,0.22); color:inherit; font-size:10.5px;">{{ count($documentsPayload) }}</span>
            @endif
        </a>
        @if ($isLeaveEligible)
            <a href="{{ $makeTabUrl('leaves') }}"
               class="mp-tab-link {{ $activeTab === 'leaves' ? 'is-active' : '' }}" role="tab">
                <i class="bx bx-calendar-event"></i>
                <span>Leaves</span>
            </a>
        @endif
    </nav>

    {{-- ===================================================================== --}}
    {{-- TAB 1: OVERVIEW (BALANCED 4-COL SUMMARY STRIP + 6/6 DETAILS GRID)     --}}
    {{-- ===================================================================== --}}
    @if ($activeTab === 'overview')
        {{-- Row 1: 4-Column Uniform Summary Strip --}}
        <div class="row g-3 mb-3">
            {{-- 1. Work / Branch Location --}}
            <div class="col-6 col-lg-3">
                <div class="mp-stat-card">
                    <div class="mp-stat-head">
                        <div class="mp-stat-label-wrap">
                            <span class="mp-stat-icon"><i class="bx bx-map-pin"></i></span>
                            <span class="mp-stat-label">{{ $branchInfo['is_remote'] ? 'Work Location' : 'Branch Location' }}</span>
                        </div>
                    </div>
                    <div>
                        <div class="mp-stat-value" style="font-size:21px;">{{ $branchInfo['label'] }}</div>
                        <div class="mp-stat-sub" title="{{ $branchInfo['compact_subtitle'] }}">{{ $branchInfo['compact_subtitle'] }}</div>
                    </div>
                </div>
            </div>

            {{-- 2. Monthly Salary (Own Base Salary + Show/Hide Eye Toggle) --}}
            <div class="col-6 col-lg-3">
                <div class="mp-stat-card">
                    <div class="mp-stat-head">
                        <div class="mp-stat-label-wrap">
                            <span class="mp-stat-icon"><i class="bx bx-wallet"></i></span>
                            <span class="mp-stat-label">Monthly Salary</span>
                        </div>
                        @if ($salaryPayload['has_salary'])
                            <button type="button"
                                    id="mpSalaryToggleBtn"
                                    class="mp-eye-btn"
                                    aria-label="Hide monthly salary"
                                    aria-pressed="false"
                                    title="Show / Hide salary">
                                <i class="bx bx-show" id="mpSalaryToggleIcon"></i>
                            </button>
                        @endif
                    </div>
                    <div>
                        <div class="mp-stat-value" style="{{ $salaryPayload['has_salary'] ? '' : 'color:#9e8780; font-size:20px;' }}">
                            <span id="mpSalaryValue"
                                  data-salary-real="{{ $salaryPayload['formatted'] }}"
                                  data-salary-masked="••••••">{{ $salaryPayload['formatted'] }}</span>
                        </div>
                        <div class="mp-stat-sub">{{ $salaryPayload['source_label'] }}</div>
                    </div>
                </div>
            </div>

            {{-- 3. Attendance (Absentees + MTD Late Check-Ins & Minutes) --}}
            @php
                $attMonthAbs = (int) ($absenteesPayload['month_count'] ?? 0);
                $attYtdAbs = (int) ($absenteesPayload['ytd_count'] ?? 0);
                $attLateCount = (int) ($absenteesPayload['month_late_count'] ?? 0);
                $attLateMins = (int) ($absenteesPayload['month_late_minutes'] ?? 0);
                $attLateFmt = (string) ($absenteesPayload['month_late_formatted'] ?? '0 min');
            @endphp
            <div class="col-6 col-lg-3">
                <div class="mp-stat-card">
                    <div class="mp-stat-head">
                        <div class="mp-stat-label-wrap">
                            <span class="mp-stat-icon"><i class="bx bx-time-five"></i></span>
                            <span class="mp-stat-label">Attendance</span>
                        </div>
                        <span class="small mp-num" style="color:#9e8780;">{{ $absenteesPayload['month_label'] }}</span>
                    </div>
                    <div>
                        <div class="mp-stat-value d-flex align-items-baseline gap-2" style="font-size:21px;">
                            <span style="color:{{ $attMonthAbs > 0 ? '#fda4af' : '#6ee7b7' }};">{{ $attMonthAbs }}</span>
                            <span style="font-size:12.5px; font-weight:500; color:#a8938b;">
                                Absentees &middot; YTD {{ $attYtdAbs }}
                            </span>
                        </div>
                        <div class="mp-stat-sub mp-num">
                            @if ($attLateCount > 0)
                                <span style="color:{{ $attLateMins >= 30 ? '#fda4af' : '#fbbf24' }}; font-weight:600;">
                                    {{ $attLateCount }} Late &middot; {{ $attLateFmt }}
                                </span>
                            @else
                                <span style="color:#6ee7b7; font-weight:600;">0 Late &middot; On time</span>
                            @endif
                        </div>
                    </div>
                </div>
            </div>

            {{-- 4. MTD Deductions --}}
            <div class="col-6 col-lg-3">
                <div class="mp-stat-card">
                    <div class="mp-stat-head">
                        <div class="mp-stat-label-wrap">
                            <span class="mp-stat-icon"><i class="bx bx-receipt"></i></span>
                            <span class="mp-stat-label">MTD Deductions</span>
                        </div>
                    </div>
                    <div>
                        <div class="mp-stat-value" style="color:{{ $dedMonthTotal > 0 ? '#fda4af' : '#f8efe6' }};">
                            {{ $dedFormattedSummary }}
                        </div>
                        <div class="mp-stat-sub">
                            {{ $deductionsPayload['month_label'] }} &middot; {{ $dedItemsCount > 0 ? ($dedItemsCount . ' recorded') : 'Clean record' }}
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Row 2: Balanced Equal 6 / 6 Details Grid --}}
        <div class="row g-3 align-items-stretch">
            {{-- Left Card (6 cols): Redesigned 7-Day Weekly Shift Schedule (Saturday – Friday) --}}
            <div class="col-12 col-lg-6">
                <div class="mp-card h-100">
                    <div class="mp-section-header">
                        <h2 class="mp-section-title">
                            <span class="mp-icon-badge"><i class="bx bx-calendar-week"></i></span>
                            <span>Weekly Shift Schedule</span>
                        </h2>
                        @if (($shiftSchedule['weekly_hours'] ?? 0) > 0)
                            <span class="mp-pill mp-pill-role mp-num">{{ $shiftSchedule['weekly_hours'] }}h / wk</span>
                        @else
                            <span class="small" style="color:#9e8780;">Qatar Time &middot; {{ $todayQatarLabel }}</span>
                        @endif
                    </div>

                    {{-- All 7 Days Individually: Saturday through Friday --}}
                    <div>
                        @foreach (($shiftSchedule['days'] ?? []) as $dayRow)
                            <div class="mp-sched-row {{ $dayRow['is_today'] ? 'is-today' : '' }}">
                                <div class="d-flex align-items-center gap-2">
                                    <span style="font-weight:{{ $dayRow['is_today'] ? '700' : '500' }}; color:{{ $dayRow['is_today'] ? '#f8efe6' : '#d6c3bc' }};">
                                        {{ $dayRow['day_name'] }}
                                    </span>
                                    @if ($dayRow['is_today'])
                                        <span class="mp-pill mp-pill-role" style="font-size:10px; padding:1.5px 7px;">Today</span>
                                    @endif
                                </div>
                                <div>
                                    @if ($dayRow['is_off'])
                                        <span class="mp-pill mp-pill-amber">Off Day</span>
                                    @elseif (!empty($dayRow['hours']))
                                        <span class="mp-num fw-medium" style="color:#f8efe6;">{{ $dayRow['hours'] }}</span>
                                    @else
                                        <span class="small" style="color:#8f7a73;">Not set</span>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    </div>

                    {{-- Upcoming Approved Leaves / Time Off Footer (Next 30 Days) --}}
                    <div class="mp-zone">
                        <div class="mp-sub-heading">Upcoming Approved Leaves / Time Off</div>
                        @if (!empty($offDaysPayload['scheduled_time_offs']))
                            @foreach ($offDaysPayload['scheduled_time_offs'] as $to)
                                <div class="mp-list-row">
                                    <div>
                                        <div class="fw-semibold mp-num" style="color:#f8efe6;">{{ $to['date_range'] }}</div>
                                        @if ($to['notes'])
                                            <div class="small" style="color:#9e8780;">{{ $to['notes'] }}</div>
                                        @endif
                                    </div>
                                    <div class="d-flex align-items-center gap-2">
                                        <span class="small mp-num" style="color:#9e8780;">{{ $to['days'] }} {{ $to['days'] === 1 ? 'day' : 'days' }}</span>
                                        <span class="mp-pill {{ $to['reason'] === 'sick' ? 'mp-pill-danger' : 'mp-pill-amber' }}">
                                            {{ $to['reason_label'] }}
                                        </span>
                                    </div>
                                </div>
                            @endforeach
                        @else
                            <div class="small" style="color:#8f7a73;">No upcoming approved leaves or time off in the next 30 days.</div>
                        @endif
                    </div>
                </div>
            </div>

            {{-- Right Card (6 cols): Recent Deductions & Penalties (Clean & Uniform Across All Roles) --}}
            <div class="col-12 col-lg-6">
                <div class="mp-card h-100">
                    <div class="mp-section-header">
                        <h2 class="mp-section-title">
                            <span class="mp-icon-badge"><i class="bx bx-receipt"></i></span>
                            <span>Recent Deductions &amp; Penalties</span>
                        </h2>
                        <span class="mp-pill mp-num {{ $dedMonthTotal > 0 ? 'mp-pill-danger' : 'mp-pill-emerald' }}">
                            {{ $deductionsPayload['month_label'] }}: {{ $dedFormattedSummary }}
                        </span>
                    </div>

                    @if (!empty($deductionsPayload['items']))
                        @foreach (array_slice($deductionsPayload['items'], 0, 8) as $ded)
                            <div class="mp-list-row">
                                <div class="min-w-0">
                                    <div class="fw-semibold" style="color:#f8efe6;">{{ $ded['reason'] }}</div>
                                    <div class="small mp-num" style="color:#9e8780;">
                                        {{ $ded['date_label'] }} &middot;
                                        <span style="color:{{ $ded['is_manual'] ? '#a8938b' : '#fbbf24' }};">{{ $ded['source'] }}</span>
                                    </div>
                                </div>
                                <span class="fw-bold text-nowrap mp-num" style="color:#fda4af;">
                                    -{{ number_format($ded['amount'], 2) }} QAR
                                </span>
                            </div>
                        @endforeach
                    @else
                        <div class="py-4 text-center">
                            <div class="small fw-semibold mb-1" style="color:#cbb8b0;">No deductions or penalties</div>
                            <div class="small" style="color:#8f7a73;">Your payroll record is clear with no deductions logged.</div>
                        </div>
                    @endif
                </div>
            </div>
        </div>

        {{-- Row 3: Recent Check-Ins & Attendance (Last 14 Days / Current Month) --}}
        <div class="mp-card mt-3">
            <div class="mp-section-header">
                <h2 class="mp-section-title">
                    <span class="mp-icon-badge"><i class="bx bx-check-shield"></i></span>
                    <span>Recent Check-Ins &amp; Attendance</span>
                </h2>
                <div class="d-flex align-items-center flex-wrap gap-2">
                    @if ($attLateCount > 0)
                        <span class="mp-pill mp-num {{ $attLateMins >= 30 ? 'mp-pill-danger' : 'mp-pill-amber' }}">
                            {{ $attLateCount }} Late &middot; {{ $attLateFmt }} ({{ $absenteesPayload['month_label'] }})
                        </span>
                    @else
                        <span class="mp-pill mp-pill-emerald mp-num">0 Late &middot; On time</span>
                    @endif
                </div>
            </div>

            @if (!empty($absenteesPayload['recent_checkins']))
                <div class="table-responsive">
                    <table class="mp-table">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Shift</th>
                                <th>Check-In</th>
                                <th class="text-end">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($absenteesPayload['recent_checkins'] as $ci)
                                <tr>
                                    <td>
                                        <div class="fw-semibold mp-num" style="color:#f8efe6;">{{ $ci['date_label'] }}</div>
                                        @if (!empty($ci['notes']))
                                            <div class="small" style="color:#9e8780;">{{ $ci['notes'] }}</div>
                                        @endif
                                    </td>
                                    <td class="text-nowrap mp-num" style="color:#cbb8b0;">{{ $ci['shift_label'] }}</td>
                                    <td class="text-nowrap mp-num">
                                        <span style="color:#f8efe6;">{{ $ci['checkin_label'] }}</span>
                                        @if (!empty($ci['checkout_label']))
                                            <span class="small ms-1" style="color:#9e8780;">&middot; Out {{ $ci['checkout_label'] }}</span>
                                        @endif
                                    </td>
                                    <td class="text-end text-nowrap">
                                        <span class="mp-pill mp-pill-{{ $ci['status_tone'] }} mp-num">{{ $ci['status_label'] }}</span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <div class="py-3 text-center small" style="color:#9e8780;">
                    No check-ins or attendance entries recorded in the last 14 days.
                </div>
            @endif
        </div>

    {{-- ===================================================================== --}}
    {{-- TAB 2: PERFORMANCE (1-TO-1 KPIs MODULE SCORECARD + ROLE DETAILS)      --}}
    {{-- ===================================================================== --}}
    @elseif ($activeTab === 'performance' && $performanceScorecard)
        <div class="d-flex flex-column gap-3">
            {{-- SALON STAFF: MTD Service Production right at the top of Performance --}}
            @if ($isSalonStaff && !empty($mtdProduction))
                @include('portal.partials.mtd-production-cards', [
                    'mtdProduction' => $mtdProduction,
                    'productionBreakdownUrl' => $productionBreakdownUrl ?? null,
                ])
            @endif

            {{-- Shared Exact KPIs Module Scorecard Header + KPI Card Grid --}}
            @include('kpi.partials.staff-scorecard-panel', [
                'scorecardVm' => $performanceScorecard,
                'showBackButton' => false,
            ])

            {{-- SALON MANAGER: MTD Service Production below Executive KPIs and above Pending Complaints --}}
            @if (!$isSalonStaff && !empty($mtdProduction))
                @include('portal.partials.mtd-production-cards', [
                    'mtdProduction' => $mtdProduction,
                    'productionBreakdownUrl' => $productionBreakdownUrl ?? null,
                ])
            @endif

            {{-- OPS LEAD: Pending Ops Tracker Items Table --}}
            @if ($isOpsLead && array_key_exists('ops_items', $performanceScorecard))
                @php $opsItems = $performanceScorecard['ops_items'] ?? []; @endphp
                <div class="mp-card">
                    <div class="mp-section-header">
                        <h3 class="mp-section-title">
                            <span class="mp-icon-badge"><i class="bx bx-list-check"></i></span>
                            <span>Pending Ops Tracker Items</span>
                        </h3>
                        <div class="d-flex align-items-center gap-2">
                            <span class="mp-pill mp-pill-muted mp-num">{{ count($opsItems) }} Open</span>
                            @if (!empty($performanceScorecard['action_url']))
                                <a href="{{ $performanceScorecard['action_url'] }}" class="mp-btn-ghost py-1 px-3">
                                    Open Ops Tracker &nearr;
                                </a>
                            @endif
                        </div>
                    </div>

                    @if (!empty($opsItems))
                        <div class="table-responsive">
                            <table class="mp-table">
                                <thead>
                                    <tr>
                                        <th>Action Item</th>
                                        <th>Scope</th>
                                        <th>Due (Qatar)</th>
                                        <th class="text-end">Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($opsItems as $op)
                                        <tr>
                                            <td class="fw-semibold" style="color:#f8efe6;">{{ $op['title'] }}</td>
                                            <td style="color:#cbb8b0;">{{ $op['scope'] }}</td>
                                            <td class="text-nowrap mp-num" style="color:#a8938b;">{{ $op['due_label'] }}</td>
                                            <td class="text-end">
                                                @if ($op['is_overdue'])
                                                    <span class="mp-pill mp-pill-danger">Overdue</span>
                                                @elseif ($op['priority'] === 'urgent')
                                                    <span class="mp-pill mp-pill-amber">Urgent</span>
                                                @else
                                                    <span class="mp-pill mp-pill-muted">Pending</span>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @else
                        <div class="small" style="color:#6ee7b7;">All Ops Tracker items are completed.</div>
                    @endif
                </div>
            @endif

            {{-- SALON MANAGER: Pending Complaints for Action (Strictly Branch-Scoped) --}}
            @if ($isSalonManager && $branchPendingComplaints !== null)
                @php $bpc = $branchPendingComplaints; @endphp
                <div class="mp-card">
                    <div class="mp-section-header">
                        <h3 class="mp-section-title">
                            <span class="mp-icon-badge"><i class="bx bx-error-circle"></i></span>
                            <span>Pending Complaints for Action &mdash; {{ $bpc['branch_label'] }}</span>
                        </h3>
                        <span class="mp-pill mp-num {{ count($bpc['items']) > 0 ? 'mp-pill-amber' : 'mp-pill-emerald' }}">
                            {{ count($bpc['items']) }} Open
                        </span>
                    </div>

                    @if (!empty($bpc['items']))
                        <div class="table-responsive">
                            <table class="mp-table">
                                <thead>
                                    <tr>
                                        <th>Ref ID</th>
                                        <th>Date</th>
                                        <th>Category</th>
                                        <th>Assigned Staff</th>
                                        <th>Status</th>
                                        <th class="text-end">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($bpc['items'] as $cmp)
                                        <tr>
                                            <td class="fw-semibold mp-num" style="color:#f3d9a4;">{{ $cmp['ref'] }}</td>
                                            <td class="text-nowrap mp-num">{{ $cmp['date_label'] }}</td>
                                            <td>{{ $cmp['category'] }}</td>
                                            <td>{{ $cmp['staff_names'] }}</td>
                                            <td><span class="mp-pill mp-pill-amber">{{ $cmp['status'] }}</span></td>
                                            <td class="text-end">
                                                <a href="{{ $cmp['resolve_url'] }}" class="mp-btn-ghost py-1 px-3">
                                                    Open / Resolve
                                                </a>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @else
                        <div class="small" style="color:#6ee7b7;">No pending complaints in {{ $bpc['branch_label'] }}.</div>
                    @endif
                </div>
            @endif

            {{-- SALON STAFF: Weekly Evaluations History --}}
            @if ($isSalonStaff && $weeklyEvaluations !== null)
                <div class="mp-card">
                    <div class="mp-section-header">
                        <h3 class="mp-section-title">
                            <span class="mp-icon-badge"><i class="bx bx-award"></i></span>
                            <span>Weekly Evaluations</span>
                        </h3>
                        <span class="mp-pill mp-pill-muted mp-num">{{ count($weeklyEvaluations) }}</span>
                    </div>

                    @if (!empty($weeklyEvaluations))
                        <div class="table-responsive">
                            <table class="mp-table">
                                <thead>
                                    <tr>
                                        <th>Week / Date</th>
                                        <th>Evaluator</th>
                                        <th>Score</th>
                                        <th>Manager Notes</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($weeklyEvaluations as $ev)
                                        <tr>
                                            <td class="text-nowrap mp-num">{{ $ev['date_label'] }}</td>
                                            <td>{{ $ev['evaluator'] }}</td>
                                            <td>
                                                <span class="mp-pill mp-num {{ (float) $ev['score'] >= 4.0 ? 'mp-pill-emerald' : ((float) $ev['score'] >= 3.0 ? 'mp-pill-amber' : 'mp-pill-danger') }}">
                                                    {{ $ev['score'] }} / 5.0
                                                </span>
                                            </td>
                                            <td style="color:#cbb8b0;">{{ $ev['notes'] ?: '—' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @else
                        <div class="small" style="color:#9e8780;">No weekly evaluations recorded yet.</div>
                    @endif
                </div>
            @endif

            {{-- SALON STAFF: My Complaints (STRICT PRIVACY — zero client PII) --}}
            @if ($isSalonStaff && $myComplaints !== null)
                <div class="mp-card">
                    <div class="mp-section-header">
                        <h3 class="mp-section-title">
                            <span class="mp-icon-badge"><i class="bx bx-message-square-error"></i></span>
                            <span>My Complaints</span>
                        </h3>
                        <span class="mp-pill mp-pill-muted mp-num">{{ count($myComplaints) }}</span>
                    </div>

                    @if (!empty($myComplaints))
                        <div class="table-responsive">
                            <table class="mp-table">
                                <thead>
                                    <tr>
                                        <th>Ref ID</th>
                                        <th>Date</th>
                                        <th>Category</th>
                                        <th>Brief Summary</th>
                                        <th>Status</th>
                                        <th>Resolution / Outcome</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($myComplaints as $mc)
                                        <tr>
                                            <td class="fw-semibold text-nowrap mp-num" style="color:#f3d9a4;">{{ $mc['ref'] }}</td>
                                            <td class="text-nowrap mp-num">{{ $mc['date_label'] }}</td>
                                            <td>{{ $mc['category'] }}</td>
                                            <td style="max-width:260px; color:#cbb8b0;">{{ $mc['summary'] }}</td>
                                            <td>
                                                <span class="mp-pill {{ $mc['status'] === 'Resolved' ? 'mp-pill-emerald' : 'mp-pill-amber' }}">
                                                    {{ $mc['status'] }}
                                                </span>
                                            </td>
                                            <td style="color:#cbb8b0;">{{ $mc['outcome'] }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @else
                        <div class="small" style="color:#9e8780;">No complaints linked to your profile.</div>
                    @endif
                </div>
            @endif
        </div>

    {{-- ===================================================================== --}}
    {{-- TAB 3: SKILLS (SALON MANAGER & SALON STAFF ONLY, GROUPED BY CATEGORY) --}}
    {{-- ===================================================================== --}}
    @elseif ($activeTab === 'skills' && $isSkillsEligible && $skillsPayload)
        <div class="mp-card">
            <div class="mp-section-header">
                <h2 class="mp-section-title">
                    <span class="mp-icon-badge"><i class="bx bx-spa"></i></span>
                    <span>Assigned Service Skills</span>
                </h2>
                <div class="d-flex align-items-center flex-wrap gap-2">
                    <span class="mp-pill mp-pill-muted mp-num">
                        {{ $skillsPayload['total_count'] }} {{ $skillsPayload['total_count'] === 1 ? 'skill' : 'skills' }}
                        &middot; {{ $skillsPayload['branch_label'] }}
                    </span>
                    @if ($isAdminPreview && !empty($skillsPayload['assign_url']))
                        <a href="{{ $skillsPayload['assign_url'] }}" class="mp-btn-ghost py-1 px-3">
                            <i class="bx bx-edit-alt"></i>
                            <span>Assign / Edit Skills &nearr;</span>
                        </a>
                    @endif
                </div>
            </div>

            @if (!empty($skillsPayload['categories']))
                @foreach ($skillsPayload['categories'] as $catGroup)
                    <div class="mp-skill-cat-block">
                        <div class="d-flex align-items-center justify-content-between mb-2">
                            <div class="mp-sub-heading mb-0">{{ $catGroup['name'] }}</div>
                            <span class="small mp-num" style="color:#9e8780;">{{ $catGroup['count'] }}</span>
                        </div>
                        <div class="mp-skill-grid">
                            @foreach ($catGroup['items'] as $skill)
                                <span class="mp-skill-chip">
                                    <span>{{ $skill['name'] }}</span>
                                    @if (!empty($skill['duration']))
                                        <span class="mp-skill-meta mp-num">{{ $skill['duration'] }} min</span>
                                    @endif
                                </span>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            @else
                <div class="text-center py-5">
                    <div class="fw-semibold mb-1" style="color:#cbb8b0; font-size:14px;">No service skills assigned yet</div>
                    <div class="small mb-3" style="color:#8f7a73; max-width:440px; margin:0 auto;">
                        Services linked to this profile in Directory &amp; Profiles appear here by category and control Enhanced Calendar specialist eligibility.
                    </div>
                    @if ($isAdminPreview && !empty($skillsPayload['assign_url']))
                        <a href="{{ $skillsPayload['assign_url'] }}" class="mp-btn-ghost">
                            <i class="bx bx-plus"></i>
                            <span>Assign Skills in Directory &amp; Profiles &nearr;</span>
                        </a>
                    @endif
                </div>
            @endif
        </div>

    {{-- ===================================================================== --}}
    {{-- TAB 4: CONTRACTS (STRICTLY OWN, SALARY-ALIGNED, READ-ONLY)            --}}
    {{-- ===================================================================== --}}
    @elseif ($activeTab === 'contracts')
        <div class="d-flex flex-column gap-3">
            <div class="mp-card">
                <div class="mp-section-header">
                    <h2 class="mp-section-title">
                        <span class="mp-icon-badge"><i class="bx bx-file"></i></span>
                        <span>Active Employment Contract</span>
                    </h2>
                    @if ($contractsPayload['active_contract'])
                        <span class="mp-pill {{ $contractsPayload['active_contract']['status'] === 'active' ? 'mp-pill-emerald' : 'mp-pill-amber' }}">
                            {{ $contractsPayload['active_contract']['status_label'] }}
                        </span>
                    @endif
                </div>

                @if ($contractsPayload['active_contract'])
                    @php $ac = $contractsPayload['active_contract']; @endphp
                    <div class="row g-3 mb-3">
                        <div class="col-6 col-md-4 col-lg">
                            <div class="mp-sub-heading mb-1">Monthly Base Salary</div>
                            <div class="fw-bold mp-num" style="font-size:16px; color:#f3d9a4;">{{ $ac['formatted_base_salary'] }}</div>
                            @if ($ac['total_allowances'] > 0)
                                <div class="small mp-num" style="color:#9e8780;">Total pkg: {{ $ac['formatted_total_package'] }}</div>
                            @endif
                        </div>
                        <div class="col-6 col-md-4 col-lg">
                            <div class="mp-sub-heading mb-1">Job Title / Role</div>
                            <div class="fw-semibold">{{ $ac['role_title'] }}</div>
                        </div>
                        <div class="col-6 col-md-4 col-lg">
                            <div class="mp-sub-heading mb-1">Contract Type</div>
                            <div>{{ $ac['contract_type'] }}</div>
                        </div>
                        <div class="col-6 col-md-6 col-lg">
                            <div class="mp-sub-heading mb-1">Start Date</div>
                            <div class="mp-num">{{ $ac['start_date'] }}</div>
                        </div>
                        <div class="col-6 col-md-6 col-lg">
                            <div class="mp-sub-heading mb-1">End / Renewal Date</div>
                            <div class="mp-num">{{ $ac['expiry_date'] }}</div>
                        </div>
                    </div>
                    <div class="d-flex flex-wrap gap-2 pt-3" style="border-top:1px solid rgba(255,255,255,0.06);">
                        <a href="{{ $ac['view_url'] }}" target="_blank" class="mp-btn-rosegold">
                            <i class="bx bx-show"></i> View Signed Contract
                        </a>
                        <a href="{{ $ac['download_url'] }}" class="mp-btn-ghost">
                            <i class="bx bx-download"></i> Download PDF
                        </a>
                    </div>
                @else
                    <div class="small" style="color:#9e8780;">No digital employment contract is linked to your profile yet.</div>
                @endif
            </div>

            @if (!empty($contractsPayload['signed_documents']))
                <div class="mp-card">
                    <div class="mp-section-header">
                        <h2 class="mp-section-title">
                            <span class="mp-icon-badge"><i class="bx bx-paperclip"></i></span>
                            <span>Signed Contract Attachments</span>
                        </h2>
                    </div>
                    @foreach ($contractsPayload['signed_documents'] as $sDoc)
                        <div class="mp-list-row">
                            <div>
                                <div class="fw-semibold">{{ $sDoc['title'] }}</div>
                                <div class="small mp-num" style="color:#9e8780;">
                                    Issued: {{ $sDoc['issue_date'] }} &middot; Renewal/Expiry: {{ $sDoc['expiry_date'] }}
                                </div>
                            </div>
                            <div class="d-flex gap-2">
                                <a href="{{ $sDoc['view_url'] }}" target="_blank" class="mp-btn-ghost py-1 px-3">
                                    <i class="bx bx-show"></i> View
                                </a>
                                <a href="{{ $sDoc['download_url'] }}" class="mp-btn-ghost py-1 px-3">
                                    <i class="bx bx-download"></i> Download
                                </a>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif

            @if (!empty($contractsPayload['prior_contracts']))
                <div class="mp-card">
                    <div class="mp-section-header">
                        <h2 class="mp-section-title">
                            <span class="mp-icon-badge"><i class="bx bx-history"></i></span>
                            <span>Prior Contract History</span>
                        </h2>
                    </div>
                    <div class="table-responsive">
                        <table class="mp-table">
                            <thead>
                                <tr>
                                    <th>Contract #</th>
                                    <th>Role</th>
                                    <th>Monthly Base</th>
                                    <th>Start &ndash; End</th>
                                    <th>Status</th>
                                    <th class="text-end">Document</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($contractsPayload['prior_contracts'] as $pc)
                                    <tr>
                                        <td class="fw-semibold mp-num">{{ $pc['contract_number'] }}</td>
                                        <td>{{ $pc['role_title'] }}</td>
                                        <td class="mp-num">{{ $pc['formatted_base_salary'] }}</td>
                                        <td class="mp-num">{{ $pc['start_date'] }} &ndash; {{ $pc['expiry_date'] }}</td>
                                        <td><span class="mp-pill mp-pill-muted">{{ $pc['status_label'] }}</span></td>
                                        <td class="text-end">
                                            <a href="{{ $pc['download_url'] }}" class="mp-btn-ghost py-1 px-3">
                                                <i class="bx bx-download"></i> PDF
                                            </a>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif
        </div>

    {{-- ===================================================================== --}}
    {{-- TAB 4: DOCUMENTS (PRIVATE HR VAULT: SELF-UPLOAD + ADMIN VERIFICATION) --}}
    {{-- ===================================================================== --}}
    @elseif ($activeTab === 'documents')
        <div class="mp-card">
            <div class="mp-section-header">
                <div class="d-flex align-items-center flex-wrap gap-2">
                    <h2 class="mp-section-title">
                        <span class="mp-icon-badge"><i class="bx bx-folder"></i></span>
                        <span>Personal Documents</span>
                    </h2>
                    <span class="small" style="color:#9e8780;">Private HR Vault</span>
                </div>
                @if (!empty($canUploadDocuments))
                    <button type="button" class="mp-btn-rosegold" data-bs-toggle="modal" data-bs-target="#portalUploadDocumentModal">
                        <i class="bx bx-upload"></i> Upload Document
                    </button>
                @endif
            </div>

            @if (!empty($documentsPayload))
                <div class="table-responsive">
                    <table class="mp-table">
                        <thead>
                            <tr>
                                <th>Category</th>
                                <th>Title &amp; Reference</th>
                                <th>Dates</th>
                                <th>Status</th>
                                <th class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($documentsPayload as $doc)
                                <tr>
                                    <td class="text-nowrap"><span class="mp-pill mp-pill-role">{{ $doc['category_label'] }}</span></td>
                                    <td>
                                        <div class="fw-semibold">{{ $doc['title'] }}</div>
                                        @if ($doc['document_number'])
                                            <div class="small mp-num" style="color:#9e8780;">No. {{ $doc['document_number'] }}</div>
                                        @endif
                                    </td>
                                    <td class="text-nowrap mp-num small">
                                        @if (($doc['issue_date_label'] ?? '—') === '—' && ($doc['expiry_date_label'] ?? '—') === '—')
                                            <span style="color:#9e8780;">&mdash;</span>
                                        @else
                                            @if (($doc['issue_date_label'] ?? '—') !== '—')
                                                <div style="color:#cbb8b0;">Iss: {{ $doc['issue_date_label'] }}</div>
                                            @endif
                                            @if (($doc['expiry_date_label'] ?? '—') !== '—')
                                                <div style="color:#9e8780;">Exp: {{ $doc['expiry_date_label'] }}</div>
                                            @endif
                                        @endif
                                    </td>
                                    <td>
                                        <div class="d-flex flex-wrap align-items-center gap-1">
                                            <span class="mp-pill mp-pill-{{ $doc['verification_badge']['tone'] }}">
                                                {{ $doc['verification_badge']['label'] }}
                                            </span>
                                            <span class="mp-pill mp-pill-{{ $doc['expiry_status']['tone'] }}">
                                                {{ $doc['expiry_status']['label'] }}
                                            </span>
                                        </div>
                                    </td>
                                    <td class="text-end">
                                        <div class="d-inline-flex flex-wrap justify-content-end align-items-center gap-1">
                                            @if (!empty($doc['can_verify']))
                                                <form method="POST" action="{{ $doc['verify_url'] }}" class="m-0 d-inline">
                                                    @csrf
                                                    <button type="submit" class="mp-btn-ghost py-1 px-2" style="color:#6ee7b7; border-color:rgba(52,211,153,0.42);">
                                                        <i class="bx bx-check-circle"></i> Verify
                                                    </button>
                                                </form>
                                            @endif
                                            <a href="{{ $doc['view_url'] }}" target="_blank" class="mp-btn-ghost py-1 px-2" title="View document">
                                                <i class="bx bx-show"></i> View
                                            </a>
                                            <a href="{{ $doc['download_url'] }}" class="mp-btn-ghost py-1 px-2" title="Download document" aria-label="Download document">
                                                <i class="bx bx-download"></i>
                                            </a>
                                            @if (!empty($doc['can_delete']))
                                                <form method="POST" action="{{ $doc['delete_url'] }}" class="m-0 d-inline" onsubmit="return confirm('Delete this document permanently?');">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit" class="mp-btn-ghost py-1 px-2" style="color:#fda4af; border-color:rgba(253,164,175,0.34);" title="Delete document" aria-label="Delete document">
                                                        <i class="bx bx-trash"></i>
                                                    </button>
                                                </form>
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <div class="text-center py-4 small" style="color:#9e8780;">
                    No personal documents (QID, Passport, Health Card, Medical Certificate, etc.) have been uploaded yet.
                </div>
            @endif
        </div>

    {{-- ===================================================================== --}}
    {{-- TAB 5: LEAVES (SALON MANAGER & SALON STAFF ONLY)                      --}}
    {{-- ===================================================================== --}}
    @elseif ($activeTab === 'leaves' && $isLeaveEligible && $leavesPayload)
        <div class="d-flex flex-column gap-3">
            {{-- Annual & Sick Leave Balance Cards --}}
            <div class="row g-3">
                <div class="col-12 col-md-6">
                    <div class="mp-card h-100">
                        <div class="mp-section-header">
                            <h2 class="mp-section-title">
                                <span class="mp-icon-badge"><i class="bx bx-sun"></i></span>
                                <span>Annual Leave ({{ $leavesPayload['year'] }})</span>
                            </h2>
                            <span class="mp-pill mp-pill-emerald mp-num">{{ $leavesPayload['annual']['remaining'] }} days left</span>
                        </div>
                        <div class="row text-center g-2 mp-num">
                            <div class="col-3">
                                <div class="mp-sub-heading mb-1">Entitled</div>
                                <div class="fw-bold fs-4">{{ $leavesPayload['annual']['entitled'] }}</div>
                            </div>
                            <div class="col-3">
                                <div class="mp-sub-heading mb-1">Used</div>
                                <div class="fw-bold fs-4" style="color:#e5b8a8;">{{ $leavesPayload['annual']['used'] }}</div>
                            </div>
                            <div class="col-3">
                                <div class="mp-sub-heading mb-1">Pending</div>
                                <div class="fw-bold fs-4" style="color:#fbbf24;">{{ $leavesPayload['annual']['pending'] }}</div>
                            </div>
                            <div class="col-3">
                                <div class="mp-sub-heading mb-1">Remaining</div>
                                <div class="fw-bold fs-4" style="color:#6ee7b7;">{{ $leavesPayload['annual']['remaining'] }}</div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-12 col-md-6">
                    <div class="mp-card h-100">
                        <div class="mp-section-header">
                            <h2 class="mp-section-title">
                                <span class="mp-icon-badge"><i class="bx bx-plus-medical"></i></span>
                                <span>Sick Leave ({{ $leavesPayload['year'] }})</span>
                            </h2>
                            @php $sickTakenCount = (int) ($leavesPayload['sick']['taken'] ?? 0); @endphp
                            <span class="mp-pill {{ $sickTakenCount > 0 ? 'mp-pill-danger' : 'mp-pill-muted' }} mp-num">
                                {{ $sickTakenCount }} {{ $sickTakenCount === 1 ? 'day' : 'days' }} taken
                            </span>
                        </div>
                        <div class="row text-center g-2 mp-num align-items-end">
                            <div class="col-4 d-flex flex-column justify-content-between">
                                <div class="mp-sub-heading mb-1">Taken</div>
                                <div class="fw-bold fs-4" style="color:#e5b8a8;">{{ $leavesPayload['sick']['taken'] }}</div>
                            </div>
                            <div class="col-4 d-flex flex-column justify-content-between">
                                <div class="mp-sub-heading mb-1">Pending</div>
                                <div class="fw-bold fs-4" style="color:#fbbf24;">{{ $leavesPayload['sick']['pending'] }}</div>
                            </div>
                            <div class="col-4 d-flex flex-column justify-content-between">
                                <div class="mp-sub-heading mb-1">Deducted / Unapproved</div>
                                <div class="fw-bold fs-4" style="color:#fda4af;">{{ $leavesPayload['sick']['deducted_unapproved'] }}</div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Sick Leave Compliance & Deduction Policy Notice --}}
            <div class="mp-policy-notice" role="note">
                <i class="bx bx-info-circle"></i>
                <div>
                    <span class="fw-semibold" style="color:#f8efe6;">Sick Leave Policy:</span>
                    {{ $leavesPayload['policy_notice'] }}
                </div>
            </div>

            {{-- Leave History & + Request Leave CTA --}}
            <div class="mp-card">
                <div class="mp-section-header">
                    <div class="d-flex align-items-center flex-wrap gap-2">
                        <h2 class="mp-section-title me-2">
                            <span class="mp-icon-badge"><i class="bx bx-calendar-event"></i></span>
                            <span>Leave History</span>
                        </h2>
                        @foreach (['all' => 'All', 'annual' => 'Annual Leaves', 'sick' => 'Sick Leaves'] as $fKey => $fLabel)
                            <a href="{{ $makeTabUrl('leaves', ['leave_type' => $fKey]) }}"
                               class="mp-pill text-decoration-none {{ $leavesPayload['filter'] === $fKey ? 'mp-pill-role' : 'mp-pill-muted' }}">
                                {{ $fLabel }}
                            </a>
                        @endforeach
                    </div>
                    @if (!$isAdminPreview)
                        <button type="button" class="mp-btn-rosegold" data-bs-toggle="modal" data-bs-target="#portalRequestLeaveModal">
                            <i class="bx bx-plus"></i> Request Leave
                        </button>
                    @else
                        <button type="button" class="mp-btn-disabled-pill" disabled aria-disabled="true"
                                title="Employees submit leave requests directly from their own portal login.">
                            <i class="bx bx-plus"></i> Request Leave (Staff self-service)
                        </button>
                    @endif
                </div>

                @if (!empty($leavesPayload['history']))
                    <div class="table-responsive">
                        <table class="mp-table">
                            <thead>
                                <tr>
                                    <th>Type &amp; Compliance</th>
                                    <th>Dates</th>
                                    <th>Days</th>
                                    <th>Reason</th>
                                    <th>Certificate</th>
                                    <th>Status</th>
                                    <th>Admin Notes</th>
                                    @if (!$isAdminPreview)
                                        <th class="text-end">Action</th>
                                    @endif
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($leavesPayload['history'] as $lv)
                                    <tr>
                                        <td>
                                            <div class="d-flex flex-column align-items-start gap-1">
                                                <span class="mp-pill {{ $lv['leave_type'] === 'sick' ? 'mp-pill-danger' : 'mp-pill-role' }}">
                                                    {{ $lv['type_label'] }}
                                                </span>
                                                @if (!empty($lv['compliance_badges']))
                                                    <div class="d-flex flex-wrap gap-1 mt-1">
                                                        @foreach ($lv['compliance_badges'] as $cb)
                                                            <span class="mp-pill mp-pill-{{ $cb['tone'] }}" style="font-size:10.5px;">
                                                                {{ $cb['label'] }}
                                                            </span>
                                                        @endforeach
                                                    </div>
                                                @endif
                                            </div>
                                        </td>
                                        <td class="text-nowrap mp-num">{{ $lv['date_range'] }}</td>
                                        <td class="mp-num">{{ $lv['total_days'] }}</td>
                                        <td style="color:#cbb8b0;">{{ $lv['reason'] ?: '—' }}</td>
                                        <td class="text-nowrap">
                                            @if ($lv['has_certificate'])
                                                <a href="{{ $lv['certificate_url'] }}" target="_blank" class="mp-btn-ghost py-1 px-2">
                                                    <i class="bx bx-file"></i> View
                                                </a>
                                            @elseif (!$isAdminPreview && !empty($lv['can_upload_certificate']))
                                                <button type="button"
                                                        class="mp-btn-ghost py-1 px-2 js-open-upload-med-cert"
                                                        style="color:#fbbf24; border-color:rgba(245,158,11,0.38);"
                                                        data-upload-url="{{ $lv['upload_certificate_url'] }}"
                                                        data-date-range="{{ $lv['date_range'] }}">
                                                    <i class="bx bx-upload"></i> Upload Med Cert
                                                </button>
                                            @else
                                                <span style="color:#8f7a73;">—</span>
                                            @endif
                                        </td>
                                        <td>
                                            @php
                                                $lvTone = match ($lv['status']) {
                                                    'approved' => 'emerald',
                                                    'pending' => 'amber',
                                                    'rejected' => 'danger',
                                                    default => 'muted',
                                                };
                                            @endphp
                                            <span class="mp-pill mp-pill-{{ $lvTone }}">{{ $lv['status_label'] }}</span>
                                        </td>
                                        <td class="small" style="color:#cbb8b0;">{{ $lv['admin_notes'] ?: '—' }}</td>
                                        @if (!$isAdminPreview)
                                            <td class="text-end">
                                                @if ($lv['can_cancel'])
                                                    <form method="POST" action="{{ $lv['cancel_url'] }}" class="m-0" onsubmit="return confirm('Cancel this pending leave request?');">
                                                        @csrf
                                                        @method('PATCH')
                                                        <button type="submit" class="mp-btn-ghost py-1 px-2" style="color:#fda4af; border-color:rgba(253,164,175,0.34);">
                                                            Cancel
                                                        </button>
                                                    </form>
                                                @else
                                                    <span style="color:#8f7a73;">—</span>
                                                @endif
                                            </td>
                                        @endif
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <div class="text-center py-4 small" style="color:#9e8780;">No leave requests found for this filter.</div>
                @endif
            </div>
        </div>
    @elseif ($activeTab === 'ea_inbox')
        @include('portal.partials.ea-inbox-tab')
    @endif
</div>

@if (!empty($canUploadDocuments))
{{-- Upload Personal / HR Document Modal (Works in BOTH Self-View & Admin Preview) --}}
<div class="modal mp-modal" id="portalUploadDocumentModal" tabindex="-1" aria-labelledby="portalUploadDocTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" style="max-width: 520px;">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title fw-bold mb-0" id="portalUploadDocTitle">
                        {{ $isAdminPreview ? ("Upload Document — {$profile['name']}") : 'Upload Personal Document' }}
                    </h5>
                    <div class="small" style="color:#b8a29a;">
                        @if ($isAdminPreview)
                            Admin upload — stored privately and marked Verified immediately.
                        @else
                            Stored in your private HR vault and submitted for HR verification.
                        @endif
                    </div>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" action="{{ $documentUploadUrl }}" enctype="multipart/form-data">
                @csrf
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label" for="pDocCategory">Category *</label>
                            <select id="pDocCategory" name="category" class="form-select" required>
                                @foreach (($documentUploadCategories ?? \App\Models\StaffDocument::SELF_UPLOAD_CATEGORIES) as $catKey => $catLabel)
                                    <option value="{{ $catKey }}">{{ $catLabel }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="pDocNumber">Document Number</label>
                            <input type="text" id="pDocNumber" name="document_number" class="form-control" maxlength="120" placeholder="Optional ID / Passport #">
                        </div>
                        <div class="col-12">
                            <label class="form-label" for="pDocTitle">Document Title *</label>
                            <input type="text" id="pDocTitle" name="title" class="form-control" required maxlength="255" placeholder="e.g., Qatar ID 2026 or Passport Copy">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="pDocIssue">Issue Date</label>
                            <input type="date" id="pDocIssue" name="issue_date" class="form-control">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="pDocExpiry">Expiry Date</label>
                            <input type="date" id="pDocExpiry" name="expiry_date" class="form-control">
                        </div>
                        <div class="col-12">
                            <label class="form-label" for="pDocFile">Private File * (PDF, JPG, PNG, WEBP &middot; max 10 MB)</label>
                            <input type="file" id="pDocFile" name="file" class="form-control" accept=".pdf,.jpg,.jpeg,.png,.webp" required>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="mp-btn-ghost" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="mp-btn-rosegold">
                        <i class="bx bx-upload"></i> {{ $isAdminPreview ? 'Upload & Verify' : 'Upload Document' }}
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
@endif

@if (!$isAdminPreview)
{{-- Change Password Modal --}}
<div class="modal fade mp-modal" id="portalChangePasswordModal" tabindex="-1" aria-labelledby="portalChangePasswordTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" style="max-width: 420px;">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold mb-0" id="portalChangePasswordTitle">Change Password</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" action="{{ route('portal.password.update') }}">
                @csrf
                @method('PUT')
                <div class="modal-body">
                    @if ($errors->portalPassword->any())
                        <div class="alert alert-danger py-2 px-3 small mb-3">
                            <ul class="mb-0 ps-3">
                                @foreach ($errors->portalPassword->all() as $err)
                                    <li>{{ $err }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <div class="mb-3">
                        <label class="form-label" for="mpCurrentPassword">Current Password *</label>
                        <input type="password" id="mpCurrentPassword" name="current_password" class="form-control" required autocomplete="current-password">
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="mpNewPassword">New Password *</label>
                        <input type="password" id="mpNewPassword" name="password" class="form-control" required minlength="8" maxlength="128" placeholder="Minimum 8 characters" autocomplete="new-password">
                    </div>
                    <div class="mb-1">
                        <label class="form-label" for="mpConfirmPassword">Confirm New Password *</label>
                        <input type="password" id="mpConfirmPassword" name="password_confirmation" class="form-control" required minlength="8" maxlength="128" autocomplete="new-password">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="mp-btn-ghost" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="mp-btn-rosegold">Update Password</button>
                </div>
            </form>
        </div>
    </div>
</div>

@if ($isLeaveEligible)
{{-- Request Leave Modal --}}
<div class="modal fade mp-modal" id="portalRequestLeaveModal" tabindex="-1" aria-labelledby="portalRequestLeaveTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title fw-bold mb-0" id="portalRequestLeaveTitle">Request Leave</h5>
                    <div class="small" style="color:#b8a29a;">Submitted for Admin review. Approved dates automatically block calendar bookings.</div>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" action="{{ route('portal.leaves.store') }}" enctype="multipart/form-data">
                @csrf
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label" for="plLeaveType">Leave Type *</label>
                        <select id="plLeaveType" name="leave_type" class="form-select" required>
                            <option value="annual">Annual Leave</option>
                            <option value="sick">Sick Leave</option>
                        </select>
                    </div>
                    <div class="mp-policy-notice mb-3 d-none" id="plSickPolicyNotice" role="note">
                        <i class="bx bx-error-circle"></i>
                        <div>{{ \App\Models\StaffLeave::SICK_POLICY_NOTICE }}</div>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-md-5">
                            <label class="form-label" for="plStartDate">Start Date *</label>
                            <input type="date" id="plStartDate" name="start_date" class="form-control" required>
                        </div>
                        <div class="col-md-5">
                            <label class="form-label" for="plEndDate">End Date *</label>
                            <input type="date" id="plEndDate" name="end_date" class="form-control" required>
                        </div>
                        <div class="col-md-2 d-flex flex-column justify-content-end">
                            <div class="small text-center py-2 mp-num" id="plTotalDaysBadge" style="border-radius:10px; background:rgba(212,163,115,0.14); color:#f3d9a4; font-weight:700;">
                                0d
                            </div>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="plReason">Reason</label>
                        <textarea id="plReason" name="reason" class="form-control" rows="3" maxlength="1000" placeholder="Optional note for management"></textarea>
                    </div>
                    <div class="mb-1 d-none" id="plMedCertWrap">
                        <label class="form-label" for="plMedCert">Medical Certificate (required within 3 days to avoid deduction &middot; PDF/Image max 10 MB)</label>
                        <input type="file" id="plMedCert" name="medical_certificate" class="form-control" accept=".pdf,.jpg,.jpeg,.png,.webp">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="mp-btn-ghost" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="mp-btn-rosegold">Submit Leave Request</button>
                </div>
            </form>
        </div>
    </div>
</div>

{{-- Upload Missing Medical Certificate Modal (within 3-day window) --}}
<div class="modal fade mp-modal" id="portalUploadMedCertModal" tabindex="-1" aria-labelledby="portalUploadMedCertTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" style="max-width: 460px;">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title fw-bold mb-0" id="portalUploadMedCertTitle">Attach Medical Certificate</h5>
                    <div class="small" style="color:#b8a29a;" id="portalUploadMedCertDateLabel">Pending Sick Leave</div>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" id="portalUploadMedCertForm" action="" enctype="multipart/form-data">
                @csrf
                <div class="modal-body">
                    <div class="mp-policy-notice mb-3">
                        <i class="bx bx-info-circle"></i>
                        <div>Upload your Medical Certificate within 3 days of the sick leave start date to clear the missing-certificate warning before management review.</div>
                    </div>
                    <div class="mb-1">
                        <label class="form-label" for="plAttachCertFile">Medical Certificate File * (PDF, JPG, PNG, WEBP &middot; max 10 MB)</label>
                        <input type="file" id="plAttachCertFile" name="medical_certificate" class="form-control" accept=".pdf,.jpg,.jpeg,.png,.webp" required>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="mp-btn-ghost" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="mp-btn-rosegold">Upload Certificate</button>
                </div>
            </form>
        </div>
    </div>
</div>
@endif
@endif

{{-- Slide-Over MTD Service Production Breakdown Drawer (Self-View & Admin Preview for Salon Staff & Salon Managers) --}}
@if ($activeTab === 'performance' && !empty($mtdProduction) && !empty($productionBreakdownUrl))
    @include('portal.partials.mtd-production-drawer', [
        'mtdProduction' => $mtdProduction,
        'productionBreakdownUrl' => $productionBreakdownUrl,
        'profile' => $profile,
    ])
@endif
@endsection

@section('scripts')
<script>
    document.addEventListener('DOMContentLoaded', function () {
        // Monthly Salary Show/Hide Privacy Toggle (works in both Self-Service & Admin Preview)
        const salBtn = document.getElementById('mpSalaryToggleBtn');
        const salVal = document.getElementById('mpSalaryValue');
        const salIcon = document.getElementById('mpSalaryToggleIcon');
        if (salBtn && salVal) {
            let isMasked = false;
            salBtn.addEventListener('click', function () {
                isMasked = !isMasked;
                salVal.textContent = isMasked ? (salVal.dataset.salaryMasked || '••••••') : (salVal.dataset.salaryReal || '');
                salBtn.setAttribute('aria-pressed', isMasked ? 'true' : 'false');
                salBtn.setAttribute('aria-label', isMasked ? 'Show monthly salary' : 'Hide monthly salary');
                if (salIcon) {
                    salIcon.className = isMasked ? 'bx bx-hide' : 'bx bx-show';
                }
            });
        }

        @if (!$isAdminPreview)
        @if ($errors->portalPassword->any())
            const pwEl = document.getElementById('portalChangePasswordModal');
            if (pwEl && window.bootstrap) bootstrap.Modal.getOrCreateInstance(pwEl).show();
        @endif

        const typeSel = document.getElementById('plLeaveType');
        const certWrap = document.getElementById('plMedCertWrap');
        const sickNotice = document.getElementById('plSickPolicyNotice');
        const startEl = document.getElementById('plStartDate');
        const endEl = document.getElementById('plEndDate');
        const badgeEl = document.getElementById('plTotalDaysBadge');

        function syncLeaveForm() {
            const isSick = typeSel && typeSel.value === 'sick';
            if (certWrap) {
                certWrap.classList.toggle('d-none', !isSick);
            }
            if (sickNotice) {
                sickNotice.classList.toggle('d-none', !isSick);
            }
            if (startEl && endEl && badgeEl) {
                if (startEl.value && endEl.value) {
                    const s = new Date(startEl.value + 'T00:00:00');
                    const e = new Date(endEl.value + 'T00:00:00');
                    const diff = Math.floor((e - s) / 86400000) + 1;
                    badgeEl.textContent = diff > 0 ? (diff + (diff === 1 ? ' day' : ' days')) : 'Invalid';
                } else {
                    badgeEl.textContent = '0d';
                }
            }
        }

        typeSel?.addEventListener('change', syncLeaveForm);
        startEl?.addEventListener('change', function () {
            if (endEl && (!endEl.value || endEl.value < startEl.value)) {
                endEl.value = startEl.value;
            }
            syncLeaveForm();
        });
        endEl?.addEventListener('change', syncLeaveForm);
        syncLeaveForm();

        const uploadModalEl = document.getElementById('portalUploadMedCertModal');
        const uploadFormEl = document.getElementById('portalUploadMedCertForm');
        const uploadDateLabelEl = document.getElementById('portalUploadMedCertDateLabel');
        document.querySelectorAll('.js-open-upload-med-cert').forEach(function (btn) {
            btn.addEventListener('click', function () {
                if (!uploadModalEl || !uploadFormEl) return;
                uploadFormEl.action = btn.dataset.uploadUrl || '';
                if (uploadDateLabelEl) {
                    uploadDateLabelEl.textContent = 'Sick Leave · ' + (btn.dataset.dateRange || '');
                }
                if (window.bootstrap) {
                    bootstrap.Modal.getOrCreateInstance(uploadModalEl).show();
                }
            });
        });
        @endif
    });
</script>

@include('guide.partials.role-manuals-drawer')
@endsection
