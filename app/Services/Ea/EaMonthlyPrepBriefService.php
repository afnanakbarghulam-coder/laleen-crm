<?php

namespace App\Services\Ea;

use App\Models\EaManagementMessage;
use App\Models\EaManagementThread;
use App\Services\OpsAuditService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Compiles Laden's (Sales & CS) and Ayan's (Paid Ads & Marketing) latest `monthly_prep`
 * thread responses for the current month into a compact Monthly Sales & Marketing Prep Brief
 * injected into MeetStream's pre-call context (`MeetStreamService` / `EaPreCallBriefBuilder`).
 */
class EaMonthlyPrepBriefService
{
    /**
     * Compile structured and formatted Monthly Sales & Marketing Prep Brief for a given month.
     *
     * @return array{
     *   has_prep: bool,
     *   month_key: string,
     *   month_label: string,
     *   idempotency_key: string,
     *   entries: list<array{
     *     thread_id: int,
     *     owner: string,
     *     track: string,
     *     status: string,
     *     due_label: string|null,
     *     submitted: bool,
     *     submitted_at: string|null,
     *     response_excerpt: string|null
     *   }>,
     *   brief: string
     * }
     */
    public function compile(?Carbon $asOfQatar = null, ?string $monthKeyOverride = null): array
    {
        $now = ($asOfQatar ? $asOfQatar->copy()->timezone(OpsAuditService::TIMEZONE) : now(OpsAuditService::TIMEZONE));

        if ($monthKeyOverride !== null && preg_match('/^\d{4}-\d{2}$/', trim($monthKeyOverride)) === 1) {
            $monthKey = trim($monthKeyOverride);
            $monthCarbon = Carbon::createFromFormat('Y-m-d', $monthKey . '-01', OpsAuditService::TIMEZONE);
        } else {
            $monthKey = $now->format('Y-m');
            $monthCarbon = $now->copy()->startOfMonth();
        }

        $monthLabel = $monthCarbon->format('F Y');
        $idempotencyKey = "monthly_prep:{$monthKey}";

        $empty = [
            'has_prep' => false,
            'month_key' => $monthKey,
            'month_label' => $monthLabel,
            'idempotency_key' => $idempotencyKey,
            'entries' => [],
            'brief' => '',
        ];

        if (! Schema::hasTable('ea_management_threads') || ! Schema::hasTable('ea_management_messages')) {
            return $empty;
        }

        $monthStartUtc = $monthCarbon->copy()->startOfMonth()->startOfDay()->utc();
        $monthEndUtc = $monthCarbon->copy()->endOfMonth()->endOfDay()->utc();

        $hasIdempotencyCol = Schema::hasColumn('ea_management_threads', 'idempotency_key');

        $threads = EaManagementThread::query()
            ->production()
            ->where('category', EaManagementThread::CATEGORY_MONTHLY_PREP)
            ->where(function ($q) use ($hasIdempotencyCol, $idempotencyKey, $monthStartUtc, $monthEndUtc) {
                if ($hasIdempotencyCol) {
                    $q->where('idempotency_key', $idempotencyKey)
                        ->orWhere(function ($sub) use ($monthStartUtc, $monthEndUtc) {
                            $sub->whereNull('idempotency_key')
                                ->whereBetween('created_at', [$monthStartUtc, $monthEndUtc]);
                        });
                } else {
                    $q->whereBetween('created_at', [$monthStartUtc, $monthEndUtc]);
                }
            })
            ->with([
                'staffUser:id,name,role,additional_roles',
                'messages' => fn ($q) => $q->where('sender_type', EaManagementMessage::SENDER_STAFF)->orderByDesc('id'),
            ])
            ->orderBy('id')
            ->get();

        if ($threads->isEmpty()) {
            return $empty;
        }

        $entries = [];
        $lines = ["MONTHLY SALES & MARKETING PREP BRIEF ({$monthLabel}):"];

        foreach ($threads as $thread) {
            $owner = trim((string) ($thread->staffUser?->name ?: 'Team Member'));
            $roles = $thread->staffUser ? $thread->staffUser->allRoles() : [];
            $isMarketing = in_array('marketing_specialist', $roles, true)
                || stripos($owner, 'ayan') !== false
                || stripos((string) $thread->title, 'paid ads') !== false;
            $track = $isMarketing ? 'Paid Ads & Marketing' : 'Sales & CS';

            $latestStaffReply = $thread->messages->first();
            $submitted = $latestStaffReply !== null && trim((string) $latestStaffReply->body) !== '';
            $excerpt = $submitted
                ? Str::limit(trim((string) preg_replace('/\s+/', ' ', (string) $latestStaffReply->body)), 360)
                : null;
            $submittedAt = $submitted && $latestStaffReply->created_at
                ? $latestStaffReply->created_at->copy()->timezone(OpsAuditService::TIMEZONE)->format('j M, g:i A') . ' AST'
                : null;

            $entries[] = [
                'thread_id' => (int) $thread->id,
                'owner' => $owner,
                'track' => $track,
                'status' => (string) $thread->status,
                'due_label' => $thread->dueLabelAst(),
                'submitted' => $submitted,
                'submitted_at' => $submittedAt,
                'response_excerpt' => $excerpt,
            ];

            if ($submitted) {
                $lines[] = "- {$owner} ({$track}, submitted {$submittedAt}): {$excerpt}";
            } else {
                $dueNote = $thread->dueLabelAst() ? "due {$thread->dueLabelAst()}" : 'deadline set';
                $lines[] = "- {$owner} ({$track}): PENDING — no prep reply submitted yet (status: {$thread->statusLabel()}, {$dueNote}).";
            }
        }

        return [
            'has_prep' => true,
            'month_key' => $monthKey,
            'month_label' => $monthLabel,
            'idempotency_key' => $idempotencyKey,
            'entries' => $entries,
            'brief' => implode("\n", $lines),
        ];
    }
}
