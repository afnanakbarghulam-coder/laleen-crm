<?php

namespace App\Console\Commands;

use App\Models\AiEaMeeting;
use App\Services\Ea\MeetStreamService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class EaSyncMeetStreamTranscriptCommand extends Command
{
    protected $signature = 'ea:sync-meetstream-transcript
        {meeting_id? : Optional AiEaMeeting ID (defaults to the latest MeetStream meeting)}
        {--pending : Sweep recently ended meetings missing summaries (enforces +30s / +90s retry window)}
        {--force : Force resending the Owner DM brief even if a brief was previously sent}
        {--dump-raw : Print truncated raw JSON payloads from MeetStream detail & transcript APIs}';

    protected $description = 'Fetch MeetStream getBotDetail + getTranscript for a meeting (or sweep pending ended calls), print HTTP statuses & JSON keys, and send the executive brief + full transcript if lines exist.';

    public function handle(MeetStreamService $meetStream): int
    {
        if ((bool) $this->option('pending')) {
            return $this->sweepPendingMeetings($meetStream);
        }

        $meetingIdArg = $this->argument('meeting_id');
        $force = (bool) $this->option('force');
        $dumpRaw = (bool) $this->option('dump-raw');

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
            if ($dumpRaw && isset($d['raw'])) {
                $this->line('RAW /detail: ' . Str::limit((string) json_encode($d['raw'], JSON_UNESCAPED_SLASHES), 2000));
            }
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
            if (! empty($t['response_shape'])) {
                $this->line('Transcript JSON shape: ' . json_encode($t['response_shape'], JSON_UNESCAPED_SLASHES));
            }
            if ($dumpRaw && array_key_exists('raw_json', $t)) {
                $this->line('RAW /get_transcript: ' . Str::limit((string) json_encode($t['raw_json'], JSON_UNESCAPED_SLASHES), 2000));
            }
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

    /**
     * Cron safety-net sweep (`--pending`): checks completed MeetStream calls missing summaries
     * so +30s / +90s transcript retries execute even if no separate queue worker daemon is running.
     */
    protected function sweepPendingMeetings(MeetStreamService $meetStream): int
    {
        if (! Schema::hasTable('ai_ea_meetings')) {
            return self::SUCCESS;
        }

        $now = now();
        $candidates = AiEaMeeting::query()
            ->where('status', AiEaMeeting::STATUS_DONE)
            ->whereNull('summary')
            ->whereNotNull('recall_bot_id')
            ->whereNotNull('ended_at')
            ->where('ended_at', '<=', $now->copy()->subSeconds(MeetStreamService::RETRY_DELAY_ATTEMPT_1_SECONDS))
            ->where('ended_at', '>=', $now->copy()->subMinutes(30))
            ->orderBy('ended_at')
            ->limit(10)
            ->get();

        foreach ($candidates as $meeting) {
            $elapsed = (int) $meeting->ended_at->diffInSeconds($now);
            $attempt = $elapsed >= (MeetStreamService::RETRY_DELAY_ATTEMPT_1_SECONDS + MeetStreamService::RETRY_DELAY_ATTEMPT_2_SECONDS)
                ? MeetStreamService::MAX_TRANSCRIPT_RETRY_ATTEMPTS
                : 1;

            $res = $meetStream->finalizePendingMeetingTranscript($meeting->id, attempt: $attempt);
            $this->line(sprintf(
                'Meeting #%d (%ds since end, attempt %d) -> summarized=%s, owner_notified=%s',
                $meeting->id,
                $elapsed,
                $attempt,
                ! empty($res['summarized']) ? 'yes' : 'no',
                ! empty($res['owner_notified']) ? 'yes' : 'no'
            ));
        }

        return self::SUCCESS;
    }
}
