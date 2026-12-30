<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\Lead;
use App\Models\AdLeadEntry;
use App\Models\Staff;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\Product;
use App\Models\Customer;
use App\Models\Service;
use App\Models\AppointmentService;
use App\Models\AppointmentPriceOverride;
use App\Models\AppointmentUpsell;
use App\Models\Appointment;
use App\Models\Combo;
use App\Models\ClientPackage;
use App\Models\ClientPackageService;
use App\Models\ClientFreebieCredit;
use App\Models\ServiceFreebiePackage;
use App\Models\LoyaltyTransaction;
use App\Services\ServiceFreebieLifecycleService;
use App\Support\BookingConflictValidator;
use App\Support\LineDiscountCalculator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AppointmentController extends Controller
{
    private ?BookingConflictValidator $conflictValidatorInstance = null;
    private ?ServiceFreebieLifecycleService $freebieLifecycleInstance = null;

    private function conflictValidator(): BookingConflictValidator
    {
        return $this->conflictValidatorInstance ??= new BookingConflictValidator();
    }

    private function freebieService(): ServiceFreebieLifecycleService
    {
        return $this->freebieLifecycleInstance ??= new ServiceFreebieLifecycleService($this->conflictValidator());
    }

    /**
     * Roles allowed to deliberately override a soft scheduling/skill warning
     * (when explicitly opting in with `force_assign=1`), preventing reception
     * and booking teams from ever being hard-locked out of assigning a live booking.
     */
    private function canOverrideBookingConflict(?User $user): bool
    {
        if (!$user) {
            return false;
        }

        if ($user->isAdmin()) {
            return true;
        }

        $role = strtolower(trim((string) ($user->role ?? '')));
        if (!in_array($role, ['admin', 'salon_manager', 'manager', 'agent', 'sales_coordinator', 'ops_lead'], true)) {
            return false;
        }

        return $user->canEdit('bookings') || $user->canEdit('calendar');
    }

    /**
     * Soft operational warnings (skill mismatch, busy overlap, off-shift, outside branch hours)
     * may only be bypassed when the request explicitly sends `force_assign=1` by an authorized user.
     * Cross-branch locks and paid/closed locks are NEVER bypassed.
     */
    private function shouldBypassSoftConflict(Request $request, ?array $conflict): bool
    {
        if ($conflict === null || !$request->boolean('force_assign')) {
            return false;
        }

        if (!$this->canOverrideBookingConflict($request->user())) {
            return false;
        }

        $reason = (string) ($conflict['reason'] ?? '');

        return in_array($reason, [
            BookingConflictValidator::REASON_MISSING_SKILL,
            BookingConflictValidator::REASON_STAFF_BUSY,
            BookingConflictValidator::REASON_STAFF_OFF,
            BookingConflictValidator::REASON_OUTSIDE_HOURS,
        ], true);
    }

    /**
     * Canonical list of staff IDs that render as columns on the branch calendar
     * for the given date range (unfiltered by any single-staff view filter).
     *
     * @return array<int, int>
     */
    private function activeBranchCalendarStaffIds(string $branch, Carbon $rangeStart, Carbon $rangeEnd): array
    {
        $branchMatchValues = Customer::branchMatchValues($branch);

        $bookedStaffIds = Appointment::query()
            ->whereNotIn('status', ['cancelled', 'no_show'])
            ->whereNotNull('start_time')
            ->whereIn('branch', $branchMatchValues)
            ->whereBetween('appointment_datetime', [$rangeStart, $rangeEnd])
            ->pluck('staff_id')
            ->merge(
                AppointmentService::query()
                    ->where('is_pending', false)
                    ->whereHas('appointment', function ($q) use ($branchMatchValues, $rangeStart, $rangeEnd) {
                        $q->whereNotIn('status', ['cancelled', 'no_show'])
                            ->whereNotNull('start_time')
                            ->whereIn('branch', $branchMatchValues)
                            ->whereBetween('appointment_datetime', [$rangeStart, $rangeEnd]);
                    })
                    ->pluck('staff_id')
            )
            ->filter()
            ->unique()
            ->values();

        return Staff::query()
            ->where(function ($q) use ($bookedStaffIds) {
                $q->active();
                if ($bookedStaffIds->isNotEmpty()) {
                    $q->orWhereIn('id', $bookedStaffIds);
                }
            })
            ->where(function ($q) {
                $q->where('is_remote', false)->orWhereNull('is_remote');
            })
            ->whereDoesntHave('user', function ($uq) {
                $uq->whereRaw("LOWER(TRIM(COALESCE(role, ''))) = 'agent'");
            })
            ->where(function ($q) use ($branch) {
                $q->where('branch', $branch)->orWhere('branch', 'both');
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
    const BRANCH_LABELS = [
        'old_airport' => 'Old Airport',
        'wakrah' => 'Al Wakrah',
    ];

    /**
     * Normalize incoming branch values ('Al Wakrah', 'Wakrah', 'al_wakrah',
     * 'Old Airport', etc.) to canonical DB keys ('old_airport' or 'wakrah'),
     * while leaving unrecognized values untouched so validation still rejects
     * retired keys like 'home_service'.
     */
    private function normalizeRequestBranch(Request $request, bool $fallbackToActiveBranch = true): void
    {
        if ($request->filled('branch') && is_string($request->input('branch'))) {
            $normalized = Customer::normalizeBranch($request->input('branch'));
            if ($normalized !== null) {
                $request->merge(['branch' => $normalized]);
            }
            return;
        }

        if ($fallbackToActiveBranch && !$request->filled('branch')) {
            foreach (['active_branch', 'calendar_branch'] as $fallbackKey) {
                if ($request->filled($fallbackKey) && is_string($request->input($fallbackKey))) {
                    $normalized = Customer::normalizeBranch($request->input($fallbackKey));
                    if ($normalized !== null) {
                        $request->merge(['branch' => $normalized]);
                        return;
                    }
                }
            }
        }
    }

    /**
     * Check whether a staff member is assigned to the given canonical physical branch.
     * Remote staff (is_remote = true or branch = null/'remote') and Chat Agents NEVER match salon branches.
     */
    private function staffMatchesBranch(?Staff $staff, string $branch): bool
    {
        if (!$staff || $staff->isRemote()) {
            return false;
        }

        $linkedUser = $staff->relationLoaded('user') ? $staff->user : ($staff->user_id ? $staff->user : null);
        if ($linkedUser && strtolower(trim((string) $linkedUser->role)) === 'agent') {
            return false;
        }

        if ($staff->branch === 'both') {
            return true;
        }

        $staffBranch = Customer::normalizeBranch($staff->branch) ?? $staff->branch;

        return $staffBranch === $branch;
    }

    const PAID_BOOKING_LOCKED_MESSAGE = 'This booking is already paid and closed. Only a user with Finance edit access can void/cancel a paid sale before making changes.';
    const FINANCE_REVERSAL_FORBIDDEN_MESSAGE = 'Finance edit permission is required to cancel, reverse, or delete a paid booking.';
    const UNPICKED_COMBO_CHECKOUT_MESSAGE = "Please select the combo service(s) performed today before completing checkout, or confirm 'Package Pre-Purchase Only' if 0 services were performed today.";

    const PERIOD_LABELS = [
        'today' => 'Today',
        'tomorrow' => 'Tomorrow',
        'yesterday' => 'Yesterday',
        'this_week' => 'This Week',
        'this_month' => 'This Month',
        'last_month' => 'Last Month',
        'all_time' => 'All Time',
        'custom' => 'Custom Range',
    ];

    private function rejectPaidBookingMutation(Request $request, bool $alwaysJson = false)
    {
        return $this->conflictValidator()->toResponse($request, [
            'reason' => 'paid_locked',
            'field' => 'booking',
            'message' => self::PAID_BOOKING_LOCKED_MESSAGE,
        ], $alwaysJson);
    }

    private function guardFinancePermissionForPaidReversal(Request $request, Appointment $appointment)
    {
        if (!$appointment->sale()->exists()) {
            return null;
        }

        $user = $request->user() ?: auth()->user();
        if (!$user || !$user->canEdit('finance')) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'reason' => 'forbidden',
                    'message' => self::FINANCE_REVERSAL_FORBIDDEN_MESSAGE,
                ], 403);
            }

            abort(403, self::FINANCE_REVERSAL_FORBIDDEN_MESSAGE);
        }

        return null;
    }

    /**
     * Resolve a named period into a [from, to] Carbon range. Picking a date
     * range is a dropdown choice, not free-hand typing.
     */
    private function resolvePeriod(string $period): array
    {
        $now = now();

        return match ($period) {
            'today' => [$now->copy()->startOfDay(), $now->copy()->endOfDay()],
            'tomorrow' => [$now->copy()->addDay()->startOfDay(), $now->copy()->addDay()->endOfDay()],
            'yesterday' => [$now->copy()->subDay()->startOfDay(), $now->copy()->subDay()->endOfDay()],
            'this_week' => [$now->copy()->startOfWeek(Carbon::SUNDAY), $now->copy()->endOfWeek(Carbon::SATURDAY)],
            'last_month' => [$now->copy()->subMonthNoOverflow()->startOfMonth(), $now->copy()->subMonthNoOverflow()->endOfMonth()],
            'all_time' => [
                ($earliest = Appointment::min('appointment_datetime'))
                    ? Carbon::parse($earliest)->startOfDay()
                    : $now->copy()->startOfMonth(),
                null,
            ],
            default => [$now->copy()->startOfMonth(), $now->copy()->endOfMonth()],
        };
    }

    /**
     * Bookings Analytics: read-only reporting over appointments, filterable
     * by period and branch only. Creating/rescheduling/checking out bookings
     * all happen on the Enhanced Calendar page.
     */
    public function index(Request $request)
    {
        $activeTab = strtolower(trim((string) $request->query('tab', 'bookings')));
        if (!in_array($activeTab, ['bookings', 'analytics'], true)) {
            $activeTab = 'bookings';
        }

        $period = $request->filled('period') && array_key_exists($request->period, self::PERIOD_LABELS)
            ? $request->period
            : 'this_month';

        if ($period === 'custom') {
            $from = $request->filled('from') ? Carbon::parse($request->from)->startOfDay() : now()->startOfMonth();
            $to = $request->filled('to') ? Carbon::parse($request->to)->endOfDay() : now()->endOfDay();
            if ($from->gt($to)) {
                [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
            }
        } else {
            [$from, $to] = $this->resolvePeriod($period);
        }

        $normalizedFilterBranch = $request->filled('branch') ? Customer::normalizeBranch((string) $request->input('branch')) : null;
        $branch = ($normalizedFilterBranch && array_key_exists($normalizedFilterBranch, self::BRANCH_LABELS))
            ? $normalizedFilterBranch
            : null;

        $rawServiceFilter = trim((string) $request->input('service_filter', ''));
        if ($rawServiceFilter === '' && is_numeric($request->input('service_id')) && (int) $request->input('service_id') > 0) {
            $rawServiceFilter = 'service:' . (int) $request->input('service_id');
        }

        $serviceFilter = null;
        $serviceFilterType = null;
        $serviceId = null;
        $selectedService = null;
        $selectedCombo = null;
        $selectedFreebiePackage = null;
        $selectedServiceFilterLabel = null;

        if (preg_match('/^(service|combo|freebie):(\d+)$/', $rawServiceFilter, $sfMatch)) {
            $sfType = $sfMatch[1];
            $sfId = (int) $sfMatch[2];

            if ($sfType === 'service' && $sfId > 0) {
                $selectedService = Service::query()->find($sfId, ['id', 'name']);
                if ($selectedService) {
                    $serviceFilter = 'service:' . $selectedService->id;
                    $serviceFilterType = 'service';
                    $serviceId = (int) $selectedService->id;
                    $selectedServiceFilterLabel = $selectedService->name;
                }
            } elseif ($sfType === 'combo' && $sfId > 0) {
                $selectedCombo = Combo::query()->find($sfId, ['id', 'name']);
                if ($selectedCombo) {
                    $serviceFilter = 'combo:' . $selectedCombo->id;
                    $serviceFilterType = 'combo';
                    $selectedServiceFilterLabel = $selectedCombo->name;
                }
            } elseif ($sfType === 'freebie' && $sfId > 0) {
                $selectedFreebiePackage = ServiceFreebiePackage::query()->find($sfId, ['id', 'name']);
                if ($selectedFreebiePackage) {
                    $serviceFilter = 'freebie:' . $selectedFreebiePackage->id;
                    $serviceFilterType = 'freebie';
                    $selectedServiceFilterLabel = $selectedFreebiePackage->name;
                }
            }
        }

        $query = Appointment::query()->with([
            'agent',
            'staff',
            'sale',
            'clientPackages.combo',
            'clientPackages.services',
            'clientPackages.holdStaff',
            'appointmentServices.staff',
        ]);
        if ($to !== null) {
            $query->whereBetween('appointment_datetime', [$from, $to]);
        } else {
            $query->where('appointment_datetime', '>=', $from);
        }

        if ($branch) {
            $query->whereIn('branch', Customer::branchMatchValues($branch));
        }

        if ($selectedService) {
            $svcId = (int) $selectedService->id;
            $svcNameLower = mb_strtolower(trim((string) $selectedService->name));

            $query->where(function ($q) use ($svcId, $svcNameLower) {
                // 1. Relational line items (handles single, multi-service, duplicate, combo, and freebie bookings)
                $q->whereHas('appointmentServices', function ($sq) use ($svcId, $svcNameLower) {
                    $sq->where('service_id', $svcId);
                    if ($svcNameLower !== '') {
                        $sq->orWhereRaw('LOWER(TRIM(name)) = ?', [$svcNameLower]);
                    }
                });

                // 2. Client package services (redeemed / held combo services)
                $q->orWhereHas('clientPackages.services', function ($pq) use ($svcId, $svcNameLower) {
                    $pq->where('service_id', $svcId);
                    if ($svcNameLower !== '') {
                        $pq->orWhereRaw('LOWER(TRIM(service_name)) = ?', [$svcNameLower]);
                    }
                });

                // 3. Legacy comma-separated `appointments.service_name` fallback (exact token matching)
                if ($svcNameLower !== '') {
                    $q->orWhereRaw('LOWER(TRIM(service_name)) = ?', [$svcNameLower])
                      ->orWhereRaw('LOWER(service_name) LIKE ?', [$svcNameLower . ',%'])
                      ->orWhereRaw('LOWER(service_name) LIKE ?', ['%, ' . $svcNameLower . ',%'])
                      ->orWhereRaw('LOWER(service_name) LIKE ?', ['%,' . $svcNameLower . ',%'])
                      ->orWhereRaw('LOWER(service_name) LIKE ?', ['%, ' . $svcNameLower])
                      ->orWhereRaw('LOWER(service_name) LIKE ?', ['%,' . $svcNameLower]);
                }
            });
        } elseif ($selectedCombo) {
            $comboId = (int) $selectedCombo->id;
            $comboNameLower = mb_strtolower(trim((string) $selectedCombo->name));

            $query->where(function ($q) use ($comboId, $comboNameLower) {
                $q->where('combo_id', $comboId)
                  ->orWhereHas('clientPackages', function ($pq) use ($comboId, $comboNameLower) {
                      $pq->where('combo_id', $comboId);
                      if ($comboNameLower !== '') {
                          $pq->orWhereRaw('LOWER(TRIM(combo_name)) = ?', [$comboNameLower]);
                      }
                  })
                  ->orWhereHas('appointmentServices', function ($sq) use ($comboId, $comboNameLower) {
                      $sq->where('combo_id', $comboId);
                      if ($comboNameLower !== '') {
                          $sq->orWhereRaw('LOWER(TRIM(combo_name)) = ?', [$comboNameLower]);
                      }
                  });

                if ($comboNameLower !== '') {
                    $q->orWhereRaw('LOWER(TRIM(combo_name)) = ?', [$comboNameLower])
                      ->orWhereRaw('LOWER(combo_name) LIKE ?', [$comboNameLower . ',%'])
                      ->orWhereRaw('LOWER(combo_name) LIKE ?', ['%, ' . $comboNameLower . ',%'])
                      ->orWhereRaw('LOWER(combo_name) LIKE ?', ['%,' . $comboNameLower . ',%'])
                      ->orWhereRaw('LOWER(combo_name) LIKE ?', ['%, ' . $comboNameLower])
                      ->orWhereRaw('LOWER(combo_name) LIKE ?', ['%,' . $comboNameLower]);
                }
            });
        } elseif ($selectedFreebiePackage) {
            $pkgId = (int) $selectedFreebiePackage->id;

            $query->where(function ($q) use ($pkgId) {
                $q->where('freebie_package_id', $pkgId)
                  ->orWhereHas('appointmentServices', fn ($sq) => $sq->where('freebie_package_id', $pkgId))
                  ->orWhereHas('anchoredFreebieCredits', fn ($cq) => $cq->where('package_id', $pkgId))
                  ->orWhereHas('redeemedFreebieCredits', fn ($cq) => $cq->where('package_id', $pkgId));
            });
        }

        $search = trim((string) $request->get('search', ''));
        if ($search !== '') {
            // Phone is stored digits-only, so a search like "+974 5551 2345"
            // or "(555) 1234" still matches by comparing digits-only too.
            $searchDigits = preg_replace('/\D/', '', $search);
            $query->where(function ($q) use ($search, $searchDigits) {
                $q->where('customer_name', 'like', '%' . $search . '%');
                if ($searchDigits !== '') {
                    $q->orWhere('phone', 'like', '%' . $searchDigits . '%');
                }
            });
        }

        // Aggregates are computed over the full filtered set, not just the current page.
        $all = (clone $query)->get();
        if ($to === null) {
            $latestInSet = $all->max('appointment_datetime');
            $to = $latestInSet ? Carbon::parse($latestInSet)->endOfDay() : now()->endOfMonth();
            if ($to->lt($from)) {
                $to = $from->copy()->endOfDay();
            }
        }
        $activeAppointments = $all->whereNotIn('status', ['cancelled', 'no_show']);

        $totalBookings = $all->count();
        $activeBookingsCount = $activeAppointments->count();
        $projectedRevenue = (float) $activeAppointments->sum('price');
        $collectedRevenue = (float) $all->sum(fn($a) => $a->sale
            ? max(0, (float) $a->sale->services_total + (float) $a->sale->products_total + (float) $a->sale->packages_total - (float) $a->sale->discount_amount)
            : 0.0);
        $totalRevenue = $projectedRevenue;
        $avgBookingValue = $activeBookingsCount ? $totalRevenue / $activeBookingsCount : 0;
        $uniqueCustomers = $all->pluck('phone')->filter()->unique()->count();

        $statusCounts = $all->groupBy('status')->map->count();
        $statusLabels = $statusCounts->keys()->map(fn($s) => ucwords(str_replace('_', ' ', $s)))->values();

        $branchStats = collect(self::BRANCH_LABELS)->map(function ($label, $key) use ($all) {
            $group = $all->where('branch', $key);
            $activeGroup = $group->whereNotIn('status', ['cancelled', 'no_show']);
            $collected = (float) $group->sum(fn($a) => $a->sale
                ? max(0, (float) $a->sale->services_total + (float) $a->sale->products_total + (float) $a->sale->packages_total - (float) $a->sale->discount_amount)
                : 0.0);
            return [
                'label' => $label,
                'count' => $group->count(),
                'active_count' => $activeGroup->count(),
                'revenue' => (float) $activeGroup->sum('price'),
                'collected_revenue' => $collected,
            ];
        })->values();

        // Falls back to weekly buckets once the range is too wide for a legible daily x-axis.
        $weekly = $from->diffInDays($to) > 62;
        $bucketKey = fn($date) => $weekly ? $date->format('o-W') : $date->format('Y-m-d');
        $bucketLabel = fn($date) => $weekly ? 'Wk ' . $date->format('W M') : $date->format('d M');

        $grouped = $all->groupBy(fn($a) => $bucketKey($a->appointment_datetime));
        $dailyTrend = collect();
        $cursor = $from->copy()->startOfDay();
        $end = $to->copy()->startOfDay();
        while ($cursor->lte($end)) {
            $key = $bucketKey($cursor);
            if (!$dailyTrend->has($bucketLabel($cursor))) {
                $dailyTrend[$bucketLabel($cursor)] = $grouped->get($key, collect())->count();
            }
            $cursor->addDay();
        }

        $appointments = $query->orderBy('appointment_datetime', 'desc')->paginate(25)->withQueryString();

        $services = Service::with('category:id,name')->orderBy('name')->get(['id', 'name', 'category_id', 'price', 'duration']);
        $combos = Combo::query()
            ->where(function ($q) {
                $q->where('status', 'active')->orWhereNull('status');
            })
            ->orderBy('name')
            ->get(['id', 'name', 'price']);
        $freebiePackages = ServiceFreebiePackage::query()
            ->active()
            ->with('anchorService:id,name')
            ->orderBy('name')
            ->get(['id', 'name', 'anchor_service_id', 'price', 'free_choices_count']);
        $activeStaffs = Staff::active()->orderBy('name')->get(['id', 'name', 'branch']);

        return view('appointments.index', compact(
            'appointments',
            'activeTab',
            'period',
            'branch',
            'serviceFilter',
            'serviceFilterType',
            'selectedServiceFilterLabel',
            'serviceId',
            'selectedService',
            'selectedCombo',
            'selectedFreebiePackage',
            'search',
            'services',
            'combos',
            'freebiePackages',
            'activeStaffs',
            'from',
            'to',
            'totalBookings',
            'activeBookingsCount',
            'totalRevenue',
            'projectedRevenue',
            'collectedRevenue',
            'avgBookingValue',
            'uniqueCustomers',
            'statusCounts',
            'statusLabels',
            'branchStats',
            'dailyTrend'
        ));
    }

    public function store(Request $request)
    {
        $this->normalizeRequestBranch($request);

        if ($request->filled('phone') && is_string($request->input('phone'))) {
            $sanitizedPhone = preg_replace('/[\s\-\(\)]+/', '', trim($request->input('phone')));
            if (str_starts_with($sanitizedPhone, '00')) {
                $sanitizedPhone = '+' . substr($sanitizedPhone, 2);
            }
            $request->merge(['phone' => $sanitizedPhone]);
        }

        $isUnscheduled = $request->boolean('unscheduled')
            || ($request->filled('booking_date') && !$request->filled('start_time') && !$request->filled('appointment_datetime'));

        if (!$isUnscheduled && !$request->filled('staff_id')) {
            $firstPerServiceStaffId = null;
            foreach ((array) $request->input('service_staff', []) as $candidateStaffId) {
                if (!empty($candidateStaffId)) {
                    $firstPerServiceStaffId = (int) $candidateStaffId;
                    break;
                }
            }
            if (!$firstPerServiceStaffId) {
                foreach ((array) $request->input('redeem_service_staff', []) as $candidateStaffId) {
                    if (!empty($candidateStaffId)) {
                        $firstPerServiceStaffId = (int) $candidateStaffId;
                        break;
                    }
                }
            }
            if (!$firstPerServiceStaffId) {
                foreach ((array) $request->input('packages', []) as $pkgRow) {
                    foreach ((array) ($pkgRow['service_staff'] ?? []) as $candidateStaffId) {
                        if (!empty($candidateStaffId)) {
                            $firstPerServiceStaffId = (int) $candidateStaffId;
                            break 2;
                        }
                    }
                }
            }
            if (!$firstPerServiceStaffId) {
                foreach ($this->freebieService()->extractAnchorPackageInputs($request) as $fPkgRow) {
                    if (!empty($fPkgRow['anchor_staff_id'])) {
                        $firstPerServiceStaffId = (int) $fPkgRow['anchor_staff_id'];
                        break;
                    }
                    foreach ((array) ($fPkgRow['slots'] ?? []) as $slotRow) {
                        if (is_array($slotRow) && !empty($slotRow['staff_id'])) {
                            $firstPerServiceStaffId = (int) $slotRow['staff_id'];
                            break 2;
                        }
                    }
                }
            }
            if (!$firstPerServiceStaffId) {
                foreach ($this->freebieService()->extractRedemptionInputs($request) as $fRedeemRow) {
                    if (!empty($fRedeemRow['staff_id'])) {
                        $firstPerServiceStaffId = (int) $fRedeemRow['staff_id'];
                        break;
                    }
                }
            }
            if ($firstPerServiceStaffId) {
                $request->merge(['staff_id' => $firstPerServiceStaffId]);
            }
        }

        $rawBookingAgentInput = $request->input('booking_agent_id');
        if (($rawBookingAgentInput === null || $rawBookingAgentInput === '') && $request->filled('booking_agent')) {
            $rawBookingAgentInput = $request->input('booking_agent');
        }
        if (($rawBookingAgentInput === null || $rawBookingAgentInput === '') && $request->input('booking_agent_type') === Appointment::BOOKING_AGENT_SALON_STAFF) {
            $rawBookingAgentInput = Appointment::BOOKING_AGENT_SALON_STAFF;
        }

        $defaultedSelfAgentSelection = null;
        $storeActor = $request->user();
        if (
            ($rawBookingAgentInput === null || $rawBookingAgentInput === '')
            && $storeActor
            && strtolower(trim((string) $storeActor->role)) === 'agent'
        ) {
            $rawBookingAgentInput = (string) $storeActor->id;
            $defaultedSelfAgentSelection = [
                'booking_agent_id' => (int) $storeActor->id,
                'booking_agent_type' => Appointment::BOOKING_AGENT_TYPE_AGENT,
                'label' => Appointment::canonicalAgentShortName($storeActor->name) ?? $storeActor->name,
            ];
        }

        $request->merge(['booking_agent_id' => $rawBookingAgentInput ?? '']);

        $rules = [
            'customer_name' => 'required|string|max:255',
            'phone' => ['required', 'string', 'max:20', 'regex:/^\+?[1-9]\d{6,14}$/'],
            'appointment_datetime' => $isUnscheduled ? 'nullable|date' : 'required|date',
            'booking_date' => $isUnscheduled ? 'required_without:appointment_datetime|nullable|date' : 'nullable|date',
            'start_time' => 'nullable|string',
            'unscheduled' => 'nullable|boolean',
            'service_name' => 'nullable|array',
            'service_name.*' => 'string|max:255',
            'service_id' => 'nullable|array',
            'service_id.*' => 'nullable|integer|exists:services,id',
            'service_price' => 'nullable|array',
            'service_price.*' => 'nullable|numeric|min:0',
            'service_discount_type' => 'nullable|array',
            'service_discount_type.*' => 'nullable|in:fixed,flat,percent',
            'service_discount_value' => 'nullable|array',
            'service_discount_value.*' => 'nullable|numeric|min:0',
            'service_discount_reason' => 'nullable|array',
            'service_discount_reason.*' => 'nullable|string|max:150',
            'service_staff' => 'nullable|array',
            'service_staff.*' => 'nullable|exists:staff,id',
            'service_sort_order' => 'nullable|array',
            'service_sort_order.*' => 'nullable|integer|min:0',
            'service_is_parallel' => 'nullable|array',
            'branch' => 'required|in:old_airport,wakrah',
            'price' => 'nullable|numeric',
            'booking_agent_id' => [
                'required',
                function (string $attribute, mixed $value, \Closure $fail) use ($request, $defaultedSelfAgentSelection): void {
                    if ($defaultedSelfAgentSelection !== null) {
                        return;
                    }
                    if (Appointment::resolveBookingAgentSelection($value, $request->input('booking_agent_type')) === null) {
                        $fail(Appointment::BOOKING_AGENT_VALIDATION_ERROR);
                    }
                },
            ],
            'staff_id' => 'nullable|exists:staff,id',
            'decide_in_salon' => 'nullable|boolean',
            'packages' => 'nullable|array',
            'packages.*.combo_id' => 'required_with:packages|integer|exists:combos,id',
            'packages.*.immediate_service_ids' => 'nullable|array',
            'packages.*.immediate_service_ids.*' => 'integer|exists:services,id',
            'packages.*.pending_service_ids' => 'nullable|array',
            'packages.*.pending_service_ids.*' => 'integer|exists:services,id',
            'packages.*.extra_service_ids' => 'nullable|array',
            'packages.*.extra_service_ids.*' => 'integer|exists:services,id',
            'packages.*.custom_price' => 'nullable|numeric|min:0',
            'packages.*.is_custom_combo' => 'nullable|boolean',
            'packages.*.combo_override_reason' => 'nullable|string|max:150',
            'packages.*.custom_quantity' => 'nullable|integer|min:1',
            'packages.*.service_staff' => 'nullable|array',
            'packages.*.service_sort_order' => 'nullable|array',
            'packages.*.service_parallel' => 'nullable|array',
            'redeem_service_ids' => 'nullable|array',
            'redeem_service_ids.*' => 'string',
            'redeem_service_staff' => 'nullable|array',
            'redeem_service_sort_order' => 'nullable|array',
            'redeem_service_parallel' => 'nullable|array',
            'freebie_package_id' => 'nullable|integer|exists:service_freebie_packages,id',
            'freebie_discount_type' => 'nullable|in:fixed,flat,percent',
            'freebie_discount_value' => 'nullable|numeric|min:0',
            'freebie_price' => 'nullable|numeric|min:0',
            'freebie_discount_reason' => 'nullable|string|max:150',
            'anchor_staff_id' => 'nullable|exists:staff,id',
            'freebie_slots' => 'nullable|array',
            'freebie_packages' => 'nullable|array',
            'freebie_packages.*.package_id' => 'required_with:freebie_packages|integer|exists:service_freebie_packages,id',
            'freebie_packages.*.discount_type' => 'nullable|in:fixed,flat,percent',
            'freebie_packages.*.discount_value' => 'nullable|numeric|min:0',
            'freebie_packages.*.price' => 'nullable|numeric|min:0',
            'freebie_packages.*.discount_reason' => 'nullable|string|max:150',
            'redeem_freebies' => 'nullable|array',
            'freebie_credit_id' => 'nullable|integer',
            'freebie_service_id' => 'nullable|integer',
            'freebie_staff_id' => 'nullable|exists:staff,id',
            'redeem_freebie_tokens' => 'nullable|array',
            'redeem_freebie_staff' => 'nullable|array',
            'redeem_freebie_sort_order' => 'nullable|array',
            'redeem_freebie_parallel' => 'nullable|array',
        ];

        $messages = [
            'customer_name.required' => 'Please select an existing client or add a new client.',
            'phone.required' => 'Please select an existing client or add a new client.',
            'appointment_datetime.required' => 'Appointment date and time is required.',
            'booking_date.required_without' => 'Appointment date is required.',
            'service_name.required_without_all' => 'At least one service must be selected.',
            'branch.required' => 'Please select a branch.',
            'branch.in' => 'Selected branch is invalid.',
            'staff_id.required' => 'Please select a staff member.',
            'staff_id.exists' => 'Selected staff does not exist.',
            'booking_agent_id.required' => Appointment::BOOKING_AGENT_VALIDATION_ERROR,
            'booking_agent_id.exists' => Appointment::BOOKING_AGENT_VALIDATION_ERROR,
            'service_name.*.string' => 'Each service must be a valid string.',
            'service_name.*.max' => 'Each service name cannot exceed 255 characters.',
            'phone.regex' => 'Enter a valid phone number with country code, e.g. +974XXXXXXXX.'
        ];

        $request->validate($rules, $messages);

        $bookingAgentSelection = $defaultedSelfAgentSelection ?? Appointment::resolveBookingAgentSelection(
            $request->input('booking_agent_id'),
            $request->input('booking_agent_type')
        );

        $rawServiceNames = array_values(array_filter(
            array_map('trim', (array) $request->input('service_name', [])),
            fn ($n) => $n !== '' && !in_array(strtolower($n), ['choose in salon', 'decide in salon', 'services tbd in salon'], true)
        ));
        $rawFreebieAnchorInputs = $this->freebieService()->extractAnchorPackageInputs($request);
        $rawFreebieRedemptionInputs = $this->freebieService()->extractRedemptionInputs($request);

        // If 1-click single freebie redemption passed freebie_credit_id alongside service_name,
        // treat that service strictly as the 0.00 QAR freebie redemption (not an extra paid standalone line).
        if ($request->filled('freebie_credit_id') && count($rawFreebieRedemptionInputs) === 1 && count($rawServiceNames) === 1) {
            $rawServiceNames = [];
        }

        $hasRealServices = !empty($rawServiceNames);
        $hasRawPackages = !empty(array_filter((array) $request->input('packages', [])));
        $hasRawRedemptions = !empty(array_filter((array) $request->input('redeem_service_ids', [])));
        $hasFreebieAnchors = !empty($rawFreebieAnchorInputs);
        $hasFreebieRedemptions = !empty($rawFreebieRedemptionInputs);
        $isDecideInSalon = ($hasRealServices || $hasRawPackages || $hasRawRedemptions || $hasFreebieAnchors || $hasFreebieRedemptions)
            ? false
            : $request->boolean('decide_in_salon');

        if (!$hasRealServices && !$hasRawPackages && !$hasRawRedemptions && !$hasFreebieAnchors && !$hasFreebieRedemptions && !$isDecideInSalon) {
            return $this->conflictValidator()->toResponse($request, [
                'reason' => 'validation',
                'field' => 'service_name',
                'message' => 'At least one service, combo package, or Decide in Salon must be selected.',
            ]);
        }

        if ($isDecideInSalon && $request->input('then') === 'checkout') {
            return $this->conflictValidator()->toResponse($request, [
                'reason' => 'decide_in_salon',
                'field' => 'services',
                'message' => 'Please add the service(s) or combo performed before completing checkout.',
            ]);
        }

        $rawDateSource = $request->booking_date ?: $request->appointment_datetime;
        $appointmentDate = Carbon::parse($rawDateSource)->format('Y-m-d');
        $staffId = $request->staff_id ? (int) $request->staff_id : null;
        $phone = Customer::normalizePhone($request->phone);

        $existingCustomer = Customer::whereIn('phone', Customer::phoneMatchVariants($request->phone))
            ->first();

        if ($existingCustomer) {
            ClientPackage::expireDue($existingCustomer->id);
        }

        [$packagePlans, $packagePlanError, $packagePlanConflict] = $this->buildPackagePurchasePlans(
            $request->input('packages', []),
            (string) $request->branch
        );
        if ($packagePlanError) {
            return $this->conflictValidator()->toResponse($request, $packagePlanConflict ?? [
                'reason' => 'validation',
                'field' => 'packages',
                'message' => $packagePlanError,
            ]);
        }

        [$redemptionPlans, $redemptionPlanError, $redemptionPlanConflict] = $existingCustomer
            ? $this->buildPackageRedemptionPlans(
                $request->input('redeem_service_ids', []),
                $existingCustomer,
                null,
                is_array($request->input('redeem_service_staff')) ? $request->input('redeem_service_staff') : [],
                (string) $request->branch,
                is_array($request->input('redeem_service_sort_order')) ? $request->input('redeem_service_sort_order') : [],
                is_array($request->input('redeem_service_parallel')) ? $request->input('redeem_service_parallel') : []
            )
            : [[], (!empty($request->input('redeem_service_ids', [])) ? 'Client profile is required to redeem a package.' : null), null];
        if ($redemptionPlanError) {
            return $this->conflictValidator()->toResponse($request, $redemptionPlanConflict ?? [
                'reason' => 'validation',
                'field' => 'redeem_service_ids',
                'message' => $redemptionPlanError,
            ]);
        }

        [$freebieAnchorPlans, $freebieAnchorError, $freebieAnchorConflict] = $this->freebieService()->buildAnchorPurchasePlans(
            $rawFreebieAnchorInputs,
            (string) $request->branch,
            $staffId
        );
        if ($freebieAnchorError !== null) {
            return $this->conflictValidator()->toResponse($request, $freebieAnchorConflict ?? [
                'reason' => 'validation',
                'field' => 'freebie_package_id',
                'message' => $freebieAnchorError,
            ]);
        }

        [$freebieRedemptionPlans, $freebieRedeemError, $freebieRedeemConflict] = $this->freebieService()->buildFreebieRedemptionPlans(
            $rawFreebieRedemptionInputs,
            $existingCustomer,
            (string) $request->branch,
            Carbon::parse($appointmentDate, 'Asia/Qatar'),
            null,
            $staffId
        );
        if ($freebieRedeemError !== null) {
            return $this->conflictValidator()->toResponse($request, $freebieRedeemConflict ?? [
                'reason' => 'validation',
                'field' => 'redeem_freebies',
                'message' => $freebieRedeemError,
            ]);
        }

        $startTime = $isUnscheduled ? null : Carbon::parse($request->appointment_datetime);
        $serviceNames = $rawServiceNames;

        $rawStandaloneStaff = (array) $request->input('service_staff', []);
        $rawStandaloneSort = (array) $request->input('service_sort_order', []);
        $rawStandaloneParallel = (array) $request->input('service_is_parallel', []);
        $rawStandaloneServiceIds = (array) $request->input('service_id', []);

        $entryCatalog = !empty($serviceNames)
            ? Service::whereIn('name', $serviceNames)->get()->keyBy('name')
            : collect();
        $entryCatalogById = !empty(array_filter($rawStandaloneServiceIds))
            ? Service::whereIn('id', array_values(array_unique(array_filter(array_map('intval', $rawStandaloneServiceIds)))))->get()->keyBy('id')
            : collect();

        [$standalonePricings, $standalonePricingError] = $this->resolveStandaloneServicePricings(
            $serviceNames,
            $request,
            $entryCatalog,
            $entryCatalogById,
            $rawStandaloneServiceIds
        );
        if ($standalonePricingError !== null) {
            return $this->conflictValidator()->toResponse($request, [
                'reason' => 'validation',
                'field' => 'service_discount_value',
                'message' => $standalonePricingError,
            ], true);
        }

        $rawTimelineItems = [];
        foreach ($serviceNames as $idx => $name) {
            $explicitSvcId = isset($rawStandaloneServiceIds[$idx]) && $rawStandaloneServiceIds[$idx] !== ''
                ? (int) $rawStandaloneServiceIds[$idx]
                : null;
            $svcModel = ($explicitSvcId && $entryCatalogById->has($explicitSvcId))
                ? $entryCatalogById->get($explicitSvcId)
                : $entryCatalog->get($name);
            $rawAssigned = $rawStandaloneStaff[$idx] ?? null;
            $resolvedLineStaffId = ($rawAssigned !== null && $rawAssigned !== '')
                ? (int) $rawAssigned
                : $staffId;
            $rawTimelineItems[] = [
                'kind' => 'standalone',
                'standalone_idx' => $idx,
                'name' => $name,
                'service_id' => $svcModel?->id,
                'duration' => (int) ($svcModel?->duration ?? 30),
                'staff_id' => $resolvedLineStaffId,
                'sort_order' => ($rawStandaloneSort[$idx] ?? null) !== null && ($rawStandaloneSort[$idx] ?? '') !== ''
                    ? (int) $rawStandaloneSort[$idx]
                    : null,
                'is_parallel' => filter_var($rawStandaloneParallel[$idx] ?? false, FILTER_VALIDATE_BOOLEAN),
            ];
        }

        foreach ($freebieAnchorPlans as $faIdx => $faPlan) {
            $anchorSvc = $faPlan['anchor_service'];
            $anchorStaff = $faPlan['anchor_staff_id'] ?? $staffId;
            $rawTimelineItems[] = [
                'kind' => 'freebie_anchor',
                'plan_idx' => $faIdx,
                'name' => $anchorSvc->name,
                'service_id' => $anchorSvc->id,
                'duration' => (int) ($anchorSvc->duration ?: 60),
                'staff_id' => $anchorStaff ? (int) $anchorStaff : null,
                'sort_order' => $faPlan['anchor_sort_order'] ?? null,
                'is_parallel' => (bool) ($faPlan['anchor_is_parallel'] ?? false),
            ];

            foreach ($faPlan['slots'] as $slotRow) {
                if ($slotRow['mode'] === 'same_day' && $slotRow['service']) {
                    $slotSvc = $slotRow['service'];
                    $slotStaff = $slotRow['staff_id'] ?? $staffId;
                    $rawTimelineItems[] = [
                        'kind' => 'freebie_slot',
                        'plan_idx' => $faIdx,
                        'slot_number' => (int) $slotRow['slot_number'],
                        'name' => $slotSvc->name,
                        'service_id' => $slotSvc->id,
                        'duration' => (int) ($slotSvc->duration ?: 30),
                        'staff_id' => $slotStaff ? (int) $slotStaff : null,
                        'sort_order' => $slotRow['sort_order'] ?? null,
                        'is_parallel' => (bool) ($slotRow['is_parallel'] ?? false),
                    ];
                }
            }
        }

        foreach ($freebieRedemptionPlans as $frIdx => $frPlan) {
            $frStaff = $frPlan['staff_id'] ?? $staffId;
            $rawTimelineItems[] = [
                'kind' => 'freebie_redeem',
                'redeem_idx' => $frIdx,
                'name' => $frPlan['service']->name,
                'service_id' => $frPlan['service']->id,
                'duration' => (int) ($frPlan['service']->duration ?: 30),
                'staff_id' => $frStaff ? (int) $frStaff : null,
                'sort_order' => $frPlan['sort_order'] ?? null,
                'is_parallel' => (bool) ($frPlan['is_parallel'] ?? false),
            ];
        }

        foreach ($redemptionPlans as $rIdx => $plan) {
            $assigned = $plan['staff_id'] ?? $staffId;
            $rawTimelineItems[] = [
                'kind' => 'redemption',
                'redemption_idx' => $rIdx,
                'name' => $plan['service']->name,
                'service_id' => $plan['service']->id,
                'duration' => (int) ($plan['service']->duration ?: 30),
                'staff_id' => $assigned ? (int) $assigned : null,
                'sort_order' => $plan['sort_order'] ?? null,
                'is_parallel' => (bool) ($plan['is_parallel'] ?? false),
            ];
        }

        foreach ($packagePlans as $pIdx => $plan) {
            foreach ($plan['immediate_ids'] as $sid) {
                $svcObj = $plan['pool']->get($sid);
                $assigned = $plan['service_staff'][$sid] ?? $staffId;
                $rawTimelineItems[] = [
                    'kind' => 'combo',
                    'plan_idx' => $pIdx,
                    'service_id' => $sid,
                    'name' => $svcObj->name,
                    'duration' => (int) ($svcObj->duration ?: 30),
                    'staff_id' => $assigned ? (int) $assigned : null,
                    'sort_order' => $plan['service_sort_order'][$sid] ?? null,
                    'is_parallel' => (bool) ($plan['service_parallel'][$sid] ?? false),
                ];
            }
        }

        $timeline = BookingConflictValidator::computeSliceTimeline($startTime, $rawTimelineItems);
        $scheduleEntries = $timeline['slices'];

        if (!$staffId && !empty($scheduleEntries) && !empty($scheduleEntries[0]['staff_id'])) {
            $staffId = (int) $scheduleEntries[0]['staff_id'];
        }

        $validationSlices = [];
        if (empty($scheduleEntries)) {
            $holdDuration = !empty($packagePlans)
                ? max(array_map(fn ($p) => $p['combo']->effective_duration, $packagePlans))
                : ($isDecideInSalon ? 60 : 30);
            $validationSlices[] = [
                'staff_id' => $staffId,
                'start' => $startTime,
                'duration' => $holdDuration,
                'is_parallel' => false,
                'service_names' => [],
            ];
        } else {
            foreach ($scheduleEntries as $entry) {
                $validationSlices[] = [
                    'staff_id' => $entry['staff_id'],
                    'start' => $entry['start'],
                    'duration' => $entry['duration'],
                    'is_parallel' => (bool) ($entry['is_parallel'] ?? false),
                    'service_names' => [$entry['name']],
                ];
            }
        }

        $conflict = $this->conflictValidator()->validateBookingOperation(
            (string) $request->branch,
            Carbon::parse($appointmentDate),
            $validationSlices,
            'book',
            $isUnscheduled,
            null,
            null
        );

        if ($conflict !== null && !$this->shouldBypassSoftConflict($request, $conflict)) {
            return $this->conflictValidator()->toResponse($request, $conflict);
        }

        $customer = $this->findOrCreateCustomer($phone, $request->customer_name);

        // Empty selection means the client hasn't chosen services yet - the
        // front desk saves the slot now and staff pick the real services
        // (via "Add service" on the appointment) once the client arrives.
        $allServiceNames = array_column($scheduleEntries, 'name');
        $services = !empty($allServiceNames)
            ? implode(', ', $allServiceNames)
            : (!empty($packagePlans) ? 'Choose in Salon' : 'Decide in Salon');

        $resolvedComboNames = collect($packagePlans)->map(fn ($p) => $p['combo']->name)
            ->merge(collect($redemptionPlans)->map(fn ($p) => $p['client_package']->combo_name))
            ->map(fn ($n) => trim((string) $n))
            ->filter()
            ->unique()
            ->values();
        $resolvedComboId = !empty($packagePlans)
            ? $packagePlans[0]['combo']->id
            : (!empty($redemptionPlans) ? $redemptionPlans[0]['client_package']->combo_id : null);
        $resolvedComboName = $resolvedComboNames->isNotEmpty() ? $resolvedComboNames->implode(', ') : null;

        $lifetimeRevenue = $this->calculateVerifiedLifetimeRevenue($customer?->id, $phone);

        $standaloneScheduleByIdx = [];
        $redemptionScheduleByIdx = [];
        $comboScheduleByPlanAndSvc = [];
        $freebieAnchorScheduleByPlan = [];
        $freebieSlotScheduleByPlanAndSlot = [];
        $freebieRedeemScheduleByIdx = [];
        foreach ($scheduleEntries as $slice) {
            if ($slice['kind'] === 'standalone') {
                $standaloneScheduleByIdx[$slice['standalone_idx']] = $slice;
            } elseif ($slice['kind'] === 'redemption') {
                $redemptionScheduleByIdx[$slice['redemption_idx']] = $slice;
            } elseif ($slice['kind'] === 'combo') {
                $comboScheduleByPlanAndSvc[$slice['plan_idx']][$slice['service_id']] = $slice;
            } elseif ($slice['kind'] === 'freebie_anchor') {
                $freebieAnchorScheduleByPlan[$slice['plan_idx']] = $slice;
            } elseif ($slice['kind'] === 'freebie_slot') {
                $freebieSlotScheduleByPlanAndSlot[$slice['plan_idx']][$slice['slot_number']] = $slice;
            } elseif ($slice['kind'] === 'freebie_redeem') {
                $freebieRedeemScheduleByIdx[$slice['redeem_idx']] = $slice;
            }
        }

        $isPureFreebieRedemptionBooking = !empty($freebieRedemptionPlans)
            && empty($serviceNames)
            && empty($packagePlans)
            && empty($redemptionPlans)
            && empty($freebieAnchorPlans);

        $appointment = DB::transaction(function () use (
            $request,
            $services,
            $resolvedComboId,
            $resolvedComboName,
            $phone,
            $customer,
            $lifetimeRevenue,
            $staffId,
            $startTime,
            $appointmentDate,
            $isUnscheduled,
            $serviceNames,
            $packagePlans,
            $redemptionPlans,
            $freebieAnchorPlans,
            $freebieRedemptionPlans,
            $isPureFreebieRedemptionBooking,
            $isDecideInSalon,
            $standaloneScheduleByIdx,
            $standalonePricings,
            $redemptionScheduleByIdx,
            $comboScheduleByPlanAndSvc,
            $freebieAnchorScheduleByPlan,
            $freebieSlotScheduleByPlanAndSlot,
            $freebieRedeemScheduleByIdx,
            $bookingAgentSelection
        ) {
            $baseAttributes = $request->except([
                'booking_agent_id',
                'booking_agent',
                'booking_agent_type',
                'service_discount_type',
                'service_discount_value',
                'freebie_package_id',
                'freebie_discount_type',
                'freebie_discount_value',
                'freebie_price',
                'freebie_discount_reason',
                'freebie_slots',
                'freebie_packages',
                'redeem_freebies',
                'freebie_credit_id',
                'freebie_service_id',
                'freebie_staff_id',
                'redeem_freebie_tokens',
                'redeem_freebie_staff',
                'redeem_freebie_sort_order',
                'redeem_freebie_parallel',
                'anchor_staff_id',
            ]);

            $appointment = Appointment::create(array_merge(
                $baseAttributes,
                [
                    'appointment_datetime' => $startTime ? $startTime : Carbon::parse($appointmentDate)->startOfDay(),
                    'booking_date' => $appointmentDate,
                    'start_time' => $startTime ? $startTime->format('H:i:s') : null,
                    'staff_id' => $staffId ? (int) $staffId : null,
                    'booking_agent_id' => $bookingAgentSelection['booking_agent_id'] ?? null,
                    'booking_agent_type' => $bookingAgentSelection['booking_agent_type'] ?? null,
                    'lifetime_revenue' => $lifetimeRevenue,
                    'service_name' => $services,
                    'combo_id' => $resolvedComboId,
                    'combo_name' => $resolvedComboName,
                    'decide_in_salon' => $isDecideInSalon,
                    'hold_duration' => $isDecideInSalon ? 60 : null,
                    'price' => ($isDecideInSalon || $isPureFreebieRedemptionBooking) ? 0 : ($request->price ?? 0),
                    'original_price' => ($isDecideInSalon || $isPureFreebieRedemptionBooking) ? 0 : ($request->price ?? 0),
                    'discount_amount' => 0,
                    'customer_name' => $request->customer_name,
                    'phone' => $phone,
                    'customer_id' => $customer?->id,
                    'created_by' => auth()->id(),
                ]
            ));

            $this->createServiceLineItems(
                $appointment,
                $serviceNames,
                $staffId ? (int) $staffId : null,
                $startTime,
                $request->service_price ?? [],
                $request->service_discount_reason ?? [],
                $standaloneScheduleByIdx,
                $standalonePricings
            );

            if (!empty($freebieAnchorPlans) && $customer) {
                $this->freebieService()->persistAnchorPurchasePlans(
                    $appointment,
                    $customer,
                    $freebieAnchorPlans,
                    $freebieAnchorScheduleByPlan,
                    $freebieSlotScheduleByPlanAndSlot,
                    $appointmentDate
                );
            }

            if (!empty($freebieRedemptionPlans)) {
                $this->freebieService()->persistFreebieRedemptionPlans(
                    $appointment,
                    $freebieRedemptionPlans,
                    $freebieRedeemScheduleByIdx,
                    $isPureFreebieRedemptionBooking
                );
            }

            if (!empty($redemptionPlans) || !empty($packagePlans)) {
                $lastLine = $appointment->appointmentServices()->where('is_pending', false)->whereNotNull('start_time')->orderByDesc('start_time')->first();
                $cursor = $startTime ? ($lastLine ? $lastLine->end_time : $startTime) : null;

                foreach ($redemptionPlans as $rIdx => $plan) {
                    $service = $plan['service'];
                    $package = $plan['client_package'];
                    $sliceMeta = $redemptionScheduleByIdx[$rIdx] ?? null;
                    $assignedStaffId = $sliceMeta['staff_id'] ?? $plan['staff_id'] ?? ($staffId ? (int) $staffId : null);
                    $sliceCursor = $sliceMeta ? $sliceMeta['start'] : $cursor;

                    $appointmentService = $this->addRedeemedServiceLine(
                        $appointment,
                        $service,
                        $package->combo_name,
                        $sliceCursor,
                        $assignedStaffId,
                        $package->combo_id,
                        $package->id,
                        $sliceMeta['sort_order'] ?? 0,
                        (bool) ($sliceMeta['is_parallel'] ?? false)
                    );

                    if (!$sliceMeta) {
                        $cursor = $sliceCursor;
                    }

                    $existingPendingRow = ClientPackageService::where('client_package_id', $package->id)
                        ->where('service_id', $service->id)
                        ->where('status', 'pending')
                        ->first();

                    if ($existingPendingRow) {
                        $existingPendingRow->update([
                            'service_name' => $service->name,
                            'status' => 'redeemed',
                            'redeemed_at' => now(),
                            'appointment_service_id' => $appointmentService->id,
                        ]);
                    } else {
                        ClientPackageService::create([
                            'client_package_id' => $package->id,
                            'service_id' => $service->id,
                            'service_name' => $service->name,
                            'status' => 'redeemed',
                            'redeemed_at' => now(),
                            'appointment_service_id' => $appointmentService->id,
                        ]);
                    }
                    $package->refreshStatus();
                }

                if (!empty($packagePlans) && $customer) {
                    $this->createPackagePurchases($appointment, $customer, $packagePlans, $cursor, $comboScheduleByPlanAndSvc);
                }
            }

            $createdLines = $appointment->appointmentServices()->get();
            $activeLines = $createdLines->where('is_pending', false)->values();
            if (
                $activeLines->isNotEmpty()
                && empty($packagePlans)
                && empty($redemptionPlans)
                && empty($freebieAnchorPlans)
                && empty($freebieRedemptionPlans)
            ) {
                $linesSum = (float) $activeLines->sum(fn ($s) => $s->final_price);
                $firstLine = $activeLines->first();
                if (
                    $linesSum == 0.0
                    && $activeLines->count() === 1
                    && (float) $firstLine->discount_amount == 0.0
                    && (float) ($firstLine->original_price ?? 0) == 0.0
                    && $request->filled('price')
                    && (float) $request->price > 0
                ) {
                    $firstLine->update([
                        'price' => (float) $request->price,
                        'original_price' => (float) $request->price,
                    ]);
                }
            }

            if ($createdLines->isNotEmpty() || !empty($packagePlans) || !empty($redemptionPlans) || !empty($freebieAnchorPlans) || !empty($freebieRedemptionPlans)) {
                $appointment->syncFromServices();
            } elseif ($isDecideInSalon) {
                $appointment->update([
                    'price' => 0,
                    'decide_in_salon' => true,
                    'hold_duration' => 60,
                    'service_name' => 'Decide in Salon',
                ]);
            }

            if ($customer && !in_array(strtolower((string) ($appointment->status ?? 'pending')), ['cancelled', 'no_show'], true)) {
                $this->autoCloseOpenLeadsForBooking($appointment, $customer, $phone);
            }

            $this->conflictValidator()->syncAppointmentOvertime($appointment);
            $this->syncAdLeadAttributionForAppointment($appointment);

            return $appointment;
        });

        if ($request->expectsJson() || $request->ajax()) {
            $appointment->refresh();

            return response()->json([
                'success' => true,
                'message' => $isUnscheduled ? 'Unscheduled booking added to queue.' : 'Appointment booked successfully.',
                'redirect' => $request->input('then') === 'checkout'
                    ? route('appointments.revenue.payment', $appointment->id)
                    : null,
                'appointment' => [
                    'id' => $appointment->id,
                    'customer_name' => $appointment->customer_name,
                    'service_name' => $appointment->service_name,
                    'combo_id' => $appointment->combo_id,
                    'combo_name' => $appointment->display_combo_name,
                    'is_custom_combo' => (bool) $appointment->is_custom_combo,
                    'original_combo_price' => $appointment->original_combo_price !== null ? (float) $appointment->original_combo_price : null,
                    'combo_override_reason' => $appointment->combo_override_reason,
                    'freebie_package_id' => $appointment->freebie_package_id,
                    'is_freebie_redemption' => (bool) $appointment->is_freebie_redemption,
                    'is_combo_tbd' => $appointment->is_combo_tbd,
                    'decide_in_salon' => (bool) $appointment->decide_in_salon,
                    'hold_duration' => $appointment->effective_hold_duration,
                    'price' => (float) $appointment->price,
                    'original_price' => (float) ($appointment->original_price ?? $appointment->price),
                    'discount_amount' => (float) ($appointment->discount_amount ?? 0),
                    'branch' => $appointment->branch,
                    'branch_label' => $appointment->branch_label,
                    'staff_id' => $appointment->staff_id,
                    'status' => $appointment->status,
                    'is_overtime' => (bool) $appointment->is_overtime,
                    'overtime_minutes' => (int) ($appointment->overtime_minutes ?? 0),
                ],
            ], 201);
        }

        if ($request->input('then') === 'checkout') {
            return redirect()->route('appointments.revenue.payment', $appointment->id);
        }

        return redirect()->back()->with('success', $isUnscheduled ? 'Unscheduled booking added to queue.' : 'Appointment booked successfully.');
    }

    /**
     * Compute verified paid client Lifetime Revenue (LTV) strictly from net paid Sale records,
     * excluding cancelled, no-show, or unpaid appointments and preventing edit double-counting.
     */
    private function calculateVerifiedLifetimeRevenue(?int $customerId, ?string $phone): float
    {
        [, $exactVariants, $strippedDigits] = AdLeadEntry::buildPhoneLookupSets([$phone]);

        if (!$customerId && empty($exactVariants) && empty($strippedDigits)) {
            return 0.0;
        }

        $matchedCustomerIds = collect($customerId ? [$customerId] : []);
        if (!empty($exactVariants) || !empty($strippedDigits)) {
            $matchedCustomerIds = $matchedCustomerIds->merge(
                Customer::query()
                    ->where(function ($q) use ($exactVariants, $strippedDigits) {
                        AdLeadEntry::applyPhoneCohortClause($q, $exactVariants, $strippedDigits, 'and', 'phone');
                    })
                    ->pluck('id')
            )->unique()->values();
        }

        $sales = Sale::query()
            ->where(function ($q) use ($matchedCustomerIds, $exactVariants, $strippedDigits) {
                if ($matchedCustomerIds->isNotEmpty()) {
                    $q->whereIn('customer_id', $matchedCustomerIds);
                }
                if (!empty($exactVariants) || !empty($strippedDigits)) {
                    $q->orWhereHas('appointment', function ($aq) use ($exactVariants, $strippedDigits) {
                        $aq->whereNotIn('status', ['cancelled', 'no_show'])
                            ->where(function ($pq) use ($exactVariants, $strippedDigits) {
                                AdLeadEntry::applyPhoneCohortClause($pq, $exactVariants, $strippedDigits, 'and', 'phone');
                            });
                    });
                }
            })
            ->where(function ($q) {
                $q->whereNull('appointment_id')
                    ->orWhereHas('appointment', fn ($aq) => $aq->whereNotIn('status', ['cancelled', 'no_show']));
            })
            ->get(['id', 'services_total', 'products_total', 'packages_total', 'discount_amount']);

        return round((float) $sales->unique('id')->sum(fn (Sale $sale) => AdLeadEntry::netSaleAmount($sale)), 2);
    }

    /**
     * Find a customer by phone, creating one if needed. Refreshes the stored
     * name so the directory reflects the latest booking's spelling. Returns
     * null when phone normalizes to empty (walk-in without a phone number).
     */
    private function findOrCreateCustomer(?string $phone, ?string $name): ?Customer
    {
        $customer = AdLeadEntry::resolveOrCreateCanonicalCustomer($phone, $name);
        if (!$customer) {
            return null;
        }

        $cleanName = trim((string) $name);
        if ($cleanName !== '' && $customer->name !== $cleanName) {
            $customer->name = $cleanName;
            $customer->save();
        }

        return $customer;
    }

    /**
     * Automatically close any open leads for a client once they book a
     * valid salon appointment, linking customer_id and appointment_id and
     * appending an audit note to customer_remarks. Enforces 1 open lead per
     * phone by merging any duplicate open rows into the latest lead.
     */
    private function autoCloseOpenLeadsForBooking(Appointment $appointment, Customer $customer, string $phone): void
    {
        [, $exactVariants, $strippedDigits] = AdLeadEntry::buildPhoneLookupSets([$phone, $customer->phone]);
        $resolvedCustomerId = $appointment->customer_id ?: $customer->id;

        if (!$resolvedCustomerId && empty($exactVariants) && empty($strippedDigits)) {
            return;
        }

        $openLeads = Lead::where(function ($q) use ($resolvedCustomerId, $exactVariants, $strippedDigits) {
            if ($resolvedCustomerId) {
                $q->where('customer_id', $resolvedCustomerId);
            }
            if (!empty($exactVariants) || !empty($strippedDigits)) {
                AdLeadEntry::applyPhoneCohortClause($q, $exactVariants, $strippedDigits, $resolvedCustomerId ? 'or' : 'and', 'phone');
            }
        })
            ->open()
            ->orderByDesc('id')
            ->get();

        if ($openLeads->isEmpty()) {
            return;
        }

        /** @var Lead $primaryLead */
        $primaryLead = $openLeads->first();
        $mergedServices = is_array($primaryLead->service_interest) ? $primaryLead->service_interest : [];
        $mergedCategories = $primaryLead->categories_list;
        $remarksParts = [];
        $resolvedAgentId = $primaryLead->assigned_agent_id ?: $appointment->booking_agent_id;

        foreach ($openLeads as $row) {
            if (is_array($row->service_interest)) {
                $mergedServices = array_merge($mergedServices, $row->service_interest);
            }
            $mergedCategories = array_merge($mergedCategories, $row->categories_list);
            $r = trim((string) $row->customer_remarks);
            if ($r !== '' && !in_array($r, $remarksParts, true)) {
                $remarksParts[] = $r;
            }
            if (!$resolvedAgentId && $row->assigned_agent_id) {
                $resolvedAgentId = $row->assigned_agent_id;
            }
        }

        // Defensively merge and remove any older duplicate open rows so 1 booking = 1 conversion
        foreach ($openLeads->slice(1) as $duplicateLead) {
            if (! $primaryLead->ad_lead_id && $duplicateLead->ad_lead_id) {
                $primaryLead->ad_lead_id = $duplicateLead->ad_lead_id;
            }
            AdLeadEntry::where('lead_id', $duplicateLead->id)->update(['lead_id' => $primaryLead->id]);
            $duplicateLead->delete();
        }

        $mergedServices = array_values(array_unique(array_filter(array_map('trim', $mergedServices))));
        $normalizedCategories = Lead::normalizeCategories($mergedCategories);
        $primaryCategory = Lead::resolvePrimaryCategory($normalizedCategories) ?: $primaryLead->category;
        $existingRemarks = implode(' | ', $remarksParts);
        $autoCloseNote = '[Auto-closed: Booked on ' . now()->format('d M Y') . ']';
        $newRemarks = $existingRemarks !== ''
            ? (str_contains($existingRemarks, $autoCloseNote) ? $existingRemarks : $existingRemarks . ' ' . $autoCloseNote)
            : $autoCloseNote;

        $primaryLead->update([
            'needful_done' => 'booked',
            'category' => $primaryCategory,
            'categories' => !empty($normalizedCategories) ? $normalizedCategories : $primaryLead->categories,
            'customer_id' => $resolvedCustomerId ?: $primaryLead->customer_id,
            'appointment_id' => $appointment->id,
            'assigned_agent_id' => $resolvedAgentId,
            'next_followup_date' => null,
            'service_interest' => !empty($mergedServices) ? $mergedServices : $primaryLead->service_interest,
            'customer_remarks' => $newRemarks,
        ]);
    }

    public function update(Request $request, Appointment $appointment)
    {
        if ($request->boolean('full_replace')) {
            return $this->fullUpdate($request, $appointment);
        }

        $this->normalizeRequestBranch($request);

        $alreadyPaid = $appointment->sale()->exists();
        $requestedTopStatus = $request->input('status') ?: $appointment->status;

        if ($alreadyPaid) {
            if (!in_array($requestedTopStatus, ['cancelled', 'no_show'], true)) {
                return $this->rejectPaidBookingMutation($request);
            }

            $forbidden = $this->guardFinancePermissionForPaidReversal($request, $appointment);
            if ($forbidden !== null) {
                return $forbidden;
            }

            $downstreamConflict = $this->downstreamPackageRedemptionConflict($appointment);
            if ($downstreamConflict !== null) {
                return $this->conflictValidator()->toResponse($request, [
                    'reason' => 'validation',
                    'field' => 'status',
                    'message' => $downstreamConflict,
                ]);
            }

            $oldApptDate = Carbon::parse($appointment->appointment_datetime ?: $appointment->booking_date ?: now());
            DB::transaction(function () use ($appointment, $requestedTopStatus) {
                $this->reverseAppointmentSale($appointment, true);
                $appointment->update(['status' => $requestedTopStatus]);
            });
            $appointment->refresh();
            $this->syncLeadCategoryFromAppointment($appointment, $requestedTopStatus === 'cancelled' ? 'cancel' : 'no_show');
            $this->syncAdLeadAttributionForAppointment($appointment, $oldApptDate);

            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'success' => true,
                    'message' => 'Paid booking cancelled and sale reversed.',
                ]);
            }

            return redirect()->back()->with('success', 'Paid booking cancelled and sale reversed.');
        }

        if ($request->filled('phone') && is_string($request->input('phone'))) {
            $sanitizedPhone = preg_replace('/[\s\-\(\)]+/', '', trim($request->input('phone')));
            if (str_starts_with($sanitizedPhone, '00')) {
                $sanitizedPhone = '+' . substr($sanitizedPhone, 2);
            }
            $request->merge(['phone' => $sanitizedPhone]);
        }

        $hasComboContext = ClientPackage::where('appointment_id', $appointment->id)->exists()
            || !empty($appointment->combo_name)
            || $appointment->appointmentServices()->whereNotNull('combo_name')->exists()
            || $request->filled('combo_packages');
        $hasFreebieContext = $appointment->freebie_package_id !== null
            || (bool) $appointment->is_freebie_redemption
            || $appointment->appointmentServices()->where(function ($q) {
                $q->whereNotNull('freebie_package_id')->orWhere('is_freebie_redemption', true);
            })->exists();

        $updateActor = $request->user();
        $isAdminUpdater = (bool) ($updateActor && $updateActor->isAdmin());
        $hasLockedUpdateAgent = $appointment->booking_agent_id !== null
            || $appointment->booking_agent_type === Appointment::BOOKING_AGENT_TYPE_AGENT;
        $preserveLockedUpdateAgent = $hasLockedUpdateAgent && ! $isAdminUpdater;

        $hasSubmittedBookingAgent = $request->exists('booking_agent_id')
            || $request->exists('booking_agent')
            || $request->exists('booking_agent_type');
        $mustValidateBookingAgent = $hasSubmittedBookingAgent && ! $preserveLockedUpdateAgent;

        if ($mustValidateBookingAgent) {
            $rawUpdateBookingAgent = $request->input('booking_agent_id');
            if (($rawUpdateBookingAgent === null || $rawUpdateBookingAgent === '') && $request->filled('booking_agent')) {
                $rawUpdateBookingAgent = $request->input('booking_agent');
            }
            if (($rawUpdateBookingAgent === null || $rawUpdateBookingAgent === '') && $request->input('booking_agent_type') === Appointment::BOOKING_AGENT_SALON_STAFF) {
                $rawUpdateBookingAgent = Appointment::BOOKING_AGENT_SALON_STAFF;
            }
            $request->merge(['booking_agent_id' => $rawUpdateBookingAgent ?? '']);
        }

        $updateRules = [
            'customer_name' => 'nullable|string|max:255',
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^\+?[1-9]\d{6,14}$/'],
            'appointment_datetime' => 'required|date',
            'service_name' => 'nullable|array',
            'service_name.*' => 'string|max:255',
            'service_line_id' => 'nullable|array',
            'service_line_id.*' => 'nullable|integer',
            'decide_in_salon' => 'nullable|boolean',
            'combo_packages' => 'nullable|array',
            'combo_packages.*.client_package_id' => 'required_with:combo_packages|integer|exists:client_packages,id',
            'combo_packages.*.today_service_ids' => 'nullable|array',
            'combo_packages.*.today_service_ids.*' => 'integer|exists:services,id',
            'combo_packages.*.pending_service_ids' => 'nullable|array',
            'combo_packages.*.pending_service_ids.*' => 'integer|exists:services,id',
            'combo_packages.*.service_staff' => 'nullable|array',
            'combo_packages.*.service_sort_order' => 'nullable|array',
            'combo_packages.*.service_parallel' => 'nullable|array',
            'redeem_service_ids' => 'nullable|array',
            'redeem_service_ids.*' => 'string',
            'redeem_service_staff' => 'nullable|array',
            'branch' => 'required|in:old_airport,wakrah',
            'price' => 'nullable|numeric',
            'staff_id' => 'nullable|exists:staff,id',
            'service_staff' => 'nullable|array',
            'service_staff.*' => 'nullable|exists:staff,id',
            'service_line_staff' => 'nullable|array',
            'service_line_staff.*' => 'nullable|exists:staff,id',
            'force_assign' => 'nullable|boolean',
            'status' => 'nullable|in:pending,arrived,in_progress,completed,no_show,cancelled',
        ];

        if ($mustValidateBookingAgent) {
            $updateRules['booking_agent_id'] = [
                'required',
                function (string $attribute, mixed $value, \Closure $fail) use ($request): void {
                    if (Appointment::resolveBookingAgentSelection($value, $request->input('booking_agent_type')) === null) {
                        $fail(Appointment::BOOKING_AGENT_VALIDATION_ERROR);
                    }
                },
            ];
        }

        $request->validate($updateRules, [
            'phone.regex' => 'Enter a valid phone number with country code, e.g. +974XXXXXXXX.',
            'booking_agent_id.required' => Appointment::BOOKING_AGENT_VALIDATION_ERROR,
        ]);

        $rawServiceNamesInput = array_values(array_filter(
            array_map('trim', (array) $request->input('service_name', [])),
            fn ($n) => $n !== '' && !in_array(strtolower($n), ['choose in salon', 'decide in salon', 'services tbd in salon'], true)
        ));
        $requestedRedeemTokens = array_values(array_filter((array) $request->input('redeem_service_ids', [])));
        $hasRedeemRequest = !empty($requestedRedeemTokens);
        $hasExistingRedemptionLines = $appointment->appointmentServices()->where('is_pending', false)->get()->contains(fn ($l) => $l->isPackageRedemptionLine());
        $hasRealServices = !empty($rawServiceNamesInput) || $hasRedeemRequest || $hasExistingRedemptionLines;
        $isDecideInSalon = ($hasRealServices || $hasComboContext || $hasFreebieContext)
            ? false
            : ($request->exists('decide_in_salon') ? $request->boolean('decide_in_salon') : (bool) $appointment->decide_in_salon);

        if (!$hasRealServices && !$hasComboContext && !$hasFreebieContext && !$isDecideInSalon && !in_array($request->status, ['cancelled', 'no_show'], true)) {
            return $this->conflictValidator()->toResponse($request, [
                'reason' => 'validation',
                'field' => 'service_name',
                'message' => 'At least one service, combo package, or Decide in Salon must be selected.',
            ]);
        }

        $services = !empty($rawServiceNamesInput)
            ? implode(', ', $rawServiceNamesInput)
            : ($hasFreebieContext ? ($appointment->service_name ?: 'Service + Freebies') : ($hasComboContext ? 'Choose in Salon' : 'Decide in Salon'));
        $phone = $request->phone ? Customer::normalizePhone($request->phone) : '';

        $staffId = $request->exists('staff_id')
            ? ($request->filled('staff_id') ? (int) $request->input('staff_id') : null)
            : ($appointment->staff_id ? (int) $appointment->staff_id : null);
        $startTime = Carbon::parse($request->appointment_datetime);
        $isUnscheduled = $request->boolean('unscheduled');

        $oldStaffId = $appointment->staff_id;
        $oldStatus = $appointment->status;
        $oldApptDate = Carbon::parse($appointment->appointment_datetime ?: $appointment->booking_date ?: now());
        $previousCustomerId = $appointment->customer_id ? (int) $appointment->customer_id : null;
        $previousPhone = $appointment->phone;
        $hasSale = $appointment->sale()->exists();
        $requestedStatus = $request->status ?: $appointment->status;
        $redirectToCheckout = ($requestedStatus === 'completed' && !$hasSale);

        if ($redirectToCheckout && $isDecideInSalon) {
            return $this->conflictValidator()->toResponse($request, [
                'reason' => 'decide_in_salon',
                'field' => 'services',
                'message' => 'Please add the service(s) or combo performed before completing checkout.',
            ]);
        }

        // Do not allow flipping an unpaid appointment to 'completed' without checkout.
        $effectiveStatus = $redirectToCheckout
            ? (in_array($oldStatus, ['cancelled', 'no_show', 'completed'], true) ? 'in_progress' : ($oldStatus ?: 'pending'))
            : $requestedStatus;

        $submittedNames = $rawServiceNamesInput;
        $hasPerServiceStaffInput = $request->exists('service_line_staff')
            || $request->exists('service_staff')
            || $request->exists('combo_package_staff');
        $rawServiceLineStaff = is_array($request->input('service_line_staff')) ? $request->input('service_line_staff') : [];
        $rawServiceStaff = is_array($request->input('service_staff')) ? $request->input('service_staff') : [];
        $rawComboPackageStaff = is_array($request->input('combo_package_staff')) ? $request->input('combo_package_staff') : [];
        $serviceStaffByLowerName = [];
        foreach ($rawServiceStaff as $sKey => $sVal) {
            if (!is_int($sKey) && !ctype_digit((string) $sKey)) {
                $serviceStaffByLowerName[mb_strtolower(trim((string) $sKey))] = ($sVal !== null && $sVal !== '') ? (int) $sVal : null;
            }
        }

        $resolveLineStaff = static function (?AppointmentService $line, string $svcName, int $idx, ?int $defaultStaffId) use ($rawServiceLineStaff, $rawServiceStaff, $serviceStaffByLowerName, $oldStaffId): ?int {
            if ($line && array_key_exists($line->id, $rawServiceLineStaff)) {
                $val = $rawServiceLineStaff[$line->id];

                return ($val !== null && $val !== '') ? (int) $val : null;
            }
            if ($line && array_key_exists((string) $line->id, $rawServiceLineStaff)) {
                $val = $rawServiceLineStaff[(string) $line->id];

                return ($val !== null && $val !== '') ? (int) $val : null;
            }
            if (array_key_exists($idx, $rawServiceStaff)) {
                $val = $rawServiceStaff[$idx];

                return ($val !== null && $val !== '') ? (int) $val : null;
            }
            if (array_key_exists((string) $idx, $rawServiceStaff)) {
                $val = $rawServiceStaff[(string) $idx];

                return ($val !== null && $val !== '') ? (int) $val : null;
            }
            $lowerName = mb_strtolower(trim($svcName));
            if (array_key_exists($lowerName, $serviceStaffByLowerName)) {
                return $serviceStaffByLowerName[$lowerName];
            }

            if ($line && $line->staff_id !== null && ($oldStaffId === null || (int) $line->staff_id !== (int) $oldStaffId)) {
                return (int) $line->staff_id;
            }

            return $defaultStaffId;
        };

        $effectiveParentStaffId = $staffId;
        if ($hasPerServiceStaffInput) {
            $firstExplicitStaff = collect(array_merge(
                array_values($rawServiceLineStaff),
                array_values($rawServiceStaff),
                array_values($rawComboPackageStaff)
            ))
                ->first(fn ($v) => $v !== null && $v !== '');
            if ($firstExplicitStaff !== null) {
                $effectiveParentStaffId = (int) $firstExplicitStaff;
            } elseif (!$request->filled('staff_id')) {
                $effectiveParentStaffId = null;
            }
        }

        if (in_array($effectiveStatus, ['cancelled', 'no_show'], true)) {
            $downstreamConflict = $this->downstreamPackageRedemptionConflict($appointment);
            if ($downstreamConflict !== null) {
                return $this->conflictValidator()->toResponse($request, [
                    'reason' => 'validation',
                    'field' => 'status',
                    'message' => $downstreamConflict,
                ]);
            }
        }

        $validatedComboSyncPlans = [];
        $validationMode = ($appointment->start_time === null || !$startTime->equalTo($appointment->appointment_date))
            ? 'reschedule'
            : 'book';

        if (!in_array($effectiveStatus, ['cancelled', 'no_show'], true)) {
            $validationSlices = [];
            $sliceCursor = $isUnscheduled ? null : $startTime->copy();

            $existingActiveAll = $appointment->appointmentServices()
                ->where('is_pending', false)
                ->orderBy('sort_order')
                ->orderBy('start_time')
                ->orderBy('id')
                ->get();

            $existingSortedLower = $existingActiveAll->pluck('name')->map(fn ($n) => mb_strtolower(trim((string) $n)))->sort()->values()->all();
            $submittedSortedLower = collect($rawServiceNamesInput)->map(fn ($n) => mb_strtolower(trim((string) $n)))->sort()->values()->all();
            $sameLineSetAsExisting = $existingActiveAll->isNotEmpty()
                && !empty($rawServiceNamesInput)
                && $existingSortedLower === $submittedSortedLower
                && !$request->filled('combo_packages');

            if ($sameLineSetAsExisting) {
                $recomputedVal = BookingConflictValidator::computeSliceTimeline(
                    $sliceCursor,
                    $existingActiveAll->values()->map(fn ($line, $idx) => [
                        'line' => $line,
                        'name' => $line->name,
                        'duration' => (int) ($line->duration ?: $this->totalServiceDuration([$line->name])),
                        'staff_id' => $resolveLineStaff($line, (string) $line->name, $idx, $staffId),
                        'sort_order' => (int) ($line->sort_order ?? $idx),
                        'is_parallel' => (bool) $line->is_parallel,
                    ])->all()
                );

                foreach ($recomputedVal['slices'] as $cSlice) {
                    $validationSlices[] = [
                        'staff_id' => $cSlice['staff_id'],
                        'start' => $cSlice['start'],
                        'duration' => $cSlice['duration'],
                        'is_parallel' => (bool) $cSlice['is_parallel'],
                        'service_names' => [$cSlice['name']],
                    ];
                }
                if ($sliceCursor && $recomputedVal['max_end']) {
                    $sliceCursor = $recomputedVal['max_end']->copy();
                }
            } elseif (!empty($rawServiceNamesInput)) {
                $standaloneCatalog = Service::whereIn('name', $rawServiceNamesInput)->orderBy('id')->get()->unique(fn ($s) => mb_strtolower(trim((string) $s->name)))->keyBy(fn ($s) => mb_strtolower(trim((string) $s->name)));
                $existingStandaloneLines = $appointment->appointmentServices()
                    ->where('is_pending', false)
                    ->whereNull('client_package_id')
                    ->whereNull('combo_id')
                    ->whereNull('combo_name')
                    ->orderBy('sort_order')
                    ->orderBy('start_time')
                    ->orderBy('id')
                    ->get()
                    ->keyBy('id');

                foreach (array_values($rawServiceNamesInput) as $idx => $svcName) {
                    $matched = $existingStandaloneLines->first(fn ($l) => strcasecmp(trim((string) $l->name), $svcName) === 0);
                    $catRow = $standaloneCatalog->get(mb_strtolower(trim($svcName)));
                    if ($matched) {
                        $existingStandaloneLines->forget($matched->id);
                        $lineStaffId = $resolveLineStaff($matched, $svcName, $idx, $staffId);
                        $lineDuration = (int) ($matched->duration ?: (optional($catRow)->duration ?? 30));
                    } else {
                        $lineStaffId = $resolveLineStaff(null, $svcName, $idx, $staffId);
                        $lineDuration = (int) (optional($catRow)->duration ?? 30);
                    }

                    $validationSlices[] = [
                        'staff_id' => $lineStaffId,
                        'start' => $sliceCursor ? $sliceCursor->copy() : null,
                        'duration' => $lineDuration,
                        'service_names' => [$svcName],
                    ];

                    if ($sliceCursor) {
                        $sliceCursor->addMinutes($lineDuration);
                    }
                }
            }

            if ($request->filled('combo_packages')) {
                foreach ((array) $request->input('combo_packages', []) as $comboPkgPayload) {
                    $pkgModel = ClientPackage::with(['combo.services', 'services'])->find((int) ($comboPkgPayload['client_package_id'] ?? 0));
                    if (!$pkgModel) {
                        continue;
                    }
                    [$syncPlan, $syncConflict] = $this->validateComboPackageSelection(
                        $appointment,
                        $pkgModel,
                        (array) ($comboPkgPayload['today_service_ids'] ?? []),
                        (array) ($comboPkgPayload['pending_service_ids'] ?? []),
                        (array) ($comboPkgPayload['service_staff'] ?? []),
                        $staffId,
                        $request->branch,
                        $sliceCursor,
                        $validationMode,
                        $isUnscheduled,
                        (array) ($comboPkgPayload['service_sort_order'] ?? []),
                        (array) ($comboPkgPayload['service_parallel'] ?? [])
                    );
                    if ($syncConflict !== null && !$this->shouldBypassSoftConflict($request, $syncConflict)) {
                        return $this->conflictValidator()->toResponse($request, $syncConflict);
                    }
                    $validatedComboSyncPlans[] = $syncPlan;

                    foreach ($syncPlan['computed_slices'] ?? [] as $cSlice) {
                        $validationSlices[] = [
                            'staff_id' => $cSlice['staff_id'] ?? $staffId,
                            'start' => $cSlice['start'],
                            'duration' => $cSlice['duration'],
                            'is_parallel' => (bool) ($cSlice['is_parallel'] ?? false),
                            'service_names' => [$cSlice['name']],
                        ];
                    }
                    if ($sliceCursor && !empty($syncPlan['max_end'])) {
                        $sliceCursor = $syncPlan['max_end']->copy();
                    } elseif (empty($syncPlan['today_ids']) && empty($syncPlan['pending_ids'])) {
                        $pkgHoldStaffId = null;
                        if (array_key_exists($pkgModel->id, $rawComboPackageStaff)) {
                            $v = $rawComboPackageStaff[$pkgModel->id];
                            $pkgHoldStaffId = ($v !== null && $v !== '') ? (int) $v : null;
                        } elseif (array_key_exists((string) $pkgModel->id, $rawComboPackageStaff)) {
                            $v = $rawComboPackageStaff[(string) $pkgModel->id];
                            $pkgHoldStaffId = ($v !== null && $v !== '') ? (int) $v : null;
                        } elseif ($pkgModel->hold_staff_id) {
                            $pkgHoldStaffId = (int) $pkgModel->hold_staff_id;
                        } else {
                            $pkgHoldStaffId = $staffId;
                        }
                        $pkgHoldDur = max(1, (int) ($pkgModel->hold_duration ?: ($pkgModel->combo?->effective_duration ?? 60)));
                        $validationSlices[] = [
                            'staff_id' => $pkgHoldStaffId,
                            'start' => $sliceCursor ? $sliceCursor->copy() : null,
                            'duration' => $pkgHoldDur,
                            'is_parallel' => false,
                            'service_names' => [],
                        ];
                        if ($sliceCursor) {
                            $sliceCursor->addMinutes($pkgHoldDur);
                        }
                    }
                }
            } elseif (($hasComboContext || $hasFreebieContext) && empty($rawServiceNamesInput)) {
                $existingComboOrFreebieLines = $existingActiveAll;

                $existingComboTimeline = BookingConflictValidator::computeSliceTimeline(
                    $sliceCursor,
                    $existingComboOrFreebieLines->values()->map(fn ($cLine, $idx) => [
                        'line_id' => $cLine->id,
                        'name' => $cLine->name,
                        'duration' => (int) ($cLine->duration ?: 30),
                        'staff_id' => $resolveLineStaff($cLine, (string) $cLine->name, $idx, $staffId),
                        'sort_order' => (int) ($cLine->sort_order ?? $idx),
                        'is_parallel' => (bool) $cLine->is_parallel,
                    ])->all()
                );

                foreach ($existingComboTimeline['slices'] as $cSlice) {
                    $validationSlices[] = [
                        'staff_id' => $cSlice['staff_id'],
                        'start' => $cSlice['start'],
                        'duration' => $cSlice['duration'],
                        'is_parallel' => (bool) $cSlice['is_parallel'],
                        'service_names' => [$cSlice['name']],
                    ];
                }
                if ($sliceCursor && $existingComboTimeline['max_end']) {
                    $sliceCursor = $existingComboTimeline['max_end']->copy();
                }
            } elseif ($hasComboContext && !$sameLineSetAsExisting) {
                $existingComboLines = $appointment->appointmentServices()
                    ->where('is_pending', false)
                    ->where(function ($q) {
                        $q->whereNotNull('combo_name')->orWhereNotNull('combo_id')->orWhereNotNull('client_package_id');
                    })
                    ->orderBy('sort_order')
                    ->orderBy('start_time')
                    ->orderBy('id')
                    ->get();

                $existingComboTimeline = BookingConflictValidator::computeSliceTimeline(
                    $sliceCursor,
                    $existingComboLines->values()->map(fn ($cLine, $idx) => [
                        'line_id' => $cLine->id,
                        'name' => $cLine->name,
                        'duration' => (int) ($cLine->duration ?: 30),
                        'staff_id' => $resolveLineStaff($cLine, (string) $cLine->name, $idx, $staffId),
                        'sort_order' => (int) ($cLine->sort_order ?? $idx),
                        'is_parallel' => (bool) $cLine->is_parallel,
                    ])->all()
                );

                foreach ($existingComboTimeline['slices'] as $cSlice) {
                    $validationSlices[] = [
                        'staff_id' => $cSlice['staff_id'],
                        'start' => $cSlice['start'],
                        'duration' => $cSlice['duration'],
                        'is_parallel' => (bool) $cSlice['is_parallel'],
                        'service_names' => [$cSlice['name']],
                    ];
                }
                if ($sliceCursor && $existingComboTimeline['max_end']) {
                    $sliceCursor = $existingComboTimeline['max_end']->copy();
                }
            }

            if (empty($validationSlices)) {
                $holdDuration = $hasComboContext
                    ? (int) ($appointment->hold_duration ?: ($appointment->combo?->effective_duration ?? 60))
                    : ($isDecideInSalon ? $appointment->effective_hold_duration : 30);
                $validationSlices[] = [
                    'staff_id' => $effectiveParentStaffId,
                    'start' => $isUnscheduled ? null : $startTime->copy(),
                    'duration' => $holdDuration,
                    'service_names' => [],
                ];
            }

            $conflict = $this->conflictValidator()->validateBookingOperation(
                (string) $request->branch,
                $startTime->copy()->startOfDay(),
                $validationSlices,
                $validationMode,
                $isUnscheduled,
                $appointment->id,
                null
            );

            if ($conflict !== null && !$this->shouldBypassSoftConflict($request, $conflict)) {
                return $this->conflictValidator()->toResponse($request, $conflict);
            }
        } elseif ($request->filled('combo_packages')) {
            foreach ((array) $request->input('combo_packages', []) as $comboPkgPayload) {
                $pkgModel = ClientPackage::with(['combo.services', 'services'])->find((int) ($comboPkgPayload['client_package_id'] ?? 0));
                if (!$pkgModel) {
                    continue;
                }
                [$syncPlan, $syncConflict] = $this->validateComboPackageSelection(
                    $appointment,
                    $pkgModel,
                    (array) ($comboPkgPayload['today_service_ids'] ?? []),
                    (array) ($comboPkgPayload['pending_service_ids'] ?? []),
                    (array) ($comboPkgPayload['service_staff'] ?? []),
                    $staffId,
                    $request->branch,
                    null,
                    $validationMode,
                    true
                );
                if ($syncConflict !== null && !$this->shouldBypassSoftConflict($request, $syncConflict)) {
                    return $this->conflictValidator()->toResponse($request, $syncConflict);
                }
                $validatedComboSyncPlans[] = $syncPlan;
            }
        }

        $customerId = $appointment->customer_id;
        if ($phone !== '') {
            $customer = $this->findOrCreateCustomer($phone, $request->customer_name);
            if ($customer) {
                $customerId = $customer->id;
            }
        }

        if (!empty($requestedRedeemTokens)) {
            $preCheckCustomer = $customerId ? Customer::find($customerId) : $appointment->customer;
            if (!$preCheckCustomer) {
                return $this->conflictValidator()->toResponse($request, [
                    'reason' => 'validation',
                    'field' => 'redeem_service_ids',
                    'message' => 'A client profile with a phone number is required to redeem a package.',
                ]);
            }
            [, $redeemCheckError] = $this->buildPackageRedemptionPlans(
                $requestedRedeemTokens,
                $preCheckCustomer,
                $appointment->id,
                is_array($request->input('redeem_service_staff')) ? $request->input('redeem_service_staff') : []
            );
            if ($redeemCheckError !== null) {
                return $this->conflictValidator()->toResponse($request, [
                    'reason' => 'validation',
                    'field' => 'redeem_service_ids',
                    'message' => $redeemCheckError,
                ]);
            }
        }

        // Calculate verified paid lifetime revenue strictly from paid Sale net amounts
        // (never double-counting the edited appointment or including cancelled/no-show/unpaid bookings).
        $lifetimeRevenue = $this->calculateVerifiedLifetimeRevenue($customerId ? (int) $customerId : null, $phone);

        DB::transaction(function () use (
            $request,
            $appointment,
            $startTime,
            $services,
            $lifetimeRevenue,
            $phone,
            $customerId,
            $staffId,
            $effectiveParentStaffId,
            $oldStaffId,
            $oldStatus,
            $effectiveStatus,
            $submittedNames,
            $hasComboContext,
            $hasFreebieContext,
            $validatedComboSyncPlans,
            $isDecideInSalon,
            $requestedRedeemTokens,
            $resolveLineStaff,
            $rawComboPackageStaff
        ) {
            if (in_array($effectiveStatus, ['cancelled', 'no_show'], true)) {
                $this->reverseAppointmentSale($appointment, true);
            } elseif (in_array(strtolower((string) $oldStatus), ['cancelled', 'no_show'], true)) {
                $this->restoreCancelledOriginatingPackages($appointment);
            }

            $resolvedBookingAgentId = $appointment->booking_agent_id;
            $resolvedBookingAgentType = $appointment->booking_agent_type;
            if ($request->exists('booking_agent_id') || $request->exists('booking_agent') || $request->exists('booking_agent_type')) {
                $actor = $request->user();
                $isAdminActor = (bool) ($actor && $actor->isAdmin());
                $hasAttributedAgent = $appointment->booking_agent_id !== null
                    || $appointment->booking_agent_type === Appointment::BOOKING_AGENT_TYPE_AGENT;

                if (! $hasAttributedAgent || $isAdminActor) {
                    $resolvedSelection = Appointment::resolveBookingAgentSelection(
                        $request->input('booking_agent_id', $request->input('booking_agent')),
                        $request->input('booking_agent_type')
                    );
                    if ($resolvedSelection !== null) {
                        $submittedAgentId = $resolvedSelection['booking_agent_id'];
                        $submittedAgentType = $resolvedSelection['booking_agent_type'];
                        $actorRole = strtolower(trim((string) ($actor?->role ?? '')));
                        $canAdminOrManagerEdit = $actor && ($actor->isAdmin() || $actorRole === 'manager');
                        $canSelfAgentEdit = $actor && $actorRole === 'agent'
                            && ($appointment->booking_agent_id === null || (int) $appointment->booking_agent_id === (int) $actor->id)
                            && ($submittedAgentId === null || $submittedAgentId === (int) $actor->id);

                        if ($canAdminOrManagerEdit || $canSelfAgentEdit) {
                            $resolvedBookingAgentId = $submittedAgentId;
                            $resolvedBookingAgentType = $submittedAgentType;
                        }
                    }
                }
            }

            $payload = $request->all();
            unset(
                $payload['booking_agent_id'],
                $payload['booking_agent'],
                $payload['booking_agent_type'],
                $payload['combo_packages'],
                $payload['redeem_service_ids'],
                $payload['redeem_service_staff'],
                $payload['service_staff'],
                $payload['service_line_staff'],
                $payload['combo_package_staff'],
                $payload['force_assign']
            );
            if ($hasComboContext || $hasFreebieContext || $isDecideInSalon) {
                unset($payload['price']);
            }
            $payload['status'] = $effectiveStatus;
            $payload['staff_id'] = $effectiveParentStaffId ? (int) $effectiveParentStaffId : null;

            $extraFields = [
                'booking_agent_id' => $resolvedBookingAgentId,
                'booking_agent_type' => $resolvedBookingAgentType,
                'booking_date' => $startTime->toDateString(),
                'start_time' => $startTime->format('H:i:s'),
                'service_name' => $services,
                'decide_in_salon' => $isDecideInSalon,
                'hold_duration' => $isDecideInSalon ? $appointment->effective_hold_duration : null,
                'lifetime_revenue' => $lifetimeRevenue,
                'customer_name' => $request->customer_name ?: 'Walk-in',
                'phone' => $phone,
                'customer_id' => $customerId,
            ];
            if ($isDecideInSalon && !$appointment->sale()->exists()) {
                $extraFields['price'] = 0;
            }

            $oldAppointmentStart = $appointment->appointment_datetime ? Carbon::parse($appointment->appointment_datetime) : null;
            $appointment->update(array_merge($payload, $extraFields));

            if (!empty($validatedComboSyncPlans)) {
                // Sync standalone non-combo lines first, then apply combo package selections
                $existingStandalone = $appointment->appointmentServices()
                    ->whereNull('client_package_id')
                    ->whereNull('combo_id')
                    ->whereNull('combo_name')
                    ->orderBy('start_time')
                    ->orderBy('id')
                    ->get();

                $catalog = Service::whereIn('name', $submittedNames)->get()->keyBy('name');
                $remainingStandalone = $existingStandalone->keyBy('id');
                $cursor = $startTime->copy();
                $keptStandaloneIds = [];

                foreach (array_values($submittedNames) as $idx => $name) {
                    $matchedLine = $remainingStandalone->first(fn ($l) => strcasecmp(trim((string) $l->name), $name) === 0);
                    if ($matchedLine) {
                        $remainingStandalone->forget($matchedLine->id);
                        $keptStandaloneIds[] = $matchedLine->id;
                        $newLineStaffId = $resolveLineStaff($matchedLine, $name, $idx, $staffId ? (int) $staffId : null);
                        $matchedLine->update([
                            'start_time' => $cursor->copy(),
                            'staff_id' => $newLineStaffId,
                        ]);
                        $cursor->addMinutes($matchedLine->duration ?: 30);
                    } else {
                        $svc = $catalog->get($name);
                        $duration = $svc->duration ?? 30;
                        $catalogPrice = (float) ($svc->price ?? 0);
                        $newLineStaffId = $resolveLineStaff(null, $name, $idx, $staffId ? (int) $staffId : null);
                        $newLine = AppointmentService::create([
                            'appointment_id' => $appointment->id,
                            'service_id' => $svc->id ?? null,
                            'staff_id' => $newLineStaffId,
                            'name' => $name,
                            'price' => $catalogPrice,
                            'original_price' => $catalogPrice,
                            'duration' => $duration,
                            'start_time' => $cursor->copy(),
                        ]);
                        $keptStandaloneIds[] = $newLine->id;
                        $cursor->addMinutes($duration);
                    }
                }

                $removedStandaloneIds = $existingStandalone->pluck('id')->diff($keptStandaloneIds);
                if ($removedStandaloneIds->isNotEmpty()) {
                    AppointmentService::whereIn('id', $removedStandaloneIds)->delete();
                }

                foreach ($validatedComboSyncPlans as $syncPlan) {
                    $this->persistComboPackageSelection($appointment, $syncPlan, $cursor);
                    if (empty($syncPlan['today_ids']) && empty($syncPlan['pending_ids'])) {
                        /** @var ClientPackage $pkgModel */
                        $pkgModel = $syncPlan['client_package'];
                        $resolvedHoldStaff = $pkgModel->hold_staff_id;
                        if (array_key_exists($pkgModel->id, $rawComboPackageStaff)) {
                            $v = $rawComboPackageStaff[$pkgModel->id];
                            $resolvedHoldStaff = ($v !== null && $v !== '') ? (int) $v : null;
                        } elseif (array_key_exists((string) $pkgModel->id, $rawComboPackageStaff)) {
                            $v = $rawComboPackageStaff[(string) $pkgModel->id];
                            $resolvedHoldStaff = ($v !== null && $v !== '') ? (int) $v : null;
                        } elseif (empty($keptStandaloneIds)) {
                            $resolvedHoldStaff = $effectiveParentStaffId ? (int) $effectiveParentStaffId : null;
                        }
                        $holdDur = max(1, (int) ($pkgModel->hold_duration ?: ($pkgModel->combo?->effective_duration ?? 60)));
                        $resolvedHoldStart = $pkgModel->hold_start_time ? Carbon::parse($pkgModel->hold_start_time) : null;
                        if ($resolvedHoldStart && $oldAppointmentStart && !$startTime->equalTo($oldAppointmentStart)) {
                            $deltaMins = (int) $oldAppointmentStart->diffInMinutes($startTime, false);
                            $resolvedHoldStart = $resolvedHoldStart->copy()->addMinutes($deltaMins);
                        } elseif (!$resolvedHoldStart) {
                            $resolvedHoldStart = $cursor ? $cursor->copy() : $startTime->copy();
                        }
                        $pkgModel->update([
                            'hold_staff_id' => $resolvedHoldStaff,
                            'hold_start_time' => $resolvedHoldStart,
                            'hold_duration' => $holdDur,
                        ]);
                        if ($cursor && $resolvedHoldStart->copy()->addMinutes($holdDur)->gt($cursor)) {
                            $cursor = $resolvedHoldStart->copy()->addMinutes($holdDur);
                        }
                    }
                }
            } elseif (($hasComboContext || $hasFreebieContext) && empty($submittedNames)) {
                // Rescheduling/updating metadata on a Combo or Service + Freebies appointment without altering its services
                $comboActiveLines = $appointment->appointmentServices()
                    ->where('is_pending', false)
                    ->orderBy('sort_order')
                    ->orderBy('start_time')
                    ->orderBy('id')
                    ->get();
                $recomputed = BookingConflictValidator::computeSliceTimeline(
                    $startTime->copy(),
                    $comboActiveLines->values()->map(fn ($line, $idx) => [
                        'line' => $line,
                        'duration' => (int) ($line->duration ?: 30),
                        'staff_id' => $resolveLineStaff($line, (string) $line->name, $idx, $staffId ? (int) $staffId : null),
                        'sort_order' => (int) ($line->sort_order ?? $idx),
                        'is_parallel' => (bool) $line->is_parallel,
                    ])->all()
                );
                foreach ($recomputed['slices'] as $cSlice) {
                    $cSlice['line']->update([
                        'start_time' => $cSlice['start'],
                        'staff_id' => $cSlice['staff_id'],
                        'sort_order' => $cSlice['sort_order'],
                        'is_parallel' => $cSlice['is_parallel'],
                    ]);
                }
            } else {
                // Synchronize appointment_services rows so the Bookings Page and Enhanced Calendar stay 100% in sync.
                $existingLines = $appointment->appointmentServices()
                    ->where('is_pending', false)
                    ->orderBy('sort_order')
                    ->orderBy('start_time')
                    ->orderBy('id')
                    ->get();
                $existingSortedNames = $existingLines->pluck('name')->map(fn ($n) => mb_strtolower(trim((string) $n)))->sort()->values()->all();
                $submittedSortedNames = collect($submittedNames)->map(fn ($n) => mb_strtolower(trim((string) $n)))->sort()->values()->all();

                if ($existingLines->isNotEmpty() && $submittedSortedNames === $existingSortedNames) {
                    $recomputed = BookingConflictValidator::computeSliceTimeline(
                        $startTime->copy(),
                        $existingLines->values()->map(fn ($line, $idx) => [
                            'line' => $line,
                            'duration' => (int) ($line->duration ?: 30),
                            'staff_id' => $resolveLineStaff($line, (string) $line->name, $idx, $staffId ? (int) $staffId : null),
                            'sort_order' => (int) ($line->sort_order ?? $idx),
                            'is_parallel' => (bool) $line->is_parallel,
                        ])->all()
                    );
                    foreach ($recomputed['slices'] as $cSlice) {
                        $cSlice['line']->update([
                            'start_time' => $cSlice['start'],
                            'staff_id' => $cSlice['staff_id'],
                            'sort_order' => $cSlice['sort_order'],
                            'is_parallel' => $cSlice['is_parallel'],
                        ]);
                    }
                } else {
                    $catalog = Service::whereIn('name', $submittedNames)->orderBy('id')->get()->unique(fn ($s) => mb_strtolower(trim((string) $s->name)))->keyBy(fn ($s) => mb_strtolower(trim((string) $s->name)));
                    $remainingExisting = $existingLines->keyBy('id');
                    $rawSubmittedLineIds = array_values((array) $request->input('service_line_id', []));
                    $cursor = $startTime->copy();
                    $keptIds = [];

                    foreach (array_values($submittedNames) as $idx => $name) {
                        $submittedPivotId = isset($rawSubmittedLineIds[$idx]) && $rawSubmittedLineIds[$idx] !== ''
                            ? (int) $rawSubmittedLineIds[$idx]
                            : null;
                        $matchedLine = ($submittedPivotId && $remainingExisting->has($submittedPivotId))
                            ? $remainingExisting->get($submittedPivotId)
                            : $remainingExisting->first(fn ($l) => strcasecmp(trim((string) $l->name), $name) === 0);
                        if ($matchedLine) {
                            $remainingExisting->forget($matchedLine->id);
                            $keptIds[] = $matchedLine->id;
                            $newLineStaffId = $resolveLineStaff($matchedLine, $name, $idx, $staffId ? (int) $staffId : null);
                            $matchedLine->update([
                                'start_time' => $cursor->copy(),
                                'staff_id' => $newLineStaffId,
                                'sort_order' => $idx,
                            ]);
                            $cursor->addMinutes($matchedLine->duration ?: 30);
                        } else {
                            $svc = $catalog->get(mb_strtolower(trim($name)));
                            $duration = $svc->duration ?? 30;
                            $catalogPrice = (float) ($svc->price ?? (count($submittedNames) === 1 && $request->filled('price') ? $request->price : 0));
                            $newLineStaffId = $resolveLineStaff(null, $name, $idx, $staffId ? (int) $staffId : null);
                            $newLine = AppointmentService::create([
                                'appointment_id' => $appointment->id,
                                'service_id' => $svc->id ?? null,
                                'staff_id' => $newLineStaffId,
                                'sort_order' => $idx,
                                'name' => $name,
                                'price' => $catalogPrice,
                                'original_price' => $catalogPrice,
                                'duration' => $duration,
                                'start_time' => $cursor->copy(),
                            ]);
                            $keptIds[] = $newLine->id;
                            $cursor->addMinutes($duration);
                        }
                    }

                    $removedIds = $existingLines->pluck('id')->diff($keptIds);
                    if ($removedIds->isNotEmpty()) {
                        $removedRedemptions = ClientPackageService::whereIn('appointment_service_id', $removedIds)->get();
                        $pkgIds = $removedRedemptions->pluck('client_package_id')->unique()->filter();
                        ClientPackageService::whereIn('id', $removedRedemptions->pluck('id'))->delete();
                        AppointmentService::whereIn('id', $removedIds)->delete();
                        foreach (ClientPackage::whereIn('id', $pkgIds)->get() as $pkg) {
                            $pkg->refreshStatus();
                        }
                    }
                }
            }

            $freshLines = $appointment->appointmentServices()->where('is_pending', false)->get();
            if (!$hasComboContext && !$hasFreebieContext && $freshLines->count() === 1 && (float) $freshLines->first()->final_price == 0.0 && $request->filled('price') && (float) $request->price > 0 && !$freshLines->first()->discount_type) {
                $freshLines->first()->update([
                    'price' => (float) $request->price,
                    'original_price' => (float) $request->price,
                ]);
            }

            if (!empty($requestedRedeemTokens)) {
                $redeemCustomer = $customerId ? Customer::find($customerId) : ($appointment->customer ?: $this->findOrCreateCustomer($phone, $request->customer_name));
                if ($redeemCustomer) {
                    [$redeemPlans] = $this->buildPackageRedemptionPlans(
                        $requestedRedeemTokens,
                        $redeemCustomer,
                        $appointment->id,
                        is_array($request->input('redeem_service_staff')) ? $request->input('redeem_service_staff') : []
                    );
                    $this->applyRedemptionPlansOntoAppointment($appointment, $redeemPlans);
                }
            }

            $appointment->syncFromServices();
            $this->conflictValidator()->syncAppointmentOvertime($appointment);

            if (!in_array($effectiveStatus, ['cancelled', 'no_show'], true)) {
                $this->freebieService()->syncAnchorExpiryOnReschedule($appointment);
            }
        });

        $appointment->refresh();

        if (in_array($appointment->status, ['cancelled', 'no_show'], true)) {
            $leadCategory = $appointment->status === 'cancelled' ? 'cancel' : 'no_show';
            $this->syncLeadCategoryFromAppointment($appointment, $leadCategory);
        } elseif (in_array($appointment->status, ['pending', 'confirmed', 'scheduled', 'arrived', 'in_progress', 'completed'], true)) {
            $this->markAppointmentLeadsAsBooked($appointment);
        }

        $this->syncAdLeadAttributionForAppointment($appointment, $oldApptDate, $previousCustomerId, $previousPhone);

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => 'Appointment updated successfully.',
                'is_overtime' => (bool) $appointment->is_overtime,
                'overtime_minutes' => (int) ($appointment->overtime_minutes ?? 0),
                'redirect' => $redirectToCheckout
                    ? route('appointments.revenue.payment', $appointment->id)
                    : null,
            ]);
        }

        if ($redirectToCheckout) {
            return redirect()->route('appointments.revenue.payment', $appointment->id)
                ->with('info', 'Please complete payment checkout to mark this appointment as completed.');
        }

        return redirect()->back()->with('success', 'Appointment updated successfully.');
    }


    public function destroy(Request $request, Appointment $appointment)
    {
        $forbidden = $this->guardFinancePermissionForPaidReversal($request, $appointment);
        if ($forbidden !== null) {
            return $forbidden;
        }

        $conflict = $this->downstreamPackageRedemptionConflict($appointment);
        if ($conflict !== null) {
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $conflict], 422);
            }

            return redirect()->back()->with('error', $conflict);
        }

        DB::transaction(function () use ($appointment) {
            $customer = $appointment->customer ?: ($appointment->customer_id ? Customer::find($appointment->customer_id) : null);
            $apptDate = $appointment->appointment_date->copy();
            $phone = $appointment->phone;
            $appointmentId = $appointment->id;

            [, $exactVariants, $strippedDigits] = AdLeadEntry::buildPhoneLookupSets([$phone, $customer?->phone]);
            $customerId = $appointment->customer_id ?: $customer?->id;

            $this->reverseAppointmentSale($appointment);

            $reopenNote = '[Reopened: Booking deleted on ' . now()->format('d M Y') . ']';
            $linkedLeads = Lead::where('appointment_id', $appointmentId)->orderByDesc('id')->get();
            $primaryLinkedLead = $linkedLeads->first();
            $minConversionDateStr = ($primaryLinkedLead?->created_at
                ? Carbon::parse($primaryLinkedLead->created_at)->startOfDay()
                : today()->startOfDay()
            )->toDateString();

            $otherActiveAppt = null;
            if ($customerId || !empty($exactVariants) || !empty($strippedDigits)) {
                $otherActiveAppt = Appointment::query()
                    ->where('id', '!=', $appointmentId)
                    ->whereNotIn('status', ['cancelled', 'no_show'])
                    ->where(function ($q) use ($customerId, $exactVariants, $strippedDigits) {
                        if ($customerId) {
                            $q->orWhere('customer_id', $customerId);
                        }
                        if (!empty($exactVariants) || !empty($strippedDigits)) {
                            AdLeadEntry::applyPhoneCohortClause($q, $exactVariants, $strippedDigits, 'or', 'phone');
                        }
                    })
                    ->orderByDesc('appointment_datetime')
                    ->orderByDesc('id')
                    ->get()
                    ->first(function (Appointment $cand) use ($minConversionDateStr) {
                        $candDateStr = $cand->appointment_date->toDateString();

                        return $candDateStr >= $minConversionDateStr || $candDateStr >= today()->toDateString();
                    });
            }

            if ($otherActiveAppt) {
                foreach ($linkedLeads as $lead) {
                    $lead->update([
                        'appointment_id' => $otherActiveAppt->id,
                        'needful_done' => 'booked',
                        'next_followup_date' => null,
                    ]);
                }
            } elseif ($linkedLeads->isNotEmpty()) {
                /** @var Lead $primaryLead */
                $primaryLead = $linkedLeads->first();

                $extraOpenLeads = collect();
                if ($customerId || !empty($exactVariants) || !empty($strippedDigits)) {
                    $extraOpenLeads = Lead::query()
                        ->where('id', '!=', $primaryLead->id)
                        ->where(function ($q) use ($customerId, $exactVariants, $strippedDigits, $appointmentId) {
                            $q->where('appointment_id', $appointmentId)
                                ->orWhere(function ($sub) use ($customerId, $exactVariants, $strippedDigits) {
                                    $sub->open()->where(function ($matchQ) use ($customerId, $exactVariants, $strippedDigits) {
                                        if ($customerId) {
                                            $matchQ->orWhere('customer_id', $customerId);
                                        }
                                        if (!empty($exactVariants) || !empty($strippedDigits)) {
                                            AdLeadEntry::applyPhoneCohortClause($matchQ, $exactVariants, $strippedDigits, 'or', 'phone');
                                        }
                                    });
                                });
                        })
                        ->get();
                }

                $mergedServices = is_array($primaryLead->service_interest) ? $primaryLead->service_interest : [];
                $mergedCategories = array_merge(array_values(array_diff($primaryLead->categories_list, ['follow_up'])), ['cancel']);
                $remarksParts = [];
                $baseRemark = trim((string) preg_replace('/\s*\[Auto-closed:[^\]]*\]/i', '', (string) $primaryLead->customer_remarks));
                if ($baseRemark !== '') {
                    $remarksParts[] = $baseRemark;
                }

                foreach ($extraOpenLeads as $extra) {
                    if (is_array($extra->service_interest)) {
                        $mergedServices = array_merge($mergedServices, $extra->service_interest);
                    }
                    $mergedCategories = array_merge($mergedCategories, $extra->categories_list);
                    $extraRemark = trim((string) preg_replace('/\s*\[Auto-closed:[^\]]*\]/i', '', (string) $extra->customer_remarks));
                    if ($extraRemark !== '' && !in_array($extraRemark, $remarksParts, true)) {
                        $remarksParts[] = $extraRemark;
                    }
                    if (! $primaryLead->ad_lead_id && $extra->ad_lead_id) {
                        $primaryLead->ad_lead_id = $extra->ad_lead_id;
                    }
                    AdLeadEntry::where('lead_id', $extra->id)->update(['lead_id' => $primaryLead->id]);
                    $extra->delete();
                }

                $mergedServices = array_values(array_unique(array_filter(array_map('trim', $mergedServices))));
                $normalizedCategories = Lead::normalizeCategories($mergedCategories);
                $primaryCategory = Lead::resolvePrimaryCategory($normalizedCategories) ?: 'cancel';
                $cleanedRemarks = implode(' | ', $remarksParts);
                $newRemarks = $cleanedRemarks !== ''
                    ? (str_contains($cleanedRemarks, $reopenNote) ? $cleanedRemarks : $cleanedRemarks . ' ' . $reopenNote)
                    : $reopenNote;

                $primaryLead->update([
                    'category' => $primaryCategory,
                    'categories' => $normalizedCategories,
                    'needful_done' => null,
                    'appointment_id' => null,
                    'next_followup_date' => now()->toDateString(),
                    'service_interest' => !empty($mergedServices) ? $mergedServices : $primaryLead->service_interest,
                    'customer_remarks' => $newRemarks,
                ]);
            }

            $appointment->delete();

            AdLeadEntry::syncFromCustomerActivity($customer, $apptDate, $phone);
        });

        return redirect()->back()->with('success', 'Booking successfully deleted.');
    }

    /**
     * Guard against cancelling, marking no-show, or deleting an appointment
     * whose sold ClientPackage already has downstream redemptions on another
     * active/completed appointment.
     */
    private function downstreamPackageRedemptionConflict(Appointment $appointment): ?string
    {
        $sale = $appointment->sale()->first();
        $packageQuery = ClientPackage::where('appointment_id', $appointment->id);
        if ($sale) {
            $packageQuery->orWhere('sale_id', $sale->id);
        }

        $purchasedPackages = $packageQuery->with('services.appointmentService.appointment')->get();
        foreach ($purchasedPackages as $pkg) {
            foreach ($pkg->services as $pkgSvc) {
                if ($pkgSvc->status !== 'redeemed') {
                    continue;
                }

                $linkedLine = $pkgSvc->appointmentService;
                if (!$linkedLine) {
                    continue;
                }

                if ((int) $linkedLine->appointment_id === (int) $appointment->id) {
                    continue;
                }

                $downstreamAppt = $linkedLine->appointment;
                if ($downstreamAppt && !in_array(strtolower((string) $downstreamAppt->status), ['cancelled', 'no_show'], true)) {
                    return "Cannot cancel or delete this appointment because services from \"{$pkg->combo_name}\" have already been redeemed on a subsequent visit. Cancel the downstream redemption appointment(s) first.";
                }
            }
        }

        return null;
    }

    /**
     * Reverse any completed Sale, SaleItems, SalePayments, LoyaltyPoints, and
     * ClientPackage purchases/redemptions when an appointment is cancelled,
     * marked no-show, or deleted so phantom revenue never remains in Finance.
     */
    private function reverseAppointmentSale(Appointment $appointment, bool $preserveOriginatingPackagesForRevival = false): void
    {
        $sale = $appointment->sale()->first();
        if ($sale && auth()->check() && !auth()->user()->canEdit('finance')) {
            abort(403, self::FINANCE_REVERSAL_FORBIDDEN_MESSAGE);
        }

        $originatingPackageQuery = ClientPackage::where('appointment_id', $appointment->id);
        if ($sale) {
            $originatingPackageQuery->orWhere('sale_id', $sale->id);
        }
        $originatingPackages = $originatingPackageQuery->get();
        $originatingPackageIds = $originatingPackages->pluck('id')->all();

        // 1. Reverse any ClientPackageService redemptions tied to this appointment's service lines
        // (for non-originating Visit 2+ redemptions, always restore the slot to the parent package;
        // for originating packages being preserved in 'cancelled' state, keep their service map intact for revival).
        $serviceLineIds = $appointment->appointmentServices()->pluck('id');
        if ($serviceLineIds->isNotEmpty()) {
            $redemptionsQuery = ClientPackageService::whereIn('appointment_service_id', $serviceLineIds);
            if ($preserveOriginatingPackagesForRevival && !empty($originatingPackageIds)) {
                $redemptionsQuery->whereNotIn('client_package_id', $originatingPackageIds);
            }
            $redemptions = $redemptionsQuery->get();
            if ($redemptions->isNotEmpty()) {
                $affectedPackageIds = $redemptions->pluck('client_package_id')->unique()->filter();
                ClientPackageService::whereIn('id', $redemptions->pluck('id'))->delete();
                foreach (ClientPackage::whereIn('id', $affectedPackageIds)->get() as $pkg) {
                    $pkg->refreshStatus();
                }
            }
        }

        // 2. Handle originating ClientPackage rows purchased on this appointment or its sale
        foreach ($originatingPackages as $purchasedPkg) {
            if ($preserveOriginatingPackagesForRevival) {
                $purchasedPkg->services()->update(['sale_id' => null]);
                $purchasedPkg->update([
                    'sale_id' => null,
                    'purchased_at' => null,
                    'expires_at' => null,
                    'status' => 'cancelled',
                ]);
            } else {
                $purchasedPkg->services()->delete();
                $purchasedPkg->delete();
            }
        }

        // 2b. Void linked Service + Freebies credits (if anchor) or release scheduled slot (if future redemption)
        $this->freebieService()->onAppointmentCancelledOrDeleted($appointment);

        // 3. If a Sale exists, reverse loyalty points (both earned and redeemed) and delete the Sale
        if ($sale) {
            $earnedPoints = (int) LoyaltyTransaction::where('sale_id', $sale->id)
                ->where('type', 'earn')
                ->sum('points');

            $redeemedPoints = (int) abs((int) LoyaltyTransaction::where('sale_id', $sale->id)
                ->where('type', 'redeem')
                ->sum('points'));

            if (($earnedPoints > 0 || $redeemedPoints > 0) && $sale->customer_id) {
                $customer = Customer::find($sale->customer_id);
                if ($customer) {
                    $customer->update([
                        'loyalty_points' => max(0, (int) $customer->loyalty_points + $redeemedPoints - $earnedPoints),
                    ]);
                }
            }

            LoyaltyTransaction::where('sale_id', $sale->id)->delete();

            // Restore inventory stock for any retail products sold on this appointment sale
            $productSaleItems = $sale->items()
                ->where('type', 'product')
                ->whereNotNull('product_id')
                ->get();

            foreach ($productSaleItems as $item) {
                $product = Product::find($item->product_id);
                if ($product) {
                    $product->update([
                        'stock_quantity' => max(0, (int) $product->stock_quantity) + max(1, (int) $item->quantity),
                    ]);
                }
            }

            $sale->items()->delete();
            $sale->payments()->delete();
            $sale->delete();
        }

        if ($appointment->paid_at !== null || $appointment->payment_method !== null) {
            $appointment->update([
                'paid_at' => null,
                'payment_method' => null,
            ]);
        }
    }

    /**
     * When a previously cancelled or no-show Combo appointment is rescheduled or
     * flipped back to an active status, reactivate its unpaid originating
     * ClientPackage (or recreate it from combo metadata if missing) so the
     * appointment and Checkout charge the full Combo QAR price — never 0.00 QAR.
     */
    private function restoreCancelledOriginatingPackages(Appointment $appointment): void
    {
        $cancelledPkgs = ClientPackage::where('appointment_id', $appointment->id)
            ->whereNull('sale_id')
            ->where('status', 'cancelled')
            ->get();

        if ($cancelledPkgs->isEmpty() && !empty($appointment->combo_name) && !ClientPackage::where('appointment_id', $appointment->id)->exists()) {
            $combo = $appointment->combo_id
                ? Combo::with('services')->find($appointment->combo_id)
                : Combo::with('services')->where('name', $appointment->combo_name)->first();

            $customerId = $appointment->customer_id;
            if (!$customerId && $appointment->phone) {
                $customerId = $this->findOrCreateCustomer($appointment->phone, $appointment->customer_name)?->id;
            }

            if ($combo && $customerId) {
                $recreated = ClientPackage::create([
                    'customer_id' => $customerId,
                    'combo_id' => $combo->id,
                    'appointment_id' => $appointment->id,
                    'combo_name' => $combo->name,
                    'price_paid' => $combo->price,
                    'quantity_included' => $combo->quantity_included ?: $combo->services->count(),
                    'validity_days' => max(1, (int) ($combo->validity_days ?: 7)),
                    'purchased_at' => null,
                    'expires_at' => null,
                    'status' => 'active',
                ]);
                $cancelledPkgs = collect([$recreated]);
            }
        }

        foreach ($cancelledPkgs as $pkg) {
            $pkg->status = 'active';
            $pkg->save();
            $pkg->refreshStatus();
        }

        if ($cancelledPkgs->isNotEmpty()) {
            $appointment->syncFromServices();
        }

        $this->freebieService()->restoreVoidedAnchorCreditsOnRevival($appointment);
    }

    public function calendar(Request $request)
    {
        $staffs = Staff::active()->with('services:id,name')->orderBy('name')->get();
        $activeStaffs = $staffs;
        $services = Service::orderBy('name')->get();
        $products = Product::orderBy('name')->get();
        $agents = User::withRole('agent')->select('id', 'name')->get();
        $bookingAgentOptions = Appointment::bookingAgentOptions();

        $servicesCatalog = $services->map(function ($s) {
            return [
                'id' => $s->id,
                'name' => $s->name,
                'price' => (float) $s->price,
                'duration' => (int) $s->duration,
            ];
        })->values();

        $productsCatalog = $products->map(function ($p) {
            return [
                'id' => $p->id,
                'name' => $p->name,
                'price' => (float) $p->price,
            ];
        })->values();

        $combosCatalog = Combo::with('services')->where('status', 'active')->orderBy('name')->get()
            ->map(fn($c) => [
                'id' => $c->id,
                'name' => $c->name,
                'price' => (float) $c->price,
                'default_duration' => $c->effective_duration,
                'quantity_included' => $c->quantity_included ?? $c->services->count(),
                'services' => $c->services->map(fn($s) => ['id' => $s->id, 'name' => $s->name, 'duration' => $s->duration])->values(),
            ])
            ->filter(fn($c) => $c['services']->isNotEmpty())
            ->values();

        $freebiePackagesCatalog = \Illuminate\Support\Facades\Schema::hasTable('service_freebie_packages')
            ? ServiceFreebiePackage::with(['anchorService', 'eligibleServices'])
                ->active()
                ->orderBy('name')
                ->get()
                ->filter(fn (ServiceFreebiePackage $p) => $p->anchorService !== null && $p->eligibleServices->isNotEmpty())
                ->map(fn (ServiceFreebiePackage $p) => [
                    'id' => (int) $p->id,
                    'name' => $p->name,
                    'price' => (float) $p->price,
                    'anchor_service_id' => (int) $p->anchor_service_id,
                    'anchor_service_name' => $p->anchorService->name,
                    'anchor_duration' => (int) ($p->anchorService->duration ?: 60),
                    'free_choices_count' => (int) $p->effective_choices_count,
                    'validity_days' => (int) $p->effective_validity_days,
                    'eligible_services' => $p->eligibleServices->map(fn (Service $s) => [
                        'id' => (int) $s->id,
                        'name' => $s->name,
                        'duration' => (int) ($s->duration ?: 30),
                        'price' => (float) $s->price,
                    ])->values(),
                ])
                ->values()
            : collect();

        $anchor = $request->date ? Carbon::parse($request->date)->startOfDay() : now()->startOfDay();
        $pendingTimeBookings = $this->pendingTimeBookingsForDate($request, $anchor);

        $prefillCustomer = $request->filled('customer_id') ? Customer::find((int) $request->input('customer_id')) : null;
        $normalizedPrefillPhone = $request->filled('phone')
            ? Customer::normalizePhone((string) $request->input('phone'))
            : '';
        if (!$prefillCustomer && $request->filled('phone')) {
            $prefillPhoneCandidates = Customer::phoneMatchVariants((string) $request->input('phone'));
            if (!empty($prefillPhoneCandidates)) {
                $prefillCustomer = Customer::whereIn('phone', $prefillPhoneCandidates)->first();
            }
        }

        $rawServiceIds = $request->input('service_ids', []);
        if (!is_array($rawServiceIds)) {
            $rawServiceIds = array_filter(array_map('intval', explode(',', (string) $rawServiceIds)));
        }

        $rawServiceNames = [];
        foreach (['services', 'service_name'] as $svcParam) {
            if ($request->filled($svcParam)) {
                $val = $request->input($svcParam);
                $items = is_array($val) ? $val : explode(',', (string) $val);
                foreach ($items as $item) {
                    $trimmed = trim((string) $item);
                    if ($trimmed !== '' && strcasecmp($trimmed, 'Decide in Salon') !== 0) {
                        $rawServiceNames[] = $trimmed;
                    }
                }
            }
        }
        $rawServiceNames = array_values(array_unique($rawServiceNames));

        $matchedServices = $services->filter(function (Service $s) use ($rawServiceIds, $rawServiceNames) {
            if (in_array((int) $s->id, $rawServiceIds, true)) {
                return true;
            }
            foreach ($rawServiceNames as $wantedName) {
                if (strcasecmp(trim((string) $s->name), $wantedName) === 0) {
                    return true;
                }
            }
            return false;
        })->values();

        $hasPrefillTrigger = $request->boolean('open_booking')
            || $request->filled('customer_id')
            || $request->filled('name')
            || $request->filled('customer_name')
            || $request->filled('phone')
            || $request->filled('redeem_freebie_credit_id')
            || !empty($rawServiceIds)
            || !empty($rawServiceNames);

        $prefillBranch = $request->filled('branch') ? Customer::normalizeBranch((string) $request->input('branch')) : null;

        $bookingPrefill = [
            'auto_open' => $hasPrefillTrigger,
            'customer_id' => $prefillCustomer?->id ?: ($request->filled('customer_id') ? (int) $request->input('customer_id') : null),
            'customer_name' => trim((string) ($request->input('name') ?: $request->input('customer_name') ?: $prefillCustomer?->name ?: '')),
            'phone' => $normalizedPrefillPhone !== ''
                ? $normalizedPrefillPhone
                : trim((string) ($request->input('phone') ?: $prefillCustomer?->phone ?: '')),
            'branch' => ($prefillBranch && array_key_exists($prefillBranch, self::BRANCH_LABELS))
                ? $prefillBranch
                : null,
            'staff_id' => $request->filled('staff_id') ? (int) $request->input('staff_id') : null,
            'redeem_freebie_credit_id' => $request->filled('redeem_freebie_credit_id') ? (int) $request->input('redeem_freebie_credit_id') : null,
            'service_ids' => $matchedServices->pluck('id')->values()->all(),
            'services' => $matchedServices->isNotEmpty()
                ? $matchedServices->pluck('name')->values()->all()
                : $rawServiceNames,
        ];

        return view('appointments.calendar', compact('staffs', 'activeStaffs', 'services', 'products', 'agents', 'bookingAgentOptions', 'servicesCatalog', 'productsCatalog', 'combosCatalog', 'freebiePackagesCatalog', 'pendingTimeBookings', 'bookingPrefill'));
    }

    /**
     * Unscheduled & Unassigned Queue for the Enhanced Calendar sidebar ("Unscheduled (Today)").
     *
     * Zero-Invisible-Bookings guarantee: every non-cancelled, non-no-show appointment on the
     * selected branch & date that cannot be rendered on an active branch staff column MUST appear here:
     * 1. `start_time IS NULL` (no time selected yet)
     * 2. `staff_id IS NULL` (unassigned — even when a requested time like 17:00 is already set!)
     * 3. Assigned `staff_id` not in the branch's active rendered staff column list (off-grid/archived/remote)
     * 4. Individual unassigned or off-grid slices of a partially assigned multi-service booking
     *
     * @param  array<int, int>|null  $visibleStaffIds
     */
    private function pendingTimeBookingsForDate(Request $request, Carbon $date, ?array $visibleStaffIds = null): array
    {
        $branch = $this->resolveBranch($request);
        $dateStr = $date->toDateString();

        $visibleIds = $visibleStaffIds ?? $this->activeBranchCalendarStaffIds(
            $branch,
            $date->copy()->startOfDay(),
            $date->copy()->endOfDay()
        );
        $visibleStaffSet = array_flip(array_map('intval', $visibleIds));

        $query = Appointment::query()
            ->whereNotIn('status', ['cancelled', 'no_show'])
            ->whereIn('branch', Customer::branchMatchValues($branch))
            ->where(function ($q) use ($dateStr) {
                $q->whereDate('booking_date', $dateStr)
                    ->orWhere(function ($sub) use ($dateStr) {
                        $sub->whereNull('booking_date')
                            ->whereDate('appointment_datetime', $dateStr);
                    });
            });

        if ($request->filled('service_name')) {
            $query->where('service_name', 'like', '%' . $request->service_name . '%');
        }
        if ($request->filled('agent_id')) {
            $query->where('booking_agent_id', $request->agent_id);
        }

        $items = [];

        $query->with(['clientPackages.combo', 'clientPackages.services', 'clientPackages.holdStaff', 'appointmentServices', 'combo', 'freebiePackage', 'staff'])
            ->orderBy('id', 'desc')
            ->get()
            ->each(function (Appointment $a) use ($visibleStaffSet, &$items) {
                $comboName = $a->display_combo_name;
                $activeLines = $a->appointmentServices->where('is_pending', false)->values();
                $undecidedCombos = $a->undecidedComboPackages();
                $isComboTbd = $a->is_combo_tbd;
                $isDecideInSalon = !$isComboTbd
                    && empty($comboName)
                    && ((bool) $a->decide_in_salon || strtolower(trim((string) $a->service_name)) === 'decide in salon')
                    && $activeLines->isEmpty();
                $hasDecideInSalon = $a->hasDecideInSalon();
                $singleUndecidedPkgId = ($activeLines->isEmpty() && $undecidedCombos->count() === 1)
                    ? (int) $undecidedCombos->first()->id
                    : null;

                $hasFreebie = (bool) $a->freebie_package_id
                    || (bool) $a->is_freebie_redemption
                    || $activeLines->contains(fn ($l) => (bool) $l->freebie_package_id || (bool) $l->is_freebie_redemption);
                $offerLabel = $hasFreebie ? 'Service + Freebies' : ($comboName ?: null);

                $totalDuration = ($isComboTbd && $activeLines->isEmpty())
                    ? (int) ($a->hold_duration ?: ($a->combo?->effective_duration ?? 60))
                    : ($isDecideInSalon
                        ? $a->effective_hold_duration
                        : ($activeLines->isNotEmpty()
                            ? (int) $a->visit_span_minutes + (int) $undecidedCombos->sum(fn ($p) => (int) ($p->hold_duration ?: ($p->combo?->effective_duration ?? 60)))
                            : $this->totalServiceDuration(explode(',', (string) $a->service_name))));

                $displayServiceName = ($isComboTbd && $activeLines->isEmpty())
                    ? 'Decide in Salon'
                    : ($isDecideInSalon ? 'Decide in Salon' : ($a->service_name ?: $activeLines->pluck('name')->implode(', ')));

                $bookingDate = $a->booking_date ?: optional($a->appointment_datetime)->format('Y-m-d');

                // Case 1: Classic unscheduled booking (`start_time IS NULL`)
                if ($a->start_time === null) {
                    $items[] = [
                        'id' => $a->id,
                        'appointment_service_id' => null,
                        'client_package_id' => $singleUndecidedPkgId,
                        'customer_name' => $a->customer_name ?: 'Walk-in',
                        'phone' => $a->phone,
                        'service_name' => $displayServiceName,
                        'service_count' => max(1, $activeLines->count() + $undecidedCombos->count()),
                        'combo_id' => $a->combo_id,
                        'combo_name' => $comboName,
                        'offer_label' => $offerLabel,
                        'has_freebie' => $hasFreebie,
                        'is_combo_tbd' => $isComboTbd,
                        'decide_in_salon' => $isDecideInSalon,
                        'is_decide_in_salon' => $hasDecideInSalon,
                        'has_time' => false,
                        'requested_time' => null,
                        'requested_time_24' => null,
                        'start_minutes' => null,
                        'queue_reason' => 'no_time',
                        'off_grid_staff_name' => null,
                        'is_partial_slice' => false,
                        'duration' => $totalDuration,
                        'price' => (float) $a->price,
                        'status' => $a->status,
                        'branch' => $a->branch,
                        'booking_date' => $bookingDate,
                        'staff_id' => $a->staff_id,
                        'notes' => $a->notes,
                    ];

                    return;
                }

                // Case 2: Timed booking — inspect every rendered slice against active branch columns
                $slices = $this->appointmentStaffSlices($a);
                $missingSlices = [];
                foreach ($slices as $slice) {
                    $sliceStaffId = !empty($slice['staff_id']) ? (int) $slice['staff_id'] : null;
                    if ($sliceStaffId === null || !isset($visibleStaffSet[$sliceStaffId])) {
                        $missingSlices[] = $slice;
                    }
                }

                if (empty($missingSlices)) {
                    return;
                }

                // If ALL slices of this timed booking are unassigned / off-grid, render one clean combined card
                if (count($missingSlices) === count($slices)) {
                    $startCarbon = $a->appointment_datetime
                        ? Carbon::parse($a->appointment_datetime)
                        : ($slices[0]['start'] ?? Carbon::parse($bookingDate . ' ' . $a->start_time));
                    $hasAnyStaffId = !empty($a->staff_id) || collect($slices)->contains(fn ($s) => !empty($s['staff_id']));
                    $queueReason = $hasAnyStaffId ? 'off_grid_staff' : 'unassigned';

                    $items[] = [
                        'id' => $a->id,
                        'appointment_service_id' => null,
                        'client_package_id' => $singleUndecidedPkgId,
                        'customer_name' => $a->customer_name ?: 'Walk-in',
                        'phone' => $a->phone,
                        'service_name' => $displayServiceName,
                        'service_count' => max(1, $activeLines->count() + $undecidedCombos->count()),
                        'combo_id' => $a->combo_id,
                        'combo_name' => $comboName,
                        'offer_label' => $offerLabel,
                        'has_freebie' => $hasFreebie,
                        'is_combo_tbd' => $isComboTbd,
                        'decide_in_salon' => $isDecideInSalon,
                        'is_decide_in_salon' => $hasDecideInSalon,
                        'has_time' => true,
                        'requested_time' => $startCarbon->format('g:i A'),
                        'requested_time_24' => $startCarbon->format('H:i'),
                        'start_minutes' => $startCarbon->hour * 60 + $startCarbon->minute,
                        'queue_reason' => $queueReason,
                        'off_grid_staff_name' => ($queueReason === 'off_grid_staff' && $a->staff) ? $a->staff->name : null,
                        'is_partial_slice' => false,
                        'duration' => $totalDuration,
                        'price' => (float) $a->price,
                        'status' => $a->status,
                        'branch' => $a->branch,
                        'booking_date' => $bookingDate,
                        'staff_id' => $a->staff_id,
                        'notes' => $a->notes,
                    ];

                    return;
                }

                // Partially assigned multi-service booking: show only the unassigned/off-grid slice(s)
                foreach ($missingSlices as $mSlice) {
                    /** @var Carbon $mStart */
                    $mStart = $mSlice['start'];
                    $mStaffId = !empty($mSlice['staff_id']) ? (int) $mSlice['staff_id'] : null;
                    $mIsDecide = (bool) ($mSlice['is_decide_in_salon'] ?? ($mSlice['is_combo_tbd'] ?? false) || ($mSlice['decide_in_salon'] ?? false));

                    $items[] = [
                        'id' => $a->id,
                        'appointment_service_id' => $mSlice['appointment_service_id'] ?? null,
                        'client_package_id' => $mSlice['client_package_id'] ?? null,
                        'customer_name' => $a->customer_name ?: 'Walk-in',
                        'phone' => $a->phone,
                        'service_name' => $mSlice['service_name'] ?: $displayServiceName,
                        'service_count' => 1,
                        'combo_id' => $a->combo_id,
                        'combo_name' => $mSlice['combo_name'] ?? null,
                        'offer_label' => !empty($mSlice['combo_name']) ? $mSlice['combo_name'] : ($hasFreebie ? 'Service + Freebies' : null),
                        'has_freebie' => $hasFreebie,
                        'is_combo_tbd' => (bool) ($mSlice['is_combo_tbd'] ?? false),
                        'decide_in_salon' => (bool) ($mSlice['decide_in_salon'] ?? false),
                        'is_decide_in_salon' => $mIsDecide,
                        'has_time' => true,
                        'requested_time' => $mStart->format('g:i A'),
                        'requested_time_24' => $mStart->format('H:i'),
                        'start_minutes' => $mStart->hour * 60 + $mStart->minute,
                        'queue_reason' => $mStaffId ? 'off_grid_staff' : 'unassigned',
                        'off_grid_staff_name' => null,
                        'is_partial_slice' => true,
                        'duration' => max(1, (int) $mSlice['duration']),
                        'price' => (float) $a->price,
                        'status' => $a->status,
                        'branch' => $a->branch,
                        'booking_date' => $bookingDate,
                        'staff_id' => $mStaffId,
                        'notes' => $a->notes,
                    ];
                }
            });

        // Order timed unassigned cards chronologically first, then untimed bookings newest-first
        usort($items, static function (array $x, array $y): int {
            $xHasTime = !empty($x['has_time']);
            $yHasTime = !empty($y['has_time']);
            if ($xHasTime !== $yHasTime) {
                return $xHasTime ? -1 : 1;
            }
            if ($xHasTime && $yHasTime) {
                $cmp = ((int) ($x['start_minutes'] ?? 0)) <=> ((int) ($y['start_minutes'] ?? 0));
                if ($cmp !== 0) {
                    return $cmp;
                }
            }

            return ((int) $y['id']) <=> ((int) $x['id']);
        });

        return $items;
    }

    /**
     * Status colors used consistently across the calendar UI.
     */
    private function statusColors(): array
    {
        return [
            'pending'     => '#c9a66b',
            'arrived'     => '#b98ea3',
            'in_progress' => '#c97b4a',
            'completed'   => '#8ea88a',
            'no_show'     => '#8a7d76',
            'cancelled'   => '#a8524a',
        ];
    }

    /**
     * Determine whether a staff member is off on a given date/time, and why.
     * Enforces legacy availability_status/off_from/off_to, StaffTimeOff records,
     * weekly_off days, and active ShiftPattern / ShiftBlock schedules.
     */
    private function staffOffInfo(Staff $staff, Carbon $date, ?int $duration = null, bool $enforceShiftHours = false): array
    {
        return $this->conflictValidator()->staffOffInfo($staff, $date, $duration, $enforceShiftHours);
    }

    /**
     * Bulk-load upsell totals/staff names for a set of appointment ids, keyed
     * by appointment_id, so calendar cards can show the upsell distinction
     * without an extra query per appointment.
     */
    private function upsellSummaries($appointmentIds)
    {
        return AppointmentUpsell::whereIn('appointment_id', $appointmentIds)
            ->with('staff')
            ->get()
            ->groupBy('appointment_id')
            ->map(fn($lines) => [
                'total' => (float) $lines->sum('amount'),
                'staff_names' => $lines->map(fn($u) => optional($u->staff)->name)->filter()->unique()->implode(', '),
            ]);
    }

    /**
     * The calendar no longer offers an "All Locations" option - every view
     * is strictly scoped to one branch to prevent cross-branch booking
     * errors, so this always resolves to a concrete branch and never to
     * null/empty, even if a request omits the param entirely.
     */
    private function resolveBranch(Request $request): string
    {
        return Customer::normalizeBranch($request->input('branch')) ?? 'old_airport';
    }

    private function filteredAppointmentQuery(Request $request)
    {
        // Cancelled/no-show bookings no longer occupy a slot, so the
        // calendar (month/week/day) shouldn't render them at all - once a
        // booking is marked either, it drops off the timeline and the slot
        // is immediately free for a new booking. Unscheduled bookings
        // (start_time is null) live in the Unscheduled Queue sidebar instead.
        $query = Appointment::query()
            ->whereNotIn('status', ['cancelled', 'no_show'])
            ->whereNotNull('start_time');

        $query->whereIn('branch', Customer::branchMatchValues($this->resolveBranch($request)));
        if ($request->filled('staff_id'))     $query->where('staff_id', $request->staff_id);
        if ($request->filled('service_name')) $query->where('service_name', 'like', '%' . $request->service_name . '%');
        if ($request->filled('agent_id'))     $query->where('booking_agent_id', $request->agent_id);

        return $query;
    }

    /**
     * Per-staff time slices actually being performed for this appointment -
     * one entry per AppointmentService line's own staff/start/duration, so
     * a combo split across several team members renders as separate blocks
     * in each of their calendar columns instead of one block glued to
     * whichever staff the appointment itself was booked under. Falls back
     * to a single synthetic slice from the appointment's own fields when it
     * has no line items yet (e.g. a bare "Decide in Salon" hold).
     */
    private function appointmentStaffSlices(Appointment $appointment): array
    {
        $lines = $appointment->appointmentServices
            ->where('is_pending', false)
            ->sortBy(fn (AppointmentService $s) => sprintf(
                '%05d_%015d_%010d',
                (int) ($s->sort_order ?? 0),
                $s->start_time ? $s->start_time->getTimestamp() : 0,
                (int) $s->id
            ))
            ->values();
        $parentComboName = $appointment->display_combo_name;
        $undecidedCombos = $appointment->undecidedComboPackages();

        if ($lines->isEmpty() && $undecidedCombos->count() <= 1) {
            $singlePkg = $undecidedCombos->first();
            $isCombo = $singlePkg !== null || !empty($parentComboName);
            $rawSvc = trim((string) $appointment->service_name);
            $isTbd = $singlePkg !== null
                || ($isCombo && in_array(strtolower($rawSvc), BookingConflictValidator::PLACEHOLDER_SERVICE_NAMES, true));
            $isDecide = !$isCombo && ((bool) $appointment->decide_in_salon || strtolower($rawSvc) === 'decide in salon');

            $resolvedStart = ($singlePkg && $singlePkg->hold_start_time)
                ? Carbon::parse($singlePkg->hold_start_time)
                : Carbon::parse($appointment->appointment_datetime);
            $resolvedDuration = $singlePkg
                ? (int) ($singlePkg->hold_duration ?: ($appointment->hold_duration ?: ($singlePkg->combo?->effective_duration ?? 60)))
                : ($isTbd
                    ? (int) ($appointment->hold_duration ?: ($appointment->combo?->effective_duration ?? 60))
                    : ($isDecide
                        ? $appointment->effective_hold_duration
                        : $this->totalServiceDuration(explode(',', (string) $appointment->service_name))));
            $resolvedStaffId = ($singlePkg && $singlePkg->hold_staff_id)
                ? (int) $singlePkg->hold_staff_id
                : ($appointment->staff_id ? (int) $appointment->staff_id : null);

            return [[
                'appointment_service_id' => null,
                'client_package_id' => $singlePkg ? (int) $singlePkg->id : null,
                'staff_id' => $resolvedStaffId,
                'start' => $resolvedStart,
                'duration' => max(1, $resolvedDuration),
                'sort_order' => 0,
                'is_parallel' => false,
                'slice_index' => 0,
                'slice_count' => 1,
                'is_split_booking' => false,
                'show_price_badge' => true,
                'service_name' => ($isTbd || $isDecide) ? 'Decide in Salon' : $appointment->service_name,
                'combo_name' => $singlePkg ? $singlePkg->combo_name : $parentComboName,
                'is_custom_combo' => $singlePkg ? (bool) $singlePkg->is_custom_combo : (bool) $appointment->is_custom_combo,
                'is_combo_tbd' => $isTbd,
                'decide_in_salon' => $isDecide,
                'is_decide_in_salon' => ($isTbd || $isDecide),
                'is_overtime' => (bool) $appointment->is_overtime,
                'overtime_minutes' => (int) ($appointment->overtime_minutes ?? 0),
            ]];
        }

        $anyLineHasExplicitStaff = $lines->contains(fn ($l) => !empty($l->staff_id));
        $hasClientPackages = $appointment->relationLoaded('clientPackages')
            ? $appointment->clientPackages->isNotEmpty()
            : $appointment->clientPackages()->exists();

        $slices = [];
        $fallbackCursor = Carbon::parse($appointment->appointment_datetime);

        foreach ($lines as $idx => $line) {
            $lineStart = $line->start_time ? Carbon::parse($line->start_time) : Carbon::parse($appointment->appointment_datetime);
            $lineDuration = max(1, (int) ($line->duration ?: 30));
            $lineEnd = $lineStart->copy()->addMinutes($lineDuration);
            if ($lineEnd->gt($fallbackCursor)) {
                $fallbackCursor = $lineEnd->copy();
            }

            $lineIsPlaceholder = in_array(
                strtolower(trim((string) $line->name)),
                BookingConflictValidator::PLACEHOLDER_SERVICE_NAMES,
                true
            );
            $lineBelongsToCombo = !empty($line->combo_name) || !empty($line->combo_id) || !empty($line->client_package_id);
            $resolvedComboName = $lineBelongsToCombo
                ? ($line->combo_name ?: $parentComboName)
                : ($hasClientPackages ? null : $parentComboName);

            $slices[] = [
                'appointment_service_id' => (int) $line->id,
                'client_package_id' => $line->client_package_id ? (int) $line->client_package_id : null,
                'staff_id' => $anyLineHasExplicitStaff ? ($line->staff_id ? (int) $line->staff_id : null) : ($line->staff_id ? (int) $line->staff_id : ($appointment->staff_id ? (int) $appointment->staff_id : null)),
                'start' => $lineStart,
                'duration' => $lineDuration,
                'sort_order' => (int) ($line->sort_order ?? $idx),
                'is_parallel' => (bool) $line->is_parallel,
                'service_name' => $lineIsPlaceholder ? 'Decide in Salon' : $line->name,
                'combo_name' => $resolvedComboName,
                'is_custom_combo' => (bool) $appointment->is_custom_combo,
                'is_combo_extra' => (bool) $line->is_combo_extra,
                'is_freebie_redemption' => (bool) $line->is_freebie_redemption,
                'freebie_package_id' => $line->freebie_package_id,
                'is_combo_tbd' => $lineIsPlaceholder && $lineBelongsToCombo,
                'decide_in_salon' => $lineIsPlaceholder && !$lineBelongsToCombo,
                'is_decide_in_salon' => $lineIsPlaceholder,
                'is_overtime' => (bool) $line->is_overtime,
                'overtime_minutes' => (int) ($line->overtime_minutes ?? 0),
            ];
        }

        // Emit one independently draggable slice per undecided ("Decide in Salon") Combo package
        foreach ($undecidedCombos as $pkgIdx => $pkg) {
            $pkgStart = $pkg->hold_start_time ? Carbon::parse($pkg->hold_start_time) : $fallbackCursor->copy();
            $pkgDuration = max(1, (int) ($pkg->hold_duration ?: ($pkg->combo?->effective_duration ?? 60)));
            $pkgStaffId = $pkg->hold_staff_id
                ? (int) $pkg->hold_staff_id
                : ($appointment->staff_id ? (int) $appointment->staff_id : null);
            $fallbackCursor = $pkgStart->copy()->addMinutes($pkgDuration);

            $slices[] = [
                'appointment_service_id' => null,
                'client_package_id' => (int) $pkg->id,
                'staff_id' => $pkgStaffId,
                'start' => $pkgStart,
                'duration' => $pkgDuration,
                'sort_order' => $lines->count() + $pkgIdx,
                'is_parallel' => false,
                'service_name' => 'Decide in Salon',
                'combo_name' => $pkg->combo_name,
                'is_custom_combo' => (bool) $pkg->is_custom_combo,
                'is_combo_extra' => false,
                'is_freebie_redemption' => false,
                'freebie_package_id' => null,
                'is_combo_tbd' => true,
                'decide_in_salon' => false,
                'is_decide_in_salon' => true,
                'is_overtime' => false,
                'overtime_minutes' => 0,
            ];
        }

        $sliceCount = count($slices);
        $distinctStaffCount = collect($slices)->pluck('staff_id')->filter()->unique()->count();
        $isSplitBooking = $sliceCount > 1 || $distinctStaffCount > 1;

        foreach ($slices as $i => &$slice) {
            $slice['slice_index'] = $i;
            $slice['slice_count'] = $sliceCount;
            $slice['is_split_booking'] = $isSplitBooking;
            $slice['show_price_badge'] = ($i === 0);
        }
        unset($slice);

        return $slices;
    }

    public function calendarData(Request $request)
    {
        $view = in_array($request->view, ['week', '3day', 'month']) ? $request->view : 'day';
        $anchor = $request->date ? Carbon::parse($request->date)->startOfDay() : now()->startOfDay();
        $branch = $this->resolveBranch($request);

        if ($view === 'month') {
            $rangeStart = $anchor->copy()->startOfMonth()->startOfWeek(Carbon::SUNDAY);
            $rangeEnd = $anchor->copy()->endOfMonth()->endOfWeek(Carbon::SATURDAY)->endOfDay();
        } elseif ($view === 'week') {
            $rangeStart = $anchor->copy()->startOfWeek(Carbon::MONDAY);
            $rangeEnd = $rangeStart->copy()->endOfWeek(Carbon::SUNDAY)->endOfDay();
        } elseif ($view === '3day') {
            $rangeStart = $anchor->copy();
            $rangeEnd = $rangeStart->copy()->addDays(2)->endOfDay();
        } else {
            $rangeStart = $anchor->copy()->startOfDay();
            $rangeEnd = $anchor->copy()->endOfDay();
        }

        $branchMatchValues = Customer::branchMatchValues($branch);

        $bookedStaffIdsOnDate = Appointment::query()
            ->whereNotIn('status', ['cancelled', 'no_show'])
            ->whereNotNull('start_time')
            ->whereIn('branch', $branchMatchValues)
            ->whereBetween('appointment_datetime', [$rangeStart, $rangeEnd])
            ->pluck('staff_id')
            ->merge(
                AppointmentService::query()
                    ->where('is_pending', false)
                    ->whereHas('appointment', function ($q) use ($branchMatchValues, $rangeStart, $rangeEnd) {
                        $q->whereNotIn('status', ['cancelled', 'no_show'])
                            ->whereNotNull('start_time')
                            ->whereIn('branch', $branchMatchValues)
                            ->whereBetween('appointment_datetime', [$rangeStart, $rangeEnd]);
                    })
                    ->pluck('staff_id')
            )
            ->merge(
                \Illuminate\Support\Facades\Schema::hasColumn('client_packages', 'hold_staff_id')
                    ? ClientPackage::query()
                        ->whereNotNull('hold_staff_id')
                        ->where('status', '!=', 'cancelled')
                        ->whereHas('appointment', function ($q) use ($branchMatchValues, $rangeStart, $rangeEnd) {
                            $q->whereNotIn('status', ['cancelled', 'no_show'])
                                ->whereNotNull('start_time')
                                ->whereIn('branch', $branchMatchValues)
                                ->whereBetween('appointment_datetime', [$rangeStart, $rangeEnd]);
                        })
                        ->pluck('hold_staff_id')
                    : collect()
            )
            ->filter()
            ->unique()
            ->values();

        $staffQuery = Staff::select('id', 'name', 'branch', 'is_remote', 'working_hours', 'weekly_off', 'availability_status', 'off_from', 'off_to', 'profile_picture', 'bookable', 'start_date', 'end_date', 'user_id')
            ->with([
                'services:id,name',
                'shiftPatterns.blocks',
                'timeOffs',
                'leaves' => fn ($q) => $q->approved(),
                'attendances' => fn ($q) => $q
                    ->whereDate('attendance_date', '>=', $rangeStart->copy()->timezone('Asia/Qatar')->toDateString())
                    ->whereDate('attendance_date', '<=', $rangeEnd->copy()->timezone('Asia/Qatar')->toDateString()),
            ])
            ->where(function ($q) use ($bookedStaffIdsOnDate) {
                $q->active();
                if ($bookedStaffIdsOnDate->isNotEmpty()) {
                    $q->orWhereIn('id', $bookedStaffIdsOnDate);
                }
            })
            ->where(function ($q) {
                $q->where('is_remote', false)->orWhereNull('is_remote');
            })
            ->whereDoesntHave('user', function ($uq) {
                $uq->whereRaw("LOWER(TRIM(COALESCE(role, ''))) = 'agent'");
            })
            ->orderBy('name');

        if ($request->filled('staff_id') && !$request->boolean('all_branch_staff')) {
            $staffQuery->where('id', $request->staff_id);
        }

        $staffQuery->where(function ($q) use ($branch) {
            $q->where('branch', $branch)->orWhere('branch', 'both');
        });

        $staffs = $staffQuery->get();

        $palette = ['#1abc9c', '#3498db', '#9b59b6', '#e67e22', '#e74c3c', '#16a085', '#2ecc71', '#8e44ad'];
        $staffColors = [];
        foreach ($staffs as $i => $staff) {
            $staffColors[$staff->id] = $palette[$i % count($palette)];
        }

        $staffPayload = $staffs->map(fn($s) => [
            'id' => $s->id,
            'name' => $s->name,
            'branch' => $s->branch ?: 'both',
            'color' => $staffColors[$s->id],
            'profile_picture' => $s->profile_picture
                ? asset(str_replace('\\', '/', $s->profile_picture))
                : asset('design/sneat-admin-template/assets/img/avatars/1.png'),
            'skills' => $s->services->pluck('name')->values(),
            'skill_ids' => $s->services->pluck('id')->map(fn ($id) => (int) $id)->values(),
            'shift_windows' => $this->conflictValidator()->staffShiftWindowsForDate($s, $anchor),
        ]);

        $renderedStaffIds = $staffs->pluck('id')->map(fn ($id) => (int) $id)->all();
        $renderedStaffSet = array_flip($renderedStaffIds);
        $queueVisibleStaffIds = ($request->filled('staff_id') && !$request->boolean('all_branch_staff'))
            ? $this->activeBranchCalendarStaffIds($branch, $anchor->copy()->startOfDay(), $anchor->copy()->endOfDay())
            : $renderedStaffIds;

        $pendingTimeBookings = $this->pendingTimeBookingsForDate($request, $anchor, $queueVisibleStaffIds);

        if ($view === 'month') {
            $monthStart = $anchor->copy()->startOfMonth()->startOfWeek(Carbon::SUNDAY);
            $monthEnd = $anchor->copy()->endOfMonth()->endOfWeek(Carbon::SATURDAY);
            $currentMonth = $anchor->month;
            $todayQatar = now('Asia/Qatar')->startOfDay();

            $days = [];
            for ($d = $monthStart->copy(); $d->lte($monthEnd); $d->addDay()) {
                $days[] = [
                    'date' => $d->format('Y-m-d'),
                    'day_num' => $d->format('j'),
                    'is_today' => $d->isSameDay($todayQatar),
                    'is_past' => $d->lt($todayQatar),
                    'in_month' => $d->month === $currentMonth,
                ];
            }

            $appointments = $this->filteredAppointmentQuery($request)
                ->whereBetween('appointment_datetime', [$monthStart, $monthEnd->copy()->endOfDay()])
                ->with(['clientPackages.combo', 'clientPackages.services', 'appointmentServices', 'combo'])
                ->orderBy('appointment_datetime')
                ->get()
                ->groupBy(fn($a) => Carbon::parse($a->appointment_datetime)->format('Y-m-d'))
                ->map(fn($list) => $list->map(fn($a) => [
                    'id' => $a->id,
                    'time' => Carbon::parse($a->appointment_datetime)->format('g:i A'),
                    'customer_name' => $a->customer_name,
                    'service_name' => ($a->is_combo_tbd && $a->appointmentServices->where('is_pending', false)->isEmpty()) ? 'Decide in Salon' : ($a->decide_in_salon ? 'Decide in Salon' : $a->service_name),
                    'combo_id' => $a->combo_id,
                    'combo_name' => $a->display_combo_name,
                    'is_combo_tbd' => $a->is_combo_tbd,
                    'decide_in_salon' => (bool) $a->decide_in_salon,
                    'is_decide_in_salon' => $a->hasDecideInSalon(),
                    'status' => $a->status,
                    'staff_id' => $a->staff_id,
                    'is_overtime' => (bool) $a->is_overtime,
                    'overtime_minutes' => (int) ($a->overtime_minutes ?? 0),
                ])->values());

            return response()->json([
                'view' => 'month',
                'month_label' => $anchor->format('F Y'),
                'anchor' => $anchor->format('Y-m-d'),
                'days' => $days,
                'status_colors' => $this->statusColors(),
                'appointments' => $appointments,
                'pending_time_bookings' => $pendingTimeBookings,
                'pendingTimeBookings' => $pendingTimeBookings,
            ]);
        }

        if ($view === 'week' || $view === '3day') {
            if ($view === 'week') {
                $weekStart = $anchor->copy()->startOfWeek(Carbon::MONDAY);
                $weekEnd = $weekStart->copy()->endOfWeek(Carbon::SUNDAY);
            } else {
                $weekStart = $anchor->copy();
                $weekEnd = $weekStart->copy()->addDays(2);
            }

            $days = [];
            for ($d = $weekStart->copy(); $d->lte($weekEnd); $d->addDay()) {
                $days[] = [
                    'date'     => $d->format('Y-m-d'),
                    'label'    => $d->format('D'),
                    'day_num'  => $d->format('j'),
                    'is_today' => $d->isSameDay(now()),
                ];
            }

            $weekAppointments = $this->filteredAppointmentQuery($request)
                ->where(function ($q) use ($weekStart, $weekEnd) {
                    $q->whereBetween('appointment_datetime', [$weekStart, $weekEnd->copy()->endOfDay()])
                        ->orWhereHas('clientPackages', function ($pq) use ($weekStart, $weekEnd) {
                            $pq->where('status', '!=', 'cancelled')
                                ->whereBetween('hold_start_time', [$weekStart, $weekEnd->copy()->endOfDay()]);
                        });
                })
                ->orderBy('appointment_datetime')
                ->with(['appointmentServices', 'clientPackages.combo', 'clientPackages.services', 'combo'])
                ->get();
            $weekUpsellSummaries = $this->upsellSummaries($weekAppointments->pluck('id'));

            // Flatten each appointment into its own per-staff slices first -
            // same reasoning as the day view - so a combo split across
            // several team members shows up in each of their day cells
            // instead of only the appointment's own booked staff.
            $weekSlices = $weekAppointments->flatMap(fn($a) => collect($this->appointmentStaffSlices($a))
                ->filter(fn($slice) => !empty($slice['staff_id']) && isset($renderedStaffSet[(int) $slice['staff_id']]))
                ->map(fn($slice) => (object) [
                    'appointment' => $a,
                    'appointment_service_id' => $slice['appointment_service_id'] ?? null,
                    'client_package_id' => $slice['client_package_id'] ?? null,
                    'staff_id' => $slice['staff_id'],
                    'start' => $slice['start'],
                    'duration' => $slice['duration'],
                    'sort_order' => $slice['sort_order'] ?? 0,
                    'is_parallel' => (bool) ($slice['is_parallel'] ?? false),
                    'slice_index' => $slice['slice_index'] ?? 0,
                    'slice_count' => $slice['slice_count'] ?? 1,
                    'is_split_booking' => (bool) ($slice['is_split_booking'] ?? false),
                    'show_price_badge' => (bool) ($slice['show_price_badge'] ?? true),
                    'service_name' => $slice['service_name'],
                    'combo_name' => array_key_exists('combo_name', $slice) ? $slice['combo_name'] : $a->display_combo_name,
                    'is_custom_combo' => (bool) ($slice['is_custom_combo'] ?? $a->is_custom_combo),
                    'is_combo_extra' => (bool) ($slice['is_combo_extra'] ?? false),
                    'is_combo_tbd' => (bool) ($slice['is_combo_tbd'] ?? false),
                    'decide_in_salon' => (bool) ($slice['decide_in_salon'] ?? false),
                    'is_decide_in_salon' => (bool) ($slice['is_decide_in_salon'] ?? (($slice['is_combo_tbd'] ?? false) || ($slice['decide_in_salon'] ?? false))),
                    'is_overtime' => (bool) ($slice['is_overtime'] ?? $a->is_overtime),
                    'overtime_minutes' => (int) ($slice['overtime_minutes'] ?? $a->overtime_minutes ?? 0),
                ]));

            $appointments = $weekSlices
                ->groupBy([fn($s) => $s->staff_id, fn($s) => $s->start->format('Y-m-d')])
                ->map(fn($byDate) => $byDate->map(fn($list) => $list->map(function ($s) use ($weekUpsellSummaries) {
                    $a = $s->appointment;
                    $upsell = $weekUpsellSummaries->get($a->id);

                    return [
                        'id'            => $a->id,
                        'appointment_service_id' => $s->appointment_service_id,
                        'client_package_id' => $s->client_package_id,
                        'time'          => $s->start->format('g:i A'),
                        'duration'      => $s->duration,
                        'start_minutes' => $s->start->hour * 60 + $s->start->minute,
                        'sort_order'    => $s->sort_order,
                        'is_parallel'   => $s->is_parallel,
                        'slice_index'   => $s->slice_index,
                        'slice_count'   => $s->slice_count,
                        'is_split_booking' => $s->is_split_booking,
                        'show_price_badge' => $s->show_price_badge,
                        'customer_name' => $a->customer_name,
                        'service_name'  => $s->service_name,
                        'combo_id'      => $a->combo_id,
                        'combo_name'    => $s->combo_name,
                        'is_custom_combo' => (bool) $s->is_custom_combo,
                        'is_combo_extra'  => (bool) $s->is_combo_extra,
                        'is_combo_tbd'  => $s->is_combo_tbd,
                        'decide_in_salon' => (bool) $s->decide_in_salon,
                        'is_decide_in_salon' => (bool) $s->is_decide_in_salon,
                        'status'        => $a->status,
                        'price'         => $s->show_price_badge ? $a->price : null,
                        'booking_total' => (float) $a->price,
                        'has_upsell'    => (bool) $upsell,
                        'upsell_total'  => $upsell['total'] ?? 0,
                        'is_overtime'   => (bool) $s->is_overtime,
                        'overtime_minutes' => (int) $s->overtime_minutes,
                    ];
                })->values()));

            $off = [];
            foreach ($staffs as $staff) {
                foreach ($days as $day) {
                    $info = $this->staffOffInfo($staff, Carbon::parse($day['date']));
                    if ($info['off']) {
                        $off[$staff->id][$day['date']] = $info['reason'];
                    }
                }
            }

            $blocks = \App\Models\StaffBlock::whereIn('staff_id', $staffs->pluck('id'))
                ->whereBetween('date', [$weekStart->toDateString(), $weekEnd->toDateString()])
                ->get()
                ->groupBy([fn($b) => $b->staff_id, fn($b) => $b->date->format('Y-m-d')])
                ->map(fn($byDate) => $byDate->map(fn($list) => $list->map(fn($b) => [
                    'id' => $b->id,
                    'start' => substr($b->start_time, 0, 5),
                    'end' => substr($b->end_time, 0, 5),
                    'reason' => $b->reason ?: 'Blocked',
                ])->values()));

            return response()->json([
                'view'           => $view,
                'week_start'     => $weekStart->format('Y-m-d'),
                'week_end'       => $weekEnd->format('Y-m-d'),
                'days'           => $days,
                'status_colors'  => $this->statusColors(),
                'staffs'         => $staffPayload,
                'appointments'   => $appointments,
                'off'            => $off,
                'blocks'         => $blocks,
                'pending_time_bookings' => $pendingTimeBookings,
                'pendingTimeBookings'   => $pendingTimeBookings,
            ]);
        }

        // ---- DAY VIEW ----
        $workingHours = $this->branchWorkingHours($branch, $anchor);
        $uiStart = Carbon::createFromFormat('H:i', $workingHours['start']);
        [$uiStartH, $uiStartM] = array_map('intval', explode(':', $workingHours['start']));
        [$branchEndH, $branchEndM] = array_map('intval', explode(':', $workingHours['end']));
        $uiStartMinutes = $uiStartH * 60 + $uiStartM;
        $uiEndMinutes = max(22 * 60, $branchEndH * 60 + $branchEndM);

        $dayAppointments = $this->filteredAppointmentQuery($request)
            ->where(function ($q) use ($anchor) {
                $q->whereDate('appointment_datetime', $anchor->toDateString())
                    ->orWhereHas('clientPackages', function ($pq) use ($anchor) {
                        $pq->where('status', '!=', 'cancelled')
                            ->whereDate('hold_start_time', $anchor->toDateString());
                    });
            })
            ->with(['appointmentServices', 'clientPackages.combo', 'clientPackages.services', 'combo'])
            ->get();
        $upsellSummaries = $this->upsellSummaries($dayAppointments->pluck('id'));

        $appointments = [];
        $maxRenderedEndMinutes = $uiEndMinutes;
        $dayAppointments->each(function ($a) use (&$appointments, &$maxRenderedEndMinutes, $upsellSummaries, $renderedStaffSet, $anchor) {
                $upsell = $upsellSummaries->get($a->id);

                // A combo split across several team members produces one
                // slice per staff here, so each gets their own block on
                // their own column instead of everything piling onto
                // whichever staff the appointment itself was booked under.
                foreach ($this->appointmentStaffSlices($a) as $slice) {
                    $sliceStaffId = !empty($slice['staff_id']) ? (int) $slice['staff_id'] : null;
                    if ($sliceStaffId === null || !isset($renderedStaffSet[$sliceStaffId])) {
                        // Unassigned or off-grid slices are surfaced in the Unscheduled (Today) queue instead.
                        continue;
                    }
                    $start = $slice['start'];
                    if (!$start->isSameDay($anchor)) {
                        continue;
                    }
                    $duration = max(1, (int) $slice['duration']);
                    $end = $start->copy()->addMinutes($duration);
                    $startMinutes = $start->hour * 60 + $start->minute;
                    $endMinutes = $startMinutes + $duration;
                    if ($endMinutes > $maxRenderedEndMinutes) {
                        $maxRenderedEndMinutes = $endMinutes;
                    }

                    $appointments[$sliceStaffId][] = [
                        'id'            => $a->id,
                        'appointment_service_id' => $slice['appointment_service_id'] ?? null,
                        'client_package_id' => $slice['client_package_id'] ?? null,
                        'start'         => $start->format('H:i'),
                        'end'           => $end->format('H:i'),
                        'duration'      => $duration,
                        'start_minutes' => $startMinutes,
                        'end_minutes'   => $endMinutes,
                        'sort_order'    => $slice['sort_order'] ?? 0,
                        'is_parallel'   => (bool) ($slice['is_parallel'] ?? false),
                        'slice_index'   => $slice['slice_index'] ?? 0,
                        'slice_count'   => $slice['slice_count'] ?? 1,
                        'is_split_booking' => (bool) ($slice['is_split_booking'] ?? false),
                        'show_price_badge' => (bool) ($slice['show_price_badge'] ?? true),
                        'service_name'  => $slice['service_name'],
                        'combo_id'      => $a->combo_id,
                        'combo_name'    => array_key_exists('combo_name', $slice) ? $slice['combo_name'] : $a->display_combo_name,
                        'is_custom_combo' => (bool) ($slice['is_custom_combo'] ?? $a->is_custom_combo),
                        'is_combo_extra'  => (bool) ($slice['is_combo_extra'] ?? false),
                        'is_combo_tbd'  => (bool) ($slice['is_combo_tbd'] ?? false),
                        'decide_in_salon' => (bool) ($slice['decide_in_salon'] ?? false),
                        'is_decide_in_salon' => (bool) ($slice['is_decide_in_salon'] ?? (($slice['is_combo_tbd'] ?? false) || ($slice['decide_in_salon'] ?? false))),
                        'status'        => $a->status,
                        'customer_name' => $a->customer_name,
                        'phone'         => $a->phone,
                        'price'         => ($slice['show_price_badge'] ?? true) ? $a->price : null,
                        'booking_total' => (float) $a->price,
                        'has_upsell'    => (bool) $upsell,
                        'upsell_total'  => $upsell['total'] ?? 0,
                        'upsell_staff_names' => $upsell['staff_names'] ?? '',
                        'is_overtime'   => (bool) ($slice['is_overtime'] ?? $a->is_overtime),
                        'overtime_minutes' => (int) ($slice['overtime_minutes'] ?? $a->overtime_minutes ?? 0),
                    ];
                }
            });

        if ($maxRenderedEndMinutes > $uiEndMinutes) {
            $uiEndMinutes = min(23 * 60 + 30, (int) ceil($maxRenderedEndMinutes / 30) * 30);
        }

        $slots = [];
        for ($m = $uiStartMinutes; $m <= $uiEndMinutes; $m += 30) {
            $slots[] = sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
        }

        $offInfo = [];
        $absentStaffIds = [];
        foreach ($staffs as $staff) {
            $info = $this->staffOffInfo($staff, $anchor);
            if ($info['off']) {
                $offInfo[$staff->id] = $info['reason'];
                if (($info['kind'] ?? null) === 'absent') {
                    $absentStaffIds[] = (int) $staff->id;
                }
            }
        }

        $blocks = [];
        \App\Models\StaffBlock::whereIn('staff_id', $staffs->pluck('id'))
            ->whereDate('date', $anchor->toDateString())
            ->get()
            ->each(function ($b) use (&$blocks) {
                $blocks[$b->staff_id][] = [
                    'id' => $b->id,
                    'start' => substr($b->start_time, 0, 5),
                    'end' => substr($b->end_time, 0, 5),
                    'start_minutes' => (int) substr($b->start_time, 0, 2) * 60 + (int) substr($b->start_time, 3, 2),
                    'end_minutes' => (int) substr($b->end_time, 0, 2) * 60 + (int) substr($b->end_time, 3, 2),
                    'reason' => $b->reason ?: 'Blocked',
                ];
            });

        return response()->json([
            'view'          => 'day',
            'date'          => $anchor->format('Y-m-d'),
            'is_today'      => $anchor->isSameDay(now()),
            'working_hours' => $workingHours,
            'ui_start'      => $uiStart->format('H:i'),
            'time_slots'    => $slots,
            'appointments'  => $appointments,
            'status_colors' => $this->statusColors(),
            'staff_colors'  => $staffColors,
            'off'           => $offInfo,
            'absent_staff_ids' => $absentStaffIds,
            'staffs'        => $staffPayload,
            'blocks'        => $blocks,
            'pending_time_bookings' => $pendingTimeBookings,
            'pendingTimeBookings'   => $pendingTimeBookings,
        ]);
    }


    public function calendarSearch(Request $request)
    {
        $rawQuery = trim((string) $request->query('q', ''));
        if ($rawQuery === '') {
            return response()->json(['results' => []]);
        }

        $lowerQuery = mb_strtolower($rawQuery);
        $likeQuery = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $lowerQuery) . '%';

        $digits = preg_replace('/\D/', '', $rawQuery) ?? '';
        $localDigits = $digits;
        if (str_starts_with($localDigits, '00974') && strlen($localDigits) > 5) {
            $localDigits = substr($localDigits, 5);
        } elseif (str_starts_with($localDigits, '974') && strlen($localDigits) > 8) {
            $localDigits = substr($localDigits, 3);
        }

        $idCandidate = ltrim($rawQuery, '# ');
        $numericId = ctype_digit($idCandidate) ? (int) $idCandidate : null;

        $query = Appointment::query()
            ->with([
                'customer:id,name,phone',
                'staff:id,name',
                'combo:id,name,default_duration',
                'appointmentServices.staff:id,name',
                'clientPackages.combo:id,name,default_duration',
                'clientPackages.services',
                'clientPackages.holdStaff:id,name',
            ])
            ->where(function ($outer) use ($likeQuery, $digits, $localDigits, $numericId) {
                // 1. Client name (case-insensitive partial match)
                $outer->whereRaw('LOWER(COALESCE(customer_name, \'\')) LIKE ?', [$likeQuery])
                    ->orWhereHas('customer', function ($cq) use ($likeQuery) {
                        $cq->whereRaw('LOWER(COALESCE(name, \'\')) LIKE ?', [$likeQuery]);
                    });

                // 2. Client phone (digit-normalized partial match, ignoring spaces, hyphens, +974)
                if ($digits !== '') {
                    $normalizedPhoneExpr = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(phone, ''), '+', ''), ' ', ''), '-', ''), '(', ''), ')', '')";
                    $outer->orWhereRaw("{$normalizedPhoneExpr} LIKE ?", ['%' . $digits . '%']);
                    if ($localDigits !== '' && $localDigits !== $digits) {
                        $outer->orWhereRaw("{$normalizedPhoneExpr} LIKE ?", ['%' . $localDigits . '%']);
                    }
                    $outer->orWhereHas('customer', function ($cq) use ($normalizedPhoneExpr, $digits, $localDigits) {
                        $cq->whereRaw("{$normalizedPhoneExpr} LIKE ?", ['%' . $digits . '%']);
                        if ($localDigits !== '' && $localDigits !== $digits) {
                            $cq->orWhereRaw("{$normalizedPhoneExpr} LIKE ?", ['%' . $localDigits . '%']);
                        }
                    });
                }

                // 3. Secondary match: Booking ID
                if ($numericId !== null && $numericId > 0) {
                    $outer->orWhere('id', $numericId);
                }

                // 4. Secondary match: Service name / Combo name
                $outer->orWhereRaw('LOWER(COALESCE(service_name, \'\')) LIKE ?', [$likeQuery])
                    ->orWhereRaw('LOWER(COALESCE(combo_name, \'\')) LIKE ?', [$likeQuery])
                    ->orWhereHas('appointmentServices', function ($sq) use ($likeQuery) {
                        $sq->whereRaw('LOWER(COALESCE(name, \'\')) LIKE ?', [$likeQuery]);
                    });
            });

        $todayStr = now('Asia/Qatar')->toDateString();

        // Pull bounded candidate pool and rank cleanly:
        // Active upcoming/today chronologically first -> active recent past -> cancelled/no_show last
        $candidates = $query
            ->orderByDesc('appointment_datetime')
            ->orderByDesc('id')
            ->limit(80)
            ->get();

        $ranked = $candidates->map(function (Appointment $a) use ($todayStr) {
            $isUnscheduled = $a->start_time === null;
            $canonicalBranch = Customer::normalizeBranch($a->branch) ?? 'old_airport';
            $branchName = self::BRANCH_LABELS[$canonicalBranch] ?? ucwords(str_replace('_', ' ', (string) $a->branch));

            $dateObj = Carbon::parse($a->booking_date ?: ($a->appointment_datetime ?: $a->created_at ?: now()));
            $dateStr = $dateObj->format('Y-m-d');

            $activeLines = $a->appointmentServices->where('is_pending', false)->values();
            $undecidedCombos = $a->undecidedComboPackages();

            $startCarbon = null;
            $endCarbon = null;
            if (!$isUnscheduled) {
                $scheduledLines = $activeLines->filter(fn (AppointmentService $l) => $l->start_time !== null);
                if ($scheduledLines->isNotEmpty()) {
                    $startCarbon = $scheduledLines->sortBy(fn ($l) => $l->start_time->getTimestamp())->first()->start_time->copy();
                    $endCarbon = $scheduledLines
                        ->map(fn ($l) => $l->end_time ?? $l->start_time->copy()->addMinutes(max(1, (int) ($l->duration ?: 30))))
                        ->sortByDesc(fn ($dt) => $dt->getTimestamp())
                        ->first();
                } else {
                    $startCarbon = $a->appointment_datetime
                        ? Carbon::parse($a->appointment_datetime)
                        : Carbon::parse($dateStr . ' ' . $a->start_time);
                    $spanMins = max(15, (int) $a->visit_span_minutes);
                    $endCarbon = $startCarbon->copy()->addMinutes($spanMins);
                }
            }

            $primaryLine = $activeLines->first(fn (AppointmentService $l) => !empty($l->staff_id));
            $primaryStaff = $primaryLine?->staff
                ?: ($undecidedCombos->first()?->holdStaff)
                ?: $a->staff;
            $primaryStaffId = $primaryStaff ? (int) $primaryStaff->id : ($a->staff_id ? (int) $a->staff_id : null);
            $primaryStaffName = $primaryStaff?->name ?: 'Unassigned';

            if ($activeLines->isNotEmpty()) {
                $groupedCounts = [];
                foreach ($activeLines as $line) {
                    $nm = trim((string) $line->name);
                    if ($nm === '') {
                        continue;
                    }
                    $groupedCounts[$nm] = ($groupedCounts[$nm] ?? 0) + 1;
                }
                $parts = [];
                foreach ($groupedCounts as $nm => $cnt) {
                    $parts[] = $cnt > 1 ? "{$cnt} × {$nm}" : $nm;
                }
                if ($undecidedCombos->isNotEmpty()) {
                    foreach ($undecidedCombos as $pkg) {
                        $parts[] = trim((string) $pkg->combo_name) . ' (Decide in Salon)';
                    }
                }
                $serviceSummary = implode(', ', $parts);
            } elseif ($a->display_combo_name) {
                $serviceSummary = $a->display_combo_name . ($a->is_combo_tbd ? ' (Decide in Salon)' : '');
            } elseif ($a->decide_in_salon) {
                $serviceSummary = 'Decide in Salon';
            } else {
                $serviceSummary = trim((string) ($a->service_name ?: 'Booking'));
            }

            $statusNorm = strtolower((string) ($a->status ?: 'pending'));
            $isInactive = in_array($statusNorm, ['cancelled', 'no_show'], true);
            $isUpcoming = !$isInactive && $dateStr >= $todayStr;
            $rankGroup = $isInactive ? 2 : ($isUpcoming ? 0 : 1);
            $sortTs = $startCarbon ? $startCarbon->getTimestamp() : $dateObj->copy()->startOfDay()->getTimestamp();

            return [
                '_rank_group' => $rankGroup,
                '_sort_ts' => $sortTs,
                'appointment_id' => (int) $a->id,
                'client_name' => $a->customer_name ?: ($a->customer?->name ?: 'Walk-in'),
                'client_phone' => $a->phone ?: ($a->customer?->phone ?: ''),
                'branch_id' => $canonicalBranch,
                'branch' => $canonicalBranch,
                'branch_name' => $branchName,
                'date' => $dateStr,
                'date_label' => $dateObj->format('D, d M Y'),
                'start_time' => $startCarbon ? $startCarbon->format('H:i') : null,
                'end_time' => $endCarbon ? $endCarbon->format('H:i') : null,
                'time_label' => $isUnscheduled
                    ? 'Unscheduled'
                    : ($startCarbon->format('g:i A') . ($endCarbon ? ' – ' . $endCarbon->format('g:i A') : '')),
                'status' => $statusNorm,
                'is_unscheduled' => $isUnscheduled,
                'in_unscheduled_queue' => $isUnscheduled || ($primaryStaffId === null),
                'primary_staff_id' => $primaryStaffId,
                'primary_staff_name' => $primaryStaffName,
                'service_summary' => $serviceSummary,
                'is_upcoming' => $isUpcoming,
            ];
        })->sort(function (array $x, array $y): int {
            if ($x['_rank_group'] !== $y['_rank_group']) {
                return $x['_rank_group'] <=> $y['_rank_group'];
            }
            if ($x['_rank_group'] === 0) {
                // Upcoming/today: chronological earliest first
                $cmp = $x['_sort_ts'] <=> $y['_sort_ts'];
                return $cmp !== 0 ? $cmp : ($x['appointment_id'] <=> $y['appointment_id']);
            }

            // Past & inactive: most recent first
            $cmp = $y['_sort_ts'] <=> $x['_sort_ts'];
            return $cmp !== 0 ? $cmp : ($y['appointment_id'] <=> $x['appointment_id']);
        })->take(18)->map(function (array $row) {
            unset($row['_rank_group'], $row['_sort_ts']);
            return $row;
        })->values();

        return response()->json([
            'query' => $rawQuery,
            'results' => $ranked,
        ]);
    }

    function branchWorkingHours(string $branch, Carbon $date): array
    {
        $isFriday = $date->isFriday();

        return match ($branch) {
            'wakrah' => $isFriday ? ['start' => '12:00', 'end' => '22:00'] : ['start' => '11:00', 'end' => '21:00'],
            default => $isFriday ? ['start' => '12:00', 'end' => '22:00'] : ['start' => '10:00', 'end' => '22:00'],
        };
    }

    /**
     * Total minutes for a set of service names, summed from the current
     * service catalog. Appointments store their services as a flat
     * "A, B, C" string on `service_name` (there's no duration/end_time
     * column on appointments itself), so every place that needs a
     * duration - conflict checks, reschedule, the calendar grid's block
     * height - must derive it the same way. Falls back to 30 minutes only
     * when nothing in the list matches the catalog (e.g. a renamed/deleted
     * service), never on a 0-minute service.
     */
    private function totalServiceDuration(array $serviceNames): int
    {
        return $this->conflictValidator()->totalServiceDuration($serviceNames);
    }

    /**
     * Names of the given services the staff member is NOT trained/assigned
     * to perform, per Services > Team members (the service_staff pivot).
     * Empty return means fully qualified. A service name that doesn't
     * match the catalog at all is treated as unverified - never skilled.
     */
    private function unskilledServices(int $staffId, array $serviceNames): array
    {
        return $this->conflictValidator()->unskilledServices($staffId, $serviceNames);
    }

    private function staffHasTimeConflict(?int $staffId, Carbon $newStart, int $newDuration, ?int $ignoreAppointmentId = null, ?int $ignoreAppointmentServiceId = null)
    {
        return $this->conflictValidator()->staffHasAnyConflict($staffId, $newStart, $newDuration, $ignoreAppointmentId, $ignoreAppointmentServiceId);
    }


    public function customerProfile($phone)
    {
        // Normalize incoming phone (supports 8-digit local, 974..., +974..., and 00974...)
        $rawDigits = preg_replace('/\D/', '', (string) $phone);
        if ($rawDigits === '') {
            return response()->json(['message' => 'No records found for this customer'], 404);
        }

        [, $exactVariants, $strippedDigits] = AdLeadEntry::buildPhoneLookupSets([$phone]);
        $phone = Customer::normalizePhoneE164($phone) ?: $rawDigits;

        $appointments = Appointment::with(['agent', 'clientPackages', 'appointmentServices'])
            ->where(function ($q) use ($exactVariants, $strippedDigits) {
                AdLeadEntry::applyPhoneCohortClause($q, $exactVariants, $strippedDigits, 'and', 'phone');
            })
            ->orderBy('appointment_datetime', 'asc')->get();

        if ($appointments->isEmpty()) {
            return response()->json(['message' => 'No records found for this customer'], 404);
        }

        $completedVisits = $appointments->where('status', 'completed')->values();
        $customerName = $appointments->first()->customer_name;
        $totalVisits = $completedVisits->count();
        $firstVisit = $completedVisits->isNotEmpty()
            ? $completedVisits->first()->appointment_datetime->format('d M Y, h:i A')
            : '—';
        $lastVisit = $completedVisits->isNotEmpty()
            ? $completedVisits->last()->appointment_datetime->format('d M Y, h:i A')
            : '—';

        $servicesTaken = collect();
        foreach ($appointments as $a) {
            $servicesTaken = $servicesTaken->merge(
                collect(explode(', ', (string) $a->service_name))
                    ->map(fn ($s) => trim((string) $s))
                    ->filter(fn ($s) => $s !== '' && !in_array(strtolower($s), ['decide in salon', 'choose in salon', 'services tbd in salon'], true))
            );
        }
        $servicesTaken = $servicesTaken->unique()->implode(', ');
        $firstCustomerId = $appointments->pluck('customer_id')->filter()->first();
        $lifetimeRevenue = $this->calculateVerifiedLifetimeRevenue(
            $firstCustomerId ? (int) $firstCustomerId : null,
            $phone
        );

        $appointmentList = $appointments->map(function ($a) {
            return [
                'appointment_datetime' => $a->appointment_datetime->format('d M Y, h:i A'),
                'service_name' => $a->is_combo_tbd ? 'Choose in Salon' : ($a->decide_in_salon ? 'Decide in Salon' : $a->service_name),
                'combo_name' => $a->display_combo_name,
                'decide_in_salon' => (bool) $a->decide_in_salon,
                'price' => number_format($a->price, 2),
                'branch' => self::BRANCH_LABELS[Customer::normalizeBranch($a->branch) ?? ''] ?? ucwords(str_replace('_', ' ', (string) $a->branch)),
                'agent' => $a->agent->name ?? '—'
            ];
        });

        $matchedCustomer = $firstCustomerId
            ? Customer::find((int) $firstCustomerId)
            : Customer::whereIn('phone', $phoneCandidates)->first();

        return response()->json([
            'customer_id' => $appointments->first()->customer_id ?: $matchedCustomer?->id,
            'customer_name' => $customerName,
            'phone' => $appointments->first()->phone, // show original format
            'total_visits' => $totalVisits,
            'first_visit' => $firstVisit,
            'last_visit' => $lastVisit,
            'services_taken' => $servicesTaken,
            'lifetime_revenue' => $lifetimeRevenue,
            'available_freebie_credits' => $matchedCustomer ? $matchedCustomer->redeemableFreebieCreditsPayload() : [],
            'appointments' => $appointmentList
        ]);
    }

    // last updated
    // public function availableStaff(Request $request)
    // {
    //     $services = $request->get('services', []);
    //     $appointmentTime = Carbon::parse($request->appointment_datetime);
    //     $branch = $request->branch;

    //     if (empty($services) || !$branch || !$appointmentTime) {
    //         return response()->json([]);
    //     }

    //     $staffs = Staff::where('availability_status', 'present')
    //         ->where(fn($q) => $q->where('branch', $branch)->orWhere('branch', 'both'))
    //         ->get()
    //         ->filter(function ($staff) use ($services, $appointmentTime) {

    //             // 🔹 Normalize staff skills and selected services
    //             $staffSkills = collect($staff->skills ?? [])
    //                 ->filter()
    //                 ->map(fn($s) => strtolower(trim($s)));

    //             $servicesCol = collect($services)
    //                 ->filter()
    //                 ->map(fn($s) => strtolower(trim($s)));

    //             if ($staffSkills->isEmpty() || $servicesCol->isEmpty()) return false;

    //             // ✅ Require ALL selected services to match staff skills
    //             $allMatched = $servicesCol->every(
    //                 fn($service) =>
    //                 $staffSkills->contains(
    //                     fn($skill) =>
    //                     str_contains($skill, $service) || str_contains($service, $skill)
    //                 )
    //             );

    //             if (!$allMatched) return false;

    //             // 🔹 LEAVE check
    //             if (
    //                 $staff->off_from && $staff->off_to &&
    //                 $appointmentTime->between($staff->off_from, $staff->off_to)
    //             ) {
    //                 return false;
    //             }

    //             // 🔹 WEEKLY OFF check
    //             if (in_array($appointmentTime->format('l'), $staff->weekly_off ?? [])) {
    //                 return false;
    //             }

    //             // 🔹 WORKING HOURS check
    //             if ($staff->working_hours) {
    //                 $start = Carbon::parse($appointmentTime->format('Y-m-d') . ' ' . $staff->working_hours['start']);
    //                 $end   = Carbon::parse($appointmentTime->format('Y-m-d') . ' ' . $staff->working_hours['end']);

    //                 if ($end->lessThan($start)) $end->addDay();

    //                 if (!$appointmentTime->between($start, $end)) return false;
    //             }

    //             return true;
    //         })
    //         ->values()
    //         ->map(fn($s) => [
    //             'id' => $s->id,
    //             'name' => $s->name
    //         ]);

    //     return response()->json($staffs);
    // }

    // multiple staff
    // public function availableStaff(Request $request)
    // {
    //     $request->validate([
    //         'services' => 'required|array|min:1',
    //         'appointment_datetime' => 'required|date',
    //         'branch' => 'required'
    //     ]);

    //     $services = collect($request->services)
    //         ->map(fn($s) => strtolower(trim($s)));

    //     $appointmentTime = Carbon::parse($request->appointment_datetime);
    //     $branch = $request->branch;

    //     $duration = Service::whereIn('name', $request->services)
    //         ->sum('duration') ?? 30;

    //     $staffs = Staff::where('availability_status', 'present')
    //         ->where(
    //             fn($q) =>
    //             $q->where('branch', $branch)
    //                 ->orWhere('branch', 'both')
    //         )
    //         ->get()
    //         ->filter(function ($staff) use ($services, $appointmentTime, $duration) {

    //             $staffSkills = collect($staff->skills ?? [])
    //                 ->map(fn($s) => strtolower(trim($s)));

    //             // ✅ MUST HAVE ALL SELECTED SERVICES
    //             if (!$services->every(fn($s) => $staffSkills->contains($s))) {
    //                 return false;
    //             }

    //             // ❌ On Leave
    //             if ($staff->off_from && $staff->off_to) {
    //                 if ($appointmentTime->between(
    //                     Carbon::parse($staff->off_from),
    //                     Carbon::parse($staff->off_to)
    //                 )) {
    //                     return false;
    //                 }
    //             }

    //             // ❌ Weekly Off
    //             if (
    //                 !empty($staff->weekly_off) &&
    //                 in_array($appointmentTime->format('l'), (array)$staff->weekly_off)
    //             ) {
    //                 return false;
    //             }

    //             // ❌ Time Conflict
    //             if ($this->staffHasTimeConflict(
    //                 $staff->id,
    //                 $appointmentTime,
    //                 $duration
    //             )) {
    //                 return false;
    //             }

    //             return true;
    //         })
    //         ->values()
    //         ->map(fn($s) => [
    //             'id' => $s->id,
    //             'name' => $s->name
    //         ]);

    //     return response()->json($staffs);
    // }



    public function availableStaff(Request $request)
    {
        $this->normalizeRequestBranch($request);

        $request->validate([
            // "Decide in Salon" bookings have no service chosen yet, so the
            // services list is only mandatory without that flag.
            'services' => 'required_without:decide_in_salon|array',
            'appointment_datetime' => 'required|date',
            'branch' => 'required|in:old_airport,wakrah',
            // Passed when checking availability for an appointment that's
            // being edited/rescheduled, so it doesn't get excluded as a
            // "conflict" with its own existing booking.
            'exclude_appointment_id' => 'nullable|integer',
            'exclude_appointment_service_id' => 'nullable|integer',
            'decide_in_salon' => 'nullable|boolean',
            'include_all' => 'nullable|boolean',
            'per_service' => 'nullable|boolean',
            'duration' => 'nullable|integer|min:1',
            'service_durations' => 'nullable|array',
            'service_durations.*' => 'nullable|integer|min:1',
        ]);

        $appointmentTime = Carbon::parse($request->appointment_datetime);
        $branch = (string) $request->branch;
        $excludeAppointmentId = $request->filled('exclude_appointment_id') ? (int) $request->exclude_appointment_id : null;
        $excludeAppointmentServiceId = $request->filled('exclude_appointment_service_id') ? (int) $request->exclude_appointment_service_id : null;
        $serviceNames = array_values(array_filter(array_map('trim', (array) ($request->services ?? []))));
        $decideInSalon = $request->boolean('decide_in_salon');
        $includeAll = $request->boolean('include_all');
        $wantPerService = $request->boolean('per_service');
        $serviceDurationsInput = is_array($request->input('service_durations')) ? $request->input('service_durations') : [];

        $validator = $this->conflictValidator();
        $concreteNames = $validator->filterConcreteServiceNames($serviceNames);

        // Total duration of selected services (60-minute hold for Decide in Salon)
        if ($decideInSalon && empty($concreteNames)) {
            $duration = (int) ($request->input('duration') ?: 60);
        } elseif (!empty($serviceDurationsInput) && (count($serviceDurationsInput) === count($serviceNames) || count($serviceDurationsInput) === count($concreteNames))) {
            $duration = max(1, (int) array_sum(array_map('intval', $serviceDurationsInput)));
        } elseif ($request->filled('duration')) {
            $duration = max(1, (int) $request->input('duration'));
        } else {
            $duration = $this->totalServiceDuration($serviceNames);
        }

        $workingHours = $this->branchWorkingHours($branch, $appointmentTime);
        $startBranch = Carbon::createFromFormat('H:i', $workingHours['start'])
            ->setDate($appointmentTime->year, $appointmentTime->month, $appointmentTime->day);
        $endBranch = Carbon::createFromFormat('H:i', $workingHours['end'])
            ->setDate($appointmentTime->year, $appointmentTime->month, $appointmentTime->day);
        $outsideBranchHours = $appointmentTime->lt($startBranch) || $appointmentTime->gte($endBranch);
        $branchHoursLabel = $validator->formatCompactTimeRange($startBranch, $endBranch);

        if ($outsideBranchHours && !$includeAll) {
            return response()->json([]);
        }

        $allBranchStaff = Staff::active()
            ->where(function ($q) {
                $q->where('is_remote', false)->orWhereNull('is_remote');
            })
            ->whereDoesntHave('user', function ($uq) {
                $uq->whereRaw("LOWER(TRIM(COALESCE(role, ''))) = 'agent'");
            })
            ->where(function ($q) use ($branch) {
                $q->where('branch', $branch)->orWhere('branch', 'both');
            })
            ->with([
                'services:id,name',
                'shiftPatterns.blocks',
                'timeOffs',
                'leaves' => fn ($q) => $q->approved()->coveringDate($appointmentTime),
                'attendances' => fn ($q) => $q->whereDate('attendance_date', $appointmentTime->copy()->timezone('Asia/Qatar')->toDateString()),
            ])
            ->orderBy('name')
            ->get();

        $evaluateCollection = function (Carbon $slotStart, int $slotDuration, array $slotServices, bool $skipSkills) use (
            $allBranchStaff,
            $validator,
            $branch,
            $excludeAppointmentId,
            $excludeAppointmentServiceId,
            $outsideBranchHours,
            $branchHoursLabel
        ) {
            return $allBranchStaff->map(function (Staff $staff) use (
                $validator,
                $slotStart,
                $slotDuration,
                $branch,
                $slotServices,
                $excludeAppointmentId,
                $excludeAppointmentServiceId,
                $skipSkills,
                $outsideBranchHours,
                $branchHoursLabel
            ) {
                if ($outsideBranchHours) {
                    return [
                        'id' => (int) $staff->id,
                        'name' => $staff->name,
                        'available' => false,
                        'is_overtime' => false,
                        'overtime_minutes' => 0,
                        'shift_end' => null,
                        'reason_code' => BookingConflictValidator::REASON_OUTSIDE_HOURS,
                        'reason_label' => 'Outside branch hours',
                        'missing_services' => [],
                        'warning_message' => "Outside branch operating hours ({$branchHoursLabel}).",
                    ];
                }

                return $validator->evaluateStaffForSlot(
                    $staff,
                    $slotStart,
                    $slotDuration,
                    $branch,
                    $slotServices,
                    $excludeAppointmentId,
                    $excludeAppointmentServiceId,
                    $skipSkills
                );
            })
                ->sortBy([
                    ['available', 'desc'],
                    ['is_overtime', 'asc'],
                    ['overtime_minutes', 'asc'],
                    ['name', 'asc'],
                ])
                ->values();
        };

        $evaluatedOverall = $evaluateCollection(
            $appointmentTime,
            $duration,
            $concreteNames,
            $decideInSalon || empty($concreteNames)
        );

        if (!$includeAll) {
            $availableOnly = $evaluatedOverall
                ->filter(fn (array $row) => $row['available'])
                ->map(fn (array $row) => [
                    'id' => $row['id'],
                    'name' => $row['name'],
                    'is_overtime' => (bool) $row['is_overtime'],
                    'overtime_minutes' => (int) $row['overtime_minutes'],
                    'shift_end' => $row['shift_end'],
                ])
                ->values();

            return response()->json($availableOnly);
        }

        $perServicePayload = [];
        if ($wantPerService && !empty($serviceNames)) {
            $svcCursor = $appointmentTime->copy();
            foreach ($serviceNames as $idx => $svcName) {
                $isPlaceholder = in_array(
                    strtolower(trim((string) $svcName)),
                    BookingConflictValidator::PLACEHOLDER_SERVICE_NAMES,
                    true
                );
                $svcDur = isset($serviceDurationsInput[$idx]) && (int) $serviceDurationsInput[$idx] > 0
                    ? (int) $serviceDurationsInput[$idx]
                    : ($isPlaceholder ? 60 : $this->totalServiceDuration([$svcName]));
                $svcEnd = $svcCursor->copy()->addMinutes($svcDur);

                $perServicePayload[] = [
                    'index' => $idx,
                    'service_name' => $svcName,
                    'duration' => $svcDur,
                    'start_time' => $svcCursor->format('H:i'),
                    'end_time' => $svcEnd->format('H:i'),
                    'time_window_label' => $validator->formatCompactTimeRange($svcCursor, $svcEnd),
                    'staff' => $evaluateCollection($svcCursor, $svcDur, $isPlaceholder ? [] : [$svcName], $isPlaceholder)->all(),
                ];

                $svcCursor = $svcEnd;
            }
        }

        return response()->json([
            'outside_branch_hours' => $outsideBranchHours,
            'branch_hours_label' => $branchHoursLabel,
            'can_override' => $this->canOverrideBookingConflict($request->user()),
            'staff' => $evaluatedOverall->all(),
            'per_service' => $perServicePayload,
        ]);
    }


    public function updateStatus(Request $request, Appointment $appointment)
    {
        $request->validate([
            'status' => 'required|in:pending,confirmed,scheduled,arrived,in_progress,completed,no_show,cancelled',
        ]);

        if ($request->status === 'completed' && !$appointment->sale()->exists()) {
            if ($this->isUnresolvedDecideInSalon($appointment)) {
                return $this->conflictValidator()->toResponse($request, [
                    'reason' => 'decide_in_salon',
                    'field' => 'services',
                    'message' => 'Please add the service(s) or combo performed before completing checkout.',
                ], true);
            }

            if ($this->hasUnpickedOriginatingCombo($appointment) && !$request->boolean('package_prepurchase_only')) {
                return $this->conflictValidator()->toResponse($request, [
                    'reason' => 'combo_tbd',
                    'field' => 'package_prepurchase_only',
                    'message' => self::UNPICKED_COMBO_CHECKOUT_MESSAGE,
                ], true);
            }

            // Pure 0.00 QAR freebie redemption appointments owe nothing and can complete cleanly.
            $isZeroDueFreebieRedemption = (bool) $appointment->is_freebie_redemption
                && (float) $appointment->price <= 0.009
                && !$appointment->upsells()->exists();

            if ($isZeroDueFreebieRedemption) {
                DB::transaction(function () use ($appointment) {
                    $appointment->update([
                        'status' => 'completed',
                        'paid_at' => now('Asia/Qatar'),
                    ]);
                    $this->freebieService()->onAppointmentPaidOrCompleted($appointment);
                    $this->markAppointmentLeadsAsBooked($appointment);
                    $this->syncAdLeadAttributionForAppointment($appointment);
                });

                return response()->json([
                    'success' => true,
                    'message' => 'Freebie redemption completed.',
                ]);
            }

            // Do NOT mutate status to 'completed' before payment is recorded.
            return response()->json([
                'success' => true,
                'redirect' => route('appointments.revenue.payment', $appointment->id),
            ]);
        }

        if (in_array($request->status, ['no_show', 'cancelled'], true)) {
            $forbidden = $this->guardFinancePermissionForPaidReversal($request, $appointment);
            if ($forbidden !== null) {
                return $forbidden;
            }

            $conflict = $this->downstreamPackageRedemptionConflict($appointment);
            if ($conflict !== null) {
                return response()->json([
                    'success' => false,
                    'message' => $conflict,
                ], 422);
            }
        }

        $previousStatus = strtolower((string) $appointment->status);

        DB::transaction(function () use ($request, $appointment, $previousStatus) {
            if (in_array($request->status, ['no_show', 'cancelled'], true)) {
                $this->reverseAppointmentSale($appointment, true);
            } elseif (in_array($previousStatus, ['no_show', 'cancelled'], true)) {
                $this->restoreCancelledOriginatingPackages($appointment);
            }

            $appointment->update(['status' => $request->status]);
            $this->conflictValidator()->syncAppointmentOvertime($appointment);

            if ($request->status === 'completed') {
                $this->freebieService()->onAppointmentPaidOrCompleted($appointment);
            }

            if (in_array($request->status, ['no_show', 'cancelled'], true)) {
                $this->syncLeadCategoryFromAppointment($appointment, $request->status === 'no_show' ? 'no_show' : 'cancel');
            } else {
                $this->markAppointmentLeadsAsBooked($appointment);
            }

            $this->syncAdLeadAttributionForAppointment($appointment);
        });

        if ($request->status === 'completed') {
            return response()->json([
                'success' => true,
                'redirect' => route('appointments.revenue.payment', $appointment->id),
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Appointment status updated successfully.',
        ]);
    }

    /**
     * When an appointment that was previously cancelled or no-show is moved
     * back to an active/completed status (confirmed, scheduled, arrived,
     * in_progress, completed), transition its linked or open Lead to 'booked'
     * and ensure customer_id is populated.
     */
    private function markAppointmentLeadsAsBooked(Appointment $appointment): void
    {
        $rawPhone = trim((string) $appointment->phone);

        if (!$appointment->customer_id && preg_replace('/\D+/', '', $rawPhone) !== '') {
            $customer = $this->findOrCreateCustomer($rawPhone, $appointment->customer_name);
            if ($customer) {
                $appointment->update(['customer_id' => $customer->id]);
            }
        }

        [, $exactVariants, $strippedDigits] = AdLeadEntry::buildPhoneLookupSets([$rawPhone, $appointment->customer?->phone]);

        $leads = Lead::where('appointment_id', $appointment->id)
            ->orWhere(function ($q) use ($appointment, $exactVariants, $strippedDigits) {
                $q->open()->where(function ($match) use ($appointment, $exactVariants, $strippedDigits) {
                    if ($appointment->customer_id) {
                        $match->where('customer_id', $appointment->customer_id);
                    }
                    if (!empty($exactVariants) || !empty($strippedDigits)) {
                        AdLeadEntry::applyPhoneCohortClause($match, $exactVariants, $strippedDigits, $appointment->customer_id ? 'or' : 'and', 'phone');
                    } elseif (!$appointment->customer_id) {
                        $match->whereRaw('1 = 0');
                    }
                });
            })
            ->orderByDesc('id')
            ->get()
            ->filter(fn(Lead $l) => !(in_array($l->needful_done, ['no', 'disqualified'], true) && $l->appointment_id !== $appointment->id))
            ->values();

        if ($leads->isEmpty()) {
            return;
        }

        // Prefer the lead explicitly linked to this appointment if one exists, otherwise the latest open lead
        /** @var Lead $primaryLead */
        $primaryLead = $leads->firstWhere('appointment_id', $appointment->id) ?: $leads->first();
        $mergedServices = is_array($primaryLead->service_interest) ? $primaryLead->service_interest : [];
        $mergedCategories = $primaryLead->categories_list;
        $remarksParts = [];
        $resolvedAgentId = $primaryLead->assigned_agent_id ?: $appointment->booking_agent_id;

        foreach ($leads as $row) {
            if (is_array($row->service_interest)) {
                $mergedServices = array_merge($mergedServices, $row->service_interest);
            }
            $mergedCategories = array_merge($mergedCategories, $row->categories_list);
            $r = trim((string) $row->customer_remarks);
            if ($r !== '' && !in_array($r, $remarksParts, true)) {
                $remarksParts[] = $r;
            }
            if (!$resolvedAgentId && $row->assigned_agent_id) {
                $resolvedAgentId = $row->assigned_agent_id;
            }
        }

        foreach ($leads as $row) {
            if ($row->id !== $primaryLead->id && !in_array($row->needful_done, Lead::CLOSED_STATUSES, true)) {
                if (! $primaryLead->ad_lead_id && $row->ad_lead_id) {
                    $primaryLead->ad_lead_id = $row->ad_lead_id;
                }
                AdLeadEntry::where('lead_id', $row->id)->update(['lead_id' => $primaryLead->id]);
                $row->delete();
            }
        }

        $mergedServices = array_values(array_unique(array_filter(array_map('trim', $mergedServices))));
        $normalizedCategories = Lead::normalizeCategories($mergedCategories);
        $primaryCategory = Lead::resolvePrimaryCategory($normalizedCategories) ?: $primaryLead->category;
        $existingRemarks = implode(' | ', $remarksParts);
        $autoCloseNote = '[Auto-closed: Booked on ' . now()->format('d M Y') . ']';
        $newRemarks = $existingRemarks !== ''
            ? (str_contains($existingRemarks, $autoCloseNote) ? $existingRemarks : $existingRemarks . ' ' . $autoCloseNote)
            : $autoCloseNote;

        $primaryLead->update([
            'needful_done' => 'booked',
            'category' => $primaryCategory,
            'categories' => !empty($normalizedCategories) ? $normalizedCategories : $primaryLead->categories,
            'customer_id' => $appointment->customer_id ?: $primaryLead->customer_id,
            'appointment_id' => $appointment->id,
            'assigned_agent_id' => $resolvedAgentId,
            'next_followup_date' => null,
            'service_interest' => !empty($mergedServices) ? $mergedServices : $primaryLead->service_interest,
            'customer_remarks' => $newRemarks,
        ]);
    }

    /**
     * Synchronize or reopen a Lead when an appointment is marked Cancelled or
     * No-show. Checks if another active/completed Appointment exists for the
     * client first; if not, clears appointment_id & needful_done and sets
     * next_followup_date = today so the lead stays visible for re-booking.
     */
    private function syncLeadCategoryFromAppointment(Appointment $appointment, string $category): void
    {
        $rawPhone = trim((string) $appointment->phone);
        $digitsOnly = preg_replace('/\D+/', '', $rawPhone);

        if (!$appointment->customer_id && $digitsOnly !== '') {
            $customer = $this->findOrCreateCustomer($rawPhone, $appointment->customer_name);
            if ($customer) {
                $appointment->update(['customer_id' => $customer->id]);
            }
        }

        $e164Phone = Customer::normalizePhoneE164($rawPhone ?: $appointment->customer?->phone);
        [, $exactVariants, $strippedDigits] = AdLeadEntry::buildPhoneLookupSets([$rawPhone, $e164Phone, $appointment->customer?->phone]);
        $hasPhoneCohort = !empty($exactVariants) || !empty($strippedDigits);

        $incomingServices = $appointment->service_name
            ? array_values(array_filter(array_map('trim', explode(',', $appointment->service_name))))
            : [];

        // 1. Always check appointment_id FIRST so a 'booked' lead tied to this appointment is found
        $lead = Lead::where('appointment_id', $appointment->id)->first();

        // 2. Otherwise find any existing open lead for this phone/customer
        if (!$lead && ($hasPhoneCohort || $appointment->customer_id)) {
            $lead = Lead::where(function ($q) use ($appointment, $exactVariants, $strippedDigits, $hasPhoneCohort) {
                if ($appointment->customer_id) {
                    $q->where('customer_id', $appointment->customer_id);
                }
                if ($hasPhoneCohort) {
                    AdLeadEntry::applyPhoneCohortClause($q, $exactVariants, $strippedDigits, $appointment->customer_id ? 'or' : 'and', 'phone');
                }
            })
                ->open()
                ->orderByDesc('id')
                ->first();
        }

        // Check whether this customer/phone has ANOTHER active or completed Appointment
        // on/after this lead's creation date (or today), excluding historical visits prior to the lead
        $minConversionDateStr = ($lead?->created_at
            ? Carbon::parse($lead->created_at)->startOfDay()
            : today()->startOfDay()
        )->toDateString();

        $otherActiveAppt = null;
        if ($appointment->customer_id || $hasPhoneCohort) {
            $otherActiveAppt = Appointment::query()
                ->where('id', '!=', $appointment->id)
                ->whereNotIn('status', ['cancelled', 'no_show'])
                ->where(function ($q) use ($appointment, $exactVariants, $strippedDigits, $hasPhoneCohort) {
                    if ($appointment->customer_id) {
                        $q->orWhere('customer_id', $appointment->customer_id);
                    }
                    if ($hasPhoneCohort) {
                        AdLeadEntry::applyPhoneCohortClause($q, $exactVariants, $strippedDigits, 'or', 'phone');
                    }
                })
                ->orderByDesc('appointment_datetime')
                ->orderByDesc('id')
                ->get()
                ->first(function (Appointment $cand) use ($minConversionDateStr) {
                    $candDateStr = $cand->appointment_date->toDateString();

                    return $candDateStr >= $minConversionDateStr || $candDateStr >= today()->toDateString();
                });
        }

        if (!$lead && $otherActiveAppt) {
            $lead = Lead::where('appointment_id', $otherActiveAppt->id)->first();
        }

        // Resolve agent attribution (Bidirectional sync + inheritance from previous leads)
        $inheritedAgentId = $lead?->assigned_agent_id ?: $appointment->booking_agent_id;
        if (!$inheritedAgentId && ($appointment->customer_id || $hasPhoneCohort)) {
            $inheritedAgentId = Lead::where(function ($q) use ($appointment, $exactVariants, $strippedDigits, $hasPhoneCohort) {
                if ($appointment->customer_id) {
                    $q->where('customer_id', $appointment->customer_id);
                }
                if ($hasPhoneCohort) {
                    AdLeadEntry::applyPhoneCohortClause($q, $exactVariants, $strippedDigits, $appointment->customer_id ? 'or' : 'and', 'phone');
                }
            })
                ->whereNotNull('assigned_agent_id')
                ->orderByDesc('id')
                ->value('assigned_agent_id');
        }

        if ($lead) {
            $extraOpenLeads = collect();
            if ($hasPhoneCohort || $appointment->customer_id) {
                $extraOpenLeads = Lead::where('id', '!=', $lead->id)
                    ->where(function ($q) use ($appointment, $exactVariants, $strippedDigits, $hasPhoneCohort) {
                        if ($appointment->customer_id) {
                            $q->where('customer_id', $appointment->customer_id);
                        }
                        if ($hasPhoneCohort) {
                            AdLeadEntry::applyPhoneCohortClause($q, $exactVariants, $strippedDigits, $appointment->customer_id ? 'or' : 'and', 'phone');
                        }
                    })
                    ->open()
                    ->get();
            }

            $existingServices = is_array($lead->service_interest) ? $lead->service_interest : [];
            $mergedCategories = in_array($category, ['cancel', 'no_show'], true)
                ? array_values(array_diff($lead->categories_list, ['follow_up']))
                : $lead->categories_list;
            if ($lead->appointment_id === $appointment->id && in_array($category, ['cancel', 'no_show'], true)) {
                $oppositeMissed = $category === 'cancel' ? 'no_show' : 'cancel';
                if (count($mergedCategories) === 1 && $mergedCategories[0] === $oppositeMissed) {
                    $mergedCategories = [];
                }
            }
            $mergedCategories[] = $category;

            $remarksParts = [];
            $baseRemark = trim((string) preg_replace('/\s*\[Auto-closed:[^\]]*\]/i', '', (string) $lead->customer_remarks));
            if ($baseRemark !== '') {
                $remarksParts[] = $baseRemark;
            }

            $preservedOrganicSource = $lead->isOrganicSocialLead() ? $lead->source : null;

            foreach ($extraOpenLeads as $extra) {
                if (is_array($extra->service_interest)) {
                    $existingServices = array_merge($existingServices, $extra->service_interest);
                }
                $mergedCategories = array_merge($mergedCategories, $extra->categories_list);
                $extraRemark = trim((string) preg_replace('/\s*\[Auto-closed:[^\]]*\]/i', '', (string) $extra->customer_remarks));
                if ($extraRemark !== '' && !in_array($extraRemark, $remarksParts, true)) {
                    $remarksParts[] = $extraRemark;
                }
                if (!$preservedOrganicSource && $extra->isOrganicSocialLead()) {
                    $preservedOrganicSource = $extra->source;
                }
                if (! $lead->ad_lead_id && $extra->ad_lead_id) {
                    $lead->ad_lead_id = $extra->ad_lead_id;
                }
                AdLeadEntry::where('lead_id', $extra->id)->update(['lead_id' => $lead->id]);
                $extra->delete();
            }

            $mergedServices = array_values(array_unique(array_filter(array_map('trim', array_merge($existingServices, $incomingServices)))));
            $normalizedCategories = Lead::normalizeCategories($mergedCategories);
            $primaryCategory = Lead::resolvePrimaryCategory($normalizedCategories) ?: $category;

            if ($otherActiveAppt) {
                $autoCloseNote = '[Auto-closed: Booked on ' . now()->format('d M Y') . ']';
                $cleanedRemarks = implode(' | ', $remarksParts);
                $newRemarks = $cleanedRemarks !== ''
                    ? (str_contains($cleanedRemarks, $autoCloseNote) ? $cleanedRemarks : $cleanedRemarks . ' ' . $autoCloseNote)
                    : $autoCloseNote;

                $updatePayload = [
                    'category' => $primaryCategory,
                    'categories' => $normalizedCategories,
                    'needful_done' => 'booked',
                    'next_followup_date' => null,
                    'service_interest' => !empty($mergedServices) ? $mergedServices : $lead->service_interest,
                    'appointment_id' => $otherActiveAppt->id,
                    'customer_id' => $lead->customer_id ?: $appointment->customer_id,
                    'assigned_agent_id' => $inheritedAgentId,
                    'customer_remarks' => $newRemarks,
                ];
                if ($preservedOrganicSource && Schema::hasColumn('leads', 'source')) {
                    $updatePayload['source'] = $preservedOrganicSource;
                }
                $lead->update($updatePayload);
                $lead->touch();

                return;
            }

            $reopenNote = '[Reopened: ' . ucfirst($category) . ' on ' . now()->format('d M Y') . ']';
            $cleanedRemarks = implode(' | ', $remarksParts);
            $newRemarks = $cleanedRemarks !== ''
                ? (str_contains($cleanedRemarks, $reopenNote) ? $cleanedRemarks : $cleanedRemarks . ' ' . $reopenNote)
                : $reopenNote;

            $reopenPayload = [
                'category' => $primaryCategory,
                'categories' => $normalizedCategories,
                'needful_done' => null,
                'next_followup_date' => Lead::salonToday()->toDateString(),
                'service_interest' => !empty($mergedServices) ? $mergedServices : $lead->service_interest,
                'appointment_id' => null,
                'customer_id' => $lead->customer_id ?: $appointment->customer_id,
                'assigned_agent_id' => $inheritedAgentId,
                'customer_remarks' => $newRemarks,
            ];
            if ($preservedOrganicSource && Schema::hasColumn('leads', 'source')) {
                $reopenPayload['source'] = $preservedOrganicSource;
            }
            $lead->update($reopenPayload);
            $lead->touch();

            return;
        }

        // Never create a ghost lead with an empty phone number (e.g. a walk-in booking without phone)
        $leadPhone = $e164Phone !== '' ? $e164Phone : $rawPhone;
        if ($leadPhone === '') {
            return;
        }

        if ($otherActiveAppt) {
            Lead::create([
                'phone' => $leadPhone,
                'customer_id' => $appointment->customer_id,
                'appointment_id' => $otherActiveAppt->id,
                'assigned_agent_id' => $inheritedAgentId,
                'category' => $category,
                'categories' => [$category],
                'service_interest' => !empty($incomingServices) ? $incomingServices : null,
                'needful_done' => 'booked',
                'next_followup_date' => null,
            ]);

            return;
        }

        Lead::create([
            'phone' => $leadPhone,
            'customer_id' => $appointment->customer_id,
            'appointment_id' => null,
            'assigned_agent_id' => $inheritedAgentId,
            'category' => $category,
            'categories' => [$category],
            'service_interest' => !empty($incomingServices) ? $incomingServices : null,
            'needful_done' => null,
            'next_followup_date' => Lead::salonToday()->toDateString(),
        ]);
    }

    /**
     * JSON detail payload for the appointment drawer.
     */
    public function show(Appointment $appointment)
    {
        $appointment->load('customer', 'staff', 'agent', 'combo', 'clientPackages.combo.services', 'clientPackages.services', 'clientPackages.holdStaff', 'appointmentServices.staff', 'upsells.staff');
        $activeLines = $appointment->appointmentServices->where('is_pending', false)->values();
        $pendingLines = $appointment->appointmentServices->where('is_pending', true)->values();
        $serviceLines = $activeLines->map(fn ($s) => $this->formatServiceLine($s))->values()->all();
        $pendingServiceLines = $pendingLines->map(fn ($s) => $this->formatServiceLine($s))->values()->all();
        $comboPackages = $this->buildAppointmentComboPackagesPayload($appointment);
        $upsellLines = $appointment->upsells->map(fn ($u) => $this->formatUpsellLine($u))->values()->all();

        $customer = $appointment->customer;
        if (!$customer && $appointment->phone) {
            $customer = Customer::whereIn('phone', Customer::phoneMatchVariants($appointment->phone))
                ->first();
            if ($customer && !$appointment->customer_id) {
                $appointment->update(['customer_id' => $customer->id]);
            }
        }
        $recentVisits = [];
        if ($customer) {
            $recentVisits = $customer->appointments()
                ->where('id', '!=', $appointment->id)
                ->with(['clientPackages', 'appointmentServices'])
                ->orderByDesc('appointment_datetime')
                ->limit(3)
                ->get(['id', 'appointment_datetime', 'service_name', 'combo_id', 'combo_name', 'status'])
                ->map(fn ($a) => [
                    'date' => $a->appointment_datetime->format('d M Y'),
                    'service_name' => $a->is_combo_tbd ? 'Choose in Salon' : $a->service_name,
                    'combo_name' => $a->display_combo_name,
                    'status' => $a->status,
                ])->all();
        }

        $isUnscheduled = $appointment->start_time === null;
        $dateObj = Carbon::parse($appointment->booking_date ?: $appointment->appointment_datetime);
        $canonicalBranch = Customer::normalizeBranch($appointment->branch) ?? $appointment->branch;

        $isPaid = (bool) ($appointment->paid_at || $appointment->sale()->exists());
        $isCompletedOrPaid = $isPaid || strtolower((string) $appointment->status) === 'completed';
        $redeemablePackageServices = (!$isPaid && $customer)
            ? $customer->redeemablePackageServices(null)->values()->all()
            : [];
        $redeemableFreebieCredits = (!$isPaid && $customer)
            ? $customer->redeemableFreebieCreditsPayload($appointment->id)
            : [];
        [$freebiePackagesPayload, $freebieRedemptionsPayload] = $this->buildAppointmentFreebieEditPayload($appointment);

        return response()->json([
            'id' => $appointment->id,
            'customer_name' => $appointment->customer_name,
            'phone' => $appointment->phone,
            'customer_id' => $appointment->customer_id,
            'customer_visits' => $customer ? $customer->appointments()->where('status', 'completed')->count() : null,
            'customer_allergies' => $customer->allergies ?? null,
            'customer_notes' => $customer->notes ?? null,
            'recent_visits' => $recentVisits,
            'appointment_datetime' => $isUnscheduled
                ? $dateObj->format('D, d M Y') . ' (Unscheduled)'
                : $appointment->appointment_datetime->format('D, d M Y \a\t h:i A'),
            'date' => $dateObj->format('Y-m-d'),
            'time' => $isUnscheduled ? '' : $appointment->appointment_datetime->format('H:i'),
            'is_unscheduled' => $isUnscheduled,
            'branch' => self::BRANCH_LABELS[$canonicalBranch] ?? ucwords(str_replace('_', ' ', (string) $appointment->branch)),
            'branch_raw' => $canonicalBranch,
            'staff_id' => $appointment->staff_id,
            'staff_name' => $appointment->staff->name ?? 'Unassigned',
            'booking_agent_id' => $appointment->booking_agent_id,
            'booking_agent_type' => $appointment->booking_agent_type,
            'booking_agent_select_value' => $appointment->booking_agent_select_value,
            'booking_agent_label' => $appointment->booking_agent_display_name,
            'agent_name' => $appointment->booking_agent_display_name,
            'status' => $appointment->status,
            'is_paid' => $isPaid,
            'is_completed_or_paid' => $isCompletedOrPaid,
            'price' => (float) $appointment->price,
            'original_price' => (float) ($appointment->original_price ?? $appointment->price),
            'discount_amount' => (float) ($appointment->discount_amount ?? 0),
            'service_name' => $appointment->service_name,
            'combo_id' => $appointment->combo_id,
            'combo_name' => $appointment->display_combo_name,
            'is_custom_combo' => (bool) $appointment->is_custom_combo,
            'original_combo_price' => $appointment->original_combo_price !== null ? (float) $appointment->original_combo_price : null,
            'combo_override_reason' => $appointment->combo_override_reason,
            'is_combo_tbd' => $appointment->is_combo_tbd,
            'decide_in_salon' => (bool) $appointment->decide_in_salon,
            'is_decide_in_salon' => $appointment->hasDecideInSalon(),
            'hold_duration' => $appointment->effective_hold_duration,
            'visit_span_minutes' => $appointment->visit_span_minutes,
            'combo_packages' => $comboPackages,
            'freebie_packages' => $freebiePackagesPayload,
            'freebie_redemptions' => $freebieRedemptionsPayload,
            'redeemable_package_services' => $redeemablePackageServices,
            'redeemable_freebie_credits' => $redeemableFreebieCredits,
            'freebie_package_id' => $appointment->freebie_package_id,
            'is_freebie_redemption' => (bool) $appointment->is_freebie_redemption,
            'is_overtime' => (bool) $appointment->is_overtime,
            'overtime_minutes' => (int) ($appointment->overtime_minutes ?? 0),
            'notes' => $appointment->notes,
            'services' => $serviceLines,
            'pending_services' => $pendingServiceLines,
            'upsells' => $upsellLines,
            'upsell_total' => array_sum(array_column($upsellLines, 'amount')),
            'payment_url' => route('appointments.revenue.payment', $appointment->id),
            'profile_url' => $appointment->customer_id ? route('customers.show', $appointment->customer_id) : null,
        ]);
    }

    /**
     * Build structured Service + Freebies anchor packages and freebie redemptions
     * currently attached to an appointment so the Enhanced Calendar full-edit
     * modal can pre-populate and replace them cleanly.
     *
     * @return array{0: array, 1: array}
     */
    private function buildAppointmentFreebieEditPayload(Appointment $appointment): array
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('client_freebie_credits')) {
            return [[], []];
        }

        $activeLines = $appointment->appointmentServices->where('is_pending', false)->values();
        $linesById = $activeLines->keyBy('id');

        $anchorLines = $activeLines
            ->filter(fn (AppointmentService $l) => $l->freebie_package_id !== null && ! $l->is_freebie_redemption)
            ->values();

        $anchorCreditsByPkg = ClientFreebieCredit::with('package.eligibleServices')
            ->where('anchor_appointment_id', $appointment->id)
            ->orderBy('slot_number')
            ->get()
            ->groupBy('package_id')
            ->map(fn ($col) => $col->sortBy('slot_number')->values()->all())
            ->all();

        $freebiePackagesPayload = [];
        foreach ($anchorLines as $anchorLine) {
            $pkgId = (int) $anchorLine->freebie_package_id;
            $pkg = ServiceFreebiePackage::with(['anchorService', 'eligibleServices'])->find($pkgId);
            if (! $pkg) {
                continue;
            }

            // Consume this anchor line's sequential slice of credits for $pkgId so
            // stacking 2+ packages (different or identical) never mixes or truncates slots.
            $choicesCount = max(1, (int) $pkg->effective_choices_count);
            $pkgQueue = $anchorCreditsByPkg[$pkgId] ?? [];
            $lineCredits = array_splice($pkgQueue, 0, $choicesCount);
            $anchorCreditsByPkg[$pkgId] = $pkgQueue;

            $slots = [];
            for ($idx = 0; $idx < $choicesCount; $idx++) {
                $credit = $lineCredits[$idx] ?? null;
                $sameDayLine = ($credit && (int) $credit->redemption_appointment_id === (int) $appointment->id && $credit->redemption_appointment_service_id)
                    ? $linesById->get((int) $credit->redemption_appointment_service_id)
                    : null;

                $slots[] = [
                    'slot_number' => $idx + 1,
                    'credit_slot_number' => $credit ? (int) $credit->slot_number : ($idx + 1),
                    'mode' => $sameDayLine ? 'same_day' : 'save_for_later',
                    'service_id' => $sameDayLine ? (int) $sameDayLine->service_id : null,
                    'staff_id' => $sameDayLine?->staff_id ? (int) $sameDayLine->staff_id : null,
                    'is_parallel' => $sameDayLine ? (bool) $sameDayLine->is_parallel : false,
                ];
            }

            $rawAnchorReason = trim((string) ($anchorLine->discount_reason ?? ''));
            $cleanAnchorReason = ($rawAnchorReason !== '' && stripos($rawAnchorReason, 'Anchor package:') !== 0)
                ? $rawAnchorReason
                : null;
            $anchorDiscountType = $anchorLine->discount_type === 'flat' ? 'fixed' : $anchorLine->discount_type;

            $freebiePackagesPayload[] = [
                'package_id' => $pkg->id,
                'package_name' => $pkg->name,
                'anchor_service_id' => (int) $pkg->anchor_service_id,
                'anchor_staff_id' => $anchorLine->staff_id ? (int) $anchorLine->staff_id : null,
                'anchor_is_parallel' => (bool) $anchorLine->is_parallel,
                'catalog_price' => (float) $pkg->price,
                'original_price' => (float) ($anchorLine->original_price ?? $pkg->price),
                'price' => (float) $anchorLine->final_price,
                'discount_type' => $anchorDiscountType,
                'discount_value' => (float) ($anchorLine->discount_value ?? 0),
                'discount_amount' => (float) ($anchorLine->discount_amount ?? 0),
                'discount_reason' => $cleanAnchorReason,
                'slots' => $slots,
            ];
        }

        $externalCredits = ClientFreebieCredit::with('package.eligibleServices')
            ->where('redemption_appointment_id', $appointment->id)
            ->where('anchor_appointment_id', '!=', $appointment->id)
            ->orderBy('slot_number')
            ->get();

        $freebieRedemptionsPayload = [];
        foreach ($externalCredits as $credit) {
            $pkg = $credit->package;
            if (! $pkg) {
                continue;
            }
            $rLine = $credit->redemption_appointment_service_id
                ? $linesById->get((int) $credit->redemption_appointment_service_id)
                : $activeLines->firstWhere('freebie_credit_id', $credit->id);

            $nowQatar = now('Asia/Qatar')->startOfDay();
            $expQatar = $credit->expires_at ? $credit->expires_at->copy()->timezone('Asia/Qatar')->startOfDay() : $nowQatar;
            $daysLeft = max(0, (int) $nowQatar->diffInDays($expQatar, false));

            $freebieRedemptionsPayload[] = [
                'credit_id' => (int) $credit->id,
                'package_id' => (int) $pkg->id,
                'package_name' => $pkg->name,
                'slot_number' => (int) $credit->slot_number,
                'days_left' => $daysLeft,
                'service_id' => (int) ($rLine?->service_id ?: $credit->redeemed_service_id ?: ($pkg->eligibleServices->first()?->id ?? 0)),
                'staff_id' => $rLine?->staff_id ? (int) $rLine->staff_id : null,
                'is_parallel' => $rLine ? (bool) $rLine->is_parallel : false,
                'eligible_services' => $pkg->eligibleServices->map(fn (Service $s) => [
                    'id' => (int) $s->id,
                    'name' => $s->name,
                    'duration' => (int) ($s->duration ?: 30),
                    'price' => (float) $s->price,
                ])->values()->all(),
            ];
        }

        return [$freebiePackagesPayload, $freebieRedemptionsPayload];
    }

    /**
     * Full atomic edit/replacement for an unpaid appointment from the Enhanced Calendar
     * "Change / Edit Booking" modal. Supports swapping combos, replacing a combo with
     * standalone services or Service + Freebies, updating specialists/schedule/Booking Agent,
     * locking rows with lockForUpdate (excluding self), recalculating overtime flags,
     * and syncing 14-day rolling Ad Lead attribution cleanly.
     */
    public function fullUpdate(Request $request, Appointment $appointment)
    {
        $this->normalizeRequestBranch($request);

        $isCompletedOrPaid = $appointment->sale()->exists()
            || $appointment->paid_at !== null
            || strtolower((string) $appointment->status) === 'completed';

        if ($isCompletedOrPaid) {
            return response()->json([
                'success' => false,
                'reason' => 'paid_locked',
                'message' => 'Checked-out appointments cannot be modified.',
            ], 422);
        }

        if ($request->filled('phone') && is_string($request->input('phone'))) {
            $sanitizedPhone = preg_replace('/[\s\-\(\)]+/', '', trim($request->input('phone')));
            if (str_starts_with($sanitizedPhone, '00')) {
                $sanitizedPhone = '+' . substr($sanitizedPhone, 2);
            }
            $request->merge(['phone' => $sanitizedPhone]);
        }

        $isUnscheduled = $request->boolean('unscheduled')
            || ($request->filled('booking_date') && !$request->filled('start_time') && !$request->filled('appointment_datetime'));

        if (!$isUnscheduled && !$request->filled('staff_id')) {
            $firstPerServiceStaffId = null;
            foreach ((array) $request->input('service_staff', []) as $candidateStaffId) {
                if (!empty($candidateStaffId)) {
                    $firstPerServiceStaffId = (int) $candidateStaffId;
                    break;
                }
            }
            if (!$firstPerServiceStaffId) {
                foreach ((array) $request->input('redeem_service_staff', []) as $candidateStaffId) {
                    if (!empty($candidateStaffId)) {
                        $firstPerServiceStaffId = (int) $candidateStaffId;
                        break;
                    }
                }
            }
            if (!$firstPerServiceStaffId) {
                foreach ((array) $request->input('packages', []) as $pkgRow) {
                    foreach ((array) ($pkgRow['service_staff'] ?? []) as $candidateStaffId) {
                        if (!empty($candidateStaffId)) {
                            $firstPerServiceStaffId = (int) $candidateStaffId;
                            break 2;
                        }
                    }
                }
            }
            if (!$firstPerServiceStaffId) {
                foreach ($this->freebieService()->extractAnchorPackageInputs($request) as $fPkgRow) {
                    if (!empty($fPkgRow['anchor_staff_id'])) {
                        $firstPerServiceStaffId = (int) $fPkgRow['anchor_staff_id'];
                        break;
                    }
                    foreach ((array) ($fPkgRow['slots'] ?? []) as $slotRow) {
                        if (is_array($slotRow) && !empty($slotRow['staff_id'])) {
                            $firstPerServiceStaffId = (int) $slotRow['staff_id'];
                            break 2;
                        }
                    }
                }
            }
            if (!$firstPerServiceStaffId) {
                foreach ($this->freebieService()->extractRedemptionInputs($request) as $fRedeemRow) {
                    if (!empty($fRedeemRow['staff_id'])) {
                        $firstPerServiceStaffId = (int) $fRedeemRow['staff_id'];
                        break;
                    }
                }
            }
            if ($firstPerServiceStaffId) {
                $request->merge(['staff_id' => $firstPerServiceStaffId]);
            }
        }

        $fullEditActor = $request->user();
        $isAdminFullEditor = (bool) ($fullEditActor && $fullEditActor->isAdmin());
        $hasLockedAttributedAgent = $appointment->booking_agent_id !== null
            || $appointment->booking_agent_type === Appointment::BOOKING_AGENT_TYPE_AGENT;
        $preserveLockedBookingAgent = $hasLockedAttributedAgent && ! $isAdminFullEditor;

        $rawBookingAgentInput = $request->input('booking_agent_id');
        if (($rawBookingAgentInput === null || $rawBookingAgentInput === '') && $request->filled('booking_agent')) {
            $rawBookingAgentInput = $request->input('booking_agent');
        }
        if (($rawBookingAgentInput === null || $rawBookingAgentInput === '') && $request->input('booking_agent_type') === Appointment::BOOKING_AGENT_SALON_STAFF) {
            $rawBookingAgentInput = Appointment::BOOKING_AGENT_SALON_STAFF;
        }
        if (! $preserveLockedBookingAgent) {
            $request->merge(['booking_agent_id' => $rawBookingAgentInput ?? '']);
        }

        $rules = [
            'customer_name' => 'required|string|max:255',
            'phone' => ['required', 'string', 'max:20', 'regex:/^\+?[1-9]\d{6,14}$/'],
            'appointment_datetime' => $isUnscheduled ? 'nullable|date' : 'required|date',
            'booking_date' => $isUnscheduled ? 'required_without:appointment_datetime|nullable|date' : 'nullable|date',
            'start_time' => 'nullable|string',
            'unscheduled' => 'nullable|boolean',
            'service_name' => 'nullable|array',
            'service_name.*' => 'string|max:255',
            'service_id' => 'nullable|array',
            'service_id.*' => 'nullable|integer|exists:services,id',
            'service_line_id' => 'nullable|array',
            'service_line_id.*' => 'nullable|integer',
            'pivot_id' => 'nullable|array',
            'pivot_id.*' => 'nullable|integer',
            'service_price' => 'nullable|array',
            'service_price.*' => 'nullable|numeric|min:0',
            'service_discount_type' => 'nullable|array',
            'service_discount_type.*' => 'nullable|in:fixed,flat,percent',
            'service_discount_value' => 'nullable|array',
            'service_discount_value.*' => 'nullable|numeric|min:0',
            'service_discount_reason' => 'nullable|array',
            'service_discount_reason.*' => 'nullable|string|max:150',
            'service_staff' => 'nullable|array',
            'service_staff.*' => 'nullable|exists:staff,id',
            'service_sort_order' => 'nullable|array',
            'service_sort_order.*' => 'nullable|integer|min:0',
            'service_is_parallel' => 'nullable|array',
            'branch' => 'required|in:old_airport,wakrah',
            'price' => 'nullable|numeric',
            'notes' => 'nullable|string|max:5000',
            'booking_agent_id' => $preserveLockedBookingAgent
                ? ['nullable']
                : [
                    'required',
                    function (string $attribute, mixed $value, \Closure $fail) use ($request): void {
                        if (Appointment::resolveBookingAgentSelection($value, $request->input('booking_agent_type')) === null) {
                            $fail(Appointment::BOOKING_AGENT_VALIDATION_ERROR);
                        }
                    },
                ],
            'staff_id' => 'nullable|exists:staff,id',
            'decide_in_salon' => 'nullable|boolean',
            'packages' => 'nullable|array',
            'packages.*.combo_id' => 'required_with:packages|integer|exists:combos,id',
            'packages.*.immediate_service_ids' => 'nullable|array',
            'packages.*.immediate_service_ids.*' => 'integer|exists:services,id',
            'packages.*.pending_service_ids' => 'nullable|array',
            'packages.*.pending_service_ids.*' => 'integer|exists:services,id',
            'packages.*.extra_service_ids' => 'nullable|array',
            'packages.*.extra_service_ids.*' => 'integer|exists:services,id',
            'packages.*.custom_price' => 'nullable|numeric|min:0',
            'packages.*.is_custom_combo' => 'nullable|boolean',
            'packages.*.combo_override_reason' => 'nullable|string|max:150',
            'packages.*.custom_quantity' => 'nullable|integer|min:1',
            'packages.*.service_staff' => 'nullable|array',
            'packages.*.service_sort_order' => 'nullable|array',
            'packages.*.service_parallel' => 'nullable|array',
            'redeem_service_ids' => 'nullable|array',
            'redeem_service_ids.*' => 'string',
            'redeem_service_staff' => 'nullable|array',
            'redeem_service_sort_order' => 'nullable|array',
            'redeem_service_parallel' => 'nullable|array',
            'freebie_package_id' => 'nullable|integer|exists:service_freebie_packages,id',
            'freebie_discount_type' => 'nullable|in:fixed,flat,percent',
            'freebie_discount_value' => 'nullable|numeric|min:0',
            'freebie_price' => 'nullable|numeric|min:0',
            'freebie_discount_reason' => 'nullable|string|max:150',
            'anchor_staff_id' => 'nullable|exists:staff,id',
            'freebie_slots' => 'nullable|array',
            'freebie_packages' => 'nullable|array',
            'freebie_packages.*.package_id' => 'required_with:freebie_packages|integer|exists:service_freebie_packages,id',
            'freebie_packages.*.discount_type' => 'nullable|in:fixed,flat,percent',
            'freebie_packages.*.discount_value' => 'nullable|numeric|min:0',
            'freebie_packages.*.price' => 'nullable|numeric|min:0',
            'freebie_packages.*.discount_reason' => 'nullable|string|max:150',
            'redeem_freebies' => 'nullable|array',
            'freebie_credit_id' => 'nullable|integer',
            'freebie_service_id' => 'nullable|integer',
            'freebie_staff_id' => 'nullable|exists:staff,id',
            'redeem_freebie_tokens' => 'nullable|array',
            'redeem_freebie_staff' => 'nullable|array',
            'redeem_freebie_sort_order' => 'nullable|array',
            'redeem_freebie_parallel' => 'nullable|array',
        ];

        $request->validate($rules, [
            'customer_name.required' => 'Please select an existing client or add a new client.',
            'phone.required' => 'Please select an existing client or add a new client.',
            'appointment_datetime.required' => 'Appointment date and time is required.',
            'booking_date.required_without' => 'Appointment date is required.',
            'booking_agent_id.required' => Appointment::BOOKING_AGENT_VALIDATION_ERROR,
            'phone.regex' => 'Enter a valid phone number with country code, e.g. +974XXXXXXXX.',
        ]);

        $downstreamConflict = $this->downstreamPackageRedemptionConflict($appointment);
        if ($downstreamConflict !== null) {
            return $this->conflictValidator()->toResponse($request, [
                'reason' => 'validation',
                'field' => 'packages',
                'message' => $downstreamConflict,
            ], true);
        }

        if (\Illuminate\Support\Facades\Schema::hasTable('client_freebie_credits')) {
            $hasExternalFreebieRedemption = ClientFreebieCredit::where('anchor_appointment_id', $appointment->id)
                ->whereNotNull('redemption_appointment_id')
                ->where('redemption_appointment_id', '!=', $appointment->id)
                ->exists();
            if ($hasExternalFreebieRedemption) {
                return $this->conflictValidator()->toResponse($request, [
                    'reason' => 'validation',
                    'field' => 'freebie_packages',
                    'message' => 'Cannot replace this booking because freebie credits from it are already scheduled on another visit.',
                ], true);
            }
        }

        $bookingAgentSelection = $preserveLockedBookingAgent
            ? [
                'booking_agent_id' => $appointment->booking_agent_id,
                'booking_agent_type' => $appointment->booking_agent_type ?: Appointment::BOOKING_AGENT_TYPE_AGENT,
            ]
            : Appointment::resolveBookingAgentSelection(
                $request->input('booking_agent_id'),
                $request->input('booking_agent_type')
            );

        $rawServiceNames = array_values(array_filter(
            array_map('trim', (array) $request->input('service_name', [])),
            fn ($n) => $n !== '' && !in_array(strtolower($n), ['choose in salon', 'decide in salon', 'services tbd in salon'], true)
        ));
        $rawFreebieAnchorInputs = $this->freebieService()->extractAnchorPackageInputs($request);
        $rawFreebieRedemptionInputs = $this->freebieService()->extractRedemptionInputs($request);

        if ($request->filled('freebie_credit_id') && count($rawFreebieRedemptionInputs) === 1 && count($rawServiceNames) === 1) {
            $rawServiceNames = [];
        }

        $hasRealServices = !empty($rawServiceNames);
        $hasRawPackages = !empty(array_filter((array) $request->input('packages', [])));
        $hasRawRedemptions = !empty(array_filter((array) $request->input('redeem_service_ids', [])));
        $hasFreebieAnchors = !empty($rawFreebieAnchorInputs);
        $hasFreebieRedemptions = !empty($rawFreebieRedemptionInputs);
        $isDecideInSalon = ($hasRealServices || $hasRawPackages || $hasRawRedemptions || $hasFreebieAnchors || $hasFreebieRedemptions)
            ? false
            : $request->boolean('decide_in_salon');

        if (!$hasRealServices && !$hasRawPackages && !$hasRawRedemptions && !$hasFreebieAnchors && !$hasFreebieRedemptions && !$isDecideInSalon) {
            return $this->conflictValidator()->toResponse($request, [
                'reason' => 'validation',
                'field' => 'service_name',
                'message' => 'At least one service, combo package, Service + Freebies, or Decide in Salon must be selected.',
            ], true);
        }

        if ($isDecideInSalon && $request->input('then') === 'checkout') {
            return $this->conflictValidator()->toResponse($request, [
                'reason' => 'decide_in_salon',
                'field' => 'services',
                'message' => 'Please add the service(s) or combo performed before completing checkout.',
            ], true);
        }

        $rawDateSource = $request->booking_date ?: $request->appointment_datetime;
        $appointmentDate = Carbon::parse($rawDateSource)->format('Y-m-d');
        $staffId = $request->staff_id ? (int) $request->staff_id : null;
        $phone = Customer::normalizePhone($request->phone);

        $existingCustomer = Customer::whereIn('phone', Customer::phoneMatchVariants($request->phone))
            ->first() ?: $appointment->customer;

        if ($existingCustomer) {
            ClientPackage::expireDue($existingCustomer->id);
        }

        [$packagePlans, $packagePlanError, $packagePlanConflict] = $this->buildPackagePurchasePlans(
            $request->input('packages', []),
            (string) $request->branch
        );
        if ($packagePlanError) {
            return $this->conflictValidator()->toResponse($request, $packagePlanConflict ?? [
                'reason' => 'validation',
                'field' => 'packages',
                'message' => $packagePlanError,
            ], true);
        }

        [$redemptionPlans, $redemptionPlanError, $redemptionPlanConflict] = $existingCustomer
            ? $this->buildPackageRedemptionPlans(
                $request->input('redeem_service_ids', []),
                $existingCustomer,
                $appointment->id,
                is_array($request->input('redeem_service_staff')) ? $request->input('redeem_service_staff') : [],
                (string) $request->branch,
                is_array($request->input('redeem_service_sort_order')) ? $request->input('redeem_service_sort_order') : [],
                is_array($request->input('redeem_service_parallel')) ? $request->input('redeem_service_parallel') : [],
                true
            )
            : [[], (!empty($request->input('redeem_service_ids', [])) ? 'Client profile is required to redeem a package.' : null), null];
        if ($redemptionPlanError) {
            return $this->conflictValidator()->toResponse($request, $redemptionPlanConflict ?? [
                'reason' => 'validation',
                'field' => 'redeem_service_ids',
                'message' => $redemptionPlanError,
            ], true);
        }

        [$freebieAnchorPlans, $freebieAnchorError, $freebieAnchorConflict] = $this->freebieService()->buildAnchorPurchasePlans(
            $rawFreebieAnchorInputs,
            (string) $request->branch,
            $staffId
        );
        if ($freebieAnchorError !== null) {
            return $this->conflictValidator()->toResponse($request, $freebieAnchorConflict ?? [
                'reason' => 'validation',
                'field' => 'freebie_package_id',
                'message' => $freebieAnchorError,
            ], true);
        }

        [$freebieRedemptionPlans, $freebieRedeemError, $freebieRedeemConflict] = $this->freebieService()->buildFreebieRedemptionPlans(
            $rawFreebieRedemptionInputs,
            $existingCustomer,
            (string) $request->branch,
            Carbon::parse($appointmentDate, 'Asia/Qatar'),
            $appointment->id,
            $staffId
        );
        if ($freebieRedeemError !== null) {
            return $this->conflictValidator()->toResponse($request, $freebieRedeemConflict ?? [
                'reason' => 'validation',
                'field' => 'redeem_freebies',
                'message' => $freebieRedeemError,
            ], true);
        }

        $startTime = $isUnscheduled ? null : Carbon::parse($request->appointment_datetime);
        $serviceNames = $rawServiceNames;
        $rawStandaloneStaff = (array) $request->input('service_staff', []);
        $rawStandaloneSort = (array) $request->input('service_sort_order', []);
        $rawStandaloneParallel = (array) $request->input('service_is_parallel', []);
        $rawStandaloneServiceIds = (array) $request->input('service_id', []);
        $rawStandalonePivotIds = array_values((array) ($request->filled('service_line_id')
            ? $request->input('service_line_id', [])
            : $request->input('pivot_id', [])));

        $entryCatalog = !empty($serviceNames)
            ? Service::whereIn('name', $serviceNames)->get()->keyBy('name')
            : collect();
        $entryCatalogById = !empty(array_filter($rawStandaloneServiceIds))
            ? Service::whereIn('id', array_values(array_unique(array_filter(array_map('intval', $rawStandaloneServiceIds)))))->get()->keyBy('id')
            : collect();

        [$standalonePricings, $standalonePricingError] = $this->resolveStandaloneServicePricings(
            $serviceNames,
            $request,
            $entryCatalog,
            $entryCatalogById,
            $rawStandaloneServiceIds
        );
        if ($standalonePricingError !== null) {
            return $this->conflictValidator()->toResponse($request, [
                'reason' => 'validation',
                'field' => 'service_discount_value',
                'message' => $standalonePricingError,
            ], true);
        }

        $rawTimelineItems = [];
        foreach ($serviceNames as $idx => $name) {
            $explicitSvcId = isset($rawStandaloneServiceIds[$idx]) && $rawStandaloneServiceIds[$idx] !== ''
                ? (int) $rawStandaloneServiceIds[$idx]
                : null;
            $svcModel = ($explicitSvcId && $entryCatalogById->has($explicitSvcId))
                ? $entryCatalogById->get($explicitSvcId)
                : $entryCatalog->get($name);
            $rawAssigned = $rawStandaloneStaff[$idx] ?? null;
            $resolvedLineStaffId = ($rawAssigned !== null && $rawAssigned !== '')
                ? (int) $rawAssigned
                : $staffId;
            $rawTimelineItems[] = [
                'kind' => 'standalone',
                'standalone_idx' => $idx,
                'pivot_id' => isset($rawStandalonePivotIds[$idx]) && $rawStandalonePivotIds[$idx] !== ''
                    ? (int) $rawStandalonePivotIds[$idx]
                    : null,
                'name' => $name,
                'service_id' => $svcModel?->id,
                'duration' => (int) ($svcModel?->duration ?? 30),
                'staff_id' => $resolvedLineStaffId,
                'sort_order' => ($rawStandaloneSort[$idx] ?? null) !== null && ($rawStandaloneSort[$idx] ?? '') !== ''
                    ? (int) $rawStandaloneSort[$idx]
                    : null,
                'is_parallel' => filter_var($rawStandaloneParallel[$idx] ?? false, FILTER_VALIDATE_BOOLEAN),
            ];
        }

        foreach ($freebieAnchorPlans as $faIdx => $faPlan) {
            $anchorSvc = $faPlan['anchor_service'];
            $anchorStaff = $faPlan['anchor_staff_id'] ?? $staffId;
            $rawTimelineItems[] = [
                'kind' => 'freebie_anchor',
                'plan_idx' => $faIdx,
                'name' => $anchorSvc->name,
                'service_id' => $anchorSvc->id,
                'duration' => (int) ($anchorSvc->duration ?: 60),
                'staff_id' => $anchorStaff ? (int) $anchorStaff : null,
                'sort_order' => $faPlan['anchor_sort_order'] ?? null,
                'is_parallel' => (bool) ($faPlan['anchor_is_parallel'] ?? false),
            ];

            foreach ($faPlan['slots'] as $slotRow) {
                if ($slotRow['mode'] === 'same_day' && $slotRow['service']) {
                    $slotSvc = $slotRow['service'];
                    $slotStaff = $slotRow['staff_id'] ?? $staffId;
                    $rawTimelineItems[] = [
                        'kind' => 'freebie_slot',
                        'plan_idx' => $faIdx,
                        'slot_number' => (int) $slotRow['slot_number'],
                        'name' => $slotSvc->name,
                        'service_id' => $slotSvc->id,
                        'duration' => (int) ($slotSvc->duration ?: 30),
                        'staff_id' => $slotStaff ? (int) $slotStaff : null,
                        'sort_order' => $slotRow['sort_order'] ?? null,
                        'is_parallel' => (bool) ($slotRow['is_parallel'] ?? false),
                    ];
                }
            }
        }

        foreach ($freebieRedemptionPlans as $frIdx => $frPlan) {
            $frStaff = $frPlan['staff_id'] ?? $staffId;
            $rawTimelineItems[] = [
                'kind' => 'freebie_redeem',
                'redeem_idx' => $frIdx,
                'name' => $frPlan['service']->name,
                'service_id' => $frPlan['service']->id,
                'duration' => (int) ($frPlan['service']->duration ?: 30),
                'staff_id' => $frStaff ? (int) $frStaff : null,
                'sort_order' => $frPlan['sort_order'] ?? null,
                'is_parallel' => (bool) ($frPlan['is_parallel'] ?? false),
            ];
        }

        foreach ($redemptionPlans as $rIdx => $plan) {
            $assigned = $plan['staff_id'] ?? $staffId;
            $rawTimelineItems[] = [
                'kind' => 'redemption',
                'redemption_idx' => $rIdx,
                'name' => $plan['service']->name,
                'service_id' => $plan['service']->id,
                'duration' => (int) ($plan['service']->duration ?: 30),
                'staff_id' => $assigned ? (int) $assigned : null,
                'sort_order' => $plan['sort_order'] ?? null,
                'is_parallel' => (bool) ($plan['is_parallel'] ?? false),
            ];
        }

        foreach ($packagePlans as $pIdx => $plan) {
            foreach ($plan['immediate_ids'] as $sid) {
                $svcObj = $plan['pool']->get($sid);
                $assigned = $plan['service_staff'][$sid] ?? $staffId;
                $rawTimelineItems[] = [
                    'kind' => 'combo',
                    'plan_idx' => $pIdx,
                    'service_id' => $sid,
                    'name' => $svcObj->name,
                    'duration' => (int) ($svcObj->duration ?: 30),
                    'staff_id' => $assigned ? (int) $assigned : null,
                    'sort_order' => $plan['service_sort_order'][$sid] ?? null,
                    'is_parallel' => (bool) ($plan['service_parallel'][$sid] ?? false),
                ];
            }
        }

        $timeline = BookingConflictValidator::computeSliceTimeline($startTime, $rawTimelineItems);
        $scheduleEntries = $timeline['slices'];

        if (!$staffId && !empty($scheduleEntries) && !empty($scheduleEntries[0]['staff_id'])) {
            $staffId = (int) $scheduleEntries[0]['staff_id'];
        }

        $validationSlices = [];
        if (empty($scheduleEntries)) {
            $holdDuration = !empty($packagePlans)
                ? max(array_map(fn ($p) => $p['combo']->effective_duration, $packagePlans))
                : ($isDecideInSalon ? 60 : 30);
            $validationSlices[] = [
                'staff_id' => $staffId,
                'start' => $startTime,
                'duration' => $holdDuration,
                'is_parallel' => false,
                'service_names' => [],
            ];
        } else {
            foreach ($scheduleEntries as $entry) {
                $validationSlices[] = [
                    'staff_id' => $entry['staff_id'],
                    'start' => $entry['start'],
                    'duration' => $entry['duration'],
                    'is_parallel' => (bool) ($entry['is_parallel'] ?? false),
                    'service_names' => [$entry['name']],
                ];
            }
        }

        $allServiceNames = array_column($scheduleEntries, 'name');
        $services = !empty($allServiceNames)
            ? implode(', ', $allServiceNames)
            : (!empty($packagePlans) ? 'Choose in Salon' : 'Decide in Salon');

        $resolvedComboNames = collect($packagePlans)->map(fn ($p) => $p['combo']->name)
            ->merge(collect($redemptionPlans)->map(fn ($p) => $p['client_package']->combo_name))
            ->map(fn ($n) => trim((string) $n))
            ->filter()
            ->unique()
            ->values();
        $resolvedComboId = !empty($packagePlans)
            ? $packagePlans[0]['combo']->id
            : (!empty($redemptionPlans) ? $redemptionPlans[0]['client_package']->combo_id : null);
        $resolvedComboName = $resolvedComboNames->isNotEmpty() ? $resolvedComboNames->implode(', ') : null;

        $standaloneScheduleByIdx = [];
        $redemptionScheduleByIdx = [];
        $comboScheduleByPlanAndSvc = [];
        $freebieAnchorScheduleByPlan = [];
        $freebieSlotScheduleByPlanAndSlot = [];
        $freebieRedeemScheduleByIdx = [];
        foreach ($scheduleEntries as $slice) {
            if ($slice['kind'] === 'standalone') {
                $standaloneScheduleByIdx[$slice['standalone_idx']] = $slice;
            } elseif ($slice['kind'] === 'redemption') {
                $redemptionScheduleByIdx[$slice['redemption_idx']] = $slice;
            } elseif ($slice['kind'] === 'combo') {
                $comboScheduleByPlanAndSvc[$slice['plan_idx']][$slice['service_id']] = $slice;
            } elseif ($slice['kind'] === 'freebie_anchor') {
                $freebieAnchorScheduleByPlan[$slice['plan_idx']] = $slice;
            } elseif ($slice['kind'] === 'freebie_slot') {
                $freebieSlotScheduleByPlanAndSlot[$slice['plan_idx']][$slice['slot_number']] = $slice;
            } elseif ($slice['kind'] === 'freebie_redeem') {
                $freebieRedeemScheduleByIdx[$slice['redeem_idx']] = $slice;
            }
        }

        $isPureFreebieRedemptionBooking = !empty($freebieRedemptionPlans)
            && empty($serviceNames)
            && empty($packagePlans)
            && empty($redemptionPlans)
            && empty($freebieAnchorPlans);

        $oldApptDate = Carbon::parse($appointment->appointment_datetime ?: $appointment->booking_date ?: now());
        $previousCustomerId = $appointment->customer_id ? (int) $appointment->customer_id : null;
        $previousPhone = $appointment->phone;

        $involvedStaffIds = collect($validationSlices)
            ->pluck('staff_id')
            ->merge([$staffId, $appointment->staff_id])
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();

        $txConflict = null;

        DB::transaction(function () use (
            &$txConflict,
            $request,
            $appointment,
            $involvedStaffIds,
            $validationSlices,
            $appointmentDate,
            $isUnscheduled,
            $phone,
            $staffId,
            $startTime,
            $services,
            $resolvedComboId,
            $resolvedComboName,
            $serviceNames,
            $packagePlans,
            $redemptionPlans,
            $freebieAnchorPlans,
            $freebieRedemptionPlans,
            $isPureFreebieRedemptionBooking,
            $isDecideInSalon,
            $standaloneScheduleByIdx,
            $standalonePricings,
            $rawStandalonePivotIds,
            $redemptionScheduleByIdx,
            $comboScheduleByPlanAndSvc,
            $freebieAnchorScheduleByPlan,
            $freebieSlotScheduleByPlanAndSlot,
            $freebieRedeemScheduleByIdx,
            $bookingAgentSelection,
            $oldApptDate,
            $previousCustomerId,
            $previousPhone
        ) {
            /** @var Appointment $lockedAppt */
            $lockedAppt = Appointment::whereKey($appointment->id)->lockForUpdate()->firstOrFail();

            if (
                $lockedAppt->sale()->exists()
                || $lockedAppt->paid_at !== null
                || strtolower((string) $lockedAppt->status) === 'completed'
            ) {
                $txConflict = [
                    'reason' => 'paid_locked',
                    'field' => 'status',
                    'message' => 'Checked-out appointments cannot be modified.',
                ];

                return;
            }

            if (!empty($involvedStaffIds)) {
                Staff::whereIn('id', $involvedStaffIds)->orderBy('id')->lockForUpdate()->get();
            }

            // Server-side double-booking + skill + shift/overtime check inside the lock,
            // explicitly excluding this appointment's own existing child slots.
            $conflict = $this->conflictValidator()->validateBookingOperation(
                (string) $request->branch,
                Carbon::parse($appointmentDate),
                $validationSlices,
                'book',
                $isUnscheduled,
                $lockedAppt->id,
                null
            );

            if ($conflict !== null && !$this->shouldBypassSoftConflict($request, $conflict)) {
                $txConflict = $conflict;

                return;
            }

            $customer = $this->findOrCreateCustomer($phone, $request->customer_name);
            $lifetimeRevenue = $this->calculateVerifiedLifetimeRevenue($customer?->id, $phone);

            // 1. Cleanly remove / restore existing combo & freebie child records while preserving
            //    reusable standalone appointment_services rows keyed by their pivot row id.
            $existingStandaloneById = $lockedAppt->appointmentServices()
                ->where('is_pending', false)
                ->whereNull('client_package_id')
                ->whereNull('combo_id')
                ->whereNull('combo_name')
                ->whereNull('freebie_package_id')
                ->where('is_freebie_redemption', false)
                ->get()
                ->keyBy('id');

            $oldLineIds = $lockedAppt->appointmentServices()->pluck('id')->all();
            if (!empty($oldLineIds)) {
                $oldRedemptions = ClientPackageService::whereIn('appointment_service_id', $oldLineIds)->get();
                $affectedExternalPkgIds = $oldRedemptions->pluck('client_package_id')->unique()->filter()->values();
                if ($oldRedemptions->isNotEmpty()) {
                    ClientPackageService::whereIn('id', $oldRedemptions->pluck('id'))->delete();
                }
                foreach (ClientPackage::whereIn('id', $affectedExternalPkgIds)->where('appointment_id', '!=', $lockedAppt->id)->get() as $extPkg) {
                    $extPkg->refreshStatus();
                }
            }

            $originatingPackages = ClientPackage::where('appointment_id', $lockedAppt->id)->get();
            foreach ($originatingPackages as $origPkg) {
                $origPkg->services()->delete();
                $origPkg->delete();
            }

            if (\Illuminate\Support\Facades\Schema::hasTable('client_freebie_credits')) {
                ClientFreebieCredit::where('anchor_appointment_id', $lockedAppt->id)->delete();

                ClientFreebieCredit::where('redemption_appointment_id', $lockedAppt->id)
                    ->where('anchor_appointment_id', '!=', $lockedAppt->id)
                    ->update([
                        'status' => ClientFreebieCredit::STATUS_AVAILABLE,
                        'redeemed_service_id' => null,
                        'redemption_appointment_id' => null,
                        'redemption_appointment_service_id' => null,
                        'redeemed_at' => null,
                    ]);
            }

            // Delete non-standalone lines now; standalone lines are updated in place by pivot_id below
            // and only removed rows are deleted.
            $standaloneIdPool = $existingStandaloneById->keys()->all();
            AppointmentService::where('appointment_id', $lockedAppt->id)
                ->when(!empty($standaloneIdPool), fn ($q) => $q->whereNotIn('id', $standaloneIdPool))
                ->delete();

            // 2. Update parent appointment header fields
            $lockedAppt->update([
                'appointment_datetime' => $startTime ? $startTime : Carbon::parse($appointmentDate)->startOfDay(),
                'booking_date' => $appointmentDate,
                'start_time' => $startTime ? $startTime->format('H:i:s') : null,
                'branch' => (string) $request->branch,
                'staff_id' => $staffId ? (int) $staffId : null,
                'booking_agent_id' => $bookingAgentSelection['booking_agent_id'] ?? null,
                'booking_agent_type' => $bookingAgentSelection['booking_agent_type'] ?? null,
                'customer_name' => $request->customer_name,
                'phone' => $phone,
                'customer_id' => $customer?->id,
                'lifetime_revenue' => $lifetimeRevenue,
                'notes' => $request->input('notes'),
                'service_name' => $services,
                'combo_id' => $resolvedComboId,
                'combo_name' => $resolvedComboName,
                'freebie_package_id' => null,
                'is_freebie_redemption' => false,
                'decide_in_salon' => $isDecideInSalon,
                'hold_duration' => $isDecideInSalon ? 60 : null,
                'price' => ($isDecideInSalon || $isPureFreebieRedemptionBooking) ? 0 : ($request->price ?? 0),
                'original_price' => ($isDecideInSalon || $isPureFreebieRedemptionBooking) ? 0 : ($request->price ?? 0),
                'discount_amount' => 0,
            ]);

            // 3. Persist standalone services keyed by pivot row id (update existing, insert added duplicates, delete only removed)
            $this->syncStandaloneServiceLineItems(
                $lockedAppt,
                $existingStandaloneById,
                $serviceNames,
                $rawStandalonePivotIds,
                $staffId ? (int) $staffId : null,
                $startTime,
                $request->service_price ?? [],
                $request->service_discount_reason ?? [],
                $standaloneScheduleByIdx,
                $standalonePricings
            );

            if (!empty($freebieAnchorPlans) && $customer) {
                $this->freebieService()->persistAnchorPurchasePlans(
                    $lockedAppt,
                    $customer,
                    $freebieAnchorPlans,
                    $freebieAnchorScheduleByPlan,
                    $freebieSlotScheduleByPlanAndSlot,
                    $appointmentDate
                );
            }

            if (!empty($freebieRedemptionPlans)) {
                $this->freebieService()->persistFreebieRedemptionPlans(
                    $lockedAppt,
                    $freebieRedemptionPlans,
                    $freebieRedeemScheduleByIdx,
                    $isPureFreebieRedemptionBooking
                );
            }

            if (!empty($redemptionPlans) || !empty($packagePlans)) {
                $lastLine = $lockedAppt->appointmentServices()->where('is_pending', false)->whereNotNull('start_time')->orderByDesc('start_time')->first();
                $cursor = $startTime ? ($lastLine ? $lastLine->end_time : $startTime) : null;

                foreach ($redemptionPlans as $rIdx => $plan) {
                    $service = $plan['service'];
                    $package = $plan['client_package'];
                    $sliceMeta = $redemptionScheduleByIdx[$rIdx] ?? null;
                    $assignedStaffId = $sliceMeta['staff_id'] ?? $plan['staff_id'] ?? ($staffId ? (int) $staffId : null);
                    $sliceCursor = $sliceMeta ? $sliceMeta['start'] : $cursor;

                    $appointmentService = $this->addRedeemedServiceLine(
                        $lockedAppt,
                        $service,
                        $package->combo_name,
                        $sliceCursor,
                        $assignedStaffId,
                        $package->combo_id,
                        $package->id,
                        $sliceMeta['sort_order'] ?? 0,
                        (bool) ($sliceMeta['is_parallel'] ?? false)
                    );

                    if (!$sliceMeta) {
                        $cursor = $sliceCursor;
                    }

                    $existingPendingRow = ClientPackageService::where('client_package_id', $package->id)
                        ->where('service_id', $service->id)
                        ->where('status', 'pending')
                        ->first();

                    if ($existingPendingRow) {
                        $existingPendingRow->update([
                            'service_name' => $service->name,
                            'status' => 'redeemed',
                            'redeemed_at' => now(),
                            'appointment_service_id' => $appointmentService->id,
                        ]);
                    } else {
                        ClientPackageService::create([
                            'client_package_id' => $package->id,
                            'service_id' => $service->id,
                            'service_name' => $service->name,
                            'status' => 'redeemed',
                            'redeemed_at' => now(),
                            'appointment_service_id' => $appointmentService->id,
                        ]);
                    }
                    $package->refreshStatus();
                }

                if (!empty($packagePlans) && $customer) {
                    $this->createPackagePurchases($lockedAppt, $customer, $packagePlans, $cursor, $comboScheduleByPlanAndSvc);
                }
            }

            $createdLines = $lockedAppt->appointmentServices()->get();
            $activeLines = $createdLines->where('is_pending', false)->values();
            if (
                $activeLines->isNotEmpty()
                && empty($packagePlans)
                && empty($redemptionPlans)
                && empty($freebieAnchorPlans)
                && empty($freebieRedemptionPlans)
            ) {
                $linesSum = (float) $activeLines->sum(fn ($s) => $s->final_price);
                $firstLine = $activeLines->first();
                if (
                    $linesSum == 0.0
                    && $activeLines->count() === 1
                    && (float) $firstLine->discount_amount == 0.0
                    && (float) ($firstLine->original_price ?? 0) == 0.0
                    && $request->filled('price')
                    && (float) $request->price > 0
                ) {
                    $firstLine->update([
                        'price' => (float) $request->price,
                        'original_price' => (float) $request->price,
                    ]);
                }
            }

            if ($createdLines->isNotEmpty() || !empty($packagePlans) || !empty($redemptionPlans) || !empty($freebieAnchorPlans) || !empty($freebieRedemptionPlans)) {
                $lockedAppt->syncFromServices();
            } elseif ($isDecideInSalon) {
                $lockedAppt->update([
                    'price' => 0,
                    'decide_in_salon' => true,
                    'hold_duration' => 60,
                    'service_name' => 'Decide in Salon',
                    'combo_id' => null,
                    'combo_name' => null,
                ]);
            }

            // 4. Recalculate overtime flags + sync leads & 14-day Ad Lead revenue attribution
            $this->conflictValidator()->syncAppointmentOvertime($lockedAppt);

            if (!in_array(strtolower((string) ($lockedAppt->status ?? 'pending')), ['cancelled', 'no_show'], true)) {
                $this->markAppointmentLeadsAsBooked($lockedAppt);
            }

            $this->syncAdLeadAttributionForAppointment($lockedAppt, $oldApptDate, $previousCustomerId, $previousPhone);
        });

        if ($txConflict !== null) {
            return $this->conflictValidator()->toResponse($request, $txConflict, true);
        }

        $appointment->refresh();

        return response()->json([
            'success' => true,
            'message' => 'Booking updated successfully.',
            'redirect' => $request->input('then') === 'checkout'
                ? route('appointments.revenue.payment', $appointment->id)
                : null,
            'appointment' => [
                'id' => $appointment->id,
                'customer_name' => $appointment->customer_name,
                'service_name' => $appointment->service_name,
                'combo_id' => $appointment->combo_id,
                'combo_name' => $appointment->display_combo_name,
                'is_custom_combo' => (bool) $appointment->is_custom_combo,
                'original_combo_price' => $appointment->original_combo_price !== null ? (float) $appointment->original_combo_price : null,
                'combo_override_reason' => $appointment->combo_override_reason,
                'freebie_package_id' => $appointment->freebie_package_id,
                'is_freebie_redemption' => (bool) $appointment->is_freebie_redemption,
                'is_combo_tbd' => $appointment->is_combo_tbd,
                'decide_in_salon' => (bool) $appointment->decide_in_salon,
                'hold_duration' => $appointment->effective_hold_duration,
                'visit_span_minutes' => $appointment->visit_span_minutes,
                'price' => (float) $appointment->price,
                'original_price' => (float) ($appointment->original_price ?? $appointment->price),
                'discount_amount' => (float) ($appointment->discount_amount ?? 0),
                'branch' => $appointment->branch,
                'branch_label' => $appointment->branch_label,
                'staff_id' => $appointment->staff_id,
                'booking_agent_label' => $appointment->booking_agent_display_name,
                'status' => $appointment->status,
                'is_overtime' => (bool) $appointment->is_overtime,
                'overtime_minutes' => (int) ($appointment->overtime_minutes ?? 0),
            ],
        ]);
    }

    /**
     * Move an appointment to a new date/time and, optionally, a different
     * staff member. Used by both calendar drag-and-drop (including dragging
     * from the Unscheduled Queue sidebar) and the drawer's manual
     * "Reschedule" quick action.
     */
    public function reschedule(Request $request, Appointment $appointment)
    {
        if ($appointment->sale()->exists()) {
            return $this->rejectPaidBookingMutation($request, true);
        }

        // Accept both `branch` and `branch_id` aliases cleanly (preserving invalid values so validation rejects them).
        if (!$request->filled('branch') && $request->filled('branch_id')) {
            $rawBranchId = $request->input('branch_id');
            $normalizedFromId = is_string($rawBranchId) ? Customer::normalizeBranch($rawBranchId) : null;
            $request->merge(['branch' => $normalizedFromId ?? $rawBranchId]);
        }

        $this->normalizeRequestBranch($request, false);

        if (!$request->filled('booking_date') && $request->filled('date')) {
            $request->merge(['booking_date' => $request->input('date')]);
        }
        if (!$request->filled('start_time') && $request->filled('time')) {
            $request->merge(['start_time' => $request->input('time')]);
        }

        $request->validate([
            'appointment_datetime' => 'required_without:start_time|nullable|date',
            'start_time' => 'required_without:appointment_datetime|nullable|string',
            'booking_date' => 'nullable|date',
            'staff_id' => 'nullable|exists:staff,id',
            'branch' => 'nullable|in:old_airport,wakrah',
            'branch_id' => 'nullable|string',
            'duration' => 'nullable|integer|min:5|max:720',
            'appointment_service_id' => 'nullable|integer|exists:appointment_services,id',
            'client_package_id' => 'nullable|integer|exists:client_packages,id',
        ]);

        $wasUnscheduled = $appointment->start_time === null;
        $previousStaffId = $appointment->staff_id;
        $previousBranch = Customer::normalizeBranch($appointment->branch) ?? 'old_airport';
        $oldStart = $appointment->appointment_date->copy();

        if ($request->filled('appointment_datetime')) {
            $newStart = Carbon::parse($request->appointment_datetime);
        } else {
            $baseDate = $request->booking_date
                ?: ($appointment->booking_date ?: $appointment->appointment_date->toDateString());
            $newStart = Carbon::parse($baseDate . ' ' . $request->start_time);
        }

        $branch = Customer::normalizeBranch($request->branch ?: $appointment->branch) ?? 'old_airport';
        $branchChanged = $branch !== $previousBranch;

        if ($request->exists('staff_id')) {
            $staffId = $request->filled('staff_id') ? (int) $request->input('staff_id') : null;
        } elseif ($branchChanged) {
            // When moving to a new branch without explicitly choosing a specialist, keep current staff
            // ONLY if they belong to the target branch ('both' or matching branch); otherwise unassign cleanly.
            $existingStaff = $appointment->staff_id ? Staff::find((int) $appointment->staff_id) : null;
            $staffId = ($existingStaff && $this->conflictValidator()->staffMatchesBranch($existingStaff, $branch))
                ? (int) $existingStaff->id
                : null;
        } else {
            $staffId = $appointment->staff_id ? (int) $appointment->staff_id : null;
        }
        $requestedDuration = $request->filled('duration') ? (int) $request->input('duration') : null;
        $targetServiceLineId = $request->filled('appointment_service_id')
            ? (int) $request->input('appointment_service_id')
            : null;
        $targetClientPackageId = $request->filled('client_package_id')
            ? (int) $request->input('client_package_id')
            : null;

        $serviceLines = $appointment->appointmentServices()
            ->where('is_pending', false)
            ->orderBy('sort_order')
            ->orderBy('start_time')
            ->orderBy('id')
            ->get();
        $undecidedCombos = $appointment->undecidedComboPackages();
        $totalBookingSlices = $serviceLines->count() + $undecidedCombos->count();

        // Single undecided ("Decide in Salon") Combo slice drag / resize:
        // Reassign ONLY that combo hold slice, skip skill-mismatch checks, and exclude sibling slices / parent appointment.
        if ($targetClientPackageId !== null) {
            /** @var ?ClientPackage $targetPkg */
            $targetPkg = $undecidedCombos->firstWhere('id', $targetClientPackageId);
            if (!$targetPkg) {
                return response()->json([
                    'success' => false,
                    'reason' => 'validation',
                    'message' => 'Selected Decide in Salon combo slice was not found on this booking.',
                ], 422);
            }

            $targetDuration = $requestedDuration ?? (int) ($targetPkg->hold_duration ?: ($targetPkg->combo?->effective_duration ?? 60));
            $targetStaffId = $request->exists('staff_id')
                ? $staffId
                : ($targetPkg->hold_staff_id ? (int) $targetPkg->hold_staff_id : $staffId);

            $comboSliceConflict = $this->conflictValidator()->validateBookingOperation(
                $branch,
                $newStart->copy()->startOfDay(),
                [[
                    'staff_id' => $targetStaffId,
                    'start' => $newStart->copy(),
                    'duration' => $targetDuration,
                    'is_parallel' => false,
                    'service_names' => [], // Undecided ("Decide in Salon") combo has no concrete services yet — skip skill validation
                ]],
                'reschedule',
                false,
                $appointment->id,
                null,
                $targetPkg->id
            );

            if ($comboSliceConflict !== null && !$this->shouldBypassSoftConflict($request, $comboSliceConflict)) {
                return $this->conflictValidator()->toResponse($request, $comboSliceConflict, true);
            }

            $wasCancelledOrNoShow = in_array(strtolower((string) ($appointment->status ?? '')), ['cancelled', 'no_show'], true);
            $isStandaloneSingleComboHold = $serviceLines->isEmpty() && $undecidedCombos->count() === 1;

            DB::transaction(function () use (
                $appointment,
                $targetPkg,
                $newStart,
                $targetDuration,
                $targetStaffId,
                $branch,
                $oldStart,
                $wasUnscheduled,
                $wasCancelledOrNoShow,
                $isStandaloneSingleComboHold
            ) {
                $targetPkg->update([
                    'hold_staff_id' => $targetStaffId,
                    'hold_start_time' => $newStart->copy(),
                    'hold_duration' => $targetDuration,
                ]);

                if ($isStandaloneSingleComboHold) {
                    $parentUpdates = [
                        'appointment_datetime' => $newStart->copy(),
                        'booking_date' => $newStart->toDateString(),
                        'start_time' => $newStart->format('H:i:s'),
                        'staff_id' => $targetStaffId,
                        'branch' => $branch,
                        'hold_duration' => $targetDuration,
                    ];
                    if ($wasCancelledOrNoShow) {
                        $parentUpdates['status'] = 'pending';
                    }
                    $appointment->update($parentUpdates);
                    if ($wasCancelledOrNoShow) {
                        $this->restoreCancelledOriginatingPackages($appointment);
                    }
                } else {
                    $parentUpdates = [];
                    if ($wasUnscheduled) {
                        $parentUpdates['appointment_datetime'] = $newStart->copy();
                        $parentUpdates['booking_date'] = $newStart->toDateString();
                        $parentUpdates['start_time'] = $newStart->format('H:i:s');
                    }
                    if ($appointment->branch !== $branch) {
                        $parentUpdates['branch'] = $branch;
                    }
                    if ($wasCancelledOrNoShow) {
                        $parentUpdates['status'] = 'pending';
                    }
                    if (!empty($parentUpdates)) {
                        $appointment->update($parentUpdates);
                    }
                    if ($wasCancelledOrNoShow) {
                        $this->restoreCancelledOriginatingPackages($appointment);
                    }
                }

                $this->conflictValidator()->syncAppointmentOvertime($appointment);
                $this->freebieService()->syncAnchorExpiryOnReschedule($appointment);
                $this->markAppointmentLeadsAsBooked($appointment);
                $this->syncAdLeadAttributionForAppointment($appointment, $oldStart);
            });

            return response()->json([
                'success' => true,
                'message' => $isStandaloneSingleComboHold
                    ? ($wasUnscheduled ? 'Booking scheduled onto calendar' : 'Appointment rescheduled')
                    : 'Combo slice rescheduled',
            ]);
        }

        // Single-slice drag / resize on a multi-slice booking (including mixed concrete + Decide in Salon combo):
        // update ONLY that slice without corrupting sibling slices or resetting the locked package price.
        if ($targetServiceLineId !== null && $totalBookingSlices > 1) {
            /** @var ?AppointmentService $targetLine */
            $targetLine = $serviceLines->firstWhere('id', $targetServiceLineId);
            if (!$targetLine) {
                return response()->json([
                    'success' => false,
                    'reason' => 'validation',
                    'message' => 'Selected service slice was not found on this booking.',
                ], 422);
            }

            $targetDuration = $requestedDuration ?? (int) ($targetLine->duration ?: 30);
            $targetStaffId = $request->exists('staff_id')
                ? $staffId
                : ($targetLine->staff_id ? (int) $targetLine->staff_id : $staffId);
            $lineIsPlaceholder = in_array(
                strtolower(trim((string) $targetLine->name)),
                BookingConflictValidator::PLACEHOLDER_SERVICE_NAMES,
                true
            );
            $siblingSharesTargetStaff = $targetStaffId !== null && $serviceLines
                ->where('id', '!=', $targetLine->id)
                ->contains(fn (AppointmentService $l) => (int) $l->staff_id === (int) $targetStaffId);

            $singleSliceConflict = $this->conflictValidator()->validateBookingOperation(
                $branch,
                $newStart->copy()->startOfDay(),
                [[
                    'staff_id' => $targetStaffId,
                    'start' => $newStart->copy(),
                    'duration' => $targetDuration,
                    'is_parallel' => false,
                    'service_names' => (!$lineIsPlaceholder && $targetLine->name) ? [$targetLine->name] : [],
                ]],
                'reschedule',
                false,
                $siblingSharesTargetStaff ? null : $appointment->id,
                $targetLine->id
            );

            if ($singleSliceConflict !== null && !$this->shouldBypassSoftConflict($request, $singleSliceConflict)) {
                return $this->conflictValidator()->toResponse($request, $singleSliceConflict, true);
            }

            $wasCancelledOrNoShow = in_array(strtolower((string) ($appointment->status ?? '')), ['cancelled', 'no_show'], true);

            DB::transaction(function () use ($appointment, $targetLine, $newStart, $targetDuration, $targetStaffId, $branch, $oldStart, $wasCancelledOrNoShow) {
                $targetLine->update([
                    'start_time' => $newStart->copy(),
                    'duration' => $targetDuration,
                    'staff_id' => $targetStaffId,
                ]);

                $orderedActive = $appointment->appointmentServices()
                    ->where('is_pending', false)
                    ->get()
                    ->sortBy(fn (AppointmentService $s) => sprintf(
                        '%015d_%05d_%010d',
                        $s->start_time ? $s->start_time->getTimestamp() : 0,
                        (int) ($s->sort_order ?? 0),
                        (int) $s->id
                    ))
                    ->values();

                $prevStartTs = null;
                $prevStaffId = null;
                foreach ($orderedActive as $idx => $sliceLine) {
                    $curStartTs = $sliceLine->start_time ? $sliceLine->start_time->getTimestamp() : null;
                    $curStaffId = $sliceLine->staff_id ? (int) $sliceLine->staff_id : null;
                    $isPar = $idx > 0
                        && $curStartTs !== null
                        && $prevStartTs !== null
                        && $curStartTs === $prevStartTs
                        && ($curStaffId === null || $curStaffId !== $prevStaffId);

                    if ((int) $sliceLine->sort_order !== $idx || (bool) $sliceLine->is_parallel !== $isPar) {
                        $sliceLine->update([
                            'sort_order' => $idx,
                            'is_parallel' => $isPar,
                        ]);
                    }
                    $prevStartTs = $curStartTs;
                    $prevStaffId = $curStaffId;
                }

                if ($appointment->branch !== $branch) {
                    $appointment->branch = $branch;
                }
                if ($wasCancelledOrNoShow) {
                    $appointment->status = 'pending';
                    $appointment->save();
                    $this->restoreCancelledOriginatingPackages($appointment);
                }
                $appointment->syncFromServices();
                $this->conflictValidator()->syncAppointmentOvertime($appointment);
                $this->freebieService()->syncAnchorExpiryOnReschedule($appointment);
                $this->markAppointmentLeadsAsBooked($appointment);
                $this->syncAdLeadAttributionForAppointment($appointment, $oldStart);
            });

            return response()->json([
                'success' => true,
                'message' => 'Service slice rescheduled',
            ]);
        }

        $isMultiService = $serviceLines->count() > 1;
        $rawApptServiceName = trim((string) $appointment->service_name);
        $isPlaceholderService = in_array(strtolower($rawApptServiceName), ['', 'decide in salon', 'choose in salon', 'services tbd in salon'], true);

        $minuteDelta = $oldStart->diffInMinutes($newStart, false);
        $plannedLineUpdates = [];
        $validationSlices = [];

        if ($serviceLines->isNotEmpty()) {
            $lineCount = $serviceLines->count();
            $otherLinesDurationSum = ($requestedDuration !== null && $lineCount > 1)
                ? (int) $serviceLines->slice(0, $lineCount - 1)->sum(fn ($l) => $l->duration ?: 30)
                : 0;

            if ($wasUnscheduled || $branchChanged) {
                // When scheduling from the queue OR moving to a different branch, reassign all slices
                // cleanly to the chosen target branch specialist (chaining sequentially so parallel
                // old-branch slices never collide on the single new-branch specialist).
                $reassignedTimeline = BookingConflictValidator::computeSliceTimeline(
                    $newStart->copy(),
                    $serviceLines->values()->map(function (AppointmentService $line, int $idx) use ($isMultiService, $previousStaffId, $staffId, $requestedDuration, $lineCount, $otherLinesDurationSum, $branchChanged) {
                        $isLastLine = ($idx === $lineCount - 1);
                        $dur = $requestedDuration !== null
                            ? ($lineCount === 1 ? $requestedDuration : ($isLastLine ? max(5, $requestedDuration - $otherLinesDurationSum) : (int) ($line->duration ?: 30)))
                            : (int) ($line->duration ?: 30);
                        $preserveSecondaryStylist = !$branchChanged
                            && $isMultiService
                            && $line->staff_id !== null
                            && ($previousStaffId === null || (int) $line->staff_id !== (int) $previousStaffId);
                        $effStaff = $preserveSecondaryStylist ? (int) $line->staff_id : $staffId;

                        return [
                            'line' => $line,
                            'duration' => $dur,
                            'staff_id' => $effStaff,
                            'sort_order' => (int) ($line->sort_order ?? $idx),
                            'is_parallel' => $branchChanged ? false : ((bool) $line->is_parallel && ($idx > 0)),
                        ];
                    })->all()
                );

                foreach ($reassignedTimeline['slices'] as $cSlice) {
                    $line = $cSlice['line'];
                    $validationSlices[] = [
                        'staff_id' => $cSlice['staff_id'],
                        'start' => $cSlice['start'],
                        'duration' => $cSlice['duration'],
                        'is_parallel' => (bool) $cSlice['is_parallel'],
                        'service_names' => $line->name ? [$line->name] : [],
                    ];
                    $plannedLineUpdates[] = [
                        'line' => $line,
                        'start_time' => $cSlice['start'],
                        'duration' => $cSlice['duration'],
                        'staff_id' => $cSlice['staff_id'],
                        'is_parallel' => (bool) $cSlice['is_parallel'],
                    ];
                }
            } else {
                $cursor = $newStart->copy();
                foreach ($serviceLines->values() as $idx => $line) {
                    $isLastLine = ($idx === $lineCount - 1);
                    if ($requestedDuration !== null) {
                        $lineStart = $cursor->copy();
                        $lineDuration = $lineCount === 1
                            ? $requestedDuration
                            : ($isLastLine ? max(5, $requestedDuration - $otherLinesDurationSum) : (int) ($line->duration ?: 30));
                    } else {
                        $lineStart = $line->start_time
                            ? Carbon::parse($line->start_time)->addMinutes($minuteDelta)
                            : $cursor->copy();
                        $lineDuration = (int) ($line->duration ?: 30);
                    }

                    $preserveSecondaryStylist = $isMultiService
                        && $line->staff_id !== null
                        && ($previousStaffId === null || (int) $line->staff_id !== (int) $previousStaffId);

                    $effectiveLineStaffId = $preserveSecondaryStylist
                        ? (int) $line->staff_id
                        : $staffId;

                    $validationSlices[] = [
                        'staff_id' => $effectiveLineStaffId,
                        'start' => $lineStart->copy(),
                        'duration' => $lineDuration,
                        'is_parallel' => (bool) $line->is_parallel,
                        'service_names' => $line->name ? [$line->name] : [],
                    ];

                    $plannedLineUpdates[] = [
                        'line' => $line,
                        'start_time' => $lineStart,
                        'duration' => $lineDuration,
                        'staff_id' => $effectiveLineStaffId,
                    ];

                    $cursor = $lineStart->copy()->addMinutes($lineDuration);
                }
            }
        } else {
            $isComboHold = ($appointment->combo_id || $appointment->display_combo_name) && $isPlaceholderService;
            $isDecideHold = !$isComboHold && ((bool) $appointment->decide_in_salon || strtolower($rawApptServiceName) === 'decide in salon');

            $duration = $requestedDuration
                ?? ($isComboHold
                    ? (int) ($appointment->hold_duration ?: ($appointment->combo?->effective_duration ?? 60))
                    : ($isDecideHold
                        ? $appointment->effective_hold_duration
                        : $this->totalServiceDuration(explode(',', (string) $appointment->service_name))));

            $validationSlices[] = [
                'staff_id' => $staffId,
                'start' => $newStart->copy(),
                'duration' => (int) $duration,
                'service_names' => ($isPlaceholderService || $isDecideHold) ? [] : explode(',', (string) $appointment->service_name),
            ];
        }

        $conflict = $this->conflictValidator()->validateBookingOperation(
            $branch,
            $newStart->copy()->startOfDay(),
            $validationSlices,
            'reschedule',
            false,
            $appointment->id,
            null
        );

        if ($conflict !== null && !$this->shouldBypassSoftConflict($request, $conflict)) {
            return $this->conflictValidator()->toResponse($request, $conflict, true);
        }

        DB::transaction(function () use ($appointment, $newStart, $staffId, $branch, $branchChanged, $plannedLineUpdates, $undecidedCombos, $wasUnscheduled, $previousStaffId, $minuteDelta, $oldStart, $requestedDuration) {
            $updatePayload = [
                'appointment_datetime' => $newStart,
                'booking_date' => $newStart->toDateString(),
                'start_time' => $newStart->format('H:i:s'),
                'staff_id' => $staffId,
                'branch' => $branch,
            ];

            if ($requestedDuration !== null && empty($plannedLineUpdates)) {
                $updatePayload['hold_duration'] = $requestedDuration;
            }

            $wasCancelledOrNoShow = in_array(strtolower((string) ($appointment->status ?? '')), ['cancelled', 'no_show'], true);
            if ($wasCancelledOrNoShow) {
                $updatePayload['status'] = 'pending';
            }

            $appointment->update($updatePayload);

            $afterConcreteEnd = $newStart->copy();
            foreach ($plannedLineUpdates as $item) {
                /** @var AppointmentService $line */
                $line = $item['line'];
                $linePayload = [
                    'start_time' => $item['start_time'],
                    'staff_id' => $item['staff_id'],
                ];
                if (array_key_exists('is_parallel', $item)) {
                    $linePayload['is_parallel'] = (bool) $item['is_parallel'];
                }
                if ($requestedDuration !== null) {
                    $linePayload['duration'] = $item['duration'];
                }
                $line->update($linePayload);

                $lineEnd = $item['start_time']->copy()->addMinutes(max(1, (int) $item['duration']));
                if ($lineEnd->gt($afterConcreteEnd)) {
                    $afterConcreteEnd = $lineEnd;
                }
            }

            // Keep any undecided ("Decide in Salon") Combo holds synced when the whole booking is rescheduled
            foreach ($undecidedCombos as $pkg) {
                $pkgDuration = ($requestedDuration !== null && empty($plannedLineUpdates) && $undecidedCombos->count() === 1)
                    ? $requestedDuration
                    : (int) ($pkg->hold_duration ?: ($pkg->combo?->effective_duration ?? 60));

                $preserveSecondary = !$branchChanged
                    && !empty($plannedLineUpdates)
                    && $pkg->hold_staff_id !== null
                    && ($previousStaffId === null || (int) $pkg->hold_staff_id !== (int) $previousStaffId);
                $pkgStaffId = $preserveSecondary ? (int) $pkg->hold_staff_id : $staffId;

                $pkgStart = (!$wasUnscheduled && !$branchChanged && $pkg->hold_start_time)
                    ? Carbon::parse($pkg->hold_start_time)->addMinutes($minuteDelta)
                    : $afterConcreteEnd->copy();

                $pkg->update([
                    'hold_staff_id' => $pkgStaffId,
                    'hold_start_time' => $pkgStart,
                    'hold_duration' => $pkgDuration,
                ]);
                $afterConcreteEnd = $pkgStart->copy()->addMinutes(max(1, $pkgDuration));
            }

            if ($wasCancelledOrNoShow) {
                $this->restoreCancelledOriginatingPackages($appointment);
            }

            if ($requestedDuration !== null && !empty($plannedLineUpdates)) {
                $appointment->syncFromServices();
            }

            $this->conflictValidator()->syncAppointmentOvertime($appointment);
            $this->freebieService()->syncAnchorExpiryOnReschedule($appointment);
            $this->markAppointmentLeadsAsBooked($appointment);
            $this->syncAdLeadAttributionForAppointment($appointment, $oldStart);
        });

        $appointment->refresh();
        $targetBranchLabel = self::BRANCH_LABELS[$branch] ?? $appointment->branch_label;
        $confirmMessage = $wasUnscheduled
            ? 'Booking scheduled onto calendar'
            : ($branchChanged
                ? sprintf('Rescheduled to %s — %s at %s', $targetBranchLabel, $newStart->format('D, j M'), $newStart->format('g:i A'))
                : 'Appointment rescheduled');

        return response()->json([
            'success' => true,
            'message' => $confirmMessage,
            'branch_changed' => $branchChanged,
            'appointment' => [
                'id' => (int) $appointment->id,
                'branch' => $appointment->branch,
                'branch_id' => $appointment->branch,
                'branch_label' => $targetBranchLabel,
                'date' => $newStart->format('Y-m-d'),
                'time' => $newStart->format('H:i'),
                'staff_id' => $appointment->staff_id ? (int) $appointment->staff_id : null,
            ],
        ]);
    }

    /**
     * Build the itemized service lines for an appointment from its real
     * line items (appointment_services), including any per-service price
     * overrides/discounts applied from the drawer. This is the authoritative
     * "what are we charging for" breakdown used by the checkout drawer.
     */
    private function appointmentServiceItems(Appointment $appointment): array
    {
        $appointment->loadMissing('appointmentServices.clientPackageService.clientPackage');
        $allLines = $appointment->appointmentServices;
        $lines = $allLines->where('is_pending', false)->values();

        if ($lines->isEmpty()) {
            if ($allLines->isNotEmpty() || $appointment->combo_id || $appointment->display_combo_name) {
                return [];
            }

            // Fallback for any row that somehow has no line items yet.
            $names = array_values(array_filter(
                array_map('trim', explode(',', (string) $appointment->service_name)),
                fn ($n) => $n !== '' && !in_array(strtolower($n), ['decide in salon', 'choose in salon', 'services tbd in salon'], true)
            ));
            if (empty($names)) {
                return [];
            }

            $catalog = Service::whereIn('name', $names)->get()->keyBy('name');

            return collect($names)->map(fn ($name) => [
                'id' => null,
                'service_id' => $catalog->get($name)->id ?? null,
                'name' => $name,
                'combo_name' => null,
                'price' => $catalog->get($name)->price ?? 0,
                'original_price' => $catalog->get($name)->price ?? 0,
                'discount_type' => null,
                'discount_value' => 0.0,
                'discount_amount' => 0,
                'discount_reason' => null,
                'duration' => $catalog->get($name)->duration ?? 0,
                'staff_id' => $appointment->staff_id,
                'is_package_redemption' => false,
                'client_package_service_id' => null,
            ])->values()->all();
        }

        return $lines->map(function ($s) {
            $isPkg = $s->isPackageRedemptionLine();
            $resolvedComboName = $s->combo_name
                ?: $s->clientPackageService?->clientPackage?->combo_name
                ?: ((is_string($s->discount_reason) && preg_match('/^Redeemed from (.+) package$/i', trim($s->discount_reason), $m)) ? trim($m[1]) : null);

            $rawReason = trim((string) ($s->discount_reason ?? ''));
            $cleanReason = ($rawReason !== '' && stripos($rawReason, 'Anchor package:') !== 0) ? $rawReason : null;
            $normDiscountType = $s->discount_type === 'flat' ? 'fixed' : $s->discount_type;

            return [
                'id' => $s->id,
                'service_id' => $s->service_id,
                'name' => $s->name,
                'combo_name' => $resolvedComboName,
                'price' => $s->final_price,
                'original_price' => (float) ($s->original_price ?? $s->price),
                'discount_type' => $isPkg ? null : $normDiscountType,
                'discount_value' => $isPkg ? 0.0 : (float) $s->discount_value,
                'discount_amount' => $isPkg ? 0.0 : (float) $s->discount_amount,
                'discount_reason' => $isPkg ? $s->discount_reason : $cleanReason,
                'duration' => $s->duration,
                'staff_id' => $s->staff_id,
                'is_package_redemption' => $isPkg,
                'client_package_service_id' => $s->clientPackageService?->id,
            ];
        })->values()->all();
    }

    /**
     * Validate and resolve standalone service pricing & discounts strictly server-side
     * before writing any appointment rows.
     *
     * @return array{0: array<int, array>, 1: ?string}
     */
    private function resolveStandaloneServicePricings(
        array $serviceNames,
        Request $request,
        $catalog,
        $catalogById = null,
        array $explicitServiceIds = []
    ): array {
        $rawPrices = (array) $request->input('service_price', []);
        $rawDiscountTypes = (array) $request->input('service_discount_type', []);
        $rawDiscountValues = (array) $request->input('service_discount_value', []);
        $rawDiscountReasons = (array) $request->input('service_discount_reason', []);

        $resolved = [];
        foreach ($serviceNames as $index => $name) {
            $explicitId = isset($explicitServiceIds[$index]) && $explicitServiceIds[$index] !== ''
                ? (int) $explicitServiceIds[$index]
                : null;
            $svc = ($explicitId && $catalogById && $catalogById->has($explicitId))
                ? $catalogById->get($explicitId)
                : $catalog->get($name);
            $catalogPrice = (float) ($svc->price ?? 0);

            $pricing = LineDiscountCalculator::resolve(
                $catalogPrice,
                isset($rawDiscountTypes[$index]) ? (string) $rawDiscountTypes[$index] : null,
                $rawDiscountValues[$index] ?? null,
                $rawPrices[$index] ?? null,
                isset($rawDiscountReasons[$index]) ? (string) $rawDiscountReasons[$index] : null,
                $name
            );

            if ($pricing['error'] !== null) {
                return [[], $pricing['error']];
            }

            $resolved[$index] = $pricing;
        }

        return [$resolved, null];
    }

    /**
     * Create line items for a freshly booked appointment, stacking each
     * service sequentially from the appointment's start time. $customPrices,
     * $discountReasons, and optional $resolvedPricings are index-aligned with
     * $serviceNames. original_price records the pre-discount base price and
     * price stores the net discounted amount.
     */
    private function createServiceLineItems(Appointment $appointment, array $serviceNames, ?int $staffId, ?Carbon $startTime, array $customPrices = [], array $discountReasons = [], array $scheduleByIdx = [], array $resolvedPricings = []): void
    {
        $catalog = Service::whereIn('name', $serviceNames)->get()->keyBy('name');
        $explicitIds = array_values(array_unique(array_filter(array_map(
            static fn ($slice) => isset($slice['service_id']) ? (int) $slice['service_id'] : 0,
            $scheduleByIdx
        ))));
        $catalogById = !empty($explicitIds) ? Service::whereIn('id', $explicitIds)->get()->keyBy('id') : collect();
        $cursor = $startTime ? $startTime->copy() : null;

        foreach ($serviceNames as $index => $name) {
            $sliceMeta = $scheduleByIdx[$index] ?? null;
            $explicitSvcId = !empty($sliceMeta['service_id']) ? (int) $sliceMeta['service_id'] : null;
            $service = ($explicitSvcId && $catalogById->has($explicitSvcId))
                ? $catalogById->get($explicitSvcId)
                : $catalog->get($name);
            $duration = $service->duration ?? 30;
            $catalogPrice = (float) ($service->price ?? 0);

            $pricing = $resolvedPricings[$index] ?? LineDiscountCalculator::resolve(
                $catalogPrice,
                null,
                null,
                $customPrices[$index] ?? null,
                $discountReasons[$index] ?? null,
                $name
            );

            $lineStart = $sliceMeta
                ? $sliceMeta['start']
                : ($cursor ? $cursor->copy() : null);
            $lineStaffId = $sliceMeta
                ? ($sliceMeta['staff_id'] ?? $staffId)
                : $staffId;
            $lineSortOrder = $sliceMeta ? (int) ($sliceMeta['sort_order'] ?? $index) : $index;
            $lineParallel = $sliceMeta ? (bool) ($sliceMeta['is_parallel'] ?? false) : false;

            $line = AppointmentService::create([
                'appointment_id' => $appointment->id,
                'service_id' => $service->id ?? null,
                'staff_id' => $lineStaffId,
                'sort_order' => $lineSortOrder,
                'is_parallel' => $lineParallel,
                'name' => $name,
                'price' => $pricing['price'],
                'original_price' => $pricing['original_price'],
                'duration' => $duration,
                'start_time' => $lineStart,
                'discount_type' => $pricing['discount_type'],
                'discount_value' => $pricing['discount_value'],
                'discount_amount' => $pricing['discount_amount'],
                'discount_reason' => $pricing['discount_reason'],
            ]);

            $this->logPriceOverrideIfDiscounted($line);

            if (!$sliceMeta && $cursor) {
                $cursor->addMinutes($duration);
            }
        }
    }

    /**
     * Persist standalone service line items keyed strictly by pivot row `id`:
     * updates existing rows matched by pivot_id in place, inserts new rows for added
     * duplicates, and deletes only removed standalone rows.
     *
     * @param  \Illuminate\Support\Collection<int, AppointmentService>  $existingStandaloneById
     */
    private function syncStandaloneServiceLineItems(
        Appointment $appointment,
        $existingStandaloneById,
        array $serviceNames,
        array $submittedPivotIds,
        ?int $staffId,
        ?Carbon $startTime,
        array $customPrices = [],
        array $discountReasons = [],
        array $scheduleByIdx = [],
        array $resolvedPricings = []
    ): void {
        $catalog = !empty($serviceNames) ? Service::whereIn('name', $serviceNames)->get()->keyBy('name') : collect();
        $explicitIds = array_values(array_unique(array_filter(array_map(
            static fn ($slice) => isset($slice['service_id']) ? (int) $slice['service_id'] : 0,
            $scheduleByIdx
        ))));
        $catalogById = !empty($explicitIds) ? Service::whereIn('id', $explicitIds)->get()->keyBy('id') : collect();
        $cursor = $startTime ? $startTime->copy() : null;

        $remainingExisting = $existingStandaloneById->map(fn ($row) => $row);
        $keptIds = [];

        foreach ($serviceNames as $index => $name) {
            $sliceMeta = $scheduleByIdx[$index] ?? null;
            $explicitSvcId = !empty($sliceMeta['service_id']) ? (int) $sliceMeta['service_id'] : null;
            $service = ($explicitSvcId && $catalogById->has($explicitSvcId))
                ? $catalogById->get($explicitSvcId)
                : $catalog->get($name);
            $duration = $service->duration ?? 30;
            $catalogPrice = (float) ($service->price ?? 0);

            $pricing = $resolvedPricings[$index] ?? LineDiscountCalculator::resolve(
                $catalogPrice,
                null,
                null,
                $customPrices[$index] ?? null,
                $discountReasons[$index] ?? null,
                $name
            );

            $lineStart = $sliceMeta
                ? $sliceMeta['start']
                : ($cursor ? $cursor->copy() : null);
            $lineStaffId = $sliceMeta
                ? ($sliceMeta['staff_id'] ?? $staffId)
                : $staffId;
            $lineSortOrder = $sliceMeta ? (int) ($sliceMeta['sort_order'] ?? $index) : $index;
            $lineParallel = $sliceMeta ? (bool) ($sliceMeta['is_parallel'] ?? false) : false;

            $requestedPivotId = isset($submittedPivotIds[$index]) && $submittedPivotIds[$index] !== ''
                ? (int) $submittedPivotIds[$index]
                : (isset($sliceMeta['pivot_id']) ? (int) $sliceMeta['pivot_id'] : null);

            /** @var ?AppointmentService $existingLine */
            $existingLine = ($requestedPivotId && $remainingExisting->has($requestedPivotId))
                ? $remainingExisting->get($requestedPivotId)
                : null;

            $lineAttributes = [
                'service_id' => $service->id ?? null,
                'staff_id' => $lineStaffId,
                'sort_order' => $lineSortOrder,
                'is_parallel' => $lineParallel,
                'name' => $name,
                'price' => $pricing['price'],
                'original_price' => $pricing['original_price'],
                'duration' => $duration,
                'start_time' => $lineStart,
                'discount_type' => $pricing['discount_type'],
                'discount_value' => $pricing['discount_value'],
                'discount_amount' => $pricing['discount_amount'],
                'discount_reason' => $pricing['discount_reason'],
            ];

            if ($existingLine) {
                $remainingExisting->forget($existingLine->id);
                $priceOrDiscountChanged = abs((float) $existingLine->price - (float) $pricing['price']) > 0.009
                    || abs((float) $existingLine->discount_amount - (float) $pricing['discount_amount']) > 0.009
                    || (string) $existingLine->discount_reason !== (string) ($pricing['discount_reason'] ?? '');
                $existingLine->update($lineAttributes);
                $keptIds[] = $existingLine->id;
                if ($priceOrDiscountChanged) {
                    $this->logPriceOverrideIfDiscounted($existingLine->fresh());
                }
            } else {
                $newLine = AppointmentService::create(array_merge(
                    ['appointment_id' => $appointment->id],
                    $lineAttributes
                ));
                $keptIds[] = $newLine->id;
                $this->logPriceOverrideIfDiscounted($newLine);
            }

            if (!$sliceMeta && $cursor) {
                $cursor->addMinutes($duration);
            }
        }

        $removedIds = $existingStandaloneById->keys()->diff($keptIds)->values()->all();
        if (!empty($removedIds)) {
            AppointmentService::where('appointment_id', $appointment->id)
                ->whereIn('id', $removedIds)
                ->delete();
        }
    }

    /**
     * Appends an immutable audit row to appointment_price_overrides whenever
     * a service line actually carries a discount (original_price >
     * final_price) - called after every create/update of an
     * AppointmentService so booking-time and post-booking overrides alike
     * end up in the same permanent, reportable log.
     */
    private function logPriceOverrideIfDiscounted(AppointmentService $line, ?string $reason = null): void
    {
        if ($line->isPackageRedemptionLine() || $line->discount_amount <= 0) {
            return;
        }

        AppointmentPriceOverride::create([
            'appointment_id' => $line->appointment_id,
            'appointment_service_id' => $line->id,
            'service_name' => $line->name,
            'original_price' => $line->original_price,
            'new_price' => $line->price,
            'discount_amount' => $line->discount_amount,
            'discount_reason' => $reason ?: $line->discount_reason,
            'changed_by' => auth()->id(),
        ]);
    }

    /**
     * Add another service to an already-booked appointment (drawer "+ Add service").
     */
    public function addService(Request $request, Appointment $appointment)
    {
        if ($appointment->sale()->exists()) {
            return $this->rejectPaidBookingMutation($request, true);
        }

        $request->validate([
            'service_id' => 'required|exists:services,id',
            'staff_id' => 'nullable|exists:staff,id',
        ]);

        $service = Service::find($request->service_id);
        $assignedStaffId = $request->staff_id ? (int) $request->staff_id : ($appointment->staff_id ? (int) $appointment->staff_id : null);
        $duration = (int) ($service->duration ?: 30);
        $activeExistingLines = $appointment->appointmentServices()->where('is_pending', false)->get();
        $scheduledLines = $activeExistingLines->filter(fn (AppointmentService $l) => $l->start_time !== null);
        $latestEnd = $scheduledLines
            ->map(fn (AppointmentService $l) => $l->end_time ?? $l->start_time->copy()->addMinutes(max(1, (int) ($l->duration ?: 30))))
            ->sortByDesc(fn (Carbon $dt) => $dt->getTimestamp())
            ->first();
        $nextSortOrder = $activeExistingLines->isNotEmpty()
            ? ((int) $activeExistingLines->max('sort_order') + 1)
            : 0;
        $startTime = $appointment->start_time !== null
            ? ($latestEnd ? $latestEnd->copy() : Carbon::parse($appointment->appointment_datetime))
            : null;

        $isUnscheduledAppt = ($startTime === null);
        $bookingDateForAdd = Carbon::parse($appointment->booking_date ?: $appointment->appointment_datetime)->startOfDay();
        $addConflict = $this->conflictValidator()->validateBookingOperation(
            (string) $appointment->branch,
            $bookingDateForAdd,
            [[
                'staff_id' => $assignedStaffId,
                'start' => $startTime,
                'duration' => $duration,
                'service_names' => [$service->name],
            ]],
            'book',
            $isUnscheduledAppt,
            $latestEnd ? null : $appointment->id,
            null
        );

        if ($addConflict !== null) {
            return $this->conflictValidator()->toResponse($request, $addConflict, true);
        }

        $line = AppointmentService::create([
            'appointment_id' => $appointment->id,
            'service_id' => $service->id,
            'staff_id' => $assignedStaffId,
            'sort_order' => $nextSortOrder,
            'is_parallel' => false,
            'name' => $service->name,
            'price' => $service->price,
            'original_price' => $service->price,
            'duration' => $duration,
            'start_time' => $startTime,
        ]);

        $appointment->syncFromServices();
        $this->conflictValidator()->syncAppointmentOvertime($appointment);
        $this->syncAdLeadAttributionForAppointment($appointment);

        return response()->json([
            'success' => true,
            'message' => 'Service added.',
            'service' => $this->formatServiceLine($line->fresh()),
        ]);
    }

    /**
     * Edit a single service line item ("Edit service" sub-panel): swap the
     * service type, override price, apply a discount, or move its start
     * time/duration/team member independently of the rest of the booking.
     */
    public function updateService(Request $request, Appointment $appointment, AppointmentService $appointmentService)
    {
        if ($appointment->sale()->exists() || $appointment->paid_at !== null) {
            return $this->rejectPaidBookingMutation($request, true);
        }

        if ($appointmentService->appointment_id !== $appointment->id) {
            abort(404);
        }

        $request->validate([
            'service_id' => 'nullable|exists:services,id',
            'price' => 'required|numeric|min:0',
            'duration' => 'required|integer|min:5',
            'start_time' => 'required|date',
            'staff_id' => 'nullable|exists:staff,id',
            'discount_type' => 'nullable|in:flat,fixed,percent',
            'discount_value' => 'nullable|numeric|min:0',
            'discount_reason' => 'nullable|string|max:150',
        ]);

        $newStart = Carbon::parse($request->start_time);
        $newDuration = (int) $request->duration;
        $assignedStaffId = $request->staff_id ? (int) $request->staff_id : null;

        $data = [
            'price' => $request->price,
            'duration' => $newDuration,
            'start_time' => $newStart,
            'staff_id' => $assignedStaffId,
            'discount_type' => $request->discount_type ?: null,
            'discount_value' => $request->discount_value ?: 0,
            'discount_reason' => $request->discount_reason ?: null,
        ];

        $redemption = ClientPackageService::with(['clientPackage.combo.services', 'clientPackage.redeemedServices'])
            ->where('appointment_service_id', $appointmentService->id)
            ->first();

        $serviceName = $appointmentService->name;
        $baseCatalogPrice = (float) ($appointmentService->original_price ?: ($appointmentService->service?->price ?? $appointmentService->price));
        if ($request->filled('service_id')) {
            $service = Service::find($request->service_id);

            if ($redemption && (int) $service->id !== (int) $appointmentService->service_id) {
                $pkg = $redemption->clientPackage;
                $pool = $pkg?->combo?->services ?? collect();

                if ($pool->isEmpty() || !$pool->contains('id', $service->id)) {
                    $comboLabel = $pkg?->combo_name ?: 'this package';
                    return response()->json([
                        'success' => false,
                        'message' => "\"{$service->name}\" is not part of {$comboLabel}.",
                    ], 422);
                }

                $alreadyRedeemed = $pkg->redeemedServices
                    ->where('id', '!=', $redemption->id)
                    ->contains('service_id', $service->id);
                if ($alreadyRedeemed) {
                    return response()->json([
                        'success' => false,
                        'message' => "\"{$service->name}\" has already been redeemed from {$pkg->combo_name}.",
                    ], 422);
                }
            }

            $data['service_id'] = $service->id;
            $data['name'] = $service->name;
            $serviceName = $service->name;

            // Swapping to a different catalog service resets the baseline
            // it's discounted against; otherwise the line keeps whatever
            // original_price it was first booked/added at.
            if ((int) $request->service_id !== (int) $appointmentService->service_id) {
                $data['original_price'] = $service->price;
                $baseCatalogPrice = (float) $service->price;
                if ($redemption) {
                    $data['price'] = $service->price;
                }
            }
        }

        if ($redemption) {
            $comboLabel = $redemption->clientPackage?->combo_name ?: 'Package';
            $data['discount_type'] = 'percent';
            $data['discount_value'] = 100;
            $data['discount_reason'] = "Redeemed from {$comboLabel} package";
        } elseif (! $appointmentService->isPackageRedemptionLine()) {
            $resolvedPricing = LineDiscountCalculator::resolve(
                $baseCatalogPrice,
                $request->input('discount_type'),
                $request->input('discount_value'),
                $request->input('price'),
                $request->input('discount_reason'),
                $serviceName
            );
            if ($resolvedPricing['error'] !== null) {
                return response()->json([
                    'success' => false,
                    'message' => $resolvedPricing['error'],
                ], 422);
            }
            $data['original_price'] = $resolvedPricing['original_price'];
            $data['price'] = $resolvedPricing['price'];
            $data['discount_type'] = $resolvedPricing['discount_type'];
            $data['discount_value'] = $resolvedPricing['discount_value'];
            $data['discount_amount'] = $resolvedPricing['discount_amount'];
            $data['discount_reason'] = $resolvedPricing['discount_reason'];
        }

        $updateSvcConflict = $this->conflictValidator()->validateBookingOperation(
            (string) $appointment->branch,
            $newStart->copy()->startOfDay(),
            [[
                'staff_id' => $assignedStaffId,
                'start' => $newStart,
                'duration' => $newDuration,
                'service_names' => $serviceName ? [$serviceName] : [],
            ]],
            'reschedule',
            false,
            null,
            $appointmentService->id
        );

        if ($updateSvcConflict !== null) {
            return $this->conflictValidator()->toResponse($request, $updateSvcConflict, true);
        }

        $previousDate = $appointment->appointment_date->copy();
        $appointmentService->update($data);

        if ($redemption && ((int) $redemption->service_id !== (int) $appointmentService->service_id || $redemption->service_name !== $appointmentService->name)) {
            $redemption->update([
                'service_id' => $appointmentService->service_id,
                'service_name' => $appointmentService->name,
            ]);
        }

        $appointment->syncFromServices();
        $this->conflictValidator()->syncAppointmentOvertime($appointment);
        $this->syncAdLeadAttributionForAppointment($appointment, $previousDate);

        $this->logPriceOverrideIfDiscounted($appointmentService->fresh(), $request->discount_reason);

        return response()->json([
            'success' => true,
            'message' => 'Service updated.',
            'service' => $this->formatServiceLine($appointmentService->fresh()),
        ]);
    }

    /**
     * Remove a service line item. An appointment must always keep at least
     * one service, so the last remaining line can't be deleted this way.
     */
    public function destroyService(Request $request, Appointment $appointment, AppointmentService $appointmentService)
    {
        if ($appointment->sale()->exists()) {
            return $this->rejectPaidBookingMutation($request, true);
        }

        if ($appointmentService->appointment_id !== $appointment->id) {
            abort(404);
        }

        $hasAttachedCombo = ClientPackage::where('appointment_id', $appointment->id)->exists() || !empty($appointment->combo_name);
        if (!$hasAttachedCombo && $appointment->appointmentServices()->where('is_pending', false)->count() <= 1) {
            return response()->json([
                'success' => false,
                'message' => 'An appointment must have at least one service. Cancel the appointment instead.',
            ], 422);
        }

        $redemptions = ClientPackageService::where('appointment_service_id', $appointmentService->id)->get();
        $affectedPackageIds = $redemptions->pluck('client_package_id')->unique()->filter();
        if ($redemptions->isNotEmpty()) {
            ClientPackageService::whereIn('id', $redemptions->pluck('id'))->delete();
        }

        $previousDate = $appointment->appointment_date->copy();
        $appointmentService->delete();

        foreach (ClientPackage::whereIn('id', $affectedPackageIds)->get() as $pkg) {
            $pkg->refreshStatus();
        }

        $appointment->syncFromServices();
        $this->conflictValidator()->syncAppointmentOvertime($appointment);
        $this->syncAdLeadAttributionForAppointment($appointment, $previousDate);

        return response()->json(['success' => true, 'message' => 'Service removed.']);
    }

    private function formatServiceLine(AppointmentService $s): array
    {
        $isPkg = $s->isPackageRedemptionLine();
        $resolvedComboName = $s->combo_name
            ?: ((is_string($s->discount_reason) && preg_match('/^(?:Redeemed|Pending) from (.+) package$/i', trim($s->discount_reason), $m)) ? trim($m[1]) : null);

        $endObj = $s->end_time;
        $rawReason = trim((string) ($s->discount_reason ?? ''));
        $cleanReason = (!$isPkg && $rawReason !== '' && stripos($rawReason, 'Anchor package:') === 0)
            ? null
            : ($s->discount_reason ?: null);
        $normDiscountType = $s->discount_type === 'flat' ? 'fixed' : $s->discount_type;

        return [
            'id' => $s->id,
            'service_id' => $s->service_id,
            'combo_id' => $s->combo_id,
            'combo_name' => $resolvedComboName,
            'is_combo_extra' => (bool) $s->is_combo_extra,
            'client_package_id' => $s->client_package_id,
            'status' => $s->is_pending ? 'pending' : ($s->status ?: 'scheduled'),
            'is_pending' => (bool) $s->is_pending,
            'sort_order' => (int) ($s->sort_order ?? 0),
            'is_parallel' => (bool) $s->is_parallel,
            'name' => $s->name,
            'price' => (float) $s->price,
            'original_price' => (float) ($s->original_price ?? $s->price),
            'final_price' => $s->final_price,
            'duration' => $s->duration,
            'discount_type' => $normDiscountType,
            'discount_value' => (float) $s->discount_value,
            'discount_amount' => $isPkg ? 0.0 : (float) $s->discount_amount,
            'discount_reason' => $cleanReason,
            'is_package_redemption' => $isPkg,
            'is_freebie_redemption' => (bool) $s->is_freebie_redemption,
            'freebie_package_id' => $s->freebie_package_id,
            'freebie_credit_id' => $s->freebie_credit_id,
            'is_overtime' => (bool) $s->is_overtime,
            'overtime_minutes' => (int) ($s->overtime_minutes ?? 0),
            'start_time' => $s->start_time ? $s->start_time->format('H:i') : '',
            'end_time' => $endObj ? $endObj->format('H:i') : '',
            'time_range_label' => (!$s->is_pending && $s->start_time && $endObj)
                ? $s->start_time->format('H:i') . '–' . $endObj->format('H:i')
                : ($s->is_pending ? 'Pending' : 'Pending time'),
            'start_time_label' => $s->is_pending
                ? 'Pending (Combo Balance)'
                : ($s->start_time ? $s->start_time->format('g:i A') : 'Pending time'),
            'staff_id' => $s->staff_id,
            'staff_name' => optional($s->staff)->name,
        ];
    }

    /**
     * In-salon Combo service selection & Pending toggle endpoint.
     * Allows staff/managers to choose, swap, or defer sub-services inside a
     * booked Combo ("Scheduled / Today" vs. "Pending") from Enhanced Calendar
     * or Bookings without inflating or corrupting the locked Combo QAR price.
     */
    public function updateComboServices(Request $request, Appointment $appointment)
    {
        $request->validate([
            'client_package_id' => 'nullable|integer|exists:client_packages,id',
            'today_service_ids' => 'nullable|array',
            'today_service_ids.*' => 'integer|exists:services,id',
            'pending_service_ids' => 'nullable|array',
            'pending_service_ids.*' => 'integer|exists:services,id',
            'service_staff' => 'nullable|array',
            'service_sort_order' => 'nullable|array',
            'service_parallel' => 'nullable|array',
        ]);

        if ($appointment->sale()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'This appointment has already been checked out.',
            ], 422);
        }

        $clientPackage = null;
        if ($request->filled('client_package_id')) {
            $clientPackage = ClientPackage::with(['combo.services', 'services'])->find((int) $request->input('client_package_id'));
        } else {
            $clientPackage = ClientPackage::with(['combo.services', 'services'])
                ->where('appointment_id', $appointment->id)
                ->orderBy('id')
                ->first();
            if (!$clientPackage) {
                $firstLinkedPkgId = $appointment->appointmentServices()
                    ->whereNotNull('client_package_id')
                    ->value('client_package_id');
                if ($firstLinkedPkgId) {
                    $clientPackage = ClientPackage::with(['combo.services', 'services'])->find((int) $firstLinkedPkgId);
                }
            }
        }

        if (!$clientPackage) {
            return response()->json([
                'success' => false,
                'message' => 'No combo package is attached to this booking.',
            ], 422);
        }

        $standaloneOffsetCursor = null;
        if ($appointment->start_time !== null) {
            $standaloneOffsetCursor = Carbon::parse($appointment->appointment_datetime);
            $standaloneDurationSum = (int) $appointment->appointmentServices()
                ->where('is_pending', false)
                ->whereNull('client_package_id')
                ->where(fn ($q) => $q->whereNull('combo_id')->orWhere('combo_id', '!=', $clientPackage->combo_id))
                ->where(fn ($q) => $q->whereNull('combo_name')->orWhere('combo_name', '!=', $clientPackage->combo_name))
                ->get()
                ->sum(fn ($l) => $l->duration ?: 30);
            if ($standaloneDurationSum > 0) {
                $standaloneOffsetCursor->addMinutes($standaloneDurationSum);
            }
        }

        [$syncPlan, $syncConflict] = $this->validateComboPackageSelection(
            $appointment,
            $clientPackage,
            (array) $request->input('today_service_ids', []),
            (array) $request->input('pending_service_ids', []),
            (array) $request->input('service_staff', []),
            $appointment->staff_id ? (int) $appointment->staff_id : null,
            Customer::normalizeBranch($appointment->branch) ?? 'old_airport',
            $standaloneOffsetCursor,
            'book',
            $appointment->start_time === null,
            (array) $request->input('service_sort_order', []),
            (array) $request->input('service_parallel', [])
        );

        if ($syncConflict !== null) {
            return $this->conflictValidator()->toResponse($request, $syncConflict, true);
        }

        $previousDate = $appointment->appointment_date->copy();

        DB::transaction(function () use ($appointment, $syncPlan, $previousDate) {
            $standaloneLines = $appointment->appointmentServices()
                ->where('is_pending', false)
                ->where(function ($q) use ($syncPlan) {
                    $pkg = $syncPlan['client_package'];
                    $q->whereNull('client_package_id')
                        ->where(function ($sub) use ($pkg) {
                            $sub->whereNull('combo_id')->orWhere('combo_id', '!=', $pkg->combo_id);
                        })
                        ->where(function ($sub) use ($pkg) {
                            $sub->whereNull('combo_name')->orWhere('combo_name', '!=', $pkg->combo_name);
                        });
                })
                ->orderBy('sort_order')
                ->orderBy('start_time')
                ->orderBy('id')
                ->get();

            $cursor = $appointment->start_time !== null
                ? Carbon::parse($appointment->appointment_datetime)
                : null;

            if ($cursor !== null && $standaloneLines->isNotEmpty()) {
                $standaloneTimeline = BookingConflictValidator::computeSliceTimeline(
                    $cursor,
                    $standaloneLines->map(fn ($line, $idx) => [
                        'line' => $line,
                        'duration' => (int) ($line->duration ?: 30),
                        'staff_id' => $line->staff_id,
                        'sort_order' => (int) ($line->sort_order ?? $idx),
                        'is_parallel' => (bool) $line->is_parallel,
                    ])->all()
                );
                foreach ($standaloneTimeline['slices'] as $sSlice) {
                    $sSlice['line']->update([
                        'start_time' => $sSlice['start'],
                        'sort_order' => $sSlice['sort_order'],
                        'is_parallel' => $sSlice['is_parallel'],
                    ]);
                }
                $cursor = $standaloneTimeline['max_end'] ? $standaloneTimeline['max_end']->copy() : $cursor;
            }

            $this->persistComboPackageSelection($appointment, $syncPlan, $cursor, $standaloneLines->count());
            $appointment->syncFromServices();
            $this->conflictValidator()->syncAppointmentOvertime($appointment);
            $this->syncAdLeadAttributionForAppointment($appointment, $previousDate);
        });

        $appointment->refresh()->load('customer', 'staff', 'agent', 'combo', 'clientPackages.combo.services', 'clientPackages.services', 'appointmentServices.staff', 'upsells.staff');

        return response()->json([
            'success' => true,
            'message' => 'Combo services updated.',
            'price' => (float) $appointment->price,
            'visit_span_minutes' => $appointment->visit_span_minutes,
            'service_name' => $appointment->service_name,
            'combo_name' => $appointment->display_combo_name,
            'is_combo_tbd' => $appointment->is_combo_tbd,
            'combo_packages' => $this->buildAppointmentComboPackagesPayload($appointment),
            'services' => $appointment->appointmentServices->where('is_pending', false)->map(fn ($s) => $this->formatServiceLine($s))->values()->all(),
            'pending_services' => $appointment->appointmentServices->where('is_pending', true)->map(fn ($s) => $this->formatServiceLine($s))->values()->all(),
        ]);
    }

    /**
     * Synchronize per-service staff_id, sort_order, and is_parallel across active slices
     * of an existing appointment directly from the Enhanced Calendar drawer.
     */
    public function syncSlices(Request $request, Appointment $appointment)
    {
        if ($appointment->sale()->exists()) {
            return $this->rejectPaidBookingMutation($request, true);
        }

        $request->validate([
            'slices' => 'required|array|min:1',
            'slices.*.id' => 'required|integer|exists:appointment_services,id',
            'slices.*.staff_id' => 'nullable|exists:staff,id',
            'slices.*.sort_order' => 'nullable|integer|min:0',
            'slices.*.is_parallel' => 'nullable|boolean',
        ]);

        $activeLinesById = $appointment->appointmentServices()
            ->where('is_pending', false)
            ->get()
            ->keyBy('id');

        if ($activeLinesById->isEmpty()) {
            return response()->json([
                'success' => false,
                'reason' => 'validation',
                'message' => 'No active service slices exist on this booking.',
            ], 422);
        }

        $submittedById = collect($request->input('slices', []))->keyBy(fn ($r) => (int) ($r['id'] ?? 0));
        $rawTimelineItems = [];

        foreach ($activeLinesById->values() as $idx => $line) {
            $sub = $submittedById->get($line->id);
            $resolvedStaffId = $sub !== null && array_key_exists('staff_id', $sub)
                ? ($sub['staff_id'] ? (int) $sub['staff_id'] : null)
                : ($line->staff_id ? (int) $line->staff_id : null);
            $resolvedSort = $sub !== null && isset($sub['sort_order']) && $sub['sort_order'] !== ''
                ? (int) $sub['sort_order']
                : ((int) ($line->sort_order ?? $idx));
            $resolvedParallel = $sub !== null && array_key_exists('is_parallel', $sub)
                ? filter_var($sub['is_parallel'], FILTER_VALIDATE_BOOLEAN)
                : (bool) $line->is_parallel;

            $rawTimelineItems[] = [
                'line' => $line,
                'name' => $line->name,
                'duration' => (int) ($line->duration ?: 30),
                'staff_id' => $resolvedStaffId,
                'sort_order' => $resolvedSort,
                'is_parallel' => $resolvedParallel,
            ];
        }

        $isUnscheduled = $appointment->start_time === null;
        $bookingStart = $isUnscheduled ? null : Carbon::parse($appointment->appointment_datetime);
        $timeline = BookingConflictValidator::computeSliceTimeline($bookingStart, $rawTimelineItems);

        $validationSlices = array_map(static fn (array $s) => [
            'staff_id' => $s['staff_id'],
            'start' => $s['start'],
            'duration' => $s['duration'],
            'is_parallel' => (bool) $s['is_parallel'],
            'service_names' => $s['name'] ? [$s['name']] : [],
        ], $timeline['slices']);

        $resolvedBranch = Customer::normalizeBranch($appointment->branch) ?? 'old_airport';
        $bookingDate = Carbon::parse($appointment->booking_date ?: $appointment->appointment_datetime)->startOfDay();

        $conflict = $this->conflictValidator()->validateBookingOperation(
            $resolvedBranch,
            $bookingDate,
            $validationSlices,
            'book',
            $isUnscheduled,
            $appointment->id,
            null
        );

        if ($conflict !== null && !$this->shouldBypassSoftConflict($request, $conflict)) {
            return $this->conflictValidator()->toResponse($request, $conflict, true);
        }

        $previousDate = $appointment->appointment_date->copy();

        DB::transaction(function () use ($appointment, $timeline, $previousDate) {
            foreach ($timeline['slices'] as $cSlice) {
                /** @var AppointmentService $line */
                $line = $cSlice['line'];
                $line->update([
                    'staff_id' => $cSlice['staff_id'],
                    'sort_order' => $cSlice['sort_order'],
                    'is_parallel' => $cSlice['is_parallel'],
                    'start_time' => $cSlice['start'],
                ]);
            }
            $appointment->syncFromServices();
            $this->conflictValidator()->syncAppointmentOvertime($appointment);
            $this->syncAdLeadAttributionForAppointment($appointment, $previousDate);
        });

        $appointment->refresh()->load('customer', 'staff', 'agent', 'combo', 'clientPackages.combo.services', 'clientPackages.services', 'appointmentServices.staff', 'upsells.staff');

        return response()->json([
            'success' => true,
            'message' => 'Service schedule updated.',
            'price' => (float) $appointment->price,
            'visit_span_minutes' => $appointment->visit_span_minutes,
            'is_overtime' => (bool) $appointment->is_overtime,
            'overtime_minutes' => (int) ($appointment->overtime_minutes ?? 0),
            'combo_packages' => $this->buildAppointmentComboPackagesPayload($appointment),
            'services' => $appointment->appointmentServices->where('is_pending', false)->map(fn ($s) => $this->formatServiceLine($s))->values()->all(),
            'pending_services' => $appointment->appointmentServices->where('is_pending', true)->map(fn ($s) => $this->formatServiceLine($s))->values()->all(),
        ]);
    }

    /**
     * Validate an in-salon Today vs Pending selection for a ClientPackage on an Appointment.
     */
    private function validateComboPackageSelection(
        Appointment $appointment,
        ClientPackage $clientPackage,
        array $rawTodayIds,
        array $rawPendingIds,
        array $rawServiceStaff = [],
        ?int $fallbackStaffId = null,
        ?string $branch = null,
        ?Carbon $startCursor = null,
        string $mode = 'book',
        bool $isUnscheduled = false,
        array $rawServiceSort = [],
        array $rawServiceParallel = []
    ): array {
        $vError = static fn (string $msg, string $field = 'combo_packages'): array => [
            null,
            ['reason' => 'validation', 'field' => $field, 'message' => $msg],
        ];

        $isOriginating = ((int) $clientPackage->appointment_id === (int) $appointment->id);
        if (!$isOriginating && $appointment->customer_id && (int) $clientPackage->customer_id !== (int) $appointment->customer_id) {
            return $vError('Selected combo package does not belong to this client.');
        }

        if ($clientPackage->is_expired || $clientPackage->status === 'expired') {
            return $vError("\"{$clientPackage->combo_name}\" has expired.");
        }

        $combo = $clientPackage->combo ?: Combo::with('services')->find($clientPackage->combo_id);
        if (!$combo) {
            return $vError('Combo catalog definition was not found.');
        }
        $combo->loadMissing('services');
        $pool = $combo->services->keyBy('id');
        $qtyIncluded = $clientPackage->effective_quantity_included;

        $todayIds = array_values(array_unique(array_filter(array_map('intval', $rawTodayIds))));
        if (!empty($rawServiceSort)) {
            $origPos = array_flip($todayIds);
            usort($todayIds, static function (int $a, int $b) use ($rawServiceSort, $origPos): int {
                $sa = $rawServiceSort[$a] ?? ($rawServiceSort[(string) $a] ?? null);
                $sb = $rawServiceSort[$b] ?? ($rawServiceSort[(string) $b] ?? null);
                $ka = ($sa !== null && $sa !== '') ? (int) $sa : ($origPos[$a] ?? 0);
                $kb = ($sb !== null && $sb !== '') ? (int) $sb : ($origPos[$b] ?? 0);
                if ($ka !== $kb) {
                    return $ka <=> $kb;
                }

                return ($origPos[$a] ?? 0) <=> ($origPos[$b] ?? 0);
            });
        }

        $pendingIds = array_values(array_diff(
            array_values(array_unique(array_filter(array_map('intval', $rawPendingIds)))),
            $todayIds
        ));

        if (array_diff($todayIds, $pool->keys()->all()) || array_diff($pendingIds, $pool->keys()->all())) {
            return $vError("Selected service is not part of this combo's allowed service list.");
        }

        $apptLineIds = $appointment->appointmentServices()->pluck('id')->all();
        $redeemedElsewhere = $clientPackage->services()
            ->where('status', 'redeemed')
            ->when(!empty($apptLineIds), fn ($q) => $q->whereNotIn('appointment_service_id', $apptLineIds))
            ->get();
        $redeemedElsewhereIds = $redeemedElsewhere->pluck('service_id')->map(fn ($id) => (int) $id)->all();

        $duplicateRedeemed = array_intersect($todayIds, $redeemedElsewhereIds);
        if (!empty($duplicateRedeemed)) {
            $dupName = $pool->get(reset($duplicateRedeemed))?->name ?? 'Service';
            return $vError("\"{$dupName}\" was already redeemed on another visit.");
        }

        $maxAvailableHere = max(0, $qtyIncluded - count($redeemedElsewhereIds));
        if (count($todayIds) + count($pendingIds) > $maxAvailableHere) {
            return $vError("\"{$clientPackage->combo_name}\" only includes {$maxAvailableHere} available service slot(s) across Today and Pending.");
        }

        $resolvedBranch = Customer::normalizeBranch($branch ?: $appointment->branch) ?? 'old_airport';
        $defaultStaffId = $fallbackStaffId;
        $serviceStaff = [];
        $rawTimelineItems = [];

        $cursor = (!$isUnscheduled && $appointment->start_time !== null)
            ? ($startCursor ? $startCursor->copy() : Carbon::parse($appointment->appointment_datetime))
            : ($startCursor ? $startCursor->copy() : null);

        foreach ($todayIds as $seqIdx => $sid) {
            $svc = $pool->get($sid);
            $rawAssigned = $rawServiceStaff[$sid] ?? ($rawServiceStaff[(string) $sid] ?? null);
            $assignedStaffId = ($rawAssigned !== null && $rawAssigned !== '')
                ? (int) $rawAssigned
                : $defaultStaffId;

            if ($assignedStaffId && !Staff::whereKey($assignedStaffId)->exists()) {
                return $vError("Selected staff member for \"{$svc->name}\" no longer exists.", 'staff_id');
            }

            $rawSortVal = $rawServiceSort[$sid] ?? ($rawServiceSort[(string) $sid] ?? null);
            $rawParVal = $rawServiceParallel[$sid] ?? ($rawServiceParallel[(string) $sid] ?? false);

            $rawTimelineItems[] = [
                'service_id' => $sid,
                'name' => $svc->name,
                'duration' => (int) ($svc->duration ?: 30),
                'staff_id' => $assignedStaffId,
                'sort_order' => ($rawSortVal !== null && $rawSortVal !== '') ? (int) $rawSortVal : $seqIdx,
                'is_parallel' => filter_var($rawParVal, FILTER_VALIDATE_BOOLEAN),
            ];

            $serviceStaff[$sid] = $assignedStaffId;
        }

        $timeline = BookingConflictValidator::computeSliceTimeline($cursor, $rawTimelineItems);
        $computedSlices = $timeline['slices'];

        $validationSlices = array_map(static fn (array $s) => [
            'staff_id' => $s['staff_id'],
            'start' => $s['start'],
            'duration' => $s['duration'],
            'is_parallel' => (bool) $s['is_parallel'],
            'service_names' => [$s['name']],
        ], $computedSlices);

        if (!empty($validationSlices)) {
            $bookingDate = Carbon::parse($appointment->booking_date ?: $appointment->appointment_datetime)->startOfDay();
            $conflict = $this->conflictValidator()->validateBookingOperation(
                $resolvedBranch,
                $bookingDate,
                $validationSlices,
                $mode,
                $isUnscheduled,
                $appointment->id,
                null
            );

            if ($conflict !== null) {
                return [null, $conflict];
            }
        }

        return [[
            'client_package' => $clientPackage,
            'combo' => $combo,
            'pool' => $pool,
            'today_ids' => array_map(static fn (array $s) => (int) $s['service_id'], $computedSlices),
            'pending_ids' => $pendingIds,
            'service_staff' => $serviceStaff,
            'computed_slices' => $computedSlices,
            'max_end' => $timeline['max_end'],
            'redeemed_elsewhere_ids' => $redeemedElsewhereIds,
        ], null];
    }

    /**
     * Persist validated Today + Pending combo selections on an Appointment & ClientPackage.
     */
    private function persistComboPackageSelection(Appointment $appointment, array $syncPlan, ?Carbon &$cursor, int $sortOffset = 0): void
    {
        /** @var ClientPackage $clientPackage */
        $clientPackage = $syncPlan['client_package'];
        $pool = $syncPlan['pool'];
        $todayIds = $syncPlan['today_ids'];
        $pendingIds = $syncPlan['pending_ids'];
        $serviceStaff = $syncPlan['service_staff'];
        $computedBySvcId = collect($syncPlan['computed_slices'] ?? [])->keyBy('service_id');

        $existingPkgLineIds = $appointment->appointmentServices()
            ->where(function ($q) use ($clientPackage) {
                $q->where('client_package_id', $clientPackage->id)
                    ->orWhere(function ($sub) use ($clientPackage) {
                        $sub->whereNull('client_package_id')
                            ->where('combo_id', $clientPackage->combo_id);
                    })
                    ->orWhere(function ($sub) use ($clientPackage) {
                        $sub->whereNull('client_package_id')
                            ->where('discount_reason', "Redeemed from {$clientPackage->combo_name} package");
                    });
            })
            ->pluck('id')
            ->all();

        if (!empty($existingPkgLineIds)) {
            ClientPackageService::where('client_package_id', $clientPackage->id)
                ->whereIn('appointment_service_id', $existingPkgLineIds)
                ->delete();
            AppointmentService::whereIn('id', $existingPkgLineIds)->delete();
        }

        if ((int) $clientPackage->appointment_id === (int) $appointment->id) {
            ClientPackageService::where('client_package_id', $clientPackage->id)
                ->where('status', 'pending')
                ->whereNull('appointment_service_id')
                ->delete();
        }

        $catalogSvcIds = ($syncPlan['combo']?->services ?? collect())->pluck('id')->map(fn ($id) => (int) $id)->all();

        foreach ($todayIds as $seqIdx => $sid) {
            $svc = $pool->get($sid);
            $cSlice = $computedBySvcId->get($sid);
            $assignedStaffId = $cSlice['staff_id'] ?? ($serviceStaff[$sid] ?? $appointment->staff_id);
            $sliceCursor = $cSlice ? $cSlice['start'] : $cursor;
            $isExtra = !empty($catalogSvcIds) && !in_array((int) $sid, $catalogSvcIds, true);

            $activeLine = $this->addRedeemedServiceLine(
                $appointment,
                $svc,
                $clientPackage->combo_name,
                $sliceCursor,
                $assignedStaffId ? (int) $assignedStaffId : null,
                $clientPackage->combo_id,
                $clientPackage->id,
                $sortOffset + ($cSlice ? (int) $cSlice['sort_order'] : $seqIdx),
                $cSlice ? (bool) $cSlice['is_parallel'] : false,
                $isExtra
            );

            if (!$cSlice) {
                $cursor = $sliceCursor;
            }

            $existingPendingOnPkg = ClientPackageService::where('client_package_id', $clientPackage->id)
                ->where('service_id', $sid)
                ->where('status', 'pending')
                ->first();

            if ($existingPendingOnPkg) {
                $existingPendingOnPkg->update([
                    'service_name' => $svc->name,
                    'status' => 'redeemed',
                    'redeemed_at' => now(),
                    'appointment_service_id' => $activeLine->id,
                ]);
            } else {
                ClientPackageService::create([
                    'client_package_id' => $clientPackage->id,
                    'service_id' => $sid,
                    'service_name' => $svc->name,
                    'status' => 'redeemed',
                    'redeemed_at' => now(),
                    'appointment_service_id' => $activeLine->id,
                ]);
            }
        }

        if (!empty($syncPlan['max_end'])) {
            $cursor = $syncPlan['max_end']->copy();
        }

        foreach ($pendingIds as $pIdx => $sid) {
            $svc = $pool->get($sid);
            $pendingLine = AppointmentService::create([
                'appointment_id' => $appointment->id,
                'service_id' => $svc->id,
                'combo_id' => $clientPackage->combo_id,
                'combo_name' => $clientPackage->combo_name,
                'client_package_id' => $clientPackage->id,
                'staff_id' => null,
                'sort_order' => 100 + $pIdx,
                'is_parallel' => false,
                'name' => $svc->name,
                'price' => 0,
                'original_price' => 0,
                'duration' => $svc->duration,
                'start_time' => null,
                'status' => 'pending',
                'is_pending' => true,
                'discount_type' => 'percent',
                'discount_value' => 100,
                'discount_reason' => "Pending from {$clientPackage->combo_name} package",
            ]);

            $existingPendingOnPkg = ClientPackageService::where('client_package_id', $clientPackage->id)
                ->where('service_id', $sid)
                ->where('status', 'pending')
                ->first();

            if ($existingPendingOnPkg) {
                $existingPendingOnPkg->update([
                    'service_name' => $svc->name,
                    'appointment_service_id' => $pendingLine->id,
                ]);
            } else {
                ClientPackageService::create([
                    'client_package_id' => $clientPackage->id,
                    'service_id' => $sid,
                    'service_name' => $svc->name,
                    'status' => 'pending',
                    'redeemed_at' => null,
                    'appointment_service_id' => $pendingLine->id,
                ]);
            }
        }

        $clientPackage->refreshStatus();
    }

    /**
     * Build structured Combo Package cards for the Booking Edit Drawer & Modal.
     */
    private function buildAppointmentComboPackagesPayload(Appointment $appointment): array
    {
        $appointment->loadMissing('clientPackages.combo.services', 'clientPackages.services', 'clientPackages.holdStaff', 'appointmentServices.staff');

        $packagesById = $appointment->clientPackages->keyBy('id');

        $linkedPackageIds = $appointment->appointmentServices
            ->pluck('client_package_id')
            ->filter()
            ->unique()
            ->diff($packagesById->keys())
            ->values();

        if ($linkedPackageIds->isNotEmpty()) {
            $extraPackages = ClientPackage::with(['combo.services', 'services'])
                ->whereIn('id', $linkedPackageIds)
                ->get();
            foreach ($extraPackages as $ep) {
                $packagesById->put($ep->id, $ep);
            }
        }

        // Legacy fallback via ClientPackageService.appointment_service_id
        if ($packagesById->isEmpty() && $appointment->appointmentServices->isNotEmpty()) {
            $lineIds = $appointment->appointmentServices->pluck('id')->all();
            $legacyPkgIds = ClientPackageService::whereIn('appointment_service_id', $lineIds)
                ->pluck('client_package_id')
                ->unique()
                ->filter()
                ->values();
            if ($legacyPkgIds->isNotEmpty()) {
                foreach (ClientPackage::with(['combo.services', 'services'])->whereIn('id', $legacyPkgIds)->get() as $lp) {
                    $packagesById->put($lp->id, $lp);
                }
            }
        }

        $apptLineIds = $appointment->appointmentServices->pluck('id')->all();
        $result = [];

        foreach ($packagesById->values() as $pkg) {
            $catalogPool = $pkg->combo?->services ?? collect();
            $catalogPoolIds = $catalogPool->pluck('id')->map(fn ($id) => (int) $id)->all();
            $qtyIncluded = $pkg->effective_quantity_included;
            $catalogQtyIncluded = (int) ($pkg->combo?->quantity_included ?: ($catalogPool->count() ?: $qtyIncluded));
            $isOriginating = ((int) $pkg->appointment_id === (int) $appointment->id);

            $pkgApptLines = $appointment->appointmentServices->filter(function (AppointmentService $l) use ($pkg) {
                if ($l->client_package_id !== null) {
                    return (int) $l->client_package_id === (int) $pkg->id;
                }
                if ($l->combo_id !== null && (int) $l->combo_id === (int) $pkg->combo_id) {
                    return true;
                }

                return $l->combo_name === $pkg->combo_name
                    || $l->discount_reason === "Redeemed from {$pkg->combo_name} package";
            });

            $todayLinesOrdered = $pkgApptLines
                ->where('is_pending', false)
                ->sortBy(fn (AppointmentService $s) => sprintf(
                    '%05d_%015d_%010d',
                    (int) ($s->sort_order ?? 0),
                    $s->start_time ? $s->start_time->getTimestamp() : 0,
                    (int) $s->id
                ))
                ->values();
            $todayLinesBySvc = $todayLinesOrdered->keyBy('service_id');
            $pendingLinesBySvc = $pkgApptLines->where('is_pending', true)->keyBy('service_id');

            // Track extra services marked `is_combo_extra` (plus any legacy non-catalog lines on historical records)
            $legacyOutsideIds = $pkgApptLines->pluck('service_id')
                ->merge($pkg->services->pluck('service_id'))
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->diff($catalogPoolIds)
                ->values()
                ->all();
            $flaggedExtraIds = $pkgApptLines
                ->filter(fn (AppointmentService $l) => (bool) $l->is_combo_extra)
                ->pluck('service_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();
            $extraServiceIds = array_values(array_unique(array_merge($flaggedExtraIds, $legacyOutsideIds)));
            $extraServicesCollection = !empty($legacyOutsideIds)
                ? Service::whereIn('id', $legacyOutsideIds)->get()
                : collect();
            $pool = $catalogPool->concat($extraServicesCollection)->unique('id')->values();

            $redeemedElsewhereIds = $pkg->services
                ->where('status', 'redeemed')
                ->filter(fn ($cps) => !in_array($cps->appointment_service_id, $apptLineIds, true))
                ->pluck('service_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $pkgPendingCpsIds = $pkg->services
                ->where('status', 'pending')
                ->pluck('service_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $activeCount = $todayLinesBySvc->count();
            $redeemedTotal = $pkg->services->where('status', 'redeemed')->count();
            $remainingPendingCount = max(0, $qtyIncluded - $redeemedTotal);

            $counterLabel = ($activeCount === 0 && $redeemedTotal === 0 && $pendingLinesBySvc->isEmpty())
                ? "0 / {$qtyIncluded} Chosen — Decide in Salon"
                : "{$activeCount} Active · {$remainingPendingCount} Pending";

            $poolRows = $pool->map(function (Service $svc) use ($todayLinesBySvc, $pendingLinesBySvc, $redeemedElsewhereIds, $pkgPendingCpsIds, $catalogPoolIds) {
                $sid = (int) $svc->id;
                $todayLine = $todayLinesBySvc->get($sid);
                $pendingLine = $pendingLinesBySvc->get($sid);
                $isExtra = !in_array($sid, $catalogPoolIds, true) || (bool) ($todayLine?->is_combo_extra || $pendingLine?->is_combo_extra);

                if ($todayLine) {
                    $state = 'today';
                } elseif (in_array($sid, $redeemedElsewhereIds, true)) {
                    $state = 'redeemed_elsewhere';
                } elseif ($pendingLine || in_array($sid, $pkgPendingCpsIds, true)) {
                    $state = 'pending';
                } else {
                    $state = 'unselected';
                }

                $lineEnd = $todayLine?->end_time;

                return [
                    'id' => $sid,
                    'service_id' => $sid,
                    'name' => $svc->name,
                    'duration' => (int) ($todayLine?->duration ?: $svc->duration),
                    'catalog_price' => (float) $svc->price,
                    'state' => $state,
                    'is_combo_extra' => $isExtra,
                    'staff_id' => $todayLine?->staff_id,
                    'staff_name' => $todayLine?->staff?->name,
                    'sort_order' => $todayLine ? (int) ($todayLine->sort_order ?? 0) : null,
                    'is_parallel' => $todayLine ? (bool) $todayLine->is_parallel : false,
                    'start_time' => $todayLine?->start_time ? $todayLine->start_time->format('H:i') : '',
                    'end_time' => $lineEnd ? $lineEnd->format('H:i') : '',
                    'time_range_label' => ($todayLine?->start_time && $lineEnd)
                        ? $todayLine->start_time->format('H:i') . '–' . $lineEnd->format('H:i')
                        : '',
                    'appointment_service_id' => $todayLine?->id ?? $pendingLine?->id,
                ];
            })->values()->all();

            $pendingNamedCount = count(array_filter($poolRows, static fn (array $r) => $r['state'] === 'pending'));
            $isUndecidedCombo = ($activeCount === 0 && $redeemedTotal === 0 && $pendingLinesBySvc->isEmpty() && $pendingNamedCount === 0);
            $resolvedHoldStaff = $pkg->holdStaff ?: $appointment->staff;
            $resolvedHoldStart = $pkg->hold_start_time ? Carbon::parse($pkg->hold_start_time) : null;
            $resolvedHoldDuration = (int) ($pkg->hold_duration ?: ($pkg->combo?->effective_duration ?? 60));
            $resolvedHoldEnd = $resolvedHoldStart ? $resolvedHoldStart->copy()->addMinutes(max(1, $resolvedHoldDuration)) : null;

            $result[] = [
                'client_package_id' => $pkg->id,
                'combo_id' => $pkg->combo_id,
                'combo_name' => $pkg->combo_name,
                'is_custom_combo' => (bool) $pkg->is_custom_combo,
                'is_decide_in_salon' => $isUndecidedCombo,
                'hold_staff_id' => $pkg->hold_staff_id ? (int) $pkg->hold_staff_id : ($appointment->staff_id ? (int) $appointment->staff_id : null),
                'hold_staff_name' => $resolvedHoldStaff?->name,
                'hold_start_time' => $resolvedHoldStart ? $resolvedHoldStart->format('H:i') : '',
                'hold_time_range_label' => ($resolvedHoldStart && $resolvedHoldEnd)
                    ? $resolvedHoldStart->format('g:i A') . ' – ' . $resolvedHoldEnd->format('g:i A')
                    : '',
                'hold_duration' => $resolvedHoldDuration,
                'price_paid' => (float) $pkg->price_paid,
                'original_combo_price' => (float) ($pkg->original_combo_price ?? $pkg->combo?->price ?? $pkg->price_paid),
                'combo_override_reason' => $pkg->combo_override_reason,
                'quantity_included' => $qtyIncluded,
                'catalog_quantity_included' => $catalogQtyIncluded,
                'extra_service_ids' => $extraServiceIds,
                'active_count' => $activeCount,
                'pending_count' => $remainingPendingCount,
                'remaining_count' => $remainingPendingCount,
                'pending_named_count' => $pendingNamedCount,
                'redeemed_elsewhere_count' => count($redeemedElsewhereIds),
                'max_selectable_here' => max(0, $qtyIncluded - count($redeemedElsewhereIds)),
                'counter_label' => $counterLabel,
                'is_originating' => $isOriginating,
                'is_paid' => $pkg->sale_id !== null,
                'ordered_today_ids' => $todayLinesOrdered->pluck('service_id')->map(fn ($id) => (int) $id)->values()->all(),
                'pool_services' => $poolRows,
            ];
        }

        return $result;
    }

    /**
     * Validation rule for the staff attributed to an upsell: must be an
     * active (bookable, currently employed) staff member — see
     * Staff::scopeActive().
     */
    private function activeStaffRule()
    {
        return \Illuminate\Validation\Rule::exists('staff', 'id')->where(function ($query) {
            $query->where('bookable', true)
                ->where(function ($q) {
                    $q->where('is_remote', false)->orWhereNull('is_remote');
                })
                ->whereIn('branch', Staff::PHYSICAL_BRANCHES)
                ->where(function ($q) {
                    $q->whereNull('end_date')->orWhere('end_date', '>=', now()->toDateString());
                });
        });
    }

    /**
     * Validated {type, service_id|product_id} pair for an upsell, plus the
     * catalog item's own name — the upsell is always picked from the real
     * Services/Products catalog, never free-typed, so it flows into checkout
     * as a proper sale line item.
     */
    private function validatedUpsellCatalogItem(Request $request): array
    {
        $request->validate([
            'type' => 'required|in:service,product',
            'service_id' => 'required_if:type,service|nullable|exists:services,id',
            'product_id' => 'required_if:type,product|nullable|exists:products,id',
            'amount' => 'required|numeric|min:0',
            'staff_id' => ['required', $this->activeStaffRule()],
        ], [
            'staff_id.exists' => 'Selected staff member is not active.',
        ]);

        if ($request->type === 'service') {
            $service = Service::findOrFail($request->service_id);
            return ['type' => 'service', 'service_id' => $service->id, 'product_id' => null, 'name' => $service->name];
        }

        $product = Product::findOrFail($request->product_id);
        return ['type' => 'product', 'service_id' => null, 'product_id' => $product->id, 'name' => $product->name];
    }

    /**
     * Log an upsell (extra service or product) against a booking, attributed
     * to the active staff member who performed it (drawer "+ Add upsell").
     */
    public function addUpsell(Request $request, Appointment $appointment)
    {
        if ($appointment->sale()->exists()) {
            return $this->rejectPaidBookingMutation($request, true);
        }

        $item = $this->validatedUpsellCatalogItem($request);

        $upsell = AppointmentUpsell::create($item + [
            'appointment_id' => $appointment->id,
            'staff_id' => $request->staff_id,
            'amount' => $request->amount,
            'created_by' => auth()->id(),
        ]);

        $this->syncAdLeadAttributionForAppointment($appointment);

        return response()->json([
            'success' => true,
            'message' => 'Upsell added.',
            'upsell' => $this->formatUpsellLine($upsell->fresh('staff')),
        ]);
    }

    public function updateUpsell(Request $request, Appointment $appointment, AppointmentUpsell $appointmentUpsell)
    {
        if ($appointment->sale()->exists()) {
            return $this->rejectPaidBookingMutation($request, true);
        }

        if ($appointmentUpsell->appointment_id !== $appointment->id) {
            abort(404);
        }

        $item = $this->validatedUpsellCatalogItem($request);

        $appointmentUpsell->update($item + [
            'staff_id' => $request->staff_id,
            'amount' => $request->amount,
        ]);

        $this->syncAdLeadAttributionForAppointment($appointment);

        return response()->json([
            'success' => true,
            'message' => 'Upsell updated.',
            'upsell' => $this->formatUpsellLine($appointmentUpsell->fresh('staff')),
        ]);
    }

    public function destroyUpsell(Request $request, Appointment $appointment, AppointmentUpsell $appointmentUpsell)
    {
        if ($appointment->sale()->exists()) {
            return $this->rejectPaidBookingMutation($request, true);
        }

        if ($appointmentUpsell->appointment_id !== $appointment->id) {
            abort(404);
        }

        $appointmentUpsell->delete();
        $this->syncAdLeadAttributionForAppointment($appointment);

        return response()->json(['success' => true, 'message' => 'Upsell removed.']);
    }

    /**
     * Attach 0.00 QAR package service redemption(s) directly onto an existing or
     * Decide-in-Salon appointment from the Enhanced Calendar drawer or Bookings modal.
     */
    public function redeemPackageServices(Request $request, Appointment $appointment)
    {
        if ($appointment->sale()->exists()) {
            return $this->rejectPaidBookingMutation($request, true);
        }

        $request->validate([
            'redeem_service_ids' => 'required|array|min:1',
            'redeem_service_ids.*' => 'string',
            'redeem_service_staff' => 'nullable|array',
        ]);

        $customer = $appointment->customer
            ?: ($appointment->customer_id ? Customer::find($appointment->customer_id) : null)
            ?: $this->findOrCreateCustomer($appointment->phone, $appointment->customer_name);

        if (!$customer) {
            return response()->json([
                'success' => false,
                'reason' => 'validation',
                'message' => 'A client profile with a phone number is required to redeem a package.',
            ], 422);
        }

        if (!$appointment->customer_id) {
            $appointment->update(['customer_id' => $customer->id]);
        }

        ClientPackage::expireDue($customer->id);

        $rawRedeemStaff = is_array($request->input('redeem_service_staff'))
            ? $request->input('redeem_service_staff')
            : [];

        [$redemptionPlans, $redemptionError] = $this->buildPackageRedemptionPlans(
            (array) $request->input('redeem_service_ids', []),
            $customer,
            $appointment->id,
            $rawRedeemStaff
        );

        if ($redemptionError !== null) {
            return response()->json([
                'success' => false,
                'reason' => 'validation',
                'message' => $redemptionError,
            ], 422);
        }

        $isUnscheduled = $appointment->start_time === null;
        if (!$isUnscheduled) {
            $lastLine = $appointment->appointmentServices()
                ->where('is_pending', false)
                ->whereNotNull('start_time')
                ->orderByDesc('start_time')
                ->first();
            $checkCursor = $lastLine
                ? Carbon::parse($lastLine->end_time)
                : Carbon::parse($appointment->appointment_datetime);

            $validationSlices = [];
            foreach ($redemptionPlans as $plan) {
                $svc = $plan['service'];
                $dur = (int) ($svc->duration ?: 30);
                $validationSlices[] = [
                    'staff_id' => $plan['staff_id'] ?? ($appointment->staff_id ? (int) $appointment->staff_id : null),
                    'start' => $checkCursor->copy(),
                    'duration' => $dur,
                    'service_names' => [$svc->name],
                ];
                $checkCursor->addMinutes($dur);
            }

            $conflict = $this->conflictValidator()->validateBookingOperation(
                (string) $appointment->branch,
                Carbon::parse($appointment->booking_date ?: $appointment->appointment_datetime)->startOfDay(),
                $validationSlices,
                'book',
                false,
                $appointment->id,
                null
            );

            if ($conflict !== null) {
                return $this->conflictValidator()->toResponse($request, $conflict, true);
            }
        }

        DB::transaction(function () use ($appointment, $redemptionPlans) {
            $this->applyRedemptionPlansOntoAppointment($appointment, $redemptionPlans);
            $appointment->decide_in_salon = false;
            $appointment->hold_duration = null;
            $appointment->syncFromServices();
            $this->conflictValidator()->syncAppointmentOvertime($appointment);
            $this->syncAdLeadAttributionForAppointment($appointment);
        });

        return response()->json([
            'success' => true,
            'message' => 'Package service(s) redeemed onto booking.',
            'appointment_id' => $appointment->id,
        ]);
    }

    /**
     * Convert matching unpaid standalone lines on $appointment into 0.00 QAR
     * package redemptions (preventing Visit 2 double-charging) or append new
     * 0.00 QAR redeemed lines, and clean up any stale Visit 1 is_pending rows.
     */
    private function applyRedemptionPlansOntoAppointment(Appointment $appointment, array $redemptionPlans, ?Carbon &$cursor = null): void
    {
        if (empty($redemptionPlans)) {
            return;
        }

        if ($cursor === null && $appointment->start_time !== null) {
            $lastLine = $appointment->appointmentServices()
                ->where('is_pending', false)
                ->whereNotNull('start_time')
                ->orderByDesc('start_time')
                ->first();
            $cursor = $lastLine
                ? Carbon::parse($lastLine->end_time)
                : Carbon::parse($appointment->appointment_datetime);
        }

        $unmatchedStandalone = $appointment->appointmentServices()
            ->where('is_pending', false)
            ->whereNull('client_package_id')
            ->whereNull('combo_id')
            ->whereNull('combo_name')
            ->orderBy('start_time')
            ->orderBy('id')
            ->get()
            ->filter(fn (AppointmentService $l) => !$l->isPackageRedemptionLine())
            ->keyBy('id');

        foreach ($redemptionPlans as $plan) {
            /** @var Service $service */
            $service = $plan['service'];
            /** @var ClientPackage $package */
            $package = $plan['client_package'];

            $matchedStandalone = $unmatchedStandalone->first(function (AppointmentService $line) use ($service): bool {
                if ($line->service_id !== null && (int) $line->service_id === (int) $service->id) {
                    return true;
                }

                return strcasecmp(trim((string) $line->name), trim((string) $service->name)) === 0;
            });

            if ($matchedStandalone) {
                $unmatchedStandalone->forget($matchedStandalone->id);
                $matchedStandalone->update([
                    'service_id' => $service->id,
                    'combo_id' => $package->combo_id,
                    'combo_name' => $package->combo_name,
                    'client_package_id' => $package->id,
                    'staff_id' => $plan['staff_id'] ?? $matchedStandalone->staff_id ?? $appointment->staff_id,
                    'name' => $service->name,
                    'price' => $service->price,
                    'original_price' => $matchedStandalone->original_price ?: $service->price,
                    'discount_type' => 'percent',
                    'discount_value' => 100,
                    'discount_reason' => "Redeemed from {$package->combo_name} package",
                ]);
                $appointmentService = $matchedStandalone->fresh();
            } else {
                $appointmentService = $this->addRedeemedServiceLine(
                    $appointment,
                    $service,
                    $package->combo_name,
                    $cursor,
                    $plan['staff_id'] ?? null,
                    $package->combo_id,
                    $package->id
                );
            }

            $existingPendingRow = ClientPackageService::where('client_package_id', $package->id)
                ->where('service_id', $service->id)
                ->where('status', 'pending')
                ->first();

            if ($existingPendingRow) {
                if ($existingPendingRow->appointment_service_id) {
                    AppointmentService::whereKey($existingPendingRow->appointment_service_id)
                        ->where('is_pending', true)
                        ->delete();
                }
                $existingPendingRow->update([
                    'service_name' => $service->name,
                    'status' => 'redeemed',
                    'redeemed_at' => now(),
                    'appointment_service_id' => $appointmentService->id,
                ]);
            } else {
                ClientPackageService::create([
                    'client_package_id' => $package->id,
                    'service_id' => $service->id,
                    'service_name' => $service->name,
                    'status' => 'redeemed',
                    'redeemed_at' => now(),
                    'appointment_service_id' => $appointmentService->id,
                ]);
            }

            $package->refreshStatus();
        }
    }

    /**
     * Returns true when an appointment has an unpaid originating Combo ("Choose in Salon" / 0 Today services)
     * and no immediate combo services or redemptions have been selected yet for today's visit.
     */
    private function hasUnpickedOriginatingCombo(Appointment $appointment, array $newPackagePlans = [], array $redemptionPlans = []): bool
    {
        $unpaidOriginating = ClientPackage::where('appointment_id', $appointment->id)
            ->whereNull('sale_id')
            ->where('status', '!=', 'cancelled')
            ->get();

        if ($unpaidOriginating->isEmpty()) {
            return false;
        }

        $activeLines = $appointment->appointmentServices()->where('is_pending', false)->get();
        if ($activeLines->isNotEmpty()) {
            return false;
        }

        foreach ($newPackagePlans as $plan) {
            if (!empty($plan['immediate_ids'])) {
                return false;
            }
        }

        if (!empty($redemptionPlans)) {
            return false;
        }

        return true;
    }

    private function formatUpsellLine(AppointmentUpsell $u): array
    {
        return [
            'id' => $u->id,
            'type' => $u->type,
            'service_id' => $u->service_id,
            'product_id' => $u->product_id,
            'name' => $u->name,
            'amount' => (float) $u->amount,
            'staff_id' => $u->staff_id,
            'staff_name' => optional($u->staff)->name ?? 'Unassigned',
        ];
    }

    private function isUnresolvedDecideInSalon(Appointment $appointment): bool
    {
        if (!(bool) $appointment->decide_in_salon) {
            return false;
        }

        if (!empty($appointment->combo_name)) {
            return false;
        }

        if ($appointment->appointmentServices()->where('is_pending', false)->exists()) {
            return false;
        }

        if (ClientPackage::where('appointment_id', $appointment->id)->exists()) {
            return false;
        }

        return true;
    }

    public function payment(Request $request, Appointment $appointment)
    {
        if ($appointment->sale()->exists()) {
            return redirect()->route('appointments.revenue.index')
                ->with('error', 'This appointment has already been checked out.');
        }

        if ($this->isUnresolvedDecideInSalon($appointment)) {
            return $this->conflictValidator()->toResponse($request, [
                'reason' => 'decide_in_salon',
                'field' => 'services',
                'message' => 'Please add the service(s) or combo performed before completing checkout.',
            ]);
        }

        $appointment->load('customer', 'staff', 'upsells.staff');
        $serviceItems = $this->appointmentServiceItems($appointment);
        $servicesTotal = array_sum(array_column($serviceItems, 'price'));
        $servicesDuration = array_sum(array_column($serviceItems, 'duration'));
        $serviceDiscountTotal = array_sum(array_column($serviceItems, 'discount_amount'));
        $products = Product::orderBy('name')->get();

        $upsellItems = $appointment->upsells->map(fn($u) => $this->formatUpsellLine($u))->values()->all();
        $upsellsTotal = array_sum(array_column($upsellItems, 'amount'));

        $combos = Combo::with('services')->where('status', 'active')->orderBy('name')->get()
            ->map(fn($c) => [
                'id' => $c->id,
                'name' => $c->name,
                'price' => (float) $c->price,
                'quantity_included' => $c->quantity_included ?? $c->services->count(),
                'services' => $c->services->map(fn($s) => ['id' => $s->id, 'name' => $s->name, 'duration' => $s->duration])->values(),
            ])
            ->filter(fn($c) => $c['services']->isNotEmpty())
            ->values();

        $pendingPackageServices = $appointment->customer
            ? $appointment->customer->redeemablePackageServices($appointment->id)
            : [];

        // A combo can already have been sold at booking time (via the
        // calendar drawer's own "+ Add Combo") - it's just never been paid
        // for yet. Surface it here so the checkout total/summary accounts
        // for it from the moment the page loads, not only after this
        // checkout's own "sell a package" picker is used.
        $unpaidPackages = ClientPackage::where('appointment_id', $appointment->id)
            ->whereNull('sale_id')
            ->where('status', '!=', 'cancelled')
            ->get(['id', 'combo_name', 'price_paid', 'original_combo_price', 'is_custom_combo', 'combo_override_reason', 'quantity_included']);
        $unpaidPackagesTotal = (float) $unpaidPackages->sum('price_paid');
        $hasUnpickedOriginatingCombo = $this->hasUnpickedOriginatingCombo($appointment);

        return view('revenue.payment', compact(
            'appointment',
            'serviceItems',
            'servicesTotal',
            'servicesDuration',
            'serviceDiscountTotal',
            'products',
            'upsellItems',
            'upsellsTotal',
            'combos',
            'pendingPackageServices',
            'unpaidPackages',
            'unpaidPackagesTotal',
            'hasUnpickedOriginatingCombo'
        ));
    }

    public function storePayment(Request $request, Appointment $appointment)
    {
        $request->validate([
            'discount_type' => 'nullable|in:flat,percent',
            'discount_value' => 'nullable|numeric|min:0',
            'tip_amount' => 'nullable|numeric|min:0',
            'products' => 'nullable|array',
            'products.*.product_id' => 'required_with:products|exists:products,id',
            'products.*.quantity' => 'required_with:products|integer|min:1',
            'products.*.staff_id' => 'nullable|exists:staff,id',
            'payments.cash' => 'nullable|numeric|min:0',
            'payments.card' => 'nullable|numeric|min:0',
            'payments.online_transfer' => 'nullable|numeric|min:0',
            // New combo packages sold at this checkout - only services done
            // today need naming; anything else the package includes is
            // automatically banked as a pending balance.
            'packages' => 'nullable|array',
            'packages.*.combo_id' => 'required_with:packages|integer|exists:combos,id',
            'packages.*.immediate_service_ids' => 'nullable|array',
            'packages.*.immediate_service_ids.*' => 'integer|exists:services,id',
            'packages.*.pending_service_ids' => 'nullable|array',
            'packages.*.pending_service_ids.*' => 'integer|exists:services,id',
            'packages.*.extra_service_ids' => 'nullable|array',
            'packages.*.extra_service_ids.*' => 'integer|exists:services,id',
            'packages.*.custom_price' => 'nullable|numeric|min:0',
            'packages.*.is_custom_combo' => 'nullable|boolean',
            'packages.*.combo_override_reason' => 'nullable|string|max:150',
            'packages.*.custom_quantity' => 'nullable|integer|min:1',
            'packages.*.service_staff' => 'nullable|array',
            // Previously-purchased pending balance being redeemed today -
            // each a "{client_package_id}:{service_id}" token, fully
            // re-validated in buildPackageRedemptionPlans().
            'redeem_service_ids' => 'nullable|array',
            'redeem_service_ids.*' => 'string',
            'redeem_service_staff' => 'nullable|array',
            'redeem_points' => 'nullable|integer|min:0',
            'package_prepurchase_only' => 'nullable|boolean',
        ]);

        $alreadyCheckedOut = false;
        $validationError = null;
        $decideInSalonCheckoutError = null;
        $unpickedComboCheckoutError = null;
        $purchasedPackages = [];
        $pointsEarned = 0;
        $customer = null;

        try {
            DB::transaction(function () use (
                $request,
                $appointment,
                &$alreadyCheckedOut,
                &$validationError,
                &$decideInSalonCheckoutError,
                &$unpickedComboCheckoutError,
                &$purchasedPackages,
                &$pointsEarned,
                &$customer
            ) {
                $lockedAppointment = Appointment::whereKey($appointment->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($lockedAppointment->sale()->exists()) {
                    $alreadyCheckedOut = true;
                    return;
                }

                $customer = $lockedAppointment->customer_id
                    ? Customer::whereKey($lockedAppointment->customer_id)->lockForUpdate()->first()
                    : $this->findOrCreateCustomer($lockedAppointment->phone, $lockedAppointment->customer_name);

                // The expiration engine: reconcile this client's packages against
                // real time before trusting anything about what's still redeemable.
                if ($customer) {
                    ClientPackage::expireDue($customer->id);
                }

                $requestedRedeemPoints = (int) ($request->input('redeem_points', 0));
                if ($requestedRedeemPoints > 0) {
                    if (!$customer || $requestedRedeemPoints > (int) $customer->loyalty_points) {
                        $validationError = 'Insufficient loyalty points to redeem.';
                        return;
                    }
                }

                [$packagePlans, $packagePlanError] = $this->buildPackagePurchasePlans($request->input('packages', []));
                if ($packagePlanError) {
                    $validationError = $packagePlanError;
                    return;
                }
                if (!empty($packagePlans) && !$customer) {
                    $validationError = 'A client profile with a phone number is required to purchase a package.';
                    return;
                }

                $rawRedeemStaff = is_array($request->input('redeem_service_staff'))
                    ? $request->input('redeem_service_staff')
                    : [];
                [$redemptionPlans, $redemptionPlanError] = $customer
                    ? $this->buildPackageRedemptionPlans($request->input('redeem_service_ids', []), $customer, $lockedAppointment->id, $rawRedeemStaff)
                    : [[], (!empty($request->input('redeem_service_ids', [])) ? 'A client profile with a phone number is required to redeem a package.' : null)];
                if ($redemptionPlanError) {
                    $validationError = $redemptionPlanError;
                    return;
                }

                $serviceItems = $this->appointmentServiceItems($lockedAppointment);

                // Smart Coverage (P1-1): If an unpaid standalone service line on this visit
                // matches a package slot being redeemed right now, cover its price at 0.00 QAR
                // instead of charging full catalog price + burning the package slot.
                $remainingCoverableIndices = [];
                foreach ($serviceItems as $idx => $item) {
                    if (empty($item['is_package_redemption']) && empty($item['combo_name']) && (float) ($item['price'] ?? 0) > 0) {
                        $remainingCoverableIndices[] = $idx;
                    }
                }

                $coveredStandaloneAmount = 0.0;
                foreach ($redemptionPlans as $plan) {
                    $redeemSvc = $plan['service'];
                    $matchedPos = null;
                    foreach ($remainingCoverableIndices as $pos => $itemIdx) {
                        $candItem = $serviceItems[$itemIdx];
                        $idMatch = !empty($candItem['service_id']) && (int) $candItem['service_id'] === (int) $redeemSvc->id;
                        $nameMatch = strcasecmp(trim((string) ($candItem['name'] ?? '')), trim((string) $redeemSvc->name)) === 0;
                        if ($idMatch || $nameMatch) {
                            $matchedPos = $pos;
                            $coveredStandaloneAmount += (float) $candItem['price'];
                            break;
                        }
                    }
                    if ($matchedPos !== null) {
                        unset($remainingCoverableIndices[$matchedPos]);
                    }
                }

                $servicesTotal = max(0.0, round(array_sum(array_column($serviceItems, 'price')) - $coveredStandaloneAmount, 2));

                // A combo bought at booking time already has its ClientPackage row
                // (and any immediate services already added as 0-cost lines) - it's
                // just never been paid for yet. Charge for it here alongside any
                // brand-new combo being sold at this checkout.
                $unpaidBookingPackages = ClientPackage::where('appointment_id', $lockedAppointment->id)
                    ->whereNull('sale_id')
                    ->where('status', '!=', 'cancelled')
                    ->lockForUpdate()
                    ->get();

                if (
                    $lockedAppointment->decide_in_salon
                    && empty($serviceItems)
                    && empty($packagePlans)
                    && $unpaidBookingPackages->isEmpty()
                    && empty($redemptionPlans)
                ) {
                    $decideInSalonCheckoutError = 'Please add the service(s) or combo performed before completing checkout.';
                    return;
                }

                if (
                    $this->hasUnpickedOriginatingCombo($lockedAppointment, $packagePlans, $redemptionPlans)
                    && !$request->boolean('package_prepurchase_only')
                ) {
                    $unpickedComboCheckoutError = self::UNPICKED_COMBO_CHECKOUT_MESSAGE;
                    return;
                }

                $packagesTotal = array_reduce($packagePlans, fn($sum, $plan) => $sum + (float) $plan['combo']->price, 0)
                    + (float) $unpaidBookingPackages->sum('price_paid');

                $productLines = [];
                $productsTotal = 0;
                foreach ($request->input('products', []) as $line) {
                    $product = Product::whereKey($line['product_id'])->lockForUpdate()->first();
                    if (!$product) continue;
                    $qty = (int) $line['quantity'];
                    $lineTotal = $product->price * $qty;
                    $productsTotal += $lineTotal;
                    $lineStaffId = !empty($line['staff_id']) ? (int) $line['staff_id'] : $lockedAppointment->staff_id;
                    $productLines[] = [
                        'product' => $product,
                        'product_id' => $product->id,
                        'staff_id' => $lineStaffId,
                        'name' => $product->name,
                        'price' => $product->price,
                        'quantity' => $qty,
                        'total' => $lineTotal,
                    ];
                }

                // Upsells logged from the calendar drawer are charged at checkout too,
                // folded into services/products revenue by their own type.
                $upsells = $lockedAppointment->upsells()->get();
                $servicesTotal += (float) $upsells->where('type', 'service')->sum('amount');
                $productsTotal += (float) $upsells->where('type', 'product')->sum('amount');

                $subtotal = $servicesTotal + $productsTotal + $packagesTotal;

                $discountType = $request->discount_type;
                $discountValue = (float) ($request->discount_value ?? 0);
                $discountAmount = 0;
                if ($discountType === 'percent') {
                    $discountAmount = round($subtotal * min($discountValue, 100) / 100, 2);
                } elseif ($discountType === 'flat') {
                    $discountAmount = round(min($discountValue, $subtotal), 2);
                }

                $effectiveRedeemPoints = 0;
                if ($requestedRedeemPoints > 0 && $customer) {
                    $maxRedeemableAmount = max(0.0, $subtotal - $discountAmount);
                    $effectiveRedeemPoints = (int) min($requestedRedeemPoints, floor($maxRedeemableAmount));
                    if ($effectiveRedeemPoints > 0) {
                        $discountAmount = round($discountAmount + $effectiveRedeemPoints, 2);
                        if (!$discountType) {
                            $discountType = 'flat';
                            $discountValue = $discountAmount;
                        }
                    }
                }

                $tipAmount = round((float) ($request->tip_amount ?? 0), 2);
                $totalAmount = round(max(0, $subtotal - $discountAmount) + $tipAmount, 2);

                $payments = array_filter([
                    'cash' => (float) ($request->input('payments.cash', 0)),
                    'card' => (float) ($request->input('payments.card', 0)),
                    'online_transfer' => (float) ($request->input('payments.online_transfer', 0)),
                ], fn($amount) => $amount > 0);

                $paidTotal = round(array_sum($payments), 2);

                // A checkout that's entirely a free package redemption can legitimately
                // have nothing due - only reject when the tendered amount doesn't
                // actually match what's owed, not merely because no method was filled in.
                if (abs($paidTotal - $totalAmount) > 0.01) {
                    $validationError = sprintf(
                        'Payment total (%.2f QAR) does not match the amount due (%.2f QAR).',
                        $paidTotal,
                        $totalAmount
                    );
                    return;
                }

                // Seeded with any packages already created at booking time - they
                // still need a sale_id and a SaleItem now that they're being paid for.
                $purchasedPackages = $unpaidBookingPackages->all();

                $lastLine = $lockedAppointment->appointmentServices()
                    ->where('is_pending', false)
                    ->whereNotNull('start_time')
                    ->orderByDesc('start_time')
                    ->first();
                $cursor = $lastLine ? $lastLine->end_time : $lockedAppointment->appointment_datetime;

                if (!empty($redemptionPlans)) {
                    $this->applyRedemptionPlansOntoAppointment($lockedAppointment, $redemptionPlans, $cursor);
                }

                if ($customer && !empty($packagePlans)) {
                    $purchasedPackages = array_merge(
                        $purchasedPackages,
                        $this->createPackagePurchases($lockedAppointment, $customer, $packagePlans, $cursor)
                    );
                }

                // Re-fetch now that the redemption/immediate lines above actually
                // exist, so the sale's service line items include them (still at
                // their 0 price - $servicesTotal itself doesn't change). Also
                // reload clientPackageService so SaleItem.client_package_service_id
                // links every performed package slot to its sale line.
                if ($redemptionPlans || $packagePlans) {
                    $lockedAppointment->syncFromServices();
                }
                $serviceItems = $this->appointmentServiceItems(
                    $lockedAppointment->load('appointmentServices.clientPackageService')
                );

                $resolvedBranch = $lockedAppointment->branch ?: ($request->input('branch') ?: 'old_airport');

                $sale = Sale::create([
                    'appointment_id' => $lockedAppointment->id,
                    'customer_id' => $customer?->id,
                    'staff_id' => $lockedAppointment->staff_id,
                    'created_by' => auth()->id(),
                    'branch' => $resolvedBranch,
                    'services_total' => $servicesTotal,
                    'products_total' => $productsTotal,
                    'packages_total' => $packagesTotal,
                    'discount_type' => $discountType,
                    'discount_value' => $discountValue,
                    'discount_amount' => $discountAmount,
                    'tip_amount' => $tipAmount,
                    'total_amount' => $totalAmount,
                ]);

                foreach ($serviceItems as $item) {
                    SaleItem::create([
                        'sale_id' => $sale->id,
                        'type' => 'service',
                        'staff_id' => $item['staff_id'] ?? null,
                        'client_package_service_id' => $item['client_package_service_id'] ?? null,
                        'name' => $item['name'],
                        'price' => $item['price'],
                        'original_price' => $item['original_price'],
                        'discount_amount' => $item['discount_amount'],
                        'quantity' => 1,
                        'total' => $item['price'],
                    ]);
                }

                foreach ($productLines as $line) {
                    SaleItem::create([
                        'sale_id' => $sale->id,
                        'type' => 'product',
                        'product_id' => $line['product_id'],
                        'staff_id' => $line['staff_id'] ?? $lockedAppointment->staff_id,
                        'name' => $line['name'],
                        'price' => $line['price'],
                        'quantity' => $line['quantity'],
                        'total' => $line['total'],
                    ]);

                    /** @var Product $productModel */
                    $productModel = $line['product'];
                    $productModel->update([
                        'stock_quantity' => max(0, (int) $productModel->stock_quantity - (int) $line['quantity']),
                    ]);
                }

                foreach ($upsells as $upsell) {
                    SaleItem::create([
                        'sale_id' => $sale->id,
                        'type' => $upsell->type,
                        'product_id' => $upsell->product_id,
                        'staff_id' => $upsell->staff_id ?? $lockedAppointment->staff_id,
                        'name' => $upsell->name . ' (Upsell)',
                        'price' => $upsell->amount,
                        'quantity' => 1,
                        'total' => $upsell->amount,
                    ]);

                    if ($upsell->type === 'product' && $upsell->product_id) {
                        $upsellProduct = Product::whereKey($upsell->product_id)->lockForUpdate()->first();
                        if ($upsellProduct) {
                            $upsellProduct->update([
                                'stock_quantity' => max(0, (int) $upsellProduct->stock_quantity - 1),
                            ]);
                        }
                    }
                }

                $paidAt = now('Asia/Qatar');

                foreach ($purchasedPackages as $pkg) {
                    $pkg->loadMissing('combo');
                    $validityDays = (int) ($pkg->validity_days ?: ($pkg->combo?->validity_days ?: 7));
                    if ($validityDays <= 0) {
                        $validityDays = 7;
                    }

                    $pkg->update([
                        'sale_id' => $sale->id,
                        'validity_days' => $validityDays,
                        'purchased_at' => $paidAt,
                        'expires_at' => $paidAt->copy()->addDays($validityDays)->endOfDay(),
                    ]);
                    $pkg->refreshStatus();

                    SaleItem::create([
                        'sale_id' => $sale->id,
                        'type' => 'package',
                        'name' => $pkg->combo_name . ($pkg->is_custom_combo ? ' (Custom Package)' : ' (Package)'),
                        'price' => $pkg->price_paid,
                        'original_price' => $pkg->original_combo_price ?? $pkg->price_paid,
                        'quantity' => 1,
                        'total' => $pkg->price_paid,
                    ]);
                }

                $activeAppointmentServiceIds = $lockedAppointment->appointmentServices
                    ->where('is_pending', false)
                    ->pluck('id')
                    ->all();
                if (!empty($activeAppointmentServiceIds)) {
                    ClientPackageService::whereIn('appointment_service_id', $activeAppointmentServiceIds)
                        ->where('status', 'redeemed')
                        ->update(['sale_id' => $sale->id]);
                }

                foreach ($payments as $method => $amount) {
                    SalePayment::create([
                        'sale_id' => $sale->id,
                        'method' => $method,
                        'amount' => round($amount, 2),
                    ]);
                }

                $dominantMethod = $payments ? array_search(max($payments), $payments) : null;
                $netSalePrice = AdLeadEntry::netSaleAmount($sale);
                $updatedLifetimeRevenue = $this->calculateVerifiedLifetimeRevenue(
                    $customer?->id ?: ($lockedAppointment->customer_id ? (int) $lockedAppointment->customer_id : null),
                    $lockedAppointment->phone
                );

                $lockedAppointment->update([
                    'branch' => $resolvedBranch,
                    'status' => 'completed',
                    'decide_in_salon' => false,
                    'hold_duration' => null,
                    'price' => $netSalePrice,
                    'lifetime_revenue' => $updatedLifetimeRevenue,
                    'payment_method' => $dominantMethod,
                    'paid_at' => now(),
                ]);

                $this->freebieService()->onAppointmentPaidOrCompleted($lockedAppointment);

                $this->markAppointmentLeadsAsBooked($lockedAppointment);
                $this->syncAdLeadAttributionForAppointment($lockedAppointment);

                if ($customer && $effectiveRedeemPoints > 0) {
                    LoyaltyTransaction::create([
                        'customer_id' => $customer->id,
                        'sale_id' => $sale->id,
                        'type' => 'redeem',
                        'points' => -$effectiveRedeemPoints,
                        'description' => 'Redeemed at checkout #' . $sale->id,
                        'created_by' => auth()->id(),
                    ]);
                    $customer->decrement('loyalty_points', $effectiveRedeemPoints);
                }

                if ($customer) {
                    $pointsEarned = $customer->earnPointsForSale($sale);
                }
            });
        } catch (UniqueConstraintViolationException) {
            return redirect()->route('appointments.revenue.index')
                ->with('error', 'This appointment has already been checked out.');
        }

        if ($alreadyCheckedOut) {
            return redirect()->route('appointments.revenue.index')
                ->with('error', 'This appointment has already been checked out.');
        }

        if ($decideInSalonCheckoutError !== null) {
            return $this->conflictValidator()->toResponse($request, [
                'reason' => 'decide_in_salon',
                'field' => 'services',
                'message' => $decideInSalonCheckoutError,
            ]);
        }

        if ($unpickedComboCheckoutError !== null) {
            return $this->conflictValidator()->toResponse($request, [
                'reason' => 'combo_tbd',
                'field' => 'package_prepurchase_only',
                'message' => $unpickedComboCheckoutError,
            ]);
        }

        if ($validationError !== null) {
            return redirect()->back()->withInput()->with('error', $validationError);
        }

        $packageNote = count($purchasedPackages)
            ? ' ' . count($purchasedPackages) . ' package' . (count($purchasedPackages) === 1 ? '' : 's') . ' sold.'
            : '';

        return redirect()->route('appointments.revenue.index')
            ->with('success', 'Payment recorded successfully.' . $packageNote . ($pointsEarned && $customer ? " {$customer->name} earned {$pointsEarned} loyalty points." : ''));
    }

    /**
     * Validates the combo packages a client is buying at this checkout or
     * booking: a package only needs to say which of its pool services (up
     * to quantity_included of them) are being done today - nothing forces
     * every included slot to be decided up front. Whatever's left over is
     * automatically banked as a pending balance, not locked to a specific
     * service, and gets chosen later at redemption time instead. Returns
     * [plans, null] on success or [[], message] on the first invalid entry -
     * nothing is written to the database yet.
     */
    private function buildPackagePurchasePlans(array $packages, ?string $branch = null): array
    {
        $plans = [];
        $canonicalBranch = $branch ? (Customer::normalizeBranch($branch) ?? $branch) : null;

        foreach ($packages as $pkg) {
            $rawImmediateIds = array_values(array_unique(array_map('intval', $pkg['immediate_service_ids'] ?? [])));
            $rawPendingIds = array_values(array_diff(
                array_unique(array_map('intval', $pkg['pending_service_ids'] ?? [])),
                $rawImmediateIds
            ));
            $rawServiceStaff = is_array($pkg['service_staff'] ?? null) ? $pkg['service_staff'] : [];
            $rawServiceSort = is_array($pkg['service_sort_order'] ?? null) ? $pkg['service_sort_order'] : [];
            $rawServiceParallel = is_array($pkg['service_parallel'] ?? null) ? $pkg['service_parallel'] : [];

            if (!empty($rawServiceSort)) {
                $origPos = array_flip($rawImmediateIds);
                usort($rawImmediateIds, static function (int $a, int $b) use ($rawServiceSort, $origPos): int {
                    $sa = $rawServiceSort[$a] ?? ($rawServiceSort[(string) $a] ?? null);
                    $sb = $rawServiceSort[$b] ?? ($rawServiceSort[(string) $b] ?? null);
                    $ka = ($sa !== null && $sa !== '') ? (int) $sa : ($origPos[$a] ?? 0);
                    $kb = ($sb !== null && $sb !== '') ? (int) $sb : ($origPos[$b] ?? 0);
                    if ($ka !== $kb) {
                        return $ka <=> $kb;
                    }

                    return ($origPos[$a] ?? 0) <=> ($origPos[$b] ?? 0);
                });
            }

            $combo = Combo::with('services')->find($pkg['combo_id'] ?? null);
            if (!$combo) {
                return [[], 'Selected combo package no longer exists.', null];
            }

            $catalogPool = $combo->services->keyBy('id');
            $catalogPoolIds = $catalogPool->keys()->map(fn ($id) => (int) $id)->all();
            $catalogQty = (int) ($combo->quantity_included ?: $catalogPool->count());
            $originalComboPrice = round((float) $combo->price, 2);

            $rawExtraIds = array_values(array_unique(array_filter(array_map('intval', (array) ($pkg['extra_service_ids'] ?? [])))));
            $hasCustomPrice = array_key_exists('custom_price', $pkg) && $pkg['custom_price'] !== null && $pkg['custom_price'] !== '';
            $rawCustomPrice = $hasCustomPrice ? $pkg['custom_price'] : null;
            $isCustomFlag = filter_var($pkg['is_custom_combo'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $rawOverrideReason = isset($pkg['combo_override_reason']) ? trim((string) $pkg['combo_override_reason']) : '';
            $hasCustomQty = array_key_exists('custom_quantity', $pkg) && $pkg['custom_quantity'] !== null && $pkg['custom_quantity'] !== '';
            $rawCustomQty = $hasCustomQty ? (int) $pkg['custom_quantity'] : null;

            if ($hasCustomPrice && (!is_numeric($rawCustomPrice) || (float) $rawCustomPrice < 0)) {
                return [[], "\"{$combo->name}\": custom price must be a valid number greater than or equal to 0.", [
                    'reason' => 'validation',
                    'field' => 'packages',
                    'message' => "\"{$combo->name}\": custom price must be a valid number greater than or equal to 0.",
                ]];
            }

            if (mb_strlen($rawOverrideReason) > 150) {
                return [[], "\"{$combo->name}\": exception note must be 150 characters or fewer.", [
                    'reason' => 'validation',
                    'field' => 'packages',
                    'message' => "\"{$combo->name}\": exception note must be 150 characters or fewer.",
                ]];
            }

            $overrideReason = $rawOverrideReason !== '' ? $rawOverrideReason : null;
            $agreedPrice = $hasCustomPrice ? round((float) $rawCustomPrice, 2) : $originalComboPrice;
            $priceChanged = abs($agreedPrice - $originalComboPrice) > 0.009;
            $allowCustomization = $isCustomFlag || !empty($rawExtraIds) || $hasCustomPrice || $hasCustomQty;

            $nonCatalogImmediate = array_values(array_diff($rawImmediateIds, $catalogPoolIds));
            $nonCatalogPending = array_values(array_diff($rawPendingIds, $catalogPoolIds));
            $nonCatalogExtra = array_values(array_diff($rawExtraIds, $catalogPoolIds));

            if (!empty($nonCatalogImmediate) || !empty($nonCatalogPending) || !empty($nonCatalogExtra)) {
                $invalidPoolMsg = "Selected service is not part of this combo's allowed service list.";

                return [[], $invalidPoolMsg, [
                    'reason' => 'validation',
                    'field' => 'packages',
                    'message' => $invalidPoolMsg,
                ]];
            }

            $poolServices = $catalogPool->map(fn ($s) => $s);

            $totalSelected = count($rawImmediateIds) + count($rawPendingIds);
            if (!$allowCustomization && $totalSelected > $catalogQty) {
                return [[], "\"{$combo->name}\" only includes {$catalogQty} service(s) across Today and Pending.", null];
            }

            if ($allowCustomization) {
                if ($rawCustomQty !== null && $rawCustomQty > 0) {
                    $quantityIncluded = max($rawCustomQty, $totalSelected);
                } elseif ($totalSelected > $catalogQty) {
                    $quantityIncluded = $totalSelected;
                } elseif ($isCustomFlag && $totalSelected > 0) {
                    $quantityIncluded = $totalSelected;
                } else {
                    $quantityIncluded = $catalogQty;
                }
            } else {
                $quantityIncluded = $catalogQty;
            }

            $allSelectedOrdered = array_values(array_merge($rawImmediateIds, $rawPendingIds));
            $selectedExtraIds = [];
            if ($totalSelected > $catalogQty) {
                $overflowNeeded = $totalSelected - $catalogQty;
                $selectedExtraIds = array_values(array_intersect($rawExtraIds, $allSelectedOrdered));
                if (count($selectedExtraIds) < $overflowNeeded) {
                    foreach (array_reverse($allSelectedOrdered) as $candId) {
                        if (!in_array($candId, $selectedExtraIds, true)) {
                            $selectedExtraIds[] = $candId;
                            if (count($selectedExtraIds) >= $overflowNeeded) {
                                break;
                            }
                        }
                    }
                }
            }
            $isCustomCombo = $priceChanged
                || !empty($selectedExtraIds)
                || ($totalSelected > $catalogQty)
                || ($quantityIncluded !== $catalogQty)
                || ($isCustomFlag && $totalSelected > 0 && $totalSelected !== $catalogQty);

            $serviceStaff = [];
            $serviceSortOrder = [];
            $serviceParallel = [];

            foreach ($rawImmediateIds as $seqIdx => $sid) {
                $rawSortVal = $rawServiceSort[$sid] ?? ($rawServiceSort[(string) $sid] ?? null);
                if ($rawSortVal !== null && $rawSortVal !== '') {
                    $serviceSortOrder[$sid] = (int) $rawSortVal;
                }
                $rawParVal = $rawServiceParallel[$sid] ?? ($rawServiceParallel[(string) $sid] ?? false);
                $serviceParallel[$sid] = filter_var($rawParVal, FILTER_VALIDATE_BOOLEAN);

                $rawAssigned = $rawServiceStaff[$sid] ?? ($rawServiceStaff[(string) $sid] ?? null);
                if ($rawAssigned === null || $rawAssigned === '') {
                    continue;
                }

                $assignedStaffId = (int) $rawAssigned;
                $service = $poolServices->get($sid);
                $assignedStaff = \App\Models\Staff::find($assignedStaffId);

                if (!$assignedStaff) {
                    return [[], "Selected staff member for \"{$service->name}\" no longer exists.", [
                        'reason' => 'validation',
                        'field' => 'staff_id',
                        'message' => "Selected staff member for \"{$service->name}\" no longer exists.",
                    ]];
                }

                $unskilled = $this->conflictValidator()->unskilledServices($assignedStaffId, [$service->name], $canonicalBranch);
                if (!empty($unskilled)) {
                    $eligibleNames = $canonicalBranch
                        ? $this->conflictValidator()->eligibleBranchStaffNames($canonicalBranch, $unskilled, $assignedStaffId)
                        : [];
                    $eligibleSuffix = !empty($eligibleNames) ? ' Eligible staff: ' . implode(', ', $eligibleNames) . '.' : '';
                    $msg = "Cannot book: {$assignedStaff->name} does not have the required skill for {$service->name}.{$eligibleSuffix}";

                    return [[], $msg, [
                        'reason' => BookingConflictValidator::REASON_MISSING_SKILL,
                        'field' => 'staff_id',
                        'message' => $msg,
                    ]];
                }

                $serviceStaff[$sid] = $assignedStaffId;
            }

            $plans[] = [
                'combo' => $combo,
                'immediate_ids' => $rawImmediateIds,
                'pending_ids' => $rawPendingIds,
                'extra_service_ids' => $selectedExtraIds,
                'service_staff' => $serviceStaff,
                'service_sort_order' => $serviceSortOrder,
                'service_parallel' => $serviceParallel,
                'pool' => $poolServices,
                'quantity_included' => $quantityIncluded,
                'original_combo_price' => $originalComboPrice,
                'agreed_price' => $agreedPrice,
                'is_custom_combo' => $isCustomCombo,
                'combo_override_reason' => $isCustomCombo ? $overrideReason : null,
            ];
        }

        return [$plans, null, null];
    }

    private function buildPackageRedemptionPlans(
        array $tokens,
        Customer $customer,
        ?int $forAppointmentId = null,
        array $redeemServiceStaff = [],
        ?string $branch = null,
        array $redeemServiceSort = [],
        array $redeemServiceParallel = [],
        bool $excludeOwnRedemptions = false
    ): array {
        $plans = [];
        $claimedPerPackage = [];
        $canonicalBranch = $branch ? (Customer::normalizeBranch($branch) ?? $branch) : null;
        $ownLineIds = ($excludeOwnRedemptions && $forAppointmentId)
            ? AppointmentService::where('appointment_id', $forAppointmentId)->pluck('id')->map(fn ($id) => (int) $id)->all()
            : [];

        foreach ($tokens as $token) {
            $parts = explode(':', (string) $token, 2);
            $package = ClientPackage::with('redeemedServices')->find((int) ($parts[0] ?? 0));
            $service = Service::find((int) ($parts[1] ?? 0));

            if (!$package || !$service) {
                return [[], 'One of the selected package services is no longer available to redeem.', null];
            }

            if ((int) $package->customer_id !== (int) $customer->id) {
                return [[], 'That package does not belong to this client.', null];
            }

            $otherRedeemed = empty($ownLineIds)
                ? $package->redeemedServices
                : $package->redeemedServices->filter(fn ($rs) => !in_array((int) $rs->appointment_service_id, $ownLineIds, true));

            $isStillEligible = $package->canRedeem($forAppointmentId)
                || ($excludeOwnRedemptions && !empty($ownLineIds) && $package->redeemedServices->contains(fn ($rs) => in_array((int) $rs->appointment_service_id, $ownLineIds, true)) && !$package->isExpired());

            if (!$isStillEligible) {
                $package->refreshStatus();
                return [[], "{$package->combo_name} has expired or has no remaining balance to redeem.", null];
            }

            $combo = Combo::with('services')->find($package->combo_id);
            $isPendingExtraService = $package->services()
                ->where('service_id', $service->id)
                ->where('status', 'pending')
                ->exists();
            if (!$combo || (!$combo->services->contains('id', $service->id) && !$isPendingExtraService)) {
                return [[], "\"{$service->name}\" is not part of {$package->combo_name}.", null];
            }

            if ($otherRedeemed->contains('service_id', $service->id)) {
                return [[], "\"{$service->name}\" has already been redeemed from {$package->combo_name}.", null];
            }

            $claimedPerPackage[$package->id] = ($claimedPerPackage[$package->id] ?? 0) + 1;
            if ($otherRedeemed->count() + $claimedPerPackage[$package->id] > $package->quantity_included) {
                return [[], "{$package->combo_name} doesn't have enough remaining balance for this selection.", null];
            }

            $canonicalToken = "{$package->id}:{$service->id}";
            $rawAssigned = $redeemServiceStaff[(string) $token] ?? ($redeemServiceStaff[$canonicalToken] ?? null);
            $assignedStaffId = null;
            if ($rawAssigned !== null && $rawAssigned !== '') {
                $assignedStaffId = (int) $rawAssigned;
                $assignedStaff = Staff::find($assignedStaffId);
                if (!$assignedStaff) {
                    return [[], "Selected staff member for \"{$service->name}\" no longer exists.", null];
                }
                $unskilled = $this->conflictValidator()->unskilledServices($assignedStaffId, [$service->name], $canonicalBranch);
                if (!empty($unskilled)) {
                    $eligibleNames = $canonicalBranch
                        ? $this->conflictValidator()->eligibleBranchStaffNames($canonicalBranch, $unskilled, $assignedStaffId)
                        : [];
                    $eligibleSuffix = !empty($eligibleNames) ? ' Eligible staff: ' . implode(', ', $eligibleNames) . '.' : '';
                    $msg = "Cannot book: {$assignedStaff->name} does not have the required skill for {$service->name}.{$eligibleSuffix}";

                    return [[], $msg, [
                        'reason' => BookingConflictValidator::REASON_MISSING_SKILL,
                        'field' => 'staff_id',
                        'message' => $msg,
                    ]];
                }
            }

            $rawSort = $redeemServiceSort[(string) $token] ?? ($redeemServiceSort[$canonicalToken] ?? null);
            $rawPar = $redeemServiceParallel[(string) $token] ?? ($redeemServiceParallel[$canonicalToken] ?? false);

            $plans[] = [
                'client_package' => $package,
                'service' => $service,
                'staff_id' => $assignedStaffId,
                'sort_order' => ($rawSort !== null && $rawSort !== '') ? (int) $rawSort : null,
                'is_parallel' => filter_var($rawPar, FILTER_VALIDATE_BOOLEAN),
            ];
        }

        return [$plans, null, null];
    }

    /**
     * Appends a service line performed today but already paid for via a
     * combo package - priced at 0 through the same discount mechanism used
     * for manual price overrides.
     */
    private function addRedeemedServiceLine(
        Appointment $appointment,
        Service $service,
        string $comboName,
        ?Carbon &$cursor,
        ?int $staffId = null,
        ?int $comboId = null,
        ?int $clientPackageId = null,
        int $sortOrder = 0,
        bool $isParallel = false,
        bool $isComboExtra = false
    ): AppointmentService {
        $line = AppointmentService::create([
            'appointment_id' => $appointment->id,
            'service_id' => $service->id,
            'combo_id' => $comboId,
            'combo_name' => $comboName,
            'is_combo_extra' => $isComboExtra,
            'client_package_id' => $clientPackageId,
            'staff_id' => $staffId ?? $appointment->staff_id,
            'sort_order' => $sortOrder,
            'is_parallel' => $isParallel,
            'name' => $service->name,
            'price' => $service->price,
            'original_price' => $service->price,
            'duration' => $service->duration,
            'start_time' => $cursor ? $cursor->copy() : null,
            'status' => 'scheduled',
            'is_pending' => false,
            'discount_type' => 'percent',
            'discount_value' => 100,
            'discount_reason' => "Redeemed from {$comboName} package",
        ]);

        if ($cursor) {
            $cursor = $cursor->copy()->addMinutes($service->duration);
        }

        return $line;
    }

    private function createPackagePurchases(
        Appointment $appointment,
        Customer $customer,
        array $packagePlans,
        ?Carbon &$cursor,
        array $scheduleByPlanAndSvc = []
    ): array {
        $purchased = [];

        foreach ($packagePlans as $planIdx => $plan) {
            $combo = $plan['combo'];
            $validityDays = (int) ($combo->validity_days ?: 7);
            if ($validityDays <= 0) {
                $validityDays = 7;
            }

            $extraIds = array_map('intval', $plan['extra_service_ids'] ?? []);
            $agreedPrice = array_key_exists('agreed_price', $plan) ? (float) $plan['agreed_price'] : (float) $combo->price;
            $originalPrice = array_key_exists('original_combo_price', $plan) ? (float) $plan['original_combo_price'] : (float) $combo->price;
            $isCustomCombo = (bool) ($plan['is_custom_combo'] ?? false);
            $overrideReason = $plan['combo_override_reason'] ?? null;

            $isUndecidedAtPurchase = empty($plan['immediate_ids']) && empty($plan['pending_ids']);
            $holdDuration = (int) ($combo->effective_duration ?: 60);
            $holdStart = ($isUndecidedAtPurchase && $cursor !== null) ? $cursor->copy() : null;

            $clientPackage = ClientPackage::create([
                'customer_id' => $customer->id,
                'combo_id' => $combo->id,
                'appointment_id' => $appointment->id,
                'hold_staff_id' => $isUndecidedAtPurchase ? ($appointment->staff_id ? (int) $appointment->staff_id : null) : null,
                'hold_start_time' => $holdStart,
                'hold_duration' => $isUndecidedAtPurchase ? $holdDuration : null,
                'combo_name' => $combo->name,
                'is_custom_combo' => $isCustomCombo,
                'price_paid' => $agreedPrice,
                'original_combo_price' => $originalPrice,
                'combo_override_reason' => $overrideReason,
                'quantity_included' => $plan['quantity_included'],
                'validity_days' => $validityDays,
                'purchased_at' => null,
                'expires_at' => null,
                'status' => 'active',
            ]);

            if ($isUndecidedAtPurchase && $cursor !== null) {
                $cursor = $cursor->copy()->addMinutes(max(1, $holdDuration));
            }

            foreach ($plan['immediate_ids'] as $seqIdx => $sid) {
                $service = $plan['pool']->get($sid);
                $sliceMeta = $scheduleByPlanAndSvc[$planIdx][$sid] ?? null;
                $assignedStaffId = $sliceMeta['staff_id'] ?? ($plan['service_staff'][$sid] ?? null);
                $sliceCursor = $sliceMeta ? $sliceMeta['start'] : $cursor;
                $isExtra = in_array((int) $sid, $extraIds, true);

                $appointmentService = $this->addRedeemedServiceLine(
                    $appointment,
                    $service,
                    $combo->name,
                    $sliceCursor,
                    $assignedStaffId,
                    $combo->id,
                    $clientPackage->id,
                    $sliceMeta ? (int) $sliceMeta['sort_order'] : $seqIdx,
                    $sliceMeta ? (bool) $sliceMeta['is_parallel'] : false,
                    $isExtra
                );

                if (!$sliceMeta) {
                    $cursor = $sliceCursor;
                }

                ClientPackageService::create([
                    'client_package_id' => $clientPackage->id,
                    'service_id' => $sid,
                    'service_name' => $service->name,
                    'status' => 'redeemed',
                    'redeemed_at' => now(),
                    'appointment_service_id' => $appointmentService->id,
                ]);
            }

            foreach ($plan['pending_ids'] ?? [] as $pIdx => $sid) {
                $service = $plan['pool']->get($sid);
                if (!$service) {
                    continue;
                }
                $isExtra = in_array((int) $sid, $extraIds, true);

                $pendingApptService = AppointmentService::create([
                    'appointment_id' => $appointment->id,
                    'service_id' => $service->id,
                    'combo_id' => $combo->id,
                    'combo_name' => $combo->name,
                    'is_combo_extra' => $isExtra,
                    'client_package_id' => $clientPackage->id,
                    'staff_id' => null,
                    'sort_order' => 100 + $pIdx,
                    'is_parallel' => false,
                    'name' => $service->name,
                    'price' => 0,
                    'original_price' => $service->price,
                    'duration' => $service->duration,
                    'start_time' => null,
                    'status' => 'pending',
                    'is_pending' => true,
                    'discount_type' => null,
                    'discount_value' => 0,
                    'discount_reason' => "Pending from {$combo->name} package",
                ]);

                ClientPackageService::create([
                    'client_package_id' => $clientPackage->id,
                    'service_id' => $sid,
                    'service_name' => $service->name,
                    'status' => 'pending',
                    'redeemed_at' => null,
                    'appointment_service_id' => $pendingApptService->id,
                ]);
            }

            $clientPackage->refreshStatus();
            $purchased[] = $clientPackage;
        }

        return $purchased;
    }

    /**
     * Synchronize the client's matching AdLeadEntry rows across the appointment's
     * attribution window (including cross-month 14-day spillover, reschedules,
     * and customer/phone reassignments).
     */
    private function syncAdLeadAttributionForAppointment(
        Appointment $appointment,
        ?Carbon $previousDate = null,
        ?int $previousCustomerId = null,
        ?string $previousPhone = null
    ): void {
        $appointment->refresh();
        $customer = $appointment->customer ?: ($appointment->customer_id ? Customer::find($appointment->customer_id) : null);
        $apptDate = Carbon::parse($appointment->appointment_datetime ?: $appointment->booking_date ?: now());

        $prevNorm = Customer::normalizePhone($previousPhone);
        $currNorm = Customer::normalizePhone($appointment->phone);
        $identityChanged = ($previousCustomerId && (int) $appointment->customer_id !== $previousCustomerId)
            || ($prevNorm !== '' && $prevNorm !== $currNorm);

        if ($identityChanged) {
            $previousCustomer = $previousCustomerId ? Customer::find($previousCustomerId) : null;
            if ($previousDate) {
                AdLeadEntry::syncFromCustomerActivity($previousCustomer, $previousDate, $previousPhone);
            }
            if (!$previousDate || $previousDate->toDateString() !== $apptDate->toDateString()) {
                AdLeadEntry::syncFromCustomerActivity($previousCustomer, $apptDate, $previousPhone);
            }
        }

        if ($previousDate && ($previousDate->year !== $apptDate->year || $previousDate->month !== $apptDate->month || $previousDate->toDateString() !== $apptDate->toDateString())) {
            AdLeadEntry::syncFromCustomerActivity($customer, $previousDate, $appointment->phone, $appointment->id);
        }

        AdLeadEntry::syncFromCustomerActivity($customer, $apptDate, $appointment->phone, $appointment->id);
    }
}
