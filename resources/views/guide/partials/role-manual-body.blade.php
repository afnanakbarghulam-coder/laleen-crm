@php
    use App\Support\RoleManualBuilder;
@endphp

<div class="rm-manual-root" data-manual-role="{{ $manual['role_key'] }}">
    {{-- ACTIVE ROLE BANNER --}}
    <div class="rm-role-header">
        <div class="rm-role-heading-row">
            <span class="rm-role-orb">
                <i class="bx {{ $manual['icon'] ?? 'bx-book-open' }}"></i>
            </span>
            <h2 class="rm-role-title">{{ $manual['label'] }}</h2>
            @if (!empty($manual['is_own_role']))
                <span class="rm-your-role-pill">Your Role</span>
            @endif
        </div>
        <p class="rm-role-mission">{{ $manual['mission'] }}</p>
        <div class="rm-role-hub-line">
            <i class="bx bx-compass"></i>
            <span>{{ $manual['crm_hub'] }}</span>
        </div>
    </div>

    <div class="rm-sections-stack">
        {{-- 1. YOUR ROUTINE --}}
        <section data-manual-searchable>
            <div class="rm-section-label">1. Your Routine</div>
            <div class="rm-card">
                <div class="rm-routine-grid">
                    <div class="rm-routine-col">
                        <div class="rm-routine-head">
                            <i class="bx bx-sun"></i>
                            <span>Daily</span>
                        </div>
                        <ul class="rm-routine-list">
                            @foreach ($manual['routine']['daily'] ?? [] as $item)
                                <li>{!! RoleManualBuilder::renderInlineChips($item) !!}</li>
                            @endforeach
                        </ul>
                    </div>

                    <div class="rm-routine-col">
                        <div class="rm-routine-head">
                            <i class="bx bx-calendar-week"></i>
                            <span>Weekly</span>
                        </div>
                        <ul class="rm-routine-list">
                            @foreach ($manual['routine']['weekly'] ?? [] as $item)
                                <li>{!! RoleManualBuilder::renderInlineChips($item) !!}</li>
                            @endforeach
                        </ul>
                    </div>

                    <div class="rm-routine-col">
                        <div class="rm-routine-head">
                            <i class="bx bx-calendar-alt"></i>
                            <span>Monthly</span>
                        </div>
                        <ul class="rm-routine-list">
                            @foreach ($manual['routine']['monthly'] ?? [] as $item)
                                <li>{!! RoleManualBuilder::renderInlineChips($item) !!}</li>
                            @endforeach
                        </ul>
                    </div>
                </div>
            </div>
        </section>

        {{-- 2. HOW YOU WORK IN THE CRM --}}
        <section>
            <div class="rm-section-label">2. How You Work in the CRM</div>
            <div class="rm-workflows-stack">
                @foreach ($manual['workflows'] ?? [] as $wf)
                    <article class="rm-card" data-manual-searchable id="{{ $wf['id'] }}">
                        <div class="rm-wf-head">
                            <div class="rm-wf-head-left">
                                <span class="rm-wf-orb">
                                    <i class="bx {{ $wf['icon'] ?? 'bx-layer' }}"></i>
                                </span>
                                <div class="min-w-0">
                                    <div class="rm-wf-title-row">
                                        <h3 class="rm-wf-title">{{ $wf['title'] }}</h3>
                                        @if (!empty($wf['target']))
                                            <span class="rm-target-chip">{{ $wf['target'] }}</span>
                                        @endif
                                    </div>
                                    @if (!empty($wf['crm_path']))
                                        <div class="rm-crm-path">{{ $wf['crm_path'] }}</div>
                                    @endif
                                </div>
                            </div>

                            @if (!empty($wf['action']))
                                <a href="{{ $wf['action']['url'] }}" class="rm-action-btn gd-no-print">
                                    {{ $wf['action']['label'] }}
                                </a>
                            @endif
                        </div>

                        <div class="rm-track">
                            @foreach ($wf['steps'] ?? [] as $idx => $step)
                                <div class="rm-track-step">
                                    <div class="rm-track-head">
                                        <span class="rm-track-dot">{{ $idx + 1 }}</span>
                                        @if (!$loop->last)
                                            <span class="rm-track-line" aria-hidden="true"></span>
                                        @endif
                                    </div>
                                    <div class="rm-track-title">{{ $step['title'] }}</div>
                                    <div class="rm-track-desc">{!! RoleManualBuilder::renderInlineChips($step['desc']) !!}</div>
                                </div>
                            @endforeach
                        </div>
                    </article>
                @endforeach
            </div>
        </section>

        {{-- 3. HOW YOUR KPI SCORE WORKS --}}
        @if (!empty($manual['kpi']))
            <section data-manual-searchable>
                <div class="rm-section-label">3. How Your KPI Score Works</div>
                <div class="rm-card">
                    <div class="rm-kpi-head">
                        <h3 class="rm-kpi-headline">{{ $manual['kpi']['headline'] }}</h3>
                        @if (!empty($manual['kpi']['formula_note']))
                            <p class="rm-kpi-note">{{ $manual['kpi']['formula_note'] }}</p>
                        @endif
                    </div>

                    <div class="rm-kpi-rows">
                        @foreach ($manual['kpi']['pillars'] ?? [] as $pillar)
                            <div class="rm-kpi-row">
                                <div class="rm-kpi-pillar-name">{{ $pillar['name'] }}</div>
                                <div><span class="rm-kpi-weight">{{ $pillar['weight'] }}</span></div>
                                <div class="rm-kpi-target">{{ $pillar['target'] }}</div>
                                <div class="rm-kpi-details">{{ $pillar['details'] }}</div>
                            </div>
                        @endforeach
                    </div>

                    @if (!empty($manual['kpi']['standards_note']))
                        <div class="rm-standards-note">
                            {{ $manual['kpi']['standards_note'] }}
                        </div>
                    @endif

                    @if (!empty($manual['kpi']['bands']))
                        <div class="rm-bands-strip" aria-label="KPI Scoring Bands">
                            @foreach ($manual['kpi']['bands'] as $band)
                                @php
                                    $bandClass = match ($band['tone'] ?? 'emerald') {
                                        'amber' => 'rm-band-amber',
                                        'rose' => 'rm-band-rose',
                                        default => 'rm-band-emerald',
                                    };
                                @endphp
                                <span class="rm-band-pill {{ $bandClass }}">
                                    <strong>{{ $band['range'] }}</strong>
                                    <span>&middot; {{ $band['label'] }}</span>
                                </span>
                            @endforeach
                        </div>
                    @endif
                </div>
            </section>
        @endif

        {{-- 4. NON-NEGOTIABLE RULES --}}
        @if (!empty($manual['rules']))
            <section data-manual-searchable>
                <div class="rm-section-label">4. Non-Negotiable Rules</div>
                <div class="rm-card">
                    <div class="rm-rules-list">
                        @foreach ($manual['rules'] as $rule)
                            @php $isDo = ($rule['type'] ?? 'do') === 'do'; @endphp
                            <div class="rm-rule-row {{ $isDo ? 'rm-rule-do' : 'rm-rule-dont' }}">
                                <span class="{{ $isDo ? 'rm-rule-mark-do' : 'rm-rule-mark-dont' }}" aria-hidden="true">
                                    {!! $isDo ? '&check;' : '&times;' !!}
                                </span>
                                <span>{!! RoleManualBuilder::renderInlineChips($rule['text']) !!}</span>
                            </div>
                        @endforeach
                    </div>
                </div>
            </section>
        @endif

        {{-- 5. QUICK ACCESS LINKS (ONLY RENDERED WHEN VIEWER HAS ACCESS TO AT LEAST ONE LINK) --}}
        @if (!empty($manual['quick_links']))
            <section class="gd-no-print" data-manual-searchable>
                <div class="rm-section-label">5. Quick Access Links</div>
                <div class="rm-card">
                    <div class="rm-links-row">
                        @foreach ($manual['quick_links'] as $link)
                            <a href="{{ $link['url'] }}" class="rm-quick-link">
                                <i class="bx {{ $link['icon'] ?? 'bx-link-external' }}"></i>
                                <span>{{ $link['label'] }}</span>
                                <span aria-hidden="true">&nearr;</span>
                            </a>
                        @endforeach
                    </div>
                </div>
            </section>
        @endif
    </div>
</div>
