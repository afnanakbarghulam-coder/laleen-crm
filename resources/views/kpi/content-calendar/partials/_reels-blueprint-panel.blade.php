@php
    /** @var \App\Models\MonthlyContentPlanBlueprint $bp */
    $bp = $reelsBlueprint;
    $pillars = is_array($bp->pillar_architecture) ? $bp->pillar_architecture : [];
    $mood = is_array($bp->editorial_moodboard) ? $bp->editorial_moodboard : [];
    $swatches = is_array($mood['color_palette'] ?? null) ? $mood['color_palette'] : [];
    $coverBrief = is_array($mood['cover_brief'] ?? null) ? $mood['cover_brief'] : [];
    $hasStrategy = filled($bp->compliance_standard) || ! empty($pillars);
    $hasMood = ! empty($swatches) || filled($mood['color_grading'] ?? null) || filled($mood['typography'] ?? null) || filled($mood['pacing'] ?? null) || filled($mood['sonic_identity'] ?? null);
    $hasBrief = ! empty(array_filter($coverBrief)) || $bp->hasVisualReferenceImage() || $bp->hasSourcePdf();
    $defaultBpTab = $hasStrategy ? 'strategy' : ($hasMood ? 'moodboard' : 'cover-brief');

    $summaryParts = [];
    if (! empty($pillars)) {
        $summaryParts[] = count($pillars) . ' Pillars';
    }
    if (! empty($swatches)) {
        $summaryParts[] = count($swatches) . ' Swatches';
    }
    if (! empty(array_filter($coverBrief))) {
        $summaryParts[] = 'Cover Brief';
    }
@endphp

<section class="mcc-bp-surface mb-3" data-bp-panel="reels" aria-label="Brand Creative Bible and Strategy">
    <div class="mcc-bp-head">
        <div class="mcc-bp-head-left">
            <span class="mcc-bp-icon"><i class="bx bx-palette"></i></span>
            <div>
                <div class="d-flex align-items-center flex-wrap gap-2">
                    <h2 class="mcc-bp-title">Brand Creative Bible &amp; Strategy</h2>
                    @if (! empty($summaryParts))
                        <span class="mcc-muted-pill is-champagne">{{ implode(' · ', $summaryParts) }}</span>
                    @endif
                </div>
                @if (filled($bp->subtitle))
                    <p class="mcc-bp-sub">{{ $bp->subtitle }}</p>
                @endif
            </div>
        </div>

        <div class="mcc-bp-head-right no-print">
            @if ($bp->sourcePdfUrl())
                <a href="{{ $bp->sourcePdfUrl() }}" target="_blank" rel="noopener noreferrer" class="mcc-btn-ghost mcc-btn-xs">
                    <i class="bx bxs-file-pdf"></i> View Original PDF
                </a>
            @endif
            <button type="button" class="mcc-text-btn js-mcc-bp-collapse" aria-expanded="true">
                Collapse
            </button>
        </div>
    </div>

    <div class="mcc-bp-body">
        <div class="mcc-bp-tabs no-print" role="tablist" data-bp-tab-group="reels-bp">
            @if ($hasStrategy)
                <button type="button" class="mcc-bp-tab {{ $defaultBpTab === 'strategy' ? 'is-active' : '' }}"
                        data-bp-tab="strategy" role="tab">
                    Strategy &amp; Pillars
                </button>
            @endif
            @if ($hasMood)
                <button type="button" class="mcc-bp-tab {{ $defaultBpTab === 'moodboard' ? 'is-active' : '' }}"
                        data-bp-tab="moodboard" role="tab">
                    Moodboard &amp; Palette
                </button>
            @endif
            @if ($hasBrief)
                <button type="button" class="mcc-bp-tab {{ $defaultBpTab === 'cover-brief' ? 'is-active' : '' }}"
                        data-bp-tab="cover-brief" role="tab">
                    Cover Editing Brief
                </button>
            @endif
        </div>

        {{-- SUB-TAB 1: STRATEGY & PILLARS --}}
        @if ($hasStrategy)
            <div class="mcc-bp-pane {{ $defaultBpTab === 'strategy' ? '' : 'd-none' }}" data-bp-pane="strategy">
                @if (filled($bp->compliance_standard))
                    <div class="mcc-bp-prose-block">
                        <div class="mcc-bp-eyebrow">Compliance Standard</div>
                        <p class="mcc-bp-prose">{{ $bp->compliance_standard }}</p>
                    </div>
                @endif

                @if (! empty($pillars))
                    <div class="mcc-bp-table-wrap">
                        <table class="mcc-bp-table">
                            <thead>
                                <tr>
                                    <th>Content Pillar</th>
                                    <th>Mix</th>
                                    <th>Reels / Mo</th>
                                    <th>Funnel Role &amp; Primary Footage</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($pillars as $p)
                                    <tr>
                                        <td class="fw-semibold" style="color: #f8efe6;">{{ $p['pillar'] ?? '—' }}</td>
                                        <td>
                                            @if (! empty($p['mix']))
                                                <span class="mcc-muted-pill is-rose mcc-num">{{ $p['mix'] }}</span>
                                            @else
                                                <span style="color: #8c756d;">—</span>
                                            @endif
                                        </td>
                                        <td class="mcc-num text-nowrap" style="color: #f3d9a4;">{{ $p['reels_per_month'] ?: '—' }}</td>
                                        <td style="color: #d8c2b9;">{{ $p['funnel_role'] ?: '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        @endif

        {{-- SUB-TAB 2: MOODBOARD & PALETTE --}}
        @if ($hasMood)
            <div class="mcc-bp-pane {{ $defaultBpTab === 'moodboard' ? '' : 'd-none' }}" data-bp-pane="moodboard">
                @if (filled($mood['intro'] ?? null))
                    <p class="mcc-bp-prose mb-3">{{ $mood['intro'] }}</p>
                @endif

                @if (! empty($swatches))
                    <div class="mcc-bp-eyebrow mb-2">Brand Color Palette</div>
                    <div class="mcc-swatch-grid">
                        @foreach ($swatches as $sw)
                            @php $hex = $sw['hex'] ?? '#E5B8A8'; @endphp
                            <div class="mcc-swatch-item">
                                <span class="mcc-swatch-circle" style="background: {{ $hex }};" aria-hidden="true"></span>
                                <div class="mcc-swatch-meta">
                                    <div class="mcc-swatch-top">
                                        <span class="mcc-swatch-role">{{ $sw['role'] ?? $hex }}</span>
                                        <code class="mcc-swatch-hex">{{ $hex }}</code>
                                    </div>
                                    @if (! empty($sw['usage']))
                                        <div class="mcc-swatch-usage">{{ $sw['usage'] }}</div>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif

                @if (filled($mood['color_grading'] ?? null))
                    <div class="mcc-bp-hairline"></div>
                    <div class="mcc-bp-prose-block">
                        <div class="mcc-bp-eyebrow">Color Grading Standard</div>
                        <p class="mcc-bp-prose">{{ $mood['color_grading'] }}</p>
                    </div>
                @endif

                @if (filled($mood['typography'] ?? null) || filled($mood['pacing'] ?? null) || filled($mood['sonic_identity'] ?? null))
                    <div class="mcc-bp-hairline"></div>
                    <div class="mcc-bp-eyebrow mb-2">Video Motion, Pacing &amp; Sonic Identity</div>
                    <div class="mcc-bp-kv-grid">
                        @if (filled($mood['typography'] ?? null))
                            <div class="mcc-bp-kv">
                                <span class="mcc-bp-kv-key">In-Video Typography</span>
                                <span class="mcc-bp-kv-val">{{ $mood['typography'] }}</span>
                            </div>
                        @endif
                        @if (filled($mood['pacing'] ?? null))
                            <div class="mcc-bp-kv">
                                <span class="mcc-bp-kv-key">Pacing</span>
                                <span class="mcc-bp-kv-val">{{ $mood['pacing'] }}</span>
                            </div>
                        @endif
                        @if (filled($mood['sonic_identity'] ?? null))
                            <div class="mcc-bp-kv">
                                <span class="mcc-bp-kv-key">Sonic Identity</span>
                                <span class="mcc-bp-kv-val">{{ $mood['sonic_identity'] }}</span>
                            </div>
                        @endif
                    </div>
                @endif
            </div>
        @endif

        {{-- SUB-TAB 3: COVER EDITING BRIEF --}}
        @if ($hasBrief)
            <div class="mcc-bp-pane {{ $defaultBpTab === 'cover-brief' ? '' : 'd-none' }}" data-bp-pane="cover-brief">
                <div class="mcc-bp-kv-grid">
                    @if (filled($coverBrief['size_safe_zone'] ?? null))
                        <div class="mcc-bp-kv">
                            <span class="mcc-bp-kv-key">Size &amp; Safe Zone</span>
                            <span class="mcc-bp-kv-val">{{ $coverBrief['size_safe_zone'] }}</span>
                        </div>
                    @endif
                    @if (filled($coverBrief['framing_eyeline'] ?? null))
                        <div class="mcc-bp-kv">
                            <span class="mcc-bp-kv-key">Framing &amp; Eye-Line</span>
                            <span class="mcc-bp-kv-val">{{ $coverBrief['framing_eyeline'] }}</span>
                        </div>
                    @endif
                    @if (filled($coverBrief['bottom_layer'] ?? null))
                        <div class="mcc-bp-kv">
                            <span class="mcc-bp-kv-key">Bottom Gradient Layer</span>
                            <span class="mcc-bp-kv-val">{{ $coverBrief['bottom_layer'] }}</span>
                        </div>
                    @endif
                    @if (filled($coverBrief['typography_lockup'] ?? null))
                        <div class="mcc-bp-kv">
                            <span class="mcc-bp-kv-key">Two-Tier Typography Lockup</span>
                            <span class="mcc-bp-kv-val">{{ $coverBrief['typography_lockup'] }}</span>
                        </div>
                    @endif
                    @if (filled($coverBrief['cleanup_rules'] ?? null))
                        <div class="mcc-bp-kv">
                            <span class="mcc-bp-kv-key">Cleanup Rules</span>
                            <span class="mcc-bp-kv-val">{{ $coverBrief['cleanup_rules'] }}</span>
                        </div>
                    @endif
                    @if (filled($coverBrief['visual_reference_caption'] ?? null))
                        <div class="mcc-bp-kv">
                            <span class="mcc-bp-kv-key">Approved Visual Reference</span>
                            <span class="mcc-bp-kv-val">{{ $coverBrief['visual_reference_caption'] }}</span>
                        </div>
                    @endif
                </div>

                @if ($bp->visualReferenceImageUrl())
                    <div class="mcc-bp-hairline"></div>
                    <div class="mcc-bp-visual-ref">
                        <img src="{{ $bp->visualReferenceImageUrl() }}" alt="Approved Visual Reference Grid" loading="lazy">
                    </div>
                @elseif ($bp->sourcePdfUrl())
                    <div class="mcc-bp-hairline"></div>
                    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                        <span class="mcc-bp-sub">Open the original uploaded PDF to inspect the full editorial moodboard &amp; visual cover reference.</span>
                        <a href="{{ $bp->sourcePdfUrl() }}" target="_blank" rel="noopener noreferrer" class="mcc-btn-ghost mcc-btn-xs">
                            <i class="bx bxs-file-pdf"></i> Open Source PDF &nearr;
                        </a>
                    </div>
                @endif
            </div>
        @endif
    </div>
</section>
