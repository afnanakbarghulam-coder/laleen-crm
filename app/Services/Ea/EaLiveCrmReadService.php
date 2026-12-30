<?php

namespace App\Services\Ea;

use App\Models\AdLeadEntry;
use App\Models\Appointment;
use App\Models\Lead;
use App\Models\LegalTask;
use App\Models\Product;
use App\Models\Staff;
use App\Models\StaffBlock;
use App\Models\StaffLeave;
use App\Models\StockItem;
use App\Models\StockWeek;
use App\Services\OpsAuditService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Shared 100% Read-Only Live CRM Query Engine for Laleen EA.
 *
 * Used identically across:
 *  - Live Voice (`GeminiLiveVoiceService`)
 *  - Assistant Chat (`LaleenCommandCenterService`)
 *  - Team Oversight / Simulator (`EaManagementChatService` & `OpsAuditService`)
 *
 * Closes internal operational blind spots across Social Leads, date-scoped Ad Leads,
 * Bookings & Enhanced Calendar drill-down, Branch Stock (`/stock`), Shift Schedules
 * (`/staffs?tab=shifts`), and Legal & Compliance Tasks (`legal_tasks`) without ever
 * exposing confidential staff salaries, wages, allowances, or contract PINs.
 */
class EaLiveCrmReadService
{
    /**
     * 1. Social Leads (Social Media Management -> Social Leads / Organic Inbound Queries).
     *
     * Returns exact counts of organic social leads logged (today, this week, this month,
     * and by staff member such as Minal), converted to bookings, conversion rate %,
     * and uncontacted/pending social leads.
     *
     * @return array<string, mixed>
     */
    public function readSocialLeads(
        string $period = 'month',
        ?string $staffName = null,
        ?string $platform = null,
        ?Carbon $nowQatar = null
    ): array {
        $now = $this->resolveNow($nowQatar);
        $todayStart = $now->copy()->startOfDay();
        $weekStart = $now->copy()->startOfWeek(Carbon::MONDAY)->startOfDay();
        $monthStart = $now->copy()->startOfMonth()->startOfDay();

        $normPeriod = strtolower(trim($period));
        if (! in_array($normPeriod, ['today', 'week', 'month', 'all'], true)) {
            $normPeriod = 'month';
        }

        $platformFilter = $this->normalizeSocialPlatform($platform);
        $staffNeedle = strtolower(trim((string) ($staffName ?? '')));

        if (! Schema::hasTable('leads') || ! Schema::hasColumn('leads', 'source')) {
            return [
                'ok' => true,
                'as_of' => $now->format('D, j M Y · g:i A') . ' AST',
                'filters' => [
                    'period' => $normPeriod,
                    'staff_name' => $staffNeedle !== '' ? $staffName : null,
                    'platform' => $platformFilter,
                ],
                'summary' => $this->emptySocialBucket(),
                'periods' => [
                    'today' => $this->emptySocialBucket(),
                    'this_week' => $this->emptySocialBucket(),
                    'this_month' => $this->emptySocialBucket(),
                ],
                'by_platform' => $this->emptySocialPlatformMap(),
                'by_staff' => [],
                'recent_uncontacted' => [],
                'spoken_summary' => 'No social leads table data is available right now.',
            ];
        }

        $query = Lead::query()
            ->with(['loggedBy:id,name', 'agent:id,name', 'customer:id,name', 'appointment:id,status'])
            ->organicSocial()
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($platformFilter !== null) {
            $query->where('source', 'organic_' . $platformFilter);
        }

        if ($normPeriod !== 'all') {
            $earliest = $weekStart->lt($monthStart) ? $weekStart->copy()->subDay() : $monthStart->copy()->subDay();
            $query->where('created_at', '>=', $earliest);
        }

        /** @var Collection<int, Lead> $allRows */
        $allRows = $query->get();

        // Build per-staff breakdown across all matching social leads before optional staff filter
        $staffBuckets = [];
        $filteredRows = collect();

        foreach ($allRows as $lead) {
            $createdAst = $lead->created_at
                ? $lead->created_at->copy()->timezone(OpsAuditService::TIMEZONE)
                : $now->copy();

            $loggerName = trim((string) ($lead->loggedBy?->name ?: 'Unattributed'));
            $isBooked = $lead->isBookedConversion();
            $isPendingUncontacted = ! $isBooked && $lead->isPendingStatus();
            $inToday = $createdAst->gte($todayStart);
            $inWeek = $createdAst->gte($weekStart);
            $inMonth = $createdAst->gte($monthStart);

            if ($inToday || $inWeek || $inMonth || $normPeriod === 'all') {
                if (! isset($staffBuckets[$loggerName])) {
                    $staffBuckets[$loggerName] = [
                        'staff_name' => $loggerName,
                        'logged_today' => 0,
                        'logged_this_week' => 0,
                        'logged_this_month' => 0,
                        'converted_bookings_mtd' => 0,
                        'conversion_rate_pct' => 0.0,
                        'uncontacted_pending_count' => 0,
                    ];
                }
                if ($inToday) {
                    $staffBuckets[$loggerName]['logged_today']++;
                }
                if ($inWeek) {
                    $staffBuckets[$loggerName]['logged_this_week']++;
                }
                if ($inMonth || $normPeriod === 'all') {
                    $staffBuckets[$loggerName]['logged_this_month']++;
                    if ($isBooked) {
                        $staffBuckets[$loggerName]['converted_bookings_mtd']++;
                    }
                    if ($isPendingUncontacted) {
                        $staffBuckets[$loggerName]['uncontacted_pending_count']++;
                    }
                }
            }

            if ($staffNeedle !== '' && ! str_contains(strtolower($loggerName), $staffNeedle)) {
                continue;
            }

            $filteredRows->push($lead);
        }

        foreach ($staffBuckets as &$sb) {
            $denom = max(0, (int) $sb['logged_this_month']);
            $sb['conversion_rate_pct'] = $denom > 0
                ? round(((int) $sb['converted_bookings_mtd'] / $denom) * 100.0, 1)
                : 0.0;
        }
        unset($sb);

        usort($staffBuckets, static fn (array $a, array $b): int => ($b['logged_this_month'] <=> $a['logged_this_month']) ?: strcmp($a['staff_name'], $b['staff_name']));

        $todayRows = $filteredRows->filter(fn (Lead $l) => $l->created_at && $l->created_at->copy()->timezone(OpsAuditService::TIMEZONE)->gte($todayStart));
        $weekRows = $filteredRows->filter(fn (Lead $l) => $l->created_at && $l->created_at->copy()->timezone(OpsAuditService::TIMEZONE)->gte($weekStart));
        $monthRows = $filteredRows->filter(fn (Lead $l) => $l->created_at && $l->created_at->copy()->timezone(OpsAuditService::TIMEZONE)->gte($monthStart));

        $todaySummary = $this->summarizeSocialCollection($todayRows);
        $weekSummary = $this->summarizeSocialCollection($weekRows);
        $monthSummary = $this->summarizeSocialCollection($monthRows);

        $selectedRows = match ($normPeriod) {
            'today' => $todayRows,
            'week' => $weekRows,
            'all' => $filteredRows,
            default => $monthRows,
        };
        $selectedSummary = match ($normPeriod) {
            'today' => $todaySummary,
            'week' => $weekSummary,
            'all' => $this->summarizeSocialCollection($filteredRows),
            default => $monthSummary,
        };

        // Platform breakdown on selected period
        $byPlatform = $this->emptySocialPlatformMap();
        foreach ($selectedRows as $lead) {
            $plat = $lead->organicPlatformKey() ?: 'instagram';
            if (! isset($byPlatform[$plat])) {
                $byPlatform[$plat] = [
                    'logged' => 0,
                    'converted' => 0,
                    'conversion_rate_pct' => 0.0,
                    'uncontacted_pending' => 0,
                ];
            }
            $byPlatform[$plat]['logged']++;
            if ($lead->isBookedConversion()) {
                $byPlatform[$plat]['converted']++;
            } elseif ($lead->isPendingStatus()) {
                $byPlatform[$plat]['uncontacted_pending']++;
            }
        }
        foreach ($byPlatform as &$pStats) {
            $pStats['conversion_rate_pct'] = $pStats['logged'] > 0
                ? round(($pStats['converted'] / $pStats['logged']) * 100.0, 1)
                : 0.0;
        }
        unset($pStats);

        $recentUncontacted = $selectedRows
            ->filter(fn (Lead $l) => ! $l->isBookedConversion() && $l->isPendingStatus())
            ->take(8)
            ->map(static function (Lead $l): array {
                $services = is_array($l->service_interest)
                    ? implode(', ', array_filter($l->service_interest))
                    : trim((string) ($l->service_interest ?? ''));

                return [
                    'id' => (int) $l->id,
                    'client_name' => trim((string) ($l->customer?->name ?: 'Client')),
                    'platform' => $l->organicPlatformShortLabel() ?: 'Social',
                    'service_interest' => $services !== '' ? Str::limit($services, 60) : 'Salon inquiry',
                    'logged_by' => trim((string) ($l->loggedBy?->name ?: 'Unattributed')),
                    'assigned_agent' => trim((string) ($l->agent?->name ?: 'Unassigned')),
                    'logged_at' => $l->created_at
                        ? $l->created_at->copy()->timezone(OpsAuditService::TIMEZONE)->format('d M, g:i A') . ' AST'
                        : null,
                ];
            })
            ->values()
            ->all();

        $staffLabel = $staffNeedle !== '' ? " for {$staffName}" : '';
        $spoken = sprintf(
            'Social Leads%s (%s): %d logged, %d converted to bookings (%.1f%% conversion), and %d uncontacted pending. Today: %d logged; this week: %d; this month: %d.',
            $staffLabel,
            $normPeriod,
            $selectedSummary['logged_count'],
            $selectedSummary['converted_bookings_count'],
            $selectedSummary['conversion_rate_pct'],
            $selectedSummary['uncontacted_pending_count'],
            $todaySummary['logged_count'],
            $weekSummary['logged_count'],
            $monthSummary['logged_count']
        );

        return [
            'ok' => true,
            'as_of' => $now->format('D, j M Y · g:i A') . ' AST',
            'filters' => [
                'period' => $normPeriod,
                'staff_name' => $staffNeedle !== '' ? $staffName : null,
                'platform' => $platformFilter,
            ],
            'summary' => $selectedSummary,
            'periods' => [
                'today' => $todaySummary,
                'this_week' => $weekSummary,
                'this_month' => $monthSummary,
            ],
            'by_platform' => $byPlatform,
            'by_staff' => array_values($staffBuckets),
            'recent_uncontacted' => $recentUncontacted,
            'spoken_summary' => $spoken,
        ];
    }

    /**
     * 2. Date-Scoped Ad Leads / Attribution (`today`, `yesterday`, `7d`, `14d`, plus optional `30d`/`mtd`).
     *
     * Always returns the requested range AND side-by-side `today` + `rolling_14d` summaries so EA can
     * immediately answer exact single-day ad leads alongside the 14-day rolling attribution window.
     *
     * @return array<string, mixed>
     */
    public function readAdLeadsByRange(
        string $range = 'today',
        string $branch = 'all',
        ?Carbon $nowQatar = null
    ): array {
        $now = $this->resolveNow($nowQatar);
        $todayStr = $now->toDateString();
        $yesterdayStr = $now->copy()->subDay()->toDateString();

        $normRange = strtolower(trim($range));
        if (! in_array($normRange, ['today', 'yesterday', '7d', '14d', '30d', 'mtd'], true)) {
            $normRange = 'today';
        }

        $branchFilter = $this->normalizeBranchKey($branch);

        [$startStr, $endStr] = match ($normRange) {
            'yesterday' => [$yesterdayStr, $yesterdayStr],
            '7d' => [$now->copy()->subDays(6)->toDateString(), $todayStr],
            '14d' => [$now->copy()->subDays(13)->toDateString(), $todayStr],
            '30d' => [$now->copy()->subDays(29)->toDateString(), $todayStr],
            'mtd' => [$now->copy()->startOfMonth()->toDateString(), $todayStr],
            default => [$todayStr, $todayStr],
        };

        $todaySummary = $this->summarizeAdLeadsWindow($todayStr, $todayStr, $branchFilter);
        $rolling14d = $this->summarizeAdLeadsWindow($now->copy()->subDays(13)->toDateString(), $todayStr, $branchFilter);

        $selectedSummary = match ($normRange) {
            'today' => $todaySummary,
            '14d' => $rolling14d,
            default => $this->summarizeAdLeadsWindow($startStr, $endStr, $branchFilter),
        };

        $spoken = sprintf(
            'Ad Leads (%s): %d logged, %d booked (%.1f%% conversion), %d uncontacted pending, and %s QAR attributed revenue. Today overall: %d ad leads logged, %d booked, %s QAR.',
            $normRange,
            $selectedSummary['ad_leads_logged'],
            $selectedSummary['booked_ad_leads'],
            $selectedSummary['conversion_rate_pct'],
            $selectedSummary['uncontacted_pending_ad_leads'],
            number_format($selectedSummary['total_attributed_revenue_qar'], 0),
            $todaySummary['ad_leads_logged'],
            $todaySummary['booked_ad_leads'],
            number_format($todaySummary['total_attributed_revenue_qar'], 0)
        );

        return [
            'ok' => true,
            'as_of' => $now->format('D, j M Y · g:i A') . ' AST',
            'range' => $normRange,
            'branch_filter' => $branchFilter,
            'selected' => $selectedSummary,
            'today' => $todaySummary,
            'rolling_14d' => $rolling14d,
            'spoken_summary' => $spoken,
        ];
    }

    /**
     * 3. Bookings & Enhanced Calendar Drill-Down (Today / Tomorrow / Specific Date).
     *
     * Returns detailed bookings by branch (client name, service, stylist, time, status, payment status)
     * AND live stylist availability / open calendar slots so EA is never limited to aggregate totals.
     *
     * @return array<string, mixed>
     */
    public function readBookingsAndCalendar(
        ?string $date = 'today',
        string $branch = 'all',
        ?string $stylistName = null,
        ?Carbon $nowQatar = null
    ): array {
        $now = $this->resolveNow($nowQatar);
        $targetDate = $this->resolveTargetDate($date, $now);
        $dateStr = $targetDate->toDateString();
        $branchFilter = $this->normalizeBranchKey($branch);
        $stylistNeedle = strtolower(trim((string) ($stylistName ?? '')));

        $targetBranches = $branchFilter === 'all' ? ['old_airport', 'wakrah'] : [$branchFilter];

        $appts = Schema::hasTable('appointments')
            ? Appointment::query()
                ->with([
                    'staff:id,name,branch',
                    'customer:id,name',
                    'agent:id,name',
                    'sale:id,appointment_id,total_amount,tip_amount',
                    'appointmentServices:id,appointment_id,service_name,start_time,duration_minutes,staff_id',
                ])
                ->where(function ($q) use ($dateStr) {
                    $q->whereDate('booking_date', $dateStr)
                        ->orWhereDate('appointment_datetime', $dateStr);
                })
                ->orderByRaw('CASE WHEN start_time IS NULL THEN 1 ELSE 0 END ASC')
                ->orderBy('start_time')
                ->orderBy('appointment_datetime')
                ->orderBy('id')
                ->get()
            : collect();

        // Bookable branch salon stylists & approved leaves/blocks for open-slot computation
        $bookableStaff = Schema::hasTable('staff')
            ? Staff::query()
                ->branchSalonStaff()
                ->where('bookable', true)
                ->where(function ($q) use ($dateStr) {
                    $q->whereNull('start_date')->orWhereDate('start_date', '<=', $dateStr);
                })
                ->where(function ($q) use ($dateStr) {
                    $q->whereNull('end_date')->orWhereDate('end_date', '>=', $dateStr);
                })
                ->with(['user:id,role,additional_roles', 'shiftPatterns.blocks', 'timeOffs'])
                ->orderBy('name')
                ->get()
                ->filter(fn (Staff $s) => $s->isBranchSalonStaff())
                ->values()
            : collect();

        $approvedLeavesByStaff = (Schema::hasTable('staff_leaves') && $bookableStaff->isNotEmpty())
            ? StaffLeave::query()
                ->whereIn('staff_id', $bookableStaff->pluck('id')->all())
                ->approved()
                ->coveringDate($targetDate)
                ->get()
                ->groupBy('staff_id')
            : collect();

        $blocksByStaff = (Schema::hasTable('staff_blocks') && $bookableStaff->isNotEmpty())
            ? StaffBlock::query()
                ->whereIn('staff_id', $bookableStaff->pluck('id')->all())
                ->whereDate('date', $dateStr)
                ->get()
                ->groupBy('staff_id')
            : collect();

        $branchesOut = [];
        $totals = [
            'bookings_count' => 0,
            'paid_count' => 0,
            'unpaid_count' => 0,
            'cancelled_or_no_show_count' => 0,
            'unscheduled_count' => 0,
            'booked_revenue_qar' => 0.0,
            'paid_revenue_qar' => 0.0,
            'stylists_on_shift_count' => 0,
        ];

        foreach ($targetBranches as $bKey) {
            $branchLabel = $bKey === 'wakrah' ? 'Al Wakrah' : 'Old Airport';
            $branchAppts = $appts->filter(function (Appointment $ap) use ($bKey): bool {
                $apBranch = str_contains(strtolower((string) ($ap->branch ?? '')), 'wakrah') ? 'wakrah' : 'old_airport';

                return $apBranch === $bKey;
            })->values();

            $activeCount = 0;
            $paidCount = 0;
            $unpaidCount = 0;
            $cancelOrNoShow = 0;
            $unscheduledCount = 0;
            $bookedRev = 0.0;
            $paidRev = 0.0;
            $bookingRows = [];
            $busyIntervalsByStaffId = [];

            foreach ($branchAppts as $ap) {
                $status = strtolower(trim((string) ($ap->status ?: 'pending')));
                $isCancelled = in_array($status, ['cancelled', 'no_show'], true);
                $stylistDisplay = trim((string) ($ap->staff?->name ?: 'Unassigned'));

                if ($stylistNeedle !== '' && ! str_contains(strtolower($stylistDisplay), $stylistNeedle)) {
                    continue;
                }

                $price = round(max(0.0, (float) ($ap->price ?? 0)), 2);
                $isPaid = ! $isCancelled && ($ap->paid_at !== null || $ap->sale !== null || in_array($status, ['paid', 'completed'], true));

                if ($isCancelled) {
                    $cancelOrNoShow++;
                } else {
                    $activeCount++;
                    $bookedRev = round($bookedRev + $price, 2);
                    if ($isPaid) {
                        $paidCount++;
                        $paidRev = round($paidRev + $price, 2);
                    } else {
                        $unpaidCount++;
                    }
                    if (empty($ap->start_time)) {
                        $unscheduledCount++;
                    }
                }

                $startTimeRaw = trim((string) ($ap->start_time ?? ''));
                if ($startTimeRaw === '' && $ap->appointment_datetime) {
                    $startTimeRaw = $ap->appointment_datetime->copy()->timezone(OpsAuditService::TIMEZONE)->format('H:i:s');
                }
                $timeDisplay = $startTimeRaw !== '' ? Staff::formatClockTime($startTimeRaw) : 'Unscheduled';

                $serviceDisplay = $this->resolveAppointmentServiceLabel($ap);

                if (! $isCancelled && $ap->staff_id && $startTimeRaw !== '') {
                    $startMin = $this->clockToMinutes($startTimeRaw);
                    $durationMin = $this->resolveAppointmentDurationMinutes($ap);
                    if ($startMin !== null) {
                        $busyIntervalsByStaffId[(int) $ap->staff_id][] = [$startMin, min(24 * 60, $startMin + $durationMin)];
                    }
                }

                if (count($bookingRows) < 35) {
                    $bookingRows[] = [
                        'id' => (int) $ap->id,
                        'time' => $timeDisplay,
                        'start_time' => $startTimeRaw !== '' ? substr($startTimeRaw, 0, 5) : null,
                        'client_name' => trim((string) ($ap->customer_name ?: ($ap->customer?->name ?: 'Client'))),
                        'service' => $serviceDisplay,
                        'stylist' => $stylistDisplay,
                        'status' => $status,
                        'payment_status' => $isCancelled ? 'n/a' : ($isPaid ? 'paid' : 'unpaid'),
                        'payment_method' => $ap->payment_method ?: null,
                        'price_qar' => $price,
                        'booking_agent' => $ap->booking_agent_display_name ?: ($ap->agent?->name ?: null),
                    ];
                }
            }

            // Stylist availability & open slot windows for this branch
            $stylistAvailability = [];
            $branchStylists = $bookableStaff->filter(function (Staff $s) use ($bKey, $stylistNeedle): bool {
                $sBranch = $s->branch_key;
                if ($sBranch !== $bKey && $sBranch !== 'both') {
                    return false;
                }
                if ($stylistNeedle !== '' && ! str_contains(strtolower((string) $s->name), $stylistNeedle)) {
                    return false;
                }

                return true;
            })->values();

            $onShiftCount = 0;
            foreach ($branchStylists as $stylist) {
                $resolved = $stylist->resolveShiftForDate($targetDate, $approvedLeavesByStaff->get($stylist->id, collect()));
                $busy = $busyIntervalsByStaffId[(int) $stylist->id] ?? [];

                // Add explicit calendar staff blocks
                foreach ($blocksByStaff->get($stylist->id, collect()) as $blk) {
                    $bStart = $this->clockToMinutes((string) $blk->start_time);
                    $bEnd = $this->clockToMinutes((string) $blk->end_time);
                    if ($bStart !== null && $bEnd !== null && $bEnd > $bStart) {
                        $busy[] = [$bStart, $bEnd];
                    }
                }

                $openSlots = [];
                $availableMinutes = 0;

                if ($resolved['type'] === 'shift' && ! empty($resolved['start_time']) && ! empty($resolved['end_time'])) {
                    $onShiftCount++;
                    $sMin = $this->clockToMinutes((string) $resolved['start_time']);
                    $eMin = $this->clockToMinutes((string) $resolved['end_time']);
                    if ($sMin !== null && $eMin !== null && $eMin > $sMin) {
                        $gaps = $this->computeOpenIntervals($sMin, $eMin, $busy, 30);
                        foreach ($gaps as [$gStart, $gEnd]) {
                            $availableMinutes += ($gEnd - $gStart);
                            $openSlots[] = $this->minutesToClockLabel($gStart) . ' – ' . $this->minutesToClockLabel($gEnd);
                        }
                    }
                }

                $stylistBookedCount = count($busyIntervalsByStaffId[(int) $stylist->id] ?? []);

                $stylistAvailability[] = [
                    'stylist_id' => (int) $stylist->id,
                    'stylist_name' => (string) $stylist->name,
                    'shift_status' => match ($resolved['type']) {
                        'shift' => 'on_shift',
                        'off' => 'off_duty',
                        'on_leave' => 'on_leave',
                        default => 'unscheduled',
                    },
                    'shift_display' => (string) $resolved['display'],
                    'booked_count' => $stylistBookedCount,
                    'open_slots' => $openSlots,
                    'available_minutes' => $availableMinutes,
                ];
            }

            $branchesOut[$bKey] = [
                'branch' => $bKey,
                'branch_label' => $branchLabel,
                'summary' => [
                    'bookings_count' => $activeCount,
                    'paid_count' => $paidCount,
                    'unpaid_count' => $unpaidCount,
                    'cancelled_or_no_show_count' => $cancelOrNoShow,
                    'unscheduled_count' => $unscheduledCount,
                    'booked_revenue_qar' => $bookedRev,
                    'paid_revenue_qar' => $paidRev,
                    'stylists_on_shift_count' => $onShiftCount,
                ],
                'bookings' => $bookingRows,
                'bookings_truncated' => ($activeCount + $cancelOrNoShow) > count($bookingRows),
                'stylist_availability' => $stylistAvailability,
            ];

            $totals['bookings_count'] += $activeCount;
            $totals['paid_count'] += $paidCount;
            $totals['unpaid_count'] += $unpaidCount;
            $totals['cancelled_or_no_show_count'] += $cancelOrNoShow;
            $totals['unscheduled_count'] += $unscheduledCount;
            $totals['booked_revenue_qar'] = round($totals['booked_revenue_qar'] + $bookedRev, 2);
            $totals['paid_revenue_qar'] = round($totals['paid_revenue_qar'] + $paidRev, 2);
            $totals['stylists_on_shift_count'] += $onShiftCount;
        }

        $spoken = sprintf(
            'Calendar drill-down for %s (%s): %d active bookings (%d paid, %d unpaid, %s QAR booked) with %d bookable stylists on shift.',
            $targetDate->format('D, j M Y'),
            $branchFilter === 'all' ? 'both branches' : ($branchFilter === 'wakrah' ? 'Al Wakrah' : 'Old Airport'),
            $totals['bookings_count'],
            $totals['paid_count'],
            $totals['unpaid_count'],
            number_format($totals['booked_revenue_qar'], 0),
            $totals['stylists_on_shift_count']
        );

        return [
            'ok' => true,
            'date' => $dateStr,
            'date_label' => $targetDate->format('D, j M Y'),
            'branch_filter' => $branchFilter,
            'stylist_filter' => $stylistNeedle !== '' ? $stylistName : null,
            'totals' => $totals,
            'branches' => $branchesOut,
            'spoken_summary' => $spoken,
        ];
    }

    /**
     * 4. Branch Stock (`/stock` — read-only low-stock & out-of-stock alerts by branch and category).
     *
     * Strictly read-only (NEVER creates missing StockWeek rows). Uses the active Sat–Fri week
     * (falling back to the latest recorded week sheet for each branch if the current week hasn't started yet).
     *
     * @return array<string, mixed>
     */
    public function readBranchStock(
        string $branch = 'all',
        ?string $category = null,
        ?Carbon $nowQatar = null
    ): array {
        $now = $this->resolveNow($nowQatar);
        $bounds = StockWeek::weekBoundsFor($now);

        $rawBranch = strtolower(trim($branch));
        $stockBranchFilter = match (true) {
            str_contains($rawBranch, 'wakrah') => 'al_wakrah',
            str_contains($rawBranch, 'airport') => 'old_airport',
            default => 'all',
        };
        $categoryNeedle = strtolower(trim((string) ($category ?? '')));

        $targetBranches = $stockBranchFilter === 'all'
            ? ['old_airport', 'al_wakrah']
            : [$stockBranchFilter];

        $hasStockTables = Schema::hasTable('stock_items')
            && Schema::hasTable('stock_weeks')
            && Schema::hasTable('stock_week_entries');

        $branchesOut = [];
        $totals = [
            'tracked_items' => 0,
            'out_of_stock_count' => 0,
            'low_stock_count' => 0,
            'healthy_count' => 0,
        ];

        $activeItems = $hasStockTables
            ? StockItem::query()
                ->where('is_active', true)
                ->orderBy('category')
                ->orderBy('name')
                ->get()
            : collect();

        foreach ($targetBranches as $bKey) {
            $branchLabel = StockWeek::branchLabel($bKey);
            $week = null;

            if ($hasStockTables) {
                $week = StockWeek::query()
                    ->where('branch', $bKey)
                    ->whereDate('week_start_date', $bounds['start_str'])
                    ->with('entries')
                    ->first();

                if (! $week) {
                    $week = StockWeek::query()
                        ->where('branch', $bKey)
                        ->orderByDesc('week_start_date')
                        ->with('entries')
                        ->first();
                }
            }

            $entriesByItemId = $week ? $week->entries->keyBy('stock_item_id') : collect();
            $outOfStock = [];
            $lowStock = [];
            $healthyCount = 0;
            $trackedCount = 0;
            $alertsByCategory = [];

            foreach ($activeItems as $item) {
                $catKey = (string) ($item->category ?: 'other');
                $catLabel = $item->categoryLabel();
                if ($categoryNeedle !== '') {
                    $matchesCategory = str_contains(strtolower($catKey), $categoryNeedle)
                        || str_contains(strtolower($catLabel), $categoryNeedle)
                        || str_contains(strtolower((string) $item->item_type), $categoryNeedle);
                    if (! $matchesCategory) {
                        continue;
                    }
                }

                $entry = $entriesByItemId->get($item->id);
                if (! $entry) {
                    continue;
                }

                $trackedCount++;
                $par = $item->parForBranch($bKey);
                $currentQty = $entry->currentEffectiveQty();
                $needToOrder = $entry->needToOrderQty($par);

                $row = [
                    'stock_item_id' => (int) $item->id,
                    'name' => (string) $item->name,
                    'item_type' => (string) $item->item_type,
                    'category' => $catKey,
                    'category_label' => $catLabel,
                    'unit' => (string) ($item->unit ?: 'Piece'),
                    'current_qty' => $currentQty,
                    'par_level' => $par,
                    'need_to_order_qty' => $needToOrder,
                ];

                if ($currentQty <= 0.0) {
                    $outOfStock[] = $row;
                    if (! isset($alertsByCategory[$catKey])) {
                        $alertsByCategory[$catKey] = [
                            'category' => $catKey,
                            'category_label' => $catLabel,
                            'out_of_stock' => 0,
                            'low_stock' => 0,
                        ];
                    }
                    $alertsByCategory[$catKey]['out_of_stock']++;
                } elseif ($par > 0.0 && $currentQty < $par) {
                    $lowStock[] = $row;
                    if (! isset($alertsByCategory[$catKey])) {
                        $alertsByCategory[$catKey] = [
                            'category' => $catKey,
                            'category_label' => $catLabel,
                            'out_of_stock' => 0,
                            'low_stock' => 0,
                        ];
                    }
                    $alertsByCategory[$catKey]['low_stock']++;
                } else {
                    $healthyCount++;
                }
            }

            $branchesOut[$bKey] = [
                'branch' => $bKey,
                'branch_label' => $branchLabel,
                'has_stock_sheet' => $week !== null,
                'week_range' => $week ? $week->rangeLabel() : $bounds['label'],
                'week_status' => $week ? $week->status : 'not_initialized',
                'total_tracked_items' => $trackedCount,
                'out_of_stock_count' => count($outOfStock),
                'low_stock_count' => count($lowStock),
                'healthy_count' => $healthyCount,
                'alerts_by_category' => array_values($alertsByCategory),
                'out_of_stock_items' => array_slice($outOfStock, 0, 20),
                'low_stock_items' => array_slice($lowStock, 0, 20),
            ];

            $totals['tracked_items'] += $trackedCount;
            $totals['out_of_stock_count'] += count($outOfStock);
            $totals['low_stock_count'] += count($lowStock);
            $totals['healthy_count'] += $healthyCount;
        }

        // Secondary retail Product catalog low/out check (if any retail products track stock_quantity directly)
        $retailCatalogSummary = null;
        if (Schema::hasTable('products') && ($categoryNeedle === '' || str_contains($categoryNeedle, 'retail'))) {
            $prods = Product::query()->get(['id', 'name', 'stock_quantity', 'low_stock_threshold']);
            if ($prods->isNotEmpty()) {
                $retailOut = $prods->filter(fn (Product $p) => (int) ($p->stock_quantity ?? 0) <= 0)->count();
                $retailLow = $prods->filter(fn (Product $p) => (int) ($p->stock_quantity ?? 0) > 0 && (int) $p->stock_quantity <= max(1, (int) ($p->low_stock_threshold ?? 3)))->count();
                $retailCatalogSummary = [
                    'total_products' => $prods->count(),
                    'out_of_stock_count' => $retailOut,
                    'low_stock_count' => $retailLow,
                ];
            }
        }

        $spoken = sprintf(
            'Branch stock (%s): %d out-of-stock and %d low-stock alerts across %d tracked items.',
            $stockBranchFilter === 'all' ? 'Old Airport & Al Wakrah' : StockWeek::branchLabel($stockBranchFilter),
            $totals['out_of_stock_count'],
            $totals['low_stock_count'],
            $totals['tracked_items']
        );

        return [
            'ok' => true,
            'as_of' => $now->format('D, j M Y · g:i A') . ' AST',
            'branch_filter' => $stockBranchFilter,
            'category_filter' => $categoryNeedle !== '' ? $category : null,
            'totals' => $totals,
            'branches' => $branchesOut,
            'retail_catalog_summary' => $retailCatalogSummary,
            'spoken_summary' => $spoken,
        ];
    }

    /**
     * 5. Shift Schedules (`/staffs?tab=shifts` — physical branch salon staff only, never remote staff).
     *
     * Returns who is scheduled on shift today/tomorrow, off-duty, on leave, or unscheduled by branch.
     *
     * @return array<string, mixed>
     */
    public function readShiftSchedules(
        ?string $date = 'today',
        string $branch = 'all',
        ?Carbon $nowQatar = null
    ): array {
        $now = $this->resolveNow($nowQatar);
        $targetDate = $this->resolveTargetDate($date, $now);
        $dateStr = $targetDate->toDateString();
        $branchFilter = $this->normalizeBranchKey($branch);
        $targetBranches = $branchFilter === 'all' ? ['old_airport', 'wakrah'] : [$branchFilter];

        $branchStaff = Schema::hasTable('staff')
            ? Staff::query()
                ->branchSalonStaff()
                ->where(function ($q) use ($dateStr) {
                    $q->whereNull('start_date')->orWhereDate('start_date', '<=', $dateStr);
                })
                ->where(function ($q) use ($dateStr) {
                    $q->whereNull('end_date')->orWhereDate('end_date', '>=', $dateStr);
                })
                ->with(['user:id,role,additional_roles', 'shiftPatterns.blocks', 'timeOffs'])
                ->orderBy('name')
                ->get()
                ->filter(fn (Staff $s) => $s->isBranchSalonStaff())
                ->values()
            : collect();

        $approvedLeavesByStaff = (Schema::hasTable('staff_leaves') && $branchStaff->isNotEmpty())
            ? StaffLeave::query()
                ->whereIn('staff_id', $branchStaff->pluck('id')->all())
                ->approved()
                ->coveringDate($targetDate)
                ->get()
                ->groupBy('staff_id')
            : collect();

        $branchesOut = [];
        $totals = [
            'total_branch_staff' => 0,
            'on_shift_count' => 0,
            'off_duty_count' => 0,
            'on_leave_count' => 0,
            'unscheduled_count' => 0,
        ];

        foreach ($targetBranches as $bKey) {
            $branchLabel = $bKey === 'wakrah' ? 'Al Wakrah' : 'Old Airport';
            $onShift = [];
            $offDuty = [];
            $onLeave = [];
            $unscheduled = [];

            foreach ($branchStaff as $member) {
                $mBranch = $member->branch_key;
                if ($mBranch !== $bKey && $mBranch !== 'both') {
                    continue;
                }

                $resolved = $member->resolveShiftForDate(
                    $targetDate,
                    $approvedLeavesByStaff->get($member->id, collect())
                );

                $baseInfo = [
                    'staff_id' => (int) $member->id,
                    'name' => (string) $member->name,
                    'bookable' => (bool) $member->bookable,
                    'shared_both_branches' => $mBranch === 'both',
                ];

                if ($resolved['type'] === 'shift') {
                    $onShift[] = $baseInfo + [
                        'shift_hours' => (string) $resolved['display'],
                        'start_time' => $resolved['start_time'] ? substr((string) $resolved['start_time'], 0, 5) : null,
                        'end_time' => $resolved['end_time'] ? substr((string) $resolved['end_time'], 0, 5) : null,
                    ];
                } elseif ($resolved['type'] === 'off') {
                    $offDuty[] = $baseInfo + [
                        'label' => (string) $resolved['label'],
                    ];
                } elseif ($resolved['type'] === 'on_leave') {
                    $onLeave[] = $baseInfo + [
                        'label' => (string) $resolved['label'],
                        'reason' => $resolved['reason'] ?: 'leave',
                    ];
                } else {
                    $unscheduled[] = $baseInfo + [
                        'label' => (string) $resolved['label'],
                    ];
                }
            }

            $branchTotal = count($onShift) + count($offDuty) + count($onLeave) + count($unscheduled);

            $branchesOut[$bKey] = [
                'branch' => $bKey,
                'branch_label' => $branchLabel,
                'total_branch_staff' => $branchTotal,
                'on_shift_count' => count($onShift),
                'off_duty_count' => count($offDuty),
                'on_leave_count' => count($onLeave),
                'unscheduled_count' => count($unscheduled),
                'on_shift' => $onShift,
                'off_duty' => $offDuty,
                'on_leave' => $onLeave,
                'unscheduled' => $unscheduled,
            ];

            $totals['total_branch_staff'] += $branchTotal;
            $totals['on_shift_count'] += count($onShift);
            $totals['off_duty_count'] += count($offDuty);
            $totals['on_leave_count'] += count($onLeave);
            $totals['unscheduled_count'] += count($unscheduled);
        }

        $spoken = sprintf(
            'Shift schedules for %s (%s): %d on shift, %d off-duty, %d on leave%s.',
            $targetDate->format('D, j M Y'),
            $branchFilter === 'all' ? 'both branches' : ($branchFilter === 'wakrah' ? 'Al Wakrah' : 'Old Airport'),
            $totals['on_shift_count'],
            $totals['off_duty_count'],
            $totals['on_leave_count'],
            $totals['unscheduled_count'] > 0 ? ", and {$totals['unscheduled_count']} unscheduled" : ''
        );

        return [
            'ok' => true,
            'date' => $dateStr,
            'date_label' => $targetDate->format('D, j M Y'),
            'branch_filter' => $branchFilter,
            'totals' => $totals,
            'branches' => $branchesOut,
            'spoken_summary' => $spoken,
        ];
    }

    /**
     * 6. Legal & Compliance Tasks (`legal_tasks`, assigned to Shaukat).
     *
     * Returns open legal tasks, upcoming deadlines, overdue items, and undated tasks.
     *
     * @return array<string, mixed>
     */
    public function readLegalTasks(
        string $status = 'open',
        ?Carbon $nowQatar = null
    ): array {
        $now = $this->resolveNow($nowQatar);
        $todayStart = $now->copy()->startOfDay();
        $todayStr = $todayStart->toDateString();
        $weekEndStr = $todayStart->copy()->addDays(7)->toDateString();
        $monthStartStr = $now->copy()->startOfMonth()->toDateString();
        $monthEndStr = $now->copy()->endOfMonth()->toDateString();

        $normStatus = strtolower(trim($status));
        if (! in_array($normStatus, ['open', 'overdue', 'upcoming', 'undated', 'completed', 'all'], true)) {
            $normStatus = 'open';
        }

        if (! Schema::hasTable('legal_tasks')) {
            return [
                'ok' => true,
                'as_of' => $now->format('D, j M Y · g:i A') . ' AST',
                'status_filter' => $normStatus,
                'kpi_status' => 'neutral',
                'counts' => [
                    'open' => 0,
                    'overdue' => 0,
                    'upcoming' => 0,
                    'due_this_week' => 0,
                    'due_this_month' => 0,
                    'undated' => 0,
                    'completed_mtd' => 0,
                ],
                'overdue_tasks' => [],
                'upcoming_tasks' => [],
                'undated_tasks' => [],
                'tasks' => [],
                'spoken_summary' => 'No legal tasks table data is available right now.',
            ];
        }

        $allTasks = LegalTask::query()
            ->orderByRaw('CASE WHEN deadline IS NULL THEN 1 ELSE 0 END ASC')
            ->orderBy('deadline')
            ->orderBy('serial_number')
            ->get();

        $overdueTasks = [];
        $upcomingTasks = [];
        $undatedTasks = [];
        $completedMtdTasks = [];
        $dueThisWeekCount = 0;
        $dueThisMonthCount = 0;

        foreach ($allTasks as $task) {
            $deadlineStr = $task->deadline ? Carbon::parse($task->deadline, OpsAuditService::TIMEZONE)->toDateString() : null;
            $isCompleted = $task->status === LegalTask::STATUS_COMPLETED;

            if ($deadlineStr !== null && $deadlineStr >= $monthStartStr && $deadlineStr <= $monthEndStr) {
                $dueThisMonthCount++;
            }

            $formatted = [
                'id' => (int) $task->id,
                'serial_number' => $task->serial_number ? (int) $task->serial_number : null,
                'title' => $task->displayWorkTitle(),
                'status' => (string) $task->status,
                'status_label' => $task->statusLabel(),
                'deadline' => $deadlineStr,
                'deadline_label' => $deadlineStr ? Carbon::parse($deadlineStr, OpsAuditService::TIMEZONE)->format('d M Y') : null,
                'person_responsible' => trim((string) ($task->person_responsible ?: 'Shaukat Ansari')),
                'why_pending' => $task->why_pending ? Str::limit(trim((string) $task->why_pending), 140) : null,
                'remarks' => $task->remarks ? Str::limit(trim((string) $task->remarks), 140) : null,
            ];

            if ($isCompleted) {
                if ($task->completed_at && $task->completed_at->copy()->timezone(OpsAuditService::TIMEZONE)->toDateString() >= $monthStartStr) {
                    $completedMtdTasks[] = $formatted + [
                        'completed_at' => $task->completed_at->copy()->timezone(OpsAuditService::TIMEZONE)->format('d M Y'),
                    ];
                }
                continue;
            }

            if ($deadlineStr === null) {
                $undatedTasks[] = $formatted + ['bucket' => 'undated'];
            } elseif ($deadlineStr < $todayStr) {
                $daysOverdue = max(1, (int) Carbon::parse($deadlineStr, OpsAuditService::TIMEZONE)->diffInDays($todayStart));
                $overdueTasks[] = $formatted + [
                    'bucket' => 'overdue',
                    'days_overdue' => $daysOverdue,
                ];
            } else {
                $daysUntil = max(0, (int) $todayStart->diffInDays(Carbon::parse($deadlineStr, OpsAuditService::TIMEZONE)));
                if ($deadlineStr <= $weekEndStr) {
                    $dueThisWeekCount++;
                }
                $upcomingTasks[] = $formatted + [
                    'bucket' => 'upcoming',
                    'days_until_due' => $daysUntil,
                ];
            }
        }

        $openCount = count($overdueTasks) + count($upcomingTasks) + count($undatedTasks);
        $overdueCount = count($overdueTasks);
        $undatedCount = count($undatedTasks);

        $kpiStatus = ($dueThisMonthCount === 0 && $undatedCount > 0)
            ? 'unscheduled_backlog'
            : ($overdueCount > 0 ? 'overdue_alert' : ($openCount > 0 ? 'active' : 'on_track'));

        $filteredTasks = match ($normStatus) {
            'overdue' => $overdueTasks,
            'upcoming' => $upcomingTasks,
            'undated' => $undatedTasks,
            'completed' => $completedMtdTasks,
            'all' => array_merge($overdueTasks, $upcomingTasks, $undatedTasks, $completedMtdTasks),
            default => array_merge($overdueTasks, $upcomingTasks, $undatedTasks),
        };

        $spoken = sprintf(
            'Legal & Compliance (Shaukat): %d open tasks (%d overdue, %d upcoming with %d due within 7 days, %d missing a deadline).',
            $openCount,
            $overdueCount,
            count($upcomingTasks),
            $dueThisWeekCount,
            $undatedCount
        );

        return [
            'ok' => true,
            'as_of' => $now->format('D, j M Y · g:i A') . ' AST',
            'status_filter' => $normStatus,
            'kpi_status' => $kpiStatus,
            'counts' => [
                'open' => $openCount,
                'overdue' => $overdueCount,
                'upcoming' => count($upcomingTasks),
                'due_this_week' => $dueThisWeekCount,
                'due_this_month' => $dueThisMonthCount,
                'undated' => $undatedCount,
                'completed_mtd' => count($completedMtdTasks),
            ],
            'overdue_tasks' => array_slice($overdueTasks, 0, 15),
            'upcoming_tasks' => array_slice($upcomingTasks, 0, 15),
            'undated_tasks' => array_slice($undatedTasks, 0, 15),
            'tasks' => array_slice($filteredTasks, 0, 25),
            'spoken_summary' => $spoken,
        ];
    }

    /**
     * Compact digest across all 6 modules suitable for embedding inside Live Voice / Command Center snapshots
     * without bloating prompt tokens.
     *
     * @return array<string, mixed>
     */
    public function buildCompactOperationalDigest(?Carbon $nowQatar = null): array
    {
        $now = $this->resolveNow($nowQatar);
        $social = $this->readSocialLeads('month', null, null, $now);
        $ads = $this->readAdLeadsByRange('today', 'all', $now);
        $stock = $this->readBranchStock('all', null, $now);
        $shifts = $this->readShiftSchedules('today', 'all', $now);
        $legal = $this->readLegalTasks('open', $now);

        return [
            'social_leads_mtd' => [
                'logged_today' => $social['periods']['today']['logged_count'] ?? 0,
                'logged_this_week' => $social['periods']['this_week']['logged_count'] ?? 0,
                'logged_this_month' => $social['periods']['this_month']['logged_count'] ?? 0,
                'converted_bookings_mtd' => $social['periods']['this_month']['converted_bookings_count'] ?? 0,
                'conversion_rate_pct' => $social['periods']['this_month']['conversion_rate_pct'] ?? 0.0,
                'uncontacted_pending_count' => $social['periods']['this_month']['uncontacted_pending_count'] ?? 0,
            ],
            'ad_leads_today' => [
                'logged' => $ads['today']['ad_leads_logged'] ?? 0,
                'booked' => $ads['today']['booked_ad_leads'] ?? 0,
                'uncontacted_pending' => $ads['today']['uncontacted_pending_ad_leads'] ?? 0,
                'attributed_revenue_qar' => $ads['today']['total_attributed_revenue_qar'] ?? 0.0,
            ],
            'branch_stock_alerts' => [
                'out_of_stock_count' => $stock['totals']['out_of_stock_count'] ?? 0,
                'low_stock_count' => $stock['totals']['low_stock_count'] ?? 0,
                'old_airport_out' => $stock['branches']['old_airport']['out_of_stock_count'] ?? 0,
                'old_airport_low' => $stock['branches']['old_airport']['low_stock_count'] ?? 0,
                'al_wakrah_out' => $stock['branches']['al_wakrah']['out_of_stock_count'] ?? 0,
                'al_wakrah_low' => $stock['branches']['al_wakrah']['low_stock_count'] ?? 0,
            ],
            'shifts_today' => [
                'on_shift_count' => $shifts['totals']['on_shift_count'] ?? 0,
                'off_duty_count' => $shifts['totals']['off_duty_count'] ?? 0,
                'on_leave_count' => $shifts['totals']['on_leave_count'] ?? 0,
                'unscheduled_count' => $shifts['totals']['unscheduled_count'] ?? 0,
            ],
            'legal_tasks' => [
                'kpi_status' => $legal['kpi_status'] ?? 'neutral',
                'open_count' => $legal['counts']['open'] ?? 0,
                'overdue_count' => $legal['counts']['overdue'] ?? 0,
                'due_this_week_count' => $legal['counts']['due_this_week'] ?? 0,
                'undated_count' => $legal['counts']['undated'] ?? 0,
            ],
        ];
    }

    // =========================================================================
    // INTERNAL HELPERS
    // =========================================================================

    protected function resolveNow(?Carbon $nowQatar = null): Carbon
    {
        return $nowQatar
            ? $nowQatar->copy()->timezone(OpsAuditService::TIMEZONE)
            : Carbon::now(OpsAuditService::TIMEZONE);
    }

    protected function resolveTargetDate(?string $date, Carbon $now): Carbon
    {
        $raw = strtolower(trim((string) ($date ?? 'today')));
        if ($raw === '' || $raw === 'today') {
            return $now->copy()->startOfDay();
        }
        if ($raw === 'tomorrow') {
            return $now->copy()->addDay()->startOfDay();
        }
        if ($raw === 'yesterday') {
            return $now->copy()->subDay()->startOfDay();
        }

        try {
            return Carbon::parse($raw, OpsAuditService::TIMEZONE)->startOfDay();
        } catch (Throwable) {
            return $now->copy()->startOfDay();
        }
    }

    protected function normalizeBranchKey(?string $branch): string
    {
        $raw = strtolower(trim((string) ($branch ?? 'all')));
        if (str_contains($raw, 'wakrah')) {
            return 'wakrah';
        }
        if (str_contains($raw, 'airport')) {
            return 'old_airport';
        }

        return 'all';
    }

    protected function normalizeSocialPlatform(?string $platform): ?string
    {
        $raw = strtolower(trim((string) ($platform ?? '')));
        if ($raw === '' || $raw === 'all') {
            return null;
        }
        if (str_contains($raw, 'insta') || $raw === 'ig') {
            return 'instagram';
        }
        if (str_contains($raw, 'tik') || $raw === 'tt') {
            return 'tiktok';
        }
        if (str_contains($raw, 'face') || $raw === 'fb') {
            return 'facebook';
        }

        return null;
    }

    /**
     * @return array{logged_count: int, qualified_count: int, converted_bookings_count: int, conversion_rate_pct: float, uncontacted_pending_count: int, contacted_not_booked_count: int}
     */
    protected function emptySocialBucket(): array
    {
        return [
            'logged_count' => 0,
            'qualified_count' => 0,
            'converted_bookings_count' => 0,
            'conversion_rate_pct' => 0.0,
            'uncontacted_pending_count' => 0,
            'contacted_not_booked_count' => 0,
        ];
    }

    /**
     * @return array<string, array{logged: int, converted: int, conversion_rate_pct: float, uncontacted_pending: int}>
     */
    protected function emptySocialPlatformMap(): array
    {
        return [
            'instagram' => ['logged' => 0, 'converted' => 0, 'conversion_rate_pct' => 0.0, 'uncontacted_pending' => 0],
            'tiktok' => ['logged' => 0, 'converted' => 0, 'conversion_rate_pct' => 0.0, 'uncontacted_pending' => 0],
            'facebook' => ['logged' => 0, 'converted' => 0, 'conversion_rate_pct' => 0.0, 'uncontacted_pending' => 0],
        ];
    }

    /**
     * @param  Collection<int, Lead>  $rows
     * @return array{logged_count: int, qualified_count: int, converted_bookings_count: int, conversion_rate_pct: float, uncontacted_pending_count: int, contacted_not_booked_count: int}
     */
    protected function summarizeSocialCollection(Collection $rows): array
    {
        $logged = $rows->count();
        $qualified = 0;
        $converted = 0;
        $uncontactedPending = 0;
        $contactedNotBooked = 0;

        foreach ($rows as $lead) {
            if ($lead->inbound_qualification_status === Lead::INBOUND_QUAL_QUALIFIED) {
                $qualified++;
            }
            if ($lead->isBookedConversion()) {
                $converted++;
            } elseif ($lead->isPendingStatus()) {
                $uncontactedPending++;
            } elseif ($lead->needful_done === 'yes') {
                $contactedNotBooked++;
            }
        }

        return [
            'logged_count' => $logged,
            'qualified_count' => $qualified,
            'converted_bookings_count' => $converted,
            'conversion_rate_pct' => $logged > 0 ? round(($converted / $logged) * 100.0, 1) : 0.0,
            'uncontacted_pending_count' => $uncontactedPending,
            'contacted_not_booked_count' => $contactedNotBooked,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function summarizeAdLeadsWindow(string $startDateStr, string $endDateStr, string $branchFilter): array
    {
        if (! Schema::hasTable('ad_lead_entries')) {
            return [
                'window_start' => $startDateStr,
                'window_end' => $endDateStr,
                'ad_leads_logged' => 0,
                'booked_ad_leads' => 0,
                'unbooked_ad_leads' => 0,
                'uncontacted_pending_ad_leads' => 0,
                'conversion_rate_pct' => 0.0,
                'old_airport_revenue_qar' => 0.0,
                'wakrah_revenue_qar' => 0.0,
                'total_attributed_revenue_qar' => 0.0,
                'by_category' => [],
                'by_status' => [],
            ];
        }

        $entries = AdLeadEntry::query()
            ->with('lead:id,needful_done')
            ->whereDate('date', '>=', $startDateStr)
            ->whereDate('date', '<=', $endDateStr)
            ->get();

        $logged = 0;
        $booked = 0;
        $uncontactedPending = 0;
        $oaRev = 0.0;
        $wkRev = 0.0;
        $byCategory = [];
        $byStatus = [];

        foreach ($entries as $entry) {
            $isBooked = $entry->isBooked() || strtolower((string) ($entry->status ?? '')) === 'booked';
            $entryBranch = $entry->branch ? $this->normalizeBranchKey((string) $entry->branch) : null;

            if ($branchFilter !== 'all' && $entryBranch !== null && $entryBranch !== $branchFilter) {
                continue;
            }

            $logged++;
            $effStatus = $isBooked ? 'booked' : ($entry->effectiveStatusKey() ?: 'pending');
            $byStatus[$effStatus] = ($byStatus[$effStatus] ?? 0) + 1;

            if ($isBooked) {
                $booked++;
            } elseif (! in_array($effStatus, ['booked', 'lost', 'contacted'], true)) {
                $uncontactedPending++;
            }

            $entryOa = 0.0;
            $entryWk = 0.0;
            if ($entry->isBooked()) {
                $entryOa = $entry->branchRevenue('old_airport');
                $entryWk = $entry->branchRevenue('wakrah');
            } elseif ($isBooked && (float) ($entry->ticket_amount ?? 0) > 0) {
                $entryOa = $entryBranch === 'wakrah' ? 0.0 : round((float) $entry->ticket_amount, 2);
                $entryWk = $entryBranch === 'wakrah' ? round((float) $entry->ticket_amount, 2) : 0.0;
            }

            if ($branchFilter === 'old_airport') {
                $entryWk = 0.0;
            } elseif ($branchFilter === 'wakrah') {
                $entryOa = 0.0;
            }

            $oaRev += $entryOa;
            $wkRev += $entryWk;

            $cat = trim((string) ($entry->category ?: 'Other'));
            if (! isset($byCategory[$cat])) {
                $byCategory[$cat] = ['category' => $cat, 'logged' => 0, 'booked' => 0, 'revenue_qar' => 0.0];
            }
            $byCategory[$cat]['logged']++;
            if ($isBooked) {
                $byCategory[$cat]['booked']++;
            }
            $byCategory[$cat]['revenue_qar'] = round($byCategory[$cat]['revenue_qar'] + $entryOa + $entryWk, 2);
        }

        usort($byCategory, static fn (array $a, array $b): int => ($b['logged'] <=> $a['logged']) ?: strcmp($a['category'], $b['category']));

        $oaRev = round($oaRev, 2);
        $wkRev = round($wkRev, 2);

        return [
            'window_start' => $startDateStr,
            'window_end' => $endDateStr,
            'ad_leads_logged' => $logged,
            'booked_ad_leads' => $booked,
            'unbooked_ad_leads' => max(0, $logged - $booked),
            'uncontacted_pending_ad_leads' => $uncontactedPending,
            'conversion_rate_pct' => $logged > 0 ? round(($booked / $logged) * 100.0, 1) : 0.0,
            'old_airport_revenue_qar' => $oaRev,
            'wakrah_revenue_qar' => $wkRev,
            'total_attributed_revenue_qar' => round($oaRev + $wkRev, 2),
            'by_category' => array_slice(array_values($byCategory), 0, 8),
            'by_status' => $byStatus,
        ];
    }

    protected function resolveAppointmentServiceLabel(Appointment $ap): string
    {
        if ($ap->relationLoaded('appointmentServices') && $ap->appointmentServices->isNotEmpty()) {
            $names = $ap->appointmentServices->pluck('service_name')->filter()->values()->all();
            if (! empty($names)) {
                return Str::limit(implode(' + ', $names), 90);
            }
        }

        if (! empty($ap->combo_name)) {
            return Str::limit((string) $ap->combo_name, 90);
        }

        if (! empty($ap->service_name)) {
            return Str::limit((string) $ap->service_name, 90);
        }

        return $ap->decide_in_salon ? 'Decide in Salon' : 'Salon Service';
    }

    protected function resolveAppointmentDurationMinutes(Appointment $ap): int
    {
        if ($ap->relationLoaded('appointmentServices') && $ap->appointmentServices->isNotEmpty()) {
            $sum = (int) $ap->appointmentServices->sum('duration_minutes');
            if ($sum > 0) {
                return min(480, max(15, $sum));
            }
        }

        if ((int) ($ap->hold_duration ?? 0) > 0) {
            return min(480, max(15, (int) $ap->hold_duration));
        }

        return 60;
    }

    protected function clockToMinutes(?string $time): ?int
    {
        $clean = trim((string) ($time ?? ''));
        if ($clean === '' || ! preg_match('/^(\d{1,2}):(\d{2})/', $clean, $m)) {
            return null;
        }

        $h = (int) $m[1];
        $min = (int) $m[2];
        if ($h < 0 || $h > 24 || $min < 0 || $min > 59) {
            return null;
        }

        return ($h * 60) + $min;
    }

    /**
     * Subtract busy `[startMin, endMin]` intervals from `[shiftStart, shiftEnd]` and return free windows >= `$minGapMinutes`.
     *
     * @param  list<array{0: int, 1: int}>  $busy
     * @return list<array{0: int, 1: int}>
     */
    protected function computeOpenIntervals(int $shiftStart, int $shiftEnd, array $busy, int $minGapMinutes = 30): array
    {
        if ($shiftEnd <= $shiftStart) {
            return [];
        }

        $clamped = [];
        foreach ($busy as [$bs, $be]) {
            $s = max($shiftStart, (int) $bs);
            $e = min($shiftEnd, (int) $be);
            if ($e > $s) {
                $clamped[] = [$s, $e];
            }
        }

        if (empty($clamped)) {
            return ($shiftEnd - $shiftStart) >= $minGapMinutes ? [[$shiftStart, $shiftEnd]] : [];
        }

        usort($clamped, static fn (array $a, array $b): int => ($a[0] <=> $b[0]) ?: ($a[1] <=> $b[1]));

        $merged = [];
        foreach ($clamped as [$s, $e]) {
            $lastIdx = count($merged) - 1;
            if ($lastIdx >= 0 && $s <= $merged[$lastIdx][1]) {
                $merged[$lastIdx][1] = max($merged[$lastIdx][1], $e);
            } else {
                $merged[] = [$s, $e];
            }
        }

        $gaps = [];
        $cursor = $shiftStart;
        foreach ($merged as [$bs, $be]) {
            if (($bs - $cursor) >= $minGapMinutes) {
                $gaps[] = [$cursor, $bs];
            }
            $cursor = max($cursor, $be);
        }
        if (($shiftEnd - $cursor) >= $minGapMinutes) {
            $gaps[] = [$cursor, $shiftEnd];
        }

        return $gaps;
    }

    protected function minutesToClockLabel(int $minutes): string
    {
        $h = intdiv(max(0, $minutes), 60) % 24;
        $m = max(0, $minutes) % 60;

        return Staff::formatClockTime(sprintf('%02d:%02d:00', $h, $m));
    }
}
