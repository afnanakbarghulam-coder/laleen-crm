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

    public const CATEGORIES = [
        self::CATEGORY_MORNING_BRIEF => 'Morning Shift Brief',
        self::CATEGORY_SLA_BREACH => 'SLA Breach',
        self::CATEGORY_POS_AUDIT => 'POS Checkout Audit',
        self::CATEGORY_LEAD_BACKLOG => 'Lead Backlog',
        self::CATEGORY_OPS_TASK => 'Overdue Ops Task',
        self::CATEGORY_KPI_REVIEW => 'Weekly KPI Review',
        self::CATEGORY_BLOCKER => 'Staff Blocker',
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

    public function isOverdue(): bool
    {
        if ($this->status === self::STATUS_RESOLVED || ! $this->due_at) {
            return false;
        }

        return $this->due_at->lte(now());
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
