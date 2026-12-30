<?php

namespace App\Console\Commands;

use App\Models\EaManagementThread;
use App\Services\Ea\EaManagementThreadCreator;
use App\Services\Ea\EaRosterAndKpiTelemetryService;
use App\Services\OpsAuditService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Automated Google Business Profile Reviews Check-In Workflow.
 *
 * Scheduled every Monday and Thursday at 10:00 AM AST (Asia/Qatar).
 * Strictly idempotent per date (`google_reviews_checkin:{YYYY-MM-DD}`), opening a
 * 24-hour hard-deadline thread in Laden's CRM `EA Inbox` verifying:
 *   1. 100% of new Old Airport & Al Wakrah Google reviews from the last 48 hours are replied to.
 *   2. Exact count of reviews replied to.
 *   3. Any 1–3 star reviews were logged in the Complaints module for Ahana or Rhea.
 *
 * Standard hourly escalation sweeps automatically escalate this thread if Laden
 * misses the 24-hour deadline.
 */
class EaGoogleReviewsCheckinCommand extends Command
{
    protected $signature = 'ea:google-reviews-checkin {--date= : Override check-in date (YYYY-MM-DD, defaults to current Asia/Qatar date)}';

    protected $description = 'Open an idempotent 24h Google Business Profile Reviews check-in thread for Laden in EA Inbox';

    public function handle(
        EaManagementThreadCreator $creator,
        EaRosterAndKpiTelemetryService $rosterService
    ): int {
        $now = Carbon::now(OpsAuditService::TIMEZONE);
        $rawDate = trim((string) ($this->option('date') ?? ''));

        if ($rawDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDate) === 1) {
            $dateKey = $rawDate;
            $dateLabel = Carbon::createFromFormat('Y-m-d', $rawDate, OpsAuditService::TIMEZONE)->format('D, j M Y');
        } else {
            $dateKey = $now->format('Y-m-d');
            $dateLabel = $now->format('D, j M Y');
        }

        $idempotencyKey = "google_reviews_checkin:{$dateKey}";
        $hardDeadline = $now->copy()->addHours(24);

        // Snap 24h deadline cleanly within salon operating hours (10:00–22:00 AST)
        if ($hardDeadline->hour < 10) {
            $hardDeadline = $hardDeadline->copy()->setTime(10, 0, 0);
        } elseif ($hardDeadline->hour >= 22) {
            $hardDeadline = $hardDeadline->copy()->addDay()->setTime(10, 0, 0);
        }

        $dueLabel = $hardDeadline->format('D, j M Y · g:i A') . ' AST';

        $roster = $rosterService->activeRoster($now);
        $ladenName = $this->resolveSalesCoordinatorName($roster['crm_users'] ?? []);
        $managers = $rosterService->activeBranchManagers($now);
        $oaManager = $managers['old_airport'] ?: 'Ahana';
        $wkManager = $managers['al_wakrah'] ?: 'Rhea';

        $title = "Google Reviews Check-In ({$dateLabel}) — Old Airport & Al Wakrah";
        $directive = implode("\n", [
            "Hi {$ladenName} — it's time for our scheduled Mon/Thu Google Business Profile Reviews check-in ({$dateLabel}). Please reply directly in this thread by {$dueLabel} (24-hour hard deadline) with:",
            '1. Confirmation that 100% of new Old Airport & Al Wakrah Google reviews from the last 48 hours have been replied to.',
            '2. The exact count of Google reviews you replied to across both branches.',
            "3. Confirmation that any 1–3 star reviews were logged in the Complaints module for {$oaManager} or {$wkManager} to handle (or confirm 0 negative reviews).",
        ]);

        $res = $creator->create(
            staffName: $ladenName,
            title: $title,
            directive: $directive,
            deadlineRaw: '24h',
            categoryRaw: EaManagementThread::CATEGORY_GOOGLE_REVIEWS_CHECKIN,
            priorityRaw: EaManagementThread::PRIORITY_HIGH,
            sourceLabel: "Scheduled Google Reviews Check-In ({$idempotencyKey})",
            modelUsed: 'command:ea:google-reviews-checkin',
            nowQatar: $now,
            idempotencyKey: $idempotencyKey,
            dueAtOverride: $hardDeadline
        );

        if (! ($res['ok'] ?? false)) {
            $this->warn("Could not open Google Reviews Check-In for {$ladenName}: " . ($res['error'] ?? 'Unknown error'));

            return self::FAILURE;
        }

        if (! empty($res['skipped_duplicate'])) {
            $this->info("Already exists ({$idempotencyKey}): {$ladenName} -> Thread #{$res['thread_id']}");
        } else {
            $this->info("Opened ({$idempotencyKey}): {$ladenName} -> Thread #{$res['thread_id']} (Due {$dueLabel})");
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<array<string, mixed>>  $crmUsers
     */
    protected function resolveSalesCoordinatorName(array $crmUsers): string
    {
        foreach ($crmUsers as $u) {
            if (in_array('sales_coordinator', (array) ($u['roles'] ?? []), true)) {
                return (string) $u['name'];
            }
        }

        foreach ($crmUsers as $u) {
            if (stripos((string) ($u['name'] ?? ''), 'laden') !== false) {
                return (string) $u['name'];
            }
        }

        return 'Laden';
    }
}
