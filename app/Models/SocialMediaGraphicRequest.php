<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

class SocialMediaGraphicRequest extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_REVISION_REQUESTED = 'revision_requested';
    public const STATUS_COMPLETED = 'completed';

    public const STATUSES = [
        self::STATUS_PENDING => 'Pending',
        self::STATUS_REVISION_REQUESTED => 'Revision Requested',
        self::STATUS_COMPLETED => 'Completed',
    ];

    public const PLATFORMS = [
        'all' => 'All Platforms',
        'instagram' => 'Instagram',
        'tiktok' => 'TikTok',
        'facebook' => 'Facebook',
    ];

    public const TIMEFRAME_HOURS = [
        '24h' => 24,
        '48h' => 48,
        '72h' => 72,
    ];

    public const TIMEFRAME_LABELS = [
        '24h' => '24 Hours',
        '48h' => '48 Hours',
        '72h' => '3 Days',
        'custom' => 'Custom',
    ];

    protected $table = 'social_media_graphic_requests';

    protected $fillable = [
        'month_key',
        'specialist_id',
        'service_id',
        'service_name',
        'description',
        'timeframe_label',
        'due_at',
        'platform',
        'status',
        'graphic_files',
        'graphic_path',
        'completed_at',
        'completed_by',
        'delivered_on_time',
        'has_revisions',
        'error_free',
        'revision_notes',
        'uploaded_to_crm',
        'requested_by',
    ];

    protected $casts = [
        'due_at' => 'datetime',
        'completed_at' => 'datetime',
        'graphic_files' => 'array',
        'delivered_on_time' => 'boolean',
        'has_revisions' => 'boolean',
        'error_free' => 'boolean',
        'uploaded_to_crm' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $model): void {
            if ($model->due_at && empty($model->month_key)) {
                $model->month_key = $model->due_at->copy()->timezone('Asia/Qatar')->format('Y-m');
            }

            if (empty($model->platform)) {
                $model->platform = 'all';
            }
        });
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class, 'service_id');
    }

    public function specialist(): BelongsTo
    {
        return $this->belongsTo(User::class, 'specialist_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function completer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }

    public function isPendingOrRevision(): bool
    {
        return in_array($this->status, [self::STATUS_PENDING, self::STATUS_REVISION_REQUESTED], true);
    }

    public function hasUploadedGraphic(): bool
    {
        return $this->isCompleted()
            || filled($this->graphic_path)
            || $this->filesList() !== [];
    }

    public function dueAtQatar(): ?Carbon
    {
        return $this->due_at?->copy()->timezone('Asia/Qatar');
    }

    public function completedAtQatar(): ?Carbon
    {
        return $this->completed_at?->copy()->timezone('Asia/Qatar');
    }

    public function isOverdue(?Carbon $now = null): bool
    {
        if ($this->isCompleted() || !$this->due_at) {
            return false;
        }

        $ref = ($now ?? now('Asia/Qatar'))->copy()->timezone('Asia/Qatar');

        return $ref->gt($this->dueAtQatar());
    }

    public function isOnTimeAndErrorFree(): bool
    {
        return $this->isCompleted()
            && $this->delivered_on_time === true
            && $this->error_free === true
            && $this->has_revisions === false;
    }

    /**
     * Normalized list of uploaded graphic file entries.
     *
     * @return list<array{path: string, original_name: string, mime: string, size: int, uploaded_at: ?string, uploaded_by: ?int}>
     */
    public function filesList(): array
    {
        $files = is_array($this->graphic_files) ? $this->graphic_files : [];
        $normalized = [];

        foreach ($files as $item) {
            if (!is_array($item) || empty($item['path'])) {
                continue;
            }
            $normalized[] = [
                'path' => (string) $item['path'],
                'original_name' => (string) ($item['original_name'] ?? basename((string) $item['path'])),
                'mime' => (string) ($item['mime'] ?? ''),
                'size' => (int) ($item['size'] ?? 0),
                'uploaded_at' => isset($item['uploaded_at']) ? (string) $item['uploaded_at'] : null,
                'uploaded_by' => isset($item['uploaded_by']) ? (int) $item['uploaded_by'] : null,
            ];
        }

        if ($normalized === [] && filled($this->graphic_path)) {
            $normalized[] = [
                'path' => (string) $this->graphic_path,
                'original_name' => basename((string) $this->graphic_path),
                'mime' => '',
                'size' => 0,
                'uploaded_at' => $this->completed_at?->toIso8601String(),
                'uploaded_by' => $this->completed_by ? (int) $this->completed_by : null,
            ];
        }

        return $normalized;
    }

    /**
     * @param  array{path?: string, mime?: string}  $file
     */
    public static function isImageFile(array $file): bool
    {
        $mime = strtolower((string) ($file['mime'] ?? ''));
        if (str_starts_with($mime, 'image/')) {
            return true;
        }

        $ext = strtolower(pathinfo((string) ($file['path'] ?? ''), PATHINFO_EXTENSION));

        return in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true);
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? ucfirst(str_replace('_', ' ', (string) $this->status));
    }

    public function platformLabel(): string
    {
        return self::PLATFORMS[$this->platform ?: 'all'] ?? ucfirst((string) $this->platform);
    }

    public function relativeDueLabel(?Carbon $now = null): string
    {
        if ($this->isCompleted()) {
            return $this->delivered_on_time ? 'Delivered On Time' : 'Delivered Late';
        }

        $due = $this->dueAtQatar();
        if (!$due) {
            return 'No deadline';
        }

        $ref = ($now ?? now('Asia/Qatar'))->copy()->timezone('Asia/Qatar');
        if ($ref->gt($due)) {
            $diffHours = (int) floor($due->diffInMinutes($ref) / 60);
            if ($diffHours < 1) {
                return 'Overdue (<1h)';
            }
            if ($diffHours < 48) {
                return "Overdue ({$diffHours}h)";
            }

            return 'Overdue (' . (int) floor($diffHours / 24) . 'd)';
        }

        $remainingMinutes = $ref->diffInMinutes($due);
        if ($remainingMinutes < 60) {
            return 'Due in ' . max(1, (int) $remainingMinutes) . 'm';
        }

        $remainingHours = (int) floor($remainingMinutes / 60);
        if ($remainingHours < 48) {
            return "Due in {$remainingHours}h";
        }

        return 'Due in ' . (int) floor($remainingHours / 24) . 'd';
    }
}
