<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

class SocialMediaDriveAudit extends Model
{
    protected $table = 'social_media_drive_audits';

    protected $fillable = [
        'audit_date',
        'month_key',
        'specialist_id',
        'passed',
        'unfiled_clips_count',
        'within_48h_sla',
        'notes',
        'checked_by',
    ];

    protected $attributes = [
        'unfiled_clips_count' => 0,
        'within_48h_sla' => true,
        'passed' => true,
    ];

    protected $casts = [
        'audit_date' => 'date:Y-m-d',
        'passed' => 'boolean',
        'unfiled_clips_count' => 'integer',
        'within_48h_sla' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $model): void {
            if ($model->audit_date && empty($model->month_key)) {
                $model->month_key = Carbon::parse($model->audit_date)->format('Y-m');
            }

            $model->unfiled_clips_count = max(0, (int) ($model->unfiled_clips_count ?? 0));
            $model->within_48h_sla = $model->within_48h_sla === null ? true : (bool) $model->within_48h_sla;
            $model->passed = $model->within_48h_sla && $model->unfiled_clips_count === 0;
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
}
