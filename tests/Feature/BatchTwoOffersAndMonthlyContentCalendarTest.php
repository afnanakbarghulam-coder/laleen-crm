<?php

namespace Tests\Feature;

use App\Models\ContentPlanImport;
use App\Models\MonthlyOffer;
use App\Models\MonthlyReelItem;
use App\Models\MonthlyStoryDay;
use App\Models\MonthlyStorySlot;
use App\Models\User;
use App\Services\ContentPlanPdfParser;
use App\Support\ContentCalendarBrand;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class BatchTwoOffersAndMonthlyContentCalendarTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $editor;
    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::create(2026, 12, 27, 12, 0, 0, 'Asia/Qatar'));

        $this->admin = User::factory()->create([
            'name' => 'Afnan Admin',
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->editor = User::factory()->create([
            'name' => 'Maya Editor',
            'role' => 'social_media_editor',
            'permissions' => User::defaultPermissionsForRole('social_media_editor'),
            'is_active' => true,
        ]);

        $this->agent = User::factory()->create([
            'name' => 'Aya Agent',
            'role' => 'social_media_agent',
            'permissions' => User::defaultPermissionsForRole('social_media_agent'),
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function sampleOfferPillars(): array
    {
        return [
            'dream_outcome' => 'Silky mirror-gloss hair that resists Doha humidity.',
            'problem_solved' => 'Eliminates frizz and heat damage in one visit.',
            'core_value_additions' => 'Clarifying wash, keratin infusion, and silk blowout.',
            'value_stack_bonuses' => 'Complimentary scalp massage and trim.',
            'conditional_guarantee' => '7-Day Silk Finish Promise at both branches.',
            'transparent_pricing' => 'Fixed 299 QAR all-inclusive — no hidden surcharges.',
            'capacity_scarcity' => 'Limited to 25 slots per week across branches.',
        ];
    }

    private function makeRealPdfUpload(string $filename, string $bodyText): UploadedFile
    {
        $html = '<!DOCTYPE html><html><body style="font-family: DejaVu Sans, sans-serif; font-size: 10px;">'
            . '<pre style="white-space: pre-wrap; font-family: DejaVu Sans, sans-serif;">'
            . e($bodyText)
            . '</pre></body></html>';

        $pdfBytes = Pdf::loadHTML($html)->output();

        return UploadedFile::fake()->createWithContent($filename, $pdfBytes);
    }

    // =========================================================================
    // 1. SERVICE CATALOG -> OFFERS: NO PLAN BOARD, READINESS ALERTS, NO VIDEO TAB
    // =========================================================================

    public function test_offers_removes_plan_board_and_video_tab_while_evaluating_red_amber_and_clean_readiness(): void
    {
        $today = Carbon::now('Asia/Qatar');

        // Offer A: Completely ready (Graphic ready + Workflow live + T&Cs + 7/7 Pillars) => CLEAN ('ok')
        $cleanOffer = MonthlyOffer::create(array_merge([
            'title' => 'Clean Ready Silk Package',
            'offer_type' => MonthlyOffer::TYPE_STANDALONE,
            'category' => MonthlyOffer::CATEGORY_HAIR,
            'promo_price_qar' => 299,
            'branch_scope' => 'all',
            'valid_from' => $today->copy()->subDays(2)->toDateString(),
            'valid_until' => $today->copy()->addDays(15)->toDateString(),
            'terms_and_conditions' => 'Valid all week with advance booking.',
            'flyer_status' => MonthlyOffer::FLYER_READY,
            'workflow_status' => MonthlyOffer::WORKFLOW_LIVE,
            'is_active' => true,
            'created_by' => $this->admin->id,
        ], $this->sampleOfferPillars()));

        // Offer B: Exactly 1 item missing (Workflows = to_setup; Graphic, T&Cs, 7 Pillars all ready) => AMBER ('amber')
        $amberOffer = MonthlyOffer::create(array_merge([
            'title' => 'Amber One Missing Offer',
            'offer_type' => MonthlyOffer::TYPE_STANDALONE,
            'category' => MonthlyOffer::CATEGORY_HAIR,
            'promo_price_qar' => 199,
            'branch_scope' => 'old_airport',
            'valid_from' => $today->copy()->subDay()->toDateString(),
            'valid_until' => $today->copy()->addDays(12)->toDateString(),
            'terms_and_conditions' => 'Valid at Old Airport.',
            'flyer_status' => MonthlyOffer::FLYER_READY,
            'workflow_status' => MonthlyOffer::WORKFLOW_TO_SETUP,
            'is_active' => true,
            'created_by' => $this->admin->id,
        ], $this->sampleOfferPillars()));

        // Offer C: 2+ items missing (Graphic to_design + Workflow to_setup + missing pillar) => RED ('red')
        $partialPillars = $this->sampleOfferPillars();
        $partialPillars['capacity_scarcity'] = '';
        $redMultiOffer = MonthlyOffer::create(array_merge([
            'title' => 'Red Multi Missing Offer',
            'offer_type' => MonthlyOffer::TYPE_STANDALONE,
            'category' => MonthlyOffer::CATEGORY_SKIN,
            'promo_price_qar' => 249,
            'branch_scope' => 'al_wakrah',
            'valid_from' => $today->copy()->subDay()->toDateString(),
            'valid_until' => $today->copy()->addDays(10)->toDateString(),
            'terms_and_conditions' => '',
            'flyer_status' => MonthlyOffer::FLYER_TO_DESIGN,
            'workflow_status' => MonthlyOffer::WORKFLOW_TO_SETUP,
            'is_active' => true,
            'created_by' => $this->admin->id,
        ], $partialPillars));

        // Offer D: Only Graphic is missing, BUT Graphic is flagged 'fix_needed' => RED ('red')
        $redFixOffer = MonthlyOffer::create(array_merge([
            'title' => 'Red Graphic Fix Offer',
            'offer_type' => MonthlyOffer::TYPE_STANDALONE,
            'category' => MonthlyOffer::CATEGORY_MAKEUP,
            'promo_price_qar' => 399,
            'branch_scope' => 'all',
            'valid_from' => $today->copy()->subDay()->toDateString(),
            'valid_until' => $today->copy()->addDays(10)->toDateString(),
            'terms_and_conditions' => 'Advance booking required.',
            'flyer_status' => MonthlyOffer::FLYER_FIX_NEEDED,
            'flyer_audit_note' => 'Update Al Wakrah phone number',
            'workflow_status' => MonthlyOffer::WORKFLOW_LIVE,
            'is_active' => true,
            'created_by' => $this->admin->id,
        ], $this->sampleOfferPillars()));

        // Offer E: Archived incomplete offer => NOT flagged ('ok', applicable = false)
        $archivedOffer = MonthlyOffer::create(array_merge([
            'title' => 'Archived Incomplete Offer',
            'offer_type' => MonthlyOffer::TYPE_STANDALONE,
            'category' => MonthlyOffer::CATEGORY_HAIR,
            'promo_price_qar' => 99,
            'branch_scope' => 'all',
            'valid_from' => $today->copy()->subDays(20)->toDateString(),
            'valid_until' => $today->copy()->addDays(5)->toDateString(),
            'terms_and_conditions' => '',
            'flyer_status' => MonthlyOffer::FLYER_TO_DESIGN,
            'workflow_status' => MonthlyOffer::WORKFLOW_TO_SETUP,
            'is_active' => false,
            'created_by' => $this->admin->id,
        ], $this->sampleOfferPillars()));

        // Verify readinessSummary() unit outcomes
        $cleanR = $cleanOffer->readinessSummary($today);
        $this->assertSame('ok', $cleanR['level']);
        $this->assertFalse($cleanR['needs_update']);
        $this->assertSame([], $cleanR['missing_items']);

        $amberR = $amberOffer->readinessSummary($today);
        $this->assertSame('amber', $amberR['level']);
        $this->assertTrue($amberR['needs_update']);
        $this->assertSame(['Workflows'], $amberR['missing_items']);
        $this->assertSame('Needs update: Workflows', $amberR['summary_text']);

        $redMultiR = $redMultiOffer->readinessSummary($today);
        $this->assertSame('red', $redMultiR['level']);
        $this->assertTrue($redMultiR['needs_update']);
        $this->assertSame(['Graphic Post', 'Workflows', 'T&Cs', '7 Pillars'], $redMultiR['missing_items']);
        $this->assertSame('Needs update: Graphic Post, Workflows, T&Cs, 7 Pillars', $redMultiR['summary_text']);

        $redFixR = $redFixOffer->readinessSummary($today);
        $this->assertSame('red', $redFixR['level']);
        $this->assertTrue($redFixR['graphic_fix_needed']);
        $this->assertSame(['Graphic Post'], $redFixR['missing_items']);

        $archivedR = $archivedOffer->readinessSummary($today);
        $this->assertFalse($archivedR['applicable']);
        $this->assertSame('ok', $archivedR['level']);

        // Verify rendered UI on Services -> Offers (even with ?view=plan)
        $resp = $this->actingAs($this->admin)
            ->get(route('services.index', ['tab' => 'offers', 'view' => 'plan']))
            ->assertOk();

        // Plan Board completely removed
        $resp->assertDontSee('id="moViewToggle"', false)
            ->assertDontSee('id="moPlanBoardWrap"', false)
            ->assertDontSee('id="moPlanMetricsStrip"', false)
            ->assertDontSee('Offers in Plan')
            ->assertDontSee('Plan Board');

        // Sales Playbook Video tab & empty state removed; 7 Pillars, T&Cs, WhatsApp, Graphic preserved
        $resp->assertDontSee('data-drawer-tab="video"', false)
            ->assertDontSee('data-drawer-pane="video"', false)
            ->assertDontSee('No video shooting script added yet')
            ->assertSee('data-drawer-tab="pillars"', false)
            ->assertSee('data-drawer-tab="terms"', false)
            ->assertSee('data-drawer-tab="whatsapp"', false)
            ->assertSee('data-drawer-tab="graphic"', false);

        // Main cards intact with Red/Amber outlines, missing-item strips, toolbar badge, and Drawer Production Assets
        $resp->assertSee('Clean Ready Silk Package')
            ->assertSee('Amber One Missing Offer')
            ->assertSee('Red Multi Missing Offer')
            ->assertSee('Red Graphic Fix Offer')
            ->assertSee('is-readiness-amber', false)
            ->assertSee('is-readiness-red', false)
            ->assertSee('Needs update: Workflows')
            ->assertSee('Needs update: Graphic Post, Workflows, T&amp;Cs, 7 Pillars', false)
            ->assertSee('3 offers need updates')
            ->assertSee('Copy WhatsApp')
            ->assertSee('Playbook &rarr;', false)
            ->assertSee('id="moDrawerWorkflowStatus"', false)
            ->assertSee('id="moDrawerVideoStatus"', false)
            ->assertSee('id="moDrawerAdStatus"', false);
    }

    // =========================================================================
    // 2. MARKETING -> CONTENT HUB CLEANUP & RENAME TO MONTHLY CONTENT CALENDAR
    // =========================================================================

    public function test_content_hub_removes_asset_management_and_graphic_posts_and_renames_to_monthly_content_calendar(): void
    {
        // Seed 1 item per brand to verify live dual-brand progress on Content Hub
        $salonDay = MonthlyStoryDay::create([
            'brand' => ContentCalendarBrand::SALON,
            'day_number' => 1,
            'scheduled_date' => '2026-12-27',
            'theme' => 'Hair Treatment',
        ]);
        MonthlyStorySlot::create([
            'monthly_story_day_id' => $salonDay->id,
            'brand' => ContentCalendarBrand::SALON,
            'scheduled_date' => '2026-12-27',
            'slot_number' => 1,
            'status' => MonthlyStorySlot::STATUS_PUBLISHED,
        ]);
        MonthlyReelItem::create([
            'brand' => ContentCalendarBrand::SALON,
            'day_number' => 1,
            'scheduled_date' => '2026-12-27',
            'service_or_topic' => 'Caramel Lob Reveal',
            'status' => MonthlyReelItem::STATUS_PUBLISHED,
        ]);

        $ritualsDay = MonthlyStoryDay::create([
            'brand' => ContentCalendarBrand::RITUALS,
            'day_number' => 1,
            'scheduled_date' => '2026-12-28',
            'phase' => 'Phase 1: Pre-Launch Warm-Up & Waitlist',
            'theme' => 'Waitlist Teaser',
        ]);
        MonthlyStorySlot::create([
            'monthly_story_day_id' => $ritualsDay->id,
            'brand' => ContentCalendarBrand::RITUALS,
            'scheduled_date' => '2026-12-28',
            'slot_number' => 1,
            'status' => MonthlyStorySlot::STATUS_PENDING,
        ]);

        $resp = $this->actingAs($this->admin)
            ->get(route('kpi.social-media.index', ['month' => '2026-12']))
            ->assertOk();

        $resp->assertSee('Monthly Content Calendar')
            ->assertSee('Manage 30-day Reels and Story schedules for Laleen Beauty Salon and Laleen Rituals.')
            ->assertSee('Laleen Beauty Salon')
            ->assertSee('Laleen Rituals')
            ->assertDontSee('Weekly Content Calendar')
            ->assertDontSee('Graphic Posts')
            ->assertDontSee('Asset Management')
            ->assertDontSee('Manage weekly schedules, graphic posts, and Drive assets.');

        // Monthly Content Calendar landing route renders clean brand switcher + 3 tabs
        $calResp = $this->actingAs($this->admin)
            ->get(route('kpi.content-calendar.index', ['month' => '2026-12']))
            ->assertOk();

        $calResp->assertSee('Monthly Content Calendar')
            ->assertDontSee('Weekly Content Calendar')
            ->assertSee('Laleen Beauty Salon')
            ->assertSee('Laleen Rituals')
            ->assertSee('Month Calendar')
            ->assertSee('Stories Plan (30 Days)')
            ->assertSee('Reels Plan (30 Days)')
            ->assertDontSee('+ Upload Plan PDF')
            ->assertDontSee('mccOpenPdfModalBtn')
            ->assertSee('Add Item')
            ->assertSee('View KPIs');
    }

    public function test_pdf_upload_is_tab_scoped_and_admin_only_delete_plan_strictly_isolates_brand_type_and_range(): void
    {
        // Seed Salon Stories (Dec + Jan), Salon Reels (Dec), Rituals Stories (Dec), and Rituals Reels (Dec)
        $salonDecDay = MonthlyStoryDay::create([
            'brand' => ContentCalendarBrand::SALON,
            'day_number' => 1,
            'scheduled_date' => '2026-12-25',
            'theme' => 'Salon Dec Hair',
        ]);
        MonthlyStorySlot::create([
            'monthly_story_day_id' => $salonDecDay->id,
            'brand' => ContentCalendarBrand::SALON,
            'scheduled_date' => '2026-12-25',
            'slot_number' => 1,
            'on_screen_copy' => 'Salon Dec Slot 1',
            'status' => MonthlyStorySlot::STATUS_PENDING,
        ]);

        $salonJanDay = MonthlyStoryDay::create([
            'brand' => ContentCalendarBrand::SALON,
            'day_number' => 10,
            'scheduled_date' => '2027-01-03',
            'theme' => 'Salon Jan Glow',
        ]);
        MonthlyStorySlot::create([
            'monthly_story_day_id' => $salonJanDay->id,
            'brand' => ContentCalendarBrand::SALON,
            'scheduled_date' => '2027-01-03',
            'slot_number' => 1,
            'on_screen_copy' => 'Salon Jan Slot 1',
            'status' => MonthlyStorySlot::STATUS_PENDING,
        ]);

        MonthlyReelItem::create([
            'brand' => ContentCalendarBrand::SALON,
            'day_number' => 1,
            'scheduled_date' => '2026-12-25',
            'pillar' => 'Transformation',
            'service_or_topic' => 'Caramel Lob',
            'status' => MonthlyReelItem::STATUS_PENDING,
        ]);

        $ritualsDecDay = MonthlyStoryDay::create([
            'brand' => ContentCalendarBrand::RITUALS,
            'day_number' => 1,
            'scheduled_date' => '2026-12-28',
            'theme' => 'Harsh Shampoo Detox',
        ]);
        MonthlyStorySlot::create([
            'monthly_story_day_id' => $ritualsDecDay->id,
            'brand' => ContentCalendarBrand::RITUALS,
            'scheduled_date' => '2026-12-28',
            'slot_number' => 1,
            'on_screen_copy' => 'Rituals Dec Slot 1',
            'status' => MonthlyStorySlot::STATUS_PENDING,
        ]);

        MonthlyReelItem::create([
            'brand' => ContentCalendarBrand::RITUALS,
            'day_number' => 1,
            'scheduled_date' => '2026-12-28',
            'pillar' => 'Origin',
            'service_or_topic' => 'Hunza Oil Intro',
            'status' => MonthlyReelItem::STATUS_PENDING,
        ]);

        // Non-admin Social Media Editor with full operations edit permission:
        //   - Does NOT see top header "+ Upload Plan PDF"
        //   - Sees inline "Upload / Update PDF" inside Stories & Reels tabs
        //   - Does NOT see "Delete Plan" button and gets strict 403 on DELETE endpoint
        $editor = User::factory()->create([
            'name' => 'Editor User',
            'email' => 'editor.delete.guard@laleen.qa',
            'role' => 'social_media_editor',
            'is_active' => true,
            'permissions' => ['operations' => 'edit', 'kpis' => 'view'],
        ]);

        $this->actingAs($editor)
            ->get(route('kpi.content-calendar.index', ['brand' => ContentCalendarBrand::SALON, 'month' => '2026-12', 'tab' => 'stories']))
            ->assertOk()
            ->assertDontSee('+ Upload Plan PDF')
            ->assertSee('Upload / Update PDF')
            ->assertDontSee('Delete Plan')
            ->assertDontSee('mccDeletePlanModal');

        $this->actingAs($editor)
            ->deleteJson(route('kpi.content-calendar.monthly.plan.destroy'), [
                'brand' => ContentCalendarBrand::SALON,
                'plan_type' => ContentCalendarBrand::PLAN_STORIES,
                'month' => '2026-12',
            ])
            ->assertForbidden();

        // Admin sees inline "Upload / Update PDF" AND "Delete Plan" on populated Stories & Reels tabs (and NO header button)
        $this->actingAs($this->admin)
            ->get(route('kpi.content-calendar.index', ['brand' => ContentCalendarBrand::SALON, 'month' => '2026-12', 'tab' => 'stories']))
            ->assertOk()
            ->assertDontSee('+ Upload Plan PDF')
            ->assertSee('Upload / Update PDF')
            ->assertSee('Delete Plan');

        $this->actingAs($this->admin)
            ->get(route('kpi.content-calendar.index', ['brand' => ContentCalendarBrand::SALON, 'month' => '2026-12', 'tab' => 'reels']))
            ->assertOk()
            ->assertDontSee('+ Upload Plan PDF')
            ->assertSee('Upload / Update PDF')
            ->assertSee('Delete Plan');

        // 1. Admin deletes Salon Stories for Dec 2026 ONLY -> Jan Salon Stories, Salon Reels, and all Rituals data remain intact
        $this->actingAs($this->admin)
            ->deleteJson(route('kpi.content-calendar.monthly.plan.destroy'), [
                'brand' => ContentCalendarBrand::SALON,
                'plan_type' => ContentCalendarBrand::PLAN_STORIES,
                'month' => '2026-12',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('deleted_days', 1)
            ->assertJsonPath('deleted_items', 1);

        $this->assertSame(1, MonthlyStoryDay::where('brand', ContentCalendarBrand::SALON)->count());
        $this->assertSame('2027-01-03', MonthlyStoryDay::where('brand', ContentCalendarBrand::SALON)->first()->dateString());
        $this->assertSame(1, MonthlyReelItem::where('brand', ContentCalendarBrand::SALON)->count());
        $this->assertSame(1, MonthlyStoryDay::where('brand', ContentCalendarBrand::RITUALS)->count());
        $this->assertSame(1, MonthlyReelItem::where('brand', ContentCalendarBrand::RITUALS)->count());

        // 2. Admin deletes Salon Reels for Dec 2026 -> Rituals Reels & Stories stay untouched, Salon Reels tab drops back to empty state
        $this->actingAs($this->admin)
            ->deleteJson(route('kpi.content-calendar.monthly.plan.destroy'), [
                'brand' => ContentCalendarBrand::SALON,
                'plan_type' => ContentCalendarBrand::PLAN_REELS,
                'date_from' => '2026-12-25',
                'date_to' => '2026-12-28',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('deleted_items', 1);

        $this->assertSame(0, MonthlyReelItem::where('brand', ContentCalendarBrand::SALON)->count());
        $this->assertSame(1, MonthlyReelItem::where('brand', ContentCalendarBrand::RITUALS)->count());
        $this->assertSame(1, MonthlyStoryDay::where('brand', ContentCalendarBrand::RITUALS)->count());

        // Salon Reels tab now renders the clean empty state with preset Upload button + Add Manually
        $this->actingAs($this->admin)
            ->get(route('kpi.content-calendar.index', ['brand' => ContentCalendarBrand::SALON, 'month' => '2026-12', 'tab' => 'reels']))
            ->assertOk()
            ->assertSee('No 30-Day Reels Plan for Laleen Beauty Salon yet')
            ->assertSee('Upload Laleen Beauty Salon Reels PDF')
            ->assertSee('Add Reel Manually');
    }

    // =========================================================================
    // 3. PDF PARSER & MULTI-BRAND CALENDAR SYNC (ALL 4 FORMATS + DEDUP + MERGE)
    // =========================================================================

    public function test_parser_and_upload_flow_import_salon_five_story_plan_with_dec_to_jan_rollover(): void
    {
        $salonStoryText = <<<'TXT'
Laleen Beauty Salon — 30-Day 5-Story Plan (Doha — Old Airport & Al Wakrah) — 2026

Day 1 (23 Dec) - Hair Treatment (Paid Ad Hero) Stack: 1A 2A 3A 4A 5A DM: HAIR
S1 11:30 AM 1A Footage: Steam treatment close-up in Old Airport Copy: Doha humidity frizz? Watch this 60-minute glass-hair reset.
S2 3:00 PM 2A Footage: Comb glide before and after Copy: Zero harsh chemicals — silky mirror shine for 12 weeks.
S3 6:30 PM 3A Verified 5★ Review: "Best hair treatment in Doha, my hair stayed smooth for 3 months!" - Sara M.
S4 9:30 PM 4A Copy: 299 QAR Keratin Glass-Hair Offer + Free Trim. Offer: Only 8 slots left this week — DM HAIR
S5 10:30 PM 5A Copy: Which branch is closer to you? Engagement Sticker: Poll: Old Airport / Al Wakrah

Day 9 (31 Dec) - New Year Glow Blowout Stack: 1B 2B 3B 4B 5B DM: GLOW
S1 11:30 AM 1B Footage: Ring light blowout waves Copy: Ring in the New Year with effortless volume.
S2 3:00 PM 2B Footage: Stylist brushing bouncy curls Copy: Last-minute NYE chairs open today.
S3 6:30 PM 3B Verified 5★ Review: "My blowout lasted 4 full days!" - Mariam A.
S4 9:30 PM 4B Copy: 149 QAR Luxury Wash & Blowout. Offer: DM GLOW to claim today's slot.
S5 10:30 PM 5B Copy: Ready for NYE glam? Engagement Sticker: Slider: 100% Ready

Day 10 (1 Jan) - January Fresh Hair Reset Stack: 1C 2C 3C 4C 5C DM: FRESH
S1 11:30 AM 1C Footage: Fresh scalp detox ritual Copy: Start January with healthy, glossy hair.
S2 3:00 PM 2C Footage: Argan mask application Copy: Deep hydration for winter weather.
S3 6:30 PM 3C Verified 5★ Review: "Felt like a luxury spa morning!" - Noor K.
S4 9:30 PM 4C Copy: 199 QAR Scalp Detox + Gloss. Offer: DM FRESH for Al Wakrah or Old Airport.
S5 10:30 PM 5C Copy: What is your #1 hair goal for 2027? Engagement Sticker: Question Box
TXT;

        $pdfUpload = $this->makeRealPdfUpload('Salon_30Day_5Story_Plan.pdf', $salonStoryText);

        // Step 1: Analyze PDF (auto-detects Salon + Stories + 2026->2027 rollover)
        $analyzeResp = $this->actingAs($this->editor)
            ->post(route('kpi.content-calendar.pdf.analyze'), [
                'plan_pdf' => $pdfUpload,
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('brand', ContentCalendarBrand::SALON)
            ->assertJsonPath('plan_type', ContentCalendarBrand::PLAN_STORIES)
            ->assertJsonPath('days_count', 3)
            ->assertJsonPath('items_count', 15)
            ->assertJsonPath('date_range_start', '2026-12-23')
            ->assertJsonPath('date_range_end', '2027-01-01');

        $token = $analyzeResp->json('preview_token');
        $this->assertNotEmpty($token);

        // Step 2: Apply to Calendar
        $this->actingAs($this->editor)
            ->postJson(route('kpi.content-calendar.pdf.import'), [
                'preview_token' => $token,
                'import_mode' => 'merge',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('days_imported', 3)
            ->assertJsonPath('items_imported', 15);

        // Verify DB persistence including Dec -> Jan year rollover and all 5 slots
        $day1 = MonthlyStoryDay::with('slots')
            ->where('brand', ContentCalendarBrand::SALON)
            ->where('scheduled_date', '2026-12-23')
            ->firstOrFail();

        $this->assertSame(1, $day1->day_number);
        $this->assertSame('1A 2A 3A 4A 5A', $day1->stack_code);
        $this->assertSame('HAIR', $day1->dm_keyword);
        $this->assertCount(5, $day1->slots);
        $this->assertSame('11:30 AM', $day1->slots[0]->scheduled_time);
        $this->assertSame('1A', $day1->slots[0]->template_code);
        $this->assertStringContainsString('Best hair treatment in Doha', (string) $day1->slots[2]->review_or_proof);
        $this->assertStringContainsString('Poll: Old Airport / Al Wakrah', (string) $day1->slots[4]->sticker_or_cta);

        $day10 = MonthlyStoryDay::where('brand', ContentCalendarBrand::SALON)
            ->where('scheduled_date', '2027-01-01')
            ->firstOrFail();
        $this->assertSame(10, $day10->day_number);
        $this->assertSame(5, $day10->slots()->count());

        // Verify ContentPlanImport audit record logged
        $this->assertDatabaseHas('content_plan_imports', [
            'brand' => ContentCalendarBrand::SALON,
            'plan_type' => ContentCalendarBrand::PLAN_STORIES,
            'original_filename' => 'Salon_30Day_5Story_Plan.pdf',
            'date_range_start' => '2026-12-23',
            'date_range_end' => '2027-01-01',
            'days_imported' => 3,
            'items_imported' => 15,
            'uploaded_by' => $this->editor->id,
        ]);

        // Step 3: Mark Day 1 S1 as published, then re-upload updated copy in MERGE mode -> published checkmark MUST persist!
        $slot1 = $day1->slots->firstWhere('slot_number', 1);
        $this->actingAs($this->editor)
            ->patchJson(route('kpi.content-calendar.monthly.stories.update', $slot1), [
                'status' => MonthlyStorySlot::STATUS_PUBLISHED,
            ])
            ->assertOk()
            ->assertJsonPath('slot.status', 'published');

        $updatedText = str_replace(
            'Watch this 60-minute glass-hair reset.',
            'Watch this UPDATED 60-minute luxury silk reset.',
            $salonStoryText
        ) . "\n\nDay 11 (2 Jan) - Scalp Spa Special Stack: 1D 2D 3D 4D 5D DM: SPA\n"
          . "S1 11:30 AM 1D Footage: Spa steam mist Copy: Relaxing Japanese head spa in Doha.\n";

        $pdfReupload = $this->makeRealPdfUpload('Salon_30Day_5Story_v2.pdf', $updatedText);
        $this->actingAs($this->editor)
            ->post(route('kpi.content-calendar.pdf.import'), [
                'plan_pdf' => $pdfReupload,
                'import_mode' => 'merge',
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('days_imported', 4);

        $slot1->refresh();
        $this->assertSame(MonthlyStorySlot::STATUS_PUBLISHED, $slot1->status);
        $this->assertNotNull($slot1->published_at);
        $this->assertStringContainsString('UPDATED 60-minute luxury silk reset', (string) $slot1->on_screen_copy);
        $this->assertDatabaseHas('monthly_story_days', [
            'brand' => ContentCalendarBrand::SALON,
            'scheduled_date' => '2027-01-02',
        ]);
    }

    public function test_parser_and_upload_flow_import_salon_reels_with_part4_cover_lockups(): void
    {
        $salonReelsText = <<<'TXT'
Laleen Beauty Salon — 30-Day Reels Posting Plan (Dec 2026 – Jan 2027)

D1 Fri, 25 Dec | Transformation | Caramel Lob Balayage
V: Close-up silk waves flipping under salon ring light at Old Airport
T: Ready for Doha's glossiest caramel lob?
Asset: D01_Caramel_Lob_Final.mp4
Branch: Old Airport & Al Wakrah
Caption: Soft caramel dimensions with zero brassiness and mirror shine. Book your transformation today! #LaleenBeautySalon #DohaHair #QatarSalons
DM CTA: Comment CARAMEL to get our booking link

D2 Sat, 26 Dec | Paid Ad Hero | Glass-Hair Keratin Reset
V: Split-screen frizzy before vs glossy comb-glide after
T: Humidity proof hair in 60 minutes
Asset: D02_Keratin_Hero.mp4
Branch: Both Branches
Caption: Say goodbye to frizz with our 299 QAR Glass-Hair Keratin package. #GlassHairDoha #LaleenBeautySalon
DM CTA: DM HAIR to lock 299 QAR slot

D3 Sun, 27 Dec | Behind The Scenes | Bridal Glam Prep
V: Makeup artist blending soft rose-gold eyeshadow on bride
T: POV: Getting ready at Laleen Bridal Suite
Asset: D03_Bridal_POV.mp4
Branch: Al Wakrah
Caption: Timeless luxury bridal glam tailored to your features. #DohaBridal #AlWakrahSalon
DM CTA: DM BRIDAL for trial dates

D4 Mon, 28 Dec | Education | 3 Scalp Detox Signs
V: Stylist pointing out dry winter scalp build-up
T: 3 signs your scalp needs a winter reset
Asset: D04_Scalp_Tips.mp4
Branch: Old Airport
Caption: Healthy shine starts at the root. Save this checklist for your next visit! #ScalpCareQatar #LaleenBeautySalon
DM CTA: DM SCALP to reserve

Part 4: Locked Cover Schedule
D1 25 Dec Close-up caramel gloss waves in warm lighting TRANSFORMATION / Caramel Lob
D2 26 Dec Split-screen frizz to mirror-shine frame PAID AD HERO / Glass Hair 299
D3 27 Dec Soft bridal glam portrait in studio lighting BRIDAL GLAM / Luxury Suite
D4 28 Dec Stylist smiling with scalp detox serum EDUCATION / Scalp Reset
TXT;

        $pdfUpload = $this->makeRealPdfUpload('Salon_Reels_Plan_Dec2026.pdf', $salonReelsText);

        $analyze = $this->actingAs($this->editor)
            ->post(route('kpi.content-calendar.pdf.analyze'), [
                'plan_pdf' => $pdfUpload,
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('brand', ContentCalendarBrand::SALON)
            ->assertJsonPath('plan_type', ContentCalendarBrand::PLAN_REELS)
            ->assertJsonPath('days_count', 4)
            ->assertJsonPath('items_count', 4);

        $this->actingAs($this->editor)
            ->postJson(route('kpi.content-calendar.pdf.import'), [
                'preview_token' => $analyze->json('preview_token'),
                'import_mode' => 'merge',
            ])
            ->assertOk()
            ->assertJsonPath('items_imported', 4);

        $reel1 = MonthlyReelItem::where('brand', ContentCalendarBrand::SALON)
            ->where('scheduled_date', '2026-12-25')
            ->firstOrFail();

        $this->assertSame(1, $reel1->day_number);
        $this->assertSame('Transformation', $reel1->pillar);
        $this->assertSame('Caramel Lob Balayage', $reel1->service_or_topic);
        $this->assertStringContainsString('ring light', (string) $reel1->hook_visual);
        $this->assertStringContainsString('glossiest caramel lob', (string) $reel1->hook_text);
        $this->assertSame('D01_Caramel_Lob_Final.mp4', $reel1->asset_filename);
        $this->assertSame('Old Airport & Al Wakrah', $reel1->branch_scope);
        $this->assertStringContainsString('#LaleenBeautySalon', (string) $reel1->hashtags);
        $this->assertStringContainsString('Comment CARAMEL', (string) $reel1->dm_cta);
        $this->assertSame('TRANSFORMATION', $reel1->cover_lockup_category);
        $this->assertSame('Caramel Lob', $reel1->cover_lockup_title);
        $this->assertStringContainsString('caramel gloss waves', (string) $reel1->cover_image_notes);

        // Verify strict brand isolation: Laleen Rituals Reels tab is STILL completely empty and shows direct CTA!
        $ritualsReelsPage = $this->actingAs($this->admin)
            ->get(route('kpi.content-calendar.index', [
                'brand' => ContentCalendarBrand::RITUALS,
                'month' => '2026-12',
                'tab' => 'reels',
            ]))
            ->assertOk();

        $ritualsReelsPage->assertSee('No 30-Day Reels Plan for Laleen Rituals yet')
            ->assertSee('Upload Laleen Rituals Reels PDF')
            ->assertDontSee('Caramel Lob Balayage');
    }

    public function test_parser_deduplicates_repeated_day_blocks_in_laleen_rituals_four_story_plan_and_isolates_brands(): void
    {
        $lines = [
            'Laleen Rituals — Pakistan E-Commerce 30-Day 4-Story Plan (PKT) — 2026',
            '',
            'Phase 1: Pre-Launch Warm-Up & Waitlist (Days 1-14)',
        ];

        $cursor = Carbon::create(2026, 12, 28);
        for ($d = 1; $d <= 30; $d++) {
            if ($d === 15) {
                $lines[] = '';
                $lines[] = 'Phase 2: Official Launch & Sales Push (Days 15-30)';
            }
            $dateStr = $cursor->format('j M');
            $lines[] = "Day {$d} ({$dateStr}) - Rituals Day {$d} Theme";
            $lines[] = "Story 1 (11:00 AM PKT) - 1Q (16s Paced): Clean first-occurrence morning teaser for Day {$d}.";
            $lines[] = "Story 2 (2:30 PM PKT) - 2B (12s Macro): Close-up botanical hair oil texture for Day {$d}.";
            $lines[] = "Story 3 (6:00 PM PKT) - 3A (15s Proof): Founder formulation note & lab testing for Day {$d}.";
            $lines[] = "Story 4 (9:30 PM PKT) - 4C (10s CTA): Reserve your founder bottle today. Sticker: Tap Link Sticker — Join Waitlist";
            $lines[] = '';
            $cursor->addDay();
        }

        // Append duplicate Days 8-30 section later in the PDF (23 duplicate blocks!)
        $lines[] = '--- REPEATED APPENDIX SECTION ---';
        $dupCursor = Carbon::create(2027, 1, 4);
        for ($d = 8; $d <= 30; $d++) {
            $dateStr = $dupCursor->format('j M');
            $lines[] = "Day {$d} ({$dateStr}) - DUPLICATE CORRUPTED DAY {$d}";
            $lines[] = "Story 1 (11:00 AM PKT) - 9Z: Duplicate block that MUST be ignored.";
            $dupCursor->addDay();
        }

        $parser = app(ContentPlanPdfParser::class);
        $parsed = $parser->parseText(implode("\n", $lines));

        $this->assertSame(ContentCalendarBrand::RITUALS, $parsed['brand']);
        $this->assertSame(ContentCalendarBrand::PLAN_STORIES, $parsed['plan_type']);
        $this->assertSame(30, $parsed['days_count']);
        $this->assertSame(120, $parsed['items_count']); // 30 days x 4 stories
        $this->assertSame(23, $parsed['duplicates_skipped']);
        $this->assertSame('2026-12-28', $parsed['date_range_start']);
        $this->assertSame('2027-01-26', $parsed['date_range_end']);
        $this->assertContains('Skipped 23 duplicate day blocks found later in PDF', $parsed['notes']);

        // Verify first clean occurrence was preserved for Day 8 & Day 15 (NOT duplicate)
        $day8 = collect($parsed['days'])->firstWhere('day_number', 8);
        $this->assertSame('2027-01-04', $day8['scheduled_date']);
        $this->assertSame('Rituals Day 8 Theme', $day8['theme']);
        $this->assertStringContainsString('Phase 1', (string) $day8['phase']);
        $this->assertSame('1Q (16s Paced)', $day8['slots'][0]['template_code']);
        $this->assertStringContainsString('Clean first-occurrence morning teaser for Day 8', (string) $day8['slots'][0]['on_screen_copy']);
        $this->assertStringContainsString('Tap Link Sticker', (string) $day8['slots'][3]['sticker_or_cta']);

        $day15 = collect($parsed['days'])->firstWhere('day_number', 15);
        $this->assertStringContainsString('Phase 2', (string) $day15['phase']);

        // Also test future-ready Format 4: Laleen Rituals Reels Plan
        $ritualsReelsText = <<<'TXT'
Laleen Rituals — Pakistan E-Commerce 30-Day Reels Plan (PKT) — 2027

Day 1 (15 Jan) | Launch Hero | Botanical Hair Elixir Reveal
V: Amber dropper pouring golden oil in sunlight
T: Pakistan's luxury scalp ritual is finally live
Asset: LR_D01_Launch.mp4
Caption: Crafted for glossy, stronger roots — order now nationwide across Pakistan. #LaleenRituals #PakistanBeauty
DM CTA: Tap shop link in bio
TXT;

        $parsedRitualsReels = $parser->parseText($ritualsReelsText);
        $this->assertSame(ContentCalendarBrand::RITUALS, $parsedRitualsReels['brand']);
        $this->assertSame(ContentCalendarBrand::PLAN_REELS, $parsedRitualsReels['plan_type']);
        $this->assertSame(1, $parsedRitualsReels['items_count']);
        $this->assertSame('2027-01-15', $parsedRitualsReels['reels'][0]['scheduled_date']);
        $this->assertSame('Botanical Hair Elixir Reveal', $parsedRitualsReels['reels'][0]['service_or_topic']);
        $this->assertSame('Pakistan E-Commerce', $parsedRitualsReels['reels'][0]['branch_scope']);

        // Social Media Agent stays strictly read-only (403 on analyze/import/mutations)
        $this->actingAs($this->agent)
            ->postJson(route('kpi.content-calendar.monthly.reels.store'), [
                'brand' => ContentCalendarBrand::RITUALS,
                'scheduled_date' => '2027-01-15',
                'service_or_topic' => 'Unauthorized',
            ])
            ->assertForbidden();
    }
}
