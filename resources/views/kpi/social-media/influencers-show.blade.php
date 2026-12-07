@extends('layouts.app')
@section('title', $collab->influencer_name . ' — Influencer Brief')

@section('content')
@php
    $isApproved = $collab->approval_status === \App\Models\SocialMediaInfluencerCollab::APPROVAL_APPROVED;
    $isPending = $collab->approval_status === \App\Models\SocialMediaInfluencerCollab::APPROVAL_PENDING;
    $isChanges = $collab->approval_status === \App\Models\SocialMediaInfluencerCollab::APPROVAL_CHANGES;
    $isDeclined = $collab->approval_status === \App\Models\SocialMediaInfluencerCollab::APPROVAL_DECLINED;
    $isQualified = (bool) $collab->is_qualified;
    $isPast72h = $isApproved && $collab->isPastPostingDeadline($nowQatar);

    $statusBadgeClass = match (true) {
        $isQualified || $isApproved => 'is-emerald',
        $isChanges => 'is-amber',
        $isDeclined => 'is-rose',
        default => 'is-amber',
    };
    $statusBadgeText = $isQualified
        ? 'Completed'
        : $collab->approvalStatusLabel();

    $requestDateFormatted = $collab->request_date
        ? $collab->request_date->format('d M Y')
        : ($collab->created_at ? $collab->created_at->copy()->timezone('Asia/Qatar')->format('d M Y') : null);

    $deliverablesDoneCount = ($collab->posted_within_72h_with_link ? 1 : 0) + ($collab->clean_video_saved_to_drive ? 1 : 0);
    $deliverablesComplete = $deliverablesDoneCount === 2;
    $hasDeliverableValidationErrors = $errors->has('live_post_url') || $errors->has('drive_folder_url');

    // Progress track states
    $step1State = $isApproved ? 'is-done' : ($isDeclined ? 'is-declined' : 'is-active');
    $step2State = !$isApproved ? 'is-idle' : ($deliverablesComplete ? 'is-done' : 'is-active');
    $step3State = $isQualified ? 'is-done' : 'is-idle';

    // Condensed Brief Card — only render populated optional fields (zero "—" clutter)
    $visitItems = array_values(array_filter([
        ['label' => 'Branch', 'value' => $collab->branchLabel(), 'num' => false],
        $collab->visit_date ? ['label' => 'Visit Date', 'value' => $collab->visit_date->format('D, d M Y'), 'num' => true] : null,
        filled($collab->arrival_time) ? ['label' => 'Arrival Time', 'value' => $collab->arrival_time, 'num' => true] : null,
        filled($collab->estimated_duration) ? ['label' => 'Estimated Duration', 'value' => $collab->estimated_duration, 'num' => false] : null,
        filled($collab->coordinator_name) ? ['label' => 'Coordinator', 'value' => $collab->coordinator_name, 'num' => false] : null,
        $requestDateFormatted ? ['label' => 'Request Date', 'value' => $requestDateFormatted, 'num' => true] : null,
    ]));

    $serviceChips = [];
    foreach ([1 => 'service1', 2 => 'service2', 3 => 'service3'] as $idx => $rel) {
        $svcName = $collab->{"service_{$idx}"};
        if (filled($svcName)) {
            $linked = $collab->{$rel};
            $serviceChips[] = [
                'name' => trim((string) $svcName),
                'price' => ($linked && $linked->price !== null) ? (float) $linked->price : null,
            ];
        }
    }
    $hasServicesBlock = count($serviceChips) > 0 || $collab->estimated_services_value_qar !== null;

    $videoDisplay = null;
    if (filled($collab->video_type)) {
        $videoDisplay = $collab->video_type . (filled($collab->video_type_detail) ? ' · ' . $collab->video_type_detail : '');
    } elseif (filled($collab->video_type_detail)) {
        $videoDisplay = $collab->video_type_detail;
    }

    $qtyParts = [];
    if (filled($collab->reels_tiktoks_qty)) {
        $qtyParts[] = 'Reels/TikToks: ' . $collab->reels_tiktoks_qty;
    }
    if (filled($collab->stories_qty)) {
        $qtyParts[] = 'Stories: ' . $collab->stories_qty;
    }
    if (filled($collab->static_posts_qty)) {
        $qtyParts[] = 'Static: ' . $collab->static_posts_qty;
    }

    $profileItems = array_values(array_filter([
        filled($collab->follower_engagement) ? ['label' => 'Followers / Engagement', 'value' => $collab->follower_engagement, 'num' => true, 'accent' => false] : null,
        filled($collab->primary_focus) ? ['label' => 'Primary Focus', 'value' => $collab->primary_focus, 'num' => false, 'accent' => false] : null,
        $videoDisplay ? ['label' => 'Video Type', 'value' => $videoDisplay, 'num' => false, 'accent' => false] : null,
        $qtyParts !== [] ? ['label' => 'Deliverables Qty', 'value' => implode(' · ', $qtyParts), 'num' => true, 'accent' => false] : null,
        filled($collab->required_tags_mentions) ? ['label' => 'Required Tags / Mentions', 'value' => $collab->required_tags_mentions, 'num' => false, 'accent' => false] : null,
        filled($collab->tracked_link_or_code) ? ['label' => 'Promo Code / Tracked Link', 'value' => $collab->tracked_link_or_code, 'num' => false, 'accent' => true] : null,
        $collab->expected_live_date ? ['label' => 'Expected Live Date', 'value' => $collab->expected_live_date->format('D, d M Y'), 'num' => true, 'accent' => false] : null,
        filled($collab->expected_results_kpi) ? ['label' => 'Expected Goal', 'value' => $collab->expected_results_kpi, 'num' => false, 'accent' => false] : null,
    ]));

    $productionItems = array_values(array_filter([
        filled($collab->filming_by) ? ['label' => 'Filming By', 'value' => $collab->filming_by, 'full' => false] : null,
        filled($collab->equipment_expectations) ? ['label' => 'Equipment', 'value' => $collab->equipment_expectations, 'full' => false] : null,
        filled($collab->receive_raw_footage) ? ['label' => 'Raw Footage', 'value' => $collab->receive_raw_footage, 'full' => false] : null,
        filled($collab->lighting_needs) ? ['label' => 'Lighting / Setup Needs', 'value' => $collab->lighting_needs, 'full' => true] : null,
        filled($collab->notes) ? ['label' => 'Additional Notes', 'value' => $collab->notes, 'full' => true, 'preline' => true] : null,
    ]));

    $hasScreeningBlock = $collab->hasScreeningDetails();
    $brandFitLabel = $collab->brandAestheticFitLabel();
    $hairLengthLabel = $collab->hairLengthLabel();
    $spokenLanguageLabel = $collab->spokenLanguageLabel();

    $branchBriefPayload = $collab->branchBriefText();
@endphp

<div
    class="sm-canvas sm-canvas-narrow"
    x-data="{
        copied: false,
        menuOpen: false,
        activePanel: '{{ ($isAdmin && $errors->has('approval_notes')) ? 'changes' : '' }}',
        editingLinks: {{ $hasDeliverableValidationErrors ? 'true' : 'false' }},
        copyBranchBrief() {
            const text = @js($branchBriefPayload);
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(() => {
                    this.copied = true;
                    setTimeout(() => { this.copied = false; }, 2200);
                });
            } else {
                const ta = document.createElement('textarea');
                ta.value = text;
                document.body.appendChild(ta);
                ta.select();
                document.execCommand('copy');
                document.body.removeChild(ta);
                this.copied = true;
                setTimeout(() => { this.copied = false; }, 2200);
            }
        }
    }"
    @keydown.escape.window="menuOpen = false; activePanel = ''"
>
    {{-- 1. Minimalist Top Header (Max 1–2 Quiet Controls) --}}
    <header class="sm-header">
        <div>
            <a href="{{ route('kpi.social-media.influencers', $baseQuery) }}" class="sm-back-link">
                <i class="bx bx-left-arrow-alt"></i> Influencer Collaborations
            </a>
            <div class="d-flex align-items-center flex-wrap gap-2">
                <h1 class="sm-display-title">{{ $collab->influencer_name }}</h1>
                <span class="sm-status-pill {{ $statusBadgeClass }}">{{ $statusBadgeText }}</span>
            </div>
            <p class="sm-subtitle">
                {{ $collab->handle ?: 'No handle' }}
                &middot; {{ $collab->platformLabel() }}
                &middot; {{ $collab->branchLabel() }}
            </p>
        </div>

        <div class="sm-header-actions inf-no-print">
            @if ($isApproved)
                <button type="button" class="sm-btn-ghost" @click="copyBranchBrief()">
                    <i class="bx" :class="copied ? 'bx-check' : 'bx-copy'"></i>
                    <span x-text="copied ? 'Copied' : 'Copy Branch Brief'"></span>
                </button>
            @endif

            {{-- Overflow Menu (⋯) for Edit Brief, Print, and Admin-Only Delete --}}
            <div class="inf-overflow" @click.outside="menuOpen = false">
                <button
                    type="button"
                    class="inf-overflow-btn"
                    @click="menuOpen = !menuOpen"
                    :aria-expanded="menuOpen"
                    aria-label="More actions"
                    title="More actions"
                >
                    <i class="bx bx-dots-horizontal-rounded"></i>
                </button>

                <div
                    class="inf-overflow-menu"
                    x-show="menuOpen"
                    x-cloak
                    x-transition.opacity.duration.120ms
                    role="menu"
                >
                    @if ($canEditBrief)
                        <a href="{{ route('kpi.social-media.influencers.edit', $collab) }}" class="inf-overflow-item" role="menuitem">
                            <i class="bx bx-pencil"></i> Edit Brief
                        </a>
                    @endif

                    <button type="button" class="inf-overflow-item" @click="menuOpen = false; window.print()" role="menuitem">
                        <i class="bx bx-printer"></i> Print
                    </button>

                    @if ($canDeleteBrief)
                        <div class="inf-overflow-sep"></div>
                        <form
                            method="POST"
                            action="{{ route('kpi.social-media.influencers.destroy', $collab) }}"
                            class="m-0"
                            onsubmit="return confirm('{{ $collab->isLockedForNonAdminDelete() ? 'Delete this approved influencer collaboration?' : 'Delete this influencer collaboration brief?' }}')"
                        >
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="inf-overflow-item is-danger" aria-label="Delete collaboration" role="menuitem">
                                <i class="bx bx-trash"></i> Delete
                            </button>
                        </form>
                    @endif
                </div>
            </div>
        </div>
    </header>

    {{-- 2. Horizontal 3-Dot Progressive Workflow Track (Borderless) --}}
    <nav class="inf-track inf-no-print" aria-label="Collaboration Progress">
        <div class="inf-track-step {{ $step1State }}">
            <span class="inf-track-dot">
                @if ($step1State === 'is-done')
                    <i class="bx bx-check"></i>
                @elseif ($step1State === 'is-declined')
                    <i class="bx bx-x"></i>
                @else
                    1
                @endif
            </span>
            <span class="inf-track-lbl">1. Approval</span>
        </div>

        <span class="inf-track-line {{ $isApproved ? 'is-done' : '' }}" aria-hidden="true"></span>

        <div class="inf-track-step {{ $step2State }}">
            <span class="inf-track-dot">
                @if ($step2State === 'is-done')
                    <i class="bx bx-check"></i>
                @else
                    2
                @endif
            </span>
            <span class="inf-track-lbl">2. Deliverables</span>
        </div>

        <span class="inf-track-line {{ $isQualified ? 'is-done' : '' }}" aria-hidden="true"></span>

        <div class="inf-track-step {{ $step3State }}">
            <span class="inf-track-dot">
                @if ($step3State === 'is-done')
                    <i class="bx bx-check"></i>
                @else
                    3
                @endif
            </span>
            <span class="inf-track-lbl">3. Qualified</span>
        </div>
    </nav>

    {{-- 3. ONE Compact Contextual Action Card (Adapts to Current Workflow State) --}}
    <section class="inf-action-card inf-no-print {{ $isChanges ? 'is-amber' : ($isQualified ? 'is-emerald' : ($isDeclined ? 'is-muted' : '')) }}" aria-label="Next Workflow Action">
        @if ($isPending)
            @if ($isAdmin)
                <div class="inf-action-row">
                    <div>
                        <div class="inf-action-msg">Pending your review before scheduling the branch visit.</div>
                        @if ($requestDateFormatted)
                            <div class="sm-muted mt-1">Submitted {{ $requestDateFormatted }}</div>
                        @endif
                    </div>

                    <div class="inf-action-btns">
                        <form method="POST" action="{{ route('kpi.social-media.influencers.decision', $collab) }}" class="m-0">
                            @csrf
                            <input type="hidden" name="decision" value="approve">
                            <button type="submit" class="sm-btn-primary">
                                <i class="bx bx-check"></i> Approve
                            </button>
                        </form>

                        <button
                            type="button"
                            class="sm-btn-ghost"
                            @click="activePanel = activePanel === 'changes' ? '' : 'changes'"
                        >
                            Request Changes
                        </button>

                        <button
                            type="button"
                            class="inf-text-link is-danger"
                            @click="activePanel = activePanel === 'decline' ? '' : 'decline'"
                        >
                            Decline
                        </button>
                    </div>
                </div>

                {{-- Inline Request Changes Note Box --}}
                <form
                    method="POST"
                    action="{{ route('kpi.social-media.influencers.decision', $collab) }}"
                    class="inf-inline-drawer"
                    x-show="activePanel === 'changes'"
                    x-cloak
                    x-transition.opacity.duration.120ms
                >
                    @csrf
                    <input type="hidden" name="decision" value="request_changes">
                    @if ($errors->has('approval_notes'))
                        <div class="sm-alert-error mb-2">{{ $errors->first('approval_notes') }}</div>
                    @endif
                    <label class="sm-field-lbl" for="inf_changes_notes">Changes Requested Note</label>
                    <textarea
                        id="inf_changes_notes"
                        name="approval_notes"
                        rows="2"
                        placeholder="Share what should be adjusted before approval..."
                        class="form-control sm-control"
                        required
                    >{{ old('approval_notes') }}</textarea>
                    <div class="d-flex justify-content-end gap-2 mt-3">
                        <button type="button" class="sm-btn-ghost" @click="activePanel = ''">Cancel</button>
                        <button type="submit" class="sm-btn-primary">Send Request</button>
                    </div>
                </form>

                {{-- Inline Decline Box --}}
                <form
                    method="POST"
                    action="{{ route('kpi.social-media.influencers.decision', $collab) }}"
                    class="inf-inline-drawer"
                    x-show="activePanel === 'decline'"
                    x-cloak
                    x-transition.opacity.duration.120ms
                >
                    @csrf
                    <input type="hidden" name="decision" value="decline">
                    <label class="sm-field-lbl" for="inf_decline_notes">Decline Reason (Optional)</label>
                    <textarea
                        id="inf_decline_notes"
                        name="approval_notes"
                        rows="2"
                        placeholder="Optional note on why this collaboration is declined..."
                        class="form-control sm-control"
                    ></textarea>
                    <div class="d-flex justify-content-end gap-2 mt-3">
                        <button type="button" class="sm-btn-ghost" @click="activePanel = ''">Cancel</button>
                        <button type="submit" class="sm-btn-ghost" style="color: #fda4af !important; border-color: rgba(251,113,133,0.35);">Confirm Decline</button>
                    </div>
                </form>
            @else
                <div class="inf-action-row">
                    <div class="inf-action-msg">
                        Submitted on {{ $requestDateFormatted ?: 'today' }}. Waiting for Admin approval.
                    </div>
                </div>
            @endif

        @elseif ($isChanges)
            <div class="inf-action-row">
                <div>
                    <div class="inf-action-kicker" style="color: #fcd34d;">Changes Requested</div>
                    <div class="inf-action-msg mt-1">
                        {{ $collab->approval_notes ?: 'Admin requested revisions before this collaboration can be approved.' }}
                    </div>
                </div>
                @if ($canEditBrief)
                    <a href="{{ route('kpi.social-media.influencers.edit', $collab) }}" class="sm-btn-primary">
                        Edit &amp; Resubmit
                    </a>
                @endif
            </div>

        @elseif ($isDeclined)
            <div class="inf-action-row">
                <div>
                    <div class="inf-action-kicker" style="color: #fda4af;">Declined</div>
                    <div class="inf-action-msg mt-1">
                        {{ $collab->approval_notes ?: 'This collaboration was declined by Admin.' }}
                    </div>
                </div>
                @if ($isAdmin)
                    <form method="POST" action="{{ route('kpi.social-media.influencers.decision', $collab) }}" class="m-0">
                        @csrf
                        <input type="hidden" name="decision" value="reopen">
                        <button type="submit" class="sm-btn-ghost">Reopen for Review</button>
                    </form>
                @endif
            </div>

        @elseif ($isApproved)
            {{-- Completed / Qualified Single-Row Emerald Confirmation Bar --}}
            @if ($isQualified)
                <div class="inf-action-row" x-show="!editingLinks">
                    <div class="inf-qualified-bar">
                        <span class="inf-q-item is-ok"><i class="bx bx-check-circle"></i> Approved</span>
                        <span class="inf-q-sep">&middot;</span>
                        @if ($collab->live_post_url)
                            <a href="{{ $collab->live_post_url }}" target="_blank" rel="noopener" class="inf-q-link">
                                Live Post <i class="bx bx-link-external"></i>
                            </a>
                        @else
                            <span class="inf-q-item is-ok"><i class="bx bx-check"></i> Posted &le;72h</span>
                        @endif
                        <span class="inf-q-sep">&middot;</span>
                        @if ($collab->drive_folder_url)
                            <a href="{{ $collab->drive_folder_url }}" target="_blank" rel="noopener" class="inf-q-link">
                                Drive Folder <i class="bx bx-link-external"></i>
                            </a>
                        @else
                            <span class="inf-q-item is-ok"><i class="bx bx-check"></i> Saved to Drive</span>
                        @endif
                    </div>

                    @if ($canEditDeliverables)
                        <button type="button" class="inf-text-link" @click="editingLinks = true">
                            Edit Links
                        </button>
                    @endif
                </div>
            @endif

            {{-- Approved Deliverables Card (2 Inputs Side-by-Side + 1 Save Button) --}}
            <div @if ($isQualified) x-show="editingLinks" x-cloak @endif>
                <div class="d-flex justify-content-between align-items-baseline flex-wrap gap-2 mb-3">
                    <div>
                        <div class="inf-action-kicker" style="color: #e5b8a8;">Deliverables</div>
                        @if ($isPast72h)
                            <div class="mt-1" style="font-size: 0.78rem; color: #fda4af;">
                                Posting window passed &mdash; follow up for the live post link.
                            </div>
                        @endif
                    </div>
                    <span class="sm-muted sm-num">{{ $deliverablesDoneCount }}/2 completed</span>
                </div>

                @if ($errors->has('live_post_url') || $errors->has('drive_folder_url'))
                    <div class="sm-alert-error mb-3">{{ $errors->first('live_post_url') ?: $errors->first('drive_folder_url') }}</div>
                @endif

                @if ($canEditDeliverables)
                    <form method="POST" action="{{ route('kpi.social-media.influencers.update', $collab) }}" class="m-0">
                        @csrf
                        @method('PATCH')
                        <input type="hidden" name="_redirect" value="show">
                        <input type="hidden" name="_deliverables_submit" value="1">

                        <div class="row g-3">
                            <div class="col-md-6">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <label class="sm-field-lbl mb-0" for="inf_live_post_url">Live Post / Reel URL</label>
                                    @if ($collab->posted_within_72h_with_link)
                                        <span style="font-size: 0.72rem; color: #6ee7b7; font-weight: 600;">&#10003; Verified</span>
                                    @endif
                                </div>
                                <input
                                    id="inf_live_post_url"
                                    type="url"
                                    name="live_post_url"
                                    value="{{ old('live_post_url', $collab->live_post_url) }}"
                                    placeholder="https://instagram.com/reel/..."
                                    class="form-control sm-control"
                                >
                                <div class="inf-field-hint">Posted within 72h with tracked link/code</div>
                            </div>

                            <div class="col-md-6">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <label class="sm-field-lbl mb-0" for="inf_drive_folder_url">Google Drive Folder URL</label>
                                    @if ($collab->clean_video_saved_to_drive)
                                        <span style="font-size: 0.72rem; color: #6ee7b7; font-weight: 600;">&#10003; Saved</span>
                                    @endif
                                </div>
                                <input
                                    id="inf_drive_folder_url"
                                    type="url"
                                    name="drive_folder_url"
                                    value="{{ old('drive_folder_url', $collab->drive_folder_url) }}"
                                    placeholder="https://drive.google.com/drive/folders/..."
                                    class="form-control sm-control"
                                >
                                <div class="inf-field-hint">Clean edited &amp; raw video files</div>
                            </div>
                        </div>

                        <div class="d-flex justify-content-end align-items-center gap-2 mt-3">
                            @if ($isQualified)
                                <button type="button" class="sm-btn-ghost" @click="editingLinks = false">Cancel</button>
                            @endif
                            <button type="submit" class="sm-btn-primary">Save Deliverables</button>
                        </div>
                    </form>
                @else
                    <div class="inf-qualified-bar">
                        <span class="inf-q-item {{ $collab->posted_within_72h_with_link ? 'is-ok' : '' }}">
                            {{ $collab->posted_within_72h_with_link ? '✓ Live Post Verified' : 'Awaiting Live Post URL' }}
                        </span>
                        <span class="inf-q-sep">&middot;</span>
                        <span class="inf-q-item {{ $collab->clean_video_saved_to_drive ? 'is-ok' : '' }}">
                            {{ $collab->clean_video_saved_to_drive ? '✓ Drive Folder Saved' : 'Awaiting Drive Folder URL' }}
                        </span>
                    </div>
                @endif
            </div>
        @endif
    </section>

    {{-- 4. One Clean, Condensed Brief Details Card --}}
    <article class="inf-surface">
        {{-- Group 1: Visit & Branch --}}
        <section class="inf-brief-group">
            <h2 class="inf-brief-group-title">Visit &amp; Branch</h2>
            <div class="inf-kv-grid">
                @foreach ($visitItems as $item)
                    <div>
                        <div class="inf-kv-label">{{ $item['label'] }}</div>
                        <div class="inf-kv-val {{ $item['num'] ? 'sm-num' : '' }}">{{ $item['value'] }}</div>
                    </div>
                @endforeach
            </div>
        </section>

        {{-- Group 1b: Creator Screening & Shoot Details (Only Shown When Populated) --}}
        @if ($hasScreeningBlock)
            <section class="inf-brief-group">
                <h2 class="inf-brief-group-title">Creator Screening &amp; Shoot Details</h2>
                <div class="inf-kv-grid">
                    @if ($brandFitLabel)
                        <div>
                            <div class="inf-kv-label">On-Camera &amp; Brand Fit</div>
                            <div class="mt-1">
                                <span class="sm-status-pill {{ $collab->brandAestheticFitTone() }}">{{ $brandFitLabel }}</span>
                            </div>
                        </div>
                    @endif
                    @if ($hairLengthLabel)
                        <div>
                            <div class="inf-kv-label">Hair Length</div>
                            <div class="inf-kv-val">{{ $hairLengthLabel }}</div>
                        </div>
                    @endif
                    @if ($spokenLanguageLabel)
                        <div>
                            <div class="inf-kv-label">Spoken Language</div>
                            <div class="inf-kv-val">{{ $spokenLanguageLabel }}</div>
                        </div>
                    @endif
                    @if (filled($collab->shoot_dress_code) || $collab->dress_code_confirmed)
                        <div style="grid-column: 1 / -1;">
                            <div class="inf-kv-label">Shoot Dress Code</div>
                            <div class="d-flex align-items-center flex-wrap gap-2 mt-1">
                                @if (filled($collab->shoot_dress_code))
                                    <span class="inf-kv-val">{{ $collab->shoot_dress_code }}</span>
                                @endif
                                @if ($collab->dress_code_confirmed)
                                    <span class="sm-status-pill is-emerald">&#10003; Confirmed</span>
                                @else
                                    <span class="sm-chip">Pending Confirmation</span>
                                @endif
                            </div>
                        </div>
                    @endif
                </div>
            </section>
        @endif

        {{-- Group 2: Services & Exchange --}}
        @if ($hasServicesBlock)
            <section class="inf-brief-group">
                <div class="inf-services-summary">
                    <div class="flex-grow-1">
                        <h2 class="inf-brief-group-title mb-2">Services &amp; Exchange</h2>
                        @if (count($serviceChips) > 0)
                            <div class="inf-svc-chips">
                                @foreach ($serviceChips as $chip)
                                    <span class="inf-svc-chip">
                                        <span>{{ $chip['name'] }}</span>
                                        @if ($chip['price'] !== null)
                                            <span class="inf-svc-chip-price sm-num">{{ number_format($chip['price'], 0) }} QAR</span>
                                        @endif
                                    </span>
                                @endforeach
                            </div>
                        @endif
                    </div>

                    @if ($collab->estimated_services_value_qar !== null)
                        <div class="inf-services-total">
                            <div class="inf-kv-label">Total Value</div>
                            <div class="inf-total-figure sm-num">QAR {{ number_format((float) $collab->estimated_services_value_qar, 2) }}</div>
                        </div>
                    @endif
                </div>
            </section>
        @endif

        {{-- Group 3: Profile & Deliverables --}}
        @if (count($profileItems) > 0)
            <section class="inf-brief-group">
                <h2 class="inf-brief-group-title">Profile &amp; Deliverables</h2>
                <div class="inf-kv-grid">
                    @foreach ($profileItems as $item)
                        <div>
                            <div class="inf-kv-label">{{ $item['label'] }}</div>
                            <div class="inf-kv-val {{ $item['num'] ? 'sm-num' : '' }}" @if ($item['accent']) style="color: #e5b8a8;" @endif>
                                {{ $item['value'] }}
                            </div>
                        </div>
                    @endforeach
                </div>
            </section>
        @endif

        {{-- Group 4: Production & Notes --}}
        @if (count($productionItems) > 0)
            <section class="inf-brief-group">
                <h2 class="inf-brief-group-title">Production &amp; Notes</h2>
                <div class="inf-kv-grid">
                    @foreach ($productionItems as $item)
                        <div @if (!empty($item['full'])) style="grid-column: 1 / -1;" @endif>
                            <div class="inf-kv-label">{{ $item['label'] }}</div>
                            <div class="inf-kv-val" @if (!empty($item['preline'])) style="white-space: pre-line;" @endif>
                                {{ $item['value'] }}
                            </div>
                        </div>
                    @endforeach
                </div>
            </section>
        @endif
    </article>
</div>

@include('kpi.social-media.partials._styles')
@endsection
