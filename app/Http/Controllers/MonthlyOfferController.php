<?php

namespace App\Http\Controllers;

use App\Models\Combo;
use App\Models\MonthlyOffer;
use App\Models\Service;
use App\Models\ServiceFreebiePackage;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class MonthlyOfferController extends Controller
{
    /**
     * Canonical eager-load relations for MonthlyOffer views and JSON payloads.
     *
     * @var list<string>
     */
    private const OFFER_RELATIONS = [
        'combo.services:id,name,price,duration',
        'combos.services:id,name,price,duration',
        'freebiePackage.anchorService:id,name,price,duration',
        'freebiePackage.eligibleServices:id,name,price,duration',
        'serviceFreebiePackages.anchorService:id,name,price,duration',
        'serviceFreebiePackages.eligibleServices:id,name,price,duration',
        'services:id,name,category_id,price,duration',
        'services.category:id,name',
        'creator:id,name',
        'quotaParent:id,title,campaign_group',
    ];

    /**
     * Universal Read-Only Monthly Offers Board accessible to ALL operational roles
     * (Admin, Salon Manager, Salon Staff, Ops Lead, Sales Coordinator, Chat Agent,
     * Marketing Specialist, Social Media Editor). Strictly HTTP 403 for Legal Team.
     */
    public function index(Request $request)
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($user && $user->canViewMonthlyOffers(), 403, 'You do not have permission to view Monthly Offers.');

        $todayQatar = Carbon::now('Asia/Qatar');
        $monthlyOffers = MonthlyOffer::with(self::OFFER_RELATIONS)
            ->orderByDesc('is_active')
            ->orderBy('valid_until')
            ->orderByDesc('id')
            ->get();

        $canEditOffers = $user->canEdit('services');
        $canDeleteOffers = $user->isAdmin();
        $canManageOfferGraphics = $user->canManageMonthlyOfferGraphics();
        $canManageOfferPlan = $user->canManageMonthlyOfferPlan();
        $combos = $canEditOffers
            ? Combo::with('services')->orderBy('name')->orderBy('price')->orderBy('id')->get()
            : collect();
        $freebiePackages = $canEditOffers
            ? ServiceFreebiePackage::with(['anchorService', 'eligibleServices'])->orderBy('name')->orderBy('price')->orderBy('id')->get()
            : collect();
        $catalogServices = $canEditOffers
            ? Service::with('category:id,name')->orderBy('name')->get(['id', 'name', 'category_id', 'price', 'duration'])
            : collect();

        $layoutView = $user->isSalonStaff() ? 'layouts.portal' : 'layouts.app';

        return view('services.offers-standalone', compact(
            'monthlyOffers',
            'todayQatar',
            'canEditOffers',
            'canDeleteOffers',
            'canManageOfferGraphics',
            'canManageOfferPlan',
            'combos',
            'freebiePackages',
            'catalogServices',
            'layoutView'
        ));
    }

    public function store(Request $request)
    {
        abort_unless($request->user()?->canEdit('services'), 403, 'You do not have permission to create monthly offers.');

        [$attributes, $serviceIds, $freebieSyncMap, $comboSyncMap] = $this->validateOffer($request);
        $attributes['created_by'] = Auth::id();
        $attributes['is_active'] = $request->boolean('is_active', true);

        $storedGraphicPath = null;
        if ($request->hasFile('graphic_post')) {
            $storedGraphicPath = $request->file('graphic_post')->store('monthly-offers/graphics', 'public');
            $attributes['graphic_post_path'] = $storedGraphicPath;
        }

        $storedFlyerMeta = null;
        if ($request->hasFile('flyer_file')) {
            $storedFlyerMeta = $this->persistFlyerUpload($request->file('flyer_file'));
            $attributes = array_merge($attributes, $storedFlyerMeta);
            if (($attributes['flyer_status'] ?? MonthlyOffer::FLYER_TO_DESIGN) === MonthlyOffer::FLYER_TO_DESIGN) {
                $attributes['flyer_status'] = MonthlyOffer::FLYER_READY;
            }
        }

        try {
            DB::transaction(function () use ($attributes, $serviceIds, $freebieSyncMap, $comboSyncMap) {
                $offer = MonthlyOffer::create($attributes);
                $offer->services()->sync($serviceIds);
                $offer->serviceFreebiePackages()->sync($freebieSyncMap);
                $offer->combos()->sync($comboSyncMap);
            });
        } catch (\Throwable $e) {
            if ($storedGraphicPath) {
                Storage::disk('public')->delete($storedGraphicPath);
            }
            if ($storedFlyerMeta && ! empty($storedFlyerMeta['flyer_path'])) {
                Storage::disk(MonthlyOffer::FLYER_STORAGE_DISK)->delete($storedFlyerMeta['flyer_path']);
            }
            throw $e;
        }

        return redirect()->route('services.index', ['tab' => 'offers'])
            ->with('success', 'Monthly offer published successfully.');
    }

    /**
     * Clone selected (or all) offers from `source_month` into `target_month` as brand-new records
     * inside a DB transaction, preserving historical offers untouched and skipping duplicates.
     */
    public function carryForward(Request $request)
    {
        abort_unless(
            $request->user()?->canEdit('services'),
            403,
            'You do not have permission to carry forward monthly offers.'
        );

        $validated = $request->validate([
            'source_month' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'target_month' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/', 'different:source_month'],
            'offer_ids' => ['nullable', 'array'],
            'offer_ids.*' => ['integer', 'exists:monthly_offers,id'],
            'replace_month_in_title' => ['nullable', 'boolean'],
            'status' => ['nullable', 'string', Rule::in(['active', 'draft'])],
        ], [
            'source_month.regex' => 'Source month must be in YYYY-MM format.',
            'target_month.regex' => 'Target month must be in YYYY-MM format.',
            'target_month.different' => 'Target month must be different from the source month.',
        ]);

        $sourceMonth = (string) $validated['source_month'];
        $targetMonth = (string) $validated['target_month'];
        $replaceMonthInTitle = array_key_exists('replace_month_in_title', $validated)
            ? filter_var($validated['replace_month_in_title'], FILTER_VALIDATE_BOOLEAN)
            : true;
        $targetStatus = (string) ($validated['status'] ?? 'active');
        $isActive = ($targetStatus === 'active');

        $sourceStart = Carbon::createFromFormat('Y-m', $sourceMonth, 'Asia/Qatar')->startOfMonth();
        $sourceEnd = $sourceStart->copy()->endOfMonth();
        $targetStart = Carbon::createFromFormat('Y-m', $targetMonth, 'Asia/Qatar')->startOfMonth();
        $targetEnd = $targetStart->copy()->endOfMonth();

        $sourceQuery = MonthlyOffer::with(['services', 'serviceFreebiePackages', 'combos'])
            ->whereDate('valid_from', '<=', $sourceEnd->toDateString())
            ->whereDate('valid_until', '>=', $sourceStart->toDateString())
            ->orderBy('id');

        if (array_key_exists('offer_ids', $validated) && is_array($validated['offer_ids'])) {
            $selectedIds = array_values(array_unique(array_map('intval', $validated['offer_ids'])));
            if (empty($selectedIds)) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Please select at least one offer to carry forward.',
                ], 422);
            }
            $sourceQuery->whereIn('id', $selectedIds);
        }

        $sourceOffers = $sourceQuery->get();

        // Build normalized duplicate key set from all offers already present in target_month
        $existingTargetOffers = MonthlyOffer::query()
            ->whereDate('valid_from', '<=', $targetEnd->toDateString())
            ->whereDate('valid_until', '>=', $targetStart->toDateString())
            ->get(['title', 'branch_scope']);

        $existingKeys = [];
        foreach ($existingTargetOffers as $existing) {
            $existingKeys[self::normalizeCarryForwardDuplicateKey((string) $existing->title, (string) $existing->branch_scope)] = true;
        }

        $createdIds = [];
        $skippedCount = 0;
        $copiedPublicFiles = [];
        $copiedLocalFiles = [];

        try {
            DB::transaction(function () use (
                $sourceOffers,
                $sourceStart,
                $targetStart,
                $targetEnd,
                $replaceMonthInTitle,
                $isActive,
                &$existingKeys,
                &$createdIds,
                &$skippedCount,
                &$copiedPublicFiles,
                &$copiedLocalFiles
            ): void {
                foreach ($sourceOffers as $source) {
                    $newTitle = $replaceMonthInTitle
                        ? self::replaceMonthInOfferTitle((string) $source->title, $sourceStart, $targetStart)
                        : trim((string) $source->title);

                    $branchScope = (string) ($source->branch_scope ?: 'all');
                    $dupKey = self::normalizeCarryForwardDuplicateKey($newTitle, $branchScope);

                    if (isset($existingKeys[$dupKey])) {
                        $skippedCount++;
                        continue;
                    }

                    $clone = $source->replicate(['quota_shared_with_offer_id']);
                    $clone->title = Str::limit($newTitle, 180, '');
                    $clone->valid_from = $targetStart->toDateString();
                    $clone->valid_until = $targetEnd->toDateString();
                    $clone->is_active = $isActive;
                    $clone->created_by = Auth::id();
                    $clone->quota_shared_with_offer_id = null;

                    // Duplicate stored graphic/flyer assets into isolated paths so historical offers stay immutable
                    $clone->graphic_post_path = null;
                    if (filled($source->graphic_post_path) && Storage::disk('public')->exists($source->graphic_post_path)) {
                        $ext = strtolower((string) pathinfo((string) $source->graphic_post_path, PATHINFO_EXTENSION)) ?: 'png';
                        $newGraphicPath = 'monthly-offers/graphics/' . Str::uuid()->toString() . '.' . $ext;
                        if (Storage::disk('public')->copy($source->graphic_post_path, $newGraphicPath)) {
                            $clone->graphic_post_path = $newGraphicPath;
                            $copiedPublicFiles[] = $newGraphicPath;
                        }
                    }

                    $clone->flyer_path = null;
                    if (filled($source->flyer_path) && Storage::disk(MonthlyOffer::FLYER_STORAGE_DISK)->exists($source->flyer_path)) {
                        $ext = strtolower((string) pathinfo((string) $source->flyer_path, PATHINFO_EXTENSION)) ?: 'png';
                        $newFlyerPath = MonthlyOffer::FLYER_STORAGE_DIR . '/' . Str::uuid()->toString() . '.' . $ext;
                        if (Storage::disk(MonthlyOffer::FLYER_STORAGE_DISK)->copy($source->flyer_path, $newFlyerPath)) {
                            $clone->flyer_path = $newFlyerPath;
                            $copiedLocalFiles[] = $newFlyerPath;
                        }
                    } else {
                        $clone->flyer_name = null;
                        $clone->flyer_mime = null;
                        $clone->flyer_uploaded_at = null;
                    }

                    $clone->save();

                    // Clone linked service / combo / freebie pivot relations cleanly
                    $serviceIds = $source->services->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
                    if (! empty($serviceIds)) {
                        $clone->services()->sync($serviceIds);
                    }

                    $freebieSync = [];
                    foreach ($source->serviceFreebiePackages->values() as $idx => $pkg) {
                        $freebieSync[(int) $pkg->id] = ['sort_order' => (int) ($pkg->pivot?->sort_order ?? $idx)];
                    }
                    if (! empty($freebieSync)) {
                        $clone->serviceFreebiePackages()->sync($freebieSync);
                    }

                    $comboSync = [];
                    foreach ($source->combos->values() as $idx => $combo) {
                        $comboSync[(int) $combo->id] = ['sort_order' => (int) ($combo->pivot?->sort_order ?? $idx)];
                    }
                    if (! empty($comboSync)) {
                        $clone->combos()->sync($comboSync);
                    }

                    $existingKeys[$dupKey] = true;
                    $createdIds[] = (int) $clone->id;
                }
            });
        } catch (\Throwable $e) {
            foreach ($copiedPublicFiles as $p) {
                Storage::disk('public')->delete($p);
            }
            foreach ($copiedLocalFiles as $p) {
                Storage::disk(MonthlyOffer::FLYER_STORAGE_DISK)->delete($p);
            }
            throw $e;
        }

        $todayQatar = Carbon::now('Asia/Qatar');
        $createdOffers = ! empty($createdIds)
            ? MonthlyOffer::with(self::OFFER_RELATIONS)->whereIn('id', $createdIds)->orderBy('id')->get()
            : collect();

        $createdCount = $createdOffers->count();
        $targetMonthLabel = $targetStart->format('F Y');
        $targetTab = ! $isActive
            ? 'all'
            : ($todayQatar->copy()->startOfDay()->lt($targetStart)
                ? 'upcoming'
                : ($todayQatar->copy()->startOfDay()->gt($targetEnd) ? 'expired' : 'active'));

        if ($createdCount > 0 && $skippedCount > 0) {
            $message = sprintf(
                'Carried forward %d %s to %s (%d %s skipped).',
                $createdCount,
                Str::plural('offer', $createdCount),
                $targetMonthLabel,
                $skippedCount,
                Str::plural('duplicate', $skippedCount)
            );
        } elseif ($createdCount > 0) {
            $message = sprintf(
                'Carried forward %d %s to %s.',
                $createdCount,
                Str::plural('offer', $createdCount),
                $targetMonthLabel
            );
        } elseif ($skippedCount > 0) {
            $message = sprintf(
                'All %d selected %s already exist in %s (0 new offers created).',
                $skippedCount,
                Str::plural('offer', $skippedCount),
                $targetMonthLabel
            );
        } else {
            $message = 'No matching offers found in ' . $sourceStart->format('F Y') . ' to carry forward.';
        }

        return response()->json([
            'ok' => true,
            'source_month' => $sourceMonth,
            'target_month' => $targetMonth,
            'target_tab' => $targetTab,
            'created_count' => $createdCount,
            'skipped_count' => $skippedCount,
            'created_offers' => $createdOffers->map(fn (MonthlyOffer $o) => $o->toPlaybookPayload($todayQatar))->values()->all(),
            'message' => $message,
        ]);
    }

    /**
     * Normalize title + branch_scope for idempotent Carry Forward duplicate detection.
     */
    private static function normalizeCarryForwardDuplicateKey(string $title, string $branchScope): string
    {
        $normTitle = strtolower(trim((string) preg_replace('/\s+/', ' ', $title)));
        $normBranch = strtolower(trim($branchScope ?: 'all'));

        return $normTitle . '|' . $normBranch;
    }

    /**
     * Replace source month name (full or 3-letter abbreviation) and rolled-over year in offer titles,
     * preserving original uppercase/title/lowercase formatting cleanly.
     */
    private static function replaceMonthInOfferTitle(string $title, Carbon $sourceMonth, Carbon $targetMonth): string
    {
        $updated = trim($title);
        if ($updated === '') {
            return $updated;
        }

        $matchCase = static function (string $matched, string $replacement): string {
            if ($matched === strtoupper($matched)) {
                return strtoupper($replacement);
            }
            if ($matched === strtolower($matched)) {
                return strtolower($replacement);
            }

            return $replacement;
        };

        $srcFull = $sourceMonth->format('F');
        $tgtFull = $targetMonth->format('F');
        $updated = (string) preg_replace_callback(
            '/\b' . preg_quote($srcFull, '/') . '\b/i',
            static fn (array $m): string => $matchCase($m[0], $tgtFull),
            $updated
        );

        $srcShort = $sourceMonth->format('M');
        $tgtShort = $targetMonth->format('M');
        if (strcasecmp($srcShort, $srcFull) !== 0) {
            $updated = (string) preg_replace_callback(
                '/\b' . preg_quote($srcShort, '/') . '\b/i',
                static fn (array $m): string => $matchCase($m[0], $tgtShort),
                $updated
            );
        }

        if ($sourceMonth->year !== $targetMonth->year) {
            $updated = (string) preg_replace(
                '/\b' . preg_quote((string) $sourceMonth->year, '/') . '\b/',
                (string) $targetMonth->year,
                $updated
            );
        }

        return trim((string) preg_replace('/\s+/', ' ', $updated));
    }

    public function update(Request $request, MonthlyOffer $monthlyOffer)
    {
        abort_unless($request->user()?->canEdit('services'), 403, 'You do not have permission to edit monthly offers.');

        [$attributes, $serviceIds, $freebieSyncMap, $comboSyncMap] = $this->validateOffer($request, $monthlyOffer);
        $attributes['is_active'] = $request->boolean('is_active', $monthlyOffer->is_active);

        $oldGraphicPath = $monthlyOffer->graphic_post_path;
        $newGraphicPath = null;
        $shouldDeleteOldGraphic = false;

        if ($request->hasFile('graphic_post')) {
            $newGraphicPath = $request->file('graphic_post')->store('monthly-offers/graphics', 'public');
            $attributes['graphic_post_path'] = $newGraphicPath;
            $shouldDeleteOldGraphic = filled($oldGraphicPath);
        } elseif ($request->boolean('remove_graphic_post')) {
            $attributes['graphic_post_path'] = null;
            $shouldDeleteOldGraphic = filled($oldGraphicPath);
        }

        $oldFlyerPath = $monthlyOffer->flyer_path;
        $newFlyerMeta = null;
        $shouldDeleteOldFlyer = false;

        if ($request->hasFile('flyer_file')) {
            $newFlyerMeta = $this->persistFlyerUpload($request->file('flyer_file'));
            $attributes = array_merge($attributes, $newFlyerMeta);
            $shouldDeleteOldFlyer = filled($oldFlyerPath);
            if (($attributes['flyer_status'] ?? $monthlyOffer->flyer_status) === MonthlyOffer::FLYER_TO_DESIGN) {
                $attributes['flyer_status'] = MonthlyOffer::FLYER_READY;
            }
        } elseif ($request->boolean('remove_flyer_file')) {
            $attributes['flyer_path'] = null;
            $attributes['flyer_name'] = null;
            $attributes['flyer_mime'] = null;
            $attributes['flyer_uploaded_at'] = null;
            $shouldDeleteOldFlyer = filled($oldFlyerPath);
        }

        try {
            DB::transaction(function () use ($monthlyOffer, $attributes, $serviceIds, $freebieSyncMap, $comboSyncMap) {
                $monthlyOffer->update($attributes);
                $monthlyOffer->services()->sync($serviceIds);
                $monthlyOffer->serviceFreebiePackages()->sync($freebieSyncMap);
                $monthlyOffer->combos()->sync($comboSyncMap);
            });
        } catch (\Throwable $e) {
            if ($newGraphicPath) {
                Storage::disk('public')->delete($newGraphicPath);
            }
            if ($newFlyerMeta && ! empty($newFlyerMeta['flyer_path'])) {
                Storage::disk(MonthlyOffer::FLYER_STORAGE_DISK)->delete($newFlyerMeta['flyer_path']);
            }
            throw $e;
        }

        if ($shouldDeleteOldGraphic && $oldGraphicPath && $oldGraphicPath !== $newGraphicPath) {
            $monthlyOffer->deleteStoredGraphicFile($oldGraphicPath);
        }
        if ($shouldDeleteOldFlyer && $oldFlyerPath && $oldFlyerPath !== ($newFlyerMeta['flyer_path'] ?? null)) {
            $monthlyOffer->deleteStoredFlyerFile($oldFlyerPath);
        }

        return redirect()->route('services.index', ['tab' => 'offers'])
            ->with('success', 'Monthly offer updated successfully.');
    }

    public function toggle(Request $request, MonthlyOffer $monthlyOffer)
    {
        abort_unless($request->user()?->canEdit('services'), 403, 'You do not have permission to update monthly offers.');

        $monthlyOffer->update([
            'is_active' => !$monthlyOffer->is_active,
        ]);

        $label = $monthlyOffer->is_active ? 'activated' : 'archived';

        return redirect()->route('services.index', ['tab' => 'offers'])
            ->with('success', "Monthly offer {$label}.");
    }

    public function moveCategory(Request $request, MonthlyOffer $monthlyOffer)
    {
        abort_unless($request->user()?->canEdit('services'), 403, 'You do not have permission to update monthly offers.');

        $validated = $request->validate([
            'category' => ['required', 'string', Rule::in(array_keys(MonthlyOffer::CATEGORIES))],
        ]);

        $monthlyOffer->update([
            'category' => $validated['category'],
        ]);

        return response()->json([
            'ok' => true,
            'id' => $monthlyOffer->id,
            'category' => $monthlyOffer->category,
            'category_label' => $monthlyOffer->categoryLabel(),
        ]);
    }

    public function uploadGraphic(Request $request, MonthlyOffer $monthlyOffer)
    {
        abort_unless(
            $request->user()?->canManageMonthlyOfferGraphics(),
            403,
            'You do not have permission to upload or replace offer graphics.'
        );

        $request->validate([
            'graphic_post' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
        ]);

        $oldPath = $monthlyOffer->graphic_post_path;
        $newPath = $request->file('graphic_post')->store('monthly-offers/graphics', 'public');

        $updates = ['graphic_post_path' => $newPath];
        if (($monthlyOffer->flyer_status ?: MonthlyOffer::FLYER_TO_DESIGN) === MonthlyOffer::FLYER_TO_DESIGN) {
            $updates['flyer_status'] = MonthlyOffer::FLYER_READY;
        }

        $monthlyOffer->update($updates);

        if (filled($oldPath) && $oldPath !== $newPath) {
            $monthlyOffer->deleteStoredGraphicFile($oldPath);
        }

        $monthlyOffer->refresh()->load(self::OFFER_RELATIONS);

        return response()->json([
            'ok' => true,
            'id' => $monthlyOffer->id,
            'graphic_post_url' => $monthlyOffer->graphic_post_url,
            'download_url' => route('offers.graphic.download', $monthlyOffer),
            'graphic_filename' => $monthlyOffer->graphicDownloadFilename(),
            'offer' => $monthlyOffer->toPlaybookPayload(Carbon::now('Asia/Qatar')),
        ]);
    }

    public function deleteGraphic(Request $request, MonthlyOffer $monthlyOffer)
    {
        abort_unless(
            $request->user()?->canManageMonthlyOfferGraphics(),
            403,
            'You do not have permission to remove offer graphics.'
        );

        $oldPath = $monthlyOffer->graphic_post_path;
        $monthlyOffer->update([
            'graphic_post_path' => null,
        ]);

        if (filled($oldPath)) {
            $monthlyOffer->deleteStoredGraphicFile($oldPath);
        }

        $monthlyOffer->refresh()->load(self::OFFER_RELATIONS);

        return response()->json([
            'ok' => true,
            'id' => $monthlyOffer->id,
            'graphic_post_url' => null,
            'download_url' => null,
            'graphic_filename' => null,
            'offer' => $monthlyOffer->toPlaybookPayload(Carbon::now('Asia/Qatar')),
        ]);
    }

    public function downloadGraphic(Request $request, MonthlyOffer $monthlyOffer)
    {
        abort_unless(
            $request->user()?->canViewMonthlyOffers(),
            403,
            'You do not have permission to view Monthly Offers.'
        );

        if (! $monthlyOffer->hasGraphicPost() || ! Storage::disk('public')->exists($monthlyOffer->graphic_post_path)) {
            abort(404, 'No graphic post found for this offer.');
        }

        return Storage::disk('public')->download(
            $monthlyOffer->graphic_post_path,
            $monthlyOffer->graphicDownloadFilename()
        );
    }

    /**
     * Inline Plan Board & Execution Drawer update (channel, statuses, quotas, notes, campaign waves).
     */
    public function updatePlan(Request $request, MonthlyOffer $monthlyOffer)
    {
        abort_unless(
            $request->user()?->canManageMonthlyOfferPlan(),
            403,
            'You do not have permission to update the Monthly Sales Plan.'
        );

        $validated = $request->validate([
            'price_label' => ['sometimes', 'nullable', 'string', 'max:80'],
            'funnel_role' => ['sometimes', 'nullable', 'string', 'max:80'],
            'channels' => ['sometimes', 'array', 'min:1'],
            'channels.*' => ['required', 'string', Rule::in(MonthlyOffer::CHANNELS)],
            'channel_strategy' => ['sometimes', 'string', Rule::in(array_keys(MonthlyOffer::CHANNEL_STRATEGIES))],
            'paid_ad_priority' => ['sometimes', 'nullable', 'string', 'max:60'],
            'campaign_group' => ['sometimes', 'nullable', 'string', 'max:80'],
            'workflow_status' => ['sometimes', 'string', Rule::in(array_keys(MonthlyOffer::WORKFLOW_STATUSES))],
            'workflow_steps' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'content_plan_notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'stories_notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'wave_1_label' => ['sometimes', 'nullable', 'string', 'max:60'],
            'wave_1_hook' => ['sometimes', 'nullable', 'string', 'max:255'],
            'wave_2_label' => ['sometimes', 'nullable', 'string', 'max:60'],
            'wave_2_hook' => ['sometimes', 'nullable', 'string', 'max:255'],
            'flyer_status' => ['sometimes', 'string', Rule::in(array_keys(MonthlyOffer::FLYER_STATUSES))],
            'flyer_audit_note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'video_status' => ['sometimes', 'string', Rule::in(array_keys(MonthlyOffer::VIDEO_STATUSES))],
            'video_audit_note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'ad_creative_status' => ['sometimes', 'string', Rule::in(array_keys(MonthlyOffer::AD_CREATIVE_STATUSES))],
            'ad_creative_audit_note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'videos_done' => ['sometimes', 'integer', 'min:0'],
            'ad_creatives_done' => ['sometimes', 'integer', 'min:0'],
            'service_items' => ['sometimes', 'nullable', 'array'],
            'service_items.*.name' => ['nullable', 'string', 'max:160'],
            'service_items.*.detail' => ['nullable', 'string', 'max:160'],
            'service_items.*.is_free' => ['nullable', 'boolean'],
        ]);

        if (array_key_exists('channels', $validated)) {
            $normalizedChannels = MonthlyOffer::normalizeChannels($validated['channels']);
            $validated['channels'] = $normalizedChannels;
            $validated['channel_strategy'] = MonthlyOffer::deriveLegacyChannelStrategy($normalizedChannels);
        } elseif (array_key_exists('channel_strategy', $validated)) {
            $validated['channels'] = MonthlyOffer::mapLegacyStrategyToChannels($validated['channel_strategy']);
        }

        if (array_key_exists('service_items', $validated)) {
            $cleanItems = MonthlyOffer::normalizeServiceItems($validated['service_items']);
            $validated['service_items'] = ! empty($cleanItems) ? $cleanItems : null;
        }

        $nullableStrings = [
            'price_label', 'funnel_role', 'paid_ad_priority', 'campaign_group',
            'workflow_steps', 'content_plan_notes', 'stories_notes',
            'wave_1_label', 'wave_1_hook', 'wave_2_label', 'wave_2_hook',
            'flyer_audit_note', 'video_audit_note', 'ad_creative_audit_note',
        ];
        foreach ($nullableStrings as $field) {
            if (array_key_exists($field, $validated)) {
                $clean = trim((string) ($validated[$field] ?? ''));
                $validated[$field] = $clean !== '' ? $clean : null;
            }
        }

        $monthlyOffer->update($validated);
        $monthlyOffer->refresh()->load(self::OFFER_RELATIONS);

        $payload = $monthlyOffer->toPlaybookPayload(Carbon::now('Asia/Qatar'));

        return response()->json([
            'ok' => true,
            'id' => $monthlyOffer->id,
            'offer' => $payload,
        ]);
    }

    /**
     * Upload or replace private offer graphic post (stored under local/offer-flyers).
     */
    public function uploadFlyer(Request $request, MonthlyOffer $monthlyOffer)
    {
        abort_unless(
            $request->user()?->canManageMonthlyOfferPlan(),
            403,
            'You do not have permission to upload graphic posts.'
        );

        $fileKey = $request->hasFile('file') || (! $request->hasFile('flyer') && ! $request->exists('flyer'))
            ? 'file'
            : 'flyer';

        $request->validate([
            $fileKey => ['required', 'file', 'mimes:pdf,png,jpg,jpeg,webp,svg', 'max:20480'],
        ], [
            "{$fileKey}.required" => 'Please choose a graphic post file to upload.',
            "{$fileKey}.mimes" => 'Unsupported file type. Upload a PDF, PNG, JPG, WEBP, or SVG graphic post.',
            "{$fileKey}.max" => 'Graphic post file must not exceed 20 MB.',
        ]);

        /** @var UploadedFile $file */
        $file = $request->file($fileKey);
        $oldPath = $monthlyOffer->flyer_path;
        $meta = $this->persistFlyerUpload($file);

        $updates = $meta;
        if (($monthlyOffer->flyer_status ?: MonthlyOffer::FLYER_TO_DESIGN) === MonthlyOffer::FLYER_TO_DESIGN) {
            $updates['flyer_status'] = MonthlyOffer::FLYER_READY;
        }

        $monthlyOffer->update($updates);

        if (filled($oldPath) && $oldPath !== $meta['flyer_path']) {
            $monthlyOffer->deleteStoredFlyerFile($oldPath);
        }

        $monthlyOffer->refresh()->load(self::OFFER_RELATIONS);

        $payload = $monthlyOffer->toPlaybookPayload(Carbon::now('Asia/Qatar'));

        return response()->json([
            'ok' => true,
            'id' => $monthlyOffer->id,
            'flyer_name' => $payload['flyer_name'],
            'flyer_mime' => $payload['flyer_mime'],
            'flyer_is_image' => $payload['flyer_is_image'],
            'flyer_status' => $payload['flyer_status'],
            'preview_url' => $payload['flyer_preview_url'],
            'download_url' => $payload['flyer_download_url'],
            'offer' => $payload,
        ]);
    }

    /**
     * Authenticated inline preview / download for private offer flyer.
     */
    public function showFlyer(Request $request, MonthlyOffer $monthlyOffer)
    {
        abort_unless(
            $request->user()?->canViewMonthlyOffers(),
            403,
            'You do not have permission to view Monthly Offers.'
        );

        $disk = Storage::disk(MonthlyOffer::FLYER_STORAGE_DISK);
        if (! $monthlyOffer->hasFlyerFile() || ! $disk->exists((string) $monthlyOffer->flyer_path)) {
            abort(404, 'No graphic post found for this offer.');
        }

        $rawName = $monthlyOffer->flyer_name ?: basename((string) $monthlyOffer->flyer_path);
        $safeName = trim((string) preg_replace('/[\r\n"\\\\\/]+/', '_', $rawName)) ?: 'offer-graphic-post';
        $mime = $monthlyOffer->flyer_mime ?: 'application/octet-stream';

        if ($request->boolean('download')) {
            return $disk->download((string) $monthlyOffer->flyer_path, $safeName, [
                'Content-Type' => $mime,
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        return response()->file($disk->path((string) $monthlyOffer->flyer_path), [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="' . $safeName . '"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-cache',
        ]);
    }

    /**
     * Delete private offer flyer and remove file from disk.
     */
    public function deleteFlyer(Request $request, MonthlyOffer $monthlyOffer)
    {
        abort_unless(
            $request->user()?->canManageMonthlyOfferPlan(),
            403,
            'You do not have permission to remove graphic posts.'
        );

        $oldPath = $monthlyOffer->flyer_path;
        $monthlyOffer->update([
            'flyer_path' => null,
            'flyer_name' => null,
            'flyer_mime' => null,
            'flyer_uploaded_at' => null,
        ]);

        if (filled($oldPath)) {
            $monthlyOffer->deleteStoredFlyerFile($oldPath);
        }

        $monthlyOffer->refresh()->load(self::OFFER_RELATIONS);

        $payload = $monthlyOffer->toPlaybookPayload(Carbon::now('Asia/Qatar'));

        return response()->json([
            'ok' => true,
            'id' => $monthlyOffer->id,
            'offer' => $payload,
        ]);
    }

    /**
     * @return array{flyer_path: string, flyer_name: string, flyer_mime: string, flyer_uploaded_at: Carbon}
     */
    private function persistFlyerUpload(UploadedFile $file): array
    {
        $ext = strtolower(trim((string) ($file->getClientOriginalExtension() ?: $file->extension() ?: 'bin')));
        $ext = preg_replace('/[^a-z0-9]/', '', $ext) ?: 'bin';
        $relativePath = MonthlyOffer::FLYER_STORAGE_DIR . '/' . Str::uuid()->toString() . '.' . $ext;

        Storage::disk(MonthlyOffer::FLYER_STORAGE_DISK)->put(
            $relativePath,
            (string) file_get_contents($file->getRealPath())
        );

        $originalName = trim((string) $file->getClientOriginalName());
        if ($originalName === '') {
            $originalName = "offer-flyer.{$ext}";
        }
        $originalName = Str::limit($originalName, 255, '');

        $mime = match ($ext) {
            'pdf' => 'application/pdf',
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            default => (string) ($file->getMimeType() ?: 'application/octet-stream'),
        };

        return [
            'flyer_path' => $relativePath,
            'flyer_name' => $originalName,
            'flyer_mime' => $mime,
            'flyer_uploaded_at' => Carbon::now(),
        ];
    }

    public function destroy(Request $request, MonthlyOffer $monthlyOffer)
    {
        if (! $request->user()?->isAdmin()) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Only Admin users can delete monthly offers.',
                ], 403);
            }

            abort(403, 'Only Admin users can delete monthly offers.');
        }

        $deletedId = $monthlyOffer->id;
        $monthlyOffer->delete();

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'deleted_id' => $deletedId,
                'message' => 'Monthly offer deleted.',
            ]);
        }

        return redirect()->route('services.index', ['tab' => 'offers'])
            ->with('success', 'Monthly offer deleted.');
    }

    /**
     * @return array{0: array<string, mixed>, 1: list<int>, 2: array<int, array{sort_order: int}>, 3: array<int, array{sort_order: int}>}
     */
    private function validateOffer(Request $request, ?MonthlyOffer $existingOffer = null): array
    {
        $rawScope = strtolower(trim((string) $request->input('branch_scope', 'all')));
        if ($rawScope === 'wakrah') {
            $request->merge(['branch_scope' => 'al_wakrah']);
        } elseif (in_array($rawScope, ['home', 'home service', 'home-service'], true)) {
            $request->merge(['branch_scope' => 'home_service']);
        }

        // Backward-compatible promotion of legacy single-ID fields into multi-ID arrays
        $offerTypeInput = (string) $request->input('offer_type', '');
        if ($offerTypeInput === MonthlyOffer::TYPE_SERVICE_FREEBIE && ! $request->has('service_freebie_package_ids') && $request->filled('service_freebie_id')) {
            $request->merge(['service_freebie_package_ids' => [$request->input('service_freebie_id')]]);
        }
        if ($offerTypeInput === MonthlyOffer::TYPE_COMBO && ! $request->has('combo_ids') && $request->filled('combo_id')) {
            $request->merge(['combo_ids' => [$request->input('combo_id')]]);
        }

        $quotaParentRules = ['nullable', 'integer', 'exists:monthly_offers,id'];
        if ($existingOffer) {
            $quotaParentRules[] = Rule::notIn([$existingOffer->id]);
        }

        $comboIdsRule = $offerTypeInput === MonthlyOffer::TYPE_COMBO
            ? ['required', 'array', 'min:1']
            : ['nullable', 'array'];
        $freebieIdsRule = $offerTypeInput === MonthlyOffer::TYPE_SERVICE_FREEBIE
            ? ['required', 'array', 'min:1']
            : ['nullable', 'array'];

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'offer_type' => ['required', Rule::in(array_keys(MonthlyOffer::OFFER_TYPES))],
            'category' => ['required', 'string', Rule::in(array_keys(MonthlyOffer::CATEGORIES))],
            'combo_id' => ['nullable', 'integer', 'exists:combos,id'],
            'combo_ids' => $comboIdsRule,
            'combo_ids.*' => ['required', 'integer', 'exists:combos,id'],
            'service_freebie_id' => ['nullable', 'integer', 'exists:service_freebie_packages,id'],
            'service_freebie_package_ids' => $freebieIdsRule,
            'service_freebie_package_ids.*' => ['required', 'integer', 'exists:service_freebie_packages,id'],
            'service_ids' => ['nullable', 'array'],
            'service_ids.*' => ['required', 'integer', 'exists:services,id'],
            'promo_price_qar' => ['nullable', 'numeric', 'min:0', 'max:999999.99'],
            'price_label' => ['nullable', 'string', 'max:80'],
            'branch_scope' => ['required', Rule::in(array_keys(MonthlyOffer::BRANCH_SCOPES))],
            'valid_from' => ['required', 'date'],
            'valid_until' => ['required', 'date', 'after_or_equal:valid_from'],
            'terms_and_conditions' => ['required', 'string', 'max:5000'],
            'staff_notes' => ['nullable', 'string', 'max:2000'],
            'service_items_present' => ['nullable', 'boolean'],
            'service_items' => ['nullable', 'array'],
            'service_items.*.name' => ['nullable', 'string', 'max:160'],
            'service_items.*.detail' => ['nullable', 'string', 'max:160'],
            'service_items.*.is_free' => ['nullable', 'boolean'],
            'funnel_role' => ['nullable', 'string', 'max:80'],
            'channels' => ['nullable', 'array'],
            'channels.*' => ['required', 'string', Rule::in(MonthlyOffer::CHANNELS)],
            'channel_strategy' => ['nullable', 'string', Rule::in(array_keys(MonthlyOffer::CHANNEL_STRATEGIES))],
            'paid_ad_priority' => ['nullable', 'string', 'max:60'],
            'campaign_group' => ['nullable', 'string', 'max:80'],
            'organic_status' => ['nullable', 'string', Rule::in(array_keys(MonthlyOffer::ORGANIC_STATUSES))],
            'workflow_status' => ['nullable', 'string', Rule::in(array_keys(MonthlyOffer::WORKFLOW_STATUSES))],
            'workflow_steps' => ['nullable', 'string', 'max:5000'],
            'content_plan_notes' => ['nullable', 'string', 'max:5000'],
            'stories_notes' => ['nullable', 'string', 'max:5000'],
            'wave_1_label' => ['nullable', 'string', 'max:60'],
            'wave_1_hook' => ['nullable', 'string', 'max:255'],
            'wave_2_label' => ['nullable', 'string', 'max:60'],
            'wave_2_hook' => ['nullable', 'string', 'max:255'],
            'flyer_status' => ['nullable', 'string', Rule::in(array_keys(MonthlyOffer::FLYER_STATUSES))],
            'flyer_audit_note' => ['nullable', 'string', 'max:2000'],
            'video_status' => ['nullable', 'string', Rule::in(array_keys(MonthlyOffer::VIDEO_STATUSES))],
            'video_audit_note' => ['nullable', 'string', 'max:2000'],
            'ad_creative_status' => ['nullable', 'string', Rule::in(array_keys(MonthlyOffer::AD_CREATIVE_STATUSES))],
            'ad_creative_audit_note' => ['nullable', 'string', 'max:2000'],
            'videos_done' => ['nullable', 'integer', 'min:0'],
            'videos_target' => ['nullable', 'integer', 'min:0'],
            'ad_creatives_done' => ['nullable', 'integer', 'min:0'],
            'ad_creatives_target' => ['nullable', 'integer', 'min:0'],
            'quota_shared_with_offer_id' => $quotaParentRules,
            'dream_outcome' => ['required', 'string', 'max:5000'],
            'problem_solved' => ['required', 'string', 'max:5000'],
            'core_value_additions' => ['required', 'string', 'max:5000'],
            'value_stack_bonuses' => ['required', 'string', 'max:5000'],
            'conditional_guarantee' => ['required', 'string', 'max:5000'],
            'transparent_pricing' => ['required', 'string', 'max:5000'],
            'capacity_scarcity' => ['required', 'string', 'max:5000'],
            'whatsapp_script' => ['nullable', 'string', 'max:30000'],
            'video_shooting_script' => ['nullable', 'string', 'max:30000'],
            'graphic_post' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'remove_graphic_post' => ['nullable', 'boolean'],
            'flyer_file' => ['nullable', 'file', 'mimes:pdf,png,jpg,jpeg,webp,svg', 'max:20480'],
            'remove_flyer_file' => ['nullable', 'boolean'],
        ], [
            'service_freebie_package_ids.required' => 'Please select at least one Service + Freebies package.',
            'service_freebie_package_ids.min' => 'Please select at least one Service + Freebies package.',
            'combo_ids.required' => 'Please select at least one Combo package.',
            'combo_ids.min' => 'Please select at least one Combo package.',
        ]);

        $offerType = $validated['offer_type'];
        $blankErrors = [];

        $priceLabelClean = isset($validated['price_label']) && trim((string) $validated['price_label']) !== ''
            ? trim((string) $validated['price_label'])
            : null;
        if (
            $offerType === MonthlyOffer::TYPE_STANDALONE
            && ($validated['promo_price_qar'] === null || $validated['promo_price_qar'] === '')
            && $priceLabelClean === null
        ) {
            $blankErrors['promo_price_qar'] = ['Enter a numeric Promo Price (QAR) or a Price Label (e.g. 299–399 QAR, Free, Price TBD).'];
        }

        $terms = trim((string) $validated['terms_and_conditions']);
        if ($terms === '') {
            $blankErrors['terms_and_conditions'] = ['Terms & Conditions are required for every monthly offer.'];
        }

        $cleanedPillars = [];
        foreach (MonthlyOffer::PILLAR_DEFINITIONS as $pillar) {
            $key = $pillar['key'];
            $val = trim((string) ($validated[$key] ?? ''));
            if ($val === '') {
                $blankErrors[$key] = ["Pillar {$pillar['number']} ({$pillar['label']}) is required."];
            }
            $cleanedPillars[$key] = $val;
        }

        if (!empty($blankErrors)) {
            throw \Illuminate\Validation\ValidationException::withMessages($blankErrors);
        }

        $cleanOpt = static fn (string $key): ?string => isset($validated[$key]) && trim((string) $validated[$key]) !== ''
            ? trim((string) $validated[$key])
            : null;

        $serviceIds = $offerType === MonthlyOffer::TYPE_STANDALONE
            ? array_values(array_unique(array_map('intval', $validated['service_ids'] ?? [])))
            : [];

        $hasNumericPromo = isset($validated['promo_price_qar']) && $validated['promo_price_qar'] !== '' && $validated['promo_price_qar'] !== null;
        $resolvedPromoPrice = $hasNumericPromo ? round((float) $validated['promo_price_qar'], 2) : null;
        $resolvedPriceLabel = $priceLabelClean;

        $primaryComboId = null;
        $comboSyncMap = [];
        if ($offerType === MonthlyOffer::TYPE_COMBO) {
            $rawComboIds = array_values(array_unique(array_map('intval', $validated['combo_ids'] ?? [])));
            $orderedCombos = Combo::whereIn('id', $rawComboIds)
                ->orderBy('price')
                ->orderBy('name')
                ->orderBy('id')
                ->get(['id', 'price', 'name']);

            foreach ($orderedCombos->values() as $idx => $cb) {
                $comboSyncMap[(int) $cb->id] = ['sort_order' => $idx];
            }
            $primaryComboId = $orderedCombos->first() ? (int) $orderedCombos->first()->id : null;

            $tierSummary = MonthlyOffer::computeTieredPriceSummary($orderedCombos->pluck('price'));
            if ($resolvedPromoPrice === null && $tierSummary['min_price'] !== null) {
                $resolvedPromoPrice = $tierSummary['min_price'];
            }
            if ($resolvedPriceLabel === null && $orderedCombos->count() >= 2 && $tierSummary['price_label'] !== null) {
                $resolvedPriceLabel = $tierSummary['price_label'];
            }
        }

        $primaryFreebieId = null;
        $freebieSyncMap = [];
        if ($offerType === MonthlyOffer::TYPE_SERVICE_FREEBIE) {
            $rawFreebieIds = array_values(array_unique(array_map('intval', $validated['service_freebie_package_ids'] ?? [])));
            $orderedPackages = ServiceFreebiePackage::whereIn('id', $rawFreebieIds)
                ->orderBy('price')
                ->orderBy('name')
                ->orderBy('id')
                ->get(['id', 'price', 'name']);

            foreach ($orderedPackages->values() as $idx => $pkg) {
                $freebieSyncMap[(int) $pkg->id] = ['sort_order' => $idx];
            }
            $primaryFreebieId = $orderedPackages->first() ? (int) $orderedPackages->first()->id : null;

            $tierSummary = MonthlyOffer::computeTieredPriceSummary($orderedPackages->pluck('price'));
            if ($resolvedPromoPrice === null && $tierSummary['min_price'] !== null) {
                $resolvedPromoPrice = $tierSummary['min_price'];
            }
            if ($resolvedPriceLabel === null && $orderedPackages->count() >= 2 && $tierSummary['price_label'] !== null) {
                $resolvedPriceLabel = $tierSummary['price_label'];
            }
        }

        if (! empty($validated['channels'])) {
            $resolvedChannels = MonthlyOffer::normalizeChannels($validated['channels']);
            $resolvedStrategy = MonthlyOffer::deriveLegacyChannelStrategy($resolvedChannels);
        } elseif (! empty($validated['channel_strategy'])) {
            $resolvedStrategy = $validated['channel_strategy'];
            $resolvedChannels = MonthlyOffer::mapLegacyStrategyToChannels($resolvedStrategy);
        } elseif ($existingOffer) {
            $resolvedChannels = $existingOffer->resolvedChannels();
            $resolvedStrategy = $existingOffer->channel_strategy ?: MonthlyOffer::deriveLegacyChannelStrategy($resolvedChannels);
        } else {
            $resolvedChannels = [MonthlyOffer::CHANNEL_ORGANIC];
            $resolvedStrategy = MonthlyOffer::CHANNEL_ORGANIC_UPSELL;
        }

        if ($request->boolean('service_items_present') || array_key_exists('service_items', $validated)) {
            $cleanServiceItems = MonthlyOffer::normalizeServiceItems($validated['service_items'] ?? []);
            $resolvedServiceItems = ! empty($cleanServiceItems) ? $cleanServiceItems : null;
        } else {
            $resolvedServiceItems = $existingOffer?->service_items;
        }

        $attributes = array_merge([
            'title' => trim((string) $validated['title']),
            'offer_type' => $offerType,
            'category' => $validated['category'],
            'combo_id' => $primaryComboId,
            'service_freebie_id' => $primaryFreebieId,
            'promo_price_qar' => $resolvedPromoPrice,
            'price_label' => $resolvedPriceLabel,
            'branch_scope' => $validated['branch_scope'],
            'valid_from' => Carbon::parse($validated['valid_from'], 'Asia/Qatar')->toDateString(),
            'valid_until' => Carbon::parse($validated['valid_until'], 'Asia/Qatar')->toDateString(),
            'terms_and_conditions' => $terms,
            'staff_notes' => $cleanOpt('staff_notes'),
            'service_items' => $resolvedServiceItems,
            'funnel_role' => $cleanOpt('funnel_role'),
            'channels' => $resolvedChannels,
            'channel_strategy' => $resolvedStrategy,
            'paid_ad_priority' => $cleanOpt('paid_ad_priority'),
            'campaign_group' => $cleanOpt('campaign_group'),
            'organic_status' => $validated['organic_status'] ?? ($existingOffer?->organic_status ?: MonthlyOffer::ORGANIC_NEEDS_SETUP),
            'workflow_status' => $validated['workflow_status'] ?? ($existingOffer?->workflow_status ?: MonthlyOffer::WORKFLOW_TO_SETUP),
            'workflow_steps' => $cleanOpt('workflow_steps'),
            'content_plan_notes' => $cleanOpt('content_plan_notes'),
            'stories_notes' => $cleanOpt('stories_notes'),
            'wave_1_label' => $cleanOpt('wave_1_label'),
            'wave_1_hook' => $cleanOpt('wave_1_hook'),
            'wave_2_label' => $cleanOpt('wave_2_label'),
            'wave_2_hook' => $cleanOpt('wave_2_hook'),
            'flyer_status' => $validated['flyer_status'] ?? ($existingOffer?->flyer_status ?: MonthlyOffer::FLYER_TO_DESIGN),
            'flyer_audit_note' => array_key_exists('flyer_audit_note', $validated) ? $cleanOpt('flyer_audit_note') : $existingOffer?->flyer_audit_note,
            'video_status' => $validated['video_status'] ?? ($existingOffer?->video_status ?: MonthlyOffer::VIDEO_TO_SHOOT),
            'video_audit_note' => array_key_exists('video_audit_note', $validated) ? $cleanOpt('video_audit_note') : $existingOffer?->video_audit_note,
            'ad_creative_status' => $validated['ad_creative_status'] ?? ($existingOffer?->ad_creative_status ?: MonthlyOffer::AD_CREATIVE_TO_BUILD),
            'ad_creative_audit_note' => array_key_exists('ad_creative_audit_note', $validated) ? $cleanOpt('ad_creative_audit_note') : $existingOffer?->ad_creative_audit_note,
            'videos_done' => isset($validated['videos_done']) ? (int) $validated['videos_done'] : ($existingOffer?->videos_done ?? 0),
            'videos_target' => isset($validated['videos_target']) ? (int) $validated['videos_target'] : ($existingOffer?->videos_target ?? 0),
            'ad_creatives_done' => isset($validated['ad_creatives_done']) ? (int) $validated['ad_creatives_done'] : ($existingOffer?->ad_creatives_done ?? 0),
            'ad_creatives_target' => isset($validated['ad_creatives_target']) ? (int) $validated['ad_creatives_target'] : ($existingOffer?->ad_creatives_target ?? 0),
            'quota_shared_with_offer_id' => ! empty($validated['quota_shared_with_offer_id']) ? (int) $validated['quota_shared_with_offer_id'] : null,
            'whatsapp_script' => $cleanOpt('whatsapp_script'),
            'video_shooting_script' => $cleanOpt('video_shooting_script'),
        ], $cleanedPillars);

        return [$attributes, $serviceIds, $freebieSyncMap, $comboSyncMap];
    }
}
