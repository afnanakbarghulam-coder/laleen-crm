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
     * @param  list<list<array{x: float, y: float, text: string}>>  $pagesTokens
     * @return array<string, mixed>
     */
    public function extractReelsBlueprint(string $visualText, string $streamText = '', array $pagesTokens = []): array
    {
        $primary = $this->normalizeBlueprintText($visualText);
        $secondary = $streamText !== '' ? $this->normalizeBlueprintText($streamText) : '';
        $combined = $primary !== '' ? $primary : $secondary;

        [$title, $subtitle] = $this->extractTitleAndSubtitle($combined);
        if (($title === null || $subtitle === null) && $secondary !== '' && $secondary !== $combined) {
            [$sTitle, $sSub] = $this->extractTitleAndSubtitle($secondary);
            $title = $title ?? $sTitle;
            $subtitle = $subtitle ?? $sSub;
        }

        $compliance = $this->extractComplianceStandard($primary)
            ?? ($secondary !== '' ? $this->extractComplianceStandard($secondary) : null);

        $pillars = ! empty($pagesTokens) ? $this->extractPillarsFromCoordinatePages($pagesTokens) : [];
        if (empty($pillars)) {
            $pillars = $this->extractPillarArchitecture($primary);
        }
        if (empty($pillars) && $secondary !== '') {
            $pillars = $this->extractPillarArchitecture($secondary);
        }

        $moodboard = $this->extractEditorialMoodboard($primary, $pagesTokens);
        if ($secondary !== '') {
            $secMood = $this->extractEditorialMoodboard($secondary, []);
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
     * @param  list<list<array{x: float, y: float, text: string}>>  $pagesTokens
     * @return array<string, mixed>
     */
    public function extractStoriesBlueprint(string $visualText, string $streamText = '', array $pagesTokens = []): array
    {
        $primary = $this->normalizeBlueprintText($visualText);
        $secondary = $streamText !== '' ? $this->normalizeBlueprintText($streamText) : '';
        $combined = $primary !== '' ? $primary : $secondary;

        [$title, $subtitle] = $this->extractTitleAndSubtitle($combined);

        $campaignBanner = $this->extractCampaignBanner($primary)
            ?? ($secondary !== '' ? $this->extractCampaignBanner($secondary) : null);

        $weeklyRotation = ! empty($pagesTokens) ? $this->extractWeeklyMasterRotationFromCoordinatePages($pagesTokens) : [];
        if (count($weeklyRotation) < 5) {
            $weeklyRotation = $this->extractWeeklyMasterRotation($primary);
        }
        if (count($weeklyRotation) < 5 && $secondary !== '') {
            $secRot = $this->extractWeeklyMasterRotation($secondary);
            if (count($secRot) > count($weeklyRotation)) {
                $weeklyRotation = $secRot;
            }
        }
        // Support Daily 4-Act Funnel & Master Rotation (e.g. Laleen Rituals Slot | Posting Time | Funnel Role | Template Pool | Sticker)
        if (empty($weeklyRotation)) {
            $funnelRotation = ! empty($pagesTokens) ? $this->extractDailyFunnelRotationFromCoordinatePages($pagesTokens) : [];
            if (count($funnelRotation) < 3) {
                $funnelRotation = $this->extractDailyFunnelRotation($primary);
            }
            if (count($funnelRotation) < 3 && $secondary !== '') {
                $secFunnel = $this->extractDailyFunnelRotation($secondary);
                if (count($secFunnel) > count($funnelRotation)) {
                    $funnelRotation = $secFunnel;
                }
            }
            if (! empty($funnelRotation)) {
                $weeklyRotation = $funnelRotation;
            }
        }

        $weeklyThemes = $this->extractWeeklyThemes($primary);
        if (empty($weeklyThemes) && $secondary !== '') {
            $weeklyThemes = $this->extractWeeklyThemes($secondary);
        }

        $templateRef = ! empty($pagesTokens) ? $this->extractTemplateReferenceFromCoordinatePages($pagesTokens) : [];
        if (count($templateRef) < 5) {
            $templateRef = $this->extractTemplateReference($primary);
        }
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

        $rotRows = is_array($blueprint['weekly_master_rotation'] ?? null) ? $blueprint['weekly_master_rotation'] : [];
        $rotCount = count($rotRows);
        if ($rotCount > 0) {
            $isFunnelRotation = ($rotRows[0]['row_type'] ?? '') === 'funnel_slot';
            $badges[] = $isFunnelRotation
                ? "✓ {$rotCount}-Act Funnel Rotation"
                : "✓ {$rotCount}-Day Master Rotation";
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
        $stopRx = '/^(?:Part\s*1\b|Section\s*1\b|1\s*[.:\-)]\s*(?:Content\s+Pillar|Weekly\s+Master)|Compliance\b|Active\s+Campaign|Giveaway\s*(?:Banner|Campaign|Rules))/i';

        // Collect clean header lines before the first body section/box
        $headerLines = [];
        foreach (array_slice($lines, 0, 10) as $line) {
            if (preg_match($stopRx, $line)) {
                break;
            }
            if (preg_match('/^(?:Page\s+\d+|\d+\/\d+)$/i', $line)) {
                continue;
            }
            $headerLines[] = $line;
        }

        if (empty($headerLines)) {
            return [null, null];
        }

        $startIdx = 0;
        // Skip an ALL-CAPS brand/location eyebrow line (e.g. "LALEEN BEAUTY SALON · OLD AIRPORT & AL WAKRAH, DOHA")
        // when followed by a real document title line containing lowercase letters.
        if (count($headerLines) >= 2
            && preg_match('/[A-Z]/', $headerLines[0]) === 1
            && preg_match('/[a-z]/', $headerLines[0]) === 0
            && ! preg_match('/(?:Reel\s+Content\s+Plan|Story\s+(?:Daily\s+)?Content\s+Plan|Moodboard)/i', $headerLines[0])
            && preg_match('/[a-z]/', $headerLines[1]) === 1) {
            $startIdx = 1;
        }

        $title = $headerLines[$startIdx] ?? null;
        $cursor = $startIdx + 1;

        // Rejoin a 2-line wrapped display title (e.g. "30-Day Reel Content Plan & Editorial" + "Moodboard")
        if ($title !== null && isset($headerLines[$cursor])) {
            $nextLine = $headerLines[$cursor];
            $nextWordCount = count(preg_split('/\s+/', $nextLine) ?: []);
            $looksLikeTitleContinuation = (
                $nextWordCount <= 3
                && ! str_contains($nextLine, '·')
                && ! str_contains($nextLine, '+')
                && ! preg_match('/^(?:Doha|Pakistan|Branches|Offer-Free)/i', $nextLine)
                && (
                    preg_match('/(?:Editorial|Content|Daily|Monthly|Creative|&|and|-)$/i', $title) === 1
                    || preg_match('/^(?:Moodboard|Plan|Bible|Calendar|Strategy|Schedule|Guide)$/i', $nextLine) === 1
                )
            );
            if ($looksLikeTitleContinuation) {
                $title = trim($title . ' ' . $nextLine);
                $cursor++;
            }
        }

        $subtitleParts = [];
        for ($i = $cursor; $i < count($headerLines); $i++) {
            $subtitleParts[] = $headerLines[$i];
        }
        $subtitle = ! empty($subtitleParts)
            ? trim(preg_replace('/\s+/', ' ', implode(' ', $subtitleParts)) ?? '')
            : null;

        return [
            $title !== null ? mb_substr($title, 0, 250) : null,
            $subtitle !== null && $subtitle !== '' ? mb_substr($subtitle, 0, 480) : null,
        ];
    }

    protected function extractComplianceStandard(string $text): ?string
    {
        if (preg_match(
            '/(?:^|\n)\s*(?:(?:\d+\.\s*)?(?:Brand\s+|Execution\s+)?Compliance(?:\s*(?:&|and)\s*[A-Za-z]+)?\s+Standard(?:\s*[:\-])?)\s*\n?(.+?)(?=(?:\n\s*(?:Part\s*[12]\b|Section\s*[12]\b|1\s*[.:\-)]\s*(?:Content\s+Pillar|Pillar\s+Architecture)|2\s*[.:\-)]\s*Finalized\s+Reel))|$)/isu',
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
     * Coordinate-aware extractor for Part 1: Content Pillar Architecture (`Content Pillar | Mix | Reels / Mo | Funnel Role`).
     * Cleanly reconstructs wrapped 2-line pillar names (e.g. `Problem-Solving &\nEducation`, `Luxury Aesthetic &\nASMR`)
     * and preserves exact spacing (`9 Reels`, `7 Reels`, `6 Reels`, `3 Reels`).
     *
     * @param  list<list<array{x: float, y: float, text: string}>>  $pagesTokens
     * @return list<array{pillar: string, mix: string, reels_per_month: string, funnel_role: string}>
     */
    protected function extractPillarsFromCoordinatePages(array $pagesTokens): array
    {
        $rows = [];

        foreach ($pagesTokens as $tokens) {
            $lines = $this->groupTokensToVisualLines($tokens);
            $lineCount = count($lines);
            $headerIdx = null;
            $colXs = null;

            for ($i = 0; $i < $lineCount; $i++) {
                $lineToks = $lines[$i]['tokens'];
                $anchors = [];
                foreach ($lineToks as $tok) {
                    $t = trim($tok['text']);
                    if (! isset($anchors['pillar']) && preg_match('/^(?:Content\s+Pillar|Pillar)\b/i', $t)) {
                        $anchors['pillar'] = $tok['x'];
                    } elseif (! isset($anchors['mix']) && preg_match('/^Mix(?:\s*%)?$/i', $t)) {
                        $anchors['mix'] = $tok['x'];
                    } elseif (! isset($anchors['reels']) && preg_match('/^Reels\s*\/\s*Mo/i', $t)) {
                        $anchors['reels'] = $tok['x'];
                    } elseif (! isset($anchors['role']) && preg_match('/^(?:Funnel\s+Role|Primary\s+Footage|Role)/i', $t)) {
                        $anchors['role'] = $tok['x'];
                    }
                }
                if (isset($anchors['pillar'], $anchors['mix']) && (isset($anchors['reels']) || isset($anchors['role']))) {
                    asort($anchors);
                    $headerIdx = $i;
                    $colXs = $anchors;
                    break;
                }
            }

            if ($headerIdx === null || $colXs === null) {
                continue;
            }

            $roleOrder = array_keys($colXs);
            $xs = array_values($colXs);
            $bounds = [-INF];
            for ($c = 1; $c < count($xs); $c++) {
                $bounds[] = max($xs[$c - 1] + 5.0, $xs[$c] - 8.0);
            }

            $current = null;
            for ($i = $headerIdx + 1; $i < $lineCount; $i++) {
                $lineText = trim($lines[$i]['text']);
                if ($lineText === '' || $this->isFooterOrPageNumber($lineText)) {
                    continue;
                }
                if (preg_match('/^(?:Part\s*2\b|Section\s*2\b|2\s*[.:\-)]\s*Finalized\s+Reel|Finalized\s+Reel\s+Calendar|Total\b)/i', $lineText)) {
                    break;
                }

                $cells = array_fill_keys($roleOrder, []);
                foreach ($lines[$i]['tokens'] as $tok) {
                    $cIdx = 0;
                    for ($c = 1; $c < count($bounds); $c++) {
                        if ($tok['x'] >= $bounds[$c]) {
                            $cIdx = $c;
                        }
                    }
                    $cells[$roleOrder[$cIdx]][] = trim($tok['text']);
                }

                $cPillar = trim(implode(' ', $cells['pillar'] ?? []));
                $cMix = trim(implode(' ', $cells['mix'] ?? []));
                $cReels = trim(implode(' ', $cells['reels'] ?? []));
                $cRole = trim(implode(' ', $cells['role'] ?? []));

                if (preg_match('/^(\d{1,3}%)$/', $cMix, $mm)) {
                    if ($current !== null) {
                        $rows[] = $current;
                    }
                    $current = [
                        'pillar' => $cPillar,
                        'mix' => $mm[1],
                        'reels_per_month' => trim(preg_replace('/\s+/', ' ', $cReels) ?? $cReels),
                        'funnel_role' => $cRole,
                    ];
                } elseif ($current !== null) {
                    if ($cPillar !== '') {
                        $current['pillar'] = $this->joinWrappedText($current['pillar'], $cPillar);
                    }
                    if ($cReels !== '' && $current['reels_per_month'] === '') {
                        $current['reels_per_month'] = trim(preg_replace('/\s+/', ' ', $cReels) ?? $cReels);
                    }
                    if ($cRole !== '') {
                        $current['funnel_role'] = $this->joinWrappedText($current['funnel_role'], $cRole);
                    }
                }
            }

            if ($current !== null) {
                $rows[] = $current;
            }

            if (! empty($rows)) {
                break;
            }
        }

        return array_values(array_filter(
            $rows,
            static fn (array $r): bool => $r['pillar'] !== '' && ! preg_match('/^total$/i', $r['pillar'])
        ));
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
        $pendingPillarLines = [];

        $lineCount = count($lines);
        for ($i = 0; $i < $lineCount; $i++) {
            $line = $lines[$i];

            // Skip heading & column header lines
            if (preg_match('/^(?:Part\s*1\b|Section\s*1\b|1\s*[.:\-)]\s*Content\s+Pillar|Content\s+Pillar\s+Architecture|Content\s+Pillar\s+Mix\b|Pillar\s+Mix\b|Total\s+100%)/i', $line)) {
                continue;
            }

            // Pattern A: Inline row (with or without space before % e.g. "Transformations & Proof36% 9 Reels Stops...")
            if (preg_match('/^([A-Za-z][A-Za-z0-9 &\/+\-]{2,42}?)\s*[|]?\s*(\d{1,3}%)\s*[|]?\s*(\d{1,2}(?:\s*[-–]\s*\d{1,2})?(?:\s*Reels?(?:\/mo)?)?)\s*[|]?\s*(.*)$/iu', $line, $m)) {
                if ($current !== null) {
                    $pillars[] = $current;
                }
                $pendingPillarLines = [];
                $pillarName = trim($m[1], " \t\n\r-:|•");
                if (preg_match('/^total$/i', $pillarName)) {
                    $current = null;
                    continue;
                }
                $current = [
                    'pillar' => $pillarName,
                    'mix' => trim($m[2]),
                    'reels_per_month' => trim(preg_replace('/\s+/', ' ', $m[3]) ?? $m[3]),
                    'funnel_role' => trim($m[4], " \t\n\r-:|"),
                ];
                continue;
            }

            // Pattern B: Line starting with "28% 7 Reels Builds authority..." preceded by a 1-2 line wrapped pillar name
            if (preg_match('/^(\d{1,3}%)\s*[|]?\s*(\d{1,2}(?:\s*[-–]\s*\d{1,2})?(?:\s*Reels?(?:\/mo)?)?)\s*[|]?\s*(.*)$/iu', $line, $m2)) {
                $pillarName = trim(implode(' ', $pendingPillarLines));
                $pendingPillarLines = [];
                if ($current !== null) {
                    $pillars[] = $current;
                }
                if ($pillarName !== '' && ! preg_match('/^total$/i', $pillarName)) {
                    $current = [
                        'pillar' => trim($pillarName, " \t\n\r-:|•"),
                        'mix' => trim($m2[1]),
                        'reels_per_month' => trim(preg_replace('/\s+/', ' ', $m2[2]) ?? $m2[2]),
                        'funnel_role' => trim($m2[3], " \t\n\r-:|"),
                    ];
                } else {
                    $current = null;
                }
                continue;
            }

            // Look ahead 1-2 lines: if an upcoming line starts with `\d{1,3}%`, this line is the wrapped Pillar name (NOT previous funnel_role!)
            $upcomingIsPct = ($i + 1 < $lineCount && preg_match('/^\d{1,3}%\b/', $lines[$i + 1]) === 1)
                || ($i + 2 < $lineCount
                    && preg_match('/^\d{1,3}%\b/', $lines[$i + 2]) === 1
                    && preg_match('/[&\/]$/', $line) === 1);

            if ($upcomingIsPct) {
                $pendingPillarLines[] = $line;
                continue;
            }

            // Continuation prose line for current pillar's funnel_role
            if ($current !== null && ! preg_match('/^(?:Pillar|Mix|Reels\/Mo|Funnel\s+Role|Primary\s+Footage|Note:)/i', $line)) {
                $current['funnel_role'] = $this->joinWrappedText($current['funnel_role'], $line);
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
                        $reelsMo = trim(preg_replace('/\s+/', ' ', $filtered[$cursor]) ?? $filtered[$cursor]);
                        $cursor++;
                    }
                    while ($cursor < $cnt) {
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
     * @param  list<list<array{x: float, y: float, text: string}>>  $pagesTokens
     * @return array<string, mixed>|null
     */
    protected function extractEditorialMoodboard(string $text, array $pagesTokens = []): ?array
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
        $colorPalette = ! empty($pagesTokens) ? $this->extractColorSwatchesFromCoordinatePages($pagesTokens) : [];
        if (empty($colorPalette)) {
            $colorPalette = $this->extractColorSwatches($paletteSection !== '' ? $paletteSection : $moodSection);
        }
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
     * Coordinate-aware extractor for the 3-column Brand Color Palette table (`Swatch Role | Hex Code | Application & Surface Usage`).
     * Reconstructs multi-line roles (e.g. `Blush-Rose / Powder` + `Pink`) and multi-line usages completely without stray box glyphs.
     *
     * @param  list<list<array{x: float, y: float, text: string}>>  $pagesTokens
     * @return list<array{role: string, hex: string, usage: string}>
     */
    protected function extractColorSwatchesFromCoordinatePages(array $pagesTokens): array
    {
        $swatches = [];
        $seenHex = [];

        foreach ($pagesTokens as $tokens) {
            $lines = $this->groupTokensToVisualLines($tokens);
            $lineCount = count($lines);
            $headerIdx = null;
            $colXs = null;

            for ($i = 0; $i < $lineCount; $i++) {
                $anchors = [];
                foreach ($lines[$i]['tokens'] as $tok) {
                    $t = trim($tok['text']);
                    if (! isset($anchors['role']) && preg_match('/^Swatch\s+Role\b/i', $t)) {
                        $anchors['role'] = $tok['x'];
                    } elseif (! isset($anchors['hex']) && preg_match('/^Hex\s+Code\b/i', $t)) {
                        $anchors['hex'] = $tok['x'];
                    } elseif (! isset($anchors['usage']) && preg_match('/^(?:Application|Surface\s+Usage|Usage)/i', $t)) {
                        $anchors['usage'] = $tok['x'];
                    }
                }
                if (isset($anchors['role'], $anchors['hex'], $anchors['usage'])) {
                    asort($anchors);
                    $headerIdx = $i;
                    $colXs = $anchors;
                    break;
                }
            }

            if ($headerIdx === null || $colXs === null) {
                continue;
            }

            $roleOrder = array_keys($colXs);
            $xs = array_values($colXs);
            $bounds = [-INF];
            for ($c = 1; $c < count($xs); $c++) {
                $bounds[] = max($xs[$c - 1] + 5.0, $xs[$c] - 10.0);
            }

            $current = null;
            for ($i = $headerIdx + 1; $i < $lineCount; $i++) {
                $lineText = trim($lines[$i]['text']);
                if ($lineText === '' || $this->isFooterOrPageNumber($lineText)) {
                    continue;
                }
                if (preg_match('/^(?:Color\s+Grading|2\.\s*Video\s+Motion|Video\s+Motion)/i', $lineText)) {
                    break;
                }

                $cells = array_fill_keys($roleOrder, []);
                foreach ($lines[$i]['tokens'] as $tok) {
                    $cIdx = 0;
                    for ($c = 1; $c < count($bounds); $c++) {
                        if ($tok['x'] >= $bounds[$c]) {
                            $cIdx = $c;
                        }
                    }
                    $cells[$roleOrder[$cIdx]][] = trim($tok['text']);
                }

                $cRole = $this->cleanSwatchRole(implode(' ', $cells['role'] ?? []));
                $cHex = trim(implode(' ', $cells['hex'] ?? []));
                $cUsage = trim(implode(' ', $cells['usage'] ?? []));

                if (preg_match('/(#[0-9A-Fa-f]{6})\b/', $cHex, $hm)) {
                    $hex = strtoupper($hm[1]);
                    if (isset($seenHex[$hex])) {
                        continue;
                    }
                    $seenHex[$hex] = true;
                    if ($current !== null) {
                        $swatches[] = $current;
                    }
                    $current = [
                        'role' => $cRole !== '' ? $cRole : $hex,
                        'hex' => $hex,
                        'usage' => $cUsage,
                    ];
                } elseif ($current !== null) {
                    if ($cRole !== '') {
                        $current['role'] = $this->joinWrappedText($current['role'], $cRole);
                    }
                    if ($cUsage !== '') {
                        $current['usage'] = $this->joinWrappedText($current['usage'], $cUsage);
                    }
                }
            }

            if ($current !== null) {
                $swatches[] = $current;
            }

            if (! empty($swatches)) {
                break;
            }
        }

        return $swatches;
    }

    protected function cleanSwatchRole(string $raw): string
    {
        // Strip stray Unicode square/checkbox glyph placeholders (☐ ☑ ☒ □ ■ ▪ ▫ ▬ ▮ ▯)
        $clean = preg_replace('/[\x{25A0}-\x{25FF}\x{2610}-\x{2612}]+/u', '', $raw) ?? $raw;
        $clean = trim(preg_replace('/\s+/', ' ', $clean) ?? $clean);

        return trim($clean, " \t\n\r-:|•");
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

                $role = $this->cleanSwatchRole($m[1]);
                $usage = trim($m[3], " \t\n\r-:|•");

                // Stacked cell fallback: if role was on the 1-2 lines right above a standalone "#HEX" line
                if ($role === '' && $i > 0 && ! preg_match('/#[0-9A-Fa-f]{6}|Swatch\s+Role|Hex\s+Code|Application/i', $lines[$i - 1])) {
                    $roleParts = [$this->cleanSwatchRole($lines[$i - 1])];
                    if ($i > 1 && preg_match('/[&\/]$/', $lines[$i - 2]) && ! preg_match('/#[0-9A-Fa-f]{6}|Swatch\s+Role/i', $lines[$i - 2])) {
                        array_unshift($roleParts, $this->cleanSwatchRole($lines[$i - 2]));
                    }
                    $role = trim(implode(' ', array_filter($roleParts)));
                }

                // Collect wrapped usage continuation lines directly beneath this swatch row
                $usageParts = $usage !== '' ? [$usage] : [];
                $k = $i + 1;
                while ($k < $count) {
                    if (preg_match('/#[0-9A-Fa-f]{6}|^Color\s+Grading/i', $lines[$k])) {
                        break;
                    }
                    // Stop if the next line is the next swatch's hex (so `$lines[$k]` is the next swatch's role!)
                    if ($k + 1 < $count && preg_match('/^#[0-9A-Fa-f]{6}\b/', $lines[$k + 1])) {
                        break;
                    }
                    if ($k + 2 < $count && preg_match('/^#[0-9A-Fa-f]{6}\b/', $lines[$k + 2]) && preg_match('/[&\/]$/', $lines[$k])) {
                        break;
                    }
                    $usageParts[] = $lines[$k];
                    $k++;
                }
                $usage = trim(implode(' ', $usageParts));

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
        // Inspect everything before the first Week 1 or Day 1 schedule block (covers banners placed
        // either above Section 1 OR below Section 2's intro paragraph as in the 13-page Salon PDF)
        $head = $text;
        if (preg_match('/(?:^|\n)\s*(?:(?:\d+\.\s*)?Week\s+1\b|Day\s+1\s*\()/iu', $text, $m, PREG_OFFSET_CAPTURE)) {
            $head = trim(substr($text, 0, $m[0][1]));
        }

        // Pattern A: Explicit Campaign / Giveaway / Holiday Giveaway / December QND & NYE VIP Giveaway callout
        if (preg_match(
            '/(?:^|\n)\s*((?:Active\s+Campaign(?:\s*\/\s*Giveaway)?|Campaign\s*(?:Banner|&\s*Giveaway|\/\s*Giveaway|Rules?)|(?:[A-Z][A-Za-z0-9 &\/\-]{0,45}\s+)?Giveaway(?:\s*(?:Banner|Campaign|Rules?|Alert))?(?:\s*\([^)\n]{2,40}\))?|Promo\s+Banner)\s*[:\-—]\s*.+?)(?=(?:\n\s*(?:Section\s*1\b|1\s*[.:\-)]\s*Weekly|Weekly\s+Master\s+Rotation|(?:\d+\.\s*)?Week\s+1\b|Day\s+1\b))|$)/isu',
            $head,
            $bm
        )) {
            $raw = trim(preg_replace('/\s+/', ' ', $bm[1]) ?? $bm[1]);
            // Strip generic "Active Campaign / Giveaway:" prefix while preserving named titles like "December QND & NYE VIP Giveaway (Active through 31 Dec):"
            $raw = preg_replace('/^(?:Active\s+Campaign(?:\s*\/\s*Giveaway)?|Campaign\s*Banner|Promo\s+Banner)\s*[:\-—]\s*/i', '', $raw) ?? $raw;
            $raw = trim($raw, " \t\n\r-:|");

            return $raw !== '' ? $raw : null;
        }

        // Pattern B: Production Standards & Guardrails callout (e.g. Laleen Rituals 5-Story PDF Page 1)
        if (preg_match(
            '/(?:^|\n)\s*(Production\s+Standards(?:\s*&\s*Guardrails)?\s*[:\-—]\s*.+?)(?=(?:\n\s*(?:Section\s*1\b|1\s*[.:\-)]\s*Weekly|Weekly\s+Master\s+Rotation|(?:\d+\.\s*)?Week\s+1\b|Day\s+1\b))|$)/isu',
            $head,
            $pm
        )) {
            $raw = trim(preg_replace('/\s+/', ' ', $pm[1]) ?? $pm[1]);
            $raw = trim($raw, " \t\n\r-:|");

            return $raw !== '' ? $raw : null;
        }

        // Pattern C: Phase 1 Lock / Phase 2 Unlock launch guardrail box (e.g. Laleen Rituals 4-Story PDF Page 1)
        if (preg_match(
            '/(?:^|\n)\s*(Phase\s+1\s+Lock\b.+?)(?=(?:\n\s*(?:Section\s*1\b|1\s*[.:\-)]\s*Weekly|(?:\d+\.\s*)?Week\s+1\b|Day\s+1\b))|$)/isu',
            $head,
            $phm
        )) {
            $raw = trim(preg_replace('/\s+/', ' ', $phm[1]) ?? $phm[1]);
            $raw = trim($raw, " \t\n\r-:|");

            return $raw !== '' ? $raw : null;
        }

        return null;
    }

    /**
     * Coordinate-aware extractor for `1. Daily 4-Act Funnel & Master Rotation (PKT Schedule)`
     * (`Slot | Posting Time | Funnel Role | Template Pool | Instagram Sticker / Action`).
     *
     * @param  list<list<array{x: float, y: float, text: string}>>  $pagesTokens
     * @return list<array<string, mixed>>
     */
    protected function extractDailyFunnelRotationFromCoordinatePages(array $pagesTokens): array
    {
        $rows = [];

        foreach ($pagesTokens as $tokens) {
            $lines = $this->groupTokensToVisualLines($tokens);
            $lineCount = count($lines);
            $headerEndIdx = null;
            $colXs = null;

            for ($i = 0; $i < $lineCount; $i++) {
                $candToks = $lines[$i]['tokens'];
                $endIdx = $i;
                if ($i + 1 < $lineCount && abs($lines[$i]['y'] - $lines[$i + 1]['y']) <= 22.0) {
                    $nextText = trim($lines[$i + 1]['text']);
                    if (! preg_match('/^(?:Story\s*1|S1)\b/i', $nextText)) {
                        $candToks = array_merge($candToks, $lines[$i + 1]['tokens']);
                        $endIdx = $i + 1;
                    }
                }

                $anchors = [];
                foreach ($candToks as $tok) {
                    $t = trim($tok['text']);
                    if (! isset($anchors['slot']) && preg_match('/^Slot$/i', $t)) {
                        $anchors['slot'] = $tok['x'];
                    } elseif (! isset($anchors['time']) && preg_match('/^Posting\s+Time/i', $t)) {
                        $anchors['time'] = $tok['x'];
                    } elseif (! isset($anchors['role']) && preg_match('/^Funnel\s+Role/i', $t)) {
                        $anchors['role'] = $tok['x'];
                    } elseif (! isset($anchors['pool']) && preg_match('/^Template\s+Pool/i', $t)) {
                        $anchors['pool'] = $tok['x'];
                    } elseif (! isset($anchors['sticker']) && preg_match('/^(?:Instagram\s+Sticker|Sticker\s*\/|Action)/i', $t)) {
                        $anchors['sticker'] = $tok['x'];
                    }
                }

                if (isset($anchors['slot'], $anchors['role']) && (isset($anchors['time']) || isset($anchors['pool']))) {
                    asort($anchors);
                    $headerEndIdx = $endIdx;
                    $colXs = $anchors;
                    break;
                }
            }

            if ($headerEndIdx === null || $colXs === null) {
                continue;
            }

            $roleOrder = array_keys($colXs);
            $xs = array_values($colXs);
            $bounds = [-INF];
            for ($c = 1; $c < count($xs); $c++) {
                $bounds[] = max($xs[$c - 1] + 5.0, $xs[$c] - 8.0);
            }

            $current = null;
            $seenSlots = [];

            for ($i = $headerEndIdx + 1; $i < $lineCount; $i++) {
                $lineText = trim($lines[$i]['text']);
                if ($lineText === '' || $this->isFooterOrPageNumber($lineText)) {
                    continue;
                }
                if (preg_match('/^(?:2\.\s*30-Day|Section\s*2\b|Day\s+1\s*\(|Week\s+1\b|Phase\s+1\s+Lock)/i', $lineText)) {
                    break;
                }

                $cells = array_fill_keys($roleOrder, []);
                foreach ($lines[$i]['tokens'] as $tok) {
                    $cIdx = 0;
                    for ($c = 1; $c < count($bounds); $c++) {
                        if ($tok['x'] >= $bounds[$c]) {
                            $cIdx = $c;
                        }
                    }
                    $cells[$roleOrder[$cIdx]][] = trim($tok['text']);
                }

                $cSlot = trim(implode(' ', $cells['slot'] ?? []));
                $cTime = trim(implode(' ', $cells['time'] ?? []));
                $cRole = trim(implode(' ', $cells['role'] ?? []));
                $cPool = trim(implode(' ', $cells['pool'] ?? []));
                $cSticker = trim(implode(' ', $cells['sticker'] ?? []));

                if (preg_match('/^(?:Story\s*|S)([1-5])\b/i', $cSlot, $sm)) {
                    $slotNum = (int) $sm[1];
                    if (isset($seenSlots[$slotNum])) {
                        continue;
                    }
                    $seenSlots[$slotNum] = true;
                    if ($current !== null) {
                        $rows[] = $this->finalizeFunnelRotationRow($current);
                    }
                    $current = [
                        'row_type' => 'funnel_slot',
                        'slot_number' => $slotNum,
                        'slot' => 'Story ' . $slotNum,
                        'posting_time' => $cTime,
                        'funnel_role' => $cRole,
                        'template_pool' => $cPool,
                        'sticker_action' => $cSticker,
                    ];
                } elseif ($current !== null) {
                    if ($cTime !== '') {
                        $current['posting_time'] = $this->joinWrappedText($current['posting_time'], $cTime);
                    }
                    if ($cRole !== '') {
                        $current['funnel_role'] = $this->joinWrappedText($current['funnel_role'], $cRole);
                    }
                    if ($cPool !== '') {
                        $current['template_pool'] = $this->joinWrappedText($current['template_pool'], $cPool);
                    }
                    if ($cSticker !== '') {
                        $current['sticker_action'] = $this->joinWrappedText($current['sticker_action'], $cSticker);
                    }
                }
            }

            if ($current !== null) {
                $rows[] = $this->finalizeFunnelRotationRow($current);
            }

            if (count($rows) >= 3) {
                break;
            }
        }

        return $rows;
    }

    /**
     * Text fallback for `1. Daily 4-Act Funnel & Master Rotation (PKT Schedule)`.
     *
     * @return list<array<string, mixed>>
     */
    protected function extractDailyFunnelRotation(string $text): array
    {
        $section = $this->sliceSection(
            $text,
            '/(?:^|\n)\s*(?:1\s*[.:\-)]\s*Daily\s+\d+\-Act\s+Funnel[^\n]*|Daily\s+\d+\-Act\s+Funnel[^\n]*)/iu',
            '/(?:^|\n)\s*(?:2\s*[.:\-)]\s*(?:30-Day|Daily\s+Story)|Section\s*2\b|Phase\s+1\s+Lock|Week\s+1\b|Day\s+1\s*\()/iu'
        );

        if ($section === '') {
            return [];
        }

        preg_match_all('/(?:^|\n)\s*(Story\s*([1-5]))\b\s*([^\n]*)/i', $section, $matches, PREG_OFFSET_CAPTURE);
        $rows = [];
        $seen = [];
        $count = count($matches[0]);

        for ($i = 0; $i < $count; $i++) {
            $slotNum = (int) $matches[2][$i][0];
            if (isset($seen[$slotNum])) {
                continue;
            }
            $seen[$slotNum] = true;

            $firstRest = trim($matches[3][$i][0]);
            $startPos = $matches[0][$i][1] + strlen($matches[0][$i][0]);
            $endPos = ($i + 1 < $count) ? $matches[0][$i + 1][1] : strlen($section);
            $extra = trim(substr($section, $startPos, $endPos - $startPos));
            $rowRaw = trim(preg_replace('/\s+/', ' ', $firstRest . ' ' . $extra) ?? '');

            $postingTime = '';
            if (preg_match('/^(\d{1,2}:\d{2}\s*(?:AM|PM)(?:\s*(?:PKT|AST|QAT))?)\s+/i', $rowRaw, $tm)) {
                $postingTime = trim($tm[1]);
                $rowRaw = trim(substr($rowRaw, strlen($tm[0])));
            }

            $funnelRole = $rowRaw;
            $templatePool = '';
            $stickerAction = '';

            if (preg_match('/\b(Category\s*\d+\s*\([^)]+\))\s*(.*)$/iu', $rowRaw, $pm, PREG_OFFSET_CAPTURE)) {
                $funnelRole = trim(substr($rowRaw, 0, $pm[0][1]));
                $templatePool = trim($pm[1][0]);
                $stickerAction = trim($pm[2][0]);
            }

            $rows[] = $this->finalizeFunnelRotationRow([
                'row_type' => 'funnel_slot',
                'slot_number' => $slotNum,
                'slot' => 'Story ' . $slotNum,
                'posting_time' => $postingTime,
                'funnel_role' => $funnelRole,
                'template_pool' => $templatePool,
                'sticker_action' => $stickerAction,
            ]);
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    protected function finalizeFunnelRotationRow(array $row): array
    {
        $roleText = trim((string) ($row['funnel_role'] ?? ''));
        $categoryLabel = null;
        if (preg_match('/^([A-Za-z][A-Za-z0-9 \/\-&]{1,26}?)\s*:/', $roleText, $cm)) {
            $categoryLabel = trim($cm[1]);
        }

        return array_merge($row, [
            'category_label' => $categoryLabel,
            'day' => (string) ($row['slot'] ?? ''),
            'service_focus' => $roleText,
            'template_stack' => (string) ($row['template_pool'] ?? ''),
            'dm_keyword' => (string) ($row['posting_time'] ?? ''),
            'story5_sticker' => (string) ($row['sticker_action'] ?? ''),
        ]);
    }

    /**
     * Coordinate-aware extractor for Section 1: Weekly Master Rotation (`Day | Service Focus | Template Stack | DM Keyword / S4 Link | Story 5 Sticker`).
     * Prevents wrapped multi-line Service Focus text from bleeding into Story 5 Sticker.
     *
     * @param  list<list<array{x: float, y: float, text: string}>>  $pagesTokens
     * @return list<array{day: string, service_focus: string, template_stack: string, dm_keyword: string, story5_sticker: string}>
     */
    protected function extractWeeklyMasterRotationFromCoordinatePages(array $pagesTokens): array
    {
        $dayAlt = implode('|', self::DAYS_OF_WEEK);
        $rows = [];

        foreach ($pagesTokens as $tokens) {
            $lines = $this->groupTokensToVisualLines($tokens);
            $lineCount = count($lines);
            $headerEndIdx = null;
            $colXs = null;

            for ($i = 0; $i < $lineCount; $i++) {
                $candToks = $lines[$i]['tokens'];
                $endIdx = $i;
                // Header can wrap across 2 lines (e.g. "DM" / "Keyword", "Story 5 Engagement" / "Sticker")
                if ($i + 1 < $lineCount && abs($lines[$i]['y'] - $lines[$i + 1]['y']) <= 22.0) {
                    $nextText = trim($lines[$i + 1]['text']);
                    if (! preg_match('/^Monday\b/i', $nextText)) {
                        $candToks = array_merge($candToks, $lines[$i + 1]['tokens']);
                        $endIdx = $i + 1;
                    }
                }

                $anchors = [];
                foreach ($candToks as $tok) {
                    $t = trim($tok['text']);
                    if (! isset($anchors['day']) && preg_match('/^Day$/i', $t)) {
                        $anchors['day'] = $tok['x'];
                    } elseif (! isset($anchors['focus']) && preg_match('/^(?:Service\s+Focus|Focus\s+Product|Focus\b)/i', $t)) {
                        $anchors['focus'] = $tok['x'];
                    } elseif (! isset($anchors['stack']) && preg_match('/^Template\s+Stack/i', $t)) {
                        $anchors['stack'] = $tok['x'];
                    } elseif (! isset($anchors['dm']) && preg_match('/^(?:DM(?:\s+Keyword)?|S4\s+Link(?:\s+Sticker)?|Keyword|CTA)/i', $t)) {
                        $anchors['dm'] = $tok['x'];
                    } elseif (! isset($anchors['sticker']) && preg_match('/^(?:Story\s*5|S5\s+Native|Engagement\s+Sticker)/i', $t)) {
                        $anchors['sticker'] = $tok['x'];
                    }
                }

                if (isset($anchors['day'], $anchors['focus'], $anchors['stack']) && (isset($anchors['dm']) || isset($anchors['sticker']))) {
                    asort($anchors);
                    $headerEndIdx = $endIdx;
                    $colXs = $anchors;
                    break;
                }
            }

            if ($headerEndIdx === null || $colXs === null) {
                continue;
            }

            $roleOrder = array_keys($colXs);
            $xs = array_values($colXs);
            $bounds = [-INF];
            for ($c = 1; $c < count($xs); $c++) {
                $bounds[] = max($xs[$c - 1] + 5.0, $xs[$c] - 8.0);
            }

            $current = null;
            $seenDays = [];
            for ($i = $headerEndIdx + 1; $i < $lineCount; $i++) {
                $lineText = trim($lines[$i]['text']);
                if ($lineText === '' || $this->isFooterOrPageNumber($lineText)) {
                    continue;
                }
                if (preg_match('/^(?:2\.\s*30-Day|Section\s*2\b|\*Automatic|Day\s+1\s*\(|Week\s+1\b)/i', $lineText)) {
                    break;
                }

                $cells = array_fill_keys($roleOrder, []);
                foreach ($lines[$i]['tokens'] as $tok) {
                    $cIdx = 0;
                    for ($c = 1; $c < count($bounds); $c++) {
                        if ($tok['x'] >= $bounds[$c]) {
                            $cIdx = $c;
                        }
                    }
                    $cells[$roleOrder[$cIdx]][] = trim($tok['text']);
                }

                $cDay = trim(implode(' ', $cells['day'] ?? []));
                $cFocus = trim(implode(' ', $cells['focus'] ?? []));
                $cStack = trim(implode(' ', $cells['stack'] ?? []));
                $cDm = trim(implode(' ', $cells['dm'] ?? []));
                $cSticker = trim(implode(' ', $cells['sticker'] ?? []));

                // Handle wrapped day names like "Wednesda" + "y" on next line
                $matchedDay = null;
                if (preg_match('/^(' . $dayAlt . ')$/i', $cDay, $dm)) {
                    $matchedDay = ucfirst(strtolower($dm[1]));
                } elseif (preg_match('/^Wednesda$/i', $cDay)) {
                    $matchedDay = 'Wednesday';
                }

                if ($matchedDay !== null && ! isset($seenDays[$matchedDay])) {
                    $seenDays[$matchedDay] = true;
                    if ($current !== null) {
                        $rows[] = $current;
                    }
                    $stackClean = trim(preg_replace('/[\s·•,|]+/', ' ', $cStack) ?? $cStack);
                    $current = [
                        'day' => $matchedDay,
                        'service_focus' => $cFocus,
                        'template_stack' => $stackClean,
                        'dm_keyword' => $cDm,
                        'story5_sticker' => $cSticker,
                    ];
                } elseif ($current !== null) {
                    if ($cFocus !== '') {
                        $current['service_focus'] = $this->joinWrappedText($current['service_focus'], $cFocus);
                    }
                    if ($cStack !== '') {
                        $stackPart = trim(preg_replace('/[\s·•,|]+/', ' ', $cStack) ?? $cStack);
                        $current['template_stack'] = trim($current['template_stack'] . ' ' . $stackPart);
                    }
                    if ($cDm !== '') {
                        $current['dm_keyword'] = $this->joinWrappedText($current['dm_keyword'], $cDm);
                    }
                    if ($cSticker !== '') {
                        $current['story5_sticker'] = $this->joinWrappedText($current['story5_sticker'], $cSticker);
                    }
                }
            }

            if ($current !== null) {
                $rows[] = $current;
            }

            if (count($rows) >= 5) {
                break;
            }
        }

        return $rows;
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
     * Extract Week 1 – Week 4 Theme headers (`[{week_label, date_range, theme}]`),
     * including wrapped 2-line theme headings (e.g. "NYE Offer Push, Paid Ads Alignment &\nGiveaway Launch").
     *
     * @return list<array{week_label: string, date_range: ?string, theme: string}>
     */
    public function extractWeeklyThemes(string $text): array
    {
        $themes = [];
        $seen = [];

        $lines = explode("\n", $text);
        $lineCount = count($lines);
        $monthAlt = '(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)[a-z]*';
        $rangeRx = '/(\d{1,2}\s+' . $monthAlt . '(?:\s+\d{4})?\s*(?:-|to|–|—)\s*\d{1,2}\s+' . $monthAlt . '(?:\s+\d{4})?|' . $monthAlt . '\s+\d{1,2}\s*(?:-|to|–|—)\s*' . $monthAlt . '\s+\d{1,2})/i';

        for ($i = 0; $i < $lineCount; $i++) {
            $line = trim($lines[$i]);
            if (! preg_match('/^(?:\d+\.\s*)?(Week\s*[1-5])\b\s*([^(\n]{0,45}?)(?:\(\s*([^)\n]{3,55})\s*\)\s*)?[:\-—|·]?\s*(.*)$/i', $line, $m)) {
                continue;
            }

            $weekLabel = ucwords(strtolower(trim(preg_replace('/\s+/', ' ', $m[1]) ?? $m[1])));
            if (isset($seen[$weekLabel])) {
                continue;
            }

            $preParenTitle = trim((string) ($m[2] ?? ''), " \t\n\r-—:|·•&");
            $parenRange = trim((string) ($m[3] ?? ''));
            $rest = trim((string) ($m[4] ?? ''));

            // If there was no parenthesized range on the line, $m[2] captured the full inline theme
            if ($parenRange === '' && $preParenTitle !== '') {
                $rest = trim($preParenTitle . ($rest !== '' ? ' ' . $rest : ''));
                $preParenTitle = '';
            }

            // Ignore incidental prose mentions like "Week 1 starts with a giveaway..."
            if ($rest !== '' && preg_match('/^(?:is|was|will|can|should|of|in)\b/i', $rest)) {
                continue;
            }

            // Collect up to 2 immediately following wrapped title lines before the next Day N header
            $k = $i + 1;
            $contCount = 0;
            while ($contCount < 2 && $k < $lineCount) {
                $nextLine = trim($lines[$k]);
                if ($nextLine === ''
                    || preg_match('/^(?:Day\s+\d|(?:\d+\.\s*)?Week\s*[1-5]\b|Slot\b|S[1-5]\b|Section\s*\d|Part\s*\d|\d+\.\s*(?:Locked|Master))/i', $nextLine)
                    || $this->isFooterOrPageNumber($nextLine)) {
                    break;
                }
                // Only merge short wrapped heading continuations (<= 65 chars)
                if (mb_strlen($nextLine) > 65) {
                    break;
                }
                $rest = $this->joinWrappedText($rest, $nextLine);
                $k++;
                $contCount++;
            }

            $dateRange = $parenRange !== '' ? $parenRange : null;
            if ($dateRange === null && preg_match('/\(\s*([^)\n]{3,55})\s*\)/', $rest, $pm2)) {
                if (preg_match('/' . $monthAlt . '|Days?\s+\d/i', $pm2[1])) {
                    $dateRange = trim($pm2[1]);
                    $beforeParen = trim(substr($rest, 0, strpos($rest, $pm2[0])), " \t\n\r-—:|·•&");
                    $afterParen = trim(substr($rest, strpos($rest, $pm2[0]) + strlen($pm2[0])), " \t\n\r-—:|·•");
                    $rest = ($beforeParen !== '' && $afterParen !== '')
                        ? ($beforeParen . ' — ' . $afterParen)
                        : trim($beforeParen . ' ' . $afterParen);
                }
            }
            if ($dateRange === null && preg_match($rangeRx, $rest, $rm)) {
                $dateRange = trim($rm[1]);
                $rest = trim(str_replace($rm[0], '', $rest));
            }

            $cleanTheme = trim($rest, " \t\n\r-—:|·•&");
            if (str_starts_with($cleanTheme, '(') && str_ends_with($cleanTheme, ')') && substr_count($cleanTheme, '(') === 1) {
                $cleanTheme = trim(substr($cleanTheme, 1, -1));
            }
            if ($preParenTitle !== '' && $cleanTheme !== '') {
                $cleanTheme = $preParenTitle . ' — ' . $cleanTheme;
            } elseif ($preParenTitle !== '') {
                $cleanTheme = $preParenTitle;
            }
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
     * Coordinate-aware extractor for Section 3: Locked 13-Template Reference (`Slot | Code | Starter Composition ID | Locked Design & Usage Standard`).
     * Supports multi-page template tables (e.g. Rituals Pages 15–16) and wrapped hyphenated composition IDs.
     *
     * @param  list<list<array{x: float, y: float, text: string}>>  $pagesTokens
     * @return list<array{slot: string, code: string, composition_id: string, standard: string}>
     */
    protected function extractTemplateReferenceFromCoordinatePages(array $pagesTokens): array
    {
        $rows = [];
        $seenCodes = [];
        $activeCols = null;
        $current = null;

        foreach ($pagesTokens as $tokens) {
            $lines = $this->groupTokensToVisualLines($tokens);
            $lineCount = count($lines);
            $headerIdx = null;

            for ($i = 0; $i < $lineCount; $i++) {
                $anchors = [];
                foreach ($lines[$i]['tokens'] as $tok) {
                    $t = trim($tok['text']);
                    if (! isset($anchors['slot']) && preg_match('/^(?:Slot|Category)$/i', $t)) {
                        $anchors['slot'] = $tok['x'];
                    } elseif (! isset($anchors['code']) && preg_match('/^Code$/i', $t)) {
                        $anchors['code'] = $tok['x'];
                    } elseif (! isset($anchors['comp']) && preg_match('/^(?:Starter\s+Composition|Composition\s+ID|Template\s+Name)/i', $t)) {
                        $anchors['comp'] = $tok['x'];
                    } elseif (! isset($anchors['std']) && preg_match('/^(?:Locked\s+Design|Design\s*&|Duration\s*&|Usage\s+Standard|Standard)/i', $t)) {
                        $anchors['std'] = $tok['x'];
                    }
                }

                if (isset($anchors['slot'], $anchors['code']) && (isset($anchors['comp']) || isset($anchors['std']))) {
                    asort($anchors);
                    $roleOrder = array_keys($anchors);
                    $xs = array_values($anchors);
                    $bounds = [-INF];
                    for ($c = 1; $c < count($xs); $c++) {
                        $bounds[] = max($xs[$c - 1] + 5.0, $xs[$c] - 8.0);
                    }
                    $activeCols = ['roles' => $roleOrder, 'bounds' => $bounds];
                    $headerIdx = $i;
                    break;
                }
            }

            if ($activeCols === null) {
                continue;
            }

            $roleOrder = $activeCols['roles'];
            $bounds = $activeCols['bounds'];
            $startRow = $headerIdx !== null ? $headerIdx + 1 : 0;

            for ($i = $startRow; $i < $lineCount; $i++) {
                $lineText = trim($lines[$i]['text']);
                if ($lineText === '' || $this->isFooterOrPageNumber($lineText)) {
                    continue;
                }
                // Skip repeated mid-page table header lines (e.g. Page 13 split between 4A and 4B)
                if (preg_match('/^(?:(?:Slot|Category)\s+Code\s+(?:Starter\s+Composition|Template\s+Name))/i', $lineText)) {
                    continue;
                }
                if (preg_match('/^(?:Section\s*4\b|Part\s*4\b|Appendix\b|Weekly\s+Batch\s+Production|Pre-Publish\s+QA)/i', $lineText)) {
                    $activeCols = null;
                    break;
                }

                $cells = array_fill_keys($roleOrder, []);
                foreach ($lines[$i]['tokens'] as $tok) {
                    $cIdx = 0;
                    for ($c = 1; $c < count($bounds); $c++) {
                        if ($tok['x'] >= $bounds[$c]) {
                            $cIdx = $c;
                        }
                    }
                    $cells[$roleOrder[$cIdx]][] = trim($tok['text']);
                }

                $cSlot = trim(implode(' ', $cells['slot'] ?? []));
                $cCode = strtoupper(trim(implode(' ', $cells['code'] ?? [])));
                $cComp = trim(implode(' ', $cells['comp'] ?? []));
                $cStd = trim(implode(' ', $cells['std'] ?? []));

                if (preg_match('/^([1-5][A-Z])$/', $cCode, $cm) && ! isset($seenCodes[$cm[1]])) {
                    $code = $cm[1];
                    $seenCodes[$code] = true;
                    if ($current !== null) {
                        $rows[] = $current;
                    }
                    if (preg_match('/(?:Story\s*|S)([1-5])\b/i', $cSlot, $slm)) {
                        $slotLabel = 'S' . $slm[1];
                    } else {
                        $slotLabel = 'S' . $code[0];
                    }
                    $current = [
                        'slot' => $slotLabel,
                        'code' => $code,
                        'composition_id' => $cComp,
                        'standard' => $cStd,
                    ];
                } elseif ($current !== null) {
                    if ($cComp !== '') {
                        $current['composition_id'] = $this->joinWrappedText($current['composition_id'], $cComp);
                    }
                    if ($cStd !== '') {
                        $current['standard'] = $this->joinWrappedText($current['standard'], $cStd);
                    }
                }
            }
        }

        if ($current !== null) {
            $rows[] = $current;
        }

        return $rows;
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
            '/(?:^|\n)\s*(?:Section\s*3\b[^\n]*|3\s*[.:\-)]\s*(?:Master\s+Story\s+System\s+|Locked\s+)?(?:\d+\-)?Template\s+Reference[^\n]*|(?:Master\s+Story\s+System\s+|Locked\s+)(?:\d+\-)?Template\s+Reference[^\n]*)/iu',
            '/(?:^|\n)\s*(?:Section\s*4\b|Part\s*4\b|Appendix\b|Weekly\s+Batch\s+Production|Pre-Publish\s+QA)/iu'
        );

        if ($section === '') {
            return [];
        }

        // Split cleanly at each template code row (supports 1A–5D AND 1A–4Q)
        $pattern = '/(?:^|\n)\s*(?:((?:S|Story\s*)[1-5](?:\s*\(Cat\s*[1-5]\))?)\s*[|:\-]?\s*)?([1-5][A-Z])\b\s*[|:\-]?\s*([^\n]*)/i';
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
            if ($this->isFooterOrPageNumber($t)) {
                continue;
            }
            $lines[] = $t;
        }

        $joined = implode("\n", $lines);
        // Rejoin soft-hyphenated compound words & numeric ranges broken across line wraps (e.g. "price-\nfree", "38-\n40px", "f208-\n540")
        $joined = preg_replace('/([A-Za-z0-9])-\s*\n\s*([A-Za-z0-9])/', '$1-$2', $joined) ?? $joined;

        return trim($joined);
    }

    protected function isFooterOrPageNumber(string $trimmed): bool
    {
        if (preg_match('/^(?:page\s+\d+(?:\s*(?:of|\/)\s*\d+)?|\d+\s*\/\s*\d+|-\s*\d+\s*-)$/i', $trimmed) === 1) {
            return true;
        }

        return preg_match('/\bpage\s+\d+\s+of\s+\d+\s*$/i', $trimmed) === 1;
    }

    /**
     * Group positioned page tokens into top-to-bottom visual lines for coordinate-aware blueprint table parsing.
     *
     * @param  list<array{x: float, y: float, text: string}>  $tokens
     * @return list<array{y: float, tokens: list<array{x: float, y: float, text: string}>, text: string}>
     */
    protected function groupTokensToVisualLines(array $tokens, float $yTolerance = 3.5): array
    {
        if (empty($tokens)) {
            return [];
        }

        $sorted = $tokens;
        usort($sorted, static function (array $a, array $b): int {
            if (abs($a['y'] - $b['y']) > 0.01) {
                return $b['y'] <=> $a['y'];
            }

            return $a['x'] <=> $b['x'];
        });

        $lines = [];
        foreach ($sorted as $tok) {
            $placed = false;
            $lastIdx = count($lines) - 1;
            if ($lastIdx >= 0 && abs($lines[$lastIdx]['y'] - $tok['y']) <= $yTolerance) {
                $lines[$lastIdx]['tokens'][] = $tok;
                $placed = true;
            }
            if (! $placed) {
                $lines[] = [
                    'y' => $tok['y'],
                    'tokens' => [$tok],
                    'text' => '',
                ];
            }
        }

        $out = [];
        foreach ($lines as $line) {
            usort($line['tokens'], static fn (array $a, array $b): int => $a['x'] <=> $b['x']);
            $text = trim(preg_replace('/\s+/', ' ', implode(' ', array_map(static fn (array $t): string => trim($t['text']), $line['tokens']))) ?? '');
            if ($text === '' || $this->isFooterOrPageNumber($text)) {
                continue;
            }
            $line['text'] = $text;
            $out[] = $line;
        }

        return $out;
    }

    protected function joinWrappedText(string $prev, string $next): string
    {
        $prev = trim($prev);
        $next = trim($next);
        if ($prev === '') {
            return $next;
        }
        if ($next === '') {
            return $prev;
        }
        if (preg_match('/[A-Za-z0-9]-$/', $prev) === 1 && preg_match('/^[A-Za-z0-9]/', $next) === 1) {
            return $prev . $next;
        }

        return $prev . ' ' . $next;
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

        $rx = '/(?:^|\n)\s*[•\-*]?\s*(?:' . $labelAlt . ')(?:\s*(\([^)\n]{1,45}\)))?\s*[:\-]?\s*(.+?)(?=(?:\n\s*[•\-*]?\s*(?:' . $stopAlt . ')\b)|$)/isu';
        if (preg_match($rx, $section, $m)) {
            $parenNote = trim((string) ($m[1] ?? ''));
            $val = trim(preg_replace('/\s+/', ' ', $m[2]) ?? $m[2]);
            $val = trim($val, " \t\n\r-:|•");
            if ($val === '') {
                return null;
            }

            return $parenNote !== '' ? "{$parenNote} — {$val}" : $val;
        }

        return null;
    }
}
