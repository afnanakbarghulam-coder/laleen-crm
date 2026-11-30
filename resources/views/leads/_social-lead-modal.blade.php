<!-- Add Social Lead Modal (Dedicated Organic Social DM Handoff Flow) -->
<div class="modal fade" id="addSocialLeadModal" tabindex="-1" aria-labelledby="addSocialLeadModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title mb-0" id="addSocialLeadModalLabel">Add Social Lead</h5>
                    <div class="text-muted small mt-0.5">Logs directly into today&rsquo;s WhatsApp queue and syncs to Qualified Inbound Queries once contacted.</div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <form action="{{ route('leads.social.store') }}" method="POST">
                @csrf
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label" for="addSocialLeadPhoneNumber">WhatsApp Phone <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <x-country-code-picker name="country_code" value="974" inputClass="lead-country-code" />
                                <input type="text" name="phone_number" id="addSocialLeadPhoneNumber" class="form-control lead-phone-number" placeholder="XXXXXXXX" required>
                            </div>
                            <input type="hidden" name="customer_id" class="lead-customer-id-input" value="">
                            <div class="lead-client-match alert alert-success py-2 px-3 mt-2 mb-0 d-none" style="font-size:12.5px;">
                                <i class="bx bx-check-circle me-1"></i> Existing client profile linked
                                <span class="lead-client-visits-wrap d-none">&middot; <span class="lead-client-visits"></span> visit(s)</span>
                                @if (empty($isOrganicEditor))
                                    &mdash; <a href="#" target="_blank" class="lead-client-profile-link">View profile</a>
                                @endif
                            </div>
                            <div class="lead-client-new text-muted small mt-2 d-none">
                                <i class="bx bx-info-circle me-1"></i> New number &mdash; a client profile will be created automatically.
                            </div>
                        </div>

                        <div class="col-md-6">
                            <label class="form-label" for="addSocialLeadCustomerName">Customer Name / Social Handle <span class="text-danger">*</span></label>
                            <input type="text" name="customer_name" id="addSocialLeadCustomerName" class="form-control lead-customer-name"
                                placeholder="e.g. Noor (@noor.qa)" required>
                        </div>

                        <div class="col-12">
                            <label class="form-label d-block">Platform <span class="text-danger">*</span></label>
                            <div class="social-platform-pills" role="radiogroup" aria-label="Organic Social Platform">
                                @foreach (\App\Models\Lead::ORGANIC_SOCIAL_SOURCES as $srcKey => $srcLabel)
                                    <label class="social-platform-pill">
                                        <input type="radio" name="source" value="{{ $srcKey }}" {{ $srcKey === 'organic_instagram' ? 'checked' : '' }} required>
                                        <span>{{ $srcLabel }}</span>
                                    </label>
                                @endforeach
                            </div>
                        </div>

                        <div class="col-12">
                            <label class="form-label" for="addSocialLeadNotes">DM / Service Notes</label>
                            <textarea id="addSocialLeadNotes" name="customer_remarks" class="form-control" rows="3"
                                placeholder="Service interest, offer mentioned, preferred time, or DM context..."></textarea>
                        </div>
                    </div>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    <button type="submit" class="btn btn-primary">
                        <i class="bx bx-plus me-1"></i> Save Social Lead
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
