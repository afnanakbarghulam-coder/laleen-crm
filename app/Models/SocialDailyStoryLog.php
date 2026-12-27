<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class SocialDailyStoryLog extends Model
{
    public const DEFAULT_DAILY_TARGET = 4;

    protected $table = 'social_daily_story_logs';

    protected $fillable = [
        'brand',
        'date',
        'user_id',
        'stories_count',
        'stories_plan',
        'notes',
        'updated_by',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'stories_count' => 'integer',
        'updated_by' => 'integer',
    ];

    // Keep `date` uncast as bare 'Y-m-d' string so SQLite and MySQL string comparisons match identically.

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * Safely upsert a daily story log for `(date, user_id)`, explicitly handling nullable `user_id`
     * and preserving `stories_count` when updating only `stories_plan` (and vice versa).
     */
    public static function upsertForDate(
        string $date,
        ?int $userId,
        ?int $storiesCount = null,
        ?int $updatedBy = null,
        ?string $notes = null,
        bool $updateNotes = false,
        ?string $storiesPlan = null,
        bool $updateStoriesPlan = false
    ): self {
        $cleanDate = substr(trim($date), 0, 10);
        $cleanCount = $storiesCount !== null ? max(0, min(20, $storiesCount)) : null;
        $cleanPlan = $updateStoriesPlan
            ? (filled($storiesPlan) ? trim((string) $storiesPlan) : null)
            : null;

        return DB::transaction(function () use ($cleanDate, $userId, $cleanCount, $updatedBy, $notes, $updateNotes, $cleanPlan, $updateStoriesPlan): self {
            $query = self::query()->where('date', $cleanDate);
            if ($userId === null) {
                $query->whereNull('user_id');
            } else {
                $query->where('user_id', $userId);
            }

            $existing = $query->orderBy('id')->first();

            if ($existing) {
                if ($cleanCount !== null) {
                    $existing->stories_count = $cleanCount;
                }
                if ($updateStoriesPlan) {
                    $existing->stories_plan = $cleanPlan;
                }
                $existing->updated_by = $updatedBy;
                if ($updateNotes) {
                    $existing->notes = filled($notes) ? trim((string) $notes) : null;
                }
                $existing->save();

                return $existing;
            }

            return self::create([
                'date' => $cleanDate,
                'user_id' => $userId,
                'stories_count' => $cleanCount ?? 0,
                'stories_plan' => $updateStoriesPlan ? $cleanPlan : null,
                'notes' => filled($notes) ? trim((string) $notes) : null,
                'updated_by' => $updatedBy,
            ]);
        });
    }
}
