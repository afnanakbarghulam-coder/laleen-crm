<?php

namespace App\Console\Commands;

use App\Models\EaManagementThread;
use App\Services\Ea\EaManagementThreadCreator;
use App\Services\Ea\EaRosterAndKpiTelemetryService;
use App\Services\OpsAuditService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Automated Monthly Sales & Marketing Meeting Prep Workflow.
 *
 * Scheduled on the 24th of every month at 10:00 AM AST (Asia/Qatar).
 * Strictly idempotent per month (`monthly_prep:{YYYY-MM}`), opening two
 * 48-hour hard-deadline threads inside the CRM `EA Management` Inbox:
 *   1. Laden (Sales & CS Prep)
 *   2. Ayan (Paid Ads & Marketing Prep)
 */
class EaMonthlySalesPrepCommand extends Command
{
    protected $signature = 'ea:monthly-sales-prep {--month= : Override target month (YYYY-MM, defaults to current Asia/Qatar month)}';

    protected $description = 'Open idempotent 48h Monthly Sales & Marketing Meeting Prep threads for Laden and Ayan in EA Management Inbox';

    public function handle(
        EaManagementThreadCreator $creator,
        EaRosterAndKpiTelemetryService $rosterService
    ): int {
        $now = Carbon::now(OpsAuditService::TIMEZONE);
        $rawMonth = trim((string) ($this->option('month') ?? ''));

        if ($rawMonth !== '' && preg_match('/^\d{4}-\d{2}$/', $rawMonth) === 1) {
            $monthKey = $rawMonth;
            $monthLabel = Carbon::createFromFormat('Y-m-d', $rawMonth . '-01', OpsAuditService::TIMEZONE)->format('F Y');
        } else {
            $monthKey = $now->format('Y-m');
            $monthLabel = $now->format('F Y');
        }

        $idempotencyKey = "monthly_prep:{$monthKey}";
        $hardDeadline = $now->copy()->addHours(48);

        // Snap 48h deadline cleanly within operating hours (10:00–22:00 AST)
        if ($hardDeadline->hour < 10) {
            $hardDeadline = $hardDeadline->copy()->setTime(10, 0, 0);
        } elseif ($hardDeadline->hour >= 22) {
            $hardDeadline = $hardDeadline->copy()->addDay()->setTime(10, 0, 0);
        }

        $dueLabel = $hardDeadline->format('D, j M Y · g:i A') . ' AST';

        $roster = $rosterService->activeRoster($now);
        $ladenName = $this->resolveTargetStaffName($roster['crm_users'] ?? [], 'sales_coordinator', 'Laden');
        $ayanName = $this->resolveTargetStaffName($roster['crm_users'] ?? [], 'marketing_specialist', 'Ayan');

        $assignments = [
            [
                'label' => 'Sales & CS Prep (Laden)',
                'staff_name' => $ladenName,
                'title' => "Monthly Sales & Marketing Prep ({$monthLabel}) — Sales & CS",
                'directive' => implode("\n", [
                    "Hi {$ladenName} — it's time to prepare for our Monthly Sales & Marketing Strategy Meeting ({$monthLabel}). Please reply directly in this thread with your concise 3-point brief by {$dueLabel} (48-hour hard deadline):",
                    '1. What worked last month in Sales & CS (top-converting offers, booking pace, WhatsApp/chat recovery wins, and Chat QA highlights).',
                    '2. Customer feedback & service strategy (top client requests, complaint/Google Review themes, and offer or CRM workflow gaps to fix).',
                    "3. Next month's sales plan (daily booking targets, conversion tactics for Zoya & Areeba, and your top 2 execution priorities).",
                ]),
            ],
            [
                'label' => 'Paid Ads & Marketing Prep (Ayan)',
                'staff_name' => $ayanName,
                'title' => "Monthly Sales & Marketing Prep ({$monthLabel}) — Paid Ads & Marketing",
                'directive' => implode("\n", [
                    "Hi {$ayanName} — it's time to prepare for our Monthly Sales & Marketing Strategy Meeting ({$monthLabel}). Please reply directly in this thread with your concise 3-point brief by {$dueLabel} (48-hour hard deadline):",
                    '1. Ad research & market insights (winning Doha salon angles, competitor trends, audience fatigue signals, and seasonal hooks).',
                    '2. What worked last month in Paid Ads (top creatives, branch-level 14-day attribution revenue for Old Airport & Al Wakrah, and lead quality vs. conversion).',
                    "3. Next month's ad strategy (planned offers, creative testing roadmap, pre-launch tracking/readiness checks, and budget allocation).",
                ]),
            ],
        ];

        $createdCount = 0;
        $skippedCount = 0;
        $failedCount = 0;

        foreach ($assignments as $spec) {
            $res = $creator->create(
                staffName: $spec['staff_name'],
                title: $spec['title'],
                directive: $spec['directive'],
                deadlineRaw: '48h',
                categoryRaw: EaManagementThread::CATEGORY_MONTHLY_PREP,
                priorityRaw: EaManagementThread::PRIORITY_HIGH,
                sourceLabel: "Scheduled Monthly Prep ({$idempotencyKey})",
                modelUsed: 'command:ea:monthly-sales-prep',
                nowQatar: $now,
                idempotencyKey: $idempotencyKey,
                dueAtOverride: $hardDeadline
            );

            if (! ($res['ok'] ?? false)) {
                $failedCount++;
                $this->warn("Skipped {$spec['label']}: " . ($res['error'] ?? 'Unknown error'));
                continue;
            }

            if (! empty($res['skipped_duplicate'])) {
                $skippedCount++;
                $this->info("Already exists ({$idempotencyKey}): {$spec['label']} -> Thread #{$res['thread_id']}");
            } else {
                $createdCount++;
                $this->info("Opened ({$idempotencyKey}): {$spec['label']} -> Thread #{$res['thread_id']} (Due {$dueLabel})");
            }
        }

        $this->line("Monthly Sales & Marketing Prep ({$idempotencyKey}) complete: {$createdCount} created, {$skippedCount} skipped (idempotent), {$failedCount} unresolved.");

        return self::SUCCESS;
    }

    /**
     * Resolve the active staff member by primary/additional role first, falling back to canonical name.
     *
     * @param  list<array<string, mixed>>  $crmUsers
     */
    protected function resolveTargetStaffName(array $crmUsers, string $roleSlug, string $fallbackName): string
    {
        foreach ($crmUsers as $u) {
            $name = trim((string) ($u['name'] ?? ''));
            if ($name !== '' && stripos($name, $fallbackName) !== false) {
                return $name;
            }
        }

        foreach ($crmUsers as $u) {
            $roles = (array) ($u['roles'] ?? []);
            if (in_array($roleSlug, $roles, true) && ! empty($u['name'])) {
                return trim((string) $u['name']);
            }
        }

        return $fallbackName;
    }
}
