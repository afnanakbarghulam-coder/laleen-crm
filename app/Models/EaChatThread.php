<?php

namespace App\Models;

use App\Services\OpsAuditService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

class EaChatThread extends Model
{
    public const DEFAULT_TITLE = 'New Chat';

    protected $table = 'ea_chat_threads';

    protected $fillable = [
        'user_id',
        'title',
        'summary',
        'summarized_messages_count',
        'last_message_at',
        'archived_at',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'summarized_messages_count' => 'integer',
        'last_message_at' => 'datetime',
        'archived_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(EaChatMessage::class, 'thread_id')->orderBy('id');
    }

    public function latestMessage(): HasOne
    {
        return $this->hasOne(EaChatMessage::class, 'thread_id')->latestOfMany('id');
    }

    public function scopeForUser(Builder $query, User|int $user): Builder
    {
        $userId = $user instanceof User ? (int) $user->id : (int) $user;

        return $query->where('user_id', $userId);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('archived_at');
    }

    public function scopeOrderByRecentActivity(Builder $query): Builder
    {
        return $query
            ->orderByRaw('COALESCE(last_message_at, updated_at, created_at) DESC')
            ->orderByDesc('id');
    }

    public function scopeRecentSummarizedForUser(
        Builder $query,
        User|int $user,
        ?int $excludeThreadId = null,
        int $limit = 5
    ): Builder {
        $query
            ->forUser($user)
            ->active()
            ->whereNotNull('summary')
            ->where('summary', '!=', '');

        if ($excludeThreadId !== null && $excludeThreadId > 0) {
            $query->where('id', '!=', $excludeThreadId);
        }

        return $query
            ->orderByRecentActivity()
            ->limit(max(1, $limit));
    }

    public function activityDateLabelAst(?Carbon $nowQatar = null): string
    {
        $ts = ($this->last_message_at ?? $this->updated_at ?? $this->created_at);
        if (! $ts) {
            return '';
        }

        $local = $ts->copy()->timezone(OpsAuditService::TIMEZONE);
        $now = $nowQatar
            ? $nowQatar->copy()->timezone(OpsAuditService::TIMEZONE)
            : now(OpsAuditService::TIMEZONE);

        if ($local->isSameDay($now)) {
            return 'Today, ' . $local->format('g:i A');
        }

        if ($local->isSameDay($now->copy()->subDay())) {
            return 'Yesterday';
        }

        if ($local->year === $now->year) {
            return $local->format('j M');
        }

        return $local->format('j M Y');
    }

    /**
     * Compact JSON representation for the History dropdown and API responses.
     *
     * @return array<string, mixed>
     */
    public function toApiSummaryArray(?Carbon $nowQatar = null): array
    {
        $count = isset($this->messages_count)
            ? (int) $this->messages_count
            : ($this->relationLoaded('messages') ? $this->messages->count() : $this->messages()->count());

        $activityTs = $this->last_message_at ?? $this->updated_at ?? $this->created_at;

        return [
            'id' => (int) $this->id,
            'user_id' => (int) $this->user_id,
            'title' => trim((string) ($this->title ?: self::DEFAULT_TITLE)),
            'summary' => $this->summary ? (string) $this->summary : null,
            'messages_count' => $count,
            'last_message_at' => $this->last_message_at?->toIso8601String(),
            'activity_at' => $activityTs?->toIso8601String(),
            'date_label' => $this->activityDateLabelAst($nowQatar),
            'archived_at' => $this->archived_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
