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
        'date',
        'user_id',
        'stories_count',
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
     * Safely upsert a daily story count for `(date, user_id)`, explicitly handling nullable `user_id`
     * so SQLite/MySQL never create duplicate `(date, NULL)` rows.
     */
    public static function upsertForDate(
        string $date,
        ?int $userId,
        int $storiesCount,
        ?int $updatedBy = null,
        ?string $notes = null,
        bool $updateNotes = false
    ): self {
        $cleanDate = substr(trim($date), 0, 10);
        $cleanCount = max(0, min(20, $storiesCount));

        return DB::transaction(function () use ($cleanDate, $userId, $cleanCount, $updatedBy, $notes, $updateNotes): self {
            $query = self::query()->where('date', $cleanDate);
            if ($userId === null) {
                $query->whereNull('user_id');
            } else {
                $query->where('user_id', $userId);
            }

            $existing = $query->orderBy('id')->first();

            if ($existing) {
                $existing->stories_count = $cleanCount;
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
                'stories_count' => $cleanCount,
                'notes' => filled($notes) ? trim((string) $notes) : null,
                'updated_by' => $updatedBy,
            ]);
        });
    }
}
