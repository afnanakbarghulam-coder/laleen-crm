<?php

namespace Tests\Feature;

use App\Models\ContentPlanImport;
use App\Models\MonthlyReelItem;
use App\Models\MonthlyStoryDay;
use App\Models\MonthlyStorySlot;
use App\Models\User;
use App\Services\ContentPlanPdfParser;
use App\Support\ContentCalendarBrand;
use App\Support\SocialMediaKpiScoreService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class BatchThreeMultiRoleAndCoordinatePdfTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::create(2026, 12, 27, 12, 0, 0, 'Asia/Qatar'));

        $this->superAdmin = User::factory()->create([
            'name' => 'Afnan Akbar',
            'email' => 'afnanakbarghulam@gmail.com',
            'role' => 'admin',
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function makeHtmlPdfUpload(string $filename, string $html, string $paper = 'a4', string $orientation = 'portrait'): UploadedFile
    {
        $pdfBytes = Pdf::loadHTML($html)->setPaper($paper, $orientation)->output();

        return UploadedFile::fake()->createWithContent($filename, $pdfBytes);
    }

    // =========================================================================
    // 1. MULTI-ROLE ASSIGNMENT (ADMIN + SOCIAL MEDIA EDITOR) & ADMIN SAFEGUARD
    // =========================================================================

    public function test_multi_role_admin_with_social_media_editor_retains_full_admin_access_and_appears_in_editor_scopes(): void
    {
        // Assign Social Media Editor as an additional role to Afnan Akbar (Admin) via PUT /users/{user}
        $this->actingAs($this->superAdmin)
            ->putJson(route('users.update', $this->superAdmin), [
                'name' => $this->superAdmin->name,
                'email' => $this->superAdmin->email,
                'role' => 'admin',
                'additional_roles' => ['social_media_editor'],
                'is_active' => 1,
                'permissions' => User::defaultPermissionsForRole('admin'),
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('user.role', 'admin')
            ->assertJsonPath('user.additional_roles', ['social_media_editor'])
            ->assertJsonPath('user.all_roles', ['admin', 'social_media_editor']);

        $this->superAdmin->refresh();

        // Model helpers check both primary & additional roles
        $this->assertTrue($this->superAdmin->hasRole('admin'));
        $this->assertTrue($this->superAdmin->hasRole('social_media_editor'));
        $this->assertTrue($this->superAdmin->hasAnyRole(['social_media_editor']));
        $this->assertTrue($this->superAdmin->isAdmin());
        $this->assertTrue($this->superAdmin->isSocialMediaEditor());
        $this->assertSame(['admin', 'social_media_editor'], $this->superAdmin->allRoles());

        // Admin Safeguard: retains Full Edit across ALL modules & bypasses social-media blocks (Paid Ads & Leads!)
        foreach (array_keys(User::MODULES) as $moduleSlug) {
            $this->assertTrue(
                $this->superAdmin->canEdit($moduleSlug),
                "Admin + Social Media Editor must retain Full Edit on module {$moduleSlug}"
            );
        }

        $this->actingAs($this->superAdmin)
            ->get(route('marketing.ads.index'))
            ->assertOk();

        $this->actingAs($this->superAdmin)
            ->get(route('leads.index'))
            ->assertOk();

        $this->actingAs($this->superAdmin)
            ->get('/marketing')
            ->assertOk()
            ->assertSee('Content')
            ->assertSee('Social Media Management')
            ->assertSee('Ads');

        // Appears in SocialMediaKpiScoreService::activeEditors() and query scopes
        $scoreService = app(SocialMediaKpiScoreService::class);
        $editorIds = $scoreService->activeEditors()->pluck('id')->all();
        $specialistIds = $scoreService->activeSpecialists()->pluck('id')->all();
        $this->assertContains($this->superAdmin->id, $editorIds);
        $this->assertContains($this->superAdmin->id, $specialistIds);

        // Staff Management role filter finds user under BOTH `admin` and `social_media_editor`
        $this->actingAs($this->superAdmin)
            ->get(route('users.index', ['role' => 'social_media_editor']))
            ->assertOk()
            ->assertSee('Afnan Akbar')
            ->assertSee('+ Social Media Editor');

        $this->actingAs($this->superAdmin)
            ->get(route('users.index', ['role' => 'admin']))
            ->assertOk()
            ->assertSee('Afnan Akbar')
            ->assertSee('+ Social Media Editor');
    }

    // =========================================================================
    // 2. SALON REELS PDF: AUTO-DETECT, AUTO-RECOVERY, REJOINED .MP4 & PART 4 COVERS
    // =========================================================================

    public function test_salon_reels_pdf_auto_detects_recovers_rejoins_filenames_and_merges_space_missing_part4_covers(): void
    {
        $html = <<<'HTML'
<!DOCTYPE html>
<html>
<head>
<style>
  @page { margin: 18px; }
  body { font-family: DejaVu Sans, sans-serif; font-size: 8px; color: #111; }
  h2 { font-size: 11px; margin: 6px 0; }
  table { width: 100%; border-collapse: collapse; table-layout: fixed; margin-bottom: 12px; }
  th, td { border: 1px solid #ccc; padding: 4px; vertical-align: top; word-wrap: break-word; }
  th { background: #eee; font-weight: bold; text-align: left; }
</style>
</head>
<body>
  <h2>LALEEN BEAUTY SALON — Reel Content Plan (Doha — Old Airport &amp; Al Wakrah — Dec 2026)</h2>
  <h2>Part 2: Finalized Reel Calendar</h2>
  <table>
    <thead>
      <tr>
        <th style="width:9%;">Day / Date</th>
        <th style="width:16%;">Pillar &amp; Service</th>
        <th style="width:20%;">0-3s Hook</th>
        <th style="width:21%;">Core Concept, Asset</th>
        <th style="width:24%;">Caption &amp; Hashtags</th>
        <th style="width:10%;">DM CTA</th>
      </tr>
    </thead>
    <tbody>
      <tr>
        <td>D1<br>Fri, 25<br>Dec</td>
        <td>Transformation<br>Caramel Lob Balayage</td>
        <td>V: Slow motion caramel waves spinning<br>T: Ready for Doha's glossiest lob?</td>
        <td>Asset: ultimate_transformation_mas<br>ter_60fps.mp4<br>Branch: Old Airport</td>
        <td>Caption: Share this Story with your salon bestie! Silky gloss waves all winter. #LaleenBeautySalon #DohaHair</td>
        <td>DM "CARAMEL"</td>
      </tr>
      <tr>
        <td>D2<br>Sat, 26<br>Dec</td>
        <td>Giveaway<br>Win 500 QAR Glam</td>
        <td>V: Golden voucher reveal in studio<br>T: Win a 500 QAR luxury glow-up</td>
        <td>Asset: laleen_giveaway_master_60fp<br>s.mp4<br>Branch: Both Branches</td>
        <td>Caption: Enter our holiday salon giveaway across Doha! #LaleenGiveaway #QatarSalons</td>
        <td>DM "GIVEAW<br>AY"</td>
      </tr>
      <tr>
        <td>D3<br>Sun, 27<br>Dec</td>
        <td>Education<br>Self-Care Scalp Reset</td>
        <td>V: Stylist showing dry scalp myth<br>T: 3 signs you need self-care</td>
        <td>Asset: 00_FINAL_INSPIRE_MAKEUP_REA<br>DY.mp4<br>Branch: Al Wakrah</td>
        <td>Caption: Healthy shine begins with gentle care. #SelfCareDoha #AlWakrahSalon</td>
        <td>DM "SCALP"</td>
      </tr>
      <tr>
        <td>D4<br>Mon, 28<br>Dec</td>
        <td>Transformation<br>Bridal Glam Reveal</td>
        <td>V: Before to luminous bridal transition<br>T: Timeless bridal glam in Doha</td>
        <td>Asset: makeup_transformation_maste<br>r_60fps.mp4<br>Branch: Old Airport &amp; Al Wakrah</td>
        <td>Caption: Book your 2027 bridal consultation now. #DohaBridal #LaleenBeautySalon</td>
        <td>DM "BRIDAL"</td>
      </tr>
    </tbody>
  </table>

  <h2>Part 4: Locked Cover Schedule</h2>
  <p style="margin: 2px 0;">D125 Dec Close-up caramel gloss waves frame TRANSFORMATION / Caramel Lob</p>
  <p style="margin: 2px 0;">D226 Dec Gold voucher flatlay studio frame GIVEAWAY / Win 500 QAR</p>
  <p style="margin: 2px 0;">D327 Dec Calm scalp ritual portrait frame EDUCATION / Self-Care</p>
  <p style="margin: 2px 0;">D428 Dec Luminous soft-glam bride close-up TRANSFORMATION / Bridal Glam</p>
</body>
</html>
HTML;

        $pdfUpload = $this->makeHtmlPdfUpload('Laleen_Salon_Reel_Plan.pdf', $html, 'a4', 'landscape');

        // 1. Auto-Detect (even though "Story" appears incidentally inside Caption!)
        $analyzeAuto = $this->actingAs($this->superAdmin)
            ->post(route('kpi.content-calendar.pdf.analyze'), [
                'plan_pdf' => $pdfUpload,
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('brand', ContentCalendarBrand::SALON)
            ->assertJsonPath('plan_type', ContentCalendarBrand::PLAN_REELS)
            ->assertJsonPath('days_count', 4)
            ->assertJsonPath('items_count', 4);

        // 2. Manual wrong plan_type = 'stories' auto-recovers cleanly to 'reels' with banner note!
        $pdfUpload2 = $this->makeHtmlPdfUpload('Laleen_Salon_Reel_Plan_ManualWrong.pdf', $html, 'a4', 'landscape');
        $analyzeRecover = $this->actingAs($this->superAdmin)
            ->post(route('kpi.content-calendar.pdf.analyze'), [
                'plan_pdf' => $pdfUpload2,
                'brand' => ContentCalendarBrand::SALON,
                'plan_type' => ContentCalendarBrand::PLAN_STORIES,
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('plan_type', ContentCalendarBrand::PLAN_REELS)
            ->assertJsonPath('auto_recovered_plan_type', true)
            ->assertJsonPath('items_count', 4);

        $this->assertContains('Detected Reels Plan instead of Stories Plan', $analyzeRecover->json('notes'));

        // Apply to calendar & inspect all 4 persisted rows
        $this->actingAs($this->superAdmin)
            ->postJson(route('kpi.content-calendar.pdf.import'), [
                'preview_token' => $analyzeAuto->json('preview_token'),
                'import_mode' => 'merge',
            ])
            ->assertOk()
            ->assertJsonPath('items_imported', 4);

        $reels = MonthlyReelItem::where('brand', ContentCalendarBrand::SALON)
            ->orderBy('day_number')
            ->get()
            ->keyBy('day_number');

        $this->assertCount(4, $reels);

        // Rejoined .mp4 asset filenames (zero broken newlines/spaces!)
        $this->assertSame('ultimate_transformation_master_60fps.mp4', $reels[1]->asset_filename);
        $this->assertSame('laleen_giveaway_master_60fps.mp4', $reels[2]->asset_filename);
        $this->assertSame('00_FINAL_INSPIRE_MAKEUP_READY.mp4', $reels[3]->asset_filename);
        $this->assertSame('makeup_transformation_master_60fps.mp4', $reels[4]->asset_filename);

        // Rejoined GIVEAWAY CTA
        $this->assertStringContainsString('GIVEAWAY', (string) $reels[2]->dm_cta);
        $this->assertStringNotContainsString('GIVEAW AY', (string) $reels[2]->dm_cta);

        // Space-missing Part 4 Cover Lockups merged cleanly onto D1..D4
        $this->assertSame('TRANSFORMATION', $reels[1]->cover_lockup_category);
        $this->assertSame('Caramel Lob', $reels[1]->cover_lockup_title);

        $this->assertSame('GIVEAWAY', $reels[2]->cover_lockup_category);
        $this->assertSame('Win 500 QAR', $reels[2]->cover_lockup_title);

        $this->assertSame('EDUCATION', $reels[3]->cover_lockup_category);
        $this->assertSame('Self-Care', $reels[3]->cover_lockup_title);

        $this->assertSame('TRANSFORMATION', $reels[4]->cover_lockup_category);
        $this->assertSame('Bridal Glam', $reels[4]->cover_lockup_title);
    }

    public function test_salon_five_column_portrait_reel_moodboard_pdf_with_3_line_dates_and_section_4_locked_covers(): void
    {
        // Exact production 5-column portrait layout matching
        // "Laleen Beauty Salon — Reel Content Plan & Editorial Moodboard (1).pdf":
        //   - 5 columns: Day & Date | Pillar & Service | 0-3s Hook | Core Concept, Asset & Caption | DM CTA
        //   - 3-line stacked Day & Date cells: D1 / Fri, 25 / Dec (through D4 / Mon, 28 / Dec)
        //   - Wrapped asset filenames & GIVEAW\nAY CTA
        //   - Section "3. Editorial Moodboard" before "4. Locked Cover Schedule"
        //   - Page 5 "4. Locked Cover Schedule" with missing spaces: D125 Dec, D2 26 Dec, D327 Dec, D428 Dec
        $html = <<<'HTML'
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
  @page { margin: 18px; }
  body { font-family: DejaVu Sans, sans-serif; font-size: 8px; color: #111; }
  h2 { font-size: 11px; margin: 8px 0 4px; }
  table { width: 100%; border-collapse: collapse; table-layout: fixed; margin-bottom: 10px; }
  th, td { border: 1px solid #ccc; padding: 4px; vertical-align: top; word-wrap: break-word; }
  th { background: #eee; font-weight: bold; text-align: left; }
  .page-break { page-break-before: always; }
</style>
</head>
<body>
  <h2>LALEEN BEAUTY SALON — Reel Content Plan &amp; Editorial Moodboard (Dec 2026)</h2>
  <p>Branches: Old Airport &amp; Al Wakrah · Doha, Qatar · Locked 4-Day Holiday Window (25 Dec – 28 Dec 2026)</p>

  <h2>2. Finalized Reel Calendar</h2>
  <table>
    <thead>
      <tr>
        <th style="width:11%;">Day &amp; Date</th>
        <th style="width:17%;">Pillar &amp; Service</th>
        <th style="width:20%;">0-3s Hook</th>
        <th style="width:39%;">Core Concept, Asset &amp; Caption</th>
        <th style="width:13%;">DM CTA</th>
      </tr>
    </thead>
    <tbody>
      <tr>
        <td>D1<br>Fri, 25<br>Dec</td>
        <td>Transformation<br>Caramel Lob</td>
        <td>V: Slow motion caramel lob reveal<br>T: Doha's glossiest caramel lob</td>
        <td>Core Concept: High-gloss caramel lob cut &amp; tone in Old Airport.<br>Asset: ultimate_transformation_mas<br>ter_60fps.mp4<br>Caption: Ready for effortless winter shine? Book at Old Airport today. #LaleenBeautySalon #DohaHair</td>
        <td>DM "CARAMEL"</td>
      </tr>
      <tr>
        <td>D2<br>Sat, 26<br>Dec</td>
        <td>Giveaway<br>Win 500 QAR</td>
        <td>V: Rose-gold luxury voucher reveal<br>T: Win 500 QAR at Laleen</td>
        <td>Core Concept: Holiday giveaway across both branches.<br>Asset: laleen_giveaway_master_60fp<br>s.mp4<br>Caption: Tag two friends &amp; win 500 QAR across Old Airport &amp; Al Wakrah! #LaleenGiveaway #QatarSalons</td>
        <td>DM "GIVEAW<br>AY"</td>
      </tr>
      <tr>
        <td>D3<br>Sun, 27<br>Dec</td>
        <td>Education<br>Self-Care Ritual</td>
        <td>V: Calm stylist scalp ritual shot<br>T: Why monthly self-care matters</td>
        <td>Core Concept: Educational scalp &amp; wellness reset in Al Wakrah.<br>Asset: 00_FINAL_INSPIRE_MAKEUP_REA<br>DY.mp4<br>Caption: True radiance starts with consistent self-care. #SelfCareDoha #AlWakrah</td>
        <td>DM "SELFCARE"</td>
      </tr>
      <tr>
        <td>D4<br>Mon, 28<br>Dec</td>
        <td>Transformation<br>Bridal Glam</td>
        <td>V: Soft bare-to-bridal glam transition<br>T: Timeless Doha bridal glam</td>
        <td>Core Concept: Signature bridal makeup showcase for both branches.<br>Asset: makeup_transformation_maste<br>r_60fps.mp4<br>Caption: Reserve your 2027 bridal trial with our master artists. #DohaBridal #LaleenBeautySalon</td>
        <td>DM "BRIDAL"</td>
      </tr>
    </tbody>
  </table>

  <h2>3. Editorial Moodboard</h2>
  <p>Warm champagne lighting, editorial typography, clean luxury framing across all covers.</p>

  <div class="page-break"></div>
  <h2>4. Locked Cover Schedule</h2>
  <table>
    <thead>
      <tr>
        <th style="width:18%;">Day &amp; Date</th>
        <th style="width:46%;">Recommended Cover Image</th>
        <th style="width:36%;">Final IG Cover Lockup</th>
      </tr>
    </thead>
    <tbody>
      <tr>
        <td>D125 Dec</td>
        <td>Close-up caramel gloss lob waves in studio lighting</td>
        <td>TRANSFORMATION / Caramel Lob</td>
      </tr>
      <tr>
        <td>D2 26 Dec</td>
        <td>Gold 500 QAR voucher flatlay on warm linen</td>
        <td>GIVEAWAY / Win 500 QAR</td>
      </tr>
      <tr>
        <td>D327 Dec</td>
        <td>Serene editorial scalp self-care portrait frame</td>
        <td>EDUCATION / Self-Care</td>
      </tr>
      <tr>
        <td>D428 Dec</td>
        <td>Luminous soft-glam bride close-up in chandelier glow</td>
        <td>TRANSFORMATION / Bridal Glam</td>
      </tr>
    </tbody>
  </table>
</body>
</html>
HTML;

        $pdfUpload = $this->makeHtmlPdfUpload(
            'Laleen Beauty Salon — Reel Content Plan & Editorial Moodboard (1).pdf',
            $html,
            'a4',
            'portrait'
        );

        $analyze = $this->actingAs($this->superAdmin)
            ->post(route('kpi.content-calendar.pdf.analyze'), [
                'plan_pdf' => $pdfUpload,
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('brand', ContentCalendarBrand::SALON)
            ->assertJsonPath('plan_type', ContentCalendarBrand::PLAN_REELS)
            ->assertJsonPath('days_count', 4)
            ->assertJsonPath('items_count', 4)
            ->assertJsonPath('date_range_start', '2026-12-25')
            ->assertJsonPath('date_range_end', '2026-12-28')
            ->assertJsonPath('date_range_label', '25 Dec 2026 – 28 Dec 2026');

        // Apply to calendar and verify all 4 Reels + Cover Lockups persisted accurately
        $this->actingAs($this->superAdmin)
            ->postJson(route('kpi.content-calendar.pdf.import'), [
                'preview_token' => $analyze->json('preview_token'),
                'import_mode' => 'replace',
            ])
            ->assertOk()
            ->assertJsonPath('days_imported', 4)
            ->assertJsonPath('items_imported', 4);

        $reels = MonthlyReelItem::where('brand', ContentCalendarBrand::SALON)
            ->orderBy('day_number')
            ->get()
            ->keyBy('day_number');

        $this->assertCount(4, $reels);

        // Exact dates (no rejection for 4-day locked window)
        $this->assertSame('2026-12-25', substr((string) $reels[1]->scheduled_date, 0, 10));
        $this->assertSame('2026-12-26', substr((string) $reels[2]->scheduled_date, 0, 10));
        $this->assertSame('2026-12-27', substr((string) $reels[3]->scheduled_date, 0, 10));
        $this->assertSame('2026-12-28', substr((string) $reels[4]->scheduled_date, 0, 10));

        // Pillars & Topics
        $this->assertSame('Transformation', $reels[1]->pillar);
        $this->assertSame('Caramel Lob', $reels[1]->service_or_topic);
        $this->assertSame('Giveaway', $reels[2]->pillar);
        $this->assertSame('Education', $reels[3]->pillar);
        $this->assertSame('Transformation', $reels[4]->pillar);
        $this->assertSame('Bridal Glam', $reels[4]->service_or_topic);

        // Assets, Captions & Hashtags extracted cleanly from combined Column 4 ("Core Concept, Asset & Caption")
        $this->assertSame('ultimate_transformation_master_60fps.mp4', $reels[1]->asset_filename);
        $this->assertSame('laleen_giveaway_master_60fps.mp4', $reels[2]->asset_filename);
        $this->assertSame('00_FINAL_INSPIRE_MAKEUP_READY.mp4', $reels[3]->asset_filename);
        $this->assertSame('makeup_transformation_master_60fps.mp4', $reels[4]->asset_filename);
        $this->assertStringContainsString('effortless winter shine', (string) $reels[1]->caption);
        $this->assertStringContainsString('#LaleenBeautySalon', (string) $reels[1]->hashtags);
        $this->assertStringContainsString('Tag two friends', (string) $reels[2]->caption);

        // Rejoined DM CTA ("GIVEAW\nAY" -> "GIVEAWAY")
        $this->assertStringContainsString('GIVEAWAY', (string) $reels[2]->dm_cta);
        $this->assertStringNotContainsString('GIVEAW AY', (string) $reels[2]->dm_cta);
        $this->assertStringContainsString('BRIDAL', (string) $reels[4]->dm_cta);

        // All 4 Locked Cover Schedule lockups merged cleanly (including D125 Dec, D2 26 Dec, D327 Dec, D428 Dec)
        $this->assertSame('TRANSFORMATION', $reels[1]->cover_lockup_category);
        $this->assertSame('Caramel Lob', $reels[1]->cover_lockup_title);
        $this->assertStringContainsString('caramel gloss lob', (string) $reels[1]->cover_image_notes);

        $this->assertSame('GIVEAWAY', $reels[2]->cover_lockup_category);
        $this->assertSame('Win 500 QAR', $reels[2]->cover_lockup_title);

        $this->assertSame('EDUCATION', $reels[3]->cover_lockup_category);
        $this->assertSame('Self-Care', $reels[3]->cover_lockup_title);

        $this->assertSame('TRANSFORMATION', $reels[4]->cover_lockup_category);
        $this->assertSame('Bridal Glam', $reels[4]->cover_lockup_title);

        // Direct coordinate-orientation regression: negative descending Y coordinates (e.g. Chrome/Skia export)
        // must NEVER invert upside-down and drop all rows above the header
        $parser = app(ContentPlanPdfParser::class);
        $negYPage1 = [
            ['x' => 36.0, 'y' => -40.0, 'text' => 'LALEEN BEAUTY SALON — Reel Content Plan (Dec 2026)'],
            ['x' => 36.0, 'y' => -80.0, 'text' => 'Day & Date'],
            ['x' => 96.0, 'y' => -80.0, 'text' => 'Pillar & Service'],
            ['x' => 185.0, 'y' => -80.0, 'text' => '0-3s Hook'],
            ['x' => 295.0, 'y' => -80.0, 'text' => 'Core Concept, Asset & Caption'],
            ['x' => 495.0, 'y' => -80.0, 'text' => 'DM CTA'],
            // D1 wrapped across 3 vertical lines in Col 0
            ['x' => 36.0, 'y' => -110.0, 'text' => 'D1'],
            ['x' => 96.0, 'y' => -110.0, 'text' => 'Transformation'],
            ['x' => 185.0, 'y' => -110.0, 'text' => 'V: Caramel waves'],
            ['x' => 295.0, 'y' => -110.0, 'text' => 'Asset: ultimate_transformation_mas'],
            ['x' => 495.0, 'y' => -110.0, 'text' => 'DM "GIVEAW'],
            ['x' => 36.0, 'y' => -124.0, 'text' => 'Fri, 25'],
            ['x' => 96.0, 'y' => -124.0, 'text' => 'Caramel Lob'],
            ['x' => 185.0, 'y' => -124.0, 'text' => 'T: Glossy Doha lob'],
            ['x' => 295.0, 'y' => -124.0, 'text' => 'ter_60fps.mp4'],
            ['x' => 495.0, 'y' => -124.0, 'text' => 'AY"'],
            ['x' => 36.0, 'y' => -138.0, 'text' => 'Dec'],
            ['x' => 295.0, 'y' => -138.0, 'text' => 'Caption: Winter gloss at Old Airport #DohaHair'],
            // D2 wrapped across 3 vertical lines in Col 0
            ['x' => 36.0, 'y' => -170.0, 'text' => 'D2'],
            ['x' => 96.0, 'y' => -170.0, 'text' => 'Giveaway'],
            ['x' => 185.0, 'y' => -170.0, 'text' => 'V: Gold voucher'],
            ['x' => 295.0, 'y' => -170.0, 'text' => 'Asset: laleen_giveaway_master_60fps.mp4'],
            ['x' => 495.0, 'y' => -170.0, 'text' => 'DM "WIN"'],
            ['x' => 36.0, 'y' => -184.0, 'text' => 'Sat, 26'],
            ['x' => 96.0, 'y' => -184.0, 'text' => 'Win 500 QAR'],
            ['x' => 295.0, 'y' => -184.0, 'text' => 'Caption: Win 500 QAR glam! #LaleenGiveaway'],
            ['x' => 36.0, 'y' => -198.0, 'text' => 'Dec'],
        ];
        $negYPage2 = [
            ['x' => 36.0, 'y' => -50.0, 'text' => '4. Locked Cover Schedule'],
            ['x' => 36.0, 'y' => -80.0, 'text' => 'Day & Date'],
            ['x' => 120.0, 'y' => -80.0, 'text' => 'Recommended Cover Image'],
            ['x' => 340.0, 'y' => -80.0, 'text' => 'Final IG Cover Lockup'],
            ['x' => 36.0, 'y' => -110.0, 'text' => 'D125 Dec'],
            ['x' => 120.0, 'y' => -110.0, 'text' => 'Caramel lob studio frame'],
            ['x' => 340.0, 'y' => -110.0, 'text' => 'TRANSFORMATION / Caramel Lob'],
            ['x' => 36.0, 'y' => -135.0, 'text' => 'D2 26 Dec'],
            ['x' => 120.0, 'y' => -135.0, 'text' => 'Gold voucher flatlay'],
            ['x' => 340.0, 'y' => -135.0, 'text' => 'GIVEAWAY / Win 500 QAR'],
        ];

        $parsedNeg = $parser->parsePositionedPages([$negYPage1, $negYPage2], ['start_year' => 2026]);
        $this->assertSame(ContentCalendarBrand::SALON, $parsedNeg['brand']);
        $this->assertSame(ContentCalendarBrand::PLAN_REELS, $parsedNeg['plan_type']);
        $this->assertSame(2, $parsedNeg['items_count']);
        $this->assertSame('2026-12-25', $parsedNeg['reels'][0]['scheduled_date']);
        $this->assertSame('2026-12-26', $parsedNeg['reels'][1]['scheduled_date']);
        $this->assertSame('ultimate_transformation_master_60fps.mp4', $parsedNeg['reels'][0]['asset_filename']);
        $this->assertStringContainsString('GIVEAWAY', (string) $parsedNeg['reels'][0]['dm_cta']);
        $this->assertSame('TRANSFORMATION', $parsedNeg['reels'][0]['cover_lockup_category']);
        $this->assertSame('Caramel Lob', $parsedNeg['reels'][0]['cover_lockup_title']);
        $this->assertSame('GIVEAWAY', $parsedNeg['reels'][1]['cover_lockup_category']);
        $this->assertSame('Win 500 QAR', $parsedNeg['reels'][1]['cover_lockup_title']);

        // Interleaved flat-text fallback (no coordinates): D1 / Fri, 25 / Dec interleaved across visual lines
        // + "4. Locked Cover Schedule" with D125 Dec, D2 26 Dec, D327 Dec, D428 Dec
        $interleavedText = <<<'TXT'
LALEEN BEAUTY SALON — Reel Content Plan & Editorial Moodboard (Dec 2026)
2. Finalized Reel Calendar
Day & Date Pillar & Service 0-3s Hook Core Concept, Asset & Caption DM CTA
D1 Transformation V: Caramel waves Asset: ultimate_transformation_mas DM "CARAMEL"
Fri, 25 Caramel Lob T: Glossy Doha lob ter_60fps.mp4
Dec Caption: Glossy winter lob at Old Airport #DohaHair
D2 Giveaway V: Gold voucher Asset: laleen_giveaway_master_60fp DM "GIVEAW
Sat, 26 Win 500 QAR T: Win 500 QAR s.mp4 AY"
Dec Caption: Win 500 QAR at Laleen! #LaleenGiveaway
D3 Education V: Calm scalp ritual Asset: 00_FINAL_INSPIRE_MAKEUP_REA DM "SELFCARE"
Sun, 27 Self-Care T: Why self-care matters DY.mp4
Dec Caption: Monthly scalp ritual at Al Wakrah #SelfCareDoha
D4 Transformation V: Bare to bridal glam Asset: makeup_transformation_maste DM "BRIDAL"
Mon, 28 Bridal Glam T: Timeless bridal glam r_60fps.mp4
Dec Caption: Book your bridal trial today #DohaBridal

4. Locked Cover Schedule
D125 Dec Close-up caramel gloss waves frame TRANSFORMATION / Caramel Lob
D2 26 Dec Gold voucher flatlay studio frame GIVEAWAY / Win 500 QAR
D327 Dec Calm scalp ritual portrait frame EDUCATION / Self-Care
D428 Dec Luminous soft-glam bride close-up TRANSFORMATION / Bridal Glam
TXT;

        $parsedFlat = $parser->parseText($interleavedText, ['start_year' => 2026]);
        $this->assertSame(ContentCalendarBrand::SALON, $parsedFlat['brand']);
        $this->assertSame(ContentCalendarBrand::PLAN_REELS, $parsedFlat['plan_type']);
        $this->assertSame(4, $parsedFlat['items_count']);
        $this->assertSame('2026-12-25', $parsedFlat['date_range_start']);
        $this->assertSame('2026-12-28', $parsedFlat['date_range_end']);
        $this->assertSame('25 Dec 2026 – 28 Dec 2026', $parsedFlat['date_range_label']);
        $this->assertSame('TRANSFORMATION', $parsedFlat['reels'][0]['cover_lockup_category']);
        $this->assertSame('Caramel Lob', $parsedFlat['reels'][0]['cover_lockup_title']);
        $this->assertSame('GIVEAWAY', $parsedFlat['reels'][1]['cover_lockup_category']);
        $this->assertSame('Win 500 QAR', $parsedFlat['reels'][1]['cover_lockup_title']);
        $this->assertSame('EDUCATION', $parsedFlat['reels'][2]['cover_lockup_category']);
        $this->assertSame('Self-Care', $parsedFlat['reels'][2]['cover_lockup_title']);
        $this->assertSame('TRANSFORMATION', $parsedFlat['reels'][3]['cover_lockup_category']);
        $this->assertSame('Bridal Glam', $parsedFlat['reels'][3]['cover_lockup_title']);
    }

    // =========================================================================
    // 3. SALON 30-DAY 5-STORY PDF: 30 DAYS · 150 STORIES, ZERO S3 DUPLICATION/BLEED
    // =========================================================================

    public function test_salon_five_story_30_day_pdf_imports_150_stories_with_zero_s3_duplication_or_bleed(): void
    {
        $lines = [
            'LALEEN BEAUTY SALON — 30-Day 5-Story Daily Content Plan (Doha — Old Airport & Al Wakrah — 2026)',
            '',
        ];

        $cursor = Carbon::create(2026, 12, 23);
        $wrappedHeaderDays = [14, 16, 17, 19, 28, 29];

        for ($d = 1; $d <= 30; $d++) {
            $dateStr = $cursor->format('j M');
            if (in_array($d, $wrappedHeaderDays, true)) {
                // Simulate wrapped day header lines from production PDF
                $lines[] = "Day {$d}";
                $lines[] = "({$dateStr}) - Luxury Salon Service Day {$d}";
                $lines[] = "Stack: 1A 2A 3A 4A 5A · DM: DAY{$d}";
            } else {
                $lines[] = "Day {$d} ({$dateStr}) - Salon Hero Service Day {$d} Stack: 1A 2A 3A 4A 5A DM: DAY{$d}";
            }

            $lines[] = "S1 · 11:30 AM 1A Footage: Slow-mo hair gloss pan in Old Airport. Copy: Smooth glossy hair for Day {$d}.";
            $lines[] = "S2 · 3:00 PM 2A Footage: Before and after comb glide. Copy: Zero frizz in Doha humidity for Day {$d}.";
            $lines[] = "S3 · 6:30 PM 3A Footage: Soft salon mirror pan for Day {$d}. Verified 5★ (Old Airport - Maryam): \"Best luxury finish for Day {$d}!\" + logo outro";
            if ($d === 29) {
                // Simulate page-break repeated table header splitting S3 and S4 on Day 29
                $lines[] = 'Slot Time Template Footage Copy';
            }
            $lines[] = "S4 · 9:30 PM 4A Copy: 299 QAR Signature Package Day {$d}. Offer: DM DAY{$d} to reserve.";
            $lines[] = "S5 · 10:30 PM 5A Copy: Ready to glow on Day {$d}? Sticker: 3-Option Poll";
            $lines[] = '';
            $cursor->addDay();
        }

        $html = '<!DOCTYPE html><html><body style="font-family: DejaVu Sans, sans-serif; font-size: 8px;"><pre style="white-space: pre-wrap; font-family: DejaVu Sans, sans-serif;">'
            . e(implode("\n", $lines))
            . '</pre></body></html>';

        $pdfUpload = $this->makeHtmlPdfUpload('Salon_30Day_5Story_150.pdf', $html);

        $analyze = $this->actingAs($this->superAdmin)
            ->post(route('kpi.content-calendar.pdf.analyze'), [
                'plan_pdf' => $pdfUpload,
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('brand', ContentCalendarBrand::SALON)
            ->assertJsonPath('plan_type', ContentCalendarBrand::PLAN_STORIES)
            ->assertJsonPath('days_count', 30)
            ->assertJsonPath('items_count', 150);

        $this->actingAs($this->superAdmin)
            ->postJson(route('kpi.content-calendar.pdf.import'), [
                'preview_token' => $analyze->json('preview_token'),
                'import_mode' => 'merge',
            ])
            ->assertOk()
            ->assertJsonPath('days_imported', 30)
            ->assertJsonPath('items_imported', 150);

        $allDays = MonthlyStoryDay::with('slots')
            ->where('brand', ContentCalendarBrand::SALON)
            ->orderBy('day_number')
            ->get();

        $this->assertCount(30, $allDays);
        foreach ($allDays as $day) {
            $this->assertCount(5, $day->slots, "Day {$day->day_number} must have all 5 slots");

            $s3 = $day->slots->firstWhere('slot_number', 3);
            $this->assertNotNull($s3);
            $this->assertSame('3A', $s3->template_code);
            $this->assertSame('6:30 PM', $s3->scheduled_time);

            // S3 must have clean footage + clean Verified 5★ review with ZERO duplication & ZERO leaked "6:30 PM 3A"
            $this->assertStringContainsString("Soft salon mirror pan for Day {$day->day_number}", (string) $s3->footage_notes);
            $this->assertStringNotContainsString('Verified 5', (string) $s3->footage_notes);
            $this->assertStringNotContainsString('6:30 PM', (string) $s3->footage_notes);
            $this->assertStringNotContainsString('3A', (string) $s3->footage_notes);

            $this->assertStringContainsString("Best luxury finish for Day {$day->day_number}!", (string) $s3->review_or_proof);
            $this->assertStringNotContainsString('6:30 PM', (string) $s3->review_or_proof);
            $this->assertStringNotContainsString('3A', (string) $s3->review_or_proof);
            $this->assertNull($s3->on_screen_copy, 'S3 review must not be duplicated into on_screen_copy');
        }
    }

    // =========================================================================
    // 4. LALEEN RITUALS 6-COLUMN 30-DAY 4-STORY PDF: 120/120, FULL THEMES, OCR FIX, DEDUP
    // =========================================================================

    public function test_laleen_rituals_six_column_pdf_extracts_30_full_themes_120_stories_normalizes_ocr_and_heals_broken_rows(): void
    {
        // Seed a previously broken Day 1 (truncated theme + 0 slots) and a published Day 2 S1 to verify Merge healing!
        MonthlyStoryDay::create([
            'brand' => ContentCalendarBrand::RITUALS,
            'day_number' => 1,
            'scheduled_date' => '2026-12-28',
            'theme' => 'Harsh',
        ]);
        $day2Existing = MonthlyStoryDay::create([
            'brand' => ContentCalendarBrand::RITUALS,
            'day_number' => 2,
            'scheduled_date' => '2026-12-29',
            'theme' => 'Hunza',
        ]);
        MonthlyStorySlot::create([
            'monthly_story_day_id' => $day2Existing->id,
            'brand' => ContentCalendarBrand::RITUALS,
            'scheduled_date' => '2026-12-29',
            'slot_number' => 1,
            'on_screen_copy' => 'Old broken copy',
            'status' => MonthlyStorySlot::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        $themes = [
            1 => "Harsh<br>Shampoo<br>Detox",
            2 => "Hunza<br>Valley<br>Origin",
            3 => "Clear<br>Chemical<br>Overload",
            4 => "Why Two<br>Steps Win",
        ];
        $s3Pool = ['3A', '3B', '3C', '1B', '1C', '1E', '1F', '1K', '1N', '4I'];

        $tableRows = '';
        $cursor = Carbon::create(2026, 12, 28);
        for ($d = 1; $d <= 30; $d++) {
            if ($d === 15) {
                $tableRows .= '<tr><td colspan="6" style="background:#f3e5d8; font-weight:bold;">Phase 2: Official Launch &amp; Sales Push</td></tr>';
            }
            $dateStr = $cursor->format('j M');
            $themeCell = $themes[$d] ?? "Apricot<br>Ritual<br>Day {$d}";

            // Inject real OCR lookalikes (11 -> 1I, 10 -> 1O, 41 -> 4I, 40 -> 4O) on Days 1-4!
            $s1Tpl = match ($d) {
                1 => '11 (13s Hook)',
                2 => '10 (14s Story)',
                default => '1Q (16s Paced)',
            };
            $s4Tpl = match ($d) {
                1 => '41 (9s CTA)',
                2 => '40 (14s Offer)',
                default => '4A (10s Waitlist)',
            };
            $s3Code = $s3Pool[($d - 1) % count($s3Pool)];

            $tableRows .= sprintf(
                '<tr><td>Day %d<br>%s</td><td>%s</td><td>%s Morning hook copy for Day %d.</td><td>2B (12s Macro) Cold-pressed Hunza oil texture Day %d.</td><td>%s (15s Proof) Real scalp ritual insight Day %d.</td><td>%s Join founder drop Day %d. Sticker: Join The Waitlist</td></tr>',
                $d,
                $dateStr,
                $themeCell,
                $s1Tpl,
                $d,
                $d,
                $s3Code,
                $d,
                $s4Tpl,
                $d
            );
            $cursor->addDay();
        }

        // Append duplicated Days 8-30 section (23 duplicate rows) later in the PDF!
        $dupRows = '';
        $dupCursor = Carbon::create(2027, 1, 4);
        for ($d = 8; $d <= 30; $d++) {
            $dupRows .= sprintf(
                '<tr><td>Day %d<br>%s</td><td>DUPLICATE<br>ROW</td><td>9Z (10s) Corrupted duplicate copy.</td><td>9Z Duplicate</td><td>9Z Duplicate</td><td>9Z Duplicate</td></tr>',
                $d,
                $dupCursor->format('j M')
            );
            $dupCursor->addDay();
        }

        $html = <<<HTML
<!DOCTYPE html>
<html>
<head>
<style>
  @page { margin: 16px; }
  body { font-family: DejaVu Sans, sans-serif; font-size: 7.5px; color: #111; }
  h2 { font-size: 10px; margin: 4px 0; }
  table { width: 100%; border-collapse: collapse; table-layout: fixed; }
  th, td { border: 1px solid #ccc; padding: 3px; vertical-align: top; }
  th { background: #eee; text-align: left; }
</style>
</head>
<body>
  <h2>LALEEN RITUALS — 30-Day 4-Story Daily Content Plan (Hunza Apricot Ritual — PKT — 2026)</h2>
  <p><strong>Phase 1: Pre-Launch Warm-Up &amp; Waitlist</strong></p>
  <table>
    <thead>
      <tr>
        <th style="width:9%;">Day</th>
        <th style="width:13%;">Theme</th>
        <th style="width:19.5%;">Story 1 (11:00 AM PKT)</th>
        <th style="width:19.5%;">Story 2 (2:30 PM PKT)</th>
        <th style="width:19.5%;">Story 3 (6:00 PM PKT)</th>
        <th style="width:19.5%;">Story 4 (9:30 PM PKT)</th>
      </tr>
    </thead>
    <tbody>
      {$tableRows}
      {$dupRows}
    </tbody>
  </table>
</body>
</html>
HTML;

        $pdfUpload = $this->makeHtmlPdfUpload('Laleen_Rituals_30Day_4Story.pdf', $html, 'a4', 'landscape');

        $analyze = $this->actingAs($this->superAdmin)
            ->post(route('kpi.content-calendar.pdf.analyze'), [
                'plan_pdf' => $pdfUpload,
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('brand', ContentCalendarBrand::RITUALS)
            ->assertJsonPath('plan_type', ContentCalendarBrand::PLAN_STORIES)
            ->assertJsonPath('days_count', 30)
            ->assertJsonPath('items_count', 120)
            ->assertJsonPath('duplicates_skipped', 23)
            ->assertJsonPath('date_range_start', '2026-12-28')
            ->assertJsonPath('date_range_end', '2027-01-26');

        $this->assertContains('Skipped 23 duplicate day blocks found later in PDF', $analyze->json('notes'));

        $this->actingAs($this->superAdmin)
            ->postJson(route('kpi.content-calendar.pdf.import'), [
                'preview_token' => $analyze->json('preview_token'),
                'import_mode' => 'merge',
            ])
            ->assertOk()
            ->assertJsonPath('days_imported', 30)
            ->assertJsonPath('items_imported', 120);

        $ritualsDays = MonthlyStoryDay::with('slots')
            ->where('brand', ContentCalendarBrand::RITUALS)
            ->orderBy('day_number')
            ->get()
            ->keyBy('day_number');

        $this->assertCount(30, $ritualsDays);

        // Zero empty days: every single day 1..30 has all 4 story slots!
        for ($d = 1; $d <= 30; $d++) {
            $this->assertCount(4, $ritualsDays[$d]->slots, "Laleen Rituals Day {$d} must have 4/4 slots");
            $this->assertStringNotContainsString('DUPLICATE', (string) $ritualsDays[$d]->theme);
        }

        // Full multi-line themes reconstructed (NOT truncated single words!)
        $this->assertSame('Harsh Shampoo Detox', $ritualsDays[1]->theme);
        $this->assertSame('Hunza Valley Origin', $ritualsDays[2]->theme);
        $this->assertSame('Clear Chemical Overload', $ritualsDays[3]->theme);
        $this->assertSame('Why Two Steps Win', $ritualsDays[4]->theme);

        // Normalized OCR template IDs (11 -> 1I, 10 -> 1O, 41 -> 4I, 40 -> 4O)
        $this->assertSame('1I (13s Hook)', $ritualsDays[1]->slots->firstWhere('slot_number', 1)->template_code);
        $this->assertSame('4I (9s CTA)', $ritualsDays[1]->slots->firstWhere('slot_number', 4)->template_code);
        $this->assertSame('1O (14s Story)', $ritualsDays[2]->slots->firstWhere('slot_number', 1)->template_code);
        $this->assertSame('4O (14s Offer)', $ritualsDays[2]->slots->firstWhere('slot_number', 4)->template_code);

        // Story 3 mixed template pool (e.g. Day 4 = 1B, Day 10 = 4I) & Story 4 Sticker cleanly separated
        $this->assertSame('1B (15s Proof)', $ritualsDays[4]->slots->firstWhere('slot_number', 3)->template_code);
        $this->assertSame('4I (15s Proof)', $ritualsDays[10]->slots->firstWhere('slot_number', 3)->template_code);
        $s4Day1 = $ritualsDays[1]->slots->firstWhere('slot_number', 4);
        $this->assertSame('Join The Waitlist', $s4Day1->sticker_or_cta);
        $this->assertStringNotContainsString('Sticker:', (string) $s4Day1->on_screen_copy);

        // Merge healing preserved Day 2 S1's existing published status while healing copy & theme
        $healedDay2Slot1 = $ritualsDays[2]->slots->firstWhere('slot_number', 1);
        $this->assertSame(MonthlyStorySlot::STATUS_PUBLISHED, $healedDay2Slot1->status);
        $this->assertStringContainsString('Morning hook copy for Day 2', (string) $healedDay2Slot1->on_screen_copy);
    }

    // =========================================================================
    // 5. EMPTY-EXTRACT SAFETY GUARDRAIL & STREAMLINED MINIMALIST CALENDAR UI
    // =========================================================================

    public function test_empty_extract_pdf_is_rejected_on_apply_and_minimalist_calendar_ui_renders_cleanly(): void
    {
        $memoHtml = '<!DOCTYPE html><html><body><p>Laleen Beauty Salon Internal Memo — General team announcement with no scheduled days.</p></body></html>';
        $emptyPdf = $this->makeHtmlPdfUpload('Internal_Memo.pdf', $memoHtml);

        $analyze = $this->actingAs($this->superAdmin)
            ->post(route('kpi.content-calendar.pdf.analyze'), [
                'plan_pdf' => $emptyPdf,
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('days_count', 0)
            ->assertJsonPath('items_count', 0);

        // Backend strictly rejects applying a 0-day / 0-item parse result with HTTP 422
        $this->actingAs($this->superAdmin)
            ->postJson(route('kpi.content-calendar.pdf.import'), [
                'preview_token' => $analyze->json('preview_token'),
                'import_mode' => 'merge',
            ])
            ->assertStatus(422)
            ->assertJsonPath('ok', false);

        $this->assertSame(0, ContentPlanImport::count());

        // Seed 1 Salon story day and verify streamlined minimalist UI (Auto-Detect default, cycling pill, no noisy Stack header)
        $day = MonthlyStoryDay::create([
            'brand' => ContentCalendarBrand::SALON,
            'day_number' => 1,
            'scheduled_date' => '2026-12-27',
            'theme' => 'Hair Treatment',
            'stack_code' => '1A 2A 3A 4A 5A',
            'dm_keyword' => 'HAIR',
        ]);
        MonthlyStorySlot::create([
            'monthly_story_day_id' => $day->id,
            'brand' => ContentCalendarBrand::SALON,
            'scheduled_date' => '2026-12-27',
            'slot_number' => 1,
            'scheduled_time' => '11:30 AM',
            'template_code' => '1A',
            'on_screen_copy' => 'Mirror-gloss keratin reset in 60 minutes.',
            'status' => MonthlyStorySlot::STATUS_PENDING,
        ]);

        $resp = $this->actingAs($this->superAdmin)
            ->get(route('kpi.content-calendar.index', [
                'brand' => ContentCalendarBrand::SALON,
                'month' => '2026-12',
                'tab' => 'stories',
            ]))
            ->assertOk();

        $resp->assertSee('Auto-Detect (Recommended)')
            ->assertSee('Expand All')
            ->assertSee('DM: HAIR')
            ->assertSee('js-mcc-slot-status-select', false)
            ->assertDontSee('Stack: 1A 2A 3A 4A 5A');
    }
}
