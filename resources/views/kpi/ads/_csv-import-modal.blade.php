@php
    $modalWorkspace = $metricsWorkspace ?? 'salon';
    $modalRegion = $metricsRegion ?? ($modalWorkspace === 'ecommerce' ? 'pk' : 'qa');
    $modalBranch = in_array(($metricsBranch ?? ''), ['old_airport', 'wakrah', 'both'], true) ? $metricsBranch : 'both';
    $modalLocalCurrency = $metricsLocalCurrency ?? 'QAR';
    $modalDefaultFx = (float) ($metricsDefaultFx ?? \App\Services\MetaCsvAdMetricsParser::DEFAULT_USD_TO_QAR);
    $stayInKpis = $stayInKpis ?? true;
    $fxDisplay = rtrim(rtrim(number_format($modalDefaultFx, 4, '.', ''), '0'), '.');
@endphp

<div class="modal fade" id="adCsvImportModal" tabindex="-1" aria-labelledby="adCsvImportModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content laleen-ad-modal">
            <div class="modal-header laleen-ad-modal-header">
                <div>
                    <h5 class="modal-title mb-0" id="adCsvImportModalLabel" style="color: #f8efe6; font-weight: 600;">Upload Meta CSV</h5>
                    <div class="laleen-row-sub mt-1">Direct Meta Ads Manager campaign export (.csv) &middot; Zero OCR, exact 27-column import</div>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <form id="adCsvImportForm"
                  method="POST"
                  action="{{ route('kpi.ad-metrics.upload-csv') }}"
                  enctype="multipart/form-data">
                @csrf
                <input type="hidden" name="workspace" value="{{ $modalWorkspace }}">
                <input type="hidden" name="region" value="{{ $modalRegion }}">
                <input type="hidden" name="stay_in_kpis" value="{{ $stayInKpis ? '1' : '0' }}">

                <div class="modal-body p-4">
                    <div id="adCsvAlertBox" class="laleen-inline-alert d-none mb-3" role="alert"></div>

                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                        @if ($modalWorkspace === 'salon')
                            <div class="d-flex align-items-center gap-2">
                                <label class="laleen-label mb-0" for="adCsvBranchSelect">Branch</label>
                                <select id="adCsvBranchSelect" name="branch" class="form-select form-select-sm laleen-input" style="width: auto; min-width: 150px;">
                                    <option value="both" {{ $modalBranch === 'both' ? 'selected' : '' }}>Both Branches</option>
                                    <option value="old_airport" {{ $modalBranch === 'old_airport' ? 'selected' : '' }}>Old Airport</option>
                                    <option value="wakrah" {{ $modalBranch === 'wakrah' ? 'selected' : '' }}>Al Wakrah</option>
                                </select>
                            </div>
                        @endif

                        <div class="laleen-live-fx-pill ms-auto" style="width: auto;" title="Used automatically when the uploaded CSV currency is USD">
                            <span class="laleen-fx-dot"></span>
                            <span>1 USD =</span>
                            <input type="number"
                                   step="0.0001"
                                   min="0.0001"
                                   name="fx_rate_to_local"
                                   id="adCsvFxRateInput"
                                   class="laleen-fx-bare-input"
                                   value="{{ $fxDisplay }}"
                                   aria-label="USD to {{ $modalLocalCurrency }} conversion rate">
                            <span>{{ $modalLocalCurrency }}</span>
                        </div>
                    </div>

                    <div id="adCsvDropzone" class="laleen-dropzone" tabindex="0">
                        <input type="file"
                               id="adCsvFileInput"
                               name="csv_file"
                               accept=".csv,.txt,text/csv,text/plain"
                               class="d-none">

                        <div id="adCsvDropzonePrompt">
                            <div style="font-size: 1.65rem; color: #e5b8a8; line-height: 1; margin-bottom: 8px;">
                                <i class="bx bx-spreadsheet"></i>
                            </div>
                            <div class="fw-medium" style="color: #f8efe6; font-size: 0.94rem;">
                                Drop Meta Ads Manager CSV here, or <span class="laleen-link-accent">browse file</span>
                            </div>
                            <div class="laleen-row-sub mt-2">
                                Reporting dates, currency (USD/QAR), and all 27 campaign metrics are detected automatically.
                            </div>
                        </div>

                        <div id="adCsvSelectedFileWrap" class="d-none">
                            <div class="d-flex align-items-center justify-content-between gap-2 flex-wrap px-2">
                                <span class="laleen-file-chip">
                                    <i class="bx bx-file-blank" style="color: #e5b8a8;"></i>
                                    <span id="adCsvSelectedFileName"></span>
                                    <small id="adCsvSelectedFileSize" style="color: #b8a29a;"></small>
                                    <button type="button" class="laleen-chip-remove" id="adCsvClearFileBtn" title="Remove file">&times;</button>
                                </span>
                                <button type="button" class="btn btn-sm laleen-ghost-btn" id="adCsvChangeFileBtn">Change File</button>
                            </div>
                        </div>
                    </div>

                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-3 laleen-row-sub">
                        <span>Accepted: <code>.csv</code> / <code>.txt</code> up to 10 MB</span>
                        <span>Re-uploading the same date range updates that snapshot cleanly</span>
                    </div>
                </div>

                <div class="modal-footer laleen-ad-modal-footer">
                    <div class="d-flex justify-content-end align-items-center gap-2 w-100">
                        <button type="button" class="btn btn-sm laleen-ghost-btn" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" id="adCsvSubmitBtn" class="btn btn-sm laleen-rose-btn">
                            <span id="adCsvSubmitLabel"><i class="bx bx-upload me-1"></i> Import CSV</span>
                            <span id="adCsvSubmitSpinner" class="d-none">
                                <span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>
                                Importing...
                            </span>
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
(function () {
    if (window.__laleenAdCsvModalBound) return;
    window.__laleenAdCsvModalBound = true;

    const el = (id) => document.getElementById(id);
    let selectedFile = null;

    function showAlert(message, type = 'error') {
        const box = el('adCsvAlertBox');
        if (!box) return;
        box.textContent = message;
        box.className = 'laleen-inline-alert mb-3 ' + (type === 'success' ? 'is-ok' : 'is-err');
        box.classList.remove('d-none');
    }

    function clearAlert() {
        el('adCsvAlertBox')?.classList.add('d-none');
    }

    function setLoading(isLoading) {
        const btn = el('adCsvSubmitBtn');
        if (btn) btn.disabled = isLoading;
        el('adCsvSubmitLabel')?.classList.toggle('d-none', isLoading);
        el('adCsvSubmitSpinner')?.classList.toggle('d-none', !isLoading);
    }

    function renderSelectedFile() {
        const prompt = el('adCsvDropzonePrompt');
        const wrap = el('adCsvSelectedFileWrap');
        const nameEl = el('adCsvSelectedFileName');
        const sizeEl = el('adCsvSelectedFileSize');

        if (!selectedFile) {
            wrap?.classList.add('d-none');
            prompt?.classList.remove('d-none');
            return;
        }

        if (nameEl) nameEl.textContent = selectedFile.name || 'meta-export.csv';
        if (sizeEl) {
            const kb = Math.max(1, Math.round(selectedFile.size / 1024));
            sizeEl.textContent = kb >= 1024 ? ((kb / 1024).toFixed(1) + ' MB') : (kb + ' KB');
        }
        prompt?.classList.add('d-none');
        wrap?.classList.remove('d-none');
    }

    function pickFile(file) {
        clearAlert();
        if (!file) {
            selectedFile = null;
            renderSelectedFile();
            return;
        }
        if (!/\.(csv|txt)$/i.test(file.name || '')) {
            showAlert('Only .csv or .txt Meta Ads Manager export files are supported.');
            return;
        }
        if (file.size > 10 * 1024 * 1024) {
            showAlert('CSV file exceeds the 10 MB limit.');
            return;
        }
        selectedFile = file;
        renderSelectedFile();
    }

    document.addEventListener('DOMContentLoaded', () => {
        const form = el('adCsvImportForm');
        const dropzone = el('adCsvDropzone');
        const fileInput = el('adCsvFileInput');
        const clearBtn = el('adCsvClearFileBtn');
        const changeBtn = el('adCsvChangeFileBtn');
        const modalEl = el('adCsvImportModal');

        if (!form || !dropzone || !fileInput) return;

        dropzone.addEventListener('click', (e) => {
            if (e.target.closest('button')) return;
            fileInput.click();
        });

        dropzone.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                fileInput.click();
            }
        });

        fileInput.addEventListener('change', () => {
            pickFile(fileInput.files?.[0] || null);
        });

        ['dragenter', 'dragover'].forEach((evt) => {
            dropzone.addEventListener(evt, (e) => {
                e.preventDefault();
                dropzone.classList.add('is-dragover');
            });
        });

        ['dragleave', 'drop'].forEach((evt) => {
            dropzone.addEventListener(evt, (e) => {
                e.preventDefault();
                dropzone.classList.remove('is-dragover');
            });
        });

        dropzone.addEventListener('drop', (e) => {
            const dropped = e.dataTransfer?.files?.[0] || null;
            if (dropped) {
                pickFile(dropped);
            }
        });

        clearBtn?.addEventListener('click', (e) => {
            e.stopPropagation();
            selectedFile = null;
            fileInput.value = '';
            clearAlert();
            renderSelectedFile();
        });

        changeBtn?.addEventListener('click', (e) => {
            e.stopPropagation();
            fileInput.click();
        });

        modalEl?.addEventListener('hidden.bs.modal', () => {
            selectedFile = null;
            fileInput.value = '';
            clearAlert();
            setLoading(false);
            renderSelectedFile();
        });

        form.addEventListener('submit', async (e) => {
            e.preventDefault();
            clearAlert();

            const fileToSend = selectedFile || fileInput.files?.[0] || null;
            if (!fileToSend) {
                showAlert('Please select a Meta Ads Manager CSV file to upload.');
                return;
            }

            const fd = new FormData(form);
            fd.set('csv_file', fileToSend, fileToSend.name);

            setLoading(true);
            try {
                const res = await fetch(form.action, {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: fd,
                });

                const payload = await res.json().catch(() => ({}));
                if (!res.ok || !payload.success) {
                    const firstFieldErr = payload.errors
                        ? Object.values(payload.errors).flat()[0]
                        : null;
                    showAlert(firstFieldErr || payload.message || 'Could not import the CSV file. Please verify the Meta Ads Manager export format.');
                    setLoading(false);
                    return;
                }

                showAlert(payload.message || 'Meta CSV imported successfully.', 'success');
                window.location.href = payload.redirect_url || window.location.href;
            } catch (err) {
                showAlert('Network error while uploading the CSV file. Please try again.');
                setLoading(false);
            }
        });
    });
})();
</script>
