<?php

namespace App\Console\Commands;

use App\Services\Ea\EaAutonomousFollowUpService;
use App\Services\OpsAuditService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Autonomous KPI & Non-KPI Operational Ownership Follow-Up Command.
 *
 * Scheduled at daily operational checkpoints in Asia/Qatar (10:00 AM, 2:00 PM, 6:00 PM AST)
 * plus Mon & Thu 10:00 AM AST for Google Business Profile Reviews & recruitment check-ins.
 */
class EaAutonomousFollowUpCommand extends Command
{
    protected $signature = 'ea:autonomous-followup
        {--checkpoint= : Operational checkpoint label (morning|midday|evening)}
        {--date= : Optional Asia/Qatar timestamp override (Y-m-d or "Y-m-d H:i")}
        {--force : Run even if the Autonomous EA Follow-Ups admin toggle is currently paused}
        {--include-scheduled : Also evaluate Mon/Thu scheduled check-ins when run outside 10:00 AM AST}';

    protected $description = 'Run Laleen EA autonomous KPI & Non-KPI operational follow-ups with live CRM verification, deduplication, and auto-resolution.';

    public function handle(EaAutonomousFollowUpService $service): int
    {
        $nowQatar = null;
        $rawDate = trim((string) ($this->option('date') ?? ''));
        if ($rawDate !== '') {
            try {
                $nowQatar = Carbon::parse($rawDate, OpsAuditService::TIMEZONE);
            } catch (\Throwable) {
                $this->error("Invalid --date value: {$rawDate}");

                return self::FAILURE;
            }
        }

        $checkpointOpt = trim((string) ($this->option('checkpoint') ?? ''));
        $result = $service->run(
            nowQatar: $nowQatar,
            force: (bool) $this->option('force'),
            checkpoint: $checkpointOpt !== '' ? strtolower($checkpointOpt) : null,
            includeScheduled: (bool) $this->option('include-scheduled')
        );

        if (! empty($result['skipped_disabled'])) {
            $this->info('Autonomous EA Follow-Ups are currently PAUSED via admin toggle. Use --force to override.');

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'EA Autonomous Follow-Up [%s @ %s] — Checks: %d | Opened: %d | Past-SLA Nudged: %d | Auto-Resolved: %d | Skipped Duplicate: %d',
            (string) ($result['checkpoint'] ?? 'auto'),
            (string) ($result['ran_at_ast'] ?? ''),
            (int) ($result['checks_evaluated'] ?? 0),
            (int) ($result['opened'] ?? 0),
            (int) ($result['nudged'] ?? 0),
            (int) ($result['auto_resolved'] ?? 0),
            (int) ($result['skipped_duplicate'] ?? 0)
        ));

        return self::SUCCESS;
    }
}
