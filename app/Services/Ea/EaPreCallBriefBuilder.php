<?php

namespace App\Services\Ea;

use App\Models\Appointment;
use App\Models\BranchEvaluation;
use App\Models\EaManagementThread;
use App\Models\Lead;
use App\Models\StaffComplaint;
use App\Services\OpsAuditService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Compiles a compact, token-efficient (~150–250 words) live Pre-Call Executive Brief
 * immediately before dispatching MeetStream's MIA Realtime Voice Agent into Google Meet.
 *
 * Strictly read-only, degrades gracefully if any table is empty/unavailable,
 * and never exposes confidential staff salaries, PIN codes, or client phone numbers.
 */
class EaPreCallBriefBuilder
{
    public const LEAD_IN_INSTRUCTION = "You already have today's live snapshot below—reference it naturally when greeting the team or spotting red flags, and still call your live tools if asked for deeper breakdowns or to open EA Inbox action threads.";

    /**
     * Build both the formatted brief text and structured metadata for `agent_config_params`.
     *
     * @return array{
     *   brief: string,
     *   snapshot_time: string,
     *   date: string,
     *   word_count: int,
     *   data: array<string, mixed>
     * }
     */
    public function build(?string $meetingTitle = null, ?Carbon $asOfQatar = null): array
    {
        $now = ($asOfQatar ? $asOfQatar->copy()->timezone(OpsAuditService::TIMEZONE) : now(OpsAuditService::TIMEZONE));
        $todayStart = $now->copy()->startOfDay();
        $todayStr = $todayStart->toDateString();
        $snapshotTime = $now->format('D, j M Y, g:i A') . ' AST';

        $rosterService = app(EaRosterAndKpiTelemetryService::class);
        $managers = $rosterService->activeBranchManagers($now);
        $oaManager = $managers['old_airport'];
        $wkManager = $managers['al_wakrah'];

        $branchToday = $this->collectTodayBranches($todayStr);
        $overdueLeads = $this->collectOverdueLeads($todayStart);
        $opsTasks = $this->collectUrgentOpsTasks($now, $todayStr);
        $manager7d = $this->collectSevenDayManagerKpis($todayStart, $now->copy()->endOfDay());
        $monthlyPrep = app(EaMonthlyPrepBriefService::class)->compile($now);
        $executiveMemoriesBlock = app(EaExecutiveMemoryService::class)->formatForPrompt(
            EaExecutiveMemoryService::DEFAULT_INJECTION_LIMIT,
            $now
        );

        $lines = [
            self::LEAD_IN_INSTRUCTION,
            '',
            "LIVE PRE-CALL BRIEF ({$snapshotTime}, Asia/Qatar)" . (filled($meetingTitle) ? ' — Meeting: ' . trim((string) $meetingTitle) : ''),
            '',
            'TODAY BRANCH SNAPSHOT:',
            $this->formatBranchTodayLine('Old Airport', $oaManager, $branchToday['old_airport']),
            $this->formatBranchTodayLine('Al Wakrah', $wkManager, $branchToday['al_wakrah']),
            '',
            $this->formatOverdueLeadsLine($overdueLeads),
            $this->formatOpsTasksLine($opsTasks),
            '',
            "7-DAY MANAGER KPIs ({$manager7d['window_label']}):",
            $this->formatManager7dLine("{$oaManager} (Old Airport)", $manager7d['old_airport']),
            $this->formatManager7dLine("{$wkManager} (Al Wakrah)", $manager7d['al_wakrah']),
        ];

        if ($monthlyPrep['has_prep'] && $monthlyPrep['brief'] !== '') {
            $lines[] = '';
            $lines[] = $monthlyPrep['brief'];
        }

        if ($executiveMemoriesBlock !== '') {
            $lines[] = '';
            $lines[] = $executiveMemoriesBlock;
        }

        $brief = implode("\n", $lines);

        return [
            'brief' => $brief,
            'snapshot_time' => $snapshotTime,
            'date' => $todayStr,
            'word_count' => str_word_count($brief),
            'monthly_prep_brief' => $monthlyPrep['brief'],
            'executive_memories_block' => $executiveMemoriesBlock,
            'data' => [
                'branches_today' => $branchToday,
                'overdue_leads' => $overdueLeads,
                'ops_tasks' => $opsTasks,
                'manager_7d' => $manager7d,
                'monthly_prep' => $monthlyPrep,
            ],
        ];
    }

    /**
     * @return array<string, array{bookings: int, paid: int, unpaid: int, cancel_or_noshow: int, booked_qar: float, paid_qar: float}>
     */
    protected function collectTodayBranches(string $todayStr): array
    {
        $out = [
            'old_airport' => ['bookings' => 0, 'paid' => 0, 'unpaid' => 0, 'cancel_or_noshow' => 0, 'booked_qar' => 0.0, 'paid_qar' => 0.0],
            'al_wakrah' => ['bookings' => 0, 'paid' => 0, 'unpaid' => 0, 'cancel_or_noshow' => 0, 'booked_qar' => 0.0, 'paid_qar' => 0.0],
        ];

        try {
            if (! Schema::hasTable('appointments')) {
                return $out;
            }

            $rows = Appointment::query()
                ->where(function ($q) use ($todayStr) {
                    $q->whereDate('booking_date', $todayStr)
                        ->orWhereDate('appointment_datetime', $todayStr);
                })
                ->get(['branch', 'status', 'price', 'paid_at']);

            foreach ($rows as $ap) {
                $key = $this->canonicalBranchKey($ap->branch);
                $status = strtolower(trim((string) ($ap->status ?? '')));
                $price = round(max(0.0, (float) ($ap->price ?? 0)), 2);

                if (in_array($status, ['cancelled', 'no_show'], true)) {
                    $out[$key]['cancel_or_noshow']++;
                    continue;
                }

                $out[$key]['bookings']++;
                $out[$key]['booked_qar'] = round($out[$key]['booked_qar'] + $price, 2);

                if ($ap->paid_at !== null || in_array($status, ['paid', 'completed'], true)) {
                    $out[$key]['paid']++;
                    $out[$key]['paid_qar'] = round($out[$key]['paid_qar'] + $price, 2);
                } else {
                    $out[$key]['unpaid']++;
                }
            }
        } catch (Throwable $e) {
            Log::warning('EaPreCallBriefBuilder branch snapshot failed.', ['error' => $e->getMessage()]);
        }

        return $out;
    }

    /**
     * @return array{total: int, zoya: int, areeba: int, unassigned: int, other: int, by_agent: array<string, int>}
     */
    protected function collectOverdueLeads(Carbon $todayStart): array
    {
        $out = ['total' => 0, 'zoya' => 0, 'areeba' => 0, 'unassigned' => 0, 'other' => 0, 'by_agent' => []];

        try {
            if (! Schema::hasTable('leads')) {
                return $out;
            }

            $rows = Lead::query()
                ->with(['agent:id,name'])
                ->overdue($todayStart)
                ->get(['id', 'assigned_agent_id']);

            foreach ($rows as $lead) {
                $out['total']++;
                $agentName = trim((string) ($lead->agent?->name ?? ''));
                $agentLower = strtolower($agentName);
                if ($agentLower === '') {
                    $out['unassigned']++;
                } elseif (str_contains($agentLower, 'zoya')) {
                    $out['zoya']++;
                } elseif (str_contains($agentLower, 'areeba')) {
                    $out['areeba']++;
                } else {
                    $out['other']++;
                    $shortName = explode(' ', $agentName)[0] ?: $agentName;
                    $out['by_agent'][$shortName] = ($out['by_agent'][$shortName] ?? 0) + 1;
                }
            }
        } catch (Throwable $e) {
            Log::warning('EaPreCallBriefBuilder overdue leads failed.', ['error' => $e->getMessage()]);
        }

        return $out;
    }

    /**
     * @return array{overdue_count: int, due_today_count: int, total: int, items: list<array{title: string, owner: string, timing: string}>}
     */
    protected function collectUrgentOpsTasks(Carbon $nowQatar, string $todayStr): array
    {
        $out = ['overdue_count' => 0, 'due_today_count' => 0, 'total' => 0, 'items' => []];

        try {
            if (! Schema::hasTable('ea_management_threads')) {
                return $out;
            }

            $open = EaManagementThread::query()
                ->production()
                ->where('status', '!=', EaManagementThread::STATUS_RESOLVED)
                ->with('staffUser:id,name')
                ->inboxOrdered()
                ->get();

            foreach ($open as $thread) {
                $dueAt = $thread->due_at ? $thread->due_at->copy()->timezone(OpsAuditService::TIMEZONE) : null;
                $isOverdue = $thread->status === EaManagementThread::STATUS_ESCALATED
                    || ($dueAt !== null && $dueAt->lte($nowQatar));
                $isDueToday = ! $isOverdue && $dueAt !== null && $dueAt->toDateString() === $todayStr;

                if (! $isOverdue && ! $isDueToday) {
                    continue;
                }

                $out['total']++;
                if ($isOverdue) {
                    $out['overdue_count']++;
                } else {
                    $out['due_today_count']++;
                }

                if (count($out['items']) < 3) {
                    $owner = trim((string) ($thread->staffUser?->name ?? '')) ?: 'Unassigned';

                    $out['items'][] = [
                        'title' => Str::limit(trim((string) $thread->title), 55, '…'),
                        'owner' => $owner,
                        'timing' => $isOverdue ? 'overdue' : 'due today',
                    ];
                }
            }
        } catch (Throwable $e) {
            Log::warning('EaPreCallBriefBuilder EA Inbox items failed.', ['error' => $e->getMessage()]);
        }

        return $out;
    }

    /**
     * @return array{
     *   window_label: string,
     *   old_airport: array{bookings: int, paid: int, booked_qar: float, audits: int, open_complaints: int},
     *   al_wakrah: array{bookings: int, paid: int, booked_qar: float, audits: int, open_complaints: int}
     * }
     */
    protected function collectSevenDayManagerKpis(Carbon $todayStart, Carbon $windowEnd): array
    {
        $windowStart = $todayStart->copy()->subDays(6)->startOfDay();
        $startStr = $windowStart->toDateString();
        $endStr = $windowEnd->toDateString();

        $out = [
            'window_label' => $windowStart->format('j M') . '–' . $windowEnd->format('j M'),
            'old_airport' => ['bookings' => 0, 'paid' => 0, 'booked_qar' => 0.0, 'audits' => 0, 'open_complaints' => 0],
            'al_wakrah' => ['bookings' => 0, 'paid' => 0, 'booked_qar' => 0.0, 'audits' => 0, 'open_complaints' => 0],
        ];

        try {
            if (Schema::hasTable('appointments')) {
                $appts = Appointment::query()
                    ->where(function ($q) use ($startStr, $endStr) {
                        $q->whereBetween('booking_date', [$startStr, $endStr])
                            ->orWhereBetween('appointment_datetime', [$startStr . ' 00:00:00', $endStr . ' 23:59:59']);
                    })
                    ->whereNotIn('status', ['cancelled', 'no_show'])
                    ->get(['branch', 'status', 'price', 'paid_at']);

                foreach ($appts as $ap) {
                    $key = $this->canonicalBranchKey($ap->branch);
                    $out[$key]['bookings']++;
                    $out[$key]['booked_qar'] = round($out[$key]['booked_qar'] + max(0.0, (float) ($ap->price ?? 0)), 2);
                    if ($ap->paid_at !== null || in_array(strtolower((string) $ap->status), ['paid', 'completed'], true)) {
                        $out[$key]['paid']++;
                    }
                }
            }

            if (Schema::hasTable('branch_evaluations')) {
                $evals = BranchEvaluation::query()
                    ->whereBetween('created_at', [$windowStart, $windowEnd])
                    ->get(['branch']);
                foreach ($evals as $ev) {
                    $key = $this->canonicalBranchKey($ev->branch);
                    $out[$key]['audits']++;
                }
            }

            if (Schema::hasTable('staff_complaints')) {
                $complaints = StaffComplaint::query()
                    ->whereNull('resolved_at')
                    ->get(['branch']);
                foreach ($complaints as $c) {
                    $key = $this->canonicalBranchKey($c->branch ?? '');
                    $out[$key]['open_complaints']++;
                }
            }
        } catch (Throwable $e) {
            Log::warning('EaPreCallBriefBuilder 7d manager KPIs failed.', ['error' => $e->getMessage()]);
        }

        return $out;
    }

    /**
     * @param  array{bookings: int, paid: int, unpaid: int, cancel_or_noshow: int, booked_qar: float, paid_qar: float}  $stats
     */
    protected function formatBranchTodayLine(string $label, string $manager, array $stats): string
    {
        $bookedQar = number_format($stats['booked_qar'], 0);

        if (! CrmOperationalBible::isSalonFloorPosCheckoutsEnabled()) {
            return "- {$label} ({$manager}): {$stats['bookings']} bookings, {$bookedQar} QAR booked, {$stats['cancel_or_noshow']} cancel/no-show.";
        }

        $paidQar = number_format($stats['paid_qar'], 0);
        $gapNote = '';

        if ($stats['bookings'] > 0 && $stats['paid'] === 0) {
            $gapNote = ' [POS GAP: 0 paid logged — verify front-desk checkouts]';
        } elseif ($stats['unpaid'] > 0) {
            $gapNote = " [{$stats['unpaid']} unpaid POS pending]";
        }

        return "- {$label} ({$manager}): {$stats['bookings']} bookings, {$bookedQar} QAR booked vs {$paidQar} QAR paid ({$stats['paid']} paid), {$stats['cancel_or_noshow']} cancel/no-show.{$gapNote}";
    }

    /**
     * @param  array{total: int, zoya: int, areeba: int, unassigned: int, other: int, by_agent?: array<string, int>}  $leads
     */
    protected function formatOverdueLeadsLine(array $leads): string
    {
        if ($leads['total'] === 0) {
            return 'OVERDUE LEADS: 0 (Zoya: 0, Areeba: 0, Unassigned: 0).';
        }

        $parts = [
            "Zoya: {$leads['zoya']}",
            "Areeba: {$leads['areeba']}",
            "Unassigned: {$leads['unassigned']}",
        ];

        foreach ((array) ($leads['by_agent'] ?? []) as $agentName => $cnt) {
            $parts[] = "{$agentName}: {$cnt}";
        }

        return "OVERDUE LEADS: {$leads['total']} total (" . implode(', ', $parts) . ').';
    }

    /**
     * @param  array{overdue_count: int, due_today_count: int, total: int, items: list<array{title: string, owner: string, timing: string}>}  $ops
     */
    protected function formatOpsTasksLine(array $ops): string
    {
        if ($ops['total'] === 0) {
            return 'OPEN EA INBOX ACTION ITEMS (OVERDUE / DUE TODAY): 0.';
        }

        $summaryParts = array_map(
            static fn (array $it): string => "\"{$it['title']}\" ({$it['owner']}, {$it['timing']})",
            $ops['items']
        );

        return "OPEN EA INBOX ACTION ITEMS: {$ops['total']} ({$ops['overdue_count']} overdue, {$ops['due_today_count']} due today) — " . implode('; ', $summaryParts) . '.';
    }

    /**
     * @param  array{bookings: int, paid: int, booked_qar: float, audits: int, open_complaints: int}  $stats
     */
    protected function formatManager7dLine(string $label, array $stats): string
    {
        $qar = number_format($stats['booked_qar'], 0);

        return "- {$label}: {$stats['bookings']} bookings ({$stats['paid']} paid, {$qar} QAR), {$stats['audits']} audits, {$stats['open_complaints']} open complaints.";
    }

    protected function canonicalBranchKey(?string $raw): string
    {
        $clean = strtolower(trim((string) $raw));

        return str_contains($clean, 'wakrah') ? 'al_wakrah' : 'old_airport';
    }
}
