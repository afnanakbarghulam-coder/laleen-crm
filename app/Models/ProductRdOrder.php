<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class ProductRdOrder extends Model
{
    public const COMPONENT_TYPES = [
        'formula'        => 'Formula',
        'bottle'         => 'Bottle',
        'sticker'        => 'Sticker',
        'outer_box'      => 'Outer Box',
        'thank_you_card' => 'Thank You Card',
        'shipping'       => 'Shipping',
        'design_setup'   => 'Design / Setup',
        'other'          => 'Other',
    ];

    /**
     * Component types included in Section 1 per-SKU Est. Unit Cost rollup.
     *
     * @var array<int, string>
     */
    public const UNIT_COST_COMPONENTS = [
        'formula',
        'bottle',
        'sticker',
        'outer_box',
        'thank_you_card',
        'shipping',
    ];

    public const CURRENCIES = [
        'PKR' => 'PKR',
        'QAR' => 'QAR',
    ];

    public const STATUSES = [
        'quoted'       => 'Quoted',
        'deposit_paid' => 'Deposit Paid',
        'paid'         => 'Paid',
        'received'     => 'Received',
    ];

    public const RECEIPT_STORAGE_DISK = 'local';
    public const RECEIPT_STORAGE_DIR = 'rd-order-receipts';

    protected $fillable = [
        'product_rd_item_id',
        'market',
        'component_type',
        'supplier_name',
        'quantity',
        'currency',
        'total_cost',
        'unit_cost',
        'amount_paid',
        'status',
        'order_date',
        'notes',
        'receipt_path',
        'receipt_name',
        'receipt_mime',
        'receipt_uploaded_at',
    ];

    protected $casts = [
        'product_rd_item_id'  => 'integer',
        'quantity'            => 'integer',
        'total_cost'          => 'decimal:2',
        'unit_cost'           => 'decimal:4',
        'amount_paid'         => 'decimal:2',
        'order_date'          => 'date',
        'receipt_uploaded_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::deleting(function (self $order): void {
            $order->deleteStoredReceiptFile();
        });
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(ProductRdItem::class, 'product_rd_item_id');
    }

    public static function computeUnitCost(float $totalCost, int $quantity): float
    {
        if ($quantity <= 0) {
            return 0.0;
        }

        return round($totalCost / $quantity, 4);
    }

    public static function normalizeMarket(?string $market): ?string
    {
        $clean = strtolower(trim((string) $market));

        return in_array($clean, ['qatar', 'pakistan'], true) ? $clean : null;
    }

    public static function normalizeCurrency(?string $currency): string
    {
        $clean = strtoupper(trim((string) $currency));

        return array_key_exists($clean, self::CURRENCIES) ? $clean : 'PKR';
    }

    public static function normalizeStatus(?string $status): string
    {
        $clean = strtolower(trim((string) $status));

        return array_key_exists($clean, self::STATUSES) ? $clean : 'quoted';
    }

    public static function normalizeComponentType(?string $type): string
    {
        $clean = strtolower(trim((string) $type));

        return array_key_exists($clean, self::COMPONENT_TYPES) ? $clean : 'other';
    }

    public static function marketDefaultCurrency(?string $market): string
    {
        return self::normalizeMarket($market) === 'qatar' ? 'QAR' : 'PKR';
    }

    public function componentLabel(): string
    {
        return self::COMPONENT_TYPES[$this->component_type] ?? 'Other';
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? 'Quoted';
    }

    public function balanceDue(): float
    {
        return max(0.0, round((float) $this->total_cost - (float) $this->amount_paid, 2));
    }

    public function scopeKey(): string
    {
        if ($this->product_rd_item_id === null) {
            return 'shared';
        }

        if ($this->market !== null && in_array($this->market, ['qatar', 'pakistan'], true)) {
            return "{$this->product_rd_item_id}_{$this->market}";
        }

        return "item_{$this->product_rd_item_id}";
    }

    public function scopeLabel(): string
    {
        if ($this->product_rd_item_id === null || !$this->item) {
            return 'Shared / General';
        }

        if ($this->market === 'qatar') {
            return "{$this->item->name} · Qatar";
        }
        if ($this->market === 'pakistan') {
            return "{$this->item->name} · Pakistan";
        }

        return $this->item->name;
    }

    public function hasReceipt(): bool
    {
        return is_string($this->receipt_path) && trim($this->receipt_path) !== '';
    }

    public function isReceiptImage(): bool
    {
        return str_starts_with(strtolower((string) ($this->receipt_mime ?? '')), 'image/');
    }

    public function isReceiptPdf(): bool
    {
        return strtolower((string) ($this->receipt_mime ?? '')) === 'application/pdf';
    }

    public function deleteStoredReceiptFile(): void
    {
        if (!$this->hasReceipt()) {
            return;
        }

        $disk = Storage::disk(self::RECEIPT_STORAGE_DISK);
        if ($disk->exists($this->receipt_path)) {
            $disk->delete($this->receipt_path);
        }
    }

    public function clearReceiptAttributes(): void
    {
        $this->receipt_path = null;
        $this->receipt_name = null;
        $this->receipt_mime = null;
        $this->receipt_uploaded_at = null;
    }
}
