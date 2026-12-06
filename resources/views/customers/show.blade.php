@extends('layouts.app')
@section('title', $customer->name ?? 'Client Profile')

<style>
    .profile-stat {
        border: 1px solid rgba(217, 143, 131,0.16);
        border-radius: 10px;
        padding: 14px 18px;
        text-align: center;
    }

    .profile-stat .value {
        font-size: 22px;
        font-weight: 700;
        color: #e79a91;
    }

    .profile-stat .label {
        font-size: 12px;
        color: #c9a39a;
        text-transform: uppercase;
        letter-spacing: .02em;
    }

    .appt-row {
        border: 1px solid rgba(217, 143, 131,0.16);
        border-radius: 8px;
        padding: 10px 14px;
        margin-bottom: 8px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 10px;
    }

    .status-badge {
        font-size: 11px;
        font-weight: 700;
        padding: 3px 10px;
        border-radius: 999px;
        color: #fff;
        text-transform: capitalize;
    }

    .fav-chip {
        display: inline-block;
        background: rgba(217, 143, 131,0.08);
        border-radius: 999px;
        padding: 4px 12px;
        font-size: 12.5px;
        margin: 0 6px 6px 0;
    }

    .profile-stat.loyalty {
        background: linear-gradient(135deg, rgba(201,166,107,0.14), rgba(36,30,28,0.6));
        border-color: rgba(201,166,107,0.3);
    }

    .profile-stat.loyalty .value {
        color: #c97b4a;
    }

    .loyalty-row {
        display: flex;
        justify-content: space-between;
        font-size: 12.5px;
        padding: 5px 0;
        border-bottom: 1px solid rgba(217, 143, 131,0.07);
    }

    .loyalty-row .pts-earn { color: #8ea88a; font-weight: 700; }
    .loyalty-row .pts-redeem { color: #a8524a; font-weight: 700; }

    .planner-row {
        border: 1px solid rgba(217, 143, 131,0.16);
        border-radius: 8px;
        padding: 12px 16px;
        margin-bottom: 8px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 12px;
        flex-wrap: wrap;
    }

    .planner-status {
        font-size: 11px;
        font-weight: 700;
        padding: 3px 10px;
        border-radius: 999px;
        color: #fff;
        white-space: nowrap;
    }

    .profile-stat.packages {
        background: linear-gradient(135deg, rgba(142,168,138,0.14), rgba(36,30,28,0.6));
        border-color: rgba(142,168,138,0.3);
    }

    .profile-stat.packages .value {
        color: #8ea88a;
    }

    .package-item {
        border: 1px solid rgba(217, 143, 131,0.16);
        border-radius: 8px;
        padding: 10px 14px;
        margin-bottom: 8px;
    }

    .package-item-head {
        display: flex;
        justify-content: space-between;
        align-items: center;
    }

    .package-item-head .name {
        font-weight: 700;
        font-size: 13.5px;
    }

    .package-status-badge {
        font-size: 10.5px;
        font-weight: 700;
        text-transform: uppercase;
        padding: 2px 9px;
        border-radius: 999px;
        color: #fff;
        white-space: nowrap;
    }

    .package-item-meta {
        font-size: 11.5px;
        color: #c9a39a;
        margin-top: 2px;
    }

    .package-svc-list {
        margin-top: 8px;
    }

    .package-svc-chip {
        display: flex;
        justify-content: space-between;
        font-size: 12px;
        padding: 3px 0;
    }

    .package-svc-chip .svc-status {
        font-size: 10.5px;
        font-weight: 700;
        text-transform: uppercase;
    }

    .package-svc-chip .svc-status.pending { color: #c9a66b; }
    .package-svc-chip .svc-status.redeemed { color: #8ea88a; }
    .package-svc-chip .svc-status.expired { color: #a8524a; }

    .freebie-flat-section {
        border-top: 1px solid rgba(255, 255, 255, 0.08);
        border-bottom: 1px solid rgba(255, 255, 255, 0.08);
        padding: 14px 0;
        margin-bottom: 20px;
    }

    .freebie-flat-row {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        padding: 9px 0;
        border-top: 1px solid rgba(255, 255, 255, 0.06);
        font-size: 12.5px;
    }

    .freebie-redeem-link {
        display: inline-flex;
        align-items: center;
        padding: 2px 10px;
        border-radius: 999px;
        border: 1px solid rgba(110, 231, 183, 0.42);
        background: rgba(110, 231, 183, 0.12);
        color: #6ee7b7;
        font-size: 11px;
        font-weight: 700;
        text-decoration: none;
        white-space: nowrap;
    }

    .freebie-redeem-link:hover {
        background: rgba(110, 231, 183, 0.22);
        color: #f8efe6;
    }

    /* Minimalist DND & Outreach History */
    .dnd-header-indicator {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 2px 9px;
        border-radius: 6px;
        font-size: 12.5px;
        font-weight: 500;
        color: #fda4af;
        background: rgba(253, 164, 175, 0.08);
        border: 1px solid rgba(253, 164, 175, 0.3);
    }

    .snooze-header-indicator {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 2px 9px;
        border-radius: 6px;
        font-size: 12.5px;
        font-weight: 500;
        color: #d4a373;
        background: rgba(212, 163, 115, 0.08);
        border: 1px solid rgba(212, 163, 115, 0.28);
        font-variant-numeric: tabular-nums;
    }

    .dnd-toggle-btn {
        border: 1px solid rgba(253, 164, 175, 0.28);
        background: transparent;
        color: #fda4af;
        font-size: 13px;
        font-weight: 500;
        padding: 4px 10px;
        border-radius: 7px;
        cursor: pointer;
        transition: background-color 160ms cubic-bezier(0.22, 1, 0.36, 1), border-color 160ms cubic-bezier(0.22, 1, 0.36, 1), color 160ms cubic-bezier(0.22, 1, 0.36, 1);
    }

    .dnd-toggle-btn:hover {
        background: rgba(253, 164, 175, 0.12);
        border-color: rgba(253, 164, 175, 0.5);
    }

    .dnd-toggle-btn.is-active {
        border-color: rgba(229, 184, 168, 0.32);
        color: #e5b8a8;
    }

    .dnd-toggle-btn.is-active:hover {
        background: rgba(229, 184, 168, 0.1);
        border-color: rgba(229, 184, 168, 0.52);
    }

    .dnd-confirm-bar {
        margin-top: -10px;
        margin-bottom: 18px;
        padding: 12px 16px;
        border-radius: 10px;
        border: 1px solid rgba(253, 164, 175, 0.28);
        background: rgba(253, 164, 175, 0.06);
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        flex-wrap: wrap;
    }

    .outreach-history-section {
        border: 1px solid rgba(229, 184, 168, 0.16);
        border-radius: 12px;
        padding: 16px 18px;
        margin-bottom: 24px;
        background: rgba(28, 23, 22, 0.65);
    }

    .outreach-history-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        flex-wrap: wrap;
        padding-bottom: 10px;
        border-bottom: 1px solid rgba(229, 184, 168, 0.12);
    }

    .outreach-history-title {
        font-size: 15px;
        font-weight: 600;
        color: #f8efe6;
        letter-spacing: -0.01em;
    }

    .outreach-history-row {
        display: flex;
        align-items: baseline;
        justify-content: space-between;
        gap: 14px;
        flex-wrap: wrap;
        padding: 10px 0;
        border-bottom: 1px solid rgba(229, 184, 168, 0.08);
        font-size: 13.5px;
    }

    .outreach-history-row:last-child {
        border-bottom: none;
        padding-bottom: 0;
    }

    .outreach-history-meta {
        color: #b8a29a;
        font-size: 13px;
        font-variant-numeric: tabular-nums;
    }

    .outreach-outcome {
        font-weight: 600;
        font-size: 13px;
    }

    .outreach-outcome-sent,
    .outreach-outcome-booked,
    .outreach-outcome-replied {
        color: #6ee7b7;
    }

    .outreach-outcome-snoozed,
    .outreach-outcome-no_answer {
        color: #d4a373;
    }

    .outreach-outcome-dnd {
        color: #fda4af;
    }

    .outreach-quick-btn {
        border: 1px solid rgba(229, 184, 168, 0.28);
        background: rgba(217, 143, 131, 0.12);
        color: #f8efe6;
        font-size: 13px;
        font-weight: 500;
        padding: 5px 12px;
        border-radius: 8px;
        display: inline-flex;
        align-items: center;
        gap: 6px;
        cursor: pointer;
        transition: background-color 160ms cubic-bezier(0.22, 1, 0.36, 1), border-color 160ms cubic-bezier(0.22, 1, 0.36, 1);
    }

    .outreach-quick-btn:hover {
        background: rgba(217, 143, 131, 0.24);
        border-color: rgba(229, 184, 168, 0.5);
    }

    @media (prefers-reduced-motion: reduce) {
        .dnd-toggle-btn,
        .outreach-quick-btn {
            transition: none !important;
        }
    }

    @media print {
        .freebie-flat-section, .outreach-history-section, .card, .profile-stat, .appt-row, .planner-row, .package-item {
            background: #ffffff !important;
            color: #111111 !important;
            border-color: #dddddd !important;
        }
        .freebie-redeem-link, .btn, .wa-trigger, .dnd-toggle-btn, .dnd-confirm-bar, .outreach-quick-btn {
            display: none !important;
        }
    }
</style>

@section('content')
    @php
        $customerIsDnd = $customer->isDnd();
        $customerWhatsappDigits = \App\Models\Customer::whatsappDigits($customer->phone);
        $outreachStoreUrl = route('customers.outreach-logs.store', $customer->id);
        $dndToggleUrl = route('customers.dnd.toggle', $customer->id);
    @endphp
    <div class="d-flex justify-content-between align-items-start mb-4 flex-wrap gap-2">
        <div>
            <div class="d-flex align-items-center flex-wrap gap-2 mb-1">
                <h4 class="fw-bold mb-0">{{ $customer->name ?? 'Unnamed Client' }}</h4>
                <span class="dnd-header-indicator {{ $customerIsDnd ? '' : 'd-none' }}" id="clientDndHeaderBadge">
                    Do Not Disturb active<span id="clientDndHeaderReason">{{ $customer->dnd_reason ? ' · ' . $customer->dnd_reason : '' }}</span>
                </span>
                @if (!empty($activeSnoozeUntil))
                    <span class="snooze-header-indicator" id="clientSnoozeHeaderBadge">
                        Snoozed until {{ $activeSnoozeUntil->format('d M Y') }}
                    </span>
                @else
                    <span class="snooze-header-indicator d-none" id="clientSnoozeHeaderBadge"></span>
                @endif
            </div>
            <div class="text-muted d-flex align-items-center flex-wrap gap-2">
                <span><i class="bx bx-phone"></i> {{ $customer->phone }}</span>
                @if ($customer->email)
                    <span>· <i class="bx bx-envelope"></i> {{ $customer->email }}</span>
                @endif
                @php
                    $profileBranchLabel = $customer->branch_label ?: \App\Models\Customer::branchLabel($lastCompletedVisit?->branch ?? null);
                @endphp
                @if ($profileBranchLabel)
                    <span style="display:inline-flex;align-items:center;padding:1px 9px;border-radius:999px;font-size:11.5px;font-weight:500;color:#e5b8a8;background:rgba(229,184,168,0.1);border:1px solid rgba(229,184,168,0.24);">
                        {{ $profileBranchLabel }}
                    </span>
                @endif
                <span>· Client since {{ $customer->created_at->format('M Y') }}</span>
            </div>
        </div>
        <div class="d-flex align-items-center flex-wrap gap-2">
            <a href="{{ route('customers.index') }}" class="btn btn-outline-secondary btn-sm">
                <i class="bx bx-arrow-back"></i> Back to Clients
            </a>
            @moduleEdit('clients')
                <button type="button"
                    class="dnd-toggle-btn {{ $customerIsDnd ? 'is-active' : '' }}"
                    id="clientDndToggleBtn"
                    data-is-dnd="{{ $customerIsDnd ? '1' : '0' }}">
                    {{ $customerIsDnd ? 'Clear DND' : 'Mark DND' }}
                </button>
                <button type="button" class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#editClientModal">
                    <i class="bx bx-edit"></i> Edit Profile
                </button>
            @endmoduleEdit
            <a href="{{ route('appointments.calendar', array_filter(['open_booking' => 1, 'customer_id' => $customer->id, 'name' => $customer->name, 'phone' => $customer->phone, 'branch' => $customer->branch ?: $lastCompletedVisit?->branch])) }}" class="btn btn-primary btn-sm">
                <i class="bx bx-plus"></i> Book Appointment
            </a>
        </div>
    </div>

    @moduleEdit('clients')
        <div class="dnd-confirm-bar d-none" id="clientDndConfirmBar" role="region" aria-label="Confirm Do Not Disturb change">
            <div class="d-flex align-items-center flex-wrap gap-2 flex-grow-1">
                <span id="clientDndConfirmText" style="font-size: 13.5px; color: #f8efe6; font-weight: 500;">
                    {{ $customerIsDnd ? 'Clear Do Not Disturb and restore promotional outreach eligibility?' : 'Mark client Do Not Disturb? Permanently excludes them from promotional outreach.' }}
                </span>
                <input type="text" id="clientDndConfirmReason" class="form-control form-control-sm {{ $customerIsDnd ? 'd-none' : '' }}"
                    maxlength="180" placeholder="Optional reason"
                    style="max-width: 260px; background: rgba(14, 11, 10, 0.7); border-color: rgba(253, 164, 175, 0.3); color: #f8efe6;">
            </div>
            <div class="d-flex align-items-center gap-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" id="clientDndConfirmCancel">Cancel</button>
                <button type="button" class="dnd-toggle-btn" id="clientDndConfirmSubmit"
                    style="background: rgba(253, 164, 175, 0.16); font-weight: 600;">
                    {{ $customerIsDnd ? 'Confirm Clear DND' : 'Confirm Mark DND' }}
                </button>
            </div>
        </div>
    @endmoduleEdit

    <div class="row g-3 mb-4">
        <div class="col-6 col-md-3">
            <div class="profile-stat">
                <div class="value">{{ number_format($lifetimeValue, 2) }}</div>
                <div class="label">Lifetime Value (QAR)</div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="profile-stat">
                <div class="value">{{ $customer->appointments_count }}</div>
                <div class="label">Total Visits</div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="profile-stat">
                <div class="value">{{ $upcoming->count() }}</div>
                <div class="label">Upcoming</div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="profile-stat">
                @php
                    $lastCompletedVisit = $appointments->firstWhere('status', 'completed');
                @endphp
                <div class="value">
                    {{ $lastCompletedVisit ? $lastCompletedVisit->appointment_datetime->format('d M Y') : '—' }}
                </div>
                <div class="label">Last Visit</div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="profile-stat loyalty">
                <div class="value"><i class="bx bx-diamond"></i> {{ $customer->loyalty_points }}</div>
                <div class="label">Loyalty Points</div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="profile-stat packages">
                <div class="value"><i class="bx bx-gift"></i> {{ $customer->pending_package_service_count }}</div>
                <div class="label">Pending Package Services</div>
            </div>
        </div>
    </div>

    <!-- 🧠 Hormozi LTV & Ascension Playbook Card -->
    <div class="card mb-4" style="border: 1px solid rgba(201, 166, 107, 0.35); background: linear-gradient(135deg, rgba(36, 30, 28, 0.92), rgba(52, 40, 35, 0.85));">
        <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2" style="border-bottom: 1px solid rgba(201, 166, 107, 0.2);">
            <div class="d-flex align-items-center flex-wrap gap-2">
                <span class="fw-bold" style="color: #f3d9a4; font-size: 15px;">🧠 Hormozi LTV &amp; Ascension Playbook</span>
                <span class="text-muted small">Smart package upgrades &amp; new services to suggest</span>
            </div>
            <a href="{{ route('appointments.calendar', $rebookFavoriteParams ?? ['customer_id' => $customer->id, 'phone' => $customer->phone, 'name' => $customer->name]) }}"
                class="btn btn-sm btn-warning fw-semibold text-dark tooltip-bottom tooltip-align-right"
                data-tooltip="Book her favorite service and stylist on the Calendar">
                📅 Rebook Favorite Visit
            </a>
        </div>
        <div class="card-body">
            <div class="row g-3">
                <div class="col-md-6">
                    <div class="p-3 rounded h-100" style="background: rgba(255, 255, 255, 0.03); border: 1px solid rgba(201, 166, 107, 0.2);">
                        <div class="small text-uppercase fw-bold mb-2 d-flex align-items-center gap-1" style="color: #c9a66b; letter-spacing: .04em;">
                            <span>🎟️ Next Ascension Pitch (Package Upgrade)</span>
                            <span class="crm-tooltip-trigger tooltip-bottom" tabindex="0"
                                data-tooltip="Booked the same service 2+ times without an active package.">ⓘ</span>
                        </div>
                        @if (!empty($ascensionOpportunities) && $ascensionOpportunities->isNotEmpty())
                            @foreach ($ascensionOpportunities as $opp)
                                <div class="mb-2">
                                    <div class="fw-bold" style="color: #f2e6e2;">
                                        Recommend: <span style="color: #e79a91;">{{ $opp['combo_name'] }}</span>
                                        <span class="badge bg-warning text-dark ms-1">{{ number_format($opp['combo_price'], 0) }} QAR · {{ $opp['quantity_included'] }} sessions</span>
                                    </div>
                                    <div class="small text-muted mt-1">
                                        {{ $opp['pitch'] }}
                                    </div>
                                </div>
                            @endforeach
                        @else
                            <div class="small text-muted">
                                @if ($customer->pending_package_service_count > 0)
                                    Client currently has <strong>{{ $customer->pending_package_service_count }}</strong> active package session(s) ready to redeem. Focus on redeeming and renewing before expiry.
                                @else
                                    No repeat uncovered service with 2+ completed visits yet — nurture toward her 2nd visit to unlock a multi-session Combo package pitch.
                                @endif
                            </div>
                        @endif
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="p-3 rounded h-100" style="background: rgba(255, 255, 255, 0.03); border: 1px solid rgba(142, 168, 138, 0.22);">
                        <div class="small text-uppercase fw-bold mb-2 d-flex align-items-center gap-1" style="color: #8ea88a; letter-spacing: .04em;">
                            <span>✨ Cross-Department Upsell Opportunity</span>
                            <span class="crm-tooltip-trigger tooltip-bottom" tabindex="0"
                                data-tooltip="Salon departments she has never tried yet (0 visits).">ⓘ</span>
                        </div>
                        @if (!empty($uncapturedCategoryNames))
                            <div class="fw-semibold mb-1" style="color: #f2e6e2;">
                                Never tried {{ implode(' or ', $uncapturedCategoryNames) }}
                            </div>
                            <div class="small text-muted">
                                @if (!empty($suggestedAddonService))
                                    Suggest an express chair-side add-on or complimentary 5-min consultation for <strong>{{ $suggestedAddonService->name }}</strong> ({{ number_format((float) $suggestedAddonService->price, 0) }} QAR · {{ $suggestedAddonService->duration }} mins) during her next visit.
                                @else
                                    Offer a complimentary 5-minute specialist consultation or express chair-side add-on in {{ $uncapturedCategoryNames[0] }} on her next visit.
                                @endif
                            </div>
                        @else
                            <div class="small text-muted">
                                Full-spectrum VIP! She has explored every salon department — reward her with priority VIP slot access.
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header fw-semibold d-flex align-items-center flex-wrap gap-1">
            <span>Beauty Planner — Maintenance &amp; Re-booking Timeline</span>
            <span class="crm-tooltip-trigger tooltip-bottom" tabindex="0"
                data-tooltip="Calculates next due dates from each service's rebooking interval.">ⓘ</span>
            <span class="text-muted small fw-normal ms-1">Auto-tracked from treatment history</span>
        </div>
        <div class="card-body">
            @php
                $plannerColors = ['overdue' => '#a8524a', 'due_soon' => '#c9a66b', 'upcoming' => '#8aa6ab', 'scheduled' => '#8ea88a'];
                $plannerLabels = ['overdue' => 'Overdue', 'due_soon' => 'Due Soon', 'upcoming' => 'On Track', 'scheduled' => 'Upcoming Booking'];
                $plannerTooltips = [
                    'overdue' => 'Past due date with no upcoming booking.',
                    'due_soon' => 'Due for a refresh within the next 7 days.',
                    'upcoming' => 'Still within normal maintenance window.',
                    'scheduled' => 'Already has an upcoming appointment booked.',
                ];
            @endphp
            @forelse ($maintenanceSchedule as $row)
                <div class="planner-row">
                    <div>
                        <strong>{{ $row->service_name }}</strong>
                        <div class="text-muted small">
                            Last visit {{ $row->last_visit->format('d M Y') }} · re-books every {{ $row->interval_days }} days
                            · next due {{ $row->next_due->format('d M Y') }}
                        </div>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <span class="planner-status"
                            style="background:{{ $plannerColors[$row->urgency] ?? '#8aa6ab' }}"
                            data-tooltip="{{ $plannerTooltips[$row->urgency] ?? '' }}">
                            @if ($row->urgency === 'scheduled' && !empty($row->upcoming_appointment_date))
                                Upcoming Booking on {{ $row->upcoming_appointment_date->format('d M') }}
                            @else
                                {{ $plannerLabels[$row->urgency] ?? 'On Track' }}
                                {{ $row->days_until < 0 ? '· ' . abs($row->days_until) . 'd ago' : ($row->days_until === 0 ? '· today' : '· in ' . $row->days_until . 'd') }}
                            @endif
                        </span>
                        <button type="button" class="btn btn-sm btn-outline-success wa-trigger"
                            data-name="{{ $customer->name ?? 'there' }}"
                            data-phone="{{ $customer->phone }}"
                            data-whatsapp-digits="{{ $customerWhatsappDigits }}"
                            data-outreach-url="{{ $outreachStoreUrl }}"
                            data-pipeline="beauty_planner"
                            data-is-dnd="{{ $customerIsDnd ? '1' : '0' }}"
                            data-dnd-reason="{{ $customer->dnd_reason ?? '' }}"
                            data-branch="{{ $profileBranchLabel ?? '' }}"
                            data-service="{{ $row->service_name }}"
                            data-last-visit="{{ $row->last_visit->format('d M Y') }}"
                            data-days-since="{{ $row->days_since_visit }}"
                            data-loyalty="{{ $customer->loyalty_points }}"
                            data-interval="{{ $row->interval_days }}">
                            <i class="bx bxl-whatsapp"></i> Message
                        </button>
                    </div>
                </div>
            @empty
                <p class="text-muted mb-0">No recurring treatments tracked yet. Set a re-booking interval on a service to start tracking it here.</p>
            @endforelse
        </div>
    </div>

    <!-- Minimalist Outreach History Section -->
    <div class="outreach-history-section" id="outreachHistorySection">
        <div class="outreach-history-head">
            <div class="d-flex align-items-center flex-wrap gap-2">
                <span class="outreach-history-title">Outreach history</span>
                <span class="outreach-history-meta" id="outreachHistoryCount">
                    {{ isset($outreachLogs) ? $outreachLogs->count() : 0 }} logged
                </span>
            </div>
            <button type="button" class="outreach-quick-btn wa-trigger"
                data-name="{{ $customer->name ?? 'there' }}"
                data-phone="{{ $customer->phone }}"
                data-whatsapp-digits="{{ $customerWhatsappDigits }}"
                data-outreach-url="{{ $outreachStoreUrl }}"
                data-pipeline="manual_360"
                data-is-dnd="{{ $customerIsDnd ? '1' : '0' }}"
                data-dnd-reason="{{ $customer->dnd_reason ?? '' }}"
                data-branch="{{ $profileBranchLabel ?? '' }}"
                data-service="{{ $lastCompletedVisit?->service_name ?: 'your next visit' }}"
                data-last-visit="{{ $lastCompletedVisit ? $lastCompletedVisit->appointment_datetime->format('d M Y') : '' }}"
                data-days-since="{{ $lastCompletedVisit ? max(0, (int) $lastCompletedVisit->appointment_datetime->diffInDays(now())) : 0 }}"
                data-loyalty="{{ $customer->loyalty_points }}"
                data-interval="30">
                <i class="bx bxl-whatsapp"></i>
                <span>Follow-up script</span>
            </button>
        </div>

        <div id="outreachHistoryList" class="mt-2">
            @forelse ($outreachLogs ?? [] as $log)
                <div class="outreach-history-row">
                    <div class="d-flex align-items-baseline flex-wrap gap-2 min-w-0">
                        <span class="outreach-outcome outreach-outcome-{{ $log->outcome }}">
                            {{ $log->outcomeLabel() }}
                        </span>
                        <span style="color: #f8efe6;">{{ $log->pipelineLabel() }}</span>
                        <span class="outreach-history-meta">· {{ $log->channelLabel() }}</span>
                        @if ($log->snooze_until)
                            <span class="outreach-history-meta">· until {{ $log->snooze_until->format('d M Y') }}</span>
                        @endif
                        @if ($log->notes)
                            <span class="outreach-history-meta">· {{ $log->notes }}</span>
                        @endif
                    </div>
                    <div class="outreach-history-meta text-nowrap">
                        {{ $log->agent?->name ?? 'System' }} · {{ $log->created_at?->timezone('Asia/Qatar')->format('d M Y, H:i') }}
                    </div>
                </div>
            @empty
                <div class="outreach-history-meta py-2" id="outreachHistoryEmpty">
                    No outreach touches logged yet.
                </div>
            @endforelse
        </div>
    </div>

    <div class="row g-4">
        <div class="col-lg-8">
            <div class="card mb-4">
                <div class="card-header fw-semibold">Upcoming Appointments</div>
                <div class="card-body">
                    @forelse ($upcoming as $a)
                        <div class="appt-row">
                            <div>
                                <strong>{{ $a->appointment_datetime->format('D, d M Y · h:i A') }}</strong>
                                <div class="text-muted small d-flex align-items-center gap-1 flex-wrap mt-1">
                                    @if ($a->display_combo_name)
                                        <span style="display:inline-flex;align-items:center;padding:1px 7px;border-radius:999px;font-size:10.5px;font-weight:700;color:#f8efe6;background:rgba(212,163,115,0.2);border:1px solid rgba(229,184,168,0.35);">
                                            {{ $a->display_combo_name }}
                                        </span>
                                    @endif
                                    @if ($a->decide_in_salon && !$a->display_combo_name)
                                        <span style="display:inline-flex;align-items:center;padding:1px 8px;border-radius:999px;font-size:10.5px;font-weight:600;color:#c9a39a;background:rgba(201,163,154,0.12);border:1px solid rgba(201,163,154,0.28);">
                                            Decide in Salon
                                        </span>
                                        <span>· {{ $a->staff->name ?? 'Unassigned' }}</span>
                                    @else
                                        <span>{{ $a->is_combo_tbd ? 'Choose in Salon' : $a->service_name }} · {{ $a->staff->name ?? 'Unassigned' }}</span>
                                    @endif
                                    @if ($a->price)
                                        <span>· {{ number_format($a->price, 2) }} QAR</span>
                                    @endif
                                </div>
                            </div>
                            <span class="status-badge" style="background:#d98f83">{{ $a->status }}</span>
                        </div>
                    @empty
                        <p class="text-muted mb-0">No upcoming appointments.</p>
                    @endforelse
                </div>
            </div>

            <div class="card">
                <div class="card-header fw-semibold">Past Appointments</div>
                <div class="card-body">
                    @php
                        $statusColors = ['pending' => '#d98f83', 'arrived' => '#b98ea3', 'in_progress' => '#c97b4a', 'completed' => '#8ea88a', 'no_show' => '#c9a39a', 'cancelled' => '#a8524a'];
                    @endphp
                    @forelse ($past as $a)
                        <div class="appt-row">
                            <div>
                                <strong>{{ $a->appointment_datetime->format('d M Y · h:i A') }}</strong>
                                <div class="text-muted small d-flex align-items-center gap-1 flex-wrap mt-1">
                                    @if ($a->display_combo_name)
                                        <span style="display:inline-flex;align-items:center;padding:1px 7px;border-radius:999px;font-size:10.5px;font-weight:700;color:#f8efe6;background:rgba(212,163,115,0.2);border:1px solid rgba(229,184,168,0.35);">
                                            {{ $a->display_combo_name }}
                                        </span>
                                    @endif
                                    @if ($a->decide_in_salon && !$a->display_combo_name)
                                        <span style="display:inline-flex;align-items:center;padding:1px 8px;border-radius:999px;font-size:10.5px;font-weight:600;color:#c9a39a;background:rgba(201,163,154,0.12);border:1px solid rgba(201,163,154,0.28);">
                                            Decide in Salon
                                        </span>
                                        <span>
                                            · {{ $a->staff->name ?? 'Unassigned' }}
                                            @if ($a->price)
                                                · {{ number_format($a->price, 2) }} QAR
                                            @endif
                                        </span>
                                    @else
                                        <span>
                                            {{ $a->is_combo_tbd ? 'Choose in Salon' : $a->service_name }} · {{ $a->staff->name ?? 'Unassigned' }}
                                            @if ($a->price)
                                                · {{ number_format($a->price, 2) }} QAR
                                            @endif
                                        </span>
                                    @endif
                                </div>
                            </div>
                            <span class="status-badge" style="background:{{ $statusColors[$a->status] ?? '#c9a39a' }}">
                                {{ str_replace('_', ' ', $a->status) }}
                            </span>
                        </div>
                    @empty
                        <p class="text-muted mb-0">No past appointments yet.</p>
                    @endforelse
                </div>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="card mb-4">
                <div class="card-header fw-semibold">Favorite Services</div>
                <div class="card-body">
                    @forelse ($favoriteServices as $service => $count)
                        <span class="fav-chip">{{ $service }} &times; {{ $count }}</span>
                    @empty
                        <p class="text-muted mb-0">No service history yet.</p>
                    @endforelse
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-header fw-semibold d-flex justify-content-between align-items-center">
                    <span>Combo Packages</span>
                    <span class="badge bg-success"><i class="bx bx-gift"></i> {{ $customer->pending_package_service_count }} pending</span>
                </div>
                <div class="card-body">
                    @php
                        $packageStatusColors = ['active' => '#8ea88a', 'completed' => '#c9a39a', 'expired' => '#a8524a'];
                    @endphp
                    @forelse ($clientPackages as $pkg)
                        <div class="package-item">
                            <div class="package-item-head">
                                <span class="name">{{ $pkg->combo_name }}</span>
                                <div class="d-flex align-items-center gap-1">
                                    @if ($pkg->sale_id === null)
                                        <span class="badge bg-info text-dark" style="font-size:10.5px;">
                                            Starts at Visit 1 checkout ({{ $pkg->effective_validity_days }} days)
                                        </span>
                                    @else
                                        <span class="package-status-badge" style="background:{{ $packageStatusColors[$pkg->status] ?? '#c9a39a' }}">
                                            {{ $pkg->status }}
                                        </span>
                                    @endif
                                    @if (auth()->user()?->isAdmin())
                                        <button type="button"
                                            class="btn btn-sm btn-outline-warning py-0 px-2"
                                            style="font-size:11px;"
                                            data-bs-toggle="modal"
                                            data-bs-target="#managePackageModal-{{ $pkg->id }}">
                                            Manage / Extend
                                        </button>
                                    @endif
                                </div>
                            </div>
                            <div class="package-item-meta">
                                @if ($pkg->sale_id === null || !$pkg->expires_at)
                                    Booked {{ $pkg->created_at->format('d M Y') }} · {{ number_format($pkg->price_paid, 2) }} QAR · awaiting Visit 1 payment
                                @else
                                    Bought {{ ($pkg->purchased_at ?? $pkg->created_at)->format('d M Y') }} · {{ number_format($pkg->price_paid, 2) }} QAR ·
                                    {{ $pkg->is_expired ? 'expired ' . $pkg->expires_at->format('d M Y') : 'valid until ' . $pkg->expires_at->format('d M Y') }}
                                @endif
                                · {{ $pkg->redeemed_count }} / {{ $pkg->effective_quantity_included }} redeemed
                            </div>
                            <div class="package-svc-list">
                                @php
                                    $namedPendingRowsCount = $pkg->services->where('status', 'pending')->count();
                                    $unnamedPendingSlots = max(0, $pkg->remaining_count - $namedPendingRowsCount);
                                @endphp
                                @foreach ($pkg->services as $svc)
                                    <div class="package-svc-chip">
                                        <span>{{ $svc->service_name }}</span>
                                        <span class="svc-status {{ $svc->status }}">{{ $svc->status }}</span>
                                    </div>
                                @endforeach
                                @if ($unnamedPendingSlots > 0)
                                    <div class="package-svc-chip">
                                        <span class="text-muted">{{ $unnamedPendingSlots }} more service{{ $unnamedPendingSlots === 1 ? '' : 's' }} available (any remaining option)</span>
                                        <span class="svc-status pending">pending</span>
                                    </div>
                                @endif
                            </div>
                        </div>
                    @empty
                        <p class="text-muted small mb-0">No combo packages purchased yet.</p>
                    @endforelse
                </div>
            </div>

            <!-- Flat Hairline Service + Freebies Section -->
            <div class="freebie-flat-section">
                @php
                    $availableFreebiesCount = isset($freebieCredits)
                        ? $freebieCredits->filter(fn ($fc) => $fc->effective_status === 'available')->count()
                        : 0;
                @endphp
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span class="fw-semibold" style="color: #f8efe6; font-size: 14px;">Service + Freebies</span>
                    @if ($availableFreebiesCount > 0)
                        <span style="font-size: 11.5px; font-weight: 700; color: #6ee7b7;">🎁 {{ $availableFreebiesCount }} available</span>
                    @endif
                </div>

                @forelse ($freebieCredits ?? [] as $credit)
                    @php
                        $effStatus = $credit->effective_status;
                        $pkgName = $credit->package?->name ?? 'Service + Freebies';
                        $anchorDateObj = $credit->anchorAppointment?->appointment_datetime ?: $credit->created_at;
                        $anchorDateLabel = $anchorDateObj ? $anchorDateObj->copy()->timezone('Asia/Qatar')->format('d M Y') : '—';
                        $validUntilLabel = $credit->expires_at ? $credit->expires_at->copy()->timezone('Asia/Qatar')->format('d M') : '—';
                        $redeemedSvcName = $credit->redeemedService?->name ?? 'Mini-Service';
                        $redeemedDateObj = $credit->redeemed_at ?: $credit->redemptionAppointment?->appointment_datetime;
                        $redeemedDateLabel = $redeemedDateObj ? $redeemedDateObj->copy()->timezone('Asia/Qatar')->format('d M Y') : '—';
                        $redeemParams = array_filter([
                            'open_booking' => 1,
                            'customer_id' => $customer->id,
                            'name' => $customer->name,
                            'phone' => $customer->phone,
                            'branch' => $customer->branch ?: $lastCompletedVisit?->branch,
                            'redeem_freebie_credit_id' => $credit->id,
                        ]);
                    @endphp
                    <div class="freebie-flat-row">
                        <div class="min-w-0">
                            <div class="fw-semibold" style="color: #f8efe6;">
                                {{ $pkgName }} <span style="color: #b8a29a; font-weight: 400;">· Slot #{{ $credit->slot_number }}</span>
                            </div>
                            <div style="font-size: 11.5px; color: #b8a29a;">
                                Anchor {{ $anchorDateLabel }} ·
                                @if ($effStatus === 'available')
                                    <span style="color: #6ee7b7; font-weight: 600;">{{ $credit->days_left }}d left · Valid until {{ $validUntilLabel }}</span>
                                @elseif ($effStatus === 'locked_until_paid')
                                    <span style="color: #d4a373; font-weight: 600;">Pending Payment</span>
                                @elseif ($effStatus === 'scheduled')
                                    <span style="color: #e5b8a8; font-weight: 600;">Scheduled: {{ $redeemedSvcName }} ({{ $redeemedDateLabel }})</span>
                                @elseif ($effStatus === 'redeemed')
                                    <span style="color: #6ee7b7; font-weight: 600;">✓ Redeemed: {{ $redeemedSvcName }} on {{ $redeemedDateLabel }}</span>
                                @elseif ($effStatus === 'expired')
                                    <span style="color: #fda4af; font-weight: 600;">Expired ({{ $validUntilLabel }})</span>
                                @elseif ($effStatus === 'voided')
                                    <span style="color: #8a7d76;">Voided</span>
                                @endif
                            </div>
                        </div>
                        @if ($effStatus === 'available')
                            <a href="{{ route('appointments.calendar', $redeemParams) }}" class="freebie-redeem-link">Redeem</a>
                        @endif
                    </div>
                @empty
                    <p class="text-muted small mb-0">No Service + Freebies credits yet.</p>
                @endforelse
            </div>

            <div class="card mb-4">
                <div class="card-header fw-semibold d-flex justify-content-between align-items-center">
                    <span>Loyalty &amp; Rewards</span>
                    <span class="badge bg-warning text-dark"><i class="bx bx-diamond"></i> {{ $customer->loyalty_points }} pts</span>
                </div>
                <div class="card-body">
                    @moduleEdit('clients')
                        <form action="{{ route('customers.loyalty.redeem', $customer->id) }}" method="POST" class="mb-3">
                            @csrf
                            <div class="row g-2">
                                <div class="col-4">
                                    <input type="number" name="points" class="form-control form-control-sm" placeholder="Points" min="1" max="{{ $customer->loyalty_points }}" required>
                                </div>
                                <div class="col-8">
                                    <input type="text" name="reward" class="form-control form-control-sm" placeholder="Reward (e.g. 50 QAR off)" required>
                                </div>
                            </div>
                            <button type="submit" class="btn btn-sm btn-outline-warning mt-2 w-100"
                                {{ $customer->loyalty_points < 1 ? 'disabled' : '' }}>
                                <i class="bx bx-gift"></i> Redeem Points
                            </button>
                        </form>
                    @endmoduleEdit

                    <h6 class="small fw-bold text-muted text-uppercase mb-2">Recent Activity</h6>
                    @forelse ($loyaltyHistory as $tx)
                        <div class="loyalty-row">
                            <span>{{ $tx->description }}</span>
                            <span class="{{ $tx->points >= 0 ? 'pts-earn' : 'pts-redeem' }}">
                                {{ $tx->points >= 0 ? '+' : '' }}{{ $tx->points }}
                            </span>
                        </div>
                    @empty
                        <p class="text-muted small mb-0">No loyalty activity yet.</p>
                    @endforelse
                </div>
            </div>

            <div class="card mb-4 border-danger-subtle">
                <div class="card-header fw-semibold text-danger">
                    <i class="bx bx-error-circle"></i> Allergies &amp; Staff Alerts
                </div>
                <div class="card-body">
                    @moduleEdit('clients')
                        <form id="allergiesForm">
                            @csrf
                            <textarea name="allergies" id="allergiesField" class="form-control mb-2" rows="3"
                                placeholder="e.g. Mild allergy to peroxide, avoid ammonia-based dyes...">{{ $customer->allergies }}</textarea>
                            <button type="submit" class="btn btn-outline-danger btn-sm">Save Alert</button>
                            <span class="text-success small ms-2 d-none" id="allergiesSaved">Saved</span>
                        </form>
                    @else
                        <p class="mb-0">{{ $customer->allergies ?: 'No allergy notes on file.' }}</p>
                    @endmoduleEdit
                </div>
            </div>

            <div class="card">
                <div class="card-header fw-semibold">Client Notes</div>
                <div class="card-body">
                    @moduleEdit('clients')
                        <form id="notesForm">
                            @csrf
                            <textarea name="notes" id="notesField" class="form-control mb-2" rows="6"
                                placeholder="Preferences, styling notes...">{{ $customer->notes }}</textarea>
                            <button type="submit" class="btn btn-primary btn-sm">Save Notes</button>
                            <span class="text-success small ms-2 d-none" id="notesSaved">Saved</span>
                        </form>
                    @else
                        <p class="mb-0">{{ $customer->notes ?: 'No notes on file.' }}</p>
                    @endmoduleEdit
                </div>
            </div>
        </div>
    </div>

    @moduleEdit('clients')
        <!-- Edit Client Profile Modal -->
        <div class="modal fade" id="editClientModal" tabindex="-1" aria-labelledby="editClientModalLabel" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="editClientModalLabel">Edit Client Profile</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <form action="{{ route('customers.update', $customer->id) }}" method="POST" id="editClientForm">
                            @csrf
                            @method('PUT')

                            <div class="mb-3">
                                <label for="editClientName" class="form-label">Name</label>
                                <input type="text" name="name" id="editClientName" class="form-control"
                                    value="{{ old('name', $customer->name) }}" required maxlength="255">
                            </div>

                            <div class="mb-3">
                                <label for="editClientPhone" class="form-label">Phone Number</label>
                                <input type="text" name="phone" id="editClientPhone" class="form-control"
                                    value="{{ old('phone', $customer->phone) }}" required maxlength="255">
                            </div>

                            <div class="mb-3">
                                <label for="editClientBranch" class="form-label">Primary Branch</label>
                                @php
                                    $selectedBranch = \App\Models\Customer::normalizeBranch(old('branch', $customer->branch));
                                @endphp
                                <select name="branch" id="editClientBranch" class="form-select">
                                    <option value="" @selected($selectedBranch === null)>Not Set</option>
                                    <option value="old_airport" @selected($selectedBranch === 'old_airport')>Old Airport</option>
                                    <option value="wakrah" @selected($selectedBranch === 'wakrah')>Al Wakrah</option>
                                </select>
                            </div>

                            <div class="d-flex justify-content-end gap-2">
                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                <button type="submit" class="btn btn-primary">Save Changes</button>
                            </div>
                        </form>

                        <hr class="my-4">

                        <div class="p-3 rounded" style="background: rgba(168, 82, 74, 0.12); border: 1px solid rgba(168, 82, 74, 0.35);">
                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                                <div>
                                    <h6 class="fw-bold mb-1" style="color: #e07a72;">
                                        <i class="bx bx-error-alt"></i> Danger Zone
                                    </h6>
                                    <p class="small mb-0" style="color: #c9a39a;">
                                        Permanently delete this client profile. Clients with appointments or sales history cannot be deleted.
                                    </p>
                                </div>
                                <form action="{{ route('customers.destroy', $customer->id) }}" method="POST" class="m-0">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-danger btn-sm"
                                        onclick="return confirm('Are you sure you want to permanently delete this client? This cannot be undone.')">
                                        <i class="bx bx-trash"></i> Delete Client
                                    </button>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <script>
            document.getElementById('notesForm').addEventListener('submit', function(e) {
                e.preventDefault();
                const notes = document.getElementById('notesField').value;

                fetch("{{ route('customers.notes.update', $customer->id) }}", {
                        method: 'PATCH',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': '{{ csrf_token() }}',
                            'Accept': 'application/json'
                        },
                        body: JSON.stringify({ notes })
                    })
                    .then(r => r.json())
                    .then(() => {
                        const badge = document.getElementById('notesSaved');
                        badge.classList.remove('d-none');
                        setTimeout(() => badge.classList.add('d-none'), 2000);
                    });
            });

            document.getElementById('allergiesForm').addEventListener('submit', function(e) {
                e.preventDefault();
                const allergies = document.getElementById('allergiesField').value;

                fetch("{{ route('customers.allergies.update', $customer->id) }}", {
                        method: 'PATCH',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': '{{ csrf_token() }}',
                            'Accept': 'application/json'
                        },
                        body: JSON.stringify({ allergies })
                    })
                    .then(r => r.json())
                    .then(() => {
                        const badge = document.getElementById('allergiesSaved');
                        badge.classList.remove('d-none');
                        setTimeout(() => badge.classList.add('d-none'), 2000);
                    });
            });
        </script>
    @endmoduleEdit

    @if (auth()->user()?->isAdmin())
        @foreach ($clientPackages as $pkg)
            @php
                $poolMax = ($pkg->combo && $pkg->combo->services->count() > 0)
                    ? $pkg->combo->services->count()
                    : max(50, $pkg->effective_quantity_included);
                $defaultExpiryValue = $pkg->expires_at
                    ? $pkg->expires_at->copy()->timezone(config('app.timezone', 'Asia/Qatar'))->format('Y-m-d')
                    : now(config('app.timezone', 'Asia/Qatar'))->addDays($pkg->effective_validity_days)->format('Y-m-d');
            @endphp
            <div class="modal fade" id="managePackageModal-{{ $pkg->id }}" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content">
                        <form method="POST" action="{{ route('customers.packages.update', [$customer->id, $pkg->id]) }}">
                            @csrf
                            @method('PATCH')
                            <div class="modal-header">
                                <h5 class="modal-title">Manage / Extend Package</h5>
                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                            </div>
                            <div class="modal-body">
                                <div class="mb-3 p-2 rounded" style="background: rgba(255,255,255,0.04); border: 1px solid rgba(217,143,131,0.2);">
                                    <div class="fw-bold" style="color: #e79a91;">{{ $pkg->combo_name }}</div>
                                    <div class="small text-muted">
                                        Status: <strong>{{ strtoupper($pkg->status) }}</strong> ·
                                        Redeemed: <strong>{{ $pkg->redeemed_count }} / {{ $pkg->effective_quantity_included }}</strong> ·
                                        Remaining: <strong>{{ $pkg->remaining_count }}</strong>
                                    </div>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label fw-semibold" for="pkgExpiresAt-{{ $pkg->id }}">Expiry Date (end of day, Doha time)</label>
                                    <input type="date"
                                        name="expires_at"
                                        id="pkgExpiresAt-{{ $pkg->id }}"
                                        class="form-control mb-2"
                                        value="{{ $defaultExpiryValue }}"
                                        required>
                                    <div class="d-flex align-items-center gap-2">
                                        <span class="small text-muted">Quick extend:</span>
                                        <button type="button" class="btn btn-xs btn-outline-info py-0 px-2 pkg-quick-extend-btn"
                                            data-target="pkgExpiresAt-{{ $pkg->id }}" data-days="7">+7 days</button>
                                        <button type="button" class="btn btn-xs btn-outline-info py-0 px-2 pkg-quick-extend-btn"
                                            data-target="pkgExpiresAt-{{ $pkg->id }}" data-days="14">+14 days</button>
                                    </div>
                                </div>

                                <div class="mb-1">
                                    <label class="form-label fw-semibold" for="pkgQtyIncluded-{{ $pkg->id }}">Total Included Services</label>
                                    <input type="number"
                                        name="quantity_included"
                                        id="pkgQtyIncluded-{{ $pkg->id }}"
                                        class="form-control"
                                        min="{{ $pkg->redeemed_count }}"
                                        max="{{ $poolMax }}"
                                        step="1"
                                        value="{{ $pkg->effective_quantity_included }}"
                                        required>
                                    <div class="form-text text-muted">
                                        Minimum {{ $pkg->redeemed_count }} (already redeemed) · Maximum {{ $poolMax }} (distinct services in pool).
                                    </div>
                                </div>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                                <button type="submit" class="btn btn-primary btn-sm">Save Override</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        @endforeach

        <script>
            document.querySelectorAll('.pkg-quick-extend-btn').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    const input = document.getElementById(this.dataset.target);
                    if (!input) return;
                    const days = parseInt(this.dataset.days || '7', 10);
                    const today = new Date();
                    today.setHours(0, 0, 0, 0);
                    const current = input.value ? new Date(input.value + 'T00:00:00') : today;
                    const base = current > today ? current : today;
                    base.setDate(base.getDate() + days);
                    const yyyy = base.getFullYear();
                    const mm = String(base.getMonth() + 1).padStart(2, '0');
                    const dd = String(base.getDate()).padStart(2, '0');
                    input.value = `${yyyy}-${mm}-${dd}`;
                });
            });
        </script>
    @endif

    @include('customers._whatsapp_drawer')

    <script>
        (function () {
            const dndToggleUrl = @json($dndToggleUrl);
            const state = {
                isDnd: @json($customerIsDnd),
                reason: @json($customer->dnd_reason ?? ''),
            };

            const headerBadge = document.getElementById('clientDndHeaderBadge');
            const headerReason = document.getElementById('clientDndHeaderReason');
            const snoozeBadge = document.getElementById('clientSnoozeHeaderBadge');
            const toggleBtn = document.getElementById('clientDndToggleBtn');
            const confirmBar = document.getElementById('clientDndConfirmBar');
            const confirmText = document.getElementById('clientDndConfirmText');
            const confirmReason = document.getElementById('clientDndConfirmReason');
            const confirmCancel = document.getElementById('clientDndConfirmCancel');
            const confirmSubmit = document.getElementById('clientDndConfirmSubmit');
            const historyList = document.getElementById('outreachHistoryList');
            const historyCount = document.getElementById('outreachHistoryCount');

            function getCsrfToken() {
                if (window.LaleenCsrf && typeof window.LaleenCsrf.getToken === 'function') {
                    return window.LaleenCsrf.getToken();
                }
                return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '{{ csrf_token() }}';
            }

            function escapeHtml(value) {
                return String(value ?? '')
                    .replace(/&/g, '&amp;')
                    .replace(/</g, '&lt;')
                    .replace(/>/g, '&gt;')
                    .replace(/"/g, '&quot;')
                    .replace(/'/g, '&#39;');
            }

            function syncDndState(customerState) {
                if (!customerState) return;
                if (typeof customerState.is_dnd === 'boolean') {
                    state.isDnd = customerState.is_dnd;
                    state.reason = customerState.dnd_reason || '';

                    if (headerBadge) headerBadge.classList.toggle('d-none', !state.isDnd);
                    if (headerReason) headerReason.textContent = state.reason ? ' · ' + state.reason : '';

                    if (toggleBtn) {
                        toggleBtn.dataset.isDnd = state.isDnd ? '1' : '0';
                        toggleBtn.textContent = state.isDnd ? 'Clear DND' : 'Mark DND';
                        toggleBtn.classList.toggle('is-active', state.isDnd);
                    }
                    if (confirmText) {
                        confirmText.textContent = state.isDnd
                            ? 'Clear Do Not Disturb and restore promotional outreach eligibility?'
                            : 'Mark client Do Not Disturb? Permanently excludes them from promotional outreach.';
                    }
                    if (confirmReason) {
                        confirmReason.classList.toggle('d-none', state.isDnd);
                        confirmReason.value = '';
                    }
                    if (confirmSubmit) {
                        confirmSubmit.textContent = state.isDnd ? 'Confirm Clear DND' : 'Confirm Mark DND';
                    }
                    if (confirmBar) {
                        confirmBar.classList.add('d-none');
                    }

                    document.querySelectorAll('.wa-trigger').forEach((btn) => {
                        btn.dataset.isDnd = state.isDnd ? '1' : '0';
                        btn.dataset.dndReason = state.reason;
                    });

                    window.dispatchEvent(new CustomEvent('laleen:customer-dnd-changed', {
                        detail: { isDnd: state.isDnd, reason: state.reason }
                    }));
                }

                if (snoozeBadge && customerState.active_snooze_label) {
                    snoozeBadge.textContent = 'Snoozed until ' + customerState.active_snooze_label;
                    snoozeBadge.classList.remove('d-none');
                }
            }

            function prependLog(log) {
                if (!log || !historyList) return;
                const emptyEl = document.getElementById('outreachHistoryEmpty');
                if (emptyEl) emptyEl.remove();

                const row = document.createElement('div');
                row.className = 'outreach-history-row';
                const snoozePart = log.snooze_until_label
                    ? `<span class="outreach-history-meta">· until ${escapeHtml(log.snooze_until_label)}</span>`
                    : '';
                const notesPart = log.notes
                    ? `<span class="outreach-history-meta">· ${escapeHtml(log.notes)}</span>`
                    : '';

                row.innerHTML = `
                    <div class="d-flex align-items-baseline flex-wrap gap-2 min-w-0">
                        <span class="outreach-outcome outreach-outcome-${escapeHtml(log.outcome)}">${escapeHtml(log.outcome_label)}</span>
                        <span style="color: #f8efe6;">${escapeHtml(log.pipeline_label)}</span>
                        <span class="outreach-history-meta">· ${escapeHtml(log.channel_label)}</span>
                        ${snoozePart}
                        ${notesPart}
                    </div>
                    <div class="outreach-history-meta text-nowrap">
                        ${escapeHtml(log.agent_name || 'System')} · ${escapeHtml(log.created_at_label || '')}
                    </div>
                `;
                historyList.prepend(row);

                if (historyCount) {
                    const rows = historyList.querySelectorAll('.outreach-history-row').length;
                    historyCount.textContent = rows + ' logged';
                }
            }

            window.LaleenOutreachUi = {
                getDndState: () => ({ ...state }),
                syncDndState,
                prependLog,
            };

            if (toggleBtn && confirmBar) {
                toggleBtn.addEventListener('click', function () {
                    confirmBar.classList.toggle('d-none');
                    if (!confirmBar.classList.contains('d-none') && !state.isDnd && confirmReason) {
                        confirmReason.focus();
                    }
                });
            }

            if (confirmCancel && confirmBar) {
                confirmCancel.addEventListener('click', function () {
                    confirmBar.classList.add('d-none');
                });
            }

            if (confirmSubmit) {
                confirmSubmit.addEventListener('click', async function () {
                    const targetDnd = !state.isDnd;
                    const reason = targetDnd && confirmReason ? confirmReason.value.trim() : '';
                    confirmSubmit.disabled = true;
                    try {
                        const resp = await fetch(dndToggleUrl, {
                            method: 'PATCH',
                            headers: {
                                'Content-Type': 'application/json',
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': getCsrfToken(),
                            },
                            body: JSON.stringify({
                                dnd: targetDnd,
                                reason: reason || null,
                                pipeline: 'manual_360',
                            }),
                        });
                        const data = await resp.json().catch(() => ({}));
                        if (resp.ok && data.success) {
                            if (data.log) prependLog(data.log);
                            if (data.customer_state) syncDndState(data.customer_state);
                        }
                    } finally {
                        confirmSubmit.disabled = false;
                    }
                });
            }
        })();
    </script>
@endsection
