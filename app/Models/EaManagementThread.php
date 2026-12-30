<?php

namespace App\Models;

use App\Services\OpsAuditService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class EaManagementThread extends Model
{
    public const CATEGORY_MORNING_BRIEF = 'morning_brief';
    public const CATEGORY_SLA_BREACH = 'sla_breach';
    public const CATEGORY_POS_AUDIT = 'pos_audit';
    public const CATEGORY_LEAD_BACKLOG = 'lead_backlog';
    public const CATEGORY_OPS_TASK = 'ops_task';
    public const CATEGORY_KPI_REVIEW = 'kpi_review';
    public const CATEGORY_BLOCKER = 'blocker';
    public const CATEGORY_MONTHLY_PREP = 'monthly_prep';
    public const CATEGORY_GOOGLE_REVIEWS_CHECKIN = 'google_reviews_checkin';

    public const CATEGORIES = [
        self::CATEGORY_MORNING_BRIEF => 'Morning Shift Brief',
        self::CATEGORY_SLA_BREACH => 'SLA Breach',
        self::CATEGORY_POS_AUDIT => 'POS Checkout Audit',
        self::CATEGORY_LEAD_BACKLOG => 'Lead Backlog',
        self::CATEGORY_OPS_TASK => 'Overdue Ops Task',
        self::CATEGORY_KPI_REVIEW => 'Weekly KPI Review',
        self::CATEGORY_BLOCKER => 'Staff Blocker',
        self::CATEGORY_MONTHLY_PREP => 'Monthly Sales & Marketing Prep',
        self::CATEGORY_GOOGLE_REVIEWS_CHECKIN => 'Google Reviews Check-In',
    ];

    public const STATUS_ACTION_REQUIRED = 'action_required';
    public const STATUS_AWAITING_VERIFICATION = 'awaiting_verification';
    public const STATUS_RESOLVED = 'resolved';
    public const STATUS_ESCALATED = 'escalated';

    public const STATUSES = [
        self::STATUS_ACTION_REQUIRED => 'Action Required',
        self::STATUS_AWAITING_VERIFICATION => 'Awaiting Verification',
        self::STATUS_ESCALATED => 'Escalated',
        self::STATUS_RESOLVED => 'Resolved',
    ];

    public const PRIORITY_NORMAL = 'normal';
    public const PRIORITY_HIGH = 'high';
    public const PRIORITY_CRITICAL = 'critical';

    public const PRIORITIES = [
        self::PRIORITY_NORMAL => 'Normal',
        self::PRIORITY_HIGH => 'High',
        self::PRIORITY_CRITICAL => 'Critical',
    ];

    protected $table = 'ea_management_threads';

    protected $fillable = [
        'staff_user_id',
        'category',
        'title',
        'status',
        'priority',
        'related_task_id',
        'idempotency_key',
        'due_at',
        'last_ea_message_at',
        'last_staff_reply_at',
        'escalated_at',
        'escalation_reason',
        'is_test',
    ];

    protected $casts = [
        'staff_user_id' => 'integer',
        'related_task_id' => 'integer',
        'due_at' => 'datetime',
        'last_ea_message_at' => 'datetime',
        'last_staff_reply_at' => 'datetime',
        'escalated_at' => 'datetime',
        'is_test' => 'boolean',
    ];

    public function staffUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'staff_user_id');
    }

    public function relatedTask(): BelongsTo
    {
        return $this->belongsTo(OpsActionItem::class, 'related_task_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(EaManagementMessage::class, 'thread_id')->orderBy('id');
    }

    public function latestMessage(): HasOne
    {
        return $this->hasOne(EaManagementMessage::class, 'thread_id')->latestOfMany('id');
    }

    public function scopeProduction(Builder $query): Builder
    {
        return $query->where('is_test', false);
    }

    public function scopeTestMode(Builder $query): Builder
    {
        return $query->where('is_test', true);
    }

    public function scopeForStaff(Builder $query, User|int $user): Builder
    {
        $id = $user instanceof User ? (int) $user->id : $user;

        return $query->where('staff_user_id', $id);
    }

    public function scopeActionRequired(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTION_REQUIRED);
    }

    public function scopeNeedsStaffAttention(Builder $query): Builder
    {
        return $query->whereIn('status', [self::STATUS_ACTION_REQUIRED, self::STATUS_ESCALATED]);
    }

    /**
     * All threads that are formally escalated OR still unresolved past their `due_at` deadline.
     */
    public function scopeEscalatedOrOverdue(Builder $query): Builder
    {
        $now = now();

        return $query->where(function (Builder $q) use ($now) {
            $q->where('status', self::STATUS_ESCALATED)
                ->orWhere(function (Builder $sub) use ($now) {
                    $sub->where('status', '!=', self::STATUS_RESOLVED)
                        ->whereNotNull('due_at')
                        ->where('due_at', '<=', $now);
                });
        });
    }

    /**
     * Open threads that are NOT resolved, NOT formally escalated, and STILL within their SLA deadline.
     * Mutually exclusive with `scopeEscalatedOrOverdue()` and `status = 'resolved'`.
     */
    public function scopePendingWithinSla(Builder $query): Builder
    {
        $now = now();

        return $query
            ->whereNotIn('status', [self::STATUS_RESOLVED, self::STATUS_ESCALATED])
            ->where(function (Builder $q) use ($now) {
                $q->whereNull('due_at')
                    ->orWhere('due_at', '>', $now);
            });
    }

    public function isOverdue(?\DateTimeInterface $now = null): bool
    {
        if ($this->status === self::STATUS_RESOLVED || ! $this->due_at) {
            return false;
        }

        return $this->due_at->lte($now ?? now());
    }

    public function isEffectivelyEscalated(?\DateTimeInterface $now = null): bool
    {
        return $this->status === self::STATUS_ESCALATED || $this->isOverdue($now);
    }

    public function isPendingWithinSla(?\DateTimeInterface $now = null): bool
    {
        return $this->status !== self::STATUS_RESOLVED && ! $this->isEffectivelyEscalated($now);
    }

    public function effectiveStatus(?\DateTimeInterface $now = null): string
    {
        return $this->isEffectivelyEscalated($now) ? self::STATUS_ESCALATED : (string) $this->status;
    }

    public function effectiveStatusLabel(?\DateTimeInterface $now = null): string
    {
        $status = $this->effectiveStatus($now);

        return self::STATUSES[$status] ?? ucwords(str_replace('_', ' ', $status));
    }

    public function scopeInboxOrdered(Builder $query): Builder
    {
        return $query
            ->orderByRaw("CASE status WHEN 'action_required' THEN 1 WHEN 'escalated' THEN 2 WHEN 'awaiting_verification' THEN 3 WHEN 'resolved' THEN 4 ELSE 5 END ASC")
            ->orderByRaw("CASE priority WHEN 'critical' THEN 1 WHEN 'high' THEN 2 ELSE 3 END ASC")
            ->orderByDesc('updated_at')
            ->orderByDesc('id');
    }

    public function categoryLabel(): string
    {
        return self::CATEGORIES[$this->category] ?? ucwords(str_replace('_', ' ', (string) $this->category));
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ucwords(str_replace('_', ' ', (string) $this->status));
    }

    public function dueLabelAst(): ?string
    {
        if (! $this->due_at) {
            return null;
        }

        return $this->due_at->copy()->timezone(OpsAuditService::TIMEZONE)->format('D, j M · g:i A') . ' AST';
    }

    /**
     * Compact relative due / SLA countdown string for minimal thread cards (e.g., "Due in 4h", "3h overdue").
     */
    public function slaCountdownLabel(?\Illuminate\Support\Carbon $nowQatar = null): ?string
    {
        if (! $this->due_at) {
            return null;
        }

        $now = ($nowQatar ? $nowQatar->copy()->timezone(OpsAuditService::TIMEZONE) : now(OpsAuditService::TIMEZONE));
        $due = $this->due_at->copy()->timezone(OpsAuditService::TIMEZONE);

        if ($this->status === self::STATUS_RESOLVED) {
            return 'Closed · ' . $due->format('j M');
        }

        $diffMins = (int) $now->diffInMinutes($due, false);
        if ($diffMins <= 0) {
            return $this->formatDurationShort(abs($diffMins)) . ' overdue';
        }

        return 'Due in ' . $this->formatDurationShort($diffMins);
    }

    /**
     * Clear SLA breach duration label for escalated / overdue threads (e.g., "2h 15m overdue" or "Escalated 40m ago").
     */
    public function slaBreachDurationLabel(?\Illuminate\Support\Carbon $nowQatar = null): ?string
    {
        $now = ($nowQatar ? $nowQatar->copy()->timezone(OpsAuditService::TIMEZONE) : now(OpsAuditService::TIMEZONE));

        if ($this->status !== self::STATUS_RESOLVED && $this->due_at && $this->due_at->lte($now)) {
            $mins = max(1, (int) $this->due_at->copy()->timezone(OpsAuditService::TIMEZONE)->diffInMinutes($now));

            return $this->formatDurationShort($mins) . ' past SLA';
        }

        if ($this->status === self::STATUS_ESCALATED && $this->escalated_at) {
            $mins = max(1, (int) $this->escalated_at->copy()->timezone(OpsAuditService::TIMEZONE)->diffInMinutes($now));

            return 'Escalated ' . $this->formatDurationShort($mins) . ' ago';
        }

        return null;
    }

    protected function formatDurationShort(int $totalMinutes): string
    {
        $mins = max(1, $totalMinutes);
        if ($mins < 60) {
            return "{$mins}m";
        }
        $hours = intdiv($mins, 60);
        $remMins = $mins % 60;
        if ($hours < 24) {
            return $remMins > 0 && $hours < 6 ? "{$hours}h {$remMins}m" : "{$hours}h";
        }
        $days = intdiv($hours, 24);
        $remHours = $hours % 24;

        return $remHours > 0 ? "{$days}d {$remHours}h" : "{$days}d";
    }

    /**
     * Return the most recent EA message metadata (telemetry snapshot, DB verification, or escalation preview).
     *
     * @return array<string, mixed>
     */
    public function latestEaMetadata(): array
    {
        $eaMsg = $this->relationLoaded('messages')
            ? $this->messages->where('sender_type', EaManagementMessage::SENDER_EA)->last()
            : $this->messages()->where('sender_type', EaManagementMessage::SENDER_EA)->orderByDesc('id')->first();

        return is_array($eaMsg?->metadata) ? $eaMsg->metadata : [];
    }
}
