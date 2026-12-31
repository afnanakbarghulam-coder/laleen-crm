<?php

namespace App\Services\Ea;

use App\Models\AdCampaignMetric;
use App\Models\AdLeadEntry;
use App\Models\AgentShiftLog;
use App\Models\Appointment;
use App\Models\BranchEvaluation;
use App\Models\ClientFreebieCredit;
use App\Models\Combo;
use App\Models\DailyBranchClose;
use App\Models\EcommerceAbandonedCheckout;
use App\Models\EcommerceProduct;
use App\Models\Expense;
use App\Models\KpiChatEvaluation;
use App\Models\KpiStaffEvaluation;
use App\Models\Lead;
use App\Models\LegalDocument;
use App\Models\LegalTask;
use App\Models\MonthlyOffer;
use App\Models\MonthlyReelItem;
use App\Models\MonthlyStoryDay;
use App\Models\MonthlyStorySlot;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\ServiceFreebiePackage;
use App\Models\SocialMediaDmSpotCheck;
use App\Models\Staff;
use App\Models\StaffAttendance;
use App\Models\StaffBlock;
use App\Models\StaffComplaint;
use App\Models\StaffDocument;
use App\Models\StaffLeave;
use App\Models\StaffNotice;
use App\Models\StockItem;
use App\Models\StockWeek;
use App\Models\StockWeekEntry;
use App\Models\User;
use App\Services\LaleenCommandCenterService;
use App\Services\OpsAuditService;
use App\Support\ContentCalendarBrand;
use App\Support\StaffSalesAnalytics;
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

        $campaignMetrics = $this->readAdCampaignMetrics('all', $branchFilter, 'all', $now);

        return [
            'ok' => true,
            'as_of' => $now->format('D, j M Y · g:i A') . ' AST',
            'range' => $normRange,
            'branch_filter' => $branchFilter,
            'selected' => $selectedSummary,
            'today' => $todaySummary,
            'rolling_14d' => $rolling14d,
            'imported_campaign_metrics' => $campaignMetrics['totals'] ?? [],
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
            'retail_shrinkage_count' => 0,
            'negative_usage_count' => 0,
            'pending_approval_sheets_count' => 0,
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
            $pendingApprovalSheets = [];

            if ($hasStockTables) {
                $week = StockWeek::query()
                    ->where('branch', $bKey)
                    ->whereDate('week_start_date', $bounds['start_str'])
                    ->with('entries.item')
                    ->first();

                if (! $week) {
                    $week = StockWeek::query()
                        ->where('branch', $bKey)
                        ->orderByDesc('week_start_date')
                        ->with('entries.item')
                        ->first();
                }

                $pendingWeeks = StockWeek::query()
                    ->where('branch', $bKey)
                    ->whereIn('status', [StockWeek::STATUS_SUBMITTED, StockWeek::STATUS_REVISION_REQUESTED])
                    ->orderByDesc('week_start_date')
                    ->limit(5)
                    ->get();

                foreach ($pendingWeeks as $pw) {
                    $pendingApprovalSheets[] = [
                        'stock_week_id' => (int) $pw->id,
                        'branch' => $bKey,
                        'branch_label' => $branchLabel,
                        'week_range' => $pw->rangeLabel(),
                        'status' => (string) $pw->status,
                        'status_label' => $pw->statusBadge()['label'],
                        'submitted_at' => $pw->submitted_at
                            ? $pw->submitted_at->copy()->timezone(OpsAuditService::TIMEZONE)->format('d M, g:i A') . ' AST'
                            : null,
                        'admin_note' => $pw->admin_note ? Str::limit(trim((string) $pw->admin_note), 120) : null,
                    ];
                }
            }

            $entriesByItemId = $week ? $week->entries->keyBy('stock_item_id') : collect();
            $outOfStock = [];
            $lowStock = [];
            $retailShrinkageItems = [];
            $negativeUsageItems = [];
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

                /** @var StockWeekEntry|null $entry */
                $entry = $entriesByItemId->get($item->id);
                if (! $entry) {
                    continue;
                }

                // Ensure item relation is attached so hasRetailShrinkage() evaluates item_type reliably
                $entry->setRelation('item', $item);

                $trackedCount++;
                $par = $item->parForBranch($bKey);
                $currentQty = $entry->currentEffectiveQty();
                $needToOrder = $entry->needToOrderQty($par);

                if ($entry->hasRetailShrinkage()) {
                    $usedQty = round((float) ($entry->used_qty ?? 0), 2);
                    $soldQty = round((float) ($entry->retail_sold_qty ?? 0), 2);
                    $retailShrinkageItems[] = [
                        'stock_item_id' => (int) $item->id,
                        'name' => (string) $item->name,
                        'category_label' => $catLabel,
                        'used_qty' => $usedQty,
                        'retail_sold_qty' => $soldQty,
                        'unexplained_gap_qty' => round($usedQty - $soldQty, 2),
                        'unit' => (string) ($item->unit ?: 'Piece'),
                    ];
                }

                if ($entry->hasNegativeUsage()) {
                    $negativeUsageItems[] = [
                        'stock_item_id' => (int) $item->id,
                        'name' => (string) $item->name,
                        'category_label' => $catLabel,
                        'opening_qty' => round((float) ($entry->opening_qty ?? 0), 2),
                        'received_qty' => round((float) ($entry->received_qty ?? 0), 2),
                        'closing_qty' => $entry->closing_qty !== null ? round((float) $entry->closing_qty, 2) : null,
                        'used_qty' => round((float) ($entry->used_qty ?? 0), 2),
                        'unit' => (string) ($item->unit ?: 'Piece'),
                    ];
                }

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
                    'has_retail_shrinkage' => $entry->hasRetailShrinkage(),
                    'has_negative_usage' => $entry->hasNegativeUsage(),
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
                'retail_shrinkage_count' => count($retailShrinkageItems),
                'negative_usage_count' => count($negativeUsageItems),
                'pending_approval_sheets_count' => count($pendingApprovalSheets),
                'alerts_by_category' => array_values($alertsByCategory),
                'out_of_stock_items' => array_slice($outOfStock, 0, 20),
                'low_stock_items' => array_slice($lowStock, 0, 20),
                'retail_shrinkage_items' => array_slice($retailShrinkageItems, 0, 15),
                'negative_usage_items' => array_slice($negativeUsageItems, 0, 15),
                'pending_approval_sheets' => $pendingApprovalSheets,
            ];

            $totals['tracked_items'] += $trackedCount;
            $totals['out_of_stock_count'] += count($outOfStock);
            $totals['low_stock_count'] += count($lowStock);
            $totals['healthy_count'] += $healthyCount;
            $totals['retail_shrinkage_count'] += count($retailShrinkageItems);
            $totals['negative_usage_count'] += count($negativeUsageItems);
            $totals['pending_approval_sheets_count'] += count($pendingApprovalSheets);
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

        $auditParts = [];
        if ($totals['retail_shrinkage_count'] > 0) {
            $auditParts[] = "{$totals['retail_shrinkage_count']} retail shrinkage " . Str::plural('flag', $totals['retail_shrinkage_count']);
        }
        if ($totals['negative_usage_count'] > 0) {
            $auditParts[] = "{$totals['negative_usage_count']} negative usage " . Str::plural('flag', $totals['negative_usage_count']);
        }
        if ($totals['pending_approval_sheets_count'] > 0) {
            $auditParts[] = "{$totals['pending_approval_sheets_count']} stock " . Str::plural('sheet', $totals['pending_approval_sheets_count']) . ' pending approval';
        }

        $spoken = sprintf(
            'Branch stock (%s): %d out-of-stock and %d low-stock alerts across %d tracked items%s.',
            $stockBranchFilter === 'all' ? 'Old Airport & Al Wakrah' : StockWeek::branchLabel($stockBranchFilter),
            $totals['out_of_stock_count'],
            $totals['low_stock_count'],
            $totals['tracked_items'],
            ! empty($auditParts) ? ' — Audit alerts: ' . implode(', ', $auditParts) : ''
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

        $remoteAgentShifts = $this->readRemoteAgentShiftLogs($dateStr, $now);

        $spoken = sprintf(
            'Shift schedules for %s (%s): %d on shift, %d off-duty, %d on leave%s. Remote chat agent shifts: %d/%d logged (%d full, %d short, %d in progress).',
            $targetDate->format('D, j M Y'),
            $branchFilter === 'all' ? 'both branches' : ($branchFilter === 'wakrah' ? 'Al Wakrah' : 'Old Airport'),
            $totals['on_shift_count'],
            $totals['off_duty_count'],
            $totals['on_leave_count'],
            $totals['unscheduled_count'] > 0 ? ", and {$totals['unscheduled_count']} unscheduled" : '',
            $remoteAgentShifts['logged_count'],
            $remoteAgentShifts['expected_agents_count'],
            $remoteAgentShifts['full_shift_count'],
            $remoteAgentShifts['short_shift_count'],
            $remoteAgentShifts['in_progress_count']
        );

        return [
            'ok' => true,
            'date' => $dateStr,
            'date_label' => $targetDate->format('D, j M Y'),
            'branch_filter' => $branchFilter,
            'totals' => $totals,
            'branches' => $branchesOut,
            'remote_agent_shift_logs' => $remoteAgentShifts,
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
     * 7. TIER 1 — Finance, Expenses, Net Profit & Blind EOD Close (`daily_branch_closes`, `sales`, `sale_payments`, `expenses`).
     *
     * Exposes Blind EOD Close submission status and cash/card/transfer variances alongside today/MTD net sales,
     * payment split, expenses by category/branch (masking payroll lines under General Overhead), and net profit.
     *
     * @return array<string, mixed>
     */
    public function readFinanceAndEod(
        string $branch = 'all',
        ?string $date = 'today',
        ?Carbon $nowQatar = null
    ): array {
        $now = $this->resolveNow($nowQatar);
        $targetDate = $this->resolveTargetDate($date, $now);
        $targetDateStr = $targetDate->toDateString();
        $yesterdayStr = $now->copy()->subDay()->toDateString();
        $monthStart = $now->copy()->startOfMonth()->startOfDay();
        $monthEnd = $now->copy()->endOfMonth()->endOfDay();
        $sevenDaysAgoStr = $now->copy()->subDays(6)->toDateString();

        $branchFilter = $this->normalizeBranchKey($branch);
        $targetBranches = $branchFilter === 'all' ? ['old_airport', 'wakrah'] : [$branchFilter];

        // 1. Blind EOD Close (`daily_branch_closes`) per branch
        $eodByBranch = [];
        $eodShortageCount7d = 0;
        $eodOverageCount7d = 0;
        $eodMissingYesterday = [];

        foreach ($targetBranches as $bKey) {
            $eodBranch = $bKey === 'wakrah' ? 'al_wakrah' : 'old_airport';
            $branchLabel = $bKey === 'wakrah' ? 'Al Wakrah' : 'Old Airport';

            $latestClose = null;
            $targetClose = null;
            $yesterdayClose = null;
            $recentCloses = collect();

            if (Schema::hasTable('daily_branch_closes')) {
                $recentCloses = DailyBranchClose::query()
                    ->where('branch', $eodBranch)
                    ->whereDate('close_date', '>=', $sevenDaysAgoStr)
                    ->orderByDesc('close_date')
                    ->get();

                $latestClose = $recentCloses->first()
                    ?: DailyBranchClose::query()->where('branch', $eodBranch)->orderByDesc('close_date')->first();

                $targetClose = $recentCloses->first(fn (DailyBranchClose $c) => $c->close_date && $c->close_date->toDateString() === $targetDateStr)
                    ?: DailyBranchClose::query()->where('branch', $eodBranch)->whereDate('close_date', $targetDateStr)->first();

                $yesterdayClose = $recentCloses->first(fn (DailyBranchClose $c) => $c->close_date && $c->close_date->toDateString() === $yesterdayStr);
            }

            if (! $yesterdayClose) {
                $eodMissingYesterday[] = $branchLabel;
            }

            $shortages = $recentCloses->where('status', DailyBranchClose::STATUS_SHORTAGE)->count();
            $overages = $recentCloses->where('status', DailyBranchClose::STATUS_OVERAGE)->count();
            $eodShortageCount7d += $shortages;
            $eodOverageCount7d += $overages;

            $formatClose = static function (?DailyBranchClose $c): ?array {
                if (! $c) {
                    return null;
                }

                return [
                    'close_date' => $c->close_date ? $c->close_date->toDateString() : null,
                    'status' => (string) ($c->status ?: DailyBranchClose::STATUS_BALANCED),
                    'total_variance_qar' => round((float) ($c->total_variance_qar ?? 0), 2),
                    'cash_variance_qar' => round((float) ($c->cash_variance_qar ?? 0), 2),
                    'card_variance_qar' => round((float) ($c->card_variance_qar ?? 0), 2),
                    'transfer_variance_qar' => round((float) ($c->transfer_variance_qar ?? 0), 2),
                    'entered_total_qar' => round((float) $c->entered_cash_qar + (float) $c->entered_card_qar + (float) $c->entered_transfer_qar, 2),
                    'expected_total_qar' => round((float) $c->expected_cash_qar + (float) $c->expected_card_qar + (float) $c->expected_transfer_qar, 2),
                    'variance_note' => $c->variance_note ? Str::limit(trim((string) $c->variance_note), 140) : null,
                    'submitted_at' => $c->submitted_at ? $c->submitted_at->copy()->timezone(OpsAuditService::TIMEZONE)->format('d M, g:i A') . ' AST' : null,
                    'verified' => $c->verified_at !== null,
                ];
            };

            $eodByBranch[$bKey] = [
                'branch' => $bKey,
                'branch_label' => $branchLabel,
                'target_date_submitted' => $targetClose !== null,
                'target_date_close' => $formatClose($targetClose),
                'yesterday_submitted' => $yesterdayClose !== null,
                'yesterday_close' => $formatClose($yesterdayClose),
                'latest_close' => $formatClose($latestClose),
                'last_7d_submitted_count' => $recentCloses->count(),
                'last_7d_shortage_count' => $shortages,
                'last_7d_overage_count' => $overages,
                'last_7d_net_variance_qar' => round((float) $recentCloses->sum('total_variance_qar'), 2),
            ];
        }

        // 2. Sales, Payment Split, Expenses & Net Profit per branch
        $financeByBranch = [];
        $totals = [
            'today_net_sales_qar' => 0.0,
            'mtd_gross_sales_qar' => 0.0,
            'mtd_net_sales_qar' => 0.0,
            'mtd_tips_qar' => 0.0,
            'mtd_discounts_qar' => 0.0,
            'mtd_services_rev_qar' => 0.0,
            'mtd_products_rev_qar' => 0.0,
            'mtd_packages_rev_qar' => 0.0,
            'today_expenses_qar' => 0.0,
            'mtd_expenses_qar' => 0.0,
            'mtd_net_profit_qar' => 0.0,
            'payment_split_today' => ['cash' => 0.0, 'card' => 0.0, 'online_transfer' => 0.0],
            'payment_split_mtd' => ['cash' => 0.0, 'card' => 0.0, 'online_transfer' => 0.0],
        ];
        $expensesByCategory = [];

        $hasSales = Schema::hasTable('sales');
        $hasSalePayments = Schema::hasTable('sale_payments');
        $hasExpenses = Schema::hasTable('expenses');

        foreach ($targetBranches as $bKey) {
            $branchLabel = $bKey === 'wakrah' ? 'Al Wakrah' : 'Old Airport';
            $branchAliases = $bKey === 'wakrah' ? ['wakrah', 'al_wakrah', 'Al Wakrah'] : ['old_airport', 'Old Airport'];

            $todaySales = $hasSales
                ? Sale::query()
                    ->whereIn('branch', $branchAliases)
                    ->whereDate('created_at', $targetDateStr)
                    ->get(['id', 'total_amount', 'tip_amount'])
                : collect();

            $mtdSales = $hasSales
                ? Sale::query()
                    ->whereIn('branch', $branchAliases)
                    ->whereBetween('created_at', [$monthStart, $monthEnd])
                    ->get(['id', 'services_total', 'products_total', 'packages_total', 'discount_amount', 'tip_amount', 'total_amount'])
                : collect();

            $todayNet = round((float) $todaySales->sum(fn (Sale $s) => max(0.0, (float) $s->total_amount - (float) $s->tip_amount)), 2);
            $mtdGross = round((float) $mtdSales->sum('total_amount'), 2);
            $mtdTips = round((float) $mtdSales->sum('tip_amount'), 2);
            $mtdNet = round(max(0.0, $mtdGross - $mtdTips), 2);
            $mtdServ = round((float) $mtdSales->sum('services_total'), 2);
            $mtdProd = round((float) $mtdSales->sum('products_total'), 2);
            $mtdPkg = round((float) $mtdSales->sum('packages_total'), 2);
            $mtdDisc = round((float) $mtdSales->sum('discount_amount'), 2);

            $todaySplit = ['cash' => 0.0, 'card' => 0.0, 'online_transfer' => 0.0];
            $mtdSplit = ['cash' => 0.0, 'card' => 0.0, 'online_transfer' => 0.0];

            if ($hasSalePayments) {
                $todayIds = $todaySales->pluck('id');
                if ($todayIds->isNotEmpty()) {
                    foreach (['cash', 'card', 'online_transfer'] as $method) {
                        $todaySplit[$method] = round((float) SalePayment::whereIn('sale_id', $todayIds)->where('method', $method)->sum('amount'), 2);
                    }
                }
                $mtdIds = $mtdSales->pluck('id');
                if ($mtdIds->isNotEmpty()) {
                    foreach (['cash', 'card', 'online_transfer'] as $method) {
                        $mtdSplit[$method] = round((float) SalePayment::whereIn('sale_id', $mtdIds)->where('method', $method)->sum('amount'), 2);
                    }
                }
            }

            $todayExp = 0.0;
            $mtdExp = 0.0;
            if ($hasExpenses) {
                $todayExp = round((float) Expense::query()
                    ->whereIn('branch', $branchAliases)
                    ->whereDate('expense_date', $targetDateStr)
                    ->sum('amount'), 2);

                $mtdExpRows = Expense::query()
                    ->whereIn('branch', $branchAliases)
                    ->whereDate('expense_date', '>=', $monthStart->toDateString())
                    ->whereDate('expense_date', '<=', $monthEnd->toDateString())
                    ->get(['category', 'amount']);

                $mtdExp = round((float) $mtdExpRows->sum('amount'), 2);
                foreach ($mtdExpRows as $expRow) {
                    $rawCat = trim((string) ($expRow->category ?: 'Other'));
                    $safeCat = preg_match('/salary|salaries|wage|payroll|compensation/i', $rawCat) ? 'General Overhead' : $rawCat;
                    $expensesByCategory[$safeCat] = round(($expensesByCategory[$safeCat] ?? 0.0) + (float) $expRow->amount, 2);
                }
            }

            $branchProfit = round($mtdNet - $mtdExp, 2);

            $financeByBranch[$bKey] = [
                'branch' => $bKey,
                'branch_label' => $branchLabel,
                'today_net_sales_qar' => $todayNet,
                'mtd_net_sales_qar' => $mtdNet,
                'mtd_tips_qar' => $mtdTips,
                'mtd_discounts_qar' => $mtdDisc,
                'today_expenses_qar' => $todayExp,
                'mtd_expenses_qar' => $mtdExp,
                'mtd_net_profit_qar' => $branchProfit,
                'payment_split_today' => $todaySplit,
                'payment_split_mtd' => $mtdSplit,
            ];

            $totals['today_net_sales_qar'] = round($totals['today_net_sales_qar'] + $todayNet, 2);
            $totals['mtd_gross_sales_qar'] = round($totals['mtd_gross_sales_qar'] + $mtdGross, 2);
            $totals['mtd_net_sales_qar'] = round($totals['mtd_net_sales_qar'] + $mtdNet, 2);
            $totals['mtd_tips_qar'] = round($totals['mtd_tips_qar'] + $mtdTips, 2);
            $totals['mtd_discounts_qar'] = round($totals['mtd_discounts_qar'] + $mtdDisc, 2);
            $totals['mtd_services_rev_qar'] = round($totals['mtd_services_rev_qar'] + $mtdServ, 2);
            $totals['mtd_products_rev_qar'] = round($totals['mtd_products_rev_qar'] + $mtdProd, 2);
            $totals['mtd_packages_rev_qar'] = round($totals['mtd_packages_rev_qar'] + $mtdPkg, 2);
            $totals['today_expenses_qar'] = round($totals['today_expenses_qar'] + $todayExp, 2);
            $totals['mtd_expenses_qar'] = round($totals['mtd_expenses_qar'] + $mtdExp, 2);
            $totals['mtd_net_profit_qar'] = round($totals['mtd_net_profit_qar'] + $branchProfit, 2);

            foreach (['cash', 'card', 'online_transfer'] as $method) {
                $totals['payment_split_today'][$method] = round($totals['payment_split_today'][$method] + $todaySplit[$method], 2);
                $totals['payment_split_mtd'][$method] = round($totals['payment_split_mtd'][$method] + $mtdSplit[$method], 2);
            }
        }

        // Also count unbranched company-wide expenses when branchFilter === 'all'
        if ($branchFilter === 'all' && $hasExpenses) {
            $unbranchedToday = round((float) Expense::query()
                ->where(function ($q) {
                    $q->whereNull('branch')->orWhereNotIn('branch', ['old_airport', 'Old Airport', 'wakrah', 'al_wakrah', 'Al Wakrah']);
                })
                ->whereDate('expense_date', $targetDateStr)
                ->sum('amount'), 2);

            $unbranchedMtdRows = Expense::query()
                ->where(function ($q) {
                    $q->whereNull('branch')->orWhereNotIn('branch', ['old_airport', 'Old Airport', 'wakrah', 'al_wakrah', 'Al Wakrah']);
                })
                ->whereDate('expense_date', '>=', $monthStart->toDateString())
                ->whereDate('expense_date', '<=', $monthEnd->toDateString())
                ->get(['category', 'amount']);

            $unbranchedMtd = round((float) $unbranchedMtdRows->sum('amount'), 2);
            foreach ($unbranchedMtdRows as $expRow) {
                $rawCat = trim((string) ($expRow->category ?: 'Other'));
                $safeCat = preg_match('/salary|salaries|wage|payroll|compensation/i', $rawCat) ? 'General Overhead' : $rawCat;
                $expensesByCategory[$safeCat] = round(($expensesByCategory[$safeCat] ?? 0.0) + (float) $expRow->amount, 2);
            }

            $totals['today_expenses_qar'] = round($totals['today_expenses_qar'] + $unbranchedToday, 2);
            $totals['mtd_expenses_qar'] = round($totals['mtd_expenses_qar'] + $unbranchedMtd, 2);
            $totals['mtd_net_profit_qar'] = round($totals['mtd_net_sales_qar'] - $totals['mtd_expenses_qar'], 2);
        }

        arsort($expensesByCategory);

        $opHours = OpsAuditService::operatingHoursContext($now);
        $isPreOpeningToday = $opHours['is_pre_opening'] && $targetDateStr === $now->toDateString();
        $yesterdayBookings = app(OpsAuditService::class)->summarizeBranchBookingsForDate($yesterdayStr);
        $yesterdayPosGapByBranch = [];
        $yesterdayUnpaidTotalCount = 0;
        $yesterdayUnpaidTotalQar = 0.0;
        foreach ($targetBranches as $bKey) {
            $yb = $yesterdayBookings[$bKey] ?? [];
            $uCnt = (int) ($yb['unpaid_count'] ?? 0);
            $uQar = round((float) ($yb['unpaid_revenue_qar'] ?? 0), 2);
            $yesterdayUnpaidTotalCount += $uCnt;
            $yesterdayUnpaidTotalQar = round($yesterdayUnpaidTotalQar + $uQar, 2);
            $yesterdayPosGapByBranch[$bKey] = [
                'branch_label' => $bKey === 'wakrah' ? 'Al Wakrah' : 'Old Airport',
                'date' => $yesterdayStr,
                'total_bookings' => (int) ($yb['total_bookings'] ?? 0),
                'paid_count' => (int) ($yb['paid_count'] ?? 0),
                'unpaid_count' => $uCnt,
                'unpaid_revenue_qar' => $uQar,
            ];
        }

        if ($isPreOpeningToday) {
            $spoken = sprintf(
                'Pre-opening (%s — salons open 10:00 AM AST, so 0 QAR today is expected): pivoting to yesterday (%s) EOD/POS — %s, %d unpaid booking(s) yesterday (%s QAR). MTD net sales: %s QAR vs %s QAR expenses (%s QAR net profit).',
                $opHours['current_time_ast'],
                $yesterdayStr,
                ! empty($eodMissingYesterday)
                    ? 'missing yesterday Blind EOD for ' . implode(' & ', $eodMissingYesterday)
                    : 'yesterday Blind EOD submitted for all branches',
                $yesterdayUnpaidTotalCount,
                number_format($yesterdayUnpaidTotalQar, 0),
                number_format($totals['mtd_net_sales_qar'], 0),
                number_format($totals['mtd_expenses_qar'], 0),
                number_format($totals['mtd_net_profit_qar'], 0)
            );
        } else {
            $spoken = sprintf(
                'Finance & Blind EOD (%s): %s QAR net sales today, %s QAR MTD net sales vs %s QAR MTD expenses (%s QAR net profit). Blind EOD last 7d: %d shortage, %d overage%s.',
                $targetDate->format('d M Y'),
                number_format($totals['today_net_sales_qar'], 0),
                number_format($totals['mtd_net_sales_qar'], 0),
                number_format($totals['mtd_expenses_qar'], 0),
                number_format($totals['mtd_net_profit_qar'], 0),
                $eodShortageCount7d,
                $eodOverageCount7d,
                ! empty($eodMissingYesterday) ? '; missing yesterday EOD for ' . implode(' & ', $eodMissingYesterday) : ''
            );
        }

        return [
            'ok' => true,
            'as_of' => $now->format('D, j M Y · g:i A') . ' AST',
            'date' => $targetDateStr,
            'branch_filter' => $branchFilter,
            'operating_hours' => $opHours,
            'totals' => $totals,
            'branches' => $financeByBranch,
            'expenses_by_category' => array_slice($expensesByCategory, 0, 10, true),
            'yesterday_pos_gap' => [
                'date' => $yesterdayStr,
                'unpaid_count' => $yesterdayUnpaidTotalCount,
                'unpaid_revenue_qar' => $yesterdayUnpaidTotalQar,
                'by_branch' => $yesterdayPosGapByBranch,
            ],
            'blind_eod' => [
                'shortage_count_7d' => $eodShortageCount7d,
                'overage_count_7d' => $eodOverageCount7d,
                'missing_yesterday_branches' => $eodMissingYesterday,
                'by_branch' => $eodByBranch,
            ],
            'spoken_summary' => $spoken,
        ];
    }

    /**
     * 8. TIER 1 — Imported Meta Ad Campaign Metrics (`ad_campaign_metrics`).
     *
     * Reads imported Spend, CPL, CTR, CPC, CPM, ROAS, Reach, Impressions, and Frequency directly
     * from the CRM database so EA reports exact Meta campaign performance instead of calling it external.
     *
     * @return array<string, mixed>
     */
    public function readAdCampaignMetrics(
        string $workspace = 'all',
        string $branch = 'all',
        string $region = 'all',
        ?Carbon $nowQatar = null
    ): array {
        $now = $this->resolveNow($nowQatar);
        $wsFilter = strtolower(trim($workspace));
        if (! in_array($wsFilter, ['all', 'salon', 'ecommerce', 'rituals'], true)) {
            $wsFilter = 'all';
        }
        if ($wsFilter === 'rituals') {
            $wsFilter = 'ecommerce';
        }

        $branchFilter = $this->normalizeBranchKey($branch);
        $regionFilter = strtolower(trim($region));
        if (! in_array($regionFilter, ['all', 'qa', 'pk', 'qatar', 'pakistan'], true)) {
            $regionFilter = 'all';
        }
        if ($regionFilter === 'qatar') {
            $regionFilter = 'qa';
        } elseif ($regionFilter === 'pakistan') {
            $regionFilter = 'pk';
        }

        if (! Schema::hasTable('ad_campaign_metrics')) {
            return [
                'ok' => true,
                'as_of' => $now->format('D, j M Y · g:i A') . ' AST',
                'filters' => ['workspace' => $wsFilter, 'branch' => $branchFilter, 'region' => $regionFilter],
                'totals' => [
                    'campaigns_count' => 0,
                    'total_spent_qar' => 0.0,
                    'total_spent_account' => 0.0,
                    'total_leads' => 0,
                    'total_purchases' => 0,
                    'total_revenue_qar' => 0.0,
                    'blended_cpl_qar' => null,
                    'blended_roas' => null,
                    'avg_ctr_pct' => null,
                    'avg_cpc' => null,
                    'avg_frequency' => null,
                ],
                'campaigns' => [],
                'spoken_summary' => 'No imported Meta Ad Campaign Metrics table is available right now.',
            ];
        }

        $query = AdCampaignMetric::query()
            ->orderByDesc('date_to')
            ->orderByDesc('amount_spent_qar')
            ->orderByDesc('amount_spent');

        if ($wsFilter !== 'all') {
            $query->where('workspace', $wsFilter);
        }
        if ($branchFilter !== 'all') {
            $aliases = $branchFilter === 'wakrah' ? ['wakrah', 'al_wakrah', 'Al Wakrah'] : ['old_airport', 'Old Airport'];
            $query->whereIn('branch', $aliases);
        }
        if ($regionFilter !== 'all') {
            $query->whereRaw('LOWER(COALESCE(region, ?)) = ?', ['qa', $regionFilter]);
        }

        $rows = $query->limit(60)->get()->reject(
            fn (AdCampaignMetric $m) => AdCampaignMetric::isSummaryTotalRow((string) $m->campaign_name)
        )->values();

        $totalSpentQar = 0.0;
        $totalSpentAccount = 0.0;
        $totalLeads = 0;
        $totalPurchases = 0;
        $totalRevenueQar = 0.0;
        $ctrVals = [];
        $cpcVals = [];
        $cpcQarVals = [];
        $freqVals = [];
        $campaigns = [];

        foreach ($rows as $row) {
            $spentAcct = round(max(0.0, (float) ($row->amount_spent ?? 0)), 2);
            $fx = (float) ($row->fx_rate_to_local ?: AdCampaignMetric::DEFAULT_USD_TO_QAR);
            $spentQar = $row->amount_spent_qar !== null
                ? round(max(0.0, (float) $row->amount_spent_qar), 2)
                : (strtoupper((string) ($row->local_currency ?: 'QAR')) === 'QAR' && $row->amount_spent_local !== null
                    ? round(max(0.0, (float) $row->amount_spent_local), 2)
                    : round($spentAcct * (strtoupper((string) ($row->account_currency ?: 'USD')) === 'QAR' ? 1.0 : $fx), 2));

            $revQar = $row->revenue_qar !== null
                ? round(max(0.0, (float) $row->revenue_qar), 2)
                : round(max(0.0, (float) ($row->revenue ?? 0)), 2);

            $leads = (int) ($row->leads_count ?? ($row->results_count ?? 0));
            $purchases = (int) ($row->purchases ?? 0);

            $totalSpentQar += $spentQar;
            $totalSpentAccount += $spentAcct;
            $totalLeads += $leads;
            $totalPurchases += $purchases;
            $totalRevenueQar += $revQar;

            if ($row->ctr !== null) {
                $ctrVals[] = (float) $row->ctr;
            }
            if ($row->cpc !== null) {
                $cpcVals[] = (float) $row->cpc;
                $rowCurr = strtoupper((string) ($row->account_currency ?: 'USD'));
                $cpcQarVals[] = round((float) $row->cpc * ($rowCurr === 'QAR' ? 1.0 : $fx), 2);
            }
            if ($row->frequency !== null) {
                $freqVals[] = (float) $row->frequency;
            }

            if (count($campaigns) < 15) {
                $acctCurrency = strtoupper((string) ($row->account_currency ?: 'USD'));
                $cplAccount = $row->cpl !== null
                    ? round((float) $row->cpl, 2)
                    : ($leads > 0 && $spentAcct > 0 ? round($spentAcct / $leads, 2) : null);
                $cplQar = ($leads > 0 && $spentQar > 0)
                    ? round($spentQar / $leads, 2)
                    : ($cplAccount !== null ? round($cplAccount * ($acctCurrency === 'QAR' ? 1.0 : $fx), 2) : null);
                $cplDisplay = $cplQar !== null
                    ? ($acctCurrency === 'QAR'
                        ? "{$cplQar} QAR"
                        : ($cplAccount !== null ? "{$cplQar} QAR ({$cplAccount} {$acctCurrency})" : "{$cplQar} QAR"))
                    : null;

                $campaigns[] = [
                    'id' => (int) $row->id,
                    'campaign_name' => (string) $row->campaign_name,
                    'workspace' => (string) ($row->workspace ?: 'salon'),
                    'region' => (string) ($row->region ?: 'qa'),
                    'branch' => $row->branch ?: 'all',
                    'delivery_status' => $row->delivery_status ?: null,
                    'date_from' => $row->date_from ? $row->date_from->toDateString() : null,
                    'date_to' => $row->date_to ? $row->date_to->toDateString() : null,
                    'account_currency' => $acctCurrency,
                    'amount_spent' => $spentAcct,
                    'amount_spent_qar' => $spentQar,
                    'leads_count' => $leads,
                    'purchases' => $purchases,
                    'cpl_qar' => $cplQar,
                    'cpl_account_currency' => $cplAccount,
                    'cpl_account_currency_code' => $acctCurrency,
                    'cpl_display' => $cplDisplay,
                    'cpl' => $cplAccount,
                    'ctr' => $row->ctr !== null ? round((float) $row->ctr, 2) : null,
                    'cpc' => $row->cpc !== null ? round((float) $row->cpc, 2) : null,
                    'cpm' => $row->cpm !== null ? round((float) $row->cpm, 2) : null,
                    'roas' => $row->roas !== null ? round((float) $row->roas, 2) : ($spentQar > 0 && $revQar > 0 ? round($revQar / $spentQar, 2) : null),
                    'frequency' => $row->frequency !== null ? round((float) $row->frequency, 2) : null,
                    'reach' => $row->reach !== null ? (int) $row->reach : null,
                    'impressions' => $row->impressions !== null ? (int) $row->impressions : null,
                    'revenue_qar' => $revQar,
                ];
            }
        }

        $totalSpentQar = round($totalSpentQar, 2);
        $totalSpentAccount = round($totalSpentAccount, 2);
        $totalRevenueQar = round($totalRevenueQar, 2);

        $blendedCplQar = ($totalLeads > 0 && $totalSpentQar > 0) ? round($totalSpentQar / $totalLeads, 2) : null;
        $blendedRoas = ($totalSpentQar > 0 && $totalRevenueQar > 0) ? round($totalRevenueQar / $totalSpentQar, 2) : null;
        $avgCtr = ! empty($ctrVals) ? round(array_sum($ctrVals) / count($ctrVals), 2) : null;
        $avgCpc = ! empty($cpcVals) ? round(array_sum($cpcVals) / count($cpcVals), 2) : null;
        $avgCpcQar = ! empty($cpcQarVals) ? round(array_sum($cpcQarVals) / count($cpcQarVals), 2) : null;
        $avgFreq = ! empty($freqVals) ? round(array_sum($freqVals) / count($freqVals), 2) : null;

        $spoken = $rows->isEmpty()
            ? 'No imported Meta Ad Campaign Metrics records are currently saved in the CRM.'
            : sprintf(
                'Imported Meta Ads Metrics (%d campaigns): %s QAR spent, %d leads%s%s%s.',
                $rows->count(),
                number_format($totalSpentQar, 0),
                $totalLeads,
                $blendedCplQar !== null ? ", {$blendedCplQar} QAR blended CPL" : '',
                $avgCtr !== null ? ", {$avgCtr}% avg CTR" : '',
                $blendedRoas !== null ? ", {$blendedRoas}x ROAS" : ''
            );

        return [
            'ok' => true,
            'as_of' => $now->format('D, j M Y · g:i A') . ' AST',
            'filters' => [
                'workspace' => $wsFilter,
                'branch' => $branchFilter,
                'region' => $regionFilter,
            ],
            'totals' => [
                'campaigns_count' => $rows->count(),
                'total_spent_qar' => $totalSpentQar,
                'total_spent_account' => $totalSpentAccount,
                'total_leads' => $totalLeads,
                'total_purchases' => $totalPurchases,
                'total_revenue_qar' => $totalRevenueQar,
                'blended_cpl_qar' => $blendedCplQar,
                'cpl_currency_note' => 'Always quote QAR campaign CPL from cpl_qar (or cpl_display); cpl_account_currency is in account_currency (e.g. USD) and must NEVER be labeled as QAR.',
                'blended_roas' => $blendedRoas,
                'avg_ctr_pct' => $avgCtr,
                'avg_cpc' => $avgCpc,
                'avg_cpc_qar' => $avgCpcQar,
                'avg_frequency' => $avgFreq,
            ],
            'campaigns' => $campaigns,
            'spoken_summary' => $spoken,
        ];
    }

    /**
     * 9. TIER 1 — Daily Staff Attendance, Live MTD Stylist Upsells & Recent Notices.
     *
     * Reads `staff_attendances` (on-time, late with `late_minutes`, absent, plus scheduled on-shift staff
     * not checked in yet), live MTD stylist upsells (`StaffSalesAnalytics`), and recent `staff_notices`.
     * Strictly excludes salary/wage/commission/PIN data.
     *
     * @return array<string, mixed>
     */
    public function readDailyAttendanceAndUpsells(
        ?string $date = 'today',
        string $branch = 'all',
        ?Carbon $nowQatar = null
    ): array {
        $now = $this->resolveNow($nowQatar);
        $targetDate = $this->resolveTargetDate($date, $now);
        $dateStr = $targetDate->toDateString();
        $monthStart = $now->copy()->startOfMonth()->startOfDay();
        $branchFilter = $this->normalizeBranchKey($branch);
        $targetBranches = $branchFilter === 'all' ? ['old_airport', 'wakrah'] : [$branchFilter];

        $shifts = $this->readShiftSchedules($dateStr, $branchFilter, $now);

        $attRows = Schema::hasTable('staff_attendances')
            ? StaffAttendance::query()
                ->with('staff:id,name,branch,is_remote')
                ->whereDate('attendance_date', $dateStr)
                ->orderBy('id')
                ->get()
            : collect();

        $attendanceByBranch = [];
        $attTotals = [
            'present_on_time_count' => 0,
            'late_count' => 0,
            'absent_count' => 0,
            'not_checked_in_yet_count' => 0,
        ];

        foreach ($targetBranches as $bKey) {
            $branchLabel = $bKey === 'wakrah' ? 'Al Wakrah' : 'Old Airport';
            $presentOnTime = [];
            $late = [];
            $absent = [];
            $loggedStaffIds = [];

            foreach ($attRows as $row) {
                $s = $row->staff;
                if (! $s || $s->isRemote()) {
                    continue;
                }
                $sBranch = $s->branch_key;
                if ($sBranch !== $bKey && $sBranch !== 'both') {
                    continue;
                }

                $loggedStaffIds[(int) $s->id] = true;
                $status = strtolower(trim((string) ($row->status ?: StaffAttendance::STATUS_PRESENT)));
                $entry = [
                    'staff_id' => (int) $s->id,
                    'name' => (string) $s->name,
                    'status' => $status,
                    'scheduled_start_time' => $row->scheduled_start_time ? substr((string) $row->scheduled_start_time, 0, 5) : null,
                    'checked_in_at' => $row->checked_in_at ? $row->checked_in_at->copy()->timezone(OpsAuditService::TIMEZONE)->format('g:i A') : null,
                    'late_minutes' => (int) ($row->late_minutes ?? 0),
                    'notes' => $row->notes ? Str::limit(trim((string) $row->notes), 100) : null,
                ];

                if ($status === StaffAttendance::STATUS_ABSENT) {
                    $absent[] = $entry;
                } elseif ($status === StaffAttendance::STATUS_LATE || (int) ($row->late_minutes ?? 0) > 0) {
                    $late[] = $entry;
                } elseif ($status === StaffAttendance::STATUS_PRESENT) {
                    $presentOnTime[] = $entry;
                }
            }

            $onShiftScheduled = (array) ($shifts['branches'][$bKey]['on_shift'] ?? []);
            $notCheckedIn = [];
            foreach ($onShiftScheduled as $scheduledMember) {
                $sid = (int) ($scheduledMember['staff_id'] ?? 0);
                if ($sid > 0 && ! isset($loggedStaffIds[$sid])) {
                    $notCheckedIn[] = [
                        'staff_id' => $sid,
                        'name' => (string) ($scheduledMember['name'] ?? 'Staff'),
                        'shift_hours' => (string) ($scheduledMember['shift_hours'] ?? ''),
                    ];
                }
            }

            $attendanceByBranch[$bKey] = [
                'branch' => $bKey,
                'branch_label' => $branchLabel,
                'present_on_time_count' => count($presentOnTime),
                'late_count' => count($late),
                'absent_count' => count($absent),
                'not_checked_in_yet_count' => count($notCheckedIn),
                'present_on_time' => $presentOnTime,
                'late' => $late,
                'absent' => $absent,
                'not_checked_in_yet' => $notCheckedIn,
            ];

            $attTotals['present_on_time_count'] += count($presentOnTime);
            $attTotals['late_count'] += count($late);
            $attTotals['absent_count'] += count($absent);
            $attTotals['not_checked_in_yet_count'] += count($notCheckedIn);
        }

        // Live MTD Stylist Upsells (`StaffSalesAnalytics`)
        $upsellsData = [
            'monthly_target_per_stylist_qar' => StaffSalesAnalytics::DEFAULT_MONTHLY_TARGET,
            'prorated_target_qar' => 0.0,
            'branch_comparison' => [],
            'top_stylists' => [],
            'bottom_stylists' => [],
        ];

        try {
            $analytics = new StaffSalesAnalytics($monthStart, $now, StaffSalesAnalytics::DEFAULT_MONTHLY_TARGET);
            $upsellsData['prorated_target_qar'] = round((float) $analytics->proratedTarget(), 2);
            $upsellsData['branch_comparison'] = $analytics->branchComparison();

            $computed = $branchFilter === 'all'
                ? $analytics->allStaffComputed()
                : $analytics->computedStaff($branchFilter);

            $cleanRows = $computed->sortByDesc('upsell')->map(static fn (array $r): array => [
                'name' => (string) ($r['name'] ?? 'Stylist'),
                'branch' => (string) ($r['branch'] ?? ''),
                'upsell_qar' => round((float) ($r['upsell'] ?? 0), 2),
                'target_pct' => round((float) ($r['pct'] ?? ($r['prorated_pct'] ?? 0)), 1),
                'services_count' => (int) ($r['services_count'] ?? ($r['appointments_count'] ?? 0)),
            ])->values()->all();

            $upsellsData['top_stylists'] = array_slice($cleanRows, 0, 8);
            $upsellsData['bottom_stylists'] = array_slice(array_reverse($cleanRows), 0, 4);
        } catch (Throwable) {
            // Non-blocking if sales tables are empty
        }

        // Recent Staff Notices (`staff_notices`, MTD / last 30 days)
        $noticesList = [];
        $mtdNoticesCount = 0;
        if (Schema::hasTable('staff_notices')) {
            $since30d = $now->copy()->subDays(30)->toDateString();
            $noticeQuery = StaffNotice::query()
                ->with('staff:id,name,branch')
                ->whereDate('notice_date', '>=', $since30d)
                ->orderByDesc('notice_date')
                ->orderByDesc('id');

            $noticeRows = $noticeQuery->limit(25)->get()->filter(function (StaffNotice $n) use ($branchFilter): bool {
                if ($branchFilter === 'all') {
                    return true;
                }
                $sBranch = $n->staff?->branch_key;

                return $sBranch === $branchFilter || $sBranch === 'both';
            })->values();

            $mtdNoticesCount = $noticeRows->filter(
                fn (StaffNotice $n) => $n->notice_date && $n->notice_date->toDateString() >= $monthStart->toDateString()
            )->count();

            $noticesList = $noticeRows->take(8)->map(static fn (StaffNotice $n): array => [
                'id' => (int) $n->id,
                'staff_name' => (string) ($n->staff?->name ?: 'Staff'),
                'branch' => (string) ($n->staff?->location_label ?: 'Branch'),
                'notice_date' => $n->notice_date ? $n->notice_date->toDateString() : null,
                'type' => (string) ($n->type ?: 'Notice'),
                'subject' => Str::limit(trim((string) ($n->subject ?: 'Disciplinary Notice')), 100),
                'acknowledged' => (bool) $n->acknowledged,
            ])->values()->all();
        }

        $remoteAgentShifts = $shifts['remote_agent_shift_logs'] ?? $this->readRemoteAgentShiftLogs($dateStr, $now);
        $opHours = OpsAuditService::operatingHoursContext($now);
        $isPreOpeningToday = $opHours['is_pre_opening'] && $dateStr === $now->toDateString();

        $spoken = $isPreOpeningToday
            ? sprintf(
                'Pre-opening (%s — salons open 10:00 AM AST, so 0 floor check-ins today is expected and NOT a failure): %d floor staff scheduled today. Remote chat agents: %d/%d shifts logged. MTD stylist upsells prorated target: %s QAR; %d staff notices logged MTD.',
                $opHours['current_time_ast'],
                $attTotals['not_checked_in_yet_count'] + $attTotals['present_on_time_count'] + $attTotals['late_count'],
                $remoteAgentShifts['logged_count'],
                $remoteAgentShifts['expected_agents_count'],
                number_format($upsellsData['prorated_target_qar'], 0),
                $mtdNoticesCount
            )
            : sprintf(
                'Attendance (%s): %d on time, %d late, %d absent%s. Remote chat agents: %d/%d shifts logged (%d full, %d short). MTD stylist upsells target: %s QAR prorated; %d staff notices logged MTD.',
                $targetDate->format('D, j M'),
                $attTotals['present_on_time_count'],
                $attTotals['late_count'],
                $attTotals['absent_count'],
                $attTotals['not_checked_in_yet_count'] > 0 ? ", {$attTotals['not_checked_in_yet_count']} scheduled not checked in yet" : '',
                $remoteAgentShifts['logged_count'],
                $remoteAgentShifts['expected_agents_count'],
                $remoteAgentShifts['full_shift_count'],
                $remoteAgentShifts['short_shift_count'],
                number_format($upsellsData['prorated_target_qar'], 0),
                $mtdNoticesCount
            );

        return [
            'ok' => true,
            'as_of' => $now->format('D, j M Y · g:i A') . ' AST',
            'date' => $dateStr,
            'branch_filter' => $branchFilter,
            'operating_hours' => $opHours,
            'pre_opening_checkins_normal' => $isPreOpeningToday,
            'pre_opening_note' => $isPreOpeningToday
                ? 'Salons are closed until 10:00 AM AST — missing floor check-ins today is expected and must NOT be flagged as a front-desk failure.'
                : null,
            'attendance_totals' => $attTotals,
            'attendance_by_branch' => $attendanceByBranch,
            'remote_agent_shift_logs' => $remoteAgentShifts,
            'stylist_upsells_mtd' => $upsellsData,
            'staff_notices' => [
                'mtd_count' => $mtdNoticesCount,
                'recent_30d' => $noticesList,
            ],
            'spoken_summary' => $spoken,
        ];
    }

    /**
     * 10. TIER 1 — Active Monthly Offers, Searchable Services Catalog, Combos & Services + Freebies.
     *
     * @return array<string, mixed>
     */
    public function readOffersAndServices(
        ?string $query = null,
        string $branch = 'all',
        ?Carbon $nowQatar = null
    ): array {
        $now = $this->resolveNow($nowQatar);
        $todayStart = $now->copy()->startOfDay();
        $needle = strtolower(trim((string) ($query ?? '')));
        $branchFilter = $this->normalizeBranchKey($branch);

        // 1. Active / Upcoming Monthly Offers (`monthly_offers`)
        $offersOut = [];
        if (Schema::hasTable('monthly_offers')) {
            $offerRows = MonthlyOffer::query()
                ->where('is_active', true)
                ->orderBy('id')
                ->get();

            foreach ($offerRows as $offer) {
                $scopeRaw = strtolower((string) ($offer->branch_scope ?: 'all'));
                if ($branchFilter !== 'all' && $scopeRaw !== 'all') {
                    $matchesBranch = ($branchFilter === 'wakrah' && str_contains($scopeRaw, 'wakrah'))
                        || ($branchFilter === 'old_airport' && str_contains($scopeRaw, 'airport'));
                    if (! $matchesBranch) {
                        continue;
                    }
                }

                if ($needle !== '') {
                    $hay = strtolower(
                        (string) $offer->title . ' ' . (string) $offer->category . ' '
                        . (string) $offer->price_label . ' ' . (string) $offer->terms_and_conditions
                    );
                    if (! str_contains($hay, $needle)) {
                        continue;
                    }
                }

                $readiness = $offer->readinessSummary($todayStart);
                $pillars = [];
                foreach (MonthlyOffer::PILLAR_DEFINITIONS as $pDef) {
                    $key = $pDef['key'];
                    $val = trim((string) ($offer->{$key} ?? ''));
                    if ($val !== '') {
                        $pillars[$pDef['short_label']] = Str::limit(preg_replace('/\s+/', ' ', $val) ?? $val, 140);
                    }
                }

                $offersOut[] = [
                    'id' => (int) $offer->id,
                    'title' => (string) $offer->title,
                    'offer_type' => MonthlyOffer::TYPE_BADGES[$offer->offer_type] ?? (string) $offer->offer_type,
                    'category' => MonthlyOffer::CATEGORIES[$offer->category] ?? (string) ($offer->category ?: 'General'),
                    'branch_scope' => $offer->branchScopeLabel(),
                    'promo_price_qar' => $offer->promo_price_qar !== null ? round((float) $offer->promo_price_qar, 2) : null,
                    'price_label' => $offer->price_label ?: ($offer->promo_price_qar !== null ? number_format((float) $offer->promo_price_qar, 0) . ' QAR' : null),
                    'valid_from' => $offer->valid_from ? $offer->valid_from->toDateString() : null,
                    'valid_until' => $offer->valid_until ? $offer->valid_until->toDateString() : null,
                    'channels' => is_array($offer->channels) ? $offer->channels : [],
                    'includes_paid_ads' => $offer->includesPaidAds(),
                    'readiness_level' => (string) ($readiness['level'] ?? 'green'),
                    'missing_items' => (array) ($readiness['missing_items'] ?? []),
                    'terms_and_conditions' => $offer->terms_and_conditions
                        ? Str::limit(preg_replace('/\s+/', ' ', trim((string) $offer->terms_and_conditions)) ?? '', 240)
                        : null,
                    'sales_playbook_pillars_completed' => count($pillars),
                    'sales_playbook_pillars' => $pillars,
                ];
            }
        }

        // 2. Searchable Services Catalog (`services` + `service_categories`)
        $servicesTotal = 0;
        $categoriesTotal = Schema::hasTable('service_categories') ? ServiceCategory::count() : 0;
        $matchedServices = [];
        if (Schema::hasTable('services')) {
            $servicesTotal = Service::count();
            $svcQuery = Service::query()->with('category:id,name')->orderBy('name');
            if ($needle !== '') {
                $svcQuery->where(function ($q) use ($needle) {
                    $q->whereRaw('LOWER(name) LIKE ?', ["%{$needle}%"])
                        ->orWhereHas('category', fn ($cq) => $cq->whereRaw('LOWER(name) LIKE ?', ["%{$needle}%"]));
                });
            }
            $matchedServices = $svcQuery->limit($needle !== '' ? 20 : 12)->get(['id', 'name', 'category_id', 'price', 'duration'])
                ->map(static fn (Service $s): array => [
                    'id' => (int) $s->id,
                    'name' => (string) $s->name,
                    'category' => (string) ($s->category?->name ?: 'General'),
                    'price_qar' => round((float) $s->price, 2),
                    'duration_mins' => (int) ($s->duration ?? 0),
                ])
                ->values()
                ->all();
        }

        // 3. Active Combos (`combos`)
        $combosOut = [];
        if (Schema::hasTable('combos')) {
            $comboQuery = Combo::query()
                ->with('services:id,name')
                ->where(function ($q) {
                    $q->whereNull('status')->orWhere('status', 'active');
                })
                ->orderBy('name');
            if ($needle !== '') {
                $comboQuery->where(function ($q) use ($needle) {
                    $q->whereRaw('LOWER(name) LIKE ?', ["%{$needle}%"])
                        ->orWhereHas('services', fn ($sq) => $sq->whereRaw('LOWER(name) LIKE ?', ["%{$needle}%"]));
                });
            }
            $combosOut = $comboQuery->limit(15)->get()
                ->map(static fn (Combo $c): array => [
                    'id' => (int) $c->id,
                    'name' => (string) $c->name,
                    'price_qar' => round((float) $c->price, 2),
                    'sessions' => (int) ($c->quantity_included ?? 0),
                    'validity_days' => $c->validity_days !== null ? (int) $c->validity_days : null,
                    'services' => $c->services->pluck('name')->values()->all(),
                ])
                ->values()
                ->all();
        }

        // 4. Active Services + Freebies (`service_freebie_packages`)
        $freebiePackagesOut = [];
        if (Schema::hasTable('service_freebie_packages')) {
            $fbQuery = ServiceFreebiePackage::query()
                ->active()
                ->with(['anchorService:id,name,price', 'eligibleServices:id,name'])
                ->orderBy('name');
            if ($needle !== '') {
                $fbQuery->where(function ($q) use ($needle) {
                    $q->whereRaw('LOWER(name) LIKE ?', ["%{$needle}%"])
                        ->orWhereHas('anchorService', fn ($aq) => $aq->whereRaw('LOWER(name) LIKE ?', ["%{$needle}%"]))
                        ->orWhereHas('eligibleServices', fn ($eq) => $eq->whereRaw('LOWER(name) LIKE ?', ["%{$needle}%"]));
                });
            }
            $freebiePackagesOut = $fbQuery->limit(15)->get()
                ->map(static fn (ServiceFreebiePackage $fp): array => [
                    'id' => (int) $fp->id,
                    'name' => (string) $fp->name,
                    'anchor_service' => (string) ($fp->anchorService?->name ?: 'Anchor Service'),
                    'price_qar' => round((float) $fp->price, 2),
                    'free_choices_count' => $fp->effective_choices_count,
                    'validity_days' => $fp->effective_validity_days,
                    'eligible_freebies' => $fp->eligibleServices->pluck('name')->values()->all(),
                ])
                ->values()
                ->all();
        }

        $spoken = sprintf(
            'Loaded %d active offers, %d matching services (of %d total), %d active combos, and %d Service + Freebie packages%s.',
            count($offersOut),
            count($matchedServices),
            $servicesTotal,
            count($combosOut),
            count($freebiePackagesOut),
            $needle !== '' ? " matching \"{$query}\"" : ''
        );

        return [
            'ok' => true,
            'as_of' => $now->format('D, j M Y · g:i A') . ' AST',
            'query' => $needle !== '' ? $query : null,
            'branch_filter' => $branchFilter,
            'active_offers_count' => count($offersOut),
            'active_offers' => array_slice($offersOut, 0, 15),
            'catalog_totals' => [
                'services_count' => $servicesTotal,
                'categories_count' => $categoriesTotal,
                'active_combos_count' => count($combosOut),
                'active_freebie_packages_count' => count($freebiePackagesOut),
            ],
            'services' => $matchedServices,
            'combos' => $combosOut,
            'service_freebie_packages' => $freebiePackagesOut,
            'spoken_summary' => $spoken,
        ];
    }

    /**
     * 11. TIER 2 — Client Lookup (with active `client_freebie_credits`) for Live Voice parity.
     * Strictly non-payroll & non-PIN.
     *
     * @return array<string, mixed>
     */
    public function lookupClient(string $query, ?Carbon $nowQatar = null): array
    {
        $now = $this->resolveNow($nowQatar);
        $clean = trim($query);
        $base = app(LaleenCommandCenterService::class)->lookup_client_or_staff($clean);

        $clients = (array) ($base['clients'] ?? []);
        if (! empty($clients) && Schema::hasTable('client_freebie_credits')) {
            $cIds = array_values(array_filter(array_map(static fn (array $c) => (int) ($c['id'] ?? 0), $clients)));
            if (! empty($cIds)) {
                $creditsByClient = ClientFreebieCredit::query()
                    ->with('package:id,name')
                    ->whereIn('customer_id', $cIds)
                    ->where('status', ClientFreebieCredit::STATUS_AVAILABLE)
                    ->where('expires_at', '>=', $now)
                    ->orderBy('expires_at')
                    ->get()
                    ->groupBy('customer_id');

                foreach ($clients as &$c) {
                    $cid = (int) ($c['id'] ?? 0);
                    $cCredits = $creditsByClient->get($cid, collect());
                    $c['available_freebie_credits_count'] = $cCredits->count();
                    $c['nearest_freebie_expiry'] = $cCredits->first()?->expires_at
                        ? $cCredits->first()->expires_at->copy()->timezone(OpsAuditService::TIMEZONE)->format('d M Y')
                        : null;
                }
                unset($c);
            }
        }

        return [
            'ok' => true,
            'query' => $clean,
            'clients_count' => count($clients),
            'clients' => $clients,
            'staff' => (array) ($base['staff'] ?? []),
            'spoken_summary' => count($clients) > 0
                ? 'Found ' . count($clients) . ' matching ' . Str::plural('client', count($clients)) . " for \"{$clean}\"."
                : "No client profiles matched \"{$clean}\".",
        ];
    }

    /**
     * 12. TIER 2 — Expiring Client Freebie Credits (`client_freebie_credits`).
     *
     * @return array<string, mixed>
     */
    public function readExpiringFreebieCredits(int $withinDays = 7, ?Carbon $nowQatar = null): array
    {
        $now = $this->resolveNow($nowQatar);
        $days = max(1, min(60, $withinDays));
        $cutoff = $now->copy()->addDays($days)->endOfDay();

        if (! Schema::hasTable('client_freebie_credits')) {
            return [
                'total_available_count' => 0,
                'expiring_soon_count' => 0,
                'within_days' => $days,
                'expiring_credits' => [],
            ];
        }

        $totalAvailable = ClientFreebieCredit::query()
            ->where('status', ClientFreebieCredit::STATUS_AVAILABLE)
            ->where('expires_at', '>=', $now)
            ->count();

        $expiring = ClientFreebieCredit::query()
            ->with(['customer:id,name', 'package:id,name'])
            ->where('status', ClientFreebieCredit::STATUS_AVAILABLE)
            ->where('expires_at', '>=', $now)
            ->where('expires_at', '<=', $cutoff)
            ->orderBy('expires_at')
            ->limit(12)
            ->get();

        return [
            'total_available_count' => $totalAvailable,
            'expiring_soon_count' => $expiring->count(),
            'within_days' => $days,
            'expiring_credits' => $expiring->map(static function (ClientFreebieCredit $cr) use ($now): array {
                $exp = $cr->expires_at ? $cr->expires_at->copy()->timezone(OpsAuditService::TIMEZONE) : null;

                return [
                    'credit_id' => (int) $cr->id,
                    'client_name' => (string) ($cr->customer?->name ?: 'Client'),
                    'package_name' => (string) ($cr->package?->name ?: 'Freebie Package'),
                    'expires_at' => $exp ? $exp->format('d M Y') : null,
                    'days_remaining' => $exp ? max(0, (int) $now->copy()->startOfDay()->diffInDays($exp->copy()->startOfDay(), false)) : 0,
                ];
            })->values()->all(),
        ];
    }

    /**
     * 13. TIER 2 — Retention Radar, Unrecovered Cancellations & Expiring Freebie Credits (shared with Live Voice).
     *
     * @return array<string, mixed>
     */
    public function readRetentionAndCancellations(
        int $cancellationDays = 14,
        int $freebieWindowDays = 7,
        ?Carbon $nowQatar = null
    ): array {
        $now = $this->resolveNow($nowQatar);
        $cc = app(LaleenCommandCenterService::class);
        $retention = $cc->read_retention_radar();
        $unrecovered = $cc->read_unrecovered_cancellations($cancellationDays);
        $freebies = $this->readExpiringFreebieCredits($freebieWindowDays, $now);

        $spoken = sprintf(
            'Retention & Recovery: %d Due for Refill, %d Packages Ending, %d Missing VIPs, %d unrecovered cancellations (%s QAR trapped over %dd), and %d freebie credits expiring within %d days.',
            (int) ($retention['due_for_refill_count'] ?? 0),
            (int) ($retention['package_renewal_count'] ?? 0),
            (int) ($retention['bleeding_vips_count'] ?? 0),
            (int) ($unrecovered['unrecovered_count'] ?? 0),
            number_format((float) ($unrecovered['trapped_revenue_qar'] ?? 0), 0),
            max(1, min(90, $cancellationDays)),
            (int) ($freebies['expiring_soon_count'] ?? 0),
            max(1, min(60, $freebieWindowDays))
        );

        return [
            'ok' => true,
            'as_of' => $now->format('D, j M Y · g:i A') . ' AST',
            'retention_radar' => $retention,
            'unrecovered_cancellations' => $unrecovered,
            'expiring_freebie_credits' => $freebies,
            'spoken_summary' => $spoken,
        ];
    }

    /**
     * 14. TIER 2 — Laleen Rituals Ecommerce (`laleenrituals.com` Qatar QAR & Pakistan PKR + Abandoned Checkouts).
     *
     * @return array<string, mixed>
     */
    public function readRitualsEcommerce(
        string $region = 'all',
        ?Carbon $nowQatar = null
    ): array {
        $now = $this->resolveNow($nowQatar);
        $regFilter = strtolower(trim($region));
        if ($regFilter === 'qatar') {
            $regFilter = 'qa';
        } elseif ($regFilter === 'pakistan') {
            $regFilter = 'pk';
        }
        if (! in_array($regFilter, ['all', 'qa', 'pk'], true)) {
            $regFilter = 'all';
        }

        $ecomBase = app(LaleenCommandCenterService::class)
            ->read_full_crm_catalog_inventory_finance_and_ecommerce('ecommerce')['ecommerce'] ?? [];

        // Low-stock Rituals products (Qatar & Pakistan)
        $lowStockQatar = [];
        $lowStockPakistan = [];
        if (Schema::hasTable('ecommerce_products')) {
            $allEcomProducts = EcommerceProduct::query()->orderBy('name')->get(['id', 'name', 'sku', 'stock_qatar', 'stock_pakistan']);
            foreach ($allEcomProducts as $ep) {
                if ((int) $ep->stock_qatar <= 5) {
                    $lowStockQatar[] = ['name' => (string) $ep->name, 'sku' => (string) $ep->sku, 'stock_qatar' => (int) $ep->stock_qatar];
                }
                if ((int) $ep->stock_pakistan <= 5) {
                    $lowStockPakistan[] = ['name' => (string) $ep->name, 'sku' => (string) $ep->sku, 'stock_pakistan' => (int) $ep->stock_pakistan];
                }
            }
        }

        // Abandoned Checkouts (`ecommerce_abandoned_checkouts`)
        $abandonedSummary = [
            'open_abandoned_count' => 0,
            'outreach_sent_count' => 0,
            'recovered_count' => 0,
            'open_value_qar' => 0.0,
            'open_value_pkr' => 0.0,
            'recent_open' => [],
        ];

        if (Schema::hasTable('ecommerce_abandoned_checkouts')) {
            $acQuery = EcommerceAbandonedCheckout::query()->orderByDesc('abandoned_at')->orderByDesc('id');
            if ($regFilter !== 'all') {
                $acQuery->whereRaw('LOWER(COALESCE(region, ?)) = ?', ['qa', $regFilter]);
            }
            $allAc = $acQuery->limit(100)->get();

            $openList = [];
            foreach ($allAc as $ac) {
                $st = strtolower(trim((string) ($ac->status ?: 'abandoned')));
                if ($st === 'recovered') {
                    $abandonedSummary['recovered_count']++;
                    continue;
                }
                if ($st === 'expired') {
                    continue;
                }
                if ($st === 'outreach_sent') {
                    $abandonedSummary['outreach_sent_count']++;
                } else {
                    $abandonedSummary['open_abandoned_count']++;
                }

                $acCurr = strtoupper(trim((string) ($ac->currency ?: (strtolower((string) $ac->region) === 'pk' ? 'PKR' : 'QAR'))));
                $subtotal = round(max(0.0, (float) ($ac->subtotal_price ?? 0)), 2);
                if ($acCurr === 'PKR') {
                    $abandonedSummary['open_value_pkr'] = round($abandonedSummary['open_value_pkr'] + $subtotal, 2);
                } else {
                    $abandonedSummary['open_value_qar'] = round($abandonedSummary['open_value_qar'] + $subtotal, 2);
                }

                if (count($openList) < 8) {
                    $openList[] = [
                        'id' => (int) $ac->id,
                        'customer_name' => (string) ($ac->customer_name ?: 'Shopper'),
                        'region' => (string) ($ac->region ?: 'qa'),
                        'currency' => $acCurr,
                        'subtotal' => $subtotal,
                        'status' => $st,
                        'abandoned_at' => $ac->abandoned_at ? $ac->abandoned_at->copy()->timezone(OpsAuditService::TIMEZONE)->format('d M, g:i A') . ' AST' : null,
                    ];
                }
            }
            $abandonedSummary['recent_open'] = $openList;
        }

        $qa = (array) ($ecomBase['qatar_qar'] ?? []);
        $pk = (array) ($ecomBase['pakistan_pkr'] ?? []);
        $openAbandonedTotal = $abandonedSummary['open_abandoned_count'] + $abandonedSummary['outreach_sent_count'];

        $spoken = sprintf(
            'Laleen Rituals Ecommerce: Qatar has %d orders (%s QAR revenue, %s QAR net profit); Pakistan has %d orders (%s PKR revenue, %s PKR net profit). %d open abandoned checkouts (%s QAR / %s PKR).',
            (int) ($qa['orders_count'] ?? 0),
            number_format((float) ($qa['revenue_qar'] ?? 0), 0),
            number_format((float) ($qa['net_profit_qar'] ?? 0), 0),
            (int) ($pk['orders_count'] ?? 0),
            number_format((float) ($pk['revenue_pkr'] ?? 0), 0),
            number_format((float) ($pk['net_profit_pkr'] ?? 0), 0),
            $openAbandonedTotal,
            number_format($abandonedSummary['open_value_qar'], 0),
            number_format($abandonedSummary['open_value_pkr'], 0)
        );

        return [
            'ok' => true,
            'as_of' => $now->format('D, j M Y · g:i A') . ' AST',
            'region_filter' => $regFilter,
            'qatar_qar' => $qa,
            'pakistan_pkr' => $pk,
            'low_stock' => [
                'qatar_count' => count($lowStockQatar),
                'pakistan_count' => count($lowStockPakistan),
                'qatar_items' => array_slice($lowStockQatar, 0, 10),
                'pakistan_items' => array_slice($lowStockPakistan, 0, 10),
            ],
            'abandoned_checkouts' => $abandonedSummary,
            'spoken_summary' => $spoken,
        ];
    }

    /**
     * 15. TIER 2 — Upcoming 7-Day Content Calendar Schedule & Missing Covers (Dual-Brand).
     *
     * @return array<string, mixed>
     */
    public function readContentSchedule(
        int $days = 7,
        string $brand = 'all',
        ?Carbon $nowQatar = null
    ): array {
        $now = $this->resolveNow($nowQatar);
        $horizonDays = max(1, min(30, $days));

        $rawBrand = strtolower(trim($brand));
        $targetBrands = match (true) {
            str_contains($rawBrand, 'ritual') => [ContentCalendarBrand::RITUALS],
            str_contains($rawBrand, 'salon') || str_contains($rawBrand, 'beauty') => [ContentCalendarBrand::SALON],
            default => ContentCalendarBrand::keys(),
        };

        $opsAudit = app(OpsAuditService::class);
        $brandsOut = [];
        $totalUpcomingReels = 0;
        $totalMissingCovers = 0;

        foreach ($targetBrands as $brandKey) {
            $tz = ContentCalendarBrand::timezone($brandKey);
            $brandToday = $now->copy()->timezone($tz)->startOfDay();
            $todayStr = $brandToday->toDateString();
            $endStr = $brandToday->copy()->addDays($horizonDays - 1)->toDateString();

            $exec = $opsAudit->auditBrandContentExecution($brandKey, $now);

            $upcomingReels = [];
            $missingCoverReels = [];
            if (Schema::hasTable('monthly_reel_items')) {
                $hasCoverCol = Schema::hasColumn('monthly_reel_items', 'cover_ready');
                $reelRows = MonthlyReelItem::query()
                    ->where('brand', $brandKey)
                    ->whereDate('scheduled_date', '>=', $todayStr)
                    ->whereDate('scheduled_date', '<=', $endStr)
                    ->orderBy('scheduled_date')
                    ->orderBy('id')
                    ->get();

                foreach ($reelRows as $r) {
                    $coverReady = $hasCoverCol ? (bool) ($r->cover_ready ?? false) : false;
                    $upcomingReels[] = [
                        'id' => (int) $r->id,
                        'scheduled_date' => $r->dateString(),
                        'topic' => (string) ($r->service_or_topic ?: 'Reel'),
                        'pillar' => (string) ($r->pillar ?? ''),
                        'status' => (string) ($r->status ?: MonthlyReelItem::STATUS_PENDING),
                        'cover_ready' => $coverReady,
                    ];
                }

                if ($hasCoverCol) {
                    $missingCoverRows = MonthlyReelItem::query()
                        ->where('brand', $brandKey)
                        ->where('cover_ready', false)
                        ->whereDate('scheduled_date', '<=', $endStr)
                        ->orderBy('scheduled_date')
                        ->limit(15)
                        ->get();

                    foreach ($missingCoverRows as $mr) {
                        $missingCoverReels[] = [
                            'id' => (int) $mr->id,
                            'scheduled_date' => $mr->dateString(),
                            'topic' => (string) ($mr->service_or_topic ?: 'Reel'),
                            'status' => (string) ($mr->status ?: MonthlyReelItem::STATUS_PENDING),
                        ];
                    }
                }
            }

            $upcomingStories = [];
            if (Schema::hasTable('monthly_story_days') && Schema::hasTable('monthly_story_slots')) {
                $storyDays = MonthlyStoryDay::query()
                    ->with('slots')
                    ->where('brand', $brandKey)
                    ->whereDate('scheduled_date', '>=', $todayStr)
                    ->whereDate('scheduled_date', '<=', $endStr)
                    ->orderBy('scheduled_date')
                    ->get();

                foreach ($storyDays as $sd) {
                    $slots = $sd->slots;
                    $pub = $slots->where('status', MonthlyStorySlot::STATUS_PUBLISHED)->count();
                    $upcomingStories[] = [
                        'scheduled_date' => $sd->scheduled_date ? Carbon::parse($sd->scheduled_date)->toDateString() : null,
                        'theme' => (string) ($sd->theme ?: 'Daily Stories'),
                        'total_slots' => $slots->count(),
                        'published_count' => $pub,
                        'remaining_count' => max(0, $slots->count() - $pub),
                    ];
                }
            }

            $totalUpcomingReels += count($upcomingReels);
            $totalMissingCovers += count($missingCoverReels);

            $brandsOut[$brandKey] = [
                'brand' => $brandKey,
                'brand_label' => ContentCalendarBrand::label($brandKey),
                'timezone' => $tz,
                'window' => ['from' => $todayStr, 'to' => $endStr],
                'execution_to_date' => [
                    'execution_pct' => $exec['execution_pct'] ?? null,
                    'status_label' => $exec['status_label'] ?? 'Scheduled',
                    'overdue_reels_count' => (int) ($exec['overdue_reels_count'] ?? 0),
                    'overdue_stories_count' => (int) ($exec['overdue_stories_count'] ?? 0),
                ],
                'upcoming_reels_count' => count($upcomingReels),
                'upcoming_reels' => array_slice($upcomingReels, 0, 15),
                'missing_covers_count' => count($missingCoverReels),
                'missing_cover_reels' => $missingCoverReels,
                'upcoming_story_days' => array_slice($upcomingStories, 0, 10),
            ];
        }

        $spoken = sprintf(
            'Upcoming %d-day Content Schedule: %d scheduled reels across %s, with %d reels still missing covers (red toggle).',
            $horizonDays,
            $totalUpcomingReels,
            count($targetBrands) === 1 ? ContentCalendarBrand::label($targetBrands[0]) : 'Salon & Rituals',
            $totalMissingCovers
        );

        return [
            'ok' => true,
            'as_of' => $now->format('D, j M Y · g:i A') . ' AST',
            'days' => $horizonDays,
            'brands' => $brandsOut,
            'spoken_summary' => $spoken,
        ];
    }

    /**
     * 16. TIER 2 — Individual Lead Queue Drill-Down (`overdue`, `due_today`, `unassigned_today`, `unscheduled`, `recent_meta_ads`).
     *
     * Matches `/leads` 1:1 and lets Live Voice inspect individual leads by agent plus MTD lost reasons.
     *
     * @return array<string, mixed>
     */
    public function readLeadQueueDetails(
        string $bucket = 'overdue',
        ?string $agentName = null,
        int $limit = 15,
        ?Carbon $nowQatar = null
    ): array {
        $now = $this->resolveNow($nowQatar);
        $todayStart = $now->copy()->startOfDay();
        $todayStr = $todayStart->toDateString();
        $monthStart = $now->copy()->startOfMonth()->startOfDay();
        $maxItems = max(1, min(25, $limit));

        $normBucket = strtolower(trim($bucket));
        if (! in_array($normBucket, ['overdue', 'due_today', 'unassigned_today', 'unscheduled', 'recent_meta_ads', 'lost', 'disqualified', 'all'], true)) {
            $normBucket = 'overdue';
        }

        $agentNeedle = strtolower(trim((string) ($agentName ?? '')));
        $queue = app(EaAutonomousFollowUpService::class)->inspectChatTeamLeadQueue($now);

        $items = [];
        $unscheduledCancelNoshowCount = 0;
        $lostReasonsMtd = [];

        if (Schema::hasTable('leads')) {
            $unscheduledQuery = Lead::query()
                ->with(['agent:id,name', 'customer:id,name'])
                ->whereHasCategory(['no_show', 'cancel'])
                ->whereNull('next_followup_date')
                ->open();
            $unscheduledCancelNoshowCount = (clone $unscheduledQuery)->count();

            $lostRows = Lead::query()
                ->where('needful_done', 'no')
                ->whereNotNull('lost_reason')
                ->where('lost_reason', '!=', '')
                ->where('updated_at', '>=', $monthStart)
                ->pluck('lost_reason');
            foreach ($lostRows as $reason) {
                $rKey = trim((string) $reason);
                if ($rKey !== '') {
                    $lostReasonsMtd[$rKey] = ($lostReasonsMtd[$rKey] ?? 0) + 1;
                }
            }
            arsort($lostReasonsMtd);

            $formatLead = static function (Lead $l, string $tag): array {
                $services = is_array($l->service_interest)
                    ? implode(', ', array_filter($l->service_interest))
                    : trim((string) ($l->service_interest ?? ''));

                return [
                    'id' => (int) $l->id,
                    'bucket' => $tag,
                    'client_name' => trim((string) ($l->customer?->name ?: 'Client')),
                    'agent' => trim((string) ($l->agent?->name ?: 'Unassigned')),
                    'branch' => (string) ($l->branch ?: 'unspecified'),
                    'source' => (string) ($l->source ?: 'WhatsApp'),
                    'category' => (string) ($l->category ?: 'inquiry'),
                    'service_interest' => $services !== '' ? Str::limit($services, 70) : 'Salon inquiry',
                    'status' => (string) ($l->needful_done ?: 'pending'),
                    'next_followup_date' => $l->next_followup_date ? Carbon::parse($l->next_followup_date)->toDateString() : null,
                    'remarks' => $l->customer_remarks ? Str::limit(trim((string) $l->customer_remarks), 120) : null,
                ];
            };

            $matchesAgent = static function (?string $name) use ($agentNeedle): bool {
                if ($agentNeedle === '') {
                    return true;
                }
                $resolved = strtolower(trim((string) ($name ?: 'unassigned')));

                return str_contains($resolved, $agentNeedle);
            };

            if (in_array($normBucket, ['overdue', 'all'], true)) {
                $ovRows = Lead::query()
                    ->with(['agent:id,name', 'customer:id,name'])
                    ->overdue($todayStart)
                    ->orderBy('next_followup_date')
                    ->orderBy('id')
                    ->limit(50)
                    ->get();
                foreach ($ovRows as $l) {
                    if ($matchesAgent($l->agent?->name) && count($items) < $maxItems) {
                        $items[] = $formatLead($l, 'overdue');
                    }
                }
            }

            if (in_array($normBucket, ['due_today', 'unassigned_today', 'all'], true)) {
                $dtQuery = Lead::query()
                    ->with(['agent:id,name', 'customer:id,name'])
                    ->whereNotNull('next_followup_date')
                    ->whereDate('next_followup_date', $todayStr)
                    ->open()
                    ->orderByRaw('CASE WHEN assigned_agent_id IS NULL THEN 0 ELSE 1 END ASC')
                    ->orderBy('id');
                if ($normBucket === 'unassigned_today') {
                    $dtQuery->whereNull('assigned_agent_id');
                }
                foreach ($dtQuery->limit(50)->get() as $l) {
                    if ($matchesAgent($l->agent?->name) && count($items) < $maxItems) {
                        $items[] = $formatLead($l, $l->assigned_agent_id === null ? 'unassigned_today' : 'due_today');
                    }
                }
            }

            if ($normBucket === 'unscheduled') {
                foreach ($unscheduledQuery->orderByDesc('created_at')->limit(50)->get() as $l) {
                    if ($matchesAgent($l->agent?->name) && count($items) < $maxItems) {
                        $items[] = $formatLead($l, 'unscheduled');
                    }
                }
            }

            if ($normBucket === 'lost') {
                $lostDetailRows = Lead::query()
                    ->with(['agent:id,name', 'customer:id,name'])
                    ->where(function ($q) {
                        $q->where('needful_done', 'no')
                            ->orWhere(function ($sub) {
                                $sub->whereNotNull('lost_reason')->where('lost_reason', '!=', '');
                            });
                    })
                    ->where('updated_at', '>=', $now->copy()->subDays(30)->startOfDay())
                    ->orderByDesc('updated_at')
                    ->limit(50)
                    ->get();
                foreach ($lostDetailRows as $l) {
                    if ($matchesAgent($l->agent?->name) && count($items) < $maxItems) {
                        $row = $formatLead($l, 'lost');
                        $row['lost_reason'] = trim((string) ($l->lost_reason ?: 'Unspecified'));
                        $items[] = $row;
                    }
                }
            }

            if ($normBucket === 'disqualified') {
                $disqDetailRows = Lead::query()
                    ->with(['agent:id,name', 'customer:id,name'])
                    ->where(function ($q) {
                        $q->where('inbound_qualification_status', Lead::INBOUND_QUAL_DISQUALIFIED)
                            ->orWhere(function ($sub) {
                                $sub->whereNotNull('disqualification_reason')->where('disqualification_reason', '!=', '');
                            });
                    })
                    ->where('updated_at', '>=', $now->copy()->subDays(30)->startOfDay())
                    ->orderByDesc('updated_at')
                    ->limit(50)
                    ->get();
                foreach ($disqDetailRows as $l) {
                    if ($matchesAgent($l->agent?->name) && count($items) < $maxItems) {
                        $row = $formatLead($l, 'disqualified');
                        $row['disqualification_reason'] = trim((string) ($l->disqualification_reason ?: 'Unspecified'));
                        $items[] = $row;
                    }
                }
            }
        }

        if ($normBucket === 'recent_meta_ads' && Schema::hasTable('ad_lead_entries')) {
            $metaCutoff = $now->copy()->subHours(EaAutonomousFollowUpService::META_ADS_RECENT_WINDOW_HOURS);
            $metaCutoffDateStr = $metaCutoff->toDateString();

            $metaRows = AdLeadEntry::query()
                ->with(['assignedAgent:id,name', 'lead:id,needful_done'])
                ->where(function ($q) {
                    $q->whereNull('branch')->orWhereNotIn('branch', array_keys(AdLeadEntry::BRANCHES));
                })
                ->where(function ($q) {
                    $q->whereNull('status')->orWhereIn('status', ['pending', 'follow_up', 'will_let_you_know']);
                })
                ->where(function ($q) use ($metaCutoff, $metaCutoffDateStr) {
                    $q->where('created_at', '>=', $metaCutoff)
                        ->orWhere(function ($sub) use ($metaCutoffDateStr) {
                            $sub->whereNull('created_at')->whereNotNull('date')->whereDate('date', '>=', $metaCutoffDateStr);
                        });
                })
                ->orderByDesc('created_at')
                ->limit(40)
                ->get()
                ->filter(fn (AdLeadEntry $e) => ! in_array($e->effectiveStatusKey(), ['booked', 'lost', 'contacted'], true));

            foreach ($metaRows as $entry) {
                $agName = trim((string) ($entry->assignedAgent?->name ?: 'Unassigned'));
                if ($agentNeedle !== '' && ! str_contains(strtolower($agName), $agentNeedle)) {
                    continue;
                }
                if (count($items) >= $maxItems) {
                    break;
                }
                $items[] = [
                    'id' => (int) $entry->id,
                    'bucket' => 'recent_meta_ads',
                    'client_name' => trim((string) ($entry->customer_name ?: 'Ad Lead')),
                    'agent' => $agName,
                    'branch' => 'unbooked',
                    'source' => 'Meta Ads',
                    'category' => (string) ($entry->category ?: 'Ad Campaign'),
                    'service_interest' => (string) ($entry->category ?: 'Ad Campaign'),
                    'status' => (string) ($entry->effectiveStatusKey() ?: 'pending'),
                    'next_followup_date' => $entry->follow_up_date ? $entry->follow_up_date->toDateString() : null,
                    'remarks' => $entry->remarks ? Str::limit(trim((string) $entry->remarks), 120) : null,
                ];
            }
        }

        $lostAndDisqInsights = $this->summarizeLostAndDisqualifiedLeads($now);

        $crmOverdue = (int) ($queue['crm_overdue'] ?? 0);
        $crmDueToday = (int) ($queue['crm_due_today'] ?? 0);
        $unassignedToday = (int) ($queue['unassigned_today'] ?? 0);
        $recentMetaAds = (int) ($queue['recent_meta_ads_uncontacted'] ?? 0);

        $lost7dCount = (int) ($lostAndDisqInsights['7d']['lost_count'] ?? 0);
        $topLost7d = $lostAndDisqInsights['7d']['top_lost_reason'] ?? null;
        $lostNote = $lost7dCount > 0
            ? sprintf(' Last 7d: %d lost leads%s.', $lost7dCount, $topLost7d ? " (top reason: {$topLost7d})" : '')
            : '';

        $spoken = $crmOverdue > 0
            ? sprintf(
                'Lead Queue (%s): showing %d leads. Live totals: %d overdue CRM leads, %d due today (%d unassigned), %d unscheduled cancel/no-show, plus %d uncontacted Meta Ads leads (last 48h).%s',
                $normBucket,
                count($items),
                $crmOverdue,
                $crmDueToday,
                $unassignedToday,
                $unscheduledCancelNoshowCount,
                $recentMetaAds,
                $lostNote
            )
            : sprintf(
                'Lead Queue (%s): showing %d leads. Live totals: %d due today (%d unassigned), %d unscheduled cancel/no-show, plus %d uncontacted Meta Ads leads (last 48h).%s',
                $normBucket,
                count($items),
                $crmDueToday,
                $unassignedToday,
                $unscheduledCancelNoshowCount,
                $recentMetaAds,
                $lostNote
            );

        return [
            'ok' => true,
            'as_of' => $now->format('D, j M Y · g:i A') . ' AST',
            'filters' => [
                'bucket' => $normBucket,
                'agent_name' => $agentNeedle !== '' ? $agentName : null,
            ],
            'queue_counts' => [
                'crm_overdue' => $crmOverdue,
                'crm_due_today' => $crmDueToday,
                'unassigned_today' => $unassignedToday,
                'crm_unassigned' => (int) ($queue['crm_unassigned'] ?? 0),
                'recent_meta_ads_uncontacted' => $recentMetaAds,
                'unscheduled_cancel_noshow' => $unscheduledCancelNoshowCount,
                'breakdown_text' => (string) ($queue['breakdown_text'] ?? ''),
            ],
            'matched_count' => count($items),
            'leads' => $items,
            'lost_reasons_mtd' => array_slice($lostReasonsMtd, 0, 6, true),
            'lost_and_disqualification_insights' => $lostAndDisqInsights,
            'spoken_summary' => $spoken,
        ];
    }

    /**
     * 17. TIER 3 — Expiring Documents & Licenses (`staff_documents` & `legal_documents`).
     *
     * Queries QIDs, passports, visas, health cards, CRs, commercial permits, and trade licenses
     * already expired or expiring within the next 30 / 60 days, grouped by branch/staff and document type.
     * Strictly read-only and never exposes salaries, PINs, or raw storage paths.
     *
     * @return array<string, mixed>
     */
    public function readExpiringDocuments(
        int $horizonDays = 60,
        string $scope = 'all',
        ?Carbon $nowQatar = null
    ): array {
        $now = $this->resolveNow($nowQatar);
        $today = $now->copy()->startOfDay();
        $todayStr = $today->toDateString();
        $horizon = max(7, min(180, $horizonDays));
        $cutoffDateStr = $today->copy()->addDays($horizon)->toDateString();

        $rawScope = strtolower(trim($scope));
        $scopeFilter = match (true) {
            str_contains($rawScope, 'wakrah') => 'al_wakrah',
            str_contains($rawScope, 'airport') => 'old_airport',
            in_array($rawScope, ['company', 'legal'], true) => 'company',
            $rawScope === 'staff' => 'staff',
            default => 'all',
        };

        $staffFlagged = [];
        $legalFlagged = [];
        $byBranch = [];
        $byDocType = [];

        $totals = [
            'expired_count' => 0,
            'expiring_30d_count' => 0,
            'expiring_31_60d_count' => 0,
            'expiring_beyond_60d_count' => 0,
            'total_flagged_count' => 0,
            'staff_flagged_count' => 0,
            'legal_flagged_count' => 0,
        ];

        $registerGrouping = static function (
            array &$byBranch,
            array &$byDocType,
            string $branchKey,
            string $branchLabel,
            string $docTypeLabel,
            string $bucket
        ): void {
            if (! isset($byBranch[$branchKey])) {
                $byBranch[$branchKey] = [
                    'scope' => $branchKey,
                    'label' => $branchLabel,
                    'expired' => 0,
                    'expiring_30d' => 0,
                    'expiring_31_60d' => 0,
                    'total_flagged' => 0,
                ];
            }
            $byBranch[$branchKey]['total_flagged']++;
            if (isset($byBranch[$branchKey][$bucket])) {
                $byBranch[$branchKey][$bucket]++;
            }

            if (! isset($byDocType[$docTypeLabel])) {
                $byDocType[$docTypeLabel] = [
                    'document_type' => $docTypeLabel,
                    'expired' => 0,
                    'expiring_30d' => 0,
                    'expiring_31_60d' => 0,
                    'total_flagged' => 0,
                ];
            }
            $byDocType[$docTypeLabel]['total_flagged']++;
            if (isset($byDocType[$docTypeLabel][$bucket])) {
                $byDocType[$docTypeLabel][$bucket]++;
            }
        };

        // 1. Staff Documents (`staff_documents`: QIDs, passports, visas, health cards, agreements)
        if ($scopeFilter !== 'company' && Schema::hasTable('staff_documents')) {
            $docs = StaffDocument::query()
                ->with('staff:id,name,branch,is_remote,end_date')
                ->whereNotNull('expiry_date')
                ->whereDate('expiry_date', '<=', $cutoffDateStr)
                ->orderBy('expiry_date')
                ->orderBy('id')
                ->get();

            foreach ($docs as $doc) {
                $staff = $doc->staff;
                if (! $staff) {
                    continue;
                }
                if (EaRosterAndKpiTelemetryService::isLegacyRetiredName((string) $staff->name)) {
                    continue;
                }
                if ($staff->end_date && Carbon::parse($staff->end_date, OpsAuditService::TIMEZONE)->lt($today)) {
                    continue;
                }

                $rawBranch = strtolower(trim((string) ($staff->branch ?? '')));
                $bKey = match (true) {
                    $staff->isRemote() => 'remote',
                    str_contains($rawBranch, 'wakrah') => 'al_wakrah',
                    str_contains($rawBranch, 'airport') => 'old_airport',
                    $rawBranch === 'both' => 'both_branches',
                    default => 'old_airport',
                };
                $bLabel = match ($bKey) {
                    'al_wakrah' => 'Al Wakrah Branch',
                    'old_airport' => 'Old Airport Branch',
                    'both_branches' => 'Both Branches',
                    default => 'Remote Team',
                };

                if (in_array($scopeFilter, ['old_airport', 'al_wakrah'], true) && $bKey !== $scopeFilter && $bKey !== 'both_branches') {
                    continue;
                }

                $status = $doc->expiryStatus($today);
                $days = (int) ($status['days_remaining'] ?? 0);
                if ($days > $horizon) {
                    continue;
                }

                $bucket = match (true) {
                    $days < 0 => 'expired',
                    $days <= 30 => 'expiring_30d',
                    $days <= 60 => 'expiring_31_60d',
                    default => 'expiring_beyond_60d',
                };

                $typeLabel = $doc->categoryLabel();

                $staffFlagged[] = [
                    'source' => 'staff_document',
                    'id' => (int) $doc->id,
                    'staff_id' => (int) $staff->id,
                    'staff_name' => (string) $staff->name,
                    'branch' => $bKey,
                    'branch_label' => $bLabel,
                    'category' => (string) ($doc->category ?: 'other'),
                    'document_type' => $typeLabel,
                    'title' => (string) ($doc->title ?: $typeLabel),
                    'expiry_date' => $doc->expiry_date ? $doc->expiry_date->toDateString() : null,
                    'days_remaining' => $days,
                    'bucket' => $bucket,
                    'status_label' => $days < 0 ? ('Expired ' . abs($days) . 'd ago') : ("Expires in {$days}d"),
                    'verification_status' => (string) ($doc->verification_status ?: StaffDocument::STATUS_VERIFIED),
                ];

                $totals['total_flagged_count']++;
                $totals['staff_flagged_count']++;
                $totals[$bucket . '_count']++;
                $registerGrouping($byBranch, $byDocType, $bKey, $bLabel, $typeLabel, $bucket);
            }
        }

        // 2. Legal Documents (`legal_documents`: CRs, Trade Licenses, Civil Defense, Permits, Leases)
        if ($scopeFilter !== 'staff' && Schema::hasTable('legal_documents')) {
            $legalDocs = LegalDocument::query()
                ->whereNotNull('expiry_date')
                ->whereDate('expiry_date', '<=', $cutoffDateStr)
                ->orderBy('expiry_date')
                ->orderBy('id')
                ->get();

            foreach ($legalDocs as $ld) {
                $lScope = strtolower(trim((string) ($ld->scope ?: 'company')));
                if ($lScope === 'wakrah') {
                    $lScope = 'al_wakrah';
                }
                if (in_array($scopeFilter, ['old_airport', 'al_wakrah', 'company'], true) && $lScope !== $scopeFilter) {
                    continue;
                }

                $status = $ld->expiryStatus($today);
                $days = (int) ($status['days_remaining'] ?? 0);
                if ($days > $horizon) {
                    continue;
                }

                $bucket = match (true) {
                    $days < 0 => 'expired',
                    $days <= 30 => 'expiring_30d',
                    $days <= 60 => 'expiring_31_60d',
                    default => 'expiring_beyond_60d',
                };

                $typeLabel = $ld->categoryLabel();
                $scopeLabel = $ld->scopeLabel();

                $legalFlagged[] = [
                    'source' => 'legal_document',
                    'id' => (int) $ld->id,
                    'scope' => $lScope,
                    'scope_label' => $scopeLabel,
                    'category' => (string) ($ld->category ?: 'other'),
                    'document_type' => $typeLabel,
                    'title' => (string) ($ld->title ?: $typeLabel),
                    'expiry_date' => $ld->expiry_date ? $ld->expiry_date->toDateString() : null,
                    'days_remaining' => $days,
                    'bucket' => $bucket,
                    'status_label' => $days < 0 ? ('Expired ' . abs($days) . 'd ago') : ("Expires in {$days}d"),
                    'notes' => $ld->notes ? Str::limit(trim((string) $ld->notes), 120) : null,
                ];

                $totals['total_flagged_count']++;
                $totals['legal_flagged_count']++;
                $totals[$bucket . '_count']++;
                $registerGrouping($byBranch, $byDocType, $lScope, $scopeLabel, $typeLabel, $bucket);
            }
        }

        usort($byDocType, static fn (array $a, array $b): int => ($b['total_flagged'] <=> $a['total_flagged']) ?: strcmp($a['document_type'], $b['document_type']));

        $spoken = $totals['total_flagged_count'] === 0
            ? "Compliance documents ({$horizon}d horizon): 0 expired or expiring staff documents or business licenses."
            : sprintf(
                'Compliance documents (%dd horizon): %d flagged (%d expired, %d expiring within 30d, %d expiring in 31–60d) — %d staff docs and %d legal/branch licenses. Legal & Compliance Owner: Shaukat Ansari.',
                $horizon,
                $totals['total_flagged_count'],
                $totals['expired_count'],
                $totals['expiring_30d_count'],
                $totals['expiring_31_60d_count'],
                $totals['staff_flagged_count'],
                $totals['legal_flagged_count']
            );

        return [
            'ok' => true,
            'as_of' => $now->format('D, j M Y · g:i A') . ' AST',
            'today' => $todayStr,
            'horizon_days' => $horizon,
            'scope_filter' => $scopeFilter,
            'compliance_owner' => 'Shaukat Ansari (Legal & Compliance)',
            'routing_note' => 'Route all expired or expiring staff documents (QIDs, passports, visas, health cards) and branch licenses/permits (Trade License/Baladiya, Civil Defense, CRs) strictly to Shaukat Ansari (Legal & Compliance) for PRO renewal. Notify branch managers (Ahana/Rhea) only for floor compliance — never assign Trade License or cross-branch PRO renewals to a branch manager.',
            'totals' => $totals,
            'by_branch' => array_values($byBranch),
            'by_document_type' => array_values($byDocType),
            'staff_documents' => array_slice($staffFlagged, 0, 25),
            'legal_documents' => array_slice($legalFlagged, 0, 25),
            'spoken_summary' => $spoken,
        ];
    }

    /**
     * 18. TIER 3 — Historical Monthly KPIs (with MoM Comparison) & Detailed QA Fail Reasons.
     *
     * Supports querying any past month (`YYYY-MM` or `'last_month'`) and surfaces exact
     * failure reasons/notes from `kpi_chat_evaluations` (Areeba & Zoya) and
     * `social_media_dm_spot_checks` (Minal) so Laleen EA explains WHY scores moved.
     *
     * @return array<string, mixed>
     */
    public function readHistoricalKpisAndQa(
        ?string $staffName = null,
        ?string $month = null,
        bool $comparePreviousMonth = true,
        ?Carbon $nowQatar = null
    ): array {
        $now = $this->resolveNow($nowQatar);
        $rosterSvc = app(EaRosterAndKpiTelemetryService::class);
        $resolved = $rosterSvc->resolveTargetMonth($month, $now);
        $targetMonth = $resolved['month'];
        $monthStart = $resolved['month_start'];
        $monthEnd = $resolved['month_end'];
        $isCurrentMonth = $resolved['is_current_month'];
        $prevMonth = $monthStart->copy()->subMonth()->format('Y-m');

        $currentData = $rosterSvc->buildStaffKpiResponse($staffName, $now, $targetMonth);
        $previousData = $comparePreviousMonth
            ? $rosterSvc->buildStaffKpiResponse($staffName, $now, $prevMonth)
            : null;

        $extractNumericScore = static function (array $kpi): ?float {
            foreach (['overall_score_pct', 'overall_score', 'score_pct', 'mtd_attainment_pct'] as $k) {
                if (isset($kpi[$k]) && is_numeric($kpi[$k])) {
                    return round((float) $kpi[$k], 1);
                }
            }

            return null;
        };

        $prevScoreByName = [];
        if ($previousData !== null) {
            foreach ((array) ($previousData['staff_kpis'] ?? []) as $pRow) {
                $pName = strtolower(trim((string) ($pRow['name'] ?? '')));
                if ($pName !== '') {
                    $prevScoreByName[$pName] = $extractNumericScore((array) ($pRow['kpi'] ?? []));
                }
            }
        }

        $momComparison = [];
        foreach ((array) ($currentData['staff_kpis'] ?? []) as $cRow) {
            $name = trim((string) ($cRow['name'] ?? ''));
            $currScore = $extractNumericScore((array) ($cRow['kpi'] ?? []));
            $prevScore = $prevScoreByName[strtolower($name)] ?? null;
            $delta = ($currScore !== null && $prevScore !== null) ? round($currScore - $prevScore, 1) : null;
            $momComparison[] = [
                'name' => $name,
                'role' => (string) ($cRow['role'] ?? ''),
                'branch' => (string) ($cRow['branch'] ?? ''),
                'target_month' => $targetMonth,
                'target_month_score' => $currScore,
                'previous_month' => $prevMonth,
                'previous_month_score' => $prevScore,
                'delta_pct' => $delta,
                'trend' => $delta === null ? 'n/a' : ($delta > 0.5 ? 'up' : ($delta < -0.5 ? 'down' : 'flat')),
            ];
        }

        $needle = strtolower(trim((string) ($staffName ?? '')));

        // 1. Chat QA Evaluation Fail Reasons & Notes (`kpi_chat_evaluations`)
        $chatQaEvaluations = [];
        $failedQuestionCounts = [];
        $chatPctSum = 0.0;
        $chatPctCount = 0;

        if (Schema::hasTable('kpi_chat_evaluations')) {
            $qaRows = KpiChatEvaluation::query()
                ->with(['agent:id,name', 'agents:id,name'])
                ->whereDate('evaluation_date', '>=', $monthStart->toDateString())
                ->whereDate('evaluation_date', '<=', $monthEnd->toDateString())
                ->orderByDesc('evaluation_date')
                ->orderByDesc('id')
                ->limit(40)
                ->get();

            foreach ($qaRows as $ev) {
                $agentNames = $ev->evaluatedAgentNames();
                $agentsLabel = $ev->formattedAgentsLabel();
                if ($needle !== '' && ! str_contains(strtolower($agentsLabel), $needle) && ! str_contains($needle, 'laden') && ! str_contains($needle, 'chat')) {
                    continue;
                }

                $answers = is_array($ev->answers) ? $ev->answers : [];
                $failedCriteria = [];
                foreach (KpiChatEvaluation::QUESTIONS as $qNum => $qMeta) {
                    $qKey = KpiChatEvaluation::answerKey($qNum);
                    if (! array_key_exists($qKey, $answers)) {
                        continue;
                    }
                    $ans = $answers[$qKey];
                    $passed = ($ans === 'pass' || $ans === true || $ans === 1 || $ans === '1');
                    if (! $passed) {
                        $label = (string) $qMeta['text'];
                        $failedCriteria[] = [
                            'question' => $label,
                            'weight' => (int) $qMeta['weight'],
                        ];
                        $failedQuestionCounts[$label] = ($failedQuestionCounts[$label] ?? 0) + 1;
                    }
                }

                $pct = round((float) ($ev->percentage ?? 0), 1);
                $chatPctSum += $pct;
                $chatPctCount++;

                if (count($chatQaEvaluations) < 12) {
                    $chatQaEvaluations[] = [
                        'id' => (int) $ev->id,
                        'evaluation_date' => $ev->evaluation_date ? $ev->evaluation_date->toDateString() : null,
                        'agents' => $agentNames,
                        'agents_label' => $agentsLabel,
                        'percentage' => $pct,
                        'passing' => $pct >= 85.0,
                        'failed_criteria_count' => count($failedCriteria),
                        'failed_criteria' => array_slice($failedCriteria, 0, 8),
                        'notes' => $ev->notes ? Str::limit(trim((string) $ev->notes), 180) : null,
                    ];
                }
            }
        }
        arsort($failedQuestionCounts);

        // 2. Social Media DM Spot-Check Fail Reasons & Notes (`social_media_dm_spot_checks`)
        $dmChecksList = [];
        $dmTotal = 0;
        $dmPassed = 0;
        $dmFailed = 0;
        $dmFailReasons = [
            'Failed <=15 min Reply SLA' => 0,
            'Failed 100% WhatsApp Routing' => 0,
        ];

        if (Schema::hasTable('social_media_dm_spot_checks')) {
            $dmRows = SocialMediaDmSpotCheck::query()
                ->with('specialist:id,name')
                ->where(function ($q) use ($targetMonth, $monthStart, $monthEnd) {
                    $q->where('month_key', $targetMonth)
                        ->orWhere(function ($sub) use ($monthStart, $monthEnd) {
                            $sub->whereDate('check_date', '>=', $monthStart->toDateString())
                                ->whereDate('check_date', '<=', $monthEnd->toDateString());
                        });
                })
                ->orderByDesc('check_date')
                ->orderByDesc('id')
                ->limit(30)
                ->get();

            foreach ($dmRows as $chk) {
                $specName = trim((string) ($chk->specialist?->name ?: 'Minal Abid Hussain'));
                if ($needle !== '' && ! str_contains(strtolower($specName), $needle) && ! str_contains($needle, 'minal') && ! str_contains($needle, 'social')) {
                    continue;
                }

                $dmTotal++;
                if ($chk->passed) {
                    $dmPassed++;
                } else {
                    $dmFailed++;
                }

                $reasons = [];
                if (! $chk->replied_within_15_min) {
                    $reasons[] = 'Failed <=15 min Reply SLA';
                    $dmFailReasons['Failed <=15 min Reply SLA']++;
                }
                if (! $chk->routed_to_whatsapp_100) {
                    $reasons[] = 'Failed 100% WhatsApp Routing';
                    $dmFailReasons['Failed 100% WhatsApp Routing']++;
                }

                if (count($dmChecksList) < 12) {
                    $dmChecksList[] = [
                        'id' => (int) $chk->id,
                        'check_date' => $chk->check_date ? $chk->check_date->toDateString() : null,
                        'specialist' => $specName,
                        'platforms' => $chk->normalizedPlatforms(),
                        'replied_within_15_min' => (bool) $chk->replied_within_15_min,
                        'routed_to_whatsapp_100' => (bool) $chk->routed_to_whatsapp_100,
                        'passed' => (bool) $chk->passed,
                        'fail_reasons' => $reasons,
                        'notes' => $chk->notes ? Str::limit(trim((string) $chk->notes), 180) : null,
                    ];
                }
            }
        }
        $dmFailReasons = array_filter($dmFailReasons, static fn (int $cnt): bool => $cnt > 0);
        arsort($dmFailReasons);

        $chatAvgPct = $chatPctCount > 0 ? round($chatPctSum / $chatPctCount, 1) : null;
        $dmPassRatePct = $dmTotal > 0 ? round(($dmPassed / $dmTotal) * 100, 1) : null;
        $topChatFail = array_key_first($failedQuestionCounts);

        $spoken = sprintf(
            'KPIs & QA History (%s%s): loaded %d staff scorecards%s. Chat QA: %d evals%s%s. Social DM Spot Checks: %d/%d passed%s.',
            $targetMonth,
            $isCurrentMonth ? ' MTD' : ' final',
            count($momComparison),
            $comparePreviousMonth ? " vs {$prevMonth}" : '',
            $chatPctCount,
            $chatAvgPct !== null ? " ({$chatAvgPct}% avg)" : '',
            $topChatFail ? "; top fail criterion: {$topChatFail}" : '',
            $dmPassed,
            $dmTotal,
            $dmPassRatePct !== null ? " ({$dmPassRatePct}%)" : ''
        );

        return [
            'ok' => true,
            'as_of' => $now->format('D, j M Y · g:i A') . ' AST',
            'month' => $targetMonth,
            'previous_month' => $prevMonth,
            'is_current_month' => $isCurrentMonth,
            'staff_filter' => $needle !== '' ? $staffName : null,
            'staff_kpis' => $currentData['staff_kpis'] ?? [],
            'mom_comparison' => $momComparison,
            'chat_qa_details' => [
                'evaluations_count' => $chatPctCount,
                'avg_percentage' => $chatAvgPct,
                'top_failed_questions' => array_slice($failedQuestionCounts, 0, 6, true),
                'recent_evaluations' => $chatQaEvaluations,
            ],
            'social_dm_spot_checks' => [
                'total_checks' => $dmTotal,
                'passed_checks' => $dmPassed,
                'failed_checks' => $dmFailed,
                'pass_rate_pct' => $dmPassRatePct,
                'fail_reasons_breakdown' => $dmFailReasons,
                'recent_checks' => $dmChecksList,
            ],
            'spoken_summary' => $spoken,
        ];
    }

    /**
     * 19. TIER 3 — Branch Evaluation Findings (`branch_evaluations`: scores, grades, weak sections & deductions).
     *
     * @return array<string, mixed>
     */
    public function readBranchEvaluationFindings(
        string $branch = 'all',
        int $limit = 6,
        ?Carbon $nowQatar = null
    ): array {
        $now = $this->resolveNow($nowQatar);
        $branchFilter = $this->normalizeBranchKey($branch);
        $maxRows = max(1, min(12, $limit));

        if (! Schema::hasTable('branch_evaluations')) {
            return [
                'ok' => true,
                'branch_filter' => $branchFilter,
                'evaluations_count' => 0,
                'by_branch' => [],
                'recent_evaluations' => [],
                'spoken_summary' => 'No branch evaluations recorded yet.',
            ];
        }

        $query = BranchEvaluation::query()
            ->orderByDesc('evaluation_date')
            ->orderByDesc('id');

        if ($branchFilter === 'wakrah') {
            $query->whereIn('branch', ['wakrah', 'al_wakrah', 'Al Wakrah']);
        } elseif ($branchFilter === 'old_airport') {
            $query->whereIn('branch', ['old_airport', 'Old Airport']);
        }

        $rows = $query->limit($maxRows)->get();
        $maxScore = BranchEvaluation::maxScore();

        $formatted = [];
        $byBranch = [];

        foreach ($rows as $ev) {
            $bKey = str_contains(strtolower((string) $ev->branch), 'wakrah') ? 'wakrah' : 'old_airport';
            $bLabel = $bKey === 'wakrah' ? 'Al Wakrah' : 'Old Airport';

            $weakSections = $ev->sectionResults()
                ->filter(fn (array $s) => (float) $s['percentage'] < 100.0)
                ->sortBy('percentage')
                ->take(4)
                ->map(static fn (array $s): array => [
                    'section' => (string) $s['title'],
                    'score' => (int) $s['score'],
                    'max' => (int) $s['max'],
                    'percentage' => (float) $s['percentage'],
                ])
                ->values()
                ->all();

            $failedFindings = $ev->questionResults()
                ->filter(fn (array $q) => $q['status'] === 'fail')
                ->take(8)
                ->map(static fn (array $q): array => [
                    'section' => (string) $q['section'],
                    'question' => (string) $q['question'],
                    'remark' => $q['remark'] ? Str::limit((string) $q['remark'], 140) : null,
                ])
                ->values()
                ->all();

            $pct = round((float) ($ev->percentage ?? 0), 1);
            $item = [
                'id' => (int) $ev->id,
                'branch' => $bKey,
                'branch_label' => $bLabel,
                'manager' => (string) ($ev->manager ?: ($bKey === 'wakrah' ? 'Rhea' : 'Ahana')),
                'evaluation_date' => $ev->evaluation_date ? $ev->evaluation_date->toDateString() : null,
                'total_score' => (int) ($ev->total_score ?? 0),
                'max_score' => $maxScore,
                'percentage' => $pct,
                'grade' => (string) ($ev->grade ?: BranchEvaluation::gradeFor($pct)),
                'action_plan' => $ev->action_plan ? Str::limit(trim((string) $ev->action_plan), 180) : null,
                'weak_sections' => $weakSections,
                'failed_findings_count' => $ev->questionResults()->where('status', 'fail')->count(),
                'failed_findings' => $failedFindings,
            ];

            $formatted[] = $item;
            if (! isset($byBranch[$bKey])) {
                $byBranch[$bKey] = [
                    'branch' => $bKey,
                    'branch_label' => $bLabel,
                    'latest_evaluation' => $item,
                    'recent_count' => 0,
                    '_pct_sum' => 0.0,
                ];
            }
            $byBranch[$bKey]['recent_count']++;
            $byBranch[$bKey]['_pct_sum'] += $pct;
        }

        foreach ($byBranch as $k => $bData) {
            $cnt = max(1, (int) $bData['recent_count']);
            $byBranch[$k]['avg_percentage'] = round($bData['_pct_sum'] / $cnt, 1);
            unset($byBranch[$k]['_pct_sum']);
        }

        $spoken = empty($formatted)
            ? 'No branch mystery-shopper evaluations have been logged yet.'
            : sprintf(
                'Branch evaluations: %d recent visits. Latest: %s (%s) scored %.1f%% (%s) with %d failed checklist findings.',
                count($formatted),
                $formatted[0]['branch_label'],
                $formatted[0]['evaluation_date'] ?? 'recent',
                $formatted[0]['percentage'],
                $formatted[0]['grade'],
                $formatted[0]['failed_findings_count']
            );

        return [
            'ok' => true,
            'as_of' => $now->format('D, j M Y · g:i A') . ' AST',
            'branch_filter' => $branchFilter,
            'evaluations_count' => count($formatted),
            'by_branch' => $byBranch,
            'recent_evaluations' => $formatted,
            'spoken_summary' => $spoken,
        ];
    }

    /**
     * 19b. Per-Branch Complaints (48h SLA + Open Ticket Age) & Weekly Monday Staff Evaluations.
     *
     * Strictly isolates Old Airport (Ahana) vs. Al Wakrah (Rhea) so branch manager KPI comparisons
     * never miss open complaints or conflate branches.
     *
     * @return array<string, mixed>
     */
    public function readBranchComplaintsAndEvals(
        string $branch = 'all',
        ?Carbon $nowQatar = null
    ): array {
        $now = $this->resolveNow($nowQatar);
        $norm = $this->normalizeBranchKey($branch);
        $targetBranches = in_array($norm, ['old_airport', 'wakrah'], true)
            ? [$norm]
            : ['old_airport', 'wakrah'];

        $monthStart = $now->copy()->startOfMonth()->startOfDay();
        $weekStart = $now->copy()->startOfWeek(Carbon::MONDAY)->startOfDay();
        $weekEnd = $now->copy()->endOfWeek(Carbon::SUNDAY)->endOfDay();
        $managers = app(EaRosterAndKpiTelemetryService::class)->activeBranchManagers($now);

        $branchesOut = [];
        $allOpenSummaries = [];
        $totalOpen = 0;

        foreach ($targetBranches as $bKey) {
            $branchLabel = $bKey === 'wakrah' ? 'Al Wakrah' : 'Old Airport';
            $managerName = $bKey === 'wakrah' ? ($managers['al_wakrah'] ?: 'Rhea') : ($managers['old_airport'] ?: 'Ahana');

            $openTickets = [];
            $oldestAgeHours = 0;
            $mtdCount = 0;
            $resolvedWithin48h = 0;
            $resolvedTotal = 0;

            if (Schema::hasTable('staff_complaints')) {
                $branchRows = StaffComplaint::query()
                    ->where(function ($q) use ($bKey) {
                        if ($bKey === 'wakrah') {
                            $q->where('branch', 'wakrah')->orWhere('branch', 'al_wakrah');
                        } else {
                            $q->where('branch', 'old_airport');
                        }
                    })
                    ->orderBy('created_at')
                    ->get();

                foreach ($branchRows as $c) {
                    $createdAst = $c->created_at ? $c->created_at->copy()->timezone(OpsAuditService::TIMEZONE) : $now->copy();
                    if ($createdAst->gte($monthStart)) {
                        $mtdCount++;
                    }
                    $isOpen = $c->resolved_at === null && $c->is_staff_mistake === null;
                    if ($isOpen) {
                        $ageHours = max(0, (int) round($createdAst->diffInMinutes($now) / 60));
                        $oldestAgeHours = max($oldestAgeHours, $ageHours);
                        $totalOpen++;

                        $ticket = [
                            'id' => (int) $c->id,
                            'reference' => (string) ($c->reference_number ?? ''),
                            'branch' => $branchLabel,
                            'customer_name' => (string) ($c->customer_name ?? 'Client'),
                            'category' => (string) ($c->category ?? 'General'),
                            'age_hours' => $ageHours,
                            'approaching_or_breached_48h_sla' => $ageHours >= 36,
                            'breached_48h_sla' => $ageHours > 48,
                            'what_happened' => Str::limit(trim((string) ($c->what_happened ?? $c->description ?? '')), 120),
                            'missing_manager_action' => trim((string) ($c->corrective_action ?? '')) === '' || trim((string) ($c->manager_feedback ?? '')) === '',
                        ];
                        $openTickets[] = $ticket;
                        $allOpenSummaries[] = $ticket;
                    } elseif ($c->resolved_at !== null && $createdAst->gte($monthStart)) {
                        $resolvedTotal++;
                        $resHours = max(0, (int) round($createdAst->diffInMinutes($c->resolved_at->copy()->timezone(OpsAuditService::TIMEZONE)) / 60));
                        if ($resHours <= 48) {
                            $resolvedWithin48h++;
                        }
                    }
                }
            }

            $openCount = count($openTickets);
            $hasSlaBreach = $oldestAgeHours > 48;
            $slaDenom = $resolvedTotal + $openCount;
            $slaPct = $slaDenom > 0
                ? round((($resolvedWithin48h + count(array_filter($openTickets, static fn (array $t) => ! $t['breached_48h_sla']))) / $slaDenom) * 100.0, 1)
                : 100.0;

            // Weekly Monday Staff Evaluations (branch salon staff only)
            $eligibleStaff = Schema::hasTable('staff')
                ? Staff::query()
                    ->where('branch', $bKey)
                    ->where('is_remote', false)
                    ->where(function ($q) {
                        $q->whereNull('status')->orWhere('status', 'active');
                    })
                    ->where('bookable', true)
                    ->get(['id', 'name'])
                : collect();

            $weekEvalRows = Schema::hasTable('kpi_staff_evaluations')
                ? KpiStaffEvaluation::query()
                    ->where('branch', $bKey)
                    ->whereBetween('evaluation_date', [$weekStart->toDateString(), $weekEnd->toDateString()])
                    ->get(['staff_id', 'overall_average'])
                : collect();

            $evaluatedIds = $weekEvalRows->pluck('staff_id')->filter()->unique()->all();
            $eligibleCount = $eligibleStaff->count();
            $completedCount = $eligibleCount > 0
                ? $eligibleStaff->whereIn('id', $evaluatedIds)->count()
                : $weekEvalRows->count();
            $evalCompletionPct = $eligibleCount > 0
                ? round(($completedCount / $eligibleCount) * 100.0, 1)
                : ($weekEvalRows->isNotEmpty() ? 100.0 : 0.0);

            $branchesOut[$bKey] = [
                'branch' => $bKey,
                'branch_label' => $branchLabel,
                'manager' => $managerName,
                'complaints' => [
                    'open_count' => $openCount,
                    'total_mtd_count' => $mtdCount,
                    'oldest_open_age_hours' => $oldestAgeHours,
                    'sla_target_hours' => 48,
                    'sla_pct' => $slaPct,
                    'sla_passing' => $openCount === 0 && ! $hasSlaBreach,
                    'open_tickets' => array_slice($openTickets, 0, 5),
                ],
                'weekly_staff_evaluations' => [
                    'week_of_monday' => $weekStart->toDateString(),
                    'expected_staff_count' => $eligibleCount,
                    'completed_count' => $completedCount,
                    'completion_pct' => $evalCompletionPct,
                    'missing_staff_names' => $eligibleStaff->whereNotIn('id', $evaluatedIds)->pluck('name')->values()->all(),
                ],
            ];
        }

        usort($allOpenSummaries, static fn (array $a, array $b): int => ($b['age_hours'] <=> $a['age_hours']));

        $spokenParts = [];
        foreach ($branchesOut as $b) {
            $spokenParts[] = sprintf(
                '%s (%s): %d open complaint(s) (oldest %dh vs 48h SLA), weekly evals %d/%d (%.0f%%)',
                $b['branch_label'],
                $b['manager'],
                $b['complaints']['open_count'],
                $b['complaints']['oldest_open_age_hours'],
                $b['weekly_staff_evaluations']['completed_count'],
                $b['weekly_staff_evaluations']['expected_staff_count'],
                $b['weekly_staff_evaluations']['completion_pct']
            );
        }

        return [
            'ok' => true,
            'as_of' => $now->format('D, j M Y · g:i A') . ' AST',
            'total_open_complaints' => $totalOpen,
            'branches' => $branchesOut,
            'oldest_open_complaints' => array_slice($allOpenSummaries, 0, 5),
            'spoken_summary' => implode(' · ', $spokenParts),
        ];
    }

    /**
     * 20. TIER 3 — Remote Chat Agent Shift Logs (`agent_shift_logs`: Areeba, Zoya, etc.).
     *
     * Verifies whether remote chat agents logged their shifts today and met the standard 7.5h (450m) shift.
     *
     * @return array<string, mixed>
     */
    public function readRemoteAgentShiftLogs(
        ?string $date = 'today',
        ?Carbon $nowQatar = null
    ): array {
        $now = $this->resolveNow($nowQatar);
        $targetDate = $this->resolveTargetDate($date, $now);
        $dateStr = $targetDate->toDateString();

        $expectedAgents = app(EaChainOfCommandResolver::class)->activeChatAgents($now);
        $logs = Schema::hasTable('agent_shift_logs')
            ? AgentShiftLog::query()
                ->with('agent:id,name')
                ->whereDate('date', $dateStr)
                ->orderBy('check_in_time')
                ->orderBy('id')
                ->get()
            : collect();

        $logsByUserId = $logs->groupBy('user_id');
        $seenUserIds = [];

        $agentsOut = [];
        $loggedCount = 0;
        $fullShiftCount = 0;
        $shortShiftCount = 0;
        $inProgressCount = 0;
        $missingNames = [];

        $buildAgentEntry = static function (int $userId, string $name, Collection $userLogs) use ($now, &$loggedCount, &$fullShiftCount, &$shortShiftCount, &$inProgressCount, &$missingNames): array {
            if ($userLogs->isEmpty()) {
                $missingNames[] = $name;

                return [
                    'user_id' => $userId,
                    'agent_name' => $name,
                    'logged_today' => false,
                    'hours_status' => 'not_logged',
                    'shifts_count' => 0,
                    'total_worked_minutes' => 0,
                    'total_worked_formatted' => null,
                    'shifts' => [],
                ];
            }

            $loggedCount++;
            $totalWorkedMin = 0;
            $hasOpenShift = false;
            $shiftRows = [];

            foreach ($userLogs as $log) {
                $workedMin = $log->workedMinutes();
                $status = $log->hoursStatus();
                if ($workedMin !== null) {
                    $totalWorkedMin += $workedMin;
                } elseif (! empty($log->check_in_time) && empty($log->check_out_time)) {
                    $hasOpenShift = true;
                    $status = 'in_progress';
                }

                $shiftRows[] = [
                    'id' => (int) $log->id,
                    'shift' => (string) ($log->shift ?: 'morning'),
                    'shift_label' => AgentShiftLog::SHIFTS[$log->shift] ?? ucfirst((string) $log->shift),
                    'check_in_time' => $log->check_in_time ? substr((string) $log->check_in_time, 0, 5) : null,
                    'check_out_time' => $log->check_out_time ? substr((string) $log->check_out_time, 0, 5) : null,
                    'worked_minutes' => $workedMin,
                    'worked_formatted' => $log->workedHoursFormatted(),
                    'elapsed_minutes' => $log->elapsedMinutes($now),
                    'hours_status' => $status ?? 'in_progress',
                ];
            }

            if ($hasOpenShift && $totalWorkedMin === 0) {
                $overallStatus = 'in_progress';
                $inProgressCount++;
            } elseif ($totalWorkedMin >= AgentShiftLog::STANDARD_SHIFT_MINUTES) {
                $overallStatus = 'full';
                $fullShiftCount++;
            } else {
                $overallStatus = 'short';
                $shortShiftCount++;
            }

            return [
                'user_id' => $userId,
                'agent_name' => $name,
                'logged_today' => true,
                'hours_status' => $overallStatus,
                'shifts_count' => count($shiftRows),
                'total_worked_minutes' => $totalWorkedMin,
                'total_worked_formatted' => $totalWorkedMin > 0 ? AgentShiftLog::formatDurationMinutes($totalWorkedMin) : null,
                'shifts' => $shiftRows,
            ];
        };

        foreach ($expectedAgents as $agent) {
            $uid = (int) $agent->id;
            $seenUserIds[$uid] = true;
            $agentsOut[] = $buildAgentEntry($uid, trim((string) $agent->name), $logsByUserId->get($uid, collect()));
        }

        // Include any additional user who logged an AgentShiftLog today even if not in activeChatAgents()
        foreach ($logsByUserId as $uid => $userLogs) {
            $intUid = (int) $uid;
            if (isset($seenUserIds[$intUid])) {
                continue;
            }
            $uName = trim((string) ($userLogs->first()?->agent?->name ?: "Agent #{$intUid}"));
            if (EaRosterAndKpiTelemetryService::isLegacyRetiredName($uName)) {
                continue;
            }
            $agentsOut[] = $buildAgentEntry($intUid, $uName, $userLogs);
        }

        return [
            'date' => $dateStr,
            'standard_shift_minutes' => AgentShiftLog::STANDARD_SHIFT_MINUTES,
            'expected_agents_count' => count($agentsOut),
            'logged_count' => $loggedCount,
            'full_shift_count' => $fullShiftCount,
            'short_shift_count' => $shortShiftCount,
            'in_progress_count' => $inProgressCount,
            'missing_shift_log_count' => count($missingNames),
            'missing_agent_names' => $missingNames,
            'agents' => $agentsOut,
        ];
    }

    /**
     * Compute `lost_reason` and `disqualification_reason` breakdowns across `today`, `7d`, and `30d`.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function summarizeLostAndDisqualifiedLeads(Carbon $now): array
    {
        $windows = [
            'today' => $now->copy()->startOfDay(),
            '7d' => $now->copy()->subDays(6)->startOfDay(),
            '30d' => $now->copy()->subDays(29)->startOfDay(),
        ];

        $emptyWindow = static fn (): array => [
            'lost_count' => 0,
            'top_lost_reason' => null,
            'lost_reasons' => [],
            'disqualified_count' => 0,
            'top_disqualification_reason' => null,
            'disqualification_reasons' => [],
        ];

        $out = [
            'today' => $emptyWindow(),
            '7d' => $emptyWindow(),
            '30d' => $emptyWindow(),
        ];

        if (! Schema::hasTable('leads')) {
            return $out;
        }

        $hasDisqCol = Schema::hasColumn('leads', 'disqualification_reason');
        $hasLostCol = Schema::hasColumn('leads', 'lost_reason');
        $since30d = $windows['30d'];

        $cols = ['id', 'needful_done', 'inbound_qualification_status', 'created_at', 'updated_at'];
        if ($hasLostCol) {
            $cols[] = 'lost_reason';
        }
        if ($hasDisqCol) {
            $cols[] = 'disqualification_reason';
        }

        $rows = Lead::query()
            ->where(function ($q) use ($hasLostCol, $hasDisqCol) {
                $q->where('needful_done', 'no')
                    ->orWhere('inbound_qualification_status', Lead::INBOUND_QUAL_DISQUALIFIED);
                if ($hasLostCol) {
                    $q->orWhere(function ($sub) {
                        $sub->whereNotNull('lost_reason')->where('lost_reason', '!=', '');
                    });
                }
                if ($hasDisqCol) {
                    $q->orWhere(function ($sub) {
                        $sub->whereNotNull('disqualification_reason')->where('disqualification_reason', '!=', '');
                    });
                }
            })
            ->where(function ($q) use ($since30d) {
                $q->where('updated_at', '>=', $since30d)
                    ->orWhere('created_at', '>=', $since30d);
            })
            ->get($cols);

        foreach ($rows as $lead) {
            $ts = $lead->updated_at
                ? $lead->updated_at->copy()->timezone(OpsAuditService::TIMEZONE)
                : ($lead->created_at ? $lead->created_at->copy()->timezone(OpsAuditService::TIMEZONE) : null);

            if (! $ts) {
                continue;
            }

            $lostReasonRaw = $hasLostCol ? trim((string) ($lead->lost_reason ?? '')) : '';
            $isLost = ($lead->needful_done === 'no') || $lostReasonRaw !== '';
            $lostLabel = $lostReasonRaw !== '' ? $lostReasonRaw : 'Unspecified';

            $disqReasonRaw = $hasDisqCol ? trim((string) ($lead->disqualification_reason ?? '')) : '';
            $isDisq = ($lead->inbound_qualification_status === Lead::INBOUND_QUAL_DISQUALIFIED) || $disqReasonRaw !== '';
            $disqLabel = $disqReasonRaw !== '' ? $disqReasonRaw : 'Unspecified';

            foreach ($windows as $wKey => $startBound) {
                if ($ts->lt($startBound)) {
                    continue;
                }
                if ($isLost) {
                    $out[$wKey]['lost_count']++;
                    $out[$wKey]['lost_reasons'][$lostLabel] = ($out[$wKey]['lost_reasons'][$lostLabel] ?? 0) + 1;
                }
                if ($isDisq) {
                    $out[$wKey]['disqualified_count']++;
                    $out[$wKey]['disqualification_reasons'][$disqLabel] = ($out[$wKey]['disqualification_reasons'][$disqLabel] ?? 0) + 1;
                }
            }
        }

        foreach (array_keys($out) as $wKey) {
            arsort($out[$wKey]['lost_reasons']);
            arsort($out[$wKey]['disqualification_reasons']);
            $out[$wKey]['lost_reasons'] = array_slice($out[$wKey]['lost_reasons'], 0, 8, true);
            $out[$wKey]['disqualification_reasons'] = array_slice($out[$wKey]['disqualification_reasons'], 0, 8, true);
            $out[$wKey]['top_lost_reason'] = array_key_first($out[$wKey]['lost_reasons']);
            $out[$wKey]['top_disqualification_reason'] = array_key_first($out[$wKey]['disqualification_reasons']);
        }

        return $out;
    }

    /**
     * Compact digest across core operational modules suitable for embedding inside Live Voice / Command Center snapshots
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
        $expiringDocs = $this->readExpiringDocuments(60, 'all', $now);
        $financeEod = $this->readFinanceAndEod('all', 'today', $now);
        $attendance = $this->readDailyAttendanceAndUpsells('today', 'all', $now);

        $opHours = OpsAuditService::operatingHoursContext($now);

        return [
            'operating_hours' => [
                'current_time_ast' => $opHours['current_time_ast'],
                'operating_hours' => $opHours['operating_hours'],
                'window_state' => $opHours['window_state'],
                'is_pre_opening' => $opHours['is_pre_opening'],
                'eod_pos_focus_label' => $opHours['eod_pos_focus_label'],
                'eod_pos_focus_date' => $opHours['eod_pos_focus_date'],
            ],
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
                'imported_campaigns_spent_qar' => $ads['imported_campaign_metrics']['total_spent_qar'] ?? 0.0,
            ],
            'finance_and_eod' => [
                'today_net_sales_qar' => $financeEod['totals']['today_net_sales_qar'] ?? 0.0,
                'mtd_net_sales_qar' => $financeEod['totals']['mtd_net_sales_qar'] ?? 0.0,
                'mtd_expenses_qar' => $financeEod['totals']['mtd_expenses_qar'] ?? 0.0,
                'mtd_net_profit_qar' => $financeEod['totals']['mtd_net_profit_qar'] ?? 0.0,
                'eod_shortages_7d' => $financeEod['blind_eod']['shortage_count_7d'] ?? 0,
                'eod_missing_yesterday' => $financeEod['blind_eod']['missing_yesterday_branches'] ?? [],
                'yesterday_unpaid_pos_count' => $financeEod['yesterday_pos_gap']['unpaid_count'] ?? 0,
                'yesterday_unpaid_pos_qar' => $financeEod['yesterday_pos_gap']['unpaid_revenue_qar'] ?? 0.0,
            ],
            'attendance_today' => [
                'pre_opening_checkins_normal' => $opHours['is_pre_opening'],
                'present_on_time' => $attendance['attendance_totals']['present_on_time_count'] ?? 0,
                'late' => $attendance['attendance_totals']['late_count'] ?? 0,
                'absent' => $attendance['attendance_totals']['absent_count'] ?? 0,
                'remote_agents_logged' => $attendance['remote_agent_shift_logs']['logged_count'] ?? 0,
                'remote_agents_expected' => $attendance['remote_agent_shift_logs']['expected_agents_count'] ?? 0,
            ],
            'branch_stock_alerts' => [
                'out_of_stock_count' => $stock['totals']['out_of_stock_count'] ?? 0,
                'low_stock_count' => $stock['totals']['low_stock_count'] ?? 0,
                'retail_shrinkage_count' => $stock['totals']['retail_shrinkage_count'] ?? 0,
                'negative_usage_count' => $stock['totals']['negative_usage_count'] ?? 0,
                'pending_approval_sheets_count' => $stock['totals']['pending_approval_sheets_count'] ?? 0,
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
            'expiring_documents' => [
                'expired_count' => $expiringDocs['totals']['expired_count'] ?? 0,
                'expiring_30d_count' => $expiringDocs['totals']['expiring_30d_count'] ?? 0,
                'expiring_31_60d_count' => $expiringDocs['totals']['expiring_31_60d_count'] ?? 0,
                'staff_flagged_count' => $expiringDocs['totals']['staff_flagged_count'] ?? 0,
                'legal_flagged_count' => $expiringDocs['totals']['legal_flagged_count'] ?? 0,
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
