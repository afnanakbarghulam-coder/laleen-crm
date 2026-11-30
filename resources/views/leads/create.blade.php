<!-- Add Lead Modal -->
<div class="modal fade" id="addLeadModal" tabindex="-1" aria-labelledby="addLeadModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="addLeadModalLabel">Add New Lead</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <form action="{{ route('leads.store') }}" method="POST">
                @csrf
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label" for="addLeadPhoneNumber">Contact (WhatsApp Number)</label>
                            <div class="input-group">
                                <x-country-code-picker name="country_code" value="974" inputClass="lead-country-code" />
                                <input type="text" name="phone_number" id="addLeadPhoneNumber" class="form-control lead-phone-number" placeholder="XXXXXXXX" required>
                            </div>
                            <input type="hidden" name="customer_id" class="lead-customer-id-input" value="">
                            <div class="lead-client-match alert alert-success py-2 px-3 mt-2 mb-0 d-none" style="font-size:12.5px;">
                                <i class="bx bx-check-circle me-1"></i> Existing client profile linked
                                <span class="lead-client-visits-wrap d-none">&middot; <span class="lead-client-visits"></span> visit(s)</span> &mdash;
                                <a href="#" target="_blank" class="lead-client-profile-link">View profile</a>
                            </div>
                            <div class="lead-client-new text-muted small mt-2 d-none">
                                <i class="bx bx-info-circle me-1"></i> New number &mdash; a client profile will be created automatically.
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Customer Name <span class="text-danger">*</span></label>
                            <input type="text" name="customer_name" class="form-control lead-customer-name" placeholder="Customer name" required>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label">Agent Assign</label>
                            <select name="assigned_agent_id" class="form-select">
                                <option value="">-- Unassigned --</option>
                                @foreach ($agents as $agent)
                                    <option value="{{ $agent->id }}">{{ $agent->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Category <span class="text-danger">*</span></label>
                            <select name="category" class="form-select" required>
                                <option value="">-- Select Category --</option>
                                @foreach (\App\Models\Lead::MANUAL_CATEGORIES as $key => $label)
                                    <option value="{{ $key }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label" for="addLeadSource">Source</label>
                            <select id="addLeadSource" name="source" class="form-select">
                                <option value="">-- Select Source --</option>
                                @foreach (\App\Models\Lead::STANDARD_LEAD_SOURCES as $srcKey => $srcLabel)
                                    <option value="{{ $srcKey }}">{{ $srcLabel }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="addLeadBranch">Branch</label>
                            <select id="addLeadBranch" name="branch" class="form-select">
                                <option value="">-- Select Branch --</option>
                                <option value="old_airport">Old Airport</option>
                                <option value="wakrah">Al Wakrah</option>
                            </select>
                        </div>

                        <div class="col-md-6">
                            @include('leads._service-interest-select', ['uid' => 'add', 'services' => $services ?? [], 'serviceCombos' => $serviceCombos ?? collect(), 'selected' => []])
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Next Follow-up Date <span class="text-danger">*</span></label>
                            <input type="date" name="next_followup_date" class="form-control next-followup-date-input" required>
                        </div>

                        <div class="col-12">
                            <label class="form-label">Customer Remarks</label>
                            <textarea name="customer_remarks" class="form-control" rows="3"></textarea>
                        </div>
                    </div>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    <button type="submit" class="btn btn-primary">Save Lead</button>
                </div>
            </form>
        </div>
    </div>
</div>
