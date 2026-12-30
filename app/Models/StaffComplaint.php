<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class StaffComplaint extends Model
{
    const CATEGORIES = [
        'Service Quality',
        'Staff Behavior',
        'Wait Time',
        'Pricing / Billing',
        'Cleanliness / Facility',
        'Product Issue',
        'Other',
    ];

    const BRANCHES = [
        'old_airport' => 'Old Airport',
        'wakrah' => 'Al Wakrah',
    ];

    protected $fillable = [
        'reference_number',
        'complaint_date',
        'complaint_time',
        'branch',
        'customer_id',
        'customer_name',
        'customer_phone',
        'appointment_id',
        'service_id',
        'services_received',
        'category',
        'description',
        'what_happened',
        'corrective_action',
        'manager_feedback',
        'is_staff_mistake',
        'resolved_at',
        'deduction_applied',
        'deduction_amount',
        'created_by',
    ];

    protected $casts = [
        'complaint_date' => 'date',
        'appointment_id' => 'integer',
        'services_received' => 'array',
        'deduction_amount' => 'float',
        'is_staff_mistake' => 'boolean',
        'resolved_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (StaffComplaint $complaint) {
            if (empty($complaint->reference_number)) {
                $complaint->reference_number = static::generateReferenceNumber($complaint->complaint_date ?? now());
            }
            if ($complaint->is_staff_mistake !== null && $complaint->resolved_at === null) {
                $complaint->resolved_at = now();
            }
        });

        static::saving(function (StaffComplaint $complaint) {
            if ($complaint->is_staff_mistake !== null && $complaint->resolved_at === null) {
                $complaint->resolved_at = now();
            } elseif ($complaint->isDirty('is_staff_mistake') && $complaint->is_staff_mistake === null && (!$complaint->exists || !$complaint->notices()->exists())) {
                $complaint->resolved_at = null;
            }
        });
    }

    /** Next sequential CMP-{year}-{3-digit} reference for the given date's year. */
    public static function generateReferenceNumber($date): string
    {
        $year = Carbon::parse($date)->year;
        $prefix = "CMP-{$year}-";
        $maxSeq = static::where('reference_number', 'like', $prefix . '%')
            ->pluck('reference_number')
            ->map(function ($ref) use ($prefix) {
                $suffix = substr((string) $ref, strlen($prefix));
                return is_numeric($suffix) ? (int) $suffix : 0;
            })
            ->max() ?? 0;

        return sprintf('CMP-%d-%03d', $year, $maxSeq + 1);
    }

    /** Staff members involved — a complaint may name more than one. */
    public function staffMembers()
    {
        return $this->belongsToMany(Staff::class, 'complaint_staff', 'staff_complaint_id', 'staff_id');
    }

    /** Alias for staffMembers() */
    public function staff()
    {
        return $this->staffMembers();
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function appointment()
    {
        return $this->belongsTo(Appointment::class);
    }

    public function service()
    {
        return $this->belongsTo(Service::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function deductions()
    {
        return $this->hasMany(StaffDeduction::class, 'complaint_id');
    }

    public function notices()
    {
        return $this->hasMany(StaffNotice::class, 'complaint_id');
    }

    public function timeLabel(): string
    {
        return $this->complaint_time ? Carbon::parse($this->complaint_time)->format('h:i A') : '—';
    }

    public function getIsResolvedAttribute(): bool
    {
        return $this->is_staff_mistake !== null || $this->notices()->exists();
    }

    /**
     * Normalize a structured services_received array into canonical entries across
     * Individual Services, Combo Offers, and Services + Freebies (preserving freebie flags).
     *
     * @param  array<int, mixed>  $items
     * @return list<array{key: string, type: string, id: ?int, name: string, is_freebie: bool, source_label: ?string}>
     */
    public static function normalizeServicesReceived(array $items): array
    {
        $normalized = [];
        $seen = [];

        foreach ($items as $raw) {
            if (!is_array($raw)) {
                continue;
            }

            $rawType = strtolower(trim((string) ($raw['type'] ?? 'service')));
            $type = match ($rawType) {
                'combo', 'combo_offer' => 'combo',
                'freebie', 'freebie_package', 'service_freebie' => 'freebie_package',
                default => 'service',
            };

            $id = (isset($raw['id']) && is_numeric($raw['id']) && (int) $raw['id'] > 0) ? (int) $raw['id'] : null;
            $name = trim((string) ($raw['name'] ?? ''));
            $isFreebie = filter_var($raw['is_freebie'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $sourceLabel = isset($raw['source_label']) && trim((string) $raw['source_label']) !== ''
                ? trim((string) $raw['source_label'])
                : null;

            if ($name === '' && $id !== null) {
                if ($type === 'service') {
                    $name = (string) (Service::whereKey($id)->value('name') ?? '');
                } elseif ($type === 'combo') {
                    $name = (string) (Combo::whereKey($id)->value('name') ?? '');
                } elseif ($type === 'freebie_package') {
                    $name = (string) (ServiceFreebiePackage::whereKey($id)->value('name') ?? '');
                }
            }

            if ($name === '') {
                continue;
            }

            $baseKey = ($id !== null ? "{$type}:{$id}" : ($type . ':' . mb_strtolower($name)));
            $key = $isFreebie ? "{$baseKey}:freebie" : $baseKey;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $normalized[] = [
                'key' => $key,
                'type' => $type,
                'id' => $id,
                'name' => $name,
                'is_freebie' => $isFreebie,
                'source_label' => $sourceLabel,
            ];
        }

        return $normalized;
    }

    /**
     * Resolve saved services_received items, seamlessly falling back to legacy service_id.
     *
     * @return list<array{key: string, type: string, id: ?int, name: string, is_freebie: bool, source_label: ?string}>
     */
    public function resolvedServicesReceived(): array
    {
        $raw = $this->services_received;
        if (is_array($raw) && !empty($raw)) {
            $clean = self::normalizeServicesReceived($raw);
            if (!empty($clean)) {
                return $clean;
            }
        }

        $legacyService = $this->relationLoaded('service') ? $this->service : $this->service()->first(['id', 'name']);
        if ($legacyService) {
            return [[
                'key' => 'service:' . $legacyService->id,
                'type' => 'service',
                'id' => (int) $legacyService->id,
                'name' => (string) $legacyService->name,
                'is_freebie' => false,
                'source_label' => null,
            ]];
        }

        return [];
    }

    /** @return list<array{key: string, type: string, id: ?int, name: string, is_freebie: bool, source_label: ?string}> */
    public function paidServicesReceived(): array
    {
        return array_values(array_filter($this->resolvedServicesReceived(), static fn (array $item): bool => !$item['is_freebie']));
    }

    /** @return list<array{key: string, type: string, id: ?int, name: string, is_freebie: bool, source_label: ?string}> */
    public function freebieServicesReceived(): array
    {
        return array_values(array_filter($this->resolvedServicesReceived(), static fn (array $item): bool => $item['is_freebie']));
    }

    public function servicesReceivedSummary(): string
    {
        $items = $this->resolvedServicesReceived();
        if (empty($items)) {
            return '—';
        }

        return implode(', ', array_map(static function (array $item): string {
            $label = $item['name'];
            if (!empty($item['is_freebie'])) {
                $label .= ' (Freebie)';
            }

            return $label;
        }, $items));
    }

    public function toEditPayload(): array
    {
        $resolvedServices = $this->resolvedServicesReceived();
        $formattedTime = '';
        if (!empty($this->complaint_time)) {
            try {
                $formattedTime = Carbon::parse($this->complaint_time)->format('H:i');
            } catch (\Throwable) {
                $formattedTime = substr((string) $this->complaint_time, 0, 5);
            }
        }

        return array_merge($this->only([
            'id', 'reference_number', 'branch', 'customer_id', 'customer_name',
            'customer_phone', 'appointment_id', 'service_id', 'category', 'description',
            'what_happened', 'corrective_action', 'manager_feedback', 'is_staff_mistake',
            'deduction_applied', 'deduction_amount',
        ]), [
            'what_happened' => $this->what_happened ?: $this->description,
            'description' => $this->description ?: $this->what_happened,
            'complaint_date' => $this->complaint_date->format('Y-m-d'),
            'complaint_date_label' => $this->complaint_date->format('d M Y'),
            'complaint_time' => $formattedTime,
            'time_label' => $this->timeLabel(),
            'staff_ids' => $this->staffMembers->pluck('id')->values(),
            'staff_names' => $this->staffMembers->pluck('name')->implode(', ') ?: '—',
            'services_received' => $resolvedServices,
            'paid_services_received' => array_values(array_filter($resolvedServices, static fn (array $i): bool => !$i['is_freebie'])),
            'freebie_services_received' => array_values(array_filter($resolvedServices, static fn (array $i): bool => $i['is_freebie'])),
            'service_name' => $this->servicesReceivedSummary(),
            'notice_count' => $this->notices()->count(),
        ]);
    }
}
