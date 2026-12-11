<?php

namespace Tests\Feature;

use App\Models\MonthlyOffer;
use App\Models\Service;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MonthlyOffersSalesPlanTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $opsLead;
    private User $marketing;
    private User $socialEditor;
    private User $salesCoordinator;
    private User $chatAgent;
    private User $salonManager;
    private User $salonStaff;
    private User $legalTeam;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'name' => 'Admin User',
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->opsLead = $this->makeRoleUser('ops_lead');
        $this->marketing = $this->makeRoleUser('marketing_specialist');
        $this->socialEditor = $this->makeRoleUser('social_media_editor');
        $this->salesCoordinator = $this->makeRoleUser('sales_coordinator');
        $this->chatAgent = $this->makeRoleUser('agent');
        $this->salonManager = $this->makeRoleUser('salon_manager');
        $this->salonStaff = $this->makeRoleUser('salon_staff');
        Staff::create([
            'name' => $this->salonStaff->name,
            'email' => $this->salonStaff->email,
            'branch' => 'old_airport',
            'role' => 'Stylist',
            'user_id' => $this->salonStaff->id,
            'status' => 'active',
        ]);
        $this->legalTeam = $this->makeRoleUser('legal_team');
    }

    private function makeRoleUser(string $role): User
    {
        return User::factory()->create([
            'name' => ucwords(str_replace('_', ' ', $role)),
            'role' => $role,
            'is_active' => true,
            'permissions' => User::defaultPermissionsForRole($role),
        ]);
    }

    public function test_five_column_plan_board_multi_select_channels_graphic_post_labels_and_offer_details_drawer(): void
    {
        $this->artisan('offers:sync-december-plan', ['--year' => 2026])->assertSuccessful();

        $offers = MonthlyOffer::all();
        $this->assertCount(20, $offers);

        // Verify legacy channel strategy mapping to canonical multi-select channels
        $this->assertSame(['Paid ads'], MonthlyOffer::mapLegacyStrategyToChannels('paid_ad_hero'));
        $this->assertSame(['Organic'], MonthlyOffer::mapLegacyStrategyToChannels('organic_upsell'));
        $this->assertSame(['Stories'], MonthlyOffer::mapLegacyStrategyToChannels('stories_only'));
        $this->assertSame(['Organic', 'Paid ads'], MonthlyOffer::mapLegacyStrategyToChannels('optional_boost'));

        // Verify metrics count offers including Paid ads & sum Vid/Ads uncapped across all offers
        $metrics = MonthlyOffer::computePlanMetrics($offers);
        $this->assertSame(20, $metrics['offers_in_plan']);
        // 9 paid_ad_hero + 2 optional_boost (mapped to ['Organic', 'Paid ads']) = 11 offers running Paid ads
        $expectedPaidAds = $offers->filter(fn (MonthlyOffer $o) => $o->includesPaidAds())->count();
        $this->assertSame($expectedPaidAds, $metrics['paid_ads_count']);
        $this->assertGreaterThanOrEqual(9, $metrics['paid_ads_count']);
        $this->assertSame(0, $metrics['videos_done']);
        $this->assertSame(0, $metrics['ad_creatives_done']);

        // Plan Board view & 5 columns visible to all 5 authorized plan-management roles; ZERO Organic & Open or Execution & Assets
        foreach ([$this->admin, $this->opsLead, $this->marketing, $this->socialEditor, $this->salesCoordinator] as $planner) {
            $res = $this->actingAs($planner)
                ->get(route('offers.index', ['view' => 'plan']))
                ->assertOk()
                ->assertSee('id="moChannelFilter"', false)
                ->assertSee('Paid ads')
                ->assertSee('Organic')
                ->assertSee('Stories')
                ->assertSee('Social Media Post/Reel')
                ->assertSee('Home Service')
                ->assertSee('id="moPlanBoardWrap"', false)
                ->assertSee('id="moPlanMetricsStrip"', false)
                ->assertSee('Paid Ads')
                ->assertSee('Graphic Post')
                ->assertSee('Graphic Posts &middot; Vid', false)
                ->assertSee('asset fixes needed')
                ->assertSee('id="moChannelPopover"', false)
                ->assertSee('id="moAssetNotePopover"', false)
                ->assertSee('id="moDetailsAssetsSection"', false)
                ->assertDontSee('Shared &middot; Bridal &amp; Glam', false)
                ->assertDontSee('mo-shared-quota-pill', false)
                ->assertSee('Sales Playbook')
                ->assertSee('Offer Details')
                ->assertSee('Services Included')
                ->assertSee('Pricing Breakdown')
                ->assertSee('Validity, Branches &amp; Terms', false)
                ->assertSee('Home Service Beauty Packages')
                ->assertDontSee('Organic &amp; Open', false)
                ->assertDontSee('Execution &amp; Assets', false)
                ->assertDontSee('id="moExecutionForm"', false)
                ->assertDontSee('id="moDrawerPrimaryExecution"', false)
                ->assertDontSee('Paid Ad Heroes')
                ->assertDontSee('>Flyer<', false);
            $res->assertSee('Wave 1 · QND (Dec 10–20)', false);
        }

        // Read-only roles see Cards + Sales Playbook + Offer Details, NEVER Plan Board
        foreach ([$this->chatAgent, $this->salonManager, $this->salonStaff] as $viewer) {
            $this->actingAs($viewer)
                ->get(route('offers.index'))
                ->assertOk()
                ->assertSee('id="moChannelFilter"', false)
                ->assertSee('Home Service')
                ->assertSee('Sales Playbook')
                ->assertSee('Offer Details')
                ->assertSee('Services Included')
                ->assertSee('Pricing Breakdown')
                ->assertDontSee('id="moPlanBoardWrap"', false)
                ->assertDontSee('Execution &amp; Assets', false);
        }
    }

    public function test_multi_select_channels_uncapped_vid_ads_steppers_and_rbac(): void
    {
        $this->artisan('offers:sync-december-plan', ['--year' => 2026])->assertSuccessful();

        $haircut = MonthlyOffer::where('title', 'Signature Haircut & Blowdry Setting + 1 Free Service')->firstOrFail();
        $hairColor = MonthlyOffer::where('title', 'Complete Bridal Full Package (Prep + Wedding Day)')->firstOrFail();
        $royalBridal = MonthlyOffer::where('title', 'Royal Bridal / Reception Complete')->firstOrFail();

        // 1. Multi-select channels persist cleanly in JSON array (1 or multiple options)
        $this->actingAs($this->marketing)
            ->patchJson(route('offers.plan.update', $haircut), [
                'channels' => ['Paid ads', 'Stories', 'Social Media Post/Reel'],
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('offer.channels', ['Paid ads', 'Stories', 'Social Media Post/Reel'])
            ->assertJsonPath('offer.includes_paid_ads', true);

        $haircut->refresh();
        $this->assertSame(['Paid ads', 'Stories', 'Social Media Post/Reel'], $haircut->channels);

        // Empty or invalid channel array is rejected with 422
        $this->actingAs($this->admin)
            ->patchJson(route('offers.plan.update', $haircut), ['channels' => []])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['channels']);

        $this->actingAs($this->admin)
            ->patchJson(route('offers.plan.update', $haircut), ['channels' => ['Invalid Channel']])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['channels.0']);

        // 2. Uncapped Vid & Ads increments freely past old target (2, 3, 5, 750) with no max cap
        $this->actingAs($this->socialEditor)
            ->patchJson(route('offers.plan.update', $haircut), [
                'videos_done' => 5,
                'ad_creatives_done' => 9,
                'flyer_status' => MonthlyOffer::FLYER_READY,
                'flyer_audit_note' => null,
            ])
            ->assertOk()
            ->assertJsonPath('offer.videos_done', 5)
            ->assertJsonPath('offer.ad_creatives_done', 9)
            ->assertJsonPath('offer.flyer_status', 'ready')
            ->assertJsonPath('offer.flyer_audit_note', null);

        // Even very large uncapped counts (e.g., 750) on Makeup/Bridal offers persist and sum uniformly across the board
        $this->actingAs($this->opsLead)
            ->patchJson(route('offers.plan.update', $royalBridal), [
                'videos_done' => 750,
                'ad_creatives_done' => 12,
                'video_status' => MonthlyOffer::VIDEO_READY,
                'ad_creative_status' => MonthlyOffer::AD_CREATIVE_READY,
                'workflow_status' => MonthlyOffer::WORKFLOW_LIVE,
            ])
            ->assertOk()
            ->assertJsonPath('offer.videos_done', 750)
            ->assertJsonPath('offer.ad_creatives_done', 12)
            ->assertJsonPath('offer.video_status', 'ready')
            ->assertJsonPath('offer.ad_creative_status', 'ready')
            ->assertJsonPath('offer.workflow_status', 'live');

        $this->assertNull($royalBridal->fresh()->quota_shared_with_offer_id);

        $metrics = MonthlyOffer::computePlanMetrics(MonthlyOffer::all());
        $this->assertSame(755, $metrics['videos_done']);
        $this->assertSame(21, $metrics['ad_creatives_done']);

        // Negative values rejected with 422
        $this->actingAs($this->admin)
            ->patchJson(route('offers.plan.update', $haircut), ['videos_done' => -1])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['videos_done']);

        // Sales Coordinator can update workflow status
        $this->actingAs($this->salesCoordinator)
            ->patchJson(route('offers.plan.update', $haircut), [
                'workflow_status' => MonthlyOffer::WORKFLOW_LIVE,
            ])
            ->assertOk()
            ->assertJsonPath('offer.workflow_status', 'live');

        // 3. Unauthorized roles get 403
        foreach ([$this->chatAgent, $this->salonManager, $this->salonStaff, $this->legalTeam] as $blocked) {
            $this->actingAs($blocked)
                ->patchJson(route('offers.plan.update', $haircut), [
                    'channels' => ['Organic'],
                    'videos_done' => 9,
                ])
                ->assertForbidden();
        }
    }

    public function test_offer_details_structured_service_items_and_catalog_pricing_comparison(): void
    {
        $svc1 = Service::create(['name' => 'Luxury Keratin Treatment', 'price' => 350, 'duration' => 120]);
        $svc2 = Service::create(['name' => 'Signature Blowdry', 'price' => 120, 'duration' => 45]);
        $today = Carbon::now('Asia/Qatar');

        $payload = [
            'title' => 'Winter Silk Hair Offer',
            'category' => 'hair',
            'offer_type' => 'standalone',
            'service_ids' => [$svc1->id, $svc2->id],
            'service_items_present' => '1',
            'service_items' => [
                ['name' => 'Scalp Detox Steam', 'detail' => '20 min', 'is_free' => '1'],
                ['name' => 'Argan Gloss Mask', 'detail' => 'Included', 'is_free' => '0'],
            ],
            'channels' => ['Paid ads', 'Stories', 'Social Media Post/Reel'],
            'promo_price_qar' => 299,
            'price_label' => '299 QAR',
            'branch_scope' => 'all',
            'valid_from' => $today->copy()->subDay()->toDateString(),
            'valid_until' => $today->copy()->addDays(15)->toDateString(),
            'terms_and_conditions' => "Advance booking required\nValid all week",
            'flyer_status' => MonthlyOffer::FLYER_FIX_NEEDED,
            'flyer_audit_note' => 'Verify phone number on graphic post',
            'dream_outcome' => 'Mirror-smooth hair',
            'problem_solved' => 'Fixes frizz',
            'core_value_additions' => 'Keratin + blowout',
            'value_stack_bonuses' => 'Free scalp detox',
            'conditional_guarantee' => '7-day touch-up',
            'transparent_pricing' => 'Short 299 QAR · Long 399 QAR',
            'capacity_scarcity' => '15 slots weekly',
            'is_active' => '1',
        ];

        $this->actingAs($this->admin)
            ->post(route('offers.store'), $payload)
            ->assertRedirect(route('services.index', ['tab' => 'offers']));

        $offer = MonthlyOffer::where('title', 'Winter Silk Hair Offer')->with('services')->firstOrFail();
        $this->assertSame(['Paid ads', 'Stories', 'Social Media Post/Reel'], $offer->channels);
        $this->assertCount(2, $offer->service_items);
        $this->assertSame('Scalp Detox Steam', $offer->service_items[0]['name']);
        $this->assertTrue($offer->service_items[0]['is_free']);
        $this->assertSame('Verify phone number on graphic post', $offer->flyer_audit_note);

        $playbook = $offer->toPlaybookPayload($today);
        $this->assertCount(4, $playbook['offer_details_services']);
        $this->assertEquals(470.0, $playbook['catalog_pricing']['regular_value_qar']);
        $this->assertEquals(171.0, $playbook['catalog_pricing']['savings_qar']);
        $this->assertSame(36, $playbook['catalog_pricing']['savings_pct']);
        $this->assertArrayNotHasKey('original_value_qar', $playbook);
    }

    public function test_private_graphic_post_upload_replace_preview_download_validation_rbac_and_orphan_cleanup(): void
    {
        Storage::fake('local');
        $this->artisan('offers:sync-december-plan', ['--year' => 2026])->assertSuccessful();

        $offer = MonthlyOffer::where('title', 'Winter Skin & Herbal Scalp Reset Combo')->firstOrFail();
        $this->assertSame(MonthlyOffer::FLYER_TO_DESIGN, $offer->flyer_status);

        // 1. Upload PNG graphic post as Social Media Editor -> stored under local/offer-flyers, status moves to ready
        $png = UploadedFile::fake()->image('winter-glow.png', 1080, 1350);
        $this->actingAs($this->socialEditor)
            ->postJson(route('offers.flyer.upload', $offer), ['file' => $png])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('flyer_name', 'winter-glow.png')
            ->assertJsonPath('flyer_is_image', true)
            ->assertJsonPath('flyer_status', 'ready');

        $offer->refresh();
        $firstPath = $offer->flyer_path;
        $this->assertNotNull($firstPath);
        $this->assertStringStartsWith('offer-flyers/', $firstPath);
        Storage::disk('local')->assertExists($firstPath);

        // 2. Replace with PDF graphic post as Ops Lead -> old PNG removed cleanly
        $pdf = UploadedFile::fake()->create('winter-glow-v2.pdf', 320, 'application/pdf');
        $this->actingAs($this->opsLead)
            ->postJson(route('offers.flyer.upload', $offer), ['file' => $pdf])
            ->assertOk()
            ->assertJsonPath('flyer_name', 'winter-glow-v2.pdf')
            ->assertJsonPath('flyer_is_image', false);

        $offer->refresh();
        $secondPath = $offer->flyer_path;
        $this->assertNotSame($firstPath, $secondPath);
        Storage::disk('local')->assertMissing($firstPath);
        Storage::disk('local')->assertExists($secondPath);

        // 3. Invalid file rejected with 422
        $badFile = UploadedFile::fake()->create('malware.txt', 10, 'text/plain');
        $this->actingAs($this->admin)
            ->postJson(route('offers.flyer.upload', $offer), ['file' => $badFile])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['file']);

        // 4. Preview & Download: 200 for operational viewers (incl. Salon Staff), 403 for Legal Team
        foreach ([$this->admin, $this->chatAgent, $this->salonManager, $this->salonStaff] as $viewer) {
            $inline = $this->actingAs($viewer)
                ->get(route('offers.flyer.show', $offer))
                ->assertOk();
            $this->assertStringContainsString('inline', (string) $inline->headers->get('Content-Disposition'));

            $dl = $this->actingAs($viewer)
                ->get(route('offers.flyer.show', ['monthlyOffer' => $offer->id, 'download' => 1]))
                ->assertOk();
            $this->assertStringContainsString('attachment', (string) $dl->headers->get('Content-Disposition'));
        }

        $this->actingAs($this->legalTeam)
            ->get(route('offers.flyer.show', $offer))
            ->assertForbidden();

        // 5. Unauthorized upload / delete returns 403
        foreach ([$this->chatAgent, $this->salonManager, $this->salonStaff, $this->legalTeam] as $blocked) {
            $this->actingAs($blocked)
                ->postJson(route('offers.flyer.upload', $offer), ['file' => UploadedFile::fake()->image('nope.png')])
                ->assertForbidden();
            $this->actingAs($blocked)
                ->deleteJson(route('offers.flyer.destroy', $offer))
                ->assertForbidden();
        }
        Storage::disk('local')->assertExists($secondPath);

        // 6. Delete graphic post removes file & nulls columns
        $this->actingAs($this->marketing)
            ->deleteJson(route('offers.flyer.destroy', $offer))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('offer.has_flyer', false);

        $offer->refresh();
        $this->assertNull($offer->flyer_path);
        $this->assertNull($offer->flyer_name);
        Storage::disk('local')->assertMissing($secondPath);
        $this->actingAs($this->admin)->get(route('offers.flyer.show', $offer))->assertNotFound();

        // 7. Deleting offer automatically deletes any stored graphic post file (zero orphans)
        $third = UploadedFile::fake()->image('cleanup-check.webp', 600, 600);
        $this->actingAs($this->admin)
            ->postJson(route('offers.flyer.upload', $offer), ['file' => $third])
            ->assertOk();
        $thirdPath = $offer->fresh()->flyer_path;
        Storage::disk('local')->assertExists($thirdPath);

        $this->actingAs($this->admin)->delete(route('offers.destroy', $offer))->assertRedirect();
        Storage::disk('local')->assertMissing($thirdPath);
    }

    public function test_sync_december_plan_command_is_idempotent_preserves_existing_prices_and_channels(): void
    {
        // Pre-seed existing CRM offers with live production numeric prices (no price_label yet) and multi-select channels
        $existingBridal = MonthlyOffer::create([
            'title' => 'Complete Bridal Full Package (Prep + Wedding Day)',
            'offer_type' => MonthlyOffer::TYPE_STANDALONE,
            'category' => MonthlyOffer::CATEGORY_MAKEUP,
            'promo_price_qar' => 1350,
            'price_label' => null,
            'branch_scope' => 'all',
            'channels' => ['Paid ads', 'Social Media Post/Reel'],
            'valid_from' => '2026-12-01',
            'valid_until' => '2026-12-31',
            'terms_and_conditions' => 'Existing bridal T&C',
            'dream_outcome' => 'Existing dream outcome',
            'problem_solved' => 'Existing problem',
            'core_value_additions' => 'Existing core',
            'value_stack_bonuses' => 'Existing bonus',
            'conditional_guarantee' => 'Existing guarantee',
            'transparent_pricing' => 'Existing pricing',
            'capacity_scarcity' => 'Existing scarcity',
            'is_active' => true,
        ]);

        $existingPartyGlam = MonthlyOffer::create([
            'title' => 'Full Party Glam',
            'offer_type' => MonthlyOffer::TYPE_STANDALONE,
            'category' => MonthlyOffer::CATEGORY_MAKEUP,
            'promo_price_qar' => 350,
            'price_label' => null,
            'branch_scope' => 'all',
            'valid_from' => '2026-12-01',
            'valid_until' => '2026-12-31',
            'terms_and_conditions' => 'Existing glam T&C',
            'dream_outcome' => 'Existing glam dream',
            'problem_solved' => 'Existing glam problem',
            'core_value_additions' => 'Existing glam core',
            'value_stack_bonuses' => 'Existing glam bonus',
            'conditional_guarantee' => 'Existing glam guarantee',
            'transparent_pricing' => 'Existing glam pricing',
            'capacity_scarcity' => 'Existing glam scarcity',
            'is_active' => true,
        ]);

        $existingWinter = MonthlyOffer::create([
            'title' => 'Winter Skin & Herbal Scalp Reset Combo',
            'offer_type' => MonthlyOffer::TYPE_STANDALONE,
            'category' => MonthlyOffer::CATEGORY_SKIN,
            'promo_price_qar' => 320,
            'price_label' => 'Price TBD',
            'branch_scope' => 'all',
            'valid_from' => '2026-12-01',
            'valid_until' => '2026-12-31',
            'terms_and_conditions' => 'Existing winter T&C',
            'dream_outcome' => 'Existing winter dream',
            'problem_solved' => 'Existing winter problem',
            'core_value_additions' => 'Existing winter core',
            'value_stack_bonuses' => 'Existing winter bonus',
            'conditional_guarantee' => 'Existing winter guarantee',
            'transparent_pricing' => 'Existing winter pricing',
            'capacity_scarcity' => 'Existing winter scarcity',
            'is_active' => true,
        ]);

        // Run command TWICE to verify strict idempotency
        $this->artisan('offers:sync-december-plan', ['--year' => 2026])->assertSuccessful();
        $this->artisan('offers:sync-december-plan', ['--year' => 2026])->assertSuccessful();

        $this->assertSame(20, MonthlyOffer::count());

        // Existing live prices, formatted displays, & multi-select channels were NEVER overwritten with conflicting labels
        $existingBridal->refresh();
        $this->assertEquals(1350.0, $existingBridal->promo_price_qar);
        $this->assertNull($existingBridal->price_label);
        $this->assertSame('1,350 QAR', $existingBridal->displayPriceLabel());
        $this->assertSame(['Paid ads', 'Social Media Post/Reel'], $existingBridal->channels);

        $existingPartyGlam->refresh();
        $this->assertEquals(350.0, $existingPartyGlam->promo_price_qar);
        $this->assertNull($existingPartyGlam->price_label);
        $this->assertSame('350 QAR', $existingPartyGlam->displayPriceLabel());
        $this->assertNull($existingPartyGlam->quota_shared_with_offer_id);

        $existingWinter->refresh();
        $this->assertEquals(320.0, $existingWinter->promo_price_qar);
        $this->assertNull($existingWinter->price_label);
        $this->assertSame('320 QAR', $existingWinter->displayPriceLabel());
        $this->assertSame(['Paid ads'], $existingWinter->channels);

        // Verify aligned December Sales Plan prices, independent Makeup/Bridal offers (no shared quota links), and replacement offers
        $royalBridal = MonthlyOffer::where('title', 'Royal Bridal / Reception Complete')->firstOrFail();
        $this->assertEquals(800.0, $royalBridal->promo_price_qar);
        $this->assertSame('800 QAR', $royalBridal->price_label);
        $this->assertNull($royalBridal->quota_shared_with_offer_id);

        $nikah = MonthlyOffer::where('title', 'Signature Nikah Makeup & Bridal Hairstyle')->firstOrFail();
        $this->assertEquals(650.0, $nikah->promo_price_qar);
        $this->assertSame('650 QAR', $nikah->price_label);
        $this->assertNull($nikah->quota_shared_with_offer_id);

        $simpleMakeup = MonthlyOffer::where('title', 'Simple Makeup Finish')->firstOrFail();
        $this->assertNull($simpleMakeup->quota_shared_with_offer_id);

        $globalColor = MonthlyOffer::where('title', 'Global Hair Color & Gloss Refresh')->firstOrFail();
        $this->assertEquals(150.0, $globalColor->promo_price_qar);
        $this->assertSame('150–299 QAR', $globalColor->price_label);
        $this->assertSame(MonthlyOffer::FLYER_FIX_NEEDED, $globalColor->flyer_status);
        $this->assertStringContainsString('7613 2353', (string) $globalColor->flyer_audit_note);
        $this->assertStringContainsString('7713 2353', (string) $globalColor->flyer_audit_note);

        $homeSvc = MonthlyOffer::where('title', 'Home Service Beauty Packages')->firstOrFail();
        $this->assertEquals(250.0, $homeSvc->promo_price_qar);
        $this->assertSame('250 QAR', $homeSvc->price_label);
        $this->assertSame('home_service', $homeSvc->branch_scope);
        $this->assertSame(MonthlyOffer::FLYER_FIX_NEEDED, $homeSvc->flyer_status);

        $fiveFor99 = MonthlyOffer::where('title', '5 Services for 99 QAR')->firstOrFail();
        $this->assertSame(MonthlyOffer::CATEGORY_COMBO, $fiveFor99->category);
        $this->assertEquals(99.0, $fiveFor99->promo_price_qar);
        $this->assertSame('99 QAR', $fiveFor99->price_label);
        $this->assertSame(MonthlyOffer::FLYER_TO_DESIGN, $fiveFor99->flyer_status);
        $this->assertSame(1, $fiveFor99->videos_target);
        $this->assertSame(0, $fiveFor99->ad_creatives_target);

        $lashExt = MonthlyOffer::where('title', 'Eyelash Extensions')->firstOrFail();
        $this->assertSame(MonthlyOffer::CATEGORY_LASHES_NAILS, $lashExt->category);
        $this->assertEquals(150.0, $lashExt->promo_price_qar);
        $this->assertSame('150 / 199 QAR', $lashExt->price_label);
        $this->assertSame(MonthlyOffer::FLYER_READY, $lashExt->flyer_status);
        $this->assertSame(1, $lashExt->videos_target);
        $this->assertSame(0, $lashExt->ad_creatives_target);

        $facials = MonthlyOffer::where('title', 'Facials')->firstOrFail();
        $this->assertSame(MonthlyOffer::CATEGORY_SKIN, $facials->category);
        $this->assertEquals(40.0, $facials->promo_price_qar);
        $this->assertSame('40–150 QAR', $facials->price_label);
        $this->assertSame(MonthlyOffer::CHANNEL_STORIES_ONLY, $facials->channel_strategy);
        $this->assertSame(MonthlyOffer::FLYER_READY, $facials->flyer_status);
        $this->assertSame(0, $facials->videos_target);
        $this->assertSame(0, $facials->ad_creatives_target);

        // Old placeholder titles are gone
        foreach (['Hair Spa & Scalp Nourishment Ritual', 'Eyelash Lifting & Tint', 'Classic Manicure & Pedicure Polish Combo'] as $retiredTitle) {
            $this->assertDatabaseMissing('monthly_offers', ['title' => $retiredTitle]);
        }

        // Unpriced TBD offers receive 'Price TBD'
        foreach (['Luxury Services Offer', 'Full Body Wax', 'Hydra Facial', 'Nails Extension'] as $tbdTitle) {
            $tbdOffer = MonthlyOffer::where('title', $tbdTitle)->firstOrFail();
            $this->assertSame('Price TBD', $tbdOffer->price_label);
            $this->assertSame('Price TBD', $tbdOffer->displayPriceLabel());
        }

        // Critical graphic post audit notes are populated accurately
        $highlights = MonthlyOffer::where('title', 'Dimensional Highlights / Balayage Transformation')->firstOrFail();
        $this->assertSame(MonthlyOffer::FLYER_FIX_NEEDED, $highlights->flyer_status);
        $this->assertStringContainsString('7613 2353', (string) $highlights->flyer_audit_note);
        $this->assertStringContainsString('7713 2353', (string) $highlights->flyer_audit_note);
    }

    public function test_deleting_monthly_offers_is_strictly_admin_only_with_full_cleanup_and_ui_hiding(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $svc = Service::create(['name' => 'Bridal Trial', 'price' => 300, 'duration' => 90]);
        $freebiePkg = \App\Models\ServiceFreebiePackage::create([
            'name' => 'Bridal Freebie Tier',
            'anchor_service_id' => $svc->id,
            'price' => 299,
            'free_choices_count' => 1,
            'validity_days' => 7,
            'is_active' => true,
        ]);

        $flyerPath = 'offer-flyers/admin-delete-test.png';
        $publicGraphicPath = 'monthly-offers/graphics/admin-delete-test.png';
        Storage::disk('local')->put($flyerPath, 'fake-private-flyer');
        Storage::disk('public')->put($publicGraphicPath, 'fake-public-graphic');

        $parentOffer = MonthlyOffer::create([
            'title' => 'Parent Bridal Umbrella Offer',
            'offer_type' => MonthlyOffer::TYPE_SERVICE_FREEBIE,
            'category' => MonthlyOffer::CATEGORY_MAKEUP,
            'service_freebie_id' => $freebiePkg->id,
            'promo_price_qar' => 1100,
            'branch_scope' => 'all',
            'valid_from' => '2026-12-01',
            'valid_until' => '2026-12-31',
            'terms_and_conditions' => 'Advance booking required.',
            'dream_outcome' => 'Red-carpet bridal perfection.',
            'problem_solved' => 'Long-wear humid-proof finish.',
            'core_value_additions' => 'Full prep and styling.',
            'value_stack_bonuses' => 'Complimentary touch-up kit.',
            'conditional_guarantee' => 'All-night hold guarantee.',
            'transparent_pricing' => '1,100 QAR all-inclusive.',
            'capacity_scarcity' => '5 bridal slots per week.',
            'flyer_path' => $flyerPath,
            'flyer_name' => 'bridal-flyer.png',
            'flyer_mime' => 'image/png',
            'graphic_post_path' => $publicGraphicPath,
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);
        $parentOffer->serviceFreebiePackages()->sync([$freebiePkg->id => ['sort_order' => 0]]);
        $parentOffer->services()->sync([$svc->id]);

        $childOffer = MonthlyOffer::create([
            'title' => 'Child Bridal Tier Offer',
            'offer_type' => MonthlyOffer::TYPE_STANDALONE,
            'category' => MonthlyOffer::CATEGORY_MAKEUP,
            'promo_price_qar' => 650,
            'branch_scope' => 'all',
            'valid_from' => '2026-12-01',
            'valid_until' => '2026-12-31',
            'terms_and_conditions' => 'Advance booking required.',
            'dream_outcome' => 'Soft nikah elegance.',
            'problem_solved' => 'Natural glowing finish.',
            'core_value_additions' => 'Hair + makeup combo.',
            'value_stack_bonuses' => 'Free lashes.',
            'conditional_guarantee' => 'Satisfaction guaranteed.',
            'transparent_pricing' => '650 QAR.',
            'capacity_scarcity' => '10 slots per week.',
            'quota_shared_with_offer_id' => $parentOffer->id,
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);

        // Even when non-admin roles explicitly hold `services => 'edit'`, DELETE MUST return 403 (web & JSON)
        $nonAdminRoles = [
            $this->opsLead,
            $this->salesCoordinator,
            $this->marketing,
            $this->socialEditor,
            $this->salonManager,
            $this->chatAgent,
        ];

        foreach ($nonAdminRoles as $nonAdmin) {
            $perms = is_array($nonAdmin->permissions) ? $nonAdmin->permissions : [];
            $perms['services'] = 'edit';
            $nonAdmin->update(['permissions' => $perms]);

            $this->actingAs($nonAdmin)
                ->delete(route('offers.destroy', $parentOffer))
                ->assertStatus(403);

            $this->actingAs($nonAdmin)
                ->deleteJson(route('offers.destroy', $parentOffer))
                ->assertStatus(403);

            $this->assertDatabaseHas('monthly_offers', ['id' => $parentOffer->id]);
        }

        // Non-destructive actions remain intact for non-admin editors (e.g., Ops Lead updating Plan Board status)
        $this->actingAs($this->opsLead)
            ->patchJson(route('offers.plan.update', $parentOffer), ['workflow_status' => MonthlyOffer::WORKFLOW_LIVE])
            ->assertOk()
            ->assertJsonPath('ok', true);

        // UI Verification: Admin sees Delete controls in Card menu & Playbook drawer header
        $this->actingAs($this->admin)
            ->get(route('services.index', ['tab' => 'offers']))
            ->assertOk()
            ->assertSee('id="moDrawerDeleteBtn"', false)
            ->assertSee('id="moDrawerDeleteForm"', false)
            ->assertSee('action="' . route('offers.destroy', $parentOffer) . '"', false)
            ->assertSee('<span>Delete</span>', false);

        // UI Verification: Non-admin editor (Ops Lead with services=edit) sees Edit/Archive, ZERO Delete controls
        $this->actingAs($this->opsLead)
            ->get(route('services.index', ['tab' => 'offers']))
            ->assertOk()
            ->assertSee('Edit Offer')
            ->assertSee('id="moDrawerEditBtn"', false)
            ->assertDontSee('id="moDrawerDeleteBtn"', false)
            ->assertDontSee('id="moDrawerDeleteForm"', false)
            ->assertDontSee('action="' . route('offers.destroy', $parentOffer) . '"', false)
            ->assertDontSee('<span>Delete</span>', false);

        // UI Verification: Read-only viewer (reset Chat Agent to view-only) has NO empty `...` trigger rendered
        $agentPerms = User::defaultPermissionsForRole('agent');
        $this->chatAgent->update(['permissions' => $agentPerms]);
        $this->actingAs($this->chatAgent)
            ->get(route('offers.index'))
            ->assertOk()
            ->assertDontSee('class="mo-menu-trigger js-mo-menu-trigger"', false)
            ->assertDontSee('id="moDrawerDeleteBtn"', false);

        // Admin deletes parent offer -> record removed, both graphics cleaned up, pivot rows cleaned, child quota_shared nulled
        $this->actingAs($this->admin)
            ->delete(route('offers.destroy', $parentOffer))
            ->assertRedirect(route('services.index', ['tab' => 'offers']));

        $this->assertDatabaseMissing('monthly_offers', ['id' => $parentOffer->id]);
        $this->assertDatabaseMissing('monthly_offer_service_freebie_package', ['monthly_offer_id' => $parentOffer->id]);
        $this->assertDatabaseMissing('monthly_offer_service', ['monthly_offer_id' => $parentOffer->id]);
        Storage::disk('local')->assertMissing($flyerPath);
        Storage::disk('public')->assertMissing($publicGraphicPath);
        $this->assertNull($childOffer->fresh()->quota_shared_with_offer_id);

        // Admin JSON delete also returns clean 200 JSON
        $this->actingAs($this->admin)
            ->deleteJson(route('offers.destroy', $childOffer))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('deleted_id', $childOffer->id);

        $this->assertDatabaseMissing('monthly_offers', ['id' => $childOffer->id]);
    }

    public function test_video_and_ad_creative_statuses_audit_notes_validation_rbac_and_uniform_independent_metrics(): void
    {
        $this->artisan('offers:sync-december-plan', ['--year' => 2026])->assertSuccessful();

        $haircut = MonthlyOffer::where('title', 'Signature Haircut & Blowdry Setting + 1 Free Service')->firstOrFail();
        $completeBridal = MonthlyOffer::where('title', 'Complete Bridal Full Package (Prep + Wedding Day)')->firstOrFail();
        $royalBridal = MonthlyOffer::where('title', 'Royal Bridal / Reception Complete')->firstOrFail();
        $nikah = MonthlyOffer::where('title', 'Signature Nikah Makeup & Bridal Hairstyle')->firstOrFail();
        $simpleMakeup = MonthlyOffer::where('title', 'Simple Makeup Finish')->firstOrFail();
        $facials = MonthlyOffer::where('title', 'Facials')->firstOrFail();

        // Every Makeup/Bridal offer is completely independent (zero shared-quota links) with standard defaults
        foreach ([$completeBridal, $royalBridal, $nikah, $simpleMakeup] as $makeupOffer) {
            $this->assertNull($makeupOffer->quota_shared_with_offer_id);
            $this->assertSame(MonthlyOffer::VIDEO_TO_SHOOT, $makeupOffer->video_status);
            $this->assertSame(MonthlyOffer::AD_CREATIVE_TO_BUILD, $makeupOffer->ad_creative_status);
        }

        // Non-paid stories-only offer with 0 targets defaults cleanly to N/A
        $this->assertSame(MonthlyOffer::VIDEO_TO_SHOOT, $haircut->video_status);
        $this->assertSame(MonthlyOffer::AD_CREATIVE_TO_BUILD, $haircut->ad_creative_status);
        $this->assertSame(MonthlyOffer::VIDEO_NA, $facials->video_status);
        $this->assertSame(MonthlyOffer::AD_CREATIVE_NA, $facials->ad_creative_status);

        // 1. Authorized editors update video_status, video_audit_note, ad_creative_status, ad_creative_audit_note cleanly
        $this->actingAs($this->socialEditor)
            ->patchJson(route('offers.plan.update', $haircut), [
                'video_status' => MonthlyOffer::VIDEO_FIX_NEEDED,
                'video_audit_note' => 'Reshoot first 3 seconds with sharper salon lighting',
                'ad_creative_status' => MonthlyOffer::AD_CREATIVE_FIX_NEEDED,
                'ad_creative_audit_note' => 'Update CTA button to Book Now on WhatsApp',
                'videos_done' => 2,
                'ad_creatives_done' => 1,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('offer.video_status', 'fix_needed')
            ->assertJsonPath('offer.video_status_label', 'Fix Needed')
            ->assertJsonPath('offer.video_audit_note', 'Reshoot first 3 seconds with sharper salon lighting')
            ->assertJsonPath('offer.ad_creative_status', 'fix_needed')
            ->assertJsonPath('offer.ad_creative_status_label', 'Fix Needed')
            ->assertJsonPath('offer.ad_creative_audit_note', 'Update CTA button to Book Now on WhatsApp')
            ->assertJsonPath('offer.videos_done', 2)
            ->assertJsonPath('offer.ad_creatives_done', 1);

        $haircut->refresh();
        $this->assertSame('fix_needed', $haircut->video_status);
        $this->assertSame('Reshoot first 3 seconds with sharper salon lighting', $haircut->video_audit_note);
        $this->assertSame('fix_needed', $haircut->ad_creative_status);
        $this->assertSame('Update CTA button to Book Now on WhatsApp', $haircut->ad_creative_audit_note);

        // 2. Makeup offers (Complete Bridal, Simple Makeup Finish, Signature Nikah) update independently and count uniformly
        $this->actingAs($this->marketing)
            ->patchJson(route('offers.plan.update', $completeBridal), [
                'video_status' => MonthlyOffer::VIDEO_READY,
                'video_audit_note' => '   ',
                'ad_creative_status' => MonthlyOffer::AD_CREATIVE_READY,
                'ad_creative_audit_note' => '',
                'videos_done' => 3,
                'ad_creatives_done' => 4,
            ])
            ->assertOk()
            ->assertJsonPath('offer.video_status', 'ready')
            ->assertJsonPath('offer.video_audit_note', null)
            ->assertJsonPath('offer.ad_creative_status', 'ready')
            ->assertJsonPath('offer.ad_creative_audit_note', null);

        $this->actingAs($this->socialEditor)
            ->patchJson(route('offers.plan.update', $simpleMakeup), [
                'video_status' => MonthlyOffer::VIDEO_READY,
                'video_audit_note' => 'Soft glam reel finalized',
                'ad_creative_status' => MonthlyOffer::AD_CREATIVE_FIX_NEEDED,
                'ad_creative_audit_note' => 'Add 250 QAR price badge',
                'videos_done' => 1,
                'ad_creatives_done' => 2,
            ])
            ->assertOk()
            ->assertJsonPath('offer.video_status', 'ready')
            ->assertJsonPath('offer.video_audit_note', 'Soft glam reel finalized')
            ->assertJsonPath('offer.ad_creative_status', 'fix_needed')
            ->assertJsonPath('offer.videos_done', 1)
            ->assertJsonPath('offer.ad_creatives_done', 2);

        $this->actingAs($this->opsLead)
            ->patchJson(route('offers.plan.update', $nikah), [
                'video_status' => MonthlyOffer::VIDEO_FIX_NEEDED,
                'videos_done' => 2,
                'ad_creative_status' => MonthlyOffer::AD_CREATIVE_READY,
                'ad_creatives_done' => 1,
            ])
            ->assertOk()
            ->assertJsonPath('offer.video_status', 'fix_needed')
            ->assertJsonPath('offer.ad_creative_status', 'ready');

        // 3. Invalid enum values rejected with 422
        $this->actingAs($this->admin)
            ->patchJson(route('offers.plan.update', $haircut), ['video_status' => 'invalid_video_state'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['video_status']);

        $this->actingAs($this->admin)
            ->patchJson(route('offers.plan.update', $haircut), ['ad_creative_status' => 'to_shoot'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['ad_creative_status']);

        // 4. Unauthorized / read-only roles receive 403 Forbidden
        foreach ([$this->chatAgent, $this->salonManager, $this->salonStaff, $this->legalTeam] as $blocked) {
            $this->actingAs($blocked)
                ->patchJson(route('offers.plan.update', $simpleMakeup), [
                    'video_status' => MonthlyOffer::VIDEO_READY,
                    'video_audit_note' => 'Unauthorized edit',
                    'ad_creative_status' => MonthlyOffer::AD_CREATIVE_READY,
                    'ad_creative_audit_note' => 'Unauthorized ad edit',
                ])
                ->assertForbidden();
        }

        // 5. Uniform top summary metrics: ALL non-N/A offers (including Makeup/Bridal tiers) are counted uniformly; N/A excluded
        $facials->update(['videos_done' => 7, 'ad_creatives_done' => 8]);

        $allOffers = MonthlyOffer::all();
        $metrics = MonthlyOffer::computePlanMetrics($allOffers);

        $this->assertSame(2, $metrics['videos_ready']); // completeBridal + simpleMakeup
        $this->assertSame(2, $metrics['videos_fix_needed']); // haircut + nikah
        $this->assertSame(8, $metrics['videos_done']); // 2 (haircut) + 3 (completeBridal) + 1 (simpleMakeup) + 2 (nikah); facials (N/A) excluded
        $this->assertSame(2, $metrics['ad_creatives_ready']); // completeBridal + nikah
        $this->assertSame(2, $metrics['ad_creatives_fix_needed']); // haircut + simpleMakeup
        $this->assertSame(8, $metrics['ad_creatives_done']); // 1 (haircut) + 4 (completeBridal) + 2 (simpleMakeup) + 1 (nikah)
        $this->assertSame(
            $metrics['graphic_posts_fix_needed'] + $metrics['videos_fix_needed'] + $metrics['ad_creatives_fix_needed'],
            $metrics['asset_fixes_needed']
        );

        // Makeup category subset counts all 5 Makeup offers uniformly (5/5 applicable for both Vid and Ads)
        $makeupOffers = MonthlyOffer::where('category', MonthlyOffer::CATEGORY_MAKEUP)->get();
        $makeupMetrics = MonthlyOffer::computePlanMetrics($makeupOffers);
        $this->assertSame(5, $makeupMetrics['offers_in_plan']);
        $this->assertSame(5, $makeupMetrics['videos_applicable']);
        $this->assertSame(5, $makeupMetrics['ad_creatives_applicable']);

        // 6. Rendered Plan Board + Cards + Drawer + Modal expose independent controls on every Makeup row and ZERO Shared pills
        $this->actingAs($this->admin)
            ->get(route('services.index', ['tab' => 'offers', 'view' => 'plan']))
            ->assertOk()
            ->assertSee('data-field="video_status"', false)
            ->assertSee('data-field="ad_creative_status"', false)
            ->assertSee('data-note-field="video_audit_note"', false)
            ->assertSee('data-note-field="ad_creative_audit_note"', false)
            ->assertSee('aria-label="Video status for Simple Makeup Finish"', false)
            ->assertSee('aria-label="Ad Creative status for Simple Makeup Finish"', false)
            ->assertSee('aria-label="Video status for Signature Nikah Makeup &amp; Bridal Hairstyle"', false)
            ->assertSee('aria-label="Ad Creative status for Signature Nikah Makeup &amp; Bridal Hairstyle"', false)
            ->assertSee('id="moModalVideoStatus"', false)
            ->assertSee('id="moModalAdStatus"', false)
            ->assertSee('id="moDrawerVideoStatus"', false)
            ->assertSee('id="moDrawerAdStatus"', false)
            ->assertSee('Video Fix')
            ->assertSee('Ad Fix')
            ->assertDontSee('Shared &middot; Bridal &amp; Glam', false)
            ->assertDontSee('mo-shared-quota-pill', false);

        $this->actingAs($this->chatAgent)
            ->get(route('offers.index'))
            ->assertOk()
            ->assertDontSee('id="moDetailsAssetsSection"', false)
            ->assertDontSee('id="moAssetNotePopover"', false)
            ->assertDontSee('Video Fix')
            ->assertDontSee('Ad Fix');
    }
}
