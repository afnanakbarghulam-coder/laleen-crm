<?php

namespace App\Services;

use App\Models\AdLeadEntry;
use App\Models\AiEaNudge;
use App\Models\Appointment;
use App\Models\BranchEvaluation;
use App\Models\DailyBranchClose;
use App\Models\EaManagementThread;
use App\Models\KpiStaffEvaluation;
use App\Models\Lead;
use App\Models\MonthlyOffer;
use App\Models\MonthlyReelItem;
use App\Models\MonthlyStoryDay;
use App\Models\MonthlyStorySlot;
use App\Services\Ea\EaAutonomousFollowUpService;
use App\Services\Ea\EaLiveCrmReadService;
use App\Services\Ea\EaRosterAndKpiTelemetryService;
use App\Support\ContentCalendarBrand;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * 100% Read-Only Live Operations Audit Service for @Laleen_bot (AI Chief of Staff).
 *
 * Queries ONLY actual existing Laleen-CRM tables/columns and strictly excludes
 * all sensitive staff payroll, compensation, and contract PIN data.
 */
class OpsAuditService
{
    public const TIMEZONE = 'Asia/Qatar';

    public const SALON_OPEN_HOUR_AST = 10;

    public const SALON_CLOSE_HOUR_AST = 22;

    /**
     * Authoritative Qatar operating-hours state (`10:00 AM – 10:00 PM AST`).
     * Before 10:00 AM AST (`pre_opening`), salons are closed so today's 0 QAR POS / 0 check-ins
     * must NEVER be flagged as a front-desk failure; POS/EOD scrutiny pivots to yesterday.
     *
     * @return array<string, mixed>
     */
    public static function operatingHoursContext(?Carbon $asOfQatar = null): array
    {
        $now = ($asOfQatar ? $asOfQatar->copy()->timezone(self::TIMEZONE) : now(self::TIMEZONE));
        $todayStr = $now->toDateString();
        $yesterdayStr = $now->copy()->subDay()->toDateString();

        $isPreOpening = $now->hour < self::SALON_OPEN_HOUR_AST;
        $isAfterHours = $now->hour >= self::SALON_CLOSE_HOUR_AST;
        $isOpen = ! $isPreOpening && ! $isAfterHours;
        $windowState = $isPreOpening ? 'pre_opening' : ($isAfterHours ? 'after_hours' : 'open');

        $guidance = match ($windowState) {
            'pre_opening' => 'Salons are currently CLOSED (open 10:00 AM – 10:00 PM AST). NEVER flag 0 QAR POS revenue today, 0 paid checkouts today, or missing staff check-ins today as a front-desk failure. Pivot POS/EOD scrutiny to YESTERDAY\'S unclosed Blind EOD, YESTERDAY\'S unpaid POS gap, and overnight lead/offer/legal backlogs.',
            'after_hours' => 'Salons are PAST closing time (10:00 PM AST). Verify tonight\'s same-night Blind EOD Close and zero unpaid POS checkouts before setting any new urgent deadlines to tomorrow morning (10:00 AM AST).',
            default => 'Salons are OPEN (10:00 AM – 10:00 PM AST). Monitor live today bookings, POS paid checkout discipline, staff check-ins, and active lead queues.',
        };

        return [
            'timezone' => self::TIMEZONE,
            'current_time_ast' => $now->format('g:i A') . ' AST',
            'current_time_24h' => $now->format('H:i') . ' AST',
            'date' => $todayStr,
            'yesterday_date' => $yesterdayStr,
            'operating_hours' => '10:00 AM – 10:00 PM AST',
            'open_hour_ast' => self::SALON_OPEN_HOUR_AST,
            'close_hour_ast' => self::SALON_CLOSE_HOUR_AST,
            'window_state' => $windowState,
            'is_pre_opening' => $isPreOpening,
            'is_open' => $isOpen,
            'is_after_hours' => $isAfterHours,
            'eod_pos_focus_date' => $isPreOpening ? $yesterdayStr : $todayStr,
            'eod_pos_focus_label' => $isPreOpening ? 'yesterday' : 'today',
            'guidance' => $guidance,
        ];
    }

    /**
     * Execute a full real-time CRM audit across all 4 remote-operations pillars.
     *
     * @return array<string, mixed>
     */
    public function runFullAudit(?Carbon $asOfQatar = null): array
    {
        $now = ($asOfQatar ? $asOfQatar->copy()->timezone(self::TIMEZONE) : now(self::TIMEZONE));
        $today = $now->copy()->startOfDay();
        $opHours = self::operatingHoursContext($now);

        return [
            'meta' => [
                'generated_at' => $now->toIso8601String(),
                'date' => $today->toDateString(),
                'date_label' => $today->format('D, j M Y'),
                'time_label' => $now->format('g:i A') . ' AST',
                'timezone' => self::TIMEZONE,
                'operating_hours' => $opHours,
            ],
            'team_roster' => app(EaRosterAndKpiTelemetryService::class)->compactRosterSnapshot($now),
            'ops_tracker' => $this->auditOpsTracker($now),
            'chat_leads' => $this->auditChatLeadsAndBookings($now),
            'content_and_offers' => $this->auditContentAndPaidAdsAlignment($now),
            'branch_and_kpi_pipeline' => $this->auditBranchAndKpiPipeline($now),
            'nudge_activity_today' => $this->auditTodayNudges($today),
        ];
    }

    /**
     * Pillar 1: EA Management Inbox Accountability Threads (`ea_management_threads`).
     * Legacy Ops Tracker (`ops_action_items`) is retired; all operational items live strictly here.
     *
     * @return array<string, mixed>
     */
    public function auditOpsTracker(Carbon $nowQatar): array
    {
        if (! Schema::hasTable('ea_management_threads')) {
            return [
                'open_count' => 0,
                'overdue_count' => 0,
                'escalated_count' => 0,
                'stalled_24h_count' => 0,
                'missing_remarks_count' => 0,
                'completed_today_count' => 0,
                'overdue_items' => [],
                'stalled_items' => [],
                'missing_remark_items' => [],
                'open_items_by_scope' => [],
            ];
        }

        $todayStr = $nowQatar->toDateString();
        $staleCutoff = $nowQatar->copy()->subHours(24);

        $openThreads = EaManagementThread::query()
            ->production()
            ->where('status', '!=', EaManagementThread::STATUS_RESOLVED)
            ->with('staffUser:id,name')
            ->inboxOrdered()
            ->get();

        $overdueItems = [];
        $stalledItems = [];
        $openByCategory = [];
        $escalatedCount = 0;

        foreach ($openThreads as $thread) {
            $category = (string) ($thread->category ?: EaManagementThread::CATEGORY_OPS_TASK);
            $categoryLabel = EaManagementThread::CATEGORIES[$category] ?? $category;
            $openByCategory[$categoryLabel] = ($openByCategory[$categoryLabel] ?? 0) + 1;

            if ($thread->status === EaManagementThread::STATUS_ESCALATED) {
                $escalatedCount++;
            }

            $dueAt = $thread->due_at ? $thread->due_at->copy()->timezone(self::TIMEZONE) : null;
            $isOverdue = $thread->status === EaManagementThread::STATUS_ESCALATED
                || ($dueAt !== null && $dueAt->lte($nowQatar));
            $hoursOverdue = ($dueAt !== null && $dueAt->lte($nowQatar))
                ? max(1, (int) floor($dueAt->diffInMinutes($nowQatar) / 60))
                : 0;

            $staffName = trim((string) ($thread->staffUser?->name ?? '')) ?: 'Unassigned';

            $summary = [
                'id' => (int) $thread->id,
                'title' => (string) $thread->title,
                'scope' => $categoryLabel,
                'category' => $category,
                'status' => (string) $thread->status,
                'priority' => (string) ($thread->priority ?: EaManagementThread::PRIORITY_NORMAL),
                'assigned_names' => [$staffName],
                'assigned_user_ids' => $thread->staff_user_id ? [(int) $thread->staff_user_id] : [],
                'due_at' => $dueAt ? $dueAt->format('d M, g:i A') : 'Unscheduled',
                'hours_overdue' => $hoursOverdue,
                'hours_since_update' => $thread->updated_at ? (int) floor($thread->updated_at->diffInMinutes($nowQatar) / 60) : 0,
                'topic_key' => $this->resolveTopicKeyForOpsScope($categoryLabel),
            ];

            if ($isOverdue) {
                $overdueItems[] = $summary;
            }

            if ($thread->updated_at && $thread->updated_at->lte($staleCutoff)) {
                $stalledItems[] = $summary;
            }
        }

        $completedTodayCount = EaManagementThread::query()
            ->production()
            ->where('status', EaManagementThread::STATUS_RESOLVED)
            ->whereDate('updated_at', $todayStr)
            ->count();

        return [
            'open_count' => $openThreads->count(),
            'overdue_count' => count($overdueItems),
            'escalated_count' => $escalatedCount,
            'stalled_24h_count' => count($stalledItems),
            'missing_remarks_count' => 0,
            'completed_today_count' => $completedTodayCount,
            'overdue_items' => array_slice($overdueItems, 0, 15),
            'stalled_items' => array_slice($stalledItems, 0, 15),
            'missing_remark_items' => [],
            'open_items_by_scope' => $openByCategory,
        ];
    }

    /**
     * Pillar 2: Chat & Lead Follow-Ups (`leads` + unscheduled `appointments`).
     *
     * @return array<string, mixed>
     */
    public function auditChatLeadsAndBookings(Carbon $nowQatar): array
    {
        $todayStr = $nowQatar->toDateString();
        $staleCutoff = $nowQatar->copy()->subHours(24);

        // Single source of truth: exact 1:1 parity with Lead Management (`/leads`) + 48h separated Meta Ads
        $queue = app(EaAutonomousFollowUpService::class)->inspectChatTeamLeadQueue($nowQatar);
        $crmOverdue = (int) ($queue['crm_overdue'] ?? 0);
        $crmDueToday = (int) ($queue['crm_due_today'] ?? 0);
        $unassignedToday = (int) ($queue['unassigned_today'] ?? 0);
        $crmUnassigned = (int) ($queue['crm_unassigned'] ?? 0);
        $recentMetaAds = (int) ($queue['recent_meta_ads_uncontacted'] ?? 0);

        $dueTodayCount = $crmDueToday;
        $overdueCount = $crmOverdue;
        $stalledCount = 0;
        $unassignedOpenCount = $crmUnassigned;
        $bookedTodayCount = 0;
        $byAgent = [];
        $dueTodaySample = [];
        $stalledSample = [];

        if (Schema::hasTable('leads')) {
            $dueTodayLeads = Lead::query()
                ->with(['agent:id,name', 'customer:id,name'])
                ->whereNotNull('next_followup_date')
                ->whereDate('next_followup_date', $todayStr)
                ->open()
                ->orderBy('id')
                ->get();

            $overdueLeads = Lead::query()
                ->with(['agent:id,name', 'customer:id,name'])
                ->overdue($nowQatar->copy()->startOfDay())
                ->orderBy('next_followup_date')
                ->get();

            $stalledLeads = Lead::query()
                ->with(['agent:id,name', 'customer:id,name'])
                ->open()
                ->where('updated_at', '<=', $staleCutoff)
                ->orderBy('updated_at')
                ->limit(100)
                ->get();

            $bookedTodayCount = Lead::query()
                ->where('needful_done', 'booked')
                ->whereDate('updated_at', $todayStr)
                ->count();

            $dueTodayCount = $crmDueToday;
            $overdueCount = $crmOverdue;
            $stalledCount = $stalledLeads->count();

            $touchAgent = static function (array &$bucket, ?string $agentName): string {
                $key = trim((string) ($agentName ?: 'Unassigned'));
                if (! isset($bucket[$key])) {
                    $bucket[$key] = [
                        'agent' => $key,
                        'due_today' => 0,
                        'overdue' => 0,
                        'stalled_24h' => 0,
                    ];
                }

                return $key;
            };

            foreach ($dueTodayLeads as $lead) {
                $k = $touchAgent($byAgent, $lead->agent?->name);
                $byAgent[$k]['due_today']++;
                if (count($dueTodaySample) < 10) {
                    $dueTodaySample[] = [
                        'id' => (int) $lead->id,
                        'client' => (string) ($lead->customer?->name ?: $lead->phone ?: 'Client'),
                        'agent' => $k,
                        'branch' => (string) ($lead->branch ?: 'unspecified'),
                        'category' => (string) ($lead->category ?: 'inquiry'),
                        'status' => (string) ($lead->needful_done ?: 'pending'),
                    ];
                }
            }

            foreach ($overdueLeads as $lead) {
                $k = $touchAgent($byAgent, $lead->agent?->name);
                $byAgent[$k]['overdue']++;
                if (count($stalledSample) < 10) {
                    $stalledSample[] = [
                        'id' => (int) $lead->id,
                        'client' => (string) ($lead->customer?->name ?: $lead->phone ?: 'Client'),
                        'agent' => $k,
                        'followup_date' => $lead->next_followup_date ? Carbon::parse($lead->next_followup_date)->toDateString() : null,
                        'category' => (string) ($lead->category ?: 'inquiry'),
                    ];
                }
            }

            foreach ($stalledLeads as $lead) {
                $k = $touchAgent($byAgent, $lead->agent?->name);
                $byAgent[$k]['stalled_24h']++;
            }
        }

        $unscheduledBookings = [];
        if (Schema::hasTable('appointments')) {
            $unschedRows = Appointment::query()
                ->whereNotIn('status', ['cancelled', 'no_show', 'completed', 'paid'])
                ->where(function ($q) {
                    $q->whereNull('start_time')
                        ->orWhereNull('appointment_datetime');
                })
                ->orderBy('booking_date')
                ->orderBy('id')
                ->limit(15)
                ->get(['id', 'customer_name', 'branch', 'booking_date', 'service_name', 'status']);

            foreach ($unschedRows as $ap) {
                $unscheduledBookings[] = [
                    'id' => (int) $ap->id,
                    'client' => (string) ($ap->customer_name ?: 'Client'),
                    'branch' => (string) ($ap->branch ?: 'unspecified'),
                    'booking_date' => $ap->booking_date ? substr((string) $ap->booking_date, 0, 10) : null,
                    'service' => Str::limit((string) ($ap->service_name ?: 'Service'), 60),
                    'status' => (string) ($ap->status ?: 'pending'),
                ];
            }
        }

        return [
            'crm_overdue' => $crmOverdue,
            'crm_due_today' => $crmDueToday,
            'unassigned_today' => $unassignedToday,
            'crm_unassigned' => $crmUnassigned,
            'recent_meta_ads_uncontacted' => $recentMetaAds,
            'meta_ads_window_hours' => EaAutonomousFollowUpService::META_ADS_RECENT_WINDOW_HOURS,
            'breakdown_text' => (string) ($queue['breakdown_text'] ?? ''),
            'due_today_count' => $dueTodayCount,
            'overdue_count' => $overdueCount,
            'stalled_24h_count' => $stalledCount,
            'unassigned_open_leads_count' => $unassignedOpenCount,
            'booked_today_count' => $bookedTodayCount,
            'unscheduled_bookings_count' => count($unscheduledBookings),
            'by_agent' => array_values($byAgent),
            'due_today_sample' => $dueTodaySample,
            'stalled_leads_sample' => $stalledSample,
            'unscheduled_bookings' => $unscheduledBookings,
        ];
    }

    /**
     * Pillar 3: Content Delivery (Monthly Stories/Reels) & Paid Ads Offer Alignment.
     *
     * @return array<string, mixed>
     */
    public function auditContentAndPaidAdsAlignment(Carbon $nowQatar): array
    {
        $todayStr = $nowQatar->toDateString();
        $todayStart = $nowQatar->copy()->startOfDay();
        $sevenDaysAgoStr = $todayStart->copy()->subDays(6)->toDateString();

        $todayStories = [];
        $todayReels = [];
        $contentExecution = [];
        $totalOverdueContentItems = 0;

        foreach (ContentCalendarBrand::keys() as $brandKey) {
            $brandTz = ContentCalendarBrand::timezone($brandKey);
            $brandTodayStr = $nowQatar->copy()->timezone($brandTz)->toDateString();

            $execSnapshot = $this->auditBrandContentExecution($brandKey, $nowQatar);
            $contentExecution[$brandKey] = $execSnapshot;
            $totalOverdueContentItems += (int) ($execSnapshot['overdue_total'] ?? 0);

            $todayStories[$brandKey] = [
                'brand_label' => ContentCalendarBrand::label($brandKey),
                'theme' => null,
                'scheduled_count' => 0,
                'published_count' => 0,
                'ready_count' => 0,
                'pending_count' => 0,
                'unpublished_slots' => [],
            ];

            if (Schema::hasTable('monthly_story_days') && Schema::hasTable('monthly_story_slots')) {
                $day = MonthlyStoryDay::with('slots')
                    ->where('brand', $brandKey)
                    ->where('scheduled_date', $brandTodayStr)
                    ->first();

                if ($day) {
                    $slots = $day->slots;
                    $pub = $slots->where('status', MonthlyStorySlot::STATUS_PUBLISHED)->count();
                    $edited = $slots->whereIn('status', [MonthlyStorySlot::STATUS_EDITED, MonthlyStorySlot::STATUS_READY])->count();
                    $pending = $slots->where('status', MonthlyStorySlot::STATUS_PENDING)->count();

                    $unpublished = $slots
                        ->reject(fn (MonthlyStorySlot $s) => $s->status === MonthlyStorySlot::STATUS_PUBLISHED)
                        ->map(fn (MonthlyStorySlot $s) => [
                            'slot_number' => (int) $s->slot_number,
                            'time' => (string) ($s->scheduled_time ?? ''),
                            'status' => MonthlyStorySlot::normalizedStatus($s->status),
                            'template' => (string) ($s->template_code ?? ''),
                        ])
                        ->values()
                        ->all();

                    $todayStories[$brandKey] = [
                        'brand_label' => ContentCalendarBrand::label($brandKey),
                        'theme' => $day->theme,
                        'scheduled_count' => $slots->count(),
                        'published_count' => $pub,
                        'edited_count' => $edited,
                        'ready_count' => $edited,
                        'pending_count' => $pending,
                        'unpublished_slots' => $unpublished,
                    ];
                }
            }

            $todayReels[$brandKey] = [
                'brand_label' => ContentCalendarBrand::label($brandKey),
                'scheduled_count' => 0,
                'published_count' => 0,
                'edited_count' => 0,
                'pending_count' => 0,
                'items' => [],
            ];

            if (Schema::hasTable('monthly_reel_items')) {
                $reelRows = MonthlyReelItem::query()
                    ->where('brand', $brandKey)
                    ->where('scheduled_date', $brandTodayStr)
                    ->orderBy('id')
                    ->get();

                $todayReels[$brandKey] = [
                    'brand_label' => ContentCalendarBrand::label($brandKey),
                    'scheduled_count' => $reelRows->count(),
                    'published_count' => $reelRows->where('status', MonthlyReelItem::STATUS_PUBLISHED)->count(),
                    'edited_count' => $reelRows->where('status', MonthlyReelItem::STATUS_EDITED)->count(),
                    'pending_count' => $reelRows->where('status', MonthlyReelItem::STATUS_PENDING)->count(),
                    'items' => $reelRows->map(fn (MonthlyReelItem $r) => [
                        'id' => (int) $r->id,
                        'topic' => (string) ($r->service_or_topic ?: 'Reel'),
                        'pillar' => (string) ($r->pillar ?? ''),
                        'status' => (string) ($r->status ?: 'pending'),
                        'cover_ready' => (bool) ($r->cover_ready ?? false),
                        'asset' => (string) ($r->asset_filename ?? ''),
                    ])->values()->all(),
                ];
            }
        }

        $redOffers = [];
        $amberOffers = [];
        $paidAdsAlignmentFlags = [];

        if (Schema::hasTable('monthly_offers')) {
            $recentPublishedContentBlob = '';
            if (Schema::hasTable('monthly_reel_items')) {
                $recentReels = MonthlyReelItem::query()
                    ->where('brand', ContentCalendarBrand::SALON)
                    ->where('status', MonthlyReelItem::STATUS_PUBLISHED)
                    ->whereBetween('scheduled_date', [$sevenDaysAgoStr, $todayStr])
                    ->get(['service_or_topic', 'pillar', 'caption']);
                foreach ($recentReels as $rr) {
                    $recentPublishedContentBlob .= ' ' . strtolower((string) $rr->service_or_topic . ' ' . (string) $rr->pillar . ' ' . (string) $rr->caption);
                }
            }
            if (Schema::hasTable('monthly_story_days') && Schema::hasTable('monthly_story_slots')) {
                $recentPubStoryDayIds = MonthlyStorySlot::query()
                    ->where('brand', ContentCalendarBrand::SALON)
                    ->where('status', MonthlyStorySlot::STATUS_PUBLISHED)
                    ->whereBetween('scheduled_date', [$sevenDaysAgoStr, $todayStr])
                    ->pluck('monthly_story_day_id')
                    ->unique();
                if ($recentPubStoryDayIds->isNotEmpty()) {
                    $recentStoryThemes = MonthlyStoryDay::whereIn('id', $recentPubStoryDayIds)->pluck('theme');
                    $recentPublishedContentBlob .= ' ' . strtolower($recentStoryThemes->implode(' '));
                }
            }

            $offers = MonthlyOffer::query()
                ->where('is_active', true)
                ->orderBy('id')
                ->get();

            foreach ($offers as $offer) {
                $readiness = $offer->readinessSummary($todayStart);
                if (! $readiness['applicable']) {
                    continue;
                }

                $entry = [
                    'id' => (int) $offer->id,
                    'title' => (string) $offer->title,
                    'branch_scope' => $offer->branchScopeLabel(),
                    'level' => $readiness['level'],
                    'missing_items' => $readiness['missing_items'],
                    'includes_paid_ads' => $offer->includesPaidAds(),
                ];

                if ($readiness['level'] === 'red') {
                    $redOffers[] = $entry;
                } elseif ($readiness['level'] === 'amber') {
                    $amberOffers[] = $entry;
                }

                if ($offer->includesPaidAds()) {
                    $issues = [];
                    if ($readiness['needs_update']) {
                        $issues[] = 'Missing ' . implode(', ', $readiness['missing_items']);
                    }
                    if (($offer->ad_creative_status ?: MonthlyOffer::AD_CREATIVE_TO_BUILD) !== MonthlyOffer::AD_CREATIVE_READY
                        && ($offer->ad_creative_status ?: '') !== MonthlyOffer::AD_CREATIVE_NA) {
                        $issues[] = 'Ad creative ' . $offer->adCreativeStatusLabel();
                    }

                    // Check if any keyword from the offer title appeared in published content over the last 7 days
                    $keywords = array_values(array_filter(
                        preg_split('/[^a-z0-9]+/i', strtolower((string) $offer->title)) ?: [],
                        fn (string $w) => strlen($w) >= 4 && ! in_array($w, ['offer', 'deal', 'package', 'special', 'month', 'promo', 'with', 'free'], true)
                    ));
                    $matchedPublished = false;
                    foreach ($keywords as $kw) {
                        if ($recentPublishedContentBlob !== '' && str_contains($recentPublishedContentBlob, $kw)) {
                            $matchedPublished = true;
                            break;
                        }
                    }
                    if (! $matchedPublished) {
                        $issues[] = 'No matching published Story/Reel in last 7 days';
                    }

                    if (! empty($issues)) {
                        $paidAdsAlignmentFlags[] = [
                            'offer_id' => (int) $offer->id,
                            'title' => (string) $offer->title,
                            'branch_scope' => $offer->branchScopeLabel(),
                            'issues' => $issues,
                        ];
                    }
                }
            }
        }

        return [
            'today_stories' => $todayStories,
            'today_reels' => $todayReels,
            'content_execution' => $contentExecution,
            'total_overdue_content_items' => $totalOverdueContentItems,
            'red_offers' => $redOffers,
            'amber_offers' => $amberOffers,
            'paid_ads_alignment_flags' => $paidAdsAlignmentFlags,
        ];
    }

    /**
     * Compute authoritative To-Date Execution % (`scheduled_date <= today` in brand timezone)
     * and Overdue counts (`scheduled_date < today` and `status !== 'published'`) for a brand.
     * Matches `ContentCalendarController::buildBrandExecutionSnapshot()` exactly.
     *
     * @return array<string, mixed>
     */
    public function auditBrandContentExecution(string $brandKey, ?Carbon $asOf = null): array
    {
        $brand = ContentCalendarBrand::normalize($brandKey);
        $tz = ContentCalendarBrand::timezone($brand);
        $todayStr = ($asOf ? $asOf->copy()->timezone($tz) : Carbon::now($tz))->toDateString();

        $dueReels = 0;
        $publishedDueReels = 0;
        $overdueReelsCount = 0;
        $reelsMissingCoverCount = 0;
        $overdueReelsSample = [];

        if (Schema::hasTable('monthly_reel_items')) {
            $hasCoverReadyCol = Schema::hasColumn('monthly_reel_items', 'cover_ready');
            $cols = ['id', 'scheduled_date', 'service_or_topic', 'status'];
            if ($hasCoverReadyCol) {
                $cols[] = 'cover_ready';
            }

            $reelsDue = MonthlyReelItem::query()
                ->where('brand', $brand)
                ->whereDate('scheduled_date', '<=', $todayStr)
                ->orderBy('scheduled_date')
                ->orderBy('id')
                ->get($cols);

            foreach ($reelsDue as $reel) {
                $dueReels++;
                $dateStr = $reel->dateString();
                $isPublished = $reel->status === MonthlyReelItem::STATUS_PUBLISHED;
                $coverReady = $hasCoverReadyCol ? (bool) ($reel->cover_ready ?? false) : false;

                if ($isPublished) {
                    $publishedDueReels++;
                } elseif ($dateStr < $todayStr) {
                    $overdueReelsCount++;
                    if (count($overdueReelsSample) < 5) {
                        $overdueReelsSample[] = [
                            'id' => (int) $reel->id,
                            'date' => $dateStr,
                            'topic' => (string) ($reel->service_or_topic ?: 'Reel'),
                            'status' => (string) ($reel->status ?: MonthlyReelItem::STATUS_PENDING),
                            'cover_ready' => $coverReady,
                        ];
                    }
                }

                if ($hasCoverReadyCol && ! $coverReady) {
                    $reelsMissingCoverCount++;
                }
            }
        }

        $dueStories = 0;
        $publishedDueStories = 0;
        $overdueStoriesCount = 0;
        $overdueStoryDaysCount = 0;
        $overdueStoryDaysSample = [];

        if (Schema::hasTable('monthly_story_slots')) {
            $slotsDue = MonthlyStorySlot::query()
                ->where('brand', $brand)
                ->whereDate('scheduled_date', '<=', $todayStr)
                ->orderBy('scheduled_date')
                ->orderBy('slot_number')
                ->get(['id', 'monthly_story_day_id', 'scheduled_date', 'slot_number', 'status']);

            $pastDayBuckets = [];
            foreach ($slotsDue as $slot) {
                $dueStories++;
                $dateStr = $slot->dateString();
                $isPublished = $slot->status === MonthlyStorySlot::STATUS_PUBLISHED;

                if ($isPublished) {
                    $publishedDueStories++;
                } elseif ($dateStr < $todayStr) {
                    $overdueStoriesCount++;
                }

                if ($dateStr < $todayStr) {
                    if (! isset($pastDayBuckets[$dateStr])) {
                        $pastDayBuckets[$dateStr] = [
                            'day_id' => $slot->monthly_story_day_id ? (int) $slot->monthly_story_day_id : null,
                            'total' => 0,
                            'published' => 0,
                        ];
                    }
                    $pastDayBuckets[$dateStr]['total']++;
                    if ($isPublished) {
                        $pastDayBuckets[$dateStr]['published']++;
                    }
                }
            }

            $overdueDayIds = [];
            $overdueDayDates = [];
            foreach ($pastDayBuckets as $dateStr => $bucket) {
                if ($bucket['published'] < $bucket['total']) {
                    $overdueStoryDaysCount++;
                    $overdueDayDates[$dateStr] = $bucket;
                    if ($bucket['day_id']) {
                        $overdueDayIds[] = $bucket['day_id'];
                    }
                }
            }

            $dayMetaById = (! empty($overdueDayIds) && Schema::hasTable('monthly_story_days'))
                ? MonthlyStoryDay::whereIn('id', $overdueDayIds)->get(['id', 'day_number', 'theme'])->keyBy('id')
                : collect();

            foreach (array_slice($overdueDayDates, 0, 5, true) as $dateStr => $bucket) {
                $dayMeta = $bucket['day_id'] ? $dayMetaById->get($bucket['day_id']) : null;
                $overdueStoryDaysSample[] = [
                    'date' => $dateStr,
                    'day_number' => $dayMeta?->day_number ? (int) $dayMeta->day_number : null,
                    'theme' => $dayMeta?->theme ? (string) $dayMeta->theme : null,
                    'published_count' => $bucket['published'],
                    'total_slots' => $bucket['total'],
                    'unpublished_count' => $bucket['total'] - $bucket['published'],
                ];
            }
        }

        $dueTotal = $dueReels + $dueStories;
        $publishedDueTotal = $publishedDueReels + $publishedDueStories;
        $overdueTotal = $overdueReelsCount + $overdueStoriesCount;
        $pct = $dueTotal > 0
            ? round(($publishedDueTotal / $dueTotal) * 100, 1)
            : null;

        if ($dueTotal === 0) {
            $statusKey = 'scheduled';
            $statusLabel = 'Scheduled';
        } elseif ($pct >= 100.0) {
            $statusKey = 'on_track';
            $statusLabel = 'On Track';
        } elseif ($pct >= 70.0) {
            $statusKey = 'in_progress';
            $statusLabel = 'In Progress';
        } else {
            $statusKey = 'behind';
            $statusLabel = 'Behind';
        }

        return [
            'brand' => $brand,
            'brand_label' => ContentCalendarBrand::label($brand),
            'timezone' => $tz,
            'today_date' => $todayStr,
            'due_reels' => $dueReels,
            'published_due_reels' => $publishedDueReels,
            'overdue_reels_count' => $overdueReelsCount,
            'reels_missing_cover_count' => $reelsMissingCoverCount,
            'due_stories' => $dueStories,
            'published_due_stories' => $publishedDueStories,
            'overdue_stories_count' => $overdueStoriesCount,
            'overdue_story_days_count' => $overdueStoryDaysCount,
            'due_total' => $dueTotal,
            'published_due_total' => $publishedDueTotal,
            'overdue_total' => $overdueTotal,
            'execution_pct' => $pct,
            'status_key' => $statusKey,
            'status_label' => $statusLabel,
            'overdue_reels_sample' => $overdueReelsSample,
            'overdue_story_days_sample' => $overdueStoryDaysSample,
        ];
    }

    /**
     * Pillar 4: Branch & KPI Pipeline (Old Airport vs Al Wakrah bookings + 14-day Ad Attribution).
     *
     * @return array<string, mixed>
     */
    public function auditBranchAndKpiPipeline(Carbon $nowQatar): array
    {
        $todayStr = $nowQatar->toDateString();
        $yesterdayStr = $nowQatar->copy()->subDay()->toDateString();
        $windowStartStr = $nowQatar->copy()->subDays(13)->toDateString();

        $todayBookings = $this->summarizeBranchBookingsForDate($todayStr);
        $yesterdayBookings = $this->summarizeBranchBookingsForDate($yesterdayStr);

        $yesterdayBlindEod = [
            'date' => $yesterdayStr,
            'missing_branches' => [],
            'by_branch' => [],
        ];

        foreach (['old_airport' => 'Old Airport', 'al_wakrah' => 'Al Wakrah'] as $eodKey => $bLabel) {
            $close = Schema::hasTable('daily_branch_closes')
                ? DailyBranchClose::query()
                    ->where('branch', $eodKey)
                    ->whereDate('close_date', $yesterdayStr)
                    ->first()
                : null;

            $normKey = $eodKey === 'al_wakrah' ? 'wakrah' : 'old_airport';
            if (! $close) {
                $yesterdayBlindEod['missing_branches'][] = $bLabel;
            }
            $yesterdayBlindEod['by_branch'][$normKey] = [
                'branch_label' => $bLabel,
                'submitted' => $close !== null,
                'status' => $close ? (string) ($close->status ?: DailyBranchClose::STATUS_BALANCED) : 'missing',
                'total_variance_qar' => $close ? round((float) ($close->total_variance_qar ?? 0), 2) : null,
            ];
        }

        $adAttribution = [
            'window_start' => $windowStartStr,
            'window_end' => $todayStr,
            'total_ad_leads' => 0,
            'booked_ad_leads' => 0,
            'unbooked_ad_leads' => 0,
            'conversion_rate_pct' => 0.0,
            'old_airport_revenue_qar' => 0.0,
            'wakrah_revenue_qar' => 0.0,
            'total_attributed_revenue_qar' => 0.0,
        ];

        if (Schema::hasTable('ad_lead_entries')) {
            $entries = AdLeadEntry::query()
                ->whereDate('date', '>=', $windowStartStr)
                ->whereDate('date', '<=', $todayStr)
                ->get(['id', 'branch', 'status', 'ticket_amount', 'old_airport_amount', 'wakrah_amount']);

            $total = $entries->count();
            $booked = 0;
            $oaRev = 0.0;
            $wkRev = 0.0;

            foreach ($entries as $entry) {
                if (strtolower((string) $entry->status) === 'booked') {
                    $booked++;
                }

                if ($entry->old_airport_amount !== null || $entry->wakrah_amount !== null) {
                    $oaRev += max(0.0, (float) $entry->old_airport_amount);
                    $wkRev += max(0.0, (float) $entry->wakrah_amount);
                } elseif ($entry->ticket_amount !== null && (float) $entry->ticket_amount > 0) {
                    $bKey = strtolower((string) $entry->branch);
                    if (str_contains($bKey, 'wakrah')) {
                        $wkRev += (float) $entry->ticket_amount;
                    } else {
                        $oaRev += (float) $entry->ticket_amount;
                    }
                }
            }

            $adAttribution['total_ad_leads'] = $total;
            $adAttribution['booked_ad_leads'] = $booked;
            $adAttribution['unbooked_ad_leads'] = max(0, $total - $booked);
            $adAttribution['conversion_rate_pct'] = $total > 0 ? round(($booked / $total) * 100.0, 1) : 0.0;
            $adAttribution['old_airport_revenue_qar'] = round($oaRev, 2);
            $adAttribution['wakrah_revenue_qar'] = round($wkRev, 2);
            $adAttribution['total_attributed_revenue_qar'] = round($oaRev + $wkRev, 2);
        }

        $evalSummary = [
            'branch_evaluations_7d' => 0,
            'staff_evaluations_7d' => 0,
        ];

        $weekAgo = $nowQatar->copy()->subDays(7);
        if (Schema::hasTable('branch_evaluations')) {
            $evalSummary['branch_evaluations_7d'] = BranchEvaluation::where('created_at', '>=', $weekAgo)->count();
        }
        if (Schema::hasTable('kpi_staff_evaluations')) {
            $evalSummary['staff_evaluations_7d'] = KpiStaffEvaluation::where('created_at', '>=', $weekAgo)->count();
        }

        $adToday = app(EaLiveCrmReadService::class)->readAdLeadsByRange('today', 'all', $nowQatar)['today'] ?? [];

        return [
            'today_bookings' => $todayBookings,
            'yesterday_bookings' => $yesterdayBookings,
            'yesterday_blind_eod' => $yesterdayBlindEod,
            'ad_attribution_today' => $adToday,
            'ad_attribution_14d' => $adAttribution,
            'evaluations_recent_7d' => $evalSummary,
        ];
    }

    /**
     * Summarize booked vs paid appointments per branch for a specific YYYY-MM-DD date.
     *
     * @return array<string, array<string, mixed>>
     */
    public function summarizeBranchBookingsForDate(string $dateStr): array
    {
        $summary = [
            'old_airport' => [
                'branch_label' => 'Old Airport',
                'total_bookings' => 0,
                'paid_count' => 0,
                'unpaid_count' => 0,
                'cancelled_or_no_show' => 0,
                'booked_revenue_qar' => 0.0,
                'paid_revenue_qar' => 0.0,
                'unpaid_revenue_qar' => 0.0,
            ],
            'wakrah' => [
                'branch_label' => 'Al Wakrah',
                'total_bookings' => 0,
                'paid_count' => 0,
                'unpaid_count' => 0,
                'cancelled_or_no_show' => 0,
                'booked_revenue_qar' => 0.0,
                'paid_revenue_qar' => 0.0,
                'unpaid_revenue_qar' => 0.0,
            ],
        ];

        if (! Schema::hasTable('appointments')) {
            return $summary;
        }

        $appts = Appointment::query()
            ->where(function ($q) use ($dateStr) {
                $q->whereDate('booking_date', $dateStr)
                    ->orWhereDate('appointment_datetime', $dateStr);
            })
            ->get(['id', 'branch', 'status', 'price', 'paid_at']);

        foreach ($appts as $ap) {
            $rawBranch = strtolower(trim((string) ($ap->branch ?? '')));
            $key = str_contains($rawBranch, 'wakrah') ? 'wakrah' : 'old_airport';
            $status = strtolower(trim((string) ($ap->status ?? '')));
            $price = round(max(0.0, (float) ($ap->price ?? 0)), 2);

            if (in_array($status, ['cancelled', 'no_show'], true)) {
                $summary[$key]['cancelled_or_no_show']++;
                continue;
            }

            $summary[$key]['total_bookings']++;
            $summary[$key]['booked_revenue_qar'] = round($summary[$key]['booked_revenue_qar'] + $price, 2);

            if ($ap->paid_at !== null || in_array($status, ['paid', 'completed'], true)) {
                $summary[$key]['paid_count']++;
                $summary[$key]['paid_revenue_qar'] = round($summary[$key]['paid_revenue_qar'] + $price, 2);
            } else {
                $summary[$key]['unpaid_count']++;
                $summary[$key]['unpaid_revenue_qar'] = round($summary[$key]['unpaid_revenue_qar'] + $price, 2);
            }
        }

        return $summary;
    }

    /**
     * Summary of today's accountability nudges & escalations for Evening Wrap-Up context.
     *
     * @return array<string, int>
     */
    protected function auditTodayNudges(Carbon $todayStart): array
    {
        if (! Schema::hasTable('ai_ea_nudges')) {
            return ['sent_today' => 0, 'completed_pending_review' => 0, 'verified' => 0, 'escalated' => 0];
        }

        $todayNudges = AiEaNudge::query()
            ->where('updated_at', '>=', $todayStart)
            ->get(['status']);

        return [
            'sent_today' => $todayNudges->count(),
            'completed_pending_review' => $todayNudges->where('status', AiEaNudge::STATUS_COMPLETED_PENDING_REVIEW)->count(),
            'verified' => $todayNudges->where('status', AiEaNudge::STATUS_VERIFIED)->count(),
            'escalated' => $todayNudges->where('status', AiEaNudge::STATUS_ESCALATED)->count(),
        ];
    }

    public function resolveTopicKeyForOpsScope(string $scope): string
    {
        $clean = strtolower(trim($scope));
        if (str_contains($clean, 'old airport')) {
            return 'old_airport';
        }
        if (str_contains($clean, 'wakrah')) {
            return 'al_wakrah';
        }
        if (str_contains($clean, 'marketing') || str_contains($clean, 'ads') || str_contains($clean, 'rituals') || str_contains($clean, 'content')) {
            return 'content_offers';
        }

        return 'chat_leads';
    }
}
