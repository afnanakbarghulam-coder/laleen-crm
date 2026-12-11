<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class AgentShiftLog extends Model
{
    public const SHIFT_TIMEZONE = 'Asia/Qatar';

    public const STANDARD_SHIFT_MINUTES = 450; // 7.5 hours

    const SHIFTS = [
        'morning' => 'Morning',
        'evening' => 'Evening',
    ];

    protected $fillable = [
        'user_id',
        'date',
        'shift',
        'check_in_time',
        'check_out_time',
        'created_by',
    ];

    protected $casts = [
        'date' => 'date',
    ];

    public function agent()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * The agent's exact check-in timestamp on this date. A booking is only
     * attributed to this shift if it falls strictly between this and
     * windowEnd() — no fixed 07:00/14:30-style clock assumption.
     */
    public function windowStart(): Carbon
    {
        return Carbon::parse($this->date->format('Y-m-d'), self::SHIFT_TIMEZONE)
            ->setTimeFromTimeString($this->check_in_time);
    }

    /**
     * The agent's exact check-out timestamp on this date (defaults to end of day if still clocked in).
     */
    public function windowEnd(): Carbon
    {
        $qatarDay = Carbon::parse($this->date->format('Y-m-d'), self::SHIFT_TIMEZONE);

        if (empty($this->check_out_time)) {
            return $qatarDay->endOfDay();
        }

        return $qatarDay->setTimeFromTimeString($this->check_out_time);
    }

    public function workedMinutes(): ?int
    {
        if (empty($this->check_in_time) || empty($this->check_out_time)) {
            return null;
        }

        $start = $this->windowStart();
        $end = $this->windowEnd();
        if ($end->lt($start)) {
            $end = $end->copy()->addDay();
        }

        return max(0, (int) $start->diffInMinutes($end));
    }

    public function workedHoursFormatted(): ?string
    {
        $minutes = $this->workedMinutes();
        if ($minutes === null) {
            return null;
        }

        return self::formatDurationMinutes($minutes);
    }

    public function hoursStatus(): ?string
    {
        $minutes = $this->workedMinutes();
        if ($minutes === null) {
            return null;
        }

        return $minutes >= self::STANDARD_SHIFT_MINUTES ? 'full' : 'short';
    }

    public function elapsedMinutes(?Carbon $now = null): ?int
    {
        if (empty($this->check_in_time) || !empty($this->check_out_time)) {
            return null;
        }

        $ref = ($now ? $now->copy() : now(self::SHIFT_TIMEZONE))->timezone(self::SHIFT_TIMEZONE);
        $start = $this->windowStart();

        return max(0, (int) $start->diffInMinutes($ref, false));
    }

    public static function formatDurationMinutes(int $minutes): string
    {
        $minutes = max(0, $minutes);
        $hours = intdiv($minutes, 60);
        $mins = $minutes % 60;

        if ($hours === 0) {
            return "{$mins}m";
        }
        if ($mins === 0) {
            return "{$hours}h";
        }

        return "{$hours}h {$mins}m";
    }

    /**
     * Compact payload for the edit-modal JS. A single-argument call (no
     * inline array literal) so Blade's @json directive — which naively
     * explode(',')s its expression — doesn't truncate on commas.
     */
    public function toEditPayload(): array
    {
        return $this->only(['id', 'date', 'user_id', 'shift', 'check_in_time', 'check_out_time']);
    }
}
