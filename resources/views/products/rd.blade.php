@extends('layouts.app')
@section('title', 'R&D & Sourcing — Products')

@php
    $canEditProducts = auth()->check() && auth()->user()->canEdit('products');
    $bottleStatuses = \App\Models\ProductRdItem::BOTTLE_STATUSES;
    $stickerUnlockedStatuses = \App\Models\ProductRdItem::STICKER_UNLOCKED_STATUSES;
    $secondaryPackagingStatuses = \App\Models\ProductRdItem::SECONDARY_PACKAGING_STATUSES;
    $sampleStatuses = \App\Models\ProductRdSample::STATUSES;
    $sampleVerdicts = \App\Models\ProductRdSample::VERDICTS;
@endphp

@section('content')
    <div class="laleen-rd-flat-wrap">
        @include('products._subnav', ['activeTab' => 'rd'])

        {{-- ================= SECTION 1: REGIONAL SKU & PACKAGING BASELINE ================= --}}
        <section class="mb-5">
            <h6 class="laleen-rd-sec-title mb-2">1. Regional SKU &amp; Packaging Baseline</h6>

            @if ($canEditProducts)
                <form method="POST" action="{{ route('products.rd.items.store') }}" enctype="multipart/form-data" id="rdInlineAddRowForm" class="laleen-rd-inline-bar d-none no-print mb-2">
                    @csrf
                    <input type="text" name="name" class="laleen-rd-flat-input" style="width: 155px;" placeholder="Product name" required>
                    <select name="market" class="laleen-rd-flat-select" style="width: 138px;" aria-label="Market">
                        <option value="both">Qatar &amp; Pakistan</option>
                        <option value="qatar">Qatar only</option>
                        <option value="pakistan">Pakistan only</option>
                    </select>
                    <input type="text" name="volume" class="laleen-rd-flat-input" style="width: 84px;" placeholder="e.g. 250 ml" value="250 ml" aria-label="Volume">
                    <span class="laleen-rd-inline-pair">
                        <span class="laleen-rd-inline-label">Bottle</span>
                        <select name="bottle_status" class="laleen-rd-flat-select" aria-label="Bottle status">
                            @foreach ($bottleStatuses as $val => $label)
                                <option value="{{ $val }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </span>
                    <span class="laleen-rd-inline-pair">
                        <span class="laleen-rd-inline-label">Outer Box</span>
                        <select name="outer_box_status" class="laleen-rd-flat-select" aria-label="Outer Box status">
                            @foreach ($secondaryPackagingStatuses as $val => $label)
                                <option value="{{ $val }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </span>
                    <span class="laleen-rd-inline-pair">
                        <span class="laleen-rd-inline-label">Thank You Card</span>
                        <select name="thank_you_card_status" class="laleen-rd-flat-select" aria-label="Thank You Card status">
                            @foreach ($secondaryPackagingStatuses as $val => $label)
                                <option value="{{ $val }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </span>
                    <label class="laleen-rd-add-file-trigger" title="Attach optional sticker design (PDF, PNG, JPG, WEBP, SVG)">
                        <span data-add-row-file-label="sticker" data-default-label="↑ Sticker (optional)">&uarr; Sticker (optional)</span>
                        <input type="file" name="sticker_design" accept=".pdf,.png,.jpg,.jpeg,.webp,.svg" class="d-none" data-add-row-file-input="sticker">
                    </label>
                    <label class="laleen-rd-add-file-trigger" title="Attach optional thank you card design (PDF, PNG, JPG, WEBP, SVG)">
                        <span data-add-row-file-label="thank_you_card" data-default-label="↑ Thank You Card (optional)">&uarr; Thank You Card (optional)</span>
                        <input type="file" name="thank_you_card_design" accept=".pdf,.png,.jpg,.jpeg,.webp,.svg" class="d-none" data-add-row-file-input="thank_you_card">
                    </label>
                    <button type="submit" class="laleen-rd-action-link is-primary">Save</button>
                    <button type="button" class="laleen-rd-action-link" id="rdCancelAddRowBtn">Cancel</button>
                </form>
            @endif

            <div class="table-responsive">
                <table class="laleen-rd-flat-table" id="rdRegionalTable">
                    <thead>
                        <tr>
                            <th style="width: 13%;">Product</th>
                            <th style="width: 8%;">Market</th>
                            <th style="width: 8%;">Volume</th>
                            <th style="width: 11%;">Bottle</th>
                            <th style="width: 22%;">Sticker</th>
                            <th style="width: 13%;">Outer Box</th>
                            <th style="width: 22%;">Thank You Card</th>
                            @if ($canEditProducts)
                                <th class="text-end no-print" style="width: 3%; padding-right: 0;"></th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($regionalRows as $row)
                            <tr data-regional-row="{{ $row['row_key'] }}"
                                data-item-id="{{ $row['item_id'] }}"
                                data-market="{{ $row['market'] }}"
                                data-product-name="{{ $row['product'] }}"
                                data-market-label="{{ $row['market_label'] }}">
                                <td class="laleen-rd-strong">{{ $row['product'] }}</td>
                                <td class="laleen-rd-plain">{{ $row['market_label'] }}</td>
                                <td>
                                    @if ($canEditProducts)
                                        <input type="text"
                                               class="laleen-rd-flat-input"
                                               style="width: 78px;"
                                               value="{{ $row['volume'] }}"
                                               data-pkg-volume
                                               aria-label="{{ $row['product'] }} {{ $row['market_label'] }} volume">
                                    @else
                                        <span class="laleen-rd-plain">{{ $row['volume'] }}</span>
                                    @endif
                                </td>
                                <td>
                                    @if ($canEditProducts)
                                        <select class="laleen-rd-flat-select"
                                                data-pkg-bottle-status
                                                aria-label="{{ $row['product'] }} {{ $row['market_label'] }} bottle status">
                                            @foreach ($bottleStatuses as $val => $label)
                                                <option value="{{ $val }}" {{ $row['bottle_status'] === $val ? 'selected' : '' }}>
                                                    {{ $label }}
                                                </option>
                                            @endforeach
                                        </select>
                                    @else
                                        <span class="laleen-rd-plain">{{ $row['bottle_status_label'] }}</span>
                                    @endif
                                </td>
                                <td>
                                    <div class="laleen-rd-status-line" data-pkg-sticker-cell>
                                        @if ($row['is_sticker_blocked'])
                                            <span class="laleen-rd-blocked" data-sticker-locked>Blocked by Bottle</span>
                                        @elseif ($canEditProducts)
                                            <select class="laleen-rd-flat-select"
                                                    data-pkg-sticker-status
                                                    aria-label="{{ $row['product'] }} {{ $row['market_label'] }} sticker status">
                                                @foreach ($stickerUnlockedStatuses as $val => $label)
                                                    <option value="{{ $val }}" {{ $row['sticker_status'] === $val ? 'selected' : '' }}>
                                                        {{ $label }}
                                                    </option>
                                                @endforeach
                                            </select>
                                        @else
                                            <span class="laleen-rd-plain">{{ $row['sticker_status_label'] }}</span>
                                        @endif
                                    </div>
                                    @include('products._design_slot', [
                                        'design' => $row['designs']['sticker'],
                                        'canEditProducts' => $canEditProducts,
                                        'productName' => $row['product'],
                                        'marketLabel' => $row['market_label'],
                                    ])
                                </td>
                                <td>
                                    @if ($canEditProducts)
                                        <select class="laleen-rd-flat-select"
                                                data-pkg-outer-box-status
                                                aria-label="{{ $row['product'] }} {{ $row['market_label'] }} outer box status">
                                            @foreach ($secondaryPackagingStatuses as $val => $label)
                                                <option value="{{ $val }}" {{ $row['outer_box_status'] === $val ? 'selected' : '' }}>
                                                    {{ $label }}
                                                </option>
                                            @endforeach
                                        </select>
                                    @else
                                        <span class="laleen-rd-plain">{{ $row['outer_box_status_label'] }}</span>
                                    @endif
                                </td>
                                <td>
                                    <div class="laleen-rd-status-line">
                                        @if ($canEditProducts)
                                            <select class="laleen-rd-flat-select"
                                                    data-pkg-thank-you-card-status
                                                    aria-label="{{ $row['product'] }} {{ $row['market_label'] }} thank you card status">
                                                @foreach ($secondaryPackagingStatuses as $val => $label)
                                                    <option value="{{ $val }}" {{ $row['thank_you_card_status'] === $val ? 'selected' : '' }}>
                                                        {{ $label }}
                                                    </option>
                                                @endforeach
                                            </select>
                                        @else
                                            <span class="laleen-rd-plain">{{ $row['thank_you_card_status_label'] }}</span>
                                        @endif
                                    </div>
                                    @include('products._design_slot', [
                                        'design' => $row['designs']['thank_you_card'],
                                        'canEditProducts' => $canEditProducts,
                                        'productName' => $row['product'],
                                        'marketLabel' => $row['market_label'],
                                    ])
                                </td>
                                @if ($canEditProducts)
                                    <td class="text-end no-print" style="padding-right: 0;">
                                        <button type="button"
                                                class="laleen-rd-row-del-btn"
                                                data-ask-row-del
                                                title="Delete {{ $row['product'] }} ({{ $row['market_label'] }})"
                                                aria-label="Delete {{ $row['product'] }} {{ $row['market_label'] }} row">
                                            <svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                <path d="M2.5 4h11M5.5 4V2.75A.75.75 0 0 1 6.25 2h3.5a.75.75 0 0 1 .75.75V4m1.5 0v9.25a1.25 1.25 0 0 1-1.25 1.25h-5.5A1.25 1.25 0 0 1 4 13.25V4h8Z"/>
                                            </svg>
                                        </button>
                                        <span class="laleen-rd-inline-confirm d-none" data-row-del-confirm-wrap>
                                            <button type="button"
                                                    class="laleen-rd-confirm-link"
                                                    data-confirm-regional-del
                                                    data-delete-url="{{ route('products.rd.items.regional.destroy', ['item' => $row['item_id'], 'market' => $row['market']]) }}">
                                                Delete
                                            </button>
                                            <button type="button" class="laleen-rd-cancel-link" data-cancel-row-del aria-label="Cancel">&times;</button>
                                        </span>
                                    </td>
                                @endif
                            </tr>
                        @empty
                            <tr data-empty-regional>
                                <td colspan="{{ $canEditProducts ? 8 : 7 }}" class="laleen-rd-blocked">No regional rows tracked.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        {{-- ================= SECTION 2: SUPPLIER SAMPLE EVALUATION ================= --}}
        <section class="mb-4">
            <h6 class="laleen-rd-sec-title mb-2" id="rdSampleSectionHeading">
                2. Supplier Sample Evaluation{{ $supplierHeading !== '' ? " ({$supplierHeading})" : '' }}
            </h6>

            @if ($canEditProducts)
                <form method="POST" action="{{ route('products.rd.suppliers.store') }}" id="rdInlineAddSupplierForm" class="laleen-rd-inline-bar d-none no-print mb-2">
                    @csrf
                    <input type="text" name="name" class="laleen-rd-flat-input" style="width: 210px;" placeholder="Supplier / lab name" required>
                    <input type="text" name="country" class="laleen-rd-flat-input" style="width: 140px;" placeholder="Country (optional)">
                    <button type="submit" class="laleen-rd-action-link is-primary">Save</button>
                    <button type="button" class="laleen-rd-action-link" id="rdCancelAddSupplierBtn">Cancel</button>
                </form>
            @endif

            <div class="table-responsive">
                <table class="laleen-rd-flat-table" id="rdSamplesTable">
                    <thead>
                        <tr>
                            <th>Product</th>
                            <th>Supplier</th>
                            <th>Sample Status</th>
                            <th>Smell</th>
                            <th>Cost</th>
                            <th>Texture</th>
                            <th>Results</th>
                            <th>Concept Clear</th>
                            <th>Verdict</th>
                            @if ($canEditProducts)
                                <th class="text-end no-print" style="width: 36px; padding-right: 0;"></th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($sampleRows as $sRow)
                            <tr data-sample-row="{{ $sRow['id'] }}"
                                data-sample-id="{{ $sRow['id'] }}"
                                data-supplier-name="{{ $sRow['supplier'] }}">
                                <td class="laleen-rd-strong">{{ $sRow['product'] }}</td>
                                <td class="laleen-rd-plain">{{ $sRow['supplier'] }}</td>

                                {{-- Sample Status --}}
                                <td>
                                    @if ($canEditProducts)
                                        <select class="laleen-rd-flat-select"
                                                data-sample-field="status"
                                                aria-label="{{ $sRow['product'] }} {{ $sRow['supplier'] }} sample status">
                                            @foreach ($sampleStatuses as $val => $label)
                                                <option value="{{ $val }}" {{ $sRow['status'] === $val ? 'selected' : '' }}>
                                                    {{ $label }}
                                                </option>
                                            @endforeach
                                        </select>
                                    @else
                                        <span class="laleen-rd-plain">{{ $sRow['status_label'] }}</span>
                                    @endif
                                </td>

                                {{-- Smell (1 or 5) --}}
                                <td>
                                    @if ($canEditProducts)
                                        <select class="laleen-rd-flat-select is-score"
                                                data-sample-field="score_smell"
                                                aria-label="{{ $sRow['product'] }} {{ $sRow['supplier'] }} smell">
                                            <option value="">—</option>
                                            @foreach ([1, 5] as $n)
                                                <option value="{{ $n }}" {{ (int) ($sRow['score_smell'] ?? 0) === $n ? 'selected' : '' }}>{{ $n }}</option>
                                            @endforeach
                                        </select>
                                    @else
                                        <span class="laleen-rd-plain">{{ $sRow['score_smell'] ?? '—' }}</span>
                                    @endif
                                </td>

                                {{-- Cost (1, 5, or short text/quote) --}}
                                <td>
                                    @if ($canEditProducts)
                                        <input type="text"
                                               class="laleen-rd-flat-input"
                                               style="width: 82px;"
                                               placeholder="—"
                                               value="{{ $sRow['cost_display'] }}"
                                               data-sample-cost
                                               aria-label="{{ $sRow['product'] }} {{ $sRow['supplier'] }} cost">
                                    @else
                                        <span class="laleen-rd-plain">{{ $sRow['cost_display'] !== '' ? $sRow['cost_display'] : '—' }}</span>
                                    @endif
                                </td>

                                {{-- Texture (1 or 5) --}}
                                <td>
                                    @if ($canEditProducts)
                                        <select class="laleen-rd-flat-select is-score"
                                                data-sample-field="score_texture"
                                                aria-label="{{ $sRow['product'] }} {{ $sRow['supplier'] }} texture">
                                            <option value="">—</option>
                                            @foreach ([1, 5] as $n)
                                                <option value="{{ $n }}" {{ (int) ($sRow['score_texture'] ?? 0) === $n ? 'selected' : '' }}>{{ $n }}</option>
                                            @endforeach
                                        </select>
                                    @else
                                        <span class="laleen-rd-plain">{{ $sRow['score_texture'] ?? '—' }}</span>
                                    @endif
                                </td>

                                {{-- Results (1 or 5) --}}
                                <td>
                                    @if ($canEditProducts)
                                        <select class="laleen-rd-flat-select is-score"
                                                data-sample-field="score_results"
                                                aria-label="{{ $sRow['product'] }} {{ $sRow['supplier'] }} results">
                                            <option value="">—</option>
                                            @foreach ([1, 5] as $n)
                                                <option value="{{ $n }}" {{ (int) ($sRow['score_results'] ?? 0) === $n ? 'selected' : '' }}>{{ $n }}</option>
                                            @endforeach
                                        </select>
                                    @else
                                        <span class="laleen-rd-plain">{{ $sRow['score_results'] ?? '—' }}</span>
                                    @endif
                                </td>

                                {{-- Concept Clear (1 or 5) --}}
                                <td>
                                    @if ($canEditProducts)
                                        <select class="laleen-rd-flat-select is-score"
                                                data-sample-field="score_concept_clear"
                                                aria-label="{{ $sRow['product'] }} {{ $sRow['supplier'] }} concept clear">
                                            <option value="">—</option>
                                            @foreach ([1, 5] as $n)
                                                <option value="{{ $n }}" {{ (int) ($sRow['score_concept_clear'] ?? 0) === $n ? 'selected' : '' }}>{{ $n }}</option>
                                            @endforeach
                                        </select>
                                    @else
                                        <span class="laleen-rd-plain">{{ $sRow['score_concept_clear'] ?? '—' }}</span>
                                    @endif
                                </td>

                                {{-- Verdict --}}
                                <td>
                                    @if ($canEditProducts)
                                        <select class="laleen-rd-flat-select"
                                                data-sample-field="verdict"
                                                aria-label="{{ $sRow['product'] }} {{ $sRow['supplier'] }} verdict">
                                            @foreach ($sampleVerdicts as $val => $label)
                                                <option value="{{ $val }}" {{ $sRow['verdict'] === $val ? 'selected' : '' }}>
                                                    {{ $label }}
                                                </option>
                                            @endforeach
                                        </select>
                                    @else
                                        <span class="laleen-rd-plain">{{ $sRow['verdict_label'] }}</span>
                                    @endif
                                </td>

                                {{-- Per-Row Delete --}}
                                @if ($canEditProducts)
                                    <td class="text-end no-print" style="padding-right: 0;">
                                        <button type="button"
                                                class="laleen-rd-row-del-btn"
                                                data-ask-row-del
                                                title="Delete {{ $sRow['product'] }} ({{ $sRow['supplier'] }})"
                                                aria-label="Delete {{ $sRow['product'] }} {{ $sRow['supplier'] }} sample row">
                                            <svg width="14" height="14" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                <path d="M2.5 4h11M5.5 4V2.75A.75.75 0 0 1 6.25 2h3.5a.75.75 0 0 1 .75.75V4m1.5 0v9.25a1.25 1.25 0 0 1-1.25 1.25h-5.5A1.25 1.25 0 0 1 4 13.25V4h8Z"/>
                                            </svg>
                                        </button>
                                        <span class="laleen-rd-inline-confirm d-none" data-row-del-confirm-wrap>
                                            <button type="button"
                                                    class="laleen-rd-confirm-link"
                                                    data-confirm-sample-del
                                                    data-delete-url="{{ route('products.rd.samples.destroy', $sRow['id']) }}">
                                                Delete
                                            </button>
                                            <button type="button" class="laleen-rd-cancel-link" data-cancel-row-del aria-label="Cancel">&times;</button>
                                        </span>
                                    </td>
                                @endif
                            </tr>
                        @empty
                            <tr data-empty-samples>
                                <td colspan="{{ $canEditProducts ? 10 : 9 }}" class="laleen-rd-blocked">No supplier samples tracked.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    {{-- SHARED DARK-LUXURY DESIGN PREVIEW MODAL (Sticker & Thank You Card — Viewers & Editors) --}}
    <div id="rdDesignPreviewModal" class="laleen-rd-modal-backdrop d-none no-print" role="dialog" aria-modal="true" aria-labelledby="rdPreviewFileName">
        <div class="laleen-rd-modal-dialog">
            <div class="laleen-rd-modal-head">
                <div style="min-width: 0;">
                    <div class="laleen-rd-modal-eyebrow" id="rdPreviewContext"></div>
                    <h6 class="laleen-rd-modal-title mb-0" id="rdPreviewFileName">Packaging Design</h6>
                </div>
                <button type="button" class="laleen-rd-modal-close" id="rdPreviewCloseBtn" aria-label="Close preview">&times;</button>
            </div>
            <div class="laleen-rd-modal-body">
                <div id="rdPreviewImageWrap" class="laleen-rd-preview-stage d-none">
                    <img id="rdPreviewImageEl" src="" alt="Design Preview" class="laleen-rd-preview-img">
                </div>
                <div id="rdPreviewPdfWrap" class="d-none">
                    <iframe id="rdPreviewPdfFrame" src="about:blank" title="Design PDF Preview" class="laleen-rd-preview-pdf"></iframe>
                </div>
            </div>
            <div class="laleen-rd-modal-foot">
                <a href="#" target="_blank" rel="noopener" id="rdPreviewNewTabBtn" class="laleen-rd-modal-btn-ghost">Open in New Tab &nearr;</a>
                <a href="#" id="rdPreviewDownloadBtn" class="laleen-rd-modal-btn-primary">Download</a>
            </div>
        </div>
    </div>

    <div id="rdToast" class="laleen-rd-toast no-print" role="alert" aria-live="polite"></div>

    <style>
        .laleen-rd-flat-wrap {
            max-width: 1200px;
        }

        .laleen-rd-sec-title {
            font-size: 0.9rem;
            font-weight: 600;
            color: #f8efe6;
            letter-spacing: 0.01em;
        }

        .laleen-rd-flat-table {
            width: 100%;
            border-collapse: collapse;
        }

        .laleen-rd-flat-table thead th {
            text-align: left;
            font-size: 0.76rem;
            font-weight: 500;
            color: #9e8981;
            padding: 10px 14px 10px 0;
            border-bottom: 1px solid rgba(255, 255, 255, 0.12);
            white-space: nowrap;
        }

        .laleen-rd-flat-table tbody tr {
            transition: opacity 0.18s ease, transform 0.18s ease;
        }

        .laleen-rd-flat-table tbody tr.is-removing {
            opacity: 0;
            transform: translateX(6px);
            pointer-events: none;
        }

        .laleen-rd-flat-table tbody td {
            text-align: left;
            font-size: 0.85rem;
            color: #f8efe6;
            padding: 12px 14px 12px 0;
            border-bottom: 1px solid rgba(255, 255, 255, 0.10);
            vertical-align: middle;
            white-space: nowrap;
        }

        #rdRegionalTable tbody td {
            vertical-align: top;
            padding: 13px 12px 13px 0;
            line-height: 24px;
        }

        .laleen-rd-status-line {
            min-height: 24px;
            display: flex;
            align-items: center;
        }

        .laleen-rd-design-slot {
            margin-top: 6px;
            line-height: 1.2;
        }

        .laleen-rd-inline-pair {
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }

        .laleen-rd-inline-label {
            font-size: 0.72rem;
            font-weight: 500;
            color: #9e8981;
            white-space: nowrap;
        }

        .laleen-rd-strong {
            font-weight: 500;
            color: #f8efe6;
        }

        .laleen-rd-plain {
            color: #d8c7c0;
        }

        .laleen-rd-blocked {
            color: #8a756e;
            font-size: 0.84rem;
        }

        /* Clean flat inline inputs & selects */
        .laleen-rd-flat-input,
        .laleen-rd-flat-select {
            background: transparent;
            border: none;
            border-bottom: 1px solid transparent;
            color: #f8efe6;
            font-size: 0.85rem;
            padding: 2px 4px 2px 0;
            outline: none;
            transition: border-color 0.15s ease, color 0.15s ease;
        }

        .laleen-rd-flat-select {
            cursor: pointer;
            padding-right: 14px;
        }

        .laleen-rd-flat-select.is-score {
            min-width: 48px;
        }

        .laleen-rd-flat-input:hover,
        .laleen-rd-flat-select:hover {
            border-bottom-color: rgba(255, 255, 255, 0.22);
        }

        .laleen-rd-flat-input:focus,
        .laleen-rd-flat-select:focus {
            border-bottom-color: #e5b8a8;
        }

        .laleen-rd-flat-input::placeholder {
            color: #8a756e;
        }

        .laleen-rd-flat-select option {
            background-color: #191115;
            color: #f8efe6;
        }

        /* Minimalist Far-Right Per-Row Trash Button & Lightweight Inline Confirm */
        .laleen-rd-row-del-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            background: transparent;
            border: none;
            padding: 3px 4px;
            color: #d8c7c0;
            opacity: 0.4;
            cursor: pointer;
            transition: opacity 0.15s ease, color 0.15s ease;
        }

        .laleen-rd-row-del-btn:hover {
            opacity: 1;
            color: #fb7185;
        }

        .laleen-rd-inline-confirm {
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }

        .laleen-rd-confirm-link {
            background: transparent;
            border: none;
            padding: 0;
            font-size: 0.76rem;
            font-weight: 500;
            color: #fb7185;
            cursor: pointer;
        }

        .laleen-rd-confirm-link:hover {
            text-decoration: underline;
        }

        .laleen-rd-cancel-link {
            background: transparent;
            border: none;
            padding: 0 2px;
            font-size: 0.92rem;
            line-height: 1;
            color: #9e8981;
            cursor: pointer;
        }

        .laleen-rd-cancel-link:hover {
            color: #f8efe6;
        }

        /* Inline quiet add bar (zero modals, zero drawers) */
        .laleen-rd-inline-bar {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 14px;
            padding: 10px 0;
            border-bottom: 1px solid rgba(255, 255, 255, 0.10);
        }

        .laleen-rd-action-link {
            background: transparent;
            border: none;
            padding: 2px 4px;
            font-size: 0.8rem;
            font-weight: 500;
            color: #9e8981;
            cursor: pointer;
        }

        .laleen-rd-action-link:hover {
            color: #f8efe6;
        }

        .laleen-rd-action-link.is-primary {
            color: #e5b8a8;
            font-weight: 600;
        }

        /* Minimalist Sticker Design Controls & Preview Chip */
        .laleen-rd-add-file-trigger {
            display: inline-flex;
            align-items: center;
            max-width: 175px;
            padding: 3px 10px;
            border-radius: 8px;
            border: 1px dashed rgba(229, 184, 168, 0.28);
            background: rgba(255, 255, 255, 0.02);
            color: #b8a29a;
            font-size: 0.78rem;
            font-weight: 500;
            cursor: pointer;
            margin: 0;
            transition: border-color 0.15s ease, color 0.15s ease;
        }

        .laleen-rd-add-file-trigger:hover {
            border-color: #e5b8a8;
            color: #f8efe6;
        }

        .laleen-rd-add-file-trigger span {
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        .laleen-rd-upload-btn {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 2px 8px;
            border-radius: 7px;
            border: 1px solid rgba(229, 184, 168, 0.22);
            background: rgba(255, 255, 255, 0.02);
            color: #e5b8a8;
            font-size: 0.74rem;
            font-weight: 500;
            cursor: pointer;
            appearance: none;
            -webkit-appearance: none;
            transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease;
        }

        .laleen-rd-upload-btn:hover:not(:disabled) {
            background: rgba(229, 184, 168, 0.10);
            border-color: rgba(229, 184, 168, 0.42);
            color: #f8efe6;
        }

        .laleen-rd-upload-btn:disabled {
            opacity: 0.55;
            cursor: wait;
        }

        .laleen-rd-uploading-state {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 0.78rem;
            color: #e5b8a8;
        }

        .laleen-rd-design-wrap {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            max-width: 100%;
        }

        .laleen-rd-design-chip {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            max-width: 174px;
            padding: 2px 8px 2px 4px;
            border-radius: 7px;
            border: 1px solid rgba(229, 184, 168, 0.20);
            background: rgba(255, 255, 255, 0.03);
            color: #f8efe6;
            font-size: 0.74rem;
            font-weight: 500;
            cursor: pointer;
            appearance: none;
            -webkit-appearance: none;
            transition: background-color 0.15s ease, border-color 0.15s ease;
        }

        .laleen-rd-design-chip:hover {
            background: rgba(229, 184, 168, 0.10);
            border-color: rgba(229, 184, 168, 0.42);
        }

        .laleen-rd-design-thumb {
            width: 20px;
            height: 20px;
            border-radius: 4px;
            object-fit: cover;
            flex-shrink: 0;
            background: rgba(255, 255, 255, 0.06);
            border: 1px solid rgba(255, 255, 255, 0.10);
        }

        .laleen-rd-pdf-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            height: 18px;
            padding: 0 5px;
            border-radius: 4px;
            background: rgba(229, 184, 168, 0.14);
            color: #e5b8a8;
            font-size: 0.62rem;
            font-weight: 700;
            letter-spacing: 0.05em;
            flex-shrink: 0;
        }

        .laleen-rd-design-name {
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            max-width: 112px;
        }

        .laleen-rd-design-actions {
            display: inline-flex;
            align-items: center;
            gap: 2px;
        }

        .laleen-rd-design-icon-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 22px;
            height: 22px;
            border-radius: 6px;
            border: none;
            background: transparent;
            color: #9e8981;
            font-size: 0.86rem;
            line-height: 1;
            cursor: pointer;
            appearance: none;
            -webkit-appearance: none;
            transition: color 0.15s ease, background-color 0.15s ease;
        }

        .laleen-rd-design-icon-btn:hover {
            color: #f8efe6;
            background: rgba(255, 255, 255, 0.06);
        }

        .laleen-rd-design-icon-btn.is-danger:hover {
            color: #fb7185;
            background: rgba(251, 113, 133, 0.10);
        }

        /* Dark-Luxury Sticker Preview Modal */
        .laleen-rd-modal-backdrop {
            position: fixed;
            inset: 0;
            z-index: 2060;
            background: rgba(9, 5, 7, 0.80);
            backdrop-filter: blur(5px);
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 16px;
        }

        .laleen-rd-modal-dialog {
            width: min(820px, calc(100vw - 28px));
            max-height: 90vh;
            display: flex;
            flex-direction: column;
            border-radius: 16px;
            border: 1px solid rgba(229, 184, 168, 0.24);
            background: linear-gradient(180deg, #22151a 0%, #140d10 100%);
            box-shadow: 0 24px 60px rgba(0, 0, 0, 0.65);
            overflow: hidden;
        }

        .laleen-rd-modal-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 16px 20px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.08);
        }

        .laleen-rd-modal-eyebrow {
            font-size: 0.72rem;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            color: #9e8981;
            margin-bottom: 2px;
        }

        .laleen-rd-modal-title {
            font-size: 0.94rem;
            font-weight: 600;
            color: #f8efe6;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        .laleen-rd-modal-close {
            width: 32px;
            height: 32px;
            border-radius: 8px;
            border: 1px solid rgba(229, 184, 168, 0.20);
            background: rgba(255, 255, 255, 0.03);
            color: #f8efe6;
            font-size: 1.2rem;
            line-height: 1;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            cursor: pointer;
            transition: background-color 0.15s ease;
        }

        .laleen-rd-modal-close:hover {
            background: rgba(229, 184, 168, 0.14);
        }

        .laleen-rd-modal-body {
            padding: 18px 20px;
            overflow-y: auto;
            flex: 1 1 auto;
        }

        .laleen-rd-preview-stage {
            display: flex;
            align-items: center;
            justify-content: center;
            min-height: 280px;
            padding: 16px;
            border-radius: 12px;
            border: 1px solid rgba(255, 255, 255, 0.07);
            background: radial-gradient(circle at center, rgba(255, 255, 255, 0.045), rgba(14, 9, 12, 0.92));
        }

        .laleen-rd-preview-img {
            max-width: 100%;
            max-height: 62vh;
            border-radius: 8px;
            object-fit: contain;
        }

        .laleen-rd-preview-pdf {
            width: 100%;
            height: 64vh;
            border: 1px solid rgba(255, 255, 255, 0.08);
            border-radius: 10px;
            background: #120b0e;
        }

        .laleen-rd-modal-foot {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 10px;
            padding: 14px 20px;
            border-top: 1px solid rgba(255, 255, 255, 0.08);
        }

        .laleen-rd-modal-btn-ghost {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            height: 36px;
            padding: 0 14px;
            border-radius: 9px;
            border: 1px solid rgba(229, 184, 168, 0.24);
            background: rgba(255, 255, 255, 0.025);
            color: #e5b8a8 !important;
            font-size: 0.82rem;
            font-weight: 600;
            text-decoration: none !important;
            transition: background-color 0.15s ease, color 0.15s ease;
        }

        .laleen-rd-modal-btn-ghost:hover {
            background: rgba(229, 184, 168, 0.12);
            color: #f8efe6 !important;
        }

        .laleen-rd-modal-btn-primary {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            height: 36px;
            padding: 0 16px;
            border-radius: 9px;
            border: none;
            background: linear-gradient(135deg, #df998d 0%, #c67b6f 100%);
            color: #160f13 !important;
            font-size: 0.82rem;
            font-weight: 600;
            text-decoration: none !important;
            transition: filter 0.15s ease;
        }

        .laleen-rd-modal-btn-primary:hover {
            filter: brightness(1.06);
        }

        .laleen-rd-toast {
            position: fixed;
            right: 20px;
            bottom: 20px;
            z-index: 2100;
            max-width: 360px;
            padding: 10px 14px;
            border-radius: 10px;
            background: #1b1115;
            border: 1px solid rgba(251, 113, 133, 0.45);
            color: #fda4af;
            font-size: 0.8rem;
            box-shadow: 0 12px 30px rgba(0, 0, 0, 0.5);
            opacity: 0;
            transform: translateY(8px);
            pointer-events: none;
            transition: opacity 0.18s ease, transform 0.18s ease;
        }

        .laleen-rd-toast.is-visible {
            opacity: 1;
            transform: translateY(0);
        }

        @media print {
            .no-print {
                display: none !important;
            }
            .laleen-rd-sec-title,
            .laleen-rd-flat-table thead th,
            .laleen-rd-flat-table tbody td,
            .laleen-rd-flat-input,
            .laleen-rd-flat-select,
            .laleen-rd-strong,
            .laleen-rd-plain,
            .laleen-rd-blocked {
                color: #111111 !important;
                background: #ffffff !important;
            }
            .laleen-rd-flat-table thead th,
            .laleen-rd-flat-table tbody td {
                border-bottom: 1px solid #cccccc !important;
            }
        }
    </style>
@endsection

@section('scripts')
<script>
(function () {
    const CAN_EDIT = @json($canEditProducts);
    const CSRF_TOKEN = @json(csrf_token());
    const STICKER_UNLOCKED_OPTIONS = @json($stickerUnlockedStatuses);
    const PKG_URL_TEMPLATE = @json(route('products.rd.items.packaging-status', ['item' => '__ID__']));
    const SAMPLE_URL_TEMPLATE = @json(route('products.rd.samples.update', ['sample' => '__ID__']));

    function escapeHtml(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    let saveFadeTimer = null;
    function flashSaved(label = 'Saved', isError = false) {
        const el = document.getElementById('rdSaveIndicator');
        if (!el) return;
        el.textContent = label;
        el.style.color = isError ? '#fb7185' : '#b8a29a';
        el.classList.add('is-visible');
        clearTimeout(saveFadeTimer);
        saveFadeTimer = setTimeout(() => {
            el.classList.remove('is-visible');
        }, 1800);
    }

    let toastTimer = null;
    function showErrorToast(message) {
        const el = document.getElementById('rdToast');
        if (!el || !message) return;
        el.textContent = message;
        el.classList.add('is-visible');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => {
            el.classList.remove('is-visible');
        }, 3800);
    }

    const ALLOWED_DESIGN_EXTS = ['pdf', 'png', 'jpg', 'jpeg', 'webp', 'svg'];
    const MAX_DESIGN_BYTES = 20 * 1024 * 1024;

    document.addEventListener('DOMContentLoaded', () => {
        // Shared dark-luxury Design Preview Modal (active for both viewers & editors)
        const previewModal = document.getElementById('rdDesignPreviewModal');
        const previewContext = document.getElementById('rdPreviewContext');
        const previewFileName = document.getElementById('rdPreviewFileName');
        const previewImageWrap = document.getElementById('rdPreviewImageWrap');
        const previewImageEl = document.getElementById('rdPreviewImageEl');
        const previewPdfWrap = document.getElementById('rdPreviewPdfWrap');
        const previewPdfFrame = document.getElementById('rdPreviewPdfFrame');
        const previewNewTabBtn = document.getElementById('rdPreviewNewTabBtn');
        const previewDownloadBtn = document.getElementById('rdPreviewDownloadBtn');
        const previewCloseBtn = document.getElementById('rdPreviewCloseBtn');
        const rdToastEl = document.getElementById('rdToast');
        const regionalTable = document.getElementById('rdRegionalTable');

        if (previewModal && previewModal.parentElement !== document.body) {
            document.body.appendChild(previewModal);
        }
        if (rdToastEl && rdToastEl.parentElement !== document.body) {
            document.body.appendChild(rdToastEl);
        }

        function openDesignPreview({ productName, marketLabel, designLabel, fileName, previewUrl, downloadUrl, isImage }) {
            if (!previewModal) return;
            if (previewContext) {
                previewContext.textContent = [productName, marketLabel, designLabel].filter(Boolean).join(' · ');
            }
            if (previewFileName) {
                previewFileName.textContent = fileName || designLabel || 'Packaging Design';
            }
            if (previewNewTabBtn) previewNewTabBtn.href = previewUrl || '#';
            if (previewDownloadBtn) previewDownloadBtn.href = downloadUrl || '#';

            if (isImage) {
                if (previewPdfWrap) previewPdfWrap.classList.add('d-none');
                if (previewPdfFrame) previewPdfFrame.src = 'about:blank';
                if (previewImageEl) {
                    previewImageEl.src = previewUrl;
                    previewImageEl.alt = fileName || 'Design Preview';
                }
                if (previewImageWrap) previewImageWrap.classList.remove('d-none');
            } else {
                if (previewImageWrap) previewImageWrap.classList.add('d-none');
                if (previewImageEl) previewImageEl.src = '';
                if (previewPdfFrame) previewPdfFrame.src = previewUrl;
                if (previewPdfWrap) previewPdfWrap.classList.remove('d-none');
            }

            previewModal.classList.remove('d-none');
            document.body.style.overflow = 'hidden';
        }

        function closeDesignPreview() {
            if (!previewModal || previewModal.classList.contains('d-none')) return;
            previewModal.classList.add('d-none');
            document.body.style.overflow = '';
            if (previewPdfFrame) previewPdfFrame.src = 'about:blank';
        }

        previewCloseBtn?.addEventListener('click', closeDesignPreview);
        previewModal?.addEventListener('click', (e) => {
            if (e.target === previewModal) closeDesignPreview();
        });
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') closeDesignPreview();
        });

        regionalTable?.addEventListener('click', (e) => {
            const previewBtn = e.target.closest('[data-design-preview-btn]');
            if (!previewBtn) return;
            const tr = previewBtn.closest('tr[data-regional-row]');
            const slot = previewBtn.closest('[data-design-slot]');
            openDesignPreview({
                productName: tr?.getAttribute('data-product-name') || '',
                marketLabel: tr?.getAttribute('data-market-label') || '',
                designLabel: previewBtn.getAttribute('data-design-label') || slot?.getAttribute('data-design-label') || 'Packaging Design',
                fileName: previewBtn.getAttribute('data-file-name') || 'Packaging Design',
                previewUrl: previewBtn.getAttribute('data-preview-url') || '',
                downloadUrl: previewBtn.getAttribute('data-download-url') || '',
                isImage: previewBtn.getAttribute('data-is-image') === '1',
            });
        });

        if (!CAN_EDIT) return;

        // Quiet inline Add Row / Add Supplier toggles
        const addRowForm = document.getElementById('rdInlineAddRowForm');
        const addSupplierForm = document.getElementById('rdInlineAddSupplierForm');

        addRowForm?.querySelectorAll('[data-add-row-file-input]').forEach((input) => {
            const kind = input.getAttribute('data-add-row-file-input');
            const labelEl = addRowForm.querySelector(`[data-add-row-file-label="${kind}"]`);
            const defaultText = labelEl?.getAttribute('data-default-label') || '↑ Upload (optional)';
            input.addEventListener('change', () => {
                const file = input.files?.[0];
                if (labelEl) {
                    labelEl.textContent = file ? file.name : defaultText;
                }
            });
        });

        document.getElementById('rdToggleAddRowBtn')?.addEventListener('click', () => {
            addSupplierForm?.classList.add('d-none');
            addRowForm?.classList.toggle('d-none');
            if (!addRowForm?.classList.contains('d-none')) {
                addRowForm.querySelector('input[name="name"]')?.focus();
            }
        });

        document.getElementById('rdCancelAddRowBtn')?.addEventListener('click', () => {
            addRowForm?.classList.add('d-none');
            addRowForm?.querySelectorAll('[data-add-row-file-input]').forEach((input) => {
                input.value = '';
                const kind = input.getAttribute('data-add-row-file-input');
                const labelEl = addRowForm.querySelector(`[data-add-row-file-label="${kind}"]`);
                if (labelEl) {
                    labelEl.textContent = labelEl.getAttribute('data-default-label') || '↑ Upload (optional)';
                }
            });
        });

        // Unified Packaging Design Slot Renderer + Instant Upload / Replace / Remove (Sticker & Thank You Card)
        function renderDesignSlot(slot, tr, design) {
            if (!slot) return;
            const productName = tr?.getAttribute('data-product-name') || '';
            const marketLabel = tr?.getAttribute('data-market-label') || '';
            const designLabel = design?.label || slot.getAttribute('data-design-label') || 'Packaging Design';
            const lowerLabel = designLabel.toLowerCase();
            const fileInputHtml = '<input type="file" class="d-none" accept=".pdf,.png,.jpg,.jpeg,.webp,.svg" data-design-file-input>';

            if (design && design.has_design && design.name && design.preview_url) {
                const isImage = Boolean(design.is_image);
                const thumbHtml = isImage
                    ? `<img src="${escapeHtml(design.preview_url)}" alt="" class="laleen-rd-design-thumb">`
                    : '<span class="laleen-rd-pdf-badge">PDF</span>';

                slot.innerHTML = `
                    <div class="laleen-rd-design-wrap">
                        <button type="button"
                                class="laleen-rd-design-chip"
                                data-design-preview-btn
                                data-preview-url="${escapeHtml(design.preview_url)}"
                                data-download-url="${escapeHtml(design.download_url || design.preview_url)}"
                                data-file-name="${escapeHtml(design.name)}"
                                data-design-label="${escapeHtml(designLabel)}"
                                data-is-image="${isImage ? '1' : '0'}"
                                title="Preview ${escapeHtml(design.name)}">
                            ${thumbHtml}
                            <span class="laleen-rd-design-name">${escapeHtml(design.name)}</span>
                        </button>
                        <span class="laleen-rd-design-actions no-print" data-design-actions>
                            <button type="button"
                                    class="laleen-rd-design-icon-btn"
                                    data-design-trigger-upload
                                    title="Replace ${escapeHtml(lowerLabel)}"
                                    aria-label="Replace ${escapeHtml(productName)} ${escapeHtml(marketLabel)} ${escapeHtml(lowerLabel)}">&uarr;</button>
                            <button type="button"
                                    class="laleen-rd-design-icon-btn is-danger"
                                    data-design-ask-remove
                                    title="Remove ${escapeHtml(lowerLabel)}"
                                    aria-label="Remove ${escapeHtml(productName)} ${escapeHtml(marketLabel)} ${escapeHtml(lowerLabel)}">&times;</button>
                        </span>
                        <span class="laleen-rd-inline-confirm d-none no-print" data-design-remove-confirm>
                            <button type="button" class="laleen-rd-confirm-link" data-design-confirm-remove>Remove</button>
                            <button type="button" class="laleen-rd-cancel-link" data-design-cancel-remove aria-label="Cancel">&times;</button>
                        </span>
                    </div>
                    ${fileInputHtml}
                `;
                return;
            }

            slot.innerHTML = `
                <button type="button"
                        class="laleen-rd-upload-btn no-print"
                        data-design-trigger-upload
                        aria-label="Upload ${escapeHtml(productName)} ${escapeHtml(marketLabel)} ${escapeHtml(lowerLabel)}">&uarr; Upload</button>
                ${fileInputHtml}
            `;
        }

        regionalTable?.addEventListener('click', async (e) => {
            const triggerBtn = e.target.closest('[data-design-trigger-upload]');
            if (triggerBtn) {
                const slot = triggerBtn.closest('[data-design-slot]');
                const fileInput = slot?.querySelector('[data-design-file-input]');
                if (fileInput) {
                    fileInput.value = '';
                    fileInput.click();
                }
                return;
            }

            const askRemoveBtn = e.target.closest('[data-design-ask-remove]');
            if (askRemoveBtn) {
                const slot = askRemoveBtn.closest('[data-design-slot]');
                slot?.querySelector('[data-design-actions]')?.classList.add('d-none');
                slot?.querySelector('[data-design-remove-confirm]')?.classList.remove('d-none');
                return;
            }

            const cancelRemoveBtn = e.target.closest('[data-design-cancel-remove]');
            if (cancelRemoveBtn) {
                const slot = cancelRemoveBtn.closest('[data-design-slot]');
                slot?.querySelector('[data-design-remove-confirm]')?.classList.add('d-none');
                slot?.querySelector('[data-design-actions]')?.classList.remove('d-none');
                return;
            }

            const confirmRemoveBtn = e.target.closest('[data-design-confirm-remove]');
            if (confirmRemoveBtn) {
                const tr = confirmRemoveBtn.closest('tr[data-regional-row]');
                const slot = confirmRemoveBtn.closest('[data-design-slot]');
                const removeUrl = slot?.getAttribute('data-remove-url');
                const designLabel = (slot?.getAttribute('data-design-label') || 'design').toLowerCase();
                if (!tr || !slot || !removeUrl) return;

                confirmRemoveBtn.disabled = true;
                try {
                    const res = await fetch(removeUrl, {
                        method: 'DELETE',
                        headers: {
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': CSRF_TOKEN,
                        },
                    });
                    const data = await res.json().catch(() => ({}));
                    if (!res.ok || !data.ok) {
                        throw new Error(data.message || `Unable to remove ${designLabel}.`);
                    }
                    renderDesignSlot(slot, tr, data.design || { has_design: false });
                    flashSaved('Removed');
                } catch (err) {
                    confirmRemoveBtn.disabled = false;
                    showErrorToast(err.message || `Unable to remove ${designLabel}.`);
                }
            }
        });

        regionalTable?.addEventListener('change', async (e) => {
            const fileInput = e.target.closest('[data-design-file-input]');
            if (!fileInput || !fileInput.files || fileInput.files.length === 0) return;

            const file = fileInput.files[0];
            const tr = fileInput.closest('tr[data-regional-row]');
            const slot = fileInput.closest('[data-design-slot]');
            const uploadUrl = slot?.getAttribute('data-upload-url');
            const designLabel = slot?.getAttribute('data-design-label') || 'Design';
            if (!tr || !slot || !uploadUrl) return;

            const ext = (file.name.split('.').pop() || '').toLowerCase();
            if (!ALLOWED_DESIGN_EXTS.includes(ext)) {
                fileInput.value = '';
                showErrorToast('Unsupported file type. Upload a PDF, PNG, JPG, WEBP, or SVG file.');
                return;
            }
            if (file.size > MAX_DESIGN_BYTES) {
                fileInput.value = '';
                showErrorToast(`${designLabel} file must not exceed 20 MB.`);
                return;
            }

            const previousHtml = slot.innerHTML;
            slot.innerHTML = '<span class="laleen-rd-uploading-state">Uploading...</span>';

            const formData = new FormData();
            formData.append('file', file);

            try {
                const res = await fetch(uploadUrl, {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': CSRF_TOKEN,
                    },
                    body: formData,
                });
                const data = await res.json().catch(() => ({}));
                if (!res.ok || !data.ok) {
                    const msg = data.errors
                        ? Object.values(data.errors).flat().join(' ')
                        : (data.message || `Unable to upload ${designLabel.toLowerCase()}.`);
                    throw new Error(msg);
                }

                renderDesignSlot(slot, tr, Object.assign({ has_design: true }, data));
                flashSaved('Uploaded');
            } catch (err) {
                slot.innerHTML = previousHtml;
                showErrorToast(err.message || `Unable to upload ${designLabel.toLowerCase()}.`);
            }
        });

        document.getElementById('rdToggleAddSupplierBtn')?.addEventListener('click', () => {
            addRowForm?.classList.add('d-none');
            addSupplierForm?.classList.toggle('d-none');
            if (!addSupplierForm?.classList.contains('d-none')) {
                addSupplierForm.querySelector('input[name="name"]')?.focus();
            }
        });

        document.getElementById('rdCancelAddSupplierBtn')?.addEventListener('click', () => {
            addSupplierForm?.classList.add('d-none');
        });

        // Section 1: Regional SKU & Packaging Baseline inline updates
        function renderStickerCell(tr, rowData) {
            const cell = tr.querySelector('[data-pkg-sticker-cell]');
            if (!cell) return;

            if (rowData.is_sticker_blocked) {
                cell.innerHTML = '<span class="laleen-rd-blocked" data-sticker-locked>Blocked by Bottle</span>';
                return;
            }

            const opts = Object.entries(STICKER_UNLOCKED_OPTIONS).map(([val, lbl]) => {
                const sel = rowData.sticker_status === val ? 'selected' : '';
                return `<option value="${escapeHtml(val)}" ${sel}>${escapeHtml(lbl)}</option>`;
            }).join('');

            cell.innerHTML = `<select class="laleen-rd-flat-select" data-pkg-sticker-status>${opts}</select>`;
            bindStickerSelect(tr);
        }

        async function patchPackagingRow(tr, payload) {
            const itemId = tr.getAttribute('data-item-id');
            const market = tr.getAttribute('data-market');
            const url = PKG_URL_TEMPLATE.replace('__ID__', encodeURIComponent(itemId));

            try {
                const res = await fetch(url, {
                    method: 'PATCH',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': CSRF_TOKEN,
                    },
                    body: JSON.stringify(Object.assign({ market }, payload)),
                });
                const data = await res.json();
                if (res.ok && data.ok && data.row) {
                    const volInput = tr.querySelector('[data-pkg-volume]');
                    if (volInput && document.activeElement !== volInput) {
                        volInput.value = data.row.volume;
                    }
                    const bottleSel = tr.querySelector('[data-pkg-bottle-status]');
                    if (bottleSel) {
                        bottleSel.value = data.row.bottle_status;
                    }
                    renderStickerCell(tr, data.row);
                    const outerBoxSel = tr.querySelector('[data-pkg-outer-box-status]');
                    if (outerBoxSel && data.row.outer_box_status) {
                        outerBoxSel.value = data.row.outer_box_status;
                    }
                    const thankYouCardSel = tr.querySelector('[data-pkg-thank-you-card-status]');
                    if (thankYouCardSel && data.row.thank_you_card_status) {
                        thankYouCardSel.value = data.row.thank_you_card_status;
                    }
                    flashSaved('Saved');
                } else {
                    flashSaved('Save failed', true);
                }
            } catch {
                flashSaved('Offline', true);
            }
        }

        function bindStickerSelect(tr) {
            const stickerSel = tr.querySelector('[data-pkg-sticker-status]');
            if (!stickerSel || stickerSel.dataset.bound === '1') return;
            stickerSel.dataset.bound = '1';
            stickerSel.addEventListener('change', () => {
                patchPackagingRow(tr, { sticker_status: stickerSel.value });
            });
        }

        document.querySelectorAll('#rdRegionalTable tbody tr[data-regional-row]').forEach((tr) => {
            const volInput = tr.querySelector('[data-pkg-volume]');
            if (volInput) {
                let lastSavedVol = volInput.value.trim();
                const saveVolIfChanged = () => {
                    const next = volInput.value.trim();
                    if (!next || next === lastSavedVol) return;
                    lastSavedVol = next;
                    patchPackagingRow(tr, { volume: next });
                };
                volInput.addEventListener('blur', saveVolIfChanged);
                volInput.addEventListener('keydown', (e) => {
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        volInput.blur();
                    }
                });
            }

            const bottleSel = tr.querySelector('[data-pkg-bottle-status]');
            bottleSel?.addEventListener('change', () => {
                if (bottleSel.value !== 'finalized') {
                    renderStickerCell(tr, { is_sticker_blocked: true, sticker_status: 'blocked_by_bottle' });
                } else if (tr.querySelector('[data-sticker-locked]')) {
                    renderStickerCell(tr, { is_sticker_blocked: false, sticker_status: 'ready_for_dieline' });
                }
                patchPackagingRow(tr, { bottle_status: bottleSel.value });
            });

            bindStickerSelect(tr);

            const outerBoxSel = tr.querySelector('[data-pkg-outer-box-status]');
            outerBoxSel?.addEventListener('change', () => {
                patchPackagingRow(tr, { outer_box_status: outerBoxSel.value });
            });

            const thankYouCardSel = tr.querySelector('[data-pkg-thank-you-card-status]');
            thankYouCardSel?.addEventListener('change', () => {
                patchPackagingRow(tr, { thank_you_card_status: thankYouCardSel.value });
            });
        });

        // Section 2: Supplier Sample Evaluation inline updates
        async function patchSampleRow(tr, payload) {
            const sampleId = tr.getAttribute('data-sample-id');
            const url = SAMPLE_URL_TEMPLATE.replace('__ID__', encodeURIComponent(sampleId));

            try {
                const res = await fetch(url, {
                    method: 'PATCH',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': CSRF_TOKEN,
                    },
                    body: JSON.stringify(payload),
                });
                const data = await res.json();
                if (res.ok && data.ok) {
                    flashSaved('Saved');
                } else {
                    flashSaved('Save failed', true);
                }
            } catch {
                flashSaved('Offline', true);
            }
        }

        document.querySelectorAll('#rdSamplesTable tbody tr[data-sample-row]').forEach((tr) => {
            tr.querySelectorAll('[data-sample-field]').forEach((sel) => {
                sel.addEventListener('change', () => {
                    const field = sel.getAttribute('data-sample-field');
                    patchSampleRow(tr, { [field]: sel.value === '' ? null : sel.value });
                });
            });

            const costInput = tr.querySelector('[data-sample-cost]');
            if (costInput) {
                let lastSavedCost = costInput.value.trim();
                const saveCostIfChanged = () => {
                    const next = costInput.value.trim();
                    if (next === lastSavedCost) return;
                    lastSavedCost = next;
                    patchSampleRow(tr, { cost: next });
                };
                costInput.addEventListener('blur', saveCostIfChanged);
                costInput.addEventListener('keydown', (e) => {
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        costInput.blur();
                    }
                });
            }
        });

        // Lightweight Inline Row Deletion for Both Tables
        document.querySelectorAll('[data-ask-row-del]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const td = btn.closest('td');
                if (!td) return;
                btn.classList.add('d-none');
                td.querySelector('[data-row-del-confirm-wrap]')?.classList.remove('d-none');
            });
        });

        document.querySelectorAll('[data-cancel-row-del]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const td = btn.closest('td');
                if (!td) return;
                td.querySelector('[data-row-del-confirm-wrap]')?.classList.add('d-none');
                td.querySelector('[data-ask-row-del]')?.classList.remove('d-none');
            });
        });

        function removeRowSmoothly(tr, tableSelector, emptyText, colCount) {
            tr.classList.add('is-removing');
            setTimeout(() => {
                const tbody = tr.closest('tbody');
                tr.remove();
                if (tbody && tbody.querySelectorAll('tr').length === 0) {
                    tbody.innerHTML = `<tr><td colspan="${colCount}" class="laleen-rd-blocked">${escapeHtml(emptyText)}</td></tr>`;
                }
            }, 180);
        }

        document.querySelectorAll('[data-confirm-regional-del]').forEach((btn) => {
            btn.addEventListener('click', async () => {
                const tr = btn.closest('tr');
                const url = btn.getAttribute('data-delete-url');
                if (!tr || !url) return;
                btn.disabled = true;

                try {
                    const res = await fetch(url, {
                        method: 'DELETE',
                        headers: {
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': CSRF_TOKEN,
                        },
                    });
                    const data = await res.json();
                    if (res.ok && data.ok) {
                        removeRowSmoothly(tr, '#rdRegionalTable', 'No regional rows tracked.', 8);
                        flashSaved('Deleted');
                    } else {
                        btn.disabled = false;
                        flashSaved('Delete failed', true);
                    }
                } catch {
                    btn.disabled = false;
                    flashSaved('Offline', true);
                }
            });
        });

        document.querySelectorAll('[data-confirm-sample-del]').forEach((btn) => {
            btn.addEventListener('click', async () => {
                const tr = btn.closest('tr');
                const url = btn.getAttribute('data-delete-url');
                if (!tr || !url) return;
                btn.disabled = true;

                try {
                    const res = await fetch(url, {
                        method: 'DELETE',
                        headers: {
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': CSRF_TOKEN,
                        },
                    });
                    const data = await res.json();
                    if (res.ok && data.ok) {
                        const headingEl = document.getElementById('rdSampleSectionHeading');
                        if (headingEl && typeof data.supplier_heading === 'string') {
                            headingEl.textContent = data.supplier_heading !== ''
                                ? `2. Supplier Sample Evaluation (${data.supplier_heading})`
                                : '2. Supplier Sample Evaluation';
                        }
                        removeRowSmoothly(tr, '#rdSamplesTable', 'No supplier samples tracked.', 10);
                        flashSaved('Deleted');
                    } else {
                        btn.disabled = false;
                        flashSaved('Delete failed', true);
                    }
                } catch {
                    btn.disabled = false;
                    flashSaved('Offline', true);
                }
            });
        });
    });
})();
</script>
@endsection
