@extends('layouts.app')
@section('title', 'Graphic Posts — Content')

@section('content')
@php
    $pContent = $scorecard['pillars']['content_execution'];
    $specialistIdVal = $selectedEditor?->id;

    $reqTotal = (int) ($pContent['graphic_requests_total'] ?? 0);
    $reqCompleted = (int) ($pContent['graphic_requests_completed'] ?? 0);
    $reqPending = (int) ($pContent['graphic_requests_pending'] ?? 0);
    $reqOverdue = (int) ($pContent['graphic_requests_overdue'] ?? 0);
    $reqOnTimeErrorFree = (int) ($pContent['graphic_requests_on_time_error_free'] ?? 0);

    $statusUrl = static function (string $st) use ($baseQuery): string {
        $params = $baseQuery;
        if ($st !== 'all') {
            $params['status'] = $st;
        }
        return route('kpi.social-media.content-execution', $params);
    };

    $requestsMap = [];
    foreach ($allGraphicRequests as $req) {
        $dueQ = $req->dueAtQatar();
        $fileItems = [];
        foreach ($req->filesList() as $idx => $file) {
            $fileItems[] = [
                'name' => $file['original_name'],
                'isImage' => \App\Models\SocialMediaGraphicRequest::isImageFile($file),
                'url' => route('kpi.social-media.graphic-posts.file', ['graphicRequest' => $req->id, 'index' => $idx]),
                'downloadUrl' => route('kpi.social-media.graphic-posts.file', ['graphicRequest' => $req->id, 'index' => $idx, 'download' => 1]),
            ];
        }

        $requestsMap[$req->id] = [
            'id' => $req->id,
            'service_name' => $req->service_name,
            'description' => $req->description,
            'platform' => $req->platform ?: 'all',
            'timeframe_label' => $req->timeframe_label ?: '48 Hours',
            'due_label' => $dueQ ? $dueQ->format('D, d M Y · g:i A') . ' QAT' : '—',
            'due_input' => $dueQ ? $dueQ->format('Y-m-d\TH:i') : '',
            'revision_notes' => $req->revision_notes,
            'uploaded_to_crm' => (bool) $req->uploaded_to_crm,
            'complete_url' => route('kpi.social-media.graphic-posts.complete', $req),
            'revision_url' => route('kpi.social-media.graphic-posts.revision', $req),
            'update_url' => route('kpi.social-media.graphic-posts.update', $req),
            'files' => $fileItems,
        ];
    }

    $initialModal = $errors->any() ? (string) old('_modal', '') : '';
    $initialRequestId = (int) old('_request_id', 0);
    $defaultCustomDue = $nowQatar->copy()->addHours(48)->format('Y-m-d\TH:i');
@endphp

<div
    class="sm-canvas"
    x-data="graphicPostsWorkspace({
        nowQatarMs: {{ $nowQatar->getTimestampMs() }},
        requestsMap: @js($requestsMap),
        initialModal: @js($initialModal),
        initialRequestId: {{ $initialRequestId }},
        initialPreset: @js(old('timeframe_preset', '48h')),
        initialCustomDue: @js(old('custom_due_at', $defaultCustomDue)),
        canManage: {{ $canManage ? 'true' : 'false' }},
        canUpload: {{ $canUploadGraphics ? 'true' : 'false' }}
    })"
    @keydown.escape.window="closeAllModals()"
>
    {{-- Calm Workspace Header --}}
    <header class="sm-header">
        <div>
            <a href="{{ route('kpi.social-media.index', $contentBaseQuery ?? $baseQuery) }}" class="sm-back-link">
                <i class="bx bx-left-arrow-alt"></i> Content
            </a>
            <h1 class="sm-display-title">Graphic Posts</h1>
            <p class="sm-subtitle">
                Request, upload, and deliver on-demand offer flyers, story cards, and CRM offer graphics.
            </p>
        </div>

        <div class="sm-header-actions">
            <form method="GET" action="{{ route('kpi.social-media.content-execution') }}" class="d-flex align-items-center gap-2 m-0">
                @if ($statusFilter !== 'all')
                    <input type="hidden" name="status" value="{{ $statusFilter }}">
                @endif
                @if ($canManage && $editors->count() > 1)
                    <select name="specialist" class="form-select sm-control sm-control-compact" onchange="this.form.submit()" aria-label="Select Editor">
                        @foreach ($editors as $sp)
                            <option value="{{ $sp->id }}" {{ $specialistIdVal === $sp->id ? 'selected' : '' }}>{{ $sp->name }}</option>
                        @endforeach
                    </select>
                @elseif ($canManage && $specialistIdVal)
                    <input type="hidden" name="specialist" value="{{ $specialistIdVal }}">
                @endif
                <input type="month" name="month" value="{{ $selectedMonth }}" class="form-control sm-control sm-control-compact" onchange="this.form.submit()" aria-label="Select Month">
            </form>

            <a href="{{ route('kpi.content-calendar.index', ['month' => $selectedMonth]) }}" class="sm-btn-ghost">
                Monthly Content Calendar <i class="bx bx-right-arrow-alt"></i>
            </a>

            @if ($canManage)
                <button type="button" class="sm-btn-primary" @click="openRequestModal()">
                    <i class="bx bx-plus"></i> Request Graphic Post
                </button>
            @endif
        </div>
    </header>

    {{-- Top 3 Operational Stat Strip --}}
    <section class="sm-stat-strip" aria-label="Graphic Posts Summary">
        <div class="sm-stat-cell">
            <div class="sm-stat-label">Requests This Month</div>
            <div class="sm-stat-value sm-num">{{ number_format($reqTotal) }}</div>
            <div class="sm-stat-sub sm-num">{{ $reqPending }} pending &middot; {{ $reqCompleted }} completed</div>
        </div>
        <div class="sm-stat-cell">
            <div class="sm-stat-label">On Time &amp; Zero-Error</div>
            <div class="sm-stat-value sm-num">
                {{ number_format($reqOnTimeErrorFree) }}@if ($reqCompleted > 0) <small>/ {{ number_format($reqCompleted) }}</small>@endif
            </div>
            <div class="sm-stat-sub">delivered before deadline with zero revisions</div>
        </div>
        <div class="sm-stat-cell">
            <div class="sm-stat-label">Pending / Overdue</div>
            <div class="sm-stat-value sm-num">
                {{ number_format($reqPending) }}
                @if ($reqOverdue > 0)
                    <small style="color: #fda4af; font-weight: 600;">&middot; {{ $reqOverdue }} overdue</small>
                @endif
            </div>
            <div class="sm-stat-sub">
                {{ $reqOverdue > 0 ? 'past requested timeframe' : 'all active requests on track' }}
            </div>
        </div>
    </section>

    {{-- Status Filter Pills + Spacious Request Table --}}
    <section class="sm-table-surface">
        <div class="sm-toolbar">
            <div class="sm-filter-group" role="navigation" aria-label="Filter by status">
                <a href="{{ $statusUrl('all') }}" class="sm-filter-pill {{ $statusFilter === 'all' ? 'is-active' : '' }}">
                    All ({{ $reqTotal }})
                </a>
                <a href="{{ $statusUrl('pending') }}" class="sm-filter-pill {{ $statusFilter === 'pending' ? 'is-active' : '' }}">
                    Pending ({{ $reqPending }})
                </a>
                <a href="{{ $statusUrl('completed') }}" class="sm-filter-pill {{ $statusFilter === 'completed' ? 'is-active' : '' }}">
                    Completed ({{ $reqCompleted }})
                </a>
                <a href="{{ $statusUrl('overdue') }}" class="sm-filter-pill {{ $statusFilter === 'overdue' ? 'is-active' : '' }}">
                    Overdue ({{ $reqOverdue }})
                </a>
            </div>

            <span class="sm-muted sm-num">
                {{ $graphicRequests->count() }} {{ \Illuminate\Support\Str::plural('request', $graphicRequests->count()) }}
            </span>
        </div>

        @if ($graphicRequests->isNotEmpty())
            <div class="table-responsive">
                <table class="sm-table">
                    <thead>
                        <tr>
                            <th style="width: 38%;">Service &amp; Brief</th>
                            <th style="width: 22%;">Timeframe / Due</th>
                            <th style="width: 17%;">Graphic File</th>
                            <th style="width: 23%;" class="text-end">Status &amp; Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($graphicRequests as $req)
                            @php
                                $dueQ = $req->dueAtQatar();
                                $isOverdue = $req->isOverdue($nowQatar);
                                $files = $req->filesList();
                                $hasFiles = count($files) > 0;
                                $firstFile = $hasFiles ? $files[0] : null;
                                $firstIsImage = $firstFile ? \App\Models\SocialMediaGraphicRequest::isImageFile($firstFile) : false;
                                $isLongDesc = mb_strlen((string) $req->description) > 110;
                            @endphp
                            <tr x-data="{ expanded: false }">
                                {{-- Col 1: Service & Brief --}}
                                <td>
                                    <div class="d-flex align-items-center flex-wrap gap-2">
                                        <span style="font-weight: 600; color: #f8efe6;">{{ $req->service_name }}</span>
                                        @if ($req->platform && $req->platform !== 'all')
                                            <span class="sm-chip">{{ $req->platformLabel() }}</span>
                                        @endif
                                        @if ($req->uploaded_to_crm)
                                            <span class="sm-chip" style="color: #6ee7b7; background: rgba(52, 211, 153, 0.1);">CRM Offer</span>
                                        @endif
                                    </div>
                                    <div class="sm-muted mt-1" :class="expanded ? '' : 'gp-desc-clamp'" style="white-space: pre-line;">{{ $req->description }}</div>
                                    @if ($isLongDesc)
                                        <button type="button" class="gp-expand-btn" @click="expanded = !expanded" x-text="expanded ? 'Show less' : 'Read full brief'"></button>
                                    @endif
                                    @if ($req->revision_notes)
                                        <div class="mt-1" style="font-size: 0.76rem; color: #fda4af;">
                                            Revision note: {{ $req->revision_notes }}
                                        </div>
                                    @endif
                                </td>

                                {{-- Col 2: Timeframe / Due --}}
                                <td class="sm-num">
                                    <div style="color: #f8efe6; font-weight: 500;">
                                        {{ $dueQ ? $dueQ->format('d M Y · g:i A') : '—' }}
                                    </div>
                                    <div class="mt-1" style="font-size: 0.76rem; color: {{ $req->isCompleted() ? ($req->delivered_on_time ? '#6ee7b7' : '#fda4af') : ($isOverdue ? '#fda4af' : '#d4a373') }};">
                                        {{ $req->relativeDueLabel($nowQatar) }}
                                        @if ($req->timeframe_label)
                                            <span style="color: #7d6962;">&middot; {{ $req->timeframe_label }}</span>
                                        @endif
                                    </div>
                                </td>

                                {{-- Col 3: Graphic File --}}
                                <td>
                                    @if ($hasFiles)
                                        <div class="gp-thumb-wrap">
                                            <button
                                                type="button"
                                                class="gp-thumb-btn"
                                                @click="openLightbox({{ $req->id }}, 0)"
                                                title="Preview graphic"
                                                aria-label="Preview {{ $req->service_name }} graphic"
                                            >
                                                @if ($firstIsImage)
                                                    <img src="{{ route('kpi.social-media.graphic-posts.file', ['graphicRequest' => $req->id, 'index' => 0]) }}" alt="{{ $req->service_name }}">
                                                @else
                                                    <i class="bx bxs-file-pdf" style="font-size: 1.35rem;"></i>
                                                @endif
                                                @if (count($files) > 1)
                                                    <span class="gp-file-count-badge">+{{ count($files) - 1 }}</span>
                                                @endif
                                            </button>

                                            <a
                                                href="{{ route('kpi.social-media.graphic-posts.file', ['graphicRequest' => $req->id, 'index' => 0, 'download' => 1]) }}"
                                                class="gp-icon-btn"
                                                title="Download {{ $firstFile['original_name'] }}"
                                                aria-label="Download graphic"
                                            >
                                                <i class="bx bx-download"></i>
                                            </a>
                                        </div>
                                    @else
                                        <span class="sm-muted">Awaiting upload</span>
                                    @endif
                                </td>

                                {{-- Col 4: Status & Actions --}}
                                <td class="text-end">
                                    <div class="d-inline-flex flex-column align-items-end gap-2">
                                        <div>
                                            @if ($req->status === \App\Models\SocialMediaGraphicRequest::STATUS_COMPLETED)
                                                <span class="sm-status-pill is-emerald">Completed</span>
                                            @elseif ($req->status === \App\Models\SocialMediaGraphicRequest::STATUS_REVISION_REQUESTED)
                                                <span class="sm-status-pill is-rose">Revision Requested</span>
                                            @else
                                                <span class="sm-status-pill {{ $isOverdue ? 'is-rose' : 'is-amber' }}">
                                                    {{ $isOverdue ? 'Overdue' : 'Pending' }}
                                                </span>
                                            @endif
                                        </div>

                                        <div class="d-inline-flex align-items-center justify-content-end flex-wrap gap-1">
                                            @if ($canUploadGraphics && $req->isPendingOrRevision())
                                                <button
                                                    type="button"
                                                    class="gp-action-rose"
                                                    @click="openUploadModal({{ $req->id }})"
                                                >
                                                    <i class="bx bx-upload"></i> Upload &amp; Complete
                                                </button>
                                            @endif

                                            @if ($canManage)
                                                @if ($req->isCompleted())
                                                    <button
                                                        type="button"
                                                        class="gp-icon-btn"
                                                        @click="openRevisionModal({{ $req->id }})"
                                                        title="Request Revision"
                                                        aria-label="Request Revision"
                                                    >
                                                        <i class="bx bx-revision"></i>
                                                    </button>
                                                    <form method="POST" action="{{ route('kpi.social-media.graphic-posts.crm-upload', $req) }}" class="m-0">
                                                        @csrf
                                                        @method('PATCH')
                                                        <input type="hidden" name="return_status" value="{{ $statusFilter }}">
                                                        <button
                                                            type="submit"
                                                            class="gp-icon-btn"
                                                            style="{{ $req->uploaded_to_crm ? 'color: #6ee7b7; border-color: rgba(52,211,153,0.35);' : '' }}"
                                                            title="{{ $req->uploaded_to_crm ? 'Uploaded to CRM Offers (click to unmark)' : 'Mark Uploaded to CRM Offers' }}"
                                                            aria-label="Toggle Uploaded to CRM"
                                                        >
                                                            <i class="bx bx-check-shield"></i>
                                                        </button>
                                                    </form>
                                                @endif

                                                <button
                                                    type="button"
                                                    class="gp-icon-btn"
                                                    @click="openEditModal({{ $req->id }})"
                                                    title="Edit Request"
                                                    aria-label="Edit Request"
                                                >
                                                    <i class="bx bx-pencil"></i>
                                                </button>

                                                @php
                                                    $isUploadedItem = $req->hasUploadedGraphic();
                                                    $canDeleteThisRequest = $isUploadedItem ? $isAdmin : $canManage;
                                                @endphp
                                                @if ($canDeleteThisRequest)
                                                    <form
                                                        method="POST"
                                                        action="{{ route('kpi.social-media.graphic-posts.destroy', $req) }}"
                                                        class="m-0"
                                                        onsubmit="return confirm('{{ $isUploadedItem ? 'Delete this uploaded graphic post and its file(s)?' : 'Delete this graphic post request?' }}')"
                                                    >
                                                        @csrf
                                                        @method('DELETE')
                                                        <input type="hidden" name="return_status" value="{{ $statusFilter }}">
                                                        <button type="submit" class="sm-del-btn" title="Delete" aria-label="Delete request">
                                                            <i class="bx bx-trash"></i>
                                                        </button>
                                                    </form>
                                                @endif
                                            @endif
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <div class="sm-empty">
                <p class="sm-empty-title">No graphic post requests{{ $statusFilter !== 'all' ? ' matching this filter' : '' }}</p>
                <p class="sm-empty-desc">
                    Request an offer flyer, story card, or promo graphic for {{ $scorecard['month_label'] }} and track uploads in one calm queue.
                </p>
                @if ($canManage && $statusFilter === 'all')
                    <button type="button" class="sm-btn-ghost" @click="openRequestModal()">
                        <i class="bx bx-plus"></i> Request Graphic Post
                    </button>
                @endif
            </div>
        @endif
    </section>

    {{-- =====================================================================
         MODAL 1: + REQUEST GRAPHIC POST (Admin / Operations Manager ONLY)
         ===================================================================== --}}
    @if ($canManage)
        <template x-teleport="body">
            <div
                id="requestGraphicPostModal"
                class="sm-modal-backdrop"
                x-show="requestModalOpen"
                x-cloak
                x-transition.opacity.duration.150ms
                @click.self="requestModalOpen = false"
                role="dialog"
                aria-modal="true"
                aria-labelledby="requestGraphicPostTitle"
            >
                <div class="sm-modal-panel" @click.stop>
                    <div class="sm-modal-head">
                        <div>
                            <h3 class="sm-modal-title" id="requestGraphicPostTitle">Request Graphic Post</h3>
                            <p class="sm-modal-sub">Create a brief with a clear turnaround deadline in Doha time.</p>
                        </div>
                        <button type="button" class="sm-modal-close" @click="requestModalOpen = false" aria-label="Close">
                            <i class="bx bx-x"></i>
                        </button>
                    </div>

                    <form method="POST" action="{{ route('kpi.social-media.graphic-posts.store') }}">
                        @csrf
                        <input type="hidden" name="_modal" value="request">
                        <input type="hidden" name="return_status" value="{{ $statusFilter }}">
                        <input type="hidden" name="timeframe_preset" :value="preset">
                        @if ($specialistIdVal)
                            <input type="hidden" name="specialist_id" value="{{ $specialistIdVal }}">
                        @endif

                        <div class="sm-modal-body">
                            @if ($errors->any() && old('_modal') === 'request')
                                <div class="sm-alert-error">{{ $errors->first() }}</div>
                            @endif

                            <div class="row g-3">
                                <div class="col-12">
                                    <label class="sm-field-lbl" for="gp_service_name">Service</label>
                                    <input
                                        id="gp_service_name"
                                        type="text"
                                        name="service_name"
                                        list="crmServicesDatalist"
                                        value="{{ old('service_name') }}"
                                        placeholder="Select a CRM service / offer or type custom title"
                                        class="form-control sm-control"
                                        required
                                    >
                                    <datalist id="crmServicesDatalist">
                                        @foreach ($crmServices as $svc)
                                            <option value="{{ $svc->name }}"></option>
                                        @endforeach
                                        @foreach ($activeOffers as $offerTitle)
                                            <option value="{{ $offerTitle }}"></option>
                                        @endforeach
                                    </datalist>
                                </div>

                                <div class="col-12">
                                    <label class="sm-field-lbl" for="gp_description">Description</label>
                                    <textarea
                                        id="gp_description"
                                        name="description"
                                        rows="3"
                                        placeholder="Offer details, QAR price, branch, text to include..."
                                        class="form-control sm-control"
                                        required
                                    >{{ old('description') }}</textarea>
                                </div>

                                <div class="col-12">
                                    <label class="sm-field-lbl">Timeframe</label>
                                    <div class="gp-preset-grid" role="group" aria-label="Select turnaround timeframe">
                                        <button type="button" class="gp-preset-pill" :class="preset === '24h' ? 'is-selected' : ''" @click="preset = '24h'">24 Hours</button>
                                        <button type="button" class="gp-preset-pill" :class="preset === '48h' ? 'is-selected' : ''" @click="preset = '48h'">48 Hours</button>
                                        <button type="button" class="gp-preset-pill" :class="preset === '72h' ? 'is-selected' : ''" @click="preset = '72h'">3 Days</button>
                                        <button type="button" class="gp-preset-pill" :class="preset === 'custom' ? 'is-selected' : ''" @click="preset = 'custom'">Custom Date</button>
                                    </div>

                                    <div x-show="preset === 'custom'" x-cloak class="mt-2">
                                        <input
                                            type="datetime-local"
                                            name="custom_due_at"
                                            x-model="customDue"
                                            :required="preset === 'custom'"
                                            class="form-control sm-control"
                                            aria-label="Custom due date and time"
                                        >
                                    </div>

                                    <div class="gp-due-preview sm-num" x-text="duePreviewText()"></div>
                                </div>

                                <div class="col-12">
                                    <label class="sm-field-lbl" for="gp_platform">Platform (Optional)</label>
                                    <select id="gp_platform" name="platform" class="form-select sm-control">
                                        @foreach ($graphicPlatforms as $pKey => $pLabel)
                                            <option value="{{ $pKey }}" {{ old('platform', 'all') === $pKey ? 'selected' : '' }}>{{ $pLabel }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>
                        </div>

                        <div class="sm-modal-foot">
                            <button type="button" class="sm-btn-ghost" @click="requestModalOpen = false">Cancel</button>
                            <button type="submit" class="sm-btn-primary">Create Request</button>
                        </div>
                    </form>
                </div>
            </div>
        </template>
    @endif

    {{-- =====================================================================
         MODAL 2: UPLOAD & COMPLETE (Social Media Editor + Admin / Operations Manager)
         ===================================================================== --}}
    @if ($canUploadGraphics)
        <template x-teleport="body">
            <div
                id="uploadCompleteGraphicModal"
                class="sm-modal-backdrop"
                x-show="uploadModalOpen"
                x-cloak
                x-transition.opacity.duration.150ms
                @click.self="uploadModalOpen = false"
                role="dialog"
                aria-modal="true"
                aria-labelledby="uploadCompleteTitle"
            >
                <div class="sm-modal-panel" @click.stop>
                    <div class="sm-modal-head">
                        <div>
                            <h3 class="sm-modal-title" id="uploadCompleteTitle">Upload &amp; Complete</h3>
                            <p class="sm-modal-sub">Attach the finished graphic file(s) to mark this request completed.</p>
                        </div>
                        <button type="button" class="sm-modal-close" @click="uploadModalOpen = false" aria-label="Close">
                            <i class="bx bx-x"></i>
                        </button>
                    </div>

                    <form method="POST" :action="activeRequest?.complete_url || '#'" enctype="multipart/form-data">
                        @csrf
                        <input type="hidden" name="_modal" value="complete">
                        <input type="hidden" name="_request_id" :value="activeRequest?.id || ''">
                        <input type="hidden" name="return_status" value="{{ $statusFilter }}">

                        <div class="sm-modal-body">
                            @if ($errors->any() && old('_modal') === 'complete')
                                <div class="sm-alert-error">{{ $errors->first() }}</div>
                            @endif

                            {{-- Read-only Brief Summary --}}
                            <div class="gp-summary-strip" x-show="activeRequest">
                                <div style="font-weight: 600; color: #f8efe6; font-size: 0.96rem;" x-text="activeRequest?.service_name"></div>
                                <div class="sm-muted mt-1" style="white-space: pre-line;" x-text="activeRequest?.description"></div>
                                <div class="mt-2 sm-num" style="font-size: 0.77rem; color: #d4a373;">
                                    Deadline: <span x-text="activeRequest?.due_label"></span>
                                </div>
                                <template x-if="activeRequest?.revision_notes">
                                    <div class="mt-2" style="font-size: 0.77rem; color: #fda4af;">
                                        Revision note: <span x-text="activeRequest.revision_notes"></span>
                                    </div>
                                </template>
                            </div>

                            {{-- Drag-and-Drop / Multi-File Picker --}}
                            <label class="sm-field-lbl" for="gp_upload_input">Finished Graphic File(s)</label>
                            <div
                                class="gp-dropzone"
                                :class="dragOver ? 'is-dragover' : ''"
                                @click="$refs.graphicFileInput.click()"
                                @dragover.prevent="dragOver = true"
                                @dragleave.prevent="dragOver = false"
                                @drop.prevent="handleFileDrop($event)"
                            >
                                <i class="bx bx-cloud-upload" style="font-size: 1.8rem; color: #d98f83;"></i>
                                <div style="font-size: 0.84rem; color: #f8efe6; font-weight: 500; margin-top: 6px;">
                                    Drop files here or click to browse
                                </div>
                                <div class="sm-muted mt-1">JPG, PNG, WebP, or PDF &middot; up to 10 MB each (Feed + Story supported)</div>
                            </div>
                            <input
                                id="gp_upload_input"
                                x-ref="graphicFileInput"
                                type="file"
                                name="graphic_files[]"
                                accept=".jpg,.jpeg,.png,.webp,.pdf"
                                multiple
                                class="d-none"
                                @change="handleFileInputChange($event)"
                            >

                            {{-- Instant Preview Thumbnails --}}
                            <div class="gp-preview-strip" x-show="uploadPreviews.length > 0" x-cloak>
                                <template x-for="(item, idx) in uploadPreviews" :key="idx">
                                    <div class="gp-preview-item">
                                        <template x-if="item.isImage">
                                            <img :src="item.url" :alt="item.name">
                                        </template>
                                        <template x-if="!item.isImage">
                                            <i class="bx bxs-file-pdf" style="font-size: 1.5rem; color: #e5b8a8;"></i>
                                        </template>
                                        <div style="min-width: 0;">
                                            <div style="font-size: 0.76rem; color: #f8efe6; max-width: 170px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;" x-text="item.name"></div>
                                            <div class="sm-muted sm-num" style="font-size: 0.69rem;" x-text="item.sizeLabel"></div>
                                        </div>
                                        <button type="button" class="sm-del-btn" @click="removeSelectedFile(idx)" aria-label="Remove file">
                                            <i class="bx bx-x"></i>
                                        </button>
                                    </div>
                                </template>
                            </div>

                            <div class="mt-3 pt-1">
                                <label class="sm-check-lbl">
                                    <input type="hidden" name="uploaded_to_crm" value="0">
                                    <input type="checkbox" name="uploaded_to_crm" value="1" :checked="activeRequest?.uploaded_to_crm">
                                    <span>Also uploaded to CRM (Services &rarr; Offers)</span>
                                </label>
                            </div>
                        </div>

                        <div class="sm-modal-foot">
                            <button type="button" class="sm-btn-ghost" @click="uploadModalOpen = false">Cancel</button>
                            <button type="submit" class="sm-btn-primary">Upload &amp; Mark Completed</button>
                        </div>
                    </form>
                </div>
            </div>
        </template>
    @endif

    {{-- =====================================================================
         MODAL 3: REQUEST REVISION (Admin / Operations Manager ONLY)
         ===================================================================== --}}
    @if ($canManage)
        <template x-teleport="body">
            <div
                id="requestRevisionModal"
                class="sm-modal-backdrop"
                x-show="revisionModalOpen"
                x-cloak
                x-transition.opacity.duration.150ms
                @click.self="revisionModalOpen = false"
                role="dialog"
                aria-modal="true"
                aria-labelledby="requestRevisionTitle"
            >
                <div class="sm-modal-panel" @click.stop>
                    <div class="sm-modal-head">
                        <div>
                            <h3 class="sm-modal-title" id="requestRevisionTitle">Request Revision</h3>
                            <p class="sm-modal-sub" x-text="revisionTarget?.service_name || ''"></p>
                        </div>
                        <button type="button" class="sm-modal-close" @click="revisionModalOpen = false" aria-label="Close">
                            <i class="bx bx-x"></i>
                        </button>
                    </div>

                    <form method="POST" :action="revisionTarget?.revision_url || '#'">
                        @csrf
                        <input type="hidden" name="return_status" value="{{ $statusFilter }}">

                        <div class="sm-modal-body">
                            <label class="sm-field-lbl" for="gp_revision_notes">What needs to be fixed?</label>
                            <textarea
                                id="gp_revision_notes"
                                name="revision_notes"
                                rows="3"
                                placeholder="e.g. Price should read 249 QAR, add Al Wakrah branch badge..."
                                class="form-control sm-control"
                                required
                            ></textarea>
                        </div>

                        <div class="sm-modal-foot">
                            <button type="button" class="sm-btn-ghost" @click="revisionModalOpen = false">Cancel</button>
                            <button type="submit" class="sm-btn-primary">Send Revision Request</button>
                        </div>
                    </form>
                </div>
            </div>
        </template>

        {{-- =====================================================================
             MODAL 4: EDIT REQUEST (Admin / Operations Manager ONLY)
             ===================================================================== --}}
        <template x-teleport="body">
            <div
                id="editGraphicRequestModal"
                class="sm-modal-backdrop"
                x-show="editModalOpen"
                x-cloak
                x-transition.opacity.duration.150ms
                @click.self="editModalOpen = false"
                role="dialog"
                aria-modal="true"
                aria-labelledby="editGraphicRequestTitle"
            >
                <div class="sm-modal-panel" @click.stop>
                    <div class="sm-modal-head">
                        <div>
                            <h3 class="sm-modal-title" id="editGraphicRequestTitle">Edit Graphic Request</h3>
                            <p class="sm-modal-sub">Update service, creative brief, platform, or deadline.</p>
                        </div>
                        <button type="button" class="sm-modal-close" @click="editModalOpen = false" aria-label="Close">
                            <i class="bx bx-x"></i>
                        </button>
                    </div>

                    <form method="POST" :action="editTarget?.update_url || '#'">
                        @csrf
                        @method('PATCH')
                        <input type="hidden" name="return_status" value="{{ $statusFilter }}">
                        <input type="hidden" name="timeframe_preset" value="custom">

                        <div class="sm-modal-body">
                            <div class="row g-3">
                                <div class="col-12">
                                    <label class="sm-field-lbl" for="gp_edit_service">Service</label>
                                    <input
                                        id="gp_edit_service"
                                        type="text"
                                        name="service_name"
                                        list="crmServicesDatalist"
                                        x-model="editForm.service_name"
                                        class="form-control sm-control"
                                        required
                                    >
                                </div>
                                <div class="col-12">
                                    <label class="sm-field-lbl" for="gp_edit_desc">Description</label>
                                    <textarea
                                        id="gp_edit_desc"
                                        name="description"
                                        rows="3"
                                        x-model="editForm.description"
                                        class="form-control sm-control"
                                        required
                                    ></textarea>
                                </div>
                                <div class="col-md-6">
                                    <label class="sm-field-lbl" for="gp_edit_due">Due Date &amp; Time (Qatar)</label>
                                    <input
                                        id="gp_edit_due"
                                        type="datetime-local"
                                        name="custom_due_at"
                                        x-model="editForm.due_input"
                                        class="form-control sm-control"
                                        required
                                    >
                                </div>
                                <div class="col-md-6">
                                    <label class="sm-field-lbl" for="gp_edit_platform">Platform</label>
                                    <select id="gp_edit_platform" name="platform" x-model="editForm.platform" class="form-select sm-control">
                                        @foreach ($graphicPlatforms as $pKey => $pLabel)
                                            <option value="{{ $pKey }}">{{ $pLabel }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>
                        </div>

                        <div class="sm-modal-foot">
                            <button type="button" class="sm-btn-ghost" @click="editModalOpen = false">Cancel</button>
                            <button type="submit" class="sm-btn-primary">Save Changes</button>
                        </div>
                    </form>
                </div>
            </div>
        </template>
    @endif

    {{-- =====================================================================
         MODAL 5: FULL-SIZE GRAPHIC LIGHTBOX PREVIEW
         ===================================================================== --}}
    <template x-teleport="body">
        <div
            id="graphicLightboxModal"
            class="sm-modal-backdrop"
            x-show="lightboxOpen"
            x-cloak
            x-transition.opacity.duration.150ms
            @click.self="lightboxOpen = false"
            role="dialog"
            aria-modal="true"
            aria-labelledby="graphicLightboxTitle"
        >
            <div class="gp-lightbox-panel" @click.stop>
                <div class="sm-modal-head">
                    <div>
                        <h3 class="sm-modal-title" id="graphicLightboxTitle" x-text="lightboxTitle"></h3>
                        <p class="sm-modal-sub" x-text="currentLightboxFile()?.name || ''"></p>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <a
                            :href="currentLightboxFile()?.downloadUrl || '#'"
                            class="sm-btn-ghost"
                            style="height: 34px; padding: 0 12px;"
                        >
                            <i class="bx bx-download"></i> Download
                        </a>
                        <button type="button" class="sm-modal-close" @click="lightboxOpen = false" aria-label="Close">
                            <i class="bx bx-x"></i>
                        </button>
                    </div>
                </div>

                <div class="gp-lightbox-stage">
                    <template x-if="currentLightboxFile()?.isImage">
                        <img :src="currentLightboxFile().url" :alt="currentLightboxFile().name">
                    </template>
                    <template x-if="currentLightboxFile() && !currentLightboxFile().isImage">
                        <div class="py-4">
                            <i class="bx bxs-file-pdf" style="font-size: 3.2rem; color: #e5b8a8;"></i>
                            <div class="mt-2" style="color: #f8efe6; font-weight: 500;" x-text="currentLightboxFile().name"></div>
                            <a :href="currentLightboxFile().url" target="_blank" rel="noopener" class="sm-btn-primary mt-3">
                                Open PDF in New Tab
                            </a>
                        </div>
                    </template>

                    <div class="d-flex justify-content-center flex-wrap gap-2 mt-3" x-show="lightboxFiles.length > 1">
                        <template x-for="(file, fIdx) in lightboxFiles" :key="fIdx">
                            <button
                                type="button"
                                class="sm-filter-pill"
                                :class="lightboxIndex === fIdx ? 'is-active' : ''"
                                @click="lightboxIndex = fIdx"
                                x-text="(fIdx + 1) + '. ' + file.name"
                            ></button>
                        </template>
                    </div>
                </div>
            </div>
        </div>
    </template>
</div>

<script>
function graphicPostsWorkspace(config) {
    return {
        nowQatarMs: config.nowQatarMs,
        requestsMap: config.requestsMap || {},
        requestModalOpen: config.canManage && config.initialModal === 'request',
        preset: config.initialPreset || '48h',
        customDue: config.initialCustomDue || '',

        uploadModalOpen: false,
        activeRequest: null,
        dragOver: false,
        selectedFiles: [],
        uploadPreviews: [],

        revisionModalOpen: false,
        revisionTarget: null,

        editModalOpen: false,
        editTarget: null,
        editForm: { service_name: '', description: '', due_input: '', platform: 'all' },

        lightboxOpen: false,
        lightboxTitle: '',
        lightboxFiles: [],
        lightboxIndex: 0,

        init() {
            if (config.canUpload && config.initialModal === 'complete' && config.initialRequestId && this.requestsMap[config.initialRequestId]) {
                this.openUploadModal(config.initialRequestId);
            }
        },

        closeAllModals() {
            this.requestModalOpen = false;
            this.uploadModalOpen = false;
            this.revisionModalOpen = false;
            this.editModalOpen = false;
            this.lightboxOpen = false;
        },

        openRequestModal() {
            this.requestModalOpen = true;
        },

        duePreviewText() {
            let targetDate = null;
            if (this.preset === 'custom') {
                if (!this.customDue) {
                    return 'Select a custom due date and time (Qatar time)';
                }
                targetDate = new Date(this.customDue);
            } else {
                const hours = this.preset === '24h' ? 24 : (this.preset === '72h' ? 72 : 48);
                targetDate = new Date(this.nowQatarMs + hours * 3600 * 1000);
            }

            if (isNaN(targetDate.getTime())) {
                return '';
            }

            try {
                const formatted = new Intl.DateTimeFormat('en-GB', {
                    timeZone: this.preset === 'custom' ? undefined : 'Asia/Qatar',
                    weekday: 'short',
                    day: 'numeric',
                    month: 'short',
                    year: 'numeric',
                    hour: 'numeric',
                    minute: '2-digit',
                    hour12: true,
                }).format(targetDate);
                return 'Due ' + formatted + ' QAT';
            } catch (e) {
                return 'Due ' + targetDate.toLocaleString();
            }
        },

        openUploadModal(id) {
            const req = this.requestsMap[id];
            if (!req) return;
            this.activeRequest = req;
            this.clearSelectedFiles();
            this.uploadModalOpen = true;
        },

        openRevisionModal(id) {
            const req = this.requestsMap[id];
            if (!req) return;
            this.revisionTarget = req;
            this.revisionModalOpen = true;
        },

        openEditModal(id) {
            const req = this.requestsMap[id];
            if (!req) return;
            this.editTarget = req;
            this.editForm = {
                service_name: req.service_name,
                description: req.description,
                due_input: req.due_input,
                platform: req.platform || 'all',
            };
            this.editModalOpen = true;
        },

        openLightbox(id, startIndex = 0) {
            const req = this.requestsMap[id];
            if (!req || !req.files || req.files.length === 0) return;
            this.lightboxTitle = req.service_name;
            this.lightboxFiles = req.files;
            this.lightboxIndex = startIndex;
            this.lightboxOpen = true;
        },

        currentLightboxFile() {
            return this.lightboxFiles[this.lightboxIndex] || null;
        },

        handleFileInputChange(event) {
            this.addFiles(Array.from(event.target.files || []));
        },

        handleFileDrop(event) {
            this.dragOver = false;
            this.addFiles(Array.from(event.dataTransfer?.files || []));
        },

        addFiles(newFiles) {
            if (!newFiles.length) return;
            this.selectedFiles = [...this.selectedFiles, ...newFiles].slice(0, 10);
            this.syncInputFiles();
        },

        removeSelectedFile(index) {
            this.selectedFiles.splice(index, 1);
            this.syncInputFiles();
        },

        clearSelectedFiles() {
            this.uploadPreviews.forEach((p) => {
                if (p.url) URL.revokeObjectURL(p.url);
            });
            this.selectedFiles = [];
            this.uploadPreviews = [];
            if (this.$refs.graphicFileInput) {
                this.$refs.graphicFileInput.value = '';
            }
        },

        syncInputFiles() {
            this.uploadPreviews.forEach((p) => {
                if (p.url) URL.revokeObjectURL(p.url);
            });

            if (typeof DataTransfer !== 'undefined' && this.$refs.graphicFileInput) {
                const dt = new DataTransfer();
                this.selectedFiles.forEach((f) => dt.items.add(f));
                this.$refs.graphicFileInput.files = dt.files;
            }

            this.uploadPreviews = this.selectedFiles.map((file) => {
                const isImage = (file.type || '').startsWith('image/') || /\.(jpe?g|png|webp)$/i.test(file.name);
                const kb = file.size / 1024;
                const sizeLabel = kb >= 1024 ? (kb / 1024).toFixed(1) + ' MB' : Math.max(1, Math.round(kb)) + ' KB';
                return {
                    name: file.name,
                    sizeLabel,
                    isImage,
                    url: isImage ? URL.createObjectURL(file) : null,
                };
            });
        },
    };
}
</script>

@include('kpi.social-media.partials._styles')
@endsection
