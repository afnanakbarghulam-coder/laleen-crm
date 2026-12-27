<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MonthlyStoryDay extends Model
{
    protected $table = 'monthly_story_days';

    protected $fillable = [
        'brand',
        'day_number',
        'scheduled_date',
        'phase',
        'theme',
        'stack_code',
        'dm_keyword',
        'notes',
        'import_id',
    ];

    protected $casts = [
        'day_number' => 'integer',
        'import_id' => 'integer',
    ];

    // Keep `scheduled_date` uncast as bare 'Y-m-d' string for clean MySQL + SQLite comparisons

    public function slots(): HasMany
    {
        return $this->hasMany(MonthlyStorySlot::class, 'monthly_story_day_id')
            ->orderBy('slot_number');
    }

    public function importRecord(): BelongsTo
    {
        return $this->belongsTo(ContentPlanImport::class, 'import_id');
    }

    public function dateString(): string
    {
        return substr(trim((string) $this->scheduled_date), 0, 10);
    }
}
