<?php

namespace App\Models;

use App\Support\ContentCalendarBrand;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MonthlyStorySlot extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_EDITED = 'edited';
    public const STATUS_READY = 'ready'; // Legacy alias mapped to Edited in UI/audits
    public const STATUS_PUBLISHED = 'published';

    public const STATUSES = [
        self::STATUS_PENDING => 'Pending',
        self::STATUS_EDITED => 'Edited',
        self::STATUS_PUBLISHED => 'Published',
        self::STATUS_READY => 'Edited',
    ];

    /**
     * Default Laleen Beauty Salon 5-Story categories (kept for backwards compatibility).
     */
    public const SLOT_TYPES = [
        1 => 'Hook',
        2 => 'Transformation',
        3 => 'Review',
        4 => 'Offer CTA',
        5 => 'Engagement',
    ];

    /**
     * Brand-aware Story Category definitions (label + semantic luxury tint tone).
     *
     * Tones:
     *  - blush  : soft blush-rose (#DDA29E)
     *  - violet : soft lavender/violet
     *  - gold   : soft warm gold/amber
     *  - coral  : soft coral/rose-gold
     *  - sky    : soft sky/teal
     *
     * @var array<string, array<int, array{label: string, tone: string}>>
     */
    public const BRAND_SLOT_CATEGORIES = [
        ContentCalendarBrand::SALON => [
            1 => ['label' => 'Hook', 'tone' => 'blush'],
            2 => ['label' => 'Transformation', 'tone' => 'violet'],
            3 => ['label' => 'Review', 'tone' => 'gold'],
            4 => ['label' => 'Offer CTA', 'tone' => 'coral'],
            5 => ['label' => 'Engagement', 'tone' => 'sky'],
        ],
        ContentCalendarBrand::RITUALS => [
            1 => ['label' => 'Hook', 'tone' => 'blush'],
            2 => ['label' => 'Review', 'tone' => 'gold'],
            3 => ['label' => 'Brand Equity', 'tone' => 'violet'],
            4 => ['label' => 'CTA', 'tone' => 'coral'],
        ],
    ];

    public static function normalizedStatus(?string $status): string
    {
        $clean = strtolower(trim((string) $status));
        if ($clean === self::STATUS_READY || $clean === self::STATUS_EDITED) {
            return self::STATUS_EDITED;
        }
        if ($clean === self::STATUS_PUBLISHED) {
            return self::STATUS_PUBLISHED;
        }

        return self::STATUS_PENDING;
    }

    /**
     * Resolve slot categories for a brand, dynamically enriching from an extracted
     * `Daily 4-Act Funnel & Master Rotation` blueprint table when present.
     *
     * @param  array<int, array<string, mixed>>|null  $rotation
     * @return array<int, array{label: string, tone: string}>
     */
    public static function categoriesForBrand(?string $brand = null, ?array $rotation = null): array
    {
        $normalizedBrand = $brand ? ContentCalendarBrand::normalize($brand) : ContentCalendarBrand::SALON;
        $defaults = self::BRAND_SLOT_CATEGORIES[$normalizedBrand] ?? self::BRAND_SLOT_CATEGORIES[ContentCalendarBrand::SALON];

        if (! is_array($rotation) || empty($rotation)) {
            return $defaults;
        }

        $dynamic = [];
        foreach ($rotation as $row) {
            if (! is_array($row) || ($row['row_type'] ?? null) !== 'funnel_slot') {
                continue;
            }
            $slotNum = (int) ($row['slot_number'] ?? 0);
            if ($slotNum < 1 || $slotNum > 5) {
                continue;
            }

            $rawLabel = trim((string) ($row['category_label'] ?? ''));
            if ($rawLabel === '' && ! empty($row['funnel_role']) && preg_match('/^([^:]{2,28}):/', (string) $row['funnel_role'], $m)) {
                $rawLabel = trim($m[1]);
            }
            if ($rawLabel === '') {
                $rawLabel = $defaults[$slotNum]['label'] ?? ('Story ' . $slotNum);
            }

            $dynamic[$slotNum] = [
                'label' => $rawLabel,
                'tone' => self::toneForCategoryLabel($rawLabel, $slotNum, $normalizedBrand),
            ];
        }

        if (! empty($dynamic)) {
            ksort($dynamic);

            return $dynamic;
        }

        return $defaults;
    }

    public static function toneForCategoryLabel(string $label, int $slotNumber = 1, ?string $brand = null): string
    {
        $lower = strtolower(trim($label));
        if (str_contains($lower, 'hook')) {
            return 'blush';
        }
        if (str_contains($lower, 'review') || str_contains($lower, 'proof') || str_contains($lower, 'tester')) {
            return 'gold';
        }
        if (str_contains($lower, 'transform') || str_contains($lower, 'brand equity') || str_contains($lower, 'equity') || str_contains($lower, 'editorial')) {
            return 'violet';
        }
        if (str_contains($lower, 'cta') || str_contains($lower, 'offer') || str_contains($lower, 'waitlist') || str_contains($lower, 'launch')) {
            return 'coral';
        }
        if (str_contains($lower, 'engage') || str_contains($lower, 'poll') || str_contains($lower, 'sticker')) {
            return 'sky';
        }

        $normalizedBrand = $brand ? ContentCalendarBrand::normalize($brand) : ContentCalendarBrand::SALON;
        $fallback = self::BRAND_SLOT_CATEGORIES[$normalizedBrand][$slotNumber]['tone']
            ?? self::BRAND_SLOT_CATEGORIES[ContentCalendarBrand::SALON][$slotNumber]['tone']
            ?? 'blush';

        return $fallback;
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $rotation
     */
    public static function typeLabelForSlot(int $slotNumber, ?string $brand = null, ?array $rotation = null): string
    {
        $categories = self::categoriesForBrand($brand, $rotation);
        if (isset($categories[$slotNumber]['label'])) {
            return $categories[$slotNumber]['label'];
        }

        return self::SLOT_TYPES[$slotNumber] ?? ('Story ' . $slotNumber);
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $rotation
     */
    public static function toneForSlot(int $slotNumber, ?string $brand = null, ?array $rotation = null): string
    {
        $categories = self::categoriesForBrand($brand, $rotation);
        if (isset($categories[$slotNumber]['tone'])) {
            return $categories[$slotNumber]['tone'];
        }

        return self::BRAND_SLOT_CATEGORIES[ContentCalendarBrand::SALON][$slotNumber]['tone'] ?? 'blush';
    }

    protected $table = 'monthly_story_slots';

    protected $fillable = [
        'monthly_story_day_id',
        'brand',
        'scheduled_date',
        'slot_number',
        'scheduled_time',
        'template_code',
        'footage_notes',
        'on_screen_copy',
        'review_or_proof',
        'sticker_or_cta',
        'dm_keyword',
        'phase',
        'status',
        'published_at',
        'updated_by',
    ];

    protected $casts = [
        'monthly_story_day_id' => 'integer',
        'slot_number' => 'integer',
        'published_at' => 'datetime',
        'updated_by' => 'integer',
    ];

    public function storyDay(): BelongsTo
    {
        return $this->belongsTo(MonthlyStoryDay::class, 'monthly_story_day_id');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function dateString(): string
    {
        return substr(trim((string) $this->scheduled_date), 0, 10);
    }
}
