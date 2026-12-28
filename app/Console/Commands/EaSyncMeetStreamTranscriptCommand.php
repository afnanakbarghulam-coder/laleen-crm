<?php

namespace App\Console\Commands;

use App\Models\AiEaMeeting;
use App\Services\Ea\MeetStreamService;
use Illuminate\Console\Command;

class EaSyncMeetStreamTranscriptCommand extends Command
{
    protected $signature = 'ea:sync-meetstream-transcript
        {meeting_id? : Optional AiEaMeeting ID (defaults to the latest MeetStream meeting)}
        {--force : Force resending the Owner DM brief even if a brief was previously sent}';

    protected $description = 'Fetch MeetStream getBotDetail + getTranscript for a meeting, print HTTP statuses & JSON keys, and send the executive brief if lines exist.';

    public function handle(MeetStreamService $meetStream): int
    {
        $meetingIdArg = $this->argument('meeting_id');
        $force = (bool) $this->option('force');

        $meeting = $meetingIdArg !== null
            ? AiEaMeeting::find((int) $meetingIdArg)
            : AiEaMeeting::query()
                ->whereNotNull('recall_bot_id')
                ->orderByDesc('id')
                ->first();

        if (! $meeting) {
            $this->error($meetingIdArg !== null
                ? "AiEaMeeting #{$meetingIdArg} not found."
                : 'No MeetStream meeting records found.');

            return self::FAILURE;
        }

        $this->info("Syncing MeetStream transcript for Meeting #{$meeting->id}: \"{$meeting->title}\"");
        $this->line('Bot ID: ' . ($meeting->botId() ?: '(none)') . ' | Existing Transcript ID: ' . ($meeting->transcript_id ?: '(none)'));

        $result = $meetStream->syncMeetingTranscriptNow($meeting, forceSend: $force);

        if (is_array($result['detail'])) {
            $d = $result['detail'];
            $this->line(sprintf(
                'GET /bots/{id}/detail -> HTTP %s | Top-level keys: [%s] | Discovered transcript_id: %s',
                $d['http_status'] ?? 'n/a',
                implode(', ', $d['top_level_keys'] ?? []),
                $d['transcript_id'] ?: '(none)'
            ));
        } else {
            $this->warn('Skipped GET /bots/{id}/detail (no bot_id recorded on meeting).');
        }

        if (is_array($result['transcript'])) {
            $t = $result['transcript'];
            $this->line(sprintf(
                'GET /transcript/{id}/get_transcript -> HTTP %s | Ready: %s | Top-level keys: [%s] | Parsed lines: %d',
                $t['http_status'] ?? 'n/a',
                ! empty($t['ready']) ? 'yes' : 'no',
                implode(', ', $t['top_level_keys'] ?? []),
                (int) $result['parsed_lines']
            ));
        } else {
            $this->warn('Skipped GET /transcript/{id}/get_transcript (transcript_id still unavailable).');
        }

        if ($result['parsed_lines'] > 0 && $result['summarized']) {
            $this->info(sprintf(
                'Generated Gemini Executive Brief from %d transcript lines | Owner DM sent: %s | Ops tasks created: %d',
                $result['parsed_lines'],
                $result['owner_notified'] ? 'yes' : 'no',
                $result['created_ops_tasks']
            ));
        } else {
            $this->comment('No transcript lines ready yet — did NOT send an empty Owner DM brief.');
        }

        return self::SUCCESS;
    }
}
