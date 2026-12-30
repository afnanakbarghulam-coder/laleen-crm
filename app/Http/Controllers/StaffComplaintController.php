<?php

namespace App\Http\Controllers;

use App\Models\AdLeadEntry;
use App\Models\Appointment;
use App\Models\Combo;
use App\Models\Customer;
use App\Models\Service;
use App\Models\ServiceFreebiePackage;
use App\Models\StaffComplaint;
use App\Models\StaffDeduction;
use App\Models\StaffNotice;
use App\Support\GeminiNoticeDrafter;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class StaffComplaintController extends Controller
{
    /**
     * Look up a specific client's booking(s) on a SPECIFIC appointment date only,
     * auto-extracting branch, time, staff, and a full breakdown of individual
     * services (including every chosen service inside a Combo Offer) plus
     * separately flagged Freebies.
     */
    public function lookupClientBookings(Request $request)
    {
        $validated = $request->validate([
            'date' => 'required|date',
            'customer_id' => 'nullable|integer',
            'customer_phone' => 'nullable|string|max:40',
            'customer_name' => 'nullable|string|max:255',
        ]);

        $targetDate = Carbon::parse($validated['date'])->toDateString();
        $customerId = !empty($validated['customer_id']) ? (int) $validated['customer_id'] : null;
        $rawPhone = trim((string) ($validated['customer_phone'] ?? ''));
        $rawName = trim((string) ($validated['customer_name'] ?? ''));

        if ($customerId && $rawPhone === '') {
            $cust = Customer::find($customerId, ['id', 'name', 'phone']);
            if ($cust) {
                $rawPhone = (string) ($cust->phone ?? '');
                if ($rawName === '') {
                    $rawName = (string) ($cust->name ?? '');
                }
            }
        }

        if (!$customerId && $rawPhone === '' && $rawName === '') {
            return response()->json([
                'success' => true,
                'found' => false,
                'date' => $targetDate,
                'bookings_count' => 0,
                'branch' => null,
                'time' => null,
                'appointment_id' => null,
                'staff_ids' => [],
                'services_received' => [],
                'paid_services' => [],
                'freebie_services' => [],
                'bookings' => [],
            ]);
        }

        $e164Phone = $rawPhone !== '' ? Customer::normalizePhoneE164($rawPhone) : '';
        [, $exactVariants, $strippedDigits] = $rawPhone !== ''
            ? AdLeadEntry::buildPhoneLookupSets([$rawPhone, $e164Phone])
            : [[], [], []];
        $nameLower = mb_strtolower($rawName);

        $appointments = Appointment::query()
            ->with([
                'staff:id,name',
                'combo:id,name',
                'freebiePackage:id,name,anchor_service_id',
                'freebiePackage.anchorService:id,name',
                'appointmentServices.service:id,name',
                'appointmentServices.freebiePackage:id,name',
                'appointmentServices.clientPackageService.clientPackage:id,combo_id,combo_name',
                'clientPackages.combo:id,name',
                'clientPackages.services.service:id,name',
                'anchoredFreebieCredits.package:id,name',
                'anchoredFreebieCredits.redeemedService:id,name',
                'redeemedFreebieCredits.package:id,name',
                'redeemedFreebieCredits.redeemedService:id,name',
            ])
            ->whereNotIn('status', ['cancelled', 'no_show'])
            ->where(function ($q) use ($targetDate) {
                $q->whereDate('appointment_datetime', $targetDate)
                  ->orWhereDate('booking_date', $targetDate);
            })
            ->where(function ($q) use ($customerId, $exactVariants, $strippedDigits, $nameLower) {
                $matchedAnyClause = false;
                if (!empty($exactVariants) || !empty($strippedDigits)) {
                    AdLeadEntry::applyPhoneCohortClause($q, $exactVariants, $strippedDigits, 'or', 'phone');
                    $matchedAnyClause = true;
                }
                if ($customerId) {
                    $q->orWhereHas('clientPackages', fn ($pq) => $pq->where('customer_id', $customerId))
                      ->orWhereHas('anchoredFreebieCredits', fn ($cq) => $cq->where('customer_id', $customerId))
                      ->orWhereHas('redeemedFreebieCredits', fn ($cq) => $cq->where('customer_id', $customerId));
                    $matchedAnyClause = true;
                }
                if ($nameLower !== '' && !$matchedAnyClause) {
                    $q->whereRaw('LOWER(TRIM(customer_name)) = ?', [$nameLower]);
                } elseif ($nameLower !== '' && empty($exactVariants) && empty($strippedDigits)) {
                    $q->orWhereRaw('LOWER(TRIM(customer_name)) = ?', [$nameLower]);
                }
            })
            ->orderBy('appointment_datetime')
            ->get();

        if ($appointments->isEmpty()) {
            return response()->json([
                'success' => true,
                'found' => false,
                'date' => $targetDate,
                'bookings_count' => 0,
                'branch' => null,
                'time' => null,
                'appointment_id' => null,
                'staff_ids' => [],
                'services_received' => [],
                'paid_services' => [],
                'freebie_services' => [],
                'bookings' => [],
            ]);
        }

        $combinedServices = [];
        $combinedStaffIds = [];
        $bookingSummaries = [];

        foreach ($appointments as $appt) {
            $items = $this->extractBookingServicesBreakdown($appt);
            foreach ($items as $item) {
                $combinedServices[] = $item;
            }

            $apptStaffIds = collect();
            foreach ($appt->appointmentServices->where('is_pending', false) as $line) {
                if (!empty($line->staff_id)) {
                    $apptStaffIds->push((int) $line->staff_id);
                }
            }
            if ($apptStaffIds->isEmpty() && !empty($appt->staff_id)) {
                $apptStaffIds->push((int) $appt->staff_id);
            }
            foreach ($apptStaffIds->unique() as $sid) {
                $combinedStaffIds[] = $sid;
            }

            $normBranch = Customer::normalizeBranch($appt->branch) ?? $appt->branch;
            $bookingSummaries[] = [
                'appointment_id' => (int) $appt->id,
                'branch' => $normBranch,
                'branch_label' => StaffComplaint::BRANCHES[$normBranch] ?? $normBranch,
                'time' => $appt->appointment_datetime ? $appt->appointment_datetime->format('H:i') : '',
                'time_label' => $appt->appointment_datetime ? $appt->appointment_datetime->format('h:i A') : '—',
                'services_count' => count($items),
                'services_received' => $items,
            ];
        }

        $normalizedServices = StaffComplaint::normalizeServicesReceived($combinedServices);
        $paidServices = array_values(array_filter($normalizedServices, static fn (array $i): bool => !$i['is_freebie']));
        $freebieServices = array_values(array_filter($normalizedServices, static fn (array $i): bool => $i['is_freebie']));
        $primaryBooking = $appointments->first();
        $primaryBranch = Customer::normalizeBranch($primaryBooking->branch) ?? $primaryBooking->branch;
        if (!array_key_exists($primaryBranch, StaffComplaint::BRANCHES)) {
            $primaryBranch = null;
        }

        return response()->json([
            'success' => true,
            'found' => true,
            'date' => $targetDate,
            'bookings_count' => $appointments->count(),
            'appointment_id' => (int) $primaryBooking->id,
            'branch' => $primaryBranch,
            'branch_label' => $primaryBranch ? (StaffComplaint::BRANCHES[$primaryBranch] ?? $primaryBranch) : null,
            'time' => $primaryBooking->appointment_datetime ? $primaryBooking->appointment_datetime->format('H:i') : null,
            'staff_ids' => array_values(array_unique($combinedStaffIds)),
            'services_received' => $normalizedServices,
            'paid_services' => $paidServices,
            'freebie_services' => $freebieServices,
            'bookings' => $bookingSummaries,
        ]);
    }

    /**
     * Extract every individual service (including all chosen combo services) and
     * separately flagged freebie services from a single booking.
     *
     * @return list<array{key: string, type: string, id: ?int, name: string, is_freebie: bool, source_label: ?string}>
     */
    private function extractBookingServicesBreakdown(Appointment $appt): array
    {
        $items = [];
        $coveredServiceIds = [];
        $coveredFreebieServiceIds = [];
        $coveredNames = [];

        // 1. Non-pending appointment_services rows (covers individual services, multi-service, combos, anchor + freebie lines)
        $activeLines = $appt->appointmentServices->where('is_pending', false)->values();
        foreach ($activeLines as $line) {
            $svcId = !empty($line->service_id) ? (int) $line->service_id : null;
            $svcName = trim((string) ($line->name ?: ($line->service?->name ?? '')));
            if ($svcName === '' || in_array(mb_strtolower($svcName), ['decide in salon', 'choose in salon', 'services tbd in salon'], true)) {
                continue;
            }

            $isFreebie = (bool) ($line->is_freebie_redemption || !empty($line->freebie_credit_id));
            $sourceLabel = null;
            if ($isFreebie) {
                $sourceLabel = $line->freebiePackage?->name
                    ?: $appt->freebiePackage?->name
                    ?: 'Freebie';
            } elseif (!empty($line->combo_name)) {
                $sourceLabel = trim((string) $line->combo_name);
            } elseif ($line->clientPackageService?->clientPackage?->combo_name) {
                $sourceLabel = trim((string) $line->clientPackageService->clientPackage->combo_name);
            } elseif (!empty($line->freebie_package_id)) {
                $sourceLabel = $line->freebiePackage?->name ?: $appt->freebiePackage?->name;
            } elseif (!empty($appt->combo_name) && !empty($line->client_package_id)) {
                $sourceLabel = trim((string) $appt->combo_name);
            }

            $items[] = [
                'type' => 'service',
                'id' => $svcId,
                'name' => $svcName,
                'is_freebie' => $isFreebie,
                'source_label' => $sourceLabel,
            ];

            if ($isFreebie) {
                if ($svcId) {
                    $coveredFreebieServiceIds[$svcId] = true;
                }
            } else {
                if ($svcId) {
                    $coveredServiceIds[$svcId] = true;
                }
            }
            $coveredNames[mb_strtolower($svcName) . ($isFreebie ? ':freebie' : '')] = true;
        }

        // 2. Combo package services (`client_package_services`) — breaks down every chosen service inside a combo offer
        foreach ($appt->clientPackages as $pkg) {
            $comboLabel = trim((string) ($pkg->combo_name ?: ($pkg->combo?->name ?? 'Combo Offer')));
            foreach ($pkg->services as $pkgSvc) {
                if (($pkgSvc->status ?? '') === 'cancelled') {
                    continue;
                }
                $svcId = !empty($pkgSvc->service_id) ? (int) $pkgSvc->service_id : null;
                $svcName = trim((string) ($pkgSvc->service_name ?: ($pkgSvc->service?->name ?? '')));
                if ($svcName === '') {
                    continue;
                }
                if (($svcId && isset($coveredServiceIds[$svcId])) || isset($coveredNames[mb_strtolower($svcName)])) {
                    continue;
                }
                $items[] = [
                    'type' => 'service',
                    'id' => $svcId,
                    'name' => $svcName,
                    'is_freebie' => false,
                    'source_label' => $comboLabel !== '' ? $comboLabel : null,
                ];
                if ($svcId) {
                    $coveredServiceIds[$svcId] = true;
                }
                $coveredNames[mb_strtolower($svcName)] = true;
            }
        }

        // 3. Freebie credits redeemed on this exact visit (in case not already represented by an appointment_service row)
        $visitFreebieCredits = $appt->redeemedFreebieCredits
            ->merge($appt->anchoredFreebieCredits->filter(fn ($c) => (int) ($c->redemption_appointment_id ?? 0) === (int) $appt->id))
            ->unique('id');

        foreach ($visitFreebieCredits as $credit) {
            if (empty($credit->redeemed_service_id)) {
                continue;
            }
            $svcId = (int) $credit->redeemed_service_id;
            $svcName = trim((string) ($credit->redeemedService?->name ?? ''));
            if ($svcName === '' || isset($coveredFreebieServiceIds[$svcId]) || isset($coveredNames[mb_strtolower($svcName) . ':freebie'])) {
                continue;
            }
            $items[] = [
                'type' => 'service',
                'id' => $svcId,
                'name' => $svcName,
                'is_freebie' => true,
                'source_label' => $credit->package?->name ?: 'Freebie',
            ];
            $coveredFreebieServiceIds[$svcId] = true;
            $coveredNames[mb_strtolower($svcName) . ':freebie'] = true;
        }

        // 4. Fallback: if anchor freebie package has an anchor service not yet listed
        if ($appt->freebiePackage && $appt->freebiePackage->anchorService) {
            $anchorSvc = $appt->freebiePackage->anchorService;
            if (!isset($coveredServiceIds[(int) $anchorSvc->id]) && !isset($coveredNames[mb_strtolower($anchorSvc->name)])) {
                $items[] = [
                    'type' => 'service',
                    'id' => (int) $anchorSvc->id,
                    'name' => (string) $anchorSvc->name,
                    'is_freebie' => false,
                    'source_label' => (string) $appt->freebiePackage->name,
                ];
                $coveredServiceIds[(int) $anchorSvc->id] = true;
            }
        }

        // 5. Fallback for legacy comma-separated `appointments.service_name` or undecided combo offer
        if (empty($items)) {
            $rawServiceStr = trim((string) ($appt->service_name ?? ''));
            $tokens = array_values(array_filter(
                array_map('trim', explode(',', $rawServiceStr)),
                static fn (string $t): bool => $t !== '' && !in_array(mb_strtolower($t), ['decide in salon', 'choose in salon', 'services tbd in salon'], true)
            ));

            if (!empty($tokens)) {
                $serviceLookup = Service::query()
                    ->get(['id', 'name'])
                    ->keyBy(fn (Service $s) => mb_strtolower(trim((string) $s->name)));

                foreach ($tokens as $tok) {
                    $matched = $serviceLookup->get(mb_strtolower($tok));
                    $items[] = [
                        'type' => 'service',
                        'id' => $matched ? (int) $matched->id : null,
                        'name' => $matched ? (string) $matched->name : $tok,
                        'is_freebie' => false,
                        'source_label' => null,
                    ];
                }
            } elseif (!empty($appt->combo_id) || !empty($appt->combo_name)) {
                $items[] = [
                    'type' => 'combo',
                    'id' => !empty($appt->combo_id) ? (int) $appt->combo_id : null,
                    'name' => (string) ($appt->combo?->name ?: $appt->combo_name),
                    'is_freebie' => false,
                    'source_label' => 'Combo Offer',
                ];
            }
        }

        return StaffComplaint::normalizeServicesReceived($items);
    }

    public function store(Request $request)
    {
        $isAdmin = (bool) $request->user()?->isAdmin();
        $validated = $this->validated($request, $isAdmin);
        $staffIds = $validated['staff_ids'];
        unset($validated['staff_ids']);
        $validated = $this->resolveCustomer($validated);

        if (!$isAdmin) {
            unset($validated['is_staff_mistake'], $validated['resolved_at']);
        }
        $validated['deduction_applied'] = 'N';
        $validated['deduction_amount'] = null;
        $validated['created_by'] = auth()->id();

        $complaint = StaffComplaint::create($validated);
        $complaint->staffMembers()->sync($staffIds);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => "Complaint {$complaint->reference_number} logged.",
                'entry' => $complaint->fresh(['staffMembers', 'service'])->toEditPayload(),
            ]);
        }

        return redirect()->route('staffs.index', ['tab' => 'complaints'])->with('success', 'Complaint logged.');
    }

    public function update(Request $request, StaffComplaint $staffComplaint)
    {
        $isAdmin = (bool) $request->user()?->isAdmin();
        $hrAttemptFields = [
            'is_staff_mistake',
            'staff_mistake',
            'resolved_at',
            'deduction',
            'deduction_applied',
            'deduction_amount',
            'notice',
            'hr_resolution',
            'resolutions',
            'staff',
        ];

        $incidentEditableFields = [
            'staff_ids',
            'complaint_date',
            'complaint_time',
            'branch',
            'category',
            'service_id',
            'services_received',
            'what_happened',
            'description',
            'corrective_action',
            'manager_feedback',
        ];

        if (!$isAdmin
            && $request->hasAny($hrAttemptFields)
            && !$request->hasAny($incidentEditableFields)
        ) {
            abort(403, 'Only Admin users can submit or edit HR Resolutions.');
        }

        // Incident Detail Modal / Partial Metadata Edit (does not require re-submitting customer_name)
        if (!$request->has('customer_name') && $request->hasAny($incidentEditableFields)) {
            $data = $request->validate([
                'complaint_date' => 'sometimes|required|date',
                'complaint_time' => 'sometimes|nullable|date_format:H:i',
                'branch' => ['sometimes', 'required', Rule::in(array_keys(StaffComplaint::BRANCHES))],
                'category' => ['sometimes', 'required', Rule::in(StaffComplaint::CATEGORIES)],
                'staff_ids' => 'sometimes|required|array|min:1',
                'staff_ids.*' => [Rule::exists('staff', 'id')],
                'service_id' => 'sometimes|nullable|integer|exists:services,id',
                'services_received' => 'sometimes|nullable',
                'what_happened' => 'required|string|max:5000',
                'corrective_action' => 'nullable|string|max:5000',
                'manager_feedback' => 'nullable|string|max:5000',
            ]);

            $whatHappened = trim($data['what_happened']);
            $correctiveAction = isset($data['corrective_action']) && trim((string) $data['corrective_action']) !== ''
                ? trim((string) $data['corrective_action'])
                : null;
            $managerFeedback = isset($data['manager_feedback']) && trim((string) $data['manager_feedback']) !== ''
                ? trim((string) $data['manager_feedback'])
                : null;

            $updatePayload = [
                'what_happened' => $whatHappened,
                'description' => $whatHappened,
                'corrective_action' => $correctiveAction,
                'manager_feedback' => $managerFeedback,
            ];

            if (array_key_exists('complaint_date', $data)) {
                $updatePayload['complaint_date'] = $data['complaint_date'];
            }
            if ($request->has('complaint_time')) {
                $updatePayload['complaint_time'] = filled($data['complaint_time'] ?? null) ? $data['complaint_time'] : null;
            }
            if (array_key_exists('branch', $data)) {
                $updatePayload['branch'] = $data['branch'];
            }
            if (array_key_exists('category', $data)) {
                $updatePayload['category'] = $data['category'];
            }

            if ($request->has('services_received') || $request->has('service_id')) {
                [$normalizedServices, $primaryServiceId] = $this->extractServicesReceivedPayload($request, false);
                if ($normalizedServices !== null) {
                    if (Schema::hasColumn('staff_complaints', 'services_received')) {
                        $updatePayload['services_received'] = $normalizedServices;
                    }
                    $updatePayload['service_id'] = $primaryServiceId;
                } elseif ($request->has('service_id') && $data['service_id'] !== null && $data['service_id'] !== '') {
                    $updatePayload['service_id'] = (int) $data['service_id'];
                    if (Schema::hasColumn('staff_complaints', 'services_received')) {
                        $svcName = (string) (Service::whereKey((int) $data['service_id'])->value('name') ?? '');
                        $updatePayload['services_received'] = $svcName !== ''
                            ? [[
                                'key' => 'service:' . (int) $data['service_id'],
                                'type' => 'service',
                                'id' => (int) $data['service_id'],
                                'name' => $svcName,
                                'is_freebie' => false,
                                'source_label' => null,
                            ]]
                            : null;
                    }
                }
            }

            $staffComplaint->update($updatePayload);

            if (array_key_exists('staff_ids', $data)) {
                $staffIds = array_values(array_unique(array_map('intval', $data['staff_ids'])));
                $staffComplaint->staffMembers()->sync($staffIds);
                $this->reconcileHrResolutionsAfterIncidentEdit($staffComplaint, $staffIds);
            } elseif (array_key_exists('complaint_date', $data) || array_key_exists('category', $data)) {
                $currentStaffIds = $staffComplaint->staffMembers()->pluck('staff.id')->map(fn ($id) => (int) $id)->all();
                $this->reconcileHrResolutionsAfterIncidentEdit($staffComplaint, $currentStaffIds);
            }

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Complaint details updated.',
                    'entry' => $staffComplaint->fresh(['staffMembers', 'service', 'deductions.staff', 'notices.staff'])->toEditPayload(),
                ]);
            }

            return redirect()->route('staffs.index', ['tab' => 'complaints'])->with('success', 'Complaint details updated.');
        }

        $validated = $this->validated($request, $isAdmin);
        $staffIds = array_values(array_unique(array_map('intval', $validated['staff_ids'])));
        unset($validated['staff_ids']);
        $validated = $this->resolveCustomer($validated);

        if (!$isAdmin) {
            unset(
                $validated['is_staff_mistake'],
                $validated['resolved_at'],
                $validated['deduction_applied'],
                $validated['deduction_amount'],
            );
        }

        $staffComplaint->update($validated);
        $staffComplaint->staffMembers()->sync($staffIds);
        if ($isAdmin && $request->has('deduction_applied')) {
            $this->syncDeduction($staffComplaint, $staffIds);
        } else {
            $this->reconcileHrResolutionsAfterIncidentEdit($staffComplaint, $staffIds);
        }

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Complaint updated.',
                'entry' => $staffComplaint->fresh(['staffMembers', 'service', 'deductions.staff', 'notices.staff'])->toEditPayload(),
            ]);
        }

        return redirect()->route('staffs.index', ['tab' => 'complaints'])->with('success', 'Complaint updated.');
    }

    /**
     * Resolve an incident from the HR Resolution panel inside the expanded
     * complaint accordion row: reads the nested staff[id] payload (mistake,
     * deduction, deduction_amount/amount, notice, corrective_action) and
     * generates StaffDeduction and StaffNotice records only for the staff
     * members where those specific options were toggled "Yes".
     */
    public function resolve(Request $request, StaffComplaint $staffComplaint)
    {
        abort_unless($request->user()?->isAdmin(), 403, 'Only Admin users can submit or edit HR Resolutions.');

        $validated = $request->validate([
            'staff' => 'required|array|min:1',
            'staff.*.mistake' => 'nullable|in:yes,no,1,0,true,false,Y,N',
            'staff.*.deduction' => 'nullable|in:yes,no,1,0,true,false,Y,N',
            'staff.*.deduction_amount' => 'nullable|numeric|min:0',
            'staff.*.amount' => 'nullable|numeric|min:0',
            'staff.*.notice' => 'nullable',
            'staff.*.corrective_action' => 'nullable|string|max:5000',
        ]);

        $attachedStaffIds = $staffComplaint->staffMembers()->pluck('staff.id')->map(fn ($id) => (int) $id)->all();
        $existingNoticesByStaff = $staffComplaint->notices()->get()->keyBy('staff_id');

        $staffComplaint->deductions()->delete();
        $staffComplaint->notices()->delete();

        $totalDeduction = 0.0;
        $anyMistake = false;
        $whatHappened = $staffComplaint->what_happened ?: $staffComplaint->description;
        $subject = "Complaint {$staffComplaint->reference_number}: {$staffComplaint->category}";

        foreach ($validated['staff'] as $rawStaffId => $res) {
            $staffId = (int) $rawStaffId;
            if (!in_array($staffId, $attachedStaffIds, true)) {
                continue;
            }

            $isMistake = in_array(strtolower((string) ($res['mistake'] ?? 'no')), ['yes', '1', 'true', 'y'], true);
            if ($isMistake) {
                $anyMistake = true;
            }

            $isDeduction = $isMistake && in_array(strtolower((string) ($res['deduction'] ?? 'no')), ['yes', '1', 'true', 'y'], true);
            $deductionAmount = round((float) ($res['deduction_amount'] ?? $res['amount'] ?? 0), 2);

            $generateNotice = $isMistake && (
                filter_var($res['notice'] ?? false, FILTER_VALIDATE_BOOLEAN)
                || in_array(strtolower((string) ($res['notice'] ?? '')), ['yes', '1', 'on', 'y', 'true'], true)
            );

            $customAction = isset($res['corrective_action'])
                ? trim((string) $res['corrective_action'])
                : '';

            if ($isDeduction && $deductionAmount > 0) {
                $totalDeduction += $deductionAmount;
                StaffDeduction::create([
                    'staff_id' => $staffId,
                    'deduction_date' => $staffComplaint->complaint_date,
                    'amount' => $deductionAmount,
                    'reason' => "Complaint {$staffComplaint->reference_number}: {$staffComplaint->category}",
                    'complaint_id' => $staffComplaint->id,
                    'created_by' => auth()->id(),
                ]);
            }

            if ($generateNotice) {
                $priorNotice = $existingNoticesByStaff->get($staffId);
                StaffNotice::create([
                    'staff_id' => $staffId,
                    'complaint_id' => $staffComplaint->id,
                    'notice_date' => $priorNotice?->notice_date?->toDateString() ?? now()->toDateString(),
                    'type' => $priorNotice?->type ?? 'Written Warning',
                    'subject' => $subject,
                    'description' => $whatHappened,
                    'corrective_actions' => $customAction,
                    'acknowledged' => $priorNotice?->acknowledged ?? 'N',
                    'acknowledged_by' => $priorNotice?->acknowledged_by,
                    'acknowledged_at' => $priorNotice?->acknowledged_at,
                    'created_by' => $priorNotice?->created_by ?? auth()->id(),
                ]);
            }
        }

        $staffComplaint->update([
            'is_staff_mistake' => $anyMistake,
            'resolved_at' => $staffComplaint->resolved_at ?? now(),
            'deduction_applied' => $totalDeduction > 0 ? 'Y' : 'N',
            'deduction_amount' => $totalDeduction > 0 ? round($totalDeduction, 2) : null,
        ]);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => "Resolutions saved for {$staffComplaint->reference_number}.",
                'entry' => $staffComplaint->fresh(['staffMembers', 'service', 'deductions.staff', 'notices.staff'])->toEditPayload(),
            ]);
        }

        return redirect()->route('staffs.index', ['tab' => 'complaints'])
            ->with('success', "Resolutions saved for {$staffComplaint->reference_number}.");
    }

    public function destroy(Request $request, StaffComplaint $staffComplaint)
    {
        $staffComplaint->deductions()->delete();
        $staffComplaint->notices()->delete();
        $staffComplaint->delete();

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => 'Complaint deleted.']);
        }

        return redirect()->route('staffs.index', ['tab' => 'complaints'])->with('success', 'Complaint deleted.');
    }

    /**
     * Draft one staff notice per selected staff member, from the modal on a
     * complaint row — pre-filled with the complaint's reference/summary, plus
     * a corrective-actions section the user fills in before it's created.
     */
    public function generateNotice(Request $request, StaffComplaint $staffComplaint)
    {
        abort_unless($request->user()?->isAdmin(), 403, 'Only Admin users can submit or edit HR Resolutions.');

        $validated = $request->validate([
            'staff_ids' => 'required|array|min:1',
            'staff_ids.*' => [Rule::exists('staff', 'id')],
            'type' => ['required', Rule::in(StaffNotice::TYPES)],
            'subject' => 'required|string|max:255',
            'summary' => 'required|string|max:5000',
            'corrective_actions' => 'nullable|string|max:5000',
        ]);

        $notices = collect($validated['staff_ids'])->map(fn ($staffId) => StaffNotice::create([
            'staff_id' => $staffId,
            'complaint_id' => $staffComplaint->id,
            'notice_date' => now()->toDateString(),
            'type' => $validated['type'],
            'subject' => $validated['subject'],
            'description' => $validated['summary'],
            'corrective_actions' => $validated['corrective_actions'] ?? null,
            'acknowledged' => 'N',
            'created_by' => auth()->id(),
        ]));

        if ($staffComplaint->resolved_at === null) {
            $staffComplaint->update(['resolved_at' => now()]);
        }

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => $notices->count() > 1 ? "{$notices->count()} staff notices drafted." : 'Staff notice drafted.',
                'notices' => $notices->map(fn ($n) => $n->fresh('staff')->toEditPayload())->values(),
                'entry' => $staffComplaint->fresh(['staffMembers', 'service'])->toEditPayload(),
            ]);
        }

        return redirect()->route('staffs.index', ['tab' => 'complaints'])->with('success', 'Staff notice(s) drafted.');
    }

    /**
     * AI-drafted "Summary of what happened" + "Corrective actions to be
     * taken" text for the Generate Staff Notice modal. Always succeeds —
     * falls back to a plain template if Gemini isn't configured or errors.
     */
    public function draftNoticeAi(Request $request, StaffComplaint $staffComplaint, GeminiNoticeDrafter $drafter)
    {
        abort_unless($request->user()?->isAdmin(), 403, 'Only Admin users can submit or edit HR Resolutions.');

        $draft = $drafter->draft($staffComplaint->load(['staffMembers', 'service']));

        return response()->json([
            'success' => true,
            'summary' => $draft['summary'],
            'corrective_actions' => $draft['corrective_actions'],
            'source' => $draft['source'],
            'note' => $draft['note'] ?? null,
        ]);
    }

    /**
     * Match an existing customer by phone, or create one — mirrors
     * AppointmentController::findOrCreateCustomer() so a complaint filed
     * against a new client transparently adds them to the client list.
     */
    private function resolveCustomer(array $validated): array
    {
        if (empty($validated['customer_phone'])) {
            $validated['customer_id'] = null;
            return $validated;
        }

        $rawInput = trim((string) $validated['customer_phone']);
        $e164Phone = Customer::normalizePhoneE164($rawInput);
        [, $exactVariants, $strippedDigits] = \App\Models\AdLeadEntry::buildPhoneLookupSets([$rawInput, $e164Phone]);

        if (empty($exactVariants) && empty($strippedDigits)) {
            $validated['customer_id'] = null;
            return $validated;
        }

        $canonicalPhone = $e164Phone !== '' ? $e164Phone : $rawInput;
        $customer = Customer::query()
            ->where(function ($q) use ($exactVariants, $strippedDigits) {
                \App\Models\AdLeadEntry::applyPhoneCohortClause($q, $exactVariants, $strippedDigits, 'and', 'phone');
            })
            ->orderByRaw('CASE WHEN phone = ? THEN 0 ELSE 1 END', [$canonicalPhone])
            ->orderBy('id')
            ->first();

        if (!$customer) {
            $customer = Customer::create([
                'phone' => $canonicalPhone,
                'name' => $validated['customer_name'],
            ]);
        }

        $validated['customer_phone'] = $customer->phone;
        $validated['customer_id'] = $customer->id;

        return $validated;
    }

    /**
     * Keep the linked StaffDeduction rows in lockstep with deduction_applied /
     * deduction_amount / the current staff list, so the Payroll & Overtime tab
     * always reflects the complaint's current state. The entered amount is
     * split evenly across the involved staff (any rounding remainder lands
     * on the last one so the total deducted matches exactly); existing
     * synced deductions are replaced rather than patched, since the set of
     * staff or the amount may have changed.
     */
    private function syncDeduction(StaffComplaint $complaint, array $staffIds): void
    {
        $complaint->deductions()->delete();

        if ($complaint->deduction_applied !== 'Y' || !$complaint->deduction_amount || empty($staffIds)) {
            return;
        }

        $count = count($staffIds);
        $base = floor(($complaint->deduction_amount / $count) * 100) / 100;
        $remainder = round($complaint->deduction_amount - ($base * $count), 2);
        $reason = "Complaint {$complaint->reference_number}: {$complaint->category}" . ($count > 1 ? " (split {$count} ways)" : '');

        foreach (array_values($staffIds) as $index => $staffId) {
            StaffDeduction::create([
                'staff_id' => $staffId,
                'deduction_date' => $complaint->complaint_date,
                'amount' => $base + ($index === $count - 1 ? $remainder : 0),
                'reason' => $reason,
                'complaint_id' => $complaint->id,
                'created_by' => auth()->id(),
            ]);
        }
    }

    /**
     * Keep linked HR resolution records (StaffDeduction & StaffNotice) clean when
     * involved staff, complaint date, or category change during an incident edit.
     *
     * @param  list<int>  $staffIds
     */
    private function reconcileHrResolutionsAfterIncidentEdit(StaffComplaint $complaint, array $staffIds): void
    {
        if (!empty($staffIds)) {
            $complaint->deductions()->whereNotIn('staff_id', $staffIds)->delete();
            $complaint->notices()->whereNotIn('staff_id', $staffIds)->delete();
        }

        $subject = "Complaint {$complaint->reference_number}: {$complaint->category}";
        $complaint->deductions()->update([
            'deduction_date' => $complaint->complaint_date,
            'reason' => $subject,
        ]);
        $complaint->notices()->update([
            'subject' => $subject,
        ]);

        $remainingDeductionTotal = round((float) $complaint->deductions()->sum('amount'), 2);
        $complaint->update([
            'deduction_applied' => $remainingDeductionTotal > 0 ? 'Y' : 'N',
            'deduction_amount' => $remainingDeductionTotal > 0 ? $remainingDeductionTotal : null,
        ]);
    }

    /**
     * Decode & normalize `services_received` (array or JSON string) and resolve primary `service_id`.
     *
     * @return array{0: ?array<int, array<string, mixed>>, 1: ?int}
     */
    private function extractServicesReceivedPayload(Request $request, bool $required = true): array
    {
        $rawItems = $request->input('services_received');
        if (is_string($rawItems)) {
            $decoded = json_decode($rawItems, true);
            $rawItems = is_array($decoded) ? $decoded : [];
        }

        $normalized = is_array($rawItems) ? StaffComplaint::normalizeServicesReceived($rawItems) : [];

        $submittedServiceId = $request->filled('service_id') && is_numeric($request->input('service_id'))
            ? (int) $request->input('service_id')
            : null;

        if (empty($normalized) && $submittedServiceId !== null) {
            $svc = Service::find($submittedServiceId, ['id', 'name']);
            if ($svc) {
                $normalized = [[
                    'key' => 'service:' . $svc->id,
                    'type' => 'service',
                    'id' => (int) $svc->id,
                    'name' => (string) $svc->name,
                    'is_freebie' => false,
                    'source_label' => null,
                ]];
            }
        }

        if ($required && empty($normalized)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'services_received' => ['Please select at least one Service Received.'],
                'service_id' => ['Please select at least one Service Received.'],
            ]);
        }

        if (empty($normalized)) {
            return [null, $submittedServiceId];
        }

        // Derive primary relational service_id for backward compatibility
        $primaryServiceId = null;
        foreach ($normalized as $item) {
            if ($item['type'] === 'service' && !empty($item['id']) && !$item['is_freebie']) {
                $primaryServiceId = (int) $item['id'];
                break;
            }
        }
        if ($primaryServiceId === null) {
            foreach ($normalized as $item) {
                if ($item['type'] === 'service' && !empty($item['id'])) {
                    $primaryServiceId = (int) $item['id'];
                    break;
                }
                if ($item['type'] === 'freebie_package' && !empty($item['id'])) {
                    $anchorId = ServiceFreebiePackage::whereKey((int) $item['id'])->value('anchor_service_id');
                    if ($anchorId) {
                        $primaryServiceId = (int) $anchorId;
                        break;
                    }
                }
            }
        }

        if ($primaryServiceId !== null && !Service::whereKey($primaryServiceId)->exists()) {
            $primaryServiceId = null;
        }

        return [$normalized, $primaryServiceId];
    }

    private function validated(Request $request, bool $allowHrFields = false): array
    {
        $rules = [
            'staff_ids' => 'required|array|min:1',
            'staff_ids.*' => [Rule::exists('staff', 'id')],
            'complaint_date' => 'required|date',
            'complaint_time' => 'nullable|date_format:H:i',
            'branch' => ['required', Rule::in(array_keys(StaffComplaint::BRANCHES))],
            'customer_name' => 'required|string|max:255',
            'customer_phone' => 'nullable|string|max:30',
            'appointment_id' => 'nullable|integer|exists:appointments,id',
            'service_id' => ['nullable', Rule::exists('services', 'id')],
            'services_received' => 'nullable',
            'category' => ['required', Rule::in(StaffComplaint::CATEGORIES)],
            'what_happened' => 'nullable|string|max:5000',
            'description' => 'nullable|string|max:5000',
            'corrective_action' => 'nullable|string|max:5000',
            'manager_feedback' => 'nullable|string|max:5000',
        ];

        if ($allowHrFields) {
            $rules['is_staff_mistake'] = 'nullable|boolean';
            $rules['deduction_applied'] = ['nullable', Rule::in(['Y', 'N'])];
            $rules['deduction_amount'] = 'nullable|required_if:deduction_applied,Y|numeric|min:0';
        }

        $data = $request->validate($rules);

        [$normalizedServices, $primaryServiceId] = $this->extractServicesReceivedPayload($request, true);
        $data['service_id'] = $primaryServiceId;
        if (Schema::hasColumn('staff_complaints', 'services_received')) {
            $data['services_received'] = $normalizedServices;
        } else {
            unset($data['services_received']);
        }
        if (!Schema::hasColumn('staff_complaints', 'appointment_id')) {
            unset($data['appointment_id']);
        }

        $whatHappened = trim((string) ($data['what_happened'] ?? $data['description'] ?? ''));
        if ($whatHappened === '') {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'what_happened' => ['The What Happened field is required.'],
            ]);
        }

        $data['what_happened'] = $whatHappened;
        $data['description'] = $whatHappened;

        if (!$allowHrFields || !array_key_exists('deduction_applied', $data) || $data['deduction_applied'] === null) {
            unset($data['deduction_applied'], $data['deduction_amount']);
        }
        if (!$allowHrFields) {
            unset($data['is_staff_mistake'], $data['resolved_at']);
        }

        return $data;
    }
}
