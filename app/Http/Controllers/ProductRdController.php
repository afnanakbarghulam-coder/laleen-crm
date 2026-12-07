<?php

namespace App\Http\Controllers;

use App\Models\ProductRdItem;
use App\Models\ProductRdOrder;
use App\Models\ProductRdSample;
use App\Models\ProductRdSupplier;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ProductRdController extends Controller
{
    public function index(Request $request)
    {
        $suppliers = $this->orderedSuppliers();
        $items = ProductRdItem::with(['winningSupplier', 'samples.supplier'])
            ->orderBy('id')
            ->get();

        $orders = $this->orderedProductionOrders();
        $skuCostRollups = $this->buildSkuCostRollups($items, $orders);
        $regionalRows = $this->buildRegionalRows($items, $skuCostRollups);
        $sampleRows = $this->buildSampleRows($items, $suppliers);
        $orderRows = $orders->map(fn (ProductRdOrder $order) => $this->serializeOrder($order))->values()->all();
        $currencySummaries = $this->buildCurrencySummaries($orders);

        $activeSupplierNames = collect($sampleRows)
            ->pluck('supplier')
            ->filter()
            ->unique()
            ->values();
        $supplierHeading = $activeSupplierNames->isNotEmpty()
            ? $activeSupplierNames->join(', ', ' & ')
            : '';

        return view('products.rd', [
            'activeTab'         => 'rd',
            'suppliers'         => $suppliers,
            'items'             => $items,
            'regionalRows'      => $regionalRows,
            'sampleRows'        => $sampleRows,
            'orderRows'         => $orderRows,
            'currencySummaries' => $currencySummaries,
            'skuCostRollups'    => $skuCostRollups,
            'supplierHeading'   => $supplierHeading,
        ]);
    }

    public function storeItem(Request $request)
    {
        $secondaryAllowed = ['pending', 'ready_for_dieline', 'ready', 'in_design', 'designing', 'finalized', 'done', 'na', 'n/a', 'not_applicable'];

        $validated = $request->validate([
            'name'                  => 'required|string|max:160',
            'market'                => ['nullable', Rule::in(['both', 'qatar', 'pakistan'])],
            'volume'                => 'nullable|string|max:80',
            'bottle_status'         => ['nullable', Rule::in(['pending', 'finalized', 'not_finalized', 'done'])],
            'outer_box_status'      => ['nullable', Rule::in($secondaryAllowed)],
            'thank_you_card_status' => ['nullable', Rule::in($secondaryAllowed)],
            'qatar_bottle_size'     => 'nullable|string|max:80',
            'pakistan_bottle_size'  => 'nullable|string|max:80',
            'sticker_design'        => 'nullable|file|mimes:pdf,png,jpg,jpeg,webp,svg|max:20480',
            'thank_you_card_design' => 'nullable|file|mimes:pdf,png,jpg,jpeg,webp,svg|max:20480',
        ], [
            'sticker_design.mimes'        => 'Unsupported file type. Upload a PDF, PNG, JPG, WEBP, or SVG file.',
            'sticker_design.max'          => 'Sticker design file must not exceed 20 MB.',
            'thank_you_card_design.mimes' => 'Unsupported file type. Upload a PDF, PNG, JPG, WEBP, or SVG file.',
            'thank_you_card_design.max'   => 'Thank You Card design file must not exceed 20 MB.',
        ]);

        $marketMode = $validated['market'] ?? 'both';
        $bottleStatus = ProductRdItem::normalizeBottleStatus($validated['bottle_status'] ?? 'pending');
        $stickerStatus = ProductRdItem::normalizeStickerStatus(null, $bottleStatus);
        $outerBoxStatus = ProductRdItem::normalizeSecondaryPackagingStatus($validated['outer_box_status'] ?? 'pending');
        $thankYouCardStatus = ProductRdItem::normalizeSecondaryPackagingStatus($validated['thank_you_card_status'] ?? 'pending');

        $defaultVol = trim((string) ($validated['volume'] ?? '')) ?: '250 ml';
        $qaVol = trim((string) ($validated['qatar_bottle_size'] ?? '')) ?: $defaultVol;
        $pkVol = trim((string) ($validated['pakistan_bottle_size'] ?? '')) ?: $defaultVol;
        $uploadedSticker = $request->file('sticker_design');
        $uploadedThankYouCard = $request->file('thank_you_card_design');

        $item = DB::transaction(function () use (
            $validated,
            $marketMode,
            $bottleStatus,
            $stickerStatus,
            $outerBoxStatus,
            $thankYouCardStatus,
            $qaVol,
            $pkVol,
            $uploadedSticker,
            $uploadedThankYouCard
        ) {
            $cleanName = trim($validated['name']);
            $existing = ProductRdItem::whereRaw('LOWER(name) = ?', [strtolower($cleanName)])->first();

            if ($existing) {
                if (in_array($marketMode, ['both', 'qatar'], true)) {
                    $existing->qatar_enabled = true;
                    $existing->qatar_bottle_size = $qaVol;
                    $existing->qatar_bottle_status = $bottleStatus;
                    $existing->qatar_sticker_status = $stickerStatus;
                    $existing->qatar_outer_box_status = $outerBoxStatus;
                    $existing->qatar_thank_you_card_status = $thankYouCardStatus;
                    if ($uploadedSticker instanceof UploadedFile) {
                        $this->storeUploadedDesign($existing, 'qatar', 'sticker', $uploadedSticker);
                    }
                    if ($uploadedThankYouCard instanceof UploadedFile) {
                        $this->storeUploadedDesign($existing, 'qatar', 'thank_you_card', $uploadedThankYouCard);
                    }
                }
                if (in_array($marketMode, ['both', 'pakistan'], true)) {
                    $existing->pakistan_enabled = true;
                    $existing->pakistan_bottle_size = $pkVol;
                    $existing->pakistan_bottle_status = $bottleStatus;
                    $existing->pakistan_sticker_status = $stickerStatus;
                    $existing->pakistan_outer_box_status = $outerBoxStatus;
                    $existing->pakistan_thank_you_card_status = $thankYouCardStatus;
                    if ($uploadedSticker instanceof UploadedFile) {
                        $this->storeUploadedDesign($existing, 'pakistan', 'sticker', $uploadedSticker);
                    }
                    if ($uploadedThankYouCard instanceof UploadedFile) {
                        $this->storeUploadedDesign($existing, 'pakistan', 'thank_you_card', $uploadedThankYouCard);
                    }
                }
                $existing->save();
                return $existing;
            }

            $slugBase = Str::slug($cleanName) ?: 'formula';
            $slug = $slugBase;
            $counter = 2;
            while (ProductRdItem::where('slug', $slug)->exists()) {
                $slug = $slugBase . '-' . $counter;
                $counter++;
            }

            $item = ProductRdItem::create([
                'name'                           => $cleanName,
                'slug'                           => $slug,
                'qatar_enabled'                  => in_array($marketMode, ['both', 'qatar'], true),
                'qatar_bottle_size'              => $qaVol,
                'qatar_bottle_status'            => $bottleStatus,
                'qatar_sticker_status'           => $stickerStatus,
                'qatar_outer_box_status'         => $outerBoxStatus,
                'qatar_thank_you_card_status'    => $thankYouCardStatus,
                'pakistan_enabled'               => in_array($marketMode, ['both', 'pakistan'], true),
                'pakistan_bottle_size'           => $pkVol,
                'pakistan_bottle_status'         => $bottleStatus,
                'pakistan_sticker_status'        => $stickerStatus,
                'pakistan_outer_box_status'      => $outerBoxStatus,
                'pakistan_thank_you_card_status' => $thankYouCardStatus,
            ]);

            $savedAnyFile = false;
            if ($uploadedSticker instanceof UploadedFile) {
                if (in_array($marketMode, ['both', 'qatar'], true)) {
                    $this->storeUploadedDesign($item, 'qatar', 'sticker', $uploadedSticker);
                }
                if (in_array($marketMode, ['both', 'pakistan'], true)) {
                    $this->storeUploadedDesign($item, 'pakistan', 'sticker', $uploadedSticker);
                }
                $savedAnyFile = true;
            }
            if ($uploadedThankYouCard instanceof UploadedFile) {
                if (in_array($marketMode, ['both', 'qatar'], true)) {
                    $this->storeUploadedDesign($item, 'qatar', 'thank_you_card', $uploadedThankYouCard);
                }
                if (in_array($marketMode, ['both', 'pakistan'], true)) {
                    $this->storeUploadedDesign($item, 'pakistan', 'thank_you_card', $uploadedThankYouCard);
                }
                $savedAnyFile = true;
            }
            if ($savedAnyFile) {
                $item->save();
            }

            foreach (ProductRdSupplier::orderBy('id')->get() as $supplier) {
                ProductRdSample::firstOrCreate(
                    [
                        'product_rd_item_id'     => $item->id,
                        'product_rd_supplier_id' => $supplier->id,
                    ],
                    [
                        'version'          => 'V1',
                        'status'           => 'waiting_sample',
                        'verdict'          => 'pending',
                        'next_followup_at' => now()->addDays(3)->toDateString(),
                        'quoted_currency'  => 'QAR',
                    ]
                );
            }

            return $item;
        });

        if ($request->expectsJson()) {
            return response()->json([
                'ok'      => true,
                'message' => 'Row added.',
                'item_id' => $item->id,
            ], 201);
        }

        return redirect()->route('products.rd.index')->with('success', 'Row added.');
    }

    public function updateItem(Request $request, ProductRdItem $item)
    {
        $validated = $request->validate([
            'name'                           => 'sometimes|required|string|max:160',
            'winning_supplier_id'            => 'nullable|integer|exists:product_rd_suppliers,id',
            'qatar_bottle_size'              => 'sometimes|required|string|max:80',
            'qatar_bottle_status'            => 'sometimes|required|string|max:32',
            'qatar_sticker_status'           => 'sometimes|required|string|max:32',
            'qatar_outer_box_status'         => 'sometimes|nullable|string|max:50',
            'qatar_thank_you_card_status'    => 'sometimes|nullable|string|max:50',
            'pakistan_bottle_size'           => 'sometimes|required|string|max:80',
            'pakistan_bottle_status'         => 'sometimes|required|string|max:32',
            'pakistan_sticker_status'        => 'sometimes|required|string|max:32',
            'pakistan_outer_box_status'      => 'sometimes|nullable|string|max:50',
            'pakistan_thank_you_card_status' => 'sometimes|nullable|string|max:50',
        ]);

        if (isset($validated['name'])) {
            $item->name = trim($validated['name']);
        }
        if ($request->has('winning_supplier_id')) {
            $item->winning_supplier_id = $validated['winning_supplier_id'] ?: null;
        }

        foreach (['qatar', 'pakistan'] as $market) {
            if (isset($validated["{$market}_bottle_size"])) {
                $item->{"{$market}_bottle_size"} = trim($validated["{$market}_bottle_size"]);
            }
            $prevBottle = $item->normalizedBottleStatus($market);
            $nextBottle = isset($validated["{$market}_bottle_status"])
                ? ProductRdItem::normalizeBottleStatus($validated["{$market}_bottle_status"])
                : $prevBottle;

            $item->{"{$market}_bottle_status"} = $nextBottle;

            if ($nextBottle !== 'finalized') {
                $item->{"{$market}_sticker_status"} = 'blocked_by_bottle';
            } elseif (isset($validated["{$market}_sticker_status"])) {
                $item->{"{$market}_sticker_status"} = ProductRdItem::normalizeStickerStatus($validated["{$market}_sticker_status"], 'finalized');
            } elseif ($prevBottle !== 'finalized') {
                $item->{"{$market}_sticker_status"} = 'ready_for_dieline';
            }

            if (array_key_exists("{$market}_outer_box_status", $validated)) {
                $item->{"{$market}_outer_box_status"} = ProductRdItem::normalizeSecondaryPackagingStatus($validated["{$market}_outer_box_status"]);
            }
            if (array_key_exists("{$market}_thank_you_card_status", $validated)) {
                $item->{"{$market}_thank_you_card_status"} = ProductRdItem::normalizeSecondaryPackagingStatus($validated["{$market}_thank_you_card_status"]);
            }
        }

        $item->save();

        if ($request->expectsJson()) {
            return response()->json([
                'ok'      => true,
                'message' => 'Saved',
                'qatar'   => $this->serializeRegionalRow($item, 'qatar'),
                'pakistan' => $this->serializeRegionalRow($item, 'pakistan'),
            ]);
        }

        return redirect()->route('products.rd.index');
    }

    public function destroyRegionalRow(Request $request, ProductRdItem $item, string $market)
    {
        $marketKey = strtolower(trim($market));
        if (!in_array($marketKey, ['qatar', 'pakistan'], true)) {
            if ($request->expectsJson()) {
                return response()->json(['ok' => false, 'message' => 'Invalid market.'], 422);
            }
            return redirect()->route('products.rd.index');
        }

        DB::transaction(function () use ($item, $marketKey) {
            foreach (array_keys(ProductRdItem::DESIGN_TYPES) as $designType) {
                $item->deleteStoredDesignFile($marketKey, $designType);
                $item->clearDesignAttributes($marketKey, $designType);
            }

            if ($marketKey === 'pakistan') {
                $item->pakistan_enabled = false;
            } else {
                $item->qatar_enabled = false;
            }
            $item->save();

            if (!$item->qatar_enabled && !$item->pakistan_enabled && $item->samples()->count() === 0) {
                $item->delete();
            }
        });

        if ($request->expectsJson()) {
            return response()->json([
                'ok'      => true,
                'message' => 'Row deleted',
                'item_id' => $item->id,
                'market'  => $marketKey,
            ]);
        }

        return redirect()->route('products.rd.index');
    }

    public function uploadStickerDesign(Request $request, ProductRdItem $item, string $market)
    {
        return $this->uploadPackagingDesign($request, $item, $market, 'sticker');
    }

    public function showStickerDesign(Request $request, ProductRdItem $item, string $market)
    {
        return $this->showPackagingDesign($request, $item, $market, 'sticker');
    }

    public function destroyStickerDesign(Request $request, ProductRdItem $item, string $market)
    {
        return $this->destroyPackagingDesign($request, $item, $market, 'sticker');
    }

    public function uploadPackagingDesign(Request $request, ProductRdItem $item, string $market, string $type)
    {
        $marketKey = strtolower(trim($market));
        $designType = ProductRdItem::normalizeDesignType($type);

        if (!in_array($marketKey, ['qatar', 'pakistan'], true) || $designType === null) {
            return response()->json(['ok' => false, 'message' => 'Invalid market or design type.'], 422);
        }

        // Accept unified `file` field or type-specific field (`sticker_design` / `thank_you_card_design`)
        $fileKey = 'file';
        if ($request->hasFile('file')) {
            $fileKey = 'file';
        } elseif ($request->hasFile('sticker_design')) {
            $fileKey = 'sticker_design';
        } elseif ($request->hasFile('thank_you_card_design')) {
            $fileKey = 'thank_you_card_design';
        } elseif ($request->exists('sticker_design')) {
            $fileKey = 'sticker_design';
        } elseif ($request->exists('thank_you_card_design')) {
            $fileKey = 'thank_you_card_design';
        }

        $label = ProductRdItem::DESIGN_TYPES[$designType] ?? 'Packaging Design';

        $request->validate([
            $fileKey => 'required|file|mimes:pdf,png,jpg,jpeg,webp,svg|max:20480',
        ], [
            "{$fileKey}.required" => "Please choose a {$label} file to upload.",
            "{$fileKey}.mimes"    => 'Unsupported file type. Upload a PDF, PNG, JPG, WEBP, or SVG file.',
            "{$fileKey}.max"      => "{$label} file must not exceed 20 MB.",
        ]);

        /** @var UploadedFile $file */
        $file = $request->file($fileKey);

        $this->storeUploadedDesign($item, $marketKey, $designType, $file);
        $item->save();

        $fresh = $item->fresh();
        $designPayload = $this->serializePackagingDesign($fresh, $marketKey, $designType);

        if ($request->expectsJson()) {
            $json = array_merge([
                'ok'      => true,
                'message' => "{$label} uploaded.",
                'row'     => $this->serializeRegionalRow($fresh, $marketKey),
            ], $designPayload);

            if ($designType === 'sticker') {
                $json['sticker_design_name'] = $designPayload['name'];
                $json['sticker_design_mime'] = $designPayload['mime'];
            }

            return response()->json($json);
        }

        return redirect()->route('products.rd.index')->with('success', "{$label} uploaded.");
    }

    public function showPackagingDesign(Request $request, ProductRdItem $item, string $market, string $type)
    {
        $marketKey = strtolower(trim($market));
        $designType = ProductRdItem::normalizeDesignType($type);

        if (!in_array($marketKey, ['qatar', 'pakistan'], true) || $designType === null) {
            abort(404);
        }

        $path = $item->designPath($marketKey, $designType);
        $disk = Storage::disk(ProductRdItem::PACKAGING_STORAGE_DISK);

        if ($path === null || !$disk->exists($path)) {
            abort(404, 'Design file not found.');
        }

        $rawName = $item->designName($marketKey, $designType) ?: basename($path);
        $safeName = trim((string) preg_replace('/[\r\n"\\\\\/]+/', '_', $rawName)) ?: 'design-file';
        $mime = $item->designMime($marketKey, $designType) ?: 'application/octet-stream';

        if ($request->boolean('download')) {
            return $disk->download($path, $safeName, [
                'Content-Type'           => $mime,
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        $headers = [
            'Content-Type'           => $mime,
            'Content-Disposition'    => 'inline; filename="' . $safeName . '"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control'          => 'private, no-cache',
        ];

        if (strtolower($mime) === 'image/svg+xml') {
            $headers['Content-Security-Policy'] = "default-src 'none'; style-src 'unsafe-inline'; sandbox";
        }

        return response()->file($disk->path($path), $headers);
    }

    public function destroyPackagingDesign(Request $request, ProductRdItem $item, string $market, string $type)
    {
        $marketKey = strtolower(trim($market));
        $designType = ProductRdItem::normalizeDesignType($type);

        if (!in_array($marketKey, ['qatar', 'pakistan'], true) || $designType === null) {
            return response()->json(['ok' => false, 'message' => 'Invalid market or design type.'], 422);
        }

        $label = ProductRdItem::DESIGN_TYPES[$designType] ?? 'Design';

        $item->deleteStoredDesignFile($marketKey, $designType);
        $item->clearDesignAttributes($marketKey, $designType);
        $item->save();

        $fresh = $item->fresh();

        if ($request->expectsJson()) {
            return response()->json([
                'ok'      => true,
                'type'    => $designType,
                'message' => "{$label} removed.",
                'design'  => $this->serializePackagingDesign($fresh, $marketKey, $designType),
                'row'     => $this->serializeRegionalRow($fresh, $marketKey),
            ]);
        }

        return redirect()->route('products.rd.index')->with('success', "{$label} removed.");
    }

    public function destroyItem(Request $request, ProductRdItem $item)
    {
        $item->delete();

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'message' => 'Removed']);
        }

        return redirect()->route('products.rd.index');
    }

    /**
     * Inline AJAX update for Section 1 (Regional SKU & Packaging Baseline):
     * Handles Volume, Bottle Status (Pending | Finalized), Sticker Status (with Bottle dependency),
     * Outer Box Status, and Thank You Card Status.
     */
    public function cyclePackagingStatus(Request $request, ProductRdItem $item)
    {
        $secondaryAllowed = ['pending', 'ready_for_dieline', 'ready', 'in_design', 'designing', 'finalized', 'done', 'na', 'n/a', 'not_applicable'];

        $validated = $request->validate([
            'market'                => ['required', Rule::in(['qatar', 'pakistan'])],
            'volume'                => 'nullable|string|max:80',
            'size'                  => 'nullable|string|max:80',
            'bottle_status'         => ['nullable', Rule::in(['pending', 'finalized', 'not_finalized', 'done'])],
            'sticker_status'        => ['nullable', Rule::in([
                'blocked_by_bottle',
                'ready_for_dieline',
                'in_design',
                'finalized',
                'not_started',
                'designing',
                'done',
            ])],
            'outer_box_status'      => ['nullable', Rule::in($secondaryAllowed)],
            'thank_you_card_status' => ['nullable', Rule::in($secondaryAllowed)],
        ]);

        $market = $validated['market'];
        $volInput = $validated['volume'] ?? $validated['size'] ?? null;

        if ($volInput !== null && trim($volInput) !== '') {
            $item->{"{$market}_bottle_size"} = trim($volInput);
        }

        $prevBottle = $item->normalizedBottleStatus($market);
        $nextBottle = array_key_exists('bottle_status', $validated) && $validated['bottle_status'] !== null
            ? ProductRdItem::normalizeBottleStatus($validated['bottle_status'])
            : $prevBottle;

        $item->{"{$market}_bottle_status"} = $nextBottle;

        if ($nextBottle !== 'finalized') {
            // Whenever Bottle Status is Pending, automatically lock Sticker Status to Blocked by Bottle
            $item->{"{$market}_sticker_status"} = 'blocked_by_bottle';
        } else {
            if (array_key_exists('sticker_status', $validated) && $validated['sticker_status'] !== null) {
                $item->{"{$market}_sticker_status"} = ProductRdItem::normalizeStickerStatus($validated['sticker_status'], 'finalized');
            } elseif ($prevBottle !== 'finalized' || $item->normalizedStickerStatus($market) === 'blocked_by_bottle') {
                // As soon as Bottle Status switches Pending -> Finalized, switch Sticker Status -> Ready for Die-Line
                $item->{"{$market}_sticker_status"} = 'ready_for_dieline';
            } else {
                $item->{"{$market}_sticker_status"} = $item->normalizedStickerStatus($market);
            }
        }

        if (array_key_exists('outer_box_status', $validated) && $validated['outer_box_status'] !== null) {
            $item->{"{$market}_outer_box_status"} = ProductRdItem::normalizeSecondaryPackagingStatus($validated['outer_box_status']);
        }

        if (array_key_exists('thank_you_card_status', $validated) && $validated['thank_you_card_status'] !== null) {
            $item->{"{$market}_thank_you_card_status"} = ProductRdItem::normalizeSecondaryPackagingStatus($validated['thank_you_card_status']);
        }

        $item->save();

        if ($request->expectsJson()) {
            return response()->json([
                'ok'      => true,
                'message' => 'Saved',
                'row'     => $this->serializeRegionalRow($item->fresh(), $market),
            ]);
        }

        return redirect()->route('products.rd.index');
    }

    public function saveBattlecard(Request $request, ProductRdItem $item)
    {
        return $this->updateItem($request, $item);
    }

    /**
     * Inline AJAX update for Section 2 (Supplier Sample Evaluation):
     * Handles Sample Status, Smell, Cost (1 or 5, or short text/quote), Texture, Results, Concept Clear, and Verdict.
     */
    public function updateSample(Request $request, ProductRdSample $sample)
    {
        $validated = $request->validate([
            'status'              => ['nullable', Rule::in(array_keys(ProductRdSample::STATUSES))],
            'verdict'             => ['nullable', Rule::in(array_keys(ProductRdSample::VERDICTS))],
            'score_smell'         => 'nullable|integer|in:1,5',
            'score_cost'          => 'nullable|integer|in:1,5',
            'cost'                => 'nullable|string|max:120',
            'cost_note'           => 'nullable|string|max:120',
            'score_texture'       => 'nullable|integer|in:1,5',
            'score_results'       => 'nullable|integer|in:1,5',
            'score_concept_clear' => 'nullable|integer|in:1,5',
        ]);

        DB::transaction(function () use ($request, $sample, $validated) {
            if (array_key_exists('status', $validated) && $validated['status'] !== null) {
                $sample->status = ProductRdSample::normalizeStatus($validated['status']);
            }

            foreach (['score_smell', 'score_texture', 'score_results', 'score_concept_clear'] as $field) {
                if ($request->has($field)) {
                    $raw = $request->input($field);
                    $sample->{$field} = ($raw === '' || $raw === null) ? null : (int) $raw;
                }
            }

            // Support Cost as either 1/5 score OR short text/quote (e.g. "5" or "14.50 QAR")
            if ($request->has('cost') || $request->has('cost_note') || $request->has('score_cost')) {
                if ($request->has('cost') || $request->has('cost_note')) {
                    $rawCost = trim((string) ($request->input('cost') ?? $request->input('cost_note') ?? ''));
                    if ($rawCost === '' || $rawCost === '—') {
                        $sample->cost_note = null;
                        $sample->score_cost = null;
                    } elseif (in_array($rawCost, ['1', '5'], true)) {
                        $sample->score_cost = (int) $rawCost;
                        $sample->cost_note = $rawCost;
                    } else {
                        $sample->cost_note = $rawCost;
                        if ($request->has('score_cost') && $validated['score_cost'] !== null) {
                            $sample->score_cost = (int) $validated['score_cost'];
                        } else {
                            $sample->score_cost = null;
                        }
                    }
                } elseif ($request->has('score_cost')) {
                    $rawScoreCost = $request->input('score_cost');
                    $sample->score_cost = ($rawScoreCost === '' || $rawScoreCost === null) ? null : (int) $rawScoreCost;
                    $sample->cost_note = $sample->score_cost !== null ? (string) $sample->score_cost : null;
                }
            }

            if (array_key_exists('verdict', $validated) && $validated['verdict'] !== null) {
                $verdict = ProductRdSample::normalizeVerdict($validated['verdict']);
                $sample->verdict = $verdict;

                $item = $sample->item;
                if ($item) {
                    if ($verdict === 'selected') {
                        $item->winning_supplier_id = $sample->product_rd_supplier_id;
                        $item->save();
                    } elseif ((int) $item->winning_supplier_id === (int) $sample->product_rd_supplier_id) {
                        $otherSelected = ProductRdSample::where('product_rd_item_id', $item->id)
                            ->where('id', '!=', $sample->id)
                            ->where('verdict', 'selected')
                            ->first();
                        $item->winning_supplier_id = $otherSelected?->product_rd_supplier_id;
                        $item->save();
                    }
                }
            }

            $sample->save();
        });

        $fresh = $sample->fresh(['item', 'supplier']);

        if ($request->expectsJson()) {
            return response()->json([
                'ok'      => true,
                'message' => 'Saved',
                'sample'  => $this->serializeSampleRow($fresh),
            ]);
        }

        return redirect()->route('products.rd.index');
    }

    public function destroySample(Request $request, ProductRdSample $sample)
    {
        DB::transaction(function () use ($sample) {
            $item = $sample->item;
            $supplierId = (int) $sample->product_rd_supplier_id;
            $sample->delete();

            if ($item && (int) $item->winning_supplier_id === $supplierId) {
                $otherSelected = ProductRdSample::where('product_rd_item_id', $item->id)
                    ->where('verdict', 'selected')
                    ->first();
                $item->winning_supplier_id = $otherSelected?->product_rd_supplier_id;
                $item->save();
            }

            if ($item && !$item->qatar_enabled && !$item->pakistan_enabled && $item->samples()->count() === 0) {
                $item->delete();
            }
        });

        $suppliers = $this->orderedSuppliers();
        $items = ProductRdItem::with(['samples.supplier'])->orderBy('id')->get();
        $remainingSampleRows = $this->buildSampleRows($items, $suppliers);
        $activeSupplierNames = collect($remainingSampleRows)
            ->pluck('supplier')
            ->filter()
            ->unique()
            ->values();
        $supplierHeading = $activeSupplierNames->isNotEmpty()
            ? $activeSupplierNames->join(', ', ' & ')
            : '';

        if ($request->expectsJson()) {
            return response()->json([
                'ok'               => true,
                'message'          => 'Row deleted',
                'supplier_heading' => $supplierHeading,
            ]);
        }

        return redirect()->route('products.rd.index');
    }

    public function storeSupplier(Request $request)
    {
        $validated = $request->validate([
            'name'              => 'required|string|max:140|unique:product_rd_suppliers,name',
            'contact_person'    => 'nullable|string|max:140',
            'phone_or_whatsapp' => 'nullable|string|max:80',
            'country'           => 'nullable|string|max:80',
        ]);

        $supplier = DB::transaction(function () use ($validated) {
            $supplier = ProductRdSupplier::create([
                'name'              => trim($validated['name']),
                'contact_person'    => $this->nullIfBlank($validated['contact_person'] ?? null),
                'phone_or_whatsapp' => $this->nullIfBlank($validated['phone_or_whatsapp'] ?? null),
                'country'           => $this->nullIfBlank($validated['country'] ?? null),
            ]);

            foreach (ProductRdItem::orderBy('id')->get() as $item) {
                ProductRdSample::firstOrCreate(
                    [
                        'product_rd_item_id'     => $item->id,
                        'product_rd_supplier_id' => $supplier->id,
                    ],
                    [
                        'version'          => 'V1',
                        'status'           => 'waiting_sample',
                        'verdict'          => 'pending',
                        'next_followup_at' => now()->addDays(3)->toDateString(),
                        'quoted_currency'  => 'QAR',
                    ]
                );
            }

            return $supplier;
        });

        if ($request->expectsJson()) {
            return response()->json([
                'ok'       => true,
                'message'  => 'Supplier added.',
                'supplier' => $supplier,
            ], 201);
        }

        return redirect()->route('products.rd.index')->with('success', 'Supplier added.');
    }

    public function updateSupplier(Request $request, ProductRdSupplier $supplier)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:140', Rule::unique('product_rd_suppliers', 'name')->ignore($supplier->id)],
        ]);

        $supplier->update(['name' => trim($validated['name'])]);

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'supplier' => $supplier->fresh()]);
        }

        return redirect()->route('products.rd.index');
    }

    public function destroySupplier(Request $request, ProductRdSupplier $supplier)
    {
        if ($supplier->wonItems()->exists()) {
            $msg = sprintf('Cannot delete "%s" while selected as a winning supplier.', $supplier->name);
            if ($request->expectsJson()) {
                return response()->json(['ok' => false, 'message' => $msg], 422);
            }
            return redirect()->route('products.rd.index')->with('error', $msg);
        }

        $supplier->delete();

        if ($request->expectsJson()) {
            return response()->json(['ok' => true]);
        }

        return redirect()->route('products.rd.index');
    }

    private function orderedSuppliers()
    {
        return ProductRdSupplier::all()->sortBy(function (ProductRdSupplier $s) {
            $lower = strtolower(trim($s->name));
            if ($lower === 'fist industries') {
                return '00_fist';
            }
            if ($lower === 'glen') {
                return '01_glen';
            }
            return '10_' . sprintf('%06d', $s->id);
        })->values();
    }

    /**
     * Builds Section 1 rows in exact required sequence:
     * 1. Shampoo | Qatar
     * 2. Shampoo | Pakistan
     * 3. Hair Oil | Pakistan
     * 4. Hair Oil | Qatar
     * 5. Hair Mask | Qatar
     * 6. Hair Mask | Pakistan
     * followed by any additional custom SKU rows.
     */
    private function buildRegionalRows($items, array $skuCostRollups = []): array
    {
        $bySlug = $items->keyBy('slug');
        $rows = [];
        $seen = [];

        $pinnedSequence = [
            ['slug' => 'shampoo',   'market' => 'qatar'],
            ['slug' => 'shampoo',   'market' => 'pakistan'],
            ['slug' => 'hair-oil',  'market' => 'pakistan'],
            ['slug' => 'hair-oil',  'market' => 'qatar'],
            ['slug' => 'hair-mask', 'market' => 'qatar'],
            ['slug' => 'hair-mask', 'market' => 'pakistan'],
        ];

        foreach ($pinnedSequence as $pair) {
            $item = $bySlug->get($pair['slug']);
            if (!$item) {
                continue;
            }
            $enabledField = $pair['market'] === 'pakistan' ? 'pakistan_enabled' : 'qatar_enabled';
            if ($item->{$enabledField} === false) {
                continue;
            }
            $rowKey = "{$item->id}_{$pair['market']}";
            $rows[] = $this->serializeRegionalRow($item, $pair['market'], $skuCostRollups[$rowKey] ?? null);
            $seen["{$item->id}:{$pair['market']}"] = true;
        }

        foreach ($items as $item) {
            foreach (['qatar', 'pakistan'] as $market) {
                $key = "{$item->id}:{$market}";
                if (isset($seen[$key])) {
                    continue;
                }
                $enabledField = $market === 'pakistan' ? 'pakistan_enabled' : 'qatar_enabled';
                if ($item->{$enabledField} === false) {
                    continue;
                }
                $rowKey = "{$item->id}_{$market}";
                $rows[] = $this->serializeRegionalRow($item, $market, $skuCostRollups[$rowKey] ?? null);
            }
        }

        return $rows;
    }

    private function serializeRegionalRow(ProductRdItem $item, string $market, ?array $costRollup = null): array
    {
        $bottleStatus = $item->normalizedBottleStatus($market);
        $stickerStatus = $item->normalizedStickerStatus($market);
        $outerBoxStatus = $item->normalizedOuterBoxStatus($market);
        $thankYouCardStatus = $item->normalizedThankYouCardStatus($market);
        $sizeField = $market === 'pakistan' ? 'pakistan_bottle_size' : 'qatar_bottle_size';
        $marketCurrency = ProductRdOrder::marketDefaultCurrency($market);

        $stickerDesign = $this->serializePackagingDesign($item, $market, 'sticker');
        $thankYouCardDesign = $this->serializePackagingDesign($item, $market, 'thank_you_card');

        return [
            'row_key'                      => "{$item->id}_{$market}",
            'item_id'                      => (int) $item->id,
            'product'                      => $item->name,
            'market'                       => $market,
            'market_label'                 => $market === 'pakistan' ? 'Pakistan' : 'Qatar',
            'currency'                     => $marketCurrency,
            'volume'                       => $item->{$sizeField},
            'bottle_status'                => $bottleStatus,
            'bottle_status_label'          => ProductRdItem::BOTTLE_STATUSES[$bottleStatus] ?? 'Pending',
            'sticker_status'               => $stickerStatus,
            'sticker_status_label'         => ProductRdItem::STICKER_ALL_STATUSES[$stickerStatus] ?? 'Blocked by Bottle',
            'is_sticker_blocked'           => $bottleStatus !== 'finalized',
            'outer_box_status'             => $outerBoxStatus,
            'outer_box_status_label'       => ProductRdItem::SECONDARY_PACKAGING_STATUSES[$outerBoxStatus] ?? 'Pending',
            'thank_you_card_status'        => $thankYouCardStatus,
            'thank_you_card_status_label'  => ProductRdItem::SECONDARY_PACKAGING_STATUSES[$thankYouCardStatus] ?? 'Pending',
            'est_unit_cost'                => $costRollup['est_unit_cost'] ?? null,
            'est_unit_cost_display'        => $costRollup['est_unit_cost_display'] ?? null,
            'total_sku_spend'              => $costRollup['total_sku_spend'] ?? 0.0,
            'total_sku_spend_display'      => $costRollup['total_sku_spend_display'] ?? null,
            'unit_cost_breakdown'          => $costRollup['breakdown'] ?? [],
            'unit_cost_tooltip'            => $costRollup['tooltip'] ?? '',
            'designs'                      => [
                'sticker'        => $stickerDesign,
                'thank_you_card' => $thankYouCardDesign,
            ],
            // Backward-compatible top-level sticker keys
            'has_sticker_design'           => $stickerDesign['has_design'],
            'sticker_design_name'          => $stickerDesign['name'],
            'sticker_design_mime'          => $stickerDesign['mime'],
            'sticker_design_uploaded_at'   => $stickerDesign['uploaded_at'],
            'preview_url'                  => $stickerDesign['preview_url'],
            'download_url'                 => $stickerDesign['download_url'],
            'is_image'                     => $stickerDesign['is_image'],
            'is_pdf'                       => $stickerDesign['is_pdf'],
            'upload_design_url'            => $stickerDesign['upload_url'],
            'remove_design_url'            => $stickerDesign['remove_url'],
        ];
    }

    /**
     * @return array{
     *     type: string,
     *     label: string,
     *     has_design: bool,
     *     name: string|null,
     *     mime: string|null,
     *     uploaded_at: string|null,
     *     preview_url: string|null,
     *     download_url: string|null,
     *     is_image: bool,
     *     is_pdf: bool,
     *     upload_url: string,
     *     remove_url: string
     * }
     */
    private function serializePackagingDesign(ProductRdItem $item, string $market, string $type): array
    {
        $designType = ProductRdItem::normalizeDesignType($type) ?? 'sticker';
        $uploadUrl = route('products.rd.items.designs.upload', [
            'item'   => $item->id,
            'market' => $market,
            'type'   => $designType,
        ]);
        $removeUrl = route('products.rd.items.designs.destroy', [
            'item'   => $item->id,
            'market' => $market,
            'type'   => $designType,
        ]);

        if (!$item->hasDesign($market, $designType)) {
            return [
                'type'         => $designType,
                'label'        => ProductRdItem::DESIGN_TYPES[$designType] ?? 'Packaging Design',
                'has_design'   => false,
                'name'         => null,
                'mime'         => null,
                'uploaded_at'  => null,
                'preview_url'  => null,
                'download_url' => null,
                'is_image'     => false,
                'is_pdf'       => false,
                'upload_url'   => $uploadUrl,
                'remove_url'   => $removeUrl,
            ];
        }

        $mime = (string) ($item->designMime($market, $designType) ?? 'application/octet-stream');
        $uploadedAt = $item->designUploadedAt($market, $designType);
        $versionParam = $uploadedAt ? (string) $uploadedAt->timestamp : (string) time();

        return [
            'type'         => $designType,
            'label'        => ProductRdItem::DESIGN_TYPES[$designType] ?? 'Packaging Design',
            'has_design'   => true,
            'name'         => $item->designName($market, $designType) ?: basename((string) $item->designPath($market, $designType)),
            'mime'         => $mime,
            'uploaded_at'  => $uploadedAt?->toIso8601String(),
            'preview_url'  => route('products.rd.items.designs.show', [
                'item'   => $item->id,
                'market' => $market,
                'type'   => $designType,
                'v'      => $versionParam,
            ]),
            'download_url' => route('products.rd.items.designs.show', [
                'item'     => $item->id,
                'market'   => $market,
                'type'     => $designType,
                'download' => 1,
                'v'        => $versionParam,
            ]),
            'is_image'     => str_starts_with(strtolower($mime), 'image/'),
            'is_pdf'       => strtolower($mime) === 'application/pdf',
            'upload_url'   => $uploadUrl,
            'remove_url'   => $removeUrl,
        ];
    }

    private function storeUploadedDesign(ProductRdItem $item, string $market, string $type, UploadedFile $file): void
    {
        $designType = ProductRdItem::normalizeDesignType($type) ?? 'sticker';
        $item->deleteStoredDesignFile($market, $designType);

        $ext = strtolower(trim((string) ($file->getClientOriginalExtension() ?: $file->extension() ?: 'bin')));
        $ext = preg_replace('/[^a-z0-9]/', '', $ext) ?: 'bin';
        $filename = Str::uuid()->toString() . '.' . $ext;
        $relativePath = ProductRdItem::PACKAGING_STORAGE_ROOT . '/' . $designType . '/' . $filename;

        $disk = Storage::disk(ProductRdItem::PACKAGING_STORAGE_DISK);
        $disk->put($relativePath, (string) file_get_contents($file->getRealPath()));

        $originalName = trim((string) $file->getClientOriginalName());
        if ($originalName === '') {
            $originalName = "{$designType}-design.{$ext}";
        }
        $originalName = Str::limit($originalName, 255, '');

        $mime = $this->resolvePackagingMime($file, $ext);

        $item->{$item->designColumn($market, $designType, 'path')} = $relativePath;
        $item->{$item->designColumn($market, $designType, 'name')} = $originalName;
        $item->{$item->designColumn($market, $designType, 'mime')} = $mime;
        $item->{$item->designColumn($market, $designType, 'uploaded_at')} = now();
    }

    private function resolvePackagingMime(UploadedFile $file, string $ext): string
    {
        return match ($ext) {
            'pdf'         => 'application/pdf',
            'png'         => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'webp'        => 'image/webp',
            'svg'         => 'image/svg+xml',
            default       => Str::limit((string) ($file->getMimeType() ?: $file->getClientMimeType() ?: 'application/octet-stream'), 100, ''),
        };
    }

    private function buildSampleRows($items, $suppliers): array
    {
        $orderedItems = $items->sortBy(function (ProductRdItem $item) {
            return match ($item->slug) {
                'hair-mask' => '00_hair_mask',
                'hair-oil'  => '01_hair_oil',
                'shampoo'   => '02_shampoo',
                default     => '10_' . sprintf('%06d', $item->id),
            };
        })->values();

        $rows = [];
        foreach ($orderedItems as $item) {
            foreach ($suppliers as $supplier) {
                $sample = $item->samples->firstWhere('product_rd_supplier_id', $supplier->id);
                if ($sample) {
                    $sample->setRelation('item', $item);
                    $sample->setRelation('supplier', $supplier);
                    $rows[] = $this->serializeSampleRow($sample);
                }
            }
        }

        return $rows;
    }

    private function serializeSampleRow(ProductRdSample $sample): array
    {
        $status = ProductRdSample::normalizeStatus($sample->status);
        $verdict = ProductRdSample::normalizeVerdict($sample->verdict);

        return [
            'id'                  => (int) $sample->id,
            'item_id'             => (int) $sample->product_rd_item_id,
            'product'             => $sample->item?->name ?? '',
            'supplier_id'         => (int) $sample->product_rd_supplier_id,
            'supplier'            => $sample->supplier?->name ?? '',
            'status'              => $status,
            'status_label'        => ProductRdSample::STATUSES[$status] ?? 'Waiting Sample',
            'score_smell'         => $sample->score_smell,
            'score_cost'          => $sample->score_cost,
            'cost_display'        => $sample->costDisplay(),
            'score_texture'       => $sample->score_texture,
            'score_results'       => $sample->score_results,
            'score_concept_clear' => $sample->score_concept_clear,
            'verdict'             => $verdict,
            'verdict_label'       => ProductRdSample::VERDICTS[$verdict] ?? 'Pending',
            'average_score'       => $sample->averageScore(),
        ];
    }

    // =========================================================================
    // SECTION 3: PRODUCTION ORDERS & R&D EXPENSES (STRICTLY ISOLATED FROM FINANCE)
    // =========================================================================

    public function storeOrder(Request $request)
    {
        $this->normalizeOrderScopeInput($request);

        $validated = $request->validate([
            'product_rd_item_id' => 'nullable|integer|exists:product_rd_items,id',
            'market'             => ['nullable', Rule::in(['qatar', 'pakistan'])],
            'component_type'     => ['required', Rule::in(array_keys(ProductRdOrder::COMPONENT_TYPES))],
            'supplier_name'      => 'nullable|string|max:150',
            'quantity'           => 'required|integer|min:1|max:10000000',
            'currency'           => ['required', Rule::in(array_keys(ProductRdOrder::CURRENCIES))],
            'total_cost'         => 'required|numeric|min:0|max:999999999.99',
            'amount_paid'        => 'nullable|numeric|min:0|lte:total_cost',
            'status'             => ['required', Rule::in(array_keys(ProductRdOrder::STATUSES))],
            'order_date'         => 'nullable|date',
            'notes'              => 'nullable|string|max:255',
            'receipt'            => 'nullable|file|mimes:pdf,png,jpg,jpeg,webp|max:20480',
        ], [
            'amount_paid.lte' => 'Amount paid cannot exceed total cost.',
            'receipt.mimes'   => 'Unsupported file type. Upload a PDF, PNG, JPG, or WEBP receipt.',
            'receipt.max'     => 'Receipt file must not exceed 20 MB.',
        ]);

        $itemId = $validated['product_rd_item_id'] ?? null;
        $market = $itemId !== null ? ProductRdOrder::normalizeMarket($validated['market'] ?? null) : null;
        $quantity = (int) $validated['quantity'];
        $totalCost = round((float) $validated['total_cost'], 2);
        $unitCost = ProductRdOrder::computeUnitCost($totalCost, $quantity);
        $status = ProductRdOrder::normalizeStatus($validated['status']);

        $rawPaid = $validated['amount_paid'] ?? null;
        if ($status === 'quoted') {
            $amountPaid = 0.0;
        } elseif (in_array($status, ['paid', 'received'], true) && ($rawPaid === null || (float) $rawPaid <= 0)) {
            $amountPaid = $totalCost;
        } else {
            $amountPaid = round(min($totalCost, max(0.0, (float) ($rawPaid ?? 0))), 2);
        }

        $order = new ProductRdOrder([
            'product_rd_item_id' => $itemId,
            'market'             => $market,
            'component_type'     => ProductRdOrder::normalizeComponentType($validated['component_type']),
            'supplier_name'      => $this->nullIfBlank($validated['supplier_name'] ?? null),
            'quantity'           => $quantity,
            'currency'           => ProductRdOrder::normalizeCurrency($validated['currency']),
            'total_cost'         => $totalCost,
            'unit_cost'          => $unitCost,
            'amount_paid'        => $amountPaid,
            'status'             => $status,
            'order_date'         => $validated['order_date'] ?? null,
            'notes'              => $this->nullIfBlank($validated['notes'] ?? null),
        ]);

        if ($request->hasFile('receipt')) {
            /** @var UploadedFile $receiptFile */
            $receiptFile = $request->file('receipt');
            $this->storeUploadedOrderReceipt($order, $receiptFile);
        }

        $order->save();
        $order->load('item');

        if ($request->expectsJson()) {
            return response()->json(array_merge([
                'ok'      => true,
                'message' => 'Order added.',
                'order'   => $this->serializeOrder($order),
            ], $this->buildOrderMutationRollups()), 201);
        }

        return redirect()->route('products.rd.index')->with('success', 'Order added.');
    }

    public function updateOrder(Request $request, ProductRdOrder $order)
    {
        $this->normalizeOrderScopeInput($request);

        $validated = $request->validate([
            'product_rd_item_id' => 'sometimes|nullable|integer|exists:product_rd_items,id',
            'market'             => ['sometimes', 'nullable', Rule::in(['qatar', 'pakistan'])],
            'component_type'     => ['sometimes', 'required', Rule::in(array_keys(ProductRdOrder::COMPONENT_TYPES))],
            'supplier_name'      => 'sometimes|nullable|string|max:150',
            'quantity'           => 'sometimes|required|integer|min:1|max:10000000',
            'currency'           => ['sometimes', 'required', Rule::in(array_keys(ProductRdOrder::CURRENCIES))],
            'total_cost'         => 'sometimes|required|numeric|min:0|max:999999999.99',
            'amount_paid'        => 'sometimes|nullable|numeric|min:0',
            'status'             => ['sometimes', 'required', Rule::in(array_keys(ProductRdOrder::STATUSES))],
            'order_date'         => 'sometimes|nullable|date',
            'notes'              => 'sometimes|nullable|string|max:255',
            'receipt'            => 'sometimes|nullable|file|mimes:pdf,png,jpg,jpeg,webp|max:20480',
        ], [
            'receipt.mimes' => 'Unsupported file type. Upload a PDF, PNG, JPG, or WEBP receipt.',
            'receipt.max'   => 'Receipt file must not exceed 20 MB.',
        ]);

        $nextTotalCost = array_key_exists('total_cost', $validated)
            ? round((float) $validated['total_cost'], 2)
            : round((float) $order->total_cost, 2);

        $nextQuantity = array_key_exists('quantity', $validated)
            ? (int) $validated['quantity']
            : (int) $order->quantity;

        $nextStatus = array_key_exists('status', $validated)
            ? ProductRdOrder::normalizeStatus($validated['status'])
            : $order->status;

        $paidProvided = array_key_exists('amount_paid', $validated);
        if ($paidProvided && $validated['amount_paid'] !== null && (float) $validated['amount_paid'] > $nextTotalCost) {
            return response()->json([
                'ok'      => false,
                'message' => 'Amount paid cannot exceed total cost.',
                'errors'  => ['amount_paid' => ['Amount paid cannot exceed total cost.']],
            ], 422);
        }

        if (array_key_exists('product_rd_item_id', $validated)) {
            $order->product_rd_item_id = $validated['product_rd_item_id'];
            if ($order->product_rd_item_id === null) {
                $order->market = null;
            }
        }
        if (array_key_exists('market', $validated)) {
            $order->market = $order->product_rd_item_id !== null
                ? ProductRdOrder::normalizeMarket($validated['market'])
                : null;
        }
        if (array_key_exists('component_type', $validated)) {
            $order->component_type = ProductRdOrder::normalizeComponentType($validated['component_type']);
        }
        if (array_key_exists('supplier_name', $validated)) {
            $order->supplier_name = $this->nullIfBlank($validated['supplier_name']);
        }
        if (array_key_exists('currency', $validated)) {
            $order->currency = ProductRdOrder::normalizeCurrency($validated['currency']);
        }
        if (array_key_exists('order_date', $validated)) {
            $order->order_date = $validated['order_date'];
        }
        if (array_key_exists('notes', $validated)) {
            $order->notes = $this->nullIfBlank($validated['notes']);
        }

        $order->quantity = $nextQuantity;
        $order->total_cost = $nextTotalCost;
        $order->unit_cost = ProductRdOrder::computeUnitCost($nextTotalCost, $nextQuantity);
        $order->status = $nextStatus;

        if ($paidProvided) {
            $rawPaid = $validated['amount_paid'];
            if ($nextStatus === 'quoted' && ($rawPaid === null || (float) $rawPaid <= 0)) {
                $order->amount_paid = 0.0;
            } elseif (in_array($nextStatus, ['paid', 'received'], true) && ($rawPaid === null || (float) $rawPaid <= 0)) {
                $order->amount_paid = $nextTotalCost;
            } else {
                $order->amount_paid = round(min($nextTotalCost, max(0.0, (float) ($rawPaid ?? 0))), 2);
            }
        } else {
            // Inline status-only update or non-paid field edit
            if (in_array($nextStatus, ['paid', 'received'], true) && (float) $order->amount_paid < $nextTotalCost) {
                $order->amount_paid = $nextTotalCost;
            } elseif ($nextStatus === 'quoted' && array_key_exists('status', $validated)) {
                $order->amount_paid = 0.0;
            } elseif ((float) $order->amount_paid > $nextTotalCost) {
                $order->amount_paid = $nextTotalCost;
            }
        }

        if ($request->hasFile('receipt')) {
            /** @var UploadedFile $receiptFile */
            $receiptFile = $request->file('receipt');
            $this->storeUploadedOrderReceipt($order, $receiptFile);
        }

        $order->save();
        $order->load('item');

        if ($request->expectsJson()) {
            return response()->json(array_merge([
                'ok'      => true,
                'message' => 'Saved',
                'order'   => $this->serializeOrder($order),
            ], $this->buildOrderMutationRollups()));
        }

        return redirect()->route('products.rd.index')->with('success', 'Order updated.');
    }

    public function destroyOrder(Request $request, ProductRdOrder $order)
    {
        $orderId = (int) $order->id;
        $order->delete();

        if ($request->expectsJson()) {
            return response()->json(array_merge([
                'ok'       => true,
                'message'  => 'Deleted',
                'order_id' => $orderId,
            ], $this->buildOrderMutationRollups()));
        }

        return redirect()->route('products.rd.index')->with('success', 'Order removed.');
    }

    public function uploadOrderReceipt(Request $request, ProductRdOrder $order)
    {
        $fileKey = $request->hasFile('file') || !$request->hasFile('receipt') ? 'file' : 'receipt';
        if (!$request->hasFile('file') && ($request->hasFile('receipt') || $request->exists('receipt'))) {
            $fileKey = 'receipt';
        }

        $request->validate([
            $fileKey => 'required|file|mimes:pdf,png,jpg,jpeg,webp|max:20480',
        ], [
            "{$fileKey}.required" => 'Please choose a receipt or invoice file to upload.',
            "{$fileKey}.mimes"    => 'Unsupported file type. Upload a PDF, PNG, JPG, or WEBP file.',
            "{$fileKey}.max"      => 'Receipt file must not exceed 20 MB.',
        ]);

        /** @var UploadedFile $file */
        $file = $request->file($fileKey);
        $this->storeUploadedOrderReceipt($order, $file);
        $order->save();
        $order->load('item');

        $serialized = $this->serializeOrder($order);

        if ($request->expectsJson()) {
            return response()->json(array_merge([
                'ok'      => true,
                'message' => 'Receipt uploaded.',
                'order'   => $serialized,
            ], $serialized['receipt']));
        }

        return redirect()->route('products.rd.index')->with('success', 'Receipt uploaded.');
    }

    public function showOrderReceipt(Request $request, ProductRdOrder $order)
    {
        $disk = Storage::disk(ProductRdOrder::RECEIPT_STORAGE_DISK);
        if (!$order->hasReceipt() || !$disk->exists((string) $order->receipt_path)) {
            abort(404, 'Receipt file not found.');
        }

        $rawName = $order->receipt_name ?: basename((string) $order->receipt_path);
        $safeName = trim((string) preg_replace('/[\r\n"\\\\\/]+/', '_', $rawName)) ?: 'receipt';
        $mime = $order->receipt_mime ?: 'application/octet-stream';

        if ($request->boolean('download')) {
            return $disk->download((string) $order->receipt_path, $safeName, [
                'Content-Type'           => $mime,
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        return response()->file($disk->path((string) $order->receipt_path), [
            'Content-Type'           => $mime,
            'Content-Disposition'    => 'inline; filename="' . $safeName . '"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control'          => 'private, no-cache',
        ]);
    }

    public function destroyOrderReceipt(Request $request, ProductRdOrder $order)
    {
        $order->deleteStoredReceiptFile();
        $order->clearReceiptAttributes();
        $order->save();
        $order->load('item');

        $serialized = $this->serializeOrder($order);

        if ($request->expectsJson()) {
            return response()->json([
                'ok'      => true,
                'message' => 'Receipt removed.',
                'receipt' => $serialized['receipt'],
                'order'   => $serialized,
            ]);
        }

        return redirect()->route('products.rd.index')->with('success', 'Receipt removed.');
    }

    private function normalizeOrderScopeInput(Request $request): void
    {
        $merge = [];

        if ($request->has('regional_sku')) {
            $raw = trim((string) $request->input('regional_sku'));
            if ($raw === '' || strtolower($raw) === 'shared') {
                $merge['product_rd_item_id'] = null;
                $merge['market'] = null;
            } elseif (preg_match('/^(\d+)[:_](qatar|pakistan)$/i', $raw, $m)) {
                $merge['product_rd_item_id'] = (int) $m[1];
                $merge['market'] = strtolower($m[2]);
            } elseif (ctype_digit($raw)) {
                $merge['product_rd_item_id'] = (int) $raw;
            }
        } elseif ($request->has('sku_id') && !$request->has('product_rd_item_id')) {
            $rawSku = $request->input('sku_id');
            $merge['product_rd_item_id'] = ($rawSku === null || $rawSku === '' || strtolower((string) $rawSku) === 'shared')
                ? null
                : $rawSku;
        }

        if ($request->has('market') && trim((string) $request->input('market')) === '') {
            $merge['market'] = null;
        }

        if (!empty($merge)) {
            $request->merge($merge);
        }
    }

    private function storeUploadedOrderReceipt(ProductRdOrder $order, UploadedFile $file): void
    {
        $order->deleteStoredReceiptFile();

        $ext = strtolower(trim((string) ($file->getClientOriginalExtension() ?: $file->extension() ?: 'bin')));
        $ext = preg_replace('/[^a-z0-9]/', '', $ext) ?: 'bin';
        $filename = Str::uuid()->toString() . '.' . $ext;
        $relativePath = ProductRdOrder::RECEIPT_STORAGE_DIR . '/' . $filename;

        $disk = Storage::disk(ProductRdOrder::RECEIPT_STORAGE_DISK);
        $disk->put($relativePath, (string) file_get_contents($file->getRealPath()));

        $originalName = trim((string) $file->getClientOriginalName());
        if ($originalName === '') {
            $originalName = "receipt.{$ext}";
        }
        $originalName = Str::limit($originalName, 255, '');

        $order->receipt_path = $relativePath;
        $order->receipt_name = $originalName;
        $order->receipt_mime = $this->resolvePackagingMime($file, $ext);
        $order->receipt_uploaded_at = now();
    }

    private function orderedProductionOrders()
    {
        return ProductRdOrder::with('item')
            ->orderByRaw('CASE WHEN order_date IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('order_date')
            ->orderByDesc('id')
            ->get();
    }

    private function buildOrderMutationRollups(): array
    {
        $items = ProductRdItem::orderBy('id')->get();
        $orders = $this->orderedProductionOrders();

        return [
            'currency_summaries' => $this->buildCurrencySummaries($orders),
            'sku_cost_rollups'   => $this->buildSkuCostRollups($items, $orders),
        ];
    }

    /**
     * Strictly separates totals by currency (PKR and QAR are never combined).
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildCurrencySummaries($orders): array
    {
        $summaries = [];
        foreach (array_keys(ProductRdOrder::CURRENCIES) as $currency) {
            $bucket = $orders->filter(fn (ProductRdOrder $o) => strtoupper((string) $o->currency) === $currency);
            if ($bucket->isEmpty()) {
                continue;
            }

            $totalOrdered = round((float) $bucket->sum(fn (ProductRdOrder $o) => (float) $o->total_cost), 2);
            $totalPaid = round((float) $bucket->sum(fn (ProductRdOrder $o) => (float) $o->amount_paid), 2);
            $balanceDue = round((float) $bucket->sum(fn (ProductRdOrder $o) => $o->balanceDue()), 2);

            $summaries[] = [
                'currency'              => $currency,
                'order_count'           => $bucket->count(),
                'total_ordered'         => $totalOrdered,
                'total_ordered_display' => $this->formatCurrencyAmount($totalOrdered, $currency),
                'total_paid'            => $totalPaid,
                'total_paid_display'    => $this->formatCurrencyAmount($totalPaid, $currency),
                'balance_due'           => $balanceDue,
                'balance_due_display'   => $this->formatCurrencyAmount($balanceDue, $currency),
            ];
        }

        return $summaries;
    }

    /**
     * Computes per-Regional-SKU Est. Unit Cost (sum of latest unit_cost per component type)
     * and total SKU spend in that Regional SKU's currency (PKR for Pakistan, QAR for Qatar).
     *
     * @return array<string, array<string, mixed>>
     */
    private function buildSkuCostRollups($items, $orders): array
    {
        $rollups = [];

        foreach ($items as $item) {
            foreach (['qatar', 'pakistan'] as $market) {
                $rowKey = "{$item->id}_{$market}";
                $currency = ProductRdOrder::marketDefaultCurrency($market);

                $matching = $orders->filter(function (ProductRdOrder $o) use ($item, $market, $currency) {
                    if ((int) $o->product_rd_item_id !== (int) $item->id) {
                        return false;
                    }
                    if (strtoupper((string) $o->currency) !== $currency) {
                        return false;
                    }

                    return $o->market === null || $o->market === $market;
                });

                if ($matching->isEmpty()) {
                    $rollups[$rowKey] = [
                        'row_key'                 => $rowKey,
                        'currency'                => $currency,
                        'est_unit_cost'           => null,
                        'est_unit_cost_display'   => null,
                        'total_sku_spend'         => 0.0,
                        'total_sku_spend_display' => null,
                        'breakdown'               => [],
                        'tooltip'                 => '',
                    ];
                    continue;
                }

                // Orders are already sorted newest-first (order_date DESC NULLS LAST, id DESC)
                $latestByComponent = [];
                foreach ($matching as $order) {
                    $comp = (string) $order->component_type;
                    if (!in_array($comp, ProductRdOrder::UNIT_COST_COMPONENTS, true)) {
                        continue;
                    }
                    if (!isset($latestByComponent[$comp])) {
                        $latestByComponent[$comp] = $order;
                    }
                }

                $breakdown = [];
                $estUnitSum = 0.0;
                foreach (ProductRdOrder::UNIT_COST_COMPONENTS as $comp) {
                    if (!isset($latestByComponent[$comp])) {
                        continue;
                    }
                    /** @var ProductRdOrder $latest */
                    $latest = $latestByComponent[$comp];
                    $uCost = (float) $latest->unit_cost;
                    $estUnitSum += $uCost;
                    $breakdown[] = [
                        'component'         => $comp,
                        'label'             => ProductRdOrder::COMPONENT_TYPES[$comp] ?? $comp,
                        'unit_cost'         => round($uCost, 4),
                        'unit_cost_display' => $this->formatUnitCost($uCost, $currency),
                        'quantity'          => (int) $latest->quantity,
                        'total_cost'        => round((float) $latest->total_cost, 2),
                    ];
                }

                $totalSpend = round((float) $matching->sum(fn (ProductRdOrder $o) => (float) $o->total_cost), 2);
                $estUnitCost = !empty($breakdown) ? round($estUnitSum, 4) : null;
                $estDisplay = $estUnitCost !== null ? ($this->formatUnitCost($estUnitCost, $currency) . ' / unit') : null;
                $totalSpendDisplay = $totalSpend > 0 ? $this->formatCurrencyAmount($totalSpend, $currency) : null;

                $tooltipParts = array_map(
                    fn (array $b) => "{$b['label']}: {$b['unit_cost_display']}/u (" . number_format($b['quantity']) . ')',
                    $breakdown
                );
                if ($totalSpendDisplay !== null) {
                    $tooltipParts[] = "SKU Spend: {$totalSpendDisplay}";
                }

                $rollups[$rowKey] = [
                    'row_key'                 => $rowKey,
                    'currency'                => $currency,
                    'est_unit_cost'           => $estUnitCost,
                    'est_unit_cost_display'   => $estDisplay,
                    'total_sku_spend'         => $totalSpend,
                    'total_sku_spend_display' => $totalSpendDisplay,
                    'breakdown'               => $breakdown,
                    'tooltip'                 => implode(' · ', $tooltipParts),
                ];
            }
        }

        return $rollups;
    }

    private function serializeOrder(ProductRdOrder $order): array
    {
        $currency = ProductRdOrder::normalizeCurrency($order->currency);
        $totalCost = round((float) $order->total_cost, 2);
        $amountPaid = round((float) $order->amount_paid, 2);
        $balanceDue = $order->balanceDue();
        $unitCost = round((float) $order->unit_cost, 4);

        $uploadUrl = route('products.rd.orders.receipt.upload', ['order' => $order->id]);
        $removeUrl = route('products.rd.orders.receipt.destroy', ['order' => $order->id]);
        $hasReceipt = $order->hasReceipt();
        $versionParam = $order->receipt_uploaded_at ? (string) $order->receipt_uploaded_at->timestamp : (string) time();

        $receipt = [
            'has_receipt'  => $hasReceipt,
            'name'         => $hasReceipt ? ($order->receipt_name ?: basename((string) $order->receipt_path)) : null,
            'mime'         => $hasReceipt ? ($order->receipt_mime ?: 'application/octet-stream') : null,
            'uploaded_at'  => $order->receipt_uploaded_at?->toIso8601String(),
            'preview_url'  => $hasReceipt ? route('products.rd.orders.receipt.show', ['order' => $order->id, 'v' => $versionParam]) : null,
            'download_url' => $hasReceipt ? route('products.rd.orders.receipt.show', ['order' => $order->id, 'download' => 1, 'v' => $versionParam]) : null,
            'is_image'     => $hasReceipt && $order->isReceiptImage(),
            'is_pdf'       => $hasReceipt && $order->isReceiptPdf(),
            'upload_url'   => $uploadUrl,
            'remove_url'   => $removeUrl,
        ];

        $regionalSkuValue = $order->product_rd_item_id !== null
            ? ($order->market ? "{$order->product_rd_item_id}:{$order->market}" : (string) $order->product_rd_item_id)
            : '';

        return [
            'id'                   => (int) $order->id,
            'product_rd_item_id'   => $order->product_rd_item_id ? (int) $order->product_rd_item_id : null,
            'market'               => $order->market,
            'regional_sku'         => $regionalSkuValue,
            'scope_key'            => $order->scopeKey(),
            'scope_label'          => $order->scopeLabel(),
            'component_type'       => $order->component_type,
            'component_label'      => $order->componentLabel(),
            'supplier_name'        => $order->supplier_name ?? '',
            'quantity'             => (int) $order->quantity,
            'currency'             => $currency,
            'total_cost'           => $totalCost,
            'total_cost_display'   => $this->formatCurrencyAmount($totalCost, $currency),
            'unit_cost'            => $unitCost,
            'unit_cost_display'    => $this->formatUnitCost($unitCost, $currency),
            'amount_paid'          => $amountPaid,
            'amount_paid_display'  => $this->formatCurrencyAmount($amountPaid, $currency),
            'balance_due'          => $balanceDue,
            'balance_due_display'  => $this->formatCurrencyAmount($balanceDue, $currency),
            'status'               => $order->status,
            'status_label'         => $order->statusLabel(),
            'order_date'           => $order->order_date?->format('Y-m-d'),
            'order_date_display'   => $order->order_date?->format('d M Y'),
            'notes'                => $order->notes ?? '',
            'receipt'              => $receipt,
            'update_url'           => route('products.rd.orders.update', ['order' => $order->id]),
            'delete_url'           => route('products.rd.orders.destroy', ['order' => $order->id]),
        ];
    }

    private function formatCurrencyAmount(float $amount, string $currency): string
    {
        $decimals = abs($amount - round($amount)) < 0.005 ? 0 : 2;

        return $currency . ' ' . number_format($amount, $decimals);
    }

    private function formatUnitCost(float $unitCost, string $currency): string
    {
        if (abs($unitCost - round($unitCost)) < 0.0001) {
            return $currency . ' ' . number_format($unitCost, 0);
        }

        $twoDec = round($unitCost, 2);
        if (abs($unitCost - $twoDec) < 0.0001 || $unitCost >= 1) {
            return $currency . ' ' . number_format($unitCost, 2);
        }

        $formatted = rtrim(rtrim(number_format($unitCost, 4, '.', ','), '0'), '.');

        return $currency . ' ' . $formatted;
    }

    private function nullIfBlank(mixed $val): ?string
    {
        if ($val === null) {
            return null;
        }
        $trimmed = trim((string) $val);

        return $trimmed === '' ? null : $trimmed;
    }
}
