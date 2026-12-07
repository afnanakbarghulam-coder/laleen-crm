<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

class ProductRdItem extends Model
{
    public const BOTTLE_STATUSES = [
        'pending'   => 'Pending',
        'finalized' => 'Finalized',
    ];

    public const STICKER_UNLOCKED_STATUSES = [
        'ready_for_dieline' => 'Ready for Die-Line',
        'in_design'         => 'In Design',
        'finalized'         => 'Finalized',
    ];

    public const STICKER_ALL_STATUSES = [
        'blocked_by_bottle' => 'Blocked by Bottle',
        'ready_for_dieline' => 'Ready for Die-Line',
        'in_design'         => 'In Design',
        'finalized'         => 'Finalized',
    ];

    public const SECONDARY_PACKAGING_STATUSES = [
        'pending'           => 'Pending',
        'ready_for_dieline' => 'Ready for Die-Line',
        'in_design'         => 'In Design',
        'finalized'         => 'Finalized',
        'na'                => 'N/A',
    ];

    public const DESIGN_TYPES = [
        'sticker'        => 'Sticker Design',
        'thank_you_card' => 'Thank You Card Design',
    ];

    public const PACKAGING_STORAGE_DISK = 'local';
    public const PACKAGING_STORAGE_ROOT = 'rd-packaging-designs';

    // Legacy constants preserved for backward compatibility
    public const STICKER_STORAGE_DISK = self::PACKAGING_STORAGE_DISK;
    public const STICKER_STORAGE_DIR = self::PACKAGING_STORAGE_ROOT . '/sticker';

    protected $fillable = [
        'name',
        'slug',
        'target_launch_date',
        'winning_supplier_id',
        'notes',
        'qatar_enabled',
        'qatar_bottle_size',
        'qatar_bottle_status',
        'qatar_sticker_status',
        'qatar_sticker_design_path',
        'qatar_sticker_design_name',
        'qatar_sticker_design_mime',
        'qatar_sticker_design_uploaded_at',
        'qatar_outer_box_status',
        'qatar_thank_you_card_status',
        'qatar_thank_you_card_design_path',
        'qatar_thank_you_card_design_name',
        'qatar_thank_you_card_design_mime',
        'qatar_thank_you_card_design_uploaded_at',
        'pakistan_enabled',
        'pakistan_bottle_size',
        'pakistan_bottle_status',
        'pakistan_sticker_status',
        'pakistan_sticker_design_path',
        'pakistan_sticker_design_name',
        'pakistan_sticker_design_mime',
        'pakistan_sticker_design_uploaded_at',
        'pakistan_outer_box_status',
        'pakistan_thank_you_card_status',
        'pakistan_thank_you_card_design_path',
        'pakistan_thank_you_card_design_name',
        'pakistan_thank_you_card_design_mime',
        'pakistan_thank_you_card_design_uploaded_at',
    ];

    protected $casts = [
        'target_launch_date'                         => 'date',
        'qatar_enabled'                              => 'boolean',
        'qatar_sticker_design_uploaded_at'           => 'datetime',
        'qatar_thank_you_card_design_uploaded_at'    => 'datetime',
        'pakistan_enabled'                           => 'boolean',
        'pakistan_sticker_design_uploaded_at'        => 'datetime',
        'pakistan_thank_you_card_design_uploaded_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::deleting(function (self $item): void {
            $disk = Storage::disk(self::PACKAGING_STORAGE_DISK);
            $paths = [];

            foreach (['qatar', 'pakistan'] as $market) {
                foreach (array_keys(self::DESIGN_TYPES) as $type) {
                    $path = $item->designPath($market, $type);
                    if ($path !== null) {
                        $paths[] = $path;
                    }
                }
            }

            foreach (array_unique($paths) as $path) {
                if ($disk->exists($path)) {
                    $disk->delete($path);
                }
            }
        });
    }

    public function winningSupplier(): BelongsTo
    {
        return $this->belongsTo(ProductRdSupplier::class, 'winning_supplier_id');
    }

    public function samples(): HasMany
    {
        return $this->hasMany(ProductRdSample::class, 'product_rd_item_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(ProductRdOrder::class, 'product_rd_item_id');
    }

    public static function normalizeBottleStatus(?string $status): string
    {
        return match (strtolower(trim((string) $status))) {
            'finalized', 'done' => 'finalized',
            default             => 'pending',
        };
    }

    public static function normalizeStickerStatus(?string $stickerStatus, string $normalizedBottleStatus): string
    {
        if ($normalizedBottleStatus !== 'finalized') {
            return 'blocked_by_bottle';
        }

        return match (strtolower(trim((string) $stickerStatus))) {
            'in_design', 'designing' => 'in_design',
            'finalized', 'done'      => 'finalized',
            default                  => 'ready_for_dieline',
        };
    }

    public static function normalizeSecondaryPackagingStatus(?string $status): string
    {
        return match (strtolower(trim((string) $status))) {
            'ready_for_dieline', 'ready' => 'ready_for_dieline',
            'in_design', 'designing'     => 'in_design',
            'finalized', 'done'          => 'finalized',
            'na', 'n/a', 'not_applicable' => 'na',
            default                      => 'pending',
        };
    }

    public static function normalizeDesignType(?string $type): ?string
    {
        return match (strtolower(trim((string) $type))) {
            'sticker'                          => 'sticker',
            'thank_you_card', 'thank-you-card' => 'thank_you_card',
            default                            => null,
        };
    }

    public function normalizedBottleStatus(string $market): string
    {
        $field = $market === 'pakistan' ? 'pakistan_bottle_status' : 'qatar_bottle_status';

        return self::normalizeBottleStatus($this->{$field});
    }

    public function normalizedStickerStatus(string $market): string
    {
        $bottle = $this->normalizedBottleStatus($market);
        $field = $market === 'pakistan' ? 'pakistan_sticker_status' : 'qatar_sticker_status';

        return self::normalizeStickerStatus($this->{$field}, $bottle);
    }

    public function normalizedOuterBoxStatus(string $market): string
    {
        $field = $market === 'pakistan' ? 'pakistan_outer_box_status' : 'qatar_outer_box_status';

        return self::normalizeSecondaryPackagingStatus($this->{$field});
    }

    public function normalizedThankYouCardStatus(string $market): string
    {
        $field = $market === 'pakistan' ? 'pakistan_thank_you_card_status' : 'qatar_thank_you_card_status';

        return self::normalizeSecondaryPackagingStatus($this->{$field});
    }

    public function bottleStatusLabel(string $market): string
    {
        $norm = $this->normalizedBottleStatus($market);

        return self::BOTTLE_STATUSES[$norm] ?? 'Pending';
    }

    public function stickerStatusLabel(string $market): string
    {
        $norm = $this->normalizedStickerStatus($market);

        return self::STICKER_ALL_STATUSES[$norm] ?? 'Blocked by Bottle';
    }

    public function outerBoxStatusLabel(string $market): string
    {
        $norm = $this->normalizedOuterBoxStatus($market);

        return self::SECONDARY_PACKAGING_STATUSES[$norm] ?? 'Pending';
    }

    public function thankYouCardStatusLabel(string $market): string
    {
        $norm = $this->normalizedThankYouCardStatus($market);

        return self::SECONDARY_PACKAGING_STATUSES[$norm] ?? 'Pending';
    }

    public function designColumn(string $market, string $type, string $suffix): string
    {
        $marketPrefix = strtolower(trim($market)) === 'pakistan' ? 'pakistan' : 'qatar';
        $typePrefix = self::normalizeDesignType($type) === 'thank_you_card'
            ? 'thank_you_card_design'
            : 'sticker_design';

        return "{$marketPrefix}_{$typePrefix}_{$suffix}";
    }

    public function designPath(string $market, string $type): ?string
    {
        $val = $this->{$this->designColumn($market, $type, 'path')};

        return is_string($val) && trim($val) !== '' ? $val : null;
    }

    public function designName(string $market, string $type): ?string
    {
        $val = $this->{$this->designColumn($market, $type, 'name')};

        return is_string($val) && trim($val) !== '' ? $val : null;
    }

    public function designMime(string $market, string $type): ?string
    {
        $val = $this->{$this->designColumn($market, $type, 'mime')};

        return is_string($val) && trim($val) !== '' ? $val : null;
    }

    public function designUploadedAt(string $market, string $type)
    {
        return $this->{$this->designColumn($market, $type, 'uploaded_at')};
    }

    public function hasDesign(string $market, string $type): bool
    {
        return $this->designPath($market, $type) !== null;
    }

    public function isDesignImage(string $market, string $type): bool
    {
        $mime = strtolower((string) ($this->designMime($market, $type) ?? ''));

        return str_starts_with($mime, 'image/');
    }

    public function deleteStoredDesignFile(string $market, string $type): void
    {
        $path = $this->designPath($market, $type);
        if ($path === null) {
            return;
        }

        // Preserve the file if any other market/type slot on this item references the same path
        foreach (['qatar', 'pakistan'] as $otherMarket) {
            foreach (array_keys(self::DESIGN_TYPES) as $otherType) {
                if ($otherMarket === $market && $otherType === $type) {
                    continue;
                }
                if ($this->designPath($otherMarket, $otherType) === $path) {
                    return;
                }
            }
        }

        $disk = Storage::disk(self::PACKAGING_STORAGE_DISK);
        if ($disk->exists($path)) {
            $disk->delete($path);
        }
    }

    public function clearDesignAttributes(string $market, string $type): void
    {
        $this->{$this->designColumn($market, $type, 'path')} = null;
        $this->{$this->designColumn($market, $type, 'name')} = null;
        $this->{$this->designColumn($market, $type, 'mime')} = null;
        $this->{$this->designColumn($market, $type, 'uploaded_at')} = null;
    }

    // Backward-compatible sticker helper aliases
    public function stickerDesignColumn(string $market, string $suffix): string
    {
        return $this->designColumn($market, 'sticker', $suffix);
    }

    public function stickerDesignPath(string $market): ?string
    {
        return $this->designPath($market, 'sticker');
    }

    public function stickerDesignName(string $market): ?string
    {
        return $this->designName($market, 'sticker');
    }

    public function stickerDesignMime(string $market): ?string
    {
        return $this->designMime($market, 'sticker');
    }

    public function stickerDesignUploadedAt(string $market)
    {
        return $this->designUploadedAt($market, 'sticker');
    }

    public function hasStickerDesign(string $market): bool
    {
        return $this->hasDesign($market, 'sticker');
    }

    public function isStickerDesignImage(string $market): bool
    {
        return $this->isDesignImage($market, 'sticker');
    }

    public function deleteStoredStickerDesignFile(string $market): void
    {
        $this->deleteStoredDesignFile($market, 'sticker');
    }

    public function clearStickerDesignAttributes(string $market): void
    {
        $this->clearDesignAttributes($market, 'sticker');
    }
}
