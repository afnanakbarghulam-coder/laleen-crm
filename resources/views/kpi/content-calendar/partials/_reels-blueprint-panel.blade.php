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

    // Brand-agnostic Pillar color classification (mirrors Reel cards)
    $classifyBpPillar = static function (?string $pillar): string {
        $p = strtolower(trim((string) $pillar));
        if ($p === '') {
            return 'is-pillar-default';
        }
        if (str_contains($p, 'transform')) {
            return 'is-pillar-transformation';
        }
        if (str_contains($p, 'giveaway') || str_contains($p, 'offer') || str_contains($p, 'promo')) {
            return 'is-pillar-giveaway';
        }
        if (str_contains($p, 'problem') || str_contains($p, 'edu') || str_contains($p, 'tutorial') || str_contains($p, 'tip')) {
            return 'is-pillar-education';
        }
        if (str_contains($p, 'ugc') || str_contains($p, 'social proof') || str_contains($p, 'review') || str_contains($p, 'testimonial')) {
            return 'is-pillar-ugc';
        }
        if (str_contains($p, 'luxury') || str_contains($p, 'asmr') || str_contains($p, 'aesthetic') || str_contains($p, 'ritual')) {
            return 'is-pillar-luxury';
        }

        return 'is-pillar-default';
    };

    // Safe HTML-escaped key-spec bolding helpers
    $emphasizeCompliance = static function (?string $text): string {
        $safe = e((string) $text);

        return preg_replace(
            '/(100%\s+offer-free\s+and\s+price-free|Qatar\s+MOCI|MOCI-approved|maximum\s+of\s+\d+\s+hyper-local\s+hashtags|Instagram\s+Trial\s+Reels)/iu',
            '<strong class="mcc-bp-strong">$1</strong>',
            $safe
        ) ?? $safe;
    };

    $emphasizeMotion = static function (?string $text): string {
        $safe = e((string) $text);

        return preg_replace(
            '/(#[0-9A-Fa-f]{6}\b|(?:Hook|Body|Close)\s*\([^)]+\)|[\-\x{2212}\x{2013}]?\d+(?:\.\d+)?\s*LUFS\b|Permanently\s+ban)/iu',
            '<strong class="mcc-bp-strong">$1</strong>',
            $safe
        ) ?? $safe;
    };

    $emphasizeCoverRule = static function (?string $text): string {
        $safe = e((string) $text);

        return preg_replace(
            '/(9:16\s+vertical\s*\([^)]+\)|3:4\s*\([^)]+\)|~?\d+(?:\s*[\-\x{2013}]\s*\d+)?%\s*opacity|Montserrat\s+Bold|Playfair\s+Display\s+Regular|Top\s+Category\s+Label:|Main\s+Title:|#[0-9A-Fa-f]{6}\b|\b\d+\s*[×x]\s*\d+\s*px\b)/iu',
            '<strong class="mcc-bp-strong">$1</strong>',
            $safe
        ) ?? $safe;
    };
@endphp

<section class="mcc-bp-surface mb-4" data-bp-panel="reels" aria-label="Creative Bible and Strategy">
    <div class="mcc-bp-head">
        <button type="button" class="mcc-bp-head-trigger js-mcc-bp-collapse" aria-expanded="false">
            <h2 class="mcc-bp-title">Creative Bible &amp; Strategy</h2>
        </button>

        <div class="mcc-bp-head-right no-print">
            @if ($bp->sourcePdfUrl())
                <a href="{{ $bp->sourcePdfUrl() }}" target="_blank" rel="noopener noreferrer" class="mcc-bp-ghost-link">
                    View PDF
                </a>
            @endif
            <button type="button" class="mcc-bp-toggle-btn js-mcc-bp-collapse" aria-expanded="false">
                <span class="js-bp-toggle-label">Expand</span>
                <i class="bx bx-chevron-down mcc-bp-caret" aria-hidden="true"></i>
            </button>
        </div>
    </div>

    <div class="mcc-bp-body d-none">
        <div class="mcc-bp-underline-tabs no-print" role="tablist" data-bp-tab-group="reels-bp">
            @if ($hasStrategy)
                <button type="button" class="mcc-bp-utab {{ $defaultBpTab === 'strategy' ? 'is-active' : '' }}"
                        data-bp-tab="strategy" role="tab">
                    Strategy &amp; Pillars
                </button>
            @endif
            @if ($hasMood)
                <button type="button" class="mcc-bp-utab {{ $defaultBpTab === 'moodboard' ? 'is-active' : '' }}"
                        data-bp-tab="moodboard" role="tab">
                    Moodboard &amp; Palette
                </button>
            @endif
            @if ($hasBrief)
                <button type="button" class="mcc-bp-utab {{ $defaultBpTab === 'cover-brief' ? 'is-active' : '' }}"
                        data-bp-tab="cover-brief" role="tab">
                    Cover Editing Brief
                </button>
            @endif
        </div>

        {{-- SUB-TAB 1: STRATEGY & PILLARS --}}
        @if ($hasStrategy)
            <div class="mcc-bp-pane {{ $defaultBpTab === 'strategy' ? '' : 'd-none' }}" data-bp-pane="strategy">
                @if (filled($bp->title) || filled($bp->subtitle))
                    <div class="mcc-bp-doc-meta">
                        @if (filled($bp->title))
                            <div class="mcc-bp-doc-title">{{ $bp->title }}</div>
                        @endif
                        @if (filled($bp->subtitle))
                            <div class="mcc-bp-doc-sub">{{ $bp->subtitle }}</div>
                        @endif
                    </div>
                @endif

                @if (filled($bp->compliance_standard))
                    <div class="mcc-bp-callout">
                        <div class="mcc-bp-eyebrow is-blush">Compliance &amp; Distribution</div>
                        <p class="mcc-bp-note-prose">{!! $emphasizeCompliance($bp->compliance_standard) !!}</p>
                    </div>
                @endif

                @if (! empty($pillars))
                    <div class="mcc-bp-table-wrap">
                        <table class="mcc-bp-table mcc-bp-table-airy mcc-bp-table-tinted">
                            <thead>
                                <tr>
                                    <th style="width: 26%;">Pillar</th>
                                    <th style="width: 17%;">Mix</th>
                                    <th>Funnel Role &amp; Footage</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($pillars as $p)
                                    @php
                                        $pillarName = trim((string) ($p['pillar'] ?? ''));
                                        $pillarTone = $classifyBpPillar($pillarName);
                                        $mixPct = trim((string) ($p['mix'] ?? ''));
                                        $mixReels = trim((string) ($p['reels_per_month'] ?? ''));
                                    @endphp
                                    <tr>
                                        <td>
                                            @if ($pillarName !== '')
                                                <span class="mcc-reel-pillar-badge {{ $pillarTone }}">{{ $pillarName }}</span>
                                            @else
                                                <span style="color: #8c756d;">—</span>
                                            @endif
                                        </td>
                                        <td class="mcc-num text-nowrap">
                                            @if ($mixPct !== '' || $mixReels !== '')
                                                @if ($mixPct !== '')
                                                    <strong class="mcc-bp-mix-pct">{{ $mixPct }}</strong>
                                                @endif
                                                @if ($mixReels !== '')
                                                    <span class="mcc-bp-mix-reels">{{ $mixPct !== '' ? ' · ' : '' }}{{ $mixReels }}</span>
                                                @endif
                                            @else
                                                <span style="color: #8c756d;">—</span>
                                            @endif
                                        </td>
                                        <td style="color: #cfc0b9; line-height: 1.62;">{{ $p['funnel_role'] ?: '—' }}</td>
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
                    <p class="mcc-bp-lead-prose">{{ $mood['intro'] }}</p>
                @endif

                @if (! empty($swatches))
                    <div class="mcc-bp-eyebrow is-blush mb-3">Brand Color Palette</div>
                    <div class="mcc-swatch-grid-5">
                        @foreach ($swatches as $sw)
                            @php $hex = $sw['hex'] ?? '#E5B8A8'; @endphp
                            <div class="mcc-swatch-card">
                                <div class="mcc-swatch-col-head">
                                    <span class="mcc-swatch-dot" style="background: {{ $hex }};" aria-hidden="true"></span>
                                    <div class="min-w-0">
                                        <div class="mcc-swatch-role">{{ $sw['role'] ?? $hex }}</div>
                                        <div class="mcc-swatch-hex-mono is-crisp">{{ $hex }}</div>
                                    </div>
                                </div>
                                @if (! empty($sw['usage']))
                                    <div class="mcc-swatch-usage">{{ $sw['usage'] }}</div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endif

                @if (filled($mood['color_grading'] ?? null))
                    <div class="mcc-bp-hairline-tinted"></div>
                    <div class="mcc-bp-callout is-grading mb-0">
                        <div class="mcc-bp-eyebrow is-blush">Color Grading Standard</div>
                        <p class="mcc-bp-note-prose">{{ $mood['color_grading'] }}</p>
                    </div>
                @endif

                @if (filled($mood['typography'] ?? null) || filled($mood['pacing'] ?? null) || filled($mood['sonic_identity'] ?? null))
                    <div class="mcc-bp-hairline-tinted"></div>
                    <div class="mcc-bp-eyebrow is-blush mb-3">Video Motion, Pacing &amp; Sonic Identity</div>
                    <div class="mcc-bp-motion-3col">
                        @if (filled($mood['typography'] ?? null))
                            <div class="mcc-bp-spec-card">
                                <span class="mcc-bp-kv-key is-accent-blush">In-Video Typography</span>
                                <span class="mcc-bp-kv-val">{!! $emphasizeMotion($mood['typography']) !!}</span>
                            </div>
                        @endif
                        @if (filled($mood['pacing'] ?? null))
                            <div class="mcc-bp-spec-card">
                                <span class="mcc-bp-kv-key is-accent-amber">Pacing</span>
                                <span class="mcc-bp-kv-val">{!! $emphasizeMotion($mood['pacing']) !!}</span>
                            </div>
                        @endif
                        @if (filled($mood['sonic_identity'] ?? null))
                            <div class="mcc-bp-spec-card">
                                <span class="mcc-bp-kv-key is-accent-sky">Sonic Identity</span>
                                <span class="mcc-bp-kv-val">{!! $emphasizeMotion($mood['sonic_identity']) !!}</span>
                            </div>
                        @endif
                    </div>
                @endif
            </div>
        @endif

        {{-- SUB-TAB 3: COVER EDITING BRIEF (BALANCED 2-SIDE EDITORIAL LAYOUT) --}}
        @if ($hasBrief)
            <div class="mcc-bp-pane {{ $defaultBpTab === 'cover-brief' ? '' : 'd-none' }}" data-bp-pane="cover-brief">
                <div class="mcc-cover-brief-split">
                    {{-- Left (~65%): 5 Editing Rules in subtly bordered cards --}}
                    <div class="mcc-cover-brief-rules">
                        @if (filled($coverBrief['size_safe_zone'] ?? null))
                            <div class="mcc-bp-spec-card">
                                <span class="mcc-bp-kv-key is-accent-blush">Size &amp; Safe Zone</span>
                                <span class="mcc-bp-kv-val">{!! $emphasizeCoverRule($coverBrief['size_safe_zone']) !!}</span>
                            </div>
                        @endif
                        @if (filled($coverBrief['framing_eyeline'] ?? null))
                            <div class="mcc-bp-spec-card">
                                <span class="mcc-bp-kv-key is-accent-blush">Framing &amp; Eye-Line</span>
                                <span class="mcc-bp-kv-val">{!! $emphasizeCoverRule($coverBrief['framing_eyeline']) !!}</span>
                            </div>
                        @endif
                        @if (filled($coverBrief['bottom_layer'] ?? null))
                            <div class="mcc-bp-spec-card">
                                <span class="mcc-bp-kv-key is-accent-blush">Bottom Gradient Layer</span>
                                <span class="mcc-bp-kv-val">{!! $emphasizeCoverRule($coverBrief['bottom_layer']) !!}</span>
                            </div>
                        @endif
                        @if (filled($coverBrief['typography_lockup'] ?? null))
                            <div class="mcc-bp-spec-card">
                                <span class="mcc-bp-kv-key is-accent-blush">Two-Tier Typography Lockup</span>
                                <span class="mcc-bp-kv-val">{!! $emphasizeCoverRule($coverBrief['typography_lockup']) !!}</span>
                            </div>
                        @endif
                        @if (filled($coverBrief['cleanup_rules'] ?? null))
                            <div class="mcc-bp-spec-card mcc-cover-rule-span">
                                <span class="mcc-bp-kv-key is-accent-blush">Cleanup Rules</span>
                                <span class="mcc-bp-kv-val">{!! $emphasizeCoverRule($coverBrief['cleanup_rules']) !!}</span>
                            </div>
                        @endif
                    </div>

                    {{-- Right (~35%): Approved Visual Reference Phone Mockup + Click-to-Zoom Lightbox + Caption --}}
                    <div class="mcc-cover-brief-visual">
                        <div class="mcc-bp-eyebrow is-blush mb-2">Approved Visual Reference</div>
                        @if ($bp->visualReferenceImageUrl())
                            <button type="button"
                                    class="mcc-visual-zoom-trigger js-mcc-open-lightbox"
                                    data-lightbox-src="{{ $bp->visualReferenceImageUrl() }}"
                                    data-lightbox-caption="{{ $coverBrief['visual_reference_caption'] ?? 'Approved Visual Reference Grid' }}"
                                    title="Click to zoom visual reference">
                                <img src="{{ $bp->visualReferenceImageUrl() }}" alt="Approved Visual Reference Grid" loading="lazy">
                                <span class="mcc-visual-zoom-hint no-print"><i class="bx bx-zoom-in"></i> Zoom</span>
                            </button>
                        @elseif ($bp->sourcePdfUrl())
                            <a href="{{ $bp->sourcePdfUrl() }}" target="_blank" rel="noopener noreferrer" class="mcc-bp-ghost-link mb-2 d-inline-flex">
                                Open Source PDF &nearr;
                            </a>
                        @endif

                        @if (filled($coverBrief['visual_reference_caption'] ?? null))
                            <p class="mcc-cover-visual-caption">{{ $coverBrief['visual_reference_caption'] }}</p>
                        @endif
                    </div>
                </div>
            </div>
        @endif
    </div>
</section>
