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
use App\Models\User;
use App\Services\OutboundSuppressionService;
use App\Support\ClientMaintenancePlanner;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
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
        $requestedLegacyVipAlias = ($rawSegment === 'bleeding_vips');
        if ($rawSegment === 'second_visit_zone') {
            $rawSegment = 'due_for_refill';
        } elseif ($requestedLegacyVipAlias) {
            $rawSegment = 'silent_clients';
        }

        $allowedSegments = ['all', 'ltv', 'due_for_refill', 'silent_clients', 'legacy_database', 'package_renewal'];
        $activeSegment = in_array($rawSegment, $allowedSegments, true) ? $rawSegment : 'all';

        // Silent Clients filters: inactivity tier, sort focus, optional VIP-only toggle
        $rawTier = strtolower(trim((string) $request->query('tier', 'all')));
        $activeTier = in_array($rawTier, ['all', '30_59', '60_89', '90_plus'], true) ? $rawTier : 'all';

        $rawSort = strtolower(trim((string) $request->query('sort', 'vip_first')));
        $activeSort = in_array($rawSort, ['vip_first', 'most_recent', 'longest_away'], true) ? $rawSort : 'vip_first';

        $vipOnlyParam = $request->query('vip_only');
        $activeVipOnly = $vipOnlyParam !== null
            ? in_array(strtolower((string) $vipOnlyParam), ['1', 'true', 'yes', 'on'], true)
            : $requestedLegacyVipAlias;

        // Legacy 7k DB selectable daily batch size (30 default, or 50)
        $requestedBatchSize = (int) $request->query('batch_size', 30);
        $activeBatchSize = in_array($requestedBatchSize, [30, 50], true) ? $requestedBatchSize : 30;

        $search = trim((string) $request->query('search', ''));
        $isOutboundSegment = in_array($activeSegment, ['due_for_refill', 'silent_clients', 'legacy_database', 'package_renewal'], true);

        // Compute Silent Clients sub-tier counts in current branch scope (respecting vip_only)
        $silentDetailsInBranch = $segments['silent_clients_details'] ?? [];
        $silentTierCounts = ['all' => 0, '30_59' => 0, '60_89' => 0, '90_plus' => 0];
        foreach ($silentDetailsInBranch as $detail) {
            if ($activeVipOnly && empty($detail['is_vip'])) {
                continue;
            }
            $silentTierCounts['all']++;
            $tierKey = $detail['tier'] ?? '30_59';
            if (isset($silentTierCounts[$tierKey])) {
                $silentTierCounts[$tierKey]++;
            }
        }

        // Resolve ordered global & branch-scoped eligible IDs for active outbound segment
        $globalActiveIds = $isOutboundSegment
            ? $this->resolveOutboundSegmentIds($globalSegments, $activeSegment, $activeTier, $activeSort, $activeVipOnly)
            : null;
        $branchActiveIds = $isOutboundSegment
            ? $this->resolveOutboundSegmentIds($segments, $activeSegment, $activeTier, $activeSort, $activeVipOnly)
            : null;

        // Compute branch pill counts WITHOUT filtering by $activeBranch (SQLite-safe chunked counts for 7k+ rows)
        $branchCounts = $this->computeBranchCounts($globalActiveIds, $search);

        $netSaleExpr = 'CASE WHEN (COALESCE(services_total, 0) + COALESCE(products_total, 0) + COALESCE(packages_total, 0) - COALESCE(discount_amount, 0)) > 0 THEN (COALESCE(services_total, 0) + COALESCE(products_total, 0) + COALESCE(packages_total, 0) - COALESCE(discount_amount, 0)) ELSE 0 END';

        $legacyMeta = [
            'batch_size' => $activeBatchSize,
            'eligible_remaining' => count($segments['legacy_database'] ?? []),
            'showing_count' => 0,
        ];

        if ($isOutboundSegment) {
            $filteredOrderedIds = $this->filterOrderedIdsBySearch($branchActiveIds ?? [], $search);
            $totalMatched = count($filteredOrderedIds);
            $perPage = $activeSegment === 'legacy_database' ? $activeBatchSize : 20;
            $page = max(1, (int) $request->query('page', 1));
            $offset = ($page - 1) * $perPage;
            $pageIds = array_slice($filteredOrderedIds, $offset, $perPage);

            $hydrated = empty($pageIds)
                ? collect()
                : Customer::query()
                    ->select('customers.*')
                    ->selectSub(
                        Sale::query()
                            ->selectRaw("COALESCE(SUM({$netSaleExpr}), 0)")
                            ->whereColumn('sales.customer_id', 'customers.id'),
                        'computed_net_ltv'
                    )
                    ->withCount([
                        'appointments' => fn ($q) => $q->where('status', 'completed'),
                    ])
                    ->whereIn('customers.id', $pageIds)
                    ->get()
                    ->keyBy('id');

            $orderedItems = collect($pageIds)
                ->map(fn (int $id) => $hydrated->get($id))
                ->filter()
                ->values();

            $customers = (new LengthAwarePaginator(
                $orderedItems,
                $totalMatched,
                $perPage,
                $page,
                ['path' => $request->url(), 'query' => $request->query()]
            ))->withQueryString();

            if ($activeSegment === 'legacy_database') {
                $legacyMeta['eligible_remaining'] = $totalMatched;
                $legacyMeta['showing_count'] = $orderedItems->count();
            }
        } else {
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

            if ($search !== '') {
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
        }

        // LTV + last visit, computed in bulk ONLY for the visible page (<= 50 rows) to guarantee zero N+1.
        $customerIds = $customers->pluck('id');

        $ltv = $customerIds->isEmpty()
            ? collect()
            : Sale::whereIn('customer_id', $customerIds)
                ->get(['customer_id', 'services_total', 'products_total', 'packages_total', 'discount_amount'])
                ->groupBy('customer_id')
                ->map(fn ($sales) => round((float) $sales->sum(fn ($s) => max(0, (float) $s->services_total + (float) $s->products_total + (float) $s->packages_total - (float) $s->discount_amount)), 2));

        $lastCompletedAppts = $customerIds->isEmpty()
            ? collect()
            : Appointment::with('staff:id,name')
                ->whereIn('customer_id', $customerIds)
                ->where('status', 'completed')
                ->orderByDesc('appointment_datetime')
                ->get(['id', 'customer_id', 'staff_id', 'branch', 'service_name', 'appointment_datetime'])
                ->groupBy('customer_id')
                ->map(fn ($group) => $group->first());

        $visitedBranchesByCustomer = $customerIds->isEmpty()
            ? collect()
            : Appointment::query()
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
        $silentDetailsMap = $segments['silent_clients_details'] ?? [];
        $packageDetailsMap = $segments['package_renewal_details'] ?? [];

        $segmentCounts = [
            'all' => $segments['all_count'],
            'ltv' => $segments['all_count'],
            'due_for_refill' => count($segments['due_for_refill']),
            'silent_clients' => count($segments['silent_clients']),
            'legacy_database' => count($segments['legacy_database']),
            'package_renewal' => count($segments['package_renewal']),
            'bleeding_vips' => count($segments['bleeding_vips']),
        ];

        $dueForRefillLookup = array_flip($segments['due_for_refill']);
        $packageRenewalLookup = array_flip($segments['package_renewal']);
        $silentClientsLookup = array_flip($segments['silent_clients']);
        $legacyDatabaseLookup = array_flip($segments['legacy_database']);

        $customerTiers = [];
        foreach ($customers as $c) {
            $cid = (int) $c->id;
            $cLtv = (float) ($ltv[$cid] ?? 0);
            $isVip = ((int) $c->appointments_count >= 2) || ($cLtv >= 500);
            $badges = [];
            $dueDetail = $dueDetailsMap[$cid] ?? null;
            $silentDetail = $silentDetailsMap[$cid] ?? null;
            $pkgDetail = $packageDetailsMap[$cid] ?? null;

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
                        'tooltip' => 'Completed 1st visit. Lock in their 2nd visit now.',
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
                $remLabel = isset($pkgDetail['remaining']) ? ((int) $pkgDetail['remaining'] . ' left') : 'Expiring soon';
                $badges[] = [
                    'label' => '🎟️ Package Low',
                    'class' => 'status-pill-package',
                    'tooltip' => "Package renewal ({$remLabel}).",
                ];
            } elseif (isset($silentClientsLookup[$cid]) && $silentDetail) {
                $daysAway = (int) ($silentDetail['days_since'] ?? 30);
                $badges[] = [
                    'label' => $daysAway . 'd silent',
                    'class' => $daysAway >= 90 ? 'status-pill-slipping' : 'status-pill-second',
                    'tooltip' => "Last completed visit {$daysAway} days ago with no upcoming booking.",
                ];
            } elseif (isset($legacyDatabaseLookup[$cid])) {
                $badges[] = [
                    'label' => 'Legacy contact',
                    'class' => 'status-pill-package',
                    'tooltip' => 'No salon appointments recorded yet.',
                ];
            }

            $badges = array_slice($badges, 0, 2);

            $rawDigits = Customer::whatsappDigits($c->phone);
            $lastAppt = $lastCompletedAppts->get($cid);
            $primaryService = $dueDetail['service_name']
                ?? ($lastAppt && $lastAppt->service_name
                    ? trim(explode(',', (string) $lastAppt->service_name)[0])
                    : ($activeSegment === 'legacy_database' ? 'Salon Introduction' : 'Signature Salon Service'));
            $daysSince = isset($dueDetail['days_overdue']) && $dueDetail['days_overdue'] > 0
                ? (int) $dueDetail['days_overdue']
                : ($silentDetail['days_since']
                    ?? (($lastAppt && $lastAppt->appointment_datetime)
                        ? max(0, (int) floor((Lead::salonToday()->timestamp - Carbon::parse($lastAppt->appointment_datetime)->startOfDay()->timestamp) / 86400))
                        : 0));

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
                'silent_detail' => $silentDetail,
            ];
        }

        // Daily Outreach Progress (Asia/Qatar today, branch-scoped + optional agent filter for Admin / Ops Lead)
        $viewer = $request->user();
        $canFilterOutreachAgent = $viewer && ($viewer->isAdmin() || !Lead::shouldScopeFollowUpsToAssignedAgent($viewer));
        $activeOutreachAgentId = ($canFilterOutreachAgent && $request->filled('outreach_agent_id'))
            ? (int) $request->query('outreach_agent_id')
            : null;
        $dailyOutreachStats = $this->computeDailyOutreachStats($activeBranch, $activeOutreachAgentId);
        $outreachAgents = $canFilterOutreachAgent
            ? User::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name'])
            : collect();

        return view('customers.index', compact(
            'customers',
            'ltv',
            'lastVisit',
            'dueCustomerIds',
            'activeSegment',
            'activeBranch',
            'activeTier',
            'activeSort',
            'activeVipOnly',
            'activeBatchSize',
            'silentTierCounts',
            'legacyMeta',
            'dailyOutreachStats',
            'canFilterOutreachAgent',
            'activeOutreachAgentId',
            'outreachAgents',
            'branchCounts',
            'segmentCounts',
            'customerTiers',
            'segments'
        ));
    }

    /**
     * Compute the 4 Zero-Overlap Outbound Reactivation Queues (optionally scoped to a branch),
     * universally shielded by OutboundSuppressionService:
     * 1. due_for_refill   — Due Back (Beauty Planner)
     * 2. package_renewal  — Package Renewals (excluding due_for_refill)
     * 3. silent_clients   — Silent Clients (>= 1 completed visit, >= 30d away, excluding #1 & #2)
     * 4. legacy_database  — Legacy 7k DB (0 appointments of any status, passing shield)
     *
     * Also returns `bleeding_vips` (VIP subset of `silent_clients`) for backward compatibility.
     */
    public function computeRetentionSegments(?string $branch = null): array
    {
        ClientPackage::expireDue();

        $normalizedBranch = Customer::normalizeBranchFilter($branch);
        $todayStart = Lead::salonToday();

        $customerBaseQuery = Customer::query()
            ->when($normalizedBranch, fn ($q) => $q->forBranch($normalizedBranch));

        $allCount = (clone $customerBaseQuery)->count();

        $branchCustomerLookup = $normalizedBranch
            ? (clone $customerBaseQuery)->pluck('id')->map(fn ($id) => (int) $id)->flip()
            : null;

        $suppressionService = app(OutboundSuppressionService::class);
        $suppressedLookup = $suppressionService->suppressedCustomerLookup(
            $branchCustomerLookup ? $branchCustomerLookup->keys()->all() : null,
            Customer::RETENTION_COOLDOWN_DAYS
        );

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

        // Priority 1: due_for_refill (Beauty Planner overdue/due_soon, shielded by OutboundSuppressionService)
        $dueQueue = (new ClientMaintenancePlanner())->dueQueue();
        $dueForRefillMap = [];
        $dueForRefillDetails = [];

        foreach ($dueQueue as $row) {
            $cid = (int) $row->customer_id;
            if ($branchCustomerLookup !== null && !$branchCustomerLookup->has($cid)) {
                continue;
            }
            if ($suppressedLookup->has($cid)) {
                continue;
            }

            $stat = $completedStats->get($cid);
            $completedCount = $stat ? (int) $stat->completed_count : (int) ($row->completed_visits_count ?? 1);
            $lastVisitAt = ($stat && $stat->last_visit) ? Carbon::parse($stat->last_visit) : null;
            $daysSinceLastVisit = $lastVisitAt
                ? (int) floor(($todayStart->timestamp - $lastVisitAt->copy()->startOfDay()->timestamp) / 86400)
                : (int) ($row->days_since_visit ?? 0);

            // If service used the generic 28d fallback (no explicit rebooking_interval_days configured)
            // and the client is already 30+ days away, route them to Silent Clients instead.
            $hasExplicitInterval = (bool) ($row->has_explicit_interval ?? true);
            if (!$hasExplicitInterval && $daysSinceLastVisit >= 30) {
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

        // Priority 2: package_renewal (excluding due_for_refill, shielded)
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
            if ($suppressedLookup->has($cid) || isset($dueForRefillMap[$cid])) {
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

        // Priority 3: silent_clients (ALL past clients with >= 1 completed visit, >= 30d away, excluding #1 & #2)
        $silentClients = [];
        $silentClientsDetails = [];
        $bleedingVips = [];

        foreach ($completedStats as $rawCid => $stat) {
            $cid = (int) $rawCid;
            if ($branchCustomerLookup !== null && !$branchCustomerLookup->has($cid)) {
                continue;
            }
            if ($suppressedLookup->has($cid)) {
                continue;
            }
            if (isset($dueForRefillMap[$cid]) || isset($packageRenewalMap[$cid])) {
                continue;
            }

            $completedCount = (int) $stat->completed_count;
            $lastVisitAt = $stat->last_visit ? Carbon::parse($stat->last_visit) : null;
            $daysSinceLastVisit = $lastVisitAt
                ? (int) floor(($todayStart->timestamp - $lastVisitAt->copy()->startOfDay()->timestamp) / 86400)
                : null;

            if ($completedCount < 1 || $daysSinceLastVisit === null || $daysSinceLastVisit < 30) {
                continue;
            }

            $netLtv = $salesLtv->has($cid)
                ? (float) $salesLtv->get($cid)
                : (float) $stat->price_sum;
            $isVip = ($completedCount >= 2) || ($netLtv >= 500);
            $tier = match (true) {
                $daysSinceLastVisit >= 90 => '90_plus',
                $daysSinceLastVisit >= 60 => '60_89',
                default => '30_59',
            };

            $silentClients[] = $cid;
            $silentClientsDetails[$cid] = [
                'days_since' => $daysSinceLastVisit,
                'tier' => $tier,
                'is_vip' => $isVip,
                'completed_count' => $completedCount,
                'net_ltv' => round($netLtv, 2),
                'last_visit' => $lastVisitAt?->toDateString(),
            ];

            if ($isVip) {
                $bleedingVips[] = $cid;
            }
        }

        // Priority 4: legacy_database (0 appointments of any status, passing universal suppression shield)
        $customersWithAnyAppt = DB::table('appointments')
            ->whereNotNull('customer_id')
            ->distinct()
            ->pluck('customer_id')
            ->map(fn ($id) => (int) $id)
            ->flip();

        $allScopedIds = (clone $customerBaseQuery)
            ->orderBy('customers.id')
            ->pluck('customers.id');

        $legacyDatabase = [];
        foreach ($allScopedIds as $rawCid) {
            $cid = (int) $rawCid;
            if ($customersWithAnyAppt->has($cid) || $suppressedLookup->has($cid)) {
                continue;
            }
            if (isset($dueForRefillMap[$cid]) || isset($packageRenewalMap[$cid])) {
                continue;
            }
            $legacyDatabase[] = $cid;
        }

        return [
            'all_count' => $allCount,
            'due_for_refill' => array_keys($dueForRefillMap),
            'due_for_refill_details' => $dueForRefillDetails,
            'package_renewal' => array_keys($packageRenewalMap),
            'package_renewal_details' => $packageRenewalDetails,
            'silent_clients' => $silentClients,
            'silent_clients_details' => $silentClientsDetails,
            'bleeding_vips' => array_values(array_unique($bleedingVips)),
            'legacy_database' => $legacyDatabase,
            'suppressed_ids' => $suppressedLookup->keys()->all(),
            'cooldown_ids' => $suppressedLookup->keys()->all(),
        ];
    }

    /**
     * Resolve deterministically ordered customer IDs for one of the 4 outbound tabs.
     *
     * @return list<int>
     */
    private function resolveOutboundSegmentIds(
        array $segments,
        string $segment,
        string $tier = 'all',
        string $sort = 'vip_first',
        bool $vipOnly = false
    ): array {
        if ($segment === 'silent_clients') {
            $details = $segments['silent_clients_details'] ?? [];
            $rows = [];
            foreach ($segments['silent_clients'] ?? [] as $cid) {
                $cid = (int) $cid;
                $info = $details[$cid] ?? null;
                if (!$info) {
                    continue;
                }
                if ($vipOnly && empty($info['is_vip'])) {
                    continue;
                }
                if ($tier !== 'all' && ($info['tier'] ?? '') !== $tier) {
                    continue;
                }
                $rows[] = [
                    'id' => $cid,
                    'is_vip' => !empty($info['is_vip']) ? 1 : 0,
                    'net_ltv' => (float) ($info['net_ltv'] ?? 0),
                    'completed_count' => (int) ($info['completed_count'] ?? 0),
                    'days_since' => (int) ($info['days_since'] ?? 0),
                ];
            }

            usort($rows, function (array $a, array $b) use ($sort): int {
                if ($sort === 'most_recent') {
                    return ($a['days_since'] <=> $b['days_since'])
                        ?: ($b['net_ltv'] <=> $a['net_ltv'])
                        ?: ($a['id'] <=> $b['id']);
                }
                if ($sort === 'longest_away') {
                    return ($b['days_since'] <=> $a['days_since'])
                        ?: ($b['net_ltv'] <=> $a['net_ltv'])
                        ?: ($a['id'] <=> $b['id']);
                }

                // Default: vip_first
                return ($b['is_vip'] <=> $a['is_vip'])
                    ?: ($b['net_ltv'] <=> $a['net_ltv'])
                    ?: ($b['completed_count'] <=> $a['completed_count'])
                    ?: ($b['days_since'] <=> $a['days_since'])
                    ?: ($a['id'] <=> $b['id']);
            });

            return array_column($rows, 'id');
        }

        if ($segment === 'due_for_refill') {
            $details = $segments['due_for_refill_details'] ?? [];
            $ids = array_map('intval', $segments['due_for_refill'] ?? []);
            usort($ids, function (int $a, int $b) use ($details): int {
                $da = (int) ($details[$a]['days_until'] ?? 0);
                $db = (int) ($details[$b]['days_until'] ?? 0);

                return ($da <=> $db) ?: ($a <=> $b);
            });

            return $ids;
        }

        if ($segment === 'package_renewal') {
            return array_values(array_map('intval', $segments['package_renewal'] ?? []));
        }

        if ($segment === 'legacy_database') {
            $ids = array_values(array_map('intval', $segments['legacy_database'] ?? []));
            sort($ids, SORT_NUMERIC);

            return $ids;
        }

        return [];
    }

    /**
     * Filter an ordered list of customer IDs by name/phone search without exceeding SQLite bind limits.
     *
     * @param  list<int>  $orderedIds
     * @return list<int>
     */
    private function filterOrderedIdsBySearch(array $orderedIds, string $search): array
    {
        if ($search === '' || empty($orderedIds)) {
            return $orderedIds;
        }

        $digits = preg_replace('/\D/', '', $search);
        $e164 = Customer::normalizePhoneE164($search);
        $matchedLookup = [];

        foreach (array_chunk($orderedIds, 400) as $chunk) {
            $chunkMatches = Customer::query()
                ->whereIn('customers.id', $chunk)
                ->where(function ($q) use ($search, $digits, $e164) {
                    $q->where('customers.name', 'like', '%' . $search . '%');
                    if ($digits !== '') {
                        $q->orWhere('customers.phone', 'like', '%' . $digits . '%');
                    }
                    if ($e164 !== '' && $e164 !== $digits) {
                        $q->orWhere('customers.phone', 'like', '%' . $e164 . '%');
                    }
                })
                ->pluck('customers.id');

            foreach ($chunkMatches as $id) {
                $matchedLookup[(int) $id] = true;
            }
        }

        return array_values(array_filter($orderedIds, fn (int $id) => isset($matchedLookup[$id])));
    }

    /**
     * Compute side-by-side branch counts safely across 7,000+ rows without SQLite parameter overflow.
     *
     * @param  list<int>|null  $scopedGlobalIds
     */
    private function computeBranchCounts(?array $scopedGlobalIds, string $search): array
    {
        $applySearch = static function ($query) use ($search): void {
            if ($search === '') {
                return;
            }
            $digits = preg_replace('/\D/', '', $search);
            $e164 = Customer::normalizePhoneE164($search);
            $query->where(function ($q) use ($search, $digits, $e164) {
                $q->where('customers.name', 'like', '%' . $search . '%');
                if ($digits !== '') {
                    $q->orWhere('customers.phone', 'like', '%' . $digits . '%');
                }
                if ($e164 !== '' && $e164 !== $digits) {
                    $q->orWhere('customers.phone', 'like', '%' . $e164 . '%');
                }
            });
        };

        if ($scopedGlobalIds === null) {
            $base = Customer::query();
            $applySearch($base);

            return [
                'all' => (clone $base)->count(),
                'old_airport' => (clone $base)->forBranch(Customer::BRANCH_OLD_AIRPORT)->count(),
                'wakrah' => (clone $base)->forBranch(Customer::BRANCH_WAKRAH)->count(),
                'unassigned' => (clone $base)->unassignedBranch()->count(),
            ];
        }

        if (empty($scopedGlobalIds)) {
            return ['all' => 0, 'old_airport' => 0, 'wakrah' => 0, 'unassigned' => 0];
        }

        $counts = ['all' => 0, 'old_airport' => 0, 'wakrah' => 0, 'unassigned' => 0];
        foreach (array_chunk($scopedGlobalIds, 400) as $chunk) {
            $base = Customer::query()->whereIn('customers.id', $chunk);
            $applySearch($base);

            $counts['all'] += (clone $base)->count();
            $counts['old_airport'] += (clone $base)->forBranch(Customer::BRANCH_OLD_AIRPORT)->count();
            $counts['wakrah'] += (clone $base)->forBranch(Customer::BRANCH_WAKRAH)->count();
            $counts['unassigned'] += (clone $base)->unassignedBranch()->count();
        }

        return $counts;
    }

    /**
     * Compute Today's Outreach Progress (Asia/Qatar) respecting active branch & optional agent filter:
     * - sent:    outreach logs created today with outcome = 'sent'
     * - replied: outreach logs created today with outcome = 'replied'
     * - booked:  distinct customers with an outreach log outcome = 'booked' today
     *            OR a sent/replied log in the last 7 days who booked a new non-cancelled appointment created today
     */
    public function computeDailyOutreachStats(?string $branch = null, ?int $agentId = null): array
    {
        if (!Schema::hasTable('customer_outreach_logs')) {
            return ['sent' => 0, 'replied' => 0, 'booked' => 0];
        }

        $appTz = config('app.timezone', 'Asia/Qatar');
        $qatarTodayStart = Lead::salonToday();
        $qatarTodayEnd = $qatarTodayStart->copy()->endOfDay();
        $startApp = $qatarTodayStart->copy()->timezone($appTz);
        $endApp = $qatarTodayEnd->copy()->timezone($appTz);
        $sevenDaysAgoApp = $qatarTodayStart->copy()->subDays(7)->timezone($appTz);

        $normalizedBranch = Customer::normalizeBranchFilter($branch);
        $baseLogs = CustomerOutreachLog::query()
            ->when($agentId, fn ($q) => $q->where('agent_id', $agentId))
            ->when($normalizedBranch, fn ($q) => $q->whereHas('customer', fn ($cq) => $cq->forBranch($normalizedBranch)));

        $todayLogs = (clone $baseLogs)
            ->whereBetween('created_at', [$startApp, $endApp]);

        $sentCount = (clone $todayLogs)->where('outcome', 'sent')->count();
        $repliedCount = (clone $todayLogs)->where('outcome', 'replied')->count();

        $explicitBookedCustomerIds = (clone $todayLogs)
            ->where('outcome', 'booked')
            ->distinct()
            ->pluck('customer_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $recentContactedCustomerIds = (clone $baseLogs)
            ->whereIn('outcome', ['sent', 'replied'])
            ->whereBetween('created_at', [$sevenDaysAgoApp, $endApp])
            ->distinct()
            ->pluck('customer_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $attributedBookedCustomerIds = [];
        if (!empty($recentContactedCustomerIds) && Schema::hasTable('appointments')) {
            foreach (array_chunk($recentContactedCustomerIds, 400) as $chunk) {
                $matched = Appointment::query()
                    ->whereIn('customer_id', $chunk)
                    ->whereNotIn('status', ['cancelled', 'no_show'])
                    ->whereBetween('created_at', [$startApp, $endApp])
                    ->distinct()
                    ->pluck('customer_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
                $attributedBookedCustomerIds = array_merge($attributedBookedCustomerIds, $matched);
            }
        }

        $distinctBookedIds = array_values(array_unique(array_merge(
            $explicitBookedCustomerIds,
            $attributedBookedCustomerIds
        )));

        return [
            'sent' => (int) $sentCount,
            'replied' => (int) $repliedCount,
            'booked' => count($distinctBookedIds),
        ];
    }

    /**
     * GET /customers/export-outreach-csv
     * Admin-only safe CSV export of post-suppression eligible contacts for any of the 4 outbound tabs.
     */
    public function exportOutreachCsv(Request $request)
    {
        if (!$request->user()?->isAdmin()) {
            abort(403, 'Only administrators can export outreach CSV lists.');
        }

        $activeBranch = Customer::normalizeBranchFilter($request->query('branch'));
        $rawSegment = strtolower(trim((string) $request->query('segment', 'legacy_database')));
        $requestedLegacyVipAlias = ($rawSegment === 'bleeding_vips');
        if ($requestedLegacyVipAlias) {
            $rawSegment = 'silent_clients';
        }
        $allowedOutbound = ['due_for_refill', 'silent_clients', 'legacy_database', 'package_renewal'];
        $segment = in_array($rawSegment, $allowedOutbound, true) ? $rawSegment : 'legacy_database';

        $rawTier = strtolower(trim((string) $request->query('tier', 'all')));
        $tier = in_array($rawTier, ['all', '30_59', '60_89', '90_plus'], true) ? $rawTier : 'all';

        $rawSort = strtolower(trim((string) $request->query('sort', 'vip_first')));
        $sort = in_array($rawSort, ['vip_first', 'most_recent', 'longest_away'], true) ? $rawSort : 'vip_first';

        $vipOnlyParam = $request->query('vip_only');
        $vipOnly = $vipOnlyParam !== null
            ? in_array(strtolower((string) $vipOnlyParam), ['1', 'true', 'yes', 'on'], true)
            : $requestedLegacyVipAlias;

        $search = trim((string) $request->query('search', ''));
        $limit = $request->filled('limit') ? max(1, (int) $request->query('limit')) : null;

        $segmentsData = $this->computeRetentionSegments($activeBranch);
        $orderedIds = $this->resolveOutboundSegmentIds($segmentsData, $segment, $tier, $sort, $vipOnly);
        $orderedIds = $this->filterOrderedIdsBySearch($orderedIds, $search);
        if ($limit !== null) {
            $orderedIds = array_slice($orderedIds, 0, $limit);
        }

        $segmentLabels = [
            'due_for_refill' => 'Due Back',
            'silent_clients' => 'Silent Clients',
            'legacy_database' => 'Legacy 7k DB',
            'package_renewal' => 'Package Renewals',
        ];
        $segmentLabel = $segmentLabels[$segment] ?? $segment;
        $filename = sprintf(
            'laleen-outreach-%s%s-%s.csv',
            $segment,
            $activeBranch ? ('-' . $activeBranch) : '',
            Lead::salonToday()->format('Y-m-d')
        );

        return response()->streamDownload(function () use ($orderedIds, $segmentLabel) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, [
                'Customer ID',
                'Name',
                'Phone (E.164)',
                'Branch',
                'Segment',
                'Last Visit',
                'LTV (QAR)',
                'Notes',
            ]);

            foreach (array_chunk($orderedIds, 400) as $chunk) {
                $customersById = Customer::whereIn('id', $chunk)->get()->keyBy('id');

                $salesLtv = Sale::whereIn('customer_id', $chunk)
                    ->get(['customer_id', 'services_total', 'products_total', 'packages_total', 'discount_amount'])
                    ->groupBy('customer_id')
                    ->map(fn ($sales) => round((float) $sales->sum(fn ($s) => max(0, (float) $s->services_total + (float) $s->products_total + (float) $s->packages_total - (float) $s->discount_amount)), 2));

                $lastVisits = Appointment::whereIn('customer_id', $chunk)
                    ->where('status', 'completed')
                    ->selectRaw('customer_id, MAX(appointment_datetime) as last_visit')
                    ->groupBy('customer_id')
                    ->pluck('last_visit', 'customer_id');

                foreach ($chunk as $cid) {
                    $c = $customersById->get($cid);
                    if (!$c) {
                        continue;
                    }
                    $e164Phone = Customer::normalizePhoneE164($c->phone) ?: (string) $c->phone;
                    $branchLabel = $c->branch_label ?? '';
                    $lastVisitStr = !empty($lastVisits[$cid])
                        ? Carbon::parse($lastVisits[$cid])->format('Y-m-d')
                        : '';
                    $ltvVal = number_format((float) ($salesLtv[$cid] ?? 0), 2, '.', '');

                    fputcsv($handle, [
                        $c->id,
                        $this->escapeCsvCell($c->name ?? ''),
                        $this->escapeCsvCell($e164Phone),
                        $this->escapeCsvCell($branchLabel),
                        $this->escapeCsvCell($segmentLabel),
                        $lastVisitStr,
                        $ltvVal,
                        $this->escapeCsvCell($c->notes ?? ''),
                    ]);
                }
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * Neutralize spreadsheet CSV formula injection (=, +, -, @, tab, CR) uniformly.
     */
    private function escapeCsvCell(?string $value): string
    {
        $str = str_replace(["\r\n", "\r", "\n"], ' ', (string) $value);
        if ($str !== '' && preg_match('/^[\t ]*[=+\-@]/', $str)) {
            return "'" . $str;
        }

        return $str;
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
     * POST /customers/sync-retention-leads (Deprecated — 410 Gone)
     * Bulk-dumping cold/retention contacts into `leads` is disabled to protect
     * Lead conversion KPIs and agent overdue SLAs. Use explicit
     * POST /customers/{customer}/promote-to-lead when a client replies.
     */
    public function syncRetentionToLeads(Request $request)
    {
        $user = $request->user();
        if (!$user || (!$user->canEdit('clients') && !$user->canEdit('leads'))) {
            abort(403, 'You do not have permission to sync retention leads.');
        }

        $message = 'Bulk syncing retention clients to Leads has been retired. Use "Client Replied -> Move to Leads" on individual outbound contacts.';

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'success' => false,
                'deprecated' => true,
                'message' => $message,
            ], 410);
        }

        return response($message, 410);
    }

    /**
     * POST /customers/{customer}/promote-to-lead
     * Explicitly promotes an outbound client who replied into `/leads` as a warm
     * follow-up lead while logging `replied` in `customer_outreach_logs` and strictly
     * preserving any existing `organic_*` source or `ad_lead_id` link.
     */
    public function promoteToLead(Request $request, Customer $customer)
    {
        $validated = $request->validate([
            'pipeline' => ['nullable', 'string', Rule::in(array_keys(CustomerOutreachLog::PIPELINES))],
            'notes' => ['nullable', 'string', 'max:500'],
            'branch' => ['nullable', 'string', 'max:40'],
            'service_interest' => ['nullable', 'string', 'max:160'],
        ]);

        $pipeline = $validated['pipeline'] ?? 'manual_360';
        $notes = isset($validated['notes']) ? trim((string) $validated['notes']) : null;
        if ($notes === '') {
            $notes = null;
        }
        $serviceInterest = isset($validated['service_interest']) ? trim((string) $validated['service_interest']) : null;
        if ($serviceInterest === '') {
            $serviceInterest = null;
        }

        $canonicalPhone = Customer::normalizePhoneE164($customer->phone) ?: trim((string) $customer->phone);
        if (!OutboundSuppressionService::hasValidPhone($canonicalPhone)) {
            $message = 'Client does not have a valid phone number to move to Leads.';
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => $message], 422);
            }

            return back()->with('error', $message);
        }

        $requestedBranch = isset($validated['branch']) ? Customer::normalizeBranch($validated['branch']) : null;
        $lastBranch = Appointment::where('customer_id', $customer->id)
            ->whereNotNull('branch')
            ->where('branch', '!=', '')
            ->where(function ($q) {
                $q->whereNull('status')->orWhere('status', '!=', 'cancelled');
            })
            ->orderByDesc('appointment_datetime')
            ->value('branch');
        $resolvedBranch = $requestedBranch
            ?: Customer::normalizeBranch($customer->branch ?? null)
            ?: Customer::normalizeBranch($lastBranch);

        $userId = $request->user()?->id;
        $pipelineLabel = CustomerOutreachLog::PIPELINES[$pipeline] ?? 'Outreach';

        [$log, $lead, $existed] = DB::transaction(function () use (
            $customer,
            $userId,
            $pipeline,
            $pipelineLabel,
            $notes,
            $serviceInterest,
            $canonicalPhone,
            $resolvedBranch
        ) {
            $outreachLog = CustomerOutreachLog::create([
                'customer_id' => $customer->id,
                'agent_id' => $userId,
                'pipeline' => $pipeline,
                'channel' => 'whatsapp',
                'outcome' => 'replied',
                'notes' => $notes !== null ? $notes : 'Client replied, moved to Leads',
            ]);

            $leadsHasBranch = Schema::hasColumn('leads', 'branch');
            $openLead = Lead::findOpenLeadByPhone($canonicalPhone, $customer->id);

            if ($openLead) {
                $existingRemarks = trim((string) ($openLead->customer_remarks ?? ''));
                $replyLine = $notes !== null ? "[Client Reply] {$notes}" : null;
                $updatedRemarks = $existingRemarks;
                if ($replyLine !== null && !str_contains($existingRemarks, $replyLine)) {
                    $updatedRemarks = $existingRemarks !== '' ? ($existingRemarks . ' | ' . $replyLine) : $replyLine;
                }

                // Strictly preserve existing source (including organic_*), ad_lead_id, category, and status
                $updates = [
                    'customer_id' => $openLead->customer_id ?: $customer->id,
                    'customer_remarks' => $updatedRemarks !== '' ? $updatedRemarks : $openLead->customer_remarks,
                ];
                if ($leadsHasBranch && !$openLead->branch && $resolvedBranch) {
                    $updates['branch'] = $resolvedBranch;
                }
                $openLead->fill($updates)->save();

                return [$outreachLog, $openLead, true];
            }

            $remarksText = $notes !== null
                ? "[{$pipelineLabel} Reply] {$notes}"
                : "[{$pipelineLabel} Reply] Client replied to outreach";

            $leadData = [
                'customer_id' => $customer->id,
                'phone' => $canonicalPhone,
                'category' => 'follow_up',
                'categories' => ['follow_up'],
                'source' => 'WhatsApp',
                'next_followup_date' => Lead::salonToday()->toDateString(),
                'assigned_agent_id' => $userId,
                'logged_by_user_id' => $userId,
                'service_interest' => $serviceInterest ? [$serviceInterest] : [Lead::GENERAL_INQUIRY_OPTION],
                'customer_remarks' => $remarksText,
            ];
            if ($leadsHasBranch && $resolvedBranch) {
                $leadData['branch'] = $resolvedBranch;
            }

            $createdLead = Lead::create($leadData);

            return [$outreachLog, $createdLead, false];
        });

        $log->load('agent:id,name');

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'existed' => $existed,
                'lead_id' => $lead->id,
                'leads_url' => route('leads.index', ['tab' => 'all']),
                'log' => $this->serializeOutreachLog($log),
                'message' => $existed
                    ? 'Reply logged and added to existing open lead.'
                    : 'Client moved to Leads for follow-up.',
            ], $existed ? 200 : 201);
        }

        return back()->with('success', $existed ? 'Reply logged on existing open lead.' : 'Client moved to Leads.');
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
