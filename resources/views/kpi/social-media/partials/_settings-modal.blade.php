@if ($canManage)
    <template x-teleport="body">
        <div
            id="socialMediaKpiSettingsModal"
            class="sm-modal-backdrop"
            x-show="settingsOpen"
            x-cloak
            x-transition.opacity.duration.150ms
            @click.self="settingsOpen = false"
            role="dialog"
            aria-modal="true"
            aria-labelledby="socialMediaKpiSettingsLabel"
        >
            <div class="sm-modal-panel" @click.stop>
                <div class="sm-modal-head">
                    <div>
                        <h3 class="sm-modal-title" id="socialMediaKpiSettingsLabel">{{ $settingsTitle ?? 'Content Targets & Settings' }}</h3>
                        <p class="sm-modal-sub">{{ $scorecard['month_label'] }} &middot; Settings carry forward automatically unless overridden.</p>
                    </div>
                    <button type="button" class="sm-modal-close" @click="settingsOpen = false" aria-label="Close">
                        <i class="bx bx-x"></i>
                    </button>
                </div>

                <form method="POST" action="{{ route('kpi.social-media.settings.save') }}">
                    @csrf
                    <input type="hidden" name="month_key" value="{{ $selectedMonth }}">
                    <input type="hidden" name="return_to" value="{{ $settingsReturnTo ?? 'content' }}">
                    @if (!empty($returnSpecialistId))
                        <input type="hidden" name="return_specialist" value="{{ $returnSpecialistId }}">
                    @endif

                    <div class="sm-modal-body">
                        @if ($errors->any())
                            <div class="sm-alert-error">{{ $errors->first() }}</div>
                        @endif

                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="sm-field-lbl" for="sm_stage">Employment Stage</label>
                                <select id="sm_stage" name="employment_stage" class="form-select sm-control">
                                    @foreach ($employmentStages as $stKey => $stLabel)
                                        <option value="{{ $stKey }}" {{ old('employment_stage', $setting->employment_stage) === $stKey ? 'selected' : '' }}>
                                            {{ $stLabel }}
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="sm-field-lbl" for="sm_offer_stories">Min Offer Stories / Day</label>
                                <input id="sm_offer_stories" type="number" name="min_offer_stories_per_day" min="0" max="30" value="{{ old('min_offer_stories_per_day', $setting->min_offer_stories_per_day ?? 2) }}" class="form-control sm-control" required>
                            </div>
                            <div class="col-md-6">
                                <label class="sm-field-lbl" for="sm_min_reels">Min Reels / Week (Optional)</label>
                                <input id="sm_min_reels" type="number" name="min_reels_per_week" min="0" max="50" value="{{ old('min_reels_per_week', $setting->min_reels_per_week) }}" placeholder="e.g. 4" class="form-control sm-control">
                            </div>
                            <div class="col-md-6">
                                <label class="sm-field-lbl" for="sm_min_stories">Min Stories / Day (Optional)</label>
                                <input id="sm_min_stories" type="number" name="min_stories_per_day" min="0" max="50" value="{{ old('min_stories_per_day', $setting->min_stories_per_day) }}" placeholder="e.g. 5" class="form-control sm-control">
                            </div>
                            <div class="col-12">
                                <div class="sm-divider-box">
                                    <label class="sm-check-lbl mb-2">
                                        <input type="checkbox" name="is_baseline_month" value="1" {{ old('is_baseline_month', $setting->is_baseline_month) ? 'checked' : '' }}>
                                        <span style="color: #f8efe6; font-weight: 600;">Month 1 Baseline Mode</span>
                                    </label>
                                    <p class="sm-muted mb-3">Inbound Queries are recorded without penalizing the Social Media Agent KPI score while enabled.</p>
                                    <div class="row g-3">
                                        <div class="col-md-6">
                                            <label class="sm-field-lbl" for="sm_inbound_target">Month 2+ Inbound Queries Target</label>
                                            <input id="sm_inbound_target" type="number" name="inbound_queries_target" min="1" max="100000" value="{{ old('inbound_queries_target', $setting->inbound_queries_target) }}" placeholder="e.g. 120" class="form-control sm-control">
                                        </div>
                                        <div class="col-md-6">
                                            <label class="sm-field-lbl" for="sm_inf_branch_target">Influencers / Branch Target</label>
                                            <input id="sm_inf_branch_target" type="number" name="influencers_per_branch_target" min="1" max="20" value="{{ old('influencers_per_branch_target', $setting->influencers_per_branch_target ?? 2) }}" class="form-control sm-control" required>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <label class="sm-field-lbl" for="sm_hours">Working Hours</label>
                                <input id="sm_hours" type="text" name="working_hours" value="{{ old('working_hours', $setting->working_hours) }}" placeholder="e.g. 10:00 AM - 7:00 PM QAT" class="form-control sm-control">
                            </div>
                            <div class="col-md-6">
                                <label class="sm-field-lbl" for="sm_off">Weekly Off</label>
                                <input id="sm_off" type="text" name="weekly_off" value="{{ old('weekly_off', $setting->weekly_off) }}" placeholder="e.g. Sunday" class="form-control sm-control">
                            </div>
                        </div>
                    </div>

                    <div class="sm-modal-foot">
                        <button type="button" class="sm-btn-ghost" @click="settingsOpen = false">Cancel</button>
                        <button type="submit" class="sm-btn-primary">Save Settings</button>
                    </div>
                </form>
            </div>
        </div>
    </template>
@endif
