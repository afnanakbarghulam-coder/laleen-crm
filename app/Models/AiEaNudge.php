<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiEaNudge extends Model
{
    public const CATEGORIES = [
        'ops_tracker' => 'Ops Tracker',
        'chat_leads' => 'Chat & Leads',
        'content_delivery' => 'Content Delivery',
        'paid_ads' => 'Paid Ads Alignment',
        'booking_pipeline' => 'Booking Pipeline',
    ];

    public const STATUS_PENDING = 'pending';
    public const STATUS_ACKNOWLEDGED = 'acknowledged';
    public const STATUS_COMPLETED_PENDING_REVIEW = 'completed_pending_review';
    public const STATUS_VERIFIED = 'verified';
    public const STATUS_ESCALATED = 'escalated';

    public const STATUSES = [
        self::STATUS_PENDING => 'Pending',
        self::STATUS_ACKNOWLEDGED => 'Acknowledged',
        self::STATUS_COMPLETED_PENDING_REVIEW => 'Completed (Pending Review)',
        self::STATUS_VERIFIED => 'Verified',
        self::STATUS_ESCALATED => 'Escalated',
    ];

    public const OPEN_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_ACKNOWLEDGED,
    ];

    protected $table = 'ai_ea_nudges';

    protected $fillable = [
        'ops_task_id',
        'category',
        'reference_key',
        'title',
        'assigned_staff_id',
        'topic_key',
        'telegram_chat_id',
        'telegram_message_id',
        'strike_count',
        'status',
        'awaiting_reply_type',
        'last_nudged_at',
        'escalated_at',
        'review_remark',
    ];

    protected $casts = [
        'ops_task_id' => 'integer',
        'assigned_staff_id' => 'integer',
        'telegram_chat_id' => 'integer',
        'telegram_message_id' => 'integer',
        'strike_count' => 'integer',
        'last_nudged_at' => 'datetime',
        'escalated_at' => 'datetime',
    ];

    public function opsTask(): BelongsTo
    {
        return $this->belongsTo(OpsActionItem::class, 'ops_task_id');
    }

    public function assignedStaff(): BelongsTo
    {
        return $this->belongsTo(AiEaStaffMapping::class, 'assigned_staff_id');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN_STATUSES, true);
    }

    public function requiresReviewRemark(): bool
    {
        return $this->category === 'ops_tracker' || $this->ops_task_id !== null;
    }
}
