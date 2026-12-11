<?php

namespace Tests\Feature;

use App\Models\Combo;
use App\Models\MonthlyOffer;
use App\Models\Service;
use App\Models\ServiceFreebiePackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MonthlyOffersMultiLinkedPackagesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'name' => 'Admin User',
            'role' => 'admin',
            'is_active' => true,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function baseOfferPayload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Advanced Highlights Multi-Tier Offer',
            'offer_type' => MonthlyOffer::TYPE_SERVICE_FREEBIE,
            'category' => MonthlyOffer::CATEGORY_HAIR,
            'branch_scope' => 'all',
            'valid_from' => '2026-12-01',
            'valid_until' => '2026-12-31',
            'terms_and_conditions' => "Prior appointment required.\nValid across both branches.",
            'dream_outcome' => 'Luminous dimensional highlights with silky movement.',
            'problem_solved' => 'Eliminates flat, brassy color without heat damage.',
            'core_value_additions' => 'Custom toning and gloss treatment.',
            'value_stack_bonuses' => '2 complimentary salon services included.',
            'conditional_guarantee' => '7-day tone check included.',
            'transparent_pricing' => 'Short 299 QAR · Medium 350 QAR · Long 450 QAR.',
            'capacity_scarcity' => 'Limited to 15 color chairs per week.',
            'is_active' => '1',
        ], $overrides);
    }

    /**
     * @return array{0: ServiceFreebiePackage, 1: ServiceFreebiePackage, 2: ServiceFreebiePackage}
     */
    private function createHighlightFreebieTiers(): array
    {
        $anchorShort = Service::create(['name' => 'Advance Highlight (12-16)', 'price' => 350, 'duration' => 120]);
        $anchorMed = Service::create(['name' => 'Advance Highlight (18-20)', 'price' => 420, 'duration' => 150]);
        $anchorLong = Service::create(['name' => 'Advance Highlight (22-26)', 'price' => 520, 'duration' => 180]);
        $freeBlowdry = Service::create(['name' => 'Signature Blowdry', 'price' => 80, 'duration' => 30]);
        $freeBrows = Service::create(['name' => 'Eyebrow Threading', 'price' => 35, 'duration' => 15]);

        $pkgShort = ServiceFreebiePackage::create([
            'name' => 'Advance highlight+2 free services',
            'anchor_service_id' => $anchorShort->id,
            'price' => 299,
            'free_choices_count' => 2,
            'validity_days' => 7,
            'is_active' => true,
        ]);
        $pkgShort->eligibleServices()->sync([$freeBlowdry->id, $freeBrows->id]);

        $pkgMed = ServiceFreebiePackage::create([
            'name' => 'Advance highlight+2 free services',
            'anchor_service_id' => $anchorMed->id,
            'price' => 350,
            'free_choices_count' => 2,
            'validity_days' => 7,
            'is_active' => true,
        ]);
        $pkgMed->eligibleServices()->sync([$freeBlowdry->id, $freeBrows->id]);

        $pkgLong = ServiceFreebiePackage::create([
            'name' => 'Advance highlight+2 free services',
            'anchor_service_id' => $anchorLong->id,
            'price' => 450,
            'free_choices_count' => 2,
            'validity_days' => 7,
            'is_active' => true,
        ]);
        $pkgLong->eligibleServices()->sync([$freeBlowdry->id, $freeBrows->id]);

        return [$pkgShort, $pkgMed, $pkgLong];
    }

    public function test_create_and_update_multi_tier_service_freebie_offer_persists_pivot_computes_prices_and_preserves_custom_label(): void
    {
        [$pkg299, $pkg350, $pkg450] = $this->createHighlightFreebieTiers();

        // Submit unsorted (450, 299, 350) with blank promo_price_qar & price_label to verify auto-sorting + auto-math
        $this->actingAs($this->admin)
            ->post(route('offers.store'), $this->baseOfferPayload([
                'service_freebie_package_ids' => [$pkg450->id, $pkg299->id, $pkg350->id],
            ]))
            ->assertRedirect(route('services.index', ['tab' => 'offers']));

        $offer = MonthlyOffer::where('title', 'Advanced Highlights Multi-Tier Offer')
            ->with(['serviceFreebiePackages.anchorService', 'serviceFreebiePackages.eligibleServices'])
            ->firstOrFail();

        $this->assertSame($pkg299->id, $offer->service_freebie_id);
        $this->assertSame([$pkg299->id, $pkg350->id, $pkg450->id], $offer->serviceFreebiePackages->pluck('id')->all());
        $this->assertSame(299.0, $offer->promo_price_qar);
        $this->assertSame(299.0, $offer->effectivePrice());
        $this->assertSame('299–450 QAR', $offer->price_label);
        $this->assertSame('299–450 QAR', $offer->displayPriceLabel());

        // Update to 2 distinct packages (149 / 199 QAR) with blank price_label -> auto slash format
        $anchor5 = Service::create(['name' => '5 Step HydraFacial', 'price' => 180, 'duration' => 45]);
        $anchor8 = Service::create(['name' => '8 Step HydraFacial', 'price' => 260, 'duration' => 60]);
        $pkg149 = ServiceFreebiePackage::create([
            'name' => '5 Step HydraFacial + 1 Free',
            'anchor_service_id' => $anchor5->id,
            'price' => 149,
            'free_choices_count' => 1,
            'validity_days' => 7,
            'is_active' => true,
        ]);
        $pkg199 = ServiceFreebiePackage::create([
            'name' => '8 Step HydraFacial + 1 Free',
            'anchor_service_id' => $anchor8->id,
            'price' => 199,
            'free_choices_count' => 1,
            'validity_days' => 7,
            'is_active' => true,
        ]);

        $this->actingAs($this->admin)
            ->put(route('offers.update', $offer), $this->baseOfferPayload([
                'title' => 'HydraFacial Tiered Glow',
                'category' => MonthlyOffer::CATEGORY_SKIN,
                'service_freebie_package_ids' => [$pkg199->id, $pkg149->id],
            ]))
            ->assertRedirect(route('services.index', ['tab' => 'offers']));

        $offer->refresh()->load('serviceFreebiePackages');
        $this->assertSame($pkg149->id, $offer->service_freebie_id);
        $this->assertSame([$pkg149->id, $pkg199->id], $offer->serviceFreebiePackages->pluck('id')->all());
        $this->assertSame(149.0, $offer->promo_price_qar);
        $this->assertSame('149 / 199 QAR', $offer->price_label);

        // Update again with 3 tiers + explicit custom manual price_label -> custom override must be preserved
        $this->actingAs($this->admin)
            ->put(route('offers.update', $offer), $this->baseOfferPayload([
                'title' => 'Advanced Highlights Custom Label',
                'service_freebie_package_ids' => [$pkg299->id, $pkg350->id, $pkg450->id],
                'promo_price_qar' => 299,
                'price_label' => '299 / 350 / 450 QAR',
            ]))
            ->assertRedirect(route('services.index', ['tab' => 'offers']));

        $offer->refresh()->load('serviceFreebiePackages');
        $this->assertSame('299 / 350 / 450 QAR', $offer->price_label);
        $this->assertSame('299 / 350 / 450 QAR', $offer->displayPriceLabel());
        $this->assertSame([$pkg299->id, $pkg350->id, $pkg450->id], $offer->serviceFreebiePackages->pluck('id')->all());
    }

    public function test_validation_rejects_linked_service_freebie_and_combo_offers_with_zero_selected_packages(): void
    {
        $this->actingAs($this->admin)
            ->postJson(route('offers.store'), $this->baseOfferPayload([
                'offer_type' => MonthlyOffer::TYPE_SERVICE_FREEBIE,
                'service_freebie_package_ids' => [],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['service_freebie_package_ids']);

        $this->actingAs($this->admin)
            ->postJson(route('offers.store'), $this->baseOfferPayload([
                'offer_type' => MonthlyOffer::TYPE_SERVICE_FREEBIE,
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['service_freebie_package_ids']);

        $this->actingAs($this->admin)
            ->postJson(route('offers.store'), $this->baseOfferPayload([
                'offer_type' => MonthlyOffer::TYPE_COMBO,
                'combo_ids' => [],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['combo_ids']);
    }

    public function test_migration_backfill_migrates_legacy_single_package_and_prechecks_in_edit_modal(): void
    {
        [$pkg299] = $this->createHighlightFreebieTiers();

        // Simulate a legacy pre-pivot offer that only has `service_freebie_id` set
        $legacyOffer = MonthlyOffer::create([
            'title' => 'Legacy Single Freebie Offer',
            'offer_type' => MonthlyOffer::TYPE_SERVICE_FREEBIE,
            'category' => MonthlyOffer::CATEGORY_HAIR,
            'service_freebie_id' => $pkg299->id,
            'promo_price_qar' => 299,
            'branch_scope' => 'all',
            'valid_from' => '2026-12-01',
            'valid_until' => '2026-12-31',
            'terms_and_conditions' => 'Valid all month.',
            'dream_outcome' => 'Silky highlights.',
            'problem_solved' => 'Fixes dull tone.',
            'core_value_additions' => 'Includes gloss.',
            'value_stack_bonuses' => '2 free services.',
            'conditional_guarantee' => '7-day guarantee.',
            'transparent_pricing' => '299 QAR.',
            'capacity_scarcity' => '20 slots/week.',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);

        $this->assertSame(0, DB::table('monthly_offer_service_freebie_package')->where('monthly_offer_id', $legacyOffer->id)->count());

        // Re-run migration up() (idempotent) to verify backfill copies legacy single link into pivot table
        $migration = require database_path('migrations/2026_12_11_140000_create_monthly_offer_linked_packages_pivots_table.php');
        $migration->up();

        $this->assertDatabaseHas('monthly_offer_service_freebie_package', [
            'monthly_offer_id' => $legacyOffer->id,
            'service_freebie_package_id' => $pkg299->id,
            'sort_order' => 0,
        ]);

        // Confirm Offers page renders embedded Edit modal payload with `service_freebie_package_ids` pre-populated
        $response = $this->actingAs($this->admin)
            ->get(route('services.index', ['tab' => 'offers']))
            ->assertOk()
            ->assertSee('id="moFreebiePickerBox"', false)
            ->assertSee('name="service_freebie_package_ids[]"', false)
            ->assertSee('Advance Highlight (12-16)', false);

        $html = $response->getContent();
        $this->assertMatchesRegularExpression(
            '/<script type="application\/json" id="moOfferData-' . $legacyOffer->id . '">(.*?)<\/script>/s',
            $html
        );
        preg_match('/<script type="application\/json" id="moOfferData-' . $legacyOffer->id . '">(.*?)<\/script>/s', $html, $m);
        $payload = json_decode($m[1] ?? '{}', true);

        $this->assertSame([$pkg299->id], $payload['service_freebie_package_ids']);
        $this->assertCount(1, $payload['linked_tiers']);
    }

    public function test_playbook_drawer_payload_and_whatsapp_copy_text_include_all_three_linked_tiers(): void
    {
        [$pkg299, $pkg350, $pkg450] = $this->createHighlightFreebieTiers();

        $this->actingAs($this->admin)
            ->post(route('offers.store'), $this->baseOfferPayload([
                'title' => 'Dimensional Highlights 3-Tier Special',
                'service_freebie_package_ids' => [$pkg299->id, $pkg350->id, $pkg450->id],
            ]))
            ->assertRedirect(route('services.index', ['tab' => 'offers']));

        $offer = MonthlyOffer::where('title', 'Dimensional Highlights 3-Tier Special')
            ->with(['serviceFreebiePackages.anchorService', 'serviceFreebiePackages.eligibleServices'])
            ->firstOrFail();

        $payload = $offer->toPlaybookPayload();

        $this->assertSame([$pkg299->id, $pkg350->id, $pkg450->id], $payload['service_freebie_package_ids']);
        $this->assertSame('299–450 QAR', $payload['display_price_label']);
        $this->assertCount(3, $payload['linked_tiers']);
        $this->assertSame(['299 QAR', '350 QAR', '450 QAR'], array_column($payload['linked_tiers'], 'price_label'));
        $this->assertSame(
            ['Advance Highlight (12-16)', 'Advance Highlight (18-20)', 'Advance Highlight (22-26)'],
            array_column($payload['linked_tiers'], 'anchor_service')
        );
        $this->assertStringContainsString('3 tiers (299 / 350 / 450 QAR)', (string) $payload['linked_tiers_summary']);

        // Auto-generated WhatsApp pitch includes all 3 tiers + complimentary freebies
        $waPitch = $offer->whatsappCopyText();
        $this->assertStringContainsString('299–450 QAR', $waPitch);
        $this->assertStringContainsString('Advance Highlight (12-16)', $waPitch);
        $this->assertStringContainsString('*299 QAR*', $waPitch);
        $this->assertStringContainsString('Advance Highlight (18-20)', $waPitch);
        $this->assertStringContainsString('*350 QAR*', $waPitch);
        $this->assertStringContainsString('Advance Highlight (22-26)', $waPitch);
        $this->assertStringContainsString('*450 QAR*', $waPitch);
        $this->assertStringContainsString('Signature Blowdry (FREE)', $waPitch);

        // Custom WhatsApp script override is still preserved untouched
        $offer->update(['whatsapp_script' => 'Custom VIP WhatsApp Pitch Only']);
        $this->assertSame('Custom VIP WhatsApp Pitch Only', $offer->fresh()->whatsappCopyText());

        // Cards & Plan Board render synced price label and tier summary cleanly
        $this->actingAs($this->admin)
            ->get(route('offers.index', ['view' => 'plan']))
            ->assertOk()
            ->assertSee('Dimensional Highlights 3-Tier Special')
            ->assertSee('299–450 QAR')
            ->assertSee('3 tiers (299 / 350 / 450 QAR)');
    }

    public function test_multi_linked_combos_persist_and_detach_cleanly_when_switching_offer_type(): void
    {
        $svcA = Service::create(['name' => 'Classic Manicure', 'price' => 60, 'duration' => 30]);
        $svcB = Service::create(['name' => 'Gel Pedicure', 'price' => 110, 'duration' => 45]);

        $combo1 = Combo::create(['name' => 'Nail Refresh Combo', 'price' => 149, 'status' => 'active']);
        $combo1->services()->sync([$svcA->id]);

        $combo2 = Combo::create(['name' => 'Nail Luxury Combo', 'price' => 199, 'status' => 'active']);
        $combo2->services()->sync([$svcA->id, $svcB->id]);

        $this->actingAs($this->admin)
            ->post(route('offers.store'), $this->baseOfferPayload([
                'title' => 'Dual Nail Combo Promo',
                'offer_type' => MonthlyOffer::TYPE_COMBO,
                'category' => MonthlyOffer::CATEGORY_LASHES_NAILS,
                'combo_ids' => [$combo2->id, $combo1->id],
            ]))
            ->assertRedirect(route('services.index', ['tab' => 'offers']));

        $offer = MonthlyOffer::where('title', 'Dual Nail Combo Promo')->with('combos.services')->firstOrFail();

        $this->assertSame($combo1->id, $offer->combo_id);
        $this->assertSame([$combo1->id, $combo2->id], $offer->combos->pluck('id')->all());
        $this->assertSame(149.0, $offer->promo_price_qar);
        $this->assertSame('149 / 199 QAR', $offer->price_label);
        $this->assertStringContainsString('*149 QAR*', $offer->whatsappCopyText());
        $this->assertStringContainsString('*199 QAR*', $offer->whatsappCopyText());

        // Switching offer type to standalone detaches combo links & clears legacy combo_id
        $this->actingAs($this->admin)
            ->put(route('offers.update', $offer), $this->baseOfferPayload([
                'title' => 'Dual Nail Combo Promo',
                'offer_type' => MonthlyOffer::TYPE_STANDALONE,
                'category' => MonthlyOffer::CATEGORY_LASHES_NAILS,
                'promo_price_qar' => 129,
                'service_ids' => [$svcA->id],
            ]))
            ->assertRedirect(route('services.index', ['tab' => 'offers']));

        $offer->refresh()->load('combos');
        $this->assertNull($offer->combo_id);
        $this->assertCount(0, $offer->combos);
    }

    public function test_drawer_renders_collapsible_see_more_show_less_controls_for_over_three_tiers_and_untruncated_for_three_or_fewer(): void
    {
        $freeBlowdry = Service::create(['name' => 'Signature Blowdry', 'price' => 80, 'duration' => 30]);
        $tierIds = [];
        for ($i = 1; $i <= 11; $i++) {
            $anchor = Service::create([
                'name' => "Hair Treatment Tier {$i}",
                'price' => 250 + ($i * 25),
                'duration' => 90,
            ]);
            $pkg = ServiceFreebiePackage::create([
                'name' => "Botox / Protein Treatment + 2 Free",
                'anchor_service_id' => $anchor->id,
                'price' => 199 + ($i * 25),
                'free_choices_count' => 2,
                'validity_days' => 7,
                'is_active' => true,
            ]);
            $pkg->eligibleServices()->sync([$freeBlowdry->id]);
            $tierIds[] = $pkg->id;
        }

        // Offer with 11 linked tiers (>3 -> collapsible)
        $this->actingAs($this->admin)
            ->post(route('offers.store'), $this->baseOfferPayload([
                'title' => 'Hair Treatment 11 Tiers',
                'service_freebie_package_ids' => $tierIds,
            ]))
            ->assertRedirect(route('services.index', ['tab' => 'offers']));

        // Offer with 3 linked tiers (<=3 -> renders all without truncation)
        $this->actingAs($this->admin)
            ->post(route('offers.store'), $this->baseOfferPayload([
                'title' => 'Hair Treatment 3 Tiers',
                'service_freebie_package_ids' => array_slice($tierIds, 0, 3),
            ]))
            ->assertRedirect(route('services.index', ['tab' => 'offers']));

        $offer11 = MonthlyOffer::where('title', 'Hair Treatment 11 Tiers')
            ->with(['serviceFreebiePackages.anchorService', 'serviceFreebiePackages.eligibleServices'])
            ->firstOrFail();
        $offer3 = MonthlyOffer::where('title', 'Hair Treatment 3 Tiers')
            ->with(['serviceFreebiePackages.anchorService', 'serviceFreebiePackages.eligibleServices'])
            ->firstOrFail();

        $this->assertCount(11, $offer11->toPlaybookPayload()['linked_tiers']);
        $this->assertCount(3, $offer3->toPlaybookPayload()['linked_tiers']);

        $response = $this->actingAs($this->admin)
            ->get(route('services.index', ['tab' => 'offers']))
            ->assertOk()
            ->assertSee('id="moDetailsLinkedTiersTopCollapse"', false)
            ->assertSee('id="moDetailsServicesTopCollapse"', false)
            ->assertSee('id="moDrawerLinkedTiersTopCollapse"', false)
            ->assertSee('id="moDrawerIncludedTopCollapse"', false)
            ->assertSee('const MO_DRAWER_COLLAPSE_LIMIT = 3;', false)
            ->assertSee('renderCollapsibleDrawerList', false)
            ->assertSee('See more (+${hiddenCount} ${unitWord})', false)
            ->assertSee('Show less', false)
            ->assertSee('aria-expanded="false"', false);

        // Verify both offers' embedded drawer payloads carry their exact full tier counts
        $html = $response->getContent();
        preg_match('/<script type="application\/json" id="moOfferData-' . $offer11->id . '">(.*?)<\/script>/s', $html, $m11);
        preg_match('/<script type="application\/json" id="moOfferData-' . $offer3->id . '">(.*?)<\/script>/s', $html, $m3);
        $payload11 = json_decode($m11[1] ?? '{}', true);
        $payload3 = json_decode($m3[1] ?? '{}', true);

        $this->assertCount(11, $payload11['linked_tiers'] ?? []);
        $this->assertCount(3, $payload3['linked_tiers'] ?? []);
    }
}
