@php
    /** @var \App\Models\MonthlyContentPlanBlueprint $sbp */
    $sbp = $storiesBlueprint;
    $brandKey = $activeBrand ?? $sbp->brand ?? \App\Support\ContentCalendarBrand::SALON;
    $rotation = is_array($sbp->weekly_master_rotation) ? $sbp->weekly_master_rotation : [];
    $templates = is_array($sbp->template_reference) ? $sbp->template_reference : [];
    $hasRotation = ! empty($rotation);
    $hasTemplates = ! empty($templates);
    $hasCampaign = filled($sbp->campaign_banner);
    $isFunnelRotation = $hasRotation && (($rotation[0]['row_type'] ?? null) === 'funnel_slot');
    $defaultStoryTab = $hasRotation ? 'rotation' : ($hasTemplates ? 'templates' : 'campaign');

    $rotationTabLabel = $isFunnelRotation ? 'Daily 4-Act Funnel' : 'Master Rotation';
    $templatesCount = count($templates);
    $templatesTabLabel = $templatesCount > 0
        ? ($templatesCount . '-Template Reference')
        : 'Template Reference';

    // Brand-aware Story Categories (dynamically enriched from Daily 4-Act Funnel when present)
    $resolvedCategories = $slotCategories
        ?? \App\Models\MonthlyStorySlot::categoriesForBrand($brandKey, $rotation);

    // Detect whether column 3 in Template Reference contains slug IDs (e.g. "salon-story1-center-lift") or human Template Names (e.g. "Kinetic Botanical Explainer")
    $usesSlugCompositionIds = false;
    foreach ($templates as $tSample) {
        $cid = trim((string) ($tSample['composition_id'] ?? ''));
        if ($cid !== '' && ! str_contains($cid, ' ') && (str_contains($cid, '-') || str_contains($cid, '_'))) {
            $usesSlugCompositionIds = true;
            break;
        }
    }
    $tplCol3Heading = $usesSlugCompositionIds ? 'Starter Composition ID' : 'Template Name';

    // Map any slot ("S1"–"S5" / "Story 1") or code ("1A"–"5D" / "1Q"–"4Q") to slot integer 1..5
    $resolveSlotIndex = static function (?string $slotOrCode): ?int {
        $clean = strtoupper(trim((string) $slotOrCode));
        if (preg_match('/^(?:STORY\s*|S)?([1-5])/', $clean, $m)) {
            return (int) $m[1];
        }

        return null;
    };

    $toneForSlot = static function (?int $slotIdx) use ($resolvedCategories, $brandKey, $rotation): string {
        if ($slotIdx === null) {
            return 'blush';
        }

        return $resolvedCategories[$slotIdx]['tone']
            ?? \App\Models\MonthlyStorySlot::toneForSlot($slotIdx, $brandKey, $rotation);
    };

    $labelForSlot = static function (?int $slotIdx) use ($resolvedCategories, $brandKey, $rotation): ?string {
        if ($slotIdx === null) {
            return null;
        }

        return $resolvedCategories[$slotIdx]['label']
            ?? \App\Models\MonthlyStorySlot::typeLabelForSlot($slotIdx, $brandKey, $rotation);
    };

    // Safe bolding for currency amounts, phone numbers, and key campaign metrics
    $emphasizeCampaignText = static function (?string $text): string {
        $safe = e(trim((string) $text));

        return preg_replace(
            '/(\+\d{1,3}(?:[\s\-]?\d{2,4}){2,4}|\b\d[\d,]*(?:\.\d+)?\s*(?:QAR|PKR|USD|AED|SAR|GBP|EUR)\b|(?:Rs\.?|PKR|QAR)\s*\d[\d,]*(?:\.\d+)?\b|\[Rs\.\s*Price\]|\bTRIAL\s+BATCH\s+EARLY\s+TESTER\b|\bDays?\s+\d+(?:\s*[\-\x{2013}]\s*\d+)?\b|\b\d+\s+(?:Lucky\s+Winners?|days?|friends?)\b)/iu',
            '<strong class="mcc-bp-strong">$1</strong>',
            $safe
        ) ?? $safe;
    };

    // Highlight template range tokens inside Funnel Template Pool strings (e.g. "1A–1Q", "2A–2C", "3A–3C", "4A–4Q")
    $formatTemplatePool = static function (?string $poolText, string $tone): string {
        $safe = e(trim((string) $poolText));

        return preg_replace(
            '/\b([1-5][A-Z](?:\s*[\-\x{2013}]\s*[1-5][A-Z])?)\b/u',
            '<span class="mcc-stack-code-pill mcc-num is-tone-' . e($tone) . '">$1</span>',
            $safe
        ) ?? $safe;
    };

    // Brand-agnostic campaign / phase-lock banner parser
    $campaignParsed = [
        'eyebrow' => 'Active Campaign',
        'title' => null,
        'badge' => null,
        'segments' => [],
        'fallback' => null,
    ];
    $campaignTabLabel = 'Active Campaign';

    if ($hasCampaign) {
        $rawCampaign = trim((string) $sbp->campaign_banner);
        $bodyText = $rawCampaign;

        // Format A: Phase 1 Lock / Phase 2 Unlock launch guardrail callout (e.g. Laleen Rituals)
        if (preg_match('/Phase\s+1\s+Lock\b(.+?)\bPhase\s+2\s+Unlock\b(.+)$/isu', $rawCampaign, $phm)) {
            $campaignTabLabel = 'Phase Rules';
            $campaignParsed['eyebrow'] = 'Launch Guardrails';
            $campaignParsed['title'] = 'Phase 1 Lock & Phase 2 Unlock Rules';

            $p1Raw = trim($phm[1]);
            $p1Label = 'Phase 1 Lock';
            if (preg_match('/^\(\s*([^)]+)\s*\)\s*[:\-—]\s*(.+)$/us', $p1Raw, $p1m)) {
                $p1Label = 'Phase 1 · ' . trim(preg_replace('/\s*·\s*Pre-Launch$/i', '', $p1m[1]) ?? $p1m[1]);
                $p1Raw = trim($p1m[2]);
            } else {
                $p1Raw = ltrim($p1Raw, " \t:-—");
            }

            $p2Raw = trim($phm[2]);
            $p2Label = 'Phase 2 Unlock';
            if (preg_match('/^\(\s*([^)]+)\s*\)\s*[:\-—]\s*(.+)$/us', $p2Raw, $p2m)) {
                $p2Label = 'Phase 2 · ' . trim(preg_replace('/\s*·\s*Official\s+Launch$/i', '', $p2m[1]) ?? $p2m[1]);
                $p2Raw = trim($p2m[2]);
            } else {
                $p2Raw = ltrim($p2Raw, " \t:-—");
            }

            $campaignParsed['badge'] = '2-Phase Rollout';
            $campaignParsed['segments'] = [
                ['label' => $p1Label, 'text' => $p1Raw],
                ['label' => $p2Label, 'text' => $p2Raw],
            ];
        } else {
            // Format B: Giveaway / Promo Banner (e.g. Laleen Beauty Salon)
            if (preg_match('/^([^:]{4,120}):\s*(.+)$/us', $rawCampaign, $tm)) {
                $titleCand = trim($tm[1]);
                $bodyText = trim($tm[2]);
                if (preg_match('/^(.+?)\s*\(([^()]{3,60})\)\s*$/u', $titleCand, $bm)) {
                    $campaignParsed['title'] = trim($bm[1]);
                    $campaignParsed['badge'] = trim($bm[2]);
                } else {
                    $campaignParsed['title'] = $titleCand;
                }
            }

            $segments = [];
            if (preg_match('/^(.*?)\b(Entry|How to Enter|Mechanics|Rules):\s*(.+)$/ius', $bodyText, $em)) {
                $prizePart = trim($em[1]);
                $entryRest = trim($em[3]);
                if ($prizePart !== '') {
                    $segments[] = ['label' => 'Prize & Offer', 'text' => $prizePart];
                }

                if (preg_match('/^(.*?[.!?]["\']?)\s+((?:Open to|Eligibility|Valid|Redeem|Terms|Winner|Available)\b.+)$/ius', $entryRest, $eligM)) {
                    $segments[] = ['label' => 'Entry', 'text' => trim($eligM[1])];
                    $segments[] = ['label' => 'Eligibility & Redemption', 'text' => trim($eligM[2])];
                } else {
                    $segments[] = ['label' => 'Entry', 'text' => $entryRest];
                }
            }

            if (! empty($segments)) {
                $campaignParsed['segments'] = $segments;
            } else {
                $campaignParsed['fallback'] = $bodyText;
            }
        }
    }
@endphp

<section class="mcc-bp-surface mb-4" data-bp-panel="stories" aria-label="Story Blueprint and Standards">
    <div class="mcc-bp-head">
        <button type="button" class="mcc-bp-head-trigger js-mcc-bp-collapse" aria-expanded="false">
            <h2 class="mcc-bp-title">Story Blueprint &amp; Standards</h2>
        </button>

        <div class="mcc-bp-head-right no-print">
            @if ($sbp->sourcePdfUrl())
                <a href="{{ $sbp->sourcePdfUrl() }}" target="_blank" rel="noopener noreferrer" class="mcc-bp-ghost-link">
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
        @if ($hasRotation || $hasTemplates || $hasCampaign)
            <div class="mcc-bp-underline-tabs no-print" role="tablist" data-bp-tab-group="stories-bp">
                @if ($hasRotation)
                    <button type="button" class="mcc-bp-utab {{ $defaultStoryTab === 'rotation' ? 'is-active' : '' }}"
                            data-bp-tab="rotation" role="tab">
                        {{ $rotationTabLabel }}
                    </button>
                @endif
                @if ($hasTemplates)
                    <button type="button" class="mcc-bp-utab {{ $defaultStoryTab === 'templates' ? 'is-active' : '' }}"
                            data-bp-tab="templates" role="tab">
                        {{ $templatesTabLabel }}
                    </button>
                @endif
                @if ($hasCampaign)
                    <button type="button" class="mcc-bp-utab {{ $defaultStoryTab === 'campaign' ? 'is-active' : '' }}"
                            data-bp-tab="campaign" role="tab">
                        {{ $campaignTabLabel }}
                    </button>
                @endif
            </div>
        @endif

        {{-- SUB-TAB 1: MASTER ROTATION (SALON MON–SUN) OR DAILY 4-ACT FUNNEL (RITUALS S1–S4) --}}
        @if ($hasRotation)
            <div class="mcc-bp-pane {{ $defaultStoryTab === 'rotation' ? '' : 'd-none' }}" data-bp-pane="rotation">
                {{-- Brand-Aware Compact Single-Line Story Category Legend --}}
                <div class="mcc-story-legend-bar" aria-label="Story Category Legend">
                    @foreach ($resolvedCategories as $sIdx => $catMeta)
                        <span class="mcc-slot-type-pill is-tone-{{ $catMeta['tone'] }} mcc-legend-pill">
                            <span class="mcc-num opacity-75">S{{ $sIdx }}</span> {{ $catMeta['label'] }}
                        </span>
                    @endforeach
                </div>

                <div class="mcc-bp-table-wrap">
                    @if ($isFunnelRotation)
                        <table class="mcc-bp-table mcc-bp-table-airy mcc-bp-table-tinted">
                            <thead>
                                <tr>
                                    <th style="width: 19%;">Slot</th>
                                    <th style="width: 13%;">Posting Time</th>
                                    <th style="width: 24%;">Funnel Role</th>
                                    <th style="width: 23%;">Template Pool</th>
                                    <th>Instagram Sticker / Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($rotation as $rot)
                                    @php
                                        $sNum = (int) ($rot['slot_number'] ?? $resolveSlotIndex($rot['slot'] ?? null) ?? 1);
                                        $sTone = $toneForSlot($sNum);
                                        $sLabel = $labelForSlot($sNum);
                                        $roleRaw = trim((string) ($rot['funnel_role'] ?? $rot['service_focus'] ?? ''));
                                        // Strip redundant "Hook: " / "Review: " prefix already shown cleanly in the Slot category badge
                                        $roleDesc = $sLabel
                                            ? trim((string) preg_replace('/^' . preg_quote($sLabel, '/') . '\s*:\s*/i', '', $roleRaw))
                                            : $roleRaw;
                                    @endphp
                                    <tr>
                                        <td class="text-nowrap">
                                            <div class="mcc-tpl-slot-cell">
                                                <span class="mcc-tpl-slot-num mcc-num">S{{ $sNum }}</span>
                                                @if ($sLabel)
                                                    <span class="mcc-slot-type-pill is-tone-{{ $sTone }}">{{ $sLabel }}</span>
                                                @endif
                                            </div>
                                        </td>
                                        <td class="mcc-num fw-semibold text-nowrap" style="color: #f8efe6;">
                                            {{ $rot['posting_time'] ?? $rot['dm_keyword'] ?? '—' }}
                                        </td>
                                        <td style="color: #e4d4cc; line-height: 1.55;">
                                            {{ $roleDesc !== '' ? $roleDesc : '—' }}
                                        </td>
                                        <td style="color: #cfc0b9; line-height: 1.65;">
                                            @if (! empty($rot['template_pool']))
                                                {!! $formatTemplatePool($rot['template_pool'], $sTone) !!}
                                            @else
                                                <span style="color: #8c756d;">—</span>
                                            @endif
                                        </td>
                                        <td style="color: #c2aea6; line-height: 1.55;">
                                            {{ $rot['sticker_action'] ?? $rot['story5_sticker'] ?? '—' }}
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @else
                        <table class="mcc-bp-table mcc-bp-table-airy mcc-bp-table-tinted">
                            <thead>
                                <tr>
                                    <th style="width: 11%;">Day</th>
                                    <th style="width: 26%;">Service Focus</th>
                                    <th style="width: 22%;">Template Stack</th>
                                    <th style="width: 12%;">CTA / Keyword</th>
                                    <th>Story 5 Sticker</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($rotation as $rot)
                                    @php
                                        $stackTokens = array_values(array_filter(preg_split('/[\s,·•]+/', (string) ($rot['template_stack'] ?? '')) ?: []));
                                        $dmKeyword = trim((string) ($rot['dm_keyword'] ?? ''));
                                    @endphp
                                    <tr>
                                        <td class="fw-bold text-nowrap" style="color: #ffffff;">{{ $rot['day'] ?? '—' }}</td>
                                        <td style="color: #e4d4cc;">{{ $rot['service_focus'] ?: '—' }}</td>
                                        <td class="text-nowrap">
                                            @if (! empty($stackTokens))
                                                <div class="mcc-stack-pills-row">
                                                    @foreach ($stackTokens as $tok)
                                                        @php
                                                            $sNum = $resolveSlotIndex($tok);
                                                            $tokTone = $toneForSlot($sNum);
                                                        @endphp
                                                        <span class="mcc-stack-code-pill mcc-num is-tone-{{ $tokTone }}">{{ strtoupper($tok) }}</span>
                                                    @endforeach
                                                </div>
                                            @else
                                                <span style="color: #8c756d;">—</span>
                                            @endif
                                        </td>
                                        <td class="text-nowrap">
                                            @if ($dmKeyword !== '')
                                                <span class="mcc-keyword-pill">{{ $dmKeyword }}</span>
                                            @else
                                                <span style="color: #8c756d;">—</span>
                                            @endif
                                        </td>
                                        <td style="color: #c2aea6;">{{ $rot['story5_sticker'] ?: '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                </div>
            </div>
        @endif

        {{-- SUB-TAB 2: TEMPLATE REFERENCE (13 LOCKED FOR SALON / 40 LOCKED FOR RITUALS) --}}
        @if ($hasTemplates)
            <div class="mcc-bp-pane {{ $defaultStoryTab === 'templates' ? '' : 'd-none' }}" data-bp-pane="templates">
                <div class="mcc-bp-table-wrap">
                    <table class="mcc-bp-table mcc-bp-table-airy mcc-bp-table-templates">
                        <thead>
                            <tr>
                                <th style="width: 19%;">Slot</th>
                                <th style="width: 8%;">Code</th>
                                <th style="width: 26%;">{{ $tplCol3Heading }}</th>
                                <th>Locked Design &amp; Usage Standard</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($templates as $tIdx => $tpl)
                                @php
                                    $slotRaw = trim((string) ($tpl['slot'] ?? ''));
                                    $codeRaw = strtoupper(trim((string) ($tpl['code'] ?? '')));
                                    $slotIdx = $resolveSlotIndex($slotRaw !== '' ? $slotRaw : $codeRaw);
                                    $slotGroupKey = $slotIdx ? ('S' . $slotIdx) : $slotRaw;
                                    $nextTpl = $templates[$tIdx + 1] ?? null;
                                    $nextSlotIdx = $nextTpl
                                        ? $resolveSlotIndex(trim((string) ($nextTpl['slot'] ?? '')) !== '' ? $nextTpl['slot'] : ($nextTpl['code'] ?? ''))
                                        : null;
                                    $nextSlotGroupKey = $nextTpl
                                        ? ($nextSlotIdx ? ('S' . $nextSlotIdx) : trim((string) ($nextTpl['slot'] ?? '')))
                                        : null;
                                    $isGroupEnd = $nextTpl !== null && $nextSlotGroupKey !== $slotGroupKey;
                                    $slotCatLabel = $labelForSlot($slotIdx);
                                    $slotTone = $toneForSlot($slotIdx);
                                @endphp
                                <tr class="{{ $isGroupEnd ? 'is-slot-group-end' : '' }}">
                                    <td class="text-nowrap">
                                        <div class="mcc-tpl-slot-cell">
                                            <span class="mcc-tpl-slot-num mcc-num">{{ $slotRaw !== '' ? $slotRaw : ($slotIdx ? 'S' . $slotIdx : '—') }}</span>
                                            @if ($slotCatLabel)
                                                <span class="mcc-slot-type-pill is-tone-{{ $slotTone }}">{{ $slotCatLabel }}</span>
                                            @endif
                                        </div>
                                    </td>
                                    <td class="text-nowrap">
                                        @if ($codeRaw !== '')
                                            <span class="mcc-stack-code-pill mcc-num is-tone-{{ $slotTone }}">{{ $codeRaw }}</span>
                                        @else
                                            <span style="color: #8c756d;">—</span>
                                        @endif
                                    </td>
                                    <td class="{{ $usesSlugCompositionIds ? 'text-nowrap' : '' }}">
                                        @if (! empty($tpl['composition_id']))
                                            @if ($usesSlugCompositionIds)
                                                <span class="mcc-comp-id-mono">{{ $tpl['composition_id'] }}</span>
                                            @else
                                                <span class="fw-semibold" style="color: #f8efe6;">{{ $tpl['composition_id'] }}</span>
                                            @endif
                                        @else
                                            <span style="color: #8c756d;">—</span>
                                        @endif
                                    </td>
                                    <td style="color: #cfc0b9; line-height: 1.58;">{{ $tpl['standard'] ?: '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        {{-- SUB-TAB 3: ACTIVE CAMPAIGN / PHASE RULES --}}
        @if ($hasCampaign)
            <div class="mcc-bp-pane {{ $defaultStoryTab === 'campaign' ? '' : 'd-none' }}" data-bp-pane="campaign">
                <div class="mcc-campaign-callout">
                    <div class="mcc-campaign-head">
                        <div class="mcc-campaign-title-wrap">
                            <span class="mcc-bp-eyebrow is-amber mb-1 d-block">{{ $campaignParsed['eyebrow'] }}</span>
                            <h3 class="mcc-campaign-title">
                                {{ $campaignParsed['title'] ?: 'Active Campaign & Standards' }}
                            </h3>
                        </div>
                        @if (! empty($campaignParsed['badge']))
                            <span class="mcc-campaign-badge">{{ $campaignParsed['badge'] }}</span>
                        @endif
                    </div>

                    @if (! empty($campaignParsed['segments']))
                        <div class="mcc-campaign-segments">
                            @foreach ($campaignParsed['segments'] as $seg)
                                <div class="mcc-campaign-seg">
                                    <span class="mcc-campaign-seg-lbl">{{ $seg['label'] }}</span>
                                    <p class="mcc-campaign-seg-text">{!! $emphasizeCampaignText($seg['text']) !!}</p>
                                </div>
                            @endforeach
                        </div>
                    @else
                        <p class="mcc-campaign-seg-text mt-2">{!! $emphasizeCampaignText($campaignParsed['fallback']) !!}</p>
                    @endif
                </div>
            </div>
        @endif
    </div>
</section>
