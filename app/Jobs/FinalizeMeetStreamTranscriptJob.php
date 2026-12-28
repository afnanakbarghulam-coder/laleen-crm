<?php

namespace App\Jobs;

use App\Services\Ea\MeetStreamService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Delayed fallback check (45s after `bot.done`) to finalize a MeetStream.ai meeting
 * transcript + Gemini Executive Brief if `transcription.processed` / `bot.transcriptionready`
 * webhook never arrived.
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
