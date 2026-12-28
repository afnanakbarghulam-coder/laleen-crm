@php
    /** @var \App\Models\MonthlyContentPlanBlueprint $sbp */
    $sbp = $storiesBlueprint;
    $rotation = is_array($sbp->weekly_master_rotation) ? $sbp->weekly_master_rotation : [];
    $templates = is_array($sbp->template_reference) ? $sbp->template_reference : [];
    $hasRotation = ! empty($rotation);
    $hasTemplates = ! empty($templates);
    $hasCampaign = filled($sbp->campaign_banner);
    $defaultStoryTab = $hasRotation ? 'rotation' : ($hasTemplates ? 'templates' : 'campaign');
    $templatesTabLabel = count($templates) === 13
        ? '13-Template Reference'
        : ('Template Reference (' . count($templates) . ')');

    $storyCategories = [
        1 => 'Hook',
        2 => 'Transformation',
        3 => 'Review',
        4 => 'Offer CTA',
        5 => 'Engagement',
    ];

    // Map any slot ("S1"–"S5") or code ("1A"–"5D") to slot integer 1..5
    $resolveSlotIndex = static function (?string $slotOrCode): ?int {
        $clean = strtoupper(trim((string) $slotOrCode));
        if (preg_match('/^S?([1-5])/', $clean, $m)) {
            return (int) $m[1];
        }

        return null;
    };

    // Safe bolding for currency amounts, phone numbers, and key campaign metrics
    $emphasizeCampaignText = static function (?string $text): string {
        $safe = e(trim((string) $text));

        return preg_replace(
            '/(\+\d{1,3}(?:[\s\-]?\d{2,4}){2,4}|\b\d[\d,]*(?:\.\d+)?\s*(?:QAR|PKR|USD|AED|SAR|GBP|EUR)\b|(?:Rs\.?|PKR|QAR)\s*\d[\d,]*(?:\.\d+)?\b|\b\d+\s+(?:Lucky\s+Winners?|days?|friends?)\b)/iu',
            '<strong class="mcc-bp-strong">$1</strong>',
            $safe
        ) ?? $safe;
    };

    // Brand-agnostic campaign banner parser (Title + optional status badge + structured segments with clean prose fallback)
    $campaignParsed = [
        'title' => null,
        'badge' => null,
        'segments' => [],
        'fallback' => null,
    ];
    if ($hasCampaign) {
        $rawCampaign = trim((string) $sbp->campaign_banner);
        $bodyText = $rawCampaign;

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
                        Master Rotation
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
                        Active Campaign
                    </button>
                @endif
            </div>
        @endif

        {{-- SUB-TAB 1: MASTER ROTATION (MON–SUN) --}}
        @if ($hasRotation)
            <div class="mcc-bp-pane {{ $defaultStoryTab === 'rotation' ? '' : 'd-none' }}" data-bp-pane="rotation">
                {{-- Compact Single-Line Story Category Legend --}}
                <div class="mcc-story-legend-bar" aria-label="Story Category Legend">
                    @foreach ($storyCategories as $sIdx => $sLabel)
                        <span class="mcc-slot-type-pill is-s{{ $sIdx }} mcc-legend-pill">
                            <span class="mcc-num opacity-75">S{{ $sIdx }}</span> {{ $sLabel }}
                        </span>
                    @endforeach
                </div>

                <div class="mcc-bp-table-wrap">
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
                                                    @php $sNum = $resolveSlotIndex($tok); @endphp
                                                    <span class="mcc-stack-code-pill mcc-num {{ $sNum ? 'is-s' . $sNum : '' }}">{{ strtoupper($tok) }}</span>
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
                </div>
            </div>
        @endif

        {{-- SUB-TAB 2: 13-TEMPLATE REFERENCE (1A–5D) --}}
        @if ($hasTemplates)
            <div class="mcc-bp-pane {{ $defaultStoryTab === 'templates' ? '' : 'd-none' }}" data-bp-pane="templates">
                <div class="mcc-bp-table-wrap">
                    <table class="mcc-bp-table mcc-bp-table-airy mcc-bp-table-templates">
                        <thead>
                            <tr>
                                <th style="width: 19%;">Slot</th>
                                <th style="width: 8%;">Code</th>
                                <th style="width: 26%;">Starter Composition ID</th>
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
                                    $slotCatLabel = $slotIdx ? ($storyCategories[$slotIdx] ?? null) : null;
                                @endphp
                                <tr class="{{ $isGroupEnd ? 'is-slot-group-end' : '' }}">
                                    <td class="text-nowrap">
                                        <div class="mcc-tpl-slot-cell">
                                            <span class="mcc-tpl-slot-num mcc-num">{{ $slotRaw !== '' ? $slotRaw : ($slotIdx ? 'S' . $slotIdx : '—') }}</span>
                                            @if ($slotCatLabel)
                                                <span class="mcc-slot-type-pill is-s{{ $slotIdx }}">{{ $slotCatLabel }}</span>
                                            @endif
                                        </div>
                                    </td>
                                    <td class="text-nowrap">
                                        @if ($codeRaw !== '')
                                            <span class="mcc-stack-code-pill mcc-num {{ $slotIdx ? 'is-s' . $slotIdx : '' }}">{{ $codeRaw }}</span>
                                        @else
                                            <span style="color: #8c756d;">—</span>
                                        @endif
                                    </td>
                                    <td class="text-nowrap">
                                        @if (! empty($tpl['composition_id']))
                                            <span class="mcc-comp-id-mono">{{ $tpl['composition_id'] }}</span>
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

        {{-- SUB-TAB 3: ACTIVE CAMPAIGN / GIVEAWAY BANNER --}}
        @if ($hasCampaign)
            <div class="mcc-bp-pane {{ $defaultStoryTab === 'campaign' ? '' : 'd-none' }}" data-bp-pane="campaign">
                <div class="mcc-campaign-callout">
                    <div class="mcc-campaign-head">
                        <div class="mcc-campaign-title-wrap">
                            <span class="mcc-bp-eyebrow is-amber mb-1 d-block">Active Campaign</span>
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
