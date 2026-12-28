<?php

namespace App\Console\Commands;

use App\Services\AiEaBriefingService;
use Illuminate\Console\Command;

class EaTestBriefCommand extends Command
{
    protected $signature = 'ea:test-brief
        {--dry-run : Generate live audit & AI brief preview without sending anything to Telegram}
        {--type=morning : Brief type to test: morning | evening}
        {--with-topics : Also dispatch HQ topic kickoffs when not running in --dry-run mode}';

    protected $description = 'Verify the AI Chief of Staff (@Laleen_bot) live CRM audit and Executive Brief safely.';

    public function handle(AiEaBriefingService $briefingService): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $type = strtolower(trim((string) $this->option('type'))) === 'evening' ? 'evening' : 'morning';
        $ownerOnly = ! (bool) $this->option('with-topics');

        $this->info('Running AI Chief of Staff test brief (' . strtoupper($type) . ', ' . ($dryRun ? 'DRY RUN' : 'LIVE SEND') . ')...');

        $res = $type === 'evening'
            ? $briefingService->runEveningBrief(dryRun: $dryRun)
            : $briefingService->runMorningBrief(dryRun: $dryRun, ownerOnly: $ownerOnly);

        $this->newLine();
        $this->line('<fg=cyan>Model Used:</> ' . $res['model_used']);
        $this->line('<fg=cyan>Tokens:</> ' . $res['tokens_in'] . ' in / ' . $res['tokens_out'] . ' out');
        $this->line('<fg=cyan>Owner DM Sent:</> ' . ($dryRun ? 'Skipped (--dry-run)' : ($res['owner_sent'] ? 'Yes' : ('No — ' . ($res['owner_error'] ?: 'owner_chat_id not bound')))));
        $this->newLine();
        $this->line('---------------- BRIEF PREVIEW ----------------');
        $this->line(strip_tags((string) $res['owner_brief_html']));
        $this->line('-----------------------------------------------');

        return self::SUCCESS;
    }
}
