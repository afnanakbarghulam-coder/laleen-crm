<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

class SocialMediaDmSpotCheck extends Model
{
    protected $table = 'social_media_dm_spot_checks';

    protected $fillable = [
        'check_date',
        'month_key',
        'specialist_id',
        'platforms_checked',
        'replied_within_15_min',
        'routed_to_whatsapp_100',
        'passed',
        'notes',
        'checked_by',
    ];

    protected $casts = [
        'check_date' => 'date:Y-m-d',
        'platforms_checked' => 'array',
        'replied_within_15_min' => 'boolean',
        'routed_to_whatsapp_100' => 'boolean',
        'passed' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $model): void {
            if ($model->check_date && empty($model->month_key)) {
                $model->month_key = Carbon::parse($model->check_date)->format('Y-m');
            }
            // Strict rule: passes ONLY when BOTH <= 15 min reply SLA and 100% WhatsApp routing pass
            $model->passed = (bool) $model->replied_within_15_min && (bool) $model->routed_to_whatsapp_100;
        });
    }

    public function specialist(): BelongsTo
    {
        return $this->belongsTo(User::class, 'specialist_id');
    }

    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by');
    }

    /**
     * @return list<string>
     */
    public function normalizedPlatforms(): array
    {
        $raw = $this->platforms_checked;
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : array_map('trim', explode(',', $raw));
        }

        return array_values(array_filter(array_map(
            fn ($p) => strtolower(trim((string) $p)),
            is_array($raw) ? $raw : []
        )));
    }
}
