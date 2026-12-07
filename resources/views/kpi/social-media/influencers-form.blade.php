@extends('layouts.app')
@section('title', ($isEdit ? 'Edit Collaboration Brief' : 'New Influencer Collaboration') . ' · Social Media Management')

@section('content')
@php
    $backUrl = $isEdit
        ? route('kpi.social-media.influencers.show', $collab)
        : route('kpi.social-media.influencers', $baseQuery);

    $val = static function (string $key, mixed $default = null) use ($collab) {
        return old($key, $collab ? $collab->{$key} : $default);
    };

    $visitDateVal = old('visit_date', $collab?->visit_date?->format('Y-m-d') ?? '');
    $expectedLiveVal = old('expected_live_date', $collab?->expected_live_date?->format('Y-m-d') ?? '');
    $defaultBranch = request()->query('branch', 'old_airport');
    if (!array_key_exists($defaultBranch, $branches)) {
        $defaultBranch = 'old_airport';
    }
    $selectedVideoType = (string) $val('video_type', '');

    // Active users holding the Social Media Agent (`social_media_agent`) role
    $agentsList = ($socialMediaAgents ?? $agents ?? collect())->values();
    $agentIds = $agentsList->pluck('id')->map(fn ($id) => (int) $id)->all();
    $rawAgentId = old('specialist_id', $collab?->specialist_id);
    $selectedAgentId = (is_numeric($rawAgentId) && in_array((int) $rawAgentId, $agentIds, true))
        ? (int) $rawAgentId
        : null;

    if ($selectedAgentId === null && $agentsList->isNotEmpty()) {
        if ($agentsList->count() === 1) {
            $selectedAgentId = (int) $agentsList->first()->id;
        } elseif (in_array((int) auth()->id(), $agentIds, true)) {
            $selectedAgentId = (int) auth()->id();
        } else {
            $selectedAgentId = (int) $agentsList->first()->id;
        }
    }

    // Build initial state for the 3 searchable CRM service slots
    $servicesById = collect($crmServices)->keyBy('id');
    $servicesByLowerName = collect($crmServices)->keyBy(fn ($s) => mb_strtolower(trim((string) $s['name'])));
    $initialSlots = [];
    foreach ([1, 2, 3] as $slotNum) {
        $oldId = old("service_{$slotNum}_id", $collab ? $collab->{"service_{$slotNum}_id"} : null);
        $matched = is_numeric($oldId) ? $servicesById->get((int) $oldId) : null;

        // Backward-compatibility fallback for legacy records saved before service_*_id columns existed
        if (!$matched && $collab && empty($oldId) && filled($collab->{"service_{$slotNum}"})) {
            $matched = $servicesByLowerName->get(mb_strtolower(trim((string) $collab->{"service_{$slotNum}"})));
        }

        $initialSlots[] = [
            'slot' => $slotNum,
            'id' => $matched ? (int) $matched['id'] : null,
            'name' => $matched ? (string) $matched['name'] : '',
            'category' => $matched ? (string) $matched['category'] : '',
            'price' => $matched ? (float) $matched['price'] : 0.0,
            'query' => $matched ? (string) $matched['name'] : '',
            'open' => false,
        ];
    }
@endphp

<div
    class="sm-canvas sm-canvas-narrow"
    x-data="{
        videoType: @js($selectedVideoType),
        services: @js($crmServices),
        slots: @js($initialSlots),
        filteredServices(idx) {
            const raw = (this.slots[idx].query || '').trim().toLowerCase();
            if (!raw || (this.slots[idx].id && raw === this.slots[idx].name.toLowerCase())) {
                return this.services;
            }
            return this.services.filter(s =>
                s.name.toLowerCase().includes(raw) ||
                (s.category && s.category.toLowerCase().includes(raw))
            );
        },
        selectService(idx, svc) {
            this.slots[idx].id = svc.id;
            this.slots[idx].name = svc.name;
            this.slots[idx].category = svc.category || '';
            this.slots[idx].price = Number(svc.price) || 0;
            this.slots[idx].query = svc.name;
            this.slots[idx].open = false;
        },
        clearSlot(idx) {
            this.slots[idx].id = null;
            this.slots[idx].name = '';
            this.slots[idx].category = '';
            this.slots[idx].price = 0;
            this.slots[idx].query = '';
            this.slots[idx].open = false;
        },
        onInput(idx) {
            if (this.slots[idx].id && this.slots[idx].query !== this.slots[idx].name) {
                this.slots[idx].id = null;
                this.slots[idx].name = '';
                this.slots[idx].category = '';
                this.slots[idx].price = 0;
            }
            this.slots[idx].open = true;
        },
        closeSlot(idx) {
            this.slots[idx].open = false;
            if (this.slots[idx].id) {
                this.slots[idx].query = this.slots[idx].name;
            } else {
                this.slots[idx].query = '';
            }
        },
        get selectedSlots() {
            return this.slots.filter(s => s.id !== null);
        },
        get totalQar() {
            return this.selectedSlots.reduce((sum, s) => sum + (Number(s.price) || 0), 0);
        },
        formatQar(val) {
            return Number(val || 0).toLocaleString('en-US', {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2
            });
        },
        formatCompactQar(val) {
            const n = Number(val || 0);
            return Number.isInteger(n)
                ? n.toLocaleString('en-US')
                : n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }
    }"
>
    <header class="sm-header">
        <div>
            <a href="{{ $backUrl }}" class="sm-back-link">
                <i class="bx bx-left-arrow-alt"></i> {{ $isEdit ? 'Collaboration Brief' : 'Influencer Collaborations' }}
            </a>
            <h1 class="sm-display-title">{{ $isEdit ? 'Edit Collaboration Brief' : 'Influencer Collaboration Form' }}</h1>
            <p class="sm-subtitle">
                Laleen Beauty Salon &middot; Complete the collaboration details below for Admin approval and branch scheduling.
            </p>
        </div>
    </header>

    @if ($errors->any())
        <div class="sm-alert-error">{{ $errors->first() }}</div>
    @endif

    @if ($isEdit && $collab->approval_status === \App\Models\SocialMediaInfluencerCollab::APPROVAL_CHANGES && $collab->approval_notes)
        <div class="sm-alert-error">
            <strong>Changes requested by Admin:</strong> {{ $collab->approval_notes }}
        </div>
    @endif

    <form
        method="POST"
        action="{{ $isEdit ? route('kpi.social-media.influencers.update', $collab) : route('kpi.social-media.influencers.store') }}"
        class="inf-surface"
    >
        @csrf
        @if ($isEdit)
            @method('PATCH')
            <input type="hidden" name="_form_edit" value="1">
        @else
            <input type="hidden" name="month_key" value="{{ $selectedMonth }}">
        @endif
        <input type="hidden" name="_redirect" value="show">

        {{-- Coordinator Assignment (Strictly Active Social Media Agent Role) --}}
        <section class="inf-section">
            <div class="row g-3 align-items-end">
                <div class="col-md-6">
                    <label class="sm-field-lbl" for="f_coordinator">Coordinator Name</label>
                    @if ($agentsList->count() === 1)
                        @php $soleAgent = $agentsList->first(); @endphp
                        <input type="hidden" name="specialist_id" value="{{ $soleAgent->id }}">
                        <div id="f_coordinator" class="inf-readonly-field" aria-readonly="true">
                            <span>{{ $soleAgent->name }}</span>
                            <span class="inf-role-tag">Social Media Agent</span>
                        </div>
                    @elseif ($agentsList->count() > 1)
                        <select id="f_coordinator" name="specialist_id" class="form-select sm-control">
                            @foreach ($agentsList as $agentUser)
                                <option value="{{ $agentUser->id }}" {{ $selectedAgentId === (int) $agentUser->id ? 'selected' : '' }}>
                                    {{ $agentUser->name }}
                                </option>
                            @endforeach
                        </select>
                    @else
                        <div id="f_coordinator" class="inf-readonly-field is-empty" aria-readonly="true">
                            <span>No Social Media Agent assigned</span>
                        </div>
                    @endif
                </div>
            </div>
        </section>

        {{-- 1. Influencer Profile --}}
        <section class="inf-section">
            <div class="inf-section-head">
                <span class="inf-section-num">1</span>
                <h2 class="inf-section-title">Influencer Profile</h2>
            </div>

            <div class="row g-3">
                <div class="col-md-6">
                    <label class="sm-field-lbl" for="f_name">Influencer Name *</label>
                    <input id="f_name" type="text" name="influencer_name" value="{{ $val('influencer_name') }}" placeholder="e.g. Noor Al-Ali" class="form-control sm-control" required>
                </div>
                <div class="col-md-6">
                    <label class="sm-field-lbl" for="f_handle">Primary Social Media Handle(s) *</label>
                    <input id="f_handle" type="text" name="handle" value="{{ $val('handle') }}" placeholder="e.g. @noorbeauty.qa" class="form-control sm-control" required>
                </div>
                <div class="col-md-6">
                    <label class="sm-field-lbl" for="f_platform">Platform *</label>
                    <select id="f_platform" name="platform" class="form-select sm-control" required>
                        @foreach ($influencerPlatforms as $pKey => $pLabel)
                            <option value="{{ $pKey }}" {{ $val('platform', 'instagram') === $pKey ? 'selected' : '' }}>{{ $pLabel }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="sm-field-lbl" for="f_engagement">Follower Count / Average Engagement</label>
                    <input id="f_engagement" type="text" name="follower_engagement" value="{{ $val('follower_engagement') }}" placeholder="e.g. 45K · 4.2% ER" class="form-control sm-control">
                </div>
            </div>
        </section>

        {{-- 2. Creator Screening & Shoot Details --}}
        <section class="inf-section">
            <div class="inf-section-head">
                <span class="inf-section-num">2</span>
                <h2 class="inf-section-title">Creator Screening &amp; Shoot Details</h2>
            </div>

            <div class="row g-3">
                <div class="col-md-6">
                    <label class="sm-field-lbl" for="f_brand_aesthetic_fit">On-Camera Presence &amp; Brand Fit</label>
                    <select id="f_brand_aesthetic_fit" name="brand_aesthetic_fit" class="form-select sm-control">
                        <option value="">Select brand fit...</option>
                        @foreach (($brandAestheticFitOptions ?? \App\Models\SocialMediaInfluencerCollab::BRAND_AESTHETIC_FIT_OPTIONS) as $fitKey => $fitLabel)
                            <option value="{{ $fitKey }}" {{ $val('brand_aesthetic_fit') === $fitKey ? 'selected' : '' }}>{{ $fitLabel }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="sm-field-lbl" for="f_hair_length">Hair Length (For Hair Services)</label>
                    <select id="f_hair_length" name="hair_length" class="form-select sm-control">
                        <option value="">Select hair length...</option>
                        @foreach (($hairLengthOptions ?? \App\Models\SocialMediaInfluencerCollab::HAIR_LENGTH_OPTIONS) as $hlKey => $hlLabel)
                            <option value="{{ $hlKey }}" {{ $val('hair_length') === $hlKey ? 'selected' : '' }}>{{ $hlLabel }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="sm-field-lbl" for="f_spoken_language">Spoken Communication &amp; Language</label>
                    <select id="f_spoken_language" name="spoken_language" class="form-select sm-control">
                        <option value="">Select language...</option>
                        @foreach (($spokenLanguageOptions ?? \App\Models\SocialMediaInfluencerCollab::SPOKEN_LANGUAGE_OPTIONS) as $langKey => $langLabel)
                            <option value="{{ $langKey }}" {{ $val('spoken_language') === $langKey ? 'selected' : '' }}>{{ $langLabel }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-6">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <label class="sm-field-lbl mb-0" for="f_shoot_dress_code">Shoot Dress Code</label>
                        <label class="sm-check-lbl mb-0" for="f_dress_code_confirmed" style="font-size: 0.76rem; color: #e5b8a8;">
                            <input type="hidden" name="dress_code_confirmed" value="0">
                            <input
                                id="f_dress_code_confirmed"
                                type="checkbox"
                                name="dress_code_confirmed"
                                value="1"
                                {{ (bool) $val('dress_code_confirmed', false) ? 'checked' : '' }}
                            >
                            <span>Confirmed</span>
                        </label>
                    </div>
                    <input
                        id="f_shoot_dress_code"
                        type="text"
                        name="shoot_dress_code"
                        value="{{ $val('shoot_dress_code') }}"
                        placeholder="e.g., Solid neutral tones (white, beige, black, blush) — no busy prints"
                        class="form-control sm-control"
                    >
                </div>
            </div>
        </section>

        {{-- 3. Scheduling & Location --}}
        <section class="inf-section">
            <div class="inf-section-head">
                <span class="inf-section-num">3</span>
                <h2 class="inf-section-title">Scheduling &amp; Location</h2>
            </div>

            <div class="row g-3">
                <div class="col-md-6">
                    <label class="sm-field-lbl" for="f_branch">Salon Branch *</label>
                    <select id="f_branch" name="branch" class="form-select sm-control" required>
                        @foreach ($branches as $bKey => $bLabel)
                            <option value="{{ $bKey }}" {{ $val('branch', $defaultBranch) === $bKey ? 'selected' : '' }}>{{ $bLabel }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="sm-field-lbl" for="f_visit_date">Visit Date *</label>
                    <input id="f_visit_date" type="date" name="visit_date" value="{{ $visitDateVal }}" class="form-control sm-control" required>
                </div>
                <div class="col-md-6">
                    <label class="sm-field-lbl" for="f_arrival">Arrival Time</label>
                    <input id="f_arrival" type="text" name="arrival_time" value="{{ $val('arrival_time') }}" placeholder="e.g. 13:00 or 2:00 PM" class="form-control sm-control">
                </div>
                <div class="col-md-6">
                    <label class="sm-field-lbl" for="f_duration">Estimated Duration</label>
                    <input id="f_duration" type="text" name="estimated_duration" value="{{ $val('estimated_duration') }}" placeholder="e.g. 4 to 5 hours" class="form-control sm-control">
                </div>
            </div>
        </section>

        {{-- 4. The Exchange (Collaboration Terms) — Searchable CRM Services + Auto-Total QAR --}}
        <section class="inf-section">
            <div class="inf-section-head">
                <span class="inf-section-num">4</span>
                <h2 class="inf-section-title">The Exchange (Collaboration Terms)</h2>
            </div>

            <div class="row g-3">
                @foreach ([0, 1, 2] as $slotIdx)
                    @php $slotNum = $slotIdx + 1; @endphp
                    <div class="col-md-4">
                        <label class="sm-field-lbl" for="f_svc_{{ $slotNum }}">Service {{ $slotNum }}</label>
                        <div
                            class="inf-svc-combo"
                            @click.outside="closeSlot({{ $slotIdx }})"
                            @keydown.escape.stop="closeSlot({{ $slotIdx }})"
                        >
                            <input
                                type="hidden"
                                name="service_{{ $slotNum }}_id"
                                :value="slots[{{ $slotIdx }}].id ?? ''"
                            >
                            <div class="inf-svc-input-wrap">
                                <input
                                    id="f_svc_{{ $slotNum }}"
                                    type="text"
                                    autocomplete="off"
                                    x-model="slots[{{ $slotIdx }}].query"
                                    @focus="slots[{{ $slotIdx }}].open = true"
                                    @input="onInput({{ $slotIdx }})"
                                    placeholder="Search CRM services..."
                                    class="form-control sm-control inf-svc-input"
                                    :class="{ 'has-selection': slots[{{ $slotIdx }}].id !== null }"
                                    role="combobox"
                                    :aria-expanded="slots[{{ $slotIdx }}].open"
                                    aria-autocomplete="list"
                                >
                                <button
                                    type="button"
                                    class="inf-svc-clear"
                                    x-show="slots[{{ $slotIdx }}].id !== null || slots[{{ $slotIdx }}].query.length > 0"
                                    x-cloak
                                    @click.stop="clearSlot({{ $slotIdx }})"
                                    aria-label="Clear Service {{ $slotNum }}"
                                    title="Clear selection"
                                >&times;</button>
                            </div>

                            <div class="inf-svc-selected-meta" x-show="slots[{{ $slotIdx }}].id !== null" x-cloak>
                                <span x-text="slots[{{ $slotIdx }}].category || 'CRM Service'"></span>
                                <span class="sm-num" style="color: #e5b8a8;" x-text="formatCompactQar(slots[{{ $slotIdx }}].price) + ' QAR'"></span>
                            </div>

                            <div
                                class="inf-svc-dropdown"
                                x-show="slots[{{ $slotIdx }}].open"
                                x-cloak
                                x-transition.opacity.duration.120ms
                                role="listbox"
                            >
                                <template x-for="svc in filteredServices({{ $slotIdx }})" :key="svc.id">
                                    <button
                                        type="button"
                                        class="inf-svc-option"
                                        :class="{ 'is-selected': slots[{{ $slotIdx }}].id === svc.id }"
                                        @mousedown.prevent="selectService({{ $slotIdx }}, svc)"
                                    >
                                        <span class="inf-svc-opt-main">
                                            <span class="inf-svc-opt-name" x-text="svc.name"></span>
                                            <span class="inf-svc-opt-cat" x-show="svc.category" x-text="svc.category"></span>
                                        </span>
                                        <span class="inf-svc-opt-price sm-num" x-text="formatCompactQar(svc.price) + ' QAR'"></span>
                                    </button>
                                </template>
                                <div class="inf-svc-empty" x-show="filteredServices({{ $slotIdx }}).length === 0">
                                    No matching CRM services found.
                                </div>
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>

            {{-- Auto-Calculated Read-Only Total Estimated Value --}}
            <div class="inf-total-bar" aria-live="polite">
                <div>
                    <div class="sm-field-lbl mb-1">Total Estimated Value of Services (QAR)</div>
                    <div class="inf-total-breakdown">
                        <template x-if="selectedSlots.length > 0">
                            <span x-text="selectedSlots.map(s => `${s.name} (${formatCompactQar(s.price)} QAR)`).join(' + ')"></span>
                        </template>
                        <template x-if="selectedSlots.length === 0">
                            <span>Select services above to calculate total automatically</span>
                        </template>
                    </div>
                </div>
                <div class="inf-total-figure sm-num" x-text="'QAR ' + formatQar(totalQar)">QAR 0.00</div>
            </div>
        </section>

        {{-- 5. Content Strategy & Deliverables --}}
        <section class="inf-section">
            <div class="inf-section-head">
                <span class="inf-section-num">5</span>
                <h2 class="inf-section-title">Content Strategy &amp; Deliverables</h2>
            </div>

            <div class="row g-3">
                <div class="col-md-6">
                    <label class="sm-field-lbl" for="f_focus">Primary Focus (Services Showcase)</label>
                    <input id="f_focus" type="text" name="primary_focus" value="{{ $val('primary_focus') }}" placeholder="e.g. Keratin transformation & glossy finish" class="form-control sm-control">
                </div>
                <div class="col-md-6">
                    <label class="sm-field-lbl" for="f_video_type">Video Type</label>
                    <select id="f_video_type" name="video_type" x-model="videoType" class="form-select sm-control">
                        <option value="">Select video format...</option>
                        @foreach ($videoTypes as $vt)
                            <option value="{{ $vt }}">{{ $vt }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-12" x-show="videoType === 'Other'" x-cloak>
                    <label class="sm-field-lbl" for="f_video_detail">Custom Video Type Detail</label>
                    <input id="f_video_detail" type="text" name="video_type_detail" value="{{ $val('video_type_detail') }}" placeholder="Describe custom video style..." class="form-control sm-control">
                </div>
                <div class="col-md-4">
                    <label class="sm-field-lbl" for="f_reels_qty">Reels / TikToks (Quantity)</label>
                    <input id="f_reels_qty" type="text" name="reels_tiktoks_qty" value="{{ $val('reels_tiktoks_qty') }}" placeholder="e.g. 1 Reel + 1 TikTok" class="form-control sm-control">
                </div>
                <div class="col-md-4">
                    <label class="sm-field-lbl" for="f_stories_qty">Stories (Quantity)</label>
                    <input id="f_stories_qty" type="text" name="stories_qty" value="{{ $val('stories_qty') }}" placeholder="e.g. 5–7 frames" class="form-control sm-control">
                </div>
                <div class="col-md-4">
                    <label class="sm-field-lbl" for="f_static_qty">Static Posts / Carousel (Quantity)</label>
                    <input id="f_static_qty" type="text" name="static_posts_qty" value="{{ $val('static_posts_qty') }}" placeholder="e.g. 1 Carousel or 0" class="form-control sm-control">
                </div>
            </div>
        </section>

        {{-- 6. Production & Quality Details --}}
        <section class="inf-section">
            <div class="inf-section-head">
                <span class="inf-section-num">6</span>
                <h2 class="inf-section-title">Production &amp; Quality Details</h2>
            </div>

            <div class="row g-3">
                <div class="col-md-6">
                    <label class="sm-field-lbl" for="f_filming">Filming By</label>
                    <select id="f_filming" name="filming_by" class="form-select sm-control">
                        <option value="">Select filming setup...</option>
                        @foreach ($filmingOptions as $opt)
                            <option value="{{ $opt }}" {{ $val('filming_by') === $opt ? 'selected' : '' }}>{{ $opt }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="sm-field-lbl" for="f_equipment">Equipment Expectations</label>
                    <input id="f_equipment" type="text" name="equipment_expectations" list="equipmentOptionsList" value="{{ $val('equipment_expectations') }}" placeholder="Select or type equipment" class="form-control sm-control">
                    <datalist id="equipmentOptionsList">
                        @foreach ($equipmentOptions as $eq)
                            <option value="{{ $eq }}"></option>
                        @endforeach
                    </datalist>
                </div>
                <div class="col-12">
                    <label class="sm-field-lbl" for="f_lighting">Specific Lighting / Needs</label>
                    <input id="f_lighting" type="text" name="lighting_needs" value="{{ $val('lighting_needs') }}" placeholder="e.g. Ring light near styling station, quiet chair corner" class="form-control sm-control">
                </div>
            </div>
        </section>

        {{-- 7. Expected Results & Timeline --}}
        <section class="inf-section">
            <div class="inf-section-head">
                <span class="inf-section-num">7</span>
                <h2 class="inf-section-title">Expected Results &amp; Timeline</h2>
            </div>

            <div class="row g-3">
                <div class="col-md-4">
                    <label class="sm-field-lbl" for="f_live_date">Expected Content Live Date</label>
                    <input id="f_live_date" type="date" name="expected_live_date" value="{{ $expectedLiveVal }}" class="form-control sm-control">
                </div>
                <div class="col-md-4">
                    <label class="sm-field-lbl" for="f_tags">Required Tags / Mentions</label>
                    <input id="f_tags" type="text" name="required_tags_mentions" value="{{ $val('required_tags_mentions', '@laleenbeautysalon') }}" placeholder="@laleenbeautysalon" class="form-control sm-control">
                </div>
                <div class="col-md-4">
                    <label class="sm-field-lbl" for="f_raw">Receive Raw Footage</label>
                    <select id="f_raw" name="receive_raw_footage" class="form-select sm-control">
                        @foreach ($rawFootageOptions as $rf)
                            <option value="{{ $rf }}" {{ $val('receive_raw_footage', 'Yes') === $rf ? 'selected' : '' }}>{{ $rf }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="sm-field-lbl" for="f_kpi">Expected Results / Goal</label>
                    <input id="f_kpi" type="text" name="expected_results_kpi" list="expectedResultsList" value="{{ $val('expected_results_kpi') }}" placeholder="Select or type primary goal" class="form-control sm-control">
                    <datalist id="expectedResultsList">
                        @foreach ($expectedResultsOptions as $er)
                            <option value="{{ $er }}"></option>
                        @endforeach
                    </datalist>
                </div>
                <div class="col-md-6">
                    <label class="sm-field-lbl" for="f_code">Direct Bookings Promo Code / Tracked Link</label>
                    <input id="f_code" type="text" name="tracked_link_or_code" value="{{ $val('tracked_link_or_code') }}" placeholder="e.g. NOOR15 or WhatsApp tracked link" class="form-control sm-control">
                </div>
                <div class="col-12">
                    <label class="sm-field-lbl" for="f_notes">Additional Notes</label>
                    <textarea id="f_notes" name="notes" rows="3" placeholder="Special agreements, salon prep reminders, or follow-up details..." class="form-control sm-control">{{ $val('notes') }}</textarea>
                </div>
            </div>
        </section>

        <div class="inf-form-foot">
            <a href="{{ $backUrl }}" class="sm-btn-ghost">Cancel</a>
            <button type="submit" class="sm-btn-primary">
                @if ($isEdit && $collab->approval_status === \App\Models\SocialMediaInfluencerCollab::APPROVAL_CHANGES && !$isAdmin)
                    Resubmit for Approval
                @elseif ($isEdit)
                    Save Changes
                @else
                    Submit for Approval
                @endif
            </button>
        </div>
    </form>
</div>

@include('kpi.social-media.partials._styles')
@endsection
