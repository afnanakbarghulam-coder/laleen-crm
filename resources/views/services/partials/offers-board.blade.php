@php
    $todayQatar = $todayQatar ?? \Illuminate\Support\Carbon::now('Asia/Qatar');
    $canEditOffers = isset($canEditOffers) ? (bool) $canEditOffers : (bool) (auth()->user()?->canEdit('services'));
    $canDeleteOffers = isset($canDeleteOffers) ? (bool) $canDeleteOffers : (bool) (auth()->user()?->isAdmin());
    $canManageOfferGraphics = isset($canManageOfferGraphics)
        ? (bool) $canManageOfferGraphics
        : (bool) (auth()->user()?->canManageMonthlyOfferGraphics());
    $canManageOfferPlan = isset($canManageOfferPlan)
        ? (bool) $canManageOfferPlan
        : (bool) (auth()->user()?->canManageMonthlyOfferPlan());
    $isStandaloneOffersPage = (bool) ($isStandaloneOffersPage ?? false);
    $offersCollection = collect($monthlyOffers ?? []);
    $combosList = collect($combos ?? [])->sort(static function ($a, $b): int {
        return [strtolower((string) $a->name), (float) ($a->price ?? 0), (int) $a->id]
            <=> [strtolower((string) $b->name), (float) ($b->price ?? 0), (int) $b->id];
    })->values();
    $freebiesList = collect($freebiePackages ?? [])->sort(static function ($a, $b): int {
        return [strtolower((string) $a->name), (float) ($a->price ?? 0), (int) $a->id]
            <=> [strtolower((string) $b->name), (float) ($b->price ?? 0), (int) $b->id];
    })->values();
    $catalogServicesList = collect($catalogServices ?? []);
    $oldServiceIds = array_values(array_unique(array_map('intval', (array) old('service_ids', []))));
    $rawOldComboIds = old('combo_ids');
    if ($rawOldComboIds === null && old('combo_id')) {
        $rawOldComboIds = [old('combo_id')];
    }
    $oldComboIds = array_values(array_unique(array_map('intval', (array) ($rawOldComboIds ?? []))));
    $rawOldFreebieIds = old('service_freebie_package_ids');
    if ($rawOldFreebieIds === null && old('service_freebie_id')) {
        $rawOldFreebieIds = [old('service_freebie_id')];
    }
    $oldFreebieIds = array_values(array_unique(array_map('intval', (array) ($rawOldFreebieIds ?? []))));
    $pillarDefs = \App\Models\MonthlyOffer::PILLAR_DEFINITIONS;

    $offerCategories = \App\Models\MonthlyOffer::CATEGORIES;
    $alwaysVisibleCatKeys = ['hair', 'makeup', 'skin', 'combo'];
    $categorySectionDefs = array_merge($offerCategories, ['uncategorized' => 'Uncategorized']);
    $resolveOfferCatKey = static fn ($offer): string => array_key_exists((string) ($offer->category ?? ''), $offerCategories)
        ? (string) $offer->category
        : 'uncategorized';

    $channelOptions = \App\Models\MonthlyOffer::CHANNELS;
    $workflowStatuses = \App\Models\MonthlyOffer::WORKFLOW_STATUSES;
    $graphicPostStatuses = \App\Models\MonthlyOffer::FLYER_STATUSES;
    $videoStatuses = \App\Models\MonthlyOffer::VIDEO_STATUSES;
    $adCreativeStatuses = \App\Models\MonthlyOffer::AD_CREATIVE_STATUSES;
    $branchScopes = \App\Models\MonthlyOffer::BRANCH_SCOPES;

    $offerStatusCounts = ['active' => 0, 'upcoming' => 0, 'expired' => 0, 'all' => $offersCollection->count()];
    $offerCategoryActiveCounts = array_fill_keys(array_keys($categorySectionDefs), 0);
    $offersByCategory = array_fill_keys(array_keys($categorySectionDefs), []);
    $activeOffersForMetrics = [];
    foreach ($offersCollection as $o) {
        $st = $o->liveStatus($todayQatar)['key'];
        if (isset($offerStatusCounts[$st])) {
            $offerStatusCounts[$st]++;
        }
        $catKey = $resolveOfferCatKey($o);
        $offersByCategory[$catKey][] = $o;
        if ($st === 'active') {
            $offerCategoryActiveCounts[$catKey]++;
            $activeOffersForMetrics[] = $o;
        }
    }
    $initialPlanMetrics = \App\Models\MonthlyOffer::computePlanMetrics($activeOffersForMetrics);
    $initialOffersView = ($canManageOfferPlan && request('view') === 'plan') ? 'plan' : 'cards';
    $planOffersCollection = $offersCollection->sortBy(function ($o) {
        $hasPaid = $o->includesPaidAds() ? 0 : 1;
        $prio = (string) ($o->paid_ad_priority ?? '');
        $heroNum = preg_match('/hero\s*(\d+)/i', $prio, $m) ? (int) $m[1] : 99;

        return sprintf('%d-%02d-%06d', $hasPaid, $heroNum, (int) $o->id);
    })->values();

    $offerToneMap = [
        'emerald' => ['bg' => 'rgba(52, 211, 153, 0.14)', 'border' => 'rgba(52, 211, 153, 0.34)', 'color' => '#6ee7b7'],
        'amber' => ['bg' => 'rgba(245, 158, 11, 0.14)', 'border' => 'rgba(245, 158, 11, 0.34)', 'color' => '#fbbf24'],
        'muted' => ['bg' => 'rgba(255, 255, 255, 0.06)', 'border' => 'rgba(255, 255, 255, 0.12)', 'color' => '#b8a29a'],
    ];
    $offerTypeStyles = [
        'combo' => ['bg' => 'rgba(212, 163, 115, 0.14)', 'border' => 'rgba(212, 163, 115, 0.34)', 'color' => '#f3d9a4'],
        'service_freebie' => ['bg' => 'rgba(52, 211, 153, 0.12)', 'border' => 'rgba(52, 211, 153, 0.30)', 'color' => '#6ee7b7'],
        'standalone' => ['bg' => 'rgba(217, 143, 131, 0.15)', 'border' => 'rgba(217, 143, 131, 0.34)', 'color' => '#e79a91'],
    ];

    $offerFieldNamesTab1 = ['title', 'category', 'offer_type', 'combo_id', 'combo_ids', 'service_freebie_id', 'service_freebie_package_ids', 'service_ids', 'promo_price_qar', 'branch_scope', 'valid_from', 'valid_until', 'terms_and_conditions', 'staff_notes'];
    $offerFieldNamesTab2 = array_column($pillarDefs, 'key');
    $offerFieldNamesTab3 = ['whatsapp_script', 'video_shooting_script', 'graphic_post', 'flyer_status', 'flyer_audit_note', 'video_status', 'video_audit_note', 'ad_creative_status', 'ad_creative_audit_note'];
    $hasOfferTab1Err = $errors->hasAny($offerFieldNamesTab1);
    $hasOfferTab2Err = $errors->hasAny($offerFieldNamesTab2);
    $hasOfferTab3Err = $errors->hasAny($offerFieldNamesTab3);
    $hasAnyOfferValidationErr = $hasOfferTab1Err || $hasOfferTab2Err || $hasOfferTab3Err;
@endphp

<style>
    .mo-num {
        font-variant-numeric: tabular-nums;
    }

    .mo-toolbar {
        background: linear-gradient(180deg, rgba(33, 22, 25, 0.94) 0%, rgba(23, 16, 18, 0.98) 100%);
        border: 1px solid rgba(217, 143, 131, 0.18);
        border-radius: 16px;
        padding: 14px 18px;
        margin-bottom: 18px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 12px;
    }

    .mo-pill-group {
        display: inline-flex;
        flex-wrap: wrap;
        gap: 6px;
    }

    .mo-filter-btn {
        border: 1px solid rgba(255, 255, 255, 0.1);
        background: rgba(20, 14, 16, 0.65);
        color: #b8a29a;
        border-radius: 999px;
        padding: 5px 13px;
        font-size: 12.5px;
        font-weight: 600;
        cursor: pointer;
        transition: all 0.14s ease;
    }

    .mo-filter-btn:hover {
        color: #f8efe6;
        border-color: rgba(217, 143, 131, 0.4);
    }

    .mo-filter-btn.active {
        background: linear-gradient(135deg, #d98f83, #c48479);
        border-color: transparent;
        color: #1b1315;
    }

    /* Quiet Category Filter Strip & Minimalistic Section Headings */
    .mo-cat-strip {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 6px;
        margin: -4px 0 22px;
    }

    .mo-cat-pill {
        border: 1px solid rgba(255, 255, 255, 0.08);
        background: rgba(24, 18, 19, 0.52);
        color: rgba(255, 255, 255, 0.56);
        border-radius: 999px;
        padding: 5px 12px;
        font-size: 12px;
        font-weight: 500;
        display: inline-flex;
        align-items: center;
        gap: 6px;
        cursor: pointer;
        transition: all 0.14s ease;
    }

    .mo-cat-pill:hover {
        color: #ffffff;
        border-color: rgba(221, 162, 158, 0.34);
    }

    .mo-cat-pill.active {
        background: rgba(221, 162, 158, 0.16);
        border-color: rgba(221, 162, 158, 0.44);
        color: #f8efe6;
        font-weight: 600;
    }

    .mo-cat-pill-count {
        font-size: 11px;
        color: rgba(255, 255, 255, 0.40);
        font-variant-numeric: tabular-nums;
    }

    .mo-cat-pill.active .mo-cat-pill-count {
        color: #DDA29E;
    }

    .mo-sections-wrap {
        display: flex;
        flex-direction: column;
        gap: 28px;
    }

    .mo-cat-section-head {
        display: flex;
        align-items: center;
        gap: 10px;
        margin-bottom: 12px;
    }

    .mo-cat-section-title {
        font-size: 11.5px;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.16em;
        color: rgba(255, 255, 255, 0.45);
        display: inline-flex;
        align-items: center;
        gap: 6px;
        white-space: nowrap;
    }

    .mo-cat-section-rule {
        flex: 1 1 auto;
        height: 1px;
        background: rgba(255, 255, 255, 0.06);
    }

    /* Ultra-Minimalistic 3-Tier Luxury Offer Cards Grid */
    .mo-cards-grid {
        display: grid;
        grid-template-columns: 1fr;
        gap: 20px;
        align-items: stretch;
    }

    @media (min-width: 768px) {
        .mo-cards-grid {
            grid-template-columns: repeat(2, minmax(0, 1fr));
        }
    }

    @media (min-width: 1280px) {
        .mo-cards-grid {
            grid-template-columns: repeat(3, minmax(0, 1fr));
        }
    }

    .mo-card-col {
        min-width: 0;
        display: flex;
    }

    .mo-card {
        width: 100%;
        height: 100%;
        position: relative;
        background: rgba(24, 18, 19, 0.84);
        border: 1px solid rgba(255, 255, 255, 0.08);
        border-radius: 16px;
        padding: 24px;
        display: flex;
        flex-direction: column;
        justify-content: space-between;
        cursor: pointer;
        transition: border-color 0.16s ease, box-shadow 0.16s ease;
    }

    .mo-card:hover {
        border-color: rgba(221, 162, 158, 0.40);
        box-shadow: 0 12px 32px rgba(0, 0, 0, 0.24);
    }

    .mo-badge {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        padding: 3px 10px;
        border-radius: 999px;
        font-size: 11px;
        font-weight: 700;
        white-space: nowrap;
        line-height: 1.35;
    }

    .mo-title {
        font-size: 17.5px;
        font-weight: 500;
        color: #ffffff;
        margin: 0;
        line-height: 1.35;
        letter-spacing: -0.01em;
    }

    .mo-meta-line {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 6px;
        margin-top: 6px;
        font-size: 12px;
        color: rgba(255, 255, 255, 0.50);
        line-height: 1.35;
    }

    .mo-status-dot {
        width: 6px;
        height: 6px;
        border-radius: 50%;
        display: inline-block;
        flex-shrink: 0;
    }

    .mo-status-dot.is-emerald { background: #34d399; }
    .mo-status-dot.is-amber { background: #fbbf24; }
    .mo-status-dot.is-muted { background: rgba(255, 255, 255, 0.36); }

    .mo-price {
        font-size: 20px;
        font-weight: 600;
        color: #ffffff;
        line-height: 1.15;
        letter-spacing: -0.02em;
        white-space: nowrap;
        flex-shrink: 0;
    }

    .mo-price-unit {
        font-size: 12px;
        font-weight: 500;
        color: rgba(255, 255, 255, 0.50);
        margin-left: 2px;
    }

    .mo-clamp-1 {
        display: -webkit-box;
        -webkit-line-clamp: 1;
        -webkit-box-orient: vertical;
        overflow: hidden;
    }

    .mo-clamp-2 {
        display: -webkit-box;
        -webkit-line-clamp: 2;
        -webkit-box-orient: vertical;
        overflow: hidden;
    }

    .mo-summary-line {
        margin-top: 16px;
        font-size: 13.5px;
        color: rgba(255, 255, 255, 0.60);
        line-height: 1.45;
        min-height: 20px;
    }

    .mo-card-footer {
        margin-top: 24px;
        padding-top: 16px;
        border-top: 1px solid rgba(255, 255, 255, 0.06);
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
    }

    .mo-ghost-copy-btn {
        background: transparent;
        border: none;
        padding: 2px 0;
        color: rgba(255, 255, 255, 0.65);
        font-size: 12px;
        font-weight: 500;
        display: inline-flex;
        align-items: center;
        gap: 6px;
        cursor: pointer;
        transition: color 0.14s ease;
        line-height: 1.25;
        white-space: nowrap;
    }

    .mo-ghost-copy-btn:hover {
        color: #ffffff;
    }

    .mo-ghost-copy-btn.is-copied {
        color: #6ee7b7;
    }

    .mo-playbook-link {
        background: transparent;
        border: none;
        padding: 2px 0;
        color: rgba(221, 162, 158, 0.80);
        font-size: 12px;
        font-weight: 500;
        display: inline-flex;
        align-items: center;
        gap: 3px;
        cursor: pointer;
        white-space: nowrap;
        transition: color 0.14s ease;
    }

    .mo-playbook-link:hover,
    .mo-card:hover .mo-playbook-link {
        color: #DDA29E;
    }

    /* 3-Dot Overflow Menu (Admin / services editors only) */
    .mo-card-menu {
        position: relative;
        display: inline-flex;
        align-items: center;
        flex-shrink: 0;
    }

    .mo-menu-trigger {
        width: 28px;
        height: 28px;
        padding: 0;
        border: none;
        border-radius: 8px;
        background: transparent;
        color: rgba(255, 255, 255, 0.45);
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 17px;
        line-height: 1;
        cursor: pointer;
        transition: color 0.14s ease, background 0.14s ease;
    }

    .mo-menu-trigger:hover,
    .mo-card-menu.is-open .mo-menu-trigger {
        color: #ffffff;
        background: rgba(255, 255, 255, 0.06);
    }

    .mo-menu-popover {
        position: absolute;
        bottom: calc(100% + 6px);
        right: 0;
        min-width: 172px;
        background: #1c1416;
        border: 1px solid rgba(221, 162, 158, 0.24);
        border-radius: 12px;
        padding: 5px;
        box-shadow: 0 18px 44px rgba(0, 0, 0, 0.76);
        z-index: 45;
        display: flex;
        flex-direction: column;
        gap: 2px;
    }

    .mo-menu-popover form {
        margin: 0;
        padding: 0;
        display: flex;
    }

    .mo-menu-item {
        width: 100%;
        background: transparent;
        border: none;
        border-radius: 8px;
        padding: 7px 10px;
        color: #e6d6d0;
        font-size: 12.5px;
        font-weight: 500;
        text-align: left;
        display: flex;
        align-items: center;
        gap: 8px;
        cursor: pointer;
        transition: background 0.12s ease, color 0.12s ease;
    }

    .mo-menu-item:hover {
        background: rgba(255, 255, 255, 0.07);
        color: #ffffff;
    }

    .mo-menu-item.is-danger {
        color: #fda4af;
    }

    .mo-menu-item.is-danger:hover {
        background: rgba(251, 113, 133, 0.14);
        color: #fecdd3;
    }

    .mo-menu-divider {
        height: 1px;
        background: rgba(255, 255, 255, 0.06);
        margin: 3px 6px;
    }

    .mo-menu-section-label {
        font-size: 10.5px;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.12em;
        color: rgba(255, 255, 255, 0.38);
        padding: 4px 10px 2px;
    }

    .mo-menu-move-item {
        justify-content: space-between;
        padding: 5.5px 10px;
        font-size: 12px;
    }

    .mo-menu-move-item.is-current,
    .mo-menu-move-item:disabled {
        color: #DDA29E;
        background: rgba(221, 162, 158, 0.08);
        cursor: default;
        opacity: 1;
    }

    .mo-move-check {
        color: #DDA29E;
        font-size: 12px;
        font-weight: 700;
        line-height: 1;
    }

    /* Drawer Buttons & Tab Readiness Indicators */
    .mo-playbook-btn {
        background: linear-gradient(135deg, #d98f83, #c48479);
        border: none;
        color: #1b1315;
        border-radius: 999px;
        padding: 6.5px 15px;
        font-size: 12.5px;
        font-weight: 700;
        display: inline-flex;
        align-items: center;
        gap: 6px;
        cursor: pointer;
    }

    .mo-playbook-btn:hover {
        filter: brightness(1.06);
        color: #1b1315;
    }

    .mo-copy-btn {
        background: rgba(52, 211, 153, 0.12);
        border: 1px solid rgba(52, 211, 153, 0.30);
        color: #6ee7b7;
        border-radius: 999px;
        padding: 5px 10px;
        font-size: 12px;
        font-weight: 600;
        display: inline-flex;
        align-items: center;
        gap: 5px;
        cursor: pointer;
        line-height: 1.25;
        white-space: nowrap;
    }

    .mo-copy-btn:hover {
        background: rgba(52, 211, 153, 0.22);
        color: #a7f3d0;
    }

    .mo-drawer-tab-meta {
        font-size: 10.5px;
        font-weight: 600;
        opacity: 0.65;
        color: inherit;
    }

    .mo-drawer-tab.active .mo-drawer-tab-meta {
        opacity: 0.78;
        color: #1b1315;
    }

    .mo-drawer-tab-dot {
        width: 5px;
        height: 5px;
        border-radius: 50%;
        display: inline-block;
        background: #34d399;
        flex-shrink: 0;
    }

    .mo-drawer-tab.active .mo-drawer-tab-dot {
        background: #1b1315;
    }

    /* Form Controls */
    .mo-input, .mo-select {
        background-color: #130d0f !important;
        border: 1px solid rgba(217, 143, 131, 0.26) !important;
        color: #f8efe6 !important;
        border-radius: 10px !important;
        font-size: 13px;
        color-scheme: dark;
    }

    .mo-select {
        -webkit-appearance: menulist !important;
        -moz-appearance: menulist !important;
        appearance: auto !important;
        background-image: none !important;
        padding: 5px 10px !important;
        white-space: nowrap;
        line-height: 1.35;
    }

    .mo-toolbar .mo-input {
        height: 34px;
    }

    .mo-toolbar-select {
        background-color: #130d0f;
        border: 1px solid rgba(217, 143, 131, 0.26);
        color: #f8efe6;
        border-radius: 10px;
        height: 34px;
        padding: 0 10px;
        font-size: 12.5px;
        font-weight: 500;
        cursor: pointer;
        appearance: auto;
        -webkit-appearance: menulist;
        background-image: none;
        color-scheme: dark;
        white-space: nowrap;
        line-height: 1.35;
    }

    .mo-toolbar-select:focus {
        outline: none;
        border-color: #d98f83;
        box-shadow: 0 0 0 2px rgba(217, 143, 131, 0.18);
    }

    .mo-toolbar-select option {
        background-color: #130d0f;
        color: #f8efe6;
    }

    .mo-select option {
        background-color: #130d0f;
        color: #f8efe6;
    }

    .mo-input:focus, .mo-select:focus {
        border-color: #d98f83 !important;
        box-shadow: 0 0 0 2px rgba(217, 143, 131, 0.18) !important;
    }

    .mo-input.is-field-invalid, .mo-select.is-field-invalid {
        border-color: #fb7185 !important;
        box-shadow: 0 0 0 2px rgba(251, 113, 133, 0.22) !important;
    }

    /* 3-Tab Solid Opaque Modal */
    .mo-modal .modal-content {
        background: #1b1315 !important;
        background-color: #1b1315 !important;
        opacity: 1 !important;
        backdrop-filter: none !important;
        -webkit-backdrop-filter: none !important;
        border: 1px solid rgba(217, 143, 131, 0.34) !important;
        border-radius: 16px;
        box-shadow: 0 24px 64px rgba(0, 0, 0, 0.85) !important;
        color: #f8efe6;
    }

    .mo-modal .modal-header,
    .mo-modal .modal-body,
    .mo-modal .modal-footer {
        background: #1b1315 !important;
        background-color: #1b1315 !important;
    }

    .mo-modal .modal-header {
        border-bottom: 1px solid rgba(255, 255, 255, 0.07);
    }

    .mo-modal .modal-header .btn-close {
        position: static !important;
        transform: none !important;
        margin: 0 0 0 auto !important;
        background-color: transparent !important;
        box-shadow: none !important;
        opacity: 0.78;
    }

    .mo-modal .modal-footer {
        border-top: 1px solid rgba(255, 255, 255, 0.07);
    }

    .mo-step-bar {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 6px;
        padding: 12px 24px;
        background: #150e10 !important;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
    }

    .mo-step-tab {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 6px 12px;
        border-radius: 999px;
        border: 1px solid rgba(255, 255, 255, 0.08);
        background: transparent;
        color: #b8a29a;
        font-size: 12px;
        font-weight: 600;
        white-space: nowrap;
        cursor: pointer;
        transition: all 0.14s ease;
    }

    .mo-footer-ghost-btn {
        background: rgba(255, 255, 255, 0.05) !important;
        border: 1px solid rgba(229, 184, 168, 0.24) !important;
        color: #f2e6e1 !important;
        border-radius: 999px !important;
        font-size: 12.5px;
        font-weight: 600;
        padding: 6px 15px !important;
    }

    .mo-footer-ghost-btn:hover {
        background: rgba(255, 255, 255, 0.11) !important;
        border-color: rgba(229, 184, 168, 0.45) !important;
        color: #ffffff !important;
    }

    .mo-footer-next-btn {
        background: rgba(217, 143, 131, 0.16) !important;
        border: 1px solid rgba(217, 143, 131, 0.42) !important;
        color: #f8efe6 !important;
        border-radius: 999px !important;
        font-size: 12.5px;
        font-weight: 700;
        padding: 6px 16px !important;
    }

    .mo-footer-next-btn:hover {
        background: rgba(217, 143, 131, 0.28) !important;
        border-color: rgba(217, 143, 131, 0.65) !important;
        color: #ffffff !important;
    }

    .mo-step-tab:hover {
        color: #f8efe6;
        border-color: rgba(217, 143, 131, 0.35);
    }

    .mo-step-tab.active {
        background: rgba(217, 143, 131, 0.18);
        border-color: rgba(217, 143, 131, 0.45);
        color: #f8efe6;
    }

    .mo-step-num {
        width: 18px;
        height: 18px;
        border-radius: 50%;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 10.5px;
        font-weight: 700;
        background: rgba(255, 255, 255, 0.08);
        color: inherit;
    }

    .mo-step-tab.active .mo-step-num {
        background: #d98f83;
        color: #1b1315;
    }

    .mo-tab-err-dot {
        width: 7px;
        height: 7px;
        border-radius: 50%;
        background: #fb7185;
        display: inline-block;
    }

    .mo-pillar-hint {
        font-size: 11.5px;
        color: #967f78;
        margin-bottom: 5px;
    }

    .mo-script-textarea {
        font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
        font-size: 12.5px !important;
        line-height: 1.55;
    }

    /* Collapsible Searchable Multi-Service Catalog Picker */
    .mo-svc-picker {
        background: #130d0f;
        border: 1px solid rgba(217, 143, 131, 0.26);
        border-radius: 12px;
        overflow: hidden;
        transition: border-color 0.14s ease;
    }

    .mo-svc-picker.is-open {
        border-color: rgba(217, 143, 131, 0.52);
    }

    .mo-svc-picker.is-field-invalid {
        border-color: rgba(248, 113, 113, 0.72) !important;
        box-shadow: 0 0 0 2px rgba(248, 113, 113, 0.16);
    }

    .mo-picker-sync-preview {
        margin-top: 6px;
        font-size: 11.5px;
        line-height: 1.45;
        color: #b8a29a;
    }

    .mo-picker-sync-preview strong {
        color: #f3d9a4;
        font-weight: 600;
    }

    .mo-svc-selected-strip {
        padding: 8px 12px;
        background: rgba(217, 143, 131, 0.06);
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        display: flex;
        flex-direction: column;
        gap: 6px;
    }

    .mo-svc-pill {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 3px 9px;
        border-radius: 999px;
        background: rgba(217, 143, 131, 0.16);
        border: 1px solid rgba(217, 143, 131, 0.38);
        color: #f8efe6;
        font-size: 11.5px;
        font-weight: 600;
        line-height: 1.25;
    }

    .mo-svc-pill-remove {
        background: transparent;
        border: none;
        color: #f3c4bd;
        padding: 0;
        line-height: 1;
        font-size: 14px;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
    }

    .mo-svc-pill-remove:hover {
        color: #ffffff;
    }

    .mo-svc-search-bar {
        display: flex;
        align-items: center;
        gap: 8px;
        padding: 8px 12px;
        background: #100a0c;
        cursor: text;
    }

    .mo-svc-picker.is-open .mo-svc-search-bar {
        border-bottom: 1px solid rgba(255, 255, 255, 0.07);
    }

    .mo-svc-search-input {
        background: transparent !important;
        border: none !important;
        box-shadow: none !important;
        color: #f8efe6 !important;
        font-size: 12.5px;
        width: 100%;
        padding: 2px 0;
        outline: none;
    }

    .mo-svc-search-input::placeholder {
        color: #8f7a73;
    }

    .mo-svc-search-clear {
        background: rgba(255, 255, 255, 0.07);
        border: none;
        color: #cbb8b0;
        width: 20px;
        height: 20px;
        border-radius: 50%;
        font-size: 13px;
        line-height: 1;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        flex-shrink: 0;
    }

    .mo-svc-search-clear:hover {
        background: rgba(217, 143, 131, 0.24);
        color: #ffffff;
    }

    .mo-svc-toggle-btn {
        background: rgba(255, 255, 255, 0.04);
        border: 1px solid rgba(255, 255, 255, 0.09);
        color: #cbb8b0;
        width: 24px;
        height: 24px;
        border-radius: 7px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 14px;
        line-height: 1;
        cursor: pointer;
        flex-shrink: 0;
        transition: all 0.14s ease;
    }

    .mo-svc-toggle-btn:hover {
        background: rgba(217, 143, 131, 0.16);
        border-color: rgba(217, 143, 131, 0.36);
        color: #f8efe6;
    }

    .mo-svc-picker.is-open .mo-svc-toggle-btn i {
        transform: rotate(180deg);
    }

    .mo-svc-toggle-btn i {
        transition: transform 0.14s ease;
    }

    .mo-svc-list {
        max-height: 224px;
        overflow-y: auto;
    }

    .mo-svc-dropdown-footer {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        padding: 8px 12px;
        background: #171012;
        border-top: 1px solid rgba(255, 255, 255, 0.07);
    }

    .mo-svc-done-btn {
        background: rgba(217, 143, 131, 0.20);
        border: 1px solid rgba(217, 143, 131, 0.45);
        color: #f8efe6;
        border-radius: 999px;
        padding: 4px 14px;
        font-size: 12px;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
        cursor: pointer;
        transition: all 0.14s ease;
    }

    .mo-svc-done-btn:hover {
        background: rgba(217, 143, 131, 0.34);
        border-color: rgba(217, 143, 131, 0.68);
        color: #ffffff;
    }

    .mo-svc-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        padding: 8px 12px;
        margin: 0;
        cursor: pointer;
        border-bottom: 1px solid rgba(255, 255, 255, 0.04);
        transition: background 0.12s ease;
    }

    .mo-svc-row:last-child {
        border-bottom: none;
    }

    .mo-svc-row:hover {
        background: rgba(217, 143, 131, 0.08);
    }

    .mo-svc-row.is-selected {
        background: rgba(217, 143, 131, 0.14);
    }

    .mo-svc-checkbox {
        accent-color: #d98f83;
        width: 15px;
        height: 15px;
        cursor: pointer;
        flex-shrink: 0;
    }

    /* Minimizable T&Cs Information Callout Bar + Quick-Insert Chips */
    .mo-tcs-callout {
        background: rgba(255, 255, 255, 0.03);
        border: 1px solid rgba(221, 162, 158, 0.25);
        border-radius: 10px;
        padding: 11px 14px;
        margin-bottom: 10px;
        transition: padding 0.14s ease, border-color 0.14s ease;
    }

    .mo-tcs-callout.is-minimized {
        padding: 8px 12px;
        border-color: rgba(221, 162, 158, 0.18);
    }

    .mo-tcs-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        cursor: pointer;
        user-select: none;
    }

    .mo-tcs-toggle-pill {
        display: inline-flex;
        align-items: center;
        gap: 3px;
        font-size: 11px;
        font-weight: 600;
        color: #d9a79f;
        background: rgba(221, 162, 158, 0.08);
        border: 1px solid rgba(221, 162, 158, 0.22);
        border-radius: 999px;
        padding: 2px 9px;
        flex-shrink: 0;
        transition: all 0.14s ease;
    }

    .mo-tcs-header:hover .mo-tcs-toggle-pill {
        background: rgba(221, 162, 158, 0.18);
        color: #f8efe6;
    }

    .mo-tcs-chip {
        background: rgba(221, 162, 158, 0.10);
        border: 1px solid rgba(221, 162, 158, 0.30);
        color: #f3d9a4;
        border-radius: 999px;
        padding: 3px 10px;
        font-size: 11.5px;
        font-weight: 600;
        cursor: pointer;
        transition: all 0.14s ease;
    }

    .mo-tcs-chip:hover {
        background: rgba(221, 162, 158, 0.22);
        border-color: rgba(221, 162, 158, 0.55);
        color: #ffffff;
    }

    /* Executive Offer Playbook Slide-Over Drawer */
    .mo-drawer-backdrop {
        position: fixed;
        inset: 0;
        background: rgba(7, 4, 5, 0.72);
        z-index: 1075;
        opacity: 0;
        pointer-events: none;
        transition: opacity 0.2s ease;
    }

    .mo-drawer-backdrop.is-open {
        opacity: 1;
        pointer-events: auto;
    }

    .mo-drawer {
        position: fixed;
        top: 0;
        right: 0;
        bottom: 0;
        width: min(100vw, 512px);
        background: #171012;
        border-left: 1px solid rgba(229, 184, 168, 0.20);
        box-shadow: -20px 0 60px rgba(0, 0, 0, 0.75);
        z-index: 1080;
        display: flex;
        flex-direction: column;
        transform: translateX(102%);
        transition: transform 0.22s cubic-bezier(0.22, 1, 0.36, 1);
        color: #f8efe6;
    }

    .mo-drawer.is-open {
        transform: translateX(0);
    }

    .mo-drawer-head {
        padding: 14px 20px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.07);
        background: #1c1316;
        flex-shrink: 0;
    }

    .mo-drawer-title {
        color: #f8efe6;
        font-size: 16px;
        font-weight: 600;
        line-height: 1.35;
        margin: 0;
    }

    .mo-drawer-price {
        color: #f3d9a4;
        font-size: 16px;
        font-weight: 600;
        line-height: 1.3;
        white-space: nowrap;
    }

    .mo-drawer-meta {
        margin-top: 6px;
        font-size: 11px;
        line-height: 1.4;
        color: rgba(255, 255, 255, 0.50);
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 5px;
    }

    .mo-drawer-icon-btn {
        width: 28px;
        height: 28px;
        padding: 0;
        border-radius: 8px;
        border: 1px solid rgba(255, 255, 255, 0.10);
        background: rgba(255, 255, 255, 0.03);
        color: rgba(255, 255, 255, 0.72);
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 13px;
        line-height: 1;
        cursor: pointer;
        flex-shrink: 0;
        transition: all 0.14s ease;
    }

    .mo-drawer-icon-btn:hover {
        color: #ffffff;
        background: rgba(255, 255, 255, 0.08);
        border-color: rgba(221, 162, 158, 0.40);
    }

    .mo-drawer-icon-btn.is-edit {
        color: #f3d9a4;
        border-color: rgba(243, 217, 164, 0.24);
    }

    .mo-drawer-icon-btn.is-edit:hover {
        background: rgba(243, 217, 164, 0.12);
        border-color: rgba(243, 217, 164, 0.45);
        color: #fce7bc;
    }

    .mo-drawer-icon-btn.is-danger {
        color: rgba(248, 165, 165, 0.78);
        border-color: rgba(248, 113, 113, 0.22);
    }

    .mo-drawer-icon-btn.is-danger:hover {
        background: rgba(248, 113, 113, 0.14);
        border-color: rgba(248, 113, 113, 0.46);
        color: #fca5a5;
    }

    .mo-drawer-tabs {
        display: flex;
        align-items: center;
        gap: 4px;
        padding: 8px 20px;
        background: #130d0f;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        overflow-x: auto;
        scrollbar-width: none;
        flex-shrink: 0;
    }

    .mo-drawer-tabs::-webkit-scrollbar {
        display: none;
    }

    .mo-drawer-tab {
        border: 1px solid rgba(255, 255, 255, 0.08);
        background: transparent;
        color: rgba(255, 255, 255, 0.62);
        border-radius: 999px;
        padding: 5px 10px;
        font-size: 12px;
        font-weight: 600;
        line-height: 1.25;
        white-space: nowrap;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        gap: 5px;
        flex-shrink: 0;
        transition: all 0.14s ease;
    }

    .mo-drawer-tab:hover {
        color: #f8efe6;
        border-color: rgba(221, 162, 158, 0.34);
    }

    .mo-drawer-tab.active {
        background: linear-gradient(135deg, #d98f83, #c48479);
        border-color: transparent;
        color: #1b1315;
        font-weight: 700;
    }

    .mo-drawer-body {
        padding: 16px 20px 24px;
        overflow-y: auto;
        flex: 1 1 auto;
    }

    .mo-pillar-row {
        padding: 10px 0;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
    }

    .mo-pillar-row:first-child {
        padding-top: 0;
    }

    .mo-pillar-row:last-child {
        border-bottom: none;
        padding-bottom: 0;
    }

    .mo-pillar-head {
        display: flex;
        align-items: center;
        gap: 8px;
    }

    .mo-pillar-circle {
        width: 20px;
        height: 20px;
        border-radius: 50%;
        background: rgba(217, 143, 131, 0.15);
        border: 1px solid rgba(217, 143, 131, 0.36);
        color: #f3d9a4;
        font-size: 11px;
        font-weight: 700;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
    }

    .mo-pillar-title {
        font-size: 12px;
        font-weight: 600;
        color: rgba(255, 255, 255, 0.90);
        line-height: 1.3;
    }

    .mo-pillar-text {
        margin-top: 4px;
        padding-left: 28px;
        font-size: 13px;
        line-height: 1.55;
        color: rgba(255, 255, 255, 0.75);
        white-space: pre-line;
    }

    .mo-pillar-text.is-empty {
        color: rgba(255, 255, 255, 0.35);
    }

    .mo-script-box {
        background: #110b0d;
        border: 1px solid rgba(229, 184, 168, 0.14);
        border-radius: 10px;
        padding: 14px;
        font-size: 13px;
        line-height: 1.55;
        color: rgba(255, 255, 255, 0.82);
        white-space: pre-wrap;
        word-break: break-word;
    }

    .mo-toast {
        position: fixed;
        top: 22px;
        right: 24px;
        z-index: 1110;
        background: #1b1315;
        border: 1px solid rgba(110, 231, 183, 0.44);
        color: #6ee7b7;
        border-radius: 12px;
        padding: 10px 16px;
        font-size: 13px;
        font-weight: 600;
        box-shadow: 0 18px 46px rgba(0, 0, 0, 0.65);
        display: flex;
        align-items: center;
        gap: 8px;
    }

    /* Graphic Post Ghost Button, Lightbox, Drawer Tab & Modal Dropzone */
    .mo-ghost-graphic-btn:hover {
        color: #DDA29E;
    }

    .mo-lightbox {
        position: fixed;
        inset: 0;
        z-index: 1095;
        background: rgba(8, 6, 7, 0.88);
        backdrop-filter: blur(8px);
        -webkit-backdrop-filter: blur(8px);
        display: flex;
        align-items: center;
        justify-content: center;
        padding: 20px;
        opacity: 0;
        pointer-events: none;
        transition: opacity 0.18s ease;
    }

    .mo-lightbox.is-open {
        opacity: 1;
        pointer-events: auto;
    }

    .mo-lightbox-panel {
        width: min(94vw, 900px);
        max-height: 94vh;
        background: #150f11;
        border: 1px solid rgba(255, 255, 255, 0.10);
        border-radius: 18px;
        box-shadow: 0 28px 80px rgba(0, 0, 0, 0.78);
        display: flex;
        flex-direction: column;
        overflow: hidden;
        color: #f8efe6;
    }

    .mo-lightbox-head {
        padding: 16px 22px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.07);
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 16px;
        background: #1a1214;
    }

    .mo-lightbox-body {
        padding: 20px 22px;
        display: flex;
        align-items: center;
        justify-content: center;
        background: #0d090a;
        overflow: auto;
        flex: 1 1 auto;
    }

    .mo-lightbox-img {
        max-height: 72vh;
        max-width: 100%;
        width: auto;
        height: auto;
        object-fit: contain;
        border-radius: 12px;
        border: 1px solid rgba(255, 255, 255, 0.10);
        display: block;
        margin: 0 auto;
        background: #140e10;
    }

    .mo-lightbox-foot {
        padding: 14px 22px;
        border-top: 1px solid rgba(255, 255, 255, 0.07);
        background: #181113;
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 10px;
    }

    .mo-graphic-btn {
        background: rgba(255, 255, 255, 0.04);
        border: 1px solid rgba(255, 255, 255, 0.12);
        color: #efe4de;
        border-radius: 999px;
        padding: 5px 10px;
        font-size: 12px;
        font-weight: 600;
        line-height: 1.25;
        display: inline-flex;
        align-items: center;
        gap: 5px;
        cursor: pointer;
        text-decoration: none;
        white-space: nowrap;
        transition: all 0.14s ease;
    }

    .mo-graphic-btn:hover {
        border-color: rgba(221, 162, 158, 0.45);
        color: #ffffff;
        background: rgba(221, 162, 158, 0.10);
    }

    .mo-graphic-btn.is-primary {
        background: linear-gradient(135deg, #d98f83, #c48479);
        border-color: transparent;
        color: #1b1315;
    }

    .mo-graphic-btn.is-primary:hover {
        filter: brightness(1.06);
        color: #1b1315;
    }

    .mo-graphic-btn.is-danger {
        color: #fda4af;
        border-color: rgba(251, 113, 133, 0.24);
    }

    .mo-graphic-btn.is-danger:hover {
        background: rgba(251, 113, 133, 0.12);
        border-color: rgba(251, 113, 133, 0.45);
        color: #fecdd3;
    }

    .mo-graphic-preview-wrap {
        position: relative;
        border-radius: 12px;
        border: 1px solid rgba(255, 255, 255, 0.10);
        background: #0f0a0c;
        padding: 12px;
        text-align: center;
        cursor: zoom-in;
        transition: border-color 0.16s ease;
    }

    .mo-graphic-preview-wrap:hover {
        border-color: rgba(221, 162, 158, 0.42);
    }

    .mo-graphic-preview-img {
        max-height: 45vh;
        max-width: 100%;
        width: auto;
        height: auto;
        object-fit: contain;
        border-radius: 9px;
        display: block;
        margin: 0 auto;
    }

    .mo-graphic-preview-hint {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        margin-top: 8px;
        font-size: 11px;
        color: rgba(255, 255, 255, 0.48);
    }

    .mo-graphic-dropzone {
        border: 1px dashed rgba(221, 162, 158, 0.30);
        border-radius: 12px;
        background: rgba(255, 255, 255, 0.02);
        padding: 16px 18px;
        text-align: center;
        cursor: pointer;
        transition: border-color 0.15s ease, background 0.15s ease;
    }

    .mo-graphic-dropzone:hover,
    .mo-graphic-dropzone.is-dragover {
        border-color: rgba(221, 162, 158, 0.72);
        background: rgba(221, 162, 158, 0.07);
    }

    .mo-modal-graphic-card {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        padding: 10px 12px;
        border-radius: 12px;
        background: rgba(255, 255, 255, 0.03);
        border: 1px solid rgba(255, 255, 255, 0.10);
    }

    .mo-modal-graphic-thumb {
        width: 54px;
        height: 54px;
        border-radius: 9px;
        object-fit: cover;
        border: 1px solid rgba(255, 255, 255, 0.12);
        background: #0f0a0c;
        flex-shrink: 0;
    }

    /* Minimalist View Toggle (Cards | Plan Board) */
    .mo-view-toggle {
        display: inline-flex;
        align-items: center;
        padding: 2px;
        border-radius: 999px;
        background: rgba(16, 10, 12, 0.78);
        border: 1px solid rgba(229, 184, 168, 0.18);
        gap: 2px;
    }

    .mo-view-btn {
        border: none;
        background: transparent;
        color: #b8a29a;
        border-radius: 999px;
        padding: 4px 12px;
        font-size: 12px;
        font-weight: 600;
        display: inline-flex;
        align-items: center;
        gap: 5px;
        cursor: pointer;
        transition: all 0.14s ease;
        white-space: nowrap;
    }

    .mo-view-btn:hover {
        color: #f8efe6;
    }

    .mo-view-btn.active {
        background: rgba(217, 143, 131, 0.20);
        color: #f8efe6;
        box-shadow: inset 0 0 0 1px rgba(217, 143, 131, 0.36);
    }

    /* Subtle High-Signal Card Cues */
    .mo-hero-tag {
        display: inline-flex;
        align-items: center;
        padding: 1px 7px;
        border-radius: 999px;
        font-size: 10.5px;
        font-weight: 600;
        color: #e8b0a6;
        background: rgba(217, 143, 131, 0.14);
        border: 1px solid rgba(217, 143, 131, 0.30);
        white-space: nowrap;
    }

    .mo-flyer-fix-cue {
        display: inline-flex;
        align-items: center;
        gap: 4px;
        font-size: 10.5px;
        font-weight: 600;
        color: #f5c36c;
        white-space: nowrap;
    }

    .mo-flyer-fix-cue::before {
        content: '';
        width: 5px;
        height: 5px;
        border-radius: 50%;
        background: #fbbf24;
        display: inline-block;
    }

    /* Plan Board — Calm 4-Metric KPI Strip & Minimalist 5-Column Hairline Table */
    .mo-plan-metrics {
        display: grid;
        grid-template-columns: repeat(4, minmax(0, 1fr));
        background: linear-gradient(180deg, rgba(31, 21, 24, 0.88) 0%, rgba(20, 14, 16, 0.94) 100%);
        border: 1px solid rgba(229, 184, 168, 0.13);
        border-radius: 16px;
        margin-bottom: 22px;
        overflow: hidden;
    }

    .mo-plan-metric-cell {
        padding: 18px 22px;
        border-right: 1px solid rgba(255, 255, 255, 0.055);
        min-width: 0;
    }

    .mo-plan-metric-cell:last-child {
        border-right: none;
    }

    .mo-plan-metric-label {
        font-size: 10.5px;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.12em;
        color: rgba(255, 255, 255, 0.42);
        margin-bottom: 6px;
    }

    .mo-plan-metric-value {
        font-size: 22px;
        font-weight: 600;
        color: #f8efe6;
        line-height: 1.15;
        letter-spacing: -0.02em;
    }

    .mo-plan-metric-sub {
        font-size: 11.5px;
        color: #a8938b;
        margin-top: 5px;
        line-height: 1.35;
    }

    @media (max-width: 991.98px) {
        .mo-plan-metrics {
            grid-template-columns: repeat(2, minmax(0, 1fr));
        }
        .mo-plan-metric-cell {
            padding: 14px 16px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.055);
        }
        .mo-plan-metric-sub {
            font-size: 11px;
            word-break: break-word;
        }
        .mo-plan-metric-cell:nth-child(2n) {
            border-right: none;
        }
        .mo-plan-metric-cell:nth-last-child(-n+2) {
            border-bottom: none;
        }
    }

    .mo-plan-table-wrap {
        background: rgba(21, 15, 17, 0.86);
        border: 1px solid rgba(229, 184, 168, 0.12);
        border-radius: 16px;
        overflow-x: auto;
    }

    .mo-plan-table {
        width: 100%;
        border-collapse: collapse;
        min-width: 960px;
    }

    .mo-plan-table thead th {
        padding: 14px 18px;
        font-size: 10px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.13em;
        color: rgba(255, 255, 255, 0.38);
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        white-space: nowrap;
        text-align: left;
    }

    .mo-plan-table tbody tr {
        border-bottom: 1px solid rgba(255, 255, 255, 0.055);
        transition: background 0.14s ease;
    }

    .mo-plan-table tbody tr:last-child {
        border-bottom: none;
    }

    .mo-plan-table tbody tr:hover {
        background: rgba(229, 184, 168, 0.032);
    }

    .mo-plan-table tbody td {
        padding: 17px 18px;
        vertical-align: middle;
        color: #f8efe6;
        font-size: 12.5px;
    }

    .mo-plan-offer-title {
        font-size: 13.5px;
        font-weight: 600;
        color: #f8efe6;
        background: transparent;
        border: none;
        padding: 0;
        text-align: left;
        cursor: pointer;
        line-height: 1.35;
        transition: color 0.14s ease;
    }

    .mo-plan-offer-title:hover {
        color: #e5b8a8;
    }

    .mo-plan-price-tag {
        font-size: 12.5px;
        font-weight: 600;
        color: #f3d9a4;
        white-space: nowrap;
        flex-shrink: 0;
    }

    .mo-plan-role-sub {
        font-size: 11.5px;
        color: #99837b;
        margin-top: 4px;
        line-height: 1.35;
    }

    /* Multi-Select Channel Chips & Floating Popover */
    .mo-ch-trigger {
        display: inline-flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 5px;
        padding: 4px 8px 4px 4px;
        margin: -4px 0 -4px -4px;
        border-radius: 11px;
        border: 1px solid transparent;
        background: transparent;
        cursor: pointer;
        text-align: left;
        max-width: 100%;
        transition: background 0.14s ease, border-color 0.14s ease;
    }

    .mo-ch-trigger:hover,
    .mo-ch-trigger.is-open {
        background: rgba(255, 255, 255, 0.04);
        border-color: rgba(229, 184, 168, 0.22);
    }

    .mo-ch-pill {
        display: inline-flex;
        align-items: center;
        padding: 2px 9px;
        border-radius: 999px;
        font-size: 11px;
        font-weight: 600;
        line-height: 1.45;
        white-space: nowrap;
        border: 1px solid rgba(255, 255, 255, 0.10);
        background: rgba(255, 255, 255, 0.045);
        color: #d8c8c2;
    }

    .mo-ch-pill.is-paid {
        color: #f2b7ad;
        background: rgba(217, 143, 131, 0.14);
        border-color: rgba(217, 143, 131, 0.30);
    }

    .mo-ch-pill.is-organic {
        color: #86e8be;
        background: rgba(52, 211, 153, 0.10);
        border-color: rgba(52, 211, 153, 0.24);
    }

    .mo-ch-pill.is-stories {
        color: #f3d9a4;
        background: rgba(212, 163, 115, 0.12);
        border-color: rgba(212, 163, 115, 0.26);
    }

    .mo-ch-pill.is-social {
        color: #d6b8e0;
        background: rgba(185, 142, 163, 0.14);
        border-color: rgba(185, 142, 163, 0.28);
    }

    .mo-ch-caret {
        font-size: 13px;
        color: rgba(255, 255, 255, 0.35);
        margin-left: 2px;
        transition: color 0.14s ease;
    }

    .mo-ch-trigger:hover .mo-ch-caret,
    .mo-ch-trigger.is-open .mo-ch-caret {
        color: #e5b8a8;
    }

    .mo-ch-popover {
        position: fixed;
        z-index: 1090;
        min-width: 224px;
        padding: 8px;
        border-radius: 13px;
        background: #1b1215;
        border: 1px solid rgba(229, 184, 168, 0.24);
        box-shadow: 0 20px 48px rgba(0, 0, 0, 0.68);
    }

    .mo-ch-popover-title {
        font-size: 10px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.11em;
        color: rgba(255, 255, 255, 0.42);
        padding: 3px 8px 6px;
    }

    .mo-ch-option {
        display: flex;
        align-items: center;
        gap: 9px;
        padding: 7px 9px;
        border-radius: 8px;
        cursor: pointer;
        font-size: 12.5px;
        font-weight: 500;
        color: #f2e6e1;
        margin: 0;
        user-select: none;
        transition: background 0.12s ease;
    }

    .mo-ch-option:hover {
        background: rgba(229, 184, 168, 0.09);
    }

    .mo-ch-option input[type="checkbox"] {
        accent-color: #d98f83;
        width: 14px;
        height: 14px;
        cursor: pointer;
        flex-shrink: 0;
    }

    /* Quiet Low-Contrast Inline Pill Selects */
    .mo-plan-inline-select {
        background-color: rgba(255, 255, 255, 0.035);
        border: 1px solid rgba(255, 255, 255, 0.085);
        color: #e6d7d1;
        border-radius: 999px;
        padding: 3px 10px;
        font-size: 11.5px;
        font-weight: 600;
        cursor: pointer;
        appearance: auto;
        -webkit-appearance: menulist;
        background-image: none;
        color-scheme: dark;
        white-space: nowrap;
        line-height: 1.4;
        transition: background-color 0.14s ease, border-color 0.14s ease;
    }

    .mo-plan-inline-select:hover {
        background-color: rgba(255, 255, 255, 0.065);
        border-color: rgba(229, 184, 168, 0.28);
    }

    .mo-plan-inline-select:focus {
        outline: none;
        border-color: #d98f83;
    }

    .mo-plan-inline-select option {
        background-color: #161012;
        color: #f8efe6;
    }

    .mo-plan-inline-select.is-emerald {
        background-color: rgba(52, 211, 153, 0.08);
        border-color: rgba(52, 211, 153, 0.24);
        color: #7ee8be;
    }

    .mo-plan-inline-select.is-amber {
        background-color: rgba(245, 158, 11, 0.08);
        border-color: rgba(245, 158, 11, 0.26);
        color: #f5c36c;
    }

    .mo-plan-inline-select.is-rose {
        background-color: rgba(217, 143, 131, 0.10);
        border-color: rgba(217, 143, 131, 0.30);
        color: #f3b8ae;
    }

    .mo-plan-inline-select.is-muted {
        color: #99837b;
    }

    .mo-plan-pillar-pill {
        display: inline-flex;
        align-items: center;
        padding: 3px 8px;
        border-radius: 999px;
        font-size: 11px;
        font-weight: 600;
        color: #7ee8be;
        background: rgba(52, 211, 153, 0.09);
        border: 1px solid rgba(52, 211, 153, 0.20);
        white-space: nowrap;
    }

    .mo-plan-playbook-link {
        border: none;
        background: transparent;
        padding: 0;
        margin-top: 6px;
        color: #c9a79d;
        font-size: 11.5px;
        font-weight: 600;
        display: inline-flex;
        align-items: center;
        gap: 3px;
        cursor: pointer;
        transition: color 0.14s ease;
    }

    .mo-plan-playbook-link:hover {
        color: #f8efe6;
    }

    /* Sleek Uncapped Inline Pill Steppers + Videos & Ads Status Controls */
    .mo-plan-stepper-row {
        display: flex;
        align-items: center;
        gap: 6px;
        margin-bottom: 7px;
        flex-wrap: nowrap;
    }

    .mo-plan-stepper-row:last-child {
        margin-bottom: 0;
    }

    .mo-plan-stepper-label {
        font-size: 10.5px;
        font-weight: 600;
        color: #8f7a73;
        width: 24px;
        flex-shrink: 0;
    }

    .mo-plan-stepper-row .mo-plan-inline-select {
        padding: 2.5px 7px;
        font-size: 11px;
        min-width: 86px;
    }

    .mo-stepper-group {
        display: inline-flex;
        align-items: center;
        border: 1px solid rgba(255, 255, 255, 0.085);
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.03);
        overflow: hidden;
        flex-shrink: 0;
        transition: border-color 0.14s ease, background 0.14s ease, opacity 0.14s ease;
    }

    .mo-stepper-group.is-disabled {
        opacity: 0.34;
        pointer-events: none;
    }

    .mo-shared-quota-pill {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 4px 10px;
        border-radius: 999px;
        font-size: 11px;
        font-weight: 600;
        color: #b8a29a;
        background: rgba(255, 255, 255, 0.035);
        border: 1px solid rgba(229, 184, 168, 0.16);
        white-space: nowrap;
    }

    .mo-shared-quota-pill i {
        color: #d98f83;
        font-size: 12.5px;
    }

    .mo-asset-note-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 21px;
        height: 21px;
        padding: 0;
        border-radius: 999px;
        border: 1px solid rgba(255, 255, 255, 0.08);
        background: rgba(255, 255, 255, 0.025);
        color: rgba(255, 255, 255, 0.36);
        font-size: 12px;
        line-height: 1;
        cursor: pointer;
        flex-shrink: 0;
        transition: background 0.14s ease, border-color 0.14s ease, color 0.14s ease;
    }

    .mo-asset-note-btn:hover,
    .mo-asset-note-btn.is-open {
        color: #f8efe6;
        background: rgba(229, 184, 168, 0.10);
        border-color: rgba(229, 184, 168, 0.36);
    }

    .mo-asset-note-btn.is-active {
        border-color: rgba(245, 158, 11, 0.34);
        background: rgba(245, 158, 11, 0.12);
        color: #f5c36c;
    }

    .mo-asset-note-btn.is-active:hover,
    .mo-asset-note-btn.is-active.is-open {
        background: rgba(245, 158, 11, 0.22);
        border-color: rgba(245, 158, 11, 0.58);
        color: #fcd34d;
    }

    .mo-note-popover {
        position: fixed;
        z-index: 1092;
        width: min(296px, calc(100vw - 24px));
        padding: 12px 13px;
        border-radius: 13px;
        background: #1b1215;
        border: 1px solid rgba(229, 184, 168, 0.24);
        box-shadow: 0 20px 48px rgba(0, 0, 0, 0.74);
        color: #f8efe6;
    }

    .mo-note-popover-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        margin-bottom: 8px;
    }

    .mo-note-popover-title {
        font-size: 10.5px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.11em;
        color: #e5b8a8;
    }

    .mo-note-popover-actions {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        margin-top: 9px;
    }

    .mo-drawer-asset-row {
        padding: 11px 0;
        border-bottom: 1px solid rgba(255, 255, 255, 0.055);
    }

    .mo-drawer-asset-row:first-child {
        padding-top: 2px;
    }

    .mo-drawer-asset-row:last-child {
        border-bottom: none;
        padding-bottom: 0;
    }

    .mo-drawer-asset-top {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        flex-wrap: wrap;
    }

    .mo-drawer-asset-label {
        font-size: 12.5px;
        font-weight: 600;
        color: #f8efe6;
    }

    .mo-drawer-asset-note-row {
        display: flex;
        align-items: center;
        gap: 6px;
        margin-top: 7px;
    }

    .mo-drawer-asset-note-input {
        font-size: 12px !important;
        padding: 5px 10px !important;
        border-radius: 9px !important;
        background: rgba(16, 10, 12, 0.85) !important;
        border: 1px solid rgba(255, 255, 255, 0.085) !important;
        color: #f3e4dd !important;
    }

    .mo-drawer-asset-note-input:focus {
        border-color: rgba(217, 143, 131, 0.55) !important;
        box-shadow: none !important;
    }

    .mo-stepper-group:hover {
        border-color: rgba(229, 184, 168, 0.24);
        background: rgba(255, 255, 255, 0.05);
    }

    .mo-stepper-btn {
        width: 24px;
        height: 22px;
        border: none;
        background: transparent;
        color: #d9a79f;
        font-size: 13px;
        font-weight: 600;
        line-height: 1;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        transition: background 0.12s ease, color 0.12s ease;
    }

    .mo-stepper-btn:hover:not(:disabled) {
        background: rgba(217, 143, 131, 0.18);
        color: #ffffff;
    }

    .mo-stepper-btn:disabled {
        opacity: 0.26;
        cursor: default;
    }

    .mo-stepper-val {
        min-width: 24px;
        text-align: center;
        font-size: 12px;
        font-weight: 600;
        color: #f8efe6;
        padding: 0 3px;
    }

    /* Soft Graphic Post Cell Controls & Discreet Audit Indicator */
    .mo-gp-status-row {
        display: flex;
        align-items: center;
        gap: 6px;
        flex-wrap: nowrap;
    }

    .mo-gp-note-indicator {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 20px;
        height: 20px;
        border-radius: 999px;
        border: 1px solid rgba(245, 158, 11, 0.30);
        background: rgba(245, 158, 11, 0.10);
        color: #f5c36c;
        font-size: 12px;
        cursor: help;
        flex-shrink: 0;
        transition: background 0.14s ease, border-color 0.14s ease;
    }

    .mo-gp-note-indicator:hover {
        background: rgba(245, 158, 11, 0.20);
        border-color: rgba(245, 158, 11, 0.55);
    }

    .mo-flyer-chip-row {
        display: flex;
        align-items: center;
        gap: 5px;
        margin-top: 7px;
        flex-wrap: nowrap;
    }

    .mo-flyer-upload-btn {
        border: 1px solid rgba(255, 255, 255, 0.08);
        background: rgba(255, 255, 255, 0.03);
        color: #cbb2a9;
        border-radius: 999px;
        padding: 3px 10px;
        font-size: 11px;
        font-weight: 600;
        display: inline-flex;
        align-items: center;
        gap: 4px;
        cursor: pointer;
        white-space: nowrap;
        transition: all 0.14s ease;
    }

    .mo-flyer-upload-btn:hover {
        border-color: rgba(229, 184, 168, 0.36);
        background: rgba(217, 143, 131, 0.10);
        color: #f8efe6;
    }

    .mo-flyer-chip {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 2px 9px 2px 4px;
        border-radius: 999px;
        background: rgba(255, 255, 255, 0.04);
        border: 1px solid rgba(229, 184, 168, 0.18);
        color: #f8efe6;
        font-size: 11px;
        font-weight: 500;
        max-width: 142px;
        cursor: pointer;
        transition: border-color 0.14s ease, background 0.14s ease;
    }

    .mo-flyer-chip:hover {
        border-color: rgba(217, 143, 131, 0.45);
        background: rgba(255, 255, 255, 0.065);
    }

    .mo-flyer-chip-thumb {
        width: 18px;
        height: 18px;
        border-radius: 999px;
        object-fit: cover;
        flex-shrink: 0;
    }

    .mo-flyer-chip-pdf {
        font-size: 9px;
        font-weight: 700;
        padding: 1px 5px;
        border-radius: 999px;
        background: rgba(217, 143, 131, 0.18);
        color: #f3c4bd;
        flex-shrink: 0;
    }

    .mo-flyer-chip-name {
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
    }

    .mo-flyer-mini-action {
        width: 22px;
        height: 22px;
        border-radius: 999px;
        border: 1px solid transparent;
        background: rgba(255, 255, 255, 0.03);
        color: #a8938b;
        font-size: 12px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        cursor: pointer;
        flex-shrink: 0;
        transition: all 0.14s ease;
    }

    .mo-flyer-mini-action:hover {
        color: #ffffff;
        background: rgba(255, 255, 255, 0.08);
        border-color: rgba(229, 184, 168, 0.30);
    }

    .mo-flyer-mini-action.is-danger:hover {
        color: #fda4af;
        border-color: rgba(251, 113, 133, 0.36);
    }

    /* 2-Tab Underline Primary Switcher & Offer Details Tab in Side Drawer */
    .mo-drawer-primary-tabs {
        display: flex;
        align-items: center;
        gap: 22px;
        padding: 0 20px;
        background: #171012;
        border-bottom: 1px solid rgba(255, 255, 255, 0.07);
        flex-shrink: 0;
    }

    .mo-drawer-primary-tab {
        position: relative;
        background: transparent;
        border: none;
        padding: 12px 2px;
        color: rgba(255, 255, 255, 0.54);
        font-size: 13px;
        font-weight: 600;
        cursor: pointer;
        transition: color 0.14s ease;
    }

    .mo-drawer-primary-tab:hover {
        color: #f8efe6;
    }

    .mo-drawer-primary-tab.active {
        color: #f8efe6;
    }

    .mo-drawer-primary-tab.active::after {
        content: '';
        position: absolute;
        left: 0;
        right: 0;
        bottom: -1px;
        height: 2px;
        background: #d98f83;
        border-radius: 2px;
    }

    .mo-drawer-section-divider {
        margin-top: 18px;
        padding-top: 16px;
        border-top: 1px solid rgba(255, 255, 255, 0.065);
    }

    .mo-drawer-eyebrow {
        font-size: 10.5px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.11em;
        color: rgba(255, 255, 255, 0.44);
        margin-bottom: 10px;
    }

    .mo-details-service-row {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 10px;
        padding: 9px 0;
        border-bottom: 1px solid rgba(255, 255, 255, 0.05);
        font-size: 13px;
        color: rgba(255, 255, 255, 0.86);
    }

    .mo-details-service-row:last-child {
        border-bottom: none;
        padding-bottom: 2px;
    }

    .mo-tier-drawer-row {
        padding: 10px 0;
        border-bottom: 1px solid rgba(255, 255, 255, 0.055);
    }

    .mo-tier-drawer-row:last-child {
        border-bottom: none;
        padding-bottom: 2px;
    }

    .mo-tier-drawer-head {
        display: flex;
        align-items: baseline;
        justify-content: space-between;
        gap: 12px;
    }

    .mo-tier-drawer-name {
        font-size: 13px;
        font-weight: 600;
        color: #f8efe6;
        line-height: 1.35;
    }

    .mo-tier-drawer-price {
        font-size: 13px;
        font-weight: 600;
        color: #f3d9a4;
        white-space: nowrap;
        flex-shrink: 0;
    }

    .mo-tier-drawer-meta {
        margin-top: 3px;
        font-size: 11.5px;
        line-height: 1.45;
        color: rgba(255, 255, 255, 0.56);
    }

    .mo-tier-drawer-free {
        color: #6ee7b7;
        font-weight: 500;
    }

    /* Minimalist Hairline Collapsible Drawer List (>3 items) */
    .mo-collapsible-extra {
        display: grid;
        grid-template-rows: 0fr;
        opacity: 0;
        visibility: hidden;
        transition: grid-template-rows 0.24s cubic-bezier(0.22, 1, 0.36, 1), opacity 0.2s ease, visibility 0s linear 0.24s;
    }

    .mo-collapsible-extra > .mo-collapsible-extra-inner {
        overflow: hidden;
    }

    .mo-collapsible-extra.is-expanded {
        grid-template-rows: 1fr;
        opacity: 1;
        visibility: visible;
        transition: grid-template-rows 0.24s cubic-bezier(0.22, 1, 0.36, 1), opacity 0.22s ease, visibility 0s linear 0s;
    }

    .mo-collapsible-extra.is-expanded > .mo-collapsible-extra-inner > :first-child {
        border-top: 1px solid rgba(255, 255, 255, 0.055);
    }

    .mo-collapse-toggle {
        width: 100%;
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
        margin-top: 4px;
        padding: 9px 10px;
        background: transparent;
        border: none;
        border-top: 1px solid rgba(255, 255, 255, 0.065);
        color: rgba(255, 255, 255, 0.62);
        font-size: 12px;
        font-weight: 500;
        letter-spacing: 0.01em;
        cursor: pointer;
        border-radius: 0 0 8px 8px;
        transition: color 0.16s ease, border-color 0.16s ease, background-color 0.16s ease;
    }

    .mo-collapse-toggle:hover,
    .mo-collapse-toggle:focus-visible {
        color: #e5b8a8;
        border-top-color: rgba(217, 143, 131, 0.28);
        background: rgba(217, 143, 131, 0.045);
        outline: none;
    }

    .mo-collapse-toggle .mo-collapse-chevron {
        font-size: 15px;
        line-height: 1;
        transition: transform 0.22s ease;
    }

    .mo-collapse-toggle[aria-expanded="true"] .mo-collapse-chevron {
        transform: rotate(180deg);
    }

    .mo-collapse-header-btn {
        background: transparent;
        border: none;
        padding: 0;
        color: #e5b8a8;
        font-size: 11px;
        font-weight: 600;
        cursor: pointer;
        line-height: 1.2;
        transition: color 0.14s ease;
    }

    .mo-collapse-header-btn:hover,
    .mo-collapse-header-btn:focus-visible {
        color: #f8efe6;
        text-decoration: underline;
        outline: none;
    }

    .mo-details-price-hero {
        padding: 14px 16px;
        border-radius: 12px;
        background: rgba(255, 255, 255, 0.025);
        border: 1px solid rgba(229, 184, 168, 0.14);
    }

    .mo-details-price-main {
        font-size: 22px;
        font-weight: 600;
        color: #f3d9a4;
        line-height: 1.2;
    }

    .mo-details-meta-grid {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 12px 16px;
        padding-bottom: 14px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        margin-bottom: 14px;
    }

    .mo-details-meta-label {
        font-size: 10px;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.09em;
        color: rgba(255, 255, 255, 0.42);
        margin-bottom: 3px;
    }

    .mo-details-meta-val {
        font-size: 13px;
        font-weight: 500;
        color: #f8efe6;
        line-height: 1.35;
    }

    /* Modal Multi-Select Channels & Custom Services Builder */
    .mo-modal-ch-grid {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
    }

    .mo-modal-ch-pill {
        display: inline-flex;
        align-items: center;
        gap: 7px;
        padding: 6px 12px;
        border-radius: 999px;
        border: 1px solid rgba(255, 255, 255, 0.12);
        background: rgba(255, 255, 255, 0.03);
        color: #d8c8c2;
        font-size: 12px;
        font-weight: 600;
        cursor: pointer;
        user-select: none;
        margin: 0;
        transition: all 0.14s ease;
    }

    .mo-modal-ch-pill:has(input:checked) {
        background: rgba(217, 143, 131, 0.16);
        border-color: rgba(217, 143, 131, 0.45);
        color: #f8efe6;
    }

    .mo-modal-ch-pill input {
        accent-color: #d98f83;
        width: 14px;
        height: 14px;
        cursor: pointer;
    }

    .mo-item-builder-row {
        display: flex;
        align-items: center;
        gap: 8px;
        margin-bottom: 8px;
    }

    .mo-item-builder-row:last-child {
        margin-bottom: 0;
    }

    .mo-workflow-step-item {
        display: flex;
        align-items: flex-start;
        gap: 9px;
        padding: 6px 0;
        font-size: 12.5px;
        line-height: 1.45;
        color: rgba(255, 255, 255, 0.80);
    }

    .mo-wave-row {
        display: flex;
        flex-direction: column;
        gap: 2px;
        padding: 7px 0;
        border-bottom: 1px solid rgba(255, 255, 255, 0.05);
    }

    .mo-wave-row:last-child {
        border-bottom: none;
        padding-bottom: 0;
    }

    .mo-wave-label {
        font-size: 11px;
        font-weight: 700;
        color: #e5b8a8;
    }

    .mo-wave-hook {
        font-size: 12.5px;
        color: rgba(255, 255, 255, 0.80);
        line-height: 1.45;
    }

    .mo-flyer-pdf-frame {
        width: 100%;
        height: 70vh;
        border: 1px solid rgba(255, 255, 255, 0.10);
        border-radius: 10px;
        background: #140e10;
    }
</style>

@if (session('success') && $isStandaloneOffersPage)
    <div class="alert py-2 px-3 mb-3 d-flex align-items-center gap-2" style="background:rgba(52,211,153,0.12); border:1px solid rgba(52,211,153,0.34); color:#6ee7b7; border-radius:12px; font-size:13px;">
        <i class="bx bx-check-circle fs-5"></i>
        <span>{{ session('success') }}</span>
    </div>
@endif

@if ($hasAnyOfferValidationErr)
    <div class="alert py-2 px-3 mb-3" style="background:rgba(251,113,133,0.12); border:1px solid rgba(251,113,133,0.34); color:#fda4af; border-radius:12px; font-size:13px;">
        <div class="fw-bold mb-1">Please complete all required Master Offer fields:</div>
        <ul class="mb-0 ps-3">
            @foreach ($errors->all() as $err)
                <li>{{ $err }}</li>
            @endforeach
        </ul>
    </div>
@endif

{{-- FILTER & STATUS TOOLBAR --}}
<div class="mo-toolbar" id="monthlyOffersBoard">
    <div class="mo-pill-group" role="group" aria-label="Filter offers by status">
        <button type="button" class="mo-filter-btn active" data-mo-status="active">
            Active ({{ $offerStatusCounts['active'] }})
        </button>
        <button type="button" class="mo-filter-btn" data-mo-status="upcoming">
            Upcoming ({{ $offerStatusCounts['upcoming'] }})
        </button>
        <button type="button" class="mo-filter-btn" data-mo-status="expired">
            Expired ({{ $offerStatusCounts['expired'] }})
        </button>
        <button type="button" class="mo-filter-btn" data-mo-status="all">
            All ({{ $offerStatusCounts['all'] }})
        </button>
    </div>

    <div class="d-flex align-items-center flex-wrap gap-2">
        <select id="moBranchFilter" class="mo-toolbar-select" aria-label="Filter by branch">
            <option value="all">All Branches</option>
            <option value="old_airport">Old Airport</option>
            <option value="al_wakrah">Al Wakrah</option>
            <option value="home_service">Home Service</option>
        </select>
        <select id="moChannelFilter" class="mo-toolbar-select" aria-label="Filter by channel">
            <option value="all">All Channels</option>
            @foreach ($channelOptions as $chOpt)
                <option value="{{ $chOpt }}">{{ $chOpt }}</option>
            @endforeach
        </select>
        <input type="text" id="moSearchInput" class="form-control form-control-sm mo-input" style="width:176px;" placeholder="Search offers...">
        @if ($canManageOfferPlan)
            <div class="mo-view-toggle" id="moViewToggle" role="tablist" aria-label="Offers view mode">
                <button type="button" class="mo-view-btn {{ $initialOffersView === 'cards' ? 'active' : '' }}" data-mo-view="cards" role="tab" aria-selected="{{ $initialOffersView === 'cards' ? 'true' : 'false' }}">
                    <i class="bx bx-grid-alt"></i>
                    <span>Cards</span>
                </button>
                <button type="button" class="mo-view-btn {{ $initialOffersView === 'plan' ? 'active' : '' }}" data-mo-view="plan" role="tab" aria-selected="{{ $initialOffersView === 'plan' ? 'true' : 'false' }}">
                    <i class="bx bx-list-check"></i>
                    <span>Plan Board</span>
                </button>
            </div>
        @endif
        @if ($canEditOffers && $isStandaloneOffersPage)
            <button type="button" class="btn btn-sm fw-bold px-3 py-2" id="addOfferStandaloneBtn"
                style="background:linear-gradient(135deg,#d98f83,#c48479); color:#1b1315; border:none; border-radius:999px;">
                <i class="bx bx-plus me-1"></i> Add Monthly Offer
            </button>
        @endif
    </div>
</div>

{{-- QUIET CATEGORY FILTER STRIP --}}
<div class="mo-cat-strip" id="moCategoryFilterStrip" role="tablist" aria-label="Filter offers by category">
    <button type="button" class="mo-cat-pill active" data-mo-cat="all" role="tab" aria-selected="true">
        <span>All</span>
        <span class="mo-cat-pill-count js-mo-cat-count" data-cat-count="all">{{ $offerStatusCounts['active'] }}</span>
    </button>
    @foreach ($offerCategories as $catKey => $catLabel)
        @php
            $isAlwaysShownCat = in_array($catKey, $alwaysVisibleCatKeys, true);
            $catActiveCount = $offerCategoryActiveCounts[$catKey] ?? 0;
        @endphp
        <button type="button"
                class="mo-cat-pill {{ (!$isAlwaysShownCat && $catActiveCount === 0) ? 'd-none' : '' }}"
                data-mo-cat="{{ $catKey }}"
                data-mo-cat-always="{{ $isAlwaysShownCat ? '1' : '0' }}"
                role="tab"
                aria-selected="false">
            <span>{{ $catLabel }}</span>
            <span class="mo-cat-pill-count js-mo-cat-count" data-cat-count="{{ $catKey }}">{{ $catActiveCount }}</span>
        </button>
    @endforeach
    <button type="button"
            class="mo-cat-pill {{ $offerCategoryActiveCounts['uncategorized'] > 0 ? '' : 'd-none' }}"
            data-mo-cat="uncategorized"
            data-mo-cat-always="0"
            role="tab"
            aria-selected="false">
        <span>Uncategorized</span>
        <span class="mo-cat-pill-count js-mo-cat-count" data-cat-count="uncategorized">{{ $offerCategoryActiveCounts['uncategorized'] }}</span>
    </button>
</div>

{{-- VIEW 1: MINIMALISTIC CATEGORY-GROUPED OFFER CARDS --}}
<div class="mo-sections-wrap {{ $initialOffersView === 'plan' ? 'd-none' : '' }}" id="moSectionsWrap">
    @foreach ($categorySectionDefs as $sectionCatKey => $sectionCatLabel)
        @php
            $sectionOffers = $offersByCategory[$sectionCatKey] ?? [];
            $sectionActiveCount = $offerCategoryActiveCounts[$sectionCatKey] ?? 0;
        @endphp
        <section class="mo-cat-section {{ $sectionActiveCount > 0 ? '' : 'd-none' }}" data-mo-section="{{ $sectionCatKey }}">
            <div class="mo-cat-section-head">
                <span class="mo-cat-section-title">
                    <span>{{ strtoupper($sectionCatLabel) }}</span>
                    <span>&middot;</span>
                    <span class="mo-num js-mo-section-count">{{ $sectionActiveCount }}</span>
                </span>
                <span class="mo-cat-section-rule" aria-hidden="true"></span>
            </div>
            <div class="mo-cards-grid" data-mo-section-grid="{{ $sectionCatKey }}">
                @foreach ($sectionOffers as $offer)
                    @php
                        $st = $offer->liveStatus($todayQatar);
                        $priceParts = $offer->displayPriceParts();
                        $heroBadge = $offer->shortHeroBadge();
                        $isFlyerFixNeeded = ($offer->flyer_status === \App\Models\MonthlyOffer::FLYER_FIX_NEEDED);
                        $isVideoFixNeeded = ! $offer->isSharedQuota() && ($offer->video_status === \App\Models\MonthlyOffer::VIDEO_FIX_NEEDED);
                        $isAdFixNeeded = ! $offer->isSharedQuota() && ($offer->ad_creative_status === \App\Models\MonthlyOffer::AD_CREATIVE_FIX_NEEDED);
                        $includedList = $offer->includedServicesList();
                        $linkedTiers = $offer->linkedTiersList();
                        $linkedTiersSummary = $offer->linkedTiersSummaryLine();
                        $serviceNamesOnly = array_values(array_filter(array_map(
                            fn ($inc) => ($inc['meta'] ?? null) === 'Combo Pool' ? null : trim((string) ($inc['name'] ?? '')),
                            $includedList
                        )));
                        $summaryLine = '';
                        if ($linkedTiersSummary !== null) {
                            $summaryLine = $linkedTiersSummary;
                        } elseif (!empty($serviceNamesOnly)) {
                            $shownNames = array_slice($serviceNamesOnly, 0, 3);
                            $extraCount = max(0, count($serviceNamesOnly) - 3);
                            $summaryLine = implode(' · ', $shownNames) . ($extraCount > 0 ? " (+{$extraCount} more)" : '');
                        } elseif (filled($offer->dream_outcome)) {
                            $summaryLine = trim((string) $offer->dream_outcome);
                        }
                        $linkedTierSearchText = implode(' ', array_map(
                            fn ($t) => trim(($t['name'] ?? '') . ' ' . ($t['anchor_service'] ?? '') . ' ' . ($t['price_label'] ?? '')),
                            $linkedTiers
                        ));
                        $statusWord = match ($st['key']) {
                            'active' => 'Active',
                            'upcoming' => 'Upcoming',
                            'expired' => 'Expired',
                            default => 'Archived',
                        };
                        $dateShortCue = match ($st['key']) {
                            'active' => $offer->valid_until ? ('Ends ' . $offer->valid_until->format('d M')) : null,
                            'upcoming' => $offer->valid_from ? ('Starts ' . $offer->valid_from->format('d M')) : null,
                            'expired' => $offer->valid_until ? ('Ended ' . $offer->valid_until->format('d M')) : null,
                            default => $offer->valid_until ? ('Ends ' . $offer->valid_until->format('d M')) : null,
                        };
                        $playbookPayload = $offer->toPlaybookPayload($todayQatar);
                        $offerChannels = $offer->resolvedChannels();
                        $searchHaystack = strtolower(
                            $offer->title . ' ' . ($offer->categoryLabel() ?? 'uncategorized') . ' ' . $offer->typeBadgeLabel() . ' ' . $offer->branchScopeLabel() . ' '
                            . ($offer->funnel_role ?? '') . ' ' . implode(' ', $offerChannels) . ' '
                            . ($offer->flyer_audit_note ?? '') . ' ' . ($offer->video_audit_note ?? '') . ' ' . ($offer->ad_creative_audit_note ?? '') . ' ' . ($offer->wave_1_hook ?? '') . ' ' . ($offer->wave_2_hook ?? '') . ' '
                            . implode(' ', array_column($includedList, 'name')) . ' '
                            . $linkedTierSearchText . ' '
                            . $offer->terms_and_conditions . ' '
                            . ($offer->dream_outcome ?? '') . ' '
                            . ($offer->problem_solved ?? '') . ' '
                            . ($offer->conditional_guarantee ?? '') . ' '
                            . ($offer->transparent_pricing ?? '') . ' '
                            . ($offer->capacity_scarcity ?? '')
                        );
                    @endphp
                    <div class="mo-card-col"
                         data-mo-card-id="{{ $offer->id }}"
                         data-mo-card-status="{{ $st['key'] }}"
                         data-mo-card-branch="{{ $offer->branch_scope }}"
                         data-mo-card-category="{{ $sectionCatKey }}"
                         data-mo-card-channels='@json($offerChannels)'
                         data-mo-card-search="{{ $searchHaystack }}"
                         style="{{ $st['key'] !== 'active' ? 'display:none;' : '' }}">
                        <article class="mo-card js-mo-card-open" data-offer-id="{{ $offer->id }}" tabindex="0" role="button" aria-label="Open Playbook for {{ $offer->title }}">
                            <div>
                                {{-- TIER 1: HEADER (Title + Price + 1 Quiet Meta Line) --}}
                                <div class="d-flex align-items-start justify-content-between gap-3">
                                    <h5 class="mo-title mo-clamp-2 min-w-0 flex-grow-1">{{ $offer->title }}</h5>
                                    <div class="mo-price mo-num js-mo-card-price">
                                        {{ $priceParts['main'] }}@if ($priceParts['unit'])<span class="mo-price-unit">{{ $priceParts['unit'] }}</span>@endif
                                    </div>
                                </div>

                                <div class="mo-meta-line mo-num">
                                    <span class="d-inline-flex align-items-center gap-1">
                                        <span class="mo-status-dot is-{{ $st['tone'] }}"></span>
                                        <span>{{ $statusWord }}</span>
                                    </span>
                                    <span>&middot;</span>
                                    <span>{{ $offer->branchScopeLabel() }}</span>
                                    @if ($dateShortCue)
                                        <span>&middot;</span>
                                        <span>{{ $dateShortCue }}</span>
                                    @endif
                                    <span class="mo-hero-tag js-mo-card-hero {{ $heroBadge ? '' : 'd-none' }}">{{ $heroBadge }}</span>
                                    @if ($canManageOfferPlan)
                                        <span class="mo-flyer-fix-cue js-mo-card-flyer-fix {{ $isFlyerFixNeeded ? '' : 'd-none' }}"
                                              title="{{ $offer->flyer_audit_note ?: 'Graphic post needs revision' }}">Graphic Post Fix</span>
                                        <span class="mo-flyer-fix-cue js-mo-card-video-fix {{ $isVideoFixNeeded ? '' : 'd-none' }}"
                                              title="{{ $offer->video_audit_note ?: 'Video needs revision' }}">Video Fix</span>
                                        <span class="mo-flyer-fix-cue js-mo-card-ad-fix {{ $isAdFixNeeded ? '' : 'd-none' }}"
                                              title="{{ $offer->ad_creative_audit_note ?: 'Ad creative needs revision' }}">Ad Fix</span>
                                    @endif
                                </div>

                                {{-- TIER 2: SINGLE QUIET CONTENT LINE (Plain-Text Service Summary or 1-Line Dream Outcome) --}}
                                @if ($summaryLine !== '')
                                    <div class="mo-summary-line mo-clamp-1" title="{{ $summaryLine }}">{{ $summaryLine }}</div>
                                @endif
                            </div>

                            {{-- TIER 3: MINIMAL UNCROWDED FOOTER --}}
                            <div class="mo-card-footer">
                                <div class="d-flex align-items-center gap-3 flex-wrap min-w-0">
                                    <button type="button"
                                        class="mo-ghost-copy-btn js-mo-copy"
                                        data-copy-text="{{ $offer->whatsappCopyText() }}">
                                        <i class="bx bxl-whatsapp fs-6"></i>
                                        <span class="js-mo-copy-label">Copy WhatsApp</span>
                                    </button>

                                    <button type="button"
                                        class="mo-ghost-copy-btn mo-ghost-graphic-btn js-mo-open-graphic {{ $offer->hasGraphicPost() ? '' : 'd-none' }}"
                                        data-offer-id="{{ $offer->id }}"
                                        title="View promotional graphic post">
                                        <i class="bx bx-image-alt fs-6"></i>
                                        <span>Graphic</span>
                                    </button>
                                </div>

                                <div class="d-flex align-items-center gap-3 flex-shrink-0">
                                    <button type="button"
                                        class="mo-playbook-link js-mo-open-playbook"
                                        data-offer-id="{{ $offer->id }}">
                                        <span>Playbook &rarr;</span>
                                    </button>

                                    @if ($canEditOffers || $canManageOfferGraphics || $canDeleteOffers)
                                        <div class="mo-card-menu js-mo-card-menu js-mo-stop-prop">
                                            <button type="button"
                                                class="mo-menu-trigger js-mo-menu-trigger"
                                                aria-haspopup="menu"
                                                aria-expanded="false"
                                                aria-label="Offer actions for {{ $offer->title }}"
                                                title="More actions">
                                                <i class="bx bx-dots-horizontal-rounded"></i>
                                            </button>
                                            <div class="mo-menu-popover js-mo-menu-popover d-none" role="menu">
                                                @if ($canEditOffers)
                                                    <button type="button"
                                                        class="mo-menu-item js-mo-edit-btn"
                                                        role="menuitem"
                                                        data-offer-id="{{ $offer->id }}">
                                                        <i class="bi bi-pencil-square"></i>
                                                        <span>Edit Offer</span>
                                                    </button>
                                                @endif
                                                @if ($canManageOfferGraphics)
                                                    <button type="button"
                                                        class="mo-menu-item js-mo-quick-upload-graphic"
                                                        role="menuitem"
                                                        data-offer-id="{{ $offer->id }}"
                                                        data-graphic-upload-url="{{ route('offers.graphic.upload', $offer) }}">
                                                        <i class="bx bx-image-add"></i>
                                                        <span class="js-mo-upload-graphic-label">{{ $offer->hasGraphicPost() ? 'Change Graphic' : 'Upload Graphic' }}</span>
                                                    </button>
                                                @endif
                                                @if ($canEditOffers)
                                                    <div class="mo-menu-divider"></div>
                                                    <div class="mo-menu-section-label">Move to</div>
                                                    @foreach ($offerCategories as $moveCatKey => $moveCatLabel)
                                                        @php $isCurrentCat = ($sectionCatKey === $moveCatKey); @endphp
                                                        <button type="button"
                                                            class="mo-menu-item mo-menu-move-item js-mo-move-cat {{ $isCurrentCat ? 'is-current' : '' }}"
                                                            role="menuitem"
                                                            data-offer-id="{{ $offer->id }}"
                                                            data-move-url="{{ route('offers.move-category', $offer) }}"
                                                            data-target-category="{{ $moveCatKey }}"
                                                            data-target-label="{{ $moveCatLabel }}"
                                                            {{ $isCurrentCat ? 'disabled aria-current=true' : '' }}>
                                                            <span>{{ $moveCatLabel }}</span>
                                                            <span class="mo-move-check {{ $isCurrentCat ? '' : 'd-none' }}" aria-hidden="true">&#10003;</span>
                                                        </button>
                                                    @endforeach
                                                    <div class="mo-menu-divider"></div>
                                                    <form method="POST" action="{{ route('offers.toggle', $offer) }}">
                                                        @csrf
                                                        @method('PATCH')
                                                        <button type="submit" class="mo-menu-item" role="menuitem">
                                                            <i class="bx {{ $offer->is_active ? 'bx-archive-in' : 'bx-revision' }}"></i>
                                                            <span>{{ $offer->is_active ? 'Archive / Unpublish' : 'Activate Offer' }}</span>
                                                        </button>
                                                    </form>
                                                @endif
                                                @if ($canDeleteOffers)
                                                    @if ($canEditOffers || $canManageOfferGraphics)
                                                        <div class="mo-menu-divider"></div>
                                                    @endif
                                                    <form method="POST" action="{{ route('offers.destroy', $offer) }}"
                                                          onsubmit="return confirm('Delete monthly offer {{ addslashes($offer->title) }}?')">
                                                        @csrf
                                                        @method('DELETE')
                                                        <button type="submit" class="mo-menu-item is-danger" role="menuitem">
                                                            <i class="bi bi-trash"></i>
                                                            <span>Delete</span>
                                                        </button>
                                                    </form>
                                                @endif
                                            </div>
                                        </div>
                                    @endif
                                </div>
                            </div>

                            {{-- Embedded JSON Playbook payload (powers both Drawer & Edit Modal cleanly) --}}
                            <script type="application/json" id="moOfferData-{{ $offer->id }}">@json($playbookPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)</script>
                        </article>
                    </div>
                @endforeach
            </div>
        </section>
    @endforeach
</div>

{{-- VIEW 2: MINIMALISTIC 5-COLUMN PLAN BOARD (ADMIN, OPS LEAD, MARKETING, EDITOR, SALES COORDINATOR) --}}
@if ($canManageOfferPlan)
<div id="moPlanBoardWrap" class="{{ $initialOffersView === 'plan' ? '' : 'd-none' }}">
    {{-- Calm 4-Card KPI Summary Strip --}}
    <div class="mo-plan-metrics mo-num" id="moPlanMetricsStrip">
        <div class="mo-plan-metric-cell">
            <div class="mo-plan-metric-label">Offers in Plan</div>
            <div class="mo-plan-metric-value" id="moMetricOffersCount">{{ $initialPlanMetrics['offers_in_plan'] }}</div>
            <div class="mo-plan-metric-sub">Matching current filters</div>
        </div>
        <div class="mo-plan-metric-cell">
            <div class="mo-plan-metric-label">Paid Ads</div>
            <div class="mo-plan-metric-value" id="moMetricPaidAdsCount">{{ $initialPlanMetrics['paid_ads_count'] }}</div>
            <div class="mo-plan-metric-sub" id="moMetricPaidAdsSub">Offers running Paid ads</div>
        </div>
        <div class="mo-plan-metric-cell">
            <div class="mo-plan-metric-label">Assets Ready</div>
            <div class="mo-plan-metric-value" id="moMetricFlyersReady">{{ $initialPlanMetrics['graphic_posts_ready'] }}/{{ $initialPlanMetrics['graphic_posts_applicable'] }}</div>
            <div class="mo-plan-metric-sub" id="moMetricQuotasSub">
                Graphic Posts &middot; Vid&nbsp;{{ $initialPlanMetrics['videos_ready'] }}/{{ $initialPlanMetrics['videos_applicable'] }}&nbsp;({{ $initialPlanMetrics['videos_done'] }}) &middot; Ads&nbsp;{{ $initialPlanMetrics['ad_creatives_ready'] }}/{{ $initialPlanMetrics['ad_creatives_applicable'] }}&nbsp;({{ $initialPlanMetrics['ad_creatives_done'] }})
            </div>
        </div>
        <div class="mo-plan-metric-cell">
            <div class="mo-plan-metric-label">Workflows Live</div>
            <div class="mo-plan-metric-value" id="moMetricWorkflowsLive">{{ $initialPlanMetrics['workflows_live'] }} / {{ $initialPlanMetrics['workflows_applicable'] }}</div>
            @php $assetFixCnt = (int) ($initialPlanMetrics['asset_fixes_needed'] ?? 0); @endphp
            <div class="mo-plan-metric-sub" id="moMetricFlyersFixSub" style="{{ $assetFixCnt > 0 ? 'color:#f5c36c;' : '' }}">
                {{ $assetFixCnt > 0 ? ($assetFixCnt . ' asset ' . ($assetFixCnt === 1 ? 'fix' : 'fixes') . ' needed') : 'Zero asset issues' }}
            </div>
        </div>
    </div>

    {{-- Clean 5-Column Interactive Table --}}
    <div class="mo-plan-table-wrap">
        <table class="mo-plan-table" id="moPlanTable">
            <thead>
                <tr>
                    <th style="width:29%;">Offer &amp; Role</th>
                    <th style="width:17%;">Channel</th>
                    <th style="width:15%;">Playbook &amp; Workflow</th>
                    <th style="width:16%;">Graphic Post</th>
                    <th style="width:23%;">Videos &amp; Ads</th>
                </tr>
            </thead>
            <tbody id="moPlanTableBody">
                @foreach ($planOffersCollection as $offer)
                    @php
                        $st = $offer->liveStatus($todayQatar);
                        $catKey = $resolveOfferCatKey($offer);
                        $rowChannels = $offer->resolvedChannels();
                        $wfKey = $offer->workflow_status ?: 'to_setup';
                        $gpKey = $offer->flyer_status ?: 'to_design';
                        $vKey = $offer->video_status ?: 'to_shoot';
                        $aKey = $offer->ad_creative_status ?: 'to_build';
                        $planSearchHaystack = strtolower(
                            $offer->title . ' ' . ($offer->categoryLabel() ?? 'uncategorized') . ' ' . $offer->branchScopeLabel() . ' '
                            . ($offer->funnel_role ?? '') . ' ' . implode(' ', $rowChannels) . ' '
                            . ($offer->displayPriceLabel()) . ' ' . ($offer->linkedTiersSummaryLine() ?? '') . ' '
                            . ($offer->flyer_audit_note ?? '') . ' ' . ($offer->video_audit_note ?? '') . ' ' . ($offer->ad_creative_audit_note ?? '') . ' '
                            . ($offer->wave_1_hook ?? '') . ' ' . ($offer->wave_2_hook ?? '')
                        );
                        $wfTone = $wfKey === 'live' ? 'is-emerald' : ($wfKey === 'na' ? 'is-muted' : 'is-amber');
                        $gpTone = $gpKey === 'ready' ? 'is-emerald' : ($gpKey === 'fix_needed' ? 'is-amber' : ($gpKey === 'na' ? 'is-muted' : ''));
                        $vTone = $vKey === 'ready' ? 'is-emerald' : ($vKey === 'fix_needed' ? 'is-amber' : ($vKey === 'na' ? 'is-muted' : ''));
                        $aTone = $aKey === 'ready' ? 'is-emerald' : ($aKey === 'fix_needed' ? 'is-amber' : ($aKey === 'na' ? 'is-muted' : ''));
                        $hasGpNote = filled($offer->flyer_audit_note);
                        $gpNoteActive = $hasGpNote || $gpKey === 'fix_needed';
                        $hasVideoNote = filled($offer->video_audit_note);
                        $videoNoteActive = $hasVideoNote || $vKey === 'fix_needed';
                        $hasAdNote = filled($offer->ad_creative_audit_note);
                        $adNoteActive = $hasAdNote || $aKey === 'fix_needed';
                        $isSharedQuota = $offer->isSharedQuota();
                        $channelPillClass = static fn (string $ch): string => match ($ch) {
                            \App\Models\MonthlyOffer::CHANNEL_PAID_ADS => 'is-paid',
                            \App\Models\MonthlyOffer::CHANNEL_ORGANIC => 'is-organic',
                            \App\Models\MonthlyOffer::CHANNEL_STORIES => 'is-stories',
                            default => 'is-social',
                        };
                    @endphp
                    <tr class="mo-plan-row"
                        data-mo-plan-row-id="{{ $offer->id }}"
                        data-mo-plan-status="{{ $st['key'] }}"
                        data-mo-plan-branch="{{ $offer->branch_scope }}"
                        data-mo-plan-category="{{ $catKey }}"
                        data-mo-plan-channels='@json($rowChannels)'
                        data-mo-plan-search="{{ $planSearchHaystack }}"
                        style="{{ $st['key'] !== 'active' ? 'display:none;' : '' }}">
                        {{-- 1. Offer & Role --}}
                        <td>
                            <div class="d-flex align-items-baseline justify-content-between gap-3">
                                <button type="button" class="mo-plan-offer-title js-mo-open-playbook" data-offer-id="{{ $offer->id }}">
                                    {{ $offer->title }}
                                </button>
                                <span class="mo-plan-price-tag mo-num js-mo-plan-price">{{ $offer->displayPriceLabel() }}</span>
                            </div>
                            <div class="mo-plan-role-sub js-mo-plan-role">
                                {{ $offer->funnel_role ?: ($offer->categoryLabel() ?? 'Monthly Offer') }} &middot; {{ $offer->branchScopeLabel() }}
                            </div>
                        </td>

                        {{-- 2. Channel (Multi-Select Chips + Instant-Save Popover) --}}
                        <td>
                            <button type="button"
                                    class="mo-ch-trigger js-mo-ch-trigger"
                                    data-offer-id="{{ $offer->id }}"
                                    aria-haspopup="true"
                                    aria-expanded="false"
                                    aria-label="Select channels for {{ $offer->title }}">
                                @foreach ($rowChannels as $chName)
                                    <span class="mo-ch-pill {{ $channelPillClass($chName) }}">{{ $chName }}</span>
                                @endforeach
                                <i class="bx bx-chevron-down mo-ch-caret" aria-hidden="true"></i>
                            </button>
                        </td>

                        {{-- 3. Playbook & Workflow --}}
                        <td>
                            <div class="d-flex align-items-center gap-2 flex-wrap">
                                <span class="mo-plan-pillar-pill mo-num">{{ $offer->filledPillarsCount() }}/7</span>
                                <select class="mo-plan-inline-select {{ $wfTone }} js-mo-plan-select"
                                        data-offer-id="{{ $offer->id }}"
                                        data-field="workflow_status"
                                        aria-label="Workflow status for {{ $offer->title }}">
                                    @foreach ($workflowStatuses as $k => $lbl)
                                        <option value="{{ $k }}" {{ $wfKey === $k ? 'selected' : '' }}>{{ $lbl }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <button type="button" class="mo-plan-playbook-link js-mo-open-playbook" data-offer-id="{{ $offer->id }}">
                                    <span>Playbook &rarr;</span>
                                </button>
                            </div>
                        </td>

                        {{-- 4. Graphic Post (Status + Discreet Audit Tooltip + Upload/Preview Chip) --}}
                        <td>
                            <div class="mo-gp-status-row">
                                <select class="mo-plan-inline-select {{ $gpTone }} js-mo-plan-select"
                                        data-offer-id="{{ $offer->id }}"
                                        data-field="flyer_status"
                                        aria-label="Graphic Post status for {{ $offer->title }}">
                                    @foreach ($graphicPostStatuses as $k => $lbl)
                                        <option value="{{ $k }}" {{ $gpKey === $k ? 'selected' : '' }}>{{ $lbl }}</option>
                                    @endforeach
                                </select>
                                <button type="button"
                                        class="mo-asset-note-btn js-mo-asset-note-btn js-mo-plan-gp-note {{ $gpNoteActive ? 'is-active' : '' }}"
                                        data-offer-id="{{ $offer->id }}"
                                        data-note-field="flyer_audit_note"
                                        data-asset-label="Graphic Post Note"
                                        title="{{ $offer->flyer_audit_note ?: 'Add Graphic Post note' }}"
                                        aria-label="Edit Graphic Post note for {{ $offer->title }}">
                                    <i class="bx bx-info-circle"></i>
                                </button>
                            </div>
                            <div class="mo-flyer-chip-row js-mo-plan-flyer-cell" data-offer-id="{{ $offer->id }}">
                                @if ($offer->hasFlyerFile())
                                    <button type="button" class="mo-flyer-chip js-mo-open-flyer-preview" data-offer-id="{{ $offer->id }}" title="Preview {{ $offer->flyer_name }}">
                                        @if ($offer->isFlyerImage())
                                            <img src="{{ route('offers.flyer.show', $offer) }}" class="mo-flyer-chip-thumb" alt="Graphic Post">
                                        @else
                                            <span class="mo-flyer-chip-pdf">PDF</span>
                                        @endif
                                        <span class="mo-flyer-chip-name">{{ $offer->flyer_name }}</span>
                                    </button>
                                    <button type="button" class="mo-flyer-mini-action js-mo-trigger-flyer-upload" data-offer-id="{{ $offer->id }}" title="Replace Graphic Post">&uarr;</button>
                                    <button type="button" class="mo-flyer-mini-action is-danger js-mo-remove-flyer" data-offer-id="{{ $offer->id }}" title="Remove Graphic Post">&times;</button>
                                @else
                                    <button type="button" class="mo-flyer-upload-btn js-mo-trigger-flyer-upload" data-offer-id="{{ $offer->id }}">
                                        <span>&uarr; Upload</span>
                                    </button>
                                @endif
                            </div>
                        </td>

                        {{-- 5. Videos & Ads (Status Dropdown + Note Popover + Uncapped Steppers / Shared Umbrella Pill) --}}
                        <td class="mo-num js-mo-plan-quotas-cell" data-offer-id="{{ $offer->id }}">
                            @if ($isSharedQuota)
                                <span class="mo-shared-quota-pill"
                                      title="Videos &amp; Ad Creatives are tracked on {{ $offer->quotaParent?->title ?? 'Parent Offer' }}">
                                    <i class="bx bx-link-alt" aria-hidden="true"></i>
                                    <span>Shared &middot; {{ $offer->shortSharedGroupLabel() }}</span>
                                </span>
                            @else
                                @php
                                    $vDone = max(0, (int) ($offer->videos_done ?? 0));
                                    $aDone = max(0, (int) ($offer->ad_creatives_done ?? 0));
                                    $vIsNa = $vKey === 'na';
                                    $aIsNa = $aKey === 'na';
                                @endphp
                                <div class="mo-plan-stepper-row">
                                    <span class="mo-plan-stepper-label">Vid</span>
                                    <select class="mo-plan-inline-select {{ $vTone }} js-mo-plan-select"
                                            data-offer-id="{{ $offer->id }}"
                                            data-field="video_status"
                                            aria-label="Video status for {{ $offer->title }}">
                                        @foreach ($videoStatuses as $k => $lbl)
                                            <option value="{{ $k }}" {{ $vKey === $k ? 'selected' : '' }}>{{ $lbl }}</option>
                                        @endforeach
                                    </select>
                                    <button type="button"
                                            class="mo-asset-note-btn js-mo-asset-note-btn {{ $videoNoteActive ? 'is-active' : '' }}"
                                            data-offer-id="{{ $offer->id }}"
                                            data-note-field="video_audit_note"
                                            data-asset-label="Video Note"
                                            title="{{ $offer->video_audit_note ?: 'Add Video note' }}"
                                            aria-label="Edit Video note for {{ $offer->title }}">
                                        <i class="bx bx-info-circle"></i>
                                    </button>
                                    <span class="mo-stepper-group {{ $vIsNa ? 'is-disabled' : '' }}">
                                        <button type="button" class="mo-stepper-btn js-mo-quota-step" data-offer-id="{{ $offer->id }}" data-field="videos_done" data-delta="-1" {{ ($vIsNa || $vDone <= 0) ? 'disabled' : '' }} aria-label="Decrease videos count">&minus;</button>
                                        <span class="mo-stepper-val js-mo-stepper-val" data-field="videos_done">{{ $vDone }}</span>
                                        <button type="button" class="mo-stepper-btn js-mo-quota-step" data-offer-id="{{ $offer->id }}" data-field="videos_done" data-delta="1" {{ $vIsNa ? 'disabled' : '' }} aria-label="Increase videos count">+</button>
                                    </span>
                                </div>
                                <div class="mo-plan-stepper-row">
                                    <span class="mo-plan-stepper-label">Ads</span>
                                    <select class="mo-plan-inline-select {{ $aTone }} js-mo-plan-select"
                                            data-offer-id="{{ $offer->id }}"
                                            data-field="ad_creative_status"
                                            aria-label="Ad Creative status for {{ $offer->title }}">
                                        @foreach ($adCreativeStatuses as $k => $lbl)
                                            <option value="{{ $k }}" {{ $aKey === $k ? 'selected' : '' }}>{{ $lbl }}</option>
                                        @endforeach
                                    </select>
                                    <button type="button"
                                            class="mo-asset-note-btn js-mo-asset-note-btn {{ $adNoteActive ? 'is-active' : '' }}"
                                            data-offer-id="{{ $offer->id }}"
                                            data-note-field="ad_creative_audit_note"
                                            data-asset-label="Ad Creative Note"
                                            title="{{ $offer->ad_creative_audit_note ?: 'Add Ad Creative note' }}"
                                            aria-label="Edit Ad Creative note for {{ $offer->title }}">
                                        <i class="bx bx-info-circle"></i>
                                    </button>
                                    <span class="mo-stepper-group {{ $aIsNa ? 'is-disabled' : '' }}">
                                        <button type="button" class="mo-stepper-btn js-mo-quota-step" data-offer-id="{{ $offer->id }}" data-field="ad_creatives_done" data-delta="-1" {{ ($aIsNa || $aDone <= 0) ? 'disabled' : '' }} aria-label="Decrease ads count">&minus;</button>
                                        <span class="mo-stepper-val js-mo-stepper-val" data-field="ad_creatives_done">{{ $aDone }}</span>
                                        <button type="button" class="mo-stepper-btn js-mo-quota-step" data-offer-id="{{ $offer->id }}" data-field="ad_creatives_done" data-delta="1" {{ $aIsNa ? 'disabled' : '' }} aria-label="Increase ads count">+</button>
                                    </span>
                                </div>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    {{-- Floating Multi-Select Channel Popover (portaled to body on open so zero clipping) --}}
    <div id="moChannelPopover" class="mo-ch-popover d-none" role="dialog" aria-label="Select channels">
        <div class="mo-ch-popover-title">Select Channels</div>
        <div id="moChannelPopoverOptions" class="d-flex flex-column gap-1">
            @foreach ($channelOptions as $chOpt)
                <label class="mo-ch-option">
                    <input type="checkbox" class="js-mo-ch-checkbox" value="{{ $chOpt }}">
                    <span>{{ $chOpt }}</span>
                </label>
            @endforeach
        </div>
    </div>

    {{-- Floating Asset Note Popover (Graphic Post / Video / Ad Creative — portaled to body) --}}
    <div id="moAssetNotePopover" class="mo-note-popover d-none" role="dialog" aria-label="Edit asset note">
        <div class="mo-note-popover-head">
            <span id="moAssetNotePopoverTitle" class="mo-note-popover-title">Asset Note</span>
            <button type="button" id="moAssetNoteCloseBtn" class="mo-flyer-mini-action" aria-label="Close note editor">&times;</button>
        </div>
        <textarea id="moAssetNoteTextarea" rows="3" maxlength="2000" class="form-control mo-input" placeholder="Add production or revision note..."></textarea>
        <div class="mo-note-popover-actions">
            <button type="button" id="moAssetNoteClearBtn" class="btn btn-link p-0 d-none" style="font-size:11.5px; color:#fda4af; text-decoration:none; font-weight:600;">Clear</button>
            <div class="d-flex align-items-center gap-2 ms-auto">
                <button type="button" id="moAssetNoteCancelBtn" class="mo-graphic-btn" style="padding:4px 10px; font-size:11.5px;">Cancel</button>
                <button type="button" id="moAssetNoteSaveBtn" class="mo-graphic-btn is-primary" style="padding:4px 12px; font-size:11.5px;">Save</button>
            </div>
        </div>
    </div>
</div>
@endif

<div id="moEmptyState" class="text-center py-5 {{ $offerStatusCounts['active'] > 0 ? 'd-none' : '' }}" style="color:#9e8780;">
    <i class="bx bx-purchase-tag-alt fs-2 d-block mb-2" style="color:#d98f83;"></i>
    <div class="fw-semibold" style="color:#cbb8b0;">No monthly offers match this view.</div>
    <div class="small mt-1">Switch filter tabs above{{ $canEditOffers ? ' or publish a new Master Offer.' : '.' }}</div>
</div>

{{-- EXECUTIVE OFFER PLAYBOOK SLIDE-OVER DRAWER (5 COMPACT TABS — ALL OPERATIONAL ROLES) --}}
<div id="moPlaybookBackdrop" class="mo-drawer-backdrop" aria-hidden="true"></div>
<aside id="moPlaybookDrawer" class="mo-drawer" role="dialog" aria-modal="true" aria-labelledby="moDrawerTitle" aria-hidden="true">
    <div class="mo-drawer-head">
        <div class="d-flex align-items-start justify-content-between gap-3">
            <h4 class="mo-drawer-title min-w-0 flex-grow-1" id="moDrawerTitle">Offer Playbook</h4>
            <div class="d-flex align-items-center gap-2 flex-shrink-0">
                <div id="moDrawerPrice" class="mo-drawer-price mo-num"></div>
                @if ($canEditOffers)
                    <button type="button" id="moDrawerEditBtn" class="mo-drawer-icon-btn is-edit" title="Edit Master Offer" aria-label="Edit Offer">
                        <i class="bi bi-pencil-square"></i>
                    </button>
                @endif
                @if ($canDeleteOffers)
                    <button type="button" id="moDrawerDeleteBtn" class="mo-drawer-icon-btn is-danger" title="Delete Offer" aria-label="Delete Offer">
                        <i class="bi bi-trash"></i>
                    </button>
                @endif
                <button type="button" id="moDrawerCloseBtn" class="mo-drawer-icon-btn" title="Close Playbook" aria-label="Close Playbook">
                    <i class="bx bx-x" style="font-size:18px;"></i>
                </button>
            </div>
        </div>
        <div class="mo-drawer-meta mo-num" id="moDrawerMeta"></div>
    </div>

    {{-- 2 Clean Underline Primary Tabs: Sales Playbook | Offer Details --}}
    <div class="mo-drawer-primary-tabs" role="tablist" aria-label="Playbook Mode">
        <button type="button" class="mo-drawer-primary-tab active" data-drawer-primary-tab="sales" role="tab" aria-selected="true">
            Sales Playbook
        </button>
        <button type="button" class="mo-drawer-primary-tab" data-drawer-primary-tab="details" role="tab" aria-selected="false">
            Offer Details
        </button>
    </div>

    {{-- Quiet Sub-Section Strip inside Sales Playbook --}}
    <div class="mo-drawer-tabs" id="moDrawerSalesSubTabs" role="tablist" aria-label="Offer Playbook Sections">
        <button type="button" class="mo-drawer-tab active" data-drawer-tab="pillars" role="tab" aria-label="7-Pillar Architecture" title="7-Pillar Architecture">
            <span>7 Pillars</span>
            <span id="moDrawerTabPillarsCount" class="mo-drawer-tab-meta mo-num">7/7</span>
        </button>
        <button type="button" class="mo-drawer-tab" data-drawer-tab="terms" role="tab" aria-label="Terms &amp; Conditions" title="Terms &amp; Conditions">
            <span>T&amp;Cs</span>
        </button>
        <button type="button" class="mo-drawer-tab" data-drawer-tab="whatsapp" role="tab" aria-label="WhatsApp Scripts" title="WhatsApp Scripts">
            <span>WhatsApp</span>
            <span id="moDrawerTabWaDot" class="mo-drawer-tab-dot d-none" title="Custom WhatsApp script ready"></span>
        </button>
        <button type="button" class="mo-drawer-tab" data-drawer-tab="video" role="tab" aria-label="Video Shooting Script" title="Video Shooting Script">
            <span>Video</span>
            <span id="moDrawerTabVideoDot" class="mo-drawer-tab-dot d-none" title="Video shooting script ready"></span>
        </button>
        <button type="button" class="mo-drawer-tab" data-drawer-tab="graphic" role="tab" aria-label="Graphic Post" title="Graphic Post">
            <span>Graphic</span>
            <span id="moDrawerTabGraphicDot" class="mo-drawer-tab-dot d-none" title="Graphic post uploaded"></span>
        </button>
    </div>

    <div class="mo-drawer-body">
        {{-- PRIMARY TAB 1: SALES PLAYBOOK --}}
        <div id="moDrawerPrimarySales">
            {{-- Sub-pane 1: 7 Pillars + Booking Workflow + Campaign Waves --}}
            <div class="mo-drawer-pane" data-drawer-pane="pillars">
                <div id="moDrawerPillarsList"></div>

                <div id="moDrawerLinkedTiersWrap" class="mo-drawer-section-divider d-none">
                    <div class="d-flex align-items-center justify-content-between gap-2 mb-2">
                        <div id="moDrawerLinkedTiersEyebrow" class="mo-drawer-eyebrow mb-0">Linked Tiers &amp; Freebies</div>
                        <div class="d-inline-flex align-items-center gap-2 flex-shrink-0">
                            <span id="moDrawerLinkedTiersCount" class="small mo-num" style="font-size:11px; color:rgba(255,255,255,0.45);"></span>
                            <span id="moDrawerLinkedTiersTopSep" class="d-none" style="color:rgba(255,255,255,0.22); font-size:11px;" aria-hidden="true">&middot;</span>
                            <button type="button" id="moDrawerLinkedTiersTopCollapse" class="mo-collapse-header-btn d-none" aria-expanded="false">Show less</button>
                        </div>
                    </div>
                    <div id="moDrawerLinkedTiersList"></div>
                </div>

                <div id="moDrawerIncludedWrap" class="mo-drawer-section-divider d-none">
                    <div class="d-flex align-items-center justify-content-between gap-2 mb-2">
                        <div class="mo-drawer-eyebrow mb-0">Included Services</div>
                        <div class="d-inline-flex align-items-center gap-2 flex-shrink-0">
                            <span id="moDrawerIncludedCount" class="small mo-num d-none" style="font-size:11px; color:rgba(255,255,255,0.45);"></span>
                            <span id="moDrawerIncludedTopSep" class="d-none" style="color:rgba(255,255,255,0.22); font-size:11px;" aria-hidden="true">&middot;</span>
                            <button type="button" id="moDrawerIncludedTopCollapse" class="mo-collapse-header-btn d-none" aria-expanded="false">Show less</button>
                        </div>
                    </div>
                    <div id="moDrawerIncludedList"></div>
                </div>

                <div id="moDrawerWorkflowWrap" class="mo-drawer-section-divider d-none">
                    <div class="mo-drawer-eyebrow">Booking &amp; Upsell Workflow</div>
                    <div id="moDrawerWorkflowList"></div>
                </div>

                <div id="moDrawerWavesWrap" class="mo-drawer-section-divider d-none">
                    <div class="mo-drawer-eyebrow">Active Campaign Hooks</div>
                    <div id="moDrawerWavesList"></div>
                </div>
            </div>

        {{-- Drawer Tab 2: T&Cs --}}
        <div class="mo-drawer-pane d-none" data-drawer-pane="terms">
            <div class="d-flex align-items-center flex-wrap gap-3 mb-3 pb-2.5" style="border-bottom:1px solid rgba(255,255,255,0.07);">
                <div>
                    <div class="text-uppercase fw-semibold" style="font-size:10px; letter-spacing:0.06em; color:rgba(255,255,255,0.45);">Branch Scope</div>
                    <div class="fw-semibold" id="moDrawerTermsBranch" style="color:#f8efe6; font-size:13px;"></div>
                </div>
                <div style="width:1px; height:24px; background:rgba(255,255,255,0.08);"></div>
                <div>
                    <div class="text-uppercase fw-semibold" style="font-size:10px; letter-spacing:0.06em; color:rgba(255,255,255,0.45);">Validity Window (Qatar)</div>
                    <div class="fw-semibold mo-num" id="moDrawerTermsDates" style="color:#f8efe6; font-size:13px;"></div>
                </div>
            </div>

            <div class="text-uppercase fw-semibold mb-2" style="font-size:10.5px; letter-spacing:0.06em; color:rgba(255,255,255,0.48);">Terms &amp; Conditions</div>
            <ul id="moDrawerTermsList" class="mb-3" style="padding-left:16px; color:rgba(255,255,255,0.78); line-height:1.55; font-size:13px;"></ul>

            <div id="moDrawerNotesWrap" class="d-none pt-3" style="border-top:1px solid rgba(255,255,255,0.07);">
                <div class="text-uppercase fw-semibold mb-2" style="font-size:10.5px; letter-spacing:0.06em; color:#d4a373;">
                    <i class="bx bx-info-circle me-1"></i> Internal Staff Notes
                </div>
                <div id="moDrawerNotesText" class="mo-script-box" style="color:#e8cfa9;"></div>
            </div>
        </div>

        {{-- Drawer Tab 3: WhatsApp --}}
        <div class="mo-drawer-pane d-none" data-drawer-pane="whatsapp">
            <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2.5">
                <div class="fw-semibold" id="moDrawerWaHeading" style="color:rgba(255,255,255,0.65); font-size:12px;">WhatsApp / DM Sales Script</div>
                <div class="d-flex align-items-center gap-2">
                    @if ($canEditOffers)
                        <button type="button" id="moDrawerAddWaBtn" class="mo-graphic-btn d-none" style="color:#f3d9a4; border-color:rgba(243,217,164,0.28);">
                            <i class="bx bx-edit-alt"></i>
                            <span>Add Custom</span>
                        </button>
                    @endif
                    <button type="button" id="moDrawerCopyWaBtn" class="mo-copy-btn">
                        <i class="bx bxl-whatsapp" style="font-size:15px;"></i>
                        <span>Copy Script</span>
                    </button>
                </div>
            </div>
            <div id="moDrawerWaFallbackNotice" class="mb-2.5 px-3 py-2 d-none" style="border-radius:9px; background:rgba(212,163,115,0.10); border:1px solid rgba(212,163,115,0.24); color:#f3d9a4; font-size:12px; line-height:1.45;">
                No custom WhatsApp script saved yet &mdash; showing auto-formatted client pitch from the Offer Playbook.
            </div>
            <div id="moDrawerWaContent" class="mo-script-box"></div>
        </div>

        {{-- Drawer Tab 4: Video --}}
        <div class="mo-drawer-pane d-none" data-drawer-pane="video">
            <div id="moDrawerVideoHasScript">
                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2.5">
                    <div class="fw-semibold" style="color:rgba(255,255,255,0.65); font-size:12px;">Video Shoot Brief &amp; Script</div>
                    <button type="button" id="moDrawerCopyVideoBtn" class="mo-copy-btn">
                        <i class="bx bx-copy"></i>
                        <span>Copy Script</span>
                    </button>
                </div>
                <div id="moDrawerVideoContent" class="mo-script-box"></div>
            </div>
            <div id="moDrawerVideoEmpty" class="text-center py-4 d-none">
                <i class="bx bx-video fs-2 d-block mb-2" style="color:#8f7a73;"></i>
                <div class="fw-semibold mb-1" style="color:#cbb8b0; font-size:13.5px;">No video shooting script added yet</div>
                <div class="mb-3" style="color:#8f7a73; font-size:12px;">Paste the 3-second hook, before/after shots, value stack visuals, and booking CTA here.</div>
                @if ($canEditOffers)
                    <button type="button" id="moDrawerAddVideoBtn" class="mo-graphic-btn is-primary">
                        <i class="bx bx-plus"></i>
                        <span>Add Script</span>
                    </button>
                @endif
            </div>
        </div>

        {{-- Drawer Tab 5: Graphic --}}
        <div class="mo-drawer-pane d-none" data-drawer-pane="graphic">
            <div id="moDrawerGraphicHasImage" class="d-none">
                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2.5">
                    <div class="fw-semibold" style="color:rgba(255,255,255,0.65); font-size:12px;">Promotional Graphic Post</div>
                    <div class="d-flex align-items-center flex-wrap gap-1.5">
                        <button type="button" id="moDrawerCopyGraphicBtn" class="mo-graphic-btn is-primary">
                            <i class="bx bx-copy"></i>
                            <span class="js-mo-graphic-copy-label">Copy</span>
                        </button>
                        <a href="#" id="moDrawerDownloadGraphicLink" class="mo-graphic-btn" download>
                            <i class="bx bx-download"></i>
                            <span>Download</span>
                        </a>
                        @if ($canManageOfferGraphics)
                            <button type="button" id="moDrawerReplaceGraphicBtn" class="mo-graphic-btn">
                                <i class="bx bx-refresh"></i>
                                <span>Replace</span>
                            </button>
                            <button type="button" id="moDrawerRemoveGraphicBtn" class="mo-graphic-btn is-danger">
                                <i class="bi bi-trash"></i>
                                <span>Remove</span>
                            </button>
                        @endif
                    </div>
                </div>
                <div id="moDrawerGraphicPreviewWrap" class="mo-graphic-preview-wrap" role="button" tabindex="0" aria-label="Expand graphic post in full-size viewer">
                    <img id="moDrawerGraphicImg" class="mo-graphic-preview-img" src="" alt="Offer Graphic Post">
                    <div class="mo-graphic-preview-hint">
                        <i class="bx bx-expand-alt"></i>
                        <span>Click to open full-size lightbox</span>
                    </div>
                </div>
            </div>

            <div id="moDrawerGraphicEmpty" class="text-center py-4 d-none">
                <i class="bx bx-image-alt fs-2 d-block mb-2" style="color:#8f7a73;"></i>
                <div class="fw-semibold mb-1" style="color:#cbb8b0; font-size:13.5px;">No graphic post uploaded yet</div>
                @if ($canManageOfferGraphics)
                    <div class="mb-3" style="color:#8f7a73; font-size:12px;">Upload the promotional graphic post so the team can view, copy, or download it in 1 click.</div>
                    <div id="moDrawerGraphicDropzone" class="mo-graphic-dropzone mx-auto" style="max-width:380px;">
                        <div class="d-inline-flex align-items-center gap-2 fw-semibold mb-1" style="color:#f3d9a4; font-size:12.5px;">
                            <i class="bx bx-upload fs-5"></i>
                            <span>+ Upload Graphic Post</span>
                        </div>
                        <div style="color:#8f7a73; font-size:11px;">Drop an image here or click to browse &middot; JPG, PNG, WEBP up to 10 MB</div>
                    </div>
                @else
                    <div style="color:#8f7a73; font-size:12px;">Pending creative upload</div>
                @endif
            </div>
        </div>
        </div>{{-- /#moDrawerPrimarySales --}}

        {{-- PRIMARY TAB 2: OFFER DETAILS (LINKED TIERS & FREEBIES, SERVICES INCLUDED, PRICING BREAKDOWN, VALIDITY & TERMS) --}}
        <div id="moDrawerPrimaryDetails" class="d-none">
            {{-- 1A. Linked Tiers & Freebies (shown for linked Service+Freebies or Combo offers) --}}
            <div id="moDetailsLinkedTiersWrap" class="d-none mb-3">
                <div class="d-flex align-items-center justify-content-between gap-2 mb-2">
                    <div id="moDetailsLinkedTiersEyebrow" class="mo-drawer-eyebrow mb-0">Linked Tiers &amp; Freebies</div>
                    <div class="d-inline-flex align-items-center gap-2 flex-shrink-0">
                        <span id="moDetailsLinkedTiersCount" class="small mo-num" style="font-size:11px; color:rgba(255,255,255,0.45);"></span>
                        <span id="moDetailsLinkedTiersTopSep" class="d-none" style="color:rgba(255,255,255,0.22); font-size:11px;" aria-hidden="true">&middot;</span>
                        <button type="button" id="moDetailsLinkedTiersTopCollapse" class="mo-collapse-header-btn d-none" aria-expanded="false">Show less</button>
                    </div>
                </div>
                <div id="moDetailsLinkedTiersList"></div>
            </div>

            {{-- 1B. Services Included --}}
            <div id="moDetailsServicesSection">
                <div class="d-flex align-items-center justify-content-between gap-2 mb-2">
                    <div id="moDetailsServicesEyebrow" class="mo-drawer-eyebrow mb-0">Services Included</div>
                    <div class="d-inline-flex align-items-center gap-2 flex-shrink-0">
                        <span id="moDetailsServicesCount" class="small mo-num d-none" style="font-size:11px; color:rgba(255,255,255,0.45);"></span>
                        <span id="moDetailsServicesTopSep" class="d-none" style="color:rgba(255,255,255,0.22); font-size:11px;" aria-hidden="true">&middot;</span>
                        <button type="button" id="moDetailsServicesTopCollapse" class="mo-collapse-header-btn d-none" aria-expanded="false">Show less</button>
                        @if ($canEditOffers)
                            <button type="button" id="moDetailsEditServicesBtn" class="btn btn-link p-0" style="font-size:11.5px; color:#e5b8a8; text-decoration:none; font-weight:600;">
                                Edit Items &rarr;
                            </button>
                        @endif
                    </div>
                </div>
                <div id="moDetailsServicesList"></div>
                <div id="moDetailsServicesEmpty" class="small py-2 d-none" style="color:#8f7a73;">
                    No itemized services added yet.
                </div>
            </div>

            {{-- 2. Pricing Breakdown --}}
            <div class="mo-drawer-section-divider">
                <div class="mo-drawer-eyebrow">Pricing Breakdown</div>
                <div class="mo-details-price-hero">
                    <div class="d-flex align-items-baseline justify-content-between flex-wrap gap-2">
                        <div>
                            <div style="font-size:11px; color:rgba(255,255,255,0.48); margin-bottom:2px;">Offer Price</div>
                            <div id="moDetailsPriceMain" class="mo-details-price-main mo-num"></div>
                        </div>
                        <div id="moDetailsSavingsWrap" class="text-end d-none">
                            <div class="mo-num" style="font-size:12px; color:#9e8780;">
                                Regular Value <span id="moDetailsRegularVal" style="text-decoration:line-through;"></span>
                            </div>
                            <span id="moDetailsSavingsBadge" class="mo-badge mt-1" style="background:rgba(52,211,153,0.14); border:1px solid rgba(52,211,153,0.32); color:#6ee7b7; font-size:10.5px; padding:2px 8px;"></span>
                        </div>
                    </div>
                    <div id="moDetailsPricingNotesWrap" class="mt-3 pt-2.5 d-none" style="border-top:1px solid rgba(255,255,255,0.06);">
                        <div style="font-size:10.5px; font-weight:600; text-transform:uppercase; letter-spacing:0.08em; color:rgba(255,255,255,0.42); margin-bottom:4px;">Tier &amp; Pricing Notes</div>
                        <div id="moDetailsPricingNotes" style="font-size:12.5px; line-height:1.5; color:rgba(255,255,255,0.78); white-space:pre-line;"></div>
                    </div>
                </div>
            </div>

            {{-- 3. Validity, Branches & Terms --}}
            <div class="mo-drawer-section-divider">
                <div class="mo-drawer-eyebrow">Validity, Branches &amp; Terms</div>
                <div class="mo-details-meta-grid">
                    <div>
                        <div class="mo-details-meta-label">Branches</div>
                        <div id="moDetailsBranches" class="mo-details-meta-val"></div>
                    </div>
                    <div>
                        <div class="mo-details-meta-label">Offer Type</div>
                        <div id="moDetailsOfferType" class="mo-details-meta-val"></div>
                    </div>
                    <div>
                        <div class="mo-details-meta-label">Validity Window</div>
                        <div id="moDetailsValidity" class="mo-details-meta-val mo-num"></div>
                    </div>
                    <div>
                        <div class="mo-details-meta-label">Status</div>
                        <div id="moDetailsStatus" class="mo-details-meta-val"></div>
                    </div>
                </div>

                <div style="font-size:10.5px; font-weight:600; text-transform:uppercase; letter-spacing:0.08em; color:rgba(255,255,255,0.44); margin-bottom:6px;">Terms &amp; Conditions</div>
                <ul id="moDetailsTermsList" class="mb-0" style="padding-left:16px; color:rgba(255,255,255,0.76); line-height:1.55; font-size:12.5px;"></ul>

                <div id="moDetailsStaffNotesWrap" class="mt-3 pt-3 d-none" style="border-top:1px solid rgba(255,255,255,0.06);">
                    <div style="font-size:10.5px; font-weight:600; text-transform:uppercase; letter-spacing:0.08em; color:#d4a373; margin-bottom:4px;">Internal Staff Notes</div>
                    <div id="moDetailsStaffNotes" style="font-size:12.5px; line-height:1.5; color:#e8cfa9; white-space:pre-line;"></div>
                </div>

                @if ($canManageOfferPlan)
                <div id="moDetailsAssetsSection" class="mo-drawer-section-divider">
                    <div class="mo-drawer-eyebrow">Production Assets</div>

                    {{-- Graphic Post --}}
                    <div class="mo-drawer-asset-row">
                        <div class="mo-drawer-asset-top">
                            <span class="mo-drawer-asset-label">Graphic Post</span>
                            <select id="moDrawerGpStatus" class="mo-plan-inline-select js-mo-drawer-asset-select" data-field="flyer_status" aria-label="Graphic Post status">
                                @foreach ($graphicPostStatuses as $gpK => $gpLbl)
                                    <option value="{{ $gpK }}">{{ $gpLbl }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="mo-drawer-asset-note-row">
                            <input type="text" id="moDrawerGpNote" class="form-control form-control-sm mo-drawer-asset-note-input js-mo-drawer-asset-note" data-field="flyer_audit_note" maxlength="2000" placeholder="Graphic post note (optional)...">
                        </div>
                    </div>

                    {{-- Shared Umbrella Notice (shown when Videos & Ads are shared with a parent offer) --}}
                    <div id="moDrawerSharedAssetsNotice" class="mo-drawer-asset-row d-none">
                        <div class="d-flex align-items-center justify-content-between gap-2 flex-wrap">
                            <span class="mo-drawer-asset-label">Videos &amp; Ad Creatives</span>
                            <span id="moDrawerSharedAssetsBadge" class="mo-shared-quota-pill"></span>
                        </div>
                        <div id="moDrawerSharedAssetsSub" class="small mt-1" style="color:#9e8780; font-size:11.5px;"></div>
                    </div>

                    {{-- Videos + Ad Creatives (editable when not shared) --}}
                    <div id="moDrawerOwnVideoAdWrap">
                        <div class="mo-drawer-asset-row">
                            <div class="mo-drawer-asset-top">
                                <span class="mo-drawer-asset-label">Videos</span>
                                <div class="d-flex align-items-center gap-2">
                                    <select id="moDrawerVideoStatus" class="mo-plan-inline-select js-mo-drawer-asset-select" data-field="video_status" aria-label="Video status">
                                        @foreach ($videoStatuses as $vK => $vLbl)
                                            <option value="{{ $vK }}">{{ $vLbl }}</option>
                                        @endforeach
                                    </select>
                                    <span id="moDrawerVideoStepperGroup" class="mo-stepper-group mo-num">
                                        <button type="button" id="moDrawerVideoDecBtn" class="mo-stepper-btn js-mo-drawer-step" data-field="videos_done" data-delta="-1" aria-label="Decrease videos count">&minus;</button>
                                        <span id="moDrawerVideoCount" class="mo-stepper-val">0</span>
                                        <button type="button" id="moDrawerVideoIncBtn" class="mo-stepper-btn js-mo-drawer-step" data-field="videos_done" data-delta="1" aria-label="Increase videos count">+</button>
                                    </span>
                                </div>
                            </div>
                            <div class="mo-drawer-asset-note-row">
                                <input type="text" id="moDrawerVideoNote" class="form-control form-control-sm mo-drawer-asset-note-input js-mo-drawer-asset-note" data-field="video_audit_note" maxlength="2000" placeholder="Video production or revision note (optional)...">
                            </div>
                        </div>

                        <div class="mo-drawer-asset-row">
                            <div class="mo-drawer-asset-top">
                                <span class="mo-drawer-asset-label">Ad Creatives</span>
                                <div class="d-flex align-items-center gap-2">
                                    <select id="moDrawerAdStatus" class="mo-plan-inline-select js-mo-drawer-asset-select" data-field="ad_creative_status" aria-label="Ad Creative status">
                                        @foreach ($adCreativeStatuses as $aK => $aLbl)
                                            <option value="{{ $aK }}">{{ $aLbl }}</option>
                                        @endforeach
                                    </select>
                                    <span id="moDrawerAdStepperGroup" class="mo-stepper-group mo-num">
                                        <button type="button" id="moDrawerAdDecBtn" class="mo-stepper-btn js-mo-drawer-step" data-field="ad_creatives_done" data-delta="-1" aria-label="Decrease ad creatives count">&minus;</button>
                                        <span id="moDrawerAdCount" class="mo-stepper-val">0</span>
                                        <button type="button" id="moDrawerAdIncBtn" class="mo-stepper-btn js-mo-drawer-step" data-field="ad_creatives_done" data-delta="1" aria-label="Increase ad creatives count">+</button>
                                    </span>
                                </div>
                            </div>
                            <div class="mo-drawer-asset-note-row">
                                <input type="text" id="moDrawerAdNote" class="form-control form-control-sm mo-drawer-asset-note-input js-mo-drawer-asset-note" data-field="ad_creative_audit_note" maxlength="2000" placeholder="Ad creative note or fix details (optional)...">
                            </div>
                        </div>
                    </div>
                </div>
                @endif
            </div>
        </div>
    </div>
</aside>

{{-- SHARED DARK-LUXURY GRAPHIC POST PREVIEW MODAL (IMAGES + EMBEDDED PDF) --}}
<div id="moFlyerPreviewModal" class="mo-lightbox" role="dialog" aria-modal="true" aria-labelledby="moFlyerPreviewTitle" aria-hidden="true">
    <div class="mo-lightbox-panel">
        <div class="mo-lightbox-head">
            <div class="min-w-0">
                <h5 id="moFlyerPreviewTitle" class="fw-semibold mb-1 text-truncate" style="color:#f8efe6; font-size:17px;">Graphic Post</h5>
                <div id="moFlyerPreviewMeta" class="small mo-num" style="color:#a8938b;"></div>
            </div>
            <button type="button" id="moFlyerPreviewCloseBtn" class="btn-close btn-close-white" aria-label="Close Graphic Post Viewer"></button>
        </div>
        <div class="mo-lightbox-body">
            <img id="moFlyerPreviewImg" class="mo-lightbox-img d-none" src="" alt="Graphic Post Preview">
            <iframe id="moFlyerPreviewPdf" class="mo-flyer-pdf-frame d-none" src="" title="Graphic Post PDF"></iframe>
        </div>
        <div class="mo-lightbox-foot">
            <div class="d-flex align-items-center flex-wrap gap-2">
                <a href="#" id="moFlyerPreviewNewTabLink" target="_blank" rel="noopener" class="mo-graphic-btn is-primary">
                    <i class="bx bx-link-external"></i>
                    <span>Open in New Tab</span>
                </a>
                <a href="#" id="moFlyerPreviewDownloadLink" class="mo-graphic-btn" download>
                    <i class="bx bx-download"></i>
                    <span>Download</span>
                </a>
            </div>
            @if ($canManageOfferPlan)
                <div class="d-flex align-items-center flex-wrap gap-2">
                    <button type="button" id="moFlyerPreviewReplaceBtn" class="mo-graphic-btn">
                        <i class="bx bx-refresh"></i>
                        <span>Replace</span>
                    </button>
                    <button type="button" id="moFlyerPreviewRemoveBtn" class="mo-graphic-btn is-danger">
                        <i class="bi bi-trash"></i>
                        <span>Remove</span>
                    </button>
                </div>
            @endif
        </div>
    </div>
</div>

@if ($canDeleteOffers)
    <form id="moDrawerDeleteForm" method="POST" class="d-none">
        @csrf
        @method('DELETE')
    </form>
@endif

@if ($canManageOfferPlan)
    <input type="file" id="moQuickFlyerFileInput" class="d-none" accept=".pdf,.png,.jpg,.jpeg,.webp,.svg,application/pdf,image/png,image/jpeg,image/webp,image/svg+xml">
@endif

{{-- SLEEK DARK GRAPHIC POST LIGHTBOX MODAL (ALL OPERATIONAL ROLES) --}}
<div id="moGraphicLightbox" class="mo-lightbox" role="dialog" aria-modal="true" aria-labelledby="moLightboxTitle" aria-hidden="true">
    <div class="mo-lightbox-panel">
        <div class="mo-lightbox-head">
            <div class="min-w-0">
                <h5 id="moLightboxTitle" class="fw-semibold mb-1 text-truncate" style="color:#f8efe6; font-size:17px;">Offer Graphic</h5>
                <div id="moLightboxMeta" class="small mo-num" style="color:#a8938b;"></div>
            </div>
            <div class="d-flex align-items-center gap-3 flex-shrink-0">
                <div id="moLightboxPrice" class="mo-num fw-bold" style="color:#f3d9a4; font-size:18px;"></div>
                <button type="button" id="moLightboxCloseBtn" class="btn-close btn-close-white" aria-label="Close Graphic Viewer"></button>
            </div>
        </div>
        <div class="mo-lightbox-body">
            <img id="moLightboxImg" class="mo-lightbox-img" src="" alt="Offer Graphic Post">
        </div>
        <div class="mo-lightbox-foot">
            <div class="d-flex align-items-center flex-wrap gap-2">
                <button type="button" id="moLightboxCopyBtn" class="mo-graphic-btn is-primary">
                    <i class="bx bx-copy"></i>
                    <span class="js-mo-graphic-copy-label">Copy Image</span>
                </button>
                <a href="#" id="moLightboxDownloadLink" class="mo-graphic-btn" download>
                    <i class="bx bx-download"></i>
                    <span>Download</span>
                </a>
            </div>
            @if ($canManageOfferGraphics)
                <div class="d-flex align-items-center flex-wrap gap-2">
                    <button type="button" id="moLightboxReplaceBtn" class="mo-graphic-btn">
                        <i class="bx bx-refresh"></i>
                        <span>Replace</span>
                    </button>
                    <button type="button" id="moLightboxRemoveBtn" class="mo-graphic-btn is-danger">
                        <i class="bi bi-trash"></i>
                        <span>Remove</span>
                    </button>
                </div>
            @endif
        </div>
    </div>
</div>

@if ($canManageOfferGraphics)
    <input type="file" id="moQuickGraphicFileInput" class="d-none" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">
@endif

{{-- 3-TAB ADD / EDIT MONTHLY OFFER MODAL (SERVICES FULL EDIT / ADMIN ONLY) --}}
@if ($canEditOffers)
<div class="modal fade mo-modal" id="monthlyOfferModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <form method="POST" action="{{ route('offers.store') }}" id="monthlyOfferForm" enctype="multipart/form-data" novalidate>
                @csrf
                <input type="hidden" name="_method" id="moFormMethod" value="POST">
                <div class="modal-header">
                    <div>
                        <h5 class="modal-title fw-bold mb-0" id="moModalTitle">Add Monthly Offer</h5>
                        <div class="small" style="color:#9e8780;">Master Offer Playbook &middot; Basics, 7-Pillar Architecture &amp; Scripts</div>
                    </div>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>

                {{-- 3-Tab Step Bar --}}
                <div class="mo-step-bar" id="moModalTabs" role="tablist">
                    <button type="button" class="mo-step-tab active" data-mo-step="1">
                        <span class="mo-step-num">1</span>
                        <span>Basics, Price &amp; T&amp;Cs</span>
                        <span class="mo-tab-err-dot {{ $hasOfferTab1Err ? '' : 'd-none' }}" data-step-err="1"></span>
                    </button>
                    <button type="button" class="mo-step-tab" data-mo-step="2">
                        <span class="mo-step-num">2</span>
                        <span>7-Pillar Architecture</span>
                        <span style="font-size:10px; color:#f3d9a4; font-weight:700;">7 Req</span>
                        <span class="mo-tab-err-dot {{ $hasOfferTab2Err ? '' : 'd-none' }}" data-step-err="2"></span>
                    </button>
                    <button type="button" class="mo-step-tab" data-mo-step="3">
                        <span class="mo-step-num">3</span>
                        <span>Scripts &amp; Graphic</span>
                        <span class="mo-tab-err-dot {{ $hasOfferTab3Err ? '' : 'd-none' }}" data-step-err="3"></span>
                    </button>
                </div>

                <div class="modal-body" style="max-height: 62vh; overflow-y: auto;">
                    <div id="moClientValidationBanner" class="alert py-2 px-3 mb-3 d-none" style="background:rgba(251,113,133,0.12); border:1px solid rgba(251,113,133,0.34); color:#fda4af; border-radius:10px; font-size:12.5px;"></div>

                    {{-- TAB 1: BASICS, PRICE & T&CS --}}
                    <div class="mo-step-pane" data-mo-step-pane="1">
                        <div class="row g-3">
                            <div class="col-12">
                                <label class="form-label small text-muted" for="moTitle">Offer Title <span style="color:#fda4af;">*</span></label>
                                <input type="text" name="title" id="moTitle" class="form-control mo-input" data-mo-required="1" data-mo-label="Offer Title" maxlength="255" placeholder="e.g. November Glass-Hair Botox Experience" value="{{ old('title') }}">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small text-muted" for="moCategory">Category <span style="color:#fda4af;">*</span></label>
                                <select name="category" id="moCategory" class="form-select mo-select" data-mo-required="1" data-mo-label="Category">
                                    <option value="">Choose a category...</option>
                                    @foreach ($offerCategories as $catKey => $catLabel)
                                        <option value="{{ $catKey }}" {{ old('category') === $catKey ? 'selected' : '' }}>{{ $catLabel }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small text-muted" for="moOfferType">Offer Type <span style="color:#fda4af;">*</span></label>
                                <select name="offer_type" id="moOfferType" class="form-select mo-select" data-mo-required="1" data-mo-label="Offer Type">
                                    <option value="combo" {{ old('offer_type', 'combo') === 'combo' ? 'selected' : '' }}>Linked Combo</option>
                                    <option value="service_freebie" {{ old('offer_type') === 'service_freebie' ? 'selected' : '' }}>Linked Service + Freebies</option>
                                    <option value="standalone" {{ old('offer_type') === 'standalone' ? 'selected' : '' }}>Selected Service(s) / Standalone Offer</option>
                                </select>
                            </div>

                            {{-- Searchable Multi-Select Linked Combo Picker --}}
                            <div class="col-12" id="moComboWrap">
                                <div class="d-flex align-items-baseline justify-content-between gap-2 mb-1">
                                    <label class="form-label small text-muted mb-0" for="moComboSearchInput">Select Combo(s) (price &amp; services sync live) <span style="color:#fda4af;">*</span></label>
                                    <span class="small" style="font-size:11px; color:#8f7a73;">Pick 1 or multiple tiers</span>
                                </div>
                                <div class="mo-svc-picker" id="moComboPickerBox">
                                    <div id="moComboSelectedStrip" class="mo-svc-selected-strip d-none">
                                        <div class="d-flex align-items-center justify-content-between gap-2">
                                            <span id="moComboSelectedCount" class="small mo-num fw-semibold" style="font-size:11.5px; color:#f3d9a4;">0 combos selected</span>
                                            <button type="button" id="moComboClearAllBtn" class="btn btn-link p-0 d-none" style="font-size:11.5px; color:#d98f83; text-decoration:none;">Clear all</button>
                                        </div>
                                        <div id="moComboSelectedPills" class="d-flex flex-wrap gap-1"></div>
                                    </div>

                                    <div class="mo-svc-search-bar" id="moComboTriggerBar">
                                        <i class="bx bx-search" style="color:#9e8780; font-size:15px;"></i>
                                        <input type="text" id="moComboSearchInput" class="mo-svc-search-input" placeholder="Search combos by name, service, or price..." autocomplete="off">
                                        <button type="button" id="moComboSearchClear" class="mo-svc-search-clear d-none" aria-label="Clear combo search">&times;</button>
                                        <button type="button" id="moComboToggleBtn" class="mo-svc-toggle-btn" aria-expanded="false" aria-controls="moComboDropdownPanel" aria-label="Toggle combos list">
                                            <i class="bx bx-chevron-down"></i>
                                        </button>
                                    </div>

                                    <div id="moComboDropdownPanel" class="d-none">
                                        <div id="moComboList" class="mo-svc-list">
                                            @forelse ($combosList as $cb)
                                                @php
                                                    $cbPriceNum = round((float) $cb->price, 2);
                                                    $cbPriceFmt = \App\Models\MonthlyOffer::formatQarNumber($cbPriceNum);
                                                    $cbSvcNames = $cb->services->pluck('name')->values()->all();
                                                    $cbSubParts = [];
                                                    if ($cb->quantity_included && $cb->quantity_included < count($cbSvcNames)) {
                                                        $cbSubParts[] = "Choose {$cb->quantity_included} of " . count($cbSvcNames);
                                                    } else {
                                                        $cbSubParts[] = count($cbSvcNames) . ' ' . (count($cbSvcNames) === 1 ? 'service' : 'services');
                                                    }
                                                    if (! empty($cbSvcNames)) {
                                                        $cbSubParts[] = implode(', ', array_slice($cbSvcNames, 0, 2)) . (count($cbSvcNames) > 2 ? ' +' . (count($cbSvcNames) - 2) : '');
                                                    }
                                                    $cbSubtitle = implode(' · ', $cbSubParts);
                                                    $cbChecked = in_array((int) $cb->id, $oldComboIds, true);
                                                @endphp
                                                <label class="mo-svc-row {{ $cbChecked ? 'is-selected' : '' }}"
                                                       data-combo-row="1"
                                                       data-combo-id="{{ $cb->id }}"
                                                       data-combo-search="{{ strtolower($cb->name . ' ' . $cbPriceFmt . ' ' . implode(' ', $cbSvcNames)) }}">
                                                    <span class="d-flex align-items-center gap-2 min-w-0">
                                                        <input type="checkbox"
                                                               name="combo_ids[]"
                                                               value="{{ $cb->id }}"
                                                               class="mo-svc-checkbox js-mo-combo-check"
                                                               data-pkg-name="{{ $cb->name }}"
                                                               data-pkg-price="{{ $cbPriceNum }}"
                                                               data-pkg-price-fmt="{{ $cbPriceFmt }}"
                                                               data-pkg-sub="{{ $cbSubtitle }}"
                                                               data-pkg-services='@json($cbSvcNames)'
                                                               {{ $cbChecked ? 'checked' : '' }}>
                                                        <span class="min-w-0">
                                                            <span class="d-block fw-semibold text-truncate" style="font-size:12.5px; color:#f8efe6;">{{ $cb->name }}</span>
                                                            <span class="d-block text-truncate" style="font-size:11px; color:#9e8780;">{{ $cbSubtitle }}</span>
                                                        </span>
                                                    </span>
                                                    <span class="small mo-num fw-semibold flex-shrink-0" style="font-size:12px; color:#e5b8a8;">
                                                        {{ $cbPriceFmt }} QAR
                                                    </span>
                                                </label>
                                            @empty
                                                <div class="text-center py-3 small" style="color:#8f7a73;">No combos available in the catalog yet.</div>
                                            @endforelse
                                            <div id="moComboEmptySearch" class="text-center py-3 small d-none" style="color:#8f7a73;">No combos match your search.</div>
                                        </div>

                                        <div class="mo-svc-dropdown-footer">
                                            <span id="moComboFooterHint" class="small mo-num" style="font-size:11.5px; color:#9e8780;">Select one or more combos</span>
                                            <button type="button" id="moComboDoneBtn" class="mo-svc-done-btn">Done</button>
                                        </div>
                                    </div>
                                </div>
                                <div id="moComboSyncPreview" class="mo-picker-sync-preview mo-num d-none"></div>
                            </div>

                            {{-- Searchable Multi-Select Linked Service + Freebies Picker --}}
                            <div class="col-12 d-none" id="moFreebieWrap">
                                <div class="d-flex align-items-baseline justify-content-between gap-2 mb-1">
                                    <label class="form-label small text-muted mb-0" for="moFreebieSearchInput">Select Service + Freebies Package(s) (price &amp; freebies sync live) <span style="color:#fda4af;">*</span></label>
                                    <span class="small" style="font-size:11px; color:#8f7a73;">Pick 1 or multiple length tiers</span>
                                </div>
                                <div class="mo-svc-picker" id="moFreebiePickerBox">
                                    <div id="moFreebieSelectedStrip" class="mo-svc-selected-strip d-none">
                                        <div class="d-flex align-items-center justify-content-between gap-2">
                                            <span id="moFreebieSelectedCount" class="small mo-num fw-semibold" style="font-size:11.5px; color:#f3d9a4;">0 packages selected</span>
                                            <button type="button" id="moFreebieClearAllBtn" class="btn btn-link p-0 d-none" style="font-size:11.5px; color:#d98f83; text-decoration:none;">Clear all</button>
                                        </div>
                                        <div id="moFreebieSelectedPills" class="d-flex flex-wrap gap-1"></div>
                                    </div>

                                    <div class="mo-svc-search-bar" id="moFreebieTriggerBar">
                                        <i class="bx bx-search" style="color:#9e8780; font-size:15px;"></i>
                                        <input type="text" id="moFreebieSearchInput" class="mo-svc-search-input" placeholder="Search packages by name, length, or price..." autocomplete="off">
                                        <button type="button" id="moFreebieSearchClear" class="mo-svc-search-clear d-none" aria-label="Clear package search">&times;</button>
                                        <button type="button" id="moFreebieToggleBtn" class="mo-svc-toggle-btn" aria-expanded="false" aria-controls="moFreebieDropdownPanel" aria-label="Toggle packages list">
                                            <i class="bx bx-chevron-down"></i>
                                        </button>
                                    </div>

                                    <div id="moFreebieDropdownPanel" class="d-none">
                                        <div id="moFreebieList" class="mo-svc-list">
                                            @forelse ($freebiesList as $fp)
                                                @php
                                                    $fpPriceNum = round((float) $fp->price, 2);
                                                    $fpPriceFmt = \App\Models\MonthlyOffer::formatQarNumber($fpPriceNum);
                                                    $fpAnchorName = trim((string) ($fp->anchorService?->name ?? ''));
                                                    $fpChoices = (int) $fp->effective_choices_count;
                                                    $fpEligibleNames = $fp->eligibleServices->pluck('name')->values()->all();
                                                    $fpSubParts = [];
                                                    if ($fpAnchorName !== '') {
                                                        $fpSubParts[] = $fpAnchorName;
                                                    }
                                                    $fpSubParts[] = "{$fpChoices} free";
                                                    if (! empty($fpEligibleNames)) {
                                                        $fpSubParts[] = count($fpEligibleNames) . ' eligible';
                                                    }
                                                    $fpSubtitle = implode(' · ', $fpSubParts);
                                                    $fpChecked = in_array((int) $fp->id, $oldFreebieIds, true);
                                                @endphp
                                                <label class="mo-svc-row {{ $fpChecked ? 'is-selected' : '' }}"
                                                       data-freebie-row="1"
                                                       data-freebie-id="{{ $fp->id }}"
                                                       data-freebie-search="{{ strtolower($fp->name . ' ' . $fpAnchorName . ' ' . $fpPriceFmt . ' ' . $fpChoices . ' free ' . implode(' ', $fpEligibleNames)) }}">
                                                    <span class="d-flex align-items-center gap-2 min-w-0">
                                                        <input type="checkbox"
                                                               name="service_freebie_package_ids[]"
                                                               value="{{ $fp->id }}"
                                                               class="mo-svc-checkbox js-mo-freebie-check"
                                                               data-pkg-name="{{ $fp->name }}"
                                                               data-pkg-price="{{ $fpPriceNum }}"
                                                               data-pkg-price-fmt="{{ $fpPriceFmt }}"
                                                               data-pkg-anchor="{{ $fpAnchorName }}"
                                                               data-pkg-choices="{{ $fpChoices }}"
                                                               data-pkg-freebies='@json($fpEligibleNames)'
                                                               {{ $fpChecked ? 'checked' : '' }}>
                                                        <span class="min-w-0">
                                                            <span class="d-block fw-semibold text-truncate" style="font-size:12.5px; color:#f8efe6;">{{ $fp->name }}</span>
                                                            <span class="d-block text-truncate" style="font-size:11px; color:#9e8780;">{{ $fpSubtitle }}</span>
                                                        </span>
                                                    </span>
                                                    <span class="small mo-num fw-semibold flex-shrink-0" style="font-size:12px; color:#e5b8a8;">
                                                        {{ $fpPriceFmt }} QAR
                                                    </span>
                                                </label>
                                            @empty
                                                <div class="text-center py-3 small" style="color:#8f7a73;">No Service + Freebies packages available yet.</div>
                                            @endforelse
                                            <div id="moFreebieEmptySearch" class="text-center py-3 small d-none" style="color:#8f7a73;">No packages match your search.</div>
                                        </div>

                                        <div class="mo-svc-dropdown-footer">
                                            <span id="moFreebieFooterHint" class="small mo-num" style="font-size:11.5px; color:#9e8780;">Select one or more packages</span>
                                            <button type="button" id="moFreebieDoneBtn" class="mo-svc-done-btn">Done</button>
                                        </div>
                                    </div>
                                </div>
                                <div id="moFreebieSyncPreview" class="mo-picker-sync-preview mo-num d-none"></div>
                            </div>

                            {{-- Collapsible Searchable Single / Multi-Service Catalog Picker --}}
                            <div class="col-12 d-none" id="moServicePickerWrap">
                                <div class="d-flex align-items-baseline justify-content-between gap-2 mb-1">
                                    <label class="form-label small text-muted mb-0" for="moSvcSearchInput">Select Service(s) from Catalog</label>
                                    <span class="small" style="font-size:11px; color:#8f7a73;">Pick one or multiple services &middot; names sync live</span>
                                </div>
                                <div class="mo-svc-picker" id="moSvcPickerBox">
                                    <div id="moSvcSelectedStrip" class="mo-svc-selected-strip d-none">
                                        <div class="d-flex align-items-center justify-content-between gap-2">
                                            <span id="moSvcSelectedCount" class="small mo-num fw-semibold" style="font-size:11.5px; color:#f3d9a4;">0 services selected</span>
                                            <button type="button" id="moSvcClearAllBtn" class="btn btn-link p-0 d-none" style="font-size:11.5px; color:#d98f83; text-decoration:none;">Clear all</button>
                                        </div>
                                        <div id="moSvcSelectedPills" class="d-flex flex-wrap gap-1"></div>
                                    </div>

                                    <div class="mo-svc-search-bar" id="moSvcTriggerBar">
                                        <i class="bx bx-search" style="color:#9e8780; font-size:15px;"></i>
                                        <input type="text" id="moSvcSearchInput" class="mo-svc-search-input" placeholder="Search or select services..." autocomplete="off">
                                        <button type="button" id="moSvcSearchClear" class="mo-svc-search-clear d-none" aria-label="Clear service search">&times;</button>
                                        <button type="button" id="moSvcToggleBtn" class="mo-svc-toggle-btn" aria-expanded="false" aria-controls="moSvcDropdownPanel" aria-label="Toggle services list">
                                            <i class="bx bx-chevron-down"></i>
                                        </button>
                                    </div>

                                    <div id="moSvcDropdownPanel" class="d-none">
                                        <div id="moSvcList" class="mo-svc-list">
                                            @forelse ($catalogServicesList as $svc)
                                                @php
                                                    $catName = $svc->category?->name ?? 'Uncategorized';
                                                    $isChecked = in_array((int) $svc->id, $oldServiceIds, true);
                                                @endphp
                                                <label class="mo-svc-row {{ $isChecked ? 'is-selected' : '' }}"
                                                       data-svc-row="1"
                                                       data-svc-id="{{ $svc->id }}"
                                                       data-svc-name="{{ $svc->name }}"
                                                       data-svc-search="{{ strtolower($svc->name . ' ' . $catName) }}">
                                                    <span class="d-flex align-items-center gap-2 min-w-0">
                                                        <input type="checkbox"
                                                               name="service_ids[]"
                                                               value="{{ $svc->id }}"
                                                               class="mo-svc-checkbox js-mo-svc-check"
                                                               data-svc-name="{{ $svc->name }}"
                                                               {{ $isChecked ? 'checked' : '' }}>
                                                        <span class="min-w-0">
                                                            <span class="d-block fw-semibold text-truncate" style="font-size:12.5px; color:#f8efe6;">{{ $svc->name }}</span>
                                                            <span class="d-block" style="font-size:11px; color:#9e8780;">{{ $catName }}@if ($svc->duration) &middot; {{ $svc->duration }} min @endif</span>
                                                        </span>
                                                    </span>
                                                    <span class="small mo-num fw-semibold flex-shrink-0" style="font-size:12px; color:#e5b8a8;">
                                                        {{ number_format((float) $svc->price, 0) }} QAR
                                                    </span>
                                                </label>
                                            @empty
                                                <div class="text-center py-3 small" style="color:#8f7a73;">No services available in the catalog yet.</div>
                                            @endforelse
                                            <div id="moSvcEmptySearch" class="text-center py-3 small d-none" style="color:#8f7a73;">No services match your search.</div>
                                        </div>

                                        <div class="mo-svc-dropdown-footer">
                                            <span id="moSvcFooterHint" class="small mo-num" style="font-size:11.5px; color:#9e8780;">Select one or more services</span>
                                            <button type="button" id="moSvcDoneBtn" class="mo-svc-done-btn">Done</button>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="col-md-4" id="moPromoPriceWrap">
                                <label class="form-label small text-muted" for="moPromoPrice">Promo Price (QAR) <span class="d-none" id="moPriceReqStar" style="color:#fda4af;">*</span></label>
                                <input type="number" step="0.01" min="0" name="promo_price_qar" id="moPromoPrice" class="form-control mo-input mo-num" data-mo-label="Promo Price (QAR)" placeholder="Auto-synced" value="{{ old('promo_price_qar') }}">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small text-muted" for="moPriceLabel">Price Label (optional)</label>
                                <input type="text" name="price_label" id="moPriceLabel" class="form-control mo-input" maxlength="80" placeholder="e.g. 299–399 QAR, Free, Price TBD" value="{{ old('price_label') }}">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small text-muted" for="moBranchScope">Branch Scope <span style="color:#fda4af;">*</span></label>
                                <select name="branch_scope" id="moBranchScope" class="form-select mo-select" data-mo-required="1" data-mo-label="Branch Scope">
                                    @foreach ($branchScopes as $bKey => $bLabel)
                                        <option value="{{ $bKey }}" {{ old('branch_scope', 'all') === $bKey ? 'selected' : '' }}>{{ $bLabel }}</option>
                                    @endforeach
                                </select>
                            </div>

                            <div class="col-12" id="moCustomItemsWrap">
                                <div class="d-flex align-items-center justify-content-between gap-2 mb-1">
                                    <label class="form-label small text-muted mb-0">Included Services &amp; Free Add-Ons (structured list)</label>
                                    <button type="button" id="moAddServiceItemBtn" class="btn btn-link p-0" style="font-size:11.5px; color:#e5b8a8; text-decoration:none; font-weight:600;">
                                        + Add Item
                                    </button>
                                </div>
                                <input type="hidden" name="service_items_present" value="1">
                                <div id="moServiceItemsContainer"></div>
                                <div class="small" style="font-size:11px; color:#8f7a73; margin-top:4px;">Shown in the drawer&rsquo;s Offer Details tab alongside any linked catalog services.</div>
                            </div>

                            <div class="col-md-5">
                                <label class="form-label small text-muted" for="moFunnelRole">Funnel Role (optional)</label>
                                <input type="text" name="funnel_role" id="moFunnelRole" class="form-control mo-input" maxlength="80" placeholder="e.g. Front-end lead magnet, High-margin core" value="{{ old('funnel_role') }}">
                            </div>
                            <div class="col-md-7">
                                <label class="form-label small text-muted">Channels (select one or more)</label>
                                <div class="mo-modal-ch-grid" id="moModalChannelsGrid">
                                    @foreach ($channelOptions as $chOpt)
                                        <label class="mo-modal-ch-pill">
                                            <input type="checkbox" name="channels[]" value="{{ $chOpt }}" class="js-mo-modal-ch-check" {{ $chOpt === 'Organic' ? 'checked' : '' }}>
                                            <span>{{ $chOpt }}</span>
                                        </label>
                                    @endforeach
                                </div>
                            </div>

                            <div class="col-md-6">
                                <label class="form-label small text-muted" for="moValidFrom">Valid From (Qatar Date) <span style="color:#fda4af;">*</span></label>
                                <input type="date" name="valid_from" id="moValidFrom" class="form-control mo-input mo-num" data-mo-required="1" data-mo-label="Valid From"
                                    value="{{ old('valid_from', $todayQatar->copy()->startOfMonth()->toDateString()) }}">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small text-muted" for="moValidUntil">Valid Until (Qatar Date) <span style="color:#fda4af;">*</span></label>
                                <input type="date" name="valid_until" id="moValidUntil" class="form-control mo-input mo-num" data-mo-required="1" data-mo-label="Valid Until"
                                    value="{{ old('valid_until', $todayQatar->copy()->endOfMonth()->toDateString()) }}">
                            </div>

                            <div class="col-12">
                                <div class="mo-tcs-callout" id="moTcsInfoBar">
                                    <div class="mo-tcs-header" id="moTcsHeaderToggle" role="button" tabindex="0" aria-expanded="true" aria-controls="moTcsBody">
                                        <div class="d-flex align-items-center gap-2 min-w-0" style="color:#f3d9a4; font-size:12px; font-weight:700;">
                                            <i class="bx bx-info-circle fs-6 flex-shrink-0"></i>
                                            <span id="moTcsTitleExpanded">Make sure to specify (if applicable):</span>
                                            <span id="moTcsTitleMinimized" class="d-none text-truncate" style="font-weight:600; color:#e5d2c9;">
                                                Make sure to specify: <span style="font-weight:400; color:#b8a29a;">Free services, color shades &amp; freebie timeframe</span>
                                            </span>
                                        </div>
                                        <span class="mo-tcs-toggle-pill" id="moTcsToggleLabel">Minimize &#9652;</span>
                                    </div>
                                    <div id="moTcsBody" class="mt-2">
                                        <ul class="mb-2 ps-3" style="font-size:11.5px; color:#cbb8b0; line-height:1.5;">
                                            <li><strong style="color:#f2e6e1;">Free Services List:</strong> Exact complimentary services included in the offer.</li>
                                            <li><strong style="color:#f2e6e1;">Global Hair Color Shades:</strong> Which shades are included or excluded (e.g., standard single-process global shades vs. fashion tones / bleach / highlights).</li>
                                            <li><strong style="color:#f2e6e1;">Pending Free Services Timeframe:</strong> How many days the client has to claim any pending/unused free services (e.g., same visit only, or valid within 14/30 days).</li>
                                        </ul>
                                        <div class="d-flex flex-wrap gap-1 pt-1">
                                            <button type="button" class="mo-tcs-chip js-mo-tcs-chip" data-tcs-line="Complimentary services included: [list exact free services]">+ Free Services</button>
                                            <button type="button" class="mo-tcs-chip js-mo-tcs-chip" data-tcs-line="Global hair color shades: [specify included/excluded shades]">+ Color Shades</button>
                                            <button type="button" class="mo-tcs-chip js-mo-tcs-chip" data-tcs-line="Pending free services must be redeemed within [X days / same visit]">+ Freebie Timeframe</button>
                                        </div>
                                    </div>
                                </div>

                                <label class="form-label small text-muted" for="moTerms">Terms &amp; Conditions (one per line) <span style="color:#fda4af;">*</span></label>
                                <textarea name="terms_and_conditions" id="moTerms" rows="3" class="form-control mo-input" data-mo-required="1" data-mo-label="Terms & Conditions"
                                    placeholder="Valid Sunday to Wednesday only&#10;Advance booking required via WhatsApp&#10;Cannot be combined with other discounts or vouchers">{{ old('terms_and_conditions') }}</textarea>
                            </div>

                            <div class="col-12">
                                <label class="form-label small text-muted" for="moStaffNotes">Internal Staff Notes (optional)</label>
                                <textarea name="staff_notes" id="moStaffNotes" rows="2" class="form-control mo-input"
                                    placeholder="e.g. Reception: confirm hair length tier before starting service.">{{ old('staff_notes') }}</textarea>
                            </div>

                            <div class="col-12">
                                <div class="form-check">
                                    <input type="hidden" name="is_active" value="0">
                                    <input class="form-check-input" type="checkbox" name="is_active" id="moIsActive" value="1" {{ old('is_active', '1') ? 'checked' : '' }}>
                                    <label class="form-check-label small" for="moIsActive">Published / Active on Offers Board</label>
                                </div>
                            </div>
                        </div>
                    </div>

                    {{-- TAB 2: 7-PILLAR OFFER ARCHITECTURE (ALL 7 REQUIRED) --}}
                    <div class="mo-step-pane d-none" data-mo-step-pane="2">
                        <div class="d-flex flex-column gap-3">
                            @foreach ($pillarDefs as $pDef)
                                <div>
                                    <label class="form-label small fw-bold mb-0" for="moPillar_{{ $pDef['key'] }}" style="color:#f8efe6;">
                                        {{ $pDef['number'] }}. {{ $pDef['label'] }} <span style="color:#fda4af;">*</span>
                                    </label>
                                    <div class="mo-pillar-hint">{{ $pDef['hint'] }}</div>
                                    <textarea name="{{ $pDef['key'] }}"
                                        id="moPillar_{{ $pDef['key'] }}"
                                        rows="2"
                                        class="form-control mo-input"
                                        data-mo-required="1"
                                        data-mo-label="{{ $pDef['number'] }}. {{ $pDef['label'] }}"
                                        placeholder="{{ $pDef['placeholder'] }}">{{ old($pDef['key']) }}</textarea>
                                </div>
                            @endforeach
                        </div>
                    </div>

                    {{-- TAB 3: SCRIPTS & GRAPHIC (OPTIONAL ON INITIAL SAVE) --}}
                    <div class="mo-step-pane d-none" data-mo-step-pane="3">
                        <div class="d-flex flex-column gap-3">
                            <div>
                                <label class="form-label small fw-bold mb-0" for="moGraphicFileInput" style="color:#f8efe6;">
                                    Offer Graphic Post <span class="fw-normal" style="color:#9e8780;">(optional — graphic post for quick WhatsApp sharing)</span>
                                </label>
                                <div class="mo-pillar-hint">Upload the promotional graphic post (JPG, PNG, or WEBP up to 10 MB). Team members can view, copy, or download it in 1 click.</div>
                                <input type="file" name="graphic_post" id="moGraphicFileInput" class="d-none" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">
                                <input type="hidden" name="remove_graphic_post" id="moRemoveGraphicInput" value="0">

                                <div id="moModalGraphicEmpty" class="mo-graphic-dropzone" role="button" tabindex="0" aria-label="Upload offer graphic post">
                                    <div class="d-inline-flex align-items-center gap-2 fw-semibold" style="color:#f3d9a4; font-size:13px;">
                                        <i class="bx bx-image-add fs-5"></i>
                                        <span>Drag &amp; drop graphic post here or click to browse</span>
                                    </div>
                                    <div class="small mt-1" style="color:#8f7a73; font-size:11.5px;">JPG, PNG, WEBP &middot; up to 10 MB</div>
                                </div>

                                <div id="moModalGraphicPreview" class="mo-modal-graphic-card d-none">
                                    <div class="d-flex align-items-center gap-3 min-w-0">
                                        <img id="moModalGraphicThumb" class="mo-modal-graphic-thumb" src="" alt="Offer Graphic Thumbnail">
                                        <div class="min-w-0">
                                            <div id="moModalGraphicName" class="small fw-semibold text-truncate" style="color:#f8efe6;">offer-graphic.png</div>
                                            <div id="moModalGraphicMeta" class="small" style="color:#9e8780; font-size:11.5px;">Current graphic post</div>
                                        </div>
                                    </div>
                                    <div class="d-flex align-items-center gap-2 flex-shrink-0">
                                        <button type="button" id="moModalGraphicChangeBtn" class="mo-graphic-btn" style="padding:5px 11px; font-size:12px;">Change</button>
                                        <button type="button" id="moModalGraphicRemoveBtn" class="mo-graphic-btn is-danger" style="padding:5px 11px; font-size:12px;">Remove</button>
                                    </div>
                                </div>

                                <div class="row g-2 mt-2">
                                    <div class="col-md-4">
                                        <label class="form-label small text-muted mb-1" for="moModalGpStatus">Graphic Post Status</label>
                                        <select name="flyer_status" id="moModalGpStatus" class="form-select mo-select">
                                            @foreach ($graphicPostStatuses as $gpKey => $gpLabel)
                                                <option value="{{ $gpKey }}">{{ $gpLabel }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div class="col-md-8">
                                        <div class="d-flex align-items-center justify-content-between gap-2 mb-1">
                                            <label class="form-label small text-muted mb-0" for="moModalGpAuditNote">Graphic Post Audit Note (optional)</label>
                                            <button type="button" id="moModalClearGpNoteBtn" class="btn btn-link p-0 d-none" style="font-size:11px; color:#6ee7b7; text-decoration:none; font-weight:600;">
                                                Mark Ready &amp; Clear Note
                                            </button>
                                        </div>
                                        <textarea name="flyer_audit_note" id="moModalGpAuditNote" rows="2" class="form-control mo-input" placeholder="e.g. Update phone number or pricing before publishing graphic post">{{ old('flyer_audit_note') }}</textarea>
                                    </div>
                                </div>

                                <div class="row g-2 mt-2 pt-2" style="border-top:1px solid rgba(255,255,255,0.06);">
                                    <div class="col-md-4">
                                        <label class="form-label small text-muted mb-1" for="moModalVideoStatus">Video Status</label>
                                        <select name="video_status" id="moModalVideoStatus" class="form-select mo-select">
                                            @foreach ($videoStatuses as $vOptKey => $vOptLabel)
                                                <option value="{{ $vOptKey }}" {{ old('video_status', 'to_shoot') === $vOptKey ? 'selected' : '' }}>{{ $vOptLabel }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div class="col-md-8">
                                        <div class="d-flex align-items-center justify-content-between gap-2 mb-1">
                                            <label class="form-label small text-muted mb-0" for="moModalVideoAuditNote">Video Note (optional)</label>
                                            <button type="button" id="moModalClearVideoNoteBtn" class="btn btn-link p-0 d-none" style="font-size:11px; color:#6ee7b7; text-decoration:none; font-weight:600;">
                                                Mark Ready &amp; Clear Note
                                            </button>
                                        </div>
                                        <textarea name="video_audit_note" id="moModalVideoAuditNote" rows="2" class="form-control mo-input" placeholder="e.g. Reshoot hook with clearer pricing overlay">{{ old('video_audit_note') }}</textarea>
                                    </div>
                                </div>

                                <div class="row g-2 mt-2 pt-2" style="border-top:1px solid rgba(255,255,255,0.06);">
                                    <div class="col-md-4">
                                        <label class="form-label small text-muted mb-1" for="moModalAdStatus">Ad Creative Status</label>
                                        <select name="ad_creative_status" id="moModalAdStatus" class="form-select mo-select">
                                            @foreach ($adCreativeStatuses as $aOptKey => $aOptLabel)
                                                <option value="{{ $aOptKey }}" {{ old('ad_creative_status', 'to_build') === $aOptKey ? 'selected' : '' }}>{{ $aOptLabel }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div class="col-md-8">
                                        <div class="d-flex align-items-center justify-content-between gap-2 mb-1">
                                            <label class="form-label small text-muted mb-0" for="moModalAdAuditNote">Ad Creative Note (optional)</label>
                                            <button type="button" id="moModalClearAdNoteBtn" class="btn btn-link p-0 d-none" style="font-size:11px; color:#6ee7b7; text-decoration:none; font-weight:600;">
                                                Mark Ready &amp; Clear Note
                                            </button>
                                        </div>
                                        <textarea name="ad_creative_audit_note" id="moModalAdAuditNote" rows="2" class="form-control mo-input" placeholder="e.g. Swap CTA button copy or add branch phone number">{{ old('ad_creative_audit_note') }}</textarea>
                                    </div>
                                </div>
                            </div>

                            <div>
                                <label class="form-label small fw-bold mb-0" for="moWhatsappScript" style="color:#f8efe6;">
                                    WhatsApp / DM Scripts <span class="fw-normal" style="color:#9e8780;">(optional — can paste now or right after saving)</span>
                                </label>
                                <div class="mo-pillar-hint">Ready-to-send replies for chat agents (First Inquiry Reply, Price Objection / Length Confirmation, Follow-up &amp; Booking Close).</div>
                                <textarea name="whatsapp_script" id="moWhatsappScript" rows="5" class="form-control mo-input mo-script-textarea"
                                    placeholder="[1. First Inquiry Reply]&#10;Hi darling ✨ Our November Glass-Hair Experience is 299 QAR and includes...&#10;&#10;[2. Price Objection / Length Confirmation]&#10;We confirm your exact hair length tier upfront before we begin — zero chair surprises...&#10;&#10;[3. Follow-Up & Booking Close]&#10;We only have 6 slots left this week across Old Airport & Al Wakrah. Which branch suits you best?">{{ old('whatsapp_script') }}</textarea>
                            </div>

                            <div>
                                <label class="form-label small fw-bold mb-0" for="moVideoScript" style="color:#f8efe6;">
                                    Video Shooting Script <span class="fw-normal" style="color:#9e8780;">(optional — shoot brief for social media team)</span>
                                </label>
                                <div class="mo-pillar-hint">3-Second Hook, Before/Problem Shot, Consultation &amp; Value Stack Visuals, Guarantee &amp; Scarcity CTA.</div>
                                <textarea name="video_shooting_script" id="moVideoScript" rows="5" class="form-control mo-input mo-script-textarea"
                                    placeholder="[0:00–0:03 Hook]&#10;Close-up hair flip under ring light: 'Doha humidity ruining your blowout in 20 minutes?'&#10;&#10;[0:03–0:10 Before / Problem]&#10;Show frizzy before strand + stylist scalp consultation...&#10;&#10;[0:10–0:22 Value Stack Visuals]&#10;Fast cuts of clarifying detox, steam treatment, and gloss finish...&#10;&#10;[0:22–0:30 Guarantee & Scarcity CTA]&#10;'Backed by our 7-Day Silk Promise — only 25 slots this week. DM GLOW to book.'">{{ old('video_shooting_script') }}</textarea>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="modal-footer d-flex align-items-center justify-content-between flex-wrap gap-2">
                    <div class="d-flex align-items-center gap-2">
                        <button type="button" id="moPrevStepBtn" class="btn btn-sm mo-footer-ghost-btn d-none">
                            <i class="bx bx-chevron-left"></i> Previous
                        </button>
                        <button type="button" id="moNextStepBtn" class="btn btn-sm mo-footer-next-btn">
                            Next <i class="bx bx-chevron-right"></i>
                        </button>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <button type="button" class="btn btn-sm mo-footer-ghost-btn" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn fw-bold px-4" style="background:linear-gradient(135deg,#d98f83,#c48479); color:#1b1315; border:none; border-radius:999px;">
                            Save Monthly Offer
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>
@endif

<script>
    (function () {
        if (window.__laleenMonthlyOffersBound) return;
        window.__laleenMonthlyOffersBound = true;

        const pillarKeys = @json(array_column($pillarDefs, 'key'));
        const videoStatusOptions = @json($videoStatuses);
        const adCreativeStatusOptions = @json($adCreativeStatuses);

        function showMoToast(msg) {
            const existing = document.getElementById('moToastEl');
            if (existing) existing.remove();
            const el = document.createElement('div');
            el.id = 'moToastEl';
            el.className = 'mo-toast';
            el.innerHTML = '<i class="bx bx-check-circle fs-5"></i><span></span>';
            el.querySelector('span').textContent = msg;
            document.body.appendChild(el);
            setTimeout(() => {
                el.style.transition = 'opacity 0.25s ease';
                el.style.opacity = '0';
                setTimeout(() => el.remove(), 260);
            }, 3000);
        }

        async function copyTextWithFeedback(text, successMsg) {
            try {
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    await navigator.clipboard.writeText(text);
                } else {
                    const ta = document.createElement('textarea');
                    ta.value = text;
                    document.body.appendChild(ta);
                    ta.select();
                    document.execCommand('copy');
                    ta.remove();
                }
                showMoToast(successMsg);
            } catch (e) {
                showMoToast('Unable to copy automatically.');
            }
        }

        function getOfferPayloadById(offerId) {
            const scriptEl = document.getElementById(`moOfferData-${offerId}`);
            if (!scriptEl) return null;
            try {
                return JSON.parse(scriptEl.textContent || '{}');
            } catch (e) {
                return null;
            }
        }

        // ---------------- FILTERING (Status + Category + Branch + Channel + Search + View) ----------------
        let activeStatus = 'active';
        let activeCategory = 'all';
        let activeView = '{{ $initialOffersView }}';
        const statusBtns = document.querySelectorAll('[data-mo-status]');
        const catBtns = Array.from(document.querySelectorAll('[data-mo-cat]'));
        const catSections = Array.from(document.querySelectorAll('[data-mo-section]'));
        const branchSelect = document.getElementById('moBranchFilter');
        const channelSelect = document.getElementById('moChannelFilter');
        const searchInput = document.getElementById('moSearchInput');
        const cards = Array.from(document.querySelectorAll('.mo-card-col'));
        const planRows = Array.from(document.querySelectorAll('.mo-plan-row'));
        const sectionsWrap = document.getElementById('moSectionsWrap');
        const planBoardWrap = document.getElementById('moPlanBoardWrap');
        const viewToggleBtns = Array.from(document.querySelectorAll('[data-mo-view]'));
        const emptyState = document.getElementById('moEmptyState');
        const allCategoryKeys = @json(array_keys($categorySectionDefs));
        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content
            || document.querySelector('#monthlyOfferForm input[name="_token"]')?.value
            || '{{ csrf_token() }}';

        function setActiveCategory(catKey) {
            activeCategory = catKey || 'all';
            catBtns.forEach(btn => {
                const isSelected = btn.dataset.moCat === activeCategory;
                btn.classList.toggle('active', isSelected);
                btn.setAttribute('aria-selected', isSelected ? 'true' : 'false');
            });
        }

        function setOffersView(viewKey, updateUrl = true) {
            if (!planBoardWrap) {
                activeView = 'cards';
                return;
            }
            activeView = viewKey === 'plan' ? 'plan' : 'cards';
            viewToggleBtns.forEach(btn => {
                const isSelected = btn.dataset.moView === activeView;
                btn.classList.toggle('active', isSelected);
                btn.setAttribute('aria-selected', isSelected ? 'true' : 'false');
            });
            sectionsWrap?.classList.toggle('d-none', activeView === 'plan');
            planBoardWrap.classList.toggle('d-none', activeView !== 'plan');
            if (updateUrl && window.history && typeof window.history.replaceState === 'function') {
                const url = new URL(window.location.href);
                if (activeView === 'plan') {
                    url.searchParams.set('view', 'plan');
                } else {
                    url.searchParams.delete('view');
                }
                window.history.replaceState({}, '', url.toString());
            }
            applyOfferFilters();
        }

        viewToggleBtns.forEach(btn => {
            btn.addEventListener('click', () => setOffersView(btn.dataset.moView, true));
        });

        function parseOfferChannelsAttr(raw) {
            try {
                const parsed = JSON.parse(raw || '[]');
                return Array.isArray(parsed) && parsed.length > 0 ? parsed : ['Organic'];
            } catch (e) {
                return ['Organic'];
            }
        }

        function channelPillClassFor(chName) {
            if (chName === 'Paid ads') return 'is-paid';
            if (chName === 'Organic') return 'is-organic';
            if (chName === 'Stories') return 'is-stories';
            return 'is-social';
        }

        function matchesChannelFilter(offerChannels, selectedChannel) {
            if (!selectedChannel || selectedChannel === 'all') return true;
            return Array.isArray(offerChannels) && offerChannels.includes(selectedChannel);
        }

        function matchesBranchFilter(offerBranch, selectedBranch) {
            if (!selectedBranch || selectedBranch === 'all') return true;
            if (selectedBranch === 'home_service') return offerBranch === 'home_service';
            return offerBranch === 'all' || offerBranch === selectedBranch;
        }

        function recomputePlanMetrics(visibleOfferIds) {
            if (!planBoardWrap) return;
            let total = 0;
            let paidAdsCount = 0;
            let gpReady = 0;
            let gpApplicable = 0;
            let gpFix = 0;
            let vidReady = 0;
            let vidApplicable = 0;
            let vidFix = 0;
            let vidDone = 0;
            let adsReady = 0;
            let adsApplicable = 0;
            let adsFix = 0;
            let adsDone = 0;
            let wfLive = 0;
            let wfApplicable = 0;

            visibleOfferIds.forEach(id => {
                const o = getOfferPayloadById(id);
                if (!o) return;
                total++;

                const channels = Array.isArray(o.channels) ? o.channels : [];
                if (channels.includes('Paid ads')) {
                    paidAdsCount++;
                }

                const gp = o.flyer_status || 'to_design';
                if (gp !== 'na') {
                    gpApplicable++;
                    if (gp === 'ready') gpReady++;
                    else if (gp === 'fix_needed') gpFix++;
                }

                // Shared umbrella tiers do not double-count Videos & Ad Creatives
                if (!o.is_shared_quota) {
                    const vs = o.video_status || 'to_shoot';
                    if (vs !== 'na') {
                        vidApplicable++;
                        if (vs === 'ready') vidReady++;
                        else if (vs === 'fix_needed') vidFix++;
                        vidDone += Math.max(0, Number(o.videos_done) || 0);
                    }

                    const as = o.ad_creative_status || 'to_build';
                    if (as !== 'na') {
                        adsApplicable++;
                        if (as === 'ready') adsReady++;
                        else if (as === 'fix_needed') adsFix++;
                        adsDone += Math.max(0, Number(o.ad_creatives_done) || 0);
                    }
                }

                const wf = o.workflow_status || 'to_setup';
                if (wf !== 'na') {
                    wfApplicable++;
                    if (wf === 'live') wfLive++;
                }
            });

            const totalFixes = gpFix + vidFix + adsFix;

            const setText = (elId, txt) => {
                const el = document.getElementById(elId);
                if (el) el.textContent = txt;
            };
            setText('moMetricOffersCount', String(total));
            setText('moMetricPaidAdsCount', String(paidAdsCount));
            setText('moMetricFlyersReady', `${gpReady}/${gpApplicable}`);
            const quotasSubEl = document.getElementById('moMetricQuotasSub');
            if (quotasSubEl) {
                quotasSubEl.textContent = `Graphic Posts · Vid\u00A0${vidReady}/${vidApplicable}\u00A0(${vidDone}) · Ads\u00A0${adsReady}/${adsApplicable}\u00A0(${adsDone})`;
            }
            setText('moMetricWorkflowsLive', `${wfLive} / ${wfApplicable}`);
            const fixSubEl = document.getElementById('moMetricFlyersFixSub');
            if (fixSubEl) {
                fixSubEl.textContent = totalFixes > 0
                    ? `${totalFixes} asset ${totalFixes === 1 ? 'fix' : 'fixes'} needed`
                    : 'Zero asset issues';
                fixSubEl.style.color = totalFixes > 0 ? '#f5c36c' : '';
            }
        }

        function applyOfferFilters() {
            const br = branchSelect ? branchSelect.value : 'all';
            const ch = channelSelect ? channelSelect.value : 'all';
            const q = searchInput ? searchInput.value.trim().toLowerCase() : '';
            const baseCountsByCat = { all: 0 };
            allCategoryKeys.forEach(k => { baseCountsByCat[k] = 0; });

            // Pass 1: evaluate status + branch + channel + search to compute live category strip counts
            const baseMatchMap = new Map();
            cards.forEach(card => {
                const cStatus = card.dataset.moCardStatus;
                const cBranch = card.dataset.moCardBranch;
                const cChannels = parseOfferChannelsAttr(card.dataset.moCardChannels);
                const cCat = card.dataset.moCardCategory || 'uncategorized';
                const cSearch = card.dataset.moCardSearch || '';

                const matchBase = (activeStatus === 'all' || cStatus === activeStatus)
                    && matchesBranchFilter(cBranch, br)
                    && matchesChannelFilter(cChannels, ch)
                    && (!q || cSearch.includes(q));

                baseMatchMap.set(card, matchBase);
                if (matchBase) {
                    baseCountsByCat.all++;
                    if (Object.prototype.hasOwnProperty.call(baseCountsByCat, cCat)) {
                        baseCountsByCat[cCat]++;
                    } else {
                        baseCountsByCat.uncategorized++;
                    }
                }
            });

            // Hide optional / zero-count extra category pills dynamically
            catBtns.forEach(btn => {
                const key = btn.dataset.moCat;
                if (key === 'all') return;
                const alwaysShow = btn.dataset.moCatAlways === '1';
                const cnt = baseCountsByCat[key] || 0;
                if (!alwaysShow) {
                    btn.classList.toggle('d-none', cnt === 0);
                    if (activeCategory === key && cnt === 0) {
                        setActiveCategory('all');
                    }
                }
            });

            // Update pill counts
            document.querySelectorAll('.js-mo-cat-count').forEach(el => {
                const key = el.dataset.catCount;
                if (key && Object.prototype.hasOwnProperty.call(baseCountsByCat, key)) {
                    el.textContent = String(baseCountsByCat[key]);
                }
            });

            // Pass 2: show/hide cards & category sections + Plan Board rows
            let visibleCount = 0;
            const visibleIds = [];
            const visibleBySection = {};
            allCategoryKeys.forEach(k => { visibleBySection[k] = 0; });

            cards.forEach(card => {
                const cCat = card.dataset.moCardCategory || 'uncategorized';
                const show = Boolean(baseMatchMap.get(card)) && (activeCategory === 'all' || cCat === activeCategory);
                card.style.display = show ? '' : 'none';
                if (show) {
                    visibleCount++;
                    visibleIds.push(card.dataset.moCardId);
                    if (Object.prototype.hasOwnProperty.call(visibleBySection, cCat)) {
                        visibleBySection[cCat]++;
                    }
                }
            });

            const visibleIdSet = new Set(visibleIds.map(String));
            planRows.forEach(row => {
                const show = visibleIdSet.has(String(row.dataset.moPlanRowId));
                row.style.display = show ? '' : 'none';
            });

            recomputePlanMetrics(visibleIds);

            const showSectionHeadings = activeCategory === 'all';
            catSections.forEach(section => {
                const secKey = section.dataset.moSection;
                const secCount = visibleBySection[secKey] || 0;
                const shouldShowSection = secCount > 0 && (activeCategory === 'all' || activeCategory === secKey);
                section.classList.toggle('d-none', !shouldShowSection);
                const headEl = section.querySelector('.mo-cat-section-head');
                if (headEl) {
                    headEl.classList.toggle('d-none', !showSectionHeadings);
                }
                const countEl = section.querySelector('.js-mo-section-count');
                if (countEl) {
                    countEl.textContent = String(secCount);
                }
            });

            if (planBoardWrap) {
                planBoardWrap.querySelector('.mo-plan-table-wrap')?.classList.toggle('d-none', visibleCount === 0);
            }

            if (emptyState) {
                emptyState.classList.toggle('d-none', visibleCount > 0);
            }
        }

        statusBtns.forEach(btn => {
            btn.addEventListener('click', () => {
                activeStatus = btn.dataset.moStatus;
                statusBtns.forEach(b => b.classList.toggle('active', b === btn));
                applyOfferFilters();
            });
        });
        catBtns.forEach(btn => {
            btn.addEventListener('click', () => {
                setActiveCategory(btn.dataset.moCat);
                applyOfferFilters();
            });
        });
        branchSelect?.addEventListener('change', applyOfferFilters);
        channelSelect?.addEventListener('change', applyOfferFilters);
        searchInput?.addEventListener('input', applyOfferFilters);

        // 1-Click Move to Category inside card overflow menu (Admin / full editors only)
        document.querySelectorAll('.js-mo-move-cat').forEach(btn => {
            btn.addEventListener('click', async (e) => {
                e.preventDefault();
                e.stopPropagation();
                if (btn.disabled) return;

                const offerId = btn.dataset.offerId;
                const moveUrl = btn.dataset.moveUrl;
                const targetCategory = btn.dataset.targetCategory;
                const targetLabel = btn.dataset.targetLabel || targetCategory;
                const cardCol = btn.closest('.mo-card-col');
                if (!offerId || !moveUrl || !targetCategory || !cardCol) return;

                const menuItems = Array.from(cardCol.querySelectorAll('.js-mo-move-cat'));
                menuItems.forEach(item => { item.disabled = true; });

                try {
                    const res = await fetch(moveUrl, {
                        method: 'PATCH',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        body: JSON.stringify({ category: targetCategory }),
                    });
                    const data = await res.json().catch(() => ({}));
                    if (!res.ok || !data.ok) {
                        throw new Error(data.message || 'Could not move offer category.');
                    }

                    const newCat = data.category || targetCategory;
                    const newLabel = data.category_label || targetLabel;

                    // Move DOM card node smoothly into target category grid
                    cardCol.dataset.moCardCategory = newCat;
                    const targetGrid = document.querySelector(`[data-mo-section-grid="${newCat}"]`);
                    if (targetGrid && cardCol.parentElement !== targetGrid) {
                        targetGrid.appendChild(cardCol);
                    }

                    // Keep embedded JSON Playbook payload in sync for Drawer & Edit Modal
                    const scriptEl = document.getElementById(`moOfferData-${offerId}`);
                    if (scriptEl) {
                        try {
                            const payload = JSON.parse(scriptEl.textContent || '{}');
                            payload.category = newCat;
                            payload.category_label = newLabel;
                            scriptEl.textContent = JSON.stringify(payload);
                            if (activeDrawerOffer && String(activeDrawerOffer.id) === String(offerId)) {
                                activeDrawerOffer.category = newCat;
                                activeDrawerOffer.category_label = newLabel;
                            }
                        } catch (err) {}
                    }

                    // Sync checkmarks and current highlight inside the card's Move To menu
                    menuItems.forEach(item => {
                        const isCur = item.dataset.targetCategory === newCat;
                        item.classList.toggle('is-current', isCur);
                        item.disabled = isCur;
                        if (isCur) {
                            item.setAttribute('aria-current', 'true');
                        } else {
                            item.removeAttribute('aria-current');
                        }
                        item.querySelector('.mo-move-check')?.classList.toggle('d-none', !isCur);
                    });

                    closeAllCardMenus();
                    applyOfferFilters();
                    showMoToast(`Moved to ${newLabel}`);
                } catch (err) {
                    // Restore interactive state on failure
                    const prevCat = cardCol.dataset.moCardCategory || '';
                    menuItems.forEach(item => {
                        const isCur = item.dataset.targetCategory === prevCat;
                        item.disabled = isCur;
                    });
                    showMoToast(err?.message || 'Unable to move offer right now.');
                }
            });
        });

        // Quick Copy buttons on Offer Cards (stops propagation so card Playbook does not open)
        document.querySelectorAll('.js-mo-copy').forEach(btn => {
            btn.addEventListener('click', (e) => {
                e.stopPropagation();
                copyTextWithFeedback(btn.dataset.copyText || '', 'WhatsApp script copied to clipboard.');
                const labelEl = btn.querySelector('.js-mo-copy-label');
                if (labelEl) {
                    const orig = labelEl.dataset.origLabel || labelEl.textContent;
                    labelEl.dataset.origLabel = orig;
                    labelEl.textContent = 'Copied \u2713';
                    btn.classList.add('is-copied');
                    clearTimeout(btn._copyResetTimer);
                    btn._copyResetTimer = setTimeout(() => {
                        labelEl.textContent = orig;
                        btn.classList.remove('is-copied');
                    }, 1800);
                }
            });
        });

        // 3-Dot Overflow Action Popover Menu (Admin / services editors)
        function closeAllCardMenus() {
            document.querySelectorAll('.js-mo-card-menu.is-open').forEach(menu => {
                menu.classList.remove('is-open');
                menu.querySelector('.js-mo-menu-popover')?.classList.add('d-none');
                menu.querySelector('.js-mo-menu-trigger')?.setAttribute('aria-expanded', 'false');
            });
        }

        document.querySelectorAll('.js-mo-menu-trigger').forEach(trigger => {
            trigger.addEventListener('click', (e) => {
                e.preventDefault();
                e.stopPropagation();
                const menu = trigger.closest('.js-mo-card-menu');
                const popover = menu?.querySelector('.js-mo-menu-popover');
                if (!menu || !popover) return;
                const willOpen = popover.classList.contains('d-none');
                closeAllCardMenus();
                if (willOpen) {
                    menu.classList.add('is-open');
                    popover.classList.remove('d-none');
                    trigger.setAttribute('aria-expanded', 'true');
                }
            });
        });

        document.addEventListener('click', (e) => {
            if (!e.target.closest('.js-mo-card-menu')) {
                closeAllCardMenus();
            }
        });

        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && document.querySelector('.js-mo-card-menu.is-open')) {
                closeAllCardMenus();
            }
        });

        // Prevent footer Edit/Archive/Delete wrappers from triggering full-card Playbook open
        document.querySelectorAll('.js-mo-stop-prop').forEach(el => {
            el.addEventListener('click', (e) => e.stopPropagation());
        });

        // ---------------- 2-TAB EXECUTIVE OFFER PLAYBOOK DRAWER ----------------
        const drawerBackdrop = document.getElementById('moPlaybookBackdrop');
        const drawerEl = document.getElementById('moPlaybookDrawer');
        if (drawerBackdrop && drawerBackdrop.parentElement !== document.body) {
            document.body.appendChild(drawerBackdrop);
        }
        if (drawerEl && drawerEl.parentElement !== document.body) {
            document.body.appendChild(drawerEl);
        }

        const drawerPrimaryTabs = Array.from(document.querySelectorAll('[data-drawer-primary-tab]'));
        const drawerPrimarySales = document.getElementById('moDrawerPrimarySales');
        const drawerPrimaryDetails = document.getElementById('moDrawerPrimaryDetails');
        const drawerSalesSubTabs = document.getElementById('moDrawerSalesSubTabs');
        const drawerTabs = Array.from(document.querySelectorAll('[data-drawer-tab]'));
        const drawerPanes = Array.from(document.querySelectorAll('[data-drawer-pane]'));
        let activeDrawerOffer = null;

        function setDrawerPrimaryTab(primaryKey) {
            const target = (primaryKey === 'details' && drawerPrimaryDetails) ? 'details' : 'sales';
            drawerPrimaryTabs.forEach(t => {
                const isSel = t.dataset.drawerPrimaryTab === target;
                t.classList.toggle('active', isSel);
                t.setAttribute('aria-selected', isSel ? 'true' : 'false');
            });
            drawerSalesSubTabs?.classList.toggle('d-none', target !== 'sales');
            drawerPrimarySales?.classList.toggle('d-none', target !== 'sales');
            drawerPrimaryDetails?.classList.toggle('d-none', target !== 'details');
        }

        drawerPrimaryTabs.forEach(tab => {
            tab.addEventListener('click', () => setDrawerPrimaryTab(tab.dataset.drawerPrimaryTab));
        });

        function setDrawerTab(tabKey) {
            drawerTabs.forEach(t => t.classList.toggle('active', t.dataset.drawerTab === tabKey));
            drawerPanes.forEach(p => p.classList.toggle('d-none', p.dataset.drawerPane !== tabKey));
        }

        drawerTabs.forEach(tab => {
            tab.addEventListener('click', () => setDrawerTab(tab.dataset.drawerTab));
        });

        function closePlaybookDrawer() {
            drawerBackdrop?.classList.remove('is-open');
            drawerEl?.classList.remove('is-open');
            drawerBackdrop?.setAttribute('aria-hidden', 'true');
            drawerEl?.setAttribute('aria-hidden', 'true');
            document.body.style.overflow = '';
        }

        function escapeHtml(str) {
            return String(str ?? '')
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;');
        }

        const MO_DRAWER_COLLAPSE_LIMIT = 3;
        const drawerBodyEl = drawerEl?.querySelector('.mo-drawer-body');

        function renderCollapsibleDrawerList({
            containerEl,
            sectionEl,
            topBtnEl = null,
            topSepEl = null,
            items = [],
            renderItemHtml,
            singular = 'item',
            plural = 'items',
            idPrefix = 'moCollapse',
        }) {
            if (!containerEl) return;

            const resetTopControls = () => {
                if (topBtnEl) {
                    topBtnEl.classList.add('d-none');
                    topBtnEl.setAttribute('aria-expanded', 'false');
                    topBtnEl.onclick = null;
                }
                topSepEl?.classList.add('d-none');
            };

            if (!Array.isArray(items) || items.length === 0) {
                containerEl.innerHTML = '';
                resetTopControls();
                return;
            }

            if (items.length <= MO_DRAWER_COLLAPSE_LIMIT) {
                containerEl.innerHTML = items.map(renderItemHtml).join('');
                resetTopControls();
                return;
            }

            const visibleItems = items.slice(0, MO_DRAWER_COLLAPSE_LIMIT);
            const hiddenItems = items.slice(MO_DRAWER_COLLAPSE_LIMIT);
            const hiddenCount = hiddenItems.length;
            const unitWord = hiddenCount === 1 ? singular : plural;
            const extraId = `${idPrefix}Extra`;
            const seeMoreLabel = `See more (+${hiddenCount} ${unitWord})`;

            containerEl.innerHTML = `
                <div class="mo-collapsible-primary">${visibleItems.map(renderItemHtml).join('')}</div>
                <div id="${extraId}" class="mo-collapsible-extra" aria-hidden="true">
                    <div class="mo-collapsible-extra-inner">${hiddenItems.map(renderItemHtml).join('')}</div>
                </div>
                <button type="button"
                        class="mo-collapse-toggle js-mo-collapse-toggle"
                        aria-expanded="false"
                        aria-controls="${extraId}">
                    <span class="js-mo-collapse-label">${escapeHtml(seeMoreLabel)}</span>
                    <i class="bx bx-chevron-down mo-collapse-chevron" aria-hidden="true"></i>
                </button>
            `;

            const extraEl = containerEl.querySelector(`#${extraId}`);
            const bottomBtn = containerEl.querySelector('.js-mo-collapse-toggle');
            const bottomLabel = bottomBtn?.querySelector('.js-mo-collapse-label');
            let isExpanded = false;

            const keepSectionHeaderInView = () => {
                if (!sectionEl || !drawerBodyEl) return;
                const bodyRect = drawerBodyEl.getBoundingClientRect();
                const secRect = sectionEl.getBoundingClientRect();
                if (secRect.top < bodyRect.top + 8 || secRect.top > bodyRect.bottom - 60) {
                    const targetTop = Math.max(0, drawerBodyEl.scrollTop + (secRect.top - bodyRect.top) - 12);
                    drawerBodyEl.scrollTo({ top: targetTop, behavior: 'smooth' });
                }
            };

            const applyExpandedState = (nextExpanded, triggeredFromBottom = false) => {
                isExpanded = Boolean(nextExpanded);
                extraEl?.classList.toggle('is-expanded', isExpanded);
                extraEl?.setAttribute('aria-hidden', isExpanded ? 'false' : 'true');

                if (bottomBtn) {
                    bottomBtn.setAttribute('aria-expanded', isExpanded ? 'true' : 'false');
                }
                if (bottomLabel) {
                    bottomLabel.textContent = isExpanded ? 'Show less' : seeMoreLabel;
                }
                if (topBtnEl) {
                    topBtnEl.classList.toggle('d-none', !isExpanded);
                    topBtnEl.setAttribute('aria-expanded', isExpanded ? 'true' : 'false');
                    topBtnEl.setAttribute('aria-controls', extraId);
                }
                topSepEl?.classList.toggle('d-none', !isExpanded);

                if (!isExpanded && triggeredFromBottom) {
                    requestAnimationFrame(keepSectionHeaderInView);
                }
            };

            resetTopControls();

            bottomBtn?.addEventListener('click', () => {
                applyExpandedState(!isExpanded, true);
            });

            if (topBtnEl) {
                topBtnEl.onclick = () => {
                    applyExpandedState(false, false);
                };
            }
        }

        function renderSingleLinkedTierHtml(tier) {
            const isFreebie = tier.kind === 'service_freebie';
            const anchor = String(tier.anchor_service || '').trim();
            const showAnchor = anchor !== '' && anchor.toLowerCase() !== String(tier.name || '').trim().toLowerCase();
            const elig = Array.isArray(tier.eligible_services) ? tier.eligible_services.filter(Boolean) : [];
            const metaBits = [];
            if (showAnchor) {
                metaBits.push(`<span>${escapeHtml(anchor)}</span>`);
            }
            if (isFreebie) {
                const freeCount = Number(tier.free_choices_count || 0);
                if (freeCount > 0) {
                    const eligSummary = elig.length > 0
                        ? `: ${escapeHtml(elig.slice(0, 4).join(', '))}${elig.length > 4 ? ` +${elig.length - 4}` : ''}`
                        : '';
                    metaBits.push(`<span class="mo-tier-drawer-free">Choose ${freeCount} Free${eligSummary}</span>`);
                }
            } else {
                if (tier.quantity_included && tier.quantity_included < elig.length) {
                    metaBits.push(`<span>Choose ${tier.quantity_included} of ${elig.length}</span>`);
                }
                if (elig.length > 0) {
                    metaBits.push(`<span>${escapeHtml(elig.slice(0, 4).join(', '))}${elig.length > 4 ? ` +${elig.length - 4}` : ''}</span>`);
                }
            }

            return `
                <div class="mo-tier-drawer-row">
                    <div class="mo-tier-drawer-head">
                        <span class="mo-tier-drawer-name">${escapeHtml(tier.name || '')}</span>
                        <span class="mo-tier-drawer-price mo-num">${escapeHtml(tier.price_label || '')}</span>
                    </div>
                    ${metaBits.length > 0 ? `<div class="mo-tier-drawer-meta">${metaBits.join(' &middot; ')}</div>` : ''}
                </div>
            `;
        }

        function renderDrawerOfferDetails(offer) {
            if (!drawerPrimaryDetails || !offer) return;

            // 1A. Linked Tiers & Freebies (for Linked Service+Freebies or Linked Combo offers)
            const tiersWrap = document.getElementById('moDetailsLinkedTiersWrap');
            const tiersEyebrow = document.getElementById('moDetailsLinkedTiersEyebrow');
            const tiersCount = document.getElementById('moDetailsLinkedTiersCount');
            const tiersTopSep = document.getElementById('moDetailsLinkedTiersTopSep');
            const tiersTopBtn = document.getElementById('moDetailsLinkedTiersTopCollapse');
            const tiersListEl = document.getElementById('moDetailsLinkedTiersList');
            const linkedTiers = Array.isArray(offer.linked_tiers) ? offer.linked_tiers : [];
            const hasLinkedTiers = linkedTiers.length > 0;
            if (tiersWrap && tiersListEl) {
                if (hasLinkedTiers) {
                    const isComboOffer = offer.offer_type === 'combo';
                    tiersWrap.classList.remove('d-none');
                    if (tiersEyebrow) {
                        tiersEyebrow.textContent = isComboOffer
                            ? (linkedTiers.length > 1 ? 'Linked Combos' : 'Linked Combo')
                            : 'Linked Tiers & Freebies';
                    }
                    if (tiersCount) {
                        tiersCount.textContent = linkedTiers.length > 1
                            ? `${linkedTiers.length} ${isComboOffer ? 'combos' : 'tiers'}`
                            : '1 package';
                    }
                    renderCollapsibleDrawerList({
                        containerEl: tiersListEl,
                        sectionEl: tiersWrap,
                        topBtnEl: tiersTopBtn,
                        topSepEl: tiersTopSep,
                        items: linkedTiers,
                        renderItemHtml: renderSingleLinkedTierHtml,
                        singular: isComboOffer ? 'combo' : 'tier',
                        plural: isComboOffer ? 'combos' : 'tiers',
                        idPrefix: 'moDetailsLinkedTiers',
                    });
                } else {
                    tiersWrap.classList.add('d-none');
                    renderCollapsibleDrawerList({
                        containerEl: tiersListEl,
                        sectionEl: tiersWrap,
                        topBtnEl: tiersTopBtn,
                        topSepEl: tiersTopSep,
                        items: [],
                        renderItemHtml: renderSingleLinkedTierHtml,
                        idPrefix: 'moDetailsLinkedTiers',
                    });
                }
            }

            // 1B. Services Included (avoid repeating linked catalog tiers when already rendered above)
            const svcSection = document.getElementById('moDetailsServicesSection');
            const svcEyebrow = document.getElementById('moDetailsServicesEyebrow');
            const svcCount = document.getElementById('moDetailsServicesCount');
            const svcTopSep = document.getElementById('moDetailsServicesTopSep');
            const svcTopBtn = document.getElementById('moDetailsServicesTopCollapse');
            const svcListEl = document.getElementById('moDetailsServicesList');
            const svcEmptyEl = document.getElementById('moDetailsServicesEmpty');
            const allDetailsServices = Array.isArray(offer.offer_details_services) ? offer.offer_details_services : [];
            const detailsServices = hasLinkedTiers
                ? allDetailsServices.filter(item => item.source === 'custom')
                : allDetailsServices;
            const renderDetailsServiceRow = item => `
                <div class="mo-details-service-row">
                    <span class="d-flex align-items-start gap-2 min-w-0">
                        <i class="bx ${item.is_free ? 'bx-gift' : 'bx-check'}" style="color:${item.is_free ? '#6ee7b7' : '#d98f83'}; margin-top:2px; flex-shrink:0;"></i>
                        <span style="line-height:1.45;">${escapeHtml(item.name)}</span>
                    </span>
                    ${item.is_free
                        ? '<span class="mo-badge flex-shrink-0" style="background:rgba(52,211,153,0.14); border:1px solid rgba(52,211,153,0.30); color:#6ee7b7; font-size:10px; padding:1px 7px;">FREE</span>'
                        : (item.meta ? `<span class="mo-num flex-shrink-0" style="color:rgba(255,255,255,0.45); font-size:11.5px;">${escapeHtml(item.meta)}</span>` : '')}
                </div>
            `;
            if (svcSection && svcListEl && svcEmptyEl) {
                if (hasLinkedTiers && detailsServices.length === 0) {
                    svcSection.classList.add('d-none');
                    svcCount?.classList.add('d-none');
                    renderCollapsibleDrawerList({
                        containerEl: svcListEl,
                        sectionEl: svcSection,
                        topBtnEl: svcTopBtn,
                        topSepEl: svcTopSep,
                        items: [],
                        renderItemHtml: renderDetailsServiceRow,
                        idPrefix: 'moDetailsServices',
                    });
                } else {
                    svcSection.classList.remove('d-none');
                    svcSection.classList.toggle('mo-drawer-section-divider', hasLinkedTiers);
                    if (svcEyebrow) {
                        svcEyebrow.textContent = hasLinkedTiers ? 'Additional Offer Items' : 'Services Included';
                    }
                    if (svcCount) {
                        if (detailsServices.length > MO_DRAWER_COLLAPSE_LIMIT) {
                            svcCount.textContent = `${detailsServices.length} ${hasLinkedTiers ? 'items' : 'services'}`;
                            svcCount.classList.remove('d-none');
                        } else {
                            svcCount.textContent = '';
                            svcCount.classList.add('d-none');
                        }
                    }
                    if (detailsServices.length > 0) {
                        svcEmptyEl.classList.add('d-none');
                        renderCollapsibleDrawerList({
                            containerEl: svcListEl,
                            sectionEl: svcSection,
                            topBtnEl: svcTopBtn,
                            topSepEl: svcTopSep,
                            items: detailsServices,
                            renderItemHtml: renderDetailsServiceRow,
                            singular: hasLinkedTiers ? 'item' : 'service',
                            plural: hasLinkedTiers ? 'items' : 'services',
                            idPrefix: 'moDetailsServices',
                        });
                    } else {
                        renderCollapsibleDrawerList({
                            containerEl: svcListEl,
                            sectionEl: svcSection,
                            topBtnEl: svcTopBtn,
                            topSepEl: svcTopSep,
                            items: [],
                            renderItemHtml: renderDetailsServiceRow,
                            idPrefix: 'moDetailsServices',
                        });
                        svcEmptyEl.classList.remove('d-none');
                    }
                }
            }

            // 2. Pricing Breakdown
            const priceMain = document.getElementById('moDetailsPriceMain');
            if (priceMain) {
                priceMain.textContent = offer.display_price_label || `${Number(offer.effective_price_qar || 0).toLocaleString('en-US', { maximumFractionDigits: 0 })} QAR`;
            }

            const savingsWrap = document.getElementById('moDetailsSavingsWrap');
            const regularEl = document.getElementById('moDetailsRegularVal');
            const savingsBadge = document.getElementById('moDetailsSavingsBadge');
            const cp = offer.catalog_pricing || {};
            if (savingsWrap && regularEl && savingsBadge) {
                if (cp.regular_value_qar && cp.savings_qar) {
                    savingsWrap.classList.remove('d-none');
                    regularEl.textContent = `${Number(cp.regular_value_qar).toLocaleString('en-US', { maximumFractionDigits: 0 })} QAR`;
                    savingsBadge.textContent = `Save ${Number(cp.savings_qar).toLocaleString('en-US', { maximumFractionDigits: 0 })} QAR (${cp.savings_pct || 0}%)`;
                } else {
                    savingsWrap.classList.add('d-none');
                }
            }

            const notesWrap = document.getElementById('moDetailsPricingNotesWrap');
            const notesEl = document.getElementById('moDetailsPricingNotes');
            if (notesWrap && notesEl) {
                const pricingText = String(offer.transparent_pricing || '').trim();
                if (pricingText) {
                    notesWrap.classList.remove('d-none');
                    notesEl.textContent = pricingText;
                } else {
                    notesWrap.classList.add('d-none');
                }
            }

            // 3. Validity, Branches & Terms
            const setText = (id, txt) => {
                const el = document.getElementById(id);
                if (el) el.textContent = txt || '—';
            };
            setText('moDetailsBranches', offer.branch_label || 'All Branches');
            setText('moDetailsOfferType', offer.type_label || 'Monthly Promo');
            setText('moDetailsValidity', offer.valid_range_label || '');
            setText('moDetailsStatus', offer.status?.label || offer.status_word || 'Active');

            const termsList = document.getElementById('moDetailsTermsList');
            if (termsList) {
                const lines = Array.isArray(offer.terms_lines) ? offer.terms_lines : [];
                termsList.innerHTML = lines.length > 0
                    ? lines.map(t => `<li class="mb-1">${escapeHtml(t)}</li>`).join('')
                    : '<li class="text-muted">No terms specified.</li>';
            }

            const staffWrap = document.getElementById('moDetailsStaffNotesWrap');
            const staffEl = document.getElementById('moDetailsStaffNotes');
            if (staffWrap && staffEl) {
                const sNotes = String(offer.staff_notes || '').trim();
                staffWrap.classList.toggle('d-none', !sNotes);
                staffEl.textContent = sNotes;
            }

            // 4. Production Assets (Plan Managers only — stays 100% synced with Plan Board)
            const assetsSection = document.getElementById('moDetailsAssetsSection');
            if (assetsSection) {
                const applyDrawerSelect = (elId, field, value) => {
                    const sel = document.getElementById(elId);
                    if (!sel) return;
                    sel.value = value;
                    sel.classList.remove('is-emerald', 'is-amber', 'is-rose', 'is-muted');
                    const tone = toneClassForPlanField(field, value);
                    if (tone) sel.classList.add(tone);
                };
                const setDrawerNote = (elId, val) => {
                    const inp = document.getElementById(elId);
                    if (!inp) return;
                    const clean = String(val || '');
                    inp.value = clean;
                    inp.dataset.savedVal = clean;
                };

                applyDrawerSelect('moDrawerGpStatus', 'flyer_status', offer.flyer_status || 'to_design');
                setDrawerNote('moDrawerGpNote', offer.flyer_audit_note || '');

                const sharedNotice = document.getElementById('moDrawerSharedAssetsNotice');
                const sharedBadge = document.getElementById('moDrawerSharedAssetsBadge');
                const sharedSub = document.getElementById('moDrawerSharedAssetsSub');
                const ownWrap = document.getElementById('moDrawerOwnVideoAdWrap');

                if (offer.is_shared_quota) {
                    sharedNotice?.classList.remove('d-none');
                    ownWrap?.classList.add('d-none');
                    if (sharedBadge) {
                        sharedBadge.innerHTML = `<i class="bx bx-link-alt" aria-hidden="true"></i><span>Shared &middot; ${escapeHtml(offer.shared_group_label || 'Parent')}</span>`;
                    }
                    if (sharedSub) {
                        sharedSub.textContent = offer.quota_parent_title
                            ? `Videos & Ad Creatives are tracked on "${offer.quota_parent_title}".`
                            : 'Videos & Ad Creatives are tracked on the linked umbrella offer.';
                    }
                } else {
                    sharedNotice?.classList.add('d-none');
                    ownWrap?.classList.remove('d-none');

                    const vStatus = offer.video_status || 'to_shoot';
                    const aStatus = offer.ad_creative_status || 'to_build';
                    const vDone = Math.max(0, Number(offer.videos_done) || 0);
                    const aDone = Math.max(0, Number(offer.ad_creatives_done) || 0);
                    const vIsNa = vStatus === 'na';
                    const aIsNa = aStatus === 'na';

                    applyDrawerSelect('moDrawerVideoStatus', 'video_status', vStatus);
                    setDrawerNote('moDrawerVideoNote', offer.video_audit_note || '');
                    const vCountEl = document.getElementById('moDrawerVideoCount');
                    if (vCountEl) vCountEl.textContent = String(vDone);
                    document.getElementById('moDrawerVideoStepperGroup')?.classList.toggle('is-disabled', vIsNa);
                    const vDec = document.getElementById('moDrawerVideoDecBtn');
                    const vInc = document.getElementById('moDrawerVideoIncBtn');
                    if (vDec) vDec.disabled = vIsNa || vDone <= 0;
                    if (vInc) vInc.disabled = vIsNa;

                    applyDrawerSelect('moDrawerAdStatus', 'ad_creative_status', aStatus);
                    setDrawerNote('moDrawerAdNote', offer.ad_creative_audit_note || '');
                    const aCountEl = document.getElementById('moDrawerAdCount');
                    if (aCountEl) aCountEl.textContent = String(aDone);
                    document.getElementById('moDrawerAdStepperGroup')?.classList.toggle('is-disabled', aIsNa);
                    const aDec = document.getElementById('moDrawerAdDecBtn');
                    const aInc = document.getElementById('moDrawerAdIncBtn');
                    if (aDec) aDec.disabled = aIsNa || aDone <= 0;
                    if (aInc) aInc.disabled = aIsNa;
                }
            }
        }

        function openPlaybookDrawer(offer, initialTab = 'pillars', initialPrimary = 'sales') {
            if (!offer || !drawerEl) return;
            activeDrawerOffer = offer;

            document.getElementById('moDrawerTitle').textContent = offer.title || 'Offer Playbook';
            document.getElementById('moDrawerPrice').textContent = offer.display_price_label || `${Number(offer.effective_price_qar || 0).toLocaleString('en-US', { maximumFractionDigits: 0 })} QAR`;

            const metaEl = document.getElementById('moDrawerMeta');
            if (metaEl) {
                const statusTone = ['emerald', 'amber', 'muted'].includes(offer.status?.tone) ? offer.status.tone : 'muted';
                const statusWord = offer.status_word || 'Active';
                const trailingParts = [
                    offer.category_label || '',
                    offer.branch_label || '',
                    offer.date_short_cue || (offer.valid_range_label ? `Valid ${offer.valid_range_label}` : ''),
                    offer.short_hero_badge || offer.type_label || '',
                ].filter(Boolean);

                metaEl.innerHTML = `<span class="d-inline-flex align-items-center gap-1"><span class="mo-status-dot is-${statusTone}"></span><span>${escapeHtml(statusWord)}</span></span>`
                    + trailingParts.map(part => `<span aria-hidden="true">&middot;</span><span>${escapeHtml(part)}</span>`).join('');
            }

            // Update Playbook Drawer tab readiness indicators (show dot only when present)
            const tabPillarsCount = document.getElementById('moDrawerTabPillarsCount');
            if (tabPillarsCount) {
                tabPillarsCount.textContent = `${offer.filled_pillars_count ?? 0}/7`;
            }
            const tabWaDot = document.getElementById('moDrawerTabWaDot');
            if (tabWaDot) {
                tabWaDot.classList.toggle('d-none', !offer.has_whatsapp_script);
            }
            const tabVideoDot = document.getElementById('moDrawerTabVideoDot');
            if (tabVideoDot) {
                tabVideoDot.classList.toggle('d-none', !offer.has_video_script);
            }
            renderDrawerGraphicState(offer);

            // Tab 1: 7 Pillars (compact scannable blocks, zero helper hints)
            const pillarsListEl = document.getElementById('moDrawerPillarsList');
            if (pillarsListEl) {
                pillarsListEl.innerHTML = (offer.pillars || []).map(p => `
                    <div class="mo-pillar-row">
                        <div class="mo-pillar-head">
                            <span class="mo-pillar-circle mo-num">${p.number}</span>
                            <span class="mo-pillar-title">${escapeHtml(p.label)}</span>
                        </div>
                        <div class="mo-pillar-text ${p.value ? '' : 'is-empty'}">${p.value ? escapeHtml(p.value) : 'Not added yet.'}</div>
                    </div>
                `).join('');
            }

            // Booking & Upsell Workflow inside Sales Playbook
            const wfWrap = document.getElementById('moDrawerWorkflowWrap');
            const wfList = document.getElementById('moDrawerWorkflowList');
            if (wfWrap && wfList) {
                const steps = Array.isArray(offer.workflow_steps_lines) ? offer.workflow_steps_lines : [];
                if (steps.length > 0) {
                    wfWrap.classList.remove('d-none');
                    wfList.innerHTML = steps.map((step, i) => `
                        <div class="mo-workflow-step-item">
                            <span class="mo-pillar-circle mo-num" style="width:18px; height:18px; font-size:10px; margin-top:1px;">${i + 1}</span>
                            <span>${escapeHtml(step)}</span>
                        </div>
                    `).join('');
                } else {
                    wfWrap.classList.add('d-none');
                }
            }

            // Active Campaign Hooks (Wave 1 & Wave 2) inside Sales Playbook
            const wavesWrap = document.getElementById('moDrawerWavesWrap');
            const wavesList = document.getElementById('moDrawerWavesList');
            if (wavesWrap && wavesList) {
                const waveRows = [];
                if (offer.wave_1_label || offer.wave_1_hook) {
                    waveRows.push({ label: offer.wave_1_label || 'Wave 1', hook: offer.wave_1_hook || '' });
                }
                if (offer.wave_2_label || offer.wave_2_hook) {
                    waveRows.push({ label: offer.wave_2_label || 'Wave 2', hook: offer.wave_2_hook || '' });
                }
                if (waveRows.length > 0) {
                    wavesWrap.classList.remove('d-none');
                    wavesList.innerHTML = waveRows.map(w => `
                        <div class="mo-wave-row">
                            <div class="mo-wave-label">${escapeHtml(w.label)}</div>
                            ${w.hook ? `<div class="mo-wave-hook">${escapeHtml(w.hook)}</div>` : ''}
                        </div>
                    `).join('');
                } else {
                    wavesWrap.classList.add('d-none');
                }
            }

            renderDrawerOfferDetails(offer);

            // Linked Tiers & Freebies (multi-tier) OR flat Included Services (single / standalone)
            const drawerTiersWrap = document.getElementById('moDrawerLinkedTiersWrap');
            const drawerTiersEyebrow = document.getElementById('moDrawerLinkedTiersEyebrow');
            const drawerTiersCount = document.getElementById('moDrawerLinkedTiersCount');
            const drawerTiersTopSep = document.getElementById('moDrawerLinkedTiersTopSep');
            const drawerTiersTopBtn = document.getElementById('moDrawerLinkedTiersTopCollapse');
            const drawerTiersList = document.getElementById('moDrawerLinkedTiersList');
            const incWrap = document.getElementById('moDrawerIncludedWrap');
            const incCount = document.getElementById('moDrawerIncludedCount');
            const incTopSep = document.getElementById('moDrawerIncludedTopSep');
            const incTopBtn = document.getElementById('moDrawerIncludedTopCollapse');
            const incList = document.getElementById('moDrawerIncludedList');
            const linkedTiers = Array.isArray(offer.linked_tiers) ? offer.linked_tiers : [];
            const renderPlaybookIncludedRow = inc => `
                <div class="d-flex align-items-center justify-content-between gap-2 py-1" style="border-bottom:1px solid rgba(255,255,255,0.04); font-size:12.5px;">
                    <span class="d-flex align-items-center gap-2">
                        <i class="bx ${inc.is_free ? 'bx-gift' : 'bx-check'}" style="color:${inc.is_free ? '#6ee7b7' : '#d98f83'};"></i>
                        <span>${escapeHtml(inc.name)}</span>
                    </span>
                    ${inc.is_free
                        ? '<span class="mo-badge" style="background:rgba(52,211,153,0.14); border:1px solid rgba(52,211,153,0.34); color:#6ee7b7; font-size:10px; padding:1px 7px;">FREE</span>'
                        : (inc.meta ? `<span class="mo-num" style="color:rgba(255,255,255,0.45); font-size:11.5px;">${escapeHtml(inc.meta)}</span>` : '')}
                </div>
            `;
            if (linkedTiers.length >= 2 && drawerTiersWrap && drawerTiersList) {
                const isComboOffer = offer.offer_type === 'combo';
                drawerTiersWrap.classList.remove('d-none');
                if (drawerTiersEyebrow) {
                    drawerTiersEyebrow.textContent = isComboOffer ? 'Linked Combos' : 'Linked Tiers & Freebies';
                }
                if (drawerTiersCount) {
                    drawerTiersCount.textContent = `${linkedTiers.length} ${isComboOffer ? 'combos' : 'tiers'}`;
                }
                renderCollapsibleDrawerList({
                    containerEl: drawerTiersList,
                    sectionEl: drawerTiersWrap,
                    topBtnEl: drawerTiersTopBtn,
                    topSepEl: drawerTiersTopSep,
                    items: linkedTiers,
                    renderItemHtml: renderSingleLinkedTierHtml,
                    singular: isComboOffer ? 'combo' : 'tier',
                    plural: isComboOffer ? 'combos' : 'tiers',
                    idPrefix: 'moPlaybookLinkedTiers',
                });
                incWrap?.classList.add('d-none');
                incCount?.classList.add('d-none');
                renderCollapsibleDrawerList({
                    containerEl: incList,
                    sectionEl: incWrap,
                    topBtnEl: incTopBtn,
                    topSepEl: incTopSep,
                    items: [],
                    renderItemHtml: renderPlaybookIncludedRow,
                    idPrefix: 'moPlaybookIncluded',
                });
            } else {
                drawerTiersWrap?.classList.add('d-none');
                renderCollapsibleDrawerList({
                    containerEl: drawerTiersList,
                    sectionEl: drawerTiersWrap,
                    topBtnEl: drawerTiersTopBtn,
                    topSepEl: drawerTiersTopSep,
                    items: [],
                    renderItemHtml: renderSingleLinkedTierHtml,
                    idPrefix: 'moPlaybookLinkedTiers',
                });
                if (incWrap && incList) {
                    const items = offer.included_services || [];
                    if (items.length > 0) {
                        incWrap.classList.remove('d-none');
                        if (incCount) {
                            if (items.length > MO_DRAWER_COLLAPSE_LIMIT) {
                                incCount.textContent = `${items.length} services`;
                                incCount.classList.remove('d-none');
                            } else {
                                incCount.textContent = '';
                                incCount.classList.add('d-none');
                            }
                        }
                        renderCollapsibleDrawerList({
                            containerEl: incList,
                            sectionEl: incWrap,
                            topBtnEl: incTopBtn,
                            topSepEl: incTopSep,
                            items,
                            renderItemHtml: renderPlaybookIncludedRow,
                            singular: 'service',
                            plural: 'services',
                            idPrefix: 'moPlaybookIncluded',
                        });
                    } else {
                        incWrap.classList.add('d-none');
                        incCount?.classList.add('d-none');
                        renderCollapsibleDrawerList({
                            containerEl: incList,
                            sectionEl: incWrap,
                            topBtnEl: incTopBtn,
                            topSepEl: incTopSep,
                            items: [],
                            renderItemHtml: renderPlaybookIncludedRow,
                            idPrefix: 'moPlaybookIncluded',
                        });
                    }
                }
            }

            // Tab 2: Terms & Conditions
            document.getElementById('moDrawerTermsBranch').textContent = offer.branch_label || 'All Branches';
            document.getElementById('moDrawerTermsDates').textContent = offer.valid_range_label || '';
            const termsListEl = document.getElementById('moDrawerTermsList');
            if (termsListEl) {
                termsListEl.innerHTML = (offer.terms_lines || []).map(t => `<li class="mb-1">${escapeHtml(t)}</li>`).join('');
            }
            const notesWrap = document.getElementById('moDrawerNotesWrap');
            const notesText = document.getElementById('moDrawerNotesText');
            if (offer.staff_notes && offer.staff_notes.trim() !== '') {
                notesWrap?.classList.remove('d-none');
                if (notesText) notesText.textContent = offer.staff_notes;
            } else {
                notesWrap?.classList.add('d-none');
            }

            // Tab 3: WhatsApp Scripts
            const waFallback = document.getElementById('moDrawerWaFallbackNotice');
            const waContent = document.getElementById('moDrawerWaContent');
            const waAddBtn = document.getElementById('moDrawerAddWaBtn');
            if (offer.has_whatsapp_script) {
                waFallback?.classList.add('d-none');
                waAddBtn?.classList.add('d-none');
                if (waContent) waContent.textContent = offer.whatsapp_script;
            } else {
                waFallback?.classList.remove('d-none');
                waAddBtn?.classList.remove('d-none');
                if (waContent) waContent.textContent = offer.auto_whatsapp_pitch || '';
            }

            // Tab 4: Video Shooting Script
            const vidHas = document.getElementById('moDrawerVideoHasScript');
            const vidEmpty = document.getElementById('moDrawerVideoEmpty');
            const vidContent = document.getElementById('moDrawerVideoContent');
            if (offer.has_video_script) {
                vidHas?.classList.remove('d-none');
                vidEmpty?.classList.add('d-none');
                if (vidContent) vidContent.textContent = offer.video_shooting_script;
            } else {
                vidHas?.classList.add('d-none');
                vidEmpty?.classList.remove('d-none');
            }

            setDrawerPrimaryTab(initialPrimary);
            setDrawerTab(initialTab);
            if (drawerBodyEl) {
                drawerBodyEl.scrollTop = 0;
            }
            drawerBackdrop?.classList.add('is-open');
            drawerEl.classList.add('is-open');
            drawerBackdrop?.setAttribute('aria-hidden', 'false');
            drawerEl.setAttribute('aria-hidden', 'false');
            document.body.style.overflow = 'hidden';
        }

        // Full card click + Playbook -> link both open the Offer Playbook drawer
        document.querySelectorAll('.js-mo-card-open').forEach(cardEl => {
            cardEl.addEventListener('click', (e) => {
                if (e.target.closest('button, a, form, input, select, .js-mo-card-menu')) return;
                closeAllCardMenus();
                const payload = getOfferPayloadById(cardEl.dataset.offerId);
                if (payload) openPlaybookDrawer(payload, 'pillars', 'sales');
            });
            cardEl.addEventListener('keydown', (e) => {
                if ((e.key === 'Enter' || e.key === ' ') && e.target === cardEl) {
                    e.preventDefault();
                    closeAllCardMenus();
                    const payload = getOfferPayloadById(cardEl.dataset.offerId);
                    if (payload) openPlaybookDrawer(payload, 'pillars', 'sales');
                }
            });
        });

        document.querySelectorAll('.js-mo-open-playbook').forEach(btn => {
            btn.addEventListener('click', (e) => {
                e.stopPropagation();
                closeAllCardMenus();
                const payload = getOfferPayloadById(btn.dataset.offerId);
                const primary = btn.dataset.drawerPrimary || 'sales';
                if (payload) openPlaybookDrawer(payload, 'pillars', primary);
            });
        });

        document.getElementById('moDrawerCloseBtn')?.addEventListener('click', closePlaybookDrawer);
        drawerBackdrop?.addEventListener('click', closePlaybookDrawer);

        document.getElementById('moDrawerCopyWaBtn')?.addEventListener('click', () => {
            if (!activeDrawerOffer) return;
            copyTextWithFeedback(activeDrawerOffer.whatsapp_copy_text || '', 'WhatsApp script copied to clipboard.');
        });

        document.getElementById('moDrawerCopyVideoBtn')?.addEventListener('click', () => {
            if (!activeDrawerOffer || !activeDrawerOffer.video_shooting_script) return;
            copyTextWithFeedback(activeDrawerOffer.video_shooting_script, 'Video shooting script copied to clipboard.');
        });

        // ---------------- GRAPHIC POST LIGHTBOX, DRAWER TAB & QUICK UPLOAD/REMOVE ----------------
        const lightboxEl = document.getElementById('moGraphicLightbox');
        if (lightboxEl && lightboxEl.parentElement !== document.body) {
            document.body.appendChild(lightboxEl);
        }
        const quickGraphicInput = document.getElementById('moQuickGraphicFileInput');
        let activeLightboxOffer = null;
        let pendingQuickUploadOfferId = null;

        function renderDrawerGraphicState(offer) {
            if (!offer) return;
            const hasGraphic = Boolean(offer.has_graphic_post && offer.graphic_post_url);
            const tabGraphicDot = document.getElementById('moDrawerTabGraphicDot');
            if (tabGraphicDot) {
                tabGraphicDot.classList.toggle('d-none', !hasGraphic);
            }
            const hasWrap = document.getElementById('moDrawerGraphicHasImage');
            const emptyWrap = document.getElementById('moDrawerGraphicEmpty');
            const imgEl = document.getElementById('moDrawerGraphicImg');
            const dlLink = document.getElementById('moDrawerDownloadGraphicLink');
            if (hasGraphic) {
                hasWrap?.classList.remove('d-none');
                emptyWrap?.classList.add('d-none');
                if (imgEl) {
                    imgEl.src = offer.graphic_post_url;
                    imgEl.alt = `${offer.title || 'Offer'} Graphic Post`;
                }
                if (dlLink) {
                    dlLink.href = offer.graphic_download_url || offer.graphic_post_url;
                    if (offer.graphic_filename) {
                        dlLink.setAttribute('download', offer.graphic_filename);
                    }
                }
            } else {
                hasWrap?.classList.add('d-none');
                emptyWrap?.classList.remove('d-none');
                if (imgEl) imgEl.removeAttribute('src');
            }
        }

        function openGraphicLightbox(offer) {
            if (!offer || !offer.has_graphic_post || !offer.graphic_post_url || !lightboxEl) return;
            activeLightboxOffer = offer;
            document.getElementById('moLightboxTitle').textContent = offer.title || 'Offer Graphic';
            const metaParts = [
                offer.category_label || '',
                offer.branch_label || '',
                offer.date_short_cue || (offer.valid_until ? `Valid until ${offer.valid_until}` : ''),
            ].filter(Boolean);
            document.getElementById('moLightboxMeta').textContent = metaParts.join(' · ');
            document.getElementById('moLightboxPrice').textContent = `${Number(offer.effective_price_qar || 0).toLocaleString('en-US', { maximumFractionDigits: 0 })} QAR`;

            const imgEl = document.getElementById('moLightboxImg');
            if (imgEl) {
                imgEl.src = offer.graphic_post_url;
                imgEl.alt = `${offer.title || 'Offer'} Graphic Post`;
            }
            const dlLink = document.getElementById('moLightboxDownloadLink');
            if (dlLink) {
                dlLink.href = offer.graphic_download_url || offer.graphic_post_url;
                if (offer.graphic_filename) {
                    dlLink.setAttribute('download', offer.graphic_filename);
                }
            }

            lightboxEl.classList.add('is-open');
            lightboxEl.setAttribute('aria-hidden', 'false');
            document.body.style.overflow = 'hidden';
        }

        function closeGraphicLightbox() {
            if (!lightboxEl) return;
            lightboxEl.classList.remove('is-open');
            lightboxEl.setAttribute('aria-hidden', 'true');
            activeLightboxOffer = null;
            if (!drawerEl?.classList.contains('is-open')) {
                document.body.style.overflow = '';
            }
        }

        function syncOfferGraphicState(offerId, graphicData) {
            const scriptEl = document.getElementById(`moOfferData-${offerId}`);
            let updatedOffer = null;
            if (scriptEl) {
                try {
                    const payload = JSON.parse(scriptEl.textContent || '{}');
                    const hasImg = Boolean(graphicData && graphicData.graphic_post_url);
                    payload.has_graphic_post = hasImg;
                    payload.graphic_post_url = hasImg ? graphicData.graphic_post_url : null;
                    payload.graphic_download_url = hasImg ? (graphicData.download_url || graphicData.graphic_download_url || null) : null;
                    payload.graphic_filename = hasImg ? (graphicData.graphic_filename || null) : null;
                    scriptEl.textContent = JSON.stringify(payload);
                    updatedOffer = payload;
                } catch (e) {}
            }

            const hasImg = Boolean(updatedOffer && updatedOffer.has_graphic_post);
            const cardCol = document.querySelector(`.mo-card-col[data-mo-card-id="${offerId}"]`);
            if (cardCol) {
                cardCol.querySelector('.js-mo-open-graphic')?.classList.toggle('d-none', !hasImg);
                const uploadLabel = cardCol.querySelector('.js-mo-upload-graphic-label');
                if (uploadLabel) {
                    uploadLabel.textContent = hasImg ? 'Change Graphic' : 'Upload Graphic';
                }
            }

            if (activeDrawerOffer && String(activeDrawerOffer.id) === String(offerId) && updatedOffer) {
                activeDrawerOffer = updatedOffer;
                renderDrawerGraphicState(updatedOffer);
            }

            if (activeLightboxOffer && String(activeLightboxOffer.id) === String(offerId)) {
                if (hasImg && updatedOffer) {
                    openGraphicLightbox(updatedOffer);
                } else {
                    closeGraphicLightbox();
                }
            }

            return updatedOffer;
        }

        function validateGraphicFileClient(file) {
            if (!file) return 'Please select an image file.';
            const allowedTypes = ['image/jpeg', 'image/png', 'image/webp'];
            const ext = (file.name.split('.').pop() || '').toLowerCase();
            const allowedExts = ['jpg', 'jpeg', 'png', 'webp'];
            if (!allowedTypes.includes(file.type) && !allowedExts.includes(ext)) {
                return 'Please choose a JPG, PNG, or WEBP image.';
            }
            if (file.size > 10 * 1024 * 1024) {
                return 'Image exceeds the 10 MB limit.';
            }
            return null;
        }

        async function uploadOfferGraphicFile(offerId, file) {
            const errMsg = validateGraphicFileClient(file);
            if (errMsg) {
                showMoToast(errMsg);
                return;
            }
            const offer = getOfferPayloadById(offerId);
            if (!offer || !offer.graphic_upload_url) return;

            const wasReplacing = Boolean(offer.has_graphic_post);
            const fd = new FormData();
            fd.append('graphic_post', file);

            try {
                const res = await fetch(offer.graphic_upload_url, {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrfToken,
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: fd,
                });
                const data = await res.json().catch(() => ({}));
                if (!res.ok || !data.ok) {
                    const firstErr = data?.errors?.graphic_post?.[0] || data?.message || 'Unable to upload graphic post.';
                    throw new Error(firstErr);
                }

                syncOfferGraphicState(offerId, data);
                showMoToast(wasReplacing ? 'Graphic post updated' : 'Graphic post uploaded');
            } catch (err) {
                showMoToast(err?.message || 'Unable to upload graphic post.');
            }
        }

        async function removeOfferGraphic(offer) {
            if (!offer || !offer.graphic_delete_url) return;
            if (!window.confirm('Remove the graphic post from this offer?')) return;

            try {
                const res = await fetch(offer.graphic_delete_url, {
                    method: 'DELETE',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrfToken,
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                });
                const data = await res.json().catch(() => ({}));
                if (!res.ok || !data.ok) {
                    throw new Error(data?.message || 'Unable to remove graphic post.');
                }
                syncOfferGraphicState(offer.id, null);
                showMoToast('Graphic post removed');
            } catch (err) {
                showMoToast(err?.message || 'Unable to remove graphic post.');
            }
        }

        async function convertBlobToPngBlob(blob) {
            if (blob.type === 'image/png') return blob;
            const objUrl = URL.createObjectURL(blob);
            try {
                const img = await new Promise((resolve, reject) => {
                    const image = new Image();
                    image.onload = () => resolve(image);
                    image.onerror = reject;
                    image.src = objUrl;
                });
                const canvas = document.createElement('canvas');
                canvas.width = img.naturalWidth || img.width;
                canvas.height = img.naturalHeight || img.height;
                const ctx = canvas.getContext('2d');
                ctx.drawImage(img, 0, 0);
                return await new Promise((resolve, reject) => {
                    canvas.toBlob((out) => (out ? resolve(out) : reject(new Error('PNG export failed'))), 'image/png');
                });
            } finally {
                URL.revokeObjectURL(objUrl);
            }
        }

        async function copyOfferGraphicToClipboard(offer, triggerBtn) {
            if (!offer || !offer.has_graphic_post) return;
            const labelEl = triggerBtn?.querySelector('.js-mo-graphic-copy-label');
            const origLabel = labelEl?.dataset.origLabel || labelEl?.textContent || 'Copy Image';
            if (labelEl) {
                labelEl.dataset.origLabel = origLabel;
                labelEl.textContent = 'Copying...';
            }

            try {
                if (!navigator.clipboard || typeof navigator.clipboard.write !== 'function' || typeof window.ClipboardItem === 'undefined') {
                    throw new Error('Clipboard image API unavailable');
                }
                const fetchUrl = offer.graphic_download_url || offer.graphic_post_url;
                const res = await fetch(fetchUrl, { credentials: 'same-origin' });
                if (!res.ok) throw new Error('Image fetch failed');
                const blob = await res.blob();
                const pngBlob = await convertBlobToPngBlob(blob);
                await navigator.clipboard.write([new window.ClipboardItem({ 'image/png': pngBlob })]);

                if (labelEl) {
                    labelEl.textContent = 'Copied \u2713';
                    clearTimeout(triggerBtn._copyImgTimer);
                    triggerBtn._copyImgTimer = setTimeout(() => {
                        labelEl.textContent = origLabel;
                    }, 2000);
                }
                showMoToast('Graphic copied to clipboard — paste in WhatsApp');
            } catch (err) {
                if (labelEl) labelEl.textContent = origLabel;
                showMoToast('Direct image copy is not supported in this browser — use Download instead.');
            }
        }

        function triggerQuickGraphicPicker(offerId) {
            if (!quickGraphicInput || !offerId) return;
            pendingQuickUploadOfferId = String(offerId);
            quickGraphicInput.value = '';
            quickGraphicInput.click();
        }

        quickGraphicInput?.addEventListener('change', async () => {
            const file = quickGraphicInput.files?.[0];
            const targetOfferId = pendingQuickUploadOfferId;
            pendingQuickUploadOfferId = null;
            if (!file || !targetOfferId) return;
            await uploadOfferGraphicFile(targetOfferId, file);
        });

        // Card footer quiet "Graphic" button -> opens Lightbox directly
        document.querySelectorAll('.js-mo-open-graphic').forEach(btn => {
            btn.addEventListener('click', (e) => {
                e.stopPropagation();
                closeAllCardMenus();
                const payload = getOfferPayloadById(btn.dataset.offerId);
                if (payload && payload.has_graphic_post) {
                    openGraphicLightbox(payload);
                }
            });
        });

        // Card overflow "..." Upload / Change Graphic quick action
        document.querySelectorAll('.js-mo-quick-upload-graphic').forEach(btn => {
            btn.addEventListener('click', (e) => {
                e.preventDefault();
                e.stopPropagation();
                closeAllCardMenus();
                triggerQuickGraphicPicker(btn.dataset.offerId);
            });
        });

        // Lightbox controls
        document.getElementById('moLightboxCloseBtn')?.addEventListener('click', closeGraphicLightbox);
        lightboxEl?.addEventListener('click', (e) => {
            if (e.target === lightboxEl) closeGraphicLightbox();
        });
        document.getElementById('moLightboxCopyBtn')?.addEventListener('click', (e) => {
            if (activeLightboxOffer) copyOfferGraphicToClipboard(activeLightboxOffer, e.currentTarget);
        });
        document.getElementById('moLightboxReplaceBtn')?.addEventListener('click', () => {
            if (activeLightboxOffer) triggerQuickGraphicPicker(activeLightboxOffer.id);
        });
        document.getElementById('moLightboxRemoveBtn')?.addEventListener('click', () => {
            if (activeLightboxOffer) removeOfferGraphic(activeLightboxOffer);
        });

        // Drawer 5th Tab (Graphic Post) controls
        const drawerGraphicPreviewWrap = document.getElementById('moDrawerGraphicPreviewWrap');
        drawerGraphicPreviewWrap?.addEventListener('click', () => {
            if (activeDrawerOffer && activeDrawerOffer.has_graphic_post) {
                openGraphicLightbox(activeDrawerOffer);
            }
        });
        drawerGraphicPreviewWrap?.addEventListener('keydown', (e) => {
            if ((e.key === 'Enter' || e.key === ' ') && activeDrawerOffer && activeDrawerOffer.has_graphic_post) {
                e.preventDefault();
                openGraphicLightbox(activeDrawerOffer);
            }
        });
        document.getElementById('moDrawerCopyGraphicBtn')?.addEventListener('click', (e) => {
            if (activeDrawerOffer) copyOfferGraphicToClipboard(activeDrawerOffer, e.currentTarget);
        });
        document.getElementById('moDrawerReplaceGraphicBtn')?.addEventListener('click', () => {
            if (activeDrawerOffer) triggerQuickGraphicPicker(activeDrawerOffer.id);
        });
        document.getElementById('moDrawerRemoveGraphicBtn')?.addEventListener('click', () => {
            if (activeDrawerOffer) removeOfferGraphic(activeDrawerOffer);
        });

        const drawerGraphicDropzone = document.getElementById('moDrawerGraphicDropzone');
        if (drawerGraphicDropzone) {
            drawerGraphicDropzone.addEventListener('click', () => {
                if (activeDrawerOffer) triggerQuickGraphicPicker(activeDrawerOffer.id);
            });
            ['dragenter', 'dragover'].forEach(evtName => {
                drawerGraphicDropzone.addEventListener(evtName, (e) => {
                    e.preventDefault();
                    drawerGraphicDropzone.classList.add('is-dragover');
                });
            });
            ['dragleave', 'drop'].forEach(evtName => {
                drawerGraphicDropzone.addEventListener(evtName, (e) => {
                    e.preventDefault();
                    drawerGraphicDropzone.classList.remove('is-dragover');
                });
            });
            drawerGraphicDropzone.addEventListener('drop', (e) => {
                const file = e.dataTransfer?.files?.[0];
                if (file && activeDrawerOffer) {
                    uploadOfferGraphicFile(activeDrawerOffer.id, file);
                }
            });
        }

        // ---------------- PLAN BOARD INLINE MUTATIONS, MULTI-SELECT CHANNELS & GRAPHIC POST PREVIEW ----------------
        const flyerPreviewModal = document.getElementById('moFlyerPreviewModal');
        if (flyerPreviewModal && flyerPreviewModal.parentElement !== document.body) {
            document.body.appendChild(flyerPreviewModal);
        }
        const channelPopover = document.getElementById('moChannelPopover');
        if (channelPopover && channelPopover.parentElement !== document.body) {
            document.body.appendChild(channelPopover);
        }
        const assetNotePopover = document.getElementById('moAssetNotePopover');
        if (assetNotePopover && assetNotePopover.parentElement !== document.body) {
            document.body.appendChild(assetNotePopover);
        }
        const assetNoteTitleEl = document.getElementById('moAssetNotePopoverTitle');
        const assetNoteTextarea = document.getElementById('moAssetNoteTextarea');
        const assetNoteClearBtn = document.getElementById('moAssetNoteClearBtn');
        const assetNoteSaveBtn = document.getElementById('moAssetNoteSaveBtn');
        const quickFlyerInput = document.getElementById('moQuickFlyerFileInput');
        let activeFlyerPreviewOffer = null;
        let pendingFlyerUploadOfferId = null;
        let activeChannelPopoverOfferId = null;
        let activeChannelTriggerBtn = null;
        let activeNotePopoverState = null;

        function closeAssetNotePopover() {
            if (!assetNotePopover) return;
            assetNotePopover.classList.add('d-none');
            if (activeNotePopoverState?.triggerBtn) {
                activeNotePopoverState.triggerBtn.classList.remove('is-open');
            }
            activeNotePopoverState = null;
        }

        function openAssetNotePopover(triggerBtn) {
            if (!assetNotePopover || !triggerBtn) return;
            const offerId = String(triggerBtn.dataset.offerId || '');
            const noteField = String(triggerBtn.dataset.noteField || '');
            const assetLabel = String(triggerBtn.dataset.assetLabel || 'Asset Note');
            if (!offerId || !noteField) return;

            if (
                activeNotePopoverState
                && activeNotePopoverState.offerId === offerId
                && activeNotePopoverState.noteField === noteField
                && !assetNotePopover.classList.contains('d-none')
            ) {
                closeAssetNotePopover();
                return;
            }

            closeChannelPopover();
            closeAssetNotePopover();

            const offer = getOfferPayloadById(offerId);
            if (!offer) return;

            const currentVal = String(offer[noteField] || '');
            if (assetNoteTitleEl) assetNoteTitleEl.textContent = assetLabel;
            if (assetNoteTextarea) assetNoteTextarea.value = currentVal;
            assetNoteClearBtn?.classList.toggle('d-none', currentVal.trim() === '');

            activeNotePopoverState = { offerId, noteField, assetLabel, triggerBtn };
            triggerBtn.classList.add('is-open');
            assetNotePopover.classList.remove('d-none');

            const rect = triggerBtn.getBoundingClientRect();
            const popRect = assetNotePopover.getBoundingClientRect();
            let top = rect.bottom + 6;
            if (top + popRect.height > window.innerHeight - 12) {
                top = Math.max(12, rect.top - popRect.height - 6);
            }
            let left = rect.right - popRect.width;
            if (left < 12) {
                left = Math.min(rect.left, window.innerWidth - popRect.width - 12);
            }
            if (left + popRect.width > window.innerWidth - 12) {
                left = Math.max(12, window.innerWidth - popRect.width - 12);
            }
            assetNotePopover.style.top = `${Math.round(top)}px`;
            assetNotePopover.style.left = `${Math.round(left)}px`;
            assetNoteTextarea?.focus();
        }

        async function saveAssetNoteFromPopover(overrideValue = null) {
            if (!activeNotePopoverState) return;
            const { offerId, noteField } = activeNotePopoverState;
            const rawVal = overrideValue !== null ? overrideValue : (assetNoteTextarea?.value ?? '');
            const cleanVal = String(rawVal).trim();
            if (assetNoteSaveBtn) assetNoteSaveBtn.disabled = true;
            try {
                await patchOfferPlan(offerId, { [noteField]: cleanVal !== '' ? cleanVal : null }, cleanVal !== '' ? 'Note saved' : 'Note cleared');
                closeAssetNotePopover();
            } catch (err) {
                showMoToast(err?.message || 'Unable to save note.');
            } finally {
                if (assetNoteSaveBtn) assetNoteSaveBtn.disabled = false;
            }
        }

        assetNoteSaveBtn?.addEventListener('click', () => saveAssetNoteFromPopover(null));
        assetNoteClearBtn?.addEventListener('click', () => saveAssetNoteFromPopover(''));
        document.getElementById('moAssetNoteCancelBtn')?.addEventListener('click', closeAssetNotePopover);
        document.getElementById('moAssetNoteCloseBtn')?.addEventListener('click', closeAssetNotePopover);
        assetNoteTextarea?.addEventListener('keydown', (e) => {
            if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') {
                e.preventDefault();
                saveAssetNoteFromPopover(null);
            }
        });

        function closeChannelPopover() {
            if (!channelPopover) return;
            channelPopover.classList.add('d-none');
            if (activeChannelTriggerBtn) {
                activeChannelTriggerBtn.classList.remove('is-open');
                activeChannelTriggerBtn.setAttribute('aria-expanded', 'false');
            }
            activeChannelPopoverOfferId = null;
            activeChannelTriggerBtn = null;
        }

        function openChannelPopover(triggerBtn) {
            if (!channelPopover || !triggerBtn) return;
            const offerId = String(triggerBtn.dataset.offerId || '');
            if (activeChannelPopoverOfferId === offerId && !channelPopover.classList.contains('d-none')) {
                closeChannelPopover();
                return;
            }
            closeChannelPopover();
            const offer = getOfferPayloadById(offerId);
            if (!offer) return;

            const currentChannels = Array.isArray(offer.channels) && offer.channels.length > 0 ? offer.channels : ['Organic'];
            channelPopover.querySelectorAll('.js-mo-ch-checkbox').forEach(cb => {
                cb.checked = currentChannels.includes(cb.value);
                cb.disabled = false;
            });

            activeChannelPopoverOfferId = offerId;
            activeChannelTriggerBtn = triggerBtn;
            triggerBtn.classList.add('is-open');
            triggerBtn.setAttribute('aria-expanded', 'true');

            channelPopover.classList.remove('d-none');
            const rect = triggerBtn.getBoundingClientRect();
            const popRect = channelPopover.getBoundingClientRect();
            let top = rect.bottom + 6;
            if (top + popRect.height > window.innerHeight - 12) {
                top = Math.max(12, rect.top - popRect.height - 6);
            }
            let left = rect.left;
            if (left + popRect.width > window.innerWidth - 12) {
                left = Math.max(12, window.innerWidth - popRect.width - 12);
            }
            channelPopover.style.top = `${Math.round(top)}px`;
            channelPopover.style.left = `${Math.round(left)}px`;
        }

        channelPopover?.addEventListener('change', async (e) => {
            const cb = e.target.closest('.js-mo-ch-checkbox');
            if (!cb || !activeChannelPopoverOfferId) return;
            const offerId = activeChannelPopoverOfferId;
            const boxes = Array.from(channelPopover.querySelectorAll('.js-mo-ch-checkbox'));
            const selected = boxes.filter(b => b.checked).map(b => b.value);

            if (selected.length === 0) {
                cb.checked = true;
                showMoToast('Select at least 1 channel.');
                return;
            }

            boxes.forEach(b => { b.disabled = true; });
            try {
                await patchOfferPlan(offerId, { channels: selected }, 'Channels saved');
            } catch (err) {
                const orig = getOfferPayloadById(offerId);
                const fallback = Array.isArray(orig?.channels) ? orig.channels : ['Organic'];
                boxes.forEach(b => { b.checked = fallback.includes(b.value); });
                showMoToast(err?.message || 'Unable to update channels.');
            } finally {
                boxes.forEach(b => { b.disabled = false; });
            }
        });

        document.addEventListener('click', (e) => {
            const trigger = e.target.closest('.js-mo-ch-trigger');
            if (trigger) {
                e.stopPropagation();
                closeAssetNotePopover();
                openChannelPopover(trigger);
                return;
            }
            const noteBtn = e.target.closest('.js-mo-asset-note-btn');
            if (noteBtn) {
                e.stopPropagation();
                openAssetNotePopover(noteBtn);
                return;
            }
            if (channelPopover && !channelPopover.classList.contains('d-none') && !channelPopover.contains(e.target)) {
                closeChannelPopover();
            }
            if (assetNotePopover && !assetNotePopover.classList.contains('d-none') && !assetNotePopover.contains(e.target)) {
                closeAssetNotePopover();
            }
        });

        window.addEventListener('resize', () => {
            closeChannelPopover();
            closeAssetNotePopover();
        });
        document.querySelector('.mo-plan-table-wrap')?.addEventListener('scroll', () => {
            closeChannelPopover();
            closeAssetNotePopover();
        });

        function toneClassForPlanField(field, value) {
            if (field === 'workflow_status') {
                return value === 'live' ? 'is-emerald' : (value === 'na' ? 'is-muted' : 'is-amber');
            }
            if (field === 'flyer_status' || field === 'video_status' || field === 'ad_creative_status') {
                return value === 'ready' ? 'is-emerald' : (value === 'fix_needed' ? 'is-amber' : (value === 'na' ? 'is-muted' : ''));
            }
            return '';
        }

        function renderPlanRowChannelsCell(row, offer) {
            const trigger = row?.querySelector('.js-mo-ch-trigger');
            if (!trigger || !offer) return;
            const channels = Array.isArray(offer.channels) && offer.channels.length > 0 ? offer.channels : ['Organic'];
            const pillsHtml = channels.map(ch =>
                `<span class="mo-ch-pill ${channelPillClassFor(ch)}">${escapeHtml(ch)}</span>`
            ).join('');
            trigger.innerHTML = `${pillsHtml}<i class="bx bx-chevron-down mo-ch-caret" aria-hidden="true"></i>`;
        }

        function renderPlanRowFlyerCell(row, offer) {
            const cell = row?.querySelector('.js-mo-plan-flyer-cell');
            if (!cell || !offer) return;
            if (offer.has_flyer && offer.flyer_preview_url) {
                const thumbHtml = offer.flyer_is_image
                    ? `<img src="${escapeHtml(offer.flyer_preview_url)}" class="mo-flyer-chip-thumb" alt="Graphic Post">`
                    : `<span class="mo-flyer-chip-pdf">PDF</span>`;
                cell.innerHTML = `
                    <button type="button" class="mo-flyer-chip js-mo-open-flyer-preview" data-offer-id="${offer.id}" title="Preview ${escapeHtml(offer.flyer_name || 'Graphic Post')}">
                        ${thumbHtml}
                        <span class="mo-flyer-chip-name">${escapeHtml(offer.flyer_name || 'graphic-post')}</span>
                    </button>
                    <button type="button" class="mo-flyer-mini-action js-mo-trigger-flyer-upload" data-offer-id="${offer.id}" title="Replace Graphic Post">&uarr;</button>
                    <button type="button" class="mo-flyer-mini-action is-danger js-mo-remove-flyer" data-offer-id="${offer.id}" title="Remove Graphic Post">&times;</button>
                `;
            } else {
                cell.innerHTML = `
                    <button type="button" class="mo-flyer-upload-btn js-mo-trigger-flyer-upload" data-offer-id="${offer.id}">
                        <span>&uarr; Upload</span>
                    </button>
                `;
            }
        }

        function renderPlanRowQuotasCell(row, offer) {
            const cell = row?.querySelector('.js-mo-plan-quotas-cell');
            if (!cell || !offer) return;

            if (offer.is_shared_quota) {
                const parentTitle = offer.quota_parent_title || 'Parent Offer';
                const groupLabel = offer.shared_group_label || 'Parent';
                cell.innerHTML = `
                    <span class="mo-shared-quota-pill" title="Videos &amp; Ad Creatives are tracked on ${escapeHtml(parentTitle)}">
                        <i class="bx bx-link-alt" aria-hidden="true"></i>
                        <span>Shared &middot; ${escapeHtml(groupLabel)}</span>
                    </span>
                `;
                return;
            }

            const vDone = Math.max(0, Number(offer.videos_done || 0));
            const aDone = Math.max(0, Number(offer.ad_creatives_done || 0));
            const vStatus = offer.video_status || 'to_shoot';
            const aStatus = offer.ad_creative_status || 'to_build';
            const vTone = toneClassForPlanField('video_status', vStatus);
            const aTone = toneClassForPlanField('ad_creative_status', aStatus);
            const vIsNa = vStatus === 'na';
            const aIsNa = aStatus === 'na';
            const vNote = String(offer.video_audit_note || '').trim();
            const aNote = String(offer.ad_creative_audit_note || '').trim();
            const vNoteActive = Boolean(vNote) || vStatus === 'fix_needed';
            const aNoteActive = Boolean(aNote) || aStatus === 'fix_needed';

            const buildOpts = (mapObj, selectedKey) => Object.entries(mapObj || {})
                .map(([k, lbl]) => `<option value="${escapeHtml(k)}" ${selectedKey === k ? 'selected' : ''}>${escapeHtml(lbl)}</option>`)
                .join('');

            cell.innerHTML = `
                <div class="mo-plan-stepper-row">
                    <span class="mo-plan-stepper-label">Vid</span>
                    <select class="mo-plan-inline-select ${vTone} js-mo-plan-select"
                            data-offer-id="${offer.id}"
                            data-field="video_status"
                            aria-label="Video status for ${escapeHtml(offer.title || '')}">
                        ${buildOpts(videoStatusOptions, vStatus)}
                    </select>
                    <button type="button"
                            class="mo-asset-note-btn js-mo-asset-note-btn ${vNoteActive ? 'is-active' : ''}"
                            data-offer-id="${offer.id}"
                            data-note-field="video_audit_note"
                            data-asset-label="Video Note"
                            title="${escapeHtml(vNote || 'Add Video note')}"
                            aria-label="Edit Video note for ${escapeHtml(offer.title || '')}">
                        <i class="bx bx-info-circle"></i>
                    </button>
                    <span class="mo-stepper-group ${vIsNa ? 'is-disabled' : ''}">
                        <button type="button" class="mo-stepper-btn js-mo-quota-step" data-offer-id="${offer.id}" data-field="videos_done" data-delta="-1" ${(vIsNa || vDone <= 0) ? 'disabled' : ''} aria-label="Decrease videos count">&minus;</button>
                        <span class="mo-stepper-val js-mo-stepper-val" data-field="videos_done">${vDone}</span>
                        <button type="button" class="mo-stepper-btn js-mo-quota-step" data-offer-id="${offer.id}" data-field="videos_done" data-delta="1" ${vIsNa ? 'disabled' : ''} aria-label="Increase videos count">+</button>
                    </span>
                </div>
                <div class="mo-plan-stepper-row">
                    <span class="mo-plan-stepper-label">Ads</span>
                    <select class="mo-plan-inline-select ${aTone} js-mo-plan-select"
                            data-offer-id="${offer.id}"
                            data-field="ad_creative_status"
                            aria-label="Ad Creative status for ${escapeHtml(offer.title || '')}">
                        ${buildOpts(adCreativeStatusOptions, aStatus)}
                    </select>
                    <button type="button"
                            class="mo-asset-note-btn js-mo-asset-note-btn ${aNoteActive ? 'is-active' : ''}"
                            data-offer-id="${offer.id}"
                            data-note-field="ad_creative_audit_note"
                            data-asset-label="Ad Creative Note"
                            title="${escapeHtml(aNote || 'Add Ad Creative note')}"
                            aria-label="Edit Ad Creative note for ${escapeHtml(offer.title || '')}">
                        <i class="bx bx-info-circle"></i>
                    </button>
                    <span class="mo-stepper-group ${aIsNa ? 'is-disabled' : ''}">
                        <button type="button" class="mo-stepper-btn js-mo-quota-step" data-offer-id="${offer.id}" data-field="ad_creatives_done" data-delta="-1" ${(aIsNa || aDone <= 0) ? 'disabled' : ''} aria-label="Decrease ads count">&minus;</button>
                        <span class="mo-stepper-val js-mo-stepper-val" data-field="ad_creatives_done">${aDone}</span>
                        <button type="button" class="mo-stepper-btn js-mo-quota-step" data-offer-id="${offer.id}" data-field="ad_creatives_done" data-delta="1" ${aIsNa ? 'disabled' : ''} aria-label="Increase ads count">+</button>
                    </span>
                </div>
            `;
        }

        function applyOfferPayloadUpdate(updatedOffer) {
            if (!updatedOffer || !updatedOffer.id) return;
            const id = String(updatedOffer.id);
            const scriptEl = document.getElementById(`moOfferData-${id}`);
            if (scriptEl) {
                scriptEl.textContent = JSON.stringify(updatedOffer);
            }

            const channelsArr = Array.isArray(updatedOffer.channels) && updatedOffer.channels.length > 0
                ? updatedOffer.channels
                : ['Organic'];

            // Sync Card View cues
            const cardCol = document.querySelector(`.mo-card-col[data-mo-card-id="${id}"]`);
            if (cardCol) {
                cardCol.dataset.moCardChannels = JSON.stringify(channelsArr);
                const priceEl = cardCol.querySelector('.js-mo-card-price');
                if (priceEl && updatedOffer.display_price_parts) {
                    const main = escapeHtml(updatedOffer.display_price_parts.main || '');
                    const unit = updatedOffer.display_price_parts.unit
                        ? `<span class="mo-price-unit">${escapeHtml(updatedOffer.display_price_parts.unit)}</span>`
                        : '';
                    priceEl.innerHTML = main + unit;
                }
                const heroEl = cardCol.querySelector('.js-mo-card-hero');
                if (heroEl) {
                    heroEl.textContent = updatedOffer.short_hero_badge || '';
                    heroEl.classList.toggle('d-none', !updatedOffer.short_hero_badge);
                }
                const fixEl = cardCol.querySelector('.js-mo-card-flyer-fix');
                if (fixEl) {
                    fixEl.classList.toggle('d-none', updatedOffer.flyer_status !== 'fix_needed');
                    fixEl.title = updatedOffer.flyer_audit_note || 'Graphic post needs revision';
                }
                const vidFixEl = cardCol.querySelector('.js-mo-card-video-fix');
                if (vidFixEl) {
                    vidFixEl.classList.toggle('d-none', Boolean(updatedOffer.is_shared_quota) || updatedOffer.video_status !== 'fix_needed');
                    vidFixEl.title = updatedOffer.video_audit_note || 'Video needs revision';
                }
                const adFixEl = cardCol.querySelector('.js-mo-card-ad-fix');
                if (adFixEl) {
                    adFixEl.classList.toggle('d-none', Boolean(updatedOffer.is_shared_quota) || updatedOffer.ad_creative_status !== 'fix_needed');
                    adFixEl.title = updatedOffer.ad_creative_audit_note || 'Ad creative needs revision';
                }
            }

            // Sync Plan Board Row
            const row = document.querySelector(`.mo-plan-row[data-mo-plan-row-id="${id}"]`);
            if (row) {
                row.dataset.moPlanChannels = JSON.stringify(channelsArr);
                const priceSpan = row.querySelector('.js-mo-plan-price');
                if (priceSpan) priceSpan.textContent = updatedOffer.display_price_label || '';
                const roleSpan = row.querySelector('.js-mo-plan-role');
                if (roleSpan) roleSpan.textContent = `${updatedOffer.funnel_role || updatedOffer.category_label || 'Monthly Offer'} · ${updatedOffer.branch_label || ''}`;
                renderPlanRowChannelsCell(row, updatedOffer);
                ['workflow_status', 'flyer_status'].forEach(field => {
                    const sel = row.querySelector(`.js-mo-plan-select[data-field="${field}"]`);
                    if (sel && updatedOffer[field]) {
                        sel.value = updatedOffer[field];
                        sel.classList.remove('is-emerald', 'is-amber', 'is-rose', 'is-muted');
                        const tone = toneClassForPlanField(field, updatedOffer[field]);
                        if (tone) sel.classList.add(tone);
                    }
                });
                const gpNoteBtn = row.querySelector('.js-mo-plan-gp-note');
                if (gpNoteBtn) {
                    const note = String(updatedOffer.flyer_audit_note || '').trim();
                    const active = Boolean(note) || updatedOffer.flyer_status === 'fix_needed';
                    gpNoteBtn.classList.toggle('is-active', active);
                    gpNoteBtn.title = note || 'Add Graphic Post note';
                }
                renderPlanRowFlyerCell(row, updatedOffer);
                renderPlanRowQuotasCell(row, updatedOffer);
            }

            // Sync Open Playbook Drawer if matching
            if (activeDrawerOffer && String(activeDrawerOffer.id) === id) {
                activeDrawerOffer = updatedOffer;
                document.getElementById('moDrawerPrice').textContent = updatedOffer.display_price_label || '';
                renderDrawerOfferDetails(updatedOffer);
            }

            if (activeFlyerPreviewOffer && String(activeFlyerPreviewOffer.id) === id) {
                if (updatedOffer.has_flyer && updatedOffer.flyer_preview_url) {
                    openFlyerPreviewModal(updatedOffer);
                } else {
                    closeFlyerPreviewModal();
                }
            }

            applyOfferFilters();
        }

        async function patchOfferPlan(offerId, bodyObj, toastMsg = null) {
            const offer = getOfferPayloadById(offerId);
            if (!offer || !offer.plan_update_url) return null;
            const res = await fetch(offer.plan_update_url, {
                method: 'PATCH',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify(bodyObj),
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok || !data.ok) {
                const firstErr = data?.errors ? Object.values(data.errors).flat()[0] : null;
                throw new Error(firstErr || data?.message || 'Unable to save change.');
            }
            if (data.offer) {
                applyOfferPayloadUpdate(data.offer);
            }
            if (toastMsg) {
                showMoToast(toastMsg);
            }
            return data.offer || null;
        }

        // Delegate inline dropdowns & uncapped +1 steppers on Plan Board
        document.getElementById('moPlanTableBody')?.addEventListener('change', async (e) => {
            const sel = e.target.closest('.js-mo-plan-select');
            if (!sel) return;
            const offerId = sel.dataset.offerId;
            const field = sel.dataset.field;
            const value = sel.value;
            sel.disabled = true;
            try {
                await patchOfferPlan(offerId, { [field]: value }, 'Saved');
            } catch (err) {
                const orig = getOfferPayloadById(offerId);
                if (orig && orig[field]) sel.value = orig[field];
                showMoToast(err?.message || 'Unable to update offer.');
            } finally {
                sel.disabled = false;
            }
        });

        document.getElementById('moPlanTableBody')?.addEventListener('click', async (e) => {
            const stepBtn = e.target.closest('.js-mo-quota-step');
            if (!stepBtn || stepBtn.disabled) return;
            const offerId = stepBtn.dataset.offerId;
            const field = stepBtn.dataset.field;
            const delta = Number(stepBtn.dataset.delta || 0);
            const offer = getOfferPayloadById(offerId);
            if (!offer || !field || !delta) return;
            const nextVal = Math.max(0, (Number(offer[field]) || 0) + delta);
            stepBtn.disabled = true;
            try {
                await patchOfferPlan(offerId, { [field]: nextVal });
            } catch (err) {
                showMoToast(err?.message || 'Unable to update count.');
            } finally {
                stepBtn.disabled = false;
            }
        });

        // Shared Graphic Post Preview Modal + Upload/Replace/Remove
        function openFlyerPreviewModal(offer) {
            if (!offer || !offer.has_flyer || !offer.flyer_preview_url || !flyerPreviewModal) return;
            activeFlyerPreviewOffer = offer;
            document.getElementById('moFlyerPreviewTitle').textContent = offer.title || 'Graphic Post';
            document.getElementById('moFlyerPreviewMeta').textContent = `${offer.flyer_name || 'Graphic Post'} · ${offer.flyer_status_label || ''}`;
            const imgEl = document.getElementById('moFlyerPreviewImg');
            const pdfEl = document.getElementById('moFlyerPreviewPdf');
            if (offer.flyer_is_image) {
                imgEl?.classList.remove('d-none');
                pdfEl?.classList.add('d-none');
                if (imgEl) imgEl.src = offer.flyer_preview_url;
                if (pdfEl) pdfEl.removeAttribute('src');
            } else {
                imgEl?.classList.add('d-none');
                pdfEl?.classList.remove('d-none');
                if (imgEl) imgEl.removeAttribute('src');
                if (pdfEl) pdfEl.src = offer.flyer_preview_url;
            }
            const newTab = document.getElementById('moFlyerPreviewNewTabLink');
            if (newTab) newTab.href = offer.flyer_preview_url;
            const dl = document.getElementById('moFlyerPreviewDownloadLink');
            if (dl) {
                dl.href = offer.flyer_download_url || offer.flyer_preview_url;
                if (offer.flyer_name) dl.setAttribute('download', offer.flyer_name);
            }
            flyerPreviewModal.classList.add('is-open');
            flyerPreviewModal.setAttribute('aria-hidden', 'false');
            document.body.style.overflow = 'hidden';
        }

        function closeFlyerPreviewModal() {
            if (!flyerPreviewModal) return;
            flyerPreviewModal.classList.remove('is-open');
            flyerPreviewModal.setAttribute('aria-hidden', 'true');
            const pdfEl = document.getElementById('moFlyerPreviewPdf');
            if (pdfEl) pdfEl.removeAttribute('src');
            activeFlyerPreviewOffer = null;
            if (!drawerEl?.classList.contains('is-open')) {
                document.body.style.overflow = '';
            }
        }

        function triggerQuickFlyerPicker(offerId) {
            if (!quickFlyerInput || !offerId) return;
            pendingFlyerUploadOfferId = String(offerId);
            quickFlyerInput.value = '';
            quickFlyerInput.click();
        }

        async function uploadOfferFlyerFile(offerId, file) {
            const ext = (file.name.split('.').pop() || '').toLowerCase();
            if (!['pdf', 'png', 'jpg', 'jpeg', 'webp', 'svg'].includes(ext)) {
                showMoToast('Unsupported file type. Upload a PDF, PNG, JPG, WEBP, or SVG graphic post.');
                return;
            }
            if (file.size > 20 * 1024 * 1024) {
                showMoToast('Graphic post file exceeds the 20 MB limit.');
                return;
            }
            const offer = getOfferPayloadById(offerId);
            if (!offer || !offer.flyer_upload_url) return;

            const fd = new FormData();
            fd.append('file', file);
            try {
                const res = await fetch(offer.flyer_upload_url, {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrfToken,
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: fd,
                });
                const data = await res.json().catch(() => ({}));
                if (!res.ok || !data.ok) {
                    const firstErr = data?.errors ? Object.values(data.errors).flat()[0] : null;
                    throw new Error(firstErr || data?.message || 'Unable to upload graphic post.');
                }
                if (data.offer) applyOfferPayloadUpdate(data.offer);
                showMoToast('Graphic post uploaded');
            } catch (err) {
                showMoToast(err?.message || 'Unable to upload graphic post.');
            }
        }

        async function removeOfferFlyer(offerId) {
            const offer = getOfferPayloadById(offerId);
            if (!offer || !offer.flyer_delete_url) return;
            if (!window.confirm('Remove the uploaded graphic post from this offer?')) return;
            try {
                const res = await fetch(offer.flyer_delete_url, {
                    method: 'DELETE',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrfToken,
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                });
                const data = await res.json().catch(() => ({}));
                if (!res.ok || !data.ok) {
                    throw new Error(data?.message || 'Unable to remove graphic post.');
                }
                if (data.offer) applyOfferPayloadUpdate(data.offer);
                showMoToast('Graphic post removed');
            } catch (err) {
                showMoToast(err?.message || 'Unable to remove graphic post.');
            }
        }

        quickFlyerInput?.addEventListener('change', async () => {
            const file = quickFlyerInput.files?.[0];
            const targetId = pendingFlyerUploadOfferId;
            pendingFlyerUploadOfferId = null;
            if (!file || !targetId) return;
            await uploadOfferFlyerFile(targetId, file);
        });

        document.addEventListener('click', (e) => {
            const previewBtn = e.target.closest('.js-mo-open-flyer-preview');
            if (previewBtn) {
                e.stopPropagation();
                const offer = getOfferPayloadById(previewBtn.dataset.offerId);
                if (offer && offer.has_flyer) openFlyerPreviewModal(offer);
                return;
            }
            const upBtn = e.target.closest('.js-mo-trigger-flyer-upload');
            if (upBtn) {
                e.stopPropagation();
                triggerQuickFlyerPicker(upBtn.dataset.offerId);
                return;
            }
            const rmBtn = e.target.closest('.js-mo-remove-flyer');
            if (rmBtn) {
                e.stopPropagation();
                removeOfferFlyer(rmBtn.dataset.offerId);
            }
        });

        document.getElementById('moFlyerPreviewCloseBtn')?.addEventListener('click', closeFlyerPreviewModal);
        flyerPreviewModal?.addEventListener('click', (e) => {
            if (e.target === flyerPreviewModal) closeFlyerPreviewModal();
        });
        document.getElementById('moFlyerPreviewReplaceBtn')?.addEventListener('click', () => {
            if (activeFlyerPreviewOffer) triggerQuickFlyerPicker(activeFlyerPreviewOffer.id);
        });
        document.getElementById('moFlyerPreviewRemoveBtn')?.addEventListener('click', () => {
            if (activeFlyerPreviewOffer) removeOfferFlyer(activeFlyerPreviewOffer.id);
        });

        // Synced Playbook Drawer -> Production Assets inline selects, steppers, and notes
        document.getElementById('moDetailsAssetsSection')?.addEventListener('change', async (e) => {
            const sel = e.target.closest('.js-mo-drawer-asset-select');
            if (!sel || !activeDrawerOffer) return;
            const field = sel.dataset.field;
            const value = sel.value;
            sel.disabled = true;
            try {
                await patchOfferPlan(activeDrawerOffer.id, { [field]: value }, 'Saved');
            } catch (err) {
                if (activeDrawerOffer && activeDrawerOffer[field]) sel.value = activeDrawerOffer[field];
                showMoToast(err?.message || 'Unable to update status.');
            } finally {
                sel.disabled = false;
            }
        });

        document.getElementById('moDetailsAssetsSection')?.addEventListener('click', async (e) => {
            const stepBtn = e.target.closest('.js-mo-drawer-step');
            if (!stepBtn || stepBtn.disabled || !activeDrawerOffer) return;
            const field = stepBtn.dataset.field;
            const delta = Number(stepBtn.dataset.delta || 0);
            if (!field || !delta) return;
            const nextVal = Math.max(0, (Number(activeDrawerOffer[field]) || 0) + delta);
            stepBtn.disabled = true;
            try {
                await patchOfferPlan(activeDrawerOffer.id, { [field]: nextVal });
            } catch (err) {
                showMoToast(err?.message || 'Unable to update count.');
            } finally {
                stepBtn.disabled = false;
            }
        });

        document.querySelectorAll('.js-mo-drawer-asset-note').forEach(inp => {
            const commitDrawerNote = async () => {
                if (!activeDrawerOffer) return;
                const field = inp.dataset.field;
                const clean = inp.value.trim();
                const prev = String(inp.dataset.savedVal || '').trim();
                if (clean === prev) return;
                inp.disabled = true;
                try {
                    await patchOfferPlan(activeDrawerOffer.id, { [field]: clean !== '' ? clean : null }, clean !== '' ? 'Note saved' : 'Note cleared');
                } catch (err) {
                    inp.value = inp.dataset.savedVal || '';
                    showMoToast(err?.message || 'Unable to save note.');
                } finally {
                    inp.disabled = false;
                }
            };
            inp.addEventListener('blur', commitDrawerNote);
            inp.addEventListener('keydown', (e) => {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    inp.blur();
                }
            });
        });

        // Layered Escape key handling: Asset Note Popover, Channel Popover, Graphic Post Preview, Lightbox, then Playbook Drawer
        document.addEventListener('keydown', (e) => {
            if (e.key !== 'Escape') return;
            if (assetNotePopover && !assetNotePopover.classList.contains('d-none')) {
                closeAssetNotePopover();
                return;
            }
            if (channelPopover && !channelPopover.classList.contains('d-none')) {
                closeChannelPopover();
                return;
            }
            if (flyerPreviewModal?.classList.contains('is-open')) {
                closeFlyerPreviewModal();
                return;
            }
            if (lightboxEl?.classList.contains('is-open')) {
                closeGraphicLightbox();
                return;
            }
            if (drawerEl?.classList.contains('is-open')) {
                closePlaybookDrawer();
            }
        });

        // ---------------- 3-TAB ADD / EDIT MODAL WIRING ----------------
        const modalEl = document.getElementById('monthlyOfferModal');
        const formEl = document.getElementById('monthlyOfferForm');
        const categorySelect = document.getElementById('moCategory');
        const typeSelect = document.getElementById('moOfferType');
        const comboWrap = document.getElementById('moComboWrap');
        const freebieWrap = document.getElementById('moFreebieWrap');
        const servicePickerWrap = document.getElementById('moServicePickerWrap');
        const promoPriceInput = document.getElementById('moPromoPrice');
        const priceLabelInput = document.getElementById('moPriceLabel');
        const priceReqStar = document.getElementById('moPriceReqStar');
        const svcPickerBox = document.getElementById('moSvcPickerBox');
        const svcTriggerBar = document.getElementById('moSvcTriggerBar');
        const svcToggleBtn = document.getElementById('moSvcToggleBtn');
        const svcDropdownPanel = document.getElementById('moSvcDropdownPanel');
        const svcDoneBtn = document.getElementById('moSvcDoneBtn');
        const svcFooterHint = document.getElementById('moSvcFooterHint');
        const svcSearchInput = document.getElementById('moSvcSearchInput');
        const svcSearchClear = document.getElementById('moSvcSearchClear');
        const svcRows = Array.from(document.querySelectorAll('[data-svc-row="1"]'));
        const svcCheckboxes = Array.from(document.querySelectorAll('.js-mo-svc-check'));
        const svcSelectedStrip = document.getElementById('moSvcSelectedStrip');
        const svcSelectedCount = document.getElementById('moSvcSelectedCount');
        const svcSelectedPills = document.getElementById('moSvcSelectedPills');
        const svcClearAllBtn = document.getElementById('moSvcClearAllBtn');
        const svcEmptySearch = document.getElementById('moSvcEmptySearch');

        const comboPickerBox = document.getElementById('moComboPickerBox');
        const comboTriggerBar = document.getElementById('moComboTriggerBar');
        const comboToggleBtn = document.getElementById('moComboToggleBtn');
        const comboDropdownPanel = document.getElementById('moComboDropdownPanel');
        const comboDoneBtn = document.getElementById('moComboDoneBtn');
        const comboFooterHint = document.getElementById('moComboFooterHint');
        const comboSearchInput = document.getElementById('moComboSearchInput');
        const comboSearchClear = document.getElementById('moComboSearchClear');
        const comboRows = Array.from(document.querySelectorAll('[data-combo-row="1"]'));
        const comboCheckboxes = Array.from(document.querySelectorAll('.js-mo-combo-check'));
        const comboSelectedStrip = document.getElementById('moComboSelectedStrip');
        const comboSelectedCount = document.getElementById('moComboSelectedCount');
        const comboSelectedPills = document.getElementById('moComboSelectedPills');
        const comboClearAllBtn = document.getElementById('moComboClearAllBtn');
        const comboEmptySearch = document.getElementById('moComboEmptySearch');
        const comboSyncPreview = document.getElementById('moComboSyncPreview');

        const freebiePickerBox = document.getElementById('moFreebiePickerBox');
        const freebieTriggerBar = document.getElementById('moFreebieTriggerBar');
        const freebieToggleBtn = document.getElementById('moFreebieToggleBtn');
        const freebieDropdownPanel = document.getElementById('moFreebieDropdownPanel');
        const freebieDoneBtn = document.getElementById('moFreebieDoneBtn');
        const freebieFooterHint = document.getElementById('moFreebieFooterHint');
        const freebieSearchInput = document.getElementById('moFreebieSearchInput');
        const freebieSearchClear = document.getElementById('moFreebieSearchClear');
        const freebieRows = Array.from(document.querySelectorAll('[data-freebie-row="1"]'));
        const freebieCheckboxes = Array.from(document.querySelectorAll('.js-mo-freebie-check'));
        const freebieSelectedStrip = document.getElementById('moFreebieSelectedStrip');
        const freebieSelectedCount = document.getElementById('moFreebieSelectedCount');
        const freebieSelectedPills = document.getElementById('moFreebieSelectedPills');
        const freebieClearAllBtn = document.getElementById('moFreebieClearAllBtn');
        const freebieEmptySearch = document.getElementById('moFreebieEmptySearch');
        const freebieSyncPreview = document.getElementById('moFreebieSyncPreview');

        let priceLabelManuallyEdited = false;
        priceLabelInput?.addEventListener('input', () => {
            priceLabelManuallyEdited = priceLabelInput.value.trim() !== '';
        });

        function formatQarNumJs(val) {
            const num = Math.round((Number(val) || 0) * 100) / 100;
            const hasDecimals = Math.abs(num - Math.round(num)) >= 0.005;
            return num.toLocaleString('en-US', {
                minimumFractionDigits: hasDecimals ? 2 : 0,
                maximumFractionDigits: hasDecimals ? 2 : 0,
            });
        }

        function computeTieredSummaryJs(prices) {
            const map = new Map();
            (prices || []).forEach(p => {
                const n = Math.round((Number(p) || 0) * 100) / 100;
                if (!Number.isNaN(n)) map.set(String(n), n);
            });
            const distinct = Array.from(map.values()).sort((a, b) => a - b);
            if (distinct.length === 0) {
                return { minPrice: null, priceLabel: '', distinct: [] };
            }
            const min = distinct[0];
            const max = distinct[distinct.length - 1];
            let label = `${formatQarNumJs(min)} QAR`;
            if (distinct.length === 2) {
                label = `${formatQarNumJs(distinct[0])} / ${formatQarNumJs(distinct[1])} QAR`;
            } else if (distinct.length >= 3) {
                label = `${formatQarNumJs(min)}\u2013${formatQarNumJs(max)} QAR`;
            }
            return { minPrice: min, priceLabel: label, distinct };
        }

        function buildCompactTierPillsHtml(selectedCheckboxes, removeAttr) {
            const sorted = [...selectedCheckboxes].sort((a, b) => {
                const pa = Number(a.dataset.pkgPrice || 0);
                const pb = Number(b.dataset.pkgPrice || 0);
                if (pa !== pb) return pa - pb;
                return (a.dataset.pkgName || '').localeCompare(b.dataset.pkgName || '');
            });
            const seenNames = new Set();
            return sorted.map(cb => {
                const name = cb.dataset.pkgName || '';
                const nameKey = name.trim().toLowerCase();
                const priceFmt = cb.dataset.pkgPriceFmt || formatQarNumJs(cb.dataset.pkgPrice || 0);
                const anchor = (cb.dataset.pkgAnchor || '').trim();
                const showName = !seenNames.has(nameKey);
                seenNames.add(nameKey);
                const chipText = showName ? `${name} · ${priceFmt} QAR` : `${priceFmt} QAR`;
                const tooltip = anchor && anchor.toLowerCase() !== nameKey
                    ? `${name} (${anchor}) — ${priceFmt} QAR`
                    : `${name} — ${priceFmt} QAR`;
                return `
                    <span class="mo-svc-pill" title="${escapeHtml(tooltip)}">
                        <span>${escapeHtml(chipText)}</span>
                        <button type="button" class="mo-svc-pill-remove" ${removeAttr}="${escapeHtml(cb.value)}" aria-label="Remove ${escapeHtml(name)} ${escapeHtml(priceFmt)} QAR">&times;</button>
                    </span>
                `;
            }).join('');
        }
        const tcsInfoBar = document.getElementById('moTcsInfoBar');
        const tcsHeaderToggle = document.getElementById('moTcsHeaderToggle');
        const tcsBody = document.getElementById('moTcsBody');
        const tcsTitleExpanded = document.getElementById('moTcsTitleExpanded');
        const tcsTitleMinimized = document.getElementById('moTcsTitleMinimized');
        const tcsToggleLabel = document.getElementById('moTcsToggleLabel');
        const termsTextarea = document.getElementById('moTerms');
        const stepTabs = Array.from(document.querySelectorAll('[data-mo-step]'));
        const stepPanes = Array.from(document.querySelectorAll('[data-mo-step-pane]'));
        const prevBtn = document.getElementById('moPrevStepBtn');
        const nextBtn = document.getElementById('moNextStepBtn');
        const clientValBanner = document.getElementById('moClientValidationBanner');
        const TCS_MINIMIZED_STORAGE_KEY = 'laleen_mo_tcs_callout_minimized';
        let currentModalStep = 1;

        function isServiceDropdownOpen() {
            return Boolean(svcDropdownPanel && !svcDropdownPanel.classList.contains('d-none'));
        }

        function openServiceDropdown() {
            if (!svcDropdownPanel || !svcPickerBox) return;
            svcDropdownPanel.classList.remove('d-none');
            svcPickerBox.classList.add('is-open');
            svcToggleBtn?.setAttribute('aria-expanded', 'true');
        }

        function closeServiceDropdown(clearQuery = false) {
            if (!svcDropdownPanel || !svcPickerBox) return;
            svcDropdownPanel.classList.add('d-none');
            svcPickerBox.classList.remove('is-open');
            svcToggleBtn?.setAttribute('aria-expanded', 'false');
            if (clearQuery && svcSearchInput) {
                svcSearchInput.value = '';
                filterCatalogServices();
            }
        }

        function renderSelectedServicesStrip() {
            const selected = svcCheckboxes.filter(cb => cb.checked);
            svcRows.forEach(row => {
                const cb = row.querySelector('.js-mo-svc-check');
                row.classList.toggle('is-selected', Boolean(cb && cb.checked));
            });

            if (svcDoneBtn) {
                svcDoneBtn.textContent = selected.length > 0 ? `Done (${selected.length})` : 'Done';
            }
            if (svcFooterHint) {
                svcFooterHint.textContent = selected.length > 0
                    ? `${selected.length} ${selected.length === 1 ? 'service' : 'services'} selected`
                    : 'Select one or more services';
            }

            if (!svcSelectedStrip || !svcSelectedPills || !svcSelectedCount) return;

            if (selected.length === 0) {
                svcSelectedStrip.classList.add('d-none');
                svcSelectedPills.innerHTML = '';
                svcClearAllBtn?.classList.add('d-none');
                return;
            }

            svcSelectedStrip.classList.remove('d-none');
            svcSelectedCount.textContent = `${selected.length} ${selected.length === 1 ? 'service' : 'services'} selected`;
            svcClearAllBtn?.classList.toggle('d-none', selected.length <= 1);
            svcSelectedPills.innerHTML = selected.map(cb => `
                <span class="mo-svc-pill">
                    <span>${escapeHtml(cb.dataset.svcName || '')}</span>
                    <button type="button" class="mo-svc-pill-remove" data-remove-svc-id="${escapeHtml(cb.value)}" aria-label="Remove ${escapeHtml(cb.dataset.svcName || 'service')}">&times;</button>
                </span>
            `).join('');
        }

        function filterCatalogServices() {
            if (!svcSearchInput) return;
            const q = svcSearchInput.value.trim().toLowerCase();
            svcSearchClear?.classList.toggle('d-none', q === '');
            let visible = 0;
            svcRows.forEach(row => {
                const haystack = row.dataset.svcSearch || '';
                const show = !q || haystack.includes(q);
                row.style.display = show ? '' : 'none';
                if (show) visible++;
            });
            if (svcEmptySearch) {
                svcEmptySearch.classList.toggle('d-none', svcRows.length === 0 || visible > 0);
            }
        }

        function setSelectedServiceIds(ids) {
            const idSet = new Set((ids || []).map(id => String(id)));
            svcCheckboxes.forEach(cb => {
                cb.checked = idSet.has(String(cb.value));
            });
            closeServiceDropdown(true);
            renderSelectedServicesStrip();
        }

        svcTriggerBar?.addEventListener('click', (e) => {
            if (e.target.closest('#moSvcToggleBtn') || e.target.closest('#moSvcSearchClear')) {
                return;
            }
            openServiceDropdown();
            svcSearchInput?.focus();
        });

        svcToggleBtn?.addEventListener('click', (e) => {
            e.preventDefault();
            e.stopPropagation();
            if (isServiceDropdownOpen()) {
                closeServiceDropdown(false);
            } else {
                openServiceDropdown();
                svcSearchInput?.focus();
            }
        });

        svcSearchInput?.addEventListener('focus', openServiceDropdown);
        svcSearchInput?.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
            }
        });
        svcSearchInput?.addEventListener('input', () => {
            openServiceDropdown();
            filterCatalogServices();
        });

        svcSearchClear?.addEventListener('click', (e) => {
            e.stopPropagation();
            if (!svcSearchInput) return;
            svcSearchInput.value = '';
            filterCatalogServices();
            svcSearchInput.focus();
        });

        svcDoneBtn?.addEventListener('click', (e) => {
            e.preventDefault();
            e.stopPropagation();
            closeServiceDropdown(false);
        });

        // ---- Linked Service + Freebies Multi-Select Picker ----
        function isFreebieDropdownOpen() {
            return Boolean(freebieDropdownPanel && !freebieDropdownPanel.classList.contains('d-none'));
        }

        function openFreebieDropdown() {
            if (!freebieDropdownPanel || !freebiePickerBox) return;
            closeServiceDropdown(false);
            closeComboDropdown(false);
            freebieDropdownPanel.classList.remove('d-none');
            freebiePickerBox.classList.add('is-open');
            freebieToggleBtn?.setAttribute('aria-expanded', 'true');
        }

        function closeFreebieDropdown(clearQuery = false) {
            if (!freebieDropdownPanel || !freebiePickerBox) return;
            freebieDropdownPanel.classList.add('d-none');
            freebiePickerBox.classList.remove('is-open');
            freebieToggleBtn?.setAttribute('aria-expanded', 'false');
            if (clearQuery && freebieSearchInput) {
                freebieSearchInput.value = '';
                filterFreebiePackages();
            }
        }

        function filterFreebiePackages() {
            if (!freebieSearchInput) return;
            const q = freebieSearchInput.value.trim().toLowerCase();
            freebieSearchClear?.classList.toggle('d-none', q === '');
            let visible = 0;
            freebieRows.forEach(row => {
                const haystack = row.dataset.freebieSearch || '';
                const show = !q || haystack.includes(q);
                row.style.display = show ? '' : 'none';
                if (show) visible++;
            });
            if (freebieEmptySearch) {
                freebieEmptySearch.classList.toggle('d-none', freebieRows.length === 0 || visible > 0);
            }
        }

        function renderSelectedFreebiesStrip(syncPrices = false) {
            const selected = freebieCheckboxes.filter(cb => cb.checked);
            freebieRows.forEach(row => {
                const cb = row.querySelector('.js-mo-freebie-check');
                row.classList.toggle('is-selected', Boolean(cb && cb.checked));
            });

            if (freebieDoneBtn) {
                freebieDoneBtn.textContent = selected.length > 0 ? `Done (${selected.length})` : 'Done';
            }
            if (freebieFooterHint) {
                freebieFooterHint.textContent = selected.length > 0
                    ? `${selected.length} ${selected.length === 1 ? 'package' : 'packages'} selected`
                    : 'Select one or more packages';
            }

            if (freebieSelectedStrip && freebieSelectedPills && freebieSelectedCount) {
                if (selected.length === 0) {
                    freebieSelectedStrip.classList.add('d-none');
                    freebieSelectedPills.innerHTML = '';
                    freebieClearAllBtn?.classList.add('d-none');
                } else {
                    freebieSelectedStrip.classList.remove('d-none');
                    freebieSelectedCount.textContent = `${selected.length} ${selected.length === 1 ? 'package' : 'packages'} selected`;
                    freebieClearAllBtn?.classList.toggle('d-none', selected.length <= 1);
                    freebieSelectedPills.innerHTML = buildCompactTierPillsHtml(selected, 'data-remove-freebie-id');
                }
            }

            const summary = computeTieredSummaryJs(selected.map(cb => Number(cb.dataset.pkgPrice || 0)));

            if (freebieSyncPreview) {
                if (selected.length === 0) {
                    freebieSyncPreview.classList.add('d-none');
                    freebieSyncPreview.innerHTML = '';
                } else {
                    const freebieSet = new Set();
                    let maxChoices = 0;
                    selected.forEach(cb => {
                        maxChoices = Math.max(maxChoices, Number(cb.dataset.pkgChoices || 0));
                        try {
                            const arr = JSON.parse(cb.dataset.pkgFreebies || '[]');
                            if (Array.isArray(arr)) arr.forEach(n => { if (n) freebieSet.add(String(n)); });
                        } catch (e) {}
                    });
                    const freebiesArr = Array.from(freebieSet);
                    const tierText = selected.length === 1
                        ? `1 package (<strong>${escapeHtml(summary.priceLabel)}</strong>)`
                        : `${selected.length} tiers (<strong>${escapeHtml(summary.distinct.map(formatQarNumJs).join(' / '))} QAR</strong> &rarr; ${escapeHtml(summary.priceLabel)})`;
                    const freebiesText = freebiesArr.length > 0
                        ? ` &middot; Freebies (${maxChoices} free): ${escapeHtml(freebiesArr.slice(0, 4).join(', '))}${freebiesArr.length > 4 ? ` +${freebiesArr.length - 4}` : ''}`
                        : (maxChoices > 0 ? ` &middot; +${maxChoices} free choices` : '');
                    freebieSyncPreview.innerHTML = `Synced: ${tierText}${freebiesText}`;
                    freebieSyncPreview.classList.remove('d-none');
                }
            }

            if (syncPrices && typeSelect?.value === 'service_freebie') {
                freebiePickerBox?.classList.remove('is-field-invalid');
                if (selected.length > 0 && summary.minPrice !== null) {
                    if (promoPriceInput) promoPriceInput.value = String(summary.minPrice);
                    if (priceLabelInput && !priceLabelManuallyEdited) {
                        priceLabelInput.value = summary.priceLabel;
                    }
                } else {
                    if (promoPriceInput) promoPriceInput.value = '';
                    if (priceLabelInput && !priceLabelManuallyEdited) {
                        priceLabelInput.value = '';
                    }
                }
            }
        }

        function setSelectedFreebieIds(ids, syncPrices = false) {
            const idSet = new Set((ids || []).map(id => String(id)));
            freebieCheckboxes.forEach(cb => {
                cb.checked = idSet.has(String(cb.value));
            });
            closeFreebieDropdown(true);
            renderSelectedFreebiesStrip(syncPrices);
        }

        freebieTriggerBar?.addEventListener('click', (e) => {
            if (e.target.closest('#moFreebieToggleBtn') || e.target.closest('#moFreebieSearchClear')) return;
            openFreebieDropdown();
            freebieSearchInput?.focus();
        });
        freebieToggleBtn?.addEventListener('click', (e) => {
            e.preventDefault();
            e.stopPropagation();
            if (isFreebieDropdownOpen()) {
                closeFreebieDropdown(false);
            } else {
                openFreebieDropdown();
                freebieSearchInput?.focus();
            }
        });
        freebieSearchInput?.addEventListener('focus', openFreebieDropdown);
        freebieSearchInput?.addEventListener('keydown', (e) => { if (e.key === 'Enter') e.preventDefault(); });
        freebieSearchInput?.addEventListener('input', () => {
            openFreebieDropdown();
            filterFreebiePackages();
        });
        freebieSearchClear?.addEventListener('click', (e) => {
            e.stopPropagation();
            if (!freebieSearchInput) return;
            freebieSearchInput.value = '';
            filterFreebiePackages();
            freebieSearchInput.focus();
        });
        freebieDoneBtn?.addEventListener('click', (e) => {
            e.preventDefault();
            e.stopPropagation();
            closeFreebieDropdown(false);
        });
        freebieCheckboxes.forEach(cb => cb.addEventListener('change', () => renderSelectedFreebiesStrip(true)));
        freebieSelectedPills?.addEventListener('click', (e) => {
            const removeBtn = e.target.closest('[data-remove-freebie-id]');
            if (!removeBtn) return;
            e.stopPropagation();
            const targetId = String(removeBtn.dataset.removeFreebieId);
            const cb = freebieCheckboxes.find(el => String(el.value) === targetId);
            if (cb) {
                cb.checked = false;
                renderSelectedFreebiesStrip(true);
            }
        });
        freebieClearAllBtn?.addEventListener('click', (e) => {
            e.stopPropagation();
            freebieCheckboxes.forEach(cb => { cb.checked = false; });
            renderSelectedFreebiesStrip(true);
        });

        // ---- Linked Combo Multi-Select Picker ----
        function isComboDropdownOpen() {
            return Boolean(comboDropdownPanel && !comboDropdownPanel.classList.contains('d-none'));
        }

        function openComboDropdown() {
            if (!comboDropdownPanel || !comboPickerBox) return;
            closeServiceDropdown(false);
            closeFreebieDropdown(false);
            comboDropdownPanel.classList.remove('d-none');
            comboPickerBox.classList.add('is-open');
            comboToggleBtn?.setAttribute('aria-expanded', 'true');
        }

        function closeComboDropdown(clearQuery = false) {
            if (!comboDropdownPanel || !comboPickerBox) return;
            comboDropdownPanel.classList.add('d-none');
            comboPickerBox.classList.remove('is-open');
            comboToggleBtn?.setAttribute('aria-expanded', 'false');
            if (clearQuery && comboSearchInput) {
                comboSearchInput.value = '';
                filterCombosList();
            }
        }

        function filterCombosList() {
            if (!comboSearchInput) return;
            const q = comboSearchInput.value.trim().toLowerCase();
            comboSearchClear?.classList.toggle('d-none', q === '');
            let visible = 0;
            comboRows.forEach(row => {
                const haystack = row.dataset.comboSearch || '';
                const show = !q || haystack.includes(q);
                row.style.display = show ? '' : 'none';
                if (show) visible++;
            });
            if (comboEmptySearch) {
                comboEmptySearch.classList.toggle('d-none', comboRows.length === 0 || visible > 0);
            }
        }

        function renderSelectedCombosStrip(syncPrices = false) {
            const selected = comboCheckboxes.filter(cb => cb.checked);
            comboRows.forEach(row => {
                const cb = row.querySelector('.js-mo-combo-check');
                row.classList.toggle('is-selected', Boolean(cb && cb.checked));
            });

            if (comboDoneBtn) {
                comboDoneBtn.textContent = selected.length > 0 ? `Done (${selected.length})` : 'Done';
            }
            if (comboFooterHint) {
                comboFooterHint.textContent = selected.length > 0
                    ? `${selected.length} ${selected.length === 1 ? 'combo' : 'combos'} selected`
                    : 'Select one or more combos';
            }

            if (comboSelectedStrip && comboSelectedPills && comboSelectedCount) {
                if (selected.length === 0) {
                    comboSelectedStrip.classList.add('d-none');
                    comboSelectedPills.innerHTML = '';
                    comboClearAllBtn?.classList.add('d-none');
                } else {
                    comboSelectedStrip.classList.remove('d-none');
                    comboSelectedCount.textContent = `${selected.length} ${selected.length === 1 ? 'combo' : 'combos'} selected`;
                    comboClearAllBtn?.classList.toggle('d-none', selected.length <= 1);
                    comboSelectedPills.innerHTML = buildCompactTierPillsHtml(selected, 'data-remove-combo-id');
                }
            }

            const summary = computeTieredSummaryJs(selected.map(cb => Number(cb.dataset.pkgPrice || 0)));

            if (comboSyncPreview) {
                if (selected.length === 0) {
                    comboSyncPreview.classList.add('d-none');
                    comboSyncPreview.innerHTML = '';
                } else {
                    const svcSet = new Set();
                    selected.forEach(cb => {
                        try {
                            const arr = JSON.parse(cb.dataset.pkgServices || '[]');
                            if (Array.isArray(arr)) arr.forEach(n => { if (n) svcSet.add(String(n)); });
                        } catch (e) {}
                    });
                    const svcArr = Array.from(svcSet);
                    const tierText = selected.length === 1
                        ? `1 combo (<strong>${escapeHtml(summary.priceLabel)}</strong>)`
                        : `${selected.length} combos (<strong>${escapeHtml(summary.distinct.map(formatQarNumJs).join(' / '))} QAR</strong> &rarr; ${escapeHtml(summary.priceLabel)})`;
                    const svcText = svcArr.length > 0
                        ? ` &middot; Services: ${escapeHtml(svcArr.slice(0, 4).join(', '))}${svcArr.length > 4 ? ` +${svcArr.length - 4}` : ''}`
                        : '';
                    comboSyncPreview.innerHTML = `Synced: ${tierText}${svcText}`;
                    comboSyncPreview.classList.remove('d-none');
                }
            }

            if (syncPrices && typeSelect?.value === 'combo') {
                comboPickerBox?.classList.remove('is-field-invalid');
                if (selected.length > 0 && summary.minPrice !== null) {
                    if (promoPriceInput) promoPriceInput.value = String(summary.minPrice);
                    if (priceLabelInput && !priceLabelManuallyEdited) {
                        priceLabelInput.value = summary.priceLabel;
                    }
                } else {
                    if (promoPriceInput) promoPriceInput.value = '';
                    if (priceLabelInput && !priceLabelManuallyEdited) {
                        priceLabelInput.value = '';
                    }
                }
            }
        }

        function setSelectedComboIds(ids, syncPrices = false) {
            const idSet = new Set((ids || []).map(id => String(id)));
            comboCheckboxes.forEach(cb => {
                cb.checked = idSet.has(String(cb.value));
            });
            closeComboDropdown(true);
            renderSelectedCombosStrip(syncPrices);
        }

        comboTriggerBar?.addEventListener('click', (e) => {
            if (e.target.closest('#moComboToggleBtn') || e.target.closest('#moComboSearchClear')) return;
            openComboDropdown();
            comboSearchInput?.focus();
        });
        comboToggleBtn?.addEventListener('click', (e) => {
            e.preventDefault();
            e.stopPropagation();
            if (isComboDropdownOpen()) {
                closeComboDropdown(false);
            } else {
                openComboDropdown();
                comboSearchInput?.focus();
            }
        });
        comboSearchInput?.addEventListener('focus', openComboDropdown);
        comboSearchInput?.addEventListener('keydown', (e) => { if (e.key === 'Enter') e.preventDefault(); });
        comboSearchInput?.addEventListener('input', () => {
            openComboDropdown();
            filterCombosList();
        });
        comboSearchClear?.addEventListener('click', (e) => {
            e.stopPropagation();
            if (!comboSearchInput) return;
            comboSearchInput.value = '';
            filterCombosList();
            comboSearchInput.focus();
        });
        comboDoneBtn?.addEventListener('click', (e) => {
            e.preventDefault();
            e.stopPropagation();
            closeComboDropdown(false);
        });
        comboCheckboxes.forEach(cb => cb.addEventListener('change', () => renderSelectedCombosStrip(true)));
        comboSelectedPills?.addEventListener('click', (e) => {
            const removeBtn = e.target.closest('[data-remove-combo-id]');
            if (!removeBtn) return;
            e.stopPropagation();
            const targetId = String(removeBtn.dataset.removeComboId);
            const cb = comboCheckboxes.find(el => String(el.value) === targetId);
            if (cb) {
                cb.checked = false;
                renderSelectedCombosStrip(true);
            }
        });
        comboClearAllBtn?.addEventListener('click', (e) => {
            e.stopPropagation();
            comboCheckboxes.forEach(cb => { cb.checked = false; });
            renderSelectedCombosStrip(true);
        });

        // Close any open picker dropdown when clicking outside it inside the modal
        modalEl?.addEventListener('click', (e) => {
            if (isServiceDropdownOpen() && svcPickerBox && !svcPickerBox.contains(e.target)) {
                closeServiceDropdown(false);
            }
            if (isFreebieDropdownOpen() && freebiePickerBox && !freebiePickerBox.contains(e.target)) {
                closeFreebieDropdown(false);
            }
            if (isComboDropdownOpen() && comboPickerBox && !comboPickerBox.contains(e.target)) {
                closeComboDropdown(false);
            }
        });

        // Capture Escape at window level BEFORE Bootstrap modal dismisses so Escape closes ONLY an open picker dropdown
        let lastSvcEscClosedAt = 0;
        window.addEventListener('keydown', (e) => {
            const isEsc = e.key === 'Escape' || e.key === 'Esc' || e.keyCode === 27;
            if (!isEsc) return;
            if (isServiceDropdownOpen()) {
                e.preventDefault();
                e.stopPropagation();
                e.stopImmediatePropagation();
                lastSvcEscClosedAt = Date.now();
                closeServiceDropdown(false);
                svcToggleBtn?.focus();
            } else if (isFreebieDropdownOpen()) {
                e.preventDefault();
                e.stopPropagation();
                e.stopImmediatePropagation();
                lastSvcEscClosedAt = Date.now();
                closeFreebieDropdown(false);
                freebieToggleBtn?.focus();
            } else if (isComboDropdownOpen()) {
                e.preventDefault();
                e.stopPropagation();
                e.stopImmediatePropagation();
                lastSvcEscClosedAt = Date.now();
                closeComboDropdown(false);
                comboToggleBtn?.focus();
            }
        }, true);

        // Belt-and-suspenders guard so Bootstrap never dismisses the modal on the same Escape press
        modalEl?.addEventListener('hide.bs.modal', (e) => {
            if (Date.now() - lastSvcEscClosedAt < 200) {
                e.preventDefault();
            }
        });

        modalEl?.addEventListener('hidden.bs.modal', () => {
            closeServiceDropdown(true);
            closeFreebieDropdown(true);
            closeComboDropdown(true);
        });

        svcCheckboxes.forEach(cb => cb.addEventListener('change', renderSelectedServicesStrip));
        svcSelectedPills?.addEventListener('click', (e) => {
            const removeBtn = e.target.closest('[data-remove-svc-id]');
            if (!removeBtn) return;
            e.stopPropagation();
            const targetId = String(removeBtn.dataset.removeSvcId);
            const cb = svcCheckboxes.find(el => String(el.value) === targetId);
            if (cb) {
                cb.checked = false;
                renderSelectedServicesStrip();
            }
        });
        svcClearAllBtn?.addEventListener('click', (e) => {
            e.stopPropagation();
            svcCheckboxes.forEach(cb => { cb.checked = false; });
            renderSelectedServicesStrip();
        });

        // Minimizable T&Cs Information Callout Bar (remembers preference in localStorage)
        function applyTcsCalloutState(minimized, persist = false) {
            if (!tcsInfoBar || !tcsBody) return;
            tcsInfoBar.classList.toggle('is-minimized', minimized);
            tcsBody.classList.toggle('d-none', minimized);
            tcsTitleExpanded?.classList.toggle('d-none', minimized);
            tcsTitleMinimized?.classList.toggle('d-none', !minimized);
            tcsHeaderToggle?.setAttribute('aria-expanded', minimized ? 'false' : 'true');
            if (tcsToggleLabel) {
                tcsToggleLabel.innerHTML = minimized ? 'Show &#9662;' : 'Minimize &#9652;';
            }
            if (persist) {
                try {
                    localStorage.setItem(TCS_MINIMIZED_STORAGE_KEY, minimized ? '1' : '0');
                } catch (err) {}
            }
        }

        function initTcsCalloutPreference() {
            let savedMinimized = false;
            try {
                savedMinimized = localStorage.getItem(TCS_MINIMIZED_STORAGE_KEY) === '1';
            } catch (err) {}
            applyTcsCalloutState(savedMinimized, false);
        }

        tcsHeaderToggle?.addEventListener('click', () => {
            const currentlyMinimized = tcsInfoBar?.classList.contains('is-minimized');
            applyTcsCalloutState(!currentlyMinimized, true);
        });
        tcsHeaderToggle?.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                const currentlyMinimized = tcsInfoBar?.classList.contains('is-minimized');
                applyTcsCalloutState(!currentlyMinimized, true);
            }
        });
        initTcsCalloutPreference();

        // 1-Click T&Cs Quick-Insert Starter Chips
        document.querySelectorAll('.js-mo-tcs-chip').forEach(chip => {
            chip.addEventListener('click', () => {
                if (!termsTextarea) return;
                const line = chip.dataset.tcsLine || '';
                if (!line) return;
                const existing = termsTextarea.value;
                const needsNewline = existing.length > 0 && !existing.endsWith('\n');
                const prefix = existing + (needsNewline ? '\n' : '');
                termsTextarea.value = prefix + line;
                termsTextarea.focus();

                const bracketStart = termsTextarea.value.indexOf('[', prefix.length);
                const bracketEnd = termsTextarea.value.indexOf(']', prefix.length);
                if (bracketStart !== -1 && bracketEnd !== -1 && bracketEnd > bracketStart) {
                    termsTextarea.setSelectionRange(bracketStart, bracketEnd + 1);
                } else {
                    termsTextarea.setSelectionRange(termsTextarea.value.length, termsTextarea.value.length);
                }
            });
        });

        function setModalStep(step) {
            currentModalStep = Math.max(1, Math.min(3, Number(step) || 1));
            stepTabs.forEach(t => t.classList.toggle('active', Number(t.dataset.moStep) === currentModalStep));
            stepPanes.forEach(p => p.classList.toggle('d-none', Number(p.dataset.moStepPane) !== currentModalStep));
            prevBtn?.classList.toggle('d-none', currentModalStep === 1);
            nextBtn?.classList.toggle('d-none', currentModalStep === 3);
        }

        stepTabs.forEach(t => t.addEventListener('click', () => setModalStep(t.dataset.moStep)));
        prevBtn?.addEventListener('click', () => setModalStep(currentModalStep - 1));
        nextBtn?.addEventListener('click', () => setModalStep(currentModalStep + 1));

        function clearModalErrors() {
            if (clientValBanner) {
                clientValBanner.textContent = '';
                clientValBanner.classList.add('d-none');
            }
            formEl?.querySelectorAll('.is-field-invalid').forEach(el => el.classList.remove('is-field-invalid'));
            document.querySelectorAll('[data-step-err]').forEach(dot => dot.classList.add('d-none'));
        }

        function syncOfferTypeFields() {
            if (!typeSelect) return;
            const t = typeSelect.value;
            comboWrap?.classList.toggle('d-none', t !== 'combo');
            freebieWrap?.classList.toggle('d-none', t !== 'service_freebie');
            servicePickerWrap?.classList.toggle('d-none', t !== 'standalone');
            priceReqStar?.classList.toggle('d-none', t !== 'standalone');
            comboCheckboxes.forEach(cb => { cb.disabled = t !== 'combo'; });
            freebieCheckboxes.forEach(cb => { cb.disabled = t !== 'service_freebie'; });
            svcCheckboxes.forEach(cb => { cb.disabled = t !== 'standalone'; });
            closeServiceDropdown(true);
            closeFreebieDropdown(true);
            closeComboDropdown(true);
            if (promoPriceInput) {
                promoPriceInput.placeholder = t === 'standalone' ? 'e.g. 299' : 'Auto-synced';
            }
        }

        typeSelect?.addEventListener('change', () => {
            syncOfferTypeFields();
            if (typeSelect.value === 'service_freebie') {
                renderSelectedFreebiesStrip(freebieCheckboxes.some(cb => cb.checked));
            } else if (typeSelect.value === 'combo') {
                renderSelectedCombosStrip(comboCheckboxes.some(cb => cb.checked));
            }
        });

        // Client-side validation across all 3 tabs before submit so hidden tabs never silently fail
        formEl?.addEventListener('submit', (e) => {
            clearModalErrors();
            const missingByStep = { 1: [], 2: [], 3: [] };
            let firstInvalidEl = null;

            const markInvalid = (step, el, label, focusTarget = null) => {
                missingByStep[step].push(label);
                el?.classList.add('is-field-invalid');
                if (!firstInvalidEl) firstInvalidEl = focusTarget || el;
            };

            // Step 1 checks
            const step1Pane = document.querySelector('[data-mo-step-pane="1"]');
            step1Pane?.querySelectorAll('[data-mo-required="1"]').forEach(el => {
                if (String(el.value || '').trim() === '') {
                    markInvalid(1, el, el.dataset.moLabel || el.name);
                }
            });
            const t = typeSelect?.value;
            if (t === 'combo' && !comboCheckboxes.some(cb => cb.checked)) {
                markInvalid(1, comboPickerBox, 'Linked Combo', comboSearchInput);
            } else if (t === 'service_freebie' && !freebieCheckboxes.some(cb => cb.checked)) {
                markInvalid(1, freebiePickerBox, 'Linked Service + Freebies', freebieSearchInput);
            } else if (t === 'standalone' && (!promoPriceInput || String(promoPriceInput.value).trim() === '') && (!priceLabelInput || String(priceLabelInput.value).trim() === '')) {
                markInvalid(1, promoPriceInput, 'Promo Price (QAR) or Price Label');
            }

            // Step 2 checks (all 7 pillars required)
            const step2Pane = document.querySelector('[data-mo-step-pane="2"]');
            step2Pane?.querySelectorAll('[data-mo-required="1"]').forEach(el => {
                if (String(el.value || '').trim() === '') {
                    markInvalid(2, el, el.dataset.moLabel || el.name);
                }
            });

            let firstBadStep = null;
            [1, 2, 3].forEach(s => {
                const dot = document.querySelector(`[data-step-err="${s}"]`);
                const hasErr = missingByStep[s].length > 0;
                dot?.classList.toggle('d-none', !hasErr);
                if (hasErr && firstBadStep === null) firstBadStep = s;
            });

            if (firstBadStep !== null) {
                e.preventDefault();
                setModalStep(firstBadStep);
                const allMissing = [...missingByStep[1], ...missingByStep[2], ...missingByStep[3]];
                if (clientValBanner) {
                    clientValBanner.textContent = `Please fill required fields: ${allMissing.slice(0, 4).join(', ')}${allMissing.length > 4 ? ` (+${allMissing.length - 4} more)` : ''}.`;
                    clientValBanner.classList.remove('d-none');
                }
                setTimeout(() => firstInvalidEl?.focus(), 60);
            }
        });

        // Modal Tab 3 Graphic Post Uploader
        const modalGraphicFileInput = document.getElementById('moGraphicFileInput');
        const modalRemoveGraphicInput = document.getElementById('moRemoveGraphicInput');
        const modalGraphicEmpty = document.getElementById('moModalGraphicEmpty');
        const modalGraphicPreview = document.getElementById('moModalGraphicPreview');
        const modalGraphicThumb = document.getElementById('moModalGraphicThumb');
        const modalGraphicName = document.getElementById('moModalGraphicName');
        const modalGraphicMeta = document.getElementById('moModalGraphicMeta');
        let modalGraphicObjectUrl = null;

        function revokeModalGraphicUrl() {
            if (modalGraphicObjectUrl) {
                URL.revokeObjectURL(modalGraphicObjectUrl);
                modalGraphicObjectUrl = null;
            }
        }

        function renderModalGraphicState({ url = null, name = '', meta = '' } = {}) {
            if (!modalGraphicEmpty || !modalGraphicPreview) return;
            if (url) {
                modalGraphicEmpty.classList.add('d-none');
                modalGraphicPreview.classList.remove('d-none');
                if (modalGraphicThumb) modalGraphicThumb.src = url;
                if (modalGraphicName) modalGraphicName.textContent = name || 'offer-graphic.png';
                if (modalGraphicMeta) modalGraphicMeta.textContent = meta || 'Current graphic post';
            } else {
                modalGraphicEmpty.classList.remove('d-none');
                modalGraphicPreview.classList.add('d-none');
                if (modalGraphicThumb) modalGraphicThumb.removeAttribute('src');
            }
        }

        function handleModalGraphicFileSelection(file) {
            if (!file) return;
            const errMsg = validateGraphicFileClient(file);
            if (errMsg) {
                showMoToast(errMsg);
                if (modalGraphicFileInput) modalGraphicFileInput.value = '';
                return;
            }
            revokeModalGraphicUrl();
            modalGraphicObjectUrl = URL.createObjectURL(file);
            if (modalRemoveGraphicInput) modalRemoveGraphicInput.value = '0';
            const sizeMb = (file.size / (1024 * 1024)).toFixed(2);
            renderModalGraphicState({
                url: modalGraphicObjectUrl,
                name: file.name,
                meta: `Ready to upload · ${sizeMb} MB`,
            });
        }

        modalGraphicFileInput?.addEventListener('change', () => {
            const file = modalGraphicFileInput.files?.[0];
            if (file) handleModalGraphicFileSelection(file);
        });

        modalGraphicEmpty?.addEventListener('click', () => modalGraphicFileInput?.click());
        modalGraphicEmpty?.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                modalGraphicFileInput?.click();
            }
        });
        if (modalGraphicEmpty) {
            ['dragenter', 'dragover'].forEach(evtName => {
                modalGraphicEmpty.addEventListener(evtName, (e) => {
                    e.preventDefault();
                    modalGraphicEmpty.classList.add('is-dragover');
                });
            });
            ['dragleave', 'drop'].forEach(evtName => {
                modalGraphicEmpty.addEventListener(evtName, (e) => {
                    e.preventDefault();
                    modalGraphicEmpty.classList.remove('is-dragover');
                });
            });
            modalGraphicEmpty.addEventListener('drop', (e) => {
                const file = e.dataTransfer?.files?.[0];
                if (!file || !modalGraphicFileInput) return;
                try {
                    const dt = new DataTransfer();
                    dt.items.add(file);
                    modalGraphicFileInput.files = dt.files;
                } catch (err) {}
                handleModalGraphicFileSelection(file);
            });
        }

        document.getElementById('moModalGraphicChangeBtn')?.addEventListener('click', () => {
            modalGraphicFileInput?.click();
        });

        document.getElementById('moModalGraphicRemoveBtn')?.addEventListener('click', () => {
            revokeModalGraphicUrl();
            if (modalGraphicFileInput) modalGraphicFileInput.value = '';
            if (modalRemoveGraphicInput) modalRemoveGraphicInput.value = '1';
            renderModalGraphicState({});
        });

        // Structured Service Items Builder & Multi-Select Channels inside Add/Edit Modal
        const serviceItemsContainer = document.getElementById('moServiceItemsContainer');
        const addServiceItemBtn = document.getElementById('moAddServiceItemBtn');
        const modalClearGpNoteBtn = document.getElementById('moModalClearGpNoteBtn');
        const modalClearVideoNoteBtn = document.getElementById('moModalClearVideoNoteBtn');
        const modalClearAdNoteBtn = document.getElementById('moModalClearAdNoteBtn');

        function setModalChannels(channels) {
            const list = Array.isArray(channels) && channels.length > 0 ? channels : ['Organic'];
            document.querySelectorAll('.js-mo-modal-ch-check').forEach(cb => {
                cb.checked = list.includes(cb.value);
            });
        }

        function reindexServiceItemRows() {
            if (!serviceItemsContainer) return;
            Array.from(serviceItemsContainer.querySelectorAll('.mo-item-builder-row')).forEach((row, idx) => {
                const nameInp = row.querySelector('.js-mo-item-name');
                const detailInp = row.querySelector('.js-mo-item-detail');
                const freeHidden = row.querySelector('.js-mo-item-free-hidden');
                const freeChk = row.querySelector('.js-mo-item-free');
                if (nameInp) nameInp.name = `service_items[${idx}][name]`;
                if (detailInp) detailInp.name = `service_items[${idx}][detail]`;
                if (freeHidden) freeHidden.name = `service_items[${idx}][is_free]`;
                if (freeChk) freeChk.name = `service_items[${idx}][is_free]`;
            });
        }

        function appendServiceItemRow(item = { name: '', detail: '', is_free: false }) {
            if (!serviceItemsContainer) return;
            const row = document.createElement('div');
            row.className = 'mo-item-builder-row';
            row.innerHTML = `
                <input type="text" class="form-control form-control-sm mo-input js-mo-item-name" maxlength="160" placeholder="Service or add-on name" value="${escapeHtml(item.name || '')}" style="flex:1.5;">
                <input type="text" class="form-control form-control-sm mo-input js-mo-item-detail" maxlength="160" placeholder="Duration / note (e.g. 45 min)" value="${escapeHtml(item.detail || '')}" style="flex:1;">
                <label class="d-inline-flex align-items-center gap-1 small mb-0 flex-shrink-0" style="color:#86e8be; font-size:11.5px; cursor:pointer; user-select:none;">
                    <input type="hidden" class="js-mo-item-free-hidden" value="0">
                    <input type="checkbox" class="js-mo-item-free" value="1" ${item.is_free ? 'checked' : ''} style="accent-color:#34d399;">
                    <span>Free</span>
                </label>
                <button type="button" class="mo-flyer-mini-action is-danger js-mo-remove-service-item" title="Remove item">&times;</button>
            `;
            serviceItemsContainer.appendChild(row);
            reindexServiceItemRows();
        }

        function renderModalServiceItems(items) {
            if (!serviceItemsContainer) return;
            serviceItemsContainer.innerHTML = '';
            if (Array.isArray(items) && items.length > 0) {
                items.forEach(item => appendServiceItemRow(item));
            }
        }

        addServiceItemBtn?.addEventListener('click', () => {
            appendServiceItemRow({ name: '', detail: '', is_free: false });
            serviceItemsContainer?.lastElementChild?.querySelector('.js-mo-item-name')?.focus();
        });

        serviceItemsContainer?.addEventListener('click', (e) => {
            const rm = e.target.closest('.js-mo-remove-service-item');
            if (!rm) return;
            rm.closest('.mo-item-builder-row')?.remove();
            reindexServiceItemRows();
        });

        modalClearGpNoteBtn?.addEventListener('click', () => {
            const stSel = document.getElementById('moModalGpStatus');
            const noteTa = document.getElementById('moModalGpAuditNote');
            if (stSel) stSel.value = 'ready';
            if (noteTa) noteTa.value = '';
            modalClearGpNoteBtn.classList.add('d-none');
        });
        modalClearVideoNoteBtn?.addEventListener('click', () => {
            const stSel = document.getElementById('moModalVideoStatus');
            const noteTa = document.getElementById('moModalVideoAuditNote');
            if (stSel) stSel.value = 'ready';
            if (noteTa) noteTa.value = '';
            modalClearVideoNoteBtn.classList.add('d-none');
        });
        modalClearAdNoteBtn?.addEventListener('click', () => {
            const stSel = document.getElementById('moModalAdStatus');
            const noteTa = document.getElementById('moModalAdAuditNote');
            if (stSel) stSel.value = 'ready';
            if (noteTa) noteTa.value = '';
            modalClearAdNoteBtn.classList.add('d-none');
        });

        window.openMonthlyOfferCreateModal = function () {
            if (!modalEl || !formEl) return;
            clearModalErrors();
            revokeModalGraphicUrl();
            if (modalGraphicFileInput) modalGraphicFileInput.value = '';
            if (modalRemoveGraphicInput) modalRemoveGraphicInput.value = '0';
            renderModalGraphicState({});
            document.getElementById('moModalTitle').textContent = 'Add Monthly Offer';
            formEl.action = '{{ route('offers.store') }}';
            document.getElementById('moFormMethod').value = 'POST';
            document.getElementById('moTitle').value = '';
            if (categorySelect) {
                categorySelect.value = (activeCategory !== 'all' && activeCategory !== 'uncategorized') ? activeCategory : '';
            }
            typeSelect.value = 'combo';
            priceLabelManuallyEdited = false;
            setSelectedComboIds([], false);
            setSelectedFreebieIds([], false);
            setSelectedServiceIds([]);
            renderModalServiceItems([]);
            promoPriceInput.value = '';
            if (priceLabelInput) priceLabelInput.value = '';
            if (document.getElementById('moFunnelRole')) document.getElementById('moFunnelRole').value = '';
            setModalChannels(['Organic']);
            if (document.getElementById('moModalGpStatus')) document.getElementById('moModalGpStatus').value = 'to_design';
            if (document.getElementById('moModalGpAuditNote')) document.getElementById('moModalGpAuditNote').value = '';
            modalClearGpNoteBtn?.classList.add('d-none');
            if (document.getElementById('moModalVideoStatus')) document.getElementById('moModalVideoStatus').value = 'to_shoot';
            if (document.getElementById('moModalVideoAuditNote')) document.getElementById('moModalVideoAuditNote').value = '';
            modalClearVideoNoteBtn?.classList.add('d-none');
            if (document.getElementById('moModalAdStatus')) document.getElementById('moModalAdStatus').value = 'to_build';
            if (document.getElementById('moModalAdAuditNote')) document.getElementById('moModalAdAuditNote').value = '';
            modalClearAdNoteBtn?.classList.add('d-none');
            document.getElementById('moBranchScope').value = 'all';
            document.getElementById('moValidFrom').value = '{{ $todayQatar->copy()->startOfMonth()->toDateString() }}';
            document.getElementById('moValidUntil').value = '{{ $todayQatar->copy()->endOfMonth()->toDateString() }}';
            document.getElementById('moTerms').value = '';
            document.getElementById('moStaffNotes').value = '';
            document.getElementById('moIsActive').checked = true;
            pillarKeys.forEach(k => {
                const el = document.getElementById(`moPillar_${k}`);
                if (el) el.value = '';
            });
            document.getElementById('moWhatsappScript').value = '';
            document.getElementById('moVideoScript').value = '';
            syncOfferTypeFields();
            renderSelectedServicesStrip();
            renderSelectedFreebiesStrip(false);
            renderSelectedCombosStrip(false);
            setModalStep(1);
            bootstrap.Modal.getOrCreateInstance(modalEl).show();
        };

        function openMonthlyOfferEditModal(offer, initialStep = 1, focusFieldId = null) {
            if (!modalEl || !formEl || !offer) return;
            clearModalErrors();
            revokeModalGraphicUrl();
            if (modalGraphicFileInput) modalGraphicFileInput.value = '';
            if (modalRemoveGraphicInput) modalRemoveGraphicInput.value = '0';
            if (offer.has_graphic_post && offer.graphic_post_url) {
                renderModalGraphicState({
                    url: offer.graphic_post_url,
                    name: offer.graphic_filename || 'offer-graphic.png',
                    meta: 'Current graphic post',
                });
            } else {
                renderModalGraphicState({});
            }
            document.getElementById('moModalTitle').textContent = 'Edit Monthly Offer';
            formEl.action = `/monthly-offers/${offer.id}`;
            document.getElementById('moFormMethod').value = 'PUT';
            document.getElementById('moTitle').value = offer.title || '';
            if (categorySelect) {
                categorySelect.value = offer.category || '';
            }
            typeSelect.value = offer.offer_type || 'standalone';
            const linkedComboIds = Array.isArray(offer.combo_ids) && offer.combo_ids.length > 0
                ? offer.combo_ids
                : (offer.combo_id ? [offer.combo_id] : []);
            const linkedFreebieIds = Array.isArray(offer.service_freebie_package_ids) && offer.service_freebie_package_ids.length > 0
                ? offer.service_freebie_package_ids
                : (offer.service_freebie_id ? [offer.service_freebie_id] : []);
            setSelectedComboIds(linkedComboIds, false);
            setSelectedFreebieIds(linkedFreebieIds, false);
            setSelectedServiceIds(offer.service_ids || []);
            renderModalServiceItems(offer.service_items || []);
            promoPriceInput.value = offer.promo_price_qar ?? '';
            if (priceLabelInput) priceLabelInput.value = offer.price_label || '';

            // Preserve custom manual Price Label overrides on already-linked offers while keeping auto-sync active otherwise
            priceLabelManuallyEdited = false;
            if ((offer.offer_type === 'service_freebie' || offer.offer_type === 'combo') && String(offer.price_label || '').trim() !== '') {
                const activeBoxes = offer.offer_type === 'service_freebie'
                    ? freebieCheckboxes.filter(cb => cb.checked)
                    : comboCheckboxes.filter(cb => cb.checked);
                const autoSummary = computeTieredSummaryJs(activeBoxes.map(cb => Number(cb.dataset.pkgPrice || 0)));
                if (autoSummary.priceLabel && String(offer.price_label).trim() !== autoSummary.priceLabel) {
                    priceLabelManuallyEdited = true;
                }
            }

            if (document.getElementById('moFunnelRole')) document.getElementById('moFunnelRole').value = offer.funnel_role || '';
            setModalChannels(offer.channels || ['Organic']);
            const gpStatusEl = document.getElementById('moModalGpStatus');
            const gpNoteEl = document.getElementById('moModalGpAuditNote');
            if (gpStatusEl) gpStatusEl.value = offer.flyer_status || 'to_design';
            if (gpNoteEl) gpNoteEl.value = offer.flyer_audit_note || '';
            if (modalClearGpNoteBtn) {
                const showClear = offer.flyer_status === 'fix_needed' || Boolean(offer.flyer_audit_note);
                modalClearGpNoteBtn.classList.toggle('d-none', !showClear);
            }
            const vidStatusEl = document.getElementById('moModalVideoStatus');
            const vidNoteEl = document.getElementById('moModalVideoAuditNote');
            if (vidStatusEl) vidStatusEl.value = offer.video_status || 'to_shoot';
            if (vidNoteEl) vidNoteEl.value = offer.video_audit_note || '';
            if (modalClearVideoNoteBtn) {
                const showClearVid = offer.video_status === 'fix_needed' || Boolean(offer.video_audit_note);
                modalClearVideoNoteBtn.classList.toggle('d-none', !showClearVid);
            }
            const adStatusEl = document.getElementById('moModalAdStatus');
            const adNoteEl = document.getElementById('moModalAdAuditNote');
            if (adStatusEl) adStatusEl.value = offer.ad_creative_status || 'to_build';
            if (adNoteEl) adNoteEl.value = offer.ad_creative_audit_note || '';
            if (modalClearAdNoteBtn) {
                const showClearAd = offer.ad_creative_status === 'fix_needed' || Boolean(offer.ad_creative_audit_note);
                modalClearAdNoteBtn.classList.toggle('d-none', !showClearAd);
            }
            document.getElementById('moBranchScope').value = offer.branch_scope || 'all';
            document.getElementById('moValidFrom').value = offer.valid_from || '';
            document.getElementById('moValidUntil').value = offer.valid_until || '';
            document.getElementById('moTerms').value = offer.terms_and_conditions || '';
            document.getElementById('moStaffNotes').value = offer.staff_notes || '';
            document.getElementById('moIsActive').checked = Boolean(offer.is_active);
            pillarKeys.forEach(k => {
                const el = document.getElementById(`moPillar_${k}`);
                if (el) el.value = offer[k] || '';
            });
            document.getElementById('moWhatsappScript').value = offer.whatsapp_script || '';
            document.getElementById('moVideoScript').value = offer.video_shooting_script || '';
            syncOfferTypeFields();
            renderSelectedServicesStrip();
            renderSelectedFreebiesStrip(false);
            renderSelectedCombosStrip(false);
            setModalStep(initialStep);
            bootstrap.Modal.getOrCreateInstance(modalEl).show();
            if (focusFieldId) {
                setTimeout(() => document.getElementById(focusFieldId)?.focus(), 220);
            }
        }

        document.getElementById('addOfferBtn')?.addEventListener('click', window.openMonthlyOfferCreateModal);
        document.getElementById('addOfferStandaloneBtn')?.addEventListener('click', window.openMonthlyOfferCreateModal);

        document.querySelectorAll('.js-mo-edit-btn').forEach(btn => {
            btn.addEventListener('click', (e) => {
                e.stopPropagation();
                closeAllCardMenus();
                const offer = getOfferPayloadById(btn.dataset.offerId);
                if (offer) openMonthlyOfferEditModal(offer, 1);
            });
        });

        // Drawer quick-edit shortcuts (Admin / full services editors)
        document.getElementById('moDrawerEditBtn')?.addEventListener('click', () => {
            if (!activeDrawerOffer) return;
            const target = activeDrawerOffer;
            closePlaybookDrawer();
            openMonthlyOfferEditModal(target, 1);
        });
        @if ($canDeleteOffers)
        document.getElementById('moDrawerDeleteBtn')?.addEventListener('click', () => {
            if (!activeDrawerOffer || !activeDrawerOffer.id) return;
            const title = activeDrawerOffer.title || 'this offer';
            if (!window.confirm(`Delete monthly offer "${title}"?`)) return;
            const form = document.getElementById('moDrawerDeleteForm');
            if (!form) return;
            form.action = `/monthly-offers/${activeDrawerOffer.id}`;
            form.submit();
        });
        @endif
        document.getElementById('moDetailsEditServicesBtn')?.addEventListener('click', () => {
            if (!activeDrawerOffer) return;
            const target = activeDrawerOffer;
            closePlaybookDrawer();
            openMonthlyOfferEditModal(target, 1, 'moAddServiceItemBtn');
        });
        document.getElementById('moDetailsEditGpNoteBtn')?.addEventListener('click', () => {
            if (!activeDrawerOffer) return;
            const target = activeDrawerOffer;
            closePlaybookDrawer();
            openMonthlyOfferEditModal(target, 3, 'moModalGpAuditNote');
        });
        document.getElementById('moDrawerAddWaBtn')?.addEventListener('click', () => {
            if (!activeDrawerOffer) return;
            const target = activeDrawerOffer;
            closePlaybookDrawer();
            openMonthlyOfferEditModal(target, 3, 'moWhatsappScript');
        });
        document.getElementById('moDrawerAddVideoBtn')?.addEventListener('click', () => {
            if (!activeDrawerOffer) return;
            const target = activeDrawerOffer;
            closePlaybookDrawer();
            openMonthlyOfferEditModal(target, 3, 'moVideoScript');
        });

        syncOfferTypeFields();
        renderSelectedServicesStrip();
        renderSelectedFreebiesStrip(false);
        renderSelectedCombosStrip(false);

        @if ($hasAnyOfferValidationErr && $canEditOffers)
            // Re-open modal automatically on server-side validation error at the first tab with errors
            if (modalEl) {
                const firstErrStep = {{ $hasOfferTab1Err ? 1 : ($hasOfferTab2Err ? 2 : 3) }};
                setModalStep(firstErrStep);
                bootstrap.Modal.getOrCreateInstance(modalEl).show();
            }
        @endif
    })();
</script>
