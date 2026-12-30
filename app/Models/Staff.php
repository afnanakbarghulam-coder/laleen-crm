<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class Staff extends Model
{
    use HasFactory;

    public const DEFAULT_CONTRACT_PIN = '2456';

    public const PHYSICAL_BRANCHES = ['old_airport', 'wakrah', 'both'];

    public const REMOTE_ROLES = [
        'agent',
        'sales_coordinator',
        'ops_lead',
        'marketing_specialist',
        'social_media_editor',
        'social_media_agent',
        'social_media_specialist',
        'legal_team',
    ];

    public const BRANCH_ROLES = [
        'salon_manager',
        'salon_staff',
    ];

    protected $table = 'staff';

    protected $hidden = [
        'contract_pin',
    ];

    protected $fillable = [
        'name',
        'first_name',
        'last_name',
        'email',
        'phone',
        'birthday',
        'address_line1',
        'city',
        'country',
        'emergency_contact_name',
        'emergency_contact_phone',
        'emergency_contact_relationship',
        'branch',
        'is_remote',
        'annual_leave_days',
        'sick_leave_days',
        'skills',
        'working_hours',
        'weekly_off',
        'availability_status',
        'off_from',
        'off_to',
        'profile_picture',
        'bookable',
        'start_date',
        'end_date',
        'employment_type',
        'staff_member_id',
        'internal_notes',
        'hourly_wage',
        'commission_rate',
        'base_salary',
        'user_id',
        'contract_pin',
    ];

    protected $casts = [
        'skills' => 'array',
        'working_hours' => 'array',
        'weekly_off' => 'array',
        'is_remote' => 'boolean',
        'annual_leave_days' => 'integer',
        'sick_leave_days' => 'integer',
        'bookable' => 'boolean',
        'birthday' => 'date',
        'start_date' => 'date',
        'end_date' => 'date',
    ];

    public static function isRemoteRole(?string $role): bool
    {
        return in_array(strtolower(trim((string) $role)), self::REMOTE_ROLES, true);
    }

    public function isLeaveEligible(): bool
    {
        if ($this->user_id) {
            $linkedUser = $this->relationLoaded('user') ? $this->user : $this->user()->first();
            if ($linkedUser) {
                return $linkedUser->isLeaveEligible();
            }
        }

        return !$this->isRemote();
    }

    public function isRemote(): bool
    {
        if ((bool) ($this->attributes['is_remote'] ?? false)) {
            return true;
        }

        $rawBranch = strtolower(trim((string) ($this->attributes['branch'] ?? '')));

        return $rawBranch === '' || $rawBranch === 'remote';
    }

    /**
     * Whether this staff member is physical branch salon staff (Old Airport / Al Wakrah / Both)
     * eligible for Scheduled Shifts — strictly excluding Remote team members and remote-only CRM roles.
     */
    public function isBranchSalonStaff(): bool
    {
        if ($this->isRemote()) {
            return false;
        }

        $rawBranch = strtolower(trim((string) ($this->attributes['branch'] ?? '')));
        if (!in_array($rawBranch, self::PHYSICAL_BRANCHES, true)) {
            return false;
        }

        if ($this->user_id) {
            $linkedUser = $this->relationLoaded('user') ? $this->user : $this->user()->first(['id', 'role', 'additional_roles']);
            if ($linkedUser) {
                if ($linkedUser->isAdmin()) {
                    return false;
                }
                if (self::isRemoteRole($linkedUser->role)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Scope strictly to physical branch salon staff (Old Airport & Al Wakrah), excluding all remote team members.
     */
    public function scopeBranchSalonStaff($query)
    {
        return $query
            ->where(function ($q) {
                $q->where('is_remote', false)->orWhereNull('is_remote');
            })
            ->whereIn('branch', self::PHYSICAL_BRANCHES)
            ->whereDoesntHave('user', function ($uq) {
                $uq->whereIn(DB::raw("LOWER(TRIM(COALESCE(role, '')))"), array_merge(self::REMOTE_ROLES, ['admin', 'owner', 'super_admin']));
            });
    }

    public function getLocationLabelAttribute(): string
    {
        if ($this->isRemote()) {
            return 'Remote';
        }

        return match (strtolower(trim((string) $this->branch))) {
            'old_airport' => 'Old Airport',
            'wakrah', 'al_wakrah' => 'Al Wakrah',
            'both' => 'Old Airport & Al Wakrah',
            default => 'Remote',
        };
    }

    public function getBranchKeyAttribute(): string
    {
        if ($this->isRemote()) {
            return 'remote';
        }

        $raw = strtolower(trim((string) $this->branch));

        return match ($raw) {
            'wakrah', 'al_wakrah' => 'wakrah',
            'both' => 'both',
            'old_airport' => 'old_airport',
            default => 'remote',
        };
    }

    public function appointments()
    {
        return $this->hasMany(Appointment::class, 'staff_id');
    }

    public function appointmentServices()
    {
        return $this->hasMany(AppointmentService::class, 'staff_id');
    }

    public function saleItems()
    {
        return $this->hasMany(SaleItem::class, 'staff_id');
    }

    public function staffBlocks()
    {
        return $this->hasMany(StaffBlock::class, 'staff_id');
    }

    public function upsells()
    {
        return $this->hasMany(AppointmentUpsell::class);
    }

    /**
     * Bookable in-salon staff who are currently employed (no end date, or an end date
     * that hasn't passed yet) — excludes Remote staff and Chat Agents so they never
     * leak into Enhanced Calendar columns, specialist pickers, or salon upsells.
     */
    public function scopeActive($query)
    {
        $today = now('Asia/Qatar')->toDateString();

        return $query->where('bookable', true)
            ->where(function ($q) {
                $q->where('is_remote', false)->orWhereNull('is_remote');
            })
            ->whereIn('branch', self::PHYSICAL_BRANCHES)
            ->whereDoesntHave('user', function ($uq) {
                $uq->whereIn(DB::raw("LOWER(TRIM(COALESCE(role, '')))"), self::REMOTE_ROLES);
            })
            ->where(function ($q) use ($today) {
                $q->whereNull('start_date')->orWhereDate('start_date', '<=', $today);
            })
            ->where(function ($q) use ($today) {
                $q->whereNull('end_date')->orWhereDate('end_date', '>=', $today);
            });
    }

    /**
     * Salon staff eligible for weekly Monday Branch Manager evaluations as of $asOfDate.
     * Includes absent / sick / on-leave stylists, while excluding Remote staff, non-stylist
     * CRM roles (chat agents, ops_lead, sales_coordinator, salon_manager, admins, owners, super_admins, managers)
     * and Branch Managers (Ahana, Rhea).
     */
    public function scopeSalonEvaluatable($query, ?string $branch = null, $asOfDate = null)
    {
        $dateStr = $asOfDate
            ? Carbon::parse($asOfDate)->toDateString()
            : now('Asia/Qatar')->toDateString();

        return $query
            ->where('bookable', true)
            ->where(function ($q) {
                $q->where('is_remote', false)->orWhereNull('is_remote');
            })
            ->whereIn('branch', self::PHYSICAL_BRANCHES)
            ->when($branch, fn ($q) => $q->whereIn('branch', [$branch, 'both']))
            ->where(function ($q) use ($dateStr) {
                $q->whereNull('start_date')->orWhereDate('start_date', '<=', $dateStr);
            })
            ->where(function ($q) use ($dateStr) {
                $q->whereNull('end_date')->orWhereDate('end_date', '>=', $dateStr);
            })
            ->whereDoesntHave('user', function ($uq) {
                $uq->whereIn(DB::raw("LOWER(TRIM(COALESCE(role, '')))"), [
                    'agent',
                    'sales_coordinator',
                    'ops_lead',
                    'marketing_specialist',
                    'social_media_editor',
                    'social_media_agent',
                    'social_media_specialist',
                    'legal_team',
                    'salon_manager',
                    'admin',
                    'owner',
                    'super_admin',
                    'manager',
                ])
                ->orWhereRaw("LOWER(TRIM(COALESCE(name, ''))) = 'ahana'")
                ->orWhereRaw("LOWER(TRIM(COALESCE(name, ''))) LIKE 'ahana %'")
                ->orWhereRaw("LOWER(TRIM(COALESCE(name, ''))) LIKE '% ahana'")
                ->orWhereRaw("LOWER(TRIM(COALESCE(name, ''))) LIKE '% ahana %'")
                ->orWhereRaw("LOWER(TRIM(COALESCE(name, ''))) = 'rhea'")
                ->orWhereRaw("LOWER(TRIM(COALESCE(name, ''))) LIKE 'rhea %'")
                ->orWhereRaw("LOWER(TRIM(COALESCE(name, ''))) LIKE '% rhea'")
                ->orWhereRaw("LOWER(TRIM(COALESCE(name, ''))) LIKE '% rhea %'");
            })
            ->whereRaw("LOWER(TRIM(COALESCE(name, ''))) != 'ahana'")
            ->whereRaw("LOWER(TRIM(COALESCE(name, ''))) NOT LIKE 'ahana %'")
            ->whereRaw("LOWER(TRIM(COALESCE(name, ''))) NOT LIKE '% ahana'")
            ->whereRaw("LOWER(TRIM(COALESCE(name, ''))) NOT LIKE '% ahana %'")
            ->whereRaw("LOWER(TRIM(COALESCE(name, ''))) != 'rhea'")
            ->whereRaw("LOWER(TRIM(COALESCE(name, ''))) NOT LIKE 'rhea %'")
            ->whereRaw("LOWER(TRIM(COALESCE(name, ''))) NOT LIKE '% rhea'")
            ->whereRaw("LOWER(TRIM(COALESCE(name, ''))) NOT LIKE '% rhea %'");
    }

    public function blocks()
    {
        return $this->hasMany(StaffBlock::class);
    }

    public function services()
    {
        return $this->belongsToMany(Service::class, 'service_staff');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function shiftPatterns()
    {
        return $this->hasMany(ShiftPattern::class);
    }

    public function timeOffs()
    {
        return $this->hasMany(StaffTimeOff::class);
    }

    public function activePatternFor($date): ?ShiftPattern
    {
        return $this->shiftPatterns
            ->filter(fn ($pattern) => $pattern->coversDate($date))
            ->sortByDesc('start_date')
            ->first();
    }

    /**
     * Format a 24h time string (`10:00` or `10:00:00`) cleanly as `10:00 AM`.
     */
    public static function formatClockTime(string $time): string
    {
        $norm = strlen(trim($time)) === 5 ? trim($time) . ':00' : trim($time);
        try {
            return Carbon::createFromFormat('H:i:s', $norm)->format('g:i A');
        } catch (\Throwable) {
            return trim($time);
        }
    }

    public static function formatClockRange(string $start, string $end): string
    {
        return self::formatClockTime($start) . ' – ' . self::formatClockTime($end);
    }

    /**
     * Single source of truth for resolving a staff member's scheduled shift, weekly off day,
     * or approved leave/time-off on any given date in `Asia/Qatar`.
     *
     * @param  \Illuminate\Support\Collection<int, StaffLeave>|null  $preloadedApprovedLeaves
     * @return array{
     *     type: 'shift'|'off'|'on_leave'|'unscheduled',
     *     label: string,
     *     display: string,
     *     start_time: ?string,
     *     end_time: ?string,
     *     reason: ?string
     * }
     */
    public function resolveShiftForDate(Carbon|string $date, ?\Illuminate\Support\Collection $preloadedApprovedLeaves = null): array
    {
        $target = $date instanceof Carbon
            ? $date->copy()->timezone('Asia/Qatar')->startOfDay()
            : Carbon::parse($date, 'Asia/Qatar')->startOfDay();
        $dow = (int) $target->dayOfWeek;

        // 1. Approved StaffLeave takes precedence
        $approvedLeave = null;
        if ($preloadedApprovedLeaves !== null) {
            $approvedLeave = $preloadedApprovedLeaves->first(fn (StaffLeave $l) => $l->coversDate($target));
        } elseif (\Illuminate\Support\Facades\Schema::hasTable('staff_leaves')) {
            $approvedLeave = StaffLeave::query()
                ->where('staff_id', $this->id)
                ->approved()
                ->coveringDate($target)
                ->first();
        }
        if ($approvedLeave) {
            $lbl = $approvedLeave->leave_type === StaffLeave::TYPE_SICK ? 'Sick Leave' : 'On Leave';

            return [
                'type' => 'on_leave',
                'label' => $lbl,
                'display' => $lbl,
                'start_time' => null,
                'end_time' => null,
                'reason' => $approvedLeave->leave_type,
            ];
        }

        // 2. StaffTimeOff entries
        $timeOffs = $this->relationLoaded('timeOffs') ? $this->timeOffs : $this->timeOffs()->get();
        $timeOff = $timeOffs->first(fn ($t) => $t->coversDate($target));
        if ($timeOff) {
            $lbl = strtolower((string) $timeOff->reason) === 'sick' ? 'Sick Leave' : 'On Leave';

            return [
                'type' => 'on_leave',
                'label' => $lbl,
                'display' => $lbl,
                'start_time' => null,
                'end_time' => null,
                'reason' => (string) $timeOff->reason,
            ];
        }

        // 3. Active ShiftPattern blocks for this weekday (0=Sun .. 6=Sat)
        if (!$this->relationLoaded('shiftPatterns')) {
            $this->load('shiftPatterns.blocks');
        }
        $pattern = $this->activePatternFor($target);
        if ($pattern && $pattern->blocks->isNotEmpty()) {
            $blocks = $pattern->blocks
                ->where('day_of_week', $dow)
                ->sortBy('start_time')
                ->values();

            if ($blocks->isEmpty()) {
                return [
                    'type' => 'off',
                    'label' => 'Off Day',
                    'display' => 'Off Day',
                    'start_time' => null,
                    'end_time' => null,
                    'reason' => null,
                ];
            }

            $normalize = static function (string $t): string {
                $clean = trim($t);

                return strlen($clean) === 5 ? $clean . ':00' : $clean;
            };
            $firstStart = $normalize((string) $blocks->first()->start_time);
            $lastEnd = $normalize((string) $blocks->last()->end_time);
            $display = $blocks->map(fn ($b) => self::formatClockRange((string) $b->start_time, (string) $b->end_time))
                ->implode(' · ');

            return [
                'type' => 'shift',
                'label' => $display,
                'display' => $display,
                'start_time' => $firstStart,
                'end_time' => $lastEnd,
                'reason' => null,
            ];
        }

        // 4. Legacy weekly_off + working_hours fallback
        $legacyOff = is_array($this->weekly_off) ? $this->weekly_off : [];
        $todayNameLower = strtolower($target->format('l'));
        $isLegacyOff = collect($legacyOff)
            ->filter(fn ($d) => is_string($d) && trim($d) !== '')
            ->contains(fn ($d) => strtolower(trim($d)) === $todayNameLower);

        if ($isLegacyOff) {
            return [
                'type' => 'off',
                'label' => 'Off Day',
                'display' => 'Off Day',
                'start_time' => null,
                'end_time' => null,
                'reason' => null,
            ];
        }

        $wh = is_array($this->working_hours) ? $this->working_hours : [];
        if (!empty($wh['start']) && !empty($wh['end'])) {
            $startNorm = strlen(trim((string) $wh['start'])) === 5 ? trim((string) $wh['start']) . ':00' : trim((string) $wh['start']);
            $endNorm = strlen(trim((string) $wh['end'])) === 5 ? trim((string) $wh['end']) . ':00' : trim((string) $wh['end']);
            $display = self::formatClockRange($startNorm, $endNorm);

            return [
                'type' => 'shift',
                'label' => $display,
                'display' => $display,
                'start_time' => $startNorm,
                'end_time' => $endNorm,
                'reason' => null,
            ];
        }

        return [
            'type' => 'unscheduled',
            'label' => 'No shift set',
            'display' => 'No shift set',
            'start_time' => null,
            'end_time' => null,
            'reason' => null,
        ];
    }

    public function overtimeEntries()
    {
        return $this->hasMany(StaffOvertimeEntry::class);
    }

    public function complaints()
    {
        return $this->belongsToMany(StaffComplaint::class, 'complaint_staff', 'staff_id', 'staff_complaint_id');
    }

    public function deductions()
    {
        return $this->hasMany(StaffDeduction::class);
    }

    public function notices()
    {
        return $this->hasMany(StaffNotice::class);
    }

    public function contracts()
    {
        return $this->hasMany(StaffContract::class, 'staff_id');
    }

    public function documents()
    {
        return $this->hasMany(StaffDocument::class, 'staff_id');
    }

    public function leaves()
    {
        return $this->hasMany(StaffLeave::class, 'staff_id');
    }

    public function attendances()
    {
        return $this->hasMany(StaffAttendance::class, 'staff_id');
    }

    public function evaluations()
    {
        return $this->hasMany(KpiStaffEvaluation::class, 'staff_id');
    }

    public function setContractPin(string $pin): void
    {
        $this->forceFill([
            'contract_pin' => Hash::make($pin),
        ])->save();
    }

    public function hasCustomContractPin(): bool
    {
        return !empty($this->contract_pin);
    }

    public function verifyContractPin(string $inputPin): bool
    {
        $cleanInput = trim($inputPin);
        if (!preg_match('/^\d{4}$/', $cleanInput)) {
            return false;
        }

        $stored = (string) ($this->contract_pin ?? '');
        if ($stored === '') {
            return hash_equals(self::DEFAULT_CONTRACT_PIN, $cleanInput);
        }

        if (str_starts_with($stored, '$2y$') || str_starts_with($stored, '$2a$') || str_starts_with($stored, '$argon2')) {
            return Hash::check($cleanInput, $stored);
        }

        return hash_equals($stored, $cleanInput);
    }
}
