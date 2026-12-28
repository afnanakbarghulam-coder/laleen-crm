<?php

namespace App\Jobs;

use App\Services\Ea\MeetStreamService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Retry/backoff job for MeetStream.ai post-call transcripts.
 *
 * Schedule when a completed bot initially has no transcript lines:
 *  - Attempt 1: +30s after call completion webhook
 *  - Attempt 2: +60s after Attempt 1 (+90s total) before ever finalizing an empty-transcript brief.
 */
class FinalizeMeetStreamTranscriptJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public function __construct(
        public readonly int $meetingId,
        public readonly int $attempt = 1
    ) {
    }

    public function handle(MeetStreamService $meetStream): void
    {
        $meetStream->finalizePendingMeetingTranscript($this->meetingId, $this->attempt);
    }
}
