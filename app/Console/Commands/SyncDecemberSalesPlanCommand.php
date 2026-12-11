<?php

namespace App\Console\Commands;

use App\Models\MonthlyOffer;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class SyncDecemberSalesPlanCommand extends Command
{
    protected $signature = 'offers:sync-december-plan
                            {--year= : Target December year (defaults to current Qatar year)}';

    protected $description = 'Idempotently load and enrich all 20 December QND & New Year sales plan offers without overwriting existing CRM prices.';

    public function handle(): int
    {
        $year = (int) ($this->option('year') ?: Carbon::now('Asia/Qatar')->year);
        if ($year < 2024 || $year > 2100) {
            $this->error("Invalid year: {$year}");

            return self::FAILURE;
        }

        $validFrom = sprintf('%04d-12-01', $year);
        $validUntil = sprintf('%04d-12-31', $year);

        /** @var list<array<string, mixed>> $definitions */
        $definitions = require database_path('data/december_sales_plan_offers.php');

        $existingOffers = MonthlyOffer::all();
        $lookupBySlug = [];
        foreach ($existingOffers as $existing) {
            $slug = Str::slug((string) $existing->title);
            if ($slug !== '' && ! isset($lookupBySlug[$slug])) {
                $lookupBySlug[$slug] = $existing;
            }
        }

        $createdCount = 0;
        $updatedCount = 0;
        /** @var array<string, MonthlyOffer> $syncedByKey */
        $syncedByKey = [];

        foreach ($definitions as $def) {
            $candidateSlugs = array_values(array_filter(array_unique(array_map(
                static fn (string $t) => Str::slug($t),
                array_merge([$def['title']], (array) ($def['aliases'] ?? []))
            ))));

            /** @var MonthlyOffer|null $offer */
            $offer = null;
            foreach ($candidateSlugs as $slug) {
                if (isset($lookupBySlug[$slug])) {
                    $offer = $lookupBySlug[$slug];
                    break;
                }
            }

            $isExisting = $offer !== null;
            $hasExistingNumericPrice = $isExisting && $offer->promo_price_qar !== null;
            $hasExistingPositivePrice = $hasExistingNumericPrice && (float) $offer->promo_price_qar > 0;
            $hasExistingLinkedPrice = $isExisting
                && in_array($offer->offer_type, [MonthlyOffer::TYPE_COMBO, MonthlyOffer::TYPE_SERVICE_FREEBIE], true)
                && ($offer->combo_id !== null || $offer->service_freebie_id !== null);

            $isPriceTbd = (bool) ($def['price_tbd'] ?? false);
            $existingLabel = $isExisting ? trim((string) ($offer->price_label ?? '')) : '';

            // NEVER overwrite an existing non-null numeric price saved in production,
            // and NEVER write a conflicting hardcoded price_label over a live CRM price.
            if ($hasExistingPositivePrice) {
                $resolvedPromoPrice = (float) $offer->promo_price_qar;
                $matchesDefaultNumeric = $def['promo_price_qar'] !== null
                    && abs($resolvedPromoPrice - (float) $def['promo_price_qar']) < 0.01;

                if ($existingLabel !== '' && strcasecmp($existingLabel, 'Price TBD') !== 0) {
                    $resolvedPriceLabel = $existingLabel;
                } elseif ($matchesDefaultNumeric && ! $isPriceTbd && ! empty($def['price_label'])) {
                    $resolvedPriceLabel = (string) $def['price_label'];
                } else {
                    // Keep null so MonthlyOffer::displayPriceLabel() formats the live promo_price_qar directly.
                    $resolvedPriceLabel = null;
                }
            } elseif ($hasExistingLinkedPrice) {
                $resolvedPromoPrice = $offer->promo_price_qar;
                $resolvedPriceLabel = ($existingLabel !== '' && strcasecmp($existingLabel, 'Price TBD') !== 0)
                    ? $existingLabel
                    : null;
            } elseif ($hasExistingNumericPrice && (float) $offer->promo_price_qar == 0.0) {
                $resolvedPromoPrice = 0.0;
                $resolvedPriceLabel = ($existingLabel !== '' && strcasecmp($existingLabel, 'Price TBD') !== 0)
                    ? $existingLabel
                    : ($def['price_label'] ?? 'Free');
            } else {
                $resolvedPromoPrice = $def['promo_price_qar'] !== null ? (float) $def['promo_price_qar'] : null;
                $resolvedPriceLabel = $def['price_label'] ?? null;
            }

            $resolvedChannels = ($isExisting && is_array($offer->channels) && count($offer->channels) > 0)
                ? $offer->resolvedChannels()
                : MonthlyOffer::normalizeChannels($def['channels'] ?? null, $def['channel_strategy']);
            $isDefShared = ! empty($def['quota_shared_with_key']);
            $vTargetDef = (int) ($def['videos_target'] ?? 0);
            $aTargetDef = (int) ($def['ad_creatives_target'] ?? 0);
            $includesPaidDef = in_array(MonthlyOffer::CHANNEL_PAID_ADS, $resolvedChannels, true);
            $defaultVideoStatus = (! $isDefShared && $vTargetDef === 0) ? MonthlyOffer::VIDEO_NA : MonthlyOffer::VIDEO_TO_SHOOT;
            $defaultAdStatus = (! $isDefShared && ! $includesPaidDef && $aTargetDef === 0) ? MonthlyOffer::AD_CREATIVE_NA : MonthlyOffer::AD_CREATIVE_TO_BUILD;

            $payload = [
                'title' => $isExisting ? $offer->title : $def['title'],
                'offer_type' => $isExisting ? $offer->offer_type : MonthlyOffer::TYPE_STANDALONE,
                'category' => $def['category'],
                'promo_price_qar' => $resolvedPromoPrice,
                'price_label' => $resolvedPriceLabel,
                'branch_scope' => $def['branch_scope'],
                'valid_from' => $isExisting && $offer->valid_from ? $offer->valid_from->toDateString() : $validFrom,
                'valid_until' => $isExisting && $offer->valid_until ? $offer->valid_until->toDateString() : $validUntil,
                'terms_and_conditions' => ($isExisting && filled($offer->terms_and_conditions)) ? $offer->terms_and_conditions : $def['terms_and_conditions'],
                'funnel_role' => $def['funnel_role'],
                'channels' => $resolvedChannels,
                'channel_strategy' => $def['channel_strategy'],
                'paid_ad_priority' => $def['paid_ad_priority'],
                'campaign_group' => $def['campaign_group'],
                'organic_status' => ($isExisting && filled($offer->organic_status) && $offer->organic_status !== MonthlyOffer::ORGANIC_NEEDS_SETUP)
                    ? $offer->organic_status
                    : $def['organic_status'],
                'workflow_status' => ($isExisting && filled($offer->workflow_status) && $offer->workflow_status !== MonthlyOffer::WORKFLOW_TO_SETUP)
                    ? $offer->workflow_status
                    : $def['workflow_status'],
                'workflow_steps' => $def['workflow_steps'],
                'content_plan_notes' => $def['content_plan_notes'],
                'stories_notes' => $def['stories_notes'],
                'wave_1_label' => $def['wave_1_label'],
                'wave_1_hook' => $def['wave_1_hook'],
                'wave_2_label' => $def['wave_2_label'],
                'wave_2_hook' => $def['wave_2_hook'],
                'flyer_status' => ($isExisting && $offer->hasFlyerFile()) ? $offer->flyer_status : $def['flyer_status'],
                'flyer_audit_note' => ($isExisting && $offer->flyer_status === MonthlyOffer::FLYER_READY && $offer->hasFlyerFile())
                    ? $offer->flyer_audit_note
                    : $def['flyer_audit_note'],
                'videos_done' => $isExisting ? (int) ($offer->videos_done ?? 0) : 0,
                'videos_target' => $vTargetDef,
                'video_status' => ($isExisting && filled($offer->video_status)) ? $offer->video_status : $defaultVideoStatus,
                'ad_creatives_done' => $isExisting ? (int) ($offer->ad_creatives_done ?? 0) : 0,
                'ad_creatives_target' => $aTargetDef,
                'ad_creative_status' => ($isExisting && filled($offer->ad_creative_status)) ? $offer->ad_creative_status : $defaultAdStatus,
                'is_active' => $isExisting ? (bool) $offer->is_active : true,
            ];

            foreach (MonthlyOffer::PILLAR_DEFINITIONS as $pillar) {
                $pKey = $pillar['key'];
                $payload[$pKey] = ($isExisting && filled($offer->{$pKey}))
                    ? $offer->{$pKey}
                    : $def[$pKey];
            }

            if ($isExisting) {
                $offer->update($payload);
                $updatedCount++;
            } else {
                $offer = MonthlyOffer::create($payload);
                $createdCount++;
            }

            $lookupBySlug[Str::slug((string) $offer->title)] = $offer;
            $syncedByKey[$def['key']] = $offer;
        }

        // Second pass: wire shared quota parent links (e.g. Bridal Umbrella Tiers 2–5 -> Tier 1)
        foreach ($definitions as $def) {
            $child = $syncedByKey[$def['key']] ?? null;
            if (! $child) {
                continue;
            }
            $parentKey = $def['quota_shared_with_key'] ?? null;
            $parentId = ($parentKey && isset($syncedByKey[$parentKey]))
                ? (int) $syncedByKey[$parentKey]->id
                : null;

            if ($child->quota_shared_with_offer_id !== $parentId) {
                $child->update(['quota_shared_with_offer_id' => $parentId]);
            }
        }

        $this->info("December {$year} Sales Plan synced cleanly: {$createdCount} created, {$updatedCount} enriched (" . count($syncedByKey) . ' total plan offers).');

        return self::SUCCESS;
    }
}
