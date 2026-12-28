@php
    /** @var \App\Models\MonthlyContentPlanBlueprint $sbp */
    $sbp = $storiesBlueprint;
    $rotation = is_array($sbp->weekly_master_rotation) ? $sbp->weekly_master_rotation : [];
    $templates = is_array($sbp->template_reference) ? $sbp->template_reference : [];
    $hasRotation = ! empty($rotation);
    $hasTemplates = ! empty($templates);
    $defaultStoryTab = $hasRotation ? 'rotation' : 'templates';

    $summaryParts = [];
    if ($hasRotation) {
        $summaryParts[] = count($rotation) . '-Day Rotation';
    }
    if ($hasTemplates) {
        $summaryParts[] = count($templates) . ' Templates';
    }
    if (filled($sbp->campaign_banner)) {
        $summaryParts[] = 'Campaign Active';
    }
@endphp

<section class="mcc-bp-surface mb-3" data-bp-panel="stories" aria-label="Story Blueprint and Standards">
    <div class="mcc-bp-head">
        <div class="mcc-bp-head-left">
            <span class="mcc-bp-icon"><i class="bx bx-book-content"></i></span>
            <div>
                <div class="d-flex align-items-center flex-wrap gap-2">
                    <h2 class="mcc-bp-title">Story Blueprint &amp; Standards</h2>
                    @if (! empty($summaryParts))
                        <span class="mcc-muted-pill is-champagne">{{ implode(' · ', $summaryParts) }}</span>
                    @endif
                </div>
                @if (filled($sbp->subtitle))
                    <p class="mcc-bp-sub">{{ $sbp->subtitle }}</p>
                @endif
            </div>
        </div>

        <div class="mcc-bp-head-right no-print">
            @if ($sbp->sourcePdfUrl())
                <a href="{{ $sbp->sourcePdfUrl() }}" target="_blank" rel="noopener noreferrer" class="mcc-btn-ghost mcc-btn-xs">
                    <i class="bx bxs-file-pdf"></i> View Original PDF
                </a>
            @endif
            <button type="button" class="mcc-text-btn js-mcc-bp-collapse" aria-expanded="true">
                Collapse
            </button>
        </div>
    </div>

    <div class="mcc-bp-body">
        @if (filled($sbp->campaign_banner))
            <div class="mcc-campaign-banner">
                <span class="mcc-campaign-tag"><i class="bx bx-gift"></i> Active Campaign</span>
                <span class="mcc-campaign-copy">{{ $sbp->campaign_banner }}</span>
            </div>
        @endif

        @if ($hasRotation || $hasTemplates)
            <div class="mcc-bp-tabs no-print" role="tablist" data-bp-tab-group="stories-bp">
                @if ($hasRotation)
                    <button type="button" class="mcc-bp-tab {{ $defaultStoryTab === 'rotation' ? 'is-active' : '' }}"
                            data-bp-tab="rotation" role="tab">
                        Weekly Master Rotation ({{ count($rotation) }})
                    </button>
                @endif
                @if ($hasTemplates)
                    <button type="button" class="mcc-bp-tab {{ $defaultStoryTab === 'templates' ? 'is-active' : '' }}"
                            data-bp-tab="templates" role="tab">
                        Locked Template Reference ({{ count($templates) }})
                    </button>
                @endif
            </div>
        @endif

        {{-- SUB-TAB 1: WEEKLY MASTER ROTATION (MON–SUN) --}}
        @if ($hasRotation)
            <div class="mcc-bp-pane {{ $defaultStoryTab === 'rotation' ? '' : 'd-none' }}" data-bp-pane="rotation">
                <div class="mcc-bp-table-wrap">
                    <table class="mcc-bp-table">
                        <thead>
                            <tr>
                                <th>Day</th>
                                <th>Service Focus</th>
                                <th>Template Stack</th>
                                <th>DM Keyword</th>
                                <th>Story 5 Sticker</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rotation as $rot)
                                @php
                                    $stackPills = array_values(array_filter(preg_split('/[\s,·•]+/', (string) ($rot['template_stack'] ?? '')) ?: []));
                                @endphp
                                <tr>
                                    <td class="fw-semibold text-nowrap" style="color: #f8efe6;">{{ $rot['day'] ?? '—' }}</td>
                                    <td style="color: #e5d5ce;">{{ $rot['service_focus'] ?: '—' }}</td>
                                    <td class="text-nowrap">
                                        @if (! empty($stackPills))
                                            <span class="d-inline-flex align-items-center flex-wrap gap-1">
                                                @foreach ($stackPills as $sp)
                                                    <span class="mcc-tpl-badge mcc-num">{{ $sp }}</span>
                                                @endforeach
                                            </span>
                                        @else
                                            <span style="color: #8c756d;">—</span>
                                        @endif
                                    </td>
                                    <td class="text-nowrap">
                                        @if (! empty($rot['dm_keyword']))
                                            <span class="mcc-muted-pill is-rose">DM: {{ $rot['dm_keyword'] }}</span>
                                        @else
                                            <span style="color: #8c756d;">—</span>
                                        @endif
                                    </td>
                                    <td style="color: #b8a29a;">{{ $rot['story5_sticker'] ?: '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        {{-- SUB-TAB 2: LOCKED TEMPLATE REFERENCE (1A–5D) --}}
        @if ($hasTemplates)
            <div class="mcc-bp-pane {{ $defaultStoryTab === 'templates' ? '' : 'd-none' }}" data-bp-pane="templates">
                <div class="mcc-bp-table-wrap">
                    <table class="mcc-bp-table">
                        <thead>
                            <tr>
                                <th>Slot</th>
                                <th>Code</th>
                                <th>Starter Composition ID</th>
                                <th>Locked Design &amp; Usage Standard</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($templates as $tpl)
                                <tr>
                                    <td class="mcc-num fw-semibold text-nowrap" style="color: #f3d9a4;">{{ $tpl['slot'] ?: '—' }}</td>
                                    <td class="text-nowrap">
                                        <span class="mcc-tpl-badge mcc-num">{{ $tpl['code'] ?? '—' }}</span>
                                    </td>
                                    <td class="text-nowrap">
                                        @if (! empty($tpl['composition_id']))
                                            <code class="mcc-swatch-hex">{{ $tpl['composition_id'] }}</code>
                                        @else
                                            <span style="color: #8c756d;">—</span>
                                        @endif
                                    </td>
                                    <td style="color: #d8c2b9;">{{ $tpl['standard'] ?: '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
    </div>
</section>
