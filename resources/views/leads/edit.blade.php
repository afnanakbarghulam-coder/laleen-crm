<!-- Edit Lead Modal -->
<div class="modal fade" id="editLeadModal{{ $lead->id }}" tabindex="-1"
    aria-labelledby="editLeadModalLabel{{ $lead->id }}" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="editLeadModalLabel{{ $lead->id }}">Edit Lead</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            @php [$leadCountryCode, $leadLocalNumber] = \App\Models\Lead::splitPhone($lead->phone); @endphp

            <form action="{{ route('leads.update', $lead->id) }}" method="POST">
                @csrf
                @method('PUT')
                @foreach (request()->only(['tab', 'alert_filter', 'followup_date', 'agent_id', 'start_date', 'end_date', 'country_code', 'phone_number', 'category', 'service_interest']) as $rfKey => $rfVal)
                    @if (is_array($rfVal))
                        @foreach ($rfVal as $rfItem)
                            <input type="hidden" name="return_filters[{{ $rfKey }}][]" value="{{ $rfItem }}">
                        @endforeach
                    @elseif ($rfVal !== null && $rfVal !== '')
                        <input type="hidden" name="return_filters[{{ $rfKey }}]" value="{{ $rfVal }}">
                    @endif
                @endforeach
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label" for="editLeadPhoneNumber-{{ $lead->id }}">Contact (WhatsApp Number)</label>
                            <div class="input-group">
                                <x-country-code-picker name="country_code" :value="$leadCountryCode ?: '974'" inputClass="lead-country-code" />
                                <input type="text" name="phone_number" id="editLeadPhoneNumber-{{ $lead->id }}" class="form-control lead-phone-number" value="{{ $leadLocalNumber }}" required>
                            </div>
                            <input type="hidden" name="customer_id" class="lead-customer-id-input" value="{{ $lead->customer_id }}">
                            <div class="lead-client-match alert alert-success py-2 px-3 mt-2 mb-0 {{ $lead->customer ? '' : 'd-none' }}" style="font-size:12.5px;">
                                <i class="bx bx-check-circle me-1"></i> Existing client profile linked
                                <span class="lead-client-visits-wrap d-none">&middot; <span class="lead-client-visits"></span> visit(s)</span> &mdash;
                                <a href="{{ $lead->customer ? route('customers.show', $lead->customer_id) : '#' }}" target="_blank" class="lead-client-profile-link">View profile</a>
                            </div>
                            <div class="lead-client-new text-muted small mt-2 d-none">
                                <i class="bx bx-info-circle me-1"></i> New number &mdash; a client profile will be created automatically.
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Customer Name <span class="text-danger">*</span></label>
                            <input type="text" name="customer_name" class="form-control lead-customer-name" value="{{ $lead->customer->name ?? '' }}" placeholder="Customer name" required>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label">Agent Assign</label>
                            <select name="assigned_agent_id" class="form-select">
                                <option value="">-- Select Agent --</option>
                                @foreach ($agents as $agent)
                                    <option value="{{ $agent->id }}"
                                        {{ $lead->assigned_agent_id == $agent->id ? 'selected' : '' }}>
                                        {{ $agent->name }}
                                    </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Category Statuses @if (!$lead->isOrganicSocialLead())<span class="text-danger">*</span>@endif</label>
                            @php
                                $activeLeadCategories = $lead->categories_list;
                            @endphp
                            <div class="d-flex flex-wrap gap-2 p-2 rounded border" style="background: rgba(255, 255, 255, 0.02); border-color: rgba(217, 143, 131, 0.22) !important;">
                                @foreach (\App\Models\Lead::CATEGORIES as $key => $label)
                                    <label class="d-inline-flex align-items-center gap-1 mb-0" style="cursor: pointer;">
                                        <input type="checkbox"
                                            name="categories[]"
                                            value="{{ $key }}"
                                            class="form-check-input m-0"
                                            {{ in_array($key, $activeLeadCategories, true) ? 'checked' : '' }}>
                                        <span class="lead-badge cat-{{ $key }}">{{ $label }}</span>
                                    </label>
                                @endforeach
                            </div>
                            <div class="form-text">Multiple statuses can stay active simultaneously (priority: No Show &gt; Cancelled &gt; Follow up &gt; Inquiry).</div>
                        </div>

                        <div class="col-md-6">
                            @include('leads._service-interest-select', ['uid' => 'edit-' . $lead->id, 'services' => $services ?? [], 'serviceCombos' => $serviceCombos ?? collect(), 'selected' => $lead->service_interest ?? []])
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Next Follow-up Date @if (!in_array($lead->needful_done, \App\Models\Lead::CLOSED_STATUSES, true))<span class="text-danger">*</span>@endif</label>
                            <input type="date" name="next_followup_date" class="form-control next-followup-date-input"
                                {{ in_array($lead->needful_done, \App\Models\Lead::CLOSED_STATUSES, true) ? '' : 'required' }}
                                value="{{ optional($lead->next_followup_date)->format('Y-m-d') }}">
                        </div>

                        <div class="col-md-6">
                            <label class="form-label">Source</label>
                            <select name="source" class="form-select">
                                <option value="">-- Select Source --</option>
                                @foreach (\App\Models\Lead::STANDARD_LEAD_SOURCES as $srcKey => $srcLabel)
                                    <option value="{{ $srcKey }}" {{ $lead->source === $srcKey ? 'selected' : '' }}>{{ $srcLabel }}</option>
                                @endforeach
                                @if (filled($lead->source) && !array_key_exists($lead->source, \App\Models\Lead::STANDARD_LEAD_SOURCES))
                                    <option value="{{ $lead->source }}" selected>{{ $lead->organicSourceLabel() ?: $lead->source }}</option>
                                @endif
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Branch</label>
                            <select name="branch" class="form-select">
                                <option value="">-- Select Branch --</option>
                                <option value="old_airport" {{ $lead->branch === 'old_airport' ? 'selected' : '' }}>Old Airport</option>
                                <option value="wakrah" {{ $lead->branch === 'wakrah' ? 'selected' : '' }}>Al Wakrah</option>
                            </select>
                        </div>

                        @if ($lead->isOrganicSocialLead())
                            <div class="col-md-6">
                                <label class="form-label" for="editSocialLeadStatus-{{ $lead->id }}">Status</label>
                                @if ($lead->needful_done === 'booked')
                                    <div class="form-control-plaintext py-1">
                                        <span class="needful-done-badge needful-booked">✅ Booked</span>
                                    </div>
                                @else
                                    <select id="editSocialLeadStatus-{{ $lead->id }}" name="needful_done" class="form-select">
                                        <option value="" {{ !$lead->needful_done ? 'selected' : '' }}>Pending</option>
                                        <option value="yes" {{ $lead->needful_done === 'yes' ? 'selected' : '' }}>Contacted</option>
                                    </select>
                                @endif
                            </div>
                        @elseif ($lead->needful_done !== 'booked')
                            @php
                                $rawSavedLost = trim((string) ($lead->lost_reason ?? ''));
                                $editLostBase = $rawSavedLost;
                                $editLostNote = '';
                                if (str_starts_with($rawSavedLost, 'Other: ')) {
                                    $editLostBase = 'Other';
                                    $editLostNote = substr($rawSavedLost, 7);
                                }
                            @endphp
                            <div class="col-md-6">
                                <label class="form-label" for="editLeadStatus-{{ $lead->id }}">Status</label>
                                <select id="editLeadStatus-{{ $lead->id }}" name="needful_done" class="form-select js-edit-lead-status">
                                    <option value="" {{ !$lead->needful_done ? 'selected' : '' }}>Pending</option>
                                    @foreach (\App\Models\Lead::MANUAL_NEEDFUL_STATUSES as $stKey => $stLabel)
                                        <option value="{{ $stKey }}" {{ $lead->needful_done === $stKey ? 'selected' : '' }}>{{ $stLabel }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-md-6 js-edit-lost-reason-wrap {{ $lead->needful_done === 'no' ? '' : 'd-none' }}">
                                <label class="form-label" for="editLeadLostReason-{{ $lead->id }}">Lost Reason <span class="text-danger">*</span></label>
                                <select id="editLeadLostReason-{{ $lead->id }}"
                                    name="lost_reason"
                                    class="form-select js-edit-lost-reason-select"
                                    {{ $lead->needful_done === 'no' ? 'required' : '' }}>
                                    <option value="">-- Select Lost Reason --</option>
                                    @foreach (\App\Models\Lead::LOST_REASONS as $reasonOpt)
                                        <option value="{{ $reasonOpt }}" {{ $editLostBase === $reasonOpt ? 'selected' : '' }}>{{ $reasonOpt }}</option>
                                    @endforeach
                                    @if ($editLostBase !== '' && !in_array($editLostBase, \App\Models\Lead::LOST_REASONS, true))
                                        <option value="{{ $editLostBase }}" selected>{{ $editLostBase }}</option>
                                    @endif
                                </select>
                            </div>
                            <div class="col-md-6 js-edit-lost-note-wrap {{ ($lead->needful_done === 'no' && $editLostBase === 'Other') ? '' : 'd-none' }}">
                                <label class="form-label" for="editLeadLostNote-{{ $lead->id }}">Short Note (Optional)</label>
                                <input type="text"
                                    id="editLeadLostNote-{{ $lead->id }}"
                                    name="lost_reason_note"
                                    class="form-control"
                                    maxlength="80"
                                    value="{{ $editLostNote }}"
                                    placeholder="Optional detail">
                            </div>
                            <div class="col-md-6 js-edit-disq-reason-wrap {{ $lead->needful_done === 'disqualified' ? '' : 'd-none' }}">
                                <label class="form-label" for="editLeadDisqReason-{{ $lead->id }}">Disqualification Reason</label>
                                <select id="editLeadDisqReason-{{ $lead->id }}" name="disqualification_reason" class="form-select">
                                    <option value="">-- Optional Reason --</option>
                                    @foreach (\App\Models\Lead::DISQUALIFICATION_REASONS as $disqOpt)
                                        <option value="{{ $disqOpt }}" {{ trim((string) ($lead->disqualification_reason ?? '')) === $disqOpt ? 'selected' : '' }}>{{ $disqOpt }}</option>
                                    @endforeach
                                </select>
                            </div>
                        @endif

                        <div class="col-12">
                            <label class="form-label">Customer Remarks</label>
                            <textarea name="customer_remarks" class="form-control" rows="3">{{ $lead->customer_remarks }}</textarea>
                        </div>
                    </div>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    <button type="submit" class="btn btn-primary">Update Lead</button>
                </div>
            </form>
        </div>
    </div>
</div>
