@php
    $orderComponentTypes = \App\Models\ProductRdOrder::COMPONENT_TYPES;
    $orderCurrencies = \App\Models\ProductRdOrder::CURRENCIES;
    $orderStatuses = \App\Models\ProductRdOrder::STATUSES;
    $hasOrders = !empty($orderRows);
@endphp

{{-- ================= SECTION 3: PRODUCTION ORDERS & R&D EXPENSES (ISOLATED FROM FINANCE) ================= --}}
<section class="mt-5 mb-4" id="rdOrdersSection">
    <div class="laleen-rd-sec-head mb-2">
        <h6 class="laleen-rd-sec-title mb-0">3. Production Orders &amp; R&amp;D Expenses</h6>
        @if ($canEditProducts)
            <button type="button" class="laleen-rd-text-btn is-accent no-print" data-open-add-order>+ Add Order</button>
        @endif
    </div>

    {{-- Filter Strip (Rendered only when orders exist) --}}
    <div id="rdOrderFilterBar" class="laleen-rd-filter-bar no-print {{ $hasOrders ? '' : 'd-none' }}">
        <div class="laleen-rd-filter-group" id="rdOrderScopeFilters" role="group" aria-label="Filter orders by SKU">
            <button type="button" class="laleen-rd-filter-pill is-active" data-order-filter-scope="all">All</button>
            @foreach ($regionalRows as $rRow)
                <button type="button"
                        class="laleen-rd-filter-pill"
                        data-order-filter-scope="{{ $rRow['row_key'] }}">
                    {{ $rRow['product'] }} &middot; {{ $rRow['market_label'] }}
                </button>
            @endforeach
            <button type="button" class="laleen-rd-filter-pill" data-order-filter-scope="shared">Shared / General</button>
        </div>
        <div class="laleen-rd-filter-group laleen-rd-filter-currencies" id="rdOrderCurrencyFilters" role="group" aria-label="Filter orders by currency">
            <button type="button" class="laleen-rd-filter-pill is-active" data-order-filter-currency="all">All</button>
            <button type="button" class="laleen-rd-filter-pill" data-order-filter-currency="PKR">PKR</button>
            <button type="button" class="laleen-rd-filter-pill" data-order-filter-currency="QAR">QAR</button>
        </div>
    </div>

    {{-- Strictly Currency-Separated Expense Summary Strip (Never sums PKR + QAR together) --}}
    <div id="rdCurrencySummaryStrip" class="laleen-rd-currency-strip {{ !empty($currencySummaries) ? '' : 'd-none' }}">
        @foreach ($currencySummaries as $summary)
            <div class="laleen-rd-currency-block" data-currency-summary="{{ $summary['currency'] }}">
                <span class="laleen-rd-currency-tag">{{ $summary['currency'] }}</span>
                <span class="laleen-rd-currency-metric">
                    <span class="laleen-rd-currency-label">Total Ordered</span>
                    <strong class="laleen-rd-currency-val">{{ $summary['total_ordered_display'] }}</strong>
                </span>
                <span class="laleen-rd-currency-metric">
                    <span class="laleen-rd-currency-label">Paid</span>
                    <strong class="laleen-rd-currency-val is-paid">{{ $summary['total_paid_display'] }}</strong>
                </span>
                <span class="laleen-rd-currency-metric">
                    <span class="laleen-rd-currency-label">Balance Due</span>
                    <strong class="laleen-rd-currency-val {{ $summary['balance_due'] > 0 ? 'is-due' : 'is-clear' }}">{{ $summary['balance_due_display'] }}</strong>
                </span>
            </div>
        @endforeach
    </div>

    {{-- Clean Flat Orders Table --}}
    <div class="table-responsive">
        <table class="laleen-rd-flat-table" id="rdOrdersTable">
            <thead>
                <tr>
                    <th style="width: 17%;">SKU / Scope</th>
                    <th style="width: 12%;">Component</th>
                    <th style="width: 13%;">Vendor</th>
                    <th style="width: 7%;">Qty</th>
                    <th style="width: 11%;">Unit Cost</th>
                    <th style="width: 15%;">Total / Paid</th>
                    <th style="width: 11%;">Status</th>
                    <th style="width: 10%;">Receipt</th>
                    @if ($canEditProducts)
                        <th class="text-end no-print" style="width: 4%; padding-right: 0;"></th>
                    @endif
                </tr>
            </thead>
            <tbody id="rdOrdersTbody">
                @forelse ($orderRows as $oRow)
                    <tr data-order-row="{{ $oRow['id'] }}"
                        data-order-id="{{ $oRow['id'] }}"
                        data-order-scope="{{ $oRow['scope_key'] }}"
                        data-order-currency="{{ $oRow['currency'] }}"
                        data-update-url="{{ $oRow['update_url'] }}"
                        data-delete-url="{{ $oRow['delete_url'] }}">
                        <td>
                            <div class="{{ $oRow['scope_key'] === 'shared' ? 'laleen-rd-plain' : 'laleen-rd-strong' }}">{{ $oRow['scope_label'] }}</div>
                            @if ($oRow['order_date_display'] || $oRow['notes'])
                                <div class="laleen-rd-order-sub" title="{{ $oRow['notes'] }}">
                                    {{ $oRow['order_date_display'] }}@if ($oRow['order_date_display'] && $oRow['notes']) &middot; @endif{{ $oRow['notes'] }}
                                </div>
                            @endif
                        </td>
                        <td class="laleen-rd-plain">{{ $oRow['component_label'] }}</td>
                        <td class="laleen-rd-plain">{{ $oRow['supplier_name'] !== '' ? $oRow['supplier_name'] : '—' }}</td>
                        <td class="laleen-rd-plain">{{ number_format($oRow['quantity']) }}</td>
                        <td class="laleen-rd-plain">{{ $oRow['unit_cost_display'] }}</td>
                        <td data-order-totals-cell>
                            <div class="laleen-rd-strong">{{ $oRow['total_cost_display'] }}</div>
                            <div class="laleen-rd-order-sub">
                                @if ($oRow['balance_due'] <= 0 && $oRow['total_cost'] > 0)
                                    <span class="is-paid-text">Paid in full</span>
                                @elseif ($oRow['amount_paid'] <= 0)
                                    <span>Unpaid</span>
                                @else
                                    <span>Paid {{ $oRow['amount_paid_display'] }}</span> &middot; <span class="is-due-text">Due {{ $oRow['balance_due_display'] }}</span>
                                @endif
                            </div>
                        </td>
                        <td>
                            @if ($canEditProducts)
                                <select class="laleen-rd-flat-select"
                                        data-order-status
                                        aria-label="Order {{ $oRow['id'] }} status">
                                    @foreach ($orderStatuses as $val => $label)
                                        <option value="{{ $val }}" {{ $oRow['status'] === $val ? 'selected' : '' }}>
                                            {{ $label }}
                                        </option>
                                    @endforeach
                                </select>
                            @else
                                <span class="laleen-rd-plain">{{ $oRow['status_label'] }}</span>
                            @endif
                        </td>
                        <td>
                            <div class="laleen-rd-receipt-slot"
                                 data-order-receipt-slot
                                 data-upload-url="{{ $oRow['receipt']['upload_url'] }}"
                                 data-remove-url="{{ $oRow['receipt']['remove_url'] }}">
                                @if ($oRow['receipt']['has_receipt'])
                                    <div class="laleen-rd-design-wrap">
                                        <button type="button"
                                                class="laleen-rd-design-chip"
                                                data-order-receipt-preview-btn
                                                data-preview-url="{{ $oRow['receipt']['preview_url'] }}"
                                                data-download-url="{{ $oRow['receipt']['download_url'] }}"
                                                data-file-name="{{ $oRow['receipt']['name'] }}"
                                                data-context-label="{{ $oRow['scope_label'] }} · {{ $oRow['component_label'] }} · Receipt"
                                                data-is-image="{{ $oRow['receipt']['is_image'] ? '1' : '0' }}"
                                                title="Preview {{ $oRow['receipt']['name'] }}">
                                            @if ($oRow['receipt']['is_image'])
                                                <img src="{{ $oRow['receipt']['preview_url'] }}" alt="" class="laleen-rd-design-thumb">
                                            @else
                                                <span class="laleen-rd-pdf-badge">PDF</span>
                                            @endif
                                            <span class="laleen-rd-design-name">{{ $oRow['receipt']['name'] }}</span>
                                        </button>
                                        @if ($canEditProducts)
                                            <span class="laleen-rd-design-actions no-print" data-receipt-actions>
                                                <button type="button" class="laleen-rd-design-icon-btn" data-receipt-trigger-upload title="Replace receipt" aria-label="Replace receipt">&uarr;</button>
                                                <button type="button" class="laleen-rd-design-icon-btn is-danger" data-receipt-ask-remove title="Remove receipt" aria-label="Remove receipt">&times;</button>
                                            </span>
                                            <span class="laleen-rd-inline-confirm d-none no-print" data-receipt-remove-confirm>
                                                <button type="button" class="laleen-rd-confirm-link" data-receipt-confirm-remove>Remove</button>
                                                <button type="button" class="laleen-rd-cancel-link" data-receipt-cancel-remove aria-label="Cancel">&times;</button>
                                            </span>
                                        @endif
                                    </div>
                                @elseif ($canEditProducts)
                                    <button type="button" class="laleen-rd-upload-btn no-print" data-receipt-trigger-upload aria-label="Upload order receipt">&uarr; Upload</button>
                                @else
                                    <span class="laleen-rd-blocked">&mdash;</span>
                                @endif

                                @if ($canEditProducts)
                                    <input type="file" class="d-none" accept=".pdf,.png,.jpg,.jpeg,.webp" data-receipt-file-input>
                                @endif
                            </div>
                        </td>
                        @if ($canEditProducts)
                            <td class="text-end no-print" style="padding-right: 0;">
                                <span class="laleen-rd-order-row-actions" data-order-row-actions>
                                    <button type="button"
                                            class="laleen-rd-row-del-btn"
                                            data-edit-order="{{ $oRow['id'] }}"
                                            title="Edit order"
                                            aria-label="Edit order {{ $oRow['id'] }}">
                                        <svg width="13" height="13" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <path d="M11.5 2.5a1.8 1.8 0 0 1 2.55 2.55L5.5 13.6 2 14.5l.9-3.5L11.5 2.5Z"/>
                                        </svg>
                                    </button>
                                    <button type="button"
                                            class="laleen-rd-row-del-btn"
                                            data-ask-order-del
                                            title="Delete order"
                                            aria-label="Delete order {{ $oRow['id'] }}">
                                        <svg width="13" height="13" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <path d="M2.5 4h11M5.5 4V2.75A.75.75 0 0 1 6.25 2h3.5a.75.75 0 0 1 .75.75V4m1.5 0v9.25a1.25 1.25 0 0 1-1.25 1.25h-5.5A1.25 1.25 0 0 1 4 13.25V4h8Z"/>
                                        </svg>
                                    </button>
                                </span>
                                <span class="laleen-rd-inline-confirm d-none" data-order-del-confirm-wrap>
                                    <button type="button" class="laleen-rd-confirm-link" data-confirm-order-del>Delete</button>
                                    <button type="button" class="laleen-rd-cancel-link" data-cancel-order-del aria-label="Cancel">&times;</button>
                                </span>
                            </td>
                        @endif
                    </tr>
                @empty
                    <tr data-empty-orders>
                        <td colspan="{{ $canEditProducts ? 9 : 8 }}" class="laleen-rd-blocked">
                            No production orders recorded yet.
                            @if ($canEditProducts)
                                <button type="button" class="laleen-rd-action-link is-primary ms-2 no-print" data-open-add-order>+ Add Order</button>
                            @endif
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>

@if ($canEditProducts)
    {{-- DARK-LUXURY ADD / EDIT PRODUCTION ORDER MODAL (Bidirectional Live Unit-Cost Calculator) --}}
    <div id="rdOrderModal" class="laleen-rd-modal-backdrop d-none no-print" role="dialog" aria-modal="true" aria-labelledby="rdOrderModalTitle">
        <div class="laleen-rd-modal-dialog laleen-rd-order-dialog">
            <div class="laleen-rd-modal-head">
                <div style="min-width: 0;">
                    <div class="laleen-rd-modal-eyebrow">R&amp;D Production Cost Ledger</div>
                    <h6 class="laleen-rd-modal-title mb-0" id="rdOrderModalTitle">Add Production Order</h6>
                </div>
                <button type="button" class="laleen-rd-modal-close" id="rdOrderModalCloseBtn" aria-label="Close modal">&times;</button>
            </div>

            <form id="rdOrderForm" enctype="multipart/form-data">
                <div class="laleen-rd-modal-body">
                    <div id="rdOrderFormError" class="laleen-rd-form-err d-none mb-3"></div>

                    <div class="laleen-rd-order-grid">
                        <div class="laleen-rd-field">
                            <label for="rdOrderSkuSelect">SKU / Scope</label>
                            <select id="rdOrderSkuSelect" name="regional_sku" class="laleen-rd-modal-control">
                                <option value="" data-currency="PKR">Shared / General</option>
                                @foreach ($regionalRows as $rRow)
                                    <option value="{{ $rRow['item_id'] }}:{{ $rRow['market'] }}"
                                            data-currency="{{ $rRow['currency'] }}">
                                        {{ $rRow['product'] }} &middot; {{ $rRow['market_label'] }} ({{ $rRow['volume'] }})
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        <div class="laleen-rd-field">
                            <label for="rdOrderComponentSelect">Component</label>
                            <select id="rdOrderComponentSelect" name="component_type" class="laleen-rd-modal-control" required>
                                @foreach ($orderComponentTypes as $val => $label)
                                    <option value="{{ $val }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div class="laleen-rd-field">
                            <label for="rdOrderSupplierInput">Vendor / Supplier</label>
                            <input type="text"
                                   id="rdOrderSupplierInput"
                                   name="supplier_name"
                                   list="rdSupplierDatalist"
                                   class="laleen-rd-modal-control"
                                   maxlength="150"
                                   placeholder="e.g. Fist Industries, Al-Noor Packaging">
                            <datalist id="rdSupplierDatalist">
                                @foreach ($suppliers as $sup)
                                    <option value="{{ $sup->name }}"></option>
                                @endforeach
                            </datalist>
                        </div>

                        <div class="laleen-rd-field">
                            <label for="rdOrderDateInput">Order Date</label>
                            <input type="date" id="rdOrderDateInput" name="order_date" class="laleen-rd-modal-control">
                        </div>
                    </div>

                    <div class="laleen-rd-calc-divider"></div>

                    <div class="laleen-rd-calc-grid">
                        <div class="laleen-rd-field">
                            <label for="rdOrderCurrencySelect">Currency</label>
                            <select id="rdOrderCurrencySelect" name="currency" class="laleen-rd-modal-control" required>
                                @foreach ($orderCurrencies as $val => $label)
                                    <option value="{{ $val }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div class="laleen-rd-field">
                            <label for="rdOrderQuantityInput">Quantity</label>
                            <input type="number"
                                   id="rdOrderQuantityInput"
                                   name="quantity"
                                   class="laleen-rd-modal-control"
                                   min="1"
                                   step="1"
                                   value="1"
                                   required>
                        </div>

                        <div class="laleen-rd-field">
                            <label for="rdOrderTotalCostInput">Total Cost</label>
                            <input type="number"
                                   id="rdOrderTotalCostInput"
                                   name="total_cost"
                                   class="laleen-rd-modal-control"
                                   min="0"
                                   step="0.01"
                                   placeholder="0.00"
                                   required>
                        </div>

                        <div class="laleen-rd-field">
                            <label for="rdOrderUnitCostInput">Unit Cost</label>
                            <input type="number"
                                   id="rdOrderUnitCostInput"
                                   class="laleen-rd-modal-control"
                                   min="0"
                                   step="0.0001"
                                   placeholder="0.00">
                        </div>
                    </div>

                    <div class="laleen-rd-order-grid mt-3">
                        <div class="laleen-rd-field">
                            <label for="rdOrderStatusSelect">Payment Status</label>
                            <select id="rdOrderStatusSelect" name="status" class="laleen-rd-modal-control" required>
                                @foreach ($orderStatuses as $val => $label)
                                    <option value="{{ $val }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div class="laleen-rd-field">
                            <label for="rdOrderAmountPaidInput">Amount Paid</label>
                            <input type="number"
                                   id="rdOrderAmountPaidInput"
                                   name="amount_paid"
                                   class="laleen-rd-modal-control"
                                   min="0"
                                   step="0.01"
                                   value="0"
                                   placeholder="0.00">
                        </div>
                    </div>

                    <div class="laleen-rd-live-calc-strip" id="rdOrderLiveCalcStrip">
                        <span>Unit Cost: <strong id="rdLiveUnitCostText">PKR 0</strong></span>
                        <span class="laleen-rd-dot">&middot;</span>
                        <span>Balance Due: <strong id="rdLiveBalanceDueText">PKR 0</strong></span>
                    </div>

                    <div class="laleen-rd-order-grid mt-3">
                        <div class="laleen-rd-field">
                            <label for="rdOrderNotesInput">Notes (optional)</label>
                            <input type="text"
                                   id="rdOrderNotesInput"
                                   name="notes"
                                   class="laleen-rd-modal-control"
                                   maxlength="255"
                                   placeholder="MOQ, die-line ref, courier note">
                        </div>

                        <div class="laleen-rd-field">
                            <label for="rdOrderReceiptInput">Invoice / Receipt (optional)</label>
                            <label class="laleen-rd-modal-file-trigger" for="rdOrderReceiptInput">
                                <span id="rdOrderReceiptLabel" data-default-label="↑ Attach PDF / Image (max 20 MB)">&uarr; Attach PDF / Image (max 20 MB)</span>
                                <input type="file"
                                       id="rdOrderReceiptInput"
                                       name="receipt"
                                       accept=".pdf,.png,.jpg,.jpeg,.webp"
                                       class="d-none">
                            </label>
                        </div>
                    </div>
                </div>

                <div class="laleen-rd-modal-foot">
                    <button type="button" class="laleen-rd-modal-btn-ghost" id="rdOrderCancelBtn">Cancel</button>
                    <button type="submit" class="laleen-rd-modal-btn-primary" id="rdOrderSubmitBtn">Save Order</button>
                </div>
            </form>
        </div>
    </div>
@endif
