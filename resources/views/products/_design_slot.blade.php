<div class="laleen-rd-design-slot"
     data-design-slot="{{ $design['type'] }}"
     data-design-label="{{ $design['label'] }}"
     data-upload-url="{{ $design['upload_url'] }}"
     data-remove-url="{{ $design['remove_url'] }}">
    @if ($design['has_design'])
        <div class="laleen-rd-design-wrap">
            <button type="button"
                    class="laleen-rd-design-chip"
                    data-design-preview-btn
                    data-preview-url="{{ $design['preview_url'] }}"
                    data-download-url="{{ $design['download_url'] }}"
                    data-file-name="{{ $design['name'] }}"
                    data-design-label="{{ $design['label'] }}"
                    data-is-image="{{ $design['is_image'] ? '1' : '0' }}"
                    title="Preview {{ $design['name'] }}">
                @if ($design['is_image'])
                    <img src="{{ $design['preview_url'] }}" alt="" class="laleen-rd-design-thumb">
                @else
                    <span class="laleen-rd-pdf-badge">PDF</span>
                @endif
                <span class="laleen-rd-design-name">{{ $design['name'] }}</span>
            </button>

            @if ($canEditProducts)
                <span class="laleen-rd-design-actions no-print" data-design-actions>
                    <button type="button"
                            class="laleen-rd-design-icon-btn"
                            data-design-trigger-upload
                            title="Replace {{ strtolower($design['label']) }}"
                            aria-label="Replace {{ $productName }} {{ $marketLabel }} {{ strtolower($design['label']) }}">&uarr;</button>
                    <button type="button"
                            class="laleen-rd-design-icon-btn is-danger"
                            data-design-ask-remove
                            title="Remove {{ strtolower($design['label']) }}"
                            aria-label="Remove {{ $productName }} {{ $marketLabel }} {{ strtolower($design['label']) }}">&times;</button>
                </span>
                <span class="laleen-rd-inline-confirm d-none no-print" data-design-remove-confirm>
                    <button type="button" class="laleen-rd-confirm-link" data-design-confirm-remove>Remove</button>
                    <button type="button" class="laleen-rd-cancel-link" data-design-cancel-remove aria-label="Cancel">&times;</button>
                </span>
            @endif
        </div>
    @elseif ($canEditProducts)
        <button type="button"
                class="laleen-rd-upload-btn no-print"
                data-design-trigger-upload
                aria-label="Upload {{ $productName }} {{ $marketLabel }} {{ strtolower($design['label']) }}">&uarr; Upload</button>
    @else
        <span class="laleen-rd-blocked">&mdash;</span>
    @endif

    @if ($canEditProducts)
        <input type="file"
               class="d-none"
               accept=".pdf,.png,.jpg,.jpeg,.webp,.svg"
               data-design-file-input>
    @endif
</div>
