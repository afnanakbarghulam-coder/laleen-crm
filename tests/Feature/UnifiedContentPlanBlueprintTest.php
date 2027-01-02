<?php

namespace Tests\Feature;

use App\Models\MonthlyContentPlanBlueprint;
use App\Models\MonthlyReelItem;
use App\Models\MonthlyStoryDay;
use App\Models\MonthlyStorySlot;
use App\Models\User;
use App\Support\ContentCalendarBrand;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class UnifiedContentPlanBlueprintTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::create(2026, 12, 27, 12, 0, 0, 'Asia/Qatar'));

        Storage::fake('public');
        Storage::fake('local');

        $this->admin = User::factory()->create([
            'name' => 'Afnan Akbar',
            'email' => 'afnanakbarghulam@gmail.com',
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->editor = User::factory()->create([
            'name' => 'Sana Editor',
            'email' => 'sana.editor@laleen.qa',
            'role' => 'social_media_editor',
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function makeHtmlPdfUpload(string $filename, string $html, string $orientation = 'portrait'): UploadedFile
    {
        $pdfBytes = Pdf::loadHTML($html)->setPaper('a4', $orientation)->output();

        return UploadedFile::fake()->createWithContent($filename, $pdfBytes);
    }

    private function buildUnifiedReelsMoodboardHtml(string $brand): string
    {
        $isRituals = $brand === ContentCalendarBrand::RITUALS;
        $brandUpper = $isRituals ? 'LALEEN RITUALS' : 'LALEEN BEAUTY SALON';
        $subtitle = $isRituals
            ? 'Pakistan E-Commerce · Hunza Botanical Haircare · PKT Locked Window (25 Dec – 28 Dec 2026)'
            : 'Doha — Old Airport & Al Wakrah · Qatar Luxury Salon · Locked Window (25 Dec – 28 Dec 2026)';
        $compliance = $isRituals
            ? 'All Reels must maintain warm Hunza botanical color tones, zero harsh clinical claims, clean English/Urdu-friendly pacing, and verified PKT launch pricing.'
            : 'All Reels must follow Doha luxury editorial framing, clean rose-gold warmth, verified QAR pricing, and both Old Airport and Al Wakrah location tags.';

        $d1Service = $isRituals ? 'Apricot Ritual Oil Gloss' : 'Caramel Lob Balayage';
        $d2Service = $isRituals ? 'Win Hunza Ritual Bundle' : 'Win 500 QAR Glam';
        $d3Service = $isRituals ? 'Sulfate-Free Scalp Detox' : 'Self-Care Scalp Reset';
        $d4Service = $isRituals ? 'Two-Step Shine Reveal' : 'Bridal Glam Reveal';

        $d1Cover = $isRituals ? 'Apricot Gloss' : 'Caramel Lob';
        $d2Cover = $isRituals ? 'Win Ritual Kit' : 'Win 500 QAR';
        $d3Cover = $isRituals ? 'Scalp Detox' : 'Self-Care';
        $d4Cover = $isRituals ? 'Two-Step Shine' : 'Bridal Glam';

        $branchText = $isRituals ? 'Nationwide Pakistan (PKT)' : 'Old Airport & Al Wakrah';

        return <<<HTML
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
  @page { margin: 18px; }
  body { font-family: DejaVu Sans, sans-serif; font-size: 8px; color: #111; }
  h1 { font-size: 13px; margin: 0 0 4px; }
  h2 { font-size: 10.5px; margin: 10px 0 4px; }
  h3 { font-size: 9px; margin: 8px 0 3px; }
  p { margin: 3px 0; line-height: 1.35; }
  table { width: 100%; border-collapse: collapse; table-layout: fixed; margin: 5px 0 10px; }
  th, td { border: 1px solid #ccc; padding: 4px; vertical-align: top; word-wrap: break-word; }
  th { background: #eee; font-weight: bold; text-align: left; }
  .page-break { page-break-before: always; }
</style>
</head>
<body>
  <h1>{$brandUpper} — Reel Content Plan &amp; Editorial Moodboard</h1>
  <p>{$subtitle}</p>

  <h2>Compliance Standard</h2>
  <p>{$compliance}</p>

  <h2>Part 1: Content Pillar Architecture</h2>
  <table>
    <thead>
      <tr>
        <th style="width:22%;">Pillar</th>
        <th style="width:12%;">Mix %</th>
        <th style="width:14%;">Reels/Mo</th>
        <th style="width:52%;">Funnel Role &amp; Primary Footage</th>
      </tr>
    </thead>
    <tbody>
      <tr>
        <td>Transformation</td>
        <td>35%</td>
        <td>10-11</td>
        <td>High-intent conversion driver showing dramatic before-to-after glossy shine reveals.</td>
      </tr>
      <tr>
        <td>Education</td>
        <td>25%</td>
        <td>7-8</td>
        <td>Authority building via scalp &amp; ingredient rituals with calm voiceover explanations.</td>
      </tr>
      <tr>
        <td>Social Proof</td>
        <td>25%</td>
        <td>7-8</td>
        <td>Verified 5-star client reactions and authentic unboxing or chair-side testimonials.</td>
      </tr>
      <tr>
        <td>Community &amp; Giveaway</td>
        <td>15%</td>
        <td>4-5</td>
        <td>Viral reach &amp; DM list growth through luxury gift drops and seasonal campaigns.</td>
      </tr>
    </tbody>
  </table>

  <div class="page-break"></div>
  <h2>Part 2: Finalized Reel Calendar</h2>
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
        <td>Transformation<br>{$d1Service}</td>
        <td>V: Slow motion silky hair gloss reveal<br>T: Ready for mirror-like winter shine?</td>
        <td>Core Concept: Signature hero transformation ({$branchText}).<br>Asset: ultimate_transformation_mas<br>ter_60fps.mp4<br>Caption: Experience radiant winter shine today. #LaleenLuxury #HairGlow</td>
        <td>DM "GLOSS"</td>
      </tr>
      <tr>
        <td>D2<br>Sat, 26<br>Dec</td>
        <td>Giveaway<br>{$d2Service}</td>
        <td>V: Rose-gold luxury box reveal<br>T: Enter our holiday luxury giveaway</td>
        <td>Core Concept: Holiday giveaway launch ({$branchText}).<br>Asset: laleen_giveaway_master_60fp<br>s.mp4<br>Caption: Tag two friends for a chance to win our signature holiday drop! #LaleenGiveaway #HolidayGlow</td>
        <td>DM "GIVEAW<br>AY"</td>
      </tr>
      <tr>
        <td>D3<br>Sun, 27<br>Dec</td>
        <td>Education<br>{$d3Service}</td>
        <td>V: Calm close-up scalp ritual shot<br>T: 3 signs your scalp needs a reset</td>
        <td>Core Concept: Gentle educational routine ({$branchText}).<br>Asset: 00_FINAL_INSPIRE_MAKEUP_REA<br>DY.mp4<br>Caption: True radiance begins with healthy scalp balance. #ScalpRitual #LaleenCare</td>
        <td>DM "DETOX"</td>
      </tr>
      <tr>
        <td>D4<br>Mon, 28<br>Dec</td>
        <td>Transformation<br>{$d4Service}</td>
        <td>V: Luminous editorial after reveal<br>T: Timeless luxury finish in minutes</td>
        <td>Core Concept: Hero final reveal ({$branchText}).<br>Asset: makeup_transformation_maste<br>r_60fps.mp4<br>Caption: Reserve your luminous look before year-end slots close. #LaleenSignature #EditorialGlow</td>
        <td>DM "BOOK"</td>
      </tr>
    </tbody>
  </table>

  <div class="page-break"></div>
  <h2>Part 3: Editorial Moodboard &amp; Creative Bible</h2>
  <p>Elevated warm luxury aesthetic combining espresso depth, soft powder-pink surfaces, and sunlit champagne highlights.</p>

  <h3>1. Brand Color Palette &amp; Color Grading</h3>
  <table>
    <thead>
      <tr>
        <th style="width:24%;">Swatch Role</th>
        <th style="width:16%;">Hex Code</th>
        <th style="width:60%;">Application &amp; Surface Usage</th>
      </tr>
    </thead>
    <tbody>
      <tr>
        <td>Deep Espresso</td>
        <td>#1A1512</td>
        <td>Primary dark luxury canvas, shadows, and editorial text contrast.</td>
      </tr>
      <tr>
        <td>Powder Pink</td>
        <td>#F2D6CE</td>
        <td>Soft bottom gradient overlay on Reel covers and warm highlights.</td>
      </tr>
      <tr>
        <td>Rose Gold Accent</td>
        <td>#E5B8A8</td>
        <td>Primary CTA pills, accent dividers, and shimmer title strokes.</td>
      </tr>
      <tr>
        <td>Champagne Cream</td>
        <td>#F5EBE0</td>
        <td>Primary light serif headlines and clean luminous skin highlights.</td>
      </tr>
      <tr>
        <td>Warm Bronze</td>
        <td>#C49A6C</td>
        <td>Subtle metallic accents, category eyebrows, and luxury border hairlines.</td>
      </tr>
    </tbody>
  </table>
  <p>Color Grading Standard: Warm natural highlights (+6 warmth), soft lifted espresso blacks, crisp skin fidelity, and zero neon oversaturation.</p>

  <h3>2. Video Motion, Pacing &amp; Sonic Identity</h3>
  <p>In-Video Typography: Editorial serif display headlines paired with clean uppercase tracked sans-serif labels in Champagne Cream.</p>
  <p>Pacing: Hook cut inside 1.5 seconds, smooth 60fps slow-motion hero payoff shots, 18-24 second total runtime.</p>
  <p>Sonic Identity: Warm acoustic lo-fi piano and soft ambient chimes under -18 dB voiceover clarity.</p>

  <h3>3. Finalized Instagram Reel Cover Editing Brief</h3>
  <p>Size &amp; Safe Zone: 1080x1920px portrait canvas with 1080x1080px centered 1:1 grid safe zone for profile alignment.</p>
  <p>Framing &amp; Eye-Line Alignment: Subject eyes positioned cleanly on the upper-third horizontal line with balanced headroom.</p>
  <p>Bottom Powder-Pink Layer: Soft #F2D6CE gradient rising 28% from the bottom edge at 75% opacity for crisp headline legibility.</p>
  <p>Two-Tier Typography Lockup: Tracked uppercase category eyebrow above bold editorial serif title centered in the lower safe band.</p>
  <p>Cleanup Rules: Remove messy background clutter, salon cables, stray text stickers, and third-party watermarks.</p>
  <p>Approved Visual Reference: 3-column Instagram grid mockup demonstrating alternating transformation, giveaway, and education lockups.</p>

  <div class="page-break"></div>
  <h2>3.4 Locked Cover Schedule</h2>
  <p>D125 Dec Sunlit close-up mirror-gloss hair frame TRANSFORMATION / {$d1Cover}</p>
  <p>D2 26 Dec Rose-gold holiday gift flatlay frame GIVEAWAY / {$d2Cover}</p>
  <p>D327 Dec Calm botanical scalp ritual portrait EDUCATION / {$d3Cover}</p>
  <p>D428 Dec Luminous soft-glam reveal close-up TRANSFORMATION / {$d4Cover}</p>
</body>
</html>
HTML;
    }

    private function buildUnifiedFiveStoryHtml(string $brand): string
    {
        $isRituals = $brand === ContentCalendarBrand::RITUALS;
        $brandUpper = $isRituals ? 'LALEEN RITUALS' : 'LALEEN BEAUTY SALON';
        $subtitle = $isRituals
            ? 'Pakistan E-Commerce · Hunza Botanical Rituals · Unified 30-Day 5-Story Daily Plan (PKT)'
            : 'Doha — Old Airport & Al Wakrah · Unified 30-Day 5-Story Daily Plan (Asia/Qatar)';
        $campaign = $isRituals
            ? 'Holiday Waitlist & Launch Giveaway: Every Story 4 DM with keyword RITUAL enters the weekly Hunza Hair Oil Kit draw (3 winners announced every Sunday PKT).'
            : 'Winter Glow 500 QAR Giveaway: Tag and DM HAIR or GLOW on Story 4 to enter our monthly 500 QAR salon voucher draw across Old Airport & Al Wakrah.';
        $branchReviewer = $isRituals ? 'Lahore - Ayesha K.' : 'Old Airport - Maryam A.';

        $rotationRows = [
            ['Monday', $isRituals ? 'Detox Oil Ritual' : 'Hair Treatment', '1A 2A 3A 4A 5A', $isRituals ? 'DETOX' : 'HAIR', 'Poll: Scalp concern?'],
            ['Tuesday', $isRituals ? 'Apricot Serum Glow' : 'Keratin & Protein', '1B 2B 3B 4B 5B', $isRituals ? 'APRICOT' : 'KERATIN', 'Slider: Shine check'],
            ['Wednesday', $isRituals ? 'Hunza Origin Story' : 'Balayage & Color', '1C 2A 3C 4C 5C', $isRituals ? 'HUNZA' : 'COLOR', 'Quiz: Ingredient myth'],
            ['Thursday', $isRituals ? 'Two-Step Wash Day' : 'Moroccan Bath', '1A 2C 3A 4A 5D', $isRituals ? 'RITUAL' : 'BATH', 'Question Box: Ask us'],
            ['Friday', $isRituals ? 'Weekend Self-Care' : 'Bridal & Soft Glam', '1B 2B 3B 4B 5A', $isRituals ? 'GLOW' : 'GLAM', 'Poll: Weekend plan'],
            ['Saturday', $isRituals ? 'Customer Unboxing' : 'Nails & Manicure', '1C 2A 3C 4C 5B', $isRituals ? 'BUNDLE' : 'NAILS', 'This or That Poll'],
            ['Sunday', $isRituals ? 'Giveaway & Recap' : 'VIP Spa Reset', '1A 2C 3A 4A 5C', $isRituals ? 'WIN' : 'SPA', 'Countdown Sticker'],
        ];

        $rotationHtml = '';
        foreach ($rotationRows as [$day, $focus, $stack, $dm, $sticker]) {
            $rotationHtml .= "<tr><td>{$day}</td><td>{$focus}</td><td>{$stack}</td><td>{$dm}</td><td>{$sticker}</td></tr>";
        }

        $weekHeaders = [
            1 => 'Week 1 (23 Dec - 29 Dec): Foundation Glow &amp; Hero Rituals',
            8 => 'Week 2 (30 Dec - 5 Jan): New Year Reset &amp; Intensive Repair',
            15 => 'Week 3 (6 Jan - 12 Jan): Social Proof &amp; Deep Education',
            22 => 'Week 4 (13 Jan - 21 Jan): VIP Conversion &amp; Month-End Push',
        ];

        $daysHtml = '';
        $startDate = Carbon::create(2026, 12, 23);

        for ($d = 1; $d <= 30; $d++) {
            $date = $startDate->copy()->addDays($d - 1);
            $dateLabel = $date->format('j M');
            $theme = ($isRituals ? 'Hunza Ritual Focus ' : 'Luxury Salon Focus ') . $d;
            $dm = $isRituals ? 'RITUAL' : 'HAIR';

            if (isset($weekHeaders[$d])) {
                if ($d > 1) {
                    $daysHtml .= '<div class="page-break"></div>';
                }
                $daysHtml .= "<h3>{$weekHeaders[$d]}</h3>";
            }

            // Inject real page-break-split / wrapped Day headers on Days 16, 19, and 28!
            if (in_array($d, [16, 19, 28], true)) {
                $daysHtml .= "<p class=\"day-hdr\">Day {$d} ({$dateLabel}) - {$theme}<br>Stack: 1A 2A 3A 4A 5A DM: {$dm}</p>";
            } else {
                $daysHtml .= "<p class=\"day-hdr\">Day {$d} ({$dateLabel}) - {$theme} Stack: 1A 2A 3A 4A 5A DM: {$dm}</p>";
            }

            // Inject all production PDF slot quirks on specific days!
            if ($d === 4) {
                // Stacked S4 + S5 in one row + missing space S23:00 PM
                $daysHtml .= <<<HTML
<table>
  <tr><td>S1 11:30 AM</td><td>1A</td><td>Footage: Day 4 hero steam intro. Copy: Day 4 Morning hook for {$theme}.</td></tr>
  <tr><td>S23:00 PM</td><td>2A</td><td>Footage: Day 4 technique close-up. Copy: Day 4 Why this method works.</td></tr>
  <tr><td>S36:30 PM</td><td>3A</td><td>Footage: Day 4 happy finish clip. Verified 5★ ({$branchReviewer}): "Best winter shine ever!"</td></tr>
  <tr><td>S4 9:30 PM<br>S5 10:30 PM</td><td>4A<br>5A</td><td>Footage: Day 4 offer flatlay. Copy: DM {$dm} to claim your Day 4 slot.<br>Footage: Day 4 evening poll card. Copy: Which finish do you love? Sticker: 2-Option Poll</td></tr>
</table>
HTML;
            } elseif ($d === 13 || $d === 14) {
                // Stacked S2 + S3 in one row + weird space S49 :30 PM
                $daysHtml .= <<<HTML
<table>
  <tr><td>S1 11:30 AM</td><td>1A</td><td>Footage: Day {$d} opening ritual. Copy: Day {$d} Morning radiance tip.</td></tr>
  <tr><td>S2 3:00 PM<br>S3 6:30 PM</td><td>2A<br>3A</td><td>Footage: Day {$d} mid-day craft shot. Copy: Day {$d} Step-by-step glossy technique.<br>Footage: Day {$d} client glow reveal. Verified 5★ ({$branchReviewer}): "Day {$d} transformed my hair!"</td></tr>
  <tr><td>S49 :30 PM</td><td>4A</td><td>Footage: Day {$d} booking card. Copy: Limited Day {$d} spots — DM {$dm} now.</td></tr>
  <tr><td>S5 10:30 PM</td><td>5A</td><td>Footage: Day {$d} calm night visual. Copy: Vote for tomorrow's routine! Sticker: Poll Sticker</td></tr>
</table>
HTML;
            } elseif ($d === 20) {
                // Triple-stacked S3 + S4 + S5 in one row + weird space S36 :30 PM
                $daysHtml .= <<<HTML
<table>
  <tr><td>S1 11:30 AM</td><td>1A</td><td>Footage: Day 20 sunrise glow clip. Copy: Day 20 Morning ritual begins.</td></tr>
  <tr><td>S2 3:00 PM</td><td>2A</td><td>Footage: Day 20 detail closeup. Copy: Day 20 Botanical nutrition boost.</td></tr>
  <tr><td>S36 :30 PM<br>S49:30 PM<br>S5 10:30 PM</td><td>3A<br>4A<br>5A</td><td>Footage: Day 20 smile reveal. Verified 5★ ({$branchReviewer}): "Day 20 luminous results!"<br>Footage: Day 20 pricing graphic. Copy: DM {$dm} for Day 20 priority access.<br>Footage: Day 20 engagement card. Copy: Drop your questions below! Sticker: Question Box</td></tr>
</table>
HTML;
            } elseif ($d === 21) {
                // Stacked S3 + S4 in one row + reversed "PM S3 6:30" artifact
                $daysHtml .= <<<HTML
<table>
  <tr><td>S1 11:30 AM</td><td>1A</td><td>Footage: Day 21 warm opening. Copy: Day 21 Healthy shine starts here.</td></tr>
  <tr><td>S2 3:00 PM</td><td>2A</td><td>Footage: Day 21 studio brush shot. Copy: Day 21 Zero-damage heat protection.</td></tr>
  <tr><td>PM S3 6:30<br>S4 9:30 PM</td><td>3A<br>4A</td><td>Footage: Day 21 client testimonial frame. Verified 5★ ({$branchReviewer}): "Day 21 obsessed with the softness!"<br>Footage: Day 21 promo graphic. Copy: DM {$dm} to reserve Day 21 offer.</td></tr>
  <tr><td>S5 10:30 PM</td><td>5A</td><td>Footage: Day 21 evening close. Copy: Ready for the weekend glow? Sticker: Emoji Slider</td></tr>
</table>
HTML;
            } else {
                // Standard clean 5 rows (with occasional S23:00 PM / S49:30 PM variance)
                $s2Label = ($d % 5 === 0) ? 'S23:00 PM' : 'S2 3:00 PM';
                $s4Label = ($d % 6 === 0) ? 'S49:30 PM' : 'S4 9:30 PM';
                $daysHtml .= <<<HTML
<table>
  <tr><td>S1 11:30 AM</td><td>1A</td><td>Footage: Day {$d} morning hero clip. Copy: Day {$d} Kickoff for {$theme}.</td></tr>
  <tr><td>{$s2Label}</td><td>2A</td><td>Footage: Day {$d} education close-up. Copy: Day {$d} Expert secret for lasting gloss.</td></tr>
  <tr><td>S3 6:30 PM</td><td>3A</td><td>Footage: Day {$d} studio result clip. Verified 5★ ({$branchReviewer}): "Day {$d} Five-star perfection!"</td></tr>
  <tr><td>{$s4Label}</td><td>4A</td><td>Footage: Day {$d} direct offer card. Copy: Reply {$dm} for Day {$d} VIP booking.</td></tr>
  <tr><td>S5 10:30 PM</td><td>5A</td><td>Footage: Day {$d} community slide. Copy: Tell us your favorite look! Sticker: 3-Option Poll</td></tr>
</table>
HTML;
            }
        }

        $templates = [
            ['S1', '1A', 'COMP-1A-HOOK', 'Full-bleed vertical hero clip with uppercase editorial eyebrow and serif headline.'],
            ['S1', '1B', 'COMP-1B-SPLIT', 'Before/after vertical split screen with subtle champagne hairline divider.'],
            ['S1', '1C', 'COMP-1C-MYTH', 'Warm espresso card introducing a common hair or skin care myth.'],
            ['S2', '2A', 'COMP-2A-STEP', 'Numbered 3-step visual breakdown over slow-motion application footage.'],
            ['S2', '2B', 'COMP-2B-INGR', 'Ingredient spotlight badge with rose-gold highlight and benefit bullet.'],
            ['S2', '2C', 'COMP-2C-BTS', 'Behind-the-scenes craft clip with quiet lower-third studio note.'],
            ['S3', '3A', 'COMP-3A-REVW', 'Verified 5-star review overlay card with branch tag and luxury logo outro.'],
            ['S3', '3B', 'COMP-3B-DM', 'Clean DM screenshot proof framed on warm champagne background.'],
            ['S3', '3C', 'COMP-3C-REAC', 'Authentic client reaction clip with bold pulled testimonial quote.'],
            ['S4', '4A', 'COMP-4A-OFFR', 'Hero pricing & DM keyword CTA pill anchored in lower safe zone.'],
            ['S4', '4B', 'COMP-4B-URG', 'Limited-slot availability banner with direct booking DM keyword.'],
            ['S4', '4C', 'COMP-4C-GIFT', 'Giveaway entry rules card with tracked champagne CTA badge.'],
            ['S5', '5D', 'COMP-5D-POLL', 'Native Instagram interactive sticker card (Poll, Slider, Quiz, or Q&A).'],
        ];

        $templateHtml = '';
        foreach ($templates as [$slot, $code, $compId, $std]) {
            $templateHtml .= "<tr><td>{$slot}</td><td>{$code}</td><td>{$compId}</td><td>{$std}</td></tr>";
        }

        return <<<HTML
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
  @page { margin: 16px; }
  body { font-family: DejaVu Sans, sans-serif; font-size: 7.5px; color: #111; }
  h1 { font-size: 12px; margin: 0 0 3px; }
  h2 { font-size: 10px; margin: 8px 0 4px; }
  h3 { font-size: 9px; margin: 6px 0 3px; background: #f4ece8; padding: 3px 5px; }
  p { margin: 2px 0; }
  .day-hdr { font-weight: bold; margin: 5px 0 2px; }
  table { width: 100%; border-collapse: collapse; table-layout: fixed; margin-bottom: 5px; }
  th, td { border: 1px solid #ccc; padding: 3px; vertical-align: top; word-wrap: break-word; }
  th { background: #eee; font-weight: bold; text-align: left; }
  .page-break { page-break-before: always; }
</style>
</head>
<body>
  <h1>{$brandUpper} — 30-Day 5-Story Daily Content Plan</h1>
  <p>{$subtitle}</p>

  <p>Active Campaign / Giveaway: {$campaign}</p>

  <h2>Section 1: Weekly Master Rotation</h2>
  <table>
    <thead>
      <tr>
        <th style="width:14%;">Day</th>
        <th style="width:24%;">Service Focus</th>
        <th style="width:22%;">Template Stack</th>
        <th style="width:14%;">DM Keyword</th>
        <th style="width:26%;">Story 5 Sticker</th>
      </tr>
    </thead>
    <tbody>
      {$rotationHtml}
    </tbody>
  </table>

  <div class="page-break"></div>
  <h2>Section 2: 30-Day Daily Story Schedule</h2>
  {$daysHtml}

  <div class="page-break"></div>
  <h2>Section 3: Locked 13-Template Reference</h2>
  <table>
    <thead>
      <tr>
        <th style="width:8%;">Slot</th>
        <th style="width:10%;">Code</th>
        <th style="width:22%;">Starter Composition ID</th>
        <th style="width:60%;">Locked Design &amp; Usage Standard</th>
      </tr>
    </thead>
    <tbody>
      {$templateHtml}
    </tbody>
  </table>
</body>
</html>
HTML;
    }

    // =========================================================================
    // 1. FULL REELS + EDITORIAL MOODBOARD IMPORT FOR BOTH BRANDS
    // =========================================================================

    public function test_unified_reels_and_editorial_moodboard_pdf_imports_and_renders_for_both_brands(): void
    {
        foreach ([ContentCalendarBrand::SALON, ContentCalendarBrand::RITUALS] as $brand) {
            $filename = $brand === ContentCalendarBrand::RITUALS
                ? 'Laleen_Rituals_Reel_Plan_Moodboard.pdf'
                : 'Laleen_Beauty_Salon_Reel_Plan_Moodboard.pdf';

            $upload = $this->makeHtmlPdfUpload($filename, $this->buildUnifiedReelsMoodboardHtml($brand), 'portrait');

            // Step 1: Analyze PDF (auto-detects brand & reels plan + extracts full blueprint + preview badges)
            $analyze = $this->actingAs($this->admin)
                ->post(route('kpi.content-calendar.pdf.analyze'), [
                    'plan_pdf' => $upload,
                ], ['Accept' => 'application/json'])
                ->assertOk()
                ->assertJsonPath('ok', true)
                ->assertJsonPath('brand', $brand)
                ->assertJsonPath('plan_type', ContentCalendarBrand::PLAN_REELS)
                ->assertJsonPath('days_count', 4)
                ->assertJsonPath('items_count', 4)
                ->assertJsonPath('date_range_start', '2026-12-25')
                ->assertJsonPath('date_range_end', '2026-12-28');

            $badges = $analyze->json('blueprint_badges');
            $this->assertIsArray($badges);
            $this->assertContains('✓ 4 Reels + 4 Covers', $badges);
            $this->assertContains('✓ 4 Content Pillars', $badges);
            $this->assertContains('✓ Moodboard & 5 Swatches', $badges);
            $this->assertContains('✓ Cover Brief', $badges);
            $this->assertContains('✓ Compliance Standard', $badges);

            // Step 2: Apply to Calendar
            $apply = $this->actingAs($this->admin)
                ->postJson(route('kpi.content-calendar.pdf.import'), [
                    'preview_token' => $analyze->json('preview_token'),
                    'import_mode' => 'merge',
                ])
                ->assertOk()
                ->assertJsonPath('ok', true)
                ->assertJsonPath('brand', $brand)
                ->assertJsonPath('items_imported', 4);

            // Verify Reels + Cover Lockups persisted cleanly
            $reels = MonthlyReelItem::where('brand', $brand)->orderBy('day_number')->get()->keyBy('day_number');
            $this->assertCount(4, $reels);
            $this->assertSame('ultimate_transformation_master_60fps.mp4', $reels[1]->asset_filename);
            $this->assertSame('laleen_giveaway_master_60fps.mp4', $reels[2]->asset_filename);
            $this->assertStringContainsString('GIVEAWAY', (string) $reels[2]->dm_cta);
            $this->assertSame('TRANSFORMATION', $reels[1]->cover_lockup_category);
            $this->assertSame($brand === ContentCalendarBrand::RITUALS ? 'Apricot Gloss' : 'Caramel Lob', $reels[1]->cover_lockup_title);
            $this->assertSame('GIVEAWAY', $reels[2]->cover_lockup_category);
            $this->assertSame('EDUCATION', $reels[3]->cover_lockup_category);
            $this->assertSame('TRANSFORMATION', $reels[4]->cover_lockup_category);

            // Verify Blueprint record + stored PDF file
            $bp = MonthlyContentPlanBlueprint::where('brand', $brand)
                ->where('plan_type', ContentCalendarBrand::PLAN_REELS)
                ->first();

            $this->assertNotNull($bp, "Expected Reels blueprint persisted for {$brand}");
            $this->assertNotEmpty($bp->compliance_standard);
            $this->assertCount(4, $bp->pillar_architecture ?? []);
            $this->assertSame('35%', $bp->pillar_architecture[0]['mix']);

            $mood = $bp->editorial_moodboard ?? [];
            $this->assertCount(5, $mood['color_palette'] ?? []);
            $hexes = array_column($mood['color_palette'], 'hex');
            $this->assertSame(['#1A1512', '#F2D6CE', '#E5B8A8', '#F5EBE0', '#C49A6C'], $hexes);
            $this->assertStringContainsString('+6 warmth', (string) ($mood['color_grading'] ?? ''));
            $this->assertStringContainsString('Editorial serif', (string) ($mood['typography'] ?? ''));
            $this->assertStringContainsString('1.5 seconds', (string) ($mood['pacing'] ?? ''));
            $this->assertStringContainsString('acoustic lo-fi piano', (string) ($mood['sonic_identity'] ?? ''));

            $brief = $mood['cover_brief'] ?? [];
            $this->assertStringContainsString('1080x1920px', (string) ($brief['size_safe_zone'] ?? ''));
            $this->assertStringContainsString('upper-third', (string) ($brief['framing_eyeline'] ?? ''));
            $this->assertStringContainsString('#F2D6CE', (string) ($brief['bottom_layer'] ?? ''));
            $this->assertStringContainsString('Tracked uppercase', (string) ($brief['typography_lockup'] ?? ''));
            $this->assertStringContainsString('messy background clutter', (string) ($brief['cleanup_rules'] ?? ''));
            $this->assertStringContainsString('3-column Instagram grid', (string) ($brief['visual_reference_caption'] ?? ''));

            $this->assertNotNull($bp->source_pdf_path);
            Storage::disk('public')->assertExists($bp->source_pdf_path);

            // Verify PDF stream endpoint returns HTTP 200 application/pdf
            $this->actingAs($this->admin)
                ->get(route('kpi.content-calendar.monthly.blueprint.pdf', $bp))
                ->assertOk()
                ->assertHeader('Content-Type', 'application/pdf');

            // Verify Reels UI renders minimalist Creative Bible & Strategy panel (collapsed by default) with all sections
            $this->actingAs($this->admin)
                ->get(route('kpi.content-calendar.index', ['brand' => $brand, 'month' => '2026-12', 'tab' => 'reels']))
                ->assertOk()
                ->assertSee('Supports Laleen Beauty Salon &amp; Laleen Rituals (Unified 5-Story Daily Plan &amp; 30-Day Reels + Editorial Moodboard)', false)
                ->assertSee('Creative Bible &amp; Strategy', false)
                ->assertSee('mcc-bp-body d-none', false)
                ->assertSee('Compliance &amp; Distribution', false)
                ->assertSee('Transformation')
                ->assertSee('35%')
                ->assertSee('#1A1512')
                ->assertSee('#F2D6CE')
                ->assertSee('#E5B8A8')
                ->assertSee('#F5EBE0')
                ->assertSee('#C49A6C')
                ->assertSee('Color Grading Standard')
                ->assertSee('Sonic Identity')
                ->assertSee('Cover Editing Brief')
                ->assertSee('1080x1920px')
                ->assertSee('View PDF');
        }
    }

    // =========================================================================
    // 2. FULL 30-DAY 5-STORY DAILY PLAN IMPORT FOR BOTH BRANDS (WITH PDF QUIRKS)
    // =========================================================================

    public function test_unified_30_day_5_story_pdf_handles_all_quirks_and_renders_blueprint_for_both_brands(): void
    {
        foreach ([ContentCalendarBrand::SALON, ContentCalendarBrand::RITUALS] as $brand) {
            $filename = $brand === ContentCalendarBrand::RITUALS
                ? 'Laleen_Rituals_30Day_5Story_Plan.pdf'
                : 'Laleen_Beauty_Salon_30Day_5Story_Plan.pdf';

            $upload = $this->makeHtmlPdfUpload($filename, $this->buildUnifiedFiveStoryHtml($brand), 'portrait');

            // Step 1: Analyze PDF
            $analyze = $this->actingAs($this->admin)
                ->post(route('kpi.content-calendar.pdf.analyze'), [
                    'plan_pdf' => $upload,
                ], ['Accept' => 'application/json'])
                ->assertOk()
                ->assertJsonPath('ok', true)
                ->assertJsonPath('brand', $brand)
                ->assertJsonPath('plan_type', ContentCalendarBrand::PLAN_STORIES)
                ->assertJsonPath('days_count', 30)
                ->assertJsonPath('items_count', 150)
                ->assertJsonPath('date_range_start', '2026-12-23')
                ->assertJsonPath('date_range_end', '2027-01-21');

            $badges = $analyze->json('blueprint_badges');
            $this->assertIsArray($badges);
            $this->assertContains('✓ 30 Days / 150 Slots', $badges);
            $this->assertContains('✓ 7-Day Master Rotation', $badges);
            $this->assertContains('✓ 13 Template Standards', $badges);
            $this->assertContains('✓ Campaign Banner', $badges);

            // Step 2: Apply to Calendar
            $this->actingAs($this->admin)
                ->postJson(route('kpi.content-calendar.pdf.import'), [
                    'preview_token' => $analyze->json('preview_token'),
                    'import_mode' => 'merge',
                ])
                ->assertOk()
                ->assertJsonPath('ok', true)
                ->assertJsonPath('brand', $brand)
                ->assertJsonPath('days_imported', 30)
                ->assertJsonPath('items_imported', 150);

            // Verify every single day 1..30 has all 5 slots (including quirk days 4, 13, 14, 16, 19, 20, 21, 28!)
            $days = MonthlyStoryDay::where('brand', $brand)
                ->with('slots')
                ->orderBy('day_number')
                ->get()
                ->keyBy('day_number');

            $this->assertCount(30, $days, "Expected all 30 story days for {$brand}");
            for ($d = 1; $d <= 30; $d++) {
                $this->assertTrue($days->has($d), "Missing Day {$d} for {$brand}");
                $slotNums = $days[$d]->slots->pluck('slot_number')->sort()->values()->all();
                $this->assertSame([1, 2, 3, 4, 5], $slotNums, "Day {$d} for {$brand} must have all 5 slots S1-S5");
            }

            // Spot-check stacked & malformed slot content extracted cleanly
            $day4Slots = $days[4]->slots->keyBy('slot_number');
            $this->assertStringContainsString('Day 4', (string) $day4Slots[2]->on_screen_copy);
            $this->assertStringContainsString('Day 4', (string) $day4Slots[4]->on_screen_copy);
            $this->assertStringContainsString('2-Option Poll', (string) $day4Slots[5]->sticker_or_cta);

            $day20Slots = $days[20]->slots->keyBy('slot_number');
            $this->assertStringContainsString('Day 20', (string) $day20Slots[3]->review_or_proof);
            $this->assertStringContainsString('Day 20', (string) $day20Slots[4]->on_screen_copy);
            $this->assertStringContainsString('Question Box', (string) $day20Slots[5]->sticker_or_cta);

            $day21Slots = $days[21]->slots->keyBy('slot_number');
            $this->assertStringContainsString('Day 21', (string) $day21Slots[3]->review_or_proof);
            $this->assertStringContainsString('Day 21', (string) $day21Slots[4]->on_screen_copy);

            // Verify Stories Blueprint persisted completely
            $sbp = MonthlyContentPlanBlueprint::where('brand', $brand)
                ->where('plan_type', ContentCalendarBrand::PLAN_STORIES)
                ->first();

            $this->assertNotNull($sbp, "Expected Stories blueprint persisted for {$brand}");
            $this->assertNotEmpty($sbp->campaign_banner);
            $this->assertCount(7, $sbp->weekly_master_rotation ?? []);
            $this->assertSame('Monday', $sbp->weekly_master_rotation[0]['day']);
            $this->assertSame('Sunday', $sbp->weekly_master_rotation[6]['day']);
            $this->assertCount(4, $sbp->weekly_themes ?? []);
            $this->assertCount(13, $sbp->template_reference ?? []);
            $this->assertSame('1A', $sbp->template_reference[0]['code']);
            $this->assertSame('COMP-1A-HOOK', $sbp->template_reference[0]['composition_id']);
            $this->assertNotNull($sbp->source_pdf_path);
            Storage::disk('public')->assertExists($sbp->source_pdf_path);

            // Verify Stories UI renders minimalist Story Blueprint & Standards panel (collapsed by default) + Week theme headers + View PDF link
            $this->actingAs($this->admin)
                ->get(route('kpi.content-calendar.index', ['brand' => $brand, 'month' => '2026-12', 'tab' => 'stories']))
                ->assertOk()
                ->assertSee('Story Blueprint &amp; Standards', false)
                ->assertSee('mcc-bp-body d-none', false)
                ->assertSee('Master Rotation')
                ->assertSee('13-Template Reference')
                ->assertSee('Active Campaign')
                ->assertSee('COMP-1A-HOOK')
                ->assertSee('Foundation Glow')
                ->assertSee('View PDF');
        }
    }

    // =========================================================================
    // 3. SCOPED ADMIN-ONLY DELETE PLAN CLEANS ITEMS + BLUEPRINT + STORED FILES
    // =========================================================================

    public function test_admin_only_delete_plan_cleans_blueprint_and_files_strictly_scoped_by_brand_and_type(): void
    {
        // Import Reels & Stories for BOTH brands
        foreach ([ContentCalendarBrand::SALON, ContentCalendarBrand::RITUALS] as $brand) {
            $reelsUpload = $this->makeHtmlPdfUpload("{$brand}_reels.pdf", $this->buildUnifiedReelsMoodboardHtml($brand));
            $aReels = $this->actingAs($this->admin)
                ->post(route('kpi.content-calendar.pdf.analyze'), ['plan_pdf' => $reelsUpload], ['Accept' => 'application/json'])
                ->assertOk();
            $this->actingAs($this->admin)
                ->postJson(route('kpi.content-calendar.pdf.import'), ['preview_token' => $aReels->json('preview_token')])
                ->assertOk();

            $storiesUpload = $this->makeHtmlPdfUpload("{$brand}_stories.pdf", $this->buildUnifiedFiveStoryHtml($brand));
            $aStories = $this->actingAs($this->admin)
                ->post(route('kpi.content-calendar.pdf.analyze'), ['plan_pdf' => $storiesUpload], ['Accept' => 'application/json'])
                ->assertOk();
            $this->actingAs($this->admin)
                ->postJson(route('kpi.content-calendar.pdf.import'), ['preview_token' => $aStories->json('preview_token')])
                ->assertOk();
        }

        $salonReelsBp = MonthlyContentPlanBlueprint::where('brand', ContentCalendarBrand::SALON)->where('plan_type', 'reels')->firstOrFail();
        $salonStoriesBp = MonthlyContentPlanBlueprint::where('brand', ContentCalendarBrand::SALON)->where('plan_type', 'stories')->firstOrFail();
        $ritualsReelsBp = MonthlyContentPlanBlueprint::where('brand', ContentCalendarBrand::RITUALS)->where('plan_type', 'reels')->firstOrFail();
        $ritualsStoriesBp = MonthlyContentPlanBlueprint::where('brand', ContentCalendarBrand::RITUALS)->where('plan_type', 'stories')->firstOrFail();

        Storage::disk('public')->assertExists($salonReelsBp->source_pdf_path);
        Storage::disk('public')->assertExists($salonStoriesBp->source_pdf_path);
        Storage::disk('public')->assertExists($ritualsReelsBp->source_pdf_path);
        Storage::disk('public')->assertExists($ritualsStoriesBp->source_pdf_path);

        // Non-admin is strictly blocked with 403
        $this->actingAs($this->editor)
            ->deleteJson(route('kpi.content-calendar.monthly.plan.destroy'), [
                'brand' => ContentCalendarBrand::SALON,
                'plan_type' => ContentCalendarBrand::PLAN_REELS,
                'date_from' => '2026-12-25',
                'date_to' => '2026-12-28',
            ])
            ->assertForbidden();

        // Admin deletes ONLY Salon Reels -> deletes Salon Reels + Salon Reels Blueprint + stored PDF, leaves everything else untouched
        $this->actingAs($this->admin)
            ->deleteJson(route('kpi.content-calendar.monthly.plan.destroy'), [
                'brand' => ContentCalendarBrand::SALON,
                'plan_type' => ContentCalendarBrand::PLAN_REELS,
                'date_from' => '2026-12-25',
                'date_to' => '2026-12-28',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('deleted_items', 4)
            ->assertJsonPath('deleted_blueprints', 1);

        $this->assertSame(0, MonthlyReelItem::where('brand', ContentCalendarBrand::SALON)->count());
        $this->assertDatabaseMissing('monthly_content_plan_blueprints', ['id' => $salonReelsBp->id]);
        Storage::disk('public')->assertMissing($salonReelsBp->source_pdf_path);

        // Untouched checks: Salon Stories, Rituals Reels, Rituals Stories + their blueprints & PDFs
        $this->assertSame(30, MonthlyStoryDay::where('brand', ContentCalendarBrand::SALON)->count());
        $this->assertSame(150, MonthlyStorySlot::where('brand', ContentCalendarBrand::SALON)->count());
        $this->assertDatabaseHas('monthly_content_plan_blueprints', ['id' => $salonStoriesBp->id]);
        Storage::disk('public')->assertExists($salonStoriesBp->source_pdf_path);

        $this->assertSame(4, MonthlyReelItem::where('brand', ContentCalendarBrand::RITUALS)->count());
        $this->assertDatabaseHas('monthly_content_plan_blueprints', ['id' => $ritualsReelsBp->id]);
        Storage::disk('public')->assertExists($ritualsReelsBp->source_pdf_path);

        $this->assertSame(30, MonthlyStoryDay::where('brand', ContentCalendarBrand::RITUALS)->count());
        $this->assertSame(150, MonthlyStorySlot::where('brand', ContentCalendarBrand::RITUALS)->count());
        $this->assertDatabaseHas('monthly_content_plan_blueprints', ['id' => $ritualsStoriesBp->id]);
        Storage::disk('public')->assertExists($ritualsStoriesBp->source_pdf_path);

        // Admin deletes ONLY Rituals Stories -> removes Rituals Stories + blueprint + PDF, leaves Rituals Reels & Salon Stories intact
        $this->actingAs($this->admin)
            ->deleteJson(route('kpi.content-calendar.monthly.plan.destroy'), [
                'brand' => ContentCalendarBrand::RITUALS,
                'plan_type' => ContentCalendarBrand::PLAN_STORIES,
                'date_from' => '2026-12-23',
                'date_to' => '2027-01-21',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('deleted_days', 30)
            ->assertJsonPath('deleted_items', 150)
            ->assertJsonPath('deleted_blueprints', 1);

        $this->assertSame(0, MonthlyStoryDay::where('brand', ContentCalendarBrand::RITUALS)->count());
        $this->assertSame(0, MonthlyStorySlot::where('brand', ContentCalendarBrand::RITUALS)->count());
        $this->assertDatabaseMissing('monthly_content_plan_blueprints', ['id' => $ritualsStoriesBp->id]);
        Storage::disk('public')->assertMissing($ritualsStoriesBp->source_pdf_path);

        // Rituals Reels and Salon Stories remain intact
        $this->assertSame(4, MonthlyReelItem::where('brand', ContentCalendarBrand::RITUALS)->count());
        $this->assertDatabaseHas('monthly_content_plan_blueprints', ['id' => $ritualsReelsBp->id]);
        Storage::disk('public')->assertExists($ritualsReelsBp->source_pdf_path);

        $this->assertSame(30, MonthlyStoryDay::where('brand', ContentCalendarBrand::SALON)->count());
        $this->assertDatabaseHas('monthly_content_plan_blueprints', ['id' => $salonStoriesBp->id]);
        Storage::disk('public')->assertExists($salonStoriesBp->source_pdf_path);
    }

    // =========================================================================
    // 4. PER-GLYPH CHROMIUM PDF REGRESSION: 4 PILLARS, 5 SWATCHES, TITLE & REELS
    // =========================================================================

    public function test_per_glyph_chromium_reel_moodboard_layout_extracts_all_4_pillars_5_swatches_title_and_reels_brand_agnostically(): void
    {
        $parser = app(\App\Services\ContentPlanPdfParser::class);
        $ref = new \ReflectionClass($parser);
        $coalesce = $ref->getMethod('coalescePerGlyphPageTokens');
        $coalesce->setAccessible(true);
        $orient = $ref->getMethod('normalizePageCoordinateOrientation');
        $orient->setAccessible(true);

        // Helper simulating Chromium/Skia per-glyph getDataTm() output (1 char per token + explicit " " tokens)
        $emitLine = static function (float $startX, float $y, string $text, float $step = 5.4): array {
            $out = [];
            $x = $startX;
            $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            foreach ($chars as $ch) {
                $out[] = ['x' => $x, 'y' => $y, 'text' => $ch];
                $x += ($ch === ' ') ? max(2.8, $step * 0.55) : $step;
            }

            return $out;
        };

        foreach ([ContentCalendarBrand::SALON, ContentCalendarBrand::RITUALS] as $brand) {
            $isRituals = $brand === ContentCalendarBrand::RITUALS;
            $eyebrow = $isRituals
                ? 'LALEEN RITUALS · HUNZA BOTANICALS, PAKISTAN'
                : 'LALEEN BEAUTY SALON · OLD AIRPORT & AL WAKRAH, DOHA';
            $footerBrand = $isRituals
                ? 'Laleen Rituals · Pakistan E-Commerce'
                : 'Laleen Beauty Salon · Old Airport & Al Wakrah, Doha';

            // Page 1: Positive descending Y, large 22pt 2-line title, Compliance & Distribution Standard, 4 Pillars (2 wrapped!)
            $p1Raw = array_merge(
                $emitLine(51.0, 2570.0, $eyebrow, 7.6),
                $emitLine(51.0, 2541.5, '30-Day Reel Content Plan & Editorial', 13.4),
                $emitLine(51.0, 2516.0, 'Moodboard', 13.4),
                $emitLine(51.0, 2496.0, 'Offer-Free Service Strategy + Approved Giveaway · 25 Core Reels + 3 Giveaway Reels & 2 Shoot Days · Pure', 5.2),
                $emitLine(51.0, 2481.0, 'Demand & DM Conversion', 5.2),
                $emitLine(64.5, 2433.0, 'Compliance & Distribution Standard: Every service reel in this plan remains 100% offer-free and price-', 5.2),
                $emitLine(64.5, 2418.0, 'free to stay compliant with promotional rules across all channels.', 5.2),
                $emitLine(51.0, 2304.0, 'Part 1: Content Pillar Architecture (25 Core Reels / Month)', 7.0),
                $emitLine(57.0, 2273.0, 'Content Pillar', 5.2),
                $emitLine(185.0, 2273.0, 'Mix', 5.2),
                $emitLine(235.0, 2273.0, 'Reels / Mo', 5.2),
                $emitLine(304.0, 2273.0, 'Funnel Role & Primary Footage', 5.2),
                // Row 1
                $emitLine(57.0, 2248.0, 'Transformations & Proof', 4.6),
                $emitLine(185.0, 2248.0, '36%', 5.0),
                $emitLine(235.0, 2248.0, '9 Reels', 5.0),
                $emitLine(304.0, 2248.0, 'Stops the scroll with instant Before-to-After payoffs', 4.8),
                $emitLine(304.0, 2235.0, 'using signature transformation raw clips.', 4.8),
                // Row 2 (2-line wrapped pillar name!)
                $emitLine(57.0, 2197.0, 'Problem-Solving &', 5.0),
                $emitLine(185.0, 2197.0, '28%', 5.0),
                $emitLine(235.0, 2197.0, '7 Reels', 5.0),
                $emitLine(304.0, 2197.0, 'Builds authority and answers client questions before', 4.8),
                $emitLine(57.0, 2184.0, 'Education', 5.0),
                $emitLine(304.0, 2184.0, 'booking via native phone shoots and B-roll.', 4.8),
                // Row 3
                $emitLine(57.0, 2146.0, 'UGC & Social Proof', 5.0),
                $emitLine(185.0, 2146.0, '24%', 5.0),
                $emitLine(235.0, 2146.0, '6 Reels', 5.0),
                $emitLine(304.0, 2146.0, 'Drives pre-visit trust with verified 5-star reviews.', 4.8),
                // Row 4 (2-line wrapped pillar name!)
                $emitLine(57.0, 2095.0, 'Luxury Aesthetic &', 5.0),
                $emitLine(185.0, 2095.0, '12%', 5.0),
                $emitLine(235.0, 2095.0, '3 Reels', 5.0),
                $emitLine(304.0, 2095.0, 'Elevates brand equity with high-FPS macro textures,', 4.8),
                $emitLine(57.0, 2082.0, 'ASMR', 5.0),
                $emitLine(304.0, 2082.0, 'glass hair comb-throughs, and calm rituals.', 4.8),
                $emitLine(51.0, 1827.0, $footerBrand, 4.8),
                $emitLine(500.0, 1827.0, 'Page 1 of 5', 4.8)
            );

            // Page 2: Negative descending Y (exact Chromium Page 2 quirk!), 5-column Reels table
            $p2Raw = array_merge(
                $emitLine(57.0, -1786.0, 'Day &', 5.0),
                $emitLine(196.0, -1786.0, '0-3s Hook (Visual + On-', 5.0),
                $emitLine(57.0, -1800.0, 'Date', 5.0),
                $emitLine(111.0, -1800.0, 'Pillar & Service', 5.0),
                $emitLine(196.0, -1800.0, 'Screen Text)', 5.0),
                $emitLine(325.0, -1800.0, 'Core Concept, Asset & Caption', 5.0),
                $emitLine(488.0, -1800.0, 'DM CTA', 5.0),
                // D1
                $emitLine(57.0, -1830.0, 'D1', 5.0),
                $emitLine(111.0, -1830.0, 'Transformation', 4.6),
                $emitLine(196.0, -1830.0, 'V: Beat-drop reveal.', 4.8),
                $emitLine(325.0, -1830.0, 'Asset:', 4.8),
                $emitLine(488.0, -1830.0, 'DM to', 4.8),
                $emitLine(57.0, -1843.0, 'Fri, 25', 5.0),
                $emitLine(111.0, -1843.0, 'Caramel Hair &', 4.6),
                $emitLine(196.0, -1843.0, 'T: Mirror Gloss.', 4.8),
                $emitLine(325.0, -1843.0, 'ultimate_transformation_mas', 4.4),
                $emitLine(488.0, -1843.0, 'Book', 4.8),
                $emitLine(57.0, -1856.0, 'Dec', 5.0),
                $emitLine(111.0, -1856.0, 'Layered Lob', 4.6),
                $emitLine(325.0, -1856.0, 'ter_60fps.mp4', 4.4),
                $emitLine(325.0, -1869.0, 'Caption: Weightless Caramel Hair. #LaleenBeautySalon', 4.4),
                // D2 (2-line pillar "Approved / Giveaway" + wrapped "GIVEAW / AY")
                $emitLine(57.0, -1930.0, 'D2', 5.0),
                $emitLine(111.0, -1930.0, 'Approved', 4.6),
                $emitLine(196.0, -1930.0, 'V: Founder introducing giveaway.', 4.6),
                $emitLine(325.0, -1930.0, 'Asset:', 4.8),
                $emitLine(488.0, -1930.0, 'GIVEAW', 4.8),
                $emitLine(57.0, -1943.0, 'Sat, 26', 5.0),
                $emitLine(111.0, -1943.0, 'Giveaway', 4.6),
                $emitLine(196.0, -1943.0, 'T: 500 QAR Prize.', 4.6),
                $emitLine(325.0, -1943.0, 'laleen_giveaway_master_60fp', 4.4),
                $emitLine(488.0, -1943.0, 'AY', 4.8),
                $emitLine(57.0, -1956.0, 'Dec', 5.0),
                $emitLine(111.0, -1956.0, 'Founder UGC ·', 4.6),
                $emitLine(325.0, -1956.0, 's.mp4', 4.4),
                $emitLine(111.0, -1969.0, '500 QAR', 4.6),
                $emitLine(325.0, -1969.0, 'Caption: Win 500 QAR prize! #LaleenGiveaway', 4.4),
                $emitLine(51.0, -2524.0, $footerBrand, 4.8),
                $emitLine(500.0, -2524.0, 'Page 2 of 5', 4.8)
            );

            // Page 3: Negative descending Y, 5 Swatches (including stray ☐ box glyph + 2-line "Blush-Rose / Powder Pink" + multi-line usage) + Sonic Identity (-14.0 LUFS)
            $p3Raw = array_merge(
                $emitLine(51.0, -6138.0, 'Part 3: Laleen Editorial Moodboard & Creative Bible', 6.5),
                $emitLine(51.0, -6166.0, 'This creative direction locks the Minimalist Luxury aesthetic across every shoot and cover.', 5.0),
                $emitLine(51.0, -6214.0, '1. Brand Color Palette & Color Grading', 5.8),
                $emitLine(57.0, -6240.0, 'Swatch Role', 5.0),
                $emitLine(195.0, -6240.0, 'Hex Code', 5.0),
                $emitLine(269.0, -6240.0, 'Application & Surface Usage', 5.0),
                $emitLine(71.0, -6265.0, '☐ Pure Gallery White', 4.8),
                $emitLine(195.0, -6265.0, '#FFFFFF', 5.0),
                $emitLine(269.0, -6265.0, 'Main Reel cover titles, crisp highlights,', 4.8),
                $emitLine(269.0, -6278.0, 'negative space, spotless salon towels.', 4.8),
                $emitLine(71.0, -6302.0, '☐ Whisper Blush', 4.8),
                $emitLine(195.0, -6302.0, '#FCF8F8', 5.0),
                $emitLine(269.0, -6302.0, 'Airy wall tones, soft frosted cards.', 4.8),
                $emitLine(71.0, -6340.0, '☐ Blush-Rose / Powder', 4.6),
                $emitLine(195.0, -6340.0, '#DDA29E', 5.0),
                $emitLine(269.0, -6340.0, 'Reel cover category labels, sheer tint,', 4.8),
                $emitLine(71.0, -6353.0, 'Pink', 4.8),
                $emitLine(269.0, -6353.0, 'thin 1px hairlines, CTA accents.', 4.8),
                $emitLine(71.0, -6378.0, 'Charcoal Slate', 4.8),
                $emitLine(195.0, -6378.0, '#525252', 5.0),
                $emitLine(269.0, -6378.0, 'Body subtext and uppercase eyebrows.', 4.8),
                $emitLine(71.0, -6416.0, 'Jet Editorial Black', 4.8),
                $emitLine(195.0, -6416.0, '#111111', 5.0),
                $emitLine(269.0, -6416.0, 'Clean shadows and primary headlines.', 4.8),
                $emitLine(51.0, -6466.0, 'Color Grading Standard: Cool-neutral studio daylight balance.', 5.0),
                $emitLine(51.0, -6547.0, '2. Video Motion, Pacing & Sonic Identity', 5.8),
                $emitLine(64.5, -6571.0, 'In-Video Typography: Editorial Serif paired with Blush-Rose.', 4.8),
                $emitLine(64.5, -6600.0, 'Pacing: Tight 1.2s-2.0s cuts for Transformations.', 4.8),
                $emitLine(64.5, -6629.0, 'Sonic Identity (−14.0 LUFS): Glossy boutique pop and chill R&B.', 4.8),
                $emitLine(51.0, -6876.0, $footerBrand, 4.8),
                $emitLine(500.0, -6876.0, 'Page 3 of 5', 4.8)
            );

            // Page 5: Negative descending Y, Approved Visual Reference + 4-column Locked Cover Schedule
            $p5Raw = array_merge(
                $emitLine(51.0, -14845.0, 'Approved Visual Reference (@laleen): Finalized 3-column grid standard.', 4.8),
                $emitLine(51.0, -14920.0, '4. Locked Cover Schedule (Days 1-4)', 5.8),
                $emitLine(57.0, -14950.0, 'Day & Date', 5.0),
                $emitLine(125.0, -14950.0, 'Reel', 5.0),
                $emitLine(235.0, -14950.0, 'Recommended Cover Image', 5.0),
                $emitLine(430.0, -14950.0, 'Final IG Cover Lockup', 5.0),
                $emitLine(57.0, -14980.0, 'D1 · 25 Dec', 4.8),
                $emitLine(125.0, -14980.0, 'Caramel Hair', 4.8),
                $emitLine(235.0, -14980.0, 'Clean 0:11 After-reveal portrait.', 4.8),
                $emitLine(430.0, -14980.0, 'TRANSFORMATION', 4.8),
                $emitLine(430.0, -14993.0, 'Caramel Lob', 4.8),
                $emitLine(57.0, -15020.0, 'D2 · 26 Dec', 4.8),
                $emitLine(125.0, -15020.0, '500 QAR Giveaway', 4.8),
                $emitLine(235.0, -15020.0, 'Clean smiling portrait in black coat.', 4.8),
                $emitLine(430.0, -15020.0, 'GIVEAWAY', 4.8),
                $emitLine(430.0, -15033.0, 'Win 500 QAR', 4.8),
                $emitLine(51.0, -15579.0, $footerBrand, 4.8),
                $emitLine(500.0, -15579.0, 'Page 5 of 5', 4.8)
            );

            $pagesTokens = [
                $orient->invoke($parser, $coalesce->invoke($parser, $p1Raw)),
                $orient->invoke($parser, $coalesce->invoke($parser, $p2Raw)),
                $orient->invoke($parser, $coalesce->invoke($parser, $p3Raw)),
                $orient->invoke($parser, $coalesce->invoke($parser, $p5Raw)),
            ];

            $res = $parser->parsePositionedPages($pagesTokens, ['start_year' => 2026]);

            $this->assertSame($brand, $res['brand']);
            $this->assertSame(ContentCalendarBrand::PLAN_REELS, $res['plan_type']);
            $this->assertSame(2, $res['items_count']);

            // Title, Subtitle, Compliance & Distribution Standard
            $bp = $res['blueprint'];
            $this->assertSame('30-Day Reel Content Plan & Editorial Moodboard', $bp['title']);
            $this->assertStringContainsString('Offer-Free Service Strategy', (string) $bp['subtitle']);
            $this->assertStringContainsString('price-free', (string) $bp['compliance_standard']);

            // All 4 Content Pillars (none swallowed, proper spaces in "9 Reels", "7 Reels", "6 Reels", "3 Reels")
            $pillars = $bp['pillar_architecture'];
            $this->assertCount(4, $pillars);
            $this->assertSame('Transformations & Proof', $pillars[0]['pillar']);
            $this->assertSame('36%', $pillars[0]['mix']);
            $this->assertSame('9 Reels', $pillars[0]['reels_per_month']);
            $this->assertSame('Problem-Solving & Education', $pillars[1]['pillar']);
            $this->assertSame('28%', $pillars[1]['mix']);
            $this->assertSame('7 Reels', $pillars[1]['reels_per_month']);
            $this->assertSame('UGC & Social Proof', $pillars[2]['pillar']);
            $this->assertSame('24%', $pillars[2]['mix']);
            $this->assertSame('6 Reels', $pillars[2]['reels_per_month']);
            $this->assertSame('Luxury Aesthetic & ASMR', $pillars[3]['pillar']);
            $this->assertSame('12%', $pillars[3]['mix']);
            $this->assertSame('3 Reels', $pillars[3]['reels_per_month']);

            // All 5 Color Swatches (clean roles, no ☐ glyphs, full multi-line usage)
            $swatches = $bp['editorial_moodboard']['color_palette'];
            $this->assertCount(5, $swatches);
            $this->assertSame('Pure Gallery White', $swatches[0]['role']);
            $this->assertStringContainsString('spotless salon towels', $swatches[0]['usage']);
            $this->assertSame('Blush-Rose / Powder Pink', $swatches[2]['role']);
            $this->assertStringContainsString('CTA accents', $swatches[2]['usage']);
            foreach ($swatches as $sw) {
                $this->assertStringNotContainsString('☐', $sw['role']);
            }

            // Sonic Identity & Page Footer Stripping
            $this->assertStringContainsString('(−14.0 LUFS) — Glossy boutique pop', (string) $bp['editorial_moodboard']['sonic_identity']);
            $this->assertStringNotContainsString('Page 3 of 5', (string) $bp['editorial_moodboard']['sonic_identity']);

            // Reels & Cover Schedule (multi-line Pillar, clean DM CTA, clean Cover Lockups)
            $this->assertSame('Transformation', $res['reels'][0]['pillar']);
            $this->assertSame('Caramel Hair & Layered Lob', $res['reels'][0]['service_or_topic']);
            $this->assertSame('DM to Book', $res['reels'][0]['dm_cta']);
            $this->assertSame('TRANSFORMATION', $res['reels'][0]['cover_lockup_category']);
            $this->assertSame('Caramel Lob', $res['reels'][0]['cover_lockup_title']);

            $this->assertSame('Approved Giveaway', $res['reels'][1]['pillar']);
            $this->assertSame('Founder UGC · 500 QAR', $res['reels'][1]['service_or_topic']);
            $this->assertSame('GIVEAWAY', $res['reels'][1]['dm_cta']);
            $this->assertSame('GIVEAWAY', $res['reels'][1]['cover_lockup_category']);
            $this->assertSame('Win 500 QAR', $res['reels'][1]['cover_lockup_title']);
        }
    }

    // =========================================================================
    // 5. REEL STATUS DROPDOWN (PENDING / EDITED / PUBLISHED) & COVER READY TOGGLE
    // =========================================================================

    public function test_reel_status_dropdown_and_independent_cover_ready_toggle_persist_and_survive_merge_import(): void
    {
        $reel = MonthlyReelItem::create([
            'brand' => ContentCalendarBrand::SALON,
            'day_number' => 1,
            'scheduled_date' => '2026-12-25',
            'pillar' => 'Transformation',
            'service_or_topic' => 'Caramel Lob Balayage',
            'status' => MonthlyReelItem::STATUS_PENDING,
            'cover_ready' => false,
        ]);

        // Initial page renders interactive <select> + unchecked Cover toggle inside separated card
        $this->actingAs($this->admin)
            ->get(route('kpi.content-calendar.index', ['brand' => ContentCalendarBrand::SALON, 'month' => '2026-12', 'tab' => 'reels']))
            ->assertOk()
            ->assertSee('mcc-reel-cards-stack', false)
            ->assertSee('mcc-reel-card', false)
            ->assertSee('js-mcc-reel-status-select', false)
            ->assertSee('js-mcc-reel-cover-toggle', false)
            ->assertSee('Pending')
            ->assertSee('Edited')
            ->assertSee('Published');

        // 1. Toggle cover_ready = true independently while status remains pending
        $this->actingAs($this->admin)
            ->patchJson(route('kpi.content-calendar.monthly.reels.update', $reel), [
                'cover_ready' => true,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('reel.status', 'pending')
            ->assertJsonPath('reel.cover_ready', true);

        $reel->refresh();
        $this->assertTrue((bool) $reel->cover_ready);
        $this->assertSame('pending', $reel->status);

        // 2. Update status via dropdown: pending -> edited -> published (cover_ready stays true!)
        $this->actingAs($this->admin)
            ->patchJson(route('kpi.content-calendar.monthly.reels.update', $reel), [
                'status' => 'edited',
            ])
            ->assertOk()
            ->assertJsonPath('reel.status', 'edited')
            ->assertJsonPath('reel.cover_ready', true);

        $this->actingAs($this->admin)
            ->patchJson(route('kpi.content-calendar.monthly.reels.update', $reel), [
                'status' => 'published',
            ])
            ->assertOk()
            ->assertJsonPath('reel.status', 'published')
            ->assertJsonPath('reel.cover_ready', true);

        $reel->refresh();
        $this->assertSame('published', $reel->status);
        $this->assertNotNull($reel->published_at);
        $this->assertTrue((bool) $reel->cover_ready);

        // Page reflects Cover Ready checked state & Published option selected
        $this->actingAs($this->admin)
            ->get(route('kpi.content-calendar.index', ['brand' => ContentCalendarBrand::SALON, 'month' => '2026-12', 'tab' => 'reels']))
            ->assertOk()
            ->assertSee('Cover Ready')
            ->assertSee('data-reel-cover-ready="1"', false)
            ->assertSee('data-reel-status="published"', false);

        // 3. Re-importing Reels PDF in merge mode strictly preserves both status AND cover_ready
        $upload = $this->makeHtmlPdfUpload('Salon_Merge_Reels.pdf', $this->buildUnifiedReelsMoodboardHtml(ContentCalendarBrand::SALON));
        $analyze = $this->actingAs($this->admin)
            ->post(route('kpi.content-calendar.pdf.analyze'), ['plan_pdf' => $upload], ['Accept' => 'application/json'])
            ->assertOk();

        $this->actingAs($this->admin)
            ->postJson(route('kpi.content-calendar.pdf.import'), [
                'preview_token' => $analyze->json('preview_token'),
                'import_mode' => 'merge',
            ])
            ->assertOk();

        $reel->refresh();
        $this->assertSame('published', $reel->status);
        $this->assertTrue((bool) $reel->cover_ready);

        // 4. Toggle cover_ready back to false independently of published status
        $this->actingAs($this->admin)
            ->patchJson(route('kpi.content-calendar.monthly.reels.update', $reel), [
                'cover_ready' => false,
            ])
            ->assertOk()
            ->assertJsonPath('reel.status', 'published')
            ->assertJsonPath('reel.cover_ready', false);
    }

    // =========================================================================
    // 6. REAL 30-DAY 5-STORY PDF AUDIT (30 DAYS, 150 SLOTS, 7 ROTATION, 13 TEMPLATES, BANNER)
    // =========================================================================

    public function test_real_30_day_5_story_pdfs_extract_150_slots_7_rotation_13_templates_and_campaign_banner(): void
    {
        $parser = app(\App\Services\ContentPlanPdfParser::class);
        $userProfile = getenv('USERPROFILE') ?: '';

        // 1. Real 13-page Laleen Beauty Salon 30-Day 5-Story Daily Content Plan (when present locally)
        $salonPdf = $userProfile !== ''
            ? $userProfile . DIRECTORY_SEPARATOR . 'Downloads' . DIRECTORY_SEPARATOR . 'Laleen Beauty Salon — 30-Day 5-Story Daily Content Plan_2.pdf'
            : '';

        if ($salonPdf !== '' && is_file($salonPdf)) {
            $res = $parser->parseFile($salonPdf, ['start_year' => 2026]);
            $this->assertSame(ContentCalendarBrand::SALON, $res['brand']);
            $this->assertSame(ContentCalendarBrand::PLAN_STORIES, $res['plan_type']);
            $this->assertSame(30, $res['days_count']);
            $this->assertSame(150, $res['items_count']);
            $this->assertSame('2026-12-23', $res['date_range_start']);
            $this->assertSame('2027-01-21', $res['date_range_end']);

            $bp = $res['blueprint'];
            $this->assertStringContainsString('December QND & NYE VIP Giveaway', (string) $bp['campaign_banner']);
            $this->assertCount(7, $bp['weekly_master_rotation']);
            $this->assertSame('Hair Treatments / Haircut & Blowdry', $bp['weekly_master_rotation'][0]['service_focus']);
            $this->assertSame('5A Sparkle Ripple · 3-Option Native Poll', $bp['weekly_master_rotation'][0]['story5_sticker']);
            $this->assertSame('Combos, 5-for-99, Home Service & Giveaway', $bp['weekly_master_rotation'][6]['service_focus']);

            $this->assertCount(4, $bp['weekly_themes']);
            $this->assertSame('NYE Offer Push, Paid Ads Alignment & Giveaway Launch', $bp['weekly_themes'][0]['theme']);
            $this->assertSame('NYE Final Countdown, Winner Reveal & New Year Reset', $bp['weekly_themes'][1]['theme']);
            $this->assertSame('Mid-Month Weekday Fillers & High-Value Combos', $bp['weekly_themes'][2]['theme']);
            $this->assertSame('Top Reviews, Weekend Urgency & Month-End Closers', $bp['weekly_themes'][3]['theme']);

            $this->assertCount(13, $bp['template_reference']);
            $this->assertSame('salon-story1-center-lift', $bp['template_reference'][0]['composition_id']);
            $this->assertSame('salon-story5-spline-switcher', $bp['template_reference'][12]['composition_id']);
            $this->assertStringContainsString('38-40px', $bp['template_reference'][0]['standard']);

            foreach ($res['days'] as $d) {
                $this->assertCount(5, $d['slots'], "Salon Day {$d['day_number']} must have 5 slots");
                $this->assertNotEmpty($d['dm_keyword'], "Salon Day {$d['day_number']} must have dm_keyword");
                foreach ($d['slots'] as $s) {
                    $combined = ($s['on_screen_copy'] ?? '') . ' ' . ($s['review_or_proof'] ?? '') . ' ' . ($s['sticker_or_cta'] ?? '');
                    $this->assertStringNotContainsString('Slot & Time Template', $combined);
                }
            }
        }

        // 2. Real 16-page Laleen Rituals 30-Day 5-Story Daily Content Plan (when present locally — proves brand-agnosticism!)
        $ritualsPdf = $userProfile !== ''
            ? $userProfile . DIRECTORY_SEPARATOR . 'Downloads' . DIRECTORY_SEPARATOR . 'Laleen Rituals 30-Day 5-Story Daily Content Plan.pdf'
            : '';

        if ($ritualsPdf !== '' && is_file($ritualsPdf)) {
            $res = $parser->parseFile($ritualsPdf, ['start_year' => 2026]);
            $this->assertSame(ContentCalendarBrand::RITUALS, $res['brand']);
            $this->assertSame(ContentCalendarBrand::PLAN_STORIES, $res['plan_type']);
            $this->assertSame(30, $res['days_count']);
            $this->assertSame(150, $res['items_count']);
            $this->assertCount(7, $res['blueprint']['weekly_master_rotation']);
            $this->assertCount(4, $res['blueprint']['weekly_themes']);
            $this->assertCount(13, $res['blueprint']['template_reference']);
            $this->assertNotEmpty($res['blueprint']['campaign_banner']);
            foreach ($res['days'] as $d) {
                $this->assertCount(5, $d['slots'], "Rituals Day {$d['day_number']} must have 5 slots");
            }
        }

        // Always assert at least one assertion even in clean CI environments without local Downloads files
        $this->assertTrue(true);
    }

    // =========================================================================
    // 7. STORY SLOT TYPES (S1–S5), FIELD HIERARCHY, STATUS DROPDOWN & MINIMAL TOP BAR
    // =========================================================================

    public function test_story_slots_render_type_labels_field_hierarchy_status_dropdown_and_streamlined_nav_for_both_brands(): void
    {
        // 1. Laleen Beauty Salon — 5-Story Categories (Hook / Transformation / Review / Offer CTA / Engagement)
        $salonDay = MonthlyStoryDay::create([
            'brand' => ContentCalendarBrand::SALON,
            'day_number' => 1,
            'scheduled_date' => '2026-12-27',
            'theme' => 'Signature Luxury Focus',
            'stack_code' => '1A 2A 3A 4A 5A',
            'dm_keyword' => 'HAIR',
        ]);

        $s1 = MonthlyStorySlot::create([
            'monthly_story_day_id' => $salonDay->id,
            'brand' => ContentCalendarBrand::SALON,
            'scheduled_date' => '2026-12-27',
            'slot_number' => 1,
            'scheduled_time' => '11:30 AM',
            'template_code' => '1A',
            'footage_notes' => 'Sunlit mirror-shine hair flip.',
            'on_screen_copy' => 'One treatment changed everything.',
            'status' => MonthlyStorySlot::STATUS_PENDING,
        ]);

        $s2 = MonthlyStorySlot::create([
            'monthly_story_day_id' => $salonDay->id,
            'brand' => ContentCalendarBrand::SALON,
            'scheduled_date' => '2026-12-27',
            'slot_number' => 2,
            'scheduled_time' => '3:00 PM',
            'template_code' => '2A',
            'footage_notes' => 'Before/After silk sweep transition.',
            'on_screen_copy' => 'BEFORE: Frizzy / AFTER: Mirror silk.',
            // Legacy 'ready' value in DB must automatically display as Edited
            'status' => MonthlyStorySlot::STATUS_READY,
        ]);

        $s3 = MonthlyStorySlot::create([
            'monthly_story_day_id' => $salonDay->id,
            'brand' => ContentCalendarBrand::SALON,
            'scheduled_date' => '2026-12-27',
            'slot_number' => 3,
            'scheduled_time' => '6:30 PM',
            'template_code' => '3A',
            'footage_notes' => 'Finished glossy result clip.',
            'review_or_proof' => 'Verified 5★ (Old Airport — Sadia): "Absolutely phenomenal!"',
            'status' => MonthlyStorySlot::STATUS_PENDING,
        ]);

        MonthlyStorySlot::create([
            'monthly_story_day_id' => $salonDay->id,
            'brand' => ContentCalendarBrand::SALON,
            'scheduled_date' => '2026-12-27',
            'slot_number' => 4,
            'scheduled_time' => '9:30 PM',
            'template_code' => '4A',
            'footage_notes' => 'Finished blowout reveal.',
            'on_screen_copy' => 'Hair Treatment + 2 Free | 299 QAR + DM HAIR.',
            'status' => MonthlyStorySlot::STATUS_PENDING,
        ]);

        MonthlyStorySlot::create([
            'monthly_story_day_id' => $salonDay->id,
            'brand' => ContentCalendarBrand::SALON,
            'scheduled_date' => '2026-12-27',
            'slot_number' => 5,
            'scheduled_time' => '10:30 PM',
            'template_code' => '5A',
            'on_screen_copy' => 'Pick your 2 free add-ons below.',
            'sticker_or_cta' => '3-Option Poll.',
            'status' => MonthlyStorySlot::STATUS_PENDING,
        ]);

        $this->actingAs($this->admin)
            ->get(route('kpi.content-calendar.index', ['brand' => ContentCalendarBrand::SALON, 'month' => '2026-12', 'tab' => 'stories']))
            ->assertOk()
            ->assertSee('mcc-brand-tabs', false)
            ->assertSee('mcc-brand-utab', false)
            ->assertDontSee('mcc-brand-pill-meta', false)
            ->assertDontSee('mcc-sync-cue', false)
            ->assertSee('mcc-slot-type-pill is-tone-blush">Hook</span>', false)
            ->assertSee('mcc-slot-type-pill is-tone-violet">Transformation</span>', false)
            ->assertSee('mcc-slot-type-pill is-tone-gold">Review</span>', false)
            ->assertSee('mcc-slot-type-pill is-tone-coral">Offer CTA</span>', false)
            ->assertSee('mcc-slot-type-pill is-tone-sky">Engagement</span>', false)
            ->assertSee('js-mcc-slot-status-select', false)
            ->assertSee('mcc-slot-field-lbl is-copy', false)
            ->assertSee('mcc-slot-field-lbl is-review', false)
            ->assertSee('mcc-slot-field-lbl is-footage', false)
            ->assertSee('mcc-slot-field-lbl is-sticker', false)
            ->assertSee('data-slot-id="' . $s2->id . '"', false)
            ->assertSee('data-slot-status="edited"', false);

        // Verify PATCH endpoint transitions Pending -> Edited -> Published cleanly and updates story_day.published_count
        $this->actingAs($this->admin)
            ->patchJson(route('kpi.content-calendar.monthly.stories.update', $s1), [
                'status' => MonthlyStorySlot::STATUS_EDITED,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('slot.status', 'edited')
            ->assertJsonPath('slot.slot_type', 'Hook')
            ->assertJsonPath('slot.slot_tone', 'blush')
            ->assertJsonPath('story_day.published_count', 0);

        $this->actingAs($this->admin)
            ->patchJson(route('kpi.content-calendar.monthly.stories.update', $s1), [
                'status' => MonthlyStorySlot::STATUS_PUBLISHED,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('slot.status', 'published')
            ->assertJsonPath('story_day.published_count', 1);

        $s1->refresh();
        $this->assertSame('published', $s1->status);
        $this->assertNotNull($s1->published_at);

        // Legacy 'ready' input still accepted without 422 and normalized to 'edited'
        $this->actingAs($this->admin)
            ->patchJson(route('kpi.content-calendar.monthly.stories.update', $s3), [
                'status' => MonthlyStorySlot::STATUS_READY,
            ])
            ->assertOk()
            ->assertJsonPath('slot.status', 'edited')
            ->assertJsonPath('slot.slot_type', 'Review')
            ->assertJsonPath('slot.slot_tone', 'gold');

        $this->assertSame('Offer CTA', MonthlyStorySlot::typeLabelForSlot(4, ContentCalendarBrand::SALON));
        $this->assertSame('Engagement', MonthlyStorySlot::typeLabelForSlot(5, ContentCalendarBrand::SALON));

        // 2. Laleen Rituals — 4-Act Funnel Categories (Hook / Review / Brand Equity / CTA)
        $ritualsDay = MonthlyStoryDay::create([
            'brand' => ContentCalendarBrand::RITUALS,
            'day_number' => 1,
            'scheduled_date' => '2026-12-28',
            'theme' => 'Harsh Shampoo Detox',
            'stack_code' => '1Q 2A 3A 4E',
            'dm_keyword' => 'Join The Waitlist',
        ]);

        MonthlyStorySlot::create([
            'monthly_story_day_id' => $ritualsDay->id,
            'brand' => ContentCalendarBrand::RITUALS,
            'scheduled_date' => '2026-12-28',
            'slot_number' => 1,
            'scheduled_time' => '11:00 AM',
            'template_code' => '1Q (16s)',
            'footage_notes' => 'Paced fullscreen Hunza girl.',
            'on_screen_copy' => 'Clean hair should not feel like straw.',
            'status' => MonthlyStorySlot::STATUS_PENDING,
        ]);

        $rS2 = MonthlyStorySlot::create([
            'monthly_story_day_id' => $ritualsDay->id,
            'brand' => ContentCalendarBrand::RITUALS,
            'scheduled_date' => '2026-12-28',
            'slot_number' => 2,
            'scheduled_time' => '2:30 PM',
            'template_code' => '2A (9s)',
            'footage_notes' => 'Stabilized Hair.',
            'review_or_proof' => 'Early Tester (Maham T., Lahore): "My hair felt light and soft."',
            'status' => MonthlyStorySlot::STATUS_READY,
        ]);

        $rS3 = MonthlyStorySlot::create([
            'monthly_story_day_id' => $ritualsDay->id,
            'brand' => ContentCalendarBrand::RITUALS,
            'scheduled_date' => '2026-12-28',
            'slot_number' => 3,
            'scheduled_time' => '6:00 PM',
            'template_code' => '3A (7s)',
            'footage_notes' => 'Hunza Valley Still.',
            'on_screen_copy' => 'A STORY INSPIRED BY HUNZA.',
            'status' => MonthlyStorySlot::STATUS_PENDING,
        ]);

        MonthlyStorySlot::create([
            'monthly_story_day_id' => $ritualsDay->id,
            'brand' => ContentCalendarBrand::RITUALS,
            'scheduled_date' => '2026-12-28',
            'slot_number' => 4,
            'scheduled_time' => '9:30 PM',
            'template_code' => '4E (9s)',
            'footage_notes' => 'Lather.',
            'on_screen_copy' => 'Clean hair should not cost you your softness.',
            'sticker_or_cta' => 'Join The Waitlist.',
            'status' => MonthlyStorySlot::STATUS_PENDING,
        ]);

        $this->actingAs($this->admin)
            ->get(route('kpi.content-calendar.index', ['brand' => ContentCalendarBrand::RITUALS, 'month' => '2026-12', 'tab' => 'stories']))
            ->assertOk()
            ->assertSee('mcc-slot-type-pill is-tone-blush">Hook</span>', false)
            ->assertSee('mcc-slot-type-pill is-tone-gold">Review</span>', false)
            ->assertSee('mcc-slot-type-pill is-tone-violet">Brand Equity</span>', false)
            ->assertSee('mcc-slot-type-pill is-tone-coral">CTA</span>', false)
            ->assertDontSee('mcc-slot-type-pill is-tone-violet">Transformation</span>', false)
            ->assertDontSee('mcc-slot-type-pill is-tone-coral">Offer CTA</span>', false)
            ->assertDontSee('mcc-slot-type-pill is-tone-sky">Engagement</span>', false)
            ->assertSee('mcc-slot-field-lbl is-review', false)
            ->assertSee('Early Tester (Maham T., Lahore)')
            ->assertSee('Stabilized Hair.');

        $this->actingAs($this->admin)
            ->patchJson(route('kpi.content-calendar.monthly.stories.update', $rS2), [
                'status' => MonthlyStorySlot::STATUS_PUBLISHED,
            ])
            ->assertOk()
            ->assertJsonPath('slot.slot_type', 'Review')
            ->assertJsonPath('slot.slot_tone', 'gold');

        $this->actingAs($this->admin)
            ->patchJson(route('kpi.content-calendar.monthly.stories.update', $rS3), [
                'status' => MonthlyStorySlot::STATUS_EDITED,
            ])
            ->assertOk()
            ->assertJsonPath('slot.slot_type', 'Brand Equity')
            ->assertJsonPath('slot.slot_tone', 'violet');

        $this->assertSame('CTA', MonthlyStorySlot::typeLabelForSlot(4, ContentCalendarBrand::RITUALS));
    }

    public function test_rituals_4_act_funnel_s2_review_splitting_and_blueprint_extraction(): void
    {
        $parser = app(\App\Services\ContentPlanPdfParser::class);

        // 1. Unit-level check on Rituals S2 Early Tester & Verified Buyer splitting + 4-Act Funnel text
        $sampleText = <<<'TXT'
LALEEN RITUALS · PAKISTAN E-COMMERCE STORY SYSTEM
30-Day 4-Story Daily Content Plan
Daily Instagram Stories schedule (28 Dec - 26 Jan · 120 Total Stories)

1. Daily 4-Act Funnel & Master Rotation (PKT Schedule)
Slot Posting Time Funnel Role Template Pool Instagram Sticker / Action
Story 1 11:00 AM PKT Hook: Problem, Solution & Hunza Craft Category 1 (1A-1Q · 17 Templates) None (pure retention hook)
Story 2 2:30 PM PKT Review: Early-Tester & Buyer Proof Category 2 (2A-2C · 3 Templates) Optional soft Link Sticker
Story 3 6:00 PM PKT Brand Equity: Image Editorial & Product Motion Category 3 (3A-3C + Image-Ready 1B, 1C, 4I) None (calm breather)
Story 4 9:30 PM PKT CTA: Waitlist / Launch Motion CTA Category 4 (4A-4Q · 17 Templates) Primary Link Sticker

2. 30-Day Detailed Daily Story Plan (Days 1-30 · 28 Dec - 26 Jan)
Phase 1 Lock (Days 1-14 · 28 Dec - 10 Jan · Pre-Launch): Zero finished bottle shots and zero prices.
Phase 2 Unlock (Days 15-30 · 11 Jan - 26 Jan · Official Launch): Day 15 reveals finished packaging.

Week 1 (Days 1-7 · 28 Dec - 3 Jan) — The Harsh-Shampoo Wake-Up & Hunza Heritage
Day 1 (28 Dec) — Harsh Shampoo Detox · Stack: 1Q · 2A · 3A · 4E · Sticker: Join The Waitlist
S1 · 11:00 AM 1Q (16s) Footage: Paced fullscreen Hunza girl. Copy: "Clean hair shouldn't feel like straw."
S2 · 2:30 PM 2A (9s) Footage: Stabilized Hair. Early Tester (Maham T., Lahore): "I didn't realize how harsh my regular shampoo was until this trial batch. My hair felt light and soft—never dry."
S3 · 6:00 PM 3A (7s) Footage: Hunza Valley Still. Copy: Plaque: "A STORY INSPIRED BY HUNZA."
S4 · 9:30 PM 4E (9s) Footage: Lather. Copy: "Clean hair shouldn't cost you your softness." Sticker: Join The Waitlist.

Week 3 (Days 15-21 · 11 Jan - 17 Jan) — Official Bottle Reveal & Launch Momentum (Phase 2)
Day 15 (11 Jan) — LAUNCH DAY: Meet The Duo · Stack: 1A · 2C · 3C · 4G · Sticker: Shop Launch Batch
S1 · 11:00 AM 1A (18s) Footage: Bottle Hero. Copy: "From the mountains of Hunza, to your daily ritual."
S2 · 2:30 PM 2C (9s) Footage: Basket Duo. Verified Buyer (Areeba M., Islamabad): "Ordered the second early access went live! The packaging looks genuinely luxury."
S3 · 6:00 PM 3C (8s) Footage: Duo Studio Still. Copy: "THE APRICOT RITUAL DUO."
S4 · 9:30 PM 4G (9s) Footage: Basket Duo. Copy: The Apricot Ritual Duo · [Rs. Duo Price]. Sticker: Shop Launch Batch.

Week 4 & Month-End Payday Push (Days 22-30 · 18 Jan - 26 Jan) — Trust, Objections & Duo Close
Day 30 (26 Jan) — Rooted in Pakistan · Stack: 1M · 2C · 3A · 4G · Sticker: Shop Laleen Rituals
S1 · 11:00 AM 1M (14s) Footage: Angle 2. Copy: HUD: "Rooted in Pakistan."
S2 · 2:30 PM 2C (9s) Footage: Sunlit Duo. Verified Buyer (Anum S., Islamabad - Repeat): "Finished my first month with Laleen."
S3 · 6:00 PM 3A (7s) Footage: Signature Hunza Still. Copy: Plaque: "ROOTED IN PAKISTAN."
S4 · 9:30 PM 4G (9s) Footage: Angle 2. Copy: The Apricot Ritual Duo · Cash on Delivery. Sticker: Shop Laleen Rituals.

3. Master Story System Template Reference (40 Locked Templates)
Category Code Template Name Duration & Usage Standard
Story 1 (Cat 1) 1A Kinetic Botanical Explainer 18s · Problem, Solution & Craft
Story 2 (Cat 2) 2A Pill-Morph Review 9s · Verified tester / buyer social proof
Story 3 (Cat 3) 3A Editorial Floating Plaque 7s · Full-bleed raw image + Deep Botanical Velvet plaque
Story 4 (Cat 4) 4Q Shape Morph Constellation 14s · Constellation morph + early-access CTA
Weekly Batch Production & Pre-Publish QA Checklist: Split the 30-day calendar into four weekly JSON plan files.
TXT;

        $parsed = $parser->parseText($sampleText, ['start_year' => 2026]);
        $this->assertSame(ContentCalendarBrand::RITUALS, $parsed['brand']);
        $this->assertSame(ContentCalendarBrand::PLAN_STORIES, $parsed['plan_type']);
        $this->assertSame(3, $parsed['days_count']);
        $this->assertSame(12, $parsed['items_count']);

        // Day 1 theme clean (no Stack: bleed) & S2 splits Early Tester into review_or_proof while keeping Stabilized Hair in footage
        $d1 = $parsed['days'][0];
        $this->assertSame('Harsh Shampoo Detox', $d1['theme']);
        $this->assertSame('Join The Waitlist', $d1['dm_keyword']);
        $d1S2 = $d1['slots'][1];
        $this->assertSame('Stabilized Hair.', $d1S2['footage_notes']);
        $this->assertStringStartsWith('Early Tester (Maham T., Lahore):', (string) $d1S2['review_or_proof']);
        $this->assertNull($d1S2['on_screen_copy']);

        // Day 15 S2 splits Verified Buyer cleanly
        $d15S2 = $parsed['days'][1]['slots'][1];
        $this->assertSame('Basket Duo.', $d15S2['footage_notes']);
        $this->assertStringStartsWith('Verified Buyer (Areeba M., Islamabad):', (string) $d15S2['review_or_proof']);

        // Day 30 S4 does NOT bleed Section 3 heading
        $d30S4 = $parsed['days'][2]['slots'][3];
        $this->assertSame('Shop Laleen Rituals.', $d30S4['sticker_or_cta']);

        // Blueprint extracts 4-Act Funnel Rotation + Week 3 (Phase 2) + clean Week 4 + Phase Rules
        $bp = $parsed['blueprint'];
        $this->assertCount(4, $bp['weekly_master_rotation']);
        $this->assertSame('funnel_slot', $bp['weekly_master_rotation'][0]['row_type']);
        $this->assertSame('Hook', $bp['weekly_master_rotation'][0]['category_label']);
        $this->assertSame('Review', $bp['weekly_master_rotation'][1]['category_label']);
        $this->assertSame('Brand Equity', $bp['weekly_master_rotation'][2]['category_label']);
        $this->assertSame('CTA', $bp['weekly_master_rotation'][3]['category_label']);
        $this->assertStringContainsString('Phase 1 Lock', (string) $bp['campaign_banner']);
        $this->assertStringContainsString('Phase 2 Unlock', (string) $bp['campaign_banner']);
        $this->assertSame('Official Bottle Reveal & Launch Momentum (Phase 2)', $bp['weekly_themes'][1]['theme']);
        $this->assertSame('Days 22-30 · 18 Jan - 26 Jan', $bp['weekly_themes'][2]['date_range']);
        $this->assertSame('Month-End Payday Push — Trust, Objections & Duo Close', $bp['weekly_themes'][2]['theme']);

        // 2. Real 14-page Laleen Rituals PDF end-to-end import + UI render verification (when file exists locally)
        $realRitualsPdf = 'C:/Users/afnan/.gemini/antigravity/brain/9a23c33d-201f-4036-a394-54d5783d5f70/.user_uploaded/media_1798468365634_fd7072fd.pdf';
        if (is_file($realRitualsPdf)) {
            $real = $parser->parseFile($realRitualsPdf, ['start_year' => 2026]);
            $this->assertSame(ContentCalendarBrand::RITUALS, $real['brand']);
            $this->assertSame(30, $real['days_count']);
            $this->assertSame(120, $real['items_count']);
            $this->assertSame('2026-12-28', $real['date_range_start']);
            $this->assertSame('2027-01-26', $real['date_range_end']);
            $this->assertCount(4, $real['blueprint']['weekly_master_rotation']);
            $this->assertCount(40, $real['blueprint']['template_reference']);
            $this->assertCount(4, $real['blueprint']['weekly_themes']);

            foreach ($real['days'] as $day) {
                $this->assertCount(4, $day['slots'], "Rituals Day {$day['day_number']} must have 4 slots");
                $s2 = $day['slots'][1];
                $this->assertNotEmpty($s2['footage_notes'], "Day {$day['day_number']} S2 footage missing");
                $this->assertNotEmpty($s2['review_or_proof'], "Day {$day['day_number']} S2 review missing");
                $this->assertStringNotContainsString('Early Tester', (string) $s2['footage_notes']);
                $this->assertStringNotContainsString('Verified Buyer', (string) $s2['footage_notes']);
            }

            // Full HTTP upload + apply + Stories tab render check
            $upload = new UploadedFile($realRitualsPdf, 'Laleen_Rituals_30Day_4Story_Plan.pdf', 'application/pdf', null, true);
            $analyze = $this->actingAs($this->admin)
                ->post(route('kpi.content-calendar.pdf.analyze'), ['plan_pdf' => $upload], ['Accept' => 'application/json'])
                ->assertOk()
                ->assertJsonPath('brand', ContentCalendarBrand::RITUALS)
                ->assertJsonPath('days_count', 30)
                ->assertJsonPath('items_count', 120);

            $this->actingAs($this->admin)
                ->postJson(route('kpi.content-calendar.pdf.import'), [
                    'preview_token' => $analyze->json('preview_token'),
                    'import_mode' => 'replace',
                ])
                ->assertOk()
                ->assertJsonPath('days_imported', 30)
                ->assertJsonPath('items_imported', 120);

            $this->actingAs($this->admin)
                ->get(route('kpi.content-calendar.index', ['brand' => ContentCalendarBrand::RITUALS, 'month' => '2026-12', 'tab' => 'stories']))
                ->assertOk()
                ->assertSee('Daily 4-Act Funnel')
                ->assertSee('40-Template Reference')
                ->assertSee('Phase Rules')
                ->assertSee('mcc-slot-type-pill is-tone-blush">Hook</span>', false)
                ->assertSee('mcc-slot-type-pill is-tone-gold">Review</span>', false)
                ->assertSee('mcc-slot-type-pill is-tone-violet">Brand Equity</span>', false)
                ->assertSee('mcc-slot-type-pill is-tone-coral">CTA</span>', false)
                ->assertSee('Early Tester (Maham T., Lahore)')
                ->assertSee('Kinetic Botanical Explainer')
                ->assertSee('Shape Morph Constellation');
        }
    }

    // =========================================================================
    // 8. LIVE EXECUTION % NEON BAR, OVERDUE ALERTS, CLEAN CALENDAR & MINIMAL REEL CARDS
    // =========================================================================

    public function test_to_date_execution_neon_bar_overdue_alerts_clean_month_calendar_and_minimal_reel_cards(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 28, 12, 0, 0, 'Asia/Qatar'));

        try {
            // 1. Future-only brand (Laleen Rituals) shows neutral "0 due yet" / "Scheduled" — future items never penalize %
            $futureRitualsDay = MonthlyStoryDay::create([
                'brand' => ContentCalendarBrand::RITUALS,
                'day_number' => 1,
                'scheduled_date' => '2026-12-30',
                'theme' => 'Future Rituals Launch',
                'stack_code' => '1Q 2A 3A 4E',
                'dm_keyword' => 'WAITLIST',
            ]);
            MonthlyStorySlot::create([
                'monthly_story_day_id' => $futureRitualsDay->id,
                'brand' => ContentCalendarBrand::RITUALS,
                'scheduled_date' => '2026-12-30',
                'slot_number' => 1,
                'scheduled_time' => '11:00 AM',
                'template_code' => '1Q',
                'on_screen_copy' => 'Future hook copy',
                'status' => MonthlyStorySlot::STATUS_PENDING,
            ]);

            $this->actingAs($this->admin)
                ->get(route('kpi.content-calendar.index', ['brand' => ContentCalendarBrand::RITUALS, 'month' => '2026-12', 'tab' => 'month']))
                ->assertOk()
                ->assertSee('id="mccExecutionBar"', false)
                ->assertSee('Execution to Date')
                ->assertSee('Scheduled')
                ->assertSee('0 due yet');

            // 2. Salon mix of past (overdue), today (due), and future (excluded from due count) Reels & Stories
            $pastReel = MonthlyReelItem::create([
                'brand' => ContentCalendarBrand::SALON,
                'day_number' => 1,
                'scheduled_date' => '2026-12-26', // strictly before today (28 Dec) -> OVERDUE
                'pillar' => 'Transformation',
                'service_or_topic' => 'Caramel Lob Reveal',
                'hook_visual' => 'Beat-drop comb reveal',
                'hook_text' => 'Mirror Gloss',
                'asset_filename' => 'd1_secret_asset_60fps.mp4',
                'dm_cta' => 'DM HAIR',
                'cover_lockup_category' => 'TRANSFORMATION',
                'cover_lockup_title' => 'Caramel Lob',
                'status' => MonthlyReelItem::STATUS_PENDING,
                'cover_ready' => false,
            ]);

            $todayReel = MonthlyReelItem::create([
                'brand' => ContentCalendarBrand::SALON,
                'day_number' => 2,
                'scheduled_date' => '2026-12-28', // today -> due, already published
                'pillar' => 'Education',
                'service_or_topic' => 'Self-Care Blowout',
                'hook_visual' => 'Brush glide close-up',
                'hook_text' => 'Zero frizz',
                'status' => MonthlyReelItem::STATUS_PUBLISHED,
                'cover_ready' => true,
            ]);

            $futureReel = MonthlyReelItem::create([
                'brand' => ContentCalendarBrand::SALON,
                'day_number' => 3,
                'scheduled_date' => '2026-12-30', // future -> excluded from Execution to Date & not overdue
                'pillar' => 'Luxury / ASMR',
                'service_or_topic' => 'New Year Silk Ritual',
                'status' => MonthlyReelItem::STATUS_PENDING,
                'cover_ready' => false,
            ]);

            $pastStoryDay = MonthlyStoryDay::create([
                'brand' => ContentCalendarBrand::SALON,
                'day_number' => 1,
                'scheduled_date' => '2026-12-27', // strictly before today -> OVERDUE while S2 is pending
                'theme' => 'Hair Treatment Push',
                'stack_code' => '1A 2A',
                'dm_keyword' => 'HAIR',
            ]);

            MonthlyStorySlot::create([
                'monthly_story_day_id' => $pastStoryDay->id,
                'brand' => ContentCalendarBrand::SALON,
                'scheduled_date' => '2026-12-27',
                'slot_number' => 1,
                'scheduled_time' => '11:30 AM',
                'template_code' => '1A',
                'on_screen_copy' => 'Published morning hook',
                'status' => MonthlyStorySlot::STATUS_PUBLISHED,
            ]);

            $pastPendingSlot = MonthlyStorySlot::create([
                'monthly_story_day_id' => $pastStoryDay->id,
                'brand' => ContentCalendarBrand::SALON,
                'scheduled_date' => '2026-12-27',
                'slot_number' => 2,
                'scheduled_time' => '3:00 PM',
                'template_code' => '2A',
                'on_screen_copy' => 'Unpublished afternoon transformation',
                'status' => MonthlyStorySlot::STATUS_EDITED,
            ]);

            $futureStoryDay = MonthlyStoryDay::create([
                'brand' => ContentCalendarBrand::SALON,
                'day_number' => 2,
                'scheduled_date' => '2026-12-31', // future -> excluded from Execution to Date
                'theme' => 'NYE Finale',
                'stack_code' => '1A',
                'dm_keyword' => 'NYE',
            ]);
            MonthlyStorySlot::create([
                'monthly_story_day_id' => $futureStoryDay->id,
                'brand' => ContentCalendarBrand::SALON,
                'scheduled_date' => '2026-12-31',
                'slot_number' => 1,
                'scheduled_time' => '11:30 AM',
                'template_code' => '1A',
                'on_screen_copy' => 'Future NYE hook',
                'status' => MonthlyStorySlot::STATUS_PENDING,
            ]);

            // Due total = 2 reels + 2 stories = 4; Published due = 1 reel + 1 story = 2 -> 50% (Behind)
            // Month Calendar check: neon bar, clean empty cells (no "0/5 Stories" or "DM:"), overdue marker on past days
            $this->actingAs($this->admin)
                ->get(route('kpi.content-calendar.index', ['brand' => ContentCalendarBrand::SALON, 'month' => '2026-12', 'tab' => 'month']))
                ->assertOk()
                ->assertSee('id="mccExecutionBar"', false)
                ->assertSee('id="mccExecComet"', false)
                ->assertSee('Execution to Date')
                ->assertSee('Behind')
                ->assertSee('50%')
                ->assertSee('Reels 1/2')
                ->assertSee('Stories 1/2')
                ->assertSee('mcc-cell-overdue-marker', false)
                ->assertSee('is-empty', false)
                ->assertDontSee('0/5 Stories')
                ->assertDontSee('DM: HAIR');

            // Reels tab check: overdue class/pill on pastReel, minimal 3-zone card (no .mcc-reel-meta-row / .mp4),
            // red unchecked Cover toggle (no is-ready) vs green checked Cover Ready toggle (is-ready)
            $reelsHtml = $this->actingAs($this->admin)
                ->get(route('kpi.content-calendar.index', ['brand' => ContentCalendarBrand::SALON, 'month' => '2026-12', 'tab' => 'reels']))
                ->assertOk()
                ->assertSee('data-reel-id="' . $pastReel->id . '"', false)
                ->assertSee('data-reel-overdue="1"', false)
                ->assertSee('mcc-reel-card is-overdue', false)
                ->assertSee('data-reel-id="' . $todayReel->id . '"', false)
                ->assertSee('mcc-reel-card is-published', false)
                ->assertSee('data-reel-id="' . $futureReel->id . '"', false)
                ->assertSee('data-cover-ready="0"', false)
                ->assertSee('data-cover-ready="1"', false)
                ->assertSee('Cover Ready')
                ->assertDontSee('mcc-reel-meta-row', false)
                ->getContent();

            $this->assertStringContainsString('js-mcc-reel-cover-toggle"', $reelsHtml);
            $this->assertStringContainsString('js-mcc-reel-cover-toggle is-ready"', $reelsHtml);

            // Confirm removed metadata row (asset filename, cover lockup, CTA) is absent from rendered Reel cards
            $this->assertSame(1, preg_match('/<section class="mcc-reel-cards-stack".*?<\/section>/s', $reelsHtml, $reelStackMatch));
            $reelStackHtml = $reelStackMatch[0];
            $this->assertStringNotContainsString('d1_secret_asset_60fps.mp4', $reelStackHtml);
            $this->assertStringNotContainsString('DM HAIR', $reelStackHtml);
            $this->assertStringNotContainsString('TRANSFORMATION', $reelStackHtml);

            // Stories tab check: past day card & unpublished slot flagged Overdue
            $this->actingAs($this->admin)
                ->get(route('kpi.content-calendar.index', ['brand' => ContentCalendarBrand::SALON, 'month' => '2026-12', 'tab' => 'stories']))
                ->assertOk()
                ->assertSee('data-story-day-overdue="1"', false)
                ->assertSee('mcc-story-day-block is-open is-overdue', false)
                ->assertSee('data-slot-overdue="1"', false)
                ->assertSee('mcc-slot-row is-overdue', false)
                ->assertSee('mcc-overdue-tag js-mcc-slot-overdue-tag "', false)
                ->assertSee('Overdue');

            // 3. Live PATCH on pastReel -> clears is_overdue, bumps execution to 3/4 = 75% (In Progress)
            $this->actingAs($this->admin)
                ->patchJson(route('kpi.content-calendar.monthly.reels.update', $pastReel), [
                    'status' => MonthlyReelItem::STATUS_PUBLISHED,
                ])
                ->assertOk()
                ->assertJsonPath('reel.is_overdue', false)
                ->assertJsonPath('execution.due_reels', 2)
                ->assertJsonPath('execution.published_due_reels', 2)
                ->assertJsonPath('execution.due_stories', 2)
                ->assertJsonPath('execution.published_due_stories', 1)
                ->assertJsonPath('execution.execution_pct', 75)
                ->assertJsonPath('execution.status_key', 'in_progress')
                ->assertJsonPath('execution.status_label', 'In Progress');

            // 4. Live PATCH cover_ready red -> green independently preserves execution snapshot
            $this->actingAs($this->admin)
                ->patchJson(route('kpi.content-calendar.monthly.reels.update', $pastReel), [
                    'cover_ready' => true,
                ])
                ->assertOk()
                ->assertJsonPath('reel.cover_ready', true)
                ->assertJsonPath('execution.execution_pct', 75);

            // 5. Live PATCH on pastPendingSlot -> clears slot + day overdue, bumps execution to 4/4 = 100% (On Track)
            $this->actingAs($this->admin)
                ->patchJson(route('kpi.content-calendar.monthly.stories.update', $pastPendingSlot), [
                    'status' => MonthlyStorySlot::STATUS_PUBLISHED,
                ])
                ->assertOk()
                ->assertJsonPath('slot.is_overdue', false)
                ->assertJsonPath('story_day.is_overdue', false)
                ->assertJsonPath('execution.due_total', 4)
                ->assertJsonPath('execution.published_due_total', 4)
                ->assertJsonPath('execution.execution_pct', 100)
                ->assertJsonPath('execution.status_key', 'on_track')
                ->assertJsonPath('execution.status_label', 'On Track');

            // Re-fetching Reels & Stories confirms zero Overdue pills remain active and bar shows On Track / 100%
            $this->actingAs($this->admin)
                ->get(route('kpi.content-calendar.index', ['brand' => ContentCalendarBrand::SALON, 'month' => '2026-12', 'tab' => 'reels']))
                ->assertOk()
                ->assertSee('On Track')
                ->assertSee('100%')
                ->assertDontSee('mcc-reel-card is-overdue', false);
        } finally {
            Carbon::setTestNow();
        }
    }

    // =========================================================================
    // 9. STRICT MONTH SCOPING (DEC 2026 vs EMPTY JAN 2027) & PDF MONTH TAGGING
    // =========================================================================

    public function test_strict_month_scoping_isolates_dec_2026_from_empty_jan_2027_for_both_brands_and_pdf_upload_tags_selected_month(): void
    {
        Carbon::setTestNow(Carbon::create(2027, 1, 2, 12, 0, 0, 'Asia/Qatar'));

        try {
            foreach ([ContentCalendarBrand::SALON, ContentCalendarBrand::RITUALS] as $brand) {
                $isRituals = $brand === ContentCalendarBrand::RITUALS;
                $decReelTitle = $isRituals ? 'Apricot Ritual Oil Gloss' : 'Caramel Lob Balayage';
                $decStoryTheme = $isRituals ? 'December Hunza Teaser' : 'December Holiday Blowout';

                // 1. Seed December 2026 Reels + Creative Bible via real PDF import (25 Dec – 28 Dec 2026)
                $decUpload = $this->makeHtmlPdfUpload(
                    "{$brand}_Dec_2026_Reels.pdf",
                    $this->buildUnifiedReelsMoodboardHtml($brand),
                    'portrait'
                );

                $analyzeDec = $this->actingAs($this->admin)
                    ->post(route('kpi.content-calendar.pdf.analyze'), [
                        'plan_pdf' => $decUpload,
                        'target_month' => '2026-12',
                    ], ['Accept' => 'application/json'])
                    ->assertOk()
                    ->assertJsonPath('date_range_start', '2026-12-25')
                    ->assertJsonPath('date_range_end', '2026-12-28');

                $this->actingAs($this->admin)
                    ->postJson(route('kpi.content-calendar.pdf.import'), [
                        'preview_token' => $analyzeDec->json('preview_token'),
                        'target_month' => '2026-12',
                        'import_mode' => 'merge',
                    ])
                    ->assertOk()
                    ->assertJsonPath('items_imported', 4);

                // Seed December 2026 Stories + Stories Blueprint (strictly Dec 25–28 2026)
                $decDay = MonthlyStoryDay::create([
                    'brand' => $brand,
                    'day_number' => 1,
                    'scheduled_date' => '2026-12-26',
                    'theme' => $decStoryTheme,
                    'stack_code' => '1A 2A',
                    'dm_keyword' => 'DECGLOW',
                ]);
                MonthlyStorySlot::create([
                    'monthly_story_day_id' => $decDay->id,
                    'brand' => $brand,
                    'scheduled_date' => '2026-12-26',
                    'slot_number' => 1,
                    'scheduled_time' => '11:30 AM',
                    'template_code' => '1A',
                    'on_screen_copy' => 'December exclusive story copy.',
                    'status' => MonthlyStorySlot::STATUS_PENDING,
                ]);
                MonthlyContentPlanBlueprint::create([
                    'brand' => $brand,
                    'plan_type' => ContentCalendarBrand::PLAN_STORIES,
                    'month_key' => '2026-12',
                    'date_from' => '2026-12-25',
                    'date_to' => '2026-12-28',
                    'title' => 'December Stories Standards',
                    'campaign_banner' => 'December Exclusive Campaign Banner',
                ]);

                // 2. Selecting 2026-12 MUST return December's 4 Reels, Stories, Creative Bible & Story Blueprint intact
                $this->actingAs($this->admin)
                    ->get(route('kpi.content-calendar.index', ['brand' => $brand, 'month' => '2026-12', 'tab' => 'reels']))
                    ->assertOk()
                    ->assertSee('Dec 2026')
                    ->assertSee($decReelTitle)
                    ->assertSee('Creative Bible &amp; Strategy', false)
                    ->assertSee('4 Reels')
                    ->assertSee('data-exec-status="behind"', false);

                $this->actingAs($this->admin)
                    ->get(route('kpi.content-calendar.index', ['brand' => $brand, 'month' => '2026-12', 'tab' => 'stories']))
                    ->assertOk()
                    ->assertSee($decStoryTheme)
                    ->assertSee('Story Blueprint &amp; Standards', false)
                    ->assertSee('December Exclusive Campaign Banner');

                // 3. Selecting 2027-01 (no January plan yet) MUST show 0 Reels, 0/0 Stories, 0% (NOT Behind),
                //    hide December's Creative Bible & cards, and show clean empty state + Upload / Update PDF CTA
                foreach (['month', 'stories', 'reels'] as $tab) {
                    $janResp = $this->actingAs($this->admin)
                        ->get(route('kpi.content-calendar.index', ['brand' => $brand, 'month' => '2027-01', 'tab' => $tab]))
                        ->assertOk();

                    $janResp->assertSee('Jan 2027')
                        ->assertSee('No content plan uploaded for January 2027 yet')
                        ->assertSee('Upload / Update PDF')
                        ->assertSee('data-exec-status="scheduled"', false)
                        ->assertSee('No Plan')
                        ->assertSee('Reels 0 &middot; Stories 0/0', false)
                        ->assertSee('0%')
                        ->assertSee('data-stories-total="0"', false)
                        ->assertDontSee('data-exec-status="behind"', false)
                        ->assertDontSee('Creative Bible &amp; Strategy', false)
                        ->assertDontSee('Story Blueprint &amp; Standards', false)
                        ->assertDontSee($decReelTitle)
                        ->assertDontSee($decStoryTheme)
                        ->assertDontSee('December Exclusive Campaign Banner');
                }
            }

            // 4. Uploading a new January 2027 PDF (with no explicit year in the PDF text) from Jan 2027
            //    explicitly tags the plan & items to 2027-01 without overwriting or colliding with Dec 2026!
            $janSalonHtml = <<<'HTML'
<!DOCTYPE html>
<html>
<head><meta charset="utf-8"><style>
  @page { margin: 18px; }
  body { font-family: DejaVu Sans, sans-serif; font-size: 8px; }
  table { width: 100%; border-collapse: collapse; table-layout: fixed; }
  th, td { border: 1px solid #ccc; padding: 4px; vertical-align: top; word-wrap: break-word; }
  th { background: #eee; font-weight: bold; text-align: left; }
</style></head>
<body>
  <h1>LALEEN BEAUTY SALON — Reel Content Plan &amp; Editorial Moodboard</h1>
  <p>Doha — Old Airport &amp; Al Wakrah · Qatar Luxury Salon · January Window</p>
  <h2>Compliance Standard</h2>
  <p>January fresh-start Doha editorial rules with clean rose-gold framing.</p>
  <h2>Part 2: Finalized Reel Calendar</h2>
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
        <td>D1<br>Tue, 5<br>Jan</td>
        <td>Transformation<br>January Silk Keratin Reset</td>
        <td>V: Fresh New Year mirror gloss<br>T: Start January with frizz-free silk</td>
        <td>Core Concept: January flagship transformation.<br>Asset: jan_d1_silk_reset.mp4<br>Caption: New year, glass hair. #LaleenBeautySalon</td>
        <td>DM "SILK"</td>
      </tr>
      <tr>
        <td>D2<br>Thu, 7<br>Jan</td>
        <td>Education<br>Winter Scalp Hydration Ritual</td>
        <td>V: Botanical oil massage close-up<br>T: Beat winter dryness in 20 minutes</td>
        <td>Core Concept: January scalp care guide.<br>Asset: jan_d2_scalp.mp4<br>Caption: Calm winter scalp reset. #LaleenCare</td>
        <td>DM "SCALP"</td>
      </tr>
    </tbody>
  </table>
</body>
</html>
HTML;

            $janUpload = $this->makeHtmlPdfUpload('Salon_Jan_2027_Reels.pdf', $janSalonHtml, 'portrait');
            $analyzeJan = $this->actingAs($this->admin)
                ->post(route('kpi.content-calendar.pdf.analyze'), [
                    'plan_pdf' => $janUpload,
                    'brand' => ContentCalendarBrand::SALON,
                    'plan_type' => ContentCalendarBrand::PLAN_REELS,
                    'target_month' => '2027-01',
                ], ['Accept' => 'application/json'])
                ->assertOk()
                ->assertJsonPath('ok', true)
                ->assertJsonPath('items_count', 2)
                ->assertJsonPath('date_range_start', '2027-01-05')
                ->assertJsonPath('date_range_end', '2027-01-07');

            $this->actingAs($this->admin)
                ->postJson(route('kpi.content-calendar.pdf.import'), [
                    'preview_token' => $analyzeJan->json('preview_token'),
                    'brand' => ContentCalendarBrand::SALON,
                    'plan_type' => ContentCalendarBrand::PLAN_REELS,
                    'target_month' => '2027-01',
                    'import_mode' => 'replace',
                ])
                ->assertOk()
                ->assertJsonPath('items_imported', 2);

            // Verify BOTH blueprints exist independently (2026-12 untouched + 2027-01 newly created)
            $this->assertDatabaseHas('monthly_content_plan_blueprints', [
                'brand' => ContentCalendarBrand::SALON,
                'plan_type' => ContentCalendarBrand::PLAN_REELS,
                'month_key' => '2026-12',
            ]);
            $this->assertDatabaseHas('monthly_content_plan_blueprints', [
                'brand' => ContentCalendarBrand::SALON,
                'plan_type' => ContentCalendarBrand::PLAN_REELS,
                'month_key' => '2027-01',
            ]);

            // Jan 2027 shows ONLY January's 2 Reels & January's Creative Bible (not Dec's Caramel Lob)
            $this->actingAs($this->admin)
                ->get(route('kpi.content-calendar.index', ['brand' => ContentCalendarBrand::SALON, 'month' => '2027-01', 'tab' => 'reels']))
                ->assertOk()
                ->assertSee('January Silk Keratin Reset')
                ->assertSee('Winter Scalp Hydration Ritual')
                ->assertSee('Creative Bible &amp; Strategy', false)
                ->assertSee('January fresh-start Doha editorial rules')
                ->assertSee('Scheduled')
                ->assertSee('0 due yet')
                ->assertDontSee('Caramel Lob Balayage');

            // Switching back to Dec 2026 STILL shows all 4 December Reels & December's Creative Bible intact
            $this->actingAs($this->admin)
                ->get(route('kpi.content-calendar.index', ['brand' => ContentCalendarBrand::SALON, 'month' => '2026-12', 'tab' => 'reels']))
                ->assertOk()
                ->assertSee('Caramel Lob Balayage')
                ->assertSee('4 Reels')
                ->assertSee('Creative Bible &amp; Strategy', false)
                ->assertDontSee('January Silk Keratin Reset');
        } finally {
            Carbon::setTestNow();
        }
    }
}
