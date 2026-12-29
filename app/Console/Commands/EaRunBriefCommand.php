<?php

namespace App\Console\Commands;

use App\Services\AiEaBriefingService;
use Illuminate\Console\Command;

class EaRunBriefCommand extends Command
{
    protected $signature = 'ea:run-brief
        {type=morning : Brief cycle to execute: morning | evening | nudge}
        {--dry-run : Generate audit & preview without sending Telegram messages}
        {--owner-only : Deliver Owner DM brief only and skip legacy HQ topic kickoffs}';

    protected $description = 'Run scheduled AI Chief of Staff Owner DM briefs (morning/evening) or manual legacy nudge check.';

    public function handle(AiEaBriefingService $briefingService): int
    {
        $type = strtolower(trim((string) $this->argument('type')));
        $dryRun = (bool) $this->option('dry-run');
        $ownerOnly = (bool) $this->option('owner-only');

        if (! in_array($type, ['morning', 'evening', 'nudge'], true)) {
            $this->error("Invalid brief type '{$type}'. Expected: morning, evening, or nudge.");

            return self::FAILURE;
        }

        if ($type === 'morning') {
            $res = $briefingService->runMorningBrief(dryRun: $dryRun, ownerOnly: $ownerOnly);
            $this->info('Morning Brief completed [' . ($dryRun ? 'DRY RUN' : 'LIVE') . ($ownerOnly ? ' · OWNER ONLY' : '') . '] — Model: ' . $res['model_used']);
            $this->line('Owner sent: ' . ($res['owner_sent'] ? 'yes' : 'no') . ' | Tokens: ' . $res['tokens_in'] . ' in / ' . $res['tokens_out'] . ' out');

            return self::SUCCESS;
        }

        if ($type === 'evening') {
            $res = $briefingService->runEveningBrief(dryRun: $dryRun);
            $this->info('Evening Wrap-Up completed [' . ($dryRun ? 'DRY RUN' : 'LIVE') . '] — Model: ' . $res['model_used']);
            $this->line('Owner sent: ' . ($res['owner_sent'] ? 'yes' : 'no') . ' | Tokens: ' . $res['tokens_in'] . ' in / ' . $res['tokens_out'] . ' out');

            return self::SUCCESS;
        }

        $res = $briefingService->runAccountabilityNudgeCycle(dryRun: $dryRun);
        $actions = $res['actions'];
        $this->info('Accountability Nudge Cycle completed [' . ($dryRun ? 'DRY RUN' : 'LIVE') . ']');
        $this->line(sprintf(
            'Evaluated: %d | Strike 1: %d | Strike 2: %d | Escalated: %d | Cooldown skipped: %d',
            $res['evaluated_candidates'],
            count($actions['strike_1']),
            count($actions['strike_2']),
            count($actions['escalated']),
            $actions['skipped_cooldown']
        ));

        return self::SUCCESS;
    }
}
