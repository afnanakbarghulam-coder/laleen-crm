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

            // Verify Reels UI renders Brand Creative Bible & Strategy panel with all sections
            $this->actingAs($this->admin)
                ->get(route('kpi.content-calendar.index', ['brand' => $brand, 'month' => '2026-12', 'tab' => 'reels']))
                ->assertOk()
                ->assertSee('Supports Laleen Beauty Salon &amp; Laleen Rituals (Unified 5-Story Daily Plan &amp; 30-Day Reels + Editorial Moodboard)', false)
                ->assertSee('Brand Creative Bible &amp; Strategy', false)
                ->assertSee('Compliance Standard')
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
                ->assertSee('View Original PDF');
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

            // Verify Stories UI renders Story Blueprint & Standards panel + Week theme headers + Original PDF link
            $this->actingAs($this->admin)
                ->get(route('kpi.content-calendar.index', ['brand' => $brand, 'month' => '2026-12', 'tab' => 'stories']))
                ->assertOk()
                ->assertSee('Story Blueprint &amp; Standards', false)
                ->assertSee('Active Campaign')
                ->assertSee('Weekly Master Rotation (7)')
                ->assertSee('Locked Template Reference (13)')
                ->assertSee('COMP-1A-HOOK')
                ->assertSee('Foundation Glow')
                ->assertSee('View Original PDF');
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
}
