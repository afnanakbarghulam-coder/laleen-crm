<?php

namespace App\Services;

use App\Support\ContentCalendarBrand;
use Smalot\PdfParser\Parser as SmalotPdfParser;
use Throwable;

/**
 * Brand-agnostic Blueprint Extractor for:
 *  1. Unified 30-Day Reel Content Plan & Editorial Moodboard PDFs
 *     (Compliance Standard, Content Pillar Architecture, Brand Color Palette & Grading,
 *      Motion/Pacing/Sonic Identity, and Instagram Reel Cover Editing Brief).
 *  2. Unified 30-Day 5-Story Daily Content Plan PDFs
 *     (Active Campaign / Giveaway Banner, 7-Day Weekly Master Rotation,
 *      Week 1–4 Theme Headers, and Locked 13-Template Reference 1A–5D).
 *
 * Works identically for BOTH Laleen Beauty Salon and Laleen Rituals.
 */
class ContentPlanBlueprintExtractor
{
    private const DAYS_OF_WEEK = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

    /**
     * Extract full Reels + Editorial Moodboard blueprint sections.
     *
     * @return array<string, mixed>
     */
    public function extractReelsBlueprint(string $visualText, string $streamText = ''): array
    {
        $primary = $this->normalizeBlueprintText($visualText);
        $secondary = $streamText !== '' ? $this->normalizeBlueprintText($streamText) : '';
        $combined = $primary !== '' ? $primary : $secondary;

        [$title, $subtitle] = $this->extractTitleAndSubtitle($combined);
        $compliance = $this->extractComplianceStandard($primary)
            ?? ($secondary !== '' ? $this->extractComplianceStandard($secondary) : null);

        $pillars = $this->extractPillarArchitecture($primary);
        if (empty($pillars) && $secondary !== '') {
            $pillars = $this->extractPillarArchitecture($secondary);
        }

        $moodboard = $this->extractEditorialMoodboard($primary);
        if ($secondary !== '') {
            $secMood = $this->extractEditorialMoodboard($secondary);
            $moodboard = $this->mergeMoodboardData($moodboard, $secMood);
        }

        return [
            'title' => $title,
            'subtitle' => $subtitle,
            'compliance_standard' => $compliance,
            'campaign_banner' => null,
            'pillar_architecture' => $pillars,
            'editorial_moodboard' => $moodboard,
            'weekly_master_rotation' => [],
            'weekly_themes' => [],
            'template_reference' => [],
        ];
    }

    /**
     * Extract full Unified 30-Day 5-Story Daily Plan blueprint sections.
     *
     * @return array<string, mixed>
     */
    public function extractStoriesBlueprint(string $visualText, string $streamText = ''): array
    {
        $primary = $this->normalizeBlueprintText($visualText);
        $secondary = $streamText !== '' ? $this->normalizeBlueprintText($streamText) : '';
        $combined = $primary !== '' ? $primary : $secondary;

        [$title, $subtitle] = $this->extractTitleAndSubtitle($combined);

        $campaignBanner = $this->extractCampaignBanner($primary)
            ?? ($secondary !== '' ? $this->extractCampaignBanner($secondary) : null);

        $weeklyRotation = $this->extractWeeklyMasterRotation($primary);
        if (count($weeklyRotation) < 5 && $secondary !== '') {
            $secRot = $this->extractWeeklyMasterRotation($secondary);
            if (count($secRot) > count($weeklyRotation)) {
                $weeklyRotation = $secRot;
            }
        }

        $weeklyThemes = $this->extractWeeklyThemes($primary);
        if (empty($weeklyThemes) && $secondary !== '') {
            $weeklyThemes = $this->extractWeeklyThemes($secondary);
        }

        $templateRef = $this->extractTemplateReference($primary);
        if (count($templateRef) < 5 && $secondary !== '') {
            $secRef = $this->extractTemplateReference($secondary);
            if (count($secRef) > count($templateRef)) {
                $templateRef = $secRef;
            }
        }

        return [
            'title' => $title,
            'subtitle' => $subtitle,
            'compliance_standard' => null,
            'campaign_banner' => $campaignBanner,
            'pillar_architecture' => [],
            'editorial_moodboard' => null,
            'weekly_master_rotation' => $weeklyRotation,
            'weekly_themes' => $weeklyThemes,
            'template_reference' => $templateRef,
        ];
    }

    /**
     * Build clean confirmation badges for the Upload Preview modal & UI summary chips.
     *
     * @param  array<string, mixed>  $parsedResult
     * @param  array<string, mixed>  $blueprint
     * @return list<string>
     */
    public function buildPreviewBadges(string $planType, array $parsedResult, array $blueprint): array
    {
        $badges = [];

        if ($planType === ContentCalendarBrand::PLAN_REELS) {
            $reels = is_array($parsedResult['reels'] ?? null) ? $parsedResult['reels'] : [];
            $reelCount = count($reels);
            $coverCount = count(array_filter(
                $reels,
                static fn (array $r): bool => filled($r['cover_lockup_title'] ?? null) || filled($r['cover_image_notes'] ?? null)
            ));

            if ($reelCount > 0) {
                $badges[] = $coverCount > 0
                    ? "✓ {$reelCount} " . ($reelCount === 1 ? 'Reel' : 'Reels') . " + {$coverCount} " . ($coverCount === 1 ? 'Cover' : 'Covers')
                    : "✓ {$reelCount} " . ($reelCount === 1 ? 'Reel' : 'Reels');
            }

            $pillarsCount = count($blueprint['pillar_architecture'] ?? []);
            if ($pillarsCount > 0) {
                $badges[] = "✓ {$pillarsCount} Content " . ($pillarsCount === 1 ? 'Pillar' : 'Pillars');
            }

            $mood = is_array($blueprint['editorial_moodboard'] ?? null) ? $blueprint['editorial_moodboard'] : [];
            $swatchCount = count($mood['color_palette'] ?? []);
            if ($swatchCount > 0) {
                $badges[] = "✓ Moodboard & {$swatchCount} " . ($swatchCount === 1 ? 'Swatch' : 'Swatches');
            } elseif (filled($mood['color_grading'] ?? null) || filled($mood['sonic_identity'] ?? null)) {
                $badges[] = '✓ Editorial Moodboard';
            }

            $coverBrief = is_array($mood['cover_brief'] ?? null) ? array_filter($mood['cover_brief']) : [];
            if (! empty($coverBrief)) {
                $badges[] = '✓ Cover Brief';
            }

            if (filled($blueprint['compliance_standard'] ?? null)) {
                $badges[] = '✓ Compliance Standard';
            }

            return $badges;
        }

        // Stories plan badges
        $daysCount = (int) ($parsedResult['days_count'] ?? 0);
        $slotsCount = (int) ($parsedResult['items_count'] ?? 0);
        if ($daysCount > 0) {
            $badges[] = "✓ {$daysCount} Days / {$slotsCount} Slots";
        }

        $rotCount = count($blueprint['weekly_master_rotation'] ?? []);
        if ($rotCount > 0) {
            $badges[] = "✓ {$rotCount}-Day Master Rotation";
        }

        $tplCount = count($blueprint['template_reference'] ?? []);
        if ($tplCount > 0) {
            $badges[] = "✓ {$tplCount} Template " . ($tplCount === 1 ? 'Standard' : 'Standards');
        }

        if (filled($blueprint['campaign_banner'] ?? null)) {
            $badges[] = '✓ Campaign Banner';
        }

        $weekCount = count($blueprint['weekly_themes'] ?? []);
        if ($weekCount > 0) {
            $badges[] = "✓ {$weekCount} Weekly " . ($weekCount === 1 ? 'Theme' : 'Themes');
        }

        return $badges;
    }

    /**
     * Safely attempt to extract an embedded JPEG visual reference image (e.g. IG 3-column grid preview)
     * from the PDF using smalot/pdfparser XObjects. Returns null gracefully if none found.
     *
     * @return array{extension: string, bytes: string}|null
     */
    public function extractEmbeddedVisualReferenceImage(string $pdfFilePath): ?array
    {
        if (! is_file($pdfFilePath)) {
            return null;
        }

        try {
            $parser = new SmalotPdfParser();
            $pdf = $parser->parseFile($pdfFilePath);
            $xObjects = $pdf->getObjectsByType('XObject', 'Image');
            if (empty($xObjects)) {
                return null;
            }

            $bestBytes = null;
            $bestArea = 0;

            foreach ($xObjects as $obj) {
                $header = $obj->getHeader();
                $filter = (string) $header->get('Filter');
                if (! str_contains($filter, 'DCTDecode')) {
                    continue;
                }

                $width = (int) (string) $header->get('Width');
                $height = (int) (string) $header->get('Height');
                if ($width < 140 || $height < 100) {
                    continue;
                }

                $content = $obj->getContent();
                if (! is_string($content) || strlen($content) < 1024) {
                    continue;
                }

                // Verify genuine JPEG SOI marker (FF D8)
                if (substr($content, 0, 2) !== "\xFF\xD8") {
                    continue;
                }

                $area = $width * $height;
                if ($area > $bestArea) {
                    $bestArea = $area;
                    $bestBytes = $content;
                }
            }

            if ($bestBytes !== null) {
                return [
                    'extension' => 'jpg',
                    'bytes' => $bestBytes,
                ];
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    // =========================================================================
    // REELS BLUEPRINT EXTRACTORS
    // =========================================================================

    /**
     * @return array{0: ?string, 1: ?string}
     */
    protected function extractTitleAndSubtitle(string $text): array
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text)), static fn (string $l): bool => $l !== ''));
        $title = null;
        $subtitle = null;

        foreach (array_slice($lines, 0, 8) as $idx => $line) {
            if ($title === null && mb_strlen($line) >= 8 && ! preg_match('/^(?:Page\s+\d+|\d+\/\d+)$/i', $line)) {
                $title = mb_substr($line, 0, 250);
                continue;
            }
            if ($title !== null && $subtitle === null
                && ! preg_match('/^(?:Part\s*1\b|Section\s*1\b|1\.\s+|Compliance\s+Standard|Active\s+Campaign|Giveaway)/i', $line)
                && mb_strlen($line) >= 8) {
                $subtitle = mb_substr($line, 0, 480);
                break;
            }
        }

        return [$title, $subtitle];
    }

    protected function extractComplianceStandard(string $text): ?string
    {
        if (preg_match(
            '/(?:^|\n)\s*(?:(?:\d+\.\s*)?(?:Brand\s+|Execution\s+)?Compliance\s+Standard(?:\s*[:\-])?)\s*\n?(.+?)(?=(?:\n\s*(?:Part\s*[12]\b|Section\s*[12]\b|1\s*[.:\-)]\s*(?:Content\s+Pillar|Pillar\s+Architecture)|2\s*[.:\-)]\s*Finalized\s+Reel))|$)/isu',
            $text,
            $m
        )) {
            $clean = trim(preg_replace('/\s+/', ' ', $m[1]) ?? $m[1]);
            $clean = trim($clean, " \t\n\r-:|");

            return $clean !== '' ? $clean : null;
        }

        return null;
    }

    /**
     * Extract Part 1: Content Pillar Architecture rows (`{pillar, mix, reels_per_month, funnel_role}`).
     *
     * @return list<array{pillar: string, mix: string, reels_per_month: string, funnel_role: string}>
     */
    protected function extractPillarArchitecture(string $text): array
    {
        $section = $this->sliceSection(
            $text,
            '/(?:^|\n)\s*(?:Part\s*1\b[^\n]*|Section\s*1\b[^\n]*|1\s*[.:\-)]\s*Content\s+Pillar\s+Architecture[^\n]*|Content\s+Pillar\s+Architecture[^\n]*)/iu',
            '/(?:^|\n)\s*(?:Part\s*2\b|Section\s*2\b|2\s*[.:\-)]\s*Finalized\s+Reel|Finalized\s+Reel\s+Calendar)/iu'
        );

        if ($section === '') {
            return [];
        }

        $lines = array_values(array_filter(array_map('trim', explode("\n", $section)), static fn (string $l): bool => $l !== ''));
        $pillars = [];
        $current = null;

        foreach ($lines as $line) {
            // Skip heading & column header lines
            if (preg_match('/^(?:Part\s*1\b|Section\s*1\b|1\s*[.:\-)]\s*Content\s+Pillar|Content\s+Pillar\s+Architecture|Pillar\s+Mix\b|Content\s+Pillar\s+Mix\b|Total\s+100%)/i', $line)) {
                continue;
            }

            // Pattern A: Inline row "Transformation 35% 10-11 High-intent booking driver & dramatic hair/makeup results"
            // or "Transformation | 35% | 10-11 | High-intent..."
            if (preg_match('/^([A-Za-z][A-Za-z0-9 &\/+\-]{2,42}?)\s*[|]?\s*(\d{1,3}%)\s*[|]?\s*(\d{1,2}(?:\s*[-–]\s*\d{1,2})?(?:\s*(?:reels?(?:\/mo)?)?)?)\s*[|]?\s*(.*)$/iu', $line, $m)) {
                if ($current !== null) {
                    $pillars[] = $current;
                }
                $pillarName = trim($m[1], " \t\n\r-:|•");
                if (preg_match('/^total$/i', $pillarName)) {
                    $current = null;
                    continue;
                }
                $current = [
                    'pillar' => $pillarName,
                    'mix' => trim($m[2]),
                    'reels_per_month' => trim(preg_replace('/\s+/', '', $m[3]) ?? $m[3]),
                    'funnel_role' => trim($m[4], " \t\n\r-:|"),
                ];
                continue;
            }

            // Pattern B: Cell-by-cell wrapped lines (stream order): line with just "35%" after a pillar name line
            if (preg_match('/^(\d{1,3}%)$/', $line, $pctOnly)) {
                // handled in stacked fallback below if inline didn't yield rows
                continue;
            }

            // Continuation prose line for current pillar's funnel_role
            if ($current !== null && ! preg_match('/^(?:Pillar|Mix|Reels\/Mo|Funnel\s+Role|Primary\s+Footage|Note:)/i', $line)) {
                $current['funnel_role'] = trim($current['funnel_role'] . ' ' . $line);
            }
        }

        if ($current !== null) {
            $pillars[] = $current;
        }

        // Stacked cell-by-cell fallback (e.g. Dompdf/stream output emitting Pillar \n 35% \n 10-11 \n Funnel role)
        if (empty($pillars)) {
            $filtered = array_values(array_filter(
                $lines,
                static fn (string $l): bool => ! preg_match('/^(?:Part\s*1\b|Section\s*1\b|1\s*[.:\-)]\s*Content\s+Pillar|Content\s+Pillar\s+Architecture|Pillar$|Mix\s*%?$|Reels\/Mo$|Funnel\s+Role|Primary\s+Footage|Total$)/i', $l)
            ));
            $cnt = count($filtered);
            for ($i = 0; $i < $cnt; $i++) {
                if (preg_match('/^\d{1,3}%$/', $filtered[$i]) && $i > 0) {
                    $pName = trim($filtered[$i - 1], " \t\n\r-:|•");
                    if (preg_match('/^(?:total|mix|pillar)/i', $pName)) {
                        continue;
                    }
                    $mix = $filtered[$i];
                    $reelsMo = '';
                    $roleParts = [];
                    $cursor = $i + 1;
                    if ($cursor < $cnt && preg_match('/^\d{1,2}(?:\s*[-–]\s*\d{1,2})?(?:\s*reels?)?$/i', $filtered[$cursor])) {
                        $reelsMo = trim($filtered[$cursor]);
                        $cursor++;
                    }
                    while ($cursor < $cnt) {
                        // Stop if next line is the pillar name right before the next percentage
                        if ($cursor + 1 < $cnt && preg_match('/^\d{1,3}%$/', $filtered[$cursor + 1])) {
                            break;
                        }
                        if (preg_match('/^Total$/i', $filtered[$cursor])) {
                            break;
                        }
                        $roleParts[] = $filtered[$cursor];
                        $cursor++;
                    }
                    $pillars[] = [
                        'pillar' => $pName,
                        'mix' => $mix,
                        'reels_per_month' => $reelsMo,
                        'funnel_role' => trim(implode(' ', $roleParts)),
                    ];
                }
            }
        }

        return $pillars;
    }

    /**
     * Extract Part 3 / Editorial Moodboard & Creative Bible + Cover Editing Brief.
     *
     * @return array<string, mixed>|null
     */
    protected function extractEditorialMoodboard(string $text): ?array
    {
        $moodSection = $this->sliceSection(
            $text,
            '/(?:^|\n)\s*(?:Part\s*3\b[^\n]*|Section\s*3\b[^\n]*|3\s*[.:\-)]\s*Editorial\s+Moodboard[^\n]*|Editorial\s+Moodboard(?:\s*&amp;|\s*&)?\s*Creative\s+Bible[^\n]*)/iu',
            '/(?:^|\n)\s*(?:(?:Part\s*4|Section\s*4|4\s*[.:\-)]|Part\s*3\.4|3\.4\s*[.:\-)]?)\s*[^\n]{0,45}Cover\s*(?:Schedule|Lockup|Plan)|Part\s*4\b\s*[:\-—]|Locked\s+Cover\s+Schedule|IG\s+Cover\s+Lockup\s+Schedule)/iu'
        );

        // If the heading wasn't numbered 3, still check for Color Palette + Cover Brief directly
        if ($moodSection === '' && preg_match('/(?:Brand\s+Color\s+Palette|Instagram\s+Reel\s+Cover\s+Editing\s+Brief|Sonic\s+Identity)/i', $text)) {
            $moodSection = $this->sliceSection(
                $text,
                '/(?:^|\n)\s*(?:(?:1\.\s*)?Brand\s+Color\s+Palette[^\n]*)/iu',
                '/(?:^|\n)\s*(?:(?:Part\s*4|Section\s*4|4\s*[.:\-)]|Part\s*3\.4|3\.4\s*[.:\-)]?)\s*[^\n]{0,45}Cover\s*(?:Schedule|Lockup|Plan)|Locked\s+Cover\s+Schedule)/iu'
            );
        }

        if ($moodSection === '') {
            return null;
        }

        // Intro sentence directly under Editorial Moodboard heading (before subsection 1)
        $intro = null;
        if (preg_match('/^(?:[^\n]*Editorial\s+Moodboard[^\n]*\n+)(.+?)(?=\n\s*(?:(?:3\.)?1\s*[.:\-)]\s*Brand\s+Color|Brand\s+Color\s+Palette))/isu', $moodSection, $im)) {
            $cleanIntro = trim(preg_replace('/\s+/', ' ', $im[1]) ?? $im[1]);
            if ($cleanIntro !== '' && mb_strlen($cleanIntro) >= 12) {
                $intro = $cleanIntro;
            }
        }

        // 1. Brand Color Palette & Color Grading
        $paletteSection = $this->sliceSection(
            $moodSection,
            '/(?:^|\n)\s*(?:(?:3\.)?1\s*[.:\-)]\s*)?Brand\s+Color\s+Palette[^\n]*/iu',
            '/(?:^|\n)\s*(?:(?:3\.)?2\s*[.:\-)]\s*)?Video\s+Motion[^\n]*|(?:^|\n)\s*(?:(?:3\.)?3\s*[.:\-)]\s*)?(?:Finalized\s+)?Instagram\s+Reel\s+Cover/iu'
        );
        $colorPalette = $this->extractColorSwatches($paletteSection !== '' ? $paletteSection : $moodSection);
        $colorGrading = $this->extractNamedParagraph($paletteSection !== '' ? $paletteSection : $moodSection, [
            'Color Grading Standard',
            'Color Grading',
        ]);

        // 2. Video Motion, Pacing & Sonic Identity
        $motionSection = $this->sliceSection(
            $moodSection,
            '/(?:^|\n)\s*(?:(?:3\.)?2\s*[.:\-)]\s*)?Video\s+Motion[^\n]*/iu',
            '/(?:^|\n)\s*(?:(?:3\.)?3\s*[.:\-)]\s*)?(?:Finalized\s+)?Instagram\s+Reel\s+Cover/iu'
        );
        $motionSource = $motionSection !== '' ? $motionSection : $moodSection;
        $typography = $this->extractNamedParagraph($motionSource, ['In-Video Typography', 'Typography']);
        $pacing = $this->extractNamedParagraph($motionSource, ['Pacing & Cut Rhythm', 'Pacing']);
        $sonicIdentity = $this->extractNamedParagraph($motionSource, ['Sonic Identity & Audio', 'Sonic Identity']);

        // 3. Finalized Instagram Reel Cover Editing Brief
        $coverBriefSection = $this->sliceSection(
            $moodSection,
            '/(?:^|\n)\s*(?:(?:3\.)?3\s*[.:\-)]\s*)?(?:Finalized\s+)?Instagram\s+Reel\s+Cover\s+Editing\s+Brief[^\n]*/iu',
            '/(?:^|\n)\s*(?:(?:Part\s*4|Section\s*4|4\s*[.:\-)]|3\.4)\s*[^\n]{0,40}Cover\s*Schedule|Locked\s+Cover\s+Schedule)/iu'
        );
        $briefSource = $coverBriefSection !== '' ? $coverBriefSection : $moodSection;

        $coverBrief = [
            'size_safe_zone' => $this->extractNamedParagraph($briefSource, ['Size & Safe Zone', 'Size and Safe Zone', 'Safe Zone']),
            'framing_eyeline' => $this->extractNamedParagraph($briefSource, ['Framing & Eye-Line Alignment', 'Framing & Eyeline Alignment', 'Framing & Eye-Line']),
            'bottom_layer' => $this->extractNamedParagraph($briefSource, ['Bottom Powder-Pink Layer', 'Bottom Gradient Layer', 'Bottom Rose-Gold Layer', 'Bottom Champagne Layer', 'Bottom Layer']),
            'typography_lockup' => $this->extractNamedParagraph($briefSource, ['Two-Tier Typography Lockup', 'Typography Lockup']),
            'cleanup_rules' => $this->extractNamedParagraph($briefSource, ['Cleanup Rules', 'Cleanup Rule']),
            'visual_reference_caption' => $this->extractNamedParagraph($briefSource, ['Approved Visual Reference', 'Visual Reference']),
        ];

        $hasData = $intro !== null
            || ! empty($colorPalette)
            || $colorGrading !== null
            || $typography !== null
            || $pacing !== null
            || $sonicIdentity !== null
            || ! empty(array_filter($coverBrief));

        if (! $hasData) {
            return null;
        }

        return [
            'intro' => $intro,
            'color_palette' => $colorPalette,
            'color_grading' => $colorGrading,
            'typography' => $typography,
            'pacing' => $pacing,
            'sonic_identity' => $sonicIdentity,
            'cover_brief' => $coverBrief,
        ];
    }

    /**
     * Extract color swatch rows (`[{role, hex, usage}]`) from inline or stacked cell lines containing `#RRGGBB`.
     *
     * @return list<array{role: string, hex: string, usage: string}>
     */
    protected function extractColorSwatches(string $section): array
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $section)), static fn (string $l): bool => $l !== ''));
        $swatches = [];
        $seenHex = [];
        $count = count($lines);

        for ($i = 0; $i < $count; $i++) {
            $line = $lines[$i];
            if (preg_match('/^(?:Color\s+Grading|Swatch\s+Role\s+Hex|1\.\s*Brand\s+Color)/i', $line)) {
                if (preg_match('/^Color\s+Grading/i', $line)) {
                    break;
                }
                continue;
            }

            // Inline row: "Deep Espresso #1A1512 Primary dark luxury canvas & borders"
            if (preg_match('/^(.*?)\s*(#[0-9A-Fa-f]{6})\b\s*(.*)$/', $line, $m)) {
                $hex = strtoupper($m[2]);
                if (isset($seenHex[$hex])) {
                    continue;
                }
                $seenHex[$hex] = true;

                $role = trim($m[1], " \t\n\r-:|•");
                $usage = trim($m[3], " \t\n\r-:|•");

                // Stacked cell fallback: if role was on the line right above a standalone "#HEX" line
                if ($role === '' && $i > 0 && ! preg_match('/#[0-9A-Fa-f]{6}|Swatch\s+Role|Hex\s+Code|Application/i', $lines[$i - 1])) {
                    $role = trim($lines[$i - 1], " \t\n\r-:|•");
                }
                // Stacked usage lines right below a standalone "#HEX" line
                if ($usage === '' && $i + 1 < $count && ! preg_match('/#[0-9A-Fa-f]{6}|Color\s+Grading/i', $lines[$i + 1])) {
                    $usageParts = [];
                    $k = $i + 1;
                    while ($k < $count) {
                        if (preg_match('/#[0-9A-Fa-f]{6}|^Color\s+Grading/i', $lines[$k])) {
                            break;
                        }
                        if ($k + 1 < $count && preg_match('/^#[0-9A-Fa-f]{6}$/', $lines[$k + 1])) {
                            // Next line is the next swatch's hex -> current line is the next swatch's role!
                            break;
                        }
                        $usageParts[] = $lines[$k];
                        $k++;
                    }
                    $usage = trim(implode(' ', $usageParts));
                }

                $swatches[] = [
                    'role' => $role !== '' ? $role : $hex,
                    'hex' => $hex,
                    'usage' => $usage,
                ];
            }
        }

        return $swatches;
    }

    /**
     * @param  array<string, mixed>|null  $primary
     * @param  array<string, mixed>|null  $secondary
     * @return array<string, mixed>|null
     */
    protected function mergeMoodboardData(?array $primary, ?array $secondary): ?array
    {
        if ($primary === null) {
            return $secondary;
        }
        if ($secondary === null) {
            return $primary;
        }

        $merged = $primary;
        if (empty($merged['color_palette']) && ! empty($secondary['color_palette'])) {
            $merged['color_palette'] = $secondary['color_palette'];
        }
        foreach (['intro', 'color_grading', 'typography', 'pacing', 'sonic_identity'] as $k) {
            if (empty($merged[$k]) && ! empty($secondary[$k])) {
                $merged[$k] = $secondary[$k];
            }
        }

        $pBrief = is_array($merged['cover_brief'] ?? null) ? $merged['cover_brief'] : [];
        $sBrief = is_array($secondary['cover_brief'] ?? null) ? $secondary['cover_brief'] : [];
        foreach (['size_safe_zone', 'framing_eyeline', 'bottom_layer', 'typography_lockup', 'cleanup_rules', 'visual_reference_caption'] as $bk) {
            if (empty($pBrief[$bk]) && ! empty($sBrief[$bk])) {
                $pBrief[$bk] = $sBrief[$bk];
            }
        }
        $merged['cover_brief'] = $pBrief;

        return $merged;
    }

    // =========================================================================
    // STORIES BLUEPRINT EXTRACTORS (UNIFIED 5-STORY DAILY CONTENT PLAN)
    // =========================================================================

    protected function extractCampaignBanner(string $text): ?string
    {
        // Search top of document (before Section 1 / Weekly Master Rotation or Day 1)
        $head = $text;
        if (preg_match('/(?:^|\n)\s*(?:Section\s*1\b|1\s*[.:\-)]\s*Weekly\s+Master\s+Rotation|Weekly\s+Master\s+Rotation|Day\s+1\s*\()/iu', $text, $m, PREG_OFFSET_CAPTURE)) {
            $head = trim(substr($text, 0, $m[0][1]));
        }

        if (preg_match(
            '/(?:^|\n)\s*(?:Active\s+Campaign(?:\s*\/\s*Giveaway)?|Campaign\s*(?:Banner|&\s*Giveaway|\/\s*Giveaway|Rules?)|Giveaway\s*(?:Banner|Campaign|Rules?|Alert)|Holiday\s+Giveaway(?:\s+Campaign)?|Promo\s+Banner)\s*[:\-—]?\s*\n?(.+?)(?=(?:\n\s*(?:Section\s*1\b|1\s*[.:\-)]\s*Weekly|Weekly\s+Master\s+Rotation|Day\s+1\b))|$)/isu',
            $head,
            $bm
        )) {
            $clean = trim(preg_replace('/\s+/', ' ', $bm[1]) ?? $bm[1]);
            $clean = trim($clean, " \t\n\r-:|");

            return $clean !== '' ? $clean : null;
        }

        return null;
    }

    /**
     * Extract Section 1: Weekly Master Rotation (Monday–Sunday).
     *
     * @return list<array{day: string, service_focus: string, template_stack: string, dm_keyword: string, story5_sticker: string}>
     */
    protected function extractWeeklyMasterRotation(string $text): array
    {
        $section = $this->sliceSection(
            $text,
            '/(?:^|\n)\s*(?:Section\s*1\b[^\n]*|1\s*[.:\-)]\s*Weekly\s+Master\s+Rotation[^\n]*|Weekly\s+Master\s+Rotation[^\n]*)/iu',
            '/(?:^|\n)\s*(?:Section\s*2\b|2\s*[.:\-)]\s*(?:30-Day|Daily\s+Story|Daily\s+Content)|Week\s+1\s*[:\-—]|Day\s+1\s*\()/iu'
        );

        if ($section === '') {
            return [];
        }

        $dayAlt = implode('|', self::DAYS_OF_WEEK);
        preg_match_all('/(?:^|\n)\s*(' . $dayAlt . ')\b\s*[-:|]?\s*([^\n]*)/i', $section, $matches, PREG_OFFSET_CAPTURE);

        $rows = [];
        $seenDays = [];
        $count = count($matches[0]);

        for ($i = 0; $i < $count; $i++) {
            $dayName = ucfirst(strtolower(trim($matches[1][$i][0])));
            if (isset($seenDays[$dayName])) {
                continue;
            }
            $seenDays[$dayName] = true;

            $firstRest = trim($matches[2][$i][0]);
            $startPos = $matches[0][$i][1] + strlen($matches[0][$i][0]);
            $endPos = ($i + 1 < $count) ? $matches[0][$i + 1][1] : strlen($section);
            $extra = trim(substr($section, $startPos, $endPos - $startPos));
            $rowRaw = trim(preg_replace('/\s+/', ' ', $firstRest . ' ' . $extra) ?? '');

            $stack = '';
            $serviceFocus = '';
            $dmKeyword = '';
            $sticker = '';

            // Anchor on the 5-code template stack (e.g. "1A 2A 3A 4A 5A" or "1A · 2A · 3A · 4A · 5A" or "1A, 2A, 3A, 4A, 5A")
            if (preg_match('/\b([1-5][A-D](?:[\s,·•+\-\/]+[1-5][A-D]){2,4})\b/', $rowRaw, $sm, PREG_OFFSET_CAPTURE)) {
                $stack = trim(preg_replace('/[\s,·•+\-\/]+/', ' ', $sm[1][0]) ?? $sm[1][0]);
                $serviceFocus = trim(substr($rowRaw, 0, $sm[0][1]), " \t\n\r-:|·•");
                $afterStack = trim(substr($rowRaw, $sm[0][1] + strlen($sm[0][0])), " \t\n\r-:|·•");

                // Right after stack is usually DM Keyword (ALL CAPS token or "DM: WORD") followed by Story 5 Sticker
                if (preg_match('/^(?:DM\s*[:"]?\s*)?([A-Z][A-Z0-9_\-]{1,22})(?:"|\b)\s*[-:|·•]?\s*(.*)$/', $afterStack, $dm)) {
                    $dmKeyword = strtoupper(trim($dm[1]));
                    $sticker = trim($dm[2], " \t\n\r-:|·•");
                } else {
                    $sticker = $afterStack;
                }
            } else {
                // Pipe-delimited fallback ("Service | Stack | DM | Sticker")
                $parts = array_values(array_filter(array_map('trim', explode('|', $rowRaw))));
                $serviceFocus = $parts[0] ?? $rowRaw;
                $stack = $parts[1] ?? '';
                $dmKeyword = strtoupper((string) preg_replace('/^DM\s*:\s*/i', '', $parts[2] ?? ''));
                $sticker = $parts[3] ?? '';
            }

            $rows[] = [
                'day' => $dayName,
                'service_focus' => $serviceFocus,
                'template_stack' => $stack,
                'dm_keyword' => $dmKeyword,
                'story5_sticker' => $sticker,
            ];
        }

        return $rows;
    }

    /**
     * Extract Week 1 – Week 4 Theme headers (`[{week_label, date_range, theme}]`).
     *
     * @return list<array{week_label: string, date_range: ?string, theme: string}>
     */
    public function extractWeeklyThemes(string $text): array
    {
        $themes = [];
        $seen = [];

        // Matches e.g.:
        //   "Week 1 (23 Dec - 29 Dec): Holiday Glow & Hair Transformation"
        //   "WEEK 2 — 30 Dec to 5 Jan — New Year Reset"
        //   "Week 3: Winter Skin & Bridal Prep (6 Jan - 12 Jan)"
        $pattern = '/(?:^|\n)\s*(Week\s*[1-5])\b\s*(?:\(\s*([^)\n]{3,40})\s*\)\s*)?[:\-—|·]?\s*([^\n]{3,160})/i';
        if (! preg_match_all($pattern, $text, $matches, PREG_SET_ORDER)) {
            return [];
        }

        $monthAlt = '(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)[a-z]*';
        $rangeRx = '/(\d{1,2}\s+' . $monthAlt . '(?:\s+\d{4})?\s*(?:-|to|–|—)\s*\d{1,2}\s+' . $monthAlt . '(?:\s+\d{4})?|' . $monthAlt . '\s+\d{1,2}\s*(?:-|to|–|—)\s*' . $monthAlt . '\s+\d{1,2})/i';

        foreach ($matches as $m) {
            $weekLabel = ucwords(strtolower(trim(preg_replace('/\s+/', ' ', $m[1]) ?? $m[1])));
            if (isset($seen[$weekLabel])) {
                continue;
            }

            $parenRange = trim($m[2] ?? '');
            $rest = trim($m[3] ?? '');

            // Ignore incidental prose mentions like "Week 1 starts with a giveaway..." if it looks like a sentence inside a slot
            if (preg_match('/^(?:is|was|will|can|should|of|in)\b/i', $rest)) {
                continue;
            }

            $dateRange = $parenRange !== '' ? $parenRange : null;
            if ($dateRange === null && preg_match($rangeRx, $rest, $rm)) {
                $dateRange = trim($rm[1]);
                $rest = trim(str_replace($rm[0], '', $rest));
            }
            if (preg_match('/\(\s*([^)\n]{3,40})\s*\)/', $rest, $pm2) && $dateRange === null) {
                if (preg_match('/' . $monthAlt . '|Days?\s+\d/i', $pm2[1])) {
                    $dateRange = trim($pm2[1]);
                    $rest = trim(str_replace($pm2[0], '', $rest));
                }
            }

            $cleanTheme = trim($rest, " \t\n\r-—:|·•()");
            if ($cleanTheme === '') {
                continue;
            }

            $seen[$weekLabel] = true;
            $themes[] = [
                'week_label' => $weekLabel,
                'date_range' => $dateRange,
                'theme' => $cleanTheme,
            ];
        }

        return $themes;
    }

    /**
     * Extract Section 3: Locked Template Reference (1A–5D) (`[{slot, code, composition_id, standard}]`).
     *
     * @return list<array{slot: string, code: string, composition_id: string, standard: string}>
     */
    protected function extractTemplateReference(string $text): array
    {
        $section = $this->sliceSection(
            $text,
            '/(?:^|\n)\s*(?:Section\s*3\b[^\n]*|3\s*[.:\-)]\s*(?:Locked\s+)?(?:\d+\-)?Template\s+Reference[^\n]*|Locked\s+(?:\d+\-)?Template\s+Reference[^\n]*)/iu',
            '/(?:^|\n)\s*(?:Section\s*4\b|Part\s*4\b|Appendix\b)/iu'
        );

        if ($section === '') {
            return [];
        }

        // Split cleanly at each template code row:
        //   "S1 1A COMP-1A-HERO Bold hook headline over steam footage"
        //   "Story 1 | 1A | TPL_1A_HERO | Bold hook headline..."
        //   "1A COMP-1A-HERO Bold hook headline..."
        $pattern = '/(?:^|\n)\s*(?:((?:S|Story\s*)[1-5])\s*[|:\-]?\s*)?([1-5][A-D])\b\s*[|:\-]?\s*([^\n]*)/i';
        preg_match_all($pattern, $section, $matches, PREG_OFFSET_CAPTURE);

        $rows = [];
        $seenCodes = [];
        $count = count($matches[0]);

        for ($i = 0; $i < $count; $i++) {
            $code = strtoupper(trim($matches[2][$i][0]));
            if (isset($seenCodes[$code])) {
                continue;
            }
            $seenCodes[$code] = true;

            $rawSlot = trim((string) ($matches[1][$i][0] ?? ''));
            $slotLabel = $rawSlot !== ''
                ? strtoupper((string) preg_replace('/^Story\s*/i', 'S', $rawSlot))
                : ('S' . $code[0]);

            $firstRest = trim((string) ($matches[3][$i][0] ?? ''));
            $startPos = $matches[0][$i][1] + strlen($matches[0][$i][0]);
            $endPos = ($i + 1 < $count) ? $matches[0][$i + 1][1] : strlen($section);
            $extra = trim(substr($section, $startPos, $endPos - $startPos));
            $rowBody = trim(preg_replace('/\s+/', ' ', $firstRest . ' ' . $extra) ?? '');

            // Strip any trailing repeated table header lines
            $rowBody = trim((string) preg_replace('/\bSlot\s+Code\s+(?:Starter\s+)?Composition\b.*$/i', '', $rowBody));

            $compositionId = '';
            $standard = $rowBody;

            // Match starter composition ID token at start (e.g. "COMP-1A-HERO", "TPL_1A_HOOK", "ST-1A-01", "IG-S1-1A", "C1A-01")
            if (preg_match('/^([A-Za-z0-9][A-Za-z0-9_\-\/.]{2,42})(?:\s*[|:\-]\s*|\s+)(.+)$/', $rowBody, $cm)
                && (preg_match('/[_\-\/]/', $cm[1]) || preg_match('/^[A-Z0-9]{3,}$/', $cm[1]) || preg_match('/\d/', $cm[1]))) {
                $compositionId = trim($cm[1], " \t\n\r|;:");
                $standard = trim($cm[2], " \t\n\r|;:");
            } elseif (str_contains($rowBody, '|')) {
                $parts = array_values(array_filter(array_map('trim', explode('|', $rowBody))));
                if (count($parts) >= 2) {
                    $compositionId = $parts[0];
                    $standard = implode(' · ', array_slice($parts, 1));
                }
            }

            $rows[] = [
                'slot' => $slotLabel,
                'code' => $code,
                'composition_id' => $compositionId,
                'standard' => $standard,
            ];
        }

        return $rows;
    }

    // =========================================================================
    // SHARED SECTION & PARAGRAPH HELPERS
    // =========================================================================

    protected function normalizeBlueprintText(string $raw): string
    {
        $s = str_replace(["\r\n", "\r"], "\n", $raw);
        $s = str_replace(["\u{00A0}", "\u{200B}", "\u{FEFF}"], ' ', $s);
        $s = str_replace(["\u{2018}", "\u{2019}"], "'", $s);
        $s = str_replace(["\u{201C}", "\u{201D}"], '"', $s);
        $s = str_replace(["\u{2013}", "\u{2014}"], '-', $s);

        $lines = [];
        foreach (explode("\n", $s) as $line) {
            $t = trim(preg_replace('/[ \t]+/', ' ', $line) ?? $line);
            if (preg_match('/^(?:page\s+\d+(?:\s*(?:of|\/)\s*\d+)?|\d+\s*\/\s*\d+|-\s*\d+\s*-)$/i', $t)) {
                continue;
            }
            $lines[] = $t;
        }

        return trim(implode("\n", $lines));
    }

    protected function sliceSection(string $text, string $startPattern, string $endPattern): string
    {
        if (! preg_match($startPattern, $text, $startM, PREG_OFFSET_CAPTURE)) {
            return '';
        }

        $startOffset = $startM[0][1];
        $afterStart = substr($text, $startOffset + strlen($startM[0][0]));
        $endOffset = strlen($afterStart);

        if (preg_match($endPattern, $afterStart, $endM, PREG_OFFSET_CAPTURE)) {
            $endOffset = $endM[0][1];
        }

        return trim($startM[0][0] . substr($afterStart, 0, $endOffset));
    }

    /**
     * Extract a named paragraph/field value up to the next recognized creative-bible label or subsection heading.
     *
     * @param  list<string>  $labels
     */
    protected function extractNamedParagraph(string $section, array $labels): ?string
    {
        $stopLabels = [
            'Color Grading Standard', 'Color Grading',
            'In-Video Typography', 'Typography',
            'Pacing & Cut Rhythm', 'Pacing',
            'Sonic Identity & Audio', 'Sonic Identity',
            'Size & Safe Zone', 'Size and Safe Zone', 'Safe Zone',
            'Framing & Eye-Line Alignment', 'Framing & Eyeline Alignment', 'Framing & Eye-Line',
            'Bottom Powder-Pink Layer', 'Bottom Gradient Layer', 'Bottom Rose-Gold Layer', 'Bottom Champagne Layer', 'Bottom Layer',
            'Two-Tier Typography Lockup', 'Typography Lockup',
            'Cleanup Rules', 'Cleanup Rule',
            'Approved Visual Reference', 'Visual Reference',
            '1\. Brand Color', '2\. Video Motion', '3\. Finalized', '3\. Instagram', '3\.4 ', '4\. Locked',
            'Part 3', 'Part 4', 'Section 3', 'Section 4',
        ];

        $labelAlt = implode('|', array_map(static fn (string $l): string => preg_quote($l, '/'), $labels));
        $stopAlt = implode('|', $stopLabels);

        $rx = '/(?:^|\n)\s*[•\-*]?\s*(?:' . $labelAlt . ')\s*[:\-]?\s*(.+?)(?=(?:\n\s*[•\-*]?\s*(?:' . $stopAlt . ')\b)|$)/isu';
        if (preg_match($rx, $section, $m)) {
            $val = trim(preg_replace('/\s+/', ' ', $m[1]) ?? $m[1]);
            $val = trim($val, " \t\n\r-:|•");

            return $val !== '' ? $val : null;
        }

        return null;
    }
}
