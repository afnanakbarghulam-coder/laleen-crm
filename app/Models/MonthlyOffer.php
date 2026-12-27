<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MonthlyOffer extends Model
{
    use HasFactory;

    public const TYPE_COMBO = 'combo';
    public const TYPE_SERVICE_FREEBIE = 'service_freebie';
    public const TYPE_STANDALONE = 'standalone';

    public const CATEGORY_HAIR = 'hair';
    public const CATEGORY_MAKEUP = 'makeup';
    public const CATEGORY_SKIN = 'skin';
    public const CATEGORY_LASHES_NAILS = 'lashes_nails';
    public const CATEGORY_SPA_BODY = 'spa_body';
    public const CATEGORY_COMBO = 'combo';
    public const CATEGORY_GIVEAWAY = 'giveaway';

    public const CATEGORIES = [
        self::CATEGORY_HAIR => 'Hair',
        self::CATEGORY_MAKEUP => 'Makeup',
        self::CATEGORY_SKIN => 'Skin',
        self::CATEGORY_LASHES_NAILS => 'Lashes & Nails',
        self::CATEGORY_SPA_BODY => 'Spa & Body',
        self::CATEGORY_COMBO => 'Combo & Home',
        self::CATEGORY_GIVEAWAY => 'Giveaway',
    ];

    public const OFFER_TYPES = [
        self::TYPE_COMBO => 'Linked Combo',
        self::TYPE_SERVICE_FREEBIE => 'Linked Service + Freebies',
        self::TYPE_STANDALONE => 'Selected Service(s) / Standalone Offer',
    ];

    public const TYPE_BADGES = [
        self::TYPE_COMBO => 'Combo',
        self::TYPE_SERVICE_FREEBIE => 'Service + Freebie',
        self::TYPE_STANDALONE => 'Monthly Promo',
    ];

    public const BRANCH_SCOPES = [
        'all' => 'All Branches',
        'old_airport' => 'Old Airport',
        'al_wakrah' => 'Al Wakrah',
        'home_service' => 'Home Service',
    ];

    public const CHANNEL_PAID_ADS = 'Paid ads';
    public const CHANNEL_ORGANIC = 'Organic';
    public const CHANNEL_STORIES = 'Stories';
    public const CHANNEL_SOCIAL_POST_REEL = 'Social Media Post/Reel';

    /**
     * Canonical multi-select channel choices in display order.
     *
     * @var list<string>
     */
    public const CHANNELS = [
        self::CHANNEL_PAID_ADS,
        self::CHANNEL_ORGANIC,
        self::CHANNEL_STORIES,
        self::CHANNEL_SOCIAL_POST_REEL,
    ];

    public const CHANNEL_PAID_AD_HERO = 'paid_ad_hero';
    public const CHANNEL_ORGANIC_UPSELL = 'organic_upsell';
    public const CHANNEL_STORIES_ONLY = 'stories_only';
    public const CHANNEL_OPTIONAL_BOOST = 'optional_boost';

    public const CHANNEL_STRATEGIES = [
        self::CHANNEL_PAID_AD_HERO => 'Paid Ad Hero',
        self::CHANNEL_ORGANIC_UPSELL => 'Organic + Upsell',
        self::CHANNEL_STORIES_ONLY => 'Stories Only',
        self::CHANNEL_OPTIONAL_BOOST => 'Optional Boost',
    ];

    public const ORGANIC_RUNNING = 'running';
    public const ORGANIC_NEEDS_SETUP = 'needs_setup';
    public const ORGANIC_PAUSED = 'paused';

    public const ORGANIC_STATUSES = [
        self::ORGANIC_RUNNING => 'Running',
        self::ORGANIC_NEEDS_SETUP => 'Needs Setup',
        self::ORGANIC_PAUSED => 'Paused',
    ];

    public const WORKFLOW_TO_SETUP = 'to_setup';
    public const WORKFLOW_LIVE = 'live';
    public const WORKFLOW_NA = 'na';

    public const WORKFLOW_STATUSES = [
        self::WORKFLOW_TO_SETUP => 'To Setup',
        self::WORKFLOW_LIVE => 'Live',
        self::WORKFLOW_NA => 'N/A',
    ];

    public const FLYER_READY = 'ready';
    public const FLYER_FIX_NEEDED = 'fix_needed';
    public const FLYER_TO_DESIGN = 'to_design';
    public const FLYER_NA = 'na';

    public const FLYER_STATUSES = [
        self::FLYER_READY => 'Ready',
        self::FLYER_FIX_NEEDED => 'Fix Needed',
        self::FLYER_TO_DESIGN => 'To Design',
        self::FLYER_NA => 'N/A',
    ];

    public const VIDEO_READY = 'ready';
    public const VIDEO_FIX_NEEDED = 'fix_needed';
    public const VIDEO_TO_SHOOT = 'to_shoot';
    public const VIDEO_NA = 'na';

    public const VIDEO_STATUSES = [
        self::VIDEO_READY => 'Ready',
        self::VIDEO_FIX_NEEDED => 'Fix Needed',
        self::VIDEO_TO_SHOOT => 'To Shoot',
        self::VIDEO_NA => 'N/A',
    ];

    public const AD_CREATIVE_READY = 'ready';
    public const AD_CREATIVE_FIX_NEEDED = 'fix_needed';
    public const AD_CREATIVE_TO_BUILD = 'to_build';
    public const AD_CREATIVE_NA = 'na';

    public const AD_CREATIVE_STATUSES = [
        self::AD_CREATIVE_READY => 'Ready',
        self::AD_CREATIVE_FIX_NEEDED => 'Fix Needed',
        self::AD_CREATIVE_TO_BUILD => 'To Build',
        self::AD_CREATIVE_NA => 'N/A',
    ];

    public const FLYER_STORAGE_DISK = 'local';
    public const FLYER_STORAGE_DIR = 'offer-flyers';

    /**
     * Canonical 7-Pillar Master Offer Architecture definitions in exact strategic order.
     *
     * @var list<array{number: int, key: string, label: string, short_label: string, hint: string, placeholder: string}>
     */
    public const PILLAR_DEFINITIONS = [
        [
            'number' => 1,
            'key' => 'dream_outcome',
            'label' => 'Dream Outcome (Real Results)',
            'short_label' => 'Dream Outcome',
            'hint' => 'Captures attention and sells the end state, not just the service.',
            'placeholder' => 'e.g. Glass-smooth, frizz-free hair that holds mirror shine for up to 12 weeks in Doha humidity.',
        ],
        [
            'number' => 2,
            'key' => 'problem_solved',
            'label' => 'Problem Solved (Before & After)',
            'short_label' => 'Problem Solved',
            'hint' => "Calls out the client's exact pain so she feels understood.",
            'placeholder' => 'e.g. Ends daily flat-iron heat damage, puffy roots, and dry brittle ends after coloring or desalinated water.',
        ],
        [
            'number' => 3,
            'key' => 'core_value_additions',
            'label' => 'Core Value Additions',
            'short_label' => 'Core Value Additions',
            'hint' => 'Elevates the experience from a basic service to bespoke care.',
            'placeholder' => 'e.g. Scalp & strand diagnostic consult, custom protein blend, steam infusion, and precision trim.',
        ],
        [
            'number' => 4,
            'key' => 'value_stack_bonuses',
            'label' => 'Value-Stack Bonuses',
            'short_label' => 'Value-Stack Bonuses',
            'hint' => 'Creates an irresistible value-to-price ratio (complimentary add-ons/bonuses).',
            'placeholder' => 'e.g. FREE clarifying scalp detox (120 QAR value) + FREE signature blowout finish + travel aftercare serum.',
        ],
        [
            'number' => 5,
            'key' => 'conditional_guarantee',
            'label' => 'Conditional Guarantee',
            'short_label' => 'Conditional Guarantee',
            'hint' => 'Removes buyer fear while protecting the salon (clear conditions).',
            'placeholder' => 'e.g. 7-Day Silk Satisfaction Promise — complimentary touch-up if frizz returns when using sulfate-free care.',
        ],
        [
            'number' => 6,
            'key' => 'transparent_pricing',
            'label' => 'Transparent Pricing',
            'short_label' => 'Transparent Pricing',
            'hint' => 'Low-friction entry point with zero chair surprises (e.g. hair length tiers).',
            'placeholder' => 'e.g. Short/Shoulder: 299 QAR · Mid-Back: 399 QAR · Extra Long/Thick: 499 QAR (confirmed before starting).',
        ],
        [
            'number' => 7,
            'key' => 'capacity_scarcity',
            'label' => 'Capacity Scarcity',
            'short_label' => 'Capacity Scarcity',
            'hint' => 'Drives immediate booking action (e.g. Strictly limited to 25 slots per week).',
            'placeholder' => 'e.g. Strictly limited to 25 slots per week across both branches due to 2-hour senior specialist chair time.',
        ],
    ];

    protected $table = 'monthly_offers';

    protected $fillable = [
        'title',
        'offer_type',
        'category',
        'combo_id',
        'service_freebie_id',
        'promo_price_qar',
        'price_label',
        'branch_scope',
        'valid_from',
        'valid_until',
        'terms_and_conditions',
        'staff_notes',
        'service_items',
        'funnel_role',
        'channel_strategy',
        'channels',
        'paid_ad_priority',
        'campaign_group',
        'organic_status',
        'workflow_status',
        'workflow_steps',
        'content_plan_notes',
        'stories_notes',
        'wave_1_label',
        'wave_1_hook',
        'wave_2_label',
        'wave_2_hook',
        'dream_outcome',
        'problem_solved',
        'core_value_additions',
        'value_stack_bonuses',
        'conditional_guarantee',
        'transparent_pricing',
        'capacity_scarcity',
        'whatsapp_script',
        'video_shooting_script',
        'graphic_post_path',
        'flyer_status',
        'flyer_audit_note',
        'flyer_path',
        'flyer_name',
        'flyer_mime',
        'flyer_uploaded_at',
        'videos_done',
        'videos_target',
        'video_status',
        'video_audit_note',
        'ad_creatives_done',
        'ad_creatives_target',
        'ad_creative_status',
        'ad_creative_audit_note',
        'quota_shared_with_offer_id',
        'is_active',
        'created_by',
    ];

    protected static function booted(): void
    {
        static::deleting(function (self $offer): void {
            $offer->deleteStoredGraphicFile();
            $offer->deleteStoredFlyerFile();
            static::where('quota_shared_with_offer_id', $offer->id)
                ->update(['quota_shared_with_offer_id' => null]);
            $offer->services()->detach();
            $offer->serviceFreebiePackages()->detach();
            $offer->combos()->detach();
        });
    }

    protected $casts = [
        'combo_id' => 'integer',
        'service_freebie_id' => 'integer',
        'promo_price_qar' => 'float',
        'channels' => 'array',
        'service_items' => 'array',
        'valid_from' => 'date',
        'valid_until' => 'date',
        'flyer_uploaded_at' => 'datetime',
        'videos_done' => 'integer',
        'videos_target' => 'integer',
        'ad_creatives_done' => 'integer',
        'ad_creatives_target' => 'integer',
        'quota_shared_with_offer_id' => 'integer',
        'is_active' => 'boolean',
    ];

    public function combo(): BelongsTo
    {
        return $this->belongsTo(Combo::class, 'combo_id');
    }

    public function combos(): BelongsToMany
    {
        return $this->belongsToMany(
            Combo::class,
            'monthly_offer_combo',
            'monthly_offer_id',
            'combo_id'
        )
            ->withPivot('sort_order')
            ->withTimestamps()
            ->orderBy('combos.price')
            ->orderBy('monthly_offer_combo.sort_order')
            ->orderBy('combos.name');
    }

    public function freebiePackage(): BelongsTo
    {
        return $this->belongsTo(ServiceFreebiePackage::class, 'service_freebie_id');
    }

    public function serviceFreebiePackages(): BelongsToMany
    {
        return $this->belongsToMany(
            ServiceFreebiePackage::class,
            'monthly_offer_service_freebie_package',
            'monthly_offer_id',
            'service_freebie_package_id'
        )
            ->withPivot('sort_order')
            ->withTimestamps()
            ->orderBy('service_freebie_packages.price')
            ->orderBy('monthly_offer_service_freebie_package.sort_order')
            ->orderBy('service_freebie_packages.name');
    }

    /**
     * All linked Service + Freebies packages sorted by price ascending (falls back to legacy `service_freebie_id`).
     *
     * @return \Illuminate\Support\Collection<int, ServiceFreebiePackage>
     */
    public function resolvedFreebiePackages(): \Illuminate\Support\Collection
    {
        $packages = $this->serviceFreebiePackages;
        if ($packages->isEmpty() && $this->freebiePackage) {
            $packages = collect([$this->freebiePackage]);
        }

        return $packages->sort(static function (ServiceFreebiePackage $a, ServiceFreebiePackage $b): int {
            return [(float) ($a->price ?? 0), (int) ($a->pivot?->sort_order ?? 0), strtolower((string) $a->name), (int) $a->id]
                <=> [(float) ($b->price ?? 0), (int) ($b->pivot?->sort_order ?? 0), strtolower((string) $b->name), (int) $b->id];
        })->values();
    }

    /**
     * All linked Combos sorted by price ascending (falls back to legacy `combo_id`).
     *
     * @return \Illuminate\Support\Collection<int, Combo>
     */
    public function resolvedCombos(): \Illuminate\Support\Collection
    {
        $combos = $this->combos;
        if ($combos->isEmpty() && $this->combo) {
            $combos = collect([$this->combo]);
        }

        return $combos->sort(static function (Combo $a, Combo $b): int {
            return [(float) ($a->price ?? 0), (int) ($a->pivot?->sort_order ?? 0), strtolower((string) $a->name), (int) $a->id]
                <=> [(float) ($b->price ?? 0), (int) ($b->pivot?->sort_order ?? 0), strtolower((string) $b->name), (int) $b->id];
        })->values();
    }

    public static function formatQarNumber(float $amount): string
    {
        $rounded = round($amount, 2);
        $decimals = abs($rounded - round($rounded)) < 0.005 ? 0 : 2;

        return number_format($rounded, $decimals);
    }

    /**
     * Compute minimum price and clean display label for 1 or more linked packages/combos:
     * - 1 distinct price: "299 QAR"
     * - 2 distinct prices: "149 / 199 QAR"
     * - 3+ distinct prices: "299–450 QAR"
     *
     * @param  iterable<int, float|int|string>  $prices
     * @return array{min_price: ?float, price_label: ?string, distinct_prices: list<float>}
     */
    public static function computeTieredPriceSummary(iterable $prices): array
    {
        $clean = [];
        foreach ($prices as $p) {
            if ($p === null || $p === '') {
                continue;
            }
            $val = round((float) $p, 2);
            $clean[(string) $val] = $val;
        }

        if (empty($clean)) {
            return ['min_price' => null, 'price_label' => null, 'distinct_prices' => []];
        }

        $distinct = array_values($clean);
        sort($distinct, SORT_NUMERIC);

        $min = $distinct[0];
        $max = $distinct[count($distinct) - 1];

        if (count($distinct) === 1) {
            $label = self::formatQarNumber($min) . ' QAR';
        } elseif (count($distinct) === 2) {
            $label = self::formatQarNumber($distinct[0]) . ' / ' . self::formatQarNumber($distinct[1]) . ' QAR';
        } else {
            $label = self::formatQarNumber($min) . '–' . self::formatQarNumber($max) . ' QAR';
        }

        return [
            'min_price' => $min,
            'price_label' => $label,
            'distinct_prices' => $distinct,
        ];
    }

    public function services(): BelongsToMany
    {
        return $this->belongsToMany(Service::class, 'monthly_offer_service', 'monthly_offer_id', 'service_id')
            ->withTimestamps()
            ->orderBy('services.name');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function quotaParent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'quota_shared_with_offer_id');
    }

    public function sharedQuotaChildren(): HasMany
    {
        return $this->hasMany(self::class, 'quota_shared_with_offer_id');
    }

    /**
     * Map legacy single-select `channel_strategy` values onto the canonical multi-select channel list.
     *
     * @return list<string>
     */
    public static function mapLegacyStrategyToChannels(?string $strategy): array
    {
        return match (strtolower(trim((string) $strategy))) {
            self::CHANNEL_PAID_AD_HERO, 'paid ad hero' => [self::CHANNEL_PAID_ADS],
            self::CHANNEL_STORIES_ONLY, 'stories only' => [self::CHANNEL_STORIES],
            self::CHANNEL_OPTIONAL_BOOST, 'optional boost' => [self::CHANNEL_ORGANIC, self::CHANNEL_PAID_ADS],
            default => [self::CHANNEL_ORGANIC],
        };
    }

    /**
     * Normalize, deduplicate, and canonically order a multi-select channels payload.
     *
     * @return list<string>
     */
    public static function normalizeChannels(mixed $raw, ?string $fallbackStrategy = null): array
    {
        $lookup = [];
        foreach (self::CHANNELS as $canonical) {
            $lookup[strtolower($canonical)] = $canonical;
        }

        $items = [];
        if (is_array($raw)) {
            foreach ($raw as $val) {
                $clean = strtolower(trim((string) $val));
                if ($clean === '') {
                    continue;
                }
                if (isset($lookup[$clean])) {
                    $items[$lookup[$clean]] = true;
                }
            }
        }

        if (empty($items)) {
            foreach (self::mapLegacyStrategyToChannels($fallbackStrategy) as $mapped) {
                $items[$mapped] = true;
            }
        }

        $ordered = [];
        foreach (self::CHANNELS as $canonical) {
            if (isset($items[$canonical])) {
                $ordered[] = $canonical;
            }
        }

        return $ordered;
    }

    /**
     * Keep legacy `channel_strategy` column synced cleanly when multi-select `channels` is updated.
     *
     * @param  list<string>  $channels
     */
    public static function deriveLegacyChannelStrategy(array $channels): string
    {
        $hasPaid = in_array(self::CHANNEL_PAID_ADS, $channels, true);
        $hasOrganic = in_array(self::CHANNEL_ORGANIC, $channels, true);
        $hasStories = in_array(self::CHANNEL_STORIES, $channels, true);

        if ($hasPaid && $hasOrganic) {
            return self::CHANNEL_OPTIONAL_BOOST;
        }
        if ($hasPaid) {
            return self::CHANNEL_PAID_AD_HERO;
        }
        if ($hasStories && count($channels) === 1) {
            return self::CHANNEL_STORIES_ONLY;
        }

        return self::CHANNEL_ORGANIC_UPSELL;
    }

    /**
     * Sanitize structured custom service / add-on items stored on the offer.
     *
     * @return list<array{name: string, detail: ?string, is_free: bool}>
     */
    public static function normalizeServiceItems(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $clean = [];
        foreach ($raw as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $name = trim((string) ($entry['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $detail = trim((string) ($entry['detail'] ?? ($entry['meta'] ?? '')));
            $clean[] = [
                'name' => Str::limit($name, 160, ''),
                'detail' => $detail !== '' ? Str::limit($detail, 160, '') : null,
                'is_free' => filter_var($entry['is_free'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ];
        }

        return $clean;
    }

    /**
     * Resolved multi-select channel list for this offer (safely falling back from legacy `channel_strategy`).
     *
     * @return list<string>
     */
    public function resolvedChannels(): array
    {
        return self::normalizeChannels($this->channels, $this->channel_strategy);
    }

    public function includesPaidAds(): bool
    {
        return in_array(self::CHANNEL_PAID_ADS, $this->resolvedChannels(), true);
    }

    public function channelStrategyLabel(): string
    {
        return implode(', ', $this->resolvedChannels());
    }

    public function organicStatusLabel(): string
    {
        return self::ORGANIC_STATUSES[$this->organic_status] ?? 'Needs Setup';
    }

    public function workflowStatusLabel(): string
    {
        return self::WORKFLOW_STATUSES[$this->workflow_status] ?? 'To Setup';
    }

    public function flyerStatusLabel(): string
    {
        return self::FLYER_STATUSES[$this->flyer_status] ?? 'To Design';
    }

    public function videoStatusLabel(): string
    {
        return self::VIDEO_STATUSES[$this->video_status] ?? 'To Shoot';
    }

    public function adCreativeStatusLabel(): string
    {
        return self::AD_CREATIVE_STATUSES[$this->ad_creative_status] ?? 'To Build';
    }

    public function isSharedQuota(): bool
    {
        return filled($this->quota_shared_with_offer_id);
    }

    public function isPaidAdHero(): bool
    {
        return $this->includesPaidAds();
    }

    /**
     * Compact channel badge text for Card top meta line when Paid ads is enabled.
     */
    public function shortHeroBadge(): ?string
    {
        return $this->includesPaidAds() ? self::CHANNEL_PAID_ADS : null;
    }

    /**
     * Compact group label for shared-quota pill on the Plan Board (e.g. "Bridal & Glam").
     */
    public function shortSharedGroupLabel(): string
    {
        $group = trim((string) ($this->campaign_group ?? ''));
        if ($group !== '') {
            $clean = trim((string) preg_replace('/\s+umbrella$/i', '', $group));
            $base = $clean !== '' ? $clean : $group;

            return Str::limit($base, 18, '');
        }

        $parentTitle = trim((string) ($this->quotaParent?->title ?? ''));

        return $parentTitle !== '' ? Str::limit($parentTitle, 16) : 'Parent';
    }

    /**
     * Display-ready price string: respects explicit `price_label` (e.g. "299–399 QAR", "Free", "Price TBD"),
     * auto-formats multi-linked package/combo price ranges, and preserves exact numeric QAR formatting.
     */
    public function displayPriceLabel(): string
    {
        $custom = trim((string) ($this->price_label ?? ''));
        if ($custom !== '') {
            return $custom;
        }

        if ($this->offer_type === self::TYPE_SERVICE_FREEBIE) {
            $packages = $this->resolvedFreebiePackages();
            if ($packages->count() >= 2) {
                $summary = self::computeTieredPriceSummary($packages->pluck('price'));
                if (! empty($summary['price_label'])) {
                    return $summary['price_label'];
                }
            }
        } elseif ($this->offer_type === self::TYPE_COMBO) {
            $combos = $this->resolvedCombos();
            if ($combos->count() >= 2) {
                $summary = self::computeTieredPriceSummary($combos->pluck('price'));
                if (! empty($summary['price_label'])) {
                    return $summary['price_label'];
                }
            }
        }

        return self::formatQarNumber($this->effectivePrice()) . ' QAR';
    }

    /**
     * Split display price into main token + optional QAR unit for clean card typography.
     *
     * @return array{main: string, unit: ?string}
     */
    public function displayPriceParts(): array
    {
        $label = $this->displayPriceLabel();
        if (preg_match('/^(.+?)\s+QAR$/i', $label, $m)) {
            return ['main' => trim($m[1]), 'unit' => 'QAR'];
        }

        return ['main' => $label, 'unit' => null];
    }

    /**
     * Split `workflow_steps` into crisp numbered lines for the Sales Playbook drawer.
     *
     * @return list<string>
     */
    public function workflowStepsLines(): array
    {
        $raw = preg_split('/\r\n|\r|\n/', (string) ($this->workflow_steps ?? '')) ?: [];
        $lines = [];
        foreach ($raw as $line) {
            $clean = trim(preg_replace('/^\s*(?:\d+[\.\)\-:]|[•\-\*])\s*/u', '', trim($line)));
            if ($clean !== '') {
                $lines[] = $clean;
            }
        }

        return $lines;
    }

    public function hasFlyerFile(): bool
    {
        return filled($this->flyer_path);
    }

    public function isFlyerImage(): bool
    {
        $mime = strtolower(trim((string) ($this->flyer_mime ?? '')));
        if (str_starts_with($mime, 'image/')) {
            return true;
        }
        $ext = strtolower((string) pathinfo((string) ($this->flyer_name ?: $this->flyer_path), PATHINFO_EXTENSION));

        return in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'svg'], true);
    }

    public function deleteStoredFlyerFile(?string $path = null): void
    {
        $target = $path ?? $this->flyer_path;
        if (is_string($target) && trim($target) !== '') {
            Storage::disk(self::FLYER_STORAGE_DISK)->delete($target);
        }
    }

    /**
     * Compute Plan Board KPI summary metrics across the visible offer set:
     * - `paid_ads_count`: offers whose multi-select `channels` array includes `Paid ads`
     * - `graphic_posts_*` (and legacy `flyers_*` aliases): graphic post readiness & audit fixes
     * - `videos_done` & `ad_creatives_done`: uncapped integer sums across all visible offers
     * - `workflows_live` / `workflows_applicable`
     *
     * @param  iterable<int, self>  $offers
     * @return array<string, int>
     */
    public static function computePlanMetrics(iterable $offers): array
    {
        $total = 0;
        $paidAdsCount = 0;
        $graphicPostsReady = 0;
        $graphicPostsFixNeeded = 0;
        $graphicPostsApplicable = 0;
        $videosReady = 0;
        $videosFixNeeded = 0;
        $videosApplicable = 0;
        $videosDone = 0;
        $adsReady = 0;
        $adsFixNeeded = 0;
        $adsApplicable = 0;
        $adsDone = 0;
        $workflowsLive = 0;
        $workflowsApplicable = 0;

        foreach ($offers as $offer) {
            $total++;

            if ($offer->includesPaidAds()) {
                $paidAdsCount++;
            }

            $gStatus = (string) ($offer->flyer_status ?: self::FLYER_TO_DESIGN);
            if ($gStatus !== self::FLYER_NA) {
                $graphicPostsApplicable++;
                if ($gStatus === self::FLYER_READY) {
                    $graphicPostsReady++;
                } elseif ($gStatus === self::FLYER_FIX_NEEDED) {
                    $graphicPostsFixNeeded++;
                }
            }

            $vStatus = (string) ($offer->video_status ?: self::VIDEO_TO_SHOOT);
            if ($vStatus !== self::VIDEO_NA) {
                $videosApplicable++;
                if ($vStatus === self::VIDEO_READY) {
                    $videosReady++;
                } elseif ($vStatus === self::VIDEO_FIX_NEEDED) {
                    $videosFixNeeded++;
                }
                $videosDone += max(0, (int) ($offer->videos_done ?? 0));
            }

            $aStatus = (string) ($offer->ad_creative_status ?: self::AD_CREATIVE_TO_BUILD);
            if ($aStatus !== self::AD_CREATIVE_NA) {
                $adsApplicable++;
                if ($aStatus === self::AD_CREATIVE_READY) {
                    $adsReady++;
                } elseif ($aStatus === self::AD_CREATIVE_FIX_NEEDED) {
                    $adsFixNeeded++;
                }
                $adsDone += max(0, (int) ($offer->ad_creatives_done ?? 0));
            }

            $wStatus = (string) ($offer->workflow_status ?: self::WORKFLOW_TO_SETUP);
            if ($wStatus !== self::WORKFLOW_NA) {
                $workflowsApplicable++;
                if ($wStatus === self::WORKFLOW_LIVE) {
                    $workflowsLive++;
                }
            }
        }

        $assetFixesNeeded = $graphicPostsFixNeeded + $videosFixNeeded + $adsFixNeeded;

        return [
            'offers_in_plan' => $total,
            'paid_ads_count' => $paidAdsCount,
            'paid_ad_heroes_count' => $paidAdsCount,
            'paid_ad_hero_rows' => $paidAdsCount,
            'graphic_posts_ready' => $graphicPostsReady,
            'graphic_posts_fix_needed' => $graphicPostsFixNeeded,
            'graphic_posts_applicable' => $graphicPostsApplicable,
            'flyers_ready' => $graphicPostsReady,
            'flyers_fix_needed' => $graphicPostsFixNeeded,
            'flyers_applicable' => $graphicPostsApplicable,
            'videos_ready' => $videosReady,
            'videos_fix_needed' => $videosFixNeeded,
            'videos_applicable' => $videosApplicable,
            'videos_done' => $videosDone,
            'ad_creatives_ready' => $adsReady,
            'ad_creatives_fix_needed' => $adsFixNeeded,
            'ad_creatives_applicable' => $adsApplicable,
            'ad_creatives_done' => $adsDone,
            'asset_fixes_needed' => $assetFixesNeeded,
            'workflows_live' => $workflowsLive,
            'workflows_applicable' => $workflowsApplicable,
        ];
    }

    public function typeBadgeLabel(): string
    {
        if ($this->offer_type === self::TYPE_STANDALONE && $this->services->isNotEmpty()) {
            return $this->services->count() === 1 ? 'Selected Service' : 'Selected Services';
        }

        return self::TYPE_BADGES[$this->offer_type] ?? 'Monthly Promo';
    }

    public function categoryLabel(): ?string
    {
        return self::CATEGORIES[$this->category] ?? null;
    }

    public function branchScopeLabel(): string
    {
        return self::BRANCH_SCOPES[$this->branch_scope] ?? 'All Branches';
    }

    /**
     * Live promo price: pulls live minimum price from linked Combo(s) or Service+Freebie package(s),
     * falling back to `promo_price_qar`.
     */
    public function effectivePrice(): float
    {
        if ($this->offer_type === self::TYPE_COMBO) {
            $combos = $this->resolvedCombos();
            if ($combos->isNotEmpty()) {
                return round((float) $combos->min('price'), 2);
            }
        }

        if ($this->offer_type === self::TYPE_SERVICE_FREEBIE) {
            $packages = $this->resolvedFreebiePackages();
            if ($packages->isNotEmpty()) {
                return round((float) $packages->min('price'), 2);
            }
        }

        return round((float) ($this->promo_price_qar ?? 0), 2);
    }

    /**
     * Structured list of linked Service + Freebies packages or Combos ordered by price ascending.
     *
     * @return list<array{id: int, kind: string, name: string, price: float, price_label: string, anchor_service: ?string, free_choices_count: int, quantity_included: ?int, eligible_services: list<string>}>
     */
    public function linkedTiersList(): array
    {
        if ($this->offer_type === self::TYPE_SERVICE_FREEBIE) {
            return $this->resolvedFreebiePackages()->map(function (ServiceFreebiePackage $pkg): array {
                $price = round((float) $pkg->price, 2);

                return [
                    'id' => (int) $pkg->id,
                    'kind' => self::TYPE_SERVICE_FREEBIE,
                    'name' => (string) $pkg->name,
                    'price' => $price,
                    'price_label' => self::formatQarNumber($price) . ' QAR',
                    'anchor_service' => $pkg->anchorService?->name ? (string) $pkg->anchorService->name : null,
                    'free_choices_count' => (int) $pkg->effective_choices_count,
                    'quantity_included' => null,
                    'eligible_services' => $pkg->eligibleServices->pluck('name')->map(fn ($n) => (string) $n)->values()->all(),
                ];
            })->values()->all();
        }

        if ($this->offer_type === self::TYPE_COMBO) {
            return $this->resolvedCombos()->map(function (Combo $combo): array {
                $price = round((float) $combo->price, 2);

                return [
                    'id' => (int) $combo->id,
                    'kind' => self::TYPE_COMBO,
                    'name' => (string) $combo->name,
                    'price' => $price,
                    'price_label' => self::formatQarNumber($price) . ' QAR',
                    'anchor_service' => null,
                    'free_choices_count' => 0,
                    'quantity_included' => $combo->quantity_included ? (int) $combo->quantity_included : null,
                    'eligible_services' => $combo->services->pluck('name')->map(fn ($n) => (string) $n)->values()->all(),
                ];
            })->values()->all();
        }

        return [];
    }

    /**
     * Crisp single-line summary for Cards View when an offer links 2+ Service+Freebies tiers or Combos.
     */
    public function linkedTiersSummaryLine(): ?string
    {
        $tiers = $this->linkedTiersList();
        $count = count($tiers);
        if ($count < 2) {
            return null;
        }

        $priceTokens = [];
        foreach ($tiers as $tier) {
            $token = self::formatQarNumber((float) $tier['price']);
            if (! in_array($token, $priceTokens, true)) {
                $priceTokens[] = $token;
            }
        }
        $shownPrices = array_slice($priceTokens, 0, 4);
        $pricePart = implode(' / ', $shownPrices)
            . (count($priceTokens) > 4 ? '+' : '')
            . ' QAR';

        if ($this->offer_type === self::TYPE_SERVICE_FREEBIE) {
            $choiceCounts = array_values(array_unique(array_filter(
                array_map(fn ($t) => (int) ($t['free_choices_count'] ?? 0), $tiers),
                fn ($c) => $c > 0
            )));
            sort($choiceCounts, SORT_NUMERIC);

            $freebies = [];
            foreach ($tiers as $tier) {
                foreach ($tier['eligible_services'] as $svcName) {
                    if ($svcName !== '' && ! in_array($svcName, $freebies, true)) {
                        $freebies[] = $svcName;
                    }
                }
            }

            $parts = ["{$count} tiers ({$pricePart})"];
            if (! empty($choiceCounts)) {
                $choiceLabel = count($choiceCounts) === 1
                    ? "+{$choiceCounts[0]} free"
                    : '+' . $choiceCounts[0] . '–' . $choiceCounts[count($choiceCounts) - 1] . ' free';
                $parts[] = $choiceLabel;
            }
            if (! empty($freebies)) {
                $shownFreebies = array_slice($freebies, 0, 2);
                $extra = max(0, count($freebies) - 2);
                $parts[] = implode(', ', $shownFreebies) . ($extra > 0 ? " +{$extra}" : '');
            }

            return implode(' · ', $parts);
        }

        $comboNames = array_values(array_unique(array_filter(array_map(fn ($t) => trim((string) $t['name']), $tiers))));
        $shownNames = array_slice($comboNames, 0, 2);
        $extra = max(0, count($comboNames) - 2);
        $parts = ["{$count} combos ({$pricePart})"];
        if (! empty($shownNames)) {
            $parts[] = implode(', ', $shownNames) . ($extra > 0 ? " +{$extra}" : '');
        }

        return implode(' · ', $parts);
    }

    /**
     * Structured list of included services (live-synced from Combo(s), Service + Freebies, or attached Catalog Services).
     *
     * @return list<array{name: string, is_free: bool, meta: ?string}>
     */
    public function includedServicesList(): array
    {
        $items = [];

        if ($this->offer_type === self::TYPE_COMBO) {
            $combos = $this->resolvedCombos();
            if ($combos->count() === 1) {
                $combo = $combos->first();
                $poolSize = $combo->services->count();
                foreach ($combo->services as $svc) {
                    $items[] = [
                        'name' => $svc->name,
                        'is_free' => false,
                        'meta' => $svc->duration ? ($svc->duration . ' min') : null,
                    ];
                }
                if ($combo->quantity_included && $combo->quantity_included < $poolSize) {
                    array_unshift($items, [
                        'name' => "Choose any {$combo->quantity_included} of {$poolSize} services:",
                        'is_free' => false,
                        'meta' => 'Combo Pool',
                    ]);
                }

                return $items;
            }

            if ($combos->count() >= 2) {
                $seen = [];
                foreach ($combos as $combo) {
                    foreach ($combo->services as $svc) {
                        $key = strtolower(trim((string) $svc->name));
                        if ($key === '' || isset($seen[$key])) {
                            continue;
                        }
                        $seen[$key] = true;
                        $items[] = [
                            'name' => $svc->name,
                            'is_free' => false,
                            'meta' => $svc->duration ? ($svc->duration . ' min') : null,
                        ];
                    }
                }

                return $items;
            }
        }

        if ($this->offer_type === self::TYPE_SERVICE_FREEBIE) {
            $packages = $this->resolvedFreebiePackages();
            if ($packages->count() === 1) {
                $pkg = $packages->first();
                if ($pkg->anchorService) {
                    $items[] = [
                        'name' => $pkg->anchorService->name,
                        'is_free' => false,
                        'meta' => 'Paid Anchor Service',
                    ];
                }
                $choices = $pkg->effective_choices_count;
                foreach ($pkg->eligibleServices as $svc) {
                    $items[] = [
                        'name' => $svc->name,
                        'is_free' => true,
                        'meta' => $choices > 0 ? "Choose {$choices} Free" : 'FREE',
                    ];
                }

                return $items;
            }

            if ($packages->count() >= 2) {
                $seenAnchors = [];
                $seenFreebies = [];
                $maxChoices = 0;

                foreach ($packages as $pkg) {
                    $maxChoices = max($maxChoices, (int) $pkg->effective_choices_count);
                    if ($pkg->anchorService) {
                        $anchorName = trim((string) $pkg->anchorService->name);
                        $anchorKey = strtolower($anchorName);
                        if ($anchorName !== '' && ! isset($seenAnchors[$anchorKey])) {
                            $seenAnchors[$anchorKey] = true;
                            $items[] = [
                                'name' => $anchorName,
                                'is_free' => false,
                                'meta' => self::formatQarNumber((float) $pkg->price) . ' QAR · Paid Anchor',
                            ];
                        }
                    }
                }

                foreach ($packages as $pkg) {
                    foreach ($pkg->eligibleServices as $svc) {
                        $freeName = trim((string) $svc->name);
                        $freeKey = strtolower($freeName);
                        if ($freeName !== '' && ! isset($seenFreebies[$freeKey])) {
                            $seenFreebies[$freeKey] = true;
                            $items[] = [
                                'name' => $freeName,
                                'is_free' => true,
                                'meta' => $maxChoices > 0 ? "Choose {$maxChoices} Free" : 'FREE',
                            ];
                        }
                    }
                }

                return $items;
            }
        }

        if ($this->services->isNotEmpty()) {
            foreach ($this->services as $svc) {
                $metaParts = array_filter([
                    $svc->relationLoaded('category') ? $svc->category?->name : null,
                    $svc->duration ? ($svc->duration . ' min') : null,
                ]);
                $items[] = [
                    'name' => $svc->name,
                    'is_free' => false,
                    'meta' => !empty($metaParts) ? implode(' · ', $metaParts) : null,
                ];
            }
        }

        return $items;
    }

    /**
     * Clean itemized services & free add-ons list for the side drawer's `Offer Details` tab:
     * merges live-linked catalog/combo/freebie services + structured `service_items`,
     * and gracefully extracts readable items from `core_value_additions` / `value_stack_bonuses`
     * when a standalone offer has not yet linked structured items.
     *
     * @return list<array{name: string, is_free: bool, meta: ?string, source: string}>
     */
    public function offerDetailsServices(): array
    {
        $items = [];
        foreach ($this->includedServicesList() as $inc) {
            $items[] = [
                'name' => $inc['name'],
                'is_free' => (bool) $inc['is_free'],
                'meta' => $inc['meta'],
                'source' => 'catalog',
            ];
        }

        foreach (self::normalizeServiceItems($this->service_items) as $custom) {
            $items[] = [
                'name' => $custom['name'],
                'is_free' => (bool) $custom['is_free'],
                'meta' => $custom['detail'],
                'source' => 'custom',
            ];
        }

        if (! empty($items)) {
            return $items;
        }

        // Graceful fallback for standalone offers without attached catalog/custom rows yet
        $parseClauses = static function (?string $text): array {
            $raw = trim((string) $text);
            if ($raw === '') {
                return [];
            }
            $lines = preg_split('/\r\n|\r|\n|•|\s+[·+]\s+/u', $raw) ?: [];
            $out = [];
            foreach ($lines as $line) {
                $clean = trim(ltrim(trim($line), "•-* "));
                $clean = rtrim($clean, '.');
                if ($clean !== '') {
                    $out[] = $clean;
                }
            }

            return $out;
        };

        foreach ($parseClauses($this->core_value_additions) as $clause) {
            $items[] = [
                'name' => $clause,
                'is_free' => false,
                'meta' => 'Included',
                'source' => 'summary',
            ];
        }

        foreach ($parseClauses($this->value_stack_bonuses) as $bonus) {
            $items[] = [
                'name' => $bonus,
                'is_free' => true,
                'meta' => 'Free Add-On',
                'source' => 'bonus',
            ];
        }

        return $items;
    }

    /**
     * Live catalog value comparison for Pricing Breakdown when linked catalog services carry prices.
     * Never reads the deprecated `original_value_qar` column.
     *
     * @return array{regular_value_qar: ?float, savings_qar: ?float, savings_pct: ?int}
     */
    public function catalogComparisonPricing(): array
    {
        $regularSum = 0.0;
        if ($this->offer_type === self::TYPE_COMBO) {
            $primaryCombo = $this->resolvedCombos()->first();
            if ($primaryCombo) {
                $regularSum = (float) $primaryCombo->services->sum('price');
            }
        } elseif ($this->offer_type === self::TYPE_SERVICE_FREEBIE) {
            $primaryPkg = $this->resolvedFreebiePackages()->first();
            if ($primaryPkg) {
                $anchorPrice = (float) ($primaryPkg->anchorService?->price ?? 0);
                $freeChoiceCount = max(1, (int) ($primaryPkg->effective_choices_count ?? 1));
                $topFreebieSum = (float) $primaryPkg->eligibleServices
                    ->sortByDesc('price')
                    ->take($freeChoiceCount)
                    ->sum('price');
                $regularSum = $anchorPrice + $topFreebieSum;
            }
        } elseif ($this->services->isNotEmpty()) {
            $regularSum = (float) $this->services->sum('price');
        }

        $effective = $this->effectivePrice();
        if ($regularSum > 0 && $effective > 0 && $regularSum > $effective + 0.01) {
            $savings = round($regularSum - $effective, 2);
            $pct = (int) round(($savings / $regularSum) * 100);

            return [
                'regular_value_qar' => round($regularSum, 2),
                'savings_qar' => $savings,
                'savings_pct' => max(1, $pct),
            ];
        }

        return [
            'regular_value_qar' => null,
            'savings_qar' => null,
            'savings_pct' => null,
        ];
    }

    /**
     * Split Terms & Conditions into crisp bullet lines.
     *
     * @return list<string>
     */
    public function termsLines(): array
    {
        $raw = preg_split('/\r\n|\r|\n/', (string) $this->terms_and_conditions) ?: [];
        $lines = [];
        foreach ($raw as $line) {
            $clean = trim(ltrim(trim($line), "•-* "));
            if ($clean !== '') {
                $lines[] = $clean;
            }
        }

        return $lines;
    }

    /**
     * Evaluate active/upcoming/expired/archived status in Asia/Qatar.
     *
     * @return array{key: string, label: string, tone: string}
     */
    public function liveStatus(?Carbon $todayQatar = null): array
    {
        $today = ($todayQatar ?: Carbon::now('Asia/Qatar'))->copy()->startOfDay();
        $from = $this->valid_from ? $this->valid_from->copy()->startOfDay() : $today;
        $until = $this->valid_until ? $this->valid_until->copy()->startOfDay() : $today;

        if (!$this->is_active) {
            return ['key' => 'archived', 'label' => 'Archived', 'tone' => 'muted'];
        }

        if ($today->lt($from)) {
            return ['key' => 'upcoming', 'label' => 'Upcoming · Starts ' . $from->format('d M'), 'tone' => 'amber'];
        }

        if ($today->gt($until)) {
            return ['key' => 'expired', 'label' => 'Expired · Ended ' . $until->format('d M'), 'tone' => 'muted'];
        }

        return ['key' => 'active', 'label' => 'Active · Ends ' . $until->format('d M'), 'tone' => 'emerald'];
    }

    /**
     * Evaluate offer readiness across 4 required operational checks:
     *   1. Graphic Post (uploaded / status ready — NOT missing, To Design, or Fix Needed)
     *   2. Workflows (Live / N/A — NOT To Setup or empty)
     *   3. T&Cs (Sales Playbook Terms & Conditions filled in)
     *   4. 7 Pillars (all 7 Sales Playbook pillars complete, 7/7)
     *
     * Rules for active/upcoming offers:
     *   - 'red':   2+ required items missing OR Graphic Post flagged 'fix_needed'
     *   - 'amber': exactly 1 required item missing
     *   - 'ok':    all 4 complete (or offer is expired/archived)
     *
     * @return array{
     *   applicable: bool,
     *   level: string,
     *   needs_update: bool,
     *   missing_items: list<string>,
     *   missing_count: int,
     *   graphic_fix_needed: bool,
     *   summary_text: ?string,
     *   checks: array{graphic_post: bool, workflows: bool, terms: bool, seven_pillars: bool}
     * }
     */
    public function readinessSummary(?Carbon $todayQatar = null): array
    {
        $statusKey = $this->liveStatus($todayQatar)['key'];
        $applicable = in_array($statusKey, ['active', 'upcoming'], true);

        $gpStatus = strtolower(trim((string) ($this->flyer_status ?: self::FLYER_TO_DESIGN)));
        $graphicFixNeeded = ($gpStatus === self::FLYER_FIX_NEEDED);
        $graphicOk = match ($gpStatus) {
            self::FLYER_FIX_NEEDED => false,
            self::FLYER_NA, self::FLYER_READY => true,
            default => $this->hasGraphicPost() || $this->hasFlyerFile(),
        };

        $wfStatus = strtolower(trim((string) ($this->workflow_status ?: self::WORKFLOW_TO_SETUP)));
        $workflowOk = in_array($wfStatus, [self::WORKFLOW_LIVE, self::WORKFLOW_NA], true);

        $termsOk = filled(trim((string) ($this->terms_and_conditions ?? '')));
        $pillarsOk = $this->filledPillarsCount() >= count(self::PILLAR_DEFINITIONS);

        $missing = [];
        if (! $graphicOk) {
            $missing[] = 'Graphic Post';
        }
        if (! $workflowOk) {
            $missing[] = 'Workflows';
        }
        if (! $termsOk) {
            $missing[] = 'T&Cs';
        }
        if (! $pillarsOk) {
            $missing[] = '7 Pillars';
        }

        if (! $applicable) {
            return [
                'applicable' => false,
                'level' => 'ok',
                'needs_update' => false,
                'missing_items' => [],
                'missing_count' => 0,
                'graphic_fix_needed' => false,
                'summary_text' => null,
                'checks' => [
                    'graphic_post' => $graphicOk,
                    'workflows' => $workflowOk,
                    'terms' => $termsOk,
                    'seven_pillars' => $pillarsOk,
                ],
            ];
        }

        $missingCount = count($missing);
        if ($missingCount >= 2 || $graphicFixNeeded) {
            $level = 'red';
        } elseif ($missingCount === 1) {
            $level = 'amber';
        } else {
            $level = 'ok';
        }

        return [
            'applicable' => true,
            'level' => $level,
            'needs_update' => $level !== 'ok',
            'missing_items' => $missing,
            'missing_count' => $missingCount,
            'graphic_fix_needed' => $graphicFixNeeded,
            'summary_text' => $missingCount > 0 ? ('Needs update: ' . implode(', ', $missing)) : null,
            'checks' => [
                'graphic_post' => $graphicOk,
                'workflows' => $workflowOk,
                'terms' => $termsOk,
                'seven_pillars' => $pillarsOk,
            ],
        ];
    }

    public function filledPillarsCount(): int
    {
        $count = 0;
        foreach (self::PILLAR_DEFINITIONS as $def) {
            if (filled($this->{$def['key']})) {
                $count++;
            }
        }

        return $count;
    }

    public function hasWhatsappScript(): bool
    {
        return filled($this->whatsapp_script);
    }

    public function hasVideoScript(): bool
    {
        return filled($this->video_shooting_script);
    }

    public function hasGraphicPost(): bool
    {
        return filled($this->graphic_post_path);
    }

    public function getGraphicPostUrlAttribute(): ?string
    {
        if (! $this->hasGraphicPost()) {
            return null;
        }

        $url = Storage::disk('public')->url($this->graphic_post_path);
        $path = parse_url($url, PHP_URL_PATH);
        if (is_string($path) && str_starts_with($path, '/storage/')) {
            return $path;
        }

        return $url;
    }

    public function graphicDownloadFilename(): string
    {
        $slug = Str::slug((string) ($this->title ?? '')) ?: 'monthly-offer-' . $this->id;
        $ext = strtolower((string) pathinfo((string) ($this->graphic_post_path ?? ''), PATHINFO_EXTENSION));
        if (! in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            $ext = 'png';
        }

        return Str::endsWith($slug, '-offer')
            ? "{$slug}-graphic.{$ext}"
            : "{$slug}-offer-graphic.{$ext}";
    }

    public function deleteStoredGraphicFile(?string $path = null): void
    {
        $target = $path ?? $this->graphic_post_path;
        if (is_string($target) && trim($target) !== '') {
            Storage::disk('public')->delete($target);
        }
    }

    /**
     * @return list<array{number: int, key: string, label: string, short_label: string, hint: string, value: ?string}>
     */
    public function pillarsList(): array
    {
        $list = [];
        foreach (self::PILLAR_DEFINITIONS as $def) {
            $val = trim((string) ($this->{$def['key']} ?? ''));
            $list[] = [
                'number' => $def['number'],
                'key' => $def['key'],
                'label' => $def['label'],
                'short_label' => $def['short_label'],
                'hint' => $def['hint'],
                'value' => $val !== '' ? $val : null,
            ];
        }

        return $list;
    }

    public function autoGeneratedWhatsappPitch(): string
    {
        $priceDisplay = $this->displayPriceLabel();
        $lines = [
            "✨ *{$this->title}* — Laleen Beauty Salon",
            "💰 Price: *{$priceDisplay}*",
            "📍 Branch: {$this->branchScopeLabel()}",
            '📅 Valid Until: ' . ($this->valid_until ? $this->valid_until->format('d M Y') : ''),
        ];

        if (filled($this->dream_outcome)) {
            $lines[] = '';
            $lines[] = '🌟 ' . trim((string) $this->dream_outcome);
        }

        $linkedTiers = $this->linkedTiersList();
        if (count($linkedTiers) >= 2) {
            $lines[] = '';
            $lines[] = $this->offer_type === self::TYPE_COMBO ? '🏷️ *Package Options:*' : '🏷️ *Available Options & Pricing:*';
            foreach ($linkedTiers as $tier) {
                $tierTitle = $tier['name'];
                $anchor = trim((string) ($tier['anchor_service'] ?? ''));
                if ($anchor !== '' && strcasecmp($anchor, $tierTitle) !== 0) {
                    $tierTitle .= " ({$anchor})";
                }
                $freeNote = '';
                if (($tier['kind'] ?? '') === self::TYPE_SERVICE_FREEBIE && (int) ($tier['free_choices_count'] ?? 0) > 0) {
                    $freeNote = ' (+' . (int) $tier['free_choices_count'] . ' Free)';
                }
                $lines[] = "• {$tierTitle} — *{$tier['price_label']}*{$freeNote}";
            }

            if ($this->offer_type === self::TYPE_SERVICE_FREEBIE) {
                $freebieNames = [];
                foreach ($linkedTiers as $tier) {
                    foreach ($tier['eligible_services'] as $svcName) {
                        if ($svcName !== '' && ! in_array($svcName, $freebieNames, true)) {
                            $freebieNames[] = $svcName;
                        }
                    }
                }
                if (! empty($freebieNames)) {
                    $lines[] = '';
                    $lines[] = '🎁 *Complimentary Free Service Choices:*';
                    foreach ($freebieNames as $fname) {
                        $lines[] = '• ' . $fname . ' (FREE)';
                    }
                }
            } else {
                $included = $this->includedServicesList();
                if (! empty($included)) {
                    $lines[] = '';
                    $lines[] = '💆‍♀️ *Includes:*';
                    foreach ($included as $inc) {
                        $lines[] = '• ' . $inc['name'];
                    }
                }
            }
        } else {
            $included = $this->includedServicesList();
            if (!empty($included)) {
                $lines[] = '';
                $lines[] = '💆‍♀️ *Includes:*';
                foreach ($included as $inc) {
                    $suffix = $inc['is_free'] ? ' (FREE)' : '';
                    $lines[] = '• ' . $inc['name'] . $suffix;
                }
            }
        }

        if (filled($this->conditional_guarantee)) {
            $lines[] = '';
            $lines[] = '🛡️ *Guarantee:* ' . trim((string) $this->conditional_guarantee);
        }

        if (filled($this->capacity_scarcity)) {
            $lines[] = '⏳ *Availability:* ' . trim((string) $this->capacity_scarcity);
        }

        $terms = $this->termsLines();
        if (!empty($terms)) {
            $lines[] = '';
            $lines[] = '📋 *Terms & Conditions:*';
            foreach ($terms as $t) {
                $lines[] = '• ' . $t;
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Primary copy text for the quick "Copy WhatsApp Script" button:
     * returns the saved custom WhatsApp script directly if present,
     * otherwise falls back to the auto-formatted client summary.
     */
    public function whatsappCopyText(): string
    {
        if ($this->hasWhatsappScript()) {
            return trim((string) $this->whatsapp_script);
        }

        return $this->autoGeneratedWhatsappPitch();
    }

    /**
     * Complete JSON view-model for the Offer Playbook Slide-Over Drawer & Edit Modal.
     *
     * @return array<string, mixed>
     */
    public function toPlaybookPayload(?Carbon $todayQatar = null): array
    {
        $status = $this->liveStatus($todayQatar);
        $statusWord = match ($status['key']) {
            'active' => 'Active',
            'upcoming' => 'Upcoming',
            'expired' => 'Expired',
            default => 'Archived',
        };
        $dateShortCue = match ($status['key']) {
            'active' => $this->valid_until ? ('Ends ' . $this->valid_until->format('d M')) : null,
            'upcoming' => $this->valid_from ? ('Starts ' . $this->valid_from->format('d M')) : null,
            'expired' => $this->valid_until ? ('Ended ' . $this->valid_until->format('d M')) : null,
            default => $this->valid_until ? ('Ends ' . $this->valid_until->format('d M')) : null,
        };

        return [
            'id' => $this->id,
            'title' => $this->title,
            'offer_type' => $this->offer_type,
            'category' => $this->category,
            'category_label' => $this->categoryLabel(),
            'type_label' => $this->typeBadgeLabel(),
            'combo_id' => $this->combo_id,
            'combo_ids' => $this->offer_type === self::TYPE_COMBO
                ? $this->resolvedCombos()->pluck('id')->map(fn ($id) => (int) $id)->values()->all()
                : [],
            'service_freebie_id' => $this->service_freebie_id,
            'service_freebie_package_ids' => $this->offer_type === self::TYPE_SERVICE_FREEBIE
                ? $this->resolvedFreebiePackages()->pluck('id')->map(fn ($id) => (int) $id)->values()->all()
                : [],
            'linked_tiers' => $this->linkedTiersList(),
            'linked_tiers_summary' => $this->linkedTiersSummaryLine(),
            'service_ids' => $this->services->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
            'promo_price_qar' => $this->promo_price_qar,
            'price_label' => $this->price_label,
            'display_price_label' => $this->displayPriceLabel(),
            'display_price_parts' => $this->displayPriceParts(),
            'effective_price_qar' => $this->effectivePrice(),
            'branch_scope' => $this->branch_scope,
            'branch_label' => $this->branchScopeLabel(),
            'funnel_role' => $this->funnel_role,
            'channels' => $this->resolvedChannels(),
            'includes_paid_ads' => $this->includesPaidAds(),
            'channel_strategy' => $this->channel_strategy ?: self::CHANNEL_ORGANIC_UPSELL,
            'channel_strategy_label' => $this->channelStrategyLabel(),
            'is_paid_ad_hero' => $this->includesPaidAds(),
            'paid_ad_priority' => $this->paid_ad_priority,
            'short_hero_badge' => $this->shortHeroBadge(),
            'campaign_group' => $this->campaign_group,
            'workflow_status' => $this->workflow_status ?: self::WORKFLOW_TO_SETUP,
            'workflow_status_label' => $this->workflowStatusLabel(),
            'workflow_steps' => $this->workflow_steps,
            'workflow_steps_lines' => $this->workflowStepsLines(),
            'content_plan_notes' => $this->content_plan_notes,
            'stories_notes' => $this->stories_notes,
            'wave_1_label' => $this->wave_1_label,
            'wave_1_hook' => $this->wave_1_hook,
            'wave_2_label' => $this->wave_2_label,
            'wave_2_hook' => $this->wave_2_hook,
            'flyer_status' => $this->flyer_status ?: self::FLYER_TO_DESIGN,
            'flyer_status_label' => $this->flyerStatusLabel(),
            'flyer_audit_note' => $this->flyer_audit_note,
            'graphic_post_status' => $this->flyer_status ?: self::FLYER_TO_DESIGN,
            'graphic_post_status_label' => $this->flyerStatusLabel(),
            'graphic_post_audit_note' => $this->flyer_audit_note,
            'has_flyer' => $this->hasFlyerFile(),
            'flyer_name' => $this->flyer_name,
            'flyer_mime' => $this->flyer_mime,
            'flyer_is_image' => $this->hasFlyerFile() ? $this->isFlyerImage() : false,
            'flyer_preview_url' => $this->hasFlyerFile() ? route('offers.flyer.show', $this) : null,
            'flyer_download_url' => $this->hasFlyerFile() ? route('offers.flyer.show', ['monthlyOffer' => $this->id, 'download' => 1]) : null,
            'flyer_upload_url' => route('offers.flyer.upload', $this),
            'flyer_delete_url' => route('offers.flyer.destroy', $this),
            'videos_done' => (int) ($this->videos_done ?? 0),
            'video_status' => $this->video_status ?: self::VIDEO_TO_SHOOT,
            'video_status_label' => $this->videoStatusLabel(),
            'video_audit_note' => $this->video_audit_note,
            'ad_creatives_done' => (int) ($this->ad_creatives_done ?? 0),
            'ad_creative_status' => $this->ad_creative_status ?: self::AD_CREATIVE_TO_BUILD,
            'ad_creative_status_label' => $this->adCreativeStatusLabel(),
            'ad_creative_audit_note' => $this->ad_creative_audit_note,
            'plan_update_url' => route('offers.plan.update', $this),
            'valid_from' => $this->valid_from?->toDateString(),
            'valid_until' => $this->valid_until?->toDateString(),
            'valid_range_label' => ($this->valid_from?->format('d M Y') ?? '') . ' – ' . ($this->valid_until?->format('d M Y') ?? ''),
            'status' => $status,
            'status_word' => $statusWord,
            'date_short_cue' => $dateShortCue,
            'is_active' => (bool) $this->is_active,
            'included_services' => $this->includedServicesList(),
            'service_items' => self::normalizeServiceItems($this->service_items),
            'offer_details_services' => $this->offerDetailsServices(),
            'catalog_pricing' => $this->catalogComparisonPricing(),
            'terms_and_conditions' => $this->terms_and_conditions,
            'terms_lines' => $this->termsLines(),
            'staff_notes' => $this->staff_notes,
            'dream_outcome' => $this->dream_outcome,
            'problem_solved' => $this->problem_solved,
            'core_value_additions' => $this->core_value_additions,
            'value_stack_bonuses' => $this->value_stack_bonuses,
            'conditional_guarantee' => $this->conditional_guarantee,
            'transparent_pricing' => $this->transparent_pricing,
            'capacity_scarcity' => $this->capacity_scarcity,
            'pillars' => $this->pillarsList(),
            'filled_pillars_count' => $this->filledPillarsCount(),
            'whatsapp_script' => $this->whatsapp_script,
            'has_whatsapp_script' => $this->hasWhatsappScript(),
            'whatsapp_copy_text' => $this->whatsappCopyText(),
            'auto_whatsapp_pitch' => $this->autoGeneratedWhatsappPitch(),
            'video_shooting_script' => $this->video_shooting_script,
            'has_video_script' => $this->hasVideoScript(),
            'has_graphic_post' => $this->hasGraphicPost(),
            'graphic_post_url' => $this->graphic_post_url,
            'graphic_download_url' => $this->hasGraphicPost() ? route('offers.graphic.download', $this) : null,
            'graphic_upload_url' => route('offers.graphic.upload', $this),
            'graphic_delete_url' => route('offers.graphic.destroy', $this),
            'graphic_filename' => $this->hasGraphicPost() ? $this->graphicDownloadFilename() : null,
            'readiness' => $this->readinessSummary($todayQatar),
        ];
    }
}
