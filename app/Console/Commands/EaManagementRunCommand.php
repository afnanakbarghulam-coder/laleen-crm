<?php

namespace App\Console\Commands;

use App\Services\Ea\EaManagementTriggerService;
use Illuminate\Console\Command;

class EaManagementRunCommand extends Command
{
    protected $signature = 'ea:management
        {action : Trigger action to run: morning-brief | midday-sla | escalation-sweep}';

    protected $description = 'Run Laleen EA Team Management Inbox proactive triggers (09:30 Morning Brief, 15:00 Midday SLA Audit, Hourly Escalation Sweep).';

    public function handle(EaManagementTriggerService $triggerService): int
    {
        $action = strtolower(trim((string) $this->argument('action')));

        if ($action === 'morning-brief') {
            $res = $triggerService->runMorningShiftBriefs();
            $this->info(sprintf(
                'EA Morning Shift Briefs completed — Staff checked: %d | Created: %d | Skipped duplicates: %d',
                $res['staff_checked'],
                $res['created'],
                $res['skipped_duplicate']
            ));

            return self::SUCCESS;
        }

        if ($action === 'midday-sla') {
            $res = $triggerService->runMiddaySlaAudit();
            $this->info(sprintf(
                'EA Midday SLA Audit completed — POS: %d | Leads: %d | Ops Tasks: %d | Skipped duplicates: %d',
                $res['pos_audit_created'],
                $res['lead_backlog_created'],
                $res['ops_task_created'],
                $res['skipped_duplicate']
            ));

            return self::SUCCESS;
        }

        if ($action === 'escalation-sweep') {
            $res = $triggerService->runEscalationSweep();
            $this->info(sprintf(
                'EA Escalation Sweep completed — Checked: %d | Escalated: %d | Owner Telegram sent: %d',
                $res['checked'],
                $res['escalated'],
                $res['telegram_sent']
            ));

            return self::SUCCESS;
        }

        $this->error("Unknown action '{$action}'. Expected: morning-brief, midday-sla, or escalation-sweep.");

        return self::FAILURE;
    }
}
