<?php

namespace App\Http\Controllers;

use App\Models\AdLeadEntry;
use App\Models\Appointment;
use App\Models\ClientPackage;
use App\Models\Combo;
use App\Models\Customer;
use App\Models\CustomerOutreachLog;
use App\Models\Lead;
use App\Models\Sale;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\StaffComplaint;
use App\Support\ClientMaintenancePlanner;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CustomerController extends Controller
{
    public function index(Request $request)
    {
        $activeBranch = Customer::normalizeBranchFilter($request->query('branch'));
        $globalSegments = $this->computeRetentionSegments(null);
        $segments = $activeBranch ? $this->computeRetentionSegments($activeBranch) : $globalSegments;
        $rawSegment = strtolower(trim((string) $request->query('segment', 'all')));
        if ($rawSegment === 'second_visit_zone') {
            $rawSegment = 'due_for_refill';
        }
        $allowedSegments = ['all', 'ltv', 'due_for_refill', 'package_renewal', 'bleeding_vips'];
        $activeSegment = in_array($rawSegment, $allowedSegments, true) ? $rawSegment : 'all';

        // Compute branch pill counts WITHOUT filtering by $activeBranch so all branch totals
        // remain simultaneously visible side-by-side while respecting active segment/search.
        $baseBranchCountQuery = Customer::query();
        if (!in_array($activeSegment, ['all', 'ltv'], true)) {
            $baseBranchCountQuery->whereIn('customers.id', $globalSegments[$activeSegment] ?? []);
        }
        if ($request->filled('search')) {
            $searchForCount = $request->search;
            $digitsForCount = preg_replace('/\D/', '', $searchForCount);
            $e164ForCount = Customer::normalizePhoneE164($searchForCount);
            $baseBranchCountQuery->where(function ($q) use ($searchForCount, $digitsForCount, $e164ForCount) {
                $q->where('customers.name', 'like', '%' . $searchForCount . '%');
                if ($digitsForCount !== '') {
                    $q->orWhere('customers.phone', 'like', '%' . $digitsForCount . '%');
                }
                if ($e164ForCount !== '' && $e164ForCount !== $digitsForCount) {
                    $q->orWhere('customers.phone', 'like', '%' . $e164ForCount . '%');
                }
            });
        }

        $branchCounts = [
            'all' => (clone $baseBranchCountQuery)->count(),
            'old_airport' => (clone $baseBranchCountQuery)->forBranch(Customer::BRANCH_OLD_AIRPORT)->count(),
            'wakrah' => (clone $baseBranchCountQuery)->forBranch(Customer::BRANCH_WAKRAH)->count(),
            'unassigned' => (clone $baseBranchCountQuery)->unassignedBranch()->count(),
        ];

        $netSaleExpr = 'CASE WHEN (COALESCE(services_total, 0) + COALESCE(products_total, 0) + COALESCE(packages_total, 0) - COALESCE(discount_amount, 0)) > 0 THEN (COALESCE(services_total, 0) + COALESCE(products_total, 0) + COALESCE(packages_total, 0) - COALESCE(discount_amount, 0)) ELSE 0 END';

        $query = Customer::query()
            ->select('customers.*')
            ->selectSub(
                Sale::query()
                    ->selectRaw("COALESCE(SUM({$netSaleExpr}), 0)")
                    ->whereColumn('sales.customer_id', 'customers.id'),
                'computed_net_ltv'
            )
            ->withCount([
                'appointments' => fn ($q) => $q->where('status', 'completed'),
            ]);

        if ($activeBranch) {
            $query->forBranch($activeBranch);
        }

        if (!in_array($activeSegment, ['all', 'ltv'], true)) {
            $query->whereIn('id', $segments[$activeSegment] ?? []);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $digits = preg_replace('/\D/', '', $search);
            $e164 = Customer::normalizePhoneE164($search);

            $query->where(function ($q) use ($search, $digits, $e164) {
                $q->where('name', 'like', '%' . $search . '%');
                if ($digits !== '') {
                    $q->orWhere('phone', 'like', '%' . $digits . '%');
                }
                if ($e164 !== '' && $e164 !== $digits) {
                    $q->orWhere('phone', 'like', '%' . $e164 . '%');
                }
            });
        }

        if ($activeSegment === 'ltv') {
            $query->orderByDesc('computed_net_ltv')
                ->orderByDesc('appointments_count')
                ->orderBy('name');
        } else {
            $query->orderBy('name');
        }

        $customers = $query->paginate(20)->withQueryString();

        // LTV + last visit, computed in bulk to avoid N+1 per-row queries.
        $customerIds = $customers->pluck('id');

        $ltv = Sale::whereIn('customer_id', $customerIds)
            ->get(['customer_id', 'services_total', 'products_total', 'packages_total', 'discount_amount'])
            ->groupBy('customer_id')
            ->map(fn ($sales) => round((float) $sales->sum(fn ($s) => max(0, (float) $s->services_total + (float) $s->products_total + (float) $s->packages_total - (float) $s->discount_amount)), 2));

        $lastCompletedAppts = Appointment::with('staff:id,name')
            ->whereIn('customer_id', $customerIds)
            ->where('status', 'completed')
            ->orderByDesc('appointment_datetime')
            ->get(['id', 'customer_id', 'staff_id', 'branch', 'service_name', 'appointment_datetime'])
            ->groupBy('customer_id')
            ->map(fn ($group) => $group->first());

        $visitedBranchesByCustomer = Appointment::query()
            ->whereIn('customer_id', $customerIds)
            ->whereNotNull('branch')
            ->where('branch', '!=', '')
            ->where(function ($sq) {
                $sq->whereNull('status')->orWhere('status', '!=', 'cancelled');
            })
            ->orderByDesc('appointment_datetime')
            ->orderByDesc('id')
            ->get(['customer_id', 'branch'])
            ->groupBy('customer_id')
            ->map(function ($group) {
                return $group->map(fn ($a) => Customer::normalizeBranch($a->branch))
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();
            });

        $lastVisit = $lastCompletedAppts->map(fn ($appt) => $appt?->appointment_datetime);

        $dueCustomerIds = collect($segments['due_for_refill'] ?? []);
        $dueDetailsMap = $segments['due_for_refill_details'] ?? [];

        $segmentCounts = [
            'all' => $segments['all_count'],
            'ltv' => $segments['all_count'],
            'due_for_refill' => count($segments['due_for_refill']),
            'package_renewal' => count($segments['package_renewal']),
            'bleeding_vips' => count($segments['bleeding_vips']),
        ];

        $dueForRefillLookup = array_flip($segments['due_for_refill']);
        $packageRenewalLookup = array_flip($segments['package_renewal']);
        $bleedingVipsLookup = array_flip($segments['bleeding_vips']);

        $customerTiers = [];
        foreach ($customers as $c) {
            $cid = (int) $c->id;
            $cLtv = (float) ($ltv[$cid] ?? 0);
            $isVip = ((int) $c->appointments_count >= 2) || ($cLtv >= 500);
            $badges = [];
            $dueDetail = $dueDetailsMap[$cid] ?? null;

            if (isset($dueForRefillLookup[$cid]) && $dueDetail) {
                $isOverdue = ($dueDetail['urgency'] ?? '') === 'overdue';
                $svcLabel = $dueDetail['service_name'] ?? 'Service';
                $daysOverdue = (int) ($dueDetail['days_overdue'] ?? 0);
                $daysUntil = (int) ($dueDetail['days_until'] ?? 0);

                $badges[] = [
                    'label' => ($isOverdue ? '⏰ Overdue: ' : '🔄 Due: ') . $svcLabel,
                    'class' => $isOverdue ? 'status-pill-slipping' : 'status-pill-refill',
                    'tooltip' => $isOverdue
                        ? "Overdue by {$daysOverdue} day(s) for {$svcLabel}."
                        : ($daysUntil === 0 ? "Due today for {$svcLabel}." : "Due in {$daysUntil} day(s) for {$svcLabel}."),
                ];

                if ((int) ($dueDetail['completed_visits_count'] ?? $c->appointments_count) === 1) {
                    $badges[] = [
                        'label' => '🔥 1st Visit',
                        'class' => 'status-pill-second',
                        'tooltip' => 'Completed 1st visit — lock in their 2nd visit now.',
                    ];
                }
            }

            if ($isVip) {
                $badges[] = [
                    'label' => '👑 VIP',
                    'class' => 'status-pill-vip',
                    'tooltip' => '2+ completed visits or 500+ QAR spent.',
                ];
            }

            if (isset($packageRenewalLookup[$cid])) {
                $badges[] = [
                    'label' => '🎟️ Package Low',
                    'class' => 'status-pill-package',
                    'tooltip' => '1 session left or package expires within 3 weeks.',
                ];
            } elseif (isset($bleedingVipsLookup[$cid])) {
                $badges[] = [
                    'label' => '⚠️ 45d+ Away',
                    'class' => 'status-pill-slipping',
                    'tooltip' => 'No visit in over 45 days and no upcoming booking.',
                ];
            }

            // Cap at max 2 compact badges so the status cell never wraps or stacks
            $badges = array_slice($badges, 0, 2);

            $rawDigits = preg_replace('/\D+/', '', (string) $c->phone);
            if ($rawDigits !== '' && strlen($rawDigits) <= 8) {
                $rawDigits = '974' . $rawDigits;
            }

            $lastAppt = $lastCompletedAppts->get($cid);
            $primaryService = $dueDetail['service_name']
                ?? ($lastAppt && $lastAppt->service_name
                    ? trim(explode(',', (string) $lastAppt->service_name)[0])
                    : 'Signature Salon Service');
            $daysSince = isset($dueDetail['days_overdue']) && $dueDetail['days_overdue'] > 0
                ? (int) $dueDetail['days_overdue']
                : (($lastAppt && $lastAppt->appointment_datetime)
                    ? max(0, (int) floor((now()->startOfDay()->timestamp - Carbon::parse($lastAppt->appointment_datetime)->startOfDay()->timestamp) / 86400))
                    : 0);

            $visitedBranches = $visitedBranchesByCustomer->get($cid, []);
            $primaryBranch = Customer::normalizeBranch($c->branch ?? null)
                ?: ($visitedBranches[0] ?? Customer::normalizeBranch($lastAppt?->branch ?? null));

            $branchDisplayList = array_values(array_unique(array_filter(array_merge(
                $primaryBranch ? [$primaryBranch] : [],
                $visitedBranches
            ))));
            $branchBadgeText = implode(' · ', array_filter(array_map(
                fn (string $b) => Customer::branchLabel($b),
                $branchDisplayList
            )));

            $customerTiers[$cid] = [
                'is_vip' => $isVip,
                'badges' => $badges,
                'wa_phone' => $rawDigits,
                'last_service' => $primaryService,
                'last_staff' => ($dueDetail['last_staff_name'] ?? '') ?: ($lastAppt?->staff?->name ?? ''),
                'last_branch' => ($dueDetail['branch'] ?? '') ?: ($lastAppt?->branch ?: ($primaryBranch ?? '')),
                'primary_branch' => $primaryBranch,
                'branch_badge' => $branchBadgeText !== '' ? $branchBadgeText : null,
                'days_since' => $daysSince,
                'due_detail' => $dueDetail,
            ];
        }

        return view('customers.index', compact(
            'customers',
            'ltv',
            'lastVisit',
            'dueCustomerIds',
            'activeSegment',
            'activeBranch',
            'branchCounts',
            'segmentCounts',
            'customerTiers',
            'segments'
        ));
    }

    /**
     * Compute the 3 Zero-Overlap Outreach Tabs across salon clients (optionally scoped to a branch):
     * 1. due_for_refill (highest priority — includes explicit service intervals + 28-day fallback for 1st-visit retention)
     * 2. package_renewal (excluding due_for_refill)
     * 3. bleeding_vips (excluding due_for_refill & package_renewal)
     *
     * Excludes clients who have an upcoming active appointment on or after today
     * OR who were contacted within the last 14 days (last_retention_contacted_at).
     */
    public function computeRetentionSegments(?string $branch = null): array
    {
        ClientPackage::expireDue();

        $normalizedBranch = Customer::normalizeBranchFilter($branch);
        $todayStart = now()->startOfDay();
        $cooldownCutoff = now()->subDays(Customer::RETENTION_COOLDOWN_DAYS);

        $customerBaseQuery = Customer::query()
            ->when($normalizedBranch, fn ($q) => $q->forBranch($normalizedBranch));

        $allCount = (clone $customerBaseQuery)->count();

        $branchCustomerLookup = $normalizedBranch
            ? (clone $customerBaseQuery)->pluck('id')->map(fn ($id) => (int) $id)->flip()
            : null;

        $cooldownCustomerIds = Customer::suppressedRetentionLookup(
            $branchCustomerLookup ? $branchCustomerLookup->keys()->all() : null,
            Customer::RETENTION_COOLDOWN_DAYS
        );

        $upcomingActiveCustomerIds = Appointment::query()
            ->whereNotNull('customer_id')
            ->whereIn('status', ['pending', 'confirmed', 'scheduled', 'arrived', 'in_progress'])
            ->where(function ($q) use ($todayStart) {
                $q->whereDate('appointment_datetime', '>=', $todayStart->toDateString())
                    ->orWhere(function ($sub) use ($todayStart) {
                        $sub->whereNull('appointment_datetime')
                            ->whereDate('booking_date', '>=', $todayStart->toDateString());
                    });
            })
            ->pluck('customer_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->flip();

        $completedStats = Appointment::query()
            ->whereNotNull('customer_id')
            ->where('status', 'completed')
            ->selectRaw('customer_id, COUNT(*) as completed_count, MAX(appointment_datetime) as last_visit, SUM(COALESCE(price, 0)) as price_sum')
            ->groupBy('customer_id')
            ->get()
            ->keyBy('customer_id');

        $salesLtv = Sale::query()
            ->whereNotNull('customer_id')
            ->get(['customer_id', 'services_total', 'products_total', 'packages_total', 'discount_amount'])
            ->groupBy('customer_id')
            ->map(fn ($sales) => round((float) $sales->sum(fn ($s) => max(0, (float) $s->services_total + (float) $s->products_total + (float) $s->packages_total - (float) $s->discount_amount)), 2));

        // Priority 1: due_for_refill (Clients flagged as overdue or due_soon by ClientMaintenancePlanner)
        $dueQueue = (new ClientMaintenancePlanner())->dueQueue();
        $dueForRefillMap = [];
        $dueForRefillDetails = [];

        foreach ($dueQueue as $row) {
            $cid = (int) $row->customer_id;
            if ($branchCustomerLookup !== null && !$branchCustomerLookup->has($cid)) {
                continue;
            }
            if ($upcomingActiveCustomerIds->has($cid) || $cooldownCustomerIds->has($cid)) {
                continue;
            }

            $stat = $completedStats->get($cid);
            $completedCount = $stat ? (int) $stat->completed_count : (int) ($row->completed_visits_count ?? 1);
            $lastVisitAt = ($stat && $stat->last_visit) ? Carbon::parse($stat->last_visit) : null;
            $daysSinceLastVisit = $lastVisitAt
                ? (int) floor(($todayStart->timestamp - $lastVisitAt->copy()->startOfDay()->timestamp) / 86400)
                : (int) ($row->days_since_visit ?? 0);
            $netLtv = $salesLtv->has($cid)
                ? (float) $salesLtv->get($cid)
                : ($stat ? (float) $stat->price_sum : 0.0);

            // If this is a 2+ visit VIP who is > 45 days away AND the service only used the generic 28d fallback
            // (no explicit rebooking_interval_days configured), let them route to Missing VIPs (bleeding_vips).
            $hasExplicitInterval = (bool) ($row->has_explicit_interval ?? true);
            if (!$hasExplicitInterval && ($completedCount >= 2 || $netLtv >= 500) && $daysSinceLastVisit > 45) {
                continue;
            }

            $dueForRefillMap[$cid] = true;
            if (!isset($dueForRefillDetails[$cid])) {
                $daysUntil = (int) $row->days_until;
                $dueForRefillDetails[$cid] = [
                    'service_name' => $row->service_name,
                    'urgency' => $row->urgency,
                    'days_until' => $daysUntil,
                    'days_overdue' => $daysUntil < 0 ? abs($daysUntil) : 0,
                    'last_staff_name' => $row->last_staff_name ?? '',
                    'branch' => $row->branch ?? '',
                    'completed_visits_count' => $completedCount,
                ];
            }
        }

        // Priority 2: package_renewal (excluding due_for_refill)
        $activePackages = ClientPackage::query()
            ->withCount(['services as redeemed_services_count' => fn ($q) => $q->where('status', 'redeemed')])
            ->where('status', 'active')
            ->whereNotNull('expires_at')
            ->where('expires_at', '>=', now())
            ->where(function ($q) {
                $q->whereNotNull('sale_id')->orWhereNull('appointment_id');
            })
            ->get();

        $packageRenewalMap = [];
        $packageRenewalDetails = [];
        $expiryWindowEnd = now()->addDays(21)->endOfDay();
        foreach ($activePackages as $pkg) {
            $cid = (int) $pkg->customer_id;
            if ($branchCustomerLookup !== null && !$branchCustomerLookup->has($cid)) {
                continue;
            }
            if ($upcomingActiveCustomerIds->has($cid) || $cooldownCustomerIds->has($cid) || isset($dueForRefillMap[$cid])) {
                continue;
            }
            $remaining = max(0, (int) $pkg->quantity_included - (int) $pkg->redeemed_services_count);
            if ($remaining <= 1 || ($pkg->expires_at && $pkg->expires_at->lte($expiryWindowEnd))) {
                $packageRenewalMap[$cid] = true;
                if (!isset($packageRenewalDetails[$cid])) {
                    $packageRenewalDetails[$cid] = [
                        'remaining' => $remaining,
                        'combo_name' => $pkg->combo_name ?: 'Package',
                    ];
                }
            }
        }

        $bleedingVips = [];

        foreach ($completedStats as $rawCid => $stat) {
            $cid = (int) $rawCid;
            if ($branchCustomerLookup !== null && !$branchCustomerLookup->has($cid)) {
                continue;
            }
            if ($upcomingActiveCustomerIds->has($cid) || $cooldownCustomerIds->has($cid)) {
                continue;
            }
            // Strict priority de-duplication: skip if already in due_for_refill or package_renewal
            if (isset($dueForRefillMap[$cid]) || isset($packageRenewalMap[$cid])) {
                continue;
            }

            $completedCount = (int) $stat->completed_count;
            $lastVisitAt = $stat->last_visit ? Carbon::parse($stat->last_visit) : null;
            $daysSinceLastVisit = $lastVisitAt
                ? (int) floor(($todayStart->timestamp - $lastVisitAt->copy()->startOfDay()->timestamp) / 86400)
                : null;

            $netLtv = $salesLtv->has($cid)
                ? (float) $salesLtv->get($cid)
                : (float) $stat->price_sum;

            // Priority 3: bleeding_vips (2+ completed visits or Net LTV >= 500 QAR, > 45 days ago)
            if (($completedCount >= 2 || $netLtv >= 500) && $daysSinceLastVisit !== null && $daysSinceLastVisit > 45) {
                $bleedingVips[] = $cid;
            }
        }

        return [
            'all_count' => $allCount,
            'due_for_refill' => array_keys($dueForRefillMap),
            'due_for_refill_details' => $dueForRefillDetails,
            'package_renewal' => array_keys($packageRenewalMap),
            'package_renewal_details' => $packageRenewalDetails,
            'bleeding_vips' => array_values(array_unique($bleedingVips)),
            'upcoming_active_ids' => $upcomingActiveCustomerIds->keys()->all(),
            'cooldown_ids' => $cooldownCustomerIds->keys()->all(),
        ];
    }

    /**
     * Redirect old Beauty Planning bookmarks directly to the unified Due for Refill tab.
     */
    public function beautyPlanning()
    {
        return redirect()->route('customers.index', ['segment' => 'due_for_refill']);
    }

    public function show(Customer $customer)
    {
        $customer->loadCount([
            'appointments' => fn ($q) => $q->where('status', 'completed'),
        ]);

        $appointments = $customer->appointments()
            ->with(['staff', 'clientPackages', 'appointmentServices.service.category'])
            ->orderByDesc('appointment_datetime')
            ->get();

        $upcoming = $appointments->filter(fn($a) => $a->appointment_datetime->isFuture() && $a->status === 'pending')->sortBy('appointment_datetime');
        $past = $appointments->filter(fn($a) => !$a->appointment_datetime->isFuture() || $a->status !== 'pending');

        $lifetimeValue = round((float) Sale::where('customer_id', $customer->id)
            ->get(['services_total', 'products_total', 'packages_total', 'discount_amount'])
            ->sum(fn ($s) => max(0, (float) $s->services_total + (float) $s->products_total + (float) $s->packages_total - (float) $s->discount_amount)), 2);

        $completedAppointments = $appointments->where('status', 'completed');

        $favoriteServices = $completedAppointments
            ->flatMap(fn($a) => array_map('trim', explode(',', (string) $a->service_name)))
            ->filter(fn($name) => $name !== '' && !in_array(strtolower($name), ['decide in salon', 'choose in salon', 'services tbd in salon'], true))
            ->countBy()
            ->sortDesc()
            ->take(5);

        $loyaltyHistory = $customer->loyaltyTransactions()->take(10)->get();

        $customer->loadMissing('dndByUser:id,name');
        $outreachLogs = Schema::hasTable('customer_outreach_logs')
            ? $customer->outreachLogs()->with('agent:id,name')->take(25)->get()
            : collect();
        $activeSnoozeUntil = $customer->activeSnoozeUntil();

        $maintenanceSchedule = (new ClientMaintenancePlanner())->scheduleForCustomer($customer);

        // Reconcile against real time before displaying, so an expired
        // package never shows stale "pending" services here.
        ClientPackage::expireDue($customer->id);
        $clientPackages = $customer->clientPackages()->with('combo.services', 'services', 'redeemedServices')->get();
        $freebieCredits = Schema::hasTable('client_freebie_credits')
            ? $customer->freebieCredits()
                ->with(['package.eligibleServices', 'anchorAppointment', 'redeemedService', 'redemptionAppointment'])
                ->orderByDesc('anchor_appointment_id')
                ->orderBy('slot_number')
                ->get()
            : collect();

        // ---- Hormozi LTV & Ascension Playbook Intelligence ----
        $catalogServices = Service::with('category')->get();
        $catalogByName = $catalogServices->keyBy(fn ($s) => strtolower(trim((string) $s->name)));
        $catalogById = $catalogServices->keyBy('id');

        // Count completed visits per service (by canonical service name)
        $completedServiceCounts = [];
        $capturedCategoryIds = [];
        $capturedCategoryNames = [];

        foreach ($completedAppointments as $appt) {
            $perApptServiceNames = [];

            foreach ($appt->appointmentServices as $line) {
                if ($line->is_pending) {
                    continue;
                }
                $svcModel = $line->service_id ? $catalogById->get((int) $line->service_id) : null;
                $lineName = trim((string) ($svcModel?->name ?: $line->name));
                if ($lineName !== '' && !in_array(strtolower($lineName), ['decide in salon', 'choose in salon', 'services tbd in salon'], true)) {
                    $perApptServiceNames[strtolower($lineName)] = $lineName;
                }
                if (!$svcModel && $lineName !== '') {
                    $svcModel = $catalogByName->get(strtolower($lineName));
                }
                if ($svcModel && $svcModel->category_id) {
                    $capturedCategoryIds[] = (int) $svcModel->category_id;
                    if ($svcModel->category) {
                        $capturedCategoryNames[] = strtolower(trim((string) $svcModel->category->name));
                    }
                }
            }

            $flatNames = array_filter(array_map('trim', explode(',', (string) $appt->service_name)));
            foreach ($flatNames as $flatName) {
                if ($flatName === '' || in_array(strtolower($flatName), ['decide in salon', 'choose in salon', 'services tbd in salon'], true)) {
                    continue;
                }
                $key = strtolower($flatName);
                $svcModel = $catalogByName->get($key);
                $canonicalName = $svcModel ? $svcModel->name : $flatName;
                $perApptServiceNames[strtolower($canonicalName)] = $canonicalName;

                if ($svcModel && $svcModel->category_id) {
                    $capturedCategoryIds[] = (int) $svcModel->category_id;
                    if ($svcModel->category) {
                        $capturedCategoryNames[] = strtolower(trim((string) $svcModel->category->name));
                    }
                }
            }

            foreach ($perApptServiceNames as $lowerKey => $canonical) {
                if (!isset($completedServiceCounts[$lowerKey])) {
                    $completedServiceCounts[$lowerKey] = ['name' => $canonical, 'count' => 0];
                }
                $completedServiceCounts[$lowerKey]['count']++;
            }
        }

        // Determine services already covered by an active ClientPackage with remaining sessions
        $coveredServiceKeys = [];
        foreach ($clientPackages as $pkg) {
            if ($pkg->status === 'active' && !$pkg->is_expired && $pkg->remaining_count > 0) {
                $redeemedIds = $pkg->redeemedServices->pluck('service_id')->map(fn ($id) => (int) $id)->all();
                if ($pkg->combo && $pkg->combo->services) {
                    foreach ($pkg->combo->services as $cSvc) {
                        if (!in_array((int) $cSvc->id, $redeemedIds, true)) {
                            $coveredServiceKeys[strtolower(trim((string) $cSvc->name))] = true;
                        }
                    }
                }
                foreach ($pkg->services as $pSvc) {
                    if ($pSvc->status === 'pending') {
                        $coveredServiceKeys[strtolower(trim((string) $pSvc->service_name))] = true;
                    }
                }
            }
        }

        $activeCombos = Combo::where('status', 'active')->with('services')->get();
        $ascensionOpportunities = collect();

        foreach ($completedServiceCounts as $lowerKey => $info) {
            if ($info['count'] < 2 || isset($coveredServiceKeys[$lowerKey])) {
                continue;
            }

            foreach ($activeCombos as $combo) {
                $matchesService = $combo->services->contains(
                    fn ($s) => strtolower(trim((string) $s->name)) === $lowerKey
                );
                if ($matchesService && !$ascensionOpportunities->contains(fn ($o) => $o['combo_id'] === $combo->id)) {
                    $qty = (int) ($combo->quantity_included ?: $combo->services->count());
                    $ascensionOpportunities->push([
                        'combo_id' => $combo->id,
                        'combo_name' => $combo->name,
                        'combo_price' => (float) $combo->price,
                        'quantity_included' => $qty,
                        'validity_days' => (int) ($combo->validity_days ?: 7),
                        'matched_service' => $info['name'],
                        'completed_count' => $info['count'],
                        'included_services' => $combo->services->pluck('name')->values()->all(),
                        'pitch' => "Completed {$info['name']} {$info['count']}x without an active package — pitch \"{$combo->name}\" (" . number_format((float) $combo->price, 0) . " QAR · {$qty} sessions) on her next visit.",
                    ]);
                }
            }
        }

        // Uncaptured Department Cross-Sell
        $allCategories = ServiceCategory::orderBy('sort_order')->orderBy('name')->get();
        $capturedCategoryIds = array_values(array_unique($capturedCategoryIds));
        $capturedCategoryNames = array_values(array_unique($capturedCategoryNames));

        $uncapturedCategories = $allCategories->filter(function (ServiceCategory $cat) use ($capturedCategoryIds, $capturedCategoryNames) {
            return !in_array((int) $cat->id, $capturedCategoryIds, true)
                && !in_array(strtolower(trim((string) $cat->name)), $capturedCategoryNames, true);
        })->values();

        $uncapturedCategoryNames = $uncapturedCategories->pluck('name')->values()->all();
        $suggestedAddonService = null;
        if ($uncapturedCategories->isNotEmpty()) {
            $uncapturedIds = $uncapturedCategories->pluck('id')->all();
            $suggestedAddonService = $catalogServices
                ->whereIn('category_id', $uncapturedIds)
                ->sortBy('duration')
                ->first();
        }

        $lastCompletedVisit = $completedAppointments->first();
        $favoriteServiceName = $lastCompletedVisit?->service_name ?: ($favoriteServices->keys()->first() ?? null);
        $favoriteServiceNames = $favoriteServiceName
            ? array_values(array_filter(array_map('trim', explode(',', (string) $favoriteServiceName)), fn ($s) => $s !== '' && strcasecmp($s, 'Decide in Salon') !== 0))
            : [];
        $favoriteServiceIds = !empty($favoriteServiceNames)
            ? $catalogServices->filter(fn ($s) => in_array(strtolower(trim((string) $s->name)), array_map('strtolower', $favoriteServiceNames), true))->pluck('id')->values()->all()
            : [];

        $rebookFavoriteParams = array_filter([
            'open_booking' => 1,
            'customer_id' => $customer->id,
            'phone' => $customer->phone,
            'name' => $customer->name,
            'branch' => $lastCompletedVisit?->branch,
            'staff_id' => $lastCompletedVisit?->staff_id,
            'service_name' => $favoriteServiceName,
            'services' => !empty($favoriteServiceNames) ? implode(',', $favoriteServiceNames) : null,
            'service_ids' => !empty($favoriteServiceIds) ? implode(',', $favoriteServiceIds) : null,
        ], fn ($v) => $v !== null && $v !== '');

        return view('customers.show', compact(
            'customer',
            'appointments',
            'upcoming',
            'past',
            'lifetimeValue',
            'favoriteServices',
            'loyaltyHistory',
            'outreachLogs',
            'activeSnoozeUntil',
            'maintenanceSchedule',
            'clientPackages',
            'freebieCredits',
            'ascensionOpportunities',
            'uncapturedCategories',
            'uncapturedCategoryNames',
            'suggestedAddonService',
            'lastCompletedVisit',
            'rebookFavoriteParams'
        ));
    }

    /**
     * POST /customers/sync-retention-leads
     * Syncs all 3 retention tabs (Due for Refill, Packages Ending, Missing VIPs)
     * into the Daily Action Queue with short, front-loaded tags in customer_remarks:
     * - [Refill Due] {days}d overdue
     * - [Package Ending] {remaining} left
     * - [Missing VIP] {days}d away · {ltv} QAR
     */
    public function syncRetentionToLeads(Request $request)
    {
        $user = $request->user();
        if (!$user || (!$user->canEdit('clients') && !$user->canEdit('leads'))) {
            abort(403, 'You do not have permission to sync retention leads.');
        }

        $this->normalizeLegacyRetentionRemarks();

        $activeBranchFilter = Customer::normalizeBranchFilter($request->input('branch'));
        $activeBranch = Customer::normalizeBranch($request->input('branch'));
        $branchEligibleLookup = $activeBranchFilter
            ? Customer::query()->forBranch($activeBranchFilter)->pluck('id')->map(fn ($id) => (int) $id)->flip()
            : null;

        $plannerQueue = (new ClientMaintenancePlanner())->dueQueue();
        $overdueRowsByCustomer = $plannerQueue
            ->where('urgency', 'overdue')
            ->when($branchEligibleLookup !== null, fn ($col) => $col->filter(fn ($row) => $branchEligibleLookup->has((int) $row->customer_id)))
            ->groupBy('customer_id');

        $segments = $this->computeRetentionSegments($activeBranchFilter);
        $dueForRefillIds = array_map('intval', $segments['due_for_refill'] ?? []);
        $packageRenewalIds = array_map('intval', $segments['package_renewal'] ?? []);
        $bleedingVipIds = array_map('intval', $segments['bleeding_vips'] ?? []);
        $dueDetailsMap = $segments['due_for_refill_details'] ?? [];
        $packageDetailsMap = $segments['package_renewal_details'] ?? [];
        $upcomingActiveLookup = array_flip($segments['upcoming_active_ids'] ?? []);
        $cooldownLookup = array_flip($segments['cooldown_ids'] ?? []);

        $targetCustomerIds = array_values(array_unique(array_merge(
            $overdueRowsByCustomer->keys()->map(fn ($id) => (int) $id)->all(),
            $dueForRefillIds,
            $packageRenewalIds,
            $bleedingVipIds
        )));

        $targetCustomerIds = array_values(array_filter(
            $targetCustomerIds,
            fn (int $cid) => !isset($upcomingActiveLookup[$cid])
                && !isset($cooldownLookup[$cid])
                && ($branchEligibleLookup === null || $branchEligibleLookup->has($cid))
        ));

        $customers = Customer::whereIn('id', $targetCustomerIds)->get()->keyBy('id');
        $lastCompletedByCustomer = Appointment::whereIn('customer_id', $targetCustomerIds)
            ->where('status', 'completed')
            ->orderByDesc('appointment_datetime')
            ->get(['customer_id', 'branch', 'service_name', 'appointment_datetime', 'price'])
            ->groupBy('customer_id');

        $salesLtv = Sale::whereIn('customer_id', $targetCustomerIds)
            ->get(['customer_id', 'services_total', 'products_total', 'packages_total', 'discount_amount'])
            ->groupBy('customer_id')
            ->map(fn ($sales) => round((float) $sales->sum(fn ($s) => max(0, (float) $s->services_total + (float) $s->products_total + (float) $s->packages_total - (float) $s->discount_amount)), 2));

        $dueForRefillLookup = array_flip($dueForRefillIds);
        $packageRenewalLookup = array_flip($packageRenewalIds);
        $bleedingLookup = array_flip($bleedingVipIds);
        $pushedCount = 0;
        $today = today();
        $todayStart = now()->startOfDay();

        foreach ($targetCustomerIds as $cid) {
            try {
                $customer = $customers->get($cid);
                if (!$customer) {
                    continue;
                }

                $normalizedPhone = Customer::normalizePhone($customer->phone);
                if ($normalizedPhone === '') {
                    continue;
                }
                $canonicalE164Phone = Customer::normalizePhoneE164($customer->phone) ?: $normalizedPhone;

                $overdueRows = $overdueRowsByCustomer->get($cid, collect());
                $dueDetail = $dueDetailsMap[$cid] ?? null;
                $pkgDetail = $packageDetailsMap[$cid] ?? null;

                $dueServices = $overdueRows->pluck('service_name')
                    ->map(fn ($s) => trim((string) $s))
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();

                if (empty($dueServices) && !empty($dueDetail['service_name'])) {
                    $dueServices = [trim((string) $dueDetail['service_name'])];
                }

                if (empty($dueServices) && !empty($pkgDetail['combo_name'])) {
                    $dueServices = [trim((string) $pkgDetail['combo_name'])];
                }

                $clientCompleted = $lastCompletedByCustomer->get($cid, collect());
                if (empty($dueServices)) {
                    $favServices = $clientCompleted
                        ->flatMap(fn ($a) => array_map('trim', explode(',', (string) $a->service_name)))
                        ->filter(fn ($n) => $n !== '' && strcasecmp($n, 'Decide in Salon') !== 0)
                        ->countBy()
                        ->sortDesc();

                    $dueServices = $favServices->isNotEmpty()
                        ? [$favServices->keys()->first()]
                        : ['Signature Salon Service'];
                }

                if (isset($dueForRefillLookup[$cid]) || ($overdueRows->isNotEmpty() && !isset($bleedingLookup[$cid]) && !isset($packageRenewalLookup[$cid]))) {
                    $daysOverdue = (int) ($dueDetail['days_overdue'] ?? ($overdueRows->isNotEmpty() ? abs((int) $overdueRows->min('days_until')) : 0));
                    if ($daysOverdue > 0) {
                        $radarNote = "[Refill Due] {$daysOverdue}d overdue";
                    } else {
                        $daysUntil = max(0, (int) ($dueDetail['days_until'] ?? 0));
                        $radarNote = $daysUntil === 0 ? '[Refill Due] due today' : "[Refill Due] due in {$daysUntil}d";
                    }
                } elseif (isset($packageRenewalLookup[$cid])) {
                    $rem = (int) ($pkgDetail['remaining'] ?? 1);
                    $sessionText = $rem === 1 ? '1 session left' : "{$rem} left";
                    $radarNote = "[Package Ending] {$sessionText}";
                } else {
                    $lastVisitAt = $clientCompleted->first()?->appointment_datetime
                        ? Carbon::parse($clientCompleted->first()->appointment_datetime)
                        : null;
                    $daysAway = $lastVisitAt
                        ? max(46, (int) floor(($todayStart->timestamp - $lastVisitAt->copy()->startOfDay()->timestamp) / 86400))
                        : 46;
                    $netLtv = $salesLtv->has($cid)
                        ? (float) $salesLtv->get($cid)
                        : (float) $clientCompleted->sum(fn ($a) => (float) ($a->price ?? 0));
                    $ltvFormatted = number_format($netLtv, 0, '.', '');
                    $radarNote = "[Missing VIP] {$daysAway}d away · {$ltvFormatted} QAR";
                }

                $resolvedLeadBranch = $activeBranch
                    ?: Customer::normalizeBranch($customer->branch ?? null)
                    ?: Customer::normalizeBranch($dueDetail['branch'] ?? null)
                    ?: Customer::normalizeBranch($clientCompleted->first()?->branch ?? null);
                $leadsHasBranch = Schema::hasColumn('leads', 'branch');

                $openLead = Lead::findOpenLeadByPhone($canonicalE164Phone, $customer->id);

                if ($openLead) {
                    $hasLinkedAdLead = !empty($openLead->ad_lead_id)
                        || (Schema::hasTable('ad_lead_entries')
                            && Schema::hasColumn('ad_lead_entries', 'lead_id')
                            && AdLeadEntry::where('lead_id', $openLead->id)->exists());
                    $isAlreadyContacted = strtolower(trim((string) ($openLead->needful_done ?? ''))) === 'yes';
                    $isActiveWinBack = $openLead->hasCategory(['cancel', 'no_show']);

                    // Never overwrite active Paid Ad, already-Contacted, or Cancel/No-Show win-back leads
                    if ($hasLinkedAdLead || $isAlreadyContacted || $isActiveWinBack) {
                        continue;
                    }

                    $alreadyScheduledForToday = $openLead->next_followup_date && $openLead->next_followup_date->isSameDay($today);
                    $existingServices = is_array($openLead->service_interest) ? $openLead->service_interest : [];
                    $mergedServices = array_values(array_unique(array_filter(array_map('trim', array_merge($existingServices, $dueServices)))));
                    $mergedCategories = $openLead->mergeCategories('followup');

                    $existingRemarks = $this->convertLegacyRemarkString(trim((string) $openLead->customer_remarks), $customer->id);
                    $newRemarks = $this->upsertRetentionTagInRemarks($existingRemarks, $radarNote);

                    // Do not overwrite an existing open lead that already has a follow-up scheduled for today
                    $nextFollowup = $alreadyScheduledForToday
                        ? $openLead->next_followup_date
                        : $today;

                    $leadUpdate = [
                        'customer_id' => $openLead->customer_id ?: $customer->id,
                        'phone' => $canonicalE164Phone ?: $openLead->phone,
                        'category' => Lead::resolvePrimaryCategory($mergedCategories) ?: 'follow_up',
                        'categories' => $mergedCategories,
                        'service_interest' => !empty($mergedServices) ? $mergedServices : $dueServices,
                        'next_followup_date' => $nextFollowup,
                        'needful_done' => $openLead->needful_done,
                        'customer_remarks' => $newRemarks,
                    ];
                    if ($leadsHasBranch && $resolvedLeadBranch) {
                        $leadUpdate['branch'] = $openLead->branch ?: $resolvedLeadBranch;
                    }
                    // Preserve existing organic social source on merge (never overwrite KPI 5 attribution)
                    if ($openLead->isOrganicSocialLead()) {
                        unset($leadUpdate['source']);
                    }
                    $openLead->update($leadUpdate);
                    $openLead->touch();
                } else {
                    $leadCreate = [
                        'phone' => $canonicalE164Phone,
                        'customer_id' => $customer->id,
                        'category' => 'follow_up',
                        'categories' => ['follow_up'],
                        'service_interest' => $dueServices,
                        'next_followup_date' => $today,
                        'customer_remarks' => $radarNote,
                    ];
                    if ($leadsHasBranch && $resolvedLeadBranch) {
                        $leadCreate['branch'] = $resolvedLeadBranch;
                    }
                    Lead::create($leadCreate);
                }

                $customer->update(['last_retention_contacted_at' => now()]);
                $pushedCount++;
            } catch (\Throwable $e) {
                Log::warning('CustomerController::syncRetentionToLeads row error for customer #' . $cid . ': ' . $e->getMessage());
            }
        }

        $message = "Pushed {$pushedCount} high-value retention lead" . ($pushedCount === 1 ? '' : 's') . " into the Daily Action Queue.";

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'pushed_count' => $pushedCount,
                'message' => $message,
            ]);
        }

        return back()->with('success', $message);
    }

    /**
     * Normalize any existing leads rows that still have legacy [Retention Radar] remarks
     * into the short [Refill Due] and [Missing VIP] tags.
     */
    public function normalizeLegacyRetentionRemarks(): void
    {
        $legacyLeads = Lead::where('customer_remarks', 'like', '%[Retention Radar]%')->get();
        foreach ($legacyLeads as $lead) {
            $cleaned = $this->convertLegacyRemarkString((string) $lead->customer_remarks, $lead->customer_id);
            if ($cleaned !== (string) $lead->customer_remarks) {
                $lead->update(['customer_remarks' => $cleaned]);
            }
        }
    }

    private function convertLegacyRemarkString(string $remarks, ?int $customerId = null): string
    {
        if (!str_contains($remarks, '[Retention Radar]')) {
            return $remarks;
        }

        return (string) preg_replace_callback(
            '/\[Retention Radar\]\s*([^|]+)/i',
            function (array $matches) use ($customerId) {
                $body = trim($matches[1]);
                if (preg_match('/Overdue\s+(\d+d)/i', $body, $m)) {
                    return "[Refill Due] {$m[1]} overdue";
                }
                if (stripos($body, 'Slipping VIP') !== false) {
                    if ($customerId) {
                        $lastAppt = Appointment::where('customer_id', $customerId)
                            ->where('status', 'completed')
                            ->orderByDesc('appointment_datetime')
                            ->first(['appointment_datetime']);
                        $daysAway = ($lastAppt && $lastAppt->appointment_datetime)
                            ? max(46, (int) floor((now()->startOfDay()->timestamp - Carbon::parse($lastAppt->appointment_datetime)->startOfDay()->timestamp) / 86400))
                            : 46;
                        $ltv = round((float) Sale::where('customer_id', $customerId)
                            ->get(['services_total', 'products_total', 'packages_total', 'discount_amount'])
                            ->sum(fn ($s) => max(0, (float) $s->services_total + (float) $s->products_total + (float) $s->packages_total - (float) $s->discount_amount)), 0);
                        if ($ltv <= 0) {
                            $ltv = round((float) Appointment::where('customer_id', $customerId)->where('status', 'completed')->sum('price'), 0);
                        }
                        return "[Missing VIP] {$daysAway}d away · " . number_format($ltv, 0, '.', '') . ' QAR';
                    }
                    return '[Missing VIP] 46d away';
                }

                return '[Refill Due] ' . $body;
            },
            $remarks
        );
    }

    /**
     * Replace any stale [Retention Radar], [Refill Due], [Package Ending], or [Missing VIP]
     * segment in customer_remarks cleanly while preserving active human notes.
     */
    private function upsertRetentionTagInRemarks(string $remarks, string $newTag): string
    {
        $segments = array_map('trim', explode('|', $remarks));
        $preserved = [];

        foreach ($segments as $segment) {
            if ($segment === '') {
                continue;
            }
            if (preg_match('/^\[(?:Retention Radar|Refill Due|Package Ending|Missing VIP)\]/i', $segment)) {
                continue;
            }
            $stripped = trim((string) preg_replace('/\[(?:Retention Radar|Refill Due|Package Ending|Missing VIP)\][^|]*/i', '', $segment));
            if ($stripped !== '' && !in_array($stripped, $preserved, true)) {
                $preserved[] = $stripped;
            }
        }

        $preserved[] = $newTag;

        return implode(' | ', $preserved);
    }

    public function store(Request $request)
    {
        $rawInputPhone = trim((string) $request->input('phone', ''));
        if ($rawInputPhone !== '') {
            $e164Phone = Customer::normalizePhoneE164($rawInputPhone);
            if ($e164Phone !== '') {
                $request->merge(['phone' => $e164Phone]);
            }
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'branch' => ['nullable', 'string', 'max:60'],
        ]);

        $submittedBranch = $request->has('branch') ? Customer::normalizeBranch($request->input('branch')) : null;
        unset($validated['branch']);
        if ($submittedBranch && Schema::hasColumn('customers', 'branch')) {
            $validated['branch'] = $submittedBranch;
        }

        $canonicalPhone = Customer::normalizePhoneE164($validated['phone']) ?: $validated['phone'];
        $validated['phone'] = $canonicalPhone;

        [, $exactVariants, $strippedDigits] = AdLeadEntry::buildPhoneLookupSets([$rawInputPhone, $canonicalPhone]);

        $customer = (!empty($exactVariants) || !empty($strippedDigits))
            ? Customer::query()
                ->where(function ($q) use ($exactVariants, $strippedDigits) {
                    AdLeadEntry::applyPhoneCohortClause($q, $exactVariants, $strippedDigits, 'and', 'phone');
                })
                ->orderByRaw('CASE WHEN phone = ? THEN 0 ELSE 1 END', [$canonicalPhone])
                ->orderBy('id')
                ->first()
            : null;

        if ($customer) {
            $targetPhone = $customer->phone;
            if ($canonicalPhone !== '' && $customer->phone !== $canonicalPhone) {
                $collision = Customer::where('phone', $canonicalPhone)
                    ->where('id', '!=', $customer->id)
                    ->exists();
                if (!$collision) {
                    $targetPhone = $canonicalPhone;
                }
            }
            $updateAttrs = [
                'name' => $validated['name'],
                'phone' => $targetPhone,
                'email' => $validated['email'] ?? $customer->email,
            ];
            if ($submittedBranch && Schema::hasColumn('customers', 'branch')) {
                $updateAttrs['branch'] = $submittedBranch;
            }
            $customer->update($updateAttrs);
        } else {
            $customer = Customer::create($validated);
        }

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'customer' => $customer]);
        }

        return redirect()->route('customers.show', $customer)->with('success', 'Client profile saved.');
    }

    public function update(Request $request, Customer $customer)
    {
        $previousPhone = (string) $customer->phone;
        $rawInputPhone = trim((string) $request->input('phone', ''));

        if ($rawInputPhone !== '') {
            $e164Phone = Customer::normalizePhoneE164($rawInputPhone);
            if ($e164Phone !== '') {
                $request->merge(['phone' => $e164Phone]);
            }
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => [
                'required',
                'string',
                'max:255',
                function (string $attribute, mixed $value, \Closure $fail) use ($customer, $rawInputPhone): void {
                    $target = Customer::normalizePhoneE164((string) $value) ?: (string) $value;
                    [, $exactVariants, $strippedDigits] = AdLeadEntry::buildPhoneLookupSets([$rawInputPhone, $target]);
                    if (empty($exactVariants) && empty($strippedDigits)) {
                        return;
                    }
                    $exists = Customer::query()
                        ->where('id', '!=', $customer->id)
                        ->where(function ($q) use ($exactVariants, $strippedDigits) {
                            AdLeadEntry::applyPhoneCohortClause($q, $exactVariants, $strippedDigits, 'and', 'phone');
                        })
                        ->exists();
                    if ($exists) {
                        $fail('The phone number has already been taken by another client.');
                    }
                },
            ],
            'branch' => ['nullable', 'string', 'max:60'],
        ]);

        $validated['phone'] = Customer::normalizePhoneE164($validated['phone']) ?: $validated['phone'];

        unset($validated['branch']);
        if ($request->has('branch') && Schema::hasColumn('customers', 'branch')) {
            $validated['branch'] = Customer::normalizeBranch($request->input('branch'));
        }

        DB::transaction(function () use ($customer, $validated, $previousPhone) {
            $customer->update($validated);
            $this->syncCustomerProfileAcrossModules($customer, $previousPhone);
        });

        return back()->with('success', 'Client profile updated successfully.');
    }

    /**
     * Inline quick-rename endpoint used by the Enhanced Calendar booking drawer
     * ("Select a client" search list and selected client rail) and appointment drawer.
     * Immediately updates the Customer's permanent profile and syncs linked Lead,
     * Appointment/Booking, AdLeadEntry, and StaffComplaint records.
     */
    public function quickRename(Request $request, Customer|int|string $customer)
    {
        $user = $request->user();
        if (!$user || (!$user->canEdit('bookings') && !$user->canEdit('clients'))) {
            abort(403, 'You do not have permission to edit client profiles.');
        }

        $customerModel = $customer instanceof Customer
            ? $customer
            : Customer::findOrFail($customer);

        if ($request->has('name')) {
            $request->merge(['name' => trim((string) $request->input('name'))]);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
        ]);

        DB::transaction(function () use ($customerModel, $validated) {
            $customerModel->update([
                'name' => $validated['name'],
            ]);

            $this->syncCustomerProfileAcrossModules($customerModel);
        });

        $customerModel->refresh();
        $initials = $customerModel->name !== '' ? mb_strtoupper(mb_substr($customerModel->name, 0, 1)) : '?';

        return response()->json([
            'success' => true,
            'customer' => [
                'id' => $customerModel->id,
                'name' => $customerModel->name,
                'phone' => $customerModel->phone,
                'initials' => $initials,
            ],
        ]);
    }

    /**
     * Propagate a customer's real name and normalized phone across all linked
     * Appointments/Bookings, Leads, AdLeadEntries, and StaffComplaints matched
     * either by customer_id or normalized phone number.
     */
    private function syncCustomerProfileAcrossModules(Customer $customer, ?string $previousPhone = null): void
    {
        $normalizedLocalPhone = Customer::normalizePhone($customer->phone);
        $canonicalE164Phone = Customer::normalizePhoneE164($customer->phone) ?: (string) $customer->phone;
        $canonicalLocalPhone = $normalizedLocalPhone !== '' ? $normalizedLocalPhone : (string) $customer->phone;

        [, $exactVariants, $strippedDigits] = AdLeadEntry::buildPhoneLookupSets([
            (string) $customer->phone,
            $previousPhone,
        ]);

        // 1. Appointments / Bookings
        Appointment::where(function ($q) use ($customer, $exactVariants, $strippedDigits) {
            $q->where('customer_id', $customer->id);
            if (!empty($exactVariants) || !empty($strippedDigits)) {
                AdLeadEntry::applyPhoneCohortClause($q, $exactVariants, $strippedDigits, 'or', 'phone');
            }
        })->update([
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'phone' => $canonicalLocalPhone,
        ]);

        // 2. Leads (link customer_id + canonical E.164 phone + update cached name columns if present)
        $leadUpdate = [
            'customer_id' => $customer->id,
            'phone' => $canonicalE164Phone,
        ];
        if (Schema::hasColumn('leads', 'customer_name')) {
            $leadUpdate['customer_name'] = $customer->name;
        }
        if (Schema::hasColumn('leads', 'name')) {
            $leadUpdate['name'] = $customer->name;
        }

        Lead::where(function ($q) use ($customer, $exactVariants, $strippedDigits) {
            $q->where('customer_id', $customer->id);
            if (!empty($exactVariants) || !empty($strippedDigits)) {
                AdLeadEntry::applyPhoneCohortClause($q, $exactVariants, $strippedDigits, 'or', 'phone');
            }
        })->update($leadUpdate);

        // 3. Paid Ad Lead Entries
        if (Schema::hasTable('ad_lead_entries')) {
            AdLeadEntry::where(function ($q) use ($customer, $exactVariants, $strippedDigits) {
                $q->where('customer_id', $customer->id);
                if (!empty($exactVariants) || !empty($strippedDigits)) {
                    AdLeadEntry::applyPhoneCohortClause($q, $exactVariants, $strippedDigits, 'or', 'phone');
                }
            })->update([
                'customer_id' => $customer->id,
                'customer_name' => $customer->name,
                'phone' => $canonicalLocalPhone,
            ]);
        }

        // 4. Staff Complaints
        StaffComplaint::where(function ($q) use ($customer, $exactVariants, $strippedDigits) {
            $q->where('customer_id', $customer->id);
            if (!empty($exactVariants) || !empty($strippedDigits)) {
                AdLeadEntry::applyPhoneCohortClause($q, $exactVariants, $strippedDigits, 'or', 'customer_phone');
            }
        })->update([
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'customer_phone' => $canonicalE164Phone,
        ]);
    }

    public function destroy(Customer $customer)
    {
        if ($customer->appointments()->exists() || $customer->sales()->exists()) {
            return back()->with('error', 'Cannot delete a client with existing appointments or sales history.');
        }

        $customer->delete();

        return redirect()->route('customers.index')->with('success', 'Client deleted successfully.');
    }

    public function updateNotes(Request $request, Customer $customer)
    {
        $request->validate(['notes' => 'nullable|string|max:5000']);
        $customer->update(['notes' => $request->notes]);

        if ($request->wantsJson()) {
            return response()->json(['success' => true]);
        }

        return back()->with('success', 'Client notes updated.');
    }

    public function updateAllergies(Request $request, Customer $customer)
    {
        $request->validate(['allergies' => 'nullable|string|max:2000']);
        $customer->update(['allergies' => $request->allergies]);

        if ($request->wantsJson()) {
            return response()->json(['success' => true]);
        }

        return back()->with('success', 'Allergy information updated.');
    }

    public function redeemPoints(Request $request, Customer $customer)
    {
        $request->validate([
            'points' => 'required|integer|min:1|max:' . max($customer->loyalty_points, 1),
            'reward' => 'required|string|max:255',
        ]);

        try {
            $customer->redeemPoints((int) $request->points, $request->reward, auth()->id());
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Redeemed {$request->points} points for {$request->reward}.");
    }

    /**
     * Admin-only override to extend/update a client's package expiry date or
     * adjust quantity_included, automatically reactivating expired packages
     * when expires_at is moved into the future with remaining slots.
     */
    public function updateClientPackage(Request $request, Customer $customer, ClientPackage $clientPackage)
    {
        abort_unless($request->user()?->isAdmin(), 403);

        if ((int) $clientPackage->customer_id !== (int) $customer->id) {
            abort(404);
        }

        $clientPackage->loadMissing('combo.services');
        $redeemedCount = $clientPackage->redeemedServices()->count();
        $poolCount = $clientPackage->combo ? $clientPackage->combo->services->count() : 0;
        $maxQuantity = $poolCount > 0 ? max($poolCount, $redeemedCount) : 50;

        $validated = $request->validate([
            'expires_at' => ['required', 'date'],
            'quantity_included' => ['required', 'integer', 'min:' . $redeemedCount, 'max:' . $maxQuantity],
        ]);

        $newExpiresAt = Carbon::parse($validated['expires_at'], 'Asia/Qatar')->endOfDay();

        $clientPackage->quantity_included = (int) $validated['quantity_included'];
        $clientPackage->expires_at = $newExpiresAt;
        if ($clientPackage->purchased_at === null && $clientPackage->sale_id !== null) {
            $clientPackage->purchased_at = now('Asia/Qatar');
        }
        $clientPackage->save();
        $clientPackage->refreshStatus();

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Client package updated successfully.',
                'package' => [
                    'id' => $clientPackage->id,
                    'status' => $clientPackage->status,
                    'quantity_included' => $clientPackage->quantity_included,
                    'remaining_count' => $clientPackage->remaining_count,
                    'expires_at' => $clientPackage->expires_at?->format('Y-m-d H:i:s'),
                ],
            ]);
        }

        return back()->with('success', "Updated \"{$clientPackage->combo_name}\" package.");
    }

    /**
     * Live client search for the booking drawer's "Select a client" panel.
     * Matches by name or phone, returns a short list for a picker UI.
     */
    public function search(Request $request)
    {
        $q = trim((string) $request->query('q', ''));

        $query = Customer::query();

        if ($q !== '') {
            $digits = preg_replace('/\D/', '', $q);
            $normalizedE164 = Customer::normalizePhoneE164($q);
            $normalizedBare = ltrim($normalizedE164, '+');
            $normalizedLocal = Customer::normalizePhone($q);
            $query->where(function ($sub) use ($q, $digits, $normalizedE164, $normalizedBare, $normalizedLocal) {
                $sub->where('name', 'like', '%' . $q . '%');
                foreach (array_unique(array_filter([$normalizedE164, $normalizedBare, $normalizedLocal, $digits])) as $term) {
                    $sub->orWhere('phone', 'like', '%' . $term . '%');
                }
            });
        }

        $customers = $query->orderBy('name')->limit(15)->get(['id', 'name', 'phone']);

        return response()->json($customers->map(function ($c) {
            $rawName = trim(mb_scrub((string) ($c->name ?? ''), 'UTF-8'));
            $cleanPhone = $c->phone !== null ? mb_scrub((string) $c->phone, 'UTF-8') : null;
            $initials = $rawName !== ''
                ? mb_strtoupper(mb_substr($rawName, 0, 1, 'UTF-8'), 'UTF-8')
                : '?';

            return [
                'id' => $c->id,
                'name' => $rawName !== '' ? $rawName : 'Unnamed',
                'phone' => $cleanPhone,
                'initials' => $initials,
            ];
        }), 200, [], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * This client's still-redeemable combo package services, for the
     * booking drawer's "Redeem Package Service" picker - fetched once a
     * client is selected so staff can apply what's left from an earlier
     * purchase directly onto a new appointment.
     */
    public function pendingPackages(Customer $customer)
    {
        return response()->json($customer->redeemablePackageServices());
    }

    public function freebieCredits(Customer $customer)
    {
        return response()->json($customer->redeemableFreebieCreditsPayload());
    }

    /**
     * Quick phone lookup used by the booking modal to auto-fill returning customers.
     */
    public function lookup(Request $request)
    {
        $rawQuery = (string) $request->query('phone', '');
        $digits = preg_replace('/\D/', '', $rawQuery);
        $normalized = Customer::normalizePhone($rawQuery);
        $searchPhone = $normalized !== '' ? $normalized : $digits;

        if (strlen($searchPhone) < 4) {
            return response()->json(['found' => false]);
        }

        [, $exactVariants, $strippedDigits] = AdLeadEntry::buildPhoneLookupSets([$rawQuery, $normalized, $digits]);

        $customer = (!empty($exactVariants) || !empty($strippedDigits))
            ? Customer::query()
                ->where(function ($q) use ($exactVariants, $strippedDigits) {
                    AdLeadEntry::applyPhoneCohortClause($q, $exactVariants, $strippedDigits, 'and', 'phone');
                })
                ->first()
            : null;

        if (!$customer) {
            return response()->json(['found' => false]);
        }

        $visitCount = $customer->appointments()->where('status', 'completed')->count();
        $lastVisit = $customer->appointments()
            ->where('status', 'completed')
            ->orderByDesc('appointment_datetime')
            ->value('appointment_datetime');

        return response()->json([
            'found' => true,
            'id' => $customer->id,
            'name' => $customer->name,
            'phone' => $customer->phone,
            'email' => $customer->email,
            'visit_count' => $visitCount,
            'last_visit' => $lastVisit ? \Illuminate\Support\Carbon::parse($lastVisit)->format('d M Y') : null,
            'profile_url' => route('customers.show', $customer->id),
            'available_freebie_credits' => $customer->redeemableFreebieCreditsPayload(),
        ]);
    }

    /**
     * POST /customers/{customer}/outreach-logs
     * Explicitly logs an outbound retention/follow-up touch without ever creating or
     * mutating rows in `leads` or `ad_lead_entries`.
     */
    public function storeOutreachLog(Request $request, Customer $customer)
    {
        $validated = $request->validate([
            'pipeline' => ['required', 'string', Rule::in(array_keys(CustomerOutreachLog::PIPELINES))],
            'channel' => ['nullable', 'string', Rule::in(array_keys(CustomerOutreachLog::CHANNELS))],
            'outcome' => ['required', 'string', Rule::in(array_keys(CustomerOutreachLog::OUTCOMES))],
            'snooze_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'snooze_until' => ['nullable', 'date', 'after:now'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $outcome = $validated['outcome'];
        $channel = $validated['channel'] ?? 'whatsapp';
        $notes = isset($validated['notes']) ? trim((string) $validated['notes']) : null;
        if ($notes === '') {
            $notes = null;
        }

        if ($outcome === 'sent' && $customer->isDnd()) {
            $message = 'Do Not Disturb active — opted out of promotional outreach.';
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => $message], 422);
            }

            return back()->with('error', $message);
        }

        $snoozeUntil = null;
        if ($outcome === 'snoozed') {
            if (!empty($validated['snooze_days'])) {
                $snoozeUntil = now()->addDays((int) $validated['snooze_days']);
            } elseif (!empty($validated['snooze_until'])) {
                $snoozeUntil = Carbon::parse($validated['snooze_until']);
            } else {
                $message = 'Select a snooze duration (7, 14, or 30 days).';
                if ($request->expectsJson() || $request->ajax()) {
                    return response()->json(['success' => false, 'message' => $message, 'errors' => ['snooze_days' => [$message]]], 422);
                }

                return back()->withErrors(['snooze_days' => $message]);
            }
        }

        $log = CustomerOutreachLog::create([
            'customer_id' => $customer->id,
            'agent_id' => $request->user()?->id,
            'pipeline' => $validated['pipeline'],
            'channel' => $channel,
            'outcome' => $outcome,
            'snooze_until' => $snoozeUntil,
            'notes' => $notes,
        ]);

        if (in_array($outcome, CustomerOutreachLog::COOLDOWN_OUTCOMES, true)) {
            $customer->forceFill(['last_retention_contacted_at' => now()])->save();
        } elseif ($outcome === 'dnd') {
            $customer->forceFill([
                'dnd_at' => now(),
                'dnd_by_user_id' => $request->user()?->id,
                'dnd_reason' => $notes !== null ? Str::limit($notes, 180, '') : null,
            ])->save();
        }

        $log->load('agent:id,name');
        $customer->refresh();
        $activeSnoozeUntil = $customer->activeSnoozeUntil();

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'log' => $this->serializeOutreachLog($log),
                'customer_state' => [
                    'is_dnd' => $customer->isDnd(),
                    'dnd_at' => $customer->dnd_at?->toIso8601String(),
                    'dnd_reason' => $customer->dnd_reason,
                    'active_snooze_until' => $activeSnoozeUntil?->toIso8601String(),
                    'active_snooze_label' => $activeSnoozeUntil?->format('d M Y'),
                    'last_retention_contacted_at' => $customer->last_retention_contacted_at?->toIso8601String(),
                ],
            ], 201);
        }

        return back()->with('success', 'Outreach logged.');
    }

    /**
     * PATCH /customers/{customer}/dnd
     * Toggle permanent Do Not Disturb opt-out status for promotional outreach.
     */
    public function toggleDnd(Request $request, Customer $customer)
    {
        $validated = $request->validate([
            'dnd' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:180'],
            'pipeline' => ['nullable', 'string', Rule::in(array_keys(CustomerOutreachLog::PIPELINES))],
        ]);

        $enableDnd = (bool) $validated['dnd'];
        $reason = isset($validated['reason']) ? trim((string) $validated['reason']) : null;
        if ($reason === '') {
            $reason = null;
        }
        $pipeline = $validated['pipeline'] ?? 'manual_360';

        if ($enableDnd) {
            $customer->forceFill([
                'dnd_at' => now(),
                'dnd_by_user_id' => $request->user()?->id,
                'dnd_reason' => $reason !== null ? Str::limit($reason, 180, '') : null,
            ])->save();

            $log = CustomerOutreachLog::create([
                'customer_id' => $customer->id,
                'agent_id' => $request->user()?->id,
                'pipeline' => $pipeline,
                'channel' => 'whatsapp',
                'outcome' => 'dnd',
                'notes' => $reason ?? 'Marked Do Not Disturb',
            ]);
        } else {
            $customer->forceFill([
                'dnd_at' => null,
                'dnd_by_user_id' => null,
                'dnd_reason' => null,
            ])->save();

            $log = CustomerOutreachLog::create([
                'customer_id' => $customer->id,
                'agent_id' => $request->user()?->id,
                'pipeline' => $pipeline,
                'channel' => 'whatsapp',
                'outcome' => 'replied',
                'notes' => $reason ? ('DND cleared: ' . $reason) : 'DND cleared, opted back in',
            ]);
        }

        $log->load('agent:id,name');
        $customer->refresh()->loadMissing('dndByUser:id,name');

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'log' => $this->serializeOutreachLog($log),
                'customer_state' => [
                    'is_dnd' => $customer->isDnd(),
                    'dnd_at' => $customer->dnd_at?->toIso8601String(),
                    'dnd_date_label' => $customer->dnd_at?->format('d M Y'),
                    'dnd_reason' => $customer->dnd_reason,
                    'dnd_by_name' => $customer->dndByUser?->name,
                ],
            ]);
        }

        return back()->with('success', $enableDnd ? 'Client marked Do Not Disturb.' : 'Do Not Disturb cleared.');
    }

    private function serializeOutreachLog(CustomerOutreachLog $log): array
    {
        return [
            'id' => $log->id,
            'customer_id' => $log->customer_id,
            'agent_id' => $log->agent_id,
            'agent_name' => $log->agent?->name ?? 'System',
            'pipeline' => $log->pipeline,
            'pipeline_label' => $log->pipelineLabel(),
            'channel' => $log->channel,
            'channel_label' => $log->channelLabel(),
            'outcome' => $log->outcome,
            'outcome_label' => $log->outcomeLabel(),
            'snooze_until' => $log->snooze_until?->toIso8601String(),
            'snooze_until_label' => $log->snooze_until?->format('d M Y'),
            'notes' => $log->notes,
            'created_at' => $log->created_at?->toIso8601String(),
            'created_at_label' => $log->created_at?->timezone('Asia/Qatar')->format('d M Y, H:i'),
        ];
    }
}
